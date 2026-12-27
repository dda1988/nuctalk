<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 内容管理（主题视角）：一行一个主题，按状态/版块/作者筛选，支持批量删除与批量通过。
 *
 * 回复楼层不在这里逐条列出：日常处置在主题页的版务菜单里，待审回复在待办中心，
 * 误删的主题与楼层统一去「回收站」找回。
 *
 * @var array $threads @var string $pg @var array $forums @var int $total
 */
use Core\Util;
$statusNames = ['published' => '已发布', 'pending' => '待审', 'rejected' => '已拒绝', 'deleted' => '已删除'];
$statusClass = ['published' => 'ok', 'pending' => 'warn', 'rejected' => 'muted', 'deleted' => 'danger'];
$back = 'index.php?' . http_build_query($_GET);
?>
<div class="page-head"><h1>内容管理</h1><p class="muted">共 <?= (int) $total ?> 条匹配主题 · 回复楼层在主题页处理，误删内容到 <a href="index.php?r=admin.recycle">回收站</a> 恢复</p></div>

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
     如果把它套在表格上，行内的「通过/删除」表单会被浏览器丢弃，
     点下去反而提交成批量操作。勾选框用 form 属性挂到这个空表单上。 -->
<form id="content-form" method="post" action="index.php?r=admin.content&act=delete">
  <?= Util::csrfField() ?>
</form>
<section class="panel">
  <table class="data-table">
    <thead>
      <tr>
        <th style="width:28px"><input type="checkbox" data-check-all aria-label="全选"></th>
        <th>主题</th>
        <th style="width:110px">作者</th>
        <th style="width:74px">回复</th>
        <th style="width:80px">状态</th>
        <th style="width:96px">发布时间</th>
        <th style="width:190px">管理</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($threads as $t): ?>
        <?php
        $st = (string) $t['status'];
        $isDel = $st === 'deleted' || ! empty($t['deleted_at']);
        $cls = $statusClass[$st] ?? '';
        $excerpt = mb_substr(trim(\App\Search::plain((string) $t['content_md'])), 0, 60);
        ?>
        <tr>
          <td><input type="checkbox" name="ids[]" value="<?= (int) $t['id'] ?>" form="content-form"></td>
          <td>
            <?php if ($isDel): ?>
              <span class="muted"><?= Util::e($t['title']) ?></span>
            <?php else: ?>
              <a class="link" href="index.php?r=thread.view&id=<?= (int) $t['id'] ?>" target="_blank"><?= Util::e($t['title']) ?></a>
            <?php endif ?>
            <div class="muted small">
              <?= Util::e((string) $t['forum_name']) ?><?php if ($excerpt !== ''): ?> · <?= Util::e($excerpt) ?><?php endif ?>
              <?php if ($isDel && (int) $t['deleted_posts'] > 0): ?> · 含 <?= (int) $t['deleted_posts'] ?> 条已删内容<?php endif ?>
            </div>
          </td>
          <td><?= Util::e($t['username']) ?></td>
          <td>
            <?= (int) $t['reply_count'] ?>
            <?php if (! $isDel && (int) $t['deleted_posts'] > 0): ?><span class="muted small" title="已删除楼层数">· 回收站 <?= (int) $t['deleted_posts'] ?></span><?php endif ?>
          </td>
          <td>
            <span class="tag-label <?= Util::e($cls) ?>"><?= Util::e($statusNames[$st] ?? $st) ?></span>
          </td>
          <td class="muted small"><?= Util::timeAgo($t['created_at']) ?></td>
          <td class="cell-ops">
            <?php if (! $isDel): ?>
              <a class="link-btn" href="index.php?r=thread.view&id=<?= (int) $t['id'] ?>" target="_blank">查看</a>
            <?php endif ?>
            <?php if (in_array($st, ['pending', 'rejected'], true)): ?>
              <form method="post" action="index.php?r=admin.content&act=row" class="inline-form">
                <?= Util::csrfField() ?>
                <input type="hidden" name="post_id" value="<?= (int) $t['first_post_id'] ?>">
                <input type="hidden" name="op" value="publish">
                <input type="hidden" name="back" value="<?= Util::e($back) ?>">
                <button class="link-btn">通过</button>
              </form>
            <?php endif ?>
            <?php if (! $isDel): ?>
              <form method="post" action="index.php?r=admin.content&act=row" class="inline-form"
                    onsubmit="var r=prompt('删除原因（可选，会随通知告诉作者）',''); if(r===null) return false; this.reason.value=r; return confirm('删除后整条主题连同回复进入回收站，确定？')">
                <?= Util::csrfField() ?>
                <input type="hidden" name="post_id" value="<?= (int) $t['first_post_id'] ?>">
                <input type="hidden" name="op" value="delete">
                <input type="hidden" name="reason" value="">
                <input type="hidden" name="back" value="<?= Util::e($back) ?>">
                <button class="link-btn danger">删除</button>
              </form>
            <?php else: ?>
              <form method="post" action="index.php?r=admin.content&act=row" class="inline-form"
                    onsubmit="return confirm('恢复这条主题及随它一起删除的楼层？')">
                <?= Util::csrfField() ?>
                <input type="hidden" name="post_id" value="<?= (int) $t['first_post_id'] ?>">
                <input type="hidden" name="op" value="restore">
                <input type="hidden" name="back" value="<?= Util::e($back) ?>">
                <button class="link-btn">恢复</button>
              </form>
            <?php endif ?>
          </td>
        </tr>
      <?php endforeach ?>
      <?php if (empty($threads)): ?><tr><td colspan="7" class="muted">无匹配主题。</td></tr><?php endif ?>
    </tbody>
  </table>
</section>
<div class="form-actions">
  <button class="btn btn-sm" type="submit" form="content-form" formaction="index.php?r=admin.content&act=delete">批量删除</button>
  <input class="input-mini" type="text" name="reason" form="content-form" maxlength="120" placeholder="批量删除原因（可选）" aria-label="批量删除原因">
  <button class="btn btn-sm" type="submit" form="content-form" formaction="index.php?r=admin.content&act=publish">批量通过</button>
  <span class="tail faint">批量操作只处理勾选的主题，最多 100 条</span>
</div>
<?= $pg ?>
<script>
(function () {
  var all = document.querySelector('[data-check-all]');
  var form = document.getElementById('content-form');
  if (!all || !form) return;
  // 勾选框在表格里、不在 form 元素内部（靠 form 属性关联），
  // 所以必须按 form 属性选（限定表单后代会一个都选不中）。
  function boxes() {
    return Array.prototype.slice.call(document.querySelectorAll('input[name="ids[]"][form="content-form"]'));
  }
  all.addEventListener('change', function () {
    boxes().forEach(function (c) { c.checked = all.checked; });
  });
  document.addEventListener('change', function (e) {
    if (e.target && e.target.name === 'ids[]') {
      var list = boxes();
      all.checked = list.length > 0 && list.every(function (c) { return c.checked; });
    }
  });
  form.addEventListener('submit', function (e) {
    if (!boxes().some(function (c) { return c.checked; })) {
      e.preventDefault();
      alert('请先勾选要操作的主题');
    }
  });
})();
</script>
