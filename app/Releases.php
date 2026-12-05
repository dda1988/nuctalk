<?php

declare(strict_types=1);

namespace App;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\Schema;

/**
 * 版本发布记录 —— 前台「版本发布」页与后台 → 版本发布 共用。
 *
 * 为什么不用建表：
 *   版本是低频数据（一年十几条），查一次全量比建表 + 迁移 + 索引划算；
 *   存在 settings 里还能跟着现有的数据库导出/备份走，升级时不用补表。
 *   单条记录用 JSON 数组存，键名见 normalize()。
 *
 * 下载地址一律存完整 URL（指向 Gitee 发行版附件）：官方站不落安装包，
 * 省主机空间，也避免「站挂了连包都下不到」以外的第二份不一致。
 */
final class Releases
{
    /** settings 里的键名 */
    public const KEY = 'release.items';

    /** 功能开关：默认关闭。这是给「自己发布程序版本」的站点用的，
     *  普通论坛装了不该凭空多出一个页面和页脚入口，需要时到后台打开。 */
    public const ENABLE_KEY = 'release.enabled';

    /** 渠道：beta=公测，stable=正式 */
    public const CHANNELS = ['beta' => '公测版', 'stable' => '正式版'];

    /** 单条说明正文的上限（字符），防止误粘整篇日志把 settings 撑爆 */
    private const NOTES_MAX = 20000;

    /** 是否启用版本发布页（默认关闭） */
    public static function enabled(): bool
    {
        return Schema::setting(self::ENABLE_KEY, '0') === '1';
    }

    public static function setEnabled(bool $on): void
    {
        Schema::saveSetting(self::ENABLE_KEY, $on ? '1' : '0');
    }

    /**
     * 全部版本，按「发布日期倒序、同日期按版本号倒序」。
     * 解析失败、某条字段非法都只丢那一条，不影响整页。
     *
     * @return array<int,array<string,mixed>>
     */
    public static function all(): array
    {
        $raw = trim(Schema::setting(self::KEY, ''));
        if ($raw === '') {
            return [];
        }
        $rows = json_decode($raw, true);
        if (! is_array($rows)) {
            return [];
        }
        $out = [];
        foreach ($rows as $i => $r) {
            if (! is_array($r)) {
                continue;
            }
            $row = self::normalize($r, (int) $i);
            if ($row['version'] === '') {
                continue; // 没版本号的空行直接跳过（后台留几行空行是常态）
            }
            $out[] = $row;
        }
        usort($out, static function (array $a, array $b): int {
            $d = strcmp($b['date'], $a['date']);
            if ($d !== 0) {
                return $d;
            }
            return version_compare($b['version'], $a['version']);
        });
        return $out;
    }

    /**
     * 当前版本：有且仅有一条被标 current 时用它；
     * 否则回落为列表中最新的一条（站长忘了标也不会让页面空着）。
     *
     * @param array<int,array<string,mixed>>|null $items 传已取好的列表可省一次解析
     */
    public static function current(?array $items = null): ?array
    {
        $items ??= self::all();
        foreach ($items as $it) {
            if (! empty($it['current'])) {
                return $it;
            }
        }
        return $items[0] ?? null;
    }

    /**
     * 后台保存：把表单里的多行记录规范化后写回。
     *
     * @param array $post 原始 $_POST
     * @return array{0:int,1:array<int,string>,2:int} [写入条数, 逐行错误, 被跳过的空行数]
     */
    public static function saveFrom(array $post): array
    {
        $rowsIn = $post['release'] ?? [];
        if (! is_array($rowsIn)) {
            $rowsIn = [];
        }
        $out = [];
        $errors = [];
        $blank = 0;
        $currentSeen = false;

        foreach (array_values($rowsIn) as $i => $r) {
            if (! is_array($r)) {
                continue;
            }
            if (! empty($r['del'])) {
                continue; // 勾了「删除」的行直接丢弃，不进库
            }
            $row = self::normalize($r, (int) $i, $err);
            if ($err !== []) {
                // 出错的行仍然保存（非法字段已在 normalize 里被清空），
                // 这样站长改一处就能再提交，不用把整段更新说明重填一遍。
                foreach ($err as $e) {
                    $errors[] = '第 ' . ($i + 1) . ' 条：' . $e;
                }
            }
            if ($row['version'] === '') {
                $blank++;
                continue;
            }
            // 只认第一个「当前版本」标记，多标不会把页面搞出两个高亮
            if ($row['current']) {
                if ($currentSeen) {
                    $row['current'] = false;
                } else {
                    $currentSeen = true;
                }
            }
            $out[] = $row;
        }

        // 万一某条说明里混进了非法 UTF-8（从别处粘过来的 GBK 片段），
        // json_encode 会整体返回 false 并让 saveSetting 抛类型错误——宁可用替换符存下来，
        // 也不能让整页保存失败。
        $json = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            $json = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        Schema::saveSetting(self::KEY, $json === false ? '[]' : $json);

        return [count($out), $errors, $blank];
    }

    /** 后台「新增一行」用的空记录 */
    public static function blankRow(): array
    {
        return [
            'version' => '',
            'channel' => 'beta',
            'date' => gmdate('Y-m-d'),
            'notes' => '',
            'zip_url' => '',
            'zip_size' => 0,
            'zip_md5' => '',
            'up_url' => '',
            'up_size' => 0,
            'up_md5' => '',
            'thread_id' => 0,
            'current' => false,
        ];
    }

    /**
     * 单条规范化：宽进严出——后台手填的东西一律在这里洗一遍，
     * 前台渲染时就不用再判一遍类型，也不会把 javascript: 之类的地址带进页面。
     *
     * @param array<int,string>|null $errors 传入引用时收集该行错误
     */
    public static function normalize(array $r, int $i = 0, ?array &$errors = null): array
    {
        $err = [];

        $version = trim((string) ($r['version'] ?? ''));
        $version = ltrim($version, 'vV');
        if ($version !== '') {
            // 允许 1.0.3-beta / 1.0.3 / 1.0.3.1，不允许空格和路径符号
            if (! preg_match('/^[0-9][0-9A-Za-z._\-]{0,31}$/', $version)) {
                $err[] = '版本号只能由数字、字母、点、横线组成（如 1.0.3-beta）';
                $version = '';
            }
        }

        $channel = (string) ($r['channel'] ?? 'beta');
        if (! isset(self::CHANNELS[$channel])) {
            $channel = 'beta';
        }

        $date = trim((string) ($r['date'] ?? ''));
        if ($date !== '' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $err[] = '发布日期要写成 2026-12-05 这种格式';
            $date = '';
        }
        if ($date === '') {
            $date = gmdate('Y-m-d');
        }

        $zipUrl = self::url((string) ($r['zip_url'] ?? ''), $err, '整包地址');
        $upUrl = self::url((string) ($r['up_url'] ?? ''), $err, '升级包地址');

        $notes = (string) ($r['notes'] ?? '');
        $notes = str_replace(["\r\n", "\r"], "\n", $notes);
        $notes = trim($notes);
        if (mb_strlen($notes) > self::NOTES_MAX) {
            $notes = mb_substr($notes, 0, self::NOTES_MAX);
            $err[] = '更新说明超过 ' . self::NOTES_MAX . ' 字，已截断';
        }

        $md5 = static function (string $v, array &$err, string $label): string {
            $v = strtolower(trim($v));
            if ($v !== '' && ! preg_match('/^[a-f0-9]{32}$/', $v)) {
                $err[] = $label . ' 的 MD5 应为 32 位十六进制';
                return '';
            }
            return $v;
        };

        $row = [
            'version' => $version,
            'channel' => $channel,
            'date' => $date,
            'notes' => $notes,
            'zip_url' => $zipUrl,
            'zip_size' => max(0, (int) ($r['zip_size'] ?? 0)),
            'zip_md5' => $md5((string) ($r['zip_md5'] ?? ''), $err, '整包'),
            'up_url' => $upUrl,
            'up_size' => max(0, (int) ($r['up_size'] ?? 0)),
            'up_md5' => $md5((string) ($r['up_md5'] ?? ''), $err, '升级包'),
            'thread_id' => max(0, (int) ($r['thread_id'] ?? 0)),
            'current' => ! empty($r['current']),
        ];

        // 无条件写回：参数是可选的 nullable 引用，调用方不传时这里会自动创建变量。
        // 之前写成「不为 null 才写」，结果传 null 进来的调用方拿到的还是 null，
        // saveFrom 里 foreach ($err) 直接报 foreach on null。
        $errors = $err;
        return $row;
    }

    /** 只接受 http/https 绝对地址；空串放行（该版本可能只发了整包） */
    private static function url(string $v, array &$err, string $label): string
    {
        $v = trim($v);
        if ($v === '') {
            return '';
        }
        if (mb_strlen($v) > 500) {
            $err[] = $label . ' 太长（超过 500 字符）';
            return '';
        }
        if (! preg_match('#^https?://#i', $v)) {
            $err[] = $label . ' 必须以 http:// 或 https:// 开头';
            return '';
        }
        return $v;
    }

    /** 字节数 → 736 KB / 1.2 MB；后台留空时返回空串，不显示「0 B」 */
    public static function size(int $bytes): string
    {
        if ($bytes <= 0) {
            return '';
        }
        if ($bytes < 1048576) {
            return round($bytes / 1024, 1) . ' KB';
        }
        return round($bytes / 1048576, 2) . ' MB';
    }

    /** 版本号补上 v 前缀，页面上统一显示 v1.0.3-beta */
    public static function label(string $version): string
    {
        return 'v' . $version;
    }
}
