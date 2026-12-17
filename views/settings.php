<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 账号设置（编辑资料）。
 *
 * 这一页只做三件事：
 *   1. 改公开资料（昵称之外的资料；用户名唯一、只能由管理员改）
 *   2. 改密码：原密码 + 两次新密码，三格留空就表示「这次不改密码」
 *   3. 开关「二次验证密码」：开启后，下次登录输完主密码还要再输这一串
 *
 * 头像不在这里选了 —— 一屏几十个头像既占地方又难找。
 * 现在改成到个人主页点自己的头像，弹层里挑内置头像或上传自己的图。
 *
 * @var array $profile  @var string|null $error @var array $u
 */
use Core\Util;
use Core\Avatar;
$cur = (string) ($u['avatar'] ?? '');
$spwdOn = ! empty($u['second_password_enabled']) && trim((string) ($u['second_password'] ?? '')) !== '';
?>
<div class="crumb"><a href="index.php">首页</a><span class="sp">»</span><span>账号设置</span></div>

<div class="page-head">
  <h1>账号设置</h1>
  <p class="muted">修改公开资料、密码与登录安全选项。</p>
</div>

<?php if (! empty($error)): ?>
  <div class="form-error"><span class="ico">!</span><span><?= Util::e($error) ?></span></div>
<?php endif ?>

<!-- 密码框带 data-pw-blank，页面初始化时清空，避免手机浏览器把已保存的密码自动填进来。 -->
<form method="post" action="" class="form-panel panel" autocomplete="off">
  <?= Util::csrfField() ?>

  <!-- ---------------------------------------------------------------- 头像 -->
  <div class="panel-head">
    <h2>头像</h2>
    <span class="faint small">在个人主页点击头像即可更换</span>
  </div>
  <div class="avatar-now">
    <?= Avatar::img($u, 64, 'avatar-img') ?>
    <div class="avatar-now-txt">
      <p>当前使用的是<?= Avatar::isUpload($cur) ? '上传的图片' : (Avatar::isCustom($cur) ? '外链图片' : '默认头像（名字首字）') ?>。</p>
      <a class="btn btn-sm" href="index.php?r=user.profile&id=<?= (int) $u['id'] ?>">去个人主页换头像</a>
      <span class="faint small">默认按名字首字生成，也可以上传自己的图片（≤ 8MB）</span>
    </div>
  </div>

  <!-- ------------------------------------------------------------ 公开资料 -->
  <div class="panel-head"><h2>公开资料</h2></div>
  <div class="field-grid">
    <label class="field">
      <span>邮箱 <em>用于登录、找回密码与通知</em></span>
      <input type="text" name="email" maxlength="128" inputmode="email" value="<?= Util::e($u['email'] ?? '') ?>" placeholder="name@example.com" autocomplete="email">
    </label>
    <label class="field">
      <span>性别</span>
      <select name="gender">
        <?php $g = (string) ($profile['gender'] ?? ''); ?>
        <option value="" <?= $g === '' ? 'selected' : '' ?>>不填写</option>
        <option value="m" <?= $g === 'm' ? 'selected' : '' ?>>男</option>
        <option value="f" <?= $g === 'f' ? 'selected' : '' ?>>女</option>
        <option value="n" <?= $g === 'n' ? 'selected' : '' ?>>保密</option>
      </select>
    </label>
    <label class="field">
      <span>邮箱可见性</span>
      <?php $hide = (int) ($profile['hide_email'] ?? 1); ?>
      <select name="hide_email">
        <option value="1" <?= $hide ? 'selected' : '' ?>>仅自己可见</option>
        <option value="0" <?= ! $hide ? 'selected' : '' ?>>在主页公开</option>
      </select>
    </label>
    <label class="field">
      <span>微信 <em>可选</em></span>
      <input type="text" name="wechat" maxlength="64" value="<?= Util::e($profile['wechat'] ?? '') ?>" placeholder="微信号">
    </label>
    <label class="field">
      <span>QQ <em>可选</em></span>
      <input type="text" name="qq" maxlength="16" inputmode="numeric" value="<?= Util::e($profile['qq'] ?? '') ?>" placeholder="QQ 号">
    </label>
  </div>

  <label class="field">
    <span>个人主页 <em>可选</em></span>
    <input type="text" name="website" maxlength="120" value="<?= Util::e($profile['website'] ?? '') ?>" placeholder="example.com 或 https://example.com">
  </label>

  <label class="field">
    <span>个性签名 <em>最多 120 字，显示在主页</em></span>
    <input type="text" name="signature" maxlength="120" value="<?= Util::e($profile['signature'] ?? '') ?>" placeholder="一句话介绍自己">
  </label>

  <label class="field">
    <span>个人简介 <em>最多 200 字</em></span>
    <textarea name="bio" rows="4" maxlength="200" placeholder="写点详细的自我介绍"><?= Util::e($u['bio'] ?? '') ?></textarea>
  </label>

  <!-- ---------------------------------------------------------- 帖内展示 -->
  <?php
  // 未保存过资料的用户没有 user_profiles 行，这里给与建表一致的默认值：
  // 性别图标默认公开，签名与联系方式默认不公开（需要自己勾）。
  $visG = (int) ($profile['show_gender'] ?? 1) === 1;
  $visS = (int) ($profile['show_signature'] ?? 0) === 1;
  $visC = (int) ($profile['show_contact'] ?? 0) === 1;
  $visF = (int) ($profile['show_favorites'] ?? 0) === 1;
  ?>
  <div class="panel-head">
    <h2>帖内展示</h2>
    <span class="faint small">勾选后显示在帖子页你的头像下方，不勾只有你自己和站长能看到</span>
  </div>
  <div class="vis-list">
    <label class="check-line">
      <!-- 先 hidden 再 checkbox：勾选时 PHP 取最后一个值，取消勾选也能提交 0 -->
      <input type="hidden" name="show_gender" value="0">
      <input type="checkbox" name="show_gender" value="1" <?= $visG ? 'checked' : '' ?>>
      <span>性别图标</span>
      <span class="faint small">男蓝 ♂ / 女粉 ♀，跟在名字后面；填了性别才显示</span>
    </label>
    <label class="check-line">
      <input type="hidden" name="show_signature" value="0">
      <input type="checkbox" name="show_signature" value="1" <?= $visS ? 'checked' : '' ?>>
      <span>个性签名</span>
      <span class="faint small">显示在你每层楼的资料下方</span>
    </label>
    <label class="check-line">
      <input type="hidden" name="show_contact" value="0">
      <input type="checkbox" name="show_contact" value="1" <?= $visC ? 'checked' : '' ?>>
      <span>联系方式</span>
      <span class="faint small">个人主页、微信、QQ 中已填写的项</span>
    </label>
    <label class="check-line">
      <input type="hidden" name="show_favorites" value="0">
      <input type="checkbox" name="show_favorites" value="1" <?= $visF ? 'checked' : '' ?>>
      <span>我的收藏</span>
      <span class="faint small">勾选后，别人能在你的个人主页看到「收藏」这一栏（默认只有自己看得到）</span>
    </label>
  </div>

  <!-- -------------------------------------------------------------- 改密码 -->
  <div class="panel-head">
    <h2>修改密码</h2>
    <span class="faint small">不改密码就留空，照样能保存上面的资料</span>
  </div>
  <div class="field-grid">
    <label class="field">
      <span>原密码</span>
      <input type="password" name="old_password" value="" autocomplete="new-password" spellcheck="false" placeholder="当前使用的密码" data-pw-blank>
    </label>
    <label class="field">
      <span>新密码</span>
      <input type="password" name="new_password" value="" autocomplete="new-password" spellcheck="false" placeholder="至少 8 位" data-pw-blank>
    </label>
    <label class="field">
      <span>确认新密码</span>
      <input type="password" name="new_password_confirm" value="" autocomplete="new-password" spellcheck="false" placeholder="再输一次新密码" data-pw-blank>
    </label>
  </div>
  <p class="hint-block">三格都空 = 不改密码。填了就要填全，保存后所有设备都会退出登录，需要用新密码重新登录。为安全起见，本页不会自动填入密码，请手动输入。</p>

  <!-- --------------------------------------------------- 二次验证密码（可选） -->
  <div class="panel-head">
    <h2>二次验证密码</h2>
    <span class="faint small">可选，相当于登录时的第二道口令</span>
  </div>

  <div class="switch-row">
    <label class="switch">
      <input type="checkbox" name="second_password_enabled" value="1" <?= $spwdOn ? 'checked' : '' ?>>
      <span class="switch-ui"></span>
      <span class="switch-txt">开启二次验证密码</span>
    </label>
    <span class="faint small"><?= $spwdOn ? '当前：已开启' : '当前：未开启（只输密码即可登录）' ?></span>
  </div>

  <div class="spwd-box">
    <div class="field-grid">
      <label class="field">
        <span><?= $spwdOn ? '新的二次验证密码' : '二次验证密码' ?> <em>至少 6 位</em></span>
        <input type="password" name="second_password" maxlength="32" value="" autocomplete="new-password" spellcheck="false"
               placeholder="<?= $spwdOn ? '留空表示不改' : '例如 123456、mycat1、今天也要开心' ?>" data-pw-blank>>
      </label>
      <label class="field">
        <span>再输一次</span>
        <input type="password" name="second_password_confirm" maxlength="32" value="" autocomplete="new-password" spellcheck="false" placeholder="两次要一致" data-pw-blank>
      </label>
    </div>
    <ul class="spwd-tips">
      <li>开启后，<b>每次登录</b>会在输完密码后弹窗要求再输这一串，防止密码泄露被人直接登进来。</li>
      <li>支持<b>纯数字、英文字母或中文</b>，6 位以上都行，比如 <code>123456</code>、<code>mycat1</code>、<code>今天也要开心</code>。</li>
      <li>它和主密码是两回事：改主密码不会影响它；关闭它也不需要主密码。</li>
      <li>如果忘了，只能联系站点管理员帮忙关闭。</li>
    </ul>
  </div>

  <div class="form-actions">
    <button class="btn btn-primary" type="submit">保存设置</button>
    <span class="tail">用户名 <b><?= Util::e($u['username']) ?></b> 不可修改 · 如需改名请联系管理员</span>
  </div>
</form>
