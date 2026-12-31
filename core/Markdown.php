<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 自研 Markdown → HTML 渲染器（无第三方依赖）。
 * 支持：标题、粗体、斜体、删除线、行内代码、代码块、引用、列表、链接、图片、换行。
 * 安全：先转义全部 HTML，再按白名单生成标签；拦截 javascript:/data: 协议；外链 nofollow。
 */
final class Markdown
{
    public const VERSION = 3;

    /**
     * 隐藏段哨兵编号。每次渲染递增，保证同一篇正文里嵌套的 [hide] 也能精确配对：
     * 闸门（App\Hide）靠 <!--HB3-->…<!--HE3--> 定位一段，编号撞了就会切错。
     * 只在「渲染时」有意义，content_html 存的是同一份编号，不影响跨请求。
     */
    private static int $hideSeq = 0;

    /**
     * 把 Markdown 渲染成 HTML。
     *
     * @param bool $inner 隐藏段内部渲染：只做语法解析，末尾的表情/附件尺寸/插件加工
     *                    留到外层统一跑一次（否则同一段正文会被加工两遍、多查一遍库）
     */
    public static function render(string $md, bool $inner = false): string
    {
        // 非法 UTF-8 兜底
        if (! mb_check_encoding($md, 'UTF-8')) {
            $md = mb_convert_encoding($md, 'UTF-8', 'UTF-8');
        }
        $md = str_replace("\r\n", "\n", $md);

        // 先抽出代码块占位，避免块内内容被后续规则处理
        $blocks = [];
        $md = preg_replace_callback('/```([a-zA-Z0-9]*)\n([\s\S]*?)```/i', function ($m) use (&$blocks) {
            $idx = count($blocks);
            $langRaw = strtolower($m[1]);
            $lang = $langRaw ? ' class="lang-' . Util::e($langRaw) . '"' : '';
            $label = $langRaw ? '<span class="code-lang">' . Util::e($langRaw) . '</span>' : '';
            $copy = '<button type="button" class="code-copy" onclick="nuctalkCopyCode(this)">复制</button>';
            $blocks[$idx] = '<div class="code-block">' . $label . $copy . '<pre><code' . $lang . '>' . Util::e($m[2]) . '</code></pre></div>';
            return "\x00BLOCK{$idx}\x00";
        }, $md) ?? $md;

        // 回复可见：[hide]…[/hide]（也接受 [hide=reply]）。
        // 必须在代码块抽取之后：``` 里出现的 [hide] 只是示例文本，不该变成隐藏段。
        // 抽成占位符、等块级循环里单独成块，隐藏段内部的图片/列表/引用才能按正常规则解析
        // （直接在这一步替换成 div 的话，后面的行内规则就碰不到内部内容了）。
        $hides = [];
        $md = preg_replace_callback('/\[hide(?:=[a-z]{1,8})?\]([\s\S]*?)\[\/hide\]/i', function ($m) use (&$hides) {
            $idx = count($hides);
            $hides[$idx] = $m[1];
            return "\n\x00HIDE{$idx}\x00\n";
        }, $md) ?? $md;
        // 剩下的裸标记一律抹掉：嵌套写 [hide]外[hide]内[/hide]尾[/hide] 时，非贪婪配对
        // 会把内层开标记当普通文字，页面上就会出现方括号原文。内容仍在外层隐藏段里，
        // 只是合并成一段 —— 显示干净比支持「多层套娃」更重要。
        $md = preg_replace('/\[\/?hide(?:=[a-z]{1,8})?\]/i', '', $md) ?? $md;

        // 转义所有 HTML（XSS 第一道门）
        $html = Util::e($md);

        // 编辑器会把正文里的 * _ ~ [ ] ` \ 转义成 \x，免得它们被当成 Markdown 语法。
        // 这里先把这些反斜杠转义换成占位符，等所有语法处理完再还原成字面字符，
        // 否则用户打一个 * 或者 [ 就会在页面上看到多余的「\」。
        $escaped = [];
        // 竖线也要占位：表格按 | 切列，用户正文里的字面 | 必须先藏起来，
        // 否则「A | B」会被误当成两列。编辑器序列化时同样会写成 \|。
        $html = preg_replace_callback('/\\\\([\\\\`*_~\[\]|=])/', function ($m) use (&$escaped) {
            $escaped[] = $m[1];
            return "\x02" . (count($escaped) - 1) . "\x02";
        }, $html) ?? $html;

        // 行内代码最先抽走：里面的 [c=red] / ==高亮== / **粗体** 只是示例文字，
        // 不能被后面的语法规则误当成格式处理。占位符到块级拼装完成后再还原。
        $codes = [];
        $html = preg_replace_callback('/`([^`\n]+)`/', function ($m) use (&$codes) {
            $codes[] = '<code>' . $m[1] . '</code>';
            return "\x00CODE" . (count($codes) - 1) . "\x00";
        }, $html) ?? $html;

        // BBCode 兼容子集：[b][i][u][quote][code][url][img]
        // 注意：此时内容已被转义，[url] 值需再校验协议
        $bbMap = [
            '/\[b\]([\s\S]*?)\[\/b\]/i' => '<strong>$1</strong>',
            '/\[i\]([\s\S]*?)\[\/i\]/i' => '<em>$1</em>',
            '/\[u\]([\s\S]*?)\[\/u\]/i' => '<u>$1</u>',
            '/\[s\]([\s\S]*?)\[\/s\]/i' => '<del>$1</del>',
        ];
        $html = preg_replace(array_keys($bbMap), array_values($bbMap), $html) ?? $html;
        $html = preg_replace_callback('/\[code\]([\s\S]*?)\[\/code\]/i', fn($m) => '<code>' . $m[1] . '</code>', $html) ?? $html;

        // 语义色（新版编辑器）：[c=red]文字[/c] → span.tc-red（9 个固定色名，不收任意值）
        // 颜色用固定调色板而不是内联 style，渲染结果跨主题一致、也没有 CSS 注入面。
        $html = preg_replace_callback('/\[c=([a-z]+)\]([\s\S]*?)\[\/c\]/i', function ($m) {
            $key = strtolower($m[1]);
            if (! in_array($key, ['red', 'orange', 'amber', 'green', 'teal', 'blue', 'purple', 'pink', 'gray'], true)) {
                return $m[0];
            }
            return '<span class="tc-' . $key . '">' . $m[2] . '</span>';
        }, $html) ?? $html;
        // 高亮：==文字== → mark.hl（同样不支持嵌套任意 HTML / style）
        $html = preg_replace('/==([^=\n]+?)==/', '<mark class="hl">$1</mark>', $html) ?? $html;

        // 老版颜色与字号：[color=#c0392b]文字[/color]、[size=18]文字[/size]（旧数据继续能渲染）
        // 编辑器工具栏的「文字颜色」「字号」最终就落成这两种标记——Markdown 本身没有
        // 内联样式语法，而直接写 <span style> 会在前面的转义里被当成文本，所以用这套
        // BBCode 子集。颜色只认十六进制（不允许 url()/expression 之类注入），字号夹在 10–48。
        $html = preg_replace_callback('/\[color=(#[0-9a-fA-F]{3,8})\]([\s\S]*?)\[\/color\]/', function ($m) {
            return '<span style="color:' . strtolower($m[1]) . '">' . $m[2] . '</span>';
        }, $html) ?? $html;
        $html = preg_replace_callback('/\[size=(\d{1,2})\]([\s\S]*?)\[\/size\]/', function ($m) {
            $px = max(10, min(48, (int) $m[1]));
            return '<span style="font-size:' . $px . 'px">' . $m[2] . '</span>';
        }, $html) ?? $html;
        // [url]xxx[/url] 与 [url=https://x]文字[/url] 两种形式
        $html = preg_replace_callback('/\[url(?:=([\s\S]*?))?\]([\s\S]*?)\[\/url\]/i', function ($m) {
            $url = trim($m[1] !== '' ? $m[1] : $m[2]);
            $safe = self::safeUrl(html_entity_decode($url, ENT_QUOTES, 'UTF-8'));
            if ($safe === null) return $m[2];
            $ext = preg_match('#^(https?:)?//#i', $safe) ? ' rel="nofollow noopener" target="_blank"' : '';
            return '<a href="' . Util::e($safe) . '"' . $ext . '>' . $m[2] . '</a>';
        }, $html) ?? $html;
        $html = preg_replace_callback('/\[img\]([^\[\]]+)\[\/img\]/i', function ($m) {
            $url = self::safeUrl(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));
            if ($url === null) return $m[1];
            return '<img src="' . Util::e($url) . '" alt="" loading="lazy" referrerpolicy="no-referrer">';
        }, $html) ?? $html;
        /*
         * 结构化引用（「引用」按钮自动生成）：
         *     [quote id=4 tid=5 a=%E5%BC%A0%E4%B8%89]摘要[/quote]
         * 渲染成一张小卡片：引用标记 + 作者（点进原帖）+ 楼层号 + 「查看原帖」+ 摘要。
         * 比原来纯文本的「> 引用 #4」能一眼看清"引的是谁、说了什么、去哪看原文"。
         * 参数都在生成时计算好：作者名 urlencode，摘要去掉标记并限长；
         * 输出一律经 Util::e，$m[4] 取自已转义的内容，不再二次转义。
         *
         * 卡片是块级元素，不能落在 <p> 里（HTML 规范不允许 p 包含 div，浏览器会
         * 自动拆包，页面上会多出一堆空段落），所以先换成占位符，到块级循环里单独成块。
         */
        $quoteBlocks = [];
        $html = preg_replace_callback(
            '/\[quote id=(\d+) tid=(\d+) a=([^\]\s]*)\]([\s\S]*?)\[\/quote\]/i',
            function ($m) use (&$quoteBlocks) {
                $pid = (int) $m[1];
                $tid = (int) $m[2];
                $body = trim($m[4]);
                if ($pid <= 0 || $tid <= 0) {
                    return '<blockquote>' . $body . '</blockquote>';
                }
                $author = trim((string) html_entity_decode(rawurldecode($m[3]), ENT_QUOTES, 'UTF-8'));
                $href = Util::e('index.php?r=thread.view&id=' . $tid . '#post-' . $pid);
                $head = '<span class="q-by">引用</span>';
                if ($author !== '') {
                    $head .= '<a class="q-who" href="' . $href . '">@' . Util::e($author) . '</a>';
                }
                $head .= '<span class="q-floor">#' . $pid . ' 楼</span>'
                    . '<a class="q-jump" href="' . $href . '">查看原帖 →</a>';
                $quoteBlocks[] = '<div class="quote-card"><div class="q-head">' . $head . '</div>'
                    . '<div class="q-body">' . $body . '</div></div>';
                return "\x00QUOTE" . (count($quoteBlocks) - 1) . "\x00";
            },
            $html
        ) ?? $html;
        $html = preg_replace_callback('/\[quote\]([\s\S]*?)\[\/quote\]/i', fn($m) => '<blockquote>' . trim($m[1]) . '</blockquote>', $html) ?? $html;

        // 图片 ![alt](url) —— 必须在链接前处理
        // 注意：此时整段已被 Util::e 转义过，URL 里的 & 已经是 &amp;。
        // 若直接交给 Util::e 再转一次会变成 &amp;amp;，浏览器解析出的查询参数就错了
        // （index.php?r=attachment.download&amp;amp;id=5 → id 丢失 → 404，图片/附件"发布后消失"）。
        // 所以先把实体还原成原文，再统一转义一次。
        //
        // 追加属性语法：![alt](url){align=center width=60}
        //   align 只认 left/center/right，left 是默认值不写；width 是 10–100 的百分比。
        // 老内容没有花括号，渲染结果与以前完全一致。
        $html = preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)\)(?:\{([^{}]*)\})?/', function ($m) {
            $url = self::safeUrl(html_entity_decode($m[2], ENT_QUOTES, 'UTF-8'));
            if ($url === null) return $m[0];
            $align = '';
            $width = 0;
            $raw = trim((string) ($m[3] ?? ''));
            if ($raw !== '') {
                foreach (preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $pair) {
                    if (preg_match('/^align=(left|center|right)$/i', $pair, $a)) {
                        $align = strtolower($a[1]);
                    } elseif (preg_match('/^width=(\d{1,3})%?$/i', $pair, $w)) {
                        $width = max(10, min(100, (int) $w[1]));
                    }
                }
            }
            $attr = '';
            if ($align !== '' && $align !== 'left') {
                $attr .= ' data-align="' . $align . '"';
            }
            if ($width > 0 && $width < 100) {
                $attr .= ' data-width="' . $width . '" style="width:' . $width . '%"';
            }
            // 不认识的参数原样留着，别把用户正文悄悄吃掉
            $keep = ($align === '' && $width === 0 && $raw !== '') ? '{' . $raw . '}' : '';
            return '<img src="' . Util::e($url) . '" alt="' . $m[1] . '" loading="lazy" decoding="async" referrerpolicy="no-referrer"'
                . $attr . '>' . $keep;
        }, $html) ?? $html;

        // 链接 [text](url)
        $html = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', function ($m) {
            $url = self::safeUrl(html_entity_decode($m[2], ENT_QUOTES, 'UTF-8'));
            if ($url === null) return $m[0];
            // 站内附件链接渲染成卡片样式，和编辑器里看到的一致
            $isAttach = str_contains($url, 'attachment.download');
            $external = (bool) preg_match('#^(https?:)?//#i', $url);
            $rel = $external ? ' rel="nofollow noopener" target="_blank"' : '';
            $cls = $isAttach ? ' class="attach-chip"' : '';
            return '<a href="' . Util::e($url) . '"' . $cls . $rel . '>' . $m[1] . '</a>';
        }, $html) ?? $html;

        // 粗体 / 斜体 / 删除线
        // 先处理「跨行」的写法：老版本编辑器把 <i> 里的 <br> 序列化成 \n，
        // 于是存下了「*第一行\n第二行*」。不拆开的话星号会原样留在页面上，
        // 而且 <em> 标签会被后面的分段逻辑截断成非法 HTML。
        // 这里按行拆成多个独立标记（遇到空行即停，不跨段落），既能修好老帖，
        // 也不影响正常内容。
        $splitLines = static function (string $inner, string $open, string $close): string {
            $out = [];
            foreach (explode("\n", $inner) as $l) {
                $out[] = trim($l) === '' ? $l : $open . $l . $close;
            }
            return implode("\n", $out);
        };
        $html = preg_replace_callback('/\*\*([^*]+)\*\*/s', function ($m) use ($splitLines) {
            if (! str_contains($m[1], "\n") || str_contains($m[1], "\n\n")) {
                return $m[0];
            }
            return $splitLines($m[1], '<strong>', '</strong>');
        }, $html) ?? $html;
        $html = preg_replace_callback('/~~([^~]+)~~/s', function ($m) use ($splitLines) {
            if (! str_contains($m[1], "\n") || str_contains($m[1], "\n\n")) {
                return $m[0];
            }
            return $splitLines($m[1], '<del>', '</del>');
        }, $html) ?? $html;
        // 斜体跨行：先换成占位符，避免下面单行的规则再把标记当普通文本
        $html = preg_replace_callback('/(?<!\*)\*([^*]+)\*(?!\*)/s', function ($m) use ($splitLines) {
            if (! str_contains($m[1], "\n") || str_contains($m[1], "\n\n")) {
                return $m[0];
            }
            return $splitLines($m[1], "\x03EM\x03", "\x03/EM\x03");
        }, $html) ?? $html;
        $html = str_replace(["\x03EM\x03", "\x03/EM\x03"], ['<em>', '</em>'], $html);

        // 单行内的粗体 / 斜体 / 删除线
        $html = preg_replace('/\*\*([^*\n]+)\*\*/', '<strong>$1</strong>', $html) ?? $html;
        $html = preg_replace('/(?<!\*)\*([^*\n]+)\*(?!\*)/', '<em>$1</em>', $html) ?? $html;
        $html = preg_replace('/~~([^~\n]+)~~/', '<del>$1</del>', $html) ?? $html;

        /*
         * 表格：编辑器提交的是 GFM 风格的三行以上管道文本：
         *     | 列一 | 列二 |
         *     | --- | --- |
         *     | 甲 | 乙 |
         * 此时单元格里的粗体/链接/图片已经被上面的行内规则处理过，内容都已转义；
         * 整段换成占位符后再进块级循环，避免每行被单独包成 <p>。
         * 只有「首行 + 合法分隔行」才算表格，普通正文里的竖线不会误判。
         */
        $tables = [];
        $tableOut = [];
        $tableBuf = [];
        $flushTable = static function () use (&$tableBuf, &$tableOut, &$tables): void {
            if ($tableBuf === []) return;
            $rendered = (count($tableBuf) >= 2 && self::isTableSeparator($tableBuf[1]))
                ? self::renderTable($tableBuf)
                : null;
            if ($rendered !== null) {
                $idx = count($tables);
                $tables[$idx] = $rendered;
                $tableOut[] = "\x00TABLE{$idx}\x00";
            } else {
                foreach ($tableBuf as $line) {
                    $tableOut[] = $line;
                }
            }
            $tableBuf = [];
        };
        foreach (explode("\n", $html) as $line) {
            if (self::isTableRow($line)) {
                $tableBuf[] = $line;
                continue;
            }
            $flushTable();
            $tableOut[] = $line;
        }
        $flushTable();
        $html = implode("\n", $tableOut);

        // 块级：按行处理
        $lines = explode("\n", $html);
        $out = [];
        $inUl = false;
        $inOl = false;
        $inQuote = false;
        $liIdx = null;   // 最近的 <li> 在 $out 里的下标，用于懒续行
        $pIdx = null;    // 最近的 <p> 下标，用于把连续普通行併成一段
        foreach ($lines as $line) {
            // 代码块占位单独成行
            if (preg_match('/^\x00BLOCK(\d+)\x00$/', $line, $m)) {
                if ($inUl) { $out[] = '</ul>'; $inUl = false; }
                if ($inOl) { $out[] = '</ol>'; $inOl = false; }
                if ($inQuote) { $out[] = '</blockquote>'; $inQuote = false; }
                $out[] = $blocks[(int) $m[1]];
                $pIdx = null;
                continue;
            }
            // 表格占位：自身就是块级元素，和代码块一样独立成块
            if (preg_match('/^\x00TABLE(\d+)\x00$/', $line, $m)) {
                if ($inUl) { $out[] = '</ul>'; $inUl = false; }
                if ($inOl) { $out[] = '</ol>'; $inOl = false; }
                if ($inQuote) { $out[] = '</blockquote>'; $inQuote = false; }
                $out[] = $tables[(int) $m[1]] ?? '';
                $pIdx = null;
                continue;
            }
            // 引用卡片占位：自身就是块级元素，单独成块输出，不能再包 <p>
            if (preg_match('/^\x00QUOTE(\d+)\x00$/', $line, $m)) {
                if ($inUl) { $out[] = '</ul>'; $inUl = false; }
                if ($inOl) { $out[] = '</ol>'; $inOl = false; }
                if ($inQuote) { $out[] = '</blockquote>'; $inQuote = false; }
                $out[] = $quoteBlocks[(int) $m[1]] ?? '';
                $pIdx = null;
                continue;
            }
            // 回复可见占位：内部单独渲染一遍再包一层，自身就是块级元素
            if (preg_match('/^\x00HIDE(\d+)\x00$/', $line, $m)) {
                if ($inUl) { $out[] = '</ul>'; $inUl = false; }
                if ($inOl) { $out[] = '</ol>'; $inOl = false; }
                if ($inQuote) { $out[] = '</blockquote>'; $inQuote = false; }
                $out[] = self::hideBlock((string) ($hides[(int) $m[1]] ?? ''));
                $pIdx = null;
                continue;
            }
            // 标题
            if (preg_match('/^(#{1,6})\s+(.*)$/', $line, $m)) {
                if ($inUl) { $out[] = '</ul>'; $inUl = false; }
                if ($inOl) { $out[] = '</ol>'; $inOl = false; }
                if ($inQuote) { $out[] = '</blockquote>'; $inQuote = false; }
                $liIdx = null;
                $pIdx = null;
                $n = strlen($m[1]);
                $out[] = "<h{$n}>{$m[2]}</h{$n}>";
                continue;
            }
            // 无序列表
            if (preg_match('/^\s*[-*+]\s+(.*)$/', $line, $m)) {
                if ($inOl) { $out[] = '</ol>'; $inOl = false; }
                if (! $inUl) { $out[] = '<ul>'; $inUl = true; }
                $out[] = '<li>' . $m[1] . '</li>';
                $liIdx = count($out) - 1;
                $pIdx = null;
                continue;
            }
            // 有序列表
            if (preg_match('/^\s*\d+\.\s+(.*)$/', $line, $m)) {
                if ($inUl) { $out[] = '</ul>'; $inUl = false; }
                if (! $inOl) { $out[] = '<ol>'; $inOl = true; }
                $out[] = '<li>' . $m[1] . '</li>';
                $liIdx = count($out) - 1;
                $pIdx = null;
                continue;
            }
            // 引用
            if (preg_match('/^&gt;\s?(.*)$/', $line, $m)) {
                if (! $inQuote) { $out[] = '<blockquote>'; $inQuote = true; }
                $out[] = $m[1];
                $pIdx = null;
                continue;
            }
            // 分隔线
            if (preg_match('/^\s*(-{3,}|\*{3,}|_{3,})\s*$/', $line)) {
                $out[] = '<hr>';
                $pIdx = null;
                continue;
            }
            // 空行
            if (trim($line) === '') {
                if ($inUl) { $out[] = '</ul>'; $inUl = false; }
                if ($inOl) { $out[] = '</ol>'; $inOl = false; }
                if ($inQuote) { $out[] = '</blockquote>'; $inQuote = false; }
                $liIdx = null;
                $pIdx = null;
                continue;
            }
            // 列表项的懒续行：紧跟在「- x」后面的普通行仍属于这一项
            // （CommonMark 的 lazy continuation）。不这么处理的话，
            // 「- 第一条\n  接着写」会变成 列表 + 段落，长说明全被切断。
            if (($inUl || $inOl) && $liIdx !== null) {
                $out[$liIdx] = substr($out[$liIdx], 0, -5) . '<br>' . $line . '</li>';
                continue;
            }
            // 普通段落
            if ($inUl) { $out[] = '</ul>'; $inUl = false; }
            if ($inOl) { $out[] = '</ol>'; $inOl = false; }
            if ($inQuote) { $out[] = '</blockquote>'; $inQuote = false; }
            // 连续的普通行是同一段（Markdown 里换行不等于分段，分段靠空行）。
            // 论坛语境下保留换行：段内用 <br>，不然用户敲的回车会全丢。
            if ($pIdx !== null) {
                $out[$pIdx] = substr($out[$pIdx], 0, -4) . '<br>' . $line . '</p>';
                continue;
            }
            $out[] = '<p>' . $line . '</p>';
            $pIdx = count($out) - 1;
        }
        if ($inUl) $out[] = '</ul>';
        if ($inOl) $out[] = '</ol>';
        if ($inQuote) $out[] = '</blockquote>';

        $html = implode("\n", $out);

        // 还原行内代码占位
        if ($codes !== []) {
            $map = [];
            foreach ($codes as $i => $codeHtml) {
                $map["\x00CODE{$i}\x00"] = $codeHtml;
            }
            $html = str_replace(array_keys($map), array_values($map), $html);
        }

        // 还原被转义的字面字符（此时已脱离 Markdown 语法处理，不会再被误判）
        if ($escaped !== []) {
            $html = preg_replace_callback('/\x02(\d+)\x02/', function ($m) use ($escaped) {
                $ch = $escaped[(int) $m[1]] ?? '';
                return $ch === '' ? '' : Util::e($ch);
            }, $html) ?? $html;
        }

        // 内层（隐藏段内部）到此为止：末尾这三步在外层会对整段 HTML 统一跑一次，
        // 包括隐藏段里的图与表情，重复加工只会多查一遍附件表。
        if ($inner) {
            return trim($html);
        }

        // 表情短码替换（跳过 pre/code）
        $html = Emoji::render($html);

        // 站内附件图片补 width/height：浏览器一拿到标签就按比例留好位置，
        // 图片加载完不会把下面的内容顶下去（CLS）。纯属性实现，不依赖 JS 或额外 CSS。
        $html = self::fillAttachmentSizes($html);

        // 插件过滤钩子：允许插件对最终 HTML 做加工（示例插件演示）
        if (\Core\Hook::has('content.render')) {
            $html = \Core\Hook::apply('content.render', $html);
        }

        return trim($html);
    }

    /**
     * 隐藏段：内容按正常规则再渲染一遍，再套一层带哨兵的容器。
     *
     * 为什么不在渲染时直接决定显示与否：content_html 是全站共用的一份缓存，
     * 而「能不能看」取决于查看者。渲染层只负责标出「这是隐藏段」，
     * 由 App\Hide 在输出前按身份替换 —— 这样隐藏正文根本不会出现在无权限者的响应里，
     * 也不会因为某个页面忘了判断而漏出去（闸门只有一处）。
     */
    private static function hideBlock(string $md): string
    {
        $seq = ++self::$hideSeq;
        return '<div class="md-hide" data-hide="reply"><!--HB' . $seq . '-->'
            . self::render($md, true)
            . '<!--HE' . $seq . '--></div>';
    }

    /**
     * 给正文里引用站内附件的 <img> 补上宽高。
     *
     * 一帖里的图先批量查一次（不是每张图一次），避免 N+1。
     * 优先用展示版尺寸——因前台默认发的就是展示版，用原图尺寸会让占位比例和实际图不符。
     * 查不到（临时附件、非图片、表格还没建）就原样返回，不影响渲染。
     */
    private static function fillAttachmentSizes(string $html): string
    {
        if (! str_contains($html, 'attachment.download')) {
            return $html;
        }
        if (! preg_match_all('/attachment\.download(?:&amp;|&)id=(\d{1,9})/', $html, $m)) {
            return $html;
        }
        $ids = [];
        foreach ($m[1] as $v) {
            $id = (int) $v;
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
        if ($ids === []) {
            return $html;
        }
        // 限制一次 IN 的规模：正常帖子远达不到，超长帖子也不至于把 SQL 撑爆
        $ids = array_slice(array_keys($ids), 0, 80);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        try {
            $rows = DB::all(
                "SELECT id, mime, width, height, opt_width, opt_height FROM attachments WHERE id IN ($ph)",
                $ids
            );
        } catch (\Throwable $e) {
            return $html;
        }
        $size = [];
        foreach ($rows as $r) {
            if (! str_starts_with((string) ($r['mime'] ?? ''), 'image/')) {
                continue;
            }
            $w = (int) ($r['opt_width'] ?? 0) ?: (int) ($r['width'] ?? 0);
            $h = (int) ($r['opt_height'] ?? 0) ?: (int) ($r['height'] ?? 0);
            if ($w > 0 && $h > 0) {
                $size[(int) $r['id']] = [$w, $h];
            }
        }
        if ($size === []) {
            return $html;
        }

        return preg_replace_callback('/<img\b[^>]*>/i', function ($m) use ($size) {
            $tag = $m[0];
            if (! preg_match('/attachment\.download(?:&amp;|&)id=(\d{1,9})/', $tag, $im)) {
                return $tag;
            }
            $hit = $size[(int) $im[1]] ?? null;
            if ($hit === null) {
                return $tag;
            }
            // 用户已经用 {width=60} 指定过宽度就不插手，尊重正文的排版意图
            if (preg_match('/\bwidth\s*=/i', $tag)) {
                return $tag;
            }
            $closing = '>';
            $body = $tag;
            if (str_ends_with($body, '/>')) {
                $closing = ' />';
                $body = substr($body, 0, -2);
            } else {
                $body = substr($body, 0, -1);
            }
            return $body . ' width="' . $hit[0] . '" height="' . $hit[1] . '"' . $closing;
        }, $html) ?? $html;
    }

    /** 表格行必须以竖线收头，避免把正文里的「A | B」误判成表格 */
    private static function isTableRow(string $line): bool
    {
        $line = trim($line);
        return strlen($line) >= 2 && $line[0] === '|' && substr($line, -1) === '|';
    }

    /** @return list<string> 已 Trim 的单元格；传入的正文内容此时已整体转义 */
    private static function tableCells(string $line): array
    {
        $line = trim($line);
        if (! self::isTableRow($line)) {
            return [];
        }
        // 只剥空白字符，不能裸用 trim()：它还会剥掉单元格首尾的 "\0"，
        // 而行内代码占位符正是 "\0CODE{n}\0"，被剥掉后代码块就还原不回 <code> 了
        return array_map(
            static fn (string $c): string => trim($c, " \t\n\r\x0B"),
            explode('|', substr($line, 1, -1))
        );
    }

    /** 分隔行：--- / :--- / ---: / :---: 都认，其余内容不构成表格 */
    private static function isTableSeparator(string $line): bool
    {
        if (! self::isTableRow($line)) {
            return false;
        }
        $cells = self::tableCells($line);
        if ($cells === []) {
            return false;
        }
        foreach ($cells as $cell) {
            if (! preg_match('/^:?-{3,}:?$/', $cell)) {
                return false;
            }
        }
        return true;
    }

    /**
     * 把连续的管道行渲染成表格 HTML。
     *
     * 安全性：单元格内容来自已经过 Util::e 与白名单语法处理的 $html，
     * 这里只做切分和拼接，不再引入新的原始输入；字面竖线已变成 \x02N\x02 占位符，
     * 不会被 explode 切开，最后统一还原。
     *
     * @param list<string> $lines
     */
    private static function renderTable(array $lines): ?string
    {
        $head = self::tableCells($lines[0]);
        $sep = self::tableCells($lines[1]);
        $width = count($head);
        if ($width === 0 || count($sep) !== $width) {
            return null;
        }
        $aligns = [];
        foreach ($sep as $cell) {
            $m = [];
            if (! preg_match('/^(:)?-{3,}(:)?$/', $cell, $m)) {
                return null;
            }
            $left = isset($m[1]) && $m[1] !== '';
            $right = isset($m[2]) && $m[2] !== '';
            $aligns[] = $left && $right ? 'center' : ($right ? 'right' : ($left ? 'left' : ''));
        }
        $attr = static function (string $a): string {
            return $a === '' ? '' : ' style="text-align:' . $a . '"';
        };
        $h = '<div class="md-table-wrap"><table><thead><tr>';
        foreach ($head as $i => $cell) {
            $h .= '<th' . $attr($aligns[$i] ?? '') . '>' . $cell . '</th>';
        }
        $h .= '</tr></thead><tbody>';
        $count = count($lines);
        for ($i = 2; $i < $count; $i++) {
            $cells = self::tableCells($lines[$i]);
            $cells = array_slice($cells, 0, $width);
            while (count($cells) < $width) {
                $cells[] = '';
            }
            $h .= '<tr>';
            foreach ($cells as $j => $cell) {
                $h .= '<td' . $attr($aligns[$j] ?? '') . '>' . $cell . '</td>';
            }
            $h .= '</tr>';
        }
        return $h . '</tbody></table></div>';
    }

    /**
     * 链接/图片地址白名单。
     *
     * 只允许 http / https / mailto / tel 与站内相对路径；其他协议（javascript:、data:、
     * vbscript:、file: …）一律丢弃。判定前先去掉所有 C0 控制字符与空白：
     * 浏览器解析 URL 时会忽略制表符/换行，`java\tscript:alert(1)` 仍会当成 javascript:
     * 执行——只做前缀黑名单（旧实现）会被这一个字符绕过，形成存储型 XSS。
     */
    private static function safeUrl(string $url): ?string
    {
        // 控制字符（含 \t \n \r）与首尾空白都去掉；合法 URL 里这些字符本来就必须编码
        $url = preg_replace('/[\x00-\x20\x7F]+/', '', trim($url)) ?? '';
        if ($url === '') {
            return null;
        }
        // 绝对 URL：只认白名单协议
        if (preg_match('#^([a-z][a-z0-9+.\-]*):#i', $url, $m)) {
            $scheme = strtolower($m[1]);
            if (! in_array($scheme, ['http', 'https', 'mailto', 'tel'], true)) {
                return null;
            }
            return $url;
        }
        // 协议相对地址（//host/path）：补成 https，避免在 http 页面里混用
        if (str_starts_with($url, '//')) {
            return 'https:' . $url;
        }
        // 站内相对路径：允许 / ? # 开头或普通文件名；冒号已经被上面的分支处理
        return $url;
    }
}
