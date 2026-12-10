<?php

declare(strict_types=1);

namespace App;

use Core\DB;
use Core\Perm;
use Core\Util;

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

/**
 * 主题移动申请。
 *
 * 为什么要有它：`thread.move` 默认给版主，但版主只对自己版块的帖子负责——
 * 原来的实现只校验源版块，A 版版主能把帖直接扔进不管的 B 版，属于横向越权。
 * 现在的分工是：
 *  - 管理员（有 admin.content）：直接移动，立即生效，不写申请表；
 *  - 版主：只能提交申请，由管理员在待办中心通过或拒绝。
 */
final class MoveRequest
{
    /** 版主发起申请 */
    public static function create(int $threadId, int $toForumId, array $actor, string $reason = ''): int
    {
        $t = DB::one('SELECT id, forum_id, title, deleted_at FROM threads WHERE id = ?', [$threadId]);
        if (! $t || $t['deleted_at']) {
            throw new \InvalidArgumentException('主题不存在');
        }
        $from = (int) $t['forum_id'];
        Perm::require($actor, 'thread.move', $from);

        if (Perm::can($actor, 'admin.content')) {
            throw new \InvalidArgumentException('管理员可以直接移动主题，不需要提交申请');
        }
        if ($toForumId <= 0) {
            throw new \InvalidArgumentException('请选择目标版块');
        }
        if ($toForumId === $from) {
            throw new \InvalidArgumentException('目标版块与当前版块相同');
        }
        $target = DB::one("SELECT id, name FROM forums WHERE id = ? AND type = 'forum'", [$toForumId]);
        if (! $target) {
            throw new \InvalidArgumentException('目标版块不存在');
        }
        $dup = DB::one("SELECT id FROM move_requests WHERE thread_id = ? AND status = 'pending'", [$threadId]);
        if ($dup) {
            throw new \InvalidArgumentException('这篇主题已有待审核的移动申请');
        }

        $raw = trim($reason);
        $cleaned = preg_replace('/\s+/u', ' ', $raw);
        $reason = mb_substr(trim(is_string($cleaned) ? $cleaned : $raw), 0, 200);
        $rid = DB::insert('move_requests', [
            'thread_id' => $threadId,
            'from_forum_id' => $from,
            'to_forum_id' => $toForumId,
            'requested_by' => (int) ($actor['id'] ?? 0),
            'reason' => $reason !== '' ? $reason : null,
            'status' => 'pending',
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        self::notifyAdmins(
            (int) ($actor['id'] ?? 0),
            (string) ($actor['username'] ?? '版主'),
            '申请把主题「' . (string) $t['title'] . '」移动到「' . (string) $target['name'] . '」',
            (int) $t['id']
        );
        User::audit((int) ($actor['id'] ?? 0), 'thread.move.request', 'thread', $threadId);

        return $rid;
    }

    /** 待审核申请（按操作人管辖范围过滤） */
    public static function pending(?array $me, int $limit = 50): array
    {
        $rows = DB::all(
            "SELECT m.*, t.title, t.forum_id AS current_forum_id, t.user_id AS author_id,
                    ff.name AS from_name, tf.name AS to_name,
                    ru.username AS requester, au.username AS author
             FROM move_requests m
             JOIN threads t ON t.id = m.thread_id
             LEFT JOIN forums ff ON ff.id = m.from_forum_id
             LEFT JOIN forums tf ON tf.id = m.to_forum_id
             LEFT JOIN users ru ON ru.id = m.requested_by
             LEFT JOIN users au ON au.id = t.user_id
             WHERE m.status = 'pending' AND t.deleted_at IS NULL
             ORDER BY m.id DESC LIMIT " . max(1, min(200, $limit))
        );
        // 只有能管「源版块」的人看到这条申请（管理员本来全站通）
        return array_values(array_filter($rows,
            fn ($r) => Perm::can($me, 'moderation.queue', (int) ($r['current_forum_id'] ?? 0))));
    }

    public static function countPending(?array $me): int
    {
        return count(self::pending($me, 200));
    }

    /** 通过：真正移动主题 */
    public static function approve(int $rid, array $actor, string $note = ''): void
    {
        $row = self::loadPending($rid, $actor);
        $to = (int) $row['to_forum_id'];
        $from = (int) $row['current_forum_id'];
        $target = DB::one("SELECT id, name FROM forums WHERE id = ? AND type = 'forum'", [$to]);
        if (! $target) {
            throw new \InvalidArgumentException('目标版块已不存在，无法通过');
        }

        DB::run('UPDATE threads SET forum_id = ?, updated_at = ? WHERE id = ?',
            [$to, gmdate('Y-m-d H:i:s'), (int) $row['thread_id']]);
        DB::run("UPDATE move_requests SET status = 'approved', handler_id = ?, handled_at = ?, handle_note = ? WHERE id = ?",
            [(int) ($actor['id'] ?? 0), gmdate('Y-m-d H:i:s'), mb_substr(trim($note), 0, 200) ?: null, $rid]);

        // 源版块减、目标版块加。靠重算而不是 ±1：申请单从提交到审批之间
        // 主题可能又被删/被移动，按 ID 加减会算错。
        Forum::settleThread((int) $row['thread_id'], [$from, $to]);
        DB::insert('moderation_actions', [
            'moderator_id' => (int) ($actor['id'] ?? 0),
            'action' => 'move',
            'target_type' => 'thread',
            'target_id' => (int) $row['thread_id'],
            'forum_id' => $from,
            'reason' => '移动申请通过：' . (string) $target['name'],
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        User::audit((int) ($actor['id'] ?? 0), 'thread.move.approve', 'thread', (int) $row['thread_id']);

        Forum::notify((int) $row['requested_by'], 'event', 'thread', (int) $row['thread_id'],
            (int) ($actor['id'] ?? 0),
            '你申请的移动已通过：「' . (string) $row['title'] . '」已移动到「' . (string) $target['name'] . '」');
        // 作者也告知一声，免得在原版块找不到自己的帖子
        Forum::notify((int) $row['author_id'], 'event', 'thread', (int) $row['thread_id'],
            (int) ($actor['id'] ?? 0),
            '你的主题「' . (string) $row['title'] . '」已被移动到「' . (string) $target['name'] . '」');
    }

    public static function reject(int $rid, array $actor, string $note = ''): void
    {
        $row = self::loadPending($rid, $actor);
        DB::run("UPDATE move_requests SET status = 'rejected', handler_id = ?, handled_at = ?, handle_note = ? WHERE id = ?",
            [(int) ($actor['id'] ?? 0), gmdate('Y-m-d H:i:s'), mb_substr(trim($note), 0, 200) ?: null, $rid]);
        User::audit((int) ($actor['id'] ?? 0), 'thread.move.reject', 'thread', (int) $row['thread_id']);
        Forum::notify((int) $row['requested_by'], 'event', 'thread', (int) $row['thread_id'],
            (int) ($actor['id'] ?? 0),
            '你申请的移动被拒绝：「' . (string) $row['title'] . '」' . ($note !== '' ? '（' . trim($note) . '）' : ''));
    }

    private static function loadPending(int $rid, array $actor): array
    {
        if (! Perm::can($actor, 'admin.content')) {
            throw new \InvalidArgumentException('只有管理员可以审核移动申请');
        }
        $row = DB::one(
            "SELECT m.*, t.title, t.forum_id AS current_forum_id, t.user_id AS author_id
             FROM move_requests m JOIN threads t ON t.id = m.thread_id
             WHERE m.id = ? AND m.status = 'pending' AND t.deleted_at IS NULL",
            [$rid]
        );
        if (! $row) {
            throw new \InvalidArgumentException('申请不存在或已处理');
        }
        return $row;
    }

    /** 通知所有管理员与创始人（版主不在内，他们处理不了审核） */
    private static function notifyAdmins(int $actorId, string $actorName, string $text, int $threadId): void
    {
        try {
            $admins = DB::all("SELECT id FROM users WHERE role IN ('admin','founder') AND status <> 'deleted'");
        } catch (\Throwable $e) {
            return;
        }
        foreach ($admins as $a) {
            if ((int) $a['id'] === $actorId) {
                continue;
            }
            Forum::notify((int) $a['id'], 'event', 'thread', $threadId, $actorId, $actorName . ' ' . $text . '，等待审核');
        }
    }
}
