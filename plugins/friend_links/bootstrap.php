<?php
/**
 * 友情链接启动：建表 + 页脚插槽。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/lib.php';

links_install();

\Core\Hook::on('layout.before_footer', static fn (string $html): string => $html . links_footer());
