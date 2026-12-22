<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Chặn dò mật khẩu trong 15 phút: 5 lần cho một email từ một IP, 30 lần cho một IP (dò nhiều email),
 * 50 lần cho một email từ mọi IP. Ngưỡng cuối để cao để người khác khó cố tình khóa tài khoản của khách.
 */
final class LoginThrottle
{
    private const WINDOW = 900;

    public static function check(string $email): void
    {
        $ip = Request::clientIp();
        // Đếm trước khi so mật khẩu để nhiều yêu cầu gửi cùng lúc không lọt qua giới hạn.
        $waits = array_filter([
            RateLimiter::hit('login-pair', $email . '|' . $ip, 5, self::WINDOW),
            RateLimiter::hit('login-ip', $ip, 30, self::WINDOW),
            RateLimiter::hit('login-email', $email, 50, self::WINDOW),
        ]);
        if ($waits !== []) {
            throw new TooManyAttempts(max($waits));
        }
    }

    public static function succeeded(string $email): void
    {
        $ip = Request::clientIp();
        RateLimiter::clear('login-pair', $email . '|' . $ip);
        RateLimiter::refund('login-ip', $ip);
        RateLimiter::refund('login-email', $email);
    }
}
