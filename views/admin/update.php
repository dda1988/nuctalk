<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 后台 → 版本更新。
 *
 * 只回答三个问题：我现在是哪版、Gitee 上是哪版、要不要去下。
 * 不做「一键升级」——论坛跑在别人的虚拟主机上，自动覆盖文件后果不可控。
 *
 * @var array $check  Update::check() 的结果
 * @var bool  $hasNew
 * @var string $current
 */
use Core\Util;
use Core\Markdown;

$check = $check ?? [];
$hasNew = $hasNew ?? false;
$current = $current ?? '';
$latest = (string) ($check['version'] ?? '');
$at = (int) ($check['at'] ?? 0);
?>
<div class="page-head with-action">
  <div>
    <h1>版本更新</h1>
    <p>检查 Gitee 上有没有比当前程序更新的版本。程序不会自动下载或覆盖文件，下载与升级由你自己完成。</p>
  </div>
  <form method="post" action="index.php?r=admin.update" style="margin:0">
    <?= Util::csrfField() ?>
    <input type="hidden" name="act" value="check">
    <button class="btn btn-ghost btn-sm" type="submit">立即检查</button>
  </form>
</div>

<?php if ($hasNew): ?>
  <section class="panel upd-card is-new">
    <div class="upd-main">
      <div class="upd-kicker"><span class="upd-flag">有新版本</span></div>
      <div class="upd-ver"><?= Util::e($latest) ?></div>
      <?php if (($check['name'] ?? '') !== '' && $check['name'] !== $latest): ?>
        <p class="upd-name"><?= Util::e($check['name']) ?></p>
      <?php endif ?>
      <a class="btn btn-sm upd-btn" href="<?= Util::e($check['url']) ?>" target="_blank" rel="noopener noreferrer">前往 Gitee 下载</a>
    </div>
    <div class="upd-side">
      <h2>怎么升级</h2>
      <ol class="upd-steps">
        <li>先备份整个 <code>data/</code> 目录。</li>
        <li>下载新版整包（或增量包），解开覆盖程序文件，<b>不要</b>覆盖 <code>data/</code>。</li>
        <li>按包内 <code>UPGRADE.txt</code> 自检，页脚版本号变了就算成功。</li>
      </ol>
    </div>
  </section>
<?php elseif ($check['ok'] ?? false): ?>
  <section class="panel upd-card">
    <div class="upd-main">
      <div class="upd-kicker"><span class="upd-flag is-ok">已是最新</span></div>
      <div class="upd-ver"><?= Util::e($current) ?></div>
      <p class="upd-note">Gitee 上最新发行版也是这一版，暂时不用做什么。</p>
    </div>
  </section>
<?php else: ?>
  <section class="panel upd-card">
    <div class="upd-main">
      <div class="upd-kicker"><span class="upd-flag is-warn">检查失败</span></div>
      <div class="upd-ver"><?= Util::e($current) ?></div>
      <p class="upd-note">
        <?= Util::e((string) ($check['error'] ?? '未知原因')) ?>。
        很多虚拟主机默认禁止对外发起 HTTPS 请求，这种情况不影响论坛运行，直接去 Gitee 看一眼即可。
      </p>
      <a class="btn btn-ghost btn-sm" href="<?= Util::e(\App\Update::PAGE) ?>" target="_blank" rel="noopener noreferrer">打开 Gitee 发行版页</a>
    </div>
    <?php if ($at > 0 && $latest !== ''): ?>
      <div class="upd-side">
        <h2>上次看到</h2>
        <p class="upd-last"><?= Util::e($latest) ?> · <?= Util::e(date('Y-m-d H:i', $at)) ?></p>
        <p class="upd-note">这是上一次成功检查的结果，可能已经过期。</p>
      </div>
    <?php endif ?>
  </section>
<?php endif ?>

<?php if ($hasNew && ($check['body'] ?? '') !== ''): ?>
  <section class="panel form-panel">
    <h3>这一版改了什么</h3>
    <div class="markdown-body upd-notes"><?= Markdown::render((string) $check['body']) ?></div>
  </section>
<?php endif ?>

<p class="muted small upd-foot">
  <?php if ($at > 0): ?>
    上次检查：<?= Util::e(date('Y-m-d H:i', $at)) ?> ·
  <?php endif ?>
  当前程序版本 <b><?= Util::e($current) ?></b> ·
  <a href="<?= Util::e(\App\Update::PAGE) ?>" target="_blank" rel="noopener noreferrer">全部发行版</a>
</p>
