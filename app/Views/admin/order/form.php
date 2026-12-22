<?php
$isNew = $order === null;
$was = static fn (string $key): string => is_scalar($draft[$key] ?? null) ? (string) $draft[$key] : '';
$oldItems = is_array($draft['items'] ?? null) ? $draft['items'] : [];
$categories = array_values(array_unique(array_map(static fn (array $d): string => (string) ($d['category_name'] ?? 'Khác'), $dishes)));
?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h1 class="h4 mb-0"><?= $isNew ? 'Tạo đơn' : 'Gọi thêm món' ?></h1>
        <p class="text-muted small mb-0"><?= $isNew ? 'Chọn bàn, chọn món rồi gửi bếp.' : 'Đơn ' . e((string) $order['code']) . ($order['table_no'] !== null ? ' · Bàn ' . e((string) $order['table_no']) : '') ?></p>
    </div>
    <a class="btn btn-outline-secondary" href="<?= url($isNew ? '/admin/orders' : '/admin/orders/' . (int) $order['id']) ?>">← Quay lại</a>
</div>

<form method="post" action="<?= url($isNew ? '/admin/orders' : '/admin/orders/' . (int) $order['id'] . '/items') ?>" class="order-form" id="orderForm" data-vat="<?= \App\Services\OrderService::vatPercent() ?>">
    <?= csrf_field() ?>
    <div class="order-form__main">
        <?php if ($isNew): ?>
        <fieldset class="card app-card card-body">
            <legend class="h6">1. Bàn</legend>
            <div class="order-types">
                <label><input type="radio" name="order_type" value="dine_in" <?= $was('order_type') !== 'takeaway' ? 'checked' : '' ?>> Ăn tại bàn</label>
                <label><input type="radio" name="order_type" value="takeaway" <?= $was('order_type') === 'takeaway' ? 'checked' : '' ?>> Mang đi</label>
            </div>
            <div class="order-tables" id="orderTables">
                <?php foreach ($tables as $table): ?>
                    <?php if ($table['open_order_id'] !== null): ?>
                        <a class="order-table is-busy" href="<?= url('/admin/orders/' . (int) $table['open_order_id']) ?>">
                            <strong><?= e((string) $table['table_no']) ?></strong><small>Đang có đơn</small>
                        </a>
                    <?php else: ?>
                        <label class="order-table">
                            <input type="radio" name="table_id" value="<?= (int) $table['id'] ?>" <?= checked($was('table_id'), $table['id']) ?>>
                            <strong><?= e((string) $table['table_no']) ?></strong>
                            <small><?= (int) $table['capacity'] ?> chỗ · <?= e((string) ($table['zone_name'] ?? '')) ?></small>
                            <?php if ($table['bookings'] !== []): ?><small class="order-table__booked">Đặt <?= e(substr((string) $table['bookings'][0]['start_time'], 0, 5)) ?></small><?php endif; ?>
                        </label>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
            <?php foreach ($tables as $table): ?>
                <?php if ($table['open_order_id'] === null && $table['bookings'] !== []): ?>
                    <div class="order-booking" data-bookings-for="<?= (int) $table['id'] ?>" hidden>
                        <label class="form-label" for="res<?= (int) $table['id'] ?>">Khách đã đặt bàn <?= e((string) $table['table_no']) ?> hôm nay</label>
                        <select class="form-select" id="res<?= (int) $table['id'] ?>" name="reservation_id" disabled>
                            <option value="">Không, đây là khách khác</option>
                            <?php foreach ($table['bookings'] as $b): ?>
                                <option value="<?= (int) $b['id'] ?>"><?= e(substr((string) $b['start_time'], 0, 5) . ' · ' . $b['full_name'] . ' · ' . $b['party_size'] . ' khách' . ((float) $b['deposit_paid'] > 0 ? ' · đã cọc ' . format_money($b['deposit_paid']) : '')) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </fieldset>
        <?php endif; ?>

        <fieldset class="card app-card card-body">
            <legend class="h6"><?= $isNew ? '2. Món' : 'Món' ?></legend>
            <div class="order-filter">
                <input class="form-control" type="search" id="dishSearch" placeholder="Tìm món, gõ không dấu cũng được" aria-label="Tìm món">
                <select class="form-select" id="dishCategory" aria-label="Nhóm món">
                    <option value="">Tất cả nhóm</option>
                    <?php foreach ($categories as $category): ?><option><?= e($category) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="order-dishes" id="orderDishes">
                <?php foreach ($dishes as $dish): $id = (int) $dish['id']; $picked = is_array($oldItems[$id] ?? null) ? $oldItems[$id] : []; ?>
                    <div class="order-dish" data-name="<?= e((string) $dish['name']) ?>" data-category="<?= e((string) ($dish['category_name'] ?? 'Khác')) ?>" data-price="<?= (float) $dish['price'] ?>">
                        <img class="thumb-sm" src="<?= e(dish_image($dish['image_path'] ?? null)) ?>" alt="" width="48" height="48" loading="lazy">
                        <div class="order-dish__text"><strong><?= e((string) $dish['name']) ?></strong><small><?= e(format_money($dish['price'])) ?></small></div>
                        <div class="order-stepper">
                            <button type="button" data-step="-1" aria-label="Bớt <?= e((string) $dish['name']) ?>">−</button>
                            <input type="number" name="items[<?= $id ?>][qty]" min="0" max="99" value="<?= (int) ($picked['qty'] ?? 0) ?>" aria-label="Số phần <?= e((string) $dish['name']) ?>">
                            <button type="button" data-step="1" aria-label="Thêm <?= e((string) $dish['name']) ?>">+</button>
                        </div>
                        <input class="form-control order-dish__note" name="items[<?= $id ?>][note]" maxlength="255" value="<?= e((string) ($picked['note'] ?? '')) ?>" placeholder="Ghi chú cho bếp, ví dụ: không hành" aria-label="Ghi chú <?= e((string) $dish['name']) ?>">
                    </div>
                <?php endforeach; ?>
            </div>
            <p class="text-muted" id="dishEmpty" hidden>Không có món nào khớp.</p>
        </fieldset>
    </div>

    <aside class="order-form__cart card app-card card-body" aria-live="polite">
        <h2 class="h6 text-uppercase text-muted">Đơn đang chọn</h2>
        <ul id="cartLines"></ul>
        <p class="text-muted" id="cartEmpty">Chưa chọn món nào.</p>
        <dl>
            <dt>Tạm tính</dt><dd id="cartSub">0 ₫</dd>
            <dt>Thuế <?= \App\Services\OrderService::vatPercent() ?>%</dt><dd id="cartTax">0 ₫</dd>
            <dt><strong><?= $isNew ? 'Tổng' : 'Cộng thêm' ?></strong></dt><dd><strong id="cartTotal">0 ₫</strong></dd>
        </dl>
        <?php if ($isNew): ?>
            <label class="form-label" for="phone">SĐT khách (không bắt buộc)</label>
            <input class="form-control mb-2" id="phone" name="phone" type="tel" inputmode="tel" maxlength="20" value="<?= e($was('phone')) ?>">
            <label class="form-label" for="notes">Ghi chú đơn</label>
            <textarea class="form-control mb-3" id="notes" name="notes" rows="2" maxlength="500"><?= e($was('notes')) ?></textarea>
        <?php endif; ?>
        <button class="btn btn-app w-100" type="submit" id="orderSubmit">Gửi bếp</button>
    </aside>
</form>
<script src="<?= asset('js/order-form.js') ?>" defer></script>
