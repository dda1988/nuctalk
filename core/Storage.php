<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 对象存储（图床）的「读」侧。
 *
 * 这个类刻意只做一件事：把对象 key 拼成公开访问地址。不签名、不联网、不依赖插件。
 * 原因见施工方案第二节：读路径必须留在核心，否则插件一停用，已经上云的图就全裂。
 * 插件（plugins/s3_storage）负责写：签名上传、删除、回迁、测试连接。
 *
 * 核心只读三个设置键，都由插件写入：
 *   storage.policy           local | opt | all
 *   storage.s3.public_base   访问域名（CDN），path 风格时要填到桶
 *   storage.s3.addressing    path | vhost（决定 public_base 里该不该带桶名）
 */
final class Storage
{
    /** 当前存储策略：local（不启用）/ opt（只传展示版）/ all（原图与展示版都传） */
    public static function policy(): string
    {
        $p = strtolower(trim(Schema::setting('storage.policy', 'local')));
        return in_array($p, ['opt', 'all'], true) ? $p : 'local';
    }

    /** 是否启用了对象存储 */
    public static function enabled(): bool
    {
        return self::policy() !== 'local';
    }

    /** 公开访问域名（结尾不带斜杠）；没配就是空串 */
    public static function publicBase(): string
    {
        return rtrim(trim(Schema::setting('storage.s3.public_base', '')), '/');
    }

    /**
     * 拼公开访问地址。拼不出来返回 null —— 调用方据此退回本地读取，
     * 绝不能给一个半截地址，那样前端拿到的就是裂图。
     */
    public static function url(string $key): ?string
    {
        $key = ltrim(trim($key), '/');
        if (! self::safeKey($key)) {
            return null;
        }
        $base = self::publicBase();
        if ($base === '' || ! preg_match('#^https?://#i', $base)) {
            return null;
        }
        return $base . '/' . $key;
    }

    /**
     * 对象名是否安全：只允许字母数字与 / _ - . ，
     * 且不允许 .. 穿越。key 来自库里（bin2hex 随机串），这里再挡一道，
     * 免得将来有人把外部输入塞进 remote_key 时拼出奇怪的地址。
     */
    public static function safeKey(string $key): bool
    {
        return $key !== ''
            && strpos($key, '..') === false
            && preg_match('#^[A-Za-z0-9._/-]+$#', $key) === 1;
    }

    /**
     * 备份面板与 RESTORE.txt 用的一句话说明。
     *
     * 空串 = 没启用图床，不用多说。
     * opt 档本地有全套，备份是完整的；all 档本地已经删了，备份里真的没有那些图 ——
     * 这两种说法必须分开，否则站长会以为自己有完整备份（这是最难在事后发现的一类问题）。
     */
    public static function backupNote(): string
    {
        $policy = self::policy();
        if ($policy === 'local') {
            return '';
        }
        $done = (int) DB::scalar(
            "SELECT COUNT(*) FROM attachments WHERE remote_state = 'done' AND mime LIKE 'image/%'"
        );
        if ($done === 0) {
            return '';
        }
        if ($policy === 'opt') {
            return $done . ' 张图在对象存储里有副本（展示版），不进备份包；原图与展示版本地都完整，备份可以完整恢复。';
        }
        // all 档：本地说不定已经删了，逐个看文件在不在。限量扫描，避免大站拖慢后台
        $cloudOnly = 0;
        foreach (DB::all("SELECT storage_key FROM attachments WHERE remote_state = 'done' AND mime LIKE 'image/%' LIMIT 1000") as $r) {
            if (! is_file(NUCTALK_DATA . '/uploads/' . $r['storage_key'])) {
                $cloudOnly++;
            }
        }
        if ($cloudOnly > 0) {
            return $cloudOnly . ' 张图仅存云端，不在备份包内；请另行备份对象存储，或先跑一次「回迁」把图拉回本地。';
        }
        return $done . ' 张图在对象存储里有副本，本地原图完整，这个备份可以完整恢复。';
    }
}
