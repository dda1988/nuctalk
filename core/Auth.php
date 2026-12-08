<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** 会话与认证：密码哈希、登录态、封禁检查。 */
final class Auth
{
    /**
     * 站点实际部署路径，用作 cookie 作用域。
     *
     * 装在子目录（如 /bbs）时不能再用 "/"：同一域名根目录下常常还放着别的程序，
     * 大家的会话 cookie 都是 path=/，会互相覆盖（详见 sessionName() 的说明）。
     */
    public static function cookiePath(): string
    {
        $base = (string) ($GLOBALS['config']['app']['base_url'] ?? '');
        if ($base !== '' && preg_match('#^https?://#i', $base) === 1) {
            $base = (string) (parse_url($base, PHP_URL_PATH) ?: '');
        }
        $base = trim(str_replace('\\', '/', $base), '/');
        return $base === '' ? '/' : '/' . $base;
    }

    /**
     * 会话 cookie 名：带部署路径的短指纹。
     *
     * 同一域名下很可能并排放着不止一套程序（根目录一份、/bbs 一份，或者旁边还有
     * 别的 PHP 程序）。如果都叫 PHPSESSID，浏览器会把两条同名 cookie 一起发过来，
     * PHP 的解析是「后出现的覆盖先出现的」，而浏览器按 RFC 6265 把 path 长的排前面，
     * 于是 path=/ 的那条（别的程序的会话）反而胜出 —— 实测表现就是：
     * 在 /bbs 登录并勾了「记住我」，随便访问一下根目录的其他程序，再回来就掉线，
     * 而且会话 cookie 被覆盖成没有到期时间的那种，30 天免登录彻底失效。
     * 名字里带上路径指纹，两套程序的会话彻底分开，互不覆盖。
     */
    public static function sessionName(): string
    {
        return 'NUCTALK_' . substr(sha1(self::cookiePath()), 0, 6);
    }

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            $secure = ! empty($GLOBALS['config']['app']['https']);
            // 严格模式：不接受客户端自己编造的 session id（防会话固定），
            // 只使用服务端签发过的 id；登录成功时仍会 regenerate 一次。
            @ini_set('session.use_strict_mode', '1');
            @ini_set('session.use_only_cookies', '1');

            // 会话数据放数据库（见 SessionStore 里的说明）：宿主机按 php.ini 的 1440 秒
            // 跑 cron 清会话文件时，勾了「记住我 30 天」的人会被无声踢掉——0.15.4 实测
            // 就是这个问题。DB 还没就绪（安装流程）或结构没补齐时，才回退到文件会话。
            $dbSession = false;
            try {
                if (DB::ready() && Migrator::ready()) {
                    $dbSession = SessionStore::boot();
                }
            } catch (\Throwable $e) {
                $dbSession = false;
            }

            if ($dbSession) {
                // 回收节奏自己掌握（SessionStore::gc），不让 php.ini 的概率配置插手
                @ini_set('session.gc_probability', '0');
            } else {
                // 回退到文件会话时，尽量把 GC 期限放宽到一年，减少被清理导致的掉线
                $gc = (int) ini_get('session.gc_maxlifetime');
                if ($gc > 0 && $gc < 31536000) {
                    @ini_set('session.gc_maxlifetime', '31536000');
                }
            }

            // cookie 先按「浏览器会话」签发，勾了记住我时在 login() 里再改成带到期时间的那一种。
            // path 跟随实际部署目录（子目录部署时是 /bbs），不硬写 "/"，
            // 否则会和同域根目录下别的程序的会话 cookie 撞在一起。
            session_name(self::sessionName());
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => self::cookiePath(),
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => $secure,
            ]);
            session_start();
        }
    }

    /**
     * 登录保持天数（后台「站点设置 → 登录保持」）。
     * 0 表示只保持到关浏览器。DB 还没就绪时（安装流程）按 0 处理——
     * 宁可只给会话级 cookie，也不要因为读不到设置就发出一个长期凭证。
     */
    public static function keepDays(): int
    {
        try {
            $d = (int) Schema::setting('site.login_days', '30');
        } catch (\Throwable $e) {
            return 0;
        }
        return max(0, min(3650, $d));
    }

    /** 用同一个 session id 重发 cookie：$expires = 0 即浏览器会话 cookie */
    private static function issueCookie(int $expires): void
    {
        if (! ini_get('session.use_cookies') || session_id() === '') {
            return;
        }
        $p = session_get_cookie_params();
        setcookie(session_name(), session_id(), [
            'expires' => $expires,
            'path' => $p['path'] !== '' ? $p['path'] : '/',
            'domain' => (string) ($p['domain'] ?? ''),
            'secure' => (bool) ($p['secure'] ?? false),
            'httponly' => (bool) ($p['httponly'] ?? true),
            'samesite' => (string) ($p['samesite'] ?? 'Lax'),
        ]);
    }

    public static function hash(string $password): string
    {
        // 显式指定算法与 cost：PASSWORD_DEFAULT 会随 PHP 版本漂移，
        // 而且默认 cost=10 对公测环境偏低。11 约翻倍耗时（~100ms→200ms），可接受。
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 11]);
    }

    public static function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    /** 当前登录用户（含封禁过滤与登录态撤销校验） */
    public static function user(): ?array
    {
        static $cached = false;
        static $user = null;
        if ($cached) return $user;
        $cached = true;

        $id = $_SESSION['uid'] ?? null;
        if (! $id) return null;

        $row = DB::one('SELECT * FROM users WHERE id = :id', [':id' => $id]);
        if (! $row) {
            self::logout();
            return null;
        }

        // 封禁到期懒解封：库里 status 还是 banned，但处罚表里已经没有生效中的 ban
        // （到期或已被撤销）→ 回写 active 并放行。不做定时任务，省掉运维负担。
        // 注意必须在「判断 status」之前处理，否则同一请求里会读到旧状态直接登出。
        if ((string) $row['status'] === 'banned') {
            try {
                if (\App\Penalty::releaseIfExpired((int) $row['id'])) {
                    $row['status'] = 'active';
                }
            } catch (\Throwable $e) {
                // 处罚表还没就绪（升级途中）：保持原行为，不放行
            }
        }

        if (in_array((string) $row['status'], ['banned', 'deleted', 'pending'], true)) {
            self::logout();
            return null;
        }

        // 登录态必须有对应的 sessions 记录。
        // 改密码 / 找回密码 / 「退出其他设备」都会删掉记录，这里下一次请求就失效——
        // 否则数据库里的会话列表只是「给人看的」，实际踢不掉已经登录的浏览器。
        try {
            $sid = session_id();
            if ($sid !== '') {
                $alive = DB::one('SELECT last_active_at, expires_at FROM sessions WHERE id = ? AND user_id = ?', [$sid, (int) $id]);
                if (! $alive) {
                    self::logout();
                    return null;
                }
                // 「记住我」的到期时间由服务端判定：浏览器里的 cookie 到期时间可以被人手工改，
                // 只看 cookie 等于没有限制。到点就当没登录，顺手把会话记录删掉。
                $exp = trim((string) ($alive['expires_at'] ?? ''));
                if ($exp !== '') {
                    $ts = strtotime($exp . ' UTC');
                    if ($ts !== false && $ts <= time()) {
                        self::logout();
                        return null;
                    }
                }
                // 活跃时间由 SessionStore::updateTimestamp 维护（平均每 5 分钟一次），
                // 这里不再重复 UPDATE，免得每个请求都多一次写。
            }
        } catch (\Throwable $e) {
            // 老库尚未补 sessions 表时放行，不能让升级过程把所有人挡在门外
        }

        $user = $row;
        return $user;
    }

    public static function id(): ?int
    {
        $u = self::user();
        return $u ? (int) $u['id'] : null;
    }

    /**
     * 登录成功：换发 session id 并按「记住我」决定凭证有效期。
     *
     * $remember 只是用户的意愿，实际能记住多久由后台设置决定；
     * 后台设成 0（只保持到关浏览器）时，勾了记住我也不延长。
     */
    public static function login(int $uid, bool $remember = true): void
    {
        $old = session_id();
        session_regenerate_id(true);
        $_SESSION['uid'] = $uid;

        $days = self::keepDays();
        $keep = $remember && $days > 0;
        $expires = $keep ? time() + $days * 86400 : 0;
        // 服务端也记一份，供「登录设备」页展示与到点作废
        $_SESSION['_keep_until'] = $keep ? gmdate('Y-m-d H:i:s', $expires) : '';

        // 浏览器 cookie：勾了记住我 → 带到期时间；没勾 → 会话 cookie（关浏览器即失效）
        self::issueCookie($expires);

        self::trackSession($uid, session_id(), $old, $keep ? gmdate('Y-m-d H:i:s', $expires) : null);
    }

    /**
     * 登记当前会话，供「登录设备」页展示与远程登出使用。
     * 失败不阻断登录（例如极老的库还没补 sessions 表）。
     */
    private static function trackSession(int $uid, string $sid, string $oldSid = '', ?string $expiresAt = null): void
    {
        if ($sid === '') {
            return;
        }
        try {
            if ($oldSid !== '' && $oldSid !== $sid) {
                DB::run('DELETE FROM sessions WHERE id = ?', [$oldSid]);
            }
            $now = gmdate('Y-m-d H:i:s');
            DB::insertIgnore('sessions', [
                'id' => $sid,
                'user_id' => $uid,
                'ip_hash' => Util::ipHash(),
                'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
                'last_active_at' => $now,
                'expires_at' => $expiresAt,
                'created_at' => $now,
            ]);
            DB::run('UPDATE sessions SET user_id = ?, ip_hash = ?, user_agent = ?, last_active_at = ?, expires_at = ? WHERE id = ?', [
                $uid, Util::ipHash(), mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), $now, $expiresAt, $sid,
            ]);
        } catch (\Throwable $e) {
            // 忽略：不影响登录本身
        }
    }

    public static function logout(): void
    {
        $sid = session_id();
        if ($sid !== '') {
            try {
                DB::run('DELETE FROM sessions WHERE id = ?', [$sid]);
            } catch (\Throwable $e) {
                // 表不存在时忽略
            }
        }
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            // 属性与签发时保持一致（尤其 path），否则删不掉浏览器里那条
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => ($p['path'] ?? '') !== '' ? $p['path'] : '/',
                'domain' => (string) ($p['domain'] ?? ''),
                'secure' => (bool) ($p['secure'] ?? false),
                'httponly' => (bool) ($p['httponly'] ?? true),
                'samesite' => (string) ($p['samesite'] ?? 'Lax'),
            ]);
        }
        session_destroy();
    }

    /** 需要登录，否则跳登录页 */
    public static function requireLogin(): array
    {
        $u = self::user();
        if (! $u) {
            Util::flash('请先登录');
            Util::redirect('index.php?r=user.login');
        }
        return $u;
    }
}
