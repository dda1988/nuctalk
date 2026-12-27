/** Paid-content upload box. */
(function () {
  'use strict';
  var RT = window.NucTalkRuntime;
  var doc = RT.doc, toast = RT.toast, csrf = RT.csrf;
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
})();
