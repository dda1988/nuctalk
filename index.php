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
switch ($route) {
    case 'home':
        $tree = \App\Forum::forumTree($me ?: ['role' => 'guest']);
        // 首页信息流：20 条一页（1.2.3 起，之前写死 10 条且不能翻页）。
        // 权限过滤放到 SQL 里，而不是「查出来再跳过」——后者会让分页条的
        // 总条数与实际能看到的行数对不上，翻到第 2 页可能只剩两三行。
        $feedWhere = 't.deleted_at IS NULL AND t.status = ?';
        $feedParams = ['published'];
        $hiddenForums = \App\Forum::hiddenFor($me);
        if ($hiddenForums) {
            $feedWhere .= ' AND t.forum_id NOT IN (' . implode(',', array_fill(0, count($hiddenForums), '?')) . ')';
            $feedParams = array_merge($feedParams, $hiddenForums);
        }
        $feedTotal = (int) DB::scalar("SELECT COUNT(*) FROM threads t WHERE $feedWhere", $feedParams);
        [$pg, $off, $lim] = array_values(Util::paginate($feedTotal, 20));
        // last_user：最后一条可见楼层的作者；没有回复（或楼层已删）时退回主题作者，
        // 与论坛列表「最后发表」同一个口径。
        $latest = DB::all('SELECT t.*,
                                  CASE WHEN u.status = \'deleted\' THEN \'已注销用户\' ELSE u.username END AS author,
                                  u.avatar AS author_avatar, f.name AS forum_name,
                                  CASE WHEN lu.status = \'deleted\' THEN \'已注销用户\' ELSE lu.username END AS last_user,
                                  COALESCE(lp.is_first, 1) AS last_is_first
                           FROM threads t
                           JOIN users u ON u.id = t.user_id
                           JOIN forums f ON f.id = t.forum_id
                           LEFT JOIN posts lp ON lp.id = t.last_post_id AND lp.deleted_at IS NULL
                           LEFT JOIN users lu ON lu.id = COALESCE(lp.user_id, t.user_id)
                           WHERE ' . $feedWhere . '
                           ORDER BY t.last_post_at DESC
                           LIMIT ' . (int) $lim . ' OFFSET ' . (int) $off, $feedParams);
        // 「今日」按站点本地零点算：库里的时间是 UTC，直接 gmdate 零点会让北京时间的
        // 统计在早上 8 点才翻篇（前一天 8 点到今天 8 点算作「今天」）。
        $todayStart = \Core\Util::todayStartUtc();
        $stats = [
            'today' => (int) DB::scalar('SELECT COUNT(*) FROM posts WHERE created_at >= ? AND deleted_at IS NULL', [$todayStart]),
            'threads' => (int) DB::scalar('SELECT COUNT(*) FROM threads WHERE deleted_at IS NULL'),
            'posts' => (int) DB::scalar('SELECT COUNT(*) FROM posts WHERE deleted_at IS NULL'),
            'users' => (int) DB::scalar('SELECT COUNT(*) FROM users'),
        ];
        $todayByForum = [];
        foreach (DB::all('SELECT forum_id, COUNT(*) AS c FROM threads WHERE created_at >= ? AND deleted_at IS NULL GROUP BY forum_id', [$todayStart]) as $row) {
            $todayByForum[(int) $row['forum_id']] = (int) $row['c'];
        }
        $tags = array_values(array_filter(\App\Feature::allTags(12), fn ($t) => (int) $t['use_count'] > 0));
        $tags = array_slice($tags, 0, 8);
        $view->page('home', compact('tree', 'latest', 'stats', 'tags', 'todayByForum', 'pg', 'feedTotal'), '首页');
        break;

    case 'forum.view':
        $id = (int) Util::get('id', 0);
        $forum = \App\Forum::forum($id);
        if (! $forum || $forum['type'] !== 'forum') Util::abort(404, '版块不存在');
        if (\App\Forum::blocked($me, $id)) Util::abort(403, '你没有访问该版块的权限');
        Perm::require($me, 'forum.view', $id);
        // 3.5.1：版块内排序，白名单校验后再用；置顶始终第一由 Forum::threads 内部保证。
        $sort = (string) Util::get('sort', 'last');
        if (! in_array($sort, ['last', 'created', 'replies', 'featured'], true)) $sort = 'last';
        [$pg, $off, $lim] = array_values(Util::paginate(\App\Forum::threadCount($id), 20));
        $threads = \App\Forum::threads($id, $off, $lim, $sort);
        $desc = trim((string) ($forum['description'] ?? '')) !== ''
            ? (string) $forum['description']
            : $forum['name'] . ' — ' . count($threads) . ' 个主题';
        $view->page('forum', compact('forum', 'threads', 'pg', 'sort') + ['_desc' => $desc], $forum['name']);
        break;

    case 'thread.view':
        $id = (int) Util::get('id', 0);
        $thread = \App\Forum::thread($id);
        if (! $thread || $thread['deleted_at']) Util::abort(404, '主题不存在');
        $forum = \App\Forum::forum((int) $thread['forum_id']);
        // 待审主题：只有作者本人和管理人员能打开（看自己交上去的稿），其他人按不存在处理。
        $status = (string) ($thread['status'] ?? 'published');
        $isAuthor = $me && (int) $me['id'] === (int) $thread['user_id'];
        $canReview = $me && (Perm::can($me, 'moderation.queue', (int) $thread['forum_id']) || Perm::can($me, 'admin.content'));
        if ($status !== 'published' && ! $isAuthor && ! $canReview) {
            Util::abort(404, '主题不存在');
        }
        $pendingThread = $status !== 'published';
        if (\App\Forum::blocked($me, (int) $thread['forum_id'])) Util::abort(403, '你没有访问该版块的权限');
        Perm::require($me, 'forum.view', (int) $thread['forum_id']);
        // 浏览计数（会话内每主题只计一次，避免刷新刷量）
        $seenKey = 'seen_' . $id;
        if (empty($_SESSION[$seenKey])) {
            DB::run('UPDATE threads SET view_count = view_count + 1 WHERE id = ?', [$id]);
            $_SESSION[$seenKey] = 1;
        }
        [$pg, $off, $lim] = array_values(Util::paginate(\App\Forum::postCount($id, $pendingThread), 10));
        $posts = \App\Forum::posts($id, $off, $lim, $pendingThread);
        // 回复可见：隐藏段（[hide]…[/hide]）只有楼主、版主、管理员和「已经回复过的人」能看到，
        // 其他人这里就整段换成提示框 —— 未解锁者的响应里根本没有隐藏正文，不是靠 CSS 遮。
        // 判断放在这一层而不是模板里：主题模板有两份（themes/white 覆盖核心 views），
        // 判断放模板就得同步改两处，漏一处就是白送。
        // content_html_raw 留着给模板判断「这张附件图有没有在正文里出现过」——
        // 用处理过的 HTML 判断的话，隐藏段里的图会被当成「未引用的附件」列到正文外，
        // 等于把图本身露出去。
        $hideVisible = \App\Hide::canSee($thread, $me);
        $hideLoggedIn = $me !== null;
        foreach ($posts as &$hp) {
            $rawHtml = (string) ($hp['content_html'] ?? '');
            $hp['content_html_raw'] = $rawHtml;
            $hp['content_html'] = \App\Hide::gate($rawHtml, $hideVisible, $hideLoggedIn);
        }
        unset($hp);
        $tags = \App\Feature::threadTags($id);
        $poll = \App\Feature::poll($id);
        $subscription = $me ? \App\Feature::subscription((int) $me['id'], $id) : null;
        $isFav = $me ? \App\Favorites::has((int) $me['id'], $id) : false;
        $blockedIds = $me ? \App\Feature::blockedIds((int) $me['id']) : [];
        // 「引用」跳过来时，把被引用的那条从当前页里找出来，回复框上方给个预览。
        // 引用按钮只会出现在当前页的楼层上，所以这里不需要额外查库；
        // 万一分页/权限变化导致找不到，就退回只显示楼层号。
        $quotePost = null;
        $quoteId = (int) Util::get('quote', 0);
        if ($quoteId > 0) {
            foreach ($posts as $qp) {
                if ((int) $qp['id'] === $quoteId) {
                    $quotePost = $qp;
                    break;
                }
            }
        }
        $postIds = array_column($posts, 'id');
        $attachments = $postIds ? DB::all('SELECT id, post_id, original_name, mime, size_bytes FROM attachments WHERE post_id IN (' . implode(',', array_fill(0, count($postIds), '?')) . ')', $postIds) : [];
        // 版务操作记录：主题级 + 本主题下所有楼层级的，最近 20 条
        $modLogs = DB::all(
            'SELECT m.action, m.reason, m.created_at, m.target_type, m.target_id,
                    CASE WHEN u.status = \'deleted\' THEN \'已注销用户\' ELSE u.username END AS username, p.floor
             FROM moderation_actions m
             LEFT JOIN users u ON u.id = m.moderator_id
             LEFT JOIN posts p ON p.id = m.target_id AND m.target_type = ?
             WHERE (m.target_type = ? AND m.target_id = ?)
                OR (m.target_type = ? AND m.target_id IN (SELECT id FROM posts WHERE thread_id = ?))
             ORDER BY m.id DESC LIMIT 20',
            ['post', 'thread', $id, 'post', $id]
        );
        $authorIds = array_values(array_unique(array_column($posts, 'user_id')));
        // 本页作者当前的处罚状态：一次批量查，模板里直接读（逐层查就是 N+1）
        $authorPenalties = \App\Penalty::activeMap($authorIds);
        $view->page('thread', compact('thread', 'forum', 'posts', 'pg', 'tags', 'poll', 'subscription', 'blockedIds', 'attachments', 'isFav', 'modLogs', 'pendingThread', 'canReview', 'quotePost', 'quoteId', 'authorPenalties')
            // 摘要走 Search::plain 而不是 strip_tags：后者会把 BBCode 原样带进
            // meta description / og:description，付费段的正文就白送出去了。
            + ['_desc' => mb_substr(\App\Search::plain((string) ($posts[0]['content_md'] ?? '')), 0, 150)], $thread['title']);
        break;

    case 'thread.compose':
        $me = Auth::requireLogin();
        $allForums = \App\Forum::forums();
        $canPost = [];
        foreach ($allForums as $f) {
            if ($f['type'] === 'forum' && $f['status'] === 'open' && Perm::can($me, 'thread.create', (int) $f['id'])) {
                $canPost[] = $f;
            }
        }
        $view->page('thread_compose', compact('canPost'), '选择版块');
        break;

    case 'thread.create':
        $me = Auth::requireLogin();
        $forumId = (int) Util::get('forum_id', 0);
        $forum = \App\Forum::forum($forumId);
        if (! $forum || $forum['type'] !== 'forum') Util::abort(404, '版块不存在');
        // 关闭的版块：给一句人话再退回去。放到 Perm::require 之前是因为
        // require 失败统一 404，会员会以为链接坏了，其实是站长把版关了。
        if (\App\Forum::isClosed($forumId) && ! \App\Forum::bypassClosed($me)) {
            Util::flash('该版块已关闭，暂时不能发新主题', 'warn');
            Util::redirect('index.php?r=forum.view&id=' . $forumId);
        }
        Perm::require($me, 'thread.create', $forumId);
        $error ??= null;
        $form = [];
        if (Util::isPost()) {
            try {
                // 禁言拦截：本版禁言或全站禁言都不能发新主题
                \App\Penalty::assertCanPost($me, $forumId);
                if (Util::post('action') === 'draft') {
                    \App\Feature::saveDraft((int) $me['id'], $_POST + ['forum_id' => $forumId]);
                    Util::flash('草稿已保存');
                    Util::redirect('index.php?r=drafts');
                }
                // 发帖频控：普通会员每分钟 6 条，版主及以上豁免（批量管理不该被挡）。
                // 草稿不计入——它不产生公开内容。allow() 在锁内完成检查与计数，
                // 并发刷帖不会被同时放行。
                if (! Perm::can($me, 'moderation.queue')
                    && ! \Core\Throttle::allow('post.create:' . (int) $me['id'], 6, 60)) {
                    throw new \InvalidArgumentException('发帖太频繁，请稍后再试');
                }
                // 发帖验证码：后台可按用户组开启（普通会员默认需要，版主/管理员豁免）
                if (\Core\Captcha::enabled('post', $me) && ! \Core\Captcha::verify('post', (string) Util::post('captcha', ''))) {
                    throw new \InvalidArgumentException('验证码不正确，请重新输入');
                }
                $post = $_POST;
                if (! empty($post['attachment_ids']) && is_string($post['attachment_ids'])) {
                    $post['attachment_ids'] = array_filter(array_map('intval', explode(',', $post['attachment_ids'])));
                }
                $tid = \App\Forum::createThread($post, $me);
                // 实习会员发够帖子数就自动转正（规则在「用户组」里配）
                $promoted = \App\Group::maybePromote((int) $me['id']);
                $fresh = \App\Forum::thread($tid);
                $queued = ($fresh['status'] ?? 'published') !== 'published';
                Util::flash($queued
                    ? '已提交，主题需要审核通过后才会公开'
                    : '发布成功' . ($promoted ? '，你已转正为「' . $promoted['to'] . '」' : ''));
                Util::redirect('index.php?r=thread.view&id=' . $tid);
            } catch (\Throwable $e) {
                $error = $e->getMessage();
                // 失败（验证码错 / 标题超长 / 内容为空）时把刚写的内容带回去
                $form = \App\Forum::formEcho();
            }
        }
        $view->page('thread_form', compact('forum', 'error', 'form'), '发新主题');
        break;

    case 'post.reply':
        $me = Auth::requireLogin();
        // thread_id 既可来自查询串（回复表单页），也可来自表单体（编辑器嵌入在主题页时）
        $threadId = (int) Util::get('thread_id', (int) Util::post('thread_id', 0));
        $thread = \App\Forum::thread($threadId);
        if (! $thread) Util::abort(404, '主题不存在');
        // 同 thread.create：关版要回一句明确的话，不要变成 404
        if (\App\Forum::isClosed((int) $thread['forum_id']) && ! \App\Forum::bypassClosed($me)) {
            Util::flash('该版块已关闭，暂时不能回复', 'warn');
            Util::redirect('index.php?r=thread.view&id=' . $threadId);
        }
        Perm::require($me, 'thread.reply', (int) $thread['forum_id']);
        $error ??= null;
        $form = [];
        if (Util::isPost()) {
            try {
                \App\Penalty::assertCanPost($me, (int) $thread['forum_id']);
                // 回帖频控：普通会员每分钟 10 条，版主及以上豁免。
                if (! Perm::can($me, 'moderation.queue')
                    && ! \Core\Throttle::allow('post.reply:' . (int) $me['id'], 10, 60)) {
                    throw new \InvalidArgumentException('回复太频繁，请稍后再试');
                }
                if (\Core\Captcha::enabled('post', $me) && ! \Core\Captcha::verify('post', (string) Util::post('captcha', ''))) {
                    throw new \InvalidArgumentException('验证码不正确，请重新输入');
                }
                $pid = \App\Forum::reply($_POST + ['thread_id' => $threadId], $me);
                $promoted = \App\Group::maybePromote((int) $me['id']);
                $freshPost = \App\Forum::post($pid);
                $queued = ($freshPost['status'] ?? 'published') === 'pending';
                Util::flash($queued
                    ? '回复已提交，需要审核通过后才会公开'
                    : '回复成功' . ($promoted ? '，你已转正为「' . $promoted['to'] . '」' : ''));
                Util::redirect('index.php?r=thread.view&id=' . $threadId
                    . ($queued ? '' : '&page=' . max(1, (int) ceil(\App\Forum::postCount($threadId) / 10))));
            } catch (\Throwable $e) {
                $error = $e->getMessage();
                $form = \App\Forum::formEcho();
            }
        }
        $view->page('reply_form', compact('thread', 'error', 'form'), '回复主题');
        break;

    case 'post.edit':
        $me = Auth::requireLogin();
        $id = (int) Util::get('id', 0);
        $post = \App\Forum::post($id);
        if (! $post || $post['deleted_at']) Util::abort(404, '帖子不存在');
        // 编辑页本身也要鉴权：否则任何登录用户改 id 就能读到别人（甚至隐藏楼层）的正文
        if (! \App\Forum::canEditPost($post, $me)) Util::abort(404, '帖子不存在');
        $error ??= null;
        $form = [];
        if (Util::isPost()) {
            try {
                // 禁言期间也不能改自己的帖子（否则可以靠编辑把违规内容反复刷上去）
                \App\Penalty::assertCanPost($me, (int) \App\Forum::forumOfThread((int) $post['thread_id']));
                \App\Forum::editPost($_POST + ['post_id' => $id], $me);
                Util::flash('编辑成功');
                Util::redirect('index.php?r=thread.view&id=' . $post['thread_id']);
            } catch (\Throwable $e) {
                $error = $e->getMessage();
                $form = \App\Forum::formEcho();
            }
        }
        $view->page('post_edit', compact('post', 'error', 'form'), '编辑帖子');
        break;

    case 'post.like':
        $me = Auth::requireLogin();
        $id = (int) Util::get('id', 0);
        $post = \App\Forum::post($id);
        // 点赞会触发插件奖励，必须确认这条楼层此刻真的可见（未删除、已发布、版块可访问）
        if (! $post || ! \App\Forum::canViewPost($post, $me)) Util::abort(404, '帖子不存在');
        try {
            \App\Forum::like($id, $me);
        } catch (\InvalidArgumentException $e) {
            Util::abort(404, '帖子不存在');
        }
        Util::redirect('index.php?r=thread.view&id=' . $post['thread_id']);

    // ---------- 编辑器预览 ----------
    case 'post.preview':
        if (! $me) {
            Util::json(['ok' => false, 'error' => '请先登录'], 401);
        }
        $md = (string) Util::post('content', '');
        if (mb_strlen($md) > 20000) {
            $md = mb_substr($md, 0, 20000);
        }
        Util::json(['ok' => true, 'html' => \Core\Markdown::render($md)]);

    // ---------- 用户 ----------
    case 'user.password.force':
        // 强制改密页：只对 must_change_pw=1 的人开放；改完立刻放行。
        if (! $me) Util::redirect('index.php?r=user.login');
        if ((int) ($me['must_change_pw'] ?? 0) !== 1) Util::redirect('');
        $pwError = null;
        if (Util::isPost()) {
            try {
                \App\User::forceChangePassword(
                    (int) $me['id'],
                    (string) Util::post('new_password', ''),
                    (string) Util::post('new_password_confirm', '')
                );
                Util::flash('密码已修改，欢迎加入');
                Util::redirect('');
            } catch (\Throwable $e) {
                $pwError = $e->getMessage();
            }
        }
        $view->page('password_force', ['error' => $pwError], '修改初始密码');
        break;

    case 'user.login':
        if ($me) Util::redirect('');
        // 已过主密码、正在等二次验证密码的用户
        $spwdPending = ! empty($_SESSION['_spwd_pending']);
        if (Util::isPost()) {
            try {
                if ($spwdPending) {
                    if (\App\User::verifySecondPassword((string) Util::post('second_password', ''))) {
                        Util::flash('欢迎回来');
                        Util::redirect('');
                    }
                    $error = '二次验证密码不正确';
                } else {
                    // 验证码在「校验账号密码」之前先挡一道，避免机器人拿字典刷密码
                    if (\Core\Captcha::enabled('login') && ! \Core\Captcha::verify('login', (string) Util::post('captcha', ''))) {
                        throw new \InvalidArgumentException('验证码不正确，请重新输入');
                    }
                    \App\User::login($_POST);
                    if (! empty($_SESSION['_spwd_pending'])) {
                        $spwdPending = true;
                    } else {
                        Util::flash('欢迎回来');
                        Util::redirect('');
                    }
                }
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        }
        $view->page('login', [
            'error' => $error ?? null,
            'spwdPending' => $spwdPending,
            'needCaptcha' => ! $spwdPending && \Core\Captcha::enabled('login'),
        ], '登录');
        break;

    case 'user.register':
        if ($me) Util::redirect('');
        // 站长在「站点设置 → 注册与审核」里关掉注册后，这个路由整体关闭：
        // 既挡提交，也不给打开一张要填满才报错的表单。已登录用户不受影响（上面就跳走了）。
        if (\Core\Schema::setting('register.enabled', '1') !== '1') {
            Util::abort(403, '本站暂未开放注册');
        }
        if (Util::isPost()) {
            try {
                if (\Core\Captcha::enabled('register') && ! \Core\Captcha::verify('register', (string) Util::post('captcha', ''))) {
                    throw new \InvalidArgumentException('验证码不正确，请重新输入');
                }
                // 同一 IP 一小时最多注册 60 个账号。只统计成功注册：
                // 反复提交重名/格式错误不该把正常用户挡在门外。
                // 真正的机器人拦截交给验证码（开启时）与邮箱验证。
                $regKey = 'reg:' . Util::ipHash();
                if (\Core\Throttle::tooMany($regKey, 60, 3600)) {
                    throw new \InvalidArgumentException('注册太频繁，请稍后再试');
                }
                $u = \App\User::register($_POST);
                \Core\Throttle::hit($regKey, 3600);
                if (($u['status'] ?? 'active') === 'active') {
                    Auth::login((int) $u['id']);
                    Util::flash('注册成功，欢迎加入');
                    Util::redirect('');
                }
                // 需要验证：不自动登录，等邮箱确认或管理员审核
                Util::flash(! empty($u['mailed'])
                    ? '注册成功，验证邮件已发送，请到邮箱点击链接完成激活'
                    : '注册成功，请等待管理员审核通过后再登录');
                Util::redirect('index.php?r=user.login');
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        }
        $view->page('register', [
            'error' => $error ?? null,
            'needCaptcha' => \Core\Captcha::enabled('register'),
            'needVerify' => \Core\Schema::setting('register.verify', '0') === '1',
        ], '注册');
        break;

    case 'user.logout':
        $logoutUid = (int) (Auth::user()['id'] ?? 0);
        if ($logoutUid > 0) {
            \App\User::audit($logoutUid, 'user.logout', 'user', $logoutUid);
        }
        Auth::logout();
        Util::redirect('');

    case 'user.verify':
        // 邮箱验证链接：通过后从「等待验证」转为「实习会员」
        $res = \App\User::verifyEmail((string) Util::get('token', ''));
        if ($res === 'ok') {
            Util::flash('邮箱验证完成，账号已激活，可以登录了');
        } elseif ($res === 'expired') {
            Util::flash('验证链接已过期，请登录后联系管理员重新发送', 'err');
        } else {
            Util::flash('验证链接无效或已使用', 'err');
        }
        Util::redirect('index.php?r=user.login');

    case 'user.profile':
        $id = (int) Util::get('id', 0);
        $profileUser = DB::one('SELECT u.id, u.username, u.role, u.status, u.avatar, u.bio, u.email, u.group_id,
                                       u.post_count, u.thread_count, u.created_at,
                                       p.gender, p.show_gender, p.website, p.wechat, p.qq, p.signature, p.hide_email,
                                       p.show_contact, p.show_signature, p.show_favorites
                                FROM users u LEFT JOIN user_profiles p ON p.user_id = u.id
                                WHERE u.id = ?', [$id]);
        if (! $profileUser) Util::abort(404, '用户不存在');
        // 已注销账号：公开主页标题/页面标题统一显示「已注销用户」，资料与历史内容保留
        $profileUser['username'] = \App\User::shownName((string) $profileUser['username'], (string) ($profileUser['status'] ?? ''));
        $isSelf = $me && (int) $me['id'] === $id;

        // 「用户组 → 查看用户主页」关掉后，这一组的人不能再翻别人主页。
        // 这个开关以前只出现在后台权限矩阵里、前台没人读，等于勾了不生效；
        // 现在统一在这里把关：游客未登录 → 先去登录；已登录但组里没这权限 → 404
        // （与 Perm::require 一致，不暴露「这个用户存在」）。看自己不受限制。
        if (! $isSelf && ! Perm::can($me, 'user.view')) {
            if (! $me) {
                Util::flash('登录后才能查看会员主页', 'warn');
                Util::redirect('index.php?r=user.login');
            }
            Util::abort(404, '页面不存在');
        }
        // 收藏和签名、联系方式一样是「可公开但默认不公开」：作者在账号设置里勾了才对外露出。
        $showFav = $isSelf || (int) ($profileUser['show_favorites'] ?? 0) === 1;

        // Tab 是「个人主页的六个抽屉」：主题/回复对所有人可见；收藏看作者的隐私开关；
        // 草稿/关注/私信只给自己看（它们本质上是自己的工作区）。
        $tabLabels = [
            'posts' => '主题', 'replies' => '回复', 'favorites' => '收藏',
            'drafts' => '草稿', 'following' => '关注', 'messages' => '私信',
        ];
        $tabs = ['posts', 'replies'];
        if ($showFav) {
            $tabs[] = 'favorites';
        }
        if ($isSelf) {
            $tabs = array_merge($tabs, ['drafts', 'following', 'messages']);
        }
        $tab = (string) Util::get('tab', 'posts');
        if (! in_array($tab, $tabs, true)) $tab = 'posts';

        // 别人看你的主页时，只能看到「已发布」且自己有权访问的版块里的内容。
        // 本人看自己则保留完整列表（含待审主题），方便知道稿子交到哪一步了。
        $hiddenForums = \App\Forum::hiddenFor($me);
        $forumNotIn = $hiddenForums
            ? ' AND t.forum_id NOT IN (' . implode(',', array_fill(0, count($hiddenForums), '?')) . ')'
            : '';
        $forumNotInParams = $hiddenForums;
        $threadPublished = $isSelf ? '' : " AND t.status = 'published'";
        $replyThreadOk = $isSelf ? '' : " AND t.status = 'published' AND t.deleted_at IS NULL";

        $counts = [
            'posts' => (int) DB::scalar('SELECT COUNT(*) FROM threads t WHERE t.user_id = ? AND t.deleted_at IS NULL'
                . $threadPublished . $forumNotIn, array_merge([$id], $forumNotInParams)),
            'replies' => (int) DB::scalar("SELECT COUNT(*) FROM posts p JOIN threads t ON t.id = p.thread_id
                WHERE p.user_id = ? AND p.is_first = 0 AND p.deleted_at IS NULL AND p.status = 'published'"
                . $replyThreadOk . $forumNotIn, array_merge([$id], $forumNotInParams)),
            'favorites' => $showFav ? \App\Favorites::count($id, $isSelf ? [] : $hiddenForums, ! $isSelf) : 0,
            'drafts' => $isSelf ? (int) DB::scalar('SELECT COUNT(*) FROM drafts WHERE user_id = ?', [$id]) : 0,
            'following' => $isSelf ? (int) DB::scalar('SELECT COUNT(*) FROM subscriptions WHERE user_id = ?', [$id]) : 0,
            'messages' => $isSelf ? (int) DB::scalar('SELECT COUNT(*) FROM conversations WHERE user_low = ? OR user_high = ?', [$id, $id]) : 0,
        ];

        $items = [];
        $pg = '';
        switch ($tab) {
            case 'replies':
                [$pg, $off, $lim] = array_values(Util::paginate($counts['replies'], 20));
                $items = DB::all("SELECT p.id, p.floor, p.content_md, p.created_at, t.id AS thread_id, t.title
                                  FROM posts p JOIN threads t ON t.id = p.thread_id
                                  WHERE p.user_id = ? AND p.is_first = 0 AND p.deleted_at IS NULL AND p.status = 'published'"
                                  . $replyThreadOk . $forumNotIn . '
                                  ORDER BY p.id DESC LIMIT ? OFFSET ?',
                    array_merge([$id], $forumNotInParams, [$lim, $off]));
                break;
            case 'favorites':
                [$pg, $off, $lim] = array_values(Util::paginate($counts['favorites'], 20));
                $items = \App\Favorites::items($id, $off, $lim, $isSelf ? [] : $hiddenForums, ! $isSelf);
                break;
            case 'drafts':
                $items = \App\Feature::drafts($id);
                break;
            case 'following':
                $items = DB::all('SELECT s.*, t.id AS thread_id, t.title, t.reply_count, t.last_post_at
                                  FROM subscriptions s JOIN threads t ON t.id = s.thread_id
                                  WHERE s.user_id = ? ORDER BY s.created_at DESC', [$id]);
                break;
            case 'messages':
                $items = \App\Message::conversations($id);
                break;
            case 'posts':
            default:
                [$pg, $off, $lim] = array_values(Util::paginate($counts['posts'], 20));
                $items = DB::all('SELECT t.id, t.title, t.created_at, t.reply_count, t.view_count, t.last_post_at,
                                         f.name AS forum_name, f.id AS forum_id
                                  FROM threads t JOIN forums f ON f.id = t.forum_id
                                  WHERE t.user_id = ? AND t.deleted_at IS NULL'
                                  . $threadPublished . $forumNotIn . '
                                  ORDER BY t.id DESC LIMIT ? OFFSET ?',
                    array_merge([$id], $forumNotInParams, [$lim, $off]));
                break;
        }
        $view->page('profile', compact('profileUser', 'isSelf', 'showFav', 'tabs', 'tabLabels', 'tab', 'counts', 'items', 'pg'), $profileUser['username']);
        break;

    /**
     * 换头像：只保留「上传图片」与「恢复默认（名字首字）」两条路。
     * 早先那套内置卡通头像已经下线——风格众口难调，且每个站都长一样，
     * 默认统一用名字首字生成，谁都能认出自己。
     */
    case 'user.avatar':
        $me = Auth::requireLogin();
        $back = 'index.php?r=user.profile&id=' . (int) $me['id'];
        if (! Util::isPost()) Util::redirect($back);
        try {
            $act = (string) Util::post('act', 'upload');
            if ($act === 'upload') {
                // 上传前先校验：类型、大小、是否真的是图片，都在 Avatar::storeUpload 里做
                $value = \Core\Avatar::storeUpload($_FILES['avatar_file'] ?? [], $me['avatar'] ?? null);
                \App\User::setAvatar((int) $me['id'], $value);
                Util::flash('头像已更新');
            } else {
                // 恢复默认：清空字段，回落到名字首字；顺手删掉上一张上传的图
                \Core\Avatar::deleteUpload($me['avatar'] ?? null);
                \App\User::setAvatar((int) $me['id'], '');
                Util::flash('已恢复默认头像');
            }
        } catch (\Throwable $e) {
            Util::flash($e->getMessage(), 'err');
        }
        Util::redirect($back);

    case 'user.penalize':
        require __DIR__ . '/app/penalty_routes.php';
        penaltyPanel($me, $view, false);
        break;
    case 'user.penalty':
        require __DIR__ . '/app/penalty_routes.php';
        penaltySelfPage($me, $view);
        break;
    case 'user.move.request':
        require __DIR__ . '/app/penalty_routes.php';
        moveRequestRoute($me);
        break;
    case 'user.settings':
        $me = Auth::requireLogin();
        if (Util::isPost()) {
            try {
                \App\User::updateProfile((int) $me['id'], $_POST);

                // 修改密码：原密码 + 两次新密码。三格全空 = 本次不改，只更新其他资料
                $old = (string) Util::post('old_password', '');
                $newPwd = (string) Util::post('new_password', '');
                $newPwd2 = (string) Util::post('new_password_confirm', '');
                $pwdChanged = false;
                if ($old !== '' || $newPwd !== '' || $newPwd2 !== '') {
                    \App\User::changePassword((int) $me['id'], $old, $newPwd, $newPwd2);
                    $pwdChanged = true;
                }

                // 二次验证密码：勾选则开启；已开启时密码留空表示沿用旧密码
                \App\User::saveSecondPassword(
                    (int) $me['id'],
                    ! empty($_POST['second_password_enabled']),
                    (string) Util::post('second_password', ''),
                    (string) Util::post('second_password_confirm', ''),
                    ! empty($me['second_password_enabled'])
                );

                if ($pwdChanged) {
                    Auth::logout();
                    Util::flash('密码已修改，请用新密码重新登录');
                    Util::redirect('index.php?r=user.login');
                }
                Util::flash('资料已更新');
                Util::redirect('index.php?r=user.settings');
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        }
        // 重新取一次用户，保证刚保存的二次验证开关状态是对的
        $fresh = DB::one('SELECT * FROM users WHERE id = ?', [$me['id']]) ?: $me;
        $profile = DB::one('SELECT * FROM user_profiles WHERE user_id = ?', [$fresh['id']]) ?: [];
        $view->page('settings', ['profile' => $profile, 'error' => $error ?? null, 'u' => $fresh], '账号设置');
        break;

    case 'notifications':
        $me = Auth::requireLogin();
        $notes = \App\Forum::notifications((int) $me['id']);
        \App\Forum::markNotificationsRead((int) $me['id']);
        $view->page('notifications', compact('notes'), '通知');
        break;

    // ---------- 立项增强功能 ----------
    case 'search':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeSearch($me, $view);
        break;
    case 'latest':
    case 'hot':
    case 'featured':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeDiscover($route, $me, $view);
        break;
    case 'tag.view':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeTag($me, $view);
        break;
    case 'tags':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeTags($me, $view);
        break;
    case 'post.report':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeReport($me, $view);
        break;
    case 'favorite.toggle':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeFavorite($me);
        break;
    case 'favorites':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeFavorites($me, $view);
        break;
    case 'messages':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeMessages($me, $view);
        break;
    case 'message.view':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeMessageView($me, $view);
        break;
    case 'message.send':
        // 全站禁言期间不能发新私信（本版禁言不影响私信）
        if ($me) {
            try {
                \App\Penalty::assertCanPost($me);
            } catch (\Throwable $e) {
                Util::flash($e->getMessage(), 'warn');
                Util::redirect('index.php?r=messages');
            }
        }
        require __DIR__ . '/app/ExtraRoutes.php';
        routeMessageSend($me);
        break;
    case 'thread.subscribe':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeSubscribe($me);
        break;
    case 'thread.vote':
        $me = Auth::requireLogin();
        // 全站禁言期间不能投票（投票也是公开表达）
        try {
            \App\Penalty::assertCanPost($me);
        } catch (\Throwable $e) {
            Util::flash($e->getMessage(), 'warn');
            $back = (int) (DB::scalar('SELECT thread_id FROM polls WHERE id = ?', [(int) Util::post('poll_id', 0)]) ?? 0);
            Util::redirect($back > 0 ? 'index.php?r=thread.view&id=' . $back : 'index.php');
        }
        $pollId = (int) Util::post('poll_id', 0);
        $options = $_POST['options'] ?? [];
        $result = \App\Feature::vote($pollId, (array) $options, (int) $me['id']);
        if ($result === 'ok') {
            Util::flash('投票成功');
        } else {
            Util::flash($result);
        }
        $pollRow = DB::one('SELECT thread_id FROM polls WHERE id = ?', [$pollId]);
        Util::redirect('index.php?r=thread.view&id=' . (int) ($pollRow['thread_id'] ?? 0));
    case 'thread.poll_close':
        $me = Auth::requireLogin();
        if (! Util::isPost()) Util::redirect('index.php');
        $pollId = (int) Util::post('poll_id', 0);
        $result = \App\Feature::closePoll($pollId, $me);
        Util::flash($result === 'ok' ? '投票已结束' : $result, $result === 'ok' ? 'ok' : 'err');
        $pollRow = DB::one('SELECT thread_id FROM polls WHERE id = ?', [$pollId]);
        Util::redirect('index.php?r=thread.view&id=' . (int) ($pollRow['thread_id'] ?? 0));
        break;
    case 'user.block':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeBlock($me);
        break;
    case 'drafts':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeDrafts($me, $view);
        break;
    case 'attachment.upload':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeUpload($me);
        break;
    case 'attachment.upload_url':
        // 外链图片抓取转存（编辑器插入图片地址 / 粘贴清洗）：服务端抓取，避免跨域与防盗链
        require __DIR__ . '/app/ExtraRoutes.php';
        routeUploadUrl($me);
        break;
    case 'attachment.download':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeAttachmentDownload();
        break;
    case 'following':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeFollowing($me, $view);
        break;
    case 'user.forgot':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeForgot($me, $view);
        break;
    case 'user.reset':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeReset($me, $view);
        break;
    case 'user.sessions':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeSessions($me, $view);
        break;

    // ---------- 验证码图片 / 上传头像回放 ----------
    case 'captcha':
        \Core\Captcha::png((string) Util::get('s', 'login'));
        break;
    case 'avatar.serve':
        \Core\Avatar::serve((string) Util::get('k', ''));
        break;
    case 'announcement.dismiss':
        // 站点公告右上角的「×」：记在会话里，本次登录期间不再重复弹。
        // 退出登录会销毁会话，下次登录会重新出现；站长改了公告文字，key 变化后也会重新出现。
        $k = (string) Util::get('k', '');
        if (preg_match('/^[a-f0-9]{12}$/', $k)) {
            $_SESSION['ann_dismissed'] = $k;
        }
        http_response_code(204);
        exit;
    case 'avatar.letter':
        // 默认头像：名字首字。实时生成 SVG，不占磁盘、不用缩略图
        \Core\Avatar::serveLetter((string) Util::get('u', ''));
        break;
    case 'brand':
        // 站点 Logo / favicon 输出（设置里存的是文件名，见 Core\Branding）
        \Core\Branding::serve((string) Util::get('k', ''));
        break;
    case 'emoji':
        // 自托管表情 SVG（Fluent Emoji Flat，随包、无外部请求；长缓存）
        \Core\Emoji::serve((string) Util::get('c', ''));
        break;
    case 'plugin.asset':
        // 插件上传的公开素材（首页轮播图等）。data/ 整体禁读，所以走这里输出。
        \Core\Plugin::serveAsset((string) Util::get('slug', ''), (string) Util::get('k', ''));
        break;
    case 'rss':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeRss();
        break;
    case 'sitemap':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeSitemap();
        break;
    case 'robots':
        require __DIR__ . '/app/ExtraRoutes.php';
        routeRobots();
        break;

    // ---------- 后台 ----------
    case 'admin':
    case 'admin.dashboard':
        require __DIR__ . '/app/admin_routes.php';
        adminDashboard($me, $view);
        break;
    case 'admin.forums':
        require __DIR__ . '/app/admin_routes.php';
        adminForums($me, $view);
        break;
    case 'admin.users':
        require __DIR__ . '/app/admin_routes.php';
        adminUsers($me, $view);
        break;
    case 'admin.groups':
        require __DIR__ . '/app/admin_routes.php';
        adminGroups($me, $view);
        break;
    case 'admin.words':
        require __DIR__ . '/app/admin_routes.php';
        adminWords($me, $view);
        break;
    case 'admin.settings':
        require __DIR__ . '/app/admin_routes.php';
        adminSettings($me, $view);
        break;
    case 'admin.nav':
        require __DIR__ . '/app/admin_routes.php';
        adminNav($me, $view);
        break;
    case 'admin.update':
        require __DIR__ . '/app/admin_routes.php';
        adminUpdate($me, $view);
        break;
    case 'admin.audit':
        require __DIR__ . '/app/admin_routes.php';
        adminAudit($me, $view);
        break;
    case 'admin.moderation':
        require __DIR__ . '/app/admin_routes.php';
        adminModeration($me, $view);
        break;
    case 'admin.content':
        require __DIR__ . '/app/admin_routes.php';
        adminContent($me, $view);
        break;
    case 'admin.reports':
        require __DIR__ . '/app/admin_routes.php';
        adminReports($me, $view);
        break;
    case 'admin.events':
        require __DIR__ . '/app/admin_routes.php';
        adminEvents($me, $view);
        break;
    case 'admin.maintenance':
        require __DIR__ . '/app/admin_routes.php';
        adminMaintenance($me, $view);
        break;
    case 'admin.plugins':
        require __DIR__ . '/app/admin_routes.php';
        adminPlugins($me, $view);
        break;
    case 'admin.plugin':
        require __DIR__ . '/app/admin_routes.php';
        adminPlugin($me, $view);
        break;
    case 'plugin.page':
        require __DIR__ . '/app/ExtraRoutes.php';
        routePluginPage($me, $view);
        break;

    default:
        Util::abort(404, '页面不存在');
}
