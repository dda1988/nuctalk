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

trait RestoreRollbackTrait
{


    private static function stepRollback(array $state): array
    {
        $rid = (string) $state['rid'];
        $work = self::workDir($rid);
        $driver = (string) ($state['manifest']['driver'] ?? DB::driver());
        try {
            if ($driver === 'mysql') {
                return self::stepRollbackMysql($state);
            }
            // ---------- SQLite：优先用改名暂存的文件原样放回（最快、最接近原子） ----------
            $live = self::sqliteLivePath();
            $liveBak = $work . '/live.sqlite.bak';
            if (is_file($liveBak)) {
                self::ensureDb();
                DB::disconnect();
                clearstatcache();
                @unlink($live);
                @unlink($live . '-wal');
                @unlink($live . '-shm');
                if (! @rename($liveBak, $live)) {
                    throw new \RuntimeException('无法把恢复前的数据库文件放回原位（请检查 data/ 写权限）');
                }
                DB::init($GLOBALS['config']);
            } elseif (! empty($state['db_swapped'])) {
                // 没有暂存文件（极少见）：用回滚点里的 SQLite 库重新换回去
                self::rollbackSqliteFromBackup($state);
            }
            self::revertAttachmentsFast($state);
            return self::finishRollback($state);
        } catch (\Throwable $e) {
            return self::rollbackFailed($state, $e->getMessage());
        }
    }



    /** SQLite 回滚兜底：从回滚备份里解出 db.sqlite 换回去 */
    private static function rollbackSqliteFromBackup(array $state): void
    {
        $rbId = (string) ($state['rollback_id'] ?? '');
        $b = $rbId !== '' ? Backup::find($rbId) : null;
        if (! is_array($b) || ! is_file((string) $b['path'])) {
            throw new \RuntimeException('回滚点的备份文件已不存在');
        }
        $zip = new \ZipArchive();
        if ($zip->open((string) $b['path']) !== true) {
            throw new \RuntimeException('回滚点 ZIP 无法打开');
        }
        $raw = $zip->getFromName('database/db.sqlite');
        $zip->close();
        if (! is_string($raw) || ! str_starts_with($raw, "SQLite format 3\0")) {
            throw new \RuntimeException('回滚点里没有有效的 SQLite 数据库');
        }
        $work = self::workDir((string) $state['rid']);
        $tmp = $work . '/rollback-db.sqlite';
        if (@file_put_contents($tmp, $raw) === false) {
            throw new \RuntimeException('无法写出回滚数据库文件');
        }
        self::ensureDb();
        DB::disconnect();
        clearstatcache();
        $live = self::sqliteLivePath();
        @unlink($live);
        @unlink($live . '-wal');
        @unlink($live . '-shm');
        if (! @rename($tmp, $live)) {
            if (! @copy($tmp, $live)) {
                throw new \RuntimeException('无法把回滚数据库放回原位');
            }
            @unlink($tmp);
        }
        DB::init($GLOBALS['config']);
        $chk = (string) DB::pdo()->query('PRAGMA integrity_check')->fetchColumn();
        if (strtolower(trim($chk)) !== 'ok') {
            throw new \RuntimeException('回滚后的数据库完整性检查失败：' . mb_substr($chk, 0, 120));
        }
    }



    /** 附件回滚：有 uploads.bak 就改名回去；原来没有 uploads 目录就把恢复出来的删掉 */
    private static function revertAttachmentsFast(array $state): void
    {
        $work = self::workDir((string) $state['rid']);
        $uploads = NUCTALK_DATA . '/uploads';
        $bak = $work . '/uploads.bak';
        if (is_dir($bak)) {
            if (is_dir($uploads)) {
                $failed = $work . '/uploads.failed-' . bin2hex(random_bytes(3));
                if (! @rename($uploads, $failed)) {
                    self::rmTree($uploads);
                }
            }
            if (! @rename($bak, $uploads)) {
                throw new \RuntimeException('无法把恢复前的附件目录放回原位');
            }
            return;
        }
        if (! empty($state['att_swapped']) && empty($state['uploads_existed_before'])) {
            self::rmTree($uploads);
        }
    }



    private static function stepRollbackMysql(array $state): array
    {
        try {
            $rbId = (string) ($state['rollback_id'] ?? '');
            $b = $rbId !== '' ? Backup::find($rbId) : null;
            if ($b === null || ! is_file((string) $b['path'])) {
                throw new \RuntimeException('回滚点备份已不存在，无法自动回滚');
            }
            // 从未真正动过数据库 / 附件：不用重放
            if (empty($state['db_touched']) && empty($state['att_swapped']) && empty($state['db_swapped'])) {
                return self::finishRollback($state);
            }
            if (! empty($state['db_touched']) || ! empty($state['db_swapped'])) {
                $rbManifest = Backup::manifestOf((string) $b['path']);
                if (! is_array($rbManifest) || ($rbManifest['driver'] ?? '') !== 'mysql') {
                    throw new \RuntimeException('回滚点清单异常');
                }
                $vols = is_array($rbManifest['database_files'] ?? null) ? $rbManifest['database_files'] : [];
                if (! $vols) {
                    throw new \RuntimeException('回滚点里没有 MySQL 分卷');
                }
                $rbWork = self::workDir((string) $state['rid']) . '/rb';
                $idx = (int) ($state['rb_index'] ?? 0);
                if ($idx >= count($vols)) {
                    // 所有分卷已重放完：放回附件并收尾
                    self::revertAttachmentsFast($state);
                    return self::finishRollback($state);
                }
                $vol = $vols[$idx];
                $name = (string) ($vol['name'] ?? '');
                if (! preg_match('/^db-\d{3}\.sql(\.gz)?$/', $name)) {
                    throw new \RuntimeException('回滚点分卷名不合法');
                }
                $extDir = $rbWork . '/database';
                $path = $extDir . '/' . $name;
                if (! is_file($path)) {
                    if (! is_dir($extDir) && ! @mkdir($extDir, 0700, true)) {
                        throw new \RuntimeException('无法创建回滚解压目录');
                    }
                    $zip = new \ZipArchive();
                    if ($zip->open((string) $b['path']) !== true) {
                        throw new \RuntimeException('回滚点 ZIP 无法打开');
                    }
                    $raw = $zip->getFromName('database/' . $name);
                    $zip->close();
                    if ($raw === false || strlen($raw) !== (int) ($vol['bytes'] ?? -1)
                        || ! hash_equals((string) ($vol['sha256'] ?? ''), hash('sha256', $raw))) {
                        throw new \RuntimeException('回滚点分卷校验失败：' . $name);
                    }
                    if (@file_put_contents($path, $raw) === false) {
                        throw new \RuntimeException('无法写出回滚分卷');
                    }
                }
                $sql = self::readVolume($path);
                self::ensureDb();
                $pdo = DB::pdo();
                $pdo->exec("SET SESSION sql_mode = ''");
                $pdo->exec('SET NAMES utf8mb4');
                $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
                $stmts = self::splitSql($sql);
                $n = 0;
                foreach ($stmts as $stmt) {
                    $n++;
                    $check = self::validateSql($stmt, DB::prefix());
                    if (empty($check['ok'])) {
                        throw new \RuntimeException('回滚 SQL 被安全校验拒绝：' . $check['reason']);
                    }
                    if ($check['type'] === 'create') {
                        [$stmt2, $rw, $badCol] = self::rewriteCollationsForServer($pdo, $stmt);
                        if ($badCol !== '') {
                            throw new \RuntimeException('回滚建表排序规则不兼容：' . $badCol);
                        }
                        $stmt = $stmt2;
                    }
                    try {
                        $pdo->exec($stmt);
                    } catch (\Throwable $e) {
                        throw new \RuntimeException('回滚执行失败（' . $name . ' 第 ' . $n . ' 条）：' . self::mysqlErrorHuman($e, false));
                    }
                }
                $state['rb_index'] = $idx + 1;
                $state['log'][] = ['t' => gmdate('c'), 'msg' => '回滚已重放分卷 ' . $name];
                if ($state['rb_index'] >= count($vols)) {
                    try {
                        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
                    } catch (\Throwable $e2) {
                    }
                    self::revertAttachmentsFast($state);
                    return self::finishRollback($state);
                }
                return $state;
            }
            // 只动过附件
            self::revertAttachmentsFast($state);
            return self::finishRollback($state);
        } catch (\Throwable $e) {
            return self::rollbackFailed($state, $e->getMessage());
        }
    }



    private static function rollbackFailed(array $state, string $msg): array
    {
        $state['rollback_error'] = $msg;
        $state['status'] = 'rollback_failed';
        $state['finished_at'] = gmdate('c');
        self::logLine($state, '自动回滚失败：' . $msg);
        try {
            self::writeRunLog($state);
        } catch (\Throwable $e) {
        }
        // 锁文件保留：站点维持维护状态，等待人工处理
        self::recordHistory($state);
        self::audit($state, 'restore.fail');
        return $state;
    }



    private static function finishRollback(array $state): array
    {
        try {
            self::ensureDb();
            try {
                DB::run('DELETE FROM sessions');
            } catch (\Throwable $e) {
                // 回滚后的旧库可能还没补 sessions 表，忽略
            }
            $prev = ($state['previous_maintenance'] ?? '0') === '1' ? '1' : '0';
            try {
                Schema::saveSetting('site.maintenance', $prev);
            } catch (\Throwable $e) {
                // 忽略
            }
            $state['status'] = 'rolled_back';
            $state['finished_at'] = gmdate('c');
            self::writeRunLog($state);
            self::recordHistory($state);
            self::audit($state, 'restore.rollback');
            self::cleanupWorkspace($state);
            @unlink(self::lockFile());
            self::logLine($state, '已回滚到恢复前状态');
            return $state;
        } catch (\Throwable $e) {
            return self::rollbackFailed($state, '收尾失败：' . $e->getMessage());
        }
    }



    /** 清理工作目录（不含状态 JSON）；日志另写到 data/logs/restore-*.log */
    private static function cleanupWorkspace(array $state): void
    {
        $rid = (string) ($state['rid'] ?? '');
        if (! preg_match(self::RID_PATTERN, $rid)) {
            return;
        }
        try {
            self::writeRunLog($state);
        } catch (\Throwable $e) {
            // 忽略
        }
        self::rmTree(self::workDir($rid));
        @unlink(self::rootDir() . '/' . $rid . '.run.lock');
    }



    private static function writeRunLog(array $state): void
    {
        $lines = [];
        $lines[] = 'rid=' . ($state['rid'] ?? '') . ' status=' . ($state['status'] ?? '') . ' time=' . gmdate('c');
        if (! empty($state['error'])) {
            $lines[] = 'error: ' . $state['error'];
        }
        if (! empty($state['rollback_error'])) {
            $lines[] = 'rollback_error: ' . $state['rollback_error'];
        }
        foreach ((array) ($state['log'] ?? []) as $l) {
            if (is_array($l)) {
                $lines[] = ($l['t'] ?? '') . ' ' . ($l['msg'] ?? '');
            }
        }
        foreach ($lines as $line) {
            \Core\Env::log('restore', $line);
        }
    }



    private static function recordHistory(array $state): void
    {
        try {
            $h = self::history();
            $rid = (string) ($state['rid'] ?? '');
            $rec = [
                'rid' => $rid,
                'at' => (string) ($state['finished_at'] ?? $state['updated_at'] ?? gmdate('c')),
                'created_at' => (string) ($state['created_at'] ?? ''),
                'status' => (string) ($state['status'] ?? ''),
                'source_type' => (string) ($state['source']['type'] ?? 'backup'),
                'source_name' => (string) ($state['source']['name'] ?? ''),
                'source_id' => (string) ($state['source']['id'] ?? ''),
                'rollback_id' => (string) ($state['rollback_id'] ?? ''),
                'operator_name' => (string) ($state['operator_name'] ?? ''),
                'error' => $state['error'] ?? null,
                'rollback_error' => $state['rollback_error'] ?? null,
                'collation_rewrites' => (int) ($state['collation_rewrites'] ?? 0),
            ];
            $out = [];
            foreach ($h as $row) {
                if (($row['rid'] ?? '') === $rid) {
                    continue;
                }
                $out[] = $row;
            }
            array_unshift($out, $rec);
            self::writeJsonFile(self::historyFile(), array_slice($out, 0, 10));
        } catch (\Throwable $e) {
            // 历史写失败不影响主流程
        }
    }
}
