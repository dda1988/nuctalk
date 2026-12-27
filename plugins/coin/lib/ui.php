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
        foreach (DB::all("SELECT thread_id, amount, status, winner_post_id FROM " . DB::table('coin_bounty')) as $r) {
            $marks['bounty'][(int) $r['thread_id']] = [
                'amount' => (int) $r['amount'], 'status' => (string) $r['status'],
                'winner_post_id' => (int) ($r['winner_post_id'] ?? 0),
            ];
        }
    } catch (\Throwable $e) {
        // 表没建好就当没有标记
    }

    return $marks;
}

/** 在被采纳的原回复正文顶部显示最佳答案标记，所有访客可见。 */
function coin_best_answer_on_post(string $html, array $post): string
{
    $threadId = (int) ($post['thread_id'] ?? 0);
    $postId = (int) ($post['id'] ?? 0);
    if ($threadId <= 0 || $postId <= 0) return $html;
    $marks = coin_marks();
    $bounty = $marks['bounty'][$threadId] ?? null;
    if (! $bounty || ($bounty['status'] ?? '') !== 'settled'
        || (int) ($bounty['winner_post_id'] ?? 0) !== $postId) {
        return $html;
    }
    return '<div class="best-answer-on-post" data-best-post="' . $postId . '">'
        . Icon::svg('bounty', 13) . '<b>最佳答案</b>'
        . '<span>楼主已采纳此回复</span></div>' . $html;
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
            $bar = '<div class="bounty-bar settled"><span class="bb-ico">' . Icon::svg('bounty', 13) . '</span>'
                . '<span class="bb-text">悬赏 <b>' . $amount . ' ' . $name . '</b> · 已采纳答案</span></div>';
            return $html . $bar . coin_best_answer_card($tid, $bounty);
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

/** 已结算悬赏的帖子内最佳答案卡片；答主、楼层、摘要和原回复锚点对所有访客可见。 */
function coin_best_answer_card(int $threadId, array $bounty): string
{
    $postId = (int) ($bounty['winner_post_id'] ?? 0);
    $answer = null;
    if ($postId > 0) {
        try {
            $answer = DB::one(
                'SELECT p.id, p.floor, p.user_id, p.content_md, p.status, p.deleted_at,
                        u.username, u.status AS user_status
                 FROM ' . DB::table('posts') . ' p
                 JOIN ' . DB::table('users') . ' u ON u.id = p.user_id
                 WHERE p.id = ? AND p.thread_id = ? AND p.is_first = 0 LIMIT 1',
                [$postId, $threadId]
            );
        } catch (\Throwable $e) {
            $answer = null;
        }
    }

    if (! $answer || ! empty($answer['deleted_at']) || (string) ($answer['status'] ?? '') !== 'published') {
        return '<section class="best-answer is-missing" aria-label="最佳答案">'
            . '<div class="ba-kicker">' . Icon::svg('bounty', 13) . ' 最佳答案</div>'
            . '<p class="ba-missing">被采纳的原回复已删除或当前不可见，无法在这里展示答案内容。</p>'
            . '</section>';
    }

    $author = \App\User::shownName((string) ($answer['username'] ?? ''), (string) ($answer['user_status'] ?? 'active'));
    $plain = \App\Search::plain((string) ($answer['content_md'] ?? ''));
    $excerpt = trim((string) preg_replace('/\s+/u', ' ', $plain));
    if (mb_strlen($excerpt) > 180) $excerpt = mb_substr($excerpt, 0, 180) . '…';
    if ($excerpt === '') $excerpt = '该回复包含图片或附件，请前往原楼层查看完整答案。';
    $floor = max(1, (int) ($answer['floor'] ?? 0));
    $link = 'index.php?r=thread.view&amp;id=' . $threadId . '#post-' . $postId;

    return '<section class="best-answer" aria-label="最佳答案">'
        . '<div class="ba-head"><span class="ba-kicker">' . Icon::svg('bounty', 13) . ' 最佳答案</span>'
        . '<span class="ba-meta">#' . $floor . ' 楼 · ' . Util::e($author) . '</span>'
        . '<a class="ba-link" href="' . $link . '">查看原回复 ›</a></div>'
        . '<blockquote class="ba-text">' . Util::e($excerpt) . '</blockquote>'
        . '</section>';
}

/**
 * 发新主题页：发布时同步挂悬赏（可选）。
 * 这个区块位于主表单内部，因此不能再嵌 <form>；字段随主题一起提交，
 * 由 content.before_save 校验、thread.before_commit 在事务内冻结余额。
 */
function coin_thread_bounty_panel(int $forumId): string
{
    $cfg = coin_cfg();
    $user = \Core\Auth::user();
    if (! $cfg['bounty_on'] || ! $user || ! coin_forum_allows('bounty', $forumId)) return '';

    $amount = coin_thread_bounty_input($_POST);
    if ($amount < 0) $amount = 0;
    $balance = coin_balance((int) $user['id']);
    $name = Util::e(coin_name());
    $open = $amount > 0 ? ' open' : '';

    return '<details class="bounty-new bounty-in-thread"' . $open . '>'
        . '<summary>' . Icon::svg('bounty', 13)
        . ' 发布时同时挂悬赏<span class="faint">可选 · 当前余额 ' . $balance . ' ' . $name . '</span></summary>'
        . '<div class="bn-form">'
        . '<label>悬赏金额<input type="number" name="coin_bounty_amount" min="0" max="'
        . (int) $cfg['bounty_max'] . '" step="1" value="' . $amount . '"> ' . $name . '</label>'
        . '<span class="bn-tip">填 0 表示不挂悬赏。填写后，发布主题时立即冻结对应金额；'
        . '其他会员回复后，你可在首帖悬赏栏选择一条答案采纳，金额会转给答主。无人回答时可撤销退回。</span>'
        . '</div></details>';
}
