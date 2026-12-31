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



/* ------------------------------------------------------------------ 端点 */

function ai_api_handle(string $route): void
{
    // 只认 PUT / GET。
    // POST 根本到不了这里 —— 核心的 checkCsrf() 在 Plugin::boot() 之前就把它挡回去了，
    // 客户端收到的是 419 加一句中文提示。所以这里显式告诉对方「改成 PUT」，
    // 否则排查的人只会以为是权限问题。
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (! in_array($method, ['PUT', 'GET'], true)) {
        header('Allow: PUT, GET');
        ai_api_fail('method_not_allowed', '本接口只接受 PUT 请求（GET 也能用于只读接口）。POST 会被论坛的 CSRF 校验拦截，请把请求方法改成 PUT。', 405);
    }

    $auth = ai_api_auth();
    $token = $auth['token'];
    $user = $auth['user'];

    // 幂等：同一个 key 重放时直接回第一次的结果，绝不再写一遍库。
    // 只对「写」接口生效 —— 读接口重放没有任何副作用，不需要拦。
    $idem = ai_api_idem_key();
    if ($idem !== '' && in_array($route, ['api.thread.create', 'api.post.reply'], true)) {
        $hit = ai_api_idem_lookup($idem, (int) $user['id'], $route);
        if ($hit !== null) {
            ai_api_json([
                'ok' => true,
                'data' => $hit,
                'replayed' => true,
                'note' => '这个 Idempotency-Key 已经用过，返回的是第一次的结果，没有重复发帖。',
            ]);
        }
    }

    switch ($route) {
        case 'api.me':
            ai_api_route_me($token, $user);
            break;
        case 'api.forums':
            ai_api_route_forums($token, $user);
            break;
        case 'api.thread.create':
            ai_api_route_create($token, $user, $idem);
            break;
        case 'api.post.reply':
            ai_api_route_reply($token, $user, $idem);
            break;
        case 'api.upload':
            ai_api_route_upload($token, $user);
            break;
        default:
            ai_api_fail('unknown_endpoint', '没有这个接口：' . $route, 404);
    }
}



/** 可用版块：令牌限定 + 账号确实有发主题权限 */
function ai_api_forums(array $token, array $user): array
{
    $rows = DB::all(
        'SELECT id, name, parent_id FROM ' . DB::table('forums') . '
         WHERE type = ? AND status = ? ORDER BY position, id',
        ['forum', 'open']
    );
    $limit = (int) $token['forum_id'];
    $out = [];
    foreach ($rows as $f) {
        $fid = (int) $f['id'];
        if ($limit > 0 && $fid !== $limit) {
            continue;
        }
        if (! Perm::can($user, 'thread.create', $fid)) {
            continue;
        }
        $out[] = ['id' => $fid, 'name' => (string) $f['name']];
    }
    return $out;
}



function ai_api_route_me(array $token, array $user): never
{
    ai_api_ok([
        'user' => [
            'id' => (int) $user['id'],
            'username' => (string) $user['username'],
            'role' => (string) $user['role'],
        ],
        'token' => [
            'name' => (string) ($token['name'] ?? ''),
            'restricted_forum_id' => (int) $token['forum_id'],
            'expires_at' => $token['expires_at'] ?: null,
            'last_used_at' => $token['last_used_at'] ?: null,
        ],
        'forums' => ai_api_forums($token, $user),
        // 站内已有的热门标签：写 tags 时优先从这里挑，避免站里叫「安装」、AI 却写成「安装教程」
        'popular_tags' => ai_api_popular_tags(),
        'limits' => [
            'calls_per_hour' => AI_API_PER_HOUR,
            'attachments_per_post' => AI_API_MAX_ATTACH,
            'tags_per_thread' => AI_API_MAX_TAGS,
            'tag_max_length' => AI_API_MAX_TAG_LEN,
            'upload_max_mb' => round(\App\Attachment::maxBytes() / 1048576, 1),
            // 重试保护：写接口带上这个头，同一个 key 再来一次只会拿回第一次的结果
            'idempotency_header' => 'Idempotency-Key（8–128 字符，24 小时内有效，仅 api.thread.create / api.post.reply）',
        ],
        'endpoints' => [
            'api.me' => 'PUT / GET，校验令牌并返回身份、可用版块与站内热门标签',
            'api.forums' => 'PUT / GET，只返回版块列表',
            'api.thread.create' => 'PUT {forum_id, title, content, tags?, attachment_ids?}，tags 为字符串数组；可带 Idempotency-Key',
            'api.post.reply' => 'PUT {thread_id, content, attachment_ids?}，可带 Idempotency-Key',
            'api.upload' => 'PUT {name, data}，data 为文件内容的 base64，返回绝对 url 与 markdown',
        ],
    ]);
}



function ai_api_route_forums(array $token, array $user): never
{
    ai_api_ok(['forums' => ai_api_forums($token, $user)]);
}



function ai_api_route_create(array $token, array $user, string $idem = ''): never
{
    $in = ai_api_body();

    $forumId = ai_api_int($in['forum_id'] ?? null);
    if ($forumId === null || $forumId <= 0) {
        ai_api_fail('bad_request', '缺少 forum_id，或者它不是整数。先调 api.forums 拿到可用版块的 id。', 400);
    }
    // 版块存在性与开关状态要在调 createThread 之前判，否则它内部抛的
    // 「版块不存在」「该版块已关闭发帖」会被下面的 catch 统一归到
    // content_rejected（422），调用方会以为是自己内容不合规，白改半天正文。
    $forum = \App\Forum::forum($forumId);
    if (! $forum || (string) ($forum['type'] ?? '') !== 'forum') {
        ai_api_fail('forum_not_found', '版块不存在：' . $forumId . '。调 api.forums 看可用版块。', 404);
    }
    if ((string) ($forum['status'] ?? '') !== 'open') {
        ai_api_fail('forum_closed', '版块「' . (string) $forum['name'] . '」已关闭发帖', 409);
    }
    $limit = (int) $token['forum_id'];
    if ($limit > 0 && $forumId !== $limit) {
        ai_api_fail('forum_forbidden', '这个令牌只能发到版块 ' . $limit . '，不能发到 ' . $forumId, 403);
    }
    // 必须在调 createThread 之前自查：
    // 它内部走 Perm::require()，而 Perm::require 失败时是 Util::abort() ——
    // 直接输出一整页 HTML 404 并 exit。AI 收到网页只会说「返回的不是 JSON」。
    if (! Perm::can($user, 'thread.create', $forumId)) {
        ai_api_fail('forum_forbidden', '当前账号没有在版块 ' . $forumId . ' 发主题的权限', 403);
    }

    $aids = ai_api_attachments($in, (int) $user['id']);
    // 标签在发帖前先校验完：类型/数量/长度不合规直接 422，不要等主题建好了再发现
    $tagNames = ai_api_tags($in['tags'] ?? null);

    try {
        $threadId = \App\Forum::createThread([
            'forum_id' => $forumId,
            'title' => (string) ($in['title'] ?? ''),
            'content' => (string) ($in['content'] ?? ''),
            // createThread 只认逗号分隔的字符串（网页发帖框同款），这里拼回去；
            // 标签名本身不允许含逗号/空白，syncTags 的拆分规则与 ai_api_tags 完全一致
            'tags' => implode(',', $tagNames),
            'attachment_ids' => $aids,
        ], $user);
    } catch (\InvalidArgumentException $e) {
        // 标题长度、正文长度、敏感词、版块已关闭……都是这一类，属于「内容不合规」
        ai_api_fail('content_rejected', $e->getMessage(), 422);
    } catch (\Throwable $e) {
        error_log('[NucTalk plugin ai_api] thread.create failed: ' . $e->getMessage());
        // 内部异常只进 error_log，不回给调用方（避免路径 / SQL 等细节外泄）
        ai_api_fail('internal', '发帖失败，请稍后重试或查看站点错误日志', 500);
    }

    $thread = DB::one(
        'SELECT id, title, status, created_at FROM ' . DB::table('threads') . ' WHERE id = ?',
        [$threadId]
    ) ?: [];
    $first = DB::one(
        'SELECT id FROM ' . DB::table('posts') . ' WHERE thread_id = ? ORDER BY id LIMIT 1',
        [$threadId]
    ) ?: [];

    // 核心的 createThread() 已经写了一条 thread.create 审计；
    // 这条 api.thread.create 是为了能反查「哪些帖是通过接口发的」，两条语义不同
    \App\User::audit((int) $user['id'], 'api.thread.create', 'thread', (int) $threadId);

    $payload = [
        'id' => (int) $threadId,
        'post_id' => (int) ($first['id'] ?? 0),
        'title' => (string) ($thread['title'] ?? ''),
        // published / pending：站点开了「本版审核」或内容命中敏感词时会是 pending，
        // 这时候帖子上只有作者和管理员能看到，别让 AI 以为发出去了公众就能看到
        'status' => (string) ($thread['status'] ?? ''),
        'visible_to_public' => (string) ($thread['status'] ?? '') === 'published',
        'url' => ai_api_base() . '/index.php?r=thread.view&id=' . (int) $threadId,
        'tags' => $tagNames,
        'attachments' => $aids,
    ];
    ai_api_idem_store($idem, (int) $user['id'], 'api.thread.create', $payload);
    ai_api_ok($payload);
}



function ai_api_route_reply(array $token, array $user, string $idem = ''): never
{
    $in = ai_api_body();

    $threadId = ai_api_int($in['thread_id'] ?? null);
    if ($threadId === null || $threadId <= 0) {
        ai_api_fail('bad_request', '缺少 thread_id，或者它不是整数', 400);
    }
    $thread = DB::one(
        'SELECT id, forum_id, status, is_locked, deleted_at FROM ' . DB::table('threads') . ' WHERE id = ?',
        [$threadId]
    );
    if (! $thread || ! empty($thread['deleted_at'])) {
        ai_api_fail('not_found', '主题不存在：' . $threadId, 404);
    }
    $forumId = (int) $thread['forum_id'];
    // 待审/驳回的主题只有作者和管理员能回，能公开回复的只有 published
    if ((string) $thread['status'] !== 'published') {
        ai_api_fail('thread_unavailable', '该主题当前状态是「' . (string) $thread['status'] . '」，还不能回复', 409);
    }
    if (! empty($thread['is_locked'])) {
        ai_api_fail('thread_locked', '该主题已锁定，无法回复', 409);
    }
    $limit = (int) $token['forum_id'];
    if ($limit > 0 && $forumId !== $limit) {
        ai_api_fail('forum_forbidden', '这个令牌只能用于版块 ' . $limit . '，该主题在版块 ' . $forumId, 403);
    }
    if (! Perm::can($user, 'thread.reply', $forumId)) {
        ai_api_fail('forum_forbidden', '当前账号没有回复这个版块的权限', 403);
    }

    $aids = ai_api_attachments($in, (int) $user['id']);

    try {
        $postId = \App\Forum::reply([
            'thread_id' => $threadId,
            'content' => (string) ($in['content'] ?? ''),
            'attachment_ids' => $aids,
        ], $user);
    } catch (\InvalidArgumentException $e) {
        ai_api_fail('content_rejected', $e->getMessage(), 422);
    } catch (\Throwable $e) {
        error_log('[NucTalk plugin ai_api] post.reply failed: ' . $e->getMessage());
        ai_api_fail('internal', '回复失败，请稍后重试或查看站点错误日志', 500);
    }

    $post = DB::one('SELECT id, floor, status FROM ' . DB::table('posts') . ' WHERE id = ?', [$postId]) ?: [];
    \App\User::audit((int) $user['id'], 'api.post.reply', 'post', (int) $postId);

    $payload = [
        'post_id' => (int) $postId,
        'thread_id' => $threadId,
        'floor' => (int) ($post['floor'] ?? 0),
        'status' => (string) ($post['status'] ?? ''),
        'visible_to_public' => (string) ($post['status'] ?? '') === 'published',
        'url' => ai_api_base() . '/index.php?r=thread.view&id=' . $threadId . '#p' . (int) $postId,
        'attachments' => $aids,
    ];
    ai_api_idem_store($idem, (int) $user['id'], 'api.post.reply', $payload);
    ai_api_ok($payload);
}



/**
 * 传图。
 *
 * 收的是 base64 而不是 multipart —— PUT 请求 PHP 不解析 multipart，$_FILES 永远是空的。
 * 交给 Attachment::upload() 时带 $trustedLocal = true，它会跳过 is_uploaded_file()
 * 改用 realpath 校验，但后面的类型检测、脚本扫描、像素炸弹防护、每日额度、
 * 水印、展示版生成全部照常跑。
 */
function ai_api_route_upload(array $token, array $user): never
{
    $in = ai_api_body();

    $data = (string) ($in['data'] ?? '');
    if ($data === '') {
        ai_api_fail('bad_request', '缺少 data 字段（文件内容的 base64 编码）', 400);
    }
    // 兼容 data:image/png;base64,xxxx 这种整段粘贴
    if (preg_match('#^data:[^;]+;base64,#', $data, $m)) {
        $data = substr($data, strlen($m[0]));
    }
    $data = str_replace([' ', "\n", "\r", "\t"], '', $data);
    $bin = base64_decode($data, true);
    if ($bin === false || $bin === '') {
        ai_api_fail('bad_base64', 'data 不是合法的 base64', 400);
    }

    $max = \App\Attachment::maxBytes();
    if (strlen($bin) > $max) {
        ai_api_fail('too_large', '文件超过 ' . round($max / 1048576, 1) . 'MB 上限', 413);
    }

    $name = trim((string) ($in['name'] ?? ''));
    if ($name === '') {
        $name = 'ai-' . gmdate('Ymd-His') . '.png';
    }
    // 只留文件名：调用方可能传 ../ 或绝对路径，不能让它影响落盘位置
    $name = mb_substr(basename(str_replace('\\', '/', $name)), 0, 120);
    if ($name === '' || $name === '.' || $name === '..') {
        $name = 'ai-upload.png';
    }

    // 临时文件放 data/ 下：和附件目录同盘，rename 才能成功（跨分区会失败）
    $tmp = NUCTALK_DATA . '/ai-api-' . bin2hex(random_bytes(8)) . '.tmp';
    if (@file_put_contents($tmp, $bin) === false) {
        ai_api_fail('io', '服务器无法写入临时文件，请检查 data/ 目录权限', 500);
    }

    try {
        $att = \App\Attachment::upload((int) $user['id'], [
            'tmp_name' => $tmp,
            'name' => $name,
            'size' => strlen($bin),
            'error' => UPLOAD_ERR_OK,
        ], null, true);
    } catch (\InvalidArgumentException $e) {
        @unlink($tmp);
        ai_api_fail('upload_rejected', $e->getMessage(), 422);
    } catch (\Throwable $e) {
        @unlink($tmp);
        error_log('[NucTalk plugin ai_api] upload failed: ' . $e->getMessage());
        ai_api_fail('internal', '上传失败，请稍后重试或查看站点错误日志', 500);
    }
    // 成功时 upload() 已经把文件搬走了；失败路径上面各自清理过，这里再兜一次
    @unlink($tmp);

    $relative = 'index.php?r=attachment.download&id=' . (int) $att['id'];
    // 绝对地址：AI 常把 markdown 直接塞进正文，相对地址从帖子页读是对的，
    // 但一旦被复制到别处（邮件、另一个站、素材库）就全成了死链。
    $absolute = ai_api_base() . '/' . $relative;
    ai_api_ok([
        'id' => (int) $att['id'],
        'name' => (string) $att['name'],
        'mime' => (string) $att['mime'],
        'size' => strlen($bin),
        'width' => $att['width'],
        'height' => $att['height'],
        // 直接把这段塞进 content 里就能显示；也可以只用 attachment_ids 挂上去
        'markdown' => '![](' . $absolute . ')',
        'url' => $absolute,
        // 站内相对路径保留一份：脚本要拼进 <img src> 时不受域名换绑影响
        'relative_url' => $relative,
    ]);
}
