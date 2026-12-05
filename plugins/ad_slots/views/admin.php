<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 广告位管理视图（在插件里，由 admin.php 用输出缓冲包含）。
 * @var array|null $edit @var array $rows @var array $positions
 */
use Core\Util;

$val = static function (string $k, string $d = '') use ($edit): string {
    return (string) ($edit[$k] ?? $d);
};
?>
<div class="page-head">
  <h1>广告位</h1>
  <p class="muted">
    共 <?= count($rows) ?> 条。四个位置对应前台四个插槽：导航下方通栏、版块列表上方、主题首帖下方、页脚上方。
    广告分两种：HTML / 文字（按原样输出，可放联盟代码）与图片广告（只填图片地址，自动等比缩放并居中）。
  </p>
</div>

<section class="panel form-panel">
  <div class="panel-head">
    <h2><?= $edit ? '编辑广告' : '新增广告' ?></h2>
    <?php if ($edit): ?><a class="link-btn" href="index.php?r=admin.plugin&slug=ad_slots">取消编辑</a><?php endif ?>
  </div>
  <form method="post" action="index.php?r=admin.plugin&slug=ad_slots&act=save">
    <?= Util::csrfField() ?>
    <input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
    <div class="form-row">
      <label>广告名称 <span class="muted small">只给后台看</span>
        <input type="text" name="name" maxlength="64" required value="<?= Util::e($val('name')) ?>" placeholder="例如：首页顶部横幅">
      </label>
      <label>投放位置
        <select name="position">
          <?php foreach ($positions as $k => $label): ?>
            <option value="<?= Util::e($k) ?>" <?= $val('position', 'top') === $k ? 'selected' : '' ?>><?= Util::e($label) ?></option>
          <?php endforeach ?>
        </select>
      </label>
      <label>排序 <span class="muted small">数字小的在前</span>
        <input type="number" name="sort" value="<?= (int) $val('sort', '0') ?>">
      </label>
    </div>

    <div class="form-row">
      <label>广告类型
        <select name="kind" id="ad-kind">
          <option value="html" <?= $val('kind', 'html') === 'html' ? 'selected' : '' ?>>HTML / 文字</option>
          <option value="image" <?= $val('kind') === 'image' ? 'selected' : '' ?>>图片广告</option>
        </select>
      </label>
      <label class="check-line" style="align-self:flex-end">
        <input type="checkbox" name="is_active" value="1" <?= $edit ? ((int) $val('is_active') === 1 ? 'checked' : '') : 'checked' ?>>
        启用
      </label>
    </div>

    <div id="ad-html">
      <label>广告内容（HTML）
        <textarea name="content" rows="6" style="font-family:ui-monospace,Consolas,monospace;font-size:12px"
          placeholder='&lt;a href="https://example.com" target="_blank"&gt;&lt;img src="https://example.com/banner.png" alt="赞助商"&gt;&lt;/a&gt;'><?= Util::e($val('content')) ?></textarea>
        <span class="hint">可以是联盟代码、一段文字，或自己写好的图片链接。</span>
      </label>
    </div>

    <div id="ad-image" hidden>
      <label>图片地址 <span class="muted small">http(s) 链接，建议宽 1200px 以内</span>
        <input type="text" name="image" maxlength="255" value="<?= Util::e($val('image')) ?>" placeholder="https://example.com/banner.png">
      </label>
      <div class="form-row">
        <label>跳转链接 <span class="muted small">可留空，留空即纯展示</span>
          <input type="text" name="link" maxlength="255" value="<?= Util::e($val('link')) ?>" placeholder="https://example.com">
        </label>
        <label>替代文字 <span class="muted small">图片不显示时与读屏软件可见</span>
          <input type="text" name="alt" maxlength="120" value="<?= Util::e($val('alt')) ?>" placeholder="例如：赞助商横幅">
        </label>
      </div>
      <p class="hint">图片会按插槽宽度等比缩放并居中；带链接时新窗口打开，自动加 nofollow。</p>
    </div>

    <div class="form-row">
      <label>开始时间 <span class="muted small">留空立即生效</span>
        <input type="date" name="starts_at" value="<?= Util::e(substr($val('starts_at'), 0, 10)) ?>">
      </label>
      <label>结束时间 <span class="muted small">留空长期有效</span>
        <input type="date" name="ends_at" value="<?= Util::e(substr($val('ends_at'), 0, 10)) ?>">
      </label>
    </div>
    <div class="form-actions"><button class="btn btn-primary"><?= $edit ? '保存修改' : '添加广告' ?></button></div>
  </form>
</section>

<script>
(function () {
  var kind = document.getElementById('ad-kind');
  if (!kind) return;
  var boxHtml = document.getElementById('ad-html');
  var boxImage = document.getElementById('ad-image');
  var content = boxHtml.querySelector('textarea');
  var image = boxImage.querySelector('input[name=image]');
  function sync() {
    var isImage = kind.value === 'image';
    boxHtml.hidden = isImage;
    boxImage.hidden = !isImage;
    content.required = !isImage;
    image.required = isImage;
  }
  kind.addEventListener('change', sync);
  sync();
})();
</script>

<section class="panel">
  <div class="panel-head"><h2>全部广告</h2><span class="faint small">到期的广告仍保留在列表里，方便续期</span></div>
  <table class="data-table">
    <thead><tr><th>名称</th><th>位置</th><th>类型</th><th>生效时间</th><th>状态</th><th>操作</th></tr></thead>
    <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td><?= Util::e($r['name']) ?></td>
          <td class="muted"><?= Util::e($positions[$r['position']] ?? $r['position']) ?></td>
          <td class="muted small"><?= (($r['kind'] ?? 'html') === 'image') ? '图片' : 'HTML' ?></td>
          <td class="muted small">
            <?= Util::e(substr((string) $r['starts_at'], 0, 10) ?: '立即') ?>
            ~ <?= Util::e(substr((string) $r['ends_at'], 0, 10) ?: '长期') ?>
          </td>
          <td><?= (int) $r['is_active'] === 1
              ? '<em class="tag ok">启用</em>'
              : '<em class="tag tag-lock">停用</em>' ?></td>
          <td class="cell-ops">
            <a class="link-btn" href="index.php?r=admin.plugin&slug=ad_slots&act=edit&id=<?= (int) $r['id'] ?>">编辑</a>
            <form method="post" action="index.php?r=admin.plugin&slug=ad_slots&act=toggle" class="inline-form">
              <?= Util::csrfField() ?>
              <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
              <button class="link-btn"><?= (int) $r['is_active'] === 1 ? '停用' : '启用' ?></button>
            </form>
            <form method="post" action="index.php?r=admin.plugin&slug=ad_slots&act=delete" class="inline-form"
                  onsubmit="return confirm('确定删除这条广告？')">
              <?= Util::csrfField() ?>
              <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
              <button class="link-btn danger">删除</button>
            </form>
          </td>
        </tr>
      <?php endforeach ?>
      <?php if (empty($rows)): ?>
        <tr><td colspan="6" class="muted" style="text-align:center;padding:18px">还没有广告，先在上面的表单里添加一条。</td></tr>
      <?php endif ?>
    </tbody>
  </table>
</section>
