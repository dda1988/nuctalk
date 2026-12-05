<?php
/**
 * 插件启动：建表 + 挂首页插槽。
 * 停用后 index.php 不再 require 本文件，钩子不生效，首页自然恢复原样。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/lib.php';

hero_install();

\Core\Hook::on('home.above', static fn (string $html): string => $html . hero_render());
