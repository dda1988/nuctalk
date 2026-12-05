<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var array $canPost */
use Core\Util;
?>
<div class="breadcrumb"><a href="index.php">首页</a> <span>›</span> 发新主题</div>
<div class="page-head"><div><h1>选择要发帖的版块</h1><p class="muted">请先把主题发到合适的版块。</p></div></div>

<section class="panel">
  <?php if (empty($canPost)): ?>
    <p class="muted pad">当前没有可发帖的版块，请联系管理员。</p>
  <?php else: ?>
    <div class="compose-forums">
      <?php foreach ($canPost as $f): ?>
        <a class="compose-forum" href="index.php?r=thread.create&forum_id=<?= (int)$f['id'] ?>">
          <strong><?= Util::e($f['name']) ?></strong>
          <span class="muted"><?= Util::e($f['description'] ?? '') ?></span>
        </a>
      <?php endforeach ?>
    </div>
  <?php endif ?>
</section>
