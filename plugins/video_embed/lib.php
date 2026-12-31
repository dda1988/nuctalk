<?php
/**
 * 视频嵌入插件入口：统一加载各子模块。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/lib/config.php';
require_once __DIR__ . '/lib/parse.php';
require_once __DIR__ . '/lib/fetch.php';
require_once __DIR__ . '/lib/render.php';
require_once __DIR__ . '/lib/editor.php';
