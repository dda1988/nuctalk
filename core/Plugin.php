<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** 插件管理：扫描 plugins/ 目录，读取 manifest，按启用状态加载 bootstrap。 */
final class Plugin
{
    private static ?array $all = null;
    /** 最近一次 setEnabled() 被插件拒绝的原因；空串表示没有错误。 */
    private static string $lastError = '';

    private static function dir(): string
    {
        return NUCTALK_ROOT . '/plugins';
    }

    /** 扫描所有插件的 manifest */
    public static function all(): array
    {
        if (self::$all !== null) return self::$all;
        $out = [];
        $dir = self::dir();
        if (! is_dir($dir)) return self::$all = $out;
        foreach (glob($dir . '/*', GLOB_ONLYDIR) ?: [] as $path) {
            $mf = $path . '/plugin.json';
            if (! is_file($mf)) continue;
            $meta = json_decode((string) file_get_contents($mf), true);
            if (! is_array($meta)) continue;
            $slug = basename($path);
            $out[$slug] = [
                'slug' => $slug,
                'name' => $meta['name'] ?? $slug,
                'version' => $meta['version'] ?? '1.0.0',
                'description' => $meta['description'] ?? '',
                'author' => $meta['author'] ?? '',
                'admin' => is_array($meta['admin'] ?? null) ? $meta['admin'] : null,
                'bootstrap' => is_file($path . '/bootstrap.php') ? $path . '/bootstrap.php' : null,
                'enabled' => self::isEnabled($slug),
            ];
        }
        self::$all = $out;
        return $out;
    }

    private static function isEnabled(string $slug): bool
    {
        try {
            return Schema::setting('plugin.' . $slug . '.enabled', '0') === '1';
        } catch (\Throwable $e) {
            return false; // DB 未就绪或设置表缺失时，视为未启用
        }
    }

    public static function setEnabled(string $slug, bool $enabled): bool
    {
        if (! isset(self::all()[$slug])) return false;
        self::$lastError = '';
        if (! $enabled) {
            // 插件可在停用前阻止危险切换。例如货币插件还有历史付费内容时，
            // 普通停用会把读取保护一并卸载，必须走单独的显式公开流程。
            $decision = Hook::apply('plugin.before_disable', ['allow' => true, 'message' => ''], ['slug' => $slug]);
            if (is_array($decision) && empty($decision['allow'])) {
                self::$lastError = (string) ($decision['message'] ?? '插件当前不允许直接停用');
                return false;
            }
        }
        Schema::saveSetting('plugin.' . $slug . '.enabled', $enabled ? '1' : '0');
        self::$all = null;
        return true;
    }

    public static function lastError(): string
    {
        return self::$lastError;
    }

    /** 清插件清单缓存（安装 / 删除 / 启用停用插件后调用） */
    public static function flush(): void
    {
        self::$all = null;
    }

    /** 加载所有已启用插件的 bootstrap.php（在路由分发前调用） */
    public static function boot(): void
    {
        foreach (self::all() as $p) {
            if ($p['enabled'] && $p['bootstrap']) {
                try {
                    require_once $p['bootstrap'];
                } catch (\Throwable $e) {
                    error_log('[NucTalk plugin ' . $p['slug'] . '] boot failed: ' . $e->getMessage());
                }
            }
        }
        // 插件全部加载后再给路由拦截一次机会。不能让先加载的插件在 bootstrap
        // 内直接 exit：否则排在其后的插件（例如货币插件的正文/附件钩子）尚未加载，
        // API 写入就会绕过与网页发帖共用的保存规则。
        Hook::apply('route.intercept', null, ['route' => (string) ($_GET['r'] ?? 'home')]);
    }

    // ---------------- 插件素材（首页轮播图这类「插件自带的公开图片」） ----------------
    //
    // 为什么要核心来管：data/ 目录被 .htaccess / web.config 整体拒绝直读，
    // 插件自己往 data/ 里扔图片，浏览器根本取不到（<img> 拿到的是 403 或登录页）。
    // 这里给一条受控出口 index.php?r=plugin.asset，插件只管存、核心负责出。
    //
    // 安全边界：slug 必须是已安装插件目录；文件名只认「img-<16位hex>.<图片后缀>」，
    // 不接受任何路径分隔符，也不按 Content-Type 猜——扩展名与真实类型都要对得上。

    /** 已安装插件的 slug 过滤（只允许字母数字下划线短横线，且目录真实存在） */
    private static function safeSlug(string $slug): string
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $slug)) {
            return '';
        }
        return is_dir(self::dir() . '/' . $slug) ? $slug : '';
    }

    /** 插件素材目录（不存在则创建），如 data/plugin-assets/home_hero */
    public static function assetDir(string $slug): string
    {
        $slug = self::safeSlug($slug);
        if ($slug === '') {
            throw new \InvalidArgumentException('未知插件');
        }
        $dir = NUCTALK_DATA . '/plugin-assets/' . $slug;
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    /**
     * 保存一张插件图片，返回可存进数据库的文件名。
     *
     * 只接受真正能被解析的图片（PNG/JPG/WebP/GIF），并限制体积与边长；
     * 文件名一律重写成随机 hex，原始文件名不落地，杜绝 ../ 与二次解析。
     */
    public static function storeAsset(string $slug, array $file, int $maxBytes = 4194304, int $maxSide = 4096): string
    {
        $slug = self::safeSlug($slug);
        if ($slug === '') {
            throw new \InvalidArgumentException('未知插件');
        }
        if (! isset($file['tmp_name']) || ! @is_uploaded_file($file['tmp_name'])) {
            throw new \InvalidArgumentException('没有收到图片，请重新选择');
        }
        if ((int) ($file['error'] ?? 0) !== UPLOAD_ERR_OK) {
            throw new \InvalidArgumentException('图片上传失败，可能是文件过大');
        }
        if ((int) ($file['size'] ?? 0) > $maxBytes) {
            throw new \InvalidArgumentException('图片不能超过 ' . round($maxBytes / 1048576, 1) . 'MB');
        }
        $info = @getimagesize($file['tmp_name']);
        if (! is_array($info)) {
            throw new \InvalidArgumentException('这不是一张能被浏览器识别的图片');
        }
        $ext = match ((int) ($info[2] ?? 0)) {
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_WEBP => 'webp',
            IMAGETYPE_GIF => 'gif',
            default => '',
        };
        if ($ext === '') {
            throw new \InvalidArgumentException('只支持 PNG / JPG / WebP / GIF');
        }
        if ((int) $info[0] > $maxSide || (int) $info[1] > $maxSide) {
            throw new \InvalidArgumentException('图片边长不能超过 ' . $maxSide . 'px');
        }
        $key = 'img-' . bin2hex(random_bytes(8)) . '.' . $ext;
        $dest = self::assetDir($slug) . '/' . $key;
        if (! @move_uploaded_file($file['tmp_name'], $dest)) {
            throw new \InvalidArgumentException('无法保存图片，请检查 data/plugin-assets 目录权限');
        }
        @chmod($dest, 0644);
        return $key;
    }

    /** 素材的浏览器地址；文件名不合法时返回空串（调用方退回占位图） */
    public static function assetUrl(string $slug, string $key): string
    {
        if (! preg_match('/^img-[a-f0-9]{16}\.(png|jpg|webp|gif)$/', $key)) {
            return '';
        }
        return 'index.php?r=plugin.asset&slug=' . rawurlencode($slug) . '&k=' . rawurlencode($key);
    }

    /** 输出素材（index.php?r=plugin.asset）。带长缓存：文件名含随机串，内容不会被覆盖 */
    public static function serveAsset(string $slug, string $key): void
    {
        $slug = self::safeSlug($slug);
        if ($slug === '' || ! preg_match('/^img-[a-f0-9]{16}\.(png|jpg|webp|gif)$/', $key)) {
            http_response_code(404);
            exit('not found');
        }
        $path = NUCTALK_DATA . '/plugin-assets/' . $slug . '/' . $key;
        if (! Env::fileExists($path)) {
            http_response_code(404);
            exit('not found');
        }
        $mime = match (strtolower(pathinfo($key, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            default => 'application/octet-stream',
        };
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=604800');
        header('Content-Length: ' . (string) filesize($path));
        readfile($path);
        exit;
    }

    /** 核心在关键节点触发的钩子名（供后台展示） */
    public const HOOKS = [        'thread.created' => '主题发布后',
        // 过滤型严格事务钩子：主题和首帖已插入、事务尚未提交；抛异常可整体回滚。
        'thread.before_commit' => '主题与首帖事务提交前（严格过滤）',
        'post.created' => '回帖发布后',
        'post.liked' => '帖子被点赞后',
        'user.registered' => '用户注册后',
        'content.render' => '正文渲染时（过滤）',
        // 带上下文的正文钩子：$value 是渲染好的 HTML，$payload 有 post 与 viewer，
        // 插件据此做「按访客状态显示不同内容」（例如付费内容解锁判定）。
        'post.body' => '输出楼层正文时（可按访客改内容）',
        // 列表页标题前：插件返回小徽标（付费 / 悬赏等）
        'thread.badges' => '主题标题前徽标',
        // 楼层操作条：插件可追加按钮（例如「采纳」）
        'post.actions' => '楼层操作条',
        'footer.render' => '页脚渲染时',
        // 版式插槽：插件可以在这里输出广告、友链等区块
        'layout.after_header' => '页面头部下方（通栏广告）',
        'layout.before_footer' => '页脚上方（友链 / 广告）',
        'forum.above_list' => '版块列表上方',
        // 首页面包屑之后、版块列表之前：轮播、公告横幅、四格这类「首屏区块」
        'home.above' => '首页版块列表上方',
        'thread.after_first' => '主题首帖下方',
        // 编辑器扩展：插件可以在正文下方加自己的输入块（如「付费可见内容」）
        'editor.after' => '编辑器下方附加输入块',
        // 过滤型：改「编辑器里看到的 Markdown」（用来收起插件自己的标记）
        'editor.value' => '编辑器回填内容（过滤）',
        // 过滤型：正文落库前最后一次加工。核心以严格模式调用，插件抛异常会中断保存。
        'content.before_save' => '正文落库前（过滤，严格模式）',
        // 过滤型：停用插件前最后一次确认；返回 allow=false 可阻止危险停用。
        'plugin.before_disable' => '停用插件前（过滤，可阻止）',
        // 路由拦截：所有已启用插件的 bootstrap 加载完成后再接管 API 等特殊请求
        'route.intercept' => '插件路由拦截（所有插件加载后）',
        // 过滤型：附件下载前的最后一道判定，返回 false 按 404 处理
        'attachment.download' => '附件下载前（过滤，可拒绝）',
        // 主题可见性收口：发帖/回帖/审核/移动/删除后都会触发，附件归档等按它启动
        'thread.settled' => '主题可见性结算后',
        // 附件行被真删除后（清孤儿、删版块级联）：插件据此清理云端副本与本地缓存
        'attachment.purged' => '附件记录删除后',
    ];
}
