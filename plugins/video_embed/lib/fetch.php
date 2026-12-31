<?php
/**
 * 视频嵌入 —— 服务端远程请求与缓存（只连白名单域名）。
 *
 * 只用得到四处外网：api.bilibili.com（标题/时长/封面地址）、*.hdslb.com（封面图）、
 * b23.tv（短链跳转）。全部带短超时与缓存；失败一律降级，不阻塞发帖或报错页。
 */
declare(strict_types=1);


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

const VE_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
const VE_META_TTL = 604800;       // 元数据成功缓存 7 天
const VE_META_FAIL_TTL = 21600;   // 失败缓存 6 小时，避免每次打开页面都去等超时
const VE_SHORT_TTL = 2592000;     // 短链解析结果 30 天
const VE_SHORT_FAIL_TTL = 3600;

/**
 * 最小 HTTP GET：不自动跟随跳转、限制响应体积。
 *
 * @return array{ok:bool,status:int,headers:array<string,string>,body:string,error:string}
 */
function ve_http_get(string $url, int $maxBytes = 524288, int $timeout = 4, array $extraHeaders = []): array
{
    $out = ['ok' => false, 'status' => 0, 'headers' => [], 'body' => '', 'error' => ''];
    $headers = array_merge([
        'Accept: */*',
        'Accept-Language: zh-CN,zh;q=0.9',
        'Accept-Encoding: identity',
    ], $extraHeaders);

    if (function_exists('curl_init')) {
        $body = '';
        $tooBig = false;
        $hdrs = [];
        $status = 0;
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => max(1, $timeout),
            CURLOPT_USERAGENT => VE_UA,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$hdrs, &$status): int {
                $len = strlen($line);
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                    $status = (int) $m[1];
                    $hdrs = [];
                } elseif (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $hdrs[strtolower(trim($k))] = trim($v);
                }
                return $len;
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, $maxBytes, &$tooBig): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $tooBig = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($ok === false) {
            $out['error'] = $err !== '' ? $err : 'network error';
            return $out;
        }
        $out['ok'] = true;
        $out['status'] = (int) $status;
        $out['headers'] = $hdrs;
        $out['body'] = $tooBig ? '' : $body;
        return $out;
    }

    // 无 cURL 时用流式请求兜底（同样校验证书、不跟随跳转）
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => "User-Agent: " . VE_UA . "\r\n" . implode("\r\n", $headers) . "\r\nConnection: close\r\n",
            'timeout' => max(1, $timeout),
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 1,
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $fp = @fopen($url, 'rb', false, $ctx);
    if (! $fp) {
        $out['error'] = 'network error';
        return $out;
    }
    $meta = stream_get_meta_data($fp);
    $rawHeaders = (array) ($meta['wrapper_data'] ?? []);
    $status = 0;
    $hdrs = [];
    foreach ($rawHeaders as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $line, $m)) {
            $status = (int) $m[1];
            $hdrs = [];
        } elseif (str_contains((string) $line, ':')) {
            [$k, $v] = explode(':', (string) $line, 2);
            $hdrs[strtolower(trim($k))] = trim($v);
        }
    }
    $body = '';
    while (! feof($fp) && strlen($body) <= $maxBytes) {
        $chunk = fread($fp, 8192);
        if ($chunk === false || $chunk === '') break;
        $body .= $chunk;
    }
    fclose($fp);
    $out['ok'] = true;
    $out['status'] = $status;
    $out['headers'] = $hdrs;
    $out['body'] = strlen($body) > $maxBytes ? '' : $body;
    return $out;
}

/**
 * 解析 b23.tv 短链（结果缓存 30 天；最多跟两跳，且只允许跳到 bilibili.com）。
 *
 * @return array|null 解析成功返回可播放的 video 信息，失败返回 null
 */
function ve_fetch_short(array $v): ?array
{
    $code = (string) ($v['code'] ?? '');
    if (! preg_match('/^[0-9A-Za-z]{4,24}$/', $code)) return null;
    $file = ve_cache_dir('short') . '/' . $code . '.json';
    $c = ve_cache_get($file);
    if ($c) {
        $ts = (int) ($c['ts'] ?? 0);
        if (! empty($c['ok']) && isset($c['url']) && time() - $ts < VE_SHORT_TTL) {
            $p = ve_parse_url((string) $c['url']);
            if ($p && $p['kind'] === 'video') return $p;
        }
        if (empty($c['ok']) && time() - $ts < VE_SHORT_FAIL_TTL) return null;
    }

    $cur = 'https://b23.tv/' . rawurlencode($code);
    for ($hop = 0; $hop < 2; $hop++) {
        $r = ve_http_get($cur, 32768, 4);
        $loc = (string) ($r['headers']['location'] ?? '');
        if (! $r['ok'] || ! in_array($r['status'], [301, 302, 303, 307, 308], true) || $loc === '') break;
        if (str_starts_with($loc, '/')) $loc = 'https://b23.tv' . $loc;
        $host = strtolower((string) parse_url($loc, PHP_URL_HOST));
        $hostOk = ($host === 'bilibili.com' || str_ends_with($host, '.bilibili.com'));
        if (! $hostOk) break;
        $p = ve_parse_url($loc);
        if ($p && $p['kind'] === 'video') {
            ve_cache_put($file, ['ok' => true, 'ts' => time(), 'url' => $loc]);
            return $p;
        }
        // 少数短链会再跳一跳 b23.tv
        if ($p && $p['kind'] === 'short' && $p['code'] !== $code) {
            $cur = 'https://b23.tv/' . rawurlencode($p['code']);
            $code = $p['code'];
            continue;
        }
        break;
    }
    ve_cache_put($file, ['ok' => false, 'ts' => time()]);
    return null;
}

/**
 * 取视频元数据与封面（服务端抓取并缓存）。
 *
 * @return array{ok:bool,ts:int,bvid:string,aid:int,title:string,owner:string,duration:int,cids:array<string,int>,total:int,cover:string}|null
 */
function ve_fetch_meta(array $v, array $cfg): ?array
{
    static $mem = [];
    if (empty($cfg['cover'])) return null;
    $key = ! empty($v['bvid']) ? (string) $v['bvid'] : 'av' . (int) ($v['aid'] ?? 0);
    if (! preg_match('/^(BV[0-9A-Za-z]{10}|av\d{1,12})$/', $key)) return null;
    if (array_key_exists($key, $mem)) return $mem[$key];

    $file = ve_cache_dir('meta') . '/' . $key . '.json';
    $old = ve_cache_get($file);
    $now = time();
    if ($old) {
        $ts = (int) ($old['ts'] ?? 0);
        if (! empty($old['ok']) && $now - $ts < VE_META_TTL) {
            return $mem[$key] = $old;
        }
        if (empty($old['ok']) && $now - $ts < VE_META_FAIL_TTL) {
            return $mem[$key] = null;
        }
    }

    $api = 'https://api.bilibili.com/x/web-interface/view?'
        . http_build_query(! empty($v['bvid']) ? ['bvid' => (string) $v['bvid']] : ['aid' => (int) $v['aid']], '', '&', PHP_QUERY_RFC3986);
    $res = ve_http_get($api, 524288, 4, ['Accept: application/json, text/plain, */*']);
    $data = $res['ok'] && $res['status'] === 200 ? json_decode($res['body'], true) : null;
    $d = is_array($data) && (int) ($data['code'] ?? -1) === 0 && is_array($data['data'] ?? null) ? $data['data'] : null;
    if (! $d) {
        ve_cache_put($file, ['ok' => false, 'ts' => $now]);
        return $mem[$key] = null;
    }

    $rbvid = (string) ($d['bvid'] ?? '');
    if (! preg_match('/^BV[0-9A-Za-z]{10}$/', $rbvid)) $rbvid = ! empty($v['bvid']) ? (string) $v['bvid'] : '';
    $raid = (int) ($d['aid'] ?? ($v['aid'] ?? 0));

    $cids = [];
    foreach ((array) ($d['pages'] ?? []) as $pg) {
        $pno = (int) ($pg['page'] ?? 0);
        $cid = (int) ($pg['cid'] ?? 0);
        if ($pno > 0 && $cid > 0 && $pno <= 100) $cids['p' . $pno] = $cid;
    }
    if (! $cids && ! empty($d['cid'])) $cids['p1'] = (int) $d['cid'];

    $cover = ve_download_cover((string) ($d['pic'] ?? ''));
    if ($cover !== '' && $old && ! empty($old['cover']) && (string) $old['cover'] !== $cover) {
        $dir = \Core\Plugin::assetDir('video_embed');
        $oldFile = $dir . '/' . basename((string) $old['cover']);
        if (is_file($oldFile)) @unlink($oldFile);
    }

    $meta = [
        'ok' => true,
        'ts' => $now,
        'bvid' => $rbvid,
        'aid' => $raid,
        'title' => mb_substr(trim((string) ($d['title'] ?? '')), 0, 80),
        'owner' => mb_substr(trim((string) ($d['owner']['name'] ?? '')), 0, 30),
        'duration' => max(0, (int) ($d['duration'] ?? 0)),
        'cids' => $cids,
        'total' => max(1, count($cids)),
        'cover' => $cover,
    ];
    ve_cache_put($file, $meta);
    return $mem[$key] = $meta;
}

/**
 * 下载封面并转存为插件素材（img-<16hex>.<ext>），返回文件名；失败返回空串。
 * 访问地址走核心的 plugin.asset（data/ 目录不可直读）。
 */
function ve_download_cover(string $pic): string
{
    $pic = trim($pic);
    if ($pic === '') return '';
    if (str_starts_with($pic, '//')) $pic = 'https:' . $pic;
    $pic = preg_replace('#^http://#i', 'https://', $pic) ?? $pic;
    $u = @parse_url($pic);
    if (! is_array($u) || empty($u['host']) || strtolower((string) ($u['scheme'] ?? '')) !== 'https') return '';
    $host = strtolower((string) $u['host']);
    if (! (str_ends_with($host, '.hdslb.com') || str_ends_with($host, '.bilibili.com'))) return '';

    // 去掉原有的 @672w_378h_1c 之类后缀，统一换成小尺寸封面
    $at = strrpos($pic, '@');
    if ($at !== false && $at > (int) strrpos($pic, '/')) $pic = substr($pic, 0, $at);

    $candidates = [$pic . '@672w_378h_1c.webp', $pic . '@672w_378h_1c'];
    foreach ($candidates as $url) {
        $r = ve_http_get($url, 3 * 1024 * 1024, 5, ['Referer: https://www.bilibili.com/']);
        if (! $r['ok'] || $r['status'] !== 200 || $r['body'] === '') continue;
        $info = @getimagesizefromstring($r['body']);
        if (! is_array($info)) continue;
        $ext = match ((int) ($info[2] ?? 0)) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
            IMAGETYPE_GIF => 'gif',
            default => '',
        };
        if ($ext === '') continue;
        // 封面图不该太大，超过 2MB 视为异常
        if (strlen($r['body']) > 2 * 1024 * 1024) continue;
        $dir = \Core\Plugin::assetDir('video_embed');
        $key = 'img-' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (@file_put_contents($dir . '/' . $key, $r['body']) === false) return '';
        @chmod($dir . '/' . $key, 0644);
        return $key;
    }
    return '';
}
