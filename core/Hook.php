<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 轻量事件钩子：插件通过 Hook::on() 注册监听，核心在关键节点 Hook::fire()。
 * 无第三方依赖，支持优先级，异常隔离（单个插件出错不影响主流程）。
 */
final class Hook
{
    private static array $listeners = [];

    /** 注册监听器：Hook::on('thread.created', fn($payload) => ...) */
    public static function on(string $event, callable $fn, int $priority = 10): void
    {
        self::$listeners[$event][] = ['fn' => $fn, 'p' => $priority];
    }

    /** 触发事件，返回所有监听结果的数组 */
    public static function fire(string $event, array $payload = []): array
    {
        if (empty(self::$listeners[$event])) return [];
        $list = self::$listeners[$event];
        usort($list, fn($a, $b) => $a['p'] <=> $b['p']);
        $results = [];
        foreach ($list as $l) {
            try {
                $results[] = ($l['fn'])($payload);
            } catch (\Throwable $e) {
                // 插件异常隔离：记录但不中断主流程
                error_log('[NucTalk plugin hook ' . $event . '] ' . $e->getMessage());
            }
        }
        return $results;
    }

    public static function has(string $event): bool
    {
        return ! empty(self::$listeners[$event]);
    }

    /**
     * 过滤型钩子：把 $value 依次传给各监听器改造后返回。
     *
     * 注意：过滤型钩子的「注册」同样用 on()，回调签名是 fn($value, $payload)。
     * 这里加一道防呆——如果把闭包当成 $value 传进来，几乎一定是把 on() 写成了 apply()，
     * 不拦的话错误会延后到某个插件的回调里，报成看不懂的类型错误。
     *
     * $strict：默认 false，插件抛异常只记日志、保留上一步的值（页面不能因为插件坏掉白屏）。
     * 但「正文落库前」这类钩子必须用 true：插件明确拒绝时若继续写库，
     * 结果是「帖子发出去了，但内容不是作者要的」——比直接失败更难查。
     */
    public static function apply(string $event, $value, array $payload = [], bool $strict = false)
    {
        if ($value instanceof \Closure || (is_array($value) && isset($value[0]) && $value[0] instanceof \Closure)) {
            error_log('[NucTalk hook misuse] apply() 收到了闭包，注册过滤型钩子请用 Hook::on(' . $event . ')');
            return '';
        }
        if (empty(self::$listeners[$event])) return $value;
        $list = self::$listeners[$event];
        usort($list, fn($a, $b) => $a['p'] <=> $b['p']);
        foreach ($list as $l) {
            try {
                $value = ($l['fn'])($value, $payload);
            } catch (\Throwable $e) {
                if ($strict) throw $e;
                error_log('[NucTalk plugin filter ' . $event . '] ' . $e->getMessage());
            }
        }
        return $value;
    }
}
