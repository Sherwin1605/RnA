<?php

declare(strict_types=1);

namespace App\Core;

use Throwable;

/**
 * Bộ đếm theo khung thời gian, lưu trong bảng rate_limits vì các máy trên Vercel không chung bộ nhớ.
 * Bảng lỗi thì cho qua: giới hạn hỏng không được làm sập đăng nhập hay trợ lý AI.
 */
final class RateLimiter
{
    /** Đếm thêm một lượt. Trả null nếu còn trong giới hạn, ngược lại trả số giây phải chờ. */
    public static function hit(string $bucket, string $subject, int $limit, int $seconds): ?int
    {
        $now = time();
        try {
            $row = Database::fetchOne(
                'INSERT INTO rate_limits AS r (key, hits, reset_at) VALUES (%s, 1, %s)
                 ON CONFLICT (key) DO UPDATE SET
                    hits = CASE WHEN r.reset_at <= %s THEN 1 ELSE r.hits + 1 END,
                    reset_at = CASE WHEN r.reset_at <= %s THEN EXCLUDED.reset_at ELSE r.reset_at END
                 RETURNING hits, reset_at',
                [self::key($bucket, $subject), $now + $seconds, $now, $now],
            );
            if (random_int(1, 200) === 1) {
                Database::execute('DELETE FROM rate_limits WHERE reset_at <= %s', [$now]);
            }
        } catch (Throwable $e) {
            Logger::error('Rate limiter failed: ' . $e->getMessage());
            return null;
        }
        return $row !== null && (int) $row['hits'] > $limit ? max(1, (int) $row['reset_at'] - $now) : null;
    }

    /** Trả lại một lượt đã đếm (ví dụ lần đăng nhập đúng). */
    public static function refund(string $bucket, string $subject): void
    {
        self::quietly('UPDATE rate_limits SET hits = GREATEST(0, hits - 1) WHERE key = %s', [self::key($bucket, $subject)]);
    }

    public static function clear(string $bucket, string $subject): void
    {
        self::quietly('DELETE FROM rate_limits WHERE key = %s', [self::key($bucket, $subject)]);
    }

    public static function waitText(int $seconds): string
    {
        return $seconds < 60 ? 'thử lại sau ' . $seconds . ' giây' : 'thử lại sau ' . (int) ceil($seconds / 60) . ' phút';
    }

    private static function key(string $bucket, string $subject): string
    {
        return $bucket . ':' . hash('sha256', $subject);
    }

    private static function quietly(string $sql, array $params): void
    {
        try {
            Database::execute($sql, $params);
        } catch (Throwable $e) {
            Logger::error('Rate limiter failed: ' . $e->getMessage());
        }
    }
}
