<?php

declare(strict_types=1);

namespace S3Storage;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 极简 S3 客户端：只实现图床用到的四个动作，不引 SDK、不用 Composer。
 *
 * 为什么自己写：虚拟主机上没人愿意为一个签名去装 aws-sdk-php（几十 MB、要 Composer），
 * 而我们只需要 PUT / HEAD / GET / DELETE 四个请求，SigV4 签名一百行就够。
 *
 * 关键约定（都是踩过的坑）：
 *   - x-amz-content-sha256 必须是真的摘要，不能用 UNSIGNED-PAYLOAD：七牛会拒。
 *   - Host 必须参与签名；带非标准端口时 host 头里也要带端口。
 *   - 对象没有扩展名（storage_key 是随机 hex），所以 PUT 必须显式给 Content-Type，
 *     否则会存成 application/octet-stream，直链出来的图在浏览器里不内联显示。
 */
final class S3
{
    private string $endpoint;
    private string $region;
    private string $bucket;
    private string $accessKey;
    private string $secretKey;
    private string $addressing;

    public function __construct(string $endpoint, string $region, string $bucket, string $accessKey, string $secretKey, string $addressing = 'path')
    {
        $this->endpoint = rtrim($endpoint, '/');
        $this->region = $region !== '' ? $region : 'us-east-1';
        $this->bucket = $bucket;
        $this->accessKey = $accessKey;
        $this->secretKey = $secretKey;
        $this->addressing = $addressing === 'vhost' ? 'vhost' : 'path';
    }

    /** 从设置里读配置；缺项返回 null（调用方据此提示「还没配好」而不是报错） */
    public static function fromSettings(): ?self
    {
        $endpoint = trim(\Core\Schema::setting('storage.s3.endpoint', ''));
        $bucket = trim(\Core\Schema::setting('storage.s3.bucket', ''));
        $ak = trim(\Core\Schema::setting('storage.s3.access_key', ''));
        $sk = Secrets::open(trim(\Core\Schema::setting('storage.s3.secret_key', '')));
        if ($endpoint === '' || $bucket === '' || $ak === '' || $sk === '') {
            return null;
        }
        return new self(
            $endpoint,
            trim(\Core\Schema::setting('storage.s3.region', '')),
            $bucket,
            $ak,
            $sk,
            trim(\Core\Schema::setting('storage.s3.addressing', 'path'))
        );
    }

    /**
     * 上传一个文件。
     *
     * @return array{ok:bool,msg:string,code:int}
     */
    public function put(string $key, string $file, string $mime): array
    {
        if (! is_file($file)) {
            return ['ok' => false, 'msg' => '本地文件不存在', 'code' => 0];
        }
        $sha = hash_file('sha256', $file);
        $size = (int) filesize($file);
        [$scheme, $host, $path] = $this->target($key);
        $headers = [
            'Content-Type' => $mime !== '' ? $mime : 'application/octet-stream',
            'x-amz-content-sha256' => $sha,
        ];
        $auth = $this->sign('PUT', $host, $path, $headers, $sha);

        $fp = fopen($file, 'rb');
        if (! $fp) {
            return ['ok' => false, 'msg' => '无法读取本地文件', 'code' => 0];
        }
        $ch = curl_init($scheme . '://' . $host . $path);
        curl_setopt_array($ch, [
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILE => $fp,
            CURLOPT_INFILESIZE => $size,
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => $this->headerLines($auth, $headers, ['Expect:']),
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = (string) curl_error($ch);
        curl_close($ch);
        fclose($fp);

        if ($body === false || $code < 200 || $code >= 300) {
            return ['ok' => false, 'msg' => self::why($code, $err, is_string($body) ? $body : ''), 'code' => $code];
        }
        return ['ok' => true, 'msg' => '', 'code' => $code];
    }

    /**
     * 取对象元信息，用来核对「东西真的在云上、大小和类型都对」。
     *
     * @return array{ok:bool,size:int,mime:string,msg:string}
     */
    public function head(string $key): array
    {
        [$scheme, $host, $path] = $this->target($key);
        $headers = ['x-amz-content-sha256' => self::EMPTY_SHA];
        $auth = $this->sign('HEAD', $host, $path, $headers, self::EMPTY_SHA);

        $ch = curl_init($scheme . '://' . $host . $path);
        curl_setopt_array($ch, [
            CURLOPT_NOBODY => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $this->headerLines($auth, $headers),
        ]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = (string) curl_error($ch);
        $size = (int) curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
        $mime = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);

        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'size' => 0, 'mime' => '', 'msg' => self::why($code, $err, '')];
        }
        return ['ok' => true, 'size' => $size, 'mime' => $mime, 'msg' => ''];
    }

    /** 删除对象。对象本来就不存在也算成功（幂等）。 */
    public function delete(string $key): array
    {
        [$scheme, $host, $path] = $this->target($key);
        $headers = ['x-amz-content-sha256' => self::EMPTY_SHA];
        $auth = $this->sign('DELETE', $host, $path, $headers, self::EMPTY_SHA);

        $ch = curl_init($scheme . '://' . $host . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'DELETE',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $this->headerLines($auth, $headers),
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = (string) curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            return ['ok' => false, 'msg' => self::why(0, $err, '')];
        }
        if ($code === 204 || $code === 200 || $code === 404) {
            return ['ok' => true, 'msg' => ''];
        }
        return ['ok' => false, 'msg' => self::why($code, $err, is_string($body) ? $body : '')];
    }

    /** 下载对象到本地文件（回迁用）。返回实际写入字节数，失败返回 -1。 */
    public function get(string $key, string $destFile): int
    {
        [$scheme, $host, $path] = $this->target($key);
        $headers = ['x-amz-content-sha256' => self::EMPTY_SHA];
        $auth = $this->sign('GET', $host, $path, $headers, self::EMPTY_SHA);

        $fp = fopen($destFile, 'wb');
        if (! $fp) {
            return -1;
        }
        $ch = curl_init($scheme . '://' . $host . $path);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fp,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => $this->headerLines($auth, $headers),
        ]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        fclose($fp);

        if ($code < 200 || $code >= 300) {
            @unlink($destFile);
            return -1;
        }
        return (int) filesize($destFile);
    }

    /**
     * 测试连接：PUT 一个探针 → HEAD 核对 → DELETE 清掉。
     *
     * 不用 ListBuckets：七牛和一部分兼容服务不给「列桶」权限，用它会误判成连不上。
     */
    public function probe(): array
    {
        $key = '_probe/' . bin2hex(random_bytes(6)) . '.txt';
        $tmp = tempnam(sys_get_temp_dir(), 'nts3');
        if ($tmp === false) {
            return ['ok' => false, 'msg' => '无法创建临时文件'];
        }
        $payload = 'nuctalk probe ' . gmdate('c');
        file_put_contents($tmp, $payload);
        try {
            $put = $this->put($key, $tmp, 'text/plain; charset=utf-8');
            if (! $put['ok']) {
                return ['ok' => false, 'msg' => '上传失败：' . $put['msg']];
            }
            $head = $this->head($key);
            if (! $head['ok']) {
                $this->delete($key);
                return ['ok' => false, 'msg' => '上传后读不到对象：' . $head['msg']];
            }
            if ($head['size'] !== strlen($payload)) {
                $this->delete($key);
                return ['ok' => false, 'msg' => '对象大小不一致（本地 ' . strlen($payload) . ' / 云端 ' . $head['size'] . ' 字节）'];
            }
            $del = $this->delete($key);
            if (! $del['ok']) {
                return ['ok' => false, 'msg' => '探针文件删不掉（请检查删除权限）：' . $del['msg']];
            }
            return ['ok' => true, 'msg' => '上传 / 读取 / 删除都通'];
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * 测「直链」：传一张探针图，再用访问域名以游客身份取回来逐字节比对。
     *
     * 和 probe() 的分工必须分清楚，这是两个不同的故障域：
     *   probe()     验密钥、桶权限、写入链路（PUT/HEAD/DELETE 全签名）
     *   probeLink() 验浏览器能不能真的看到图（匿名 GET，完全不带签名头）
     *
     * 为什么必须分开：密钥全对也说明不了直链能开 —— 访问域名填错、桶没开公开读、
     * CDN 开了防盗链、Content-Type 存成 octet-stream，这四种都在 probe() 的视野之外，
     * 而它们恰恰是站长配完图床后最常见的翻车点（图都在云上，前台一片裂图）。
     *
     * 探针用完一定删掉：不清理会在桶里堆 _probe/ 垃圾对象，
     * 站长看到只会以为是插件在乱写东西。
     *
     * @return array{ok:bool,msg:string,url:string,code:int,ms:int,steps:array<int,array{label:string,ok:bool,text:string}>}
     */
    public function probeLink(string $publicBase): array
    {
        $blank = ['ok' => false, 'msg' => '', 'url' => '', 'code' => 0, 'ms' => 0, 'steps' => []];
        $publicBase = rtrim(trim($publicBase), '/');
        if ($publicBase === '') {
            return ['msg' => '还没有填访问域名。公开图就是靠它拼直链的，不填就没法测。'] + $blank;
        }
        if (! preg_match('#^https?://#i', $publicBase)) {
            return ['msg' => '访问域名要写完整地址，例如 https://img.example.com'] + $blank;
        }

        $payload = base64_decode(self::PROBE_PNG, true);
        if (! is_string($payload) || $payload === '') {
            return ['msg' => '内置探针图损坏（安装包不完整？）'] + $blank;
        }
        $key = '_probe/' . bin2hex(random_bytes(6)) . '.png';
        $url = $publicBase . '/' . $key;
        $blank['url'] = $url;

        $tmp = tempnam(sys_get_temp_dir(), 'nts3');
        if ($tmp === false) {
            return ['msg' => '无法创建临时文件'] + $blank;
        }
        file_put_contents($tmp, $payload);

        $steps = [];
        $deleted = false;
        try {
            // ① 上传：和归档走同一个 put()，所以这里失败就等于「图根本传不上去」
            $put = $this->put($key, $tmp, 'image/png');
            $steps[] = [
                'label' => '上传探针',
                'ok' => $put['ok'],
                'text' => $put['ok'] ? ('PUT image/png · ' . strlen($payload) . ' B') : $put['msg'],
            ];
            if (! $put['ok']) {
                return ['msg' => '上传就失败了，直链还没测到：' . $put['msg']] + $blank + ['steps' => $steps];
            }

            // ② 匿名取回：这是「浏览器视角」，不带 Cookie、不带签名、不认密钥
            $tries = 0;
            $code = 0;
            $body = '';
            $ct = '';
            $err = '';
            $ms = 0;
            for ($i = 0; $i < 3; $i++) {
                $tries++;
                $t0 = microtime(true);
                [$code, $body, $ct, $err] = $this->plainGet($url);
                $ms = (int) round((microtime(true) - $t0) * 1000);
                // CDN 首次访问要回源，偶尔会先给一次 404/403；隔 500ms 再试，最多三次
                if (($code !== 404 && $code !== 403) || $i === 2) {
                    break;
                }
                usleep(500000);
            }
            $size = strlen($body);
            $steps[] = [
                'label' => '直链取回',
                'ok' => $code >= 200 && $code < 300,
                'text' => ($code === 0 ? '连不上：' . $err : ('HTTP ' . $code . ' · ' . $ms . ' ms · ' . $size . ' B'
                    . ($ct !== '' ? ' · ' . $ct : '') . ($tries > 1 ? ' · 试了 ' . $tries . ' 次' : ''))),
            ];

            // ③ 逐字节比对：200 不等于「拿到的是这张图」，CDN 错误页也是 200
            //    Content-Type 一起看：存成 octet-stream 时浏览器会当附件下载而不是显示
            $same = $code >= 200 && $code < 300 && hash('sha256', $body) === hash('sha256', $payload);
            $isImage = $ct === '' || str_starts_with(strtolower($ct), 'image/');
            $steps[] = [
                'label' => '内容比对',
                'ok' => $same && $isImage,
                'text' => $same
                    ? ($isImage ? 'sha256 一致' : ('sha256 一致，但 Content-Type 是 ' . $ct))
                    : (($code === 0 || $code >= 400) ? ('没取到对象（' . ($code === 0 ? '连不上' : 'HTTP ' . $code) . '）')
                        : ($body === '' ? '响应体为空'
                            : (str_starts_with(ltrim($body), '<') ? '拿回来的是网页，不是图片' : '与探针图不一致'))),
            ];

            $msg = $this->whyLink($code, $err, $body, $ct, $publicBase, $same, $ms, $size);

            // ④ 清掉探针（正常路径）：留着会在桶里堆 _probe/ 垃圾
            $del = $this->delete($key);
            $deleted = true;
            if (! $del['ok']) {
                $steps[] = ['label' => '清理探针', 'ok' => false, 'text' => '删不掉（检查删除权限）：' . $del['msg']];
            } else {
                $steps[] = ['label' => '清理探针', 'ok' => true, 'text' => '已删除'];
            }

            return [
                'ok' => $same && ($ct === '' || str_starts_with(strtolower($ct), 'image/')),
                'msg' => $msg,
                'url' => $url,
                'code' => $code,
                'ms' => $ms,
                'steps' => $steps,
            ];
        } finally {
            @unlink($tmp);
            // 中途提前返回（上传/比对失败）时，探针对象可能已经存在，补一次删除
            if (! $deleted) {
                $this->delete($key);
            }
        }
    }

    /**
     * 把直链探测的结果翻译成「站长下一步该改哪个字段」。
     *
     * 四种故障的文案必须分开写：403 是桶权限问题，404 是访问域名/寻址方式问题，
     * Content-Type 不对是上传头的问题，返回网页是域名指错地方。
     * 合成一句「直链不通」等于让站长自己去翻文档。
     */
    private function whyLink(int $code, string $err, string $body, string $ct, string $base, bool $same, int $ms, int $size): string
    {
        if ($code === 0) {
            return '连不上访问域名：' . ($err !== '' ? $err : '域名解析或证书有问题')
                . '。（S3 端点不是图片地址，这里必须填桶绑定的 CDN 域名）';
        }
        if ($code === 403) {
            return '直链返回 403：桶多半没开「公开读」，或被 CDN 的防盗链 / Referer 白名单挡住。'
                . 'S3 接口本身不接受匿名访问，公开图只能走绑定的 CDN 域名。';
        }
        if ($code === 404) {
            $host = (string) parse_url($base, PHP_URL_HOST);
            $path = trim((string) parse_url($base, PHP_URL_PATH), '/');
            $hint = $this->addressing === 'path'
                ? '当前是 path 寻址，访问域名要带桶名，例如 https://' . $host . '/' . ($path !== '' ? $path . '/' : '') . $this->bucket
                : '当前是 vhost 寻址，访问域名填域名根即可，不要带桶名（应写成 https://' . $host . '）';
            return '直链返回 404：访问域名和对象路径对不上。' . $hint
                . '。CDN 刚绑定、域名还没生效时也会先 404，可以过几分钟再测一次。';
        }
        if ($code >= 500) {
            return '直链返回 HTTP ' . $code . '：CDN 或源站报错，先看服务商状态页。';
        }
        if (! $same) {
            if (str_starts_with(ltrim($body), '<')) {
                return '地址能打开，但返回的是网页：访问域名指向了网站首页或 CDN 的错误页，不是存储桶。';
            }
            return '地址能通，但拿回来的不是这张探针图：访问域名可能指向了别的桶或别的目录。';
        }
        if ($ct !== '' && ! str_starts_with(strtolower($ct), 'image/')) {
            return '能取回且内容一致，但 Content-Type 是 ' . $ct
                . '：浏览器会当附件下载、不会直接显示（对象没有扩展名，上传时必须显式带 Content-Type）。';
        }
        return '以游客身份取回，内容一致（HTTP ' . $code . '，' . $ms . ' ms，' . $size . ' B' . ($ct !== '' ? '，' . $ct : '') . '）';
    }

    /**
     * public_base 是否能和当前寻址方式对上。
     * 这是最容易配错的一处：path 风格必须把桶名写进访问域名，否则直链 404。
     */
    public function checkPublicBase(string $base): string
    {
        $base = rtrim(trim($base), '/');
        if ($base === '') {
            return '还没有填访问域名。公开图片要靠它拼直链，不填就只能走本机流量。';
        }
        if (! preg_match('#^https?://#i', $base)) {
            return '访问域名要写完整地址，例如 https://img.example.com';
        }
        $host = strtolower((string) parse_url($base, PHP_URL_HOST));
        $path = trim((string) parse_url($base, PHP_URL_PATH), '/');
        if ($this->addressing === 'path') {
            if ($this->bucket !== '' && ! str_contains($path, $this->bucket)) {
                return '当前用的是 path 寻址，访问域名里要带桶名，例如 https://img.example.com/' . $this->bucket;
            }
        } elseif ($this->bucket !== '' && str_starts_with($host, strtolower($this->bucket) . '.')) {
            return '当前用的是 vhost 寻址，访问域名不要带桶名，填域名根即可';
        }
        return '';
    }

    // ---------------- 内部 ----------------

    private const EMPTY_SHA = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /** 探针图：1×1 的合法 PNG（70 字节）。够小，但仍是真图片，能过任何图片校验 */
    private const PROBE_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /**
     * 匿名 GET：完全模拟访客的浏览器，不带 Authorization、不带任何自定义头。
     *
     * 不能用带签名的 get()：那样测的是「我拿着密钥能取到」，而真正要回答的问题是
     * 「不看密钥的人能不能取到」。两者结果可能完全相反。
     *
     * @return array{0:int,1:string,2:string,3:string} [HTTP 码, 响应体, Content-Type, 错误]
     */
    private function plainGet(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; NucTalk-LinkProbe/1.0)',
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $ct = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $err = (string) curl_error($ch);
        curl_close($ch);
        return [$code, is_string($body) ? $body : '', $ct, $err];
    }

    /**
     * 算出 scheme / host / 路径。
     * path 风格：https://端点/桶/key
     * vhost 风格：https://桶.端点/key
     */
    private function target(string $key): array
    {
        $u = parse_url($this->endpoint);
        if (! $u || empty($u['host'])) {
            throw new \RuntimeException('Endpoint 格式不对，应该像 https://s3.cn-east-1.qiniucs.com');
        }
        $scheme = $u['scheme'] ?? 'https';
        $host = (string) $u['host'];
        $port = isset($u['port']) ? (int) $u['port'] : 0;
        $basePath = rtrim((string) ($u['path'] ?? ''), '/');

        if ($this->addressing === 'vhost') {
            $host = $this->bucket . '.' . $host;
            $path = $basePath . '/' . $key;
        } else {
            $path = $basePath . '/' . $this->bucket . '/' . $key;
        }
        if ($port > 0 && ! (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80))) {
            $host .= ':' . $port;
        }
        // 逐段编码：key 目前是随机 hex，编码后不变；这道处理是为了将来允许带目录/中文名
        $path = implode('/', array_map('rawurlencode', explode('/', $path)));
        return [$scheme, $host, $path === '' ? '/' : $path];
    }

    /**
     * 生成 SigV4 的 Authorization 头。
     *
     * @param array<string,string> $headers 需要参与签名的附加头
     * @return array{authorization:string,amz_date:string}
     */
    private function sign(string $method, string $host, string $path, array $headers, string $payloadHash): array
    {
        $now = time();
        $amzDate = gmdate('Ymd\THis\Z', $now);
        $dateStamp = gmdate('Ymd', $now);

        $headers['host'] = $host;
        $headers['x-amz-date'] = $amzDate;

        // 头名小写后排序；值去掉首尾空白（S3 的规范要求）
        $canon = [];
        foreach ($headers as $k => $v) {
            $canon[strtolower($k)] = trim((string) $v);
        }
        ksort($canon);
        $canonicalHeaders = '';
        foreach ($canon as $k => $v) {
            $canonicalHeaders .= $k . ':' . $v . "\n";
        }
        $signedHeaders = implode(';', array_keys($canon));

        $canonicalRequest = implode("\n", [
            $method,
            $path,
            '', // 无查询串（本客户端不拼 query）
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $scope = $dateStamp . '/' . $this->region . '/s3/aws4_request';
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $scope,
            hash('sha256', $canonicalRequest),
        ]);

        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $this->secretKey, true);
        $kRegion = hash_hmac('sha256', $this->region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        return [
            'authorization' => 'AWS4-HMAC-SHA256 Credential=' . $this->accessKey . '/' . $scope
                . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature,
            'amz_date' => $amzDate,
        ];
    }

    /** 组装实际发出去的请求头 */
    private function headerLines(array $auth, array $headers, array $extra = []): array
    {
        $out = ['Authorization: ' . $auth['authorization'], 'x-amz-date: ' . $auth['amz_date']];
        foreach ($headers as $k => $v) {
            $out[] = $k . ': ' . $v;
        }
        foreach ($extra as $line) {
            $out[] = $line;
        }
        return $out;
    }

    /** 把 S3 的错误翻译成站长能看懂的一句话 */
    private static function why(int $code, string $err, string $body): string
    {
        if ($code === 0) {
            return '连不上：' . ($err !== '' ? $err : '网络不通或被主机拦截');
        }
        $detail = '';
        if ($body !== '') {
            if (preg_match('#<Code>(.*?)</Code>#s', $body, $m)) {
                $detail = $m[1];
            }
            if (preg_match('#<Message>(.*?)</Message>#s', $body, $m)) {
                $detail .= ($detail !== '' ? '：' : '') . $m[1];
            }
        }
        $hint = match (true) {
            $code === 403 => '密钥或权限不对（七牛还要确认 S3 兼容接口已开通）',
            $code === 404 => '桶不存在，或 Endpoint / 区域填错',
            $code === 405 => '该端点不允许这个方法，检查 Endpoint 是否填成了网页域名而不是 S3 端点',
            $code >= 500 => '服务端错误，稍后再试',
            default => '',
        };
        return 'HTTP ' . $code . ($detail !== '' ? '（' . $detail . '）' : '') . ($hint !== '' ? ' — ' . $hint : '');
    }
}
