<?php

declare(strict_types=1);

namespace App;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\DB;
use Core\Schema;
use Core\Util;

/**
 * 附件：存储于 webroot 之外（data/uploads），文件名无扩展名，MIME 取自数据库，下载经鉴权。
 *
 * 允许的类型与单个文件大小上限来自后台「站点设置 → 附件上传」，
 * 站长可以按主机情况调整，不用改代码。判定顺序：
 *   1. 扩展名是否在允许列表里
 *   2. 真实 MIME 是否与扩展名匹配（图片必须能通过 getimagesize，防止改后缀的木马）
 *   3. 体积是否超限
 */
final class Attachment
{
    /**
     * 扩展名 => [规范 MIME, 允许的 finfo 结果...]
     * 办公文档在 finfo 里经常被识别成 zip 或 octet-stream，所以给多个可选值。
     */
    private const MAP = [
        'jpg' => ['image/jpeg', ['image/jpeg']],
        'jpeg' => ['image/jpeg', ['image/jpeg']],
        'png' => ['image/png', ['image/png']],
        'gif' => ['image/gif', ['image/gif']],
        'webp' => ['image/webp', ['image/webp']],
        'pdf' => ['application/pdf', ['application/pdf']],
        'zip' => ['application/zip', ['application/zip', 'application/x-zip-compressed', 'application/octet-stream']],
        'rar' => ['application/vnd.rar', ['application/vnd.rar', 'application/x-rar-compressed', 'application/octet-stream']],
        '7z' => ['application/x-7z-compressed', ['application/x-7z-compressed', 'application/octet-stream']],
        'txt' => ['text/plain', ['text/plain']],
        'md' => ['text/markdown', ['text/plain', 'text/markdown', 'text/x-markdown']],
        'csv' => ['text/csv', ['text/csv', 'text/plain']],
        'doc' => ['application/msword', ['application/msword', 'application/CDFV2', 'application/octet-stream']],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                   ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream']],
        'xls' => ['application/vnd.ms-excel', ['application/vnd.ms-excel', 'application/CDFV2', 'application/octet-stream']],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                   ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream']],
        'ppt' => ['application/vnd.ms-powerpoint', ['application/vnd.ms-powerpoint', 'application/CDFV2', 'application/octet-stream']],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation',
                   ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream']],
    ];

    /** 后台允许的扩展名（留空时的兜底） */
    public const DEFAULT_TYPES = 'jpg,jpeg,png,gif,webp,pdf,zip,txt,md,doc,docx,xls,xlsx,ppt,pptx';

    private static function dir(): string
    {
        $dir = dirname(__DIR__) . '/data/uploads';
        if (! is_dir($dir)) @mkdir($dir, 0777, true);
        return $dir;
    }

    /** 当前允许的扩展名列表 */
    public static function allowedTypes(): array
    {
        $raw = Schema::setting('upload.types', self::DEFAULT_TYPES);
        $list = array_filter(array_map('strtolower', array_map('trim', explode(',', $raw))));
        return array_values(array_intersect($list, array_keys(self::MAP)));
    }

    public static function maxBytes(): int
    {
        $mb = max(1, (int) (Schema::setting('upload.max_mb', '8') ?: 8));
        $bytes = $mb * 1024 * 1024;
        // 后台填的 8MB 遇上 php.ini 的 2MB，真正能传的只有 2MB——提示要对得上事实
        return min($bytes, \Core\Env::uploadLimit());
    }

    /** 处理上传，返回 [id] 或抛异常 */
    public static function upload(int $uid, array $file, ?int $postId = null): array
    {
        if (Schema::setting('upload.enabled', '1') !== '1') {
            throw new \InvalidArgumentException('本站已关闭附件上传');
        }
        if (! isset($file['tmp_name']) || ! is_uploaded_file($file['tmp_name'])) {
            throw new \InvalidArgumentException('没有收到文件。如果文件很大，可能是 PHP 的 upload_max_filesize / post_max_size 限制');
        }
        $err = (int) ($file['error'] ?? UPLOAD_ERR_OK);
        if ($err !== UPLOAD_ERR_OK) {
            $limit = ini_get('upload_max_filesize');
            $map = [
                UPLOAD_ERR_INI_SIZE => '文件超过服务器限制（当前 ' . $limit . '），请压缩后再传',
                UPLOAD_ERR_FORM_SIZE => '文件超过表单限制',
                UPLOAD_ERR_PARTIAL => '文件只上传了一部分，请重试',
                UPLOAD_ERR_NO_FILE => '没有选择文件',
                UPLOAD_ERR_NO_TMP_DIR => '服务器缺少临时目录',
                UPLOAD_ERR_CANT_WRITE => '服务器无法写入磁盘',
                UPLOAD_ERR_EXTENSION => '上传被服务器扩展拦截',
            ];
            throw new \InvalidArgumentException($map[$err] ?? ('上传失败，错误码 ' . $err));
        }

        // 1. 扩展名
        $original = mb_substr(basename((string) ($file['name'] ?? 'file')), 0, 255);
        $ext = strtolower((string) pathinfo($original, PATHINFO_EXTENSION));
        $allowed = self::allowedTypes();
        if ($ext === '' || ! in_array($ext, $allowed, true)) {
            throw new \InvalidArgumentException(
                '不支持 .' . ($ext !== '' ? $ext : '无扩展名') . ' 文件。允许：' . implode(' / ', $allowed)
            );
        }

        // 2. 体积（后台设置与 php.ini 取更小者）
        $maxBytes = self::maxBytes();
        if ((int) ($file['size'] ?? 0) > $maxBytes) {
            throw new \InvalidArgumentException('文件不能超过 ' . self::formatSize($maxBytes));
        }

        // 2.1 每人每天总量（滚动 24 小时）。单文件上限只能防「一次传太大」，
        //     挡不住反复上传把磁盘塞满；0 表示不限制。
        $dailyMb = max(0, (int) (Schema::setting('upload.daily_mb', '200') ?: 0));
        if ($dailyMb > 0) {
            $used = (int) DB::scalar(
                'SELECT COALESCE(SUM(size_bytes), 0) FROM attachments WHERE user_id = ? AND created_at >= ?',
                [$uid, gmdate('Y-m-d H:i:s', time() - 86400)]
            );
            if ($used + (int) ($file['size'] ?? 0) > $dailyMb * 1048576) {
                throw new \InvalidArgumentException(
                    '已超过每人每天 ' . $dailyMb . 'MB 的上传额度，请明天再试或联系管理员'
                );
            }
        }

        // 3. 真实类型
        // 识别不到类型（主机禁了 fileinfo 或 open_basedir 挡住 magic 数据库）时
        // 不能直接拒收，否则这类主机上一个文件都传不上去。改用「扩展名 + 危险内容特征」兜底。
        [$canonical, $accept] = self::MAP[$ext];
        $mime = \Core\FileType::detect($file['tmp_name']);
        if ($mime !== '') {
            if (! \Core\FileType::inList($mime, $accept)) {
                throw new \InvalidArgumentException('文件内容与扩展名不符（识别为 ' . $mime . '），已拒绝');
            }
        } else {
            // 未知类型：只认扩展名，但内容不能带脚本特征
            if (\Core\FileType::looksDangerous($file['tmp_name'], $ext)) {
                throw new \InvalidArgumentException('文件内容包含可执行代码，已拒绝');
            }
            if (str_starts_with($canonical, 'image/') && ! \Core\FileType::isImage($file['tmp_name'])) {
                throw new \InvalidArgumentException('这个图片文件无法解析，可能已损坏');
            }
            $mime = $canonical; // 记规范类型，下载时才知道怎么回放
        }
        // 图片额外校验：能被 getimagesize 解析，避免「改后缀的脚本」混进来。
        // 同时卡住像素炸弹——只验"能解析"的话，几 KB 的 20000×20000 PNG
        // 能在水印/缩略图解码时让 GD 申请数 GB 内存，比文件大小限制更容易打垮主机。
        if (str_starts_with($canonical, 'image/')) {
            $size = @getimagesize($file['tmp_name']);
            if (! $size) {
                throw new \InvalidArgumentException('这个图片文件无法解析，可能已损坏');
            }
            $pxW = (int) $size[0];
            $pxH = (int) $size[1];
            if ($pxW < 1 || $pxH < 1 || $pxW > 8000 || $pxH > 8000 || $pxW > 40000000 / $pxH) {
                throw new \InvalidArgumentException('图片尺寸过大，单边不超过 8000 像素且总像素不超过 4000 万');
            }
        }

        $sha = hash_file('sha256', $file['tmp_name']);
        $key = bin2hex(random_bytes(20)); // 无扩展名，彻底避免被当成脚本执行
        $dest = self::dir() . '/' . $key;

        // 秒传去重：同 sha 直接复用已存文件
        $existing = DB::one('SELECT storage_key FROM attachments WHERE sha256 = ?', [$sha]);
        if ($existing && is_file(self::dir() . '/' . $existing['storage_key'])) {
            $key = $existing['storage_key'];
        } elseif (! move_uploaded_file($file['tmp_name'], $dest)) {
            throw new \InvalidArgumentException('无法保存文件，请检查 data/ 权限');
        } else {
            @chmod($dest, 0644);
            // 后台开启水印时，只对图片打一次（去重共用同一份文件，不会重复叠加）
            if (str_starts_with($canonical, 'image/')) {
                \Core\Watermark::apply($dest, $canonical);
            }
        }

        $width = $height = null;
        if (str_starts_with($canonical, 'image/')) {
            $size = @getimagesize(self::dir() . '/' . $key);
            if ($size) { $width = (int) $size[0]; $height = (int) $size[1]; }
        }

        $id = DB::insert('attachments', [
            'user_id' => $uid, 'post_id' => $postId, 'storage_key' => $key,
            'original_name' => $original, 'mime' => $canonical, 'size_bytes' => (int) ($file['size'] ?? 0),
            'sha256' => $sha, 'width' => $width, 'height' => $height,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        return ['id' => $id, 'key' => $key, 'mime' => $canonical, 'name' => $original, 'width' => $width, 'height' => $height];
    }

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
        $path = self::dir() . '/' . $att['storage_key'];
        if (! is_file($path)) {
            http_response_code(404);
            exit('文件已丢失');
        }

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

        DB::run('UPDATE attachments SET download_count = download_count + 1 WHERE id = ?', [$id]);
        $mime = (string) $att['mime'];
        // 只回放白名单内的 MIME；其余一律按二进制流下载，避免把上传内容当页面渲染
        $known = in_array($mime, array_column(self::MAP, 0), true);
        $safeMime = $known ? $mime : 'application/octet-stream';
        $disposition = str_starts_with($safeMime, 'image/') || $safeMime === 'application/pdf' ? 'inline' : 'attachment';
        header('Content-Type: ' . $safeMime);
        header('X-Content-Type-Options: nosniff');
        header('Content-Security-Policy: default-src \'none\'; img-src \'self\'; style-src \'unsafe-inline\'');
        header('Content-Disposition: ' . $disposition . '; filename="' . rawurlencode($att['original_name']) . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }

    public static function byPost(int $postId): array
    {
        return DB::all('SELECT id, original_name, mime, size_bytes, width, height FROM attachments WHERE post_id = ? ORDER BY id', [$postId]);
    }

    /**
     * 把附件挂到楼层上。
     *
     * 只接受「自己的、还没挂过的」或者「已经挂在这一楼的」—— 否则同一张图被
     * 第二次提交时会被从原来的楼层抢走，原帖就变成「有图变没图」。
     * 编辑帖子时会重新提交已挂在本楼的 id，所以 post_id = 目标楼层也要放行。
     */
    public static function attachToPost(int $attId, int $postId, int $uid): void
    {
        DB::run('UPDATE attachments SET post_id = ? WHERE id = ? AND user_id = ? AND (post_id IS NULL OR post_id = ?)',
            [$postId, $attId, $uid, $postId]);
    }

    public static function formatSize(int $bytes): string
    {
        if ($bytes < 1024) return $bytes . ' B';
        if ($bytes < 1048576) return round($bytes / 1024, 1) . ' KB';
        return round($bytes / 1048576, 1) . ' MB';
    }

    /** 附件总览：数量、占用、孤立（未挂到帖子或帖子已删）数量 */
    public static function stats(): array
    {
        $row = DB::one('SELECT COUNT(*) AS c, COALESCE(SUM(size_bytes),0) AS s FROM attachments') ?: ['c' => 0, 's' => 0];
        $orphan = (int) DB::scalar('SELECT COUNT(*) FROM attachments a
                                    LEFT JOIN posts p ON p.id = a.post_id
                                    WHERE a.post_id IS NULL OR p.id IS NULL OR p.deleted_at IS NOT NULL');
        $files = 0;
        foreach ((array) glob(self::dir() . '/*') as $f) {
            if (is_file($f)) $files++;
        }
        return [
            'count' => (int) $row['c'],
            'size' => (int) $row['s'],
            'orphans' => $orphan,
            'files' => $files,
        ];
    }

    /**
     * 清理孤立附件：帖子已删除或从未挂到帖子上的附件。
     * 只删除物理文件确实属于该记录（storage_key 未被其它记录共享）时才删文件。
     * @return array{rows:int,files:int,freed:int}
     */
    public static function cleanOrphans(): array
    {
        $rows = DB::all('SELECT a.id, a.storage_key, a.size_bytes FROM attachments a
                         LEFT JOIN posts p ON p.id = a.post_id
                         WHERE a.post_id IS NULL OR p.id IS NULL OR p.deleted_at IS NOT NULL');
        $deletedRows = 0;
        $deletedFiles = 0;
        $freed = 0;
        foreach ($rows as $a) {
            $key = (string) $a['storage_key'];
            DB::run('DELETE FROM attachments WHERE id = ?', [$a['id']]);
            $deletedRows++;
            // 秒传去重会让多条记录共用一个 storage_key，确认无引用后再删文件
            $stillUsed = (int) DB::scalar('SELECT COUNT(*) FROM attachments WHERE storage_key = ?', [$key]);
            if ($stillUsed === 0) {
                $path = self::dir() . '/' . $key;
                if (is_file($path) && @unlink($path)) {
                    $deletedFiles++;
                    $freed += (int) $a['size_bytes'];
                }
            }
        }
        return ['rows' => $deletedRows, 'files' => $deletedFiles, 'freed' => $freed];
    }
}
