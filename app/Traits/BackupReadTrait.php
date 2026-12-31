<?php

declare(strict_types=1);

namespace App\Traits;

use App\Attachment;
use App\Hide;
use App\Search;
use Core\Env;
use Core\FileType;
use Core\Icon;
use Core\Migrator;
use Core\Storage;
use Core\Watermark;
use App\Backup;
use App\Favorites;
use App\Feature;
use App\Forum;
use App\Group;
use App\Message;
use App\MoveRequest;
use App\Penalty;
use App\User;
use Core\Auth;
use Core\DB;
use Core\Hook;
use Core\Mailer;
use Core\Markdown;
use Core\Perm;
use Core\Schema;
use Core\Throttle;
use Core\Util;
use Core\View;

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

trait BackupReadTrait
{


    public static function dir(): string
    {
        $dir = NUCTALK_DATA . '/backups';
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }



    /**
     * 列表：新备份（sidecar） + 旧版 backup-*.sqlite。
     * 按时间倒序，坏包也列出来（标 broken），方便用户自己删。
     */
    public static function list(): array
    {
        $dir = self::dir();
        $rows = [];

        foreach ((array) glob($dir . '/bk_*.json') as $jf) {
            $data = json_decode((string) @file_get_contents($jf), true);
            if (! is_array($data) || ($data['format'] ?? '') !== self::FORMAT) {
                continue;
            }
            $id = (string) ($data['id'] ?? '');
            if (! preg_match(self::ID_PATTERN, $id)) {
                continue;
            }
            $zipPath = $dir . '/' . $id . '.zip';
            if (! is_file($zipPath)) {
                $data['status'] = 'broken';
            }
            if (! empty($data['zip_bytes'])) {
                $data['zip_bytes'] = (int) $data['zip_bytes'];
            }
            $rows[] = self::summarize($data, $zipPath);
        }

        foreach ((array) glob($dir . '/backup-*.sqlite') as $f) {
            $name = basename($f);
            if (! preg_match(self::LEGACY_PATTERN, $name)) {
                continue;
            }
            $size = (int) @filesize($f);
            $rows[] = [
                'id' => $name,
                'name' => $name,
                'driver' => 'sqlite',
                'created_at' => gmdate('c', (int) @filemtime($f)),
                'size' => $size,
                'db_size' => $size,
                'att_count' => 0,
                'att_bytes' => 0,
                'include_attachments' => false,
                'status' => $size > 0 ? 'ok' : 'broken',
                'legacy' => true,
                'exists' => is_file($f),
            ];
        }

        usort($rows, static fn (array $a, array $b): int => strcmp((string) $b['created_at'], (string) $a['created_at']));
        return $rows;
    }



    /** 找到一份备份；id 只接受两种白名单格式，绝不接受路径。 */
    public static function find(string $id): ?array
    {
        $dir = self::dir();

        if (preg_match(self::ID_PATTERN, $id)) {
            $jsonPath = $dir . '/' . $id . '.json';
            $zipPath = $dir . '/' . $id . '.zip';
            if (! is_file($jsonPath)) {
                return null;
            }
            $data = json_decode((string) @file_get_contents($jsonPath), true);
            if (! is_array($data)) {
                return null;
            }
            return self::summarize($data, $zipPath) + ['json_path' => $jsonPath];
        }

        if (preg_match(self::LEGACY_PATTERN, $id)) {
            $path = $dir . '/' . $id;
            if (! is_file($path)) {
                return null;
            }
            $size = (int) @filesize($path);
            return [
                'id' => $id,
                'name' => $id,
                'driver' => 'sqlite',
                'created_at' => gmdate('c', (int) @filemtime($path)),
                'size' => $size,
                'db_size' => $size,
                'att_count' => 0,
                'att_bytes' => 0,
                'include_attachments' => false,
                'status' => $size > 0 ? 'ok' : 'broken',
                'legacy' => true,
                'exists' => true,
                'path' => $path,
            ];
        }

        return null;
    }



    /** 校验：大小、SHA-256、包内 manifest 的 id 是否对得上。 */
    public static function verify(string $id): array
    {
        $b = self::find($id);
        if ($b === null) {
            throw new \RuntimeException('备份不存在或名称不合法');
        }

        if ($b['legacy']) {
            $ok = is_file($b['path']) && (int) @filesize($b['path']) > 0;
            return [
                'ok' => $ok,
                'message' => $ok ? '旧版快照存在且非空（旧格式不做 SHA-256 校验）' : '旧版快照缺失或为空',
                'time' => time(),
            ];
        }

        $problems = [];
        $zipPath = $b['path'];
        if (! is_file($zipPath)) {
            $problems[] = '备份包不存在';
        } else {
            $size = (int) filesize($zipPath);
            if (! empty($b['zip_bytes']) && $size !== (int) $b['zip_bytes']) {
                $problems[] = '文件大小与记录不一致';
            }
            $sha = (string) hash_file('sha256', $zipPath);
            if (! empty($b['zip_sha256']) && ! hash_equals((string) $b['zip_sha256'], $sha)) {
                $problems[] = 'SHA-256 与记录不一致';
            }
            // 能读 ZIP 时，再核对包内 manifest；没有 zip 扩展就跳过这一层
            if (class_exists('\ZipArchive')) {
                $zip = new \ZipArchive();
                if ($zip->open($zipPath) === true) {
                    $raw = $zip->getFromName('manifest.json');
                    $zip->close();
                    $in = $raw === false ? null : json_decode($raw, true);
                    if (! is_array($in)) {
                        $problems[] = '包内 manifest.json 缺失或无法解析';
                    } elseif (($in['id'] ?? '') !== $b['id']) {
                        $problems[] = '包内 manifest 的 id 对不上';
                    }
                } else {
                    $problems[] = 'ZIP 无法打开';
                }
            }
        }

        return [
            'ok' => ! $problems,
            'message' => $problems ? implode('；', $problems) : '完好：大小、SHA-256、包内清单一致',
            'time' => time(),
        ];
    }



    /** 直接输出下载流；调用方负责鉴权与 CSRF，本方法只校验 id。 */
    public static function download(string $id): void
    {
        $b = self::find($id);
        if ($b === null) {
            throw new \RuntimeException('备份不存在或名称不合法');
        }

        $path = $b['legacy'] ? (string) $b['path'] : (string) $b['path'];
        if (! is_file($path)) {
            throw new \RuntimeException('备份文件已不存在，请刷新列表');
        }

        if ($b['legacy']) {
            $fileName = $b['name'];
            $mime = 'application/octet-stream';
        } else {
            // bk_20261208_142000_a1b2c3 → nuctalk-backup-20261208-142000.zip
            $stamp = substr((string) $b['id'], 3, 15);
            $fileName = 'nuctalk-backup-' . str_replace('_', '-', $stamp) . '.zip';
            $mime = 'application/zip';
        }

        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . (string) filesize($path));
        header('Content-Disposition: attachment; filename="' . $fileName . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        readfile($path);
        exit;
    }



    /** 删除备份；新备份同时删 ZIP 与 sidecar。 */
    public static function delete(string $id): bool
    {
        $b = self::find($id);
        if ($b === null) {
            throw new \RuntimeException('备份不存在或名称不合法');
        }

        if ($b['legacy']) {
            return @unlink((string) $b['path']);
        }

        $okZip = ! is_file($b['path']) || @unlink($b['path']);
        $okJson = ! is_file((string) $b['json_path']) || @unlink((string) $b['json_path']);
        return $okZip && $okJson;
    }



    /**
     * 恢复预检用的核心表条数概览。口径（恢复报告按同一口径对比当前值）：
     *   users = 全部账号；threads / posts = 未进回收站；attachments / forums = 全部行。
     * 任何一张表缺失（极老的库 / 迁移途中）只跳过该表，不让备份失败。
     *
     * @return array<string,int>
     */
    public static function tableCounts(): array
    {
        $map = [
            'users' => 'SELECT COUNT(*) FROM users',
            'threads' => 'SELECT COUNT(*) FROM threads WHERE deleted_at IS NULL',
            'posts' => 'SELECT COUNT(*) FROM posts WHERE deleted_at IS NULL',
            'attachments' => 'SELECT COUNT(*) FROM attachments',
            'forums' => 'SELECT COUNT(*) FROM forums',
        ];
        $out = [];
        foreach ($map as $k => $sql) {
            try {
                $out[$k] = (int) DB::scalar($sql);
            } catch (\Throwable $e) {
                // 表不存在：跳过
            }
        }
        return $out;
    }



    /**
     * 读取任意备份 ZIP 包内的 manifest.json（不信任包内内容，只解析返回）。
     * 供 App\Restore 预检外部包 / 计算回滚备份清单使用。
     */
    public static function manifestOf(string $zipPath): ?array
    {
        if (! is_file($zipPath) || ! class_exists('\ZipArchive')) {
            return null;
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return null;
        }
        $raw = $zip->getFromName('manifest.json');
        $zip->close();
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }



    private static function summarize(array $m, string $zipPath): array
    {
        $exists = is_file($zipPath);
        $bytes = $exists ? (int) filesize($zipPath) : (int) ($m['zip_bytes'] ?? 0);
        return [
            'id' => (string) ($m['id'] ?? ''),
            'name' => (string) ($m['id'] ?? '') . '.zip',
            'driver' => (string) ($m['driver'] ?? 'sqlite'),
            'created_at' => (string) ($m['created_at'] ?? gmdate('c')),
            'size' => $bytes,
            'db_size' => (int) ($m['database_bytes'] ?? 0),
            'att_count' => (int) ($m['attachments_count'] ?? 0),
            'att_bytes' => (int) ($m['attachments_bytes'] ?? 0),
            'include_attachments' => (bool) ($m['include_attachments'] ?? false),
            'status' => $exists ? (string) ($m['status'] ?? 'ok') : 'broken',
            'legacy' => false,
            'exists' => $exists,
            'zip_bytes' => (int) ($m['zip_bytes'] ?? 0),
            'zip_sha256' => (string) ($m['zip_sha256'] ?? ''),
            'app_version' => (string) ($m['app_version'] ?? ''),
            'schema_version' => (string) ($m['schema_version'] ?? ''),
            'purpose' => in_array((string) ($m['purpose'] ?? 'manual'), ['pre_restore', 'pre_upgrade'], true)
                ? (string) $m['purpose'] : 'manual',
            'counts' => is_array($m['counts'] ?? null) ? $m['counts'] : [],
            'storage' => is_array($m['storage'] ?? null) ? $m['storage'] : [],
            'path' => $zipPath,
        ];
    }



    private static function humanSize(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1048576) {
            return round($bytes / 1024, 1) . ' KB';
        }
        if ($bytes < 1073741824) {
            return round($bytes / 1048576, 1) . ' MB';
        }
        return round($bytes / 1073741824, 2) . ' GB';
    }
}
