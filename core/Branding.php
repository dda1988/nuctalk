<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 站点标识：Logo 与 favicon。
 *
 * 存在 data/branding/ 下，不放进 assets/ —— 这样升级覆盖程序文件时
 * 站长自己传的图不会被冲掉。对外统一经 index.php?r=brand&k=... 输出，
 * 好处有两个：① data/ 目录不必开放静态访问；② 换图后自动换上新的缓存键，
 * 不会因为浏览器缓存还显示旧 logo。
 *
 * 设置值存文件名（如 logo-3f2a....png），空串表示「用内置的字标 / favicon.svg」。
 */
final class Branding
{
    /** 允许的图片类型 → 落盘扩展名 */
    private const MIME = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    private const MAX = 3 * 1024 * 1024; // 3MB，logo 用不到更大

    public static function dir(): string
    {
        $dir = NUCTALK_DATA . '/branding';
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    /** 内置默认图标（未上传时用） */
    public static function defaultFavicon(): string
    {
        return 'assets/favicon.svg';
    }

    /** 前台可直接放进 src/href 的 URL */
    public static function url(string $kind): string
    {
        $key = trim(Schema::setting('site.' . $kind, ''));
        if ($key === '' || ! preg_match('/^[a-z0-9]{1,10}-[a-f0-9]{16,32}\.(png|jpg|gif|webp|ico)$/', $key)) {
            return $kind === 'favicon' ? self::defaultFavicon() : '';
        }
        if (! Env::fileExists(self::dir() . '/' . $key)) {
            return $kind === 'favicon' ? self::defaultFavicon() : '';
        }
        return 'index.php?r=brand&k=' . rawurlencode($key) . '&v=' . substr(md5($key), 0, 6);
    }

    /**
     * 保存上传的标识图。
     * @param string $kind logo|favicon
     * @return string 写入设置的文件名
     */
    public static function store(array $file, string $kind): string
    {
        if (! in_array($kind, ['logo', 'favicon'], true)) {
            throw new \InvalidArgumentException('未知的标识类型');
        }
        if (! isset($file['tmp_name']) || ! @is_uploaded_file($file['tmp_name'])) {
            throw new \InvalidArgumentException('没有收到图片，请重新选择');
        }
        if ((int) ($file['error'] ?? 0) !== UPLOAD_ERR_OK) {
            throw new \InvalidArgumentException('图片上传失败，可能是文件过大');
        }
        if ((int) ($file['size'] ?? 0) > self::MAX) {
            throw new \InvalidArgumentException('图片不能超过 3MB');
        }

        // 类型判定同样走 FileType：受限主机上 finfo 可能拿不到结果
        $mime = FileType::detect($file['tmp_name']);
        if ($mime === '' || ! isset(self::MIME[$mime])) {
            $img = @getimagesize($file['tmp_name']);
            $by = is_array($img) && ! empty($img['mime']) ? strtolower((string) $img['mime']) : '';
            $mime = isset(self::MIME[$by]) ? $by : '';
        }
        if ($mime === '') {
            throw new \InvalidArgumentException('只支持 PNG / JPG / GIF / WebP 图片');
        }
        if (! @getimagesize($file['tmp_name'])) {
            throw new \InvalidArgumentException('这张图片无法解析，可能已损坏');
        }

        $ext = self::MIME[$mime];
        $key = $kind . '-' . bin2hex(random_bytes(12)) . '.' . $ext;
        $dest = self::dir() . '/' . $key;

        $ok = false;
        // favicon 缩到 64×64，避免几 MB 的原图当图标；logo 只限制宽度（保持比例，最高 3 倍）
        if (Env::has('imagecreatefromstring')) {
            $raw = @file_get_contents($file['tmp_name']);
            $im = $raw !== false ? @imagecreatefromstring($raw) : false;
            if ($im) {
                $w = imagesx($im);
                $h = imagesy($im);
                if ($kind === 'favicon') {
                    $side = min($w, $h);
                    $dst = imagecreatetruecolor(64, 64);
                    imagealphablending($dst, false);
                    imagesavealpha($dst, true);
                    imagefilledrectangle($dst, 0, 0, 64, 64, imagecolorallocatealpha($dst, 0, 0, 0, 127));
                    imagecopyresampled($dst, $im, 0, 0, (int) (($w - $side) / 2), (int) (($h - $side) / 2),
                        64, 64, $side, $side);
                    // favicon 一律转 PNG：ico 浏览器都认，但 PNG 支持透明且体积小
                    $key = preg_replace('/\.\w+$/', '.png', $key);
                    $dest = self::dir() . '/' . $key;
                    $ok = imagepng($dst, $dest, 7);
                    imagedestroy($dst);
                } elseif ($w > 640) {
                    // logo 太宽时等比缩到 640，够用且不至于拖慢首页
                    $nh = max(1, (int) round($h * 640 / $w));
                    $dst = imagecreatetruecolor(640, $nh);
                    imagealphablending($dst, false);
                    imagesavealpha($dst, true);
                    imagefilledrectangle($dst, 0, 0, 640, $nh, imagecolorallocatealpha($dst, 0, 0, 0, 127));
                    imagecopyresampled($dst, $im, 0, 0, 0, 0, 640, $nh, $w, $h);
                    $ok = imagepng($dst, $dest, 7);
                    $key = preg_replace('/\.\w+$/', '.png', $key);
                    imagedestroy($dst);
                }
                imagedestroy($im);
            }
        }
        if (! $ok) {
            // 没有 GD 或缩放失败：原样保存（前面已经验过确实是图片）
            if (! @move_uploaded_file($file['tmp_name'], $dest)) {
                throw new \InvalidArgumentException('无法保存图片，请检查 data/branding 目录权限');
            }
            $key = basename($dest);
            @chmod($dest, 0644);
        }

        self::remove($kind); // 旧的删掉，只留一张
        return $key;
    }

    /** 删除某类已上传的图（文件 + 设置） */
    public static function remove(string $kind): void
    {
        $old = trim(Schema::setting('site.' . $kind, ''));
        if ($old !== '' && preg_match('/^[a-z0-9]{1,10}-[a-f0-9]{16,32}\.(png|jpg|gif|webp|ico)$/', $old)) {
            @unlink(self::dir() . '/' . $old);
        }
    }

    /** 输出图片给浏览器 */
    public static function serve(string $key): void
    {
        if (! preg_match('/^[a-z0-9]{1,10}-[a-f0-9]{16,32}\.(png|jpg|gif|webp|ico)$/', $key)) {
            http_response_code(404);
            exit('not found');
        }
        $path = self::dir() . '/' . $key;
        if (! Env::fileExists($path)) {
            http_response_code(404);
            exit('not found');
        }
        $mime = match (strtolower(pathinfo($key, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'ico' => 'image/x-icon',
            default => 'application/octet-stream',
        };
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=604800');
        header('Content-Length: ' . (string) filesize($path));
        readfile($path);
        exit;
    }
}
