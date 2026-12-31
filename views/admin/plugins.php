<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}
 /** @var array $plugins @var array $hooks */ use Core\Util; ?>
<div class="page-head"><h2>插件管理</h2><p class="muted">通过事件钩子扩展功能，无需修改核心代码。安装 / 删除插件包请到 <a href="index.php?r=admin.update">更新与安装</a> 页。</p></div>

<section class="panel pad">
  <h3>已发现插件</h3>
  <?php if (empty($plugins)): ?>
    <p class="muted">plugins/ 目录下没有插件。到 <a href="index.php?r=admin.update">更新与安装</a> 页上传插件包即可安装。</p>
  <?php else: ?>
    <table class="data-table">
      <thead><tr><th>插件</th><th>版本</th><th>说明</th><th>状态</th><th>操作</th></tr></thead>
      <tbody>
      <?php foreach ($plugins as $p): ?>
        <tr>
          <td><strong><?= Util::e($p['name']) ?></strong><br><span class="muted small"><?= Util::e($p['slug']) ?></span></td>
          <td><?= Util::e($p['version']) ?></td>
          <td><?= Util::e($p['description']) ?></td>
          <td><?= $p['enabled'] ? '<span class="tag tag-featured">已启用</span>' : '<span class="tag">未启用</span>' ?></td>
          <td>
            <form method="post" action="index.php?r=admin.plugins">
              <?= Util::csrfField() ?>
              <input type="hidden" name="slug" value="<?= Util::e($p['slug']) ?>">
              <button class="btn btn-sm" name="act" value="<?= $p['enabled'] ? 'disable' : 'enable' ?>"><?= $p['enabled'] ? '停用' : '启用' ?></button>
            </form>
          </td>
        </tr>
      <?php endforeach ?>
      </tbody>
    </table>
  <?php endif ?>
</section>

<section class="panel pad" style="margin-top:12px">
  <h3>可用钩子</h3>
  <p class="muted small">插件在 bootstrap.php 中用 <code>Hook::on('钩子名', 回调)</code> 监听事件，或用 <code>Hook::apply()</code> 加工输出。</p>
  <table class="data-table" style="margin-top:8px">
    <?php foreach ($hooks as $hook => $desc): ?>
      <tr><th><code><?= Util::e($hook) ?></code></th><td><?= Util::e($desc) ?></td></tr>
    <?php endforeach ?>
  </table>
</section>
