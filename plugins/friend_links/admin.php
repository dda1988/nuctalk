<?php
/**
 * 友情链接后台：新增 / 编辑 / 删除 / 启停。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

return function (array $me, \Core\View $view): void {
    require_once __DIR__ . '/lib.php';
    links_install();

    $act = (string) (\Core\Util::post('act', '') ?: \Core\Util::get('act', 'list'));
    if (\Core\Util::isPost()) {
        try {
            if ($act === 'delete') {
                \Core\DB::run('DELETE FROM ' . \Core\DB::table('friend_links') . ' WHERE id = ?', [(int) \Core\Util::post('id', 0)]);
                \Core\Util::flash('友链已删除');
            } elseif ($act === 'toggle') {
                \Core\DB::run('UPDATE ' . \Core\DB::table('friend_links') . ' SET is_active = 1 - is_active WHERE id = ?', [(int) \Core\Util::post('id', 0)]);
                \Core\Util::flash('状态已切换');
            } else {
                $id = (int) \Core\Util::post('id', 0);
                $name = mb_substr(trim((string) \Core\Util::post('name', '')), 0, 64);
                $url = trim((string) \Core\Util::post('url', ''));
                $logo = trim((string) \Core\Util::post('logo', ''));
                $desc = mb_substr(trim((string) \Core\Util::post('description', '')), 0, 160);
                $sort = (int) \Core\Util::post('sort', 0);
                $active = ! empty($_POST['is_active']) ? 1 : 0;
                if ($name === '') {
                    throw new \InvalidArgumentException('请填写站点名称');
                }
                if (! preg_match('#^https?://#i', $url) || ! filter_var($url, FILTER_VALIDATE_URL)) {
                    throw new \InvalidArgumentException('地址必须是完整的 http(s) 链接');
                }
                if ($logo !== '' && (! preg_match('#^https?://#i', $logo) || ! filter_var($logo, FILTER_VALIDATE_URL))) {
                    throw new \InvalidArgumentException('Logo 地址必须是完整的 http(s) 链接，留空则显示文字链');
                }
                $data = [
                    'name' => $name, 'url' => $url, 'logo' => $logo !== '' ? $logo : null,
                    'description' => $desc, 'sort' => $sort, 'is_active' => $active,
                ];
                if ($id > 0) {
                    \Core\DB::update('friend_links', $data, 'id = :id', [':id' => $id]);
                    \Core\Util::flash('友链已更新');
                } else {
                    $data['created_at'] = gmdate('Y-m-d H:i:s');
                    \Core\DB::insert('friend_links', $data);
                    \Core\Util::flash('友链已添加，页脚立刻可见');
                }
            }
        } catch (\Throwable $e) {
            \Core\Util::flash($e->getMessage(), 'err');
        }
        \Core\Util::redirect('index.php?r=admin.plugin&slug=friend_links');
    }

    $edit = null;
    if ($act === 'edit') {
        $edit = \Core\DB::one('SELECT * FROM ' . \Core\DB::table('friend_links') . ' WHERE id = ?', [(int) \Core\Util::get('id', 0)]);
    }
    $rows = links_all(false);

    ob_start();
    include __DIR__ . '/views/admin.php';
    $html = (string) ob_get_clean();
    $view->adminRaw($html, '友情链接');
};
