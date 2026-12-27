/** Contact popover. */
(function () {
  'use strict';
  var RT = window.NucTalkRuntime;
  var doc = RT.doc;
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
})();
