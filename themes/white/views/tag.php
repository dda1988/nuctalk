<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var array $tag @var array $threads @var string $pg @var array $tags */
use Core\Util;
?>
<div class="breadcrumb"><a href="index.php">首页</a> <span>›</span> <a href="index.php?r=tags">标签</a> <span>›</span> <?= Util::e($tag['name']) ?></div>
<div class="page-head"><h1>标签：<?= Util::e($tag['name']) ?></h1><p class="muted"><?= (int)$tag['use_count'] ?> 个主题</p></div>
<section class="panel">
  <?php foreach ($threads as $t): ?>
    <div class="search-result">
      <?php $tcls = trim((! empty($t['highlight']) ? 'hi-' . (string) $t['highlight'] : '')
          . (! empty($t['title_bold']) ? ' is-bold' : '')); ?>
      <?= \App\Forum::badgeHtml($t) ?>
      <?php if (! empty($t['is_locked'])): ?><em class="tag tag-lock">锁定</em><?php endif ?>
      <a class="thread-title<?= $tcls !== '' ? ' ' . Util::e($tcls) : '' ?>" href="index.php?r=thread.view&id=<?= (int)$t['id'] ?>"><?= Util::e($t['title']) ?></a>
      <div class="muted small"><?= Util::e($t['author']) ?> · <?= Util::timeAgo($t['last_post_at']) ?> · <?= (int)$t['reply_count'] ?> 回复</div>
    </div>
  <?php endforeach ?>
  <?php if (empty($threads)): ?><p class="muted pad">该标签下暂无主题。</p><?php endif ?>
  <?= $pg ?>
</section>
