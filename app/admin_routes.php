<?php
/**
 * 后台路由处理（由 index.php require 进来）
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\Auth;
use Core\DB;
use Core\Perm;
use Core\Util;

function adminGuard(?array $me, string $perm = 'admin.access'): array
{
    if (! $me) {
        Util::flash('请先登录');
        Util::redirect('index.php?r=user.login');
    }
    Perm::require($me, $perm);
    return $me;
}

function adminDashboard(?array $me, $view): void
{
    adminGuard($me);
    $stats = [
        'users' => (int) DB::scalar('SELECT COUNT(*) FROM users'),
        'threads' => (int) DB::scalar('SELECT COUNT(*) FROM threads WHERE deleted_at IS NULL'),
        'posts' => (int) DB::scalar('SELECT COUNT(*) FROM posts WHERE deleted_at IS NULL'),
        'pending' => (int) DB::scalar("SELECT COUNT(*) FROM posts WHERE status='pending'"),
    ];
    $view->adminPage('admin/dashboard', compact('stats'), '控制台');
}

function adminForums(?array $me, $view): void
{
    adminGuard($me, 'admin.forum');
    // act 可能来自查询串（编辑/删除链接），也可能来自表单体
    $action = (string) (Util::post('act', '') ?: Util::get('act', 'list'));
    if (Util::isPost()) {
        if ($action === 'move') {
            // 列表页的 ↑↓：同一父级内换一位。排序值用不用手填了，这里统一维护。
            \App\Forum::moveForum((int) Util::post('id', 0), (string) Util::post('dir', 'up'));
            Util::redirect('index.php?r=admin.forums');
        } elseif ($action === 'save') {
            $id = (int) Util::post('id', 0);
            $old = $id > 0 ? DB::one('SELECT * FROM forums WHERE id = ?', [$id]) : null;
            if ($id > 0 && ! $old) {
                Util::flash('版块不存在，可能已被删除', 'warn');
                Util::redirect('index.php?r=admin.forums');
            }
            // 类型是结构而不是属性：编辑时锁定库里的类型，新建时由入口决定
            // （「新建分区」还是「新建版块」）。允许中途改类型会把子版块变成孤儿、
            // 或者让已有主题挂在一个不能发帖的分区上。
            $type = $old ? (string) $old['type']
                : (Util::post('type', 'forum') === 'category' ? 'category' : 'forum');
            $data = [
                'name' => trim((string) Util::post('name', '')),
                'slug' => strtolower(trim((string) Util::post('slug', ''))),
                'description' => trim((string) Util::post('description', '')),
                'type' => $type,
                'status' => Util::post('status', 'open') === 'closed' ? 'closed' : 'open',
                'icon' => trim((string) Util::post('icon', '')),
                'parent_id' => ((int) Util::post('parent_id', 0)) ?: null,
                // 本版审核：勾上后该版块的新主题/回复先进入待审队列（管理组不受影响）
                'moderate' => Util::post('moderate', '0') === '1' ? 1 : 0,
                // 分区下版块的排列方式：0/1 = 单列明细，2/3/4 = 网格列数。
                // 只认这三个值，其它（包括手改表单填的 9）一律回到单列。
                'cols' => in_array((int) Util::post('cols', 0), [2, 3, 4], true) ? (int) Util::post('cols', 0) : 0,
            ];
            $icons = ['chat', 'tech', 'qa', 'notice', 'resource', 'photo', 'music', 'movie', 'game', 'food',
                      'travel', 'sport', 'pet', 'job', 'study', 'finance', 'car', 'health', 'market', 'admin'];
            if ($data['icon'] !== '' && ! in_array($data['icon'], $icons, true)) {
                $data['icon'] = '';
            }
            if ($data['type'] === 'category') {
                $data['icon'] = null;
                $data['parent_id'] = null;
                $data['moderate'] = 0; // 分区不承载内容，审核开关只在版块上有意义
            } else {
                // 只允许两级：分区（一级）→ 版块（二级）。
                // 如果选中的上级其实是个版块（老数据或手工改表单），把它拉平到那个版块所属的分区，
                // 而不是直接拒收——后台点一次保存不该报错。
                if ($data['parent_id'] !== null) {
                    $parent = DB::one('SELECT id, type, parent_id FROM forums WHERE id = ?', [$data['parent_id']]);
                    if (! $parent) {
                        $data['parent_id'] = null;
                    } elseif ($parent['type'] !== 'category') {
                        $data['parent_id'] = $parent['parent_id'] !== null ? (int) $parent['parent_id'] : null;
                    }
                }
            }
            if ($data['parent_id'] !== null && $data['parent_id'] === $id) {
                $data['parent_id'] = null; // 别把自己当自己的上级
            }
            // slug 是版块的 URL 标识，必须唯一（老库里可能有重复，所以用排除自身的写法）
            $dupSlug = DB::scalar('SELECT id FROM forums WHERE slug = ? AND id <> ?', [$data['slug'], $id]);
            if ($data['name'] === '' || $data['slug'] === '') {
                Util::flash('名称和标识不能为空', 'warn');
            } elseif (! preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $data['slug'])) {
                Util::flash('标识只能用英文字母、数字、下划线和短横线', 'warn');
            } elseif ($dupSlug) {
                Util::flash('标识「' . $data['slug'] . '」已被其他版块占用，换一个', 'warn');
            } else {
                // 版块没选上级时，自动挂到第一个分区下——否则它建出来了但首页「未分区」里才看得到。
                // 全新站点一个分区都没有时，顺手建一个「默认分区」，避免版块无处安放。
                if ($data['type'] === 'forum' && $data['parent_id'] === null) {
                    $firstCat = DB::scalar('SELECT id FROM forums WHERE type = ? ORDER BY position, id LIMIT 1', ['category']);
                    if (! $firstCat) {
                        $catSlug = 'default-category';
                        for ($i = 2; DB::scalar('SELECT id FROM forums WHERE slug = ?', [$catSlug]); $i++) {
                            $catSlug = 'default-category-' . $i;
                        }
                        $firstCat = DB::insert('forums', [
                            'name' => '默认分区',
                            'slug' => $catSlug,
                            'description' => '还没有分区时自动创建，可在版块管理里改名',
                            'type' => 'category',
                            'status' => 'open',
                            'position' => 1,
                            'created_at' => gmdate('Y-m-d H:i:s'),
                            'updated_at' => gmdate('Y-m-d H:i:s'),
                        ]);
                    }
                    $data['parent_id'] = (int) $firstCat;
                }
                // 排序：新建排在同级最后，编辑保留原值。
                // 表单不再给数字输入框（列表页有 ↑↓），但接口/脚本仍可显式传 position。
                $posIn = Util::post('position', null);
                if ($old) {
                    $data['position'] = ($posIn === null || $posIn === '')
                        ? (int) $old['position'] : (int) $posIn;
                } elseif ($posIn !== null && $posIn !== '') {
                    $data['position'] = (int) $posIn;
                } else {
                    $data['position'] = 1 + (int) DB::scalar(
                        $data['type'] === 'category'
                            ? 'SELECT COALESCE(MAX(position),0) FROM forums WHERE type = ? AND parent_id IS NULL'
                            : 'SELECT COALESCE(MAX(position),0) FROM forums WHERE type = ? AND parent_id = ?',
                        $data['type'] === 'category' ? ['category'] : ['forum', (int) $data['parent_id']]
                    );
                }
                if ($id > 0) {
                    DB::update('forums', $data, 'id = :id', [':id' => $id]);
                    Util::flash('版块已更新');
                } else {
                    $data['created_at'] = $data['updated_at'] = gmdate('Y-m-d H:i:s');
                    $newId = DB::insert('forums', $data);
                    Util::flash('版块「' . $data['name'] . '」已创建，前台已可见（新建的版块排在最后，可调整排序）');
                    \App\User::audit((int) $me['id'], 'forum.create', 'forum', $newId);
                }
                // 访问控制与「本版版主」跟版块一起保存。新建时用刚拿到的 id。
                $savedId = $id > 0 ? $id : (int) ($newId ?? 0);
                if ($savedId > 0) {
                    \App\Forum::saveDeniedGroups($savedId, (array) Util::post('deny_groups', []));
                    \App\Forum::saveModerators($savedId, (array) Util::post('moderators', []));
                    // 可发帖用户组：勾了「启用」才写白名单，取消勾选就整段删掉
                    \App\Forum::savePostGate(
                        $savedId,
                        (string) Util::post('post_gate', '') === '1',
                        (array) Util::post('post_groups', [])
                    );
                    \App\User::audit((int) $me['id'], 'forum.access', 'forum', $savedId);
                }
            }
            Util::redirect('index.php?r=admin.forums');
        } elseif ($action === 'delete') {
            $id = (int) Util::post('id', 0);
            $forum = DB::one('SELECT id, type FROM forums WHERE id = ?', [$id]);
            if (! $forum) {
                Util::flash('版块不存在', 'warn');
                Util::redirect('index.php?r=admin.forums');
            }
            if ($forum['type'] === 'category') {
                $childCount = (int) DB::scalar('SELECT COUNT(*) FROM forums WHERE parent_id = ?', [$id]);
                if ($childCount > 0) {
                    Util::flash('这个分区下还有 ' . $childCount . ' 个版块，请先把它们移走或删除', 'warn');
                    Util::redirect('index.php?r=admin.forums');
                }
            }
            // 级联清理：附件 → 修订 → 投票 → 标签关联 → 帖子 → 主题 → 版块
            // 注意顺序：修订和附件都依赖 posts，必须在删 posts 之前处理（之前写成之后，结果一条都没删掉）
            $threadIds = array_column(DB::all('SELECT id FROM threads WHERE forum_id = ?', [$id]), 'id');
            $orphanFiles = [];
            $orphanRemote = [];
            DB::tx(function () use ($id, $threadIds, &$orphanFiles, &$orphanRemote) {
                if ($threadIds) {
                    $ph = implode(',', array_fill(0, count($threadIds), '?'));
                    $postIds = array_column(DB::all("SELECT id FROM posts WHERE thread_id IN ($ph)", $threadIds), 'id');
                    if ($postIds) {
                        $pp = implode(',', array_fill(0, count($postIds), '?'));
                        // 先记住要删的附件的物理文件名，事务提交后再删文件（事务里删文件回滚不了）
                        $orphanFiles = array_column(
                            DB::all("SELECT storage_key FROM attachments WHERE post_id IN ($pp)", $postIds),
                            'storage_key'
                        );
                        // 云端副本同理：先记候选 key，提交后通知插件复核引用再删对象
                        foreach (DB::all("SELECT remote_key, remote_opt_key FROM attachments WHERE post_id IN ($pp)", $postIds) as $rk) {
                            if (! empty($rk['remote_key'])) {
                                $orphanRemote[] = (string) $rk['remote_key'];
                            }
                            if (! empty($rk['remote_opt_key'])) {
                                $orphanRemote[] = (string) $rk['remote_opt_key'];
                            }
                        }
                        DB::run("DELETE FROM attachments WHERE post_id IN ($pp)", $postIds);
                        DB::run("DELETE FROM post_revisions WHERE post_id IN ($pp)", $postIds);
                    }
                    DB::run("DELETE FROM poll_options WHERE poll_id IN (SELECT id FROM polls WHERE thread_id IN ($ph))", $threadIds);
                    DB::run("DELETE FROM poll_votes WHERE poll_id IN (SELECT id FROM polls WHERE thread_id IN ($ph))", $threadIds);
                    DB::run("DELETE FROM polls WHERE thread_id IN ($ph)", $threadIds);
                    DB::run("DELETE FROM tag_thread WHERE thread_id IN ($ph)", $threadIds);
                    DB::run("DELETE FROM subscriptions WHERE thread_id IN ($ph)", $threadIds);
                    DB::run("DELETE FROM favorites WHERE thread_id IN ($ph)", $threadIds);
                    DB::run("DELETE FROM posts WHERE thread_id IN ($ph)", $threadIds);
                    DB::run("DELETE FROM threads WHERE id IN ($ph)", $threadIds);
                }
                // 版块没了，它的访问规则与版主名单也一起清掉
                DB::run('DELETE FROM forum_permissions WHERE forum_id = ?', [$id]);
                DB::run('DELETE FROM forum_moderators WHERE forum_id = ?', [$id]);
                DB::run('DELETE FROM forums WHERE id = ?', [$id]);
            });
            // 清理物理文件：秒传去重会让多条记录共用一个 storage_key，
            // 只有确认没有任何记录还在引用它时才删文件
            foreach (array_unique($orphanFiles) as $key) {
                if ($key === '' || $key === null) {
                    continue;
                }
                $still = (int) DB::scalar('SELECT COUNT(*) FROM attachments WHERE storage_key = ?', [$key]);
                if ($still === 0) {
                    $path = NUCTALK_DATA . '/uploads/' . basename((string) $key);
                    if (is_file($path)) {
                        @unlink($path);
                    }
                }
            }
            // 云端副本：本地清完再通知插件。插件会自己复核引用计数（秒传去重下可能还有别的帖子在用）
            \App\Attachment::firePurge($orphanRemote);
            \App\User::audit((int) $me['id'], 'forum.delete', 'forum', $id);
            Util::flash('版块及其全部内容已删除');
            Util::redirect('index.php?r=admin.forums');
        }
    }
    $forums = \App\Forum::forums();
    $edit = null;
    if ($action === 'edit') {
        $editId = (int) Util::get('id', 0);
        // 新建时 id=0，Forum::forum(0) 返回 null；这里给一个空数组，
        // 视图才知道「要显示表单」而不是「什么都不显示」
        $edit = $editId > 0 ? (\App\Forum::forum($editId) ?? []) : [];
        if ($editId <= 0) {
            // 入口决定类型：?new=category 建分区，其余（含直接点新建）建版块。
            // ?parent=N 用于「在本分区新建版块」，省掉选上级这一步。
            $edit['type'] = Util::get('new', 'forum') === 'category' ? 'category' : 'forum';
            $edit['parent_id'] = (int) Util::get('parent', 0);
        }
    }
    // 新建时把「上级」默认选到第一个分区，避免新建完不知道挂哪儿
    $firstCat = DB::scalar('SELECT id FROM forums WHERE type = ? ORDER BY position, id LIMIT 1', ['category']);
    // 版块级访问控制：可被禁止的组（管理层不可选）、当前已禁止的组、本版版主
    $editId = (int) ($edit['id'] ?? 0);
    $accessGroups = array_values(array_filter(
        DB::all('SELECT * FROM user_groups ORDER BY position, id'),
        static fn (array $g): bool => ! in_array((string) $g['tier'], ['admin', 'founder'], true)
    ));
    $deniedGroups = $editId > 0 ? \App\Forum::deniedGroupSlugs($editId) : [];
    // null = 未启用发帖组限制；[] = 已启用但没勾任何组（仅管理层可发）
    $postGate = $editId > 0 ? \App\Forum::postGate($editId) : null;
    $moderatorIds = $editId > 0 ? \App\Forum::moderatorIds($editId) : [];
    // 版主候选人：版主、管理员、创始人都可以被任命为某版块版主（挂名）。
    // 管理员/创始人原本就有全站权限，挂名只影响版块页的版主名单显示，不改变实际权限。
    $moderatorUsers = DB::all("SELECT id, username, status, role FROM users WHERE role IN ('moderator','admin','founder') ORDER BY CASE role WHEN 'founder' THEN 0 WHEN 'admin' THEN 1 ELSE 2 END, username");
    // 列表页的「访问限制」摘要：一次聚合，别在循环里逐个版块查
    $denyCounts = [];
    foreach (DB::all(
        "SELECT forum_id, COUNT(*) AS c FROM forum_permissions
         WHERE subject_type = 'group' AND permission_key = 'forum.view' AND effect = 'deny'
         GROUP BY forum_id"
    ) as $r) {
        $denyCounts[(int) $r['forum_id']] = (int) $r['c'];
    }
    $modCounts = [];
    foreach (DB::all('SELECT forum_id, COUNT(*) AS c FROM forum_moderators GROUP BY forum_id') as $r) {
        $modCounts[(int) $r['forum_id']] = (int) $r['c'];
    }
    // 发帖组限制的列表摘要：哪些版块启用了、各允许几个组
    $gateCounts = [];
    foreach (DB::all(
        "SELECT forum_id, COUNT(*) AS c FROM forum_permissions
         WHERE subject_type = 'group' AND permission_key = 'post.gate'
         GROUP BY forum_id"
    ) as $r) {
        $gateCounts[(int) $r['forum_id']] = (int) $r['c'];
    }
    $gatedIds = array_map('intval', array_column(DB::all(
        "SELECT forum_id FROM forum_permissions
         WHERE subject_type = 'forum' AND permission_key = 'post.gate'"
    ), 'forum_id'));
    $view->adminPage('admin/forums', compact(
        'forums', 'edit', 'firstCat', 'accessGroups', 'deniedGroups', 'moderatorIds', 'moderatorUsers',
        'denyCounts', 'modCounts', 'postGate', 'gateCounts', 'gatedIds'
    ), '版块管理');
}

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
        require __DIR__ . '/penalty_routes.php';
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

function adminModeration(?array $me, $view): void
{
    adminGuard($me, 'moderation.queue');
    // act 既可能来自链接（审核队列用 ?act=approve），也可能来自主题页的按钮（表单体），两处都要认
    $action = (string) (Util::post('act', '') ?: Util::get('act', 'list'));
    if (Util::isPost()) {
        $id = (int) (Util::post('id', 0) ?: Util::get('id', 0));
        $tid = (int) (Util::post('thread_id', 0) ?: Util::get('thread_id', 0));
        $pid = (int) (Util::post('post_id', 0) ?: Util::get('post_id', 0));
        $backToThread = false;
        $done = '';
        $logAction = '';
        $redirect = '';
        $logged = false;

        if ($action === 'approve' || $action === 'reject') {
            // 审核动作必须限定在「这个楼层所属版块」的管辖范围内。
            // 只判 moderation.queue 会让 A 版版主批准/驳回 B 版的待审内容。
            $target = DB::one('SELECT p.id, t.forum_id FROM posts p JOIN threads t ON t.id = p.thread_id WHERE p.id = ?', [$id]);
            if (! $target) Util::abort(404, '内容不存在');
            Perm::require($me, 'moderation.queue', (int) $target['forum_id']);
            // 走 Forum::publishPost()：顺带补上发帖时没记的版块计数、最后回复，并通知作者
            $ok = $action === 'approve'
                ? \App\Forum::publishPost($id)
                : \App\Forum::rejectPost($id, mb_substr(trim((string) Util::post('reason', '')), 0, 120));
            $done = $action === 'approve'
                ? ($ok ? '已通过，内容现在对所有人可见' : '该内容已通过或不存在')
                : ($ok ? '已驳回，作者会收到通知' : '该内容已处理过');
        } elseif ($pid > 0 && in_array($action, ['post-hide', 'post-unhide', 'post-delete'], true)) {
            // 单楼层版务：隐藏 / 恢复 / 删除。首帖跟随主题走，不在这里处理。
            $post = DB::one('SELECT id, thread_id, floor, is_first, status, user_id FROM posts WHERE id = ?', [$pid]);
            if (! $post) Util::abort(404, '楼层不存在');
            if ((int) $post['is_first'] === 1) {
                Util::flash('主楼请用主题管理里的「删除主题」', 'warn');
                Util::redirect('index.php?r=thread.view&id=' . (int) $post['thread_id']);
            }
            $tid = (int) $post['thread_id'];
            $thread = DB::one('SELECT id, forum_id, title FROM threads WHERE id = ?', [$tid]);
            if (! $thread) Util::abort(404, '主题不存在');
            $fid = (int) $thread['forum_id'];
            $backToThread = true;

            if ($action === 'post-hide') {
                Perm::require($me, 'post.hide', $fid);
                DB::run('UPDATE posts SET status = ?, updated_at = ? WHERE id = ?', ['hidden', gmdate('Y-m-d H:i:s'), $pid]);
                $logAction = 'post_hide';
                $done = '楼层已隐藏（普通用户看到占位说明）';
            } elseif ($action === 'post-unhide') {
                Perm::require($me, 'post.hide', $fid);
                DB::run('UPDATE posts SET status = ?, updated_at = ? WHERE id = ?', ['published', gmdate('Y-m-d H:i:s'), $pid]);
                $logAction = 'post_unhide';
                $done = '楼层已恢复显示';
            } elseif ($action === 'post-delete') {
                Perm::require($me, 'post.delete.any', $fid);
                $now = gmdate('Y-m-d H:i:s');
                DB::run('UPDATE posts SET deleted_at = ?, status = ?, updated_at = ? WHERE id = ?', [$now, 'deleted', $now, $pid]);
                $logAction = 'post_delete';
                $done = '楼层已删除（进入回收站）';
            }

            // 回复数 + 版块/作者计数一起收口：隐藏和删除都会改变版块的帖子数
            \App\Forum::settleThread($tid, [$fid]);
            DB::insert('moderation_actions', [
                'moderator_id' => (int) $me['id'],
                'action' => $logAction,
                'target_type' => 'post',
                'target_id' => $pid,
                'forum_id' => $fid,
                'reason' => mb_substr(trim((string) Util::post('reason', '')), 0, 255) ?: null,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $logged = true;
            // 楼层版务通知：隐藏 / 恢复 / 删除后告知楼层作者（操作者本人不通知）
            $postAuthor = (int) ($post['user_id'] ?? 0);
            if ($postAuthor > 0 && $postAuthor !== (int) $me['id']) {
                $postNote = [
                    'post_hide' => '被版主隐藏',
                    'post_unhide' => '已恢复显示',
                    'post_delete' => '被版主删除（移入回收站）',
                ][$logAction] ?? '';
                if ($postNote !== '') {
                    $floorNo = (int) ($post['floor'] ?? 0);
                    try {
                        \App\Forum::notify($postAuthor, 'mod', 'thread', $tid, (int) $me['id'],
                            '你在主题《' . (string) ($thread['title'] ?? '') . '》的回复'
                            . ($floorNo > 0 ? '（#' . $floorNo . ' 楼）' : '') . $postNote);
                    } catch (\Throwable $e) {
                        // 通知失败不影响版务操作本身
                    }
                }
            }
            $redirect = 'index.php?r=thread.view&id=' . $tid . ($action === 'post-delete' ? '' : '#post-' . $pid);
        } elseif ($tid > 0) {
            $thread = DB::one('SELECT id, forum_id, is_locked, is_pinned, is_featured, highlight, title, user_id FROM threads WHERE id = ?', [$tid]);
            if (! $thread) Util::abort(404, '主题不存在');
            $fid = (int) $thread['forum_id'];
            $backToThread = true;
            $moveName = '';

            if ($action === 'lock' || $action === 'unlock') {
                Perm::require($me, 'thread.lock', $fid);
                $to = $thread['is_locked'] ? 0 : 1;
                DB::run('UPDATE threads SET is_locked = ?, updated_at = ? WHERE id = ?', [$to, gmdate('Y-m-d H:i:s'), $tid]);
                $logAction = $to ? 'lock' : 'unlock';
                $done = $to ? '已锁定，普通用户不能继续回复' : '已解除锁定';
            } elseif ($action === 'pin') {
                // 3.5.0：置顶菜单改成下拉，带 scope（none/forum/category/site）。
                // 老主题/插件若仍提交不带 scope 的 pin，按原来的布尔切换处理，向后兼容。
                $scope = trim((string) Util::post('scope', ''));
                if ($scope !== '') {
                    // 分区/全站是跨版块操作，只有管理员能设；版主即使伪造表单也按
                    // 无权限处理（404，不泄露资源存在性），不能靠 setPin 里抛异常——
                    // 这里没有 try/catch，异常会变成 500。
                    if (in_array($scope, ['site', 'category'], true) && ! Perm::can($me, 'admin.content')) {
                        Util::abort(404, '页面不存在');
                    }
                    Perm::require($me, 'thread.pin', $fid);
                    try {
                        $done = \App\Forum::setPin($tid, $scope, $me);
                    } catch (\InvalidArgumentException $e) {
                        Util::flash($e->getMessage(), 'warn');
                        Util::redirect('index.php?r=thread.view&id=' . $tid);
                    }
                    $logAction = 'pin';
                } else {
                    Perm::require($me, 'thread.pin', $fid);
                    $to = $thread['is_pinned'] ? 0 : 1;
                    DB::run('UPDATE threads SET is_pinned = ?, pin_scope = ?, updated_at = ? WHERE id = ?',
                        [$to, $to ? 'forum' : 'none', gmdate('Y-m-d H:i:s'), $tid]);
                    $logAction = $to ? 'pin' : 'unpin';
                    $done = $to ? '已置顶（本版）' : '已取消置顶';
                }
            } elseif ($action === 'unpin') {
                Perm::require($me, 'thread.pin', $fid);
                \App\Forum::setPin($tid, 'none', $me);
                $logAction = 'unpin';
                $done = '已取消置顶';
            } elseif ($action === 'feature' || $action === 'unfeature') {
                Perm::require($me, 'thread.feature', $fid);
                $to = $thread['is_featured'] ? 0 : 1;
                DB::run('UPDATE threads SET is_featured = ?, updated_at = ? WHERE id = ?', [$to, gmdate('Y-m-d H:i:s'), $tid]);
                $logAction = $to ? 'feature' : 'unfeature';
                $done = $to ? '已设为精华' : '已取消精华';
            } elseif ($action === 'highlight') {
                Perm::require($me, 'thread.highlight', $fid);
                $color = (string) Util::post('color', '');
                if (! in_array($color, ['red', 'blue', 'green', 'orange'], true)) {
                    $color = 'red';
                }
                DB::run('UPDATE threads SET highlight = ?, updated_at = ? WHERE id = ?', [$color, gmdate('Y-m-d H:i:s'), $tid]);
                $logAction = 'highlight';
                $done = '已加亮标题';
            } elseif ($action === 'unhighlight') {
                Perm::require($me, 'thread.highlight', $fid);
                DB::run('UPDATE threads SET highlight = NULL, updated_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s'), $tid]);
                $logAction = 'unhighlight';
                $done = '已取消加亮';
            } elseif ($action === 'bold' || $action === 'unbold') {
                // 加粗与加亮共用「标题样式」权限：都是版主级操作，没必要再拆一个开关
                Perm::require($me, 'thread.highlight', $fid);
                $to = $action === 'bold' ? 1 : 0;
                DB::run('UPDATE threads SET title_bold = ?, updated_at = ? WHERE id = ?', [$to, gmdate('Y-m-d H:i:s'), $tid]);
                $logAction = $to ? 'bold' : 'unbold';
                $done = $to ? '标题已加粗' : '已取消加粗';
            } elseif ($action === 'delete') {
                Perm::require($me, 'thread.delete', $fid);
                $now = gmdate('Y-m-d H:i:s');
                DB::run('UPDATE threads SET deleted_at = ?, status = ?, updated_at = ? WHERE id = ?', [$now, 'deleted', $now, $tid]);
                DB::run('UPDATE posts SET deleted_at = ?, status = ? WHERE thread_id = ? AND deleted_at IS NULL', [$now, 'deleted', $tid]);
                // 版块计数、最后回复、作者计数一起收口（只 refreshForumLast 会留下虚高的数字）
                \App\Forum::settleThread($tid, [$fid]);
                $logAction = 'delete';
                $done = '主题已移入回收站';
                // 删除后主题页已不可访问，回到所属版块
                $backToThread = false;
                $redirect = 'index.php?r=forum.view&id=' . $fid;
            } elseif ($action === 'move') {
                // 3.5.0：移动改为「校验源版 + 目标版」，并且只有管理员能直移。
                // 版主的移动走 user.move.request（写申请单），由待办中心审核。
                Perm::require($me, 'thread.move', $fid);
                if (! Perm::can($me, 'admin.content')) {
                    Util::flash('版主移动主题需要提交申请，由管理员审核', 'warn');
                    Util::redirect('index.php?r=thread.view&id=' . $tid);
                }
                $to = (int) Util::post('forum_id', 0);
                $target = $to > 0 ? DB::one('SELECT id, name FROM forums WHERE id = ? AND type = ?', [$to, 'forum']) : null;
                if (! $target) {
                    Util::flash('目标版块不存在', 'warn');
                } elseif ($to === $fid) {
                    Util::flash('主题已经在该版块', 'warn');
                } else {
                    DB::run('UPDATE threads SET forum_id = ?, updated_at = ? WHERE id = ?', [$to, gmdate('Y-m-d H:i:s'), $tid]);
                    // 源版块减、目标版块加：靠重算，不靠 ±1
                    \App\Forum::settleThread($tid, [$fid, $to]);
                    $logAction = 'move';
                    $moveName = (string) $target['name'];
                    $done = '主题已移动到「' . $moveName . '」';
                    // 移动后原版块页已看不到它，直接把人送到新位置
                    $redirect = 'index.php?r=thread.view&id=' . $tid;
                    $backToThread = false;
                }
            }

            if ($done !== '' && ! $logged) {
                DB::insert('moderation_actions', [
                    'moderator_id' => (int) $me['id'],
                    'action' => $logAction,
                    'target_type' => 'thread',
                    'target_id' => $tid,
                    'forum_id' => $fid,
                    'reason' => mb_substr(trim((string) Util::post('reason', '')), 0, 255) ?: null,
                    'created_at' => gmdate('Y-m-d H:i:s'),
                ]);
                // 版务操作通知作者：置顶 / 加亮 / 加粗 / 精华 / 锁定 / 移动 / 删除
                // 通知类型用 mod（「版务」），与系统通知区分；同一主题多条未读会自动合并计数。
                $author = (int) ($thread['user_id'] ?? 0);
                if ($author > 0 && $author !== (int) $me['id']) {
                    $ttl = (string) ($thread['title'] ?? '');
                    $noteByAction = [
                        'lock' => '你的主题《' . $ttl . '》已被锁定，暂时不能回复',
                        'unlock' => '你的主题《' . $ttl . '》已解除锁定，可以继续回复',
                        'pin' => '你的主题《' . $ttl . '》' . $done,
                        'unpin' => '你的主题《' . $ttl . '》' . $done,
                        'feature' => '你的主题《' . $ttl . '》已被设为精华',
                        'unfeature' => '你的主题《' . $ttl . '》已取消精华',
                        'highlight' => '你的主题《' . $ttl . '》标题已被加亮',
                        'unhighlight' => '你的主题《' . $ttl . '》标题已取消加亮',
                        'bold' => '你的主题《' . $ttl . '》标题已被加粗',
                        'unbold' => '你的主题《' . $ttl . '》标题已取消加粗',
                        'delete' => '你的主题《' . $ttl . '》已被删除（移入回收站）',
                        'move' => '你的主题《' . $ttl . '》已移动到「' . $moveName . '」',
                    ];
                    $modNote = $noteByAction[$logAction] ?? '';
                    if ($modNote !== '') {
                        try {
                            \App\Forum::notify($author, 'mod', 'thread', $tid, (int) $me['id'], $modNote);
                        } catch (\Throwable $e) {
                            // 通知失败不影响版务操作本身
                        }
                    }
                }
            }
        }

        \App\User::audit((int) $me['id'], 'moderation.' . $action,
            $logged ? 'post' : ($backToThread || $tid ? 'thread' : 'post'), $logged ? $pid : ($tid ?: $id));
        Util::flash($done !== '' ? $done : '操作已提交', $done !== '' ? 'ok' : 'warn');
        Util::redirect($redirect !== '' ? $redirect : ($backToThread ? 'index.php?r=thread.view&id=' . $tid : 'index.php?r=admin.events'));
    }
    // 纯 GET 访问：这个页面已经并入待办中心，只保留 POST 处理器。
    // 帖内 8 个表单都 POST 到这里，所以路由不能删；但界面上不再需要这个列表页。
    Util::redirect('index.php?r=admin.events');
}

/** 待办中心：待审内容 + 举报 + 移动申请，三类事件一个入口 */
function adminEvents(?array $me, $view): void
{
    adminGuard($me, 'moderation.queue');
    include __DIR__ . '/admin_events.php';
    eventsRender($me, $view);
}

/** 内容管理：按用户/版块/状态筛选，批量删除/移动/审核 */
function adminContent(?array $me, $view): void
{
    adminGuard($me, 'admin.content');
    $action = (string) Util::get('act', 'list');
    if (Util::isPost()) {
        $ids = array_map('intval', (array) Util::post('ids', []));
        $ids = array_slice(array_filter($ids), 0, 100);
        // 列表里每行的快捷操作：通过 / 屏蔽 / 删除
        if ($action === 'row') {
            $pid = (int) Util::post('post_id', 0);
            $op = (string) Util::post('op', '');
            $post = DB::one('SELECT id, thread_id, is_first, status FROM posts WHERE id = ?', [$pid]);
            if (! $post) {
                Util::flash('帖子不存在', 'warn');
                Util::redirect('index.php?r=admin.content');
            }
            $now = gmdate('Y-m-d H:i:s');
            if ($op === 'publish') {
                // 首帖通过时主题状态、版块计数一起收口（publishPost 内部处理）
                $ok = \App\Forum::publishPost($pid);
                $msg = $ok ? '已通过' : '该内容已是发布状态';
            } elseif ($op === 'hide') {
                DB::run('UPDATE posts SET status = ?, updated_at = ? WHERE id = ?', ['hidden', $now, $pid]);
                $msg = '已屏蔽（访客看到占位说明）';
            } elseif ($op === 'delete') {
                DB::run('UPDATE posts SET deleted_at = ?, status = ?, updated_at = ? WHERE id = ?', [$now, 'deleted', $now, $pid]);
                if ((int) $post['is_first'] === 1) {
                    // 首帖被删 = 整条主题下线，同主题剩下的楼层一并进回收站
                    // （和主题管理里的「删除主题」同一套规则，否则前台留下标题在、楼层全空的空壳）
                    DB::run('UPDATE threads SET deleted_at = ?, status = ?, updated_at = ? WHERE id = ?', [$now, 'deleted', $now, (int) $post['thread_id']]);
                    DB::run('UPDATE posts SET deleted_at = ?, status = ? WHERE thread_id = ? AND deleted_at IS NULL', [$now, 'deleted', (int) $post['thread_id']]);
                }
                \App\Forum::settleThread((int) $post['thread_id']);
                $msg = '已删除（进入回收站）';
            } elseif ($op === 'restore') {
                $fid = (int) DB::scalar('SELECT forum_id FROM threads WHERE id = ?', [(int) $post['thread_id']]);
                Perm::require($me, 'post.restore', $fid);
                // 首帖恢复时整条主题一起回来（restorePost 内部会识别 is_first），计数由它重算
                $ok = \App\Forum::restorePost($pid);
                $msg = $ok ? '已从回收站恢复' : '该内容不在回收站';
            } else {
                $msg = '未知操作';
            }
            if (in_array($op, ['publish', 'hide', 'delete', 'restore'], true)) {
                DB::insert('moderation_actions', [
                    'moderator_id' => (int) $me['id'],
                    'action' => 'post_' . $op,
                    'target_type' => 'post',
                    'target_id' => $pid,
                    'forum_id' => null,
                    'reason' => null,
                    'created_at' => $now,
                ]);
                \App\User::audit((int) $me['id'], 'content.row.' . $op, 'post', $pid);
            }
            Util::flash($msg);
            Util::redirect((string) (Util::post('back', '') ?: 'index.php?r=admin.content'));
        }
        if ($ids && $action === 'delete') {
            $now = gmdate('Y-m-d H:i:s');
            $ph = implode(',', array_fill(0, count($ids), '?'));
            // 先看清这批里哪些是「首帖」：首帖被删意味着整条主题下线。
            // 原来批量这条只改 posts，主题仍是 published，前台就变成标题在、楼层全空的空壳。
            $rows = DB::all("SELECT id, thread_id, is_first FROM posts WHERE id IN ($ph) AND deleted_at IS NULL", $ids);
            DB::run("UPDATE posts SET deleted_at = ?, status = 'deleted' WHERE id IN ($ph) AND deleted_at IS NULL",
                array_merge([$now], $ids));
            $touched = [];
            foreach ($rows as $row) {
                $tid = (int) $row['thread_id'];
                $touched[$tid] = true;
                if ((int) $row['is_first'] === 1) {
                    DB::run('UPDATE threads SET deleted_at = ?, status = ?, updated_at = ? WHERE id = ? AND deleted_at IS NULL',
                        [$now, 'deleted', $now, $tid]);
                    DB::run('UPDATE posts SET deleted_at = ?, status = ? WHERE thread_id = ? AND deleted_at IS NULL',
                        [$now, 'deleted', $tid]);
                }
            }
            // 每条受影响的主题只收尾一次：回复数、版块计数、最后回复、作者计数
            foreach (array_keys($touched) as $tid) {
                \App\Forum::settleThread((int) $tid);
            }
            \App\User::audit((int) $me['id'], 'content.delete', 'post', 0);
            Util::flash('已删除 ' . count($rows) . ' 篇帖子');
        } elseif ($ids && $action === 'publish') {
            // 批量通过必须走和单行「通过」相同的收口逻辑：首帖放行时同步 threads.status、
            // 版块计数和最后回复。原来只改 posts.status，前台仍然 404，属于假放行。
            $done = 0;
            foreach ($ids as $pid) {
                if (\App\Forum::publishPost((int) $pid)) {
                    $done++;
                }
            }
            \App\User::audit((int) $me['id'], 'content.publish', 'post', 0);
            Util::flash('已通过 ' . $done . ' 篇帖子');
        }
        Util::redirect('index.php?r=admin.content');
    }
    $where = ['1=1'];
    $params = [];
    if (($status = (string) Util::get('status', '')) !== '') { $where[] = 'p.status = ?'; $params[] = $status; }
    if (($fid = (int) Util::get('forum_id', 0)) > 0) { $where[] = 't.forum_id = ?'; $params[] = $fid; }
    if (($author = trim((string) Util::get('author', ''))) !== '') { $where[] = 'u.username = ?'; $params[] = $author; }
    $w = implode(' AND ', $where);
    $total = (int) DB::scalar("SELECT COUNT(*) FROM posts p JOIN threads t ON t.id=p.thread_id JOIN users u ON u.id=p.user_id WHERE $w", $params);
    [$pg, $off, $lim] = array_values(Util::paginate($total, 20));
    $posts = DB::all("SELECT p.id, p.floor, p.status, p.content_md, p.created_at, u.username, t.id AS thread_id, t.title
                      FROM posts p JOIN threads t ON t.id=p.thread_id JOIN users u ON u.id=p.user_id
                      WHERE $w ORDER BY p.id DESC LIMIT " . (int) $lim . ' OFFSET ' . (int) $off, $params);
    $forums = \App\Forum::forums();
    $view->adminPage('admin/content', compact('posts', 'pg', 'forums', 'total'), '内容管理');
}

/** 举报管理 */
function adminReports(?array $me, $view): void
{
    adminGuard($me, 'moderation.queue');
    $action = (string) Util::get('act', 'list');
    if (Util::isPost()) {
        $id = (int) Util::post('id', 0);
        $decision = (string) Util::post('decision', '');
        if ($id > 0 && in_array($decision, ['resolved', 'dismissed'], true)) {
            // 列表按版主管辖范围过滤过，但处理入口原先没有同样的校验：
            // 直接 POST 一个列表里看不到的举报 id 就能越权驳回。这里补上同一把锁。
            if (! Perm::can($me, 'admin.content')) {
                $scope = DB::one("SELECT COALESCE(tp.forum_id, tt.forum_id) AS forum_id
                                  FROM reports r
                                  LEFT JOIN posts p ON r.target_type = 'post' AND p.id = r.target_id
                                  LEFT JOIN threads tp ON tp.id = p.thread_id
                                  LEFT JOIN threads tt ON r.target_type = 'thread' AND tt.id = r.target_id
                                  WHERE r.id = ?", [$id]);
                $fid = (int) ($scope['forum_id'] ?? 0);
                if (! $scope || $fid <= 0 || ! Perm::can($me, 'moderation.queue', $fid)) {
                    Util::flash('无权处理该举报', 'warn');
                    Util::redirect('index.php?r=admin.events');
                }
            }
            DB::run('UPDATE reports SET status = ?, handler_id = ?, handled_at = ? WHERE id = ?',
                [$decision === 'resolved' ? 'resolved' : 'dismissed', $me['id'], gmdate('Y-m-d H:i:s'), $id]);
            \App\User::audit((int) $me['id'], 'report.' . $decision, 'report', $id);

            // 3.5.0：举报栏「同时处罚作者」（可选）。表单带上 penalize=1 时，
            // 在同一次提交里把处罚也下下去，管理员不用再跳一趟。
            $penType = (string) Util::post('penalty_type', '');
            $msg = $decision === 'resolved' ? '已标记处理' : '已驳回举报';
            if ($decision === 'resolved' && in_array($penType, ['warning', 'mute', 'ban'], true)) {
                // 作者取「被举报的那一条」：帖子用 p.user_id，主题用 tt.user_id。
                // 早先写成 COALESCE(tp.user_id, tt.user_id)，取的是主题作者——
                // 举报的是 5 楼的回复，被处罚的却是楼主，属于处罚错人。
                $hit = DB::one("SELECT COALESCE(p.user_id, tt.user_id) AS author_id,
                                       COALESCE(tp.forum_id, tt.forum_id) AS forum_id
                                FROM reports r
                                LEFT JOIN posts p ON r.target_type='post' AND p.id=r.target_id
                                LEFT JOIN threads tp ON tp.id=p.thread_id
                                LEFT JOIN threads tt ON r.target_type='thread' AND tt.id=r.target_id
                                WHERE r.id = ?", [$id]);
                $targetId = (int) ($hit['author_id'] ?? 0);
                $tFid = (int) ($hit['forum_id'] ?? 0);
                if ($targetId > 0) {
                    try {
                        // 范围不能一律写全站：版主的处罚权限只在自己管的版块内，
                        // 全站范围会被 Penalty::issue() 直接拒掉，一键处罚对版主等于永远失败。
                        // 管理员走全站；版主落到这条举报所在版块。
                        $siteWide = Perm::can($me, 'admin.content');
                        $scopeType = $siteWide ? 'site' : 'forum';
                        $scopeId = $siteWide ? null : $tFid;
                        $daysRaw = (string) Util::post('penalty_days', '');
                        $days = $daysRaw === '' ? null : (int) $daysRaw;
                        if (! $siteWide) {
                            // 版主没有「永久」：没填或超过可设上限，就落到上限（默认 7 天）
                            $maxDays = \App\Penalty::maxDays($me);
                            if ($days === null || ($maxDays !== null && $days > $maxDays)) {
                                $days = $maxDays;
                            }
                        }
                        \App\Penalty::issue($me, $targetId, $penType, $scopeType, $scopeId, $days,
                            trim((string) Util::post('penalty_reason', '')) ?: '举报核实后处理',
                            ['source' => 'report', 'source_id' => $id]);
                        $msg = '举报已处理，并已对作者执行' . (\App\Penalty::TYPES[$penType] ?? '处罚');
                    } catch (\Throwable $e2) {
                        $msg = '举报已处理，但处罚未执行：' . $e2->getMessage();
                    }
                }
            }
            Util::flash($msg);
        }
        Util::redirect('index.php?r=admin.events');
    }
    // 纯 GET：这一页已并入待办中心，只保留表单处理器
    Util::redirect('index.php?r=admin.events');
}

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
                $result = '过期数据已清理';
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

/** 插件管理：启用/停用，展示可用钩子 */
function adminPlugins(?array $me, $view): void
{
    adminGuard($me, 'admin.settings');
    if (Util::isPost()) {
        $slug = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) Util::post('slug', ''));
        $enable = Util::post('act') === 'enable';
        if ($slug && \Core\Plugin::setEnabled($slug, $enable)) {
            \App\User::audit((int) $me['id'], 'plugin.' . ($enable ? 'enable' : 'disable'), 'plugin', 0);
            Util::flash($enable ? '插件已启用' : '插件已停用');
        }
        Util::redirect('index.php?r=admin.plugins');
    }
    $plugins = \Core\Plugin::all();
    $hooks = \Core\Plugin::HOOKS;
    $view->adminPage('admin/plugins', compact('plugins', 'hooks'), '插件管理');
}

/**
 * 插件自己的管理页：plugins/<slug>/admin.php 返回一个可调用函数。
 * 未启用、没有声明 admin、或文件缺失都当成 404，避免出现空白后台页。
 */
function adminPlugin(?array $me, $view): void
{
    adminGuard($me, 'admin.settings');
    $slug = (string) preg_replace('/[^a-zA-Z0-9_-]/', '', (string) Util::get('slug', ''));
    $plugins = \Core\Plugin::all();
    $p = $plugins[$slug] ?? null;
    if (! $p || ! $p['enabled'] || empty($p['admin'])) {
        Util::abort(404, '插件未启用或没有管理页');
    }
    $file = NUCTALK_ROOT . '/plugins/' . $slug . '/admin.php';
    if (! is_file($file)) {
        Util::abort(404, '插件没有管理页');
    }
    $fn = require $file;
    if (! is_callable($fn)) {
        Util::abort(500, '插件管理页损坏');
    }
    $fn($me, $view);
}

/**
 * 版本更新：看看 Gitee 上有没有比当前程序更新的发行版。
 *
 * 只提醒、不代劳——程序跑在别人的虚拟主机上，自动下载和自动覆盖文件
 * 一律不做。站长点按钮去 Gitee 自己下、自己覆盖，心里有数。
 */
function adminUpdate(?array $me, $view): void
{
    adminGuard($me, 'admin.settings');

    $check = null;
    if (Util::isPost()) {
        // 「立即检查」按钮：无视 6 小时缓存重新拉一次（CSRF 已在入口统一校验）
        $check = \App\Update::check(true);
        Util::flash($check['ok'] ? '已重新检查' : '检查失败：' . $check['error'], $check['ok'] ? 'ok' : 'warn');
        Util::redirect('index.php?r=admin.update');
    }

    $check = \App\Update::check();
    $hasNew = \App\Update::hasNew($check);
    $current = \App\Update::current();
    $view->adminPage('admin/update', compact('check', 'hasNew', 'current'), '版本更新');
}
