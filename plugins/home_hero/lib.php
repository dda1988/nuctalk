<?php
/**
 * 首页轮播与榜单：建表 / 取数据 / 渲染。
 *
 * 数据全部走 DB::table()，前缀随站点配置；表在该插件第一次被访问时建好。
 * 图片两种来源：
 *   - 上传：文件存 data/plugin-assets/home_hero/img-<hex>.<ext>，前台由核心的
 *     index.php?r=plugin.asset 输出（data/ 整体禁读，不能直接 <img src>）
 *   - 外链：后台填完整 http(s) 地址，原样输出
 * 两者在库里用「文件名格式」区分：匹配 img-<16hex>.<ext> 的当上传图，否则当 URL。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** 建表（幂等） */
function hero_install(): void
{
    $isMy = \Core\DB::driver() === 'mysql';
    $id = $isMy ? 'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $ts = $isMy ? 'DATETIME' : 'TEXT';
    $bool = $isMy ? 'TINYINT(1)' : 'INTEGER';
    $engine = $isMy ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $t = \Core\DB::table('hero_slides');

    \Core\DB::pdo()->exec("CREATE TABLE IF NOT EXISTS {$t} (
        id {$id},
        title VARCHAR(80) NOT NULL DEFAULT '',
        subtitle VARCHAR(160) NOT NULL DEFAULT '',
        image VARCHAR(255) NOT NULL,
        link VARCHAR(255) NOT NULL DEFAULT '',
        sort INTEGER NOT NULL DEFAULT 0,
        is_active {$bool} NOT NULL DEFAULT 1,
        created_at {$ts} NOT NULL
    ){$engine}");

    // v0.15.17 起：一条轮播可以是「手动上传的图」，也可以是「自动从帖子取图」。
    // 用 VARCHAR 而不是 TEXT：MySQL 的 TEXT 不能带默认值，VARCHAR 两边都通。
    foreach ([
        ['kind', "VARCHAR(12) NOT NULL DEFAULT 'image'"],
        ['auto_src', "VARCHAR(12) NOT NULL DEFAULT 'latest'"],
        ['auto_forum', 'INTEGER NOT NULL DEFAULT 0'],
        ['auto_limit', 'INTEGER NOT NULL DEFAULT 3'],
    ] as [$col, $ddl]) {
        if (! hero_has_column($t, $col)) {
            \Core\DB::pdo()->exec("ALTER TABLE {$t} ADD COLUMN {$col} {$ddl}");
        }
    }
}

/** 表里是否已有这一列。插件自己的表结构升级用它判断，不碰核心 Migrator */
function hero_has_column(string $table, string $col): bool
{
    try {
        if (\Core\DB::driver() === 'mysql') {
            return (bool) \Core\DB::all("SHOW COLUMNS FROM {$table} LIKE ?", [$col]);
        }
        foreach (\Core\DB::all("PRAGMA table_info({$table})") as $r) {
            if ((string) ($r['name'] ?? '') === $col) {
                return true;
            }
        }
    } catch (\Throwable $e) {
        // 表还没建好 / 权限不足，当作没有这一列
    }
    return false;
}

/** 后台配置（带默认值，缺设置项也不会报错） */
function hero_config(): array
{
    $count = (int) (\Core\Schema::setting('hero.list_count', '4'));
    $interval = (int) (\Core\Schema::setting('hero.interval', '5'));
    return [
        'show_slides' => \Core\Schema::setting('hero.slides', '1') === '1',
        'show_lists' => \Core\Schema::setting('hero.lists', '1') === '1',
        'count' => max(3, min(8, $count ?: 4)),
        'interval' => max(3, min(12, $interval ?: 5)),
    ];
}

/** 轮播图列表；$onlyActive 为 true 时只取启用的 */
function hero_slides(bool $onlyActive = false): array
{
    $sql = 'SELECT * FROM ' . \Core\DB::table('hero_slides');
    if ($onlyActive) {
        $sql .= ' WHERE is_active = 1';
    }
    return \Core\DB::all($sql . ' ORDER BY sort, id');
}

/** 库里存的图片字段 → 浏览器地址 */
/**
 * 输出前的最后一道协议闸门。后台保存时已经校验过，这里防的是历史脏数据
 * 或有人直接改库：协议相对外链（//evil.com）、javascript:、data: 一律不吐到首页。
 */
function hero_safe_url(string $url): string
{
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    return preg_match('#^(https?://|/(?!/)|index\.php|assets/)#i', $url) ? $url : '';
}

function hero_img_url(string $image): string
{
    $image = trim($image);
    if ($image === '') {
        return '';
    }
    if (preg_match('/^img-[a-f0-9]{16}\.(png|jpg|webp|gif)$/', $image)) {
        return \Core\Plugin::assetUrl('home_hero', $image);
    }
    return hero_safe_url($image);
}

/** 删除上传的图片文件（外链地址不动，也不去猜文件路径） */
function hero_remove_image(string $image): void
{
    if (preg_match('/^img-[a-f0-9]{16}\.(png|jpg|webp|gif)$/', $image)) {
        @unlink(\Core\Plugin::assetDir('home_hero') . '/' . $image);
    }
}

/**
 * 榜单查询：hot / featured / latest。
 *
 * 三处都过一遍「该访客看不到的版块」——榜单是首页最容易漏权限的地方，
 * 一个隐藏版块的主题挂在热门里，等于把版块名字和标题一起公开了。
 */
function hero_threads(string $mode, int $limit, ?array $me): array
{
    $limit = max(1, min(10, $limit));
    $hidden = \App\Forum::hiddenFor($me);
    $sql = 'SELECT t.id, t.title, t.reply_count, t.view_count, t.last_post_at,
                   CASE WHEN u.status = \'deleted\' THEN \'已注销用户\' ELSE u.username END AS author
            FROM threads t JOIN users u ON u.id = t.user_id
            WHERE t.deleted_at IS NULL AND t.status = ?';
    $args = ['published'];

    if ($hidden) {
        $sql .= ' AND t.forum_id NOT IN (' . implode(',', array_fill(0, count($hidden), '?')) . ')';
        $args = array_merge($args, $hidden);
    }

    if ($mode === 'hot') {
        // 「本周」按最后回复时间卡 30 天：否则沉了三年的高回复老帖会一直霸榜
        $sql .= ' AND t.last_post_at >= ?';
        $args[] = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
        $sql .= ' ORDER BY (t.reply_count * 4 + t.view_count) DESC, t.last_post_at DESC';
    } elseif ($mode === 'featured') {
        $sql .= ' AND t.is_featured = 1 ORDER BY t.last_post_at DESC';
    } else {
        $sql .= ' ORDER BY t.last_post_at DESC';
    }
    $sql .= ' LIMIT ' . $limit;

    try {
        return \Core\DB::all($sql, $args);
    } catch (\Throwable $e) {
        return [];
    }
}

/**
 * 自动条目：从帖子里取若干张卡片。
 *
 * 来源三选一：最新发布 / 本周热门 / 精华；另有一个独立的「限定版块」，
 * 对所有来源都生效（只取该版块的主题），不选=全站。
 * 旧数据的 auto_src='forum'（旧版「指定版块的最新主题」）按「最新发布 + 限定版块」
 * 处理；没选版块的旧 forum 条目返回空，不拿全站内容凑数。
 * 和榜单一样，全部先过 Forum::hiddenFor()。
 *
 * $scan > 0 时放宽 SQL 的 LIMIT，先多取候选再筛「有封面的」，
 * 避免前几条没图就把轮播凑不满（实际展示条数仍按 auto_limit）。
 */
function hero_auto_threads(array $row, ?array $me, int $scan = 0): array
{
    $src = (string) ($row['auto_src'] ?? 'latest');
    if (! in_array($src, ['forum', 'featured', 'hot', 'latest'], true)) {
        $src = 'latest';
    }
    $limit = max(1, min(6, (int) ($row['auto_limit'] ?? 3)));
    if ($scan > 0) {
        $limit = max($limit, min(120, $scan));
    }
    $forumId = max(0, (int) ($row['auto_forum'] ?? 0));

    $hidden = array_map('intval', \App\Forum::hiddenFor($me));
    if ($forumId > 0 && in_array($forumId, $hidden, true)) {
        return [];
    }
    if ($src === 'forum') {
        // 旧版「指定版块的最新主题」：必须真的选了版块，否则不拿全站内容充数
        if ($forumId <= 0) {
            return [];
        }
        $src = 'latest';
    }

    $sql = 'SELECT t.id, t.title, t.forum_id, t.last_post_at, f.name AS forum_name
            FROM threads t JOIN forums f ON f.id = t.forum_id
            WHERE t.deleted_at IS NULL AND t.status = ?';
    $args = ['published'];

    if ($hidden) {
        $sql .= ' AND t.forum_id NOT IN (' . implode(',', array_fill(0, count($hidden), '?')) . ')';
        $args = array_merge($args, $hidden);
    }

    // 限定版块对所有来源生效：选了就只在这个版块里取，没选才是全站
    if ($forumId > 0) {
        $sql .= ' AND t.forum_id = ?';
        $args[] = $forumId;
    }

    if ($src === 'hot') {
        $sql .= ' AND t.last_post_at >= ? ORDER BY (t.reply_count * 4 + t.view_count) DESC, t.last_post_at DESC';
        $args[] = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
    } elseif ($src === 'featured') {
        $sql .= ' AND t.is_featured = 1 ORDER BY t.last_post_at DESC';
    } else {
        $sql .= ' ORDER BY t.last_post_at DESC';
    }

    try {
        return \Core\DB::all($sql . ' LIMIT ' . $limit, $args);
    } catch (\Throwable $e) {
        return [];
    }
}

/**
 * 一批主题的封面图：先找附件里的第一张图，再退到正文里手贴的图。
 * 只认站内附件路由和 http(s)/assets 链接，data: 之类一律不要。
 */
function hero_covers(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (! $ids) {
        return [];
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $map = [];

    try {
        $rows = \Core\DB::all(
            "SELECT a.id, p.thread_id FROM attachments a JOIN posts p ON p.id = a.post_id
             WHERE p.thread_id IN ({$in}) AND a.mime LIKE 'image/%' ORDER BY a.id",
            $ids
        );
        foreach ($rows as $r) {
            $tid = (int) $r['thread_id'];
            if (! isset($map[$tid])) {
                $map[$tid] = 'index.php?r=attachment.download&id=' . (int) $r['id'];
            }
        }
    } catch (\Throwable $e) {
        // 附件表不存在（老站点）时继续走正文
    }

    $rest = array_values(array_diff($ids, array_keys($map)));
    if ($rest) {
        $in2 = implode(',', array_fill(0, count($rest), '?'));
        try {
            $posts = \Core\DB::all(
                "SELECT thread_id, content_html, content_md FROM posts
                 WHERE thread_id IN ({$in2}) AND is_first = 1 ORDER BY id",
                $rest
            );
            foreach ($posts as $p) {
                $tid = (int) $p['thread_id'];
                if (isset($map[$tid])) {
                    continue;
                }
                $url = '';
                if (preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', (string) $p['content_html'], $m)) {
                    $url = $m[1];
                } elseif (preg_match('/!\[[^\]]*\]\(([^)\s]+)/', (string) $p['content_md'], $m)) {
                    $url = $m[1];
                }
                // 只认能安全放进 <img src> 的地址；外链图可能防盗链，失败时前台会退回文字底
                if ($url !== '' && preg_match('#^(https?://|index\.php\?r=attachment|assets/)#i', $url)) {
                    $map[$tid] = $url;
                }
            }
        } catch (\Throwable $e) {
            // 取不到图就算了，前台有文字兜底
        }
    }

    return $map;
}

/**
 * 没图时的底色。按条目 id 取一个固定色调，同一张卡片每次刷新颜色不变。
 * 六个色相都压得偏暗（白字要压得住），但两端留够明度差，不然在四格里
 * 看起来就是一个黑块、看不出是渐变。
 */
function hero_tint(int $seed): array
{
    $pal = [
        ['#1D3B5C', '#3E6E9E'],
        ['#17423C', '#2F6E5E'],
        ['#2E2751', '#574A8F'],
        ['#362A1E', '#6B5238'],
        ['#3A2739', '#6B4A63'],
        ['#24343D', '#456B78'],
    ];
    return $pal[abs($seed) % count($pal)];
}

/**
 * 后台的行 → 前台要渲染的卡片。
 *
 * 手动条目一张一行；自动条目按来源展开成 1–6 张。展开后的卡片统一成
 * img/title/sub/link 四项，视图就不用再关心它原本是哪种类型。
 */
function hero_view_slides(array $rows, ?array $me): array
{
    $out = [];
    foreach ($rows as $r) {
        $sid = (int) $r['id'];
        if ((string) ($r['kind'] ?? 'image') === 'auto') {
            $want = max(1, min(6, (int) ($r['auto_limit'] ?? 3)));
            // 多取一批候选：只把「能取到封面图」的帖子放进轮播，
            // 没图的帖子不再变成纯渐变文字卡；不足 $want 条就按实际有图的展示
            $cands = hero_auto_threads($r, $me, $want * 8);
            if (! $cands) {
                continue;
            }
            $covers = hero_covers(array_map(static fn (array $t): int => (int) $t['id'], $cands));
            $picked = 0;
            foreach ($cands as $t) {
                $tid = (int) $t['id'];
                $img = (string) ($covers[$tid] ?? '');
                if ($img === '') {
                    continue;
                }
                $out[] = [
                    'img' => $img,
                    'title' => (string) $t['title'],
                    'sub' => trim((string) ($t['forum_name'] ?? '') . ' · ' . \Core\Util::timeAgo((string) $t['last_post_at'])),
                    'link' => 'index.php?r=thread.view&id=' . $tid,
                    'tid' => $tid,
                    'sid' => $sid,
                ];
                if (++$picked >= $want) {
                    break;
                }
            }
            continue;
        }
        $img = hero_img_url((string) $r['image']);
        $title = (string) $r['title'];
        // 既没图又没字的手动条目没有可看的内容，别在首页留一张空卡
        if ($img === '' && $title === '') {
            continue;
        }
        $out[] = [
            'img' => $img,
            'title' => $title,
            'sub' => (string) $r['subtitle'],
            'link' => hero_safe_url((string) $r['link']),
            'tid' => 0,
            'sid' => $sid,
        ];
    }

    // 自动条目的封面已在上面按候选批量取好；手动条目的图直接来自后台字段
    return $out;
}

/** 首页要输出的整块 HTML（轮播 + 三栏）。没有任何内容时返回空串，不占位置。 */
function hero_render(): string
{
    $cfg = hero_config();
    $me = \Core\Auth::user();
    $slides = $cfg['show_slides'] ? hero_view_slides(hero_slides(true), $me) : [];
    $lists = [];
    if ($cfg['show_lists']) {
        $defs = [
            ['key' => 'hot', 'title' => '本周热门', 'more' => 'index.php?r=hot', 'hint' => '回复'],
            ['key' => 'featured', 'title' => '精华主题', 'more' => 'index.php?r=featured', 'hint' => ''],
            ['key' => 'latest', 'title' => '最新发布', 'more' => 'index.php?r=latest', 'hint' => ''],
        ];
        foreach ($defs as $d) {
            $d['rows'] = hero_threads($d['key'], $cfg['count'], $me);
            $lists[] = $d;
        }
        // 三个框全空（全新站点）时不要留三张空卡片
        if (! array_filter($lists, static fn (array $l): bool => ! empty($l['rows']))) {
            $lists = [];
        }
    }
    if (! $slides && ! $lists) {
        return '';
    }

    ob_start();
    include __DIR__ . '/views/hero.php';
    return (string) ob_get_clean();
}
