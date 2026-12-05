<?php
/**
 * 叙核 NucTalk — PHP 内置服务器路由脚本
 *
 * 本地试跑用（不需要 Apache / Nginx）：
 *     php -S 127.0.0.1:8080 router.php
 *
 * 它只做一件事：把不该被浏览器直接拿到的路径挡掉。
 * data/ 里放着 SQLite 数据库、config.php（含数据库密码）、上传附件与备份，
 * 内置服务器默认会把这些文件原样吐出去，所以试用时必须走这个路由脚本。
 *
 * Apache 由 data/.htaccess + 根目录 .htaccess 负责，Nginx 见 INSTALL.txt。
 */
declare(strict_types=1);

$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
$path = '/' . ltrim(str_replace('\\', '/', rawurldecode($path)), '/');

/**
 * 子目录部署（base_url=/forum）时，内部目录的 URL 是 /forum/data 而不是 /data。
 * 早期规则写死 ^/data，装到子目录里就整条失效——SQLite 文件和 config.php 会被直接下载。
 * 这里用 DOCUMENT_ROOT 反推 URL 前缀并剥掉，后面所有判断只针对相对路径。
 */
$docRoot = str_replace('\\', '/', (string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
$selfDir = str_replace('\\', '/', __DIR__);
$base = ($docRoot !== '' && str_starts_with($selfDir, $docRoot)) ? substr($selfDir, strlen($docRoot)) : '';
$base = rtrim($base, '/');

$rel = $path;
if ($base !== '' && ($rel === $base || str_starts_with($rel, $base . '/'))) {
    $rel = substr($rel, strlen($base));
}
$rel = '/' . ltrim($rel, '/');

$deny = static function (): void {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Not Found');
};

// 1. 程序内部目录：data（数据库/配置/附件）、core、app、views
if (preg_match('#^/(data|core|app|views)(/|$)#i', $rel)) {
    $deny();
}

// 2. 隐藏文件与隐藏目录（.git、.htaccess、.env 之类）
if (str_contains($rel, '/.')) {
    $deny();
}

// 3. 除 index.php / install.php 外的 PHP 文件一律不直接执行
$ext = strtolower((string) pathinfo($rel, PATHINFO_EXTENSION));
if ($ext === 'php' && ! in_array(basename($rel), ['index.php', 'install.php'], true)) {
    $deny();
}

// 4. 真实存在的静态文件（assets/、robots.txt、favicon 等）交给内置服务器
$file = __DIR__ . $rel;
if ($rel !== '/' && is_file($file)) {
    return false;
}

// 5. 其余请求统一进单入口；拼错的地址由 index.php 判 404，不再静默落到首页
require __DIR__ . '/index.php';
