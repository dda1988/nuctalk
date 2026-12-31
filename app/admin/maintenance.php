<?php

declare(strict_types=1);

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

use Core\Auth;
use Core\DB;
use Core\Perm;
use Core\Util;



/** 维护工具：计数重算、搜索词重建、备份下载、清理孤儿 */
function adminMaintenance(?array $me, $view): void
{
    adminGuard($me, 'admin.maintenance');
    $result = null;
    if (Util::isPost()) {
        $task = (string) Util::post('task', '');
        try {
            if ($task === 'recount') {
                // 一律给被更新的表起别名：配置表前缀后 SQL 会被重写成 UPDATE nt_threads，
                // 子查询里继续写裸名 threads.id 会报 unknown column（SQLite/MySQL 同）。
                // 口径与 Forum::syncForumCounts()/syncUserCounts()/recountReplies() 保持一致，
                // 否则「点一次重算数字就变」：版块只算已发布内容，用户只算未进回收站的内容。
                // reply_count 只算回复，不含首帖（首帖不是「回复」），否则重算后每帖都多 1
                DB::run('UPDATE threads AS th SET reply_count = (SELECT COUNT(*) FROM posts p WHERE p.thread_id = th.id AND p.deleted_at IS NULL AND p.status="published" AND p.is_first = 0)');
                DB::run("UPDATE forums AS f SET thread_count = (SELECT COUNT(*) FROM threads t WHERE t.forum_id = f.id AND t.deleted_at IS NULL AND t.status='published')");
                DB::run("UPDATE forums AS f SET post_count = (SELECT COUNT(*) FROM posts p JOIN threads t ON t.id=p.thread_id WHERE t.forum_id = f.id AND t.deleted_at IS NULL AND t.status='published' AND p.deleted_at IS NULL AND p.status='published')");
                DB::run('UPDATE users AS u SET thread_count = (SELECT COUNT(*) FROM threads t WHERE t.user_id = u.id AND t.deleted_at IS NULL)');
                DB::run('UPDATE users AS u SET post_count = (SELECT COUNT(*) FROM posts p WHERE p.user_id = u.id AND p.deleted_at IS NULL)');
                $result = '计数已全量重算';
            } elseif ($task === 'reindex') {
                DB::run('DELETE FROM search_terms');
                $now = gmdate('Y-m-d H:i:s');
                foreach (DB::all('SELECT id, content_md FROM posts WHERE deleted_at IS NULL') as $p) {
                    $words = preg_split('/[^\x{4e00}-\x{9fa5}a-zA-Z0-9]+/u', mb_strtolower($p['content_md']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    foreach (array_slice(array_unique($words), 0, 200) as $w) {
                        if (mb_strlen($w) < 2) continue;
                        DB::insertIgnore('search_terms', ['post_id' => $p['id'], 'term' => mb_substr($w, 0, 64), 'created_at' => $now]);
                    }
                }
                $result = '搜索词索引已重建';
            } elseif ($task === 'cleanup') {
                DB::run('DELETE FROM drafts WHERE updated_at < ?', [gmdate('Y-m-d H:i:s', time() - 7 * 86400)]);
                DB::run('DELETE FROM password_reset_tokens WHERE expires_at < ?', [gmdate('Y-m-d H:i:s')]);
                DB::run('DELETE FROM sessions WHERE last_active_at < ?', [gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
                $locks = \Core\SessionStore::pruneLocks();
                $result = '过期数据已清理' . ($locks > 0 ? '，并清掉 ' . $locks . ' 个会话锁文件' : '');
            } elseif ($task === 'orphans') {
                $r = \App\Attachment::cleanOrphans();
                $result = '孤立附件：删除记录 ' . $r['rows'] . ' 条，删除文件 ' . $r['files']
                    . ' 个，释放 ' . \App\Attachment::formatSize($r['freed']);
            } elseif ($task === 'optimize_batch') {
                // 存量图片补展示版：一次只跑一小批，跑完告诉还剩多少
                $r = \App\Attachment::optimizeExisting(30);
                if ($r['done'] === 0 && $r['skip'] === 0 && $r['fail'] === 0) {
                    $result = $r['left'] > 0
                        ? '没有可处理的图片（剩余 ' . $r['left'] . ' 张，可能是缺少 GD 或图已丢失）'
                        : '全部图片都已处理，没有需要补的';
                } else {
                    $result = '本批处理 ' . ($r['done'] + $r['skip']) . ' 张：生成展示版 ' . $r['done']
                        . '，跳过 ' . $r['skip'] . '，失败 ' . $r['fail'];
                    $result .= $r['left'] > 0
                        ? '；还剩 ' . $r['left'] . ' 张，请继续点击「优化下一批」'
                        : '；已全部处理完毕';
                }
            } elseif ($task === 'optimize_clear') {
                $r = \App\Attachment::clearOptimized();
                $result = '已清除展示版 ' . $r['files'] . ' 个文件，释放 '
                    . \App\Attachment::formatSize($r['freed'])
                    . '。原图未受影响，前台已恢复使用原图。';
            } elseif ($task === 'cache') {
                $n = 0;
                foreach ((array) glob(NUCTALK_DATA . '/cache/*') as $f) {
                    if (is_file($f) && @unlink($f)) $n++;
                }
                if (function_exists('opcache_reset') && @opcache_reset()) {
                    $result = '缓存文件已清空（' . $n . ' 个），OPcache 已重置';
                } else {
                    $result = '缓存文件已清空（' . $n . ' 个）';
                }
            } elseif ($task === 'backup_create' || $task === 'backup') {
                // task=backup 是旧书签/旧脚本的入口，保留兼容：以前只对 SQLite 做快照，
                // 现在统一生成「数据库 + 附件」完整备份包。
                $b = \App\Backup::create();
                $result = '已生成完整备份 ' . $b['name']
                    . '（总 ' . \App\Attachment::formatSize((int) $b['size'])
                    . '，数据库 ' . \App\Attachment::formatSize((int) $b['db_size'])
                    . '，附件 ' . (int) $b['att_count'] . ' 个 / ' . \App\Attachment::formatSize((int) $b['att_bytes'])
                    . '）。请下载到本地后删除服务器副本。';
                \App\User::audit((int) $me['id'], 'backup.create', 'backup', 0);
            } elseif ($task === 'backup_verify') {
                $id = (string) Util::post('id', '');
                $v = \App\Backup::verify($id);
                $result = ($v['ok'] ? '校验通过：' : '校验失败：') . $v['message'];
                \App\User::audit((int) $me['id'], 'backup.verify', 'backup', 0);
            } elseif ($task === 'backup_delete') {
                $id = (string) Util::post('id', '');
                \App\Backup::delete($id);
                $result = '备份已删除：' . $id;
                \App\User::audit((int) $me['id'], 'backup.delete', 'backup', 0);
            } elseif ($task === 'backup_download') {
                $id = (string) Util::post('id', '');
                \App\User::audit((int) $me['id'], 'backup.download', 'backup', 0);
                // 校验通过后直接输出 ZIP 流并 exit，不再渲染页面
                \App\Backup::download($id);
            } elseif ($task === 'vacuum') {
                if (DB::driver() !== 'sqlite') {
                    $result = 'MySQL/MariaDB 请使用 OPTIMIZE TABLE，本工具只对 SQLite 执行 VACUUM。';
                } else {
                    DB::pdo()->exec('VACUUM');
                    $result = '数据库已整理（VACUUM），碎片空间已回收';
                }
            } elseif ($task === 'mode_on' || $task === 'mode_off') {
                \Core\Schema::saveSetting('site.maintenance', $task === 'mode_on' ? '1' : '0');
                $result = $task === 'mode_on'
                    ? '已开启维护模式：普通用户看到维护页，管理员仍可正常访问'
                    : '已关闭维护模式，站点恢复对外访问';
            }
            // backup.* 分支已各自记过审计，避免同一次操作写两条
            if (! str_starts_with($task, 'backup')) {
                \App\User::audit((int) $me['id'], 'maintenance.' . $task, null, null);
            }
        } catch (\Throwable $e) {
            $result = '操作失败：' . $e->getMessage();
        }
    }
    $env = [
        'PHP 版本' => PHP_VERSION,
        '数据库驱动' => \Core\DB::driver() === 'mysql' ? 'MySQL/MariaDB' : 'SQLite',
        'PDO 扩展' => \Core\Env::has('pdo_mysql') || extension_loaded('PDO') ? '已启用' : '未启用',
        'mbstring' => extension_loaded('mbstring') ? '已启用' : '未启用',
        // 图片相关：没有 GD 时验证码自动降级、头像按原图保存、水印不可用
        'GD 扩展' => \Core\Env::has('imagecreatetruecolor') ? '已启用' : '未启用（验证码降级为算术题）',
        '中文字体' => \Core\Env::has('imagecreatetruecolor')
            ? (\Core\Watermark::font() ?? '未找到（水印降级为角标）')
            : '未启用 GD，跳过',
        '上传目录' => \Core\Env::writable(NUCTALK_DATA) ? '可写' : '不可写（上传会失败）',
        '邮件服务' => \Core\Mailer::configured() ? '已配置' : '未配置（找回密码不发信）',
        '上传限制' => \Core\Env::ini('upload_max_filesize', '未知') . ' / 表单 ' . \Core\Env::ini('post_max_size', '未知'),
        '执行超时' => (int) \Core\Env::ini('max_execution_time', '0') <= 0
            ? '不限制'
            : \Core\Env::ini('max_execution_time', '未知') . 's',
        'open_basedir' => \Core\Env::ini('open_basedir', '') === '' ? '未启用' : \Core\Env::ini('open_basedir'),
        '维护模式' => \Core\Schema::setting('site.maintenance', '0') === '1' ? '开启中' : '关闭',
    ];
    $checks = \Core\Env::uploadChecks();
    $missing = \Core\Env::missingFiles();
    $recentErrors = \Core\Env::recentLog(8);
    $counts = [
        '主题' => (int) DB::scalar('SELECT COUNT(*) FROM threads'),
        '帖子' => (int) DB::scalar('SELECT COUNT(*) FROM posts'),
        '用户' => (int) DB::scalar('SELECT COUNT(*) FROM users'),
        '举报' => (int) DB::scalar('SELECT COUNT(*) FROM reports WHERE status="pending"'),
        '待审' => (int) DB::scalar('SELECT COUNT(*) FROM posts WHERE status="pending"'),
    ];
    $att = \App\Attachment::stats();
    $backups = \App\Backup::list();
    $backupTotal = 0;
    foreach ($backups as $b) {
        $backupTotal += (int) $b['size'];
    }
    // 一键恢复的入口数据：权限、最近恢复记录、收件目录清单
    $canRestore = \Core\Perm::can($me, 'system.restore');
    $restoreHistory = \App\Restore::history();
    $restoreInbox = $canRestore ? \App\Restore::inboxFiles() : [];
    $view->adminPage(
        'admin/maintenance',
        compact('result', 'env', 'counts', 'att', 'backups', 'backupTotal', 'checks', 'missing', 'recentErrors',
            'canRestore', 'restoreHistory', 'restoreInbox'),
        '维护工具'
    );
}
