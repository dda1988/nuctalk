<?php
/** Front route group: discovery.php */
declare(strict_types=1);

use Core\Auth;
use Core\DB;
use Core\Perm;
use Core\Util;
use Core\View;
if (! defined('NUCTALK_ROOT')) { http_response_code(404); exit; }
if (! in_array($route, ['notifications','search','latest','hot','featured','tag.view','tags'], true)) return;
switch ($route) {
    case 'notifications':
        $me = Auth::requireLogin();
        $notes = \App\Forum::notifications((int) $me['id']);
        \App\Forum::markNotificationsRead((int) $me['id']);
        $view->page('notifications', compact('notes'), '通知');
        break;

    // ---------- 立项增强功能 ----------
    case 'search':
        require __DIR__ . '/../ExtraRoutes.php';
        routeSearch($me, $view);
        break;
    case 'latest':
    case 'hot':
    case 'featured':
        require __DIR__ . '/../ExtraRoutes.php';
        routeDiscover($route, $me, $view);
        break;
    case 'tag.view':
        require __DIR__ . '/../ExtraRoutes.php';
        routeTag($me, $view);
        break;
    case 'tags':
        require __DIR__ . '/../ExtraRoutes.php';
        routeTags($me, $view);
        break;
}
$routeHandled = true;