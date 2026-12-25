<?php
$stats = $stats ?? ['items' => 0, 'combos' => 0, 'categories' => 0];
$featured = $featured ?? [];
$combos = $combos ?? [];
$segmentLabel = ['medium' => 'Tầm trung', 'premium' => 'Cao cấp', 'vip' => 'VIP'];
$hasPersonal = !empty($personal) && !empty($me);
?>
<section class="home-section home-hero" id="home">
    <div class="home-hero__media">
        <picture>
            <source media="(max-width: 767px)" srcset="<?= asset('images/pages/hero-m.webp') ?>">
            <img src="<?= asset('images/pages/hero.webp') ?>" alt="Mẹt bánh Huế trên lá chuối: bảy đĩa sứ men lam bày bánh mặn, tôm cháy và rau thơm" width="1800" height="1100" fetchpriority="high">
        </picture>
    </div>
    <div class="container-ra home-hero__inner">
        <h1 class="home-hero__title">Bữa cơm Việt<br><em>trọn vị sum vầy</em></h1>
        <div class="home-hero__actions">
        <a class="btn-ra btn-ra--on-image home-hero__book" href="<?= url('/bookings/create') ?>">Đặt bàn</a>
        <form class="hero-ai-bar" data-hero-ai-form>
            <span class="hero-ai-bar__icon" aria-hidden="true"><img class="ai-logo" src="<?= asset('images/logo-mark.png') ?>" alt="" width="64" height="64"></span>
            <label class="visually-hidden" for="heroAiInput">Hỏi Trợ lý AI chọn món hoặc giữ bàn</label>
            <input id="heroAiInput" type="text" placeholder="Hỏi AI: 4 người, 800k, có bạn dị ứng hải sản" autocomplete="off">
            <button class="btn-ra" type="submit">Hỏi AI</button>
        </form>
        </div>
    </div>
</section>

<?php if ($hasPersonal): ?>
<section class="home-section home-for-you" id="for-you">
    <div class="container-ra">
        <?php $forYouVariant = 'home'; require __DIR__ . '/../partials/for-you.php'; ?>
    </div>
</section>
<?php endif; ?>

<section class="home-section home-menu" id="menu">
    <div class="container-ra">
        <div class="home-head">
            <div>
                <h2 class="section-title"><?= (int) $stats['items'] ?> món, chọn theo khẩu vị</h2>
            </div>
            <a class="link-line" href="<?= url('/menu') ?>">Xem tất cả món</a>
        </div>
    </div>
        <div class="dish-grid home-menu__grid">
            <?php foreach ($featured as $item): ?>
                <?php require __DIR__ . '/../partials/dish-card.php'; ?>
            <?php endforeach; ?>
        </div>
</section>

<section class="home-section home-combos" id="combos">
    <div class="container-ra">
        <div class="home-head">
            <div>
                <h2 class="section-title"><?= (int) $stats['combos'] ?> combo cho mọi dịp</h2>
                <p class="section-lead">Món đã chọn sẵn, giá trọn gói, đặt kèm khi giữ bàn.</p>
            </div>
            <a class="link-line" href="<?= url('/combos') ?>">Xem <?= (int) $stats['combos'] ?> combo</a>
        </div>
    </div>
        <div class="home-combos__grid">
            <?php foreach ($combos as $combo): ?>
                <a class="home-combo" href="<?= url('/combos#combo-' . (int) $combo['id']) ?>">
                    <img src="<?= e(dish_image($combo['image_path'] ?? null)) ?>" alt="" loading="lazy">
                    <span class="home-combo__shade" aria-hidden="true"></span>
                    <span class="home-combo__body">
                        <span class="home-combo__segment"><?= e($segmentLabel[$combo['segment']] ?? $combo['segment']) ?> · <?= (int) $combo['min_people'] ?>–<?= (int) $combo['max_people'] ?> người</span>
                        <span class="home-combo__name"><?= e((string) $combo['name']) ?></span>
                        <span class="home-combo__price"><?= e(format_money($combo['price'])) ?></span>
                        <span class="link-line link-line--light" aria-hidden="true">Xem combo</span>
                    </span>
                </a>
            <?php endforeach; ?>
        </div>
</section>

<section class="home-section home-split" id="visit">
    <div class="home-split__grid">
        <div class="home-split__media">
            <img class="home-split__img-main" src="<?= asset('images/pages/story.webp') ?>" srcset="<?= asset('images/pages/story-m.webp') ?> 900w, <?= asset('images/pages/story.webp') ?> 1400w" sizes="(max-width: 991px) 100vw, 50vw" alt="Phòng ăn tường trắng viền đen, tranh chim hạc, ghế mây và sàn gạch đen trắng" width="1400" height="1050" loading="lazy">
        </div>
        <div class="home-split__copy">
            <h2 class="section-title">Giữ vị quen,<br>làm kỹ từng món</h2>
            <p class="section-lead">
                Nồi nước dùng ninh lâu, bún phở đậm đà, món chính đơn giản nhưng làm kỹ.
                Bàn đủ rộng cho cả nhà, đủ gần để trò chuyện.
            </p>
            <dl class="home-visit">
                <div><dt>Giờ mở cửa</dt><dd>10:00 – 22:00 mỗi ngày</dd></div>
                <div><dt>Địa chỉ</dt><dd>Số 1 Đường Minh Hoạ, TP. Thái Nguyên</dd></div>
            </dl>
            <a class="btn-ra" href="<?= url('/bookings/create') ?>">Đặt bàn</a>
        </div>
    </div>
</section>
