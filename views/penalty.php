<?php
if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

/**
 * 被处罚人自查页（index.php?r=user.penalty）
 *
 * 只读。给被处罚人一个确定答案：被怎么处理了、到什么时候、为什么。
 * 不做申诉入口（本期不做），文案里指向管理员。
 *
 * @var array $rows
 */
use Core\Util;

$me = \Core\Auth::user();
?>
<div class="page-head">
  <h1>我的处罚记录</h1>
  <p class="muted">这里只有你自己能看到。对处罚有异议请联系管理员。</p>
</div>

<?php if (empty($rows)): ?>
  <section class="panel">
    <div class="empty"><b>没有处罚记录</b>你的账号状态正常。</div>
  </section>
<?php else: ?>
  <section class="panel">
    <table class="data-table">
      <thead><tr><th>时间</th><th>类型</th><th>范围</th><th>时长</th><th>原因</th><th>状态</th></tr></thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
          <?php [$state, $stateText] = \App\Penalty::stateOf($r); ?>
          <tr>
            <td class="muted small"><?= Util::e(\App\Penalty::fmt($r['created_at'])) ?></td>
            <td>
              <em class="tag <?= (string) $r['type'] === 'ban' ? 'tag-lock' : ((string) $r['type'] === 'mute' ? 'tag-warn' : '') ?>">
                <?= Util::e(\App\Penalty::TYPES[(string) $r['type']] ?? $r['type']) ?>
              </em>
            </td>
            <td class="small"><?= Util::e(\App\Penalty::scopeText($r)) ?></td>
            <td class="small"><?= (int) ($r['days'] ?? 0) > 0 ? (int) $r['days'] . ' 天' : '永久' ?></td>
            <td class="small"><?= Util::e((string) $r['reason']) ?></td>
            <td class="small"><?= $stateText ?><?php if ($state === 'active' && ! empty($r['expires_at'])): ?>
              <div class="faint">至 <?= Util::e(\App\Penalty::fmt($r['expires_at'])) ?></div>
            <?php endif ?></td>
          </tr>
        <?php endforeach ?>
      </tbody>
    </table>
  </section>
<?php endif ?>
