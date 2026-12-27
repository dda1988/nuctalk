<?php

declare(strict_types=1);

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

use Core\Auth;
use Core\DB;
use Core\Perm;
use Core\Util;



/** 插件管理：启用/停用，展示可用钩子 */
function adminPlugins(?array $me, $view): void
{
    adminGuard($me, 'admin.settings');
    if (Util::isPost()) {
        $slug = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) Util::post('slug', ''));
        $enable = Util::post('act') === 'enable';
        if ($slug && \Core\Plugin::setEnabled($slug, $enable)) {
            \App\User::audit((int) $me['id'], 'plugin.' . ($enable ? 'enable' : 'disable'), 'plugin', 0);
            Util::flash($enable ? '插件已启用' : '插件已停用');
        } elseif ($slug && ! $enable && \Core\Plugin::lastError() !== '') {
            Util::flash(\Core\Plugin::lastError(), 'warn');
        }
        Util::redirect('index.php?r=admin.plugins');
    }
    $plugins = \Core\Plugin::all();
    $hooks = \Core\Plugin::HOOKS;
    $view->adminPage('admin/plugins', compact('plugins', 'hooks'), '插件管理');
}



/**
 * 插件自己的管理页：plugins/<slug>/admin.php 返回一个可调用函数。
 * 未启用、没有声明 admin、或文件缺失都当成 404，避免出现空白后台页。
 */
function adminPlugin(?array $me, $view): void
{
    adminGuard($me, 'admin.settings');
    $slug = (string) preg_replace('/[^a-zA-Z0-9_-]/', '', (string) Util::get('slug', ''));
    $plugins = \Core\Plugin::all();
    $p = $plugins[$slug] ?? null;
    if (! $p || ! $p['enabled'] || empty($p['admin'])) {
        Util::abort(404, '插件未启用或没有管理页');
    }
    $file = NUCTALK_ROOT . '/plugins/' . $slug . '/admin.php';
    if (! is_file($file)) {
        Util::abort(404, '插件没有管理页');
    }
    $fn = require $file;
    if (! is_callable($fn)) {
        Util::abort(500, '插件管理页损坏');
    }
    $fn($me, $view);
}
