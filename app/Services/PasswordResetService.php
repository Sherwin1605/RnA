<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/** Liên kết đặt lại mật khẩu dùng một lần. CSDL chỉ lưu mã băm nên lộ bảng cũng không dùng được liên kết. */
final class PasswordResetService
{
    private const TTL = 1800;

    /** Gửi liên kết nếu email có tài khoản đang hoạt động; nơi gọi không được cho khách biết kết quả. */
    public static function sendTo(string $email): void
    {
        $user = Database::fetchOne('SELECT id, full_name FROM users WHERE email = %s AND is_active = 1', [$email]);
        if ($user === null) {
            return;
        }
        Mailer::send($email, 'Đặt lại mật khẩu tài khoản R&A', implode("\n", [
            'Chào ' . $user['full_name'] . ',',
            '',
            'Bạn vừa yêu cầu đặt lại mật khẩu. Mở liên kết sau trong 30 phút để chọn mật khẩu mới:',
            self::issueLink((int) $user['id']),
            '',
            'Nếu bạn không yêu cầu, hãy bỏ qua thư này. Mật khẩu hiện tại vẫn giữ nguyên.',
            '',
            'Nhà hàng R&A',
        ]));
    }

    /** Tạo liên kết mới; liên kết cũ của người này hết hiệu lực. */
    public static function issueLink(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        Database::transaction(static function () use ($userId, $token): void {
            Database::execute('DELETE FROM password_resets WHERE user_id = %s OR expires_at <= %s', [$userId, time()]);
            Database::execute('INSERT INTO password_resets (token_hash, user_id, expires_at) VALUES (%s, %s, %s)', [hash('sha256', $token), $userId, time() + self::TTL]);
        });
        return url('/reset-password?token=' . $token);
    }

    public static function userFor(string $token): ?int
    {
        $id = Database::fetchValue(
            'SELECT p.user_id FROM password_resets p JOIN users u ON u.id = p.user_id WHERE p.token_hash = %s AND p.expires_at > %s AND u.is_active = 1',
            [hash('sha256', $token), time()],
        );
        return $id === null ? null : (int) $id;
    }

    /** Đổi mật khẩu, hủy liên kết và đăng xuất mọi thiết bị. Trả false nếu liên kết không còn dùng được. */
    public static function reset(string $token, string $password): bool
    {
        return Database::transaction(static function () use ($token, $password): bool {
            $userId = self::userFor($token);
            // Xóa trước rồi mới đổi: hai yêu cầu cùng lúc thì chỉ một yêu cầu xóa được dòng này.
            if ($userId === null || Database::execute('DELETE FROM password_resets WHERE token_hash = %s', [hash('sha256', $token)]) !== 1) {
                return false;
            }
            Database::execute('UPDATE users SET password_hash = %s WHERE id = %s', [password_hash($password, PASSWORD_DEFAULT), $userId]);
            Database::execute('DELETE FROM sessions WHERE data LIKE %s', ['%auth\_user\_id|i:' . $userId . ';%']);
            AuditService::log('user.password_reset', 'users', $userId);
            return true;
        });
    }
}
