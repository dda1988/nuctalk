<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 五级角色权限（guest/member/moderator/admin/founder），累进继承。
 * 档位只决定「基础权限水平」；低档组（游客/等待验证/实习/正式会员）的具体权限
 * 由 group_permissions 逐项覆盖，做到游客能看什么、实习会员能做什么都可以单独控制。
 * 创始人档永远放行（站点所有者不能被自己的配置锁在门外）。
 */
final class Perm
{
    public const LEVELS = ['guest' => 0, 'member' => 10, 'moderator' => 50, 'admin' => 100, 'founder' => 200];

    /** 允许按用户组逐项配置的权限键（后台、版务类永远只按档位给，避免误配） */
    public const GROUP_KEYS = [
        'forum.view', 'forum.post', 'thread.create', 'thread.reply',
        'post.edit.own', 'post.delete.own', 'user.view',
    ];

    /**
     * 「版主」档位拿到后仍需限定到具体版块的权限。
     *
     * 角色只是资格：后台把成员设为版主之后，还要在「版块管理 → 本版版主」里
     * 指定他管哪几个版块。早先这些键只按角色档位判断，等于任何一个版主都能
     * 编辑/隐藏/删除/置顶全站所有版块的帖子——A 版版主能管 B 版，属于横向越权。
     * 这里把它们列出来，带 forumId 调用时再查一次 forum_moderators。
     *
     * 管理员与创始人不受影响（档位更高，且管理员本来就有全站内容权限）；
     * 不带 forumId 的调用（例如后台菜单判断）仍按角色放行。
     */
    public const FORUM_SCOPED = [
        'thread.pin', 'thread.feature', 'thread.lock', 'thread.highlight', 'thread.move', 'thread.delete',
        'post.edit.any', 'post.hide', 'post.delete.any', 'post.restore',
        'moderation.queue',
        // 3.5.0：处罚权限。版主的警告/禁言只能落在自己管理的版块内；
        // 封禁（user.ban）已提到 admin 档，不进这份清单。
        'user.warn', 'user.mute',
    ];

    /** 角色名 → 展示用中文 */
    public static function label(?string $role): string
    {
        return [
            'guest' => '游客', 'member' => '会员', 'moderator' => '版主',
            'admin' => '管理员', 'founder' => '创始人',
        ][$role ?? ''] ?? '会员';
    }

    /** 权限键 => [分组, 说明, 最低档] */
    public const REGISTRY = [
        'forum.view' => ['forum', '查看版块', 'guest'],
        'forum.post' => ['forum', '发帖总开关', 'member'],
        'thread.create' => ['thread', '发主题', 'member'],
        'thread.reply' => ['thread', '回帖', 'member'],
        'thread.pin' => ['thread', '置顶', 'moderator'],
        'thread.feature' => ['thread', '设精华', 'moderator'],
        'thread.lock' => ['thread', '锁定', 'moderator'],
        'thread.highlight' => ['thread', '加亮/加粗标题', 'moderator'],
        'thread.move' => ['thread', '移动主题', 'moderator'],
        'thread.delete' => ['thread', '删除主题', 'moderator'],
        'post.edit.own' => ['post', '编辑自己帖子', 'member'],
        'post.edit.any' => ['post', '编辑任意帖子', 'moderator'],
        'post.hide' => ['post', '隐藏/恢复回复', 'moderator'],
        'post.delete.own' => ['post', '删除自己回复', 'member'],
        'post.delete.any' => ['post', '删除任意回复', 'moderator'],
        'post.restore' => ['post', '从回收站恢复', 'moderator'],
        // 1.2.6：回收站彻底删除（物理删除，不可恢复）。不进 FORUM_SCOPED：版主不能彻底删除，仅管理员及以上。
        'recycle.purge' => ['post', '彻底删除（回收站，不可恢复）', 'admin'],
        'user.view' => ['user', '查看用户主页', 'guest'],
        'user.warn' => ['user', '警告用户', 'moderator'],
        'user.mute' => ['user', '禁言用户', 'moderator'],
        'user.ban' => ['user', '封禁用户', 'admin'],
        'user.penalty.revoke' => ['user', '解除处罚', 'admin'],
        'user.role' => ['user', '修改角色', 'admin'],
        'moderation.queue' => ['moderation', '审核队列', 'moderator'],
        'admin.access' => ['admin', '进入后台', 'admin'],
        'admin.forum' => ['admin', '版块管理', 'admin'],
        'admin.user' => ['admin', '用户管理', 'admin'],
        'admin.content' => ['admin', '内容管理', 'admin'],
        'admin.settings' => ['admin', '站点设置', 'admin'],
        'admin.audit' => ['admin', '审计日志', 'admin'],
        'admin.maintenance' => ['admin', '维护工具', 'admin'],
        // 1.2.3：一键恢复备份（高危）。默认仅创始人有；管理员要做得由创始人显式授予。
        // 单列一个权限而不是跟着 admin.maintenance，是为了不让普通管理员误触整站回退。
        'system.restore' => ['admin', '恢复备份（整站回退，高危）', 'founder'],
        // 1.2.6：后台上传升级包自动升级（覆盖程序文件）。与恢复同级，默认仅创始人。
        'system.upgrade' => ['admin', '程序升级（上传升级包，高危）', 'founder'],
        // 1.2.6：上传安装 / 删除主题与插件（会写入可执行 PHP）。与升级同级，默认仅创始人。
        'system.extensions' => ['admin', '安装/删除主题与插件（高危）', 'founder'],
    ];

    public const GROUPS = [
        'forum' => '版块', 'thread' => '主题', 'post' => '帖子',
        'user' => '用户', 'moderation' => '治理', 'admin' => '后台',
    ];

    /** 当前用户角色档位 */
    public static function tier(?array $user): string
    {
        return $user['role'] ?? 'guest';
    }

    public static function level(string $tier): int
    {
        return self::LEVELS[$tier] ?? 0;
    }

    /**
     * 是否有权限。$forumId 非空时检查版块级覆盖。
     * deny 覆盖优先于 allow，也优先于角色默认。
     */
    public static function can(?array $user, string $key, ?int $forumId = null): bool
    {
        $tier = self::tier($user);

        // 创始人：站点所有者，永远放行
        if ($tier === 'founder') {
            return true;
        }

        // 版块级「禁止访问用户组」：一旦命中，这个版块的所有权限都不给。
        // 管理员/创始人与本版版主由 App\Forum::blocked() 内部豁免。
        if ($forumId !== null && \App\Forum::blocked($user, $forumId)) {
            return false;
        }

        // 版块「关闭」：能看，不能写。这是站点级硬状态，优先于下面所有版块级配置
        // （站长显式 allow 的版本也不该把关闭的版块重新打开）。
        // 管理员/创始人豁免 —— 关版是为了停会员，不是锁住建站的人。
        if ($forumId !== null
            && in_array($key, ['forum.post', 'thread.create', 'thread.reply'], true)
            && \App\Forum::isClosed($forumId)
            && ! \App\Forum::bypassClosed($user)) {
            return false;
        }

        if ($forumId !== null) {
            $rows = DB::all(
                'SELECT effect FROM forum_permissions
                 WHERE forum_id = :f AND subject_type = :st AND subject_id = :sid AND permission_key = :k',
                [':f' => $forumId, ':st' => 'role', ':sid' => $tier, ':k' => $key]
            );
            foreach ($rows as $r) {
                if ($r['effect'] === 'deny') return false;
                // 显式 allow 表示站长确实为这个版块放开了该角色，直接生效
                if ($r['effect'] === 'allow') return true;
            }
        }

        // 版块级「可发帖用户组」：站长勾了白名单就只认名单。
        // 管理层（管理员 / 创始人）不受限；版主若没被勾上，同样不能发——
        // 白名单是显式配置，页面上「版主」这个组是可以自己勾的。
        if ($forumId !== null && in_array($key, ['forum.post', 'thread.create', 'thread.reply'], true)) {
            $gate = \App\Forum::postGate($forumId);
            if ($gate !== null && ! in_array($tier, ['admin', 'founder'], true)) {
                $slug = (string) (\App\Group::of($user)['slug'] ?? '');
                if (! array_key_exists($slug, $gate)) {
                    return false;
                }
            }
        }

        // 版主：版务权限必须限定在自己名下的版块。
        // 放在 forum_permissions 之后：站长显式 allow 的版本优先。
        if ($forumId !== null && $forumId > 0 && $tier === 'moderator'
            && in_array($key, self::FORUM_SCOPED, true)
            && ! \App\Forum::isModerator($forumId, (int) ($user['id'] ?? 0))) {
            return false;
        }

        // 低档组：以用户组权限表为准。表里没有该键 = 未授予（这样就允许「全部取消」）。
        if (in_array($tier, ['guest', 'member'], true) && in_array($key, self::GROUP_KEYS, true)) {
            $group = \App\Group::of($user);
            $gid = (int) ($group['id'] ?? 0);
            if ($gid > 0) {
                return in_array($key, \App\Group::perms($gid), true);
            }
        }

        $grant = self::REGISTRY[$key][2] ?? 'admin';
        return self::level($tier) >= self::level($grant);
    }

    /** 无权限即 404（不泄露资源存在性） */
    public static function require(?array $user, string $key, ?int $forumId = null): void
    {
        if (! self::can($user, $key, $forumId)) {
            Util::abort(404, '页面不存在');
        }
    }
}
