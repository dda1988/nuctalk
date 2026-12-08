<?php
if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

/**
 * 后台 · 处罚面板（index.php?r=admin.users&act=penalize&id=X）
 *
 * 左边目标用户卡片，右边处罚表单，下方处罚历史（含解除入口）。
 * 版主不进后台，所以这里的范围与时长判断与前台面板共用同一套数据源：
 * $isSiteWide 为真时可选全站/指定版块与永久，否则被锁在一个版块 + N 天内。
 *
 * @var array $target @var array $history @var array $activeMap @var array $types @var string $type
 * @var bool $isSiteWide @var array $myForums @var array $allForums @var int $forumId
 * @var int|null $maxDays @var int $minReason @var string|null $error @var string $from @var int $tid
 */
use Core\Util;

$me = \Core\Auth::user();
$forumOptions = $isSiteWide ? $allForums : $myForums;
$curForum = $forumId;
$revokeUrl = 'index.php?r=admin.users&act=revoke&id=' . (int) $target['id'];
$daysList = \App\Penalty::DAYS;
$canRevoke = \Core\Perm::can($me, 'user.penalty.revoke');
$typeLabels = $types;
?>
<div class="page-head with-action">
  <div>
    <h1>处罚 · <?= Util::e($target['username']) ?></h1>
    <p class="muted">
      处罚记录是事实来源，封禁只是它的投影；禁言与警告不会影响登录。
      <?php if (! $isSiteWide): ?>你的操作范围限于自己管理的版块，最长 <?= (int) ($maxDays ?? 7) ?> 天。<?php endif ?>
    </p>
  </div>
  <div class="head-btns">
    <a class="btn" href="index.php?r=admin.users">返回用户列表</a>
  </div>
</div>

<?php if (! empty($error)): ?>
  <div class="form-error"><span class="ico">!</span><span><?= Util::e($error) ?></span></div>
<?php endif ?>

<div class="pen-grid">
  <aside class="panel pen-target">
    <div class="panel-head"><h2>目标用户</h2></div>
    <div class="pt-user">
      <?= \Core\Avatar::img($target, 56, 'avatar-img') ?>
      <div>
        <div class="pt-name"><?= Util::e($target['username']) ?></div>
        <div class="pt-role"><?= \App\Group::badge($target) ?></div>
      </div>
    </div>
    <ul class="kv">
      <li><span class="k">注册</span><span class="v"><?= Util::e(date('Y-m-d', strtotime((string) $target['created_at']))) ?></span></li>
      <li><span class="k">主题 / 帖子</span><span class="v"><?= (int) $target['thread_count'] ?> / <?= (int) $target['post_count'] ?></span></li>
      <li><span class="k">最近活跃</span><span class="v"><?= Util::e(Util::timeAgo($target['last_seen_at'])) ?></span></li>
      <li><span class="k">账号状态</span><span class="v"><?= Util::e(['active' => '正常', 'banned' => '已封禁', 'pending' => '待验证', 'deleted' => '已注销'][$target['status']] ?? $target['status']) ?></span></li>
    </ul>
    <?php if (! empty($activeMap['ban']) || ! empty($activeMap['mute']) || ! empty($activeMap['warning'])): ?>
      <div class="pt-active">
        <div class="grp">当前生效</div>
        <?php foreach (['ban', 'mute', 'warning'] as $k): ?>
          <?php $r = $activeMap[$k]; if (! $r) continue; ?>
          <div class="pt-a-row">
            <em class="tag <?= $k === 'ban' ? 'tag-lock' : 'tag-warn' ?>"><?= Util::e(\App\Penalty::TYPES[$k]) ?></em>
            <span class="small muted"><?= Util::e(\App\Penalty::scopeText($r)) ?> · <?= Util::e(\App\Penalty::expiryText($r)) ?></span>
          </div>
        <?php endforeach ?>
      </div>
    <?php endif ?>
  </aside>

  <section class="panel form-panel">
    <div class="panel-head"><h2>执行处罚</h2></div>
    <form method="post" action="index.php?r=admin.users&act=penalize">
      <?= Util::csrfField() ?>
      <input type="hidden" name="id" value="<?= (int) $target['id'] ?>">
      <input type="hidden" name="from" value="<?= Util::e($from) ?>">
      <input type="hidden" name="tid" value="<?= (int) $tid ?>">

      <div class="form-row">
        <label>处罚类型
          <select name="type" id="pen-type">
            <?php foreach ($typeLabels as $k => $label): ?>
              <option value="<?= $k ?>" <?= $type === $k ? 'selected' : '' ?>><?= Util::e($label) ?></option>
            <?php endforeach ?>
          </select>
        </label>
        <?php if ($isSiteWide): ?>
          <label>范围
            <select name="scope_type" id="pen-scope">
              <option value="site">全站</option>
              <option value="forum" <?= $curForum > 0 ? 'selected' : '' ?>>指定版块</option>
            </select>
          </label>
          <label class="pen-forum">版块
            <select name="scope_id" id="pen-forum">
              <?php foreach ($forumOptions as $f): ?>
                <option value="<?= (int) $f['id'] ?>" <?= $curForum === (int) $f['id'] ? 'selected' : '' ?>><?= Util::e($f['name']) ?></option>
              <?php endforeach ?>
            </select>
          </label>
        <?php else: ?>
          <label>范围 <span class="muted small">锁定在你管理的版块</span>
            <input type="text" value="<?= Util::e($forumOptions[0]['name'] ?? '') ?>" disabled>
            <input type="hidden" name="scope_type" value="forum">
            <?php if (count($forumOptions) <= 1): ?>
              <input type="hidden" name="scope_id" value="<?= (int) $forumId ?>">
            <?php endif ?>
          </label>
          <?php if (count($forumOptions) > 1): ?>
            <label>切换版块
              <select name="scope_id">
                <?php foreach ($forumOptions as $f): ?>
                  <option value="<?= (int) $f['id'] ?>" <?= $forumId === (int) $f['id'] ? 'selected' : '' ?>><?= Util::e($f['name']) ?></option>
                <?php endforeach ?>
              </select>
            </label>
          <?php endif ?>
        <?php endif ?>
        <label>时长
          <select name="days" id="pen-days">
            <?php foreach ($daysList as $d): ?>
              <?php if ($maxDays !== null && $d > $maxDays) continue; ?>
              <option value="<?= (int) $d ?>"><?= (int) $d ?> 天</option>
            <?php endforeach ?>
            <?php if ($maxDays === null): ?>
              <option value="">永久</option>
            <?php endif ?>
          </select>
        </label>
      </div>

      <label class="pen-reason">原因 <span class="muted small">必填，至少 <?= (int) $minReason ?> 字，最多 200 字</span>
        <textarea name="reason" rows="3" maxlength="200" required
                  data-min="<?= (int) $minReason ?>"
                  placeholder="例：在技术版连续发布与主题无关的广告链接，已提醒两次。"></textarea>
        <span class="pen-count" id="pen-count">0 / 200</span>
      </label>

      <label class="check-line pen-confirm" id="pen-confirm">
        <input type="checkbox" name="confirm" value="1">
        我确认：封禁与永久处罚会立刻让对方退出登录，请再核对一次原因与对象。
      </label>

      <div class="form-actions">
        <button class="btn btn-primary" id="pen-submit">提交处罚</button>
        <span class="muted small">被处罚人会收到站内通知；解除后可再次处罚。</span>
      </div>
    </form>
  </section>
</div>

<section class="panel">
  <div class="panel-head"><h2>处罚记录</h2><span class="muted small">最近 <?= count($history) ?> 条</span></div>
  <?php if (empty($history)): ?>
    <div class="empty">这位用户还没有被处罚过。</div>
  <?php else: ?>
    <div class="tbl-wrap">
    <table class="data-table">
      <thead><tr><th>时间</th><th>类型</th><th>范围</th><th>时长</th><th>原因</th><th>操作人</th><th>状态</th><th></th></tr></thead>
      <tbody>
        <?php foreach ($history as $h): ?>
          <?php [$state, $stateText] = \App\Penalty::stateOf($h); ?>
          <tr>
            <td class="muted small"><?= Util::e(\App\Penalty::fmt($h['created_at'])) ?></td>
            <td><em class="tag <?= (string) $h['type'] === 'ban' ? 'tag-lock' : ((string) $h['type'] === 'mute' ? 'tag-warn' : '') ?>"><?= Util::e(\App\Penalty::TYPES[(string) $h['type']] ?? $h['type']) ?></em></td>
            <td class="small"><?= Util::e(\App\Penalty::scopeText($h)) ?></td>
            <td class="small"><?= (int) ($h['days'] ?? 0) > 0 ? (int) $h['days'] . ' 天' : '永久' ?></td>
            <td class="small"><?= Util::e((string) $h['reason']) ?></td>
            <td class="small"><?= Util::e((string) ($h['operator_name'] ?? '系统')) ?></td>
            <td class="small">
              <?= $state === 'active' ? '<b>' . $stateText . '</b>' : $stateText ?>
              <?php if ($state === 'revoked' && ! empty($h['revoke_reason'])): ?>
                <div class="faint"><?= Util::e((string) $h['revoke_reason']) ?></div>
              <?php endif ?>
            </td>
            <td>
              <?php if ($state === 'active' && $canRevoke): ?>
                <details class="rev-box">
                  <summary class="link-btn">解除</summary>
                  <form method="post" action="<?= $revokeUrl ?>" class="rev-form">
                    <?= Util::csrfField() ?>
                    <input type="hidden" name="pid" value="<?= (int) $h['id'] ?>">
                    <input type="text" name="reason" maxlength="120" placeholder="解除理由（必填）" required>
                    <button class="btn btn-sm">确认</button>
                  </form>
                </details>
              <?php endif ?>
            </td>
          </tr>
        <?php endforeach ?>
      </tbody>
    </table>
    </div>
  <?php endif ?>
</section>

<script>
(function () {
  var type = document.getElementById('pen-type');
  var days = document.getElementById('pen-days');
  var scope = document.getElementById('pen-scope');
  var forum = document.getElementById('pen-forum');
  var confirmBox = document.getElementById('pen-confirm');
  var textarea = document.querySelector('.pen-reason textarea');
  var count = document.getElementById('pen-count');
  var submit = document.getElementById('pen-submit');

  // 警告没有时长概念，禁言/封禁才需要
  function refresh() {
    if (!type) return;
    var isWarn = type.value === 'warning';
    if (days) { days.disabled = isWarn; }
    if (confirmBox) {
      var needConfirm = type.value === 'ban' || (days && days.value === '' && !isWarn);
      confirmBox.style.display = needConfirm ? '' : 'none';
      var cb = confirmBox.querySelector('input');
      if (cb && !needConfirm) { cb.checked = false; }
    }
    if (submit) {
      submit.textContent = isWarn ? '发出警告' : (type.value === 'mute' ? '执行禁言' : '执行封禁');
    }
    if (scope && forum) {
      forum.closest('.pen-forum').style.display = scope.value === 'forum' ? '' : 'none';
    }
  }
  if (type) { type.addEventListener('change', refresh); }
  if (days) { days.addEventListener('change', refresh); }
  if (scope) { scope.addEventListener('change', refresh); }
  if (textarea && count) {
    var upd = function () { count.textContent = textarea.value.length + ' / 200'; };
    textarea.addEventListener('input', upd); upd();
  }
  refresh();
})();
</script>
