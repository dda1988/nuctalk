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
use Core\Markdown;
use Core\Perm;

/** 内容业务：版块、主题、帖子、词库、计数、通知。 */
final class Forum
{
    use \App\Traits\ForumAccessTrait;
    use \App\Traits\ForumReadTrait;
    use \App\Traits\ForumModerationTrait;
    use \App\Traits\ForumWriteTrait;
    use \App\Traits\ForumNotificationTrait;


    // ---------- 表单回填 ----------

    // ---------- 读 ----------

    // ---------- 版块级访问控制 ----------

    /** @var array<string,bool> 本次请求内的「禁止访问」判定缓存（首页一次要问几十个版块） */
    private static array $blockCache = [];
    /** 版块「可发帖用户组」缓存：forumId → null(未限制) / [slug => 组名] */
    private static array $gateCache = [];

    /** @var array<int,bool> 版块关闭状态缓存（见 isClosed） */
    private static array $closedMemo = [];

    // ---------- 内容审核 ----------

    // ---------- 写 ----------
}
