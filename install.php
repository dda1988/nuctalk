<?php
/**
 * 叙核 NucTalk — Web 安装向导
 */
declare(strict_types=1);

define('NUCTALK_INSTALLING', true);
require __DIR__ . '/core/bootstrap.php';

// 发布包里 data/ 可能不含占位文件而被解压省略，这里确保目录存在
if (! is_dir(NUCTALK_DATA)) {
    @mkdir(NUCTALK_DATA, 0777, true);
}
// 附件和头像各占一个子目录：装完就建好，后台「附件上传」的可写性检查才不会误报
foreach (['uploads', 'avatars', 'branding', 'logs'] as $sub) {
    if (! is_dir(NUCTALK_DATA . '/' . $sub)) {
        @mkdir(NUCTALK_DATA . '/' . $sub, 0777, true);
    }
}

use Core\DB;
use Core\Auth;

$configFile = NUCTALK_DATA . '/config.php';
$lockFile = NUCTALK_DATA . '/installed.lock';
$step = $_GET['step'] ?? '1';

// ---- 安装锁：已安装（或留有安装痕迹）就拒绝再次安装 ----
// 不只看单独一个文件，三层痕迹任意一层命中即视为“装过”：
//   ① data/config.php（运行时配置）
//   ② data/installed.lock（安装成功时写入的完成标记，config.php 被误删也挡得住）
//   ③ data/ 下已有的 SQLite 库文件 db-*.sqlite / nuctalk.sqlite（装到一半中断也会留下）
// 重装必须能操作服务器文件系统：手动删掉这些文件后再访问。网页上不提供解锁入口，
// 与 WordPress / Discuz / XenForo / Typecho 等主流程序的做法一致。
$installed = is_file($configFile) || is_file($lockFile);
$dbFiles = array_merge(
    glob(NUCTALK_DATA . '/db-*.sqlite') ?: [],
    is_file(NUCTALK_DATA . '/nuctalk.sqlite') ? [NUCTALK_DATA . '/nuctalk.sqlite'] : []
);
if ($installed) {
    // 已装完的站点只放行「完成」页（刷新友好），其余一律 404
    if ($step !== 'done') {
        http_response_code(404);
        exit('安装向导已关闭：程序已安装。如需重装，请在服务器上删除 data/installed.lock、data/config.php 以及旧数据库文件后再访问。');
    }
} elseif ($dbFiles !== []) {
    // 有库无配置：多半是安装中断或 config.php 被误删，不能把它当新站覆盖掉
    http_response_code(404);
    exit('安装向导已停止：data/ 目录中已有数据库文件（可能是上次安装中断，或 data/config.php 被误删）。为避免覆盖已有数据，不会继续安装。确认这是要放弃的旧库时，请在服务器上删除 data/db-*.sqlite 后再访问。');
} elseif ($step === 'done') {
    // 未安装时不能直接看「完成」页
    $step = '1';
}

$error = null;
$old = []; // 表单回填

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $step === '2') {
    $old = $_POST;
    try {
        $driver = ($_POST['driver'] ?? 'mysql') === 'sqlite' ? 'sqlite' : 'mysql';
        // 默认加 nt_：新装站不再默认「裸表名」，避免与同库里的其它程序撞表
        // （users / posts / threads / settings 这些名字 Discuz、WordPress 都在用）。
        // 站长确实想要无前缀，把输入框清空即可，这里尊重显式的空值。
        $prefix = trim((string) ($_POST['db_prefix'] ?? 'nt_'));
        // 前缀只允许字母数字下划线，防注入
        if ($prefix !== '' && ! preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $prefix)) {
            throw new RuntimeException('表前缀只能以字母开头，且只包含字母、数字和下划线');
        }

        // 校验管理员密码
        $adminPass = (string) ($_POST['admin_pass'] ?? '');
        if (mb_strlen($adminPass) < 8) {
            throw new RuntimeException('管理员密码至少需要 8 位');
        }
        if (! preg_match('/[A-Za-z]/', $adminPass) || ! preg_match('/\d/', $adminPass)) {
            throw new RuntimeException('管理员密码必须同时包含字母和数字');
        }

        // 计算稳健的 base_url：把反杠统一成正杠，去掉末尾斜杠
        $scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
        $baseUrl = rtrim($scriptDir, '/');
        if ($baseUrl === '.') $baseUrl = '';

        $cfg = [
            'app' => [
                'name' => trim($_POST['site_name'] ?? '叙核 NucTalk'),
                'key' => bin2hex(random_bytes(32)),
                'base_url' => $baseUrl,
                'https' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
                'debug' => false,
            ],
            'db' => $driver === 'mysql'
                ? [
                    'driver' => 'mysql', 'host' => trim($_POST['db_host'] ?? 'localhost'),
                    'port' => trim($_POST['db_port'] ?? '3306'), 'name' => trim($_POST['db_name'] ?? ''),
                    'user' => trim($_POST['db_user'] ?? ''), 'pass' => (string) ($_POST['db_pass'] ?? ''),
                    'prefix' => $prefix,
                  ]
                : [
                    /*
                     * 数据库文件名随机化。
                     * data/ 就在网站根目录下，一旦服务器不读 .htaccess（Nginx / Caddy 默认如此，
                     * 或者 Apache 关掉了 AllowOverride），任何静态文件都能被直接下载。
                     * 固定叫 nuctalk.sqlite 的话，扫站工具试一下 /data/nuctalk.sqlite 就把整库拖走；
                     * 换成 db-<24 位随机 hex>.sqlite 后猜不中文件名，配置写在 config.php 里也不影响使用。
                     * 服务器层面的 deny 规则仍然必须配（见 INSTALL.txt），这里只是多一层保险。
                     */
                    'driver' => 'sqlite',
                    'path' => NUCTALK_DATA . '/db-' . bin2hex(random_bytes(12)) . '.sqlite',
                    'prefix' => $prefix,
                  ],
        ];

        if ($driver === 'mysql') {
            if ($cfg['db']['name'] === '' || $cfg['db']['user'] === '') {
                throw new RuntimeException('请填写 MySQL 的库名和用户名');
            }
        } else {
            // 重装：清掉旧库。0.15.13 起库文件名是随机的，得把之前生成的
            // db-*.sqlite 连同老版本的 nuctalk.sqlite 一起清掉，否则旧数据会留在盘上。
            $stale = array_merge(
                glob(NUCTALK_DATA . '/db-*.sqlite') ?: [],
                [NUCTALK_DATA . '/nuctalk.sqlite']
            );
            foreach ($stale as $old) {
                if (is_file($old)) {
                    @unlink($old);
                }
            }
        }

        DB::init($cfg);

        // ---- 残留检测：该库/前缀已装过时，先确认是否覆盖，避免直接撞唯一键 ----
        if ($driver === 'mysql') {
            $known = \Core\Schema::allTableNames();
            $present = [];
            try {
                $present = DB::pdo()->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) ?: [];
            } catch (\Throwable $e) {
                $present = [];
            }
            $leftover = array_values(array_intersect($known, array_map('strval', $present)));
            if ($leftover !== []) {
                if (empty($_POST['wipe'])) {
                    throw new RuntimeException(
                        '该数据库里已经存在叙核的数据表（共 ' . count($leftover) . ' 张，例如 '
                        . implode('、', array_slice($leftover, 0, 3)) . '）。'
                        . '要覆盖重装，请勾选下方「清空已有数据表」后再次提交；'
                        . '若这是另一个站点，请改用别的数据库名或表前缀。'
                    );
                }
                foreach ($leftover as $tbl) {
                    DB::pdo()->exec('DROP TABLE IF EXISTS `' . $tbl . '`');
                }
            }
        }

        \Core\Schema::install($cfg);
        \Core\Migrator::run();

        $now = gmdate('Y-m-d H:i:s');
        $adminUser = trim((string) ($_POST['admin_user'] ?? 'admin'));
        // 安装时创建的是「创始人」：唯一一个不能被人从后台降级/封禁的账号。
        $founderGroup = \App\Group::bySlug('founder');
        $adminRow = [
            'username' => $adminUser,
            'email' => trim((string) ($_POST['admin_email'] ?? 'admin@nuctalk.local')),
            'password' => Auth::hash($adminPass),
            'role' => 'founder', 'status' => 'active',
            'group_id' => $founderGroup ? (int) $founderGroup['id'] : null,
            'updated_at' => $now,
        ];
        // 幂等：账号已存在则更新而不是再插一条（重复提交 / 覆盖重装都不会炸）
        $existsId = (int) (DB::scalar('SELECT id FROM users WHERE username = ?', [$adminUser]) ?: 0);
        if ($existsId > 0) {
            DB::update('users', $adminRow, 'id = ?', [$existsId]);
        } else {
            DB::insert('users', $adminRow + ['created_at' => $now]);
        }
        \Core\Schema::saveSetting('site.name', $cfg['app']['name']);

        // 写配置文件。带一道入口保护：Nginx 未配 deny 时，直接访问 /data/config.php
        // 会交给 PHP-FPM 执行，虽然本文件只 return 数组不输出内容，但状态码仍是 200。
        $export = "<?php\n"
            . "if (! defined('NUCTALK_ROOT')) {\n"
            . "    http_response_code(404);\n"
            . "    exit;\n"
            . "}\n"
            . "return " . var_export($cfg, true) . ";\n";
        if (file_put_contents($configFile, $export, LOCK_EX) === false) {
            throw new RuntimeException('无法写入配置文件，请检查 data/ 目录权限');
        }
        // 安装锁（与入口判定对应）：装完立即落盘。写失败时 config.php 还在，
        // 站点照常可用、入口仍会按 config.php 拒绝安装，所以只记日志不打断完成页。
        if (@file_put_contents($lockFile, date('c') . "\n", LOCK_EX) === false) {
            error_log('[nuctalk] 写入安装锁文件失败：' . $lockFile);
        }

        // 顺带生成 robots.txt：sitemap 必须是绝对地址，所以只有装完才知道该写什么
        try {
            // 主机名经 Util::origin() 格式校验，避免把畸形 Host 头写进 robots.txt
            $abs = \Core\Util::origin() . $baseUrl;
            $GLOBALS['__robotsSitemap'] = $abs . '/index.php?r=sitemap';
            $robots = "User-agent: *\n"
                . "Disallow: /index.php?r=admin\n"
                . "Disallow: /index.php?r=user.settings\n"
                . "Disallow: /index.php?r=user.password\n"
                . "Disallow: /index.php?r=user.sessions\n"
                . "Disallow: /index.php?r=message.view\n"
                . "Disallow: /index.php?r=messages\n"
                . "Allow: /\n\n"
                . 'Sitemap: ' . $abs . "/index.php?r=sitemap\n";
            // 注意：file_put_contents 失败只返回 false、不抛异常，所以必须看返回值。
            // 根目录只读的虚拟主机上这一步会失败，站点照常可用，但 robots 里就没有 Sitemap 行。
            if (file_put_contents(NUCTALK_ROOT . '/robots.txt', $robots, LOCK_EX) === false) {
                $GLOBALS['__robotsWriteFailed'] = true;
                error_log('[nuctalk] robots.txt 写入失败，请手动补 Sitemap 行：' . $abs . '/index.php?r=sitemap');
            }
        } catch (Throwable $e) {
            $GLOBALS['__robotsWriteFailed'] = true;
            error_log('[nuctalk] robots.txt 失败：' . $e->getMessage());
        }

        $step = 'done';
    } catch (\PDOException $e) {
        // 唯一键冲突说人话，不要把 SQLSTATE 直接甩给用户
        $code = (int) ($e->errorInfo[1] ?? 0);
        if ($code === 1062) {
            $error = '管理员账号或邮箱在库中已存在（' . $e->getMessage() . '）。'
                . '请勾选下方「清空已有数据表」后重试，或换一个账号/邮箱。';
        } else {
            $error = '数据库错误：' . $e->getMessage();
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

// 数据库驱动二选一：优先 MySQL，其次 SQLite；只列出本机真正可用的驱动。
$hasSqlite = extension_loaded('pdo_sqlite');
$hasMysql = extension_loaded('pdo_mysql');
$driver = ($old['driver'] ?? ($hasMysql ? 'mysql' : 'sqlite')) === 'sqlite' ? 'sqlite' : 'mysql';
if ($driver === 'mysql' && ! $hasMysql) $driver = 'sqlite';
if ($driver === 'sqlite' && ! $hasSqlite) $driver = 'mysql';
$v = static fn (string $k, string $d = ''): string => htmlspecialchars((string) ($old[$k] ?? $d), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="zh-CN"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#4F72A8">
<title>安装 · 叙核 NucTalk</title>
<link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
<link rel="stylesheet" href="assets/app.css">
</head>
<body class="install-body">
<div class="install-card">
  <div class="install-head"><span class="mark">叙</span><h1>安装叙核 NucTalk</h1></div>
  <p class="auth-sub">零第三方依赖，装完即可使用。</p>

  <div class="steps">
    <span class="step<?= $step === '1' ? ' on' : '' ?>"><i>1</i>环境检查</span>
    <span class="step-sp">—</span>
    <span class="step<?= $step === '2' ? ' on' : '' ?>"><i>2</i>安装信息</span>
    <span class="step-sp">—</span>
    <span class="step<?= $step === 'done' ? ' on' : '' ?>"><i>3</i>完成</span>
  </div>

  <?php if ($step === 'done'): ?>
    <div class="install-success">
      <div class="success-icon">✓</div>
      <h2>安装完成</h2>
      <p>社区已经就绪。建议先到后台确认站点名称与版块设置。</p>
      <?php if (! empty($GLOBALS['__robotsWriteFailed'])): ?>
        <p class="hint" style="margin:10px 0">
          robots.txt 没能自动写入（根目录可能只读），站点不受影响。可在 robots.txt 末尾手动补一行：
          <code>Sitemap: <?= htmlspecialchars((string) ($GLOBALS['__robotsSitemap'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></code>
        </p>
      <?php endif ?>
      <a class="btn btn-primary" href="index.php">进入首页</a>
      <a class="btn" href="index.php?r=admin">进入后台</a>
    </div>

  <?php elseif ($step === '2'): ?>
    <?php if ($error): ?><div class="form-error"><span class="ico">!</span><span><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span></div><?php endif ?>
    <form method="post" action="">
      <h3>数据库</h3>
      <label class="field"><span>数据库类型</span>
        <select name="driver" id="db-driver" onchange="toggleDriver()">
          <?php if ($hasMysql): ?>
            <option value="mysql" <?= $driver === 'mysql' ? 'selected' : '' ?>>MySQL / MariaDB</option>
          <?php endif ?>
          <?php if ($hasSqlite): ?>
            <option value="sqlite" <?= $driver === 'sqlite' ? 'selected' : '' ?>>SQLite（零配置，适合试用）</option>
          <?php endif ?>
        </select>
      </label>

      <div id="mysql-fields" class="stack" style="display:<?= $driver === 'mysql' ? 'flex' : 'none' ?>">
        <div class="form-row">
          <label class="field"><span>主机</span><input type="text" name="db_host" value="<?= $v('db_host', 'localhost') ?>" autocomplete="off"></label>
          <label class="field"><span>端口</span><input type="text" name="db_port" value="<?= $v('db_port', '3306') ?>" autocomplete="off"></label>
        </div>
        <div class="form-row">
          <label class="field"><span>数据库名</span><input type="text" name="db_name" value="<?= $v('db_name') ?>" placeholder="如 nuctalk"></label>
          <label class="field"><span>用户名</span><input type="text" name="db_user" value="<?= $v('db_user') ?>" placeholder="如 root"></label>
        </div>
        <label class="field"><span>数据库密码</span><input type="password" name="db_pass" value="<?= $v('db_pass') ?>" placeholder="本地环境可为空"></label>
      </div>

      <label class="field"><span>数据表前缀</span>
        <input type="text" name="db_prefix" value="<?= $v('db_prefix', 'nt_') ?>" placeholder="默认 nt_">
        <small class="hint">默认 <code>nt_</code>，装多套程序时换一个（如 <code>nt2_</code>）即可避免撞表。确实想要裸表名就清空本栏。</small>
      </label>

      <h3>站点与管理账号</h3>
      <label class="field"><span>站点名称</span><input type="text" name="site_name" value="<?= $v('site_name', '叙核 NucTalk') ?>" required></label>
      <div class="form-row">
        <label class="field"><span>管理员账号</span><input type="text" name="admin_user" value="<?= $v('admin_user', 'admin') ?>" required autocomplete="username"></label>
        <label class="field"><span>管理员邮箱</span><input type="email" name="admin_email" value="<?= $v('admin_email', 'admin@nuctalk.local') ?>" required autocomplete="email"></label>
      </div>
      <label class="field"><span>管理员密码</span>
        <input type="password" name="admin_pass" required minlength="8" autocomplete="new-password" placeholder="至少 8 位，需含字母和数字">
        <small class="hint">没有默认密码。请设置强密码并妥善保存。</small>
      </label>

      <label class="wipe-row">
        <input type="checkbox" name="wipe" value="1" <?= ! empty($old['wipe']) ? 'checked' : '' ?>>
        <span><b>清空已有数据表</b><em>只有当这个数据库装过叙核、需要覆盖重装时才勾选。只删除本程序自己的表，库中其他程序的表不受影响。</em></span>
      </label>

      <button class="btn btn-primary btn-block" type="submit">开始安装</button>
    </form>

  <?php else: ?>
    <h3>环境检查</h3>
    <ul class="check-list">
      <?php
      // 数据库驱动是「二选一」：只有 MySQL 的主机、或只有 SQLite 的主机都能装。
      // 早先把两项都写成必过，会把这部分主机挡在安装向导外面。
      $checks = [
          'PHP 8.0 及以上' => PHP_VERSION_ID >= 80000,
          'PDO 扩展' => extension_loaded('PDO'),
          '数据库驱动（SQLite 或 MySQL 至少一个）' => $hasSqlite || $hasMysql,
          'mbstring 扩展' => extension_loaded('mbstring'),
          'data/ 目录可写' => is_writable(NUCTALK_DATA),
      ];
      $driverNote = [];
      if ($hasSqlite) $driverNote[] = 'SQLite';
      if ($hasMysql) $driverNote[] = 'MySQL / MariaDB';
      $allOk = true;
      foreach ($checks as $label => $ok):
          if (! $ok) $allOk = false;
          ?>
        <li class="<?= $ok ? 'ok' : 'fail' ?>"><span><?= $ok ? '✓' : '✗' ?></span><?= $label ?></li>
      <?php endforeach ?>
    </ul>
    <?php if ($driverNote): ?>
      <p class="muted small">已检测到可用的数据库：<b><?= implode('、', $driverNote) ?></b>。下一步可任选其一。</p>
    <?php endif ?>
    <?php if ($allOk): ?>
      <a class="btn btn-primary btn-block" href="install.php?step=2">下一步：填写安装信息</a>
    <?php else: ?>
      <div class="form-error"><span class="ico">!</span><span>请先解决未通过的环境项，然后刷新本页。</span></div>
    <?php endif ?>
  <?php endif ?>
</div>
<script>
function toggleDriver(){
  var d = document.getElementById('db-driver').value;
  document.getElementById('mysql-fields').style.display = d === 'mysql' ? 'flex' : 'none';
}
toggleDriver();
</script>
<p class="install-foot">由 <a href="<?= NUCTALK_HOME ?>" target="_blank" rel="noopener"><?= NUCTALK_FULL_NAME ?></a> 提供程序 · v<?= NUCTALK_VERSION ?></p>
</body></html>
