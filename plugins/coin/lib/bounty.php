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
 * 读取发帖表单里的悬赏金额。空与 0 表示不挂悬赏；非法值返回 -1，由严格校验拒绝。
 */
function coin_thread_bounty_input(array $input): int
{
    $raw = $input['coin_bounty_amount'] ?? '';
    if (! is_scalar($raw)) return -1;
    $raw = trim((string) $raw);
    if ($raw === '' || $raw === '0') return 0;
    if (! preg_match('/^[0-9]{1,6}$/D', $raw)) return -1;
    return (int) $raw;
}

/**
 * 发主题前校验“发布时同步悬赏”。真正扣款在 thread.before_commit 的事务内执行，
 * 这里先给出可读错误，避免帖子写入后才发现余额、开关或版块不符合。
 */
function coin_validate_thread_bounty_create(array $user, int $forumId, array $input): int
{
    $amount = coin_thread_bounty_input($input);
    if ($amount === 0) return 0;
    if ($amount < 0) throw new \InvalidArgumentException('同步悬赏金额必须是整数');

    $cfg = coin_cfg();
    if (! $cfg['bounty_on']) throw new \InvalidArgumentException('悬赏功能未开启');
    if (! coin_forum_allows('bounty', $forumId)) throw new \InvalidArgumentException('本版块不支持悬赏');
    if ($amount > $cfg['bounty_max']) {
        throw new \InvalidArgumentException('悬赏金额不能超过 ' . $cfg['bounty_max'] . ' ' . coin_name());
    }
    if (\App\Forum::needsReview($user, $forumId)) {
        throw new \InvalidArgumentException('当前设置要求主题先审核，暂不能同时在发布时挂悬赏；通过审核后可在帖内发起');
    }
    $balance = coin_balance((int) ($user['id'] ?? 0));
    if ($balance < $amount) {
        throw new \InvalidArgumentException('余额不足，还差 ' . ($amount - $balance) . ' ' . coin_name());
    }
    return $amount;
}

/**
 * thread.before_commit 调用：主题与首帖已插入但事务未提交。
 * coin_bounty_create() 会复用外层事务；任何失败抛异常，让主题与悬赏一起回滚。
 */
function coin_create_thread_bounty(array $created): void
{
    $threadId = (int) ($created['thread_id'] ?? 0);
    $user = $created['user'] ?? null;
    $input = $created['input'] ?? [];
    if ($threadId <= 0 || ! is_array($user)) return;
    $amount = coin_thread_bounty_input(is_array($input) ? $input : []);
    if ($amount === 0) return;
    if ($amount < 0) throw new \InvalidArgumentException('同步悬赏金额必须是整数');

    $result = coin_bounty_create($threadId, $amount, $user);
    if (empty($result['ok'])) {
        throw new \InvalidArgumentException((string) ($result['msg'] ?? '悬赏创建失败'));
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
    // 不能采纳悬赏发起人自己的回复，否则可通过“先冻结、再自采纳”绕过
    // 悬赏必须支付给其他答主的业务规则。界面虽不显示按钮，后端仍要独立校验。
    if ($winner === (int) $bounty['user_id']) return ['ok' => false, 'msg' => '不能采纳自己的回复'];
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

    if (! $done) return ['ok' => false, 'msg' => '悬赏已经结算过了'];

    // 结算成功且只成功一次时才通知答主；带精确楼层锚点，点击后直接跳到最佳答案。
    try {
        \App\Forum::notify(
            $winner, 'bounty', 'thread', $threadId, (int) $user['id'],
            '你的回复被采纳为最佳答案，悬赏 ' . $amount . ' ' . coin_name() . '已转入账户',
            ['url' => 'index.php?r=thread.view&id=' . $threadId . '#post-' . $postId, 'count' => 1]
        );
    } catch (\Throwable $e) {
        // 通知失败不能回滚已经完成的资金结算。
        error_log('[NucTalk plugin coin] bounty notification failed: ' . $e->getMessage());
    }

    return ['ok' => true, 'msg' => '已采纳，' . $amount . ' ' . coin_name() . '已转给答主'];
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
