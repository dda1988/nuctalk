<?php

declare(strict_types=1);

namespace S3Storage;


if (! defined('NUCTALK_ROOT')) {
    http_response_code(404);
    exit;
}

/**
 * SecretKey 的落库加密。
 *
 * 数据库会被备份、会被导出、有时还会被扔进代码仓库排查问题；
 * 访问密钥明文躺在 settings 表里是最容易被忽略的一处泄露。这里用站点密钥派生
 * AES-256-GCM 加一遍，后台只回显「已设置」，不回显原文。
 *
 * 换站点密钥（config.php 的 app.key）后旧密文解不开，这时必须重新填一次密钥 —— 
 * 所以解密失败要明确报出来，而不是悄悄当成空串（那样会表现为「配置看着都在，就是传不上去」）。
 */
final class Secrets
{
    private const PREFIX = 'gcm1:';

    public static function seal(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        if (! function_exists('openssl_encrypt')) {
            // 没有 openssl 只能退化为编码。不是加密，但至少不会让人误以为是明文策略
            return self::PREFIX . 'b64:' . base64_encode($plain);
        }
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ct === false) {
            return '';
        }
        return self::PREFIX . base64_encode($iv . $tag . $ct);
    }

    /** 解不开时返回空串：调用方按「没配密钥」处理，界面会提示重填 */
    public static function open(string $stored): string
    {
        if ($stored === '') {
            return '';
        }
        // 兼容：手写进库的明文密钥（没有前缀）直接用
        if (! str_starts_with($stored, self::PREFIX)) {
            return $stored;
        }
        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($raw === false) {
            return '';
        }
        if (str_starts_with($raw, 'b64:')) {
            // seal() 写的是 b64:<base64(明文)>，这里要再解一次码；直接返回会拿到 base64 文本
            $plain = base64_decode(substr($raw, 4), true);
            return $plain === false ? '' : $plain;
        }
        if (! function_exists('openssl_decrypt') || strlen($raw) < 29) {
            return '';
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ct = substr($raw, 28);
        $plain = openssl_decrypt($ct, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        return $plain === false ? '' : $plain;
    }

    public static function isSealed(string $stored): bool
    {
        return str_starts_with($stored, self::PREFIX);
    }

    private static function key(): string
    {
        $appKey = (string) ($GLOBALS['config']['app']['key'] ?? '');
        if ($appKey === '') {
            $appKey = 'nuctalk-fallback-key';
        }
        return hash('sha256', 'nuctalk.s3.secret|' . $appKey, true);
    }
}
