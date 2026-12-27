<?php
/**
 * 路由处理器加载入口；具体处理器按业务域拆分在相邻目录。
 */
declare(strict_types=1);

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

require __DIR__ . '/admin/guards.php';
require __DIR__ . '/admin/dashboard.php';
require __DIR__ . '/admin/forums.php';
require __DIR__ . '/admin/users.php';
require __DIR__ . '/admin/settings.php';
require __DIR__ . '/admin/moderation.php';
require __DIR__ . '/admin/maintenance.php';
require __DIR__ . '/admin/plugins.php';
