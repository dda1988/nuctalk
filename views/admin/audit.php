<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}
 /** @var array $logs @var string $pg */ use Core\Util; ?>
<div class="page-head"><h1>审计日志</h1><p class="muted">只追加，不可修改</p></div>
<section class="panel">
  <table class="data-table">
    <thead><tr><th>ID</th><th>操作者</th><th>动作</th><th>对象</th><th>时间</th></tr></thead>
    <tbody>
      <?php foreach ($logs as $l): ?>
        <tr>
          <td><?= (int)$l['id'] ?></td>
          <td><?= Util::e($l['username'] ?? '系统') ?></td>
          <td><code><?= Util::e($l['action']) ?></code></td>
          <td class="muted"><?= Util::e(($l['subject_type'] ?? '') . ' #' . ($l['subject_id'] ?? '')) ?></td>
          <td class="muted"><?= Util::e(Util::local((string) $l['created_at'])) ?></td>
        </tr>
      <?php endforeach ?>
      <?php if (empty($logs)): ?><tr><td colspan="5" class="muted">暂无记录</td></tr><?php endif ?>
    </tbody>
  </table>
  <?= $pg ?>
</section>
