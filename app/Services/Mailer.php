<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Env;
use App\Core\Logger;

/**
 * Gửi thư văn bản qua SMTP (ví dụ Gmail với mật khẩu ứng dụng). Cấu hình: SMTP_HOST, SMTP_PORT,
 * SMTP_USER, SMTP_PASS, MAIL_FROM. Thiếu cấu hình thì enabled() là false và nơi gọi phải có cách khác.
 */
final class Mailer
{
    public static function enabled(): bool
    {
        return Env::get('SMTP_HOST') !== null && self::from() !== null;
    }

    public static function send(string $to, string $subject, string $text): bool
    {
        $from = self::from();
        if (!self::enabled() || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        $host = (string) Env::get('SMTP_HOST');
        $port = Env::getInt('SMTP_PORT', 465);
        $message = implode("\r\n", [
            'Date: ' . date('r'),
            'From: =?UTF-8?B?' . base64_encode('Nhà hàng R&A') . '?= <' . $from . '>',
            'To: <' . $to . '>',
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . substr((string) strrchr($from, '@'), 1) . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            rtrim(chunk_split(base64_encode($text))),
            '',
        ]);

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $message);
        rewind($stream);
        $ch = curl_init(($port === 465 ? 'smtps://' : 'smtp://') . $host . ':' . $port);
        curl_setopt_array($ch, [
            CURLOPT_MAIL_FROM => '<' . $from . '>',
            CURLOPT_MAIL_RCPT => ['<' . $to . '>'],
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILE => $stream,
            CURLOPT_INFILESIZE => strlen($message),
            // Bắt buộc mã hóa, trừ máy chủ thư chạy ngay trên máy này.
            CURLOPT_USE_SSL => in_array($host, ['127.0.0.1', 'localhost'], true) ? CURLUSESSL_TRY : CURLUSESSL_ALL,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_RETURNTRANSFER => true,
        ]);
        if (Env::get('SMTP_USER') !== null) {
            curl_setopt($ch, CURLOPT_USERNAME, (string) Env::get('SMTP_USER'));
            curl_setopt($ch, CURLOPT_PASSWORD, (string) Env::get('SMTP_PASS', ''));
        }
        $ok = curl_exec($ch) !== false;
        if (!$ok) {
            Logger::error('Mail failed: ' . curl_error($ch));
        }
        curl_close($ch);
        fclose($stream);
        return $ok;
    }

    private static function from(): ?string
    {
        $from = Env::get('MAIL_FROM') ?? Env::get('SMTP_USER');
        return $from !== null && filter_var($from, FILTER_VALIDATE_EMAIL) !== false ? $from : null;
    }
}
