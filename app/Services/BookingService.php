<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Quy tắc và thao tác ghi đặt bàn dùng chung cho form web và API,
 * cùng khung giờ và cách giữ bàn với Trợ lý AI (backend/harness_tools.py).
 */
final class BookingService
{
    public const OPEN_TIME = '10:00';
    public const LAST_START_TIME = '21:15';
    public const CLOSE_TIME = '22:00';
    public const MAX_DAYS_AHEAD = 180;
    public const MAX_PARTY_SIZE = 20;

    /**
     * Kiểm tra và chuẩn hoá dữ liệu đặt bàn từ form hoặc JSON.
     *
     * @param array<string, mixed> $data
     * @return array{errors: array<string, list<string>>, booking: array<string, mixed>}
     */
    public static function validate(array $data): array
    {
        $text = static fn (string $key): string => is_scalar($data[$key] ?? null) ? trim((string) $data[$key]) : '';
        $errors = [];

        $type = $text('reservation_type') ?: 'table';
        if (!in_array($type, ['table', 'party'], true)) {
            $errors['reservation_type'][] = 'Loại đặt không hợp lệ.';
        }

        $partySize = filter_var($text('party_size'), FILTER_VALIDATE_INT);
        if ($partySize === false || $partySize < 1 || $partySize > self::MAX_PARTY_SIZE) {
            $errors['party_size'][] = 'Số khách phải từ 1 đến ' . self::MAX_PARTY_SIZE . '.';
        }

        $now = new \DateTimeImmutable('now');
        $date = self::parseDate($text('reservation_date'));
        if ($date === null) {
            $errors['reservation_date'][] = 'Ngày đặt không hợp lệ.';
        } elseif ($date < $now->setTime(0, 0)) {
            $errors['reservation_date'][] = 'Ngày đặt không nằm trong quá khứ.';
        } elseif ($date > $now->setTime(0, 0)->modify('+' . self::MAX_DAYS_AHEAD . ' days')) {
            $errors['reservation_date'][] = 'Nhà hàng chỉ nhận đặt trước tối đa ' . self::MAX_DAYS_AHEAD . ' ngày.';
        }

        $start = self::parseTime($text('start_time'));
        $end = self::parseTime($text('end_time'));
        if ($start === null) {
            $errors['start_time'][] = 'Giờ bắt đầu không hợp lệ.';
        } elseif ($start < self::OPEN_TIME || $start > self::LAST_START_TIME) {
            $errors['start_time'][] = 'Nhà hàng nhận khách từ ' . self::OPEN_TIME . ' đến ' . self::LAST_START_TIME . '.';
        } elseif ($date !== null && $date->format('Y-m-d') === $now->format('Y-m-d') && $start <= $now->format('H:i')) {
            $errors['start_time'][] = 'Khung giờ ' . $start . ' hôm nay đã qua, vui lòng chọn giờ muộn hơn.';
        }
        if ($end === null) {
            $errors['end_time'][] = 'Giờ kết thúc không hợp lệ.';
        } elseif ($start !== null && $end <= $start) {
            $errors['end_time'][] = 'Giờ kết thúc phải sau giờ bắt đầu.';
        } elseif ($end > self::CLOSE_TIME) {
            $errors['end_time'][] = 'Nhà hàng đóng cửa lúc ' . self::CLOSE_TIME . '.';
        }

        $tableIds = array_filter((array) ($data['table_ids'] ?? []), 'is_numeric');

        return [
            'errors' => $errors,
            'booking' => [
                'type' => $type,
                'party_size' => (int) $partySize,
                'date' => $date?->format('Y-m-d') ?? '',
                'start' => ($start ?? '00:00') . ':00',
                'end' => ($end ?? '00:00') . ':00',
                'zone_id' => (int) $text('zone_id') ?: null,
                'table_ids' => array_values(array_unique(array_map('intval', $tableIds))),
                'special_requests' => $text('special_requests') !== '' ? $text('special_requests') : null,
            ],
        ];
    }

    /**
     * Ghi đơn đặt bàn đã qua validate(). Khoá danh sách bàn trong giao dịch nên hai khách
     * bấm cùng lúc không thể nhận cùng một bàn.
     *
     * @param array<string, mixed> $booking
     * @return array{id: int, code: string, deposit: float}
     * @throws BookingException
     */
    public static function create(int $customerId, int $userId, array $booking): array
    {
        return Database::transaction(static function () use ($customerId, $userId, $booking): array {
            $tables = Database::fetchAll('SELECT id, table_no, capacity, zone_id FROM tables WHERE is_active = 1 ORDER BY id FOR UPDATE');
            $busy = self::busyTableIds($booking['date'], $booking['start'], $booking['end'], $userId);
            $tableIds = $booking['table_ids'] !== []
                ? self::checkChosenTables($tables, $busy, $booking['table_ids'], $booking['party_size'])
                : self::autoSelectTables($tables, $busy, $booking['party_size']);

            $deposit = self::depositFor($booking['party_size'], $booking['type']);
            $code = self::uniqueCode();
            Database::execute(
                'INSERT INTO reservations (code, customer_id, staff_id, reservation_type, title, party_size,
                    reservation_date, start_time, end_time, zone_id, special_requests, deposit_amount, deposit_paid, status, created_by)
                 VALUES (%s, %s, NULL, %s, %s, %s, %s, %s, %s, %s, %s, %s, 0, %s, %s)',
                [
                    $code, $customerId, $booking['type'], 'Đặt bàn/tiệc trực tuyến', $booking['party_size'],
                    $booking['date'], $booking['start'], $booking['end'], $booking['zone_id'], $booking['special_requests'],
                    $deposit, 'pending', $userId,
                ],
            );
            $reservationId = (int) Database::lastId();
            foreach ($tableIds as $tableId) {
                Database::execute('INSERT INTO reservation_tables (reservation_id, table_id) VALUES (%s, %s)', [$reservationId, $tableId]);
            }

            if ($deposit > 0) {
                $invoice = PaymentService::createDepositInvoice($reservationId, $deposit, 'sepay');
                Database::execute(
                    'INSERT INTO payments (invoice_id, reservation_id, provider, provider_reference, amount, method, status)
                     VALUES (%s, %s, %s, %s, %s, %s, %s)',
                    [$invoice['id'], $reservationId, 'sepay', 'PEND' . date('ymd') . strtoupper(bin2hex(random_bytes(3))), $deposit, 'sepay', 'pending'],
                );
            }
            Database::execute(
                'INSERT INTO notifications (user_id, reservation_id, channel, subject, body, status)
                 VALUES (%s, %s, %s, %s, %s, %s)',
                [$userId, $reservationId, 'in_app', 'Yêu cầu đặt bàn/tiệc', 'Hệ thống đã nhận yêu cầu của bạn. Chúng tôi sẽ xác nhận sớm.', 'pending'],
            );

            return ['id' => $reservationId, 'code' => $code, 'deposit' => $deposit];
        });
    }

    /**
     * Bàn đã có khách, hoặc đang được Trợ lý AI giữ cho yêu cầu chờ cọc/chờ duyệt của người khác.
     *
     * @return list<int>
     */
    public static function busyTableIds(string $date, string $start, string $end, int $holderUserId = 0): array
    {
        $rows = Database::fetchAll(
            "SELECT rt.table_id FROM reservation_tables rt
             JOIN reservations r ON r.id = rt.reservation_id
             WHERE r.reservation_date = %s AND r.status NOT IN ('cancelled', 'no_show')
               AND r.start_time < %s AND r.end_time > %s
             UNION
             SELECT tid.value::int FROM ai_action_requests a
             CROSS JOIN LATERAL jsonb_array_elements_text(COALESCE(a.payload->'table_ids', '[]'::jsonb)) AS tid(value)
             WHERE a.action_type = 'create_booking'
               AND ((a.status IN ('awaiting_payment', 'awaiting_admin_approval') AND a.expires_at > NOW())
                    OR (a.status = 'awaiting_admin_approval' AND a.paid_amount > 0))
               AND a.payload->>'reservation_date' = %s
               AND (a.payload->>'start_time')::time < %s::time
               AND (a.payload->>'end_time')::time > %s::time
               AND a.user_id <> %s",
            [$date, $end, $start, $date, $end, $start, $holderUserId],
        );

        return array_map(static fn (array $row): int => (int) $row['table_id'], $rows);
    }

    /**
     * @param list<array<string, mixed>> $tables
     * @param list<int> $busy
     * @param list<int> $chosen
     * @return list<int>
     */
    private static function checkChosenTables(array $tables, array $busy, array $chosen, int $partySize): array
    {
        $byId = array_column($tables, null, 'id');
        $capacities = [];
        $taken = [];
        foreach ($chosen as $id) {
            if (!isset($byId[$id])) {
                throw BookingException::invalid('Bàn đã chọn không còn phục vụ, vui lòng chọn bàn khác.');
            }
            $capacities[] = (int) $byId[$id]['capacity'];
            if (in_array($id, $busy, true)) {
                $taken[] = (string) $byId[$id]['table_no'];
            }
        }
        if ($taken !== []) {
            throw BookingException::conflict('Bàn ' . implode(', ', $taken) . ' đã có khách trong khung giờ này, vui lòng chọn bàn hoặc giờ khác.');
        }
        $total = array_sum($capacities);
        if ($total < $partySize) {
            throw BookingException::invalid('Bàn đã chọn chỉ có ' . $total . ' chỗ, không đủ cho ' . $partySize . ' khách.');
        }
        // Mỗi bàn phải cần thiết: bỏ bàn nhỏ nhất mà vẫn đủ chỗ nghĩa là khách đang giữ thừa bàn.
        if (count($capacities) > 1 && $total - min($capacities) >= $partySize) {
            throw BookingException::invalid('Bạn đang chọn nhiều bàn hơn cần thiết cho ' . $partySize . ' khách, vui lòng bỏ bớt bàn.');
        }

        return $chosen;
    }

    /**
     * Bàn nhỏ nhất vừa đủ; nếu không có thì ghép các bàn trống theo khu vực.
     *
     * @param list<array<string, mixed>> $tables
     * @param list<int> $busy
     * @return list<int>
     */
    private static function autoSelectTables(array $tables, array $busy, int $partySize): array
    {
        $free = array_values(array_filter($tables, static fn (array $t): bool => !in_array((int) $t['id'], $busy, true)));

        $single = array_filter($free, static fn (array $t): bool => (int) $t['capacity'] >= $partySize);
        usort($single, static fn (array $a, array $b): int => [(int) $a['capacity'], $a['table_no']] <=> [(int) $b['capacity'], $b['table_no']]);
        if ($single !== []) {
            return [(int) $single[0]['id']];
        }

        usort($free, static fn (array $a, array $b): int => [(int) $a['zone_id'], -(int) $a['capacity'], $a['table_no']] <=> [(int) $b['zone_id'], -(int) $b['capacity'], $b['table_no']]);
        $selected = [];
        $seats = 0;
        foreach ($free as $table) {
            $selected[] = (int) $table['id'];
            $seats += (int) $table['capacity'];
            if ($seats >= $partySize) {
                return $selected;
            }
        }
        throw BookingException::conflict('Không còn bàn phù hợp cho khung giờ này, vui lòng chọn giờ khác.');
    }

    private static function depositFor(int $partySize, string $type): float
    {
        // Tiệc hoặc từ 6 khách: cọc 40.000 ₫/khách, tối thiểu 200.000 ₫, tối đa 500.000 ₫.
        if ($type === 'party' || $partySize >= 6) {
            return (float) min(500000, max(200000, $partySize * 40000));
        }
        return 0.0;
    }

    private static function uniqueCode(): string
    {
        do {
            $code = 'RB' . date('ymd') . strtoupper(bin2hex(random_bytes(3)));
        } while (Database::fetchOne('SELECT id FROM reservations WHERE code = %s', [$code]) !== null);
        return $code;
    }

    public static function parseDate(string $value): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    /** Giờ dạng H:i hoặc HH:MM, trả về HH:MM. */
    public static function parseTime(string $value): ?string
    {
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($value), $m) !== 1) {
            return null;
        }
        return str_pad($m[1], 2, '0', STR_PAD_LEFT) . ':' . $m[2];
    }
}
