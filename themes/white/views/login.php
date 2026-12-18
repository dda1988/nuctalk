<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 登录页。
 * 两种状态：
 *   - 普通：账号 + 密码（后台开了登录验证码时多一个验证码）
 *   - 二次验证：主密码已通过，弹出「二次验证密码」窗口，输对了才真正登录
 * 两个状态共用同一张卡片，二次验证用遮罩弹层盖在上面，视觉上就是「弹窗」。
 */
/** @var string|null $error @var bool $spwdPending @var bool $needCaptcha */
use Core\Util;
use Core\Captcha;
use Core\Schema;
$siteName = Schema::setting('site.name', '叙核 NucTalk');
$siteLogo = \Core\Branding::url('logo');
// 关闭注册时不再挂「立即注册」，否则这一行就是个 403 陷阱
$regOpen = Schema::setting('register.enabled', '1') === '1';
?>
<div class="auth-wrap">
  <div class="auth-card<?= $spwdPending ? ' is-dim' : '' ?>">
    <div class="auth-head">
      <?php if ($siteLogo !== ''): ?>
        <img class="auth-logo" src="<?= Util::e($siteLogo) ?>" alt="<?= Util::e($siteName) ?>">
      <?php else: ?>
        <span class="mark">叙</span>
      <?php endif ?>
      <h1>登录</h1>
    </div>
    <p class="auth-sub">欢迎回来，<?= Util::e($siteName) ?> 继续参与讨论。</p>

    <?php if (! empty($error) && ! $spwdPending): ?>
      <div class="form-error"><span class="ico">!</span><span><?= Util::e($error) ?></span></div>
    <?php endif ?>

    <form method="post" action="">
      <?= Util::csrfField() ?>
      <label class="field"><span>用户名或邮箱</span>
        <input type="text" name="username" required autofocus autocomplete="username"
               value="<?= Util::e(Util::postStr('username')) ?>">
      </label>
      <label class="field"><span>密码</span>
        <input type="password" name="password" required autocomplete="current-password">
      </label>
      <?php
      // 登录保持：天数由后台「站点设置 → 登录保持」决定，设成 0 就不显示这个勾选项
      $keepDays = \Core\Auth::keepDays();
      ?>
      <?php if ($keepDays > 0): ?>
        <label class="check-line keep-line">
          <input type="checkbox" name="remember" value="1" checked>
          <span>记住我，<?= $keepDays ?> 天内免登录</span>
        </label>
      <?php endif ?>
      <?php if ($needCaptcha): ?>
        <label class="field"><span>验证码</span><?= Captcha::render('login') ?></label>
      <?php endif ?>
      <button class="btn btn-primary btn-block">登录</button>
    </form>
    <p class="auth-foot"><a href="index.php?r=user.forgot">忘记密码</a><?php if ($regOpen): ?> · 还没有账号？<a href="index.php?r=user.register">立即注册</a><?php else: ?> · <span class="muted">本站暂未开放注册</span><?php endif ?></p>
  </div>
</div>

<?php if ($spwdPending): ?>
<div class="modal-mask open" role="dialog" aria-modal="true" aria-labelledby="spwd-title">
  <div class="modal-card">
    <div class="modal-head">
      <h2 id="spwd-title">二次验证</h2>
      <p class="muted small">这个账号开启了二次验证密码，请输入后继续。</p>
    </div>

    <?php if (! empty($error)): ?>
      <div class="form-error"><span class="ico">!</span><span><?= Util::e($error) ?></span></div>
    <?php endif ?>

    <form method="post" action="">
      <?= Util::csrfField() ?>
      <input type="hidden" name="spwd_step" value="1">
      <label class="field"><span>二次验证密码</span>
        <input type="password" name="second_password" required autofocus autocomplete="off"
               placeholder="数字、英文或中文，至少 6 位">
      </label>
      <div class="modal-actions">
        <button class="btn btn-primary">验证并登录</button>
        <a class="btn btn-ghost" href="index.php?r=user.logout">返回重新登录</a>
      </div>
    </form>
    <p class="modal-note">忘记二次验证密码？请联系站点管理员重置。</p>
  </div>
</div>
<?php endif ?>
