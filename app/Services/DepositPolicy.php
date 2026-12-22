<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Biểu phí đặt cọc của nhà hàng. Trợ lý AI tính cùng công thức trong
 * backend/guardrails.py (calculate_deposit_quote); kiểm thử TCS-25 so hai bên,
 * nên sửa một nơi thì phải sửa cả nơi kia.
 */
final class DepositPolicy
{
    /**
     * @return array{amount: float, breakdown: list<array{label: string, amount: int}>}
     */
    public static function quote(string $type, int $partySize, string $date, string $start, string $zoneName = '', float $comboPrice = 0.0): array
    {
        $day = BookingService::parseDate($date);
        $isWeekend = $day !== null && (int) $day->format('N') >= 5; // Thứ 6, Thứ 7, Chủ nhật
        $time = substr($start, 0, 5);
        $isPeak = $isWeekend && $time >= '18:00' && $time <= '20:30';

        $deposit = 0;
        $breakdown = [];
        $add = static function (string $label, int $amount) use (&$deposit, &$breakdown): void {
            $deposit += $amount;
            $breakdown[] = ['label' => $label, 'amount' => $amount];
        };

        if ($type === 'party' || $partySize >= 6) {
            $add('Cọc cơ bản: ' . $partySize . ' khách × 40.000 ₫, từ 200.000 ₫ đến 500.000 ₫', min(500000, max(200000, $partySize * 40000)));
            if ($isPeak) {
                $add('Giữ chỗ tối cuối tuần (thứ 6 đến Chủ nhật, 18:00–20:30)', 100000);
            }
        } elseif ($isPeak && $partySize >= 4) {
            $add('Giữ bàn tối cuối tuần cho 4–5 khách (thứ 6 đến Chủ nhật, 18:00–20:30)', 100000);
        }

        if (self::isVipZone($zoneName) && $deposit < 500000) {
            $add('Mức cọc tối thiểu của Phòng VIP là 500.000 ₫', 500000 - $deposit);
        }

        if ($comboPrice > 0) {
            $comboDeposit = (int) min(1000000, round($comboPrice * 0.2, -3, PHP_ROUND_HALF_EVEN));
            if ($comboDeposit > $deposit) {
                $add('Điều chỉnh theo 20% giá combo đặt trước', $comboDeposit - $deposit);
            }
        }

        return ['amount' => (float) $deposit, 'breakdown' => $breakdown];
    }

    public static function isVipZone(string $zoneName): bool
    {
        return preg_match('/vip|private|phòng\s*(?:riêng|kín)|phong\s*(?:rieng|kin)/iu', $zoneName) === 1;
    }
}
