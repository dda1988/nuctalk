<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** 工具函数集合：转义、跳转、请求、闪存消息、时间、分页。 */
final class Util
{
    /** HTML 转义 */
    public static function e(?string $v): string
    {
        return htmlspecialchars($v ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * 给 HTML 事件属性中的 JS 字符串用（onclick="return confirm(<?= Util::js($x) ?>)"）。
     * 这里不能用 e()：&#039; 在浏览器解析 HTML 属性时会被解码成 '，再交给 JS 解析器时
     * 引号已经不再是转义状态，可以跳出字符串字面量执行代码。json_encode 配合 HEX_*
     * 把两种引号都写成 \u0022 / \u0027，经过两层解析后仍然是字符串里的普通字符。
     */
    public static function js(?string $v): string
    {
        $json = json_encode($v ?? '', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return $json === false ? '""' : $json;
    }

    /** 生成 URL（相对站点根） */
    public static function url(string $path = ''): string
    {
        $base = $GLOBALS['config']['app']['base_url'] ?? '';
        return rtrim($base, '/') . '/' . ltrim($path, '/');
    }

    /**
     * 当前请求的源地址（scheme://host[:port]），供 RSS / sitemap / 结构化数据拼绝对地址。
     *
     * HTTP_HOST 由客户端控制：这里先按主机名/IP/端口格式严格校验，非法值退回 SERVER_NAME，
     * 避免把奇怪字符带进 XML / JSON / robots.txt；格式合法但指向别的主机属于 Host 头注入的
     * 固有边界（没有 canonical URL 配置时无法从请求本身判断哪个 Host 才是真的）。
     */
    public static function origin(): string
    {
        $scheme = (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $ok = preg_match(
            '/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*|\[[0-9A-Fa-f:.]+\])(?::\d{1,5})?$/',
            $host
        ) === 1;
        if (! $ok) {
            $host = (string) ($_SERVER['SERVER_NAME'] ?? 'localhost');
        }
        return $scheme . '://' . $host;
    }

    /** 站点绝对根地址（含 config 里的子目录 base_url），如 https://example.com/bbs */
    public static function absoluteBase(): string
    {
        $base = rtrim(self::url(''), '/');
        if ($base === '' || $base[0] === '/') {
            $base = self::origin() . $base;
        }
        return rtrim($base, '/');
    }

    /**
     * 静态资源加版本戳（app.css / app.js 用）。
     *
     * 为什么必须加：这两个文件没版本号时，浏览器会一直用本地缓存里的旧副本。
     * 升级后后台逻辑已是新的，访客执行的却还是旧 JS —— 验证码「点了不换」
     * 就是这么来的（旧 JS 换图时没带 new=1），站长怎么刷都复现不了。
     * 这里用「程序版本 + 文件修改时间」，改过文件 mtime 就变，缓存自然失效。
     */
    public static function asset(string $relPath): string
    {
        $rel = ltrim($relPath, '/');
        $ver = defined('NUCTALK_VERSION') ? NUCTALK_VERSION : '0';
        $file = (defined('NUCTALK_ROOT') ? NUCTALK_ROOT : '.') . '/' . $rel;
        $mtime = @filemtime($file);
        if ($mtime !== false) {
            $ver .= '.' . $mtime;
        }
        // 保持相对路径（和原来 href="assets/app.css" 一致），子目录/改装目录都能解析
        return $rel . '?v=' . rawurlencode($ver);
    }

    /** 重定向并结束 */
    public static function redirect(string $path): never
    {
        header('Location: ' . self::url($path));
        exit;
    }

    /** 返回 JSON */
    public static function json($data, int $code = 200): never
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /** GET / POST 取值 */
    public static function input(string $key, $default = null)
    {
        return $_POST[$key] ?? $_GET[$key] ?? $default;
    }

    public static function post(string $key, $default = null)
    {
        return $_POST[$key] ?? $default;
    }

    /**
     * POST 里取字符串值，给表单回填用：
     * 缺失或被人塞了数组时一律给空串，避免模板上出现「Array」或类型告警。
     */
    public static function postStr(string $key): string
    {
        $v = $_POST[$key] ?? '';
        return is_scalar($v) ? (string) $v : '';
    }

    public static function get(string $key, $default = null)
    {
        return $_GET[$key] ?? $default;
    }

    public static function isPost(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    }

    /** 闪存消息：存会话，取一次即清 */
    /** 最近一次读出的提示类型（ok / err / warn），供视图决定 Toast 配色 */
    public static string $flashType = 'ok';

    public static function flash(?string $msg = null, string $type = 'ok'): ?string
    {
        if ($msg !== null) {
            $_SESSION['_flash'] = $msg;
            $_SESSION['_flash_type'] = $type;
            return null;
        }
        $m = $_SESSION['_flash'] ?? null;
        self::$flashType = (string) ($_SESSION['_flash_type'] ?? 'ok');
        unset($_SESSION['_flash'], $_SESSION['_flash_type']);
        return $m;
    }

    /** 相对时间 */
    public static function timeAgo(?string $ts): string
    {
        if (! $ts) {
            return '—';
        }
        $diff = time() - strtotime($ts);
        if ($diff < 60) return '刚刚';
        if ($diff < 3600) return intval($diff / 60) . ' 分钟前';
        if ($diff < 86400) return intval($diff / 3600) . ' 小时前';
        if ($diff < 2592000) return intval($diff / 86400) . ' 天前';
        return self::local($ts, 'Y-m-d');
    }

    /** 本次请求内缓存的站点时区（一页要显示几十处时间，别每处都查一次设置） */
    private static ?string $tz = null;

    /**
     * 站点展示时区。
     *
     * 库里所有时间都是 UTC（写入用 gmdate，进程时区也固定 UTC），只在显示时转本地。
     * 后台「站点时区」可改；填了 PHP 不认识的名字就退回 Asia/Shanghai，
     * 否则 DateTimeZone 会抛异常，整页打不开。
     */
    public static function tz(): string
    {
        if (self::$tz === null) {
            $v = (string) Schema::setting('site.timezone', 'Asia/Shanghai');
            self::$tz = in_array($v, timezone_identifiers_list(), true) ? $v : 'Asia/Shanghai';
        }
        return self::$tz;
    }

    /** UTC 时间串 → 站点本地时间；空值/坏值返回空串，占位由调用方决定 */
    public static function local(?string $ts, string $format = 'Y-m-d H:i'): string
    {
        if ($ts === null || trim($ts) === '') {
            return '';
        }
        $t = strtotime($ts);
        if ($t === false) {
            return '';
        }
        return (new \DateTimeImmutable('@' . $t))->setTimezone(new \DateTimeZone(self::tz()))->format($format);
    }

    /** 站点本地「今天 00:00」对应的 UTC 时间串：今日新增一类范围查询用它，别直接用 gmdate 的零点 */
    public static function todayStartUtc(): string
    {
        $d = new \DateTimeImmutable('now', new \DateTimeZone(self::tz()));
        return $d->setTime(0, 0, 0)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** 简单分页：返回 [html, offset, limit] */
    public static function paginate(int $total, int $perPage = 20): array
    {
        // 调用方传 0 会除零致命错误；这是公共 API，边界上自己兜住
        $perPage = max(1, $perPage);
        $page = max(1, (int) self::get('page', 1));
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $offset = ($page - 1) * $perPage;

        $html = '';
        if ($pages > 1) {
            $html = '<nav class="pagination">';
            $q = $_GET;
            unset($q['page']);
            $mk = function (int $p) use ($q): string {
                $qq = array_merge($q, ['page' => $p]);
                return '?' . http_build_query($qq);
            };
            if ($page > 1) {
                $html .= '<a href="' . self::e($mk($page - 1)) . '">上一页</a>';
            }
            // 页码窗口：当前页前后各 4 页（中间页最多 9 个）。窗口没盖住首/末页时，
            // 补上第 1 页与末页（中间用省略号隔开）—— 单纯把窗口扩到 10 个按钮会在
            // 手机端折行，跨几十页的跳转交给后面的「跳至某页」更直接。
            $start = max(1, $page - 4);
            $end = min($pages, $page + 4);
            if ($start > 1) {
                $html .= '<a href="' . self::e($mk(1)) . '" title="首页">1</a>';
                if ($start > 2) {
                    $html .= '<span class="page-ellipsis">…</span>';
                }
            }
            for ($i = $start; $i <= $end; $i++) {
                $cur = $i === $page ? ' class="current"' : '';
                $html .= '<a href="' . self::e($mk($i)) . '"' . $cur . '>' . $i . '</a>';
            }
            if ($end < $pages) {
                if ($end < $pages - 1) {
                    $html .= '<span class="page-ellipsis">…</span>';
                }
                $html .= '<a href="' . self::e($mk($pages)) . '" title="末页">' . $pages . '</a>';
            }
            if ($page < $pages) {
                $html .= '<a href="' . self::e($mk($page + 1)) . '">下一页</a>';
            }
            $html .= '<span class="page-info">' . $page . ' / ' . $pages . '</span>';
            // 页码多时才给跳转框：小列表多一个输入框反而碍眼。
            // GET 表单要把当前查询参数（r / id / sort / q ...）原样带上，否则一提交就跳回首页；
            // 参数全部转义后写 hidden，不回显 REQUEST_URI。
            if ($pages >= 10) {
                $hidden = '';
                foreach ($q as $k => $v) {
                    if (is_array($v)) {
                        foreach ($v as $kk => $vv) {
                            if (! is_scalar($vv) && $vv !== null) {
                                continue;
                            }
                            $name = $k . '[' . $kk . ']';
                            $hidden .= '<input type="hidden" name="' . self::e((string) $name) . '" value="' . self::e((string) $vv) . '">';
                        }
                    } elseif (is_scalar($v) || $v === null) {
                        $hidden .= '<input type="hidden" name="' . self::e((string) $k) . '" value="' . self::e((string) $v) . '">';
                    }
                }
                $html .= '<form class="page-jump" method="get">' . $hidden
                    . '<input type="number" name="page" min="1" max="' . $pages . '" value="' . $page . '" inputmode="numeric" aria-label="跳转页码">'
                    . '<button type="submit" class="btn btn-sm">跳转</button></form>';
            }
            $html .= '</nav>';
        }
        return ['html' => $html, 'offset' => $offset, 'limit' => $perPage];
    }

    /** 生成 CSRF token */
    public static function csrfToken(): string
    {
        if (empty($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf'];
    }

    public static function csrfField(): string
    {
        return '<input type="hidden" name="_csrf" value="' . self::e(self::csrfToken()) . '">';
    }

    public static function checkCsrf(): void
    {
        if (! self::isPost()) {
            return;
        }
        $token = (string) self::post('_csrf', '');
        $sessionToken = (string) ($_SESSION['_csrf'] ?? '');
        // 会话里还没有 token 时必须直接拒绝。
        // 早期写法是 hash_equals($_SESSION['_csrf'] ?? '', $token)，
        // 空会话 + 空 token 会相等（'' === ''）——一个从没访问过站点的浏览器
        // 可以被第三方页面直接 POST 成功，等于 CSRF 防护对「新访客」失效。
        if ($sessionToken === '' || $token === '' || ! hash_equals($sessionToken, $token)) {
            http_response_code(419);
            exit('表单已过期，请刷新后重试。');
        }
    }

    /** HMAC IP（审计用，不存明文） */
    public static function ipHash(): string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $secret = $GLOBALS['config']['app']['key'] ?? '';
        return hash_hmac('sha256', $ip, $secret);
    }

    /** 友好错误：抛出带用户可读消息 */
    public static function abort(int $code, string $msg): never
    {
        http_response_code($code);
        $GLOBALS['abortMessage'] = $msg;
        require NUCTALK_VIEWS . '/error.php';
        exit;
    }
}
