<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** 极简模板引擎：在视图里可用 $this->e() 转义、$this->render() 嵌套。 */
final class View
{
    private array $data = [];

    public function with(array $data): self
    {
        $this->data = $data;
        return $this;
    }

    public function e(?string $v): string
    {
        return Util::e($v);
    }

    /** 渲染视图并返回字符串 */
    public function render(string $name, array $data = []): string
    {
        // 主题优先：themes/<当前主题>/views/ 下有同名模板就用它，没有则回退核心 views/。
        // 这是"用户能改版式、升级又不丢"的关键——升级只覆盖 views/，不碰 themes/。
        $file = Theme::viewPath($name) ?? (NUCTALK_VIEWS . '/' . $name . '.php');
        if (! is_file($file)) {
            throw new \RuntimeException("视图不存在: {$name}");
        }
        $data = array_merge($this->data, $data);
        extract($data, EXTR_SKIP);
        $__view = $this;
        ob_start();
        require $file;
        return (string) ob_get_clean();
    }

    /** 带前台布局输出 */
    public function page(string $name, array $data = [], string $title = ''): void
    {
        $data['_content'] = $this->render($name, $data);
        $data['_title'] = $title;
        $data['_me'] = Auth::user();
        $data['_flash'] = Util::flash();
        $data['_flashType'] = Util::$flashType;
        echo $this->render('layout', $data);
    }

    /** 带后台布局输出 */
    public function adminPage(string $name, array $data = [], string $title = ''): void
    {
        $data['_content'] = $this->render($name, $data);
        $data['_title'] = $title;
        $data['_me'] = Auth::user();
        $data['_flash'] = Util::flash();
        $data['_flashType'] = Util::$flashType;
        echo $this->render('admin_layout', $data);
    }

    /** 已经拼好的 HTML 直接套前台布局（插件页面用，视图文件放在插件目录里） */
    public function pageRaw(string $html, string $title = '', array $data = []): void
    {
        $data['_content'] = $html;
        $data['_title'] = $title;
        $data['_me'] = Auth::user();
        $data['_flash'] = Util::flash();
        $data['_flashType'] = Util::$flashType;
        echo $this->render('layout', $data);
    }

    /** 已经拼好的 HTML 直接套后台布局（插件管理页用） */
    public function adminRaw(string $html, string $title = ''): void
    {
        echo $this->render('admin_layout', [
            '_content' => $html,
            '_title' => $title,
            '_me' => Auth::user(),
            '_flash' => Util::flash(),
            '_flashType' => Util::$flashType,
        ]);
    }
}
