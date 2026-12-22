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
use App\Services\PasswordResetService;

final class StaffController extends Controller
{
    public function request(): Request
    {
        return new Request();
    }

    /** Vai trò chỉ người có quyền user.manage (quản trị viên) mới được gán hoặc chỉnh sửa. */
    private const PRIVILEGED_ROLES = ['admin', 'manager'];

    /** @return array<int, string> id => tên các vai trò mà người đang đăng nhập được phép gán */
    private function assignableRoles(): array
    {
        $roles = array_column(Database::fetchAll('SELECT id, name FROM roles ORDER BY name'), 'name', 'id');
        return $this->can('user.manage')
            ? $roles
            : array_filter($roles, static fn (string $name): bool => !in_array($name, self::PRIVILEGED_ROLES, true));
    }

    /** Dừng với 403 nếu vai trò tồn tại nhưng vượt quyền người đang đăng nhập. */
    private function guardRole(int $roleId): void
    {
        if (!isset($this->assignableRoles()[$roleId]) && Database::fetchOne('SELECT id FROM roles WHERE id = %s', [$roleId]) !== null) {
            Response::abort(403, 'Chỉ quản trị viên được tạo hoặc chỉnh sửa tài khoản quản trị và quản lý.');
        }
    }

    /** @param array<string, mixed> $data */
    private function requireKnownRole(Validator $validator, array $data): void
    {
        $roleId = (int) ($data['role_id'] ?? 0);
        $this->guardRole($roleId);
        if (!isset($this->assignableRoles()[$roleId])) {
            $validator->errors['role_id'][] = 'Vai trò không hợp lệ.';
        }
    }

    public function index(): void
    {
        $this->requirePermission('staff.manage');
        $staff = Database::fetchAll(
            'SELECT s.*, u.email, u.full_name, u.role_id, r.name AS role_name,
                    (SELECT COUNT(*) FROM shifts sh WHERE sh.staff_id = s.id) AS shift_count
             FROM staff s
             JOIN users u ON u.id = s.user_id
             JOIN roles r ON r.id = u.role_id
             ORDER BY s.employee_code',
        );
        $this->view('admin/staff/index', ['staff' => $staff, 'editableRoles' => $this->assignableRoles()]);
    }

    public function shifts(): void
    {
        $this->requirePermission('staff.manage');
        $date = (string) ($this->request()->input('date', date('Y-m-d')) ?? date('Y-m-d'));
        $shifts = Database::fetchAll(
            'SELECT sh.*, s.employee_code, s.position, u.full_name, r.name AS role_name
             FROM shifts sh
             JOIN staff s ON s.id = sh.staff_id
             JOIN users u ON u.id = s.user_id
             JOIN roles r ON r.id = u.role_id
             WHERE sh.shift_date = %s
             ORDER BY sh.start_time, u.full_name',
            [$date],
        );
        $staff = Database::fetchAll(
            'SELECT s.id, s.employee_code, s.position, u.full_name
             FROM staff s JOIN users u ON u.id = s.user_id
             WHERE s.status = %s
             ORDER BY s.employee_code',
            ['active'],
        );
        $this->view('admin/staff/shifts', ['shifts' => $shifts, 'staff' => $staff, 'date' => $date]);
    }

    public function storeShift(): void
    {
        $this->requirePermission('staff.manage');
        CSRF::verify();
        $data = $_POST;
        $validator = new Validator($data, ['staff_id' => 'Nhân viên', 'shift_date' => 'Ngày', 'start_time' => 'Giờ bắt đầu', 'end_time' => 'Giờ kết thúc']);
        $validator->required('staff_id')->required('shift_date')->required('start_time')->required('end_time')->date('shift_date');
        if (!$validator->passes()) {
            Flash::keepOld($data);
            $this->errors($validator->errors());
            Response::redirect('/admin/staff/shifts');
        }
        $start = new \DateTime((string) $data['start_time']);
        $end = new \DateTime((string) $data['end_time']);
        if ($end <= $start) {
            Flash::set('error', 'Giờ kết thúc phải sau giờ bắt đầu.');
            Response::redirect('/admin/staff/shifts');
        }
        Database::execute(
            'INSERT INTO shifts (staff_id, shift_date, start_time, end_time, role, status) VALUES (%s, %s, %s, %s, %s, %s)',
            [(int) $data['staff_id'], (string) $data['shift_date'], $data['start_time'], $data['end_time'], $data['role'] ?? null, 'scheduled'],
        );
        Flash::set('success', 'Đã thêm ca làm việc.');
        Response::redirect('/admin/staff/shifts?date=' . rawurlencode((string) $data['shift_date']));
    }

    /** Cấp liên kết đặt lại mật khẩu để gửi tay cho người dùng, dùng khi chưa cấu hình gửi thư. */
    public function resetLink(): void
    {
        $this->requirePermission('user.manage');
        CSRF::verify();
        $email = strtolower(trim($this->request()->inputString('email')));
        $user = Database::fetchOne('SELECT id FROM users WHERE email = %s AND is_active = 1', [$email]);
        if ($user === null) {
            Flash::set('error', 'Không có tài khoản đang hoạt động với email này.');
            Response::redirect('/admin/staff');
        }
        $link = PasswordResetService::issueLink((int) $user['id']);
        $this->audit('user.reset_link', 'users', (int) $user['id'], null, ['email' => $email]);
        Flash::set('success', 'Liên kết đặt lại mật khẩu cho ' . $email . ' (dùng một lần, trong 30 phút): ' . $link);
        Response::redirect('/admin/staff');
    }

    public function create(): void
    {
        $this->requirePermission('staff.manage');
        $this->view('admin/staff/form', [
            'staff' => null,
            'roles' => $this->assignableRoles(),
        ]);
    }

    public function store(): void
    {
        $this->requirePermission('staff.manage');
        CSRF::verify();
        $data = $_POST;
        $validator = new Validator($data, ['full_name' => 'Họ và tên', 'email' => 'Email', 'password' => 'Mật khẩu', 'position' => 'Vị trí']);
        $validator->required('full_name')->min('full_name', 3)
            ->required('email')->email('email')
            ->required('password')->min('password', 8)
            ->required('position')->required('employee_code')
            ->required('role_id');
        $this->requireKnownRole($validator, $data);
        if (!$validator->passes()) {
            Flash::keepOld($data);
            $this->errors($validator->errors());
            Response::redirect('/admin/staff/create');
        }

        $email = strtolower(trim((string) $data['email']));
        if (Database::fetchOne('SELECT id FROM users WHERE email = %s', [$email]) !== null) {
            Flash::set('error', 'Email này đã được sử dụng.');
            Response::redirect('/admin/staff/create');
        }
        if (Database::fetchOne('SELECT id FROM staff WHERE employee_code = %s', [(string) $data['employee_code']]) !== null) {
            Flash::set('error', 'Mã nhân viên này đã được sử dụng.');
            Response::redirect('/admin/staff/create');
        }

        $phone = trim((string) ($data['phone'] ?? ''));
        try {
            $userId = Database::transaction(static function () use ($data, $email, $phone): int {
                $userId = (int) Database::fetchValue(
                    'INSERT INTO users (email, phone, password_hash, full_name, role_id, is_active) VALUES (%s, %s, %s, %s, %s, 1) RETURNING id',
                    [$email, $phone !== '' ? $phone : null, password_hash((string) $data['password'], PASSWORD_DEFAULT), (string) $data['full_name'], (int) $data['role_id']],
                );
                Database::execute(
                    'INSERT INTO staff (user_id, employee_code, position, hire_date, status) VALUES (%s, %s, %s, %s, %s)',
                    [$userId, (string) $data['employee_code'], (string) $data['position'], ($data['hire_date'] ?? '') !== '' ? $data['hire_date'] : null, $data['status'] ?? 'active'],
                );
                return $userId;
            });
        } catch (\PDOException $e) {
            $this->rejectDuplicate($e, $data, '/admin/staff/create');
        }
        $this->audit('staff.create', 'staff', (int) Database::fetchValue('SELECT id FROM staff WHERE user_id = %s', [$userId]), null, ['email' => $email]);
        Flash::set('success', 'Đã thêm nhân viên.');
        Response::redirect('/admin/staff');
    }

    public function edit(string $id): void
    {
        $this->requirePermission('staff.manage');
        $staff = Database::fetchOne(
            'SELECT s.*, u.id AS user_id, u.email, u.full_name, u.role_id, u.phone
             FROM staff s JOIN users u ON u.id = s.user_id
             WHERE s.id = %s',
            [(int) $id],
        );
        if ($staff === null) {
            Response::abort(404, 'Nhân viên không tồn tại.');
        }
        $this->guardRole((int) $staff['role_id']);
        $this->view('admin/staff/form', [
            'staff' => $staff,
            'roles' => $this->assignableRoles(),
        ]);
    }

    public function update(string $id): void
    {
        $this->requirePermission('staff.manage');
        CSRF::verify();
        $staff = Database::fetchOne(
            'SELECT s.*, u.id AS user_id, u.email, u.full_name, u.role_id, u.phone
             FROM staff s JOIN users u ON u.id = s.user_id
             WHERE s.id = %s',
            [(int) $id],
        );
        if ($staff === null) {
            Response::abort(404, 'Nhân viên không tồn tại.');
        }
        $this->guardRole((int) $staff['role_id']);

        $data = $_POST;
        $validator = new Validator($data, ['full_name' => 'Họ và tên', 'position' => 'Vị trí']);
        $validator->required('full_name')->min('full_name', 3)->required('position');
        $this->requireKnownRole($validator, $data);
        if (trim((string) ($data['password'] ?? '')) !== '') {
            $validator->min('password', 8);
        }
        if (!$validator->passes()) {
            Flash::keepOld($data);
            $this->errors($validator->errors());
            Response::redirect('/admin/staff/' . $id . '/edit');
        }

        $phone = trim((string) ($data['phone'] ?? $staff['phone'] ?? ''));
        try {
            Database::transaction(static function () use ($data, $staff, $phone, $id): void {
                Database::execute('UPDATE staff SET position = %s, hire_date = %s, status = %s WHERE id = %s', [
                    (string) $data['position'],
                    ($data['hire_date'] ?? '') !== '' ? $data['hire_date'] : null,
                    $data['status'] ?? 'active',
                    (int) $id,
                ]);
                Database::execute('UPDATE users SET full_name = %s, phone = %s, role_id = %s WHERE id = %s', [
                    (string) $data['full_name'],
                    $phone !== '' ? $phone : null,
                    (int) $data['role_id'],
                    (int) $staff['user_id'],
                ]);
                if (trim((string) ($data['password'] ?? '')) !== '') {
                    Database::execute('UPDATE users SET password_hash = %s WHERE id = %s', [
                        password_hash((string) $data['password'], PASSWORD_DEFAULT),
                        (int) $staff['user_id'],
                    ]);
                }
            });
        } catch (\PDOException $e) {
            $this->rejectDuplicate($e, $data, '/admin/staff/' . (int) $id . '/edit');
        }
        $this->audit('staff.update', 'staff', (int) $id, ['position' => $staff['position'], 'role_id' => (int) $staff['role_id']], ['position' => $data['position'], 'role_id' => (int) $data['role_id']]);
        Flash::set('success', 'Đã cập nhật nhân viên.');
        Response::redirect('/admin/staff');
    }

    /** Email, số điện thoại hoặc mã nhân viên đã có người dùng: quay lại biểu mẫu thay vì trang lỗi. */
    private function rejectDuplicate(\PDOException $e, array $data, string $back): never
    {
        if (!Database::isDuplicate($e)) {
            throw $e;
        }
        Flash::keepOld($data);
        Flash::set('error', 'Email, số điện thoại hoặc mã nhân viên này đã được sử dụng.');
        Response::redirect($back);
        exit;
    }
}
