<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * PDO 封装：同时兼容 SQLite 与 MySQL，支持表前缀。
 * 所有建表/查询都通过 t() 取表名，列名统一用反引号（两种数据库都认）。
 */
final class DB
{
    private static ?\PDO $pdo = null;
    private static string $driver = 'sqlite';
    private static string $prefix = '';

    public static function init(array $cfg): void
    {
        self::$driver = $cfg['db']['driver'];
        self::$prefix = (string) ($cfg['db']['prefix'] ?? '');

        if (self::$driver === 'mysql') {
            $dsn = sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                $cfg['db']['host'],
                $cfg['db']['port'] ?? '3306',
                $cfg['db']['name']
            );
            self::$pdo = new \PDO($dsn, $cfg['db']['user'], $cfg['db']['pass'], [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                // 开启模拟预处理：MySQL 原生预处理不能绑定 LIMIT/OFFSET 参数，
                // 这会让分页查询报 "Incorrect arguments to EXECUTE"。
                // 所有参数仍走 PDO::execute 转义，安全性不变。
                \PDO::ATTR_EMULATE_PREPARES => true,
            ]);
            // 显式声明连接字符集，避免主机默认 latin1 导致中文写入乱码/报错
            self::$pdo->exec('SET NAMES utf8mb4');
            // 严格模式，拒绝非法日期与拼接式危险行为。
            // 用「在主机原有模式上追加」而不是整体覆盖：原来一句 SET 会把
            // ONLY_FULL_GROUP_BY 等主机加固项抹掉，让 MySQL 与 SQLite 的行为更分叉。
            $current = (string) self::$pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
            $modes = array_values(array_filter(array_map('trim', explode(',', $current)), fn($m) => $m !== ''));
            foreach (['STRICT_TRANS_TABLES', 'NO_ZERO_DATE', 'ERROR_FOR_DIVISION_BY_ZERO'] as $flag) {
                if (! in_array($flag, $modes, true)) {
                    $modes[] = $flag;
                }
            }
            self::$pdo->exec("SET SESSION sql_mode = '" . implode(',', $modes) . "'");
        } else {
            $path = $cfg['db']['path'] ?? NUCTALK_DATA . '/nuctalk.sqlite';
            self::$pdo = new \PDO('sqlite:' . $path, null, null, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
            self::$pdo->exec('PRAGMA busy_timeout=5000');
            self::$pdo->exec('PRAGMA journal_mode=WAL');
            self::$pdo->exec('PRAGMA synchronous=NORMAL');
            self::$pdo->exec('PRAGMA foreign_keys=OFF');
        }
    }

    /**
     * 断开当前连接（恢复备份换库文件时用）。
     * SQLite 先尽量把 WAL 落回主库文件：Windows 下文件被连接占用时无法 rename，
     * 不释放连接就换库会直接失败；WAL 没合并就改名也会丢掉最近提交的数据。
     */
    public static function disconnect(): void
    {
        if (self::$pdo === null) {
            return;
        }
        if (self::$driver !== 'mysql') {
            try {
                self::$pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            } catch (\Throwable $e) {
                // 只读/已损坏/没有 WAL 时忽略，后面照常释放连接
            }
        }
        self::$pdo = null;
    }

    /** 释放旧连接后按配置重新连接（恢复流程由 App\Restore 调用） */
    public static function reconnect(array $cfg): void
    {
        self::disconnect();
        self::init($cfg);
    }

    public static function prefix(): string
    {
        return self::$prefix;
    }

    public static function driver(): string
    {
        return self::$driver;
    }

    /** 连接是否已建立（安装向导、CLI 脚本在 init 之前会用到） */
    public static function ready(): bool
    {
        return self::$pdo !== null;
    }

    /** 带前缀的表名 */
    public static function t(string $name): string
    {
        return self::$prefix . $name;
    }

    /** 带前缀和反引号的完整表名（用于 SQL） */
    public static function table(string $name): string
    {
        return '`' . self::$prefix . $name . '`';
    }

    public static function pdo(): \PDO
    {
        if (self::$pdo === null) {
            throw new \RuntimeException('DB 未初始化');
        }
        return self::$pdo;
    }

    /** 已知表名清单（用于自动加前缀） */
    private const TABLES = [
        'users', 'roles', 'forum_permissions', 'forums', 'threads', 'posts',
        'post_revisions', 'moderation_actions', 'reactions', 'word_filters',
        'settings', 'notifications', 'audit_logs',
        'user_profiles', 'sessions', 'two_factors', 'password_reset_tokens',
        'attachments', 'tags', 'tag_thread', 'polls', 'poll_options', 'poll_votes',
        'subscriptions', 'thread_reads', 'drafts', 'reports', 'bans', 'move_requests',
        'jobs', 'failed_jobs', 'schema_versions', 'stats_daily', 'search_terms',
        'blocked_users',
    ];

    /**
     * 在 SQL 关键字后自动给表名加前缀，这样业务层的裸表名 SQL 无需改动。
     * 只匹配 FROM/JOIN/INTO/UPDATE/TABLE 后面的已知表名，避免误伤别名与列名。
     */
    /** 已知表名：硬编码清单 + 从 Schema 解析，避免新增表忘了登记导致漏加前缀 */
    private static function knownTables(): array
    {
        static $cache = null;
        if ($cache !== null) return $cache;
        $names = self::TABLES;
        try {
            $names = array_merge($names, \Core\Schema::allTableNames(true));
        } catch (\Throwable $e) {
            // Schema 不可用时退回硬编码清单
        }
        $names = array_values(array_unique($names));
        // 长名优先，避免 messages 被 message 之类的短名提前匹配
        usort($names, fn ($a, $b) => strlen($b) <=> strlen($a));
        return $cache = $names;
    }

    private static function prefixSql(string $sql): string
    {
        if (self::$prefix === '') return $sql;
        $pattern = '/\b(FROM|JOIN|INTO|UPDATE|TABLE)\s+(`?)(' . implode('|', self::knownTables()) . ')\2\b/i';
        return preg_replace_callback($pattern, function ($m) {
            return $m[1] . ' ' . $m[2] . self::$prefix . $m[3] . $m[2];
        }, $sql) ?? $sql;
    }

    public static function run(string $sql, array $params = []): \PDOStatement
    {
        $sql = self::prefixSql($sql);
        $params = self::inlineLimitOffset($sql, $params);
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st;
    }

    /**
     * MySQL/PDO 在 execute(array) 时把所有值按字符串绑定，导致 LIMIT ? / OFFSET ?
     * 变成 LIMIT '20' OFFSET '0' 而报 1064 语法错。分页值来自内部计算（非用户输入），
     * 这里按字符位置把 LIMIT/OFFSET 后的占位符替换为转义后的整数，并同步移除对应参数。
     */
    private static function inlineLimitOffset(string &$sql, array $params): array
    {
        if (! $params || ! array_is_list($params) || ! str_contains($sql, '?')) {
            return $params;
        }
        // 记录每个 ? 的字符位置（与位置参数一一对应）
        $qPos = [];
        for ($i = 0, $len = strlen($sql); $i < $len; $i++) {
            if ($sql[$i] === '?') $qPos[] = $i;
        }
        if (count($qPos) !== count($params)) return $params; // 数量不符则不处理，交由 PDO 报错

        $targets = [];
        if (preg_match_all('/\b(LIMIT|OFFSET)\s+(\?)/i', $sql, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[2] as $hit) $targets[$hit[1]] = true;
        }
        if (preg_match_all('/\bLIMIT\s+(\?)\s*,\s*(\?)/i', $sql, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as $hit) $targets[$hit[1]] = true;
            foreach ($m[2] as $hit) $targets[$hit[1]] = true;
        }
        if (! $targets) return $params;

        $remove = [];
        krsort($targets); // 从后往前替换，避免字符位置偏移
        foreach (array_keys($targets) as $charPos) {
            $idx = array_search($charPos, $qPos, true);
            if ($idx === false) continue;
            $sql = substr($sql, 0, $charPos) . (string) (int) ($params[$idx] ?? 0) . substr($sql, $charPos + 1);
            $remove[] = $idx;
        }
        rsort($remove);
        foreach ($remove as $idx) array_splice($params, $idx, 1);
        return $params;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function scalar(string $sql, array $params = [])
    {
        return self::run($sql, $params)->fetchColumn();
    }

    /** 列名加反引号（内部用，避免保留字问题） */
    private static function col(string $c): string
    {
        return '`' . $c . '`';
    }

    public static function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        $ph = array_map(fn($c) => ':' . $c, $cols);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            self::table($table),
            implode(',', array_map([self::class, 'col'], $cols)),
            implode(',', $ph)
        );
        self::run($sql, $data);
        return (int) self::pdo()->lastInsertId();
    }

    /** 忽略冲突插入：SQLite=INSERT OR IGNORE，MySQL=INSERT IGNORE */
    public static function insertIgnore(string $table, array $data): int
    {
        $cols = array_keys($data);
        $ph = array_map(fn($c) => ':' . $c, $cols);
        $kw = self::$driver === 'mysql' ? 'INSERT IGNORE INTO' : 'INSERT OR IGNORE INTO';
        $sql = sprintf(
            '%s %s (%s) VALUES (%s)',
            $kw, self::table($table),
            implode(',', array_map([self::class, 'col'], $cols)),
            implode(',', $ph)
        );
        self::run($sql, $data);
        return (int) self::pdo()->lastInsertId();
    }

    /** 存在则更新：按唯一键 $key。两数据库语法分支。 */
    public static function upsert(string $table, array $data, string $key): void
    {
        $cols = array_keys($data);
        $ph = array_map(fn($c) => ':' . $c, $cols);
        $t = self::table($table);
        $colList = implode(',', array_map([self::class, 'col'], $cols));

        if (self::$driver === 'mysql') {
            $sets = [];
            foreach ($cols as $c) {
                if ($c === $key) continue;
                $sets[] = self::col($c) . ' = VALUES(' . self::col($c) . ')';
            }
            $sql = sprintf('INSERT INTO %s (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
                $t, $colList, implode(',', $ph), implode(',', $sets));
        } else {
            $sets = [];
            foreach ($cols as $c) {
                if ($c === $key) continue;
                $sets[] = self::col($c) . ' = excluded.' . self::col($c);
            }
            $sql = sprintf('INSERT INTO %s (%s) VALUES (%s) ON CONFLICT(%s) DO UPDATE SET %s',
                $t, $colList, implode(',', $ph), self::col($key), implode(',', $sets));
        }
        self::run($sql, $data);
    }

    public static function update(string $table, array $data, string $where, array $params = []): int
    {
        $sets = [];
        $exec = [];
        foreach ($data as $c => $v) {
            $sets[] = self::col($c) . ' = :set_' . $c;
            $exec['set_' . $c] = $v;
        }
        $sql = sprintf('UPDATE %s SET %s WHERE %s', self::table($table), implode(',', $sets), $where);
        return self::run($sql, array_merge($exec, $params))->rowCount();
    }

    public static function tx(\Closure $fn)
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $result = $fn();
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
