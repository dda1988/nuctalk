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
  window.NucTalkRuntime = { doc: doc, toast: toast, csrf: csrf };
})();