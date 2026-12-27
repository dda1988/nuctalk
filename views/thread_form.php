<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var array $forum @var string|null $error @var array $form */
use Core\Util;
use Core\Editor;
use Core\Icon;
$drafts = \Core\Auth::id() ? \App\Feature::drafts((int) \Core\Auth::id()) : [];
$draft = null;
$draftId = (int) Util::get('draft_id', 0);
foreach ($drafts as $d) {
    if ((int) $d['id'] === $draftId) { $draft = $d; break; }
}
// 提交失败（验证码填错等）时页面会带着 $form 重渲染：有它就以它为准，
// 否则用户刚写的一屏字会随一次输错消失。
$form = $form ?? [];
$fv = static fn (string $k, string $d = ''): string => (string) ($form[$k] ?? $d);
$pollOpts = array_values(array_map(
    static fn ($v): string => is_scalar($v) ? (string) $v : '',
    (array) ($form['poll_options'] ?? [])
));
if (count($pollOpts) < 2) {
    $pollOpts = array_pad($pollOpts, 2, '');
}
$pollOpen = trim($fv('poll_question')) !== '' || trim(implode('', $pollOpts)) !== '';
?>
<div class="crumb">
  <a href="index.php">首页</a><span class="sp">»</span>
  <a href="index.php?r=forum.view&id=<?= (int) $forum['id'] ?>"><?= Util::e($forum['name']) ?></a><span class="sp">»</span>
  <span>发新主题</span>
</div>

<div class="page-head"><h1>发新主题</h1>
  <p class="muted">发布到 <a href="index.php?r=forum.view&id=<?= (int) $forum['id'] ?>"><?= Util::e($forum['name']) ?></a></p>
</div>

<?php if ($drafts && ! $draft): ?>
<details class="compose-extra">
  <summary><?= Icon::svg('chevron', 12) ?>从草稿继续<span class="faint">（<?= count($drafts) ?> 篇）</span></summary>
  <div class="inner">
    <?php foreach ($drafts as $d): ?>
      <a href="index.php?r=thread.create&forum_id=<?= (int) $forum['id'] ?>&draft_id=<?= (int) $d['id'] ?>">
        <?= Util::e($d['title'] ?: '(无标题草稿)') ?> <span class="faint"><?= Util::timeAgo($d['updated_at']) ?></span>
      </a>
    <?php endforeach ?>
  </div>
</details>
<?php endif ?>

<?php if (! empty($error)): ?>
  <div class="form-error"><span class="ico">!</span><span><?= Util::e($error) ?></span></div>
<?php endif ?>

<form method="post" action="" id="compose-form" class="compose-form">
  <?= Util::csrfField() ?>
  <input type="hidden" name="forum_id" value="<?= (int) $forum['id'] ?>">
  <input type="hidden" name="draft_id" value="<?= $draft ? (int) $draft['id'] : 0 ?>">
  <?php // 上次提交前已经上传的附件：不带上就会变成「图在正文里、附件却丢了」 ?>
  <?php foreach ((array) ($form['attachment_ids'] ?? []) as $aid): ?>
    <input type="hidden" name="attachment_ids[]" value="<?= (int) $aid ?>">
  <?php endforeach ?>

  <?= Editor::render([
      'title' => '1',
      'title_value' => $fv('title', (string) ($draft['title'] ?? '')),
      'value' => $fv('content', (string) ($draft['content_md'] ?? '')),
      'placeholder' => '说清楚你想讨论什么。可以直接粘贴截图、拖入图片，格式所见即所得。',
      'min_height' => 300,
      'attach' => true,
      'image' => true,
      // 插件按版块决定是否显示付费内容区块（例如只允许资源版收费）
      'forum_id' => (int) $forum['id'],
      // 区分“发新主题”与回复/编辑；插件据此仅在发主题时显示“发布时同时挂悬赏”。
      'context' => 'thread.create',
  ]) ?>

  <div class="compose-row">
    <label class="compose-label" for="compose-tags">标签</label>
    <input id="compose-tags" type="text" name="tags" maxlength="200" placeholder="用逗号分隔，例如：经验分享, 问题求助"
           value="<?= Util::e($fv('tags')) ?>">
    <span class="compose-hint">最多 5 个</span>
  </div>

  <details class="compose-extra" id="poll-block"<?= $pollOpen ? ' open' : '' ?>>
    <summary id="poll-summary"><?= Icon::svg('chevron', 12) ?>发起投票<span class="faint">可选 · 至少两个选项</span><span class="poll-count faint"></span></summary>
    <div class="inner">
      <input class="compose-poll-q" type="text" name="poll_question" maxlength="200"
             placeholder="投票问题，例如：你更倾向哪种方案？" value="<?= Util::e($fv('poll_question')) ?>">
      <div class="poll-edit" id="poll-options">
        <?php foreach ($pollOpts as $i => $opt): ?>
          <div class="poll-edit-row"><span class="idx"><?= $i + 1 ?></span><input type="text" name="poll_options[]" maxlength="200"
               placeholder="<?= $i === 0 ? '选项一' : ($i === 1 ? '选项二' : '选项') ?>" value="<?= Util::e($opt) ?>"><?php if ($i >= 2): ?><button type="button" class="poll-del" title="删除该选项">×</button><?php endif ?></div>
        <?php endforeach ?>
      </div>
      <div class="poll-edit-foot">
        <button type="button" class="btn btn-sm" id="poll-add"><?= Icon::svg('plus', 12) ?>添加选项</button>
        <label class="check"><input type="checkbox" name="poll_multiple" value="1"<?= ! empty($form['poll_multiple']) ? ' checked' : '' ?>> 允许多选</label>
        <span class="faint small">不填问题则按普通主题发布 · 结果投票后可见</span>
      </div>
    </div>
  </details>

  <?php if (\Core\Captcha::enabled('post', \Core\Auth::user())): ?>
    <div class="cap-wrap"><span class="cap-lab">验证码</span><?= \Core\Captcha::render('post') ?></div>
  <?php endif ?>

  <?php if (\App\Forum::needsReview(\Core\Auth::user(), (int) $forum['id'])): ?>
    <p class="hint review-hint">
      <?= Icon::svg('shield', 12) ?>
      当前设置要求内容先审核：发布后会进入待审队列，管理员或版主放行后才会公开。
    </p>
  <?php endif ?>

  <div class="cfoot">
    <div class="left">
      <span class="faint">发布到：<?= Util::e($forum['name']) ?></span>
    </div>
    <div class="right">
      <button class="btn" type="button" id="save-draft">存草稿</button>
      <a class="btn btn-ghost" href="index.php?r=forum.view&id=<?= (int) $forum['id'] ?>">取消</a>
      <button class="btn btn-primary" type="submit" name="action" value="publish">发布主题</button>
    </div>
  </div>
</form>

<script>
(function () {
  var box = document.getElementById('poll-options');
  var add = document.getElementById('poll-add');
  var cnt = document.querySelector('#poll-summary .poll-count');
  if (!box || !add) return;

  function renumber() {
    var rows = box.querySelectorAll('.poll-edit-row');
    Array.prototype.forEach.call(rows, function (row, i) {
      var idx = row.querySelector('.idx');
      if (idx) idx.textContent = String(i + 1);
      var del = row.querySelector('.poll-del');
      if (del) del.style.display = rows.length > 2 ? '' : 'none';
    });
    if (cnt) cnt.textContent = rows.length > 2 ? '（' + rows.length + ' 个选项）' : '';
  }

  add.addEventListener('click', function () {
    if (box.querySelectorAll('.poll-edit-row').length >= 10) return;
    var row = document.createElement('div');
    row.className = 'poll-edit-row';
    row.innerHTML = '<span class="idx"></span><input type="text" name="poll_options[]" maxlength="200" placeholder="选项">' +
      '<button type="button" class="poll-del" title="删除该选项">×</button>';
    box.appendChild(row);
    renumber();
    row.querySelector('input').focus();
  });

  box.addEventListener('click', function (e) {
    var del = e.target.closest ? e.target.closest('.poll-del') : null;
    if (!del) return;
    if (box.querySelectorAll('.poll-edit-row').length <= 2) return;
    del.parentNode.parentNode.removeChild(del.parentNode);
    renumber();
  });

  renumber();
})();
</script>
