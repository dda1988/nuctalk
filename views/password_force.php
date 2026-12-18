<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 强制修改初始密码。
 *
 * 什么时候会看到这页：后台建号时勾了「要求首次登录修改密码」，或管理员在用户管理里
 * 给她重置了密码并勾上「下次登录必须改密码」。在改完之前，除退出外任何页面都会被挡回这里。
 *
 * 不需要输原密码——对方刚刚就是用那串初始密码登录进来的。
 *
 * @var string|null $error
 */
use Core\Util;
use Core\Schema;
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
      <h1>设置新密码</h1>
    </div>
    <p class="auth-sub">
      你现在用的是管理员给的<b>初始密码</b>。为账号安全，请先换成自己记得住的密码，
      换好之后就能正常浏览与发帖了。其他设备上的登录会一并失效。
    </p>

    <?php if (! empty($error)): ?>
      <div class="form-error"><span class="ico">!</span><span><?= Util::e($error) ?></span></div>
    <?php endif ?>

    <form method="post" action="" autocomplete="off"
          onsubmit="if(this.new_password.value!==this.new_password_confirm.value){this.new_password_confirm.setCustomValidity('两次输入的密码不一致');this.new_password_confirm.reportValidity();return false;}return true;">
      <?= Util::csrfField() ?>
      <label class="field"><span>新密码</span>
        <input type="password" name="new_password" value="" required autofocus placeholder="至少 8 位"
               autocomplete="new-password" spellcheck="false" data-pw-blank>
      </label>
      <label class="field"><span>确认新密码</span>
        <input type="password" name="new_password_confirm" value="" required placeholder="再输入一次"
               autocomplete="new-password" spellcheck="false" oninput="this.setCustomValidity('')" data-pw-blank>
      </label>
      <button class="btn btn-primary btn-block">保存并继续</button>
    </form>
    <p class="auth-foot"><a href="index.php?r=user.logout">先退出登录</a></p>
  </div>
</div>
