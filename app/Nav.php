<?php

declare(strict_types=1);

namespace App;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\Schema;
use Core\Util;

/**
 * 顶部导航菜单。
 *
 * 三类入口：
 *   builtin  —— 站内功能（论坛、最新、热门、精华、标签……），只记功能代号，链接由程序生成；
 *   thread   —— 指向某个主题的内部链接，只记主题 ID，渲染时拼当前站点的 index.php?r=thread.view；
 *   external —— 站外链接，存完整 URL，可设置新窗口打开。
 *
 * 为什么帖子链接只存 ID：论坛换域名、同时挂多个域名、或者整站挪到子目录时，
 * 存下来的绝对地址会全部失效；存 ID 每次按当前访问路径现拼，怎么搬都不会坏。
 */
final class Nav
{
    /**
     * 内置功能：代号 => [默认名称, 链接, 是否需要登录]。
     * 顺序只影响后台下拉框的排列，前台顺序以站长配置为准。
     */
    public const BUILTINS = [
        'home' => ['论坛', 'index.php', false],
        'latest' => ['最新', 'index.php?r=latest', false],
        'hot' => ['热门', 'index.php?r=hot', false],
        'featured' => ['精华', 'index.php?r=featured', false],
        'tags' => ['标签', 'index.php?r=tags', false],
        'releases' => ['版本发布', 'index.php?r=releases', false],
        'search' => ['搜索', 'index.php?r=search', false],
        'rss' => ['RSS', 'index.php?r=rss', false],
        'sitemap' => ['站点地图', 'index.php?r=sitemap', false],
        'newthread' => ['发帖', 'index.php?r=thread.compose', true],
        'favorites' => ['我的收藏', 'index.php?r=favorites', true],
        'drafts' => ['草稿箱', 'index.php?r=drafts', true],
        'messages' => ['私信', 'index.php?r=messages', true],
        'notifications' => ['通知', 'index.php?r=notifications', true],
        'profile' => ['我的主页', 'index.php?r=user.profile&id=self', true],
    ];

    /**
     * 内置功能对应的前台路由（只用于「当前页高亮」，与链接本身无关）。
     * 没写的按 key 同名匹配。
     */
    public const ROUTES = [
        'home' => ['home'],
        'tags' => ['tags', 'tag.view'],
        'releases' => ['releases'],
        'messages' => ['messages', 'message.view'],
        'profile' => ['user.profile'],
    ];

    /** 新装 / 未配置时的默认菜单：与旧版页头完全一致 */
    public static function defaultRows(): array
    {
        return [
            ['type' => 'builtin', 'key' => 'home', 'label' => '论坛', 'position' => 1],
            ['type' => 'builtin', 'key' => 'latest', 'label' => '最新', 'position' => 2],
            ['type' => 'builtin', 'key' => 'hot', 'label' => '热门', 'position' => 3],
            ['type' => 'builtin', 'key' => 'featured', 'label' => '精华', 'position' => 4],
            ['type' => 'builtin', 'key' => 'tags', 'label' => '标签', 'position' => 5],
        ];
    }

    /** 配置里存的是 JSON；解析失败或为空都回落到默认菜单 */
    public static function raw(): array
    {
        $raw = trim(Schema::setting('site.nav_items', ''));
        if ($raw === '') {
            return [];
        }
        $rows = json_decode($raw, true);
        return is_array($rows) ? $rows : [];
    }

    /**
     * 解析后的菜单项（已过滤非法项、按 position 排序）。
     * 传 $me 时会跳过「需要登录」的内置项，避免游客点进登录页。
     *
     * @return array<int,array{type:string,label:string,href:string,new:bool,login:bool}>
     */
    public static function items(?array $me = null): array
    {
        $rows = self::raw() ?: self::defaultRows();
        $out = [];
        foreach ($rows as $i => $r) {
            $it = self::normalize((array) $r, $i, $me);
            if ($it !== null) {
                $out[] = $it;
            }
        }
        if ($out === []) {
            // 配置被清空或全部失效时，至少保留「论坛」入口
            return [['type' => 'builtin', 'label' => '论坛', 'href' => 'index.php', 'new' => false, 'login' => false]];
        }
        return $out;
    }

    /** 单条归一化；不合法返回 null */
    private static function normalize(array $r, int $i, ?array $me): ?array
    {
        $type = (string) ($r['type'] ?? 'builtin');
        if (! in_array($type, ['builtin', 'thread', 'external'], true)) {
            $type = 'builtin';
        }
        $label = trim((string) ($r['label'] ?? ''));
        $openNew = ! empty($r['new']);
        $login = false;
        $key = '';

        if ($type === 'builtin') {
            $key = (string) ($r['key'] ?? '');
            if (! isset(self::BUILTINS[$key])) {
                return null;
            }
            [$name, $href, $needLogin] = self::BUILTINS[$key];
            if ($label === '') {
                $label = $name;
            }
            $login = $needLogin;
            if ($key === 'profile') {
                if (! $me) {
                    return null;
                }
                $href = 'index.php?r=user.profile&id=' . (int) $me['id'];
            }
        } elseif ($type === 'thread') {
            $id = (int) ($r['id'] ?? 0);
            if ($id <= 0) {
                return null;
            }
            $href = 'index.php?r=thread.view&id=' . $id;
            if ($label === '') {
                $label = '主题 #' . $id;
            }
        } else {
            $url = trim((string) ($r['url'] ?? ''));
            if (! self::validUrl($url)) {
                return null;
            }
            $href = $url;
            if ($label === '') {
                $label = $url;
            }
            // 站外链接默认新窗口打开，站长可以取消
            $openNew = array_key_exists('new', $r) ? $openNew : true;
        }

        if ($login && ! $me) {
            return null;
        }
        // 名称过长会撑坏页头，截到 12 个字（不截断会换行）
        $label = mb_substr($label, 0, 12);

        return [
            'type' => $type,
            'key' => $key,
            'label' => $label,
            'href' => $href,
            'new' => $openNew,
            'login' => $login,
            'position' => (int) ($r['position'] ?? ($i + 1)),
        ];
    }

    public static function validUrl(string $url): bool
    {
        if ($url === '') {
            return false;
        }
        if (preg_match('#^https?://[^\s]+$#i', $url)) {
            return true;
        }
        // 允许站内相对地址（以 / 开头），但挡掉 javascript: 之类
        return $url[0] === '/' && ! str_starts_with($url, '//');
    }

    /**
     * 保存表单。返回 [接受条数, 被丢弃的说明[]]。
     * 表单字段：type[i] / label[i] / key[i] / target[i] / new[i] / position[i]
     */
    public static function saveFrom(array $post): array
    {
        $types = (array) ($post['type'] ?? []);
        $labels = (array) ($post['label'] ?? []);
        $keys = (array) ($post['key'] ?? []);
        $targets = (array) ($post['target'] ?? []);
        $news = (array) ($post['new'] ?? []);
        $positions = (array) ($post['position'] ?? []);
        $drop = (array) ($post['drop'] ?? []);

        $rows = [];
        $skipped = [];
        foreach ($types as $i => $type) {
            $i = (int) $i;
            if (isset($drop[$i])) {
                continue;
            }
            $type = (string) $type;
            $label = trim((string) ($labels[$i] ?? ''));
            $key = (string) ($keys[$i] ?? '');
            $target = trim((string) ($targets[$i] ?? ''));

            // 整行空白 = 没有新增内容，静默跳过
            if ($label === '' && $target === '' && $type === 'builtin' && $key === '') {
                continue;
            }
            if ($type === 'builtin') {
                if (! isset(self::BUILTINS[$key])) {
                    if ($label !== '') {
                        $skipped[] = $label . '：没有选择站内功能';
                    }
                    continue;
                }
                $row = ['type' => 'builtin', 'key' => $key, 'label' => $label !== '' ? $label : self::BUILTINS[$key][0]];
            } elseif ($type === 'thread') {
                $id = (int) preg_replace('/\D+/', '', $target);
                if ($id <= 0) {
                    if ($label !== '' || $target !== '') {
                        $skipped[] = ($label !== '' ? $label : '帖子链接') . '：主题 ID 无效';
                    }
                    continue;
                }
                $row = ['type' => 'thread', 'id' => $id, 'label' => $label !== '' ? $label : '主题 #' . $id];
            } else {
                if (! self::validUrl($target)) {
                    if ($label !== '' || $target !== '') {
                        $skipped[] = ($label !== '' ? $label : $target) . '：只能填 http(s):// 地址或以 / 开头的站内路径';
                    }
                    continue;
                }
                $row = ['type' => 'external', 'url' => $target, 'label' => $label !== '' ? $label : $target];
            }
            $row['position'] = (int) ($positions[$i] ?? ($i + 1));
            $row['new'] = ! empty($news[$i]) ? 1 : 0;
            $rows[] = $row;
            if (count($rows) >= 20) {
                break;
            }
        }

        // 稳定排序：position 小的在前，同值按录入顺序
        $order = array_keys($rows);
        usort($order, static function ($a, $b) use ($rows) {
            return [$rows[$a]['position'], $a] <=> [$rows[$b]['position'], $b];
        });
        $sorted = [];
        foreach ($order as $idx) {
            $sorted[] = $rows[$idx];
        }

        Schema::saveSetting('site.nav_items', $sorted ? json_encode($sorted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '');
        return [count($sorted), $skipped];
    }

    public static function reset(): void
    {
        Schema::saveSetting('site.nav_items', '');
    }

    /** 前台渲染用：当前路由是否命中这个菜单项（高亮） */
    public static function matches(array $item, string $route): bool
    {
        if (($item['type'] ?? '') === 'builtin') {
            $key = (string) ($item['key'] ?? '');
            $routes = self::ROUTES[$key] ?? [$key];
            return in_array($route, $routes, true);
        }
        if (($item['type'] ?? '') === 'thread') {
            return $route === 'thread.view'
                && preg_match('/id=(\d+)/', (string) $item['href'], $m)
                && (int) ($_GET['id'] ?? 0) === (int) $m[1];
        }
        return false;
    }
}
