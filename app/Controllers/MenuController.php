<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Response;
use App\Core\TextSearch;
use App\Models\MenuItem;
use App\Services\PersonalizationService;

final class MenuController extends Controller
{
    private const PER_PAGE = 24;

    public function index(): void
    {
        $q = trim((string) ($this->request()->input('q', '') ?? ''));
        $categoryInput = trim((string) ($this->request()->input('category', '0') ?? '0'));
        if ($categoryInput === 'combo') {
            Response::redirect(url('/combos'));
        }
        $categoryId = (int) $categoryInput;
        $maxPrice = (float) ($this->request()->input('max_price', 0) ?? 0);
        $sort = (string) ($this->request()->input('sort', 'featured') ?? 'featured');
        $page = max(1, (int) ($this->request()->input('page', 1) ?? 1));

        $where = ' WHERE m.is_active = 1';
        $params = [];
        if ($q !== '') {
            [$match, $params] = TextSearch::where(['m.name', 'm.description'], $q);
            $where .= ' AND ' . $match;
        }
        if ($categoryId > 0) {
            $where .= ' AND m.category_id = %s';
            $params[] = $categoryId;
        }
        if ($maxPrice > 0) {
            $where .= ' AND m.price <= %s';
            $params[] = $maxPrice;
        }
        $orderSql = match ($sort) {
            'price_asc' => 'ORDER BY m.price ASC, m.name ASC',
            'price_desc' => 'ORDER BY m.price DESC, m.name ASC',
            'name' => 'ORDER BY m.name ASC',
            default => 'ORDER BY c.sort_order, m.id',
        };

        $orderParams = [];
        if ($q !== '' && $sort === 'featured') {
            // Món trùng tên đứng trước món chỉ nhắc tới trong mô tả.
            [$nameMatch, $orderParams] = TextSearch::where(['m.name'], $q);
            $orderSql = 'ORDER BY (CASE WHEN ' . $nameMatch . ' THEN 0 ELSE 1 END), c.sort_order, m.id';
        }

        $total = (int) Database::fetchValue('SELECT COUNT(*) FROM menu_items m' . $where, $params, 0);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($page, $pages);
        $items = Database::fetchAll(
            'SELECT m.*, c.name AS category_name
             FROM menu_items m
             LEFT JOIN menu_categories c ON c.id = m.category_id' . $where . ' ' . $orderSql
            . ' LIMIT ' . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE),
            [...$params, ...$orderParams]
        );

        $categories = Database::fetchAll('SELECT * FROM menu_categories WHERE is_active = 1 ORDER BY sort_order, name');
        $activeCategory = null;
        foreach ($categories as $category) {
            if ((int) $category['id'] === $categoryId) {
                $activeCategory = $category;
            }
        }

        // Khối "Dành cho bạn" chỉ hiện ở trang đầu của "Tất cả món", không lọc/tìm kiếm.
        $user = Auth::user();
        $showPersonal = $user !== null && $q === '' && $categoryId === 0 && $maxPrice <= 0 && $page === 1;

        // Trang lọc giá, sắp xếp và tìm kiếm trùng nội dung nên không khai báo địa chỉ chuẩn (không vào chỉ mục).
        $canonical = [];
        if ($q === '' && $maxPrice <= 0 && $sort === 'featured' && ($categoryId === 0 || $activeCategory !== null)) {
            $query = http_build_query(array_filter(['category' => $categoryId, 'page' => $page > 1 ? $page : 0]));
            $canonical = ['canonical' => '/menu' . ($query !== '' ? '?' . $query : '')];
        }

        $this->view('menu/index', $canonical + [
            'metaDescription' => ($activeCategory !== null ? 'Nhóm ' . $activeCategory['name'] . ' tại nhà hàng R&A' : 'Thực đơn nhà hàng R&A') . ': ' . $total . ' món Việt có ảnh, giá, nguyên liệu và thời gian chế biến. Đặt bàn trực tuyến.',
            'me' => $user,
            'personal' => $showPersonal ? PersonalizationService::forUser((int) $user['id']) : null,
            'title' => $activeCategory !== null ? (string) $activeCategory['name'] : 'Thực đơn',
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'stats' => MenuItem::stats(),
            'categories' => $categories,
            'activeCategory' => $activeCategory,
            'filters' => ['q' => $q, 'category' => $categoryId, 'max_price' => $maxPrice, 'sort' => $sort],
        ]);
    }

    public function show(string $id): void
    {
        if (preg_match('/^(?:[a-z0-9-]*-)?(\d+)$/', $id, $found) !== 1) {
            Response::abort(404, 'Món không tồn tại hoặc đã ngừng bán.');
        }
        $item = Database::fetchOne(
            'SELECT m.*, c.name AS category_name
             FROM menu_items m
             LEFT JOIN menu_categories c ON c.id = m.category_id
             WHERE m.id = %s AND m.is_active = 1',
            [(int) $found[1]],
        );
        if ($item === null) {
            Response::abort(404, 'Món không tồn tại hoặc đã ngừng bán.');
        }
        $path = (string) parse_url(dish_url($item), PHP_URL_PATH);
        if ($path !== '/menu/' . $id) {
            Response::redirect(dish_url($item), 301);
        }

        $ingredients = Database::fetchAll(
            'SELECT i.name, i.unit, mii.quantity
             FROM menu_item_ingredients mii
             JOIN ingredients i ON i.id = mii.ingredient_id
             WHERE mii.menu_item_id = %s
             ORDER BY (CASE WHEN i.unit IN (\'kg\', \'lít\') THEN mii.quantity ELSE 0 END) DESC, i.name',
            [(int) $item['id']],
        );
        $related = Database::fetchAll(
            'SELECT m.id, m.name, m.description, m.price, m.image_path, m.prep_time, c.name AS category_name
             FROM menu_items m
             LEFT JOIN menu_categories c ON c.id = m.category_id
             WHERE m.is_active = 1 AND m.id <> %s AND m.category_id = %s
             ORDER BY (m.image_path IS NULL), abs(m.price - %s), m.id
             LIMIT 4',
            [(int) $item['id'], (int) $item['category_id'], (float) $item['price']],
        );

        $image = dish_image($item['image_path'] ?? null);
        $crumb = static fn (int $position, string $name, string $url): array => ['@type' => 'ListItem', 'position' => $position, 'name' => $name, 'item' => $url];
        $this->view('menu/show', [
            'title' => (string) $item['name'],
            'item' => $item,
            'ingredients' => $ingredients,
            'related' => $related,
            'canonical' => $path,
            'metaDescription' => $item['name'] . ' giá ' . number_format((float) $item['price'], 0, ',', '.') . ' ₫ tại nhà hàng R&A. ' . truncate((string) ($item['description'] ?? ''), 110),
            'ogImage' => $image,
            'structured' => [
                array_filter([
                    '@type' => 'MenuItem',
                    'name' => (string) $item['name'],
                    'description' => (string) ($item['description'] ?? ''),
                    'image' => $image,
                    'url' => url($path),
                    'offers' => ['@type' => 'Offer', 'price' => (float) $item['price'], 'priceCurrency' => 'VND', 'availability' => 'https://schema.org/InStock'],
                ]),
                ['@type' => 'BreadcrumbList', 'itemListElement' => [
                    $crumb(1, 'Thực đơn', url('/menu')),
                    $crumb(2, (string) $item['name'], url($path)),
                ]],
            ],
        ]);
    }
}
