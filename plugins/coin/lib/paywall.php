<?php

declare(strict_types=1);

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

use Core\DB;
use Core\Icon;
use Core\Perm;
use Core\Schema;
use Core\Util;



/* ------------------------------------------------------------------ 付费内容 */

/**
 * 把代码块、行内代码和反斜杠转义的标记替换为等长空白。
 *
 * 等长很重要：匹配到的字节偏移仍可直接用于原始 Markdown 截取正文。
 */
function coin_pay_mask_literals(string $md): string
{
    $blank = static function (string $s): string {
        return preg_replace('/[^\r\n]/', ' ', $s) ?? str_repeat(' ', strlen($s));
    };
    // 与 Core\Markdown 的围栏代码块规则保持一致，避免把示例文本当成付费标记。
    $out = preg_replace_callback('/```[^\n]*\n[\s\S]*?```/', static fn(array $m): string => $blank($m[0]), $md) ?? $md;
    $out = preg_replace_callback('/`[^`\n]+`/', static fn(array $m): string => $blank($m[0]), $out) ?? $out;
    // 编辑器会把字面方括号存成 \[pay...\]；转义后的内容只应按文字展示。
    $out = preg_replace('/\\\\\[/', '  ', $out) ?? $out;
    return $out;
}



/**
 * 统一解析付费段。保存、渲染和附件鉴权都必须使用这一份结果。
 *
 * 当前数据模型每条帖子只有一个价格，因此只接受一个完整闭合的付费段：
 *   [pay=5]正文[/pay] 或等价的大小写写法；[pay] 等价于 [pay=1]。
 *
 * @return array{ok:bool,has_marker:bool,price:int,text:string,start:int,end:int,error:string}
 */
function coin_pay_parse(string $md): array
{
    $empty = [
        'ok' => true, 'has_marker' => false, 'price' => 0, 'text' => '',
        'start' => -1, 'end' => -1, 'error' => '',
    ];
    $masked = coin_pay_mask_literals($md);
    $signal = preg_match_all('/\[\/?pay(?=[=\]\s])/i', $masked);
    if (! $signal) return $empty;

    $tokens = [];
    if (! preg_match_all('/\[(\/?)pay(?=[=\]\s])([^\]]*)\]/i', $masked, $mt, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        return ['ok' => false, 'has_marker' => true, 'price' => 0, 'text' => '', 'start' => -1, 'end' => -1,
            'error' => '付费标记没有正确闭合'];
    }
    // [pay=5 这种缺少 ] 的残缺开标记也要拒绝，不能当成普通文字直接公开。
    if (count($mt) !== (int) $signal) {
        return ['ok' => false, 'has_marker' => true, 'price' => 0, 'text' => '', 'start' => -1, 'end' => -1,
            'error' => '付费标记格式不完整'];
    }

    $open = null;
    $block = null;
    foreach ($mt as $m) {
        $whole = (string) $m[0][0];
        $offset = (int) $m[0][1];
        $isClose = (string) $m[1][0] === '/';
        $suffix = (string) $m[2][0];

        if ($isClose) {
            if ($suffix !== '') {
                return ['ok' => false, 'has_marker' => true, 'price' => 0, 'text' => '', 'start' => -1, 'end' => -1,
                    'error' => '结束标记 [/pay] 不能带价格'];
            }
            if ($open === null) {
                return ['ok' => false, 'has_marker' => true, 'price' => 0, 'text' => '', 'start' => -1, 'end' => -1,
                    'error' => '出现了没有开头标记的 [/pay]'];
            }
            if ($block !== null) {
                return ['ok' => false, 'has_marker' => true, 'price' => 0, 'text' => '', 'start' => -1, 'end' => -1,
                    'error' => '每条帖子只能包含一个付费内容区块'];
            }
            $bodyStart = (int) $open['body_start'];
            $text = substr($md, $bodyStart, $offset - $bodyStart);
            if (trim($text) === '') {
                return ['ok' => false, 'has_marker' => true, 'price' => 0, 'text' => '', 'start' => -1, 'end' => -1,
                    'error' => '付费内容不能为空'];
            }
            $block = [
                'price' => (int) $open['price'],
                'text' => trim($text),
                'start' => (int) $open['start'],
                'end' => $offset + strlen($whole),
            ];
            $open = null;
            continue;
        }

        if ($open !== null) {
            return ['ok' => false, 'has_marker' => true, 'price' => 0, 'text' => '', 'start' => -1, 'end' => -1,
                'error' => '付费标记不能嵌套或同时打开多个'];
        }
        if ($suffix === '') {
            $price = 1;
        } elseif (preg_match('/^=([0-9]{1,6})$/D', $suffix, $pm)) {
            $price = (int) $pm[1];
        } else {
            return ['ok' => false, 'has_marker' => true, 'price' => 0, 'text' => '', 'start' => -1, 'end' => -1,
                'error' => '付费价格必须是 1–999999 的整数'];
        }
        if ($price < 1) {
            return ['ok' => false, 'has_marker' => true, 'price' => 0, 'text' => '', 'start' => -1, 'end' => -1,
                'error' => '付费价格必须大于 0'];
        }
        $open = ['price' => $price, 'start' => $offset, 'body_start' => $offset + strlen($whole)];
    }

    if ($open !== null) {
        return ['ok' => false, 'has_marker' => true, 'price' => 0, 'text' => '', 'start' => -1, 'end' => -1,
            'error' => '付费标记缺少结束标记 [/pay]'];
    }
    if ($block === null) return $empty;
    return [
        'ok' => true, 'has_marker' => true, 'price' => (int) $block['price'], 'text' => (string) $block['text'],
        'start' => (int) $block['start'], 'end' => (int) $block['end'], 'error' => '',
    ];
}



/** 兼容旧调用：解析失败或没有完整付费段时返回 null，不建立收费记录。 */
function coin_parse_price(string $md): ?int
{
    $p = coin_pay_parse($md);
    return $p['ok'] && $p['has_marker'] ? (int) $p['price'] : null;
}



/** 保存前统一校验。畸形标记必须在写库之前中断，AI/API 会继承为 422。 */
function coin_validate_pay_markup(string $md, bool $editingExisting, int $forumId = 0): array
{
    $p = coin_pay_parse($md);
    if (! $p['ok']) {
        throw new \InvalidArgumentException('付费内容格式错误：' . $p['error']);
    }
    if (! $p['has_marker']) return $p;
    $max = max(1, (int) coin_cfg()['price_max']);
    if ((int) $p['price'] > $max) {
        throw new \InvalidArgumentException('付费价格不能超过 ' . $max . ' ' . coin_name());
    }
    if (! coin_cfg()['pay_on'] && ! $editingExisting) {
        throw new \InvalidArgumentException('付费内容发布已暂停；已有付费帖仍会继续受到保护');
    }
    if ($forumId > 0 && ! coin_forum_allows('pay', $forumId) && ! $editingExisting) {
        throw new \InvalidArgumentException('本版块目前不支持新增付费内容');
    }
    return $p;
}



/** 发帖后同步付费标记；只接受统一解析器确认过的完整区间。 */
function coin_sync_paywall(int $postId, string $md): void
{
    if (! coin_cfg()['pay_on']) return;
    $p = coin_pay_parse($md);
    if (! $p['ok'] || ! $p['has_marker']) return;
    try {
        DB::insertIgnore('coin_paywall', [
            'post_id' => $postId, 'price' => (int) $p['price'], 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    } catch (\Throwable $e) {
        // 已有记录（编辑帖子重复触发），保持原价
    }
}



/** 编辑后同步价格；畸形标记不删除旧保护，等作者修正后再次保存。 */
function coin_sync_paywall_edit(int $postId, string $md): void
{
    if ($postId <= 0) return;
    $p = coin_pay_parse($md);
    if (! $p['ok']) return;
    try {
        if (! $p['has_marker']) {
            DB::run('DELETE FROM ' . DB::table('coin_paywall') . ' WHERE post_id = ?', [$postId]);
            return;
        }
        $price = (int) $p['price'];
        $exists = (int) DB::scalar(
            'SELECT COUNT(*) FROM ' . DB::table('coin_paywall') . ' WHERE post_id = ?', [$postId]
        );
        if ($exists > 0) {
            DB::run('UPDATE ' . DB::table('coin_paywall') . ' SET price = ? WHERE post_id = ?', [$price, $postId]);
        } else {
            DB::insert('coin_paywall', [
                'post_id' => $postId, 'price' => $price, 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }
    } catch (\Throwable $e) {
        error_log('[NucTalk plugin coin] sync paywall on edit failed: ' . $e->getMessage());
    }
}



function coin_price_of(int $postId): ?int
{
    try {
        $v = DB::scalar('SELECT price FROM ' . DB::table('coin_paywall') . ' WHERE post_id = ?', [$postId]);
        return $v === false || $v === null ? null : (int) $v;
    } catch (\Throwable $e) {
        return null;
    }
}



function coin_has_bought(int $postId, int $uid): bool
{
    if ($postId <= 0 || $uid <= 0) return false;
    try {
        return (int) DB::scalar(
            'SELECT COUNT(*) FROM ' . DB::table('coin_purchase') . ' WHERE post_id = ? AND user_id = ?',
            [$postId, $uid]
        ) > 0;
    } catch (\Throwable $e) {
        return false;
    }
}



/**
 * 购买付费内容。
 * 顺序很关键：先在事务里插购买记录（唯一索引冲突即视为已购买并整体回滚），再扣款。
 * 这样并发双击也不会扣两次。
 *
 * @return array{ok:bool,msg:string}
 */
function coin_buy(int $postId, array $user): array
{
    $price = coin_price_of($postId);
    if ($price === null) return ['ok' => false, 'msg' => '这条内容不需要购买'];

    $post = DB::one('SELECT id, user_id FROM ' . DB::table('posts') . ' WHERE id = ?', [$postId]);
    if (! $post) return ['ok' => false, 'msg' => '内容不存在'];

    $uid = (int) $user['id'];
    if ((int) $post['user_id'] === $uid) return ['ok' => false, 'msg' => '这是你自己的内容'];
    if (coin_has_bought($postId, $uid)) return ['ok' => false, 'msg' => '你已经购买过了'];

    try {
        coin_atomic(static function () use ($postId, $uid, $price): void {
            DB::insert('coin_purchase', [
                'post_id' => $postId, 'user_id' => $uid, 'amount' => $price,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            if (! coin_spend($uid, $price, 'purchase', 'post', $postId, '购买付费内容')) {
                // 抛异常让整个事务回滚，购买记录也不会留下
                throw new \RuntimeException('余额不足');
            }
        });
    } catch (\Throwable $e) {
        if ($e instanceof \RuntimeException && $e->getMessage() === '余额不足') {
            return ['ok' => false, 'msg' => '余额不足，还差 ' . max(0, $price - coin_balance($uid)) . ' ' . coin_name()];
        }
        // 唯一索引冲突：另一个请求刚买过
        if (coin_has_bought($postId, $uid)) return ['ok' => false, 'msg' => '你已经购买过了'];
        error_log('[coin] buy failed: ' . $e->getMessage());
        return ['ok' => false, 'msg' => '购买失败，请稍后重试'];
    }

    return ['ok' => true, 'msg' => '已解锁'];
}



/**
 * 正文渲染：处理 [pay] 段。
 * 未购买分支**不输出原文**，这是防止「查看源码白嫖」的关键。
 */
function coin_render_body(string $html, array $post, ?array $viewer): string
{
    $postId = (int) ($post['id'] ?? 0);
    $price = coin_price_of($postId);
    if ($price === null) return $html;

    $uid = (int) ($viewer['id'] ?? 0);
    $isAuthor = $uid > 0 && $uid === (int) ($post['user_id'] ?? 0);
    $isAdmin = $viewer !== null && Perm::can($viewer, 'admin.content');
    $unlocked = $isAuthor || $isAdmin || coin_has_bought($postId, $uid);

    $gate = coin_gate_html($postId, $price, $viewer, $post);
    $open = static fn (string $inner): string => '<div class="pay-body">' . $inner . '</div>';

    // 是否“暂停发布新付费内容”只影响编辑器与保存，不影响历史内容的读取保护。
    // 解析器和 HTML 转换必须同时确认恰好一个完整区间；任何不一致都 fail-closed。
    $parsed = coin_pay_parse((string) ($post['content_md'] ?? ''));
    if (! $parsed['ok'] || ! $parsed['has_marker']) {
        return $unlocked ? $html : $gate;
    }

    // 代码块内的 [pay] 只是示例文字，不允许被 HTML 正则误替换。
    $savedCode = [];
    $maskToken = 'NTCD' . bin2hex(random_bytes(4)) . '_';
    $maskedHtml = preg_replace_callback(
        '/<(pre|code)\b[^>]*>[\s\S]*?<\/\1>/i',
        static function (array $m) use (&$savedCode, $maskToken): string {
            $i = count($savedCode);
            $savedCode[] = $m[0];
            return $maskToken . $i . $maskToken;
        },
        $html
    );
    if ($maskedHtml === null) return $unlocked ? $html : $gate;

    $replaced = 0;
    $replace = static function (array $m) use (&$replaced, $unlocked, $gate, $open): string {
        $replaced++;
        return $unlocked ? $open($m[1]) : $gate;
    };

    // 情况一：付费段里有多行（Markdown 会把它拆成好几个块）。
    // 渲染结果长这样：<p>[pay=10]</p><p>第一行</p><ul>…</ul><p>[/pay]</p>
    // 必须单独先处理——如果直接套用下面那条「单段」正则，捕获组会把中间的
    // </p><p> 一起吃进来，包进 div 后就成了 <div class="pay-body"></p>…<p></div>，
    // 标签错配、后续段落全被吞进卡片里。
    $maskedHtml = preg_replace_callback(
        '/<p>\s*\[pay(?:=\d{1,6})?\]\s*<\/p>([\s\S]*?)<p>\s*\[\/pay\]\s*<\/p>/i',
        $replace,
        $maskedHtml
    ) ?? $maskedHtml;

    // 情况二：整段被同一个 <p> 包住（单行写法）。替换成块级 div，避免 p 里套 div。
    $maskedHtml = preg_replace_callback(
        '/<p>\s*\[pay(?:=\d{1,6})?\]([\s\S]*?)\[\/pay\]\s*<\/p>/i',
        $replace,
        $maskedHtml
    ) ?? $maskedHtml;

    // 情况三：行内写法（前后还有别的文字）。用 span 承载，保持在 p 内部也合法。
    $replaceInline = static function (array $m) use (&$replaced, $unlocked, $price): string {
        $replaced++;
        return $unlocked
            ? '<span class="pay-body-inline">' . $m[1] . '</span>'
            : '<span class="pay-gate-inline">付费内容 · ' . $price . ' ' . Util::e(coin_name()) . '</span>';
    };
    $maskedHtml = preg_replace_callback(
        '/\[pay(?:=\d{1,6})?\]([\s\S]*?)\[\/pay\]/i',
        $replaceInline,
        $maskedHtml
    ) ?? $maskedHtml;

    if ($replaced !== 1) return $unlocked ? $html : $gate;
    foreach ($savedCode as $i => $code) {
        $maskedHtml = str_replace($maskToken . $i . $maskToken, $code, $maskedHtml);
    }
    return $maskedHtml;
}



/** 付费门卡片：登录 / 余额 / 价格 / 购买按钮 */
function coin_gate_html(int $postId, int $price, ?array $viewer, array $post): string
{
    $name = Util::e(coin_name());
    $action = 'index.php?r=plugin.page&amp;slug=coin&amp;act=buy';

    if ($viewer === null) {
        $foot = '<a class="btn btn-primary btn-sm" href="index.php?r=user.login">登录后购买</a>';
        $bal = '';
    } else {
        $balance = coin_balance((int) $viewer['id']);
        $bal = '<span class="pg-bal">余额 ' . $balance . ' ' . $name . '</span>';
        $foot = $balance >= $price
            ? '<form method="post" action="' . $action . '" class="pg-form">'
              . Util::csrfField()
              . '<input type="hidden" name="post_id" value="' . $postId . '">'
              . '<button class="btn btn-primary btn-sm" type="submit">支付 ' . $price . ' ' . $name . ' 解锁</button>'
              . '</form>'
            : '<span class="pg-short">余额不足，还差 ' . max(0, $price - $balance) . ' ' . $name . '</span>';
    }

    return '<div class="pay-gate">'
        . '<div class="pg-head"><span class="pg-lock">🔒</span>'
        . '<b>此处为付费内容</b><span class="pg-price">' . $price . ' ' . $name . '</span></div>'
        . '<div class="pg-tip">购买后可永久查看，作者与管理员不受限制。</div>'
        . '<div class="pg-foot">' . $foot . $bal . '</div>'
        . '</div>';
}



/* ------------------------------------------------ 付费段里的图片 / 附件 */

/**
 * 正文引用了哪些附件 id。
 *
 * 编辑器存下来的写法有两种：Markdown 链接 `index.php?r=attachment.download&id=5`，
 * 以及 HTML 里被实体化成 `&amp;id=5` 的写法。两种都要认，否则「引用到了」判断不出来，
 * 附件会被误判成「没在正文出现」，反而被当成公开附件放行。
 *
 * @return int[]
 */
function coin_md_attachment_ids(string $md): array
{
    if (! preg_match_all('/attachment\.(?:download|file)[^"\'\s\)<>]*[?&](?:amp;)?id=(\d+)/i', $md, $m)) {
        return [];
    }
    return array_map('intval', $m[1]);
}



/**
 * 下载前的付费判定。
 *
 * 正文 HTML 里，付费段被整块换成了付费门——但附件的 URL 是 `?id=5` 这种可枚举的
 * 形式，绕过页面直接请求就能拿走，等于付费内容白送。所以下载这一层必须再判一次：
 *
 *   - 该楼层没有付费段            → 放行（普通附件）
 *   - 附件在公开部分也被引用      → 放行（正文里本来就贴出来了）
 *   - 作者 / 管理员 / 已购买      → 放行
 *   - 只出现在付费段里            → 未解锁按不存在处理
 *
 * 注意能力边界：站内上传的图片与附件能这样保护；外链图床（`![](https://…)`）
 * 绕过了本站，URL 一旦泄露就管不住了——这一点写在类注释和安装说明里。
 */
function coin_guard_attachment(bool $allow, array $payload): bool
{
    if (! $allow) return false;

    $att = $payload['attachment'] ?? null;
    $viewer = $payload['viewer'] ?? null;
    if (! is_array($att)) return true;

    $postId = (int) ($att['post_id'] ?? 0);
    if ($postId <= 0) return true;
    if (coin_price_of($postId) === null) return true;   // 这一楼没有付费内容

    $uid = (int) ($viewer['id'] ?? 0);
    $post = DB::one('SELECT user_id, content_md FROM ' . DB::table('posts') . ' WHERE id = ?', [$postId]);
    if (! $post) return false;

    $isAuthor = $uid > 0 && ($uid === (int) $post['user_id'] || $uid === (int) ($att['user_id'] ?? 0));
    $isAdmin = is_array($viewer) && Perm::can($viewer, 'admin.content');
    if ($isAuthor || $isAdmin || coin_has_bought($postId, $uid)) return true;

    $attId = (int) ($att['id'] ?? 0);
    $md = (string) $post['content_md'];

    // 有付费记录但 Markdown 结构不合法时，无法可靠判断附件属于公开段还是付费段。
    // 对未解锁访问者统一拒绝，避免畸形标记把附件变成公开直链。
    $parsed = coin_pay_parse($md);
    if (! $parsed['ok'] || ! $parsed['has_marker']) return false;

    // 只剥离解析器确认的付费区间，剩下的才是真正公开的正文。
    $public = substr($md, 0, (int) $parsed['start']) . "\n" . substr($md, (int) $parsed['end']);
    if (in_array($attId, coin_md_attachment_ids($public), true)) return true;

    // 只在付费段里出现 → 未解锁不给
    return ! in_array($attId, coin_md_attachment_ids($md), true);
}



/* ------------------------------------------ 发帖 / 回帖时的付费内容区块 */

/**
 * 从 Markdown 里取出第一个付费段。
 *
 * @return array{price:int,text:string} 没有付费段时 price 为 0
 */
function coin_pay_extract(string $md): array
{
    $p = coin_pay_parse($md);
    if (! $p['ok'] || ! $p['has_marker']) return ['price' => 0, 'text' => ''];
    return ['price' => (int) $p['price'], 'text' => (string) $p['text']];
}



/**
 * 保存前的正文加工：把编辑器里的付费区块拼成 [pay=N]…[/pay]。
 *
 * 位置规则：正文里本来就有付费段就「原地替换」，所以编辑帖子时它不会跳到末尾；
 * 原本没有就追加到末尾。价格填 0 或正文清空，等于把付费段删掉。
 *
 * 读的是 $_POST，而不是表单字段的合并结果——这样即使其它入口（接口、后台）
 * 调用 createThread/reply 时没有这两个字段，正文也不会被改动。
 *
 * @param int $forumId 所属版块。后台按版块限制了付费功能时，这里硬拦一道：
 *                     界面上区块已经不显示了，还能提交上来只可能是手搓的请求。
 */
function coin_merge_pay(string $md, int $forumId = 0): string
{
    $hasPrice = array_key_exists('coin_pay_price', $_POST);
    $hasText  = array_key_exists('coin_pay_text', $_POST);
    if (! $hasPrice && ! $hasText) return $md;

    $price = (int) ($_POST['coin_pay_price'] ?? 0);
    $price = $price <= 0 ? 0 : $price;

    $text = trim((string) ($_POST['coin_pay_text'] ?? ''));
    if (mb_strlen($text) > 20000) {
        $text = mb_substr($text, 0, 20000);
    }
    // 正文里自己写出结束标记会把后面公开的内容一起吞进付费区，换成全角抹掉语法
    $text = str_ireplace(['[pay]', '[/pay]', '[pay='], ['［pay］', '［/pay］', '［pay='], $text);

    $block = ($price > 0 && $text !== '') ? "[pay={$price}]\n" . $text . "\n[/pay]" : '';

    // 新版编辑器回填时把 [pay] 收成一行「占位引用」（coin_editor_md），提交回来的是那行文字。
    // 这里按占位行原位置换，位置不漂移，也不会把提示文字当成公开正文留下来。
    $phRe = '/^[ \t]*>[ \t]*〔付费内容占位〕[^\n]*(?:\n+|$)/mu';
    if (preg_match($phRe, $md)) {
        // 先把占位之外可能残留的旧 [pay] 段去掉（必须在插入新块之前，否则会把新块一起清掉）
        $work = preg_replace('/\[pay(?:=\d{1,6})?\][\s\S]*?\[\/pay\]/i', '', $md) ?? $md;
        $donePh = false;
        $phOut = preg_replace_callback($phRe, static function () use (&$donePh, $block): string {
            if ($donePh) return '';
            $donePh = true;
            return $block === '' ? '' : $block . "\n\n";
        }, $work);
        if ($phOut === null) return $md;
        $phOut = preg_replace("/\n{3,}/", "\n\n", $phOut) ?? $phOut;
        return trim($phOut);
    }

    $done = false;
    $out = preg_replace_callback(
        '/\[pay(?:=\d{1,6})?\][\s\S]*?\[\/pay\]/i',
        static function () use (&$done, $block): string {
            if ($done) return '';   // 多余的老段落直接清掉，避免出现两个收费区
            $done = true;
            return $block;          // 首个原地替换，位置不变
        },
        $md
    );

    if ($out === null) return $md;
    if (! $done && $block !== '') {
        $out = rtrim($out) . "\n\n" . $block;
    }
    return $out;
}



/**
 * 编辑器正文里该显示什么：把已存的付费段换成一句提示。
 *
 * 富文本区不认 [pay] 语法，原样回填会让作者看到一堆裸标记，
 * 还和下方的付费区块重复。这里收起来，只留一行说明。
 */
function coin_editor_md(string $md): string
{
    if (! str_contains(strtolower($md), '[pay')) return $md;
    $cur = coin_pay_extract($md);
    if ($cur['price'] <= 0) return $md;

    // 一个字面占位行：新版编辑器（富文本/源码切换）会把它序列化回 Markdown，
    // 保存时 coin_merge_pay 按这个标记把付费段原位置换回去。改文案请同步改合并正则。
    $tip = '> 〔付费内容占位〕付费内容已收起：解锁价 ' . $cur['price'] . ' ' . coin_name()
        . '，正文见下方「付费可见内容」区块（保存时自动归位，勿删本行）。';
    $out = preg_replace('/\[pay(?:=\d{1,6})?\][\s\S]*?\[\/pay\]/i', $tip, $md);
    return $out ?? $md;
}



/** 编辑器下方的付费内容输入块（服务端渲染，不依赖 JS 也能提交） */
function coin_editor_panel(string $md, int $forumId = 0): string
{
    $cfg = coin_cfg();
    $cur = coin_pay_extract($md);
    // 暂停新付费内容或版块退出白名单后，已有付费帖仍显示编辑区，
    // 让作者可以保留、修正或明确移除旧付费段；新帖则不再出现入口。
    if ($cur['price'] <= 0 && (! $cfg['pay_on'] || ! coin_forum_allows('pay', $forumId))) return '';
    $name = Util::e(coin_name());
    $max = max(1, (int) $cfg['price_max']);
    $price = $cur['price'] > 0 ? $cur['price'] : 0;
    $opened = $price > 0;

    $h = '<details class="pay-new"' . ($opened ? ' open' : '') . '>'
        . '<summary><span class="pn-ico">' . Icon::svg('sale', 13) . '</span><b>付费可见内容</b>'
        . '<span class="pn-sub">读者支付' . $name . '后才能看到 · 可选</span></summary>'
        . '<div class="pn-body">'
        . '<div class="pn-row"><label>解锁价格'
        . '<input type="number" name="coin_pay_price" min="0" max="' . $max . '" step="1" value="' . $price . '">'
        . ' ' . $name . '</label>'
        . '<span class="pn-tip">填 0 表示不加付费内容；单帖最高 ' . $max . '</span></div>';

    // 图片 / 附件入口放在正文上方（和编辑器工具栏的位置一致：先看到能做什么，再动笔）。
    // 上传后由 app.js 把 Markdown 插进下面的 textarea，并登记 attachment_ids，
    // 这样附件才会挂到楼层上（否则只有上传者自己能看到，买的人拿到 404）。
    if (Schema::setting('upload.enabled', '1') === '1') {
        $h .= '<div class="pn-up">'
            . '<label class="file-btn"><span>' . Icon::svg('image', 12) . ' 插入图片</span>'
            . '<input type="file" data-pay-upload="image" accept="image/jpeg,image/png,image/gif,image/webp" hidden multiple></label>'
            . '<label class="file-btn"><span>' . Icon::svg('attach', 12) . ' 插入附件</span>'
            . '<input type="file" data-pay-upload="file" hidden multiple></label>'
            . '<span class="pn-tip">站内附件会跟着楼层走：未解锁的人拿不到下载地址，也下载不了。</span>'
            . '</div>';
    }

    $h .= '<textarea name="coin_pay_text" rows="6" maxlength="20000"'
        . ' placeholder="这段内容只有付费后才会显示。支持 Markdown，也可以点上方的按钮插入图片或附件。">'
        . Util::e($cur['text']) . '</textarea>';

    if (Schema::setting('upload.enabled', '1') === '1') {
        $h .= '<div class="pn-atts" data-pay-atts></div>';
    }

    $h .= '<p class="pn-tip">'
        . ($opened
            ? '改完保存即生效；已经买过的读者不受影响。'
            : '这段会显示在正文末尾，正文里不用再重复贴一遍。')
        . '</p>'
        . '</div></details>';
    return $h;
}
