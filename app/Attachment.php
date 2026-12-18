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

    /**
     * 展示版（opt_*）：原图不动，另存一份「长边压到上限、重编码」的小图供前台回放。
     *
     * 取舍说明（都是踩过坑才这么定的）：
     *  - 原图一律保留。任何环节出问题，后台关掉开关 + 清一次展示版就回到老行为。
     *  - GIF 跳过：GD 解码只取第一帧，动图会变成静图，比不压缩更糟。
     *  - PNG 输出 PNG：转 WebP 在调色板图上偶发黑边（透明变黑），宁可体积大一点也不出显性事故。
     *  - 处理失败一律返回 null 静默降级 —— 压缩是优化，不能变成「上传失败」的新原因。
     */
    private const OPT_EDGE_DEFAULT = 1920;

    private const OPT_QUALITY_DEFAULT = 82;

    /** 低于这个体积、且长边也没超的图不再压（已经够小，重编码只是白烧 CPU 还掉画质） */
    private const OPT_SKIP_BYTES = 409600;

    private static function dir(): string
    {
        $dir = dirname(__DIR__) . '/data/uploads';
        if (! is_dir($dir)) @mkdir($dir, 0777, true);
        return $dir;
    }

    /** 展示版功能是否可用（开关 + GD 都在） */
    private static function optEnabled(): bool
    {
        return Schema::setting('upload.optimize', '1') === '1'
            && function_exists('imagecreatefromstring')
            && function_exists('imagecreatetruecolor')
            && function_exists('imagecopyresampled');
    }

    private static function optEdge(): int
    {
        return max(800, min(4000, (int) (Schema::setting('upload.optimize_edge', (string) self::OPT_EDGE_DEFAULT) ?: self::OPT_EDGE_DEFAULT)));
    }

    private static function optQuality(): int
    {
        return max(60, min(95, (int) (Schema::setting('upload.optimize_quality', (string) self::OPT_QUALITY_DEFAULT) ?: self::OPT_QUALITY_DEFAULT)));
    }

    /**
     * 真彩色图里有没有真的透明像素（抽样 64×64 足够判断，全量遍历太慢）。
     * 只用来决定「PNG 能不能安全转 WebP」；拿不准就按「有透明」处理，宁保守。
     */
    private static function hasAlphaPixels($im): bool
    {
        $w = imagesx($im);
        $h = imagesy($im);
        if ($w < 1 || $h < 1) {
            return true;
        }
        if (! imageistruecolor($im)) {
            // 调色板图：看有没有设置透明色索引
            return imagecolortransparent($im) >= 0;
        }
        $stepX = max(1, (int) ($w / 64));
        $stepY = max(1, (int) ($h / 64));
        for ($y = 0; $y < $h; $y += $stepY) {
            for ($x = 0; $x < $w; $x += $stepX) {
                $rgba = imagecolorat($im, $x, $y);
                if ((($rgba >> 24) & 0x7F) > 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * 从已落盘的原图生成一张展示版。
     *
     * @return array{key:string,mime:string,size:int,width:int,height:int}|null
     *         无需生成（太小 / GIF / 非图片 / 无 GD / 压不动）或处理失败时返回 null
     */
    public static function makeOptimized(string $srcPath, string $mime): ?array
    {
        if (! self::optEnabled() || ! is_file($srcPath)) {
            return null;
        }
        $mime = strtolower($mime);
        // GIF 会丢动画帧；非图片无从谈起
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return null;
        }
        $info = @getimagesize($srcPath);
        if (! $info) {
            return null;
        }
        $sw = (int) $info[0];
        $sh = (int) $info[1];
        if ($sw < 1 || $sh < 1) {
            return null;
        }
        $srcBytes = (int) @filesize($srcPath);
        $edge = self::optEdge();

        // 已经够小：长边没超且体积不大，压了只会掉画质
        if ($sw <= $edge && $sh <= $edge && $srcBytes <= self::OPT_SKIP_BYTES) {
            return null;
        }
        // 解码前的最后一道内存闸。入口已限 4000 万像素，但水印可能刚解码过一次，
        // 这里再拦一遍，宁可少压一张也不让 GD 把主机内存吃光。
        if ($sw > 8000 || $sh > 8000 || $sw * $sh > 30000000) {
            return null;
        }
        // CMYK 的 JPEG 在 GD 里没有色彩管理，转出来会偏色。channels=4 即 CMYK（JPEG 无 alpha）。
        if ($mime === 'image/jpeg' && (int) ($info['channels'] ?? 0) === 4) {
            return null;
        }

        $raw = @file_get_contents($srcPath);
        if ($raw === false) {
            return null;
        }
        $im = @imagecreatefromstring($raw);
        if (! $im) {
            return null;
        }
        unset($raw);

        // 缩放比：只缩不放
        $scale = min(1.0, $edge / max($sw, $sh));
        $tw = max(1, (int) round($sw * $scale));
        $th = max(1, (int) round($sh * $scale));

        $dst = imagecreatetruecolor($tw, $th);
        if (! $dst) {
            imagedestroy($im);
            return null;
        }
        // PNG 保留透明；JPEG/WebP 填白底（否则透明区会变黑）
        if ($mime === 'image/png') {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagefilledrectangle($dst, 0, 0, $tw, $th, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        } else {
            imagefilledrectangle($dst, 0, 0, $tw, $th, imagecolorallocate($dst, 255, 255, 255));
        }
        imagecopyresampled($dst, $im, 0, 0, 0, 0, $tw, $th, $sw, $sh);
        imagedestroy($im);

        $quality = self::optQuality();
        // 输出格式：
        //  - 调色板 PNG（多为小图标）一律存 PNG，不碰；
        //  - 真彩色 PNG 且确实有透明像素 → 存 PNG，绝不冒「透明变黑」的险；
        //  - 真彩色 PNG 但不透明（论坛里最常见的截图）→ 转 WebP，画质上调几档保住文字边缘；
        //  - 其余优先 WebP，没有 imagewebp 就退 JPEG。
        // 早先「PNG 一律存 PNG」的写法实测会翻车：纯色底截图重编码后反而更大，
        // 被「压不动就不压」的保护挡下，等于这类图永远没优化过。
        if ($mime === 'image/png') {
            $outMime = (! imageistruecolor($im) || self::hasAlphaPixels($im)) ? 'image/png' : 'image/webp';
            if ($outMime === 'image/webp' && ! function_exists('imagewebp')) {
                $outMime = 'image/png'; // 没有 WebP 支持就老实存 PNG，别退成 JPEG（会把文字压花）
            }
        } elseif (function_exists('imagewebp')) {
            $outMime = 'image/webp';
        } else {
            $outMime = 'image/jpeg';
        }

        $key = bin2hex(random_bytes(20)); // 与附件同规则：无扩展名，避免被当成脚本
        $dest = self::dir() . '/' . $key;
        $ok = false;
        switch ($outMime) {
            case 'image/png':
                $ok = @imagepng($dst, $dest, 6);
                break;
            case 'image/webp':
                // 截图/线稿对压缩最敏感，比照片多给几档画质，宁可大一点也不让文字发虚
                $q = $mime === 'image/png' ? min(92, $quality + 6) : $quality;
                $ok = @imagewebp($dst, $dest, $q);
                break;
            default:
                $ok = @imagejpeg($dst, $dest, min(95, $quality + 3));
                break;
        }
        imagedestroy($dst);

        if (! $ok || ! is_file($dest)) {
            if (is_file($dest)) @unlink($dest);
            return null;
        }
        $optBytes = (int) @filesize($dest);
        // 压不动就没意义（PNG 截图常见），留着只占磁盘
        if ($optBytes <= 0 || $optBytes >= $srcBytes) {
            @unlink($dest);
            return null;
        }
        @chmod($dest, 0644);

        return [
            'key' => $key,
            'mime' => $outMime,
            'size' => $optBytes,
            'width' => $tw,
            'height' => $th,
        ];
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
    /**
     * 保存一个附件。
     *
     * $trustedLocal 给内部调用方用（目前是 AI 发帖接口：请求走 PUT + JSON，图片以 base64 传）。
     * 那种请求 PHP 不会填 $_FILES，is_uploaded_file() 必然为假，move_uploaded_file() 也搬不动。
     * 所以允许传入「调用方自己已经落到磁盘上的普通文件」，改用 realpath + is_file 校验。
     *
     * 注意这一关之后的所有判定一行都不跳：扩展名白名单、真实类型检测、脚本特征扫描、
     * 像素炸弹防护、每日额度、秒传去重、水印、展示版生成，全部照常跑。
     * 换句话说，$trustedLocal 只放宽「文件从哪来」，不放宽「文件是什么」。
     */
    public static function upload(int $uid, array $file, ?int $postId = null, bool $trustedLocal = false): array
    {
        if (Schema::setting('upload.enabled', '1') !== '1') {
            throw new \InvalidArgumentException('本站已关闭附件上传');
        }
        if ($trustedLocal) {
            $real = is_string($file['tmp_name'] ?? null) ? realpath((string) $file['tmp_name']) : false;
            if ($real === false || ! is_file($real)) {
                throw new \InvalidArgumentException('没有收到文件（临时文件不可读）');
            }
            $file['tmp_name'] = $real;
        } elseif (! isset($file['tmp_name']) || ! is_uploaded_file($file['tmp_name'])) {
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

        // 展示版的结果。opt_key 语义：
        //   NULL → 还没评估过（回填的扫描条件）
        //   ''   → 评估过、不需要（太小 / GIF / 压不动），别再算第二遍
        //   其它 → 展示版文件名
        $opt = null;
        $optEvaluated = false;

        // 秒传去重：同 sha 直接复用已存文件
        $existing = DB::one(
            'SELECT id, storage_key, opt_key, opt_mime, opt_size, opt_width, opt_height
             FROM attachments WHERE sha256 = ? ORDER BY id LIMIT 1',
            [$sha]
        );
        if ($existing && is_file(self::dir() . '/' . $existing['storage_key'])) {
            $key = (string) $existing['storage_key'];
            $existOptKey = (string) ($existing['opt_key'] ?? '');
            if ($existOptKey !== '' && is_file(self::dir() . '/' . $existOptKey)) {
                // 已经有人压过这张图，直接复用（相册里传同一张图的常见情况）
                $opt = [
                    'key' => $existOptKey,
                    'mime' => (string) $existing['opt_mime'],
                    'size' => (int) $existing['opt_size'],
                    'width' => $existing['opt_width'] !== null ? (int) $existing['opt_width'] : null,
                    'height' => $existing['opt_height'] !== null ? (int) $existing['opt_height'] : null,
                ];
            } elseif ($existing['opt_key'] === null && str_starts_with($canonical, 'image/')) {
                // 升级前的存量图：顺手补一张，并把同 sha 的记录一起补上，
                // 免得上传一张老图就重复算出好几份展示版。
                $opt = self::makeOptimized(self::dir() . '/' . $key, $canonical);
                $optEvaluated = true;
                if ($opt !== null) {
                    DB::run(
                        'UPDATE attachments SET opt_key = ?, opt_mime = ?, opt_size = ?, opt_width = ?, opt_height = ?
                         WHERE sha256 = ?',
                        [$opt['key'], $opt['mime'], $opt['size'], $opt['width'], $opt['height'], $sha]
                    );
                } else {
                    DB::run("UPDATE attachments SET opt_key = '' WHERE sha256 = ?", [$sha]);
                }
            } elseif ($existing['opt_key'] === '') {
                // 同图此前已评估为「不需要展示版」（小图 / 压不动）：新记录沿用结论。
                // 不标已评估的话新记录 opt_key 会被写成 NULL（= 待评估），
                // 维护工具「优化下一批」和设置页的待补提示会反复把它当成漏网的。
                $optEvaluated = true;
            }
        } elseif (! ($trustedLocal ? self::relocate($file['tmp_name'], $dest) : move_uploaded_file($file['tmp_name'], $dest))) {
            throw new \InvalidArgumentException('无法保存文件，请检查 data/ 权限');
        } else {
            @chmod($dest, 0644);
            // 后台开启水印时，只对图片打一次（去重共用同一份文件，不会重复叠加）
            if (str_starts_with($canonical, 'image/')) {
                \Core\Watermark::apply($dest, $canonical);
                // 展示版从「打完水印的原图」缩，所以原图和展示版的水印一致
                $opt = self::makeOptimized($dest, $canonical);
                $optEvaluated = true;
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
            'opt_key' => $opt !== null ? $opt['key'] : ($optEvaluated ? '' : null),
            'opt_mime' => $opt['mime'] ?? null,
            'opt_size' => $opt['size'] ?? null,
            'opt_width' => $opt['width'] ?? null,
            'opt_height' => $opt['height'] ?? null,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        return ['id' => $id, 'key' => $key, 'mime' => $canonical, 'name' => $original, 'width' => $width, 'height' => $height];
    }

    /**
     * 从外链地址抓取一张图片并转存为站内附件（编辑器「插入图片地址」与粘贴转存用）。
     *
     * 走的是和普通上传完全相同的 upload()：真实类型检测、像素炸弹防护、水印、展示版、
     * 秒传去重、每日额度一行不跳，因此图床插件的归档（attachment 行 + thread.settled）
     * 也自动兼容。这里只多做两件事：安全地把 URL 抓下来、按真实图片类型补扩展名。
     *
     * SSRF 防护：只允许 http/https、默认端口 80/443；解析出的所有地址必须是公网 IP
     * （拒绝内网/回环/链路本地/保留段）；连接时把域名钉到已校验的 IP 上，防 DNS 重绑定；
     * 手动跟随最多 3 次重定向，每一跳重新校验；限制体积与超时。
     */
    public static function uploadFromUrl(int $uid, string $url, ?int $postId = null): array
    {
        if (Schema::setting('upload.enabled', '1') !== '1') {
            throw new \InvalidArgumentException('本站已关闭附件上传');
        }
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($url === '' || strlen($url) > 2048) {
            throw new \InvalidArgumentException('图片地址无效');
        }
        $maxBytes = self::maxBytes();
        $tmp = self::fetchRemoteImage($url, $maxBytes);
        try {
            $info = @getimagesize($tmp);
            if (! $info || empty($info[2])) {
                throw new \InvalidArgumentException('这个地址返回的不是可识别的图片');
            }
            $typeMap = [
                IMAGETYPE_JPEG => 'jpg',
                IMAGETYPE_PNG => 'png',
                IMAGETYPE_GIF => 'gif',
                IMAGETYPE_WEBP => 'webp',
            ];
            $ext = $typeMap[(int) $info[2]] ?? '';
            if ($ext === '' || ! in_array($ext, self::allowedTypes(), true)) {
                throw new \InvalidArgumentException('该图片格式不支持转存（仅支持 JPG / PNG / GIF / WebP）');
            }
            $name = 'remote-' . substr(sha1($url), 0, 10) . '.' . $ext;
            return self::upload($uid, [
                'name' => $name,
                'tmp_name' => $tmp,
                'size' => (int) filesize($tmp),
                'error' => UPLOAD_ERR_OK,
            ], $postId, true);
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /** 抓取远程图片到临时文件，返回路径（失败抛异常）。 */
    private static function fetchRemoteImage(string $url, int $maxBytes): string
    {
        $current = $url;
        for ($hop = 0; $hop <= 3; $hop++) {
            $parts = @parse_url($current);
            if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
                throw new \InvalidArgumentException('图片地址格式不正确');
            }
            $scheme = strtolower((string) $parts['scheme']);
            if ($scheme !== 'http' && $scheme !== 'https') {
                throw new \InvalidArgumentException('仅支持 http / https 图片地址');
            }
            if (isset($parts['user']) || isset($parts['pass'])) {
                throw new \InvalidArgumentException('图片地址不能包含账号信息');
            }
            $host = strtolower(trim((string) $parts['host']));
            if ($host === '' || ! preg_match('/^[a-z0-9.\-:\[\]]+$/i', $host)) {
                throw new \InvalidArgumentException('图片地址的主机名无效');
            }
            $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
            if ($port !== 80 && $port !== 443) {
                throw new \InvalidArgumentException('只支持 80 / 443 端口的图片地址');
            }
            $ip = self::resolvePublicIp($host);
            $target = (string) ($parts['path'] ?? '/');
            if ($target === '') $target = '/';
            if (isset($parts['query']) && $parts['query'] !== '') $target .= '?' . $parts['query'];
            if (preg_match('/[\r\n\x00]/', $target)) {
                throw new \InvalidArgumentException('图片地址包含非法字符');
            }

            $res = function_exists('curl_init')
                ? self::httpGetCurl($ip, $host, $port, $scheme, $target, $maxBytes)
                : self::httpGetStream($ip, $host, $port, $scheme, $target, $maxBytes);
            if ($res['file'] !== '') {
                @unlink($res['file']);
            }
            $status = (int) $res['status'];
            if (in_array($status, [301, 302, 303, 307, 308], true) && ! empty($res['location'])) {
                $current = self::absoluteUrl($current, (string) $res['location']);
                continue;
            }
            if ($status === 413) {
                throw new \InvalidArgumentException('远程图片超过大小限制');
            }
            if ($status !== 200) {
                throw new \InvalidArgumentException('远程图片抓取失败（HTTP ' . $status . '）');
            }
            if ($res['file'] === '' || ! is_file($res['file']) || filesize($res['file']) === 0) {
                throw new \InvalidArgumentException('远程图片内容为空');
            }
            // 明确是网页/脚本类型直接拒绝，不必等 getimagesize；图片类型或未声明交给后续真实类型检测
            $ct = strtolower(trim(explode(';', (string) ($res['content_type'] ?? ''))[0]));
            if ($ct !== '' && ! str_starts_with($ct, 'image/') && ! in_array($ct, ['application/octet-stream', 'binary/octet-stream'], true)) {
                throw new \InvalidArgumentException('这个地址不是图片（' . $ct . '）');
            }
            return $res['file'];
        }
        throw new \InvalidArgumentException('远程图片重定向次数过多');
    }

    /** 解析主机名并确认全部解析结果都是公网 IP（防 SSRF），返回可连接的 IP。 */
    private static function resolvePublicIp(string $host): string
    {
        $bare = trim($host, '[]');
        if (filter_var($bare, FILTER_VALIDATE_IP)) {
            if (! self::isPublicIp($bare)) {
                throw new \InvalidArgumentException('不允许抓取内网或本机地址');
            }
            return $bare;
        }
        if ($bare === 'localhost' || str_ends_with($bare, '.localhost') || str_ends_with($bare, '.local') || str_ends_with($bare, '.internal')) {
            throw new \InvalidArgumentException('不允许抓取内网或本机地址');
        }
        $ips = [];
        $records = @dns_get_record($bare, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $rec) {
                if (! empty($rec['ip'])) $ips[] = (string) $rec['ip'];
                if (! empty($rec['ipv6'])) $ips[] = (string) $rec['ipv6'];
            }
        }
        if ($ips === []) {
            $v4 = @gethostbynamel($bare);
            if (is_array($v4)) $ips = $v4;
        }
        $ips = array_values(array_unique($ips));
        if ($ips === []) {
            throw new \InvalidArgumentException('找不到图片地址对应的服务器');
        }
        $v4 = [];
        $v6 = [];
        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                throw new \InvalidArgumentException('不允许抓取内网或本机地址');
            }
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $v4[] = $ip;
            else $v6[] = $ip;
        }
        if ($v4 !== []) return $v4[0];
        if ($v6 !== []) return $v6[0];
        throw new \InvalidArgumentException('找不到可用的图片服务器地址');
    }

    /** 公网 IP 判定：拒绝回环、私网、链路本地、CGNAT、保留/组播/文档网段。 */
    private static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            if ($long === false) return false;
            $blocks = [
                ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8],
                ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24],
                ['192.168.0.0', 16], ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24],
                ['224.0.0.0', 4], ['240.0.0.0', 4],
            ];
            foreach ($blocks as [$net, $bits]) {
                $mask = -1 << (32 - $bits);
                if (($long & $mask) === (ip2long($net) & $mask)) return false;
            }
            return true;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $bin = @inet_pton($ip);
            if ($bin === false || strlen($bin) !== 16) return false;
            $b0 = ord($bin[0]);
            $b1 = ord($bin[1]);
            if ($bin === str_repeat("\x00", 15) . "\x01") return false; // ::1
            if ($bin === str_repeat("\x00", 16)) return false;           // ::
            if (($b0 & 0xfe) === 0xfc) return false;                     // fc00::/7 ULA
            if ($b0 === 0xfe && ($b1 & 0xc0) === 0x80) return false;     // fe80::/10 链路本地
            if ($b0 === 0xff) return false;                               // 组播
            // IPv4 映射地址 ::ffff:a.b.c.d / IPv4 兼容地址 ::a.b.c.d
            if (substr($bin, 0, 10) === str_repeat("\x00", 10) && (substr($bin, 10, 2) === "\xff\xff" || substr($bin, 10, 2) === "\x00\x00")) {
                $mapped = long2ip(unpack('N', substr($bin, 12, 4))[1] ?? 0);
                return self::isPublicIp($mapped);
            }
            if ($b0 === 0x20 && $b1 === 0x01 && ord($bin[2]) === 0x0d && ord($bin[3]) === 0xb8) return false; // 2001:db8::/32
            return true;
        }
        return false;
    }

    /** 用 cURL 抓取（域名钉到已校验 IP，不自动跟随重定向）。 */
    private static function httpGetCurl(string $ip, string $host, int $port, string $scheme, string $target, int $maxBytes): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'nturl');
        if ($tmp === false) throw new \RuntimeException('无法创建临时文件');
        $fp = fopen($tmp, 'wb');
        if ($fp === false) { @unlink($tmp); throw new \RuntimeException('无法创建临时文件'); }
        $headers = [];
        $status = 0;
        $tooBig = false;

        $ch = curl_init();
        $resolve = $host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip);
        curl_setopt_array($ch, [
            CURLOPT_URL => $scheme . '://' . $host . $target,
            CURLOPT_RESOLVE => [$resolve],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => 'NucTalk-ImageFetcher/1.0',
            CURLOPT_HTTPHEADER => ['Accept: image/*,*/*;q=0.8'],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers, &$status): int {
                $len = strlen($line);
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                    $status = (int) $m[1];
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $headers[strtolower(trim($k))] = trim($v);
                }
                return $len;
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use ($fp, $maxBytes, &$tooBig): int {
                if (ftell($fp) + strlen($chunk) > $maxBytes) {
                    $tooBig = true;
                    return 0;
                }
                $n = fwrite($fp, $chunk);
                return $n === false ? 0 : $n;
            },
        ]);
        $ok = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($fp);
        if ($tooBig) { @unlink($tmp); throw new \InvalidArgumentException('远程图片超过大小限制'); }
        if ($ok === false && $status === 0) {
            @unlink($tmp);
            throw new \InvalidArgumentException('远程图片抓取失败：' . ($err !== '' ? $err : '网络错误'));
        }
        if (! in_array($status, [200, 301, 302, 303, 307, 308], true)) {
            @unlink($tmp);
        }
        return [
            'status' => $status,
            'location' => (string) ($headers['location'] ?? ''),
            'content_type' => (string) ($headers['content-type'] ?? ''),
            'file' => in_array($status, [200, 301, 302, 303, 307, 308], true) ? $tmp : '',
        ];
    }

    /** 没有 cURL 时的流式兜底（HTTP/1.0，域名同证书校验绑定到已校验 IP）。 */
    private static function httpGetStream(string $ip, string $host, int $port, string $scheme, string $target, int $maxBytes): array
    {
        $ctx = stream_context_create($scheme === 'https' ? [
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => trim($host, '[]'),
                'SNI_enabled' => true,
            ],
        ] : []);
        $ipHost = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        $sock = @stream_socket_client(
            ($scheme === 'https' ? 'ssl://' : 'tcp://') . $ipHost . ':' . $port,
            $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $ctx
        );
        if (! $sock) {
            throw new \InvalidArgumentException('远程图片抓取失败：连接超时');
        }
        stream_set_timeout($sock, 10);
        $hostHeader = $host . (($scheme === 'https' && $port !== 443) || ($scheme === 'http' && $port !== 80) ? ':' . $port : '');
        fwrite($sock, "GET {$target} HTTP/1.0\r\nHost: {$hostHeader}\r\nUser-Agent: NucTalk-ImageFetcher/1.0\r\nAccept: image/*,*/*;q=0.8\r\nConnection: close\r\n\r\n");
        $raw = '';
        while (! str_contains($raw, "\r\n\r\n") && ! feof($sock) && strlen($raw) < 32768) {
            $chunk = fread($sock, 2048);
            if ($chunk === false) break;
            $raw .= $chunk;
        }
        $pos = strpos($raw, "\r\n\r\n");
        if ($pos === false) { fclose($sock); throw new \InvalidArgumentException('远程服务器响应异常'); }
        $head = substr($raw, 0, $pos);
        $bodyStart = substr($raw, $pos + 4);
        $lines = explode("\r\n", $head);
        $status = 0;
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) ($lines[0] ?? ''), $m)) $status = (int) $m[1];
        $headers = [];
        for ($i = 1; $i < count($lines); $i++) {
            if (str_contains($lines[$i], ':')) {
                [$k, $v] = explode(':', $lines[$i], 2);
                $headers[strtolower(trim($k))] = trim($v);
            }
        }
        $keep = in_array($status, [200, 301, 302, 303, 307, 308], true);
        $tmp = '';
        if ($keep) {
            $tmp = tempnam(sys_get_temp_dir(), 'nturl');
            if ($tmp === false) { fclose($sock); throw new \RuntimeException('无法创建临时文件'); }
            $fp = fopen($tmp, 'wb');
            $written = 0;
            $write = static function (string $data) use ($fp, &$written, $maxBytes): bool {
                $written += strlen($data);
                if ($written > $maxBytes) return false;
                return fwrite($fp, $data) !== false;
            };
            if ($bodyStart !== '' && ! $write($bodyStart)) {
                fclose($fp); fclose($sock); @unlink($tmp);
                throw new \InvalidArgumentException('远程图片超过大小限制');
            }
            while (! feof($sock)) {
                $chunk = fread($sock, 8192);
                if ($chunk === false) break;
                if ($chunk !== '' && ! $write($chunk)) {
                    fclose($fp); fclose($sock); @unlink($tmp);
                    throw new \InvalidArgumentException('远程图片超过大小限制');
                }
                $meta = stream_get_meta_data($sock);
                if (! empty($meta['timed_out'])) {
                    fclose($fp); fclose($sock); @unlink($tmp);
                    throw new \InvalidArgumentException('远程图片抓取超时');
                }
            }
            fclose($fp);
        }
        fclose($sock);
        return [
            'status' => $status,
            'location' => (string) ($headers['location'] ?? ''),
            'content_type' => (string) ($headers['content-type'] ?? ''),
            'file' => $tmp,
        ];
    }

    /** 重定向 Location 可能是相对路径，按当前地址补全。 */
    private static function absoluteUrl(string $base, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location)) return $location;
        $b = @parse_url($base);
        if (! is_array($b) || empty($b['scheme']) || empty($b['host'])) return $location;
        $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . (int) $b['port'] : '');
        if (str_starts_with($location, '//')) return $b['scheme'] . ':' . $location;
        if (str_starts_with($location, '/')) return $origin . $location;
        $dir = preg_replace('#/[^/]*$#', '/', (string) ($b['path'] ?? '/')) ?? '/';
        return $origin . $dir . $location;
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
     * 把调用方自己的临时文件搬进附件目录（配合 $trustedLocal 使用）。
     *
     * rename 是原子的，但跨分区会失败（临时目录在 /tmp、data 在另一块盘时很常见），
     * 这时退回 copy + unlink。两个都失败才算真失败。
     */
    private static function relocate(string $from, string $to): bool
    {
        if (@rename($from, $to)) {
            return true;
        }
        if (@copy($from, $to)) {
            @unlink($from);
            return true;
        }
        return false;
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

    /** 附件总览：数量、占用、孤立（未挂到帖子或帖子已删）数量、展示版占用 */
    public static function stats(): array
    {
        $row = DB::one('SELECT COUNT(*) AS c, COALESCE(SUM(size_bytes),0) AS s FROM attachments') ?: ['c' => 0, 's' => 0];
        $orphan = (int) DB::scalar('SELECT COUNT(*) FROM attachments a
                                    LEFT JOIN posts p ON p.id = a.post_id
                                    WHERE a.post_id IS NULL OR p.id IS NULL OR p.deleted_at IS NOT NULL');
        // 展示版只统计真的生成了文件的（opt_key = '' 是「评估过不需要」，不算）
        $opt = DB::one("SELECT COUNT(*) AS c, COALESCE(SUM(opt_size),0) AS s
                        FROM attachments WHERE opt_key IS NOT NULL AND opt_key <> ''") ?: ['c' => 0, 's' => 0];
        // 还有多少张存量图没评估过（后台回填按钮显示用）
        $pending = (int) DB::scalar("SELECT COUNT(*) FROM attachments
                                     WHERE opt_key IS NULL AND mime LIKE 'image/%' AND mime <> 'image/gif'");
        $files = 0;
        foreach ((array) glob(self::dir() . '/*') as $f) {
            if (is_file($f)) $files++;
        }
        return [
            'count' => (int) $row['c'],
            'size' => (int) $row['s'],
            'orphans' => $orphan,
            'files' => $files,
            'opt_count' => (int) $opt['c'],
            'opt_size' => (int) $opt['s'],
            'opt_pending' => $pending,
        ];
    }

    /**
     * 给存量图片补展示版，一次只跑一小批。
     *
     * 为什么不塞进 Migrator 自动跑：老站可能攒了几千张图，一次性解码会撞
     * max_execution_time 甚至被主机直接杀掉。改成「点一次跑一批、显示还剩多少」，
     * 中断了重新点就行（条件是 opt_key IS NULL，天然幂等）。
     *
     * @return array{done:int,skip:int,fail:int,left:int}
     */
    public static function optimizeExisting(int $limit = 30): array
    {
        $limit = max(1, min(200, $limit));
        if (! self::optEnabled()) {
            return ['done' => 0, 'skip' => 0, 'fail' => 0, 'left' => (int) DB::scalar(
                "SELECT COUNT(*) FROM attachments WHERE opt_key IS NULL AND mime LIKE 'image/%' AND mime <> 'image/gif'"
            )];
        }
        $rows = DB::all(
            "SELECT id, storage_key, mime, sha256 FROM attachments
             WHERE opt_key IS NULL AND mime LIKE 'image/%' AND mime <> 'image/gif'
             ORDER BY id LIMIT " . $limit
        );
        $done = 0;
        $skip = 0;
        $fail = 0;
        foreach ($rows as $r) {
            $path = self::dir() . '/' . (string) $r['storage_key'];
            if (! is_file($path)) {
                $fail++;
                continue;
            }
            // 同 sha 的图已经压过：直接借用那份展示版，不重复解码
            $reuse = null;
            $sha = (string) ($r['sha256'] ?? '');
            if ($sha !== '') {
                $reuse = DB::one(
                    "SELECT opt_key, opt_mime, opt_size, opt_width, opt_height FROM attachments
                     WHERE sha256 = ? AND opt_key IS NOT NULL AND opt_key <> '' LIMIT 1",
                    [$sha]
                );
            }
            if ($reuse) {
                DB::run(
                    'UPDATE attachments SET opt_key = ?, opt_mime = ?, opt_size = ?, opt_width = ?, opt_height = ? WHERE id = ?',
                    [$reuse['opt_key'], $reuse['opt_mime'], $reuse['opt_size'], $reuse['opt_width'], $reuse['opt_height'], (int) $r['id']]
                );
                $done++;
                continue;
            }
            $opt = self::makeOptimized($path, (string) $r['mime']);
            if ($opt === null) {
                // 标记成「评估过、不需要」，下次不再重复解码同一张图
                DB::run("UPDATE attachments SET opt_key = '' WHERE id = ?", [(int) $r['id']]);
                $skip++;
                continue;
            }
            DB::run(
                'UPDATE attachments SET opt_key = ?, opt_mime = ?, opt_size = ?, opt_width = ?, opt_height = ? WHERE id = ?',
                [$opt['key'], $opt['mime'], $opt['size'], $opt['width'], $opt['height'], (int) $r['id']]
            );
            $done++;
        }
        $left = (int) DB::scalar(
            "SELECT COUNT(*) FROM attachments WHERE opt_key IS NULL AND mime LIKE 'image/%' AND mime <> 'image/gif'"
        );
        return ['done' => $done, 'skip' => $skip, 'fail' => $fail, 'left' => $left];
    }

    /**
     * 清除全部展示版 —— 总回退开关。
     *
     * 原图一个都不动，前台立刻回到「直接发原图」的老行为。
     * 顺便把 opt_key='' 的标记也清成 NULL，让以后重新开启时能重新评估一遍。
     *
     * @return array{rows:int,files:int,freed:int}
     */
    public static function clearOptimized(): array
    {
        $rows = DB::all("SELECT opt_key, opt_size FROM attachments WHERE opt_key IS NOT NULL AND opt_key <> ''");
        $seen = [];
        $files = 0;
        $freed = 0;
        foreach ($rows as $r) {
            $key = (string) $r['opt_key'];
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $p = self::dir() . '/' . $key;
            if (is_file($p) && @unlink($p)) {
                $files++;
                $freed += (int) ($r['opt_size'] ?? 0);
            }
        }
        DB::run('UPDATE attachments SET opt_key = NULL, opt_mime = NULL, opt_size = NULL, opt_width = NULL, opt_height = NULL');
        return ['rows' => count($rows), 'files' => $files, 'freed' => $freed];
    }

    /**
     * 清理孤立附件：帖子已删除或从未挂到帖子上的附件。
     * 只删除物理文件确实属于该记录（storage_key 未被其它记录共享）时才删文件。
     * @return array{rows:int,files:int,freed:int}
     */
    public static function cleanOrphans(): array
    {
        $rows = DB::all('SELECT a.id, a.storage_key, a.size_bytes, a.opt_key, a.remote_key, a.remote_opt_key
                         FROM attachments a
                         LEFT JOIN posts p ON p.id = a.post_id
                         WHERE a.post_id IS NULL OR p.id IS NULL OR p.deleted_at IS NOT NULL');
        $deletedRows = 0;
        $deletedFiles = 0;
        $freed = 0;
        $purge = [];
        foreach ($rows as $a) {
            $key = (string) $a['storage_key'];
            $optKey = (string) ($a['opt_key'] ?? '');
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
            // 展示版同理：可能被多条记录共用，没人引用了才删
            if ($optKey !== '') {
                $optUsed = (int) DB::scalar('SELECT COUNT(*) FROM attachments WHERE opt_key = ?', [$optKey]);
                if ($optUsed === 0) {
                    $optPath = self::dir() . '/' . $optKey;
                    if (is_file($optPath) && @unlink($optPath)) {
                        $deletedFiles++;
                    }
                }
            }
            // 云端副本：记候选 key，循环外统一发一次事件。
            // 引用计数按 remote_* 列算，不能按 storage_key 算 —— 同名的本地文件
            // 可能被另一条「没上云」的记录共用，那样会误判成还有引用。
            $remoteKey = (string) ($a['remote_key'] ?? '');
            if ($remoteKey !== '' && (int) DB::scalar('SELECT COUNT(*) FROM attachments WHERE remote_key = ?', [$remoteKey]) === 0) {
                $purge[] = $remoteKey;
            }
            $remoteOpt = (string) ($a['remote_opt_key'] ?? '');
            if ($remoteOpt !== '' && $remoteOpt !== $remoteKey
                && (int) DB::scalar('SELECT COUNT(*) FROM attachments WHERE remote_opt_key = ?', [$remoteOpt]) === 0) {
                $purge[] = $remoteOpt;
            }
        }
        self::firePurge($purge);
        return ['rows' => $deletedRows, 'files' => $deletedFiles, 'freed' => $freed];
    }

    /**
     * 通知插件：这些对象可能已经没人引用了，可以删云端副本。
     *
     * 只给「候选 key」，引用计数由插件自己再复核一遍。原因是秒传去重让多条记录
     * 共用同一个对象，而调用这个方法时附件行已经删掉了，核心算不准剩余引用。
     *
     * array_values 不能省：array_unique 会保留原下标，直接交给 json_encode
     * 会变成对象 {"0":...} 而不是数组，插件那边就取不到列表了。
     */
    public static function firePurge(array $keys): void
    {
        $keys = array_values(array_unique(array_filter($keys, static fn ($k) => is_string($k) && $k !== '')));
        if ($keys === []) {
            return;
        }
        try {
            \Core\Hook::fire('attachment.purged', ['keys' => $keys]);
        } catch (\Throwable $e) {
            // 清云端失败不能影响本地清理：帖子已经删了，报错只会让人以为没删掉
            error_log('[nuctalk] attachment purge: ' . $e->getMessage());
        }
    }

}
