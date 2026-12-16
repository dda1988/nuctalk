<?php

declare(strict_types=1);

namespace S3Storage;


if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

/**
 * 归档、重试、回迁、清理。
 *
 * 这里负责「写」，读在核心（Core\Storage 只说怎么拼地址）。
 * 分工的好处是插件停用后老图照常显示，只是不再传新图。
 *
 * 三条安全底线，改代码时别动：
 *   1. 上传成功 + 远端大小/类型核对通过，才允许删本地（all 档）。
 *   2. 删本地前确认没有别的未归档记录还在用同一个文件（秒传去重会共用 key）。
 *   3. 任何一步失败都记 failed 并把图留在本地，宁可多占空间，也不要出现裂图。
 */
final class Archive
{
    /** 单张图片上传上限，超过就不上云（内存与超时都吃不消） */
    public const MAX_BYTES = 20971520; // 20MB

    /** 失败重试节流：一小时内不再试，避免每次回帖都去撞一次网络 */
    private const RETRY_GAP = 3600;

    // ---------------- 自动归档 ----------------

    /** thread.settled 的监听入口：新发/审核通过/移动之后把该主题里待处理的图归档 */
    public static function onSettled(array $payload): void
    {
        $policy = \Core\Storage::policy();
        if ($policy === 'local') {
            return;
        }
        $tid = (int) ($payload['thread_id'] ?? 0);
        if ($tid <= 0) {
            return;
        }
        $rows = self::rows(['p.thread_id = ?'], [$tid], 20);
        if ($rows === []) {
            return;
        }
        $s3 = S3::fromSettings();
        if ($s3 === null) {
            return; // 还没配好连接：留在本地，等配好再归档，不算失败
        }
        foreach ($rows as $a) {
            self::archiveOne($s3, $a, true);
        }
    }

    /**
     * 后台批量归档（第一批 / 重试失败）。返回本批处理结果，前端据此决定要不要继续。
     *
     * @return array{done:int,failed:int,skipped:int,wait:int,total:int}
     */
    public static function batch(bool $onlyFailed = false, int $limit = 20): array
    {
        $policy = \Core\Storage::policy();
        $out = ['done' => 0, 'failed' => 0, 'skipped' => 0, 'wait' => 0, 'total' => 0];
        // 策略是「仅本地」时一件都不该传：后台按钮可能还挂在旧页面上，这里再挡一道
        if ($policy === 'local') {
            return $out;
        }
        $s3 = S3::fromSettings();
        if ($s3 === null) {
            return $out;
        }
        $where = [];
        $args = [];
        if ($onlyFailed) {
            $where[] = "a.remote_state = 'failed'";
        }
        $rows = self::rows($where, $args, $limit, $policy);
        $out['total'] = count($rows);
        foreach ($rows as $a) {
            $r = self::archiveOne($s3, $a, false); // 批量处理的是存量图：默认不删本地
            $out[$r] = ($out[$r] ?? 0) + 1;
        }
        return $out;
    }

    // ---------------- 内部 ----------------

    /** 附件实体目录。核心的 Attachment::dir() 是 private，插件这边按同样的约定取 */
    private static function dir(): string
    {
        return NUCTALK_DATA . '/uploads';
    }

    /** 把 skipped 的重新排队（改过版块权限、换过策略之后用） */
    public static function rescan(): int
    {
        return (int) \Core\DB::run("UPDATE attachments SET remote_state = NULL, remote_at = NULL WHERE remote_state = 'skipped'")->rowCount();
    }

    // ---------------- 单张归档 ----------------

    /**
     * 处理一张图。返回 done / failed / skipped / wait。
     *
     * 判定顺序不能换：先看发没发布，再看要不要传，最后才动文件。
     */
    private static function archiveOne(S3 $s3, array $a, bool $auto): string
    {
        $id = (int) $a['id'];
        $policy = \Core\Storage::policy();

        // 主题/楼层还没发布，或者已经进了回收站：留着，等它真正公开时再处理。
        // 这里不标 skipped —— 标了就再也不会自动重试了。
        if ((string) $a['thread_status'] !== 'published'
            || (string) $a['post_status'] !== 'published'
            || ! empty($a['thread_deleted']) || ! empty($a['post_deleted'])) {
            return 'wait';
        }

        // 版块可见性不再拦：公开版块与私密版块一视同仁（2026-12-12 定稿）。
        // 私密版块的图同样会拿到 CDN 直链，地址一旦外传就收不回来 —— 这是明确的取舍：
        // 直链只在 serve() 鉴权通过后发出，但它不是访问控制，不能当权限用。
        if ((int) $a['size_bytes'] > self::MAX_BYTES) {
            self::mark($id, 'skipped', $a);
            return 'skipped';
        }

        $origKey = (string) $a['storage_key'];
        $optKey = (string) ($a['opt_key'] ?? '');
        $dir = self::dir();

        $targets = [];
        if ($policy === 'all') {
            $targets[] = ['key' => $origKey, 'mime' => (string) $a['mime'], 'kind' => 'orig'];
        }
        if ($optKey !== '') {
            $targets[] = ['key' => $optKey, 'mime' => (string) ($a['opt_mime'] ?: 'image/webp'), 'kind' => 'opt'];
        }
        if ($targets === []) {
            // opt 档 + 这张图没有展示版（太小、GIF、压不动）：没有可上传的东西
            self::mark($id, 'skipped', $a);
            return 'skipped';
        }

        $remoteKey = (string) ($a['remote_key'] ?? '');
        $remoteOptKey = (string) ($a['remote_opt_key'] ?? '');
        $uploaded = [];

        foreach ($targets as $t) {
            $file = $dir . '/' . $t['key'];
            // 已经传过的（例如从 opt 切到 all，这次只补原图）：不重复传
            $already = ($t['kind'] === 'orig' && $remoteKey === $t['key'])
                || ($t['kind'] === 'opt' && $remoteOptKey === $t['key']);
            if ($already && is_file($file)) {
                $uploaded[] = $t;
                continue;
            }
            if (! is_file($file)) {
                // 本地没了又没在云上：这张图已经丢了，标失败让人看见，别假装成功
                self::mark($id, 'failed', $a, $remoteKey, $remoteOptKey);
                return 'failed';
            }
            $put = $s3->put($t['key'], $file, $t['mime']);
            if (! $put['ok']) {
                self::mark($id, 'failed', $a, $remoteKey, $remoteOptKey);
                return 'failed';
            }
            // 传完立刻核对：PUT 返回 200 但对象没落盘（网关/配额问题）是真实存在的
            $head = $s3->head($t['key']);
            if (! $head['ok'] || $head['size'] !== (int) filesize($file)
                || ($head['mime'] !== '' && ! str_starts_with(strtolower($head['mime']), 'image/'))) {
                self::mark($id, 'failed', $a, $remoteKey, $remoteOptKey);
                return 'failed';
            }
            if ($t['kind'] === 'orig') {
                $remoteKey = $t['key'];
            } else {
                $remoteOptKey = $t['key'];
            }
            // 逐张落库：帖子带十几张图时，一次请求可能跑不完。
            // 已经传上去的 key 立刻记下，下次就不会重传（否则超时一次就多一批孤儿对象）。
            if (! $already) {
                \Core\DB::run(
                    'UPDATE attachments SET ' . ($t['kind'] === 'orig' ? 'remote_key' : 'remote_opt_key') . ' = ? WHERE id = ?',
                    [$t['key'], $id]
                );
            }
            $uploaded[] = $t;
        }

        self::mark($id, 'done', $a, $remoteKey, $remoteOptKey);

        // all 档：自动归档的才删本地。后台批量处理存量图时不删（用户 2026-12-12 定稿：
        // 只有「新归档的那批」删，"已有的本地图不删"）。
        if ($policy === 'all' && $auto) {
            foreach ($uploaded as $t) {
                $col = $t['kind'] === 'orig' ? 'storage_key' : 'opt_key';
                // 秒传去重：别的记录可能还在用这个文件，且它自己还没归档
                $risky = (int) \Core\DB::scalar(
                    "SELECT COUNT(*) FROM attachments WHERE {$col} = ? AND (remote_state IS NULL OR remote_state <> 'done')",
                    [$t['key']]
                );
                if ($risky === 0) {
                    $file = $dir . '/' . $t['key'];
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            }
        }
        return 'done';
    }

    /** 写状态。key 传 null 表示「保持原值」，空串表示清空 */
    private static function mark(int $id, string $state, array $a, ?string $rKey = null, ?string $rOptKey = null): void
    {
        $fields = ['remote_state = ?', 'remote_at = ?'];
        $args = [$state, gmdate('Y-m-d H:i:s')];
        if ($rKey !== null) {
            $fields[] = 'remote_key = ?';
            $args[] = $rKey !== '' ? $rKey : null;
        }
        if ($rOptKey !== null) {
            $fields[] = 'remote_opt_key = ?';
            $args[] = $rOptKey !== '' ? $rOptKey : null;
        }
        if ($state === 'done') {
            $fields[] = "storage_driver = 's3'";
        }
        $args[] = $id;
        \Core\DB::run('UPDATE attachments SET ' . implode(', ', $fields) . ' WHERE id = ?', $args);
    }

    // ---------------- 查询 ----------------

    /**
     * 待处理的行。
     *
     * @param string[] $where 额外条件（不含 WHERE 前缀）
     * @param array<int,mixed> $args
     */
    public static function rows(array $where = [], array $args = [], int $limit = 20, ?string $policy = null): array
    {
        $policy = $policy ?? \Core\Storage::policy();
        $need = self::needsWork($policy);
        $where = array_merge($need['sql'], $where);
        $args = array_merge($need['args'], $args);
        $sql = 'SELECT a.*, t.forum_id, t.status AS thread_status, t.deleted_at AS thread_deleted,
                       p.status AS post_status, p.deleted_at AS post_deleted
                FROM attachments a
                JOIN posts p ON p.id = a.post_id
                JOIN threads t ON t.id = p.thread_id
                WHERE ' . implode(' AND ', $where) . " AND a.mime LIKE 'image/%'
                ORDER BY a.id ASC LIMIT " . max(1, min(200, $limit));
        return \Core\DB::all($sql, $args);
    }

    /**
     * 「需要处理」的 SQL 片段。
     *
     * 除了从未处理（NULL）和失败待重试，还有一类容易漏：策略从 opt 切到 all 之后，
     * 老记录已经是 done 但没有 remote_key（原图还在本地），这批必须能被批量工具捞出来补传。
     */
    private static function needsWork(string $policy): array
    {
        $retryBefore = gmdate('Y-m-d H:i:s', time() - self::RETRY_GAP);
        $sql = [
            'a.remote_state IS NULL',
            "(a.remote_state = 'failed' AND (a.remote_at IS NULL OR a.remote_at < ?))",
        ];
        $args = [$retryBefore];
        if ($policy === 'all') {
            $sql[] = "(a.remote_state = 'done' AND (a.remote_key IS NULL"
                . " OR (a.opt_key IS NOT NULL AND a.opt_key <> '' AND a.remote_opt_key IS NULL)))";
        } else {
            $sql[] = "(a.remote_state = 'done' AND a.opt_key IS NOT NULL AND a.opt_key <> '' AND a.remote_opt_key IS NULL)";
        }
        return ['sql' => ['(' . implode(' OR ', $sql) . ')'], 'args' => $args];
    }

    /** 还有多少张等着归档（决定「继续下一批」要不要出现） */
    public static function remaining(): int
    {
        $need = self::needsWork(\Core\Storage::policy());
        return (int) \Core\DB::scalar(
            'SELECT COUNT(*) FROM attachments a
             JOIN posts p ON p.id = a.post_id
             JOIN threads t ON t.id = p.thread_id
             WHERE ' . implode(' AND ', $need['sql']) . " AND a.mime LIKE 'image/%'",
            $need['args']
        );
    }

    /** 统计：已归档 / 失败 / 跳过 / 云端占比 */
    public static function stats(): array
    {
        $rows = \Core\DB::all(
            "SELECT COALESCE(remote_state, 'none') AS st, COUNT(*) AS c, COALESCE(SUM(size_bytes), 0) AS sz
             FROM attachments WHERE mime LIKE 'image/%' GROUP BY COALESCE(remote_state, 'none')"
        );
        $out = ['done' => 0, 'failed' => 0, 'skipped' => 0, 'none' => 0, 'bytes' => 0, 'remote_rows' => 0];
        foreach ($rows as $r) {
            $st = (string) $r['st'];
            $out[$st] = (int) $r['c'];
            if ($st === 'done') {
                $out['bytes'] = (int) $r['sz'];
                $out['remote_rows'] = (int) $r['c'];
            }
        }
        // 云端图纸数（remote_state=done）里，有多少条其实只剩云端副本（本地已删）
        $out['cloud_only'] = (int) \Core\DB::scalar(
            "SELECT COUNT(*) FROM attachments WHERE remote_state = 'done' AND mime LIKE 'image/%'"
        );
        return $out;
    }

    // ---------------- 清理与回迁 ----------------

    /**
     * 响应 attachment.purged：引用计数为 0 才删云端对象。
     *
     * 计数必须在这里重新查 —— 事件是在附件行删掉之后才发的，核心算不准剩余引用，
     * 而秒传去重下多条记录会共用同一个对象。
     *
     * @param string[] $keys
     */
    public static function purge(array $keys): int
    {
        $keys = array_values(array_unique(array_filter($keys, static fn ($k) => is_string($k) && $k !== '')));
        if ($keys === []) {
            return 0;
        }
        $s3 = S3::fromSettings();
        if ($s3 === null) {
            return 0;
        }
        $deleted = 0;
        foreach ($keys as $key) {
            $used = (int) \Core\DB::scalar(
                'SELECT COUNT(*) FROM attachments WHERE remote_key = ? OR remote_opt_key = ?',
                [$key, $key]
            );
            if ($used > 0) {
                continue;
            }
            $r = $s3->delete($key);
            if ($r['ok']) {
                $deleted++;
            } else {
                error_log('[nuctalk s3] 删除云端对象失败 ' . $key . '：' . $r['msg']);
            }
        }
        return $deleted;
    }

    /**
     * 回迁：把云端对象拉回本地，核对无误后删云端并清空状态列。
     *
     * 顺序不能反。all 档下本地已经删掉的那些图，这一步是唯一的恢复路径，
     * 先删云再拉，中间一失败就永久丢图。
     *
     * @return array{ok:int,fail:int,skip:int}
     */
    public static function rollback(int $limit = 10): array
    {
        $out = ['ok' => 0, 'fail' => 0, 'skip' => 0];
        $s3 = S3::fromSettings();
        if ($s3 === null) {
            return $out;
        }
        $rows = \Core\DB::all(
            "SELECT id, storage_key, opt_key, remote_key, remote_opt_key, sha256, opt_size
             FROM attachments WHERE remote_state = 'done'
               AND (remote_key IS NOT NULL OR remote_opt_key IS NOT NULL)
             ORDER BY COALESCE(remote_at, '') ASC, id ASC LIMIT " . max(1, min(50, $limit))
        );
        $dir = self::dir();
        foreach ($rows as $a) {
            $ok = true;
            $rKey = (string) ($a['remote_key'] ?? '');
            $rOpt = (string) ($a['remote_opt_key'] ?? '');

            if ($rKey !== '') {
                $dst = $dir . '/' . $a['storage_key'];
                $need = ! is_file($dst) || (string) hash_file('sha256', $dst) !== (string) ($a['sha256'] ?? '');
                if ($need) {
                    $n = $s3->get($rKey, $dst . '.part');
                    if ($n <= 0) {
                        $ok = false;
                    } else {
                        $good = (string) ($a['sha256'] ?? '') === '' || hash_file('sha256', $dst . '.part') === (string) $a['sha256'];
                        if ($good) {
                            @rename($dst . '.part', $dst);
                            @chmod($dst, 0644);
                        } else {
                            @unlink($dst . '.part');
                            $ok = false;
                        }
                    }
                }
                if ($ok && is_file($dst)) {
                    $s3->delete($rKey); // 本地已经有了，删云失败不影响可用性
                }
            }

            if ($ok && $rOpt !== '') {
                $dst = $dir . '/' . $a['opt_key'];
                if (! is_file($dst)) {
                    $n = $s3->get($rOpt, $dst . '.part');
                    if ($n > 0 && ($a['opt_size'] === null || $n === (int) $a['opt_size'])) {
                        @rename($dst . '.part', $dst);
                        @chmod($dst, 0644);
                    } else {
                        @unlink($dst . '.part');
                        $ok = false;
                    }
                }
                if ($ok && is_file($dst)) {
                    $s3->delete($rOpt);
                }
            }

            if (! $ok) {
                // 记下这次尝试的时间，下次从「最久没试过」的开始。
                // 否则一条永远失败的记录会一直占着每批的第一个名额，回迁就永远推不动。
                \Core\DB::run('UPDATE attachments SET remote_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s'), (int) $a['id']]);
                $out['fail']++;
                continue;
            }
            \Core\DB::run(
                'UPDATE attachments SET remote_state = NULL, remote_key = NULL, remote_opt_key = NULL, remote_at = NULL, storage_driver = NULL WHERE id = ?',
                [(int) $a['id']]
            );
            $out['ok']++;
        }
        return $out;
    }

    /** 回迁待处理条数，用来决定「回迁」按钮要不要显示 */
    public static function rollbackPending(): int
    {
        return (int) \Core\DB::scalar(
            "SELECT COUNT(*) FROM attachments WHERE remote_state = 'done' AND remote_key IS NOT NULL"
        );
    }
}
