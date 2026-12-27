<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var array $post @var string|null $error @var array $form */
use Core\Util;
use Core\Editor;
use Core\Icon;
// 编辑页也要告诉插件「这帖在哪个版块」——否则版块被关掉收费后，
// 编辑框仍会显示付费区块，改完保存才报错。
$editThread = \App\Forum::thread((int) $post['thread_id']);
$editFid = (int) ($editThread['forum_id'] ?? 0);
// 保存失败（内容太长、付费段不合法……）时保留刚才改的内容，而不是回到库里的旧版本
$form = $form ?? [];
$fv = static fn (string $k, string $d = ''): string => (string) ($form[$k] ?? $d);
?>
<div class="crumb">
  <a href="index.php">首页</a><span class="sp">»</span>
  <a href="index.php?r=thread.view&id=<?= (int) $post['thread_id'] ?>">返回主题</a><span class="sp">»</span>
  <span>编辑帖子</span>
</div>

<?php if (! empty($error)): ?>
  <div class="form-error"><span class="ico">!</span><span><?= Util::e($error) ?></span></div>
<?php endif ?>

<?php
// 首帖顺带能改「标题 / 标签」：发帖时能填的东西，发完发现写错也该能改回来。
// 权限跟编辑正文完全一致（作者本人，或本版版主），不额外开一套开关。
$isFirstPost = (int) $post['is_first'] === 1;
$editTagNames = $isFirstPost
    ? implode(' ', array_column(\App\Feature::threadTags((int) $post['thread_id']), 'name'))
    : '';
?>

<form method="post" action="" class="compose-form">
  <?= Util::csrfField() ?>
  <?= Editor::render([
      'value' => $fv('content', (string) $post['content_md']),
      'min_height' => 280,
      'forum_id' => $editFid,
      // 只有首帖有标题：回帖没有独立标题，别给个改了不生效的输入框
      'title' => $isFirstPost ? '1' : null,
      'title_value' => $isFirstPost ? $fv('title', (string) ($editThread['title'] ?? '')) : '',
      'title_placeholder' => '标题：2-120 字',
  ]) ?>
  <?php if ($isFirstPost): ?>
  <div class="compose-row">
    <label class="compose-label" for="edit-tags">标签</label>
    <input id="edit-tags" type="text" name="tags" maxlength="200"
           value="<?= Util::e($fv('tags', $editTagNames)) ?>" placeholder="用逗号或空格分隔，留空则清空标签">
    <span class="compose-hint">最多 5 个</span>
  </div>
  <?php endif ?>
  <div class="cfoot">
    <div class="left">
      <input type="text" name="reason" maxlength="160" placeholder="修改原因（可选，会记入修订历史）" style="width:280px"
             value="<?= Util::e($fv('reason')) ?>">
    </div>
    <div class="right">
      <a class="btn btn-ghost" href="index.php?r=thread.view&id=<?= (int) $post['thread_id'] ?>">取消</a>
      <button class="btn btn-primary" type="submit">保存修改</button>
    </div>
  </div>
</form>

<?php
// 本帖附件：编辑时能看见、能移除。正文里删掉图片后保存会自动清掉对应图片附件；
// 这里额外把「正文没引用到」的松散附件（老帖遗留、误上传）也列出来，方便直接移除。
$postAtts = $postAtts ?? [];
$editMd = (string) ($post['content_md'] ?? '');
?>
<?php if ($postAtts): ?>
<div class="edit-atts" data-edit-atts>
  <div class="ea-head">
    <b><?= Icon::svg('attach', 13) ?>本帖附件</b>
    <span class="faint">正文里删除图片后保存会自动移除对应附件；其余附件可在这里单独移除。移除后不可恢复。</span>
  </div>
  <ul class="ea-list">
    <?php foreach ($postAtts as $a): ?>
      <?php
      $attId = (int) $a['id'];
      $isImg = str_starts_with((string) $a['mime'], 'image/');
      $inBody = (bool) preg_match('/attachment\.download(?:&amp;|&)id=' . $attId . '(?!\d)/', $editMd);
      ?>
      <li class="ea-item">
        <?php if ($isImg): ?>
          <a class="ea-thumb" href="index.php?r=attachment.download&id=<?= $attId ?>" data-lb-src="index.php?r=attachment.download&id=<?= $attId ?>&amp;orig=1" data-lb-name="<?= Util::e($a['original_name']) ?>" title="查看图片">
            <img src="index.php?r=attachment.download&id=<?= $attId ?>" alt="<?= Util::e($a['original_name']) ?>" loading="lazy">
          </a>
        <?php else: ?>
          <span class="ea-ico"><?= Icon::svg('attach', 16) ?></span>
        <?php endif ?>
        <span class="ea-name" title="<?= Util::e($a['original_name']) ?>"><?= Util::e($a['original_name']) ?></span>
        <em class="ea-size"><?= Util::e(\App\Attachment::formatSize((int) $a['size_bytes'])) ?></em>
        <span class="ea-tag<?= $inBody ? '' : ' is-loose' ?>"><?= $inBody ? '正文已引用' : '未在正文使用' ?></span>
        <form method="post" action="index.php?r=attachment.delete" class="inline-form"
              onsubmit="return confirm('确定移除附件「<?= Util::e(addslashes($a['original_name'])) ?>」？移除后无法恢复。')">
          <?= Util::csrfField() ?>
          <input type="hidden" name="id" value="<?= $attId ?>">
          <input type="hidden" name="from" value="index.php?r=post.edit&id=<?= (int) $post['id'] ?>">
          <button class="btn btn-sm btn-danger" type="submit">移除</button>
        </form>
      </li>
    <?php endforeach ?>
  </ul>
</div>
<?php endif ?>
