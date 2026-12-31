<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var string $_title @var string $_content @var array|null $_me @var string|null $_flash */
use Core\Util;
use Core\Perm;
use Core\DB;
$siteName = \Core\Schema::setting('site.name', '叙核 Nuctalk');
$me = $_me ?? null;
$r = (string) ($_GET['r'] ?? 'admin');
// 待办中心角标：待审内容 + 待处理举报 + 待审移动申请。
// 三次 COUNT 换一个一眼看得见的数字，比点进去才发现有事要好。
$pending = 0;
try {
    $pending = (int) DB::scalar('SELECT COUNT(*) FROM posts WHERE status = ?', ['pending']);
    $pending += (int) DB::scalar("SELECT COUNT(*) FROM reports WHERE status = 'pending'");
    $pending += (int) DB::scalar("SELECT COUNT(*) FROM move_requests WHERE status = 'pending'");
} catch (\Throwable $e) {
    $pending = 0;
}
$groups = [
    '概览' => [
        ['admin', '控制台', null],
    ],
    '站点' => [
        ['admin.settings', '站点设置', null],
        ['admin.nav', '导航菜单', null],
        ['admin.forums', '版块管理', null],
        ['admin.words', '敏感词库', null],
    ],
    '内容' => [
        ['admin.events', '待办中心', $pending ?: null],
        ['admin.content', '内容管理', null],
        ['admin.recycle', '回收站', null],
    ],
    '成员' => [
        ['admin.users', '用户管理', null],
        ['admin.groups', '用户组', null],
    ],
    '运营' => [],
    '系统' => [
        ['admin.audit', '审计日志', null],
        ['admin.plugins', '插件管理', null],
        ['admin.maintenance', '维护工具', null],
    ],
];
// 启用的插件如果声明了 admin（plugin.json 的 admin.title），就在侧栏「运营」下挂入口
try {
    foreach (\Core\Plugin::all() as $p) {
        if (! $p['enabled'] || empty($p['admin']['title'])) {
            continue;
        }
        $groups['运营'][] = ['admin.plugin&slug=' . $p['slug'], (string) $p['admin']['title'], null];
    }
} catch (\Throwable $e) {
    // 插件目录不可读时忽略，不影响后台其它页面
}
if ($groups['运营'] === []) {
    unset($groups['运营']);
}
// 版本更新与安装：比当前程序新就提醒一声；升级包、主题包、插件包的上传安装也都在这一页
$groups['系统'] = array_merge([['admin.update', '更新与安装', null]], $groups['系统']);
$permOf = [
    'admin' => 'admin.access',
    'admin.events' => 'moderation.queue',
    'admin.moderation' => 'moderation.queue',
    'admin.content' => 'admin.content',
    'admin.recycle' => 'admin.content',
    'admin.reports' => 'moderation.queue',
    'admin.forums' => 'admin.forum',
    'admin.words' => 'admin.settings',
    'admin.settings' => 'admin.settings',
    'admin.nav' => 'admin.settings',
    // 更新与安装页：程序升级或扩展安装任一权限（默认都只有创始人）就能看到入口
    'admin.update' => ['system.upgrade', 'system.extensions'],
    'admin.users' => 'admin.user',
    'admin.groups' => 'admin.user',
    'admin.audit' => 'admin.audit',
    'admin.plugins' => 'admin.settings',
    'admin.maintenance' => 'admin.maintenance',
];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#4F72A8">
<title><?= Util::e($_title) ?> · 管理后台 · <?= Util::e($siteName) ?></title>
<?php $favicon = \Core\Branding::url('favicon'); $logo = \Core\Branding::url('logo'); ?>
<link rel="icon" href="<?= Util::e($favicon) ?>"<?= str_ends_with($favicon, '.svg') ? ' type="image/svg+xml"' : '' ?>>
<link rel="stylesheet" href="<?= Util::e(Util::asset('assets/app.css')) ?>">
<!-- 后台固定经典蓝：刻意不加载主题 style.css，前台主题不影响管理后台 -->
<link rel="stylesheet" href="<?= Util::e(Util::asset('assets/admin.css')) ?>">
</head>
<body class="admin-body">
<div class="admin-layout">
  <aside class="aside">
    <a class="brand" href="index.php">
      <?php if ($logo !== ''): ?>
        <img class="brand-img" src="<?= Util::e($logo) ?>" alt="">
      <?php else: ?>
        <span class="mark">叙</span>
      <?php endif ?>
      <span><?= Util::e($siteName) ?></span>
    </a>
    <nav class="anav">
      <?php foreach ($groups as $gname => $items): ?>
        <?php
        // 菜单项的权限可以是一个键，也可以是多个键（任一满足即可）
        $visible = array_filter($items, static function (array $i) use ($permOf, $me) {
            foreach ((array) ($permOf[$i[0]] ?? 'admin.access') as $permKey) {
                if (Perm::can($me, $permKey)) {
                    return true;
                }
            }
            return false;
        });
        if (empty($visible)) continue;
        ?>
        <div class="g"><?= Util::e($gname) ?></div>
        <?php foreach ($visible as $item): ?>
          <?php
          // 插件入口带 slug 参数，不能只比对路由名
          $on = $r === $item[0]
              || ($r === 'admin.plugin' && str_contains($item[0], 'slug=' . (string) ($_GET['slug'] ?? '')));
          ?>
          <?php // 导航项可能来自插件/自定义项，路由串一律转义：直接拼进 href 会成为属性注入点 ?>
          <a href="index.php?r=<?= Util::e($item[0]) ?>" class="<?= $on ? 'on' : '' ?>">
            <?= Util::e($item[1]) ?>
            <?php if (! empty($item[2])): ?><span class="badge"><?= (int) $item[2] ?></span><?php endif ?>
          </a>
        <?php endforeach ?>
      <?php endforeach ?>
    </nav>
    <div class="aside-foot">
      <a href="index.php">← 返回前台</a>
      <a class="afoot-brand" href="<?= Util::e(NUCTALK_HOME) ?>" target="_blank" rel="noopener"><?= Util::e(NUCTALK_FULL_NAME) ?> v<?= Util::e(NUCTALK_VERSION) ?></a>
    </div>
  </aside>

  <div class="main">
    <header class="main-top">
      <span><?= Util::e($_title) ?></span>
      <span class="muted small"><?= Util::e($me['username'] ?? '') ?> · <?= Util::e(Perm::label($me['role'] ?? 'member')) ?></span>
    </header>
    <div class="main-body">
      <?= $_content ?>
    </div>
  </div>
</div>
<div id="flash-data" hidden data-flash="<?= Util::e((string) ($_flash ?? '')) ?>" data-type="<?= ! empty($_flashType) ? Util::e((string) $_flashType) : 'ok' ?>"></div>
<script src="<?= Util::e(Util::asset('assets/app.js')) ?>"></script>
</body>
</html>
