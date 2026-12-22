<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Env;
use App\Core\RateLimiter;
use App\Core\Request;

/** Giới hạn lượt hỏi trợ lý AI để không ai làm tăng chi phí mô hình ngoài ý muốn. */
final class AiQuota
{
    /**
     * Dùng một lượt hỏi của tài khoản hoặc của IP (khách chưa đăng nhập).
     *
     * @return array{message: string, retry_after: int}|null null nếu còn lượt
     */
    public static function take(?int $userId): ?array
    {
        $subject = $userId !== null ? 'user:' . $userId : 'ip:' . Request::clientIp();
        $wait = RateLimiter::hit('ai-min', $subject, 10, 60);
        if ($wait !== null) {
            return ['message' => 'Bạn hỏi hơi nhanh. Vui lòng ' . RateLimiter::waitText($wait) . '.', 'retry_after' => $wait];
        }

        $untilMidnight = max(1, strtotime('tomorrow') - time());
        $daily = $userId !== null ? Env::getInt('AI_USER_DAILY_LIMIT', 150) : Env::getInt('AI_GUEST_DAILY_LIMIT', 60);
        if (RateLimiter::hit('ai-day', $subject . date('|Y-m-d'), $daily, $untilMidnight) !== null) {
            return [
                'message' => 'Bạn đã dùng hết lượt hỏi trợ lý AI hôm nay. '
                    . ($userId === null ? 'Đăng nhập để có thêm lượt, hoặc đặt bàn trực tiếp ở trang Đặt bàn.' : 'Bạn vẫn đặt bàn được ở trang Đặt bàn.'),
                'retry_after' => $untilMidnight,
            ];
        }
        // Trần chung cho mọi khách chưa đăng nhập, phòng khi có người đổi IP liên tục.
        if ($userId === null && RateLimiter::hit('ai-guests', date('Y-m-d'), Env::getInt('AI_GUEST_TOTAL_DAILY_LIMIT', 1500), $untilMidnight) !== null) {
            return ['message' => 'Trợ lý AI đang quá tải hôm nay. Bạn đăng nhập để hỏi tiếp, hoặc đặt bàn ở trang Đặt bàn.', 'retry_after' => $untilMidnight];
        }
        return null;
    }
}
