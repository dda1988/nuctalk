<?php
/**
 * 视频嵌入（目前支持 B 站）—— 插件启动与挂钩。
 *
 * 设计要点：
 *  - 正文库（content_md / content_html）始终只存用户原样贴的链接，
 *    播放器是在「输出楼层正文」时现算的（post.body 钩子）。
 *    这样停用插件旧帖自动退回普通链接，换封面尺寸 / 弹幕开关也对历史帖生效。
 *  - 挂在 post.body 而不是 content.render：post.body 在「回复可见」「付费内容」
 *    两道闸门之后执行，未解锁的人看不到也拿不到播放器。
 *  - 不改核心、不建表、无数据库迁移；停用后钩子自然失效。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/lib.php';

// 楼层正文：把单独的 B 站链接渲染成封面卡片（优先级 20，确保排在付费门等前置钩子之后）
\Core\Hook::on('post.body', static function (string $html, array $payload): string {
    $post = $payload['post'] ?? null;
    if (! is_array($post) || $html === '') return $html;
    return ve_render_body($html, $post);
}, 20);

// 编辑器下方：「插入 B 站视频」面板
\Core\Hook::on('editor.after', static function (string $html, array $p): string {
    if (($p['name'] ?? '') !== 'content') return $html;
    return $html . ve_editor_panel((int) ($p['forum_id'] ?? 0));
}, 5);

// 全站前台样式与脚本（很小；只有启用插件才输出）
\Core\Hook::on('layout.before_footer', static function (string $html): string {
    return $html . ve_frontend_assets();
});
