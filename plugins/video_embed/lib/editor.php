<?php
/**
 * 视频嵌入 —— 编辑器下方的「插入 B 站视频」面板（可选步骤；直接贴链接也生效）。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\Auth;
use Core\Util;

function ve_editor_panel(int $forumId): string
{
    $cfg = ve_cfg();
    // 版块 / 用户组不在白名单里就不显示入口，避免「放了却不出播放器」
    if ($cfg['forums'] && ! in_array($forumId, $cfg['forums'], true)) return '';
    if ($cfg['groups'] && ! array_intersect(ve_user_group_slugs(Auth::user()), $cfg['groups'])) return '';

    $icon = '<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.7"'
        . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<rect x="3" y="5" width="18" height="14" rx="3"/>'
        . '<path d="M10 9.5v5l4.5-2.5z" fill="currentColor" stroke="none"/></svg>';

    $h = '<details class="ve-ins" data-ve-ins>'
        . '<summary><span class="ve-ins-ico">' . $icon . '</span><b>插入 B 站视频</b>'
        . '<span class="ve-ins-sub">可选 · 直接把链接单独贴一行也可以</span></summary>'
        . '<div class="ve-ins-body">'
        . '<div class="ve-ins-row">'
        . '<input type="url" data-ve-url maxlength="400" autocomplete="off" spellcheck="false"'
        . ' placeholder="粘贴 B 站视频链接，如 https://www.bilibili.com/video/BV1xx411c7mD"'
        . ' aria-label="B 站视频链接">'
        . '<button type="button" class="btn btn-sm btn-primary" data-ve-insert>插入</button>'
        . '<span class="ve-ins-msg" data-ve-msg></span>'
        . '</div>'
        . '<p class="ve-ins-tip">支持 BV 号 / av 号 / 分 P / 时间点与 b23.tv 短链；发布后显示为封面卡片，访客点击才加载 B 站播放器，'
        . '每帖最多 ' . (int) $cfg['max_per_post'] . ' 个。链接需独占一行（前后各空一行更稳妥）。</p>'
        . '</div></details>';
    return $h;
}
