<?php
/**
 * 广告位后台：新增 / 编辑 / 删除 / 启停。
 * 由 index.php?r=admin.plugin&slug=ad_slots 进入，返回的函数接收 ($me, $view)。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

return function (array $me, \Core\View $view): void {
    require_once __DIR__ . '/lib.php';
    ads_install();

    $act = (string) (\Core\Util::post('act', '') ?: \Core\Util::get('act', 'list'));
    if (\Core\Util::isPost()) {
        try {
            if ($act === 'delete') {
                \Core\DB::run('DELETE FROM ' . \Core\DB::table('ad_slots') . ' WHERE id = ?', [(int) \Core\Util::post('id', 0)]);
                \Core\Util::flash('广告已删除');
            } elseif ($act === 'toggle') {
                \Core\DB::run('UPDATE ' . \Core\DB::table('ad_slots') . ' SET is_active = 1 - is_active WHERE id = ?', [(int) \Core\Util::post('id', 0)]);
                \Core\Util::flash('状态已切换');
            } else {
                $id = (int) \Core\Util::post('id', 0);
                $name = mb_substr(trim((string) \Core\Util::post('name', '')), 0, 64);
                $pos = (string) \Core\Util::post('position', 'top');
                $kind = \Core\Util::post('kind', 'html') === 'image' ? 'image' : 'html';
                $content = (string) ($_POST['content'] ?? '');
                $image = trim((string) \Core\Util::post('image', ''));
                $link = trim((string) \Core\Util::post('link', ''));
                $alt = mb_substr(trim((string) \Core\Util::post('alt', '')), 0, 120);
                $sort = (int) \Core\Util::post('sort', 0);
                $active = ! empty($_POST['is_active']) ? 1 : 0;
                $start = trim((string) \Core\Util::post('starts_at', ''));
                $end = trim((string) \Core\Util::post('ends_at', ''));
                if (! isset(ads_positions()[$pos])) {
                    $pos = 'top';
                }
                if ($name === '') {
                    throw new \InvalidArgumentException('广告名称不能为空');
                }
                if ($kind === 'image') {
                    if (! preg_match('#^https?://#i', $image) || ! filter_var($image, FILTER_VALIDATE_URL)) {
                        throw new \InvalidArgumentException('图片地址必须是完整的 http(s) 链接');
                    }
                    if ($link !== '' && (! preg_match('#^https?://#i', $link) || ! filter_var($link, FILTER_VALIDATE_URL))) {
                        throw new \InvalidArgumentException('跳转链接必须是完整的 http(s) 链接，留空表示不可点击');
                    }
                    $content = '';
                } elseif (trim($content) === '') {
                    throw new \InvalidArgumentException('HTML 广告的内容不能为空');
                }
                $start = $start !== '' ? substr($start, 0, 10) . ' 00:00:00' : null;
                $end = $end !== '' ? substr($end, 0, 10) . ' 23:59:59' : null;
                $data = [
                    'name' => $name, 'position' => $pos, 'kind' => $kind, 'content' => $content,
                    'image' => $kind === 'image' ? $image : null,
                    'link' => $kind === 'image' && $link !== '' ? $link : null,
                    'alt' => $kind === 'image' && $alt !== '' ? $alt : null,
                    'starts_at' => $start, 'ends_at' => $end,
                    'is_active' => $active, 'sort' => $sort,
                ];
                if ($id > 0) {
                    \Core\DB::update('ad_slots', $data, 'id = :id', [':id' => $id]);
                    \Core\Util::flash('广告已更新');
                } else {
                    $data['created_at'] = gmdate('Y-m-d H:i:s');
                    \Core\DB::insert('ad_slots', $data);
                    \Core\Util::flash('广告已添加，前台对应位置立刻可见');
                }
            }
        } catch (\Throwable $e) {
            \Core\Util::flash($e->getMessage(), 'err');
        }
        \Core\Util::redirect('index.php?r=admin.plugin&slug=ad_slots');
    }

    $edit = null;
    if ($act === 'edit') {
        $edit = \Core\DB::one('SELECT * FROM ' . \Core\DB::table('ad_slots') . ' WHERE id = ?', [(int) \Core\Util::get('id', 0)]);
    }
    $rows = \Core\DB::all('SELECT * FROM ' . \Core\DB::table('ad_slots') . ' ORDER BY position, sort, id');
    $positions = ads_positions();

    ob_start();
    include __DIR__ . '/views/admin.php';
    $html = (string) ob_get_clean();
    $view->adminRaw($html, '广告位');
};
