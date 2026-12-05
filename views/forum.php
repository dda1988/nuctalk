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
?>
<div class="crumb">
  <a href="index.php">首页</a><span class="sp">»</span><span><?= Util::e($forum['name']) ?></span>
</div>

<section class="panel">
  <div class="tbar">
    <div style="min-width:0">
      <h1><?= Util::e($forum['name']) ?></h1>
      <div class="tmeta">
        <span>主题 <b><?= number_format((int) $forum['thread_count']) ?></b></span>
        <span>帖子 <b><?= number_format((int) $forum['post_count']) ?></b></span>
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

  <div class="tlist">
    <div class="tlist-head">
      <span>标题</span><span class="au">作者</span><span class="n">回复</span><span class="n">浏览</span><span>最后回复</span>
    </div>
    <?php foreach ($threads as $t): ?>
      <div class="tlist-row">
        <span class="tt">
          <?= \App\Forum::badgeHtml($t) ?>
          <?php if ($t['is_pinned']): ?><em class="tag tag-pin">置顶</em><?php endif ?>
          <?php if ($t['is_locked']): ?><em class="tag tag-lock">锁定</em><?php endif ?>
          <?= \Core\Hook::apply('thread.badges', '', ['thread' => $t]) ?>
          <a href="index.php?r=thread.view&id=<?= (int) $t['id'] ?>"<?php
            $tcls = trim((! empty($t['highlight']) ? 'hi-' . (string) $t['highlight'] : '')
                . (! empty($t['title_bold']) ? ' is-bold' : ''));
            echo $tcls !== '' ? ' class="' . Util::e($tcls) . '"' : '';
          ?>><?= Util::e($t['title']) ?></a>
        </span>
        <a class="au" href="index.php?r=user.profile&id=<?= (int) ($t['user_id'] ?? 0) ?>"
           title="查看 <?= Util::e($t['author']) ?> 的个人主页"><?= Util::e($t['author']) ?></a>
        <span class="n"><?= (int) $t['reply_count'] ?></span>
        <span class="n"><?= (int) $t['view_count'] ?></span>
        <span class="tm"><?= Util::timeAgo($t['last_post_at']) ?></span>
      </div>
    <?php endforeach ?>
    <?php if (empty($threads)): ?>
      <div class="empty"><b>这个版块还没有主题</b>成为第一个发帖的人。</div>
    <?php endif ?>
  </div>

  <?= $pg ?>
</section>
