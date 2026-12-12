<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 用户管理：列表 + 单用户资料编辑。
 *
 * 账号保护：
 *  - 创始人唯一，任何人都不能降级/封禁它；只有创始人能动管理员。
 *  - 普通管理员只能把成员设为版主/会员，不能新增管理员。
 *  - 实习 ↔ 正式会员通过「用户组」下拉调整，权限差别在用户组页配置。
 *
 * @var array $users @var string $pg @var array|null $edit @var string|null $error
 * @var array $groups @var bool $isFounder @var string|null $createError @var array $createOld
 */
use Core\Util;

$statusNames = ['active' => '正常', 'banned' => '已封禁', 'pending' => '待验证', 'deleted' => '已注销'];
$me = \Core\Auth::user();
$actorRole = (string) ($me['role'] ?? 'member');
$regOpen = \Core\Schema::setting('register.enabled', '1') === '1';
$createOld = $createOld ?? [];
$old = static fn (string $k, string $d = ''): string => (string) ($createOld[$k] ?? $d);
// 可授予的角色：创始人不在下拉里出现（只有一个，且不能新增）
$assignable = $isFounder
    ? ['member' => '会员', 'moderator' => '版主', 'admin' => '管理员']
    : ['member' => '会员', 'moderator' => '版主'];
$memberGroups = array_values(array_filter($groups, fn ($g) => $g['tier'] === 'member'));
$canManage = static function (array $u) use ($actorRole): bool {
    if ((string) $u['role'] === 'founder') return false;              // 创始人行只读
    if ((string) $u['role'] === 'admin' && $actorRole !== 'founder') return false; // 管理员之间不互改
    return true;
};
?>
<div class="page-head with-action">
  <div>
    <h1>用户管理</h1>
    <p class="muted">
      共 <?= (int) \Core\DB::scalar('SELECT COUNT(*) FROM users') ?> 位会员 · 用户名唯一，仅管理员可修改。
      <?php if ($isFounder): ?>你是创始人：可以任免普通管理员，任何账号都动不了你。<?php endif ?>
    </p>
  </div>
  <div class="head-btns">
    <a class="btn btn-primary" href="#new-user">＋ 新建账号</a>
  </div>
</div>

<?php if (! empty($error)): ?>
  <div class="form-error"><span class="ico">!</span><span><?= Util::e($error) ?></span></div>
<?php endif ?>

<?php if ($edit !== null): ?>
<?php $locked = ! $canManage($edit); ?>
<section class="panel form-panel">
  <div class="panel-head">
    <h2>编辑用户 · <?= Util::e($edit['username']) ?> <?= \App\Group::badge($edit) ?></h2>
    <a class="link-btn" href="index.php?r=admin.users">返回列表</a>
  </div>
  <?php if ($locked): ?>
    <div class="form-error" style="border-color:#E3CE9A;background:#FBF3DF;color:#8A5A00">
      <span class="ico">!</span>
      <span><?= (string) $edit['role'] === 'founder' ? '创始人是站点所有者，资料只读。' : '只有创始人可以修改其他管理员的资料。' ?></span>
    </div>
  <?php endif ?>
  <form method="post" action="index.php?r=admin.users&act=save">
    <?= Util::csrfField() ?>
    <input type="hidden" name="id" value="<?= (int) $edit['id'] ?>">

    <div class="form-row">
      <label>用户名 <span class="muted small">2–16 位中英文/数字/_，全局唯一；不可用 admin、管理员等保留名</span>
        <input type="text" name="username" maxlength="16" required value="<?= Util::e($edit['username']) ?>" <?= $locked ? 'disabled' : '' ?>>
      </label>
      <label>邮箱 <span class="muted small">也用于找回密码</span>
        <input type="email" name="email" required value="<?= Util::e($edit['email']) ?>" <?= $locked ? 'disabled' : '' ?>>
      </label>
    </div>

    <div class="form-row">
      <label>角色
        <?php if ((string) $edit['role'] === 'founder'): ?>
          <input type="text" value="创始人（不可更改）" disabled>
        <?php else: ?>
          <select name="role" <?= $locked ? 'disabled' : '' ?>>
            <?php foreach ($assignable as $key => $label): ?>
              <option value="<?= $key ?>" <?= $edit['role'] === $key ? 'selected' : '' ?>><?= Util::e($label) ?></option>
            <?php endforeach ?>
            <?php if (! isset($assignable[$edit['role']])): ?>
              <option value="<?= Util::e($edit['role']) ?>" selected><?= Util::e(\Core\Perm::label((string) $edit['role'])) ?></option>
            <?php endif ?>
          </select>
        <?php endif ?>
      </label>
      <label>用户组
        <?php if ((string) $edit['role'] === 'member'): ?>
          <select name="group_id" <?= $locked ? 'disabled' : '' ?>>
            <?php foreach ($memberGroups as $g): ?>
              <option value="<?= (int) $g['id'] ?>" <?= (int) ($edit['group_id'] ?? 0) === (int) $g['id'] ? 'selected' : '' ?>>
                <?= Util::e($g['name']) ?>
              </option>
            <?php endforeach ?>
          </select>
        <?php else: ?>
          <input type="text" value="<?= Util::e(\App\Group::of($edit)['name']) ?>（跟随角色）" disabled>
        <?php endif ?>
      </label>
      <label>账号状态
        <?php if ((string) $edit['role'] === 'founder'): ?>
          <input type="text" value="正常（不可封禁）" disabled>
        <?php else: ?>
          <select name="status" <?= $locked ? 'disabled' : '' ?>>
            <?php foreach ($statusNames as $k => $v): ?>
              <option value="<?= $k ?>" <?= $edit['status'] === $k ? 'selected' : '' ?>><?= $v ?></option>
            <?php endforeach ?>
          </select>
        <?php endif ?>
      </label>
      <label>重置密码 <span class="muted small">留空不改</span>
        <input type="text" name="new_password" placeholder="至少 6 位，会踢掉所有登录" <?= $locked ? 'disabled' : '' ?>>
      </label>
    </div>

    <label>个人简介
      <textarea name="bio" rows="3" maxlength="200" <?= $locked ? 'disabled' : '' ?>><?= Util::e($edit['bio'] ?? '') ?></textarea>
    </label>

    <label class="check-line">
      <input type="checkbox" name="must_change_pw" value="1"
        <?= (int) ($edit['must_change_pw'] ?? 0) === 1 ? 'checked' : '' ?> <?= $locked ? 'disabled' : '' ?>>
      下次登录必须修改密码（配合上面的「重置密码」用：给个临时密码，让对方自己改掉）
    </label>

    <div class="kv-list">
      <div class="kv-row"><span>注册时间</span><span class="muted"><?= Util::e(Util::local((string) $edit['created_at'])) ?></span></div>
      <div class="kv-row"><span>最后活跃</span><span class="muted"><?= Util::e($edit['last_seen_at'] ?? '—') ?></span></div>
      <div class="kv-row"><span>内容量</span><span class="muted"><?= (int) $edit['thread_count'] ?> 主题 / <?= (int) $edit['post_count'] ?> 帖</span></div>
      <div class="kv-row"><span>前台主页</span><a class="link" href="index.php?r=user.profile&id=<?= (int) $edit['id'] ?>" target="_blank">user.profile&id=<?= (int) $edit['id'] ?></a></div>
    </div>

    <div class="form-actions">
      <button class="btn btn-primary" <?= $locked ? 'disabled' : '' ?>>保存</button>
      <a class="btn" href="index.php?r=admin.users">取消</a>
      <?php if ((string) $edit['status'] === 'pending'): ?>
        <button class="btn" formaction="index.php?r=admin.users&act=approve" formnovalidate>通过验证</button>
      <?php endif ?>
    </div>
  </form>
</section>
<?php endif ?>

<section class="panel form-panel" id="new-user">
  <div class="panel-head">
    <h2>新建账号</h2>
    <span class="muted small">不受「关闭注册」影响，任何阶段都能手动加人</span>
  </div>
  <?php if (! $regOpen): ?>
    <div class="hint-block">
      当前<b>注册已关闭</b>，新成员只能由这里手动创建。想恢复自助注册，去
      <a class="link" href="index.php?r=admin.settings">站点设置 → 注册与审核</a> 把开关重新勾上。
    </div>
  <?php endif ?>
  <?php if (! empty($createError)): ?>
    <div class="form-error"><span class="ico">!</span><span><?= Util::e($createError) ?></span></div>
  <?php endif ?>
  <form method="post" action="index.php?r=admin.users&act=create" id="new-user-form">
    <?= Util::csrfField() ?>
    <div class="form-row">
      <label>用户名 <span class="muted small">2–16 位中英文/数字/_，全局唯一；不可用 admin、管理员等保留名</span>
        <input type="text" name="username" maxlength="16" required value="<?= Util::e($old('username')) ?>" placeholder="例如 lin">
      </label>
      <label>邮箱 <span class="muted small">也用于找回密码</span>
        <input type="email" name="email" required value="<?= Util::e($old('email')) ?>" placeholder="name@example.com">
      </label>
      <label>初始密码 <span class="muted small">留空自动生成</span>
        <input type="text" name="password" id="new-user-pw" autocomplete="new-password" value=""
               placeholder="留空则随机生成 12 位">
      </label>
    </div>
    <div class="form-row">
      <label>角色
        <select name="role">
          <?php foreach ($assignable as $key => $label): ?>
            <option value="<?= $key ?>" <?= $old('role', 'member') === $key ? 'selected' : '' ?>><?= Util::e($label) ?></option>
          <?php endforeach ?>
        </select>
      </label>
      <label>用户组 <span class="muted small">仅会员档有效，其余跟随角色</span>
        <select name="group_id">
          <?php foreach ($memberGroups as $g): ?>
            <option value="<?= (int) $g['id'] ?>" <?= (string) $old('group_id') === (string) $g['id'] ? 'selected' : '' ?>>
              <?= Util::e($g['name']) ?>
            </option>
          <?php endforeach ?>
        </select>
      </label>
    </div>
    <label class="check-line">
      <input type="checkbox" name="force_change" value="1" checked>
      要求对方首次登录时修改密码（推荐：初始密码只用于这一次登录）
    </label>
    <div class="form-actions">
      <button class="btn btn-primary">创建账号</button>
      <button type="button" class="btn" data-act="gen">随机生成密码</button>
      <button type="button" class="btn" data-act="copy">复制密码</button>
      <span class="muted small">建好即为「正常」状态，可直接登录；不会发验证邮件。</span>
    </div>
  </form>
  <script>
  // 生成/复制都放在前端：密码只在「创建」那一次请求里出现，服务端不存明文。
  (function () {
    var form = document.getElementById('new-user-form');
    var pw = document.getElementById('new-user-pw');
    if (!form || !pw) return;
    var rnd = new Uint32Array(1);
    function pick(s) { crypto.getRandomValues(rnd); return s.charAt(rnd[0] % s.length); }
    form.addEventListener('click', function (e) {
      var act = e.target.getAttribute('data-act');
      if (act === 'gen') {
        var low = 'abcdefghijkmnpqrstuvwxyz', up = 'ABCDEFGHJKLMNPQRSTUVWXYZ', num = '23456789', all = low + up + num, s = '';
        s += pick(low) + pick(up) + pick(num);
        for (var i = 0; i < 9; i++) s += pick(all);
        pw.value = s; pw.focus(); pw.select();
      } else if (act === 'copy') {
        if (!pw.value) { pw.focus(); return; }
        pw.focus(); pw.select();
        if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(pw.value); }
        else { try { document.execCommand('copy'); } catch (err) {} }
      }
    });
  })();
  </script>
</section>

<section class="panel">
  <?php
  // 3.5.0：筛选。处罚状态以处罚表为准，status 只反映「封禁」投影。
  $filter = $filter ?? 'all';
  $penMap = $penMap ?? [];
  $canBan = \Core\Perm::can($me, 'user.ban');
  ?>
  <div class="list-filter">
    <?php foreach ([['all', '全部'], ['punished', '处罚中'], ['banned', '已封禁']] as [$fk, $fl]): ?>
      <a class="lf<?= $filter === $fk ? ' on' : '' ?>" href="index.php?r=admin.users<?= $fk === 'all' ? '' : '&filter=' . $fk ?>"><?= $fl ?></a>
    <?php endforeach ?>
  </div>
  <div class="tbl-wrap">
  <table class="data-table">
    <thead><tr><th>ID</th><th>用户名</th><th>邮箱</th><th>角色 / 用户组</th><th>状态</th><th>操作</th></tr></thead>
    <tbody>
      <?php foreach ($users as $u): ?>
        <?php
        $locked = ! $canManage($u);
        $pen = $penMap[(int) $u['id']] ?? [];
        $pBan = null; $pMute = null;
        foreach ($pen as $pr) {
            if (($pr['type'] ?? '') === 'ban' && $pBan === null) { $pBan = $pr; }
            if (($pr['type'] ?? '') === 'mute' && $pMute === null) { $pMute = $pr; }
        }
        ?>
        <tr>
          <td><?= (int) $u['id'] ?></td>
          <td><a href="index.php?r=user.profile&id=<?= (int) $u['id'] ?>"><?= Util::e($u['username']) ?></a>
            <?php if ((string) $u['role'] === 'founder'): ?><em class="tag tag-featured">创始人</em><?php endif ?>
          </td>
          <td class="muted"><?= Util::e($u['email']) ?></td>
          <td><?= \App\Group::badge($u) ?></td>
          <td>
            <?php if ($pBan): ?>
              <em class="tag tag-lock">已封禁</em>
              <span class="small muted"><?= Util::e(\App\Penalty::expiryText($pBan)) ?></span>
            <?php elseif ($pMute): ?>
              <em class="tag tag-warn">禁言中</em>
              <span class="small muted">至 <?= Util::e(\App\Penalty::fmt($pMute['expires_at'] ?? null)) ?></span>
            <?php elseif ($u['status'] === 'pending'): ?>
              <em class="tag tag-warn">待验证</em>
            <?php elseif ($u['status'] === 'deleted'): ?>
              <em class="tag">已注销</em>
            <?php elseif ($u['status'] === 'banned'): ?>
              <em class="tag tag-lock">已封禁</em>
            <?php else: ?>
              <?= Util::e($statusNames[$u['status']] ?? $u['status']) ?>
            <?php endif ?>
          </td>
          <td class="cell-ops">
            <a class="link-btn" href="index.php?r=admin.users&act=edit&id=<?= (int) $u['id'] ?>">编辑</a>
            <?php if ((string) $u['status'] === 'pending'): ?>
              <form method="post" action="index.php?r=admin.users&act=approve" class="inline-form">
                <?= Util::csrfField() ?>
                <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                <button class="link-btn">通过验证</button>
              </form>
            <?php endif ?>
            <?php if (! $locked): ?>
              <form method="post" action="index.php?r=admin.users&act=role" class="inline-form">
                <?= Util::csrfField() ?>
                <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                <select name="role" onchange="this.form.submit()" class="mini-select">
                  <?php foreach ($assignable as $key => $label): ?>
                    <option value="<?= $key ?>" <?= $u['role'] === $key ? 'selected' : '' ?>><?= Util::e($label) ?></option>
                  <?php endforeach ?>
                  <?php if (! isset($assignable[$u['role']])): ?>
                    <option value="<?= Util::e($u['role']) ?>" selected><?= Util::e(\Core\Perm::label((string) $u['role'])) ?></option>
                  <?php endif ?>
                </select>
              </form>
              <?php
              // 处罚下拉：三项按权限逐条显示，最后一项是历史记录（也是解除入口）。
              $penBase = 'index.php?r=admin.users&act=penalize&id=' . (int) $u['id'];
              $canWarn = \Core\Perm::can($me, 'user.warn');
              $canMute = \Core\Perm::can($me, 'user.mute');
              ?>
              <details class="pen-menu">
                <summary class="link-btn pen-trigger">处罚 ▾</summary>
                <div class="pen-pop">
                  <?php if ($canWarn): ?><a href="<?= $penBase ?>&type=warning">警告…</a><?php endif ?>
                  <?php if ($canMute): ?><a href="<?= $penBase ?>&type=mute">禁言…</a><?php endif ?>
                  <?php if ($canBan): ?><a href="<?= $penBase ?>&type=ban" class="danger">封禁…</a><?php endif ?>
                  <a href="<?= $penBase ?>">处罚记录</a>
                </div>
              </details>
            <?php endif ?>
          </td>
        </tr>
      <?php endforeach ?>
    </tbody>
  </table>
  </div>
  <?= $pg ?>
</section>
