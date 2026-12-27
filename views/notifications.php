<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var array $notes */
use Core\Util;
$icons = ['reply' => '回', 'mention' => '@', 'message' => '信', 'quote' => '引', 'like' => '赞', 'system' => '系',
          'penalty' => '罚', 'event' => '待', 'mod' => '务', 'bounty' => '赏'];
$labels = ['reply' => '回复', 'mention' => '提及', 'message' => '私信', 'quote' => '引用', 'like' => '点赞', 'system' => '系统',
           'penalty' => '处罚', 'event' => '待办', 'mod' => '版务', 'bounty' => '悬赏'];
?>
<div class="page-head">
  <h1>通知</h1>
  <p class="muted">回复、@ 提及与私信都会汇总到这里；同一主题的重复通知会合并计数。</p>
</div>
<section class="panel">
  <div class="topic-list">
    <?php foreach ($notes as $n): ?>
      <?php
      $data = json_decode($n['data'] ?? '{}', true) ?: [];
      $type = (string) ($n['type'] ?? 'system');
      $link = null;
      $custom = $data['url'] ?? '';
      // 插件只能提供站内相对路由，禁止 javascript: 或站外地址进入 href。
      if (is_string($custom) && preg_match('#^index\.php(?:\?|$)#', $custom)) {
          $link = $custom;
      } elseif ($n['subject_type'] === 'thread') {
          $link = 'index.php?r=thread.view&id=' . (int) $n['subject_id'];
      } elseif ($n['subject_type'] === 'conversation') {
          $link = 'index.php?r=message.view&id=' . (int) $n['subject_id'];
      }
      // 目标已删的通知（删除主题/楼层）带 link=false：不给「查看」按钮，避免点进去 404
      if (($data['link'] ?? true) === false) {
          $link = null;
      }
      // 处罚通知点进去看「我的处罚记录」；待办通知只给管理层，落到待办中心
      if ($type === 'penalty') {
          $link = 'index.php?r=user.penalty';
      } elseif ($type === 'event' && \Core\Perm::can(\Core\Auth::user(), 'moderation.queue')) {
          $link = 'index.php?r=admin.events';
      }
      ?>
      <div class="note-row">
        <span class="note-icon"><?= Util::e($icons[$type] ?? '·') ?></span>
        <div class="note-body">
          <div class="note-text"><?= Util::e($data['text'] ?? '你有一条新通知') ?>
            <?php if (($data['count'] ?? 1) > 1): ?><span class="tag">等 <?= (int) $data['count'] ?> 条</span><?php endif ?>
          </div>
          <div class="note-meta">
            <span class="tag tag-plain"><?= Util::e($labels[$type] ?? '通知') ?></span>
            <span class="muted small"><?= Util::timeAgo($n['created_at']) ?></span>
          </div>
        </div>
        <?php if ($link): ?><a class="link-btn" href="<?= Util::e($link) ?>">查看</a><?php endif ?>
      </div>
    <?php endforeach ?>
    <?php if (empty($notes)): ?><p class="muted pad">暂无通知</p><?php endif ?>
  </div>
</section>
