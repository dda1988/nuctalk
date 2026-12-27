<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 轻量迁移器：给已安装的老库补齐新增的列与表。
 *
 * 设计约束：
 *  - 不用 migration 文件目录，全部写在代码里，零依赖、可重复执行
 *  - 补列前先探测是否已存在，新装库不会被重复 ALTER
 *  - 补表复用 Schema / SchemaExtra 的 DDL（都是 IF NOT EXISTS）
 *  - 版本号记在 schema_versions，落后才执行，正常请求只多一次 SELECT
 */
final class Migrator
{
    /** 当前结构版本；新增列/表时同步 +1 并写入 steps() */
    public const VERSION = '3.8.0';

    /** 本次请求的结构是否已经补齐（Auth 据此决定能不能把会话放进数据库） */
    private static bool $ready = false;

    public static function ready(): bool
    {
        return self::$ready;
    }

    public static function run(): void
    {
        $current = self::currentVersion();
        if ($current === null) {
            return; // 还没安装，交给安装向导
        }
        if ($current === '' || version_compare($current, self::VERSION, '<')) {
            // 1. 补列
            foreach (self::columns() as [$table, $column, $definition]) {
                self::addColumn($table, $column, $definition);
            }

            // 1.1 3.8.0：老库里与主题删除时间相同的楼层视为「随主题删除」，一次性回填。
            //     新装库没有老数据，这条 UPDATE 只是空跑；放在补列之后、结构写入版本之前。
            if (version_compare($current, '3.8.0', '<')) {
                DB::run('UPDATE posts SET deleted_with_thread = 1 WHERE deleted_at IS NOT NULL
                         AND deleted_at = (SELECT t.deleted_at FROM threads t WHERE t.id = thread_id)');
            }

            // 2. 补表与索引（DDL 全部幂等）
            SchemaExtra::install();

            // 2.1 0.13.7：发帖验证码只对会员档（实习/正式）有效。
            //     游客/等待验证不能发帖，版主及以上始终豁免，老库里残留的 1 会让人误会，统一归零。
            DB::run("UPDATE user_groups SET captcha_post = 0 WHERE tier <> 'member'");

            // 2.2 0.13.9：实习会员默认需要验证码。
            //     只跑一次（用设置标记记住）：站长之后在用户组里关掉，升级时不会被重新打开。
            if (Schema::setting('group.captcha.intern_seeded', '') !== '1') {
                DB::run("UPDATE user_groups SET captcha_post = 1 WHERE slug = 'intern'");
                Schema::saveSetting('group.captcha.intern_seeded', '1');
            }

            // 3. 版块层级扁平化：本站只做「分区 → 版块」两级，
            //    老库里挂在版块下面的第三级一律提到它所属的分区下。
            self::flattenForums();

            // 4. 用户组/权限模型升级：补默认组（实习会员、创始人）、
            //    把最早的管理员提升为创始人、给老用户补 group_id、写初始组权限。
            \App\Group::upgrade();

            // 4.5 3.5.0 三项功能（三级置顶 / 移动申请 / 处罚三档）的一次性数据搬运。
            //     必须放在补列与 SchemaExtra::install 之后，且全部幂等。
            self::upgradePinScopes();
            self::upgradeLegacyBans();
            self::cleanupModeratorBanPerm();

            // 5. 记录版本
            DB::insertIgnore('schema_versions', [
                'version' => self::VERSION,
                'applied_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }

        // 结构已补齐（或本来就是最新版）：sessions 表具备 data 列，
        // Auth 可以把会话数据放进数据库，不再依赖宿主机的会话文件。
        self::$ready = true;

        // 4. 补齐后续版本新增的设置键（内部有版本短路，正常只多一次 SELECT）
        Schema::ensureSettingDefaults();

        // 4.1 标题存储格式升级：0.13.x 及更早版本在入库前就做了 HTML 转义，
        //     视图又转义一次，标题里的 & < > 会显示成 &amp; / &lt;。
        //     现在改为「原样入库、输出转义」，老数据在这里一次性解码还原。
        self::unescapeLegacyTitles();

        // 4.2 标签使用数一次性重算（0.15.11）：早期只加不减，标签页的数字比实际虚高。
        self::recountTagUsage();

        // 4.3 标签 slug 修复（1.2.1）：中文标签曾生成空串或「-xxxxxx」，一次性改为规范值。
        self::repairTagSlugs();

        // 5. 附件 / 头像目录：老站升级后也要有，后台的可写性检查才准
        foreach (['uploads', 'avatars', 'branding', 'logs'] as $sub) {
            $dir = NUCTALK_DATA . '/' . $sub;
            if (! is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }
        }

        // 6. data/ 防直读：老站升级时补上 Apache 拒绝规则与占位首页。
        //    全新包已经带这两个文件，这里只补缺失的（不覆盖站长自己改过的版本）。
        self::ensureDataGuards();
    }

    /**
     * 确保 data/ 目录不能被浏览器直接读取。
     * SQLite 数据库、config.php（含数据库密码）、上传附件、日志都在这里，
     * 没有这道防护时任何人访问 /data 下的文件名就能把整站数据拖走
     * （0.15.13 起库文件名随机，但随机只是让人猜不中，挡不住列目录）。
     * 注意：.htaccess 与 web.config 只对 Apache / IIS 生效，
     * Nginx / Caddy 必须在服务器配置里 deny，见 INSTALL.txt「Web 服务器防护」。
     */
    private static function ensureDataGuards(): void
    {
        $ht = NUCTALK_DATA . '/.htaccess';
        if (! is_file($ht)) {
            @file_put_contents($ht, "# 禁止从浏览器直接访问 data/ 下的任何文件\n"
                . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
        }
        $idx = NUCTALK_DATA . '/index.html';
        if (! is_file($idx)) {
            @file_put_contents($idx, "<!DOCTYPE html>\n<html lang=\"zh-CN\"><head><meta charset=\"utf-8\"><title>403</title></head>"
                . "<body><p>禁止访问。</p></body></html>\n");
        }
        // IIS：没有 .htaccess，用 web.config 达到同样效果
        $iis = NUCTALK_DATA . '/web.config';
        if (! is_file($iis)) {
            @file_put_contents($iis, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
                . "<configuration>\n"
                . "  <system.webServer>\n"
                . "    <security>\n"
                . "      <authorization>\n"
                . "        <remove users=\"*\" roles=\"\" verbs=\"\" />\n"
                . "        <add accessType=\"Deny\" users=\"*\" />\n"
                . "      </authorization>\n"
                . "    </security>\n"
                . "  </system.webServer>\n"
                . "</configuration>\n");
        }
    }

    /**
     * 把三级版块拉平成两级。
     * 幂等：只需要把「父级本身也是版块」的那一层的 parent_id 改成父级的分区。
     */
    private static function flattenForums(): void
    {
        $rows = DB::all('SELECT id, type, parent_id FROM forums');
        $byId = [];
        foreach ($rows as $r) {
            $byId[(int) $r['id']] = $r;
        }
        foreach ($rows as $r) {
            $pid = (int) ($r['parent_id'] ?? 0);
            if ($pid === 0 || ($r['type'] ?? 'forum') !== 'forum') {
                continue;
            }
            $parent = $byId[$pid] ?? null;
            if ($parent === null) {
                DB::run('UPDATE forums SET parent_id = NULL WHERE id = ?', [(int) $r['id']]);
                continue;
            }
            if ($parent['type'] !== 'category') {
                $grand = (int) ($parent['parent_id'] ?? 0);
                $target = ($byId[$grand]['type'] ?? '') === 'category' ? $grand : null;
                DB::run('UPDATE forums SET parent_id = ? WHERE id = ?', [$target, (int) $r['id']]);
            }
        }
    }

    /**
     * 3.5.0：老置顶帖迁移为「本版置顶」。
     *
     * 旧模型只有一个 is_pinned 布尔，语义就是「在所属版块内置顶」。若升级后一律当成
     * 全站置顶，老站所有置顶帖会一夜之间占满首页——所以默认落到 pin_scope='forum'。
     * is_pinned 保留为投影（不归零），老主题/插件读它仍然正确。
     * 幂等：只处理 pin_scope 还是 'none' 而 is_pinned=1 的行。
     */
    private static function upgradePinScopes(): void
    {
        try {
            DB::run("UPDATE threads SET pin_scope = 'forum' WHERE is_pinned = 1 AND pin_scope = 'none'");
            DB::run("UPDATE threads SET is_pinned = 0 WHERE pin_scope = 'none' AND is_pinned <> 0");
        } catch (\Throwable $e) {
            return; // 列还没补上（极早期库），下次请求再试
        }
    }

    /**
     * 3.5.0：把老的 users.status='banned' 补成一条永久 ban 记录。
     *
     * 升级前封禁没有原因、没有期限、没有操作人，后台看不出所以然。补的记录
     * created_by=0、reason 标注「历史封禁」，管理员可在处罚面板里解除或改成有期限。
     * 幂等：该用户已有生效中的 ban 记录就跳过。
     */
    private static function upgradeLegacyBans(): void
    {
        try {
            $rows = DB::all("SELECT u.id, u.status FROM users u
                             WHERE u.status = 'banned'
                               AND NOT EXISTS (
                                   SELECT 1 FROM bans b
                                   WHERE b.user_id = u.id AND b.type = 'ban'
                                     AND b.is_active = 1 AND b.revoked_at IS NULL
                               )");
            $now = gmdate('Y-m-d H:i:s');
            foreach ($rows as $r) {
                DB::insert('bans', [
                    'user_id'    => (int) $r['id'],
                    'reason'     => '历史封禁（升级前，未记录原因）',
                    'expires_at' => null,
                    'is_active'  => 1,
                    'created_by' => 0,
                    'created_at' => $now,
                    'type'       => 'ban',
                    'scope_type' => 'site',
                    'scope_id'   => null,
                    'days'       => null,
                    // 标记来源，日后能一眼分清「升级前就封着的」和「升级后下的处罚」：
                    // 前者没有期限也没有操作人，不该被当成一次可追责的处罚
                    'source'     => 'legacy',
                ]);
            }
        } catch (\Throwable $e) {
            return;
        }
    }

    /**
     * 3.5.0：清掉「版主可封禁」的残留授权行。
     *
     * user.ban 档位从 moderator 提到 admin 后，老库里若曾为 moderator 角色
     * 在某版块显式 allow 过 user.ban，那行不会再被读到（档位不够），但留着会让
     * 站长在版块权限页里误以为版主还有封禁权。
     */
    private static function cleanupModeratorBanPerm(): void
    {
        try {
            DB::run("DELETE FROM forum_permissions
                     WHERE subject_type = 'role' AND subject_id = 'moderator' AND permission_key = 'user.ban'");
        } catch (\Throwable $e) {
            return;
        }
    }

    /** @return array<int, array{0:string,1:string,2:string}> */
    private static function columns(): array
    {
        return [
            ['forums', 'icon', 'VARCHAR(32) DEFAULT NULL'],
            ['user_profiles', 'gender', 'VARCHAR(8) DEFAULT NULL'],
            ['user_profiles', 'website', 'VARCHAR(120) DEFAULT NULL'],
            ['user_profiles', 'wechat', 'VARCHAR(64) DEFAULT NULL'],
            ['user_profiles', 'qq', 'VARCHAR(32) DEFAULT NULL'],
            ['threads', 'highlight', 'VARCHAR(16) DEFAULT NULL'],
            // 3.1.0：二次验证密码（登录时第二道口令）
            ['users', 'second_password', 'VARCHAR(255) DEFAULT NULL'],
            ['users', 'second_password_enabled', DB::driver() === 'mysql' ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
            // 3.3.0：用户组归属 + 组级发帖验证码
            ['users', 'group_id', 'BIGINT DEFAULT NULL'],
            ['user_groups', 'captcha_post', DB::driver() === 'mysql' ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
            // 3.3.1：实习会员按发帖数自动转正（满 N 帖 → 指定组）
            ['user_groups', 'promote_posts', 'INTEGER NOT NULL DEFAULT 0'],
            ['user_groups', 'promote_to', 'VARCHAR(32) DEFAULT NULL'],
            // 3.3.3：主题标题加粗开关 + 帖内资料展示开关（性别/签名/联系方式）
            ['threads', 'title_bold', DB::driver() === 'mysql' ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
            ['user_profiles', 'show_gender', DB::driver() === 'mysql' ? 'TINYINT(1) NOT NULL DEFAULT 1' : 'INTEGER NOT NULL DEFAULT 1'],
            ['user_profiles', 'show_signature', DB::driver() === 'mysql' ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
            ['user_profiles', 'show_contact', DB::driver() === 'mysql' ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
            // 3.3.4：三级内容审核（版块本版审核 / 用户组发帖审核 / 全站审核走 settings）
            ['forums', 'moderate', DB::driver() === 'mysql' ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
            ['user_groups', 'moderate_post', DB::driver() === 'mysql' ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
            // 3.3.5：个人主页「收藏」也纳入隐私设置（默认不公开）
            ['user_profiles', 'show_favorites', DB::driver() === 'mysql' ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
            // 3.3.6：「记住我」的到期时间。老库已有的会话一律留 NULL，
            // 等于保持原来的行为（浏览器会话 / 服务端 30 天活跃清理），不会把已登录的人踢掉。
            ['sessions', 'expires_at', DB::driver() === 'mysql' ? 'DATETIME DEFAULT NULL' : 'TEXT DEFAULT NULL'],
            // 3.3.7：会话数据本身也入库。宿主机 cron 会按 php.ini 的 1440 秒清理会话文件，
            // 我们 ini_set 的一年对它无效 —— 这就是 0.15.4「记住我 30 天」实测掉线的原因。
            ['sessions', 'data', 'TEXT'],
            // 3.3.8：分区下的版块可横向排列（0/1 = 单列明细，2/3/4 = 网格列数）
            ['forums', 'cols', 'INTEGER NOT NULL DEFAULT 0'],
            // 3.4.0：后台建的号、被管理员重置过密码的号，登录后必须先改密码。
            //     老库默认 0，升级不会把已登录的人挡在新页面上。
            ['users', 'must_change_pw', DB::driver() === 'mysql' ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
            // 3.5.0：三级置顶。老库先补列，再由 upgradePinScopes() 把 is_pinned=1 迁成「本版置顶」。
            ['threads', 'pin_scope', "VARCHAR(8) NOT NULL DEFAULT 'none'"],
            ['threads', 'pin_forum_id', 'BIGINT DEFAULT NULL'],
            // 3.5.0：处罚表（bans）扩列。新装库的 DDL 已含，这里只补老库。
            ['bans', 'type', "VARCHAR(12) NOT NULL DEFAULT 'ban'"],
            ['bans', 'scope_type', "VARCHAR(8) NOT NULL DEFAULT 'site'"],
            ['bans', 'scope_id', 'BIGINT DEFAULT NULL'],
            ['bans', 'days', 'INTEGER DEFAULT NULL'],
            ['bans', 'revoked_at', DB::driver() === 'mysql' ? 'DATETIME DEFAULT NULL' : 'TEXT DEFAULT NULL'],
            ['bans', 'revoked_by', 'BIGINT DEFAULT NULL'],
            ['bans', 'revoke_reason', 'VARCHAR(255) DEFAULT NULL'],
            ['bans', 'source', "VARCHAR(12) NOT NULL DEFAULT 'manual'"],
            ['bans', 'source_id', 'BIGINT DEFAULT NULL'],
            // 3.6.0：附件「展示版」（长边压到 1920、重编码成 WebP/JPEG）。
            //     原图不动，opt_* 全为空就表示这张图没有展示版，回放原图即可 ——
            //     所以老库补列后行为与升级前完全一致，不需要数据搬运。
            ['attachments', 'opt_key', 'VARCHAR(128) DEFAULT NULL'],
            ['attachments', 'opt_mime', 'VARCHAR(128) DEFAULT NULL'],
            ['attachments', 'opt_size', 'BIGINT DEFAULT NULL'],
            ['attachments', 'opt_width', 'INTEGER DEFAULT NULL'],
            ['attachments', 'opt_height', 'INTEGER DEFAULT NULL'],
            // 3.7.0：对象存储（图床）。五列全空 = 与升级前完全一致，读写都还在本地；
            //     所以老库补完列不会有任何可见变化，要等站长在插件页里开启策略才生效。
            ['attachments', 'storage_driver', 'VARCHAR(16) DEFAULT NULL'],
            ['attachments', 'remote_key', 'VARCHAR(191) DEFAULT NULL'],
            ['attachments', 'remote_opt_key', 'VARCHAR(191) DEFAULT NULL'],
            ['attachments', 'remote_state', 'VARCHAR(12) DEFAULT NULL'],
            ['attachments', 'remote_at', DB::driver() === 'mysql' ? 'DATETIME DEFAULT NULL' : 'TEXT DEFAULT NULL'],
            // 3.8.0：回收站精确恢复。1 = 随主题一起被删（恢复主题时带回）；
            //     0 = 单独删除的楼层（恢复主题时保持删除）。不再靠同秒时间戳判断——
            //     同一秒里先单独删楼层、再删整条主题会把两条混在一起。
            ['posts', 'deleted_with_thread', DB::driver() === 'mysql' ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
        ];
    }

    /**
     * 把老库里「入库前已转义」的主题标题还原成原文，只跑一次。
     *
     * 判定依据：老版本 cleanTitle() 对标题做了 htmlspecialchars，所以库里凡是含
     * &amp; / &lt; / &gt; / &quot; / &#039; 的标题都是被转义过的；解码一次即可。
     * 用设置标记记住，避免升级两次把用户自己输入的「&amp;」也解掉。
     */
    private static function unescapeLegacyTitles(): void
    {
        if (Schema::setting('migrate.title_raw', '') === '1') {
            return;
        }
        try {
            foreach (DB::all('SELECT id, title FROM threads') as $row) {
                $raw = html_entity_decode((string) $row['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ($raw !== (string) $row['title']) {
                    DB::run('UPDATE threads SET title = ? WHERE id = ?', [$raw, (int) $row['id']]);
                }
            }
        } catch (\Throwable $e) {
            // 数据迁移失败不应阻断升级；下次请求会再试（标记还没写）
            return;
        }
        Schema::saveSetting('migrate.title_raw', '1');
    }

    /**
     * 标签使用数一次性重算（0.15.11）。
     *
     * 早期 syncTags() 只在插入标签时 use_count + 1，换标签、删主题都从不回落，
     * 标签页与侧栏的数字于是越用越虚。这里按 tag_thread 的真实行数重算一遍，
     * 之后由 Feature::recountTags() 继续维护，所以只跑一次。
     */
    private static function recountTagUsage(): void
    {
        if (Schema::setting('tag.count_recounted', '') === '1') {
            return;
        }
        try {
            DB::run('UPDATE tags AS tg SET use_count = (SELECT COUNT(*) FROM tag_thread tt WHERE tt.tag_id = tg.id)');
        } catch (\Throwable $e) {
            return; // 标签表还没建（极早版本的库）：标记不写，下次请求再试
        }
        Schema::saveSetting('tag.count_recounted', '1');
    }

    /**
     * 标签 slug 一次性修复（1.2.1）。
     *
     * 老版 slug() 先把中文替换成「-」再 trim，于是「安装」落库是空串、
     * 「配置」这类撞名后补成「-224e2c」。路由用 id，不影响访问，但数据是脏的。
     * 这里只动这两类不规范值（空串 / 以 - 开头），其他 slug 保持不变，
     * 免得把已被外部引用的地址改掉。跑一次写标记。
     */
    private static function repairTagSlugs(): void
    {
        if (Schema::setting('tag.slug_repaired', '') === '1') {
            return;
        }
        try {
            $rows = DB::all("SELECT id, name, slug FROM tags WHERE slug = '' OR slug LIKE '-%'");
        } catch (\Throwable $e) {
            return; // 标签表还没建：标记不写，下次请求再试
        }
        foreach ($rows as $row) {
            $rest = trim((string) $row['slug'], '-');
            $slug = $rest === '' ? 'tag-' . substr(md5((string) $row['name']), 0, 8) : 'tag-' . $rest;
            // 目标 slug 已被别的标签占用时退到完整哈希，绝不覆盖别人
            if (DB::scalar('SELECT id FROM tags WHERE slug = ? AND id <> ?', [$slug, (int) $row['id']])) {
                $slug = 'tag-' . md5((string) $row['name']);
            }
            DB::run('UPDATE tags SET slug = ? WHERE id = ?', [$slug, (int) $row['id']]);
        }
        Schema::saveSetting('tag.slug_repaired', '1');
    }

    /**
     * 单独补齐会话表（建表 + 两个后加的列），供「登录设备」页在查询失败时自愈。
     *
     * 正常路径由 run() 处理；这里只兜底「schema_versions 已记成最新、但表/列其实缺失」
     * 的情况（迁移中途被打断、手动删过表等）。全部幂等，失败也不抛。
     */
    public static function ensureSessions(): void
    {
        try {
            SchemaExtra::install();  // CREATE TABLE IF NOT EXISTS sessions + 索引 + 默认数据
            self::addColumn('sessions', 'expires_at', DB::driver() === 'mysql' ? 'DATETIME DEFAULT NULL' : 'TEXT DEFAULT NULL');
            self::addColumn('sessions', 'data', 'TEXT');
        } catch (\Throwable $e) {
            // 修不好就算了，页面会退化成空列表
        }
    }

    private static function currentVersion(): ?string
    {
        try {
            return (string) (DB::scalar('SELECT version FROM schema_versions ORDER BY id DESC LIMIT 1') ?? '');
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function addColumn(string $table, string $column, string $definition): void
    {
        $real = DB::t($table);
        if (self::hasColumn($real, $column)) {
            return;
        }
        DB::pdo()->exec('ALTER TABLE `' . $real . '` ADD COLUMN `' . $column . '` ' . $definition);
    }

    private static function hasColumn(string $table, string $column): bool
    {
        if (DB::driver() === 'mysql') {
            return (bool) DB::scalar(
                'SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
                [$table, $column]
            );
        }
        foreach (DB::all('PRAGMA table_info(`' . $table . '`)') as $row) {
            if ((string) ($row['name'] ?? '') === $column) {
                return true;
            }
        }
        return false;
    }
}
