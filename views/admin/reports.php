<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}
 /** @var array $reports */ use Core\Util; ?>
<div class="page-head"><h2>举报管理</h2></div>
<div class="admin-list">
  <?php foreach ($reports as $r): ?>
    <div class="admin-list-row" style="align-items:flex-start">
      <div style="flex:1">
        <strong><?= Util::e($r['reason']) ?></strong>
        <span class="muted">by <?= Util::e($r['reporter']) ?> · <?= Util::e($r['target_type']) ?>#<?= (int)$r['target_id'] ?> · <?= Util::timeAgo($r['created_at']) ?></span>
        <?php if ($r['detail']): ?><p class="muted small"><?= Util::e($r['detail']) ?></p><?php endif ?>
        <span class="tag"><?= Util::e($r['status']) ?></span>
      </div>
      <?php if ($r['status'] === 'pending'): ?>
      <form method="post" action="index.php?r=admin.reports" style="display:flex;gap:5px">
        <?= Util::csrfField() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <button class="btn btn-sm" name="decision" value="resolved">标记处理</button>
        <button class="btn btn-sm" name="decision" value="dismissed">驳回</button>
      </form>
      <?php endif ?>
    </div>
  <?php endforeach ?>
  <?php if (empty($reports)): ?><p class="muted pad">暂无举报。</p><?php endif ?>
</div>
