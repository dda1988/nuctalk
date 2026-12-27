<?php
/** Front route group: admin.php */
declare(strict_types=1);

use Core\Auth;
use Core\DB;
use Core\Perm;
use Core\Util;
use Core\View;
if (! defined('NUCTALK_ROOT')) { http_response_code(404); exit; }
if (! in_array($route, ['admin','admin.dashboard','admin.forums','admin.users','admin.groups','admin.words','admin.settings','admin.nav','admin.update','admin.audit','admin.moderation','admin.content','admin.recycle','admin.reports','admin.events','admin.maintenance','admin.plugins','admin.plugin','plugin.page'], true)) return;
switch ($route) {
    case 'admin':
    case 'admin.dashboard':
        require __DIR__ . '/../admin_routes.php';
        adminDashboard($me, $view);
        break;
    case 'admin.forums':
        require __DIR__ . '/../admin_routes.php';
        adminForums($me, $view);
        break;
    case 'admin.users':
        require __DIR__ . '/../admin_routes.php';
        adminUsers($me, $view);
        break;
    case 'admin.groups':
        require __DIR__ . '/../admin_routes.php';
        adminGroups($me, $view);
        break;
    case 'admin.words':
        require __DIR__ . '/../admin_routes.php';
        adminWords($me, $view);
        break;
    case 'admin.settings':
        require __DIR__ . '/../admin_routes.php';
        adminSettings($me, $view);
        break;
    case 'admin.nav':
        require __DIR__ . '/../admin_routes.php';
        adminNav($me, $view);
        break;
    case 'admin.update':
        require __DIR__ . '/../admin_routes.php';
        adminUpdate($me, $view);
        break;
    case 'admin.audit':
        require __DIR__ . '/../admin_routes.php';
        adminAudit($me, $view);
        break;
    case 'admin.moderation':
        require __DIR__ . '/../admin_routes.php';
        adminModeration($me, $view);
        break;
    case 'admin.content':
        require __DIR__ . '/../admin_routes.php';
        adminContent($me, $view);
        break;
    case 'admin.recycle':
        require __DIR__ . '/../admin_routes.php';
        adminRecycle($me, $view);
        break;
    case 'admin.reports':
        require __DIR__ . '/../admin_routes.php';
        adminReports($me, $view);
        break;
    case 'admin.events':
        require __DIR__ . '/../admin_routes.php';
        adminEvents($me, $view);
        break;
    case 'admin.maintenance':
        require __DIR__ . '/../admin_routes.php';
        adminMaintenance($me, $view);
        break;
    case 'admin.plugins':
        require __DIR__ . '/../admin_routes.php';
        adminPlugins($me, $view);
        break;
    case 'admin.plugin':
        require __DIR__ . '/../admin_routes.php';
        adminPlugin($me, $view);
        break;
    case 'plugin.page':
        require __DIR__ . '/../ExtraRoutes.php';
        routePluginPage($me, $view);
        break;
}
$routeHandled = true;