<?php
declare(strict_types=1);

/**
 * Kiểm thử vận hành (TCO-xx): phân quyền trang quản trị, tạo đơn theo bàn, tải ảnh món,
 * giới hạn đăng nhập, đặt lại mật khẩu và giới hạn lượt hỏi AI.
 * Chạy khi PHP :8000 và CSDL seed đang chạy. Tự mở PHP :8013 (có máy chủ thư giả :2525, mất dịch vụ AI).
 */

require __DIR__ . '/test_lib.php';

/** Gửi yêu cầu như trình duyệt, chọn được cổng, IP khách và tệp đính kèm. */
function send(string $method, string $path, array $o = []): array
{
    $ch = curl_init('http://127.0.0.1:' . ($o['port'] ?? 8000) . $path);
    $headers = ['Accept: ' . (isset($o['json']) ? 'application/json' : 'text/html'), 'X-Real-IP: ' . ($o['ip'] ?? '203.0.113.1')];
    if (isset($o['json'])) $headers[] = 'Content-Type: application/json';
    if (isset($o['csrf_header'])) $headers[] = 'X-CSRF-Token: ' . $o['csrf_header'];
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_HTTPHEADER => $headers, CURLOPT_HEADER => true]);
    if (isset($o['jar'])) curl_setopt_array($ch, [CURLOPT_COOKIEFILE => $o['jar'], CURLOPT_COOKIEJAR => $o['jar']]);
    if (isset($o['json'])) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($o['json']));
    if (isset($o['form'])) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($o['form']));
    if (isset($o['multipart'])) curl_setopt($ch, CURLOPT_POSTFIELDS, $o['multipart']);
    $raw = (string) curl_exec($ch);
    $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $out = ['code' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'head' => substr($raw, 0, $size), 'raw' => substr($raw, $size), 'location' => (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL)];
    curl_close($ch);
    return $out + ['json' => json_decode($out['raw'], true)];
}

function scalar(string $sql, array $params = []): mixed
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st->fetchColumn();
}

/** Mở trang có biểu mẫu để lấy phiên và mã CSRF. */
function visitor(string $path, int $port = 8000): array
{
    $jar = tempnam(sys_get_temp_dir(), 'jar');
    return ['jar' => $jar, 'port' => $port, 'csrf' => csrf_from_html(send('GET', $path, ['jar' => $jar, 'port' => $port])['raw'])];
}

$post = static fn (string $path, array $s, array $fields = []): array => send('POST', $path, ['jar' => $s['jar'], 'port' => $s['port'] ?? 8000, 'ip' => $s['ip'] ?? '203.0.113.1', 'form' => $fields + ['csrf_token' => $s['csrf']]]);
$has = static fn (string $table): bool => scalar('SELECT to_regclass(?)', [$table]) !== null;

$admin = login('admin@demo.local', 'Admin123!');
$cashier = login('cashier1@demo.local', 'Staff123!');
$kitchen = login('kitchen1@demo.local', 'Staff123!');
$customer = login('customer@demo.local', 'Customer123!');
if (!$admin['me'] || !$cashier['me'] || !$kitchen['me'] || !$customer['me']) {
    fwrite(STDERR, "Demo account login failed\n");
    exit(2);
}

$clean = static function () use ($has): void {
    db()->exec("DELETE FROM stock_movements WHERE reference_type = 'order' AND reference_id IN (SELECT id FROM orders WHERE notes LIKE '%TCO%')");
    db()->exec("DELETE FROM orders WHERE notes LIKE '%TCO%'");
    db()->exec("DELETE FROM reservations WHERE special_requests = 'TCO'");
    db()->exec("DELETE FROM tables WHERE table_no LIKE 'TCO%'");
    db()->exec("DELETE FROM menu_items WHERE name LIKE 'TCO %'");
    db()->exec("DELETE FROM users WHERE email LIKE 'tco-%@demo.local'");
    if ($has('rate_limits')) db()->exec('DELETE FROM rate_limits');
};
$clean();

$mailFile = tempnam(sys_get_temp_dir(), 'mail');
$smtp = <<<'PHP'
$s = stream_socket_server('tcp://127.0.0.1:2525');
while ($c = @stream_socket_accept($s, 600)) {
    fwrite($c, "220 test\r\n");
    $data = false;
    while (($l = fgets($c)) !== false) {
        if ($data) { file_put_contents($argv[1], $l, FILE_APPEND); if (rtrim($l) === '.') { $data = false; fwrite($c, "250 ok\r\n"); } continue; }
        $v = strtoupper(substr($l, 0, 4));
        if ($v === 'DATA') { $data = true; fwrite($c, "354 go\r\n"); }
        elseif ($v === 'QUIT') { fwrite($c, "221 bye\r\n"); break; }
        else fwrite($c, "250 ok\r\n");
    }
    fclose($c);
}
PHP;
$null = [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
$procs = [
    proc_open(['php', '-r', $smtp, '--', $mailFile], $null, $p1),
    proc_open(['php', '-S', '127.0.0.1:8013', '-t', ROOT . '/public', ROOT . '/public/router.php'], $null, $p2, ROOT,
        ['SMTP_HOST' => '127.0.0.1', 'SMTP_PORT' => '2525', 'MAIL_FROM' => 'nha-hang@example.test', 'AI_BASE_URL' => 'http://127.0.0.1:9', 'AI_GUEST_DAILY_LIMIT' => '12'] + getenv()),
];
register_shutdown_function(static function () use ($procs, $clean): void {
    foreach ($procs as $p) proc_terminate($p);
    $clean();
});
usleep(1200000);

// TCO-01/02: khách hàng không vào được trang quản trị dù vai trò có quyền xem thực đơn, đơn và đặt bàn
$codes = [];
foreach (['/admin/orders', '/admin/orders/1', '/admin/bookings', '/admin/menu', '/api/admin/orders', '/api/admin/bookings'] as $path) {
    $codes[$path] = send('GET', $path, ['jar' => $customer['jar']])['code'];
}
check('TCO-01', 'Phân quyền', 'Khách hàng không xem được đơn và đặt bàn của người khác', '403 ở mọi trang', array_unique(array_values($codes)) === [403], json_encode($codes));
check('TCO-02', 'Phân quyền', 'Khách vẫn xem đơn của mình; bếp vẫn xem danh sách đơn', '200, 200',
    send('GET', '/api/orders', ['jar' => $customer['jar']])['code'] === 200 && send('GET', '/admin/orders', ['jar' => $kitchen['jar']])['code'] === 200, '');

// TCO-03..10: tạo đơn theo bàn
db()->exec("INSERT INTO tables (zone_id, table_no, capacity) SELECT id, 'TCO1', 4 FROM zones ORDER BY id LIMIT 1");
$tableId = (int) scalar("SELECT id FROM tables WHERE table_no = 'TCO1'");
$dish = db()->query('SELECT id, price FROM menu_items WHERE is_active = 1 ORDER BY id LIMIT 2')->fetchAll();
[$a, $b] = $dish;
$fields = ['order_type' => 'dine_in', 'table_id' => $tableId, 'notes' => 'TCO', 'items' => [
    $a['id'] => ['qty' => 2, 'note' => 'Ít cay', 'price' => 1], $b['id'] => ['qty' => 1], 999999 => ['qty' => 0],
]];
$orderOf = static fn (): array|false => db()->query("SELECT * FROM orders WHERE table_id = $tableId ORDER BY id DESC LIMIT 1")->fetch();
$screen = send('GET', '/admin/orders/create', ['jar' => $cashier['jar']]);
$made = $post('/admin/orders', $cashier, $fields);
$o = $orderOf() ?: [];
$sub = 2 * (float) $a['price'] + (float) $b['price'];
check('TCO-03', 'Tạo đơn', 'Thu ngân tạo đơn tại bàn: giá lấy từ thực đơn, có thuế 8%, gửi bếp', 'preparing, tạm tính ' . $sub,
    $screen['code'] === 200 && str_contains($screen['raw'], 'TCO1') && ($o['status'] ?? '') === 'preparing' && (float) ($o['subtotal'] ?? 0) === $sub
        && (float) $o['tax'] === round($sub * 0.08) && (float) $o['total'] === $sub + round($sub * 0.08) && $o['staff_id'] !== null
        && (int) scalar('SELECT COUNT(*) FROM order_items WHERE order_id = ?', [$o['id'] ?? 0]) === 2,
    $screen['code'] . ' ' . $made['code'] . ' ' . json_encode($o));
$post('/admin/orders', $cashier, $fields);
check('TCO-04', 'Tạo đơn', 'Bấm hai lần hoặc bàn đang có đơn: không mở đơn thứ hai', '1 đơn', (int) scalar('SELECT COUNT(*) FROM orders WHERE table_id = ?', [$tableId]) === 1, '');
$oid = (int) ($o['id'] ?? 0);
db()->exec("UPDATE orders SET status = 'served' WHERE id = $oid");
$post("/admin/orders/$oid/items", $cashier, ['items' => [$b['id'] => ['qty' => 3]]]);
$o = $orderOf() ?: [];
$sub2 = $sub + 3 * (float) $b['price'];
check('TCO-05', 'Tạo đơn', 'Gọi thêm món: cộng tiền và chuyển lại cho bếp', 'preparing, ' . $sub2, (float) ($o['subtotal'] ?? 0) === $sub2 && $o['status'] === 'preparing', json_encode($o));
$k = $post("/admin/orders/$oid/status", $kitchen, ['status' => 'served']);
$k2 = $post("/admin/orders/$oid/status", $kitchen, ['status' => 'completed']);
$board = send('GET', '/admin/orders/kitchen', ['jar' => $kitchen['jar']]);
check('TCO-06', 'Bếp', 'Bếp có màn hình riêng, báo đã ra món nhưng không được thu tiền', '200, served, 403',
    $board['code'] === 200 && ($orderOf()['status'] ?? '') === 'served' && $k2['code'] === 403, $board['code'] . ' ' . $k['code'] . ' ' . $k2['code'] . ' ' . ($orderOf()['status'] ?? ''));
$post("/admin/orders/$oid/pay", $cashier, ['method' => 'transfer']);
$post("/admin/orders/$oid/pay", $cashier, ['method' => 'cash']);
$o = $orderOf() ?: ['total' => -1, 'status' => ''];
$pay = db()->query("SELECT p.provider, p.status, p.amount, i.total, i.status AS inv, i.payment_method FROM payments p JOIN invoices i ON i.id = p.invoice_id WHERE i.order_id = $oid")->fetchAll();
check('TCO-07', 'Thanh toán', 'Thu tiền một lần theo đúng cách trả, hóa đơn khớp tổng đơn', '1 khoản chuyển khoản, đơn completed',
    count($pay) === 1 && $pay[0]['provider'] === 'transfer' && $pay[0]['payment_method'] === 'transfer' && $pay[0]['inv'] === 'paid' && $pay[0]['amount'] === $o['total'] && $pay[0]['total'] === $o['total'] && $o['status'] === 'completed', json_encode($pay));
$post("/admin/orders/$oid/status", $admin, ['status' => 'preparing']);
$post("/admin/orders/$oid/items", $admin, ['items' => [$b['id'] => ['qty' => 1]]]);
$api = send('POST', "/api/admin/orders/$oid/status", ['jar' => $admin['jar'], 'csrf_header' => $admin['csrf'], 'json' => ['status' => 'cancelled']]);
check('TCO-08', 'Thanh toán', 'Đơn đã thu tiền không đổi ngược trạng thái, không thêm món', 'completed, tổng giữ nguyên, API 409',
    ($orderOf()['status'] ?? '') === 'completed' && ($orderOf()['total'] ?? 0) === $o['total'] && $api['code'] === 409, json_encode($orderOf()) . ' ' . $api['code']);
$cid = (int) scalar('SELECT c.id FROM customers c WHERE c.user_id = ?', [$customer['me']['id']]);
$mkRes = static function () use ($cid, $tableId): int {
    $rid = (int) scalar("INSERT INTO reservations (code, customer_id, party_size, reservation_date, start_time, end_time, special_requests, deposit_amount, deposit_paid, status)
        VALUES ('TCO' || substr(md5(random()::text), 1, 8), ?, 2, (NOW() AT TIME ZONE 'Asia/Ho_Chi_Minh')::date, '18:00', '20:00', 'TCO', 50000, 50000, 'confirmed') RETURNING id", [$cid]);
    db()->exec("INSERT INTO reservation_tables (reservation_id, table_id) VALUES ($rid, $tableId)");
    return $rid;
};
$rid = $mkRes();
$post('/admin/orders', $cashier, ['reservation_id' => $rid] + $fields);
$o = $orderOf() ?: [];
$seated = scalar('SELECT status FROM reservations WHERE id = ?', [$rid]);
$detail = send('GET', '/admin/orders/' . ($o['id'] ?? 0), ['jar' => $cashier['jar']]);
$post('/admin/orders/' . ($o['id'] ?? 0) . '/pay', $cashier, ['method' => 'cash']);
$got = (float) scalar('SELECT SUM(p.amount) FROM payments p JOIN invoices i ON i.id = p.invoice_id WHERE i.order_id = ?', [$o['id'] ?? 0]);
check('TCO-09', 'Tạo đơn', 'Khách đã đặt bàn: gắn đúng khách, nhận bàn, trừ cọc, xong bàn', 'seated, thu tổng trừ 50.000, completed',
    (int) ($o['customer_id'] ?? 0) === $cid && $seated === 'seated' && $got === (float) $o['total'] - 50000 && scalar('SELECT status FROM reservations WHERE id = ?', [$rid]) === 'completed'
        && str_contains($detail['raw'], 'Còn phải thu'), json_encode($o) . " $seated $got");
$count = static fn (): int => (int) scalar("SELECT COUNT(*) FROM orders WHERE notes LIKE '%TCO%'");
$n = $count();
$bad = [
    $post('/admin/orders', $cashier, ['items' => []] + $fields), $post('/admin/orders', $cashier, ['items' => [999999 => ['qty' => 1]]] + $fields),
    $post('/admin/orders', $cashier, ['items' => [$a['id'] => ['qty' => -3]]] + $fields), $post('/admin/orders', $cashier, ['table_id' => 0] + $fields),
    $post('/admin/orders', $kitchen, $fields), $post('/admin/orders', $customer, $fields),
];
$after = $count();
$post('/admin/orders', $cashier, ['order_type' => 'takeaway', 'table_id' => 0] + $fields);
$walkIn = scalar("SELECT u.is_active FROM orders o JOIN customers c ON c.id = o.customer_id JOIN users u ON u.id = c.user_id WHERE o.order_type = 'takeaway' AND o.notes LIKE '%TCO%'");
check('TCO-10', 'Tạo đơn', 'Từ chối đơn trống, món lạ, số âm, thiếu bàn, sai quyền; mang đi ghi cho khách lẻ', '0 đơn sai, 1 đơn mang đi',
    $after === $n && $count() === $n + 1 && (int) $walkIn === 0 && $bad[4]['code'] === 403 && $bad[5]['code'] === 403, "$n $after " . json_encode(array_column($bad, 'code')));

// TCO-11..13: tải ảnh món
$img = tempnam(sys_get_temp_dir(), 'img') . '.png';
$im = imagecreatetruecolor(40, 30);
imagepng($im, $img);
$catId = (int) scalar('SELECT id FROM menu_categories ORDER BY id LIMIT 1');
$upload = static fn (string $name, string $file, string $mime): array => send('POST', '/admin/menu', ['jar' => $admin['jar'], 'port' => 8014, 'multipart' => [
    'csrf_token' => $admin['csrf'], 'name' => $name, 'category_id' => $catId, 'price' => 1000, 'image' => new CURLFile($file, $mime, basename($file)),
]]);
$vercel = proc_open(['php', '-S', '127.0.0.1:8014', '-t', ROOT . '/public', ROOT . '/public/router.php'], $null, $p3, ROOT, ['VERCEL' => '1', 'VERCEL_ENV' => 'production'] + getenv());
usleep(800000);
$up = $upload('TCO Món có ảnh', $img, 'image/png');
$path = (string) scalar("SELECT image_path FROM menu_items WHERE name = 'TCO Món có ảnh'");
$got = send('GET', '/' . $path);
check('TCO-11', 'Ảnh món', 'Tải ảnh lên khi chạy trên Vercel, ảnh xem được và được nhớ lâu', '200 image/png đúng nội dung, không đặt cookie',
    $path !== '' && $got['code'] === 200 && $got['raw'] === file_get_contents($img) && stripos($got['head'], 'content-type: image/png') !== false && str_contains($got['head'], 'immutable') && stripos($got['head'], 'set-cookie') === false && !is_file(ROOT . '/public/' . $path),
    $up['code'] . ' ' . $path . ' ' . $got['code'] . ' ' . $got['head']);
$list = send('GET', '/admin/menu', ['jar' => $admin['jar']]);
check('TCO-12', 'Ảnh món', 'Trang thực đơn dùng đúng ảnh vừa tải', 'có địa chỉ ảnh', $path !== '' && str_contains($list['raw'], $path), $path);
$fake = tempnam(sys_get_temp_dir(), 'x') . '.png';
file_put_contents($fake, '<?php echo 1; ?><svg onload=alert(1)>');
$upload('TCO Ảnh giả', $fake, 'image/png');
check('TCO-13', 'Ảnh món', 'Tệp giả ảnh bị từ chối; địa chỉ ảnh không có trả 404', 'không tạo món, 404',
    (int) scalar("SELECT COUNT(*) FROM menu_items WHERE name = 'TCO Ảnh giả'") === 0 && send('GET', '/uploads/menu/khong-co.png')['code'] === 404, '');
proc_terminate($vercel);

// TCO-14..17: giới hạn đăng nhập
db()->prepare("INSERT INTO users (email, password_hash, full_name, role_id) SELECT 'tco-a@demo.local', ?, 'TCO Khách', id FROM roles WHERE name = 'customer'")->execute([password_hash('DungMatKhau1', PASSWORD_DEFAULT)]);
$uid = (int) scalar("SELECT id FROM users WHERE email = 'tco-a@demo.local'");
db()->exec("INSERT INTO customers (user_id) VALUES ($uid)");
$apiLogin = static fn (string $pw, string $ip, string $email = 'tco-a@demo.local'): array => send('POST', '/api/auth/login', ['ip' => $ip, 'json' => ['email' => $email, 'password' => $pw]]);
$wrong = [];
for ($i = 0; $i < 6; $i++) $wrong[] = $apiLogin('sai' . $i, '198.51.100.7')['code'];
$right = $apiLogin('DungMatKhau1', '198.51.100.7');
check('TCO-14', 'Đăng nhập', 'Sai 5 lần thì khóa tạm, đúng mật khẩu cũng phải chờ', '5 lần 401 rồi 429, có Retry-After',
    $wrong === [401, 401, 401, 401, 401, 429] && $right['code'] === 429 && stripos($right['head'], 'retry-after:') !== false, json_encode($wrong) . ' ' . $right['code']);
check('TCO-15', 'Đăng nhập', 'Người khác ở IP khác vẫn đăng nhập được', '200', $apiLogin('DungMatKhau1', '198.51.100.8')['code'] === 200, '');
$v = visitor('/login') + ['ip' => '198.51.100.7'];
$post('/login', $v, ['email' => 'tco-a@demo.local', 'password' => 'DungMatKhau1']);
$page = send('GET', '/login', ['jar' => $v['jar']]);
check('TCO-16', 'Đăng nhập', 'Trang đăng nhập cũng bị khóa và báo rõ số phút chờ', 'thông báo có "phút"', preg_match('/thử lại sau \d+ phút/u', $page['raw']) === 1, substr(strip_tags($page['raw']), 0, 300));
$spray = [];
for ($i = 0; $i < 32; $i++) $spray[] = $apiLogin('sai', '198.51.100.9', "tco-x$i@demo.local")['code'];
check('TCO-17', 'Đăng nhập', 'Một IP dò nhiều email cũng bị chặn', '30 lần 401 rồi 429', array_count_values($spray) === [401 => 30, 429 => 2], json_encode(array_count_values($spray)));

// TCO-18..22: quên mật khẩu
if ($has('rate_limits')) db()->exec('DELETE FROM rate_limits');
$linkIn = static function () use ($mailFile): string {
    $m = (string) file_get_contents($mailFile);
    $body = (string) base64_decode(preg_replace('/\s+|\.$/', '', trim(substr($m, (int) strrpos($m, "\r\n\r\n")))) ?? '');
    return preg_match('#/reset-password\?token=([a-f0-9]{64})#', $body, $x) ? $x[1] : '';
};
$known = visitor('/forgot-password', 8013);
$r1 = $post('/forgot-password', $known, ['email' => 'TCO-A@demo.local']);
$msg1 = send('GET', '/forgot-password', ['jar' => $known['jar'], 'port' => 8013])['raw'];
$token = $linkIn();
$size = filesize($mailFile);
$none = visitor('/forgot-password', 8013);
$post('/forgot-password', $none, ['email' => 'tco-khong-co@demo.local']);
$msg2 = send('GET', '/forgot-password', ['jar' => $none['jar'], 'port' => 8013])['raw'];
clearstatcache();
$strip = static fn (string $h): string => (string) preg_replace('/csrf[-_]token"[^>]*(value|content)="[^"]+"/', '', $h);
check('TCO-18', 'Quên mật khẩu', 'Gửi liên kết tới email có tài khoản; email lạ nhận cùng câu trả lời và không gửi thư', 'có liên kết, trang giống nhau',
    $token !== '' && $strip($msg1) === $strip($msg2) && filesize($mailFile) === $size, $r1['code'] . ' token=' . strlen($token) . ' ' . $size);
$stored = $has('password_resets') ? (int) scalar('SELECT COUNT(*) FROM password_resets WHERE token_hash = ?', [$token]) : -1;
$old = tempnam(sys_get_temp_dir(), 'jar');
send('POST', '/api/auth/login', ['jar' => $old, 'json' => ['email' => 'tco-a@demo.local', 'password' => 'DungMatKhau1']]);
$form = visitor('/reset-password?token=' . $token);
$post('/reset-password', $form, ['token' => $token, 'password' => 'ngan', 'password_confirmation' => 'ngan']);
$post('/reset-password', $form, ['token' => $token, 'password' => 'MatKhauMoi9', 'password_confirmation' => 'MatKhauMoi9']);
check('TCO-19', 'Quên mật khẩu', 'Đặt mật khẩu mới; mật khẩu cũ và phiên cũ hết hiệu lực; mã không lưu dạng thô', '200, 401, 401',
    $token !== '' && $stored === 0 && $apiLogin('MatKhauMoi9', '198.51.100.20')['code'] === 200 && $apiLogin('DungMatKhau1', '198.51.100.20')['code'] === 401 && send('GET', '/api/auth/me', ['jar' => $old, 'json' => []])['code'] === 401, "stored=$stored");
$again = visitor('/login');
$post('/reset-password', $again, ['token' => $token, 'password' => 'MatKhauKhac9', 'password_confirmation' => 'MatKhauKhac9']);
check('TCO-20', 'Quên mật khẩu', 'Liên kết chỉ dùng một lần', '401', $token !== '' && $apiLogin('MatKhauKhac9', '198.51.100.21')['code'] === 401, '');
$issue = $post('/admin/staff/reset-link', $admin, ['email' => 'tco-a@demo.local']);
$shown = send('GET', '/admin/staff', ['jar' => $admin['jar']])['raw'];
$t2 = preg_match('#/reset-password\?token=([a-f0-9]{64})#', $shown, $x) ? $x[1] : '';
if ($has('password_resets')) db()->exec("UPDATE password_resets SET expires_at = 1 WHERE user_id = $uid");
$expired = send('GET', '/reset-password?token=' . $t2);
$post('/reset-password', $again, ['token' => $t2, 'password' => 'MatKhauHetHan9', 'password_confirmation' => 'MatKhauHetHan9']);
$mgr = login('manager@demo.local', 'Manager123!');
$denied = $post('/admin/staff/reset-link', $mgr, ['email' => 'admin@demo.local']);
check('TCO-21', 'Quên mật khẩu', 'Quản trị viên cấp được liên kết; hết hạn thì vô hiệu; quản lý không cấp được', 'có liên kết, 401, 403',
    $t2 !== '' && str_contains($expired['raw'], 'hết hạn') && $apiLogin('MatKhauHetHan9', '198.51.100.22')['code'] === 401 && $denied['code'] === 403, $issue['code'] . ' ' . strlen($t2) . ' ' . $denied['code']);
$off = send('GET', '/forgot-password');
check('TCO-22', 'Quên mật khẩu', 'Chưa cấu hình gửi thư: trang hướng dẫn liên hệ, không hứa gửi email', '200, không có ô email', $off['code'] === 200 && !str_contains($off['raw'], 'id="email"') && str_contains($off['raw'], 'liên hệ'), (string) $off['code']);

// TCO-23/24: giới hạn hỏi AI
if ($has('rate_limits')) db()->exec('DELETE FROM rate_limits');
$ask = static fn (string $ip): array => send('POST', '/api/ai/chat', ['port' => 8013, 'ip' => $ip, 'json' => ['message' => 'xin chào']]);
$seen = [];
for ($i = 0; $i < 11; $i++) $seen[] = ($last = $ask('192.0.2.5'))['code'];
$other = $ask('192.0.2.6');
check('TCO-23', 'Giới hạn AI', 'Khách hỏi dồn dập bị giới hạn theo phút, khách khác không ảnh hưởng', '10 lần 200 rồi 429',
    array_count_values($seen) === [200 => 10, 429 => 1] && ($last['json']['success'] ?? null) === false && str_contains((string) ($last['json']['error'] ?? ''), 'thử lại') && $other['code'] === 200, json_encode($seen) . ' ' . $other['code']);
if ($has('rate_limits')) db()->exec("DELETE FROM rate_limits WHERE key LIKE 'ai-min%'");
$day = [];
for ($i = 0; $i < 3; $i++) $day[] = ($last = $ask('192.0.2.5'))['code'];
check('TCO-24', 'Giới hạn AI', 'Hết lượt trong ngày thì mời đăng nhập', '200, 200, 429 (giới hạn thử là 12)', $day === [200, 200, 429] && str_contains((string) ($last['json']['error'] ?? ''), 'hôm nay'), json_encode($day) . ' ' . ($last['json']['error'] ?? ''));

// TCO-25/26: hiển thị danh sách quản trị
db()->exec("INSERT INTO orders (code, customer_id, order_type, status, notes) SELECT 'ORD-TCO-25', id, 'dine_in', 'completed', 'TCO' FROM customers ORDER BY id LIMIT 1");
foreach (['paid', 'open'] as $state) {
    db()->exec("INSERT INTO invoices (invoice_code, order_id, customer_id, status, notes) SELECT 'INV-TCO-$state', id, customer_id, '$state', 'TCO' FROM orders WHERE code = 'ORD-TCO-25'");
}
$orders = send('GET', '/admin/orders', ['jar' => $admin['jar']])['raw'];
check('TCO-25', 'Đơn hàng', 'Đơn có hai hoá đơn chỉ hiện một dòng, theo hoá đơn mới nhất', '1 dòng, INV-TCO-open',
    substr_count($orders, 'ORD-TCO-25') === 1 && str_contains($orders, 'INV-TCO-open') && !str_contains($orders, 'INV-TCO-paid'), substr_count($orders, 'ORD-TCO-25') . ' dòng');
$staffPage = send('GET', '/admin/staff', ['jar' => $admin['jar']])['raw'];
check('TCO-26', 'Nhân viên', 'Trạng thái nhân viên không dùng nhãn của món ăn', 'Hoạt động', str_contains($staffPage, 'Hoạt động') && !str_contains($staffPage, 'Đang bán'), '');
db()->exec("DELETE FROM invoices WHERE invoice_code LIKE 'INV-TCO-%'");
$clean();

// TCO-27..30: đăng ký trùng, số điện thoại trùng và lỗi không lường trước
/** Gửi cùng một biểu mẫu nhiều lần cùng lúc, như khách bấm hai lần. */
function sendTogether(string $path, array $s, array $fields, int $times): array
{
    $multi = curl_multi_init();
    $all = [];
    for ($i = 0; $i < $times; $i++) {
        $ch = curl_init(BASE . $path);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_COOKIEFILE => $s['jar'],
            CURLOPT_POSTFIELDS => http_build_query($fields + ['csrf_token' => $s['csrf']]), CURLOPT_HTTPHEADER => ['Accept: text/html']]);
        curl_multi_add_handle($multi, $ch);
        $all[] = $ch;
    }
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.1);
    } while ($running > 0);
    return array_map(static fn ($ch): array => ['code' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'location' => (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL), 'raw' => (string) curl_multi_getcontent($ch)], $all);
}

if ($has('rate_limits')) db()->exec('DELETE FROM rate_limits');
db()->exec("DELETE FROM users WHERE email LIKE 'tco-%@example.com'");
$signup = ['full_name' => 'Khách TCO', 'email' => 'tco-dup@example.com', 'phone' => '', 'password' => 'MatKhauTco1', 'password_confirmation' => 'MatKhauTco1'];
$twice = sendTogether('/register', visitor('/register'), $signup, 4);
$ends = array_map(static fn (array $r): string => $r['code'] . ' ' . parse_url($r['location'], PHP_URL_PATH), $twice);
$accounts = (int) scalar("SELECT COUNT(*) FROM users u JOIN customers c ON c.user_id = u.id WHERE u.email = 'tco-dup@example.com'");
check('TCO-27', 'Đăng ký', 'Bấm đăng ký nhiều lần cùng lúc: một tài khoản, không lần nào lỗi máy chủ', '1 tài khoản, chỉ có 302 /profile hoặc 419 (phiên cũ đã đổi)',
    $accounts === 1 && in_array('302 /profile', $ends, true) && array_diff($ends, ['302 /profile', '419 ']) === [], $accounts . ' ' . json_encode($ends));

$stranger = visitor('/register');
$dup = $post('/register', $stranger, ['password' => 'KhongPhaiToi1', 'password_confirmation' => 'KhongPhaiToi1'] + $signup);
$dupPage = send('GET', '/register', ['jar' => $stranger['jar']])['raw'];
check('TCO-28', 'Đăng ký', 'Email đã có tài khoản, sai mật khẩu: báo rõ, giữ thông tin đã nhập, không đăng nhập', 'về /register, có thông báo',
    str_ends_with($dup['location'], '/register') && str_contains($dupPage, 'đã có tài khoản') && str_contains($dupPage, 'value="tco-dup@example.com"')
    && (int) scalar("SELECT COUNT(*) FROM sessions WHERE data LIKE '%KhongPhaiToi1%'") === 0, $dup['code'] . ' ' . $dup['location']);

$mine = visitor('/register');
$post('/register', $mine, ['email' => 'tco-two@example.com', 'phone' => '0900000027'] + $signup);
$me = visitor('/register');
$post('/register', $me, ['email' => 'tco-three@example.com'] + $signup);
$me['csrf'] = csrf_from_html(send('GET', '/profile', ['jar' => $me['jar']])['raw']);
$taken = $post('/profile', $me, ['full_name' => 'Khách TCO', 'phone' => '0900000027']);
$takenPage = send('GET', '/profile', ['jar' => $me['jar']])['raw'];
$mine['csrf'] = csrf_from_html(send('GET', '/profile', ['jar' => $mine['jar']])['raw']);
$blank = [$post('/profile', $me, ['full_name' => 'Khách TCO', 'phone' => ''])['code'], $post('/profile', $mine, ['full_name' => 'Khách TCO', 'phone' => ''])['code']];
check('TCO-29', 'Hồ sơ', 'Số điện thoại của người khác bị từ chối rõ ràng; nhiều người để trống được', '302 có thông báo, 302, 302',
    $taken['code'] === 302 && str_contains($takenPage, 'đã được sử dụng') && $blank === [302, 302]
    && (int) scalar("SELECT COUNT(*) FROM users WHERE email LIKE 'tco-%@example.com' AND phone IS NULL") === 3, $taken['code'] . ' ' . json_encode($blank));

$broken = send('GET', '/menu/99999999999');
$brokenApi = send('GET', '/api/menu/99999999999');
$leak = static fn (string $raw): bool => preg_match('/SQLSTATE|Stack trace|PDOException|\.php/', $raw) === 1;
check('TCO-30', 'Lỗi hệ thống', 'Lỗi không lường trước hiện trang thông báo, không lộ mã nguồn', '500, không lộ chi tiết',
    $broken['code'] === 500 && !$leak($broken['raw']) && str_contains($broken['raw'], 'Có lỗi xảy ra') && $brokenApi['code'] === 500 && !$leak($brokenApi['raw']) && ($brokenApi['json']['success'] ?? null) === false,
    $broken['code'] . ' ' . $brokenApi['code'] . ' ' . substr(trim(strip_tags($broken['raw'])), 0, 80));
db()->exec("DELETE FROM users WHERE email LIKE 'tco-%@example.com'");

exit(finish_summary());
