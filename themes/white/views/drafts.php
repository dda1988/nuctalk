<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var array $drafts */
use Core\Util;
?>
<div class="breadcrumb"><a href="index.php">首页</a> <span>›</span> 我的草稿</div>
<div class="page-head"><h1>我的草稿</h1></div>
<section class="panel">
  <?php if (empty($drafts)): ?>
    <p class="muted pad">暂无草稿。发帖时点「存草稿」可保存到此。</p>
  <?php else: ?>
    <?php foreach ($drafts as $d): ?>
      <div class="search-result">
        <a class="thread-title" href="index.php?r=thread.create&forum_id=<?= (int)($d['forum_id'] ?: 2) ?>&draft_id=<?= (int)$d['id'] ?>"><?= Util::e($d['title'] ?: '(无标题草稿)') ?></a>
        <div class="muted small"><?= Util::e($d['forum_name'] ?? '') ?> · 更新于 <?= Util::timeAgo($d['updated_at']) ?></div>
        <form method="post" action="index.php?r=drafts&act=delete" style="margin-top:6px">
          <?= Util::csrfField() ?>
          <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
          <button class="btn btn-sm" type="submit">删除</button>
        </form>
      </div>
    <?php endforeach ?>
  <?php endif ?>
</section>
