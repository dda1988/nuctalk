<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 用户头像。
 *
 * 只有两种取值，统一由 Avatar::url() 解析：
 *   1) 空 / 历史遗留值  —— 用「名字首字」画一张字母头像（avatar.letter 路由实时生成 SVG）。
 *      这是默认头像：每个用户颜色由用户名哈希决定，天然区分，且不占任何图片资源。
 *      老库里存过的 guest / male / female / an1… 一律视为空，回落到首字头像。
 *   2) upload:<文件名>   —— 用户自己上传的图片，存 data/avatars/，经 avatar.serve 输出
 *   3) http(s)://…       —— 兼容早期版本填写的外链（保留读取能力，设置页已不再提供入口）
 *
 * 上传的头像不直接给出物理路径：data/ 目录万一被误配置成可列目录，
 * 走路由输出可以保证只回放白名单内的图片类型，并带上长期缓存头。
 */
final class Avatar
{
    /** 首字头像的底色。所有颜色都保证白字对比度 ≥ 4.5:1，且色相互相拉开 */
    private const PALETTE = [
        '#3F72AF', // 靛蓝
        '#4C8C7B', // 松绿
        '#A65A50', // 陶土
        '#7A63A8', // 紫藤
        '#A9762F', // 赭石
        '#3E7E96', // 钢青
        '#B0526A', // 蔷薇
        '#5F7A46', // 橄榄
        '#8C5A9E', // 梅紫
        '#66707A', // 石墨
    ];

    /** 允许上传的图片类型 */
    private const UPLOAD_MIME = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    private const UPLOAD_MAX = 8 * 1024 * 1024; // 8MB：手机直出照片常常 3~6MB，卡 3MB 会莫名失败

    /** 把 avatar 字段解析成可直接放进 src 的地址 */
    public static function url(?string $value, string $username = ''): string
    {
        $value = trim((string) $value);
        if (preg_match('#^https?://#i', $value)) {
            return $value;
        }
        if (str_starts_with($value, 'upload:')) {
            $key = self::safeName(substr($value, 7));
            // 文件被误删时回落到首字头像，而不是显示破图
            if ($key !== '' && is_file(self::dir() . '/' . $key)) {
                return 'index.php?r=avatar.serve&k=' . rawurlencode($key);
            }
        }
        // 其余（空、guest/male/female/an1…）统统走名字首字
        return self::letterUrl($username);
    }

    /** 名字首字头像的地址。名字为空时画一个「?」，仍走同一套配色 */
    public static function letterUrl(string $name): string
    {
        $name = trim($name);
        return 'index.php?r=avatar.letter&u=' . rawurlencode($name !== '' ? $name : '?');
    }

    /** 首字头像的底色：同一用户名永远同一色，换浏览器、换设备都不变 */
    public static function color(string $name): string
    {
        // crc32 在 32 位环境可能返回负数，用 %u 转成无符号再取模，保证结果稳定
        $h = (int) sprintf('%u', crc32($name !== '' ? $name : '?'));
        return self::PALETTE[$h % count(self::PALETTE)];
    }

    /** 首字头像的 SVG 源码（尺寸固定 96×96，前端按 width/height 缩放） */
    public static function letterSvg(string $name): string
    {
        $name = trim($name);
        // 取第一个字符：中文按字、英文按字母。空名用问号占位
        $ch = $name !== '' ? mb_substr($name, 0, 1) : '?';
        // 控制字符会让 XML 直接报错，先清掉
        $ch = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $ch);
        if ($ch === '') {
            $ch = '?';
        }
        $isCjk = (bool) preg_match('/[\x{2E80}-\x{9FFF}\x{AC00}-\x{D7AF}\x{F900}-\x{FAFF}\x{FF00}-\x{FFEF}]/u', $ch);
        if (! $isCjk) {
            $ch = mb_strtoupper($ch);
        }
        // 中文满格、西文只占大写高度，两者字号要分开给，视觉上才一样大
        $size = $isCjk ? 44 : 50;
        // 基线偏移：让字形视觉中心落在圆心，不是简单的行盒居中
        $dy = $isCjk ? 0.40 : 0.36;
        $bg = self::color($name);

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96" width="96" height="96" role="img">'
            . '<rect width="96" height="96" fill="' . $bg . '"/>'
            . '<text x="48" y="48" dy="' . $dy . 'em" text-anchor="middle" fill="#FFFFFF"'
            . ' font-family="system-ui,-apple-system,\'Segoe UI\',Roboto,\'PingFang SC\',\'Microsoft YaHei\',sans-serif"'
            . ' font-size="' . $size . '" font-weight="600">' . Util::e($ch) . '</text>'
            . '</svg>';
    }

    /** 输出首字头像（index.php?r=avatar.letter&u=名字） */
    public static function serveLetter(string $name): void
    {
        $name = mb_substr(trim($name), 0, 40);
        $svg = self::letterSvg($name);
        header('Content-Type: image/svg+xml; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        // 地址里就带着名字，内容只由名字决定 —— 可以放心长缓存
        header('Cache-Control: public, max-age=2592000, immutable');
        header('Content-Length: ' . strlen($svg));
        echo $svg;
        exit;
    }

    /** 是否使用了自定义头像（外链或上传） */
    public static function isCustom(?string $value): bool
    {
        $v = trim((string) $value);
        return (bool) preg_match('#^https?://#i', $v) || str_starts_with($v, 'upload:');
    }

    public static function isUpload(?string $value): bool
    {
        return str_starts_with(trim((string) $value), 'upload:');
    }

    /** 仅供文件名白名单校验，避免 .. 之类的路径穿越 */
    private static function safeName(string $name): string
    {
        return preg_match('/^[a-f0-9]{32}\.(jpg|png|gif|webp)$/i', $name) ? $name : '';
    }

    public static function dir(): string
    {
        $dir = NUCTALK_DATA . '/avatars';
        if (! is_dir($dir)) @mkdir($dir, 0777, true);
        return $dir;
    }

    /**
     * 保存用户上传的头像：居中裁成正方形 → 缩到 200×200 → 存盘。
     * @return string 形如 upload:xxxx.png，直接写进 users.avatar
     */
    public static function storeUpload(array $file, ?string $oldValue = null): string
    {
        if (! isset($file['tmp_name']) || ! is_uploaded_file($file['tmp_name'])) {
            throw new \InvalidArgumentException('没有收到图片，请重新选择');
        }
        if ((int) ($file['error'] ?? 0) !== UPLOAD_ERR_OK) {
            throw new \InvalidArgumentException('图片上传失败，可能是文件过大');
        }
        if ((int) ($file['size'] ?? 0) > self::UPLOAD_MAX) {
            throw new \InvalidArgumentException('头像图片不能超过 ' . round(self::UPLOAD_MAX / 1048576) . 'MB');
        }
        // 类型识别同样不能只靠 finfo：受限主机上它会返回空串，导致头像永远传不上去
        $mime = FileType::detect($file['tmp_name']);
        if ($mime === '' || ! isset(self::UPLOAD_MIME[$mime])) {
            // 换一条路：能不能被 getimagesize 解析成图片
            $img = @getimagesize($file['tmp_name']);
            $byImg = is_array($img) && ! empty($img['mime']) ? strtolower((string) $img['mime']) : '';
            $mime = isset(self::UPLOAD_MIME[$byImg]) ? $byImg : '';
        }
        if ($mime === '') {
            throw new \InvalidArgumentException('头像只支持 JPG / PNG / GIF / WebP');
        }
        // 解码前先卡像素：头像最终只输出 200×200，没必要接受巨幅图。
        // 一小张超高分辨率 PNG 就能让 imagecreatefromstring 申请数 GB 内存。
        $imgSize = @getimagesize($file['tmp_name']);
        if (! $imgSize) {
            throw new \InvalidArgumentException('这个图片文件无法解析，可能已损坏');
        }
        $pxW = (int) $imgSize[0];
        $pxH = (int) $imgSize[1];
        if ($pxW < 1 || $pxH < 1 || $pxW > 4000 || $pxH > 4000 || $pxW > 16000000 / $pxH) {
            throw new \InvalidArgumentException('头像图片尺寸过大，单边请不超过 4000 像素');
        }
        $ext = self::UPLOAD_MIME[$mime];
        $key = bin2hex(random_bytes(16)) . '.' . $ext;
        $dest = self::dir() . '/' . $key;

        $ok = false;
        if (function_exists('imagecreatefromstring')) {
            $raw = @file_get_contents($file['tmp_name']);
            $im = $raw !== false ? @imagecreatefromstring($raw) : false;
            if ($im) {
                $w = imagesx($im);
                $h = imagesy($im);
                $side = min($w, $h);
                $srcX = (int) (($w - $side) / 2);
                $srcY = (int) (($h - $side) / 2);
                $size = 200;
                $dst = imagecreatetruecolor($size, $size);
                // PNG / GIF 保留透明底，JPEG 用白底
                if ($ext === 'png' || $ext === 'gif' || $ext === 'webp') {
                    imagealphablending($dst, false);
                    imagesavealpha($dst, true);
                    $trans = imagecolorallocatealpha($dst, 0, 0, 0, 127);
                    imagefilledrectangle($dst, 0, 0, $size, $size, $trans);
                } else {
                    imagefilledrectangle($dst, 0, 0, $size, $size, imagecolorallocate($dst, 255, 255, 255));
                }
                imagecopyresampled($dst, $im, 0, 0, $srcX, $srcY, $size, $size, $side, $side);
                switch ($ext) {
                    case 'png': $ok = imagepng($dst, $dest, 7); break;
                    case 'gif': $ok = imagegif($dst, $dest); break;
                    case 'webp': $ok = function_exists('imagewebp') ? imagewebp($dst, $dest, 88) : false; break;
                    default: $ok = imagejpeg($dst, $dest, 90); break;
                }
                imagedestroy($im);
                imagedestroy($dst);
            }
        }
        // 没有 GD 或处理失败：原样落盘，头像位置由 CSS 的 object-fit 兜住
        if (! $ok) {
            if (! @move_uploaded_file($file['tmp_name'], $dest)) {
                throw new \InvalidArgumentException('无法保存头像，请检查 data/ 目录权限');
            }
        }
        @chmod($dest, 0644);

        // 换头像时顺手删掉上一张自己传的，避免 data/avatars 越攒越多
        if ($oldValue !== null && self::isUpload($oldValue)) {
            $oldKey = self::safeName(substr(trim($oldValue), 7));
            if ($oldKey !== '' && $oldKey !== $key) {
                @unlink(self::dir() . '/' . $oldKey);
            }
        }
        return 'upload:' . $key;
    }

    /** 删掉某个上传头像的物理文件（恢复默认头像时调用） */
    public static function deleteUpload(?string $value): void
    {
        if ($value === null || ! self::isUpload($value)) {
            return;
        }
        $key = self::safeName(substr(trim($value), 7));
        if ($key !== '') {
            @unlink(self::dir() . '/' . $key);
        }
    }

    /** 输出上传的头像文件（index.php?r=avatar.serve&k=…） */
    public static function serve(string $key): void
    {
        $key = self::safeName($key);
        if ($key === '') {
            http_response_code(404);
            exit('头像不存在');
        }
        $path = self::dir() . '/' . $key;
        if (! is_file($path)) {
            http_response_code(404);
            exit('头像不存在');
        }
        $ext = strtolower(pathinfo($key, PATHINFO_EXTENSION));
        $mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'][$ext] ?? 'application/octet-stream';
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=604800');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }

    /** 输出头像 <img> */
    public static function img(?array $user, int $size = 32, string $class = 'avatar-img'): string
    {
        $name = trim((string) ($user['username'] ?? ''));
        return sprintf(
            '<img class="%s" src="%s" width="%d" height="%d" alt="%s" loading="lazy" decoding="async">',
            Util::e($class),
            Util::e(self::url($user['avatar'] ?? null, $name)),
            $size,
            $size,
            Util::e($name !== '' ? $name . ' 的头像' : '头像')
        );
    }
}
