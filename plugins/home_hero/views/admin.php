<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 首页轮播后台视图。
 * @var array|null $edit @var array $rows @var array $cfg
 */
use Core\Util;

/** 库里存的文件名 → 能直接放进 <img src> 的地址 */
$src = static function (string $image): string {
    return hero_img_url($image);
};
$val = static function (string $k, string $d = '') use ($edit): string {
    return (string) ($edit[$k] ?? $d);
};
$activeN = 0;
foreach ($rows as $r) {
    if ((int) $r['is_active'] === 1) {
        $activeN++;
    }
}
// 上传图在库里是 img-<hex>.<ext>，不该回填到「图片地址」输入框里
$curImage = (string) $val('image');
$imgUrlVal = preg_match('/^img-[a-f0-9]{16}\./', $curImage) ? '' : $curImage;
?>
<div class="page-head">
  <h1>首页轮播</h1>
  <p class="muted">
    已添加 <?= count($rows) ?> 张，启用 <?= $activeN ?> 张。启用后显示在首页「全部版块」标题下方，
    轮播图下方可同时挂热门 / 精华 / 最新三栏榜单；不想显示某一半，在下面分别关掉即可。
  </p>
</div>

<section class="panel form-panel">
  <div class="panel-head"><h2>显示设置</h2><span class="faint small">改动即时生效</span></div>
  <form method="post" action="index.php?r=admin.plugin&amp;slug=home_hero&amp;act=settings">
    <?= Util::csrfField() ?>
    <label class="check-inline">
      <input type="checkbox" name="show_slides" value="1" <?= $cfg['show_slides'] ? 'checked' : '' ?>>
      显示顶部图片轮播
    </label>
    <label class="check-inline">
      <input type="checkbox" name="show_lists" value="1" <?= $cfg['show_lists'] ? 'checked' : '' ?>>
      显示热门 / 精华 / 最新三栏榜单
    </label>
    <div class="form-row">
      <label>每栏条数 <span class="muted small">3–8 条，默认 4；这个数字决定四格整体高度</span>
        <input type="number" name="list_count" min="3" max="8" value="<?= (int) $cfg['count'] ?>">
      </label>
      <label>自动播放间隔 <span class="muted small">3–12 秒；只有一张图时不轮播</span>
        <input type="number" name="interval" min="3" max="12" value="<?= (int) $cfg['interval'] ?>">
      </label>
    </div>
    <div class="form-actions"><button class="btn btn-primary">保存设置</button></div>
  </form>
</section>

<section class="panel form-panel">
  <div class="panel-head">
    <h2><?= $edit ? '编辑轮播图' : '添加轮播图' ?></h2>
    <?php if ($edit): ?><a class="link-btn" href="index.php?r=admin.plugin&amp;slug=home_hero">取消编辑</a><?php endif ?>
  </div>
  <form method="post" enctype="multipart/form-data" action="index.php?r=admin.plugin&amp;slug=home_hero&amp;act=save">
    <?= Util::csrfField() ?>
    <input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">

    <?php $kindCur = (string) $val('kind', 'image') === 'auto' ? 'auto' : 'image'; ?>

    <div class="form-row">
      <label>类型 <span class="muted small">手动传图适合公告与活动；自动取图靠帖子自己更新，不用天天换</span>
        <select name="kind" data-hero-kind>
          <option value="image" <?= $kindCur === 'image' ? 'selected' : '' ?>>手动上传图片</option>
          <option value="auto" <?= $kindCur === 'auto' ? 'selected' : '' ?>>自动从帖子取图</option>
        </select>
      </label>
      <label>排序 <span class="muted small">数字小的在前；自动条目按这个值插进整串</span>
        <input type="number" name="sort" value="<?= (int) $val('sort', '0') ?>">
      </label>
    </div>

    <div data-when="image">
      <div class="form-row">
        <label>标题 <span class="muted small">压在图片左下角，可留空</span>
          <input type="text" name="title" maxlength="80" value="<?= Util::e($val('title')) ?>" placeholder="例如：新版本 0.16 上线">
        </label>
        <label>副标题 <span class="muted small">可选，一行小字</span>
          <input type="text" name="subtitle" maxlength="160" value="<?= Util::e($val('subtitle')) ?>" placeholder="例如：新增版块横排与首页轮播">
        </label>
      </div>

      <div class="form-row">
        <label>上传图片 <span class="muted small">PNG / JPG / WebP / GIF，≤5MB，建议 1200×640</span>
          <input type="file" name="image_file" accept="image/png,image/jpeg,image/webp,image/gif">
        </label>
        <label>或填图片地址 <span class="muted small">站外 http(s) 链接，或 assets/ 下的站内图</span>
          <input type="text" name="image_url" value="<?= Util::e($imgUrlVal) ?>" placeholder="https://example.com/banner.jpg">
        </label>
      </div>
      <?php if ($edit && (string) $val('image') !== ''): ?>
        <div class="field">
          <span>当前图片</span>
          <img src="<?= Util::e($src((string) $val('image'))) ?>" alt=""
               style="max-width:420px;width:100%;border:1px solid var(--line);border-radius:4px;display:block">
          <p class="hint">上传新图会替换这张；只改文字可以不动图片。</p>
        </div>
      <?php endif ?>

      <label>跳转地址 <span class="muted small">留空则不可点击；可填站内 index.php?r=thread.view&amp;id=1</span>
        <input type="text" name="link" value="<?= Util::e($val('link')) ?>" placeholder="https://example.com/topic">
      </label>
    </div>

    <div data-when="auto">
      <div class="form-row">
        <label>取图来源
          <select name="auto_src">
            <?php
            $srcCur = (string) $val('auto_src', 'latest');
            // 旧数据 auto_src=forum 现在等价于「最新发布 + 限定版块」，编辑时归到最新发布
            if ($srcCur === 'forum') {
                $srcCur = 'latest';
            }
            foreach ([
                'latest' => '最新发布',
                'hot' => '本周热门（回复×4 + 浏览）',
                'featured' => '精华主题',
            ] as $k => $lbl): ?>
              <option value="<?= $k ?>" <?= $srcCur === $k ? 'selected' : '' ?>><?= Util::e($lbl) ?></option>
            <?php endforeach ?>
          </select>
        </label>
        <label>限定版块 <span class="muted small">只取这个版块的主题，对任何来源都生效；不选 = 全站</span>
          <select name="auto_forum">
            <option value="0">— 全站（不限版块） —</option>
            <?php $fCur = (int) $val('auto_forum', '0'); ?>
            <?php foreach ($cats as $c): ?>
              <optgroup label="<?= Util::e((string) $c['name']) ?>">
                <?php foreach ($forums as $f): ?>
                  <?php if ((int) $f['parent_id'] !== (int) $c['id']) { continue; } ?>
                  <option value="<?= (int) $f['id'] ?>" <?= $fCur === (int) $f['id'] ? 'selected' : '' ?>><?= Util::e((string) $f['name']) ?></option>
                <?php endforeach ?>
              </optgroup>
            <?php endforeach ?>
          </select>
        </label>
      </div>
      <label style="max-width:340px">每次取几张 <span class="muted small">1–6 张；每张对应一个帖子，标题和链接自动带过来</span>
        <input type="number" name="auto_limit" min="1" max="6" value="<?= (int) $val('auto_limit', '3') ?>">
      </label>
      <p class="hint">封面取帖子里的第一张图（附件优先，其次正文插图），只保留能取到图的帖子；取不满「每次取几张」时有几张显示几张，一张都没图时这一条不显示。</p>
    </div>

    <label class="check-line">
      <input type="checkbox" name="is_active" value="1" <?= $edit ? ((int) $val('is_active') === 1 ? 'checked' : '') : 'checked' ?>>
      启用这张
    </label>

    <div class="form-actions"><button class="btn btn-primary"><?= $edit ? '保存修改' : '添加' ?></button></div>
  </form>
  <script>
  (function () {
    var sel = document.querySelector('[data-hero-kind]');
    if (!sel) return;
    function sync() {
      var v = sel.value;
      var boxes = document.querySelectorAll('[data-when]');
      for (var i = 0; i < boxes.length; i++) {
        boxes[i].style.display = boxes[i].getAttribute('data-when') === v ? '' : 'none';
      }
    }
    sel.addEventListener('change', sync);
    sync();
  })();
  </script>
</section>

<section class="panel">
  <div class="panel-head"><h2>全部轮播图</h2><span class="faint small">按排序值显示，停用的不出现在首页</span></div>
  <table class="data-table">
    <thead><tr><th>预览</th><th>类型</th><th>标题 / 来源</th><th>跳转</th><th>排序</th><th>状态</th><th>操作</th></tr></thead>
    <tbody>
      <?php
      $srcLabel = ['latest' => '最新发布', 'hot' => '本周热门', 'featured' => '精华主题', 'forum' => '最新发布'];
      $fname = [];
      foreach ($forums as $f) { $fname[(int) $f['id']] = (string) $f['name']; }
      foreach ($rows as $r):
        $isAuto = (string) ($r['kind'] ?? 'image') === 'auto';
        $aSrc = (string) ($r['auto_src'] ?? 'latest');
        $aFid = (int) ($r['auto_forum'] ?? 0);
        $aN = (int) ($r['auto_limit'] ?? 3);
      ?>
        <tr>
          <td>
            <?php if ($isAuto): ?>
              <span class="faint small">自动</span>
            <?php else: ?>
              <img src="<?= Util::e($src((string) $r['image'])) ?>" alt=""
                   style="width:96px;height:30px;object-fit:cover;border-radius:3px;border:1px solid var(--soft);display:block">
            <?php endif ?>
          </td>
          <td>
            <?php if ($isAuto): ?>
              <em class="tag">自动</em>
            <?php else: ?>
              <em class="tag tag-lock">图片</em>
            <?php endif ?>
          </td>
          <td>
            <?php if ($isAuto): ?>
              <b><?= Util::e($srcLabel[$aSrc] ?? '最新发布') ?></b>
              <?php if ($aFid > 0): ?>
                <div class="muted small">限定版块：<?= Util::e($fname[$aFid] ?? ('#' . $aFid)) ?></div>
              <?php elseif ($aSrc === 'forum'): ?>
                <div class="muted small" style="color:var(--danger,#B91C1C)">旧数据未选限定版块，不显示；编辑后重选即可</div>
              <?php endif ?>
              <div class="muted small">每次取 <?= $aN ?> 张，按帖子实际内容生成</div>
            <?php else: ?>
              <b><?= Util::e((string) $r['title'] !== '' ? (string) $r['title'] : '（无标题）') ?></b>
              <?php if ((string) $r['subtitle'] !== ''): ?>
                <div class="muted small"><?= Util::e((string) $r['subtitle']) ?></div>
              <?php endif ?>
            <?php endif ?>
          </td>
          <td class="muted small" style="max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
            <?php if ($isAuto): ?>
              <span class="faint">跟随帖子上线</span>
            <?php else: ?>
              <?= (string) $r['link'] !== '' ? Util::e((string) $r['link']) : '<span class="faint">不可点击</span>' ?>
            <?php endif ?>
          </td>
          <td class="muted"><?= (int) $r['sort'] ?></td>
          <td><?= (int) $r['is_active'] === 1 ? '<em class="tag ok">启用</em>' : '<em class="tag tag-lock">停用</em>' ?></td>
          <td class="cell-ops">
            <a class="link-btn" href="index.php?r=admin.plugin&amp;slug=home_hero&amp;act=edit&amp;id=<?= (int) $r['id'] ?>">编辑</a>
            <form method="post" action="index.php?r=admin.plugin&amp;slug=home_hero&amp;act=toggle" class="inline-form">
              <?= Util::csrfField() ?>
              <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
              <button class="link-btn"><?= (int) $r['is_active'] === 1 ? '停用' : '启用' ?></button>
            </form>
            <form method="post" action="index.php?r=admin.plugin&amp;slug=home_hero&amp;act=delete" class="inline-form"
                  onsubmit="return confirm('删除这张轮播图？上传的图片文件也会一并删除。')">
              <?= Util::csrfField() ?>
              <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
              <button class="link-btn danger">删除</button>
            </form>
          </td>
        </tr>
      <?php endforeach ?>
      <?php if (empty($rows)): ?>
        <tr><td colspan="7" class="muted" style="text-align:center;padding:18px">还没有轮播图。上传一张图片，或者加一条「自动从帖子取图」，首页顶部就会多一块。</td></tr>
      <?php endif ?>
    </tbody>
  </table>
</section>
