<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 轻量频率限制（登录爆破、找回密码刷邮件）。
 *
 * 不走数据库：计数文件放在 data/logs/throttle/，用 flock 保证并发安全。
 * 这样 SQLite / MySQL 两套部署行为一致，也不需要为它加表。
 *
 * 原则：统计失败时放行（fail-open）。限流是加固手段，不能因为磁盘不可写
 * 把正常用户挡在门外。
 */
final class Throttle
{
    private static function dir(): string
    {
        $dir = NUCTALK_DATA . '/logs/throttle';
        if (! is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        return $dir;
    }

    private static function file(string $key): string
    {
        return self::dir() . '/' . hash('sha256', $key) . '.json';
    }

    /** @return array{n:int,reset:int} */
    private static function read(string $key): array
    {
        $file = self::file($key);
        if (! is_file($file)) {
            return ['n' => 0, 'reset' => 0];
        }
        $raw = @file_get_contents($file);
        $row = $raw !== false ? json_decode($raw, true) : null;
        if (! is_array($row)) {
            return ['n' => 0, 'reset' => 0];
        }
        return [
            'n' => max(0, (int) ($row['n'] ?? 0)),
            'reset' => (int) ($row['reset'] ?? 0),
        ];
    }

    /** 是否已经超过阈值（窗口过期后自动失效） */
    public static function tooMany(string $key, int $max, int $window): bool
    {
        $row = self::read($key);
        if ($row['n'] <= 0 || $row['reset'] < time()) {
            return false;
        }
        return $row['n'] >= $max;
    }

    /** 记一次失败 */
    public static function hit(string $key, int $window): void
    {
        $file = self::file($key);
        $fh = @fopen($file, 'c+');
        if ($fh === false) {
            return;
        }
        try {
            if (! flock($fh, LOCK_EX)) {
                return;
            }
            $raw = stream_get_contents($fh);
            $row = $raw !== false ? json_decode((string) $raw, true) : null;
            if (! is_array($row) || (int) ($row['reset'] ?? 0) < time()) {
                $row = ['n' => 0, 'reset' => time() + $window];
            }
            $row['n'] = (int) ($row['n'] ?? 0) + 1;
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($row));
            fflush($fh);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }
    }

    /**
     * 原子版「检查并记一次」：同一次加锁内完成读取 → 窗口判断 → 计数 → 写回。
     * tooMany() + hit() 分开调用时，两个并发请求可能都读到未超限再一起通过；
     * 这里不会。拿不到锁时返回 false（fail-closed）——这个接口用于防主动滥用，
     * 宁可挡住，也不能因为磁盘异常给刷子放行。
     */
    public static function allow(string $key, int $max, int $window): bool
    {
        $file = self::file($key);
        $fh = @fopen($file, 'c+');
        if ($fh === false) {
            return false;
        }
        try {
            if (! flock($fh, LOCK_EX)) {
                return false;
            }
            $raw = stream_get_contents($fh);
            $row = $raw !== false ? json_decode((string) $raw, true) : null;
            if (! is_array($row) || (int) ($row['reset'] ?? 0) <= time()) {
                $row = ['n' => 0, 'reset' => time() + $window];
            }
            if ((int) ($row['n'] ?? 0) >= $max) {
                flock($fh, LOCK_UN);
                return false;
            }
            $row['n'] = (int) ($row['n'] ?? 0) + 1;
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($row));
            fflush($fh);
            flock($fh, LOCK_UN);
            return true;
        } finally {
            fclose($fh);
        }
    }

    /** 成功后清空计数 */
    public static function clear(string $key): void
    {
        $file = self::file($key);
        if (is_file($file)) {
            @unlink($file);
        }
    }
}
