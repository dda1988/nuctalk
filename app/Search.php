<?php

declare(strict_types=1);

namespace App;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\DB;
use Core\Util;
use Core\Emoji;

/** 全文搜索：双库通用的 LIKE 分词方案，支持标题/正文/作者/版块筛选与高亮。 */
final class Search
{
    /**
     * 搜索主题。$filters: q, forum_id, author, days, title_only, sort, page
     */
    public static function threads(array $filters, int $offset, int $limit): array
    {
        $q = trim((string) ($filters['q'] ?? ''));
        $where = ["t.deleted_at IS NULL", "p.is_first = 1", "p.status = 'published'"];
        $params = [];

        if ($q !== '') {
            $terms = self::terms($q);
            $orParts = [];
            foreach ($terms as $i => $term) {
                $like = '%' . $term . '%';
                if (! empty($filters['title_only'])) {
                    $orParts[] = "t.title LIKE :q{$i}";
                } else {
                    $orParts[] = "(t.title LIKE :q{$i} OR p.content_md LIKE :q{$i})";
                }
                $params["q{$i}"] = $like;
            }
            $where[] = '(' . implode(' OR ', $orParts) . ')';
        }
        if (! empty($filters['forum_id'])) {
            $where[] = 't.forum_id = :fid';
            $params['fid'] = (int) $filters['forum_id'];
        }
        // 当前访客无权访问的版块：结果里不能出现它们的标题与摘要
        $hidden = array_values(array_filter(array_map('intval', (array) ($filters['hidden'] ?? []))));
        if ($hidden) {
            $where[] = 't.forum_id NOT IN (' . implode(',', $hidden) . ')';
        }
        if (! empty($filters['author'])) {
            $where[] = 'u.username = :author';
            $params['author'] = trim((string) $filters['author']);
        }
        if (! empty($filters['days'])) {
            $days = max(1, min(3650, (int) $filters['days']));
            $where[] = 't.created_at >= :since';
            $params['since'] = gmdate('Y-m-d H:i:s', time() - $days * 86400);
        }

        $order = ($filters['sort'] ?? '') === 'new' ? 't.last_post_at DESC' : 't.last_post_at DESC';
        $sql = 'SELECT t.id, t.title, t.forum_id, t.view_count, t.reply_count, t.last_post_at,
                       CASE WHEN u.status = \'deleted\' THEN \'已注销用户\' ELSE u.username END AS author,
                       f.name AS forum_name,
                       SUBSTRING(p.content_md, 1, 160) AS snippet
                FROM threads t
                JOIN posts p ON p.thread_id = t.id AND p.is_first = 1
                JOIN users u ON u.id = t.user_id
                JOIN forums f ON f.id = t.forum_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY ' . $order . ' LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset;
        return DB::all($sql, $params);
    }

    public static function count(array $filters): int
    {
        $q = trim((string) ($filters['q'] ?? ''));
        $where = ["t.deleted_at IS NULL", "p.is_first = 1", "p.status = 'published'"];
        $params = [];
        if ($q !== '') {
            $terms = self::terms($q);
            $orParts = [];
            foreach ($terms as $i => $term) {
                $orParts[] = ! empty($filters['title_only'])
                    ? "t.title LIKE :q{$i}"
                    : "(t.title LIKE :q{$i} OR p.content_md LIKE :q{$i})";
                $params["q{$i}"] = '%' . $term . '%';
            }
            $where[] = '(' . implode(' OR ', $orParts) . ')';
        }
        if (! empty($filters['forum_id'])) {
            $where[] = 't.forum_id = :fid';
            $params['fid'] = (int) $filters['forum_id'];
        }
        // 当前访客无权访问的版块：结果里不能出现它们的标题与摘要
        $hidden = array_values(array_filter(array_map('intval', (array) ($filters['hidden'] ?? []))));
        if ($hidden) {
            $where[] = 't.forum_id NOT IN (' . implode(',', $hidden) . ')';
        }
        if (! empty($filters['author'])) {
            $where[] = 'u.username = :author';
            $params['author'] = trim((string) $filters['author']);
        }
        if (! empty($filters['days'])) {
            $days = max(1, min(3650, (int) $filters['days']));
            $where[] = 't.created_at >= :since';
            $params['since'] = gmdate('Y-m-d H:i:s', time() - $days * 86400);
        }
        $sql = 'SELECT COUNT(*) FROM threads t
                JOIN posts p ON p.thread_id = t.id AND p.is_first = 1
                JOIN users u ON u.id = t.user_id
                WHERE ' . implode(' AND ', $where);
        return (int) DB::scalar($sql, $params);
    }

    /** 中文按 2-gram，英文按空格分词 */
    private static function terms(string $q): array
    {
        $q = preg_replace('/\s+/u', ' ', $q) ?? $q;
        $parts = preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $terms = [];
        foreach ($parts as $part) {
            if (preg_match('/^[\x{4e00}-\x{9fa5}]+$/u', $part)) {
                $len = mb_strlen($part);
                if ($len <= 2) {
                    $terms[] = $part;
                } else {
                    for ($i = 0; $i < $len - 1; $i++) $terms[] = mb_substr($part, $i, 2);
                }
            } else {
                $terms[] = $part;
            }
        }
        return array_slice(array_values(array_unique($terms)), 0, 8);
    }

    /** 把 Markdown / BBCode / 表情短码还原成纯文本，用于列表摘要 */
    public static function plain(?string $text): string
    {
        $t = (string) $text;
        // 付费内容不进摘要。列表、搜索结果、个人主页的「片段」都走这里，
        // 如果直接把 [pay] 里的正文压成纯文本，等于把要买的内容白送出去。
        // 这里不依赖任何插件，纯粹是「不认识这个标记就整段丢掉」的兜底。
        $t = preg_replace('/\[pay(?:=\d{1,6})?\][\s\S]*?\[\/pay\]/i', ' ', $t) ?? $t;
        // 摘要被单边截断时（搜索取正文前 160 字），付费段可能只剩开标记没有闭标记，
        // 从开标记起整段丢弃，不能把付费正文漏进结果页。
        $t = preg_replace('/\[pay(?:=\d{1,6})?\][\s\S]*$/i', ' ', $t) ?? $t;
        // 回复可见同理：列表片段、搜索结果、meta/og 描述都从这里出，
        // 隐藏段的正文一旦被压进摘要，等于没锁。
        $t = \App\Hide::stripMd($t);
        $t = preg_replace('/```[\s\S]*?```/u', ' ', $t) ?? $t;
        $t = preg_replace('/`([^`]*)`/u', '$1', $t) ?? $t;
        // 图片连同尾部的位置参数 {align=center width=60} 一起去掉，摘要里不该出现这段
        $t = preg_replace('/!\[([^\]]*)\]\([^)]*\)(?:\{[^{}]*\})?/u', '$1', $t) ?? $t;
        $t = preg_replace('/\[([^\]]*)\]\([^)]*\)/u', '$1', $t) ?? $t;
        $t = preg_replace('/\[url=[^\]]*\](.*?)\[\/url\]/isu', '$1', $t) ?? $t;
        $t = preg_replace('/\[(b|i|u|s|quote|code|img)\](.*?)\[\/\1\]/isu', '$2', $t) ?? $t;
        // 新版语义色 / 高亮 / 旧版颜色字号：摘要里只留文字
        $t = preg_replace('/\[\/?(?:c=[a-z]+|color=#[0-9a-fA-F]{3,8}|size=\d{1,2})\]/i', '', $t) ?? $t;
        $t = preg_replace('/==([^=\n]+?)==/', '$1', $t) ?? $t;
        $t = preg_replace('/^\s{0,3}(#{1,6}|>|[-*+]|\d+\.)\s+/mu', '', $t) ?? $t;
        $t = str_replace(['**', '~~', '__'], '', $t);
        $t = preg_replace('/(?<![\w*])[*_](\S(?:[^*_]*\S)?)[*_](?![\w*])/u', '$1', $t) ?? $t;
        $t = Emoji::stripCodes($t);
        $t = preg_replace('/\s+/u', ' ', $t) ?? $t;
        return trim($t);
    }

    /** 高亮关键词（输出安全的 HTML，先转义再包裹 mark） */
    public static function highlight(?string $text, string $q): string
    {
        $out = Util::e($text ?? '');
        foreach (self::terms($q) as $term) {
            $term = Util::e($term);
            if ($term === '') continue;
            $out = preg_replace('/(' . preg_quote($term, '/') . ')/iu', '<mark>$1</mark>', $out, 3) ?? $out;
        }
        return $out;
    }
}
