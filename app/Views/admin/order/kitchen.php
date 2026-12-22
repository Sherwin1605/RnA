<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h1 class="h4 mb-0">Màn hình bếp</h1>
        <p class="text-muted small mb-0"><?= count($orders) ?> đơn đang chờ món, đơn chờ lâu nhất ở đầu. Trang tự cập nhật mỗi 20 giây.</p>
    </div>
    <a class="btn btn-outline-secondary" href="<?= url('/admin/orders') ?>">← Đơn hàng</a>
</div>

<?php if ($orders === []): ?>
    <p class="text-muted">Không còn món nào phải làm.</p>
<?php endif; ?>
<div class="kitchen-grid">
    <?php foreach ($orders as $order): ?>
        <section class="kitchen-ticket" aria-label="Đơn <?= e((string) $order['code']) ?>">
            <header>
                <strong><?= $order['table_no'] !== null ? 'Bàn ' . e((string) $order['table_no']) : e(status_text((string) $order['order_type'])) ?></strong>
                <span><?= e(format_date($order['updated_at'], 'H:i')) ?> · <?= e((string) $order['code']) ?></span>
            </header>
            <ul>
                <?php foreach ($order['items'] as $item): ?>
                    <li><b><?= (int) $item['quantity'] ?>×</b> <?= e((string) $item['name']) ?><?php if (!empty($item['notes'])): ?><em><?= e((string) $item['notes']) ?></em><?php endif; ?></li>
                <?php endforeach; ?>
            </ul>
            <?php if (!empty($order['notes'])): ?><p>Ghi chú: <?= e((string) $order['notes']) ?></p><?php endif; ?>
            <?php if (can('order.manage') || current_user_role() === 'kitchen'): ?>
                <form method="post" action="<?= url('/admin/orders/' . (int) $order['id'] . '/status') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="back" value="kitchen">
                    <button class="btn btn-app w-100" type="submit" name="status" value="served">Đã ra món</button>
                </form>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</div>
<script>setTimeout(function () { location.replace('<?= url('/admin/orders/kitchen') ?>'); }, 20000);</script>
