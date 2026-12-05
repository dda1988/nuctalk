<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 运行环境探测。
 *
 * 为什么单独抽一个类：不同的虚拟主机差别极大——有的关了 GD，有的禁用了
 * ini_get，有的开了 open_basedir（越界探测文件会抛 warning）。而本项目的
 * 全局错误处理会把 warning 记成异常，所以这里所有探测都必须「绝不报错」：
 * 统一用 @ 抑制 + 调用前 function_exists，拿不到值就返回安全默认值。
 *
 * 另一个职责是「上传自检」：把 PHP 的各项限制、目录可写性、真实写文件
 * 测试汇总成一张表，站点出问题时站长一眼就能看到卡在哪一步。
 */
final class Env
{
    /** 函数是否可用（部分主机在 disable_functions 里禁掉了一些函数） */
    public static function has(string $fn): bool
    {
        return function_exists($fn);
    }

    /** 安全的 ini_get；被禁用或不存在时返回默认值 */
    public static function ini(string $key, string $default = ''): string
    {
        if (! function_exists('ini_get')) {
            return $default;
        }
        $v = @ini_get($key);
        return $v === false || $v === null ? $default : (string) $v;
    }

    /** 目录是否可写（不存在也算不可写，避免误判） */
    public static function writable(string $path): bool
    {
        if (! function_exists('is_writable') || ! self::withinBasedir($path)) {
            return false;
        }
        return @is_dir($path) && @is_writable($path);
    }

    /** 文件是否存在（越界路径直接当不存在，且不产生 warning） */
    public static function fileExists(string $path): bool
    {
        return self::withinBasedir($path) && @is_file($path);
    }

    /**
     * 路径是否在 open_basedir 允许范围内。
     * 没开启 open_basedir 时永远返回 true；开启时越界访问会抛 warning，必须提前拦下。
     */
    public static function withinBasedir(string $path): bool
    {
        $allowed = self::ini('open_basedir', '');
        if ($allowed === '') {
            return true;
        }
        $real = @realpath($path);
        $target = $real !== false ? $real : $path;
        foreach (explode(PATH_SEPARATOR, $allowed) as $dir) {
            $dir = trim($dir);
            if ($dir === '') {
                continue;
            }
            $base = @realpath($dir);
            $base = $base !== false ? $base : $dir;
            $base = rtrim(str_replace('\\', '/', $base), '/');
            $t = str_replace('\\', '/', $target);
            if ($t === $base || str_starts_with($t, $base . '/')) {
                return true;
            }
        }
        return false;
    }

    /** 把 2M / 512K / 1G 这类写法换算成字节 */
    public static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        if ($value === '-1') {
            return PHP_INT_MAX;
        }
        $unit = strtolower(substr($value, -1));
        $num = (float) $value;
        return (int) match ($unit) {
            'g' => $num * 1024 * 1024 * 1024,
            'm' => $num * 1024 * 1024,
            'k' => $num * 1024,
            default => $num,
        };
    }

    /** 由 PHP 自身决定的上传上限（字节）：upload_max_filesize 与 post_max_size 取小 */
    public static function uploadLimit(): int
    {
        $up = self::bytes(self::ini('upload_max_filesize', '2M'));
        $post = self::bytes(self::ini('post_max_size', '8M'));
        if ($up <= 0) {
            $up = PHP_INT_MAX;
        }
        if ($post <= 0) {
            $post = PHP_INT_MAX;
        }
        return min($up, $post);
    }

    /** 人类可读的大小 */
    public static function size(int $bytes): string
    {
        if ($bytes >= 1073741824) return round($bytes / 1073741824, 1) . ' GB';
        if ($bytes >= 1048576) return round($bytes / 1048576, 1) . ' MB';
        if ($bytes >= 1024) return round($bytes / 1024, 1) . ' KB';
        return $bytes . ' B';
    }

    /**
     * 上传链路自检。返回 [[项目, 状态(true/false/null), 说明], ...]
     * null 表示「不适用」，不算失败。
     */
    public static function uploadChecks(): array
    {
        $rows = [];

        $fileUploads = strtolower(self::ini('file_uploads', '1'));
        $rows[] = ['允许文件上传（file_uploads）', $fileUploads !== '0' && $fileUploads !== 'off',
            $fileUploads === '0' || $fileUploads === 'off' ? '已关闭：任何上传都会失败，需要在 php.ini 打开' : '已开启'];

        $tmp = self::ini('upload_tmp_dir', '');
        if ($tmp === '') {
            $tmp = self::ini('sys_temp_dir', '');
            $label = $tmp === '' ? '系统临时目录（upload_tmp_dir 未设置）' : '系统临时目录 ' . $tmp;
        } else {
            $label = '临时目录 ' . $tmp;
        }
        $tmpOk = $tmp === '' ? true : self::writable($tmp);
        $rows[] = [$label, $tmpOk, $tmpOk ? '可写' : '不可写：文件传不到服务器，请在 php.ini 设置一个可写的 upload_tmp_dir'];

        $up = self::ini('upload_max_filesize', '2M');
        $post = self::ini('post_max_size', '8M');
        $limit = self::uploadLimit();
        $rows[] = ['单文件上限（upload_max_filesize）', self::bytes($up) > 0, $up];
        $rows[] = ['表单上限（post_max_size）', self::bytes($post) > 0, $post];
        $rows[] = ['实际可用上限', $limit > 0, self::size($limit) . '（两者取小）'];

        foreach ([
            'data 目录' => NUCTALK_DATA,
            '附件目录 data/uploads' => NUCTALK_DATA . '/uploads',
            '头像目录 data/avatars' => NUCTALK_DATA . '/avatars',
        ] as $name => $path) {
            $rows[] = [$name, self::writable($path), self::writable($path) ? '可写' : '不可写（' . $path . '）'];
        }

        $gd = self::has('imagecreatetruecolor') && self::has('imagepng');
        $rows[] = ['GD 图片扩展', $gd, $gd ? '已启用（头像可裁剪、图片可加缩放）' : '未启用：头像按原图保存、验证码降级为算术题'];

        // 真实写文件测试——比 is_writable 可靠，能发现「属性看起来可写但实际写不进去」
        foreach (['data/uploads' => '附件', 'data/avatars' => '头像'] as $sub => $who) {
            $dir = NUCTALK_DATA . '/' . substr($sub, 5);
            $probe = $dir . '/.probe-' . bin2hex(random_bytes(4));
            $ok = $dir !== '' && self::writable($dir) && @file_put_contents($probe, 'ok') === 2;
            if ($ok) {
                @unlink($probe);
            }
            $rows[] = [$who . '目录写入测试', $ok, $ok ? '成功写入并删除' : '写入失败'];
        }

        return $rows;
    }

    /** 必备文件清单：升级时漏传文件是最常见的 500 原因 */
    public static function missingFiles(): array
    {
        $map = [
            'core/Captcha.php' => '登录/注册/发帖验证码',
            'core/Mailer.php' => '发件邮箱与找回密码',
            'core/Watermark.php' => '图片水印与字体探测',
            'core/Avatar.php' => '头像',
            'core/Editor.php' => '编辑器',
            'core/Env.php' => '环境自检',
            'core/Icon.php' => '图标',
            'app/Attachment.php' => '附件上传',
            'app/WordFilter.php' => '敏感词库',
            'views/admin/settings.php' => '后台站点设置',
            'views/admin/forums.php' => '后台版块管理',
            'views/admin/maintenance.php' => '后台维护工具',
            'views/thread_compose.php' => '发帖页',
            'assets/app.js' => '前端交互脚本',
            'assets/app.css' => '样式表',
        ];
        $miss = [];
        foreach ($map as $rel => $why) {
            if (! is_file(NUCTALK_ROOT . '/' . $rel)) {
                $miss[] = $rel . '（' . $why . '）';
            }
        }
        return $miss;
    }

    /**
     * 写一行日志到 data/logs。不抛错、不影响主流程——日志本身失败也不能连累页面。
     */
    public static function log(string $channel, string $message): void
    {
        $dir = NUCTALK_DATA . '/logs';
        if (! self::writable($dir)) {
            @mkdir($dir, 0775, true);
        }
        if (! self::writable($dir)) {
            return;
        }
        $line = '[' . gmdate('Y-m-d H:i:s') . '] ' . $channel . ' ' . $message . "\n";
        @file_put_contents($dir . '/' . $channel . '-' . gmdate('Ymd') . '.log', $line, FILE_APPEND | LOCK_EX);
    }

    /** 最近 N 条错误日志（维护页展示用） */
    public static function recentLog(int $lines = 8): array
    {
        $dir = NUCTALK_DATA . '/logs';
        if (! self::writable($dir)) {
            return [];
        }
        $files = (array) @glob($dir . '/app-*.log');
        if (! $files) {
            return [];
        }
        rsort($files);
        $file = $files[0];
        $rows = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        return array_slice($rows, -$lines);
    }
}
