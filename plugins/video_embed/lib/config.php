<?php
/**
 * 视频嵌入 —— 配置、权限与缓存目录。
 *
 * 设置都存 settings 表的 video_embed.* 键，不需要建表。
 * 默认值偏宽松（启用插件即全站可用），需要收紧时在后台按版块 / 用户组设白名单。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\DB;
use Core\Schema;

/** 插件配置（带内存缓存，一页只读一次 settings） */
function ve_cfg(bool $reload = false): array
{
    static $cfg = null;
    if ($cfg !== null && ! $reload) return $cfg;

    $get = static function (string $k, string $def): string {
        try {
            return Schema::setting('video_embed.' . $k, $def);
        } catch (\Throwable $e) {
            return $def;
        }
    };

    return $cfg = [
        // 空数组 = 不限；否则只在这些版块里把链接变成播放器
        'forums' => ve_ids($get('forums', '')),
        // 空数组 = 所有用户组；否则只认这些组（按作者所属组判断）
        'groups' => ve_slugs($get('groups', '')),
        'danmaku' => $get('danmaku', '1') === '1',
        // 关掉就不访问 api.bilibili.com / 封面 CDN，只出轻量卡片（适合服务器不能出网的站点）
        'cover' => $get('cover', '1') === '1',
        'show_link' => $get('show_link', '1') === '1',
        'max_per_post' => max(1, min(20, (int) $get('max_per_post', '5'))),
    ];
}

/** 把 JSON 数组或逗号串解析成正整数列表 */
function ve_ids(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') return [];
    $list = json_decode($raw, true);
    if (! is_array($list)) $list = explode(',', $raw);
    $out = [];
    foreach ($list as $v) {
        $id = (int) $v;
        if ($id > 0) $out[$id] = true;
    }
    return array_keys($out);
}

/** 把 JSON 数组或逗号串解析成用户组 slug 列表 */
function ve_slugs(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') return [];
    $list = json_decode($raw, true);
    if (! is_array($list)) $list = explode(',', $raw);
    $out = [];
    foreach ($list as $v) {
        $s = strtolower(trim((string) $v));
        if ($s !== '' && preg_match('/^[a-z0-9_-]{1,32}$/', $s)) $out[$s] = true;
    }
    return array_keys($out);
}

/** 后台勾选结果 → 存库格式；空结果存空串（表示不限） */
function ve_list_json($raw): string
{
    $list = [];
    foreach ((array) $raw as $v) {
        $s = trim((string) $v);
        if ($s !== '') $list[$s] = true;
    }
    $list = array_keys($list);
    return $list ? (string) json_encode($list, JSON_UNESCAPED_UNICODE) : '';
}

/** 从 post.body 的 payload 里取所属版块（帖子行里没有 forum_id，走 thread 查并缓存） */
function ve_payload_forum(array $p): int
{
    if (! empty($p['forum_id'])) return (int) $p['forum_id'];
    $tid = (int) ($p['thread_id'] ?? 0);
    if ($tid <= 0) return 0;
    static $cache = [];
    if (! array_key_exists($tid, $cache)) {
        try {
            $cache[$tid] = (int) (DB::scalar(
                'SELECT forum_id FROM ' . DB::table('threads') . ' WHERE id = ?', [$tid]
            ) ?? 0);
        } catch (\Throwable $e) {
            $cache[$tid] = 0;
        }
    }
    return $cache[$tid];
}

/** 帖子作者命中的用户组 slug：站内显示的用户组 + 角色档位（两个都算，任一在白名单即通过） */
function ve_author_group_slugs(array $p): array
{
    $out = [];
    try {
        $g = \App\Group::of([
            'role' => (string) ($p['author_role'] ?? 'member'),
            'group_id' => $p['author_group'] ?? null,
        ]);
        if (! empty($g['slug'])) $out[] = (string) $g['slug'];
    } catch (\Throwable $e) {
        // 忽略，下面还有角色兜底
    }
    $role = strtolower((string) ($p['author_role'] ?? ''));
    if (in_array($role, ['guest', 'member', 'moderator', 'admin', 'founder'], true) && ! in_array($role, $out, true)) {
        $out[] = $role;
    }
    return $out ?: ['member'];
}

/** 当前登录用户命中的用户组 slug（编辑器面板用） */
function ve_user_group_slugs(?array $user): array
{
    $out = [];
    try {
        $slug = (string) (\App\Group::of($user)['slug'] ?? 'guest');
        if ($slug !== '') $out[] = $slug;
    } catch (\Throwable $e) {
        // 忽略
    }
    $role = strtolower((string) ($user['role'] ?? ''));
    if (in_array($role, ['guest', 'member', 'moderator', 'admin', 'founder'], true) && ! in_array($role, $out, true)) {
        $out[] = $role;
    }
    return $out ?: ['guest'];
}

/** 版块 + 作者用户组是否允许显示播放器 */
function ve_can_embed(int $forumId, $groupSlugs, array $cfg): bool
{
    if ($cfg['forums'] && $forumId > 0 && ! in_array($forumId, $cfg['forums'], true)) return false;
    if ($cfg['groups']) {
        $slugs = is_array($groupSlugs) ? $groupSlugs : [(string) $groupSlugs];
        if (! array_intersect($slugs, $cfg['groups'])) return false;
    }
    return true;
}

/** 缓存根目录（data/plugin-cache/video_embed，已被 data/.htaccess 禁止直读） */
function ve_cache_dir(string $sub = ''): string
{
    $base = NUCTALK_DATA . '/plugin-cache/video_embed';
    $dir = $sub === '' ? $base : $base . '/' . preg_replace('/[^a-z0-9_]/', '', $sub);
    if (! is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

/** 读 JSON 缓存文件；不存在或损坏返回 null */
function ve_cache_get(string $file): ?array
{
    if (! is_file($file)) return null;
    $raw = @file_get_contents($file);
    if ($raw === false || $raw === '') return null;
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

/** 写 JSON 缓存文件（失败静默，不影响页面输出） */
function ve_cache_put(string $file, array $data): void
{
    @file_put_contents(
        $file,
        (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        LOCK_EX
    );
}
