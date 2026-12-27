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

trait RestoreAttachmentsTrait
{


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
}
