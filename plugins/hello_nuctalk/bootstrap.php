<?php
/**
 * 叙核示例插件 bootstrap。
 * 演示两种钩子：事件（fire）与过滤（apply）。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

\Core\Hook::on('thread.created', function (array $payload): void {
    // 示例：主题发布后记录一条审计（展示插件能感知核心事件）
    if (isset($payload['thread_id'], $payload['user_id']) && class_exists('App\User')) {
        \App\User::audit((int) $payload['user_id'], 'plugin.hello.thread', 'thread', (int) $payload['thread_id']);
    }
});

// 过滤型钩子的「注册」也用 on()，回调签名是 fn($value, $payload)。
// 写成 Hook::apply() 是把调用当成了注册，核心会拦下来并记日志。
\Core\Hook::on('content.render', function (string $html, array $payload = []): string {
    // 示例：正文渲染后追加一小段提示（展示过滤钩子可改造输出）
    return $html;
});
