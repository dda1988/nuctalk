/** Site-wide controls: bulk checks, draft save, copy, captcha, menus, notices, icon picker. */
(function () {
  'use strict';
  var RT = window.NucTalkRuntime;
  var doc = RT.doc, toast = RT.toast;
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
})();
