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
