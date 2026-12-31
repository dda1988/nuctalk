<?php

declare(strict_types=1);

namespace Core;

use App\User;
use App\Update;

if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 主题 / 插件包上传安装与删除。
 *
 * 与程序升级同一套信任边界：仅创始人权限（system.extensions）+ 当前密码确认，
 * 因为安装包写进 themes/ 或 plugins/ 的文件都是会被 PHP 执行的代码。
 *
 * 流程：上传 zip → 安全检查（条目 / 路径 / 大小）→ 找 manifest → 预览文件清单
 *       → 密码确认 → 写入 themes/<slug>/ 或 plugins/<slug>/（已有旧目录先备份，失败还原）。
 *
 * 兼容的包结构：
 *   theme.json 在 zip 根目录（需在清单里带英文 slug）
 *   <slug>/theme.json
 *   themes/<slug>/theme.json   ← 独立主题包（如 nuctalk-theme-blue3）
 *   插件同理：plugin.json / <slug>/plugin.json / plugins/<slug>/plugin.json
 */
final class ExtensionInstall
{
    public const KINDS = ['theme' => '主题', 'plugin' => '插件'];

    private const SID_PATTERN = '/^ex_\d{8}_\d{6}_[0-9a-f]{6}$/';
    private const MAX_PKG_BYTES = 33554432;   // 32 MB
    private const MAX_ENTRIES = 2000;
    private const MAX_UNPACKED = 67108864;    // 64 MB
    private const SLUG_PATTERN = '/^[A-Za-z0-9_\-]{1,40}$/';
    private const MAX_KEEP = 24 * 3600;       // 未确认的暂存任务保留 24 小时

    // ---------------------------------------------------------------- 目录

    private static function rootDir(): string
    {
        return Upgrader::rootDir();
    }

    private static function statePath(string $sid): string
    {
        return self::rootDir() . '/' . $sid . '.json';
    }

    private static function workDir(string $sid): string
    {
        return self::rootDir() . '/' . $sid;
    }

    public static function validKind(string $kind): bool
    {
        return isset(self::KINDS[$kind]);
    }

    public static function validSlug(string $slug): bool
    {
        return (bool) preg_match(self::SLUG_PATTERN, $slug);
    }

    private static function saveState(array $state): void
    {
        $path = self::statePath((string) $state['sid']);
        $json = (string) json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $tmp = $path . '.tmp';
        if (@file_put_contents($tmp, $json, LOCK_EX) !== false) {
            if (! @rename($tmp, $path)) {
                @unlink($tmp);
                @file_put_contents($path, $json, LOCK_EX);
            }
        }
    }

    public static function find(string $sid): ?array
    {
        if (! preg_match(self::SID_PATTERN, $sid)) {
            return null;
        }
        $path = self::statePath($sid);
        if (! is_file($path)) {
            return null;
        }
        $d = json_decode((string) @file_get_contents($path), true);
        return is_array($d) ? $d : null;
    }

    private static function fail(string $msg): array
    {
        return ['ok' => false, 'error' => $msg];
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

    private static function copyTree(string $from, string $to): bool
    {
        if (! is_dir($from)) {
            return false;
        }
        if (! is_dir($to) && ! @mkdir($to, 0775, true) && ! is_dir($to)) {
            return false;
        }
        foreach (scandir($from) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $s = $from . '/' . $item;
            $d = $to . '/' . $item;
            if (is_dir($s) && ! is_link($s)) {
                if (! self::copyTree($s, $d)) {
                    return false;
                }
            } elseif (! @copy($s, $d)) {
                return false;
            }
        }
        return true;
    }

    private static function sweep(): void
    {
        foreach (glob(self::rootDir() . '/ex_*.json') ?: [] as $f) {
            $sid = basename($f, '.json');
            if (! preg_match(self::SID_PATTERN, $sid)) {
                continue;
            }
            if (time() - (int) @filemtime($f) > self::MAX_KEEP) {
                self::rmTree(self::workDir($sid));
                @unlink($f);
            }
        }
    }

    // ---------------------------------------------------------------- 上传与解析

    /**
     * @return array{ok:bool,sid?:string,error?:string}
     */
    public static function stageFromUpload(array $file, string $kind, array $me): array
    {
        if (! self::validKind($kind)) {
            return self::fail('未知的扩展类型');
        }
        if (Upgrader::locked()) {
            return self::fail('当前有升级任务正在进行中，请等它结束后再安装扩展。');
        }
        if (! isset($file['error']) || is_array($file['error'])) {
            return self::fail('没有收到安装包文件');
        }
        $code = (int) $file['error'];
        if ($code !== UPLOAD_ERR_OK) {
            $msg = match ($code) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => '安装包超过了服务器允许的上传大小（upload_max_filesize / post_max_size）',
                UPLOAD_ERR_PARTIAL => '安装包只上传了一部分，请重试',
                UPLOAD_ERR_NO_FILE => '没有选择安装包文件',
                default => '上传失败（错误码 ' . $code . '）',
            };
            return self::fail($msg);
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        $size = (int) ($file['size'] ?? 0);
        if ($tmp === '' || ! is_uploaded_file($tmp)) {
            return self::fail('上传文件无效');
        }
        if ($size <= 0) {
            return self::fail('安装包是空文件');
        }
        if ($size > self::MAX_PKG_BYTES) {
            return self::fail('安装包超过 32 MB 上限');
        }
        if (! class_exists(\ZipArchive::class)) {
            return self::fail('服务器 PHP 缺少 ZipArchive 扩展，无法解压安装包');
        }

        @set_time_limit(0);
        self::sweep();

        $sid = 'ex_' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(3));
        $dir = self::workDir($sid);
        if (! @mkdir($dir, 0700, true)) {
            return self::fail('无法创建暂存目录（data/upgrade 不可写）');
        }
        $pkg = $dir . '/pkg.zip';
        if (! @move_uploaded_file($tmp, $pkg)) {
            self::rmTree($dir);
            return self::fail('无法保存上传的安装包');
        }
        try {
            $state = self::inspect($pkg, $sid, $kind, $me, $size);
        } catch (\Throwable $e) {
            self::rmTree($dir);
            return self::fail($e->getMessage());
        }
        self::saveState($state);
        return ['ok' => true, 'sid' => $sid];
    }

    /**
     * 解析扩展包（只读，不改站点）。
     * @throws \RuntimeException
     */
    private static function inspect(string $pkg, string $sid, string $kind, array $me, int $pkgBytes): array
    {
        $manifestName = $kind === 'theme' ? 'theme.json' : 'plugin.json';
        $label = self::KINDS[$kind];
        $zip = new \ZipArchive();
        if ($zip->open($pkg) !== true) {
            throw new \RuntimeException('不是有效的 zip 安装包');
        }
        try {
            $idx = [];
            $total = 0;
            $count = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $st = $zip->statIndex($i);
                if (! is_array($st)) {
                    throw new \RuntimeException('安装包目录损坏');
                }
                $raw = (string) ($st['name'] ?? '');
                if ($raw === '') {
                    continue;
                }
                $isDir = str_ends_with(str_replace('\\', '/', $raw), '/');
                $rel = Upgrader::safeRelPath($raw);
                if ($rel === '') {
                    if ($isDir) {
                        continue;
                    }
                    throw new \RuntimeException('安装包内含非法路径：' . $raw);
                }
                if ($isDir) {
                    continue;
                }
                if (++$count > self::MAX_ENTRIES) {
                    throw new \RuntimeException('安装包文件数超过上限（' . self::MAX_ENTRIES . '）');
                }
                $total += (int) ($st['size'] ?? 0);
                if ($total > self::MAX_UNPACKED) {
                    throw new \RuntimeException('安装包解压后超过 64 MB 上限');
                }
                if (isset($idx[$rel])) {
                    throw new \RuntimeException('安装包内有重复条目：' . $rel);
                }
                $idx[$rel] = $i;
            }
            if ($idx === []) {
                throw new \RuntimeException('安装包是空的');
            }

            // 找清单文件：允许根目录 / 套一层目录 / themes/<slug>/ 或 plugins/<slug>/
            $candidates = [];
            foreach (array_keys($idx) as $rel) {
                if (basename($rel) !== $manifestName) {
                    continue;
                }
                $dir = dirname($rel);
                $depth = $dir === '.' ? 0 : substr_count($dir, '/') + 1;
                if ($depth <= 2) {
                    $candidates[$rel] = $depth;
                }
            }
            if ($candidates === []) {
                throw new \RuntimeException('安装包里没有找到 ' . $manifestName . '，不是有效的' . $label . '包');
            }
            asort($candidates);
            $manifestRel = (string) array_key_first($candidates);
            $minDepth = (int) current($candidates);
            $sameDepth = array_filter($candidates, fn ($d) => $d === $minDepth);
            if (count($sameDepth) > 1) {
                throw new \RuntimeException('安装包里找到多个 ' . $manifestName . '（' . implode('、', array_slice(array_keys($sameDepth), 0, 4)) . '），请只保留一个' . $label . '包再打包');
            }

            $rootDir = dirname($manifestRel);
            $rootDir = $rootDir === '.' ? '' : $rootDir;
            $prefix = $rootDir === '' ? '' : $rootDir . '/';

            $rawManifest = $zip->getFromIndex($idx[$manifestRel]);
            $manifest = json_decode(ltrim((string) $rawManifest, "\xEF\xBB\xBF"), true);
            if (! is_array($manifest)) {
                throw new \RuntimeException($manifestName . ' 无法解析（不是有效的 JSON）');
            }

            // slug
            if ($rootDir !== '') {
                $slug = basename($rootDir);
            } else {
                $slug = trim((string) ($manifest['slug'] ?? ''));
                if ($slug === '') {
                    throw new \RuntimeException('安装包的 ' . $manifestName . ' 直接放在根目录，请在清单里加 "slug": "英文目录名"，或把整个目录打包进来');
                }
            }
            if (! self::validSlug($slug)) {
                throw new \RuntimeException('目录名 / slug 只能用字母、数字、下划线、短横线（1–40 个字符）：' . $slug);
            }
            $reserved = $kind === 'theme' && isset(Theme::THEMES[$slug]);
            if ($kind === 'theme' && $reserved) {
                throw new \RuntimeException('主题目录名不能与内置配色重名（' . implode(' / ', array_keys(Theme::THEMES)) . '）：' . $slug);
            }

            $name = trim((string) ($manifest['name'] ?? $slug)) ?: $slug;
            $version = trim((string) ($manifest['version'] ?? '1.0.0')) ?: '1.0.0';
            $author = trim((string) ($manifest['author'] ?? ''));
            $desc = trim((string) ($manifest['description'] ?? ''));
            $requires = trim((string) ($manifest['requires'] ?? ''));

            $current = defined('NUCTALK_VERSION') ? NUCTALK_VERSION : '0.0.0';
            $warnings = [];
            if ($requires !== '' && ! self::requiresOk($requires, $current)) {
                throw new \RuntimeException('这个' . $label . '要求程序版本 ' . $requires . '，当前站点是 ' . $current . '，请先升级程序');
            }

            // 清单所在目录下的文件就是扩展本体
            $files = [];
            $totalBytes = 0;
            $ignored = 0;
            foreach (array_keys($idx) as $rel) {
                if ($prefix === '') {
                    $inner = $rel;
                } elseif (str_starts_with($rel, $prefix)) {
                    $inner = substr($rel, strlen($prefix));
                } else {
                    $ignored++;
                    continue;
                }
                $inner = Upgrader::safeRelPath($inner);
                if ($inner === '') {
                    throw new \RuntimeException('安装包内含非法文件路径：' . $rel);
                }
                $data = $zip->getFromIndex($idx[$rel]);
                if (! is_string($data)) {
                    throw new \RuntimeException('读取包内文件失败：' . $rel);
                }
                $files[] = [
                    'inner' => $inner,
                    'sha256' => hash('sha256', $data),
                    'bytes' => strlen($data),
                ];
                $totalBytes += strlen($data);
            }
            if ($files === []) {
                throw new \RuntimeException('安装包里没有可安装的' . $label . '文件');
            }

            $dest = self::destDir($kind, $slug);
            $overwrite = is_dir($dest);
            $oldVersion = '';
            if ($overwrite) {
                $oldRaw = @file_get_contents($dest . '/' . $manifestName);
                $old = is_string($oldRaw) ? json_decode(ltrim($oldRaw, "\xEF\xBB\xBF"), true) : null;
                $oldVersion = is_array($old) ? trim((string) ($old['version'] ?? '')) : '';
                $warnings[] = '已安装同名的' . $label . '「' . $name . '」' . ($oldVersion !== '' ? ' v' . $oldVersion : '') . '：确认后会先备份旧目录再覆盖，失败自动还原。';
            }
            if ($kind === 'theme' && Schema::setting('site.theme', 'default') === $slug) {
                $warnings[] = '这是当前正在使用的主题：覆盖后前台立即使用新版本文件。';
            }
            if ($kind === 'plugin' && Schema::setting('plugin.' . $slug . '.enabled', '0') === '1') {
                $warnings[] = '该插件当前已启用：覆盖后下一次请求起使用新版本文件。';
            }
            if ($ignored > 0) {
                $warnings[] = '安装包里 ' . $ignored . ' 个不属于' . $label . '目录的文件（如 README.txt）会被忽略。';
            }

            return [
                'sid' => $sid,
                'op' => 'extension',
                'kind' => $kind,
                'slug' => $slug,
                'name' => $name,
                'version' => $version,
                'author' => $author,
                'requires' => $requires,
                'description' => $desc,
                'file_count' => count($files),
                'bytes_total' => $totalBytes,
                'pkg_bytes' => $pkgBytes,
                'files' => $files,
                'ignored' => $ignored,
                'manifest_rel' => $manifestRel,
                'prefix' => $prefix,
                'overwrite' => $overwrite,
                'old_version' => $oldVersion,
                'warnings' => $warnings,
                'status' => 'staged',
                'created_at' => gmdate('c'),
                'user_id' => (int) ($me['id'] ?? 0),
                'user_name' => (string) ($me['username'] ?? ''),
                'error' => '',
            ];
        } finally {
            $zip->close();
        }
    }

    /**
     * 最低程序版本要求：支持 ">=1.2.6" / ">=" / ">=" / "1.2.6" 这类写法；空串或看不懂按通过。
     * 只比数字段（1.2.6-beta 视作 1.2.6）：NucTalk 的发版号都带 -beta/-rc 等后缀，
     * 主题写 requires ">=1.2.6" 就是「1.2.6 及以后的测试版/正式版都能装」。
     */
    public static function requiresOk(string $expr, string $current): bool
    {
        $expr = trim($expr);
        if ($expr === '') {
            return true;
        }
        if (! preg_match('/^(>=|<=|>|<|=)?\s*v?(\d+(?:\.\d+){0,2})/', $expr, $m)) {
            return true;
        }
        $op = $m[1] !== '' ? $m[1] : '>=';
        $ver = self::verNums($m[2]);
        $cur = self::verNums($current);
        $cmp = $cur <=> $ver;
        return match ($op) {
            '>=' => $cmp >= 0,
            '>' => $cmp > 0,
            '<=' => $cmp <= 0,
            '<' => $cmp < 0,
            '=' => $cmp === 0,
            default => true,
        };
    }

    /** @return array{0:int,1:int,2:int} */
    private static function verNums(string $v): array
    {
        preg_match('/(\d+)\.(\d+)\.(\d+)/', $v, $m);
        return [(int) ($m[1] ?? 0), (int) ($m[2] ?? 0), (int) ($m[3] ?? 0)];
    }

    private static function destDir(string $kind, string $slug): string
    {
        return NUCTALK_ROOT . '/' . ($kind === 'theme' ? 'themes' : 'plugins') . '/' . $slug;
    }

    // ---------------------------------------------------------------- 执行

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

    /**
     * 确认安装：校验密码 → 解压到暂存 → 旧目录备份 → 换入新目录 → 失败还原。
     *
     * @return array{ok:bool,error?:string,message?:string,state?:array}
     */
    public static function execute(string $sid, array $me, string $password): array
    {
        $state = self::find($sid);
        if (! $state) {
            return ['ok' => false, 'error' => '找不到这个安装任务'];
        }
        if (($state['status'] ?? '') !== 'staged') {
            return ['ok' => false, 'error' => '这个安装任务已经执行或已取消，请重新上传。', 'state' => $state];
        }
        if ($password === '' || ! Auth::verify($password, (string) ($me['password'] ?? ''))) {
            return ['ok' => false, 'error' => '当前登录账号的密码不正确。', 'state' => $state];
        }
        $kind = (string) $state['kind'];
        $slug = (string) $state['slug'];
        $label = self::KINDS[$kind] ?? '扩展';
        if (! self::validKind($kind) || ! self::validSlug($slug)) {
            return ['ok' => false, 'error' => '安装任务信息异常', 'state' => $state];
        }
        $pkg = self::workDir($sid) . '/pkg.zip';
        if (! is_file($pkg)) {
            return ['ok' => false, 'error' => '安装包文件丢失，请重新上传。', 'state' => $state];
        }
        if (! class_exists(\ZipArchive::class)) {
            return ['ok' => false, 'error' => '服务器 PHP 缺少 ZipArchive 扩展。', 'state' => $state];
        }
        $zip = new \ZipArchive();
        if ($zip->open($pkg) !== true) {
            return ['ok' => false, 'error' => '无法打开安装包。', 'state' => $state];
        }

        @set_time_limit(0);
        @ignore_user_abort(true);

        $dir = self::workDir($sid);
        $extractRoot = $dir . '/extract';
        $newDir = $extractRoot . '/' . $slug;
        $backupDir = $dir . '/backup';
        $dest = self::destDir($kind, $slug);
        $movedOld = false;
        $installed = false;

        try {
            // 1) 解出到暂存目录（逐文件核对 sha256）
            if (! @mkdir($newDir, 0775, true) && ! is_dir($newDir)) {
                throw new \RuntimeException('无法创建解压目录');
            }
            $idx = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $st = $zip->statIndex($i);
                $rel = Upgrader::safeRelPath((string) ($st['name'] ?? ''));
                if ($rel !== '') {
                    $idx[$rel] = $i;
                }
            }
            $prefix = (string) ($state['prefix'] ?? '');
            foreach ($state['files'] as $f) {
                $inner = (string) $f['inner'];
                $zrel = $prefix . $inner;
                $i = $idx[$zrel] ?? -1;
                $data = $i >= 0 ? $zip->getFromIndex($i) : false;
                if (! is_string($data) || hash('sha256', $data) !== (string) $f['sha256']) {
                    throw new \RuntimeException('安装包文件校验失败：' . $inner);
                }
                $target = $newDir . '/' . $inner;
                $parent = dirname($target);
                if (! is_dir($parent) && ! @mkdir($parent, 0775, true) && ! is_dir($parent)) {
                    throw new \RuntimeException('无法创建目录：' . $inner);
                }
                if (@file_put_contents($target, $data) !== strlen($data)) {
                    throw new \RuntimeException('写入暂存文件失败：' . $inner);
                }
            }
            $zip->close();

            // 2) 目标父目录必须存在且可写
            $base = NUCTALK_ROOT . '/' . ($kind === 'theme' ? 'themes' : 'plugins');
            if (! is_dir($base) && ! @mkdir($base, 0775, true) && ! is_dir($base)) {
                throw new \RuntimeException('无法创建 ' . basename($base) . '/ 目录');
            }
            if (! @is_writable($base)) {
                throw new \RuntimeException(basename($base) . '/ 目录不可写，无法安装');
            }

            // 3) 旧目录先挪到备份位置（同一磁盘 rename，很快）
            if (is_dir($dest)) {
                if (! @mkdir($backupDir, 0775, true) && ! is_dir($backupDir)) {
                    throw new \RuntimeException('无法创建备份目录');
                }
                if (! @rename($dest, $backupDir . '/' . $slug)) {
                    throw new \RuntimeException('无法备份已安装的旧目录（请检查目录权限）');
                }
                $movedOld = true;
            }

            // 4) 换入新目录
            if (! @rename($newDir, $dest)) {
                if (! self::copyTree($newDir, $dest)) {
                    throw new \RuntimeException('写入目标目录失败（请检查权限）');
                }
            }
            $installed = true;

            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }
            Theme::flush();
            Plugin::flush();

            try {
                User::audit((int) ($me['id'] ?? 0), 'extension.install', $kind, 0);
            } catch (\Throwable $e) {
            }

            $msg = $kind === 'theme'
                ? '主题「' . (string) $state['name'] . '」已安装（目录 themes/' . $slug . '）。到 站点设置 → 站点外观 选择它即可启用。'
                : '插件「' . (string) $state['name'] . '」已安装（目录 plugins/' . $slug . '）。到 插件管理 启用后生效。';

            // 5) 收尾：清掉暂存（含旧目录备份）
            self::rmTree($dir);
            @unlink(self::statePath($sid));

            return ['ok' => true, 'message' => $msg, 'state' => $state];
        } catch (\Throwable $e) {
            // 失败还原：撤掉新目录，放回旧目录
            if ($installed && is_dir($dest)) {
                self::rmTree($dest);
            }
            if ($movedOld && is_dir($backupDir . '/' . $slug) && ! is_dir($dest)) {
                @rename($backupDir . '/' . $slug, $dest);
            }
            self::rmTree($extractRoot);
            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }
            Theme::flush();
            Plugin::flush();
            return ['ok' => false, 'error' => '安装失败，已还原：' . $e->getMessage(), 'state' => $state];
        }
    }

    // ---------------------------------------------------------------- 删除

    /**
     * 删除已安装的主题 / 插件（当前主题、内置配色、启用中的插件都不允许删）。
     * 删除前把目录挪到 data/upgrade/trash/ 再清掉；失败放回。
     *
     * @return array{ok:bool,error?:string,message?:string}
     */
    public static function delete(string $kind, string $slug, array $me, string $password): array
    {
        if (! self::validKind($kind)) {
            return ['ok' => false, 'error' => '未知的扩展类型'];
        }
        if (! self::validSlug($slug)) {
            return ['ok' => false, 'error' => '目录名无效'];
        }
        if ($password === '' || ! Auth::verify($password, (string) ($me['password'] ?? ''))) {
            return ['ok' => false, 'error' => '当前登录账号的密码不正确。'];
        }
        $label = self::KINDS[$kind];
        $dest = self::destDir($kind, $slug);

        if ($kind === 'theme') {
            if (isset(Theme::THEMES[$slug])) {
                return ['ok' => false, 'error' => '内置配色主题不能删除：' . $slug];
            }
            if (Schema::setting('site.theme', 'default') === $slug) {
                return ['ok' => false, 'error' => '这是当前正在使用的主题，请先在 站点设置 切到其它主题后再删除。'];
            }
        } else {
            if (Schema::setting('plugin.' . $slug . '.enabled', '0') === '1') {
                return ['ok' => false, 'error' => '这个插件正在启用中，请先在 插件管理 停用它后再删除。'];
            }
        }
        if (! is_dir($dest)) {
            return ['ok' => false, 'error' => '没有找到已安装的' . $label . '目录：' . $slug];
        }
        $manifestFile = $dest . '/' . ($kind === 'theme' ? 'theme.json' : 'plugin.json');
        if (! is_file($manifestFile)) {
            return ['ok' => false, 'error' => '目录里没有清单文件，不像是已安装的' . $label . '：' . $slug];
        }

        // 先挪走再删除：删除途中出错还能放回
        $trash = self::rootDir() . '/trash';
        if (! @mkdir($trash, 0700, true) && ! is_dir($trash)) {
            return ['ok' => false, 'error' => '无法创建回收目录'];
        }
        $trashDir = $trash . '/' . $kind . '_' . $slug . '_' . bin2hex(random_bytes(3));
        if (! @rename($dest, $trashDir)) {
            return ['ok' => false, 'error' => '无法移动目录（请检查 ' . basename($dest) . ' 的权限）'];
        }
        self::rmTree($trashDir);

        if ($kind === 'plugin') {
            try {
                DB::run('DELETE FROM settings WHERE key_name LIKE ?', ['plugin.' . $slug . '.%']);
            } catch (\Throwable $e) {
            }
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        Theme::flush();
        Plugin::flush();

        try {
            User::audit((int) ($me['id'] ?? 0), 'extension.delete', $kind, 0);
        } catch (\Throwable $e) {
        }
        return ['ok' => true, 'message' => $label . '「' . $slug . '」已删除。'];
    }
}
