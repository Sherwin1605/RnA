<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\BookingException;
use App\Services\BookingService;
use App\Services\PaymentService;

final class BookingController extends Controller
{
    public const DRAFT = '_booking_draft';

    public function request(): Request
    {
        return new Request();
    }

    public function my(): void
    {
        $user = $this->requireUser();
        $customer = Database::fetchOne('SELECT id FROM customers WHERE user_id = %s', [(int) $user['id']]);
        if ($customer === null) {
            $this->view('booking/my', ['reservations' => []]);
            return;
        }

        $reservations = Database::fetchAll(
            "SELECT r.*, z.name AS zone_name,
                  (SELECT STRING_AGG(t.table_no::text, chr(124) ORDER BY t.table_no)
                                         FROM reservation_tables rt
                                         JOIN tables t ON t.id = rt.table_id
                                         WHERE rt.reservation_id = r.id) AS table_nos,
                  EXISTS (SELECT 1 FROM ai_action_requests a
                          WHERE a.action_type = 'cancel_booking' AND a.status = 'awaiting_admin_approval'
                            AND a.payload->>'reservation_id' = r.id::text) AS cancel_pending
             FROM reservations r
             LEFT JOIN zones z ON z.id = r.zone_id
             WHERE r.customer_id = %s
             ORDER BY r.reservation_date DESC, r.start_time DESC",
            [(int) $customer['id']],
        );

        $this->view('booking/my', ['reservations' => $reservations]);
    }

    /** Khách xem được bàn trống và tiền cọc trước; chỉ khi gửi yêu cầu mới cần đăng nhập. */
    public function create(): void
    {
        $chosenTables = [];
        if (Auth::check() && isset($_SESSION[self::DRAFT])) {
            // Khách điền form rồi mới đăng nhập: trả lại đúng những gì đã điền.
            Flash::keepOld($_SESSION[self::DRAFT]);
            $chosenTables = array_map('intval', (array) ($_SESSION[self::DRAFT]['table_ids'] ?? []));
            unset($_SESSION[self::DRAFT]);
        }

        $zones = Database::fetchAll('SELECT * FROM zones WHERE is_active = 1 ORDER BY name');
        $tables = Database::fetchAll(
            'SELECT t.*, z.name AS zone_name FROM tables t LEFT JOIN zones z ON z.id = t.zone_id
             WHERE t.is_active = 1 ORDER BY z.name, t.capacity, t.table_no'
        );
        $request = $this->request();
        $comboCode = $request->input('combo', '');
        $prefill = [
            'combo_code' => is_string($comboCode) ? $comboCode : '',
            'reservation_type' => (string) ($request->input('type', '') ?? '') === 'party' ? 'party' : '',
            'party_size' => max(0, min(20, (int) ($request->input('party_size', 0) ?? 0))),
            'special_requests' => mb_substr(trim((string) ($request->input('note', '') ?? '')), 0, 200),
        ];
        $this->view('booking/create', [
            'title' => 'Đặt bàn/tiệc',
            'zones' => $zones,
            'tables' => $tables,
            'combos' => Database::fetchAll('SELECT code, name, price, min_people, max_people FROM combos WHERE is_active = 1 ORDER BY sort_order, id'),
            'prefill' => $prefill,
            'selectedTables' => $chosenTables,
            'isGuest' => !Auth::check(),
        ]);
    }

    /** JSON: trạng thái trống/bận của từng bàn trong khung giờ, dùng cho form đặt bàn. */
    public function availability(): void
    {
        $request = $this->request();
        $str = static fn (mixed $v): string => is_string($v) ? $v : '';
        $date = $str($request->input('date', ''));
        $start = BookingService::parseTime($str($request->input('start', '')));
        $end = BookingService::parseTime($str($request->input('end', '')));
        if (BookingService::parseDate($date) === null || $start === null || $end === null || $end <= $start) {
            Response::json(['success' => false, 'error' => 'Ngày hoặc giờ không hợp lệ.'], 422);
        }
        $busyIds = BookingService::busyTableIds($date, $start . ':00', $end . ':00', (int) (Auth::user()['id'] ?? 0));
        $tables = [];
        foreach (Database::fetchAll('SELECT id, table_no, capacity, zone_id FROM tables WHERE is_active = 1') as $t) {
            $tables[] = ['id' => (int) $t['id'], 'table_no' => $t['table_no'], 'capacity' => (int) $t['capacity'], 'zone_id' => (int) ($t['zone_id'] ?? 0), 'free' => !in_array((int) $t['id'], $busyIds, true)];
        }
        Response::json(['success' => true, 'date' => $date, 'tables' => $tables]);
    }

    /** JSON: tiền cọc của đơn đang điền, tính bằng đúng bước sẽ ghi đơn. */
    public function quote(): void
    {
        ['errors' => $errors, 'booking' => $booking] = BookingService::validate($_GET);
        if ($errors !== []) {
            Response::json(['success' => false, 'error' => (string) (reset($errors)[0] ?? 'Thông tin chưa hợp lệ.')], 422);
        }
        try {
            $deposit = BookingService::plan((int) (Auth::user()['id'] ?? 0), $booking)['deposit'];
        } catch (BookingException $e) {
            Response::json(['success' => false, 'error' => $e->getMessage()], 409);
        }
        Response::json(['success' => true] + $deposit);
    }

    public function store(): void
    {
        CSRF::verify();
        if (!Auth::check()) {
            $fields = ['reservation_type', 'reservation_date', 'start_time', 'end_time', 'party_size', 'zone_id', 'combo_code', 'special_requests'];
            $draft = array_map(
                static fn (mixed $value): string => is_scalar($value) ? mb_substr((string) $value, 0, 500) : '',
                array_intersect_key($_POST, array_flip($fields)),
            );
            $tables = is_array($_POST['table_ids'] ?? null) ? array_filter($_POST['table_ids'], 'is_scalar') : [];
            $_SESSION[self::DRAFT] = $draft + ['table_ids' => array_map('intval', array_slice($tables, 0, 20))];
            Flash::set('info', 'Đăng nhập để hoàn tất đặt bàn. Thông tin bạn vừa điền vẫn được giữ.');
            Response::redirect('/login?next=' . rawurlencode('/bookings/create'));
        }
        $user = $this->requireUser();

        $customer = Database::fetchOne('SELECT id FROM customers WHERE user_id = %s', [(int) $user['id']]);
        if ($customer === null) {
            Flash::set('error', 'Hồ sơ khách hàng chưa được tạo. Vui lòng cập nhật hồ sơ.');
            Response::redirect('/profile');
        }

        $data = $_POST;
        ['errors' => $errors, 'booking' => $booking] = BookingService::validate($data);
        if ($errors !== []) {
            Flash::keepOld($data);
            $this->errors($errors);
            Response::redirect('/bookings/create');
        }

        try {
            $created = BookingService::create((int) $customer['id'], (int) $user['id'], $booking);
        } catch (BookingException $e) {
            Flash::keepOld($data);
            Flash::set('error', $e->getMessage());
            Response::redirect('/bookings/create');
        } catch (\Throwable $e) {
            Logger::warning('Booking failed: ' . $e->getMessage());
            Flash::keepOld($data);
            Flash::set('error', 'Chưa tạo được đặt bàn do lỗi hệ thống, vui lòng thử lại sau ít phút.');
            Response::redirect('/bookings/create');
        }

        Flash::set('success', 'Đã nhận yêu cầu đặt bàn/tiệc. Mã đặt chỗ: ' . $created['code'] . '.');
        Response::redirect($created['deposit'] > 0 ? '/bookings/' . $created['id'] . '/pay' : '/bookings');
    }

    public function cancel(string $id): void
    {
        $user = $this->requireUser();
        CSRF::verify();

        $reservation = Database::fetchOne(
            'SELECT r.*, c.user_id AS user_id FROM reservations r JOIN customers c ON c.id = r.customer_id WHERE r.id = %s',
            [(int) $id],
        );
        if ($reservation === null || (int) $reservation['user_id'] !== (int) $user['id']) {
            Response::abort(404, 'Không tìm thấy đặt bàn/tiệc của bạn.');
        }

        try {
            $outcome = BookingService::cancel((int) $reservation['id'], (int) $user['id'], 'Khách hủy qua website');
        } catch (BookingException $e) {
            Flash::set('error', $e->getMessage());
            Response::redirect('/bookings');
        }
        $this->audit('reservation.cancel', 'reservations', (int) $reservation['id'], ['status' => $reservation['status']], ['status' => $outcome]);
        Flash::set('success', $outcome === 'cancelled'
            ? 'Đã hủy đặt bàn/tiệc.'
            : 'Đã gửi yêu cầu hủy. Đơn đã đóng cọc nên quản lý sẽ duyệt và hoàn cọc theo chính sách.');
        Response::redirect('/bookings');
    }

    /** Trang xác nhận và thanh toán đặt cọc (M-07). */
    public function pay(string $id): void
    {
        $user = $this->requireUser();
        $reservation = Database::fetchOne(
            'SELECT r.*, c.user_id AS user_id, z.name AS zone_name,
                    (SELECT STRING_AGG(t.table_no::text, %s ORDER BY t.table_no) FROM reservation_tables rt
                     JOIN tables t ON t.id = rt.table_id WHERE rt.reservation_id = r.id) AS table_nos
             FROM reservations r JOIN customers c ON c.id = r.customer_id LEFT JOIN zones z ON z.id = r.zone_id
             WHERE r.id = %s',
            [', ', (int) $id],
        );
        if ($reservation === null) {
            Response::abort(404, 'Không tìm thấy đặt bàn/tiệc.');
        }
        if ((int) $reservation['user_id'] !== (int) $user['id']) {
            Response::abort(403, 'Bạn không có quyền xem đặt bàn/tiệc này.');
        }

        $deposit = (float) $reservation['deposit_amount'];
        $paid = (float) $reservation['deposit_paid'];
        $isClosed = in_array($reservation['status'], ['cancelled', 'no_show', 'completed'], true);
        $invoice = null;
        if ($deposit > 0) {
            $invoice = PaymentService::invoiceForReservation((int) $reservation['id']);
            if ($invoice === null && !$isClosed && $paid < $deposit) {
                try {
                    $invoice = PaymentService::createDepositInvoice((int) $reservation['id'], $deposit, 'sepay');
                } catch (\Throwable $e) {
                    Logger::warning('Deposit invoice failed: ' . $e->getMessage());
                }
            }
        }
        $outcome = (string) ($this->request()->input('payment', '') ?? '');

        $this->view('booking/pay', [
            'title' => 'Đặt cọc ' . (string) $reservation['code'],
            'reservation' => $reservation,
            'invoice' => $invoice,
            'deposit' => $deposit,
            'paid' => $paid,
            'canPay' => $invoice !== null && !$isClosed && $paid < $deposit,
            'outcome' => in_array($outcome, ['success', 'fail', 'cancel'], true) ? $outcome : '',
        ]);
    }
}
