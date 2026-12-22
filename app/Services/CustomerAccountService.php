<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class CustomerAccountService
{
    /**
     * Tạo tài khoản khách hàng, cả hai bảng hoặc không bảng nào.
     *
     * @return int|null id người dùng; null khi email hoặc số điện thoại đã có người dùng,
     *                  kể cả khi hai yêu cầu giống nhau đến cùng lúc
     */
    public static function create(string $email, ?string $phone, string $password, string $fullName, ?string $address = null, ?string $note = null): ?int
    {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        try {
            return Database::transaction(static function () use ($email, $phone, $hash, $fullName, $address, $note): int {
                $roleId = Database::fetchValue('SELECT id FROM roles WHERE name = %s', ['customer']);
                $userId = (int) Database::fetchValue(
                    'INSERT INTO users (email, phone, password_hash, full_name, role_id, is_active) VALUES (%s, %s, %s, %s, %s, 1) RETURNING id',
                    [$email, $phone, $hash, $fullName, $roleId],
                );
                Database::execute(
                    'INSERT INTO customers (user_id, phone, email, address, note) VALUES (%s, %s, %s, %s, %s)',
                    [$userId, $phone, $email, $address, $note],
                );
                return $userId;
            });
        } catch (\PDOException $e) {
            if (Database::isDuplicate($e)) {
                return null;
            }
            throw $e;
        }
    }
}
