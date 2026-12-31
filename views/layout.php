<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var string $_title */
/** @var string $_content */
/** @var array|null $_me */
/** @var string|null $_flash */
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
// 公告版式：slim 细条（默认）/ card 内容区卡片 / banner 品牌横幅。
// 关闭状态记在会话里（按公告内容哈希）：本次登录内不再弹，换公告文字会重新出现。
$annStyle = Schema::setting('site.announcement_style', 'slim');
if (! in_array($annStyle, ['slim', 'card', 'banner'], true)) {
    $annStyle = 'slim';
}
$annHash = $announcement !== '' ? substr(md5($announcement), 0, 12) : '';
$showAnn = $annHash !== '' && (string) ($_SESSION['ann_dismissed'] ?? '') !== $annHash;
$me = $_me ?? null;
// 站长关掉注册后，页头不再出现「注册」按钮（否则点进去是 403，等于自己挖坑）
$regOpen = Schema::setting('register.enabled', '1') === '1';
$unread = $me ? \App\Forum::unreadCount((int) $me['id']) : 0;
$msgUnread = $me ? \App\Message::unreadCount((int) $me['id']) : 0;
$allUnread = $unread + $msgUnread;
// 全站禁言提示条：只显示「全站范围」的禁言（版块禁言在对应版块里说更有意义）
$muteNote = null;
if ($me) {
    $muteRows = \App\Penalty::active((int) $me['id'], 'mute', null);
    $muteNote = $muteRows[0] ?? null;
}
// canonical 必须是浏览器实际请求的地址：REQUEST_URI 已经包含子目录前缀（如 /bbs/），
// 再经 Util::url() 拼一次 base_url 会得到 /bbs/bbs/index.php...。这里直接用原值。
$canonical = (string) ($_SERVER['REQUEST_URI'] ?? '');
if ($canonical === '' || $canonical[0] !== '/') {
    // 极端情况下 REQUEST_URI 缺失或不是路径（代理传了绝对 URL），退回入口地址
    $canonical = \Core\Util::url('index.php');
}
$r = (string) ($_GET['r'] ?? 'home');
if ($r === '') $r = 'home';
$on = static fn (array $keys): string => in_array($r, $keys, true) ? 'on' : '';
$q = (string) ($_GET['q'] ?? '');
$isAdmin = $me && Perm::can($me, 'admin.access');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#4F72A8">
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
<body>
<?php if ($showAnn && $annStyle !== 'card'): ?>
<div class="announcement <?= $annStyle === 'banner' ? 'ann-banner' : 'ann-slim' ?>" id="announcement" data-ann-hash="<?= $annHash ?>">
  <div class="ann-in">
    <span class="ann-sp" aria-hidden="true"></span>
    <span class="ann-center">
      <span class="ann-ico"><?= Icon::svg('bell', 13) ?></span>
      <span class="ann-text"><?= Util::e($announcement) ?></span>
    </span>
    <button type="button" aria-label="关闭公告" title="关闭公告"><?= Icon::svg('close', 12) ?></button>
  </div>
</div>
<?php endif ?>

<header class="hd">
  <div class="hd-in">
    <a class="logo" href="index.php" aria-label="返回首页">
      <?php if ($logo !== ''): ?>
        <img class="brand-img" src="<?= Util::e($logo) ?>" alt="<?= Util::e($siteName) ?>">
      <?php else: ?>
        <span class="mark">
          <svg width="15" height="15" viewBox="0 0 16 16" fill="none" stroke="#fff" stroke-width="1.6" stroke-linecap="round" aria-hidden="true">
            <path d="M2.5 5.5h11M2.5 10.5h11"/><circle cx="6" cy="5.5" r="1.6" fill="#fff" stroke="none"/><circle cx="10.5" cy="10.5" r="1.6" fill="#fff" stroke="none"/>
          </svg>
        </span>
      <?php endif ?>
      <span class="word"><?= Util::e($siteName) ?></span>
    </a>

    <nav class="hnav" aria-label="主导航">
      <?php
      // 菜单项来自后台「导航菜单」：站内功能 / 帖子链接 / 站外链接。
      // 管理入口不参与配置，永远追加在最后，且只给管理员看。
      foreach (\App\Nav::items($me) as $navItem): ?>
        <a class="<?= \App\Nav::matches($navItem, $r) ? 'on' : '' ?>" href="<?= Util::e($navItem['href']) ?>"<?= $navItem['new'] ? ' target="_blank" rel="noopener nofollow"' : '' ?>><?= Util::e($navItem['label']) ?></a>
      <?php endforeach ?>
      <?php if ($isAdmin): ?>
        <a class="<?= $on(['admin', 'admin.dashboard', 'admin.settings', 'admin.nav', 'admin.forums', 'admin.users', 'admin.groups',
                          'admin.content', 'admin.events', 'admin.words', 'admin.audit',
                          'admin.plugins', 'admin.maintenance']) ?>" href="index.php?r=admin">管理</a>
      <?php endif ?>
    </nav>

    <form class="hsearch" method="get" action="index.php" role="search">
      <input type="hidden" name="r" value="search">
      <input type="search" name="q" value="<?= Util::e($q) ?>" placeholder="搜索主题、作者或标签" aria-label="站内搜索" autocomplete="off">
      <button type="submit" aria-label="搜索"><?= Icon::svg('search', 13) ?></button>
    </form>

    <div class="hr">
      <?php if ($me): ?>
        <details class="hmenu">
          <summary class="hicon" title="通知与私信" aria-label="通知与私信">
            <?= Icon::svg('bell', 17) ?>
            <?php if ($allUnread): ?><b class="num"><?= $allUnread > 99 ? '99+' : $allUnread ?></b><?php endif ?>
          </summary>
          <div class="hmenu-panel">
            <a href="index.php?r=notifications">
              <span class="mi"><?= Icon::svg('bell', 14) ?></span>通知
              <?php if ($unread): ?><b class="num"><?= $unread > 99 ? '99+' : $unread ?></b><?php endif ?>
            </a>
            <a href="index.php?r=messages">
              <span class="mi"><?= Icon::svg('mail', 14) ?></span>私信
              <?php if ($msgUnread): ?><b class="num"><?= $msgUnread > 99 ? '99+' : $msgUnread ?></b><?php endif ?>
            </a>
            <!-- 手机端页头的退出按钮被隐藏，这里保留一个入口（铃铛下拉里） -->
            <a href="index.php?r=user.logout" onclick="return confirm('确定要退出登录吗？')">
              <span class="mi"><?= Icon::svg('power', 14) ?></span>退出登录
            </a>
          </div>
        </details>
        <a class="havatar" href="index.php?r=user.profile&id=<?= (int) $me['id'] ?>"
           title="<?= Util::e($me['username']) ?> 的个人主页">
          <?= Avatar::img($me, 30) ?>
        </a>
        <a class="hicon hlogout" href="index.php?r=user.logout" title="退出登录" aria-label="退出登录"
           onclick="return confirm('确定要退出登录吗？')"><?= Icon::svg('power', 16) ?></a>
      <?php else: ?>
        <a class="btn btn-sm btn-ghost" href="index.php?r=user.login">登录</a>
        <?php if ($regOpen): ?>
        <a class="btn btn-sm btn-primary" href="index.php?r=user.register">注册</a>
        <?php endif ?>
      <?php endif ?>
    </div>
  </div>
</header>

<?= \Core\Hook::apply('layout.after_header', '') ?>

<main class="wrap site-main">
  <?php if ($muteNote): ?>
    <div class="mute-bar">
      <?= Icon::svg('eyeoff', 13) ?>
      <span>
        你正在被禁言，<?= Util::e(\App\Penalty::remainText($muteNote)) === '永久' ? '永久生效' : '剩余 ' . Util::e(\App\Penalty::remainText($muteNote)) ?>。
        原因：<?= Util::e((string) $muteNote['reason']) ?>　
        <a href="index.php?r=user.penalty">查看记录</a>
      </span>
    </div>
  <?php endif ?>
  <?php if ($showAnn && $annStyle === 'card'): ?>
  <div class="announcement ann-card" id="announcement" data-ann-hash="<?= $annHash ?>">
    <span class="ann-tag">公告</span>
    <span class="ann-text"><?= Util::e($announcement) ?></span>
    <button type="button" aria-label="关闭公告" title="关闭公告"><?= Icon::svg('close', 12) ?></button>
  </div>
  <?php endif ?>
  <?= $_content ?>
</main>

<?= \Core\Hook::apply('layout.before_footer', '') ?>

<footer class="site-footer">
  <div class="wrap">
    <span class="fcopy">
      © <?= date('Y') ?> <?= Util::e($siteName) ?> · <?= Util::e($siteDesc) ?>
      <?php
      // 备案号：后台「站点设置」里填了才显示，留空整段不输出
      $icp = trim(Schema::setting('site.icp', ''));
      $police = trim(Schema::setting('site.police', ''));
      ?>
      <?php if ($icp !== ''): ?>
        <a class="frec" href="https://beian.miit.gov.cn/" target="_blank" rel="noopener nofollow"><?= Util::e($icp) ?></a>
      <?php endif ?>
      <?php if ($police !== ''): ?>
        <a class="frec" href="https://beian.mps.gov.cn/" target="_blank" rel="noopener nofollow"><?= Util::e($police) ?></a>
      <?php endif ?>
    </span>
    <span class="links">
      <a href="index.php?r=rss">RSS</a>
      <a href="index.php?r=sitemap">站点地图</a>
      <span class="fbrand">由 <a href="<?= Util::e(NUCTALK_HOME) ?>" target="_blank" rel="noopener"><b><?= Util::e(NUCTALK_FULL_NAME) ?></b></a> 提供程序 · v<?= Util::e(NUCTALK_VERSION) ?></span>
    </span>
  </div>
</footer>

<nav class="bottom-nav" aria-label="移动端导航">
  <a class="<?= $on(['home']) ?>" href="index.php"><?= Icon::nav('home') ?><span>首页</span></a>
  <a class="<?= $on(['latest', 'hot', 'featured']) ?>" href="index.php?r=latest"><?= Icon::nav('compass') ?><span>发现</span></a>
  <a href="index.php?r=thread.compose"><?= Icon::nav('edit') ?><span>发帖</span></a>
  <a class="<?= $on(['notifications', 'messages', 'message.view']) ?>" href="index.php?r=notifications"><?= Icon::nav('chat') ?><span>消息</span><?php if ($allUnread): ?><span class="badge"><?= $allUnread > 99 ? '99+' : $allUnread ?></span><?php endif ?></a>
  <a class="<?= $on(['user.settings', 'user.profile']) ?>" href="index.php?r=<?= $me ? 'user.profile&id=' . (int) $me['id'] : 'user.login' ?>"><?= Icon::nav('user') ?><span>我的</span></a>
</nav>

<div id="flash-data" hidden data-flash="<?= Util::e((string) ($_flash ?? '')) ?>" data-type="<?= ! empty($_flashType) ? Util::e((string) $_flashType) : 'ok' ?>"></div>
<script src="<?= Util::e(Util::asset('assets/app.js')) ?>"></script>
<script>
// 手机浏览器常在页面加载后把已保存的密码自动填进密码框（当前密码以圆点形式露出来）。
// 需要保持空白的表单统一标记 data-pw-blank，这里在初始化阶段清空，登录页不标记所以不受影响。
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
