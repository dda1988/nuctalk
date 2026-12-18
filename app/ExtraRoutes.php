<?php
/**
 * 立项增强功能路由处理（由 index.php require 进来）。
 * 每个函数调用后自行输出或跳转，返回 void。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\Auth;
use Core\DB;
use Core\Util;
use Core\View;
use Core\Perm;
use Core\Throttle;

/** 插件前台页面：plugins/<slug>/page.php 返回一个可调用函数，接收 ($me, $view) */
function routePluginPage(?array $me, View $view): void
{
    $slug = (string) preg_replace('/[^a-zA-Z0-9_-]/', '', (string) Util::get('slug', ''));
    $plugins = \Core\Plugin::all();
    $p = $plugins[$slug] ?? null;
    if (! $p || ! $p['enabled']) {
        Util::abort(404, '页面不存在');
    }
    $file = NUCTALK_ROOT . '/plugins/' . $slug . '/page.php';
    if (! is_file($file)) {
        Util::abort(404, '页面不存在');
    }
    $fn = require $file;
    if (! is_callable($fn)) {
        Util::abort(500, '插件页面损坏');
    }
    $fn($me, $view);
}

/** 搜索 */
function routeSearch(?array $me, View $view): void
{
    // 搜索限制配置一次读出，避免每个设置项各查一次库
    $rows = DB::all("SELECT key_name, value FROM settings WHERE key_name LIKE 'search.%'");
    $sc = [];
    foreach ($rows as $r) {
        $sc[(string) $r['key_name']] = (string) $r['value'];
    }
    $sv = static function (string $k, string $d) use ($sc): string {
        return isset($sc[$k]) && $sc[$k] !== '' ? $sc[$k] : $d;
    };

    $maxQ = max(10, min(200, (int) $sv('search.max_q_len', '80')));
    $q = trim((string) Util::get('q', ''));
    if (mb_strlen($q) > $maxQ) {
        $q = mb_substr($q, 0, $maxQ);
    }
    $filters = [
        'q' => $q,
        'forum_id' => (int) Util::get('forum_id', 0),
        'author' => trim((string) Util::get('author', '')),
        'days' => (int) Util::get('days', 0),
        'title_only' => ! empty($_GET['title_only']),
        'sort' => (string) Util::get('sort', 'new'),
        // 搜索结果同样要遵守版块访问控制
        'hidden' => \App\Forum::hiddenFor($me),
    ];
    $hasQuery = $q !== '' || $filters['author'] !== '' || $filters['forum_id'] || $filters['days'];

    $notice = null;
    $truncated = false;
    $results = [];
    $total = 0;
    $pg = '';

    if ($hasQuery) {
        $guestMax = max(1, min(60, (int) $sv('search.guest_max', '5')));
        $guestWindow = max(60, min(3600, (int) $sv('search.guest_window', '600')));
        $memberMax = max(1, min(300, (int) $sv('search.member_max', '30')));
        $memberWindow = max(60, min(3600, (int) $sv('search.member_window', '60')));
        $maxResults = max(50, min(2000, (int) $sv('search.max_results', '500')));
        $exempt = $sv('search.mod_exempt', '1') === '1';

        // 版主及以上可豁免；其余按窗口计数（游客按 IP + 全站兜底池，会员按用户）
        $allowed = true;
        if (! ($exempt && $me && Perm::can($me, 'moderation.queue'))) {
            if ($me) {
                $allowed = Throttle::allow('search:u:' . (int) $me['id'], $memberMax, $memberWindow);
            } else {
                $allowed = Throttle::allow('search:ip:' . Util::ipHash(), $guestMax, $guestWindow);
                // 全站游客兜底池：固定 60 次 / 10 分钟，防止换 IP 分布式刷
                if ($allowed) {
                    $allowed = Throttle::allow('search:guest:pool', 60, 600);
                }
            }
        }

        if (! $allowed) {
            // 超限直接给提示，不执行任何数据库查询
            if ($me) {
                $retryMin = (int) ceil($memberWindow / 60);
                $notice = [
                    'guest' => false,
                    'hint' => '搜索太频繁，请稍后再试',
                    'register' => false,
                    'retry' => '或 ' . max(1, $retryMin) . ' 分钟后再试',
                ];
            } else {
                $registerOpen = \Core\Schema::setting('register.enabled', '1') === '1';
                $hint = trim($sv('search.guest_hint', '游客搜索次数已用完，注册会员可享更高搜索额度'));
                if (! $registerOpen) {
                    $hint = '游客搜索次数已用完，请稍后再试';
                } elseif ($hint === '') {
                    $hint = '游客搜索次数已用完，注册会员可享更高搜索额度';
                }
                $notice = [
                    'guest' => true,
                    'hint' => $hint,
                    'register' => $registerOpen,
                    'retry' => '或 ' . max(1, intdiv($guestWindow, 60)) . ' 分钟后再试',
                ];
            }
        } else {
            $total = \App\Search::count($filters);
            if ($total > $maxResults) {
                $total = $maxResults;
                $truncated = true;
            }
            // 总数封顶后 paginate 自动把页码压回上限内，深翻页不会产生大 OFFSET
            [$pg, $off, $lim] = array_values(Util::paginate($total, 15));
            $results = \App\Search::threads($filters, $off, min($lim, max(0, $maxResults - $off)));
        }
    }

    $forums = \App\Forum::forums();
    $view->page('search', compact('filters', 'results', 'pg', 'total', 'forums', 'notice', 'truncated'), '搜索');
}

/** 最新 / 热门 / 精华 */
function routeDiscover(string $mode, ?array $me, View $view): void
{
    $where = 't.deleted_at IS NULL AND t.status = ?';
    $params = ['published'];
    $order = 't.last_post_at DESC';
    $title = '最新主题';
    if ($mode === 'hot') {
        // 24h/7d 回复+浏览加权
        $since = gmdate('Y-m-d H:i:s', time() - 7 * 86400);
        $where .= ' AND t.last_post_at >= ?';
        $params[] = $since;
        $order = '(t.reply_count * 3 + t.view_count * 0.1) DESC';
        $title = '热门主题';
    } elseif ($mode === 'featured') {
        $where .= ' AND t.is_featured = 1';
        $order = 't.last_post_at DESC';
        $title = '精华主题';
    }
    // 当前访客无权访问的版块不出现在发现页
    $hidden = \App\Forum::hiddenFor($me);
    if ($hidden) {
        $where .= ' AND t.forum_id NOT IN (' . implode(',', array_fill(0, count($hidden), '?')) . ')';
        $params = array_merge($params, $hidden);
    }
    $total = (int) DB::scalar("SELECT COUNT(*) FROM threads t WHERE $where", $params);
    [$pg, $off, $lim] = array_values(Util::paginate($total, 20));
    $threads = DB::all("SELECT t.*,
                               CASE WHEN u.status = 'deleted' THEN '已注销用户' ELSE u.username END AS author,
                               u.avatar AS author_avatar, f.name AS forum_name,
                               CASE WHEN lu.status = 'deleted' THEN '已注销用户' ELSE lu.username END AS last_user,
                               COALESCE(lp.is_first, 1) AS last_is_first,
                               (SELECT COUNT(*) FROM polls pl WHERE pl.thread_id = t.id) AS has_poll
                        FROM threads t
                        JOIN users u ON u.id = t.user_id
                        JOIN forums f ON f.id = t.forum_id
                        LEFT JOIN posts lp ON lp.id = t.last_post_id AND lp.deleted_at IS NULL
                        LEFT JOIN users lu ON lu.id = COALESCE(lp.user_id, t.user_id)
                        WHERE $where ORDER BY $order LIMIT " . (int) $lim . ' OFFSET ' . (int) $off, $params);
    $view->page('discover', compact('threads', 'pg', 'mode', 'title'), $title);
}

/** 标签页 */
function routeTag(?array $me, View $view): void
{
    $id = (int) Util::get('id', 0);
    $tag = DB::one('SELECT * FROM tags WHERE id = ?', [$id]);
    if (! $tag) Util::abort(404, '标签不存在');
    $total = \App\Feature::threadCountByTag($id, $me);
    [$pg, $off, $lim] = array_values(Util::paginate($total, 20));
    $threads = \App\Feature::threadsByTag($id, $off, $lim, $me);
    $tags = \App\Feature::allTags();
    $view->page('tag', compact('tag', 'threads', 'pg', 'tags'), '标签：' . $tag['name']);
}

/** 全部标签 */
function routeTags(?array $me, View $view): void
{
    $tags = \App\Feature::allTags(100);
    $view->page('tags', compact('tags'), '标签');
}

/** 举报 */
function routeReport(?array $me, View $view): void
{
    $me = Auth::requireLogin();
    $error = null;
    if (Util::isPost()) {
        // 举报是写操作，也可能被拿来刷队列：每人每小时 10 条
        $key = 'report:' . (int) $me['id'];
        if (Throttle::tooMany($key, 10, 3600)) {
            $error = '举报提交太频繁，请稍后再试';
        } else {
            Throttle::hit($key, 3600);
            $result = \App\Feature::report((int) $me['id'], $_POST);
            if ($result === 'ok') {
                Util::flash('举报已提交，感谢你维护社区');
                Util::redirect('index.php');
            }
            $error = $result;
        }
    }
    $type = (string) Util::get('type', 'post');
    $targetId = (int) Util::get('id', 0);
    $view->page('report', compact('type', 'targetId', 'error'), '举报');
}

/** 订阅切换 */
function routeSubscribe(?array $me): void
{
    $me = Auth::requireLogin();
    $tid = (int) Util::post('thread_id', 0);
    $thread = \App\Forum::thread($tid);
    // 订阅通知里会带主题标题，同样要先确认可见性，避免靠猜 ID 订阅私密主题
    if (! $thread || ! empty($thread['deleted_at'])
        || (string) ($thread['status'] ?? 'published') !== 'published'
        || ! Perm::can($me, 'forum.view', (int) $thread['forum_id'])) {
        Util::abort(404, '主题不存在');
    }
    // 一键开关：已关注则取消，否则订阅「所有新回复 + @我」
    $cur = \App\Feature::subscription((int) $me['id'], $tid);
    $next = $cur === 'all' ? 'none' : 'all';
    \App\Feature::setSubscription((int) $me['id'], $tid, $next);
    Util::flash($next === 'all' ? '已关注此帖，有新回复或有人 @你 时会通知你' : '已取消关注');
    Util::redirect('index.php?r=thread.view&id=' . $tid . '#post-first');
}

/** 屏蔽用户 */
function routeBlock(?array $me): void
{
    $me = Auth::requireLogin();
    $uid = (int) Util::post('user_id', 0);
    if ($uid > 0) {
        $blocked = \App\Feature::toggleBlock((int) $me['id'], $uid);
        Util::flash($blocked ? '已屏蔽该用户' : '已取消屏蔽');
    }
    Util::redirect('index.php');
}

/** 草稿列表 */
function routeDrafts(?array $me, View $view): void
{
    $me = Auth::requireLogin();
    if (Util::isPost() && Util::get('act', '') === 'delete') {
        \App\Feature::deleteDraft((int) $me['id'], (int) Util::post('id', 0));
        Util::flash('草稿已删除');
        Util::redirect('index.php?r=drafts');
    }
    $drafts = \App\Feature::drafts((int) $me['id']);
    $view->page('drafts', compact('drafts'), '我的草稿');
}

/** 附件上传（AJAX） */
function routeUpload(?array $me): void
{
    // 上传走 fetch，未登录时必须回 JSON，否则前端拿到登录页 HTML 只会显示「上传失败」
    if (! $me) {
        Util::json(['ok' => false, 'error' => '登录状态已失效，请刷新页面重新登录后再上传'], 401);
    }
    // 上传是最容易拿来塞满磁盘的入口：每人每小时 60 次
    $key = 'upload:' . (int) $me['id'];
    if (Throttle::tooMany($key, 60, 3600)) {
        Util::json(['ok' => false, 'error' => '上传太频繁，请稍后再试'], 429);
    }
    Throttle::hit($key, 3600);
    try {
        $att = \App\Attachment::upload((int) $me['id'], $_FILES['file'] ?? []);
        Util::json(['ok' => true, 'id' => $att['id'], 'url' => 'index.php?r=attachment.download&id=' . $att['id'], 'name' => $att['name']]);
    } catch (\Throwable $e) {
        Util::json(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

/** 外链图片抓取转存（POST url）：与普通上传共用每人每小时 60 次的额度 */
function routeUploadUrl(?array $me): void
{
    if (! $me) {
        Util::json(['ok' => false, 'error' => '登录状态已失效，请刷新页面重新登录后再上传'], 401);
    }
    $key = 'upload:' . (int) $me['id'];
    if (Throttle::tooMany($key, 60, 3600)) {
        Util::json(['ok' => false, 'error' => '上传太频繁，请稍后再试'], 429);
    }
    Throttle::hit($key, 3600);
    try {
        $url = trim((string) Util::post('url', ''));
        if ($url === '') {
            throw new \InvalidArgumentException('请填写图片地址');
        }
        $att = \App\Attachment::uploadFromUrl((int) $me['id'], $url);
        Util::json([
            'ok' => true,
            'id' => $att['id'],
            'url' => 'index.php?r=attachment.download&id=' . $att['id'],
            'name' => $att['name'],
            'width' => $att['width'] ?? null,
            'height' => $att['height'] ?? null,
        ]);
    } catch (\Throwable $e) {
        Util::json(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

/** 附件下载 */
function routeAttachmentDownload(): void
{
    $id = (int) Util::get('id', 0);
    \App\Attachment::serve($id, Auth::user());
}

/** 我的关注（设置页 tab） */
function routeFollowing(?array $me, View $view): void
{
    $me = Auth::requireLogin();
    $subs = DB::all('SELECT s.*, t.title FROM subscriptions s JOIN threads t ON t.id = s.thread_id
                     WHERE s.user_id = ? ORDER BY s.created_at DESC', [$me['id']]);
    $view->page('following', compact('subs'), '我关注的');
}

/** 忘记密码：申请重置 */
function routeForgot(?array $me, View $view): void
{
    $done = false;
    if (Util::isPost()) {
        $email = trim((string) Util::post('email', ''));
        // 找回密码会触发发信，必须限流：否则可以拿它当邮件轰炸器，
        // 也能靠请求量把 SMTP 配额打光。三道闸：IP+邮箱、IP 总量、邮箱全局。
        // 最后一道用原子 allow()，换 IP 也无法对同一邮箱反复发信。
        $one = 'forgot:' . Util::ipHash() . ':' . mb_strtolower($email);
        $all = 'forgot-ip:' . Util::ipHash();
        $mailKey = 'forgot-mail:' . mb_strtolower($email);
        if (! Throttle::tooMany($one, 5, 900)
            && ! Throttle::tooMany($all, 15, 3600)
            && Throttle::allow($mailKey, 4, 3600)) {
            Throttle::hit($one, 900);
            Throttle::hit($all, 3600);
            \App\User::requestPasswordReset($email);
        }
        // 无论邮箱是否存在、是否被限流，页面表现一致，避免被用来探测账号
        $done = true;
    }
    $view->page('forgot', compact('done'), '找回密码');
}

/** 重置密码：设置新密码 */
function routeReset(?array $me, View $view): void
{
    $token = (string) Util::input('token', '');
    $error = null;
    if (Util::isPost()) {
        $result = \App\User::resetPassword($token, (string) Util::post('new_password', ''));
        if ($result === 'ok') {
            Util::flash('密码已重置，请登录');
            Util::redirect('index.php?r=user.login');
        }
        $error = $result;
    }
    $view->page('reset', compact('token', 'error'), '重置密码');
}

/** RSS：全站最新主题 */
function routeRss(): void
{
    $site = \Core\Schema::setting('site.name', '叙核 NucTalk');
    $desc = \Core\Schema::setting('site.description', '');
    // 必须用绝对地址：多数 RSS 阅读器不会按 feed 自身地址补全相对链接
    $base = seoBase();
    $hidden = \App\Forum::hiddenForGuest();
    $where = 't.deleted_at IS NULL AND t.status = ?';
    $params = ['published'];
    if ($hidden) {
        $where .= ' AND t.forum_id NOT IN (' . implode(',', array_fill(0, count($hidden), '?')) . ')';
        $params = array_merge($params, $hidden);
    }
    $rows = DB::all('SELECT t.id, t.title, t.created_at,
                            CASE WHEN u.status = \'deleted\' THEN \'已注销用户\' ELSE u.username END AS username,
                            p.content_md
                     FROM threads t JOIN users u ON u.id=t.user_id
                     JOIN posts p ON p.thread_id=t.id AND p.is_first=1
                     WHERE ' . $where . '
                     ORDER BY t.last_post_at DESC LIMIT 30', $params);
    $items = '';
    foreach ($rows as $r) {
        $link = $base . '/index.php?r=thread.view&id=' . (int) $r['id'];
        // 与首页/搜索共用 plain()：它会整段丢掉 [pay]…[/pay]，
        // 直接 strip_tags 会把付费正文白送进公开订阅源。
        $snippet = mb_substr(strip_tags(\App\Search::plain((string) $r['content_md'])), 0, 200);
        $items .= "<item><title>" . htmlspecialchars($r['title'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</title>"
            . "<link>" . htmlspecialchars($link, ENT_XML1, 'UTF-8') . "</link>"
            . "<guid>" . htmlspecialchars($link, ENT_XML1, 'UTF-8') . "</guid>"
            . "<description>" . htmlspecialchars($snippet, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</description>"
            . "<author>" . htmlspecialchars($r['username'], ENT_XML1, 'UTF-8') . "</author>"
            . "<pubDate>" . date(DATE_RSS, strtotime($r['created_at'])) . "</pubDate></item>";
    }
    header('Content-Type: application/rss+xml; charset=utf-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>'
        . '<rss version="2.0"><channel>'
        . '<title>' . htmlspecialchars($site, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</title>'
        . '<link>' . htmlspecialchars($base, ENT_XML1, 'UTF-8') . '</link>'
        . '<description>' . htmlspecialchars($desc, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</description>'
        . $items . '</channel></rss>';
    exit;
}

/** 站点绝对地址：base_url 为空时按当前请求推导，保证 sitemap 里是绝对 URL */
function seoBase(): string
{
    $base = rtrim(\Core\Util::url(''), '/');
    if ($base === '' || $base[0] === '/') {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $scheme = (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $base = $scheme . '://' . $host . $base;
    }
    return rtrim($base, '/');
}

function routeSitemap(): void
{
    $base = seoBase();
    $now = gmdate('c');
    $hidden = \App\Forum::hiddenForGuest();
    $entries = [['loc' => $base . '/index.php', 'lastmod' => $now, 'freq' => 'hourly', 'pri' => '1.0']];
    foreach (DB::all('SELECT id FROM forums WHERE type="forum" AND status="open"') as $f) {
        if (in_array((int) $f['id'], $hidden, true)) {
            continue; // 游客打不开的版块不提交，避免爬虫撞 403
        }
        $entries[] = ['loc' => $base . '/index.php?r=forum.view&id=' . (int) $f['id'], 'lastmod' => $now, 'freq' => 'daily', 'pri' => '0.8'];
    }
    $sql = 'SELECT id, last_post_at FROM threads WHERE deleted_at IS NULL AND status = ?';
    $params = ['published'];
    if ($hidden) {
        $sql .= ' AND forum_id NOT IN (' . implode(',', array_fill(0, count($hidden), '?')) . ')';
        $params = array_merge($params, $hidden);
    }
    foreach (DB::all($sql . ' ORDER BY id DESC LIMIT 5000', $params) as $t) {
        $ts = $t['last_post_at'] ? (strtotime((string) $t['last_post_at'] . ' UTC') ?: time()) : time();
        $entries[] = [
            'loc' => $base . '/index.php?r=thread.view&id=' . (int) $t['id'],
            'lastmod' => gmdate('c', $ts), 'freq' => 'weekly', 'pri' => '0.6',
        ];
    }
    header('Content-Type: application/xml; charset=utf-8');
    echo '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
    foreach ($entries as $e) {
        echo '<url><loc>' . htmlspecialchars($e['loc'], ENT_XML1, 'UTF-8') . '</loc>'
            . '<lastmod>' . $e['lastmod'] . '</lastmod>'
            . '<changefreq>' . $e['freq'] . '</changefreq>'
            . '<priority>' . $e['pri'] . '</priority></url>';
    }
    echo '</urlset>';
    exit;
}

/** robots.txt（动态版；安装器还会生成一份静态文件，避免主机无重写时 404） */
function routeRobots(): void
{
    $base = seoBase();
    header('Content-Type: text/plain; charset=utf-8');
    // 禁止游客浏览时，整站对爬虫也是关着的：继续放行只会让搜索引擎抓到一堆登录页跳转，
    // 反而被判成「软 404」。这里明确关掉，站点不会被误伤。
    if (\Core\Schema::setting('site.guest_browse', '1') !== '1') {
        echo "User-agent: *\n"
            . "Disallow: /\n\n"
            . "# 本站当前仅对注册成员开放（站点设置 → 禁止游客浏览），暂不对外提供抓取。\n";
        exit;
    }
    echo "User-agent: *\n"
        . "Disallow: /index.php?r=admin\n"
        . "Disallow: /index.php?r=user.settings\n"
        . "Disallow: /index.php?r=user.password\n"
        . "Disallow: /index.php?r=user.sessions\n"
        . "Disallow: /index.php?r=message.view\n"
        . "Disallow: /index.php?r=messages\n"
        . "Allow: /\n\n"
        . 'Sitemap: ' . $base . "/index.php?r=sitemap\n";
    exit;
}

/** 会话管理：设备列表 + 远程登出 */
function routeSessions(?array $me, View $view): void
{
    $me = Auth::requireLogin();
    if (Util::isPost() && Util::post('act') === 'logout_all') {
        // 保留当前这一台设备，其余全部失效。
        // 删掉自己那行会让「退出其他设备」顺带把当前浏览器也踢下线，体验很怪。
        try {
            DB::run('DELETE FROM sessions WHERE user_id = ? AND id <> ?', [$me['id'], session_id()]);
        } catch (\Throwable $e) {
            error_log('[nuctalk] logout others: ' . $e->getMessage());
        }
        Util::flash('已登出其他设备');
    }
    $current = session_id();

    // 会话表出问题不能让整页 500：先按正常路径取，失败就补一次结构再重试；
    // 仍然失败则显示空列表 + 一句说明（错误写进 error_log）。
    $broken = false;
    try {
        $sessions = sessionsSnapshot((int) $me['id'], $current);
    } catch (\Throwable $e) {
        error_log('[nuctalk] sessions page: ' . $e->getMessage());
        try {
            \Core\Migrator::ensureSessions();
            $sessions = sessionsSnapshot((int) $me['id'], $current);
        } catch (\Throwable $e2) {
            error_log('[nuctalk] sessions page (after repair): ' . $e2->getMessage());
            $sessions = [];
            $broken = true;
        }
    }

    $view->page('sessions', compact('sessions', 'current', 'broken'), '登录设备');
}

/**
 * 取当前用户的登录设备清单，顺手做两件事：登记当前会话、清理垃圾会话。
 *
 * 清理规则：① 已经过期的「记住我」会话（到点就该作废）；② 没有「记住我」、
 * 又闲置超过 7 天的会话（浏览器关掉后那条 cookie 已经没了，这行再也接不回来）。
 * 阈值固定 7 天，与 SessionStore::gc 一致——以前跟着「登录保持」档位走，
 * 30 天档位下等于长期不清理。
 *
 * 注意：MySQL 8.0.16 起 DATETIME 列不能和空串比较（ERROR 1525: Incorrect
 * DATETIME value: ''），所以「没有到期时间」的判断按驱动分开写；
 * SQLite 的 TEXT 列里可能还留着老版本写入的空串，那边继续兼容。
 */
function sessionsSnapshot(int $uid, string $current): array
{
    $noExpiry = \Core\SessionStore::sqlNoExpiry();
    $hasExpiry = \Core\SessionStore::sqlHasExpiry();

    DB::run("DELETE FROM sessions WHERE {$hasExpiry} AND expires_at < ?", [gmdate('Y-m-d H:i:s')]);
    DB::run("DELETE FROM sessions WHERE {$noExpiry} AND last_active_at < ? AND id <> ?",
        [gmdate('Y-m-d H:i:s', time() - 7 * 86400), $current]);
    DB::insertIgnore('sessions', [
        'id' => $current, 'user_id' => $uid, 'ip_hash' => Util::ipHash(),
        'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        'last_active_at' => gmdate('Y-m-d H:i:s'),
        'expires_at' => ($_SESSION['_keep_until'] ?? '') !== '' ? (string) $_SESSION['_keep_until'] : null,
        'created_at' => gmdate('Y-m-d H:i:s'),
    ]);
    DB::run('UPDATE sessions SET last_active_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s'), $current]);
    return DB::all('SELECT id, ip_hash, user_agent, last_active_at, expires_at, created_at FROM sessions WHERE user_id = ? ORDER BY last_active_at DESC', [$uid]);
}

/** 收藏 / 取消收藏 */
function routeFavorite(?array $me): void
{
    $me = Auth::requireLogin();
    $tid = (int) Util::post('thread_id', 0);
    // 收藏本身会出现在「我的收藏」里（还能选择公开），所以必须先确认这个主题
    // 是当前用户能看的：否则改一下 thread_id 就能把私密版块的标题收进列表。
    $thread = \App\Forum::thread($tid);
    if (! $thread || ! empty($thread['deleted_at'])
        || (string) ($thread['status'] ?? 'published') !== 'published'
        || ! Perm::can($me, 'forum.view', (int) $thread['forum_id'])) {
        Util::flash('主题不存在或你无权访问', 'err');
        Util::redirect('index.php');
    }
    try {
        $on = \App\Favorites::toggle((int) $me['id'], $tid);
        Util::flash($on ? '已收藏，可在「我的收藏」里找到' : '已取消收藏');
    } catch (\Throwable $e) {
        Util::flash($e->getMessage(), 'err');
    }
    Util::redirect('index.php?r=thread.view&id=' . $tid);
}

/** 我的收藏 */
function routeFavorites(?array $me, View $view): void
{
    $me = Auth::requireLogin();
    $total = \App\Favorites::count((int) $me['id']);
    [$pg, $off, $lim] = array_values(Util::paginate($total, 20));
    $items = \App\Favorites::items((int) $me['id'], $off, $lim);
    $view->page('favorites', compact('items', 'pg', 'total'), '我的收藏');
}

/** 私信列表 */
function routeMessages(?array $me, View $view): void
{
    $me = Auth::requireLogin();
    $to = (int) Util::get('to', 0);
    if ($to > 0) {
        Util::redirect('index.php?r=message.view&id=0&to=' . $to);
    }
    $conversations = \App\Message::conversations((int) $me['id']);
    $unread = \App\Message::unreadCount((int) $me['id']);
    $view->page('messages', compact('conversations', 'unread'), '私信');
}

/** 单个会话（id=0 时按 to 参数开新会话） */
function routeMessageView(?array $me, View $view): void
{
    $me = Auth::requireLogin();
    $uid = (int) $me['id'];
    $convId = (int) Util::get('id', 0);
    $error = null;

    if ($convId > 0) {
        $conv = \App\Message::conversation($convId, $uid);
        if (! $conv) Util::abort(404, '会话不存在');
        \App\Message::markRead($convId, $uid);
        $messages = \App\Message::messages($convId);
        $peer = $conv['peer'];
    } else {
        $toId = (int) Util::get('to', 0);
        $peer = $toId > 0 ? DB::one('SELECT id,
                                            CASE WHEN status = \'deleted\' THEN \'已注销用户\' ELSE username END AS username,
                                            avatar, role
                                     FROM users WHERE id = ?', [$toId]) : null;
        if (! $peer) Util::abort(404, '收信人不存在');
        if ((int) $peer['id'] === $uid) Util::abort(404, '不能给自己发私信');
        $conv = null;
        $messages = [];
    }

    $view->page('message_view', compact('conv', 'messages', 'peer', 'error'), '私信');
}

/** 发送私信 */
function routeMessageSend(?array $me): void
{
    $me = Auth::requireLogin();
    $toId = (int) Util::post('to_id', 0);
    $body = (string) Util::post('body', '');
    // 私信限流：全局 20 条/分钟之外，再加一道「同一对会话 8 条/分钟」——
    // 原来只按发送者计数，脚本可以每分钟给同一人灌 20 条。两道都用原子 allow()。
    $key = 'pm:' . (int) $me['id'];
    $pairKey = 'pm-pair:' . (int) $me['id'] . ':' . $toId;
    if (! Throttle::allow($key, 20, 60) || ! Throttle::allow($pairKey, 8, 60)) {
        Util::flash('发送太频繁，请稍后再试', 'err');
        Util::redirect('index.php?r=message.view&id=0&to=' . $toId);
    }
    try {
        $convId = \App\Message::send((int) $me['id'], $toId, $body);
        Util::flash('私信已发送');
        Util::redirect('index.php?r=message.view&id=' . $convId);
    } catch (\Throwable $e) {
        Util::flash($e->getMessage(), 'err');
        Util::redirect('index.php?r=message.view&id=0&to=' . $toId);
    }
}
