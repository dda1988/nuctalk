<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var array|null $conv @var array $messages @var array $peer */
use Core\Util;
use Core\Avatar;
use Core\Markdown;
$me = \Core\Auth::user();
$meId = (int) ($me['id'] ?? 0);
?>
<div class="crumb">
  <a href="index.php">首页</a><span class="sp">»</span>
  <a href="index.php?r=messages">私信</a><span class="sp">»</span>
  <span><?= Util::e($peer['username']) ?></span>
</div>

<div class="panel msg-panel">
  <div class="msg-head">
    <?= Avatar::img(['avatar' => $peer['avatar'], 'username' => $peer['username']], 34, 'avatar-img avatar-34') ?>
    <div>
      <a class="msg-peer" href="index.php?r=user.profile&id=<?= (int) $peer['id'] ?>"><?= Util::e($peer['username']) ?></a>
      <span class="faint small">的私信</span>
    </div>
    <a class="btn btn-sm right" href="index.php?r=user.profile&id=<?= (int) $peer['id'] ?>">查看资料</a>
  </div>

  <div class="msg-body">
    <?php if (empty($messages)): ?>
      <p class="msg-empty">还没有消息。第一条私信由你开始。</p>
    <?php else: ?>
      <?php foreach ($messages as $m): ?>
        <?php $mine = (int) $m['sender_id'] === $meId; ?>
        <div class="bubble-row<?= $mine ? ' mine' : '' ?>">
          <?php if (! $mine): ?>
            <?= Avatar::img(['avatar' => $m['sender_avatar'], 'username' => $m['sender']], 32, 'avatar-img avatar-32') ?>
          <?php endif ?>
          <div class="bubble">
            <div class="bubble-text markdown-body"><?= Markdown::render((string) $m['body_md']) ?></div>
            <div class="bubble-time"><?= Util::timeAgo($m['created_at']) ?></div>
          </div>
          <?php if ($mine): ?>
            <?= Avatar::img(['avatar' => $me['avatar'] ?? null, 'username' => $me['username'] ?? ''], 32, 'avatar-img avatar-32') ?>
          <?php endif ?>
        </div>
      <?php endforeach ?>
    <?php endif ?>
  </div>

  <form class="msg-form" method="post" action="index.php?r=message.send">
    <?= Util::csrfField() ?>
    <input type="hidden" name="to_id" value="<?= (int) $peer['id'] ?>">
    <textarea name="body" rows="3" maxlength="2000" placeholder="写点什么…（支持 Markdown）" required></textarea>
    <div class="msg-actions">
      <span class="faint small">Enter 换行，最多 2000 字</span>
      <button class="btn btn-primary" type="submit">发送私信</button>
    </div>
  </form>
</div>
