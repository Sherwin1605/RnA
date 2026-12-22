<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Tìm kiếm tiếng Việt: từ gõ không dấu khớp cả chữ có dấu ("pho bo" ra "Phở bò"),
 * từ gõ có dấu thì phân biệt dấu ("bơ" không ra "bò"). Không cần extension unaccent.
 */
final class TextSearch
{
    private const GROUPS = [
        'a' => 'àáảãạăằắẳẵặâầấẩẫậ',
        'e' => 'èéẻẽẹêềếểễệ',
        'i' => 'ìíỉĩị',
        'o' => 'òóỏõọôồốổỗộơờớởỡợ',
        'u' => 'ùúủũụưừứửữự',
        'y' => 'ỳýỷỹỵ',
        'd' => 'đ',
    ];

    /** Chữ thường không dấu: "Phở bò" thành "pho bo". */
    public static function plain(string $text): string
    {
        $text = mb_strtolower($text);
        foreach (self::GROUPS as $plain => $accented) {
            $text = str_replace(mb_str_split($accented), $plain, $text);
        }
        return $text;
    }

    /**
     * Mỗi từ trong $q phải có trong ít nhất một cột. Cột đầu tiên là cột chính.
     *
     * @param non-empty-list<string> $columns tên cột viết sẵn trong mã, không nhận từ người dùng
     * @return array{0: string, 1: list<string>} điều kiện SQL (chỗ trống %s) và tham số
     */
    public static function where(array $columns, string $q): array
    {
        preg_match_all('/[\p{L}\p{M}\p{N}]+/u', mb_substr($q, 0, 100), $found);
        $from = implode('', self::GROUPS);
        $to = '';
        foreach (self::GROUPS as $plain => $accented) {
            $to .= str_repeat($plain, mb_strlen($accented));
        }
        $from .= mb_strtoupper($from);
        $to .= $to;

        $words = [];
        $params = [];
        foreach ($found[0] as $word) {
            $word = mb_strtolower($word);
            $hasAccent = preg_match('/^[a-z0-9]+$/', $word) !== 1;
            $any = [];
            // Gõ dở như "ph" thì chỉ dò đầu từ ở cột chính (tên món), không dò mô tả.
            $isFragment = !$hasAccent && preg_match('/[aeiouy0-9]/', $word) !== 1;
            foreach ($isFragment ? [$columns[0]] : $columns as $column) {
                if ($hasAccent) {
                    $any[] = "$column ILIKE %s";
                    $params[] = '%' . $word . '%';
                } else {
                    // Tiếng ngắn như "ca" phải khớp trọn từ để không ra "cay" hay "các".
                    $any[] = "LOWER(TRANSLATE($column, '$from', '$to')) ~ %s";
                    $params[] = '\m' . $word . (strlen($word) <= 2 && !$isFragment ? '\M' : '');
                }
            }
            $words[] = '(' . implode(' OR ', $any) . ')';
        }

        return [$words === [] ? 'FALSE' : '(' . implode(' AND ', $words) . ')', $params];
    }
}
