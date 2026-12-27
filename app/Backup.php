<?php

declare(strict_types=1);

namespace App;

if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\DB;
use Core\Migrator;

/**
 * 备份：把「数据库 + 附件」打成一份可带走的 ZIP。
 *
 * 设计边界（用户 2026-12-08 定稿，2026-12-16 起开放后台一键恢复）：
 *   - 只做手工生成，不做定时、不做升级前自动备份；
 *   - 后台「维护工具 → 备份管理」支持一键恢复（见 App\Restore），但开始前
 *     必先自动生成一份 purpose=pre_restore 的回滚点，失败自动回滚；
 *     恢复仅创始人 / 被授予 system.restore 的人可用，并要求再次输入密码；
 *   - MySQL 用纯 PHP 分卷导出，不依赖 shell / mysqldump；
 *   - 备份包不含 data/config.php、日志、旧备份。
 *
 * 产物是一对文件：
 *   data/backups/bk_20261208_142000_a1b2c3.zip
 *   data/backups/bk_20261208_142000_a1b2c3.json   ← sidecar，列表页快速读取
 *
 * ZIP 内：
 *   manifest.json
 *   RESTORE.txt
 *   database/db.sqlite            （SQLite）
 *   database/db-001.sql[.gz]      （MySQL，可多卷）
 *   attachments/<原始相对路径>
 */
final class Backup
{
    use \App\Traits\BackupCreateTrait;
    use \App\Traits\BackupReadTrait;

    public const FORMAT = 'nuctalk-backup-1';

    /** 单卷默认 8 MB，允许 2–32 MB */
    private const VOLUME_DEFAULT_MB = 8;
    private const VOLUME_MIN_MB = 2;
    private const VOLUME_MAX_MB = 32;

    /** 新备份 id：bk_YYYYmmdd_HHiiss_六位十六进制 */
    private const ID_PATTERN = '/^bk_\d{8}_\d{6}_[0-9a-f]{6}$/';
    /** 旧版快照：backup-YYYYmmdd-HHiiss.sqlite */
    private const LEGACY_PATTERN = '/^backup-\d{8}-\d{6}\.sqlite$/';

    // ---------------------------------------------------------------- 生成

    // ---------------------------------------------------------------- ZIP

    // ---------------------------------------------------------------- 杂项
}
