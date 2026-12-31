<?php

declare(strict_types=1);

namespace App\Traits;

use App\Attachment;
use App\Hide;
use App\Search;
use Core\Env;
use Core\FileType;
use Core\Icon;
use Core\Migrator;
use Core\Storage;
use Core\Watermark;
use App\Backup;
use App\Favorites;
use App\Feature;
use App\Forum;
use App\Group;
use App\Message;
use App\MoveRequest;
use App\Penalty;
use App\User;
use Core\Auth;
use Core\DB;
use Core\Hook;
use Core\Mailer;
use Core\Markdown;
use Core\Perm;
use Core\Schema;
use Core\Throttle;
use Core\Util;
use Core\View;

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

trait ForumModerationTrait
{


    /** 重算主题的回复数（不含首帖），版务隐藏/删除楼层后调用 */
    public static function recountReplies(int $threadId): void
    {
        DB::run(
            'UPDATE threads SET reply_count = (SELECT COUNT(*) FROM posts p
                WHERE p.thread_id = ? AND p.deleted_at IS NULL AND p.status = ? AND p.is_first = 0)
             WHERE id = ?',
            [$threadId, 'published', $threadId]
        );
    }



    /**
     * 按实际数据重算版块的主题数/帖子数。
     * 用别名而不是 forums.id，避免表前缀场景下子查询里的外层表名没被补前缀。
     *
     * 口径与发帖时的 +1 保持一致：只算「已发布」的 —— 待审主题、待审楼层、
     * 被驳回的内容在放行前都不该提前进数字。主题被删后主题数减、其楼层也不再算，
     * 所以这里同时要求 tt.deleted_at IS NULL。
     */
    public static function syncForumCounts(int $forumId): void
    {
        DB::run(
            "UPDATE forums AS f SET
                thread_count = (SELECT COUNT(*) FROM threads t
                                WHERE t.forum_id = f.id AND t.deleted_at IS NULL AND t.status = 'published'),
                post_count   = (SELECT COUNT(*) FROM posts p JOIN threads tt ON tt.id = p.thread_id
                                WHERE tt.forum_id = f.id AND tt.deleted_at IS NULL AND tt.status = 'published'
                                  AND p.deleted_at IS NULL AND p.status = 'published')
             WHERE f.id = ?",
            [$forumId]
        );
    }



    /**
     * 按实际数据重算指定用户的主题数/帖子数。
     *
     * 口径与发帖时一致：未进回收站就算（含待审、屏蔽），因为发帖那一刻已经 +1，
     * 这里不重复判定状态，避免「重算一次数字就变了」。批量重算走维护工具。
     */
    public static function syncUserCounts(array $userIds): void
    {
        $ids = [];
        foreach ($userIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if (! $ids) {
            return;
        }
        $ids = array_values($ids);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        DB::run(
            "UPDATE users AS u SET
                thread_count = (SELECT COUNT(*) FROM threads t WHERE t.user_id = u.id AND t.deleted_at IS NULL),
                post_count   = (SELECT COUNT(*) FROM posts p WHERE p.user_id = u.id AND p.deleted_at IS NULL)
             WHERE u.id IN ($ph)",
            $ids
        );
    }



    /**
     * 主题发生变化后的统一收尾：回复数、版块计数、版块最后回复、相关用户计数。
     *
     * 删除主题 / 移动主题 / 批量删除首帖都走这里。原来各处自己维护 ±1，
     * 删除和移动那几条路只加不减，数字会长期虚高（v1.2.0 体检的 H2）。
     * 这里一律「按实际数据重算」，所以重复调用是幂等的。
     *
     * @param array $extraForumIds 主题已经不在这些版块时的额外重算目标（移动场景传源版块）
     */
    public static function settleThread(int $threadId, array $extraForumIds = []): void
    {
        if ($threadId <= 0) {
            return;
        }
        $thread = DB::one('SELECT id, forum_id, user_id FROM threads WHERE id = ?', [$threadId]);
        if (! $thread) {
            return;
        }
        self::recountReplies($threadId);
        // 楼层增删之后「最后一条楼层」可能变了：不重算的话版块「最后发表」会一直
        // 指着已删楼层。refreshForumLast() 是按 threads.last_post_at 排序选主题的，
        // 所以必须先把它修好，再选版块指针。
        self::refreshThreadLast($threadId);

        // 主题作者 + 所有楼层作者：删除/恢复会改变他们的主题数、帖子数
        $authors = [(int) $thread['user_id']];
        foreach (DB::all('SELECT DISTINCT user_id FROM posts WHERE thread_id = ?', [$threadId]) as $row) {
            $authors[] = (int) $row['user_id'];
        }
        self::syncUserCounts($authors);

        $forums = array_merge([(int) $thread['forum_id']], array_map('intval', $extraForumIds));
        foreach (array_unique($forums) as $fid) {
            if ($fid > 0) {
                self::syncForumCounts($fid);
                self::refreshForumLast($fid);
            }
        }

        self::settled($threadId);
    }



    /**
     * 主题可见性结算完毕的对外信号。
     *
     * 数量收尾（settleThread）与「内容刚公开」（发帖、回帖、审核通过）是两条不同的路径：
     * 发帖回调、回帖回调里计数是增量维护的，不会走 settleThread，但图片同样需要别人接手
     * （对象存储归档就是听这个信号）。所以两边都调这一个方法，事件只发一种。
     *
     * 调用方不做可见性判断：待审、私有版块、回收站里的主题也会照发，
     * 由监听者自己查一遍（同一主题重复收到信号是常态，监听者必须幂等）。
     */
    public static function settled(int $threadId): void
    {
        if ($threadId <= 0) {
            return;
        }
        \Core\Hook::fire('thread.settled', ['thread_id' => $threadId]);
    }



    /**
     * 删除一条楼层；如果它是首帖，整条主题连同所有楼层一起进回收站。
     *
     * 所有删除入口（前台版主菜单、后台内容管理、回收站、会员自删回复）都走这里，
     * 保证计数收口与作者通知只有一套规则：
     *   - 删主题只通知主题作者（被连带删除的回复不逐个打扰，避免一次操作刷屏）；
     *   - 单独删楼层只通知该楼层作者；
     *   - 操作人就是作者本人时不发通知；
     *   - 原因可选，附在通知文案末尾。
     *
     * @return bool true=已进入回收站；false=内容不存在或早已删除
     */
    public static function deletePostTree(int $postId, int $actorId = 0, string $reason = ''): bool
    {
        $post = DB::one('SELECT id, thread_id, floor, is_first, user_id, deleted_at FROM posts WHERE id = ?', [$postId]);
        if (! $post || ! empty($post['deleted_at'])) {
            return false;
        }
        $tid = (int) $post['thread_id'];
        $thread = DB::one('SELECT id, forum_id, title, user_id, deleted_at FROM threads WHERE id = ?', [$tid]);
        if (! $thread) {
            return false;
        }
        $now = gmdate('Y-m-d H:i:s');
        $suffix = self::modReasonSuffix($reason);

        if ((int) $post['is_first'] === 1) {
            DB::tx(function () use ($tid, $now) {
                DB::run('UPDATE threads SET deleted_at = ?, status = ?, updated_at = ? WHERE id = ? AND deleted_at IS NULL',
                    [$now, 'deleted', $now, $tid]);
                // deleted_with_thread=1 标记「随主题一起删除」，恢复主题时按这个标记精确带回；
                // 之前单独删除的楼层保持原标记与时间戳，不会被一次恢复主题放出来。
                DB::run('UPDATE posts SET deleted_at = ?, status = ?, deleted_with_thread = 1, updated_at = ? WHERE thread_id = ? AND deleted_at IS NULL',
                    [$now, 'deleted', $now, $tid]);
            });
            self::settleThread($tid);
            $author = (int) $thread['user_id'];
            if ($actorId > 0 && $author > 0 && $author !== $actorId) {
                try {
                    self::notify($author, 'mod', 'thread', $tid, $actorId,
                        '你的主题《' . (string) $thread['title'] . '》已被删除（移入回收站）' . $suffix,
                        ['link' => false, 'action' => 'delete']);
                } catch (\Throwable $e) {
                    // 通知失败不影响删除本身
                }
            }
            return true;
        }

        DB::run('UPDATE posts SET deleted_at = ?, status = ?, deleted_with_thread = 0, updated_at = ? WHERE id = ? AND deleted_at IS NULL',
            [$now, 'deleted', $now, $postId]);
        self::settleThread($tid);
        $author = (int) $post['user_id'];
        if ($actorId > 0 && $author > 0 && $author !== $actorId) {
            try {
                self::notify($author, 'mod', 'thread', $tid, $actorId,
                    '你在主题《' . (string) $thread['title'] . '》的回复（#' . (int) $post['floor'] . ' 楼）已被删除（移入回收站）' . $suffix,
                    ['link' => false, 'action' => 'delete']);
            } catch (\Throwable $e) {
                // 通知失败不影响删除本身
            }
        }
        return true;
    }



    /** 删除/恢复通知里的原因后缀（空原因不追加） */
    private static function modReasonSuffix(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            return '';
        }
        return '，原因：' . mb_substr($reason, 0, 120);
    }



    /**
     * 从回收站恢复主题。
     *
     * 恢复范围：主题本身 + 首帖 + 「同一时刻被连带删除」的楼层。
     * 单独删除的楼层 deleted_at 与主题不同，保持删除状态——避免一次「恢复主题」
     * 把版主单独处理过的违规楼层也一起放出来。
     *
     * $actorId > 0 时通知原作者「已恢复」（操作者就是作者时不发）。
     */
    public static function restoreThread(int $threadId, int $actorId = 0): bool
    {
        $thread = DB::one('SELECT id, forum_id, deleted_at, title, user_id FROM threads WHERE id = ?', [$threadId]);
        if (! $thread || empty($thread['deleted_at'])) {
            return false;
        }
        $now   = gmdate('Y-m-d H:i:s');

        DB::tx(function () use ($threadId, $now) {
            DB::run('UPDATE threads SET deleted_at = NULL, status = ?, updated_at = ? WHERE id = ?', ['published', $now, $threadId]);
            DB::run('UPDATE posts SET deleted_at = NULL, status = ?, updated_at = ? WHERE thread_id = ? AND is_first = 1', ['published', $now, $threadId]);
            // 按标记恢复「随主题一起删除」的楼层；单独删除的楼层保持删除不动。
            // （老库升级时 Migrator 已按同时间戳把旧数据回填为 deleted_with_thread=1）
            DB::run('UPDATE posts SET deleted_at = NULL, status = ?, deleted_with_thread = 0, updated_at = ? WHERE thread_id = ? AND deleted_with_thread = 1', ['published', $now, $threadId]);
        });

        self::settleThread($threadId);
        $author = (int) $thread['user_id'];
        if ($actorId > 0 && $author > 0 && $author !== $actorId) {
            try {
                self::notify($author, 'mod', 'thread', $threadId, $actorId,
                    '你的主题《' . (string) $thread['title'] . '》已从回收站恢复',
                    ['link' => true, 'action' => 'restore']);
            } catch (\Throwable $e) {
                // 通知失败不影响恢复本身
            }
        }
        return true;
    }



    /**
     * 从回收站恢复单个楼层；如果它是首帖，整个主题一起回来。
     * $actorId > 0 时通知原作者「已恢复」。
     */
    public static function restorePost(int $postId, int $actorId = 0): bool
    {
        $post = DB::one('SELECT p.id, p.thread_id, p.is_first, p.floor, p.user_id, p.deleted_at, t.title, t.deleted_at AS thread_deleted
                         FROM posts p JOIN threads t ON t.id = p.thread_id WHERE p.id = ?', [$postId]);
        if (! $post || empty($post['deleted_at'])) {
            return false;
        }
        $tid = (int) $post['thread_id'];
        if ((int) $post['is_first'] === 1) {
            return self::restoreThread($tid, $actorId);
        }
        if (! empty($post['thread_deleted'])) {
            // 所在主题本身还在回收站里：先恢复主题，楼层会随主题一起回来
            return false;
        }
        $now = gmdate('Y-m-d H:i:s');
        DB::run('UPDATE posts SET deleted_at = NULL, status = ?, deleted_with_thread = 0, updated_at = ? WHERE id = ?', ['published', $now, $postId]);
        self::settleThread($tid);
        $author = (int) $post['user_id'];
        if ($actorId > 0 && $author > 0 && $author !== $actorId) {
            try {
                self::notify($author, 'mod', 'thread', $tid, $actorId,
                    '你在主题《' . (string) $post['title'] . '》的回复（#' . (int) $post['floor'] . ' 楼）已从回收站恢复',
                    ['link' => true, 'action' => 'restore']);
            } catch (\Throwable $e) {
                // 通知失败不影响恢复本身
            }
        }
        return true;
    }



    /**
     * 彻底删除主题：主题、其下全部楼层（不论是否单独删除过）以及附件、投票、收藏等关联行
     * 一并物理删除，不可恢复。回收站「彻底删除」与后台删除版块共用这一套。
     *
     * 悬赏 / 付费等插件数据不归核心管：按当前约定保留原记录（只删帖子本身），
     * 核心表里指向这些帖子 / 主题的收藏、订阅、已读、点赞、举报、搜索词、通知会一并清掉，
     * 附件先在事务里删行、提交后再清本地文件与云端副本（同图去重可能还有别的帖子在用）。
     *
     * @return int 实际彻底删除的主题数（不存在的 id 忽略）
     */
    public static function purgeThreads(array $threadIds, int $actorId = 0): int
    {
        $ids = [];
        foreach ($threadIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if (! $ids) {
            return 0;
        }
        $ids = array_values($ids);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $found = array_map('intval', array_column(DB::all("SELECT id FROM threads WHERE id IN ($ph)", $ids), 'id'));
        if (! $found) {
            return 0;
        }
        $ph2 = implode(',', array_fill(0, count($found), '?'));
        $postIds = array_map('intval', array_column(DB::all("SELECT id FROM posts WHERE thread_id IN ($ph2)", $found), 'id'));
        self::purgeRows($found, $postIds, $actorId);
        return count($found);
    }



    /**
     * 彻底删除指定楼层（回收站里单独删除的回复），不可恢复。
     * 若所属主题之后也被彻底删除，其余楼层会随主题一起清掉。
     *
     * @return int 实际彻底删除的楼层数
     */
    public static function purgePosts(array $postIds, int $actorId = 0): int
    {
        $ids = [];
        foreach ($postIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if (! $ids) {
            return 0;
        }
        $ids = array_values($ids);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $found = array_map('intval', array_column(DB::all("SELECT id FROM posts WHERE id IN ($ph)", $ids), 'id'));
        if (! $found) {
            return 0;
        }
        self::purgeRows([], $found, $actorId);
        return count($found);
    }



    /**
     * 物理删除主题 / 楼层及其关联行的收口。调用方负责权限与「只删回收站里的」等业务校验。
     */
    private static function purgeRows(array $threadIds, array $postIds, int $actorId = 0): void
    {
        if (! $threadIds && ! $postIds) {
            return;
        }
        $forumIds = [];
        $userIds = [];
        $ph = $threadIds ? implode(',', array_fill(0, count($threadIds), '?')) : '';
        $pp = $postIds ? implode(',', array_fill(0, count($postIds), '?')) : '';
        if ($threadIds) {
            foreach (DB::all("SELECT id, forum_id, user_id FROM threads WHERE id IN ($ph)", $threadIds) as $t) {
                $forumIds[(int) $t['forum_id']] = (int) $t['forum_id'];
                $userIds[(int) $t['user_id']] = (int) $t['user_id'];
            }
        }
        if ($postIds) {
            foreach (DB::all("SELECT DISTINCT user_id FROM posts WHERE id IN ($pp)", $postIds) as $r) {
                if ((int) $r['user_id'] > 0) {
                    $userIds[(int) $r['user_id']] = (int) $r['user_id'];
                }
            }
        }

        $localKeys = [];   // 候选本地文件（原图 / 展示版，提交后再确认无引用才删）
        $remoteKeys = [];  // 候选云端对象 key，交给 attachment.purged 让插件复核引用
        DB::tx(function () use ($threadIds, $postIds, $ph, $pp, &$localKeys, &$remoteKeys) {
            if ($postIds) {
                foreach (DB::all("SELECT storage_key, opt_key, remote_key, remote_opt_key FROM attachments WHERE post_id IN ($pp)", $postIds) as $a) {
                    $sk = (string) ($a['storage_key'] ?? '');
                    $ok = (string) ($a['opt_key'] ?? '');
                    if ($sk !== '') {
                        $localKeys[] = $sk;
                    }
                    if ($ok !== '') {
                        $localKeys[] = $ok;
                    }
                    $rk = (string) ($a['remote_key'] ?? '');
                    $rok = (string) ($a['remote_opt_key'] ?? '');
                    if ($rk !== '') {
                        $remoteKeys[] = $rk;
                    }
                    if ($rok !== '' && $rok !== $rk) {
                        $remoteKeys[] = $rok;
                    }
                }
                DB::run("DELETE FROM attachments WHERE post_id IN ($pp)", $postIds);
                DB::run("DELETE FROM post_revisions WHERE post_id IN ($pp)", $postIds);
                DB::run("DELETE FROM search_terms WHERE post_id IN ($pp)", $postIds);
                DB::run("DELETE FROM reactions WHERE target_type = 'post' AND target_id IN ($pp)", $postIds);
                DB::run("DELETE FROM reports WHERE target_type = 'post' AND target_id IN ($pp)", $postIds);
                DB::run("DELETE FROM notifications WHERE subject_type = 'post' AND subject_id IN ($pp)", $postIds);
            }
            if ($threadIds) {
                DB::run("DELETE FROM poll_options WHERE poll_id IN (SELECT id FROM polls WHERE thread_id IN ($ph))", $threadIds);
                DB::run("DELETE FROM poll_votes WHERE poll_id IN (SELECT id FROM polls WHERE thread_id IN ($ph))", $threadIds);
                DB::run("DELETE FROM poll_participants WHERE poll_id IN (SELECT id FROM polls WHERE thread_id IN ($ph))", $threadIds);
                DB::run("DELETE FROM polls WHERE thread_id IN ($ph)", $threadIds);
                DB::run("DELETE FROM tag_thread WHERE thread_id IN ($ph)", $threadIds);
                DB::run("DELETE FROM subscriptions WHERE thread_id IN ($ph)", $threadIds);
                DB::run("DELETE FROM favorites WHERE thread_id IN ($ph)", $threadIds);
                DB::run("DELETE FROM thread_reads WHERE thread_id IN ($ph)", $threadIds);
                DB::run("DELETE FROM move_requests WHERE thread_id IN ($ph)", $threadIds);
                DB::run("DELETE FROM reactions WHERE target_type = 'thread' AND target_id IN ($ph)", $threadIds);
                DB::run("DELETE FROM reports WHERE target_type = 'thread' AND target_id IN ($ph)", $threadIds);
                DB::run("DELETE FROM notifications WHERE subject_type = 'thread' AND subject_id IN ($ph)", $threadIds);
                // 主题下所有楼层一起删（含不在 $postIds 里的，防止调用方只传了部分）
                DB::run("DELETE FROM posts WHERE thread_id IN ($ph)", $threadIds);
                DB::run("DELETE FROM threads WHERE id IN ($ph)", $threadIds);
            } elseif ($postIds) {
                DB::run("DELETE FROM posts WHERE id IN ($pp)", $postIds);
            }
        });

        // 本地文件：秒传去重下同一条 storage_key / opt_key 可能还被别的附件行引用，为 0 才删
        $dir = NUCTALK_DATA . '/uploads';
        foreach (array_unique($localKeys) as $key) {
            $still = (int) DB::scalar('SELECT COUNT(*) FROM attachments WHERE storage_key = ? OR opt_key = ?', [$key, $key]);
            if ($still === 0) {
                $path = $dir . '/' . basename($key);
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
        Attachment::firePurge($remoteKeys);

        // 计数与「最后发表」按实际数据重算（主题行已经没了，settleThread 会提前返回，这里直接收口）
        if ($userIds) {
            self::syncUserCounts(array_values($userIds));
        }
        foreach ($forumIds as $fid) {
            if ($fid > 0) {
                self::syncForumCounts($fid);
                self::refreshForumLast($fid);
            }
        }
    }



    /**
     * 这条内容要不要先审核？
     *
     * 三层开关是「或」的关系，任一层打开都进待审队列：
     *   1. 全站审核    站点设置 → site.moderate_all
     *   2. 用户组审核  用户组 → moderate_post（实习会员、正式会员可分别设）
     *   3. 本版审核    版块管理 → forums.moderate
     *
     * 管理组（版主 / 管理员 / 创始人）永远免审——他们要审别人，不能把自己也卡住。
     * 游客与等待验证本来就没有发帖权限，走不到这里。
     */
    public static function needsReview(?array $user, int $forumId): bool
    {
        if (! $user) {
            return false;
        }
        $tier = (string) ($user['role'] ?? 'guest');
        if (in_array($tier, ['moderator', 'admin', 'founder'], true)) {
            return false;
        }
        if (\Core\Schema::setting('site.moderate_all', '0') === '1') {
            return true;
        }
        $group = Group::of($user);
        if ((int) ($group['moderate_post'] ?? 0) === 1) {
            return true;
        }
        if ($forumId > 0) {
            try {
                $f = DB::one('SELECT moderate FROM forums WHERE id = ?', [$forumId]);
                return (int) ($f['moderate'] ?? 0) === 1;
            } catch (\Throwable $e) {
                return false; // 迁移尚未补列的极端情况：按不审核处理，别让发帖直接 500
            }
        }
        return false;
    }



    /**
     * 审核通过：把待审帖子放出来，并补上发帖时为了让列表干净而没记的计数。
     * 重复调用安全（已经 published 的直接返回 false）。
     */
    public static function publishPost(int $postId): bool
    {
        $post = DB::one('SELECT id, thread_id, is_first, status, created_at FROM posts WHERE id = ?', [$postId]);
        if (! $post || (string) $post['status'] === 'published') {
            return false;
        }
        $tid = (int) $post['thread_id'];
        $thread = DB::one('SELECT id, forum_id, title, user_id FROM threads WHERE id = ?', [$tid]);
        if (! $thread) {
            return false;
        }
        $now = gmdate('Y-m-d H:i:s');
        $when = (string) ($post['created_at'] ?: $now);
        $fid = (int) $thread['forum_id'];

        DB::tx(function () use ($post, $postId, $tid, $fid, $now, $when) {
            DB::run('UPDATE posts SET status = ?, updated_at = ? WHERE id = ?', ['published', $now, $postId]);
            if ((int) $post['is_first'] === 1) {
                // 首帖放行 = 主题上线，版块的主题数/帖子数这时才 +1
                DB::run('UPDATE threads SET status = ?, updated_at = ? WHERE id = ?', ['published', $now, $tid]);
                DB::run('UPDATE forums SET thread_count = thread_count + 1, post_count = post_count + 1,
                         last_thread_id = ? WHERE id = ?', [$tid, $fid]);
            } else {
                DB::run('UPDATE forums SET post_count = post_count + 1, last_thread_id = ? WHERE id = ?', [$tid, $fid]);
            }
            // 回复数与最后回复：按已发布的楼层重算，避免历史待审楼层造成偏差
            DB::run('UPDATE threads SET reply_count = (SELECT COUNT(*) FROM posts p
                        WHERE p.thread_id = ? AND p.deleted_at IS NULL AND p.status = ? AND p.is_first = 0),
                     last_post_id = ?, last_post_at = ? WHERE id = ?',
                [$tid, 'published', $postId, $when, $tid]);
        });

        // 告诉作者「已经放出来了」，否则他只觉得帖子发丢了
        self::notify(
            (int) $thread['user_id'],
            'system',
            'thread',
            $tid,
            0,
            '你的' . ((int) $post['is_first'] === 1 ? '主题「' . $thread['title'] . '」' : '回复') . '已通过审核，现在对所有人可见'
        );
        // 审核通过 = 内容第一次真正公开，待审期间一直留在本地的图片这时才该出去
        self::settled($tid);
        return true;
    }



    /** 审核驳回：内容不进公开列表，主题首帖被驳回时整条主题一并下线 */
    public static function rejectPost(int $postId, string $reason = ''): bool
    {
        $post = DB::one('SELECT id, thread_id, is_first, status FROM posts WHERE id = ?', [$postId]);
        if (! $post || in_array((string) $post['status'], ['rejected', 'published'], true)) {
            return false;
        }
        $now = gmdate('Y-m-d H:i:s');
        DB::run('UPDATE posts SET status = ?, updated_at = ? WHERE id = ?', ['rejected', $now, $postId]);
        if ((int) $post['is_first'] === 1) {
            DB::run('UPDATE threads SET status = ?, updated_at = ? WHERE id = ?', ['rejected', $now, (int) $post['thread_id']]);
            $thread = DB::one('SELECT user_id FROM threads WHERE id = ?', [(int) $post['thread_id']]);
            if ($thread) {
                self::notify((int) $thread['user_id'], 'system', 'thread', (int) $post['thread_id'], 0,
                    '你的主题未通过审核' . ($reason !== '' ? '：' . $reason : ''));
            }
        }
        return true;
    }
}
