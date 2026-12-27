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

trait ForumAccessTrait
{


    /** 是否是某个版块的「本版版主」 */
    public static function isModerator(int $forumId, int $userId): bool
    {
        if ($forumId <= 0 || $userId <= 0) {
            return false;
        }
        // 一次请求里权限判断会反复问同一对 (版块, 用户)，缓存一下减少查询
        static $cache = [];
        $key = $forumId . ':' . $userId;
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        return $cache[$key] = (function () use ($forumId, $userId): bool {
            try {
                return (bool) DB::scalar(
                    'SELECT COUNT(*) FROM forum_moderators WHERE forum_id = ? AND user_id = ?',
                    [$forumId, $userId]
                );
            } catch (\Throwable $e) {
                // 迁移尚未建表时按「不是版主」处理，不能因此 500
                return false;
            }
        })();
    }



    /** @return int[] 本版版主的用户 id */
    public static function moderatorIds(int $forumId): array
    {
        if ($forumId <= 0) {
            return [];
        }
        try {
            return array_map('intval', array_column(
                DB::all('SELECT user_id FROM forum_moderators WHERE forum_id = ? ORDER BY id', [$forumId]),
                'user_id'
            ));
        } catch (\Throwable $e) {
            return [];
        }
    }



    /** 覆写本版版主名单。版主、管理员、创始人都可被任命（管理员/创始人挂名不改权限） */
    public static function saveModerators(int $forumId, array $userIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), fn ($v) => $v > 0)));
        if ($ids) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $ids = array_map('intval', array_column(
                DB::all("SELECT id FROM users WHERE role IN ('moderator','admin','founder') AND id IN ($ph)", $ids),
                'id'
            ));
        }
        $now = gmdate('Y-m-d H:i:s');
        DB::tx(function () use ($forumId, $ids, $now) {
            DB::run('DELETE FROM forum_moderators WHERE forum_id = ?', [$forumId]);
            foreach ($ids as $uid) {
                DB::insert('forum_moderators', [
                    'forum_id' => $forumId, 'user_id' => $uid, 'created_at' => $now,
                ]);
            }
        });
        self::$blockCache = [];
    }



    /**
     * 某个访客看不到的版块 id（被「禁止访问用户组」挡住的）。
     * 搜索、最新/热门、标签、个人主页都要拿它做过滤，否则标题会从旁路漏出去。
     *
     * @return int[]
     */
    public static function hiddenFor(?array $viewer): array
    {
        $out = [];
        try {
            foreach (DB::all("SELECT id FROM forums WHERE type = 'forum'") as $f) {
                if (self::blocked($viewer, (int) $f['id'])) {
                    $out[] = (int) $f['id'];
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $out;
    }



    public static function hiddenForGuest(): array
    {
        return self::hiddenFor(null);
    }



    /** @return string[] 本版「禁止访问」的组 slug */    public static function deniedGroupSlugs(int $forumId): array
    {
        if ($forumId <= 0) {
            return [];
        }
        try {
            return array_map('strval', array_column(
                DB::all(
                    "SELECT subject_id FROM forum_permissions
                     WHERE forum_id = ? AND subject_type = 'group' AND permission_key = 'forum.view' AND effect = 'deny'
                     ORDER BY id",
                    [$forumId]
                ),
                'subject_id'
            ));
        } catch (\Throwable $e) {
            return [];
        }
    }



    /**
     * 覆写「禁止访问的用户组」。
     * 管理层（管理员 / 创始人）永远不接受限制，即使被塞进表单也直接丢掉；
     * 版主组允许限制——非本版版主会因此被挡住，本版版主由 blocked() 单独豁免。
     */
    public static function saveDeniedGroups(int $forumId, array $slugs): void
    {
        $allow = [];
        foreach (DB::all('SELECT slug, tier FROM user_groups') as $g) {
            if (in_array((string) $g['tier'], ['admin', 'founder'], true)) {
                continue;
            }
            $allow[] = (string) $g['slug'];
        }
        $picked = array_values(array_intersect(array_map('strval', $slugs), $allow));
        $now = gmdate('Y-m-d H:i:s');
        DB::tx(function () use ($forumId, $picked, $now) {
            DB::run(
                "DELETE FROM forum_permissions
                 WHERE forum_id = ? AND subject_type = 'group' AND permission_key = 'forum.view'",
                [$forumId]
            );
            foreach (array_unique($picked) as $slug) {
                DB::insert('forum_permissions', [
                    'forum_id' => $forumId, 'subject_type' => 'group', 'subject_id' => $slug,
                    'permission_key' => 'forum.view', 'effect' => 'deny', 'created_at' => $now,
                ]);
            }
        });
        self::$blockCache = [];
    }



    /**
     * 本版「可发帖用户组」名单。
     *
     * 存法：forum_permissions 里 permission_key = 'post.gate'，
     *   - subject_type='forum'、subject_id='*'  这一行是「已启用限制」的标记；
     *   - subject_type='group'、subject_id=组 slug 的是允许发帖的组。
     *
     * @return array<string,string>|null null = 未启用限制（按各用户组权限表走）；
     *                                    [] = 已启用但一个组都没勾，即只有管理层能发
     */
    public static function postGate(int $forumId): ?array
    {
        if ($forumId <= 0) {
            return null;
        }
        if (array_key_exists($forumId, self::$gateCache)) {
            return self::$gateCache[$forumId];
        }
        try {
            $on = (int) DB::scalar(
                "SELECT COUNT(*) FROM forum_permissions
                 WHERE forum_id = ? AND subject_type = 'forum' AND permission_key = 'post.gate'",
                [$forumId]
            );
            if ($on === 0) {
                return self::$gateCache[$forumId] = null;
            }
            $rows = DB::all(
                "SELECT p.subject_id AS slug, COALESCE(g.name, p.subject_id) AS name
                 FROM forum_permissions p
                 LEFT JOIN user_groups g ON g.slug = p.subject_id
                 WHERE p.forum_id = ? AND p.subject_type = 'group' AND p.permission_key = 'post.gate'
                 ORDER BY g.position, p.id",
                [$forumId]
            );
            $out = [];
            foreach ($rows as $r) {
                $out[(string) $r['slug']] = (string) $r['name'];
            }
            return self::$gateCache[$forumId] = $out;
        } catch (\Throwable $e) {
            // 迁移还没跑到这一步时按「不限制」处理，别让前台整体 500
            return self::$gateCache[$forumId] = null;
        }
    }



    /**
     * 覆写「可发帖用户组」。
     *
     * $enabled=false 表示不限制：整段规则删掉，回到按用户组权限表判断。
     * 管理层（管理员 / 创始人）不可选也不可被限制——他们在 Perm::can 里直接放行，
     * 所以即使表单里塞进来也一律丢掉。
     *
     * @param string[] $slugs
     */
    public static function savePostGate(int $forumId, bool $enabled, array $slugs): void
    {
        if ($forumId <= 0) {
            return;
        }
        $valid = [];
        foreach (DB::all('SELECT slug, tier FROM user_groups') as $g) {
            if (in_array((string) $g['tier'], ['admin', 'founder'], true)) {
                continue;
            }
            $valid[] = (string) $g['slug'];
        }
        $picked = array_values(array_unique(array_intersect(array_map('strval', $slugs), $valid)));
        $now = gmdate('Y-m-d H:i:s');
        DB::tx(function () use ($forumId, $enabled, $picked, $now) {
            DB::run(
                "DELETE FROM forum_permissions WHERE forum_id = ? AND permission_key = 'post.gate'",
                [$forumId]
            );
            if (! $enabled) {
                return;
            }
            DB::insert('forum_permissions', [
                'forum_id' => $forumId, 'subject_type' => 'forum', 'subject_id' => '*',
                'permission_key' => 'post.gate', 'effect' => 'allow', 'created_at' => $now,
            ]);
            foreach ($picked as $slug) {
                DB::insert('forum_permissions', [
                    'forum_id' => $forumId, 'subject_type' => 'group', 'subject_id' => $slug,
                    'permission_key' => 'post.gate', 'effect' => 'allow', 'created_at' => $now,
                ]);
            }
        });
        self::$gateCache = [];
    }



    /**
     * 当前用户能否在本版发帖（只看发帖组限制，其余权限照常判断）。
     * 给视图用：禁用「发新主题」按钮后，还要告诉访客为什么不给发。
     */
    public static function postGateBlocks(?array $user, int $forumId): bool
    {
        $gate = self::postGate($forumId);
        if ($gate === null) {
            return false;
        }
        $tier = (string) ($user['role'] ?? 'guest');
        if (in_array($tier, ['admin', 'founder'], true)) {
            return false;
        }
        $slug = (string) (Group::of($user)['slug'] ?? '');
        return ! array_key_exists($slug, $gate);
    }



    /**
     * 当前用户是否被本版块的「禁止访问用户组」挡住。
     * 豁免：管理员 / 创始人（管理层），以及本版版主（否则版主进不了自己的版块）。
     */
    public static function blocked(?array $user, int $forumId): bool
    {
        if ($forumId <= 0) {
            return false;
        }
        $tier = (string) ($user['role'] ?? 'guest');
        if (in_array($tier, ['admin', 'founder'], true)) {
            return false;
        }
        $group = Group::of($user);
        $slug = (string) ($group['slug'] ?? '');
        if ($slug === '') {
            return false;
        }
        $key = $forumId . '|' . $slug;
        if (array_key_exists($key, self::$blockCache)) {
            return self::$blockCache[$key];
        }
        $deny = false;
        try {
            $deny = (bool) DB::scalar(
                "SELECT COUNT(*) FROM forum_permissions
                 WHERE forum_id = ? AND subject_type = 'group' AND subject_id = ?
                   AND permission_key = 'forum.view' AND effect = 'deny'",
                [$forumId, $slug]
            );
        } catch (\Throwable $e) {
            // 迁移尚未跑到这一步时按「不限制」处理，别让首页整体 500
            return self::$blockCache[$key] = false;
        }
        if ($deny && $tier === 'moderator' && self::isModerator($forumId, (int) ($user['id'] ?? 0))) {
            $deny = false;
        }
        return self::$blockCache[$key] = $deny;
    }



    /**
     * 版块是否已关闭（后台「版块设置 → 状态：关闭」）。
     *
     * 早先这个开关只写进库、前台没有任何地方读它 —— 站长关掉版块，会员照样能发帖回复，
     * 等于摆设。现在把它当成「能看、不能写」的硬状态：浏览不受影响，发主题与回复一律挡。
     *
     * 请求内缓存：Perm::can() 每次渲染都会问一遍（列表页几十次），不缓存就是 N+1。
     * 后台改状态不会发生在同一个请求里，缓存安全。
     */
    public static function isClosed(int $forumId): bool
    {
        if ($forumId <= 0) {
            return false;
        }
        if (! array_key_exists($forumId, self::$closedMemo)) {
            $st = DB::scalar('SELECT status FROM forums WHERE id = ?', [$forumId]);
            self::$closedMemo[$forumId] = ($st !== null && (string) $st !== 'open');
        }
        return self::$closedMemo[$forumId];
    }



    /**
     * 管理员与创始人不受「关闭」限制。
     * 关版是为了停会员，不是把站长自己也锁在外面 —— 否则关版之后就没人能抢救。
     */
    public static function bypassClosed(?array $user): bool
    {
        return in_array((string) ($user['role'] ?? 'guest'), ['admin', 'founder'], true);
    }



    /** 某人管理的版块 id 列表（版主触发处罚时的默认范围） */
    public static function moderatorForums(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        try {
            return array_map('intval', array_column(
                DB::all('SELECT forum_id FROM forum_moderators WHERE user_id = ? ORDER BY id', [$userId]),
                'forum_id'
            ));
        } catch (\Throwable $e) {
            return [];
        }
    }



    /** 单版块的版主用户名列表（版块页标题下方那一行） */
    /**
     * 本版版主名单（带 id 与用户名）。
     * 3.5.1：模板要把名字链到用户主页，所以不再只返回用户名字符串。
     * 每项形如 ['id' => 12, 'username' => '老周']。
     */
    public static function moderatorNames(int $forumId): array
    {
        if ($forumId <= 0) {
            return [];
        }
        try {
            $rows = DB::all('SELECT u.id,
                                    CASE WHEN u.status = \'deleted\' THEN \'已注销用户\' ELSE u.username END AS username
                             FROM forum_moderators fm
                             JOIN users u ON u.id = fm.user_id
                             WHERE fm.forum_id = ? ORDER BY fm.id', [$forumId]);
            return array_map(static fn (array $r): array => [
                'id' => (int) $r['id'],
                'username' => (string) $r['username'],
            ], $rows);
        } catch (\Throwable $e) {
            return [];
        }
    }



    /**
     * 三级置顶：none / forum / category / site。
     *
     * is_pinned 同步写成投影（scope<>none 时为 1），让仍读旧字段的主题与插件不失效。
     * 权限：本版置顶走 thread.pin（版主）；分区与全站置顶只给管理员及以上——
     * 让一个版主把帖顶到全站首页，等于给了他跨版曝光权。
     */
    public static function setPin(int $tid, string $scope, array $actor): string
    {
        if (! in_array($scope, ['none', 'forum', 'category', 'site'], true)) {
            throw new \InvalidArgumentException('置顶范围不合法');
        }
        $t = DB::one('SELECT t.id, t.forum_id, f.parent_id FROM threads t
                      LEFT JOIN forums f ON f.id = t.forum_id WHERE t.id = ?', [$tid]);
        if (! $t) {
            throw new \InvalidArgumentException('主题不存在');
        }
        $fid = (int) $t['forum_id'];
        \Core\Perm::require($actor, 'thread.pin', $fid);
        if (in_array($scope, ['site', 'category'], true)
            && ! \Core\Perm::can($actor, 'admin.content')) {
            throw new \InvalidArgumentException('只有管理员可以设置分区或全站置顶');
        }
        $catId = (int) ($t['parent_id'] ?? 0);
        if ($scope === 'category' && $catId <= 0) {
            throw new \InvalidArgumentException('该版块没有所属分区，无法分区置顶');
        }
        DB::run('UPDATE threads SET pin_scope = ?, pin_forum_id = ?, is_pinned = ?, updated_at = ? WHERE id = ?', [
            $scope,
            $scope === 'category' ? $catId : null,
            $scope === 'none' ? 0 : 1,
            gmdate('Y-m-d H:i:s'),
            $tid,
        ]);
        return [
            'none' => '已取消置顶',
            'forum' => '已设为本版置顶',
            'category' => '已设为分区置顶',
            'site' => '已设为全站置顶',
        ][$scope];
    }



    /** 置顶徽标文案（视图用） */
    public static function pinLabel(?string $scope): string
    {
        return [
            'site' => '全站置顶', 'category' => '分区置顶', 'forum' => '置顶',
        ][$scope ?? ''] ?? '';
    }



    /** 置顶徽标 CSS 类（视图用）：tag-pin-site / tag-pin-cat / tag-pin-forum */
    public static function pinClass(?string $scope): string
    {
        return [
            'site' => 'tag-pin-site', 'category' => 'tag-pin-cat', 'forum' => 'tag-pin',
        ][$scope ?? ''] ?? 'tag-pin';
    }
}
