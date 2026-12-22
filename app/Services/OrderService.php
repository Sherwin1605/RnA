<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Env;

/** Tạo đơn tại quầy: chọn bàn, chọn món, gửi bếp, gọi thêm món. */
final class OrderService
{
    public const FINAL_STATUSES = ['completed', 'cancelled'];
    private const MAX_QTY = 99;
    private const WALK_IN_EMAIL = 'khach-le@noi-bo.invalid';

    /** Bàn đang phục vụ kèm đơn đang mở và các lượt đặt bàn hôm nay. */
    public static function tableBoard(): array
    {
        $tables = Database::fetchAll(
            "SELECT t.id, t.table_no, t.capacity, z.name AS zone_name,
                    (SELECT o.id FROM orders o WHERE o.table_id = t.id AND o.status NOT IN ('completed', 'cancelled') ORDER BY o.id DESC LIMIT 1) AS open_order_id
             FROM tables t LEFT JOIN zones z ON z.id = t.zone_id
             WHERE t.is_active = 1 ORDER BY t.zone_id, t.table_no",
        );
        $bookings = Database::fetchAll(
            "SELECT rt.table_id, r.id, r.start_time, r.party_size, r.deposit_paid, u.full_name
             FROM reservations r
             JOIN reservation_tables rt ON rt.reservation_id = r.id
             JOIN customers c ON c.id = r.customer_id
             JOIN users u ON u.id = c.user_id
             WHERE r.reservation_date = %s AND r.status IN ('pending', 'confirmed', 'seated')
             ORDER BY r.start_time",
            [date('Y-m-d')],
        );
        foreach ($tables as &$table) {
            $table['bookings'] = array_values(array_filter($bookings, static fn (array $b): bool => (int) $b['table_id'] === (int) $table['id']));
        }
        return $tables;
    }

    public static function menu(): array
    {
        return Database::fetchAll(
            'SELECT m.id, m.name, m.price, m.image_path, c.name AS category_name
             FROM menu_items m LEFT JOIN menu_categories c ON c.id = m.category_id
             WHERE m.is_active = 1 ORDER BY c.sort_order, m.name',
        );
    }

    /**
     * @param array<string, mixed> $input order_type, table_id, reservation_id, phone, notes, items[id][qty|note]
     * @throws OrderException
     */
    public static function create(array $input, int $userId): int
    {
        $lines = self::lines($input);
        $type = (string) ($input['order_type'] ?? 'dine_in');
        if (!in_array($type, ['dine_in', 'takeaway'], true)) {
            throw new OrderException('Loại đơn không hợp lệ.');
        }
        $notes = trim((string) ($input['notes'] ?? ''));

        return Database::transaction(static function () use ($input, $lines, $type, $notes, $userId): int {
            $tableId = null;
            $reservation = null;
            if ($type === 'dine_in') {
                $tableId = (int) ($input['table_id'] ?? 0);
                // Khóa bàn để hai nhân viên bấm cùng lúc không mở hai đơn cho một bàn.
                if (Database::fetchOne('SELECT id FROM tables WHERE id = %s AND is_active = 1 FOR UPDATE', [$tableId]) === null) {
                    throw new OrderException('Vui lòng chọn bàn.');
                }
                $open = Database::fetchValue("SELECT id FROM orders WHERE table_id = %s AND status NOT IN ('completed', 'cancelled') ORDER BY id DESC LIMIT 1", [$tableId]);
                if ($open !== null) {
                    throw new OrderException('Bàn này đang có đơn mở. Bấm “Gọi thêm món” để thêm vào đơn.', (int) $open);
                }
                $reservation = self::reservationAt($tableId, (int) ($input['reservation_id'] ?? 0));
            }

            $customerId = $reservation !== null ? (int) $reservation['customer_id'] : null;
            $phone = (string) preg_replace('/\D/', '', (string) ($input['phone'] ?? ''));
            if ($customerId === null && $phone !== '') {
                $customerId = Database::fetchValue('SELECT c.id FROM customers c JOIN users u ON u.id = c.user_id WHERE c.phone = %s OR u.phone = %s ORDER BY c.id LIMIT 1', [$phone, $phone]);
                if ($customerId === null) {
                    $notes = trim($notes . ' (SĐT khách: ' . $phone . ')');
                }
            }

            Database::execute(
                "INSERT INTO orders (code, customer_id, staff_id, reservation_id, order_type, table_id, status, notes)
                 VALUES (%s, %s, (SELECT id FROM staff WHERE user_id = %s), %s, %s, %s, 'preparing', %s)",
                ['OD' . date('ymd') . strtoupper(bin2hex(random_bytes(3))), $customerId ?? self::walkInCustomer(), $userId, $reservation['id'] ?? null, $type, $tableId, $notes !== '' ? $notes : null],
            );
            $orderId = (int) Database::lastId();
            self::insertLines($orderId, $lines);
            if ($reservation !== null) {
                Database::execute("UPDATE reservations SET status = 'seated' WHERE id = %s", [$reservation['id']]);
            }
            return $orderId;
        });
    }

    /** @throws OrderException */
    public static function addItems(int $orderId, array $input): void
    {
        $lines = self::lines($input);
        Database::transaction(static function () use ($orderId, $lines): void {
            $status = Database::fetchValue('SELECT status FROM orders WHERE id = %s FOR UPDATE', [$orderId]);
            if ($status === null || in_array($status, self::FINAL_STATUSES, true)) {
                throw new OrderException('Đơn đã kết thúc nên không thêm món được. Hãy tạo đơn mới.');
            }
            self::insertLines($orderId, $lines);
            Database::execute("UPDATE orders SET status = 'preparing' WHERE id = %s", [$orderId]);
            PaymentService::syncOrderInvoice($orderId);
        });
    }

    /** @return list<array<string, mixed>> đơn đang chuẩn bị kèm các món chưa ra, chờ lâu nhất ở đầu */
    public static function kitchenQueue(): array
    {
        $orders = Database::fetchAll(
            "SELECT o.id, o.code, o.order_type, o.notes, o.updated_at, t.table_no
             FROM orders o LEFT JOIN tables t ON t.id = o.table_id
             WHERE o.status = 'preparing' ORDER BY o.updated_at, o.id",
        );
        $items = Database::fetchAll(
            "SELECT oi.order_id, oi.quantity, oi.notes, m.name
             FROM order_items oi JOIN orders o ON o.id = oi.order_id JOIN menu_items m ON m.id = oi.menu_item_id
             WHERE o.status = 'preparing' AND oi.served_at IS NULL ORDER BY oi.id",
        );
        foreach ($orders as &$order) {
            $order['items'] = array_values(array_filter($items, static fn (array $i): bool => (int) $i['order_id'] === (int) $order['id']));
        }
        return $orders;
    }

    /**
     * Đọc món từ biểu mẫu; giá luôn lấy từ thực đơn, không nhận giá gửi lên.
     *
     * @return list<array{id: int, qty: int, price: float, note: ?string}>
     */
    private static function lines(array $input): array
    {
        $wanted = [];
        foreach (is_array($input['items'] ?? null) ? $input['items'] : [] as $id => $item) {
            $qty = (int) ($item['qty'] ?? 0);
            if ($qty === 0) {
                continue;
            }
            if ($qty < 0 || $qty > self::MAX_QTY) {
                throw new OrderException('Số phần mỗi món phải từ 1 đến ' . self::MAX_QTY . '.');
            }
            $note = mb_substr(trim((string) ($item['note'] ?? '')), 0, 255);
            $wanted[(int) $id] = ['qty' => $qty, 'note' => $note !== '' ? $note : null];
        }
        if ($wanted === []) {
            throw new OrderException('Đơn chưa có món nào.');
        }
        $prices = array_column(Database::fetchAll(
            'SELECT id, price FROM menu_items WHERE is_active = 1 AND id IN (' . implode(', ', array_fill(0, count($wanted), '%s')) . ')',
            array_keys($wanted),
        ), 'price', 'id');
        $lines = [];
        foreach ($wanted as $id => $item) {
            if (!isset($prices[$id])) {
                throw new OrderException('Có món đã ngừng bán. Vui lòng tải lại trang và chọn lại.');
            }
            $lines[] = ['id' => $id, 'price' => (float) $prices[$id]] + $item;
        }
        return $lines;
    }

    private static function insertLines(int $orderId, array $lines): void
    {
        foreach ($lines as $line) {
            Database::execute(
                'INSERT INTO order_items (order_id, menu_item_id, quantity, unit_price, total, notes) VALUES (%s, %s, %s, %s, %s, %s)',
                [$orderId, $line['id'], $line['qty'], $line['price'], $line['price'] * $line['qty'], $line['note']],
            );
        }
        Database::execute(
            'UPDATE orders o SET subtotal = s.sum, tax = ROUND((s.sum - o.discount) * %s / 100), total = s.sum - o.discount + ROUND((s.sum - o.discount) * %s / 100)
             FROM (SELECT SUM(total) AS sum FROM order_items WHERE order_id = %s) s WHERE o.id = %s',
            [self::vatPercent(), self::vatPercent(), $orderId, $orderId],
        );
    }

    public static function vatPercent(): int
    {
        return max(0, Env::getInt('ORDER_VAT_PERCENT', 8));
    }

    /** Lượt đặt bàn hôm nay của đúng bàn này; null khi nhân viên không chọn lượt nào. */
    private static function reservationAt(int $tableId, int $reservationId): ?array
    {
        if ($reservationId <= 0) {
            return null;
        }
        $row = Database::fetchOne(
            "SELECT r.id, r.customer_id FROM reservations r JOIN reservation_tables rt ON rt.reservation_id = r.id
             WHERE r.id = %s AND rt.table_id = %s AND r.reservation_date = %s AND r.status IN ('pending', 'confirmed', 'seated') LIMIT 1",
            [$reservationId, $tableId, date('Y-m-d')],
        );
        return $row ?? throw new OrderException('Lượt đặt bàn không còn hiệu lực cho bàn này.');
    }

    /** Khách không có tài khoản dùng chung một hồ sơ "Khách lẻ" (tài khoản khóa, không đăng nhập được). */
    private static function walkInCustomer(): int
    {
        Database::execute(
            "INSERT INTO users (email, password_hash, full_name, role_id, is_active) SELECT %s, '!', 'Khách lẻ', id, 0 FROM roles WHERE name = 'customer' ON CONFLICT (email) DO NOTHING",
            [self::WALK_IN_EMAIL],
        );
        Database::execute('INSERT INTO customers (user_id) SELECT id FROM users WHERE email = %s ON CONFLICT (user_id) DO NOTHING', [self::WALK_IN_EMAIL]);
        return (int) Database::fetchValue('SELECT c.id FROM customers c JOIN users u ON u.id = c.user_id WHERE u.email = %s', [self::WALK_IN_EMAIL]);
    }
}
