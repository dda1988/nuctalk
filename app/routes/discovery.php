<?php

declare(strict_types=1);

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

use Core\Auth;
use Core\DB;
use Core\Util;
use Core\View;
use Core\Perm;
use Core\Throttle;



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
