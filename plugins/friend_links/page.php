<?php
/**
 * 友情链接独立页（index.php?r=plugin.page&slug=friend_links）。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

return function (?array $me, \Core\View $view): void {
    require_once __DIR__ . '/lib.php';
    links_install();
    $rows = links_all();
    ob_start();
    include __DIR__ . '/views/page.php';
    $html = (string) ob_get_clean();
    $view->pageRaw($html, '友情链接');
};
