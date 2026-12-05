<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 用户组管理。
 *
 * 上半部分：组的名字/颜色/星级/发帖验证码（每个组一行）。
 * 下半部分：低档组（游客/等待验证/实习会员/正式会员）的权限矩阵——
 * 勾上才是真的有，取消就立刻生效；版主及以上按角色档位固定，不在这里配。
 *
 * @var array $groups @var array $counts @var array $groupCounts @var array $perms
 * @var array $editable @var array $registry @var array $permGroups @var array $promoteTargets @var string $saved
 */
use Core\Util;
use Core\Perm;

$tierLabel = [
    'guest' => '游客档', 'member' => '会员档', 'moderator' => '版主档',
    'admin' => '管理档', 'founder' => '创始人档',
];
$palette = ['#4F72A8', '#1E6B3A', '#B3261E', '#8A5A00', '#5C6673', '#7A4E8C', '#0F6E7A', '#6C8EBF'];
?>
<div class="page-head"><h1>用户组</h1>
  <p class="muted">
    「档位」决定基础权限水平；游客、等待验证、实习会员、正式会员这四组的权限可以逐项勾选。
    版主、管理员、创始人按档位固定（创始人永远放行，且不能被降级或封禁）。
  </p>
</div>

<?php if (! empty($saved)): ?>
  <div class="form-ok"><span class="ico">✓</span><span><?= Util::e($saved) ?></span></div>
<?php endif ?>

<section class="panel">
  <div class="panel-head"><h2>组列表</h2>
    <span class="faint small">游客组用于未登录访客，系统组不可删除</span>
  </div>
  <?php foreach ($groups as $g): ?>
    <?php
    $gid = (int) $g['id'];
    if ($g['slug'] === 'guest') {
        $members = 0;
    } elseif ($g['slug'] === 'pending') {
        $members = (int) \Core\DB::scalar("SELECT COUNT(*) FROM users WHERE status <> 'active'");
    } else {
        $members = (int) ($groupCounts[$gid] ?? 0);
    }
    ?>
    <div class="group-row">
      <div class="group-name" style="color:<?= Util::e((string) ($g['color'] ?: '#5C6673')) ?>">
        <?= Util::e($g['name']) ?>
        <?php if ((int) $g['stars'] > 0): ?>
          <span class="ustars"><?= str_repeat('★', min(5, (int) $g['stars'])) ?></span>
        <?php endif ?>
      </div>
      <span class="faint small" style="flex:none;width:72px"><?= Util::e($tierLabel[$g['tier']] ?? $g['tier']) ?></span>
      <span class="faint small" style="flex:none;width:56px"><?= $g['slug'] === 'guest' ? '访客' : $members . ' 人' ?></span>

      <form method="post" action="index.php?r=admin.groups&act=save" class="group-form">
        <?= Util::csrfField() ?>
        <input type="hidden" name="id" value="<?= $gid ?>">
        <input type="text" name="name" value="<?= Util::e($g['name']) ?>" maxlength="24" aria-label="组名" required>
        <input type="color" name="color" value="<?= Util::e((string) ($g['color'] ?: '#4F72A8')) ?>" aria-label="颜色">
        <input type="number" name="stars" value="<?= (int) $g['stars'] ?>" min="0" max="5" aria-label="星级">
        <?php if ((string) $g['tier'] === 'guest'): ?>
          <span class="faint small" title="游客与等待验证都没有发帖权限，不需要发帖验证码">不可发帖</span>
        <?php elseif ((string) $g['tier'] !== 'member'): ?>
          <span class="faint small" title="版主、管理员、创始人属于管理组，发帖始终免验证码、免审核">免验证码 · 免审核</span>
        <?php else: ?>
          <label class="check-inline" title="该组发帖 / 回帖时需要输入验证码">
            <input type="checkbox" name="captcha_post" value="1" <?= (int) $g['captcha_post'] === 1 ? 'checked' : '' ?>>
            发帖验证码
          </label>
          <label class="check-inline" title="该组发的新主题与回复先进入待审队列，管理员/版主放行后才公开">
            <input type="checkbox" name="moderate_post" value="1" <?= (int) ($g['moderate_post'] ?? 0) === 1 ? 'checked' : '' ?>>
            发帖需审核
          </label>
        <?php endif ?>
        <button class="btn btn-sm">保存</button>
      </form>

      <span class="group-desc"><?= Util::e((string) $g['description']) ?></span>

      <?php if ((string) $g['tier'] === 'member'): ?>
        <form method="post" action="index.php?r=admin.groups&act=promote" class="group-promote">
          <?= Util::csrfField() ?>
          <input type="hidden" name="id" value="<?= $gid ?>">
          <span>转正规则：满</span>
          <input type="number" name="promote_posts" min="0" max="100000" step="1"
                 value="<?= (int) ($g['promote_posts'] ?? 0) ?>" aria-label="转正所需帖子数">
          <span>帖自动转正为</span>
          <select name="promote_to" aria-label="转正目标组">
            <option value="">不自动转正</option>
            <?php foreach ($promoteTargets as $t): ?>
              <?php if ((int) $t['id'] === $gid) continue; ?>
              <option value="<?= Util::e((string) $t['slug']) ?>"
                <?= (string) ($g['promote_to'] ?? '') === (string) $t['slug'] ? 'selected' : '' ?>><?= Util::e((string) $t['name']) ?></option>
            <?php endforeach ?>
          </select>
          <button class="btn btn-sm">保存</button>
          <span>主题/回复都计数，0 = 关闭</span>
        </form>
      <?php endif ?>
    </div>
  <?php endforeach ?>
</section>

<section class="panel">
  <div class="panel-head">
    <h2>组权限</h2>
    <span class="faint small">只对游客 / 等待验证 / 实习会员 / 正式会员生效</span>
  </div>
  <div class="pad">
    <p class="hint" style="margin-bottom:10px">
      「能发主题」与「能回帖」是两项独立权限；关掉发主题后，该组用户仍可浏览和回复。
      修改后立即生效，已登录用户下次请求就会按新权限判定。
    </p>

    <?php foreach ($groups as $g): ?>
      <?php
      $gid = (int) $g['id'];
      if (empty($editable[$gid])) {
          continue;
      }
      $mine = $perms[$gid] ?? [];
      ?>
      <details class="perm-box" <?= $g['slug'] === 'guest' ? 'open' : '' ?>>
        <summary>
          <b style="color:<?= Util::e((string) ($g['color'] ?: '#5C6673')) ?>"><?= Util::e($g['name']) ?></b>
          <span class="faint small">已授予 <?= count($mine) ?> 项</span>
        </summary>
        <form method="post" action="index.php?r=admin.groups&act=perms" class="perm-form">
          <?= Util::csrfField() ?>
          <input type="hidden" name="id" value="<?= $gid ?>">
          <?php foreach ($permGroups as $gkey => $glabel): ?>
            <?php
            $items = array_filter($registry, fn ($r) => ($r[0] ?? '') === $gkey);
            if (empty($items)) continue;
            ?>
            <div class="perm-cat"><?= Util::e($glabel) ?></div>
            <div class="perm-grid">
              <?php foreach ($items as $key => $meta): ?>
                <label class="check-inline">
                  <input type="checkbox" name="keys[]" value="<?= Util::e($key) ?>"
                    <?= in_array($key, $mine, true) ? 'checked' : '' ?>>
                  <?= Util::e($meta[1] ?? $key) ?>
                </label>
              <?php endforeach ?>
            </div>
          <?php endforeach ?>
          <div class="form-actions">
            <button class="btn btn-primary btn-sm">保存该组权限</button>
            <button type="button" class="btn btn-sm" onclick="this.form.querySelectorAll('input[name=\'keys[]\']').forEach(c=>c.checked=true)">全选</button>
            <button type="button" class="btn btn-sm" onclick="this.form.querySelectorAll('input[name=\'keys[]\']').forEach(c=>c.checked=false)">全不选</button>
          </div>
        </form>
      </details>
    <?php endforeach ?>
  </div>
</section>

<section class="panel">
  <div class="panel-head"><h2>怎么用</h2></div>
  <div class="pad">
    <ul style="padding-left:18px;line-height:2;font-size:12.5px">
      <li><b>游客</b>：未登录访客，只能浏览（不能发帖，所以这一行没有发帖验证码）。取消「查看版块」后整站需要登录才能浏览；
        也可以用 <a class="link" href="index.php?r=admin.settings">站点设置 → 注册与审核</a> 里的「禁止游客浏览」一键挡住。</li>
      <li><b>等待验证</b>：注册后开启验证时的过渡组，看不到内容也不能发帖（同样没有发帖验证码）。可在
        <a class="link" href="index.php?r=admin.settings">站点设置 → 注册与审核</a> 里选择是否启用验证。</li>
      <li><b>实习会员</b>：新注册用户的默认组，默认<b>需要发帖验证码</b>（防灌水）；<b>正式会员</b>：转正后的成员。两者都在会员档，
        权限完全独立。每行下面可以设「满 N 帖自动转正」，主题和回复都计数，默认实习会员满 20 帖转正式会员（0 帖即关闭）。</li>
      <li><b>发帖需审核</b>：勾上后该组的新主题与回复先进入「审核队列」，管理员或版主放行后才公开。
        和「版块管理 → 本版内容审核」「站点设置 → 全站内容审核」是或的关系，三处任意一处打开都会生效。
        版主、管理员、创始人属于管理组，始终免验证码、免审核。</li>
      <li><b>版主 / 管理员 / 创始人</b>：按角色档位固定，发帖始终免验证码、免审核（所以这三行没有勾选框）。
        创始人唯一且受保护；普通管理员由创始人任免，不能修改创始人，也不能互相修改。</li>
      <li>星级 0–5，只影响显示（★），不参与鉴权。</li>
    </ul>
    <p class="hint" style="margin-top:8px">颜色建议用调色板：<?php foreach ($palette as $c): ?><span class="tag" style="background:<?= $c ?>;color:#fff;border-color:<?= $c ?>"><?= $c ?></span><?php endforeach ?></p>
  </div>
</section>
