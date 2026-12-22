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

        $combo = null;
        $comboCode = $text('combo_code');
        if ($comboCode !== '') {
            $combo = Database::fetchOne('SELECT code, name, price FROM combos WHERE UPPER(code) = UPPER(%s) AND is_active = 1', [$comboCode]);
            if ($combo === null) {
                $errors['combo_code'][] = 'Combo đã chọn không còn phục vụ, vui lòng chọn combo khác.';
            } else {
                $type = 'party'; // Đặt trước combo là đặt tiệc, giống Trợ lý AI.
            }
        }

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
                'combo' => $combo,
                'special_requests' => self::withComboNote($text('special_requests'), $combo),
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
            Database::fetchAll('SELECT id FROM tables WHERE is_active = 1 ORDER BY id FOR UPDATE');
            ['table_ids' => $tableIds, 'zone_id' => $zoneId, 'deposit' => $quote] = self::plan($userId, $booking);
            $deposit = $quote['amount'];
            $code = self::uniqueCode();
            Database::execute(
                'INSERT INTO reservations (code, customer_id, staff_id, reservation_type, title, party_size,
                    reservation_date, start_time, end_time, zone_id, special_requests, deposit_amount, deposit_paid, status, created_by)
                 VALUES (%s, %s, NULL, %s, %s, %s, %s, %s, %s, %s, %s, %s, 0, %s, %s)',
                [
                    $code, $customerId, $booking['type'], 'Đặt bàn/tiệc trực tuyến', $booking['party_size'],
                    $booking['date'], $booking['start'], $booking['end'], $zoneId, $booking['special_requests'],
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
     * Chọn bàn và tính cọc cho đơn đã qua validate(). Form dùng để báo giá trước khi gửi,
     * create() dùng để ghi đơn, nên số tiền khách thấy và số tiền ghi là một.
     *
     * @param array<string, mixed> $booking
     * @return array{table_ids: list<int>, zone_id: ?int, deposit: array{amount: float, breakdown: list<array{label: string, amount: int}>}}
     * @throws BookingException
     */
    public static function plan(int $userId, array $booking): array
    {
        $tables = Database::fetchAll(
            "SELECT t.id, t.table_no, t.capacity, t.zone_id, COALESCE(z.name, '') AS zone_name
             FROM tables t LEFT JOIN zones z ON z.id = t.zone_id WHERE t.is_active = 1 ORDER BY t.id",
        );
        $busy = self::busyTableIds($booking['date'], $booking['start'], $booking['end'], $userId);
        $tableIds = $booking['table_ids'] !== []
            ? self::checkChosenTables($tables, $busy, $booking['table_ids'], $booking['party_size'])
            : self::autoSelectTables($tables, $busy, $booking['party_size'], $booking['zone_id']);

        $picked = array_values(array_filter($tables, static fn (array $t): bool => in_array((int) $t['id'], $tableIds, true)));
        $zoneIds = array_unique(array_map(static fn (array $t): int => (int) $t['zone_id'], $picked));

        return [
            'table_ids' => $tableIds,
            'zone_id' => count($zoneIds) === 1 ? (reset($zoneIds) ?: null) : null,
            'deposit' => DepositPolicy::quote(
                $booking['type'],
                $booking['party_size'],
                $booking['date'],
                $booking['start'],
                implode(' ', array_column($picked, 'zone_name')),
                (float) ($booking['combo']['price'] ?? 0),
            ),
        ];
    }

    /**
     * Khách hủy đơn. Đơn chưa đóng cọc hủy ngay; đơn đã đóng cọc chuyển quản lý duyệt hoàn tiền
     * ở trang Duyệt đặt bàn AI, giống khi khách hủy qua Trợ lý AI.
     *
     * @return string 'cancelled' hoặc 'awaiting_approval'
     * @throws BookingException
     */
    public static function cancel(int $reservationId, int $userId, string $reason): string
    {
        return Database::transaction(static function () use ($reservationId, $userId, $reason): string {
            // Khoá đơn để tiền cọc vừa về và lệnh hủy không ghi chồng lên nhau.
            $row = Database::fetchOne('SELECT * FROM reservations WHERE id = %s FOR UPDATE', [$reservationId]);
            if ($row === null || !in_array($row['status'], ['pending', 'confirmed'], true)) {
                throw BookingException::conflict('Chỉ có thể hủy đặt bàn/tiệc ở trạng thái chờ hoặc đã xác nhận.');
            }

            $paid = (float) $row['deposit_paid'];
            if ($paid <= 0) {
                Database::execute('UPDATE reservations SET status = %s, cancel_reason = %s WHERE id = %s', ['cancelled', $reason, $reservationId]);
                self::notify($userId, $reservationId, 'Hủy đặt bàn/tiệc', 'Yêu cầu hủy đã được ghi nhận.');
                return 'cancelled';
            }

            if (self::hasPendingCancel($reservationId)) {
                return 'awaiting_approval';
            }
            $zone = Database::fetchValue('SELECT name FROM zones WHERE id = %s', [$row['zone_id']], 'Linh hoạt');
            Database::execute(
                "INSERT INTO ai_action_requests (action_code, user_id, customer_id, action_type, permission_tier, status,
                    requires_admin_approval, guardrail_reasons, payload, deposit_amount, paid_amount, expires_at)
                 VALUES (%s, %s, %s, 'cancel_booking', 'hitl_admin_write', 'awaiting_admin_approval', 1, %s, %s, %s, %s, NOW() + INTERVAL '24 hours')",
                [
                    'AIACT' . date('ymd') . strtoupper(bin2hex(random_bytes(3))), $userId, (int) $row['customer_id'],
                    json_encode([[
                        'code' => 'paid_booking_cancellation',
                        'label' => 'Hoàn/bảo lưu cọc ' . number_format($paid, 0, ',', '.') . ' ₫',
                        'detail' => 'Đơn đã thanh toán tiền cọc cần Quản lý xác nhận hoàn cọc hoặc bảo lưu theo chính sách.',
                    ]], JSON_UNESCAPED_UNICODE),
                    json_encode([
                        'reservation_id' => $reservationId,
                        'reservation_code' => (string) $row['code'],
                        'reservation_date' => (string) $row['reservation_date'],
                        'start_time' => substr((string) $row['start_time'], 0, 5),
                        'party_size' => (int) $row['party_size'],
                        'zone_name' => (string) $zone,
                        'deposit_paid' => (int) round($paid),
                        'cancel_reason' => $reason,
                    ], JSON_UNESCAPED_UNICODE),
                    $row['deposit_amount'], $paid,
                ],
            );
            self::notify($userId, $reservationId, 'Đã nhận yêu cầu hủy', 'Đơn đã đóng cọc nên quản lý sẽ duyệt hủy và hoàn cọc theo chính sách.');

            return 'awaiting_approval';
        });
    }

    public static function hasPendingCancel(int $reservationId): bool
    {
        return Database::fetchValue(
            "SELECT 1 FROM ai_action_requests WHERE action_type = 'cancel_booking' AND status = 'awaiting_admin_approval'
             AND payload->>'reservation_id' = %s LIMIT 1",
            [(string) $reservationId],
        ) !== null;
    }

    /** Mức hoàn cọc theo chính sách, tính từ lúc khách yêu cầu hủy đến giờ hẹn. */
    public static function refundPolicy(string $requestedAt, string $date, string $start): string
    {
        $hours = (strtotime($date . ' ' . $start) - strtotime($requestedAt)) / 3600;

        return match (true) {
            $hours >= 24 => 'Hoàn 100% (hủy trước giờ hẹn từ 24 giờ).',
            $hours >= 6 => 'Bảo lưu 100% trong 30 ngày hoặc hoàn 50% (hủy trước giờ hẹn 6 đến dưới 24 giờ).',
            default => 'Không hoàn (hủy trước giờ hẹn dưới 6 giờ).',
        };
    }

    private static function notify(int $userId, int $reservationId, string $subject, string $body): void
    {
        Database::execute(
            'INSERT INTO notifications (user_id, reservation_id, channel, subject, body, status) VALUES (%s, %s, %s, %s, %s, %s)',
            [$userId, $reservationId, 'in_app', $subject, $body, 'sent'],
        );
    }

    /** @param array<string, mixed>|null $combo */
    private static function withComboNote(string $note, ?array $combo): ?string
    {
        if ($combo !== null && !str_contains($note, (string) $combo['code'])) {
            $note = trim('Đặt kèm combo ' . $combo['code'] . ' – ' . $combo['name'] . '. ' . $note);
        }
        return $note !== '' ? $note : null;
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
     * Khách chọn khu vực thì chỉ xếp trong khu vực đó; không chọn thì Phòng VIP xếp sau cùng
     * vì có mức cọc tối thiểu riêng.
     *
     * @param list<array<string, mixed>> $tables
     * @param list<int> $busy
     * @return list<int>
     */
    private static function autoSelectTables(array $tables, array $busy, int $partySize, ?int $zoneId): array
    {
        $free = array_values(array_filter($tables, static fn (array $t): bool => !in_array((int) $t['id'], $busy, true)
            && ($zoneId === null || (int) $t['zone_id'] === $zoneId)));
        $vip = static fn (array $t): int => DepositPolicy::isVipZone((string) $t['zone_name']) ? 1 : 0;

        $single = array_filter($free, static fn (array $t): bool => (int) $t['capacity'] >= $partySize);
        usort($single, static fn (array $a, array $b): int => [$vip($a), (int) $a['capacity'], $a['table_no']] <=> [$vip($b), (int) $b['capacity'], $b['table_no']]);
        if ($single !== []) {
            return [(int) $single[0]['id']];
        }

        usort($free, static fn (array $a, array $b): int => [$vip($a), (int) $a['zone_id'], -(int) $a['capacity'], $a['table_no']] <=> [$vip($b), (int) $b['zone_id'], -(int) $b['capacity'], $b['table_no']]);
        $selected = [];
        $seats = 0;
        foreach ($free as $table) {
            $selected[] = (int) $table['id'];
            $seats += (int) $table['capacity'];
            if ($seats >= $partySize) {
                return $selected;
            }
        }
        throw BookingException::conflict('Không còn bàn phù hợp cho khung giờ này, vui lòng chọn giờ' . ($zoneId !== null ? ' hoặc khu vực' : '') . ' khác.');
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
