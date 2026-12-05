<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** @var string $type @var int $targetId @var string|null $error */
use Core\Util;
?>
<div class="breadcrumb"><a href="index.php">首页</a> <span>›</span> 举报</div>
<div class="page-head"><h1>举报内容</h1></div>
<?php if (! empty($error)): ?><div class="flash error"><?= Util::e($error) ?></div><?php endif ?>
<section class="panel form-panel">
  <form method="post" action="">
    <?= Util::csrfField() ?>
    <input type="hidden" name="target_type" value="<?= Util::e($type) ?>">
    <input type="hidden" name="target_id" value="<?= (int)$targetId ?>">
    <label>举报理由
      <select name="reason" required>
        <option value="">请选择</option>
        <option>垃圾广告</option><option>人身攻击</option><option>色情低俗</option><option>违法信息</option><option>其他</option>
      </select>
    </label>
    <label>补充说明 <span class="muted small">选填</span>
      <textarea name="detail" rows="4" maxlength="500" placeholder="请描述具体问题…"></textarea>
    </label>
    <div class="form-actions">
      <button class="btn btn-primary" type="submit">提交举报</button>
      <a class="btn" href="index.php">取消</a>
    </div>
  </form>
</section>
