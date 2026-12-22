<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Env;
use App\Core\Response;
use RuntimeException;

/**
 * Ảnh món và combo do quản trị viên tải lên. Lưu trong bảng uploads vì ổ đĩa trên Vercel mất sau mỗi
 * lần khởi động lại; image_path giữ dạng "uploads/<nhóm>/<tệp>" và được phục vụ tại đúng địa chỉ đó.
 */
final class Uploader
{
    private const ALLOWED = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /** Lưu ảnh ở ô "image" của biểu mẫu và trả đường dẫn; không chọn ảnh mới thì giữ ảnh hiện tại. */
    public static function fromForm(?string $current, string $folder): ?string
    {
        $file = $_FILES['image'] ?? null;
        $error = is_array($file) ? (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_NO_FILE) {
            return $current;
        }
        $maxMb = min(Env::getInt('UPLOAD_MAX_MB', 4), 4); // Vercel từ chối yêu cầu lớn hơn 4,5 MB
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (int) $file['size'] > $maxMb * 1024 * 1024) {
            throw new RuntimeException('Ảnh vượt quá ' . $maxMb . ' MB.');
        }
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new RuntimeException('Không nhận được ảnh, vui lòng thử lại.');
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!isset(self::ALLOWED[$mime]) || @getimagesize($file['tmp_name']) === false) {
            throw new RuntimeException('Chỉ chấp nhận ảnh JPEG, PNG hoặc WebP.');
        }

        $path = 'uploads/' . $folder . '/' . date('Ymd') . '-' . bin2hex(random_bytes(8)) . '.' . self::ALLOWED[$mime];
        Database::execute(
            "INSERT INTO uploads (path, mime, data) VALUES (%s, %s, decode(%s, 'base64'))",
            [$path, $mime, base64_encode((string) file_get_contents($file['tmp_name']))],
        );
        return $path;
    }

    /** GET /uploads/{folder}/{file} */
    public static function send(string $folder, string $file): void
    {
        $row = Database::fetchOne("SELECT mime, encode(data, 'base64') AS data FROM uploads WHERE path = %s", ['uploads/' . $folder . '/' . $file]);
        if ($row === null) {
            Response::abort(404, 'Không tìm thấy ảnh.');
        }
        $data = (string) base64_decode((string) $row['data']);
        header_remove('Vary');
        header('Content-Type: ' . $row['mime']);
        header('Content-Length: ' . strlen($data));
        header('Cache-Control: public, max-age=31536000, s-maxage=31536000, immutable'); // tên tệp ngẫu nhiên, không bao giờ đổi nội dung
        echo $data;
    }
}
