<?php
/**
 * AI 发帖接口加载入口：表结构、鉴权、输入校验与接口端点按领域拆分。
 * 原全局函数名保持不变，admin.php 与 bootstrap.php 无需改动调用方式。
 */
declare(strict_types=1);

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

const AI_API_SCHEMA = '3';
const AI_API_PREFIX = 'nt_';
const AI_API_PER_HOUR = 120;
const AI_API_MAX_ATTACH = 20;
const AI_API_MAX_TAGS = 5;
const AI_API_MAX_TAG_LEN = 32;

require __DIR__ . '/lib/schema.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/input.php';
require __DIR__ . '/lib/endpoints.php';
