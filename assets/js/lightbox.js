/** In-page image viewer. */
(function () {
  'use strict';
  var RT = window.NucTalkRuntime;
  var doc = RT.doc;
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
      + '<span class="nt-lb-hint">点空白处关闭</span>'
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

  function lbShow(full, name) {
    if (!lb) lb = lbBuild();
    var im = lb.querySelector('img');
    im.setAttribute('src', full);
    im.setAttribute('alt', name || '');
    lb.querySelector('.nt-lb-name').textContent = name || '';
    lb.querySelector('.nt-lb-orig').setAttribute('href', full);
    lb.classList.add('on');
    doc.documentElement.classList.add('nt-lb-open');
  }

  function lbOpen(img) {
    lbShow(lbOrig(img), img.getAttribute('alt') || '');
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
    // 附件卡片里的图片 / 编辑页附件缩略图：同样在页内查看，不再整页跳到图片地址
    // （手机上直接打开图片没有返回按钮，只能退出重进）
    var a = ev.target && ev.target.closest ? ev.target.closest('a[data-lb-src]') : null;
    if (a && !a.closest('[contenteditable="true"]')) {
      if (ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey || ev.button === 1) return;
      ev.preventDefault();
      lbShow(a.getAttribute('data-lb-src') || a.getAttribute('href') || '',
        a.getAttribute('data-lb-name') || (a.textContent || '').trim());
      return;
    }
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
