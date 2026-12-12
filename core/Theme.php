<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 主题：内置配色 + 用户主题包。
 *
 * 两种主题并存，优先级：用户主题（themes/<名>/）> 内置配色（assets/themes/<名>.css）。
 *
 * 内置主题只有一份配色覆盖文件，随包发布、升级时会被覆盖，适合"只想换个颜色"。
 * 用户主题是完整主题包，目录结构：
 *
 *     themes/my-theme/
 *       theme.json     元信息（name / author / version / requires / description）
 *       style.css      配色覆盖（可选，没有就用默认样式）
 *       views/         模板覆盖（可选，只放要改的那几个文件，其余自动回退核心）
 *       assets/        主题自带图片字体（可选）
 *
 * 升级只覆盖 core/ app/ views/ assets/，不碰 themes/，所以用户改的东西不会丢。
 */
final class Theme
{
    /** 内置配色（key => 显示名），文件在 assets/themes/<key>.css */
    public const THEMES = [
        'default' => ['name' => '经典蓝', 'file' => 'assets/themes/default.css'],
        'bamboo' => ['name' => '青竹', 'file' => 'assets/themes/bamboo.css'],
        'amber' => ['name' => '暖阳', 'file' => 'assets/themes/amber.css'],
    ];

    /** @var array<string, array>|null 合并后的主题清单缓存 */
    private static ?array $all = null;

    /** 用户主题根目录 */
    public static function root(): string
    {
        return NUCTALK_ROOT . '/themes';
    }

    /**
     * 全部可选主题：内置配色 + themes/ 下带 theme.json 的目录。
     * 同名时用户主题优先（站长可以放一个 themes/default/ 整体接管默认主题）。
     */
    public static function all(): array
    {
        if (self::$all !== null) return self::$all;

        $out = [];
        foreach (self::THEMES as $key => $meta) {
            $out[$key] = [
                'name' => $meta['name'],
                'file' => $meta['file'],
                'dir' => null,
                'version' => '',
                'author' => '',
                'requires' => '',
                'description' => '',
                'user' => false,
                'sample' => false,
                'beta' => false,
            ];
        }

        foreach (self::scanUserThemes() as $key => $meta) {
            $out[$key] = $meta;
        }

        return self::$all = $out;
    }

    /** 扫描 themes/<名>/theme.json */
    private static function scanUserThemes(): array
    {
        $out = [];
        $root = self::root();
        if (! is_dir($root)) return $out;

        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $manifest = $dir . '/theme.json';
            if (! is_file($manifest)) continue;
            $meta = json_decode((string) @file_get_contents($manifest), true);
            if (! is_array($meta)) continue;

            $key = basename($dir);
            // 目录名会被拼进路径，只允许安全字符，避免 ../ 之类混进来
            if (! preg_match('/^[A-Za-z0-9_\-]{1,40}$/', $key)) continue;

            $out[$key] = [
                'name' => trim((string) ($meta['name'] ?? $key)) ?: $key,
                'file' => is_file($dir . '/style.css') ? 'themes/' . $key . '/style.css' : '',
                'dir' => $dir,
                'version' => trim((string) ($meta['version'] ?? '')),
                'author' => trim((string) ($meta['author'] ?? '')),
                'requires' => trim((string) ($meta['requires'] ?? '')),
                'description' => trim((string) ($meta['description'] ?? '')),
                'user' => true,
                // 随包附带的示范主题：后台名字后面标「示例主题」，
                // 让站长一眼看出这是拿来参考/改的，不是官方推荐的主视觉。
                'sample' => ! empty($meta['sample']),
                // 还在打磨、行为可能变的主题：后台标「测试版」，优先于「示例主题」显示。
                'beta' => ! empty($meta['beta']),
            ];
        }
        return $out;
    }

    /** 当前生效的主题 key；配置里写了个不存在的，回退 default */
    public static function current(): string
    {
        try {
            $theme = (string) Schema::setting('site.theme', 'default');
        } catch (\Throwable $e) {
            return 'default';
        }
        return isset(self::all()[$theme]) ? $theme : 'default';
    }

    /** 主题的配色覆盖地址；用户主题没写 style.css 时返回空串（表示不额外加载） */
    public static function stylesheet(): string
    {
        $file = (string) (self::all()[self::current()]['file'] ?? '');
        if ($file === '' || ! is_file(NUCTALK_ROOT . '/' . $file)) return '';
        return Util::asset($file);
    }

    public static function name(): string
    {
        return (string) (self::all()[self::current()]['name'] ?? '经典蓝');
    }

    /**
     * 视图覆盖：当前主题里存在对应模板就优先用它。
     * $name 形如 'thread' 或 'admin/settings'，不允许出现 .. 之类。
     */
    public static function viewPath(string $name): ?string
    {
        if ($name === '' || str_contains($name, '..') || str_starts_with($name, '/')) return null;

        // 管理后台固定经典蓝，不参与主题覆盖：即使主题包里放了同名文件也忽略。
        // 后台布局 views/admin_layout.php + views/admin/* 都走核心版本。
        if ($name === 'admin_layout' || str_starts_with($name, 'admin/')) return null;

        $dir = self::all()[self::current()]['dir'] ?? null;
        if (! is_string($dir) || $dir === '') return null;

        $file = $dir . '/views/' . $name . '.php';
        return is_file($file) ? $file : null;
    }

    public static function isUser(string $key): bool
    {
        return (bool) (self::all()[$key]['user'] ?? false);
    }

    /** 清缓存（切换主题、改主题文件后调用） */
    public static function flush(): void
    {
        self::$all = null;
    }
}
