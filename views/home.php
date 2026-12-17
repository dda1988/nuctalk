<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var array $tree @var array $latest @var array $stats @var array $tags @var array $todayByForum */
use Core\Util;

// 游客有没有「查看会员主页」的权限（后台用户组可关）；关掉后版主名不挂链接。
$canProfile = \Core\Perm::can(\Core\Auth::user(), 'user.view');

/** 版块图标：取 forums.icon，缺省按 slug 猜一个 */
$iconOf = static function (array $f): string {
    $icon = trim((string) ($f['icon'] ?? ''));
    $known = ['chat', 'tech', 'qa', 'notice', 'resource', 'photo', 'music', 'movie', 'game', 'food',
              'travel', 'sport', 'pet', 'job', 'study', 'finance', 'car', 'health', 'market', 'admin'];
    if (in_array($icon, $known, true)) return $icon;
    $slug = strtolower((string) ($f['slug'] ?? ''));
    $map = ['chat' => 'chat', 'tech' => 'tech', 'support' => 'qa', 'notice' => 'notice', 'announce' => 'notice'];
    return $map[$slug] ?? 'chat';
};
/** 版主名字链到用户主页；数据项形如 ['id'=>12,'username'=>'老周']。 */
$modLinks = static function (array $mods, int $limit = 3) use ($canProfile): string {
    $out = [];
    foreach (array_slice($mods, 0, $limit) as $m) {
        $uid = (int) ($m['id'] ?? 0);
        if ($uid <= 0) continue;
        $name = Util::e((string) ($m['username'] ?? ''));
        $out[] = $canProfile
            ? '<a class="mod-link" href="index.php?r=user.profile&id=' . $uid . '">' . $name . '</a>'
            : '<span class="mod-link">' . $name . '</span>';
    }
    return implode('、', $out);
};
$forumCount = 0;
foreach ($tree as $c) {
    foreach ($c['children'] as $f) {
        $forumCount++;
    }
}
?>
<div class="crumb">
  <a href="index.php">首页</a><span class="sp">»</span><span>全部版块</span>
</div>

<?= \Core\Hook::apply('home.above', '') ?>

<div class="stats">
  <span>今日 <b><?= (int) $stats['today'] ?></b> 帖</span><span class="sep">|</span>
  <span>主题 <b><?= number_format((int) $stats['threads']) ?></b></span><span class="sep">|</span>
  <span>帖子 <b><?= number_format((int) $stats['posts']) ?></b></span><span class="sep">|</span>
  <span>会员 <b><?= number_format((int) $stats['users']) ?></b></span>
  <?php if (! empty($latest)): ?>
    <span class="tail">
      <a href="index.php?r=thread.view&id=<?= (int) $latest[0]['id'] ?>">最新：<b><?= Util::e($latest[0]['title']) ?></b></a>
    </span>
  <?php endif ?>
</div>

<?php if (! empty($tags)): ?>
<div class="tagbar">
  <span class="lab">热门标签</span>
  <?php foreach ($tags as $t): ?>
    <a href="index.php?r=tag.view&id=<?= (int) $t['id'] ?>"><?= Util::e($t['name']) ?><i><?= (int) $t['use_count'] ?></i></a>
  <?php endforeach ?>
  <a class="more" href="index.php?r=tags">全部标签 →</a>
</div>
<?php endif ?>

<?php if (empty($tree)): ?>
  <div class="panel"><div class="empty"><b>还没有版块</b>管理员可以在后台「版块管理」里创建第一个版块。</div></div>
<?php endif ?>

<?= \Core\Hook::apply('forum.above_list', '') ?>

<?php foreach ($tree as $cat): ?>
  <section class="panel forum-panel">
    <div class="sect">
      <span class="n"><?= Util::e($cat['name']) ?></span>
      <span class="r"><?= count($cat['children']) ?> 个版块<?= $cat['description'] ? ' · ' . Util::e($cat['description']) : '' ?></span>
    </div>
    <?php $cols = (int) ($cat['cols'] ?? 0); ?>
    <?php if ($cols >= 2): ?>
      <?php /* 横向排列：分区下版块并排成 2/3/4 格。列数由后台「分区 → 首页外观」决定，
               窄屏在这里降列，不靠站长再配一次移动端。 */ ?>
      <div class="fgrid fg-<?= $cols ?>">
        <?php foreach ($cat['children'] as $f): ?>
          <?php $td = (int) ($todayByForum[(int) $f['id']] ?? 0); ?>
          <div class="fg-item">
            <span class="fg-ico"><span class="ico" style="--ico:url('forum-icons/mask/<?= Util::e($iconOf($f)) ?>.svg')" aria-hidden="true"></span></span>
            <span class="fg-body">
              <a class="fg-name fg-stretch" href="index.php?r=forum.view&id=<?= (int) $f['id'] ?>"><?= Util::e($f['name']) ?></a>
              <?php if (! empty($f['description'])): ?>
                <span class="fg-desc"><?= Util::e($f['description']) ?></span>
              <?php endif ?>
              <span class="fg-meta"><?= (int) $f['thread_count'] ?> 主题 · <?= (int) $f['post_count'] ?> 帖<?php if ($td > 0): ?> · <b class="fg-hot">今日 <?= $td ?></b><?php endif ?></span>
              <?php if (! empty($f['mods'])): ?>
                <span class="fg-mods"><b>版主</b> <?= $modLinks($f['mods']) ?></span>
              <?php endif ?>
            </span>
          </div>
        <?php endforeach ?>
      </div>
      <?php if (empty($cat['children'])): ?>
        <div class="empty">这个分类下还没有版块</div>
      <?php endif ?>
    <?php else: ?>
    <div class="frow fhead">
      <span class="fgap"></span>
      <span class="fmain">版块</span>
      <span class="fstat"><span>主题</span><span>帖数</span><span>今日</span></span>
      <span class="flast">最后发表</span>
    </div>
    <?php foreach ($cat['children'] as $f): ?>
      <div class="frow">
        <a class="ficon" href="index.php?r=forum.view&id=<?= (int) $f['id'] ?>" tabindex="-1" aria-hidden="true">
          <span class="ico" style="--ico:url('forum-icons/mask/<?= Util::e($iconOf($f)) ?>.svg')"></span>
        </a>
        <div class="fmain">
          <a class="fname" href="index.php?r=forum.view&id=<?= (int) $f['id'] ?>"><?= Util::e($f['name']) ?></a>
          <?php if (! empty($f['description'])): ?>
            <div class="fdesc"><?= Util::e($f['description']) ?></div>
          <?php endif ?>
          <div class="fmeta"><?= (int) $f['thread_count'] ?> 主题 · <?= (int) $f['post_count'] ?> 帖 · 今日 <?= (int) ($todayByForum[(int) $f['id']] ?? 0) ?><?php if (! empty($f['last_title'])): ?> · 最后 <?= Util::timeAgo($f['last_post_at']) ?><?php endif ?></div>
          <?php /* 版主独立成行（与网格模式一致）：.fmeta 在桌面端是隐藏的，版主塞在里面桌面看不到 */ ?>
          <?php if (! empty($f['mods'])): ?>
            <div class="fg-mods"><b>版主</b> <?= $modLinks($f['mods']) ?></div>
          <?php endif ?>
        </div>
        <span class="fstat">
          <span><?= number_format((int) $f['thread_count']) ?></span>
          <span><?= number_format((int) $f['post_count']) ?></span>
          <span><?= (int) ($todayByForum[(int) $f['id']] ?? 0) ?></span>
        </span>
        <div class="flast last">
          <?php if (! empty($f['last_title'])): ?>
            <b><a href="index.php?r=thread.view&id=<?= (int) $f['last_thread_id'] ?>"><?= Util::e($f['last_title']) ?></a></b>
            <?php
            // 这里显示的是「最后回复的人」：有回复就是回复者，没有回复才退回主题作者。
            // 两者外观一样，靠 title 说清楚，免得把作者误当成回复人。
            $lastWho = trim((string) ($f['last_user'] ?? ''));
            $lastIsAuthor = (int) ($f['last_is_first'] ?? 1) === 1;
            ?>
            <span class="tm"<?php if ($lastWho !== ''): ?> title="<?= Util::e(($lastIsAuthor ? '主题作者：' : '最后回复：') . $lastWho) ?>"<?php endif ?>><?= Util::timeAgo($f['last_post_at']) ?><?php if ($lastWho !== ''): ?> · <?= Util::e($lastWho) ?><?php endif ?></span>
          <?php else: ?>
            <span class="tm">暂无主题</span>
          <?php endif ?>
        </div>
      </div>
    <?php endforeach ?>
    <?php if (empty($cat['children'])): ?>
      <div class="empty">这个分类下还没有版块</div>
    <?php endif ?>
    <?php endif ?>
  </section>
<?php endforeach ?>
