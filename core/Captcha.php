<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 图形验证码（无第三方依赖）。
 *
 * 工作方式：
 *  1. 页面里调用 Captcha::render('login')，服务端生成一个 4 位码存进 session，
 *     并输出「输入框 + 图片 + 换一张」这一小块 HTML。
 *  2. 图片本身由 index.php?r=captcha&s=login 实时绘制，只读取 session 里的码，
 *     不会重新生成——否则用户刷新图片和页面提交的码就对不上了。
 *  3. 提交时 Captcha::verify('login', $_POST['captcha']) 比对，一次有效。
 *
 * 兼容性：没有 GD 扩展的主机会自动降级为「算术题」文字验证码，
 * 不依赖任何扩展也能拦住绝大多数灌水机器人。
 */
final class Captcha
{
    /** 场景 => 说明（后台开关用同一套 key） */
    public const SCENES = [
        'login' => '登录',
        'register' => '注册',
        'post' => '发帖/回帖',
    ];

    /** 去掉容易看错的 0/O/1/I/L 等字符，减少「明明输对了却不过」 */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXY23456789';

    public static function hasGd(): bool
    {
        return function_exists('imagecreatetruecolor') && function_exists('imagepng');
    }

    /**
     * 当前场景是否需要验证码。
     * 登录 / 注册由站点设置全局开关；
     * 发帖 / 回帖改为按用户组控制（后台「用户组」页逐组勾选），
     * 这样「实习会员要答题、正式会员免答」可以分别设置。
     */
    public static function enabled(string $scene, ?array $user = null): bool
    {
        if (! in_array($scene, array_keys(self::SCENES), true)) {
            return false;
        }
        if ($scene === 'post') {
            if (! $user) {
                return false;
            }
            $group = \App\Group::of($user);
            return (int) ($group['captcha_post'] ?? 0) === 1;
        }
        return Schema::setting('captcha.' . $scene, '0') === '1';
    }

    /** 取当前场景的码；没有就生成一个 */
    public static function code(string $scene): string
    {
        $bag = $_SESSION['_cap'] ?? [];
        $row = $bag[$scene] ?? null;
        // 10 分钟过期，防止一个码被反复利用
        if (is_array($row) && ($row['at'] ?? 0) > time() - 600) {
            return (string) $row['code'];
        }
        return self::regen($scene);
    }

    /** 作废当前码并立刻生成新的（点「换一张」走这条路） */
    public static function reset(string $scene): void
    {
        $bag = $_SESSION['_cap'] ?? [];
        unset($bag[$scene]);
        $_SESSION['_cap'] = $bag;
    }

    /** 重新生成一个码并写回 session */
    private static function regen(string $scene): string
    {
        $code = self::makeCode();
        $bag = $_SESSION['_cap'] ?? [];
        $bag[$scene] = ['code' => $code, 'at' => time()];
        $_SESSION['_cap'] = $bag;
        return $code;
    }

    private static function makeCode(): string
    {
        if (! self::hasGd()) {
            // 无 GD：用两个个位数的加法，答案仍是数字，界面上显示为算术式
            return (string) (random_int(2, 9) + random_int(2, 9));
        }
        $max = strlen(self::ALPHABET) - 1;
        $out = '';
        for ($i = 0; $i < 4; $i++) {
            $out .= self::ALPHABET[random_int(0, $max)];
        }
        return $out;
    }

    /** 输出验证码控件（输入框 + 图 + 换一张） */
    public static function render(string $scene): string
    {
        $code = self::code($scene);
        $h = '<div class="cap-row">';
        $h .= '<input class="cap-input" type="text" name="captcha" maxlength="8" required autocomplete="off"'
            . ' inputmode="' . (self::hasGd() ? 'text' : 'numeric') . '" placeholder="' . (self::hasGd() ? '验证码' : '计算结果') . '">';
        if (self::hasGd()) {
            $h .= '<img class="cap-img" data-cap-img src="index.php?r=captcha&s=' . Util::e($scene) . '&t=' . (int) ($_SESSION['_cap'][$scene]['at'] ?? time())
                . '" width="104" height="34" alt="验证码" title="点击换一张">';
        } else {
            // 降级模式：题目直接写在页面上，答案存 session
            $h .= '<span class="cap-q">' . Util::e(self::mathText($code)) . ' = ?</span>';
        }
        $h .= '<button type="button" class="cap-refresh" data-cap-refresh="' . Util::e($scene) . '" title="换一张">换一张</button>';
        $h .= '</div>';
        return $h;
    }

    /** 算术题的题面：把答案反推成两个加数 */
    private static function mathText(string $answer): string
    {
        $sum = (int) $answer;
        $a = max(2, min(9, $sum - 2));
        $b = $sum - $a;
        return $a . ' + ' . $b;
    }

    /**
     * 验证码专用字体：只探测系统自带的无衬线字体，不读用户上传的字体设置
     * （站长给水印配的花体字用来做验证码会认不出来）。
     * 找不到就返回 null，走内置位图字体放大。
     */
    private static function font(): ?string
    {
        static $cached = false;
        if ($cached !== false) {
            return $cached;
        }
        $candidates = [
            'C:/Windows/Fonts/msyh.ttf', 'C:/Windows/Fonts/msyhbd.ttf', 'C:/Windows/Fonts/simhei.ttf',
            'C:/Windows/Fonts/arial.ttf',
            '/usr/share/fonts/truetype/wqy/wqy-microhei.ttc',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            '/System/Library/Fonts/Supplemental/Arial.ttf',
        ];
        foreach ($candidates as $f) {
            try {
                if (\Core\Env::fileExists($f)) {
                    return $cached = $f;
                }
            } catch (\Throwable $e) {
                continue;
            }
        }
        return $cached = null;
    }

    /** 校验并立即作废（一次性） */
    public static function verify(string $scene, ?string $input): bool
    {
        $input = trim((string) $input);
        $bag = $_SESSION['_cap'] ?? [];
        $row = $bag[$scene] ?? null;
        // 无论对错都清掉，避免暴力枚举同一个码
        unset($bag[$scene]);
        $_SESSION['_cap'] = $bag;
        if (! is_array($row) || $input === '') {
            return false;
        }
        if (($row['at'] ?? 0) < time() - 600) {
            return false;
        }
        return mb_strtoupper($input) === mb_strtoupper((string) $row['code']);
    }

    /** 输出 PNG 图片（index.php?r=captcha） */
    public static function png(string $scene): void
    {
        if (! in_array($scene, array_keys(self::SCENES), true)) {
            $scene = 'login';
        }
        // new=1 = 用户点了「换一张」：先废掉旧码，保证新图一定是新内容
        if ((string) Util::get('new', '') === '1') {
            self::reset($scene);
        }
        $code = self::code($scene);
        if (! self::hasGd()) {
            // 没有 GD：算术题模式下由前端取新题目（JSON），页面上没有 <img>
            if ((string) Util::get('format', '') === 'json') {
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
                echo json_encode(['ok' => true, 'q' => self::mathText($code) . ' = ?'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            // 其它情况返回 1×1 透明图兜底
            header('Content-Type: image/png');
            echo base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==');
            exit;
        }

        $w = 208;
        $hgt = 68; // 2 倍尺寸，CSS 缩到 104×34，高分屏不糊
        $im = imagecreatetruecolor($w, $hgt);
        $bg = imagecolorallocate($im, 246, 249, 253);
        imagefilledrectangle($im, 0, 0, $w, $hgt, $bg);

        // 干扰线：淡蓝，不遮字
        for ($i = 0; $i < 4; $i++) {
            $c = imagecolorallocate($im, random_int(196, 218), random_int(210, 228), random_int(228, 244));
            imageline($im, random_int(0, $w), random_int(0, $hgt), random_int(0, $w), random_int(0, $hgt), $c);
        }
        // 噪点
        for ($i = 0; $i < 70; $i++) {
            $c = imagecolorallocate($im, random_int(185, 222), random_int(200, 228), random_int(215, 242));
            imagesetpixel($im, random_int(0, $w - 1), random_int(0, $hgt - 1), $c);
        }

        $len = mb_strlen($code);
        // 这一张图统一用一个色相（墨蓝 / 绛红 / 深绿 / 紫），字与字之间只换深浅。
        // 换一张时整张图的色调跟着变，用户一眼就能确认是新码；
        // 以前四个色值全挤在同一深蓝色系里，数字变了颜色却没变，看着像没反应。
        $hues = [
            [[24, 56, 108], [38, 72, 124], [16, 46, 94]],   // 墨蓝
            [[148, 36, 42], [120, 28, 34], [166, 50, 46]],  // 绛红
            [[20, 90, 66], [14, 76, 56], [28, 102, 76]],    // 深绿
            [[88, 42, 126], [74, 32, 108], [100, 54, 138]], // 紫
        ];
        $hue = $hues[random_int(0, count($hues) - 1)];
        // 有中文字体就用 TTF 直接画大字（清晰）；没有则用内置位图字体放大，
        // 两条路都保证字形在 104×34 的显示尺寸下足够大。
        $font = null;
        try {
            $font = self::font();
        } catch (\Throwable $e) {
            $font = null;
        }
        $ttf = $font !== null && function_exists('imagettftext');

        for ($i = 0; $i < $len; $i++) {
            $ch = mb_substr($code, $i, 1);
            $tc = imagecolorallocate($im, ...$hue[$i % count($hue)]);
            $angle = random_int(-11, 11);
            if ($ttf) {
                // 字号与基线都随机：字高参差反而更难被机器切分，肉眼依旧清楚
                $size = random_int(34, 44);
                $x = 8 + $i * 47 + random_int(0, 4);
                $y = random_int(48, 56);
                imagettftext($im, $size, $angle, $x, $y, $tc, $font, $ch);
                continue;
            }
            // 位图字体：先在小画布上画 5 号字体，再放大到目标尺寸
            $tmp = imagecreatetruecolor(12, 18);
            imagefilledrectangle($tmp, 0, 0, 12, 18, $bg);
            $tcSmall = imagecolorallocate($tmp, ...$hue[$i % count($hue)]);
            imagestring($tmp, 5, 1, 1, $ch, $tcSmall);
            $scaled = imagescale($tmp, 26, 40);
            $rot = imagerotate($scaled, $angle, $bg);
            imagecopy($im, $rot, 10 + $i * 47 + random_int(0, 4), random_int(10, 16), 0, 0, imagesx($rot), imagesy($rot));
            imagedestroy($tmp);
            imagedestroy($scaled);
            imagedestroy($rot);
        }
        // 细边框，和站内输入框风格一致
        $line = imagecolorallocate($im, 185, 201, 222);
        imagerectangle($im, 0, 0, $w - 1, $hgt - 1, $line);

        header('Content-Type: image/png');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        imagepng($im);
        imagedestroy($im);
        exit;
    }
}
