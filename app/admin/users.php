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



function adminUsers(?array $me, $view): void
{
    adminGuard($me, 'admin.user');
    // act 可能来自查询串（编辑/改角色链接），也可能来自表单体
    $action = (string) (Util::post('act', '') ?: Util::get('act', 'list'));
    $error = null;
    // 新建账号失败时把填过的值带回去，别让人重填一遍
    $createError = null;
    $editId = (int) (Util::post('id', 0) ?: Util::get('id', 0));
    // 3.5.0：独立的处罚面板页（不做弹窗，避免 JS 弹层与移动端问题）。
    // GET 与 POST 都交给 penaltyPanel()，它内部处理权限、范围、时长与历史记录。
    if ($action === 'penalize') {
        require __DIR__ . '/../penalty_routes.php';
        penaltyPanel($me, $view, true);
        return;
    }
    if (Util::isPost()) {
        $id = $editId;
        try {
            if ($action === 'create') {
                // 后台建号：不受「关闭注册」开关限制，建完直接进编辑页补给资料
                $made = \App\User::adminCreate($_POST);
                // 初始密码只在这一次提示里出现（库里只有哈希），让管理员当场复制走
                Util::flash('账号已创建（ID ' . $made['id'] . '），初始密码：' . $made['password']
                    . ' —— 请立刻复制并发给本人；对方首次登录须自行修改。');
                Util::redirect('index.php?r=admin.users&act=edit&id=' . $made['id']);
            } elseif ($action === 'role') {
                \App\User::setRole($id, (string) Util::post('role', 'member'));
                Util::flash('角色已修改');
            } elseif ($action === 'ban') {
                \App\User::setStatus($id, Util::post('status', 'banned') === 'banned' ? 'banned' : 'active');
                Util::flash('账号状态已更新');
            } elseif ($action === 'revoke') {
                // 解除处罚：必须填理由，写进记录里，日后能说清为什么放人
                $reason = trim((string) Util::post('reason', ''));
                \App\Penalty::revoke((int) Util::post('pid', 0), $reason, $me);
                Util::flash('处罚已解除');
                Util::redirect('index.php?r=admin.users&act=penalize&id=' . $id);
            } elseif ($action === 'approve') {
                // 通过验证：等待验证 → 正常 + 实习会员
                \App\User::approve($id);
                Util::flash('已通过验证，该用户现在是实习会员');
            } elseif ($action === 'group') {
                \App\User::setGroup($id, (int) Util::post('group_id', 0));
                Util::flash('用户组已调整');
            } elseif ($action === 'save') {
                // 资料编辑：用户名唯一，且只有管理员能改（前台没有改用户名的入口）
                \App\User::adminUpdate($id, $_POST);
                \App\User::audit((int) $me['id'], 'user.update', 'user', $id);
                Util::flash('用户资料已保存');
                Util::redirect('index.php?r=admin.users&act=edit&id=' . $id);
            }
        } catch (\Throwable $e) {
            // 保存失败时不跳走：留在编辑面板上把错误显示出来，并保留刚才填的值
            $error = $e->getMessage();
            if ($action === 'create') {
                $createError = $error;
            } elseif ($action !== 'save') {
                Util::flash($error, 'err');
                Util::redirect('index.php?r=admin.users');
            }
        }
        if (! in_array($action, ['save', 'create'], true)) {
            Util::redirect('index.php?r=admin.users');
        }
    }

    $edit = null;
    if ($action === 'edit' || ($error !== null && $action === 'save')) {
        $edit = $editId > 0 ? DB::one('SELECT u.id, u.username, u.email, u.role, u.status, u.bio, u.avatar, u.group_id,
                                u.post_count, u.thread_count, u.created_at, u.last_seen_at, u.must_change_pw, p.signature, p.gender
                         FROM users u LEFT JOIN user_profiles p ON p.user_id = u.id
                         WHERE u.id = ?', [$editId]) : null;
        if ($edit && $error !== null) {
            // 用提交上来的值覆盖，方便就地修改
            foreach (['username', 'email', 'role', 'status', 'bio'] as $k) {
                if (isset($_POST[$k])) {
                    $edit[$k] = (string) $_POST[$k];
                }
            }
        }
        if (! $edit) {
            Util::flash('用户不存在', 'warn');
            Util::redirect('index.php?r=admin.users');
        }
    }

    // 3.5.0：列表筛选与处罚状态。status 列不再只有「正常/封禁」，
    // 处罚表才是事实来源，所以这一页需要把生效中的记录一起取出来。
    $filter = (string) Util::get('filter', 'all');
    $where = '1=1';
    $params = [];
    if ($filter === 'banned') {
        $where = "u.status = 'banned'";
    } elseif ($filter === 'punished') {
        $where = 'EXISTS (SELECT 1 FROM bans b WHERE b.user_id = u.id AND b.is_active = 1
                           AND b.revoked_at IS NULL AND (b.expires_at IS NULL OR b.expires_at > ?))';
        $params[] = gmdate('Y-m-d H:i:s');
    }
    [$pg, $off, $lim] = array_values(Util::paginate((int) DB::scalar("SELECT COUNT(*) FROM users u WHERE $where", $params), 20));
    $users = DB::all("SELECT u.* FROM users u WHERE $where ORDER BY u.id DESC LIMIT ? OFFSET ?",
        array_merge($params, [$lim, $off]));
    $penMap = \App\Penalty::activeMap(array_column($users, 'id'));
    $groups = DB::all('SELECT * FROM user_groups ORDER BY position, id');
    $isFounder = (string) ($me['role'] ?? '') === 'founder';
    // 新建失败时回填用；只认 create 这一种提交，别的表单值不往这里塞
    $createOld = ($createError !== null && $action === 'create') ? $_POST : [];
    $view->adminPage('admin/users', compact(
        'users', 'pg', 'edit', 'error', 'groups', 'isFounder', 'createError', 'createOld', 'filter', 'penMap'
    ), '用户管理');
}



/**
 * 用户组：名称/配色/星级 + 低档组的权限矩阵 + 组级发帖验证码。
 *
 * 档位（tier）只决定基础水平；这里勾的才是游客/实习/正式会员真正能做什么。
 * 版主及以上按档位固定，不给逐项编辑，避免不小心把后台权限给了普通会员。
 */
function adminGroups(?array $me, $view): void
{
    adminGuard($me, 'admin.user');
    $action = (string) (Util::post('act', '') ?: Util::get('act', 'list'));
    $saved = '';
    if (Util::isPost()) {
        $id = (int) Util::post('id', 0);
        $row = $id > 0 ? DB::one('SELECT * FROM user_groups WHERE id = ?', [$id]) : null;
        if ($row) {
            try {
                if ($action === 'perms') {
                    if (! \App\Group::editable($row)) {
                        throw new \InvalidArgumentException('该组权限跟随角色档位，不能单独配置');
                    }
                    \App\Group::savePerms($id, (array) Util::post('keys', []));
                    \App\User::audit((int) $me['id'], 'group.perms', 'group', $id);
                    $saved = '「' . $row['name'] . '」的权限已保存';
                } elseif ($action === 'promote') {
                    $posts = max(0, min(100000, (int) Util::post('promote_posts', 0)));
                    $toSlug = trim((string) Util::post('promote_to', ''));
                    if ($toSlug !== '') {
                        $target = \App\Group::bySlug($toSlug);
                        if (! $target || (string) $target['tier'] !== 'member' || (int) $target['id'] === $id) {
                            throw new \InvalidArgumentException('转正目标必须是另一个会员档用户组');
                        }
                    }
                    DB::run('UPDATE user_groups SET promote_posts = ?, promote_to = ? WHERE id = ?',
                        [$posts, $toSlug !== '' ? $toSlug : null, $id]);
                    \App\Group::flush();
                    \App\User::audit((int) $me['id'], 'group.promote.rule', 'group', $id);
                    $saved = $posts > 0 && $toSlug !== ''
                        ? '「' . $row['name'] . '」满 ' . $posts . ' 帖自动转正为「' . (\App\Group::bySlug($toSlug)['name'] ?? $toSlug) . '」'
                        : '「' . $row['name'] . '」已关闭自动转正';
                } else {
                    $name = mb_substr(trim((string) Util::post('name', '')), 0, 24);
                    $color = (string) Util::post('color', '');
                    $stars = max(0, min(5, (int) Util::post('stars', 0)));
                    $captcha = ! empty(Util::post('captcha_post')) ? 1 : 0;
                    $moderate = ! empty(Util::post('moderate_post')) ? 1 : 0;
                    // 发帖验证码只对会员档（实习/正式）有意义：
                    // 游客与等待验证没有发帖权限，版主及以上发帖始终豁免。
                    if ((string) $row['tier'] !== 'member') {
                        $captcha = 0;
                        $moderate = 0;
                    }
                    if ($name === '') $name = (string) $row['name'];
                    if (! preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) $color = (string) ($row['color'] ?: '#4F72A8');
                    DB::run('UPDATE user_groups SET name = ?, color = ?, stars = ?, captcha_post = ?, moderate_post = ? WHERE id = ?',
                        [$name, $color, $stars, $captcha, $moderate, $id]);
                    \App\User::audit((int) $me['id'], 'group.update', 'group', $id);
                    $saved = '用户组已更新';
                }
            } catch (\Throwable $e) {
                Util::flash($e->getMessage(), 'err');
            }
        }
        Util::redirect('index.php?r=admin.groups' . ($saved !== '' ? '&ok=1' : ''));
    }
    $groups = DB::all('SELECT * FROM user_groups ORDER BY position, id');
    $counts = [];
    foreach (DB::all('SELECT role, COUNT(*) AS c FROM users GROUP BY role') as $r) {
        $counts[(string) $r['role']] = (int) $r['c'];
    }
    // 实习 / 正式会员都在 member 档，人数要按 group_id 单独数
    $groupCounts = [];
    foreach (DB::all('SELECT group_id, COUNT(*) AS c FROM users WHERE group_id IS NOT NULL GROUP BY group_id') as $r) {
        $groupCounts[(int) $r['group_id']] = (int) $r['c'];
    }
    $perms = [];
    $editable = [];
    foreach ($groups as $g) {
        $perms[(int) $g['id']] = \App\Group::perms((int) $g['id']);
        $editable[(int) $g['id']] = \App\Group::editable($g);
    }
    $registry = [];
    foreach (Perm::GROUP_KEYS as $k) {
        $registry[$k] = Perm::REGISTRY[$k] ?? ['forum', $k, 'member'];
    }
    $permGroups = Perm::GROUPS;
    // 转正候选：同为会员档的组（实习 → 正式，也允许正式 → 自建会员组）
    $promoteTargets = array_values(array_filter($groups, fn ($g) => (string) $g['tier'] === 'member'));
    $view->adminPage('admin/groups', compact('groups', 'counts', 'groupCounts', 'perms', 'editable', 'registry', 'permGroups', 'promoteTargets', 'saved'), '用户组');
}



function adminWords(?array $me, $view): void
{
    adminGuard($me, 'admin.settings');
    $action = (string) Util::get('act', 'list');
    if (Util::isPost()) {
        if ($action === 'add') {
            DB::insert('word_filters', [
                'word' => trim((string) Util::post('word', '')),
                'match_type' => Util::post('match_type', 'contains') === 'exact' ? 'exact' : 'contains',
                'action' => in_array(Util::post('action', 'review'), ['block', 'review', 'replace']) ? Util::post('action') : 'review',
                'replacement' => trim((string) Util::post('replacement', '')),
                'is_active' => 1,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            Util::flash('词已添加');
        } elseif ($action === 'delete') {
            DB::run('DELETE FROM word_filters WHERE id = ?', [(int) Util::post('id', 0)]);
            Util::flash('词已删除');
        } elseif ($action === 'import') {
            // 导入内置常用词表（幂等：已存在的词会跳过）
            $n = \App\WordFilter::seedDefaults();
            Util::flash($n > 0 ? '已导入 ' . $n . ' 条常用词' : '常用词已全部存在，无需重复导入');
        } elseif ($action === 'toggle') {
            DB::run('UPDATE word_filters SET is_active = 1 - is_active WHERE id = ?', [(int) Util::post('id', 0)]);
        }
        Util::redirect('index.php?r=admin.words');
    }
    $words = DB::all('SELECT * FROM word_filters ORDER BY id DESC');
    $view->adminPage('admin/words', compact('words'), '敏感词库');
}
