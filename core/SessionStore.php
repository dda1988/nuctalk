<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 数据库会话存储（0.15.5 起）。
 *
 * 为什么不再用 PHP 自带的文件会话：
 *  1. 虚拟主机 / VPS 上，系统 cron（Debian、Ubuntu 的 php-sessionclean）会按 php.ini 里的
 *     session.gc_maxlifetime（默认 1440 秒）批量删除 /var/lib/php/sessions 下的文件。
 *     那个 cron 读的是 php.ini，我们在运行期 ini_set 的「一年」对它完全无效；
 *  2. 共享主机很多站点共用一个 save_path，别的站清理也会把我们的人踢下线；
 *  3. 面板把所有站点装在一个临时目录里时，重启机器 / 清临时文件同样丢会话。
 *
 * 结果就是 0.15.4 实测到的现象：cookie 明明带着 30 天到期时间，可服务端文件早没了，
 * strict mode 认不出这个 id，直接换发新会话 —— 看上去就是「记住我 30 天无效」。
 *
 * 现在会话数据存在 sessions 表的 data 列里：清理时机由本站自己掌握（见 gc()），
 * 重启 PHP、清临时目录、换机器都不影响。同一行既是「会话数据」也是「登录设备」，
 * 「退出其他设备」删掉这行时，那台设备的会话内容一并消失，语义正好一致。
 */
final class SessionStore implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface
{
    /** 运行期会话数据；read() 读到的原值，用于判断「内容有没有变」 */
    private string $loaded = '';
    /** 当前 id 在库里是否已有行 */
    private bool $exists = false;
    /** 库里记的最近活跃时间（unix 秒） */
    private int $lastActive = 0;
    /**
     * 已 destroy 的会话 id。按 id 记而不是用一个布尔标记：
     * 登录时 session_regenerate_id(true) 会先 destroy 旧 id，紧接着要用新 id 写会话，
     * 一个全局标记会把新会话的写入也一起吞掉（那正好表现为「登录成功但立刻掉线」）。
     */
    private string $destroyedId = '';
    /** validateId 查到的行，read 直接复用，省一次查询 */
    private ?array $prefetch = null;
    /** 每会话一把文件锁，避免同一浏览器并发请求互相覆盖会话内容 */
    private $lock = null;
    private static ?self $keep = null;

    /** 同一会话内 last_active_at 的写入间隔（秒） */
    private const TOUCH_EVERY = 300;
    /** 垃圾回收的触发概率：平均每 N 次请求跑一次 */
    private const GC_ODDS = 400;
    /** 无「记住我」的会话，闲置多久算垃圾 */
    private const IDLE_DAYS = 7;
    /** 锁文件清理：mtime 不足这个秒数的先不动（可能正被并发请求使用） */
    private const LOCK_MIN_AGE = 172800;
    /** 锁文件清理：单次最多检查几个，其余留给下次，避免文件很多时拖慢请求 */
    private const LOCK_BATCH = 1000;
    /** 锁文件清理：查不了库时，超过这么多天的直接删（兜底，防残留无限堆积） */
    private const LOCK_HARD_DAYS = 30;

    public static function boot(): bool
    {
        $h = new self();
        if (! session_set_save_handler($h, true)) {
            return false;
        }
        self::$keep = $h; // 保持引用，否则回调对象可能被回收
        return true;
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        $this->unlock();
        return true;
    }

    public function read(string $id): string|false
    {
        $this->lock($id);
        $row = $this->prefetch;
        $this->prefetch = null;
        if ($row === null) {
            try {
                $row = DB::one(
                    'SELECT data, last_active_at, expires_at FROM ' . DB::table('sessions') . ' WHERE id = ?',
                    [$id]
                );
            } catch (\Throwable $e) {
                $row = null;
            }
        }
        // 概率 gc 没轮到时，过期会话也不能继续当作有效凭证使用
        $exp = (string) ($row['expires_at'] ?? '');
        if ($row !== null && $exp !== '' && (int) strtotime($exp . ' UTC') <= time()) {
            $row = null;
        }
        $this->exists = $row !== null;
        $this->loaded = (string) ($row['data'] ?? '');
        $this->lastActive = $row ? (int) (strtotime((string) ($row['last_active_at'] ?? '') . ' UTC') ?: 0) : 0;

        // 顺手做垃圾回收：不挂 ini 的 gc_probability，宿主怎么配都不影响
        if (random_int(1, self::GC_ODDS) === 1) {
            $this->gc((int) (self::IDLE_DAYS * 86400));
        }

        return $this->loaded;
    }

    public function write(string $id, string $data): bool
    {
        if ($id === '' || $id === $this->destroyedId) {
            return true;
        }
        // 内容没变就不碰数据库：普通翻页只读不写，SQLite 上尤其重要
        if ($data === $this->loaded && $this->exists) {
            return true;
        }
        if ($this->emptyGuest($data)) {
            return true; // 游客的空会话不落库，免得爬虫每次请求插一行
        }
        $this->save($id, $data);
        return true;
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        if ($id === '' || $id === $this->destroyedId) {
            return true;
        }
        // 内容没变（绝大多数请求走这里）：只按需刷新活跃时间
        if (! $this->exists) {
            if ($this->emptyGuest($data)) {
                return true;
            }
            $this->save($id, $data); // 新会话第一次落库
            return true;
        }
        if (time() - $this->lastActive > self::TOUCH_EVERY) {
            try {
                DB::run(
                    'UPDATE ' . DB::table('sessions') . ' SET last_active_at = ? WHERE id = ?',
                    [gmdate('Y-m-d H:i:s'), $id]
                );
                $this->lastActive = time();
            } catch (\Throwable $e) {
                // 写失败不影响本次请求
            }
        }
        return true;
    }

    public function destroy(string $id): bool
    {
        $this->destroyedId = $id;
        // 旧 id 的内存状态一并清掉：regenerate 之后要按新 id 重新落库
        $this->exists = false;
        $this->loaded = '';
        $this->lastActive = 0;
        try {
            DB::run('DELETE FROM ' . DB::table('sessions') . ' WHERE id = ?', [$id]);
        } catch (\Throwable $e) {
            // 表还没建好时忽略
        }
        $this->unlock();
        return true;
    }

    /**
     * 「没有到期时间」的 SQL 条件。
     *
     * MySQL 8.0.16 起，DATETIME 列与空串比较会直接报
     * ERROR 1525: Incorrect DATETIME value: ''（5.7 和 MariaDB 只是警告），
     * 所以那里只能用 IS NULL；SQLite 的 TEXT 列里可能还留着 0.15.4 写的空串，
     * 两边都要认，才能把老会话一并清掉。
     */
    public static function sqlNoExpiry(string $col = 'expires_at'): string
    {
        return DB::driver() === 'mysql'
            ? "{$col} IS NULL"
            : "({$col} IS NULL OR {$col} = '')";
    }

    /** 「有到期时间」的 SQL 条件（不含参数），与 sqlNoExpiry() 互补 */
    public static function sqlHasExpiry(string $col = 'expires_at'): string
    {
        return DB::driver() === 'mysql'
            ? "{$col} IS NOT NULL"
            : "({$col} IS NOT NULL AND {$col} <> '')";
    }

    /**
     * 回收垃圾会话：
     *  - 勾了「记住我」的：到点才清（expires_at 过了就是过期凭证）；
     *  - 没勾的：闲置超过 7 天算垃圾。
     * 两者都不看宿主的 session.gc_maxlifetime。
     */
    public function gc(int $max_lifetime): int|false
    {
        try {
            $st = DB::run(
                'DELETE FROM ' . DB::table('sessions') . '
                 WHERE (' . self::sqlHasExpiry() . ' AND expires_at < ?)
                    OR (' . self::sqlNoExpiry() . ' AND last_active_at < ?)',
                [gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s', time() - max(1, $max_lifetime))]
            );
            $n = $st->rowCount();
        } catch (\Throwable $e) {
            return false;
        }
        self::pruneLocks();
        return $n;
    }

    /**
     * 清理 data/sessions/*.lock 残留锁文件。
     *
     * 锁文件是 fopen('c') 建出来的 0 字节占位，只用来 flock，mtime 不随访问更新；
     * 每个新会话（含游客空会话、退出/过期后的旧会话）都会留下一个，不清理会越积越多。
     * 规则：
     *  - mtime 不足 2 天：保留（可能正被并发请求持有）；
     *  - 2 天以上：批量查 sessions 表，对应会话已不在库里就删；
     *  - 查库失败时：超过 30 天的直接删（兜底），否则保留；
     *  - 库里还在的会话（比如 90 / 365 天「记住我」）无论多老都保留。
     * 每次按 mtime 从旧到新最多检查 LOCK_BATCH 个，删不完留给下次；返回本次删除数。
     * 查库分批（每批 500 个 id）而不是逐个 SELECT，目录文件多时不会拖慢请求。
     */
    public static function pruneLocks(): int
    {
        $dir = self::lockDir();
        if (! is_dir($dir)) {
            return 0;
        }
        $files = glob($dir . '/*.lock') ?: [];
        if (! $files) {
            return 0;
        }
        $list = [];
        foreach ($files as $f) {
            $list[] = [$f, (int) @filemtime($f), basename($f, '.lock')];
        }
        usort($list, static fn(array $a, array $b): int => $a[1] <=> $b[1]);

        $now = time();
        $hard = $now - self::LOCK_HARD_DAYS * 86400;
        $checked = 0;
        $deleted = 0;
        $pending = []; // sid => [path, mtime]

        $flush = static function () use (&$pending, &$deleted, $hard): void {
            if (! $pending) {
                return;
            }
            try {
                $alive = [];
                foreach (array_chunk(array_keys($pending), 500) as $chunk) {
                    $ph = implode(',', array_fill(0, count($chunk), '?'));
                    foreach (DB::all('SELECT id FROM ' . DB::table('sessions') . " WHERE id IN ({$ph})", $chunk) as $row) {
                        $alive[(string) $row['id']] = true;
                    }
                }
                foreach ($pending as $sid => [$path]) {
                    if (! isset($alive[(string) $sid]) && @unlink($path)) {
                        $deleted++;
                    }
                }
            } catch (\Throwable $e) {
                // 查不了库就不按「会话已消失」删；只对超过 30 天的兜底清掉
                foreach ($pending as [$path, $m]) {
                    if ($m > 0 && $m < $hard && @unlink($path)) {
                        $deleted++;
                    }
                }
            }
            $pending = [];
        };

        foreach ($list as [$f, $m, $sid]) {
            if ($m > $now - self::LOCK_MIN_AGE) {
                break; // 已按 mtime 升序，后面的只会更新
            }
            if ($checked >= self::LOCK_BATCH) {
                break;
            }
            $checked++;
            $pending[$sid] = [$f, $m];
            if (count($pending) >= 500) {
                $flush();
            }
        }
        $flush();
        return $deleted;
    }

    /** strict mode：库里没有这个 id 就不认，交给 PHP 重新发一个 */
    public function validateId(string $id): bool
    {
        if ($id === '') {
            return false;
        }
        try {
            $this->prefetch = DB::one(
                'SELECT data, last_active_at, expires_at FROM ' . DB::table('sessions') . ' WHERE id = ?',
                [$id]
            );
        } catch (\Throwable $e) {
            return false;
        }
        if ($this->prefetch === null) {
            return false;
        }
        // gc 是概率触发的：它还没跑到，过期的会话 id 也不能被接受
        $exp = (string) ($this->prefetch['expires_at'] ?? '');
        if ($exp !== '' && (int) strtotime($exp . ' UTC') <= time()) {
            $this->prefetch = null;
            return false;
        }
        return true;
    }

    // ---------- 内部 ----------

    /** 游客的空会话（没登录、也没有任何内容）不值得写一行 */
    private function emptyGuest(string $data): bool
    {
        return $data === '' && (int) ($_SESSION['uid'] ?? 0) === 0;
    }

    private function save(string $id, string $data): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $uid = (int) ($_SESSION['uid'] ?? 0);
        $ua = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        try {
            // 登录时 trackSession 已经先插了这一行（带 expires_at），这里要按「更新」处理。
            // 先确认一次，比直接 INSERT 撞主键再回滚干净（也不会在日志里刷异常）。
            if (! $this->exists) {
                $this->exists = DB::one('SELECT id FROM ' . DB::table('sessions') . ' WHERE id = ?', [$id]) !== null;
            }
            if ($this->exists) {
                DB::run(
                    'UPDATE ' . DB::table('sessions') . ' SET data = ?, last_active_at = ? WHERE id = ?',
                    [$data, $now, $id]
                );
            } else {
                DB::run(
                    'INSERT INTO ' . DB::table('sessions')
                    . ' (id, user_id, ip_hash, user_agent, last_active_at, expires_at, created_at, data)'
                    . ' VALUES (?, ?, ?, ?, ?, NULL, ?, ?)',
                    [$id, $uid, Util::ipHash(), $ua, $now, $now, $data]
                );
            }
            $this->loaded = $data;
            $this->exists = true;
            $this->lastActive = time();
        } catch (\Throwable $e) {
            // 并发下可能已被另一个请求插入，退回更新
            try {
                DB::run(
                    'UPDATE ' . DB::table('sessions') . ' SET data = ?, last_active_at = ? WHERE id = ?',
                    [$data, $now, $id]
                );
                $this->loaded = $data;
                $this->exists = true;
                $this->lastActive = time();
            } catch (\Throwable $e2) {
                // 会话写失败不阻断页面
            }
        }
    }

    private static function lockDir(): string
    {
        return NUCTALK_DATA . '/sessions';
    }

    private function lock(string $id): void
    {
        if (! preg_match('/^[A-Za-z0-9,_-]{8,64}$/', $id)) {
            return;
        }
        $dir = self::lockDir();
        if (! is_dir($dir) && ! @mkdir($dir, 0777, true) && ! is_dir($dir)) {
            return;
        }
        $fh = @fopen($dir . '/' . $id . '.lock', 'c');
        if ($fh === false) {
            return;
        }
        if (@flock($fh, LOCK_EX)) {
            $this->lock = $fh;
        } else {
            @fclose($fh);
        }
    }

    private function unlock(): void
    {
        if (is_resource($this->lock)) {
            @flock($this->lock, LOCK_UN);
            @fclose($this->lock);
        }
        $this->lock = null;
    }
}
