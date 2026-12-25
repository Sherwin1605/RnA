<?php
use App\Core\Auth;

$navCategories = header_categories();
$currentPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$isActive = static fn (string $prefix): bool => $prefix === '/' ? $currentPath === '/' : str_starts_with($currentPath, $prefix);
$headerUser = Auth::user();
$activeCategory = str_starts_with($currentPath, '/menu') ? (int) ($_GET['category'] ?? 0) : 0;
$canAdmin = $headerUser !== null && (Auth::can('report.view') || Auth::can('menu.manage') || Auth::can('booking.manage') || Auth::can('order.manage'));
?>
<div class="ra-topbar">
    <p>Chưa biết ăn gì? <a href="<?= url('/ai') ?>">Hỏi Trợ lý AI</a></p>
    <?php if ($headerUser === null): ?><a class="ra-topbar__aside" href="<?= url('/register') ?>"><i data-lucide="mail" aria-hidden="true"></i> Tạo tài khoản</a><?php endif; ?>
</div>
<header class="ra-header" id="raHeader">
    <div class="ra-header__bar container-ra">
        <nav class="ra-tabs" aria-label="Khu vực">
            <a href="<?= url('/') ?>" <?= !$isActive('/ai') ? 'aria-current="true"' : '' ?>>Nhà hàng</a>
            <a href="<?= url('/ai') ?>" <?= $isActive('/ai') ? 'aria-current="page"' : '' ?>>Trợ lý AI</a>
            <?php if ($canAdmin): ?><a href="<?= url('/admin') ?>">Quản trị</a><?php endif; ?>
        </nav>

        <a class="ra-brand" href="<?= url('/') ?>" aria-label="R&amp;A — Nhà hàng Việt — trang chủ">
            <img class="ra-brand__mark" src="<?= asset('images/logo-mark.png') ?>" alt="" width="48" height="48">
            <span class="ra-brand__name">R&amp;A</span>
        </a>

        <div class="ra-header__actions">
            <a class="ra-header__link ra-header__book" href="<?= url('/bookings/create') ?>"><i data-lucide="calendar-plus" aria-hidden="true"></i> <span>Đặt bàn</span></a>
            <?php if ($headerUser === null): ?>
                <a class="ra-header__link" href="<?= url('/login') ?>"><i data-lucide="user" aria-hidden="true"></i> <span>Đăng nhập</span></a>
            <?php else: ?>
                <div class="ra-dropdown ra-account" data-ra-dropdown>
                    <button class="ra-header__link ra-account__toggle" type="button" aria-expanded="false" aria-controls="raAccountMenu" aria-label="Tài khoản của <?= e(current_user_name()) ?>">
                        <i data-lucide="user" aria-hidden="true"></i> <span>Tài khoản</span>
                    </button>
                    <div class="ra-dropdown__panel ra-dropdown__panel--right" id="raAccountMenu">
                        <div class="ra-dropdown__col">
                            <span class="ra-dropdown__title"><?= e(current_user_name()) ?></span>
                            <a href="<?= url('/bookings') ?>">Đặt bàn của tôi</a>
                            <a href="<?= url('/ai/history') ?>">Lịch sử tư vấn AI</a>
                            <a href="<?= url('/profile') ?>">Hồ sơ</a>
                            <?php if ($canAdmin): ?><a href="<?= url('/admin') ?>">Trang quản trị</a><?php endif; ?>
                            <form action="<?= url('/logout') ?>" method="post">
                                <?= csrf_field() ?>
                                <button type="submit" class="ra-dropdown__button">Đăng xuất</button>
                            </form>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
            <button class="ra-icon-btn ra-search-toggle" type="button" data-ra-search-toggle aria-label="Tìm món" aria-controls="raSearchPanel" aria-expanded="false">
                <i data-lucide="search" aria-hidden="true"></i>
            </button>
            <button class="ra-icon-btn ra-menu-toggle" type="button" data-ra-menu-toggle aria-label="Mở menu" aria-controls="raMobileMenu" aria-expanded="false">
                <i data-lucide="menu" aria-hidden="true"></i>
            </button>
        </div>
    </div>

    <div class="ra-header__row container-ra">
        <nav class="ra-nav" aria-label="Điều hướng chính">
            <a class="ra-nav__link" href="<?= url('/menu') ?>" <?= $currentPath === '/menu' && $activeCategory === 0 ? 'aria-current="page"' : '' ?>>Tất cả món</a>
            <?php foreach ($navCategories as $category): ?>
                <a class="ra-nav__link" href="<?= url('/menu?category=' . (int) $category['id']) ?>" <?= $activeCategory === (int) $category['id'] ? 'aria-current="page"' : '' ?>><?= e($category['name']) ?></a>
            <?php endforeach; ?>
            <a class="ra-nav__link" href="<?= url('/combos') ?>" <?= $isActive('/combos') ? 'aria-current="page"' : '' ?>>Combo trọn gói</a>
        </nav>
        <form class="ra-find" action="<?= url('/menu') ?>" method="get" role="search">
            <label class="visually-hidden" for="raFindInput">Tìm món trong thực đơn</label>
            <input id="raFindInput" name="q" type="search" placeholder="Bạn muốn ăn gì?" autocomplete="off">
            <button type="submit" aria-label="Tìm"><i data-lucide="search" aria-hidden="true"></i></button>
        </form>
    </div>

    <div class="ra-search" id="raSearchPanel" hidden>
        <form class="ra-search__form container-ra" action="<?= url('/menu') ?>" method="get" role="search">
            <label class="visually-hidden" for="raSearchInput">Tìm món trong thực đơn</label>
            <i data-lucide="search" aria-hidden="true"></i>
            <input id="raSearchInput" name="q" type="search" placeholder="Tìm phở, bún, lẩu, combo..." autocomplete="off">
            <button class="btn-ra btn-ra--sm" type="submit">Tìm</button>
        </form>
    </div>

    <div class="ra-mobile" id="raMobileMenu" hidden>
        <nav class="ra-mobile__nav container-ra" aria-label="Menu di động">
            <a href="<?= url('/') ?>">Trang chủ</a>
            <a href="<?= url('/menu') ?>">Thực đơn</a>
            <a href="<?= url('/combos') ?>">Combo bàn &amp; tiệc</a>
            <a href="<?= url('/bookings/create') ?>">Đặt bàn/tiệc</a>
            <a href="<?= url('/ai') ?>">Tư vấn AI</a>
            <?php if ($headerUser === null): ?>
                <a href="<?= url('/login') ?>">Đăng nhập</a>
                <a href="<?= url('/register') ?>">Đăng ký</a>
            <?php else: ?>
                <a href="<?= url('/bookings') ?>">Đặt bàn của tôi</a>
                <a href="<?= url('/ai/history') ?>">Lịch sử tư vấn AI</a>
                <a href="<?= url('/profile') ?>">Hồ sơ</a>
                <?php if ($canAdmin): ?><a href="<?= url('/admin') ?>">Trang quản trị</a><?php endif; ?>
            <?php endif; ?>
        </nav>
    </div>
</header>
