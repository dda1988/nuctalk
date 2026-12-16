<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 标签页：标签云。
 *
 * 老版是一块面板里平铺同样大小、同样颜色的 `.tag-label`，标签一多就成一堵墙，
 * 也看不出哪个是热门标签。这里只改视觉，不动数据与路由：
 *   - 字号按使用次数分 5 档（相对最大值 + 绝对量兜底），一眼看出主次；
 *   - 8 种颜色按标签 id 取模循环，同一个标签每次刷新颜色固定（不随机）；
 *   - 使用次数缩小放在名字右侧，信息保留但不抢字号。
 *
 * 本文件是核心 views/tags.php 的副本（保留副本是为了给改主题的人一个起点）；
 * 核心改了这个页面之后要跟着同步，否则会一直用这份旧的。
 *
 * @var array $tags
 */
use Core\Util;

// 核心 allTags 已经按 use_count DESC 排好，这里再兜一次：
// 以后换了数据源，字号分级也不会和排列顺序打架。
$list = $tags ?? [];
usort($list, static function (array $a, array $b): int {
    $ca = (int) ($a['use_count'] ?? 0);
    $cb = (int) ($b['use_count'] ?? 0);
    return $ca === $cb ? ((int) $a['id'] <=> (int) $b['id']) : ($cb <=> $ca);
});

$total = count($list);
$uses = 0;
foreach ($list as $t) {
    $uses += (int) ($t['use_count'] ?? 0);
}

// 次数 → 字号档（1..5）。
// 用「相对最大值」而不是绝对阈值：小站可能最多只有 2 个帖，按「10+ 才算最大」排，
// 整页会一样大、看不出主次；大站又会被几个超热标签拉得太开。比例法两头都稳。
$maxUse = 1;
foreach ($list as $t) {
    $maxUse = max($maxUse, (int) ($t['use_count'] ?? 0));
}
$sizeOf = static function (int $n) use ($maxUse): int {
    if ($n <= 0) {
        return 1;
    }
    $ratio = $n / $maxUse;
    $s = $ratio >= 0.85 ? 5 : ($ratio >= 0.6 ? 4 : ($ratio >= 0.4 ? 3 : ($ratio >= 0.2 ? 2 : 1)));
    // 绝对量兜底：用了几十次的标签，在这个站里不该缩成最小号
    if ($n >= 10 && $s < 4) {
        $s = 4;
    }
    return $s;
};
?>
<div class="breadcrumb"><a href="index.php">首页</a> <span>›</span> 标签</div>
<div class="page-head">
  <h1>全部标签</h1>
  <?php if ($list): ?>
    <p>共 <?= (int) $total ?> 个标签 · <?= number_format($uses) ?> 次使用，字号越大用得越多。</p>
  <?php endif ?>
</div>
<section class="panel pad">
  <?php if (empty($list)): ?>
    <p class="muted">暂无标签。发帖时在右侧「标签」里加几个试试。</p>
  <?php else: ?>
    <div class="tagcloud" aria-label="标签云">
      <?php foreach ($list as $t):
          $n = (int) ($t['use_count'] ?? 0);
      ?>
        <a class="s<?= $sizeOf($n) ?> c<?= ((int) $t['id'] % 8) + 1 ?>"
           href="index.php?r=tag.view&id=<?= (int) $t['id'] ?>"
           title="<?= Util::e($t['name']) ?> · <?= $n ?> 个主题"><span class="cn"><?= Util::e($t['name']) ?></span><span class="cc"><?= $n ?></span></a>
      <?php endforeach ?>
    </div>
  <?php endif ?>
</section>
