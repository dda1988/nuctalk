<?php
/** Front route group: utilities.php */
declare(strict_types=1);

use Core\Auth;
use Core\DB;
use Core\Perm;
use Core\Util;
use Core\View;
if (! defined('NUCTALK_ROOT')) { http_response_code(404); exit; }
if (! in_array($route, ['user.forgot','user.reset','user.sessions','captcha','avatar.serve','announcement.dismiss','avatar.letter','brand','emoji','plugin.asset','rss','sitemap','robots'], true)) return;
switch ($route) {
    case 'user.forgot':
        require __DIR__ . '/../ExtraRoutes.php';
        routeForgot($me, $view);
        break;
    case 'user.reset':
        require __DIR__ . '/../ExtraRoutes.php';
        routeReset($me, $view);
        break;
    case 'user.sessions':
        require __DIR__ . '/../ExtraRoutes.php';
        routeSessions($me, $view);
        break;

    // ---------- 验证码图片 / 上传头像回放 ----------
    case 'captcha':
        \Core\Captcha::png((string) Util::get('s', 'login'));
        break;
    case 'avatar.serve':
        \Core\Avatar::serve((string) Util::get('k', ''));
        break;
    case 'announcement.dismiss':
        // 站点公告右上角的「×」：记在会话里，本次登录期间不再重复弹。
        // 退出登录会销毁会话，下次登录会重新出现；站长改了公告文字，key 变化后也会重新出现。
        $k = (string) Util::get('k', '');
        if (preg_match('/^[a-f0-9]{12}$/', $k)) {
            $_SESSION['ann_dismissed'] = $k;
        }
        http_response_code(204);
        exit;
    case 'avatar.letter':
        // 默认头像：名字首字。实时生成 SVG，不占磁盘、不用缩略图
        \Core\Avatar::serveLetter((string) Util::get('u', ''));
        break;
    case 'brand':
        // 站点 Logo / favicon 输出（设置里存的是文件名，见 Core\Branding）
        \Core\Branding::serve((string) Util::get('k', ''));
        break;
    case 'emoji':
        // 自托管表情 SVG（Twemoji，CC-BY 4.0；随包、无外部请求；长缓存）
        \Core\Emoji::serve((string) Util::get('c', ''));
        break;
    case 'plugin.asset':
        // 插件上传的公开素材（首页轮播图等）。data/ 整体禁读，所以走这里输出。
        \Core\Plugin::serveAsset((string) Util::get('slug', ''), (string) Util::get('k', ''));
        break;
    case 'rss':
        require __DIR__ . '/../ExtraRoutes.php';
        routeRss();
        break;
    case 'sitemap':
        require __DIR__ . '/../ExtraRoutes.php';
        routeSitemap();
        break;
    case 'robots':
        require __DIR__ . '/../ExtraRoutes.php';
        routeRobots();
        break;

    // ---------- 后台 ----------
}
$routeHandled = true;