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

trait ForumReadTrait
{

    /**
     * 列表每页条数（站点设置）。
     *
     * threads = 版块内主题列表；posts = 主题内楼层。默认 20 / 10，范围 5–50。
     * 回帖跳末页、个人页「回复」Tab 的楼层页码都从同一个方法算，
     * 避免改了每页条数后链接还按旧的 10 条一页去算页码。
     */
    public static function perPage(string $kind = 'threads'): int
    {
        if ($kind === 'posts') {
            $value = (int) Schema::setting('posts_per_page', '10');
            return max(5, min(50, $value > 0 ? $value : 10));
        }
        $value = (int) Schema::setting('threads_per_page', '20');
        return max(5, min(50, $value > 0 ? $value : 20));
    }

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
    /**
     * 楼层列表。
     *
     * $withDeleted = true 时把已删除的非首帖也带出来（排在原楼层位置），
     * 只给有 post.restore 权限的版主/管理员在主题页里看占位与恢复按钮用。
     * 已删除行不带正文（模板只渲染占位），调用方务必交给模板的已删分支处理。
     */
    public static function posts(int $threadId, int $offset, int $limit, bool $withPending = false, bool $withDeleted = false): array
    {
        $statuses = $withPending ? ['published', 'hidden', 'pending'] : ['published', 'hidden'];
        $ph = implode(',', array_fill(0, count($statuses), '?'));
        $cond = $withDeleted
            ? '(p.deleted_at IS NOT NULL OR (p.deleted_at IS NULL AND p.status IN (' . $ph . ')))'
            : 'p.deleted_at IS NULL AND p.status IN (' . $ph . ')';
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
                WHERE p.thread_id = ? AND ' . $cond . '
                ORDER BY p.floor ASC LIMIT ? OFFSET ?';
        return DB::all($sql, array_merge([$threadId], $statuses, [$limit, $offset]));
    }



    public static function postCount(int $threadId, bool $withPending = false, bool $withDeleted = false): int
    {
        $statuses = $withPending ? ['published', 'hidden', 'pending'] : ['published', 'hidden'];
        $ph = implode(',', array_fill(0, count($statuses), '?'));
        $cond = $withDeleted
            ? '(p.deleted_at IS NOT NULL OR (p.deleted_at IS NULL AND p.status IN (' . $ph . ')))'
            : 'p.deleted_at IS NULL AND p.status IN (' . $ph . ')';
        return (int) DB::scalar(
            'SELECT COUNT(*) FROM posts p WHERE p.thread_id = ? AND ' . $cond,
            array_merge([$threadId], $statuses)
        );
    }



    public static function post(int $id): ?array
    {
        return DB::one('SELECT * FROM posts WHERE id = ?', [$id]);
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
}
