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

trait RestoreStateTrait
{


    public static function rootDir(): string
    {
        $dir = NUCTALK_DATA . '/restore';
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir;
    }



    public static function inboxDir(): string
    {
        $dir = NUCTALK_DATA . '/restore_inbox';
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir;
    }



    public static function lockFile(): string
    {
        return NUCTALK_DATA . '/restore.lock';
    }



    public static function locked(): bool
    {
        return is_file(self::lockFile());
    }



    /** 锁文件内容（读不到返回空数组） */
    public static function lockInfo(): array
    {
        $raw = @file_get_contents(self::lockFile());
        $d = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($d) ? $d : [];
    }



    public static function statePath(string $rid): string
    {
        return self::rootDir() . '/' . $rid . '.json';
    }



    public static function workDir(string $rid): string
    {
        return self::rootDir() . '/' . $rid;
    }



    public static function historyFile(): string
    {
        return self::rootDir() . '/history.json';
    }



    /** 最近恢复记录（新→旧，最多 10 条） */
    public static function history(): array
    {
        $raw = @file_get_contents(self::historyFile());
        $d = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($d) ? array_values(array_filter($d, 'is_array')) : [];
    }



    /** 最近一次恢复（没有返回 null） */
    public static function latest(): ?array
    {
        $h = self::history();
        return $h[0] ?? null;
    }



    /**
     * 收件目录（data/restore_inbox/）里的 zip 清单：只列文件名 / 大小 / 时间，不解析。
     * @return array<int,array{name:string,bytes:int,mtime:int}>
     */
    public static function inboxFiles(): array
    {
        $dir = self::inboxDir();
        $rows = [];
        foreach ((array) glob($dir . '/*.zip') as $f) {
            $name = basename((string) $f);
            if (! preg_match(self::INBOX_PATTERN, $name) || ! is_file($f)) {
                continue;
            }
            $rows[] = ['name' => $name, 'bytes' => (int) @filesize($f), 'mtime' => (int) @filemtime($f)];
        }
        usort($rows, static fn (array $a, array $b): int => $b['mtime'] <=> $a['mtime']);
        return array_slice($rows, 0, self::MAX_INBOX_FILES);
    }



    private static function jsonOut(array $data, int $code = 200): void
    {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }



    public static function loadState(string $rid): ?array
    {
        if (! preg_match(self::RID_PATTERN, $rid)) {
            return null;
        }
        $raw = @file_get_contents(self::statePath($rid));
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        $d = json_decode($raw, true);
        return is_array($d) ? $d : null;
    }



    private static function saveState(array $state): void
    {
        $rid = (string) ($state['rid'] ?? '');
        if (! preg_match(self::RID_PATTERN, $rid)) {
            throw new \RuntimeException('恢复任务编号不合法');
        }
        $path = self::statePath($rid);
        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            throw new \RuntimeException('恢复状态编码失败');
        }
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(3));
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            throw new \RuntimeException('无法写入恢复状态文件，请检查 data/restore 是否可写');
        }
        @chmod($tmp, 0600);
        if (! @rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('恢复状态落盘失败');
        }
    }



    private static function writeJsonFile(string $path, array $data): void
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true)) {
            throw new \RuntimeException('无法创建目录：' . $dir);
        }
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            throw new \RuntimeException('JSON 编码失败');
        }
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(3));
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            throw new \RuntimeException('无法写入文件：' . basename($path));
        }
        @chmod($tmp, 0600);
        if (! @rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('文件落盘失败：' . basename($path));
        }
    }



    private static function logLine(array $state, string $msg): void
    {
        try {
            \Core\Env::log('restore', '[' . ($state['rid'] ?? '?') . '] ' . $msg);
        } catch (\Throwable $e) {
            // 日志失败不影响流程
        }
    }



    private static function audit(array $state, string $action): void
    {
        $uid = (int) ($state['operator_id'] ?? 0);
        if ($uid <= 0) {
            return;
        }
        try {
            if (! DB::ready()) {
                DB::init($GLOBALS['config']);
            }
            User::audit($uid, $action, 'backup', 0);
        } catch (\Throwable $e) {
            // 数据库正在替换途中，审计写不进去时不阻断恢复
        }
    }



    private static function setTokenCookie(string $token, int $expires = 0): void
    {
        $path = Auth::cookiePath();
        $secure = ! empty($GLOBALS['config']['app']['https']);
        setcookie(self::TOKEN_COOKIE, $token, [
            'expires' => $expires > 0 ? $expires : time() + 86400,
            'path' => $path,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }



    private static function clearTokenCookie(): void
    {
        setcookie(self::TOKEN_COOKIE, '', [
            'expires' => time() - 42000,
            'path' => Auth::cookiePath(),
            'secure' => ! empty($GLOBALS['config']['app']['https']),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }



    private static function tokenValidFor(string $rid): bool
    {
        if (! preg_match(self::RID_PATTERN, $rid)) {
            return false;
        }
        $token = (string) ($_COOKIE[self::TOKEN_COOKIE] ?? '');
        if (! preg_match('/^[0-9a-f]{64}$/', $token)) {
            return false;
        }
        $state = self::loadState($rid);
        return is_array($state) && self::tokenValidForState($state, $token);
    }



    private static function tokenValidForState(array $state, ?string $token = null): bool
    {
        $token ??= (string) ($_COOKIE[self::TOKEN_COOKIE] ?? '');
        if (! preg_match('/^[0-9a-f]{64}$/', $token)) {
            return false;
        }
        $hash = (string) ($state['token_hash'] ?? '');
        if ($hash === '' || (int) ($state['token_expires'] ?? 0) < time()) {
            return false;
        }
        return hash_equals($hash, hash('sha256', $token));
    }



    private static function ensureDbSafe(): void
    {
        try {
            self::ensureDb();
        } catch (\Throwable $e) {
            // 忽略
        }
    }



    private static function dirStats(string $dir): array
    {
        if (! is_dir($dir)) {
            return ['count' => 0, 'bytes' => 0];
        }
        $count = 0;
        $bytes = 0;
        try {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $f) {
                /** @var \SplFileInfo $f */
                if (! $f->isFile() || $f->isLink()) {
                    continue;
                }
                $count++;
                $bytes += (int) $f->getSize();
            }
        } catch (\Throwable $e) {
            // 目录不可读时按 0 计
        }
        return ['count' => $count, 'bytes' => $bytes];
    }



    public static function size(int $bytes): string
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



    public static function rmTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        try {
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
        } catch (\Throwable $e) {
            // 忽略
        }
        @rmdir($dir);
    }
}
