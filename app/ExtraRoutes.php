<?php
/**
 * 路由处理器加载入口；具体处理器按业务域拆分在相邻目录。
 */
declare(strict_types=1);

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

require __DIR__ . '/routes/plugins.php';
require __DIR__ . '/routes/discovery.php';
require __DIR__ . '/routes/attachments.php';
require __DIR__ . '/routes/social.php';
require __DIR__ . '/routes/account.php';
