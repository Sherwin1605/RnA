<?php
/**
 * Khối "Dành riêng cho bạn": sở thích, món hay gọi nhất, combo đã đặt và gợi ý món mới.
 * Cần $personal (PersonalizationService::forUser) và $me (người dùng đang đăng nhập).
 * $forYouVariant: 'home' (một phần của trang chủ) hoặc 'menu' (đầu trang Tất cả món).
 */
$personal = $personal ?? null;
if (!is_array($personal) || empty($me)) {
    return;
}
$forYouVariant = $forYouVariant ?? 'menu';
$nameParts = preg_split('/\s+/u', trim((string) ($me['full_name'] ?? ''))) ?: [];
$firstName = (string) (end($nameParts) ?: 'bạn');
if (preg_match('/^\d+$/', $firstName) === 1 || mb_strlen($firstName) < 2) {
    $firstName = trim((string) ($me['full_name'] ?? '')) ?: 'bạn';
}
$favorites = array_slice($personal['favorites'], 0, 4);
$combosUsed = array_slice($personal['combos'], 0, 2);
$recs = array_slice($personal['recommendations'], 0, 4);
$prefs = $personal['preferences'];
$segmentLabel = ['medium' => 'Tầm trung', 'premium' => 'Cao cấp', 'vip' => 'VIP'];

$askParts = array_map(static fn (array $p): string => mb_strtolower($p['label']), array_slice($prefs, 0, 4));
$favNames = array_map(static fn (array $f): string => (string) $f['name'], array_slice($favorites, 0, 3));
$aiPrompt = 'Gợi ý giúp mình vài món mới hợp khẩu vị'
    . ($askParts ? ' (' . implode(', ', $askParts) . ')' : '')
    . ($favNames ? '. Mình hay gọi ' . implode(', ', $favNames) : '') . '.';
?>
<div class="for-you for-you--<?= e($forYouVariant) ?>">
    <div class="for-you__head">
        <div>
            <?php if ($forYouVariant === 'menu'): ?>
                <span class="kicker"><span class="kicker-index">★</span>Dành riêng cho bạn</span>
            <?php endif; ?>
            <h2 class="for-you__title">
                <?= $personal['has_history'] ? 'Chào ' . e($firstName) . ', đây là khẩu vị của bạn.' : 'Chào ' . e($firstName) . ', cùng tìm món hợp vị nhé.' ?>
            </h2>
            <?php if ($personal['has_history']): ?>
                <p class="for-you__lead">
                    Dựa trên <?= (int) $personal['stats']['orders'] ?> lần gọi món, <?= (int) $personal['stats']['bookings'] ?> lần đặt bàn và những gì bạn đã nhắn với Trợ lý R&amp;A.
                </p>
            <?php else: ?>
                <p class="for-you__lead">Bạn chưa gọi món hay đặt bàn lần nào. Sau bữa đầu tiên, R&amp;A sẽ ghi nhớ món bạn thích để gợi ý đúng hơn.</p>
            <?php endif; ?>
        </div>
        <button class="btn-ra btn-ra--outline btn-ra--sm" type="button" data-ai-open-drawer data-ai-prompt="<?= e($aiPrompt) ?>">
            <img class="ai-logo" src="<?= asset('images/logo-mark.png') ?>" alt="" width="64" height="64"> Hỏi AI theo khẩu vị
        </button>
    </div>

    <?php if ($prefs !== []): ?>
        <ul class="for-you__prefs" aria-label="Sở thích của bạn">
            <?php foreach ($prefs as $pref): ?>
                <li title="<?= e($pref['detail']) ?>"><i data-lucide="<?= e($pref['icon']) ?>" aria-hidden="true"></i><?= e($pref['label']) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <div class="for-you__cols">
        <?php if ($favorites !== [] || $combosUsed !== []): ?>
            <section class="for-you__col" aria-labelledby="forYouFav-<?= e($forYouVariant) ?>">
                <h3 class="for-you__subhead" id="forYouFav-<?= e($forYouVariant) ?>"><i data-lucide="heart" aria-hidden="true"></i> Bạn gọi nhiều nhất</h3>
                <ol class="for-you__list">
                    <?php foreach ($favorites as $i => $fav): ?>
                        <li>
                            <a class="for-you__item" href="<?= url('/menu/' . (int) $fav['id']) ?>">
                                <span class="for-you__rank"><?= $i + 1 ?></span>
                                <img src="<?= e(dish_image($fav['image_path'] ?? null)) ?>" alt="" loading="lazy" width="120" height="120">
                                <span class="for-you__item-body">
                                    <strong><?= e((string) $fav['name']) ?></strong>
                                    <span><?= e(format_money($fav['price'])) ?> · đã gọi <?= (int) $fav['times'] ?> phần</span>
                                </span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                    <?php foreach ($combosUsed as $combo): ?>
                        <li>
                            <a class="for-you__item" href="<?= url('/bookings/create?type=party&party_size=' . (int) $combo['max_people'] . '&note=' . rawurlencode('Đặt kèm combo ' . $combo['code'] . ' – ' . $combo['name'])) ?>">
                                <span class="for-you__rank"><i data-lucide="users" aria-hidden="true"></i></span>
                                <img src="<?= e(dish_image($combo['image_path'] ?? null)) ?>" alt="" loading="lazy" width="120" height="120">
                                <span class="for-you__item-body">
                                    <strong><?= e((string) $combo['code']) ?> · <?= e((string) $combo['name']) ?></strong>
                                    <span><?= e(format_money($combo['price'])) ?> · đã đặt <?= (int) $combo['times'] ?> lần · đặt lại</span>
                                </span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </section>
        <?php endif; ?>

        <?php if ($recs !== []): ?>
            <section class="for-you__col" aria-labelledby="forYouRec-<?= e($forYouVariant) ?>">
                <h3 class="for-you__subhead" id="forYouRec-<?= e($forYouVariant) ?>"><i data-lucide="wand-sparkles" aria-hidden="true"></i> <?= $personal['has_history'] ? 'Có thể bạn sẽ thích' : 'Món được yêu thích' ?></h3>
                <ul class="for-you__list">
                    <?php foreach ($recs as $rec): ?>
                        <li>
                            <a class="for-you__item" href="<?= url('/menu/' . (int) $rec['id']) ?>">
                                <img src="<?= e(dish_image($rec['image_path'] ?? null)) ?>" alt="" loading="lazy" width="120" height="120">
                                <span class="for-you__item-body">
                                    <strong><?= e((string) $rec['name']) ?></strong>
                                    <span><?= e(format_money($rec['price'])) ?> · <?= e((string) $rec['reason']) ?></span>
                                </span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>
    </div>
</div>
