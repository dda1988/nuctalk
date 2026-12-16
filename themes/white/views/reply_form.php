<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var array $thread @var string|null $error @var array $form */
use Core\Util;
use Core\Editor;
// 失败重渲染时带着上次提交的正文与附件，别让一次验证码失误清空整段回复
$form = $form ?? [];
?>
<div class="crumb">
  <a href="index.php">首页</a><span class="sp">»</span>
  <a href="index.php?r=thread.view&id=<?= (int) $thread['id'] ?>"><?= Util::e($thread['title']) ?></a><span class="sp">»</span>
  <span>回复</span>
</div>

<?php if (! empty($error)): ?>
  <div class="form-error"><span class="ico">!</span><span><?= Util::e($error) ?></span></div>
<?php endif ?>

<form method="post" action="" class="compose-form">
  <?= Util::csrfField() ?>
  <?php
  // 独立回复页同样给引用预览；引用的必须是本主题的楼层，否则当作没引用。
  // 提交失败后回到这里时 GET 里已经没有 quote 了，所以也要认 POST 带回来的 id，
  // 否则用户填错验证码重试，引用块会安静地消失。
  $quoteId = (int) Util::get('quote', (int) ($form['quote_post_id'] ?? 0));
  $quotePost = null;
  if ($quoteId > 0) {
      $qp = \App\Forum::post($quoteId);
      if ($qp && (int) $qp['thread_id'] === (int) $thread['id']) {
          $quotePost = $qp;
          $quotePost['author'] = (string) (\Core\DB::scalar(
              'SELECT CASE WHEN status = \'deleted\' THEN \'已注销用户\' ELSE username END FROM users WHERE id = ?', [(int) $qp['user_id']]
          ) ?? '');
      } else {
          $quoteId = 0;
      }
  }
  if ($quoteId):
  ?>
    <input type="hidden" name="quote_post_id" value="<?= $quoteId ?>">
    <div class="quote-preview">
      <div class="qp-head">
        <span class="q-by">引用</span>
        <span class="qp-who">@<?= Util::e((string) $quotePost['author']) ?></span>
        <span class="q-floor">#<?= (int) $quotePost['floor'] ?> 楼</span>
        <a class="qp-drop" href="index.php?r=post.reply&amp;thread_id=<?= (int) $thread['id'] ?>">取消引用</a>
      </div>
      <div class="qp-body"><?= Util::e(mb_substr(\App\Search::plain((string) $quotePost['content_md']), 0, 140)) ?></div>
    </div>
  <?php endif ?>
  <?php foreach ((array) ($form['attachment_ids'] ?? []) as $aid): ?>
    <input type="hidden" name="attachment_ids[]" value="<?= (int) $aid ?>">
  <?php endforeach ?>
  <?= Editor::render([
      'id' => 'content-area',
      'value' => (string) ($form['content'] ?? ''),
      'placeholder' => '写下你的回复…支持 Markdown，输入 :smile: 插入表情',
      'min_height' => 240,
      'forum_id' => (int) $thread['forum_id'],
  ]) ?>
  <?php if (\Core\Captcha::enabled('post', \Core\Auth::user())): ?>
    <div class="cap-wrap"><span class="cap-lab">验证码</span><?= \Core\Captcha::render('post') ?></div>
  <?php endif ?>
  <div class="cfoot">
    <div class="left">
      <span class="faint">回复：<?= Util::e($thread['title']) ?></span>
    </div>
    <div class="right">
      <a class="btn btn-ghost" href="index.php?r=thread.view&id=<?= (int) $thread['id'] ?>">取消</a>
      <button class="btn btn-primary" type="submit">发表回复</button>
    </div>
  </div>
</form>
