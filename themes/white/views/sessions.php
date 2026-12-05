<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}
 /** @var array $sessions @var string $current @var bool $broken */ use Core\Util; ?>
<div class="breadcrumb"><a href="index.php">首页</a> <span>›</span> 登录设备</div>
<div class="page-head"><h1>登录设备</h1><p class="muted">管理你的登录会话。不绑定 IP。</p></div>
<?php if (! empty($broken)): ?>
  <p class="hint-block">会话数据暂时读不出来（错误已记入日志）。刷新一下再试，不影响浏览帖子；若一直如此，说明数据库里的 sessions 表没能建好。</p>
<?php endif ?>
<section class="panel">
  <?php foreach ($sessions as $s): ?>
    <?php
    // 「记住我」的到期时间：只说到期还剩多久，不印日期——站点内部统一用 UTC，
    // 直接印 UTC 日期会让东八区的人看到「昨天」。没值就是会话级（关浏览器即失效）。
    $exp = trim((string) ($s['expires_at'] ?? ''));
    $expTs = $exp !== '' ? strtotime($exp . ' UTC') : false;
    ?>
    <div class="search-result">
      <strong><?= $s['id'] === $current ? '当前设备' : '其他设备' ?></strong>
      <div class="muted small"><?= Util::e($s['user_agent'] ?? '') ?></div>
      <div class="muted small">活跃于 <?= Util::timeAgo($s['last_active_at']) ?> · 登录于 <?= Util::timeAgo($s['created_at']) ?></div>
      <div class="muted small">
        <?php if ($expTs !== false): ?>
          保持登录 · <?= $expTs > time() ? '还剩约 ' . max(1, (int) ceil(($expTs - time()) / 86400)) . ' 天' : '已到期' ?>
        <?php else: ?>
          仅本次会话 · 关掉浏览器即失效
        <?php endif ?>
      </div>
    </div>
  <?php endforeach ?>
</section>
<section class="panel form-panel" style="margin-top:12px">
  <form method="post" action="">
    <?= Util::csrfField() ?><input type="hidden" name="act" value="logout_all">
    <div class="form-actions"><button class="btn" type="submit">登出其他设备</button>
      <span class="faint small" style="margin-left:10px">当前这台设备会保持登录</span></div>
  </form>
</section>
