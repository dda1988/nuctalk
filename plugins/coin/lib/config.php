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



/** 当前有多少条历史付费内容；停用插件前的保护判断使用。 */
function coin_paid_post_count(): int
{
    try {
        return (int) DB::scalar('SELECT COUNT(*) FROM ' . DB::table('coin_paywall'));
    } catch (\Throwable $e) {
        return 0;
    }
}
