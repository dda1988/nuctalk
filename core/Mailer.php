<?php

declare(strict_types=1);

namespace Core;


if (! defined('NUCTALK_ROOT')) {
    // 直接访问内部文件：统一 404，不执行也不暴露路径
    http_response_code(404);
    exit;
}

/**
 * 极简 SMTP 邮件发送（零依赖，不引 composer 库）。
 *
 * 用途：找回密码、注册验证等系统通知。
 * 两种发送方式，按后台「站点设置 → 发件邮箱」自动选择：
 *   1) 填了 SMTP 主机 → 走 SMTP（推荐，成功率最高，支持 SSL / STARTTLS）
 *   2) 主机留空但开启邮件 → 走服务器自带的 PHP mail()（需要主机装了 sendmail/Postfix）
 *
 * 返回 [是否成功, 错误信息]，错误信息是给人看的，会直接显示在后台。
 */
final class Mailer
{
    /** 上次失败的细节，便于后台显示 */
    public static string $lastError = '';

    public static function enabled(): bool
    {
        return Schema::setting('mail.enabled', '0') === '1';
    }

    public static function configured(): bool
    {
        return self::enabled()
            && (Schema::setting('mail.host', '') !== '' || Schema::setting('mail.from', '') !== '');
    }

    /** 发一封 HTML 邮件 */
    public static function send(string $to, string $subject, string $html, string $text = ''): array
    {
        self::$lastError = '';
        $to = trim($to);
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return [false, '收件地址格式不正确'];
        }
        if (! self::enabled()) {
            return [false, '邮件服务未开启（站点设置 → 发件邮箱）'];
        }

        $from = trim(Schema::setting('mail.from', ''));
        if (! filter_var($from, FILTER_VALIDATE_EMAIL)) {
            return [false, '发件人邮箱未填写或格式不正确'];
        }
        $fromName = trim(Schema::setting('mail.from_name', '')) ?: Schema::setting('site.name', 'NucTalk');
        $host = trim(Schema::setting('mail.host', ''));

        // 没有 SMTP 主机时退回 PHP mail()
        if ($host === '') {
            return self::viaMailFunction($to, $subject, $html, $text, $from, $fromName);
        }

        $port = (int) (Schema::setting('mail.port', '465') ?: 465);
        $secure = strtolower(Schema::setting('mail.secure', 'ssl'));
        $user = (string) Schema::setting('mail.user', '');
        $pass = (string) Schema::setting('mail.pass', '');

        $prefix = $secure === 'ssl' ? 'ssl://' : 'tcp://';
        $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]]);
        $fp = @stream_socket_client($prefix . $host . ':' . $port, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $ctx);
        if (! $fp) {
            return [false, '连接 SMTP 服务器失败：' . ($errstr !== '' ? $errstr : ('错误码 ' . $errno))];
        }
        stream_set_timeout($fp, 12);

        $say = static function (string $cmd) use ($fp): void {
            fwrite($fp, $cmd . "\r\n");
        };
        $expect = static function (array $codes) use ($fp): array {
            $line = '';
            $data = '';
            // SMTP 多行响应以「三位码-」继续，以「三位码 空格」结束
            while (($line = fgets($fp, 1024)) !== false) {
                $data .= $line;
                if (strlen($line) < 4 || $line[3] !== '-') {
                    break;
                }
            }
            $code = (int) substr(trim($data), 0, 3);
            return [in_array($code, $codes, true), $code, trim($data)];
        };

        [$ok, , $banner] = $expect([220]);
        if (! $ok) {
            fclose($fp);
            return [false, 'SMTP 握手失败：' . $banner];
        }
        $ehloHost = parse_url(Util::url(''), PHP_URL_HOST) ?: 'localhost';
        $say('EHLO ' . $ehloHost);
        [$ok, , $resp] = $expect([250]);
        if (! $ok) {
            $say('HELO ' . $ehloHost);
            [$ok, , $resp] = $expect([250]);
            if (! $ok) {
                fclose($fp);
                return [false, 'SMTP EHLO 被拒：' . $resp];
            }
        }

        // STARTTLS：明文连接升级成加密连接，再重新 EHLO
        if ($secure === 'tls') {
            $say('STARTTLS');
            [$ok, , $resp] = $expect([220]);
            if (! $ok) {
                fclose($fp);
                return [false, 'STARTTLS 被拒：' . $resp];
            }
            if (! @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                fclose($fp);
                return [false, 'TLS 加密握手失败，可尝试改用 465 + SSL'];
            }
            $say('EHLO ' . $ehloHost);
            $expect([250]);
        }

        if ($user !== '') {
            $say('AUTH LOGIN');
            [$ok, , $resp] = $expect([334]);
            if (! $ok) {
                fclose($fp);
                return [false, 'SMTP 不支持 AUTH LOGIN：' . $resp];
            }
            $say(base64_encode($user));
            $expect([334]);
            $say(base64_encode($pass));
            [$ok, , $resp] = $expect([235]);
            if (! $ok) {
                fclose($fp);
                return [false, 'SMTP 认证失败，请检查账号或授权码：' . $resp];
            }
        }

        $say('MAIL FROM:<' . $from . '>');
        [$ok, , $resp] = $expect([250]);
        if (! $ok) {
            fclose($fp);
            return [false, '发件人被拒：' . $resp];
        }
        $say('RCPT TO:<' . $to . '>');
        [$ok, , $resp] = $expect([250, 251]);
        if (! $ok) {
            fclose($fp);
            return [false, '收件人被拒：' . $resp];
        }
        $say('DATA');
        [$ok, , $resp] = $expect([354]);
        if (! $ok) {
            fclose($fp);
            return [false, 'DATA 被拒：' . $resp];
        }

        $body = self::buildMessage($to, $subject, $html, $text, $from, $fromName);
        // 逐行发送，行首的点要转义，最后单独一行一个点结束
        foreach (explode("\r\n", $body) as $line) {
            if ($line !== '' && $line[0] === '.') {
                $line = '.' . $line;
            }
            fwrite($fp, $line . "\r\n");
        }
        fwrite($fp, ".\r\n");
        [$ok, , $resp] = $expect([250]);
        $say('QUIT');
        fclose($fp);
        if (! $ok) {
            return [false, '服务器拒收：' . $resp];
        }
        return [true, ''];
    }

    /** 用主机自带 MTA 发送，作为没有 SMTP 时的兜底 */
    private static function viaMailFunction(string $to, string $subject, string $html, string $text, string $from, string $fromName): array
    {
        if (! function_exists('mail')) {
            return [false, '服务器禁用了 mail()，请配置 SMTP'];
        }
        $body = trim($text) !== ''
            ? $text
            : trim(preg_replace('/\s+/u', ' ', strip_tags(str_replace(['<br>', '</p>'], "\n", $html))) ?? '');
        $headers = [
            'From: ' . self::encodeName($fromName) . ' <' . $from . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];
        $ok = @mail($to, self::encodeSubject($subject), chunk_split(base64_encode($body)), implode("\r\n", $headers));
        if (! $ok) {
            return [false, 'mail() 发送失败，请改用 SMTP'];
        }
        return [true, ''];
    }

    /** 拼完整 MIME 报文 */
    private static function buildMessage(string $to, string $subject, string $html, string $text, string $from, string $fromName): string
    {
        $boundary = 'nt_' . bin2hex(random_bytes(8));
        $text = trim($text) !== '' ? $text : trim(strip_tags(str_replace(['<br>', '</p>', '</div>'], "\n", $html)));
        $plain = chunk_split(base64_encode($text));
        $rich = chunk_split(base64_encode($html));

        $head = [
            'Date: ' . date('r'),
            'From: ' . self::encodeName($fromName) . ' <' . $from . '>',
            'To: <' . $to . '>',
            'Subject: ' . self::encodeSubject($subject),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . (parse_url(Util::url(''), PHP_URL_HOST) ?: 'localhost') . '>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];
        $msg = implode("\r\n", $head) . "\r\n\r\n";
        $msg .= '--' . $boundary . "\r\n";
        $msg .= "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $plain;
        $msg .= '--' . $boundary . "\r\n";
        $msg .= "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $rich;
        $msg .= '--' . $boundary . "--\r\n";
        return $msg;
    }

    /** 中文主题必须走 RFC2047 编码，否则多数邮箱会显示乱码 */
    private static function encodeSubject(string $subject): string
    {
        return '=?UTF-8?B?' . base64_encode($subject) . '?=';
    }

    private static function encodeName(string $name): string
    {
        $name = str_replace(['"', "\r", "\n"], '', $name);
        return preg_match('/[^\x20-\x7e]/', $name) ? self::encodeSubject($name) : '"' . $name . '"';
    }

    /** 后台「发送测试邮件」用：返回 [bool, 提示文案] */
    public static function test(string $to): array
    {
        $site = Schema::setting('site.name', 'NucTalk');
        $html = '<div style="font-family:-apple-system,Segoe UI,Helvetica,Arial,sans-serif;font-size:14px;line-height:1.7;color:#222">'
            . '<p>这是一封来自 <b>' . Util::e($site) . '</b> 的测试邮件。</p>'
            . '<p>收到它说明 SMTP 配置可用，找回密码等功能可以正常发信。</p>'
            . '<p style="color:#888;font-size:12px">发送时间：' . date('Y-m-d H:i:s') . '</p></div>';
        [$ok, $err] = self::send($to, '【' . $site . '】邮件配置测试', $html, '这是一封测试邮件，说明 SMTP 配置可用。');
        return $ok ? [true, '测试邮件已发送到 ' . $to] : [false, '发送失败：' . $err];
    }
}
