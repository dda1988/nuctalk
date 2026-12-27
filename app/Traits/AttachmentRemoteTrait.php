<?php

declare(strict_types=1);

namespace App\Traits;

use App\Attachment;
use App\Hide;
use App\Search;
use Core\Env;
use Core\FileType;
use Core\Icon;
use Core\Migrator;
use Core\Storage;
use Core\Watermark;
use App\Backup;
use App\Favorites;
use App\Feature;
use App\Forum;
use App\Group;
use App\Message;
use App\MoveRequest;
use App\Penalty;
use App\User;
use Core\Auth;
use Core\DB;
use Core\Hook;
use Core\Mailer;
use Core\Markdown;
use Core\Perm;
use Core\Schema;
use Core\Throttle;
use Core\Util;
use Core\View;

if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

trait AttachmentRemoteTrait
{


    /**
     * 从外链地址抓取一张图片并转存为站内附件（编辑器「插入图片地址」与粘贴转存用）。
     *
     * 走的是和普通上传完全相同的 upload()：真实类型检测、像素炸弹防护、水印、展示版、
     * 秒传去重、每日额度一行不跳，因此图床插件的归档（attachment 行 + thread.settled）
     * 也自动兼容。这里只多做两件事：安全地把 URL 抓下来、按真实图片类型补扩展名。
     *
     * SSRF 防护：只允许 http/https、默认端口 80/443；解析出的所有地址必须是公网 IP
     * （拒绝内网/回环/链路本地/保留段）；连接时把域名钉到已校验的 IP 上，防 DNS 重绑定；
     * 手动跟随最多 3 次重定向，每一跳重新校验；限制体积与超时。
     */
    public static function uploadFromUrl(int $uid, string $url, ?int $postId = null): array
    {
        if (Schema::setting('upload.enabled', '1') !== '1') {
            throw new \InvalidArgumentException('本站已关闭附件上传');
        }
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($url === '' || strlen($url) > 2048) {
            throw new \InvalidArgumentException('图片地址无效');
        }
        $maxBytes = self::maxBytes();
        $tmp = self::fetchRemoteImage($url, $maxBytes);
        try {
            $info = @getimagesize($tmp);
            if (! $info || empty($info[2])) {
                throw new \InvalidArgumentException('这个地址返回的不是可识别的图片');
            }
            $typeMap = [
                IMAGETYPE_JPEG => 'jpg',
                IMAGETYPE_PNG => 'png',
                IMAGETYPE_GIF => 'gif',
                IMAGETYPE_WEBP => 'webp',
            ];
            $ext = $typeMap[(int) $info[2]] ?? '';
            if ($ext === '' || ! in_array($ext, self::allowedTypes(), true)) {
                throw new \InvalidArgumentException('该图片格式不支持转存（仅支持 JPG / PNG / GIF / WebP）');
            }
            $name = 'remote-' . substr(sha1($url), 0, 10) . '.' . $ext;
            return self::upload($uid, [
                'name' => $name,
                'tmp_name' => $tmp,
                'size' => (int) filesize($tmp),
                'error' => UPLOAD_ERR_OK,
            ], $postId, true);
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }



    /** 抓取远程图片到临时文件，返回路径（失败抛异常）。 */
    private static function fetchRemoteImage(string $url, int $maxBytes): string
    {
        $current = $url;
        for ($hop = 0; $hop <= 3; $hop++) {
            $parts = @parse_url($current);
            if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
                throw new \InvalidArgumentException('图片地址格式不正确');
            }
            $scheme = strtolower((string) $parts['scheme']);
            if ($scheme !== 'http' && $scheme !== 'https') {
                throw new \InvalidArgumentException('仅支持 http / https 图片地址');
            }
            if (isset($parts['user']) || isset($parts['pass'])) {
                throw new \InvalidArgumentException('图片地址不能包含账号信息');
            }
            $host = strtolower(trim((string) $parts['host']));
            if ($host === '' || ! preg_match('/^[a-z0-9.\-:\[\]]+$/i', $host)) {
                throw new \InvalidArgumentException('图片地址的主机名无效');
            }
            $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
            if ($port !== 80 && $port !== 443) {
                throw new \InvalidArgumentException('只支持 80 / 443 端口的图片地址');
            }
            $ip = self::resolvePublicIp($host);
            $target = (string) ($parts['path'] ?? '/');
            if ($target === '') $target = '/';
            if (isset($parts['query']) && $parts['query'] !== '') $target .= '?' . $parts['query'];
            if (preg_match('/[\r\n\x00]/', $target)) {
                throw new \InvalidArgumentException('图片地址包含非法字符');
            }

            // 抓取图片：先按直链请求（不带 Referer）；如果目标站有防盗链，会返回 401/403/404/412
            // 或一张 HTML 占位页。这时再带「目标站首页」作为 Referer 用浏览器 UA 重试一次，
            // 多数只校验 Referer 域名的图床会放行。两次都拿不到图片才报错。
            $referers = ['', $scheme . '://' . $host . '/'];
            $res = null;
            foreach ($referers as $ri => $referer) {
                $try = function_exists('curl_init')
                    ? self::httpGetCurl($ip, $host, $port, $scheme, $target, $maxBytes, $referer)
                    : self::httpGetStream($ip, $host, $port, $scheme, $target, $maxBytes, $referer);
                $tryStatus = (int) $try['status'];
                $tryCt = strtolower(trim(explode(';', (string) ($try['content_type'] ?? ''))[0]));
                $tryRedirect = in_array($tryStatus, [301, 302, 303, 307, 308], true) && ! empty($try['location']);
                $tryImage = $tryCt === '' || str_starts_with($tryCt, 'image/')
                    || in_array($tryCt, ['application/octet-stream', 'binary/octet-stream'], true);
                $res = $try;
                if ($tryRedirect || ($tryStatus === 200 && $tryImage) || $ri === count($referers) - 1) {
                    break;
                }
                // 这一跳拿到的文件用不上了（防盗链占位页/错误页），重试前丢掉
                if ($try['file'] !== '') {
                    @unlink($try['file']);
                }
            }
            $status = (int) $res['status'];
            if (in_array($status, [301, 302, 303, 307, 308], true) && ! empty($res['location'])) {
                if ($res['file'] !== '') {
                    @unlink($res['file']);
                }
                $current = self::absoluteUrl($current, (string) $res['location']);
                continue;
            }
            if ($status === 401 || $status === 403) {
                if ($res['file'] !== '') {
                    @unlink($res['file']);
                }
                throw new \InvalidArgumentException('远程图片抓取被拒（HTTP ' . $status . '，目标站可能有防盗链）；请将图片另存后本地上传');
            }
            if ($status === 413) {
                if ($res['file'] !== '') {
                    @unlink($res['file']);
                }
                throw new \InvalidArgumentException('远程图片超过大小限制');
            }
            if ($status !== 200) {
                if ($res['file'] !== '') {
                    @unlink($res['file']);
                }
                throw new \InvalidArgumentException('远程图片抓取失败（HTTP ' . $status . '）');
            }
            if ($res['file'] === '' || ! is_file($res['file']) || filesize($res['file']) === 0) {
                if ($res['file'] !== '') {
                    @unlink($res['file']);
                }
                throw new \InvalidArgumentException('远程图片内容为空');
            }
            // 明确是网页/脚本类型直接拒绝，不必等 getimagesize；图片类型或未声明交给后续真实类型检测
            $ct = strtolower(trim(explode(';', (string) ($res['content_type'] ?? ''))[0]));
            if ($ct !== '' && ! str_starts_with($ct, 'image/') && ! in_array($ct, ['application/octet-stream', 'binary/octet-stream'], true)) {
                @unlink($res['file']);
                throw new \InvalidArgumentException('这个地址不是图片（' . $ct . '）');
            }
            return $res['file'];
        }
        throw new \InvalidArgumentException('远程图片重定向次数过多');
    }



    /** 解析主机名并确认全部解析结果都是公网 IP（防 SSRF），返回可连接的 IP。 */
    private static function resolvePublicIp(string $host): string
    {
        $bare = trim($host, '[]');
        if (filter_var($bare, FILTER_VALIDATE_IP)) {
            if (! self::isPublicIp($bare)) {
                throw new \InvalidArgumentException('不允许抓取内网或本机地址');
            }
            return $bare;
        }
        if ($bare === 'localhost' || str_ends_with($bare, '.localhost') || str_ends_with($bare, '.local') || str_ends_with($bare, '.internal')) {
            throw new \InvalidArgumentException('不允许抓取内网或本机地址');
        }
        $ips = [];
        $records = @dns_get_record($bare, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $rec) {
                if (! empty($rec['ip'])) $ips[] = (string) $rec['ip'];
                if (! empty($rec['ipv6'])) $ips[] = (string) $rec['ipv6'];
            }
        }
        if ($ips === []) {
            $v4 = @gethostbynamel($bare);
            if (is_array($v4)) $ips = $v4;
        }
        $ips = array_values(array_unique($ips));
        if ($ips === []) {
            throw new \InvalidArgumentException('找不到图片地址对应的服务器');
        }
        $v4 = [];
        $v6 = [];
        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                throw new \InvalidArgumentException('不允许抓取内网或本机地址');
            }
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $v4[] = $ip;
            else $v6[] = $ip;
        }
        if ($v4 !== []) return $v4[0];
        if ($v6 !== []) return $v6[0];
        throw new \InvalidArgumentException('找不到可用的图片服务器地址');
    }



    /** 公网 IP 判定：拒绝回环、私网、链路本地、CGNAT、保留/组播/文档网段。 */
    private static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            if ($long === false) return false;
            $blocks = [
                ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8],
                ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24],
                ['192.168.0.0', 16], ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24],
                ['224.0.0.0', 4], ['240.0.0.0', 4],
            ];
            foreach ($blocks as [$net, $bits]) {
                $mask = -1 << (32 - $bits);
                if (($long & $mask) === (ip2long($net) & $mask)) return false;
            }
            return true;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $bin = @inet_pton($ip);
            if ($bin === false || strlen($bin) !== 16) return false;
            $b0 = ord($bin[0]);
            $b1 = ord($bin[1]);
            if ($bin === str_repeat("\x00", 15) . "\x01") return false; // ::1
            if ($bin === str_repeat("\x00", 16)) return false;           // ::
            if (($b0 & 0xfe) === 0xfc) return false;                     // fc00::/7 ULA
            if ($b0 === 0xfe && ($b1 & 0xc0) === 0x80) return false;     // fe80::/10 链路本地
            if ($b0 === 0xff) return false;                               // 组播
            // IPv4 映射地址 ::ffff:a.b.c.d / IPv4 兼容地址 ::a.b.c.d
            if (substr($bin, 0, 10) === str_repeat("\x00", 10) && (substr($bin, 10, 2) === "\xff\xff" || substr($bin, 10, 2) === "\x00\x00")) {
                $mapped = long2ip(unpack('N', substr($bin, 12, 4))[1] ?? 0);
                return self::isPublicIp($mapped);
            }
            if ($b0 === 0x20 && $b1 === 0x01 && ord($bin[2]) === 0x0d && ord($bin[3]) === 0xb8) return false; // 2001:db8::/32
            return true;
        }
        return false;
    }



    /** 用 cURL 抓取（域名钉到已校验 IP，不自动跟随重定向）。 */
    private static function httpGetCurl(string $ip, string $host, int $port, string $scheme, string $target, int $maxBytes, string $referer = ''): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'nturl');
        if ($tmp === false) throw new \RuntimeException('无法创建临时文件');
        $fp = fopen($tmp, 'wb');
        if ($fp === false) { @unlink($tmp); throw new \RuntimeException('无法创建临时文件'); }
        $headers = [];
        $status = 0;
        $tooBig = false;
        $reqHeaders = [
            'Accept: image/avif,image/webp,image/apng,image/*,*/*;q=0.8',
            'Accept-Language: zh-CN,zh;q=0.9',
        ];
        if ($referer !== '') {
            $reqHeaders[] = 'Referer: ' . $referer;
        }

        $ch = curl_init();
        $resolve = $host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip);
        curl_setopt_array($ch, [
            CURLOPT_URL => $scheme . '://' . $host . $target,
            CURLOPT_RESOLVE => [$resolve],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => self::FETCH_UA,
            CURLOPT_HTTPHEADER => $reqHeaders,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers, &$status): int {
                $len = strlen($line);
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                    $status = (int) $m[1];
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $headers[strtolower(trim($k))] = trim($v);
                }
                return $len;
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use ($fp, $maxBytes, &$tooBig): int {
                if (ftell($fp) + strlen($chunk) > $maxBytes) {
                    $tooBig = true;
                    return 0;
                }
                $n = fwrite($fp, $chunk);
                return $n === false ? 0 : $n;
            },
        ]);
        $ok = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($fp);
        if ($tooBig) { @unlink($tmp); throw new \InvalidArgumentException('远程图片超过大小限制'); }
        // curl_exec 失败时状态码可能已经被代理的「200 Connection Established」占位，
        // 不能只看 $status === 0，否则 TLS 握手失败会被误判成「内容为空」。
        if ($ok === false) {
            @unlink($tmp);
            throw new \InvalidArgumentException('远程图片抓取失败：' . ($err !== '' ? $err : '网络错误'));
        }
        if (! in_array($status, [200, 301, 302, 303, 307, 308], true)) {
            @unlink($tmp);
        }
        return [
            'status' => $status,
            'location' => (string) ($headers['location'] ?? ''),
            'content_type' => (string) ($headers['content-type'] ?? ''),
            'file' => in_array($status, [200, 301, 302, 303, 307, 308], true) ? $tmp : '',
        ];
    }



    /** 没有 cURL 时的流式兜底（HTTP/1.0，域名同证书校验绑定到已校验 IP）。 */
    private static function httpGetStream(string $ip, string $host, int $port, string $scheme, string $target, int $maxBytes, string $referer = ''): array
    {
        $ctx = stream_context_create($scheme === 'https' ? [
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => trim($host, '[]'),
                'SNI_enabled' => true,
            ],
        ] : []);
        $ipHost = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        $sock = @stream_socket_client(
            ($scheme === 'https' ? 'ssl://' : 'tcp://') . $ipHost . ':' . $port,
            $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $ctx
        );
        if (! $sock) {
            throw new \InvalidArgumentException('远程图片抓取失败：连接超时');
        }
        stream_set_timeout($sock, 10);
        $hostHeader = $host . (($scheme === 'https' && $port !== 443) || ($scheme === 'http' && $port !== 80) ? ':' . $port : '');
        $reqHeaders = "Accept: image/avif,image/webp,image/apng,image/*,*/*;q=0.8\r\nAccept-Language: zh-CN,zh;q=0.9\r\n";
        if ($referer !== '') $reqHeaders .= "Referer: {$referer}\r\n";
        fwrite($sock, "GET {$target} HTTP/1.0\r\nHost: {$hostHeader}\r\nUser-Agent: " . self::FETCH_UA . "\r\n{$reqHeaders}Connection: close\r\n\r\n");
        $raw = '';
        while (! str_contains($raw, "\r\n\r\n") && ! feof($sock) && strlen($raw) < 32768) {
            $chunk = fread($sock, 2048);
            if ($chunk === false) break;
            $raw .= $chunk;
        }
        $pos = strpos($raw, "\r\n\r\n");
        if ($pos === false) { fclose($sock); throw new \InvalidArgumentException('远程服务器响应异常'); }
        $head = substr($raw, 0, $pos);
        $bodyStart = substr($raw, $pos + 4);
        $lines = explode("\r\n", $head);
        $status = 0;
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) ($lines[0] ?? ''), $m)) $status = (int) $m[1];
        $headers = [];
        for ($i = 1; $i < count($lines); $i++) {
            if (str_contains($lines[$i], ':')) {
                [$k, $v] = explode(':', $lines[$i], 2);
                $headers[strtolower(trim($k))] = trim($v);
            }
        }
        $keep = in_array($status, [200, 301, 302, 303, 307, 308], true);
        $tmp = '';
        if ($keep) {
            $tmp = tempnam(sys_get_temp_dir(), 'nturl');
            if ($tmp === false) { fclose($sock); throw new \RuntimeException('无法创建临时文件'); }
            $fp = fopen($tmp, 'wb');
            $written = 0;
            $write = static function (string $data) use ($fp, &$written, $maxBytes): bool {
                $written += strlen($data);
                if ($written > $maxBytes) return false;
                return fwrite($fp, $data) !== false;
            };
            if ($bodyStart !== '' && ! $write($bodyStart)) {
                fclose($fp); fclose($sock); @unlink($tmp);
                throw new \InvalidArgumentException('远程图片超过大小限制');
            }
            while (! feof($sock)) {
                $chunk = fread($sock, 8192);
                if ($chunk === false) break;
                if ($chunk !== '' && ! $write($chunk)) {
                    fclose($fp); fclose($sock); @unlink($tmp);
                    throw new \InvalidArgumentException('远程图片超过大小限制');
                }
                $meta = stream_get_meta_data($sock);
                if (! empty($meta['timed_out'])) {
                    fclose($fp); fclose($sock); @unlink($tmp);
                    throw new \InvalidArgumentException('远程图片抓取超时');
                }
            }
            fclose($fp);
        }
        fclose($sock);
        return [
            'status' => $status,
            'location' => (string) ($headers['location'] ?? ''),
            'content_type' => (string) ($headers['content-type'] ?? ''),
            'file' => $tmp,
        ];
    }



    /** 重定向 Location 可能是相对路径，按当前地址补全。 */
    private static function absoluteUrl(string $base, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location)) return $location;
        $b = @parse_url($base);
        if (! is_array($b) || empty($b['scheme']) || empty($b['host'])) return $location;
        $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . (int) $b['port'] : '');
        if (str_starts_with($location, '//')) return $b['scheme'] . ':' . $location;
        if (str_starts_with($location, '/')) return $origin . $location;
        $dir = preg_replace('#/[^/]*$#', '/', (string) ($b['path'] ?? '/')) ?? '/';
        return $origin . $dir . $location;
    }
}
