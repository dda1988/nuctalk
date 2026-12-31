<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** 建表与种子数据：13 张业务表，两种数据库通用，支持表前缀。 */
final class Schema
{
    public static function install(array $cfg): void
    {
        foreach (self::tables() as $ddl) {
            DB::pdo()->exec($ddl);
        }
        self::indexes();
        self::seed();
        SchemaExtra::install();
    }

    /**
     * 本程序定义的全部表名（已展开当前表前缀）。
     * 装库兜底用：重装时只清理这些表，绝不碰库里其他程序的表。
     *
     * @return string[]
     */
    /**
     * 本程序定义的全部表名。
     * @param bool $bare true 时去掉表前缀，用于 SQL 解析匹配；false 时带前缀，用于和 SHOW TABLES 比对
     */
    public static function allTableNames(bool $bare = false): array
    {
        $names = [];
        foreach (array_merge(self::tables(), SchemaExtra::tables()) as $ddl) {
            if (preg_match('/CREATE TABLE IF NOT EXISTS\s+`?([A-Za-z0-9_]+)`?/i', (string) $ddl, $m)) {
                $name = $m[1];
                if ($bare) {
                    $prefix = \Core\DB::prefix();
                    if ($prefix !== '' && str_starts_with($name, $prefix)) {
                        $name = substr($name, strlen($prefix));
                    }
                }
                $names[$name] = true;
            }
        }
        return array_keys($names);
    }

    /** 建表 DDL：不在表内写 KEY，索引统一由 indexes() 单独创建（两库通用） */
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
        $engine = $isMysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        $T = fn($n) => DB::table($n);

        return [
            "CREATE TABLE IF NOT EXISTS {$T('users')} (
                id {$id},
                username VARCHAR(32) NOT NULL,
                email VARCHAR(128) NOT NULL,
                password VARCHAR(255) NOT NULL,
                role VARCHAR(16) NOT NULL DEFAULT 'member',
                status VARCHAR(16) NOT NULL DEFAULT 'active',
                -- 所属用户组：实习会员 / 正式会员同属 member 档，靠 group_id 区分
                group_id {$int} DEFAULT NULL,
                avatar VARCHAR(255) DEFAULT NULL,
                bio VARCHAR(255) DEFAULT NULL,
                -- 二次验证密码：登录时在校验主密码之后再要一次（可选项，默认关闭）
                second_password VARCHAR(255) DEFAULT NULL,
                second_password_enabled {$bool} NOT NULL DEFAULT 0,
                -- 管理员建的号 / 被重置过密码的号：下次登录必须先改密码才能浏览其他页面
                must_change_pw {$bool} NOT NULL DEFAULT 0,
                post_count INTEGER NOT NULL DEFAULT 0,
                thread_count INTEGER NOT NULL DEFAULT 0,
                last_seen_at {$ts} DEFAULT NULL,
                created_at {$ts} NOT NULL,
                updated_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('roles')} (
                id {$id},
                key_name VARCHAR(32) NOT NULL,
                name VARCHAR(48) NOT NULL,
                level INTEGER NOT NULL DEFAULT 0,
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('forum_permissions')} (
                id {$id},
                forum_id {$int} NOT NULL,
                subject_type VARCHAR(8) NOT NULL DEFAULT 'role',
                subject_id VARCHAR(32) NOT NULL,
                permission_key VARCHAR(64) NOT NULL,
                effect VARCHAR(8) NOT NULL DEFAULT 'allow',
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('forums')} (
                id {$id},
                parent_id {$int} DEFAULT NULL,
                type VARCHAR(12) NOT NULL DEFAULT 'forum',
                name VARCHAR(64) NOT NULL,
                slug VARCHAR(64) NOT NULL,
                icon VARCHAR(32) DEFAULT NULL,
                description VARCHAR(255) DEFAULT NULL,
                position INTEGER NOT NULL DEFAULT 0,
                thread_count INTEGER NOT NULL DEFAULT 0,
                post_count INTEGER NOT NULL DEFAULT 0,
                last_thread_id {$int} DEFAULT NULL,
                status VARCHAR(12) NOT NULL DEFAULT 'open',
                -- 本版审核：1 = 该版块的新主题与新回复先进入待审队列，人工放行后才公开
                moderate {$bool} NOT NULL DEFAULT 0,
                -- 分区专用：其下版块在首页的排列方式。0/1 = 单列明细（默认），2/3/4 = 网格列数
                cols INTEGER NOT NULL DEFAULT 0,
                created_at {$ts} NOT NULL,
                updated_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('threads')} (
                id {$id},
                forum_id {$int} NOT NULL,
                user_id {$int} NOT NULL,
                title VARCHAR(120) NOT NULL,
                type VARCHAR(12) NOT NULL DEFAULT 'normal',
                status VARCHAR(16) NOT NULL DEFAULT 'published',
                is_pinned {$bool} NOT NULL DEFAULT 0,
                -- 置顶范围：none / forum（本版）/ category（本分区）/ site（全站）。
                -- is_pinned 保留为「是否置顶」的投影（pin_scope<>'none' 时为 1），
                -- 老主题/插件读它不会失效；排序与徽章一律以 pin_scope 为准。
                pin_scope VARCHAR(8) NOT NULL DEFAULT 'none',
                pin_forum_id {$int} DEFAULT NULL,
                is_featured {$bool} NOT NULL DEFAULT 0,
                is_locked {$bool} NOT NULL DEFAULT 0,
                highlight VARCHAR(16) DEFAULT NULL,
                title_bold {$bool} NOT NULL DEFAULT 0,
                reply_count INTEGER NOT NULL DEFAULT 0,
                view_count INTEGER NOT NULL DEFAULT 0,
                last_post_id {$int} DEFAULT NULL,
                last_post_at {$ts} DEFAULT NULL,
                deleted_at {$ts} DEFAULT NULL,
                created_at {$ts} NOT NULL,
                updated_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('posts')} (
                id {$id},
                thread_id {$int} NOT NULL,
                user_id {$int} NOT NULL,
                floor INTEGER NOT NULL,
                is_first {$bool} NOT NULL DEFAULT 0,
                content_md TEXT NOT NULL,
                content_html TEXT NOT NULL,
                render_version INTEGER NOT NULL DEFAULT 1,
                status VARCHAR(16) NOT NULL DEFAULT 'published',
                like_count INTEGER NOT NULL DEFAULT 0,
                edit_count INTEGER NOT NULL DEFAULT 0,
                deleted_at {$ts} DEFAULT NULL,
                deleted_with_thread {$bool} NOT NULL DEFAULT 0,
                created_at {$ts} NOT NULL,
                updated_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('post_revisions')} (
                id {$id},
                post_id {$int} NOT NULL,
                content_md TEXT NOT NULL,
                editor_id {$int} NOT NULL,
                reason VARCHAR(160) DEFAULT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('moderation_actions')} (
                id {$id},
                moderator_id {$int} NOT NULL,
                action VARCHAR(24) NOT NULL,
                target_type VARCHAR(12) NOT NULL,
                target_id {$int} NOT NULL,
                forum_id {$int} DEFAULT NULL,
                reason VARCHAR(255) DEFAULT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('reactions')} (
                id {$id},
                user_id {$int} NOT NULL,
                target_type VARCHAR(12) NOT NULL,
                target_id {$int} NOT NULL,
                type VARCHAR(12) NOT NULL DEFAULT 'like',
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('word_filters')} (
                id {$id},
                word VARCHAR(64) NOT NULL,
                match_type VARCHAR(12) NOT NULL DEFAULT 'contains',
                action VARCHAR(12) NOT NULL DEFAULT 'review',
                replacement VARCHAR(64) DEFAULT NULL,
                is_active {$bool} NOT NULL DEFAULT 1,
                created_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('settings')} (
                id {$id},
                key_name VARCHAR(64) NOT NULL,
                value TEXT DEFAULT NULL,
                updated_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('notifications')} (
                id {$id},
                user_id {$int} NOT NULL,
                type VARCHAR(32) NOT NULL,
                group_key VARCHAR(64) DEFAULT NULL,
                subject_type VARCHAR(16) NOT NULL,
                subject_id {$int} DEFAULT NULL,
                actor_id {$int} DEFAULT NULL,
                read_at {$ts} DEFAULT NULL,
                data TEXT DEFAULT NULL,
                created_at {$ts} NOT NULL,
                updated_at {$ts} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS {$T('audit_logs')} (
                id {$id},
                actor_id {$int} DEFAULT NULL,
                action VARCHAR(48) NOT NULL,
                subject_type VARCHAR(16) DEFAULT NULL,
                subject_id {$int} DEFAULT NULL,
                ip_hash VARCHAR(64) DEFAULT NULL,
                meta TEXT DEFAULT NULL,
                created_at {$ts} NOT NULL
            ){$engine}",
        ];
    }

    /** 独立索引：CREATE [UNIQUE] INDEX IF NOT EXISTS，两库通用（MySQL 忽略 IF NOT EXISTS 需处理） */
    public static function indexes(): void
    {
        $idx = [
            ['users', 'uq_users_username', true, ['username']],
            ['users', 'uq_users_email', true, ['email']],
            ['roles', 'uq_roles_key', true, ['key_name']],
            ['forums', 'uq_forums_slug', true, ['slug']],
            ['forums', 'ix_forums_parent', false, ['parent_id', 'position']],
            ['threads', 'ix_threads_forum', false, ['forum_id', 'is_pinned', 'last_post_at']],
            // 三级置顶后的排序索引。旧索引保留（升级不删，回退安全），排序走这一条。
            ['threads', 'ix_threads_pin', false, ['forum_id', 'pin_scope', 'last_post_at']],
            ['posts', 'uq_posts_floor', true, ['thread_id', 'floor']],
            ['reactions', 'uq_reactions', true, ['user_id', 'target_type', 'target_id', 'type']],
            ['settings', 'uq_settings_key', true, ['key_name']],
            ['notifications', 'ix_notif_user', false, ['user_id', 'read_at', 'id']],
            ['forum_permissions', 'ix_fp_forum', false, ['forum_id', 'permission_key']],
            ['post_revisions', 'ix_rev_post', false, ['post_id']],
        ];
        $isMysql = DB::driver() === 'mysql';
        foreach ($idx as [$table, $name, $unique, $cols]) {
            $realTable = DB::t($table);
            $realName = DB::t($name);
            $colList = implode(',', $cols);
            // MySQL 不支持 CREATE INDEX IF NOT EXISTS，用信息表判断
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

        $names = ['guest' => '游客', 'member' => '会员', 'moderator' => '版主', 'admin' => '管理员', 'founder' => '创始人'];
        foreach (Perm::LEVELS as $key => $level) {
            DB::insertIgnore('roles', [
                'key_name' => $key, 'name' => $names[$key], 'level' => $level, 'created_at' => $now,
            ]);
        }

        // 版块结构：分区（一级）→ 版块（二级），本站不做三级。
        // 新装只给「一个分区 + 一个版块」：版块是站点自己的事，预设一堆用不上的
        // 分类反而要逐个删。站长在后台「版块管理」里改名或继续添加即可。
        // icon 对应 assets/forum-icons/*.svg
        $structure = [
            ['默认分区', 'default-category', '站点默认分区，可在后台改名或增删', [
                ['默认版块', 'default', '站点默认版块，发帖从这里开始', 'chat', []],
            ]],
        ];

        $ensureForum = static function (array $row): int {
            $id = (int) (DB::scalar('SELECT id FROM forums WHERE slug = ?', [$row['slug']]) ?? 0);
            if ($id > 0) return $id;
            DB::insert('forums', $row);
            return (int) DB::scalar('SELECT id FROM forums WHERE slug = ?', [$row['slug']]);
        };

        $pos = 0;
        foreach ($structure as [$catName, $catSlug, $catDesc, $forums]) {
            $pos++;
            $catId = $ensureForum([
                'type' => 'category', 'name' => $catName, 'slug' => $catSlug, 'icon' => null,
                'description' => $catDesc, 'position' => $pos, 'parent_id' => null,
                'status' => 'open', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $fpos = 0;
            foreach ($forums as [$fName, $fSlug, $fDesc, $icon, $subs]) {
                $fpos++;
                $fid = $ensureForum([
                    'type' => 'forum', 'name' => $fName, 'slug' => $fSlug, 'icon' => $icon,
                    'description' => $fDesc, 'position' => $fpos, 'parent_id' => $catId,
                    'status' => 'open', 'created_at' => $now, 'updated_at' => $now,
                ]);
                $spos = 0;
                foreach ($subs as [$sName, $sSlug, $sDesc, $sIcon]) {
                    $spos++;
                    $ensureForum([
                        'type' => 'forum', 'name' => $sName, 'slug' => $sSlug, 'icon' => $sIcon,
                        'description' => $sDesc, 'position' => $spos, 'parent_id' => $fid,
                        'status' => 'open', 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        }

        $defaults = [
            'site.name' => '叙核 NucTalk',
            'site.description' => '一个清爽的中文社区',
            'site.keywords' => '叙核,论坛,社区',
            'post.min_length' => '2',
            'post.max_length' => '10000',
        ];
        $defaults = array_merge($defaults, self::settingDefaults());
        foreach ($defaults as $k => $v) {
            DB::insertIgnore('settings', ['key_name' => $k, 'value' => $v, 'updated_at' => $now]);
        }
    }

    /**
     * 所有「有默认值」的站点设置。
     *
     * 集中在这里的原因：安装时要一次性写入，老库升级时也要补齐新键，
     * 两处共用同一份定义才不会漏。空字符串表示「默认留空、前台不显示」。
     */
    public static function settingDefaults(): array
    {
        return [
            // 站点标识：留空则前台用内置的字标与 favicon.svg
            'site.logo' => '',
            'site.favicon' => '',
            // 展示时区：库里的时间一律 UTC，只在显示时换算（见 Util::local）
            'site.timezone' => 'Asia/Shanghai',
            // 页脚备案信息：留空则前台不输出
            'site.icp' => '',
            'site.police' => '',
            // 帖子类型判定：达到任一条件即视为「热门」
            'thread.hot_replies' => '20',
            'thread.hot_views' => '500',
            // 列表分页：版块内每页主题数 / 主题内每页回复数（5–50，读取统一走 Forum::perPage）
            'threads_per_page' => '20',
            'posts_per_page' => '10',
            // 附件上传
            'upload.enabled' => '1',
            'upload.max_mb' => '8',
            'upload.types' => 'jpg,jpeg,png,gif,webp,pdf,zip,txt,md,doc,docx,xls,xlsx,ppt,pptx',
            // 发件邮箱（找回密码等）
            'mail.enabled' => '0',
            'mail.host' => '',
            'mail.port' => '465',
            'mail.secure' => 'ssl',
            'mail.user' => '',
            'mail.pass' => '',
            'mail.from' => '',
            'mail.from_name' => '',
            // 图片水印
            'watermark.enabled' => '0',
            'watermark.text' => '',
            'watermark.pos' => 'br',
            'watermark.opacity' => '45',
            'watermark.size' => '16',
            'watermark.font' => '',
            // 验证码：登录 / 注册全局开关；发帖验证码已改到各用户组里单独设置
            'captcha.login' => '0',
            'captcha.register' => '0',
            // 是否开放新用户注册。0 = 关闭：注册页直接 403，前台不再显示「注册」入口，
            // 已登录的老用户不受影响（改名、改密码、发帖照常）。
            'register.enabled' => '1',
            // 注册后是否需要验证（邮箱链接 / 管理员审核）；关闭则注册完直接是实习会员
            'register.verify' => '0',
            // 登录保持时长（天）：登录页勾了「记住我」且这里大于 0 时，
            // 浏览器会拿到一个带到期时间的会话 cookie，服务端同时在 sessions.expires_at
            // 记下同一个到期时间。0 = 不管勾不勾，关掉浏览器就失效。
            'site.login_days' => '30',
            // 是否允许未登录访客浏览内容。0 = 禁止（全部挡回登录页）
            'site.guest_browse' => '1',
            // 全站内容审核：1 = 除管理组外，所有新主题与回复都要人工放行后才公开。
            // 与「用户组 → 发帖需审核」「版块 → 本版需审核」是或的关系，任一层开启即生效。
            'site.moderate_all' => '0',
            // 站内公告的版式：slim 细条 / card 内容卡片 / banner 品牌横幅（见 layout.php）
            'site.announcement_style' => 'slim',
            // 顶部导航菜单（JSON）。留空 = 用内置默认菜单（论坛/最新/热门/精华/标签）
            'site.nav_items' => '',
            // 搜索限制：窗口计数（非固定间隔）。游客按 IP + 全站兜底池，会员按用户，版主可豁免
            'search.guest_max' => '5',
            'search.guest_window' => '600',
            'search.member_max' => '30',
            'search.member_window' => '60',
            // 结果上限：同时封住深翻页；关键词上限：超长自动截断
            'search.max_results' => '500',
            'search.max_q_len' => '80',
            'search.mod_exempt' => '1',
            'search.guest_hint' => '游客搜索次数已用完，注册会员可享更高搜索额度',
        ];
    }

    /**
     * 给老库补上后续版本新增的设置键（幂等、按版本短路）。
     * 每次请求只多一次 SELECT，不会反复写库。
     */
    public static function ensureSettingDefaults(): void
    {
        $mark = 'schema.defaults';
        // 每加一批新设置键就把这个数字 +1，升级时才会重新补齐（幂等，只补不覆盖）
        if (self::setting($mark, '') === '12') {
            return;
        }
        $now = gmdate('Y-m-d H:i:s');
        foreach (self::settingDefaults() as $k => $v) {
            DB::insertIgnore('settings', ['key_name' => $k, 'value' => $v, 'updated_at' => $now]);
        }
        self::saveSetting($mark, '12');
    }

    public static function setting(string $key, string $default = ''): string
    {
        $v = DB::scalar('SELECT value FROM settings WHERE key_name = ?', [$key]);
        return ($v === false || $v === null) ? $default : (string) $v;
    }

    public static function saveSetting(string $key, string $value): void
    {
        DB::upsert('settings', ['key_name' => $key, 'value' => $value, 'updated_at' => gmdate('Y-m-d H:i:s')], 'key_name');
    }
}
