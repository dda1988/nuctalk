<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 立项基线扩展表：在基础 13 表之上补齐到 34 张表。
 * 所有 DDL 双库通用（MySQL / SQLite），支持表前缀。
 */
final class SchemaExtra
{
    public static function install(): void
    {
        foreach (self::tables() as $ddl) {
            DB::pdo()->exec($ddl);
        }
        self::indexes();
        self::seed();
    }

    /** 供安装器读取完整 DDL 列表（用于识别残留表） */
    public static function tables(): array
    {
        $isMysql = DB::driver() === 'mysql';
        $id = $isMysql
            ? 'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY'
            : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $int = 'BIGINT';
        $ts = $isMysql ? 'DATETIME' : 'TEXT';
        $bool = $isMysql ? 'TINYINT(1)' : 'INTEGER';
        $text = 'TEXT';
        $engine = $isMysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        $T = fn($n) => DB::table($n);

        return [
            // 身份扩展
            "CREATE TABLE IF NOT EXISTS {$T('user_profiles')} (
                id {$id},
                user_id {$int} NOT NULL,
                locale VARCHAR(16) DEFAULT 'zh-CN',
                timezone VARCHAR(48) DEFAULT 'Asia/Shanghai',
                hide_email {$bool} NOT NULL DEFAULT 1,
                hide_online {$bool} NOT NULL DEFAULT 0,
                signature VARCHAR(255) DEFAULT NULL,
                gender VARCHAR(8) DEFAULT NULL,
                show_gender {$bool} NOT NULL DEFAULT 1,
                show_signature {$bool} NOT NULL DEFAULT 0,
                show_contact {$bool} NOT NULL DEFAULT 0,
                show_favorites {$bool} NOT NULL DEFAULT 0,
                website VARCHAR(120) DEFAULT NULL,
                wechat VARCHAR(64) DEFAULT NULL,
                qq VARCHAR(32) DEFAULT NULL,
                created_at {$ts} NOT NULL,
                updated_at {$ts} NOT NULL
            ){$engine}",

            // sessions.expires_at 只在勾了「记住我」时有值；到点服务端主动作废，
            // 不依赖浏览器有没有清 cookie（用户可以手工改 cookie 的过期时间）。
            // data 是会话数据本身（0.15.5 起）：宿主机清理 PHP 会话文件不会再把登录状态带走。
            "CREATE TABLE IF NOT EXISTS {$T('sessions')} (
                id VARCHAR(64) NOT NULL PRIMARY KEY,
                user_id {$int} NOT NULL,
                ip_hash VARCHAR(64) DEFAULT NULL,
                user_agent VARCHAR(255) DEFAULT NULL,
                last_active_at {$ts} NOT NULL,
                expires_at {$ts} DEFAULT NULL,
                data {$text},
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('two_factors')} (
                id {$id},
                user_id {$int} NOT NULL,
                secret VARCHAR(64) NOT NULL,
                is_active {$bool} NOT NULL DEFAULT 0,
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('password_reset_tokens')} (
                id {$id},
                user_id {$int} NOT NULL,
                token_hash VARCHAR(64) NOT NULL,
                expires_at {$ts} NOT NULL,
                used_at {$ts} DEFAULT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",

            // 内容扩展
            "CREATE TABLE IF NOT EXISTS {$T('attachments')} (
                id {$id},
                user_id {$int} NOT NULL,
                post_id {$int} DEFAULT NULL,
                storage_key VARCHAR(128) NOT NULL,
                original_name VARCHAR(255) NOT NULL,
                mime VARCHAR(128) NOT NULL,
                size_bytes {$int} NOT NULL DEFAULT 0,
                sha256 VARCHAR(64) DEFAULT NULL,
                width INTEGER DEFAULT NULL,
                height INTEGER DEFAULT NULL,
                download_count {$int} NOT NULL DEFAULT 0,
                created_at {$ts} NOT NULL,
                opt_key VARCHAR(128) DEFAULT NULL,
                opt_mime VARCHAR(128) DEFAULT NULL,
                opt_size {$int} DEFAULT NULL,
                opt_width INTEGER DEFAULT NULL,
                opt_height INTEGER DEFAULT NULL,
                storage_driver VARCHAR(16) DEFAULT NULL,
                remote_key VARCHAR(191) DEFAULT NULL,
                remote_opt_key VARCHAR(191) DEFAULT NULL,
                remote_state VARCHAR(12) DEFAULT NULL,
                remote_at {$ts} DEFAULT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('tags')} (
                id {$id},
                name VARCHAR(32) NOT NULL,
                slug VARCHAR(64) NOT NULL,
                use_count {$int} NOT NULL DEFAULT 0,
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('tag_thread')} (
                id {$id},
                tag_id {$int} NOT NULL,
                thread_id {$int} NOT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('polls')} (
                id {$id},
                thread_id {$int} NOT NULL,
                question VARCHAR(200) NOT NULL,
                is_multiple {$bool} NOT NULL DEFAULT 0,
                ends_at {$ts} DEFAULT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('poll_options')} (
                id {$id},
                poll_id {$int} NOT NULL,
                label VARCHAR(200) NOT NULL,
                position INTEGER NOT NULL DEFAULT 0,
                vote_count {$int} NOT NULL DEFAULT 0
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('poll_votes')} (
                id {$id},
                poll_id {$int} NOT NULL,
                option_id {$int} NOT NULL,
                user_id {$int} NOT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",

            // 「一人一票」的硬约束。poll_votes 的唯一键是 (poll_id, option_id, user_id)，
            // 多选投票本来就要同一个人多行，没法拿它判断"是否投过"。参与表只记一条，
            // 唯一索引 (poll_id,user_id) 同时挡住顺序重复和并发重复。
            "CREATE TABLE IF NOT EXISTS {$T('poll_participants')} (
                id {$id},
                poll_id {$int} NOT NULL,
                user_id {$int} NOT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('subscriptions')} (
                id {$id},
                user_id {$int} NOT NULL,
                thread_id {$int} NOT NULL,
                mode VARCHAR(16) NOT NULL DEFAULT 'all',
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('thread_reads')} (
                id {$id},
                user_id {$int} NOT NULL,
                thread_id {$int} NOT NULL,
                last_read_post_id {$int} DEFAULT NULL,
                updated_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('drafts')} (
                id {$id},
                user_id {$int} NOT NULL,
                forum_id {$int} DEFAULT NULL,
                title VARCHAR(120) DEFAULT NULL,
                content_md {$text} DEFAULT NULL,
                updated_at {$ts} NOT NULL
            ){$engine}",

            // 治理扩展
            "CREATE TABLE IF NOT EXISTS {$T('reports')} (
                id {$id},
                reporter_id {$int} NOT NULL,
                target_type VARCHAR(16) NOT NULL,
                target_id {$int} NOT NULL,
                reason VARCHAR(24) NOT NULL,
                detail VARCHAR(500) DEFAULT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'pending',
                handler_id {$int} DEFAULT NULL,
                handled_at {$ts} DEFAULT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",

            // 处罚表（表名沿用早期预留的 bans，实际承载 警告/禁言/封禁 三档）。
            // type=warning|mute|ban；scope_type=site|forum；expires_at=NULL 表示永久；
            // is_active 只是粗筛，真正的生效判定还要看 revoked_at 与 expires_at（见 App\Penalty）。
            // 注意：mute / warning 绝不写 users.status，否则会触发 Auth 的封禁登出，
            // 把「禁言」变成「封号」。
            "CREATE TABLE IF NOT EXISTS {$T('bans')} (
                id {$id},
                user_id {$int} DEFAULT NULL,
                ip_hash VARCHAR(64) DEFAULT NULL,
                reason VARCHAR(255) DEFAULT NULL,
                expires_at {$ts} DEFAULT NULL,
                is_active {$bool} NOT NULL DEFAULT 1,
                created_by {$int} DEFAULT NULL,
                created_at {$ts} NOT NULL,
                type VARCHAR(12) NOT NULL DEFAULT 'ban',
                scope_type VARCHAR(8) NOT NULL DEFAULT 'site',
                scope_id {$int} DEFAULT NULL,
                days INTEGER DEFAULT NULL,
                revoked_at {$ts} DEFAULT NULL,
                revoked_by {$int} DEFAULT NULL,
                revoke_reason VARCHAR(255) DEFAULT NULL,
                source VARCHAR(12) NOT NULL DEFAULT 'manual',
                source_id {$int} DEFAULT NULL
            ){$engine}",

            // 主题移动申请：版主发起、管理员审核。
            // 管理员自己移动不写这张表（直接生效，只留审计），因此这里的行都是「待审/已审」的申请。
            "CREATE TABLE IF NOT EXISTS {$T('move_requests')} (
                id {$id},
                thread_id {$int} NOT NULL,
                from_forum_id {$int} NOT NULL,
                to_forum_id {$int} NOT NULL,
                requested_by {$int} NOT NULL,
                reason VARCHAR(255) DEFAULT NULL,
                status VARCHAR(12) NOT NULL DEFAULT 'pending',
                handler_id {$int} DEFAULT NULL,
                handled_at {$ts} DEFAULT NULL,
                handle_note VARCHAR(255) DEFAULT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",

            // 系统扩展
            "CREATE TABLE IF NOT EXISTS {$T('jobs')} (
                id {$id},
                queue VARCHAR(64) NOT NULL DEFAULT 'default',
                payload {$text} NOT NULL,
                attempts {$int} NOT NULL DEFAULT 0,
                run_at {$ts} DEFAULT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('failed_jobs')} (
                id {$id},
                payload {$text} NOT NULL,
                error {$text} DEFAULT NULL,
                failed_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('schema_versions')} (
                id {$id},
                version VARCHAR(32) NOT NULL,
                applied_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('stats_daily')} (
                id {$id},
                stat_date VARCHAR(10) NOT NULL,
                threads {$int} NOT NULL DEFAULT 0,
                posts {$int} NOT NULL DEFAULT 0,
                users {$int} NOT NULL DEFAULT 0,
                hot_threads {$text} DEFAULT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('search_terms')} (
                id {$id},
                post_id {$int} NOT NULL,
                term VARCHAR(64) NOT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('blocked_users')} (
                id {$id},
                user_id {$int} NOT NULL,
                blocked_user_id {$int} NOT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('favorites')} (
                id {$id},
                user_id {$int} NOT NULL,
                thread_id {$int} NOT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('conversations')} (
                id {$id},
                user_low {$int} NOT NULL,
                user_high {$int} NOT NULL,
                last_message_id {$int} DEFAULT NULL,
                last_at {$ts} DEFAULT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('messages')} (
                id {$id},
                conversation_id {$int} NOT NULL,
                sender_id {$int} NOT NULL,
                body_md {$text} NOT NULL,
                read_at {$ts} DEFAULT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",

            // 用户组：面向站长的分组（名字/颜色/星级）+ 分档（tier 决定基础权限水平）。
            // 低档组（游客 / 等待验证 / 实习会员 / 正式会员）的实际权限由 group_permissions 逐项覆盖，
            // captcha_post 表示「该组发帖是否需要验证码」（站点设置里不再统一控制）。
            "CREATE TABLE IF NOT EXISTS {$T('user_groups')} (
                id {$id},
                slug VARCHAR(32) NOT NULL,
                name VARCHAR(48) NOT NULL,
                tier VARCHAR(16) NOT NULL DEFAULT 'member',
                color VARCHAR(16) DEFAULT NULL,
                stars INTEGER NOT NULL DEFAULT 0,
                is_default {$bool} NOT NULL DEFAULT 0,
                is_system {$bool} NOT NULL DEFAULT 0,
                captcha_post {$bool} NOT NULL DEFAULT 0,
                -- 发帖需审核：该组成员的新主题与新回复先进入待审队列（管理组永远豁免）
                moderate_post {$bool} NOT NULL DEFAULT 0,
                promote_posts INTEGER NOT NULL DEFAULT 0,
                promote_to VARCHAR(32) DEFAULT NULL,
                description VARCHAR(160) DEFAULT NULL,
                position INTEGER NOT NULL DEFAULT 0,
                created_at {$ts} NOT NULL
            ){$engine}",

            // 用户组权限：只对低档组生效，一行 = 一个被授予的权限键。
            // 不给行即为「不授予」，这样站长能精确控制游客能看什么、实习会员能做什么。
            "CREATE TABLE IF NOT EXISTS {$T('group_permissions')} (
                id {$id},
                group_id {$int} NOT NULL,
                permission_key VARCHAR(64) NOT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",

            // 一次性令牌：邮箱验证（注册待验证）、后续可复用于其它「点链接确认」场景
            "CREATE TABLE IF NOT EXISTS {$T('user_tokens')} (
                id {$id},
                user_id {$int} NOT NULL,
                kind VARCHAR(24) NOT NULL DEFAULT 'verify',
                token_hash VARCHAR(128) NOT NULL,
                expires_at {$ts} NOT NULL,
                used_at {$ts} DEFAULT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",

            // 本版版主：版块与版主用户的多对多关系。
            // 有了它才能区分「本版版主」和「其它版块的版主」——版块级禁止访问规则
            // 对后者生效，对前者豁免（否则版主会被自己的版块挡在门外）。
            "CREATE TABLE IF NOT EXISTS {$T('forum_moderators')} (
                id {$id},
                forum_id {$int} NOT NULL,
                user_id {$int} NOT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",
        ];
    }

    private static function indexes(): void
    {
        $idx = [
            ['user_profiles', 'uq_profile_user', true, ['user_id']],
            ['sessions', 'ix_sess_user', false, ['user_id']],
            ['password_reset_tokens', 'uq_reset_token', true, ['token_hash']],
            ['attachments', 'ix_attach_post', false, ['post_id']],
            ['tags', 'uq_tags_name', true, ['name']],
            ['tags', 'uq_tags_slug', true, ['slug']],
            ['tag_thread', 'uq_tag_thread', true, ['tag_id', 'thread_id']],
            ['polls', 'uq_poll_thread', true, ['thread_id']],
            ['poll_options', 'ix_pollopt_poll', false, ['poll_id']],
            ['poll_votes', 'uq_pollvote', true, ['poll_id', 'option_id', 'user_id']],
            ['poll_participants', 'uq_poll_part', true, ['poll_id', 'user_id']],
            ['subscriptions', 'uq_sub', true, ['user_id', 'thread_id']],
            ['thread_reads', 'uq_read', true, ['user_id', 'thread_id']],
            ['drafts', 'ix_draft_user', false, ['user_id']],
            ['reports', 'ix_report_status', false, ['status']],
            ['bans', 'ix_bans_user', false, ['user_id']],
            ['bans', 'ix_bans_active', false, ['user_id', 'type', 'is_active']],
            ['bans', 'ix_bans_expires', false, ['expires_at']],
            ['bans', 'ix_bans_operator', false, ['created_by']],
            ['move_requests', 'ix_move_status', false, ['status', 'created_at']],
            ['move_requests', 'ix_move_thread', false, ['thread_id']],
            ['move_requests', 'ix_move_requester', false, ['requested_by']],
            ['stats_daily', 'uq_stat_date', true, ['stat_date']],
            ['search_terms', 'ix_term', false, ['term']],
            ['search_terms', 'ix_term_post', false, ['post_id']],
            ['blocked_users', 'uq_block', true, ['user_id', 'blocked_user_id']],
            ['favorites', 'uq_fav', true, ['user_id', 'thread_id']],
            ['favorites', 'ix_fav_thread', false, ['thread_id']],
            ['conversations', 'uq_conv_pair', true, ['user_low', 'user_high']],
            ['conversations', 'ix_conv_last', false, ['last_at']],
            ['messages', 'ix_msg_conv', false, ['conversation_id', 'id']],
            ['user_groups', 'uq_group_slug', true, ['slug']],
            ['group_permissions', 'uq_gp', true, ['group_id', 'permission_key']],
            ['user_tokens', 'uq_user_token', true, ['token_hash']],
            ['user_tokens', 'ix_user_token_user', false, ['user_id', 'kind']],
            ['forum_moderators', 'uq_forum_mod', true, ['forum_id', 'user_id']],
            ['forum_moderators', 'ix_forum_mod_user', false, ['user_id']],
            // 3.5.0：三级置顶的排序索引（老库升级也走这条，Schema::indexes 只在全新安装时跑）
            ['threads', 'ix_threads_pin', false, ['forum_id', 'pin_scope', 'last_post_at']],
        ];
        $isMysql = DB::driver() === 'mysql';
        foreach ($idx as [$table, $name, $unique, $cols]) {
            $realTable = DB::t($table);
            $realName = DB::t($name);
            $colList = implode(',', $cols);
            if ($isMysql) {
                $exists = DB::scalar(
                    "SELECT COUNT(*) FROM information_schema.statistics
                     WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?",
                    [$realTable, $realName]
                );
                if ($exists) continue;
                $sql = sprintf('CREATE %s INDEX `%s` ON `%s` (%s)',
                    $unique ? 'UNIQUE' : '', $realName, $realTable, $colList);
            } else {
                $sql = sprintf('CREATE %s INDEX IF NOT EXISTS `%s` ON `%s` (%s)',
                    $unique ? 'UNIQUE' : '', $realName, $realTable, $colList);
            }
            DB::pdo()->exec($sql);
        }
    }

    private static function seed(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        DB::insertIgnore('schema_versions', ['version' => '3.0.0', 'applied_at' => $now]);
        $tags = [
            ['精华推荐', 'featured'], ['问题求助', 'help'], ['经验分享', 'share'], ['公告', 'notice'],
        ];
        foreach ($tags as [$name, $slug]) {
            DB::insertIgnore('tags', ['name' => $name, 'slug' => $slug, 'created_at' => $now]);
        }
        // 用户组默认 7 个（游客/等待验证/实习会员/正式会员/版主/管理员/创始人）
        \App\Group::ensureDefaults();
        // 低档组的初始权限（站长在后台改动过就不再覆盖）
        \App\Group::seedPermissions();
        // 敏感词库：首次安装导入一份常用词表（已存在则跳过）
        if (\App\WordFilter::count() === 0) {
            \App\WordFilter::seedDefaults();
        }
    }
}
