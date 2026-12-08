<?php

declare(strict_types=1);

/**
 * 待办中心（admin.events）。
 *
 * 三类事件一个入口：待审内容 / 举报 / 移动申请。
 * 这里只做「查询 + 展示 + 复用现有处理器」——
 * 审核与举报的提交仍然 POST 回 admin.moderation / admin.reports，
 * 不复制业务逻辑，避免两套实现走偏。移动申请因为处理器原本不存在，在本文件内处理。
 */

use Core\DB;
use Core\Perm;
use Core\Util;

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

function eventsRender(?array $me, $view): void
{
    // ---------- 移动申请的审核（唯一的本地写操作） ----------
    if (Util::isPost() && Util::post('act', '') !== '') {
        $act = (string) Util::post('act');
        if (in_array($act, ['move-approve', 'move-reject'], true)) {
            $rid = (int) Util::post('request_id', 0);
            $note = (string) Util::post('note', '');
            try {
                if ($act === 'move-approve') {
                    \App\MoveRequest::approve($rid, $me, $note);
                    Util::flash('已通过，主题已移动');
                } else {
                    \App\MoveRequest::reject($rid, $me, $note);
                    Util::flash('已拒绝该移动申请');
                }
            } catch (\Throwable $e) {
                Util::flash($e->getMessage(), 'err');
            }
            Util::redirect('index.php?r=admin.events');
        }
    }

    // ---------- 待审内容 ----------
    $pending = DB::all("SELECT p.id, p.floor, p.content_md, p.created_at, p.thread_id, p.is_first,
                               u.username, u.id AS author_id, t.title, t.forum_id, t.status AS thread_status,
                               f.name AS forum_name
                        FROM posts p JOIN users u ON u.id = p.user_id
                        JOIN threads t ON t.id = p.thread_id
                        LEFT JOIN forums f ON f.id = t.forum_id
                        WHERE p.status = 'pending'
                        ORDER BY p.id DESC LIMIT 100");
    $pending = array_values(array_filter($pending,
        fn ($p) => Perm::can($me, 'moderation.queue', (int) ($p['forum_id'] ?? 0))));

    // ---------- 举报 ----------
    $reports = DB::all("SELECT r.*, u.username AS reporter,
                               COALESCE(tp.forum_id, tt.forum_id) AS forum_id
                        FROM reports r
                        JOIN users u ON u.id = r.reporter_id
                        LEFT JOIN posts p ON r.target_type = 'post' AND p.id = r.target_id
                        LEFT JOIN threads tp ON tp.id = p.thread_id
                        LEFT JOIN threads tt ON r.target_type = 'thread' AND tt.id = r.target_id
                        ORDER BY r.status = 'pending' DESC, r.id DESC LIMIT 100");
    if (! Perm::can($me, 'admin.content')) {
        $reports = array_values(array_filter($reports, function ($r) use ($me) {
            $fid = (int) ($r['forum_id'] ?? 0);
            return $fid > 0 && Perm::can($me, 'moderation.queue', $fid);
        }));
    }
    // 举报对象的一句话摘要：帖子取前 60 字，主题取标题
    $reportTargets = [];
    foreach ($reports as $r) {
        $key = (string) $r['target_type'] . ':' . (int) $r['target_id'];
        if (isset($reportTargets[$key])) {
            continue;
        }
        if ((string) $r['target_type'] === 'post') {
            $row = DB::one("SELECT p.id, p.thread_id, p.content_md, u.username
                            FROM posts p LEFT JOIN users u ON u.id = p.user_id WHERE p.id = ?", [(int) $r['target_id']]);
            $reportTargets[$key] = $row ? [
                'text' => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $row['content_md']) ?? ''), 0, 60),
                'thread_id' => (int) $row['thread_id'],
                'author' => (string) ($row['username'] ?? ''),
            ] : null;
        } else {
            $row = DB::one('SELECT t.id, t.title, u.username FROM threads t
                            LEFT JOIN users u ON u.id = t.user_id WHERE t.id = ?', [(int) $r['target_id']]);
            $reportTargets[$key] = $row ? [
                'text' => (string) $row['title'],
                'thread_id' => (int) $row['id'],
                'author' => (string) ($row['username'] ?? ''),
            ] : null;
        }
    }

    $moves = \App\MoveRequest::pending($me);

    $counts = [
        'pending' => count($pending),
        'reports' => count(array_filter($reports, fn ($r) => (string) $r['status'] === 'pending')),
        'moves' => count($moves),
    ];

    $view->adminPage('admin/events', compact('pending', 'reports', 'reportTargets', 'moves', 'counts'), '待办中心');
}
