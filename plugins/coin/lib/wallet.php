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
