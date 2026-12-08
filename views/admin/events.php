<?php
if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

/**
 * 待办中心：待审内容 / 举报 / 移动申请，三类事件一个入口。
 *
 * 这里只负责展示；审核与举报的操作仍然提交回原来的处理器
 * （admin.moderation / admin.reports），移动申请在本页处理（原来没有处理器）。
 *
 * @var array $pending @var array $reports @var array $reportTargets @var array $moves @var array $counts
 */
use Core\Util;

$me = \Core\Auth::user();
$canRevoke = \Core\Perm::can($me, 'user.penalty.revoke');
$typeOptions = ['warning' => '警告', 'mute' => '禁言', 'ban' => '封禁'];
?>
<div class="page-head with-action">
  <div>
    <h1>待办中心</h1>
    <p class="muted">
      待审内容、举报与主题移动申请都汇总在这里。处理动作仍走各自原有的处理器，不会出现两套规则。
    </p>
  </div>
</div>

<nav class="ev-tabs">
  <a class="ev-tab" href="#ev-pending">待审内容 <b><?= (int) $counts['pending'] ?></b></a>
  <a class="ev-tab" href="#ev-reports">举报 <b><?= (int) $counts['reports'] ?></b></a>
  <a class="ev-tab" href="#ev-moves">移动申请 <b><?= (int) $counts['moves'] ?></b></a>
</nav>

<section class="panel" id="ev-pending">
  <div class="panel-head">
    <h2>待审内容</h2>
    <span class="muted small">通过后自动公开并通知作者；驳回可填原因</span>
  </div>
  <?php foreach ($pending as $p): ?>
    <?php $isFirst = (int) $p['is_first'] === 1; ?>
    <div class="ev-item">
      <div class="ev-meta">
        <b><?= Util::e($p['title']) ?></b>
        <em class="tag"><?= $isFirst ? '主题首帖' : '回复 · 第 ' . (int) $p['floor'] . ' 楼' ?></em>
        <?php if ((string) ($p['thread_status'] ?? 'published') !== 'published'): ?><em class="tag tag-warn">主题待审</em><?php endif ?>
        <span class="muted small">
          <?= Util::e($p['username']) ?><?php if (! empty($p['forum_name'])): ?> · <?= Util::e($p['forum_name']) ?><?php endif ?> · <?= Util::timeAgo($p['created_at']) ?>
        </span>
      </div>
      <div class="ev-body"><?= Util::e(mb_substr((string) $p['content_md'], 0, 240)) ?></div>
      <div class="ev-acts">
        <form method="post" action="index.php?r=admin.moderation&act=approve" class="inline-form">
          <?= Util::csrfField() ?><input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
          <button class="btn btn-sm btn-primary">通过并公开</button>
        </form>
        <form method="post" action="index.php?r=admin.moderation&act=reject" class="inline-form">
          <?= Util::csrfField() ?><input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
          <input type="text" name="reason" maxlength="120" placeholder="驳回原因（可选，作者可见）">
          <button class="btn btn-sm">驳回</button>
        </form>
        <a class="link-btn" href="index.php?r=thread.view&id=<?= (int) $p['thread_id'] ?>" target="_blank">查看原帖</a>
      </div>
    </div>
  <?php endforeach ?>
  <?php if (empty($pending)): ?><p class="muted pad">没有待审核内容。</p><?php endif ?>
</section>

<section class="panel" id="ev-reports">
  <div class="panel-head">
    <h2>举报</h2>
    <span class="muted small">处理时可直接对作者下处罚，省一次跳转</span>
  </div>
  <?php foreach ($reports as $r): ?>
    <?php
    $key = (string) $r['target_type'] . ':' . (int) $r['target_id'];
    $tg = $reportTargets[$key] ?? null;
    $st = (string) $r['status'];
    ?>
    <div class="ev-item">
      <div class="ev-meta">
        <strong><?= Util::e($r['reason']) ?></strong>
        <em class="tag <?= $st === 'pending' ? 'tag-warn' : '' ?>"><?= $st === 'pending' ? '待处理' : ($st === 'resolved' ? '已处理' : '已驳回') ?></em>
        <span class="muted small">
          by <?= Util::e($r['reporter']) ?> · <?= Util::timeAgo($r['created_at']) ?>
        </span>
      </div>
      <?php if ($tg): ?>
        <div class="ev-body">
          对象：<?= Util::e($tg['author']) ?> —— <?= Util::e($tg['text']) ?>
          <?php if ($tg['thread_id'] > 0): ?>
            <a class="link-btn" href="index.php?r=thread.view&id=<?= (int) $tg['thread_id'] ?>" target="_blank">查看</a>
          <?php endif ?>
        </div>
      <?php endif ?>
      <?php if (! empty($r['detail'])): ?><div class="ev-note"><?= Util::e((string) $r['detail']) ?></div><?php endif ?>
      <?php if ($st === 'pending'): ?>
        <form method="post" action="index.php?r=admin.reports" class="ev-report-form">
          <?= Util::csrfField() ?>
          <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
          <select name="penalty_type" aria-label="同时处罚作者">
            <option value="">不处罚作者</option>
            <?php if ($tg && $tg['author'] !== ''): ?>
              <?php foreach ($typeOptions as $k => $label): ?>
                <?php if ($k === 'ban' && ! \Core\Perm::can($me, 'user.ban')) continue; ?>
                <option value="<?= $k ?>">同时<?= $label ?>作者</option>
              <?php endforeach ?>
            <?php endif ?>
          </select>
          <select name="penalty_days" aria-label="处罚时长">
            <option value="3">3 天</option>
            <option value="7">7 天</option>
            <option value="1">1 天</option>
            <?php if (\Core\Perm::can($me, 'user.ban')): ?><option value="">永久</option><?php endif ?>
          </select>
          <input type="text" name="penalty_reason" maxlength="120" placeholder="处罚原因（留空则写「举报核实后处理」）">
          <button class="btn btn-sm btn-primary" name="decision" value="resolved">标记处理</button>
          <button class="btn btn-sm" name="decision" value="dismissed">驳回举报</button>
        </form>
      <?php endif ?>
    </div>
  <?php endforeach ?>
  <?php if (empty($reports)): ?><p class="muted pad">暂无举报。</p><?php endif ?>
</section>

<section class="panel" id="ev-moves">
  <div class="panel-head">
    <h2>移动申请</h2>
    <span class="muted small">版主发起，管理员审核；管理员自己移动不需要审核</span>
  </div>
  <?php foreach ($moves as $m): ?>
    <div class="ev-item">
      <div class="ev-meta">
        <b><?= Util::e($m['title']) ?></b>
        <span class="muted small">
          <?= Util::e((string) $m['requester']) ?> 申请：
          <?= Util::e((string) $m['from_name']) ?> → <b><?= Util::e((string) $m['to_name']) ?></b>
          · <?= Util::timeAgo($m['created_at']) ?>
        </span>
      </div>
      <?php if (! empty($m['reason'])): ?><div class="ev-note">理由：<?= Util::e((string) $m['reason']) ?></div><?php endif ?>
      <div class="ev-acts">
        <form method="post" action="index.php?r=admin.events" class="inline-form">
          <?= Util::csrfField() ?>
          <input type="hidden" name="request_id" value="<?= (int) $m['id'] ?>">
          <input type="text" name="note" maxlength="120" placeholder="审核备注（可选）">
          <button class="btn btn-sm btn-primary" name="act" value="move-approve">通过并移动</button>
          <button class="btn btn-sm" name="act" value="move-reject">拒绝</button>
        </form>
        <a class="link-btn" href="index.php?r=thread.view&id=<?= (int) $m['thread_id'] ?>" target="_blank">查看原帖</a>
      </div>
    </div>
  <?php endforeach ?>
  <?php if (empty($moves)): ?><p class="muted pad">没有待审核的移动申请。</p><?php endif ?>
</section>
