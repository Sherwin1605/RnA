<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\OrderException;
use App\Services\OrderService;
use App\Services\PaymentService;

final class OrderController extends Controller
{
    public function request(): Request
    {
        return new Request();
    }

    public function index(): void
    {
        $this->requirePermission('order.view');
        $status = (string) ($this->request()->input('status', '') ?? '');
        $type = (string) ($this->request()->input('type', '') ?? '');

        $sql = 'SELECT o.*, u.full_name AS customer_name,
                       (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS item_count,
                       i.invoice_code, i.status AS invoice_status
                FROM orders o
                JOIN customers c ON c.id = o.customer_id
                JOIN users u ON u.id = c.user_id
                LEFT JOIN LATERAL (SELECT invoice_code, status FROM invoices WHERE order_id = o.id ORDER BY id DESC LIMIT 1) i ON TRUE
                WHERE 1 = 1';
        $params = [];
        if ($status !== '') {
            $sql .= ' AND o.status = %s';
            $params[] = $status;
        }
        if ($type !== '') {
            $sql .= ' AND o.order_type = %s';
            $params[] = $type;
        }
        $sql .= ' ORDER BY o.created_at DESC';

        $this->view('admin/order/index', [
            'orders' => Database::fetchAll($sql, $params),
            'filters' => ['status' => $status, 'type' => $type],
            'statuses' => ['pending', 'confirmed', 'preparing', 'served', 'completed', 'cancelled'],
            'types' => ['dine_in', 'takeaway', 'event'],
        ]);
    }

    public function show(string $id): void
    {
        $this->requirePermission('order.view');
        $order = Database::fetchOne(
            'SELECT o.*, u.full_name AS customer_name, u.phone AS customer_phone, s.employee_code, st.full_name AS staff_name,
                    t.table_no
             FROM orders o
             JOIN customers c ON c.id = o.customer_id
             JOIN users u ON u.id = c.user_id
             LEFT JOIN staff s ON s.id = o.staff_id
             LEFT JOIN users st ON st.id = s.user_id
             LEFT JOIN tables t ON t.id = o.table_id
             WHERE o.id = %s',
            [(int) $id],
        );
        if ($order === null) {
            Response::abort(404, 'Không tìm thấy đơn.');
        }

        $items = Database::fetchAll(
            'SELECT oi.*, m.name AS menu_name, m.image_path
             FROM order_items oi
             JOIN menu_items m ON m.id = oi.menu_item_id
             WHERE oi.order_id = %s
             ORDER BY oi.id',
            [(int) $id],
        );
        $invoice = Database::fetchOne('SELECT * FROM invoices WHERE order_id = %s ORDER BY id DESC LIMIT 1', [(int) $id]);
        $payments = Database::fetchAll('SELECT * FROM payments WHERE invoice_id = %s ORDER BY id DESC', [$invoice !== null ? (int) $invoice['id'] : 0]);
        if ($invoice === null && $order['reservation_id'] !== null) {
            $invoice = Database::fetchOne('SELECT * FROM invoices WHERE reservation_id = %s ORDER BY id DESC LIMIT 1', [(int) $order['reservation_id']]);
        }

        $this->view('admin/order/show', [
            'order' => $order,
            'items' => $items,
            'invoice' => $invoice,
            'payments' => $payments,
            'due' => PaymentService::amountDue($order),
            'open' => !in_array($order['status'], OrderService::FINAL_STATUSES, true),
        ]);
    }

    /** Màn hình tạo đơn: chọn bàn, chọn món, gửi bếp. */
    public function create(): void
    {
        $this->requirePermission('order.manage');
        $draft = $_SESSION['_order_draft'] ?? []; // đơn vừa bị từ chối, giữ lại để không phải chọn món từ đầu
        unset($_SESSION['_order_draft']);
        $this->view('admin/order/form', [
            'title' => 'Tạo đơn',
            'order' => null,
            'draft' => $draft,
            'tables' => OrderService::tableBoard(),
            'dishes' => OrderService::menu(),
        ]);
    }

    public function store(): void
    {
        $this->requirePermission('order.manage');
        CSRF::verify();
        try {
            $id = OrderService::create($_POST, (int) $this->user()['id']);
        } catch (OrderException $e) {
            Flash::set('error', $e->getMessage());
            if ($e->openOrderId !== null) {
                Response::redirect('/admin/orders/' . $e->openOrderId);
            }
            $_SESSION['_order_draft'] = $_POST;
            Response::redirect('/admin/orders/create');
        }
        $this->audit('order.create', 'orders', $id);
        Flash::set('success', 'Đã tạo đơn và gửi bếp.');
        Response::redirect('/admin/orders/' . $id);
    }

    public function addForm(string $id): void
    {
        $this->requirePermission('order.manage');
        $order = Database::fetchOne('SELECT o.*, t.table_no FROM orders o LEFT JOIN tables t ON t.id = o.table_id WHERE o.id = %s', [(int) $id]);
        if ($order === null || in_array($order['status'], OrderService::FINAL_STATUSES, true)) {
            Response::abort(404, 'Đơn không tồn tại hoặc đã kết thúc.');
        }
        $this->view('admin/order/form', ['title' => 'Gọi thêm món', 'order' => $order, 'draft' => [], 'tables' => [], 'dishes' => OrderService::menu()]);
    }

    public function addItems(string $id): void
    {
        $this->requirePermission('order.manage');
        CSRF::verify();
        try {
            OrderService::addItems((int) $id, $_POST);
        } catch (OrderException $e) {
            Flash::set('error', $e->getMessage());
            Response::redirect('/admin/orders/' . (int) $id);
        }
        $this->audit('order.add_items', 'orders', (int) $id);
        Flash::set('success', 'Đã thêm món và gửi bếp.');
        Response::redirect('/admin/orders/' . (int) $id);
    }

    public function pay(string $id): void
    {
        $this->requirePermission('order.manage');
        CSRF::verify();
        $method = $this->request()->inputString('method');
        if (!in_array($method, ['cash', 'transfer'], true)) {
            Flash::set('error', 'Vui lòng chọn cách thanh toán.');
            Response::redirect('/admin/orders/' . (int) $id);
        }
        $this->changeStatus((int) $id, 'completed', $method, 'Đã thu tiền và hoàn thành đơn.');
    }

    /** Màn hình bếp: các món chưa ra của mọi đơn đang chuẩn bị, đơn chờ lâu nhất ở đầu. */
    public function kitchen(): void
    {
        $this->requirePermission('order.view');
        $this->view('admin/order/kitchen', ['title' => 'Màn hình bếp', 'orders' => OrderService::kitchenQueue()]);
    }

    public function updateStatus(string $id): void
    {
        $this->requirePermission('order.view');
        CSRF::verify();
        $status = $this->request()->inputString('status');
        // Bếp chỉ có quyền xem đơn, riêng việc báo đã ra món thì được làm.
        $kitchenDone = $status === 'served' && ($this->user()['role'] ?? '') === 'kitchen';
        if (!$kitchenDone) {
            $this->requirePermission('order.manage');
        }
        $validator = new Validator(['status' => $status], ['status' => 'Trạng thái']);
        $validator->required('status')->in('status', ['pending', 'confirmed', 'preparing', 'served', 'completed', 'cancelled']);
        if (!$validator->passes()) {
            $this->errors($validator->errors());
            Response::redirect('/admin/orders/' . (int) $id);
        }
        $this->changeStatus((int) $id, $status, 'cash', 'Đã cập nhật trạng thái đơn.');
    }

    private function changeStatus(int $id, string $status, string $method, string $done): void
    {
        $before = Database::fetchValue('SELECT status FROM orders WHERE id = %s', [$id]);
        if ($before === null) {
            Response::abort(404, 'Không tìm thấy đơn.');
        }
        try {
            PaymentService::changeOrderStatus($id, $status, $method);
            $this->audit('order.status_update', 'orders', $id, ['status' => $before], ['status' => $status]);
            Flash::set('success', $done);
        } catch (OrderException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect($this->request()->inputString('back') === 'kitchen' ? '/admin/orders/kitchen' : '/admin/orders/' . $id);
    }
}
