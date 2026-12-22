<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Database;
use App\Models\MenuItem;
use App\Services\PersonalizationService;

final class HomeController extends Controller
{
    public function index(): void
    {
        $combos = Database::fetchAll(
            "SELECT DISTINCT ON (segment) id, code, name, segment, price, min_people, max_people, description, image_path
             FROM combos WHERE is_active = 1
             ORDER BY segment, sort_order, id"
        );
        $order = ['medium' => 0, 'premium' => 1, 'vip' => 2];
        usort($combos, static fn (array $a, array $b): int => ($order[$a['segment']] ?? 9) <=> ($order[$b['segment']] ?? 9));

        $user = Auth::user();
        $this->view('home/index', [
            'me' => $user,
            'personal' => $user !== null ? PersonalizationService::forUser((int) $user['id']) : null,
            'bodyClass' => 'home-lacaph',
            'title' => '',
            'canonical' => '/',
            // Địa chỉ và số điện thoại trên trang là minh hoạ, nên không đưa cho máy tìm kiếm.
            'structured' => [[
                '@type' => 'Restaurant',
                'name' => 'R&A',
                'url' => url('/'),
                'image' => asset('images/og.jpg'),
                'logo' => asset('images/logo-mark.png'),
                'servesCuisine' => 'Vietnamese',
                'hasMenu' => url('/menu'),
                'acceptsReservations' => true,
                'openingHoursSpecification' => [
                    '@type' => 'OpeningHoursSpecification',
                    'dayOfWeek' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
                    'opens' => '10:00',
                    'closes' => '22:00',
                ],
            ]],
            'stats' => MenuItem::stats(),
            'featured' => MenuItem::featured(4),
            'combos' => $combos,
        ]);
    }
}
