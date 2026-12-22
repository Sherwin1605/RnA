<?php
declare(strict_types=1);

/**
 * Kiểm thử an toàn đặt bàn, tiền cọc và phân quyền (TCS-xx).
 * Chạy khi PHP :8000, FastAPI :8001 và CSDL seed đang chạy. Phần webhook tự mở hai máy chủ PHP
 * phụ (:8011 có dịch vụ AI, :8012 mất dịch vụ AI) với khoá webhook thử nghiệm.
 */

require __DIR__ . '/test_lib.php';

const HOOK_SECRET = 'tcs-webhook-secret';

function form(string $path, array $fields, array $session): array
{
    $ch = curl_init(BASE . $path);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40,
        CURLOPT_COOKIEFILE => $session['jar'], CURLOPT_COOKIEJAR => $session['jar'],
        CURLOPT_HTTPHEADER => ['Accept: text/html'],
        CURLOPT_POSTFIELDS => http_build_query($fields + ['csrf_token' => $session['csrf']])]);
    $body = (string) curl_exec($ch);
    $out = ['code' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'location' => (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL), 'raw' => $body];
    curl_close($ch);
    return $out;
}

function scalar(string $sql, array $params = []): mixed
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st->fetchColumn();
}

$admin = login('admin@demo.local', 'Admin123!');
$manager = login('manager@demo.local', 'Manager123!');
$customer = login('customer@demo.local', 'Customer123!');
if (!$admin['me'] || !$manager['me'] || !$customer['me']) {
    fwrite(STDERR, "Demo account login failed\n");
    exit(2);
}

$tables = db()->query('SELECT table_no, id, capacity FROM tables WHERE is_active = 1 ORDER BY id')->fetchAll(PDO::FETCH_UNIQUE);
$small = null;
foreach ($tables as $t) if ($small === null || $t['capacity'] < $small['capacity']) $small = $t;
$allIds = array_map(static fn (array $t): int => (int) $t['id'], array_values($tables));
$day = (new DateTime('+100 days'))->format('Y-m-d');
$clean = static function () use ($day): void {
    db()->prepare('DELETE FROM reservations WHERE special_requests = ? OR reservation_date = ?')->execute(['TCS', $day]);
    db()->prepare("DELETE FROM ai_action_requests WHERE action_code LIKE 'TCS%'")->execute();
    db()->exec("DELETE FROM sepay_webhook_logs WHERE event_id LIKE 'BANK:TCS%'");
    db()->exec("DELETE FROM users WHERE email LIKE 'tcs-%@demo.local'");
};
$clean();
register_shutdown_function($clean);

$countTcs = static fn (): int => (int) scalar("SELECT COUNT(*) FROM reservations WHERE special_requests = 'TCS'");
$booking = static fn (array $over): array => $over + [
    'reservation_type' => 'table', 'reservation_date' => $day, 'start_time' => '18:00', 'end_time' => '20:00',
    'party_size' => 2, 'special_requests' => 'TCS',
];

// TCS-01..07: form web và API từ chối đơn không thể phục vụ
$now = new DateTime('now', new DateTimeZone('Asia/Ho_Chi_Minh'));
$today = $now->format('Y-m-d');
$bad = [
    'TCS-01' => ['20 khách vào bàn nhỏ nhất', ['party_size' => 20, 'table_ids' => [(int) $small['id']]]],
    'TCS-02' => ['2 khách chiếm mọi bàn', ['table_ids' => $allIds]],
    'TCS-03' => ['Đặt lúc 03:00 sáng', ['start_time' => '03:00', 'end_time' => '05:00']],
    'TCS-04' => ['Kết thúc sau giờ đóng cửa 22:00', ['start_time' => '21:00', 'end_time' => '23:00']],
    'TCS-05' => ['Đặt quá xa (10 năm)', ['reservation_date' => (new DateTime('+10 years'))->format('Y-m-d')]],
];
if ((int) $now->format('G') >= 11) {
    $bad['TCS-06'] = ['Giờ đã qua trong hôm nay', ['reservation_date' => $today, 'start_time' => '10:00', 'end_time' => '12:00']];
}
$bad['TCS-07'] = ['Ngày sai định dạng', ['reservation_date' => 'mai nhe']];
foreach ($bad as $id => [$name, $over]) {
    $before = $countTcs();
    $f = form('/bookings', $booking($over), $customer);
    $a = req('POST', '/api/bookings', $booking($over), $customer['jar'], $customer['csrf']);
    check($id, 'Đặt bàn', $name . ' bị từ chối', 'không tạo đơn; form quay lại, API 422',
        $countTcs() === $before && $f['code'] === 302 && str_ends_with($f['location'], '/bookings/create') && $a['code'] === 422,
        'form=' . $f['code'] . ' ' . $f['location'] . ', api=' . $a['code'] . ' ' . substr($a['raw'], 0, 160) . ', new=' . ($countTcs() - $before));
    $after = page('/bookings/create', $customer['jar']);
    if ($id === 'TCS-03') {
        check('TCS-08', 'Đặt bàn', 'Form nói rõ lý do từ chối', 'trang có "10:00"–"22:00" trong thông báo lỗi',
            str_contains($after['raw'], 'Nhà hàng nhận khách từ 10:00'), 'len=' . strlen($after['raw']));
    }
    db()->exec("DELETE FROM reservations WHERE special_requests = 'TCS'");
}

// TCS-09: đơn hợp lệ vẫn đặt được, chọn bàn và tự xếp
$ok1 = form('/bookings', $booking(['table_ids' => [(int) $small['id']]]), $customer);
$ok2 = form('/bookings', $booking([]), $customer);
check('TCS-09', 'Đặt bàn', 'Đơn hợp lệ vẫn đặt được (chọn bàn, tự xếp)', '2 đơn, 2 bàn khác nhau',
    $countTcs() === 2 && (int) scalar("SELECT COUNT(DISTINCT rt.table_id) FROM reservation_tables rt JOIN reservations r ON r.id = rt.reservation_id WHERE r.special_requests = 'TCS'") === 2,
    $ok1['location'] . ' ' . $ok2['location'] . ' n=' . $countTcs());

// TCS-10: bàn đã có khách thì báo lỗi, không lặng lẽ bỏ bàn đó
$big = null;
foreach ($tables as $t) if ((int) $t['id'] !== (int) $small['id'] && ($big === null || $t['capacity'] > $big['capacity'])) $big = $t;
$before = $countTcs();
form('/bookings', $booking(['party_size' => (int) $big['capacity'] + 1, 'table_ids' => [(int) $small['id'], (int) $big['id']]]), $customer);
check('TCS-10', 'Đặt bàn', 'Một trong các bàn đã chọn đã có khách thì từ chối cả đơn', 'không tạo đơn thiếu chỗ', $countTcs() === $before, 'new=' . ($countTcs() - $before));
db()->exec("DELETE FROM reservations WHERE special_requests = 'TCS'");

// TCS-11: nhiều khách bấm cùng lúc một bàn
$sessions = [];
for ($i = 0; $i < 6; $i++) $sessions[] = login('customer@demo.local', 'Customer123!');
$dupes = 0;
$rounds = 8;
for ($r = 0; $r < $rounds; $r++) {
    $mh = curl_multi_init();
    foreach ($sessions as $s) {
        $ch = curl_init(BASE . '/bookings');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $s['jar'],
            CURLOPT_HTTPHEADER => ['Accept: text/html'],
            CURLOPT_POSTFIELDS => http_build_query($booking(['table_ids' => [(int) $small['id']]]) + ['csrf_token' => $s['csrf']])]);
        curl_multi_add_handle($mh, $ch);
    }
    do { curl_multi_exec($mh, $running); curl_multi_select($mh, 0.2); } while ($running > 0);
    if ($countTcs() !== 1) $dupes++;
    db()->exec("DELETE FROM reservations WHERE special_requests = 'TCS'");
}
check('TCS-11', 'Đặt bàn', '6 khách bấm cùng lúc một bàn, lặp 8 vòng', 'mỗi vòng đúng 1 đơn', $dupes === 0, 'vòng sai=' . $dupes . '/' . $rounds);

// TCS-12: bàn AI đang giữ chờ cọc
$userId = (int) $admin['me']['id'];
$insHold = static function (string $code, string $ref, string $interval, float $deposit = 240000) use ($userId, $day, $small): int {
    $payload = json_encode(['reservation_type' => 'party', 'reservation_date' => $day, 'start_time' => '18:00', 'end_time' => '20:00',
        'party_size' => 2, 'zone_id' => null, 'zone_name' => '', 'table_ids' => [(int) $small['id']], 'special_requests' => 'TCS']);
    return (int) scalar("INSERT INTO ai_action_requests (action_code, user_id, action_type, status, payload, deposit_amount, payment_reference, expires_at)
        VALUES (?, ?, 'create_booking', 'awaiting_payment', ?::jsonb, ?, ?, NOW() + ?::interval) RETURNING id", [$code, $userId, $payload, $deposit, $ref, $interval]);
};
$insHold('TCS-H1', 'AIDEP990101AAAAA1', '30 minutes');
$held = form('/bookings', $booking(['table_ids' => [(int) $small['id']]]), $customer);
$heldCount = $countTcs();
$av = req('GET', '/bookings/availability?date=' . $day . '&start=18:00&end=20:00', null, $customer['jar']);
$free = array_column($av['json']['tables'] ?? [], 'free', 'id');
check('TCS-12', 'Đặt bàn', 'Bàn đang giữ chờ chuyển khoản không cho khách khác đặt', '0 đơn, bàn hiện "đã có khách"',
    $heldCount === 0 && ($free[(int) $small['id']] ?? null) === false, 'n=' . $heldCount . ', free=' . json_encode($free[(int) $small['id']] ?? null));
db()->exec("UPDATE ai_action_requests SET expires_at = NOW() - INTERVAL '1 minute' WHERE action_code = 'TCS-H1'");
form('/bookings', $booking(['table_ids' => [(int) $small['id']]]), $customer);
check('TCS-13', 'Đặt bàn', 'Hết hạn giữ thì bàn được đặt lại', '1 đơn', $countTcs() === 1, 'n=' . $countTcs());
db()->exec("DELETE FROM reservations WHERE special_requests = 'TCS'");
db()->exec("DELETE FROM ai_action_requests WHERE action_code LIKE 'TCS%'");

// ---- Webhook SePay --------------------------------------------------------
$env = env_file(ROOT . '/.env');
$procs = [];
foreach ([8011 => $env['AI_BASE_URL'] ?? AI_BASE, 8012 => 'http://127.0.0.1:9'] as $port => $aiUrl) {
    $procs[] = proc_open(['php', '-S', '127.0.0.1:' . $port, '-t', ROOT . '/public', ROOT . '/public/router.php'],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, ROOT,
        ['SEPAY_WEBHOOK_SECRET' => HOOK_SECRET, 'AI_BASE_URL' => $aiUrl] + getenv());
}
register_shutdown_function(static function () use ($procs): void { foreach ($procs as $p) proc_terminate($p); });
usleep(1200000);

function hook(int $port, string $id, string $content, float $amount): array
{
    $ch = curl_init('http://127.0.0.1:' . $port . '/api/payments/sepay/ipn');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Apikey ' . HOOK_SECRET],
        CURLOPT_POSTFIELDS => json_encode(['id' => $id, 'transferType' => 'in', 'transferAmount' => $amount, 'content' => $content, 'referenceCode' => 'FT' . $id])]);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['code' => $code, 'json' => json_decode($raw, true), 'raw' => $raw];
}
$log = static function (string $id): array {
    $st = db()->prepare('SELECT processed_at, status FROM sepay_webhook_logs WHERE event_id = ?');
    $st->execute(['BANK:' . $id]);
    return $st->fetch() ?: [];
};

// TCS-14/15: dịch vụ AI lỗi đúng lúc tiền về, SePay gửi lại sau
$actionId = $insHold('TCS-P1', 'AIDEP990101AAAAA2', '30 minutes');
$down = hook(8012, 'TCS1', 'CK AIDEP990101AAAAA2', 240000);
check('TCS-14', 'Webhook', 'Dịch vụ AI không phản hồi: báo lỗi để SePay gửi lại', 'HTTP 5xx, success khác true, chưa đánh dấu đã xử lý',
    $down['code'] >= 500 && empty($down['json']['success']) && $log('TCS1') === ['processed_at' => null, 'status' => 'in'], $down['code'] . ' ' . $down['raw'] . ' ' . json_encode($log('TCS1')));
$retry = hook(8011, 'TCS1', 'CK AIDEP990101AAAAA2', 240000);
$again = hook(8011, 'TCS1', 'CK AIDEP990101AAAAA2', 240000);
$act = db()->query('SELECT status, paid_amount, resulting_reservation_id FROM ai_action_requests WHERE id = ' . $actionId)->fetch();
check('TCS-15', 'Webhook', 'Gửi lại cùng giao dịch: ghi đúng một đơn đã cọc', 'executed, 240.000, 1 đơn, lần sau không ghi thêm',
    $retry['code'] === 200 && ($retry['json']['success'] ?? null) === true && $again['code'] === 200
        && $act['status'] === 'executed' && (float) $act['paid_amount'] === 240000.0 && $countTcs() === 1
        && ($log('TCS1')['processed_at'] ?? null) !== null,
    $retry['code'] . ' ' . json_encode($act) . ' n=' . $countTcs());

// TCS-16/17: cọc đơn đặt qua web; tiền không khớp đơn nào
db()->exec("DELETE FROM reservations WHERE special_requests = 'TCS'");
form('/bookings', $booking(['reservation_type' => 'party', 'party_size' => 6]), $customer);
$webId = (int) scalar("SELECT id FROM reservations WHERE special_requests = 'TCS'");
$inv = (string) scalar('SELECT invoice_code FROM invoices WHERE reservation_id = ?', [$webId]);
$due = (float) scalar('SELECT deposit_amount FROM reservations WHERE id = ?', [$webId]);
db()->prepare("INSERT INTO sepay_webhook_logs (event_id, code, amount, raw) VALUES ('BANK:TCS2', ?, ?, '{}')")->execute([$inv, $due]); // lần trước hỏng giữa chừng
$h1 = hook(8011, 'TCS2', 'CK ' . $inv, $due);
$h2 = hook(8011, 'TCS2', 'CK ' . $inv, $due);
$res = db()->query('SELECT deposit_paid, status FROM reservations WHERE id = ' . $webId)->fetch();
check('TCS-16', 'Webhook', 'Lần trước hỏng giữa chừng, gửi lại vẫn ghi cọc đơn web', 'đơn confirmed, đủ cọc',
    $h1['code'] === 200 && $h2['code'] === 200 && $due > 0 && (float) $res['deposit_paid'] === $due && $res['status'] === 'confirmed',
    json_encode($res) . ' due=' . $due . ' ' . $h1['raw']);
hook(8011, 'TCS3', 'chuyen tien an trua', 50000);
hook(8011, 'TCS4', 'CK AIDEP990101AAAAA9', 50000);
$insHold('TCS-P2', 'AIDEP990101AAAAA3', '30 minutes');
hook(8011, 'TCS5', 'CK AIDEP990101AAAAA3', 1000);
check('TCS-17', 'Webhook', 'Tiền không khớp đơn hoặc thiếu tiền được đánh dấu để quản lý xem', 'unmatched, unmatched, underpaid',
    ($log('TCS3')['status'] ?? '') === 'unmatched' && ($log('TCS4')['status'] ?? '') === 'unmatched' && ($log('TCS5')['status'] ?? '') === 'underpaid',
    json_encode([$log('TCS3'), $log('TCS4'), $log('TCS5')]));
$approvals = page('/admin/ai-approvals', $admin['jar']);
check('TCS-18', 'Webhook', 'Trang duyệt AI hiện nhãn giao dịch cần xem', '"Chưa khớp đơn" và "Thiếu tiền"',
    $approvals['code'] === 200 && str_contains($approvals['raw'], 'Chưa khớp đơn') && str_contains($approvals['raw'], 'Thiếu tiền'), 'http=' . $approvals['code']);

// ---- Phân quyền nhân viên --------------------------------------------------
$roles = db()->query('SELECT name, id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
$newStaff = static fn (string $key, int $role): array => ['full_name' => 'TCS ' . $key, 'email' => 'tcs-' . $key . '@demo.local', 'password' => 'Tcs12345!',
    'position' => 'Thử', 'employee_code' => 'TCS-' . $key, 'role_id' => $role, 'hire_date' => '2026-01-01', 'status' => 'active'];
$hasUser = static fn (string $key): int => (int) scalar('SELECT COUNT(*) FROM users WHERE email = ?', ['tcs-' . $key . '@demo.local']);

$s1 = form('/admin/staff', $newStaff('a', (int) $roles['admin']), $manager);
$s2 = form('/admin/staff', $newStaff('m', (int) $roles['manager']), $manager);
check('TCS-19', 'Phân quyền', 'Quản lý không tạo được tài khoản admin/quản lý', '403, không tạo', $s1['code'] === 403 && $s2['code'] === 403 && $hasUser('a') + $hasUser('m') === 0,
    $s1['code'] . '/' . $s2['code'] . ' created=' . ($hasUser('a') + $hasUser('m')));
form('/admin/staff', $newStaff('r', (int) $roles['receptionist']), $manager);
check('TCS-20', 'Phân quyền', 'Quản lý vẫn tạo được nhân viên thường', '1 tài khoản', $hasUser('r') === 1, 'n=' . $hasUser('r'));
$rid = (int) scalar("SELECT s.id FROM staff s JOIN users u ON u.id = s.user_id WHERE u.email = 'tcs-r@demo.local'");
$up = form('/admin/staff/' . $rid, ['full_name' => 'TCS r', 'position' => 'Thử', 'role_id' => (int) $roles['admin'], 'hire_date' => '2026-01-01', 'status' => 'active'], $manager);
$roleNow = (int) scalar("SELECT role_id FROM users WHERE email = 'tcs-r@demo.local'");
check('TCS-21', 'Phân quyền', 'Quản lý không nâng nhân viên lên admin', '403, giữ vai trò cũ', $up['code'] === 403 && $roleNow === (int) $roles['receptionist'], $up['code'] . ' role=' . $roleNow);
form('/admin/staff', $newStaff('b', (int) $roles['admin']), $admin);
$aid = (int) scalar("SELECT s.id FROM staff s JOIN users u ON u.id = s.user_id WHERE u.email = 'tcs-b@demo.local'");
$hash = scalar("SELECT password_hash FROM users WHERE email = 'tcs-b@demo.local'");
$tk = form('/admin/staff/' . $aid, ['full_name' => 'TCS b', 'position' => 'Thử', 'role_id' => (int) $roles['receptionist'], 'password' => 'Hacked123!', 'hire_date' => '2026-01-01', 'status' => 'active'], $manager);
check('TCS-22', 'Phân quyền', 'Admin tạo được admin; quản lý không sửa hay đổi mật khẩu tài khoản admin', '403, mật khẩu giữ nguyên',
    $aid > 0 && $tk['code'] === 403 && $hash === scalar("SELECT password_hash FROM users WHERE email = 'tcs-b@demo.local'"), 'id=' . $aid . ' code=' . $tk['code']);
$formPage = page('/admin/staff/create', $manager['jar']);
$listPage = page('/admin/staff', $manager['jar']);
check('TCS-23', 'Phân quyền', 'Form và danh sách của quản lý không đưa ra lựa chọn bị cấm', 'không có option admin, không có nút sửa admin',
    $formPage['code'] === 200 && !str_contains($formPage['raw'], '<option value="' . (int) $roles['admin'] . '"') && !str_contains($listPage['raw'], '/admin/staff/' . $aid . '/edit') && str_contains($listPage['raw'], '/admin/staff/' . $rid . '/edit'),
    'http=' . $formPage['code']);
$badRole = form('/admin/staff', $newStaff('z', 999999), $admin);
check('TCS-24', 'Phân quyền', 'Vai trò không tồn tại bị từ chối', 'quay lại form, không tạo', $badRole['code'] === 302 && $hasUser('z') === 0, 'code=' . $badRole['code']);

// ---- Tiền cọc dùng chung, hủy đơn đã cọc, doanh thu -------------------------
require_once ROOT . '/vendor/autoload.php';

// TCS-25: cùng đầu vào thì PHP (form web) và Python (Trợ lý AI) ra cùng số tiền cọc
$cases = [];
foreach (['table', 'party'] as $type) foreach ([1, 3, 4, 5, 6, 10, 12, 20] as $guests)
    foreach (['2027-03-04', '2027-03-05', '2027-03-06', '2027-03-07', '2027-03-08'] as $d) foreach (['17:59', '18:00', '20:30', '20:31'] as $t)
        foreach (['Trong nhà', 'Private room'] as $zone) foreach ([0, 599000, 1002500, 2990000, 9000000] as $price)
            $cases[] = [$type, $guests, $d, $t, $zone, $price];
$py = proc_open(['python3', '-c', 'import json,sys;sys.path.insert(0,"backend");import guardrails as g
print(json.dumps([(lambda q:[int(q["deposit_amount"]),[b["amount"] for b in q["breakdown"]]])(g.calculate_deposit_quote(reservation_type=c[0],party_size=c[1],reservation_date=c[2],start_time=c[3],zone_name=c[4],combo_price=c[5])) for c in json.load(sys.stdin)]))'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $io, ROOT);
fwrite($io[0], json_encode($cases));
fclose($io[0]);
$want = json_decode((string) stream_get_contents($io[1]), true);
proc_close($py);
$diff = [];
if (class_exists(App\Services\DepositPolicy::class)) {
    foreach ($cases as $i => $c) {
        $q = App\Services\DepositPolicy::quote(...$c);
        if ([(int) $q['amount'], array_column($q['breakdown'], 'amount')] !== ($want[$i] ?? null)) $diff[] = [$c, $q['amount'], $want[$i] ?? null];
    }
}
check('TCS-25', 'Tiền cọc', 'Form web và Trợ lý AI tính cùng mức cọc (' . count($cases) . ' tình huống)', '0 khác biệt',
    class_exists(App\Services\DepositPolicy::class) && count((array) $want) === count($cases) && $diff === [], count($diff) . ' khác: ' . json_encode(array_slice($diff, 0, 2)));

// TCS-26..29: đặt qua form thật
$reset = static function () use ($customer): void {
    db()->exec("DELETE FROM reservations WHERE special_requests LIKE '%TCS%'");
    db()->exec("DELETE FROM ai_action_requests WHERE action_type = 'cancel_booking' AND payload->>'cancel_reason' LIKE 'Khách hủy qua%'");
};
register_shutdown_function($reset);
$reset();
$sat = (new DateTime($day))->modify('next saturday')->format('Y-m-d');
$zones = db()->query('SELECT name, id FROM zones')->fetchAll(PDO::FETCH_KEY_PAIR);
$last = static fn (): array => db()->query("SELECT r.*, (SELECT string_agg(DISTINCT z.name, ',') FROM reservation_tables rt JOIN tables t ON t.id = rt.table_id JOIN zones z ON z.id = t.zone_id WHERE rt.reservation_id = r.id) AS zones
    FROM reservations r WHERE special_requests LIKE '%TCS%' ORDER BY id DESC LIMIT 1")->fetch() ?: [];
form('/bookings', $booking(['reservation_date' => $sat, 'start_time' => '19:00', 'end_time' => '21:00', 'party_size' => 4]), $customer);
$r = $last();
check('TCS-26', 'Tiền cọc', 'Web: 4 khách tối thứ Bảy, không chọn khu vực', 'cọc 100.000, không tự xếp vào phòng VIP',
    (float) ($r['deposit_amount'] ?? 0) === 100000.0 && ($r['zones'] ?? 'Private room') !== 'Private room', json_encode($r));
$reset();
form('/bookings', $booking(['party_size' => 2, 'zone_id' => $zones['Private room']]), $customer);
$r = $last();
check('TCS-27', 'Tiền cọc', 'Web: chọn Phòng VIP thì xếp đúng khu vực và cọc tối thiểu 500.000', '500.000, Private room',
    (float) ($r['deposit_amount'] ?? 0) === 500000.0 && ($r['zones'] ?? '') === 'Private room', json_encode($r));
$reset();
$combo = db()->query('SELECT code, name, price FROM combos WHERE is_active = 1 ORDER BY price DESC LIMIT 1')->fetch();
$quote = req('GET', '/bookings/quote?' . http_build_query(['reservation_type' => 'table', 'party_size' => 4, 'reservation_date' => $day, 'start_time' => '12:00', 'end_time' => '14:00', 'combo_code' => $combo['code']]), null, $customer['jar']);
form('/bookings', $booking(['party_size' => 4, 'start_time' => '12:00', 'end_time' => '14:00', 'combo_code' => $combo['code']]), $customer);
$r = $last();
$expect = max(200000.0, min(1000000.0, round((float) $combo['price'] * 0.2, -3)));
check('TCS-28', 'Tiền cọc', 'Web: đặt kèm combo cọc 20% giá combo, báo giá trước khi gửi khớp đơn', (string) $expect . ', ghi mã combo vào đơn',
    (float) ($r['deposit_amount'] ?? 0) === $expect && (float) ($quote['json']['amount'] ?? -1) === $expect && str_contains((string) ($r['special_requests'] ?? ''), $combo['code']),
    json_encode($r) . ' quote=' . $quote['raw']);
$reset();
form('/bookings', $booking(['party_size' => 2, 'combo_code' => 'KHONGCO']), $customer);
check('TCS-29', 'Tiền cọc', 'Mã combo không tồn tại bị từ chối', 'không tạo đơn', $last() === [], json_encode($last()));

// TCS-30..33: hủy đơn
$paidBooking = static function () use ($reset, $booking, $customer, $last): int {
    $reset();
    form('/bookings', $booking(['reservation_type' => 'party', 'party_size' => 6]), $customer);
    $id = (int) ($last()['id'] ?? 0);
    db()->exec('UPDATE reservations SET deposit_paid = deposit_amount, status = \'confirmed\' WHERE id = ' . $id);
    return $id;
};
$cancelReqs = static fn (int $id): array => db()->query("SELECT id, status, requires_admin_approval, paid_amount FROM ai_action_requests WHERE action_type = 'cancel_booking' AND payload->>'reservation_id' = '$id'")->fetchAll();
$statusOf = static fn (int $id): string => (string) scalar('SELECT status FROM reservations WHERE id = ?', [$id]);
$bid = $paidBooking();
form('/bookings/' . $bid . '/cancel', [], $customer);
form('/bookings/' . $bid . '/cancel', [], $customer);
$reqs = $cancelReqs($bid);
$mine = page('/bookings', $customer['jar']);
check('TCS-30', 'Hủy đơn', 'Web: hủy đơn đã cọc tạo đúng một yêu cầu chờ quản lý, đơn chưa hủy ngay', '1 yêu cầu awaiting_admin_approval, đơn confirmed, trang của khách báo đang chờ',
    count($reqs) === 1 && $reqs[0]['status'] === 'awaiting_admin_approval' && (float) $reqs[0]['paid_amount'] > 0 && $statusOf($bid) === 'confirmed' && str_contains($mine['raw'], 'Đang chờ duyệt hủy'),
    json_encode($reqs) . ' ' . $statusOf($bid));
$list = page('/admin/ai-approvals', $admin['jar']);
$aid = (int) ($reqs[0]['id'] ?? 0);
form('/admin/ai-approvals/' . $aid . '/reject', ['review_note' => 'Giữ đơn'], $admin);
$afterReject = $statusOf($bid);
$note = (string) scalar('SELECT body FROM notifications WHERE reservation_id = ? ORDER BY id DESC LIMIT 1', [$bid]);
form('/bookings/' . $bid . '/cancel', [], $customer);
$aid2 = (int) (array_values(array_filter($cancelReqs($bid), static fn (array $q): bool => $q['status'] === 'awaiting_admin_approval'))[0]['id'] ?? 0);
form('/admin/ai-approvals/' . $aid2 . '/approve', ['review_note' => 'Hoàn 100%'], $admin);
check('TCS-31', 'Hủy đơn', 'Quản lý từ chối thì giữ đơn và báo khách; duyệt thì đơn được hủy', 'confirmed, có thông báo, rồi cancelled; trang duyệt gợi ý mức hoàn',
    $aid > 0 && $afterReject === 'confirmed' && str_contains($note, 'Giữ đơn') && $statusOf($bid) === 'cancelled' && str_contains($list['raw'], 'Hoàn 100%') && !str_contains($list['raw'], 'Warning'),
    $afterReject . ' / ' . $note . ' / ' . $statusOf($bid));
$bid = $paidBooking();
$api = req('POST', '/api/bookings/' . $bid . '/cancel', [], $customer['jar'], $customer['csrf']);
check('TCS-32', 'Hủy đơn', 'API: hủy đơn đã cọc cũng phải chờ duyệt', '202, 1 yêu cầu, đơn confirmed', $api['code'] === 202 && count($cancelReqs($bid)) === 1 && $statusOf($bid) === 'confirmed', $api['code'] . ' ' . $api['raw']);
$reset();
form('/bookings', $booking([]), $customer);
$bid = (int) ($last()['id'] ?? 0);
$created = (string) ($last()['created_at'] ?? '2000-01-01');
form('/bookings/' . $bid . '/cancel', [], $customer);
check('TCS-33', 'Hủy đơn', 'Đơn chưa cọc vẫn hủy ngay', 'cancelled, không có yêu cầu chờ', $bid > 0 && $statusOf($bid) === 'cancelled' && $cancelReqs($bid) === [], $statusOf($bid));
$vnNow = new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh'));
$gap = abs($vnNow->getTimestamp() - (new DateTimeImmutable($created, new DateTimeZone('Asia/Ho_Chi_Minh')))->getTimestamp());
check('TCS-34', 'Giờ Việt Nam', 'Giờ tạo đơn trong CSDL là giờ Việt Nam', 'lệch dưới 5 phút', $gap < 300, 'created_at=' . $created . ' lệch ' . $gap . 's');

// TCS-35..37: doanh thu
$summary = static fn (): float => (float) (req('GET', '/api/admin/summary', null, $admin['jar'])['json']['data']['revenue_today'] ?? -1);
$cust = (int) scalar('SELECT id FROM customers WHERE user_id = ?', [(int) $customer['me']['id']]);
$mkOrder = static fn (string $code, ?int $res = null): int => (int) scalar("INSERT INTO orders (code, customer_id, reservation_id, status, subtotal, total) VALUES (?, ?, ?, 'served', 900000, 900000) RETURNING id", [$code, $cust, $res]);
$dropOrders = static fn () => db()->exec("DELETE FROM orders WHERE code LIKE 'TCS-%'");
$dropOrders();
register_shutdown_function($dropOrders);
$before = $summary();
$oid = $mkOrder('TCS-O1');
form('/admin/orders/' . $oid . '/status', ['status' => 'completed'], $admin);
$once = $summary();
form('/admin/orders/' . $oid . '/status', ['status' => 'completed'], $admin);
$twice = $summary();
check('TCS-35', 'Doanh thu', 'Hoàn thành đơn ghi nhận tiền đúng một lần', '+900.000', $before >= 0 && $once - $before === 900000.0 && $twice === $once, "$before → $once → $twice");
$oid = $mkOrder('TCS-O2');
req('POST', '/api/admin/orders/' . $oid . '/status', ['status' => 'completed'], $admin['jar'], $admin['csrf']);
$viaApi = $summary();
check('TCS-36', 'Doanh thu', 'Hoàn thành đơn qua API cũng ghi nhận tiền', '+900.000', $viaApi - $twice === 900000.0, "$twice → $viaApi");
$bid = $paidBooking();
$dep = (float) scalar('SELECT deposit_paid FROM reservations WHERE id = ?', [$bid]);
db()->exec("UPDATE payments SET status = 'paid', paid_at = (NOW() AT TIME ZONE 'Asia/Ho_Chi_Minh') WHERE reservation_id = $bid");
$withDep = $summary();
form('/admin/orders/' . $mkOrder('TCS-O3', $bid) . '/status', ['status' => 'completed'], $admin);
$total = $summary();
db()->exec("UPDATE reservations SET status = 'cancelled' WHERE id = $bid");
check('TCS-37', 'Doanh thu', 'Đơn có cọc: trừ cọc đã thu; cọc của đơn đã hủy không tính doanh thu', 'cọc + phần còn lại = 900.000; hủy thì bớt cọc',
    $dep > 0 && $withDep - $viaApi === $dep && $total - $viaApi === 900000.0 && $total - $summary() === $dep, "cọc=$dep, $viaApi → $withDep → $total → " . $summary());

// TCS-38..40: tìm món, ảnh
$names = static fn (string $q): array => array_column(req('GET', '/api/menu?q=' . urlencode($q))['json']['data'] ?? [], 'name');
$plain = $names('pho bo');
$web = page('/menu?q=' . urlencode('PHO BO'));
check('TCS-38', 'Tìm món', 'Gõ không dấu vẫn ra món', '"pho bo" ra Phở bò ở API và trang thực đơn',
    $plain !== [] && count(array_filter($plain, static fn (string $n): bool => str_contains(mb_strtolower($n), 'phở bò'))) > 0 && str_contains(mb_strtolower($web['raw']), 'phở bò tái'), json_encode(array_slice($plain, 0, 5), JSON_UNESCAPED_UNICODE));
$exact = $names('bơ');
check('TCS-39', 'Tìm món', 'Gõ có dấu thì phân biệt dấu; ký tự đặc biệt không gây lỗi', '"bơ" không ra món chỉ có "bò"',
    !in_array('Phở bò tái', $exact, true) && page('/menu?q=' . urlencode("('%_[\\"))['code'] === 200 && page('/admin/inventory?q=' . urlencode('thit bo'), $admin['jar'])['code'] === 200, json_encode($exact, JSON_UNESCAPED_UNICODE));
$missing = [];
$unversioned = 0;
foreach (['/', '/menu', '/combos', '/login'] as $path) {
    preg_match_all('#(?:src|href)="[^"]*?(/assets/[^"]+)"#', page($path)['raw'], $m);
    foreach (array_unique($m[1]) as $asset) {
        if (!str_contains($asset, '?v=')) $unversioned++;
        if (!is_file(ROOT . '/public' . strtok($asset, '?'))) $missing[] = $asset;
    }
}
check('TCS-40', 'Ảnh', 'Mọi tệp tĩnh trên trang khách tồn tại và có phiên bản để trình duyệt nhớ lâu', '0 thiếu, 0 không phiên bản', $missing === [] && $unversioned === 0, json_encode($missing) . ' không phiên bản=' . $unversioned);

exit(finish_summary());
