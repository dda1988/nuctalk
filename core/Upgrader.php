<?php

declare(strict_types=1);

namespace Core;

use App\Backup;
use App\User;
use App\Update;

if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 程序升级：后台上传升级包（增量包 / 整包）→ 校验 → 预览 → 确认 → 备份 → 替换 → 迁移 → 失败回滚。
 *
 * 只做「站长在后台上传升级包」这一条路：不联网下载、不静默安装。
 * 状态与快照都在 data/upgrade/ 下；替换前先把要动的文件做快照，
 * 中途超时 / 进程被杀也能在下次请求时按快照自动回滚到升级前。
 */
final class Upgrader
{
    /** 确认词：与恢复备份的「恢复」两个字同一套路 */
    public const CONFIRM_WORD = '升级';

    /** 增量包格式：带 from_md5 的 v2 才允许自动升级（能核对本地文件是否被人改过） */
    public const FORMAT = 'nuctalk-upgrade-2';

    private const SID_PATTERN = '/^up_\d{8}_\d{6}_[0-9a-f]{6}$/';
    private const MAX_PKG_BYTES = 67108864;   // 64 MB
    private const MAX_ENTRIES = 4000;
    private const MAX_UNPACKED = 268435456;   // 256 MB
    private const KEEP_HISTORY = 10;
    private const CRASH_GRACE = 45;           // 锁超过这么多秒视为中断，自动回滚文件
    /** 增量包里允许出现、但不属于 payload 的元数据条目 */
    private const META = ['MANIFEST.json', 'FILES.md5', 'DELETE-FILES.txt', 'UPGRADE.txt'];

    // ---------------------------------------------------------------- 目录与锁

    public static function rootDir(): string
    {
        $dir = NUCTALK_DATA . '/upgrade';
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir;
    }

    public static function lockFile(): string
    {
        return NUCTALK_DATA . '/upgrade.lock';
    }

    public static function locked(): bool
    {
        return is_file(self::lockFile());
    }

    public static function lockInfo(): array
    {
        $raw = @file_get_contents(self::lockFile());
        $d = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($d) ? $d : [];
    }

    private static function writeLock(array $info): void
    {
        @file_put_contents(self::lockFile(), (string) json_encode($info, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    private static function removeLock(): void
    {
        if (is_file(self::lockFile())) {
            @unlink(self::lockFile());
        }
    }

    private static function statePath(string $sid): string
    {
        return self::rootDir() . '/' . $sid . '.json';
    }

    private static function workDir(string $sid): string
    {
        return self::rootDir() . '/' . $sid;
    }

    public static function validSid(string $sid): bool
    {
        return (bool) preg_match(self::SID_PATTERN, $sid);
    }

    // ---------------------------------------------------------------- 小工具

    /** 规范化 zip 内相对路径；非法（绝对路径 / .. / 盘符 / 空）返回空串 */
    public static function safeRelPath(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        while (str_starts_with($name, './')) {
            $name = substr($name, 2);
        }
        $name = rtrim($name, '/');
        if ($name === '' || str_contains($name, "\0")) {
            return '';
        }
        if ($name[0] === '/' || preg_match('#^[A-Za-z]:#', $name)) {
            return '';
        }
        foreach (explode('/', $name) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return '';
            }
        }
        return $name;
    }

    /** data/ 与 config.php 属于站点运行期数据 / 环境配置，升级包永远不许碰 */
    private static function isProtected(string $rel): bool
    {
        return $rel === 'data' || str_starts_with($rel, 'data/') || $rel === 'config.php';
    }

    private static function fail(string $msg): array
    {
        return ['ok' => false, 'error' => $msg];
    }

    private static function extOf(string $path): string
    {
        return strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
    }

    private static function saveState(array $state): void
    {
        $path = self::statePath((string) $state['sid']);
        $tmp = $path . '.tmp';
        $json = (string) json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (@file_put_contents($tmp, $json, LOCK_EX) !== false) {
            if (! @rename($tmp, $path)) {
                @unlink($tmp);
                @file_put_contents($path, $json, LOCK_EX);
            }
        }
    }

    /** 读取升级任务状态；不存在或损坏返回 null */
    public static function find(string $sid): ?array
    {
        if (! self::validSid($sid)) {
            return null;
        }
        $path = self::statePath($sid);
        if (! is_file($path)) {
            return null;
        }
        $d = json_decode((string) @file_get_contents($path), true);
        return is_array($d) ? $d : null;
    }

    /** 当前数据库结构版本（读不到返回空串） */
    public static function schemaNow(): string
    {
        try {
            return (string) (DB::scalar('SELECT version FROM schema_versions ORDER BY id DESC LIMIT 1') ?? '');
        } catch (\Throwable $e) {
            return '';
        }
    }

    private static function rmTree(string $dir): void
    {
        if (! is_dir($dir)) {
            if (is_file($dir)) {
                @unlink($dir);
            }
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $p = $dir . '/' . $item;
            if (is_dir($p) && ! is_link($p)) {
                self::rmTree($p);
            } else {
                @unlink($p);
            }
        }
        @rmdir($dir);
    }

    private static function copyFile(string $from, string $to): bool
    {
        $dir = dirname($to);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return false;
        }
        return @copy($from, $to);
    }

    /**
     * 用 $from 的内容覆盖已存在文件 $to：先 copy；失败再原地写。
     * Windows 上当前请求正在执行的脚本（index.php）不允许被 rename / copy 覆盖，
     * 但允许原地写入，回滚时靠这条兜底。
     */
    private static function overwriteFile(string $from, string $to): bool
    {
        if (@copy($from, $to)) {
            return true;
        }
        $data = @file_get_contents($from);
        if ($data === false) {
            return false;
        }
        return @file_put_contents($to, $data) === strlen($data);
    }

    // ---------------------------------------------------------------- 上传与校验

    private static function uploadErrorText(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => '升级包超过了服务器允许的上传大小（upload_max_filesize / post_max_size）',
            UPLOAD_ERR_PARTIAL => '升级包只上传了一部分，请重试',
            UPLOAD_ERR_NO_FILE => '没有选择升级包文件',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => '服务器临时目录不可写，无法接收上传',
            default => '上传失败（错误码 ' . $code . '）',
        };
    }

    /**
     * 接收上传的升级包并解析（不会改动任何程序文件）。
     *
     * @param array $file $_FILES['pkg'] 风格的条目
     * @param array $me   当前登录用户
     * @return array{ok:bool,sid?:string,error?:string}
     */
    public static function stageFromUpload(array $file, array $me): array
    {
        if (self::locked()) {
            return self::fail('当前有一个升级任务正在进行中，请等待它结束或先处理恢复。');
        }
        if (! isset($file['error']) || is_array($file['error'])) {
            return self::fail('没有收到升级包文件');
        }
        $code = (int) $file['error'];
        if ($code !== UPLOAD_ERR_OK) {
            return self::fail(self::uploadErrorText($code));
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        $size = (int) ($file['size'] ?? 0);
        if ($tmp === '' || ! is_uploaded_file($tmp)) {
            return self::fail('上传文件无效');
        }
        if ($size <= 0) {
            return self::fail('升级包是空文件');
        }
        if ($size > self::MAX_PKG_BYTES) {
            return self::fail('升级包超过 64 MB 上限');
        }
        if (! class_exists(\ZipArchive::class)) {
            return self::fail('服务器 PHP 缺少 ZipArchive 扩展，无法解析升级包');
        }

        @set_time_limit(0);
        self::sweep();

        $sid = 'up_' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(3));
        $dir = self::workDir($sid);
        if (! @mkdir($dir, 0700, true)) {
            return self::fail('无法创建升级暂存目录（data/upgrade 不可写）');
        }
        $pkg = $dir . '/pkg.zip';
        if (! @move_uploaded_file($tmp, $pkg)) {
            self::rmTree($dir);
            return self::fail('无法保存上传的升级包');
        }

        try {
            $state = self::inspect($pkg, $sid, $me, $size);
        } catch (\Throwable $e) {
            self::rmTree($dir);
            return self::fail($e->getMessage());
        }
        self::saveState($state);
        return ['ok' => true, 'sid' => $sid];
    }

    /**
     * 解析升级包并生成预览用状态（只读包，不改站点文件）。
     * 失败抛 RuntimeException。
     */
    private static function inspect(string $pkg, string $sid, array $me, int $pkgBytes): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($pkg) !== true) {
            throw new \RuntimeException('不是有效的 zip 升级包');
        }
        try {
            $idx = [];
            $total = 0;
            $count = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $st = $zip->statIndex($i);
                if (! is_array($st)) {
                    throw new \RuntimeException('升级包目录损坏');
                }
                $raw = (string) ($st['name'] ?? '');
                if ($raw === '') {
                    continue;
                }
                $isDir = str_ends_with(str_replace('\\', '/', $raw), '/');
                $rel = self::safeRelPath($raw);
                if ($rel === '') {
                    if ($isDir) {
                        continue;
                    }
                    throw new \RuntimeException('升级包内含非法路径：' . $raw);
                }
                if ($isDir) {
                    continue;
                }
                if (++$count > self::MAX_ENTRIES) {
                    throw new \RuntimeException('升级包文件数超过上限（' . self::MAX_ENTRIES . '）');
                }
                $total += (int) ($st['size'] ?? 0);
                if ($total > self::MAX_UNPACKED) {
                    throw new \RuntimeException('升级包解压后超过 256 MB 上限');
                }
                if (isset($idx[$rel])) {
                    throw new \RuntimeException('升级包内有重复条目：' . $rel);
                }
                $idx[$rel] = $i;
            }
            if ($idx === []) {
                throw new \RuntimeException('升级包是空的');
            }

            $current = defined('NUCTALK_VERSION') ? NUCTALK_VERSION : '0.0.0';
            $isIncremental = isset($idx['MANIFEST.json']);

            if ($isIncremental) {
                $state = self::inspectIncremental($zip, $idx, $sid, $me, $current, $pkgBytes);
            } else {
                $state = self::inspectFull($zip, $idx, $sid, $me, $current, $pkgBytes);
            }
            // 预览阶段先做「目标目录可写性 + 磁盘空间」预检（2027-01-01 修订）：
            // 站点若是用面板 root 身份手动解压安装的，前台能读能跑，但 PHP 进程写不进 app/ 等目录，
            // 以前要等点了「确认升级」跑到一半才失败回滚；现在预览时直接列为冲突并给出修复命令。
            $state['conflicts'] = array_merge(
                (array) ($state['conflicts'] ?? []),
                self::writeBlockers($state)
            );
            return $state;
        } finally {
            $zip->close();
        }
    }

    /** 当前 PHP 进程的运行用户名（只用于在提示里告诉站长该把属主改成谁） */
    private static function phpUser(): string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $u = @posix_getpwuid(posix_geteuid());
            if (is_array($u) && ! empty($u['name'])) {
                return (string) $u['name'];
            }
        }
        $env = getenv('USER') ?: getenv('USERNAME');
        return is_string($env) && $env !== '' ? $env : 'www';
    }

    /**
     * 升级前预检：目标目录是否可写、磁盘空间是否够。
     *
     * 返回阻断项数组（空数组 = 可以升级）。由 inspect() 并入 conflicts，
     * 预览页会直接列出来并禁用「确认开始升级」按钮，避免升级跑到一半才失败。
     * 典型场景：站点用面板 root 身份手动解压安装，程序目录属主是 root，PHP 进程（www）写不进去。
     */
    private static function writeBlockers(array $state): array
    {
        $root = NUCTALK_ROOT;
        $rels = [];
        $needBytes = 0;
        foreach ((array) ($state['files'] ?? []) as $f) {
            $p = (string) ($f['path'] ?? '');
            if ($p !== '') {
                $rels[] = $p;
                $needBytes += (int) ($f['bytes'] ?? 0);
            }
        }
        foreach ((array) ($state['deletes'] ?? []) as $d) {
            if ((string) $d !== '') {
                $rels[] = (string) $d;
            }
        }

        // 1) 目录可写性：对每个目标路径，找到最近一个已存在的上级目录，看它是否可写
        $badDirs = [];
        foreach ($rels as $rel) {
            $dir = dirname($rel);
            while (true) {
                $abs = $root . (($dir === '.' || $dir === '') ? '' : '/' . $dir);
                if (is_dir($abs)) {
                    if (! is_writable($abs)) {
                        $badDirs[($dir === '.' || $dir === '') ? '/' : rtrim($dir, '/') . '/'] = true;
                    }
                    break;
                }
                if ($dir === '.' || $dir === '') {
                    break;
                }
                $dir = dirname($dir);
            }
        }

        $out = [];
        if ($badDirs !== []) {
            $user = self::phpUser();
            $list = array_keys($badDirs);
            $more = count($list) > 6 ? ' 等共 ' . count($list) . ' 个目录' : '';
            $out[] = '目标目录不可写：' . implode('、', array_slice($list, 0, 6)) . $more
                . '。当前 PHP 进程用户「' . $user . '」没有写权限，常见原因是站点用面板 root 身份手动解压或拷贝，'
                . '程序目录属主是 root。不改权限，升级会在替换文件时失败。';
            $out[] = '修复命令（SSH，把 /站点目录 换成实际路径）：chown -R ' . $user . ':' . $user . ' /站点目录 && '
                . 'find /站点目录 -type d -exec chmod 755 {} + && '
                . 'find /站点目录 -type f -exec chmod 644 {} + 。'
                . '宝塔面板：文件 → 站点目录 → 权限 → 所有者选 ' . $user . '、权限 755，勾选「应用到子目录」保存。'
                . '改完刷新本页重新上传升级包即可，不用重装。';
        }

        // 2) 磁盘空间：升级要先做快照（旧文件一份）+ 包暂存在 data/upgrade 下，按 2 倍文件体积 + 4 MB 余量估算
        $free = @disk_free_space($root);
        if (is_float($free) || is_int($free)) {
            $need = $needBytes * 2 + 4 * 1024 * 1024;
            if ($free < $need) {
                $out[] = '磁盘剩余空间不足：本次升级约需临时空间 ' . round($need / 1048576, 1) . ' MB，当前仅剩 '
                    . round(((float) $free) / 1048576, 1) . ' MB，请先清理磁盘再升级。';
            }
        }
        return $out;
    }

    /** 读 zip 内文字（去掉 UTF-8 BOM） */
    private static function zipText(\ZipArchive $zip, array $idx, string $rel): string
    {
        if (! isset($idx[$rel])) {
            return '';
        }
        $raw = $zip->getFromIndex($idx[$rel]);
        if (! is_string($raw)) {
            return '';
        }
        return ltrim($raw, "\xEF\xBB\xBF");
    }

    private static function inspectIncremental(\ZipArchive $zip, array $idx, string $sid, array $me, string $current, int $pkgBytes): array
    {
        $manifest = json_decode(self::zipText($zip, $idx, 'MANIFEST.json'), true);
        if (! is_array($manifest)) {
            throw new \RuntimeException('MANIFEST.json 无法解析');
        }
        $format = (string) ($manifest['format'] ?? '');
        if ($format !== self::FORMAT) {
            throw new \RuntimeException(
                '这是旧格式增量包（' . ($format !== '' ? $format : '未知格式') . '），缺少本地文件校验值 from_md5，无法自动升级。请下载新版增量包，或改用整包升级。'
            );
        }
        $from = trim((string) ($manifest['from_version'] ?? ''));
        $to = trim((string) ($manifest['to_version'] ?? ''));
        if ($from === '' || $to === '') {
            throw new \RuntimeException('MANIFEST.json 缺少版本号');
        }
        if ($from !== $current) {
            throw new \RuntimeException("版本不匹配：这个增量包适用于 {$from} → {$to}，当前站点是 {$current}。请改用对应版本的增量包或整包。");
        }
        if (Update::compare($to, $current) < 0) {
            throw new \RuntimeException("这个增量包会降级（{$current} → {$to}），不允许");
        }

        $manifestPaths = [];
        $files = [];
        $conflicts = [];
        foreach ((array) ($manifest['files'] ?? []) as $row) {
            if (! is_array($row)) {
                throw new \RuntimeException('MANIFEST.json 文件清单格式错误');
            }
            $p = self::safeRelPath((string) ($row['path'] ?? ''));
            if ($p === '' || self::isProtected($p)) {
                throw new \RuntimeException('清单包含非法或受保护路径：' . (string) ($row['path'] ?? ''));
            }
            $action = (string) ($row['action'] ?? 'modify');
            if (! in_array($action, ['add', 'modify'], true)) {
                throw new \RuntimeException('清单里的动作不支持：' . $action);
            }
            $sha = strtolower((string) ($row['sha256'] ?? ''));
            $fmd5 = strtolower((string) ($row['from_md5'] ?? ''));
            if ($sha === '' || ! isset($idx[$p])) {
                throw new \RuntimeException('增量包清单里的文件在包内不存在：' . $p);
            }
            $data = $zip->getFromIndex($idx[$p]);
            if (! is_string($data) || hash('sha256', $data) !== $sha) {
                throw new \RuntimeException('包内文件与清单校验不符：' . $p);
            }
            if ($action === 'modify' && $fmd5 === '') {
                throw new \RuntimeException('清单缺少 from_md5（旧格式），无法校验：' . $p);
            }
            $target = NUCTALK_ROOT . '/' . $p;
            $conflict = '';
            if ($action === 'modify') {
                if (! is_file($target)) {
                    $conflict = '本地文件不存在（应为升级前的旧版文件）';
                } elseif (md5_file($target) !== $fmd5) {
                    $conflict = '本地文件与升级前版本不一致（可能被改过或被其它升级动过）';
                }
            } elseif (file_exists($target)) {
                $conflict = '本地已存在同名文件（新增文件被占用）';
            }
            if ($conflict !== '') {
                $conflicts[] = $p . '：' . $conflict;
            }
            $manifestPaths[$p] = true;
            $files[] = [
                'path' => $p,
                'action' => $action,
                'sha256' => $sha,
                'bytes' => (int) ($row['bytes'] ?? strlen($data)),
                'from_md5' => $fmd5,
            ];
        }
        if ($files === []) {
            throw new \RuntimeException('增量包清单里没有任何文件');
        }
        // 包内多出来的条目：只允许清单内文件与元数据
        foreach (array_keys($idx) as $rel) {
            if (! isset($manifestPaths[$rel]) && ! in_array($rel, self::META, true)) {
                throw new \RuntimeException('增量包内有清单外的文件：' . $rel);
            }
        }

        // 用包内 core/bootstrap.php 核对版本号，防止清单与文件对不上
        if (isset($idx['core/bootstrap.php'])) {
            $boot = $zip->getFromIndex($idx['core/bootstrap.php']);
            if (is_string($boot) && preg_match("/define\('NUCTALK_VERSION',\s*'([^']+)'\)/", $boot, $m) && $m[1] !== $to) {
                throw new \RuntimeException('包内程序版本（' . $m[1] . '）与清单标注的 ' . $to . ' 不一致');
            }
        }

        $deletes = [];
        foreach ((array) ($manifest['delete_files'] ?? []) as $d) {
            $p = self::safeRelPath((string) $d);
            if ($p === '' || self::isProtected($p)) {
                throw new \RuntimeException('删除清单包含非法或受保护路径：' . (string) $d);
            }
            if (is_file(NUCTALK_ROOT . '/' . $p)) {
                $deletes[] = $p;
            }
        }

        $schemaFrom = (string) ($manifest['from_schema'] ?? '');
        $schemaTo = (string) ($manifest['to_schema'] ?? $schemaFrom);
        $schemaNow = self::schemaNow();
        $warnings = [];
        if ($schemaNow !== '' && $schemaFrom !== '' && $schemaNow !== $schemaFrom) {
            $conflicts[] = '数据库结构版本不符：站点当前 ' . $schemaNow . '，升级包要求起点 ' . $schemaFrom;
        }
        if ($schemaTo !== '' && $schemaFrom !== '' && Update::compare($schemaTo, $schemaFrom) > 0) {
            $warnings[] = '本版含数据库结构变更（' . $schemaFrom . ' → ' . $schemaTo . '），升级完成后会自动执行迁移；迁移失败会自动回滚程序文件。';
        }

        return self::buildState($sid, $me, 'incremental', $current, $to, $schemaFrom, $schemaTo, $pkgBytes, $files, $deletes, $warnings, $conflicts, 0);
    }

    private static function inspectFull(\ZipArchive $zip, array $idx, string $sid, array $me, string $current, int $pkgBytes): array
    {
        foreach (['index.php', 'core/bootstrap.php', 'core/Migrator.php', 'app/Update.php'] as $req) {
            if (! isset($idx[$req])) {
                throw new \RuntimeException('不是可识别的升级包：既没有 MANIFEST.json，也缺少 ' . $req . '（不是完整的整包？）');
            }
        }
        $boot = $zip->getFromIndex($idx['core/bootstrap.php']);
        if (! is_string($boot) || ! preg_match("/define\('NUCTALK_VERSION',\s*'([^']+)'\)/", $boot, $m)) {
            throw new \RuntimeException('整包里读不到程序版本号（core/bootstrap.php）');
        }
        $to = trim($m[1]);
        if (Update::compare($to, $current) < 0) {
            throw new \RuntimeException("整包版本 {$to} 低于当前站点 {$current}，不允许降级");
        }

        $schemaTo = '';
        $mig = $zip->getFromIndex($idx['core/Migrator.php']);
        if (is_string($mig) && preg_match("/const\s+VERSION\s*=\s*'([^']+)'/", $mig, $mm)) {
            $schemaTo = $mm[1];
        }

        $files = [];
        $skippedData = 0;
        $overWriteBuiltin = 0;
        foreach (array_keys($idx) as $rel) {
            if (self::isProtected($rel)) {
                $skippedData++;
                continue;
            }
            $data = $zip->getFromIndex($idx[$rel]);
            if (! is_string($data)) {
                throw new \RuntimeException('读取包内文件失败：' . $rel);
            }
            $target = NUCTALK_ROOT . '/' . $rel;
            $action = is_file($target) ? 'modify' : 'add';
            if (str_starts_with($rel, 'themes/') || str_starts_with($rel, 'plugins/')) {
                $overWriteBuiltin++;
            }
            $files[] = [
                'path' => $rel,
                'action' => $action,
                'sha256' => hash('sha256', $data),
                'bytes' => strlen($data),
                'from_md5' => '',
            ];
        }
        if ($files === []) {
            throw new \RuntimeException('整包里没有可写入的文件');
        }

        $warnings = [];
        $conflicts = [];
        if (Update::compare($to, $current) === 0) {
            $warnings[] = '整包版本与当前站点相同（' . $to . '），这是同版本重装：会以包内文件为准覆盖现有程序文件。';
        }
        $warnings[] = '整包会覆盖全部程序文件（含内置主题与插件，共 ' . $overWriteBuiltin . ' 个文件）；用户自行安装的主题（如 themes/ 下的独立主题包）不在整包内，不会被覆盖。';
        if ($skippedData > 0) {
            $warnings[] = '整包里含 data/ 占位文件 ' . $skippedData . ' 个，已自动跳过，不会触碰 data/ 运行期数据。';
        }
        $schemaFrom = self::schemaNow();
        if ($schemaTo !== '' && $schemaFrom !== '' && Update::compare($schemaTo, $schemaFrom) > 0) {
            $warnings[] = '本版含数据库结构变更（' . $schemaFrom . ' → ' . $schemaTo . '），升级完成后会自动执行迁移；迁移失败会自动回滚程序文件。';
        }

        return self::buildState($sid, $me, 'full', $current, $to, $schemaFrom, $schemaTo, $pkgBytes, $files, [], $warnings, $conflicts, $skippedData);
    }

    private static function buildState(
        string $sid, array $me, string $mode, string $from, string $to,
        string $schemaFrom, string $schemaTo, int $pkgBytes,
        array $files, array $deletes, array $warnings, array $conflicts, int $skippedData
    ): array {
        $adds = 0;
        $mods = 0;
        foreach ($files as $f) {
            if ($f['action'] === 'add') {
                $adds++;
            } else {
                $mods++;
            }
        }
        return [
            'sid' => $sid,
            'op' => 'upgrade',
            'mode' => $mode,
            'status' => 'staged',
            'created_at' => gmdate('c'),
            'user_id' => (int) ($me['id'] ?? 0),
            'user_name' => (string) ($me['username'] ?? ''),
            'from_version' => $from,
            'to_version' => $to,
            'schema_from' => $schemaFrom,
            'schema_to' => $schemaTo,
            'pkg_bytes' => $pkgBytes,
            'file_count' => count($files),
            'add_count' => $adds,
            'modify_count' => $mods,
            'bytes_total' => array_sum(array_column($files, 'bytes')),
            'files' => $files,
            'deletes' => $deletes,
            'warnings' => $warnings,
            'conflicts' => $conflicts,
            'skipped_data' => $skippedData,
            'applied' => [],
            'backup_id' => '',
            'error' => '',
            'log' => [['t' => gmdate('c'), 'msg' => '升级包解析完成，等待确认']],
        ];
    }

    // ---------------------------------------------------------------- 取消与清理

    public static function cancel(string $sid): bool
    {
        $state = self::find($sid);
        if (! $state || ($state['status'] ?? '') !== 'staged') {
            return false;
        }
        self::rmTree(self::workDir($sid));
        @unlink(self::statePath($sid));
        return true;
    }

    /** 清理 24 小时以前残留的暂存任务（未确认的 / 终态任务的包与快照） */
    public static function sweep(): void
    {
        $dir = self::rootDir();
        foreach (glob($dir . '/*.json') ?: [] as $f) {
            $sid = basename($f, '.json');
            if (! self::validSid($sid)) {
                continue;
            }
            $age = time() - (int) @filemtime($f);
            $state = self::find($sid);
            $status = (string) ($state['status'] ?? '');
            $work = self::workDir($sid);
            if (in_array($status, ['staged', 'failed', 'rolled_back'], true) && $age > 86400) {
                self::rmTree($work);
                @unlink($f);
            } elseif ($status === 'done' && is_dir($work)) {
                // 已完成的任务：只保留状态文件，删掉包与快照占的空间
                self::rmTree($work);
            }
        }
    }

    private static function cleanupWork(string $sid): void
    {
        self::rmTree(self::workDir($sid));
    }

    // ---------------------------------------------------------------- 执行

    private static function failExec(array $state, string $msg): array
    {
        return ['ok' => false, 'error' => $msg, 'state' => $state];
    }

    /**
     * 确认并执行：密码 + 确认词 + 勾选 → 备份 → 快照 → 替换 → 交给下一次请求迁移。
     *
     * @return array{ok:bool,error?:string,redirect?:string,state?:array}
     */
    public static function execute(string $sid, array $me, string $password, string $word, bool $agree): array
    {
        $state = self::find($sid);
        if (! $state) {
            return ['ok' => false, 'error' => '找不到这个升级任务'];
        }
        if (($state['status'] ?? '') !== 'staged') {
            return self::failExec($state, '这个升级任务已经执行、正在执行或已取消，请重新上传。');
        }
        if (self::locked()) {
            return self::failExec($state, '另一个升级或恢复任务正在进行中，请先等待它结束。');
        }
        if (! $agree) {
            return self::failExec($state, '请先勾选「我已了解风险，并确认升级前会自动生成备份」。');
        }
        if ($word !== self::CONFIRM_WORD) {
            return self::failExec($state, '确认词不正确：请输入「' . self::CONFIRM_WORD . '」两个字。');
        }
        if ($password === '' || ! Auth::verify($password, (string) ($me['password'] ?? ''))) {
            return self::failExec($state, '当前登录账号的密码不正确。');
        }
        if (! class_exists(\ZipArchive::class)) {
            return self::failExec($state, '服务器 PHP 缺少 ZipArchive 扩展。');
        }
        $pkg = self::workDir($sid) . '/pkg.zip';
        if (! is_file($pkg)) {
            return self::failExec($state, '升级包文件丢失，请重新上传。');
        }
        $zip = new \ZipArchive();
        if ($zip->open($pkg) !== true) {
            return self::failExec($state, '无法打开升级包');
        }

        try {
            // 执行前再核对一次（预览之后本地文件可能又变了）
            $reconflicts = self::recheck($state, $zip);
            if ($reconflicts !== []) {
                return self::failExec($state, '预览之后站点文件又发生了变化，升级已中止：' . implode('；', array_slice($reconflicts, 0, 5)));
            }

            @set_time_limit(0);
            @ignore_user_abort(true);

            self::writeLock(['sid' => $sid, 'at' => time()]);
            $state['status'] = 'running';
            $state['started_at'] = gmdate('c');
            $state['applied'] = [];
            $state['log'][] = ['t' => gmdate('c'), 'msg' => '开始升级：生成升级前备份'];
            self::saveState($state);

            // 1) 升级前自动备份（数据库 + 结构信息；附件文件不动，附件不随升级受影响）
            try {
                $bk = Backup::create(['purpose' => 'pre_upgrade', 'include_attachments' => false]);
                $state['backup_id'] = (string) ($bk['id'] ?? '');
                $state['log'][] = ['t' => gmdate('c'), 'msg' => '已生成升级前备份：' . $state['backup_id']];
                self::saveState($state);
            } catch (\Throwable $e) {
                self::removeLock();
                $state['status'] = 'failed';
                $state['error'] = '生成升级前备份失败，未改动任何文件：' . $e->getMessage();
                $state['finished_at'] = gmdate('c');
                self::saveState($state);
                return ['ok' => false, 'error' => $state['error'], 'state' => $state];
            }

            // 2) 快照 + 替换文件
            try {
                self::applyFiles($state, $zip);
            } catch (\Throwable $e) {
                self::rollbackFiles($state);
                self::removeLock();
                $state['status'] = 'failed';
                // 一个文件都没替换成功时，明确告诉站长「未改动任何文件」，否则「回滚」二字很吓人
                $untouched = empty($state['applied']);
                $state['error'] = ($untouched
                        ? '替换文件失败，未改动任何文件（站点仍是升级前状态）：'
                        : '替换文件失败，已自动回滚到升级前：') . $e->getMessage();
                $state['finished_at'] = gmdate('c');
                $state['log'][] = ['t' => gmdate('c'), 'msg' => $state['error']];
                self::saveState($state);
                return ['ok' => false, 'error' => $state['error'], 'state' => $state];
            }

            // 3) 交给下一次请求（新代码已生效）完成数据库迁移
            $state['status'] = 'migrating';
            $state['migrating_at'] = time();
            $state['log'][] = ['t' => gmdate('c'), 'msg' => '程序文件已替换，等待执行数据库迁移'];
            self::saveState($state);
            self::writeLock(['sid' => $sid, 'at' => time()]);

            return [
                'ok' => true,
                'redirect' => 'index.php?r=admin.update&up_step=migrate&sid=' . $sid,
                'state' => $state,
            ];
        } finally {
            $zip->close();
        }
    }

    /** 执行前核对：增量包逐文件对本地 md5 / add 是否被占；并核对包内校验值 */
    private static function recheck(array $state, \ZipArchive $zip): array
    {
        if (($state['mode'] ?? '') !== 'incremental') {
            return [];
        }
        $idx = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $st = $zip->statIndex($i);
            $rel = self::safeRelPath((string) ($st['name'] ?? ''));
            if ($rel !== '') {
                $idx[$rel] = $i;
            }
        }
        $out = [];
        foreach ($state['files'] as $f) {
            $p = (string) $f['path'];
            $target = NUCTALK_ROOT . '/' . $p;
            $i = $idx[$p] ?? -1;
            $data = $i >= 0 ? $zip->getFromIndex($i) : false;
            if (! is_string($data) || hash('sha256', $data) !== (string) $f['sha256']) {
                $out[] = $p . '：包内文件校验失败';
                continue;
            }
            if ($f['action'] === 'modify') {
                if (! is_file($target) || md5_file($target) !== (string) $f['from_md5']) {
                    $out[] = $p . '：本地文件已变化';
                }
            } elseif (file_exists($target)) {
                $out[] = $p . '：目标文件已存在';
            }
        }
        foreach ($state['deletes'] as $p) {
            if (self::isProtected((string) $p)) {
                $out[] = $p . '：受保护路径';
            }
        }
        return $out;
    }

    private static function applyFiles(array &$state, \ZipArchive $zip): void
    {
        $dir = self::workDir($state['sid']);
        $rb = $dir . '/rollback/files';

        // 1) 快照：所有将被替换 / 删除的现有文件
        foreach ($state['files'] as $f) {
            $rel = (string) $f['path'];
            $target = NUCTALK_ROOT . '/' . $rel;
            if (is_file($target) && ! self::copyFile($target, $rb . '/' . $rel)) {
                throw new \RuntimeException('无法创建回滚快照：' . $rel);
            }
        }
        foreach ($state['deletes'] as $p) {
            $rel = (string) $p;
            $target = NUCTALK_ROOT . '/' . $rel;
            if (is_file($target) && ! self::copyFile($target, $rb . '/' . $rel)) {
                throw new \RuntimeException('无法创建回滚快照：' . $rel);
            }
        }

        $idx = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $st = $zip->statIndex($i);
            $rel = self::safeRelPath((string) ($st['name'] ?? ''));
            if ($rel !== '') {
                $idx[$rel] = $i;
            }
        }

        // 2) 逐文件替换：写临时文件 → 校验 → rename 覆盖
        foreach ($state['files'] as $f) {
            $rel = (string) $f['path'];
            if (self::isProtected($rel)) {
                throw new \RuntimeException('拒绝写入受保护路径：' . $rel);
            }
            $i = $idx[$rel] ?? -1;
            if ($i < 0) {
                throw new \RuntimeException('升级包里缺少文件：' . $rel);
            }
            $data = $zip->getFromIndex($i);
            if (! is_string($data) || hash('sha256', $data) !== (string) $f['sha256']) {
                throw new \RuntimeException('升级包文件校验失败：' . $rel);
            }
            $target = NUCTALK_ROOT . '/' . $rel;
            $parent = dirname($target);
            if (! is_dir($parent) && ! @mkdir($parent, 0775, true) && ! is_dir($parent)) {
                throw new \RuntimeException('无法创建目录：' . $rel);
            }
            $tmp = $target . '.up-' . bin2hex(random_bytes(4)) . '.tmp';
            $n = @file_put_contents($tmp, $data);
            if ($n === false || $n !== strlen($data)) {
                @unlink($tmp);
                throw new \RuntimeException(
                    '写入失败（目录不可写或磁盘不足）：' . $rel
                    . '。请把程序目录所有者改为站点运行用户（如 www）、目录 755 / 文件 644，并检查磁盘空间后重试'
                );
            }
            if (! @rename($tmp, $target)) {
                // Windows：当前请求正在执行的脚本（index.php）被系统锁住，rename 覆盖会「拒绝访问」；
                // 退回原地写入（仅这一种情况会走到这里，其余文件仍走原子 rename）。
                $n2 = @file_put_contents($target, $data);
                @unlink($tmp);
                if ($n2 === false || $n2 !== strlen($data)) {
                    throw new \RuntimeException('替换失败：' . $rel);
                }
            }
            $state['applied'][] = $rel;
            self::saveState($state);
        }

        // 3) 删除旧文件（快照已留，回滚能拿回来）
        foreach ($state['deletes'] as $p) {
            $rel = (string) $p;
            if (self::isProtected($rel)) {
                throw new \RuntimeException('拒绝删除受保护路径：' . $rel);
            }
            $target = NUCTALK_ROOT . '/' . $rel;
            if (is_file($target) && ! @unlink($target)) {
                throw new \RuntimeException('删除失败：' . $rel);
            }
        }

        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        $state['log'][] = ['t' => gmdate('c'), 'msg' => '已替换 ' . count($state['files']) . ' 个文件，删除 ' . count($state['deletes']) . ' 个文件'];
        self::saveState($state);
    }

    /** 从快照把文件系统恢复到升级前（只动被升级任务碰过的文件） */
    private static function rollbackFiles(array &$state): void
    {
        $sid = (string) $state['sid'];
        $rb = self::workDir($sid) . '/rollback/files';
        $applied = is_array($state['applied'] ?? null) ? $state['applied'] : [];

        foreach (array_reverse($applied) as $rel) {
            $rel = (string) $rel;
            if (self::isProtected($rel)) {
                continue;
            }
            $snap = $rb . '/' . $rel;
            $target = NUCTALK_ROOT . '/' . $rel;
            if (is_file($snap)) {
                self::overwriteFile($snap, $target);
            } elseif (is_file($target)) {
                @unlink($target);
            }
        }
        // 已删除的文件：快照里还在就放回去
        foreach ((array) ($state['deletes'] ?? []) as $p) {
            $rel = (string) $p;
            if (self::isProtected($rel)) {
                continue;
            }
            $snap = $rb . '/' . $rel;
            $target = NUCTALK_ROOT . '/' . $rel;
            if (is_file($snap) && ! is_file($target)) {
                self::copyFile($snap, $target);
            }
        }
        $state['applied'] = [];
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    // ---------------------------------------------------------------- 迁移与收尾

    /**
     * 第二步：程序文件已是新版，由下一次请求（本方法）执行数据库迁移并收尾。
     */
    public static function runMigration(string $sid, array $me): array
    {
        $state = self::find($sid);
        if (! $state) {
            self::removeLock();
            return ['ok' => false, 'error' => '找不到升级任务'];
        }
        $status = (string) ($state['status'] ?? '');
        if (in_array($status, ['done', 'rolled_back', 'failed', 'staged'], true)) {
            self::removeLock();
            return ['ok' => $status === 'done', 'state' => $state];
        }
        if ($status !== 'migrating') {
            return ['ok' => false, 'error' => '升级任务状态异常（' . $status . '）', 'state' => $state];
        }
        if ((int) ($state['user_id'] ?? 0) !== (int) ($me['id'] ?? 0)) {
            return ['ok' => false, 'error' => '只有发起这次升级的账号能完成迁移这一步。', 'state' => $state];
        }
        @set_time_limit(0);

        try {
            Migrator::run();
            $now = self::schemaNow();
            $need = Migrator::VERSION;
            if ($now !== '' && Update::compare($now, $need) < 0) {
                throw new \RuntimeException('数据库结构版本仍为 ' . $now . '，与程序要求的 ' . $need . ' 不一致');
            }
            $state['status'] = 'done';
            $state['done_at'] = gmdate('c');
            $state['log'][] = ['t' => gmdate('c'), 'msg' => '数据库迁移完成，升级成功'];
            self::saveState($state);
            self::removeLock();
            self::cleanupWork($sid);
            self::pushHistory($state, true);
            try {
                User::audit((int) $me['id'], 'upgrade.apply', 'system', 0);
            } catch (\Throwable $e) {
            }
            return ['ok' => true, 'state' => $state];
        } catch (\Throwable $e) {
            self::rollbackFiles($state);
            self::removeLock();
            $state['status'] = 'rolled_back';
            $state['error'] = '数据库迁移失败，程序文件已自动回滚到升级前：' . $e->getMessage();
            if (($state['backup_id'] ?? '') !== '') {
                $state['error'] .= '。若数据库结构已部分变更，请到 维护工具 → 恢复备份 选择升级前自动备份（' . $state['backup_id'] . '）恢复。';
            }
            $state['finished_at'] = gmdate('c');
            $state['log'][] = ['t' => gmdate('c'), 'msg' => $state['error']];
            self::saveState($state);
            self::pushHistory($state, false);
            return ['ok' => false, 'error' => $state['error'], 'state' => $state];
        }
    }

    private static function pushHistory(array $state, bool $ok): void
    {
        $file = self::rootDir() . '/history.json';
        $list = [];
        $raw = @file_get_contents($file);
        $d = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($d)) {
            $list = array_values(array_filter($d, 'is_array'));
        }
        array_unshift($list, [
            'sid' => (string) $state['sid'],
            'at' => gmdate('c'),
            'from_version' => (string) ($state['from_version'] ?? ''),
            'to_version' => (string) ($state['to_version'] ?? ''),
            'mode' => (string) ($state['mode'] ?? ''),
            'ok' => $ok,
            'by' => (string) ($state['user_name'] ?? ''),
            'backup_id' => (string) ($state['backup_id'] ?? ''),
            'error' => $ok ? '' : (string) ($state['error'] ?? ''),
        ]);
        $list = array_slice($list, 0, self::KEEP_HISTORY);
        @file_put_contents($file, (string) json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX);
    }

    /** 最近升级记录（新 → 旧） */
    public static function history(): array
    {
        $raw = @file_get_contents(self::rootDir() . '/history.json');
        $d = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($d) ? array_values(array_filter($d, 'is_array')) : [];
    }

    /** 最近一次升级前备份 id（页面上给「去恢复」的链接用） */
    public static function lastBackupId(): string
    {
        foreach (self::history() as $h) {
            if (! empty($h['backup_id'])) {
                return (string) $h['backup_id'];
            }
        }
        return '';
    }

    // ---------------------------------------------------------------- 崩溃恢复

    /**
     * 锁存在且超过宽限期，说明上一次执行被超时/进程终止打断：
     * 按快照把程序文件回滚到升级前，并释放锁。返回 true 表示已解除（请求可继续）。
     *
     * 由 index.php 在检测到升级锁时调用。
     */
    public static function recoverFromCrash(): bool
    {
        if (! self::locked()) {
            return true;
        }
        $info = self::lockInfo();
        $sid = (string) ($info['sid'] ?? '');
        $at = (int) ($info['at'] ?? 0);
        if ($at > 0 && time() - $at < self::CRASH_GRACE) {
            return false; // 刚上锁：可能正有请求在执行，先 503
        }
        if ($sid === '' || ! self::validSid($sid)) {
            self::removeLock();
            return true;
        }
        $state = self::find($sid);
        if ($state === null) {
            self::removeLock();
            return true;
        }
        $status = (string) ($state['status'] ?? '');
        if (in_array($status, ['running', 'migrating'], true)) {
            self::rollbackFiles($state);
            $state['status'] = 'rolled_back';
            $state['finished_at'] = gmdate('c');
            $state['error'] = '升级过程被中断（请求超时或进程终止），程序文件已自动回滚到升级前。';
            $state['log'][] = ['t' => gmdate('c'), 'msg' => $state['error']];
            self::saveState($state);
            self::pushHistory($state, false);
        }
        self::removeLock();
        return true;
    }
}
