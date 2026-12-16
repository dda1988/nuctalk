<?php

declare(strict_types=1);

namespace App;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\Auth;
use Core\DB;
use Core\Migrator;
use Core\Perm;
use Core\Schema;
use Core\Util;

/**
 * 一键恢复（v1.2.3 新增；取代 2026-12-08「不做后台一键恢复」一条）。
 *
 * 核心硬原则（任一被破坏都会把站搞坏，改动前先读完）：
 *  1. 先回滚点，后动手：点击确认后的第一件写数据的事，是自动生成一份当前状态的
 *     完整备份（purpose=pre_restore）。生成失败就中止，当前数据一字节不动。
 *  2. 数据库与附件回到同一时点：只还原数据库会出现「帖子引用不存在的图」；
 *     只还原附件会出现「孤儿文件 / 旧图配新帖」。
 *  3. SQL 不带库名、账号、DEFINER：同一个包可以恢复到另一个库名 / 另一个数据库账号；
 *     恢复不猜、不自动提权、不写 GRANT、不读包里的任何凭据。
 *  4. 串行执行 + 维护闸门：data/restore.lock 是主闸门（数据库里的 site.maintenance
 *     在换库那一刻会跟着变，不能单独靠它）；状态推进用 flock 独占。
 *  5. 每步可查、失败可回滚：任何一步失败自动用回滚点还原，并如实报告。
 *
 * 请求模型：
 *  - 恢复相关请求全部在 index.php 最前面（DB 初始化 / Migrator / 会话 / 插件启动之前）
 *    交给本类的 earlyHandle()：换库途中数据库可能是「半导入」状态，不能先跑 Migrator，
 *    也不能依赖换库前的登录会话。
 *  - 步骤推进固定为 POST task=restore_step，只认 rid + HttpOnly 恢复令牌 cookie，
 *    不接受普通会话（换库后原会话已失效）；一个请求只做一步，前端串行调用。
 *  - 状态文件 data/restore/<rid>.json；工作目录 data/restore/<rid>/；锁 data/restore.lock。
 *
 * 权限：新权限 system.restore 默认仅创始人。确认时必须再输入当前登录账号的密码。
 */
final class Restore
{
    public const TOKEN_COOKIE = 'nt_restore';
    public const CONFIRM_WORD = '恢复';

    private const RID_PATTERN = '/^rs_\d{8}_\d{6}_[0-9a-f]{6}$/';
    private const INBOX_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.zip$/';
    private const MAX_INBOX_FILES = 50;

    /** 终态：不再推进 */
    private const FINAL = ['done', 'rolled_back', 'rollback_failed', 'failed', 'probe_failed'];

    // ---------------------------------------------------------------- 目录与锁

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

    // ---------------------------------------------------------------- 入口分流

    /**
     * 这个请求是否要绕过正常入口（DB 初始化/Migrator/会话/插件）直接交给恢复处理器。
     * 覆盖：所有 restore_* POST；维护页带 restore/rid 参数；锁存在时的任何 admin.maintenance 请求。
     */
    public static function isEarlyRequest(): bool
    {
        if ((string) ($_GET['r'] ?? '') !== 'admin.maintenance') {
            return false;
        }
        $task = (string) ($_POST['task'] ?? '');
        if (str_starts_with($task, 'restore_')) {
            return true;
        }
        if (isset($_GET['restore']) || isset($_GET['rid'])) {
            return true;
        }
        if (self::locked()) {
            return true;
        }
        return false;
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

    /** 恢复页统一入口（index.php 在 DB 初始化之前调用） */
    public static function earlyHandle(): void
    {
        @set_time_limit(0);
        if (! headers_sent()) {
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('Referrer-Policy: same-origin');
        }

        $task = (string) ($_POST['task'] ?? '');
        if ($task === 'restore_step') {
            self::stepEndpoint();
            return;
        }

        // 会话 / 登录态：锁存在且库处于半导入时状态允许失败，不阻断令牌页
        $me = null;
        try {
            if (! DB::ready()) {
                DB::init($GLOBALS['config']);
            }
            // 尽量把结构补齐（含让 SessionStore 可用）：恢复锁存在但数据库完好时，
            // 创始人重新登录的会话还需要它；半导入状态下这里会失败，忽略即可。
            try {
                Migrator::run();
            } catch (\Throwable $e) {
                // 数据库不可用：继续，后面的 Auth::start 会退回文件会话 / 取不到用户
            }
            Auth::start();
            $me = Auth::user();
        } catch (\Throwable $e) {
            $me = null;
        }
        $isFounder = $me !== null && Perm::can($me, 'system.restore');

        try {
            $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

            if ($method === 'POST') {
                $getRestore = (string) ($_GET['restore'] ?? '');
                if ($task === 'restore_upload' || ($getRestore === 'upload' && $task === '')) {
                    self::actionUpload($me, $isFounder);
                    return;
                }
                if ($task === 'restore_start') {
                    self::actionStart($me, $isFounder);
                    return;
                }
                if ($task === 'restore_rescue') {
                    self::actionRescue($me, $isFounder);
                    return;
                }
                if ($task === 'restore_cancel') {
                    self::actionCancel($me, $isFounder);
                    return;
                }
                // 不认识的 POST：回到维护列表 / 锁页
                Util::redirect('index.php?r=admin.maintenance');
            }

            // ---------- GET ----------
            $restore = (string) ($_GET['restore'] ?? '');
            $rid = (string) ($_GET['rid'] ?? '');

            if ($rid !== '') {
                if (! preg_match(self::RID_PATTERN, $rid)) {
                    self::renderMessage($me, '任务不存在', '恢复任务编号不合法。', 'err');
                    return;
                }
                $state = self::loadState($rid);
                if (! $state) {
                    self::renderMessage($me, '任务不存在', '找不到这次恢复任务，可能已清理。请回到维护工具重新开始。', 'err');
                    return;
                }
                $tokenOk = self::tokenValidFor($rid);
                if (! $tokenOk && ! $isFounder) {
                    self::denyGate($me);
                    return;
                }
                if ($restore === 'run' || $state['status'] !== 'inspect') {
                    if ($state['status'] === 'inspect' || $state['status'] === 'inspect_blocked') {
                        self::renderReport($state, $me, $isFounder, $tokenOk, null);
                    } elseif (in_array($state['status'], self::FINAL, true)) {
                        self::renderResult($state, $me, $isFounder, $tokenOk);
                    } else {
                        self::renderRun($state, $me, $isFounder, $tokenOk);
                    }
                    return;
                }
                self::renderReport($state, $me, $isFounder, $tokenOk, null);
                return;
            }

            if ($restore === 'inspect') {
                if (! $isFounder) {
                    self::denyGate($me);
                    return;
                }
                if (self::locked()) {
                    self::renderLocked($me, $isFounder);
                    return;
                }
                $type = isset($_GET['inbox']) && $_GET['inbox'] !== '' ? 'inbox' : 'backup';
                $ref = $type === 'inbox' ? (string) $_GET['inbox'] : (string) ($_GET['id'] ?? '');
                $state = self::inspect($me, $type, $ref);
                if (in_array($state['status'], ['inspect', 'inspect_blocked'], true)) {
                    self::renderReport($state, $me, $isFounder, false, null);
                } else {
                    self::renderMessage($me, '无法预检', (string) ($state['error'] ?? '备份包无法检查'), 'err', $state);
                }
                return;
            }

            if (self::locked()) {
                self::renderLocked($me, $isFounder);
                return;
            }
            Util::redirect('index.php?r=admin.maintenance');
        } catch (\Throwable $e) {
            \Core\Env::log('restore', 'earlyHandle 异常：' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            self::renderMessage($me, '恢复页出错', '恢复页处理失败：' . $e->getMessage(), 'err');
        }
    }

    /** 无权限时的响应：锁存在给维护页，否则回维护列表/登录 */
    private static function denyGate(?array $me): void
    {
        if (self::locked()) {
            http_response_code(503);
            header('Retry-After: 60');
            require NUCTALK_VIEWS . '/maintenance.php';
            exit;
        }
        if (! $me) {
            Util::flash('请先登录');
            Util::redirect('index.php?r=user.login');
        }
        http_response_code(403);
        self::renderMessage($me, '没有权限', '一键恢复仅创始人（或被授予「恢复备份」权限的账号）可用。', 'err');
    }

    // ---------------------------------------------------------------- 状态读写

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

    // ---------------------------------------------------------------- 预检

    /**
     * 只读预检一份备份包，生成恢复任务状态（status=inspect 表示可继续；inspect_blocked 表示被拦截）。
     * 任何拦截都不改站点数据：最多在 data/restore/<rid>/ 下解出数据库分卷并校验，被拦截时删除工作目录。
     */
    private static function inspect(?array $me, string $type, string $ref): array
    {
        $rid = 'rs_' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(3));
        $work = self::workDir($rid);
        $state = [
            'rid' => $rid,
            'created_at' => gmdate('c'),
            'updated_at' => gmdate('c'),
            'operator_id' => (int) ($me['id'] ?? 0),
            'operator_name' => (string) ($me['username'] ?? ''),
            'source' => ['type' => $type, 'ref' => $ref, 'id' => '', 'name' => $ref, 'zip_sha256' => '', 'bytes' => 0],
            'status' => 'inspect_blocked',
            'manifest' => [],
            'volumes' => [],
            'report' => ['summary' => [], 'blocks' => [], 'warnings' => [], 'can_start' => false],
            'error' => null,
            'log' => [],
        ];
        $blocks = [];
        $warnings = [];
        $zipPath = '';

        $block = static function (string $msg) use (&$blocks): void {
            $blocks[] = $msg;
        };

        try {
            // 1. 定位来源
            if ($type === 'inbox') {
                if (! preg_match(self::INBOX_PATTERN, $ref)) {
                    $block('收件目录文件名不合法。');
                } else {
                    $src = self::inboxDir() . '/' . $ref;
                    if (! is_file($src)) {
                        $block('收件目录里找不到这个文件：' . $ref);
                    } elseif ((int) @filesize($src) <= 0) {
                        $block('备份包是空文件。');
                    } elseif (! @mkdir($work, 0700, true)) {
                        $block('无法创建工作目录，请检查 data/restore 是否可写。');
                    } elseif (! @copy($src, $work . '/source.zip')) {
                        $block('无法把备份包复制到工作目录（磁盘空间不足或权限不足）。');
                    } else {
                        $zipPath = $work . '/source.zip';
                        $state['source']['name'] = $ref;
                        $state['source']['inbox_name'] = $ref;
                    }
                }
            } else {
                $b = null;
                if (preg_match('/^bk_\d{8}_\d{6}_[0-9a-f]{6}$/', $ref)) {
                    $b = Backup::find($ref);
                } elseif (preg_match('/^backup-\d{8}-\d{6}\.sqlite$/', $ref)) {
                    $legacy = Backup::find($ref);
                    if ($legacy !== null) {
                        $block('这是旧版快照（backup-*.sqlite）：没有附件、没有清单，不支持一键恢复，请继续按旧办法手工恢复。');
                    }
                }
                if ($b === null && ! $blocks) {
                    $block('备份不存在或已被删除。');
                } elseif ($b !== null) {
                    $state['source']['id'] = (string) $b['id'];
                    $state['source']['name'] = (string) $b['name'];
                    $state['source']['bytes'] = (int) $b['size'];
                    if (! empty($b['legacy'])) {
                        $block('这是旧版快照（backup-*.sqlite）：没有附件、没有清单，不支持一键恢复，请继续按旧办法手工恢复。');
                    } elseif (($b['status'] ?? '') !== 'ok') {
                        $block('这份备份的状态是「异常」或文件不存在，不能用于恢复。');
                    } elseif (! is_file((string) $b['path'])) {
                        $block('备份包文件不存在，请刷新列表。');
                    } else {
                        $v = Backup::verify($ref);
                        if (empty($v['ok'])) {
                            $block('备份校验未通过：' . (string) $v['message']);
                        }
                        $zipPath = (string) $b['path'];
                    }
                }
            }

            // 2. 外层信息
            if ($zipPath !== '' && is_file($zipPath)) {
                $state['source']['bytes'] = (int) @filesize($zipPath);
                if ($type === 'inbox') {
                    $state['source']['zip_sha256'] = (string) @hash_file('sha256', $zipPath);
                } elseif (! empty($state['source']['id'])) {
                    $b2 = Backup::find((string) $state['source']['id']);
                    $state['source']['zip_sha256'] = is_array($b2) ? (string) ($b2['zip_sha256'] ?? '') : '';
                }
            }

            // 3. 读 manifest
            $manifest = [];
            if (! $blocks) {
                if (! class_exists('\ZipArchive')) {
                    $block('当前 PHP 没有启用 zip 扩展（ZipArchive），无法读取备份包。');
                } else {
                    $m = Backup::manifestOf($zipPath);
                    if (! is_array($m)) {
                        $block('备份包内缺少 manifest.json 或无法解析，不是 NucTalk 完整备份包。');
                    } elseif (($m['format'] ?? '') !== Backup::FORMAT) {
                        $block('备份包格式不正确（format 不是 ' . Backup::FORMAT . '）。');
                    } else {
                        $manifest = $m;
                    }
                }
            }

            // 4. manifest 口径校验
            if ($manifest) {
                $driver = (string) ($manifest['driver'] ?? '');
                $prefix = (string) ($manifest['table_prefix'] ?? '');
                if (! in_array($driver, ['sqlite', 'mysql'], true)) {
                    $block('备份清单里的数据库驱动不合法。');
                } elseif ($driver !== DB::driver()) {
                    $block('数据库类型不一致：备份来自 ' . strtoupper($driver) . '，当前站点是 ' . strtoupper(DB::driver()) . '。不做跨数据库类型恢复。');
                }
                if ($prefix !== DB::prefix()) {
                    $block('表前缀不一致：备份是「' . ($prefix === '' ? '无前缀' : $prefix) . '」，当前站点是「' . (DB::prefix() === '' ? '无前缀' : DB::prefix()) . '」。不做前缀映射恢复。');
                }
                $sv = (string) ($manifest['schema_version'] ?? '');
                if ($sv !== '' && version_compare($sv, Migrator::VERSION, '>')) {
                    $block('备份来自更新的程序结构（结构 ' . $sv . '，当前程序只到 ' . Migrator::VERSION . '）。请先把程序升级到与该备份相同或更高的版本，再恢复。');
                }
                $dbf = is_array($manifest['database_files'] ?? null) ? $manifest['database_files'] : [];
                if (! $dbf) {
                    $block('备份清单里没有数据库分卷信息。');
                }
                if ($driver === 'sqlite') {
                    if (count($dbf) !== 1 || (string) ($dbf[0]['name'] ?? '') !== 'db.sqlite') {
                        $block('SQLite 备份的数据库分卷清单不正确（应只有一个 db.sqlite）。');
                    }
                } elseif ($driver === 'mysql') {
                    $names = [];
                    foreach ($dbf as $f) {
                        $n = (string) ($f['name'] ?? '');
                        if (! preg_match('/^db-\d{3}\.sql(\.gz)?$/', $n)) {
                            $block('MySQL 备份的分卷文件名不合法：' . $n);
                            continue;
                        }
                        $names[] = $n;
                    }
                    sort($names, SORT_STRING);
                    $expect = 1;
                    foreach ($names as $n) {
                        $num = (int) substr($n, 3, 3);
                        if ($num !== $expect) {
                            $block('MySQL 备份的分卷编号不连续（缺少 db-' . str_pad((string) $expect, 3, '0', STR_PAD_LEFT) . '）。');
                            break;
                        }
                        $expect++;
                    }
                    foreach ($names as $n) {
                        if (str_ends_with($n, '.gz') && ! function_exists('gzopen')) {
                            $block('备份是 .sql.gz 分卷，但当前 PHP 没有启用 zlib（gzopen），无法解压。');
                            break;
                        }
                    }
                }
            }

            // 5. ZIP 结构与路径安全校验
            $zipAttCount = 0;
            $zipAttBytes = 0;
            $zipDbSeen = [];
            if (! $blocks && $manifest) {
                $zip = new \ZipArchive();
                if ($zip->open($zipPath) !== true) {
                    $block('备份 ZIP 无法打开（文件损坏）。');
                } else {
                    $allowedDb = [];
                    foreach ((array) $manifest['database_files'] as $f) {
                        $allowedDb[(string) ($f['name'] ?? '')] = (int) ($f['bytes'] ?? 0);
                    }
                    $incAtt = ! empty($manifest['include_attachments']);
                    $maxEntries = (int) ($manifest['attachments_count'] ?? 0) + count($allowedDb) + 12;
                    $numEntries = (int) $zip->numFiles;
                    if ($numEntries > $maxEntries) {
                        $block('ZIP 条目数（' . $numEntries . '）超过清单额定值（' . $maxEntries . '），拒绝继续（防 ZIP 炸弹）。');
                    }
                    $declaredDbBytes = 0;
                    for ($i = 0; $i < $numEntries && ! $blocks; $i++) {
                        $name = (string) $zip->getNameIndex($i);
                        $stat = $zip->statIndex($i);
                        $opsys = 0;
                        $attr = 0;
                        $zip->getExternalAttributesIndex($i, $opsys, $attr);
                        // 符号链接：Unix 外部属性高 16 位为 S_IFLNK
                        if ($opsys === \ZipArchive::OPSYS_UNIX && ((($attr >> 16) & 0170000) === 0120000)) {
                            $block('ZIP 内含有符号链接条目（' . $name . '），拒绝恢复。');
                            break;
                        }
                        if (str_ends_with($name, '/')) {
                            continue; // 目录条目
                        }
                        $bad = $name === ''
                            || str_contains($name, "\0")
                            || str_contains($name, '\\')
                            || str_starts_with($name, '/')
                            || preg_match('/^[A-Za-z]:/', $name) === 1;
                        if (! $bad) {
                            foreach (explode('/', $name) as $seg) {
                                if ($seg === '' || $seg === '.' || $seg === '..') {
                                    $bad = true;
                                    break;
                                }
                            }
                        }
                        if ($bad) {
                            $block('ZIP 内含非法路径条目（' . mb_substr($name, 0, 80) . '），拒绝恢复。');
                            break;
                        }
                        $size = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
                        if ($name === 'manifest.json' || $name === 'RESTORE.txt') {
                            continue;
                        }
                        if (str_starts_with($name, 'database/')) {
                            $dbName = substr($name, 9);
                            if (! isset($allowedDb[$dbName])) {
                                $block('ZIP 内出现了清单之外的数据库文件：' . $dbName);
                                break;
                            }
                            if ($size !== $allowedDb[$dbName]) {
                                $block('数据库分卷 ' . $dbName . ' 的大小与清单不一致（ZIP 内 ' . $size . '，清单 ' . $allowedDb[$dbName] . '）。');
                                break;
                            }
                            $zipDbSeen[$dbName] = true;
                            $declaredDbBytes += $size;
                            continue;
                        }
                        if (str_starts_with($name, 'attachments/')) {
                            if (! $incAtt) {
                                $block('备份清单声明不含附件，但包里却有 attachments/ 文件。');
                                break;
                            }
                            $zipAttCount++;
                            $zipAttBytes += $size;
                            continue;
                        }
                        $block('ZIP 内出现了不允许的条目：' . mb_substr($name, 0, 80));
                        break;
                    }
                    $zip->close();

                    if (! $blocks) {
                        foreach ((array) $manifest['database_files'] as $f) {
                            $n = (string) ($f['name'] ?? '');
                            if (empty($zipDbSeen[$n])) {
                                $block('ZIP 内缺少数据库分卷：' . $n);
                            }
                        }
                        if (! empty($manifest['include_attachments'])) {
                            if ($zipAttCount !== (int) ($manifest['attachments_count'] ?? 0)) {
                                $block('ZIP 内附件数量（' . $zipAttCount . '）与清单（' . (int) ($manifest['attachments_count'] ?? 0) . '）不一致。');
                            }
                            if ($zipAttBytes !== (int) ($manifest['attachments_bytes'] ?? 0)) {
                                $block('ZIP 内附件总大小（' . self::size($zipAttBytes) . '）与清单（' . self::size((int) ($manifest['attachments_bytes'] ?? 0)) . '）不一致。');
                            }
                        }
                        $sumManifestDb = 0;
                        foreach ((array) $manifest['database_files'] as $f) {
                            $sumManifestDb += (int) ($f['bytes'] ?? 0);
                        }
                        if ((int) ($manifest['database_bytes'] ?? 0) !== $sumManifestDb) {
                            $block('备份清单内数据库体积合计与分卷明细不一致。');
                        }
                    }
                }
            }

            // 6. 磁盘余量（在解压之前按清单额定值估算）
            $dbBytesEst = 0;
            $attBytesEst = 0;
            if ($manifest) {
                $dbBytesEst = (int) ($manifest['database_bytes'] ?? 0);
                $attBytesEst = ! empty($manifest['include_attachments']) ? (int) ($manifest['attachments_bytes'] ?? 0) : 0;
                if (! $blocks) {
                    $free = @disk_free_space(NUCTALK_DATA);
                    // 需要同时容纳：解出的分卷 + 解出的附件 + 回滚点（临时目录 + 压缩包，约 1.2 倍）
                    $need = (int) ceil(($dbBytesEst * 2 + $attBytesEst * 3) * 1.15) + 32 * 1024 * 1024;
                    if (is_float($free) || is_int($free)) {
                        if ($free > 0 && $free < $need) {
                            $block('data/ 所在磁盘剩余空间不足：预计需要约 ' . self::size($need) . '，当前剩余 ' . self::size((int) $free) . '。请先清理旧备份或扩容后再恢复。');
                        }
                    }
                }
                if (! is_writable(NUCTALK_DATA) || (DB::driver() === 'sqlite' && is_dir(self::workDir($rid)) === false && ! is_writable(NUCTALK_DATA))) {
                    $block('data/ 目录不可写，无法恢复。');
                }
            }

            // 7. 解出数据库分卷并逐个核对 SHA-256
            $volumes = [];
            if (! $blocks && $manifest) {
                $extDir = $work . '/extract/database';
                if (! @mkdir($extDir, 0700, true)) {
                    $block('无法创建工作目录（data/restore 不可写）。');
                } else {
                    $zip = new \ZipArchive();
                    if ($zip->open($zipPath) !== true) {
                        $block('备份 ZIP 无法打开（文件损坏）。');
                    } else {
                        foreach ((array) $manifest['database_files'] as $f) {
                            $n = (string) ($f['name'] ?? '');
                            $wantBytes = (int) ($f['bytes'] ?? 0);
                            $wantSha = (string) ($f['sha256'] ?? '');
                            $raw = $zip->getFromName('database/' . $n);
                            if ($raw === false) {
                                $block('无法从 ZIP 读取数据库分卷 ' . $n . '。');
                                break;
                            }
                            if (strlen($raw) !== $wantBytes) {
                                $block('数据库分卷 ' . $n . ' 解出后的字节数与清单不一致。');
                                break;
                            }
                            $gotSha = hash('sha256', $raw);
                            if ($wantSha === '' || ! hash_equals($wantSha, $gotSha)) {
                                $block('数据库分卷 ' . $n . ' 的 SHA-256 与清单不一致（文件损坏或被改动）。');
                                break;
                            }
                            if (! str_ends_with($n, '.gz') && str_starts_with($raw, 'SQLite format 3')) {
                                // SQLite 库头检查
                                if (strlen($raw) < 100) {
                                    $block('SQLite 数据库文件头不完整。');
                                    break;
                                }
                            } elseif ($n === 'db.sqlite' && ! str_starts_with($raw, "SQLite format 3\0")) {
                                $block('备份里的 db.sqlite 不是有效的 SQLite 数据库文件。');
                                break;
                            }
                            if (@file_put_contents($extDir . '/' . $n, $raw) === false) {
                                $block('无法把数据库分卷写入工作目录（磁盘空间不足或权限不足）。');
                                break;
                            }
                            @chmod($extDir . '/' . $n, 0600);
                            $volumes[] = ['name' => $n, 'bytes' => strlen($raw), 'sha256' => $gotSha];
                        }
                        $zip->close();
                    }
                }
            }

            // 8. 当前站点概览 + 差异提示 / 拦截
            $countsBackup = is_array($manifest['counts'] ?? null) ? $manifest['counts'] : [];
            $countsNow = Backup::tableCounts();
            $upStats = self::dirStats(NUCTALK_DATA . '/uploads');

            $summary = [
                'source_type' => $type === 'inbox' ? '外部备份包（收件目录）' : '站内备份',
                'source_name' => (string) $state['source']['name'],
                'source_id' => (string) $state['source']['id'],
                'bytes' => (int) $state['source']['bytes'],
                'zip_sha256' => (string) $state['source']['zip_sha256'],
                'created_at' => (string) ($manifest['created_at'] ?? ''),
                'app_version' => (string) ($manifest['app_version'] ?? ''),
                'schema_version' => (string) ($manifest['schema_version'] ?? ''),
                'schema_now' => Migrator::VERSION,
                'driver' => (string) ($manifest['driver'] ?? ''),
                'prefix' => (string) ($manifest['table_prefix'] ?? ''),
                'purpose' => ($manifest['purpose'] ?? 'manual') === 'pre_restore' ? 'pre_restore' : 'manual',
                'include_attachments' => ! empty($manifest['include_attachments']),
                'db_files' => count((array) ($manifest['database_files'] ?? [])),
                'db_bytes' => (int) ($manifest['database_bytes'] ?? 0),
                'att_count' => (int) ($manifest['attachments_count'] ?? 0),
                'att_bytes' => (int) ($manifest['attachments_bytes'] ?? 0),
                'gzip' => ! empty($manifest['gzip']),
                'counts_backup' => $countsBackup,
                'counts_now' => $countsNow,
                'uploads_now_count' => $upStats['count'],
                'uploads_now_bytes' => $upStats['bytes'],
                'storage' => is_array($manifest['storage'] ?? null) ? $manifest['storage'] : null,
            ];

            if ($manifest && ! $blocks) {
                // —— 警告（黄）：可以恢复，但先说清楚后果 ——
                $incAtt = ! empty($manifest['include_attachments']);
                if (($summary['purpose']) === 'pre_restore') {
                    $warnings[] = '这是一份「恢复前自动生成」的回滚点备份。恢复它等于撤销上一次恢复，把站点退回那一次恢复前的状态。';
                }
                if (! $incAtt) {
                    $warnings[] = '该备份不含附件（生成时未包含 data/uploads/）。恢复只还原数据库，附件目录保持当前状态，可能出现数据库中引用不到对应图片的情况。';
                }
                if ($summary['schema_version'] !== '' && version_compare($summary['schema_version'], Migrator::VERSION, '<')) {
                    $warnings[] = '备份来自旧结构（' . $summary['schema_version'] . '），当前程序结构是 ' . Migrator::VERSION . '。恢复完成后会自动执行结构迁移，再开放访问。';
                }
                if ($countsBackup) {
                    $labels = ['users' => '用户', 'threads' => '主题', 'posts' => '帖子', 'attachments' => '附件', 'forums' => '版块'];
                    $diffs = [];
                    foreach ($labels as $k => $label) {
                        if (isset($countsBackup[$k], $countsNow[$k]) && (int) $countsBackup[$k] !== (int) $countsNow[$k]) {
                            $diff = (int) $countsNow[$k] - (int) $countsBackup[$k];
                            $diffs[] = $label . ' ' . (int) $countsNow[$k] . ' → ' . (int) $countsBackup[$k]
                                . ($diff > 0 ? '（少 ' . $diff . ' 条）' : '（多 ' . abs($diff) . ' 条）');
                        }
                    }
                    if ($diffs) {
                        $warnings[] = '与当前站点相比，恢复后数量变化：' . implode('；', $diffs) . '。备份时间之后新增或修改的这些内容会消失 / 回退。';
                    }
                } else {
                    $warnings[] = '这份备份包没有内容概览（旧版包），无法提前告诉你具体会少多少帖子与用户；恢复后数据会回到备份生成时点。';
                }
                if ($incAtt) {
                    $cur = $upStats['count'];
                    $bak = (int) $summary['att_count'];
                    $extra = max(0, $cur - $bak);
                    $miss = max(0, $bak - $cur);
                    if ($extra > 0 || $miss > 0) {
                        $warnings[] = '附件目录会被整体替换：当前 ' . $cur . ' 个文件 / ' . self::size($upStats['bytes'])
                            . '，备份内 ' . $bak . ' 个 / ' . self::size((int) $summary['att_bytes'])
                            . ($extra > 0 ? '；当前多出的 ' . $extra . ' 个文件会被移走（已包含在回滚点里）' : '')
                            . ($miss > 0 ? '；包内的 ' . $miss . ' 个文件会补回' : '') . '。';
                    }
                }
                $storage = $summary['storage'];
                if (is_array($storage) && ($storage['policy'] ?? 'local') === 'all') {
                    $warnings[] = '该备份生成时开启了「全部上云」策略：已删除本地原图的云端附件不在备份包内。恢复后这些图片能否显示，取决于对象存储里的对象与访问域名是否仍然可用，否则会 404。';
                } elseif ($storage === null) {
                    try {
                        if (\Core\Storage::enabled()) {
                            $warnings[] = '当前站点开启了对象存储，但这份备份没有记录图床策略（旧版包）。恢复后如果部分图片无法显示，请检查对象存储里的对象与访问域名。';
                        }
                    } catch (\Throwable $e) {
                        // 忽略
                    }
                }
                $warnings[] = '备份时间之后新增的账号、主题、回复、附件以及修改过的密码都会回到备份时点；恢复完成后全站会话清空，所有人（包括你）需要用备份时点的账号密码重新登录。';
                $warnings[] = '不恢复 data/config.php、头像（data/avatars/）、Logo（data/branding/）与插件文件；这些保持当前状态。';
                if ($type === 'inbox') {
                    $warnings[] = '恢复完成后，收件目录里的这个原始文件会被自动删除（避免重复占用空间）；如需保留请先另存。';
                }
                foreach (self::extraWarnings($manifest) as $w) {
                    $warnings[] = $w;
                }
            }
        } catch (\Throwable $e) {
            $block('预检过程出错：' . $e->getMessage());
        }

        // 写入状态
        $state['manifest'] = $manifest ? [
            'format' => (string) ($manifest['format'] ?? ''),
            'id' => (string) ($manifest['id'] ?? ''),
            'created_at' => (string) ($manifest['created_at'] ?? ''),
            'app_version' => (string) ($manifest['app_version'] ?? ''),
            'schema_version' => (string) ($manifest['schema_version'] ?? ''),
            'driver' => (string) ($manifest['driver'] ?? ''),
            'table_prefix' => (string) ($manifest['table_prefix'] ?? ''),
            'include_attachments' => ! empty($manifest['include_attachments']),
            'attachments_count' => (int) ($manifest['attachments_count'] ?? 0),
            'attachments_bytes' => (int) ($manifest['attachments_bytes'] ?? 0),
            'database_files' => is_array($manifest['database_files'] ?? null) ? $manifest['database_files'] : [],
            'database_bytes' => (int) ($manifest['database_bytes'] ?? 0),
            'gzip' => ! empty($manifest['gzip']),
            'purpose' => ($manifest['purpose'] ?? 'manual') === 'pre_restore' ? 'pre_restore' : 'manual',
            'counts' => is_array($manifest['counts'] ?? null) ? $manifest['counts'] : [],
            'storage' => is_array($manifest['storage'] ?? null) ? $manifest['storage'] : null,
        ] : [];
        $state['volumes'] = $volumes;
        $state['report'] = [
            'summary' => $summary,
            'blocks' => array_values(array_unique($blocks)),
            'warnings' => array_values(array_unique($warnings)),
            'can_start' => ! $blocks && $volumes !== [],
        ];

        if (! $blocks) {
            $state['status'] = 'inspect';
            $state['error'] = null;
            $state['log'][] = ['t' => gmdate('c'), 'msg' => '预检通过：' . $summary['source_name']];
        } else {
            $state['status'] = 'inspect_blocked';
            $state['error'] = implode('；', $state['report']['blocks']);
            // 被拦截：清掉已解出的文件和工作目录，什么都不留
            self::rmTree($work);
            $state['log'][] = ['t' => gmdate('c'), 'msg' => '预检拦截：' . $state['error']];
        }

        self::saveState($state);
        return $state;
    }

    /** 允许扩展点：当前没有额外提醒时返回空数组（保留给后续版本） */
    private static function extraWarnings(array $manifest): array
    {
        return [];
    }

    // ---------------------------------------------------------------- 确认

    private static function csrfSessionOk(): bool
    {
        if (! Util::isPost()) {
            return false;
        }
        $got = (string) ($_POST['_csrf'] ?? '');
        $have = (string) ($_SESSION['_csrf'] ?? '');
        return $have !== '' && $got !== '' && hash_equals($have, $got);
    }

    private static function actionStart(?array $me, bool $isFounder): void
    {
        if (! $isFounder || ! $me) {
            self::denyGate($me);
            return;
        }
        if (! self::csrfSessionOk()) {
            http_response_code(419);
            echo '表单已过期，请刷新后重试。';
            return;
        }
        $rid = (string) ($_POST['rid'] ?? '');
        if (! preg_match(self::RID_PATTERN, $rid)) {
            self::renderMessage($me, '无法开始', '恢复任务编号不合法。', 'err');
            return;
        }
        $state = self::loadState($rid);
        if (! $state) {
            self::renderMessage($me, '无法开始', '恢复任务不存在或已被清理。', 'err');
            return;
        }
        if (self::locked()) {
            self::renderLocked($me, $isFounder);
            return;
        }
        if ($state['status'] !== 'inspect' || empty($state['report']['can_start'])) {
            self::renderMessage($me, '无法开始', '这个任务当前不能开始（预检未通过或状态已变化），请重新从备份列表检查。', 'err', $state);
            return;
        }

        $agree = (string) ($_POST['agree'] ?? '');
        $word = trim((string) ($_POST['confirm_word'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $err = null;
        if ($agree !== '1') {
            $err = '请先勾选「我已了解后果，并已为需要保留的数据另做了备份」。';
        } elseif ($word !== self::CONFIRM_WORD) {
            $err = '确认词不正确：请输入「' . self::CONFIRM_WORD . '」两个字。';
        } elseif ($password === '' || ! Auth::verify($password, (string) ($me['password'] ?? ''))) {
            $err = '当前登录账号的密码不正确。';
        }
        if ($err !== null) {
            http_response_code(422);
            self::renderReport($state, $me, $isFounder, false, $err);
            return;
        }

        // 生成恢复令牌：HttpOnly + SameSite=Lax；状态文件只存 SHA-256
        $token = bin2hex(random_bytes(32));
        $state['token_hash'] = hash('sha256', $token);
        $state['token_expires'] = time() + 86400;
        $state['status'] = 'confirmed';
        $state['operator_id'] = (int) $me['id'];
        $state['operator_name'] = (string) $me['username'];
        $state['started_at'] = gmdate('c');
        $state['error'] = null;
        $state['rollback_error'] = null;
        $state['log'][] = ['t' => gmdate('c'), 'msg' => '用户确认开始恢复'];
        self::saveState($state);
        self::setTokenCookie($token);
        self::audit($state, 'restore.start');
        $latest = self::latest();
        if ($latest && ($latest['status'] ?? '') === 'done' && ($latest['rollback_id'] ?? '') !== ''
            && (string) $latest['rollback_id'] === (string) $state['source']['id']) {
            self::audit($state, 'restore.undo');
        }
        Util::redirect('index.php?r=admin.maintenance&restore=run&rid=' . $rid);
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

    /** 放弃一个尚未开始（仅预检）的任务 */
    private static function actionCancel(?array $me, bool $isFounder): void
    {
        $rid = (string) ($_POST['rid'] ?? '');
        if (! preg_match(self::RID_PATTERN, $rid)) {
            Util::redirect('index.php?r=admin.maintenance');
        }
        $state = self::loadState($rid);
        $tokenOk = self::tokenValidFor($rid);
        if (! $isFounder && ! $tokenOk) {
            self::denyGate($me);
            return;
        }
        if ($state && $state['status'] === 'inspect') {
            self::rmTree(self::workDir($rid));
            @unlink(self::statePath($rid));
        }
        Util::redirect('index.php?r=admin.maintenance');
    }

    // ---------------------------------------------------------------- 上传

    private static function actionUpload(?array $me, bool $isFounder): void
    {
        if (! $isFounder || ! $me) {
            self::denyGate($me);
            return;
        }
        if (self::locked()) {
            self::renderLocked($me, $isFounder);
            return;
        }
        // 表单没解析出来（post_max_size 超限）时 $_POST 为空：给出明确的替代方案
        if (! $_POST) {
            $limit = self::size(\Core\Env::uploadLimit());
            self::renderMessage($me, '上传失败：文件超过服务器限制', '备份包超过了 PHP 允许的上传大小（当前约 ' . $limit . '，upload_max_filesize / post_max_size 取小）。请改用主机面板或 FTP 把 zip 放进 data/restore_inbox/ 目录，然后回到维护工具刷新，在「外部备份包」列表里点「检查并恢复」。', 'err');
            return;
        }
        if (! self::csrfSessionOk()) {
            http_response_code(419);
            echo '表单已过期，请刷新后重试。';
            return;
        }
        $f = $_FILES['backup_zip'] ?? null;
        if (! is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $code = is_array($f) ? (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
            $msg = match ($code) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => '文件超过 PHP 允许的上传大小（' . self::size(\Core\Env::uploadLimit()) . '）。请把 zip 放进 data/restore_inbox/ 后从列表里选。',
                UPLOAD_ERR_NO_FILE => '没有选择文件。',
                UPLOAD_ERR_PARTIAL => '文件只上传了一部分，请重试。',
                default => '上传失败（错误码 ' . $code . '），请把 zip 放进 data/restore_inbox/ 后从列表里选。',
            };
            Util::flash($msg, 'err');
            Util::redirect('index.php?r=admin.maintenance');
        }
        $origName = (string) ($f['name'] ?? '');
        if (! preg_match('/\.zip$/i', $origName)) {
            Util::flash('只能上传 .zip 格式的 NucTalk 备份包。', 'err');
            Util::redirect('index.php?r=admin.maintenance');
        }
        if ((int) ($f['size'] ?? 0) <= 0) {
            Util::flash('文件是空的，无法恢复。', 'err');
            Util::redirect('index.php?r=admin.maintenance');
        }
        if (! is_uploaded_file((string) $f['tmp_name'])) {
            Util::flash('上传临时文件失效，请重试。', 'err');
            Util::redirect('index.php?r=admin.maintenance');
        }
        $inbox = self::inboxDir();
        $name = 'up_' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.zip';
        $dest = $inbox . '/' . $name;
        if (! @move_uploaded_file((string) $f['tmp_name'], $dest)) {
            Util::flash('保存上传文件失败，请检查 data/restore_inbox 是否可写。', 'err');
            Util::redirect('index.php?r=admin.maintenance');
        }
        @chmod($dest, 0600);
        Util::redirect('index.php?r=admin.maintenance&restore=inspect&inbox=' . rawurlencode($name));
    }

    // ---------------------------------------------------------------- 步骤推进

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

    // --- 步骤 2：数据库权限探针（仅 MySQL）---

    private static function stepProbe(array $state): array
    {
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

    // --- 步骤 3：生成回滚点 ---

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

    // --- 步骤 4：进入维护模式（写锁 + site.maintenance=1）---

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

    // --- 步骤 5：恢复数据库 ---

    private static function stepDb(array $state): array
    {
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

    // --- 步骤 6：恢复附件 ---

    private static function stepAttachments(array $state): array
    {
        if (empty($state['manifest']['include_attachments'])) {
            $state['status'] = 'finalizing';
            return $state;
        }
        $rid = (string) $state['rid'];
        $work = self::workDir($rid);
        $uploads = NUCTALK_DATA . '/uploads';
        $bak = $work . '/uploads.bak';
        $ext = $work . '/extract/attachments';
        $zipPath = self::sourceZipPath($state);
        $expectCount = (int) ($state['manifest']['attachments_count'] ?? 0);
        $expectBytes = (int) ($state['manifest']['attachments_bytes'] ?? 0);
        try {
            if (! empty($state['att_swapped'])) {
                $state['status'] = 'finalizing';
                return $state;
            }
            // 崩溃后恢复现场：uploads 不在但 uploads.bak 与解出的附件都在 → 只差最后一步改名
            if (! is_dir($uploads) && is_dir($bak) && is_dir($ext)) {
                if (! @rename($ext, $uploads)) {
                    throw new \RuntimeException('无法把还原的附件目录放到 data/uploads');
                }
                $state['att_swapped'] = true;
                $state['status'] = 'finalizing';
                return $state;
            }
            // 上一次请求已经完成替换但状态没落盘：bak + uploads 同时存在
            if (is_dir($bak) && is_dir($uploads)) {
                $state['att_swapped'] = true;
                $state['status'] = 'finalizing';
                return $state;
            }
            if (is_dir($bak)) {
                // bak 存在但 uploads 也不在、ext 也不在：状态异常
                if (! is_dir($uploads) && ! is_dir($ext)) {
                    throw new \RuntimeException('附件目录状态异常（备份目录存在但没有可用的附件数据）');
                }
            }
            // 解出附件到工作目录（干净重来）
            self::rmTree($ext);
            if (! @mkdir($ext, 0700, true)) {
                throw new \RuntimeException('无法创建附件解压目录');
            }
            [$files, $bytes] = self::extractAttachments($zipPath, $state, $ext);
            if ($files !== $expectCount || $bytes !== $expectBytes) {
                throw new \RuntimeException('解出的附件与清单不一致（实际 ' . $files . ' 个 / ' . self::size($bytes)
                    . '，清单 ' . $expectCount . ' 个 / ' . self::size($expectBytes) . '）');
            }
            $state['uploads_existed_before'] = is_dir($uploads);
            if (is_dir($uploads)) {
                if (! @rename($uploads, $bak)) {
                    throw new \RuntimeException('无法暂存当前附件目录（请检查 data/ 写权限，或上传目录正被占用）');
                }
            }
            if (! @rename($ext, $uploads)) {
                throw new \RuntimeException('无法把还原的附件目录放到 data/uploads（请检查 data/ 写权限）');
            }
            $state['att_swapped'] = true;
            $state['att_files'] = $files;
            $state['log'][] = ['t' => gmdate('c'), 'msg' => '附件目录已整体替换（' . $files . ' 个文件 / ' . self::size($bytes) . '）'];
            $state['status'] = 'finalizing';
            return $state;
        } catch (\Throwable $e) {
            $state['error'] = '恢复附件失败：' . $e->getMessage();
            $state['status'] = 'rolling_back';
            $state['rb_index'] = 0;
            self::logLine($state, $state['error']);
            self::audit($state, 'restore.fail');
            return $state;
        }
    }

    private static function sourceZipPath(array $state): string
    {
        $type = (string) ($state['source']['type'] ?? 'backup');
        if ($type === 'backup') {
            $b = Backup::find((string) ($state['source']['id'] ?? ''));
            return is_array($b) ? (string) $b['path'] : '';
        }
        return self::workDir((string) $state['rid']) . '/source.zip';
    }

    /**
     * 从 ZIP 解出 attachments/ 到目标目录，逐条校验相对路径，返回 [文件数, 总字节]。
     * 不做 extractTo 一把解：逐条 getStream 流式拷贝，防止 Zip Slip / 越界写入。
     */
    private static function extractAttachments(string $zipPath, array $state, string $targetDir): array
    {
        if ($zipPath === '' || ! is_file($zipPath)) {
            throw new \RuntimeException('来源备份包已不存在');
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException('备份 ZIP 无法打开');
        }
        $count = 0;
        $bytes = 0;
        $prefix = 'attachments/';
        $maxEntries = (int) ($state['manifest']['attachments_count'] ?? 0) + 12;
        $num = (int) $zip->numFiles;
        if ($num > $maxEntries + count((array) ($state['manifest']['database_files'] ?? []))) {
            $zip->close();
            throw new \RuntimeException('ZIP 条目数异常');
        }
        try {
            for ($i = 0; $i < $num; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (! str_starts_with($name, $prefix) || str_ends_with($name, '/')) {
                    continue;
                }
                $rel = substr($name, strlen($prefix));
                if (! self::safeRelPath($rel) || str_contains($name, '\\') || str_contains($name, "\0")) {
                    throw new \RuntimeException('ZIP 内含非法附件路径：' . mb_substr($name, 0, 80));
                }
                $dest = $targetDir . '/' . $rel;
                $dir = dirname($dest);
                if (! is_dir($dir) && ! @mkdir($dir, 0700, true)) {
                    throw new \RuntimeException('无法创建附件子目录');
                }
                $in = $zip->getStream($name);
                if ($in === false) {
                    throw new \RuntimeException('无法读取附件：' . $rel);
                }
                $out = @fopen($dest, 'wb');
                if ($out === false) {
                    fclose($in);
                    throw new \RuntimeException('无法写入附件：' . $rel);
                }
                $n = stream_copy_to_stream($in, $out);
                fclose($in);
                fclose($out);
                if ($n === false) {
                    throw new \RuntimeException('写入附件失败：' . $rel);
                }
                $bytes += (int) $n;
                $count++;
            }
        } finally {
            $zip->close();
        }
        return [$count, $bytes];
    }

    private static function safeRelPath(string $rel): bool
    {
        if ($rel === '' || str_contains($rel, "\0") || str_contains($rel, '\\') || str_starts_with($rel, '/') || preg_match('/^[A-Za-z]:/', $rel)) {
            return false;
        }
        foreach (explode('/', $rel) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                return false;
            }
        }
        return true;
    }

    // --- 步骤 7：收尾 ---

    private static function stepFinalize(array $state): array
    {
        try {
            self::ensureDb();
            // 1. 清空全部会话（所有人用备份时点的密码重新登录）
            DB::run('DELETE FROM sessions');
            // 2. 清缓存（失败只记录，不阻断）
            try {
                foreach ((array) glob(NUCTALK_DATA . '/cache/*') as $f) {
                    if (is_file($f)) {
                        @unlink($f);
                    }
                }
                if (function_exists('opcache_reset')) {
                    @opcache_reset();
                }
            } catch (\Throwable $e) {
                $state['log'][] = ['t' => gmdate('c'), 'msg' => '清缓存告警：' . $e->getMessage()];
            }
            // 3. 恢复维护模式设置（锁文件是主闸门；删锁后站点即恢复访问）
            $prev = ($state['previous_maintenance'] ?? '0') === '1' ? '1' : '0';
            try {
                Schema::saveSetting('site.maintenance', $prev);
            } catch (\Throwable $e) {
                $state['log'][] = ['t' => gmdate('c'), 'msg' => '恢复维护设置告警：' . $e->getMessage()];
            }
            // 4. 记录历史（先落历史再删锁，避免中断后丢记录）
            $state['status'] = 'done';
            $state['finished_at'] = gmdate('c');
            self::recordHistory($state);
            self::audit($state, 'restore.done');
            // 5. 清理工作目录（保留状态 JSON 供结果页读取）；收件目录的原始文件在成功后才删
            self::cleanupWorkspace($state);
            if (! empty($state['source']['inbox_name'])) {
                $inboxName = (string) $state['source']['inbox_name'];
                if (preg_match(self::INBOX_PATTERN, $inboxName)) {
                    @unlink(self::inboxDir() . '/' . $inboxName);
                }
            }
            // 6. 删锁：站点恢复访问
            @unlink(self::lockFile());
            self::logLine($state, '恢复完成');
            return $state;
        } catch (\Throwable $e) {
            $state['error'] = '收尾失败：' . $e->getMessage();
            $state['status'] = 'rolling_back';
            $state['rb_index'] = 0;
            self::logLine($state, $state['error']);
            self::audit($state, 'restore.fail');
            return $state;
        }
    }

    // ---------------------------------------------------------------- 回滚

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

    // ---------------------------------------------------------------- 历史记录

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

    // ---------------------------------------------------------------- 救援

    /**
     * 锁存在且页面可进入时（令牌有效或创始人登录）渲染锁页 / 恢复页。
     * 普通管理员/游客看到 503 维护页。
     */
    private static function renderLocked(?array $me, bool $isFounder): void
    {
        $info = self::lockInfo();
        $rid = (string) ($info['rid'] ?? '');
        if ($rid !== '' && preg_match(self::RID_PATTERN, $rid)) {
            if (self::tokenValidFor($rid)) {
                Util::redirect('index.php?r=admin.maintenance&restore=run&rid=' . $rid);
            }
            if ($isFounder) {
                $state = self::loadState($rid);
                if ($state) {
                    if (in_array($state['status'], ['done', 'rolled_back', 'failed', 'probe_failed'], true)) {
                        // 恢复其实已经结束（写完结果后进程被杀导致锁没删）：清理残留锁与维护设置，展示结果
                        self::ensureDbSafe();
                        try {
                            Schema::saveSetting('site.maintenance', ($state['previous_maintenance'] ?? '0') === '1' ? '1' : '0');
                        } catch (\Throwable $e) {
                        }
                        @unlink(self::lockFile());
                        self::renderResult($state, $me, true, false);
                        return;
                    }
                    if ($state['status'] === 'rollback_failed') {
                        self::renderResult($state, $me, true, false);
                        return;
                    }
                    self::renderRun($state, $me, true, false);
                    return;
                }
            }
        }
        if (! $isFounder && ! ($rid !== '' && self::tokenValidFor($rid))) {
            http_response_code(503);
            header('Retry-After: 60');
            require NUCTALK_VIEWS . '/maintenance.php';
            exit;
        }
        // 创始人但状态文件丢了：给出说明
        $view = new \Core\View();
        $data = [
            'mode' => 'locked_orphan',
            'state' => null,
            'lock' => $info,
            'me' => $me,
            'message' => '检测到恢复锁（data/restore.lock），但找不到对应的恢复任务状态文件。站点正处于维护状态。请不要手动删除数据库或上传目录；先检查 data/restore/ 与 data/logs/restore-*.log，确认数据是否完好后再决定是否删除锁文件解除维护。',
            'csrfHtml' => session_status() === PHP_SESSION_ACTIVE ? Util::csrfField() : '',
        ];
        self::outputAdmin($view, $data, '恢复任务中断');
    }

    /** 救援：继续 / 回滚（创始人登录会话或有效令牌均可） */
    private static function actionRescue(?array $me, bool $isFounder): void
    {
        $rid = (string) ($_POST['rid'] ?? '');
        if (! preg_match(self::RID_PATTERN, $rid)) {
            self::renderMessage($me, '无法继续', '恢复任务编号不合法。', 'err');
            return;
        }
        $state = self::loadState($rid);
        if (! $state) {
            self::renderMessage($me, '无法继续', '恢复任务状态文件不存在。', 'err');
            return;
        }
        $tokenOk = self::tokenValidFor($rid);
        $sessionOk = $me !== null && $isFounder && self::csrfSessionOk();
        if (! $tokenOk && ! $sessionOk) {
            self::denyGate($me);
            return;
        }
        $action = (string) ($_POST['action'] ?? '');
        $status = (string) $state['status'];

        if ($action === 'rollback') {
            if (in_array($status, ['done'], true)) {
                self::renderMessage($me, '不需要回滚', '这次恢复已经成功完成。如需退回恢复前状态，请用恢复结果里的「撤销这次恢复」，或对回滚点备份发起一次新的恢复。', 'warn', $state);
                return;
            }
            if ($status === 'inspect') {
                self::renderMessage($me, '无需回滚', '这个任务还没开始执行，数据没有被改动。直接回到维护工具取消即可。', 'warn', $state);
                return;
            }
            if (in_array($status, ['probe_failed', 'failed', 'rolled_back', 'rollback_failed'], true)) {
                // 没改过数据却残留了锁：清理锁与维护设置
                self::ensureDbSafe();
                $prev = ($state['previous_maintenance'] ?? '0') === '1' ? '1' : '0';
                try {
                    Schema::saveSetting('site.maintenance', $prev);
                } catch (\Throwable $e) {
                }
                @unlink(self::lockFile());
                self::renderResult($state, $me, $isFounder, $tokenOk);
                return;
            }
            if (empty($state['rollback_id'])) {
                // 还没生成回滚点（状态在 snapshotting 前/中）：数据未被修改，直接收尾
                self::ensureDbSafe();
                try {
                    Schema::saveSetting('site.maintenance', ($state['previous_maintenance'] ?? '0') === '1' ? '1' : '0');
                } catch (\Throwable $e) {
                }
                $state['error'] = $state['error'] ?: '恢复在生成回滚点之前中断，站点数据未被修改。';
                $state['status'] = 'failed';
                $state['finished_at'] = gmdate('c');
                self::recordHistory($state);
                @unlink(self::lockFile());
                self::audit($state, 'restore.rescue');
                self::renderResult($state, $me, $isFounder, $tokenOk);
                return;
            }
            $state['status'] = 'rolling_back';
            $state['rb_index'] = 0;
            $state['log'][] = ['t' => gmdate('c'), 'msg' => '站长手动选择回滚到恢复前'];
            self::audit($state, 'restore.rescue');
        } elseif ($action === 'continue') {
            self::audit($state, 'restore.rescue');
            $state['log'][] = ['t' => gmdate('c'), 'msg' => '站长选择继续执行中断的恢复'];
        } else {
            self::renderMessage($me, '未知操作', '不支持的救援操作。', 'err', $state);
            return;
        }

        // 创始人会话救援时重新签发令牌，供后续 restore_step 使用（换库后原会话已失效）
        if ($sessionOk) {
            $token = bin2hex(random_bytes(32));
            $state['token_hash'] = hash('sha256', $token);
            $state['token_expires'] = time() + 86400;
            self::setTokenCookie($token);
        }
        $state['updated_at'] = gmdate('c');
        self::saveState($state);
        Util::redirect('index.php?r=admin.maintenance&restore=run&rid=' . $rid);
    }

    private static function ensureDbSafe(): void
    {
        try {
            self::ensureDb();
        } catch (\Throwable $e) {
            // 忽略
        }
    }

    // ---------------------------------------------------------------- SQL 工具（公开给单元测试）

    /**
     * 纯 PHP SQL 语句切分：处理单引号字符串（含 \' \\ 转义、'' 双写）、反引号标识符、
     * -- 行注释、# 行注释、/* *\/ 块注释，按分号切分并去掉空语句。
     *
     * @return array<int,string>
     */
    public static function splitSql(string $sql): array
    {
        $out = [];
        $buf = '';
        $len = strlen($sql);
        $i = 0;
        $inS = false;
        $inB = false;
        $inLine = false;
        $inBlock = false;
        $ws = static fn (string $c): bool => $c === '' || $c === ' ' || $c === "\t" || $c === "\r" || $c === "\n";
        while ($i < $len) {
            $ch = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';
            if ($inLine) {
                if ($ch === "\n") {
                    $inLine = false;
                    $buf .= "\n";
                }
                $i++;
                continue;
            }
            if ($inBlock) {
                if ($ch === '*' && $next === '/') {
                    $inBlock = false;
                    $i += 2;
                    $buf .= ' ';
                    continue;
                }
                $i++;
                continue;
            }
            if ($inS) {
                $buf .= $ch;
                if ($ch === '\\' && $next !== '') {
                    $buf .= $next;
                    $i += 2;
                    continue;
                }
                if ($ch === "'") {
                    if ($next === "'") {
                        $buf .= $next;
                        $i += 2;
                        continue;
                    }
                    $inS = false;
                }
                $i++;
                continue;
            }
            if ($inB) {
                $buf .= $ch;
                if ($ch === '`') {
                    if ($next === '`') {
                        $buf .= $next;
                        $i += 2;
                        continue;
                    }
                    $inB = false;
                }
                $i++;
                continue;
            }
            if ($ch === "'") {
                $inS = true;
                $buf .= $ch;
                $i++;
                continue;
            }
            if ($ch === '`') {
                $inB = true;
                $buf .= $ch;
                $i++;
                continue;
            }
            if ($ch === '-' && $next === '-' && $ws($i + 2 < $len ? $sql[$i + 2] : '')) {
                $inLine = true;
                $i += 2;
                continue;
            }
            if ($ch === '#') {
                $inLine = true;
                $i++;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $inBlock = true;
                $i += 2;
                continue;
            }
            if ($ch === ';') {
                $t = trim($buf);
                if ($t !== '') {
                    $out[] = $t;
                }
                $buf = '';
                $i++;
                continue;
            }
            $buf .= $ch;
            $i++;
        }
        $t = trim($buf);
        if ($t !== '') {
            $out[] = $t;
        }
        return $out;
    }

    /**
     * 恢复导入的 SQL 白名单校验（只认 NucTalk 自己导出的语句形态）：
     *   SET NAMES / SET FOREIGN_KEY_CHECKS / SET sql_mode
     *   DROP TABLE IF EXISTS <当前前缀表>
     *   CREATE TABLE [IF NOT EXISTS] <当前前缀表> ( ... )
     *   INSERT INTO <当前前缀表> (列) VALUES (...)
     * 出现 USE / GRANT / DEFINER / 跨库限定 / 非当前前缀表 / 写文件等一律拒绝。
     *
     * @return array{ok:bool,type:string,reason:string,table?:string}
     */
    public static function validateSql(string $stmt, string $prefix): array
    {
        $s = trim($stmt);
        if ($s === '') {
            return ['ok' => false, 'type' => 'other', 'reason' => '空语句'];
        }
        // 先去字符串与反引号，用于危险关键字扫描（避免正文里的词误伤）
        $plain = preg_replace("/'(?:\\\\.|''|[^'])*'/s", "''", $s);
        $plain = $plain === null ? $s : $plain;
        $plain = preg_replace('/`(?:``|[^`])*`/', '``', $plain);
        $plain = $plain === null ? $s : $plain;
        if (preg_match('/\b(USE|GRANT|REVOKE|DEFINER|OUTFILE|DUMPFILE|LOAD_FILE|LOAD\s+DATA|CREATE\s+DATABASE|DROP\s+DATABASE|ALTER\s+DATABASE|CREATE\s+USER|DROP\s+USER|ALTER\s+USER|RENAME\s+USER|SET\s+GLOBAL|FLUSH\s+PRIVILEGES)\b/i', $plain, $m)) {
            return ['ok' => false, 'type' => 'other', 'reason' => '包含禁止的关键字 ' . strtoupper($m[1])];
        }

        $checkTable = static function (string $table) use ($prefix): string {
            if ($table === '' || ! preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                return '表名不合法';
            }
            if ($prefix !== '') {
                if (! str_starts_with($table, $prefix) || strlen($table) <= strlen($prefix)) {
                    return '表 ' . $table . ' 不属于当前前缀 ' . $prefix;
                }
            }
            return '';
        };

        // SET ...
        if (preg_match('/^SET\s+/i', $s)) {
            if (preg_match('/^SET\s+NAMES\s+[\'"]?utf8mb4[\'"]?\s*$/i', $s)) {
                return ['ok' => true, 'type' => 'set', 'reason' => ''];
            }
            if (preg_match('/^SET\s+(?:SESSION\s+)?FOREIGN_KEY_CHECKS\s*=\s*[01]\s*$/i', $s)) {
                return ['ok' => true, 'type' => 'set', 'reason' => ''];
            }
            if (preg_match('/^SET\s+(?:SESSION\s+)?sql_mode\s*=\s*\'\'\s*$/i', $s)) {
                return ['ok' => true, 'type' => 'set', 'reason' => ''];
            }
            return ['ok' => false, 'type' => 'set', 'reason' => '不允许的 SET 语句'];
        }

        // DROP TABLE IF EXISTS `t`
        if (preg_match('/^DROP\s+TABLE\s+IF\s+EXISTS\s+`?([A-Za-z0-9_]+)`?\s*$/i', $s, $m)) {
            $err = $checkTable($m[1]);
            if ($err !== '') {
                return ['ok' => false, 'type' => 'drop', 'reason' => $err];
            }
            return ['ok' => true, 'type' => 'drop', 'reason' => '', 'table' => $m[1]];
        }
        if (preg_match('/^DROP\s+/i', $s)) {
            return ['ok' => false, 'type' => 'drop', 'reason' => '只允许 DROP TABLE IF EXISTS <当前前缀表>'];
        }

        // CREATE TABLE
        if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?\s*\(/is', $s, $m)) {
            $err = $checkTable($m[1]);
            if ($err !== '') {
                return ['ok' => false, 'type' => 'create', 'reason' => $err];
            }
            // 表名后必须紧跟括号；拒绝 db.table 之类的限定写法规避
            return ['ok' => true, 'type' => 'create', 'reason' => '', 'table' => $m[1]];
        }
        if (preg_match('/^CREATE\s+/i', $s)) {
            return ['ok' => false, 'type' => 'create', 'reason' => '只允许 CREATE TABLE <当前前缀表>'];
        }

        // INSERT INTO
        if (preg_match('/^INSERT\s+INTO\s+`?([A-Za-z0-9_]+)`?\s*(?:\(|VALUES\b)/is', $s, $m)) {
            $err = $checkTable($m[1]);
            if ($err !== '') {
                return ['ok' => false, 'type' => 'insert', 'reason' => $err];
            }
            return ['ok' => true, 'type' => 'insert', 'reason' => '', 'table' => $m[1]];
        }
        if (preg_match('/^INSERT\s+/i', $s)) {
            return ['ok' => false, 'type' => 'insert', 'reason' => '只允许普通 INSERT INTO <当前前缀表>'];
        }

        $head = strtoupper(strtok($s, " \t\r\n(") ?: $s);
        return ['ok' => false, 'type' => 'other', 'reason' => '不在白名单内的语句类型（' . mb_substr($head, 0, 20) . '）'];
    }

    /**
     * 针对目标 MySQL 实例改写不支持的排序规则（仅 CREATE TABLE 语句）。
     * 只改写版本专属族（utf8mb4_0900_* / utf8mb4_uca1400_*）为通用 collation；
     * 其它不支持的 collation 返回 $bad 让调用方拦截。
     *
     * @return array{0:string,1:int,2:string} [改写后的语句, 改写处数, 不支持且无法自动改写的 collation]
     */
    public static function rewriteCollationsForServer(\PDO $pdo, string $stmt): array
    {
        static $supported = [];
        if (! preg_match_all('/utf8mb4_[a-z0-9_]+/i', $stmt, $m)) {
            return [$stmt, 0, ''];
        }
        $tokens = array_values(array_unique(array_map('strtolower', $m[0])));
        $map = [];
        foreach ($tokens as $tok) {
            if (! array_key_exists($tok, $supported)) {
                try {
                    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLLATIONS WHERE COLLATION_NAME = ?');
                    $st->execute([$tok]);
                    $supported[$tok] = ((int) $st->fetchColumn()) > 0;
                } catch (\Throwable $e) {
                    $supported[$tok] = true; // 查不到就交给服务器判断
                }
            }
            if ($supported[$tok]) {
                continue;
            }
            if (preg_match('/^utf8mb4_(0900|uca1400)_[a-z0-9_]+$/', $tok)) {
                $map[$tok] = str_ends_with($tok, '_bin') ? 'utf8mb4_bin' : 'utf8mb4_general_ci';
            } else {
                return [$stmt, 0, $tok];
            }
        }
        if (! $map) {
            return [$stmt, 0, ''];
        }
        $count = 0;
        $new = $stmt;
        foreach ($map as $from => $to) {
            $new = preg_replace_callback('/' . preg_quote($from, '/') . '/i', static function () use (&$count, $to): string {
                $count++;
                return $to;
            }, $new) ?? $new;
        }
        return [$new, $count, ''];
    }

    // ---------------------------------------------------------------- 渲染

    private static function outputAdmin(\Core\View $view, array $data, string $title): void
    {
        $me = $data['me'] ?? null;
        $data['_title'] = $title;
        try {
            $html = $view->render('admin/restore', $data);
            $full = $view->render('admin_layout', [
                '_content' => $html,
                '_title' => $title,
                '_me' => $me,
                '_flash' => null,
                '_flashType' => 'ok',
            ]);
            echo $full;
        } catch (\Throwable $e) {
            // 数据库不可用（恢复途中 / 半导入）时后台布局读不到设置：退到自带最小外壳
            try {
                $html = $view->render('admin/restore', $data + ['_bare' => true]);
            } catch (\Throwable $e2) {
                echo '<pre>' . htmlspecialchars('恢复页渲染失败：' . $e2->getMessage(), ENT_QUOTES, 'UTF-8') . '</pre>';
                return;
            }
            echo self::bareShell($title, $html);
        }
    }

    private static function bareShell(string $title, string $html): string
    {
        $css = Util::e(Util::asset('assets/app.css'));
        $adminCss = Util::e(Util::asset('assets/admin.css'));
        $js = Util::e(Util::asset('assets/app.js'));
        $t = Util::e($title);
        return <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{$t} · 管理后台</title>
<link rel="stylesheet" href="{$css}">
<link rel="stylesheet" href="{$adminCss}">
</head>
<body class="admin-body">
<div class="main-body" style="max-width:1080px;margin:0 auto;padding:18px 14px">
{$html}
</div>
<div id="flash-data" hidden data-flash="" data-type="ok"></div>
<script src="{$js}"></script>
</body>
</html>
HTML;
    }

    private static function csrfFieldHtml(): string
    {
        return session_status() === PHP_SESSION_ACTIVE ? Util::csrfField() : '';
    }

    /** 渲染预检报告（含确认表单） */
    private static function renderReport(array $state, ?array $me, bool $isFounder, bool $tokenOk, ?string $confirmError): void
    {
        $view = new \Core\View();
        $data = [
            'mode' => 'report',
            'state' => $state,
            'report' => $state['report'] ?? ['summary' => [], 'blocks' => [], 'warnings' => [], 'can_start' => false],
            'confirmError' => $confirmError,
            'me' => $me,
            'isFounder' => $isFounder,
            'tokenOk' => $tokenOk,
            'csrfHtml' => self::csrfFieldHtml(),
        ];
        self::outputAdmin($view, $data, '检查备份包');
    }

    /** 渲染执行进度页 */
    private static function renderRun(array $state, ?array $me, bool $isFounder, bool $tokenOk): void
    {
        $view = new \Core\View();
        $data = [
            'mode' => 'run',
            'state' => $state,
            'me' => $me,
            'isFounder' => $isFounder,
            'tokenOk' => $tokenOk,
            'csrfHtml' => self::csrfFieldHtml(),
            'view' => self::viewOfState($state),
            'locked' => self::locked(),
        ];
        self::outputAdmin($view, $data, '恢复执行中');
    }

    /** 渲染结果页（成功 / 已回滚 / 回滚失败 / 未开始失败） */
    private static function renderResult(array $state, ?array $me, bool $isFounder, bool $tokenOk): void
    {
        $view = new \Core\View();
        $data = [
            'mode' => 'result',
            'state' => $state,
            'me' => $me,
            'isFounder' => $isFounder,
            'tokenOk' => $tokenOk,
            'csrfHtml' => self::csrfFieldHtml(),
        ];
        $title = match ((string) $state['status']) {
            'done' => '恢复完成',
            'rolled_back' => '恢复失败，已自动回滚',
            'rollback_failed' => '恢复与回滚均失败',
            'probe_failed' => '数据库账号权限不足',
            default => '恢复未开始或已中止',
        };
        self::outputAdmin($view, $data, $title);
    }

    /** 简单消息页（错误 / 无法预检 / 无权限等） */
    private static function renderMessage(?array $me, string $title, string $message, string $type = 'err', ?array $state = null): void
    {
        $view = new \Core\View();
        $data = [
            'mode' => 'message',
            'state' => $state,
            'me' => $me,
            'isFounder' => $me !== null && Perm::can($me, 'system.restore'),
            'title' => $title,
            'message' => $message,
            'type' => $type,
            'csrfHtml' => self::csrfFieldHtml(),
        ];
        self::outputAdmin($view, $data, $title);
    }

    // ---------------------------------------------------------------- 小工具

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
