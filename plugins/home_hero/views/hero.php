<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 首页轮播 + 榜单的模板。变量来自 lib.php 的 hero_render()：
 *   $slides  已展开、已排序的卡片：img / title / sub / link（img 可能为空 = 文字底）
 *   $lists   三个榜单：key/title/more/rows
 *   $cfg     显示开关、条数、间隔
 *
 * 版式是「一栏」：轮播和热门 / 精华 / 最新三个框并排成四格，等宽等高，
 * 整块只占首页一行，不把版块列表往下推很远。没有轮播时三个框自动改成
 * 横向三列，不留空位。
 *
 * 样式与脚本都内联：这一块只在首页出现一次，多一个请求不值得；
 * 类名统一 hero- 前缀，避免和站内其它模块撞名。
 */
use Core\Util;

$hasSlides = ! empty($slides);
// 四格只在「轮播和榜单都有」时成立：只要有一半缺席，剩下的就该铺满整行
$four = $hasSlides && $lists;
?>
<style>
.home-hero{margin:0 0 12px}
/* minmax(0,1fr) 而不是 1fr：榜单在手机上是个可横滑的容器，
   用 auto 最小宽会被它的内容撑开，连带把轮播一起拽出屏幕 */
.hero-row{display:grid;grid-template-columns:minmax(0,1fr);gap:12px}
/* 有轮播：左 62% 大图 + 右 38% 三个框。1.9fr/1fr 是试出来的比例——
   再窄右框的标题就只剩十来个字，再宽轮播就压成矮条。 */
/* 四格：轮播和三个榜单各占一格，等宽等高。display:contents 让三个框直接
   参与外层网格，不再套一层竖排容器——否则右侧只能是一列、和轮播对不齐。 */
.hero-row.has-carousel{grid-template-columns:repeat(4,minmax(0,1fr));align-items:stretch}
.hero-row.has-carousel .hero-lists{display:contents}

.hero-carousel{position:relative;overflow:hidden;border:1px solid var(--line);border-radius:var(--r);
  background:#0F1C2C;min-height:220px}
/* 四格时高度跟旁边三个框走（grid stretch），图片按容器裁切 */
.hero-row.has-carousel .hero-carousel{min-height:0}
/* 没有榜单时轮播独占一行，回到常规横幅比例 */
.hero-row:not(.has-carousel) .hero-carousel{aspect-ratio:3.4/1;min-height:0}
/* 所有 slide 绝对定位叠在一起，只靠 opacity 切换。透明层如果不堵住指针，
   DOM 里最后一张会盖在最上面：点哪张都跳到最后一张的链接，轮播也跟着串。
   同理，透明的 <a> 仍能被 Tab 聚焦——用 visibility + pointer-events 一起关掉，
   只放行当前 .on 那张；visibility 延迟到淡出结束再藏，动画才不会断。 */
.hero-slide{position:absolute;inset:0;display:block;opacity:0;visibility:hidden;pointer-events:none;
  transition:opacity .45s ease,visibility 0s linear .45s;text-decoration:none}
.hero-slide.on{opacity:1;visibility:visible;pointer-events:auto;transition:opacity .45s ease,visibility 0s}
.hero-slide img{width:100%;height:100%;object-fit:cover;display:block}
/* 没有封面的卡片：底色铺满，标题照常压在下面 */
.hero-ph{position:absolute;inset:0;display:block}
.hero-slide--text .hero-cap{padding-bottom:18px}
.hero-slide--text:hover .hero-ph{filter:brightness(1.08)}
.hero-cap{position:absolute;left:0;right:0;bottom:0;padding:30px 18px 15px;color:#fff;
  background:linear-gradient(180deg,rgba(8,14,24,0),rgba(8,14,24,.72))}
.hero-cap b{display:block;font-size:17px;font-weight:600;line-height:1.4;text-shadow:0 1px 2px rgba(0,0,0,.35)}
/* 四格只有 250px 宽：副标题会把图压没，只留标题两行；
   指示点移到右上角，否则正好压在标题条上 */
.hero-row.has-carousel .hero-cap{padding:20px 11px 9px}
.hero-row.has-carousel .hero-cap b{font-size:13.5px;line-height:1.35;
  display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.hero-row.has-carousel .hero-cap i{display:none}
.hero-row.has-carousel .hero-dots{top:9px;right:10px;bottom:auto}
.hero-cap i{display:block;margin-top:3px;font-size:12px;font-style:normal;color:rgba(255,255,255,.82)}
.hero-arrow{position:absolute;top:50%;transform:translateY(-50%);width:30px;height:30px;border-radius:50%;
  border:1px solid rgba(255,255,255,.35);background:rgba(12,20,32,.42);color:#fff;padding:0;
  font-size:15px;line-height:1;cursor:pointer;display:flex;align-items:center;justify-content:center;
  opacity:0;transition:opacity .18s,background .18s}
.hero-carousel:hover .hero-arrow{opacity:1}
.hero-arrow:hover,.hero-arrow:focus-visible{background:rgba(12,20,32,.75);opacity:1}
.hero-arrow.prev{left:12px}
.hero-arrow.next{right:12px}
.hero-dots{position:absolute;right:14px;bottom:13px;display:flex;gap:5px}
.hero-dot{width:6px;height:6px;padding:0;border:0;border-radius:3px;background:rgba(255,255,255,.5);
  cursor:pointer;transition:width .2s,background .2s}
.hero-dot.on{width:16px;background:#fff}

.hero-lists{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
.hero-list{background:#fff;border:1px solid var(--line);border-radius:var(--r);overflow:hidden;min-width:0}
.hero-list .hl-head{display:flex;align-items:center;justify-content:space-between;gap:8px;
  padding:8px 12px;border-bottom:1px solid var(--soft);background:var(--alt)}
.hero-list .hl-head b{font-size:12.5px;font-weight:600;color:#3A4A5E}
.hero-list .hl-head a{font-size:11.5px;color:var(--muted)}
.hero-list .hl-head a:hover{color:var(--brand)}
.hero-list ol{list-style:none;margin:0;padding:3px 0}
.hero-list li a{display:flex;align-items:center;gap:7px;padding:7px 12px;text-decoration:none}
.hero-list li a:hover{background:var(--hover)}
.hl-idx{flex:none;width:15px;font-size:11px;color:var(--faint);font-variant-numeric:tabular-nums;text-align:center}
.hl-idx.top{color:#C2410C;font-weight:700}
.hl-t{flex:1;min-width:0;font-size:12.5px;color:var(--text);
  overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.hero-list li a:hover .hl-t{color:var(--brand)}
.hl-n{flex:none;font-size:11px;color:var(--faint);font-variant-numeric:tabular-nums}
.hl-empty{padding:14px 12px;font-size:12px;color:var(--faint)}

@media(max-width:980px){
  /* 中等屏放不下四个等宽格：轮播独占一行，三个框回到三列 */
  .hero-row.has-carousel{grid-template-columns:repeat(3,minmax(0,1fr))}
  .hero-row.has-carousel .hero-carousel{grid-column:1/-1;aspect-ratio:3.2/1}
}
@media(max-width:760px){
  .hero-row.has-carousel{grid-template-columns:minmax(0,1fr)}
  .hero-carousel{aspect-ratio:16/9;min-height:0}
  .hero-cap{padding:22px 12px 12px}
  .hero-cap b{font-size:14.5px}
  .hero-arrow{opacity:.9;width:28px;height:28px;background:rgba(10,18,30,.62);
    box-shadow:0 1px 4px rgba(0,0,0,.25)}
  .hero-arrow.prev{left:8px}
  .hero-arrow.next{right:8px}
  /* 四格在这一档散开：轮播一行，三个框并成一行横滑（display:contents 必须还原，
     否则三个框没有自己的盒子，没法装滚动容器） */
  .hero-row.has-carousel .hero-lists,
  .hero-lists{display:grid;grid-auto-flow:column;grid-template-columns:none;
    grid-auto-columns:minmax(240px,82%);overflow-x:auto;scroll-snap-type:x mandatory;
    padding-bottom:2px;-webkit-overflow-scrolling:touch}
  .hero-list{scroll-snap-align:start}
}
@media(prefers-reduced-motion:reduce){
  .hero-slide{transition:none}
}
</style>

<div class="home-hero">
  <div class="hero-row<?= $four ? ' has-carousel' : '' ?>">
    <?php if ($hasSlides): ?>
      <div class="hero-carousel" data-hero data-interval="<?= (int) $cfg['interval'] * 1000 ?>">
        <?php $n = 0; foreach ($slides as $s):
          $img = (string) $s['img'];
          $link = trim((string) $s['link']);
          $capT = trim((string) $s['title']);
          $capS = trim((string) $s['sub']);
          $cls = 'hero-slide' . ($n === 0 ? ' on' : '') . ($img === '' ? ' hero-slide--text' : '');
          // 每个位置先算好一块同色系渐变：既给「本来就没图」的卡片当底，
          // 也给「图挂了」的卡片当兜底——外链插图被删/防盗链时不至于留个黑框
          [$c1, $c2] = hero_tint((int) $s['sid'] * 31 + (int) $s['tid']);
          $ph = 'linear-gradient(140deg,' . $c1 . ',' . $c2 . ')';
        ?>
          <?= $link !== '' ? '<a' : '<div' ?> class="<?= $cls ?>"
            <?= $link !== '' ? 'href="' . Util::e($link) . '"' : '' ?>
            <?= $n === 0 ? '' : 'aria-hidden="true"' ?>>
            <?php if ($img !== ''): ?>
            <img src="<?= Util::e($img) ?>" alt="<?= Util::e($capT !== '' ? $capT : '首页推荐') ?>"
              referrerpolicy="no-referrer" decoding="async"
              <?= $n === 0 ? 'fetchpriority="high"' : 'loading="lazy"' ?>
              onerror="this.style.display='none';this.parentNode.style.background=<?= Util::js($ph) ?>">
            <?php else: ?>
              <?php /* 自动条目取不到封面时的兜底：帖子标题压在同色系渐变上，
                       比留一个空洞或者一张破图好看；色调按条目 id 固定，不会乱闪 */ ?>
              <span class="hero-ph" style="background:<?= Util::e($ph) ?>"></span>
            <?php endif ?>
            <?php if ($capT !== '' || $capS !== ''): ?>
              <span class="hero-cap">
                <?php if ($capT !== ''): ?><b><?= Util::e($capT) ?></b><?php endif ?>
                <?php if ($capS !== ''): ?><i><?= Util::e($capS) ?></i><?php endif ?>
              </span>
            <?php endif ?>
          <?= $link !== '' ? '</a>' : '</div>' ?>
        <?php $n++; endforeach ?>
        <?php if ($n > 1): ?>
          <button type="button" class="hero-arrow prev" data-hero-prev aria-label="上一张">&#8249;</button>
          <button type="button" class="hero-arrow next" data-hero-next aria-label="下一张">&#8250;</button>
          <div class="hero-dots">
            <?php for ($d = 0; $d < $n; $d++): ?>
              <button type="button" class="hero-dot<?= $d === 0 ? ' on' : '' ?>" data-hero-dot="<?= $d ?>"
                aria-label="第 <?= $d + 1 ?> 张"></button>
            <?php endfor ?>
          </div>
        <?php endif ?>
      </div>
    <?php endif ?>

    <?php if ($lists): ?>
      <div class="hero-lists">
        <?php foreach ($lists as $l): ?>
          <section class="hero-list">
            <div class="hl-head">
              <b><?= Util::e((string) $l['title']) ?></b>
              <a href="<?= Util::e((string) $l['more']) ?>">更多</a>
            </div>
            <?php if (empty($l['rows'])): ?>
              <p class="hl-empty">暂时没有内容</p>
            <?php else: ?>
              <ol>
                <?php foreach ($l['rows'] as $k => $r): ?>
                  <li>
                    <a href="index.php?r=thread.view&id=<?= (int) $r['id'] ?>">
                      <span class="hl-idx<?= $k < 3 ? ' top' : '' ?>"><?= $k + 1 ?></span>
                      <span class="hl-t" title="<?= Util::e((string) $r['title']) ?>"><?= Util::e((string) $r['title']) ?></span>
                      <?php if ($l['key'] === 'hot'): ?>
                        <span class="hl-n"><?= (int) $r['reply_count'] ?> 回复</span>
                      <?php else: ?>
                        <span class="hl-n"><?= Util::e(Util::timeAgo((string) $r['last_post_at'])) ?></span>
                      <?php endif ?>
                    </a>
                  </li>
                <?php endforeach ?>
              </ol>
            <?php endif ?>
          </section>
        <?php endforeach ?>
      </div>
    <?php endif ?>
  </div>
</div>

<?php if ($hasSlides): ?>
<script>
(function () {
  var box = document.querySelector('.hero-carousel[data-hero]');
  if (!box || box.getAttribute('data-hero-ready')) return;
  box.setAttribute('data-hero-ready', '1');

  var slides = box.querySelectorAll('.hero-slide');
  var dots = box.querySelectorAll('.hero-dot');
  if (slides.length < 2) return;

  var i = 0, timer = null, gap = parseInt(box.getAttribute('data-interval'), 10) || 5000;
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function show(n) {
    n = (n + slides.length) % slides.length;
    if (n === i) return;
    slides[i].classList.remove('on');
    slides[i].setAttribute('aria-hidden', 'true');
    if (dots[i]) dots[i].classList.remove('on');
    i = n;
    slides[i].classList.add('on');
    slides[i].removeAttribute('aria-hidden');
    if (dots[i]) dots[i].classList.add('on');
  }
  function stop() { if (timer) { clearInterval(timer); timer = null; } }
  function play() {
    stop();
    if (reduce || gap < 1500) return;
    timer = setInterval(function () { show(i + 1); }, gap);
  }

  var prev = box.querySelector('[data-hero-prev]');
  var next = box.querySelector('[data-hero-next]');
  if (prev) prev.addEventListener('click', function () { show(i - 1); play(); });
  if (next) next.addEventListener('click', function () { show(i + 1); play(); });
  for (var d = 0; d < dots.length; d++) {
    (function (k) {
      dots[k].addEventListener('click', function () { show(k); play(); });
    })(d);
  }

  box.addEventListener('mouseenter', stop);
  box.addEventListener('mouseleave', play);
  box.addEventListener('focusin', stop);
  box.addEventListener('focusout', play);

  // 触屏左右滑动：横向位移够大且明显大于纵向，才当成翻页（否则会抢页面滚动）
  var sx = 0, sy = 0;
  box.addEventListener('touchstart', function (e) {
    var t = e.touches[0]; sx = t.clientX; sy = t.clientY; stop();
  }, { passive: true });
  box.addEventListener('touchend', function (e) {
    var t = e.changedTouches[0], dx = t.clientX - sx, dy = t.clientY - sy;
    if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy)) show(i + (dx < 0 ? 1 : -1));
    play();
  }, { passive: true });

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) stop(); else play();
  });

  play();
})();
</script>
<?php endif ?>
