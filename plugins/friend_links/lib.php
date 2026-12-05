<?php
/**
 * 友情链接插件：表结构 / 读取 / 页脚渲染。
 *
 * 友链是「站长审核过的外站」，因此统一 target=_blank + rel="noopener nofollow"，
 * 既不传递权重，也不给外站操作 window.opener 的机会。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

function links_install(): void
{
    $isMy = \Core\DB::driver() === 'mysql';
    $id = $isMy ? 'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $ts = $isMy ? 'DATETIME' : 'TEXT';
    $bool = $isMy ? 'TINYINT(1)' : 'INTEGER';
    $engine = $isMy ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $t = \Core\DB::table('friend_links');

    \Core\DB::pdo()->exec("CREATE TABLE IF NOT EXISTS {$t} (
        id {$id},
        name VARCHAR(64) NOT NULL,
        url VARCHAR(255) NOT NULL,
        logo VARCHAR(255) DEFAULT NULL,
        description VARCHAR(160) DEFAULT NULL,
        sort INTEGER NOT NULL DEFAULT 0,
        is_active {$bool} NOT NULL DEFAULT 1,
        created_at {$ts} NOT NULL
    ){$engine}");
}

/** @return array<int,array> */
function links_all(bool $onlyActive = true): array
{
    try {
        $sql = 'SELECT * FROM ' . \Core\DB::table('friend_links')
            . ($onlyActive ? ' WHERE is_active = 1' : '')
            . ' ORDER BY sort, id';
        return \Core\DB::all($sql);
    } catch (\Throwable $e) {
        return [];
    }
}

/** 页脚友链条：最多 18 条，多了给「全部」入口 */
function links_footer(): string
{
    $rows = links_all();
    if ($rows === []) {
        return '';
    }
    $shown = array_slice($rows, 0, 18);
    $items = '';
    foreach ($shown as $r) {
        $logo = trim((string) ($r['logo'] ?? ''));
        $img = $logo !== ''
            ? '<img src="' . \Core\Util::e($logo) . '" alt="" loading="lazy" referrerpolicy="no-referrer"'
                . ' onerror="this.remove()">'
            : '';
        $items .= '<a href="' . \Core\Util::e((string) $r['url']) . '" target="_blank" rel="noopener nofollow"'
            . ' title="' . \Core\Util::e((string) ($r['description'] ?? '')) . '">' . $img
            . '<span>' . \Core\Util::e((string) $r['name']) . '</span></a>';
    }
    $more = count($rows) > 18
        ? '<a class="flinks-more" href="index.php?r=plugin.page&amp;slug=friend_links">全部 ' . count($rows) . ' 个 ›</a>'
        : '<a class="flinks-more" href="index.php?r=plugin.page&amp;slug=friend_links">全部友链 ›</a>';

    return '<section class="flinks"><div class="wrap">'
        . '<span class="flinks-lab">友情链接</span>'
        . '<div class="flinks-list">' . $items . '</div>'
        . $more
        . '</div></section>';
}
