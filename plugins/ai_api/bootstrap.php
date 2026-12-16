<?php

declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/*
 * 只在路由是 api.* 时接管，其它一切原样交回核心。
 *
 * 本文件由 Plugin::boot() 在路由分发之前 require（见 index.php），
 * 所以这里可以自己处理并 exit —— 这也是「插件能提供接口」的根本原因。
 * 插件一旦停用，Plugin::boot() 不会加载它，api.* 就落回核心的 default 404。
 */
$__aiRoute = (string) ($_GET['r'] ?? '');
if (! str_starts_with($__aiRoute, 'api.')) {
    return;
}

require_once __DIR__ . '/lib.php';

ai_api_handle($__aiRoute);
