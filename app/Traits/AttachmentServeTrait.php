<?php

declare(strict_types=1);

namespace App\Traits;

use App\Attachment;
use App\Hide;
use App\Search;
use Core\Env;
use Core\FileType;
use Core\Icon;
use Core\Migrator;
use Core\Storage;
use Core\Watermark;
use App\Backup;
use App\Favorites;
use App\Feature;
use App\Forum;
use App\Group;
use App\Message;
use App\MoveRequest;
use App\Penalty;
use App\User;
use Core\Auth;
use Core\DB;
use Core\Hook;
use Core\Mailer;
use Core\Markdown;
use Core\Perm;
use Core\Schema;
use Core\Throttle;
use Core\Util;
use Core\View;

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

trait AttachmentServeTrait
{


    /**
     * 输出附件。
     *
     * 附件是「帖子内容的一部分」，必须跟着帖子一起做权限判断：
     *   - 已挂到楼层的：帖子/主题必须可见（未发布、已删除、隐藏楼层只给作者与管理人员）
     *   - 还要过版块权限（禁止访问的版块、游客无权查看的版块一律 404）
     *   - 还没挂到楼层的临时上传：只有上传者本人或管理员能取
     * 之前这里只按 id 取文件，任何登录用户改一下 URL 里的数字就能把别的版块、
     * 待审主题甚至别人的临时附件全部下载走。
     */
    public static function serve(int $id, ?array $me): void
    {
        $att = DB::one('SELECT * FROM attachments WHERE id = ?', [$id]);
        if (! $att) {
            http_response_code(404);
            exit('文件不存在');
        }

        // 选文件：默认给展示版（小图），&orig=1 给原图。
        // 这里只决定「读哪个文件」，权限判断一行没动 —— 展示版和原图走的是同一套校验，
        // 不可能出现「换成小图就绕过权限」这种事。
        $origPath = self::dir() . '/' . $att['storage_key'];
        $useOrig = isset($_GET['orig']) && (string) $_GET['orig'] === '1';
        $optKey = (string) ($att['opt_key'] ?? '');
        $optPath = $optKey !== '' ? self::dir() . '/' . $optKey : '';

        // 对象存储：只对「确认归档成功」的行发直链。
        // 不能拿「key 有值」当判据 —— 上传失败时 key 可能已经写库，
        // 那样会 302 到一个不存在的对象，用户看到的是裂图，比留在本地读糟得多。
        $remoteReady = (string) ($att['remote_state'] ?? '') === 'done';
        $remoteOrigKey = $remoteReady ? (string) ($att['remote_key'] ?? '') : '';
        $remoteOptKey = $remoteReady ? (string) ($att['remote_opt_key'] ?? '') : '';

        // 展示版能不能用：本地有文件，或者远端有对象。
        // 后半句是 all 档的前提 —— 那种档位下本地展示版已经删了，
        // 只看 is_file 的话会退回原图，展示版省下来的带宽就白省了。
        $useOpt = ! $useOrig && $optKey !== '' && (is_file($optPath) || $remoteOptKey !== '');
        // 老浏览器不认识 WebP：宁可多发原图，也不要给一张破图
        if ($useOpt && strtolower((string) ($att['opt_mime'] ?? '')) === 'image/webp') {
            $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
            if ($accept !== '' && ! str_contains($accept, 'image/webp')) {
                $useOpt = false;
            }
        }
        $path = $useOpt ? $optPath : $origPath;
        $mime = $useOpt ? (string) $att['opt_mime'] : (string) $att['mime'];

        $uid = (int) ($me['id'] ?? 0);
        $isAdmin = $me && \Core\Perm::can($me, 'admin.content');

        if ((int) $att['post_id'] > 0) {
            $ctx = DB::one(
                'SELECT p.status AS post_status, p.user_id AS post_user, p.deleted_at AS post_deleted,
                        t.forum_id, t.status AS thread_status, t.user_id AS thread_user, t.deleted_at AS thread_deleted
                 FROM posts p JOIN threads t ON t.id = p.thread_id
                 WHERE p.id = ?',
                [(int) $att['post_id']]
            );
            if (! $ctx) {
                http_response_code(404);
                exit('文件不存在');
            }
            if ($ctx['post_deleted'] || $ctx['thread_deleted']) {
                if (! $isAdmin) {
                    http_response_code(404);
                    exit('文件不存在');
                }
            } else {
                $canReview = $me && (\Core\Perm::can($me, 'moderation.queue', (int) $ctx['forum_id']) || $isAdmin);
                $isAuthor = $uid > 0 && (
                    $uid === (int) $att['user_id']
                    || $uid === (int) $ctx['post_user']
                    || $uid === (int) $ctx['thread_user']
                );
                $visible = (string) $ctx['post_status'] === 'published'
                    && (string) $ctx['thread_status'] === 'published';
                if (! $visible && ! $isAuthor && ! $canReview) {
                    http_response_code(404);
                    exit('文件不存在');
                }
                // 版块可见性：被禁止的组 / 没 forum.view 权限一律按不存在处理
                if (! \Core\Perm::can($me, 'forum.view', (int) $ctx['forum_id'])) {
                    http_response_code(404);
                    exit('文件不存在');
                }
                if (\App\Forum::blocked($me, (int) $ctx['forum_id'])) {
                    http_response_code(404);
                    exit('文件不存在');
                }
            }
        } elseif (! $isAdmin && ($uid <= 0 || $uid !== (int) $att['user_id'])) {
            // 临时上传（还没发出去）：属于上传者的私有文件
            http_response_code(404);
            exit('文件不存在');
        }

        // 插件扩展点：附件是否允许当前访客下载。
        // 上面判的是「这个楼层能不能看」，判不到「楼层里的这一段能不能看」：
        // 例如付费内容把正文换成付费门之后，图片/附件的 URL 仍是可以枚举的
        // （?id=1、2、3…），不在这里再问一次插件，付费附件等于公开。
        if (\Core\Hook::apply('attachment.download', true, ['attachment' => $att, 'viewer' => $me]) === false) {
            http_response_code(404);
            exit('文件不存在');
        }

        // 对象存储直链：放在权限与付费闸门之后 —— 否则付费内容里的图会被直接公开。
        // 用 302 不用 301：301 会被浏览器长期缓存，将来换域名/换桶收不回来。
        // max-age 600 让同一张图十分钟内不再打 PHP；省下的是图片字节，请求本身仍会到这里。
        $remoteKey = $useOpt ? $remoteOptKey : $remoteOrigKey;
        if ($remoteKey !== '') {
            $url = \Core\Storage::url($remoteKey);
            if ($url !== null) {
                DB::run('UPDATE attachments SET download_count = download_count + 1 WHERE id = ?', [$id]);
                header('Cache-Control: private, max-age=600');
                header('Location: ' . $url, true, 302);
                exit;
            }
        }

        // 本地兜底。先把「选中的那份其实不在」的情况纠正过来，再判 404：
        // 展示版没了就发原图，原图没了就用展示版 —— 手里明明有一份，没有理由报丢失。
        if ($useOpt && ! is_file($optPath) && is_file($origPath)) {
            $useOpt = false;
            $path = $origPath;
            $mime = (string) $att['mime'];
        } elseif (! $useOpt && ! is_file($origPath) && $optPath !== '' && is_file($optPath)) {
            $useOpt = true;
            $path = $optPath;
            $mime = (string) $att['opt_mime'];
        }

        if (! is_file($path)) {
            http_response_code(404);
            exit('文件已丢失');
        }

        DB::run('UPDATE attachments SET download_count = download_count + 1 WHERE id = ?', [$id]);
        // 只回放白名单内的 MIME；其余一律按二进制流下载，避免把上传内容当页面渲染
        $known = in_array($mime, array_column(self::MAP, 0), true);
        $safeMime = $known ? $mime : 'application/octet-stream';
        $disposition = str_starts_with($safeMime, 'image/') || $safeMime === 'application/pdf' ? 'inline' : 'attachment';
        header('Content-Type: ' . $safeMime);
        header('X-Content-Type-Options: nosniff');
        header('Content-Security-Policy: default-src \'none\'; img-src \'self\'; style-src \'unsafe-inline\'');
        header('Content-Disposition: ' . $disposition . '; filename="' . rawurlencode($att['original_name']) . '"');
        // 同一张图被反复打开很常见，让浏览器本地留一天。
        // 必须是 private：附件带权限，public 会让中间代理把内容缓存给别的访客。
        if ($useOpt) {
            header('Cache-Control: private, max-age=86400');
        }
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }



    public static function byPost(int $postId): array
    {
        return DB::all('SELECT id, original_name, mime, size_bytes, width, height FROM attachments WHERE post_id = ? ORDER BY id', [$postId]);
    }



    /**
     * 删除一条附件记录，并在确认没有其它记录共用时清理本地文件、通知插件清理云端副本。
     * 权限由调用方校验（编辑帖子的附件由 Forum::removePostAttachment 统一处理）。
     *
     * @return array{id:int, post_id:int, name:string, files:int, freed:int}|null
     */
    public static function remove(int $id): ?array
    {
        $att = DB::one('SELECT * FROM attachments WHERE id = ?', [$id]);
        if (! $att) {
            return null;
        }
        DB::run('DELETE FROM attachments WHERE id = ?', [$id]);
        $files = 0;
        $freed = 0;
        $key = (string) $att['storage_key'];
        if ((int) DB::scalar('SELECT COUNT(*) FROM attachments WHERE storage_key = ?', [$key]) === 0) {
            $path = self::dir() . '/' . $key;
            if (is_file($path) && @unlink($path)) {
                $files++;
                $freed += (int) $att['size_bytes'];
            }
        }
        $optKey = (string) ($att['opt_key'] ?? '');
        if ($optKey !== '' && (int) DB::scalar('SELECT COUNT(*) FROM attachments WHERE opt_key = ?', [$optKey]) === 0) {
            $optPath = self::dir() . '/' . $optKey;
            if (is_file($optPath) && @unlink($optPath)) {
                $files++;
            }
        }
        // 云端副本：只发候选 key，引用计数由插件复核（秒传去重可能共用同一对象）
        $purge = [];
        $remoteKey = (string) ($att['remote_key'] ?? '');
        if ($remoteKey !== '' && (int) DB::scalar('SELECT COUNT(*) FROM attachments WHERE remote_key = ?', [$remoteKey]) === 0) {
            $purge[] = $remoteKey;
        }
        $remoteOpt = (string) ($att['remote_opt_key'] ?? '');
        if ($remoteOpt !== '' && $remoteOpt !== $remoteKey
            && (int) DB::scalar('SELECT COUNT(*) FROM attachments WHERE remote_opt_key = ?', [$remoteOpt]) === 0) {
            $purge[] = $remoteOpt;
        }
        self::firePurge($purge);
        return [
            'id' => $id,
            'post_id' => (int) ($att['post_id'] ?? 0),
            'name' => (string) $att['original_name'],
            'files' => $files,
            'freed' => $freed,
        ];
    }
}
