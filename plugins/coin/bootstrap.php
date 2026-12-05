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
    return coin_render_body($html, $post, is_array($viewer) ? $viewer : null);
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
    return $html . coin_editor_panel((string) ($p['md'] ?? ''), (int) ($p['forum_id'] ?? 0));
}, 5);

// 编辑器回填：已存的付费段不显示裸标记，收成一行提示（正文内容在下方区块里编辑）
Hook::on('editor.value', static function (string $md, array $p): string {
    if (($p['name'] ?? '') !== 'content') return $md;
    return coin_editor_md($md);
}, 5);

// 落库前：把区块内容拼成 [pay=N]…[/pay]（原地替换，编辑时位置不漂移）
Hook::on('content.before_save', static function (string $md, array $p): string {
    // 版块限制在插件里统一判：发主题给 forum_id、回帖给 thread_id、编辑给 post_id
    $md = coin_merge_pay($md, coin_payload_forum($p));
    // 编辑已有帖子（post_id > 0）时同步收费记录：改价要生效，删掉付费段要撤掉门。
    // 发新帖时 post_id 是 0，交给 post.created 去建，避免刚建就重复写。
    $postId = (int) ($p['post_id'] ?? 0);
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
