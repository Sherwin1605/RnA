<?php
/**
 * Thẻ cho máy tìm kiếm và ảnh xem trước khi chia sẻ.
 * View đặt $canonical (đường dẫn) thì trang được vào chỉ mục; không đặt thì noindex.
 * Tuỳ chọn: $metaDescription, $ogImage (URL đầy đủ), $structured (các nút JSON-LD).
 */
$description = $metaDescription ?? 'R&A, nhà hàng Việt truyền thống: phở, bún, lẩu, món nướng và combo cho bàn tiệc. Xem thực đơn có giá, đặt bàn trực tuyến và hỏi AI chọn món.';
$indexable = isset($canonical) && http_response_code() === 200;
$shareImage = $ogImage ?? asset('images/og.jpg');
?>
    <meta name="description" content="<?= e($description) ?>">
<?php if (!$indexable): ?>
    <meta name="robots" content="noindex">
<?php else: ?>
    <link rel="canonical" href="<?= e(url($canonical)) ?>">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="R&amp;A">
    <meta property="og:locale" content="vi_VN">
    <meta property="og:title" content="<?= e($pageTitle) ?>">
    <meta property="og:description" content="<?= e($description) ?>">
    <meta property="og:url" content="<?= e(url($canonical)) ?>">
    <meta property="og:image" content="<?= e($shareImage) ?>">
    <meta name="twitter:card" content="summary_large_image">
<?php if (!empty($structured)): ?>
    <script type="application/ld+json"><?= json_encode(['@context' => 'https://schema.org', '@graph' => $structured], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?php endif; ?>
<?php endif; ?>
