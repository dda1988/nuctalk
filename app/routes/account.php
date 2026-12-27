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
