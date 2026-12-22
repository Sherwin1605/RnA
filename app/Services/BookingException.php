<?php

declare(strict_types=1);

namespace App\Services;

/** Lý do từ chối đặt bàn, đọc được cho khách. Mã 422: dữ liệu chưa hợp lệ; 409: bàn vừa có người khác lấy. */
final class BookingException extends \RuntimeException
{
    public static function invalid(string $message): self
    {
        return new self($message, 422);
    }

    public static function conflict(string $message): self
    {
        return new self($message, 409);
    }
}
