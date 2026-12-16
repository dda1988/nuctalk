<?php
/**
 * AI 发帖接口：数据层与请求处理。
 *
 * 为什么做成插件而不是进核心
 *   整个接口都是「写」路径 —— 发主题、回帖、传图。核心与插件的分工是
 *   「核心管读、插件管写」（图床那次定下的），写路径放插件不会出问题：
 *   插件停用后 api.* 落回核心的 default 分支直接 404，接口即关，不留半开着的门。
 *
 * 为什么只收 PUT
 *   核心入口的 Util::checkCsrf() 对所有 POST 强制校验表单令牌，而它跑在
 *   Plugin::boot() 之前（见 index.php 的执行顺序），插件没有任何机会插手。
 *   但 HTML 表单只能发 GET/POST，第三方页面伪造不出 PUT —— CSRF 的前提本来
 *   就不成立。所以用 PUT 不是「绕过安全检查」，是本来就该这么设计；
 *   也正因为如此，这个插件可以做到核心零改动（除了 Attachment::upload 那个可选参数）。
 *
 * 安全边界（改代码前先看）
 *   1. 令牌只存 sha256，明文只在生成那一刻显示一次，之后任何地方都取不回来。
 *   2. 权限完全跟随绑定的账号：Perm::can() 判不过就 403，不另造一套权限体系。
 *   3. 令牌可限定版块、可设有效期、可随时吊销；每令牌每小时 120 次。
 *   4. 接口发出的帖子跟网页发帖走同一条链路：敏感词、长度、待审、计数、
 *      归档钩子全部继承，没有第二条写库路径。
 *   5. 参数按「宁可报错也不猜」处理：id 只认 int 或纯数字字符串，附件 id 必须
 *      是自己的且没挂过，多一个少一个都点名报错（以前是静默截断/丢弃）。
 *   6. 写接口支持 Idempotency-Key：网络超时重试不会把一条帖发成两条。
 *   7. 身份闸门（1.2.3 起）：后台只允许创始人操作；令牌只能授权给创始人本人
 *      或「演员」（插件创建的正式会员，进白名单后才能拿令牌）。演员改了用户名、
 *      角色变了或被删，会在下次核对时自动移出白名单并吊销其全部令牌。
 *      改了这里的规则，记得同时看后台 admin.php 的兜底判断。
 *
 * @package NucTalk\Plugin\AiApi
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\DB;
use Core\Perm;
use Core\Schema;
use Core\Throttle;
use Core\Util;

/** 插件自身结构版本：改 ai_api_ddl / ai_api_indexes 时 +1 */
const AI_API_SCHEMA = '3';

/** 令牌前缀。带前缀是为了让站长一眼能认出「这是接口令牌」，也便于日志里 grep 与密钥扫描规则识别 */
const AI_API_PREFIX = 'nt_';

/** 每令牌每小时调用上限 */
const AI_API_PER_HOUR = 120;

/** 一帖最多挂几个附件（与 Forum::createThread 内部切片保持一致） */
const AI_API_MAX_ATTACH = 20;

/** 一帖最多几个标签（与 Feature::syncTags 的 array_slice(..., 0, 5) 保持一致） */
const AI_API_MAX_TAGS = 5;

/** 单个标签最多多少字（与 Feature::syncTags 的 mb_substr(..., 0, 32) 保持一致） */
const AI_API_MAX_TAG_LEN = 32;

/* ------------------------------------------------------------------ 表结构 */

/** 插件自建表：独立前缀，不碰核心表 */
function ai_api_ddl(): array
{
    $isMysql = DB::driver() === 'mysql';
    $id = $isMysql ? 'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $int = $isMysql ? 'INT NOT NULL' : 'INTEGER NOT NULL';
    $ts = $isMysql ? 'DATETIME NOT NULL' : 'TEXT NOT NULL';
    $tsN = $isMysql ? 'DATETIME DEFAULT NULL' : 'TEXT DEFAULT NULL';
    $engine = $isMysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';

    $T = static fn (string $n): string => DB::table($n);

    return [
        // 令牌表。token_hash 是 sha256 十六进制（64 位），明文永不入库。
        // forum_id = 0 表示不限版块；>0 表示这个令牌只能往那一个版块发。
        "CREATE TABLE IF NOT EXISTS {$T('api_tokens')} (
            id {$id},
            user_id {$int},
            name VARCHAR(64) DEFAULT NULL,
            token_hash CHAR(64) NOT NULL,
            token_hint VARCHAR(16) DEFAULT NULL,
            forum_id {$int} DEFAULT 0,
            expires_at {$tsN},
            last_used_at {$tsN},
            last_ip VARCHAR(64) DEFAULT NULL,
            created_at {$ts},
            revoked_at {$tsN}
        ){$engine}",
        // 幂等表：同一个 Idempotency-Key 重放时直接返回第一次的响应，
        // 避免 AI 客户端超时重试导致重复发帖（一条帖变两条）。
        // 只留 24 小时，写入时顺手清过期行。
        "CREATE TABLE IF NOT EXISTS {$T('api_idempotency')} (
            id {$id},
            user_id {$int},
            endpoint VARCHAR(32) NOT NULL,
            key_hash CHAR(64) NOT NULL,
            response TEXT NOT NULL,
            created_at {$ts}
        ){$engine}",
        // 演员表：插件里「新增演员」建出来的真实用户（正式会员）在这里留一条记录。
        // 只有本表的记录（且 whitelisted=1）能进白名单；普通用户不能手工加进来。
        // username_snapshot 用于核对改名：当前用户名与它不一致即视为身份变更，
        // 自动移出白名单并吊销该演员全部令牌（见 ai_api_reconcile_actors）。
        "CREATE TABLE IF NOT EXISTS {$T('api_actors')} (
            id {$id},
            user_id {$int},
            username_snapshot VARCHAR(32) NOT NULL,
            whitelisted {$int} DEFAULT 1,
            removed_reason VARCHAR(32) DEFAULT NULL,
            removed_at {$tsN},
            created_by {$int} DEFAULT 0,
            created_at {$ts},
            updated_at {$ts}
        ){$engine}",
    ];
}

function ai_api_indexes(): array
{
    return [
        ['api_tokens', 'uq_api_tokens_hash', true, ['token_hash']],
        ['api_tokens', 'ix_api_tokens_user', false, ['user_id']],
        ['api_idempotency', 'uq_api_idem', true, ['user_id', 'endpoint', 'key_hash']],
        ['api_idempotency', 'ix_api_idem_time', false, ['created_at']],
        ['api_actors', 'uq_api_actors_user', true, ['user_id']],
        ['api_actors', 'ix_api_actors_whitelisted', false, ['whitelisted']],
    ];
}

/** 建表 + 建索引；已是最新结构就直接返回（每请求只多一次 settings 查询） */
function ai_api_install(): void
{
    $from = (int) Schema::setting('ai_api.schema', '0');
    if ($from >= (int) AI_API_SCHEMA) {
        return;
    }

    foreach (ai_api_ddl() as $sql) {
        DB::pdo()->exec($sql);
    }

    // 索引名走 DB::t()（只带前缀、不带反引号），外层再包反引号：
    // DB::table() 已经带引号，套进来会变成 ``name`` 直接语法错误。
    $isMysql = DB::driver() === 'mysql';
    foreach (ai_api_indexes() as [$table, $name, $unique, $cols]) {
        $t = DB::t($table);
        $n = DB::t($name);
        $list = implode(',', $cols);
        try {
            if ($isMysql) {
                $exists = DB::scalar(
                    'SELECT COUNT(*) FROM information_schema.statistics
                     WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
                    [$t, $n]
                );
                if ($exists) continue;
                DB::pdo()->exec(sprintf('CREATE %s INDEX `%s` ON `%s` (%s)', $unique ? 'UNIQUE' : '', $n, $t, $list));
            } else {
                DB::pdo()->exec(sprintf('CREATE %s INDEX IF NOT EXISTS `%s` ON `%s` (%s)', $unique ? 'UNIQUE' : '', $n, $t, $list));
            }
        } catch (\Throwable $e) {
            // 索引建不上不该让接口白屏，记下来继续（表本身已经可用）
            error_log('[NucTalk plugin ai_api] index ' . $name . ' failed: ' . $e->getMessage());
        }
    }

    Schema::saveSetting('ai_api.schema', AI_API_SCHEMA);
}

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
    $base = rtrim(Util::url(''), '/');
    if ($base === '' || $base[0] === '/') {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $scheme = (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $base = $scheme . '://' . $host . $base;
    }
    return rtrim($base, '/');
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

/* ------------------------------------------------------------------ 请求 */

/**
 * 严格取整数。
 *
 * 为什么不用 `(int)`：PHP 的强制转换什么都吃 —— `"2abc"` → 2、`2.9` → 2、
 * `true` → 1、`[5]` → 1。调用方把 id 写成浮点或布尔时，接口会「成功」发到
 * 一个它没指定的地方，这种静默纠正比报错难查得多。
 * 只认两种：真的是 int，或者是纯数字字符串（很多客户端从命令行拼接参数，
 * 会带上引号，这属于正常用法）。
 */
function ai_api_int(mixed $v): ?int
{
    if (is_int($v)) {
        return $v;
    }
    if (is_string($v) && preg_match('/^[0-9]{1,19}$/', $v) === 1) {
        return (int) $v;
    }
    return null;
}

/** Content-Type 主类型（去掉 charset 等参数，转小写） */
function ai_api_ctype(): string
{
    $raw = (string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '');
    return strtolower(trim(explode(';', $raw)[0]));
}

/** 读 PUT 的 JSON body（POST 到不了这里，见文件头说明） */
function ai_api_body(): array
{
    $raw = (string) file_get_contents('php://input');
    if (trim($raw) === '') {
        return [];
    }
    // 只收 JSON。以前不校验：客户端用表单编码发一段 JSON 也能过，
    // 真出错时报的是「JSON 解析失败」，看起来像内容问题，其实是头写错了。
    $ct = ai_api_ctype();
    if ($ct === '' || preg_match('#^(application/json|text/json|application/[a-z0-9.\-]+\+json)$#', $ct) !== 1) {
        ai_api_fail(
            'unsupported_media_type',
            '请求体必须是 JSON：请设置 Content-Type: application/json'
            . '（当前：' . ($ct === '' ? '未提供' : $ct) . '）',
            415
        );
    }
    $data = json_decode($raw, true);
    if (! is_array($data)) {
        // 不回显原文：调用方如果传的是 GBK 编码的中文，截断后的片段本身就不是
        // 合法 UTF-8，塞进错误消息里会让整个响应变成空体（踩过一次）
        ai_api_fail(
            'bad_json',
            '请求体不是合法 JSON（' . json_last_error_msg() . '，收到 ' . strlen($raw) . ' 字节）。'
            . '本接口要求 Content-Type: application/json，body 是 UTF-8 编码的 JSON 对象。',
            400
        );
    }
    return $data;
}

/**
 * 收集本次提交要挂到帖子上的附件 id。
 *
 * 这里刻意「一个都不放过」：以前是 array_slice 截断到 20 个、查不到的自认丢弃，
 * 结果是调用方少挂了几张图、或者把别人的 id 混进来，接口照样回 200 ok。
 * 现在改为：超出上限、类型不对、id 不是自己的、已经挂过 —— 一律 422 点名。
 */
function ai_api_attachments(array $in, int $uid): array
{
    if (! array_key_exists('attachment_ids', $in) || $in['attachment_ids'] === null) {
        return [];
    }
    $raw = $in['attachment_ids'];
    if (! is_array($raw)) {
        ai_api_fail('invalid_type', 'attachment_ids 必须是附件 id 的数组，比如 [12,13]', 400);
    }
    if (count($raw) > AI_API_MAX_ATTACH) {
        ai_api_fail(
            'too_many_attachments',
            '一帖最多挂 ' . AI_API_MAX_ATTACH . ' 个附件，收到 ' . count($raw) . ' 个。'
            . '多了的请合并成一张图，或者分几楼发。',
            422
        );
    }

    $ids = [];
    foreach ($raw as $i => $x) {
        $id = ai_api_int($x);
        if ($id === null || $id <= 0) {
            ai_api_fail('invalid_type', 'attachment_ids[' . $i . '] 不是正整数（收到 ' . gettype($x) . '）', 400);
        }
        $ids[$id] = true;
    }
    $ids = array_keys($ids);
    if (! $ids) {
        return [];
    }

    // 一次查完再分类，别对每个 id 各发一条 SQL
    $rows = DB::all(
        'SELECT id, user_id, post_id FROM ' . DB::table('attachments') . '
         WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
        $ids
    );
    $have = [];
    foreach ($rows as $r) {
        $have[(int) $r['id']] = $r;
    }

    $missing = [];
    $foreign = [];
    $used = [];
    foreach ($ids as $id) {
        if (! isset($have[$id])) {
            $missing[] = $id;
        } elseif ((int) $have[$id]['user_id'] !== $uid) {
            // 别人的附件挂到自己楼上，等于把别人的图据为己有
            $foreign[] = $id;
        } elseif ((int) ($have[$id]['post_id'] ?? 0) > 0) {
            $used[] = $id;
        }
    }
    if ($missing || $foreign || $used) {
        $why = [];
        if ($missing) {
            $why[] = 'id 不存在：' . implode(',', $missing);
        }
        if ($foreign) {
            $why[] = '不是当前账号上传的：' . implode(',', $foreign);
        }
        if ($used) {
            $why[] = '已经挂到别的楼层：' . implode(',', $used);
        }
        ai_api_fail(
            'attachment_invalid',
            '有附件不能用（' . implode('；', $why) . '）。'
            . '先用 api.upload 上传，再把返回的 id 放进 attachment_ids。',
            422,
            ['error_details' => ['missing' => $missing, 'foreign' => $foreign, 'used' => $used]]
        );
    }
    return $ids;
}

/**
 * 收集本次提交要挂的标签（发主题时用；回帖没有标签）。
 *
 * 两种写法都收，和网页发帖及主流 AI 客户端的习惯对齐：
 *   - 字符串数组：["经验分享", "安装"]（推荐，工具 schema 直接生成）
 *   - 逗号/空白分隔的字符串："经验分享, 安装"（和网页发帖框一致，中文逗号也认）
 *
 * 上限与网页发帖一致（最多 5 个、每个最多 32 字），但网页那边是静默截断，
 * 接口「宁可报错也不猜」：类型不对 400，超量/超长一律 422 点名，不悄悄丢掉。
 * 标签名里的逗号和空白按网页同样的规则拆开（标签名本身就不允许含这些字符）。
 */
function ai_api_tags(mixed $raw): array
{
    if ($raw === null) {
        return [];
    }
    if (is_string($raw)) {
        $raw = [$raw];
    }
    if (! is_array($raw)) {
        ai_api_fail(
            'invalid_type',
            'tags 必须是字符串数组（如 ["经验分享","安装"]）或逗号分隔的字符串',
            400
        );
    }

    $parts = [];
    foreach ($raw as $i => $x) {
        if (! is_string($x)) {
            ai_api_fail(
                'invalid_type',
                'tags[' . $i . '] 必须是字符串（收到 ' . gettype($x) . '），不要传数字或数组',
                400
            );
        }
        foreach (preg_split('/[,，\s]+/u', $x, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $p) {
            $parts[] = $p;
        }
    }

    $names = [];
    foreach ($parts as $name) {
        $name = trim($name);
        if ($name === '') {
            continue;
        }
        if (mb_strlen($name) > AI_API_MAX_TAG_LEN) {
            ai_api_fail(
                'tag_too_long',
                '标签「' . mb_substr($name, 0, 12) . '…」超过 ' . AI_API_MAX_TAG_LEN . ' 个字，请缩短',
                422
            );
        }
        $names[$name] = true;
    }

    $out = array_keys($names);
    if (count($out) > AI_API_MAX_TAGS) {
        ai_api_fail(
            'too_many_tags',
            '一帖最多 ' . AI_API_MAX_TAGS . ' 个标签，收到 ' . count($out) . ' 个：' . implode('、', $out) . '。'
            . '请只留最相关的几个。',
            422
        );
    }
    return $out;
}

/** 站内已有的热门标签：给 AI 当参考词表，尽量复用站里叫法统一的标签 */
function ai_api_popular_tags(int $limit = 20): array
{
    try {
        $rows = DB::all(
            'SELECT name, use_count FROM ' . DB::table('tags') . '
             WHERE use_count > 0 ORDER BY use_count DESC, id ASC LIMIT ' . max(1, min(50, $limit))
        );
    } catch (\Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($rows as $r) {
        $out[] = ['name' => (string) $r['name'], 'use_count' => (int) $r['use_count']];
    }
    return $out;
}

/* ------------------------------------------------------------------ 幂等 */
//
// 为什么只做「重放第一次结果」而不做内容比对：AI 客户端重试时往往会把内容
// 重新生成一遍（时间戳、措辞都会变），比对内容只会让它一直 409。业界的做法
// 也是同一个 key 直接回第一次的结果（Stripe 的做法），调用方看到 replayed=true
// 就知道「这帖已经在库了，别再发」。

/** 读 Idempotency-Key（只认请求头，格式不合直接 400） */
function ai_api_idem_key(): string
{
    $k = trim((string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
    if ($k === '') {
        return '';
    }
    if (strlen($k) < 8 || strlen($k) > 128) {
        ai_api_fail('bad_request', 'Idempotency-Key 需 8–128 个字符（建议用 UUID 或随机串）', 400);
    }
    return $k;
}

/** 命中过就返回第一次的 data（没有则 null） */
function ai_api_idem_lookup(string $key, int $uid, string $route): ?array
{
    if ($key === '') {
        return null;
    }
    ai_api_install();
    try {
        $row = DB::one(
            'SELECT response FROM ' . DB::table('api_idempotency') . '
             WHERE user_id = ? AND endpoint = ? AND key_hash = ? LIMIT 1',
            [$uid, $route, hash('sha256', $key)]
        );
    } catch (\Throwable $e) {
        return null;
    }
    if (! $row) {
        return null;
    }
    $data = json_decode((string) $row['response'], true);
    return is_array($data) ? $data : null;
}

/** 存第一次的结果；重复插入（并发重试）时唯一索引会挡住，忽略即可 */
function ai_api_idem_store(string $key, int $uid, string $route, array $payload): void
{
    if ($key === '') {
        return;
    }
    try {
        DB::run(
            'INSERT INTO ' . DB::table('api_idempotency') . ' (user_id, endpoint, key_hash, response, created_at)
             VALUES (?, ?, ?, ?, ?)',
            [
                $uid, $route, hash('sha256', $key),
                (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                gmdate('Y-m-d H:i:s'),
            ]
        );
        // 只留 24 小时：键的重放窗口不需要更长，留着只会越积越多
        DB::run(
            'DELETE FROM ' . DB::table('api_idempotency') . ' WHERE created_at < ?',
            [gmdate('Y-m-d H:i:s', time() - 86400)]
        );
    } catch (\Throwable $e) {
        // 存不上不影响本次结果，只是这次没法被重放
        error_log('[NucTalk plugin ai_api] idempotency store failed: ' . $e->getMessage());
    }
}

/* ------------------------------------------------------------------ 端点 */

function ai_api_handle(string $route): void
{
    // 只认 PUT / GET。
    // POST 根本到不了这里 —— 核心的 checkCsrf() 在 Plugin::boot() 之前就把它挡回去了，
    // 客户端收到的是 419 加一句中文提示。所以这里显式告诉对方「改成 PUT」，
    // 否则排查的人只会以为是权限问题。
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (! in_array($method, ['PUT', 'GET'], true)) {
        header('Allow: PUT, GET');
        ai_api_fail('method_not_allowed', '本接口只接受 PUT 请求（GET 也能用于只读接口）。POST 会被论坛的 CSRF 校验拦截，请把请求方法改成 PUT。', 405);
    }

    $auth = ai_api_auth();
    $token = $auth['token'];
    $user = $auth['user'];

    // 幂等：同一个 key 重放时直接回第一次的结果，绝不再写一遍库。
    // 只对「写」接口生效 —— 读接口重放没有任何副作用，不需要拦。
    $idem = ai_api_idem_key();
    if ($idem !== '' && in_array($route, ['api.thread.create', 'api.post.reply'], true)) {
        $hit = ai_api_idem_lookup($idem, (int) $user['id'], $route);
        if ($hit !== null) {
            ai_api_json([
                'ok' => true,
                'data' => $hit,
                'replayed' => true,
                'note' => '这个 Idempotency-Key 已经用过，返回的是第一次的结果，没有重复发帖。',
            ]);
        }
    }

    switch ($route) {
        case 'api.me':
            ai_api_route_me($token, $user);
            break;
        case 'api.forums':
            ai_api_route_forums($token, $user);
            break;
        case 'api.thread.create':
            ai_api_route_create($token, $user, $idem);
            break;
        case 'api.post.reply':
            ai_api_route_reply($token, $user, $idem);
            break;
        case 'api.upload':
            ai_api_route_upload($token, $user);
            break;
        default:
            ai_api_fail('unknown_endpoint', '没有这个接口：' . $route, 404);
    }
}

/** 可用版块：令牌限定 + 账号确实有发主题权限 */
function ai_api_forums(array $token, array $user): array
{
    $rows = DB::all(
        'SELECT id, name, parent_id FROM ' . DB::table('forums') . '
         WHERE type = ? AND status = ? ORDER BY position, id',
        ['forum', 'open']
    );
    $limit = (int) $token['forum_id'];
    $out = [];
    foreach ($rows as $f) {
        $fid = (int) $f['id'];
        if ($limit > 0 && $fid !== $limit) {
            continue;
        }
        if (! Perm::can($user, 'thread.create', $fid)) {
            continue;
        }
        $out[] = ['id' => $fid, 'name' => (string) $f['name']];
    }
    return $out;
}

function ai_api_route_me(array $token, array $user): never
{
    ai_api_ok([
        'user' => [
            'id' => (int) $user['id'],
            'username' => (string) $user['username'],
            'role' => (string) $user['role'],
        ],
        'token' => [
            'name' => (string) ($token['name'] ?? ''),
            'restricted_forum_id' => (int) $token['forum_id'],
            'expires_at' => $token['expires_at'] ?: null,
            'last_used_at' => $token['last_used_at'] ?: null,
        ],
        'forums' => ai_api_forums($token, $user),
        // 站内已有的热门标签：写 tags 时优先从这里挑，避免站里叫「安装」、AI 却写成「安装教程」
        'popular_tags' => ai_api_popular_tags(),
        'limits' => [
            'calls_per_hour' => AI_API_PER_HOUR,
            'attachments_per_post' => AI_API_MAX_ATTACH,
            'tags_per_thread' => AI_API_MAX_TAGS,
            'tag_max_length' => AI_API_MAX_TAG_LEN,
            'upload_max_mb' => round(\App\Attachment::maxBytes() / 1048576, 1),
            // 重试保护：写接口带上这个头，同一个 key 再来一次只会拿回第一次的结果
            'idempotency_header' => 'Idempotency-Key（8–128 字符，24 小时内有效，仅 api.thread.create / api.post.reply）',
        ],
        'endpoints' => [
            'api.me' => 'PUT / GET，校验令牌并返回身份、可用版块与站内热门标签',
            'api.forums' => 'PUT / GET，只返回版块列表',
            'api.thread.create' => 'PUT {forum_id, title, content, tags?, attachment_ids?}，tags 为字符串数组；可带 Idempotency-Key',
            'api.post.reply' => 'PUT {thread_id, content, attachment_ids?}，可带 Idempotency-Key',
            'api.upload' => 'PUT {name, data}，data 为文件内容的 base64，返回绝对 url 与 markdown',
        ],
    ]);
}

function ai_api_route_forums(array $token, array $user): never
{
    ai_api_ok(['forums' => ai_api_forums($token, $user)]);
}

function ai_api_route_create(array $token, array $user, string $idem = ''): never
{
    $in = ai_api_body();

    $forumId = ai_api_int($in['forum_id'] ?? null);
    if ($forumId === null || $forumId <= 0) {
        ai_api_fail('bad_request', '缺少 forum_id，或者它不是整数。先调 api.forums 拿到可用版块的 id。', 400);
    }
    // 版块存在性与开关状态要在调 createThread 之前判，否则它内部抛的
    // 「版块不存在」「该版块已关闭发帖」会被下面的 catch 统一归到
    // content_rejected（422），调用方会以为是自己内容不合规，白改半天正文。
    $forum = \App\Forum::forum($forumId);
    if (! $forum || (string) ($forum['type'] ?? '') !== 'forum') {
        ai_api_fail('forum_not_found', '版块不存在：' . $forumId . '。调 api.forums 看可用版块。', 404);
    }
    if ((string) ($forum['status'] ?? '') !== 'open') {
        ai_api_fail('forum_closed', '版块「' . (string) $forum['name'] . '」已关闭发帖', 409);
    }
    $limit = (int) $token['forum_id'];
    if ($limit > 0 && $forumId !== $limit) {
        ai_api_fail('forum_forbidden', '这个令牌只能发到版块 ' . $limit . '，不能发到 ' . $forumId, 403);
    }
    // 必须在调 createThread 之前自查：
    // 它内部走 Perm::require()，而 Perm::require 失败时是 Util::abort() ——
    // 直接输出一整页 HTML 404 并 exit。AI 收到网页只会说「返回的不是 JSON」。
    if (! Perm::can($user, 'thread.create', $forumId)) {
        ai_api_fail('forum_forbidden', '当前账号没有在版块 ' . $forumId . ' 发主题的权限', 403);
    }

    $aids = ai_api_attachments($in, (int) $user['id']);
    // 标签在发帖前先校验完：类型/数量/长度不合规直接 422，不要等主题建好了再发现
    $tagNames = ai_api_tags($in['tags'] ?? null);

    try {
        $threadId = \App\Forum::createThread([
            'forum_id' => $forumId,
            'title' => (string) ($in['title'] ?? ''),
            'content' => (string) ($in['content'] ?? ''),
            // createThread 只认逗号分隔的字符串（网页发帖框同款），这里拼回去；
            // 标签名本身不允许含逗号/空白，syncTags 的拆分规则与 ai_api_tags 完全一致
            'tags' => implode(',', $tagNames),
            'attachment_ids' => $aids,
        ], $user);
    } catch (\InvalidArgumentException $e) {
        // 标题长度、正文长度、敏感词、版块已关闭……都是这一类，属于「内容不合规」
        ai_api_fail('content_rejected', $e->getMessage(), 422);
    } catch (\Throwable $e) {
        error_log('[NucTalk plugin ai_api] thread.create failed: ' . $e->getMessage());
        ai_api_fail('internal', '发帖失败：' . $e->getMessage(), 500);
    }

    $thread = DB::one(
        'SELECT id, title, status, created_at FROM ' . DB::table('threads') . ' WHERE id = ?',
        [$threadId]
    ) ?: [];
    $first = DB::one(
        'SELECT id FROM ' . DB::table('posts') . ' WHERE thread_id = ? ORDER BY id LIMIT 1',
        [$threadId]
    ) ?: [];

    // 核心的 createThread() 已经写了一条 thread.create 审计；
    // 这条 api.thread.create 是为了能反查「哪些帖是通过接口发的」，两条语义不同
    \App\User::audit((int) $user['id'], 'api.thread.create', 'thread', (int) $threadId);

    $payload = [
        'id' => (int) $threadId,
        'post_id' => (int) ($first['id'] ?? 0),
        'title' => (string) ($thread['title'] ?? ''),
        // published / pending：站点开了「本版审核」或内容命中敏感词时会是 pending，
        // 这时候帖子上只有作者和管理员能看到，别让 AI 以为发出去了公众就能看到
        'status' => (string) ($thread['status'] ?? ''),
        'visible_to_public' => (string) ($thread['status'] ?? '') === 'published',
        'url' => ai_api_base() . '/index.php?r=thread.view&id=' . (int) $threadId,
        'tags' => $tagNames,
        'attachments' => $aids,
    ];
    ai_api_idem_store($idem, (int) $user['id'], 'api.thread.create', $payload);
    ai_api_ok($payload);
}

function ai_api_route_reply(array $token, array $user, string $idem = ''): never
{
    $in = ai_api_body();

    $threadId = ai_api_int($in['thread_id'] ?? null);
    if ($threadId === null || $threadId <= 0) {
        ai_api_fail('bad_request', '缺少 thread_id，或者它不是整数', 400);
    }
    $thread = DB::one(
        'SELECT id, forum_id, status, is_locked, deleted_at FROM ' . DB::table('threads') . ' WHERE id = ?',
        [$threadId]
    );
    if (! $thread || ! empty($thread['deleted_at'])) {
        ai_api_fail('not_found', '主题不存在：' . $threadId, 404);
    }
    $forumId = (int) $thread['forum_id'];
    // 待审/驳回的主题只有作者和管理员能回，能公开回复的只有 published
    if ((string) $thread['status'] !== 'published') {
        ai_api_fail('thread_unavailable', '该主题当前状态是「' . (string) $thread['status'] . '」，还不能回复', 409);
    }
    if (! empty($thread['is_locked'])) {
        ai_api_fail('thread_locked', '该主题已锁定，无法回复', 409);
    }
    $limit = (int) $token['forum_id'];
    if ($limit > 0 && $forumId !== $limit) {
        ai_api_fail('forum_forbidden', '这个令牌只能用于版块 ' . $limit . '，该主题在版块 ' . $forumId, 403);
    }
    if (! Perm::can($user, 'thread.reply', $forumId)) {
        ai_api_fail('forum_forbidden', '当前账号没有回复这个版块的权限', 403);
    }

    $aids = ai_api_attachments($in, (int) $user['id']);

    try {
        $postId = \App\Forum::reply([
            'thread_id' => $threadId,
            'content' => (string) ($in['content'] ?? ''),
            'attachment_ids' => $aids,
        ], $user);
    } catch (\InvalidArgumentException $e) {
        ai_api_fail('content_rejected', $e->getMessage(), 422);
    } catch (\Throwable $e) {
        error_log('[NucTalk plugin ai_api] post.reply failed: ' . $e->getMessage());
        ai_api_fail('internal', '回复失败：' . $e->getMessage(), 500);
    }

    $post = DB::one('SELECT id, floor, status FROM ' . DB::table('posts') . ' WHERE id = ?', [$postId]) ?: [];
    \App\User::audit((int) $user['id'], 'api.post.reply', 'post', (int) $postId);

    $payload = [
        'post_id' => (int) $postId,
        'thread_id' => $threadId,
        'floor' => (int) ($post['floor'] ?? 0),
        'status' => (string) ($post['status'] ?? ''),
        'visible_to_public' => (string) ($post['status'] ?? '') === 'published',
        'url' => ai_api_base() . '/index.php?r=thread.view&id=' . $threadId . '#p' . (int) $postId,
        'attachments' => $aids,
    ];
    ai_api_idem_store($idem, (int) $user['id'], 'api.post.reply', $payload);
    ai_api_ok($payload);
}

/**
 * 传图。
 *
 * 收的是 base64 而不是 multipart —— PUT 请求 PHP 不解析 multipart，$_FILES 永远是空的。
 * 交给 Attachment::upload() 时带 $trustedLocal = true，它会跳过 is_uploaded_file()
 * 改用 realpath 校验，但后面的类型检测、脚本扫描、像素炸弹防护、每日额度、
 * 水印、展示版生成全部照常跑。
 */
function ai_api_route_upload(array $token, array $user): never
{
    $in = ai_api_body();

    $data = (string) ($in['data'] ?? '');
    if ($data === '') {
        ai_api_fail('bad_request', '缺少 data 字段（文件内容的 base64 编码）', 400);
    }
    // 兼容 data:image/png;base64,xxxx 这种整段粘贴
    if (preg_match('#^data:[^;]+;base64,#', $data, $m)) {
        $data = substr($data, strlen($m[0]));
    }
    $data = str_replace([' ', "\n", "\r", "\t"], '', $data);
    $bin = base64_decode($data, true);
    if ($bin === false || $bin === '') {
        ai_api_fail('bad_base64', 'data 不是合法的 base64', 400);
    }

    $max = \App\Attachment::maxBytes();
    if (strlen($bin) > $max) {
        ai_api_fail('too_large', '文件超过 ' . round($max / 1048576, 1) . 'MB 上限', 413);
    }

    $name = trim((string) ($in['name'] ?? ''));
    if ($name === '') {
        $name = 'ai-' . gmdate('Ymd-His') . '.png';
    }
    // 只留文件名：调用方可能传 ../ 或绝对路径，不能让它影响落盘位置
    $name = mb_substr(basename(str_replace('\\', '/', $name)), 0, 120);
    if ($name === '' || $name === '.' || $name === '..') {
        $name = 'ai-upload.png';
    }

    // 临时文件放 data/ 下：和附件目录同盘，rename 才能成功（跨分区会失败）
    $tmp = NUCTALK_DATA . '/ai-api-' . bin2hex(random_bytes(8)) . '.tmp';
    if (@file_put_contents($tmp, $bin) === false) {
        ai_api_fail('io', '服务器无法写入临时文件，请检查 data/ 目录权限', 500);
    }

    try {
        $att = \App\Attachment::upload((int) $user['id'], [
            'tmp_name' => $tmp,
            'name' => $name,
            'size' => strlen($bin),
            'error' => UPLOAD_ERR_OK,
        ], null, true);
    } catch (\InvalidArgumentException $e) {
        @unlink($tmp);
        ai_api_fail('upload_rejected', $e->getMessage(), 422);
    } catch (\Throwable $e) {
        @unlink($tmp);
        error_log('[NucTalk plugin ai_api] upload failed: ' . $e->getMessage());
        ai_api_fail('internal', '上传失败：' . $e->getMessage(), 500);
    }
    // 成功时 upload() 已经把文件搬走了；失败路径上面各自清理过，这里再兜一次
    @unlink($tmp);

    $relative = 'index.php?r=attachment.download&id=' . (int) $att['id'];
    // 绝对地址：AI 常把 markdown 直接塞进正文，相对地址从帖子页读是对的，
    // 但一旦被复制到别处（邮件、另一个站、素材库）就全成了死链。
    $absolute = ai_api_base() . '/' . $relative;
    ai_api_ok([
        'id' => (int) $att['id'],
        'name' => (string) $att['name'],
        'mime' => (string) $att['mime'],
        'size' => strlen($bin),
        'width' => $att['width'],
        'height' => $att['height'],
        // 直接把这段塞进 content 里就能显示；也可以只用 attachment_ids 挂上去
        'markdown' => '![](' . $absolute . ')',
        'url' => $absolute,
        // 站内相对路径保留一份：脚本要拼进 <img src> 时不受域名换绑影响
        'relative_url' => $relative,
    ]);
}
