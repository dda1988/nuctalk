<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 版块管理。
 *
 * 设计取向：把「结构」直接画出来，而不是让站长在一张平表里靠缩进脑补。
 * 每个分区一张卡片，卡片里是它下面的版块；排序用 ↑↓ 点一下就换位，
 * 不再手填「小的在前」的数字。
 *
 * @var array $forums @var array|null $edit
 * @var int|false $firstCat
 * @var array $accessGroups @var array $deniedGroups @var array $moderatorIds @var array $moderatorUsers
 * @var array $denyCounts @var array $modCounts
 * @var array|null $postGate @var array $gateCounts @var int[] $gatedIds
 */
use Core\Util;

$icons = ['chat', 'tech', 'qa', 'notice', 'resource', 'photo', 'music', 'movie', 'game', 'food',
          'travel', 'sport', 'pet', 'job', 'study', 'finance', 'car', 'health', 'market', 'admin'];
$iconNames = [
    'chat' => '闲聊', 'tech' => '代码', 'qa' => '问答', 'notice' => '公告', 'resource' => '资源',
    'photo' => '摄影', 'music' => '音乐', 'movie' => '影视', 'game' => '游戏', 'food' => '美食',
    'travel' => '旅行', 'sport' => '运动', 'pet' => '宠物', 'job' => '职场', 'study' => '学习',
    'finance' => '财经', 'car' => '汽车', 'health' => '健康', 'market' => '闲置', 'admin' => '站务',
];

$isNew = empty($edit['id']);
$curType = (string) ($edit['type'] ?? 'forum');
$curIcon = (string) ($edit['icon'] ?? '');
$curParent = (int) ($edit['parent_id'] ?? 0);
// 分区下的版块怎么排：0/1 单列明细，2/3/4 网格列数
$curCols = in_array((int) ($edit['cols'] ?? 0), [2, 3, 4], true) ? (int) $edit['cols'] : 0;
// 新建版块默认挂到第一个分区，避免「建完了前台看不见」
if ($isNew && $curType === 'forum' && $curParent === 0 && $firstCat) {
    $curParent = (int) $firstCat;
}

// ---------- 列表数据：分区 → 其下版块 ----------
$cats = [];
$children = [];
foreach ($forums as $f) {
    if (($f['type'] ?? '') === 'category' && empty($f['parent_id'])) {
        $cats[(int) $f['id']] = $f;
        $children[(int) $f['id']] = [];
    }
}
$orphans = [];
foreach ($forums as $f) {
    if (($f['type'] ?? '') !== 'forum') {
        continue;
    }
    $pid = (int) ($f['parent_id'] ?? 0);
    if ($pid > 0 && isset($children[$pid])) {
        $children[$pid][] = $f;
    } else {
        $orphans[] = $f;
    }
}
$catCount = count($cats);

/** 一个名次的 ↑↓ 表单：一个 form 两个按钮，服务端读 dir */
$moveForm = static function (string $id, bool $up, bool $down, string $what): string {
    return '<form method="post" action="index.php?r=admin.forums&act=move" class="inline-form mv-form">'
        . Util::csrfField()
        . '<input type="hidden" name="id" value="' . $id . '">'
        . '<button class="mv-btn" name="dir" value="up" title="上移' . $what . '"'
        . ($up ? '' : ' disabled') . ' aria-label="上移">↑</button>'
        . '<button class="mv-btn" name="dir" value="down" title="下移' . $what . '"'
        . ($down ? '' : ' disabled') . ' aria-label="下移">↓</button>'
        . '</form>';
};
?>
<div class="page-head with-action">
  <div>
    <h1>版块管理</h1>
    <p class="muted">只有两级：<b>分区</b>是首页的大标题，<b>版块</b>是分区下面的入口。顺序用 ↑↓ 调，点完立即生效。</p>
  </div>
  <div class="head-btns">
    <a class="btn" href="index.php?r=admin.forums&act=edit&new=category#edit">＋ 新建分区</a>
    <a class="btn btn-primary" href="index.php?r=admin.forums&act=edit&new=forum<?= $firstCat ? '&parent=' . (int) $firstCat : '' ?>#edit">＋ 新建版块</a>
  </div>
</div>

<?php if ($edit !== null): ?>
<section class="panel form-panel" id="edit">
  <div class="panel-head">
    <h2><?= $isNew ? ($curType === 'category' ? '新建分区' : '新建版块') : '编辑「' . Util::e((string) $edit['name']) . '」' ?></h2>
    <span class="rt muted small"><?= $curType === 'category' ? '分区：首页的大标题' : '版块：分区下的入口' ?></span>
  </div>
  <form method="post" action="index.php?r=admin.forums&act=save">
    <?= Util::csrfField() ?>
    <input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
    <input type="hidden" name="type" value="<?= Util::e($curType) ?>">

    <div class="fsec-t">基本信息</div>
    <div class="form-row">
      <label>名称
        <input type="text" name="name" value="<?= Util::e($edit['name'] ?? '') ?>" required
          placeholder="<?= $curType === 'category' ? '例如：技术交流' : '例如：前端开发' ?>">
      </label>
      <label>标识 slug
        <span class="muted small">英文/数字/_-，用于网址，唯一</span>
        <input type="text" name="slug" value="<?= Util::e($edit['slug'] ?? '') ?>" required placeholder="frontend">
      </label>
    </div>
    <label>简介 <span class="muted small">可选，显示在版块列表里</span>
      <input type="text" name="description" value="<?= Util::e($edit['description'] ?? '') ?>"></label>

    <?php if ($curType === 'forum'): ?>
      <div class="form-row">
        <label>所属分区
          <span class="muted small"><?= $catCount === 0 ? '还没有分区，保存时会自动建一个「默认分区」' : '版块只能挂在分区下' ?></span>
          <select name="parent_id">
            <?php if ($catCount === 0): ?>
              <option value="0">（会自动创建默认分区）</option>
            <?php endif ?>
            <?php foreach ($cats as $cid => $cf): ?>
              <option value="<?= $cid ?>" <?= $curParent === $cid ? 'selected' : '' ?>>
                <?= Util::e((string) $cf['name']) ?>
              </option>
            <?php endforeach ?>
          </select>
        </label>
        <label>状态
          <span class="muted small">关闭后本版不能发新帖</span>
          <select name="status">
            <option value="open" <?= ($edit['status'] ?? '') === 'open' ? 'selected' : '' ?>>开放</option>
            <option value="closed" <?= ($edit['status'] ?? '') === 'closed' ? 'selected' : '' ?>>关闭</option>
          </select>
        </label>
      </div>
    <?php else: ?>
      <label>状态
        <span class="muted small">关闭后仍然显示标题，但下面没有可进入的版块</span>
        <select name="status">
          <option value="open" <?= ($edit['status'] ?? '') === 'open' ? 'selected' : '' ?>>开放</option>
          <option value="closed" <?= ($edit['status'] ?? '') === 'closed' ? 'selected' : '' ?>>关闭</option>
        </select>
      </label>
    <?php endif ?>

    <?php if ($curType === 'category'): ?>
      <div class="fsec-t">首页外观</div>
      <div class="field">
        <span>版块排列<em>这个分区下的版块在首页怎么摆；横向最多四列，窄屏会自动降列</em></span>
        <div class="col-picker">
          <label class="col-choice<?= $curCols === 0 ? ' on' : '' ?>">
            <input type="radio" name="cols" value="0" <?= $curCols === 0 ? 'checked' : '' ?>>
            <b>单列明细</b><i>传统列表：主题数、帖数、今日、最后发表</i>
          </label>
          <?php foreach ([2, 3, 4] as $n): ?>
            <label class="col-choice<?= $curCols === $n ? ' on' : '' ?>">
              <input type="radio" name="cols" value="<?= $n ?>" <?= $curCols === $n ? 'checked' : '' ?>>
              <b><?= $n ?> 列卡片</b><i>版块并排成 <?= $n ?> 格，图标 + 简介</i>
            </label>
          <?php endforeach ?>
        </div>
        <p class="hint">横向排列适合版块多、名字短的分区（例如「站务」下的公告/建议/举报）。单列明细多了「最后发表」一列，信息更全。</p>
      </div>
    <?php endif ?>

    <?php if ($curType === 'forum'): ?>
      <div class="fsec-t">外观</div>
      <div class="field">
        <span>版块图标<em>显示在首页版块列表左侧，可不选</em></span>
        <div class="icon-picker">
          <label class="icon-choice<?= $curIcon === '' ? ' on' : '' ?>">
            <input type="radio" name="icon" value="" <?= $curIcon === '' ? 'checked' : '' ?>>
            <span class="icon-none">无</span>
          </label>
          <?php foreach ($icons as $ic): ?>
            <label class="icon-choice<?= $curIcon === $ic ? ' on' : '' ?>" title="<?= Util::e($iconNames[$ic] ?? $ic) ?>">
              <input type="radio" name="icon" value="<?= Util::e($ic) ?>" <?= $curIcon === $ic ? 'checked' : '' ?>>
              <img src="assets/forum-icons/<?= Util::e($ic) ?>.svg" width="30" height="30" alt="">
            </label>
          <?php endforeach ?>
        </div>
      </div>

      <?php
      $denyN = count($deniedGroups);
      $modN = count($moderatorIds);
      // null = 没启用发帖组限制；数组 = 启用，键是允许发帖的组 slug
      $gateOn = is_array($postGate);
      $gateN = $gateOn ? count($postGate) : 0;
      // 游客与「等待验证」本来就发不了帖，不放进白名单让人误解
      $postGroups = array_values(array_filter(
          $accessGroups,
          static fn (array $g): bool => in_array((string) $g['tier'], ['member', 'moderator'], true)
      ));
      ?>
      <details class="fsec" <?= ($denyN > 0 || $modN > 0 || $gateOn || (int) ($edit['moderate'] ?? 0) === 1) ? 'open' : '' ?>>
        <summary>
          访问与审核
          <span class="fsec-sum">
            <?= (int) ($edit['moderate'] ?? 0) === 1 ? '发帖需审核' : '发帖直接公开' ?>
            · <?= $gateOn ? ($gateN > 0 ? '可发帖 ' . $gateN . ' 组' : '只读') : '不限发帖组' ?>
            · 禁止 <?= $denyN ?> 组 · 版主 <?= $modN ?> 人
          </span>
        </summary>
        <div class="fsec-body">
          <label class="check-inline">
            <input type="checkbox" name="moderate" value="1" <?= (int) ($edit['moderate'] ?? 0) === 1 ? 'checked' : '' ?>>
            本版新主题与新回复先进入「审核队列」，放行后才公开
          </label>
          <p class="hint">管理组（版主 / 管理员 / 创始人）不受这里与「用户组」「全站审核」的限制，始终直接发布。三处任意一处打开都会生效。</p>

          <div class="field">
            <span>可发帖的用户组<em>只控制「发新主题」和「回复」，不影响浏览</em></span>
            <label class="check-inline">
              <input type="checkbox" name="post_gate" value="1" id="postGateOn" <?= $gateOn ? 'checked' : '' ?>>
              启用发帖组限制（只有下面勾选的用户组能在本版发帖）
            </label>
            <div class="check-groups" id="postGateGroups">
              <?php foreach ($postGroups as $pg): ?>
                <?php $pSlug = (string) $pg['slug']; ?>
                <label class="check-inline">
                  <input type="checkbox" name="post_groups[]" value="<?= Util::e($pSlug) ?>"
                    <?= $gateOn && array_key_exists($pSlug, $postGate) ? 'checked' : '' ?>>
                  <?= Util::e((string) $pg['name']) ?>
                </label>
              <?php endforeach ?>
            </div>
            <p class="hint">
              管理员与创始人始终可以发帖，不受此限制（所以一个组都不勾，本版就是「只读版块」，适合公告、归档）。
              游客与「等待验证」本来就没有发帖权限，不在名单里。勾选的组仍要满足「用户组 → 发帖」的总开关。
            </p>
            <script>
            (function () {
              var on = document.getElementById('postGateOn');
              var box = document.getElementById('postGateGroups');
              if (!on || !box) return;
              function sync() {
                box.style.opacity = on.checked ? '' : '.45';
                box.querySelectorAll('input').forEach(function (i) { i.disabled = !on.checked; });
              }
              on.addEventListener('change', sync);
              sync();
            })();
            </script>
          </div>

          <div class="field">
            <span>禁止访问的用户组<em>勾选后，该组打开本版会被拒绝（403），首页也不再列出</em></span>
            <div class="check-groups">
              <?php foreach ($accessGroups as $ag): ?>
                <label class="check-inline">
                  <input type="checkbox" name="deny_groups[]" value="<?= Util::e((string) $ag['slug']) ?>"
                    <?= in_array((string) $ag['slug'], $deniedGroups, true) ? 'checked' : '' ?>>
                  <?= Util::e((string) $ag['name']) ?>
                </label>
              <?php endforeach ?>
            </div>
            <p class="hint">管理员与创始人不会出现在这里，永远不会被版块规则挡住；勾「版主」会挡住其它版块的版主，本版版主由下面的名单豁免。</p>
          </div>

          <div class="field">
            <span>本版版主<em>版主、管理员、创始人都可被任命（挂名不改变管理员权限）；本版版主不受上面的禁止访问限制</em></span>
            <?php $roleTag = ['moderator' => '版主', 'admin' => '管理员', 'founder' => '创始人']; ?>
            <?php if (! empty($moderatorUsers)): ?>
              <div class="check-groups">
                <?php foreach ($moderatorUsers as $mu): ?>
                  <label class="check-inline">
                    <input type="checkbox" name="moderators[]" value="<?= (int) $mu['id'] ?>"
                      <?= in_array((int) $mu['id'], $moderatorIds, true) ? 'checked' : '' ?>>
                    <?= Util::e((string) $mu['username']) ?>
                    <?php $muRole = (string) ($mu['role'] ?? 'moderator'); ?>
                    <?php if ($muRole !== 'moderator'): ?><span class="faint small">（<?= Util::e($roleTag[$muRole] ?? $muRole) ?>）</span><?php endif ?>
                    <?php if ((string) $mu['status'] !== 'active'): ?><span class="faint small">（已停用）</span><?php endif ?>
                  </label>
                <?php endforeach ?>
              </div>
            <?php else: ?>
              <p class="hint">站内还没有可任命的成员（版主、管理员或创始人）。先到「用户管理」把成员设为版主，再回来指定本版版主。</p>
            <?php endif ?>
          </div>
        </div>
      </details>
    <?php endif ?>

    <div class="form-actions">
      <button class="btn btn-primary"><?= $isNew ? '创建' : '保存修改' ?></button>
      <a class="btn" href="index.php?r=admin.forums">取消</a>
      <?php if (! $isNew): ?>
        <span class="tail">类型创建后不可更改；需要调整结构请新建一个再迁移内容。</span>
      <?php endif ?>
    </div>
  </form>
</section>
<?php endif ?>

<?php if ($forums === []): ?>
  <section class="panel empty-panel">
    <p><b>还没有任何版块。</b>先建一个分区（首页的大标题），再往里加版块。</p>
    <a class="btn btn-primary" href="index.php?r=admin.forums&act=edit&new=category#edit">＋ 新建分区</a>
  </section>
<?php endif ?>

<?php $ci = 0; $catTotal = count($cats); foreach ($cats as $cid => $cat): $ci++; ?>
  <?php $list = $children[$cid]; ?>
  <section class="panel fcard">
    <div class="fcard-h">
      <div class="fh-main">
        <b><?= Util::e((string) $cat['name']) ?></b>
        <span class="fh-meta">
          <span class="mono faint">/<?= Util::e((string) $cat['slug']) ?></span>
          · <?= count($list) ?> 个版块
          <?php if ((string) $cat['status'] === 'closed'): ?><span class="tag-label warn">已关闭</span><?php endif ?>
        </span>
      </div>
      <div class="fh-ops">
        <?= $moveForm((string) $cid, $ci > 1, $ci < $catTotal, '分区') ?>
        <a class="link-btn" href="index.php?r=forum.view&id=<?= $cid ?>" target="_blank">查看</a>
        <a class="link-btn" href="index.php?r=admin.forums&act=edit&id=<?= $cid ?>#edit">编辑</a>
        <form method="post" action="index.php?r=admin.forums&act=delete" class="inline-form"
          onsubmit="return confirm(<?= Util::js('删除分区「' . (string) $cat['name'] . '」？分区下必须没有版块才能删除。') ?>)">
          <?= Util::csrfField() ?>
          <input type="hidden" name="id" value="<?= $cid ?>">
          <button class="link-btn danger">删除</button>
        </form>
      </div>
    </div>

    <div class="fcard-b">
      <?php if (! $list): ?>
        <p class="frow-empty">这个分区还没有版块，点下面的「在此分区新建版块」加一个。</p>
      <?php endif ?>
      <?php $fi = 0; foreach ($list as $f): $fi++; ?>
        <?php
        $fid = (int) $f['id'];
        $dn = (int) ($denyCounts[$fid] ?? 0);
        $mc = (int) ($modCounts[$fid] ?? 0);
        ?>
        <div class="frow">
          <span class="fr-ico">
            <?php if (! empty($f['icon'])): ?>
              <img src="assets/forum-icons/<?= Util::e((string) $f['icon']) ?>.svg" width="26" height="26" alt="">
            <?php else: ?><span class="fr-ico-none">—</span><?php endif ?>
          </span>
          <div class="fr-body">
            <div class="fr-name">
              <a href="index.php?r=forum.view&id=<?= $fid ?>" target="_blank"><?= Util::e((string) $f['name']) ?></a>
              <span class="fr-slug mono">/<?= Util::e((string) $f['slug']) ?></span>
              <?php if ((string) $f['status'] === 'closed'): ?><span class="tag-label warn">已关闭</span><?php endif ?>
              <?php if ((int) ($f['moderate'] ?? 0) === 1): ?><span class="tag-label">需审核</span><?php endif ?>
              <?php if (in_array($fid, $gatedIds, true)): ?>
                <?php $gn = (int) ($gateCounts[$fid] ?? 0); ?>
                <span class="tag-label"><?= $gn > 0 ? '可发帖 ' . $gn . ' 组' : '只读' ?></span>
              <?php endif ?>
            </div>
            <div class="fr-meta">
              <?= (int) $f['thread_count'] ?> 主题 · <?= (int) $f['post_count'] ?> 帖
              <?php if ($dn > 0): ?> · 禁止 <?= $dn ?> 组访问<?php endif ?>
              <?php if ($mc > 0): ?> · 版主 <?= $mc ?> 人<?php endif ?>
              <?php if (! empty($f['description'])): ?>
                · <span class="faint"><?= Util::e(mb_substr((string) $f['description'], 0, 40)) ?></span>
              <?php endif ?>
            </div>
          </div>
          <div class="fr-ops">
            <?= $moveForm((string) $fid, $fi > 1, $fi < count($list), '版块') ?>
            <a class="link-btn" href="index.php?r=forum.view&id=<?= $fid ?>" target="_blank">查看</a>
            <a class="link-btn" href="index.php?r=admin.forums&act=edit&id=<?= $fid ?>#edit">编辑</a>
            <form method="post" action="index.php?r=admin.forums&act=delete" class="inline-form"
              onsubmit="return confirm(<?= Util::js('删除版块「' . (string) $f['name'] . '」及其 ' . (int) $f['thread_count'] . ' 个主题、' . (int) $f['post_count'] . ' 个帖子？此操作不可恢复。') ?>)">
              <?= Util::csrfField() ?>
              <input type="hidden" name="id" value="<?= $fid ?>">
              <button class="link-btn danger">删除</button>
            </form>
          </div>
        </div>
      <?php endforeach ?>
      <a class="frow-add" href="index.php?r=admin.forums&act=edit&new=forum&parent=<?= $cid ?>#edit">＋ 在此分区新建版块</a>
    </div>
  </section>
<?php endforeach ?>

<?php if ($orphans): ?>
  <section class="panel fcard fcard-warn">
    <div class="fcard-h">
      <div class="fh-main">
        <b>未归入分区的版块</b>
        <span class="fh-meta">这些版块没有上级分区，前台首页不会正常显示。编辑它们并选一个分区即可。</span>
      </div>
    </div>
    <div class="fcard-b">
      <?php foreach ($orphans as $f): ?>
        <?php $fid = (int) $f['id']; ?>
        <div class="frow">
          <span class="fr-ico">
            <?php if (! empty($f['icon'])): ?>
              <img src="assets/forum-icons/<?= Util::e((string) $f['icon']) ?>.svg" width="26" height="26" alt="">
            <?php else: ?><span class="fr-ico-none">—</span><?php endif ?>
          </span>
          <div class="fr-body">
            <div class="fr-name">
              <a href="index.php?r=forum.view&id=<?= $fid ?>" target="_blank"><?= Util::e((string) $f['name']) ?></a>
              <span class="fr-slug mono">/<?= Util::e((string) $f['slug']) ?></span>
            </div>
            <div class="fr-meta"><?= (int) $f['thread_count'] ?> 主题 · <?= (int) $f['post_count'] ?> 帖</div>
          </div>
          <div class="fr-ops">
            <a class="link-btn" href="index.php?r=admin.forums&act=edit&id=<?= $fid ?>#edit">编辑并归入分区</a>
            <form method="post" action="index.php?r=admin.forums&act=delete" class="inline-form"
              onsubmit="return confirm(<?= Util::js('删除版块「' . (string) $f['name'] . '」及其全部内容？此操作不可恢复。') ?>)">
              <?= Util::csrfField() ?>
              <input type="hidden" name="id" value="<?= $fid ?>">
              <button class="link-btn danger">删除</button>
            </form>
          </div>
        </div>
      <?php endforeach ?>
    </div>
  </section>
<?php endif ?>
