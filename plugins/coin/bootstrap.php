<?php
/**
 * 论坛货币插件启动：建表 + 挂钩子。
 *
 * 插件停用后这个文件不会被 require，钩子自然失效，前台就不会出现付费门与悬赏条；
 * 但表和数据都还在，重新启用即恢复。这是刻意的：钱不能因为误点「停用」就没了。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/lib.php';

use Core\DB;
use Core\Hook;

coin_install();

// 发主题事务提交前：如果表单带了同步悬赏金额，就在同一事务内冻结并创建悬赏。
// 严格过滤模式会把失败抛回 Forum::createThread()，主题与悬赏一起回滚。
Hook::on('thread.before_commit', static function (array $created): array {
    coin_create_thread_bounty($created);
    return $created;
});

// 停用插件会卸载 post.body / attachment.download 两道读取保护。只要还有历史
// 付费记录，就必须先由创始人显式执行“公开历史付费内容并停用”，普通停用按钮
// 不允许把作者原本的付费内容静默公开。
Hook::on('plugin.before_disable', static function (array $decision, array $payload): array {
    if (($payload['slug'] ?? '') !== 'coin' || empty($decision['allow'])) return $decision;
    $paid = coin_paid_post_count();
    if ($paid <= 0) return $decision;
    if (\Core\Schema::setting('coin.disable_ack', '0') === '1') {
        // 一次性确认：真正停用后立即消费，重新启用后还要再次明确确认。
        \Core\Schema::saveSetting('coin.disable_ack', '0');
        return $decision;
    }
    $decision['allow'] = false;
    $decision['message'] = '当前还有 ' . $paid . ' 条付费内容。普通停用会移除旧内容的付费保护；'
        . '如只是停止发布新付费内容，请先取消“允许发布新的付费内容”。'
        . '如确实要让历史内容全部公开，请由创始人在“论坛货币”页执行“公开历史付费内容并停用”。';
    return $decision;
});

/** 取帖子正文（发帖后同步付费价格用） */
$coinMd = static function (int $postId): string {
    try {
        return (string) (DB::scalar(
            'SELECT content_md FROM ' . DB::table('posts') . ' WHERE id = ?', [$postId]
        ) ?? '');
    } catch (\Throwable $e) {
        return '';
    }
};

// 发主题：奖励 + 若正文含 [pay=..] 则登记为付费内容
Hook::on('thread.created', static function (array $p) use ($coinMd): void {
    $postId = (int) ($p['post_id'] ?? 0);
    $uid = (int) ($p['user_id'] ?? 0);
    if ($postId <= 0) return;
    coin_reward_post($uid, $postId, 'thread');
    coin_sync_paywall($postId, $coinMd($postId));
});

// 回帖：同上
Hook::on('post.created', static function (array $p) use ($coinMd): void {
    $postId = (int) ($p['post_id'] ?? 0);
    $uid = (int) ($p['user_id'] ?? 0);
    if ($postId <= 0) return;
    coin_reward_post($uid, $postId, 'reply');
    coin_sync_paywall($postId, $coinMd($postId));
});

// 被赞：奖励给作者（核心已保证同一人对同一帖只触发一次）
Hook::on('post.liked', static function (array $p): void {
    coin_reward_like((int) ($p['author_id'] ?? 0), (int) ($p['post_id'] ?? 0));
});

// 楼层正文：按访客是否已购买决定显示原文还是付费门
Hook::on('post.body', static function (string $html, array $payload): string {
    $post = $payload['post'] ?? null;
    if (! is_array($post)) return $html;
    $viewer = $payload['viewer'] ?? null;
    $html = coin_render_body($html, $post, is_array($viewer) ? $viewer : null);
    return coin_best_answer_on_post($html, $post);
});

// 列表标题前的小徽标
Hook::on('thread.badges', static function (string $html, array $payload): string {
    return coin_badges($html, $payload);
});

// 楼层操作条：悬赏主题里给楼主一个「采纳」
Hook::on('post.actions', static function (string $html, array $payload): string {
    return coin_post_actions($html, $payload);
});

// 首帖下方：悬赏状态条 / 楼主发布悬赏的入口
Hook::on('thread.after_first', static function (string $html, array $payload): string {
    return coin_first_post_block($html, $payload);
});

// 编辑器：正文下方插入「付费可见内容」区块（价格 + 正文 + 插图/附件）
Hook::on('editor.after', static function (string $html, array $p): string {
    if (($p['name'] ?? '') !== 'content') return $html;
    $html .= coin_editor_panel((string) ($p['md'] ?? ''), (int) ($p['forum_id'] ?? 0));
    if (($p['context'] ?? '') === 'thread.create') {
        $html .= coin_thread_bounty_panel((int) ($p['forum_id'] ?? 0));
    }
    return $html;
}, 5);

// 编辑器回填：已存的付费段不显示裸标记，收成一行提示（正文内容在下方区块里编辑）
Hook::on('editor.value', static function (string $md, array $p): string {
    if (($p['name'] ?? '') !== 'content') return $md;
    return coin_editor_md($md);
}, 5);

// 落库前：把区块内容拼成 [pay=N]…[/pay]（原地替换，编辑时位置不漂移）
Hook::on('content.before_save', static function (string $md, array $payload): string {
    // 版块限制在插件里统一判：发主题给 forum_id、回帖给 thread_id、编辑给 post_id
    $forumId = coin_payload_forum($payload);
    $postId = (int) ($payload['post_id'] ?? 0);
    $md = coin_merge_pay($md, $forumId);
    // 创建、回复、编辑和 AI 接口都会经过这里。畸形标记在这一步直接拒绝，
    // 不创建收费记录，也不允许把未闭合的付费正文当作普通内容落库。
    $editingExisting = $postId > 0 && coin_price_of($postId) !== null;
    coin_validate_pay_markup($md, $editingExisting, $forumId);
    // 新主题同步悬赏：输入来自 createThread 保存到钩子 payload 的 $in，
    // 不直接信任模板字段；余额、开关、版块、审核状态在此提前校验。
    if ($postId === 0 && isset($payload['input']) && is_array($payload['input'])) {
        coin_validate_thread_bounty_create((array) ($payload['user'] ?? []), $forumId, $payload['input']);
    }
    // 编辑已有帖子（post_id > 0）时同步收费记录：改价要生效，删掉付费段要撤掉门。
    // 发新帖时 post_id 是 0，交给 post.created 去建，避免刚建就重复写。
    if ($postId > 0) {
        coin_sync_paywall_edit($postId, $md);
    }
    return $md;
}, 5);

// 附件下载：付费段里的图片/附件，未解锁一律按不存在处理。
// 正文层已经把付费段换成付费门了，但 ?id=5 是可枚举的，必须在下载时再判一次。
Hook::on('attachment.download', static function (bool $allow, array $p): bool {
    return coin_guard_attachment($allow, $p);
}, 5);
