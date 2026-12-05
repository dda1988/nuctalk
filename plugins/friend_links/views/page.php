<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 友链页视图。
 * @var array $rows
 */
use Core\Util;

$host = static function (string $url): string {
    $h = parse_url($url, PHP_URL_HOST);
    return is_string($h) ? preg_replace('/^www\./i', '', $h) : '';
};
?>
<div class="crumb"><a href="index.php">首页</a><span class="sp">»</span><span>友情链接</span></div>

<section class="panel">
  <div class="tbar">
    <div>
      <h1>友情链接</h1>
      <div class="tmeta"><span>共 <b><?= count($rows) ?></b> 个站点</span><span>欢迎交换链接，请在留言中附上站点信息</span></div>
    </div>
  </div>
  <div class="pad">
    <?php if (empty($rows)): ?>
      <div class="empty"><b>还没有友链</b>管理员可以在后台「运营 → 友情链接」添加。</div>
    <?php else: ?>
      <div class="links-grid">
        <?php foreach ($rows as $r): ?>
          <?php $logo = trim((string) ($r['logo'] ?? '')); ?>
          <a class="link-card" href="<?= Util::e((string) $r['url']) ?>" target="_blank" rel="noopener nofollow">
            <span class="link-logo">
              <?php if ($logo !== ''): ?>
                <img src="<?= Util::e($logo) ?>" alt="" loading="lazy" referrerpolicy="no-referrer"
                     onerror="this.parentNode.textContent=<?= Util::js(mb_substr((string) $r['name'], 0, 1)) ?>">
              <?php else: ?>
                <?= Util::e(mb_substr((string) $r['name'], 0, 1)) ?>
              <?php endif ?>
            </span>
            <span class="link-main">
              <b><?= Util::e((string) $r['name']) ?></b>
              <span class="link-host"><?= Util::e($host((string) $r['url'])) ?></span>
              <?php if (trim((string) $r['description']) !== ''): ?>
                <span class="link-desc"><?= Util::e((string) $r['description']) ?></span>
              <?php endif ?>
            </span>
          </a>
        <?php endforeach ?>
      </div>
    <?php endif ?>
  </div>
</section>
