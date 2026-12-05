<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** 24 个小黄脸短码 → Unicode emoji 字符（零资源文件，直接内联字符）。 */
final class Emoji
{
    /** 短码 => [显示字符, 中文名] */
    public const MAP = [
        ':smile:' => ['😄', '微笑'], ':grin:' => ['😁', '咧嘴'],
        ':laugh:' => ['😂', '笑哭'], ':wink:' => ['😉', '眨眼'],
        ':cool:' => ['😎', '得意'], ':shy:' => ['😊', '害羞'],
        ':love:' => ['😍', '喜欢'], ':surprise:' => ['😲', '惊讶'],
        ':confused:' => ['😕', '疑惑'], ':thinking:' => ['🤔', '思考'],
        ':speechless:' => ['😶', '无语'], ':sweat:' => ['😅', '汗'],
        ':awkward:' => ['😬', '尴尬'], ':sad:' => ['😔', '难过'],
        ':cry:' => ['😢', '哭'], ':sob:' => ['😭', '大哭'],
        ':angry:' => ['😠', '生气'], ':rage:' => ['😡', '愤怒'],
        ':roll:' => ['🙄', '白眼'], ':sleepy:' => ['😪', '困'],
        ':dazed:' => ['😵', '发呆'], ':fear:' => ['😱', '惊恐'],
        ':tongue:' => ['😜', '调皮'], ':kiss:' => ['😘', '亲亲'],
    ];

    public static function render(string $html): string
    {
        $parts = preg_split('/(<pre\b[\s\S]*?<\/pre>|<code\b[\s\S]*?<\/code>)/i', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) return $html;
        foreach ($parts as $i => $part) {
            if (str_starts_with($part, '<pre') || str_starts_with($part, '<code')) continue;
            foreach (self::MAP as $code => [$char, $name]) {
                $part = str_replace($code, '<span class="emoji" title="' . $name . '">' . $char . '</span>', $part);
            }
            $parts[$i] = $part;
        }
        return implode('', $parts);
    }
}
