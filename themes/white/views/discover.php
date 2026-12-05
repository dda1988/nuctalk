<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var array $threads @var string $pg @var string $mode @var string $title */
use Core\Util;
?>
<div class="crumb"><a href="index.php">首页</a><span class="sp">»</span><span><?= Util::e($title) ?></span></div>

<div class="tab-nav">
  <a href="index.php?r=latest" class="<?= $mode === 'latest' ? 'active' : '' ?>">最新发布</a>
  <a href="index.php?r=hot" class="<?= $mode === 'hot' ? 'active' : '' ?>">近期热门</a>
  <a href="index.php?r=featured" class="<?= $mode === 'featured' ? 'active' : '' ?>">精华主题</a>
</div>

<section class="panel">
  <div class="tlist">
    <div class="tlist-head tlist-6">
      <span>标题</span><span>版块</span><span>作者</span><span class="n">回复</span><span class="n">浏览</span><span>时间</span>
    </div>
    <?php foreach ($threads as $t): ?>
      <div class="tlist-row tlist-6">
        <span class="tt">
          <?= \App\Forum::badgeHtml($t) ?>
          <?= \Core\Hook::apply('thread.badges', '', ['thread' => $t]) ?>
          <a href="index.php?r=thread.view&id=<?= (int) $t['id'] ?>"><?= Util::e($t['title']) ?></a>
        </span>
        <span class="au"><?= Util::e($t['forum_name'] ?? '') ?></span>
        <span class="au"><?= Util::e($t['author'] ?? '') ?></span>
        <span class="n"><?= (int) $t['reply_count'] ?></span>
        <span class="n"><?= (int) $t['view_count'] ?></span>
        <span class="tm"><?= Util::timeAgo($t['last_post_at']) ?></span>
      </div>
    <?php endforeach ?>
    <?php if (empty($threads)): ?>
      <div class="empty"><b>这里还没有内容</b>换个筛选条件看看。</div>
    <?php endif ?>
  </div>
  <?= $pg ?>
</section>
