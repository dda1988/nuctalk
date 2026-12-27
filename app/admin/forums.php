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
