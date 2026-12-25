<?php
/** Thẻ món dùng chung. Cần biến $item (id, name, price, image_path, prep_time, category_name). */
$cardHeading = $cardHeading ?? 'h3';
$cardFacts = array_filter([(string) ($item['category_name'] ?? ''), !empty($item['prep_time']) ? (int) $item['prep_time'] . ' phút' : '']);
?>
<article class="dish-card">
    <div class="dish-card__media">
        <img src="<?= e(dish_image($item['image_path'] ?? null)) ?>" alt="" loading="lazy" width="800" height="800">
    </div>
    <div class="dish-card__body">
        <<?= $cardHeading ?> class="dish-card__name"><a href="<?= dish_url($item) ?>"><?= e((string) $item['name']) ?></a></<?= $cardHeading ?>>
        <span class="price-ra dish-card__price"><?= e(format_money($item['price'] ?? 0)) ?></span>
        <?php if ($cardFacts !== []): ?><span class="dish-card__facts"><?= e(implode(' · ', $cardFacts)) ?></span><?php endif; ?>
    </div>
</article>
