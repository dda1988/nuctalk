<?php
/**
 * 论坛货币 —— 后台管理。
 *
 * 由 index.php?r=admin.plugin&slug=coin 进入（需要「站点设置」权限），
 * 返回的函数接收 ($me, $view)。
 *
 * 三块：经济参数、用户余额调整、流水查询。
 * 管理员不能删除流水——涉及钱的东西，只增不改，出问题才查得清。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\DB;
use Core\Schema;
use Core\Util;
use Core\View;

return static function (array $me, View $view): void {
    require_once __DIR__ . '/lib.php';
    coin_install();

    $act = (string) (Util::post('act', '') ?: Util::get('act', 'settings'));

    if (Util::isPost()) {
        Util::checkCsrf();
        try {
            if ($act === 'expose_and_disable') {
                // 必须由创始人执行，而且确认词不能被普通“停用插件”按钮绕过。
                if ((string) ($me['role'] ?? '') !== 'founder') {
                    throw new \InvalidArgumentException('只有创始人可以让历史付费内容公开并停用插件');
                }
                $paid = coin_paid_post_count();
                if ($paid > 0 && trim((string) Util::post('confirm_word', '')) !== '公开') {
                    throw new \InvalidArgumentException('请输入确认词「公开」后重试');
                }
                if ($paid > 0) Schema::saveSetting('coin.disable_ack', '1');
                if (! \Core\Plugin::setEnabled('coin', false)) {
                    Schema::saveSetting('coin.disable_ack', '0');
                    throw new \RuntimeException(\Core\Plugin::lastError() ?: '插件停用失败');
                }
                \App\User::audit((int) $me['id'], 'plugin.coin.expose_and_disable', 'plugin', 0);
                Util::flash('货币插件已停用；原有 ' . $paid . ' 条付费内容的访问保护已按本次确认解除', 'warn');
                Util::redirect('index.php?r=admin.plugins');
            } elseif ($act === 'adjust') {
                $target = trim((string) Util::post('username', ''));
                $amount = (int) Util::post('amount', 0);
                $reason = trim((string) Util::post('reason', ''));

                $user = DB::one('SELECT id, username FROM ' . DB::table('users') . ' WHERE username = ?', [$target]);
                if (! $user) throw new \InvalidArgumentException('用户不存在：' . $target);
                if ($amount === 0) throw new \InvalidArgumentException('调整数量不能为 0');
                if ($reason === '') throw new \InvalidArgumentException('必须填写调整原因（会写进流水）');

                if ($amount > 0) {
                    coin_add((int) $user['id'], $amount, 'admin_adjust', null, null, $reason);
                    Util::flash('已给 ' . $user['username'] . ' 增加 ' . $amount . ' ' . coin_name());
                } else {
                    $ok = coin_spend((int) $user['id'], -$amount, 'admin_adjust', null, null, $reason);
                    if (! $ok) throw new \InvalidArgumentException('该用户余额不足，无法扣除 ' . (-$amount));
                    Util::flash('已从 ' . $user['username'] . ' 扣除 ' . (-$amount) . ' ' . coin_name());
                }
            } elseif ($act === 'scope') {
                // 「适用版块」单独保存：与经济参数分开，改奖励值不会顺手把版块白名单
                // 一起重写。两个功能的规则完全一样：不限（存空）或指定若干版块。
                $save = static function (string $kind, string $modeField, string $listField): void {
                    $mode = (string) Util::post($modeField, 'all');
                    $key = 'coin.' . $kind . '_forums';
                    if ($mode !== 'some') {
                        Schema::saveSetting($key, '');
                        return;
                    }
                    $ids = array_values(array_unique(array_filter(
                        array_map('intval', (array) Util::post($listField, [])),
                        static fn (int $i): bool => $i > 0
                    )));
                    if (! $ids) {
                        // 选了「仅限指定」却一个没勾：拒绝保存。静默存空等于把功能放开到全站，
                        // 跟站长的意图正好相反。
                        throw new \InvalidArgumentException('选了「仅限指定版块」，至少要勾选一个版块');
                    }
                    Schema::saveSetting($key, coin_forum_json($ids));
                };
                $save('pay', 'pay_scope', 'pay_forums');
                $save('bounty', 'bounty_scope', 'bounty_forums');
                coin_cfg(true);
                Util::flash('适用版块已保存');
            } else {
                // 键名统一用 coin.xxx（点号）：coin_cfg() 就是按点号读的。
                // 0.15.1 及更早的后台写的是 coin_xxx，读了等于没生效——这里改用点号，
                // 并把老键删掉，免得回退逻辑一直读到过期的旧值。
                $map = [
                    'coin.name' => mb_substr(trim((string) Util::post('coin_name', '金币')), 0, 12) ?: '金币',
                    'coin.reward_thread' => (string) max(0, min(1000, (int) Util::post('reward_thread', 0))),
                    'coin.reward_reply' => (string) max(0, min(1000, (int) Util::post('reward_reply', 0))),
                    'coin.reward_like' => (string) max(0, min(1000, (int) Util::post('reward_like', 0))),
                    'coin.price_max' => (string) max(1, min(100000, (int) Util::post('price_max', 500))),
                    'coin.bounty_max' => (string) max(1, min(100000, (int) Util::post('bounty_max', 1000))),
                    'coin.pay_on' => ! empty($_POST['pay_on']) ? '1' : '0',
                    'coin.bounty_on' => ! empty($_POST['bounty_on']) ? '1' : '0',
                ];
                foreach ($map as $k => $v) {
                    Schema::saveSetting($k, $v);
                    DB::run('DELETE FROM settings WHERE key_name = ?', [str_replace('coin.', 'coin_', $k)]);
                }
                coin_cfg(true); // 让当前请求里的展示也用新值
                Util::flash('经济参数已保存');
            }
        } catch (\Throwable $e) {
            Util::flash($e->getMessage(), 'err');
        }
        // 回到改动的那一块，不要一律跳回顶部
        $back = ['adjust' => 'users', 'scope' => 'scope'][$act] ?? 'settings';
        Util::redirect('index.php?r=admin.plugin&slug=coin&act=' . $back);
    }

    $cfg = coin_cfg(true);

    // 后台的版块勾选：分类 + 版块两级，分类只用来分组显示
    $forums = DB::all('SELECT id, name, type, parent_id FROM ' . DB::table('forums') . ' ORDER BY position, id');

    // 统计
    $stats = [
        'issued' => (int) (DB::scalar('SELECT COALESCE(SUM(amount),0) FROM ' . DB::table('coin_tx') . " WHERE amount > 0") ?? 0),
        'spent' => (int) (DB::scalar('SELECT COALESCE(SUM(-amount),0) FROM ' . DB::table('coin_tx') . " WHERE amount < 0") ?? 0),
        'wallets' => (int) (DB::scalar('SELECT COUNT(*) FROM ' . DB::table('coin_wallet') . ' WHERE balance > 0') ?? 0),
        'open_bounty' => (int) (DB::scalar('SELECT COUNT(*) FROM ' . DB::table('coin_bounty') . " WHERE status = 'open'") ?? 0),
        'paid_posts' => (int) (DB::scalar('SELECT COUNT(*) FROM ' . DB::table('coin_paywall')) ?? 0),
        'purchases' => (int) (DB::scalar('SELECT COUNT(*) FROM ' . DB::table('coin_purchase')) ?? 0),
    ];

    // 流水（可按类型筛选）
    $type = (string) Util::get('type', '');
    $where = '';
    $params = [];
    if ($type !== '') {
        $where = 'WHERE type = ?';
        $params[] = $type;
    }
    $txs = DB::all(
        'SELECT x.*, u.username FROM ' . DB::table('coin_tx') . ' x
         LEFT JOIN ' . DB::table('users') . ' u ON u.id = x.user_id
         ' . $where . ' ORDER BY x.id DESC LIMIT 100',
        $params
    );

    // 余额排行（前 20）
    $top = DB::all(
        'SELECT w.user_id, w.balance, w.total_in, w.total_out, u.username
         FROM ' . DB::table('coin_wallet') . ' w
         LEFT JOIN ' . DB::table('users') . ' u ON u.id = w.user_id
         WHERE w.balance > 0 ORDER BY w.balance DESC LIMIT 20'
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

    ob_start();
    require __DIR__ . '/views/admin.php';
    $html = (string) ob_get_clean();

    $view->adminRaw($html, '论坛货币');
};
