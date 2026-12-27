<?php
/** Front route group: account.php */
declare(strict_types=1);

use Core\Auth;
use Core\DB;
use Core\Perm;
use Core\Util;
use Core\View;
if (! defined('NUCTALK_ROOT')) { http_response_code(404); exit; }
if (! in_array($route, ['user.password.force','user.login','user.register','user.logout','user.verify'], true)) return;
switch ($route) {
    case 'user.password.force':
        // 强制改密页：只对 must_change_pw=1 的人开放；改完立刻放行。
        if (! $me) Util::redirect('index.php?r=user.login');
        if ((int) ($me['must_change_pw'] ?? 0) !== 1) Util::redirect('');
        $pwError = null;
        if (Util::isPost()) {
            try {
                \App\User::forceChangePassword(
                    (int) $me['id'],
                    (string) Util::post('new_password', ''),
                    (string) Util::post('new_password_confirm', '')
                );
                Util::flash('密码已修改，欢迎加入');
                Util::redirect('');
            } catch (\Throwable $e) {
                $pwError = $e->getMessage();
            }
        }
        $view->page('password_force', ['error' => $pwError], '修改初始密码');
        break;

    case 'user.login':
        if ($me) Util::redirect('');
        // 已过主密码、正在等二次验证密码的用户
        $spwdPending = ! empty($_SESSION['_spwd_pending']);
        if (Util::isPost()) {
            try {
                if ($spwdPending) {
                    if (\App\User::verifySecondPassword((string) Util::post('second_password', ''))) {
                        Util::flash('欢迎回来');
                        Util::redirect('');
                    }
                    $error = '二次验证密码不正确';
                } else {
                    // 验证码在「校验账号密码」之前先挡一道，避免机器人拿字典刷密码
                    if (\Core\Captcha::enabled('login') && ! \Core\Captcha::verify('login', (string) Util::post('captcha', ''))) {
                        throw new \InvalidArgumentException('验证码不正确，请重新输入');
                    }
                    \App\User::login($_POST);
                    if (! empty($_SESSION['_spwd_pending'])) {
                        $spwdPending = true;
                    } else {
                        Util::flash('欢迎回来');
                        Util::redirect('');
                    }
                }
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        }
        $view->page('login', [
            'error' => $error ?? null,
            'spwdPending' => $spwdPending,
            'needCaptcha' => ! $spwdPending && \Core\Captcha::enabled('login'),
        ], '登录');
        break;

    case 'user.register':
        if ($me) Util::redirect('');
        // 站长在「站点设置 → 注册与审核」里关掉注册后，这个路由整体关闭：
        // 既挡提交，也不给打开一张要填满才报错的表单。已登录用户不受影响（上面就跳走了）。
        if (\Core\Schema::setting('register.enabled', '1') !== '1') {
            Util::abort(403, '本站暂未开放注册');
        }
        if (Util::isPost()) {
            try {
                if (\Core\Captcha::enabled('register') && ! \Core\Captcha::verify('register', (string) Util::post('captcha', ''))) {
                    throw new \InvalidArgumentException('验证码不正确，请重新输入');
                }
                // 同一 IP 一小时最多注册 60 个账号。只统计成功注册：
                // 反复提交重名/格式错误不该把正常用户挡在门外。
                // 真正的机器人拦截交给验证码（开启时）与邮箱验证。
                $regKey = 'reg:' . Util::ipHash();
                if (\Core\Throttle::tooMany($regKey, 60, 3600)) {
                    throw new \InvalidArgumentException('注册太频繁，请稍后再试');
                }
                $u = \App\User::register($_POST);
                \Core\Throttle::hit($regKey, 3600);
                if (($u['status'] ?? 'active') === 'active') {
                    Auth::login((int) $u['id']);
                    Util::flash('注册成功，欢迎加入');
                    Util::redirect('');
                }
                // 需要验证：不自动登录，等邮箱确认或管理员审核
                Util::flash(! empty($u['mailed'])
                    ? '注册成功，验证邮件已发送，请到邮箱点击链接完成激活'
                    : '注册成功，请等待管理员审核通过后再登录');
                Util::redirect('index.php?r=user.login');
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        }
        $view->page('register', [
            'error' => $error ?? null,
            'needCaptcha' => \Core\Captcha::enabled('register'),
            'needVerify' => \Core\Schema::setting('register.verify', '0') === '1',
        ], '注册');
        break;

    case 'user.logout':
        $logoutUid = (int) (Auth::user()['id'] ?? 0);
        if ($logoutUid > 0) {
            \App\User::audit($logoutUid, 'user.logout', 'user', $logoutUid);
        }
        Auth::logout();
        Util::redirect('');

    case 'user.verify':
        // 邮箱验证链接：通过后从「等待验证」转为「实习会员」
        $res = \App\User::verifyEmail((string) Util::get('token', ''));
        if ($res === 'ok') {
            Util::flash('邮箱验证完成，账号已激活，可以登录了');
        } elseif ($res === 'expired') {
            Util::flash('验证链接已过期，请登录后联系管理员重新发送', 'err');
        } else {
            Util::flash('验证链接无效或已使用', 'err');
        }
        Util::redirect('index.php?r=user.login');

}
$routeHandled = true;