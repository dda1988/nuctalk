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
    use \App\Traits\RestoreStateTrait;
    use \App\Traits\RestoreEntryTrait;
    use \App\Traits\RestoreRunnerTrait;
    use \App\Traits\RestoreAttachmentsTrait;
    use \App\Traits\RestoreRollbackTrait;
    use \App\Traits\RestoreSqlTrait;

    public const TOKEN_COOKIE = 'nt_restore';
    public const CONFIRM_WORD = '恢复';

    private const RID_PATTERN = '/^rs_\d{8}_\d{6}_[0-9a-f]{6}$/';
    private const INBOX_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.zip$/';
    private const MAX_INBOX_FILES = 50;

    /** 终态：不再推进 */
    private const FINAL = ['done', 'rolled_back', 'rollback_failed', 'failed', 'probe_failed'];

    // ---------------------------------------------------------------- 目录与锁

    // ---------------------------------------------------------------- 入口分流

    // ---------------------------------------------------------------- 状态读写

    // ---------------------------------------------------------------- 预检

    // ---------------------------------------------------------------- 确认

    // ---------------------------------------------------------------- 上传

    // ---------------------------------------------------------------- 步骤推进

    // --- 步骤 2：数据库权限探针（仅 MySQL）---

    // --- 步骤 3：生成回滚点 ---

    // --- 步骤 4：进入维护模式（写锁 + site.maintenance=1）---

    // --- 步骤 5：恢复数据库 ---

    // --- 步骤 6：恢复附件 ---

    // --- 步骤 7：收尾 ---

    // ---------------------------------------------------------------- 回滚

    // ---------------------------------------------------------------- 历史记录

    // ---------------------------------------------------------------- 救援

    // ---------------------------------------------------------------- SQL 工具（公开给单元测试）

    // ---------------------------------------------------------------- 渲染

    // ---------------------------------------------------------------- 小工具
}
