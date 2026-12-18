<?php
/**
 * 论坛货币：数据层与业务规则。
 *
 * 几条硬规则，改代码前先看这里：
 *   1. 金额一律整数，最小单位 1 币。涉及浮点的地方一次都不要写。
 *   2. 扣钱只走条件更新 `balance = balance - ? WHERE balance >= ?`，看 rowCount，
 *      绝不「先 SELECT 再 UPDATE」——中间有并发窗口。
 *   3. 任何余额变动都必须写一条 coin_tx 流水，带 ref_type / ref_id，事后能对上账。
 *   4. 付费内容的「未购买」分支在服务端就把正文丢掉，不是只藏起来给 CSS 遮。
 *   5. 结算悬赏靠 `UPDATE ... WHERE status='open'` 的受影响行数做幂等，重复点不会重复转账。
 *
 * @package NucTalk\Plugin\Coin
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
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

/** 插件自身结构版本：改动 coin_ddl / coin_indexes 时 +1，老站下次请求会自动补 */
const COIN_SCHEMA = '2';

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

/* ------------------------------------------------------------------ 配置 */

/** 插件配置（带内存缓存，避免一页几十次查 settings 表） */
function coin_cfg(bool $reload = false): array
{
    static $cfg = null;
    if ($cfg !== null && ! $reload) return $cfg;

    $get = static function (string $k, string $def): string {
        try {
            // 用哨兵默认值区分「没这个键」和「值恰好等于默认值」：
            // 老版本后台把键写成了 coin_xxx（下划线），这里要能回退读一次，
            // 否则老站升级上来，站长之前调过的奖励/上限全部失效（回到默认值）。
            $miss = "\x00missing";
            $v = Schema::setting('coin.' . $k, $miss);
            if ($v !== $miss) return $v;
            $legacy = Schema::setting('coin_' . $k, $miss);
            return $legacy !== $miss ? $legacy : $def;
        } catch (\Throwable $e) {
            return $def;
        }
    };

    return $cfg = [
        'name' => $get('name', '金币') ?: '金币',
        'reward_thread' => max(0, (int) $get('reward_thread', '2')),
        'reward_reply' => max(0, (int) $get('reward_reply', '1')),
        'reward_like' => max(0, (int) $get('reward_like', '1')),
        'price_max' => max(1, min(100000, (int) $get('price_max', '500'))),
        'bounty_max' => max(1, min(100000, (int) $get('bounty_max', '1000'))),
        'pay_on' => $get('pay_on', '1') === '1',
        'bounty_on' => $get('bounty_on', '1') === '1',
        // 版块白名单：空数组 = 不限版块。老站升级上来是空，行为与升级前一致。
        'pay_forums' => coin_ids($get('pay_forums', '')),
        'bounty_forums' => coin_ids($get('bounty_forums', '')),
    ];
}

/**
 * 解析「允许使用某功能的版块」设置。
 *
 * 存的是 JSON 数组（`[2,5,7]`），也兼容早期手写的逗号串。
 * 空字符串 = 不限版块 —— 这个默认值很重要：老站升级后没进过后台，
 * 不能因为「一个都没勾」就把付费/悬赏全禁掉。
 *
 * @return int[]
 */
function coin_ids(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') return [];

    $list = json_decode($raw, true);
    if (! is_array($list)) {
        $list = explode(',', $raw);
    }

    $out = [];
    foreach ($list as $v) {
        $id = (int) $v;
        if ($id > 0) $out[$id] = true;
    }
    return array_keys($out);
}

/** 当前版块是否允许使用付费内容（pay）/ 悬赏（bounty） */
function coin_forum_allows(string $kind, int $forumId): bool
{
    $list = coin_cfg()[$kind === 'bounty' ? 'bounty_forums' : 'pay_forums'];
    if (! $list) return true;
    // 上下文里拿不到版块（接口、后台脚本）时不拦；真正的写入路径都会带上
    if ($forumId <= 0) return true;
    return in_array($forumId, $list, true);
}

/** 后台勾选结果 → 存库格式。空 = 不限版块（存空串，而不是 `[]`，兼容老站默认值） */
function coin_forum_json($raw): string
{
    $ids = [];
    foreach ((array) $raw as $v) {
        $id = (int) $v;
        if ($id > 0) $ids[$id] = true;
    }
    $ids = array_keys($ids);
    return $ids ? (string) json_encode($ids) : '';
}

/**
 * 从钩子 payload 里推出所属版块。
 *
 * 三个入口给的字段不一样：发主题有 forum_id，回帖只有 thread_id，
 * 编辑帖子只有 post_id —— 这里统一补齐，插件其它地方不用各写一套。
 */
function coin_payload_forum(array $p): int
{
    $fid = (int) ($p['forum_id'] ?? 0);
    if ($fid > 0) return $fid;

    $tid = (int) ($p['thread_id'] ?? 0);
    if ($tid <= 0) {
        $pid = (int) ($p['post_id'] ?? 0);
        if ($pid > 0) {
            $tid = (int) (DB::scalar('SELECT thread_id FROM ' . DB::table('posts') . ' WHERE id = ?', [$pid]) ?? 0);
        }
    }
    if ($tid <= 0) return 0;

    return (int) (DB::scalar('SELECT forum_id FROM ' . DB::table('threads') . ' WHERE id = ?', [$tid]) ?? 0);
}

function coin_name(): string
{
    return coin_cfg()['name'];
}

/* ------------------------------------------------------------------ 钱包 */

function coin_ensure_wallet(int $uid): void
{
    if ($uid <= 0) return;
    try {
        DB::insertIgnore('coin_wallet', [
            'user_id' => $uid, 'balance' => 0, 'total_in' => 0, 'total_out' => 0,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
    } catch (\Throwable $e) {
        // 并发下另一条请求已插入，忽略
    }
}

function coin_balance(int $uid): int
{
    if ($uid <= 0) return 0;
    try {
        return (int) (DB::scalar('SELECT balance FROM ' . DB::table('coin_wallet') . ' WHERE user_id = ?', [$uid]) ?? 0);
    } catch (\Throwable $e) {
        return 0;
    }
}

/** 写一条流水，必须在事务内调用（保证与余额变动同生共死） */
function coin_write_tx(int $uid, int $amount, int $balanceAfter, string $type, ?string $refType, ?int $refId, ?string $note): void
{
    DB::insert('coin_tx', [
        'user_id' => $uid,
        'amount' => $amount,
        'balance_after' => $balanceAfter,
        'type' => $type,
        'ref_type' => $refType,
        'ref_id' => $refId,
        'note' => $note !== null ? mb_substr($note, 0, 120) : null,
        'created_at' => gmdate('Y-m-d H:i:s'),
    ]);
}

/**
 * 事务包装：外层已经开了事务就直接在里面执行，不再 begin。
 *
 * 这不是洁癖——`Forum::reply()` 是在自己的事务里 fire('post.created') 的，
 * PDO 不支持嵌套事务，内层再 begin 会抛 "There is already an active transaction"，
 * 结果就是回帖奖励、被赞奖励全部静默丢失。
 */
function coin_atomic(callable $fn)
{
    $pdo = DB::pdo();
    if ($pdo->inTransaction()) {
        return $fn();
    }
    return DB::tx($fn);
}

/**
 * 加钱。返回新余额。
 * $amount 必须为正数；扣钱请用 coin_spend()。
 */
function coin_add(int $uid, int $amount, string $type, ?string $refType = null, ?int $refId = null, ?string $note = null): int
{
    $amount = (int) $amount;
    if ($uid <= 0 || $amount <= 0) return coin_balance($uid);

    return coin_atomic(static function () use ($uid, $amount, $type, $refType, $refId, $note): int {
        coin_ensure_wallet($uid);
        DB::run(
            'UPDATE ' . DB::table('coin_wallet') . '
             SET balance = balance + ?, total_in = total_in + ?, updated_at = ?
             WHERE user_id = ?',
            [$amount, $amount, gmdate('Y-m-d H:i:s'), $uid]
        );
        $bal = coin_balance($uid);
        coin_write_tx($uid, $amount, $bal, $type, $refType, $refId, $note);
        return $bal;
    });
}

/**
 * 扣钱。余额不足返回 false（不抛异常、不写流水）。
 * 关键：条件更新 + rowCount，杜绝并发下的负余额。
 */
function coin_spend(int $uid, int $amount, string $type, ?string $refType = null, ?int $refId = null, ?string $note = null): bool
{
    $amount = (int) $amount;
    if ($uid <= 0 || $amount <= 0) return false;

    return coin_atomic(static function () use ($uid, $amount, $type, $refType, $refId, $note): bool {
        coin_ensure_wallet($uid);
        $n = DB::run(
            'UPDATE ' . DB::table('coin_wallet') . '
             SET balance = balance - ?, total_out = total_out + ?, updated_at = ?
             WHERE user_id = ? AND balance >= ?',
            [$amount, $amount, gmdate('Y-m-d H:i:s'), $uid, $amount]
        )->rowCount();

        if ($n === 0) return false;

        $bal = coin_balance($uid);
        coin_write_tx($uid, -$amount, $bal, $type, $refType, $refId, $note);
        return true;
    });
}

/* ------------------------------------------------------------------ 获取途径 */

/** 发主题 / 回复奖励。同一条帖子只奖励一次，靠流水 ref 查重。 */
function coin_reward_post(int $uid, int $postId, string $kind): void
{
    $cfg = coin_cfg();
    $amount = $kind === 'thread' ? $cfg['reward_thread'] : $cfg['reward_reply'];
    if ($amount <= 0 || $uid <= 0 || $postId <= 0) return;

    $dup = (int) DB::scalar(
        'SELECT COUNT(*) FROM ' . DB::table('coin_tx') . ' WHERE user_id = ? AND ref_type = ? AND ref_id = ? AND amount > 0',
        [$uid, 'post', $postId]
    );
    if ($dup > 0) return;

    // 正文太短的回复不给钱，避免「+1」「顶」刷币
    $len = (int) DB::scalar('SELECT LENGTH(content_md) FROM ' . DB::table('posts') . ' WHERE id = ?', [$postId]);
    if ($len < 20) return;

    coin_add($uid, $amount, $kind === 'thread' ? 'thread_reward' : 'reply_reward', 'post', $postId,
        $kind === 'thread' ? '发布主题奖励' : '发布回复奖励');
}

/** 被赞奖励：给作者。核心已保证同一人对同一帖只能赞一次。 */
function coin_reward_like(int $authorId, int $postId): void
{
    $cfg = coin_cfg();
    if ($cfg['reward_like'] <= 0 || $authorId <= 0) return;

    $dup = (int) DB::scalar(
        'SELECT COUNT(*) FROM ' . DB::table('coin_tx') . ' WHERE user_id = ? AND ref_type = ? AND ref_id = ? AND type = ?',
        [$authorId, 'post', $postId, 'like_reward']
    );
    if ($dup > 0) return;

    coin_add($authorId, $cfg['reward_like'], 'like_reward', 'post', $postId, '帖子被赞');
}

/* ------------------------------------------------------------------ 付费内容 */

/**
 * 从正文里读出付费价格：`[pay=15]...[/pay]`。
 * 没写价格、或价格越界，都视为「未定价」，按普通正文处理。
 */
function coin_parse_price(string $md): ?int
{
    if (! preg_match('/\[pay(?:=(\d{1,6}))?\]/i', $md, $m)) return null;
    if (! isset($m[1]) || $m[1] === '') {
        // 只写了 [pay] 没给价：按最低价 1 处理，避免"标了付费却白送"
        return 1;
    }
    $price = (int) $m[1];
    $max = coin_cfg()['price_max'];
    if ($price < 1) return 1;
    return min($price, $max);
}

/** 发帖后同步付费标记（价格发布即固定，之后改正文也不会改价） */
function coin_sync_paywall(int $postId, string $md): void
{
    $price = coin_parse_price($md);
    if ($price === null) return;
    try {
        DB::insertIgnore('coin_paywall', [
            'post_id' => $postId, 'price' => $price, 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    } catch (\Throwable $e) {
        // 已有记录（编辑帖子重复触发），保持原价
    }
}

/** 编辑帖子后同步价格：正文里还有 [pay] 就更新（没有就补建），删掉了就删收费记录 */
function coin_sync_paywall_edit(int $postId, string $md): void
{
    if ($postId <= 0) return;
    $price = coin_parse_price($md);
    try {
        if ($price === null) {
            DB::run('DELETE FROM ' . DB::table('coin_paywall') . ' WHERE post_id = ?', [$postId]);
            return;
        }
        $exists = (int) DB::scalar(
            'SELECT COUNT(*) FROM ' . DB::table('coin_paywall') . ' WHERE post_id = ?', [$postId]
        );
        if ($exists > 0) {
            DB::run('UPDATE ' . DB::table('coin_paywall') . ' SET price = ? WHERE post_id = ?', [$price, $postId]);
        } else {
            DB::insert('coin_paywall', [
                'post_id' => $postId, 'price' => $price, 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }
    } catch (\Throwable $e) {
        error_log('[NucTalk plugin coin] sync paywall on edit failed: ' . $e->getMessage());
    }
}

function coin_price_of(int $postId): ?int
{
    try {
        $v = DB::scalar('SELECT price FROM ' . DB::table('coin_paywall') . ' WHERE post_id = ?', [$postId]);
        return $v === false || $v === null ? null : (int) $v;
    } catch (\Throwable $e) {
        return null;
    }
}

function coin_has_bought(int $postId, int $uid): bool
{
    if ($postId <= 0 || $uid <= 0) return false;
    try {
        return (int) DB::scalar(
            'SELECT COUNT(*) FROM ' . DB::table('coin_purchase') . ' WHERE post_id = ? AND user_id = ?',
            [$postId, $uid]
        ) > 0;
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * 购买付费内容。
 * 顺序很关键：先在事务里插购买记录（唯一索引冲突即视为已购买并整体回滚），再扣款。
 * 这样并发双击也不会扣两次。
 *
 * @return array{ok:bool,msg:string}
 */
function coin_buy(int $postId, array $user): array
{
    $price = coin_price_of($postId);
    if ($price === null) return ['ok' => false, 'msg' => '这条内容不需要购买'];

    $post = DB::one('SELECT id, user_id FROM ' . DB::table('posts') . ' WHERE id = ?', [$postId]);
    if (! $post) return ['ok' => false, 'msg' => '内容不存在'];

    $uid = (int) $user['id'];
    if ((int) $post['user_id'] === $uid) return ['ok' => false, 'msg' => '这是你自己的内容'];
    if (coin_has_bought($postId, $uid)) return ['ok' => false, 'msg' => '你已经购买过了'];

    try {
        coin_atomic(static function () use ($postId, $uid, $price): void {
            DB::insert('coin_purchase', [
                'post_id' => $postId, 'user_id' => $uid, 'amount' => $price,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            if (! coin_spend($uid, $price, 'purchase', 'post', $postId, '购买付费内容')) {
                // 抛异常让整个事务回滚，购买记录也不会留下
                throw new \RuntimeException('余额不足');
            }
        });
    } catch (\Throwable $e) {
        if ($e instanceof \RuntimeException && $e->getMessage() === '余额不足') {
            return ['ok' => false, 'msg' => '余额不足，还差 ' . max(0, $price - coin_balance($uid)) . ' ' . coin_name()];
        }
        // 唯一索引冲突：另一个请求刚买过
        if (coin_has_bought($postId, $uid)) return ['ok' => false, 'msg' => '你已经购买过了'];
        error_log('[coin] buy failed: ' . $e->getMessage());
        return ['ok' => false, 'msg' => '购买失败，请稍后重试'];
    }

    return ['ok' => true, 'msg' => '已解锁'];
}

/**
 * 正文渲染：处理 [pay] 段。
 * 未购买分支**不输出原文**，这是防止「查看源码白嫖」的关键。
 */
function coin_render_body(string $html, array $post, ?array $viewer): string
{
    if (! coin_cfg()['pay_on'] || ! str_contains($html, '[pay')) return $html;

    $postId = (int) ($post['id'] ?? 0);
    $price = coin_price_of($postId);
    if ($price === null) return $html;

    $uid = (int) ($viewer['id'] ?? 0);
    $isAuthor = $uid > 0 && $uid === (int) ($post['user_id'] ?? 0);
    $isAdmin = $viewer !== null && Perm::can($viewer, 'admin.content');
    $unlocked = $isAuthor || $isAdmin || coin_has_bought($postId, $uid);

    $gate = coin_gate_html($postId, $price, $viewer, $post);
    $open = static fn (string $inner): string => '<div class="pay-body">' . $inner . '</div>';

    // 情况一：付费段里有多行（Markdown 会把它拆成好几个块）。
    // 渲染结果长这样：<p>[pay=10]</p><p>第一行</p><ul>…</ul><p>[/pay]</p>
    // 必须单独先处理——如果直接套用下面那条「单段」正则，捕获组会把中间的
    // </p><p> 一起吃进来，包进 div 后就成了 <div class="pay-body"></p>…<p></div>，
    // 标签错配、后续段落全被吞进卡片里。
    $html = preg_replace_callback(
        '/<p>\s*\[pay(?:=\d{1,6})?\]\s*<\/p>([\s\S]*?)<p>\s*\[\/pay\]\s*<\/p>/i',
        static fn (array $m): string => $unlocked ? $open($m[1]) : $gate,
        $html
    ) ?? $html;

    // 情况二：整段被同一个 <p> 包住（单行写法）。替换成块级 div，避免 p 里套 div。
    $html = preg_replace_callback(
        '/<p>\s*\[pay(?:=\d{1,6})?\]([\s\S]*?)\[\/pay\]\s*<\/p>/i',
        static fn (array $m): string => $unlocked ? $open($m[1]) : $gate,
        $html
    ) ?? $html;

    // 情况三：行内写法（前后还有别的文字）。用 span 承载，保持在 p 内部也合法。
    $html = preg_replace_callback(
        '/\[pay(?:=\d{1,6})?\]([\s\S]*?)\[\/pay\]/i',
        static fn (array $m): string => $unlocked
            ? '<span class="pay-body-inline">' . $m[1] . '</span>'
            : '<span class="pay-gate-inline">付费内容 · ' . $price . ' ' . Util::e(coin_name()) . '</span>',
        $html
    ) ?? $html;

    return $html;
}

/** 付费门卡片：登录 / 余额 / 价格 / 购买按钮 */
function coin_gate_html(int $postId, int $price, ?array $viewer, array $post): string
{
    $name = Util::e(coin_name());
    $action = 'index.php?r=plugin.page&amp;slug=coin&amp;act=buy';

    if ($viewer === null) {
        $foot = '<a class="btn btn-primary btn-sm" href="index.php?r=user.login">登录后购买</a>';
        $bal = '';
    } else {
        $balance = coin_balance((int) $viewer['id']);
        $bal = '<span class="pg-bal">余额 ' . $balance . ' ' . $name . '</span>';
        $foot = $balance >= $price
            ? '<form method="post" action="' . $action . '" class="pg-form">'
              . Util::csrfField()
              . '<input type="hidden" name="post_id" value="' . $postId . '">'
              . '<button class="btn btn-primary btn-sm" type="submit">支付 ' . $price . ' ' . $name . ' 解锁</button>'
              . '</form>'
            : '<span class="pg-short">余额不足，还差 ' . max(0, $price - $balance) . ' ' . $name . '</span>';
    }

    return '<div class="pay-gate">'
        . '<div class="pg-head"><span class="pg-lock">🔒</span>'
        . '<b>此处为付费内容</b><span class="pg-price">' . $price . ' ' . $name . '</span></div>'
        . '<div class="pg-tip">购买后可永久查看，作者与管理员不受限制。</div>'
        . '<div class="pg-foot">' . $foot . $bal . '</div>'
        . '</div>';
}

/* ------------------------------------------------ 付费段里的图片 / 附件 */

/**
 * 正文引用了哪些附件 id。
 *
 * 编辑器存下来的写法有两种：Markdown 链接 `index.php?r=attachment.download&id=5`，
 * 以及 HTML 里被实体化成 `&amp;id=5` 的写法。两种都要认，否则「引用到了」判断不出来，
 * 附件会被误判成「没在正文出现」，反而被当成公开附件放行。
 *
 * @return int[]
 */
function coin_md_attachment_ids(string $md): array
{
    if (! preg_match_all('/attachment\.(?:download|file)[^"\'\s\)<>]*[?&](?:amp;)?id=(\d+)/i', $md, $m)) {
        return [];
    }
    return array_map('intval', $m[1]);
}

/**
 * 下载前的付费判定。
 *
 * 正文 HTML 里，付费段被整块换成了付费门——但附件的 URL 是 `?id=5` 这种可枚举的
 * 形式，绕过页面直接请求就能拿走，等于付费内容白送。所以下载这一层必须再判一次：
 *
 *   - 该楼层没有付费段            → 放行（普通附件）
 *   - 附件在公开部分也被引用      → 放行（正文里本来就贴出来了）
 *   - 作者 / 管理员 / 已购买      → 放行
 *   - 只出现在付费段里            → 未解锁按不存在处理
 *
 * 注意能力边界：站内上传的图片与附件能这样保护；外链图床（`![](https://…)`）
 * 绕过了本站，URL 一旦泄露就管不住了——这一点写在类注释和安装说明里。
 */
function coin_guard_attachment(bool $allow, array $payload): bool
{
    if (! $allow) return false;
    if (! coin_cfg()['pay_on']) return true;

    $att = $payload['attachment'] ?? null;
    $viewer = $payload['viewer'] ?? null;
    if (! is_array($att)) return true;

    $postId = (int) ($att['post_id'] ?? 0);
    if ($postId <= 0) return true;
    if (coin_price_of($postId) === null) return true;   // 这一楼没有付费内容

    $uid = (int) ($viewer['id'] ?? 0);
    $post = DB::one('SELECT user_id, content_md FROM ' . DB::table('posts') . ' WHERE id = ?', [$postId]);
    if (! $post) return true;

    $isAuthor = $uid > 0 && ($uid === (int) $post['user_id'] || $uid === (int) ($att['user_id'] ?? 0));
    $isAdmin = is_array($viewer) && Perm::can($viewer, 'admin.content');
    if ($isAuthor || $isAdmin || coin_has_bought($postId, $uid)) return true;

    $attId = (int) ($att['id'] ?? 0);
    $md = (string) $post['content_md'];

    // 把付费段整段剥掉，剩下的就是「谁都看得到」的部分
    $public = preg_replace('/\[pay(?:=\d{1,6})?\][\s\S]*?\[\/pay\]/i', '', $md) ?? $md;
    if (in_array($attId, coin_md_attachment_ids($public), true)) return true;

    // 只在付费段里出现 → 未解锁不给
    return ! in_array($attId, coin_md_attachment_ids($md), true);
}

/* ------------------------------------------------------------------ 悬赏 */

function coin_bounty_of(int $threadId): ?array
{
    try {
        $row = DB::one('SELECT * FROM ' . DB::table('coin_bounty') . ' WHERE thread_id = ?', [$threadId]);
        return $row ?: null;
    } catch (\Throwable $e) {
        return null;
    }
}

/**
 * 发布悬赏：钱当场冻结（真扣），结算时转给答主，撤销时退回。
 * 先扣后挂，保证「答主答完发现楼主没钱」不会发生。
 *
 * @return array{ok:bool,msg:string}
 */
function coin_bounty_create(int $threadId, int $amount, array $user): array
{
    $cfg = coin_cfg();
    if (! $cfg['bounty_on']) return ['ok' => false, 'msg' => '悬赏功能未开启'];

    $thread = DB::one('SELECT id, user_id, status, deleted_at, forum_id FROM ' . DB::table('threads') . ' WHERE id = ?', [$threadId]);
    if (! $thread || $thread['deleted_at']) return ['ok' => false, 'msg' => '主题不存在'];
    if ((int) $thread['user_id'] !== (int) $user['id']) return ['ok' => false, 'msg' => '只有楼主可以发布悬赏'];
    if (($thread['status'] ?? 'published') !== 'published') return ['ok' => false, 'msg' => '主题尚未通过审核'];
    // 界面上的入口已经按版块藏起来了，这里再拦一次：手搓 POST 同样不能越过设置
    if (! coin_forum_allows('bounty', (int) $thread['forum_id'])) {
        return ['ok' => false, 'msg' => '本版块不支持悬赏'];
    }

    $amount = (int) $amount;
    if ($amount < 1 || $amount > $cfg['bounty_max']) {
        return ['ok' => false, 'msg' => '悬赏金额需在 1–' . $cfg['bounty_max'] . ' 之间'];
    }
    if (coin_bounty_of($threadId) !== null) return ['ok' => false, 'msg' => '这个主题已经有悬赏了'];
    if (coin_balance((int) $user['id']) < $amount) {
        return ['ok' => false, 'msg' => '余额不足，还差 ' . ($amount - coin_balance((int) $user['id'])) . ' ' . coin_name()];
    }

    try {
        coin_atomic(static function () use ($threadId, $amount, $user): void {
            DB::insert('coin_bounty', [
                'thread_id' => $threadId, 'user_id' => (int) $user['id'], 'amount' => $amount,
                'status' => 'open', 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            if (! coin_spend((int) $user['id'], $amount, 'bounty_freeze', 'thread', $threadId, '发布悬赏')) {
                throw new \RuntimeException('余额不足');
            }
        });
    } catch (\Throwable $e) {
        return ['ok' => false, 'msg' => $e->getMessage() === '余额不足' ? '余额不足' : '发布失败，请稍后重试'];
    }

    return ['ok' => true, 'msg' => '悬赏已发布，' . $amount . ' ' . coin_name() . '已冻结'];
}

/**
 * 采纳：把冻结的悬赏转给答主。
 * 幂等靠 `WHERE status='open'` 的受影响行数——重复点、并发点都只会转一次。
 *
 * @return array{ok:bool,msg:string}
 */
function coin_bounty_settle(int $threadId, int $postId, array $user): array
{
    $bounty = coin_bounty_of($threadId);
    if (! $bounty) return ['ok' => false, 'msg' => '这个主题没有悬赏'];
    if ((int) $bounty['user_id'] !== (int) $user['id']) return ['ok' => false, 'msg' => '只有楼主可以采纳'];
    if ($bounty['status'] !== 'open') return ['ok' => false, 'msg' => '悬赏已结算或已撤销'];

    $post = DB::one('SELECT id, user_id, thread_id, is_first, deleted_at FROM ' . DB::table('posts') . ' WHERE id = ?', [$postId]);
    if (! $post || (int) $post['thread_id'] !== $threadId) return ['ok' => false, 'msg' => '回复不存在'];
    if ((int) $post['is_first'] === 1) return ['ok' => false, 'msg' => '不能采纳自己的首帖'];
    if ($post['deleted_at']) return ['ok' => false, 'msg' => '这条回复已删除'];

    $winner = (int) $post['user_id'];
    $amount = (int) $bounty['amount'];

    $done = coin_atomic(static function () use ($threadId, $postId, $winner, $amount): bool {
        $n = DB::run(
            'UPDATE ' . DB::table('coin_bounty') . "
             SET status = 'settled', winner_post_id = ?, settled_at = ?
             WHERE thread_id = ? AND status = 'open'",
            [$postId, gmdate('Y-m-d H:i:s'), $threadId]
        )->rowCount();

        if ($n === 0) return false; // 已被结算，不再转账

        coin_add($winner, $amount, 'bounty_pay', 'post', $postId, '悬赏被采纳');
        return true;
    });

    return $done
        ? ['ok' => true, 'msg' => '已采纳，' . $amount . ' ' . coin_name() . '已转给答主']
        : ['ok' => false, 'msg' => '悬赏已经结算过了'];
}

/**
 * 撤销悬赏：退回冻结金额。只在 open 状态有效。
 *
 * @return array{ok:bool,msg:string}
 */
function coin_bounty_refund(int $threadId, array $user): array
{
    $bounty = coin_bounty_of($threadId);
    if (! $bounty) return ['ok' => false, 'msg' => '这个主题没有悬赏'];
    if ((int) $bounty['user_id'] !== (int) $user['id']) return ['ok' => false, 'msg' => '只有楼主可以撤销'];
    if ($bounty['status'] !== 'open') return ['ok' => false, 'msg' => '悬赏已结算或已撤销'];

    $uid = (int) $user['id'];
    $amount = (int) $bounty['amount'];

    $done = coin_atomic(static function () use ($threadId, $uid, $amount): bool {
        $n = DB::run(
            'UPDATE ' . DB::table('coin_bounty') . "
             SET status = 'refunded', settled_at = ?
             WHERE thread_id = ? AND status = 'open'",
            [gmdate('Y-m-d H:i:s'), $threadId]
        )->rowCount();

        if ($n === 0) return false;

        coin_add($uid, $amount, 'bounty_refund', 'thread', $threadId, '撤销悬赏退回');
        return true;
    });

    return $done
        ? ['ok' => true, 'msg' => '已撤销，' . $amount . ' ' . coin_name() . '已退回']
        : ['ok' => false, 'msg' => '悬赏已经结算过了'];
}

/* ------------------------------------------------------------------ 列表标记与钩子输出 */

/** 一次请求内把所有「付费帖 / 悬赏帖」标记读进内存，避免列表里逐条查库 */
function coin_marks(): array
{
    static $marks = null;
    if ($marks !== null) return $marks;

    $marks = ['pay' => [], 'bounty' => []];
    try {
        foreach (DB::all('SELECT w.post_id, p.thread_id FROM ' . DB::table('coin_paywall') . ' w
                 JOIN ' . DB::table('posts') . ' p ON p.id = w.post_id') as $r) {
            $marks['pay'][(int) $r['thread_id']] = true;
        }
        foreach (DB::all("SELECT thread_id, amount, status FROM " . DB::table('coin_bounty')) as $r) {
            $marks['bounty'][(int) $r['thread_id']] = ['amount' => (int) $r['amount'], 'status' => (string) $r['status']];
        }
    } catch (\Throwable $e) {
        // 表没建好就当没有标记
    }

    return $marks;
}

/** 列表标题前的小徽标 */
function coin_badges(string $html, array $payload = []): string
{
    $thread = $payload['thread'] ?? null;
    if (! is_array($thread)) return $html;

    $id = (int) ($thread['id'] ?? 0);
    if ($id <= 0) return $html;

    $marks = coin_marks();
    $name = Util::e(coin_name());
    $out = '';

    if (isset($marks['pay'][$id])) {
        $price = coin_price_of((int) ($thread['first_post_id'] ?? 0));
        $tip = '含付费内容' . ($price ? ' · ' . $price . ' ' . $name : '');
        $out .= '<span class="tb tb-pay" title="' . $tip . '">'
            . Icon::svg('sale', 12) . '<span>出售</span></span>';
    }
    if (isset($marks['bounty'][$id])) {
        $b = $marks['bounty'][$id];
        if ($b['status'] === 'open') {
            $out .= '<span class="tb tb-bounty" title="悬赏 ' . $b['amount'] . ' ' . $name . '">'
                . Icon::svg('bounty', 12) . '<span>悬赏</span></span>';
        } else {
            $out .= '<span class="tb tb-bounty done" title="悬赏已结算">'
                . Icon::svg('bounty', 12) . '<span>悬赏</span></span>';
        }
    }

    return $html . $out;
}

/** 楼层操作条：楼主在有 open 悬赏的主题里，能看到「采纳」 */
function coin_post_actions(string $html, array $payload = []): string
{
    $post = $payload['post'] ?? null;
    $viewer = $payload['viewer'] ?? null;
    $thread = $payload['thread'] ?? null;
    if (! is_array($post) || ! is_array($viewer) || ! is_array($thread)) return $html;
    if ((int) ($post['is_first'] ?? 0) === 1) return $html;

    $bounty = coin_bounty_of((int) $thread['id']);
    if (! $bounty || $bounty['status'] !== 'open') return $html;
    if ((int) $bounty['user_id'] !== (int) $viewer['id']) return $html;
    if ((int) $post['user_id'] === (int) $viewer['id']) return $html;

    $name = Util::e(coin_name());
    return $html
        . '<form method="post" action="index.php?r=plugin.page&amp;slug=coin&amp;act=accept" class="act-form">'
        . Util::csrfField()
        . '<input type="hidden" name="thread_id" value="' . (int) $thread['id'] . '">'
        . '<input type="hidden" name="post_id" value="' . (int) $post['id'] . '">'
        . '<button class="act act-accept" type="submit" title="采纳这条回复，悬赏 ' . (int) $bounty['amount'] . ' ' . $name . ' 转给作者">'
        . '✓ 采纳（' . (int) $bounty['amount'] . '）</button>'
        . '</form>';
}

/** 首帖下方：悬赏状态条 / 发布悬赏表单 */
function coin_first_post_block(string $html, array $payload = []): string
{
    $thread = $payload['thread'] ?? null;
    $viewer = $payload['viewer'] ?? null;
    if (! is_array($thread)) return $html;

    $cfg = coin_cfg();
    if (! $cfg['bounty_on']) return $html;

    $tid = (int) $thread['id'];
    $bounty = coin_bounty_of($tid);
    $name = Util::e(coin_name());

    if ($bounty) {
        $amount = (int) $bounty['amount'];
        if ($bounty['status'] === 'open') {
            $isOwner = is_array($viewer) && (int) $bounty['user_id'] === (int) $viewer['id'];
            $bar = '<div class="bounty-bar open"><span class="bb-ico">' . Icon::svg('bounty', 13) . '</span>'
                . '<span class="bb-text">悬赏 <b>' . $amount . ' ' . $name . '</b> · 等待解答</span>';
            if ($isOwner) {
                $bar .= '<form method="post" action="index.php?r=plugin.page&amp;slug=coin&amp;act=refund" class="bb-form">'
                    . Util::csrfField()
                    . '<input type="hidden" name="thread_id" value="' . $tid . '">'
                    . '<button class="btn btn-sm" type="submit" onclick="return confirm(\'确定撤销悬赏？' . $amount . ' ' . $name . ' 将退回你的账户。\')">撤销悬赏</button>'
                    . '</form>';
            }
            $bar .= '</div>';
            return $html . $bar;
        }
        if ($bounty['status'] === 'settled') {
            return $html . '<div class="bounty-bar settled"><span class="bb-ico">' . Icon::svg('bounty', 13) . '</span>'
                . '<span class="bb-text">悬赏 <b>' . $amount . ' ' . $name . '</b> · 已采纳答案</span></div>';
        }
        return $html . '<div class="bounty-bar refunded"><span class="bb-ico">' . Icon::svg('bounty', 13) . '</span>'
            . '<span class="bb-text">悬赏 ' . $amount . ' ' . $name . ' · 已撤销</span></div>';
    }

    // 没有悬赏：只有楼主能挂。版块不允许悬赏时，这个入口也不出现
    // （已有的悬赏在上面的分支里照常显示——钱已经冻结了，不能靠改设置让它消失）。
    if (! is_array($viewer) || (int) ($thread['user_id'] ?? 0) !== (int) $viewer['id']) return $html;
    if (($thread['status'] ?? 'published') !== 'published') return $html;
    if (! coin_forum_allows('bounty', (int) ($thread['forum_id'] ?? 0))) return $html;

    $bal = coin_balance((int) $viewer['id']);
    return $html
        . '<details class="bounty-new"><summary>' . Icon::svg('bounty', 13)
        . ' 给这个主题挂个悬赏（余额 ' . $bal . ' ' . $name . '）</summary>'
        . '<form method="post" action="index.php?r=plugin.page&amp;slug=coin&amp;act=bounty" class="bn-form">'
        . Util::csrfField()
        . '<input type="hidden" name="thread_id" value="' . $tid . '">'
        . '<label>悬赏金额<input type="number" name="amount" min="1" max="' . $cfg['bounty_max'] . '" value="10" required></label>'
        . '<button class="btn btn-primary btn-sm" type="submit">冻结并发布</button>'
        . '<span class="bn-tip">金额会先冻结，采纳答案后转给答主；没人答可以撤销退回。</span>'
        . '</form></details>';
}

/* ------------------------------------------ 发帖 / 回帖时的付费内容区块 */

/**
 * 从 Markdown 里取出第一个付费段。
 *
 * @return array{price:int,text:string} 没有付费段时 price 为 0
 */
function coin_pay_extract(string $md): array
{
    if (preg_match('/\[pay(?:=(\d{1,6}))?\]([\s\S]*?)\[\/pay\]/i', $md, $m)) {
        // 只写 [pay] 没写价，按最低价 1 处理——与 coin_parse_price 保持一致
        $price = isset($m[1]) && $m[1] !== '' ? (int) $m[1] : 1;
        return ['price' => max(1, $price), 'text' => trim((string) $m[2])];
    }
    return ['price' => 0, 'text' => ''];
}

/**
 * 保存前的正文加工：把编辑器里的付费区块拼成 [pay=N]…[/pay]。
 *
 * 位置规则：正文里本来就有付费段就「原地替换」，所以编辑帖子时它不会跳到末尾；
 * 原本没有就追加到末尾。价格填 0 或正文清空，等于把付费段删掉。
 *
 * 读的是 $_POST，而不是表单字段的合并结果——这样即使其它入口（接口、后台）
 * 调用 createThread/reply 时没有这两个字段，正文也不会被改动。
 *
 * @param int $forumId 所属版块。后台按版块限制了付费功能时，这里硬拦一道：
 *                     界面上区块已经不显示了，还能提交上来只可能是手搓的请求。
 */
function coin_merge_pay(string $md, int $forumId = 0): string
{
    $cfg = coin_cfg();
    if (! $cfg['pay_on']) return $md;

    $hasPrice = array_key_exists('coin_pay_price', $_POST);
    $hasText  = array_key_exists('coin_pay_text', $_POST);
    if (! $hasPrice && ! $hasText) return $md;

    $price = (int) ($_POST['coin_pay_price'] ?? 0);
    $price = $price <= 0 ? 0 : min($price, max(1, (int) $cfg['price_max']));

    $text = trim((string) ($_POST['coin_pay_text'] ?? ''));
    if (mb_strlen($text) > 20000) {
        $text = mb_substr($text, 0, 20000);
    }
    // 正文里自己写出结束标记会把后面公开的内容一起吞进付费区，换成全角抹掉语法
    $text = str_ireplace(['[pay]', '[/pay]', '[pay='], ['［pay］', '［/pay］', '［pay='], $text);

    $block = ($price > 0 && $text !== '') ? "[pay={$price}]\n" . $text . "\n[/pay]" : '';

    if ($block !== '' && ! coin_forum_allows('pay', $forumId)) {
        throw new \InvalidArgumentException('本版块不支持发布付费内容，请清空「付费可见内容」后再提交');
    }

    // 新版编辑器回填时把 [pay] 收成一行「占位引用」（coin_editor_md），提交回来的是那行文字。
    // 这里按占位行原位置换，位置不漂移，也不会把提示文字当成公开正文留下来。
    $phRe = '/^[ \t]*>[ \t]*〔付费内容占位〕[^\n]*(?:\n+|$)/mu';
    if (preg_match($phRe, $md)) {
        // 先把占位之外可能残留的旧 [pay] 段去掉（必须在插入新块之前，否则会把新块一起清掉）
        $work = preg_replace('/\[pay(?:=\d{1,6})?\][\s\S]*?\[\/pay\]/i', '', $md) ?? $md;
        $donePh = false;
        $phOut = preg_replace_callback($phRe, static function () use (&$donePh, $block): string {
            if ($donePh) return '';
            $donePh = true;
            return $block === '' ? '' : $block . "\n\n";
        }, $work);
        if ($phOut === null) return $md;
        $phOut = preg_replace("/\n{3,}/", "\n\n", $phOut) ?? $phOut;
        return trim($phOut);
    }

    $done = false;
    $out = preg_replace_callback(
        '/\[pay(?:=\d{1,6})?\][\s\S]*?\[\/pay\]/i',
        static function () use (&$done, $block): string {
            if ($done) return '';   // 多余的老段落直接清掉，避免出现两个收费区
            $done = true;
            return $block;          // 首个原地替换，位置不变
        },
        $md
    );

    if ($out === null) return $md;
    if (! $done && $block !== '') {
        $out = rtrim($out) . "\n\n" . $block;
    }
    return $out;
}

/**
 * 编辑器正文里该显示什么：把已存的付费段换成一句提示。
 *
 * 富文本区不认 [pay] 语法，原样回填会让作者看到一堆裸标记，
 * 还和下方的付费区块重复。这里收起来，只留一行说明。
 */
function coin_editor_md(string $md): string
{
    $cfg = coin_cfg();
    if (! $cfg['pay_on'] || ! str_contains($md, '[pay')) return $md;
    $cur = coin_pay_extract($md);
    if ($cur['price'] <= 0) return $md;

    // 一个字面占位行：新版编辑器（富文本/源码切换）会把它序列化回 Markdown，
    // 保存时 coin_merge_pay 按这个标记把付费段原位置换回去。改文案请同步改合并正则。
    $tip = '> 〔付费内容占位〕付费内容已收起：解锁价 ' . $cur['price'] . ' ' . coin_name()
        . '，正文见下方「付费可见内容」区块（保存时自动归位，勿删本行）。';
    $out = preg_replace('/\[pay(?:=\d{1,6})?\][\s\S]*?\[\/pay\]/i', $tip, $md);
    return $out ?? $md;
}

/** 编辑器下方的付费内容输入块（服务端渲染，不依赖 JS 也能提交） */
function coin_editor_panel(string $md, int $forumId = 0): string
{
    $cfg = coin_cfg();
    if (! $cfg['pay_on'] || ! coin_forum_allows('pay', $forumId)) return '';

    $cur = coin_pay_extract($md);
    $name = Util::e(coin_name());
    $max = max(1, (int) $cfg['price_max']);
    $price = $cur['price'] > 0 ? $cur['price'] : 0;
    $opened = $price > 0;

    $h = '<details class="pay-new"' . ($opened ? ' open' : '') . '>'
        . '<summary><span class="pn-ico">' . Icon::svg('sale', 13) . '</span><b>付费可见内容</b>'
        . '<span class="pn-sub">读者支付' . $name . '后才能看到 · 可选</span></summary>'
        . '<div class="pn-body">'
        . '<div class="pn-row"><label>解锁价格'
        . '<input type="number" name="coin_pay_price" min="0" max="' . $max . '" step="1" value="' . $price . '">'
        . ' ' . $name . '</label>'
        . '<span class="pn-tip">填 0 表示不加付费内容；单帖最高 ' . $max . '</span></div>';

    // 图片 / 附件入口放在正文上方（和编辑器工具栏的位置一致：先看到能做什么，再动笔）。
    // 上传后由 app.js 把 Markdown 插进下面的 textarea，并登记 attachment_ids，
    // 这样附件才会挂到楼层上（否则只有上传者自己能看到，买的人拿到 404）。
    if (Schema::setting('upload.enabled', '1') === '1') {
        $h .= '<div class="pn-up">'
            . '<label class="file-btn"><span>' . Icon::svg('image', 12) . ' 插入图片</span>'
            . '<input type="file" data-pay-upload="image" accept="image/jpeg,image/png,image/gif,image/webp" hidden multiple></label>'
            . '<label class="file-btn"><span>' . Icon::svg('attach', 12) . ' 插入附件</span>'
            . '<input type="file" data-pay-upload="file" hidden multiple></label>'
            . '<span class="pn-tip">站内附件会跟着楼层走：未解锁的人拿不到下载地址，也下载不了。</span>'
            . '</div>';
    }

    $h .= '<textarea name="coin_pay_text" rows="6" maxlength="20000"'
        . ' placeholder="这段内容只有付费后才会显示。支持 Markdown，也可以点上方的按钮插入图片或附件。">'
        . Util::e($cur['text']) . '</textarea>';

    if (Schema::setting('upload.enabled', '1') === '1') {
        $h .= '<div class="pn-atts" data-pay-atts></div>';
    }

    $h .= '<p class="pn-tip">'
        . ($opened
            ? '改完保存即生效；已经买过的读者不受影响。'
            : '这段会显示在正文末尾，正文里不用再重复贴一遍。')
        . '</p>'
        . '</div></details>';
    return $h;
}
