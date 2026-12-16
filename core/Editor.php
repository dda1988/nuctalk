<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 编辑器组件：所见即所得（contenteditable）+ 隐藏的 Markdown 文本域。
 *
 * 设计要点：
 *  - 用户在富文本区看到的就是最终排版；提交时由 app.js 把 DOM 还原成 Markdown 写进
 *    隐藏 textarea（name=content），服务端仍然只认 Markdown，XSS 过滤链路不变。
 *  - 初始内容用服务端 Markdown 渲染出的 HTML 回填，因此「编辑已有帖子」也是所见即所得。
 *  - 图片/附件按钮走真实上传（attachment.upload），插入正文并登记 attachment_ids。
 *  - 允许的类型与体积上限来自后台「站点设置 → 附件上传」，前端只做提示，最终以服务端为准。
 */
final class Editor
{
    /**
     * @param array{
     *   name?:string,id?:string,value?:string,html?:string,placeholder?:string,
     *   title?:string|null,title_name?:string,title_value?:string,title_placeholder?:string,
     *   min_height?:int,required?:bool,emoji?:bool,attach?:bool,image?:bool,
     *   forum_id?:int
     * } $o
     *
     * forum_id 只用于给插件判断「当前版块允许什么」——例如货币插件要按版块决定
     * 是否显示付费内容区块。核心自身不用它。
     */
    public static function render(array $o = []): string
    {
        $name = $o['name'] ?? 'content';
        $id = $o['id'] ?? 'content-area';
        $forumId = (int) ($o['forum_id'] ?? 0);
        $rawValue = (string) ($o['value'] ?? '');
        // 插件扩展点：调整「编辑器里看到的 Markdown」。货币插件用它把已存的
        // [pay=N]…[/pay] 段收成一行提示，免得作者在富文本区看到裸标记。
        $value = (string) Hook::apply('editor.value', $rawValue, $o + ['name' => $name, 'forum_id' => $forumId]);
        $ph = $o['placeholder'] ?? '写点什么…';
        $minH = (int) ($o['min_height'] ?? 230);
        $required = (bool) ($o['required'] ?? true);
        $emoji = (bool) ($o['emoji'] ?? true);
        $uploadOn = Schema::setting('upload.enabled', '1') === '1';
        $attach = (bool) ($o['attach'] ?? true) && $uploadOn;
        $image = (bool) ($o['image'] ?? true) && $uploadOn;
        // 外链图片不经过本站上传，站点关掉附件上传时也该能用（只要调用方没把 image 关掉）
        $imageUrl = (bool) ($o['image'] ?? true);
        $title = $o['title'] ?? null;
        $maxMb = max(1, (int) (Schema::setting('upload.max_mb', '8') ?: 8));

        // 回填：优先用调用方给好的 HTML，否则现场渲染 Markdown
        $html = (string) ($o['html'] ?? '');
        if ($html === '' && $value !== '') {
            $html = Markdown::render($value);
        }
        // 正文里的「复制」按钮在编辑器里没有意义，去掉，避免误点
        $html = preg_replace('/<button[^>]*class="code-copy"[^>]*>.*?<\/button>/iu', '', $html) ?? $html;
        // 回复可见段：编辑器里不认哨兵注释，换成 data-md-hide 便于 JS 序列化回 [hide]…
        // 哨兵是给输出闸门定位用的，编辑器全程在服务端可信环境里，留着只会变成注释节点。
        $html = preg_replace('/<div class="md-hide"[^>]*><!--HB\d+-->/u', '<div class="md-hide" data-md-hide="1">', $html) ?? $html;
        $html = preg_replace('/<!--HE\d+-->/u', '', $html) ?? $html;

        $h = '<div class="editor" data-editor data-preview-url="index.php?r=post.preview" data-max-mb="' . $maxMb . '">';

        if ($title !== null) {
            $h .= '<input class="editor-title" type="text" name="' . Util::e($o['title_name'] ?? 'title') . '"'
                . ' maxlength="120" placeholder="' . Util::e($o['title_placeholder'] ?? '标题：一句话说清你要讨论什么') . '"'
                . ' value="' . Util::e($o['title_value'] ?? '') . '"'
                . ($required ? ' required' : '') . '>';
        }

        $h .= '<div class="editor-wrap"><div class="toolbar" role="toolbar" aria-label="格式工具">'
            . self::btn('undo', Icon::svg('undo', 14), '撤销 (Ctrl+Z)')
            . self::btn('redo', Icon::svg('redo', 14), '重做 (Ctrl+Y)')
            . '<span class="tdiv"></span>'
            . self::btn('bold', Icon::svg('bold', 14), '粗体 (Ctrl+B)')
            . self::btn('italic', Icon::svg('italic', 14), '斜体 (Ctrl+I)')
            . self::btn('strike', Icon::svg('strike', 14), '删除线')
            . '<span class="tdiv"></span>'
            . self::btn('h2', '<b class="tb-h">H</b>', '小标题')
            . self::btn('quote', Icon::svg('quote', 14), '引用')
            . self::btn('code', Icon::svg('code', 14), '代码块')
            . self::btn('hide', Icon::svg('lock', 14) . '<span class="tb-txt">回复可见</span>', '把选中内容设为回复可见')
            . '<span class="tdiv"></span>'
            . self::btn('ul', Icon::svg('list', 14), '无序列表')
            . self::btn('ol', Icon::svg('listol', 14), '有序列表')
            // 表格：点按钮弹出 6×6 选格，首行固定为表头
            . '<span class="tool-table" data-tablewrap>'
            . self::btn('table', Icon::svg('table', 14), '插入表格')
            . '<div class="table-pop" data-tablepop role="dialog" aria-label="选择表格尺寸">'
            . '<div class="tp-grid" data-tablegrid>'
            . implode('', array_map(function ($r) {
                $cells = '';
                for ($c = 1; $c <= 6; $c++) {
                    $cells .= '<button type="button" data-r="' . $r . '" data-c="' . $c . '"'
                        . ' title="' . $r . ' 行 ' . $c . ' 列" aria-label="' . $r . ' 行 ' . $c . ' 列"></button>';
                }
                return '<div class="tp-row">' . $cells . '</div>';
            }, [1, 2, 3, 4, 5, 6]))
            . '</div><div class="tp-label" data-tablelabel>2 行 × 2 列</div></div>'
            . '</span>'
            . '<span class="tdiv"></span>'
            // 文字颜色：调色板 + 取色器，选中文字后点一下即可
            . '<span class="tool-color" data-colorwrap>'
            . self::btn('color', '<b class="tb-color" data-colorswatch>A</b>', '文字颜色')
            . '<div class="color-pop" data-colorpop>'
            . implode('', array_map(
                fn ($c) => '<button type="button" class="color-dot" data-color="' . $c . '" style="background:' . $c . '" title="' . $c . '"></button>',
                ['#2E3A59', '#C0392B', '#D97706', '#1F7A4D', '#1F4E79', '#6B4FA8', '#B03A6B', '#6B7280']
            ))
            . '<label class="color-custom" title="自定义颜色"><input type="color" data-colorcustom value="#2E3A59"><span>自定义</span></label>'
            . '<button type="button" class="color-dot color-none" data-color="" title="取消颜色">×</button>'
            . '</div>'
            . '</span>'
            // 字号：execCommand 只认 1~7 档，这里映射成实际像素，序列化成 [size=16]
            . '<select class="tool-size" data-size title="字号" aria-label="字号">'
            . '<option value="">字号</option>'
            . '<option value="13">小</option>'
            . '<option value="16">正常</option>'
            . '<option value="19">大</option>'
            . '<option value="24">特大</option>'
            . '<option value="32">标题</option>'
            . '</select>'
            . '<span class="tdiv"></span>'
            . self::btn('link', Icon::svg('link', 14), '插入链接')
            // 图片 / 附件 / 外链图片的上传入口统一收在下方 .editor-uprow，工具栏不再重复放图标
            . '<span class="tdiv"></span>'
            . self::btn('clear', Icon::svg('eraser', 14), '清除格式')
            . self::btn('emoji', '&#9786;', '插入表情')
            . '<span class="tool-spacer"><span data-count>0</span> 字</span>'
            . '</div>';

        if ($emoji) {
            $h .= '<div class="emoji-pop" data-emoji>';
            foreach (Emoji::MAP as $code => [$char, $label]) {
                $h .= '<button type="button" data-code="' . Util::e($code) . '" title="' . Util::e($label) . '">' . $char . '</button>';
            }
            $h .= '</div>';
        }

        $h .= '<div class="url-pop" data-urlpop>'
            . '<input type="url" data-urlinput placeholder="https://" aria-label="链接地址">'
            . '<button type="button" class="btn btn-sm btn-primary" data-urlok>确定</button>'
            . '</div>';

        // 外链图片弹层：只填图片地址，插进正文的是 Markdown 图片 ![](url)
        if ($imageUrl) {
            $h .= '<div class="imgurl-pop" data-imgurlpop>'
                . '<div class="imgurl-row">'
                . '<input type="url" data-imgurlinput placeholder="https://example.com/pic.jpg" aria-label="外链图片地址" autocomplete="off">'
                . '<button type="button" class="btn btn-sm btn-primary" data-imgurlok>插入</button>'
                . '<button type="button" class="btn btn-sm" data-imgurlcancel>取消</button>'
                . '</div>'
                . '<p class="imgurl-tip">粘贴以 http(s):// 开头的图片地址，点「插入」或按回车；点空白处、按 Esc 或「取消」收起。插入后点图片可调对齐和宽度。</p>'
                . '</div>';
        }

        // 富文本区：看到的即最终效果
        $h .= '<div class="editor-rich" contenteditable="true" data-rich role="textbox" aria-multiline="true"'
            . ' data-ph="' . Util::e($ph) . '"'
            . ' style="min-height:' . $minH . 'px">' . $html . '</div>';

        // 提交用的隐藏字段：提交时由 JS 从富文本还原成 Markdown
        $h .= '<textarea class="editor-src" id="' . Util::e($id) . '" name="' . Util::e($name) . '" data-src hidden>'
            . Util::e($value) . '</textarea>';

        // 允许上传的扩展名从后台设置推导，前端只用于文件选择框过滤
        $acceptImg = 'image/jpeg,image/png,image/gif,image/webp';
        $h .= '<div class="editor-attach" data-attach-list></div><div data-attach-ids></div>';

        // 上传入口只此一处：<label> 包住 file 控件，不依赖 JS，点了必定弹选择框
        // （外链图片同为这里的按钮，打开弹层填地址）。工具栏不再重复放图片 / 附件图标。
        if ($image || $attach || $imageUrl) {
            $h .= '<div class="editor-uprow">';
            if ($image) {
                $h .= '<label class="file-btn"><span>' . Icon::svg('image', 14) . ' 上传图片</span>'
                    . '<input type="file" data-image-file accept="' . $acceptImg . '" hidden multiple></label>';
            }
            if ($imageUrl) {
                $h .= '<button type="button" class="file-btn imgurl-btn" data-imgurl-open><span>'
                    . Icon::svg('imageurl', 14) . ' 外链图片</span></button>';
            }
            if ($attach) {
                $h .= '<label class="file-btn"><span>' . Icon::svg('attach', 14) . ' 上传附件</span>'
                    . '<input type="file" data-attach-file hidden multiple accept="' . Util::e(self::accept()) . '"></label>';
            }
            $h .= '<span class="faint small">也可以把截图粘贴进来或把文件拖到编辑区；外链图片不占本站空间</span>';
            $h .= '</div>';
        }
        $h .= '</div>';

        $h .= '<div class="editor-foot">'
            . '<div class="editor-tip"><span class="faint">'
            . ($uploadOn
                ? '支持直接粘贴截图、拖入图片或文件 · 单个文件最大 ' . $maxMb . ' MB'
                    . ($imageUrl ? ' · 支持外链图片' : '')
                : ($imageUrl ? '本站已关闭附件上传 · 仍可插入外链图片' : '本站已关闭附件上传'))
            . '</span>'
            . '<kbd>Ctrl+B</kbd><kbd>Ctrl+I</kbd><kbd>Ctrl+Enter 提交</kbd>'
            . '</div>'
            . '<div class="faint">所见即所得 · 点图片/表格可调整</div>'
            . '</div>';

        // 插件扩展点：编辑器整体下方（底栏之后）。插件可以在这里放「付费内容」
        // 这类附加输入块，随表单一起提交 —— 位置与「标签」「投票」同级，不挤正文。
        $h .= Hook::apply('editor.after', '', ['name' => $name, 'md' => $rawValue, 'forum_id' => $forumId]);

        return $h . '</div>';
    }

    /** 后台允许的扩展名 → input[accept] 需要的写法 */
    private static function accept(): string
    {
        $types = array_filter(array_map('trim', explode(',', Schema::setting('upload.types', ''))));
        $map = [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
            'webp' => 'image/webp', 'pdf' => 'application/pdf', 'zip' => 'application/zip',
            'txt' => 'text/plain', 'md' => 'text/markdown', 'csv' => 'text/csv',
        ];
        $out = [];
        foreach ($types as $ext) {
            $ext = strtolower($ext);
            $out[] = $map[$ext] ?? ('.' . $ext);
        }
        return implode(',', $out);
    }

    private static function btn(string $act, string $inner, string $title): string
    {
        return '<button type="button" class="tool" data-act="' . $act . '" title="' . Util::e($title) . '"'
            . ' aria-label="' . Util::e($title) . '">' . $inner . '</button>';
    }
}
