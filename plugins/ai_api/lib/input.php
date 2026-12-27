<?php

declare(strict_types=1);

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

use Core\DB;
use Core\Perm;
use Core\Schema;
use Core\Throttle;
use Core\Util;



/* ------------------------------------------------------------------ 请求 */

/**
 * 严格取整数。
 *
 * 为什么不用 `(int)`：PHP 的强制转换什么都吃 —— `"2abc"` → 2、`2.9` → 2、
 * `true` → 1、`[5]` → 1。调用方把 id 写成浮点或布尔时，接口会「成功」发到
 * 一个它没指定的地方，这种静默纠正比报错难查得多。
 * 只认两种：真的是 int，或者是纯数字字符串（很多客户端从命令行拼接参数，
 * 会带上引号，这属于正常用法）。
 */
function ai_api_int(mixed $v): ?int
{
    if (is_int($v)) {
        return $v;
    }
    if (is_string($v) && preg_match('/^[0-9]{1,19}$/', $v) === 1) {
        return (int) $v;
    }
    return null;
}



/** Content-Type 主类型（去掉 charset 等参数，转小写） */
function ai_api_ctype(): string
{
    $raw = (string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '');
    return strtolower(trim(explode(';', $raw)[0]));
}



/** 读 PUT 的 JSON body（POST 到不了这里，见文件头说明） */
function ai_api_body(): array
{
    $raw = (string) file_get_contents('php://input');
    if (trim($raw) === '') {
        return [];
    }
    // 只收 JSON。以前不校验：客户端用表单编码发一段 JSON 也能过，
    // 真出错时报的是「JSON 解析失败」，看起来像内容问题，其实是头写错了。
    $ct = ai_api_ctype();
    if ($ct === '' || preg_match('#^(application/json|text/json|application/[a-z0-9.\-]+\+json)$#', $ct) !== 1) {
        ai_api_fail(
            'unsupported_media_type',
            '请求体必须是 JSON：请设置 Content-Type: application/json'
            . '（当前：' . ($ct === '' ? '未提供' : $ct) . '）',
            415
        );
    }
    $data = json_decode($raw, true);
    if (! is_array($data)) {
        // 不回显原文：调用方如果传的是 GBK 编码的中文，截断后的片段本身就不是
        // 合法 UTF-8，塞进错误消息里会让整个响应变成空体（踩过一次）
        ai_api_fail(
            'bad_json',
            '请求体不是合法 JSON（' . json_last_error_msg() . '，收到 ' . strlen($raw) . ' 字节）。'
            . '本接口要求 Content-Type: application/json，body 是 UTF-8 编码的 JSON 对象。',
            400
        );
    }
    return $data;
}



/**
 * 收集本次提交要挂到帖子上的附件 id。
 *
 * 这里刻意「一个都不放过」：以前是 array_slice 截断到 20 个、查不到的自认丢弃，
 * 结果是调用方少挂了几张图、或者把别人的 id 混进来，接口照样回 200 ok。
 * 现在改为：超出上限、类型不对、id 不是自己的、已经挂过 —— 一律 422 点名。
 */
function ai_api_attachments(array $in, int $uid): array
{
    if (! array_key_exists('attachment_ids', $in) || $in['attachment_ids'] === null) {
        return [];
    }
    $raw = $in['attachment_ids'];
    if (! is_array($raw)) {
        ai_api_fail('invalid_type', 'attachment_ids 必须是附件 id 的数组，比如 [12,13]', 400);
    }
    if (count($raw) > AI_API_MAX_ATTACH) {
        ai_api_fail(
            'too_many_attachments',
            '一帖最多挂 ' . AI_API_MAX_ATTACH . ' 个附件，收到 ' . count($raw) . ' 个。'
            . '多了的请合并成一张图，或者分几楼发。',
            422
        );
    }

    $ids = [];
    foreach ($raw as $i => $x) {
        $id = ai_api_int($x);
        if ($id === null || $id <= 0) {
            ai_api_fail('invalid_type', 'attachment_ids[' . $i . '] 不是正整数（收到 ' . gettype($x) . '）', 400);
        }
        $ids[$id] = true;
    }
    $ids = array_keys($ids);
    if (! $ids) {
        return [];
    }

    // 一次查完再分类，别对每个 id 各发一条 SQL
    $rows = DB::all(
        'SELECT id, user_id, post_id FROM ' . DB::table('attachments') . '
         WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
        $ids
    );
    $have = [];
    foreach ($rows as $r) {
        $have[(int) $r['id']] = $r;
    }

    $missing = [];
    $foreign = [];
    $used = [];
    foreach ($ids as $id) {
        if (! isset($have[$id])) {
            $missing[] = $id;
        } elseif ((int) $have[$id]['user_id'] !== $uid) {
            // 别人的附件挂到自己楼上，等于把别人的图据为己有
            $foreign[] = $id;
        } elseif ((int) ($have[$id]['post_id'] ?? 0) > 0) {
            $used[] = $id;
        }
    }
    if ($missing || $foreign || $used) {
        $why = [];
        if ($missing) {
            $why[] = 'id 不存在：' . implode(',', $missing);
        }
        if ($foreign) {
            $why[] = '不是当前账号上传的：' . implode(',', $foreign);
        }
        if ($used) {
            $why[] = '已经挂到别的楼层：' . implode(',', $used);
        }
        ai_api_fail(
            'attachment_invalid',
            '有附件不能用（' . implode('；', $why) . '）。'
            . '先用 api.upload 上传，再把返回的 id 放进 attachment_ids。',
            422,
            ['error_details' => ['missing' => $missing, 'foreign' => $foreign, 'used' => $used]]
        );
    }
    return $ids;
}



/**
 * 收集本次提交要挂的标签（发主题时用；回帖没有标签）。
 *
 * 两种写法都收，和网页发帖及主流 AI 客户端的习惯对齐：
 *   - 字符串数组：["经验分享", "安装"]（推荐，工具 schema 直接生成）
 *   - 逗号/空白分隔的字符串："经验分享, 安装"（和网页发帖框一致，中文逗号也认）
 *
 * 上限与网页发帖一致（最多 5 个、每个最多 32 字），但网页那边是静默截断，
 * 接口「宁可报错也不猜」：类型不对 400，超量/超长一律 422 点名，不悄悄丢掉。
 * 标签名里的逗号和空白按网页同样的规则拆开（标签名本身就不允许含这些字符）。
 */
function ai_api_tags(mixed $raw): array
{
    if ($raw === null) {
        return [];
    }
    if (is_string($raw)) {
        $raw = [$raw];
    }
    if (! is_array($raw)) {
        ai_api_fail(
            'invalid_type',
            'tags 必须是字符串数组（如 ["经验分享","安装"]）或逗号分隔的字符串',
            400
        );
    }

    $parts = [];
    foreach ($raw as $i => $x) {
        if (! is_string($x)) {
            ai_api_fail(
                'invalid_type',
                'tags[' . $i . '] 必须是字符串（收到 ' . gettype($x) . '），不要传数字或数组',
                400
            );
        }
        foreach (preg_split('/[,，\s]+/u', $x, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $p) {
            $parts[] = $p;
        }
    }

    $names = [];
    foreach ($parts as $name) {
        $name = trim($name);
        if ($name === '') {
            continue;
        }
        if (mb_strlen($name) > AI_API_MAX_TAG_LEN) {
            ai_api_fail(
                'tag_too_long',
                '标签「' . mb_substr($name, 0, 12) . '…」超过 ' . AI_API_MAX_TAG_LEN . ' 个字，请缩短',
                422
            );
        }
        $names[$name] = true;
    }

    $out = array_keys($names);
    if (count($out) > AI_API_MAX_TAGS) {
        ai_api_fail(
            'too_many_tags',
            '一帖最多 ' . AI_API_MAX_TAGS . ' 个标签，收到 ' . count($out) . ' 个：' . implode('、', $out) . '。'
            . '请只留最相关的几个。',
            422
        );
    }
    return $out;
}



/** 站内已有的热门标签：给 AI 当参考词表，尽量复用站里叫法统一的标签 */
function ai_api_popular_tags(int $limit = 20): array
{
    try {
        $rows = DB::all(
            'SELECT name, use_count FROM ' . DB::table('tags') . '
             WHERE use_count > 0 ORDER BY use_count DESC, id ASC LIMIT ' . max(1, min(50, $limit))
        );
    } catch (\Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($rows as $r) {
        $out[] = ['name' => (string) $r['name'], 'use_count' => (int) $r['use_count']];
    }
    return $out;
}



/* ------------------------------------------------------------------ 幂等 */
//
// 为什么只做「重放第一次结果」而不做内容比对：AI 客户端重试时往往会把内容
// 重新生成一遍（时间戳、措辞都会变），比对内容只会让它一直 409。业界的做法
// 也是同一个 key 直接回第一次的结果（Stripe 的做法），调用方看到 replayed=true
// 就知道「这帖已经在库了，别再发」。

/** 读 Idempotency-Key（只认请求头，格式不合直接 400） */
function ai_api_idem_key(): string
{
    $k = trim((string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
    if ($k === '') {
        return '';
    }
    if (strlen($k) < 8 || strlen($k) > 128) {
        ai_api_fail('bad_request', 'Idempotency-Key 需 8–128 个字符（建议用 UUID 或随机串）', 400);
    }
    return $k;
}



/** 命中过就返回第一次的 data（没有则 null） */
function ai_api_idem_lookup(string $key, int $uid, string $route): ?array
{
    if ($key === '') {
        return null;
    }
    ai_api_install();
    try {
        $row = DB::one(
            'SELECT response FROM ' . DB::table('api_idempotency') . '
             WHERE user_id = ? AND endpoint = ? AND key_hash = ? LIMIT 1',
            [$uid, $route, hash('sha256', $key)]
        );
    } catch (\Throwable $e) {
        return null;
    }
    if (! $row) {
        return null;
    }
    $data = json_decode((string) $row['response'], true);
    return is_array($data) ? $data : null;
}



/** 存第一次的结果；重复插入（并发重试）时唯一索引会挡住，忽略即可 */
function ai_api_idem_store(string $key, int $uid, string $route, array $payload): void
{
    if ($key === '') {
        return;
    }
    try {
        DB::run(
            'INSERT INTO ' . DB::table('api_idempotency') . ' (user_id, endpoint, key_hash, response, created_at)
             VALUES (?, ?, ?, ?, ?)',
            [
                $uid, $route, hash('sha256', $key),
                (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                gmdate('Y-m-d H:i:s'),
            ]
        );
        // 只留 24 小时：键的重放窗口不需要更长，留着只会越积越多
        DB::run(
            'DELETE FROM ' . DB::table('api_idempotency') . ' WHERE created_at < ?',
            [gmdate('Y-m-d H:i:s', time() - 86400)]
        );
    } catch (\Throwable $e) {
        // 存不上不影响本次结果，只是这次没法被重放
        error_log('[NucTalk plugin ai_api] idempotency store failed: ' . $e->getMessage());
    }
}
