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
use Core\Mailer;
use Core\Schema;
use Core\Throttle;
use Core\Util;

/** 用户业务：注册、登录、资料、密码、二次验证密码。 */
final class User
{
    use \App\Traits\UserAccountTrait;
    use \App\Traits\UserAdminTrait;

    /** 已注销账号在公开页面上的统一显示名（数据库里的用户名保留给后台核对与登录校验） */
    public const DELETED_NAME = '已注销用户';

    /**
     * 保留用户名：一眼看上去像「官方/管理身份」的名字。
     *
     * 这类名字不会带来任何技术上的提权（鉴权按 id + role，不看用户名），
     * 真正的风险是仿冒：普通会员顶着 admin 发私信、发帖，别人会当成管理员。
     * 所以在注册、后台建号、后台改名三个入口统一拦掉。
     *
     * 比较规则：去空白 + 忽略大小写 + 去掉零宽字符，
     * 于是 Admin / ADMIN / a d m i n / admin​ 都算同一个保留名。
     * 只做整名匹配，不拦 admin_fan 这类「包含」写法，避免误伤正常用户。
     */
    private const RESERVED_NAMES = [
        // 英文与常见变体
        'admin', 'administrator', 'admins', 'superadmin', 'sysadmin', 'root',
        'moderator', 'mod', 'webmaster', 'master', 'owner', 'host', 'staff',
        'official', 'system', 'support', 'service', 'guest', 'anonymous',
        'nuctalk', 'null', 'undefined',
        // 中文：站长/版主/客服等身份词
        '管理员', '管理員', '超级管理员', '超管', '站長', '站长', '站长大人',
        '版主', '总版主', '官方', '官方团队', '官方账号',
        '客服', '系统', '系统管理员', '创始人', '创办人', '审核员', '小编',
    ];
}
