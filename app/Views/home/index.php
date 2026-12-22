<?php
$stats = $stats ?? ['items' => 0, 'combos' => 0, 'categories' => 0];
$featured = $featured ?? [];
$combos = $combos ?? [];
$segmentLabel = ['medium' => 'Tầm trung', 'premium' => 'Cao cấp', 'vip' => 'VIP'];
$hasPersonal = !empty($personal) && !empty($me);
$sections = [['home', 'Chào mừng']];
if ($hasPersonal) {
    $sections[] = ['for-you', 'Dành cho bạn'];
}
$sections = array_merge($sections, [
    ['menu', 'Thực đơn'],
    ['combos', 'Combo'],
    ['visit', 'Ghé R&A'],
]);
// Số thứ tự hiển thị của từng phần (đổi khi có thêm phần "Dành cho bạn").
$num = static function (string $id) use ($sections): string {
    foreach ($sections as $i => [$sid]) {
        if ($sid === $id) {
            return sprintf('%02d', $i + 1);
        }
    }
    return '';
};
?>
<nav class="home-pager" aria-label="Các phần của trang chủ">
    <?php foreach ($sections as $i => [$id, $label]): ?>
        <a href="#<?= e($id) ?>" data-pager="<?= e($id) ?>" <?= $i === 0 ? 'aria-current="true"' : '' ?>>
            <span class="home-pager__num"><?= sprintf('%02d', $i + 1) ?></span>
            <span class="home-pager__label"><?= e($label) ?></span>
        </a>
    <?php endforeach; ?>
</nav>

<section class="home-section home-hero" id="home" data-section>
    <div class="home-hero__media">
        <picture>
            <source media="(max-width: 767px)" srcset="<?= asset('images/pages/hero-m.webp') ?>">
            <img src="<?= asset('images/pages/hero.webp') ?>" alt="Mẹt bún chả với chả nướng, bún tươi, rau thơm và bát nước chấm" width="1800" height="1100" fetchpriority="high">
        </picture>
    </div>
    <div class="container-ra home-hero__inner">
        <h1 class="home-hero__title">Bữa cơm Việt,<br><em>trọn vị sum vầy.</em></h1>
        <p class="home-hero__lead"><?= (int) $stats['items'] ?> món và <?= (int) $stats['combos'] ?> combo, từ tô phở một người đến bàn tiệc 12 khách.</p>
        <a class="btn-ra btn-ra--on-image home-hero__book" href="<?= url('/bookings/create') ?>">Đặt bàn</a>
        <form class="hero-ai-bar" data-hero-ai-form>
            <span class="hero-ai-bar__icon" aria-hidden="true"><img class="ai-logo" src="<?= asset('images/logo-mark.png') ?>" alt="" width="64" height="64"></span>
            <label class="visually-hidden" for="heroAiInput">Hỏi Trợ lý AI chọn món hoặc giữ bàn</label>
            <input id="heroAiInput" type="text" placeholder="Hỏi AI: 4 người, 800k, có bạn dị ứng hải sản" autocomplete="off">
            <button class="btn-ra" type="submit">Hỏi AI</button>
        </form>
    </div>
</section>

<?php if ($hasPersonal): ?>
<section class="home-section home-for-you" id="for-you" data-section>
    <div class="container-ra">
        <span class="kicker"><span class="kicker-index"><?= $num('for-you') ?></span>Dành riêng cho bạn</span>
        <?php $forYouVariant = 'home'; require __DIR__ . '/../partials/for-you.php'; ?>
    </div>
</section>
<?php endif; ?>

<section class="home-section home-menu" id="menu" data-section>
    <div class="container-ra">
        <div class="home-head">
            <div>
                <span class="kicker"><span class="kicker-index"><?= $num('menu') ?></span>Thực đơn</span>
                <h2 class="section-title"><?= (int) $stats['items'] ?> món, chọn theo khẩu vị.</h2>
            </div>
            <a class="btn-ra btn-ra--outline" href="<?= url('/menu') ?>">Xem tất cả món <i data-lucide="arrow-right" aria-hidden="true"></i></a>
        </div>
        <div class="dish-grid home-menu__grid">
            <?php foreach ($featured as $item): ?>
                <?php require __DIR__ . '/../partials/dish-card.php'; ?>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="home-section home-combos" id="combos" data-section>
    <div class="container-ra">
        <div class="home-head">
            <div>
                <span class="kicker kicker--light"><span class="kicker-index"><?= $num('combos') ?></span>Combo bàn &amp; tiệc</span>
                <h2 class="section-title"><?= (int) $stats['combos'] ?> combo cho mọi dịp.</h2>
                <p class="section-lead">Món đã chọn sẵn, giá trọn gói, đặt kèm khi giữ bàn.</p>
            </div>
            <a class="btn-ra btn-ra--on-image" href="<?= url('/combos') ?>">Xem <?= (int) $stats['combos'] ?> combo <i data-lucide="arrow-right" aria-hidden="true"></i></a>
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
                    </span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="home-section home-split" id="visit" data-section>
    <div class="container-ra home-split__grid">
        <div class="home-split__media">
            <img class="home-split__img-main" src="<?= asset('images/pages/story.webp') ?>" srcset="<?= asset('images/pages/story-m.webp') ?> 900w, <?= asset('images/pages/story.webp') ?> 1400w" sizes="(max-width: 991px) 100vw, 50vw" alt="Gian phòng tường vàng với bàn gỗ dài và đèn lồng vải" width="1400" height="1050" loading="lazy">
        </div>
        <div class="home-split__copy">
            <span class="kicker"><span class="kicker-index"><?= $num('visit') ?></span>Ghé R&amp;A</span>
            <h2 class="section-title">Giữ vị quen,<br>làm kỹ từng món.</h2>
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
