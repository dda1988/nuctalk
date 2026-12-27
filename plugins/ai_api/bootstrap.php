<?php

declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/*
 * 只在路由是 api.* 时注册拦截，其它一切原样交回核心。
 *
 * 不在这里直接处理并 exit：Plugin::boot() 此时还可能继续加载其它插件。
 * 提前退出会让排在 ai_api 后面的插件（例如 coin 的正文校验钩子）没有加载，
 * API 发帖就会绕过网页发帖共用的保存规则。Plugin::boot() 会在所有插件加载完
 * 之后触发 route.intercept，此时才真正进入 API。
 */
$__aiRoute = (string) ($_GET['r'] ?? '');
if (! str_starts_with($__aiRoute, 'api.')) {
    return;
}

require_once __DIR__ . '/lib.php';

\Core\Hook::on('route.intercept', static function ($handled, array $payload): mixed {
    $route = (string) ($payload['route'] ?? '');
    if (str_starts_with($route, 'api.')) ai_api_handle($route);
    return $handled;
}, 1);
