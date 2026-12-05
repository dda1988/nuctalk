<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}
 /** @var bool $done */ use Core\Util; ?>
<div class="breadcrumb"><a href="index.php">首页</a> <span>›</span> 找回密码</div>
<div class="page-head"><h1>找回密码</h1></div>
<?php if ($done): ?>
  <section class="panel form-panel"><p>如果该邮箱已注册，重置链接已生成。请联系站长获取重置链接，或查看审计记录。</p><a class="btn" href="index.php?r=user.login">返回登录</a></section>
<?php else: ?>
<section class="panel form-panel">
  <form method="post" action="">
    <?= Util::csrfField() ?>
    <label>注册邮箱<input type="email" name="email" required></label>
    <div class="form-actions"><button class="btn btn-primary">发送重置链接</button></div>
  </form>
</section>
<?php endif ?>
