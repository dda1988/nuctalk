<?php

declare(strict_types=1);

namespace App;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\DB;

/**
 * 一对一私信。
 *
 * 数据模型：conversations 存「一对用户」的会话（user_low < user_high 保证唯一），
 * messages 存消息本体。不建"参与人"多对多表——论坛私信只需要一对一，
 * 用两列归一化就能避免重复会话，也省掉一次 JOIN。
 */
final class Message
{
    /** 未读总数（别人发给我的、且未读） */
    public static function unreadCount(int $uid): int
    {
        if ($uid <= 0) return 0;
        return (int) DB::scalar(
            'SELECT COUNT(*) FROM messages m
             JOIN conversations c ON c.id = m.conversation_id
             WHERE (c.user_low = ? OR c.user_high = ?) AND m.sender_id <> ? AND m.read_at IS NULL',
            [$uid, $uid, $uid]
        );
    }

    /** 会话列表（含对方信息、最后一条消息、未读数） */
    public static function conversations(int $uid, int $limit = 40): array
    {
        $rows = DB::all(
            'SELECT c.id, c.last_at, c.user_low, c.user_high,
                    m.body_md, m.sender_id, m.created_at AS msg_at,
                    u.id AS peer_id,
                    CASE WHEN u.status = \'deleted\' THEN \'已注销用户\' ELSE u.username END AS peer_name,
                    u.avatar AS peer_avatar
             FROM conversations c
             JOIN messages m ON m.id = c.last_message_id
             JOIN users u ON u.id = CASE WHEN c.user_low = ? THEN c.user_high ELSE c.user_low END
             WHERE c.user_low = ? OR c.user_high = ?
             ORDER BY c.last_at DESC
             LIMIT ?',
            [$uid, $uid, $uid, $limit]
        );
        $unread = self::unreadByConv($uid);
        foreach ($rows as &$row) {
            $row['unread'] = $unread[(int) $row['id']] ?? 0;
            $row['peer_id'] = (int) $row['peer_id'];
            $row['last_mine'] = (int) $row['sender_id'] === $uid;
        }
        return $rows;
    }

    /** @return array<int,int> conversation_id => 未读条数 */
    public static function unreadByConv(int $uid): array
    {
        $out = [];
        foreach (DB::all(
            'SELECT m.conversation_id, COUNT(*) AS c FROM messages m
             JOIN conversations c ON c.id = m.conversation_id
             WHERE (c.user_low = ? OR c.user_high = ?) AND m.sender_id <> ? AND m.read_at IS NULL
             GROUP BY m.conversation_id',
            [$uid, $uid, $uid]
        ) as $row) {
            $out[(int) $row['conversation_id']] = (int) $row['c'];
        }
        return $out;
    }

    /** 取会话并校验归属；不属于当前用户返回 null（调用方 404） */
    public static function conversation(int $convId, int $uid): ?array
    {
        $conv = DB::one('SELECT * FROM conversations WHERE id = ?', [$convId]);
        if (! $conv) return null;
        if ((int) $conv['user_low'] !== $uid && (int) $conv['user_high'] !== $uid) return null;
        $peerId = (int) $conv['user_low'] === $uid ? (int) $conv['user_high'] : (int) $conv['user_low'];
        $conv['peer'] = DB::one('SELECT id,
                                        CASE WHEN status = \'deleted\' THEN \'已注销用户\' ELSE username END AS username,
                                        avatar, role
                                 FROM users WHERE id = ?', [$peerId]);
        return $conv;
    }

    /** 会话内消息（按时间正序） */
    public static function messages(int $convId, int $limit = 100): array
    {
        return DB::all(
            'SELECT m.*,
                    CASE WHEN u.status = \'deleted\' THEN \'已注销用户\' ELSE u.username END AS sender,
                    u.avatar AS sender_avatar
             FROM messages m JOIN users u ON u.id = m.sender_id
             WHERE m.conversation_id = ?
             ORDER BY m.id ASC
             LIMIT ?',
            [$convId, $limit]
        );
    }

    /** 找到或创建两人会话，返回 conversation id */
    public static function findOrCreate(int $a, int $b): int
    {
        if ($a === $b) {
            throw new \InvalidArgumentException('不能给自己发私信');
        }
        $low = min($a, $b);
        $high = max($a, $b);
        $id = (int) DB::scalar('SELECT id FROM conversations WHERE user_low = ? AND user_high = ?', [$low, $high]);
        if ($id > 0) return $id;
        return DB::insert('conversations', [
            'user_low' => $low,
            'user_high' => $high,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /** 发送一条私信，返回 conversation id */
    public static function send(int $fromId, int $toId, string $body): int
    {
        $body = trim($body);
        if ($body === '') {
            throw new \InvalidArgumentException('私信内容不能为空');
        }
        if (mb_strlen($body) > 2000) {
            throw new \InvalidArgumentException('私信最多 2000 字');
        }
        $to = DB::one('SELECT id, status FROM users WHERE id = ?', [$toId]);
        if (! $to || ($to['status'] ?? '') !== 'active') {
            throw new \InvalidArgumentException('收信人不存在或已被停用');
        }

        $now = gmdate('Y-m-d H:i:s');
        $convId = self::findOrCreate($fromId, $toId);
        $msgId = DB::insert('messages', [
            'conversation_id' => $convId,
            'sender_id' => $fromId,
            'body_md' => $body,
            'created_at' => $now,
        ]);
        DB::run('UPDATE conversations SET last_message_id = ?, last_at = ? WHERE id = ?', [$msgId, $now, $convId]);

        // 收信人的会话未读靠 messages.read_at 统计，这里只补一条通知提醒
        try {
            \App\Forum::notify($toId, 'message', 'conversation', $convId, $fromId, '给你发来一条私信：' . mb_substr($body, 0, 40));
        } catch (\Throwable $e) {
            // 通知失败不影响私信投递
        }
        return $convId;
    }

    /** 把对方发给我的消息标记为已读 */
    public static function markRead(int $convId, int $uid): void
    {
        DB::run(
            'UPDATE messages SET read_at = ? WHERE conversation_id = ? AND sender_id <> ? AND read_at IS NULL',
            [gmdate('Y-m-d H:i:s'), $convId, $uid]
        );
    }
}
