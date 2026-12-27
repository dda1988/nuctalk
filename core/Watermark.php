<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 图片水印（GD）。
 *
 * 只在用户上传图片时打一次，不改动原图之外的任何东西；失败不影响上传本身
 * （比如服务器没装 GD、没有中文字体），只会静默跳过并在后台提示。
 *
 * 中文水印需要 TrueType 字体：优先用后台填写的字体路径，其次自动探测常见系统字体。
 * 找不到中文字体时，若水印文字是纯英文/数字，会退回 GD 内置位图字体。
 */
final class Watermark
{
    public static function enabled(): bool
    {
        return Schema::setting('watermark.enabled', '0') === '1'
            && trim(Schema::setting('watermark.text', '')) !== ''
            && function_exists('imagecreatefromstring');
    }

    /**
     * 可用的中文字体路径（没有则 null）。
     *
     * 注意：这里会去探一堆系统路径。主机开了 open_basedir 时，访问范围外的
     * 文件会触发 warning，所以统一走 Env::fileExists()——越界路径直接跳过，
     * 既不报警也不让后台白屏。
     */
    public static function font(): ?string
    {
        $custom = trim(Schema::setting('watermark.font', ''));
        if ($custom !== '' && Env::fileExists($custom)) {
            return $custom;
        }
        $candidates = [
            'C:/Windows/Fonts/msyh.ttf', 'C:/Windows/Fonts/msyhbd.ttf', 'C:/Windows/Fonts/simhei.ttf',
            'C:/Windows/Fonts/simsun.ttc',
            '/usr/share/fonts/truetype/wqy/wqy-zenhei.ttc',
            '/usr/share/fonts/truetype/wqy/wqy-microhei.ttc',
            '/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            '/System/Library/Fonts/PingFang.ttc',
            '/System/Library/Fonts/Supplemental/Songti.ttc',
        ];
        foreach ($candidates as $f) {
            if (Env::fileExists($f)) {
                return $f;
            }
        }
        return null;
    }

    /**
     * 给图片加水印（就地覆盖）。
     * @return bool 是否真的画上了
     */
    public static function apply(string $path, string $mime): bool
    {
        if (! self::enabled() || ! is_file($path)) {
            return false;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return false;
        }
        // 历史库里可能残留上传校验生效前的大图；解码前再看一眼像素，
        // 超限就跳过水印而不是让 GD 把主机内存吃光。新上传的图在入口已拦。
        $size = @getimagesize($path);
        if (! $size || (int) $size[0] > 8000 || (int) $size[1] > 8000
            || (int) $size[0] > 40000000 / max(1, (int) $size[1])) {
            return false;
        }
        $im = @imagecreatefromstring($raw);
        if (! $im) {
            return false;
        }
        $text = (string) Schema::setting('watermark.text', '');
        $pos = (string) Schema::setting('watermark.pos', 'br');
        $alpha = max(10, min(100, (int) Schema::setting('watermark.opacity', '45')));
        $size = max(10, min(96, (int) Schema::setting('watermark.size', '16')));

        $w = imagesx($im);
        $h = imagesy($im);
        // 小图不加水印，否则满屏都是字
        if ($w < 120 || $h < 120) {
            imagedestroy($im);
            return false;
        }

        // GD 的 alpha 是 0（不透明）~127（全透明）
        $gAlpha = (int) round(127 * (1 - $alpha / 100));
        $font = self::font();

        if ($font !== null) {
            $box = @imagettfbbox($size, 0, $font, $text);
            if ($box === false) {
                // .ttc 等字体可能不被当前 GD 支持，退回位图字体
                $font = null;
            } else {
                $tw = abs($box[2] - $box[0]);
                $th = abs($box[7] - $box[1]);
                [$x, $y] = self::anchor($pos, $w, $h, $tw, $th, 14);
                // 白字压在浅色背景上几乎看不见，所以先量一下水印区域的亮度再决定用深字还是浅字
                [$bright, $main] = self::tones($im, $x - $th / 2, $y - $th, $tw + $th, $th * 1.6, $gAlpha);
                $outline = $bright
                    ? imagecolorallocatealpha($im, 255, 255, 255, min(127, $gAlpha + 20))
                    : imagecolorallocatealpha($im, 0, 0, 0, min(127, $gAlpha + 20));
                imagettftext($im, $size, 0, $x + 1, $y + 1, $outline, $font, $text);
                imagettftext($im, $size, 0, $x, $y, $main, $font, $text);
                self::save($im, $path, $mime);
                imagedestroy($im);
                return true;
            }
        }

        // 无字体：只支持 ASCII，避免输出乱码方块
        if (preg_match('/[^\x20-\x7e]/', $text)) {
            // 中文水印但没有字体：画一个半透明角标块，至少保护一下版权
            $bw = min(120, (int) ($w * 0.28));
            $bh = min(28, (int) ($h * 0.12));
            $x = $w - $bw - 10;
            $y = $h - $bh - 10;
            imagefilledrectangle($im, $x, $y, $x + $bw, $y + $bh,
                imagecolorallocatealpha($im, 0, 0, 0, 95));
            self::save($im, $path, $mime);
            imagedestroy($im);
            return true;
        }
        $fontW = imagefontwidth(5) * strlen($text);
        [$x, $y] = self::anchor($pos, $w, $h, $fontW, imagefontheight(5), 10);
        [, $main] = self::tones($im, $x, $y, $fontW, imagefontheight(5), $gAlpha);
        imagestring($im, 5, $x, $y, $text, $main);
        self::save($im, $path, $mime);
        imagedestroy($im);
        return true;
    }

    /**
     * 按水印落点的底色决定用深色还是浅色文字。
     *
     * 白字放在浅色照片上等于没打水印，所以这里先采样该区域的平均亮度：
     * 偏亮就用深色字（加浅色描边），偏暗就用浅色字（加深色描边）。
     * 返回 [底亮?, 主色]，主色给「落在浅底上的深字」或「落在深底上的浅字」。
     */
    private static function tones($im, float $x, float $y, float $tw, float $th, int $gAlpha): array
    {
        $w = imagesx($im);
        $h = imagesy($im);
        $x1 = max(0, (int) $x);
        $y1 = max(0, (int) $y);
        $x2 = min($w - 1, (int) ($x + $tw));
        $y2 = min($h - 1, (int) ($y + $th));
        if ($x2 <= $x1 || $y2 <= $y1) {
            return [false, imagecolorallocatealpha($im, 255, 255, 255, $gAlpha)];
        }
        $sum = 0;
        $n = 0;
        $stepX = max(1, (int) (($x2 - $x1) / 24));
        $stepY = max(1, (int) (($y2 - $y1) / 10));
        for ($py = $y1; $py <= $y2; $py += $stepY) {
            for ($px = $x1; $px <= $x2; $px += $stepX) {
                $rgb = imagecolorat($im, $px, $py);
                $sum += (int) ((($rgb >> 16) & 0xFF) * 0.299 + (($rgb >> 8) & 0xFF) * 0.587 + ($rgb & 0xFF) * 0.114);
                $n++;
            }
        }
        $bright = $n > 0 && ($sum / $n) > 132;
        // 底亮 → 深字；底暗 → 浅字
        $color = $bright
            ? imagecolorallocatealpha($im, 17, 24, 39, $gAlpha)
            : imagecolorallocatealpha($im, 255, 255, 255, $gAlpha);
        return [$bright, $color];
    }

    /** 根据位置算左上角坐标 */
    private static function anchor(string $pos, int $w, int $h, int $tw, int $th, int $pad): array
    {
        $left = $pad;
        $right = max($pad, $w - $tw - $pad);
        $top = $pad + $th;
        $bottom = max($pad + $th, $h - $pad);
        switch ($pos) {
            case 'tl': return [$left, $top];
            case 'tr': return [$right, $top];
            case 'bl': return [$left, $bottom];
            case 'center': return [max($pad, (int) (($w - $tw) / 2)), max($pad + $th, (int) (($h + $th) / 2))];
            case 'br':
            default: return [$right, $bottom];
        }
    }

    private static function save($im, string $path, string $mime): void
    {
        switch ($mime) {
            case 'image/jpeg': @imagejpeg($im, $path, 88); break;
            case 'image/png': @imagepng($im, $path, 6); break;
            case 'image/gif': @imagegif($im, $path); break;
            case 'image/webp':
                if (function_exists('imagewebp')) @imagewebp($im, $path, 88);
                break;
        }
    }
}
