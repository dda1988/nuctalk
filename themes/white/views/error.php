<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var \Throwable|null $fatalError @var string|null $abortMessage */
use Core\Util;
$code = http_response_code();
if ($code < 400 || $code > 599) $code = 500;
// Util::abort() 在函数作用域里把消息写进 $GLOBALS，这里要优先读它，
// 否则 403/404 的自定义提示会被下面的通用文案盖掉。
$msg = $GLOBALS['abortMessage'] ?? ($abortMessage ?? match ($code) {
    401 => '请先登录',
    403 => '没有访问权限',
    404 => '页面不存在',
    419 => '表单已过期',
    429 => '操作太频繁，请稍后再试',
    default => '服务器内部错误',
});
// 错误页会出现在任意路径上（/a/b/c 之类）。写死的相对路径 assets/app.css 会被
// 浏览器按当前目录解析成 /a/assets/app.css，样式直接丢；子目录部署下写死 /assets 又会丢。
// 按入口脚本所在目录算一次基准，两种情况都正确。
$__dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
$__assets = $__dir . '/assets';
?>
<!DOCTYPE html>
<html lang="zh-CN"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $code ?> - 叙核</title><link rel="stylesheet" href="<?= Util::e($__assets) ?>/app.css"></head>
<body>
<div class="error-page">
  <div class="error-code"><?= $code ?></div>
  <h1><?= Util::e($msg) ?></h1>
  <p><a class="btn btn-primary" href="<?= Util::e($__dir) ?>/index.php">返回首页</a></p>
  <?php $err = $fatalError ?? ($GLOBALS['fatalError'] ?? null); ?>
  <?php if ($err && ($GLOBALS['config']['app']['debug'] ?? false)): ?>
    <pre><?= Util::e((string)$err) ?></pre>
  <?php endif ?>
</div>
</body></html>
