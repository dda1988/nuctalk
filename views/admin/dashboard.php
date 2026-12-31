<?php
if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}
 /** @var array $stats */ use Core\Util; ?>
<div class="page-head"><h1>控制台</h1><p class="muted">站点概览</p></div>
<div class="dash-grid">
  <a class="dash-card" href="index.php?r=admin.users">
    <div class="dash-num"><?= $stats['users'] ?></div><div class="dash-label">注册会员</div>
  </a>
  <a class="dash-card" href="#">
    <div class="dash-num"><?= $stats['threads'] ?></div><div class="dash-label">主题总数</div>
  </a>
  <a class="dash-card" href="#">
    <div class="dash-num"><?= $stats['posts'] ?></div><div class="dash-label">帖子总数</div>
  </a>
  <a class="dash-card" href="index.php?r=admin.events">
    <div class="dash-num <?= $stats['pending'] ? 'warn' : '' ?>"><?= $stats['pending'] ?></div><div class="dash-label">待办</div>
  </a>
</div>
<section class="panel">
  <div class="panel-head"><h2>系统信息</h2></div>
  <div class="kv-list">
    <div><span>版本</span><strong><a href="<?= Util::e(NUCTALK_HOME) ?>" target="_blank" rel="noopener"><?= Util::e(NUCTALK_FULL_NAME) ?> v<?= NUCTALK_VERSION ?></a></strong></div>
    <div><span>运行环境</span><strong>PHP <?= PHP_VERSION ?></strong></div>
    <div><span>数据库</span><strong><?= $GLOBALS['config']['db']['driver'] === 'mysql' ? 'MySQL' : 'SQLite' ?></strong></div>
    <div><span>时区</span><strong>UTC</strong></div>
  </div>
</section>

<?php
/**
 * 程序文件体检：升级最常见的失败不是代码错，而是「文件没传全 / 传到了子目录 /
 * FTP 覆盖失败」，表现出来就是「改了没反应」。这里直接列出关键文件的真实大小
 * 和修改时间，跟交付说明里给的数字一对，就知道到底有没有换成新版本。
 */
$checkFiles = [
    'assets/app.js', 'assets/app.css', 'index.php',
    'core/bootstrap.php', 'core/Avatar.php', 'views/profile.php',
];
?>
<section class="panel">
  <div class="panel-head">
    <h2>程序文件</h2>
    <span class="faint small">升级后这里的大小/时间会变；与交付说明对不上，说明文件没传全</span>
  </div>
  <div class="kv-list files">
    <?php foreach ($checkFiles as $rel): ?>
      <?php
      $path = NUCTALK_ROOT . '/' . $rel;
      $ok = is_file($path);
      ?>
      <div>
        <span><code><?= Util::e($rel) ?></code></span>
        <strong>
          <?= $ok ? number_format((int) filesize($path)) . ' 字节' : '缺失' ?>
          <?php if ($ok): ?>
            <em class="faint small" style="font-style:normal">· <?= Util::e(date('Y-m-d H:i', (int) filemtime($path))) ?></em>
          <?php endif ?>
        </strong>
      </div>
    <?php endforeach ?>
  </div>
</section>

<?php
/**
 * 部署安全自检。
 *
 * data/ 就放在网站根目录下，里面是数据库、config.php（含库密码）、上传附件和日志。
 * Apache 与 IIS 由包内的 .htaccess / web.config 拦住，但 Nginx 和 Caddy **不读**这两个文件，
 * 没配 deny 规则时 /data/db-xxxx.sqlite 会被当普通静态文件直接吐出去 —— 整站数据就没了。
 *
 * 这里用同源 fetch 探一下数据库文件本身（HEAD，不下载内容）：
 *   200 → 服务器把 data/ 当静态目录，危险；
 *   403/404 → 已拦住。
 * 用 HEAD 而不是 GET，是为了不把整个库拉进浏览器；路径取 config 里的真实文件名，
 * 0.15.13 起它是随机的，扫站工具猜不到，但自检知道。
 */
$dbPath = (string) ($GLOBALS['config']['db']['path'] ?? '');
$probe = $dbPath !== '' && is_file($dbPath)
    ? 'data/' . basename($dbPath)
    : 'data/index.html';
// 风险清单要按数据库类型分别写：SQLite 是「库文件本身被下载」，
// MySQL 的库不在 data/ 里，泄露的是凭据、备份快照和附件，性质不同。
$isSqlite = (string) ($GLOBALS['config']['db']['driver'] ?? 'mysql') === 'sqlite';

// 地址与子目录前缀：探测路径要按站点真实访问地址展示，规则也要带上前缀，
// 否则装在 /bbs 这类子目录的站点把「/data/」规则发给主机商也拦不住自己的 data/。
$basePath = rtrim((string) ($GLOBALS['config']['app']['base_url'] ?? ''), '/');
$origin = \Core\Util::origin();
$scheme = str_starts_with($origin, 'https://') ? 'https' : 'http';
$hostName = substr($origin, strlen($scheme) + 3);
$probePath = $basePath . '/' . ltrim($probe, '/');
$probeUrl = $scheme . '://' . $hostName . $probePath;
$siteUrl = $scheme . '://' . $hostName . ($basePath !== '' ? $basePath . '/' : '/');

// 可直接复制给主机商客服的工单说明：包含实测地址、Nginx 规则、Caddy 写法与验证方式。
// 虚拟主机用户没有 server{} 权限，往往只能靠这段话让客服代配。
$denyRules = 'location ^~ ' . $basePath . '/data/ { deny all; return 404; }' . "\n"
    . 'location ~ ^' . $basePath . '/(core|app|views)/ { deny all; return 404; }' . "\n"
    . 'location ~ /\. { deny all; return 404; }';
$hostTicket = <<<TXT
你好，我的网站 {$siteUrl} 用的是 Nginx，程序的 data/ 目录现在可以被直接下载，请帮我加一条禁止访问的规则。

实测：访问 {$probeUrl} 返回 200（正常应当返回 403 或 404）。
这个目录里是数据库、备份快照、上传附件和配置文件，不能对公网开放。

请在站点对应的 server { } 里加入下面几行（如果站装在子目录，路径前缀已按实际目录写好）：

{$denyRules}

如果用的是 Caddy，等价写法是：respond {$basePath}/data/* 404

加完麻烦访问 {$probeUrl} 确认返回 403 或 404（不是 200）。如果面板里有「目录保护 / 密码保护目录 / 禁止访问目录」功能，也可以用那个，效果一样。谢谢。
TXT;

// 程序文件 / 目录权限自检（2027-01-01 修订）：
//  - 文件不可读：面板 root 手动解压（或旧升级包权限 600）后 PHP 进程读不到 core/bootstrap.php，
//    轻则个别页面报错，重则整站白屏；
//  - 目录不可写：前台能读能跑，但「更新与安装」的在线升级会在替换文件时失败（写入失败 / 已回滚）。
$permScan = ['files' => 0, 'dirs' => 0, 'badRead' => [], 'badReadTotal' => 0, 'badWrite' => [], 'badWriteTotal' => 0];
try {
    $rootF = rtrim(str_replace('\\', '/', NUCTALK_ROOT), '/');
    $relOf = static function (string $p) use ($rootF): string {
        $p = str_replace('\\', '/', $p);
        $rel = str_starts_with($p, $rootF) ? substr($p, strlen($rootF)) : $p;
        $rel = ltrim($rel, '/');
        return $rel === '' ? '/' : $rel;
    };
    $scanFiles = glob(NUCTALK_ROOT . '/*.php') ?: [];
    $scanDirs = [NUCTALK_ROOT];
    foreach (['core', 'app', 'views', 'themes', 'plugins'] as $pd) {
        $base = NUCTALK_ROOT . '/' . $pd;
        if (! is_dir($base)) {
            continue;
        }
        $scanDirs[] = $base;
        $rit = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($rit as $sf) {
            if ($sf->isDir()) {
                $scanDirs[] = $sf->getPathname();
            } elseif ($sf->isFile() && $sf->getExtension() === 'php') {
                $scanFiles[] = $sf->getPathname();
            }
        }
    }
    foreach ($scanFiles as $sf) {
        $permScan['files']++;
        if (! is_readable($sf)) {
            $permScan['badReadTotal']++;
            if (count($permScan['badRead']) < 8) {
                $permScan['badRead'][] = $relOf((string) $sf);
            }
        }
    }
    foreach ($scanDirs as $sd) {
        $permScan['dirs']++;
        if (! is_writable((string) $sd)) {
            $permScan['badWriteTotal']++;
            if (count($permScan['badWrite']) < 8) {
                $permScan['badWrite'][] = $relOf((string) $sd);
            }
        }
    }
} catch (\Throwable $e) {
    // 目录不可遍历等极端情况忽略，不影响本页其它检查
}
$permCount = (int) $permScan['files'];
$permDirCount = (int) $permScan['dirs'];
$permBadRead = $permScan['badRead'];
$permBadWrite = $permScan['badWrite'];
$permBadReadN = (int) $permScan['badReadTotal'];
$permBadWriteN = (int) $permScan['badWriteTotal'];
?>
<section class="panel">
  <div class="panel-head">
    <h2>部署安全自检</h2>
    <span class="faint small">数据库、备份、附件与 config.php 凭据都不应可被直接下载</span>
  </div>
  <div class="dg-status">
    <div class="dg-srow">
      <span>data/ 的访问控制</span>
      <strong id="dg-state">检测中…</strong>
    </div>
    <?php if ($dbPath !== '' && is_file($dbPath)): ?>
      <div class="dg-srow">
        <span>SQLite 数据库文件</span>
        <strong><code><?= Util::e(basename($dbPath)) ?></code>
          <em><?= number_format((int) filesize($dbPath)) ?> 字节 · 备份就是复制它</em>
        </strong>
      </div>
    <?php endif ?>
    <div class="dg-srow">
      <span>程序文件与目录权限</span>
      <?php if ($permBadReadN === 0 && $permBadWriteN === 0): ?>
        <strong style="color:#2E8B57">正常 <em>已检查 <?= $permCount ?> 个 PHP 文件可读、<?= $permDirCount ?> 个目录可写</em></strong>
      <?php else: ?>
        <strong style="color:#B3261E">
          <?php if ($permBadReadN > 0): ?>发现 <?= $permBadReadN ?> 个 PHP 文件不可读（会报错，甚至白屏）<?php endif ?>
          <?php if ($permBadReadN > 0 && $permBadWriteN > 0): ?>；<?php endif ?>
          <?php if ($permBadWriteN > 0): ?>发现 <?= $permBadWriteN ?> 个目录不可写（在线升级会失败）<?php endif ?>
          <em><?= Util::e(implode('、', array_merge($permBadRead, $permBadWrite))) ?><?= ($permBadReadN + $permBadWriteN) > 8 ? ' 等' : '' ?></em>
        </strong>
      <?php endif ?>
    </div>
  </div>
  <?php if ($permBadReadN > 0 || $permBadWriteN > 0): ?>
    <div class="dg-fix" style="margin-bottom:12px">
      <div class="dg-sec" style="margin-top:0">
        <h3>程序目录权限不对：<?= $permBadWriteN > 0 ? '在线升级会失败' : '页面可能报错或白屏' ?></h3>
        <p>常见原因：在面板文件管理器里以 root 手动解压安装包 / 升级包，文件变成 root 所有、权限 600，或目录属主是 root——PHP 进程读不到文件会报错甚至白屏，写不进目录则「更新与安装」的在线升级会在替换文件时失败。请把程序目录的所有者改成站点运行用户（宝塔 / 1Panel 通常是 <code>www</code>），目录 755、文件 644：</p>
        <p><code>chown -R www:www /你的站点目录</code><br><code>find /你的站点目录 -type d -exec chmod 755 {} +</code><br><code>find /你的站点目录 -type f -exec chmod 644 {} +</code></p>
        <p>宝塔面板做法：文件 → 选中站点目录 → 权限 → 所有者选 <code>www</code>、权限 755，勾选「应用到子目录」保存。改完刷新本页，这一行会变成「正常」。</p>
      </div>
    </div>
  <?php endif ?>
  <div class="dg-about">
    <div><b>这项检查在测什么</b><span>用不带内容的 HEAD 请求访问 <code><?= Util::e($probePath) ?></code>（路径取自 config.php 里的真实库文件名，不会下载文件）。返回 403 / 404 表示已被服务器拦住；返回 200 表示 <code>data/</code> 被当成普通静态目录，知道文件名的人就能直接下载。</span></div>
    <div><b>为什么必须管</b><span><code>data/</code> 存放数据库、<code>config.php</code>、备份快照、上传附件和日志。Apache / IIS 会读包内的 <code>.htaccess</code> / <code>web.config</code>；<b>Nginx 和 Caddy 不读这两个文件</b>，漏配规则就只能手工补。</span></div>
    <div><b>虚拟主机、改不了 Nginx？</b><span>检测出危险时，下方有一段可以直接复制发给主机商客服的说明（含实测地址、Nginx 规则和验证方法）；也可以先在主机面板切到 Apache / LiteSpeed，或找面板里的「目录保护」功能。</span></div>
    <div><b>程序文件与目录权限</b><span>检查 <code>core/</code>、<code>app/</code>、<code>views/</code>、<code>themes/</code>、<code>plugins/</code> 与根目录的 PHP 文件是否可读、目录是否可写。用 root 手动解压后文件可能是 root 所有、权限 600、目录属主是 root：文件读不到时轻则页面报错、重则白屏（那种情况本页也打不开，只能去面板改权限）；目录写不进时在线升级会在替换文件时失败并自动回滚。</span></div>
  </div>
  <div id="dg-fix" class="dg-fix" hidden>
    <div class="dg-hd">
      <span class="dg-flag">危险</span>
      <div class="dg-hd-tx">
        <b>服务器把 <code>data/</code> 当成了普通静态目录</b>
        <span>本页实测 <code><?= Util::e($probePath) ?></code> 返回 <b>200</b>——知道文件名就能直接下载，不需要登录。</span>
      </div>
    </div>

    <div class="dg-sec">
      <h3>会漏什么</h3>
      <ul class="dg-leak">
        <?php if ($isSqlite): ?>
          <li>
            <div class="dg-leak-h"><b>整个数据库</b><code><?= Util::e(basename($dbPath)) ?></code></div>
            <p>下载下来就是全站数据：账号与密码哈希、私信、帖子正文、附件索引、审计日志，一个不缺。最严重的一档。</p>
          </li>
        <?php else: ?>
          <li>
            <div class="dg-leak-h"><b>数据库连接凭据</b><code>data/config.php</code></div>
            <p>主机、端口、库名、账号、密码都在里面。PHP 正常执行时只 <code>return</code> 数组、返回空；一旦被当文本吐出，等于交出整库钥匙。</p>
          </li>
          <li>
            <div class="dg-leak-h"><b>备份快照</b><code>data/backups/</code></div>
            <p>后台「维护工具」生成的全库 <code>.sqlite</code> 快照，一份快照 = 一份完整数据。默认不生成，点过一次就在那里。</p>
          </li>
        <?php endif ?>
        <li>
          <div class="dg-leak-h"><b>上传的附件</b><code>data/uploads/</code></div>
          <p>40 位随机名、不带扩展名，猜不到也无法执行；但页面里出现过的直链谁都能拿走，私密版块、付费内容、待审附件的权限判定被整个绕过。</p>
        </li>
        <li>
          <div class="dg-leak-h"><b>错误日志</b><code>data/logs/</code></div>
          <p>绝对路径、SQL 片段、堆栈——等于把环境信息送给对方，方便他继续找别的入口。</p>
        </li>
      </ul>
    </div>

    <div class="dg-sec">
      <h3>标准修法<span class="dg-hint">有服务器配置权限时，加完刷新本页复检</span></h3>
      <pre class="dg-code"># Nginx（放在 server { } 里）
location ^~ <?= Util::e($basePath) ?>/data/ { deny all; return 404; }
location ~ ^<?= Util::e($basePath) ?>/(core|app|views)/ { deny all; return 404; }
location ~ /\. { deny all; return 404; }

# Caddy（Caddyfile）
respond <?= Util::e($basePath) ?>/data/* 404</pre>
      <p class="dg-tip">Apache：包内 <code>data/.htaccess</code> 已写好，需站点开启 <code>AllowOverride</code>（至少 FileInfo）。IIS：用包内 <code>data/web.config</code>，首次访问会自动补写。</p>
    </div>

    <div class="dg-sec">
      <h3>虚拟主机改不了 Nginx？复制这段发给主机商<span class="dg-hint">已按本站地址与真实探测路径填好，客服照抄即可</span></h3>
      <textarea class="dg-ticket" id="dg-host-ticket" rows="13" readonly><?= Util::e($hostTicket) ?></textarea>
      <p class="dg-ticket-act">
        <button type="button" class="btn btn-sm btn-primary" id="dg-ticket-copy">复制给主机商的说明</button>
        <span class="small muted">主机面板里有「目录保护 / 密码保护目录 / 禁止访问目录」的，也可以自己点那个；能切 Web 服务器到 Apache / LiteSpeed 的主机，切过去包内 <code>.htaccess</code> 就会生效。</span>
      </p>
    </div>

    <div class="dg-sec">
      <h3>改不了服务器配置？<span class="dg-hint">虚拟主机、临时测试机都常见，按这个顺序降风险</span></h3>
      <ol class="dg-steps">
        <li><b>清空 <code>data/backups/</code></b><span>快照导出到本地后立刻删，长期备份放站外。收益最大——它是唯一能把库内容整份带走的文件。</span></li>
        <li><b>定期清空 <code>data/logs/</code></b><span>别让错误日志长期堆着。</span></li>
        <li><b>这个库里不要再放第二个程序</b><span>否则撞表之外，还会被一起暴露。</span></li>
        <li><b>测试机别放真实用户数据</b><span>管理员密码不要与其它站点复用。</span></li>
        <li><b>正式上线换环境</b><span>VPS / 宝塔这类能加 location 规则的，或支持 .htaccess 的 Apache 主机。</span></li>
      </ol>
    </div>

    <div class="dg-ft"><b>不影响论坛功能</b>，只影响数据保密性——站能正常用，但要知道「知道文件名的人能拿走什么」。规则补上之前本项会一直显示红色，属于已知风险。</div>
  </div>
</section>
<script>
(function () {
  var el = document.getElementById('dg-state');
  var fix = document.getElementById('dg-fix');
  if (!el) return;
  var probe = <?= json_encode($probe, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  function set(text, color, danger) {
    el.textContent = text;
    el.style.color = color;
    if (danger) fix.hidden = false;
  }
  fetch(probe, { method: 'HEAD', cache: 'no-store' }).then(function (r) {
    if (r.status === 200) {
      set('可被直接访问 —— 危险', '#B3261E', true);
    } else {
      set('已禁止直接访问', '#1E6B3A', false);
    }
  }).catch(function () {
    set('检测未完成，请手动确认', '#8A6D3B', false);
  });

  // 复制给主机商的说明：优先用剪贴板 API，被拦或非 HTTPS 时退回选中 + execCommand
  var copyBtn = document.getElementById('dg-ticket-copy');
  var ticket = document.getElementById('dg-host-ticket');
  if (copyBtn && ticket) {
    copyBtn.addEventListener('click', function () {
      var done = function () { copyBtn.textContent = '已复制，粘贴给主机商即可'; };
      ticket.focus();
      ticket.select();
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(ticket.value).then(done, function () {
          try { document.execCommand('copy'); done(); } catch (e) { /* 留给用户手动 Ctrl+C */ }
        });
      } else {
        try { document.execCommand('copy'); done(); } catch (e) { /* 同上 */ }
      }
    });
  }
})();
</script>
