<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var array $forum @var array $threads @var string $pg */
use Core\Util;
use Core\Perm;
$me = \Core\Auth::user();
// 游客是否允许点开会员主页（后台「用户组 → 查看用户主页」）；关掉后作者名不再出链接。
$canProfile = Perm::can($me, 'user.view');
?>
<div class="crumb">
  <a href="index.php">首页</a><span class="sp">»</span><span><?= Util::e($forum['name']) ?></span>
</div>

<?php if (\App\Forum::isClosed((int) $forum['id'])): ?>
  <div class="fgate-note is-closed">
    <span><b>本版已关闭</b>：可以浏览，但不能发新主题或回复。</span>
    <?php if (\App\Forum::bypassClosed($me)): ?>
      <span class="faint">· 管理员与创始人不受限制</span>
    <?php endif ?>
  </div>
<?php endif ?>

<section class="panel">
  <div class="tbar">
    <div style="min-width:0">
      <h1><?= Util::e($forum['name']) ?></h1>
      <div class="tmeta">
        <span>主题 <b><?= number_format((int) $forum['thread_count']) ?></b></span>
        <span>帖子 <b><?= number_format((int) $forum['post_count']) ?></b></span>
        <?php $mods = \App\Forum::moderatorNames((int) $forum['id']); ?>
        <?php if ($mods): ?>
          <span class="fmods"><b>版主</b> <?php
            $links = [];
            foreach ($mods as $m) {
              $uid = (int) ($m['id'] ?? 0);
              if ($uid <= 0) continue;
              $name = Util::e((string) ($m['username'] ?? ''));
              $links[] = $canProfile
                  ? '<a class="mod-link" href="index.php?r=user.profile&id=' . $uid . '">' . $name . '</a>'
                  : '<span class="mod-link">' . $name . '</span>';
            }
            echo implode('、', $links);
          ?></span>
        <?php endif ?>
        <span><?= Util::e($forum['description'] ?? '') ?></span>
      </div>
    </div>
    <?php if ($me && Perm::can($me, 'thread.create', (int) $forum['id'])): ?>
      <div class="tacts">
        <a class="btn btn-primary" href="index.php?r=thread.create&forum_id=<?= (int) $forum['id'] ?>">发新主题</a>
      </div>
    <?php endif ?>
  </div>

  <?php
  // 站长给本版配了「可发帖的用户组」时，把规则写在版块头上，
  // 免得会员找不到「发新主题」按钮还以为是 bug。
  $gate = \App\Forum::postGate((int) $forum['id']);
  ?>
  <?php if ($gate !== null): ?>
    <div class="fgate-note">
      <?php if ($gate): ?>
        <span>本版发帖权限：仅 <?= Util::e(implode('、', array_values($gate))) ?> 可以发新主题与回复</span>
      <?php else: ?>
        <span>本版为只读版块：只有管理员与创始人可以发帖</span>
      <?php endif ?>
      <?php if ($me && \App\Forum::postGateBlocks($me, (int) $forum['id'])): ?>
        <span class="faint">· 你所在的用户组不在名单里</span>
      <?php endif ?>
    </div>
  <?php endif ?>

  <?= \Core\Hook::apply('forum.above_list', '') ?>

  <?php
  // 3.5.1：主题排序切换。置顶永远在最前，这里只切非置顶主题的排法。
  $sortCur = (string) ($sort ?? 'last');
  $sortDefs = [
      'last'     => '最后回复',
      'created'  => '最新发布',
      'replies'  => '回复最多',
      'featured' => '精华优先',
  ];
  $sortBase = $_GET;
  unset($sortBase['sort'], $sortBase['page']);
  ?>
  <div class="tsort">
    <span class="tsort-lab">排序</span>
    <?php foreach ($sortDefs as $sk => $sl): ?>
      <?php $q = array_merge($sortBase, ['r' => 'forum.view', 'id' => (int) $forum['id'], 'sort' => $sk]); ?>
      <a href="index.php?<?= Util::e(http_build_query($q)) ?>" class="<?= $sortCur === $sk ? 'on' : '' ?>"><?= Util::e($sl) ?></a>
    <?php endforeach ?>
  </div>

  <div class="tlist">
    <div class="tlist-head">
      <span>标题</span><span class="au">作者</span><span class="n">回复</span><span class="n">浏览</span><span>最后回复</span>
    </div>
    <?php $splitDone = false; $shownPin = false; ?>
    <?php foreach ($threads as $t): ?>
      <?php
      // 置顶主题与普通主题之间插一条分隔，免得一串置顶之后直接接普通帖、看着像同一类东西。
      // 只在「本页出现过置顶」且「后面还有普通帖」时插一次；整页都是普通帖则不插。
      $pinScope = (string) ($t['pin_scope'] ?? ((int) ($t['is_pinned'] ?? 0) === 1 ? 'forum' : 'none'));
      if ($pinScope !== 'none') {
          $shownPin = true;
      } elseif ($shownPin && ! $splitDone) {
          $splitDone = true;
          ?>
          <div class="tlist-split"><span>以下为普通主题 · 按<?= Util::e($sortDefs[$sortCur] ?? '最后回复') ?>排序</span></div>
          <?php
      }
      ?>
      <div class="tlist-row">
        <span class="tt">
          <?= \App\Forum::badgeHtml($t) ?>
          <?php if ($pinScope !== 'none'): ?>
            <em class="tag <?= \App\Forum::pinClass($pinScope) ?>"><?= Util::e(\App\Forum::pinLabel($pinScope)) ?></em>
          <?php endif ?>
          <?php if ($t['is_locked']): ?><em class="tag tag-lock">锁定</em><?php endif ?>
          <?= \Core\Hook::apply('thread.badges', '', ['thread' => $t]) ?>
          <a href="index.php?r=thread.view&id=<?= (int) $t['id'] ?>"<?php
            $tcls = trim((! empty($t['highlight']) ? 'hi-' . (string) $t['highlight'] : '')
                . (! empty($t['title_bold']) ? ' is-bold' : ''));
            echo $tcls !== '' ? ' class="' . Util::e($tcls) . '"' : '';
          ?>><?= Util::e($t['title']) ?></a>
        </span>
        <?php if ($canProfile): ?>
        <a class="au" href="index.php?r=user.profile&id=<?= (int) ($t['user_id'] ?? 0) ?>"
           title="查看 <?= Util::e($t['author']) ?> 的个人主页"><?= Util::e($t['author']) ?></a>
        <?php else: ?>
        <span class="au"><?= Util::e($t['author']) ?></span>
        <?php endif ?>
        <span class="n"><?= (int) $t['reply_count'] ?></span>
        <span class="n"><?= (int) $t['view_count'] ?></span>
        <span class="tm"><?= Util::timeAgo($t['last_post_at']) ?></span>
        <?php /* 手机端列表：隐藏桌面列，改在标题下方显示一行元信息（桌面端 CSS 不显示本行） */ ?>
        <div class="tmeta-m">
          <span class="tmeta-av" aria-hidden="true"><?= Util::e(mb_substr((string) $t['author'], 0, 1)) ?></span>
          <?php if ($canProfile): ?>
          <a class="tmeta-au" href="index.php?r=user.profile&id=<?= (int) ($t['user_id'] ?? 0) ?>"><?= Util::e($t['author']) ?></a>
          <?php else: ?>
          <span class="tmeta-au"><?= Util::e($t['author']) ?></span>
          <?php endif ?>
          <span class="sep" aria-hidden="true">·</span>
          <span class="tmeta-tm"><?= Util::timeAgo($t['last_post_at']) ?></span>
          <span class="tmeta-rep"><b><?= (int) $t['reply_count'] ?></b> 回复</span>
        </div>
      </div>
    <?php endforeach ?>
    <?php if (empty($threads)): ?>
      <div class="empty"><b>这个版块还没有主题</b>成为第一个发帖的人。</div>
    <?php endif ?>
  </div>

  <?= $pg ?>
</section>
