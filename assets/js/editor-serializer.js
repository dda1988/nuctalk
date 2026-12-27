/** Rich text to Markdown serializer. */
(function () {
  'use strict';
  // 模块拆分后本文件独立作用域：itemText() 建临时容器要用 document，这里自己拿一份
  var doc = document;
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
      // 表情图（自研表情 SVG）→ :shortcode:；普通图片保留 src（站内附件是 attachment.download&id=..）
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
    if (!root.textContent.trim() && !root.querySelector('img,table,hr')) return '';
    return childrenMd(root)
      .replace(/\n{3,}/g, '\n\n')
      .replace(/^\s+|\s+$/g, '');
  }
  window.NucMd = toMarkdown;
  window.NucTalkSerializer = {
    toMarkdown: toMarkdown,
    escHtml: escHtml,
    colorKeyFromCss: colorKeyFromCss,
    isHiliteCss: isHiliteCss,
    isBlock: isBlock,
    // 编辑器（editor.js）做颜色/高亮/字号时要用同一套常量，这里显式导出，避免模块拆分后引用不到
    colorKeys: COLOR_KEYS,
    colorHex: COLOR_HEX,
    hiliteHex: HILITE_HEX,
    pxFontIdx: PX_FONT_IDX
  };
})();