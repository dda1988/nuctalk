<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 版本发布页。
 *
 * 数据来自后台 → 版本发布（settings.release.items）。下载地址一律指向
 * Gitee 发行版附件，官方站不存安装包，页面只负责把「哪个版本、改了什么、
 * 下哪个包、怎么升」讲清楚。
 *
 * @var array<int,array<string,mixed>> $items
 */
use Core\Util;
use Core\Markdown;
use Core\Perm;
use App\Releases;

$items = $items ?? [];
$current = Releases::current($items);
$me = \Core\Auth::user();
$canManage = Perm::can($me, 'admin.settings');
?>
<div class="breadcrumb"><a href="index.php">首页</a> <span>›</span> 版本发布</div>

<div class="page-head with-action">
  <div>
    <h1>版本发布</h1>
    <p>每个版本的更新说明、完整安装包与增量升级包都在这里；安装包托管在 Gitee，下载不占本站流量。</p>
  </div>
  <?php if ($canManage): ?>
    <a class="btn btn-ghost btn-sm" href="index.php?r=admin.releases">管理版本</a>
  <?php endif ?>
</div>

<?php if ($current === null): ?>
  <section class="panel pad">
    <p class="muted">还没有发布记录。</p>
    <?php if ($canManage): ?>
      <p class="muted small" style="margin-top:6px">
        到 <a href="index.php?r=admin.releases">后台 → 版本发布</a> 添加第一条，填上版本号、更新说明和两个包的地址即可。
      </p>
    <?php endif ?>
  </section>
<?php else: ?>
  <?php
  $czip = Releases::size((int) $current['zip_size']);
  $cup = Releases::size((int) $current['up_size']);
  ?>
  <section class="rel-hero">
    <div class="rel-hero-main">
      <div class="rel-hero-kicker">
        <span class="rel-flag">当前版本</span>
        <span class="rel-chan"><?= Util::e(Releases::CHANNELS[$current['channel']] ?? '') ?></span>
        <span class="faint"><?= Util::e($current['date']) ?></span>
      </div>
      <div class="rel-hero-ver"><?= Util::e(Releases::label($current['version'])) ?></div>
      <?php
      // 本版要点：从更新说明里压出第一段纯文本，让人不滚到列表也知道这版改了什么。
      // 只是摘要，完整内容在下面「全部版本」里。
      $lead = mb_substr(\App\Search::plain($current['notes']), 0, 110);
      ?>
      <?php if (trim($lead) !== ''): ?>
        <p class="rel-hero-lead"><?= Util::e($lead) ?><?= mb_strlen(\App\Search::plain($current['notes'])) > 110 ? '…' : '' ?></p>
      <?php endif ?>
      <div class="rel-dl">
        <?php if ($current['zip_url'] !== ''): ?>
          <a class="btn btn-primary rel-dl-btn" href="<?= Util::e($current['zip_url']) ?>" rel="noopener">
            下载完整安装包<?php if ($czip !== ''): ?><span class="rel-size"><?= Util::e($czip) ?></span><?php endif ?>
          </a>
        <?php endif ?>
        <?php if ($current['up_url'] !== ''): ?>
          <a class="btn btn-ghost rel-dl-btn" href="<?= Util::e($current['up_url']) ?>" rel="noopener">
            增量升级包<?php if ($cup !== ''): ?><span class="rel-size"><?= Util::e($cup) ?></span><?php endif ?>
          </a>
        <?php endif ?>
        <?php if ($current['zip_url'] === '' && $current['up_url'] === ''): ?>
          <span class="muted small">本版暂未提供下载地址。</span>
        <?php endif ?>
      </div>
      <div class="rel-sum">
        <?php if ($current['zip_md5'] !== ''): ?>
          <span class="rel-sum-k">整包 MD5</span>
          <code class="rel-md5"><?= Util::e($current['zip_md5']) ?></code>
          <button type="button" class="rel-copy" data-copy="<?= Util::e($current['zip_md5']) ?>">复制</button>
        <?php endif ?>
        <?php if ($current['up_md5'] !== ''): ?>
          <span class="rel-sum-k">升级包 MD5</span>
          <code class="rel-md5"><?= Util::e($current['up_md5']) ?></code>
          <button type="button" class="rel-copy" data-copy="<?= Util::e($current['up_md5']) ?>">复制</button>
        <?php endif ?>
      </div>
    </div>
    <aside class="rel-hero-side">
      <h2>怎么升级</h2>
      <ol class="rel-steps">
        <li>先备份 <code>data/</code> 目录与数据库（整站拷一份最省事）。</li>
        <li>上传增量包解开，覆盖到站点根目录；整包则是解压后覆盖程序文件，<b>不要</b>覆盖 <code>data/</code>。</li>
        <li>按包里的 <code>UPGRADE.txt</code> 逐条自检。数据库结构启动时自动补齐，不用手动跑 SQL。</li>
      </ol>
      <?php if ((int) $current['thread_id'] > 0): ?>
        <a class="btn btn-ghost btn-sm btn-block" href="index.php?r=thread.view&id=<?= (int) $current['thread_id'] ?>">查看本版讨论帖</a>
      <?php endif ?>
    </aside>
  </section>
<?php endif ?>

<?php if ($items !== []): ?>
  <section class="panel">
    <div class="panel-head">
      <h2>全部版本</h2>
      <span class="faint small">共 <?= count($items) ?> 个</span>
    </div>
    <div class="rel-list">
      <?php foreach ($items as $it): ?>
        <?php
        $isCur = $current !== null && $it['version'] === $current['version'];
        $zip = Releases::size((int) $it['zip_size']);
        $up = Releases::size((int) $it['up_size']);
        ?>
        <article class="rel-item<?= $isCur ? ' is-current' : '' ?>" id="v<?= Util::e($it['version']) ?>">
          <div class="rel-item-head">
            <span class="rel-item-ver"><?= Util::e(Releases::label($it['version'])) ?></span>
            <span class="rel-chan"><?= Util::e(Releases::CHANNELS[$it['channel']] ?? '') ?></span>
            <?php if ($isCur): ?><span class="rel-flag">当前</span><?php endif ?>
            <span class="faint small rel-item-date"><?= Util::e($it['date']) ?></span>
          </div>
          <?php if ($it['notes'] !== ''): ?>
            <?php if ($isCur): ?>
              <div class="markdown-body rel-notes"><?= Markdown::render($it['notes']) ?></div>
            <?php else: ?>
              <?php /* 旧版本说明默认收起：版本页多数人是来下最新包的，归档内容不该把首屏撑长 */ ?>
              <details class="rel-more">
                <summary>查看更新说明</summary>
                <div class="markdown-body rel-notes"><?= Markdown::render($it['notes']) ?></div>
              </details>
            <?php endif ?>
          <?php endif ?>
          <div class="rel-item-dl">
            <?php if ($it['zip_url'] !== ''): ?>
              <a class="btn btn-ghost btn-sm" href="<?= Util::e($it['zip_url']) ?>" rel="noopener">完整包<?php if ($zip !== ''): ?> <?= Util::e($zip) ?><?php endif ?></a>
            <?php endif ?>
            <?php if ($it['up_url'] !== ''): ?>
              <a class="btn btn-ghost btn-sm" href="<?= Util::e($it['up_url']) ?>" rel="noopener">升级包<?php if ($up !== ''): ?> <?= Util::e($up) ?><?php endif ?></a>
            <?php endif ?>
            <?php if ($it['zip_md5'] !== ''): ?>
              <span class="faint small mono">MD5 <?= Util::e($it['zip_md5']) ?></span>
              <button type="button" class="rel-copy" data-copy="<?= Util::e($it['zip_md5']) ?>">复制</button>
            <?php endif ?>
            <?php if ((int) $it['thread_id'] > 0): ?>
              <a class="small rel-thread" href="index.php?r=thread.view&id=<?= (int) $it['thread_id'] ?>">讨论帖</a>
            <?php endif ?>
          </div>
        </article>
      <?php endforeach ?>
    </div>
  </section>
<?php endif ?>
