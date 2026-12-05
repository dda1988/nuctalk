<?php
/**
 * 论坛货币 —— 前台入口。
 *
 * 访问方式：index.php?r=plugin.page&slug=coin&act=xxx
 *   GET  act=wallet（默认）  我的钱包：余额、流水、悬赏与购买记录
 *   POST act=buy             购买付费内容
 *   POST act=bounty          给主题挂悬赏（冻结金额）
 *   POST act=accept          采纳某条回复，结算悬赏
 *   POST act=refund          撤销悬赏，退回金额
 *
 * 所有写操作：必须登录 + 必须是 POST + CSRF（全局已在 index.php 统一校验，这里再兜一层）。
 * 回跳地址一律用白名单拼出来的，不读 Referer——避免开放重定向。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\Auth;
use Core\DB;
use Core\Util;
use Core\View;

return static function (?array $me, View $view): void {
    $act = (string) preg_replace('/[^a-z_]/', '', (string) Util::get('act', 'wallet'));

    $writes = ['buy', 'bounty', 'accept', 'refund'];
    if (in_array($act, $writes, true)) {
        $user = Auth::requireLogin();
        if (! Util::isPost()) {
            Util::abort(405, '这个操作需要表单提交');
        }
        Util::checkCsrf();

        $postId = (int) Util::post('post_id', 0);
        $tid = (int) Util::post('thread_id', 0);

        // 购买：回跳到被购买内容所在的主题
        if ($act === 'buy') {
            $result = coin_buy($postId, $user);
            $tid = (int) (DB::scalar('SELECT thread_id FROM ' . DB::table('posts') . ' WHERE id = ?', [$postId]) ?? 0);
        } elseif ($act === 'bounty') {
            $result = coin_bounty_create($tid, (int) Util::post('amount', 0), $user);
        } elseif ($act === 'accept') {
            $result = coin_bounty_settle($tid, $postId, $user);
        } else {
            $result = coin_bounty_refund($tid, $user);
        }

        Util::flash((string) $result['msg'], ! empty($result['ok']) ? 'ok' : 'err');

        if ($tid > 0) {
            Util::redirect('index.php?r=thread.view&id=' . $tid);
        }
        Util::redirect('index.php?r=plugin.page&slug=coin');
    }

    /* ---------------------------------------------------------- 钱包页 */

    $user = Auth::requireLogin();
    $uid = (int) $user['id'];

    coin_ensure_wallet($uid);
    $balance = coin_balance($uid);
    $cfg = coin_cfg();

    $txs = DB::all(
        'SELECT amount, balance_after, type, note, created_at FROM ' . DB::table('coin_tx') . '
         WHERE user_id = ? ORDER BY id DESC LIMIT 20',
        [$uid]
    );

    // 我发起的、还没结算的悬赏
    $openBounties = DB::all(
        'SELECT b.thread_id, b.amount, b.created_at, t.title, t.reply_count
         FROM ' . DB::table('coin_bounty') . ' b
         JOIN ' . DB::table('threads') . ' t ON t.id = b.thread_id
         WHERE b.user_id = ? AND b.status = ?
         ORDER BY b.created_at DESC LIMIT 10',
        [$uid, 'open']
    );

    $typeLabel = [
        'thread_reward' => '发布主题',
        'reply_reward' => '发布回复',
        'like_reward' => '帖子被赞',
        'purchase' => '购买内容',
        'bounty_freeze' => '冻结悬赏',
        'bounty_pay' => '悬赏收入',
        'bounty_refund' => '悬赏退回',
        'admin_adjust' => '管理员调整',
    ];

    $myPurchases = DB::all(
        'SELECT c.post_id, c.amount, c.created_at, p.thread_id, t.title
         FROM ' . DB::table('coin_purchase') . ' c
         JOIN ' . DB::table('posts') . ' p ON p.id = c.post_id
         JOIN ' . DB::table('threads') . ' t ON t.id = p.thread_id
         WHERE c.user_id = ? ORDER BY c.id DESC LIMIT 10',
        [$uid]
    );

    ob_start();
    require __DIR__ . '/views/wallet.php';
    $html = (string) ob_get_clean();

    $view->pageRaw($html, '我的' . coin_name(), ['_desc' => '站内货币余额、收支流水与购买记录']);
};
