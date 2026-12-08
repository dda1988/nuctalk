<?php
if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

/**
 * 前台 · 处罚面板（index.php?r=user.penalize&id=X&forum=Y）
 *
 * 版主唯一的处罚入口：范围锁在自己管理的版块，时长受设置项限制，没有封禁。
 * 管理员从帖子页进来时与后台面板等价（可选全站、可永久）。
 *
 * @var array $target @var array $history @var array $types @var string $type
 * @var bool $isSiteWide @var array $allForums @var int $forumId @var int|null $maxDays
 * @var int $minReason @var string|null $error @var string $from @var int $tid
 */
use Core\Util;
use Core\DB;

$me = \Core\Auth::user();
$forumOptions = $isSiteWide ? $allForums : DB::all(
    "SELECT f.id, f.name FROM forums f JOIN forum_moderators m ON m.forum_id = f.id
     WHERE m.user_id = ? AND f.type = 'forum' ORDER BY f.position, f.id",
    [(int) $me['id']]
);
if (! $isSiteWide) {
    // 版主只看到本版的处罚记录：别人的版务历史与他无关
    $history = array_values(array_filter($history, function ($h) use ($forumId) {
        return (string) $h['scope_type'] === 'forum' && (int) ($h['scope_id'] ?? 0) === $forumId;
    }));
}
$backUrl = $from === 'thread' && $tid > 0 ? 'index.php?r=thread.view&id=' . $tid : '';
?>
<div class="page-head with-action">
  <div>
    <h1>处罚 · <?= Util::e($target['username']) ?></h1>
    <p class="muted">
      <?php if ($isSiteWide): ?>
        全站处罚；封禁会让对方立刻退出登录。
      <?php else: ?>
        你在本版的处罚：范围锁定 <?= Util::e(((string) ($forumOptions[0]['name'] ?? '')) ?: '本版') ?>，最长 <?= (int) ($maxDays ?? 7) ?> 天。
      <?php endif ?>
    </p>
  </div>
  <div>
    <?php if ($backUrl !== ''): ?><a class="btn" href="<?= $backUrl ?>">返回主题</a><?php endif ?>
  </div>
</div>

<?php if (! empty($error)): ?>
  <div class="form-error"><span class="ico">!</span><span><?= Util::e($error) ?></span></div>
<?php endif ?>

<section class="panel form-panel">
  <div class="panel-head">
    <h2>对 <?= Util::e($target['username']) ?> 执行处罚</h2>
    <span class="muted small"><?= \App\Group::badge($target) ?></span>
  </div>
  <form method="post" action="index.php?r=user.penalize&id=<?= (int) $target['id'] ?>">
    <?= Util::csrfField() ?>
    <input type="hidden" name="from" value="<?= Util::e($from) ?>">
    <input type="hidden" name="tid" value="<?= (int) $tid ?>">

    <div class="form-row">
      <label>处罚类型
        <select name="type" id="pen-type">
          <?php foreach ($types as $k => $label): ?>
            <option value="<?= $k ?>" <?= $type === $k ? 'selected' : '' ?>><?= Util::e($label) ?></option>
          <?php endforeach ?>
        </select>
      </label>
      <?php if ($isSiteWide): ?>
        <label>范围
          <select name="scope_type" id="pen-scope">
            <option value="site">全站</option>
            <option value="forum">指定版块</option>
          </select>
        </label>
        <label class="pen-forum" style="display:none">版块
          <select name="scope_id">
            <?php foreach ($allForums as $f): ?>
              <option value="<?= (int) $f['id'] ?>"><?= Util::e($f['name']) ?></option>
            <?php endforeach ?>
          </select>
        </label>
      <?php else: ?>
        <label>范围 <span class="muted small">已锁定</span>
          <select name="scope_id">
            <?php foreach ($forumOptions as $f): ?>
              <option value="<?= (int) $f['id'] ?>" <?= $forumId === (int) $f['id'] ? 'selected' : '' ?>><?= Util::e($f['name']) ?></option>
            <?php endforeach ?>
          </select>
          <input type="hidden" name="scope_type" value="forum">
        </label>
      <?php endif ?>
      <label>时长
        <select name="days" id="pen-days">
          <?php foreach (\App\Penalty::DAYS as $d): ?>
            <?php if ($maxDays !== null && $d > $maxDays) continue; ?>
            <option value="<?= (int) $d ?>" <?= $d === 3 ? 'selected' : '' ?>><?= (int) $d ?> 天</option>
          <?php endforeach ?>
          <?php if ($maxDays === null): ?><option value="">永久</option><?php endif ?>
        </select>
      </label>
    </div>

    <label class="pen-reason">原因 <span class="muted small">必填，至少 <?= (int) $minReason ?> 字</span>
      <textarea name="reason" rows="3" maxlength="200" required
                placeholder="例：在技术版连续发布与主题无关的广告链接，已提醒两次。"></textarea>
      <span class="pen-count" id="pen-count">0 / 200</span>
    </label>

    <label class="check-line pen-confirm" id="pen-confirm">
      <input type="checkbox" name="confirm" value="1">
      我确认：封禁与永久处罚会立刻让对方退出登录。
    </label>

    <div class="form-actions">
      <button class="btn btn-primary" id="pen-submit">提交处罚</button>
      <span class="muted small">对方会收到站内通知。</span>
    </div>
  </form>
</section>

<?php if (! empty($history)): ?>
<section class="panel">
  <div class="panel-head"><h2>处罚记录</h2></div>
  <div class="tbl-wrap">
  <table class="data-table">
    <thead><tr><th>时间</th><th>类型</th><th>范围</th><th>时长</th><th>原因</th><th>状态</th></tr></thead>
    <tbody>
      <?php foreach ($history as $h): ?>
        <?php [$state, $stateText] = \App\Penalty::stateOf($h); ?>
        <tr>
          <td class="muted small"><?= Util::e(\App\Penalty::fmt($h['created_at'])) ?></td>
          <td><?= Util::e(\App\Penalty::TYPES[(string) $h['type']] ?? $h['type']) ?></td>
          <td class="small"><?= Util::e(\App\Penalty::scopeText($h)) ?></td>
          <td class="small"><?= (int) ($h['days'] ?? 0) > 0 ? (int) $h['days'] . ' 天' : '永久' ?></td>
          <td class="small"><?= Util::e((string) $h['reason']) ?></td>
          <td class="small"><?= $stateText ?></td>
        </tr>
      <?php endforeach ?>
    </tbody>
  </table>
  </div>
</section>
<?php endif ?>

<script>
(function () {
  var type = document.getElementById('pen-type');
  var days = document.getElementById('pen-days');
  var scope = document.getElementById('pen-scope');
  var confirmBox = document.getElementById('pen-confirm');
  var textarea = document.querySelector('.pen-reason textarea');
  var count = document.getElementById('pen-count');
  var submit = document.getElementById('pen-submit');
  function refresh() {
    if (!type) return;
    var isWarn = type.value === 'warning';
    if (days) days.disabled = isWarn;
    if (confirmBox) {
      var need = type.value === 'ban' || (days && days.value === '' && !isWarn);
      confirmBox.style.display = need ? '' : 'none';
      var cb = confirmBox.querySelector('input');
      if (cb && !need) cb.checked = false;
    }
    if (submit) submit.textContent = isWarn ? '发出警告' : (type.value === 'mute' ? '执行禁言' : '执行封禁');
    if (scope) {
      var box = document.querySelector('.pen-forum');
      if (box) box.style.display = scope.value === 'forum' ? '' : 'none';
    }
  }
  if (type) type.addEventListener('change', refresh);
  if (days) days.addEventListener('change', refresh);
  if (scope) scope.addEventListener('change', refresh);
  if (textarea && count) {
    var upd = function () { count.textContent = textarea.value.length + ' / 200'; };
    textarea.addEventListener('input', upd); upd();
  }
  refresh();
})();
</script>
