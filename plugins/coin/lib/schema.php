<?php

declare(strict_types=1);

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

use Core\DB;
use Core\Icon;
use Core\Perm;
use Core\Schema;
use Core\Util;



/* ------------------------------------------------------------------ 表结构 */

/** 插件自建表：独立前缀，不碰核心表，停用插件不影响站内其它数据 */
function coin_ddl(): array
{
    $isMysql = DB::driver() === 'mysql';
    $id = $isMysql ? 'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $int = $isMysql ? 'INT NOT NULL' : 'INTEGER NOT NULL';
    $intN = $isMysql ? 'INT DEFAULT NULL' : 'INTEGER DEFAULT NULL';
    $str = 'VARCHAR(32) NOT NULL';
    $strN = 'VARCHAR(32) DEFAULT NULL';
    $ts = $isMysql ? 'DATETIME NOT NULL' : 'TEXT NOT NULL';
    $tsN = $isMysql ? 'DATETIME DEFAULT NULL' : 'TEXT DEFAULT NULL';
    $engine = $isMysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';

    $T = static fn (string $n): string => DB::table($n);

    return [
        // 钱包：一人一行
        "CREATE TABLE IF NOT EXISTS {$T('coin_wallet')} (
            user_id {$int} PRIMARY KEY,
            balance {$int} DEFAULT 0,
            total_in {$int} DEFAULT 0,
            total_out {$int} DEFAULT 0,
            updated_at {$ts}
        ){$engine}",

        // 流水：只增不删，任何余额变动都留痕
        "CREATE TABLE IF NOT EXISTS {$T('coin_tx')} (
            id {$id},
            user_id {$int},
            amount {$int},
            balance_after {$int},
            type {$str},
            ref_type {$strN},
            ref_id {$intN},
            note {$strN},
            created_at {$ts}
        ){$engine}",

        // 付费内容：一条帖子最多一段，价格发布后不可改
        "CREATE TABLE IF NOT EXISTS {$T('coin_paywall')} (
            post_id {$int} PRIMARY KEY,
            price {$int},
            created_at {$ts}
        ){$engine}",

        // 购买记录：UNIQUE(post_id,user_id) 是防重复扣费的最后一道闸
        "CREATE TABLE IF NOT EXISTS {$T('coin_purchase')} (
            id {$id},
            post_id {$int},
            user_id {$int},
            amount {$int},
            created_at {$ts}
        ){$engine}",

        // 悬赏：一个主题一条，钱在创建时就冻结
        "CREATE TABLE IF NOT EXISTS {$T('coin_bounty')} (
            thread_id {$int} PRIMARY KEY,
            user_id {$int},
            amount {$int},
            status {$str},
            winner_post_id {$intN},
            settled_at {$tsN},
            created_at {$ts}
        ){$engine}",

    ];
}



function coin_indexes(): array
{
    return [
        ['coin_tx', 'ix_coin_tx_user', false, ['user_id', 'id']],
        ['coin_tx', 'ix_coin_tx_type', false, ['type', 'created_at']],
        ['coin_purchase', 'uq_coin_purchase', true, ['post_id', 'user_id']],
        ['coin_bounty', 'ix_coin_bounty_status', false, ['status']],
    ];
}



/** 建表 + 建索引；已是最新结构就直接返回（每请求只多一次 settings 查询） */
function coin_install(): void
{
    $from = (int) Schema::setting('coin.schema', '0');
    if ($from >= (int) COIN_SCHEMA) {
        return;
    }

    foreach (coin_ddl() as $sql) {
        DB::pdo()->exec($sql);
    }

    // 注意：索引名走 DB::t()（只带前缀、不带反引号），外层再包反引号。
    // DB::table() 已经带反引号，套进来会变成 ``name`` 直接语法错误。
    $isMysql = DB::driver() === 'mysql';
    foreach (coin_indexes() as [$table, $name, $unique, $cols]) {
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
            // 索引建不上不该让站点白屏（例如历史脏数据导致唯一索引冲突），记下来继续
            error_log('[NucTalk plugin coin] index ' . $name . ' failed: ' . $e->getMessage());
        }
    }

    // 结构 2：站点本身没有签到，插件也不该自带一套。老站升上来时把遗留表清掉。
    if ($from < 2) {
        try {
            DB::pdo()->exec('DROP TABLE IF EXISTS ' . DB::table('coin_checkin'));
        } catch (\Throwable $e) {
            error_log('[NucTalk plugin coin] drop coin_checkin failed: ' . $e->getMessage());
        }
    }

    Schema::saveSetting('coin.schema', COIN_SCHEMA);
}
