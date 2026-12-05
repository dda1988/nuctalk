<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}
 /** @var array $words */ use Core\Util; ?>
<div class="page-head with-action">
  <div><h1>敏感词库</h1><p class="muted">命中后按动作处理：拒收 / 转审核 / 替换 · 共 <?= count($words) ?> 条</p></div>
  <form method="post" action="index.php?r=admin.words&act=import">
    <?= Util::csrfField() ?>
    <button class="btn btn-sm">导入常用词库</button>
  </form>
</div>
<section class="panel form-panel">
  <form method="post" action="index.php?r=admin.words&act=add">
    <?= Util::csrfField() ?>
    <div class="form-row">
      <label>词语<input type="text" name="word" required placeholder="要过滤的词"></label>
      <label>匹配
        <select name="match_type">
          <option value="contains">包含</option>
          <option value="exact">完全相同</option>
        </select>
      </label>
      <label>动作
        <select name="action">
          <option value="review">转审核</option>
          <option value="block">拒收</option>
          <option value="replace">替换</option>
        </select>
      </label>
      <label>替换为<input type="text" name="replacement" placeholder="替换动作时使用"></label>
    </div>
    <div class="form-actions"><button class="btn btn-primary">添加</button></div>
  </form>
</section>
<section class="panel">
  <table class="data-table">
    <thead><tr><th>词语</th><th>匹配</th><th>动作</th><th>替换</th><th>状态</th><th>操作</th></tr></thead>
    <tbody>
      <?php foreach ($words as $w): ?>
        <tr>
          <td><?= Util::e($w['word']) ?></td>
          <td><?= $w['match_type'] === 'exact' ? '完全相同' : '包含' ?></td>
          <td><?= ['review' => '转审核', 'block' => '拒收', 'replace' => '替换'][$w['action']] ?? Util::e($w['action']) ?></td>
          <td><?= Util::e($w['replacement'] ?? '—') ?></td>
          <td><?= $w['is_active'] ? '启用' : '<span class="muted">停用</span>' ?></td>
          <td>
            <form method="post" action="index.php?r=admin.words&act=toggle" style="display:inline">
              <?= Util::csrfField() ?><input type="hidden" name="id" value="<?= (int)$w['id'] ?>">
              <button class="link-btn"><?= $w['is_active'] ? '停用' : '启用' ?></button>
            </form>
            <form method="post" action="index.php?r=admin.words&act=delete" style="display:inline">
              <?= Util::csrfField() ?><input type="hidden" name="id" value="<?= (int)$w['id'] ?>">
              <button class="link-btn danger">删除</button>
            </form>
          </td>
        </tr>
      <?php endforeach ?>
      <?php if (empty($words)): ?><tr><td colspan="6" class="muted">词库为空</td></tr><?php endif ?>
    </tbody>
  </table>
</section>
