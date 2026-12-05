<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var array $conversations @var int $unread */
use Core\Util;
use Core\Avatar;
?>
<div class="crumb">
  <a href="index.php">首页</a><span class="sp">»</span>
  <span>私信</span>
</div>

<div class="panel">
  <div class="panel-head">
    <h2>私信<?php if ($unread): ?> <span class="head-badge"><?= (int) $unread ?> 条未读</span><?php endif ?></h2>
  </div>

  <?php if (empty($conversations)): ?>
    <div class="empty">
      <b>还没有私信</b>
      在帖子页点「私信」就能和作者单独聊。
    </div>
  <?php else: ?>
    <ul class="conv-list">
      <?php foreach ($conversations as $c): ?>
        <li class="conv-item<?= (int) $c['unread'] > 0 ? ' unread' : '' ?>">
          <a href="index.php?r=message.view&id=<?= (int) $c['id'] ?>">
            <?= Avatar::img(['avatar' => $c['peer_avatar'], 'username' => $c['peer_name']], 42, 'avatar-img avatar-42') ?>
            <span class="conv-main">
              <span class="conv-top">
                <b><?= Util::e($c['peer_name']) ?></b>
                <span class="faint"><?= Util::timeAgo($c['msg_at']) ?></span>
              </span>
              <span class="conv-preview">
                <?= $c['last_mine'] ? '<em>我：</em>' : '' ?><?= Util::e(mb_substr(trim(strip_tags((string) $c['body_md'])), 0, 60)) ?>
              </span>
            </span>
            <?php if ((int) $c['unread'] > 0): ?>
              <span class="conv-badge"><?= (int) $c['unread'] ?></span>
            <?php endif ?>
          </a>
        </li>
      <?php endforeach ?>
    </ul>
  <?php endif ?>
</div>
