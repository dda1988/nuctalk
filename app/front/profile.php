<?php
/** Front route group: profile.php */
declare(strict_types=1);

use Core\Auth;
use Core\DB;
use Core\Perm;
use Core\Util;
use Core\View;
if (! defined('NUCTALK_ROOT')) { http_response_code(404); exit; }
if (! in_array($route, ['user.profile','user.avatar','user.penalize','user.penalty','user.move.request','user.settings'], true)) return;
switch ($route) {
    case 'user.profile':
        $id = (int) Util::get('id', 0);
        $profileUser = DB::one('SELECT u.id, u.username, u.role, u.status, u.avatar, u.bio, u.email, u.group_id,
                                       u.post_count, u.thread_count, u.created_at,
                                       p.gender, p.show_gender, p.website, p.wechat, p.qq, p.signature, p.hide_email,
                                       p.show_contact, p.show_signature, p.show_favorites
                                FROM users u LEFT JOIN user_profiles p ON p.user_id = u.id
                                WHERE u.id = ?', [$id]);
        if (! $profileUser) Util::abort(404, '用户不存在');
        // 已注销账号：公开主页标题/页面标题统一显示「已注销用户」，资料与历史内容保留
        $profileUser['username'] = \App\User::shownName((string) $profileUser['username'], (string) ($profileUser['status'] ?? ''));
        $isSelf = $me && (int) $me['id'] === $id;

        // 「用户组 → 查看用户主页」关掉后，这一组的人不能再翻别人主页。
        // 这个开关以前只出现在后台权限矩阵里、前台没人读，等于勾了不生效；
        // 现在统一在这里把关：游客未登录 → 先去登录；已登录但组里没这权限 → 404
        // （与 Perm::require 一致，不暴露「这个用户存在」）。看自己不受限制。
        if (! $isSelf && ! Perm::can($me, 'user.view')) {
            if (! $me) {
                Util::flash('登录后才能查看会员主页', 'warn');
                Util::redirect('index.php?r=user.login');
            }
            Util::abort(404, '页面不存在');
        }
        // 收藏和签名、联系方式一样是「可公开但默认不公开」：作者在账号设置里勾了才对外露出。
        $showFav = $isSelf || (int) ($profileUser['show_favorites'] ?? 0) === 1;

        // Tab 是「个人主页的六个抽屉」：主题/回复对所有人可见；收藏看作者的隐私开关；
        // 草稿/关注/私信只给自己看（它们本质上是自己的工作区）。
        $tabLabels = [
            'posts' => '主题', 'replies' => '回复', 'favorites' => '收藏',
            'drafts' => '草稿', 'following' => '关注', 'messages' => '私信',
        ];
        $tabs = ['posts', 'replies'];
        if ($showFav) {
            $tabs[] = 'favorites';
        }
        if ($isSelf) {
            $tabs = array_merge($tabs, ['drafts', 'following', 'messages']);
        }
        $tab = (string) Util::get('tab', 'posts');
        if (! in_array($tab, $tabs, true)) $tab = 'posts';

        // 别人看你的主页时，只能看到「已发布」且自己有权访问的版块里的内容。
        // 本人看自己则保留完整列表（含待审主题），方便知道稿子交到哪一步了。
        $hiddenForums = \App\Forum::hiddenFor($me);
        $forumNotIn = $hiddenForums
            ? ' AND t.forum_id NOT IN (' . implode(',', array_fill(0, count($hiddenForums), '?')) . ')'
            : '';
        $forumNotInParams = $hiddenForums;
        $threadPublished = $isSelf ? '' : " AND t.status = 'published'";
        $replyThreadOk = $isSelf ? '' : " AND t.status = 'published' AND t.deleted_at IS NULL";

        $counts = [
            'posts' => (int) DB::scalar('SELECT COUNT(*) FROM threads t WHERE t.user_id = ? AND t.deleted_at IS NULL'
                . $threadPublished . $forumNotIn, array_merge([$id], $forumNotInParams)),
            'replies' => (int) DB::scalar("SELECT COUNT(*) FROM posts p JOIN threads t ON t.id = p.thread_id
                WHERE p.user_id = ? AND p.is_first = 0 AND p.deleted_at IS NULL AND p.status = 'published'"
                . $replyThreadOk . $forumNotIn, array_merge([$id], $forumNotInParams)),
            'favorites' => $showFav ? \App\Favorites::count($id, $isSelf ? [] : $hiddenForums, ! $isSelf) : 0,
            'drafts' => $isSelf ? (int) DB::scalar('SELECT COUNT(*) FROM drafts WHERE user_id = ?', [$id]) : 0,
            'following' => $isSelf ? (int) DB::scalar('SELECT COUNT(*) FROM subscriptions WHERE user_id = ?', [$id]) : 0,
            'messages' => $isSelf ? (int) DB::scalar('SELECT COUNT(*) FROM conversations WHERE user_low = ? OR user_high = ?', [$id, $id]) : 0,
        ];

        $items = [];
        $pg = '';
        switch ($tab) {
            case 'replies':
                [$pg, $off, $lim] = array_values(Util::paginate($counts['replies'], 20));
                $items = DB::all("SELECT p.id, p.floor, p.content_md, p.created_at, t.id AS thread_id, t.title
                                  FROM posts p JOIN threads t ON t.id = p.thread_id
                                  WHERE p.user_id = ? AND p.is_first = 0 AND p.deleted_at IS NULL AND p.status = 'published'"
                                  . $replyThreadOk . $forumNotIn . '
                                  ORDER BY p.id DESC LIMIT ? OFFSET ?',
                    array_merge([$id], $forumNotInParams, [$lim, $off]));
                break;
            case 'favorites':
                [$pg, $off, $lim] = array_values(Util::paginate($counts['favorites'], 20));
                $items = \App\Favorites::items($id, $off, $lim, $isSelf ? [] : $hiddenForums, ! $isSelf);
                break;
            case 'drafts':
                $items = \App\Feature::drafts($id);
                break;
            case 'following':
                $items = DB::all('SELECT s.*, t.id AS thread_id, t.title, t.reply_count, t.last_post_at
                                  FROM subscriptions s JOIN threads t ON t.id = s.thread_id
                                  WHERE s.user_id = ? ORDER BY s.created_at DESC', [$id]);
                break;
            case 'messages':
                $items = \App\Message::conversations($id);
                break;
            case 'posts':
            default:
                [$pg, $off, $lim] = array_values(Util::paginate($counts['posts'], 20));
                $items = DB::all('SELECT t.id, t.title, t.created_at, t.reply_count, t.view_count, t.last_post_at,
                                         f.name AS forum_name, f.id AS forum_id
                                  FROM threads t JOIN forums f ON f.id = t.forum_id
                                  WHERE t.user_id = ? AND t.deleted_at IS NULL'
                                  . $threadPublished . $forumNotIn . '
                                  ORDER BY t.id DESC LIMIT ? OFFSET ?',
                    array_merge([$id], $forumNotInParams, [$lim, $off]));
                break;
        }
        $view->page('profile', compact('profileUser', 'isSelf', 'showFav', 'tabs', 'tabLabels', 'tab', 'counts', 'items', 'pg'), $profileUser['username']);
        break;

    /**
     * 换头像：只保留「上传图片」与「恢复默认（名字首字）」两条路。
     * 早先那套内置卡通头像已经下线——风格众口难调，且每个站都长一样，
     * 默认统一用名字首字生成，谁都能认出自己。
     */
    case 'user.avatar':
        $me = Auth::requireLogin();
        $back = 'index.php?r=user.profile&id=' . (int) $me['id'];
        if (! Util::isPost()) Util::redirect($back);
        try {
            $act = (string) Util::post('act', 'upload');
            if ($act === 'upload') {
                // 上传前先校验：类型、大小、是否真的是图片，都在 Avatar::storeUpload 里做
                $value = \Core\Avatar::storeUpload($_FILES['avatar_file'] ?? [], $me['avatar'] ?? null);
                \App\User::setAvatar((int) $me['id'], $value);
                Util::flash('头像已更新');
            } else {
                // 恢复默认：清空字段，回落到名字首字；顺手删掉上一张上传的图
                \Core\Avatar::deleteUpload($me['avatar'] ?? null);
                \App\User::setAvatar((int) $me['id'], '');
                Util::flash('已恢复默认头像');
            }
        } catch (\Throwable $e) {
            Util::flash($e->getMessage(), 'err');
        }
        Util::redirect($back);

    case 'user.penalize':
        require __DIR__ . '/../penalty_routes.php';
        penaltyPanel($me, $view, false);
        break;
    case 'user.penalty':
        require __DIR__ . '/../penalty_routes.php';
        penaltySelfPage($me, $view);
        break;
    case 'user.move.request':
        require __DIR__ . '/../penalty_routes.php';
        moveRequestRoute($me);
        break;
    case 'user.settings':
        $me = Auth::requireLogin();
        if (Util::isPost()) {
            try {
                \App\User::updateProfile((int) $me['id'], $_POST);

                // 修改密码：原密码 + 两次新密码。三格全空 = 本次不改，只更新其他资料
                $old = (string) Util::post('old_password', '');
                $newPwd = (string) Util::post('new_password', '');
                $newPwd2 = (string) Util::post('new_password_confirm', '');
                $pwdChanged = false;
                if ($old !== '' || $newPwd !== '' || $newPwd2 !== '') {
                    \App\User::changePassword((int) $me['id'], $old, $newPwd, $newPwd2);
                    $pwdChanged = true;
                }

                // 二次验证密码：勾选则开启；已开启时密码留空表示沿用旧密码
                \App\User::saveSecondPassword(
                    (int) $me['id'],
                    ! empty($_POST['second_password_enabled']),
                    (string) Util::post('second_password', ''),
                    (string) Util::post('second_password_confirm', ''),
                    ! empty($me['second_password_enabled'])
                );

                if ($pwdChanged) {
                    Auth::logout();
                    Util::flash('密码已修改，请用新密码重新登录');
                    Util::redirect('index.php?r=user.login');
                }
                Util::flash('资料已更新');
                Util::redirect('index.php?r=user.settings');
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        }
        // 重新取一次用户，保证刚保存的二次验证开关状态是对的
        $fresh = DB::one('SELECT * FROM users WHERE id = ?', [$me['id']]) ?: $me;
        $profile = DB::one('SELECT * FROM user_profiles WHERE user_id = ?', [$fresh['id']]) ?: [];
        $view->page('settings', ['profile' => $profile, 'error' => $error ?? null, 'u' => $fresh], '账号设置');
        break;

}
$routeHandled = true;