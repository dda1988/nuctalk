<?php
/** Front route group: social.php */
declare(strict_types=1);

use Core\Auth;
use Core\DB;
use Core\Perm;
use Core\Util;
use Core\View;
if (! defined('NUCTALK_ROOT')) { http_response_code(404); exit; }
if (! in_array($route, ['post.report','favorite.toggle','favorites','messages','message.view','message.send','thread.subscribe','thread.vote','thread.poll_close','user.block','drafts','attachment.upload','attachment.upload_url','attachment.download','attachment.delete','following'], true)) return;
switch ($route) {
    case 'post.report':
        require __DIR__ . '/../ExtraRoutes.php';
        routeReport($me, $view);
        break;
    case 'favorite.toggle':
        require __DIR__ . '/../ExtraRoutes.php';
        routeFavorite($me);
        break;
    case 'favorites':
        require __DIR__ . '/../ExtraRoutes.php';
        routeFavorites($me, $view);
        break;
    case 'messages':
        require __DIR__ . '/../ExtraRoutes.php';
        routeMessages($me, $view);
        break;
    case 'message.view':
        require __DIR__ . '/../ExtraRoutes.php';
        routeMessageView($me, $view);
        break;
    case 'message.send':
        // 全站禁言期间不能发新私信（本版禁言不影响私信）
        if ($me) {
            try {
                \App\Penalty::assertCanPost($me);
            } catch (\Throwable $e) {
                Util::flash($e->getMessage(), 'warn');
                Util::redirect('index.php?r=messages');
            }
        }
        require __DIR__ . '/../ExtraRoutes.php';
        routeMessageSend($me);
        break;
    case 'thread.subscribe':
        require __DIR__ . '/../ExtraRoutes.php';
        routeSubscribe($me);
        break;
    case 'thread.vote':
        $me = Auth::requireLogin();
        // 全站禁言期间不能投票（投票也是公开表达）
        try {
            \App\Penalty::assertCanPost($me);
        } catch (\Throwable $e) {
            Util::flash($e->getMessage(), 'warn');
            $back = (int) (DB::scalar('SELECT thread_id FROM polls WHERE id = ?', [(int) Util::post('poll_id', 0)]) ?? 0);
            Util::redirect($back > 0 ? 'index.php?r=thread.view&id=' . $back : 'index.php');
        }
        $pollId = (int) Util::post('poll_id', 0);
        $options = $_POST['options'] ?? [];
        $result = \App\Feature::vote($pollId, (array) $options, (int) $me['id']);
        if ($result === 'ok') {
            Util::flash('投票成功');
        } else {
            Util::flash($result);
        }
        $pollRow = DB::one('SELECT thread_id FROM polls WHERE id = ?', [$pollId]);
        Util::redirect('index.php?r=thread.view&id=' . (int) ($pollRow['thread_id'] ?? 0));
    case 'thread.poll_close':
        $me = Auth::requireLogin();
        if (! Util::isPost()) Util::redirect('index.php');
        $pollId = (int) Util::post('poll_id', 0);
        $result = \App\Feature::closePoll($pollId, $me);
        Util::flash($result === 'ok' ? '投票已结束' : $result, $result === 'ok' ? 'ok' : 'err');
        $pollRow = DB::one('SELECT thread_id FROM polls WHERE id = ?', [$pollId]);
        Util::redirect('index.php?r=thread.view&id=' . (int) ($pollRow['thread_id'] ?? 0));
        break;
    case 'user.block':
        require __DIR__ . '/../ExtraRoutes.php';
        routeBlock($me);
        break;
    case 'drafts':
        require __DIR__ . '/../ExtraRoutes.php';
        routeDrafts($me, $view);
        break;
    case 'attachment.upload':
        require __DIR__ . '/../ExtraRoutes.php';
        routeUpload($me);
        break;
    case 'attachment.upload_url':
        // 外链图片抓取转存（编辑器插入图片地址 / 粘贴清洗）：服务端抓取，避免跨域与防盗链
        require __DIR__ . '/../ExtraRoutes.php';
        routeUploadUrl($me);
        break;
    case 'attachment.download':
        require __DIR__ . '/../ExtraRoutes.php';
        routeAttachmentDownload();
        break;
    case 'attachment.delete':
        require __DIR__ . '/../ExtraRoutes.php';
        routeAttachmentDelete($me);
        break;
    case 'following':
        require __DIR__ . '/../ExtraRoutes.php';
        routeFollowing($me, $view);
        break;
}
$routeHandled = true;