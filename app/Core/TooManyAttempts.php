<?php

declare(strict_types=1);

namespace App\Core;

final class TooManyAttempts extends \RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('Đăng nhập sai quá nhiều lần. Vui lòng ' . RateLimiter::waitText($retryAfter) . '.');
    }
}
