<?php
/**
 * 首页轮播与榜单后台：轮播图增删改、启停排序，以及整块区域的显示设置。
 * 入口 index.php?r=admin.plugin&slug=home_hero
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

return function (array $me, \Core\View $view): void {
    require_once __DIR__ . '/lib.php';
    hero_install();

    $t = \Core\DB::table('hero_slides');
    $act = (string) (\Core\Util::post('act', '') ?: \Core\Util::get('act', 'list'));

    if (\Core\Util::isPost()) {
        try {
            if ($act === 'delete') {
                $id = (int) \Core\Util::post('id', 0);
                $row = \Core\DB::one("SELECT * FROM {$t} WHERE id = ?", [$id]);
                if ($row) {
                    hero_remove_image((string) $row['image']);
                    \Core\DB::run("DELETE FROM {$t} WHERE id = ?", [$id]);
                    \Core\Util::flash('轮播图已删除');
                }
            } elseif ($act === 'toggle') {
                \Core\DB::run("UPDATE {$t} SET is_active = 1 - is_active WHERE id = ?", [(int) \Core\Util::post('id', 0)]);
                \Core\Util::flash('状态已切换');
            } elseif ($act === 'settings') {
                \Core\Schema::saveSetting('hero.slides', ! empty($_POST['show_slides']) ? '1' : '0');
                \Core\Schema::saveSetting('hero.lists', ! empty($_POST['show_lists']) ? '1' : '0');
                \Core\Schema::saveSetting('hero.list_count', (string) max(3, min(8, (int) \Core\Util::post('list_count', 4))));
                \Core\Schema::saveSetting('hero.interval', (string) max(3, min(12, (int) \Core\Util::post('interval', 5))));
                \Core\Util::flash('显示设置已保存');
            } else {
                $id = (int) \Core\Util::post('id', 0);
                $old = $id > 0 ? \Core\DB::one("SELECT * FROM {$t} WHERE id = ?", [$id]) : null;

                $title = mb_substr(trim((string) \Core\Util::post('title', '')), 0, 80);
                $subtitle = mb_substr(trim((string) \Core\Util::post('subtitle', '')), 0, 160);
                $link = trim((string) \Core\Util::post('link', ''));

                // 跳转只看 http(s) 与站内相对路径，其它协议（javascript:、data:）一律不收。
                // /(?!/) 是必须的：单独的 ^/ 会放过 //evil.com 这种协议相对外链。
                if ($link !== '' && ! preg_match('#^(https?://|/(?!/)|index\.php)#i', $link)) {
                    throw new \InvalidArgumentException('跳转地址要填完整 http(s) 链接，或站内路径（index.php?r=...）');
                }

                // 类型：手动传图，还是自动从帖子取图。自动条目不需要图片，
                // 也不吃这里的标题/跳转——卡片内容全部由帖子决定
                $kind = \Core\Util::post('kind', 'image') === 'auto' ? 'auto' : 'image';
                $autoSrc = (string) \Core\Util::post('auto_src', 'latest');
                if (! in_array($autoSrc, ['forum', 'featured', 'hot', 'latest'], true)) {
                    $autoSrc = 'latest';
                }
                $autoForum = max(0, (int) \Core\Util::post('auto_forum', 0));
                $autoLimit = max(1, min(6, (int) \Core\Util::post('auto_limit', 3)));

                // 图片：优先用刚上传的文件，其次用地址栏，最后保留原来的
                $image = '';
                if ($kind === 'image') {
                    if (! empty($_FILES['image_file']['name'])) {
                        $image = \Core\Plugin::storeAsset('home_hero', $_FILES['image_file'], 5 * 1024 * 1024);
                    } else {
                        $url = trim((string) \Core\Util::post('image_url', ''));
                        if ($url !== '') {
                            if (! preg_match('#^(https?://|/(?!/)|assets/)#i', $url)) {
                                throw new \InvalidArgumentException('图片地址必须是 http(s) 链接，或 assets/ 下的站内路径');
                            }
                            $image = $url;
                        }
                    }
                    if ($image === '' && $old) {
                        $image = (string) $old['image'];
                    }
                    if ($image === '') {
                        throw new \InvalidArgumentException('请上传一张图片，或填写图片地址');
                    }
                } elseif ($old) {
                    // 从图片条目改成自动条目：旧图留着不删，改回来还在
                    $image = (string) $old['image'];
                }

                $data = [
                    'title' => $title,
                    'subtitle' => $subtitle,
                    'image' => $image,
                    'link' => $link,
                    'kind' => $kind,
                    'auto_src' => $autoSrc,
                    'auto_forum' => $autoForum,
                    'auto_limit' => $autoLimit,
                    'sort' => (int) \Core\Util::post('sort', 0),
                    'is_active' => ! empty($_POST['is_active']) ? 1 : 0,
                ];
                if ($id > 0) {
                    \Core\DB::update('hero_slides', $data, 'id = :id', [':id' => $id]);
                    // 换了图就把旧文件删掉，data 目录别越用越大
                    if ($old && (string) $old['image'] !== $image) {
                        hero_remove_image((string) $old['image']);
                    }
                    \Core\Util::flash('轮播图已更新');
                } else {
                    $data['created_at'] = gmdate('Y-m-d H:i:s');
                    \Core\DB::insert('hero_slides', $data);
                    \Core\Util::flash('轮播图已添加，首页立刻可见');
                }
            }
        } catch (\Throwable $e) {
            \Core\Util::flash($e->getMessage(), 'err');
        }
        \Core\Util::redirect('index.php?r=admin.plugin&slug=home_hero');
    }

    $edit = null;
    if ($act === 'edit') {
        $edit = \Core\DB::one("SELECT * FROM {$t} WHERE id = ?", [(int) \Core\Util::get('id', 0)]);
    }
    $rows = hero_slides(false);
    $cfg = hero_config();

    // 「自动取图」要选版块：分区作分组标题，版块作可选项
    $cats = \Core\DB::all('SELECT id, name FROM forums WHERE parent_id IS NULL ORDER BY position, id');
    $forums = \Core\DB::all('SELECT id, name, parent_id FROM forums WHERE parent_id IS NOT NULL ORDER BY position, id');

    ob_start();
    include __DIR__ . '/views/admin.php';
    $html = (string) ob_get_clean();
    $view->adminRaw($html, '首页轮播');
};
