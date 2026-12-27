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



function adminDashboard(?array $me, $view): void
{
    adminGuard($me);
    $stats = [
        'users' => (int) DB::scalar('SELECT COUNT(*) FROM users'),
        'threads' => (int) DB::scalar('SELECT COUNT(*) FROM threads WHERE deleted_at IS NULL'),
        'posts' => (int) DB::scalar('SELECT COUNT(*) FROM posts WHERE deleted_at IS NULL'),
        'pending' => (int) DB::scalar("SELECT COUNT(*) FROM posts WHERE status='pending'"),
    ];
    $view->adminPage('admin/dashboard', compact('stats'), '控制台');
}
