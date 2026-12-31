<?php
/** Front route group: content.php */
declare(strict_types=1);

use Core\Auth;
use Core\DB;
use Core\Perm;
use Core\Util;
use Core\View;
if (! defined('NUCTALK_ROOT')) { http_response_code(404); exit; }
if (! in_array($route, ['home','forum.view','thread.view','thread.compose','thread.create','post.reply','post.edit','post.like','post.delete','post.preview'], true)) return;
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
        [$pg, $off, $lim] = array_values(Util::paginate(\App\Forum::threadCount($id), \App\Forum::perPage('threads')));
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
        // 有恢复权限的版主/管理员：把已删除的楼层也带出来，在原位置显示占位与恢复按钮。
        // 其余人查不到已删行；已删行的正文字段在这里直接清空，不交给模板。
        $canRestorePost = $me && Perm::can($me, 'post.restore', (int) $thread['forum_id']);
        $withDeleted = $canRestorePost && ! $pendingThread;
        [$pg, $off, $lim] = array_values(Util::paginate(\App\Forum::postCount($id, $pendingThread, $withDeleted), \App\Forum::perPage('posts')));
        $posts = \App\Forum::posts($id, $off, $lim, $pendingThread, $withDeleted);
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
            if (! empty($hp['deleted_at'])) {
                // 回收站占位：只需要楼层号、作者与删除时间，正文一律不往下传
                $hp['content_html'] = '';
                $hp['content_html_raw'] = '';
                $hp['content_md'] = '';
                continue;
            }
            $rawHtml = (string) ($hp['content_html'] ?? '');
            $hp['content_html_raw'] = $rawHtml;
            $hp['content_html'] = \Core\Emoji::upgradeUrls(\App\Hide::gate($rawHtml, $hideVisible, $hideLoggedIn));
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
                if ((int) $qp['id'] === $quoteId && empty($qp['deleted_at'])) {
                    $quotePost = $qp;
                    break;
                }
            }
        }
        $postIds = array_column(array_filter($posts, fn ($q) => empty($q['deleted_at'])), 'id');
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
        $view->page('thread', compact('thread', 'forum', 'posts', 'pg', 'tags', 'poll', 'subscription', 'blockedIds', 'attachments', 'isFav', 'modLogs', 'pendingThread', 'canReview', 'quotePost', 'quoteId', 'authorPenalties', 'canRestorePost')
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
                    . ($queued ? '' : '&page=' . max(1, (int) ceil(\App\Forum::postCount($threadId) / \App\Forum::perPage('posts')))));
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
        $view->page('post_edit', [
            'post' => $post, 'error' => $error, 'form' => $form,
            'postAtts' => \App\Attachment::byPost($id),
        ], '编辑帖子');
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

    case 'post.delete':
        // 会员删除自己的回复（post.delete.own）。主楼不走这里，请用主题管理里的删除主题。
        // 删除后进入回收站：版主/管理员可以在主题页原位恢复，或在后台「回收站」找回。
        $me = Auth::requireLogin();
        if (! Util::isPost()) {
            Util::redirect('index.php');
        }
        $id = (int) (Util::post('id', 0) ?: Util::get('id', 0));
        $post = \App\Forum::post($id);
        if (! $post || ! empty($post['deleted_at'])) {
            Util::abort(404, '帖子不存在');
        }
        $thread = \App\Forum::thread((int) $post['thread_id']);
        if (! $thread || ! empty($thread['deleted_at'])) {
            Util::abort(404, '主题不存在');
        }
        if ((int) $post['is_first'] === 1) {
            Util::flash('主楼不能在这里删除，请使用主题管理里的「删除主题」', 'warn');
            Util::redirect('index.php?r=thread.view&id=' . (int) $thread['id']);
        }
        if ((int) $post['user_id'] !== (int) $me['id']) {
            Util::abort(403, '只能删除自己的回复');
        }
        Perm::require($me, 'post.delete.own', (int) $thread['forum_id']);
        $ok = \App\Forum::deletePostTree($id, (int) $me['id']);
        if ($ok) {
            \App\User::audit((int) $me['id'], 'post.self_delete', 'post', $id);
            Util::flash('回复已删除（已进入回收站，如需找回可联系版主）');
        } else {
            Util::flash('该回复已被删除');
        }
        Util::redirect('index.php?r=thread.view&id=' . (int) $thread['id']);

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
}
$routeHandled = true;