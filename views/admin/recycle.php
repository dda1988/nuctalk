<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 回收站：被删除的主题与单独删除的楼层统一在这里找回或彻底删除。
 *
 * 页签一：已删除主题（恢复时把同一时刻随主题删除的楼层一并带回）
 * 页签二：单独删除的楼层（只列所属主题仍在的；主题也删了的随主题一起恢复）
 * 「彻底删除」是物理删除，不可恢复；入口按 recycle.purge 权限显示（默认管理员及以上）。
 *
 * @var string $type @var array $items @var string $pg @var array $forums
 * @var int $total @var int $totalThreads @var int $totalPosts @var array|null $me
 */
use Core\Util;
$q = [];
if ((int) ($_GET['forum_id'] ?? 0) > 0) $q['forum_id'] = (int) $_GET['forum_id'];
if (trim((string) ($_GET['author'] ?? '')) !== '') $q['author'] = trim((string) $_GET['author']);
$tabQs = static function (string $t) use ($q): string {
    return 'index.php?' . http_build_query(['r' => 'admin.recycle', 'type' => $t] + $q);
};
$canPurge = \Core\Perm::can($me ?? null, 'recycle.purge');
$cols = $canPurge ? 5 : 4;
?>
<div class="page-head"><h1>回收站</h1><p class="muted">删除的主题与回复都在这里，可随时恢复；恢复后会通知原作者。彻底删除会连同楼层、附件、投票、收藏等一并物理删除，<strong>无法恢复</strong>。内容管理列表只显示未删除的主题，已删除的内容统一在这里处理。</p></div>

<nav class="tabs">
  <a class="tab<?= $type === 'thread' ? ' on' : '' ?>" href="<?= Util::e($tabQs('thread')) ?>">已删除主题 <b><?= (int) $totalThreads ?></b></a>
  <a class="tab<?= $type === 'post' ? ' on' : '' ?>" href="<?= Util::e($tabQs('post')) ?>">单独删除的楼层 <b><?= (int) $totalPosts ?></b></a>
</nav>

<form method="get" action="index.php" class="filter-bar">
  <input type="hidden" name="r" value="admin.recycle">
  <input type="hidden" name="type" value="<?= Util::e($type) ?>">
  <select name="forum_id"><option value="0">全部版块</option>
    <?php foreach ($forums as $f): if ($f['type'] !== 'forum') continue; ?>
      <option value="<?= (int) $f['id'] ?>" <?= ($_GET['forum_id'] ?? 0) == $f['id'] ? 'selected' : '' ?>><?= Util::e($f['name']) ?></option>
    <?php endforeach; ?>
  </select>
  <input type="text" name="author" value="<?= Util::e($_GET['author'] ?? '') ?>" placeholder="<?= $type === 'thread' ? '主题作者' : '回复作者' ?>">
  <button class="btn btn-sm">筛选</button>
  <a class="btn btn-sm btn-ghost" href="index.php?r=admin.recycle&type=<?= Util::e($type) ?>">重置</a>
</form>

<?php if ($canPurge): ?>
<!-- 批量彻底删除单独一个表单（勾选框用 form 属性挂过来，避免 form 嵌套） -->
<form id="recycle-form" method="post" action="index.php?r=admin.recycle&type=<?= Util::e($type) ?>">
  <?= Util::csrfField() ?>
  <input type="hidden" name="act" value="purge">
  <input type="hidden" name="type" value="<?= Util::e($type) ?>">
</form>
<?php endif; ?>

<section class="panel">
  <table class="data-table">
    <?php if ($type === 'thread'): ?>
      <thead>
        <tr>
          <?php if ($canPurge): ?><th style="width:28px"><input type="checkbox" data-check-all aria-label="全选"></th><?php endif; ?>
          <th>主题</th>
          <th style="width:110px">作者</th>
          <th style="width:110px">删除时间</th>
          <th style="width:<?= $canPurge ? '190' : '100' ?>px">管理</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($items as $t): ?>
          <tr>
            <?php if ($canPurge): ?><td><input type="checkbox" name="ids[]" value="<?= (int) $t['id'] ?>" form="recycle-form" aria-label="选择主题 <?= Util::e($t['title']) ?>"></td><?php endif; ?>
            <td>
              <span class="muted"><?= Util::e($t['title']) ?></span>
              <div class="muted small"><?= Util::e((string) $t['forum_name']) ?> · 含 <?= (int) $t['deleted_posts'] ?> 条内容（随主题一起恢复）</div>
            </td>
            <td><?= Util::e($t['author']) ?></td>
            <td class="muted small"><?= Util::timeAgo($t['deleted_at']) ?></td>
            <td class="cell-ops">
              <form method="post" action="index.php?r=admin.recycle&type=thread" class="inline-form"
                    onsubmit="return confirm('恢复这条主题及随它一起删除的楼层？')">
                <?= Util::csrfField() ?>
                <input type="hidden" name="post_id" value="<?= (int) $t['first_post_id'] ?>">
                <input type="hidden" name="type" value="thread">
                <button class="link-btn">恢复主题</button>
              </form>
              <?php if ($canPurge): ?>
                <form method="post" action="index.php?r=admin.recycle&type=thread" class="inline-form"
                      onsubmit="return confirm(<?= Util::js('彻底删除主题「' . (string) $t['title'] . '」？' . "\n\n" . '将永久删除该主题、其下全部楼层（' . (int) $t['deleted_posts'] . ' 条）以及附件、投票、收藏等关联数据，无法恢复！') ?>)">
                  <?= Util::csrfField() ?>
                  <input type="hidden" name="act" value="purge">
                  <input type="hidden" name="type" value="thread">
                  <input type="hidden" name="ids[]" value="<?= (int) $t['id'] ?>">
                  <button class="link-btn danger">彻底删除</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (empty($items)): ?><tr><td colspan="<?= $cols ?>" class="muted">没有已删除的主题。</td></tr><?php endif; ?>
      </tbody>
    <?php else: ?>
      <thead>
        <tr>
          <?php if ($canPurge): ?><th style="width:28px"><input type="checkbox" data-check-all aria-label="全选"></th><?php endif; ?>
          <th>主题 / 楼层</th>
          <th style="width:110px">作者</th>
          <th style="width:110px">删除时间</th>
          <th style="width:<?= $canPurge ? '190' : '100' ?>px">管理</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($items as $p): ?>
          <?php $excerpt = mb_substr(trim(\App\Search::plain((string) $p['content_md'])), 0, 70); ?>
          <tr>
            <?php if ($canPurge): ?><td><input type="checkbox" name="ids[]" value="<?= (int) $p['id'] ?>" form="recycle-form" aria-label="选择第 <?= (int) $p['floor'] ?> 楼"></td><?php endif; ?>
            <td>
              <a class="link" href="index.php?r=thread.view&id=<?= (int) $p['thread_id'] ?>#post-<?= (int) $p['id'] ?>" target="_blank"><?= Util::e($p['title']) ?></a>
              <span class="muted small">· 第 <?= (int) $p['floor'] ?> 楼 · <?= Util::e((string) $p['forum_name']) ?></span>
              <?php if ($excerpt !== ''): ?><div class="muted small"><?= Util::e($excerpt) ?></div><?php endif; ?>
            </td>
            <td><?= Util::e($p['author']) ?></td>
            <td class="muted small"><?= Util::timeAgo($p['deleted_at']) ?></td>
            <td class="cell-ops">
              <form method="post" action="index.php?r=admin.recycle&type=post" class="inline-form"
                    onsubmit="return confirm('恢复第 <?= (int) $p['floor'] ?> 楼？')">
                <?= Util::csrfField() ?>
                <input type="hidden" name="post_id" value="<?= (int) $p['id'] ?>">
                <input type="hidden" name="type" value="post">
                <button class="link-btn">恢复楼层</button>
              </form>
              <?php if ($canPurge): ?>
                <form method="post" action="index.php?r=admin.recycle&type=post" class="inline-form"
                      onsubmit="return confirm(<?= Util::js('彻底删除第 ' . (int) $p['floor'] . ' 楼？' . "\n\n" . '该楼层及其附件等关联数据将被永久删除，无法恢复！') ?>)">
                  <?= Util::csrfField() ?>
                  <input type="hidden" name="act" value="purge">
                  <input type="hidden" name="type" value="post">
                  <input type="hidden" name="ids[]" value="<?= (int) $p['id'] ?>">
                  <button class="link-btn danger">彻底删除</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (empty($items)): ?><tr><td colspan="<?= $cols ?>" class="muted">没有单独删除的楼层。</td></tr><?php endif; ?>
      </tbody>
    <?php endif; ?>
  </table>
</section>
<?php if ($canPurge): ?>
<div class="form-actions">
  <button class="btn btn-sm btn-danger" type="submit" form="recycle-form" data-purge-batch disabled>彻底删除所选（<span data-purge-count>0</span>）</button>
  <span class="tail faint">彻底删除为物理删除，不可恢复；悬赏与付费等历史记录保留不动</span>
</div>
<script>
(function () {
  var all = document.querySelector('[data-check-all]');
  var form = document.getElementById('recycle-form');
  if (!all || !form) return;
  function boxes() {
    return Array.prototype.slice.call(document.querySelectorAll('input[name="ids[]"][form="recycle-form"]'));
  }
  function refresh() {
    var list = boxes();
    var n = list.filter(function (c) { return c.checked; }).length;
    all.checked = list.length > 0 && n === list.length;
    var btn = document.querySelector('[data-purge-batch]');
    var cnt = document.querySelector('[data-purge-count]');
    if (cnt) cnt.textContent = String(n);
    if (btn) btn.disabled = n === 0;
  }
  all.addEventListener('change', function () {
    boxes().forEach(function (c) { c.checked = all.checked; });
    refresh();
  });
  document.addEventListener('change', function (e) {
    if (e.target && e.target.name === 'ids[]' && e.target.getAttribute('form') === 'recycle-form') refresh();
  });
  form.addEventListener('submit', function (e) {
    var n = boxes().filter(function (c) { return c.checked; }).length;
    if (n === 0) {
      e.preventDefault();
      alert('请先勾选要彻底删除的内容');
      return;
    }
    var what = <?= Util::js($type === 'thread' ? '主题（连同其下全部楼层与附件、投票、收藏等）' : '楼层（及其附件等关联数据）') ?>;
    if (!confirm('彻底删除所选 ' + n + ' 条' + what + '？\n\n此操作不可恢复！')) {
      e.preventDefault();
    }
  });
  refresh();
})();
</script>
<?php endif; ?>
<?php if (! empty($totalPosts) && $type === 'thread'): ?>
  <p class="muted small">另有 <?= (int) $totalPosts ?> 条单独删除的楼层，在「单独删除的楼层」页签查看。</p>
<?php endif; ?>
<?= $pg ?>
