/* Front-end module loader. Classic script so themes overriding layout.php keep working. */
(function () {
  'use strict';
  var files = [
    'assets/js/runtime.js',
    'assets/js/editor-serializer.js',
    'assets/js/editor.js',
    'assets/js/paybox.js',
    'assets/js/site-ui.js',
    'assets/js/avatar-crop.js',
    'assets/js/contact-popover.js',
    'assets/js/lightbox.js'
  ];
  // 入口脚本上的 ?v= 版本戳（Util::asset）传给每个子模块，避免下一版改子模块时被旧缓存挡住
  var self = document.currentScript;
  if (!self) {
    var ss = document.getElementsByTagName('script');
    for (var k = ss.length - 1; k >= 0; k--) {
      if (ss[k].src && ss[k].src.indexOf('assets/app.js') !== -1) { self = ss[k]; break; }
    }
  }
  var ver = '';
  if (self && self.src) {
    var m = /[?&]v=([^&#]+)/.exec(self.src);
    if (m) ver = '?v=' + m[1];
  }
  var i = 0;
  function next() {
    if (i >= files.length) return;
    var s = document.createElement('script');
    s.src = files[i++] + ver;
    s.onload = next;
    s.onerror = next;
    document.body.appendChild(s);
  }
  next();
})();