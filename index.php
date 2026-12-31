<?php
/**
 * 叙核 NucTalk — 单一入口
 * 所有请求经此分发，路由格式：index.php?r=forum.view&id=1
 */
declare(strict_types=1);

require __DIR__ . '/core/bootstrap.php';

use Core\Auth;
use Core\DB;
use Core\Util;
use Core\View;
use Core\Perm;

// ---------- 软 404 纠正 ----------
// 单入口只认两个地址：站点根（/?r=xxx）与 /index.php（?r=xxx）。
// 真实存在的静态文件（assets/、robots.txt 等）由 Web 服务器直接吐出去，走不到这一行；
// 能到这里却既不是根也不是 index.php 的路径，一定是死地址：/en/、/thread/12、
// 拼错的板块地址、扫描器探的 /.env.bak 之类。
// 早先是静默落到首页并返回 200，等于给搜索引擎无限份首页副本（软 404），
// 爬虫会把每个死地址都当成独立页面收录，稀释权重。
// 子目录部署（base_url=/forum）时先把 base 剥掉再判断。
$__reqPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$__reqPath = '/' . ltrim(rawurldecode(str_replace('\\', '/', $__reqPath)), '/');
$__basePath = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
if ($__basePath !== '' && str_starts_with($__reqPath, $__basePath . '/')) {
    $__reqPath = substr($__reqPath, strlen($__basePath));
}
$__reqPath = rtrim($__reqPath, '/');   // '/' 与 '/index.php/' 都归一成空串或 /index.php
if ($__reqPath !== '' && $__reqPath !== '/index.php') {
    Util::abort(404, '页面不存在');
}

// ---------- 一键恢复：提前分流（必须在 DB 初始化 / Migrator / 会话之前） ----------
// 恢复途中数据库可能正被「半导入」（表被删了还没建回来），正常入口先跑的
// Migrator::run() / Auth 会话读写 / 插件启动都会在坏库上报 500，还会把恢复步骤卡死；
// 所以 admin.maintenance 的恢复请求与 data/restore.lock 存在时的请求在这里直接交给
// App\Restore（它自己按需连库、用 HttpOnly 恢复令牌认证，不依赖换库前的会话）。
if (\App\Restore::isEarlyRequest()) {
    \App\Restore::earlyHandle();
    exit;
}
// 恢复进行中（锁文件不依赖数据库，换库那一刻数据库里的维护开关会跟着变，不能只靠它）：
// 普通前台页面统一 503 维护页；登录/退出入口保持可用，恢复页本身已在上面的提前分流里。
if (\App\Restore::locked() && ! in_array((string) ($_GET['r'] ?? 'home'), ['user.login', 'user.logout'], true)) {
    http_response_code(503);
    header('Retry-After: 60');
    require NUCTALK_VIEWS . '/maintenance.php';
    exit;
}

// 顺序有讲究：先连库、补完结构，再开会话。
// 0.15.5 起会话数据存在 sessions 表里（宿主机清理会话文件不再把登录状态带走），
// 所以必须等 data 列补齐后才能 session_start。
DB::init($GLOBALS['config']);
\Core\Migrator::run();   // 老库补列补表（幂等，版本已最新时只多一次 SELECT）
Auth::start();
Util::checkCsrf();
\Core\Plugin::boot(); // 加载已启用插件（需 DB 就绪）

$route = (string) Util::get('r', 'home');
if ($route === '') $route = 'home';

// ---------- 升级进行中：只放行迁移步骤与登录/退出 ----------
// 替换文件后 redirect 回 admin.update 的迁移步骤，由这一次请求（新代码已生效）跑 Migrator；
// 其它请求一律 503。锁停得太久说明执行被超时/进程终止打断：按快照自动回滚并解锁。
if (\Core\Upgrader::locked()) {
    $upAllowed = ($route === 'admin.update' && (string) ($_GET['up_step'] ?? '') === 'migrate')
        || in_array($route, ['user.login', 'user.logout'], true);
    if (! $upAllowed && ! \Core\Upgrader::recoverFromCrash()) {
        http_response_code(503);
        header('Retry-After: 30');
        require NUCTALK_VIEWS . '/maintenance.php';
        exit;
    }
}

$me = Auth::user();
$view = new View();
$error = null; // 表单错误容器，PHP 8 下 compact() 要求变量已定义

// ---------- 维护模式闸门 ----------
// 开启后普通用户只能看到维护页；管理员与登录入口保持可用，避免把自己锁在门外。
if (\Core\Schema::setting('site.maintenance', '0') === '1'
    && ! ($me && \Core\Perm::can($me, 'admin.access'))
    && ! in_array($route, ['user.login', 'user.logout'], true)) {
    http_response_code(503);
    header('Retry-After: 3600');
    require NUCTALK_VIEWS . '/maintenance.php';
    exit;
}

// ---------- 游客浏览闸门 ----------
// 站点设置里打开「禁止游客浏览」后，未登录访客只能进登录/注册/找回密码这类入口页。
// 内容型路由（含 RSS、站点地图、附件下载）一并挡回登录页，避免从旁路读到帖子。
// 注意：站点 Logo、默认头像、验证码这些「页面装饰」必须放行——
// 它们是被 HTML 里 <img src> 引用的子请求，挡住了就会变成登录页的 HTML，
// 浏览器只能显示一个破图标（v0.13.9 修的就是这个：关掉游客浏览后 logo 不显示）。
$guestAllowed = [
    'user.login', 'user.register', 'user.logout', 'user.forgot', 'user.reset', 'user.verify',
    'captcha', 'robots', 'announcement.dismiss',
    'brand', 'avatar.letter', 'avatar.serve', 'emoji',
    // 上传接口自己做登录检查并回 JSON（401）；不放进白名单会被游客闸门 302 成登录页 HTML，
    // 前端只能报「服务器返回异常」而不是「登录已失效」。
    'attachment.upload', 'attachment.upload_url',
    // 插件素材（首页轮播图等）：它是 <img src> 的子请求，必须放行，
    // 否则关掉游客浏览后首页会挂一串破图
    'plugin.asset',
];
if (! $me
    && \Core\Schema::setting('site.guest_browse', '1') !== '1'
    && ! in_array($route, $guestAllowed, true)) {
    Util::flash('本站仅对注册成员开放，请先登录后浏览', 'warn');
    Util::redirect('index.php?r=user.login');
}

// ---------- 强制改密闸门 ----------
// 后台建的号（或管理员重置过密码的号）带着 must_change_pw=1。
// 登录成功后不放行任何页面，只能改密码或退出——否则那串初始密码会一直有效。
// 放行清单只留：改密页本身、退出、以及页面装饰类子请求（头像/素材），
// 挡住它们会让改密页变成一堆破图。
$pwForceAllowed = ['user.password.force', 'user.logout', 'plugin.asset', 'brand', 'avatar.letter', 'avatar.serve', 'emoji'];
if ($me && (int) ($me['must_change_pw'] ?? 0) === 1 && ! in_array($route, $pwForceAllowed, true)) {
    Util::redirect('index.php?r=user.password.force');
}

// ---------- 前台路由 ----------
// Front routes
$routeHandled = false;
require __DIR__ . '/app/front_routes.php';
if (! $routeHandled) {
    Util::abort(404, "\u{9875}\u{9762}\u{4e0d}\u{5b58}\u{5728}");
}