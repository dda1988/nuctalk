<?php

declare(strict_types=1);

namespace App;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\DB;
use Core\Perm;
use Core\Util;

/**
 * 用户组：既是「显示成什么身份」（名字/颜色/星级），也是低档成员的权限载体。
 *
 * 两层模型：
 *   1. tier（档位）决定权限上限与后台可见性：guest < member < moderator < admin < founder。
 *      版主及以上直接按档位取默认权限，站长不需要（也不应该）逐个勾。
 *   2. 低档组（游客 / 等待验证 / 实习会员 / 正式会员）的权限由 group_permissions
 *      逐项授予，因此可以做到「游客只能看不能回」「实习会员能回不能发主题」这类细分。
 *
 * users.group_id 记录成员实际属于哪个组；老数据没有这个值时按 role 回落到对应组，
 * 所以升级不会把谁的身份弄丢。
 */
final class Group
{
    /** @var array<int,array>|null */
    private static ?array $cache = null;

    /**
     * 默认组。字段顺序：
     * slug, 名称, tier, 颜色, 星级, is_default(新用户默认), is_system(不可删除), captcha_post(发帖验证码), 说明
     */
    public const DEFAULTS = [
        ['guest', '游客', 'guest', '#5C6673', 0, 0, 1, 0, '未登录访客，只能浏览公开内容'],
        ['pending', '等待验证', 'guest', '#8A5A00', 0, 0, 1, 0, '已注册但尚未完成邮箱验证或管理员审核'],
        // 实习会员：新注册成员的试用组。默认要求验证码（防灌水），站长可在用户组里关掉
        ['intern', '实习会员', 'member', '#6C8EBF', 1, 1, 1, 1, '新注册成员的试用组，权限可与正式会员分开配置'],
        ['member', '正式会员', 'member', '#4F72A8', 1, 0, 1, 0, '转正后的普通成员，拥有完整发帖权限'],
        ['moderator', '版主', 'moderator', '#1E6B3A', 3, 0, 1, 0, '负责版块内容治理：锁定、置顶、加亮、删除'],
        ['admin', '管理员', 'admin', '#B3261E', 5, 0, 1, 0, '普通管理员，由创始人任免，不能动创始人'],
        ['founder', '创始人', 'founder', '#7A1F1A', 5, 0, 1, 0, '站点所有者，不可被降级、封禁或删除'],
    ];

    /** 允许逐项配置权限的组（低档组）；版主及以上按档位固定 */
    public const EDITABLE_TIERS = ['guest', 'member'];

    /**
     * 新装时「满 N 帖自动转正」的默认规则：slug => [发帖数, 目标组 slug]。
     * 只给实习会员预设 20 帖转正式会员；站长可以在用户组后台改成任意数字或关掉（0）。
     */
    private const PROMOTE_DEFAULTS = ['intern' => [20, 'member']];

    /** 各默认组的初始权限（仅在该组还没有任何记录时写入，之后以站长勾选为准） */
    private const DEFAULT_PERMS = [
        'guest' => ['forum.view', 'user.view'],
        'pending' => ['forum.view', 'user.view'],
        'intern' => ['forum.view', 'user.view', 'forum.post', 'thread.create', 'thread.reply', 'post.edit.own', 'post.delete.own'],
        'member' => ['forum.view', 'user.view', 'forum.post', 'thread.create', 'thread.reply', 'post.edit.own', 'post.delete.own'],
    ];

    /** 幂等写入默认组：老库升级与新装都会走到，已存在的组不覆盖站长改过的名字/颜色 */
    public static function ensureDefaults(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        foreach (self::DEFAULTS as $i => [$slug, $name, $tier, $color, $stars, $isDefault, $isSystem, $captcha, $desc]) {
            $row = DB::one('SELECT * FROM user_groups WHERE slug = ?', [$slug]);
            if ($row) {
                // 早期版本的「注册会员」在引入实习/正式两级后改叫「正式会员」。
                // 只在名字还是初始值时改，站长自定义过就不动。
                if ($slug === 'member' && (string) $row['name'] === '注册会员') {
                    DB::run('UPDATE user_groups SET name = ? WHERE id = ?', ['正式会员', (int) $row['id']]);
                }
                // 这七个是系统内置组：说明、「新用户默认组」与「不可删除」标记跟随代码
                //（后台没有编辑这些字段的入口）。名字/颜色/星级仍以站长的设置为准。
                if ((string) $row['description'] !== $desc
                    || (int) $row['is_default'] !== $isDefault
                    || (int) $row['is_system'] !== $isSystem) {
                    DB::run('UPDATE user_groups SET description = ?, is_default = ?, is_system = ? WHERE id = ?',
                        [$desc, $isDefault, $isSystem, (int) $row['id']]);
                }
                continue;
            }
            DB::insert('user_groups', [
                'slug' => $slug, 'name' => $name, 'tier' => $tier, 'color' => $color,
                'stars' => $stars, 'is_default' => $isDefault, 'is_system' => $isSystem,
                'captcha_post' => $captcha,
                'promote_posts' => self::PROMOTE_DEFAULTS[$slug][0] ?? 0,
                'promote_to' => self::PROMOTE_DEFAULTS[$slug][1] ?? null,
                'description' => $desc,
                'position' => $i + 1, 'created_at' => $now,
            ]);
        }
        // 系统组顺序固定为「游客 → 等待验证 → 实习 → 正式 → 版主 → 管理员 → 创始人」，
        // 这样后台列表和新装站一致；自建组不受影响。
        foreach (self::DEFAULTS as $i => [$slug]) {
            DB::run('UPDATE user_groups SET position = ? WHERE slug = ?', [$i + 1, $slug]);
        }
        self::$cache = null;
    }

    /** 给还没有任何权限记录的低档组写入初始权限（幂等） */
    public static function seedPermissions(): void
    {
        self::$cache = null;
        foreach (self::DEFAULT_PERMS as $slug => $keys) {
            $g = self::bySlug($slug);
            if (! $g) {
                continue;
            }
            $n = (int) DB::scalar('SELECT COUNT(*) FROM group_permissions WHERE group_id = ?', [(int) $g['id']]);
            if ($n > 0) {
                continue;
            }
            self::savePerms((int) $g['id'], $keys);
        }
    }

    /**
     * 给老库补一次「实习会员满 20 帖转正式会员」的默认规则。
     *
     * 只跑一次，用 settings 里的标记记住：站长之后把它改成 0（关闭）或别的数字，
     * 都不能在下一次升级时被这段代码覆盖回去。
     */
    private static function seedPromoteRule(): void
    {
        $mark = DB::scalar("SELECT value FROM settings WHERE key_name = 'group.promote_seeded'");
        if ($mark !== null && (string) $mark !== '') {
            return;
        }
        DB::run("UPDATE user_groups SET promote_posts = 20, promote_to = 'member'
                 WHERE slug = 'intern' AND promote_posts = 0 AND (promote_to IS NULL OR promote_to = '')");
        \Core\Schema::saveSetting('group.promote_seeded', '1');
        self::$cache = null;
    }

    /**
     * 发帖 / 回帖之后调用：达到所在组的转正帖数就换成目标组。
     *
     * 口径：posts 表里该用户未被删除的全部帖子（主题首帖 + 回复都算），
     * 分页、草稿、审核中的帖子不影响计数。
     *
     * @return array{from:string,to:string,posts:int}|null 转正成功时返回前后组名
     */
    public static function maybePromote(int $userId): ?array
    {
        $u = DB::one('SELECT id, role, status, group_id FROM users WHERE id = ?', [$userId]);
        if (! $u || (string) $u['status'] !== 'active' || (string) $u['role'] !== 'member') {
            return null;
        }
        $from = self::of($u);
        $need = (int) ($from['promote_posts'] ?? 0);
        $toSlug = trim((string) ($from['promote_to'] ?? ''));
        if ($need <= 0 || $toSlug === '' || $toSlug === (string) $from['slug']) {
            return null;
        }
        $to = self::bySlug($toSlug);
        if (! $to || (string) $to['tier'] !== 'member' || (int) $to['id'] === (int) $from['id']) {
            return null;
        }
        $posts = (int) DB::scalar(
            'SELECT COUNT(*) FROM posts WHERE user_id = ? AND deleted_at IS NULL',
            [$userId]
        );
        if ($posts < $need) {
            return null;
        }

        DB::run('UPDATE users SET group_id = ? WHERE id = ?', [(int) $to['id'], $userId]);
        self::$cache = null;
        User::audit($userId, 'group.promote', 'group', (int) $to['id']);
        \App\Forum::notify(
            $userId, 'system', 'user', 0, 0,
            '你已从「' . $from['name'] . '」转正为「' . $to['name'] . '」，感谢你的 ' . $posts . ' 篇帖子。'
        );

        return ['from' => (string) $from['name'], 'to' => (string) $to['name'], 'posts' => $posts];
    }

    /**
     * 升级收尾：把老数据接进新模型。     *  - 没有创始人时，把最早的管理员提升为创始人（站点只有一个所有者）
     *  - 给没有 group_id 的用户补上对应组：老会员 = 正式会员
     */
    public static function upgrade(): void
    {
        self::ensureDefaults();
        self::seedPermissions();
        self::seedPromoteRule();

        $founder = DB::one("SELECT id FROM users WHERE role = 'founder' ORDER BY id LIMIT 1");
        if (! $founder) {
            $admin = DB::one("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1");
            if ($admin) {
                DB::run("UPDATE users SET role = 'founder' WHERE id = ?", [(int) $admin['id']]);
                $g = self::bySlug('founder');
                if ($g) {
                    DB::run('UPDATE users SET group_id = ? WHERE id = ?', [(int) $g['id'], (int) $admin['id']]);
                }
            }
        }

        $map = ['member' => 'member', 'moderator' => 'moderator', 'admin' => 'admin', 'founder' => 'founder'];
        $ids = [];
        foreach ($map as $role => $slug) {
            $g = self::bySlug($slug);
            if ($g) {
                $ids[$role] = (int) $g['id'];
            }
        }
        foreach (DB::all('SELECT id, role, group_id FROM users') as $u) {
            if ((int) ($u['group_id'] ?? 0) > 0) {
                continue;
            }
            $slug = $map[(string) $u['role']] ?? '';
            if ($slug !== '' && isset($ids[$slug])) {
                DB::run('UPDATE users SET group_id = ? WHERE id = ?', [$ids[$slug], (int) $u['id']]);
            }
        }
        self::$cache = null;
    }

    /** 清空内存缓存（后台改完组或权限后调用，保证同一次请求内立刻生效） */
    public static function flush(): void
    {
        self::$cache = null;
        self::$permCache = [];
    }

    /** @return array<int,array> 按 position 排序的全部组 */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        try {
            self::$cache = DB::all('SELECT * FROM user_groups ORDER BY position, id');
        } catch (\Throwable $e) {
            self::$cache = [];
        }
        return self::$cache;
    }

    public static function bySlug(string $slug): ?array
    {
        foreach (self::all() as $g) {
            if ($g['slug'] === $slug) {
                return $g;
            }
        }
        return null;
    }

    /** 取某个用户所属的组；未登录或数据缺失时回落到游客组 */
    public static function of(?array $user): array
    {
        $groups = self::all();
        $bySlug = [];
        foreach ($groups as $g) {
            $bySlug[$g['slug']] = $g;
        }
        if (! $user) {
            return $bySlug['guest'] ?? [
                'id' => 0, 'slug' => 'guest', 'name' => '游客', 'color' => '#5C6673', 'stars' => 0, 'tier' => 'guest',
            ];
        }
        // 待验证 / 被封禁等非正常状态优先落到「等待验证」组
        if (($user['status'] ?? 'active') !== 'active' && isset($bySlug['pending'])) {
            return $bySlug['pending'];
        }
        // 明确指定的组优先（实习会员与正式会员都挂在 member 档，靠这个区分）
        $gid = (int) ($user['group_id'] ?? 0);
        if ($gid > 0) {
            foreach ($groups as $g) {
                if ((int) $g['id'] === $gid) {
                    return $g;
                }
            }
        }
        $tier = (string) ($user['role'] ?? 'member');
        foreach ($groups as $g) {
            if ($g['tier'] === $tier && $g['slug'] !== 'pending' && $g['slug'] !== 'intern') {
                return $g;
            }
        }
        // 老数据里成员档没有 group_id：按「正式会员」处理
        if ($tier === 'member' && isset($bySlug['member'])) {
            return $bySlug['member'];
        }
        return $bySlug['member'] ?? [
            'id' => 0, 'slug' => 'member', 'name' => Perm::label($tier), 'color' => '#4F72A8', 'stars' => 1, 'tier' => $tier,
        ];
    }

    /** 组名（带颜色）+ 星级，用于作者栏与个人资料 */
    public static function badge(?array $user, bool $withStars = false): string
    {
        $g = self::of($user);
        $color = Util::e((string) ($g['color'] ?? '#5C6673'));
        $html = '<span class="ugroup" style="color:' . $color . '">' . Util::e((string) $g['name']) . '</span>';
        if ($withStars && (int) ($g['stars'] ?? 0) > 0) {
            $html .= '<span class="ustars" title="' . (int) $g['stars'] . ' 级">'
                . str_repeat('★', min(5, (int) $g['stars'])) . '</span>';
        }
        return $html;
    }

    /** 该组是否允许在后台逐项配置权限 */
    public static function editable(array $g): bool
    {
        return in_array((string) $g['tier'], self::EDITABLE_TIERS, true)
            && ! in_array((string) $g['slug'], ['admin', 'founder', 'moderator'], true);
    }

    /** @var array<int,string[]> 组权限缓存：一页里会问很多次，别每次都查库 */
    private static array $permCache = [];

    /** @return string[] 组已授予的权限键 */
    public static function perms(int $groupId): array
    {
        if ($groupId <= 0) {
            return [];
        }
        if (isset(self::$permCache[$groupId])) {
            return self::$permCache[$groupId];
        }
        try {
            $out = array_map('strval', array_column(
                DB::all('SELECT permission_key FROM group_permissions WHERE group_id = ?', [$groupId]),
                'permission_key'
            ));
        } catch (\Throwable $e) {
            $out = [];
        }
        return self::$permCache[$groupId] = $out;
    }

    /** 覆写某组的权限集合（先清空再写入，提交的就是最终状态） */
    public static function savePerms(int $groupId, array $keys): void
    {
        $allow = array_values(array_intersect(array_map('strval', $keys), Perm::GROUP_KEYS));
        $now = gmdate('Y-m-d H:i:s');
        DB::tx(function () use ($groupId, $allow, $now) {
            DB::run('DELETE FROM group_permissions WHERE group_id = ?', [$groupId]);
            foreach (array_unique($allow) as $k) {
                DB::insert('group_permissions', [
                    'group_id' => $groupId, 'permission_key' => $k, 'created_at' => $now,
                ]);
            }
        });
        self::$permCache[$groupId] = array_values(array_unique($allow));
    }

    /** 新用户默认进哪个组 */
    public static function defaultSlug(string $role): string
    {
        return match ($role) {
            'founder' => 'founder',
            'admin' => 'admin',
            'moderator' => 'moderator',
            'member' => 'intern',
            default => 'guest',
        };
    }

    public static function tierOf(string $slug): string
    {
        foreach (self::all() as $g) {
            if ($g['slug'] === $slug) {
                return (string) $g['tier'];
            }
        }
        return 'member';
    }
}
