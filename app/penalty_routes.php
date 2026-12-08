<?php

declare(strict_types=1);

/**
 * 前台处罚相关路由：
 *  - user.penalize   处罚面板（版主唯一入口，管理员也可从这里下处罚）
 *  - user.penalty    被处罚人自查页（只读）
 *  - user.move.request 版主提交移动申请
 */

use Core\Auth;
use Core\DB;
use Core\Perm;
use Core\Util;

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

/**
 * 处罚面板。后台（admin.users&act=penalize）与前台共用同一套逻辑，
 * 差别只在可用范围与时长：版主被锁在「自己管的版块 + ≤ N 天」。
 */
function penaltyPanel(?array $me, $view, bool $inAdmin = false): void
{
    $me = $me ?: Auth::requireLogin();
    // 前台入口：三种处罚权限任一为真才进来；都没有按 404 处理（避免探针）
    if (! $inAdmin) {
        $canAny = \App\Penalty::canIssue($me, 'warning') || \App\Penalty::canIssue($me, 'mute')
            || \App\Penalty::canIssue($me, 'ban');
        // 版主的处罚权限必须带版块才有意义（canIssue 不带 forumId 时对版主一律 false），
        // 而这个入口的版块要到下面才收敛出来，所以这里先看「有没有任何版主身份」。
        if (! $canAny && (string) ($me['role'] ?? '') === 'moderator') {
            $canAny = \App\Forum::moderatorForums((int) $me['id']) !== [];
        }
        if (! $canAny) {
            Util::abort(404, '页面不存在');
        }
    }

    $targetId = (int) (Util::get('id', Util::post('id', 0)) ?: 0);
    $target = $targetId > 0 ? DB::one('SELECT id, username, role, status, post_count, thread_count,
                                              created_at, last_seen_at, avatar, group_id
                                       FROM users WHERE id = ?', [$targetId]) : null;
    if (! $target) {
        if ($inAdmin) {
            Util::flash('用户不存在', 'warn');
            Util::redirect('index.php?r=admin.users');
        }
        Util::abort(404, '用户不存在');
    }

    $type = (string) Util::get('type', 'warning');
    if (! isset(\App\Penalty::TYPES[$type])) {
        $type = 'warning';
    }
    $forumId = (int) Util::get('forum', 0);
    $from = (string) Util::get('from', $inAdmin ? 'admin' : '');
    $tid = (int) Util::get('tid', 0);
    $error = null;

    // 可用范围：版主固定「本版」，管理员可选全站或任一版块
    $isSiteWide = Perm::can($me, 'admin.content');
    $myForums = [];
    if (! $isSiteWide) {
        foreach (\App\Forum::forums() as $f) {
            if (($f['type'] ?? '') === 'forum' && \App\Forum::isModerator((int) $f['id'], (int) $me['id'])) {
                $myForums[] = $f;
            }
        }
        if (! $myForums) {
            Util::abort(404, '页面不存在');
        }
        if ($forumId <= 0 || ! \App\Forum::isModerator($forumId, (int) $me['id'])) {
            $forumId = (int) $myForums[0]['id'];
        }
    }

    if (Util::isPost()) {
        try {
            $postType = (string) Util::post('type', $type);
            $scopeType = $isSiteWide ? (string) Util::post('scope_type', 'site') : 'forum';
            $scopeId = $scopeType === 'forum' ? (int) Util::post('scope_id', $forumId) : null;
            $daysRaw = (string) Util::post('days', '');
            $days = $daysRaw === '' ? null : (int) $daysRaw;
            $reason = (string) Util::post('reason', '');
            // 警告不涉及时长：视图在警告时禁用时长选择，浏览器根本不提交这个字段，
            // 所以不能把「空 days」当成永久处罚去要求二次确认（那样警告永远提交不了）。
            // 危险操作二次确认：封禁、以及禁言/封禁里的「永久」必须勾选。
            $needConfirm = ($postType === 'ban') || ($postType !== 'warning' && $days === null);
            if ($needConfirm && ! Util::post('confirm', false)) {
                throw new \InvalidArgumentException('这是不可轻率的操作，请勾选「我确认」后再提交');
            }
            \App\Penalty::issue($me, $targetId, $postType, $scopeType, $scopeId, $days, $reason);

            $label = \App\Penalty::TYPES[$postType] ?? '处罚';
            Util::flash('已对 ' . (string) $target['username'] . ' 执行' . $label . '，对方会收到通知', 'ok');
            if ($from === 'thread' && $tid > 0) {
                Util::redirect('index.php?r=thread.view&id=' . $tid . '#post-first');
            }
            if ($from === 'profile') {
                Util::redirect('index.php?r=user.profile&id=' . $targetId);
            }
            if ($inAdmin) {
                Util::redirect('index.php?r=admin.users&act=penalize&id=' . $targetId);
            }
            Util::redirect('index.php?r=user.penalize&id=' . $targetId . '&forum=' . $forumId);
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
    }

    $history = \App\Penalty::history($targetId, 40);
    $activeMap = \App\Penalty::statusOf($targetId);
    $maxDays = \App\Penalty::maxDays($me);
    $minReason = \App\Penalty::minReason();
    // 当前操作人能用的类型（按档位逐项判断，版主天然拿不到封禁）
    $types = [];
    foreach (\App\Penalty::TYPES as $k => $label) {
        if (\App\Penalty::canIssue($me, $k, $forumId > 0 ? $forumId : null)) {
            $types[$k] = $label;
        }
    }
    $allForums = $isSiteWide
        ? DB::all("SELECT id, name FROM forums WHERE type = 'forum' ORDER BY position, id")
        : $myForums;

    $view->{$inAdmin ? 'adminPage' : 'page'}(
        $inAdmin ? 'admin/penalize' : 'penalize',
        compact('target', 'history', 'activeMap', 'types', 'type', 'isSiteWide', 'myForums',
            'allForums', 'forumId', 'maxDays', 'minReason', 'error', 'from', 'tid', 'inAdmin'),
        '处罚 · ' . (string) $target['username']
    );
}

/** 被处罚人自查页（只读） */
function penaltySelfPage(?array $me, $view): void
{
    $me = Auth::requireLogin();
    $rows = \App\Penalty::history((int) $me['id'], 60);
    $view->page('penalty', compact('rows'), '我的处罚记录');
}

/** 版主提交移动申请 */
function moveRequestRoute(?array $me): void
{
    $me = Auth::requireLogin();
    if (! Util::isPost()) {
        Util::redirect('index.php');
    }
    $tid = (int) Util::post('thread_id', 0);
    $to = (int) Util::post('forum_id', 0);
    $reason = (string) Util::post('reason', '');
    try {
        \App\MoveRequest::create($tid, $to, $me, $reason);
        Util::flash('已提交移动申请，管理员审核后会通知你');
    } catch (\Throwable $e) {
        Util::flash($e->getMessage(), 'warn');
    }
    Util::redirect($tid > 0 ? 'index.php?r=thread.view&id=' . $tid : 'index.php');
}
