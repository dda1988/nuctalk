<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 内容管理：按状态/版块/作者筛选帖子，支持批量与逐条处理。
 *
 * 每行标题后面直接跟「通过 / 屏蔽 / 删除」，不用点进主题页——
 * 审核一屏内容时手不用离开列表。
 *
 * @var array $posts @var string $pg @var array $forums
 */
use Core\Util;
$statusNames = ['published' => '已发布', 'pending' => '待审', 'rejected' => '已拒绝', 'hidden' => '已屏蔽', 'deleted' => '已删除'];
$back = 'index.php?' . http_build_query($_GET);
?>
<div class="page-head"><h1>内容管理</h1><p class="muted">共 <?= (int) $total ?> 条匹配内容</p></div>

<form method="get" action="index.php" class="filter-bar">
  <input type="hidden" name="r" value="admin.content">
  <select name="status"><option value="">全部状态</option>
    <?php foreach ($statusNames as $k => $v): ?>
      <option value="<?= $k ?>" <?= ($_GET['status'] ?? '') === $k ? 'selected' : '' ?>><?= $v ?></option>
    <?php endforeach ?>
  </select>
  <select name="forum_id"><option value="0">全部版块</option>
    <?php foreach ($forums as $f): if ($f['type'] !== 'forum') continue; ?>
      <option value="<?= (int) $f['id'] ?>" <?= ($_GET['forum_id'] ?? 0) == $f['id'] ? 'selected' : '' ?>><?= Util::e($f['name']) ?></option>
    <?php endforeach ?>
  </select>
  <input type="text" name="author" value="<?= Util::e($_GET['author'] ?? '') ?>" placeholder="作者用户名">
  <button class="btn btn-sm">筛选</button>
  <a class="btn btn-sm btn-ghost" href="index.php?r=admin.content">重置</a>
</form>

<!-- 批量表单单独放在表格外面：HTML 不允许 form 嵌套，
     如果把它套在表格上，行内的「通过/屏蔽/删除」表单会被浏览器丢弃，
     点下去反而提交成批量操作。勾选框用 form 属性挂到这个空表单上。 -->
<form id="content-form" method="post" action="index.php?r=admin.content&act=delete">
  <?= Util::csrfField() ?>
</form>
<section class="panel">
  <table class="data-table">
    <thead>
      <tr>
        <th style="width:28px"><input type="checkbox" data-check-all aria-label="全选"></th>
        <th>标题 / 内容</th>
        <th style="width:110px">作者</th>
        <th style="width:70px">楼层</th>
        <th style="width:80px">状态</th>
        <th style="width:96px">时间</th>
        <th style="width:190px">管理</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($posts as $p): ?>
        <tr>
          <td><input type="checkbox" name="ids[]" value="<?= (int) $p['id'] ?>" form="content-form"></td>
          <td>
            <a class="link" href="index.php?r=thread.view&id=<?= (int) $p['thread_id'] ?>" target="_blank"><?= Util::e($p['title']) ?></a>
            <div class="muted small"><?= Util::e(mb_substr(trim(strip_tags((string) $p['content_md'])), 0, 60)) ?></div>
          </td>
          <td><?= Util::e($p['username']) ?></td>
          <td><?= (int) $p['floor'] === 1 ? '主楼' : '#' . (int) $p['floor'] ?></td>
          <td>
            <span class="tag-label<?= $p['status'] === 'pending' ? ' warn' : '' ?>"><?= Util::e($statusNames[$p['status']] ?? $p['status']) ?></span>
          </td>
          <td class="muted small"><?= Util::timeAgo($p['created_at']) ?></td>
          <td class="cell-ops">
            <a class="link-btn" href="index.php?r=thread.view&id=<?= (int) $p['thread_id'] ?>" target="_blank">查看</a>
            <?php if ($p['status'] !== 'published'): ?>
              <form method="post" action="index.php?r=admin.content&act=row" class="inline-form">
                <?= Util::csrfField() ?>
                <input type="hidden" name="post_id" value="<?= (int) $p['id'] ?>">
                <input type="hidden" name="op" value="publish">
                <input type="hidden" name="back" value="<?= Util::e($back) ?>">
                <button class="link-btn">通过</button>
              </form>
            <?php endif ?>
            <?php if ($p['status'] !== 'hidden' && $p['status'] !== 'deleted'): ?>
              <form method="post" action="index.php?r=admin.content&act=row" class="inline-form">
                <?= Util::csrfField() ?>
                <input type="hidden" name="post_id" value="<?= (int) $p['id'] ?>">
                <input type="hidden" name="op" value="hide">
                <input type="hidden" name="back" value="<?= Util::e($back) ?>">
                <button class="link-btn">屏蔽</button>
              </form>
            <?php endif ?>
            <?php if ($p['status'] !== 'deleted'): ?>
              <form method="post" action="index.php?r=admin.content&act=row" class="inline-form"
                    onsubmit="return confirm('删除后进入回收站，确定？')">
                <?= Util::csrfField() ?>
                <input type="hidden" name="post_id" value="<?= (int) $p['id'] ?>">
                <input type="hidden" name="op" value="delete">
                <input type="hidden" name="back" value="<?= Util::e($back) ?>">
                <button class="link-btn danger">删除</button>
              </form>
            <?php else: ?>
              <form method="post" action="index.php?r=admin.content&act=row" class="inline-form">
                <?= Util::csrfField() ?>
                <input type="hidden" name="post_id" value="<?= (int) $p['id'] ?>">
                <input type="hidden" name="op" value="restore">
                <input type="hidden" name="back" value="<?= Util::e($back) ?>">
                <button class="link-btn">恢复</button>
              </form>
            <?php endif ?>
          </td>
        </tr>
      <?php endforeach ?>
      <?php if (empty($posts)): ?><tr><td colspan="7" class="muted">无匹配内容。</td></tr><?php endif ?>
    </tbody>
  </table>
</section>
<div class="form-actions">
  <button class="btn btn-sm" type="submit" form="content-form" formaction="index.php?r=admin.content&act=delete">批量删除</button>
  <button class="btn btn-sm" type="submit" form="content-form" formaction="index.php?r=admin.content&act=publish">批量通过</button>
  <span class="tail faint">批量操作只处理勾选的条目，最多 100 条</span>
</div>
<?= $pg ?>
<script>
(function () {
  var all = document.querySelector('[data-check-all]');
  if (!all) return;
  all.addEventListener('change', function () {
    Array.prototype.forEach.call(document.querySelectorAll('#content-form input[name="ids[]"]'), function (c) {
      c.checked = all.checked;
    });
  });
})();
</script>
