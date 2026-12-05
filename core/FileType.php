<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 文件真实类型识别（带降级链）。
 *
 * 为什么不能只用 finfo：libmagic 依赖 PHP 自带的 magic 数据库文件，
 * 而虚拟主机常见的 open_basedir 会把那个数据库拦在允许目录之外，
 * 结果 finfo 静默返回空字符串。此前的代码把空字符串当成「类型不符」，
 * 于是所有上传（附件、图片、头像）在那种主机上全军覆没——用户看到的就是
 * 「编辑器不能上传」「头像换不了」。
 *
 * 现在的策略：依次尝试 finfo → mime_content_type → getimagesize，
 * 任一拿到可信结果就用；全都拿不到时**不直接拒绝**，而是退回
 * 「按扩展名 + 危险内容特征」判断，既不误杀正常文件，也挡住伪装脚本。
 */
final class FileType
{
    /** 可信的 MIME。拿不到时返回空串，调用方据此走降级分支 */
    public static function detect(string $path): string
    {
        // 1. finfo（最准，但在受限主机上可能不可用）
        if (class_exists('\finfo')) {
            $mime = @(new \finfo(FILEINFO_MIME_TYPE))->file($path);
            if (is_string($mime) && $mime !== '' && $mime !== 'application/octet-stream') {
                return trim(strtolower(explode(';', $mime)[0]));
            }
        }
        // 2. mime_content_type（同样依赖 libmagic，作为补充）
        if (function_exists('mime_content_type')) {
            $mime = @mime_content_type($path);
            if (is_string($mime) && $mime !== '' && $mime !== 'application/octet-stream') {
                return trim(strtolower(explode(';', $mime)[0]));
            }
        }
        // 3. 图片用 getimagesize 反推：不依赖 libmagic，纯解析文件头
        $img = @getimagesize($path);
        if (is_array($img) && ! empty($img['mime'])) {
            return strtolower((string) $img['mime']);
        }
        return '';
    }

    /** 是否真的是图片（且能解析出宽高） */
    public static function isImage(string $path): bool
    {
        if (str_starts_with(self::detect($path), 'image/')) {
            return true;
        }
        $img = @getimagesize($path);
        return is_array($img) && ! empty($img[0]);
    }

    /**
     * 内容里是否带可执行特征。
     * 用来兜住「类型识别不可用」时的最后一道防线：改后缀的 PHP/脚本会被拦下。
     *
     * 注意：文本特征（<?php 之类）只对纯文本类扩展名检查——PNG/ZIP 这类二进制
     * 文件里随机字节很容易恰好凑出 "<? " 或 "<%"，一刀切会把正常图片全拒掉。
     */
    public static function looksDangerous(string $path, string $ext = ''): bool
    {
        $fh = @fopen($path, 'rb');
        if (! $fh) {
            return true; // 读不了就当危险，宁可不收
        }
        $head = (string) fread($fh, 8192);
        fclose($fh);

        // 可执行文件/脚本的魔数——与扩展名无关，命中就拒
        $magic = [
            "\x7fELF",          // Linux 可执行
            "MZ",               // Windows PE
            "\xCA\xFE\xBA\xBE", // Mach-O fat
            "\xCF\xFA\xED\xFE", // Mach-O 64
            "\x00asm",          // WebAssembly
        ];
        foreach ($magic as $m) {
            if (str_starts_with($head, $m)) {
                return true;
            }
        }

        // shebang 脚本：只在文本扩展名上算危险（.sh 内容贴进 .txt 也只是文本）
        $textExts = ['txt', 'md', 'csv', ''];
        if (! in_array(strtolower($ext), $textExts, true)) {
            return false;
        }
        $low = strtolower($head);
        if (str_starts_with($low, '#!')) {
            return true;
        }
        foreach (['<?php', '<?=', '<%', '<?php ', 'eval(', 'base64_decode(', 'system(', 'shell_exec('] as $n) {
            if (str_contains($low, $n)) {
                return true;
            }
        }
        return false;
    }

    /** 该 MIME 是否在允许清单里（清单项含通配如 image/*） */
    public static function inList(string $mime, array $allowed): bool
    {
        $mime = strtolower(trim($mime));
        if ($mime === '') {
            return false;
        }
        foreach ($allowed as $a) {
            $a = strtolower(trim($a));
            if ($a === $mime) {
                return true;
            }
            if (str_ends_with($a, '/*') && str_starts_with($mime, substr($a, 0, -1))) {
                return true;
            }
            // jpg 与 jpeg、x-zip 之类同族写法互相兼容
            if (($a === 'image/jpg' && $mime === 'image/jpeg') || ($a === 'image/jpeg' && $mime === 'image/jpg')) {
                return true;
            }
        }
        return false;
    }
}
