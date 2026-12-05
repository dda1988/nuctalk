<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 后台 → 版本发布。
 *
 * 一版一块，整页一起提交：版本一年十几条，一屏看全比「点进点出改单条」快，
 * 也能一眼看出当前版本标在哪一条上。空行（版本号没填）保存时自动跳过。
 *
 * @var array<int,array<string,mixed>> $rows
 * @var array|null $current
 * @var array<string,string> $channels
 */
use Core\Util;

$rows = $rows ?? [];
$current = $current ?? null;
$channels = $channels ?? [];
$enabled = $enabled ?? false;
$me = $_me ?? null;
?>
<div class="page-head with-action">
  <div>
    <h1>版本发布</h1>
    <p>给自己站点发布版本、更新说明和安装包用。<b>默认关闭</b>：开启且填了记录，前台才会出现这个页面。</p>
  </div>
  <?php if ($enabled): ?>
    <a class="btn btn-ghost btn-sm" href="index.php?r=releases" target="_blank" rel="noopener">预览发布页</a>
  <?php endif ?>
</div>

<?php if (! $enabled): ?>
  <p class="hint-block" style="border-left-color:#D9A441;background:#FDF7E8">
    <b>这个功能现在是关闭的。</b>论坛程序本身不需要它——只有当你确实要在站里发布
    「我的程序又出了哪一版、去哪下载」时才用得上。<br>
    勾选下面的「启用版本发布页」并保存，前台 <code>index.php?r=releases</code> 才会出现；
    不启用时访问该地址按 404 处理，页脚也不会多出任何链接。
  </p>
<?php endif ?>

<form method="post" action="index.php?r=admin.releases" id="rel-form">
  <?= Util::csrfField() ?>
  <input type="hidden" name="act" value="save">

<section class="panel form-panel">
  <h3>开关</h3>
  <label class="check" style="font-size:12.5px">
    <input type="checkbox" name="release_enabled" value="1"<?= $enabled ? ' checked' : '' ?>>
    启用版本发布页
    <span class="muted small" style="margin-left:6px">关闭后前台立即 404，后台记录保留</span>
  </label>
</section>

<p class="hint-block">
  <b>版本号</b>：如 <code>1.0.4-beta</code>，不用带 v，前台会自动加。<br>
  <b>发布地址</b>：打开 Gitee 发行版 → 对应版本的附件 → 右键复制链接，形如
  <code>https://gitee.com/nuctalk/nuctalk/releases/download/v1.0.4-beta/xxx.zip</code>。<br>
  <b>体积</b>填字节数（资源管理器里右键属性能看到），留空就不显示；前台自动换算成 KB / MB。<br>
  <b>更新说明</b>支持 Markdown：<code>### 标题</code>、<code>- 列表</code>、<code>**粗体**</code> 都会渲染。
</p>

  <?php if ($rows === []): ?>
    <section class="panel pad">
      <p class="muted">还没有任何版本记录。点下面的「新增一条」开始填，第一条建议就是当前线上版本。</p>
    </section>
  <?php endif ?>

  <?php foreach ($rows as $i => $r): ?>
    <?php $i = (int) $i; ?>
    <section class="panel form-panel" data-rel-row>
      <div class="rel-edit-head">
        <h3 class="rel-edit-title"><?= Util::e($r['version'] !== '' ? 'v' . $r['version'] : '新版本') ?></h3>
        <?php if (! empty($r['current'])): ?><span class="rel-flag">当前</span><?php endif ?>
        <span class="right" style="display:flex;align-items:center;gap:12px">
          <label class="check"><input type="checkbox" name="release[<?= $i ?>][current]" value="1"<?= ! empty($r['current']) ? ' checked' : '' ?>> 设为当前版本</label>
          <label class="check"><input type="checkbox" name="release[<?= $i ?>][del]" value="1"> 删除</label>
        </span>
      </div>

      <div class="rel-edit-meta">
        <div class="field">
          <span>版本号</span>
          <input type="text" name="release[<?= $i ?>][version]" value="<?= Util::e($r['version']) ?>" placeholder="1.0.4-beta">
        </div>
        <div class="field">
          <span>渠道</span>
          <select name="release[<?= $i ?>][channel]">
            <?php foreach ($channels as $ck => $cl): ?>
              <option value="<?= Util::e($ck) ?>"<?= $r['channel'] === $ck ? ' selected' : '' ?>><?= Util::e($cl) ?></option>
            <?php endforeach ?>
          </select>
        </div>
        <div class="field">
          <span>发布日期</span>
          <input type="date" name="release[<?= $i ?>][date]" value="<?= Util::e($r['date']) ?>">
        </div>
        <div class="field">
          <span>关联讨论帖 ID <em>可留空</em></span>
          <input type="number" name="release[<?= $i ?>][thread_id]" value="<?= (int) $r['thread_id'] ?>" min="0" placeholder="0">
        </div>
      </div>

      <div class="rel-edit-file">
        <div class="field">
          <span>完整安装包地址</span>
          <input type="url" name="release[<?= $i ?>][zip_url]" value="<?= Util::e($r['zip_url']) ?>" placeholder="https://gitee.com/…/nuctalk-v1.0.4-beta.zip">
        </div>
        <div class="field">
          <span>体积（字节）</span>
          <input type="number" name="release[<?= $i ?>][zip_size]" value="<?= (int) $r['zip_size'] ?>" min="0" step="1" placeholder="0">
        </div>
        <div class="field">
          <span>整包 MD5</span>
          <input type="text" name="release[<?= $i ?>][zip_md5]" value="<?= Util::e($r['zip_md5']) ?>" maxlength="32" placeholder="32 位十六进制">
        </div>
      </div>

      <div class="rel-edit-file">
        <div class="field">
          <span>增量升级包地址 <em>没有就留空</em></span>
          <input type="url" name="release[<?= $i ?>][up_url]" value="<?= Util::e($r['up_url']) ?>" placeholder="有增量包才填，没有就留空">
        </div>
        <div class="field">
          <span>体积（字节）</span>
          <input type="number" name="release[<?= $i ?>][up_size]" value="<?= (int) $r['up_size'] ?>" min="0" step="1" placeholder="0">
        </div>
        <div class="field">
          <span>升级包 MD5</span>
          <input type="text" name="release[<?= $i ?>][up_md5]" value="<?= Util::e($r['up_md5']) ?>" maxlength="32" placeholder="32 位十六进制">
        </div>
      </div>

      <div class="field">
        <span>更新说明 <em>Markdown</em></span>
        <textarea name="release[<?= $i ?>][notes]" rows="7" placeholder="### 新增&#10;- 版块可发帖用户组白名单"><?= Util::e($r['notes']) ?></textarea>
      </div>
    </section>
  <?php endforeach ?>

  <div class="cfoot">
    <div class="muted small">
      <?php if ($current): ?>前台当前显示 <b><?= Util::e('v' . $current['version']) ?></b><?php else: ?>还没有标记当前版本<?php endif ?>
    </div>
    <div class="right">
      <button type="button" class="btn btn-ghost" id="rel-add">新增一条</button>
      <button type="submit" class="btn btn-primary">保存全部</button>
    </div>
  </div>
</form>

<template id="rel-tpl">
  <section class="panel form-panel" data-rel-row>
    <div class="rel-edit-head">
      <h3 class="rel-edit-title">新版本</h3>
      <span class="right" style="display:flex;align-items:center;gap:12px">
        <label class="check"><input type="checkbox" name="release[__i__][current]" value="1"> 设为当前版本</label>
        <label class="check"><input type="checkbox" name="release[__i__][del]" value="1"> 删除</label>
      </span>
    </div>
    <div class="rel-edit-meta">
      <div class="field"><span>版本号</span><input type="text" name="release[__i__][version]" value="" placeholder="1.0.4-beta"></div>
      <div class="field"><span>渠道</span>
        <select name="release[__i__][channel]">
          <?php foreach ($channels as $ck => $cl): ?><option value="<?= Util::e($ck) ?>"><?= Util::e($cl) ?></option><?php endforeach ?>
        </select>
      </div>
      <div class="field"><span>发布日期</span><input type="date" name="release[__i__][date]" value="<?= date('Y-m-d') ?>"></div>
      <div class="field"><span>关联讨论帖 ID <em>可留空</em></span><input type="number" name="release[__i__][thread_id]" value="0" min="0"></div>
    </div>
    <div class="rel-edit-file">
      <div class="field"><span>完整安装包地址</span><input type="url" name="release[__i__][zip_url]" value="" placeholder="https://gitee.com/…"></div>
      <div class="field"><span>体积（字节）</span><input type="number" name="release[__i__][zip_size]" value="0" min="0"></div>
      <div class="field"><span>整包 MD5</span><input type="text" name="release[__i__][zip_md5]" value="" maxlength="32"></div>
    </div>
    <div class="rel-edit-file">
      <div class="field"><span>增量升级包地址 <em>没有就留空</em></span><input type="url" name="release[__i__][up_url]" value="" placeholder="https://gitee.com/…"></div>
      <div class="field"><span>体积（字节）</span><input type="number" name="release[__i__][up_size]" value="0" min="0"></div>
      <div class="field"><span>升级包 MD5</span><input type="text" name="release[__i__][up_md5]" value="" maxlength="32"></div>
    </div>
    <div class="field"><span>更新说明 <em>Markdown</em></span><textarea name="release[__i__][notes]" rows="7"></textarea></div>
  </section>
</template>

<script>
(function () {
  var form = document.getElementById('rel-form');
  var tpl = document.getElementById('rel-tpl');
  var add = document.getElementById('rel-add');
  if (!form || !tpl || !add) return;

  // 新行索引从「现有条数 + 1000」起，避免和已有行的 0..n 撞号；
  // 服务端只按数组顺序读，索引不连续也没关系。
  var seq = 1000;
  add.addEventListener('click', function () {
    var html = tpl.innerHTML.replace(/__i__/g, String(seq++));
    var wrap = document.createElement('div');
    wrap.innerHTML = html;
    var node = wrap.firstElementChild;
    form.insertBefore(node, form.querySelector('.cfoot'));
    var ver = node.querySelector('input[name$="[version]"]');
    if (ver) ver.focus();
    node.scrollIntoView({ block: 'center', behavior: 'smooth' });
  });

  // 改了版本号就把卡片标题跟着改，不然一直写着「新版本」
  form.addEventListener('input', function (ev) {
    var t = ev.target;
    if (!t.name || !/\[version\]$/.test(t.name)) return;
    var row = t.closest('[data-rel-row]');
    var title = row ? row.querySelector('.rel-edit-title') : null;
    if (title) title.textContent = t.value ? 'v' + t.value.replace(/^[vV]/, '') : '新版本';
  });
})();
</script>
