<?php
/**
 * 视频嵌入 —— B 站链接解析与播放器地址构造。
 *
 * 只认白名单形态：bilibili.com/video/BV… 或 av…、b23.tv 短链。
 * 不反射用户给的任意 URL 到 iframe，播放器域名固定为 player.bilibili.com。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/** 清理粘贴的链接文本（去空白、引号、尖括号与结尾标点） */
function ve_clean_url(string $raw): string
{
    $raw = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $raw = trim($raw);
    $raw = trim($raw, "<>\"'“”‘’「」【】()（） ");
    $raw = preg_replace('/[.,;:!?，。；：！？、）】》」』]+$/u', '', $raw) ?? $raw;
    $raw = trim($raw);
    // 允许用户省略协议：www.bilibili.com/video/… 或 b23.tv/…
    if ($raw !== '' && ! preg_match('#^[a-z][a-z0-9+.-]*://#i', $raw)
        && preg_match('#^(?:(?:www|m)\.)?(?:bilibili\.com|b23\.tv)/#i', $raw)) {
        $raw = 'https://' . $raw;
    }
    return $raw;
}

/**
 * 解析一条链接。
 *
 * @return array{kind:string,code:string,bvid:string,aid:int,page:int,t:int}|null
 *   kind=video 直接可播放；kind=short 是 b23.tv 短链，需要再解析一次；不认识返回 null
 */
function ve_parse_url(string $raw): ?array
{
    $url = ve_clean_url($raw);
    if ($url === '' || strlen($url) > 500) return null;
    $u = @parse_url($url);
    if (! is_array($u) || empty($u['host'])) return null;
    $scheme = strtolower((string) ($u['scheme'] ?? ''));
    if (! in_array($scheme, ['http', 'https'], true)) return null;

    $host = strtolower((string) $u['host']);
    $host = preg_replace('/\.$/', '', $host) ?? $host;
    $path = (string) ($u['path'] ?? '');

    if ($host === 'b23.tv' || $host === 'www.b23.tv') {
        if (! preg_match('~^/([0-9A-Za-z]{4,24})/?$~', $path, $m)) return null;
        $code = $m[1];
        if (preg_match('/^BV[0-9A-Za-z]{10}$/', $code)) {
            return ['kind' => 'video', 'code' => '', 'bvid' => 'BV' . substr($code, 2), 'aid' => 0, 'page' => 1, 't' => 0];
        }
        return ['kind' => 'short', 'code' => $code, 'bvid' => '', 'aid' => 0, 'page' => 1, 't' => 0];
    }

    if (! in_array($host, ['bilibili.com', 'www.bilibili.com', 'm.bilibili.com'], true)) return null;
    if (! preg_match('~^/video/(BV[0-9A-Za-z]{10}|av\d{1,12})(?:/|$)~i', $path, $m)) return null;

    $bvid = '';
    $aid = 0;
    $id = $m[1];
    if (stripos($id, 'BV') === 0) {
        // BV 号大小写敏感，只把前缀统一成大写
        $bvid = 'BV' . substr($id, 2);
    } else {
        $aid = (int) substr(strtolower($id), 2);
        if ($aid <= 0) return null;
    }

    parse_str((string) ($u['query'] ?? ''), $q);
    $page = 1;
    if (isset($q['p']) && is_scalar($q['p'])) {
        $page = max(1, min(100, (int) $q['p']));
    }
    $t = 0;
    if (isset($q['t']) && is_scalar($q['t'])) {
        $t = ve_time_sec((string) $q['t']);
    }

    return ['kind' => 'video', 'code' => '', 'bvid' => $bvid, 'aid' => $aid, 'page' => $page, 't' => $t];
}

/** 时间点：支持 90、12.5 这样的秒数，也支持 1h2m3s */
function ve_time_sec(string $raw): int
{
    $raw = strtolower(trim($raw));
    if ($raw === '') return 0;
    if (preg_match('/^\d+(?:\.\d+)?$/', $raw)) {
        return max(0, min(86400, (int) floor((float) $raw)));
    }
    if (preg_match('/^(?:(\d{1,2})h)?(?:(\d{1,3})m)?(?:(\d{1,3})s)?$/', $raw, $m)) {
        $sec = ((int) ($m[1] ?? 0)) * 3600 + ((int) ($m[2] ?? 0)) * 60 + (int) ($m[3] ?? 0);
        return max(0, min(86400, $sec));
    }
    return 0;
}

/** 规范观看地址（用于卡片跳转 / 去 B 站看） */
function ve_watch_url(array $v): string
{
    if (! empty($v['bvid'])) {
        $u = 'https://www.bilibili.com/video/' . rawurlencode((string) $v['bvid']);
    } else {
        $u = 'https://www.bilibili.com/video/av' . (int) ($v['aid'] ?? 0);
    }
    $page = (int) ($v['page'] ?? 1);
    if ($page > 1) $u .= '?p=' . $page;
    return $u;
}

/** 官方播放器地址：域名固定 player.bilibili.com，只拼接校验过的参数 */
function ve_embed_url(array $v, array $cfg): string
{
    $q = ['isOutside' => 'true'];
    if (! empty($v['bvid'])) $q['bvid'] = (string) $v['bvid'];
    if (! empty($v['aid'])) $q['aid'] = (string) (int) $v['aid'];
    if (! empty($v['cid'])) $q['cid'] = (string) (int) $v['cid'];
    $q['p'] = (string) max(1, (int) ($v['page'] ?? 1));
    $q['high_quality'] = '1';
    $q['danmaku'] = ! empty($cfg['danmaku']) ? '1' : '0';
    $q['autoplay'] = '0';
    if (! empty($v['t'])) $q['t'] = (string) (int) $v['t'];
    return 'https://player.bilibili.com/player.html?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
}

/** 秒 → 03:25 / 1:02:03 */
function ve_fmt_duration(int $sec): string
{
    $sec = max(0, $sec);
    $h = intdiv($sec, 3600);
    $m = intdiv($sec % 3600, 60);
    $s = $sec % 60;
    return $h > 0
        ? sprintf('%d:%02d:%02d', $h, $m, $s)
        : sprintf('%02d:%02d', $m, $s);
}
