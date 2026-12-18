<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}
 /** @var string|null $error @var bool $needCaptcha @var bool $needVerify */ use Core\Util; use Core\Captcha; use Core\Schema;
$siteName = Schema::setting('site.name', '叙核 NucTalk');
$siteLogo = \Core\Branding::url('logo');
?>
<div class="auth-wrap">
  <div class="auth-card">
    <div class="auth-head">
      <?php if ($siteLogo !== ''): ?>
        <img class="auth-logo" src="<?= Util::e($siteLogo) ?>" alt="<?= Util::e($siteName) ?>">
      <?php else: ?>
        <span class="mark">叙</span>
      <?php endif ?>
      <h1>注册</h1>
    </div>
    <?php if (! empty($needVerify)): ?>
      <p class="auth-sub">本站开启了邮箱验证，注册后请到邮箱点确认链接。</p>
    <?php endif ?>

    <?php if (! empty($error)): ?>
      <div class="form-error"><span class="ico">!</span><span><?= Util::e($error) ?></span></div>
    <?php endif ?>

    <form method="post" action="" autocomplete="off" onsubmit="if(this.password.value!==this.password_confirm.value){this.password_confirm.setCustomValidity('两次输入的密码不一致');this.password_confirm.reportValidity();return false;}return true;">
      <?= Util::csrfField() ?>
      <label class="field"><span>用户名 <em>不可用 admin、管理员等保留名</em></span>
        <input type="text" name="username" maxlength="16" required autofocus placeholder="2–16 位中英文、数字"
               value="<?= Util::e(Util::postStr('username')) ?>">
      </label>
      <label class="field"><span>邮箱</span>
        <input type="email" name="email" required placeholder="用于找回密码"
               value="<?= Util::e(Util::postStr('email')) ?>">
      </label>
      <label class="field"><span>密码</span>
        <input type="password" name="password" value="" required minlength="8" placeholder="至少 8 位" autocomplete="new-password" spellcheck="false" data-pw-blank>
      </label>
      <label class="field"><span>确认密码</span>
        <input type="password" name="password_confirm" value="" required placeholder="再输入一次" autocomplete="new-password" spellcheck="false"
               oninput="this.setCustomValidity('')" data-pw-blank>
      </label>
      <?php if (! empty($needCaptcha)): ?>
        <label class="field"><span>验证码</span><?= Captcha::render('register') ?></label>
      <?php endif ?>
      <button class="btn btn-primary btn-block">注册</button>
    </form>
    <p class="auth-foot">已有账号？<a href="index.php?r=user.login">去登录</a></p>
  </div>
</div>
