<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 回收站：被删除的主题与单独删除的楼层统一在这里找回。
 *
 * 页签一：已删除主题（恢复时把同一时刻随主题删除的楼层一并带回）
 * 页签二：单独删除的楼层（只列所属主题仍在的；主题也删了的随主题一起恢复）
 *
 * @var string $type @var array $items @var string $pg @var array $forums
 * @var int $total @var int $totalThreads @var int $totalPosts
 */
use Core\Util;
$q = [];
if ((int) ($_GET['forum_id'] ?? 0) > 0) $q['forum_id'] = (int) $_GET['forum_id'];
if (trim((string) ($_GET['author'] ?? '')) !== '') $q['author'] = trim((string) $_GET['author']);
$tabQs = static function (string $t) use ($q): string {
    return 'index.php?' . http_build_query(['r' => 'admin.recycle', 'type' => $t] + $q);
};
?>
<div class="page-head"><h1>回收站</h1><p class="muted">删除的主题与回复都在这里，可随时恢复；恢复后会通知原作者。原内容管理列表不再逐条列回复，误删的内容到这里找。</p></div>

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
    <?php endforeach ?>
  </select>
  <input type="text" name="author" value="<?= Util::e($_GET['author'] ?? '') ?>" placeholder="<?= $type === 'thread' ? '主题作者' : '回复作者' ?>">
  <button class="btn btn-sm">筛选</button>
  <a class="btn btn-sm btn-ghost" href="index.php?r=admin.recycle&type=<?= Util::e($type) ?>">重置</a>
</form>

<section class="panel">
  <table class="data-table">
    <?php if ($type === 'thread'): ?>
      <thead>
        <tr>
          <th>主题</th>
          <th style="width:110px">作者</th>
          <th style="width:110px">删除时间</th>
          <th style="width:100px">管理</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($items as $t): ?>
          <tr>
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
            </td>
          </tr>
        <?php endforeach ?>
        <?php if (empty($items)): ?><tr><td colspan="4" class="muted">没有已删除的主题。</td></tr><?php endif ?>
      </tbody>
    <?php else: ?>
      <thead>
        <tr>
          <th>主题 / 楼层</th>
          <th style="width:110px">作者</th>
          <th style="width:110px">删除时间</th>
          <th style="width:100px">管理</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($items as $p): ?>
          <?php $excerpt = mb_substr(trim(\App\Search::plain((string) $p['content_md'])), 0, 70); ?>
          <tr>
            <td>
              <a class="link" href="index.php?r=thread.view&id=<?= (int) $p['thread_id'] ?>#post-<?= (int) $p['id'] ?>" target="_blank"><?= Util::e($p['title']) ?></a>
              <span class="muted small">· 第 <?= (int) $p['floor'] ?> 楼 · <?= Util::e((string) $p['forum_name']) ?></span>
              <?php if ($excerpt !== ''): ?><div class="muted small"><?= Util::e($excerpt) ?></div><?php endif ?>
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
            </td>
          </tr>
        <?php endforeach ?>
        <?php if (empty($items)): ?><tr><td colspan="4" class="muted">没有单独删除的楼层。</td></tr><?php endif ?>
      </tbody>
    <?php endif ?>
  </table>
</section>
<?php if (! empty($totalPosts) && $type === 'thread'): ?>
  <p class="muted small">另有 <?= (int) $totalPosts ?> 条单独删除的楼层，在「单独删除的楼层」页签查看。</p>
<?php endif ?>
<?= $pg ?>
