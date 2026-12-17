<?php

declare(strict_types=1);

namespace App;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\Auth;
use Core\DB;
use Core\Markdown;
use Core\Perm;

/** 内容业务：版块、主题、帖子、词库、计数、通知。 */
final class Forum
{
    /**
     * 给主题分「类型」：精华 > 热门 > 普通。
     *
     * 判定顺序很关键——被设为精华的即使回复再少也显示精华；热度阈值放在设置里，
     * 小站可以把 20 条回复改成 5 条，否则永远出不来「热门」。
     *
     * @return array{0:string,1:string,2:string} [类型, 中文名, 图标]
     */
    public static function badge(array $t): array
    {
        if (! empty($t['is_featured'])) {
            return ['top', '精华帖', 'star'];
        }
        $hotReplies = max(1, (int) \Core\Schema::setting('thread.hot_replies', '20'));
        $hotViews = max(1, (int) \Core\Schema::setting('thread.hot_views', '500'));
        if ((int) ($t['reply_count'] ?? 0) >= $hotReplies || (int) ($t['view_count'] ?? 0) >= $hotViews) {
            return ['hot', '热门帖', 'flame'];
        }
        return ['normal', '普通帖', 'chat'];
    }

    /**
     * 主题类型图标（标题前那个小方块），置顶/锁定仍用文字标签区分。
     *
     * 带投票的主题在类型图标后面再挂一枚「投票」图标：类型图标说的是「有多热 / 是不是精华」，
     * 投票说的是「这条主题的形态」，两者不互斥，所以并排而不是互相替换。
     * 是否投票由调用方查询时带出的 has_poll 决定（polls.thread_id 上有唯一索引，
     * 用 EXISTS 子查询判断，不会因为一条主题只有一个投票而重复出行）。
     */
    public static function badgeHtml(array $t): string
    {
        [$cls, $label, $icon] = self::badge($t);
        $html = '<em class="tbadge tbadge-' . $cls . '" title="' . \Core\Util::e($label) . '">'
            . \Core\Icon::svg($icon, 11) . '</em>';
        // 纯图标在 13px 下太抽象（柱状像信号、价签像标签、靶心像圆圈），
        // 补两个字直接把类型说清楚；文字本身就是可读内容，去掉重复的 aria-label。
        if (! empty($t['has_poll'])) {
            $html .= '<em class="tbadge tbadge-poll" title="投票帖">'
                . \Core\Icon::svg('poll', 12) . '<span>投票</span></em>';
        }
        return $html;
    }

    // ---------- 表单回填 ----------

    /**
     * 发帖 / 回帖 / 编辑校验失败时，把刚才提交的内容原样还给视图。
     *
     * 以前验证码填错只是 throw 出去重新渲染表单：编辑器拿到的是空值，
     * 用户写了一屏的正文、标题、标签、投票选项全被抹掉，只留一句「验证码不正确」。
     * 这里只挑白名单字段（不整包 $_POST 塞回模板，csrf/action 之类不该进视图），
     * 并且对每个值做 is_scalar 判断——POST 里塞数组进来时不能让模板拿到数组去当字符串用。
     */
    public static function formEcho(): array
    {
        $str = static fn ($v): string => is_scalar($v) ? (string) $v : '';

        $ids = $_POST['attachment_ids'] ?? [];
        if (! is_array($ids)) {
            $ids = explode(',', $str($ids));
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        $opts = $_POST['poll_options'] ?? [];
        if (! is_array($opts)) {
            $opts = preg_split('/\r?\n/', $str($opts), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        $opts = array_slice(array_map($str, $opts), 0, 10);

        return [
            'title' => $str($_POST['title'] ?? ''),
            'content' => $str($_POST['content'] ?? ''),
            'tags' => $str($_POST['tags'] ?? ''),
            'reason' => $str($_POST['reason'] ?? ''),
            'poll_question' => $str($_POST['poll_question'] ?? ''),
            'poll_options' => $opts,
            'poll_multiple' => ! empty($_POST['poll_multiple']),
            'attachment_ids' => $ids,
            'quote_post_id' => (int) ($_POST['quote_post_id'] ?? 0),
        ];
    }

    // ---------- 读 ----------

    public static function forums(): array
    {
        // 「最后发表」显示的是最后回复的人，不是主题作者（主流论坛都是这个口径）：
        // 先按 threads.last_post_id 取最后一条可见楼层，取不到（首帖、指针为空、
        // 或楼层已删）再退回主题作者。last_is_first 供模板区分「这是作者」和「这是回复者」。
        $rows = DB::all('SELECT f.*, t.title AS last_title, t.last_post_at AS last_post_at,
                                CASE WHEN lu.status = \'deleted\' THEN \'已注销用户\' ELSE lu.username END AS last_user,
                                lu.id AS last_user_id,
                                COALESCE(lp.is_first, 1) AS last_is_first
                        FROM forums f
                        LEFT JOIN threads t ON t.id = f.last_thread_id
                            AND t.deleted_at IS NULL AND t.status = \'published\'
                        LEFT JOIN posts lp ON lp.id = t.last_post_id
                            AND lp.deleted_at IS NULL AND lp.status = \'published\'
                        LEFT JOIN users lu ON lu.id = COALESCE(lp.user_id, t.user_id)
                        ORDER BY f.position ASC, f.id ASC');
        // last_thread_id 是写入时记住的指针，主题被删/隐藏后它会指向不可见主题，
        // 老库里也会留下这种脏指针（版块显示「暂无主题」但明明有帖）。这里兜底补一次。
        foreach ($rows as &$r) {
            if (($r['last_title'] ?? null) !== null) {
                continue;
            }
            $last = DB::one(
                "SELECT t.id, t.title, t.last_post_at,
                        CASE WHEN u.status = 'deleted' THEN '已注销用户' ELSE u.username END AS last_user,
                        u.id AS last_user_id,
                        COALESCE(lp.is_first, 1) AS last_is_first
                 FROM threads t
                 LEFT JOIN posts lp ON lp.id = t.last_post_id
                     AND lp.deleted_at IS NULL AND lp.status = 'published'
                 LEFT JOIN users u ON u.id = COALESCE(lp.user_id, t.user_id)
                 WHERE t.forum_id = ? AND t.deleted_at IS NULL AND t.status = 'published'
                 ORDER BY t.last_post_at DESC, t.id DESC LIMIT 1",
                [(int) $r['id']]
            );
            if ($last) {
                $r['last_thread_id'] = $last['id'];
                $r['last_title'] = $last['title'];
                $r['last_post_at'] = $last['last_post_at'];
                $r['last_user'] = $last['last_user'];
                $r['last_user_id'] = $last['last_user_id'];
                $r['last_is_first'] = $last['last_is_first'];
            }
        }
        unset($r);
        return $rows;
    }

    /**
     * 重算单个主题的「最后一条可见楼层」指针。
     *
     * 为什么需要：threads.last_post_id / last_post_at 是回帖时增量写的，删楼层只改 posts，
     * 指针会一直指着一条已删的楼层 —— 首页「最后发表」就会显示被删楼层的人和时间。
     * 这里是结构变更（删/恢复/移动楼层、删首帖）之后的定点重算，成本只有一次查询。
     * 一条可见楼层都没有（全在待审）时不动指针，维持原值，避免把时间抹成空。
     */
    public static function refreshThreadLast(int $threadId): void
    {
        if ($threadId <= 0) {
            return;
        }
        $last = DB::one(
            "SELECT id, created_at FROM posts
             WHERE thread_id = ? AND deleted_at IS NULL AND status = 'published'
             ORDER BY created_at DESC, id DESC LIMIT 1",
            [$threadId]
        );
        if (! $last) {
            return;
        }
        DB::run(
            'UPDATE threads SET last_post_id = ?, last_post_at = ? WHERE id = ?',
            [(int) $last['id'], (string) $last['created_at'], $threadId]
        );
    }

    /** 主题被删除/隐藏后重算版块的「最后发表」指针，避免版块列表指着一个不可见的主题 */
    public static function refreshForumLast(int $forumId): void
    {
        if ($forumId <= 0) {
            return;
        }
        $last = DB::one(
            "SELECT id FROM threads WHERE forum_id = ? AND deleted_at IS NULL AND status = 'published'
             ORDER BY last_post_at DESC, id DESC LIMIT 1",
            [$forumId]
        );
        DB::run('UPDATE forums SET last_thread_id = ? WHERE id = ?', [$last['id'] ?? null, $forumId]);
    }

    // ---------- 版块级访问控制 ----------

    /** @var array<string,bool> 本次请求内的「禁止访问」判定缓存（首页一次要问几十个版块） */
    private static array $blockCache = [];
    /** 版块「可发帖用户组」缓存：forumId → null(未限制) / [slug => 组名] */
    private static array $gateCache = [];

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

    /** 前台可见的版块（按分类分组） */
    /**
     * 版块树，严格两级：分区（category）→ 版块（forum）。
     *
     * 老库里可能存在「版块下再挂版块」的三级数据，这里一律把第三级拉到第二级
     * （挂到它爷爷分区下），保证首页结构不会出现缩进第三层——后台也已经不允许建三级了。
     * 没挂到任何分区的版块归到「未分区」，否则建完在首页看不见（这是早先版本的坑）。
     */
    public static function forumTree(?array $viewer = null): array
    {
        $all = self::forums();
        $byId = [];
        foreach ($all as $f) {
            $byId[(int) $f['id']] = $f;
        }
        // 求出每个版块「实际归属的分区 id」，0 表示没有
        $catOf = function (array $f) use ($byId): int {
            $pid = (int) ($f['parent_id'] ?? 0);
            if ($pid === 0) {
                return 0;
            }
            $parent = $byId[$pid] ?? null;
            if ($parent === null) {
                return 0;
            }
            if ($parent['type'] === 'category') {
                return $pid;
            }
            // 上级是版块（三级数据）：提到它所属的分区
            $grand = (int) ($parent['parent_id'] ?? 0);
            return ($byId[$grand]['type'] ?? '') === 'category' ? $grand : 0;
        };

        // 本版版主名单：一次性取全站（首页有 10 个版块，逐版块查就是 N+1），
        // 按 forum_id 归组后塞进节点，模板直接读 $f['mods']。
        // 3.5.1：带上 id，模板要把名字链到用户主页；纯用户名时代加不了链接。
        $modNames = [];
        try {
            foreach (DB::all('SELECT fm.forum_id, u.id,
                                     CASE WHEN u.status = \'deleted\' THEN \'已注销用户\' ELSE u.username END AS username
                              FROM forum_moderators fm
                              JOIN users u ON u.id = fm.user_id ORDER BY fm.id') as $m) {
                $modNames[(int) $m['forum_id']][] = [
                    'id' => (int) $m['id'],
                    'username' => (string) $m['username'],
                ];
            }
        } catch (\Throwable $e) {
            $modNames = [];
        }

        $grouped = [];
        foreach ($all as $f) {
            if ($f['type'] !== 'forum') {
                continue;
            }
            $f['mods'] = $modNames[(int) $f['id']] ?? [];
            $grouped[$catOf($f)][] = $f;
        }
        $tree = [];
        foreach ($all as $f) {
            if ($f['type'] !== 'category') {
                continue;
            }
            $children = $grouped[(int) $f['id']] ?? [];
            // 分区被关闭：标题留着，下面不再列出任何版块
            // （后台那个选项的说明写的就是「仍然显示标题，但下面没有可进入的版块」）。
            if ((string) ($f['status'] ?? 'open') !== 'open') {
                $children = [];
            }
            // 传了 $viewer 就按「该用户能否访问」过滤：被禁止的版块不列出来，
            // 否则点进去才 403，体验很差。整个分区都被挡住时连分区标题一起收掉。
            if ($viewer !== null && $children) {
                $visible = array_values(array_filter(
                    $children,
                    static fn (array $child): bool => ! self::blocked($viewer, (int) $child['id'])
                ));
                if (! $visible) {
                    continue;
                }
                $children = $visible;
            }
            $f['children'] = $children;
            $tree[] = $f;
        }
        if (! empty($grouped[0])) {
            $unfiled = $grouped[0];
            if ($viewer !== null) {
                $unfiled = array_values(array_filter(
                    $unfiled,
                    static fn (array $child): bool => ! self::blocked($viewer, (int) $child['id'])
                ));
            }
            if ($unfiled) {
                $tree[] = [
                    'id' => 0,
                    'name' => '未分区',
                    'slug' => 'unfiled',
                    'type' => 'category',
                    'description' => '这些版块还没有归入分区，可在后台「版块管理」里设置所属分区',
                    'children' => $unfiled,
                ];
            }
        }
        return $tree;
    }

    public static function forum(int $id): ?array
    {
        return DB::one('SELECT * FROM forums WHERE id = ?', [$id]);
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

    /** @var array<int,bool> 版块关闭状态缓存（见 isClosed） */
    private static array $closedMemo = [];

    /**
     * 在同一层级内上移 / 下移一个版块或分区。
     *
     * 排序值 position 在老库里经常是重复的 0 或相同的数字，单纯交换两行的 position
     * 不会改变顺序（最终还要靠 id 兜底）。所以这里先把整组按当前显示顺序重编号为
     * 1..n，再交换目标两项 —— 点一次就一定动一位，也顺手把脏排序值规范化了。
     */
    public static function moveForum(int $id, string $dir): bool
    {
        $f = DB::one('SELECT id, type, parent_id FROM forums WHERE id = ?', [$id]);
        if (! $f) {
            return false;
        }
        if ($f['type'] === 'category') {
            $rows = DB::all('SELECT id FROM forums WHERE type = ? AND parent_id IS NULL ORDER BY position, id', ['category']);
        } else {
            $rows = DB::all('SELECT id FROM forums WHERE type = ? AND parent_id = ? ORDER BY position, id',
                ['forum', (int) ($f['parent_id'] ?? 0)]);
        }
        $ids = array_map('intval', array_column($rows, 'id'));
        $i = array_search($id, $ids, true);
        if ($i === false) {
            return false;
        }
        $j = $dir === 'up' ? $i - 1 : $i + 1;
        if ($j < 0 || $j >= count($ids)) {
            return false; // 已经在头/尾，什么也不做
        }
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        DB::tx(static function () use ($ids): void {
            foreach ($ids as $k => $fid) {
                DB::run('UPDATE forums SET position = ? WHERE id = ?', [$k + 1, $fid]);
            }
        });
        return true;
    }

    /**
     * 主题列表：越权版块直接返回 null（调用方 404）
     *
     * 3.5.0 三级置顶：除了本版置顶，全站置顶与所属分区的置顶也要出现在每个版块列表顶部
     * （否则「全站置顶」只在自己版块里可见，名不副实）。排序按 scope 权值，再按最后回复。
     * WHERE 由 listWhere() 统一生成，列表与计数共用，避免两处条件写歪导致分页错位。
     */
    /**
     * 版块内主题列表排序：白名单映射，绝不把用户输入拼进 SQL。
     * 3.5.1：置顶始终第一，排序只决定非置顶主题的顺序。
     */
    public static function threadSortOrder(string $sort): string
    {
        $map = [
            'last'     => 't.last_post_at DESC, t.id DESC',
            'created'  => 't.created_at DESC, t.id DESC',
            'replies'  => 't.reply_count DESC, t.last_post_at DESC, t.id DESC',
            'featured' => 't.is_featured DESC, t.last_post_at DESC, t.id DESC',
        ];
        return $map[$sort] ?? $map['last'];
    }

    public static function threads(int $forumId, int $offset, int $limit, string $sort = 'last'): array
    {
        $parentId = self::parentCategoryId($forumId);
        $order = self::threadSortOrder($sort);
        $sql = 'SELECT t.*,
                       CASE WHEN u.status = \'deleted\' THEN \'已注销用户\' ELSE u.username END AS author,
                       (SELECT COUNT(*) FROM posts p WHERE p.thread_id = t.id AND p.deleted_at IS NULL) AS post_total,
                       (SELECT COUNT(*) FROM polls pl WHERE pl.thread_id = t.id) AS has_poll
                FROM threads t JOIN users u ON u.id = t.user_id
                WHERE ' . self::listWhere() . "
                ORDER BY CASE t.pin_scope WHEN 'site' THEN 3 WHEN 'category' THEN 2 WHEN 'forum' THEN 1 ELSE 0 END DESC,
                         $order
                LIMIT ? OFFSET ?";
        return DB::all($sql, [$forumId, $parentId, 'published', $limit, $offset]);
    }

    /**
     * 版块列表的 WHERE 片段。
     * 占位符顺序固定为：forumId, parentCategoryId, status。
     */
    private static function listWhere(): string
    {
        return "(t.forum_id = ? OR t.pin_scope = 'site'
                 OR (t.pin_scope = 'category' AND t.pin_forum_id = ?))
                AND t.deleted_at IS NULL AND t.status = ?";
    }

    /** 版块所属分区的 id（没有分区返回 0） */
    public static function parentCategoryId(int $forumId): int
    {
        if ($forumId <= 0) {
            return 0;
        }
        try {
            return (int) (DB::scalar('SELECT parent_id FROM forums WHERE id = ?', [$forumId]) ?? 0);
        } catch (\Throwable $e) {
            return 0;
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

    /** 主题所属版块 id（禁言校验、举报归属都要用） */
    public static function forumOfThread(int $threadId): int
    {
        if ($threadId <= 0) {
            return 0;
        }
        try {
            return (int) (DB::scalar('SELECT forum_id FROM threads WHERE id = ?', [$threadId]) ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public static function threadCount(int $forumId): int    {
        $parentId = self::parentCategoryId($forumId);
        return (int) DB::scalar(
            'SELECT COUNT(*) FROM threads t WHERE ' . self::listWhere(),
            [$forumId, $parentId, 'published']
        );
    }

    /** 主题详情 + 作者（has_poll 给标题前的「投票」图标用） */
    public static function thread(int $id): ?array
    {
        return DB::one('SELECT t.*,
                               CASE WHEN u.status = \'deleted\' THEN \'已注销用户\' ELSE u.username END AS author,
                               (SELECT COUNT(*) FROM polls pl WHERE pl.thread_id = t.id) AS has_poll
                        FROM threads t JOIN users u ON u.id = t.user_id WHERE t.id = ?', [$id]);
    }

    /**
     * 帖子列表：published + hidden 都取。
     * hidden 的内容是否渲染由视图按权限判断（普通用户只看到占位说明），
     * 这样楼层号与分页不会因为「隐藏」而跳动。
     *
     * $withPending 只在看「待审主题」本身时传 true：作者与管理人员要能看到
     * 自己那篇还没放行的首帖，否则点进去是一片空白。
     */
    public static function posts(int $threadId, int $offset, int $limit, bool $withPending = false): array
    {
        $statuses = $withPending ? ['published', 'hidden', 'pending'] : ['published', 'hidden'];
        $ph = implode(',', array_fill(0, count($statuses), '?'));
        $sql = 'SELECT p.*,
                       CASE WHEN u.status = \'deleted\' THEN \'已注销用户\' ELSE u.username END AS author,
                       u.role AS author_role, u.group_id AS author_group, u.avatar AS author_avatar,
                       u.post_count AS author_posts, u.thread_count AS author_threads,
                       u.last_seen_at AS author_last_seen,
                       u.created_at AS author_joined, u.status AS author_status,
                       pr.gender AS author_gender, pr.signature AS author_signature,
                       pr.website AS author_website, pr.wechat AS author_wechat, pr.qq AS author_qq,
                       COALESCE(pr.show_gender, 1) AS author_show_gender,
                       COALESCE(pr.show_signature, 0) AS author_show_signature,
                       COALESCE(pr.show_contact, 0) AS author_show_contact,
                       rev.reason AS edit_reason, rev.created_at AS edit_at,
                       rev.editor_id AS edit_editor_id,
                       CASE WHEN eu.status = \'deleted\' THEN \'已注销用户\' ELSE eu.username END AS edit_editor
                FROM posts p JOIN users u ON u.id = p.user_id
                LEFT JOIN user_profiles pr ON pr.user_id = u.id
                -- 最后一次编辑是谁、什么时候：「本帖最后由 X 于 Y 修改」用。
                -- 每次编辑必写一条 post_revisions，取 MAX(id) 即最后一次；
                -- 走 ix_rev_post 索引，一楼一次点查，不影响分页性能。
                LEFT JOIN post_revisions rev ON rev.id = (
                    SELECT MAX(r.id) FROM post_revisions r WHERE r.post_id = p.id
                )
                LEFT JOIN users eu ON eu.id = rev.editor_id
                WHERE p.thread_id = ? AND p.deleted_at IS NULL AND p.status IN (' . $ph . ')
                ORDER BY p.floor ASC LIMIT ? OFFSET ?';
        return DB::all($sql, array_merge([$threadId], $statuses, [$limit, $offset]));
    }

    public static function postCount(int $threadId, bool $withPending = false): int
    {
        $statuses = $withPending ? ['published', 'hidden', 'pending'] : ['published', 'hidden'];
        $ph = implode(',', array_fill(0, count($statuses), '?'));
        return (int) DB::scalar(
            'SELECT COUNT(*) FROM posts WHERE thread_id = ? AND deleted_at IS NULL AND status IN (' . $ph . ')',
            array_merge([$threadId], $statuses)
        );
    }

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
     * 从回收站恢复主题。
     *
     * 恢复范围：主题本身 + 首帖 + 「同一时刻被连带删除」的楼层。
     * 单独删除的楼层 deleted_at 与主题不同，保持删除状态——避免一次「恢复主题」
     * 把版主单独处理过的违规楼层也一起放出来。
     */
    public static function restoreThread(int $threadId): bool
    {
        $thread = DB::one('SELECT id, forum_id, deleted_at FROM threads WHERE id = ?', [$threadId]);
        if (! $thread || empty($thread['deleted_at'])) {
            return false;
        }
        $fid   = (int) $thread['forum_id'];
        $stamp = (string) $thread['deleted_at'];
        $now   = gmdate('Y-m-d H:i:s');

        DB::tx(function () use ($threadId, $stamp, $now) {
            DB::run('UPDATE threads SET deleted_at = NULL, status = ?, updated_at = ? WHERE id = ?', ['published', $now, $threadId]);
            DB::run('UPDATE posts SET deleted_at = NULL, status = ?, updated_at = ? WHERE thread_id = ? AND is_first = 1', ['published', $now, $threadId]);
            DB::run('UPDATE posts SET deleted_at = NULL, status = ?, updated_at = ? WHERE thread_id = ? AND deleted_at = ?', ['published', $now, $threadId, $stamp]);
        });

        self::settleThread($threadId);
        return true;
    }

    /**
     * 从回收站恢复单个楼层；如果它是首帖，整个主题一起回来。
     */
    public static function restorePost(int $postId): bool
    {
        $post = DB::one('SELECT id, thread_id, is_first, deleted_at FROM posts WHERE id = ?', [$postId]);
        if (! $post || empty($post['deleted_at'])) {
            return false;
        }
        $tid = (int) $post['thread_id'];
        if ((int) $post['is_first'] === 1) {
            return self::restoreThread($tid);
        }
        $now = gmdate('Y-m-d H:i:s');
        DB::run('UPDATE posts SET deleted_at = NULL, status = ?, updated_at = ? WHERE id = ?', ['published', $now, $postId]);
        self::settleThread($tid);
        return true;
    }

    public static function post(int $id): ?array
    {
        return DB::one('SELECT * FROM posts WHERE id = ?', [$id]);
    }

    // ---------- 内容审核 ----------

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

    // ---------- 写 ----------

    /** 创建主题 + 首帖，同一事务。楼层并发用唯一索引 + 重试。 */
    public static function createThread(array $in, array $user): int
    {
        $forumId = (int) ($in['forum_id'] ?? 0);
        $title = self::cleanTitle((string) ($in['title'] ?? ''));
        $contentMd = self::cleanContent((string) ($in['content'] ?? ''));
        // 插件扩展点：正文落库前的最后一次加工（如货币插件把「付费内容」区块拼成 [pay=N]…[/pay]）。
        // 放在 cleanContent 之后：先过长度/敏感词，再让插件包标记，避免插件拼进来的内容跳过校验。
        $contentMd = (string) \Core\Hook::apply('content.before_save', $contentMd, ['user' => $user, 'forum_id' => $forumId, 'post_id' => 0], true);

        $forum = self::forum($forumId);
        if (! $forum || $forum['type'] !== 'forum') {
            throw new \InvalidArgumentException('版块不存在');
        }
        Perm::require($user, 'thread.create', $forumId);
        // 关版检查放在权限之后：先确认「你有发帖权」，再说「这个版关了」，
        // 否则游客会看到「版块已关闭」而不是「请先登录」。
        // 管理员/创始人豁免：关版是为了停会员，站长自己还得能进去收拾。
        if ($forum['status'] !== 'open' && ! self::bypassClosed($user)) {
            throw new \InvalidArgumentException('该版块已关闭，暂时不能发新主题');
        }

        // 词库过滤：block 抛异常、review 转待审、replace 把正文里的词换掉（必须接回正文）
        [$guard, $contentMd] = self::guard($contentMd);
        $pending = $guard === 'review' || self::needsReview($user, $forumId);
        $status = $pending ? 'pending' : 'published';
        $now = gmdate('Y-m-d H:i:s');

        $threadId = DB::tx(function () use ($forumId, $user, $title, $contentMd, $pending, $status, $now) {
            $threadId = DB::insert('threads', [
                'forum_id' => $forumId,
                'user_id' => $user['id'],
                'title' => $title,
                'status' => $status,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $postId = self::insertPostWithFloor($threadId, (int) $user['id'], $contentMd, true, $pending);

            DB::run('UPDATE threads SET last_post_id = ?, last_post_at = ? WHERE id = ?', [$postId, $now, $threadId]);
            // 待审主题先不计入版块计数：它还没公开，列表里的数字不该提前 +1。
            // 审核通过时由 publishPost() 补上。
            if (! $pending) {
                DB::run('UPDATE forums SET thread_count = thread_count + 1, post_count = post_count + 1, last_thread_id = ? WHERE id = ?',
                    [$threadId, $forumId]);
            }
            DB::run('UPDATE users SET thread_count = thread_count + 1, post_count = post_count + 1 WHERE id = ?', [$user['id']]);
            User::audit((int) $user['id'], 'thread.create', 'thread', $threadId);
            return [$threadId, $postId];
        });

        [$threadId, $postId] = $threadId;
        // 增强项：标签、投票、附件归属、订阅、草稿清理、@提及
        if (! empty($in['tags'])) {
            \App\Feature::syncTags($threadId, (string) $in['tags']);
        }
        if (! empty($in['poll_question'])) {
            $pollIn = $in;
            if (isset($pollIn['poll_options']) && ! is_array($pollIn['poll_options'])) {
                $pollIn['poll_options'] = preg_split('/\r?\n/', (string) $pollIn['poll_options'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
            }
            \App\Feature::createPoll($threadId, $pollIn);
        }
        // 表单里登记的附件 + 正文里出现的站内附件，一起挂到首帖
        self::bindAttachments($in, $contentMd, $postId, (int) $user['id']);
        \App\Feature::setSubscription((int) $user['id'], $threadId, 'mention');
        if (! empty($in['draft_id'])) {
            \App\Feature::deleteDraft((int) $user['id'], (int) $in['draft_id']);
        }
        self::notifyMentions($contentMd, $threadId, $postId, (int) $user['id']);
        // 待审内容进队列时通知所有管理员，免得只有「想起来去看」才发现积压
        if ($pending) {
            self::notifyAdmins('新主题「' . $title . '」进入待审队列（' . (string) $forum['name'] . '）', 'thread', $threadId, (int) $user['id']);
        }
        \Core\Hook::fire('thread.created', ['thread_id' => $threadId, 'post_id' => $postId, 'user_id' => (int) $user['id'], 'forum_id' => $forumId]);
        // 公开主题在这里才算「落地」：附件已归属到楼层，可见性也定了，可以让外部功能接手。
        // 待审主题同样发一次，监听者查到状态不是 published 会自己跳过。
        self::settled($threadId);
        return $threadId;
    }

    /** 回帖：并发楼层重试，更新最后回复时间与计数 */
    public static function reply(array $in, array $user): int
    {
        $threadId = (int) ($in['thread_id'] ?? 0);
        $contentMd = self::cleanContent((string) ($in['content'] ?? ''));
        // 引用：存 post_id，渲染时生成指向原帖的引用块（不存文本，防伪造）
        $quoteId = (int) ($in['quote_post_id'] ?? 0);
        if ($quoteId > 0) {
            $quoted = self::post($quoteId);
            if ($quoted && (int) $quoted['thread_id'] === $threadId) {
                /*
                 * 原来是拼一段纯文本：「> 引用 #4」+ 原文前三行。
                 * 问题：没有作者、没有链接、不按字数截断——原文是一整段长文时，
                 * 「前三行」就是整篇；原文首行是图片或代码块时，引用块只剩一堆符号。
                 *
                 * 现在改成结构化标记，渲染层能画出「作者 + 楼层 + 查看原帖 + 摘要」的卡片：
                 *     [quote id=4 tid=5 a=%E5%BC%A0%E4%B8%89]摘要[/quote]
                 * 摘要走 Search::plain 去掉 Markdown/BBCode 标记，再截 140 字，
                 * 中括号换成全角，防止摘要里恰好出现 [/quote] 把语法提前截断。
                 */
                $plain = trim((string) preg_replace('/\s+/u', ' ', Search::plain((string) $quoted['content_md'])));
                $excerpt = mb_substr($plain, 0, 140);
                if ($excerpt === '') {
                    $excerpt = '（图片或附件内容）';
                } elseif (mb_strlen($plain) > 140) {
                    $excerpt .= '…';
                }
                $excerpt = str_replace(['[', ']'], ['［', '］'], $excerpt);
                $author = (string) (DB::scalar('SELECT username FROM users WHERE id = ?', [(int) $quoted['user_id']]) ?? '');
                $contentMd = '[quote id=' . $quoteId
                    . ' tid=' . $threadId
                    . ' a=' . rawurlencode($author) . ']'
                    . $excerpt . '[/quote]' . "\n\n" . $contentMd;
            }
        }
        // 插件扩展点：同建主题。放在引用拼接之后，引用块不会被插件改写。
        $contentMd = (string) \Core\Hook::apply('content.before_save', $contentMd, ['user' => $user, 'thread_id' => $threadId, 'post_id' => 0], true);

        $thread = self::thread($threadId);
        if (! $thread) {
            throw new \InvalidArgumentException('主题不存在');
        }
        // 已删除、待审/驳回的主题不能回复：否则知道主题 ID 的人可以绕过审核往里面灌内容
        if (! empty($thread['deleted_at'])) {
            throw new \InvalidArgumentException('主题不存在');
        }
        if ((string) ($thread['status'] ?? 'published') !== 'published'
            && (int) $thread['user_id'] !== (int) $user['id']) {
            throw new \InvalidArgumentException('主题不存在');
        }
        // 关版判断必须放在 Perm::require 之前：require 失败统一 404（不泄露资源存在性），
        // 而「版块关了」是个该说清楚的正常状态，落成「页面不存在」就成了 bug 报告。
        if (self::isClosed((int) $thread['forum_id']) && ! self::bypassClosed($user)) {
            throw new \InvalidArgumentException('该版块已关闭，暂时不能回复');
        }
        Perm::require($user, 'thread.reply', (int) $thread['forum_id']);
        if ($thread['is_locked']) {
            throw new \InvalidArgumentException('该主题已锁定，无法回复');
        }

        [$guard, $contentMd] = self::guard($contentMd);
        $pending = $guard === 'review' || self::needsReview($user, (int) $thread['forum_id']);
        $now = gmdate('Y-m-d H:i:s');

        $postId = DB::tx(function () use ($threadId, $thread, $user, $contentMd, $pending, $now) {
            $postId = self::insertPostWithFloor($threadId, (int) $user['id'], $contentMd, false, $pending);
            // 待审回复不改主题的最后回复与可见回复数，审核通过时再补（publishPost）
            if (! $pending) {
                DB::run('UPDATE threads SET reply_count = reply_count + 1, last_post_id = ?, last_post_at = ?, updated_at = ? WHERE id = ?',
                    [$postId, $now, $now, $threadId]);
                DB::run('UPDATE forums SET post_count = post_count + 1, last_thread_id = ? WHERE id = ?',
                    [$threadId, $thread['forum_id']]);
            }
            DB::run('UPDATE users SET post_count = post_count + 1 WHERE id = ?', [$user['id']]);
            User::audit((int) $user['id'], 'post.reply', 'post', $postId);

            // 待审回复在放行前不打扰楼主和订阅者
            if (! $pending) {
                // 通知楼主（不通知自己）
                if ((int) $thread['user_id'] !== (int) $user['id']) {
                    self::notify((int) $thread['user_id'], 'reply', 'thread', $threadId, (int) $user['id'],
                        $user['username'] . ' 回复了「' . $thread['title'] . '」');
                }
                // 通知订阅者 + @提及
                self::notifySubscribers($threadId, $postId, (int) $user['id'], $user['username'], $thread['title']);
                self::notifyMentions($contentMd, $threadId, $postId, (int) $user['id']);
            } else {
                // 待审回复也要让管理员知道，否则队列会静悄悄积压
                self::notifyAdmins($user['username'] . ' 的回复进入待审队列（' . $thread['title'] . '）',
                    'thread', $threadId, (int) $user['id']);
            }
            \Core\Hook::fire('post.created', ['post_id' => $postId, 'thread_id' => $threadId, 'user_id' => (int) $user['id']]);
            return $postId;
        });

        // 回复里的图片/附件也要挂到这条帖子上，否则会被当成孤立附件清掉
        self::bindAttachments($in, $contentMd, $postId, (int) $user['id']);
        // 附件归属完成后再通知：回帖带图时，归档从这一条开始，而不是等下次版务操作
        self::settled($threadId);
        return $postId;
    }

    /**
     * 把本次提交的附件挂到楼层上（发帖 / 回帖 / 编辑三条路径共用）。
     *
     * 收集两处来源，缺一不可：
     *  1. 表单字段 `attachment_ids`（数组或逗号串）；
     *  2. **正文里出现的站内附件地址**。上传时 post_id 是 NULL（临时文件，只有上传者能看），
     *     从草稿恢复、从自己的另一帖复制、或用 API / 脚本发帖时，表单里没有这个字段，
     *     附件就永远挂在 NULL 上——作者自己看得到、别人打开是 404，很容易漏测。
     *     attachToPost() 只接受「本人上传的、还没挂过的、或已挂在本楼的」三条，
     *     所以扫正文不会把别人楼里的附件抢过来。
     *
     * 一帖最多挂 20 个：没有上限时脚本可以靠一次提交把整批上传塞进一帖。
     */
    private static function bindAttachments(array $in, string $md, int $postId, int $uid): void
    {
        $ids = $in['attachment_ids'] ?? [];
        if (! is_array($ids)) {
            $ids = explode(',', is_scalar($ids) ? (string) $ids : '');
        }
        $ids = array_map('intval', $ids);
        if (preg_match_all('/attachment\.download(?:&amp;|&)id=(\d{1,9})/', $md, $am)) {
            foreach ($am[1] as $v) {
                $ids[] = (int) $v;
            }
        }
        foreach (array_slice(array_unique(array_filter($ids, fn ($i) => $i > 0)), 0, 20) as $aid) {
            \App\Attachment::attachToPost((int) $aid, $postId, $uid);
        }
    }

    /** 插入帖子并计算楼层；唯一冲突时重试（最多 5 次） */
    private static function insertPostWithFloor(int $threadId, int $uid, string $md, bool $first, bool $pending): int
    {
        for ($i = 0; $i < 5; $i++) {
            $nextFloor = (int) DB::scalar('SELECT COALESCE(MAX(floor), 0) + 1 FROM posts WHERE thread_id = ?', [$threadId]);
            $floor = $first ? 1 : $nextFloor;
            try {
                return DB::insert('posts', [
                    'thread_id' => $threadId,
                    'user_id' => $uid,
                    'floor' => $floor,
                    'is_first' => $first ? 1 : 0,
                    'content_md' => $md,
                    'content_html' => Markdown::render($md),
                    'render_version' => Markdown::VERSION,
                    'status' => $pending ? 'pending' : 'published',
                    'created_at' => gmdate('Y-m-d H:i:s'),
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ]);
            } catch (\PDOException $e) {
                if ($i === 4) throw $e;
                usleep(20000 * ($i + 1)); // 递进退避
            }
        }
        throw new \RuntimeException('楼层分配失败');
    }

    /**
     * 这条帖子此刻是否对该用户可见。
     * 点赞、举报这类「只带一个 post_id」的写操作必须先过这一关：
     * 否则知道 ID 就能给已删除楼层、待审楼层、无权版块的帖子点赞
     * （点赞会触发插件奖励，等于白送积分）。
     */
    public static function canViewPost(array $post, ?array $user): bool
    {
        if (! empty($post['deleted_at'])) {
            return false;
        }
        if ((string) ($post['status'] ?? 'published') !== 'published') {
            return false;
        }
        $thread = self::thread((int) $post['thread_id']);
        if (! $thread || ! empty($thread['deleted_at']) || (string) ($thread['status'] ?? 'published') !== 'published') {
            return false;
        }
        $forumId = (int) $thread['forum_id'];
        if (! $user) {
            return Perm::can(null, 'forum.view', $forumId);
        }
        return ! self::blocked($user, $forumId) && Perm::can($user, 'forum.view', $forumId);
    }

    /** 是否可以编辑这条帖子（作者本人或拥有任意编辑权，且仍能访问所在版块） */
    public static function canEditPost(array $post, ?array $user): bool
    {
        if (! $user) {
            return false;
        }
        $thread = self::thread((int) $post['thread_id']);
        $forumId = $thread ? (int) $thread['forum_id'] : null;
        if ($forumId !== null && (self::blocked($user, $forumId) || ! Perm::can($user, 'forum.view', $forumId))) {
            return false;
        }
        if (Perm::can($user, 'post.edit.any', $forumId)) {
            return true;
        }
        return (int) $post['user_id'] === (int) $user['id'] && Perm::can($user, 'post.edit.own');
    }

    /**
     * 编辑帖子：写修订历史。
     *
     * 首帖额外接受 title / tags：标题与标签是「发帖时能填、发完发现写错也要能改」的东西，
     * 权限跟编辑正文完全一致（作者本人 post.edit.own，或本版版主 post.edit.any）——
     * 不另开权限键，老站的用户组配置不需要迁移。
     */
    public static function editPost(array $in, array $user): void
    {
        $postId = (int) ($in['post_id'] ?? 0);
        $content = self::cleanContent((string) ($in['content'] ?? ''));
        // 插件扩展点：编辑时同样要给插件一次改写机会（付费区块会原地替换，不叠加）
        $content = (string) \Core\Hook::apply('content.before_save', $content, ['user' => $user, 'post_id' => $postId], true);
        $post = self::post($postId);
        if (! $post || $post['deleted_at']) {
            throw new \InvalidArgumentException('帖子不存在');
        }
        if (! self::canEditPost($post, $user)) {
            // 与 Perm::require 一致：不区分「没权限」与「不存在」，避免探知资源
            \Core\Util::abort(404, '帖子不存在');
        }

        /*
         * 词库过滤在编辑时也要过一遍：否则「先发一条干净内容过审，保存后再把违禁词改进去」
         * 就能完全绕过词库，过滤形同虚设。
         *  - block：直接拒收；
         *  - replace：就地改写正文（返回值必须接回来）；
         *  - review：编辑路径没有「转待审」的既有通道（把已公开的楼层突然撤下会让读帖的人
         *    看到空楼层），这里按拒收处理，让作者改掉再存。
         * 放在权限判定之后，没权限的人先拿 404，不因为词库先暴露资源是否存在。
         */
        [$edGuard, $content] = self::guard($content);
        if ($edGuard === 'review') {
            throw new \InvalidArgumentException('内容包含需要审核的词语，请修改后重试');
        }

        $isFirst = (int) $post['is_first'] === 1;
        // 标题先校验再进事务：正文已经写好、标题却因为长度不合规报错，
        // 会留下「正文改了、标题没改」的半截状态。
        $newTitle = null;
        if ($isFirst && array_key_exists('title', $in)) {
            $newTitle = self::cleanTitle((string) $in['title']);
        }
        $newTags = ($isFirst && array_key_exists('tags', $in)) ? (string) $in['tags'] : null;
        $now = gmdate('Y-m-d H:i:s');

        DB::tx(function () use ($post, $content, $user, $postId, $in, $isFirst, $newTitle, $newTags, $now) {
            DB::insert('post_revisions', [
                'post_id' => $postId,
                'content_md' => $post['content_md'],
                'editor_id' => $user['id'],
                'reason' => mb_substr((string) ($_POST['reason'] ?? ''), 0, 160),
                'created_at' => $now,
            ]);
            DB::run('UPDATE posts SET content_md = ?, content_html = ?, edit_count = edit_count + 1, updated_at = ? WHERE id = ?',
                [$content, Markdown::render($content), $now, $postId]);
            /*
             * 编辑页也能上传图片/附件（Editor 默认带上传入口）。这些附件上传时
             * post_id 是 NULL（临时文件，只有上传者能看），必须在保存时补绑到本楼，
             * 否则正文里的图片对其他人一律 404 —— 作者自己能看到，很容易漏测。
             */
            self::bindAttachments($in, $content, $postId, (int) $user['id']);
            if ($isFirst && ($newTitle !== null || $newTags !== null)) {
                $threadId = (int) $post['thread_id'];
                if ($newTitle !== null) {
                    DB::run('UPDATE threads SET title = ?, updated_at = ? WHERE id = ?', [$newTitle, $now, $threadId]);
                }
                if ($newTags !== null) {
                    \App\Feature::syncTags($threadId, $newTags);
                }
                // 谁改了标题/标签要能查：审计里单独记一条，跟正文编辑区分开
                User::audit((int) $user['id'], 'thread.edit', 'thread', $threadId);
            }
            User::audit((int) $user['id'], 'post.edit', 'post', $postId);
        });
    }

    /** 点赞：唯一索引保证幂等 */
    public static function like(int $postId, array $user): bool
    {
        $post = self::post($postId);
        if (! $post || ! self::canViewPost($post, $user)) {
            throw new \InvalidArgumentException('帖子不存在');
        }
        try {
            DB::insert('reactions', [
                'user_id' => $user['id'], 'target_type' => 'post', 'target_id' => $postId,
                'type' => 'like', 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            DB::run('UPDATE posts SET like_count = like_count + 1 WHERE id = ?', [$postId]);
            // 点赞成功才触发（唯一索引冲突时上面已经跳到 catch，不会重复奖励）
            \Core\Hook::fire('post.liked', [
                'post_id' => $postId,
                'author_id' => (int) $post['user_id'],
                'by_user_id' => (int) $user['id'],
            ]);
            return true;
        } catch (\PDOException $e) {
            return false; // 已点赞
        }
    }

    /**
     * 词库过滤：block 拒收 / review 转审核 / replace 替换。
     *
     * 返回 [判定结果, 替换后的正文]——必须一起回传：
     * 原来只返回判定结果，replace 改的是函数内的局部变量，调用方拿到的还是原文，
     * 于是「替换」型词过滤完全无效（违禁词照原样入库）。
     *
     * @return array{0: string, 1: string} [pass|review, 正文]
     */
    private static function guard(string $content): array
    {
        $words = DB::all('SELECT * FROM word_filters WHERE is_active = 1');
        $result = 'pass';
        foreach ($words as $w) {
            $word = (string) ($w['word'] ?? '');
            // 空词条会让 mb_strpos 永远返回 0、str_replace 把每个字符间都插一遍，
            // 后台误存一条空记录就足以毁掉所有正文，这里直接跳过。
            if ($word === '') {
                continue;
            }
            $hit = ($w['match_type'] ?? '') === 'exact'
                ? trim($content) === $word
                : mb_strpos($content, $word) !== false;
            if (! $hit) {
                continue;
            }
            $action = (string) ($w['action'] ?? 'review');
            if ($action === 'block') {
                throw new \InvalidArgumentException('内容包含禁止的词语，请修改后重试');
            } elseif ($action === 'review') {
                $result = 'review';
            } elseif ($action === 'replace') {
                $replacement = (string) ($w['replacement'] ?? '');
                $content = str_replace($word, $replacement !== '' ? $replacement : '***', $content);
            }
        }
        return [$result, $content];
    }

    /** 清洗标题与正文 */
    private static function cleanTitle(string $s): string
    {
        // 只做长度与空白清洗，不在这里做 HTML 转义：
        // 标题在视图里统一走 Util::e()，若这里再转义一次，用户写「A & B」会看到
        // 「A &amp; B」（双重转义）。老库里的历史标题由 Migrator 一次性解码还原。
        $s = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s));
        if (mb_strlen($s) < 2 || mb_strlen($s) > 120) {
            throw new \InvalidArgumentException('标题长度需在 2-120 字之间');
        }
        return $s;
    }

    private static function cleanContent(string $s): string
    {
        $s = trim($s);
        $min = (int) \Core\Schema::setting('post.min_length', '2');
        $max = (int) \Core\Schema::setting('post.max_length', '10000');
        if (mb_strlen($s) < $min || mb_strlen($s) > $max) {
            throw new \InvalidArgumentException("内容长度需在 {$min}-{$max} 字之间");
        }
        return $s;
    }

    public static function notify(int $uid, string $type, string $subjectType, int $subjectId, int $actorId, string $text): void
    {
        $now = gmdate('Y-m-d H:i:s');
        // 聚合键带类型：回复与 @提及语义不同，混在一起会让标签和图标对不上
        $groupKey = $subjectType . ':' . $subjectId . ':' . $type;
        // 聚合：同 group_key 的未读通知合并，累加计数（NT-02）
        $existing = DB::one('SELECT id, data FROM notifications
                             WHERE user_id = ? AND group_key = ? AND read_at IS NULL
                             ORDER BY id DESC LIMIT 1', [$uid, $groupKey]);
        if ($existing) {
            $data = json_decode((string) $existing['data'], true) ?: [];
            $data['count'] = (int) ($data['count'] ?? 1) + 1;
            $data['text'] = $text;
            DB::run('UPDATE notifications SET data = ?, updated_at = ? WHERE id = ?',
                [json_encode($data, JSON_UNESCAPED_UNICODE), $now, $existing['id']]);
            return;
        }
        DB::insert('notifications', [
            'user_id' => $uid, 'type' => $type, 'group_key' => $groupKey,
            'subject_type' => $subjectType, 'subject_id' => $subjectId, 'actor_id' => $actorId,
            'data' => json_encode(['text' => $text, 'count' => 1], JSON_UNESCAPED_UNICODE),
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** 通知所有管理员与创始人（待审内容、移动申请这类「要有人处理」的事件） */
    public static function notifyAdmins(string $text, string $subjectType, int $subjectId, int $actorId): void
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
            self::notify((int) $a['id'], 'event', $subjectType, $subjectId, $actorId, $text);
        }
    }

    /** @提及：只通知真实存在的用户名，跳过自己 */
    private static function notifyMentions(string $content, int $threadId, int $postId, int $actorId): void
    {
        // 隐藏段里的 @ 不算：被喊来的人未必有权限看那段内容，通知发出去等于提示「这里有东西」。
        $content = Hide::stripMd($content);
        if (! preg_match_all('/@([\x{4e00}-\x{9fa5}a-zA-Z0-9_]{2,16})/u', $content, $m)) return;
        $names = array_slice(array_unique($m[1]), 0, 10);
        $actor = DB::one('SELECT username FROM users WHERE id = ?', [$actorId]);
        $actorName = $actor['username'] ?? '有人';
        foreach ($names as $name) {
            $user = DB::one('SELECT id FROM users WHERE username = ?', [$name]);
            if (! $user || (int) $user['id'] === $actorId) continue;
            self::notify((int) $user['id'], 'mention', 'thread', $threadId, $actorId,
                $actorName . ' 在主题中提到了你');
        }
    }

    /** 通知订阅者（关注全部回复的用户） */
    private static function notifySubscribers(int $threadId, int $postId, int $actorId, string $actorName, string $title): void
    {
        $subs = DB::all("SELECT s.user_id FROM subscriptions s
                         WHERE s.thread_id = ? AND s.mode = 'all' AND s.user_id != ?", [$threadId, $actorId]);
        foreach ($subs as $s) {
            self::notify((int) $s['user_id'], 'reply', 'thread', $threadId, $actorId,
                $actorName . ' 回复了你关注的「' . $title . '」');
        }
    }

    public static function notifications(int $uid): array
    {
        return DB::all('SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 50', [$uid]);
    }

    public static function markNotificationsRead(int $uid): void
    {
        DB::run('UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL',
            [gmdate('Y-m-d H:i:s'), $uid]);
    }

    public static function unreadCount(int $uid): int
    {
        return (int) DB::scalar('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL', [$uid]);
    }
}
