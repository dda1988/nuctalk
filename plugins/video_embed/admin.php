<?php
/**
 * 视频嵌入 —— 后台管理（入口 index.php?r=admin.plugin&slug=video_embed）。
 *
 * 只做两件事：基本开关、适用版块与用户组白名单。不需要建表或迁移。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\DB;
use Core\Schema;
use Core\Util;
use Core\View;

return static function (array $me, View $view): void {
    require_once __DIR__ . '/lib.php';

    if (Util::isPost()) {
        Util::checkCsrf();
        try {
            $mode = (string) Util::post('forum_scope', 'all');
            if ($mode === 'some') {
                $ids = [];
                foreach ((array) Util::post('forums', []) as $id) {
                    $id = (int) $id;
                    if ($id > 0) $ids[$id] = true;
                }
                $ids = array_keys($ids);
                if (! $ids) {
                    throw new \InvalidArgumentException('选了「仅限指定版块」，至少要勾选一个版块');
                }
                Schema::saveSetting('video_embed.forums', (string) json_encode($ids));
            } else {
                Schema::saveSetting('video_embed.forums', '');
            }

            $gmode = (string) Util::post('group_scope', 'all');
            if ($gmode === 'some') {
                $valid = [];
                foreach (\App\Group::all() as $g) {
                    $valid[(string) $g['slug']] = true;
                }
                $picked = [];
                foreach ((array) Util::post('groups', []) as $s) {
                    $s = strtolower(trim((string) $s));
                    if ($s !== '' && isset($valid[$s])) $picked[$s] = true;
                }
                $picked = array_keys($picked);
                if (! $picked) {
                    throw new \InvalidArgumentException('选了「仅限指定用户组」，至少要勾选一个用户组');
                }
                Schema::saveSetting('video_embed.groups', (string) json_encode($picked));
            } else {
                Schema::saveSetting('video_embed.groups', '');
            }

            Schema::saveSetting('video_embed.danmaku', ! empty($_POST['danmaku']) ? '1' : '0');
            Schema::saveSetting('video_embed.cover', ! empty($_POST['cover']) ? '1' : '0');
            Schema::saveSetting('video_embed.show_link', ! empty($_POST['show_link']) ? '1' : '0');
            Schema::saveSetting('video_embed.max_per_post', (string) max(1, min(20, (int) Util::post('max_per_post', 5))));
            ve_cfg(true);
            Util::flash('视频嵌入设置已保存');
        } catch (\Throwable $e) {
            Util::flash($e->getMessage(), 'err');
        }
        Util::redirect('index.php?r=admin.plugin&slug=video_embed');
    }

    $cfg = ve_cfg(true);
    $forums = DB::all('SELECT id, name, type, parent_id FROM ' . DB::table('forums') . ' ORDER BY position, id');
    $groups = \App\Group::all();

    ob_start();
    include __DIR__ . '/views/admin.php';
    $html = (string) ob_get_clean();
    $view->adminRaw($html, '视频嵌入');
};
