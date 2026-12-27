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
