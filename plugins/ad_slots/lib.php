<?php
/**
 * 广告位插件：数据表 / 位置定义 / 前台渲染。
 *
 * 不引入第三方库，表在插件启用后的第一次请求时自动建好（CREATE TABLE IF NOT EXISTS）。
 * 广告内容按「站长填什么就输出什么」处理——这个输入框只有进得了后台的人才能打开，
 * 和正文的 Markdown 不是同一套信任级别，所以不做 HTML 转义。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

function ads_install(): void
{
    $isMy = \Core\DB::driver() === 'mysql';
    $id = $isMy ? 'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $int = 'BIGINT';
    $ts = $isMy ? 'DATETIME' : 'TEXT';
    $bool = $isMy ? 'TINYINT(1)' : 'INTEGER';
    $text = 'TEXT';
    $engine = $isMy ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $t = \Core\DB::table('ad_slots');

    \Core\DB::pdo()->exec("CREATE TABLE IF NOT EXISTS {$t} (
        id {$id},
        name VARCHAR(64) NOT NULL,
        position VARCHAR(16) NOT NULL DEFAULT 'top',
        kind VARCHAR(8) NOT NULL DEFAULT 'html',
        content {$text} NOT NULL,
        image VARCHAR(255) DEFAULT NULL,
        link VARCHAR(255) DEFAULT NULL,
        alt VARCHAR(120) DEFAULT NULL,
        starts_at {$ts} DEFAULT NULL,
        ends_at {$ts} DEFAULT NULL,
        is_active {$bool} NOT NULL DEFAULT 1,
        sort INTEGER NOT NULL DEFAULT 0,
        created_at {$ts} NOT NULL
    ){$engine}");

    // 0.13.5 只支持 HTML 广告；0.13.6 加了「图片广告」四列。
    // 老站点的表已经存在，CREATE TABLE IF NOT EXISTS 不会补列，这里单独探测一次。
    $real = \Core\DB::t('ad_slots');
    $has = static function (string $col) use ($real, $isMy): bool {
        if ($isMy) {
            return (bool) \Core\DB::scalar(
                'SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
                [$real, $col]
            );
        }
        foreach (\Core\DB::all('PRAGMA table_info(`' . $real . '`)') as $row) {
            if ((string) ($row['name'] ?? '') === $col) {
                return true;
            }
        }
        return false;
    };
    $add = [
        'kind' => "VARCHAR(8) NOT NULL DEFAULT 'html'",
        'image' => 'VARCHAR(255) DEFAULT NULL',
        'link' => 'VARCHAR(255) DEFAULT NULL',
        'alt' => 'VARCHAR(120) DEFAULT NULL',
    ];
    foreach ($add as $col => $def) {
        if (! $has($col)) {
            // $t 已经是「带反引号的全名」，不能再包一层
            \Core\DB::pdo()->exec('ALTER TABLE ' . $t . ' ADD COLUMN `' . $col . '` ' . $def);
        }
    }
}

/** 可选投放位置（值与 layout 钩子一一对应） */
function ads_positions(): array
{
    return [
        'top' => '页面顶部通栏（导航下方）',
        'list' => '版块列表上方',
        'thread' => '主题帖内（首帖与回复之间）',
        'footer' => '页脚上方',
    ];
}

/**
 * 渲染某个位置的所有生效广告。
 * 生效条件：is_active=1，且当前时间在 [starts_at, ends_at] 内（留空表示不限）。
 */
function ads_render(string $pos): string
{
    if (! isset(ads_positions()[$pos])) {
        return '';
    }
    try {
        $rows = \Core\DB::all(
            'SELECT * FROM ' . \Core\DB::table('ad_slots') . ' WHERE position = ? AND is_active = 1 ORDER BY sort, id',
            [$pos]
        );
    } catch (\Throwable $e) {
        return '';
    }
    $now = gmdate('Y-m-d H:i:s');
    $html = '';
    foreach ($rows as $r) {
        $start = trim((string) ($r['starts_at'] ?? ''));
        $end = trim((string) ($r['ends_at'] ?? ''));
        if ($start !== '' && $start > $now) {
            continue;
        }
        if ($end !== '' && $end < $now) {
            continue;
        }
        $kind = (string) ($r['kind'] ?? 'html');
        if ($kind === 'image') {
            // 图片广告：后台只填地址，由插件拼 <img>，避免站长为了发一张横幅去写 HTML。
            // 跳转链接可留空（纯展示图）；带链接时统一 nofollow + sponsored。
            $src = trim((string) ($r['image'] ?? ''));
            if ($src === '') {
                continue;
            }
            $alt = trim((string) ($r['alt'] ?? '')) ?: (string) $r['name'];
            $pic = '<img src="' . \Core\Util::e($src) . '" alt="' . \Core\Util::e($alt) . '"'
                . ' loading="lazy" referrerpolicy="no-referrer">';
            $url = trim((string) ($r['link'] ?? ''));
            $body = $url !== ''
                ? '<a href="' . \Core\Util::e($url) . '" target="_blank" rel="noopener nofollow sponsored">' . $pic . '</a>'
                : $pic;
        } else {
            $body = trim((string) $r['content']);
        }
        if ($body === '') {
            continue;
        }
        $html .= '<div class="ad-slot" data-ad="' . (int) $r['id'] . '" data-kind="' . \Core\Util::e($kind) . '">' . $body . '</div>';
    }
    if ($html === '') {
        return '';
    }
    return in_array($pos, ['top', 'footer'], true)
        ? '<div class="wrap ad-wrap">' . $html . '</div>'
        : '<div class="ad-wrap ad-wrap-in">' . $html . '</div>';
}
