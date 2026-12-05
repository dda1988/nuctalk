<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 我的钱包。
 *
 * @var int $balance
 * @var array $cfg
 * @var array $txs
 * @var array $typeLabel
 * @var array $openBounties
 * @var array $myPurchases
 */
use Core\Util;

$name = Util::e(coin_name());
?>
<div class="crumb"><a href="index.php">首页</a> <span>»</span> <span>我的<?= $name ?></span></div>

<section class="panel wallet-head">
  <div class="wh-main">
    <div class="wh-label">当前余额</div>
    <div class="wh-num"><?= (int) $balance ?> <small><?= $name ?></small></div>
  </div>
  <div class="wh-actions">
    <?php if ($cfg['pay_on']): ?>
      <span class="btn btn-sm disabled">付费内容解锁后永久有效</span>
    <?php endif ?>
    <a class="btn btn-sm" href="index.php">返回论坛</a>
  </div>
</section>

<section class="panel">
  <div class="panel-head"><h2>收支流水</h2>
    <span class="rt muted small">最近 20 条 · 每一笔都能对上来源</span>
  </div>
  <?php if (empty($txs)): ?>
    <div class="pad muted">还没有记录。发帖、回帖、被赞都会产生<?= $name ?>收入。</div>
  <?php else: ?>
    <table class="data-table">
      <thead><tr><th>时间</th><th>类型</th><th class="amt">变动</th><th class="amt">余额</th><th>说明</th></tr></thead>
      <tbody>
      <?php foreach ($txs as $t): ?>
        <?php $amt = (int) $t['amount']; ?>
        <tr>
          <td class="faint"><?= Util::e(substr((string) $t['created_at'], 0, 16)) ?></td>
          <td><?= Util::e($typeLabel[(string) $t['type']] ?? (string) $t['type']) ?></td>
          <td class="amt <?= $amt >= 0 ? 'coin-in' : 'coin-out' ?>"><?= $amt >= 0 ? '+' : '' ?><?= $amt ?></td>
          <td class="amt"><?= (int) $t['balance_after'] ?></td>
          <td class="muted"><?= Util::e((string) ($t['note'] ?? '')) ?></td>
        </tr>
      <?php endforeach ?>
      </tbody>
    </table>
  <?php endif ?>
</section>

<?php if ($openBounties): ?>
<section class="panel">
  <div class="panel-head"><h2>我发起的悬赏</h2></div>
  <table class="data-table">
    <thead><tr><th>主题</th><th class="amt">悬赏</th><th class="amt">回复</th><th>发布时间</th></tr></thead>
    <tbody>
    <?php foreach ($openBounties as $b): ?>
      <tr>
        <td><a class="link" href="index.php?r=thread.view&id=<?= (int) $b['thread_id'] ?>"><?= Util::e((string) $b['title']) ?></a></td>
        <td class="amt"><?= (int) $b['amount'] ?></td>
        <td class="amt"><?= (int) $b['reply_count'] ?></td>
        <td class="faint"><?= Util::timeAgo($b['created_at']) ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
</section>
<?php endif ?>

<?php if ($myPurchases): ?>
<section class="panel">
  <div class="panel-head"><h2>我购买的内容</h2></div>
  <table class="data-table">
    <thead><tr><th>所属主题</th><th class="amt">花费</th><th>购买时间</th></tr></thead>
    <tbody>
    <?php foreach ($myPurchases as $p): ?>
      <tr>
        <td><a class="link" href="index.php?r=thread.view&id=<?= (int) $p['thread_id'] ?>#post-<?= (int) $p['post_id'] ?>"><?= Util::e((string) $p['title']) ?></a></td>
        <td class="amt"><?= (int) $p['amount'] ?></td>
        <td class="faint"><?= Util::timeAgo($p['created_at']) ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
</section>
<?php endif ?>

<section class="panel pad">
  <h3 class="muted" style="font-size:13px;margin:0 0 8px">怎么获得<?= $name ?>？</h3>
  <ul class="coin-rules">
    <li>发布主题 +<?= (int) $cfg['reward_thread'] ?>，发布回复 +<?= (int) $cfg['reward_reply'] ?>（正文不足 20 字不计）</li>
    <li>帖子被赞 +<?= (int) $cfg['reward_like'] ?></li>
    <li>回答别人的悬赏，被采纳后可获得悬赏金额</li>
  </ul>
  <p class="muted small" style="margin:8px 0 0">
    <?= $name ?>仅用于站内消费，不支持充值、提现或用户之间转账。
  </p>
</section>
