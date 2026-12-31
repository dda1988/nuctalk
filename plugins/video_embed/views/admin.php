<?php
/**
 * 视频嵌入后台视图。
 *
 * @var array $cfg @var array $forums @var array $groups
 */
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\Util;

$catName = [];
foreach ($forums as $f) {
    if ((string) ($f['type'] ?? '') === 'category') $catName[(int) $f['id']] = (string) $f['name'];
}
$forumGroups = [];
foreach ($forums as $f) {
    if ((string) ($f['type'] ?? '') !== 'forum') continue;
    $pid = (int) ($f['parent_id'] ?? 0);
    $forumGroups[$pid][] = $f;
}
$selForums = array_map('intval', (array) ($cfg['forums'] ?? []));
$selGroups = array_map('strval', (array) ($cfg['groups'] ?? []));
$forumsSome = $selForums !== [];
$groupsSome = $selGroups !== [];
?>
<style>
.vea-guide p{margin:0 0 8px}
.vea-guide pre{margin:0 0 10px;padding:9px 12px;background:var(--subtle);border:1px solid var(--soft);
  border-radius:var(--r);font-family:ui-monospace,"SF Mono",Consolas,monospace;font-size:12.5px;overflow:auto}
.vea-guide code{padding:1px 5px;background:var(--subtle);border:1px solid var(--soft);border-radius:2px;
  font-family:ui-monospace,"SF Mono",Consolas,monospace;font-size:11.5px}
.vea-opts{display:flex;flex-direction:column;gap:8px;margin:0 0 12px}
.vea-opt{display:flex;align-items:flex-start;gap:8px;font-size:13px;color:var(--text);cursor:pointer}
.vea-opt input{margin-top:3px}
.vea-opt em{display:block;font-style:normal;color:var(--faint);font-size:11.5px;line-height:1.55;margin-top:1px}
.vea-row{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin:0 0 10px}
.vea-row>label{display:inline-flex;align-items:center;gap:6px;font-size:12.5px;color:var(--text)}
.vea-row input[type=number]{width:84px;height:30px;padding:0 8px;font-size:12.5px;border:1px solid var(--line);
  border-radius:var(--r);background:#fff}
.vea-sep{border-top:1px solid var(--soft);margin:14px 0}
.vea-sub{font-size:13px;font-weight:600;color:var(--text);margin:0 0 8px}
.vea-scope{border:1px solid var(--soft);border-radius:var(--r);padding:10px 12px;margin-bottom:12px;background:var(--alt)}
.vea-scope .vea-radio{display:flex;gap:18px;flex-wrap:wrap;margin-bottom:8px}
.vea-scope .vea-radio label{display:inline-flex;align-items:center;gap:5px;font-size:12.5px;color:var(--text);cursor:pointer}
.vea-scope:has(input[value="all"]:checked) .vea-list{display:none}
.vea-list{border-top:1px dashed var(--soft);padding-top:8px}
.vea-fgroup{display:flex;align-items:flex-start;gap:8px;margin-bottom:6px}
.vea-fcat{flex:0 0 68px;font-size:11.5px;color:var(--faint);padding-top:5px}
.vea-chips{display:flex;flex-wrap:wrap;gap:5px;min-width:0}
.vea-chip{display:inline-flex;align-items:center;gap:5px;font-size:12px;line-height:1;padding:5px 8px;
  border:1px solid var(--line);border-radius:4px;background:#fff;color:var(--muted);cursor:pointer}
.vea-chip:hover{border-color:var(--brand)}
.vea-chip:has(input:checked){border-color:var(--brand);background:var(--brand-l);color:var(--brand-d);font-weight:600}
.vea-chip input{margin:0}
.vea-tip{color:var(--faint);font-size:11.5px;line-height:1.65;margin:0 0 10px}
</style>

<div class="page-head">
  <h1>视频嵌入</h1>
  <p class="muted">
    会员在帖子里单独一行贴上 B 站视频链接，发布后自动显示为封面卡片，访客点击才加载 B 站官方播放器在帖内播放。
    正文库只存链接本身：停用插件后旧帖自动退回普通链接，不坏内容。
  </p>
</div>

<section class="panel form-panel">
  <div class="panel-head"><h2>怎么发</h2><span class="faint small">会员不用记语法</span></div>
  <div class="vea-guide">
    <p>把链接单独放一行（前后各空一行更稳妥）：</p>
    <pre>https://www.bilibili.com/video/BV1GJ411x7h7</pre>
    <p class="hint">
      支持 <code>www.bilibili.com/video/BV…</code>、<code>av…</code> 号、<code>m.bilibili.com</code>、
      <code>?p=2</code> 分 P、<code>?t=1m30s</code> 时间点，以及 <code>b23.tv/…</code> 短链；链接夹在句子里、或写在引用块里仍是普通链接。
      发帖与回复页面的正文下方也有「插入 B 站视频」面板，填链接点「插入」即可。
    </p>
  </div>
</section>

<form method="post" action="index.php?r=admin.plugin&amp;slug=video_embed">
  <?= Util::csrfField() ?>

  <section class="panel form-panel">
    <div class="panel-head"><h2>基本设置</h2><span class="faint small">改动即时生效</span></div>

    <div class="vea-opts">
      <label class="vea-opt">
        <input type="checkbox" name="cover" value="1" <?= $cfg['cover'] ? 'checked' : '' ?>>
        <span>服务端抓取封面与标题
          <em>关掉后不访问 api.bilibili.com 与封面 CDN，只显示深色轻量卡片（适合服务器不能出网的站点）。
            首次遇到新视频会有一次短暂抓取（最长约 4 秒），之后走本地缓存（成功 7 天、失败 6 小时）；抓取失败会自动退回轻量卡片，不影响访问。</em>
        </span>
      </label>
      <label class="vea-opt">
        <input type="checkbox" name="danmaku" value="1" <?= $cfg['danmaku'] ? 'checked' : '' ?>>
        <span>播放器显示弹幕
          <em>关闭后播放器默认不显示弹幕，观众仍可在播放器里手动打开。</em>
        </span>
      </label>
      <label class="vea-opt">
        <input type="checkbox" name="show_link" value="1" <?= $cfg['show_link'] ? 'checked' : '' ?>>
        <span>卡片右上角显示「去 B 站看 ↗」
          <em>播放器加载失败、视频禁止外链或地区受限时，观众仍可一键跳到 B 站观看。</em>
        </span>
      </label>
    </div>

    <div class="vea-row">
      <label>每帖最多嵌入
        <input type="number" name="max_per_post" min="1" max="20" value="<?= (int) $cfg['max_per_post'] ?>"> 个
      </label>
      <span class="faint small">1–20，默认 5；超出的链接退成普通外链</span>
    </div>
    <p class="vea-tip">
      访客打开帖子时不会请求 B 站：卡片封面由本站转存并输出，只有点了播放才在该位置创建播放器 iframe（固定 player.bilibili.com，带 no-referrer 与 sandbox）。
      不想让某版块或某类账号发视频，在下面收紧范围即可。
    </p>
  </section>

  <section class="panel form-panel">
    <div class="panel-head"><h2>适用范围</h2><span class="faint small">按版块与作者用户组双重过滤</span></div>

    <div class="vea-sub">适用版块</div>
    <div class="vea-scope">
      <div class="vea-radio">
        <label><input type="radio" name="forum_scope" value="all" <?= $forumsSome ? '' : 'checked' ?>> 全部版块</label>
        <label><input type="radio" name="forum_scope" value="some" <?= $forumsSome ? 'checked' : '' ?>> 仅限指定版块</label>
      </div>
      <div class="vea-list">
        <?php if (! $forumGroups): ?>
          <p class="hint">还没有版块，先去「版块管理」建一个。</p>
        <?php else: ?>
          <?php foreach ($forumGroups as $pid => $list): ?>
            <div class="vea-fgroup">
              <span class="vea-fcat"><?= Util::e($catName[$pid] ?? '未分组') ?></span>
              <div class="vea-chips">
                <?php foreach ($list as $f): $fid = (int) $f['id']; ?>
                  <label class="vea-chip">
                    <input type="checkbox" name="forums[]" value="<?= $fid ?>" <?= in_array($fid, $selForums, true) ? 'checked' : '' ?>>
                    <?= Util::e((string) $f['name']) ?>
                  </label>
                <?php endforeach ?>
              </div>
            </div>
          <?php endforeach ?>
        <?php endif ?>
      </div>
    </div>

    <div class="vea-sub">适用作者用户组</div>
    <div class="vea-scope">
      <div class="vea-radio">
        <label><input type="radio" name="group_scope" value="all" <?= $groupsSome ? '' : 'checked' ?>> 全部用户组</label>
        <label><input type="radio" name="group_scope" value="some" <?= $groupsSome ? 'checked' : '' ?>> 仅限指定用户组</label>
      </div>
      <div class="vea-list">
        <div class="vea-chips">
          <?php foreach ($groups as $g): $slug = (string) ($g['slug'] ?? ''); if ($slug === '') continue; ?>
            <label class="vea-chip">
              <input type="checkbox" name="groups[]" value="<?= Util::e($slug) ?>" <?= in_array($slug, $selGroups, true) ? 'checked' : '' ?>>
              <?= Util::e((string) ($g['name'] ?? $slug)) ?>
            </label>
          <?php endforeach ?>
        </div>
      </div>
    </div>
    <p class="vea-tip">
      版块按「帖子所在版块」判断，用户组按「发帖作者所属组」判断。只影响播放器的显示：
      不在范围内或超过每帖上限的链接仍会保留为普通文字/外链，内容不会丢；停用插件后所有历史帖自动退回普通链接。
    </p>

    <div class="form-actions"><button class="btn btn-primary">保存设置</button></div>
  </section>
</form>
