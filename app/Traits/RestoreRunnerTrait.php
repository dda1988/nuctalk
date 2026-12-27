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

trait RestoreRunnerTrait
{


    private static function stepEndpoint(): void
    {
        @set_time_limit(0);
        $rid = (string) ($_POST['rid'] ?? '');
        if (! preg_match(self::RID_PATTERN, $rid)) {
            self::jsonOut(['ok' => false, 'error' => '恢复任务编号不合法'], 400);
        }
        $state = self::loadState($rid);
        if (! $state) {
            self::jsonOut(['ok' => false, 'error' => '恢复任务不存在'], 404);
        }
        if (! self::tokenValidForState($state)) {
            self::jsonOut(['ok' => false, 'error' => '恢复令牌无效或已过期。请重新登录后用创始人账号打开维护工具继续或回滚。'], 403);
        }

        $runLock = self::rootDir() . '/' . $rid . '.run.lock';
        $fp = @fopen($runLock, 'c');
        if ($fp === false) {
            self::jsonOut(['ok' => false, 'error' => '无法创建执行锁（data/restore 不可写）'], 500);
        }
        if (! flock($fp, LOCK_EX | LOCK_NB)) {
            fclose($fp);
            // 另一请求正在执行同一步：让前端稍后重试
            $cur = self::loadState($rid) ?? $state;
            self::jsonOut(['ok' => true, 'busy' => true] + self::viewOfState($cur));
        }

        try {
            // 拿到执行锁后重新读一次状态，避免基于旧快照重复执行
            $state = self::loadState($rid) ?? $state;
            if (! in_array($state['status'], self::FINAL, true)) {
                try {
                    $state = self::advance($state);
                } catch (\Throwable $e) {
                    self::logLine($state, '步骤异常：' . $e->getMessage());
                    $state['error'] = '执行异常：' . $e->getMessage();
                    if (in_array($state['status'], ['snapshotting', 'locking', 'restoring_db', 'restoring_attachments', 'finalizing'], true)) {
                        if (($state['status'] ?? '') === 'snapshotting' || ($state['status'] ?? '') === 'locking') {
                            // 还没开始改数据：直接标记失败，不需要回滚
                            $state['status'] = 'failed';
                            self::recordHistory($state);
                            self::audit($state, 'restore.fail');
                        } else {
                            $state['status'] = 'rolling_back';
                            $state['rb_index'] = 0;
                        }
                    } elseif ($state['status'] === 'rolling_back') {
                        $state['status'] = 'rollback_failed';
                        $state['rollback_error'] = '执行异常：' . $e->getMessage();
                        self::recordHistory($state);
                    }
                }
                $state['updated_at'] = gmdate('c');
                self::saveState($state);
            }
            $view = self::viewOfState($state);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
        self::jsonOut(['ok' => true] + $view);
    }



    /** 给前端进度条用的状态视图 */
    private static function viewOfState(array $state): array
    {
        $st = (string) $state['status'];
        $final = in_array($st, self::FINAL, true);
        $total = 0;
        $progress = 0;
        $label = '';
        switch ($st) {
            case 'confirmed':
                $total = 6; $progress = 0; $label = '检查数据库账号权限';
                break;
            case 'snapshotting':
                $total = 6; $progress = 1; $label = '生成回滚点（备份当前站点）';
                break;
            case 'locking':
                $total = 6; $progress = 2; $label = '进入维护模式';
                break;
            case 'restoring_db':
                $total = 6; $progress = 3;
                $vols = count((array) $state['manifest']['database_files']);
                $idx = (int) ($state['db_index'] ?? 0);
                $label = DB::driver() === 'mysql' && $vols > 1
                    ? '恢复数据库（第 ' . min($vols, $idx + 1) . ' / ' . $vols . ' 卷）'
                    : '恢复数据库';
                break;
            case 'restoring_attachments':
                $total = 6; $progress = 4; $label = '恢复附件（data/uploads）';
                break;
            case 'finalizing':
                $total = 6; $progress = 5; $label = '收尾（清会话、清缓存、解除维护）';
                break;
            case 'rolling_back':
                $total = 6; $progress = 5;
                $pdf = count((array) ($state['volumes'] ?? []));
                $label = '正在自动回滚到恢复前状态' . ($pdf > 1 ? '（第 ' . min($pdf, (int) ($state['rb_index'] ?? 0) + 1) . ' / ' . $pdf . ' 卷）' : '');
                break;
            case 'done':
                $total = 6; $progress = 6; $label = '恢复完成'; $final = true;
                break;
            case 'rolled_back':
                $total = 6; $progress = 6; $label = '已回滚到恢复前状态'; $final = true;
                break;
            default:
                $final = true;
                $label = $state['error'] ?? '任务结束';
        }
        return [
            'rid' => (string) $state['rid'],
            'status' => $st,
            'done' => $final,
            'label' => $label,
            'progress' => $progress,
            'total' => $total,
            'error' => $state['error'] ?? null,
        ];
    }



    /** 推进一步（一个请求只做一步） */
    private static function advance(array $state): array
    {
        self::setLockStep($state, (string) $state['status']);
        switch ((string) $state['status']) {
            case 'confirmed':
                return self::stepProbe($state);
            case 'snapshotting':
                return self::stepSnapshot($state);
            case 'locking':
                return self::stepLocking($state);
            case 'restoring_db':
                return self::stepDb($state);
            case 'restoring_attachments':
                return self::stepAttachments($state);
            case 'finalizing':
                return self::stepFinalize($state);
            case 'rolling_back':
                return self::stepRollback($state);
            default:
                return $state;
        }
    }



    private static function ensureDb(): void
    {
        if (! DB::ready()) {
            DB::init($GLOBALS['config']);
        }
    }



    private static function sqliteLivePath(): string
    {
        $cfg = $GLOBALS['config'];
        $path = (string) ($cfg['db']['path'] ?? NUCTALK_DATA . '/nuctalk.sqlite');
        return $path;
    }



    private static function setLockStep(array $state, string $step): void
    {
        if (! is_file(self::lockFile())) {
            return;
        }
        try {
            $info = self::lockInfo();
            if (($info['rid'] ?? '') !== ($state['rid'] ?? '')) {
                return;
            }
            $info['step'] = $step;
            $info['heartbeat'] = gmdate('c');
            self::writeJsonFile(self::lockFile(), $info);
        } catch (\Throwable $e) {
            // 锁心跳失败不影响流程
        }
    }



    private static function stepProbe(array $state): array
    {
        // 恢复步骤由 earlyHandle() 直接处理，尚未经过正常入口的 DB::init()。
        // 必须先按 config 初始化连接，再读取 driver；否则 DB::driver() 会返回
        // 静态默认值 sqlite，MySQL 权限探针会被错误跳过。
        self::ensureDb();
        if (DB::driver() !== 'mysql') {
            $state['status'] = 'snapshotting';
            return $state;
        }
        self::ensureDb();
        $pdo = DB::pdo();
        $probe = DB::prefix() . 'restore_probe_' . bin2hex(random_bytes(4));
        try {
            $pdo->exec('CREATE TABLE `' . str_replace('`', '', $probe) . '` (id INT NOT NULL) ENGINE=InnoDB');
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $probe) . '`');
        } catch (\Throwable $e) {
            try {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $probe) . '`');
            } catch (\Throwable $e2) {
                // 探针表没建出来，无需清理
            }
            $state['error'] = self::mysqlErrorHuman($e, true);
            $state['status'] = 'probe_failed';
            self::logLine($state, '权限探针失败：' . $e->getMessage());
            self::audit($state, 'restore.probe_fail');
            self::recordHistory($state);
            return $state;
        }
        $state['probe_ok'] = true;
        $state['status'] = 'snapshotting';
        return $state;
    }



    private static function stepSnapshot(array $state): array
    {
        self::ensureDb();
        try {
            $b = Backup::create(['purpose' => 'pre_restore', 'include_attachments' => true]);
        } catch (\Throwable $e) {
            $state['error'] = '生成回滚点失败，未修改任何数据：' . $e->getMessage();
            $state['status'] = 'failed';
            self::logLine($state, $state['error']);
            self::audit($state, 'restore.fail');
            self::recordHistory($state);
            return $state;
        }
        $state['rollback_id'] = (string) $b['id'];
        $state['rollback_before'] = ['id' => (string) $b['id'], 'name' => (string) $b['name'], 'bytes' => (int) $b['size']];
        $state['status'] = 'locking';
        $state['log'][] = ['t' => gmdate('c'), 'msg' => '已生成回滚点 ' . $b['id']];
        return $state;
    }



    private static function stepLocking(array $state): array
    {
        self::ensureDb();
        try {
            $prev = Schema::setting('site.maintenance', '0') === '1' ? '1' : '0';
            $state['previous_maintenance'] = $prev;
            self::writeJsonFile(self::lockFile(), [
                'rid' => (string) $state['rid'],
                'operator_id' => (int) ($state['operator_id'] ?? 0),
                'operator_name' => (string) ($state['operator_name'] ?? ''),
                'source' => (string) ($state['source']['name'] ?? ''),
                'step' => 'locking',
                'since' => gmdate('c'),
                'heartbeat' => gmdate('c'),
            ]);
            Schema::saveSetting('site.maintenance', '1');
        } catch (\Throwable $e) {
            @unlink(self::lockFile());
            $state['error'] = '进入维护模式失败，未修改任何数据：' . $e->getMessage();
            $state['status'] = 'failed';
            self::logLine($state, $state['error']);
            self::audit($state, 'restore.fail');
            self::recordHistory($state);
            return $state;
        }
        $state['db_index'] = 0;
        $state['db_touched'] = false;
        $state['status'] = 'restoring_db';
        return $state;
    }



    private static function stepDb(array $state): array
    {
        // 同上：这里必须先初始化当前站点配置，才能决定进入 MySQL 还是 SQLite
        // 恢复分支。不能依赖 DB::$driver 的静态默认值。
        self::ensureDb();
        return DB::driver() === 'mysql' ? self::stepDbMysql($state) : self::stepDbSqlite($state);
    }



    private static function stepDbSqlite(array $state): array
    {
        $rid = (string) $state['rid'];
        $work = self::workDir($rid);
        $srcDb = $work . '/extract/database/db.sqlite';
        $live = self::sqliteLivePath();
        $liveBak = $work . '/live.sqlite.bak';
        try {
            if (! is_file($srcDb)) {
                throw new \RuntimeException('解出的数据库文件缺失，请重新从备份列表检查');
            }
            $vol = $state['volumes'][0] ?? null;
            if (is_array($vol) && ! empty($vol['sha256'])
                && ! hash_equals((string) $vol['sha256'], (string) hash_file('sha256', $srcDb))) {
                throw new \RuntimeException('解出的数据库文件校验值不一致');
            }
            // 先 checkpoint 再断开：Windows 下连接占用文件不能 rename；WAL 不合并会丢最近提交
            self::ensureDb();
            DB::disconnect();
            clearstatcache();

            $perms = null;
            if (is_file($live)) {
                if (! is_file($liveBak)) {
                    $perms = @fileperms($live);
                    $perms = $perms === false ? null : ($perms & 0777);
                    if (! @rename($live, $liveBak)) {
                        throw new \RuntimeException('无法暂存当前数据库文件（请检查 data/ 写权限，或文件正被其他进程占用）');
                    }
                } else {
                    // 上一次尝试已把活库改名：沿用它的权限
                    $p = @fileperms($liveBak);
                    $perms = $p === false ? null : ($p & 0777);
                }
            }
            @unlink($live . '-wal');
            @unlink($live . '-shm');

            if (is_file($srcDb)) {
                if (is_file($live)) {
                    // 活库与备份库同时存在：只有内容一致才认为上次已完成替换
                    if (! hash_equals((string) hash_file('sha256', $live), (string) hash_file('sha256', $srcDb))) {
                        throw new \RuntimeException('数据库文件状态异常（当前库与备份库同时存在且内容不同）');
                    }
                    @unlink($srcDb);
                } else {
                    if (! @rename($srcDb, $live)) {
                        if (! @copy($srcDb, $live) || ! @unlink($srcDb)) {
                            throw new \RuntimeException('无法把备份库放到 data/ 位置（请检查写权限）');
                        }
                    }
                }
            }
            if ($perms !== null) {
                @chmod($live, $perms);
            }
            @unlink($live . '-wal');
            @unlink($live . '-shm');

            DB::init($GLOBALS['config']);
            $chk = (string) DB::pdo()->query('PRAGMA integrity_check')->fetchColumn();
            if (strtolower(trim($chk)) !== 'ok') {
                throw new \RuntimeException('还原后的数据库完整性检查失败：' . mb_substr($chk, 0, 120));
            }
            try {
                $fk = DB::pdo()->query('PRAGMA foreign_key_check')->fetchAll(\PDO::FETCH_ASSOC);
                if ($fk) {
                    $state['log'][] = ['t' => gmdate('c'), 'msg' => '外键检查发现 ' . count($fk) . ' 处不一致（历史数据可能如此，不影响使用）'];
                }
            } catch (\Throwable $e) {
                // 外键检查不可用则跳过
            }
            // 旧结构备份：向前迁移到当前结构；同结构也跑一次确保默认设置键齐全
            try {
                Migrator::run();
            } catch (\Throwable $e) {
                throw new \RuntimeException('恢复后执行结构迁移失败：' . $e->getMessage());
            }
            $state['db_swapped'] = true;
            $state['db_index'] = 1;
            $state['status'] = ! empty($state['manifest']['include_attachments']) ? 'restoring_attachments' : 'finalizing';
            $state['log'][] = ['t' => gmdate('c'), 'msg' => 'SQLite 数据库已替换并通过完整性检查'];
            return $state;
        } catch (\Throwable $e) {
            $state['error'] = '恢复 SQLite 数据库失败：' . $e->getMessage();
            $state['status'] = 'rolling_back';
            $state['rb_index'] = 0;
            self::logLine($state, $state['error']);
            self::audit($state, 'restore.fail');
            return $state;
        }
    }



    private static function stepDbMysql(array $state): array
    {
        $rid = (string) $state['rid'];
        $work = self::workDir($rid);
        $vols = (array) ($state['manifest']['database_files'] ?? []);
        $idx = (int) ($state['db_index'] ?? 0);
        if ($idx >= count($vols)) {
            if (($state['status'] ?? '') === 'restoring_db') {
                $state['status'] = ! empty($state['manifest']['include_attachments']) ? 'restoring_attachments' : 'finalizing';
            }
            return $state;
        }
        $vol = $vols[$idx];
        $name = (string) ($vol['name'] ?? '');
        $path = $work . '/extract/database/' . $name;
        try {
            if (! is_file($path)) {
                throw new \RuntimeException('数据库分卷缺失：' . $name);
            }
            $wantSha = (string) ($vol['sha256'] ?? '');
            if ($wantSha !== '' && ! hash_equals($wantSha, (string) hash_file('sha256', $path))) {
                throw new \RuntimeException('数据库分卷校验值不一致：' . $name);
            }
            $sql = self::readVolume($path);
            if ($sql === '') {
                throw new \RuntimeException('数据库分卷内容为空：' . $name);
            }
            // 标记已经动过数据库：之后失败必须回滚重放，而不是跳过
            if (empty($state['db_touched'])) {
                $state['db_touched'] = true;
                self::saveState($state);
            }
            self::ensureDb();
            $pdo = DB::pdo();
            $pdo->exec("SET SESSION sql_mode = ''");
            $pdo->exec('SET NAMES utf8mb4');
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');

            $stmts = self::splitSql($sql);
            if (! $stmts) {
                throw new \RuntimeException('分卷里没有可执行的 SQL 语句：' . $name);
            }
            $rewrites = 0;
            $n = 0;
            foreach ($stmts as $stmt) {
                $n++;
                $check = self::validateSql($stmt, DB::prefix());
                if (empty($check['ok'])) {
                    throw new \RuntimeException('分卷 ' . $name . ' 第 ' . $n . ' 条语句被安全校验拒绝：' . $check['reason']);
                }
                if ($check['type'] === 'create') {
                    [$stmt2, $rw, $badCol] = self::rewriteCollationsForServer($pdo, $stmt);
                    if ($badCol !== '') {
                        throw new \RuntimeException('建表语句使用了当前 MySQL 不支持的排序规则，无法自动兼容：' . $badCol);
                    }
                    $rewrites += $rw;
                    $stmt = $stmt2;
                }
                try {
                    $pdo->exec($stmt);
                } catch (\Throwable $e) {
                    throw new \RuntimeException('执行分卷 ' . $name . ' 第 ' . $n . ' 条语句失败：' . self::mysqlErrorHuman($e, false));
                }
            }
            $state['db_index'] = $idx + 1;
            $state['collation_rewrites'] = (int) ($state['collation_rewrites'] ?? 0) + $rewrites;
            $state['log'][] = ['t' => gmdate('c'), 'msg' => '已导入分卷 ' . $name . '（' . $n . ' 条语句'
                . ($rewrites > 0 ? '，兼容改写排序规则 ' . $rewrites . ' 处' : '') . '）'];
            if ($state['db_index'] >= count($vols)) {
                try {
                    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
                } catch (\Throwable $e2) {
                    // 忽略
                }
                $state['status'] = ! empty($state['manifest']['include_attachments']) ? 'restoring_attachments' : 'finalizing';
            }
            return $state;
        } catch (\Throwable $e) {
            $state['error'] = '恢复 MySQL 数据库失败（分卷 ' . $name . '）：' . $e->getMessage();
            $state['status'] = 'rolling_back';
            $state['rb_index'] = 0;
            self::logLine($state, $state['error']);
            self::audit($state, 'restore.fail');
            return $state;
        }
    }



    /** 读取 SQL 分卷（.gz 自动解压） */
    private static function readVolume(string $path): string
    {
        if (str_ends_with($path, '.gz')) {
            if (! function_exists('gzopen')) {
                throw new \RuntimeException('缺少 zlib 扩展，无法解压 .gz 分卷');
            }
            $h = @gzopen($path, 'rb');
            if ($h === false) {
                throw new \RuntimeException('无法打开分卷：' . basename($path));
            }
            $out = '';
            while (! gzeof($h)) {
                $buf = gzread($h, 1048576);
                if ($buf === false) {
                    break;
                }
                $out .= $buf;
            }
            gzclose($h);
            return $out;
        }
        $raw = @file_get_contents($path);
        return $raw === false ? '' : $raw;
    }



    private static function mysqlErrorHuman(\Throwable $e, bool $probe): string
    {
        $msg = $e->getMessage();
        $code = 0;
        if ($e instanceof \PDOException && isset($e->errorInfo[1])) {
            $code = (int) $e->errorInfo[1];
        }
        if ($code === 0 && preg_match('/\b(10\d\d|11\d\d|12\d\d|1290)\b/', $msg, $m)) {
            $code = (int) $m[1];
        }
        $dbName = '';
        $dbUser = '';
        $dbHost = '';
        try {
            $cfg = $GLOBALS['config']['db'] ?? [];
            $dbName = (string) ($cfg['name'] ?? '');
            $dbUser = (string) ($cfg['user'] ?? '');
            $dbHost = (string) ($cfg['host'] ?? 'localhost');
        } catch (\Throwable $e2) {
            // 忽略
        }
        $grant = $dbName !== '' ? 'GRANT ALL PRIVILEGES ON `' . str_replace('`', '', $dbName) . '`.* TO \'' . str_replace("'", '', $dbUser) . '\'@\'' . str_replace("'", '', $dbHost) . '\';' : '';
        switch ($code) {
            case 1045:
                return '数据库账号或密码不正确（错误 1045）。请检查 data/config.php 的 db.user / db.pass。原始信息：' . mb_substr($msg, 0, 160);
            case 1044:
                return '数据库账号没有访问当前库的权限（错误 1044）。请检查 db.name，或让主机商给该账号授予当前库权限。原始信息：' . mb_substr($msg, 0, 160);
            case 1049:
                return '配置里的数据库不存在（错误 1049）。请检查 data/config.php 的 db.name。原始信息：' . mb_substr($msg, 0, 160);
            case 1142:
            case 1227:
            case 1290:
                $tip = $probe
                    ? '当前数据库账号缺少「建表 / 删表」权限，一键恢复无法进行。请让主机商或主机面板给该账号授予当前库的全部权限后重试'
                    : '当前数据库账号权限不足，导入中途被拒绝';
                return $tip . ($grant !== '' ? '（授权语句：' . $grant . '）' : '')
                    . '。也可以下载备份包，在 phpMyAdmin 里按包内 RESTORE.txt 手工导入（同样需要这些权限）。原始信息：' . mb_substr($msg, 0, 160);
            default:
                return $msg;
        }
    }
}
