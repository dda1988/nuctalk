<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var array $tags */
use Core\Util;
?>
<div class="breadcrumb"><a href="index.php">首页</a> <span>›</span> 标签</div>
<div class="page-head"><h1>全部标签</h1></div>
<section class="panel pad">
  <?php foreach ($tags as $t): ?>
    <a class="tag-label" href="index.php?r=tag.view&id=<?= (int)$t['id'] ?>"><?= Util::e($t['name']) ?> <span class="muted">(<?= (int)$t['use_count'] ?>)</span></a>
  <?php endforeach ?>
  <?php if (empty($tags)): ?><p class="muted">暂无标签。</p><?php endif ?>
</section>
