<?php

declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/lib.php';

use Core\DB;
use Core\Util;

/**
 * 后台页：令牌管理。
 *
 * 入口是现成的 admin.plugin&slug=ai_api，不需要给核心加路由、加菜单、加权限。
 */
return function (array $me, \Core\View $view): void {
    // 1.2.3：这个插件只允许站点创始人操作（不是「有插件管理权限」就行）。
    // 核心 admin.plugin 只校验 admin.settings，普通管理员也能走到这里，
    // 所以必须在插件自己的入口再挡一次 —— 页面与所有 POST 动作都不放行。
    if ((string) ($me['role'] ?? '') !== 'founder') {
        http_response_code(403);
        $html = '<div class="page-head"><h2>AI 发帖接口</h2></div>'
            . '<section class="panel pad" style="border-color:#e0b4ae;background:#fdf7f6">'
            . '<h3 style="color:#8C2B22">无权限</h3>'
            . '<p class="muted">AI 发帖接口只允许站点创始人管理与操作，当前账号没有权限进入此页面。</p>'
            . '<p class="small muted">普通管理员不能新增演员、查看或生成令牌；如需发言请让创始人授权。</p>'
            . '<p><a class="btn" href="index.php?r=admin.plugins">返回插件管理</a></p>'
            . '</section>';
        $view->adminRaw($html, 'AI 发帖接口');
        return;
    }

    $actUrl = 'index.php?r=admin.plugin&slug=ai_api';
    $act = (string) (Util::post('act', '') ?: Util::get('act', ''));

    if (Util::isPost()) {
        try {
            switch ($act) {
                case 'actor_create':
                    $made = ai_api_actor_create(
                        (string) Util::post('username', ''),
                        (string) Util::post('email', ''),
                        (int) $me['id']
                    );
                    Util::flash(
                        '演员「' . $made['username'] . '」已创建（账号 ID ' . $made['user_id'] . '），默认正式会员并已加入白名单。',
                        'ok'
                    );
                    break;

                case 'actor_remove':
                    $r = ai_api_actor_set_whitelist((int) Util::post('id', 0), false, (int) $me['id']);
                    Util::flash(
                        '演员「' . $r['username'] . '」已移出白名单，吊销 ' . (int) $r['revoked'] . ' 个令牌。',
                        'ok'
                    );
                    break;

                case 'actor_add':
                    $r = ai_api_actor_set_whitelist((int) Util::post('id', 0), true, (int) $me['id']);
                    Util::flash(
                        '演员「' . $r['username'] . '」已重新加入白名单；旧令牌不会恢复，请重新生成令牌。',
                        'ok'
                    );
                    break;

                case 'create':
                    $r = ai_api_create(
                        (int) Util::post('actor_id', 0),
                        (string) Util::post('name', ''),
                        (int) Util::post('forum_id', 0),
                        (int) Util::post('days', 30)
                    );
                    // 明文只往会话里放一份、页面读一次就删。
                    // 不放进 flash 是因为 flash 是纯文本提示条，这么长的令牌会被截断显示。
                    $_SESSION['ai_api_new_token'] = $r['plain'];
                    \App\User::audit((int) $me['id'], 'api.token.create', 'plugin', (int) $r['id']);
                    Util::flash('令牌已生成。它只显示这一次，复制走之后库里只剩摘要。', 'ok');
                    break;

                case 'revoke':
                    $id = (int) Util::post('id', 0);
                    $ok = ai_api_revoke($id);
                    \App\User::audit((int) $me['id'], 'api.token.revoke', 'plugin', $id);
                    Util::flash(
                        $ok ? '令牌已吊销，用它发来的请求会立刻返回 401' : '这个令牌已经吊销过了',
                        $ok ? 'ok' : 'warn'
                    );
                    break;

                case 'purge':
                    $n = ai_api_purge_revoked();
                    Util::flash('已清理 ' . $n . ' 个吊销超过 30 天的令牌', 'ok');
                    break;

                default:
                    break;
            }
        } catch (\Throwable $e) {
            Util::flash($e->getMessage(), 'err');
        }
        Util::redirect($actUrl);
    }

    // 读一次就删：刷新页面不会再次显示明文
    $newToken = (string) ($_SESSION['ai_api_new_token'] ?? '');
    unset($_SESSION['ai_api_new_token']);

    // 列表都会先做一次快照核对：演员改名/角色变化会在这里自动移出白名单并吊销令牌
    $actors = ai_api_actors();
    $identities = ai_api_token_identities();
    $tokens = ai_api_list();
    $forums = DB::all(
        'SELECT id, name FROM ' . DB::table('forums') . ' WHERE type = ? AND status = ? ORDER BY position, id',
        ['forum', 'open']
    );
    $endpointBase = ai_api_base() . '/index.php?r=';

    ob_start();
    include __DIR__ . '/views/admin.php';
    $html = (string) ob_get_clean();
    $view->adminRaw($html, 'AI 发帖接口');
};
