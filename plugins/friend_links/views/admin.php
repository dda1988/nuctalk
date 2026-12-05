<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 友情链接管理视图。
 * @var array|null $edit @var array $rows
 */
use Core\Util;

$val = static function (string $k, string $d = '') use ($edit): string {
    return (string) ($edit[$k] ?? $d);
};
$origin = static function (string $url): string {
    $h = parse_url($url, PHP_URL_HOST);
    return is_string($h) ? $h : $url;
};
?>
<div class="page-head">
  <h1>友情链接</h1>
  <p class="muted">
    共 <?= count($rows) ?> 条。启用的友链会出现在页脚「友情链接」栏（最多 18 条），
    全部友链在 <a class="link" href="index.php?r=plugin.page&amp;slug=friend_links" target="_blank">独立页面</a> 展示。
  </p>
</div>

<section class="panel form-panel">
  <div class="panel-head">
    <h2><?= $edit ? '编辑友链' : '新增友链' ?></h2>
    <?php if ($edit): ?><a class="link-btn" href="index.php?r=admin.plugin&slug=friend_links">取消编辑</a><?php endif ?>
  </div>
  <form method="post" action="index.php?r=admin.plugin&slug=friend_links&act=save">
    <?= Util::csrfField() ?>
    <input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
    <div class="form-row">
      <label>站点名称 <input type="text" name="name" maxlength="64" required value="<?= Util::e($val('name')) ?>" placeholder="例如：叙核社区"></label>
      <label>站点地址 <span class="muted small">完整的 http(s) 链接</span>
        <input type="url" name="url" required value="<?= Util::e($val('url')) ?>" placeholder="https://example.com">
      </label>
    </div>
    <label>Logo 地址 <span class="muted small">可留空（只显示文字链）；建议 32×32 以上透明 PNG</span>
      <input type="url" name="logo" value="<?= Util::e($val('logo')) ?>" placeholder="https://example.com/logo.png">
    </label>
    <label>一句话简介 <span class="muted small">显示在友链页，鼠标悬停时也会提示</span>
      <input type="text" name="description" maxlength="160" value="<?= Util::e($val('description')) ?>" placeholder="例如：一个清爽的中文社区">
    </label>
    <div class="form-row">
      <label>排序 <span class="muted small">数字小的在前</span>
        <input type="number" name="sort" value="<?= (int) $val('sort', '0') ?>">
      </label>
      <label class="check-line" style="align-self:flex-end">
        <input type="checkbox" name="is_active" value="1" <?= $edit ? ((int) $val('is_active') === 1 ? 'checked' : '') : 'checked' ?>>
        启用
      </label>
    </div>
    <div class="form-actions"><button class="btn btn-primary"><?= $edit ? '保存修改' : '添加友链' ?></button></div>
  </form>
</section>

<section class="panel">
  <div class="panel-head"><h2>全部友链</h2><span class="faint small">外链统一 nofollow，不传递权重</span></div>
  <table class="data-table">
    <thead><tr><th>站点</th><th>地址</th><th>简介</th><th>排序</th><th>状态</th><th>操作</th></tr></thead>
    <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td>
            <?php if (trim((string) $r['logo']) !== ''): ?>
              <img src="<?= Util::e((string) $r['logo']) ?>" alt="" style="width:18px;height:18px;object-fit:contain;vertical-align:-4px;margin-right:5px">
            <?php endif ?>
            <?= Util::e($r['name']) ?>
          </td>
          <td class="muted small"><?= Util::e($origin((string) $r['url'])) ?></td>
          <td class="muted small"><?= Util::e((string) $r['description']) ?></td>
          <td class="muted"><?= (int) $r['sort'] ?></td>
          <td><?= (int) $r['is_active'] === 1 ? '<em class="tag ok">启用</em>' : '<em class="tag tag-lock">停用</em>' ?></td>
          <td class="cell-ops">
            <a class="link-btn" href="index.php?r=admin.plugin&slug=friend_links&act=edit&id=<?= (int) $r['id'] ?>">编辑</a>
            <form method="post" action="index.php?r=admin.plugin&slug=friend_links&act=toggle" class="inline-form">
              <?= Util::csrfField() ?>
              <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
              <button class="link-btn"><?= (int) $r['is_active'] === 1 ? '停用' : '启用' ?></button>
            </form>
            <form method="post" action="index.php?r=admin.plugin&slug=friend_links&act=delete" class="inline-form"
                  onsubmit="return confirm('确定删除这条友链？')">
              <?= Util::csrfField() ?>
              <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
              <button class="link-btn danger">删除</button>
            </form>
          </td>
        </tr>
      <?php endforeach ?>
      <?php if (empty($rows)): ?>
        <tr><td colspan="6" class="muted" style="text-align:center;padding:18px">还没有友链，先添加一条试试。</td></tr>
      <?php endif ?>
    </tbody>
  </table>
</section>
