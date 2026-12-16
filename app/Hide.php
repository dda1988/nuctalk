<?php

declare(strict_types=1);

namespace App;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\DB;
use Core\Icon;
use Core\Perm;

/**
 * 回复可见内容（[hide]…[/hide]）。
 *
 * 安全模型（改代码前先看）
 *   1. **隐藏正文永远不进不可见者的响应**。不是 CSS 遮住、不是 display:none，
 *      而是服务端在输出前整段替换成提示框 —— 否则 F12 一看就白送。
 *   2. 闸门只有一个出口：index.php 的 thread.view 分支统一处理 $posts，
 *      模板（含主题覆盖的那份）不参与判断，避免两套模板各写一遍还漏一处。
 *   3. 摘要链路同样要剥：Search::plain() 供列表片段、搜索结果、meta description、
 *      og:description 使用；@提及扫描也先剥掉隐藏段，免得隐藏内容里的 @ 把人喊来。
 *   4. 谁是「可见者」：楼主、版主、管理员/创始人、已在本主题回复过的登录用户。
 *      游客不算 —— 提示语引导去登录。
 *
 * 标记写在 Markdown 里（core/Markdown.php 渲染成带哨兵的 div），
 * 这里只负责「按查看者身份决定留还是换」。
 */
final class Hide
{
    /** 正文里隐藏段的容器标记（与 core/Markdown.php 的输出保持一致） */
    private const BLOCK_RE = '/<div class="md-hide"[^>]*><!--HB(\d+)-->[\s\S]*?<!--HE\1--><\/div>/';

    /**
     * 查看者能否看到本帖的隐藏段。
     *
     * 只看「身份」，不看具体楼层：一帖里所有 [hide] 段用同一套判定，
     * 这符合主流论坛的直觉（回复过就都解锁），也让分支只有一个。
     */
    public static function canSee(array $thread, ?array $me): bool
    {
        if (! $me) {
            return false;
        }
        $uid = (int) ($me['id'] ?? 0);
        if ($uid <= 0) {
            return false;
        }
        $role = (string) ($me['role'] ?? 'user');
        if ($role === 'founder' || $role === 'admin') {
            return true;
        }
        $fid = (int) ($thread['forum_id'] ?? 0);
        // 版主要能看见自己管辖区里的隐藏内容，否则没法判断该不该处理
        if ($fid > 0 && Perm::can($me, 'moderation.queue', $fid)) {
            return true;
        }
        // 楼主看自己写的东西：不给这个口子，作者发完帖自己都看不到自己隐藏了什么
        if ($uid === (int) ($thread['user_id'] ?? 0)) {
            return true;
        }
        return self::hasReplied((int) ($thread['id'] ?? 0), $uid);
    }

    /** 该用户是否在本主题回复过（待审楼层也算：内容已经交上来了，只是还没放行） */
    public static function hasReplied(int $threadId, int $userId): bool
    {
        if ($threadId <= 0 || $userId <= 0) {
            return false;
        }
        $n = (int) (DB::scalar(
            'SELECT COUNT(*) FROM posts WHERE thread_id = ? AND user_id = ? AND is_first = 0
             AND deleted_at IS NULL AND status <> ?',
            [$threadId, $userId, 'deleted']
        ) ?? 0);
        return $n > 0;
    }

    /**
     * 输出闸门：可见者去掉哨兵注释，不可见者整段换成提示框。
     *
     * @param bool $loggedIn 未登录时提示语不同（引导登录而不是回复）
     */
    public static function gate(string $html, bool $visible, bool $loggedIn = false): string
    {
        if ($html === '' || ! str_contains($html, 'md-hide')) {
            return $html;
        }

        if ($visible) {
            // 可见：只拆掉内部哨兵，正文与容器都留下（容器的左侧竖线是「这段本来是隐藏的」提示）
            $out = preg_replace('/<!--H[BE]\d+-->/', '', $html) ?? $html;
            /*
             * 再补一个「回复可见」小标签。只留左侧竖线的话，作者发完自己看帖子
             * 跟普通引用块没区别，会以为根本没设置成功（实测反馈就是这么来的）。
             * 标签只出现在可见分支，不可见者的响应里仍然只有提示框、没有正文。
             */
            return preg_replace_callback(
                '/<div class="md-hide"[^>]*>/u',
                static fn (array $m): string => $m[0] . self::visibleTag(),
                $out
            ) ?? $out;
        }

        $gate = self::gateHtml($loggedIn);
        $out = preg_replace_callback(self::BLOCK_RE, static fn (): string => $gate, $html) ?? $html;

        // 失败关闭：万一结构异常（历史数据被插件改过、手工拼的 HTML），
        // 剩下的隐藏正文宁可全删，也不能让它跟着页面出去。
        if (str_contains($out, '<!--HB')) {
            $out = preg_replace('/<!--HB\d+-->[\s\S]*?<!--HE\d+-->/', '', $out) ?? $out;
        }
        return $out;
    }

    /** 从 Markdown 原文里剥掉隐藏段（摘要、搜索、@提及用；不依赖渲染结果） */
    public static function stripMd(string $md): string
    {
        if ($md === '') {
            return '';
        }
        $out = preg_replace('/\[hide(?:=[a-z]{1,8})?\][\s\S]*?\[\/hide\]/i', ' ', $md) ?? $md;
        // 截断的摘要片段可能只有开标记没有闭标记（搜索摘要 SUBSTRING 160 字就断）：
        // 残留的开标记之后全部丢掉。不这么做的话，搜索页会把隐藏段正文当普通文本显示出来。
        return preg_replace('/\[hide(?:=[a-z]{1,8})?\][\s\S]*$/i', ' ', $out) ?? $out;
    }

    /** 可见时贴在隐藏块顶部的小标签 */
    private static function visibleTag(): string
    {
        return '<span class="hide-tag">' . Icon::svg('lock', 11) . '回复可见</span>';
    }

    /** 不可见时的提示框 */
    private static function gateHtml(bool $loggedIn): string
    {
        $lock = Icon::svg('lock', 14);
        if ($loggedIn) {
            return '<div class="hide-gate"><span class="hg-tip">' . $lock
                . '<b>隐藏内容</b>回复本帖后可见</span>'
                . '<a class="btn btn-sm btn-ghost" href="#reply">去回复</a></div>';
        }
        return '<div class="hide-gate"><span class="hg-tip">' . $lock
            . '<b>隐藏内容</b>登录并回复本帖后可见</span>'
            . '<a class="btn btn-sm btn-ghost" href="index.php?r=user.login">登录</a>'
            . '<a class="btn btn-sm btn-ghost" href="index.php?r=user.register">注册</a></div>';
    }
}
