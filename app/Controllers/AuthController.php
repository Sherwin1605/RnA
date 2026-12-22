<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\CSRF;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Request;
use App\Core\RateLimiter;
use App\Core\Response;
use App\Core\TooManyAttempts;
use App\Core\Validator;
use App\Services\AuditService;
use App\Services\CustomerAccountService;
use App\Services\GoogleOAuthService;
use App\Services\Mailer;
use App\Services\PasswordResetService;
use RuntimeException;

final class AuthController extends Controller
{
    public function request(): Request
    {
        return new Request();
    }

    public function login(): void
    {
        if (Auth::check()) {
            Response::redirect('/');
        }
        $this->view('auth/login', ['title' => 'Đăng nhập', 'next' => (string) ($this->request()->input('next', '/') ?? '/')], 'auth');
    }

    public function authenticate(): void
    {
        CSRF::verify();
        $data = $_POST;
        $validator = new Validator($data, ['email' => 'Email', 'password' => 'Mật khẩu']);
        $validator->required('email')->email('email')->required('password');

        if (!$validator->passes()) {
            Flash::keepOld($data);
            $this->errors($validator->errors());
            Response::redirect('/login' . ($data['next'] ?? '' ? '?next=' . rawurlencode((string) $data['next']) : ''));
        }

        $back = '/login' . (!empty($data['next']) && is_string($data['next']) ? '?next=' . rawurlencode($data['next']) : '');
        try {
            $ok = Auth::attempt((string) $data['email'], (string) $data['password']);
        } catch (TooManyAttempts $e) {
            Flash::set('error', $e->getMessage());
            Response::redirect($back);
        }
        if (!$ok) {
            Flash::set('error', 'Email hoặc mật khẩu không đúng, hoặc tài khoản đã bị tạm khóa.');
            Response::redirect($back);
        }

        Response::redirect(self::afterLogin((string) ($data['next'] ?? '/')));
    }

    /** GET /auth/google: send the visitor to Google's consent screen. */
    public function google(): void
    {
        if (Auth::check()) {
            Response::redirect('/');
        }
        if (!GoogleOAuthService::enabled()) {
            Flash::set('error', 'Đăng nhập bằng Google chưa được cấu hình.');
            Response::redirect('/login');
        }
        $next = self::safeNext((string) ($this->request()->input('next', '/') ?? '/'));
        Response::redirect(GoogleOAuthService::authorizationUrl($next));
    }

    /** GET /auth/google/callback: Google redirects back here with ?code&state. */
    public function googleCallback(): void
    {
        if (!GoogleOAuthService::enabled()) {
            Response::redirect('/login');
        }
        try {
            $profile = GoogleOAuthService::handleCallback($_GET);
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
            Response::redirect('/login');
        }

        $email = $profile['email'];
        $user = Database::fetchOne('SELECT id, is_active FROM users WHERE email = %s LIMIT 1', [$email]);
        $isNew = false;

        if ($user === null) {
            $name = $profile['name'] !== '' ? $profile['name'] : strstr($email, '@', true);
            $roleId = Database::fetchValue('SELECT id FROM roles WHERE name = %s', ['customer']);
            // Google accounts get a random unusable password: they sign in with Google only.
            Database::execute(
                'INSERT INTO users (email, phone, password_hash, full_name, role_id, is_active, email_verified_at) VALUES (%s, NULL, %s, %s, %s, 1, NOW())',
                [$email, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), mb_substr((string) $name, 0, 120), $roleId],
            );
            $userId = (int) Database::lastId();
            Database::execute(
                'INSERT INTO customers (user_id, phone, email, address, note) VALUES (%s, NULL, %s, NULL, %s)',
                [$userId, $email, 'Khách hàng đăng ký bằng Google.'],
            );
            $isNew = true;
        } else {
            if (!(int) $user['is_active']) {
                Flash::set('error', 'Tài khoản của bạn đã bị tạm khóa.');
                Response::redirect('/login');
            }
            $userId = (int) $user['id'];
            Database::execute('UPDATE users SET email_verified_at = COALESCE(email_verified_at, NOW()) WHERE id = %s', [$userId]);
        }

        Auth::login(['id' => $userId]);
        Database::execute('UPDATE users SET last_login_at = NOW() WHERE id = %s', [$userId]);
        AuditService::log('auth.login', 'users', $userId, null, ['email' => $email, 'method' => 'google', 'new' => $isNew]);

        if ($isNew) {
            Flash::set('success', 'Đăng ký bằng Google thành công. Chào mừng bạn!');
            Response::redirect(self::afterRegister());
        }
        Response::redirect(self::afterLogin($profile['next']));
    }

    private static function safeNext(string $next): string
    {
        if ($next === '' || !str_starts_with($next, '/') || str_starts_with($next, '//') || str_contains($next, '\\')) {
            return '/';
        }
        return $next;
    }

    private static function afterLogin(string $next): string
    {
        $next = self::safeNext($next);
        $role = (string) (Auth::user()['role'] ?? '');
        if ($next === '/' && in_array($role, ['admin', 'manager'], true)) {
            return '/admin';
        }
        return $next;
    }

    public function register(): void
    {
        if (Auth::check()) {
            Response::redirect('/');
        }
        $this->view('auth/register', ['title' => 'Đăng ký'], 'auth');
    }

    public function store(): void
    {
        CSRF::verify();
        $data = $_POST;
        $validator = new Validator($data, [
            'full_name' => 'Họ và tên',
            'email' => 'Email',
            'phone' => 'Số điện thoại',
            'password' => 'Mật khẩu',
        ]);
        $validator->required('full_name')->min('full_name', 3)
            ->required('email')->email('email')
            ->required('password')->min('password', 8)->confirmed('password');

        if ($validator->passes() && trim((string) ($data['phone'] ?? '')) !== '') {
            $phoneValidator = new Validator($data, ['phone' => 'Số điện thoại']);
            $phoneValidator->required('phone');
            if (!$phoneValidator->passes()) {
                $validator->errors = $phoneValidator->errors();
            }
        }

        if (!$validator->passes()) {
            Flash::keepOld($data);
            $this->errors($validator->errors());
            Response::redirect('/register');
        }

        $email = strtolower(trim((string) $data['email']));
        $phone = trim((string) ($data['phone'] ?? ''));
        $emailTaken = static fn (): bool => Database::fetchOne('SELECT id FROM users WHERE email = %s', [$email]) !== null;
        $phoneTaken = static fn (): bool => $phone !== '' && Database::fetchOne('SELECT id FROM users WHERE phone = %s', [$phone]) !== null;

        $userId = $emailTaken() || $phoneTaken() ? null : CustomerAccountService::create(
            $email,
            $phone !== '' ? $phone : null,
            (string) $data['password'],
            (string) $data['full_name'],
            $data['address'] ?? null,
            'Khách hàng đăng ký từ website.',
        );

        if ($userId === null) {
            $message = 'Số điện thoại này đã được sử dụng.';
            if ($emailTaken()) {
                // Khách bấm hai lần thì tài khoản đã có sẵn: đúng mật khẩu thì vào luôn, vẫn chịu giới hạn nhập sai.
                try {
                    if (Auth::attempt($email, (string) $data['password'])) {
                        Flash::set('success', 'Tài khoản của bạn đã sẵn sàng. Chào mừng bạn!');
                        Response::redirect(self::afterRegister());
                    }
                    $message = 'Email này đã có tài khoản. Bạn hãy đăng nhập, hoặc bấm “Quên mật khẩu” ở trang đăng nhập.';
                } catch (TooManyAttempts $e) {
                    $message = $e->getMessage();
                }
            }
            Flash::keepOld($data);
            Flash::set('error', $message);
            Response::redirect('/register');
        }

        Auth::login(['id' => $userId]);
        Flash::set('success', 'Đăng ký thành công. Chào mừng bạn!');
        Response::redirect(self::afterRegister());
    }

    /** Khách đang đặt bàn dở thì quay lại form đã điền. */
    private static function afterRegister(): string
    {
        return isset($_SESSION[BookingController::DRAFT]) ? '/bookings/create' : '/profile';
    }

    /** GET /forgot-password */
    public function forgot(): void
    {
        $this->view('auth/forgot', ['title' => 'Quên mật khẩu', 'mailReady' => Mailer::enabled()], 'auth');
    }

    /** POST /forgot-password: câu trả lời giống nhau dù email có tài khoản hay không. */
    public function sendReset(): void
    {
        CSRF::verify();
        $data = $_POST;
        $validator = new Validator($data, ['email' => 'Email']);
        $validator->required('email')->email('email');
        if (!$validator->passes()) {
            Flash::keepOld($data);
            $this->errors($validator->errors());
            Response::redirect('/forgot-password');
        }
        $email = strtolower(trim((string) $data['email']));
        $wait = RateLimiter::hit('reset-ip', Request::clientIp(), 10, 3600);
        if ($wait !== null) {
            Flash::set('error', 'Bạn đã yêu cầu quá nhiều lần. Vui lòng ' . RateLimiter::waitText($wait) . '.');
            Response::redirect('/forgot-password');
        }
        if (Mailer::enabled() && RateLimiter::hit('reset-email', $email, 3, 3600) === null) {
            PasswordResetService::sendTo($email);
        }
        Flash::set('success', 'Nếu email này có tài khoản, chúng tôi đã gửi liên kết đặt lại mật khẩu. Liên kết có hiệu lực 30 phút, bạn kiểm tra cả hộp thư rác nhé.');
        Response::redirect('/forgot-password');
    }

    /** GET /reset-password?token=... */
    public function reset(): void
    {
        $token = $this->request()->inputString('token');
        $this->view('auth/reset', ['title' => 'Đặt lại mật khẩu', 'token' => $token, 'valid' => PasswordResetService::userFor($token) !== null], 'auth');
    }

    /** POST /reset-password */
    public function applyReset(): void
    {
        CSRF::verify();
        $data = $_POST;
        $token = $this->request()->inputString('token');
        $validator = new Validator($data, ['password' => 'Mật khẩu mới']);
        $validator->required('password')->min('password', 8)->confirmed('password');
        if (!$validator->passes()) {
            $this->errors($validator->errors());
            Response::redirect('/reset-password?token=' . rawurlencode($token));
        }
        if (!PasswordResetService::reset($token, (string) $data['password'])) {
            Response::redirect('/reset-password?token=' . rawurlencode($token));
        }
        Flash::set('success', 'Đã đặt mật khẩu mới. Bạn đăng nhập lại nhé.');
        Response::redirect('/login');
    }

    public function logout(): void
    {
        CSRF::verify();
        Auth::logout();
        Flash::set('success', 'Bạn đã đăng xuất.');
        Response::redirect('/');
    }
}
