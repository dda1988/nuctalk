<?php

declare(strict_types=1);

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

use Core\Auth;
use Core\DB;
use Core\Util;
use Core\View;
use Core\Perm;
use Core\Throttle;



/** 插件前台页面：plugins/<slug>/page.php 返回一个可调用函数，接收 ($me, $view) */
function routePluginPage(?array $me, View $view): void
{
    $slug = (string) preg_replace('/[^a-zA-Z0-9_-]/', '', (string) Util::get('slug', ''));
    $plugins = \Core\Plugin::all();
    $p = $plugins[$slug] ?? null;
    if (! $p || ! $p['enabled']) {
        Util::abort(404, '页面不存在');
    }
    $file = NUCTALK_ROOT . '/plugins/' . $slug . '/page.php';
    if (! is_file($file)) {
        Util::abort(404, '页面不存在');
    }
    $fn = require $file;
    if (! is_callable($fn)) {
        Util::abort(500, '插件页面损坏');
    }
    $fn($me, $view);
}
