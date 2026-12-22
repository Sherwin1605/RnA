<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Lỗi không lường trước: ghi chi tiết vào nhật ký, khách chỉ thấy trang thông báo chung.
 */
final class ErrorHandler
{
    public static function register(): void
    {
        set_exception_handler(static function (\Throwable $e): void {
            Logger::error('Unhandled ' . $e::class . ': ' . $e->getMessage(), [
                'at' => $e->getFile() . ':' . $e->getLine(),
                'path' => parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH),
                'trace' => $e->getTraceAsString(),
            ]);
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            if (!headers_sent()) {
                header('Cache-Control: private, no-store, max-age=0');
            }
            $message = 'Hệ thống đang gặp sự cố tạm thời. Vui lòng thử lại sau ít phút.';
            if (str_starts_with((string) ($_SERVER['REQUEST_URI'] ?? ''), '/api/')) {
                Response::json(['success' => false, 'error' => $message], 500);
            }
            Response::abort(500, $message);
        });
    }
}
