/** Avatar cropper. */
(function () {
  'use strict';
  var RT = window.NucTalkRuntime;
  var doc = RT.doc, toast = RT.toast;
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
})();
