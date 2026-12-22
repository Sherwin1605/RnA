<?php

declare(strict_types=1);

namespace App\Services;

/** Lỗi nghiệp vụ của đơn hàng; thông báo viết cho nhân viên đọc. */
final class OrderException extends \RuntimeException
{
    public function __construct(string $message, public readonly ?int $openOrderId = null)
    {
        parent::__construct($message);
    }
}
