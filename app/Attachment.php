<?php

declare(strict_types=1);

namespace App;

if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\DB;
use Core\Schema;
use Core\Util;

/**
 * 附件：存储于 webroot 之外（data/uploads），文件名无扩展名，MIME 取自数据库，下载经鉴权。
 *
 * 允许的类型与单个文件大小上限来自后台「站点设置 → 附件上传」，
 * 站长可以按主机情况调整，不用改代码。判定顺序：
 *   1. 扩展名是否在允许列表里
 *   2. 真实 MIME 是否与扩展名匹配（图片必须能通过 getimagesize，防止改后缀的木马）
 *   3. 体积是否超限
 */
final class Attachment
{
    use \App\Traits\AttachmentImageTrait;
    use \App\Traits\AttachmentRemoteTrait;
    use \App\Traits\AttachmentServeTrait;

    /**
     * 扩展名 => [规范 MIME, 允许的 finfo 结果...]
     * 办公文档在 finfo 里经常被识别成 zip 或 octet-stream，所以给多个可选值。
     */
    private const MAP = [
        'jpg' => ['image/jpeg', ['image/jpeg']],
        'jpeg' => ['image/jpeg', ['image/jpeg']],
        'png' => ['image/png', ['image/png']],
        'gif' => ['image/gif', ['image/gif']],
        'webp' => ['image/webp', ['image/webp']],
        'pdf' => ['application/pdf', ['application/pdf']],
        'zip' => ['application/zip', ['application/zip', 'application/x-zip-compressed', 'application/octet-stream']],
        'rar' => ['application/vnd.rar', ['application/vnd.rar', 'application/x-rar-compressed', 'application/octet-stream']],
        '7z' => ['application/x-7z-compressed', ['application/x-7z-compressed', 'application/octet-stream']],
        'txt' => ['text/plain', ['text/plain']],
        'md' => ['text/markdown', ['text/plain', 'text/markdown', 'text/x-markdown']],
        'csv' => ['text/csv', ['text/csv', 'text/plain']],
        'doc' => ['application/msword', ['application/msword', 'application/CDFV2', 'application/octet-stream']],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                   ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream']],
        'xls' => ['application/vnd.ms-excel', ['application/vnd.ms-excel', 'application/CDFV2', 'application/octet-stream']],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                   ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream']],
        'ppt' => ['application/vnd.ms-powerpoint', ['application/vnd.ms-powerpoint', 'application/CDFV2', 'application/octet-stream']],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation',
                   ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream']],
    ];

    /** 后台允许的扩展名（留空时的兜底） */
    public const DEFAULT_TYPES = 'jpg,jpeg,png,gif,webp,pdf,zip,txt,md,doc,docx,xls,xlsx,ppt,pptx';

    /**
     * 展示版（opt_*）：原图不动，另存一份「长边压到上限、重编码」的小图供前台回放。
     *
     * 取舍说明（都是踩过坑才这么定的）：
     *  - 原图一律保留。任何环节出问题，后台关掉开关 + 清一次展示版就回到老行为。
     *  - GIF 跳过：GD 解码只取第一帧，动图会变成静图，比不压缩更糟。
     *  - PNG 输出 PNG：转 WebP 在调色板图上偶发黑边（透明变黑），宁可体积大一点也不出显性事故。
     *  - 处理失败一律返回 null 静默降级 —— 压缩是优化，不能变成「上传失败」的新原因。
     */
    private const OPT_EDGE_DEFAULT = 1920;

    private const OPT_QUALITY_DEFAULT = 82;

    /** 低于这个体积、且长边也没超的图不再压（已经够小，重编码只是白烧 CPU 还掉画质） */
    private const OPT_SKIP_BYTES = 409600;

    /** 外链抓取的 UA：部分图床会拦截非浏览器 UA（参考常见桌面 Chrome） */
    private const FETCH_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';

}
