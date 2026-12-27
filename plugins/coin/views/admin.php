<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 论坛货币后台。
 *
 * @var array $cfg
 * @var array $stats
 * @var array $txs
 * @var string $type
 * @var array $typeLabel
 * @var array $top
 * @var array $forums
 */
use Core\Util;

$name = Util::e($cfg['name']);

// 版块按分类分组显示；分类本身不是可选项（只有 forum 类型能发帖）
$catName = [];
foreach (($forums ?? []) as $f) {
    if (($f['type'] ?? '') === 'category') {
        $catName[(int) $f['id']] = (string) $f['name'];
    }
}
$forumGroups = [];
foreach (($forums ?? []) as $f) {
    if (($f['type'] ?? '') !== 'forum') continue;
    $forumGroups[(int) ($f['parent_id'] ?? 0)][] = $f;
}

/** 一组版块勾选框（付费 / 悬赏 各用一次） */
$forumChips = static function (string $field, array $selected, string $scopeField) use ($forumGroups, $catName): string {
    if (! $forumGroups) {
        return '<p class="hint">还没有版块，先去「版块管理」建一个。</p>';
    }
    $h = '<div class="cs-tools">'
        . '<button type="button" class="link-btn" data-scope-all="' . Util::e($field) . '">全选</button>'
        . '<button type="button" class="link-btn" data-scope-none="' . Util::e($field) . '">清空</button>'
        . '</div>';
    foreach ($forumGroups as $pid => $list) {
        $h .= '<div class="cs-group"><span class="cs-cat">' . Util::e($catName[$pid] ?? '未分组') . '</span>'
            . '<span class="cs-chips">';
        foreach ($list as $f) {
            $id = (int) $f['id'];
            $h .= '<label class="cs-chip"><input type="checkbox" name="' . $field . '[]" value="' . $id . '"'
                . (in_array($id, $selected, true) ? ' checked' : '') . '> '
                . Util::e((string) $f['name']) . '</label>';
        }
        $h .= '</span></div>';
    }
    return $h;
};

/** 一个功能的「不限 / 指定」分段控件 + 勾选网格 */
$scopeBlock = static function (string $kind, string $icon, string $title, string $desc,
                               array $selected, string $field, string $scopeField) use ($forumChips): string {
    $some = $selected !== [];
    return '<div class="scope-fn">'
        . '<div class="sf-head"><span class="sf-ico">' . $icon . '</span>'
        . '<b>' . $title . '</b><span class="sf-desc">' . $desc . '</span></div>'
        . '<div class="seg">'
        . '<label class="seg-i"><input type="radio" name="' . $scopeField . '" value="all"'
        . ($some ? '' : ' checked') . '><span>全部版块</span></label>'
        . '<label class="seg-i"><input type="radio" name="' . $scopeField . '" value="some"'
        . ($some ? ' checked' : '') . '><span>仅限指定版块</span></label>'
        . '</div>'
        . '<div class="cs-body">' . $forumChips($field, $selected, $scopeField) . '</div>'
        . '</div>';
};
?>
<div class="page-head">
  <h1>论坛货币</h1>
  <p class="muted">站内<?= $name ?>：发帖 / 回帖 / 被赞产出，用于付费内容与悬赏。所有变动都有流水，不能删除。</p>
</div>

<div class="stat-row coin-stats">
  <div class="stat"><span class="k">累计发放</span><b><?= (int) $stats['issued'] ?></b></div>
  <div class="stat"><span class="k">累计消费</span><b><?= (int) $stats['spent'] ?></b></div>
  <div class="stat"><span class="k">有余额用户</span><b><?= (int) $stats['wallets'] ?></b></div>
  <div class="stat"><span class="k">进行中悬赏</span><b><?= (int) $stats['open_bounty'] ?></b></div>
  <div class="stat"><span class="k">付费帖</span><b><?= (int) $stats['paid_posts'] ?></b></div>
  <div class="stat"><span class="k">成交笔数</span><b><?= (int) $stats['purchases'] ?></b></div>
</div>

<?php if ((string) ($me['role'] ?? '') === 'founder' && (int) $stats['paid_posts'] > 0): ?>
<section class="panel form-panel" style="border-color:#e0b4ae;background:#fdf7f6">
  <div class="panel-head">
    <h2>公开历史付费内容并停用</h2>
    <span class="tag tag-danger">高危</span>
  </div>
  <p>
    当前有 <b><?= (int) $stats['paid_posts'] ?></b> 条历史付费内容。普通“停用插件”按钮会被拦截，
    因为卸载插件会同时移除正文和附件的付费保护。
  </p>
  <p class="hint-block">
    如果只是暂时不再发布新的付费内容，请取消上方“允许发布新的付费内容”并保存，
    历史付费正文和附件仍会继续按作者、管理员、已购买状态保护。
    下面这个动作会让所有未购买用户也能看到历史付费正文，并允许直接下载原付费附件。
  </p>
  <form method="post" action="index.php?r=admin.plugin&amp;slug=coin"
        onsubmit="return confirm('确定公开全部历史付费内容并停用货币插件？此操作会立即解除正文和附件保护。')">
    <?= Util::csrfField() ?>
    <input type="hidden" name="act" value="expose_and_disable">
    <label>输入确认词「公开」
      <input type="text" name="confirm_word" required autocomplete="off" placeholder="公开">
    </label>
    <div class="form-actions">
      <button class="btn btn-danger" type="submit">公开历史付费内容并停用</button>
    </div>
  </form>
</section>
<?php endif ?>

<section class="panel form-panel">
  <div class="panel-head">
    <h2>经济参数</h2>
    <span class="rt muted small">只影响之后的收支，历史流水不变</span>
  </div>
  <form method="post" action="index.php?r=admin.plugin&slug=coin">
    <?= Util::csrfField() ?>
    <input type="hidden" name="act" value="settings">

    <div class="coin-grid">
      <label>货币名称<input type="text" name="coin_name" value="<?= Util::e($cfg['name']) ?>" maxlength="12" required></label>
      <label>发主题奖励<input type="number" name="reward_thread" value="<?= (int) $cfg['reward_thread'] ?>" min="0" max="1000"></label>
      <label>发回复奖励<input type="number" name="reward_reply" value="<?= (int) $cfg['reward_reply'] ?>" min="0" max="1000"></label>
      <label>被赞奖励<input type="number" name="reward_like" value="<?= (int) $cfg['reward_like'] ?>" min="0" max="1000"></label>
      <label>单篇付费上限<input type="number" name="price_max" value="<?= (int) $cfg['price_max'] ?>" min="1" max="100000"></label>
      <label>单个悬赏上限<input type="number" name="bounty_max" value="<?= (int) $cfg['bounty_max'] ?>" min="1" max="100000"></label>
    </div>

    <div class="coin-checks">
      <label class="check-inline"><input type="checkbox" name="pay_on" value="1" <?= $cfg['pay_on'] ? 'checked' : '' ?>> 允许发布新的付费内容</label>
      <label class="check-inline"><input type="checkbox" name="bounty_on" value="1" <?= $cfg['bounty_on'] ? 'checked' : '' ?>> 启用悬赏</label>
    </div>

    <p class="hint">三项奖励全填 0 就等于「只由管理员发放」的封闭模式。关闭“允许发布新的付费内容”只会停止新付费段，已有付费正文和附件仍继续按购买状态保护，不会自动公开。</p>

    <div class="form-actions"><button class="btn btn-primary">保存经济参数</button></div>
  </form>
</section>

<section class="panel form-panel coin-scope">
  <div class="panel-head">
    <h2>适用版块</h2>
    <span class="rt muted small">决定哪些版块能用付费 / 悬赏</span>
  </div>
  <form method="post" action="index.php?r=admin.plugin&slug=coin">
    <?= Util::csrfField() ?>
    <input type="hidden" name="act" value="scope">

    <p class="hint scope-lead">默认全部版块可用。想只在少数版块开放（例如只让「资源区」卖附件）时选「仅限指定版块」再勾。只影响之后发布的内容，已发布的帖子照旧显示与结算。</p>

    <?= $scopeBlock('pay', \Core\Icon::svg('sale', 14), '付费内容', '读者支付' . $name . '后解锁', (array) $cfg['pay_forums'], 'pay_forums', 'pay_scope') ?>
    <?= $scopeBlock('bounty', \Core\Icon::svg('bounty', 14), '悬赏', '楼主冻结' . $name . '征集答案', (array) $cfg['bounty_forums'], 'bounty_forums', 'bounty_scope') ?>

    <div class="form-actions"><button class="btn btn-primary">保存适用版块</button></div>
  </form>
</section>

<section class="panel form-panel">
  <h3>调整用户余额</h3>
  <p class="hint">正数发放、负数扣除。原因会写进流水，事后查账靠它；扣除时余额不足会直接拒绝，不会出现负余额。</p>
  <form method="post" action="index.php?r=admin.plugin&slug=coin">
    <?= Util::csrfField() ?>
    <input type="hidden" name="act" value="adjust">
    <div class="coin-grid">
      <label>用户名<input type="text" name="username" placeholder="要调整的用户名" required></label>
      <label>数量<input type="number" name="amount" placeholder="正数发放 / 负数扣除" required></label>
      <label>原因<input type="text" name="reason" maxlength="120" placeholder="例如：活动奖励 / 误扣退回" required></label>
    </div>
    <div class="form-actions"><button class="btn">执行调整</button></div>
  </form>
</section>

<section class="panel">
  <div class="panel-head">
    <h2>收支流水</h2>
    <span class="rt muted small">最近 100 条</span>
  </div>
  <div class="tabbar coin-tabs">
    <a class="tab<?= $type === '' ? ' on' : '' ?>" href="index.php?r=admin.plugin&slug=coin&act=tx">全部</a>
    <?php foreach ($typeLabel as $k => $v): ?>
      <a class="tab<?= $type === $k ? ' on' : '' ?>" href="index.php?r=admin.plugin&slug=coin&act=tx&type=<?= Util::e($k) ?>"><?= Util::e($v) ?></a>
    <?php endforeach ?>
  </div>
  <?php if (empty($txs)): ?>
    <div class="pad muted">没有记录。</div>
  <?php else: ?>
    <table class="data-table">
      <thead><tr><th>时间</th><th>用户</th><th>类型</th><th class="amt">变动</th><th class="amt">结余</th><th>说明</th><th>来源</th></tr></thead>
      <tbody>
      <?php foreach ($txs as $t): ?>
        <?php $amt = (int) $t['amount']; ?>
        <tr>
          <td class="faint"><?= Util::e(substr((string) $t['created_at'], 0, 16)) ?></td>
          <td><?= Util::e((string) ($t['username'] ?? ('#' . (int) $t['user_id']))) ?></td>
          <td><?= Util::e($typeLabel[(string) $t['type']] ?? (string) $t['type']) ?></td>
          <td class="amt <?= $amt >= 0 ? 'coin-in' : 'coin-out' ?>"><?= $amt >= 0 ? '+' : '' ?><?= $amt ?></td>
          <td class="amt"><?= (int) $t['balance_after'] ?></td>
          <td class="muted"><?= Util::e((string) ($t['note'] ?? '')) ?></td>
          <td class="faint">
            <?php if (! empty($t['ref_type']) && ! empty($t['ref_id'])): ?>
              <?= Util::e((string) $t['ref_type']) ?>#<?= (int) $t['ref_id'] ?>
            <?php else: ?>—<?php endif ?>
          </td>
        </tr>
      <?php endforeach ?>
      </tbody>
    </table>
  <?php endif ?>
</section>

<?php if ($top): ?>
<section class="panel">
  <div class="panel-head"><h2>余额排行</h2><span class="rt muted small">前 20</span></div>
  <table class="data-table">
    <thead><tr><th class="amt">#</th><th>用户</th><th class="amt">余额</th><th class="amt">累计收入</th><th class="amt">累计支出</th></tr></thead>
    <tbody>
    <?php foreach ($top as $i => $r): ?>
      <tr>
        <td class="amt faint"><?= $i + 1 ?></td>
        <td><?= Util::e((string) ($r['username'] ?? ('#' . (int) $r['user_id']))) ?></td>
        <td class="amt"><?= (int) $r['balance'] ?></td>
        <td class="amt coin-in">+<?= (int) $r['total_in'] ?></td>
        <td class="amt coin-out">-<?= (int) $r['total_out'] ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
</section>
<?php endif ?>
