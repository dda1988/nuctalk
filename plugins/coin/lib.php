<?php
/**
 * 论坛货币加载入口：表结构、配置、钱包、付费墙、悬赏和 UI 按领域拆分。
 * 原全局函数名保持不变，主题、后台与钩子调用无需改动。
 */
declare(strict_types=1);

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

/** 插件自身结构版本：改动 lib/schema.php 的 DDL/索引时递增。 */
const COIN_SCHEMA = '2';

require __DIR__ . '/lib/schema.php';
require __DIR__ . '/lib/config.php';
require __DIR__ . '/lib/wallet.php';
require __DIR__ . '/lib/paywall.php';
require __DIR__ . '/lib/bounty.php';
require __DIR__ . '/lib/ui.php';
