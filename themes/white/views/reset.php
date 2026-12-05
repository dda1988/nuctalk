<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}
 /** @var string $token @var string|null $error */ use Core\Util; ?>
<div class="breadcrumb"><a href="index.php">首页</a> <span>›</span> 重置密码</div>
<div class="page-head"><h1>设置新密码</h1></div>
<?php if (! empty($error)): ?><div class="flash error"><?= Util::e($error) ?></div><?php endif ?>
<section class="panel form-panel">
  <form method="post" action="" autocomplete="off">
    <?= Util::csrfField() ?>
    <input type="hidden" name="token" value="<?= Util::e($token) ?>">
    <label>新密码<input type="password" name="new_password" value="" minlength="6" required placeholder="至少 6 位" autocomplete="new-password" spellcheck="false" data-pw-blank></label>
    <div class="form-actions"><button class="btn btn-primary">重置密码</button></div>
  </form>
  <p class="hint-block">为安全起见，重置主密码时<b>二级验证密码会一并清除</b>，登录不再需要第二道口令；如仍需要，请登录后在「账号设置」里重新开启。所有已登录设备也会退出。</p>
</section>
