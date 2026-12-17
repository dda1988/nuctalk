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
use Core\Mailer;
use Core\Schema;
use Core\Throttle;
use Core\Util;

/** 用户业务：注册、登录、资料、密码、二次验证密码。 */
final class User
{
    /** 已注销账号在公开页面上的统一显示名（数据库里的用户名保留给后台核对与登录校验） */
    public const DELETED_NAME = '已注销用户';

    /** 公开显示用的用户名：状态为 deleted 时统一换成「已注销用户」 */
    public static function shownName(?string $username, ?string $status = null): string
    {
        return $status === 'deleted' ? self::DELETED_NAME : (string) $username;
    }

    /**
     * 主密码强度尺子：公测前从 6 位收紧到 8 位，并挡掉最常见的弱口令。
     * 返回空串表示通过；调用方按自己的错误通道抛出或返回。
     */
    public static function passwordStrengthError(string $pwd): string
    {
        $len = mb_strlen($pwd);
        if ($len < 8) {
            return '密码至少 8 位';
        }
        if ($len > 128) {
            return '密码最多 128 位';
        }
        $weak = [
            '12345678', '123456789', '1234567890', '123123123', '11111111', '00000000',
            'password', 'password1', 'password123', 'p@ssw0rd', 'admin123', 'admin12345',
            'qwerty123', 'abc12345', 'iloveyou', '65432121',
        ];
        if (in_array(mb_strtolower($pwd), $weak, true)) {
            return '这个密码太常见，请换一个';
        }
        return '';
    }

    /**
     * 保留用户名：一眼看上去像「官方/管理身份」的名字。
     *
     * 这类名字不会带来任何技术上的提权（鉴权按 id + role，不看用户名），
     * 真正的风险是仿冒：普通会员顶着 admin 发私信、发帖，别人会当成管理员。
     * 所以在注册、后台建号、后台改名三个入口统一拦掉。
     *
     * 比较规则：去空白 + 忽略大小写 + 去掉零宽字符，
     * 于是 Admin / ADMIN / a d m i n / admin​ 都算同一个保留名。
     * 只做整名匹配，不拦 admin_fan 这类「包含」写法，避免误伤正常用户。
     */
    private const RESERVED_NAMES = [
        // 英文与常见变体
        'admin', 'administrator', 'admins', 'superadmin', 'sysadmin', 'root',
        'moderator', 'mod', 'webmaster', 'master', 'owner', 'host', 'staff',
        'official', 'system', 'support', 'service', 'guest', 'anonymous',
        'nuctalk', 'null', 'undefined',
        // 中文：站长/版主/客服等身份词
        '管理员', '管理員', '超级管理员', '超管', '站長', '站长', '站长大人',
        '版主', '总版主', '官方', '官方团队', '官方账号',
        '客服', '系统', '系统管理员', '创始人', '创办人', '审核员', '小编',
    ];

    /** 用户名是否属于保留名（供注册/建号/改名与界面提示共用） */
    public static function isReservedName(string $name): bool
    {
        // 去掉空白（含全角空格）与零宽字符，防止用 "a d m i n" 这类写法绕过
        $probe = preg_replace('/[\s\x{3000}\x{200B}-\x{200D}\x{FEFF}]+/u', '', $name) ?? '';
        $probe = mb_strtolower($probe, 'UTF-8');
        if ($probe === '') {
            return false;
        }
        foreach (self::RESERVED_NAMES as $one) {
            if ($probe === mb_strtolower(trim($one), 'UTF-8')) {
                return true;
            }
        }
        return false;
    }

    /**
     * 用户名查重：忽略大小写。
     *
     * MySQL 的 utf8mb4 默认排序规则不区分大小写，SQLite 区分，
     * 于是同一个程序在两种库上行为不同：MySQL 拒绝 Admin（认为和 admin 重名），
     * SQLite 却允许 admin 与 Admin 并存，肉眼几乎分不出来。这里统一用 LOWER() 查，
     * 保证两种库都按「不区分大小写」判重。
     *
     * @param int $excludeId 改名时排除自己
     */
    private static function usernameTaken(string $username, int $excludeId = 0): bool
    {
        $sql = 'SELECT id FROM users WHERE LOWER(username) = LOWER(?)';
        $params = [$username];
        if ($excludeId > 0) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        return (bool) DB::scalar($sql . ' LIMIT 1', $params);
    }

    public static function register(array $in): array
    {
        // 兜底：路由层已经挡了一次，这里再挡一次。
        // 插件或以后新增的入口直接调 User::register 时，不会绕过「关闭注册」这个开关。
        if (Schema::setting('register.enabled', '1') !== '1') {
            throw new \RuntimeException('本站暂未开放注册');
        }
        $username = trim((string) ($in['username'] ?? ''));
        $email = trim((string) ($in['email'] ?? ''));
        $password = (string) ($in['password'] ?? '');
        $password2 = (string) ($in['password_confirm'] ?? '');

        if (! preg_match('/^[\x{4e00}-\x{9fa5}a-zA-Z0-9_]{2,16}$/u', $username)) {
            throw new \InvalidArgumentException('用户名需为 2-16 位中英文、数字或下划线');
        }
        if (self::isReservedName($username)) {
            throw new \InvalidArgumentException('这个用户名被系统保留，请换一个');
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('邮箱格式不正确');
        }
        if (($err = self::passwordStrengthError($password)) !== '') {
            throw new \InvalidArgumentException($err);
        }
        // 两次密码必须一致：少打一个字符会导致注册完立刻登不上，早期只靠用户自己发现
        if ($password !== $password2) {
            throw new \InvalidArgumentException('两次输入的密码不一致');
        }
        if (self::usernameTaken($username)) {
            throw new \InvalidArgumentException('用户名已被占用');
        }
        // 查重统一大小写不敏感：SQLite 的 = 区分大小写且唯一索引也区分，
        // 只写 email = ? 会放进 Test@x.com / test@x.com 两个账号（MySQL 默认排序规则则不分）。
        if (DB::one('SELECT id FROM users WHERE LOWER(email) = LOWER(?)', [$email])) {
            throw new \InvalidArgumentException('邮箱已被注册');
        }

        $now = gmdate('Y-m-d H:i:s');
        // 是否开启「注册后需验证」由站长决定（站点设置 → 注册审核）。
        // 关闭时直接可用，进「实习会员」组；开启时先落到等待验证组，邮件确认或管理员审核后转正。
        $needVerify = Schema::setting('register.verify', '0') === '1';
        $groupSlug = $needVerify ? 'pending' : 'intern';
        $group = Group::bySlug($groupSlug);

        $id = DB::insert('users', [
            'username' => $username,
            'email' => $email,
            'password' => Auth::hash($password),
            'role' => 'member',
            'status' => $needVerify ? 'pending' : 'active',
            'group_id' => $group ? (int) $group['id'] : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        self::audit($id, 'user.register', 'user', $id);
        \Core\Hook::fire('user.registered', ['user_id' => $id, 'username' => $username, 'email' => $email]);

        $mailed = false;
        if ($needVerify) {
            $token = self::issueVerifyToken($id);
            if (Mailer::configured()) {
                [$mailed] = self::sendVerifyMail($id, $email, $username, $token);
            }
        }

        return [
            'id' => $id,
            'username' => $username,
            'status' => $needVerify ? 'pending' : 'active',
            'need_verify' => $needVerify,
            'mailed' => $mailed,
        ];
    }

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
     * 生成一个够强的随机初始密码。
     * 去掉 0/O/1/l/I 这类靠肉眼分不清的字符——站长要把这串抄给别人的。
     */
    public static function randomPassword(int $len = 12): string
    {
        $alpha = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ';
        $digit = '23456789';
        $all = $alpha . $digit;
        for ($try = 0; $try < 20; $try++) {
            $out = '';
            for ($i = 0; $i < $len; $i++) {
                $out .= $all[random_int(0, strlen($all) - 1)];
            }
            // 至少要有一个数字、一个大写、一个小写，且过得了密码强度规则
            if (! preg_match('/[a-z]/', $out) || ! preg_match('/[A-Z]/', $out) || ! preg_match('/\d/', $out)) {
                continue;
            }
            if (self::passwordStrengthError($out) === '') {
                return $out;
            }
        }
        // 兜底（理论上到不了这里）：固定串 + 随机数字
        return 'Nuc' . random_int(100000, 999999) . 'Talk';
    }

    /**
     * 强制改密页专用：不校验原密码（对方刚刚用初始密码登录成功），顺手清掉其他设备的会话。
     */
    public static function forceChangePassword(int $uid, string $new, string $confirm): void
    {
        if (($err = self::passwordStrengthError($new)) !== '') {
            throw new \InvalidArgumentException($err);
        }
        if ($new !== $confirm) {
            throw new \InvalidArgumentException('两次输入的新密码不一致');
        }
        $row = DB::one('SELECT password FROM users WHERE id = ?', [$uid]);
        if (! $row) {
            throw new \InvalidArgumentException('用户不存在');
        }
        if (Auth::verify($new, (string) $row['password'])) {
            throw new \InvalidArgumentException('新密码不能与初始密码相同');
        }
        DB::run('UPDATE users SET password = ?, must_change_pw = 0, updated_at = ? WHERE id = ?',
            [Auth::hash($new), gmdate('Y-m-d H:i:s'), $uid]);
        // 只保留当前这台设备的会话：别的设备若也拿着初始密码登录过，一并作废
        DB::run('DELETE FROM sessions WHERE user_id = ? AND id <> ?', [$uid, session_id()]);
        self::audit($uid, 'user.password.force', 'user', $uid);
    }

    /** 生成邮箱验证令牌（24 小时有效），返回明文 token 供拼链接 */    public static function issueVerifyToken(int $uid): string
    {
        $token = bin2hex(random_bytes(32));
        DB::run('DELETE FROM user_tokens WHERE user_id = ? AND kind = ? AND used_at IS NULL', [$uid, 'verify']);
        DB::insert('user_tokens', [
            'user_id' => $uid,
            'kind' => 'verify',
            'token_hash' => hash('sha256', $token),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        return $token;
    }

    /** 发送验证邮件；返回 [是否成功, 错误信息] */
    public static function sendVerifyMail(int $uid, string $email, string $username, string $token): array
    {
        $site = Schema::setting('site.name', 'NucTalk');
        $link = Util::url('index.php?r=user.verify&token=' . $token);
        $html = '<div style="font-family:-apple-system,Segoe UI,Helvetica,Arial,sans-serif;font-size:14px;line-height:1.8;color:#222">'
            . '<p>' . Util::e($username) . '，你好：</p>'
            . '<p>感谢注册 <b>' . Util::e($site) . '</b>。点击下面的链接完成邮箱验证（24 小时内有效）：</p>'
            . '<p><a href="' . Util::e($link) . '" style="display:inline-block;padding:9px 18px;background:#4F72A8;color:#fff;border-radius:6px;text-decoration:none">验证邮箱</a></p>'
            . '<p style="color:#888;font-size:12px">如果按钮无法点击，请复制这个地址到浏览器打开：<br>' . Util::e($link) . '</p>'
            . '<p style="color:#888;font-size:12px">不是本人操作可以忽略这封邮件。</p></div>';
        return Mailer::send($email, '【' . $site . '】验证你的邮箱', $html, '验证链接（24 小时内有效）：' . $link);
    }

    /**
     * 验证邮箱：把账号从「等待验证」转成「实习会员」。
     * 返回 ok / invalid / expired，由页面翻译成提示文案。
     */
    public static function verifyEmail(string $token): string
    {
        $token = trim($token);
        if ($token === '') {
            return 'invalid';
        }
        $row = DB::one('SELECT * FROM user_tokens WHERE token_hash = ? AND kind = ? AND used_at IS NULL',
            [hash('sha256', $token), 'verify']);
        if (! $row) {
            return 'invalid';
        }
        if (strtotime((string) $row['expires_at']) < time()) {
            return 'expired';
        }
        self::approve((int) $row['user_id']);
        DB::run('UPDATE user_tokens SET used_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s'), (int) $row['id']]);
        return 'ok';
    }

    /** 通过验证：状态转正常，组成员身份落到实习会员 */
    public static function approve(int $uid): void
    {
        $g = Group::bySlug('intern');
        DB::run('UPDATE users SET status = ?, group_id = ?, updated_at = ? WHERE id = ?',
            ['active', $g ? (int) $g['id'] : null, gmdate('Y-m-d H:i:s'), $uid]);
        self::audit($uid, 'user.verified', 'user', $uid);
    }

    /**
     * 登录流程：
     *   1. 校验用户名 + 主密码
     *   2. 若该用户开启了「二次验证密码」，不直接登录，而是把用户 id 放进会话，
     *      由登录页弹出输入框；输入正确后才真正建立登录态（见 verifySecondPassword）
     *   3. 没开启则直接登录
     */
    public static function login(array $in): array
    {
        $username = trim((string) ($in['username'] ?? ''));
        $password = (string) ($in['password'] ?? '');

        // 同一 IP + 账号 10 分钟内错 15 次就暂时锁住，挡住字典爆破。
        // 只统计失败：正常登录成功会立刻清零，不会误伤反复登录的用户。
        $throttleKey = 'login:' . Util::ipHash() . ':' . mb_strtolower($username);
        if (Throttle::tooMany($throttleKey, 15, 600)) {
            throw new \InvalidArgumentException('尝试次数过多，请 10 分钟后再试');
        }

        $user = DB::one('SELECT * FROM users WHERE username = ? OR LOWER(email) = LOWER(?)', [$username, $username]);
        if (! $user || ! Auth::verify($password, $user['password'])) {
            Throttle::hit($throttleKey, 600);
            // 登录失败也留痕：入侵排查时要能还原爆破的时间线（ip_hash 随审计一起记）
            self::audit(null, 'user.login.fail', 'user', null);
            throw new \InvalidArgumentException('用户名或密码错误');
        }
        // 老库里的 bcrypt 是默认 cost=10；验证成功这一刻顺手升级到当前 cost，
        // 不用等用户改密码。哈希只在这一个入口能拿到明文，错过就得再等一年。
        if (password_needs_rehash((string) $user['password'], PASSWORD_BCRYPT, ['cost' => 11])) {
            DB::run('UPDATE users SET password = ? WHERE id = ?', [Auth::hash($password), $user['id']]);
        }
        Throttle::clear($throttleKey);
        if ($user['status'] === 'banned') {
            // 密码已经校验通过，这时才说明「封到几号、为什么」，不会泄露谁被封了。
            // 同时兜一次到期懒解封：库里的 status 可能还没被 Auth 回写。
            if (\App\Penalty::releaseIfExpired((int) $user['id'])) {
                $user['status'] = 'active';
            } else {
                $ban = \App\Penalty::banned((int) $user['id']);
                throw new \InvalidArgumentException(
                    $ban ? \App\Penalty::blockText($ban) : '该账号已被封禁'
                );
            }
        }
        if ($user['status'] === 'deleted') {
            throw new \InvalidArgumentException('该账号已注销');
        }
        // 等待验证 / 待审核的账号还没被放行：注册页承诺「验证后再登录」，
        // 这里必须真的挡住，否则未验证账号可以直接进站。
        if ($user['status'] === 'pending') {
            throw new \InvalidArgumentException('账号尚未完成验证，请先完成邮箱验证或等待管理员审核');
        }
        DB::run('UPDATE users SET last_seen_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s'), $user['id']]);

        if (self::hasSecondPassword($user)) {
            $_SESSION['_spwd_pending'] = (int) $user['id'];
            $_SESSION['_spwd_tries'] = 0;
            // 「记住我」的选择要跨过二次验证这一步：这时候还没真正登录，
            // 只是把意愿存进会话，等第二道口令通过后再按它发凭证。
            $_SESSION['_spwd_keep'] = ! empty($in['remember']) ? 1 : 0;
            return $user;
        }
        Auth::login((int) $user['id'], ! empty($in['remember']));
        self::audit((int) $user['id'], 'user.login', 'user', (int) $user['id']);
        return $user;
    }

    /** 该用户是否启用了二次验证密码 */
    public static function hasSecondPassword(array $user): bool
    {
        return ! empty($user['second_password_enabled']) && trim((string) ($user['second_password'] ?? '')) !== '';
    }

    /**
     * 校验二次验证密码（登录第二步）。
     * 连续错 5 次就作废这次待验证状态，必须重新输主密码，避免被暴力猜。
     */
    public static function verifySecondPassword(string $input): bool
    {
        $uid = (int) ($_SESSION['_spwd_pending'] ?? 0);
        if ($uid <= 0) {
            return false;
        }
        // 会话内的 5 次限制可以靠「清 cookie 重新登录」绕过，所以再加一道
        // 跨会话的限流（IP + 账号）：15 分钟内最多错 6 次。
        // 二级密码允许 4 位纯数字，没有这道闸等于可以慢慢爆破。
        $throttleKey = 'spwd:' . Util::ipHash() . ':' . $uid;
        if (Throttle::tooMany($throttleKey, 6, 900)) {
            unset($_SESSION['_spwd_pending'], $_SESSION['_spwd_tries'], $_SESSION['_spwd_keep']);
            throw new \InvalidArgumentException('二次验证密码错误次数过多，请 15 分钟后再试');
        }
        $tries = (int) ($_SESSION['_spwd_tries'] ?? 0) + 1;
        $_SESSION['_spwd_tries'] = $tries;
        if ($tries > 5) {
            unset($_SESSION['_spwd_pending'], $_SESSION['_spwd_tries']);
            throw new \InvalidArgumentException('尝试次数过多，请重新输入账号密码');
        }
        $row = DB::one('SELECT second_password, second_password_enabled FROM users WHERE id = ?', [$uid]);
        if (! $row || empty($row['second_password_enabled']) || ! Auth::verify(trim($input), (string) $row['second_password'])) {
            Throttle::hit($throttleKey, 900);
            return false;
        }
        Throttle::clear($throttleKey);
        $keep = (int) ($_SESSION['_spwd_keep'] ?? 1) === 1;
        unset($_SESSION['_spwd_pending'], $_SESSION['_spwd_tries'], $_SESSION['_spwd_keep']);
        Auth::login($uid, $keep);
        self::audit($uid, 'user.login', 'user', $uid);
        return true;
    }

    /**
     * 保存资料。只更新表单里确实出现的字段——
     * 设置页不再包含头像选择，若这里无条件写 avatar 会把用户头像清空。
     */
    public static function updateProfile(int $uid, array $in): void
    {
        // 邮箱修改：只有前台资料表单提交了 email 字段才处理（其他调用方不带它就不动）。
        // 用户名不可改，邮箱允许本人改，但格式、长度与唯一性都要校验（唯一索引兜底）。
        if (array_key_exists('email', $in)) {
            $email = trim((string) $in['email']);
            if ($email === '') {
                throw new \InvalidArgumentException('邮箱不能为空');
            }
            if (mb_strlen($email) > 128 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException('邮箱格式不正确');
            }
            $curEmail = (string) DB::scalar('SELECT email FROM users WHERE id = ?', [$uid]);
            if (strcasecmp($email, $curEmail) !== 0) {
                $dup = DB::scalar('SELECT id FROM users WHERE LOWER(email) = LOWER(?) AND id <> ?', [$email, $uid]);
                if ($dup) {
                    throw new \InvalidArgumentException('邮箱已被其他账号使用');
                }
                DB::run('UPDATE users SET email = ?, updated_at = ? WHERE id = ?',
                    [$email, gmdate('Y-m-d H:i:s'), $uid]);
                self::audit($uid, 'user.email.change', 'user', $uid);
            }
        }

        $bio = mb_substr(trim((string) ($in['bio'] ?? '')), 0, 200);

        $gender = (string) ($in['gender'] ?? '');
        if (! in_array($gender, ['m', 'f', 'n', ''], true)) {
            $gender = '';
        }

        // 主页：没写协议就补 https，补完还非法就当没填
        $website = trim((string) ($in['website'] ?? ''));
        if ($website !== '' && ! preg_match('#^https?://#i', $website)) {
            $website = 'https://' . ltrim($website, '/');
        }
        if ($website !== '' && ! filter_var($website, FILTER_VALIDATE_URL)) {
            $website = '';
        }
        $website = mb_substr($website, 0, 120);

        $wechat = mb_substr(trim((string) ($in['wechat'] ?? '')), 0, 64);
        $qq = (string) preg_replace('/\D/', '', (string) ($in['qq'] ?? ''));
        $qq = mb_substr($qq, 0, 16);
        $signature = mb_substr(trim((string) ($in['signature'] ?? '')), 0, 120);
        $now = gmdate('Y-m-d H:i:s');

        // 头像：只有表单真的提交了 avatar / avatar_url 才动它（见方法注释）
        // 现在只认三种写法：外链、upload:文件名、空（= 名字首字默认头像）。
        // 老版本存下的 guest/male/female/an1 之类在这里一律被洗成空。
        if (array_key_exists('avatar', $in) || array_key_exists('avatar_url', $in)) {
            $custom = trim((string) ($in['avatar_url'] ?? ''));
            $avatar = $custom !== '' ? $custom : trim((string) ($in['avatar'] ?? ''));
            if ($avatar !== '' && ! preg_match('#^https?://#i', $avatar) && ! str_starts_with($avatar, 'upload:')) {
                $avatar = '';
            }
            DB::run('UPDATE users SET bio = ?, avatar = ?, updated_at = ? WHERE id = ?', [$bio, $avatar, $now, $uid]);
        } else {
            DB::run('UPDATE users SET bio = ?, updated_at = ? WHERE id = ?', [$bio, $now, $uid]);
        }

        $hide = isset($in['hide_email']) ? (((string) $in['hide_email']) === '1' ? 1 : 0) : 1;
        // 帖内资料展示 / 主页收藏的公开开关（性别图标 / 签名 / 联系方式 / 收藏）。
        // 表单里没有这几个字段时（例如后台改用户）沿用库里的值，不会被这次保存清掉。
        $existing = DB::one('SELECT * FROM user_profiles WHERE user_id = ?', [$uid]);
        $vis = [];
        foreach (['show_gender' => 1, 'show_signature' => 0, 'show_contact' => 0, 'show_favorites' => 0] as $field => $def) {
            if (array_key_exists($field, $in)) {
                $vis[$field] = ! empty($in[$field]) ? 1 : 0;
            } else {
                $vis[$field] = $existing !== null ? (int) ($existing[$field] ?? $def) : $def;
            }
        }
        $row = [
            'hide_email' => $hide, 'gender' => $gender, 'website' => $website,
            'wechat' => $wechat, 'qq' => $qq, 'signature' => $signature,
            'show_gender' => $vis['show_gender'], 'show_signature' => $vis['show_signature'],
            'show_contact' => $vis['show_contact'], 'show_favorites' => $vis['show_favorites'],
            'updated_at' => $now,
        ];
        if ($existing) {
            DB::run('UPDATE user_profiles SET hide_email = ?, gender = ?, website = ?, wechat = ?, qq = ?, signature = ?,
                        show_gender = ?, show_signature = ?, show_contact = ?, show_favorites = ?, updated_at = ? WHERE id = ?',
                [$hide, $gender, $website, $wechat, $qq, $signature,
                 $vis['show_gender'], $vis['show_signature'], $vis['show_contact'], $vis['show_favorites'],
                 $now, (int) $existing['id']]);
        } else {
            DB::insert('user_profiles', $row + [
                'user_id' => $uid, 'created_at' => $now,
            ]);
        }
    }

    /** 只改头像（个人主页点头像时调用） */
    public static function setAvatar(int $uid, string $value): void
    {
        DB::run('UPDATE users SET avatar = ?, updated_at = ? WHERE id = ?',
            [$value, gmdate('Y-m-d H:i:s'), $uid]);
    }

    /**
     * 修改密码：原密码 + 两次新密码，三格都空则视为「本次不改密码」。
     * 成功后踢掉所有会话（含当前），需要重新登录。
     */
    public static function changePassword(int $uid, string $old, string $new, string $confirm): void
    {
        if (($err = self::passwordStrengthError($new)) !== '') {
            throw new \InvalidArgumentException($err);
        }
        if ($new !== $confirm) {
            throw new \InvalidArgumentException('两次输入的新密码不一致');
        }
        $user = DB::one('SELECT password FROM users WHERE id = ?', [$uid]);
        if (! $user || ! Auth::verify($old, $user['password'])) {
            throw new \InvalidArgumentException('原密码不正确');
        }
        if (Auth::verify($new, $user['password'])) {
            throw new \InvalidArgumentException('新密码不能和原密码相同');
        }
        DB::run('UPDATE users SET password = ?, updated_at = ? WHERE id = ?',
            [Auth::hash($new), gmdate('Y-m-d H:i:s'), $uid]);
        DB::run('DELETE FROM sessions WHERE user_id = ?', [$uid]);
        self::audit($uid, 'user.password.change', 'user', $uid);
    }

    /**
     * 保存「二次验证密码」开关。
     *
     * 规则（和界面上的说明保持一致）：
     *   - 勾选开启：新密码至少 6 位，支持纯数字、英文、中文（比如「123456」「mycat77」「小猫咪」）
     *   - 已开启时只改密码：留空表示不改，沿用旧密码
     *   - 取消勾选：关闭，并清空已存的密码哈希
     */
    public static function saveSecondPassword(int $uid, bool $enable, string $pass, string $confirm, bool $currentlyOn): void
    {
        $row = DB::one('SELECT second_password FROM users WHERE id = ?', [$uid]);
        $has = trim((string) ($row['second_password'] ?? '')) !== '';

        if (! $enable) {
            DB::run('UPDATE users SET second_password = NULL, second_password_enabled = 0, updated_at = ? WHERE id = ?',
                [gmdate('Y-m-d H:i:s'), $uid]);
            self::audit($uid, 'user.second_password.disable', 'user', $uid);
            return;
        }

        $pass = trim($pass);
        if ($pass === '' && $currentlyOn && $has) {
            // 只保持开启，不动密码
            DB::run('UPDATE users SET second_password_enabled = 1, updated_at = ? WHERE id = ?',
                [gmdate('Y-m-d H:i:s'), $uid]);
            return;
        }
        if (mb_strlen($pass) < 6) {
            throw new \InvalidArgumentException('二次验证密码至少 6 位');
        }
        if (mb_strlen($pass) > 32) {
            throw new \InvalidArgumentException('二次验证密码最多 32 位');
        }
        if ($confirm !== '' && $pass !== trim($confirm)) {
            throw new \InvalidArgumentException('两次输入的二次验证密码不一致');
        }
        DB::run('UPDATE users SET second_password = ?, second_password_enabled = 1, updated_at = ? WHERE id = ?',
            [Auth::hash($pass), gmdate('Y-m-d H:i:s'), $uid]);
        self::audit($uid, 'user.second_password.enable', 'user', $uid);
    }

    /**
     * 密码重置：生成一次性 token（15 分钟），有邮件服务就发信，没有就记审计。
     * 无论邮箱是否存在都返回同样的文案，避免被用来探测注册用户。
     */
    public static function requestPasswordReset(string $email): string
    {
        $user = DB::one('SELECT id, username, email FROM users WHERE LOWER(email) = LOWER(?)', [$email]);
        if (! $user) {
            return 'ok';
        }
        $token = bin2hex(random_bytes(32));
        // 不再"每次请求先删旧 token"：攻击者反复提交会让受害者手上的链接作废，
        // 这是账户恢复 DoS。多个 token 并存，任一个消费成功就把该用户全部作废。
        DB::insert('password_reset_tokens', [
            'user_id' => $user['id'], 'token_hash' => hash('sha256', $token),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 900),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $link = Util::url('index.php?r=user.reset&token=' . $token);
        $site = Schema::setting('site.name', 'NucTalk');
        $html = '<div style="font-family:-apple-system,Segoe UI,Helvetica,Arial,sans-serif;font-size:14px;line-height:1.8;color:#222">'
            . '<p>' . Util::e($user['username']) . '，你好：</p>'
            . '<p>我们收到了重置 <b>' . Util::e($site) . '</b> 密码的请求。点击下面的链接设置新密码（15 分钟内有效）：</p>'
            . '<p><a href="' . Util::e($link) . '" style="display:inline-block;padding:9px 18px;background:#4F72A8;color:#fff;border-radius:6px;text-decoration:none">重置密码</a></p>'
            . '<p style="color:#888;font-size:12px">如果按钮无法点击，请复制这个地址到浏览器打开：<br>' . Util::e($link) . '</p>'
            . '<p style="color:#888;font-size:12px">重置后二级验证密码会一并清除，所有已登录设备都会退出。</p>'
            . '<p style="color:#888;font-size:12px">如果不是你本人操作，忽略这封邮件即可，密码不会改变。</p></div>';
        $sent = false;
        if (Mailer::configured()) {
            [$sent, ] = Mailer::send((string) $user['email'], '【' . $site . '】重置密码', $html, '重置密码链接（15 分钟内有效）：' . $link);
        }
        self::audit((int) $user['id'], 'password.reset.request', 'user', (int) $user['id']);
        return $sent ? 'mail' : 'ok';
    }

    public static function resetPassword(string $token, string $new): string
    {
        $hash = hash('sha256', $token);
        $row = DB::one('SELECT * FROM password_reset_tokens WHERE token_hash = ? AND used_at IS NULL', [$hash]);
        if (! $row) return '重置链接无效或已使用';
        if (strtotime($row['expires_at']) < time()) return '重置链接已过期';
        if (($err = self::passwordStrengthError($new)) !== '') {
            return $err;
        }
        DB::tx(function () use ($row, $new, $hash) {
            // 主密码与二级密码一起重置：
            // 找回密码走的是「我控制这个邮箱」这条证明，旧二级密码此时已经无从校验，
            // 若保留它，用户会被自己早先设的口令卡在登录第二步（而且再也想不起来）。
            DB::run('UPDATE users SET password = ?, second_password = NULL, second_password_enabled = 0, updated_at = ? WHERE id = ?',
                [Auth::hash($new), gmdate('Y-m-d H:i:s'), $row['user_id']]);
            // 一次成功就把该用户所有未消费的链接作废，避免旧链接在改密后仍可用
            DB::run('UPDATE password_reset_tokens SET used_at = ? WHERE user_id = ? AND used_at IS NULL',
                [gmdate('Y-m-d H:i:s'), $row['user_id']]);
            DB::run('DELETE FROM sessions WHERE user_id = ?', [$row['user_id']]);
        });
        // 清掉可能残留的「已过主密码、待输二级密码」会话状态
        if ((int) ($_SESSION['_spwd_pending'] ?? 0) === (int) $row['user_id']) {
            unset($_SESSION['_spwd_pending'], $_SESSION['_spwd_tries']);
        }
        self::audit((int) $row['user_id'], 'password.reset.done', 'user', (int) $row['user_id']);
        return 'ok';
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

    public static function audit(?int $actor, string $action, ?string $type, ?int $id): void
    {
        DB::run('INSERT INTO audit_logs (actor_id, action, subject_type, subject_id, ip_hash, created_at)
                 VALUES (?,?,?,?,?,?)',
            [$actor, $action, $type, $id, Util::ipHash(), gmdate('Y-m-d H:i:s')]);
    }
}
