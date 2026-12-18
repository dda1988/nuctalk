<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** 维护模式页：503，普通用户可见，管理员不经过这里 */
use Core\Util;
use Core\Schema;
// 恢复期间（data/restore.lock）可能在 DB 初始化之前就直接输出本页（MySQL 半导入时库里
// 甚至连 settings 表都没有），所以站点名称与说明读不到时用缺省值，不能在这里抛 500。
try {
    $siteName = Schema::setting('site.name', '叙核 NucTalk');
    $note = Schema::setting('site.maintenance_note', '');
} catch (\Throwable $e) {
    $siteName = '叙核 NucTalk';
    $note = '';
}
// 维护页可能在库不可用时输出（恢复锁定期间），取不到站点 Logo 就退回字标
try {
    $siteLogo = \Core\Branding::url('logo');
} catch (\Throwable $e) {
    $siteLogo = '';
}
// 与错误页同理：维护页可能出现在任意路径上，资源路径按入口脚本所在目录算，
// 否则深层地址下 CSS/图标会解析到不存在的目录（子目录部署也一并照顾）。
$__dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
$__assets = $__dir . '/assets';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>维护中 · <?= Util::e($siteName) ?></title>
<link rel="icon" href="<?= Util::e($__assets) ?>/favicon.svg" type="image/svg+xml">
<link rel="stylesheet" href="<?= Util::e($__assets) ?>/app.css">
</head>
<body class="maint-body">
<div class="maint-box">
  <?php if ($siteLogo !== ''): ?>
  <img class="maint-logo" src="<?= Util::e($__dir . '/' . ltrim($siteLogo, '/')) ?>" alt="<?= Util::e($siteName) ?>">
<?php else: ?>
  <div class="maint-mark">叙</div>
<?php endif ?>
  <h1>站点正在维护</h1>
  <p class="muted"><?= Util::e($note !== '' ? $note : '我们正在做一次短暂的调整，稍后就好。') ?></p>
  <p class="small faint">预计很快恢复，请稍后刷新本页。</p>
  <div class="maint-links">
    <a class="btn" href="<?= Util::e($__dir) ?>/index.php?r=user.login">管理员登录</a>
    <a class="btn btn-plain" href="javascript:location.reload()">刷新</a>
  </div>
</div>
</body>
</html>
