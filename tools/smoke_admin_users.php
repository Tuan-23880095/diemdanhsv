<?php
declare(strict_types=1);

/**
 * tools/smoke_admin_users.php — Kiểm thử tab "Giảng viên" (api/lib/admin_users.php,
 * docs/04-API-PHP.md mục 50): chỉ ADMIN, bắt nhập lại mật khẩu, mật khẩu chỉ trả
 * một lần và không lộ vào audit_log, không tự khoá/hạ quyền mình, không mất ADMIN
 * cuối, khoá/đặt lại huỷ phiên. CLI-ONLY, CHỈ CSDL THỬ.
 *
 *   php tools/smoke_admin_users.php --config=../private/config.test.php
 *
 * Gieo tài khoản demo tiền tố AUS_ / tên đăng nhập aus_*, dọn sạch trước và sau.
 */

if (php_sapi_name() !== 'cli') { http_response_code(403); exit('Chỉ chạy được từ CLI.'); }

$root = dirname(__DIR__);
$configPath = null;
foreach (array_slice($argv, 1) as $arg) if (str_starts_with($arg, '--config=')) $configPath = realpath(substr($arg, 9)) ?: null;
if ($configPath === null) { fwrite(STDERR, "Bắt buộc --config=<file cấu hình CSDL THỬ>.\n"); exit(2); }
if (basename($configPath) === 'config.php') { fwrite(STDERR, "Từ chối: đây giống file cấu hình CSDL THẬT.\n"); exit(2); }

define('API_INPROCESS', true);
putenv('DIEMDANH_CONFIG=' . $configPath);
$_SERVER['REMOTE_ADDR'] = '127.0.0.10';
date_default_timezone_set('Asia/Ho_Chi_Minh');
ini_set('error_log', sys_get_temp_dir() . '/diemdanhsv-smoke-users.log');
foreach (['response', 'config', 'db', 'audit', 'ratelimit', 'mailer', 'auth', 'gradeauth', 'roles', 'attendance', 'queries', 'admin', 'admin_users', 'grading', 'checkin_audit', 'actions'] as $lib) {
    require $root . '/api/lib/' . $lib . '.php';
}

$pass = 0; $fail = 0;
function check(string $name, bool $ok, $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; return; }
    $fail++; echo "  FAIL  $name" . ($detail !== '' ? '  → ' . (is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE)) : '') . "\n";
}
function call(string $method, array $params): array
{
    try { api_dispatch((string) $params['action'], $method, $params); return ['status' => 'error', 'message' => '(không phản hồi)']; }
    catch (ApiResponse $r) { return json_decode(json_encode($r->payload, JSON_UNESCAPED_UNICODE), true); }
    catch (Throwable $e) { return ['status' => 'error', 'message' => get_class($e) . ': ' . $e->getMessage()]; }
}
function ok(array $r): bool { return ($r['status'] ?? '') === 'success'; }
function err(array $r, string $c = ''): bool { return ($r['status'] ?? '') === 'error' && ($c === '' || str_contains((string) $r['message'], $c)); }

$pdo = db();
// Chỉ đụng dòng tiền tố AUS_/aus_ (và bộ đếm admin_confirm_user). Cần CSDL thử không có ADMIN nào khác.
$cleanup = static function (PDO $pdo): void {
    $pdo->exec("DELETE FROM auth_tokens WHERE SubjectID LIKE 'AUS\\_%' OR SubjectID IN (SELECT UserID FROM users WHERE Username LIKE 'aus\\_%')");
    $pdo->exec("DELETE FROM audit_log WHERE Actor LIKE 'AUS\\_%'");
    $pdo->exec("DELETE FROM rate_limits WHERE Bucket = 'admin_confirm_user'");
    $pdo->exec("DELETE FROM users WHERE UserID LIKE 'AUS\\_%' OR Username LIKE 'aus\\_%'");
};
$cleanup($pdo);
$otherAdmins = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE Role='ADMIN' AND Status='ACTIVE'")->fetchColumn();
if ($otherAdmins > 0) { fwrite(STDERR, "CSDL thử đã có $otherAdmins ADMIN khác — phép thử 'ADMIN cuối cùng' cần CSDL thử sạch.\n"); exit(2); }

$ADMIN_PW = 'Ad-min-Pass-123';
$ins = static function (string $id, string $u, string $role, string $pw) use ($pdo): void {
    $pdo->prepare("INSERT INTO users (UserID, Username, FullName, PasswordHash, Role, Status) VALUES (?, ?, ?, ?, ?, 'ACTIVE')")
        ->execute([$id, $u, 'Demo ' . $u, password_hash($pw, PASSWORD_DEFAULT), $role]);
};
$ins('AUS_A1', 'aus_admin', 'ADMIN', $ADMIN_PW);
$ins('AUS_L1', 'aus_gv', 'LECTURER', 'Gv-Pass-123');
$tok = static function (string $sub) use ($pdo): string { $t = bin2hex(random_bytes(32)); $pdo->prepare("INSERT INTO auth_tokens (Token, Kind, SubjectID, ExpiresAt) VALUES (?, 'LECTURER', ?, NOW() + INTERVAL 1 HOUR)")->execute([$t, $sub]); return $t; };
$adm = $tok('AUS_A1'); $gv = $tok('AUS_L1');
$tokCount = static fn (string $sub): int => (int) $pdo->query("SELECT COUNT(*) FROM auth_tokens WHERE SubjectID = " . $pdo->quote($sub))->fetchColumn();

echo "== Quyền ==\n";
check('không token → lỗi', err(call('GET', ['action' => 'adminListUsers'])));
check('LECTURER xem danh sách → bị chặn', err(call('GET', ['action' => 'adminListUsers', 'token' => $gv]), 'không có quyền'));
check('LECTURER tạo tài khoản → bị chặn', err(call('POST', ['action' => 'adminCreateUser', 'token' => $gv, 'confirmPassword' => 'Gv-Pass-123', 'username' => 'aus_x', 'fullName' => 'X Y']), 'không có quyền'));
check('GET cho action ghi → lỗi phương thức', err(call('GET', ['action' => 'adminCreateUser', 'token' => $adm])));
$r = call('GET', ['action' => 'adminListUsers', 'token' => $adm]);
$first = $r['data'][0] ?? [];
check('ADMIN xem danh sách, không có hash', ok($r) && count($r['data']) >= 2 && !array_key_exists('PasswordHash', $first) && !array_key_exists('Salt', $first), $first);
$self = array_values(array_filter($r['data'] ?? [], fn ($u) => $u['UserID'] === 'AUS_A1'))[0] ?? [];
check('đánh dấu IsSelf đúng', ($self['IsSelf'] ?? null) === true);

echo "== Tạo tài khoản ==\n";
$base = ['action' => 'adminCreateUser', 'token' => $adm, 'username' => 'aus_gv2', 'fullName' => '  Nguyễn   Văn  B ', 'email' => 'b@example.invalid'];
check('thiếu mật khẩu xác nhận → lỗi', err(call('POST', $base), 'xác nhận'));
check('sai mật khẩu xác nhận → lỗi', err(call('POST', $base + ['confirmPassword' => 'sai']), 'xác nhận'));
check('tên đăng nhập có dấu/khoảng trắng → lỗi', err(call('POST', array_merge($base, ['username' => 'nguyễn b', 'confirmPassword' => $ADMIN_PW])), 'Tên đăng nhập'));
check('mật khẩu tự đặt quá ngắn → lỗi', err(call('POST', $base + ['confirmPassword' => $ADMIN_PW, 'newPassword' => 'abc']), 'ít nhất'));
check('email sai → lỗi', err(call('POST', array_merge($base, ['email' => 'khong-phai-email', 'confirmPassword' => $ADMIN_PW])), 'Email'));
$r = call('POST', $base + ['confirmPassword' => $ADMIN_PW]);
$newId = $r['data']['userId'] ?? '';
$pw1 = $r['data']['password'] ?? '';
check('tạo được, mật khẩu tự sinh 12 ký tự', ok($r) && strlen($pw1) === 12 && ($r['data']['generated'] ?? null) === true && preg_match('/^U\d{7}$/', $newId) === 1, $r['message'] ?? '');
$row = $pdo->query("SELECT * FROM users WHERE UserID = " . $pdo->quote($newId))->fetch();
check('CSDL: họ tên gọn khoảng trắng, LECTURER, ACTIVE, bcrypt', ($row['FullName'] ?? '') === 'Nguyễn Văn B' && $row['Role'] === 'LECTURER' && $row['Status'] === 'ACTIVE' && str_starts_with($row['PasswordHash'], '$2y$') && $row['Salt'] === null, $row);
check('giảng viên mới đăng nhập được', ok(call('POST', ['action' => 'login', 'username' => 'aus_gv2', 'password' => $pw1])));
check('trùng tên đăng nhập → lỗi', err(call('POST', $base + ['confirmPassword' => $ADMIN_PW]), 'đã có'));
$r = call('POST', array_merge($base, ['username' => 'aus_gv3', 'confirmPassword' => $ADMIN_PW, 'newPassword' => 'TuDat-2026!']));
check('mật khẩu tự đặt được giữ đúng', ok($r) && ($r['data']['password'] ?? '') === 'TuDat-2026!' && ($r['data']['generated'] ?? null) === false && ok(call('POST', ['action' => 'login', 'username' => 'aus_gv3', 'password' => 'TuDat-2026!'])));
$id3 = $r['data']['userId'] ?? '';
$logs = $pdo->query("SELECT CONCAT_WS('|', Action, TargetID, `Data`) FROM audit_log WHERE Actor = 'AUS_A1'")->fetchAll(PDO::FETCH_COLUMN);
$joined = implode("\n", $logs);
check('audit_log có ADMIN_USER_CREATE', substr_count($joined, 'ADMIN_USER_CREATE') === 2, $logs);
check('audit_log KHÔNG chứa mật khẩu', !str_contains($joined, $pw1) && !str_contains($joined, 'TuDat-2026!') && !str_contains($joined, $ADMIN_PW));

echo "== Sửa ==\n";
$r = call('POST', ['action' => 'adminUpdateUser', 'token' => $adm, 'confirmPassword' => $ADMIN_PW, 'userId' => $newId, 'fullName' => 'Nguyễn Văn Bê', 'email' => '', 'role' => 'LECTURER']);
$row = $pdo->query("SELECT FullName, Email FROM users WHERE UserID = " . $pdo->quote($newId))->fetch();
check('sửa họ tên, xoá email', ok($r) && $row['FullName'] === 'Nguyễn Văn Bê' && $row['Email'] === null, $r['message'] ?? $row);
check('ADMIN không tự hạ quyền mình', err(call('POST', ['action' => 'adminUpdateUser', 'token' => $adm, 'confirmPassword' => $ADMIN_PW, 'userId' => 'AUS_A1', 'fullName' => 'Demo', 'role' => 'LECTURER']), 'chính mình'));
check('sửa mình (giữ vai trò) vẫn được', ok(call('POST', ['action' => 'adminUpdateUser', 'token' => $adm, 'confirmPassword' => $ADMIN_PW, 'userId' => 'AUS_A1', 'fullName' => 'Demo Quản Trị'])));
check('không có tài khoản → lỗi', err(call('POST', ['action' => 'adminUpdateUser', 'token' => $adm, 'confirmPassword' => $ADMIN_PW, 'userId' => 'KHONG_CO', 'fullName' => 'X Y']), 'Không tìm thấy'));

echo "== Đặt lại mật khẩu ==\n";
$t3 = $tok($id3);
$r = call('POST', ['action' => 'adminResetUserPassword', 'token' => $adm, 'confirmPassword' => $ADMIN_PW, 'userId' => $id3]);
$pw3 = $r['data']['password'] ?? '';
check('đặt lại → mật khẩu mới 12 ký tự', ok($r) && strlen($pw3) === 12 && ($r['data']['username'] ?? '') === 'aus_gv3');
check('phiên cũ của người đó bị huỷ', $tokCount($id3) === 0);
check('mật khẩu cũ hết dùng, mới dùng được', err(call('POST', ['action' => 'login', 'username' => 'aus_gv3', 'password' => 'TuDat-2026!'])) && ok(call('POST', ['action' => 'login', 'username' => 'aus_gv3', 'password' => $pw3])));
check('không tự đặt lại mật khẩu mình', err(call('POST', ['action' => 'adminResetUserPassword', 'token' => $adm, 'confirmPassword' => $ADMIN_PW, 'userId' => 'AUS_A1']), 'chính mình'));

echo "== Khoá / mở khoá ==\n";
$tok($newId);
$r = call('POST', ['action' => 'adminSetUserStatus', 'token' => $adm, 'confirmPassword' => $ADMIN_PW, 'userId' => $newId, 'status' => 'INACTIVE']);
check('khoá được, phiên bị huỷ', ok($r) && $tokCount($newId) === 0, $r['message'] ?? '');
check('tài khoản khoá không đăng nhập được', err(call('POST', ['action' => 'login', 'username' => 'aus_gv2', 'password' => $pw1])));
check('mở khoá → đăng nhập lại được', ok(call('POST', ['action' => 'adminSetUserStatus', 'token' => $adm, 'confirmPassword' => $ADMIN_PW, 'userId' => $newId, 'status' => 'ACTIVE'])) && ok(call('POST', ['action' => 'login', 'username' => 'aus_gv2', 'password' => $pw1])));
check('không tự khoá mình', err(call('POST', ['action' => 'adminSetUserStatus', 'token' => $adm, 'confirmPassword' => $ADMIN_PW, 'userId' => 'AUS_A1', 'status' => 'INACTIVE']), 'chính mình'));

echo "== Hai ADMIN ==\n";
// Người thao tác luôn là một ADMIN đang hoạt động và không tự khoá/hạ mình được, nên chốt
// "ADMIN cuối cùng" trong transaction là lớp phòng hờ khi hai người thao tác cùng lúc.
check('nâng aus_gv3 thành ADMIN (phiên cũ bị huỷ)', ok(call('POST', ['action' => 'adminUpdateUser', 'token' => $adm, 'confirmPassword' => $ADMIN_PW, 'userId' => $id3, 'fullName' => 'GV ba', 'role' => 'ADMIN'])) && $tokCount($id3) === 0);
$adm3 = $tok($id3);
check('ADMIN thứ hai xem được danh sách', ok(call('GET', ['action' => 'adminListUsers', 'token' => $adm3])));
check('ADMIN thứ hai khoá aus_admin được', ok(call('POST', ['action' => 'adminSetUserStatus', 'token' => $adm3, 'confirmPassword' => $pw3, 'userId' => 'AUS_A1', 'status' => 'INACTIVE'])));
check('token của ADMIN bị khoá mất hiệu lực ngay', err(call('GET', ['action' => 'adminListUsers', 'token' => $adm]), 'hết hạn'));
check('còn đúng 1 ADMIN hoạt động', admin_users_active_admins($pdo) === 1);
check('mở khoá lại aus_admin', ok(call('POST', ['action' => 'adminSetUserStatus', 'token' => $adm3, 'confirmPassword' => $pw3, 'userId' => 'AUS_A1', 'status' => 'ACTIVE'])));
$adm = $tok('AUS_A1');

echo "== Chặn dò mật khẩu xác nhận ==\n";
$pdo->exec("DELETE FROM rate_limits WHERE Bucket = 'admin_confirm_user'");
for ($i = 0; $i < 5; $i++) call('POST', ['action' => 'adminSetUserStatus', 'token' => $adm, 'confirmPassword' => 'sai' . $i, 'userId' => $newId, 'status' => 'INACTIVE']);
check('sau 5 lần sai → bị chặn kể cả khi nhập đúng', err(call('POST', ['action' => 'adminSetUserStatus', 'token' => $adm, 'confirmPassword' => $ADMIN_PW, 'userId' => $newId, 'status' => 'INACTIVE']), 'quá nhiều'));

$cleanup($pdo);
echo "\nKết quả: $pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
