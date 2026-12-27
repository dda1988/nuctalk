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

trait UserAdminTrait
{


    /**
     * 后台新建账号。
     *
     * 与前台注册的三点区别：
     *  1. 不受「开放新用户注册」开关影响——封站期间手动加人正是这个功能存在的理由；
     *  2. 建出来就是正常状态，不进「等待验证」组（管理员当面给的密码，不需要再验邮箱）；
     *  3. 管理员可以直接指定角色与用户组，不必建完再改一次。
     *
     * 角色授权沿用既有规则：只有创始人能建管理员，任何人都不能建创始人（创始人唯一）。
     *
     * 密码留空则由服务端随机生成，返回在 `password` 里供管理员转交；
     * `force_change` 打开（界面默认勾上）时，对方首次登录会被挡在「修改初始密码」页。
     *
     * @return array{id:int, username:string, password:string}
     */
    public static function adminCreate(array $in): array
    {
        $actor = Auth::user() ?? [];
        $actorRole = (string) ($actor['role'] ?? '');

        $username = trim((string) ($in['username'] ?? ''));
        $email = trim((string) ($in['email'] ?? ''));
        $password = (string) ($in['password'] ?? '');

        if (! preg_match('/^[\x{4e00}-\x{9fa5}a-zA-Z0-9_]{2,16}$/u', $username)) {
            throw new \InvalidArgumentException('用户名需为 2-16 位中英文、数字或下划线');
        }
        if (self::isReservedName($username)) {
            throw new \InvalidArgumentException('这个用户名被系统保留，请换一个');
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('邮箱格式不正确');
        }
        // 留空 = 让服务端生成（管理员不必自己编一个弱密码）
        $generated = false;
        if (trim($password) === '') {
            $password = self::randomPassword();
            $generated = true;
        }
        if (($err = self::passwordStrengthError($password)) !== '') {
            throw new \InvalidArgumentException($err);
        }
        if (self::usernameTaken($username)) {
            throw new \InvalidArgumentException('用户名已被占用');
        }
        // 查重统一大小写不敏感：SQLite 的 = 区分大小写且唯一索引也区分，
        // 只写 email = ? 会放进 Test@x.com / test@x.com 两个账号（MySQL 默认排序规则则不分）。
        if (DB::one('SELECT id FROM users WHERE LOWER(email) = LOWER(?)', [$email])) {
            throw new \InvalidArgumentException('邮箱已被注册');
        }

        $role = (string) ($in['role'] ?? 'member');
        if (! in_array($role, ['member', 'moderator', 'admin'], true)) {
            $role = 'member';
        }
        if ($role === 'admin' && $actorRole !== 'founder') {
            throw new \InvalidArgumentException('只有创始人可以创建管理员账号');
        }

        // 用户组：成员档才让选，其余档位跟随角色（与「编辑用户」页的规则一致）
        $groupId = null;
        if ($role === 'member') {
            $wanted = (int) ($in['group_id'] ?? 0);
            $g = $wanted > 0
                ? DB::one('SELECT id FROM user_groups WHERE id = ? AND tier = ?', [$wanted, 'member'])
                : null;
            if (! $g) {
                $g = Group::bySlug('intern');
            }
            $groupId = $g ? (int) $g['id'] : null;
        } else {
            $g = Group::bySlug($role === 'moderator' ? 'moderator' : 'admin');
            $groupId = $g ? (int) $g['id'] : null;
        }

        $now = gmdate('Y-m-d H:i:s');
        // 强制改密的开关：界面默认勾上；老接口不传这个字段时按「不强制」处理，
        // 避免插件之类以编程方式建号时被卡在改密页上。
        $forceChange = ! empty($in['force_change']);
        $id = DB::insert('users', [
            'username' => $username,
            'email' => $email,
            'password' => Auth::hash($password),
            'role' => $role,
            'status' => 'active',
            'group_id' => $groupId,
            'must_change_pw' => $forceChange ? 1 : 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        self::audit((int) ($actor['id'] ?? 0), 'user.create', 'user', $id);
        // 与前台注册共用同一个钩子：插件按「新账号」发初始积分/欢迎信时不会漏掉后台建的号
        \Core\Hook::fire('user.registered', ['user_id' => $id, 'username' => $username, 'email' => $email]);

        return ['id' => $id, 'username' => $username, 'password' => $password];
    }



    /**
     * 管理员改用户资料。
     * 用户名全局唯一，且只有管理员能改（前台没有任何改用户名的入口）。
     *
     * 账号保护规则统一在 guardTarget()/setRole() 里，这里再走一遍，
     * 防止有人绕过列表里的快捷按钮直接提交表单。
     */
    public static function adminUpdate(int $id, array $in): void
    {
        $row = self::guardTarget($id);
        $username = trim((string) ($in['username'] ?? $row['username']));
        $email = trim((string) ($in['email'] ?? $row['email']));
        if (! preg_match('/^[\x{4e00}-\x{9fa5}a-zA-Z0-9_]{2,16}$/u', $username)) {
            throw new \InvalidArgumentException('用户名需为 2-16 位中英文、数字或下划线');
        }
        // 只在「改成新名字」时拦保留名：历史遗留的 admin 之类账号仍能正常保存其他资料，
        // 也允许管理员把它改成别的名字（改出来就再也改不回去，符合预期）。
        if ($username !== (string) $row['username'] && self::isReservedName($username)) {
            throw new \InvalidArgumentException('这个用户名被系统保留，请换一个');
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('邮箱格式不正确');
        }
        if (self::usernameTaken($username, $id)) {
            throw new \InvalidArgumentException('用户名已被占用（用户名必须唯一）');
        }
        $dupMail = DB::scalar('SELECT id FROM users WHERE LOWER(email) = LOWER(?) AND id <> ?', [$email, $id]);
        if ($dupMail) {
            throw new \InvalidArgumentException('邮箱已被其他账号使用');
        }
        $role = (string) ($in['role'] ?? $row['role']);
        if (! array_key_exists($role, \Core\Perm::LEVELS)) {
            $role = (string) $row['role'];
        }
        self::assertRoleChange($row, $role);
        $status = (string) ($in['status'] ?? $row['status']);
        if (! in_array($status, ['active', 'banned', 'pending', 'deleted'], true)) {
            $status = (string) $row['status'];
        }
        if ((string) $row['role'] === 'founder' && $status !== 'active') {
            throw new \InvalidArgumentException('创始人账号不能被封禁或注销');
        }
        $bio = mb_substr(trim((string) ($in['bio'] ?? $row['bio'] ?? '')), 0, 200);

        DB::run('UPDATE users SET username = ?, email = ?, role = ?, status = ?, bio = ?, updated_at = ? WHERE id = ?',
            [$username, $email, $role, $status, $bio, gmdate('Y-m-d H:i:s'), $id]);
        // 注销时把通知正文里保存的用户名快照一并换掉：通知是历史文案，
        // 展示层没法再靠 JOIN 遮住，不改的话别人收到的「某某 回复了你」仍会露出旧用户名。
        // 不能只按 actor_id 找：同类通知聚合后 actor_id 只保留第一个触发者，正文却可能写着后来者。
        if ($status === 'deleted' && (string) $row['status'] !== 'deleted') {
            $oldName = (string) $row['username'];
            foreach (DB::all('SELECT id, data FROM notifications WHERE data LIKE ?', ['%' . $oldName . '%']) as $note) {
                $data = json_decode((string) $note['data'], true);
                if (is_array($data) && isset($data['text']) && is_string($data['text'])) {
                    $newText = str_replace($oldName, self::DELETED_NAME, $data['text']);
                    if ($newText !== $data['text']) {
                        $data['text'] = $newText;
                        DB::run('UPDATE notifications SET data = ? WHERE id = ?',
                            [json_encode($data, JSON_UNESCAPED_UNICODE), (int) $note['id']]);
                    }
                }
            }
        }
        if ($role !== (string) $row['role']) {
            self::syncGroupToRole($id, $role);
        } elseif ($role === 'member' && isset($in['group_id'])) {
            // 同一次保存里允许顺带把「实习会员」改成「正式会员」
            $gid = (int) $in['group_id'];
            $g = DB::one('SELECT id FROM user_groups WHERE id = ? AND tier = ?', [$gid, 'member']);
            if ($g) {
                DB::run('UPDATE users SET group_id = ? WHERE id = ?', [$gid, $id]);
            }
        }

        // 管理员可以强制重置密码：留空表示不改
        $newPass = (string) ($in['new_password'] ?? '');
        if ($newPass !== '') {
            if (($err = self::passwordStrengthError($newPass)) !== '') {
                throw new \InvalidArgumentException($err);
            }
            DB::run('UPDATE users SET password = ? WHERE id = ?', [Auth::hash($newPass), $id]);
            DB::run('DELETE FROM sessions WHERE user_id = ?', [$id]);
        }

        // 「下次登录必须修改密码」：勾上=1，取消=0。
        // 与重置密码配合使用最顺手：重置成临时密码 + 强制改密，管理员就不用知道最终密码。
        DB::run('UPDATE users SET must_change_pw = ? WHERE id = ?',
            [! empty($in['must_change_pw']) ? 1 : 0, $id]);
    }



    /**
     * 取目标用户并做账号保护检查：
     *  - 创始人谁都动不了（创始人自己可以改资料，但角色/状态另有约束）
     *  - 普通管理员不能互相改，也不能动创始人
     */
    public static function guardTarget(int $id): array
    {
        $row = DB::one('SELECT * FROM users WHERE id = ?', [$id]);
        if (! $row) {
            throw new \InvalidArgumentException('用户不存在');
        }
        $actor = Auth::user() ?? [];
        $actorRole = (string) ($actor['role'] ?? '');
        // 3.5.0：不能操作自己。早先只拦「管理员动其他管理员」，
        // 管理员点自己的封禁按钮能把自己踢下线，解封还得找创始人。
        if ((int) $row['id'] === (int) ($actor['id'] ?? 0)) {
            throw new \InvalidArgumentException('不能对自己执行该操作');
        }
        if ($actorRole === 'founder') {
            return $row;
        }
        if ((string) $row['role'] === 'founder') {
            throw new \InvalidArgumentException('创始人账号不可修改');
        }
        if ((string) $row['role'] === 'admin') {
            throw new \InvalidArgumentException('只有创始人可以管理其他管理员');
        }
        return $row;
    }



    /** 角色变更的三条硬规则 */
    private static function assertRoleChange(array $row, string $role): void
    {
        $actor = Auth::user() ?? [];
        $actorRole = (string) ($actor['role'] ?? '');
        if ((string) $row['role'] === 'founder' && $role !== 'founder') {
            throw new \InvalidArgumentException('创始人是站点所有者，不能被降级');
        }
        if ($role === 'founder' && (string) $row['role'] !== 'founder') {
            throw new \InvalidArgumentException('创始人只能有一个，不能把其他账号设为创始人');
        }
        if ($actorRole !== 'founder' && in_array($role, ['admin', 'founder'], true)
            && (string) $row['role'] !== $role) {
            throw new \InvalidArgumentException('只有创始人可以任免管理员');
        }
    }



    /** 角色变化后把用户组同步到对应档位（成员档保留原来的实习/正式身份） */
    private static function syncGroupToRole(int $id, string $role): void
    {
        if ($role === 'member') {
            $cur = DB::one('SELECT g.tier FROM users u LEFT JOIN user_groups g ON g.id = u.group_id WHERE u.id = ?', [$id]);
            if (($cur['tier'] ?? '') === 'member') {
                return; // 已经是实习或正式会员，别把人打回实习
            }
            $g = Group::bySlug('intern');
        } else {
            $g = Group::bySlug(match ($role) {
                'founder' => 'founder',
                'admin' => 'admin',
                'moderator' => 'moderator',
                default => 'member',
            });
        }
        if ($g) {
            DB::run('UPDATE users SET group_id = ? WHERE id = ?', [(int) $g['id'], $id]);
        }
    }



    /** 后台快捷改角色 */
    public static function setRole(int $id, string $role): void
    {
        $row = self::guardTarget($id);
        if (! array_key_exists($role, \Core\Perm::LEVELS)) {
            throw new \InvalidArgumentException('角色不存在');
        }
        self::assertRoleChange($row, $role);
        if ($role === (string) $row['role']) {
            return;
        }
        DB::run('UPDATE users SET role = ?, updated_at = ? WHERE id = ?', [$role, gmdate('Y-m-d H:i:s'), $id]);
        self::syncGroupToRole($id, $role);
        self::audit((int) (Auth::user()['id'] ?? 0), 'user.role', 'user', $id);
    }



    /** 后台快捷封禁 / 解封 */
    /**
     * 直接改账号状态（老入口：后台用户列表的下拉、插件调用）。
     *
     * 3.5.0 起「封禁」不再只是改一个布尔字段：处罚表才是事实来源，
     * 所以这里委托给 App\Penalty，顺手补上原因、期限与记录。
     * 新界面走处罚面板（可填原因和时长），这条路径只作为兜底。
     */
    public static function setStatus(int $id, string $status): void
    {
        $row = self::guardTarget($id);
        if (! in_array($status, ['active', 'banned'], true)) {
            throw new \InvalidArgumentException('状态不合法');
        }
        if ((string) $row['role'] === 'founder' && $status !== 'active') {
            throw new \InvalidArgumentException('创始人账号不能被封禁');
        }
        $actor = Auth::user() ?? ['id' => 0, 'role' => 'admin'];
        if ($status === 'banned') {
            if (\App\Penalty::banned($id) === null) {
                \App\Penalty::issue($actor, $id, 'ban', 'site', null, null, '由后台直接封禁，未填写具体原因', ['notify' => false]);
            }
            return;
        }
        // 解封：把该用户所有生效中的封禁解除
        foreach (\App\Penalty::active($id, 'ban', null) as $b) {
            \App\Penalty::revoke((int) $b['id'], '由后台直接解封', $actor);
        }
        DB::run("UPDATE users SET status = 'active', updated_at = ? WHERE id = ?", [gmdate('Y-m-d H:i:s'), $id]);
        self::audit((int) (Auth::user()['id'] ?? 0), 'user.status', 'user', $id);
    }



    /** 调整成员所属的组（只对普通成员有意义：实习 ↔ 正式） */
    public static function setGroup(int $id, int $groupId): void
    {
        $row = self::guardTarget($id);
        if ((string) $row['role'] !== 'member') {
            throw new \InvalidArgumentException('版主与管理员的分组跟随角色，不能单独调整');
        }
        $g = DB::one('SELECT id, tier, name FROM user_groups WHERE id = ?', [$groupId]);
        if (! $g || (string) $g['tier'] !== 'member') {
            throw new \InvalidArgumentException('只能选择会员档的用户组');
        }
        DB::run('UPDATE users SET group_id = ?, updated_at = ? WHERE id = ?', [$groupId, gmdate('Y-m-d H:i:s'), $id]);
        self::audit((int) (Auth::user()['id'] ?? 0), 'user.group', 'user', $id);
    }
}
