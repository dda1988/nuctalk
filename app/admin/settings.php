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
use Core\Theme;
use Core\Plugin;
use Core\Upgrader;
use Core\ExtensionInstall;



function adminSettings(?array $me, $view): void
{
    adminGuard($me, 'admin.settings');
    $mailResult = null;
    if (Util::isPost()) {
        $act = (string) Util::post('act', 'save');
        if ($act === 'mailtest') {
            // 只发测试信，不改其他设置（放在同一个表单里，用 act 区分）
            [$ok, $msg] = \Core\Mailer::test(trim((string) Util::post('test_to', '')));
            $mailResult = ['ok' => $ok, 'msg' => $msg];
        } elseif ($act === 'brand') {
            // Logo / favicon 单独提交：图片上传不能和设置表单共用一个 POST
            $kind = Util::post('kind', 'logo') === 'favicon' ? 'favicon' : 'logo';
            try {
                if (Util::post('op', 'upload') === 'clear') {
                    \Core\Branding::remove($kind);
                    \Core\Schema::saveSetting('site.' . $kind, '');
                    Util::flash($kind === 'logo' ? '已恢复默认站点标识' : '已恢复默认 favicon');
                } else {
                    $key = \Core\Branding::store($_FILES['brand_file'] ?? [], $kind);
                    \Core\Schema::saveSetting('site.' . $kind, $key);
                    \App\User::audit((int) $me['id'], 'settings.brand.' . $kind, null, null);
                    Util::flash($kind === 'logo' ? 'Logo 已更新' : 'favicon 已更新');
                }
            } catch (\Throwable $e) {
                Util::flash($e->getMessage(), 'err');
            }
            Util::redirect('index.php?r=admin.settings');
        } else {
            // 纯文本项：留空就存空串（前台按「空则不显示」处理）
            $map = [
                'site_name' => 'site.name',
                'site_description' => 'site.description',
                'site_keywords' => 'site.keywords',
                'site_icp' => 'site.icp',
                'site_police' => 'site.police',
                'post_min_length' => 'post.min_length',
                'post_max_length' => 'post.max_length',
                'thread_hot_replies' => 'thread.hot_replies',
                'thread_hot_views' => 'thread.hot_views',
                'site_theme' => 'site.theme',
                'site_announcement' => 'site.announcement',
                'site_maintenance_note' => 'site.maintenance_note',
                'site_footer' => 'site.footer',
                'upload_max_mb' => 'upload.max_mb',
                'upload_daily_mb' => 'upload.daily_mb',
                'upload_types' => 'upload.types',
                'upload_optimize_edge' => 'upload.optimize_edge',
                'upload_optimize_quality' => 'upload.optimize_quality',
                'mail_host' => 'mail.host',
                'mail_port' => 'mail.port',
                'mail_secure' => 'mail.secure',
                'mail_user' => 'mail.user',
                'mail_pass' => 'mail.pass',
                'mail_from' => 'mail.from',
                'mail_from_name' => 'mail.from_name',
                'watermark_text' => 'watermark.text',
                'watermark_pos' => 'watermark.pos',
                'watermark_opacity' => 'watermark.opacity',
                'watermark_size' => 'watermark.size',
                'watermark_font' => 'watermark.font',
                'search_guest_hint' => 'search.guest_hint',
            ];
            foreach ($map as $field => $key) {
                if (isset($_POST[$field])) {
                    \Core\Schema::saveSetting($key, trim((string) $_POST[$field]));
                }
            }
            // 站点时区只接受 PHP 认识的时区名：填错会让 DateTimeZone 抛异常、整页打不开，
            // 非法值直接忽略（保留旧值）比存进去安全。
            if (isset($_POST['site_timezone'])) {
                $tzValue = trim((string) $_POST['site_timezone']);
                if ($tzValue !== '' && in_array($tzValue, timezone_identifiers_list(), true)) {
                    \Core\Schema::saveSetting('site.timezone', $tzValue);
                }
            }
            // 公告版式：只认三种，非法值退回默认（老页面提交时没有这个字段也不会被打乱）
            if (isset($_POST['site_announcement_style'])) {
                $style = (string) $_POST['site_announcement_style'];
                if (! in_array($style, ['slim', 'card', 'banner'], true)) {
                    $style = 'slim';
                }
                \Core\Schema::saveSetting('site.announcement_style', $style);
            }
            // 开关类：勾选为 1，不勾为 0
            $bools = [
                'upload_enabled' => 'upload.enabled',
                'upload_optimize' => 'upload.optimize',
                'mail_enabled' => 'mail.enabled',
                'watermark_enabled' => 'watermark.enabled',
                'captcha_login' => 'captcha.login',
                'captcha_register' => 'captcha.register',
                // 注册后是否要验证（邮箱链接或管理员审核）。关掉即注册完直接是实习会员。
                'register_verify' => 'register.verify',
                // 是否开放新用户注册。不勾 = 关闭，注册页 403、前台隐藏入口。
                'register_open' => 'register.enabled',
                // 全站内容审核：除管理组外，所有新主题与回复都要人工放行
                'moderate_all' => 'site.moderate_all',
                // 搜索限流是否豁免版主及以上
                'search_mod_exempt' => 'search.mod_exempt',
            ];
            foreach ($bools as $field => $key) {
                \Core\Schema::saveSetting($key, ! empty($_POST[$field]) ? '1' : '0');
            }
            // 「禁止游客浏览」是反向开关：勾上 = 不允许，存 0。
            // 默认值是 1（允许），所以升级上来的老站点不勾也不会把访客挡在门外。
            \Core\Schema::saveSetting('site.guest_browse', ! empty($_POST['guest_block']) ? '0' : '1');

            // 登录保持时长：只认这几个档位，非法值退回 30 天。
            // 不直接存用户传来的数字，否则接口传个 999999 就等于发出永久凭证。
            $keepDays = (int) Util::post('login_days', 30);
            if (! in_array($keepDays, [0, 1, 7, 30, 90, 365], true)) {
                $keepDays = 30;
            }
            \Core\Schema::saveSetting('site.login_days', (string) $keepDays);

            // 数值兜底，避免把 0 或超大值写进去
            \Core\Schema::saveSetting('upload.max_mb', (string) max(1, min(512, (int) \Core\Schema::setting('upload.max_mb', '8'))));
            \Core\Schema::saveSetting('upload.daily_mb', (string) max(0, min(10240, (int) \Core\Schema::setting('upload.daily_mb', '200'))));
            // 展示版的两个数值同样钳制：长边过小会让图糊成马赛克，过大会失去意义
            \Core\Schema::saveSetting('upload.optimize_edge', (string) max(800, min(4000, (int) \Core\Schema::setting('upload.optimize_edge', '1920'))));
            \Core\Schema::saveSetting('upload.optimize_quality', (string) max(60, min(95, (int) \Core\Schema::setting('upload.optimize_quality', '82'))));
            \Core\Schema::saveSetting('thread.hot_replies', (string) max(1, min(9999, (int) \Core\Schema::setting('thread.hot_replies', '20'))));
            \Core\Schema::saveSetting('thread.hot_views', (string) max(1, min(999999, (int) \Core\Schema::setting('thread.hot_views', '500'))));
            // 列表分页（5–50，默认 20 / 10）：版块内每页主题数、主题内每页回复数
            if (isset($_POST['threads_per_page'])) {
                \Core\Schema::saveSetting('threads_per_page',
                    (string) max(5, min(50, (int) Util::post('threads_per_page', 20))));
            }
            if (isset($_POST['posts_per_page'])) {
                \Core\Schema::saveSetting('posts_per_page',
                    (string) max(5, min(50, (int) Util::post('posts_per_page', 10))));
            }
            \Core\Schema::saveSetting('watermark.opacity', (string) max(10, min(100, (int) \Core\Schema::setting('watermark.opacity', '45'))));
            \Core\Schema::saveSetting('watermark.size', (string) max(10, min(96, (int) \Core\Schema::setting('watermark.size', '16'))));
            \Core\Schema::saveSetting('mail.port', (string) max(1, min(65535, (int) \Core\Schema::setting('mail.port', '465'))));

            // 搜索限制：表单里窗口按分钟填，库里统一存秒（限流按秒算）
            if (isset($_POST['search_guest_max'])) {
                \Core\Schema::saveSetting('search.guest_max',
                    (string) max(1, min(60, (int) Util::post('search_guest_max', 5))));
            }
            if (isset($_POST['search_guest_window'])) {
                \Core\Schema::saveSetting('search.guest_window',
                    (string) (max(1, min(60, (int) Util::post('search_guest_window', 10))) * 60));
            }
            if (isset($_POST['search_member_max'])) {
                \Core\Schema::saveSetting('search.member_max',
                    (string) max(1, min(300, (int) Util::post('search_member_max', 30))));
            }
            if (isset($_POST['search_member_window'])) {
                \Core\Schema::saveSetting('search.member_window',
                    (string) (max(1, min(60, (int) Util::post('search_member_window', 1))) * 60));
            }
            if (isset($_POST['search_max_results'])) {
                \Core\Schema::saveSetting('search.max_results',
                    (string) max(50, min(2000, (int) Util::post('search_max_results', 500))));
            }
            if (isset($_POST['search_max_q_len'])) {
                \Core\Schema::saveSetting('search.max_q_len',
                    (string) max(10, min(200, (int) Util::post('search_max_q_len', 80))));
            }

            // 3.5.0 处罚设置：版主可设的最长禁言天数、作者处是否显示「已封禁」、原因最少字数
            if (isset($_POST['penalty_mute_max_days'])) {
                \Core\Schema::saveSetting('penalty.mute.max_days.mod',
                    (string) max(1, min(30, (int) Util::post('penalty_mute_max_days', 7))));
            }
            if (isset($_POST['penalty_reason_min'])) {
                \Core\Schema::saveSetting('penalty.reason.min',
                    (string) max(2, min(50, (int) Util::post('penalty_reason_min', 4))));
            }
            if (isset($_POST['penalty_form'])) {
                \Core\Schema::saveSetting('penalty.badge.show', ! empty($_POST['penalty_badge_show']) ? '1' : '0');
            }

            \App\User::audit((int) $me['id'], 'settings.update', null, null);
            Util::flash('设置已保存');
            Util::redirect('index.php?r=admin.settings');
        }
    }
    $settings = [];
    foreach (DB::all('SELECT key_name, value FROM settings') as $r) {
        $settings[$r['key_name']] = (string) $r['value'];
    }
    // 上传目录可写性：附件存 data/uploads，头像存 data/avatars，两者都在 data/ 下。
    // 统一走 Env::writable()，开了 open_basedir 的主机也不会因为越界探测而报错。
    $uploadOk = \Core\Env::writable(NUCTALK_DATA)
        && \Core\Env::writable(NUCTALK_DATA . '/uploads')
        && \Core\Env::writable(NUCTALK_DATA . '/avatars');
    // PHP 自身限制（与后台设置的 MB 上限取小者才是真正能传多大）
    $phpLimit = \Core\Env::uploadLimit();
    $setLimit = max(1, (int) \Core\Schema::setting('upload.max_mb', '8')) * 1048576;
    $realLimit = min($phpLimit, $setLimit);
    $missing = \Core\Env::missingFiles();
    // 还有多少张历史图片没生成展示版：有的话在设置页提示去维护工具补
    $attOptPending = 0;
    try {
        $attOptPending = (int) DB::scalar(
            "SELECT COUNT(*) FROM attachments WHERE opt_key IS NULL AND mime LIKE 'image/%' AND mime <> 'image/gif'"
        );
    } catch (\Throwable $e) {
        // 老库还没跑迁移：没有 opt_key 列，忽略即可
    }
    $view->adminPage('admin/settings', compact('settings', 'mailResult', 'uploadOk', 'realLimit', 'missing', 'attOptPending'), '站点设置');
}



/**
 * 顶部导航菜单：站内功能 / 帖子链接 / 站外链接。
 *
 * 「帖子链接」只存主题 ID 不存完整地址：换域名、多域名、改装到子目录都不会失效。
 * 「管理」入口不在这里配置——它由程序追加在最后，且只有管理员看得到。
 */
function adminNav(?array $me, $view): void
{
    adminGuard($me, 'admin.settings');
    if (Util::isPost()) {
        if ((string) Util::post('act', 'save') === 'reset') {
            \App\Nav::reset();
            \App\User::audit((int) $me['id'], 'nav.reset', null, null);
            Util::flash('已恢复默认菜单（论坛 / 最新 / 热门 / 精华 / 标签）');
        } else {
            [$n, $skipped] = \App\Nav::saveFrom($_POST);
            \App\User::audit((int) $me['id'], 'nav.save', null, null);
            $msg = '导航菜单已保存，共 ' . $n . ' 项';
            if ($skipped) {
                $msg .= '；' . count($skipped) . ' 项未通过校验：' . implode('；', array_slice($skipped, 0, 3));
            }
            Util::flash($msg, $skipped ? 'warn' : 'ok');
        }
        Util::redirect('index.php?r=admin.nav');
    }
    $rows = \App\Nav::raw();
    $isDefault = $rows === [];
    if ($isDefault) {
        $rows = \App\Nav::defaultRows();
    }
    $builtins = \App\Nav::BUILTINS;
    $view->adminPage('admin/nav', compact('rows', 'isDefault', 'builtins'), '导航菜单');
}



function adminAudit(?array $me, $view): void
{    adminGuard($me, 'admin.audit');
    [$pg, $off, $lim] = array_values(Util::paginate((int) DB::scalar('SELECT COUNT(*) FROM audit_logs'), 20));
    $logs = DB::all('SELECT a.*, u.username FROM audit_logs a LEFT JOIN users u ON u.id=a.actor_id ORDER BY a.id DESC LIMIT ? OFFSET ?', [$lim, $off]);
    $view->adminPage('admin/audit', compact('logs', 'pg'), '审计日志');
}



/**
 * 更新与安装：版本检查 + 后台上传升级包（半自动升级）+ 主题/插件包安装与删除。
 *
 * 三块都在本页。升级与扩展安装都要写可执行 PHP 文件，权限与恢复备份同级：
 * 默认仅创始人（system.upgrade / system.extensions），确认时再输当前账号密码。
 * 不做在线静默下载/安装——只认站长亲手传上来的包，校验、预览、备份、失败回滚全程可控。
 */
function adminUpdate(?array $me, $view): void
{
    adminGuard($me, 'admin.access');
    $canUpgrade = Perm::can($me, 'system.upgrade');
    $canExtensions = Perm::can($me, 'system.extensions');
    if (! $canUpgrade && ! $canExtensions) {
        Util::abort(404, '页面不存在');
    }

    // ---------- 迁移步骤：替换文件后的下一次请求（磁盘已是新代码），执行数据库迁移并收尾 ----------
    if (! Util::isPost() && (string) Util::get('up_step', '') === 'migrate') {
        if (! $canUpgrade) {
            Util::abort(404, '页面不存在');
        }
        $r = Upgrader::runMigration((string) Util::get('sid', ''), $me);
        if ($r['ok'] ?? false) {
            Util::flash('升级完成：当前程序版本 v' . (defined('NUCTALK_VERSION') ? NUCTALK_VERSION : '?'));
        } else {
            Util::flash('升级未完成：' . (string) ($r['error'] ?? '未知错误'), 'warn');
        }
        Util::redirect('index.php?r=admin.update');
    }

    if (Util::isPost()) {
        $act = (string) Util::post('act', '');

        if ($act === 'check') {
            // 「立即检查」：无视 6 小时缓存重新拉一次（CSRF 已在入口统一校验）
            $check = \App\Update::check(true);
            Util::flash($check['ok'] ? '已重新检查' : '检查失败：' . $check['error'], $check['ok'] ? 'ok' : 'warn');
            Util::redirect('index.php?r=admin.update');
        }

        if ($act === 'up_upload') {
            if (! $canUpgrade) {
                Util::abort(404, '页面不存在');
            }
            $r = Upgrader::stageFromUpload($_FILES['pkg'] ?? [], $me);
            if ($r['ok'] ?? false) {
                Util::redirect('index.php?r=admin.update&sid=' . rawurlencode((string) $r['sid']));
            }
            Util::flash((string) ($r['error'] ?? '上传失败'), 'warn');
            Util::redirect('index.php?r=admin.update');
        }

        if ($act === 'up_execute') {
            if (! $canUpgrade) {
                Util::abort(404, '页面不存在');
            }
            $sid = (string) Util::post('sid', '');
            $r = Upgrader::execute(
                $sid,
                $me,
                (string) Util::post('password', ''),
                trim((string) Util::post('confirm_word', '')),
                (string) Util::post('agree', '') === '1'
            );
            if ($r['ok'] ?? false) {
                Util::redirect((string) $r['redirect']);
            }
            Util::flash((string) ($r['error'] ?? '升级失败'), 'warn');
            Util::redirect('index.php?r=admin.update&sid=' . rawurlencode($sid));
        }

        if ($act === 'up_cancel') {
            if (! $canUpgrade) {
                Util::abort(404, '页面不存在');
            }
            Upgrader::cancel((string) Util::post('sid', ''));
            Util::flash('已取消这次升级（未改动任何文件）');
            Util::redirect('index.php?r=admin.update');
        }

        if ($act === 'ext_upload') {
            if (! $canExtensions) {
                Util::abort(404, '页面不存在');
            }
            $r = ExtensionInstall::stageFromUpload($_FILES['pkg'] ?? [], (string) Util::post('kind', 'theme'), $me);
            if ($r['ok'] ?? false) {
                Util::redirect('index.php?r=admin.update&xsid=' . rawurlencode((string) $r['sid']));
            }
            Util::flash((string) ($r['error'] ?? '上传失败'), 'warn');
            Util::redirect('index.php?r=admin.update');
        }

        if ($act === 'ext_execute') {
            if (! $canExtensions) {
                Util::abort(404, '页面不存在');
            }
            $xsid = (string) Util::post('xsid', '');
            $r = ExtensionInstall::execute($xsid, $me, (string) Util::post('password', ''));
            $ok = (bool) ($r['ok'] ?? false);
            Util::flash((string) ($ok ? ($r['message'] ?? '安装完成') : ($r['error'] ?? '安装失败')), $ok ? 'ok' : 'warn');
            Util::redirect($ok ? 'index.php?r=admin.update' : 'index.php?r=admin.update&xsid=' . rawurlencode($xsid));
        }

        if ($act === 'ext_cancel') {
            if (! $canExtensions) {
                Util::abort(404, '页面不存在');
            }
            ExtensionInstall::cancel((string) Util::post('xsid', ''));
            Util::flash('已取消安装（未改动任何文件）');
            Util::redirect('index.php?r=admin.update');
        }

        if ($act === 'ext_delete') {
            if (! $canExtensions) {
                Util::abort(404, '页面不存在');
            }
            $kind = (string) Util::post('kind', '');
            $slug = (string) Util::post('slug', '');
            $r = ExtensionInstall::delete($kind, $slug, $me, (string) Util::post('password', ''));
            $ok = (bool) ($r['ok'] ?? false);
            Util::flash((string) ($ok ? ($r['message'] ?? '已删除') : ($r['error'] ?? '删除失败')), $ok ? 'ok' : 'warn');
            Util::redirect($ok ? 'index.php?r=admin.update' : 'index.php?r=admin.update&ext_del=' . rawurlencode($kind) . '&slug=' . rawurlencode($slug));
        }

        Util::redirect('index.php?r=admin.update');
    }

    $check = \App\Update::check();
    $hasNew = \App\Update::hasNew($check);
    $current = \App\Update::current();

    $sid = (string) Util::get('sid', '');
    $upState = ($canUpgrade && $sid !== '') ? Upgrader::find($sid) : null;

    $xsid = (string) Util::get('xsid', '');
    $extState = ($canExtensions && $xsid !== '') ? ExtensionInstall::find($xsid) : null;

    // 删除扩展的确认目标
    $delTarget = null;
    $delKind = (string) Util::get('ext_del', '');
    $delSlug = (string) Util::get('slug', '');
    if ($canExtensions && $delKind !== '' && $delSlug !== '' && ExtensionInstall::validKind($delKind) && ExtensionInstall::validSlug($delSlug)) {
        if ($delKind === 'theme') {
            $all = Theme::all();
            if (isset($all[$delSlug]) && ! empty($all[$delSlug]['user'])) {
                $delTarget = [
                    'kind' => 'theme',
                    'slug' => $delSlug,
                    'name' => (string) $all[$delSlug]['name'],
                    'version' => (string) ($all[$delSlug]['version'] ?? ''),
                    'is_current' => Theme::current() === $delSlug,
                ];
            }
        } else {
            $all = Plugin::all();
            if (isset($all[$delSlug])) {
                $delTarget = [
                    'kind' => 'plugin',
                    'slug' => $delSlug,
                    'name' => (string) $all[$delSlug]['name'],
                    'version' => (string) $all[$delSlug]['version'],
                    'enabled' => ! empty($all[$delSlug]['enabled']),
                ];
            }
        }
    }

    $themes = Theme::all();
    $plugins = Plugin::all();
    $curTheme = Theme::current();
    $history = Upgrader::history();
    $uploadLimit = \Core\Env::uploadLimit();

    $view->adminPage('admin/update', compact(
        'check', 'hasNew', 'current', 'canUpgrade', 'canExtensions',
        'upState', 'extState', 'delTarget', 'themes', 'plugins', 'curTheme',
        'history', 'uploadLimit'
    ), '更新与安装');
}
