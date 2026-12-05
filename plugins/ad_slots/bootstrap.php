<?php
/**
 * 广告位插件启动：建表 + 把四个版式插槽接上。
 * 插件停用后 index.php 不会再 require 这个文件，钩子自然不生效，前台也就没有广告。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/lib.php';

ads_install();

\Core\Hook::on('layout.after_header', static fn (string $html): string => $html . ads_render('top'));
\Core\Hook::on('forum.above_list', static fn (string $html): string => $html . ads_render('list'));
\Core\Hook::on('thread.after_first', static fn (string $html): string => $html . ads_render('thread'));
\Core\Hook::on('layout.before_footer', static fn (string $html): string => $html . ads_render('footer'));
