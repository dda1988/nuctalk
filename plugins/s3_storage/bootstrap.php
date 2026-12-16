<?php

declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/lib/Secrets.php';
require_once __DIR__ . '/lib/S3.php';
require_once __DIR__ . '/lib/Archive.php';

/**
 * 图床插件的两个挂点，都在「已经确定可见性」之后：
 *
 *   thread.settled    主题可见性结算完毕（发帖 / 回帖 / 审核通过 / 移动 / 删除）
 *   attachment.purged 附件行被真删除（清孤儿 / 删版块级联）
 *
 * 注意这里不做任何策略判断：策略在 Archive 内部查一次设置就返回，
 * 未启用时开销只有一次 settings 查询，不会拖慢发帖。
 */
\Core\Hook::on('thread.settled', static function (array $payload): void {
    \S3Storage\Archive::onSettled($payload);
});

\Core\Hook::on('attachment.purged', static function (array $payload): void {
    \S3Storage\Archive::purge((array) ($payload['keys'] ?? []));
});
