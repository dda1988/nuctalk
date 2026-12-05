<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var array $items @var string $pg @var int $total */
use Core\Util;
?>
<div class="crumb">
  <a href="index.php">首页</a><span class="sp">»</span>
  <span>我的收藏</span>
</div>

<div class="panel">
  <div class="panel-head">
    <h2>我的收藏 <span class="faint small">共 <?= (int) $total ?> 个主题</span></h2>
    <a class="faint small" href="index.php?r=following">我关注的</a>
  </div>

  <?php if (empty($items)): ?>
    <div class="empty">
      <b>还没有收藏</b>
      在帖子页点「收藏」，主题就会出现在这里。
    </div>
  <?php else: ?>
    <ul class="topic-list">
      <?php foreach ($items as $it): ?>
        <li class="topic-row">
          <div class="topic-main">
            <a class="topic-title" href="index.php?r=thread.view&id=<?= (int) $it['id'] ?>"><?= Util::e($it['title']) ?></a>
            <div class="topic-meta">
              <a href="index.php?r=forum.view&id=<?= (int) $it['forum_id'] ?>"><?= Util::e($it['forum_name']) ?></a>
              · <?= Util::e($it['author']) ?>
              · 收藏于 <?= Util::timeAgo($it['fav_at']) ?>
            </div>
          </div>
          <div class="topic-nums">
            <span><?= (int) $it['reply_count'] ?> 回复</span>
            <span class="faint"><?= Util::timeAgo($it['last_post_at']) ?></span>
          </div>
        </li>
      <?php endforeach ?>
    </ul>
    <div class="pager-wrap"><?= $pg ?></div>
  <?php endif ?>
</div>
