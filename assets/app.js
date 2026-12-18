/* 叙核 NucTalk — 前端交互（零依赖）
   1. Toast 提示
   2. 所见即所得编辑器：富文本编辑 → 提交时还原 Markdown
   3. 图片/附件上传（按钮、粘贴、拖拽）、草稿、验证码刷新
*/
(function () {
  'use strict';

  var doc = document;

  /* ---------------------------------------------------------------- Toast */
  function host() {
    var h = doc.querySelector('.toast-host');
    if (!h) {
      h = doc.createElement('div');
      h.className = 'toast-host';
      h.setAttribute('role', 'status');
      h.setAttribute('aria-live', 'polite');
      doc.body.appendChild(h);
    }
    return h;
  }

  var ICON = { ok: '✓', err: '!', warn: '!', info: 'i' };

  function toast(msg, type, ms) {
    if (!msg) return;
    type = type || 'ok';
    var el = doc.createElement('div');
    el.className = 'toast ' + type;
    var i = doc.createElement('span');
    i.className = 'ti';
    i.textContent = ICON[type] || 'i';
    var t = doc.createElement('span');
    t.className = 'tm';
    t.textContent = msg;
    var x = doc.createElement('button');
    x.className = 'tx';
    x.type = 'button';
    x.setAttribute('aria-label', '关闭');
    x.textContent = '×';
    el.appendChild(i);
    el.appendChild(t);
    el.appendChild(x);
    var closed = false;
    function close() {
      if (closed) return;
      closed = true;
      el.classList.add('out');
      setTimeout(function () { if (el.parentNode) el.parentNode.removeChild(el); }, 200);
    }
    x.addEventListener('click', close);
    host().appendChild(el);
    setTimeout(close, ms || (type === 'err' ? 6000 : 3200));
  }
  window.NucToast = toast;

  var flashEl = doc.getElementById('flash-data');
  if (flashEl) {
    var payload = flashEl.getAttribute('data-flash');
    var kind = flashEl.getAttribute('data-type') || 'ok';
    if (payload) toast(payload, kind);
  }

  function csrf() {
    var el = doc.querySelector('input[name="_csrf"]');
    return el ? el.value : '';
  }

  /* ------------------------------------------------ 富文本 → Markdown
     规则：块级元素之间空一行；行内元素拼进同一段；空块（用户按了回车）
     不产出内容——Markdown 用空行分段，多一个空块没有意义。 */
  var BLOCK = /^(P|DIV|H1|H2|H3|H4|H5|H6|UL|OL|LI|BLOCKQUOTE|PRE|HR|TABLE|FIGURE)$/;

  function isBlock(n) {
    if (!n || n.nodeType !== 1) return false;
    if (BLOCK.test(n.nodeName)) return true;
    return n.classList && n.classList.contains('code-block');
  }

  function escText(s) {
    // 只转义会破坏 Markdown 结构的最小集合，中文标点保持原样。
    // 竖线必须在内：表格按 | 分割，字面 | 写成 \| 后由服务端还原成普通字符。
    // 连续两个等号（==高亮== 语法）也转义，单个 = 不动，日常写算式不会多出反斜杠。
    return s.replace(/([\\`*_~\[\]|])/g, '\\$1')
      .replace(/={2,}/g, function (m) { return new Array(m.length + 1).join('\\='); })
      // 付费段的 [pay=N] / [/pay] 标记保留原样（由货币插件在保存时识别并归位）
      .replace(/\\\[(?:\/?pay(?:=\d{1,6})?)\\\]/gi, function (m) { return m.replace(/\\/g, ''); });
  }

  /* 语义色（9 个固定色名，与 Core\Markdown 的 [c=key] 对应） */
  var COLOR_KEYS = ['red', 'orange', 'amber', 'green', 'teal', 'blue', 'purple', 'pink', 'gray'];
  var COLOR_HEX = {
    red: '#dc2626', orange: '#c2410c', amber: '#b45309', green: '#15803d',
    teal: '#0f766e', blue: '#1d4ed8', purple: '#6d28d9', pink: '#be185d', gray: '#475569'
  };
  var HILITE_HEX = '#fef08a';
  function colorKeyFromCss(v) {
    v = String(v || '').trim().toLowerCase();
    if (!v) return '';
    if (v.charAt(0) === '#') {
      if (v.length === 4) v = '#' + v.charAt(1) + v.charAt(1) + v.charAt(2) + v.charAt(2) + v.charAt(3) + v.charAt(3);
      if (v.length === 9) v = v.slice(0, 7); // #rrggbbaa → 取 rgb
      for (var k in COLOR_HEX) if (COLOR_HEX[k].toLowerCase() === v) return k;
      return '';
    }
    var m = /^rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/.exec(v);
    if (!m) return '';
    var hex = '#';
    for (var i = 1; i <= 3; i++) {
      var p = parseInt(m[i], 10).toString(16);
      hex += p.length < 2 ? '0' + p : p;
    }
    for (var k2 in COLOR_HEX) if (COLOR_HEX[k2].toLowerCase() === hex) return k2;
    return '';
  }
  function isHiliteCss(v) {
    v = String(v || '').trim().toLowerCase();
    if (!v) return false;
    if (v.charAt(0) === '#') {
      if (v.length === 4) v = '#' + v.charAt(1) + v.charAt(1) + v.charAt(2) + v.charAt(2) + v.charAt(3) + v.charAt(3);
      return v.slice(0, 7) === HILITE_HEX;
    }
    var m = /^rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/.exec(v);
    return !!m && (+m[1]) === 254 && (+m[2]) === 240 && (+m[3]) === 138;
  }

  function escHtml(s) {
    return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  }

  function indentLines(text, prefix, skipFirst) {
    return text.split('\n').map(function (l, i) {
      if (i === 0 && skipFirst) return l;
      return l === '' ? l : prefix + l;
    }).join('\n');
  }

  /**
   * 行内「元素自身」的序列化：把标签和属性变成 Markdown 标记。
   *
   * 必须单独抽出来：contenteditable 里用户直接打的字是**顶层文本节点 + 顶层 <b>/<img>**，
   * 并不会被 <p> 包住（Chrome 只在回车时生成 <div>）。之前 childrenMd 对顶层元素调用的是
   * inline(n)，而 inline() 只遍历子节点 —— 于是 <b>粗体</b> 只剩「粗体」丢了 **，
   * <img> 子节点为空直接输出空串，图片和附件因此在发布后全部消失。
   */
  /**
   * 用 Markdown 标记包裹一段行内内容。
   *
   * 必须按行拆开包：contenteditable 里按住 Shift+Enter 会在 <i>/<b> 内部留下 <br>，
   * 序列化成 "*第一行\n第二行*" 后，Markdown 的斜体规则 `[^*\n]+` 碰到换行就断了，
   * 页面上于是原样显示「*内容*」——这就是用户反馈的「偶尔加斜体出现星号」。
   * 拆成 "*第一行*\n*第二行*" 每行都能独立匹配；空白行保持原样。
   */
  function wrapMd(marker, inner) {
    if (!inner || !inner.trim()) return inner || '';
    var end = marker === '[u]' ? '[/u]' : marker;
    return inner.split('\n').map(function (line) {
      if (line.trim() === '') return line;
      return marker + line + end;
    }).join('\n');
  }

  function inlineEl(n) {
    var tag = n.nodeName;
    // 兜底：隐藏块万一处在行内位置（旧数据/粘贴进来的结构），也按块序列化，
    // 不能让它落到最后的 inline() 里变成普通文字。
    if (n.hasAttribute && n.hasAttribute('data-md-hide')) {
      var hb = childrenMd(n);
      return hb ? '[hide]\n' + hb + '\n[/hide]' : '';
    }
    if (tag === 'SCRIPT' || tag === 'STYLE' || tag === 'BUTTON' || tag === 'INPUT') return '';
    if (tag === 'BR') return '\n';
    if (tag === 'B' || tag === 'STRONG') return wrapMd('**', inline(n));
    if (tag === 'I' || tag === 'EM') return wrapMd('*', inline(n));
    if (tag === 'S' || tag === 'STRIKE' || tag === 'DEL') return wrapMd('~~', inline(n));
    // 下划线在 Markdown 里没有原生语法，走自研的 [u] 子集（Core\Markdown 会还原成 <u>）
    if (tag === 'U') return wrapMd('[u]', inline(n));
    if (tag === 'CODE') { return '`' + (n.textContent || '') + '`'; }
    // 高亮：==文字==
    if (tag === 'MARK' && n.classList && n.classList.contains('hl')) {
      var mk = inline(n);
      return mk.trim() ? '==' + mk + '==' : mk;
    }
    if (tag === 'IMG') {
      // 表情图（Fluent SVG）→ :shortcode:；普通图片保留 src（站内附件是 attachment.download&id=..）
      var emojiCode = n.getAttribute && n.getAttribute('data-emoji');
      if (emojiCode) return ':' + emojiCode + ':';
      var alt = (n.getAttribute('alt') || '').replace(/[\[\]]/g, '');
      var md = '![' + alt + '](' + (n.getAttribute('src') || '') + ')';
      // 对齐/宽度：渲染层写成 data-*，这里还原成 ![alt](url){align=center width=60}
      var iAlign = (n.getAttribute('data-align') || '').toLowerCase();
      var iWidth = parseInt(n.getAttribute('data-width') || '', 10);
      var iAttrs = [];
      if (iAlign === 'center' || iAlign === 'right') iAttrs.push('align=' + iAlign);
      if (iWidth >= 10 && iWidth < 100) iAttrs.push('width=' + iWidth);
      if (iAttrs.length) md += '{' + iAttrs.join(' ') + '}';
      return md;
    }
    if (tag === 'A') {
      var href = n.getAttribute('href') || '';
      var txt = inline(n).trim() || href;
      if (!href) return txt;
      return '[' + txt + '](' + href + ')';
    }
    if (tag === 'SPAN') {
      if (n.classList && n.classList.contains('img-fail')) {
        // 外链图抓取失败但保留了原地址：仍然写成标准图片 Markdown，避免正文丢图
        var fSrc = n.getAttribute('data-src') || '';
        if (fSrc) return '![' + (n.getAttribute('data-alt') || '').replace(/[\[\]]/g, '') + '](' + fSrc + ')';
        return (n.textContent || '').replace(/^🖼\s*/, '');
      }
      // 上传中占位不进 Markdown；外链抓取等待中的占位若用户直接提交，退回保留外链地址，别把图弄丢
      if (n.classList && n.classList.contains('up-wrap')) return '';
      if (n.classList && n.classList.contains('ext-wait')) {
        var wSrc = n.getAttribute('data-src') || '';
        if (wSrc) return '![' + (n.getAttribute('data-alt') || '').replace(/[\[\]]/g, '') + '](' + wSrc + ')';
        return '';
      }
      // 语义色：[c=key]…[/c]
      if (n.classList) {
        for (var ck = 0; ck < COLOR_KEYS.length; ck++) {
          if (n.classList.contains('tc-' + COLOR_KEYS[ck])) {
            var cInner = inline(n);
            return cInner ? '[c=' + COLOR_KEYS[ck] + ']' + cInner + '[/c]' : '';
          }
        }
      }
    }
    // 颜色 / 字号：工具栏生成的是 <font color|size>，回填渲染出来的则是 <span style>
    if (tag === 'FONT' || (tag === 'SPAN' && n.getAttribute('style'))) {
      var styled = styleMd(n);
      if (styled !== null) return styled;
    }
    return inline(n);
  }

  /** 行内序列化：一个元素内部的所有子节点 */
  function inline(node) {
    var out = '';
    Array.prototype.forEach.call(node.childNodes, function (n) {
      if (n.nodeType === 3) { out += escText((n.nodeValue || '').replace(/\u00a0/g, ' ')); return; }
      if (n.nodeType !== 1) return;
      out += inlineEl(n);
    });
    return out;
  }

  /* 颜色与字号在 Markdown 里没有原生语法，统一用 [color=#hex]、[size=px] 标记，
     由 Core\Markdown 还原成 <span style>。这样「所见即所得」和「存下来还是 Markdown」
     两件事都不冲突。 */
  var FONT_IDX_PX = { '1': 13, '2': 15, '3': 16, '4': 19, '5': 24, '6': 32, '7': 40 };
  var PX_FONT_IDX = { '13': '1', '15': '2', '16': '3', '19': '4', '24': '5', '32': '6', '40': '7' };

  /** rgb()/rgba() → #rrggbb；已经是十六进制就原样返回 */
  function toHex(v) {
    v = (v || '').trim();
    if (/^#[0-9a-f]{3,8}$/i.test(v)) return v.toLowerCase();
    var m = /^rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/i.exec(v);
    if (!m) return '';
    var hex = '#';
    for (var i = 1; i <= 3; i++) {
      var p = parseInt(m[i], 10).toString(16);
      hex += p.length < 2 ? '0' + p : p;
    }
    return hex;
  }

  function styleMd(n) {
    var inner = inline(n);
    if (!inner) return null;
    var color = '';
    var semantic = '';
    var size = 0;
    var hl = false;
    if (n.nodeName === 'FONT') {
      color = toHex(n.getAttribute('color') || '');
      var sz = n.getAttribute('size');
      if (sz && FONT_IDX_PX[sz]) size = FONT_IDX_PX[sz];
    }
    if (!color && n.style && n.style.color) color = toHex(n.style.color);
    if (color) {
      semantic = colorKeyFromCss(color);
      if (!semantic) semantic = '';
    }
    if (!size && n.style && n.style.fontSize && /px$/i.test(n.style.fontSize)) {
      size = parseInt(n.style.fontSize, 10) || 0;
    }
    if (n.style && n.style.backgroundColor && isHiliteCss(n.style.backgroundColor)) hl = true;
    if (n.nodeName === 'FONT' && n.getAttribute('bgcolor') && isHiliteCss(n.getAttribute('bgcolor'))) hl = true;
    if (!color && !size && !hl) return null;
    var out = inner;
    if (size) out = '[size=' + size + ']' + out + '[/size]';
    if (color) out = semantic ? '[c=' + semantic + ']' + out + '[/c]' : '[color=' + color + ']' + out + '[/color]';
    if (hl) out = '==' + out + '==';
    return out;
  }

  /** 列表项：本项文字 + 子列表（缩进两格） */
  function itemText(li) {
    var frag = doc.createElement('div');
    Array.prototype.forEach.call(li.childNodes, function (n) {
      if (n.nodeType === 1 && (n.nodeName === 'UL' || n.nodeName === 'OL')) return;
      frag.appendChild(n.cloneNode(true));
    });
    var text = inline(frag).replace(/\n+/g, ' ').trim();
    var sub = '';
    Array.prototype.forEach.call(li.children, function (c) {
      if (c.nodeName === 'UL' || c.nodeName === 'OL') {
        sub += '\n' + listMd(c, 2);
      }
    });
    return { text: text, sub: sub };
  }

  function listMd(list, depth) {
    var ordered = list.nodeName === 'OL';
    var pad = new Array(depth + 1).join(' ');
    var lines = [];
    var idx = 1;
    Array.prototype.forEach.call(list.children, function (li) {
      if (li.nodeName !== 'LI') return;
      var it = itemText(li);
      var mark = ordered ? (idx++ + '. ') : '- ';
      lines.push(pad + mark + (it.text || ''));
      if (it.sub) lines.push(it.sub.replace(/^\n/, ''));
    });
    return lines.join('\n');
  }

  /** 代码块里的换行必须保留：<div>/<br> → \n */
  function preText(node) {
    var out = '';
    (function walk(n) {
      Array.prototype.forEach.call(n.childNodes, function (c) {
        if (c.nodeType === 3) { out += c.nodeValue; return; }
        if (c.nodeType !== 1) return;
        if (c.nodeName === 'BR') { out += '\n'; return; }
        if (/^(DIV|P|LI|TR)$/.test(c.nodeName)) {
          if (out && !/\n$/.test(out)) out += '\n';
          walk(c);
          out += '\n';
          return;
        }
        walk(c);
      });
    })(node);
    return out.replace(/\u00a0/g, ' ').replace(/\n{3,}/g, '\n\n');
  }

  /**
   * 表格 → GFM Markdown。
   *
   * 老实现只取 td.textContent，粗体/链接/图片全丢，分隔行还多出一格。
   * 这里改用行内序列化器，并把单元格里的字面竖线交给 escText() 转义，
   * 保证「A | B」不会被服务端误切成两列。
   */
  function tableMd(table) {
    var rows = [];
    Array.prototype.forEach.call(table.querySelectorAll('tr'), function (tr) {
      var cells = [];
      Array.prototype.forEach.call(tr.children, function (cell) {
        if (cell.nodeName !== 'TD' && cell.nodeName !== 'TH') return;
        cells.push(inline(cell).replace(/\n+/g, ' ').trim());
      });
      if (cells.length) rows.push(cells);
    });
    if (!rows.length) return '';
    var width = 0;
    rows.forEach(function (r) { if (r.length > width) width = r.length; });
    if (width === 0) return '';
    rows.forEach(function (r) { while (r.length < width) r.push(''); });
    var sep = [];
    for (var i = 0; i < width; i++) sep.push(' --- ');
    var out = ['| ' + rows[0].join(' | ') + ' |', '|' + sep.join('|') + '|'];
    for (var r = 1; r < rows.length; r++) out.push('| ' + rows[r].join(' | ') + ' |');
    return out.join('\n');
  }

  function blockMd(node) {
    var tag = node.nodeName;
    if (node.classList && node.classList.contains('code-block')) {
      var inner = node.querySelector('pre') || node;
      return blockMd(inner);
    }
    if (node.hasAttribute && node.hasAttribute('data-md-hide')) {
      // 回复可见段：内容按块序列化，整体还原成 [hide]…[/hide]。
      // 空段（只放了一个占位 <br>）输出空串，免得提交一堆空标记。
      var hideBody = childrenMd(node);
      return hideBody ? '[hide]\n' + hideBody + '\n[/hide]' : '';
    }
    if (tag === 'H1' || tag === 'H2' || tag === 'H3' || tag === 'H4' || tag === 'H5' || tag === 'H6') {
      var lv = Math.min(3, parseInt(tag.charAt(1), 10));
      var ht = inline(node).trim();
      return ht ? new Array(lv + 1).join('#') + ' ' + ht : '';
    }
    if (tag === 'UL' || tag === 'OL') return listMd(node, 0);
    if (tag === 'BLOCKQUOTE') {
      // 有块级子元素时按块序列化；否则（用户手打的多行引用）按行内处理，避免被拆成多个引用块
      var hasBlocks = !!node.querySelector('p,ul,ol,pre,h1,h2,h3,h4,blockquote,div,table');
      var body = hasBlocks ? childrenMd(node) : inline(node).trim();
      return body ? indentLines(body, '> ', false) : '';
    }
    if (tag === 'PRE') {
      var code = node.querySelector('code') || node;
      var lang = '';
      if (code.className && /lang-([a-z0-9]+)/i.test(code.className)) {
        lang = RegExp.$1;
      }
      return '```' + lang + '\n' + preText(code).replace(/\n+$/, '') + '\n```';
    }
    if (tag === 'HR') return '---';
    if (tag === 'TABLE') return tableMd(node);
      // 服务端渲染的 <p>[pay=10]</p> / <p>[/pay]</p> 等标记行：原样返回，别被转义成普通文字
      // （源码模式切回所见即所得时保留付费段；最终仍由货币插件在保存前合并/校验）
      var ptxt = (node.textContent || '').trim();
      if (/^\[pay(?:=\d{1,6})?\]$/i.test(ptxt) || /^\[\/pay\]$/i.test(ptxt)) return ptxt;
      // P / DIV / 其它块：默认按行内处理；但里面若还嵌着块级结构（旧数据里
      // div 套 div 的隐藏块、浏览器挪进来的列表/代码块），inline() 会把整段
      // 当普通文字输出，[hide] 标记随之消失 —— 这种按块递归一次。
    if (node.querySelector && node.querySelector('[data-md-hide],table,pre,ul,ol,blockquote,h1,h2,h3,h4,h5,h6')) {
      return childrenMd(node);
    }
    return inline(node).trim();
  }

  function childrenMd(root) {
    var out = [];
    var buf = '';
    function flush() {
      var t = buf.replace(/\s+$/, '');
      if (t.trim() !== '') out.push(t);
      buf = '';
    }
    Array.prototype.forEach.call(root.childNodes, function (n) {
      if (n.nodeType === 3) {
        buf += escText((n.nodeValue || '').replace(/\u00a0/g, ' '));
        return;
      }
      if (n.nodeType !== 1) return;
      if (n.nodeName === 'SCRIPT' || n.nodeName === 'STYLE') return;
      if (n.nodeName === 'BR') { buf += '\n'; return; }
      if (isBlock(n)) {
        flush();
        var md = blockMd(n);
        if (md !== '') out.push(md);
        return;
      }
      // 顶层行内元素（没有 <p> 包裹时的常态）同样要生成标记，不能只取子节点
      buf += inlineEl(n);
    });
    flush();
    return out.join('\n\n');
  }

  function toMarkdown(root) {
    if (!root) return '';
    if (!root.textContent.trim() && !root.querySelector('img')) return '';
    return childrenMd(root)
      .replace(/\n{3,}/g, '\n\n')
      .replace(/^\s+|\s+$/g, '');
  }
  window.NucMd = toMarkdown;

  /* ------------------------------------------------------------- 编辑器 */
  function initEditor(root) {
    var rich = root.querySelector('[data-rich]');
    var src = root.querySelector('[data-src]');
    var count = root.querySelector('[data-count]');
    if (!rich || !src) return;

    var form = root.closest('form');
    var savedRange = null;
    var maxMb = parseInt(root.getAttribute('data-max-mb') || '8', 10);
    var mode = 'rich';
    var modeSwitch = root.querySelector('[data-mode-switch]');
    var previewUrl = root.getAttribute('data-preview-url') || 'index.php?r=post.preview';
    var switching = false;

    // 关掉 CSS 式加粗，让 execCommand 产出 <b> 而不是 style="font-weight:bold"，
    // 这样序列化器只需处理语义标签
    try { doc.execCommand('styleWithCSS', false, false); } catch (e) { /* 老浏览器忽略 */ }
    // 段落分隔符固定用 <p>：Chrome 在 contenteditable 里默认回车产生 <div>，
    // 而服务端回填的正文全是 <p>。两套结构混在一起时，「回复可见」块会被嵌进
    // <div> 里，序列化器认不出（div 套 div 被当成行内文本），标记就丢了。
    try { doc.execCommand('defaultParagraphSeparator', false, 'p'); } catch (e) { /* 同上 */ }

    function updateCount() {
      var text = mode === 'source' ? (src.value || '') : (rich.innerText || '');
      if (count) count.textContent = text.replace(/\s/g, '').length;
    }
    updateCount();
    rich.addEventListener('input', updateCount);
    src.addEventListener('input', function () {
      autoGrow();
      updateCount();
    });

    function syncSrc() {
      if (mode === 'rich') src.value = toMarkdown(rich);
      return src.value;
    }

    /* 光标/选区：打开文件选择框会丢选区，先把最后位置记下来 */
    function saveRange() {
      var sel = window.getSelection();
      if (sel && sel.rangeCount && sel.anchorNode && rich.contains(sel.anchorNode)) {
        savedRange = sel.getRangeAt(0).cloneRange();
      }
    }
    function restoreRange() {
      rich.focus();
      if (!savedRange) return;
      var sel = window.getSelection();
      sel.removeAllRanges();
      sel.addRange(savedRange);
    }
    function focusRich() {
      if (doc.activeElement !== rich) rich.focus();
    }

    function insertHtml(html) {
      restoreRange();
      focusRich();
      var ok = false;
      try { ok = doc.execCommand('insertHTML', false, html); } catch (e) { ok = false; }
      if (!ok) {
        // execCommand 被禁用时的兜底：直接在选区插入节点
        var sel = window.getSelection();
        if (sel && sel.rangeCount) {
          var r = sel.getRangeAt(0);
          r.deleteContents();
          var tmp = doc.createElement('div');
          tmp.innerHTML = html;
          var frag = doc.createDocumentFragment();
          while (tmp.firstChild) frag.appendChild(tmp.firstChild);
          r.insertNode(frag);
        }
      }
      updateCount();
      saveRange();
    }

    function insertText(text) {
      restoreRange();
      focusRich();
      // 纯文本按行插入，避免整段变成一行
      insertHtml(escHtml(text).replace(/\r\n/g, '\n').split('\n').join('<br>'));
    }

    rich.addEventListener('keyup', saveRange);
    rich.addEventListener('mouseup', saveRange);
    rich.addEventListener('blur', saveRange);

    /* 工具栏：mousedown 不抢焦点，否则选区会丢 */
    root.addEventListener('mousedown', function (ev) {
      if (ev.target.closest('.tool')) ev.preventDefault();
    });

    var urlPop = root.querySelector('[data-urlpop]');
    var urlInput = root.querySelector('[data-urlinput]');
    var imgurlPop = root.querySelector('[data-imgurlpop]');
    var imgurlInput = root.querySelector('[data-imgurlinput]');
    var imgPop = root.querySelector('[data-imgpop]');
    var imgWrap = root.querySelector('[data-imgwrap]');
    var colorPop = root.querySelector('[data-colorpop]');
    var colorWrap = root.querySelector('[data-colorwrap]');
    var colorSwatch = root.querySelector('[data-colorswatch]');
    var sizeSel = root.querySelector('[data-size]');
    var tablePop = root.querySelector('[data-tablepop]');
    var tableWrap = root.querySelector('[data-tablewrap]');
    var tableGrid = root.querySelector('[data-tablegrid]');
    var tableLabel = root.querySelector('[data-tablelabel]');

    function closeUrlPop() { if (urlPop) urlPop.classList.remove('on'); }
    function closeImgurlPop() { if (imgurlPop) imgurlPop.classList.remove('on'); }
    function closeColorPop() { if (colorPop) colorPop.classList.remove('on'); }
    function closeImgPop() { if (imgPop) imgPop.classList.remove('on'); }
    function closeEmojiPop() {
      var ep = root.querySelector('[data-emoji]');
      if (ep) ep.classList.remove('on');
    }
    function closeTablePop() {
      if (tablePop) tablePop.classList.remove('on');
      if (tableGrid) {
        Array.prototype.forEach.call(tableGrid.querySelectorAll('button'), function (b) {
          b.classList.remove('on');
        });
      }
    }
    function closeAllPops() {
      closeUrlPop();
      closeImgurlPop();
      closeColorPop();
      closeImgPop();
      closeEmojiPop();
      closeTablePop();
    }
    // 弹层里的按钮按下时不要抢走编辑区焦点与选区（输入框保留默认行为）
    Array.prototype.forEach.call(root.querySelectorAll('.color-pop, .img-pop, .emoji-pop'), function (p) {
      p.addEventListener('mousedown', function (ev) {
        if (ev.target && ev.target.nodeName === 'INPUT') return;
        ev.preventDefault();
      });
    });

    /**
     * 把浮层挪回屏幕内。
     * 工具栏会换行，颜色按钮在窄屏上可能落到行首也可能落到行尾，
     * 单靠 CSS 的 left/right 总有一边会被切掉，所以按实际矩形算偏移。
     */
    function placePop(pop) {
      if (!pop) return;
      pop.style.left = '';
      var rect = pop.getBoundingClientRect();
      var pad = 8;
      var shift = 0;
      if (rect.right > window.innerWidth - pad) shift = window.innerWidth - pad - rect.right;
      if (rect.left + shift < pad) shift = pad - rect.left;
      if (shift) pop.style.left = Math.round(shift) + 'px';
    }

    /** 源码区自适应高度 */
    function autoGrow() {
      if (mode !== 'source') return;
      try {
        src.style.height = 'auto';
        var h = src.scrollHeight;
        var min = parseInt(rich.style.minHeight || '', 10) || 230;
        src.style.height = Math.max(min, h + 2) + 'px';
      } catch (e) { /* ignore */ }
    }

    /** 在源码模式下往 textarea 光标处插文本（表情短码、图片 Markdown 等） */
    function insertSourceText(text) {
      focusSrc();
      var s = src.selectionStart;
      var e = src.selectionEnd;
      if (typeof s !== 'number') { s = src.value.length; e = s; }
      src.value = src.value.slice(0, s) + text + src.value.slice(e);
      var pos = s + text.length;
      try { src.selectionStart = src.selectionEnd = pos; } catch (err) { /* ignore */ }
      src.focus();
      autoGrow();
      updateCount();
    }
    function focusSrc() {
      if (doc.activeElement !== src) src.focus();
    }

    /**
     * 把服务端渲染好的正文 HTML 整理成编辑器 DOM：
     *  - .md-table-wrap 拆掉，表格加 data-md-table（表格工具条才认）
     *  - 代码块「复制」按钮去掉（编辑器里没意义）
     *  - 回复可见哨兵注释换成 data-md-hide，便于序列化成 [hide]…[/hide]
     */
    function adaptRich() {
      Array.prototype.forEach.call(rich.querySelectorAll('.md-table-wrap'), function (w) {
        var tbl = w.querySelector('table');
        if (!tbl || !w.parentNode) return;
        tbl.setAttribute('data-md-table', '');
        w.parentNode.replaceChild(tbl, w);
      });
      Array.prototype.forEach.call(rich.querySelectorAll('table'), function (t) {
        if (!t.hasAttribute('data-md-table')) t.setAttribute('data-md-table', '');
      });
      Array.prototype.forEach.call(rich.querySelectorAll('.code-copy, .hide-tag'), function (b) {
        if (b.parentNode) b.parentNode.removeChild(b);
      });
      Array.prototype.forEach.call(rich.querySelectorAll('div.md-hide'), function (el) {
        el.setAttribute('data-md-hide', '1');
      });
      // 去掉回复可见的哨兵注释（<!--HB1--> / <!--HE1-->）
      var comments = [];
      (function walkComments(n) {
        Array.prototype.forEach.call(n.childNodes, function (c) {
          if (c.nodeType === 8) comments.push(c);
          else if (c.nodeType === 1) walkComments(c);
        });
      })(rich);
      comments.forEach(function (c) { if (c.parentNode) c.parentNode.removeChild(c); });
    }

    /** 渲染好的预览 HTML → 编辑器 DOM（不会执行脚本：先赋给临时 div 再取 innerHTML 之前已由服务端转义） */
    function adaptPreviewHtml(html) {
      var tmp = doc.createElement('div');
      tmp.innerHTML = html || '';
      Array.prototype.forEach.call(tmp.querySelectorAll('.md-table-wrap'), function (w) {
        var tbl = w.querySelector('table');
        if (!tbl || !w.parentNode) return;
        tbl.setAttribute('data-md-table', '');
        w.parentNode.replaceChild(tbl, w);
      });
      Array.prototype.forEach.call(tmp.querySelectorAll('table'), function (t) {
        if (!t.hasAttribute('data-md-table')) t.setAttribute('data-md-table', '');
      });
      Array.prototype.forEach.call(tmp.querySelectorAll('.code-copy, .hide-tag'), function (b) {
        if (b.parentNode) b.parentNode.removeChild(b);
      });
      Array.prototype.forEach.call(tmp.querySelectorAll('div.md-hide'), function (el) {
        el.setAttribute('data-md-hide', '1');
      });
      var comments = [];
      (function walkComments(n) {
        Array.prototype.forEach.call(n.childNodes, function (c) {
          if (c.nodeType === 8) comments.push(c);
          else if (c.nodeType === 1) walkComments(c);
        });
      })(tmp);
      comments.forEach(function (c) { if (c.parentNode) c.parentNode.removeChild(c); });
      return tmp.innerHTML;
    }

    /** 所见即所得 ⇄ 源码 切换 */
    function switchMode(next) {
      if (next !== 'source' && next !== 'rich') next = 'rich';
      if (next === mode || switching) return;
      if (modeSwitch) {
        Array.prototype.forEach.call(modeSwitch.querySelectorAll('button[data-mode]'), function (b) {
          var on = b.getAttribute('data-mode') === next;
          b.classList.toggle('on', on);
          b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
      }
      if (next === 'source') {
        syncSrc();
        mode = 'source';
        root.classList.remove('is-rich');
        root.classList.add('is-source');
        closeAllPops();
        hideImgTool();
        hideTblTool();
        rich.setAttribute('contenteditable', 'false');
        autoGrow();
        updateCount();
        focusSrc();
        try { src.setSelectionRange(src.value.length, src.value.length); } catch (e) { /* ignore */ }
        toast('已切到源码模式 · 直接编辑 Markdown，提交时原样保存', 'info');
        return;
      }
      // 源码 → 所见即所得：交给服务端渲染器解析（和发帖后看到的完全一致）
      var md = src.value;
      if (!md.trim()) {
        mode = 'rich';
        rich.innerHTML = '';
        root.classList.remove('is-source');
        root.classList.add('is-rich');
        rich.setAttribute('contenteditable', 'true');
        updateCount();
        focusRich();
        return;
      }
      switching = true;
      root.classList.add('is-switching');
      var fd = new FormData();
      fd.append('_csrf', csrf());
      fd.append('content', md);
      fetch(previewUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.text().then(function (t) { return { code: r.status, text: t }; }); })
        .then(function (res) {
          var data = null;
          try { data = JSON.parse(res.text); } catch (e) { data = null; }
          if (!data) {
            throw new Error(res.code === 401 || res.code === 302 ? '登录状态已失效，请刷新页面后重试' : '渲染服务返回异常');
          }
          if (!data.ok) throw new Error(data.error || '渲染失败');
          rich.innerHTML = adaptPreviewHtml(data.html || '');
          mode = 'rich';
          root.classList.remove('is-source');
          root.classList.add('is-rich');
          rich.setAttribute('contenteditable', 'true');
          updateCount();
          focusRich();
          savedRange = null;
        })
        .catch(function (err) {
          toast((err && err.message ? err.message : '渲染失败') + '，仍停留在源码模式', 'err');
        })
        .then(function () {
          switching = false;
          root.classList.remove('is-switching');
          if (mode === 'source') {
            // 失败时把按钮状态改回源码
            if (modeSwitch) {
              Array.prototype.forEach.call(modeSwitch.querySelectorAll('button[data-mode]'), function (b) {
                var on = b.getAttribute('data-mode') === 'source';
                b.classList.toggle('on', on);
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
              });
            }
          }
        });
    }

    /** 把 execCommand 产生的内联颜色/背景样式归一化为语义 class（span.tc-* / mark.hl） */
    function normalizeColors() {
      var list = Array.prototype.slice.call(rich.querySelectorAll('span,font'));
      list.forEach(function (el) {
        if (!el.parentNode || !rich.contains(el)) return;
        if (el.nodeName !== 'FONT' && !el.getAttribute('style')) return;
        var ck = '';
        var hl = false;
        if (el.nodeName === 'FONT') {
          ck = colorKeyFromCss(el.getAttribute('color') || el.style.color || '');
          hl = isHiliteCss(el.style.backgroundColor || el.getAttribute('bgcolor') || '');
        } else {
          ck = colorKeyFromCss(el.style.color || '');
          hl = isHiliteCss(el.style.backgroundColor || el.style.background || '');
        }
        if (!ck && !hl) {
          // 保留旧版字号 [size] 与旧版非调色板颜色 [color=#hex] 的回填样式
          var st = el.getAttribute('style') || '';
          if (/font-size\s*:/i.test(st) || (el.nodeName === 'FONT' && !hl && (el.getAttribute('color') || el.getAttribute('size')))) return;
          if (el.nodeName === 'SPAN' && /(?:^|;)\s*color\s*:\s*(#[0-9a-f]{3,8}|rgba?\()/i.test(st)) return;
          var parent0 = el.parentNode;
          while (el.firstChild) parent0.insertBefore(el.firstChild, el);
          parent0.removeChild(el);
          return;
        }
        // 嵌套同色系（在已有彩字里再改色）：不叠加 span，直接把外层语义色改成新颜色
        var tcSel = COLOR_KEYS.map(function (k) { return '.tc-' + k; }).join(',');
        var ancTc = el.parentNode && el.parentNode.closest ? el.parentNode.closest(tcSel) : null;
        if (ck && ancTc && rich.contains(ancTc)) {
          ancTc.className = 'tc-' + ck;
          ck = '';
        }
        if (hl && el.parentNode && el.parentNode.closest && el.parentNode.closest('mark.hl')) hl = false;
        var frag = doc.createDocumentFragment();
        while (el.firstChild) frag.appendChild(el.firstChild);
        var node = frag;
        if (ck) {
          var sp = doc.createElement('span');
          sp.className = 'tc-' + ck;
          sp.appendChild(node);
          node = sp;
        }
        if (hl) {
          var mk = doc.createElement('mark');
          mk.className = 'hl';
          mk.appendChild(node);
          node = mk;
        }
        el.parentNode.replaceChild(node, el);
      });
    }

    /** 给选区上语义色；key 必须是 9 个固定色名之一 */
    function applyColor(key) {
      var hex = COLOR_HEX[key];
      if (!hex) return;
      restoreRange();
      focusRich();
      try { doc.execCommand('styleWithCSS', false, true); } catch (e) { /* ignore */ }
      try { doc.execCommand('foreColor', false, hex); } catch (e2) { /* ignore */ }
      // 恢复关闭 CSS 式加粗，后续 bold/italic 才会继续产出 <b>/<i>
      try { doc.execCommand('styleWithCSS', false, false); } catch (e3) { /* ignore */ }
      // 有些浏览器会生成 <font color>，归一化时一并换成 span.tc-*
      normalizeColors();
      if (colorSwatch) colorSwatch.style.borderBottomColor = hex;
      updateCount();
      saveRange();
      syncSrc();
      closeColorPop();
    }

    /** 高亮选中文字；选区已在 mark.hl 内则取消（再点一次关闭） */
    function applyHighlight() {
      restoreRange();
      focusRich();
      var sel = window.getSelection();
      if (!sel || !sel.rangeCount) return;
      var range = sel.getRangeAt(0);
      var marks = Array.prototype.slice.call(rich.querySelectorAll('mark.hl')).filter(function (el) {
        return range.collapsed ? el.contains(range.startContainer) : range.intersectsNode(el);
      });
      if (marks.length) {
        marks.forEach(function (el) {
          var p = el.parentNode;
          if (!p) return;
          while (el.firstChild) p.insertBefore(el.firstChild, el);
          p.removeChild(el);
        });
        rich.normalize();
        focusRich();
        updateCount();
        saveRange();
        syncSrc();
        closeColorPop();
        return;
      }
      try { doc.execCommand('styleWithCSS', false, true); } catch (e) { /* ignore */ }
      var ok = false;
      try { ok = doc.execCommand('hiliteColor', false, HILITE_HEX); } catch (e2) { ok = false; }
      if (!ok) { try { doc.execCommand('backColor', false, HILITE_HEX); } catch (e3) { /* ignore */ } }
      try { doc.execCommand('styleWithCSS', false, false); } catch (e4) { /* ignore */ }
      normalizeColors();
      focusRich();
      updateCount();
      saveRange();
      syncSrc();
      closeColorPop();
    }

    /** 清除选中文字上的语义色与高亮 */
    function clearColorFormat() {
      restoreRange();
      focusRich();
      var sel = window.getSelection();
      if (!sel || !sel.rangeCount) return;
      var range = sel.getRangeAt(0);
      var selector = COLOR_KEYS.map(function (k) { return '.tc-' + k; }).join(',') + ',mark.hl';
      var targets = Array.prototype.slice.call(rich.querySelectorAll(selector)).filter(function (el) {
        return range.collapsed ? el.contains(range.startContainer) : range.intersectsNode(el);
      });
      targets.forEach(function (el) {
        var p = el.parentNode;
        if (!p) return;
        while (el.firstChild) p.insertBefore(el.firstChild, el);
        p.removeChild(el);
      });
      rich.normalize();
      focusRich();
      updateCount();
      saveRange();
      syncSrc();
      closeColorPop();
    }

    /** 字号：execCommand 只认 1~7 档，先换算再套 */
    function applySize(px) {
      if (!px) return;
      restoreRange();
      focusRich();
      var idx = PX_FONT_IDX[px] || '3';
      doc.execCommand('fontSize', false, idx);
      updateCount();
      saveRange();
    }

    function toggleBlock(tag) {
      var cur = '';
      try { cur = (doc.queryCommandValue('formatBlock') || '').toLowerCase(); } catch (e) { cur = ''; }
      doc.execCommand('formatBlock', false, cur === tag ? '<p>' : '<' + tag + '>');
      updateCount();
    }

    /**
     * 回复可见块：把选中内容包进 [data-md-hide]，已在块内则取消。
     *
     * 不塞进 <p>：p 里不能有 div，浏览器会自动拆包，序列化时就乱了。
     * 所以新块插在当前段落的后面，光标直接落进新块里继续写。
     */
    function toggleHide() {
      var sel = window.getSelection();
      if (!sel || !sel.rangeCount) return;
      var range = sel.getRangeAt(0);
      var start = range.startContainer;
      var el = start.nodeType === 1 ? start : start.parentNode;
      var cur = el && el.closest ? el.closest('[data-md-hide]') : null;
      if (cur && rich.contains(cur)) {
        var parent = cur.parentNode;
        while (cur.firstChild) parent.insertBefore(cur.firstChild, cur);
        parent.removeChild(cur);
        updateCount();
        syncSrc();
        toast('已取消回复可见', 'ok');
        return;
      }
      var box = doc.createElement('div');
      box.setAttribute('data-md-hide', '1');
      if (range.collapsed) {
        box.innerHTML = '<p><br></p>';
      } else {
        box.appendChild(range.extractContents());
      }
      /*
       * 只把块插成 rich 的「直接子级」，绝不 range.insertNode()。
       * Chrome 的回车段落常常是 <div>，insertNode 会插进那个 div 里，
       * 变成 <div><div data-md-hide>…</div></div>；序列化器对外层 div 走
       * inline()，内层整段（连同 [hide] 标记）就被当成普通文字吃掉了 ——
       * 表现就是「设置了回复可见，发出去却没有标记」。
       * 这里从光标位置往上爬到 rich 的直接子元素，插在它后面，结构永远是平的。
       */
      var top = el;
      while (top && top !== rich && top.parentNode !== rich) {
        top = top.parentNode;
      }
      if (!top || top === rich || !rich.contains(top)) {
        rich.appendChild(box);
      } else {
        rich.insertBefore(box, top.nextSibling);
      }
      var r2 = doc.createRange();
      r2.selectNodeContents(box);
      r2.collapse(false);
      sel.removeAllRanges();
      sel.addRange(r2);
      updateCount();
      syncSrc();
      // 有反馈才知道点中了：空块上只有虚线框，用户容易怀疑「到底加没加」
      toast('已插入回复可见区 · 写在这里的内容回复后可见', 'ok');
    }

    /** 插入表格：首行固定为表头，后续行是数据；末尾留空段落方便继续写正文 */
    function insertTable(rows, cols) {
      rows = Math.max(1, Math.min(8, parseInt(rows, 10) || 2));
      cols = Math.max(1, Math.min(8, parseInt(cols, 10) || 2));
      var html = '<table data-md-table><thead><tr>';
      for (var c = 0; c < cols; c++) html += '<th><br></th>';
      html += '</tr></thead><tbody>';
      for (var r = 1; r < rows; r++) {
        html += '<tr>';
        for (var c2 = 0; c2 < cols; c2++) html += '<td><br></td>';
        html += '</tr>';
      }
      html += '</tbody></table><p><br></p>';

      // 光标已经在表格里时，插到这张表后面，避免嵌套表格把序列化器搞坏
      var sel = window.getSelection();
      var anchor = sel && sel.anchorNode;
      var node = anchor ? (anchor.nodeType === 1 ? anchor : anchor.parentNode) : null;
      var curTable = node && node.closest ? node.closest('table[data-md-table]') : null;
      if (curTable && rich.contains(curTable)) {
        var tmp = doc.createElement('div');
        tmp.innerHTML = html;
        var frag = doc.createDocumentFragment();
        while (tmp.firstChild) frag.appendChild(tmp.firstChild);
        curTable.parentNode.insertBefore(frag, curTable.nextSibling);
        updateCount();
        syncSrc();
        return;
      }

      var before = rich.querySelectorAll('table[data-md-table]').length;
      insertHtml(html);
      var tables = rich.querySelectorAll('table[data-md-table]');
      if (tables.length > before) {
        var first = tables[before].querySelector('th,td');
        if (first) {
          var rng = doc.createRange();
          rng.selectNodeContents(first);
          rng.collapse(true);
          sel.removeAllRanges();
          sel.addRange(rng);
          savedRange = rng.cloneRange();
        }
      }
    }

    if (tablePop && tableGrid) {
      function previewTable(maxR, maxC) {
        Array.prototype.forEach.call(tableGrid.querySelectorAll('button'), function (b) {
          b.classList.toggle('on', parseInt(b.getAttribute('data-r'), 10) <= maxR
            && parseInt(b.getAttribute('data-c'), 10) <= maxC);
        });
        if (tableLabel) tableLabel.textContent = maxR + ' 行 × ' + maxC + ' 列';
      }
      tableGrid.addEventListener('mouseover', function (ev) {
        var b = ev.target.closest ? ev.target.closest('button[data-r]') : null;
        if (b) previewTable(parseInt(b.getAttribute('data-r'), 10), parseInt(b.getAttribute('data-c'), 10));
      });
      tableGrid.addEventListener('mouseleave', function () { previewTable(0, 0); });
      tableGrid.addEventListener('click', function (ev) {
        var b = ev.target.closest ? ev.target.closest('button[data-r]') : null;
        if (!b) return;
        ev.preventDefault();
        insertTable(parseInt(b.getAttribute('data-r'), 10), parseInt(b.getAttribute('data-c'), 10));
        closeTablePop();
        previewTable(0, 0);
      });
    }

    root.addEventListener('click', function (ev) {
      var btn = ev.target.closest('.tool');
      if (!btn || !root.contains(btn)) return;
      var act = btn.getAttribute('data-act');
      ev.preventDefault();
      // 源码模式下工具栏的富文本命令无处可用；表情仍允许点（插入 :shortcode:）
      if (mode === 'source' && act !== 'emoji') {
        toast('源码模式下直接写 Markdown，切回「所见即所得」再用格式按钮', 'info');
        return;
      }
      focusRich();

      switch (act) {
        case 'undo': doc.execCommand('undo'); break;
        case 'redo': doc.execCommand('redo'); break;
        case 'bold': doc.execCommand('bold'); break;
        case 'italic': doc.execCommand('italic'); break;
        case 'strike': doc.execCommand('strikeThrough'); break;
        case 'h2': toggleBlock('h2'); break;
        case 'quote': toggleBlock('blockquote'); break;
        case 'code': toggleBlock('pre'); break;
        case 'hide': toggleHide(); break;
        case 'ul': doc.execCommand('insertUnorderedList'); break;
        case 'ol': doc.execCommand('insertOrderedList'); break;
        case 'table':
          saveRange();
          closeColorPop();
          closeUrlPop();
          if (tablePop) {
            tablePop.classList.toggle('on');
            if (tablePop.classList.contains('on')) placePop(tablePop);
          }
          break;
        case 'clear':
          // 先清语义色/高亮（removeFormat 不认识 class），再走原来的 removeFormat
          clearColorFormat();
          doc.execCommand('removeFormat');
          try { doc.execCommand('formatBlock', false, '<p>'); } catch (e) { /* ignore */ }
          // removeFormat 对 <font> 有时不管用，这里补一刀，颜色字号才真的清干净
          Array.prototype.forEach.call(rich.querySelectorAll('font, span[style]'), function (el) {
            var clean = el.getAttribute('style');
            if (!clean || /(color|font-size)/i.test(clean)) {
              var parent = el.parentNode;
              while (el.firstChild) parent.insertBefore(el.firstChild, el);
              parent.removeChild(el);
            }
          });
          if (colorSwatch) colorSwatch.style.borderBottomColor = '';
          break;
        case 'color':
          saveRange();
          closeUrlPop();
          closeTablePop();
          closeImgPop();
          closeEmojiPop();
          if (colorPop) {
            colorPop.classList.toggle('on');
            if (colorPop.classList.contains('on')) placePop(colorPop);
          }
          break;
        case 'link':
          saveRange();
          closeColorPop();
          closeImgurlPop();
          closeTablePop();
          closeImgPop();
          closeEmojiPop();
          if (urlPop) {
            urlPop.classList.add('on');
            placePop(urlPop);
            if (urlInput) { urlInput.value = 'https://'; urlInput.focus(); urlInput.select(); }
          }
          break;
        case 'image':
          saveRange();
          closeColorPop();
          closeUrlPop();
          closeTablePop();
          closeEmojiPop();
          if (imgPop) {
            imgPop.classList.toggle('on');
            if (imgPop.classList.contains('on')) placePop(imgPop);
          }
          break;
        case 'emoji':
          saveRange();
          closeColorPop();
          closeUrlPop();
          closeImgPop();
          closeTablePop();
          var pop = root.querySelector('[data-emoji]');
          if (pop) {
            pop.classList.toggle('on');
            if (pop.classList.contains('on')) placePop(pop);
          }
          break;
      }
      updateCount();
      saveRange();
    });

    // 所见即所得 ⇄ 源码 切换按钮
    if (modeSwitch) {
      modeSwitch.addEventListener('click', function (ev) {
        var mb = ev.target.closest ? ev.target.closest('button[data-mode]') : null;
        if (!mb || !modeSwitch.contains(mb)) return;
        ev.preventDefault();
        switchMode(mb.getAttribute('data-mode'));
      });
    }

    if (urlPop && urlInput) {
      function applyLink() {
        var url = (urlInput.value || '').trim();
        if (!url || url === 'https://') { closeUrlPop(); return; }
        var sel = window.getSelection();
        var hasText = sel && !sel.isCollapsed;
        restoreRange();
        focusRich();
        if (hasText) {
          doc.execCommand('createLink', false, url);
        } else {
          insertHtml('<a href="' + escHtml(url).replace(/"/g, '&quot;') + '">' + escHtml(url) + '</a>');
        }
        closeUrlPop();
        updateCount();
      }
      urlPop.querySelector('[data-urlok]').addEventListener('click', applyLink);
      urlInput.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter') { ev.preventDefault(); applyLink(); }
        if (ev.key === 'Escape') closeUrlPop();
      });
    }

    /* 图片地址：插入后由服务端抓取并转存为站内附件（attachment.upload_url）。
     * 这样外链图不会因为防盗链/跨站失效，也能和对象存储图床插件走同一套归档流程。 */
    function openImgurlPop() {
      saveRange();
      if (!imgurlPop) return;
      closeUrlPop();
      closeColorPop();
      closeTablePop();
      closeImgPop();
      closeEmojiPop();
      imgurlPop.classList.add('on');
      placePop(imgurlPop);
      if (imgurlInput) { imgurlInput.focus(); imgurlInput.select(); }
    }

    /** 图片地址规范化：只接受 http/https（协议相对补 https） */
    function validImgUrl(raw) {
      var url = String(raw || '').trim();
      if (!url) return '';
      if (url.indexOf('//') === 0) url = 'https:' + url;
      if (!/^https?:\/\//i.test(url)) return '';
      if (/\s/.test(url)) return '';
      return url;
    }

    var extSeq = 0;

    /** 请求服务端抓取并转存；返回 Promise<{id,url,...}> */
    function requestUploadUrl(url) {
      var fd = new FormData();
      fd.append('_csrf', csrf());
      fd.append('url', url);
      return fetch('index.php?r=attachment.upload_url', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.text().then(function (t) { return { code: r.status, text: t }; }); })
        .then(function (res) {
          var data = null;
          try { data = JSON.parse(res.text); } catch (e) { data = null; }
          if (!data) {
            throw new Error(res.code === 401 || res.code === 302
              ? '登录状态已失效，请刷新页面后重新登录'
              : '服务器返回异常（HTTP ' + res.code + '）');
          }
          if (!data.ok) throw new Error(data.error || '图片抓取失败');
          return data;
        });
    }

    function imgFailBox(alt, url) {
      var s = doc.createElement('span');
      s.className = 'img-fail';
      s.setAttribute('contenteditable', 'false');
      s.setAttribute('data-src', url);
      s.setAttribute('data-alt', alt || '');
      s.textContent = '🖼 外链图片未转存 · 已保留外链地址';
      return s;
    }

    /** 把等待占位替换成抓取结果（成功=站内附件图，失败=保留外链地址的提示块） */
    function resolveImgWait(el, url, alt) {
      if (!el || !el.parentNode) return Promise.resolve(false);
      return requestUploadUrl(url).then(function (data) {
        rememberId(data.id);
        var img = doc.createElement('img');
        img.setAttribute('src', data.url || ('index.php?r=attachment.download&id=' + data.id));
        img.setAttribute('alt', alt || '');
        img.setAttribute('loading', 'lazy');
        if (el.parentNode) el.parentNode.replaceChild(img, el);
        syncSrc();
        updateCount();
        return true;
      }).catch(function (err) {
        if (el.parentNode) el.parentNode.replaceChild(imgFailBox(alt, url), el);
        toast((err && err.message ? err.message : '图片抓取失败') + '，已保留外链地址', 'err');
        syncSrc();
        updateCount();
        return false;
      });
    }

    /** 依次处理一批外链图占位（粘贴清洗 / 图片地址插入共用） */
    function runImgJobs(jobs) {
      if (!jobs || !jobs.length || mode !== 'rich') return;
      var i = 0;
      var ok = 0;
      var fail = 0;
      function step() {
        if (i >= jobs.length) {
          if (ok) toast('已抓取并转存 ' + ok + ' 张图片为站内附件', 'ok');
          if (fail) toast('有 ' + fail + ' 张图片未能转存：已保留外链地址', 'warn');
          syncSrc();
          updateCount();
          return;
        }
        var j = jobs[i++];
        var el = rich.querySelector('[data-ext-id="' + j.id + '"]');
        if (!el) { step(); return; }
        resolveImgWait(el, j.url, j.alt).then(function (good) {
          if (good) ok++; else fail++;
          setTimeout(step, 60);
        });
      }
      step();
    }

    function applyImgUrl() {
      var url = validImgUrl(imgurlInput ? imgurlInput.value : '');
      if (!url) {
        toast('请粘贴以 http:// 或 https:// 开头的图片地址', 'err');
        if (imgurlInput) imgurlInput.focus();
        return;
      }
      var altInput = root.querySelector('[data-imgaltinput]');
      var alt = (altInput ? altInput.value : '').trim().replace(/[\[\]]/g, '').slice(0, 80);
      closeImgurlPop();
      if (mode === 'source') {
        focusSrc();
        toast('正在抓取图片并转存…', 'info');
        requestUploadUrl(url).then(function (data) {
          rememberId(data.id);
          insertSourceText('![' + alt + '](index.php?r=attachment.download&id=' + data.id + ')');
          if (imgurlInput) imgurlInput.value = '';
          if (altInput) altInput.value = '';
          toast('图片已抓取并转存为站内附件', 'ok');
        }).catch(function (err) {
          insertSourceText('![' + alt + '](' + url + ')');
          if (imgurlInput) imgurlInput.value = '';
          if (altInput) altInput.value = '';
          toast((err && err.message ? err.message : '图片抓取失败') + '，已插入外链地址', 'err');
        });
        return;
      }
      saveRange();
      var wid = 'w' + (++extSeq);
      insertHtml('<span class="ext-wait" contenteditable="false" data-ext-id="' + wid + '" data-src="'
        + escHtml(url).replace(/"/g, '&quot;') + '" data-alt="' + escHtml(alt).replace(/"/g, '&quot;')
        + '">正在抓取图片并转存…</span>');
      if (imgurlInput) imgurlInput.value = '';
      if (altInput) altInput.value = '';
      toast('正在抓取图片并转存为站内附件…', 'info');
      runImgJobs([{ id: wid, url: url, alt: alt }]);
    }

    if (imgurlPop && imgurlInput) {
      imgurlPop.querySelector('[data-imgurlok]').addEventListener('click', applyImgUrl);
      var imgurlCancel = imgurlPop.querySelector('[data-imgurlcancel]');
      if (imgurlCancel) imgurlCancel.addEventListener('click', function () {
        closeImgurlPop();
        if (mode === 'source') src.focus(); else rich.focus();
      });
      imgurlInput.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter') { ev.preventDefault(); applyImgUrl(); }
        if (ev.key === 'Escape') closeImgurlPop();
      });
      var imgAltInput = root.querySelector('[data-imgaltinput]');
      if (imgAltInput) {
        imgAltInput.addEventListener('keydown', function (ev) {
          if (ev.key === 'Enter') { ev.preventDefault(); applyImgUrl(); }
          if (ev.key === 'Escape') closeImgurlPop();
        });
      }
    }

    // 编辑区底部那个「外链图片」按钮（不是 .tool，单独的打开入口）；再点一次收起
    root.addEventListener('click', function (ev) {
      var opener = ev.target.closest ? ev.target.closest('[data-imgurl-open]') : null;
      if (!opener || !root.contains(opener)) return;
      ev.preventDefault();
      if (imgurlPop && imgurlPop.classList.contains('on')) { closeImgurlPop(); return; }
      openImgurlPop();
    });

    // 图片工具按钮弹出的两项菜单：上传本地图片 / 插入图片地址
    root.addEventListener('click', function (ev) {
      var item = ev.target.closest ? ev.target.closest('[data-img-upload],[data-img-url]') : null;
      if (!item || !root.contains(item) || !imgPop || !imgPop.contains(item)) return;
      ev.preventDefault();
      closeImgPop();
      if (item.hasAttribute('data-img-upload')) {
        var fi = root.querySelector('[data-image-file]');
        if (!fi) { toast('本站已关闭图片上传', 'warn'); return; }
        saveRange();
        fi.click();
      } else {
        openImgurlPop();
      }
    });
    doc.addEventListener('click', function (ev) {
      if (!imgPop || !imgPop.classList.contains('on')) return;
      if (imgPop.contains(ev.target)) return;
      if (imgWrap && imgWrap.contains(ev.target)) return;
      closeImgPop();
    });

    // 点空白处收起外链图片弹层（和颜色、表格弹层一致）；焦点不在输入框时按 Esc 也收
    doc.addEventListener('click', function (ev) {
      if (!imgurlPop || !imgurlPop.classList.contains('on')) return;
      if (imgurlPop.contains(ev.target)) return;
      if (ev.target.closest && ev.target.closest('[data-imgurl-open],[data-img-url]')) return;
      closeImgurlPop();
    });
    doc.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && imgurlPop && imgurlPop.classList.contains('on')) closeImgurlPop();
    });

    /* 颜色：9 色语义调色板 + 高亮 + 清除；点空白处收起 */
    if (colorPop) {
      colorPop.addEventListener('click', function (ev) {
        var sw = ev.target.closest('[data-color]');
        if (sw) { ev.preventDefault(); applyColor(sw.getAttribute('data-color') || ''); return; }
        if (ev.target.closest('[data-highlight]')) { ev.preventDefault(); applyHighlight(); return; }
        if (ev.target.closest('[data-colorclear]')) { ev.preventDefault(); clearColorFormat(); return; }
      });
    }
    doc.addEventListener('click', function (ev) {
      if (!colorPop || !colorPop.classList.contains('on')) return;
      if (colorWrap && colorWrap.contains(ev.target)) return;
      closeColorPop();
    });
    doc.addEventListener('click', function (ev) {
      if (!tablePop || !tablePop.classList.contains('on')) return;
      if (tableWrap && tableWrap.contains(ev.target)) return;
      closeTablePop();
    });

    /* 字号 */
    if (sizeSel) {
      sizeSel.addEventListener('change', function () {
        applySize(sizeSel.value);
        sizeSel.value = ''; // 回到「字号」提示项，方便连续用
      });
    }

    /* 表情：分组标签 + 自托管 SVG 表情 / 颜文字。
     * 富文本模式插入带 data-emoji 的 <img>（所见即所得，序列化回 :code:）；
     * 源码模式直接插入 :code: 短码。 */
    var emojiPop = root.querySelector('[data-emoji]');
    if (emojiPop) {
      emojiPop.addEventListener('click', function (ev) {
        var tab = ev.target.closest('button[data-emoji-tab]');
        if (tab) {
          ev.preventDefault();
          var id = tab.getAttribute('data-emoji-tab') || '';
          Array.prototype.forEach.call(emojiPop.querySelectorAll('button[data-emoji-tab]'), function (b) {
            var on = b === tab;
            b.classList.toggle('on', on);
            b.setAttribute('aria-selected', on ? 'true' : 'false');
          });
          Array.prototype.forEach.call(emojiPop.querySelectorAll('[data-emoji-panel]'), function (p) {
            p.hidden = p.getAttribute('data-emoji-panel') !== id;
          });
          return;
        }
        var eb = ev.target.closest('button[data-emoji-code]');
        if (eb) {
          ev.preventDefault();
          var code = eb.getAttribute('data-emoji-code') || '';
          if (mode === 'source') {
            insertSourceText(':' + code + ':');
          } else {
            saveRange();
            insertHtml('<img class="emoji" data-emoji="' + escHtml(code).replace(/"/g, '&quot;')
              + '" src="' + escHtml('index.php?r=emoji&c=' + encodeURIComponent(code))
              + '" alt=":' + escHtml(code) + ':">');
            syncSrc();
          }
          emojiPop.classList.remove('on');
          return;
        }
        var kb = ev.target.closest('button[data-kaomoji]');
        if (kb) {
          ev.preventDefault();
          var kao = kb.getAttribute('data-kaomoji') || '';
          if (mode === 'source') insertSourceText(kao);
          else { saveRange(); insertText(kao); syncSrc(); }
          emojiPop.classList.remove('on');
        }
      });
      doc.addEventListener('click', function (ev) {
        if (!emojiPop.classList.contains('on')) return;
        if (emojiPop.contains(ev.target) || ev.target.closest('[data-act="emoji"]')) return;
        emojiPop.classList.remove('on');
      });
    }

    /* ---------------------------------------------------- 粘贴清洗
     * 兼容常见的论坛帖子 / 网页 / Word 剪贴板 HTML：
     *  - 只保留语义标签（段落/标题/引用/列表/表格/代码/粗斜下划线删除线/链接/图片）
     *  - 去掉脚本、样式、内联样式、class/id、事件属性
     *  - Discuz 的 .blockcode 代码块还原成 <pre><code>
     *  - 外链图片交给服务端抓取转存；抓取失败保留外链地址（img-fail，提交时写成标准图片语法）
     *  - 相对/不完整图片地址：提示并保留占位，不猜地址
     *  - 不做任何外部站点导入，只清洗这一次粘贴进来的内容
     */
    function preTextOf(n) {
      var out = '';
      (function walk(x) {
        Array.prototype.forEach.call(x.childNodes, function (c) {
          if (c.nodeType === 3) { out += c.nodeValue; return; }
          if (c.nodeType !== 1) return;
          if (c.nodeName === 'BR') { out += '\n'; return; }
          if (/^(DIV|P|LI|TR)$/.test(c.nodeName)) {
            if (out && !/\n$/.test(out)) out += '\n';
            walk(c);
            out += '\n';
            return;
          }
          walk(c);
        });
      })(n);
      return out.replace(/\u00a0/g, ' ').replace(/\n{3,}/g, '\n\n').replace(/^\n+|\n+$/g, '');
    }
    function resolveAbsUrl(raw, base) {
      try { return new URL(raw, base || location.href).href; } catch (e) { return ''; }
    }
    function isPlaceholderImg(v) {
      return /none\.gif|loading\.gif|spacer\.gif|about:blank|^data:image\/gif;base64,R0lGODlhAQAB/i.test(v);
    }
    function sameOriginAttachment(v) {
      try {
        var u = new URL(v, location.href);
        return u.origin === location.origin && /\/index\.php$/i.test(u.pathname)
          && /(?:^\?|&)r=attachment\.(?:download|file)(?:&|$)/i.test(u.search);
      } catch (e) { return false; }
    }
    function pasteFailBox(text) {
      var s = doc.createElement('span');
      s.className = 'img-fail';
      s.setAttribute('contenteditable', 'false');
      s.textContent = '🖼 ' + text;
      return s;
    }
    function sanitizePastedHtml(html) {
      var parsed = null;
      try { parsed = new DOMParser().parseFromString(html, 'text/html'); } catch (e) { parsed = null; }
      if (!parsed || !parsed.body) return { html: '', jobs: [] };
      var root = parsed.querySelector('[id^="postmessage_"]') || parsed.querySelector('td.t_f')
        || parsed.querySelector('.t_f') || parsed.body;
      // 先去危险/无意义节点
      Array.prototype.forEach.call(parsed.querySelectorAll(
        'script,style,noscript,iframe,object,embed,link,meta,form,input,button,select,textarea,svg,canvas,video,audio,map,area'
      ), function (n) { if (n.parentNode) n.parentNode.removeChild(n); });
      // 论坛模板噪声
      Array.prototype.forEach.call(root.querySelectorAll('.pstatus,.pi,.jammer,.blockcode-title,.quote_title,.quote-title,.code-copy,.hide-tag,.hide-gate'), function (n) {
        if (n.parentNode) n.parentNode.removeChild(n);
      });

      var out = doc.createElement('div');
      var jobs = [];
      var jobSeq = 0;
      var base = '';

      function walkChildren(node, parent) {
        Array.prototype.forEach.call(node.childNodes, function (c) { walk(c, parent); });
      }
      function walk(node, parent) {
        if (node.nodeType === 3) {
          var t = (node.nodeValue || '').replace(/\u00a0/g, ' ').replace(/\s+/g, ' ');
          if (!t) return;
          if (!t.trim()) {
            var last = parent.lastChild;
            if (last && last.nodeType === 3 && !/\s$/.test(last.nodeValue)) last.nodeValue += ' ';
            else if (last) parent.appendChild(doc.createTextNode(' '));
            return;
          }
          parent.appendChild(doc.createTextNode(t));
          return;
        }
        if (node.nodeType !== 1) return;
        var tag = node.nodeName;
        if (node.classList && node.classList.contains('blockcode')) {
          var lis = node.querySelectorAll('li');
          var codeTxt = lis.length
            ? Array.prototype.map.call(lis, function (li) { return li.textContent.replace(/\s+$/, ''); }).join('\n')
            : node.textContent.trim();
          var pre = doc.createElement('pre');
          var cd = doc.createElement('code');
          cd.textContent = codeTxt;
          pre.appendChild(cd);
          parent.appendChild(pre);
          return;
        }
        if (tag === 'IMG') {
          if (node.getAttribute('data-emoji')) {
            var ec = node.getAttribute('data-emoji');
            var em = doc.createElement('img');
            em.className = 'emoji';
            em.setAttribute('data-emoji', ec);
            em.setAttribute('src', 'index.php?r=emoji&c=' + encodeURIComponent(ec));
            em.setAttribute('alt', ':' + ec + ':');
            parent.appendChild(em);
            return;
          }
          var alt = (node.getAttribute('alt') || '').trim().replace(/[\[\]]/g, '').slice(0, 80);
          var cands = ['data-original', 'data-src', 'zoomfile', 'file', 'src'];
          var raw = '';
          cands.forEach(function (a) {
            var v = (node.getAttribute(a) || '').trim();
            if (!raw && v && !isPlaceholderImg(v)) raw = v;
          });
          if (!raw) { parent.appendChild(pasteFailBox('图片地址不完整')); return; }
          if (sameOriginAttachment(raw)) {
            var keep = doc.createElement('img');
            keep.setAttribute('src', raw);
            keep.setAttribute('alt', alt);
            parent.appendChild(keep);
            return;
          }
          var abs = /^data:image\//i.test(raw) ? '' : resolveAbsUrl(raw, base);
          if (!/^https?:\/\//i.test(abs)) {
            parent.appendChild(pasteFailBox('图片未能转存（地址不完整）· 可重新复制含图正文'));
            return;
          }
          var wid = 'p' + (++extSeq) + '-' + (++jobSeq);
          var wait = doc.createElement('span');
          wait.className = 'ext-wait';
          wait.setAttribute('contenteditable', 'false');
          wait.setAttribute('data-ext-id', wid);
          wait.setAttribute('data-src', abs);
          wait.setAttribute('data-alt', alt);
          wait.textContent = '正在抓取图片并转存…';
          jobs.push({ id: wid, url: abs, alt: alt });
          parent.appendChild(wait);
          return;
        }
        if (tag === 'BR') { parent.appendChild(doc.createElement('br')); return; }
        if (tag === 'HR') { parent.appendChild(doc.createElement('hr')); return; }
        if (tag === 'B' || tag === 'STRONG') {
          var b = doc.createElement('strong'); walkChildren(node, b);
          if (b.textContent.trim() || b.querySelector('img')) parent.appendChild(b);
          return;
        }
        if (tag === 'I' || tag === 'EM') {
          var i = doc.createElement('em'); walkChildren(node, i);
          if (i.textContent.trim() || i.querySelector('img')) parent.appendChild(i);
          return;
        }
        if (tag === 'S' || tag === 'DEL' || tag === 'STRIKE') {
          var s = doc.createElement('s'); walkChildren(node, s);
          if (s.textContent.trim() || s.querySelector('img')) parent.appendChild(s);
          return;
        }
        if (tag === 'U' || tag === 'INS') {
          var u = doc.createElement('u'); walkChildren(node, u);
          if (u.textContent.trim() || u.querySelector('img')) parent.appendChild(u);
          return;
        }
        if (tag === 'CODE') {
          var c = doc.createElement('code');
          c.textContent = node.textContent || '';
          parent.appendChild(c);
          return;
        }
        if (tag === 'PRE') {
          var p2 = doc.createElement('pre');
          var c2 = doc.createElement('code');
          c2.textContent = preTextOf(node);
          p2.appendChild(c2);
          parent.appendChild(p2);
          return;
        }
        if (tag === 'H1' || tag === 'H2' || tag === 'H3' || tag === 'H4' || tag === 'H5' || tag === 'H6') {
          var h = doc.createElement(tag.toLowerCase());
          walkChildren(node, h);
          if (h.textContent.trim() || h.querySelector('img')) parent.appendChild(h);
          return;
        }
        if (tag === 'BLOCKQUOTE') {
          var q = doc.createElement('blockquote'); walkChildren(node, q);
          if (q.textContent.trim() || q.querySelector('img,p,ul,ol')) parent.appendChild(q);
          return;
        }
        if (tag === 'UL' || tag === 'OL') {
          var l = doc.createElement(tag.toLowerCase()); walkChildren(node, l);
          parent.appendChild(l);
          return;
        }
        if (tag === 'LI') {
          var li = doc.createElement('li'); walkChildren(node, li);
          if (li.textContent.trim() || li.querySelector('img')) parent.appendChild(li);
          return;
        }
        if (tag === 'TABLE' || tag === 'THEAD' || tag === 'TBODY' || tag === 'TFOOT' || tag === 'TR' || tag === 'TD' || tag === 'TH') {
          var te = doc.createElement(tag === 'TFOOT' ? 'tbody' : tag.toLowerCase());
          walkChildren(node, te);
          if (tag === 'TABLE') {
            if (te.querySelector('tr')) parent.appendChild(te);
          } else {
            parent.appendChild(te);
          }
          return;
        }
        if (tag === 'A') {
          var rawHref = (node.getAttribute('href') || '').trim();
          if (!rawHref || /^(javascript|vbscript|data):/i.test(rawHref) || /^#/.test(rawHref)
            || /attachment\.php|mod=attachment/i.test(rawHref)) {
            walkChildren(node, parent);
            return;
          }
          var href = /^(https?:|mailto:|tel:)/i.test(rawHref) ? rawHref : resolveAbsUrl(rawHref, base);
          if (!/^(https?:|mailto:|tel:)/i.test(href)) { walkChildren(node, parent); return; }
          var a = doc.createElement('a');
          a.setAttribute('href', href);
          if (/^https?:/i.test(href)) {
            a.setAttribute('target', '_blank');
            a.setAttribute('rel', 'noopener nofollow');
          }
          walkChildren(node, a);
          if (a.textContent.trim() || a.querySelector('img')) parent.appendChild(a);
          return;
        }
        if (tag === 'P') {
          var pp = doc.createElement('p'); walkChildren(node, pp);
          if (pp.textContent.trim() || pp.querySelector('img,.img-fail,.ext-wait')) parent.appendChild(pp);
          return;
        }
        if (tag === 'DIV') {
          if (node.querySelector('p,div,ul,ol,blockquote,table,pre,h1,h2,h3,h4,h5,h6')) {
            walkChildren(node, parent);
            return;
          }
          if (!node.textContent.trim() && !node.querySelector('img')) return;
          var pd = doc.createElement('p'); walkChildren(node, pd);
          if (pd.textContent.trim() || pd.querySelector('img,.img-fail,.ext-wait')) parent.appendChild(pd);
          return;
        }
        // 其它标签（span/font/section/small/center 等）：剥掉标签保留内容
        walkChildren(node, parent);
      }

      walkChildren(root, out);

      // 把散落的行内节点收进 <p>；顶层块级节点保持原样
      var kids = Array.prototype.slice.call(out.childNodes);
      out.innerHTML = '';
      var run = [];
      function flushRun() {
        if (!run.length) return;
        var hasContent = run.some(function (n) {
          return (n.nodeType === 1 && n.nodeName !== 'BR') || (n.nodeType === 3 && n.data.trim());
        });
        if (!hasContent) { run = []; return; }
        var p = doc.createElement('p');
        run.forEach(function (n) { p.appendChild(n); });
        while (p.lastChild && p.lastChild.nodeName === 'BR') p.removeChild(p.lastChild);
        if (p.textContent.trim() || p.querySelector('img,.img-fail,.ext-wait')) out.appendChild(p);
        run = [];
      }
      kids.forEach(function (n) {
        if (n.nodeType === 1 && /^(P|H1|H2|H3|H4|H5|H6|BLOCKQUOTE|UL|OL|PRE|HR|TABLE)$/.test(n.nodeName)) {
          flushRun();
          if (n.nodeName === 'P' && !n.textContent.trim() && !n.querySelector('img,.img-fail,.ext-wait,br')) return;
          out.appendChild(n);
          return;
        }
        run.push(n);
      });
      flushRun();
      // 去掉尾部空段落
      while (out.lastChild && out.lastChild.nodeName === 'P'
        && !out.lastChild.textContent.trim() && !out.lastChild.querySelector('img,.img-fail,.ext-wait')) {
        out.removeChild(out.lastChild);
      }
      return { html: out.innerHTML, jobs: jobs };
    }

    /** 连续两次回车形成的多段文本：按段落插入；单行/无空行时保持行内换行 */
    function insertPlainText(text) {
      text = String(text || '').replace(/\r\n?/g, '\n');
      if (text === '') return;
      if (/\n[ \t]*\n/.test(text)) {
        var paras = text.split(/\n[ \t]*\n+/).filter(function (p) { return p.trim() !== ''; });
        var html = paras.map(function (p) { return '<p>' + escHtml(p).replace(/\n/g, '<br>') + '</p>'; }).join('');
        insertHtml(html || '<br>');
      } else {
        insertHtml(escHtml(text).replace(/\n/g, '<br>'));
      }
      updateCount();
    }

    /* 粘贴：图片文件走上传，HTML 走清洗 + 外链图抓取转存，纯文本保留原样 */
    rich.addEventListener('paste', function (ev) {
      var dt = ev.clipboardData;
      if (!dt) return;
      var files = [];
      if (dt.items) {
        Array.prototype.forEach.call(dt.items, function (it) {
          if (it.kind === 'file' && /^image\//.test(it.type)) {
            var f = it.getAsFile();
            if (f) files.push(f);
          }
        });
      }
      if (files.length) {
        ev.preventDefault();
        saveRange();
        files.forEach(function (f) { upload(f, true); });
        return;
      }
      var html = '';
      var plain = '';
      try { html = dt.getData('text/html') || ''; } catch (e) { html = ''; }
      try { plain = dt.getData('text/plain') || ''; } catch (e) { plain = ''; }
      if (html && html.trim()) {
        ev.preventDefault();
        var res = sanitizePastedHtml(html);
        var hasHtml = res && res.html && (res.html.replace(/<[^>]*>/g, '').trim()
          || /<(img|hr|table|pre|ul|ol|blockquote)\b/i.test(res.html));
        if (hasHtml) {
          saveRange();
          insertHtml(res.html);
          updateCount();
          syncSrc();
          if (res.jobs && res.jobs.length) {
            toast('已粘贴：正文已清洗，正在转存 ' + res.jobs.length + ' 张图片…', 'info');
            runImgJobs(res.jobs);
          } else {
            toast('已粘贴：正文已清洗', 'ok');
          }
          return;
        }
      }
      ev.preventDefault();
      if (!plain) return;
      insertPlainText(plain);
      syncSrc();
    });

    /* 拖拽上传 */
    rich.addEventListener('dragover', function (ev) {
      if (ev.dataTransfer && ev.dataTransfer.types && Array.prototype.indexOf.call(ev.dataTransfer.types, 'Files') > -1) {
        ev.preventDefault();
        root.classList.add('is-drop');
      }
    });
    rich.addEventListener('dragleave', function () { root.classList.remove('is-drop'); });
    rich.addEventListener('drop', function (ev) {
      var dt = ev.dataTransfer;
      if (!dt || !dt.files || !dt.files.length) return;
      ev.preventDefault();
      root.classList.remove('is-drop');
      saveRange();
      Array.prototype.forEach.call(dt.files, function (f) {
        upload(f, /^image\//.test(f.type));
      });
    });

    /* 上传 */
    var list = root.querySelector('[data-attach-list]');
    var idsBox = root.querySelector('[data-attach-ids]');

    function rememberId(id) {
      if (!idsBox) return;
      var hid = doc.createElement('input');
      hid.type = 'hidden';
      hid.name = 'attachment_ids[]';
      hid.value = id;
      idsBox.appendChild(hid);
    }

    function upload(file, isImage) {
      if (file.size > maxMb * 1024 * 1024) {
        toast('「' + file.name + '」超过 ' + maxMb + ' MB 上限，请压缩后再传', 'err');
        return;
      }
      var tip = doc.createElement('span');
      tip.className = 'attach-item uploading';
      tip.textContent = file.name + ' · 上传中…';
      if (list) list.appendChild(tip);

      var fd = new FormData();
      fd.append('_csrf', csrf());
      fd.append('file', file);

      fetch('index.php?r=attachment.upload', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.text().then(function (t) { return { code: r.status, text: t }; }); })
        .then(function (res) {
          var data = null;
          try { data = JSON.parse(res.text); } catch (e) { data = null; }
          if (!data) {
            var why = res.code === 401 || res.code === 302
              ? '登录状态已失效，请刷新页面重新登录后再上传'
              : '上传失败（服务器返回异常，HTTP ' + res.code + '）';
            toast(why, 'err');
            return;
          }
          if (!data.ok) { toast(data.error || '上传失败', 'err'); return; }
          rememberId(data.id);
          var rawName = String(data.name || file.name || '附件');
          var mdName = rawName.replace(/[\[\]]/g, '').slice(0, 80) || '附件';
          if (mode === 'source') {
            insertSourceText((isImage ? '![' + mdName + '](' : '[' + mdName + '](') + data.url + ')');
            toast(isImage ? '图片已插入源码' : '附件已插入源码', 'ok');
            return;
          }
          var name = escHtml(rawName);
          if (isImage) {
            insertHtml('<img src="' + data.url + '" alt="' + name.replace(/"/g, '&quot;') + '">');
          } else {
            insertHtml('<a class="attach-chip" contenteditable="false" href="' + data.url + '" data-att="' + data.id + '">'
              + name + '</a>&nbsp;');
          }
          syncSrc();
          toast(isImage ? '图片已插入' : '附件已插入', 'ok');
        })
        .catch(function () { toast('上传失败，请检查网络后重试', 'err'); })
        .then(function () { if (tip.parentNode) tip.parentNode.removeChild(tip); });
    }

    var imgInput = root.querySelector('[data-image-file]');
    if (imgInput) {
      imgInput.addEventListener('change', function () {
        Array.prototype.forEach.call(imgInput.files, function (f) { upload(f, true); });
        imgInput.value = '';
      });
    }
    var fileInput = root.querySelector('[data-attach-file]');
    if (fileInput) {
      fileInput.addEventListener('change', function () {
        Array.prototype.forEach.call(fileInput.files, function (f) { upload(f, /^image\//.test(f.type)); });
        fileInput.value = '';
      });
    }

    /* --------------------------------------------------- 图片位置工具条
     *
     * Markdown 没有「对齐 / 宽度」语法，所以图片的位置参数落在尾部的花括号里：
     *     ![alt](url){align=center width=60}
     * 渲染层把它变成 img[data-align][data-width]（服务端只认白名单值）。
     *
     * 编辑时点一下图片就弹出小工具条：左/中/右、25–100%、上移/下移、删除。
     * 工具条本身不进正文 DOM，改动直接写回 img 的 data-*，提交时由序列化器带回
     * Markdown，所以「所见即所得」和「存下来还是 Markdown」都不破。
     */
    var imgTool = null;
    var imgCur = null;

    function blockOf(el) {
      while (el && el.parentNode && el.parentNode !== rich && !isBlock(el)) el = el.parentNode;
      return el;
    }

    function ensureImgTool() {
      if (imgTool) return imgTool;
      var wrap = root.querySelector('.editor-wrap');
      if (!wrap) return null;
      imgTool = doc.createElement('div');
      imgTool.className = 'img-tool';
      imgTool.setAttribute('data-img-tool', '');
      imgTool.innerHTML =
        '<button type="button" data-img-align="left" title="左对齐">左</button>' +
        '<button type="button" data-img-align="center" title="居中">中</button>' +
        '<button type="button" data-img-align="right" title="右对齐">右</button>' +
        '<span class="tdiv"></span>' +
        '<select data-img-width title="宽度（占正文宽度）">' +
        '<option value="25">25%</option><option value="50">50%</option>' +
        '<option value="75">75%</option><option value="100">100%</option></select>' +
        '<span class="tdiv"></span>' +
        '<button type="button" data-img-move="-1" title="上移">↑</button>' +
        '<button type="button" data-img-move="1" title="下移">↓</button>' +
        '<button type="button" data-img-del="1" title="删除图片" class="danger">×</button>';
      wrap.appendChild(imgTool);

      // 按钮按下时不要抢走编辑区焦点；<select> 必须保留默认行为才能展开
      imgTool.addEventListener('mousedown', function (ev) {
        if (ev.target.nodeName !== 'SELECT') ev.preventDefault();
      });

      imgTool.addEventListener('click', function (ev) {
        var b = ev.target.closest ? ev.target.closest('button') : null;
        if (!b || !imgCur) return;
        if (b.hasAttribute('data-img-align')) {
          var al = b.getAttribute('data-img-align');
          var cur = imgCur;
          if (al === 'left') cur.removeAttribute('data-align');
          else cur.setAttribute('data-align', al);
          syncSrc();
          showImgTool(cur);
          return;
        }
        if (b.hasAttribute('data-img-move')) {
          moveImg(parseInt(b.getAttribute('data-img-move'), 10) || 0);
          return;
        }
        if (b.hasAttribute('data-img-del')) {
          var img = imgCur;
          var block = blockOf(img);
          img.parentNode.removeChild(img);
          if (block && block !== img && block.parentNode && !block.textContent.trim() && !block.querySelector('img')) {
            block.parentNode.removeChild(block);
          }
          hideImgTool();
          syncSrc();
        }
      });

      imgTool.addEventListener('change', function (ev) {
        if (!ev.target.matches || !ev.target.matches('[data-img-width]') || !imgCur) return;
        var v = parseInt(ev.target.value, 10) || 100;
        if (v >= 100) {
          imgCur.removeAttribute('data-width');
          imgCur.style.width = '';
        } else {
          imgCur.setAttribute('data-width', String(v));
          imgCur.style.width = v + '%';
        }
        syncSrc();
        // 宽度变了，图片高度跟着变，工具条位置要重算
        if (window.requestAnimationFrame) window.requestAnimationFrame(function () { placeImgTool(imgCur); });
        else placeImgTool(imgCur);
      });

      return imgTool;
    }

    function placeImgTool(img) {
      if (!imgTool || !img || !img.parentNode) return;
      var wrap = root.querySelector('.editor-wrap');
      if (!wrap) return;
      var wr = wrap.getBoundingClientRect();
      var ir = img.getBoundingClientRect();
      imgTool.style.visibility = 'hidden';
      imgTool.classList.add('on');
      var tw = imgTool.offsetWidth;
      var th = imgTool.offsetHeight;
      var left = ir.left - wr.left;
      left = Math.max(4, Math.min(left, wrap.clientWidth - tw - 4));
      var top = ir.top - wr.top - th - 6;
      // 图片贴着编辑区顶部时，放到图片内部上方，避免被 .editor 的 overflow:hidden 切掉
      if (top < 0) top = Math.max(4, ir.top - wr.top + 4);
      imgTool.style.left = Math.round(left) + 'px';
      imgTool.style.top = Math.round(top) + 'px';
      imgTool.style.visibility = '';
    }

    function showImgTool(img) {
      if (!ensureImgTool()) return;
      if (imgCur && imgCur !== img) imgCur.classList.remove('is-sel');
      imgCur = img;
      img.classList.add('is-sel');
      var al = (img.getAttribute('data-align') || 'left').toLowerCase();
      Array.prototype.forEach.call(imgTool.querySelectorAll('[data-img-align]'), function (b) {
        b.classList.toggle('on', b.getAttribute('data-img-align') === al);
      });
      var sel = imgTool.querySelector('[data-img-width]');
      if (sel) {
        Array.prototype.forEach.call(sel.querySelectorAll('option[data-custom]'), function (o) { o.parentNode.removeChild(o); });
        var w = parseInt(img.getAttribute('data-width') || '', 10);
        if (w >= 10 && w < 100) {
          var opt = sel.querySelector('option[value="' + w + '"]');
          if (!opt) {
            opt = doc.createElement('option');
            opt.value = String(w);
            opt.textContent = w + '%';
            opt.setAttribute('data-custom', '1');
            sel.appendChild(opt);
          }
          sel.value = String(w);
        } else {
          sel.value = '100';
        }
      }
      placeImgTool(img);
    }

    function hideImgTool() {
      if (imgTool) imgTool.classList.remove('on');
      if (imgCur) imgCur.classList.remove('is-sel');
      imgCur = null;
    }

    function moveImg(dir) {
      if (!imgCur || !dir) return;
      var block = blockOf(imgCur);
      if (!block || !block.parentNode) return;
      var sib = dir < 0 ? block.previousElementSibling : block.nextElementSibling;
      // 跳过空段落：否则点一次「上移」看起来没反应
      while (sib && sib.nodeName === 'P' && !sib.textContent.trim() && !sib.querySelector('img')) {
        sib = dir < 0 ? sib.previousElementSibling : sib.nextElementSibling;
      }
      if (!sib) return;
      if (dir < 0) block.parentNode.insertBefore(block, sib);
      else block.parentNode.insertBefore(sib, block);
      syncSrc();
      placeImgTool(imgCur);
      imgCur.classList.add('is-sel');
    }

    /* --------------------------------------------------- 表格行列工具条
     * 点任意单元格弹出：上/下插行、左/右插列、删行、删列、删表。
     * 和图片工具条一样，改动直接落在 DOM 上，提交时由 tableMd() 还原成 Markdown。
     */
    var tblTool = null;
    var tblCell = null;
    var tblTable = null;

    function newCell(row) {
      var cell = doc.createElement(row.parentNode && row.parentNode.nodeName === 'THEAD' ? 'th' : 'td');
      cell.appendChild(doc.createElement('br'));
      return cell;
    }

    function addTblRow(before) {
      if (!tblCell || !tblCell.parentNode || !tblTable) return;
      var row = tblCell.parentNode;
      var tr = doc.createElement('tr');
      for (var i = 0; i < row.cells.length; i++) tr.appendChild(newCell(row));
      // 插在同一段（thead/tbody）里，避免把 <tr> 塞到 <table> 与 <tbody> 之间
      row.parentNode.insertBefore(tr, before ? row : row.nextSibling);
      syncSrc();
      showTblTool(tr.cells[0] || tblCell);
    }

    function addTblCol(before) {
      if (!tblCell || !tblTable) return;
      var idx = tblCell.cellIndex;
      if (idx < 0) return;
      Array.prototype.forEach.call(tblTable.rows, function (row) {
        var cell = newCell(row);
        row.insertBefore(cell, before ? row.cells[idx] : (row.cells[idx + 1] || null));
      });
      syncSrc();
      if (tblCell.parentNode && tblCell.parentNode.cells[idx]) showTblTool(tblCell.parentNode.cells[idx]);
    }

    function delTblRow() {
      if (!tblCell || !tblCell.parentNode || !tblTable) return;
      if (tblTable.rows.length <= 1) { toast('表格至少要保留一行', 'warn'); return; }
      var row = tblCell.parentNode;
      var next = row.nextElementSibling || row.previousElementSibling;
      row.parentNode.removeChild(row);
      syncSrc();
      if (next && (next.nodeName === 'TD' || next.nodeName === 'TH') && next.parentNode) showTblTool(next);
      else hideTblTool();
    }

    function delTblCol() {
      if (!tblCell || !tblTable) return;
      var idx = tblCell.cellIndex;
      var cols = tblTable.rows[0] ? tblTable.rows[0].cells.length : 0;
      if (idx < 0 || cols <= 1) { toast('表格至少要保留一列', 'warn'); return; }
      var next = null;
      Array.prototype.forEach.call(tblTable.rows, function (row) {
        if (!next) next = row.cells[idx + 1] || row.cells[idx - 1];
        row.deleteCell(idx);
      });
      syncSrc();
      if (next && next.parentNode) showTblTool(next);
      else hideTblTool();
    }

    function delTbl() {
      if (!tblTable || !tblTable.parentNode) return;
      tblTable.parentNode.removeChild(tblTable);
      hideTblTool();
      syncSrc();
      updateCount();
    }

    function ensureTblTool() {
      if (tblTool) return tblTool;
      var wrap = root.querySelector('.editor-wrap');
      if (!wrap) return null;
      tblTool = doc.createElement('div');
      tblTool.className = 'tbl-tool';
      tblTool.setAttribute('data-tbl-tool', '');
      tblTool.innerHTML =
        '<button type="button" data-tbl-row="-1" title="上方插入行">↑行</button>' +
        '<button type="button" data-tbl-row="1" title="下方插入行">↓行</button>' +
        '<button type="button" data-tbl-col="-1" title="左侧插入列">←列</button>' +
        '<button type="button" data-tbl-col="1" title="右侧插入列">→列</button>' +
        '<span class="tdiv"></span>' +
        '<button type="button" data-tbl-del-row title="删除当前行">删行</button>' +
        '<button type="button" data-tbl-del-col title="删除当前列">删列</button>' +
        '<button type="button" data-tbl-del title="删除整张表格" class="danger">删表</button>';
      wrap.appendChild(tblTool);

      tblTool.addEventListener('mousedown', function (ev) { ev.preventDefault(); });
      tblTool.addEventListener('click', function (ev) {
        var b = ev.target.closest ? ev.target.closest('button') : null;
        if (!b || !tblCell) return;
        if (b.hasAttribute('data-tbl-row')) addTblRow(b.getAttribute('data-tbl-row') === '-1');
        else if (b.hasAttribute('data-tbl-col')) addTblCol(b.getAttribute('data-tbl-col') === '-1');
        else if (b.hasAttribute('data-tbl-del-row')) delTblRow();
        else if (b.hasAttribute('data-tbl-del-col')) delTblCol();
        else if (b.hasAttribute('data-tbl-del')) delTbl();
      });
      return tblTool;
    }

    function placeTblTool(cell) {
      if (!tblTool || !cell || !cell.parentNode) return;
      var wrap = root.querySelector('.editor-wrap');
      if (!wrap) return;
      var wr = wrap.getBoundingClientRect();
      var cr = cell.getBoundingClientRect();
      tblTool.style.visibility = 'hidden';
      tblTool.classList.add('on');
      var tw = tblTool.offsetWidth;
      var th = tblTool.offsetHeight;
      var left = cr.left - wr.left;
      left = Math.max(4, Math.min(left, wrap.clientWidth - tw - 4));
      var top = cr.top - wr.top - th - 6;
      if (top < 0) top = Math.max(4, cr.top - wr.top + 4);
      tblTool.style.left = Math.round(left) + 'px';
      tblTool.style.top = Math.round(top) + 'px';
      tblTool.style.visibility = '';
    }

    function showTblTool(cell) {
      if (!ensureTblTool()) return;
      if (tblCell && tblCell !== cell) tblCell.classList.remove('is-sel');
      tblCell = cell;
      tblTable = cell.closest ? cell.closest('table[data-md-table]') : null;
      cell.classList.add('is-sel');
      hideImgTool();
      placeTblTool(cell);
    }

    function hideTblTool() {
      if (tblTool) tblTool.classList.remove('on');
      if (tblCell) tblCell.classList.remove('is-sel');
      tblCell = null;
      tblTable = null;
    }

    if (root.querySelector('.editor-wrap')) {
      rich.addEventListener('click', function (ev) {
        var cell = ev.target.closest ? ev.target.closest('td,th') : null;
        if (ev.target && ev.target.nodeName === 'IMG') {
          ev.preventDefault();
          showImgTool(ev.target);
          hideTblTool();
        } else if (cell && rich.contains(cell)) {
          showTblTool(cell);
          hideImgTool();
        } else if (!ev.target.closest
          || (!ev.target.closest('[data-img-tool]') && !ev.target.closest('[data-tbl-tool]'))) {
          hideImgTool();
          hideTblTool();
        }
      });
      // 滚动 / 缩放后绝对定位会跟所选元素错位，直接收起，重新点一下即可
      function hideTools() { hideImgTool(); hideTblTool(); }
      rich.addEventListener('scroll', hideTools);
      doc.addEventListener('scroll', hideTools, true);
      window.addEventListener('resize', hideTools);
      // 点到编辑区/工具条以外就收起（点另一张图/单元格时交给 rich 的 click 重新定位）
      doc.addEventListener('mousedown', function (ev) {
        if (imgTool && imgTool.classList.contains('on')) {
          if (!imgTool.contains(ev.target) && !(ev.target.nodeName === 'IMG' && rich.contains(ev.target))) {
            hideImgTool();
          }
        }
        if (tblTool && tblTool.classList.contains('on')) {
          var cell = ev.target.closest ? ev.target.closest('td,th') : null;
          if (!tblTool.contains(ev.target) && !(cell && rich.contains(cell))) hideTblTool();
        }
      });
      doc.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape') hideTools();
      });
      // 表格里 Tab / Shift+Tab 在单元格之间移动，不再往正文插制表符
      rich.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Tab') return;
        var cell = ev.target && ev.target.closest ? ev.target.closest('td,th') : null;
        if (!cell || !rich.contains(cell)) return;
        var cells = Array.prototype.slice.call(rich.querySelectorAll('table[data-md-table] td,table[data-md-table] th'));
        var i = cells.indexOf(cell);
        var next = cells[i + (ev.shiftKey ? -1 : 1)];
        if (!next) return;
        ev.preventDefault();
        var rng = doc.createRange();
        rng.selectNodeContents(next);
        rng.collapse(true);
        var sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(rng);
        savedRange = rng.cloneRange();
        showTblTool(next);
      });
    }

    /* 提交：把富文本还原成 Markdown；存草稿允许正文为空 */
    if (form) {
      form.addEventListener('submit', function (ev) {
        var md = syncSrc();
        var submitter = ev.submitter || null;
        var isDraft = submitter && submitter.id === 'save-draft';
        if (md.trim() === '' && !isDraft) {
          ev.preventDefault();
          toast('正文还是空的，写点内容再发布', 'warn');
          if (mode === 'source') focusSrc(); else rich.focus();
        }
      });
    }

    /* 快捷键 */
    rich.addEventListener('keydown', function (ev) {
      if (!(ev.ctrlKey || ev.metaKey)) return;
      var k = ev.key.toLowerCase();
      if (k === 'b') { ev.preventDefault(); doc.execCommand('bold'); updateCount(); }
      else if (k === 'i') { ev.preventDefault(); doc.execCommand('italic'); updateCount(); }
      else if (k === 'y') { ev.preventDefault(); doc.execCommand('redo'); updateCount(); }
      else if (k === 'enter') {
        ev.preventDefault();
        if (!form) return;
        if (form.requestSubmit) form.requestSubmit();
        else form.submit();
      }
    });

    // 初始化：整理回填 DOM（表格拆包/回复可见标记），标记初始模式，再同步一次
    root.classList.add('is-rich');
    adaptRich();
    syncSrc();
  }

  Array.prototype.forEach.call(doc.querySelectorAll('[data-editor]'), initEditor);

  /* ------------------------------------- 付费内容区块：插入图片 / 附件
   *
   * 这块不在富文本编辑器内部（是编辑器下方的独立 textarea），所以不能复用
   * initEditor 里的 upload()。单独走一遍：上传到同一个 attachment.upload，
   * 成功后把 Markdown 插进 textarea，并把 id 记进 attachment_ids[] ——
   * 不记的话附件挂不到楼层上，买的人点开是 404。
   */
  function initPayBox() {
    var areas = doc.querySelectorAll('.pay-new textarea[name="coin_pay_text"]');
    if (!areas.length) return;

    Array.prototype.forEach.call(areas, function (area) {
      var box = area.closest('.pay-new');
      var form = area.closest('form');
      if (!box || !form) return;
      var list = box.querySelector('[data-pay-atts]');

      function insert(text) {
        var s = area.selectionStart;
        var e = area.selectionEnd;
        if (typeof s !== 'number') { s = area.value.length; e = s; }
        var before = area.value.slice(0, s);
        var after = area.value.slice(e);
        // 前后留空行：Markdown 里图片/附件和上一段贴在一起会变成同一段落
        var lead = (before === '' || /\n\n$/.test(before)) ? '' : '\n\n';
        area.value = before + lead + text + '\n\n' + after.replace(/^\n+/, '');
        var pos = (before + lead + text).length;
        area.selectionStart = area.selectionEnd = pos;
        area.focus();
      }

      function remember(id) {
        var hid = doc.createElement('input');
        hid.type = 'hidden';
        hid.name = 'attachment_ids[]';
        hid.value = id;
        form.appendChild(hid);
      }

      Array.prototype.forEach.call(box.querySelectorAll('[data-pay-upload]'), function (input) {
        input.addEventListener('change', function () {
          var isImage = input.getAttribute('data-pay-upload') === 'image';
          Array.prototype.forEach.call(input.files, function (f) {
            var chip = doc.createElement('span');
            chip.className = 'attach-item uploading';
            chip.textContent = f.name + ' · 上传中…';
            if (list) list.appendChild(chip);

            var fd = new FormData();
            fd.append('_csrf', csrf());
            fd.append('file', f);

            fetch('index.php?r=attachment.upload', { method: 'POST', body: fd, credentials: 'same-origin' })
              .then(function (r) { return r.text().then(function (t) { return { code: r.status, text: t }; }); })
              .then(function (res) {
                var data = null;
                try { data = JSON.parse(res.text); } catch (e) { data = null; }
                if (!data || !data.ok) {
                  toast((data && data.error) || '上传失败，请检查登录状态后重试', 'err');
                  if (chip.parentNode) chip.parentNode.removeChild(chip);
                  return;
                }
                remember(data.id);
                var nm = (data.name || f.name || '附件').replace(/[\[\]]/g, '');
                insert(isImage ? '![' + nm + '](' + data.url + ')' : '[' + nm + '](' + data.url + ')');
                chip.className = 'attach-item';
                chip.textContent = nm + ' · 已插入';
              })
              .catch(function () {
                toast('上传失败，请检查网络后重试', 'err');
                if (chip.parentNode) chip.parentNode.removeChild(chip);
              });
          });
          input.value = '';
        });
      });
    });
  }

  initPayBox();

  /* ------------------------------------------- 后台：版块勾选「全选 / 清空」
   *
   * 只作用于同一段勾选网格（[data-scope-all] 的 field 决定选哪些 input）。
   * 纯锦上添花：脚本没跑起来时，逐个点也能完成同样的操作。
   */
  doc.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!t || !t.getAttribute) return;
    var field = t.getAttribute('data-scope-all') || t.getAttribute('data-scope-none');
    if (!field) return;
    ev.preventDefault();
    var on = t.hasAttribute('data-scope-all');
    Array.prototype.forEach.call(
      doc.querySelectorAll('input[name="' + field + '[]"]'),
      function (box) { box.checked = on; }
    );
  });

  /* --------------------------------------------------------- 存草稿 */
  var saveBtn = doc.getElementById('save-draft');
  if (saveBtn) {
    saveBtn.addEventListener('click', function () {
      var form = doc.getElementById('compose-form');
      if (!form) return;
      Array.prototype.forEach.call(form.querySelectorAll('[required]'), function (el) {
        el.removeAttribute('required');
      });
      var b = doc.createElement('input');
      b.type = 'hidden';
      b.name = 'action';
      b.value = 'draft';
      form.appendChild(b);
      // 走 submit 事件，确保编辑器把富文本同步进隐藏字段
      if (form.requestSubmit) form.requestSubmit(saveBtn);
      else form.submit();
    });
  }

  /* --------------------------------------------------------- 代码复制 */
  window.nuctalkCopyCode = function (btn) {
    var block = btn.closest ? btn.closest('.code-block') : null;
    var code = block ? block.querySelector('code') : null;
    if (!code) return;
    var text = code.textContent || '';
    var done = function () {
      var old = btn.textContent;
      btn.textContent = '已复制';
      setTimeout(function () { btn.textContent = old; }, 1400);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(done, function () { toast('复制失败，请手动选择', 'err'); });
      return;
    }
    var ta = doc.createElement('textarea');
    ta.value = text;
    ta.style.position = 'fixed';
    ta.style.opacity = '0';
    doc.body.appendChild(ta);
    ta.select();
    try { doc.execCommand('copy'); done(); } catch (e) { toast('复制失败', 'err'); }
    doc.body.removeChild(ta);
  };

  /* --------------------------------------------------------- 验证码 */
  doc.addEventListener('click', function (ev) {
    var t = ev.target;
    // 点图片或「换一张」都重新拉一张新图。
    // new=1 是关键：服务端只有看到它才会换掉 session 里的码，
    // 否则刷新图片拿到的还是同一个码（v0.13.9 之前就是这样，点了像没反应）。
    var isImg = t.matches && t.matches('[data-cap-img]');
    var btn = t.closest ? t.closest('[data-cap-refresh]') : null;
    if (!isImg && !btn) return;
    var row = (isImg ? t : btn).closest('.cap-row');
    if (!row) return;
    var img = row.querySelector('[data-cap-img]');
    var scene = btn ? btn.getAttribute('data-cap-refresh') : (img ? (img.src.split('s=')[1] || 'login').split('&')[0] : 'login');
    ev.preventDefault();

    // 换码了，输入框里的旧答案必然不对，顺手清掉并聚焦
    var input = row.querySelector('.cap-input');
    if (input) {
      input.value = '';
      input.focus();
    }

    if (!img) {
      // 没有 GD 的主机是算术题：直接换一道新题（保持页面其他输入不动）
      var q = row.querySelector('.cap-q');
      if (!q) return;
      fetch('index.php?r=captcha&s=' + encodeURIComponent(scene) + '&new=1&format=json&t=' + Date.now(),
        { cache: 'no-store', credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) { if (d && d.q) q.textContent = d.q; })
        .catch(function () { /* 网络异常就算了，用户还能刷新页面 */ });
      return;
    }

    // 变淡 → 换图 → 恢复。强制一次重排，连续点击也能看到反馈
    img.classList.remove('is-loading');
    void img.offsetWidth;
    img.classList.add('is-loading');
    var done = function () {
      img.classList.remove('is-loading');
      img.onload = img.onerror = null;
    };
    img.onload = done;
    img.onerror = done;
    img.src = 'index.php?r=captcha&s=' + encodeURIComponent(scene) + '&new=1&t=' + Date.now();
  });

  /* --------------------------------------------------------- 下拉菜单 */
  doc.addEventListener('click', function (ev) {
    Array.prototype.forEach.call(doc.querySelectorAll('details.hmenu, details.mod-menu'), function (box) {
      if (!box.open) return;
      if (box.contains(ev.target)) return;
      box.open = false;
    });
  });
  doc.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Escape') return;
    Array.prototype.forEach.call(doc.querySelectorAll('details.hmenu, details.mod-menu'), function (box) {
      box.open = false;
    });
  });

  /* --------------------------------------------------------- 公告关闭
     关掉之后把「这一条公告」记到服务端会话里：本次登录期间不再出现，
     退出登录（会话销毁）后重新出现；站长改了公告文字，哈希变了也会重新出现。
     先隐藏再上报，点击手感不受网络影响。 */
  var ann = doc.getElementById('announcement');
  if (ann) {
    var annHash = ann.getAttribute('data-ann-hash') || '';
    var annClose = ann.querySelector('button');
    if (annClose) annClose.addEventListener('click', function () {
      ann.style.display = 'none';
      if (!annHash) return;
      fetch('index.php?r=announcement.dismiss&k=' + encodeURIComponent(annHash), { credentials: 'same-origin' })
        .catch(function () {});
    });
  }
  /* ----------------------------------------------------- 头像裁剪上传
     选图后先在 256×256 画布上调整（拖动平移、滑杆缩放），
     点「用这张」才真正上传裁好的正方形。
     为什么不直接传原图：服务器只在正中间切一刀，用户的构图经常被切歪，
     而「调整」这件事必须让用户自己看见才算数。 */
  (function avatarCropper() {
    var form = doc.querySelector('[data-avcrop]');
    if (!form) return;
    var fileInput = form.querySelector('[data-avcrop-file]');
    var box = form.querySelector('[data-avcrop-box]');
    var canvas = form.querySelector('[data-avcrop-canvas]');
    var zoom = form.querySelector('[data-avcrop-zoom]');
    var useBtn = form.querySelector('[data-avcrop-use]');
    var cancelBtn = form.querySelector('[data-avcrop-cancel]');
    if (!fileInput || !box || !canvas) return;

    var SIZE = 256;
    var ctx = canvas.getContext('2d');
    var img = null;
    var baseScale = 1;
    var scale = 1;
    var offX = 0;
    var offY = 0;
    var dragging = false;
    var lastX = 0;
    var lastY = 0;

    function draw() {
      ctx.clearRect(0, 0, SIZE, SIZE);
      ctx.fillStyle = '#fff';
      ctx.fillRect(0, 0, SIZE, SIZE);
      if (!img) return;
      var w = img.width * baseScale * scale;
      var h = img.height * baseScale * scale;
      ctx.drawImage(img, (SIZE - w) / 2 + offX, (SIZE - h) / 2 + offY, w, h);
    }

    function clampOffset() {
      var w = img.width * baseScale * scale;
      var h = img.height * baseScale * scale;
      var maxX = Math.max(0, (w - SIZE) / 2);
      var maxY = Math.max(0, (h - SIZE) / 2);
      offX = Math.min(maxX, Math.max(-maxX, offX));
      offY = Math.min(maxY, Math.max(-maxY, offY));
    }

    fileInput.addEventListener('change', function () {
      var f = fileInput.files && fileInput.files[0];
      if (!f) return;
      if (!/^image\//.test(f.type)) { toast('请选择图片文件', 'err'); return; }
      var url = URL.createObjectURL(f);
      var im = new Image();
      im.onload = function () {
        img = im;
        baseScale = Math.max(SIZE / im.width, SIZE / im.height); // 先铺满，再让用户缩放
        scale = 1;
        offX = offY = 0;
        if (zoom) zoom.value = '100';
        box.hidden = false;
        // 内置头像网格有 13 个、三行高，会把裁剪区挤到弹层滚动区下面，
        // 用户选完图看不到任何变化，以为「没反应」。选图后先把网格收起，
        // 让裁剪区顶上来，再滚进视野。
        var card = form.closest('.modal-avatar');
        if (card) card.classList.add('cropping');
        clampOffset();
        draw();
        try { box.scrollIntoView({ block: 'nearest' }); } catch (e) { /* 老浏览器忽略 */ }
        URL.revokeObjectURL(url);
      };
      im.onerror = function () { toast('这张图片打不开，换一张试试', 'err'); };
      im.src = url;
    });

    if (zoom) {
      zoom.addEventListener('input', function () {
        if (!img) return;
        scale = Math.max(1, Math.min(3, parseInt(zoom.value, 10) / 100));
        clampOffset();
        draw();
      });
    }

    canvas.addEventListener('pointerdown', function (ev) {
      if (!img) return;
      dragging = true;
      lastX = ev.clientX;
      lastY = ev.clientY;
      canvas.setPointerCapture(ev.pointerId);
    });
    canvas.addEventListener('pointermove', function (ev) {
      if (!dragging || !img) return;
      // 画布是 256 逻辑像素，但显示尺寸可能不同，按比例换算拖动距离
      var ratio = SIZE / canvas.getBoundingClientRect().width;
      offX += (ev.clientX - lastX) * ratio;
      offY += (ev.clientY - lastY) * ratio;
      lastX = ev.clientX;
      lastY = ev.clientY;
      clampOffset();
      draw();
    });
    canvas.addEventListener('pointerup', function () { dragging = false; });
    canvas.addEventListener('pointercancel', function () { dragging = false; });

    if (cancelBtn) {
      cancelBtn.addEventListener('click', function () {
        box.hidden = true;
        img = null;
        fileInput.value = '';
        var card = form.closest('.modal-avatar');
        if (card) card.classList.remove('cropping');
      });
    }

    form.addEventListener('submit', function (ev) {
      if (!img) return; // 没选图就走原生提交（会提示选文件）
      ev.preventDefault();
      canvas.toBlob(function (blob) {
        if (!blob) { toast('裁剪失败，请重试', 'err'); return; }
        var fd = new FormData();
        var tk = form.querySelector('input[name="_csrf"]');
        if (tk) fd.append('_csrf', tk.value);
        fd.append('act', 'upload');
        fd.append('avatar_file', blob, 'avatar.jpg');
        if (useBtn) { useBtn.disabled = true; useBtn.textContent = '保存中…'; }
        fetch('index.php?r=user.avatar', { method: 'POST', body: fd, credentials: 'same-origin' })
          .then(function (r) {
            if (r.redirected || r.status === 302 || r.status === 200) { location.reload(); return; }
            throw new Error('bad status ' + r.status);
          })
          .catch(function () {
            if (useBtn) { useBtn.disabled = false; useBtn.textContent = '用这张'; }
            toast('上传失败，请检查网络后重试', 'err');
          });
      }, 'image/jpeg', 0.9);
    });
  })();

  /* ------------------------------------------------- 版块图标：选中态即时反馈 */
  /* 服务端只在渲染时给选中的 label 加 .on，用户点别的图标时类不会变，
     CSS 的 :has(input:checked) 能接住新浏览器，这里再手动同步一遍兜底。 */
  Array.prototype.forEach.call(doc.querySelectorAll('.icon-picker'), function (picker) {
    function syncIcons() {
      Array.prototype.forEach.call(picker.querySelectorAll('.icon-choice'), function (label) {
        var input = label.querySelector('input[type=radio]');
        if (input) label.classList.toggle('on', input.checked);
      });
    }
    picker.addEventListener('change', syncIcons);
    syncIcons();
  });

  /* ------------------------------------------------- 联系方式：点击弹小浮层 */
  /* 微信 / QQ 没有可跳转的地址，原来只能靠 title 悬停提示，要等一两秒才出来，
     手机上又根本没有 hover。改成点击弹浮层：显示完整值 + 一键复制。 */
  var ccPop = null, ccAnchor = null;

  function closeCcPop() {
    if (ccPop && ccPop.parentNode) ccPop.parentNode.removeChild(ccPop);
    ccPop = null;
    ccAnchor = null;
  }

  function openCcPop(anchor) {
    var label = anchor.getAttribute('data-cc-label') || '';
    var value = anchor.getAttribute('data-cc-value') || '';
    if (!value) return;
    closeCcPop();

    var el = doc.createElement('div');
    el.className = 'cc-pop';
    el.setAttribute('role', 'dialog');
    el.setAttribute('aria-label', label + ' 联系方式');

    var k = doc.createElement('span');
    k.className = 'k';
    k.textContent = label;

    var v = doc.createElement('span');
    v.className = 'v';
    v.textContent = value; // 一律 textContent，不拼 HTML

    var btn = doc.createElement('button');
    btn.type = 'button';
    btn.className = 'cp';
    btn.textContent = '复制';
    btn.addEventListener('click', function () {
      function done() {
        btn.textContent = '已复制';
        btn.classList.add('ok');
        setTimeout(function () { btn.textContent = '复制'; btn.classList.remove('ok'); }, 1400);
      }
      function fallback() {
        var ta = doc.createElement('textarea');
        ta.value = value;
        ta.style.position = 'fixed';
        ta.style.top = '-1000px';
        doc.body.appendChild(ta);
        ta.select();
        try { doc.execCommand('copy'); done(); } catch (e) { /* 复制失败就保持原文，用户还能手动选 */ }
        doc.body.removeChild(ta);
      }
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(value).then(done, fallback);
      } else {
        fallback();
      }
    });

    el.appendChild(k);
    el.appendChild(v);
    el.appendChild(btn);
    doc.body.appendChild(el);

    ccPop = el;
    ccAnchor = anchor;
    placeCcPop(anchor, el);
  }

  /** 浮层定位：优先图标下方，放不下就翻到上方，左右夹在视口内 */
  function placeCcPop(anchor, el) {
    if (!anchor || !el) return;
    var r = anchor.getBoundingClientRect();
    var pr = el.getBoundingClientRect();
    var left = r.left + r.width / 2 - pr.width / 2;
    left = Math.max(8, Math.min(left, window.innerWidth - pr.width - 8));
    var top = r.bottom + 6;
    if (top + pr.height > window.innerHeight - 8) top = r.top - pr.height - 6;
    el.style.left = left + 'px';
    el.style.top = Math.max(8, top) + 'px';
  }

  doc.addEventListener('click', function (ev) {
    var anchor = ev.target.closest ? ev.target.closest('.cc[data-cc-value]') : null;
    if (anchor) {
      ev.preventDefault();
      if (anchor === ccAnchor) { closeCcPop(); return; }
      openCcPop(anchor);
      return;
    }
    if (ccPop && !ccPop.contains(ev.target)) closeCcPop();
  });

  doc.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape' && ccPop) { closeCcPop(); return; }
    var t = ev.target;
    if ((ev.key === 'Enter' || ev.key === ' ') && t && t.classList
        && t.classList.contains('cc') && t.getAttribute('data-cc-value')) {
      ev.preventDefault();
      openCcPop(t);
    }
  });

  // 滚动和缩放时让浮层跟着图标走，而不是直接关掉：页面加载完图片撑开布局也会
  // 触发 scroll，那时关掉浮层，用户会以为"点了没反应"。
  window.addEventListener('scroll', function () { placeCcPop(ccAnchor, ccPop); }, true);
  window.addEventListener('resize', function () { placeCcPop(ccAnchor, ccPop); });

  /* ------------------------------------------------- 正文图片：页内查看 */
  /*
   * 原来的体验：正文图点一下就离开当前页（跳到 attachment.download 或新标签），
   * 看完还得按后退回来，楼层和阅读位置全丢。
   *
   * 现在点图在页内开一层看，不跳转：
   *   - 图本身是「展示版」（正文默认用缩小后的图），所以放大直接换成 &orig=1 的原图；
   *   - 右上角留一个「查看原图 / 新标签打开」的出口，想下载或另存的人不至于没路走；
   *   - Esc、点空白、点 × 都能关；打开时锁滚动，关掉恢复。
   * 只接管 .markdown-body 里的图，头像、表情、编辑器里的图一律不碰。
   */
  var lb = null;

  function lbAllowed(img) {
    if (!img || img.nodeName !== 'IMG') return false;
    if (img.closest('[contenteditable="true"]')) return false;
    if (img.classList.contains('avatar-img') || img.classList.contains('emoji')) return false;
    if (img.classList.contains('lb-emoji')) return false;
    return true;
  }

  /* 原图地址：附件图统一走 &orig=1；外链图本来就是原图 */
  function lbOrig(img) {
    var src = img.getAttribute('src') || '';
    var a = img.closest('a');
    var href = a ? (a.getAttribute('href') || '') : '';
    if (src.indexOf('attachment.download') !== -1) {
      return src.replace(/[&?]orig=1\b/, '').replace(/[&?]opt=1\b/, '')
                + (src.indexOf('?') === -1 ? '?' : '&') + 'orig=1';
    }
    if (href && /\.(png|jpe?g|gif|webp|avif|bmp|svg)(\?|#|$)/i.test(href)) return href;
    return src;
  }

  function lbBuild() {
    var box = doc.createElement('div');
    box.className = 'nt-lb';
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-modal', 'true');
    box.setAttribute('aria-label', '查看图片');
    box.innerHTML = '<div class="nt-lb-stage"><img alt=""></div>'
      + '<div class="nt-lb-bar">'
      + '<span class="nt-lb-name"></span>'
      + '<a class="nt-lb-orig" href="#" target="_blank" rel="noopener">查看原图</a>'
      + '<button class="nt-lb-x" type="button" aria-label="关闭">×</button>'
      + '</div>';
    doc.body.appendChild(box);

    box.addEventListener('click', function (ev) {
      var t = ev.target;
      if (t.classList.contains('nt-lb') || t.classList.contains('nt-lb-stage')
          || t.classList.contains('nt-lb-x')) {
        lbClose();
      }
    });
    return box;
  }

  function lbOpen(img) {
    if (!lb) lb = lbBuild();
    var full = lbOrig(img);
    var im = lb.querySelector('img');
    im.setAttribute('src', full);
    im.setAttribute('alt', img.getAttribute('alt') || '');
    var name = img.getAttribute('alt') || '';
    lb.querySelector('.nt-lb-name').textContent = name;
    lb.querySelector('.nt-lb-orig').setAttribute('href', full);
    lb.classList.add('on');
    doc.documentElement.classList.add('nt-lb-open');
  }

  function lbClose() {
    if (!lb) return;
    lb.classList.remove('on');
    doc.documentElement.classList.remove('nt-lb-open');
    // 清掉大图，别让一张几 MB 的原图继续占着内存
    setTimeout(function () {
      if (!lb.classList.contains('on')) lb.querySelector('img').removeAttribute('src');
    }, 200);
  }

  doc.addEventListener('click', function (ev) {
    var img = ev.target;
    if (!lbAllowed(img)) return;
    if (!img.closest('.markdown-body')) return;
    ev.preventDefault();
    lbOpen(img);
  });

  doc.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape' && lb && lb.classList.contains('on')) lbClose();
  });

})();
