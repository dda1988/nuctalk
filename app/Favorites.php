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
 * 主题收藏。
 *
 * 与「关注此帖」区分：
 *  - 收藏是私人的书签，只出现在「我的收藏」，不发通知
 *  - 关注是订阅，有新回复 / @我 时进通知中心
 */
final class Favorites
{
    public static function has(int $uid, int $threadId): bool
    {
        if ($uid <= 0 || $threadId <= 0) return false;
        return (bool) DB::scalar('SELECT COUNT(*) FROM favorites WHERE user_id = ? AND thread_id = ?', [$uid, $threadId]);
    }

    /** 切换收藏状态，返回切换后是否为已收藏 */
    public static function toggle(int $uid, int $threadId): bool
    {
        $thread = DB::one('SELECT id FROM threads WHERE id = ? AND deleted_at IS NULL', [$threadId]);
        if (! $thread) {
            throw new \InvalidArgumentException('主题不存在');
        }
        if (self::has($uid, $threadId)) {
            DB::run('DELETE FROM favorites WHERE user_id = ? AND thread_id = ?', [$uid, $threadId]);
            return false;
        }
        DB::insert('favorites', [
            'user_id' => $uid,
            'thread_id' => $threadId,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        return true;
    }

    /**
     * @param int[] $hiddenForums 当前访客无权访问的版块（别人看你的主页时传入）
     * @param bool  $publishedOnly 只统计已发布主题（别人看你的主页时为 true）
     */
    public static function count(int $uid, array $hiddenForums = [], bool $publishedOnly = false): int
    {
        $where = 'f.user_id = ?';
        if ($publishedOnly) {
            $where .= " AND t.status = 'published' AND t.deleted_at IS NULL";
        }
        if ($hiddenForums) {
            $where .= ' AND t.forum_id NOT IN (' . implode(',', array_fill(0, count($hiddenForums), '?')) . ')';
        }
        return (int) DB::scalar(
            'SELECT COUNT(*) FROM favorites f JOIN threads t ON t.id = f.thread_id WHERE ' . $where,
            array_merge([$uid], array_map('intval', $hiddenForums))
        );
    }

    public static function items(int $uid, int $offset, int $limit, array $hiddenForums = [], bool $publishedOnly = false): array
    {
        $where = 'f.user_id = ?';
        if ($publishedOnly) {
            $where .= " AND t.status = 'published' AND t.deleted_at IS NULL";
        }
        if ($hiddenForums) {
            $where .= ' AND t.forum_id NOT IN (' . implode(',', array_fill(0, count($hiddenForums), '?')) . ')';
        }
        return DB::all(
            'SELECT f.created_at AS fav_at, t.id, t.title, t.reply_count, t.view_count, t.last_post_at,
                    CASE WHEN u.status = \'deleted\' THEN \'已注销用户\' ELSE u.username END AS author,
                    fo.name AS forum_name, fo.id AS forum_id
             FROM favorites f
             JOIN threads t ON t.id = f.thread_id AND t.deleted_at IS NULL
             JOIN users u ON u.id = t.user_id
             JOIN forums fo ON fo.id = t.forum_id
             WHERE ' . $where . '
             ORDER BY f.id DESC
             LIMIT ? OFFSET ?',
            array_merge([$uid], array_map('intval', $hiddenForums), [$limit, $offset])
        );
    }
}
