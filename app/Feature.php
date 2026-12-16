<?php

declare(strict_types=1);

namespace App;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\DB;
use Core\Util;

/** 立项增强功能：标签、投票、订阅、已读、草稿、举报、屏蔽、附件。 */
final class Feature
{
    // ---------- 标签 ----------
    public static function threadTags(int $threadId): array
    {
        return DB::all('SELECT tg.id, tg.name, tg.slug FROM tags tg
                        JOIN tag_thread tt ON tt.tag_id = tg.id
                        WHERE tt.thread_id = ? ORDER BY tg.name', [$threadId]);
    }

    public static function syncTags(int $threadId, string $names): void
    {
        // 先记住旧标签：同步完按真实行数重算 use_count。
        // 原来只在插入时 +1、从来没人减过，改一次标签标签页的数字就虚涨一次。
        $old = array_map('intval', array_column(
            DB::all('SELECT tag_id FROM tag_thread WHERE thread_id = ?', [$threadId]), 'tag_id'));
        DB::run('DELETE FROM tag_thread WHERE thread_id = ?', [$threadId]);
        $parts = preg_split('/[,，\s]+/u', $names, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $parts = array_slice(array_unique($parts), 0, 5);
        $now = gmdate('Y-m-d H:i:s');
        $touched = [];
        foreach ($parts as $name) {
            $name = mb_substr(trim($name), 0, 32);
            if ($name === '') continue;
            $slug = self::tagSlug($name);
            $tagId = (int) DB::scalar('SELECT id FROM tags WHERE name = ?', [$name]);
            if (! $tagId) {
                DB::insertIgnore('tags', ['name' => $name, 'slug' => $slug, 'created_at' => $now]);
                $tagId = (int) DB::scalar('SELECT id FROM tags WHERE name = ?', [$name]);
            }
            if ($tagId) {
                DB::insertIgnore('tag_thread', ['tag_id' => $tagId, 'thread_id' => $threadId, 'created_at' => $now]);
                $touched[] = $tagId;
            }
        }
        self::recountTags(array_merge($old, $touched));
    }

    /** 按 tag_thread 的真实行数重算标签使用数（增、删都准，不用两处分别 ±1） */
    public static function recountTags(array $tagIds): void
    {
        foreach (array_unique(array_map('intval', $tagIds)) as $tagId) {
            if ($tagId <= 0) continue;
            // 必须给更新表起别名：配置了表前缀时 SQL 会被重写成 UPDATE nt_tags，
            // 子查询里再写裸名 tags.id 会找不到表（SQLite/MySQL 都报 unknown column）。
            DB::run('UPDATE tags AS tg SET use_count = (SELECT COUNT(*) FROM tag_thread tt WHERE tt.tag_id = tg.id) WHERE tg.id = ?', [$tagId]);
        }
    }

    public static function allTags(int $limit = 30): array
    {
        return DB::all('SELECT * FROM tags ORDER BY use_count DESC, id ASC LIMIT ' . (int) $limit);
    }

    /**
     * 标签下的主题。
     * 只列「已发布」的主题，并跳过当前访客无权访问的版块——
     * 早期版本只过滤 deleted_at，待审/驳回主题的标题会从标签页漏出来。
     */
    public static function threadsByTag(int $tagId, int $offset, int $limit, ?array $viewer = null): array
    {
        $where = "tt.tag_id = ? AND t.deleted_at IS NULL AND t.status = 'published'";
        $params = [$tagId];
        $hidden = Forum::hiddenFor($viewer);
        if ($hidden) {
            $where .= ' AND t.forum_id NOT IN (' . implode(',', array_fill(0, count($hidden), '?')) . ')';
            $params = array_merge($params, $hidden);
        }
        $params[] = $limit;
        $params[] = $offset;
        return DB::all('SELECT t.id, t.title, t.reply_count, t.view_count, t.last_post_at,
                               t.user_id, t.forum_id, t.is_pinned, t.pin_scope, t.is_locked,
                               t.is_featured, t.highlight, t.title_bold,
                               CASE WHEN u.status = \'deleted\' THEN \'已注销用户\' ELSE u.username END AS author
                        FROM threads t JOIN tag_thread tt ON tt.thread_id = t.id
                        JOIN users u ON u.id = t.user_id
                        WHERE ' . $where . '
                        ORDER BY t.last_post_at DESC LIMIT ? OFFSET ?', $params);
    }

    /** 标签下当前访客可见的主题数（与 threadsByTag 的过滤条件保持一致） */
    public static function threadCountByTag(int $tagId, ?array $viewer = null): int
    {
        $where = "tt.tag_id = ? AND t.deleted_at IS NULL AND t.status = 'published'";
        $params = [$tagId];
        $hidden = Forum::hiddenFor($viewer);
        if ($hidden) {
            $where .= ' AND t.forum_id NOT IN (' . implode(',', array_fill(0, count($hidden), '?')) . ')';
            $params = array_merge($params, $hidden);
        }
        return (int) DB::scalar('SELECT COUNT(*) FROM threads t JOIN tag_thread tt ON tt.thread_id = t.id WHERE ' . $where, $params);
    }

    private static function slug(string $name): string
    {
        // 先 trim 再判空：中文标签（「安装」「建议」）经过替换只剩「-」，
        // 原来的顺序是把「-」trim 成空串后直接返回，slug 落库变成空值。
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
        return $slug === '' ? 'tag-' . substr(md5($name), 0, 8) : $slug;
    }

    /**
     * 标签 slug：可读优先，撞了就拼一段名字哈希。
     *
     * 中文标签经过 slug() 只剩里面的数字/字母（「问题2」「版本2」都变成 `2`），
     * 而 tags.slug 上有唯一索引，insertIgnore 会静默丢掉第二条 —— 用户以为加了两个标签，
     * 实际只存进去一个。这里发现 slug 被别的标签占着就补哈希。
     */
    private static function tagSlug(string $name): string
    {
        $slug = self::slug($name);
        // 注意 scalar() 查不到行时返回 false（不是 null），别用 !== null 判断
        $owner = DB::scalar('SELECT name FROM tags WHERE slug = ?', [$slug]);
        if ($owner !== false && $owner !== null && (string) $owner !== $name) {
            $slug .= '-' . substr(md5($name), 0, 6);
            if (DB::scalar('SELECT id FROM tags WHERE slug = ?', [$slug])) {
                $slug = 'tag-' . md5($name);
            }
        }
        return $slug;
    }

    // ---------- 投票 ----------
    public static function poll(int $threadId): ?array
    {
        $poll = DB::one('SELECT * FROM polls WHERE thread_id = ?', [$threadId]);
        if (! $poll) return null;
        $poll['options'] = DB::all('SELECT * FROM poll_options WHERE poll_id = ? ORDER BY position ASC, id ASC', [$poll['id']]);
        return $poll;
    }

    public static function createPoll(int $threadId, array $in): void
    {
        $question = trim((string) ($in['poll_question'] ?? ''));
        $raw = $in['poll_options'] ?? [];
        $options = array_values(array_filter(array_map('trim', (array) $raw), fn($v) => $v !== ''));
        if ($question === '' || count($options) < 2) return; // 投票可选，不合法则忽略
        $now = gmdate('Y-m-d H:i:s');
        $pid = DB::insert('polls', [
            'thread_id' => $threadId, 'question' => mb_substr($question, 0, 200),
            'is_multiple' => ! empty($in['poll_multiple']) ? 1 : 0, 'created_at' => $now,
        ]);
        foreach ($options as $i => $label) {
            DB::insert('poll_options', ['poll_id' => $pid, 'label' => mb_substr($label, 0, 200), 'position' => $i]);
        }
    }

    public static function vote(int $pollId, array $optionIds, int $uid): string
    {
        $poll = DB::one('SELECT * FROM polls WHERE id = ?', [$pollId]);
        if (! $poll) return '投票不存在';
        // 投票也要跟着主题走：待审/已删除的主题、无权访问的版块都不能投
        $ctx = DB::one('SELECT t.status, t.forum_id, t.deleted_at FROM threads t WHERE t.id = ?', [(int) $poll['thread_id']]);
        if (! $ctx || $ctx['deleted_at'] || (string) $ctx['status'] !== 'published') return '投票不存在';
        $voter = DB::one('SELECT * FROM users WHERE id = ?', [$uid]);
        if (! $voter || (string) $voter['status'] !== 'active') return '请先登录后再投票';
        if (! \Core\Perm::can($voter, 'forum.view', (int) $ctx['forum_id'])
            || \App\Forum::blocked($voter, (int) $ctx['forum_id'])) {
            return '投票不存在';
        }
        // ends_at 存的是 UTC（全站 DB 时间都用 gmdate），必须显式按 UTC 解析，
        // 否则服务器在 +8 区会把结束时间多算 8 小时。
        if (! empty($poll['ends_at']) && strtotime((string) $poll['ends_at'] . ' UTC') <= time()) return '投票已结束';
        $valid = DB::all('SELECT id FROM poll_options WHERE poll_id = ?', [$pollId]);
        $validIds = array_column($valid, 'id');
        $optionIds = array_values(array_unique(array_map('intval', $optionIds)));
        if (! $optionIds) return '请选择选项';
        foreach ($optionIds as $oid) if (! in_array($oid, $validIds, true)) return '选项无效';
        if (empty($poll['is_multiple']) && count($optionIds) > 1) return '该投票为单选';
        // 顺序重复在这里挡掉，给出明确提示；并发重复由事务内参与表的唯一索引兜底。
        // 不能把唯一索引改成 (poll_id,user_id)：多选投票本来就要一人多行。
        if (self::hasVoted($pollId, $uid)) return '你已经投过票了';
        $now = gmdate('Y-m-d H:i:s');
        try {
            DB::tx(function () use ($pollId, $optionIds, $uid, $now) {
                // 一人一票的硬闸门。无论单选还是多选，同一人同一投票只能插入一次；
                // 两个并发请求同时进来时，后到的一条会撞唯一索引并回滚整个事务。
                DB::insert('poll_participants', ['poll_id' => $pollId, 'user_id' => $uid, 'created_at' => $now]);
                foreach ($optionIds as $oid) {
                    DB::insert('poll_votes', ['poll_id' => $pollId, 'option_id' => $oid, 'user_id' => $uid, 'created_at' => $now]);
                    DB::run('UPDATE poll_options SET vote_count = vote_count + 1 WHERE id = ?', [$oid]);
                }
            });
        } catch (\PDOException $e) {
            return '你已经投过票了';
        }
        return 'ok';
    }

    public static function hasVoted(int $pollId, int $uid): bool
    {
        return (bool) DB::scalar('SELECT COUNT(*) FROM poll_votes WHERE poll_id = ? AND user_id = ?', [$pollId, $uid]);
    }

    /** 投票是否已结束（ends_at 为 UTC；空表示未设结束时间） */
    public static function pollClosed(array $poll): bool
    {
        return ! empty($poll['ends_at']) && strtotime((string) $poll['ends_at'] . ' UTC') <= time();
    }

    /**
     * 提前结束投票。
     *
     * 只改 ends_at，不碰问题和选项——已经投出的票继续有效，只是不再接受新票。
     * 这是「投票不可编辑」策略下唯一需要开放的操作：发错了、想截止、要锁定结果。
     */
    public static function closePoll(int $pollId, array $user): string
    {
        $poll = DB::one(
            'SELECT p.id, p.ends_at, t.user_id AS thread_user, t.forum_id, t.deleted_at
             FROM polls p JOIN threads t ON t.id = p.thread_id WHERE p.id = ?',
            [$pollId]
        );
        if (! $poll || ! empty($poll['deleted_at'])) return '投票不存在';
        if (! \Core\Perm::can($user, 'forum.view', (int) $poll['forum_id'])) return '投票不存在';
        $can = (int) $poll['thread_user'] === (int) $user['id']
            || \Core\Perm::can($user, 'post.edit.any', (int) $poll['forum_id'])
            || \Core\Perm::can($user, 'admin.content');
        if (! $can) return '没有权限结束这个投票';
        if (self::pollClosed($poll)) return '投票已经结束了';
        DB::run('UPDATE polls SET ends_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s'), $pollId]);
        return 'ok';
    }

    // ---------- 订阅 ----------
    public static function subscription(int $uid, int $threadId): ?string
    {
        $row = DB::one('SELECT mode FROM subscriptions WHERE user_id = ? AND thread_id = ?', [$uid, $threadId]);
        return $row ? $row['mode'] : null;
    }

    public static function setSubscription(int $uid, int $threadId, string $mode): void
    {
        if (! in_array($mode, ['none', 'all', 'mention'], true)) return;
        DB::run('DELETE FROM subscriptions WHERE user_id = ? AND thread_id = ?', [$uid, $threadId]);
        if ($mode !== 'none') {
            DB::insert('subscriptions', [
                'user_id' => $uid, 'thread_id' => $threadId, 'mode' => $mode,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }
    }

    // ---------- 已读 ----------
    public static function markRead(int $uid, int $threadId, int $lastPostId): void
    {
        $exists = DB::scalar('SELECT id FROM thread_reads WHERE user_id = ? AND thread_id = ?', [$uid, $threadId]);
        if ($exists) {
            DB::run('UPDATE thread_reads SET last_read_post_id = ?, updated_at = ? WHERE id = ?',
                [$lastPostId, gmdate('Y-m-d H:i:s'), $exists]);
        } else {
            DB::insert('thread_reads', [
                'user_id' => $uid, 'thread_id' => $threadId, 'last_read_post_id' => $lastPostId,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }
    }

    public static function unreadInThread(int $uid, int $threadId): int
    {
        $row = DB::one('SELECT last_read_post_id FROM thread_reads WHERE user_id = ? AND thread_id = ?', [$uid, $threadId]);
        $last = $row ? (int) $row['last_read_post_id'] : 0;
        return (int) DB::scalar('SELECT COUNT(*) FROM posts WHERE thread_id = ? AND id > ? AND deleted_at IS NULL AND status="published"',
            [$threadId, $last]);
    }

    // ---------- 草稿 ----------
    public static function saveDraft(int $uid, array $in): void
    {
        $forumId = (int) ($in['forum_id'] ?? 0);
        $title = mb_substr(trim((string) ($in['title'] ?? '')), 0, 120);
        $content = trim((string) ($in['content'] ?? ''));
        if ($forumId <= 0 && $title === '' && $content === '') return;
        $row = DB::one('SELECT id FROM drafts WHERE user_id = ? AND forum_id = ?', [$uid, $forumId]);
        $now = gmdate('Y-m-d H:i:s');
        if ($row) {
            DB::run('UPDATE drafts SET title = ?, content_md = ?, updated_at = ? WHERE id = ?', [$title, $content, $now, $row['id']]);
        } else {
            DB::insert('drafts', ['user_id' => $uid, 'forum_id' => $forumId, 'title' => $title, 'content_md' => $content, 'updated_at' => $now]);
        }
    }

    public static function drafts(int $uid): array
    {
        return DB::all('SELECT d.*, f.name AS forum_name FROM drafts d
                        LEFT JOIN forums f ON f.id = d.forum_id
                        WHERE d.user_id = ? ORDER BY d.updated_at DESC', [$uid]);
    }

    public static function deleteDraft(int $uid, int $id): void
    {
        DB::run('DELETE FROM drafts WHERE id = ? AND user_id = ?', [$id, $uid]);
    }

    // ---------- 举报 ----------
    public static function report(int $uid, array $in): string
    {
        $type = (string) ($in['target_type'] ?? '');
        $targetId = (int) ($in['target_id'] ?? 0);
        $reason = (string) ($in['reason'] ?? '');
        if (! in_array($type, ['post', 'thread', 'user'], true) || $targetId <= 0) return '举报参数无效';
        if (! in_array($reason, ['垃圾广告', '人身攻击', '色情低俗', '违法信息', '其他'], true)) return '请选择举报理由';
        $detail = mb_substr(trim((string) ($in['detail'] ?? '')), 0, 500);
        // 举报对象必须真实存在、且对举报人可见：否则队列里会堆一批指向
        // 不存在或无权访问内容的记录，管理员点进去只能看到 404。
        $target = self::reportTargetVisible($uid, $type, $targetId);
        if (! $target) return '举报的内容不存在';
        $exists = DB::scalar('SELECT id FROM reports WHERE reporter_id = ? AND target_type = ? AND target_id = ? AND status="pending"',
            [$uid, $type, $targetId]);
        if ($exists) return '你已举报过该内容，请等待处理';
        DB::insert('reports', [
            'reporter_id' => $uid, 'target_type' => $type, 'target_id' => $targetId,
            'reason' => $reason, 'detail' => $detail, 'status' => 'pending',
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        return 'ok';
    }

    /** 举报目标是否真实存在且举报人有权看到（帖子 / 主题 / 用户三种） */
    private static function reportTargetVisible(int $uid, string $type, int $targetId): bool
    {
        $viewer = DB::one('SELECT * FROM users WHERE id = ?', [$uid]);
        if ($type === 'post') {
            $post = Forum::post($targetId);
            return $post !== null && Forum::canViewPost($post, $viewer);
        }
        if ($type === 'thread') {
            $thread = Forum::thread($targetId);
            return $thread !== null
                && empty($thread['deleted_at'])
                && (string) ($thread['status'] ?? 'published') === 'published'
                && \Core\Perm::can($viewer, 'forum.view', (int) $thread['forum_id']);
        }
        $user = DB::one('SELECT id, status FROM users WHERE id = ?', [$targetId]);
        return $user !== null && (string) $user['status'] === 'active';
    }

    // ---------- 屏蔽用户 ----------
    public static function toggleBlock(int $uid, int $otherId): bool
    {
        if ($uid === $otherId) return false;
        $exists = DB::scalar('SELECT id FROM blocked_users WHERE user_id = ? AND blocked_user_id = ?', [$uid, $otherId]);
        if ($exists) {
            DB::run('DELETE FROM blocked_users WHERE id = ?', [$exists]);
            return false;
        }
        DB::insert('blocked_users', ['user_id' => $uid, 'blocked_user_id' => $otherId, 'created_at' => gmdate('Y-m-d H:i:s')]);
        return true;
    }

    public static function blockedIds(int $uid): array
    {
        return array_map('intval', array_column(
            DB::all('SELECT blocked_user_id FROM blocked_users WHERE user_id = ?', [$uid]), 'blocked_user_id'));
    }
}
