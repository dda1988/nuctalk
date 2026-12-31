<?php

declare(strict_types=1);

namespace App;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

use Core\Schema;

/**
 * 版本更新检查 —— 后台「系统 → 更新与安装」用。
 *
 * 只做一件事：去 Gitee 看一眼本项目最新发行版是不是比当前程序新，
 * 新的就把说明和下载页链接摆出来，由站长自己决定要不要升级。
 *
 * 程序不会自动下载、不会自动覆盖文件——论坛跑在别人的虚拟主机上，
 * 自动更新是灾难。这里只负责「提醒」。
 *
 * 结果缓存 6 小时：后台每次进页面都打一次 Gitee 接口既慢又容易被限流，
 * 而且发版是低频事件，延迟半天知道完全够用。
 */
final class Update
{
    /** settings 里缓存检查结果的键 */
    public const KEY = 'update.check';

    /** Gitee 最新发行版接口 */
    private const API = 'https://gitee.com/api/v5/repos/nuctalk/nuctalk/releases/latest';

    /** 人看的发行版列表页（接口失败时的兜底入口） */
    public const PAGE = 'https://gitee.com/nuctalk/nuctalk/releases';

    /** 缓存有效期（秒） */
    private const TTL = 21600;

    /** 当前程序版本 */
    public static function current(): string
    {
        return defined('NUCTALK_VERSION') ? NUCTALK_VERSION : '0.0.0';
    }

    /**
     * 取检查结果。
     *
     * @param bool $force 忽略缓存，立刻重新请求
     * @return array{ok:bool,tag:string,version:string,name:string,body:string,url:string,at:int,error:string}
     */
    public static function check(bool $force = false): array
    {
        $cached = self::cached();
        if (! $force && $cached !== null && $cached['at'] + self::TTL > time()) {
            return $cached;
        }

        $fresh = self::fetch();
        if ($fresh['ok']) {
            Schema::saveSetting(self::KEY, (string) json_encode($fresh, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return $fresh;
        }

        // 请求失败：有旧结果就继续用旧的（至少知道上次看到的是哪版），但标记 ok=false
        if ($cached !== null) {
            $cached['ok'] = false;
            $cached['error'] = $fresh['error'];
            return $cached;
        }
        return $fresh;
    }

    /** 缓存里的原始结果；没有或坏掉就返回 null */
    private static function cached(): ?array
    {
        $raw = trim(Schema::setting(self::KEY, ''));
        if ($raw === '') {
            return null;
        }
        $a = json_decode($raw, true);
        if (! is_array($a) || ! isset($a['at'])) {
            return null;
        }
        return self::shape($a);
    }

    /** 去 Gitee 拉一次最新发行版 */
    private static function fetch(): array
    {
        $body = self::http(self::API);
        if ($body === null) {
            return self::shape(['ok' => false, 'error' => '连不上 Gitee，可能是服务器网络或防火墙限制']);
        }
        $d = json_decode($body, true);
        if (! is_array($d) || ! isset($d['tag_name'])) {
            return self::shape(['ok' => false, 'error' => 'Gitee 返回内容看不懂（可能被运营商劫持或接口变更）']);
        }

        $tag = (string) $d['tag_name'];
        return self::shape([
            'ok' => true,
            'tag' => $tag,
            'version' => self::clean($tag),
            'name' => (string) ($d['name'] ?? ''),
            'body' => (string) ($d['body'] ?? ''),
            // 下载页固定用官方仓库地址，不用接口返回的 html_url：
            // 万一本机 CA 缺失走到降级请求、响应被人动过手脚，按钮也不会指向别处。
            'url' => self::PAGE,
            'at' => time(),
        ]);
    }

    /** 统一字段，避免视图层到处 isset */
    private static function shape(array $a): array
    {
        return [
            'ok' => (bool) ($a['ok'] ?? false),
            'tag' => (string) ($a['tag'] ?? ''),
            'version' => (string) ($a['version'] ?? ''),
            'name' => (string) ($a['name'] ?? ''),
            'body' => (string) ($a['body'] ?? ''),
            'url' => (string) ($a['url'] ?? self::PAGE),
            'at' => (int) ($a['at'] ?? 0),
            'error' => (string) ($a['error'] ?? ''),
        ];
    }

    /** v1.0.4-beta → 1.0.4-beta */
    public static function clean(string $tag): string
    {
        return trim(preg_replace('/^[vV]\s*/', '', $tag));
    }

    /**
     * 有没有比当前程序更新的版本。
     * 只看数字段 + 预发布等级：1.0.4-beta < 1.0.4，1.0.3-beta < 1.0.4-beta。
     */
    public static function hasNew(?array $c = null): bool
    {
        $c = $c ?? self::check();
        if (! $c['ok'] || $c['version'] === '') {
            return false;
        }
        return self::compare($c['version'], self::current()) > 0;
    }

    /** a > b 返回 1，相等 0，小于 -1 */
    public static function compare(string $a, string $b): int
    {
        $pa = self::parts($a);
        $pb = self::parts($b);
        for ($i = 0; $i < 3; $i++) {
            if ($pa['n'][$i] !== $pb['n'][$i]) {
                return $pa['n'][$i] <=> $pb['n'][$i];
            }
        }
        return $pa['rank'] <=> $pb['rank'];
    }

    /** 拆成三段数字 + 预发布等级 */
    private static function parts(string $v): array
    {
        preg_match('/(\d+)\.(\d+)\.(\d+)/', $v, $m);
        $n = [
            (int) ($m[1] ?? 0),
            (int) ($m[2] ?? 0),
            (int) ($m[3] ?? 0),
        ];
        $tail = strtolower($v);
        $rank = 3; // 正式版
        if (str_contains($tail, 'alpha')) {
            $rank = 0;
        } elseif (str_contains($tail, 'beta')) {
            $rank = 1;
        } elseif (str_contains($tail, 'rc')) {
            $rank = 2;
        } elseif (preg_match('/dev|snapshot/i', $tail)) {
            $rank = 0;
        }
        return ['n' => $n, 'rank' => $rank];
    }

    /** 一个极简 GET：超时 4 秒，失败返回 null，不抛异常 */
    private static function http(string $url): ?string
    {
        $ua = 'NucTalk/' . self::current() . ' (+https://www.nuctalk.com)';
        if (function_exists('curl_init')) {
            $out = self::curl($url, $ua, true);
            // 有些虚拟主机（尤其 Windows 共享主机）没配 CA 证书包，严格校验必然失败。
            // 这里降级再试一次：只收版本号和说明，链接固定用官方仓库地址，风险可控。
            if ($out === null && self::sslTrouble()) {
                $out = self::curl($url, $ua, false);
            }
            return $out;
        }
        if (! ini_get('allow_url_fopen')) {
            return null;
        }
        $ctx = stream_context_create([
            'http' => ['timeout' => 4, 'header' => "User-Agent: {$ua}\r\nAccept: application/json\r\n"],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $out = @file_get_contents($url, false, $ctx);
        if ($out === false) {
            $loose = stream_context_create([
                'http' => ['timeout' => 4, 'header' => "User-Agent: {$ua}\r\nAccept: application/json\r\n"],
                'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
            ]);
            $out = @file_get_contents($url, false, $loose);
        }
        return $out === false ? null : $out;
    }

    /** 最近一次请求是不是证书问题（决定要不要降级重试） */
    private static function sslTrouble(): bool
    {
        return self::$lastSslError;
    }

    /** 上一次 curl 是否因证书校验失败 */
    private static bool $lastSslError = false;

    /** curl 一次；$verify=false 时不校验证书 */
    private static function curl(string $url, string $ua, bool $verify): ?string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_USERAGENT => $ua,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
        ]);
        $out = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = (string) curl_error($ch);
        curl_close($ch);
        self::$lastSslError = ($err !== '' && stripos($err, 'certificate') !== false);
        return ($out !== false && $code >= 200 && $code < 300) ? (string) $out : null;
    }
}
