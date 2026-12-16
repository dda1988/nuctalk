<?php

declare(strict_types=1);

namespace App;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\DB;
use Core\Migrator;

/**
 * 备份：把「数据库 + 附件」打成一份可带走的 ZIP。
 *
 * 设计边界（用户 2026-12-08 定稿，2026-12-16 起开放后台一键恢复）：
 *   - 只做手工生成，不做定时、不做升级前自动备份；
 *   - 后台「维护工具 → 备份管理」支持一键恢复（见 App\Restore），但开始前
 *     必先自动生成一份 purpose=pre_restore 的回滚点，失败自动回滚；
 *     恢复仅创始人 / 被授予 system.restore 的人可用，并要求再次输入密码；
 *   - MySQL 用纯 PHP 分卷导出，不依赖 shell / mysqldump；
 *   - 备份包不含 data/config.php、日志、旧备份。
 *
 * 产物是一对文件：
 *   data/backups/bk_20261208_142000_a1b2c3.zip
 *   data/backups/bk_20261208_142000_a1b2c3.json   ← sidecar，列表页快速读取
 *
 * ZIP 内：
 *   manifest.json
 *   RESTORE.txt
 *   database/db.sqlite            （SQLite）
 *   database/db-001.sql[.gz]      （MySQL，可多卷）
 *   attachments/<原始相对路径>
 */
final class Backup
{
    public const FORMAT = 'nuctalk-backup-1';

    /** 单卷默认 8 MB，允许 2–32 MB */
    private const VOLUME_DEFAULT_MB = 8;
    private const VOLUME_MIN_MB = 2;
    private const VOLUME_MAX_MB = 32;

    /** 新备份 id：bk_YYYYmmdd_HHiiss_六位十六进制 */
    private const ID_PATTERN = '/^bk_\d{8}_\d{6}_[0-9a-f]{6}$/';
    /** 旧版快照：backup-YYYYmmdd-HHiiss.sqlite */
    private const LEGACY_PATTERN = '/^backup-\d{8}-\d{6}\.sqlite$/';

    public static function dir(): string
    {
        $dir = NUCTALK_DATA . '/backups';
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    /**
     * 生成一份完整备份。
     *
     * @param array{include_attachments?:bool,volume_mb?:int,gzip?:bool,purpose?:string} $opts
     *        purpose：manual（手工，默认）| pre_restore（恢复前自动生成的回滚点）
     * @return array 备份摘要（与 list() 单项同构）
     */
    public static function create(array $opts = []): array
    {
        @set_time_limit(0);

        $includeAtt = (bool) ($opts['include_attachments'] ?? true);
        $gzip = (bool) ($opts['gzip'] ?? true);
        $purpose = ($opts['purpose'] ?? 'manual') === 'pre_restore' ? 'pre_restore' : 'manual';
        $volumeMb = (int) ($opts['volume_mb'] ?? self::VOLUME_DEFAULT_MB);
        $volumeMb = max(self::VOLUME_MIN_MB, min(self::VOLUME_MAX_MB, $volumeMb));

        $dir = self::dir();
        $id = 'bk_' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(3));
        $tmp = $dir . '/.tmp_' . $id;
        $tmpZip = $dir . '/.tmp_' . $id . '.zip';

        if (! @mkdir($tmp . '/database', 0775, true)) {
            throw new \RuntimeException('无法创建临时目录，请检查 data/backups 是否可写');
        }

        try {
            if (DB::driver() === 'mysql') {
                $db = self::buildMysql($tmp . '/database', $volumeMb * 1024 * 1024, $gzip);
            } else {
                $db = self::buildSqlite($tmp . '/database');
            }

            $att = $includeAtt ? self::scanAttachments() : ['files' => [], 'count' => 0, 'bytes' => 0];

            $manifest = [
                'format' => self::FORMAT,
                'id' => $id,
                'created_at' => gmdate('c'),
                'app_version' => defined('NUCTALK_VERSION') ? NUCTALK_VERSION : '',
                'schema_version' => Migrator::VERSION,
                'driver' => DB::driver() === 'mysql' ? 'mysql' : 'sqlite',
                'table_prefix' => DB::prefix(),
                'php_version' => PHP_VERSION,
                'database_bytes' => $db['bytes'],
                'database_sha256' => $db['sha256'] ?? '',
                // 清单里不写服务器绝对路径，只留文件名、体积、校验值
                'database_files' => array_map(static function (array $f): array {
                    return ['name' => $f['name'], 'bytes' => $f['bytes'], 'sha256' => $f['sha256']];
                }, $db['files']),
                'attachments_count' => $att['count'],
                'attachments_bytes' => $att['bytes'],
                'include_attachments' => $includeAtt,
                'gzip' => DB::driver() === 'mysql' ? $gzip : false,
                'volume_bytes' => DB::driver() === 'mysql' ? $volumeMb * 1024 * 1024 : 0,
                // —— v1.2.3 追加的可选字段（旧包没有，恢复预检按缺省容忍）——
                // purpose：区分手工备份与恢复前自动生成的「回滚点」
                'purpose' => $purpose,
                // counts：核心表条数概览，用于恢复前预检的「会回退多少内容」
                'counts' => self::tableCounts(),
                // storage：生成备份时的图床策略摘要，用于恢复时提示云端图是否完整
                'storage' => self::storageSummary(),
                // 下面两项要等 ZIP 完成后才知道，包内先留空，真实值写 sidecar
                'zip_bytes' => 0,
                'zip_sha256' => '',
                'status' => 'ok',
            ];

            self::jsonWrite($tmp . '/manifest.json', $manifest);
            file_put_contents($tmp . '/RESTORE.txt', self::restoreGuide($manifest));

            $entries = [
                ['name' => 'manifest.json', 'path' => $tmp . '/manifest.json'],
                ['name' => 'RESTORE.txt', 'path' => $tmp . '/RESTORE.txt'],
            ];
            foreach ($db['files'] as $f) {
                $entries[] = ['name' => 'database/' . $f['name'], 'path' => $f['path']];
            }
            foreach ($att['files'] as $f) {
                $entries[] = ['name' => 'attachments/' . $f['rel'], 'path' => $f['abs']];
            }

            self::writeZip($tmpZip, $entries);

            $zipBytes = (int) filesize($tmpZip);
            $zipSha = (string) hash_file('sha256', $tmpZip);

            $zipPath = $dir . '/' . $id . '.zip';
            if (! @rename($tmpZip, $zipPath)) {
                if (! @copy($tmpZip, $zipPath) || ! @unlink($tmpZip)) {
                    throw new \RuntimeException('备份包落盘失败');
                }
            }

            $manifest['zip_bytes'] = $zipBytes;
            $manifest['zip_sha256'] = $zipSha;
            $manifest['status'] = 'ok';
            self::jsonWrite($dir . '/' . $id . '.json', $manifest);

            return self::summarize($manifest, $zipPath);
        } catch (\Throwable $e) {
            @unlink($tmpZip);
            self::rmTree($tmp);
            throw $e;
        } finally {
            // 成功时也清：数据库临时文件已进 ZIP，不再需要
            self::rmTree($tmp);
        }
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

    // ---------------------------------------------------------------- 生成

    /** SQLite：VACUUM INTO 物理快照，避免直接复制 WAL 状态不一致的活库。 */
    private static function buildSqlite(string $dir): array
    {
        $target = $dir . '/db.sqlite';
        DB::pdo()->exec('VACUUM INTO ' . DB::pdo()->quote($target));
        clearstatcache(true, $target);
        $size = (int) @filesize($target);
        if ($size <= 0) {
            throw new \RuntimeException('SQLite 快照生成失败：文件为空');
        }
        return [
            'files' => [[
                'name' => 'db.sqlite',
                'path' => $target,
                'bytes' => $size,
                'sha256' => (string) hash_file('sha256', $target),
            ]],
            'bytes' => $size,
            'sha256' => (string) hash_file('sha256', $target),
        ];
    }

    /**
     * MySQL：纯 PHP 逻辑导出，按体积切卷。
     * 每卷都是可独立执行的 SQL 片段（SET NAMES + 若干 DROP/CREATE/INSERT）。
     */
    private static function buildMysql(string $dir, int $volumeBytes, bool $gzip): array
    {
        $pdo = DB::pdo();
        $prefix = DB::prefix();

        $all = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
        $tables = [];
        foreach ($all as $t) {
            $t = (string) $t;
            if ($prefix === '' || str_starts_with($t, $prefix)) {
                $tables[] = $t;
            }
        }
        sort($tables, SORT_STRING);
        if (! $tables) {
            throw new \RuntimeException('当前数据库里没有可导出的表');
        }

        $state = ['fh' => null, 'idx' => 0, 'bytes' => 0, 'files' => []];

        $openVol = static function () use (&$state, $dir, $gzip): void {
            $state['idx']++;
            $state['bytes'] = 0;
            $plain = $dir . '/db-' . str_pad((string) $state['idx'], 3, '0', STR_PAD_LEFT) . '.sql';
            $state['current'] = $plain;
            $state['fh'] = fopen($plain, 'wb');
            if ($state['fh'] === false) {
                throw new \RuntimeException('无法写入 SQL 分卷');
            }
            $head = "-- NucTalk MySQL backup, part {$state['idx']}\n"
                . "-- Generated at " . gmdate('c') . "\n"
                . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n";
            fwrite($state['fh'], $head);
            $state['bytes'] += strlen($head);
        };

        $closeVol = static function () use (&$state, $gzip): void {
            if ($state['fh'] === null) {
                return;
            }
            $tail = "\nSET FOREIGN_KEY_CHECKS=1;\n";
            fwrite($state['fh'], $tail);
            $state['bytes'] += strlen($tail);
            fclose($state['fh']);
            $state['fh'] = null;

            // openVol 会记下这一卷的明文路径
            $plain = (string) ($state['current'] ?? '');
            if ($plain === '' || ! is_file($plain)) {
                throw new \RuntimeException('SQL 分卷丢失');
            }

            $final = $plain;
            if ($gzip && function_exists('gzopen')) {
                $final = $plain . '.gz';
                $in = fopen($plain, 'rb');
                $out = gzopen($final, 'wb6');
                if ($in === false || $out === false) {
                    throw new \RuntimeException('SQL 分卷压缩失败');
                }
                while (! feof($in)) {
                    $buf = fread($in, 1048576);
                    if ($buf === '' || $buf === false) {
                        break;
                    }
                    gzwrite($out, $buf);
                }
                fclose($in);
                gzclose($out);
                @unlink($plain);
            }

            $state['files'][] = [
                'name' => basename($final),
                'path' => $final,
                'bytes' => (int) filesize($final),
                'sha256' => (string) hash_file('sha256', $final),
            ];
            $state['current'] = null;
        };

        $write = static function (string $sql) use (&$state, $openVol, $closeVol, $volumeBytes): void {
            if ($state['fh'] === null) {
                $openVol();
            }
            if ($state['bytes'] > 0 && $state['bytes'] + strlen($sql) > $volumeBytes) {
                $closeVol();
                $openVol();
            }
            fwrite($state['fh'], $sql);
            $state['bytes'] += strlen($sql);
        };

        foreach ($tables as $t) {
            $quoted = '`' . str_replace('`', '``', $t) . '`';
            $createRow = $pdo->query('SHOW CREATE TABLE ' . $quoted)->fetch(\PDO::FETCH_NUM);
            $createSql = is_array($createRow) ? (string) ($createRow[1] ?? '') : '';
            if ($createSql === '') {
                throw new \RuntimeException('无法读取建表语句：' . $t);
            }
            $write("DROP TABLE IF EXISTS {$quoted};\n{$createSql};\n\n");

            $offset = 0;
            $page = 500;
            while (true) {
                $rows = $pdo->query('SELECT * FROM ' . $quoted . ' LIMIT ' . $page . ' OFFSET ' . $offset)
                    ->fetchAll(\PDO::FETCH_ASSOC);
                if (! $rows) {
                    break;
                }
                $cols = array_keys($rows[0]);
                $colList = '`' . implode('`,`', $cols) . '`';
                foreach ($rows as $row) {
                    $vals = [];
                    foreach ($cols as $c) {
                        $vals[] = self::sqlValue($pdo, $row[$c]);
                    }
                    $write('INSERT INTO ' . $quoted . ' (' . $colList . ') VALUES (' . implode(',', $vals) . ");\n");
                }
                $offset += count($rows);
                if (count($rows) < $page) {
                    break;
                }
            }
            $write("\n");
        }
        $closeVol();

        $bytes = 0;
        $shaParts = '';
        foreach ($state['files'] as $f) {
            $bytes += (int) $f['bytes'];
            $shaParts .= $f['sha256'];
        }

        return [
            'files' => $state['files'],
            'bytes' => $bytes,
            'sha256' => hash('sha256', $shaParts),
        ];
    }

    /** 单值转 SQL 字面量；非法 UTF-8 或含 NUL 的二进制用 0x 十六进制。 */
    private static function sqlValue(\PDO $pdo, $v): string
    {
        if ($v === null) {
            return 'NULL';
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        $s = (string) $v;
        if ($s === '') {
            return "''";
        }
        if (strpos($s, "\0") !== false || (function_exists('mb_check_encoding') && ! mb_check_encoding($s, 'UTF-8'))) {
            return '0x' . bin2hex($s);
        }
        return $pdo->quote($s);
    }

    /** 递归扫描附件；只收真实文件，跳过符号链接。 */
    private static function scanAttachments(): array
    {
        $root = NUCTALK_DATA . '/uploads';
        $files = [];
        $count = 0;
        $bytes = 0;
        if (! is_dir($root)) {
            return ['files' => [], 'count' => 0, 'bytes' => 0];
        }

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if (! $file->isFile() || $file->isLink()) {
                continue;
            }
            $abs = $file->getPathname();
            $rel = str_replace('\\', '/', substr($abs, strlen($root) + 1));
            if ($rel === '' || str_starts_with($rel, '..')) {
                continue;
            }
            $size = (int) $file->getSize();
            $files[] = ['rel' => $rel, 'abs' => $abs, 'bytes' => $size];
            $count++;
            $bytes += $size;
        }

        usort($files, static fn (array $a, array $b): int => strcmp($a['rel'], $b['rel']));
        return ['files' => $files, 'count' => $count, 'bytes' => $bytes];
    }

    // ---------------------------------------------------------------- ZIP

    /** @param array<int,array{name:string,path:string}> $entries */
    private static function writeZip(string $path, array $entries): void
    {
        @unlink($path);

        if (class_exists('\ZipArchive')) {
            $zip = new \ZipArchive();
            if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('无法创建备份压缩包');
            }
            foreach ($entries as $e) {
                if (! is_file($e['path'])) {
                    $zip->close();
                    @unlink($path);
                    throw new \RuntimeException('待打包文件缺失：' . $e['name']);
                }
                if (! $zip->addFile($e['path'], $e['name'])) {
                    $zip->close();
                    @unlink($path);
                    throw new \RuntimeException('写入压缩包失败：' . $e['name']);
                }
            }
            if (! $zip->close()) {
                @unlink($path);
                throw new \RuntimeException('备份压缩包收尾失败');
            }
            return;
        }

        self::writeZipFallback($path, $entries);
    }

    /**
     * 无 ZipArchive 时的最小 ZIP 写入器（store，不压缩）。
     * 附件本身多为图片/文档，SQL 已单独 gzip，不再二次压缩影响不大。
     *
     * @param array<int,array{name:string,path:string}> $entries
     */
    private static function writeZipFallback(string $path, array $entries): void
    {
        $fh = fopen($path, 'wb');
        if ($fh === false) {
            throw new \RuntimeException('无法创建备份压缩包');
        }

        $central = '';
        $offset = 0;
        $max = 0xFFFFFFFF;

        foreach ($entries as $e) {
            $size = (int) @filesize($e['path']);
            if ($size > $max) {
                fclose($fh);
                @unlink($path);
                throw new \RuntimeException('单个文件超过 4GB，当前环境不支持 ZIP64：' . $e['name']);
            }
            $name = str_replace('\\', '/', $e['name']);
            $start = $offset;

            $local = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, 0, 0, 0, 0, 0, strlen($name), 0)
                . $name;
            fwrite($fh, $local);

            $src = fopen($e['path'], 'rb');
            if ($src === false) {
                fclose($fh);
                @unlink($path);
                throw new \RuntimeException('读取失败：' . $e['name']);
            }
            $ctx = hash_init('crc32b');
            $written = 0;
            while (! feof($src)) {
                $buf = fread($src, 1048576);
                if ($buf === '' || $buf === false) {
                    break;
                }
                hash_update($ctx, $buf);
                fwrite($fh, $buf);
                $written += strlen($buf);
            }
            fclose($src);

            $crc = (int) hexdec(hash_final($ctx));
            $end = (int) ftell($fh);
            fseek($fh, $start + 14);
            fwrite($fh, pack('VVV', $crc, $written, $written));
            fseek($fh, $end);

            $central .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50,
                20,
                20,
                0x0800,
                0,
                0,
                0,
                $crc,
                $written,
                $written,
                strlen($name),
                0,
                0,
                0,
                0,
                0,
                $start
            ) . $name;

            $offset = $end;
        }

        $cdOffset = $offset;
        fwrite($fh, $central);
        fwrite($fh, pack('VvvvvVVv', 0x06054b50, 0, 0, count($entries), count($entries), strlen($central), $cdOffset, 0));
        fclose($fh);
    }

    // ---------------------------------------------------------------- 杂项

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

    /** 生成备份时的图床策略摘要（未启用时也记 local，旧包没有该字段） */
    private static function storageSummary(): array
    {
        $enabled = false;
        $policy = 'local';
        try {
            $enabled = \Core\Storage::enabled();
            $policy = \Core\Storage::policy();
        } catch (\Throwable $e) {
            // Storage 不可用（极老的包/中途升级）：按未启用记
        }
        return ['driver' => $enabled ? 's3' : 'local', 'policy' => $policy];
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
            'purpose' => ($m['purpose'] ?? 'manual') === 'pre_restore' ? 'pre_restore' : 'manual',
            'counts' => is_array($m['counts'] ?? null) ? $m['counts'] : [],
            'storage' => is_array($m['storage'] ?? null) ? $m['storage'] : [],
            'path' => $zipPath,
        ];
    }

    private static function jsonWrite(string $path, array $data): void
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            throw new \RuntimeException('备份清单编码失败');
        }
        $tmp = $path . '.tmp';
        if (file_put_contents($tmp, $json) === false) {
            throw new \RuntimeException('无法写入备份清单');
        }
        if (! @rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('备份清单落盘失败');
        }
    }

    private static function rmTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if ($f->isDir() && ! $f->isLink()) {
                @rmdir($f->getPathname());
            } else {
                @unlink($f->getPathname());
            }
        }
        @rmdir($dir);
    }

    private static function restoreGuide(array $m): string
    {
        $driver = ($m['driver'] ?? 'sqlite') === 'mysql' ? 'MySQL / MariaDB' : 'SQLite';
        $att = ! empty($m['include_attachments'])
            ? '是（' . (int) $m['attachments_count'] . ' 个文件，' . self::humanSize((int) $m['attachments_bytes']) . '）'
            : '否';

        $dbSteps = ($m['driver'] ?? 'sqlite') === 'mysql'
            ? <<<TXT
二、恢复 MySQL 数据库
  1. 停站或开启维护模式。
  2. 新建一个空库，字符集用 utf8mb4（不要在旧库上直接导入）。
  3. 按文件名顺序导入 database/ 下的分卷：
       gunzip db-001.sql.gz        # 如果卷是 .gz
       mysql -u 用户名 -p 库名 < db-001.sql
       mysql -u 用户名 -p 库名 < db-002.sql
     没有 gunzip 时可用：gzip -dc db-001.sql.gz | mysql -u 用户名 -p 库名
  4. 如果新库名或账号变了，改 data/config.php 里的 db.name / db.user / db.pass。
  5. 访问首页，确认主题、用户、附件都在。
TXT
            : <<<TXT
二、恢复 SQLite 数据库
  1. 停站或开启维护模式。
  2. 先备份现在的 data/db*.sqlite 与 data/config.php（恢复错了还能退回来）。
  3. 解压本包，把 database/db.sqlite 复制到 data/ 下，
     文件名以 data/config.php 里 db.path 指向的为准（常见是 data/nuctalk.sqlite）。
  4. 确保 data/ 可写，访问首页。
TXT;

        $time = (string) ($m['created_at'] ?? gmdate('c'));
        // 图床启用时补一段说明：opt 档本地有全套，all 档真的缺图，两种说法不能混
        $storageNote = '';
        try {
            $note = \Core\Storage::backupNote();
            if ($note !== '') {
                $storageNote = "\n六、对象存储\n  " . $note . "\n";
            }
        } catch (\Throwable $e) {
            $storageNote = '';
        }

        $guide = <<<TXT
叙核 NucTalk 完整备份包

生成时间：{$time}（UTC）
程序版本：{$m['app_version']}　　数据库结构：{$m['schema_version']}
数据库驱动：{$driver}　　表前缀：{$m['table_prefix']}
包含附件：{$att}

备份范围：数据库 + 附件。
不包含：data/config.php、日志、旧备份、程序本体。

--------------------------------------------------------------------
一、恢复前必读
--------------------------------------------------------------------
0. 后台「维护工具 → 备份管理」支持一键恢复（需创始人或被授予 system.restore 的账号，
   确认时要再输一次登录密码）：开始前会自动为当前站点生成一份回滚点，再把数据库与
   data/uploads/ 附件整体换回备份时点；失败自动回滚。恢复期间站点进入维护，恢复后
   全站用户（包括管理员）需要用备份时点的密码重新登录。
   换主机 / 换库名 / 换数据库账号也能用（SQL 不带库名与账号）；跨驱动、表前缀不同、
   账号缺少建表权限会被拦截。本段只作说明，也可以按下面步骤手工恢复。
1. 恢复是不可逆操作，先把当前站点的数据库与 data/config.php 再备份一份。
2. 尽量用「同版本或更高版本」的程序恢复，不做跨版本恢复承诺。
3. 恢复完如果页面报错，先去后台看错误日志或 data/logs/app-*.log。
4. 本包不包含 config.php；换域名/换库时配置要自己改。

{$dbSteps}

三、恢复附件
  把 attachments/ 目录下的内容，按原来的相对路径放回 data/uploads/。
  例如 attachments/2026/12/abc123 放回 data/uploads/2026/12/abc123。
  文件的真实类型记录在数据库里，文件名本身没有扩展名，不要改名。

四、恢复后自检
  [ ] 首页、版块页、主题页能打开
  [ ] 后台「维护工具」能打开，数据概览数字正常
  [ ] 附件能正常显示/下载
  [ ] 用管理员账号登录一次

五、安全提醒
  备份包等于整站数据，下载到本地后请及时删除服务器上的副本。
TXT;

        return $guide . $storageNote;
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
