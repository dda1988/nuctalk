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



/** 附件上传（AJAX） */
function routeUpload(?array $me): void
{
    // 上传走 fetch，未登录时必须回 JSON，否则前端拿到登录页 HTML 只会显示「上传失败」
    if (! $me) {
        Util::json(['ok' => false, 'error' => '登录状态已失效，请刷新页面重新登录后再上传'], 401);
    }
    // 上传是最容易拿来塞满磁盘的入口：每人每小时 60 次
    $key = 'upload:' . (int) $me['id'];
    if (Throttle::tooMany($key, 60, 3600)) {
        Util::json(['ok' => false, 'error' => '上传太频繁，请稍后再试'], 429);
    }
    Throttle::hit($key, 3600);
    try {
        $att = \App\Attachment::upload((int) $me['id'], $_FILES['file'] ?? []);
        Util::json(['ok' => true, 'id' => $att['id'], 'url' => 'index.php?r=attachment.download&id=' . $att['id'], 'name' => $att['name']]);
    } catch (\Throwable $e) {
        Util::json(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}



/** 外链图片抓取转存（POST url）：与普通上传共用每人每小时 60 次的额度 */
function routeUploadUrl(?array $me): void
{
    if (! $me) {
        Util::json(['ok' => false, 'error' => '登录状态已失效，请刷新页面重新登录后再上传'], 401);
    }
    $key = 'upload:' . (int) $me['id'];
    if (Throttle::tooMany($key, 60, 3600)) {
        Util::json(['ok' => false, 'error' => '上传太频繁，请稍后再试'], 429);
    }
    Throttle::hit($key, 3600);
    try {
        $url = trim((string) Util::post('url', ''));
        if ($url === '') {
            throw new \InvalidArgumentException('请填写图片地址');
        }
        $att = \App\Attachment::uploadFromUrl((int) $me['id'], $url);
        Util::json([
            'ok' => true,
            'id' => $att['id'],
            'url' => 'index.php?r=attachment.download&id=' . $att['id'],
            'name' => $att['name'],
            'width' => $att['width'] ?? null,
            'height' => $att['height'] ?? null,
        ]);
    } catch (\Throwable $e) {
        Util::json(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}



/** 附件下载 */
function routeAttachmentDownload(): void
{
    $id = (int) Util::get('id', 0);
    \App\Attachment::serve($id, Auth::user());
}



/**
 * 移除附件（编辑页的「移除」按钮 / 临时上传的放弃）。
 * 已挂到楼层的附件：编辑权限与帖子编辑一致（作者本人或版主 / 管理员），
 * 并顺带清掉正文里对它的引用（记一次修订）；还没挂到楼层的临时附件只允许上传者或管理员移除。
 */
function routeAttachmentDelete(?array $me): void
{
    $me = Auth::requireLogin();
    if (! Util::isPost()) {
        Util::redirect('index.php');
    }
    $attId = (int) Util::post('id', 0);
    $att = DB::one('SELECT id, post_id, user_id FROM attachments WHERE id = ?', [$attId]);
    if (! $att) {
        Util::flash('附件不存在或已被移除', 'err');
        Util::redirect('index.php');
    }
    $postId = (int) ($att['post_id'] ?? 0);
    $back = $postId > 0 ? 'index.php?r=post.edit&id=' . $postId : 'index.php';
    // 带上来源页（只接受站内 post.edit 链接），移除后回到编辑页而不是跳走
    $from = (string) Util::post('from', '');
    if ($postId > 0 && preg_match('#^index\.php\?r=post\.edit&id=' . $postId . '$#', $from)) {
        $back = $from;
    }
    try {
        if ($postId > 0) {
            \App\Forum::removePostAttachment($postId, $attId, $me);
        } else {
            if ((int) $att['user_id'] !== (int) $me['id'] && ! Perm::can($me, 'admin.content')) {
                throw new \InvalidArgumentException('无权移除这个附件');
            }
            \App\Attachment::remove($attId);
        }
        Util::flash('附件已移除', 'ok');
    } catch (\Throwable $e) {
        Util::flash($e->getMessage(), 'err');
    }
    Util::redirect($back);
}
