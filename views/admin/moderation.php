<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 审核队列：待审主题首帖与待审回复都在这里。
 *
 * 队列里的内容来自三处开关（全站 / 用户组 / 本版）+ 词库「转审核」，
 * 通过后会补上版块计数并通知作者；驳回可以填原因，作者也会收到通知。
 *
 * @var array $pending
 */
use Core\Util;
?>
<div class="page-head"><h1>审核队列</h1>
  <p class="muted">全站审核 / 用户组审核 / 本版审核 / 词库「转审核」拦下的内容都在这里，通过后自动公开并通知作者。</p>
</div>
<section class="panel">
  <?php foreach ($pending as $p): ?>
    <?php
    $isFirst = (int) $p['is_first'] === 1;
    $tstatus = (string) ($p['thread_status'] ?? 'published');
    ?>
    <div class="moderation-item">
      <div class="moderation-meta">
        <strong><?= Util::e($p['title']) ?></strong>
        <span class="mod-label"><?= $isFirst ? '主题首帖' : '回复 · 第 ' . (int) $p['floor'] . ' 楼' ?></span>
        <?php if ($tstatus !== 'published'): ?><span class="mod-label mod-label-warn">主题待审</span><?php endif ?>
        <span class="muted">
          <?= Util::e($p['username']) ?>
          <?php if (! empty($p['forum_name'])): ?> · <?= Util::e($p['forum_name']) ?><?php endif ?>
          · <?= Util::timeAgo($p['created_at']) ?>
        </span>
      </div>
      <div class="moderation-content"><?= Util::e(mb_substr((string) $p['content_md'], 0, 240)) ?></div>
      <div class="moderation-actions">
        <form method="post" action="index.php?r=admin.moderation&act=approve" class="inline-form">
          <?= Util::csrfField() ?><input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
          <button class="btn btn-sm btn-primary">通过并公开</button>
        </form>
        <form method="post" action="index.php?r=admin.moderation&act=reject" class="inline-form mod-reject">
          <?= Util::csrfField() ?><input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
          <input type="text" name="reason" maxlength="120" placeholder="驳回原因（可选，作者可见）">
          <button class="btn btn-sm">驳回</button>
        </form>
        <a class="link-btn" href="index.php?r=thread.view&id=<?= (int) $p['thread_id'] ?>" target="_blank">查看原帖</a>
      </div>
    </div>
  <?php endforeach ?>
  <?php if (empty($pending)): ?><p class="muted pad">没有待审核内容。开启审核后，新主题与回复会先出现在这里。</p><?php endif ?>
</section>
