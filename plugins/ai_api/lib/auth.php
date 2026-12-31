<?php

declare(strict_types=1);

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

use Core\DB;
use Core\Perm;
use Core\Schema;
use Core\Throttle;
use Core\Util;



/* ------------------------------------------------------------------ 输出 */
//
// 所有出口都从这里走：AI 拿到的一定是 JSON，不会是论坛的 HTML 错误页。
// 这一点很重要 —— 如果中间某个环节 Util::abort() 了，客户端收到的是
// 一整页中文 404 页面，模型只会报「返回内容不是 JSON」，站长无从排查。

/**
 * 统一的 JSON 出口。
 *
 * 为什么要自己包一层而不是直接调 Util::json()：json_encode() 在遇到非法 UTF-8
 * 时返回 false，Util::json() 会把这个 false 当字符串 echo 出去 —— 客户端收到的是
 * 一个 200 的空响应体。对 AI 来说「没有内容」比「明确的错误」难查一百倍：
 * 它只会报「返回的不是 JSON」，站长也看不到任何线索。
 * 所以这里退化一次（非法字节替换成 U+FFFD），再不行才吐一个固定的错误体。
 */
function ai_api_json(array $payload, int $status = 200): never
{
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    $out = json_encode($payload, $flags);
    if ($out === false) {
        $out = json_encode($payload, $flags | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    if ($out === false) {
        $status = 500;
        $out = '{"ok":false,"error":{"code":"encode_failed","message":"服务器生成响应时出错，请检查内容里是否含非法字符"}}';
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo $out;
    exit;
}



function ai_api_ok(array $data): never
{
    ai_api_json(['ok' => true, 'data' => $data]);
}



function ai_api_fail(string $code, string $message, int $status = 400, array $extra = []): never
{
    ai_api_json(array_merge([
        'ok' => false,
        'error' => ['code' => $code, 'message' => $message],
    ], $extra), $status);
}



/** 站点绝对地址：base_url 为空时按当前请求推导 */
function ai_api_base(): string
{
    // 新版核心统一走 Util::absoluteBase()（含 Host 格式校验）；旧核心退回原逻辑
    return method_exists(Util::class, 'absoluteBase') ? Util::absoluteBase() : (function (): string {
        $base = rtrim(Util::url(''), '/');
        if ($base === '' || $base[0] === '/') {
            $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
            $scheme = (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $base = $scheme . '://' . $host . $base;
        }
        return rtrim($base, '/');
    })();
}



/* ------------------------------------------------------------------ 令牌 */

/**
 * 从请求里取令牌。
 *
 * 为什么要这么多层兜底：共享虚拟主机上 Authorization 头经常被吃掉
 * （FastCGI 没透传、Apache 的 mod_rewrite 把 Authorization 转成 REDIRECT_ 前缀），
 * 站长按文档填了 Bearer 却一直 401，会以为是程序坏了。所以再认一条 X-Api-Token。
 */
function ai_api_raw_token(): string
{
    $raw = '';
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $k) {
        if (! empty($_SERVER[$k])) {
            $raw = (string) $_SERVER[$k];
            break;
        }
    }
    if ($raw === '' && ! empty($_SERVER['HTTP_X_API_TOKEN'])) {
        $raw = 'Bearer ' . (string) $_SERVER['HTTP_X_API_TOKEN'];
    }
    if ($raw === '' && function_exists('getallheaders')) {
        foreach ((array) getallheaders() as $k => $v) {
            if (strcasecmp((string) $k, 'Authorization') === 0) {
                $raw = (string) $v;
                break;
            }
        }
    }
    $raw = trim($raw);
    if (preg_match('/^Bearer\s+(\S+)$/i', $raw, $m)) {
        return $m[1];
    }
    // 也接受裸令牌（有些客户端会把「Bearer」当成多余的字）
    return $raw;
}



/**
 * 校验令牌并返回 [令牌行, 用户行]，任何不合法都直接以 JSON 结束请求。
 */
function ai_api_auth(): array
{
    $plain = ai_api_raw_token();
    if ($plain === '') {
        ai_api_fail('auth_missing', '缺少令牌。请在请求头加上 Authorization: Bearer nt_xxx（或 X-Api-Token: nt_xxx）', 401);
    }

    ai_api_install();
    $row = DB::one(
        'SELECT * FROM ' . DB::table('api_tokens') . ' WHERE token_hash = ? LIMIT 1',
        [hash('sha256', $plain)]
    );
    if (! $row) {
        ai_api_fail('auth_invalid', '令牌无效（可能已吊销，或者复制时少了字符）', 401);
    }
    if (! empty($row['revoked_at'])) {
        ai_api_fail('auth_revoked', '令牌已被吊销，请到后台重新生成', 401);
    }
    if (! empty($row['expires_at']) && (string) $row['expires_at'] < gmdate('Y-m-d H:i:s')) {
        ai_api_fail('auth_expired', '令牌已过期，请到后台重新生成', 401);
    }

    $user = DB::one('SELECT * FROM ' . DB::table('users') . ' WHERE id = ?', [(int) $row['user_id']]);
    if (! $user) {
        ai_api_fail('auth_orphan', '令牌绑定的账号已不存在', 401);
    }
    if ((string) $user['status'] === 'banned') {
        ai_api_fail('auth_banned', '令牌绑定的账号目前处于封禁状态', 403);
    }

    // 身份闸门：只有创始人，或白名单内且用户名未改、仍为正式会员的演员可用。
    // 放在限流之前：过不了闸门的请求不该消耗令牌额度，改名触发移出时也先吊销令牌。
    $gate = ai_api_identity_gate($user);
    if (! $gate['ok']) {
        ai_api_fail((string) $gate['code'], (string) $gate['message'], (int) $gate['status']);
    }

    // 限流按令牌算，不按 IP：同一个 AI 平台每次请求的出口 IP 可能不一样
    $key = 'ai_api:' . (int) $row['id'];
    if (Throttle::tooMany($key, AI_API_PER_HOUR, 3600)) {
        ai_api_fail('rate_limited', '本令牌每小时最多 ' . AI_API_PER_HOUR . ' 次调用，请稍后再试', 429);
    }
    Throttle::hit($key, 3600);

    ai_api_touch((int) $row['id']);

    return ['token' => $row, 'user' => $user];
}



/** 记录「最后一次使用」：只用于后台辨识令牌是否还在用，失败不影响本次请求 */
function ai_api_touch(int $id): void
{
    try {
        DB::run(
            'UPDATE ' . DB::table('api_tokens') . ' SET last_used_at = ?, last_ip = ? WHERE id = ?',
            [gmdate('Y-m-d H:i:s'), Util::ipHash(), $id]
        );
    } catch (\Throwable $e) {
        // 忽略
    }
}



/**
 * 生成令牌。返回的 plain 是明文，只在生成这一刻存在 —— 调用方必须立刻给它找地方存。
 *
 * 令牌只能授权给：创始人本人，或白名单内的演员（$uid 是绑定账号的 user_id）。
 * 后台表单和这里各自校验一次 —— 只靠下拉框不算数。
 */
function ai_api_create(int $uid, string $name, int $forumId, int $days): array
{
    ai_api_install();
    ai_api_reconcile_actors();

    $uid = (int) $uid;
    if ($uid <= 0) {
        throw new \InvalidArgumentException('请选择授权演员（创始人本人或白名单内的演员）');
    }
    $identity = DB::one('SELECT id, username, role, status FROM ' . DB::table('users') . ' WHERE id = ?', [$uid]);
    if (! $identity) {
        throw new \InvalidArgumentException('选择的授权演员不存在');
    }
    if ((string) $identity['role'] !== 'founder') {
        $actor = ai_api_actor_by_user($uid);
        if (! $actor
            || (int) $actor['whitelisted'] !== 1
            || (string) $identity['role'] !== 'member'
            || (string) $identity['status'] !== 'active'
            || (string) $identity['username'] !== (string) $actor['username_snapshot']
        ) {
            throw new \InvalidArgumentException('只能授权给创始人本人或白名单内的演员');
        }
    }

    $plain = AI_API_PREFIX . bin2hex(random_bytes(20)); // nt_ + 40 位 hex
    $name = trim($name) !== '' ? mb_substr(trim($name), 0, 64) : 'AI 助手';
    $forumId = max(0, $forumId);
    $days = max(1, $days);
    $expires = $days > 0 ? gmdate('Y-m-d H:i:s', time() + $days * 86400) : null;

    $id = DB::insert('api_tokens', [
        'user_id' => $uid,
        'name' => $name,
        'token_hash' => hash('sha256', $plain),
        // 前 11 位足够在后台列表里区分是哪一个，又不足以推出完整令牌
        'token_hint' => substr($plain, 0, 11),
        'forum_id' => $forumId,
        'expires_at' => $expires,
        'created_at' => gmdate('Y-m-d H:i:s'),
    ]);

    return ['id' => $id, 'plain' => $plain, 'hint' => substr($plain, 0, 11), 'expires_at' => $expires];
}



function ai_api_list(): array
{
    ai_api_install();
    // 先核对演员快照：从核心后台改了演员用户名，这里打开时就能看到它已被移出且令牌已吊销
    ai_api_reconcile_actors();
    return DB::all(
        'SELECT t.*, u.username, u.role AS user_role,
                a.id AS actor_id, a.whitelisted AS actor_whitelisted,
                a.removed_reason AS actor_removed_reason,
                a.username_snapshot AS actor_username_snapshot
         FROM ' . DB::table('api_tokens') . ' t
         LEFT JOIN ' . DB::table('users') . ' u ON u.id = t.user_id
         LEFT JOIN ' . DB::table('api_actors') . ' a ON a.user_id = t.user_id
         ORDER BY (t.revoked_at IS NULL) DESC, t.id DESC'
    );
}



/** 吊销：只写 revoked_at，不删行（删了就看不出「这个令牌曾经存在过」） */
function ai_api_revoke(int $id): bool
{
    ai_api_install();
    $st = DB::run(
        'UPDATE ' . DB::table('api_tokens') . ' SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL',
        [gmdate('Y-m-d H:i:s'), $id]
    );
    return $st->rowCount() > 0;
}



/** 已吊销且 30 天没动过的令牌可以清掉，列表不至于越积越长 */
function ai_api_purge_revoked(): int
{
    ai_api_install();
    $cut = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
    $st = DB::run(
        'DELETE FROM ' . DB::table('api_tokens') . ' WHERE revoked_at IS NOT NULL AND revoked_at < ?',
        [$cut]
    );
    return $st->rowCount();
}



/* ------------------------------------------------------------------ 演员与白名单 */
//
// 1.2.3 起，AI 发帖不再允许随便拿哪个账号的令牌来用：
//   - 后台页面只允许创始人操作（见 admin.php 顶部）；
//   - 令牌只能授权给「创始人本人」或「白名单内的演员」；
//   - 演员是插件里新增的真实用户（正式会员），也只能由插件新增；
//   - 演员改用户名（只能走核心后台「编辑用户」）→ 自动移出白名单 + 吊销其全部令牌。
//
// 为什么用「读时核对快照」而不是只靠改名时触发：
//   核心目前没有用户更新钩子，前台也没有改用户名入口，改名入口只有后台用户编辑页。
//   如果只在插件自己的改名表单里做，从核心后台改名就兜不住。所以这里在每次 API
//   鉴权、每次打开插件后台时，都把演员表里存的 username_snapshot 和当前 users 表
//   比一遍 —— 无论从哪里改（含直接改库），都躲不过。

/** 创始人账号（唯一）。找不到返回 null。 */
function ai_api_founder(): ?array
{
    try {
        $row = DB::one(
            'SELECT id, username, role, status, group_id FROM ' . DB::table('users') . " WHERE role = 'founder' ORDER BY id LIMIT 1"
        );
        return $row ?: null;
    } catch (\Throwable $e) {
        return null;
    }
}



/** 按账号 id 取演员记录（没有则 null） */
function ai_api_actor_by_user(int $uid): ?array
{
    ai_api_install();
    $row = DB::one('SELECT * FROM ' . DB::table('api_actors') . ' WHERE user_id = ? LIMIT 1', [$uid]);
    return $row ?: null;
}



/** 吊销某个账号名下全部未吊销令牌，返回受影响条数 */
function ai_api_revoke_user_tokens(int $uid): int
{
    ai_api_install();
    $st = DB::run(
        'UPDATE ' . DB::table('api_tokens') . ' SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL',
        [gmdate('Y-m-d H:i:s'), $uid]
    );
    return $st->rowCount();
}



/**
 * 把演员移出白名单并吊销其全部令牌。
 * 用在：手动移出、改名、角色变化、账号删除。
 */
function ai_api_actor_disable(array $actor, string $reason): int
{
    ai_api_install();
    $now = gmdate('Y-m-d H:i:s');
    DB::run(
        'UPDATE ' . DB::table('api_actors') . '
         SET whitelisted = 0, removed_reason = ?, removed_at = ?, updated_at = ?
         WHERE id = ? AND whitelisted = 1',
        [$reason, $now, $now, (int) $actor['id']]
    );
    return ai_api_revoke_user_tokens((int) $actor['user_id']);
}



/**
 * 核对所有在白名单内的演员：
 *   - 账号不存在 → user_deleted
 *   - 角色不再是 member → role_changed（演员只该是普通正式会员，提权即视为身份变了）
 *   - 当前用户名 ≠ 快照 → username_changed
 * 命中任一条就自动移出白名单，并吊销该演员的全部令牌（含其它未吊销的）。
 * 返回本次被自动移出的演员数。
 */
function ai_api_reconcile_actors(): int
{
    ai_api_install();
    $rows = DB::all(
        'SELECT a.*, u.id AS cur_uid, u.username AS cur_username, u.role AS cur_role
         FROM ' . DB::table('api_actors') . ' a
         LEFT JOIN ' . DB::table('users') . ' u ON u.id = a.user_id
         WHERE a.whitelisted = 1'
    );
    $changed = 0;
    foreach ($rows as $a) {
        $reason = '';
        if (empty($a['cur_uid'])) {
            $reason = 'user_deleted';
        } elseif ((string) ($a['cur_role'] ?? '') !== 'member') {
            $reason = 'role_changed';
        } elseif ((string) ($a['cur_username'] ?? '') !== (string) $a['username_snapshot']) {
            $reason = 'username_changed';
        }
        if ($reason === '') {
            continue;
        }
        ai_api_actor_disable($a, $reason);
        try {
            \App\User::audit(null, 'api.actor.removed', 'user', (int) $a['user_id']);
        } catch (\Throwable $e) {
            // 审计写不上不影响「已经移出 + 已经吊销」这两个事实
        }
        $changed++;
    }
    return $changed;
}



/**
 * 演员列表（给后台）：已先做一次改名/角色变化核对。
 */
function ai_api_actors(): array
{
    ai_api_install();
    ai_api_reconcile_actors();
    return DB::all(
        'SELECT a.*, u.id AS cur_uid, u.username AS cur_username, u.email AS cur_email,
                u.role AS cur_role, u.status AS user_status, g.name AS group_name,
                (SELECT COUNT(*) FROM ' . DB::table('api_tokens') . ' t
                 WHERE t.user_id = a.user_id AND t.revoked_at IS NULL) AS active_tokens
         FROM ' . DB::table('api_actors') . ' a
         LEFT JOIN ' . DB::table('users') . ' u ON u.id = a.user_id
         LEFT JOIN ' . DB::table('user_groups') . ' g ON g.id = u.group_id
         ORDER BY a.id DESC'
    );
}



/**
 * 可供「生成令牌」选择的授权身份：创始人本人 + 白名单内的演员。
 * 创始人排最后，避免选错；只有白名单内 actor 且当前仍是 member 的演员会被列出。
 */
function ai_api_token_identities(): array
{
    ai_api_install();
    ai_api_reconcile_actors();
    $out = [];
    $actors = DB::all(
        'SELECT a.user_id, u.username
         FROM ' . DB::table('api_actors') . ' a
         JOIN ' . DB::table('users') . ' u ON u.id = a.user_id
         WHERE a.whitelisted = 1 AND u.role = ?
         ORDER BY a.id ASC',
        ['member']
    );
    foreach ($actors as $r) {
        $out[] = ['user_id' => (int) $r['user_id'], 'username' => (string) $r['username'], 'kind' => 'actor'];
    }
    $founder = ai_api_founder();
    if ($founder && (string) $founder['role'] === 'founder') {
        $out[] = ['user_id' => (int) $founder['id'], 'username' => (string) $founder['username'], 'kind' => 'founder'];
    }
    return $out;
}



/**
 * 新增演员：用核心 User::adminCreate() 建一个真实用户（正式会员），
 * 再写演员记录并自动加入白名单。
 *
 * - 密码留空由核心随机生成，这里丢弃明文不显示（演员只能通过令牌发言，不需要网页登录）；
 * - 邮箱留空自动生成占位邮箱 xxx@actor.invalid（语法合法、不可投递、不会撞真实用户）；
 * - 建用户 + 写演员记录包在同一个事务里，任何一步失败整体回滚，不留孤儿账号。
 *
 * @return array{actor_id:int,user_id:int,username:string,email:string}
 */
function ai_api_actor_create(string $username, string $email, int $createdBy): array
{
    ai_api_install();
    $username = trim($username);
    $email = trim($email);
    if ($username === '') {
        throw new \InvalidArgumentException('请填写演员用户名');
    }
    if ($email === '') {
        $email = 'actor-' . bin2hex(random_bytes(6)) . '@actor.invalid';
    }

    $group = \App\Group::bySlug('member');
    if (! $group) {
        throw new \RuntimeException('找不到「正式会员」用户组，无法创建演员');
    }

    $pdo = DB::pdo();
    $own = ! $pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $made = \App\User::adminCreate([
            'username' => $username,
            'email' => $email,
            'password' => '',
            'role' => 'member',
            'group_id' => (int) $group['id'],
            'force_change' => false,
        ]);
        $now = gmdate('Y-m-d H:i:s');
        $actorId = DB::insert('api_actors', [
            'user_id' => (int) $made['id'],
            'username_snapshot' => (string) $made['username'],
            'whitelisted' => 1,
            'removed_reason' => null,
            'removed_at' => null,
            'created_by' => $createdBy,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        \App\User::audit($createdBy, 'api.actor.create', 'user', (int) $made['id']);
        if ($own) {
            $pdo->commit();
        }
    } catch (\Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'actor_id' => (int) $actorId,
        'user_id' => (int) $made['id'],
        'username' => (string) $made['username'],
        'email' => $email,
    ];
}



/**
 * 移出 / 重新加入白名单。
 * 移出：同时吊销该演员全部未吊销令牌。
 * 重新加入：快照改为当前用户名，旧令牌不会恢复（需要重新生成）。
 *
 * @return array{username:string,revoked:int}
 */
function ai_api_actor_set_whitelist(int $actorId, bool $on, int $by): array
{
    ai_api_install();
    $actor = DB::one('SELECT * FROM ' . DB::table('api_actors') . ' WHERE id = ?', [$actorId]);
    if (! $actor) {
        throw new \InvalidArgumentException('演员记录不存在');
    }
    $uid = (int) $actor['user_id'];
    $now = gmdate('Y-m-d H:i:s');

    if ($on) {
        $u = DB::one('SELECT id, username, role FROM ' . DB::table('users') . ' WHERE id = ?', [$uid]);
        if (! $u) {
            throw new \InvalidArgumentException('这个演员对应的用户账号已不存在，不能重新加入白名单');
        }
        if ((string) $u['role'] !== 'member') {
            throw new \InvalidArgumentException('该账号角色已不是普通会员，不能重新作为 AI 演员');
        }
        DB::run(
            'UPDATE ' . DB::table('api_actors') . '
             SET whitelisted = 1, username_snapshot = ?, removed_reason = NULL, removed_at = NULL, updated_at = ?
             WHERE id = ?',
            [(string) $u['username'], $now, $actorId]
        );
        \App\User::audit($by, 'api.actor.whitelist.add', 'user', $uid);
        return ['username' => (string) $u['username'], 'revoked' => 0];
    }

    $revoked = ai_api_actor_disable($actor, 'manual');
    DB::run('UPDATE ' . DB::table('api_actors') . ' SET updated_at = ? WHERE id = ?', [$now, $actorId]);
    \App\User::audit($by, 'api.actor.whitelist.remove', 'user', $uid);
    return ['username' => (string) $actor['username_snapshot'], 'revoked' => $revoked];
}



/**
 * 令牌绑定身份闸门：只有创始人，或「白名单内 + 用户名未变 + 仍为正式会员」的演员放行。
 * 命中改名/角色变化时，在这里立刻移出白名单并吊销该演员全部令牌（懒校验兜底）。
 *
 * @return array{ok:bool,kind?:string,status?:int,code?:string,message?:string}
 */
function ai_api_identity_gate(array $user): array
{
    if ((string) ($user['role'] ?? '') === 'founder') {
        return ['ok' => true, 'kind' => 'founder'];
    }
    $actor = ai_api_actor_by_user((int) $user['id']);
    if (! $actor) {
        return [
            'ok' => false, 'status' => 403, 'code' => 'actor_not_allowed',
            'message' => '令牌绑定的账号不是 AI 演员。本接口只接受创始人或白名单演员的令牌，请到后台重新生成。',
        ];
    }
    if ((int) $actor['whitelisted'] !== 1) {
        return [
            'ok' => false, 'status' => 403, 'code' => 'actor_not_whitelisted',
            'message' => '该演员已移出白名单，令牌不可用。',
        ];
    }
    $reason = '';
    if ((string) ($user['status'] ?? '') !== 'active') {
        $reason = 'status_changed';
    } elseif ((string) ($user['role'] ?? '') !== 'member') {
        $reason = 'role_changed';
    } elseif ((string) ($user['username'] ?? '') !== (string) $actor['username_snapshot']) {
        $reason = 'username_changed';
    }
    if ($reason !== '') {
        ai_api_actor_disable($actor, $reason);
        try {
            \App\User::audit(null, 'api.actor.removed', 'user', (int) $user['id']);
        } catch (\Throwable $e) {
            // 忽略审计写入失败
        }
        $map = [
            'username_changed' => ['actor_renamed', '演员用户名已变更，已自动移出白名单并吊销其全部令牌。请到后台重新加入白名单后生成新令牌。'],
            'role_changed' => ['actor_role_changed', '演员账号角色已变更（不再是正式会员），已自动移出白名单并吊销其全部令牌。'],
            'status_changed' => ['actor_disabled', '演员账号状态已不是正常状态，已自动移出白名单并吊销其全部令牌。'],
        ];
        [$code, $msg] = $map[$reason];
        return ['ok' => false, 'status' => 401, 'code' => $code, 'message' => $msg];
    }
    return ['ok' => true, 'kind' => 'actor', 'actor' => $actor];
}
