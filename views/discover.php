<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var array $threads @var string $pg @var string $mode @var string $title */
use Core\Util;
use Core\Perm;
$me = \Core\Auth::user();
// 游客能不能点开会员主页（后台「用户组 → 查看用户主页」）：关掉后作者名退成纯文字。
$canProfile = Perm::can($me, 'user.view');
// 「热门帖」阈值：回复数到了就在列表里标出来，和帖子顶部的类型图标用同一组设置。
$hotReplies = max(1, (int) \Core\Schema::setting('thread.hot_replies', '20'));
?>
<div class="crumb"><a href="index.php">首页</a><span class="sp">»</span><span><?= Util::e($title) ?></span></div>

<div class="tab-nav">
  <a href="index.php?r=latest" class="<?= $mode === 'latest' ? 'active' : '' ?>">最新发布</a>
  <a href="index.php?r=hot" class="<?= $mode === 'hot' ? 'active' : '' ?>">近期热门</a>
  <a href="index.php?r=featured" class="<?= $mode === 'featured' ? 'active' : '' ?>">精华主题</a>
</div>

<section class="panel">
  <div class="tlist">
    <div class="tlist-head">
      <span>标题</span><span class="au">版块</span><span class="au">作者</span><span class="n">回复</span><span class="n">浏览</span><span>时间</span>
    </div>
    <?php foreach ($threads as $t): ?>
      <?php
      // 置顶范围沿用版块列表那套判定：老库只有 is_pinned，按「本版置顶」解释。
      $pinScope = (string) ($t['pin_scope'] ?? ((int) ($t['is_pinned'] ?? 0) === 1 ? 'forum' : 'none'));
      $isHot = (int) ($t['reply_count'] ?? 0) >= $hotReplies;
      ?>
      <div class="tlist-row">
        <span class="tt">
          <?= \App\Forum::badgeHtml($t) ?>
          <?php if ($pinScope !== 'none'): ?>
            <em class="tag <?= \App\Forum::pinClass($pinScope) ?>"><?= Util::e(\App\Forum::pinLabel($pinScope)) ?></em>
          <?php endif ?>
          <?php if (! empty($t['is_locked'])): ?><em class="tag tag-lock">锁定</em><?php endif ?>
          <?= \Core\Hook::apply('thread.badges', '', ['thread' => $t]) ?>
          <a href="index.php?r=thread.view&id=<?= (int) $t['id'] ?>"<?php
            // 加亮（红/蓝/绿/橙）与加粗是版主在帖内设的，列表里必须跟着显示，
            // 否则「加亮」只在点进帖子后才看得到，排版等于白做。
            $tcls = trim((! empty($t['highlight']) ? 'hi-' . (string) $t['highlight'] : '')
                . (! empty($t['title_bold']) ? ' is-bold' : ''));
            echo $tcls !== '' ? ' class="' . Util::e($tcls) . '"' : '';
          ?>><?= Util::e($t['title']) ?></a>
        </span>
        <a class="au" href="index.php?r=forum.view&id=<?= (int) $t['forum_id'] ?>"
           title="进入版块：<?= Util::e($t['forum_name'] ?? '') ?>"><?= Util::e($t['forum_name'] ?? '') ?></a>
        <?php if ($canProfile): ?>
        <a class="au" href="index.php?r=user.profile&id=<?= (int) $t['user_id'] ?>"
           title="查看 <?= Util::e($t['author']) ?> 的个人主页"><?= Util::e($t['author']) ?></a>
        <?php else: ?>
        <span class="au"><?= Util::e($t['author']) ?></span>
        <?php endif ?>
        <span class="n<?= $isHot ? ' n-hot' : '' ?>"><b><?= (int) $t['reply_count'] ?></b></span>
        <span class="n"><?= (int) $t['view_count'] ?></span>
        <span class="tm"><?= Util::timeAgo($t['last_post_at']) ?></span>
        <?php /* 手机端列表：隐藏桌面列，改在标题下方显示一行元信息（桌面端 CSS 不显示本行） */ ?>
        <div class="tmeta-m">
          <a class="tmeta-f" href="index.php?r=forum.view&id=<?= (int) $t['forum_id'] ?>"><?= Util::e($t['forum_name'] ?? '') ?></a>
          <span class="sep" aria-hidden="true">·</span>
          <span class="tmeta-av" aria-hidden="true"><?= Util::e(mb_substr((string) $t['author'], 0, 1)) ?></span>
          <?php if ($canProfile): ?>
          <a class="tmeta-au" href="index.php?r=user.profile&id=<?= (int) $t['user_id'] ?>"><?= Util::e($t['author']) ?></a>
          <?php else: ?>
          <span class="tmeta-au"><?= Util::e($t['author']) ?></span>
          <?php endif ?>
          <span class="sep" aria-hidden="true">·</span>
          <span class="tmeta-tm"><?= Util::timeAgo($t['last_post_at']) ?></span>
          <span class="tmeta-rep<?= $isHot ? ' hot' : '' ?>"><b><?= (int) $t['reply_count'] ?></b> 回复</span>
        </div>
      </div>
    <?php endforeach ?>
    <?php if (empty($threads)): ?>
      <div class="empty"><b>这里还没有内容</b>换个筛选条件看看。</div>
    <?php endif ?>
  </div>
  <?= $pg ?>
</section>
