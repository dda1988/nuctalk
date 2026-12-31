<?php
/**
 * 视频嵌入 —— 正文替换、封面卡片输出、全站样式与交互脚本。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\Plugin;
use Core\Util;

/** 轻量兜底：把裸链接变成可点外链段落（不合法时调用方会原样返回） */
function ve_plain_link(string $url): string
{
    $safe = Util::e($url);
    return '<p><a href="' . $safe . '" target="_blank" rel="noopener noreferrer nofollow">' . $safe . '</a></p>';
}

/** 封面卡片：点一下才把 <iframe> 换进来（无 JS 时整卡是去 B 站的原链接） */
function ve_render_card(array $v, array $cfg): string
{
    $meta = ve_fetch_meta($v, $cfg);
    $page = max(1, (int) ($v['page'] ?? 1));
    $cid = 0;
    $total = 0;

    if ($meta) {
        if (! empty($meta['bvid']) && preg_match('/^BV[0-9A-Za-z]{10}$/', (string) $meta['bvid'])) {
            $v['bvid'] = (string) $meta['bvid'];
        }
        if (! empty($meta['aid'])) $v['aid'] = (int) $meta['aid'];
        $cids = is_array($meta['cids'] ?? null) ? $meta['cids'] : [];
        $total = count($cids);
        if ($cids) {
            if (isset($cids['p' . $page])) {
                $cid = (int) $cids['p' . $page];
            } elseif (isset($cids['p1'])) {
                $page = 1;
                $cid = (int) $cids['p1'];
            } else {
                $page = 1;
                $cid = (int) reset($cids);
            }
            $v['page'] = $page;
        }
    }
    $v['cid'] = $cid;

    $embed = ve_embed_url($v, $cfg);
    $watch = ve_watch_url($v);
    $title = $meta ? trim((string) ($meta['title'] ?? '')) : '';
    $owner = $meta ? trim((string) ($meta['owner'] ?? '')) : '';
    $dur = $meta ? (int) ($meta['duration'] ?? 0) : 0;
    $coverKey = $meta ? (string) ($meta['cover'] ?? '') : '';
    $coverUrl = $coverKey !== '' ? Plugin::assetUrl('video_embed', $coverKey) : '';
    $hasCover = $coverUrl !== '';

    $displayTitle = $title !== '' ? $title : '点击播放 B 站视频';
    $sub = [];
    if ($meta) {
        if ($owner !== '') $sub[] = $owner;
        if ($dur > 0) $sub[] = ve_fmt_duration($dur);
        if ($total > 1) $sub[] = '共 ' . $total . ' P' . ($page > 1 ? ' · 第 ' . $page . ' P' : '');
        if ($v['bvid'] !== '') $sub[] = (string) $v['bvid'];
    } else {
        $sub[] = $v['bvid'] !== '' ? (string) $v['bvid'] : ('av' . (int) ($v['aid'] ?? 0));
        if ($page > 1) $sub[] = '第 ' . $page . ' P';
    }

    $chip = '<svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="1.8"'
        . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<rect x="3" y="5" width="18" height="14" rx="3"/>'
        . '<path d="M10 9.5v5l4.5-2.5z" fill="currentColor" stroke="none"/></svg>';
    $play = '<svg viewBox="0 0 24 24" width="26" height="26" aria-hidden="true">'
        . '<path d="M8 5.2v13.6L19 12z" fill="currentColor"/></svg>';

    $h = '<div class="ve' . ($hasCover ? '' : ' ve-plain') . '" data-ve data-embed="' . Util::e($embed) . '"'
        . ' data-title="' . Util::e($displayTitle) . '">';
    $h .= '<a class="ve-facade" href="' . Util::e($watch) . '" target="_blank" rel="noopener noreferrer nofollow"'
        . ' data-ve-play aria-label="播放 B 站视频：' . Util::e($displayTitle) . '">';
    if ($hasCover) {
        $h .= '<img class="ve-cover" src="' . Util::e($coverUrl) . '" alt="" width="672" height="378"'
            . ' loading="lazy" decoding="async" referrerpolicy="no-referrer">';
    }
    $h .= '<span class="ve-chip">' . $chip . 'B 站视频</span>';
    $h .= '<span class="ve-play">' . $play . '</span>';
    $h .= '<span class="ve-info"><span class="ve-title">' . Util::e($displayTitle) . '</span>';
    if ($sub) {
        $h .= '<span class="ve-meta">' . Util::e(implode(' · ', $sub)) . '</span>';
    }
    $h .= '</span></a>';
    if (! empty($cfg['show_link'])) {
        $h .= '<a class="ve-out" href="' . Util::e($watch) . '" target="_blank" rel="noopener noreferrer nofollow">去 B 站看 ↗</a>';
    }
    $h .= '</div>';
    return $h;
}

/**
 * 楼层正文钩子：把独占一段的 B 站链接换成封面卡片。
 *
 * 引用块里的链接不动（避免引用回复里再冒出一个播放器）；超出每帖上限或短链解析失败时
 * 退成普通外链，内容不会丢。
 */
function ve_render_body(string $html, array $post): string
{
    if ($html === '' || (stripos($html, 'bilibili.com') === false && stripos($html, 'b23.tv') === false)) {
        return $html;
    }
    $cfg = ve_cfg();
    $forumId = ve_payload_forum($post);
    if (! ve_can_embed($forumId, ve_author_group_slugs($post), $cfg)) return $html;

    // 引用块整体占位，稍后原样还原
    $quotes = [];
    $masked = preg_replace_callback('~<blockquote\b[^>]*>.*?</blockquote>~is', static function ($m) use (&$quotes) {
        $key = "\x01VEBQ" . count($quotes) . "\x01";
        $quotes[$key] = $m[0];
        return $key;
    }, $html);
    if ($masked !== null) $html = $masked;

    $count = 0;
    $limit = (int) $cfg['max_per_post'];
    $out = preg_replace_callback(
        '~<p>\s*(?:<br\s*/?>\s*)*((?:https?://|(?:www\.|m\.)?(?:bilibili\.com|b23\.tv)/)[^<\s]+)\s*</p>~i',
        static function ($m) use (&$count, $limit, $cfg) {
            $text = html_entity_decode((string) $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $clean = ve_clean_url($text);
            $v = ve_parse_url($clean);
            if (! $v) return $m[0];
            if ($v['kind'] === 'short') {
                $resolved = ve_fetch_short($v);
                if (! $resolved) return ve_plain_link($clean);
                $v = $resolved;
            }
            if ($count >= $limit) return ve_plain_link($clean);
            $count++;
            return ve_render_card($v, $cfg);
        },
        $html
    );
    if ($out !== null) $html = $out;
    if ($quotes) $html = strtr($html, $quotes);
    return $html;
}

/** 全站前台样式 + 交互脚本（点封面才加载播放器；编辑器里的「插入 B 站视频」） */
function ve_frontend_assets(): string
{
    $css = <<<'CSS'
<style id="ve-style">
.ve{position:relative;width:100%;max-width:720px;aspect-ratio:16/9;margin:10px 0 12px;border-radius:6px;
  overflow:hidden;border:1px solid rgba(15,23,42,.2);background:#161b26;line-height:1.4;text-align:left}
.ve.is-playing{background:#000}
.markdown-body .ve a.ve-facade,.ve a.ve-facade{position:absolute;inset:0;display:block;color:#fff;
  text-decoration:none;cursor:pointer}
.markdown-body .ve a.ve-facade:hover,.ve a.ve-facade:hover{text-decoration:none;color:#fff}
.markdown-body .ve img.ve-cover,.ve img.ve-cover{position:absolute;inset:0;width:100%;height:100%;
  max-width:none;object-fit:cover;border-radius:0;cursor:pointer;display:block}
.ve .ve-chip{position:absolute;top:10px;left:10px;z-index:1;display:inline-flex;align-items:center;gap:5px;
  padding:3px 8px;border-radius:3px;background:rgba(12,16,24,.72);color:#fff;font-size:12px;
  line-height:1.35;letter-spacing:.2px}
.markdown-body .ve a.ve-out,.ve a.ve-out{position:absolute;top:10px;right:10px;z-index:2;padding:3px 8px;
  border-radius:3px;background:rgba(12,16,24,.72);color:#fff;font-size:12px;line-height:1.35;
  text-decoration:none;border:1px solid rgba(255,255,255,.28)}
.markdown-body .ve a.ve-out:hover,.ve a.ve-out:hover{background:var(--brand,#4F72A8);border-color:var(--brand,#4F72A8);
  color:#fff;text-decoration:none}
.ve .ve-play{position:absolute;left:50%;top:50%;width:54px;height:54px;margin:-27px 0 0 -27px;border-radius:50%;
  background:rgba(12,16,24,.62);border:1.5px solid rgba(255,255,255,.88);display:flex;align-items:center;
  justify-content:center;color:#fff;transition:background .15s,border-color .15s;z-index:1}
.ve .ve-facade:hover .ve-play{background:var(--brand,#4F72A8);border-color:#fff}
.ve .ve-info{position:absolute;left:0;right:0;bottom:0;z-index:1;padding:8px 12px 10px;
  background:rgba(12,16,24,.78);color:#fff;display:flex;flex-direction:column;gap:2px;min-width:0}
.ve .ve-title{font-size:15px;font-weight:600;line-height:1.4;color:#fff;overflow:hidden;display:-webkit-box;
  -webkit-line-clamp:2;-webkit-box-orient:vertical;word-break:break-word}
.ve .ve-meta{font-size:12px;line-height:1.45;color:rgba(255,255,255,.78);overflow:hidden;
  text-overflow:ellipsis;white-space:nowrap}
.ve.ve-plain{background:#1c2636}
.ve.ve-plain a.ve-facade{display:flex;flex-direction:column;align-items:center;justify-content:center;
  padding:16px 16px 12px;text-align:center}
.ve.ve-plain .ve-play{position:static;margin:0 0 10px;flex:0 0 auto}
.ve.ve-plain .ve-info{position:static;padding:0;background:transparent;align-items:center;max-width:94%}
.ve.ve-plain .ve-title{font-size:16px}
.ve.ve-plain .ve-meta{max-width:100%}
.ve .ve-frame{position:absolute;inset:0;width:100%;height:100%;border:0;display:block;background:#000}
.ve.is-playing a.ve-facade,.ve.is-playing a.ve-out,
.markdown-body .ve.is-playing a.ve-facade,.markdown-body .ve.is-playing a.ve-out{display:none}
@media(max-width:640px){
  .ve{border-radius:5px;margin:8px 0 10px}
  .ve .ve-play{width:46px;height:46px;margin:-23px 0 0 -23px}
  .ve .ve-play svg{width:22px;height:22px}
  .ve .ve-chip,.ve .ve-out{top:8px;font-size:11px;padding:2px 6px}
  .ve .ve-chip{left:8px}
  .ve .ve-out{right:8px}
  .ve .ve-info{padding:7px 10px 8px}
  .ve .ve-title{font-size:13.5px}
  .ve .ve-meta{font-size:11px}
  .ve.ve-plain .ve-info{padding:0}
  .ve.ve-plain .ve-title{font-size:14.5px}
}
/* 编辑器下方：插入 B 站视频（样式对齐货币插件的「付费可见内容」区块） */
.ve-ins{margin:10px 0 2px;border:1px solid var(--soft);border-radius:6px;background:#FBFCFE}
.ve-ins > summary{padding:10px 12px;cursor:pointer;font-size:13px;color:var(--text);list-style:none;
  display:flex;align-items:center;gap:6px;flex-wrap:wrap;background:var(--brand-l);border-radius:5px 5px 0 0}
.ve-ins:not([open]) > summary{border-radius:5px}
.ve-ins > summary::-webkit-details-marker{display:none}
.ve-ins > summary:hover{color:var(--brand)}
.ve-ins > summary::after{content:'展开';margin-left:auto;color:var(--brand);font-size:11.5px}
.ve-ins[open] > summary::after{content:'收起'}
.ve-ins[open] > summary{border-bottom:1px solid var(--soft)}
.ve-ins .ve-ins-ico{display:inline-flex;vertical-align:-2px;color:var(--brand)}
.ve-ins .ve-ins-sub{color:var(--faint);font-weight:400;font-size:11.5px}
.ve-ins-body{padding:12px}
.ve-ins-row{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.ve-ins-row input{flex:1;min-width:200px;height:32px;padding:0 9px;font-size:12.5px;border:1px solid var(--line);
  border-radius:var(--r);background:#fff}
.ve-ins-tip{color:var(--faint);font-size:11.5px;line-height:1.6;margin:8px 0 0}
.ve-ins-msg{font-size:11.5px;color:var(--ok);margin-left:2px}
.ve-ins-msg.err{color:var(--danger)}
</style>
CSS;

    $js = <<<'JS'
<script id="ve-script">
(function () {
  'use strict';
  var doc = document;
  function closest(el, sel) {
    while (el && el.nodeType === 1) {
      if (el.matches ? el.matches(sel) : (el.msMatchesSelector && el.msMatchesSelector(sel))) return el;
      el = el.parentNode;
    }
    return null;
  }
  function play(box) {
    if (!box || box.classList.contains('is-playing')) return;
    var src = box.getAttribute('data-embed') || '';
    if (src.indexOf('https://player.bilibili.com/player.html?') !== 0) return;
    var ifr = doc.createElement('iframe');
    ifr.className = 've-frame';
    ifr.src = src;
    ifr.setAttribute('allowfullscreen', '');
    ifr.setAttribute('allow', 'autoplay; fullscreen; picture-in-picture');
    ifr.setAttribute('referrerpolicy', 'no-referrer');
    ifr.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation allow-popups allow-popups-to-escape-sandbox');
    ifr.setAttribute('frameborder', '0');
    ifr.setAttribute('scrolling', 'no');
    ifr.setAttribute('title', box.getAttribute('data-title') || 'Bilibili 视频');
    box.classList.add('is-playing');
    box.appendChild(ifr);
  }
  function insertVideo(btn) {
    var panel = closest(btn, '[data-ve-ins]');
    if (!panel) return;
    var inp = panel.querySelector('[data-ve-url]');
    var msg = panel.querySelector('[data-ve-msg]');
    var url = inp ? String(inp.value || '').trim() : '';
    var ok = /^https?:\/\/(?:(?:www|m)\.)?bilibili\.com\/video\/(?:BV[0-9A-Za-z]{10}|av\d+)/i.test(url)
      || /^https?:\/\/b23\.tv\/[0-9A-Za-z]{4,24}/i.test(url);
    if (!ok) {
      if (msg) { msg.className = 've-ins-msg err'; msg.textContent = '请填 B 站视频链接（bilibili.com/video/BV… 或 b23.tv/…）'; }
      if (inp) inp.focus();
      return;
    }
    if (msg) { msg.className = 've-ins-msg'; msg.textContent = ''; }
    var root = closest(panel, '.editor');
    if (!root) return;
    var rich = root.querySelector('[data-rich]');
    var srcBox = root.querySelector('[data-src]');
    if (root.classList.contains('is-source') && srcBox) {
      var s = srcBox.selectionStart, e = srcBox.selectionEnd;
      if (typeof s !== 'number') { s = srcBox.value.length; e = s; }
      var before = srcBox.value.slice(0, s), after = srcBox.value.slice(e);
      var lead = (before === '' || /\n\n$/.test(before)) ? '' : (/\n$/.test(before) ? '\n' : '\n\n');
      srcBox.value = before + lead + url + '\n\n' + after.replace(/^\n+/, '');
      var pos = (before + lead + url).length;
      srcBox.selectionStart = srcBox.selectionEnd = pos;
      try { srcBox.focus(); } catch (e2) {}
      srcBox.dispatchEvent(new Event('input', { bubbles: true }));
      if (msg) msg.textContent = '已插入到源码光标处';
    } else if (rich) {
      var p = doc.createElement('p');
      p.textContent = url;
      var last = rich.lastElementChild;
      if (last && last.nodeName === 'P' && !(last.textContent || '').trim() && !last.querySelector('img,table,hr')) {
        last.parentNode.replaceChild(p, last);
      } else {
        rich.appendChild(p);
      }
      var tail = doc.createElement('p');
      tail.innerHTML = '<br>';
      rich.appendChild(tail);
      try {
        rich.focus();
        var r = doc.createRange();
        r.setStart(tail, 0);
        r.collapse(true);
        var sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(r);
      } catch (e3) {}
      rich.dispatchEvent(new Event('input', { bubbles: true }));
      if (msg) msg.textContent = '已插入到正文末尾（单独一行的链接发布后自动变成播放器）';
    }
    if (inp) inp.value = '';
  }
  // 捕获阶段：抢在图片灯箱（.markdown-body img）之前处理封面点击
  doc.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!t || t.nodeType !== 1) return;
    var ins = closest(t, '[data-ve-insert]');
    if (ins) {
      ev.preventDefault();
      ev.stopPropagation();
      insertVideo(ins);
      return;
    }
    var facade = closest(t, 'a[data-ve-play]');
    if (!facade) return;
    if (ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey || (typeof ev.button === 'number' && ev.button !== 0)) return;
    var box = closest(facade, '[data-ve]');
    if (!box) return;
    ev.preventDefault();
    ev.stopPropagation();
    play(box);
  }, true);
  doc.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter' && ev.key !== ' ') return;
    var t = ev.target;
    if (!t || t.nodeType !== 1) return;
    var inp = closest(t, '[data-ve-url]');
    if (inp) {
      ev.preventDefault();
      var btn = closest(inp, '[data-ve-ins]');
      if (btn) insertVideo(btn.querySelector('[data-ve-insert]'));
    }
  });
})();
</script>
JS;

    return $css . "\n" . $js;
}
