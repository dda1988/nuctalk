<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var array $subs */
use Core\Util;
?>
<div class="breadcrumb"><a href="index.php">首页</a> <span>›</span> 我关注的</div>
<div class="page-head"><h1>我关注的主题</h1></div>
<section class="panel">
  <?php if (empty($subs)): ?>
    <p class="muted pad">你还没有关注任何主题。在主题页可选择关注。</p>
  <?php else: ?>
    <?php foreach ($subs as $s): ?>
      <div class="search-result">
        <a class="thread-title" href="index.php?r=thread.view&id=<?= (int)$s['thread_id'] ?>"><?= Util::e($s['title']) ?></a>
        <div class="muted small"><?= $s['mode']==='all'?'关注全部回复':($s['mode']==='mention'?'仅@我':'不订阅') ?></div>
      </div>
    <?php endforeach ?>
  <?php endif ?>
</section>
