<?php
if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}
/** @var string $_title @var string $_content @var array|null $_me @var string|null $_flash */
use Core\Util;
use Core\Perm;
use Core\Schema;
use Core\Avatar;
use Core\Icon;

$siteName = Schema::setting('site.name', '叙核 NucTalk');
$siteDesc = Schema::setting('site.description', '一个清爽的中文社区');
$siteKeywords = Schema::setting('site.keywords', '');
$pageDesc = trim((string) ($_desc ?? '')) !== '' ? trim((string) $_desc) : $siteDesc;
$pageDesc = mb_substr(preg_replace('/\s+/u', ' ', $pageDesc) ?? $pageDesc, 0, 160);

$announcement = Schema::setting('site.announcement', '');
$annStyle = Schema::setting('site.announcement_style', 'slim');
if (! in_array($annStyle, ['slim', 'card', 'banner'], true)) {
    $annStyle = 'slim';
}
$annHash = $announcement !== '' ? substr(md5($announcement), 0, 12) : '';
$showAnn = $annHash !== '' && (string) ($_SESSION['ann_dismissed'] ?? '') !== $annHash;

$me = $_me ?? null;
$regOpen = Schema::setting('register.enabled', '1') === '1';
$unread = $me ? \App\Forum::unreadCount((int) $me['id']) : 0;
$msgUnread = $me ? \App\Message::unreadCount((int) $me['id']) : 0;
$allUnread = $unread + $msgUnread;
$muteNote = null;
if ($me) {
    $muteRows = \App\Penalty::active((int) $me['id'], 'mute', null);
    $muteNote = $muteRows[0] ?? null;
}

$canonical = (string) ($_SERVER['REQUEST_URI'] ?? '');
if ($canonical === '' || $canonical[0] !== '/') {
    $canonical = \Core\Util::url('index.php');
}
$r = (string) ($_GET['r'] ?? 'home');
if ($r === '') $r = 'home';
$on = static fn (array $keys): string => in_array($r, $keys, true) ? 'on' : '';
$q = (string) ($_GET['q'] ?? '');
$isAdmin = $me && Perm::can($me, 'admin.access');
$navItems = \App\Nav::items($me);
$icp = trim(Schema::setting('site.icp', ''));
$police = trim(Schema::setting('site.police', ''));
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#F4F7FE">
<title><?= Util::e($_title) ?> · <?= Util::e($siteName) ?></title>
<meta name="description" content="<?= Util::e($pageDesc) ?>">
<?php if ($siteKeywords !== ''): ?><meta name="keywords" content="<?= Util::e($siteKeywords) ?>"><?php endif ?>
<link rel="canonical" href="<?= Util::e($canonical) ?>">
<meta property="og:type" content="<?= $r === 'thread.view' ? 'article' : 'website' ?>">
<meta property="og:site_name" content="<?= Util::e($siteName) ?>">
<meta property="og:title" content="<?= Util::e($_title) ?> · <?= Util::e($siteName) ?>">
<meta property="og:description" content="<?= Util::e($pageDesc) ?>">
<meta name="twitter:card" content="summary">
<link rel="alternate" type="application/rss+xml" title="<?= Util::e($siteName) ?> 最新主题" href="index.php?r=rss">
<?php $favicon = \Core\Branding::url('favicon'); $logo = \Core\Branding::url('logo'); ?>
<link rel="icon" href="<?= Util::e($favicon) ?>"<?= str_ends_with($favicon, '.svg') ? ' type="image/svg+xml"' : '' ?>>
<link rel="stylesheet" href="<?= Util::e(Util::asset('assets/app.css')) ?>">
<?php if ($__themeCss = \Core\Theme::stylesheet()): ?>
<link rel="stylesheet" href="<?= Util::e($__themeCss) ?>">
<?php endif ?>
</head>
<body class="nv-body">

<?php if ($showAnn && $annStyle !== 'card'): ?>
<div class="nv-ann<?= $annStyle === 'banner' ? ' nv-ann-banner' : '' ?>" id="announcement" data-ann-hash="<?= $annHash ?>">
  <div class="nv-ann-in">
    <span class="nv-ann-ico"><?= Icon::svg('bell', 13) ?></span>
    <span class="nv-ann-t"><?= Util::e($announcement) ?></span>
    <button type="button" aria-label="关闭公告" title="关闭公告"><?= Icon::svg('close', 12) ?></button>
  </div>
</div>
<?php endif ?>

<header class="nv-hd">
  <div class="nv-hd-in">
    <a class="nv-brand" href="index.php" aria-label="返回首页">
      <?php if ($logo !== ''): ?>
        <img class="nv-logo" src="<?= Util::e($logo) ?>" alt="<?= Util::e($siteName) ?>">
      <?php else: ?>
        <span class="nv-mark" aria-hidden="true">
          <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="#fff" stroke-width="1.7" stroke-linecap="round">
            <path d="M2.6 5.6h10.8M2.6 10.4h10.8"/><circle cx="6.1" cy="5.6" r="1.7" fill="#fff" stroke="none"/><circle cx="10.4" cy="10.4" r="1.7" fill="#fff" stroke="none"/>
          </svg>
        </span>
      <?php endif ?>
      <span class="nv-word"><?= Util::e($siteName) ?></span>
    </a>

    <nav class="nv-nav" aria-label="主导航">
      <?php foreach ($navItems as $navItem): ?>
        <a class="<?= \App\Nav::matches($navItem, $r) ? 'on' : '' ?>" href="<?= Util::e($navItem['href']) ?>"<?= $navItem['new'] ? ' target="_blank" rel="noopener nofollow"' : '' ?>><?= Util::e($navItem['label']) ?></a>
      <?php endforeach ?>
      <?php if ($isAdmin): ?>
        <a class="<?= $on(['admin', 'admin.dashboard', 'admin.settings', 'admin.nav', 'admin.forums', 'admin.users', 'admin.groups',
                          'admin.content', 'admin.events', 'admin.words', 'admin.audit',
                          'admin.plugins', 'admin.maintenance']) ?>" href="index.php?r=admin">管理</a>
      <?php endif ?>
    </nav>

    <div class="nv-hd-r">
      <form class="nv-search" method="get" action="index.php" role="search">
        <input type="hidden" name="r" value="search">
        <span class="nv-search-ico" aria-hidden="true"><?= Icon::svg('search', 14) ?></span>
        <input type="search" name="q" value="<?= Util::e($q) ?>" placeholder="搜索主题、作者或标签" aria-label="站内搜索" autocomplete="off">
      </form>
      <a class="nv-icon-btn nv-search-btn" href="index.php?r=search" title="搜索" aria-label="站内搜索"><?= Icon::svg('search', 17) ?></a>

      <?php if ($me): ?>
        <details class="nv-menu">
          <summary class="nv-icon-btn" title="通知与私信" aria-label="通知与私信">
            <?= Icon::svg('bell', 17) ?>
            <?php if ($allUnread): ?><b class="nv-dot"><?= $allUnread > 99 ? '99+' : $allUnread ?></b><?php endif ?>
          </summary>
          <div class="nv-menu-panel">
            <a href="index.php?r=notifications"><span class="nv-mi"><?= Icon::svg('bell', 14) ?></span>通知<?php if ($unread): ?><b class="nv-badge"><?= $unread > 99 ? '99+' : $unread ?></b><?php endif ?></a>
            <a href="index.php?r=messages"><span class="nv-mi"><?= Icon::svg('mail', 14) ?></span>私信<?php if ($msgUnread): ?><b class="nv-badge"><?= $msgUnread > 99 ? '99+' : $msgUnread ?></b><?php endif ?></a>
            <a href="index.php?r=user.settings"><span class="nv-mi"><?= Icon::svg('settings', 14) ?></span>设置</a>
          </div>
        </details>
        <a class="nv-ava" href="index.php?r=user.profile&id=<?= (int) $me['id'] ?>" title="<?= Util::e($me['username']) ?> 的个人主页">
          <?= Avatar::img($me, 32) ?>
        </a>
        <a class="nv-icon-btn nv-out" href="index.php?r=user.logout" title="退出登录" aria-label="退出登录"
           onclick="return confirm('确定要退出登录吗？')"><?= Icon::svg('power', 16) ?></a>
      <?php else: ?>
        <a class="nv-btn nv-btn-ghost" href="index.php?r=user.login">登录</a>
        <?php if ($regOpen): ?>
          <a class="nv-btn nv-btn-primary" href="index.php?r=user.register">注册</a>
        <?php endif ?>
      <?php endif ?>
    </div>
  </div>
</header>

<?= \Core\Hook::apply('layout.after_header', '') ?>

<main class="nv-main">
  <?php if ($muteNote): ?>
    <div class="nv-mute">
      <?= Icon::svg('eyeoff', 14) ?>
      <span>你正在被禁言，<?= Util::e(\App\Penalty::remainText($muteNote)) === '永久' ? '永久生效' : '剩余 ' . Util::e(\App\Penalty::remainText($muteNote)) ?>。原因：<?= Util::e((string) $muteNote['reason']) ?>　<a href="index.php?r=user.penalty">查看记录</a></span>
    </div>
  <?php endif ?>
  <?php if ($showAnn && $annStyle === 'card'): ?>
    <div class="nv-ann-card" id="announcement" data-ann-hash="<?= $annHash ?>">
      <span class="nv-tag">公告</span>
      <span class="nv-ann-t"><?= Util::e($announcement) ?></span>
      <button type="button" aria-label="关闭公告" title="关闭公告"><?= Icon::svg('close', 12) ?></button>
    </div>
  <?php endif ?>
  <?= $_content ?>
</main>

<?= \Core\Hook::apply('layout.before_footer', '') ?>

<footer class="nv-ft">
  <div class="nv-ft-in">
    <div class="nv-ft-brand">
      <a class="nv-brand nv-brand-ft" href="index.php">
        <span class="nv-mark nv-mark-sm" aria-hidden="true">
          <svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="#fff" stroke-width="1.7" stroke-linecap="round">
            <path d="M2.6 5.6h10.8M2.6 10.4h10.8"/><circle cx="6.1" cy="5.6" r="1.7" fill="#fff" stroke="none"/><circle cx="10.4" cy="10.4" r="1.7" fill="#fff" stroke="none"/>
          </svg>
        </span>
        <span class="nv-word"><?= Util::e($siteName) ?></span>
      </a>
      <p><?= Util::e($siteDesc) ?></p>
      <p class="nv-ft-copy">© <?= date('Y') ?> <?= Util::e($siteName) ?></p>
    </div>
    <div class="nv-ft-col">
      <b>浏览</b>
      <a href="index.php">首页</a>
      <a href="index.php?r=latest">最新主题</a>
      <a href="index.php?r=hot">热门讨论</a>
      <a href="index.php?r=tags">全部标签</a>
    </div>
    <div class="nv-ft-col">
      <b>发现</b>
      <a href="index.php?r=featured">精华内容</a>
      <a href="index.php?r=following">我的关注</a>
      <a href="index.php?r=search">站内搜索</a>
      <a href="index.php?r=tags">全部标签</a>
    </div>
    <div class="nv-ft-col">
      <b>订阅</b>
      <a href="index.php?r=rss">RSS 订阅</a>
      <a href="index.php?r=sitemap">站点地图</a>
      <?php if ($icp !== ''): ?><a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener nofollow"><?= Util::e($icp) ?></a><?php endif ?>
      <?php if ($police !== ''): ?><a href="https://beian.mps.gov.cn/" target="_blank" rel="noopener nofollow"><?= Util::e($police) ?></a><?php endif ?>
    </div>
  </div>
  <div class="nv-ft-btm">
    <span>© <?= date('Y') ?> <?= Util::e($siteName) ?> · 保留所有权利</span>
    <span class="nv-ft-meta">由 <a href="<?= Util::e(NUCTALK_HOME) ?>" target="_blank" rel="noopener"><?= Util::e(NUCTALK_FULL_NAME) ?></a> 提供程序 · v<?= Util::e(NUCTALK_VERSION) ?></span>
  </div>

  <?php
  /* 手机页脚：只留「品牌 + 合规入口 + 一行版权」。
     桌面那四列（简介、浏览、发现、订阅）在手机上又长又和底部导航重复，
     整块换成这一份；RSS / 站点地图 / 备案号仍保留（备案号是合规要求）。 */
  ?>
  <div class="nv-ft-m">
    <a class="nv-brand nv-brand-ft" href="index.php">
      <span class="nv-mark nv-mark-sm" aria-hidden="true">
        <svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="#fff" stroke-width="1.7" stroke-linecap="round">
          <path d="M2.6 5.6h10.8M2.6 10.4h10.8"/><circle cx="6.1" cy="5.6" r="1.7" fill="#fff" stroke="none"/><circle cx="10.4" cy="10.4" r="1.7" fill="#fff" stroke="none"/>
        </svg>
      </span>
      <span class="nv-word"><?= Util::e($siteName) ?></span>
    </a>
    <div class="nv-ft-m-links">
      <a href="index.php?r=rss">RSS 订阅</a>
      <a href="index.php?r=sitemap">站点地图</a>
      <?php if ($icp !== ''): ?><a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener nofollow"><?= Util::e($icp) ?></a><?php endif ?>
      <?php if ($police !== ''): ?><a href="https://beian.mps.gov.cn/" target="_blank" rel="noopener nofollow"><?= Util::e($police) ?></a><?php endif ?>
    </div>
    <div class="nv-ft-m-copy">© <?= date('Y') ?> <?= Util::e($siteName) ?> · 由 <a href="<?= Util::e(NUCTALK_HOME) ?>" target="_blank" rel="noopener"><?= Util::e(NUCTALK_FULL_NAME) ?></a> 提供 · v<?= Util::e(NUCTALK_VERSION) ?></div>
  </div>
</footer>

<nav class="bottom-nav" aria-label="移动端导航">
  <a class="<?= $on(['home']) ?>" href="index.php"><span class="i">⌂</span>首页</a>
  <a class="<?= $on(['latest', 'hot', 'featured']) ?>" href="index.php?r=latest"><span class="i">☰</span>发现</a>
  <a href="index.php?r=thread.compose"><span class="i">✎</span>发帖</a>
  <a class="<?= $on(['notifications', 'messages', 'message.view']) ?>" href="index.php?r=notifications"><span class="i">◔</span>消息<?php if ($allUnread): ?><span class="badge"><?= $allUnread > 99 ? '99+' : $allUnread ?></span><?php endif ?></a>
  <a class="<?= $on(['user.settings', 'user.profile']) ?>" href="index.php?r=<?= $me ? 'user.profile&id=' . (int) $me['id'] : 'user.login' ?>"><span class="i">◕</span>我的</a>
</nav>

<div id="flash-data" hidden data-flash="<?= Util::e((string) ($_flash ?? '')) ?>" data-type="<?= ! empty($_flashType) ? Util::e((string) $_flashType) : 'ok' ?>"></div>
<script src="<?= Util::e(Util::asset('assets/app.js')) ?>"></script>
<script>
(function () {
  var fields = document.querySelectorAll('input[type="password"][data-pw-blank]');
  if (!fields.length) return;
  function clear() { for (var i = 0; i < fields.length; i++) fields[i].value = ''; }
  clear();
  document.addEventListener('DOMContentLoaded', clear);
  window.addEventListener('load', clear);
  window.addEventListener('pageshow', clear);
})();
</script>
</body>
</html>
