<?php
declare(strict_types=1);

/**
 * Kiểm thử bổ sung cho đợt hoàn thiện giao diện (TCX-xx): khung trang chung,
 * ảnh món, trang đặt cọc, quản lý nhóm món và combo.
 * Chạy sau khi PHP :8000 đang chạy với CSDL seed. Không ghi đè minh chứng core.
 */

require __DIR__ . '/test_lib.php';

function no_php_errors(string $html): bool
{
    return !preg_match('/(Warning|Notice|Deprecated|Fatal error|Parse error):/', $html);
}

/** POST form như trình duyệt (Accept HTML, không theo redirect). */
function form_post(string $path, array $fields, array $session): array
{
    $ch = curl_init(BASE . $path);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEFILE => $session['jar'], CURLOPT_COOKIEJAR => $session['jar'],
        CURLOPT_HTTPHEADER => ['Accept: text/html'],
        CURLOPT_POSTFIELDS => http_build_query($fields + ['csrf_token' => $session['csrf']])]);
    $body = (string) curl_exec($ch);
    $out = ['code' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'location' => (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL), 'raw' => $body];
    curl_close($ch);
    return $out;
}

// Xoá cache HTML công khai để không đọc bản cũ.
foreach (glob('/tmp/restaurant-management-cache/*') ?: [] as $f) @unlink($f);

$admin = login('admin@demo.local', 'Admin123!');
$customer = login('customer@demo.local', 'Customer123!');

// TCX-01: khung trang chung cho mọi trang công khai
$pub = [];
foreach (['/', '/menu', '/menu/1', '/combos', '/ai', '/login', '/register'] as $path) {
    $r = page($path, $path === '/ai' ? $customer['jar'] : null); // /ai yêu cầu đăng nhập
    $pub[$path] = $r['code'] === 200 && str_contains($r['raw'], 'class="ra-header') && no_php_errors($r['raw']);
}
check('TCX-01', 'Giao diện', 'Trang công khai dùng header chung, không lỗi PHP',
    'Mọi trang 200 + ra-header', !in_array(false, $pub, true), json_encode($pub));

// TCX-02: trang 404 cùng giao diện
$nf = page('/khong-ton-tai-xyz');
check('TCX-02', 'Giao diện', 'Trang 404 dùng giao diện chung',
    '404 + error-page + ra-header', $nf['code'] === 404 && str_contains($nf['raw'], 'class="error-page') && str_contains($nf['raw'], 'class="ra-header'),
    'http=' . $nf['code']);

// TCX-03: khách vào /admin nhận 403 cùng giao diện
$fb = page('/admin', $customer['jar']);
check('TCX-03', 'Giao diện', 'Khách vào trang quản trị nhận 403 cùng giao diện',
    '403 + error-page', $fb['code'] === 403 && str_contains($fb['raw'], 'class="error-page'),
    'http=' . $fb['code']);

// TCX-04: mọi món/combo đang bán có ảnh thật tồn tại
$missing = [];
foreach (db()->query("SELECT 'menu' AS k, id, name, image_path FROM menu_items WHERE is_active = 1 UNION ALL SELECT 'combo', id, name, image_path FROM combos WHERE is_active = 1")->fetchAll() as $row) {
    $p = (string) ($row['image_path'] ?? '');
    if ($p === '' || !is_file(ROOT . '/public' . $p)) $missing[] = $row['k'] . ':' . $row['name'];
}
check('TCX-04', 'Hình ảnh', 'Mọi món và combo đang bán có ảnh tồn tại',
    '0 món/combo thiếu ảnh', $missing === [], count($missing) . ' thiếu: ' . implode(', ', array_slice($missing, 0, 8)));

// TCX-05: ảnh hỏng/thiếu → ảnh mặc định, không ô vỡ
$probe = (int) db()->query("SELECT id FROM menu_items WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$orig = db()->query("SELECT image_path FROM menu_items WHERE id = $probe")->fetchColumn();
db()->prepare('UPDATE menu_items SET image_path = ? WHERE id = ?')->execute(['/assets/images/menu/khong-co-anh.webp', $probe]);
$detail = page('/menu/' . $probe);
db()->prepare('UPDATE menu_items SET image_path = NULL WHERE id = ?')->execute([$probe]);
$detailNull = page('/menu/' . $probe);
db()->prepare('UPDATE menu_items SET image_path = ? WHERE id = ?')->execute([$orig ?: null, $probe]);
check('TCX-05', 'Hình ảnh', 'Món thiếu ảnh hoặc ảnh hỏng dùng ảnh mặc định',
    'img src chứa _default.webp ở cả 2 trường hợp',
    str_contains($detail['raw'], 'images/menu/_default.webp') && str_contains($detailNull['raw'], 'images/menu/_default.webp'),
    'broken=' . (str_contains($detail['raw'], '_default.webp') ? 'ok' : 'no') . ', null=' . (str_contains($detailNull['raw'], '_default.webp') ? 'ok' : 'no'));

// TCX-06: số món/combo trên trang chủ lấy từ CSDL; có món nổi bật kèm ảnh
foreach (glob('/tmp/restaurant-management-cache/*') ?: [] as $f) @unlink($f);
$items = (int) db()->query('SELECT COUNT(*) FROM menu_items WHERE is_active = 1')->fetchColumn();
$combosN = (int) db()->query('SELECT COUNT(*) FROM combos WHERE is_active = 1')->fetchColumn();
$home = page('/');
$featured = preg_match_all('/class="dish-card"/', $home['raw']);
check('TCX-06', 'Trang chủ', 'Số món/combo lấy từ CSDL, có món nổi bật',
    "Chứa '{$items} món' và '{$combosN} combo', không chứa '103 món', ≥ 4 thẻ món",
    str_contains($home['raw'], $items . ' món') && str_contains($home['raw'], $combosN . ' combo')
        && !str_contains($home['raw'], '103 món') && $featured >= 4,
    "items=$items, combos=$combosN, featured=$featured, has103=" . (str_contains($home['raw'], '103 món') ? 'yes' : 'no'));

// TCX-07: thực đơn có ảnh món, phân trang 24 món; chi tiết có món liên quan; combo có ảnh và thành phần
$menuPage = page('/menu?sort=name');
$cards = preg_match_all('/class="dish-card"/', $menuPage['raw']);
$imgs = preg_match_all('#class="dish-card__media">\s*<img src="[^"]*/assets/images/menu/#', $menuPage['raw']);
$page2 = page('/menu?sort=name&page=2');
$cards2 = preg_match_all('/class="dish-card"/', $page2['raw']);
$detail1 = page('/menu/1');
$comboPage = page('/combos');
$comboCards = preg_match_all('/class="combo-card"/', $comboPage['raw']);
$comboImgs = preg_match_all('#class="combo-card__media">\s*<img src="[^"]*/assets/images/#', $comboPage['raw']);
$comboLists = preg_match_all('/class="combo-card__items"/', $comboPage['raw']);
check('TCX-07', 'Thực đơn', 'Thẻ món có ảnh, phân trang, món liên quan, combo có ảnh + thành phần',
    'trang 1: 24 thẻ có ảnh; trang 2 > 0; chi tiết có related-dishes; 12 combo có ảnh và danh sách món',
    $cards === 24 && $imgs === 24 && $cards2 > 0 && preg_match('/class="[^"]*related-dishes/', $detail1['raw']) === 1
        && $comboCards === 12 && $comboImgs === 12 && $comboLists === 12,
    "cards=$cards, imgs=$imgs, p2=$cards2, related=" . (str_contains($detail1['raw'], 'related-dishes') ? 'y' : 'n') . ", combos=$comboCards/$comboImgs/$comboLists");

// TCX-23: danh sách bàn trống theo ngày giờ (form đặt bàn)
$day = date('Y-m-d', strtotime('+20 days'));
$tableId = (int) db()->query('SELECT id FROM tables WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn();
$custId = (int) db()->query("SELECT c.id FROM customers c JOIN users u ON u.id = c.user_id WHERE u.email = 'customer@demo.local'")->fetchColumn();
db()->exec("DELETE FROM reservations WHERE special_requests = 'TCX availability'");
$ins = db()->prepare("INSERT INTO reservations (code, customer_id, reservation_type, party_size, reservation_date, start_time, end_time, special_requests, deposit_amount, deposit_paid, status)
    VALUES (?, ?, 'table', 2, ?, '18:30:00', '19:30:00', 'TCX availability', 0, 0, 'confirmed') RETURNING id");
$ins->execute(['TCX' . substr((string) time(), -6), $custId, $day]);
$resId = (int) $ins->fetchColumn();
db()->prepare('INSERT INTO reservation_tables (reservation_id, table_id) VALUES (?, ?)')->execute([$resId, $tableId]);
$avail = req('GET', '/bookings/availability?date=' . $day . '&start=18:00&end=20:00', null, $customer['jar']);
$availLater = req('GET', '/bookings/availability?date=' . $day . '&start=20:00&end=21:00', null, $customer['jar']);
$freeOf = static function (array $r, int $id): ?bool {
    foreach ($r['json']['tables'] ?? [] as $t) if ((int) $t['id'] === $id) return (bool) $t['free'];
    return null;
};
db()->prepare('DELETE FROM reservations WHERE id = ?')->execute([$resId]);
$createPage = page('/bookings/create?type=party&party_size=8&note=' . rawurlencode('Đặt kèm combo COMBO08'), $customer['jar']);
check('TCX-23', 'Đặt bàn', 'Bàn bận theo khung giờ bị đánh dấu; form nhận thông tin điền sẵn từ combo',
    'bàn bận 18–20h = false, 20–21h = true; form có party 8, tiệc, ghi chú combo',
    $avail['code'] === 200 && $freeOf($avail, $tableId) === false && $freeOf($availLater, $tableId) === true
        && str_contains($createPage['raw'], 'Đặt kèm combo COMBO08') && preg_match('/id="party_size"[^>]*value="8"/', $createPage['raw']) === 1,
    'http=' . $avail['code'] . ', busy=' . var_export($freeOf($avail, $tableId), true) . ', later=' . var_export($freeOf($availLater, $tableId), true));

// TCX-08..11: trang thanh toán cọc /bookings/{id}/pay
$mkRes = static function (string $status, float $deposit, float $paid, int $customerId): int {
    $st = db()->prepare("INSERT INTO reservations (code, customer_id, reservation_type, party_size, reservation_date, start_time, end_time, special_requests, deposit_amount, deposit_paid, status)
        VALUES (?, ?, 'party', 8, ?, '18:00:00', '20:00:00', 'TCX pay', ?, ?, ?) RETURNING id");
    $st->execute(['TP' . substr(bin2hex(random_bytes(4)), 0, 8), $customerId, date('Y-m-d', strtotime('+25 days')), $deposit, $paid, $status]);
    return (int) $st->fetchColumn();
};
db()->exec("DELETE FROM invoices WHERE reservation_id IN (SELECT id FROM reservations WHERE special_requests = 'TCX pay')");
db()->exec("DELETE FROM reservations WHERE special_requests = 'TCX pay'");
$payId = $mkRes('pending', 320000, 0, $custId);
$paidId = $mkRes('confirmed', 320000, 320000, $custId);
$cancelId = $mkRes('cancelled', 320000, 0, $custId);
$otherCust = (int) db()->query("SELECT c.id FROM customers c JOIN users u ON u.id = c.user_id WHERE u.email <> 'customer@demo.local' ORDER BY c.id LIMIT 1")->fetchColumn();
$otherId = $mkRes('pending', 320000, 0, $otherCust);
$payPage = page('/bookings/' . $payId . '/pay', $customer['jar']);
$invCode = (string) db()->query('SELECT invoice_code FROM invoices WHERE reservation_id = ' . $payId . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
check('TCX-08', 'Thanh toán', 'Chủ đơn xem trang cọc: có mã hoá đơn và số tiền cọc',
    'HTTP 200, có mã hoá đơn DEP… và 320.000',
    $payPage['code'] === 200 && $invCode !== '' && str_contains($payPage['raw'], $invCode) && str_contains($payPage['raw'], '320.000'),
    'http=' . $payPage['code'] . ', invoice=' . $invCode);
$other = page('/bookings/' . $otherId . '/pay', $customer['jar']);
$missing = page('/bookings/99999999/pay', $customer['jar']);
check('TCX-09', 'Thanh toán', 'Khách khác không xem được đơn; mã không tồn tại báo 404',
    'đơn người khác 403, không tồn tại 404', $other['code'] === 403 && $missing['code'] === 404,
    'other=' . $other['code'] . ', missing=' . $missing['code']);
check('TCX-10', 'Thanh toán', 'Trang cọc có nút thanh toán qua mã QR (VietQR), không có nút giả “đã thanh toán”',
    'có data-action="checkout" và "Thanh toán qua mã QR", không có data-action="mark-paid"',
    str_contains($payPage['raw'], 'data-action="checkout"') && str_contains($payPage['raw'], 'Thanh toán qua mã QR') && !str_contains($payPage['raw'], 'mark-paid'),
    'http=' . $payPage['code']);
$paidPage = page('/bookings/' . $paidId . '/pay', $customer['jar']);
$cancelPage = page('/bookings/' . $cancelId . '/pay', $customer['jar']);
check('TCX-11', 'Thanh toán', 'Đơn đã trả cọc hoặc đã hủy không còn nút thanh toán',
    'cả hai HTTP 200 và không có data-action="checkout"',
    $paidPage['code'] === 200 && $cancelPage['code'] === 200
        && !str_contains($paidPage['raw'], 'data-action="checkout"') && !str_contains($cancelPage['raw'], 'data-action="checkout"')
        && str_contains($payPage['raw'], 'data-action="checkout"'),
    'paid=' . $paidPage['code'] . ', cancelled=' . $cancelPage['code']);
db()->exec("DELETE FROM invoices WHERE reservation_id IN (SELECT id FROM reservations WHERE special_requests = 'TCX pay')");
db()->exec("DELETE FROM reservations WHERE special_requests = 'TCX pay'");

// TCX-24: đăng ký sai dữ liệu hiển thị lỗi từng trường thay vì lỗi máy chủ
$regJar = tempnam(sys_get_temp_dir(), 'reg');
$regPage = page('/register', $regJar);
$ch = curl_init(BASE . '/register');
curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $regJar, CURLOPT_COOKIEJAR => $regJar,
    CURLOPT_HTTPHEADER => ['Accept: text/html'],
    CURLOPT_POSTFIELDS => http_build_query(['csrf_token' => csrf_from_html($regPage['raw']), 'full_name' => 'A', 'email' => 'khong-hop-le', 'password' => '1', 'password_confirmation' => '2'])]);
curl_exec($ch);
$regCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$regAfter = page('/register', $regJar);
$fieldErrors = preg_match_all('/class="field-error"/', $regAfter['raw']);
check('TCX-24', 'Tài khoản', 'Đăng ký sai dữ liệu: quay lại form, báo lỗi ngay dưới từng trường',
    'POST trả 302, form có ≥ 3 .field-error', $regCode === 302 && $fieldErrors >= 3,
    'post=' . $regCode . ', field_errors=' . $fieldErrors);

// TCX-12: mọi trang quản trị dùng layout admin mới; dashboard có biểu đồ
$adminPages = ['/admin', '/admin/menu', '/admin/bookings', '/admin/orders', '/admin/staff', '/admin/staff/shifts', '/admin/inventory', '/admin/reports', '/admin/settings'];
$adminBad = [];
$dashRaw = '';
foreach ($adminPages as $ap) {
    $r = page($ap, $admin['jar']);
    if ($ap === '/admin') $dashRaw = $r['raw'];
    if ($r['code'] !== 200 || !str_contains($r['raw'], 'class="admin-shell"') || str_contains($r['raw'], 'Fatal error') || str_contains($r['raw'], 'Warning:')) {
        $adminBad[] = $ap . '=' . $r['code'];
    }
}
check('TCX-12', 'Quản trị', 'Các trang quản trị dùng chung layout admin; dashboard có biểu đồ',
    '9 trang HTTP 200 có admin-shell; /admin có <canvas và nạp Chart.js',
    $adminBad === [] && str_contains($dashRaw, '<canvas') && str_contains($dashRaw, 'chart.umd.min.js'),
    $adminBad === [] ? 'ok' : implode(', ', $adminBad));

// TCX-13..16: quản lý nhóm món
$reception = login('receptionist@demo.local', 'Staff123!');
db()->exec("UPDATE menu_items SET category_id = NULL WHERE category_id IN (SELECT id FROM menu_categories WHERE name LIKE 'TCX nhóm%')");
db()->exec("DELETE FROM menu_categories WHERE name LIKE 'TCX nhóm%'");
$c1 = form_post('/admin/categories', ['name' => 'TCX nhóm Lẩu', 'sort_order' => '9', 'is_active' => '1'], $admin);
$catRow = db()->query("SELECT id, sort_order FROM menu_categories WHERE name = 'TCX nhóm Lẩu'")->fetch(PDO::FETCH_ASSOC);
check('TCX-13', 'Nhóm món', 'Tạo nhóm món hợp lệ', 'redirect, có trong CSDL với thứ tự 9',
    $c1['code'] === 302 && $catRow && (int) $catRow['sort_order'] === 9, 'post=' . $c1['code'] . ', row=' . json_encode($catRow));
$c2 = form_post('/admin/categories', ['name' => 'tcx NHÓM lẩu', 'sort_order' => '1'], $admin);
$dupCount = (int) db()->query("SELECT COUNT(*) FROM menu_categories WHERE LOWER(name) = LOWER('TCX nhóm Lẩu')")->fetchColumn();
$afterDup = page('/admin/categories/create', $admin['jar']);
check('TCX-14', 'Nhóm món', 'Tên nhóm trùng (không phân biệt hoa thường) bị từ chối', 'vẫn 1 bản ghi, form báo lỗi',
    $c2['code'] === 302 && $dupCount === 1 && str_contains($afterDup['raw'], 'đã tồn tại'), 'count=' . $dupCount);
$busyCat = (int) db()->query("SELECT category_id FROM menu_items WHERE is_active = 1 AND category_id IS NOT NULL GROUP BY category_id ORDER BY category_id LIMIT 1")->fetchColumn();
$t1 = form_post('/admin/categories/' . $busyCat . '/toggle', [], $admin);
$stillActive = (int) db()->query('SELECT is_active FROM menu_categories WHERE id = ' . $busyCat)->fetchColumn();
$listAfter = page('/admin/categories', $admin['jar']);
check('TCX-15', 'Nhóm món', 'Không ẩn được nhóm còn món đang bán', 'is_active giữ 1, có thông báo',
    $stillActive === 1 && str_contains($listAfter['raw'], 'Nhóm còn món đang bán'), 'active=' . $stillActive);
$r1 = form_post('/admin/categories', ['name' => 'TCX nhóm lễ tân', 'sort_order' => '1'], $reception);
$r1Count = (int) db()->query("SELECT COUNT(*) FROM menu_categories WHERE name = 'TCX nhóm lễ tân'")->fetchColumn();
check('TCX-16', 'Nhóm món', 'Lễ tân không có quyền tạo nhóm món', 'HTTP 403, không tạo',
    $r1['code'] === 403 && $r1Count === 0, 'code=' . $r1['code']);
db()->exec("DELETE FROM menu_categories WHERE name LIKE 'TCX nhóm%'");

// TCX-17..22: quản lý combo
$cleanCombos = static function (): void { db()->exec("DELETE FROM combos WHERE code LIKE 'TCX%'"); };
$cleanCombos();
$menuIds = db()->query('SELECT id FROM menu_items WHERE is_active = 1 ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
$comboBase = ['code' => 'TCXC1', 'name' => 'TCX combo thử nghiệm', 'segment' => 'premium', 'price' => '990000', 'min_people' => '4', 'max_people' => '6',
    'description' => 'Combo kiểm thử', 'style' => 'Gia đình', 'occasion' => 'Cuối tuần', 'is_active' => '1'];
$withItems = static fn (array $items): array => ['items' => $items];
$k1 = form_post('/admin/combos', $comboBase + $withItems([['menu_item_id' => $menuIds[0], 'quantity' => 2], ['menu_item_id' => $menuIds[1], 'quantity' => 1]]), $admin);
@unlink('/tmp/restaurant-management-cache/x');
foreach (glob('/tmp/restaurant-management-cache/*') ?: [] as $f) @unlink($f);
$pubCombos = page('/combos');
$apiCombos = req('GET', '/api/combos');
$apiHas = false;
foreach ($apiCombos['json']['data'] ?? [] as $c) if (($c['code'] ?? '') === 'TCXC1' && count($c['items'] ?? []) === 2) $apiHas = true;
check('TCX-17', 'Combo', 'Tạo combo 2 món: hiện trên /combos và /api/combos', 'redirect, có ở cả hai nơi với 2 món',
    $k1['code'] === 302 && str_contains($pubCombos['raw'], 'TCX combo thử nghiệm') && $apiHas, 'post=' . $k1['code'] . ', api=' . var_export($apiHas, true));
$k2 = form_post('/admin/combos', ['code' => 'TCXC2', 'price' => '0'] + $comboBase + $withItems([['menu_item_id' => $menuIds[0], 'quantity' => 1]]), $admin);
$k3 = form_post('/admin/combos', ['code' => 'TCXC3', 'min_people' => '6', 'max_people' => '4'] + $comboBase + $withItems([['menu_item_id' => $menuIds[0], 'quantity' => 1]]), $admin);
$cnt = static fn (string $code): int => (int) db()->query("SELECT COUNT(*) FROM combos WHERE code = '" . $code . "'")->fetchColumn();
check('TCX-18', 'Combo', 'Giá 0 bị từ chối', 'không tạo TCXC2', $cnt('TCXC2') === 0, 'count=' . $cnt('TCXC2'));
check('TCX-19', 'Combo', 'Số khách tối thiểu lớn hơn tối đa bị từ chối', 'không tạo TCXC3', $cnt('TCXC3') === 0, 'count=' . $cnt('TCXC3'));
$k4 = form_post('/admin/combos', ['code' => 'TCXC4', 'name' => 'TCX combo trùng món'] + $comboBase + $withItems([['menu_item_id' => $menuIds[0], 'quantity' => 1], ['menu_item_id' => $menuIds[0], 'quantity' => 2]]), $admin);
$k4Form = page('/admin/combos/create', $admin['jar']);
$k5 = form_post('/admin/combos', ['code' => 'TCXC5'] + $comboBase + $withItems([]), $admin);
check('TCX-20', 'Combo', 'Combo trùng món hoặc không có món bị từ chối; form giữ dữ liệu đã nhập', 'không tạo TCXC4/TCXC5; form còn tên đã nhập',
    $cnt('TCXC4') === 0 && $cnt('TCXC5') === 0 && str_contains($k4Form['raw'], 'TCX combo trùng món'), 'c4=' . $cnt('TCXC4') . ', c5=' . $cnt('TCXC5'));
$tcxId = (int) db()->query("SELECT id FROM combos WHERE code = 'TCXC1'")->fetchColumn();
form_post('/admin/combos/' . $tcxId . '/toggle', [], $admin);
foreach (glob('/tmp/restaurant-management-cache/*') ?: [] as $f) @unlink($f);
$pubAfter = page('/combos');
check('TCX-21', 'Combo', 'Ẩn combo thì biến mất khỏi trang combo', 'không còn tên combo', !str_contains($pubAfter['raw'], 'TCX combo thử nghiệm'), 'id=' . $tcxId);
$k6 = form_post('/admin/combos', ['code' => 'TCXC6'] + $comboBase + $withItems([['menu_item_id' => $menuIds[0], 'quantity' => 1]]), $reception);
check('TCX-22', 'Combo', 'Lễ tân không có quyền tạo combo', 'HTTP 403, không tạo', $k6['code'] === 403 && $cnt('TCXC6') === 0, 'code=' . $k6['code']);
$cleanCombos();

// TCX-25..28: sửa sau rà soát cuối
form_post('/admin/combos', ['code' => 'TCXSTALE', 'name' => 'TCX dữ liệu cũ', 'segment' => 'medium', 'price' => '999000', 'min_people' => '6', 'max_people' => '2', 'items' => []], $admin);
page('/admin/combos/create', $admin['jar']); // lần hiển thị lại form lỗi
$firstCombo = (int) db()->query('SELECT id FROM combos ORDER BY id LIMIT 1')->fetchColumn();
$editAfter = page('/admin/combos/' . $firstCombo . '/edit', $admin['jar']);
$catAfter = page('/admin/categories/1/edit', $admin['jar']);
check('TCX-25', 'Quản trị', 'Dữ liệu form lỗi trước không lọt sang form sửa bản ghi khác', 'trang sửa combo/nhóm không chứa giá trị cũ',
    !str_contains($editAfter['raw'], 'TCXSTALE') && !str_contains($catAfter['raw'], 'TCX dữ liệu cũ'), 'edit=' . $editAfter['code']);
$badDate = req('GET', '/bookings/availability?date=2026-13-45&start=18:00&end=20:00', null, $customer['jar']);
$arrDate = req('GET', '/bookings/availability?date[]=1&start=18:00&end=20:00', null, $customer['jar']);
check('TCX-26', 'Đặt bàn', 'Ngày không hợp lệ ở API bàn trống trả 422, không lỗi máy chủ', 'cả hai 422',
    $badDate['code'] === 422 && $arrDate['code'] === 422 && !str_contains($badDate['raw'] . $arrDate['raw'], 'Warning'), 'bad=' . $badDate['code'] . ', arr=' . $arrDate['code']);
$custAdmin = [page('/admin/combos', $customer['jar'])['code'], page('/admin/categories', $customer['jar'])['code']];
check('TCX-27', 'Quản trị', 'Khách hàng không vào được trang quản trị combo/nhóm món', 'cả hai 403', $custAdmin === [403, 403], json_encode($custAdmin));
db()->exec("DELETE FROM combos WHERE code = 'TCXHID'");
$hidItem = (int) db()->query("SELECT id FROM menu_items WHERE is_active = 1 ORDER BY id DESC LIMIT 1")->fetchColumn();
$cid = (int) db()->query("INSERT INTO combos (code, name, segment, price, min_people, max_people, is_active) VALUES ('TCXHID', 'TCX combo món ẩn', 'medium', 500000, 2, 4, 0) RETURNING id")->fetchColumn();
db()->exec("INSERT INTO combo_items (combo_id, menu_item_id, item_name, quantity, sort_order) VALUES ($cid, $hidItem, 'x', 2, 1)");
db()->exec("UPDATE menu_items SET is_active = 0 WHERE id = $hidItem");
$hidEdit = page('/admin/combos/' . $cid . '/edit', $admin['jar']);
db()->exec("UPDATE menu_items SET is_active = 1 WHERE id = $hidItem");
db()->exec("DELETE FROM combos WHERE id = $cid");
check('TCX-28', 'Combo', 'Sửa combo có món đang ẩn vẫn giữ món đó trong danh sách', 'option của món ẩn được chọn sẵn',
    preg_match('/<option value="' . $hidItem . '"[^>]*selected/', $hidEdit['raw']) === 1, 'item=' . $hidItem);

// TCX-29..34: SEO và trang chủ gọn
$head = static function (string $path): array {
    $ch = curl_init(BASE . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Accept: text/html']]);
    $raw = (string) curl_exec($ch);
    $out = ['code' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'location' => (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL), 'type' => (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE), 'raw' => $raw];
    curl_close($ch);
    return $out;
};
/** Dữ liệu có cấu trúc (JSON-LD) trong trang, gộp theo @type. */
$structured = static function (string $html): array {
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
    $out = [];
    foreach ($m[1] as $json) {
        foreach (json_decode($json, true)['@graph'] ?? [] as $node) $out[$node['@type']] = $node;
    }
    return $out;
};
$dish = db()->query("SELECT id, name, price FROM menu_items WHERE name = 'Phở bò tái'")->fetch(PDO::FETCH_ASSOC);
$pretty = '/menu/pho-bo-tai-' . $dish['id'];
$moved = $head('/menu/' . $dish['id']);
$wrong = $head('/menu/ten-cu-' . $dish['id']);
$dishPage = $head($pretty);
check('TCX-29', 'SEO', 'Địa chỉ món có tên không dấu; địa chỉ cũ chuyển hướng vĩnh viễn', '301, 301, 200; món lạ 404',
    $moved['code'] === 301 && str_ends_with($moved['location'], $pretty) && $wrong['code'] === 301 && $dishPage['code'] === 200 && $head('/menu/khong-co-that')['code'] === 404,
    $moved['code'] . ' ' . $moved['location'] . ' ' . $wrong['code'] . ' ' . $dishPage['code']);
$ld = $structured($dishPage['raw']);
check('TCX-30', 'SEO', 'Trang món có canonical, ảnh chia sẻ, mô tả riêng và dữ liệu có cấu trúc', 'MenuItem đúng tên và giá, BreadcrumbList',
    str_contains($dishPage['raw'], '<link rel="canonical" href="' . BASE . $pretty . '">') && preg_match('#property="og:image" content="http[^"]+/menu/#', $dishPage['raw']) === 1
    && ($ld['MenuItem']['name'] ?? '') === $dish['name'] && (float) ($ld['MenuItem']['offers']['price'] ?? 0) === (float) $dish['price'] && isset($ld['BreadcrumbList']), json_encode(array_keys($ld)));
$homePage = $head('/');
$place = $structured($homePage['raw'])['Restaurant'] ?? [];
check('TCX-31', 'SEO', 'Trang chủ khai báo nhà hàng, không đưa địa chỉ và số điện thoại minh hoạ cho máy tìm kiếm', 'Restaurant có giờ mở cửa, không có telephone/address',
    ($place['name'] ?? '') === 'R&A' && isset($place['openingHoursSpecification']) && !isset($place['telephone']) && !isset($place['address']), json_encode(array_keys($place)));
$robots = $head('/robots.txt');
$map = $head('/sitemap.xml');
$xml = @simplexml_load_string($map['raw']);
$locs = [];
foreach ($xml ? $xml->url : [] as $u) $locs[] = (string) $u->loc;
check('TCX-32', 'SEO', 'robots.txt trỏ tới sitemap; sitemap có đủ món đang bán, không có trang riêng tư', "đủ $items món",
    $robots['code'] === 200 && str_contains($robots['raw'], 'Sitemap: ' . BASE . '/sitemap.xml') && str_starts_with($robots['type'], 'text/plain')
    && count(array_filter($locs, static fn (string $l): bool => str_contains($l, '/menu/'))) === $items && in_array(BASE . $pretty, $locs, true) && !preg_match('#/(admin|login|profile|bookings)#', implode(' ', $locs)),
    count($locs) . ' địa chỉ');
$noindex = static fn (string $path): bool => str_contains($head($path)['raw'], '<meta name="robots" content="noindex');
check('TCX-33', 'SEO', 'Trang đăng nhập, kết quả tìm kiếm và trang lỗi không vào chỉ mục; trang công khai thì có', 'noindex x3, index x3',
    $noindex('/login') && $noindex('/menu?q=pho') && $noindex('/khong-ton-tai') && !$noindex('/') && !$noindex('/menu') && !$noindex($pretty), '');
preg_match('#<section class="home-section home-hero.*?</section>#s', $homePage['raw'], $hero);
check('TCX-34', 'Trang chủ', 'Màn hình đầu chỉ có một ô hỏi AI và một nút Đặt bàn; tối đa 4 phần', '1 ô, 1 nút, <= 4 phần',
    substr_count($hero[0] ?? '', 'data-hero-ai-form') === 1 && substr_count($hero[0] ?? '', '/bookings/create') === 1 && !str_contains($hero[0] ?? '', '/ai"') && substr_count($homePage['raw'], '<section class="home-section') <= 4,
    substr_count($homePage['raw'], '<section class="home-section') . ' phần');

// TCX-35..38: khách xem bàn trống trước khi đăng nhập, ký hiệu tiền, biểu tượng, chữ trang chủ
$guest = (string) tempnam(sys_get_temp_dir(), 'tcx');
$guestForm = page('/bookings/create', $guest);
$guestAvail = req('GET', '/bookings/availability?date=' . $day . '&start=18:00&end=20:00', null, $guest);
$guestQuote = req('GET', '/bookings/quote?reservation_type=table&reservation_date=' . $day . '&start_time=18:00&end_time=20:00&party_size=2', null, $guest);
check('TCX-35', 'Đặt bàn', 'Khách chưa đăng nhập xem được form, bàn trống và tiền cọc', '200, 200, 200; JSON không có thông tin khách khác',
    $guestForm['code'] === 200 && str_contains($guestForm['raw'], 'id="bookingForm"') && $guestAvail['code'] === 200 && !preg_match('/name|phone|email/i', $guestAvail['raw']) && $guestQuote['code'] === 200,
    $guestForm['code'] . ', ' . $guestAvail['code'] . ', ' . $guestQuote['code']);
$draftBefore = (int) db()->query('SELECT COUNT(*) FROM reservations')->fetchColumn();
$freeId = 0;
foreach ($guestAvail['json']['tables'] ?? [] as $t) if ($t['free'] && $t['capacity'] >= 2) { $freeId = (int) $t['id']; break; }
$sent = form_post('/bookings', ['reservation_type' => 'table', 'reservation_date' => $day, 'start_time' => '18:30', 'end_time' => '20:00', 'party_size' => '2', 'special_requests' => 'TCX ghi chú khách', 'table_ids' => [$freeId]], ['jar' => $guest, 'csrf' => csrf_from_html($guestForm['raw'])]);
$draftAfter = (int) db()->query('SELECT COUNT(*) FROM reservations')->fetchColumn();
$loginPage = page('/login?next=' . rawurlencode('/bookings/create'), $guest);
form_post('/login', ['email' => 'customer@demo.local', 'password' => 'Customer123!', 'next' => '/bookings/create'], ['jar' => $guest, 'csrf' => csrf_from_html($loginPage['raw'])]);
$restored = page('/bookings/create', $guest);
check('TCX-36', 'Đặt bàn', 'Khách gửi form thì mới phải đăng nhập; đăng nhập xong còn nguyên thông tin và bàn đã chọn', 'chuyển tới /login, chưa tạo đơn, form điền lại',
    $sent['code'] === 302 && str_contains($sent['location'], '/login?next=') && $draftAfter === $draftBefore && str_contains($restored['raw'], 'TCX ghi chú khách')
    && str_contains($restored['raw'], 'value="18:30"') && preg_match('/value="' . $freeId . '" checked/', $restored['raw']) === 1,
    $sent['code'] . ' ' . $sent['location']);
$pub = page('/')['raw'] . page('/menu')['raw'] . page('/combos')['raw'];
check('TCX-37', 'Giao diện', 'Giá dùng thống nhất ký hiệu ₫; trang chủ không còn dòng mô tả cũ', 'có ₫, không có VND',
    preg_match('/\d\s₫/u', $pub) === 1 && !preg_match('/\d\sVND/', $pub) && !str_contains($pub, 'từ tô phở một người'), '');
$iconFile = (string) file_get_contents(__DIR__ . '/../public/assets/js/icons.js');
$used = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../app', FilesystemIterator::SKIP_DOTS)) as $file) {
    $source = (string) file_get_contents((string) $file);
    preg_match_all('/data-lucide="([a-z0-9-]+)"/', $source, $m1);
    preg_match_all("/'icon' => '([a-z0-9-]+)'/", $source, $m2);
    $used = array_merge($used, $m1[1], $m2[1]);
}
$missingIcons = array_filter(array_unique($used), static fn (string $n): bool => !str_contains($iconFile, '"' . $n . '":'));
check('TCX-38', 'Giao diện', 'Bộ biểu tượng rút gọn có đủ mọi biểu tượng đang dùng', 'không thiếu, dưới 40 KB', count($used) > 30 && $missingIcons === [] && strlen($iconFile) < 40960, implode(', ', $missingIcons));

// TCX-39: trang khách và trang quản trị dùng chung một lớp giao diện, một phông chữ
$adminHome = page('/admin', $admin['jar']);
$sameLook = static fn (string $html): bool => str_contains($html, 'css/theme.css') && str_contains($html, 'family=Montserrat') && !preg_match('/Cormorant|Josefin|theme-eva/', $html);
$headerHtml = strstr($homePage['raw'], '<header class="ra-header"') ?: '';
$headerHtml = substr($headerHtml, 0, (int) strpos($headerHtml, '</header>'));
check('TCX-39', 'Giao diện', 'Trang khách và quản trị chung lớp giao diện; đầu trang có nhóm món, tìm kiếm và đặt bàn', 'cùng theme.css và phông chữ',
    $sameLook($homePage['raw']) && $sameLook($adminHome['raw']) && preg_match_all('#/menu\?category=\d+#', $headerHtml) >= 5
    && str_contains($headerHtml, 'id="raFindInput"') && str_contains($headerHtml, '/bookings/create'),
    'admin=' . $adminHome['code']);

exit(finish_summary());
