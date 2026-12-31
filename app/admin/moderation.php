<?php

declare(strict_types=1);

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

use Core\Auth;
use Core\DB;
use Core\Perm;
use Core\Util;



function adminModeration(?array $me, $view): void
{
    adminGuard($me, 'moderation.queue');
    // act 既可能来自链接（审核队列用 ?act=approve），也可能来自主题页的按钮（表单体），两处都要认
    $action = (string) (Util::post('act', '') ?: Util::get('act', 'list'));
    if (Util::isPost()) {
        $id = (int) (Util::post('id', 0) ?: Util::get('id', 0));
        $tid = (int) (Util::post('thread_id', 0) ?: Util::get('thread_id', 0));
        $pid = (int) (Util::post('post_id', 0) ?: Util::get('post_id', 0));
        $backToThread = false;
        $done = '';
        $logAction = '';
        $redirect = '';
        $logged = false;

        if ($action === 'approve' || $action === 'reject') {
            // 审核动作必须限定在「这个楼层所属版块」的管辖范围内。
            // 只判 moderation.queue 会让 A 版版主批准/驳回 B 版的待审内容。
            $target = DB::one('SELECT p.id, t.forum_id FROM posts p JOIN threads t ON t.id = p.thread_id WHERE p.id = ?', [$id]);
            if (! $target) Util::abort(404, '内容不存在');
            Perm::require($me, 'moderation.queue', (int) $target['forum_id']);
            // 走 Forum::publishPost()：顺带补上发帖时没记的版块计数、最后回复，并通知作者
            $ok = $action === 'approve'
                ? \App\Forum::publishPost($id)
                : \App\Forum::rejectPost($id, mb_substr(trim((string) Util::post('reason', '')), 0, 120));
            $done = $action === 'approve'
                ? ($ok ? '已通过，内容现在对所有人可见' : '该内容已通过或不存在')
                : ($ok ? '已驳回，作者会收到通知' : '该内容已处理过');
        } elseif ($pid > 0 && in_array($action, ['post-hide', 'post-unhide', 'post-delete', 'post-restore'], true)) {
            // 单楼层版务：隐藏 / 恢复显示 / 删除 / 从回收站恢复。首帖跟随主题走，不在这里处理。
            $post = DB::one('SELECT id, thread_id, floor, is_first, status, user_id FROM posts WHERE id = ?', [$pid]);
            if (! $post) Util::abort(404, '楼层不存在');
            if ((int) $post['is_first'] === 1) {
                Util::flash('主楼请用主题管理里的「删除主题」', 'warn');
                Util::redirect('index.php?r=thread.view&id=' . (int) $post['thread_id']);
            }
            $tid = (int) $post['thread_id'];
            $thread = DB::one('SELECT id, forum_id, title, deleted_at FROM threads WHERE id = ?', [$tid]);
            if (! $thread) Util::abort(404, '主题不存在');
            $fid = (int) $thread['forum_id'];
            $backToThread = true;
            $reasonIn = mb_substr(trim((string) Util::post('reason', '')), 0, 120);

            if ($action === 'post-hide') {
                Perm::require($me, 'post.hide', $fid);
                DB::run('UPDATE posts SET status = ?, updated_at = ? WHERE id = ?', ['hidden', gmdate('Y-m-d H:i:s'), $pid]);
                $logAction = 'post_hide';
                $done = '楼层已隐藏（普通用户看到占位说明）';
            } elseif ($action === 'post-unhide') {
                Perm::require($me, 'post.hide', $fid);
                DB::run('UPDATE posts SET status = ?, updated_at = ? WHERE id = ?', ['published', gmdate('Y-m-d H:i:s'), $pid]);
                $logAction = 'post_unhide';
                $done = '楼层已恢复显示';
            } elseif ($action === 'post-delete') {
                Perm::require($me, 'post.delete.any', $fid);
                $done = \App\Forum::deletePostTree($pid, (int) $me['id'], $reasonIn)
                    ? '楼层已删除（进入回收站）'
                    : '该楼层已在回收站';
                $logAction = 'post_delete';
            } else {
                // post-restore：主题页占位条上的「恢复」
                Perm::require($me, 'post.restore', $fid);
                if (! empty($thread['deleted_at'])) {
                    Util::flash('所在主题还在回收站，请先恢复主题', 'warn');
                    Util::redirect('index.php?r=admin.recycle');
                }
                $done = \App\Forum::restorePost($pid, (int) $me['id'])
                    ? '楼层已从回收站恢复'
                    : '该楼层不在回收站';
                $logAction = 'post_restore';
            }

            // 隐藏 / 恢复显示在这里收口并通知；删除 / 恢复的计数收口与作者通知
            // 已由 Forum::deletePostTree() / restorePost() 统一处理（同一套规则，不重复发）。
            if (! in_array($logAction, ['post_delete', 'post_restore'], true)) {
                \App\Forum::settleThread($tid, [$fid]);
                $postAuthor = (int) ($post['user_id'] ?? 0);
                if ($postAuthor > 0 && $postAuthor !== (int) $me['id']) {
                    $postNote = [
                        'post_hide' => '被版主隐藏',
                        'post_unhide' => '已恢复显示',
                    ][$logAction] ?? '';
                    if ($postNote !== '') {
                        $floorNo = (int) ($post['floor'] ?? 0);
                        try {
                            \App\Forum::notify($postAuthor, 'mod', 'thread', $tid, (int) $me['id'],
                                '你在主题《' . (string) ($thread['title'] ?? '') . '》的回复'
                                . ($floorNo > 0 ? '（#' . $floorNo . ' 楼）' : '') . $postNote);
                        } catch (\Throwable $e) {
                            // 通知失败不影响版务操作本身
                        }
                    }
                }
            }
            DB::insert('moderation_actions', [
                'moderator_id' => (int) $me['id'],
                'action' => $logAction,
                'target_type' => 'post',
                'target_id' => $pid,
                'forum_id' => $fid,
                'reason' => $reasonIn !== '' ? $reasonIn : null,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $logged = true;
            $redirect = 'index.php?r=thread.view&id=' . $tid . ($action === 'post-delete' ? '' : '#post-' . $pid);
        } elseif ($tid > 0) {
            $thread = DB::one('SELECT id, forum_id, is_locked, is_pinned, is_featured, highlight, title, user_id FROM threads WHERE id = ?', [$tid]);
            if (! $thread) Util::abort(404, '主题不存在');
            $fid = (int) $thread['forum_id'];
            $backToThread = true;
            $moveName = '';

            if ($action === 'lock' || $action === 'unlock') {
                Perm::require($me, 'thread.lock', $fid);
                $to = $thread['is_locked'] ? 0 : 1;
                DB::run('UPDATE threads SET is_locked = ?, updated_at = ? WHERE id = ?', [$to, gmdate('Y-m-d H:i:s'), $tid]);
                $logAction = $to ? 'lock' : 'unlock';
                $done = $to ? '已锁定，普通用户不能继续回复' : '已解除锁定';
            } elseif ($action === 'pin') {
                // 3.5.0：置顶菜单改成下拉，带 scope（none/forum/category/site）。
                // 老主题/插件若仍提交不带 scope 的 pin，按原来的布尔切换处理，向后兼容。
                $scope = trim((string) Util::post('scope', ''));
                if ($scope !== '') {
                    // 分区/全站是跨版块操作，只有管理员能设；版主即使伪造表单也按
                    // 无权限处理（404，不泄露资源存在性），不能靠 setPin 里抛异常——
                    // 这里没有 try/catch，异常会变成 500。
                    if (in_array($scope, ['site', 'category'], true) && ! Perm::can($me, 'admin.content')) {
                        Util::abort(404, '页面不存在');
                    }
                    Perm::require($me, 'thread.pin', $fid);
                    try {
                        $done = \App\Forum::setPin($tid, $scope, $me);
                    } catch (\InvalidArgumentException $e) {
                        Util::flash($e->getMessage(), 'warn');
                        Util::redirect('index.php?r=thread.view&id=' . $tid);
                    }
                    $logAction = 'pin';
                } else {
                    Perm::require($me, 'thread.pin', $fid);
                    $to = $thread['is_pinned'] ? 0 : 1;
                    DB::run('UPDATE threads SET is_pinned = ?, pin_scope = ?, updated_at = ? WHERE id = ?',
                        [$to, $to ? 'forum' : 'none', gmdate('Y-m-d H:i:s'), $tid]);
                    $logAction = $to ? 'pin' : 'unpin';
                    $done = $to ? '已置顶（本版）' : '已取消置顶';
                }
            } elseif ($action === 'unpin') {
                Perm::require($me, 'thread.pin', $fid);
                \App\Forum::setPin($tid, 'none', $me);
                $logAction = 'unpin';
                $done = '已取消置顶';
            } elseif ($action === 'feature' || $action === 'unfeature') {
                Perm::require($me, 'thread.feature', $fid);
                $to = $thread['is_featured'] ? 0 : 1;
                DB::run('UPDATE threads SET is_featured = ?, updated_at = ? WHERE id = ?', [$to, gmdate('Y-m-d H:i:s'), $tid]);
                $logAction = $to ? 'feature' : 'unfeature';
                $done = $to ? '已设为精华' : '已取消精华';
            } elseif ($action === 'highlight') {
                Perm::require($me, 'thread.highlight', $fid);
                $color = (string) Util::post('color', '');
                if (! in_array($color, ['red', 'blue', 'green', 'orange'], true)) {
                    $color = 'red';
                }
                DB::run('UPDATE threads SET highlight = ?, updated_at = ? WHERE id = ?', [$color, gmdate('Y-m-d H:i:s'), $tid]);
                $logAction = 'highlight';
                $done = '已加亮标题';
            } elseif ($action === 'unhighlight') {
                Perm::require($me, 'thread.highlight', $fid);
                DB::run('UPDATE threads SET highlight = NULL, updated_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s'), $tid]);
                $logAction = 'unhighlight';
                $done = '已取消加亮';
            } elseif ($action === 'bold' || $action === 'unbold') {
                // 加粗与加亮共用「标题样式」权限：都是版主级操作，没必要再拆一个开关
                Perm::require($me, 'thread.highlight', $fid);
                $to = $action === 'bold' ? 1 : 0;
                DB::run('UPDATE threads SET title_bold = ?, updated_at = ? WHERE id = ?', [$to, gmdate('Y-m-d H:i:s'), $tid]);
                $logAction = $to ? 'bold' : 'unbold';
                $done = $to ? '标题已加粗' : '已取消加粗';
            } elseif ($action === 'delete') {
                Perm::require($me, 'thread.delete', $fid);
                // 整条主题连同所有楼层进回收站；计数收口与作者通知由 Forum::deletePostTree 统一处理
                $firstId = (int) DB::scalar('SELECT id FROM posts WHERE thread_id = ? AND is_first = 1', [$tid]);
                $okDel = $firstId > 0 && \App\Forum::deletePostTree($firstId, (int) $me['id'], (string) Util::post('reason', ''));
                $logAction = 'delete';
                $done = $okDel ? '主题已移入回收站' : '主题已在回收站';
                // 删除后主题页已不可访问，回到所属版块
                $backToThread = false;
                $redirect = 'index.php?r=forum.view&id=' . $fid;
            } elseif ($action === 'move') {
                // 3.5.0：移动改为「校验源版 + 目标版」，并且只有管理员能直移。
                // 版主的移动走 user.move.request（写申请单），由待办中心审核。
                Perm::require($me, 'thread.move', $fid);
                if (! Perm::can($me, 'admin.content')) {
                    Util::flash('版主移动主题需要提交申请，由管理员审核', 'warn');
                    Util::redirect('index.php?r=thread.view&id=' . $tid);
                }
                $to = (int) Util::post('forum_id', 0);
                $target = $to > 0 ? DB::one('SELECT id, name FROM forums WHERE id = ? AND type = ?', [$to, 'forum']) : null;
                if (! $target) {
                    Util::flash('目标版块不存在', 'warn');
                } elseif ($to === $fid) {
                    Util::flash('主题已经在该版块', 'warn');
                } else {
                    DB::run('UPDATE threads SET forum_id = ?, updated_at = ? WHERE id = ?', [$to, gmdate('Y-m-d H:i:s'), $tid]);
                    // 源版块减、目标版块加：靠重算，不靠 ±1
                    \App\Forum::settleThread($tid, [$fid, $to]);
                    $logAction = 'move';
                    $moveName = (string) $target['name'];
                    $done = '主题已移动到「' . $moveName . '」';
                    // 移动后原版块页已看不到它，直接把人送到新位置
                    $redirect = 'index.php?r=thread.view&id=' . $tid;
                    $backToThread = false;
                }
            }

            if ($done !== '' && ! $logged) {
                DB::insert('moderation_actions', [
                    'moderator_id' => (int) $me['id'],
                    'action' => $logAction,
                    'target_type' => 'thread',
                    'target_id' => $tid,
                    'forum_id' => $fid,
                    'reason' => mb_substr(trim((string) Util::post('reason', '')), 0, 255) ?: null,
                    'created_at' => gmdate('Y-m-d H:i:s'),
                ]);
                // 版务操作通知作者：置顶 / 加亮 / 加粗 / 精华 / 锁定 / 移动 / 删除
                // 通知类型用 mod（「版务」），与系统通知区分；同一主题多条未读会自动合并计数。
                $author = (int) ($thread['user_id'] ?? 0);
                if ($author > 0 && $author !== (int) $me['id']) {
                    $ttl = (string) ($thread['title'] ?? '');
                    $noteByAction = [
                        'lock' => '你的主题《' . $ttl . '》已被锁定，暂时不能回复',
                        'unlock' => '你的主题《' . $ttl . '》已解除锁定，可以继续回复',
                        'pin' => '你的主题《' . $ttl . '》' . $done,
                        'unpin' => '你的主题《' . $ttl . '》' . $done,
                        'feature' => '你的主题《' . $ttl . '》已被设为精华',
                        'unfeature' => '你的主题《' . $ttl . '》已取消精华',
                        'highlight' => '你的主题《' . $ttl . '》标题已被加亮',
                        'unhighlight' => '你的主题《' . $ttl . '》标题已取消加亮',
                        'bold' => '你的主题《' . $ttl . '》标题已被加粗',
                        'unbold' => '你的主题《' . $ttl . '》标题已取消加粗',
                        // 删除通知已由 Forum::deletePostTree() 统一发送（带可选原因、不带跳转链接）
                        'move' => '你的主题《' . $ttl . '》已移动到「' . $moveName . '」',
                    ];
                    $modNote = $noteByAction[$logAction] ?? '';
                    if ($modNote !== '') {
                        try {
                            \App\Forum::notify($author, 'mod', 'thread', $tid, (int) $me['id'], $modNote);
                        } catch (\Throwable $e) {
                            // 通知失败不影响版务操作本身
                        }
                    }
                }
            }
        }

        \App\User::audit((int) $me['id'], 'moderation.' . $action,
            $logged ? 'post' : ($backToThread || $tid ? 'thread' : 'post'), $logged ? $pid : ($tid ?: $id));
        Util::flash($done !== '' ? $done : '操作已提交', $done !== '' ? 'ok' : 'warn');
        Util::redirect($redirect !== '' ? $redirect : ($backToThread ? 'index.php?r=thread.view&id=' . $tid : 'index.php?r=admin.events'));
    }
    // 纯 GET 访问：这个页面已经并入待办中心，只保留 POST 处理器。
    // 帖内 8 个表单都 POST 到这里，所以路由不能删；但界面上不再需要这个列表页。
    Util::redirect('index.php?r=admin.events');
}



/** 待办中心：待审内容 + 举报 + 移动申请，三类事件一个入口 */
function adminEvents(?array $me, $view): void
{
    adminGuard($me, 'moderation.queue');
    include __DIR__ . '/../admin_events.php';
    eventsRender($me, $view);
}



/**
 * 内容管理（主题视角）：一行一个主题，按状态/版块/作者筛选，支持批量删除与批量通过。
 *
 * 回复楼层不再逐条列在这里：日常处置在主题页的版务菜单里，待审回复在待办中心，
 * 误删的楼层与主题统一在「回收站」（admin.recycle）找回。
 * 行内 act=row 仍接受任意 post_id，向后兼容旧链接（回复的通过/屏蔽/恢复仍可用）。
 */
function adminContent(?array $me, $view): void
{
    adminGuard($me, 'admin.content');
    $action = (string) Util::get('act', 'list');
    if (Util::isPost()) {
        $ids = array_map('intval', (array) Util::post('ids', []));
        $ids = array_slice(array_filter($ids), 0, 100);
        $reasonIn = mb_substr(trim((string) Util::post('reason', '')), 0, 120);
        // 列表里每行的快捷操作：通过 / 屏蔽 / 删除 / 恢复（post_id 为首帖 id；旧链接传回复 id 也兼容）
        if ($action === 'row') {
            $pid = (int) Util::post('post_id', 0);
            $op = (string) Util::post('op', '');
            $post = DB::one('SELECT p.id, p.thread_id, p.is_first, p.status, p.deleted_at FROM posts p WHERE p.id = ?', [$pid]);
            if (! $post) {
                Util::flash('帖子不存在', 'warn');
                Util::redirect('index.php?r=admin.content');
            }
            $fid = (int) DB::scalar('SELECT forum_id FROM threads WHERE id = ?', [(int) $post['thread_id']]);
            $now = gmdate('Y-m-d H:i:s');
            if ($op === 'publish') {
                // 首帖通过时主题状态、版块计数一起收口（publishPost 内部处理）
                $ok = \App\Forum::publishPost($pid);
                $msg = $ok ? '已通过' : '该内容已是发布状态';
            } elseif ($op === 'hide') {
                Perm::require($me, 'post.hide', $fid);
                DB::run('UPDATE posts SET status = ?, updated_at = ? WHERE id = ?', ['hidden', $now, $pid]);
                $msg = '已屏蔽（访客看到占位说明）';
            } elseif ($op === 'delete') {
                if ((int) $post['is_first'] === 1) {
                    Perm::require($me, 'thread.delete', $fid);
                } else {
                    Perm::require($me, 'post.delete.any', $fid);
                }
                // 首帖被删 = 整条主题与所有楼层一起进回收站；作者通知与计数收口在服务里统一处理
                $ok = \App\Forum::deletePostTree($pid, (int) $me['id'], $reasonIn);
                $msg = $ok ? '已删除（进入回收站）' : '该内容已在回收站';
            } elseif ($op === 'restore') {
                Perm::require($me, 'post.restore', $fid);
                // 首帖恢复时整条主题一起回来（restorePost 内部会识别 is_first），计数由它重算
                $ok = \App\Forum::restorePost($pid, (int) $me['id']);
                $msg = $ok ? '已从回收站恢复' : '该内容不在回收站';
            } else {
                $msg = '未知操作';
            }
            if (in_array($op, ['publish', 'hide', 'delete', 'restore'], true)) {
                DB::insert('moderation_actions', [
                    'moderator_id' => (int) $me['id'],
                    'action' => 'post_' . $op,
                    'target_type' => 'post',
                    'target_id' => $pid,
                    'forum_id' => null,
                    'reason' => $reasonIn !== '' ? $reasonIn : null,
                    'created_at' => $now,
                ]);
                \App\User::audit((int) $me['id'], 'content.row.' . $op, 'post', $pid);
            }
            Util::flash($msg);
            Util::redirect((string) (Util::post('back', '') ?: 'index.php?r=admin.content'));
        }
        if ($ids && $action === 'delete') {
            // 勾选的是主题 id：整条主题（连同全部楼层）进回收站
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $rows = DB::all("SELECT t.id, fp.id AS first_post_id
                             FROM threads t JOIN posts fp ON fp.thread_id = t.id AND fp.is_first = 1
                             WHERE t.id IN ($ph) AND t.deleted_at IS NULL", $ids);
            $done = 0;
            foreach ($rows as $row) {
                if (\App\Forum::deletePostTree((int) $row['first_post_id'], (int) $me['id'], $reasonIn)) {
                    $done++;
                }
            }
            \App\User::audit((int) $me['id'], 'content.delete', 'thread', 0);
            Util::flash('已删除 ' . $done . ' 条主题（进入回收站）');
        } elseif ($ids && $action === 'publish') {
            // 批量通过：勾选的是主题 id，逐条走 publishPost（首帖放行时同步 threads.status、版块计数与最后回复）
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $pids = DB::all("SELECT fp.id
                             FROM threads t JOIN posts fp ON fp.thread_id = t.id AND fp.is_first = 1
                             WHERE t.id IN ($ph) AND t.status = ?", array_merge($ids, ['pending']));
            $done = 0;
            foreach ($pids as $row) {
                if (\App\Forum::publishPost((int) $row['id'])) {
                    $done++;
                }
            }
            \App\User::audit((int) $me['id'], 'content.publish', 'thread', 0);
            Util::flash('已通过 ' . $done . ' 条主题');
        }
        Util::redirect('index.php?r=admin.content');
    }
    // 已经删除（进回收站）的主题不在这里列：删除后直接从本列表消失，
    // 统一去「回收站」恢复或彻底删除。status='deleted' 的旧数据同样排除。
    $where = ['t.deleted_at IS NULL', "t.status <> 'deleted'"];
    $params = [];
    if (($status = (string) Util::get('status', '')) !== '') { $where[] = 't.status = ?'; $params[] = $status; }
    if (($fid = (int) Util::get('forum_id', 0)) > 0) { $where[] = 't.forum_id = ?'; $params[] = $fid; }
    if (($author = trim((string) Util::get('author', ''))) !== '') { $where[] = 'u.username = ?'; $params[] = $author; }
    $w = implode(' AND ', $where);
    $total = (int) DB::scalar("SELECT COUNT(*) FROM threads t JOIN users u ON u.id = t.user_id WHERE $w", $params);
    [$pg, $off, $lim] = array_values(Util::paginate($total, 20));
    $threads = DB::all("SELECT t.id, t.title, t.status, t.created_at, t.deleted_at, t.reply_count, t.view_count,
                               t.forum_id, u.username, f.name AS forum_name,
                               fp.id AS first_post_id, fp.content_md,
                               (SELECT COUNT(*) FROM posts dp WHERE dp.thread_id = t.id AND dp.deleted_at IS NOT NULL AND dp.is_first = 0) AS deleted_posts
                        FROM threads t
                        JOIN users u ON u.id = t.user_id
                        JOIN forums f ON f.id = t.forum_id
                        JOIN posts fp ON fp.thread_id = t.id AND fp.is_first = 1
                        WHERE $w ORDER BY t.id DESC LIMIT " . (int) $lim . ' OFFSET ' . (int) $off, $params);
    $forums = \App\Forum::forums();
    $view->adminPage('admin/content', compact('threads', 'pg', 'forums', 'total'), '内容管理');
}



/**
 * 回收站：被删除的主题与单独删除的楼层统一在这里找回。
 *
 * 删主题时全部楼层一起进回收站（同一时间戳），恢复主题会一并带回；
 * 单独删除的楼层列在第二个页签，仅列所属主题仍在的（主题也删了的随主题一起恢复）。
 */
function adminRecycle(?array $me, $view): void
{
    adminGuard($me, 'admin.content');
    $type = (string) Util::get('type', 'thread') === 'post' ? 'post' : 'thread';
    if (Util::isPost()) {
        // 彻底删除（物理删除，不可恢复）：只处理回收站里的内容，逐个校验避免伪造 id 删掉在线内容
        if ((string) Util::post('act', 'restore') === 'purge') {
            Perm::require($me, 'recycle.purge');
            $type = (string) Util::post('type', $type) === 'post' ? 'post' : 'thread';
            $ids = array_map('intval', (array) Util::post('ids', []));
            $ids = array_slice(array_filter($ids), 0, 100);
            $done = 0;
            if ($ids) {
                $in = implode(',', array_fill(0, count($ids), '?'));
                if ($type === 'thread') {
                    $tids = array_map('intval', array_column(
                        DB::all("SELECT id FROM threads WHERE id IN ($in) AND deleted_at IS NOT NULL", $ids), 'id'));
                    if ($tids) {
                        $done = \App\Forum::purgeThreads($tids, (int) $me['id']);
                        foreach ($tids as $tid) {
                            \App\User::audit((int) $me['id'], 'recycle.purge', 'thread', $tid);
                        }
                    }
                } else {
                    // 只允许删「单独删除的楼层」：所属主题仍在，楼层已进回收站；首帖不在这里处理
                    $pids = array_map('intval', array_column(DB::all(
                        "SELECT p.id FROM posts p JOIN threads t ON t.id = p.thread_id
                         WHERE p.id IN ($in) AND p.is_first = 0 AND p.deleted_at IS NOT NULL AND t.deleted_at IS NULL",
                        $ids), 'id'));
                    if ($pids) {
                        $done = \App\Forum::purgePosts($pids, (int) $me['id']);
                        foreach ($pids as $pid) {
                            \App\User::audit((int) $me['id'], 'recycle.purge', 'post', $pid);
                        }
                    }
                }
            }
            if ($done > 0) {
                DB::insert('moderation_actions', [
                    'moderator_id' => (int) $me['id'],
                    'action' => 'recycle_purge',
                    'target_type' => $type === 'thread' ? 'thread' : 'post',
                    'target_id' => 0,
                    'forum_id' => null,
                    'reason' => null,
                    'created_at' => gmdate('Y-m-d H:i:s'),
                ]);
                Util::flash($type === 'thread'
                    ? '已彻底删除 ' . $done . ' 条主题（不可恢复）'
                    : '已彻底删除 ' . $done . ' 个楼层（不可恢复）');
            } else {
                Util::flash('没有可彻底删除的内容：只能删除回收站里的主题或单独删除的楼层', 'warn');
            }
            Util::redirect('index.php?r=admin.recycle&type=' . $type);
        }
        $pid = (int) Util::post('post_id', 0);
        $post = DB::one('SELECT p.id, p.thread_id, p.is_first, p.floor, t.forum_id, t.deleted_at AS thread_deleted
                         FROM posts p JOIN threads t ON t.id = p.thread_id WHERE p.id = ?', [$pid]);
        if (! $post) Util::abort(404, '内容不存在');
        Perm::require($me, 'post.restore', (int) $post['forum_id']);
        $ok = \App\Forum::restorePost($pid, (int) $me['id']);
        if ($ok) {
            \App\User::audit((int) $me['id'], 'recycle.restore', 'post', $pid);
            Util::flash((int) $post['is_first'] === 1 ? '主题已从回收站恢复' : '楼层已从回收站恢复');
        } else {
            Util::flash((int) $post['is_first'] !== 1 && ! empty($post['thread_deleted'])
                ? '所在主题还在回收站，请先恢复主题'
                : '该内容不在回收站', 'warn');
        }
        Util::redirect('index.php?r=admin.recycle&type=' . $type);
    }
    $where = ['1=1'];
    $params = [];
    if (($fid = (int) Util::get('forum_id', 0)) > 0) { $where[] = 't.forum_id = ?'; $params[] = $fid; }
    if (($author = trim((string) Util::get('author', ''))) !== '') { $where[] = 'u.username = ?'; $params[] = $author; }
    $w = implode(' AND ', $where);
    $totalThreads = (int) DB::scalar("SELECT COUNT(*) FROM threads t JOIN users u ON u.id = t.user_id
                                      WHERE t.deleted_at IS NOT NULL AND $w", $params);
    $totalPosts = (int) DB::scalar("SELECT COUNT(*) FROM posts p
                                    JOIN threads t ON t.id = p.thread_id
                                    JOIN users u ON u.id = p.user_id
                                    WHERE p.deleted_at IS NOT NULL AND p.is_first = 0 AND t.deleted_at IS NULL AND $w", $params);
    $total = $type === 'thread' ? $totalThreads : $totalPosts;
    [$pg, $off, $lim] = array_values(Util::paginate($total, 20));
    $items = [];
    if ($type === 'thread') {
        $items = DB::all("SELECT t.id, t.title, t.status, t.created_at, t.deleted_at, t.reply_count, t.forum_id,
                                 u.username AS author, f.name AS forum_name, fp.id AS first_post_id,
                                 (SELECT COUNT(*) FROM posts dp WHERE dp.thread_id = t.id AND dp.deleted_at = t.deleted_at) AS deleted_posts
                          FROM threads t
                          JOIN users u ON u.id = t.user_id
                          JOIN forums f ON f.id = t.forum_id
                          JOIN posts fp ON fp.thread_id = t.id AND fp.is_first = 1
                          WHERE t.deleted_at IS NOT NULL AND $w
                          ORDER BY t.deleted_at DESC, t.id DESC LIMIT " . (int) $lim . ' OFFSET ' . (int) $off, $params);
    } else {
        $items = DB::all("SELECT p.id, p.thread_id, p.floor, p.content_md, p.created_at, p.deleted_at,
                                 u.username AS author, t.title, t.forum_id, f.name AS forum_name, t.deleted_at AS thread_deleted
                          FROM posts p
                          JOIN threads t ON t.id = p.thread_id
                          JOIN users u ON u.id = p.user_id
                          JOIN forums f ON f.id = t.forum_id
                          WHERE p.deleted_at IS NOT NULL AND p.is_first = 0 AND t.deleted_at IS NULL AND $w
                          ORDER BY p.deleted_at DESC, p.id DESC LIMIT " . (int) $lim . ' OFFSET ' . (int) $off, $params);
    }
    $forums = \App\Forum::forums();
    $view->adminPage('admin/recycle', compact('type', 'items', 'pg', 'forums', 'total', 'totalThreads', 'totalPosts', 'me'), '回收站');
}



/** 举报管理 */
function adminReports(?array $me, $view): void
{
    adminGuard($me, 'moderation.queue');
    $action = (string) Util::get('act', 'list');
    if (Util::isPost()) {
        $id = (int) Util::post('id', 0);
        $decision = (string) Util::post('decision', '');
        if ($id > 0 && in_array($decision, ['resolved', 'dismissed'], true)) {
            // 列表按版主管辖范围过滤过，但处理入口原先没有同样的校验：
            // 直接 POST 一个列表里看不到的举报 id 就能越权驳回。这里补上同一把锁。
            if (! Perm::can($me, 'admin.content')) {
                $scope = DB::one("SELECT COALESCE(tp.forum_id, tt.forum_id) AS forum_id
                                  FROM reports r
                                  LEFT JOIN posts p ON r.target_type = 'post' AND p.id = r.target_id
                                  LEFT JOIN threads tp ON tp.id = p.thread_id
                                  LEFT JOIN threads tt ON r.target_type = 'thread' AND tt.id = r.target_id
                                  WHERE r.id = ?", [$id]);
                $fid = (int) ($scope['forum_id'] ?? 0);
                if (! $scope || $fid <= 0 || ! Perm::can($me, 'moderation.queue', $fid)) {
                    Util::flash('无权处理该举报', 'warn');
                    Util::redirect('index.php?r=admin.events');
                }
            }
            DB::run('UPDATE reports SET status = ?, handler_id = ?, handled_at = ? WHERE id = ?',
                [$decision === 'resolved' ? 'resolved' : 'dismissed', $me['id'], gmdate('Y-m-d H:i:s'), $id]);
            \App\User::audit((int) $me['id'], 'report.' . $decision, 'report', $id);

            // 3.5.0：举报栏「同时处罚作者」（可选）。表单带上 penalize=1 时，
            // 在同一次提交里把处罚也下下去，管理员不用再跳一趟。
            $penType = (string) Util::post('penalty_type', '');
            $msg = $decision === 'resolved' ? '已标记处理' : '已驳回举报';
            if ($decision === 'resolved' && in_array($penType, ['warning', 'mute', 'ban'], true)) {
                // 作者取「被举报的那一条」：帖子用 p.user_id，主题用 tt.user_id。
                // 早先写成 COALESCE(tp.user_id, tt.user_id)，取的是主题作者——
                // 举报的是 5 楼的回复，被处罚的却是楼主，属于处罚错人。
                $hit = DB::one("SELECT COALESCE(p.user_id, tt.user_id) AS author_id,
                                       COALESCE(tp.forum_id, tt.forum_id) AS forum_id
                                FROM reports r
                                LEFT JOIN posts p ON r.target_type='post' AND p.id=r.target_id
                                LEFT JOIN threads tp ON tp.id=p.thread_id
                                LEFT JOIN threads tt ON r.target_type='thread' AND tt.id=r.target_id
                                WHERE r.id = ?", [$id]);
                $targetId = (int) ($hit['author_id'] ?? 0);
                $tFid = (int) ($hit['forum_id'] ?? 0);
                if ($targetId > 0) {
                    try {
                        // 范围不能一律写全站：版主的处罚权限只在自己管的版块内，
                        // 全站范围会被 Penalty::issue() 直接拒掉，一键处罚对版主等于永远失败。
                        // 管理员走全站；版主落到这条举报所在版块。
                        $siteWide = Perm::can($me, 'admin.content');
                        $scopeType = $siteWide ? 'site' : 'forum';
                        $scopeId = $siteWide ? null : $tFid;
                        $daysRaw = (string) Util::post('penalty_days', '');
                        $days = $daysRaw === '' ? null : (int) $daysRaw;
                        if (! $siteWide) {
                            // 版主没有「永久」：没填或超过可设上限，就落到上限（默认 7 天）
                            $maxDays = \App\Penalty::maxDays($me);
                            if ($days === null || ($maxDays !== null && $days > $maxDays)) {
                                $days = $maxDays;
                            }
                        }
                        \App\Penalty::issue($me, $targetId, $penType, $scopeType, $scopeId, $days,
                            trim((string) Util::post('penalty_reason', '')) ?: '举报核实后处理',
                            ['source' => 'report', 'source_id' => $id]);
                        $msg = '举报已处理，并已对作者执行' . (\App\Penalty::TYPES[$penType] ?? '处罚');
                    } catch (\Throwable $e2) {
                        $msg = '举报已处理，但处罚未执行：' . $e2->getMessage();
                    }
                }
            }
            Util::flash($msg);
        }
        Util::redirect('index.php?r=admin.events');
    }
    // 纯 GET：这一页已并入待办中心，只保留表单处理器
    Util::redirect('index.php?r=admin.events');
}
