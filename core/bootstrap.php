<?php
/**
 * 叙核 NucTalk — 自研论坛内核
 * 零第三方依赖，仅用 PHP 8.0+ 与 PDO。
 */

declare(strict_types=1);


// 本文件就是定义 NUCTALK_ROOT 的地方，不能检查这个常量（会把自己的入口也挡掉）。
// 直接访问 bootstrap.php 时，SCRIPT_FILENAME 才等于本文件；被 index.php require 时不等。
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME'])
    && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);
    exit;
}

// ---------- 站点常量 ----------
define('NUCTALK_ROOT', dirname(__DIR__));
define('NUCTALK_DATA', NUCTALK_ROOT . '/data');
define('NUCTALK_VIEWS', NUCTALK_ROOT . '/views');
// 程序名（页脚「由 … 提供程序」用）。和站点名称是两回事：站点名称在后台可改，
// 这里固定写程序自己的名字。单独提成常量，是为了不再出现把名字写死在模板里、
// 改名时漏改某处的情况。
define('NUCTALK_NAME', 'NucTalk');
// 程序全名（中文名 + 英文名），用于页脚与后台的品牌外链文案
define('NUCTALK_FULL_NAME', '叙核 NucTalk');
// 官方站：前台页脚、后台侧栏、安装向导的品牌链接统一指向这里。
// 单独提成常量，换域名时只改这一行，不会漏改某个模板。
define('NUCTALK_HOME', 'https://www.nuctalk.com/');
define('NUCTALK_VERSION', '1.0.3-beta');

// ---------- 载入配置 ----------
$configFile = NUCTALK_DATA . '/config.php';
if (! defined('NUCTALK_INSTALLING') && ! is_file($configFile)) {
    // 未安装且非安装流程：跳到安装向导（相对当前目录，兼容子目录部署）
    if (PHP_SAPI !== 'cli' && ! str_contains($_SERVER['REQUEST_URI'] ?? '', 'install.php')) {
        header('Location: install.php');
        exit;
    }
}
$GLOBALS['config'] = is_file($configFile) ? require $configFile : [];

// ---------- 基线安全响应头 ----------
// 所有页面统一带：禁止 MIME 嗅探、禁止被第三方 iframe 嵌套（点击劫持）、
// 外链只带站点来源、不启用不需要的浏览器能力。CSP 不在这里加——站点大量使用
// 内联 style 与少量内联脚本，硬上 CSP 会直接白屏，交给反向代理按需配置。
if (PHP_SAPI !== 'cli' && ! headers_sent()) {
    // 别把 PHP 精确版本送给扫描器（部署时 php.ini 里 expose_php=Off 更彻底）
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-Permitted-Cross-Domain-Policies: none');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    // Report-Only：不拦截。站点有大量内联 style 和用户粘贴的外链图片，
    // 直接上强制 CSP 会白屏；先让浏览器在控制台报违规，收集一段时间再收紧。
    header("Content-Security-Policy-Report-Only: default-src 'self'; "
        . "script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; "
        . "img-src 'self' data: https: http:; font-src 'self' data:; "
        . "connect-src 'self'; frame-ancestors 'self'; base-uri 'self'; object-src 'none'");
    if (! empty($GLOBALS['config']['app']['https'])) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

// ---------- 时区与错误 ----------
date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');
error_reporting(E_ALL);
ini_set('display_errors', '0');

// ---------- 自动加载（PSR-4 风格，零 composer） ----------
spl_autoload_register(function (string $class): void {
    $prefixes = [
        'Core\\' => NUCTALK_ROOT . '/core/',
        'App\\' => NUCTALK_ROOT . '/app/',
    ];
    foreach ($prefixes as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $rel = substr($class, strlen($prefix));
            $file = $dir . str_replace('\\', '/', $rel) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});

// ---------- 加载已启用插件（钩子注册，在 DB 初始化后由 index.php 调用） ----------
// 注意：插件启用状态存于 settings 表，需等 DB::init() 后才能查询，故不在此处加载。

// ---------- 全局错误处理 ----------
/**
 * 关键取舍：warning 不再升级为异常。
 *
 * 早期版本把任何 warning 都抛成 ErrorException，好处是开发期能立刻发现小毛病；
 * 坑在于虚拟主机的环境差异会直接变成整页 500——例如开了 open_basedir 之后，
 * 探测 C:/Windows/Fonts 是否存在就会抛 warning，导致后台「站点设置」「维护工具」
 * 白屏。现在改成：warning / notice / deprecated 只写 data/logs/app-*.log，
 * 页面照常渲染；真正的致命错误（E_ERROR 一类）才走 500 页面。
 */
set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (! (error_reporting() & $severity)) {
        return false;
    }
    // 致命级：交给异常处理器，用户能看到错误页与日志
    if (in_array($severity, [E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
    // 其余：只记录，不打断请求。debug 打开时仍然抛，方便本地开发定位
    if (($GLOBALS['config']['app']['debug'] ?? false) && $severity === E_WARNING) {
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
    static $logged = 0;
    if ($logged < 20) { // 一次请求最多记 20 条，避免刷爆磁盘
        $logged++;
        $names = [
            E_WARNING => 'WARNING', E_NOTICE => 'NOTICE', E_DEPRECATED => 'DEPRECATED',
            E_USER_WARNING => 'USER_WARNING', E_USER_NOTICE => 'USER_NOTICE', E_USER_DEPRECATED => 'USER_DEPRECATED',
        ];
        $where = str_replace(NUCTALK_ROOT, '', $file) . ':' . $line;
        \Core\Env::log('app', ($names[$severity] ?? (string) $severity) . ' ' . $message . ' @ ' . $where);
    }
    return true;
});

set_exception_handler(function (Throwable $e): void {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $e . "\n");
        exit(1);
    }
    if (ob_get_level()) {
        ob_end_clean();
    }
    // 500 现场要留痕：只写日志，不把堆栈吐给访客
    \Core\Env::log('app', 'FATAL ' . get_class($e) . ': ' . $e->getMessage()
        . ' @ ' . str_replace(NUCTALK_ROOT, '', $e->getFile()) . ':' . $e->getLine()
        . "\n" . $e->getTraceAsString());
    http_response_code(500);
    $GLOBALS['fatalError'] = $e;
    if (is_file(NUCTALK_VIEWS . '/error.php')) {
        require NUCTALK_VIEWS . '/error.php';
    } else {
        echo '<h1>500</h1><pre>' . htmlspecialchars((string) $e) . '</pre>';
    }
    exit;
});
