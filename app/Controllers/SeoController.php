<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Database;

/** Tệp dành cho máy tìm kiếm. */
final class SeoController extends Controller
{
    public function robots(): void
    {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        echo "User-agent: *\n"
            . "Disallow: /admin\n"
            . "Disallow: /api/\n"
            . "Disallow: /profile\n"
            . "Disallow: /bookings\n"
            . "Disallow: /ai/history\n\n"
            . 'Sitemap: ' . url('/sitemap.xml') . "\n";
    }

    public function sitemap(): void
    {
        $xml = '';
        $add = static function (string $loc, ?string $updated = null) use (&$xml): void {
            $xml .= '  <url><loc>' . e($loc) . '</loc>' . ($updated !== null ? '<lastmod>' . date('Y-m-d', strtotime($updated)) . '</lastmod>' : '') . "</url>\n";
        };
        $add(url('/'));
        $add(url('/menu'));
        $add(url('/combos'));
        foreach (Database::fetchAll('SELECT id FROM menu_categories WHERE is_active = 1 ORDER BY sort_order, id') as $category) {
            $add(url('/menu?category=' . (int) $category['id']));
        }
        foreach (Database::fetchAll('SELECT id, name, updated_at FROM menu_items WHERE is_active = 1 ORDER BY id') as $item) {
            $add(dish_url($item), (string) $item['updated_at']);
        }
        header('Content-Type: application/xml; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n" . $xml . '</urlset>' . "\n";
    }
}
