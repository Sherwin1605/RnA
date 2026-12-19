<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Logger;
use Throwable;

/**
 * Cá nhân hoá cho từng khách hàng đã đăng nhập.
 *
 * Không cần bảng mới: sở thích được suy ra từ dữ liệu khách đã để lại trong hệ thống
 *  - món đã gọi (orders / order_items),
 *  - combo đã đặt kèm bàn (reservations.special_requests, ai_action_requests.payload),
 *  - lời nhắn với Trợ lý R&A và ghi chú đặt bàn (chay, không cay, dị ứng hải sản…),
 *  - thói quen đặt bàn (số khách, khung giờ).
 *
 * Mỗi nguồn được đọc độc lập; nguồn nào lỗi (vd. bảng chưa có trên production) thì bỏ qua,
 * để trang chủ và trang thực đơn không bao giờ hỏng vì phần cá nhân hoá.
 */
final class PersonalizationService
{
    /** Từ khoá trong lời nhắn/ghi chú → sở thích. Thứ tự quan trọng: cụm phủ định đứng trước. */
    private const SIGNALS = [
        'no_seafood' => ['label' => 'Tránh hải sản', 'icon' => 'shield-alert', 'patterns' => ['/dị\s*ứng\s*(?:với\s*)?(?:hải\s*sản|tôm|cua|mực|cá)/u', '/không\s*(?:ăn\s*)?(?:được\s*)?hải\s*sản/u', '/kiêng\s*hải\s*sản/u']],
        'no_spicy' => ['label' => 'Không ăn cay', 'icon' => 'flame-kindling', 'patterns' => ['/không\s*(?:ăn\s*)?(?:được\s*)?cay/u', '/ít\s*cay/u', '/kiêng\s*cay/u']],
        'vegetarian' => ['label' => 'Ăn chay', 'icon' => 'leaf', 'patterns' => ['/\băn\s*chay\b/u', '/\bmón\s*chay\b/u', '/\bthuần\s*chay\b/u']],
        'spicy' => ['label' => 'Thích vị cay', 'icon' => 'flame', 'patterns' => ['/thích\s*(?:ăn\s*)?cay/u', '/\bcay\s*nhiều\b/u', '/\bthật\s*cay\b/u']],
        'seafood' => ['label' => 'Mê hải sản', 'icon' => 'fish', 'patterns' => ['/thích\s*(?:ăn\s*)?hải\s*sản/u', '/\bmón\s*hải\s*sản\b/u']],
        'hotpot' => ['label' => 'Hay ăn lẩu/nướng', 'icon' => 'soup', 'patterns' => ['/\blẩu\b/u', '/\bnướng\b/u']],
        'kids' => ['label' => 'Đi cùng trẻ nhỏ', 'icon' => 'baby', 'patterns' => ['/trẻ\s*(?:em|nhỏ|con)/u', '/\bem\s*bé\b/u', '/\bghế\s*trẻ\s*em\b/u']],
        'party' => ['label' => 'Hay đặt tiệc', 'icon' => 'party-popper', 'patterns' => ['/\btiệc\b/u', '/sinh\s*nhật/u', '/liên\s*hoan/u']],
    ];

    private const SEAFOOD_WORDS = ['hải sản', 'tôm', 'cua', 'mực', 'ghẹ', 'cá', 'nghêu', 'sò', 'ốc', 'hàu', 'bạch tuộc'];
    private const SPICY_WORDS = ['cay', 'ớt', 'sa tế', 'tiêu xanh'];
    private const MEAT_WORDS = ['bò', 'heo', 'lợn', 'gà', 'vịt', 'thịt', 'sườn', 'chả', 'nem', 'xúc xích', 'dê', 'ếch', 'trứng'];

    /** @var array<int, array<string, mixed>> */
    private static array $memo = [];

    /**
     * Hồ sơ cá nhân hoá của một người dùng.
     *
     * @return array{
     *   has_history: bool,
     *   preferences: list<array{key: string, label: string, icon: string, detail: string}>,
     *   favorites: list<array<string, mixed>>,
     *   combos: list<array<string, mixed>>,
     *   recommendations: list<array<string, mixed>>,
     *   stats: array{orders: int, dishes: int, bookings: int}
     * }
     */
    public static function forUser(int $userId): array
    {
        if (isset(self::$memo[$userId])) {
            return self::$memo[$userId];
        }

        $customerId = (int) self::safe(
            static fn () => Database::fetchValue('SELECT id FROM customers WHERE user_id = %s', [$userId], 0),
            0
        );

        $favorites = $customerId > 0 ? self::favoriteDishes($customerId) : [];
        $categories = $customerId > 0 ? self::favoriteCategories($customerId) : [];
        $combos = self::favoriteCombos($userId, $customerId);
        $habits = $customerId > 0 ? self::bookingHabits($customerId) : ['bookings' => 0, 'party_size' => 0, 'meal' => ''];
        $orders = $customerId > 0 ? (int) self::safe(
            static fn () => Database::fetchValue("SELECT COUNT(*) FROM orders WHERE customer_id = %s AND status <> 'cancelled'", [$customerId], 0),
            0
        ) : 0;
        $signals = self::textSignals($userId, $customerId);
        $avgPrice = $customerId > 0 ? (float) self::safe(
            static fn () => Database::fetchValue(
                "SELECT COALESCE(AVG(oi.unit_price), 0) FROM order_items oi JOIN orders o ON o.id = oi.order_id
                 WHERE o.customer_id = %s AND o.status <> 'cancelled'",
                [$customerId],
                0
            ),
            0.0
        ) : 0.0;

        $preferences = [];
        foreach (array_slice($categories, 0, 2) as $cat) {
            $preferences[] = [
                'key' => 'cat_' . (int) $cat['id'],
                'label' => 'Hay gọi ' . mb_strtolower((string) $cat['name']),
                'icon' => 'utensils',
                'detail' => (int) $cat['qty'] . ' phần đã gọi',
            ];
        }
        foreach ($signals as $key => $count) {
            if ($key === 'spicy' && isset($signals['no_spicy'])) {
                continue;
            }
            if ($key === 'seafood' && isset($signals['no_seafood'])) {
                continue;
            }
            $preferences[] = [
                'key' => $key,
                'label' => self::SIGNALS[$key]['label'],
                'icon' => self::SIGNALS[$key]['icon'],
                'detail' => 'Nhắc tới ' . $count . ' lần',
            ];
        }
        if ($habits['party_size'] > 0) {
            $preferences[] = [
                'key' => 'party_size',
                'label' => 'Thường đi ' . $habits['party_size'] . ' người',
                'icon' => 'users',
                'detail' => $habits['bookings'] . ' lần đặt bàn',
            ];
        }
        if ($habits['meal'] !== '') {
            $preferences[] = ['key' => 'meal', 'label' => 'Hay đến ' . $habits['meal'], 'icon' => 'clock', 'detail' => 'Theo giờ đặt bàn'];
        }
        if ($avgPrice > 0) {
            $preferences[] = [
                'key' => 'price',
                'label' => 'Tầm giá ~' . format_money_short(round($avgPrice / 5000) * 5000) . '/món',
                'icon' => 'wallet',
                'detail' => 'Trung bình các món đã gọi',
            ];
        }

        $recommendations = self::recommend($favorites, $categories, $signals, $avgPrice);

        $profile = [
            'has_history' => $favorites !== [] || $combos !== [] || $signals !== [] || $habits['bookings'] > 0,
            'preferences' => array_slice($preferences, 0, 7),
            'favorites' => $favorites,
            'combos' => $combos,
            'recommendations' => $recommendations,
            'stats' => ['orders' => $orders, 'dishes' => count($favorites), 'bookings' => $habits['bookings']],
        ];

        return self::$memo[$userId] = $profile;
    }

    /** Món khách gọi nhiều nhất (theo tổng số phần, rồi số lần gọi). */
    private static function favoriteDishes(int $customerId, int $limit = 8): array
    {
        return self::safe(static fn () => Database::fetchAll(
            "SELECT m.id, m.name, m.description, m.price, m.image_path, m.prep_time, c.name AS category_name,
                    SUM(oi.quantity)::int AS times, COUNT(DISTINCT o.id)::int AS order_count, MAX(o.created_at) AS last_at
             FROM order_items oi
             JOIN orders o ON o.id = oi.order_id
             JOIN menu_items m ON m.id = oi.menu_item_id
             LEFT JOIN menu_categories c ON c.id = m.category_id
             WHERE o.customer_id = %s AND o.status <> 'cancelled' AND m.is_active = 1
             GROUP BY m.id, c.name
             ORDER BY times DESC, order_count DESC, last_at DESC
             LIMIT " . $limit,
            [$customerId]
        ), []);
    }

    private static function favoriteCategories(int $customerId): array
    {
        return self::safe(static fn () => Database::fetchAll(
            "SELECT c.id, c.name, SUM(oi.quantity)::int AS qty
             FROM order_items oi
             JOIN orders o ON o.id = oi.order_id
             JOIN menu_items m ON m.id = oi.menu_item_id
             JOIN menu_categories c ON c.id = m.category_id
             WHERE o.customer_id = %s AND o.status <> 'cancelled'
             GROUP BY c.id, c.name
             ORDER BY qty DESC
             LIMIT 3",
            [$customerId]
        ), []);
    }

    /** Combo khách đã đặt kèm bàn (ghi chú đặt bàn có mã combo, hoặc yêu cầu giữ bàn qua Trợ lý R&A). */
    private static function favoriteCombos(int $userId, int $customerId): array
    {
        $counts = [];
        if ($customerId > 0) {
            $rows = self::safe(static fn () => Database::fetchAll(
                "SELECT cb.id, COUNT(*)::int AS n
                 FROM reservations r
                 JOIN combos cb ON r.special_requests ILIKE '%%' || cb.code || '%%' OR r.special_requests ILIKE '%%' || cb.name || '%%'
                 WHERE r.customer_id = %s AND r.status <> 'cancelled'
                 GROUP BY cb.id",
                [$customerId]
            ), []);
            foreach ($rows as $row) {
                $counts[(int) $row['id']] = ($counts[(int) $row['id']] ?? 0) + (int) $row['n'];
            }
        }
        $rows = self::safe(static fn () => Database::fetchAll(
            "SELECT (payload->'combo'->>'id')::bigint AS id, COUNT(*)::int AS n
             FROM ai_action_requests
             WHERE user_id = %s AND action_type = 'create_booking' AND payload->'combo'->>'id' IS NOT NULL
               AND status NOT IN ('rejected', 'failed', 'expired')
             GROUP BY 1",
            [$userId]
        ), []);
        foreach ($rows as $row) {
            if ((int) $row['id'] > 0) {
                $counts[(int) $row['id']] = ($counts[(int) $row['id']] ?? 0) + (int) $row['n'];
            }
        }
        if ($counts === []) {
            return [];
        }
        arsort($counts);
        $ids = array_slice(array_keys($counts), 0, 4);
        $combos = self::safe(static fn () => Database::fetchAll(
            'SELECT id, code, name, segment, price, min_people, max_people, image_path
             FROM combos WHERE is_active = 1 AND id IN (' . implode(',', array_map('intval', $ids)) . ')'
        ), []);
        foreach ($combos as &$combo) {
            $combo['times'] = $counts[(int) $combo['id']] ?? 0;
        }
        unset($combo);
        usort($combos, static fn (array $a, array $b): int => $b['times'] <=> $a['times']);

        return $combos;
    }

    /** @return array{bookings: int, party_size: int, meal: string} */
    private static function bookingHabits(int $customerId): array
    {
        $rows = self::safe(static fn () => Database::fetchAll(
            "SELECT party_size, EXTRACT(HOUR FROM start_time)::int AS h
             FROM reservations WHERE customer_id = %s AND status <> 'cancelled'
             ORDER BY reservation_date DESC LIMIT 30",
            [$customerId]
        ), []);
        if ($rows === []) {
            return ['bookings' => 0, 'party_size' => 0, 'meal' => ''];
        }
        $sizes = [];
        $meals = [];
        foreach ($rows as $row) {
            $size = (int) $row['party_size'];
            $sizes[$size] = ($sizes[$size] ?? 0) + 1;
            $h = (int) $row['h'];
            $meal = $h < 11 ? 'buổi sáng' : ($h < 15 ? 'bữa trưa' : ($h < 17 ? 'buổi chiều' : 'bữa tối'));
            $meals[$meal] = ($meals[$meal] ?? 0) + 1;
        }
        arsort($sizes);
        arsort($meals);

        return [
            'bookings' => count($rows),
            'party_size' => (int) array_key_first($sizes),
            'meal' => count($rows) >= 2 ? (string) array_key_first($meals) : '',
        ];
    }

    /** Đếm tín hiệu sở thích trong lời nhắn với AI và ghi chú đặt bàn gần đây. @return array<string, int> */
    private static function textSignals(int $userId, int $customerId): array
    {
        $texts = self::safe(static fn () => Database::fetchAll(
            "SELECT m.content AS t FROM ai_messages m JOIN ai_conversations c ON c.id = m.conversation_id
             WHERE c.user_id = %s AND m.role = 'user'
             ORDER BY m.created_at DESC LIMIT 60",
            [$userId]
        ), []);
        if ($customerId > 0) {
            $texts = array_merge($texts, self::safe(static fn () => Database::fetchAll(
                "SELECT special_requests AS t FROM reservations
                 WHERE customer_id = %s AND special_requests IS NOT NULL AND special_requests <> ''
                 ORDER BY created_at DESC LIMIT 30",
                [$customerId]
            ), []));
        }
        $counts = [];
        foreach ($texts as $row) {
            $text = mb_strtolower((string) ($row['t'] ?? ''));
            if ($text === '') {
                continue;
            }
            foreach (self::SIGNALS as $key => $signal) {
                foreach ($signal['patterns'] as $pattern) {
                    if (preg_match($pattern, $text) === 1) {
                        $counts[$key] = ($counts[$key] ?? 0) + 1;
                        break;
                    }
                }
            }
            // "không ăn cay" cũng chứa "cay": đừng tính thành "thích cay".
            if (isset($counts['no_spicy'], $counts['spicy']) && preg_match('/không\s*(?:ăn\s*)?cay/u', $text) === 1) {
                $counts['spicy']--;
                if ($counts['spicy'] <= 0) {
                    unset($counts['spicy']);
                }
            }
        }
        arsort($counts);

        return $counts;
    }

    /**
     * Gợi ý món khách chưa thử: ưu tiên nhóm món khách hay gọi, gần tầm giá quen, phổ biến với khách khác;
     * loại món đụng tới dị ứng/kiêng (hải sản, cay), ưu tiên món chay nếu khách ăn chay.
     */
    private static function recommend(array $favorites, array $categories, array $signals, float $avgPrice, int $limit = 4): array
    {
        $triedIds = array_map(static fn (array $f): int => (int) $f['id'], $favorites);
        $catIds = array_map(static fn (array $c): int => (int) $c['id'], $categories);
        $pool = self::safe(static fn () => Database::fetchAll(
            "SELECT m.id, m.name, m.description, m.price, m.image_path, m.prep_time, m.category_id, c.name AS category_name,
                    COALESCE(p.qty, 0)::int AS popularity
             FROM menu_items m
             LEFT JOIN menu_categories c ON c.id = m.category_id
             LEFT JOIN (
                 SELECT oi.menu_item_id, SUM(oi.quantity) AS qty FROM order_items oi
                 JOIN orders o ON o.id = oi.order_id WHERE o.status <> 'cancelled' GROUP BY oi.menu_item_id
             ) p ON p.menu_item_id = m.id
             WHERE m.is_active = 1 AND m.image_path IS NOT NULL
             ORDER BY popularity DESC, m.id
             LIMIT 120"
        ), []);

        $scored = [];
        foreach ($pool as $item) {
            if (in_array((int) $item['id'], $triedIds, true)) {
                continue;
            }
            $text = mb_strtolower($item['name'] . ' ' . ($item['description'] ?? ''));
            if (isset($signals['no_seafood']) && self::mentions($text, self::SEAFOOD_WORDS)) {
                continue;
            }
            if (isset($signals['no_spicy']) && self::mentions($text, self::SPICY_WORDS)) {
                continue;
            }
            $score = min(30, (int) $item['popularity']);
            $rank = array_search((int) $item['category_id'], $catIds, true);
            if ($rank !== false) {
                $score += 40 - 12 * (int) $rank;
            }
            if ($avgPrice > 0) {
                $score += max(0, 15 - (int) (abs((float) $item['price'] - $avgPrice) / 10000));
            }
            if (isset($signals['vegetarian']) && self::isVegetarian($text)) {
                $score += 30;
            }
            if (isset($signals['spicy']) && self::mentions($text, self::SPICY_WORDS)) {
                $score += 15;
            }
            if (isset($signals['seafood']) && self::mentions($text, self::SEAFOOD_WORDS)) {
                $score += 15;
            }
            if (isset($signals['hotpot']) && self::mentions($text, ['lẩu', 'nướng'])) {
                $score += 15;
            }
            $item['reason'] = self::reason($item, $rank !== false, $signals, $text);
            $scored[] = [$score, $item];
        }
        usort($scored, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

        return array_map(static fn (array $s): array => $s[1], array_slice($scored, 0, $limit));
    }

    private static function reason(array $item, bool $inFavCategory, array $signals, string $text): string
    {
        if (isset($signals['vegetarian']) && self::isVegetarian($text)) {
            return 'Hợp khẩu vị chay';
        }
        if (isset($signals['hotpot']) && self::mentions($text, ['lẩu', 'nướng'])) {
            return 'Vì bạn hay ăn lẩu/nướng';
        }
        if ($inFavCategory && !empty($item['category_name'])) {
            return 'Cùng nhóm ' . mb_strtolower((string) $item['category_name']) . ' bạn hay gọi';
        }
        if ((int) $item['popularity'] > 0) {
            return 'Được nhiều khách gọi';
        }

        return 'Món bạn chưa thử';
    }

    /** Món chay: tên có chữ "chay", hoặc không nhắc tới thịt/hải sản nào và có rau/nấm/đậu… */
    private static function isVegetarian(string $text): bool
    {
        if (self::mentions($text, ['chay'])) {
            return true;
        }
        if (self::mentions($text, self::MEAT_WORDS) || self::mentions($text, self::SEAFOOD_WORDS)) {
            return false;
        }

        return self::mentions($text, ['rau', 'nấm', 'đậu', 'đậu hũ', 'đậu phụ', 'củ', 'quả', 'xôi', 'chè']);
    }

    private static function mentions(string $text, array $words): bool
    {
        foreach ($words as $word) {
            if (preg_match('/(?<![\p{L}])' . preg_quote($word, '/') . '(?![\p{L}])/u', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @template T @param callable():T $fn @param T $default @return T */
    private static function safe(callable $fn, mixed $default): mixed
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            try {
                Logger::warning('personalization: ' . $e->getMessage());
            } catch (Throwable) {
            }

            return $default;
        }
    }
}
