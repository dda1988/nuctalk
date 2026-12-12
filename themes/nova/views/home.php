<?php
if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

/** @var array $tree @var array $latest @var array $stats @var array $tags @var array $todayByForum */
use Core\Util;
use Core\Schema;
use Core\Perm;
use Core\Auth;

$canProfile = Perm::can(Auth::user(), 'user.view');
$siteName = Schema::setting('site.name', '叙核 NucTalk');
$siteDesc = Schema::setting('site.description', '一个清爽的中文社区');

/** 版块图标：取 forums.icon，缺省按 slug 猜一个 */
$iconOf = static function (array $f): string {
    $icon = trim((string) ($f['icon'] ?? ''));
    $known = ['chat', 'tech', 'qa', 'notice', 'resource', 'photo', 'music', 'movie', 'game', 'food',
              'travel', 'sport', 'pet', 'job', 'study', 'finance', 'car', 'health', 'market', 'admin'];
    if (in_array($icon, $known, true)) return $icon;
    $slug = strtolower((string) ($f['slug'] ?? ''));
    $map = ['chat' => 'chat', 'tech' => 'tech', 'support' => 'qa', 'notice' => 'notice', 'announce' => 'notice'];
    return $map[$slug] ?? 'chat';
};
/** 版主名字链到用户主页 */
$modLinks = static function (array $mods, int $limit = 2) use ($canProfile): string {
    $out = [];
    foreach (array_slice($mods, 0, $limit) as $m) {
        $uid = (int) ($m['id'] ?? 0);
        if ($uid <= 0) continue;
        $name = Util::e((string) ($m['username'] ?? ''));
        $out[] = $canProfile
            ? '<a class="mod-link" href="index.php?r=user.profile&id=' . $uid . '">' . $name . '</a>'
            : '<span class="mod-link">' . $name . '</span>';
    }
    return implode('、', $out);
};
$forumCount = 0;
foreach ($tree as $c) {
    $forumCount += count($c['children']);
}
$top = $latest[0] ?? null;
?>
<?php /* 桌面版：大标题首屏 + 双栏。手机端整块收起（display:none），改用下面那份「默认风格」列表。 */ ?>
<div class="nv-desk">
<section class="nv-hero">
  <div class="nv-hero-copy">
    <span class="nv-eyebrow"><i class="nv-eyebrow-dot"></i>欢迎来到社区</span>
    <h1><?= Util::e($siteName) ?></h1>
    <p class="nv-hero-sub"><?= Util::e($siteDesc) ?></p>

    <div class="nv-hero-actions">
      <form class="nv-hero-search" method="get" action="index.php" role="search">
        <input type="hidden" name="r" value="search">
        <span class="nv-hs-ico" aria-hidden="true">
          <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round">
            <circle cx="9" cy="9" r="6"/><path d="M13.4 13.4 17 17"/>
          </svg>
        </span>
        <input type="search" name="q" placeholder="搜索主题、作者或标签…" aria-label="站内搜索" autocomplete="off">
        <button type="submit">搜索</button>
      </form>
      <a class="nv-hero-post" href="index.php?r=thread.compose">
        <svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M4 15.5h3l8-8a2.1 2.1 0 0 0-3-3l-8 8v3Z"/>
        </svg>
        <span class="nv-hp-t">发起讨论</span>
      </a>
    </div>

    <div class="nv-kpis">
      <span><b><?= (int) $stats['today'] ?></b>今日新帖</span>
      <span><b><?= number_format((int) $stats['threads']) ?></b>主题</span>
      <span><b><?= number_format((int) $stats['posts']) ?></b>帖子</span>
      <span><b><?= number_format((int) $stats['users']) ?></b>会员</span>
    </div>
  </div>

  <aside class="nv-hero-side">
    <div class="nv-pulse">
      <div class="nv-pulse-hd">
        <span>社区脉搏</span>
        <em class="nv-live"><i></i>在线</em>
      </div>
      <?php
      // 脉搏卡只用一个量：今日新主题（核心的 $todayByForum 就是按版块分组的今日新主题数）。
      // 大数字、分项、标题口径必须一致 —— 之前大数字取的是「今日新增帖子」，
      // 和下面的分布不是同一个统计量，两个数字摆在一起会自相矛盾。
      $barForums = [];
      foreach ($tree as $cat) {
          foreach ($cat['children'] as $bf) {
              $v = (int) ($todayByForum[(int) $bf['id']] ?? 0);
              if ($v > 0) {
                  $barForums[] = ['name' => (string) $bf['name'], 'n' => $v];
              }
          }
      }
      usort($barForums, static fn (array $a, array $b): int => $b['n'] <=> $a['n']);
      $barTotal = 0;
      foreach ($barForums as $bf) {
          $barTotal += $bf['n'];
      }
      $shown = array_slice($barForums, 0, 3);
      $barMax = $shown ? max(array_column($shown, 'n')) : 1;
      ?>
      <div class="nv-pulse-big">
        <b><?= number_format($barTotal) ?></b>
        <span>今日新主题</span>
      </div>
      <?php if ($barTotal > 0): ?>
        <div class="nv-pulse-lab"><span>按版块 · 今日</span>
          <?php if (count($barForums) > count($shown)): ?>
            <span class="nv-pulse-lab-more">+<?= count($barForums) - count($shown) ?> 个版块</span>
          <?php endif ?>
        </div>
        <div class="nv-rows">
          <?php foreach ($shown as $bf): ?>
            <div class="nv-row" title="<?= Util::e($bf['name']) ?> · 今日 <?= (int) $bf['n'] ?> 个新主题">
              <span class="nv-row-n"><?= Util::e($bf['name']) ?></span>
              <span class="nv-row-bar"><i style="width:<?= max(10, (int) round($bf['n'] / max(1, $barMax) * 100)) ?>%"></i></span>
              <b class="nv-row-v"><?= (int) $bf['n'] ?></b>
            </div>
          <?php endforeach ?>
        </div>
      <?php else: ?>
        <div class="nv-pulse-empty">今天还没有新主题 · <a href="index.php?r=thread.compose">开个头</a></div>
      <?php endif ?>
      <?php if ($top): ?>
        <a class="nv-pulse-last" href="index.php?r=thread.view&id=<?= (int) $top['id'] ?>">
          <span class="nv-pulse-last-lab">最新</span>
          <span class="nv-pulse-last-t"><?= Util::e($top['title']) ?></span>
          <span class="nv-pulse-last-m"><?= Util::e($top['forum_name'] ?? '') ?> · <?= Util::timeAgo($top['last_post_at'] ?? null) ?></span>
        </a>
      <?php endif ?>
    </div>
  </aside>
</section>

<?= \Core\Hook::apply('home.above', '') ?>

<div class="nv-layout">
  <div class="nv-main-col">

    <?php if (empty($tree)): ?>
      <div class="nv-card"><div class="empty"><b>还没有版块</b>管理员可以在后台「版块管理」里创建第一个版块。</div></div>
    <?php endif ?>

    <?php foreach ($tree as $cat): ?>
      <section class="nv-card nv-sect">
        <div class="nv-card-hd">
          <div class="nv-hd-left">
            <h2><?= Util::e($cat['name']) ?></h2>
            <span class="nv-hd-sub"><?= count($cat['children']) ?> 个版块<?= $cat['description'] ? ' · ' . Util::e($cat['description']) : '' ?></span>
          </div>
        </div>

        <?php if (empty($cat['children'])): ?>
          <div class="empty">这个分类下还没有版块</div>
        <?php else: ?>
          <div class="nv-forums">
            <?php foreach ($cat['children'] as $f): ?>
              <?php $td = (int) ($todayByForum[(int) $f['id']] ?? 0); ?>
              <a class="nv-forum" href="index.php?r=forum.view&id=<?= (int) $f['id'] ?>">
                <span class="nv-forum-ico">
                  <img src="assets/forum-icons/<?= Util::e($iconOf($f)) ?>.svg" width="22" height="22" alt="">
                </span>
                <span class="nv-forum-b">
                  <b><?= Util::e($f['name']) ?></b>
                  <?php if (! empty($f['description'])): ?>
                    <small><?= Util::e($f['description']) ?></small>
                  <?php else: ?>
                    <small class="nv-forum-empty">还没有简介</small>
                  <?php endif ?>
                  <span class="nv-forum-meta">
                    <span><?= (int) $f['thread_count'] ?> 主题</span>
                    <span><?= (int) $f['post_count'] ?> 帖</span>
                    <?php if ($td > 0): ?><span class="nv-hot">今日 <?= $td ?></span><?php endif ?>
                    <?php if (! empty($f['mods'])): ?><span class="nv-mods">版主 <?= $modLinks($f['mods']) ?></span><?php endif ?>
                  </span>
                </span>
                <span class="nv-forum-arrow" aria-hidden="true">
                  <svg width="15" height="15" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M7.5 4.5 13 10l-5.5 5.5"/></svg>
                </span>
              </a>
            <?php endforeach ?>
          </div>
        <?php endif ?>
      </section>
    <?php endforeach ?>

    <?php if (! empty($latest)): ?>
      <section class="nv-card nv-feed">
        <div class="nv-card-hd">
          <div class="nv-hd-left">
            <h2>最近更新</h2>
            <span class="nv-hd-sub">全站最新 <?= count($latest) ?> 条讨论</span>
          </div>
          <a class="nv-more" href="index.php?r=latest">全部主题<span aria-hidden="true">→</span></a>
        </div>
        <div class="nv-feed-list">
          <?php foreach ($latest as $t): ?>
            <?php $initial = mb_substr((string) ($t['forum_name'] ?? '帖'), 0, 1); ?>
            <a class="nv-feed-row" href="index.php?r=thread.view&id=<?= (int) $t['id'] ?>">
              <span class="nv-feed-f" aria-hidden="true"><?= Util::e($initial) ?></span>
              <span class="nv-feed-b">
                <span class="nv-feed-t"><?= Util::e($t['title']) ?></span>
                <span class="nv-feed-m">
                  <span class="nv-feed-forum"><?= Util::e($t['forum_name'] ?? '') ?></span>
                  <span class="nv-dot-sep">·</span>
                  <span><?= Util::e($t['author'] ?? '') ?></span>
                  <span class="nv-dot-sep">·</span>
                  <span><?= Util::timeAgo($t['last_post_at'] ?? null) ?></span>
                </span>
              </span>
              <?php $rc = (int) ($t['reply_count'] ?? 0); ?>
              <span class="nv-feed-n<?= $rc > 0 ? ' has' : '' ?>" title="<?= $rc ?> 条回复"><?= $rc ?></span>
            </a>
          <?php endforeach ?>
        </div>
      </section>
    <?php endif ?>
  </div>

  <aside class="nv-side">
    <section class="nv-card nv-side-card">
      <div class="nv-card-hd"><div class="nv-hd-left"><h2>站点数据</h2></div></div>
      <div class="nv-tiles">
        <div class="nv-tile"><b><?= number_format((int) $stats['threads']) ?></b><span>主题</span></div>
        <div class="nv-tile"><b><?= number_format((int) $stats['posts']) ?></b><span>帖子</span></div>
        <div class="nv-tile"><b><?= number_format((int) $stats['users']) ?></b><span>会员</span></div>
        <div class="nv-tile"><b><?= $forumCount ?></b><span>版块</span></div>
      </div>
    </section>

    <?php if (! empty($tags)): ?>
      <section class="nv-card">
        <div class="nv-card-hd">
          <div class="nv-hd-left"><h2>热门标签</h2></div>
          <a class="nv-more" href="index.php?r=tags">全部</a>
        </div>
        <div class="nv-chips">
          <?php foreach ($tags as $t): ?>
            <a href="index.php?r=tag.view&id=<?= (int) $t['id'] ?>"><?= Util::e($t['name']) ?><i><?= (int) $t['use_count'] ?></i></a>
          <?php endforeach ?>
        </div>
      </section>
    <?php endif ?>

    <section class="nv-card">
      <div class="nv-card-hd"><div class="nv-hd-left"><h2>快捷入口</h2></div></div>
      <div class="nv-links">
        <a href="index.php?r=thread.compose"><span>发新主题</span><em>把你的问题说清楚</em></a>
        <a href="index.php?r=hot"><span>热门讨论</span><em>大家正在聊什么</em></a>
        <a href="index.php?r=featured"><span>精华内容</span><em>值得反复看的长文</em></a>
        <a href="index.php?r=tags"><span>标签索引</span><em>按话题找内容</em></a>
      </div>
    </section>

    <section class="nv-card nv-note">
      <p><?= Util::e($siteDesc) ?></p>
      <a href="index.php?r=rss">订阅 RSS <span aria-hidden="true">→</span></a>
    </section>
  </aside>
</div>
</div><!-- /.nv-desk -->

<?php
/* 手机端：回到核心默认那套「面包屑 → 统计条 → 热门标签 → 按分类的版块列表」，
   只换配色。不再有首屏大卡、KPI 胶囊、社区脉搏 —— 手机上一进来就是内容。
   结构刻意保持扁平（白底 + 1px 分隔），与默认主题观感一致。 */
?>
<div class="nv-mob">
  <div class="nv-m-crumb">
    <a href="index.php">首页</a><span class="sp">»</span><span>全部版块</span>
  </div>

  <div class="nv-m-stats">
    <span>今日 <b><?= (int) $stats['today'] ?></b> 帖</span><span class="sep">|</span>
    <span>主题 <b><?= number_format((int) $stats['threads']) ?></b></span><span class="sep">|</span>
    <span>帖子 <b><?= number_format((int) $stats['posts']) ?></b></span><span class="sep">|</span>
    <span>会员 <b><?= number_format((int) $stats['users']) ?></b></span>
  </div>

  <?php if (! empty($tags)): ?>
    <div class="nv-m-tags">
      <span class="nv-m-tags-lab">热门标签</span>
      <?php foreach ($tags as $t): ?>
        <a href="index.php?r=tag.view&id=<?= (int) $t['id'] ?>"><?= Util::e($t['name']) ?><i><?= (int) $t['use_count'] ?></i></a>
      <?php endforeach ?>
      <a class="nv-m-tags-more" href="index.php?r=tags">全部 →</a>
    </div>
  <?php endif ?>

  <?php if (empty($tree)): ?>
    <div class="nv-m-group"><div class="empty"><b>还没有版块</b>管理员可以在后台「版块管理」里创建第一个版块。</div></div>
  <?php endif ?>

  <?php foreach ($tree as $cat): ?>
    <section class="nv-m-group">
      <div class="nv-m-ghd">
        <b><?= Util::e($cat['name']) ?></b>
        <span><?= count($cat['children']) ?> 个版块<?= $cat['description'] ? ' · ' . Util::e($cat['description']) : '' ?></span>
      </div>
      <?php if (empty($cat['children'])): ?>
        <div class="empty">这个分类下还没有版块</div>
      <?php else: ?>
        <?php foreach ($cat['children'] as $f): $td = (int) ($todayByForum[(int) $f['id']] ?? 0); ?>
          <a class="nv-m-row" href="index.php?r=forum.view&id=<?= (int) $f['id'] ?>">
            <span class="nv-m-ico">
              <img src="assets/forum-icons/<?= Util::e($iconOf($f)) ?>.svg" width="24" height="24" alt="">
            </span>
            <span class="nv-m-b">
              <span class="nv-m-name"><?= Util::e($f['name']) ?></span>
              <?php if (! empty($f['description'])): ?>
                <span class="nv-m-desc"><?= Util::e($f['description']) ?></span>
              <?php endif ?>
              <span class="nv-m-meta"><?php if ($td > 0): ?><i class="nv-m-hot">今日 <?= $td ?></i><?php endif ?><?= (int) $f['thread_count'] ?> 主题 · <?= (int) $f['post_count'] ?> 帖<?php if (! empty($f['mods'])): ?> · 版主 <?= $modLinks($f['mods'], 1) ?><?php endif ?></span>
            </span>
          </a>
        <?php endforeach ?>
      <?php endif ?>
    </section>
  <?php endforeach ?>

  <a class="nv-m-all" href="index.php?r=latest">查看全部主题<span aria-hidden="true">→</span></a>
</div>
