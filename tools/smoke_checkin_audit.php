<?php
declare(strict_types=1);

/**
 * tools/smoke_checkin_audit.php — Kiểm thử adminCheckinAudit (docs/04-API-PHP.md mục 43):
 * phạm vi lớp / cả môn / một buổi, quyền giảng viên (D.9, L8), thiết bị dùng chung,
 * sinh viên vắng không có bản ghi, và việc API KHÔNG ghi gì vào CSDL. CLI-ONLY, CHỈ CSDL THỬ.
 *
 *   php tools/smoke_checkin_audit.php --config=../private/config.test.php
 *
 * Gieo dữ liệu demo tiền tố AUD_ (MSSV 9950000x), dọn sạch trước và sau.
 */

if (php_sapi_name() !== 'cli') { http_response_code(403); exit('Chỉ chạy được từ CLI.'); }

$root = dirname(__DIR__);
$configPath = null;
foreach (array_slice($argv, 1) as $arg) if (str_starts_with($arg, '--config=')) $configPath = realpath(substr($arg, 9)) ?: null;
if ($configPath === null) { fwrite(STDERR, "Bắt buộc --config=<file cấu hình CSDL THỬ>.\n"); exit(2); }

define('API_INPROCESS', true);
putenv('DIEMDANH_CONFIG=' . $configPath);
$_SERVER['REMOTE_ADDR'] = '127.0.0.9';
date_default_timezone_set('Asia/Ho_Chi_Minh');
ini_set('error_log', sys_get_temp_dir() . '/diemdanhsv-smoke-audit.log');
foreach (['response', 'config', 'db', 'audit', 'ratelimit', 'mailer', 'auth', 'gradeauth', 'roles', 'attendance', 'queries', 'admin', 'grading', 'checkin_audit', 'actions'] as $lib) {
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
$cleanup = static function (PDO $pdo): void {
    $pdo->exec("DELETE a FROM attendance a JOIN sessions s ON s.SessionID = a.SessionID WHERE s.ClassID LIKE 'AUD\\_%'");
    $pdo->exec("DELETE k FROM attendance_keys k JOIN sessions s ON s.SessionID = k.SessionID WHERE s.ClassID LIKE 'AUD\\_%'");
    foreach (['sessions', 'enrollments'] as $t) $pdo->exec("DELETE FROM $t WHERE ClassID LIKE 'AUD\\_%'");
    $pdo->exec("DELETE FROM auth_tokens WHERE SubjectID LIKE 'AUD\\_%'");
    $pdo->exec("DELETE FROM students WHERE StudentID LIKE 'AUD\\_%'");
    $pdo->exec("DELETE FROM classes WHERE ClassID LIKE 'AUD\\_%'");
    $pdo->exec("DELETE FROM courses WHERE CourseID LIKE 'AUD\\_%'");
    $pdo->exec("DELETE FROM users WHERE UserID LIKE 'AUD\\_%'");
};
$cleanup($pdo);
$ins = static function (string $t, array $r) use ($pdo): void { $c = implode(',', array_map(fn ($k) => "`$k`", array_keys($r))); $p = ':' . implode(',:', array_keys($r)); $pdo->prepare("INSERT INTO `$t` ($c) VALUES ($p)")->execute($r); };

$ins('users', ['UserID' => 'AUD_U1', 'Username' => 'aud_gv', 'FullName' => 'GV Đối Chiếu', 'PasswordHash' => 'x', 'Role' => 'LECTURER', 'Status' => 'ACTIVE']);
$ins('users', ['UserID' => 'AUD_U2', 'Username' => 'aud_gv2', 'FullName' => 'GV Khác', 'PasswordHash' => 'x', 'Role' => 'LECTURER', 'Status' => 'ACTIVE']);
$ins('courses', ['CourseID' => 'AUD_CO', 'CourseCode' => 'AUD101', 'CourseName' => 'Môn đối chiếu thử']);
$ins('classes', ['ClassID' => 'AUD_C1', 'CourseID' => 'AUD_CO', 'LecturerID' => 'AUD_U1', 'ClassCode' => 'AUD-N12']);
$ins('classes', ['ClassID' => 'AUD_C2', 'CourseID' => 'AUD_CO', 'LecturerID' => 'AUD_U1,AUD_U2', 'ClassCode' => 'AUD-N13']);
foreach ([1, 2, 3, 4] as $n) {
    $ins('students', ['StudentID' => "AUD_S$n", 'MSSV' => "9950000$n", 'FullName' => "Sinh Viên Đối Chiếu $n"]);
    $ins('enrollments', ['EnrollmentID' => "AUD_E$n", 'StudentID' => "AUD_S$n", 'ClassID' => $n <= 3 ? 'AUD_C1' : 'AUD_C2']);
}
$ins('sessions', ['SessionID' => 'AUD_SS1', 'ClassID' => 'AUD_C1', 'SessionNo' => 1, 'Date' => '2026-11-24', 'StartTime' => '07:30', 'EndTime' => '11:00']);
$ins('sessions', ['SessionID' => 'AUD_SS2', 'ClassID' => 'AUD_C1', 'SessionNo' => 2, 'Date' => '2026-12-01', 'StartTime' => '07:30', 'EndTime' => '11:00']);
$ins('sessions', ['SessionID' => 'AUD_SS9', 'ClassID' => 'AUD_C2', 'SessionNo' => 1, 'Date' => '2026-11-25', 'StartTime' => '13:00', 'EndTime' => '16:30']);
$ins('attendance_keys', ['KeyID' => 'AUD_K1', 'SessionID' => 'AUD_SS1', 'Code' => 'AUD1', 'StartTime' => '2026-11-24 07:25:00', 'LateAfter' => '2026-11-24 07:40:00', 'EndTime' => '2026-11-24 08:00:00', 'Status' => 'CLOSED']);
// SV1 đúng giờ; SV2 trễ, dùng CHUNG thiết bị với SV1; SV3 không có bản ghi (vắng).
$ins('attendance', ['AttendanceID' => 'AUD_A1', 'StudentID' => 'AUD_S1', 'SessionID' => 'AUD_SS1', 'Status' => 'PRESENT', 'CheckInTime' => '2026-11-24 07:28:10', 'GpsFlag' => 'VALID', 'DistanceM' => 12, 'DeviceHash' => 'devAAAAAAAAAAAA', 'IP' => '10.0.0.5']);
$ins('attendance', ['AttendanceID' => 'AUD_A2', 'StudentID' => 'AUD_S2', 'SessionID' => 'AUD_SS1', 'Status' => 'LATE', 'CheckInTime' => '2026-11-24 07:52:40', 'GpsFlag' => 'OUT_OF_RANGE', 'DistanceM' => 850, 'DeviceHash' => 'devAAAAAAAAAAAA', 'Note' => 'Gửi lại lúc 07:53, thiết bị khác lần đầu']);
$ins('attendance', ['AttendanceID' => 'AUD_A9', 'StudentID' => 'AUD_S4', 'SessionID' => 'AUD_SS9', 'Status' => 'PRESENT', 'CheckInTime' => '2026-11-25 13:05:00', 'GpsFlag' => 'NO_GPS', 'DeviceHash' => 'devBBBB']);

$tok = static function (string $kind, string $sub) use ($pdo): string { $t = bin2hex(random_bytes(32)); $pdo->prepare("INSERT INTO auth_tokens (Token, Kind, SubjectID, ExpiresAt) VALUES (?, ?, ?, NOW() + INTERVAL 1 HOUR)")->execute([$t, $kind, $sub]); return $t; };
$gv = $tok('LECTURER', 'AUD_U1'); $gv2 = $tok('LECTURER', 'AUD_U2');
$before = (int) $pdo->query("SELECT COUNT(*) FROM attendance a JOIN sessions s ON s.SessionID = a.SessionID WHERE s.ClassID LIKE 'AUD\\_%'")->fetchColumn();
echo "Đã gieo dữ liệu demo AUD_ (MSSV 9950000x).\n";

echo "== Quyền ==\n";
check('không token → lỗi', err(call('GET', ['action' => 'adminCheckinAudit', 'classId' => 'AUD_C1'])));
check('POST sai phương thức → lỗi', err(call('POST', ['action' => 'adminCheckinAudit', 'token' => $gv, 'classId' => 'AUD_C1']), 'phải gọi bằng GET'));
check('thiếu phạm vi → lỗi rõ', err(call('GET', ['action' => 'adminCheckinAudit', 'token' => $gv]), 'chọn môn'));
check('GV khác không xem lớp N12', err(call('GET', ['action' => 'adminCheckinAudit', 'token' => $gv2, 'classId' => 'AUD_C1']), 'không có quyền'));
check('GV khác không lấy buổi N12 qua lớp N13', err(call('GET', ['action' => 'adminCheckinAudit', 'token' => $gv2, 'classId' => 'AUD_C2', 'sessionId' => 'AUD_SS1']), 'không có quyền'));
$r = call('GET', ['action' => 'adminCheckinAudit', 'token' => $gv2, 'courseId' => 'AUD_CO']);
check('GV khác xem cả môn → chỉ thấy lớp mình (N13)', ok($r) && array_column($r['data']['classes'], 'classCode') === ['AUD-N13'], $r);

echo "== Một lớp ==\n";
$r = call('GET', ['action' => 'adminCheckinAudit', 'token' => $gv, 'classId' => 'AUD_C1']);
$d = $r['data'] ?? [];
check('trả 2 buổi, 6 dòng (3 SV × 2 buổi)', ok($r) && count($d['sessions']) === 2 && count($d['rows']) === 6, $r['message'] ?? count($d['rows'] ?? []));
$row = static function (array $d, string $ss, string $mssv): array { foreach ($d['rows'] as $x) if ($x['sessionId'] === $ss && $x['mssv'] === $mssv) return $x; return []; };
$a1 = $row($d, 'AUD_SS1', '99500001'); $a2 = $row($d, 'AUD_SS1', '99500002'); $a3 = $row($d, 'AUD_SS1', '99500003');
check('giờ check-in dạng ISO', ($a1['checkInTime'] ?? '') === '2026-11-24T07:28:10', $a1);
check('thiết bị dùng chung được nêu tên', ($a1['sharedWith'] ?? null) === ['99500002'] && ($a2['sharedWith'] ?? null) === ['99500001'], [$a1['sharedWith'] ?? null, $a2['sharedWith'] ?? null]);
check('không lộ nguyên DeviceHash (chỉ 8 ký tự)', ($a1['device'] ?? '') === 'devAAAAA');
check('SV không có bản ghi → status rỗng, vẫn có dòng', ($a3['status'] ?? 'x') === '' && ($a3['checkInTime'] ?? 'x') === '' && $a3['enrolled'] === true, $a3);
check('mốc mở mã kèm theo buổi', ($d['sessions'][0]['keys'][0]['lateAfter'] ?? '') === '2026-11-24T07:40:00', $d['sessions'][0] ?? null);
check('GPS + ghi chú gửi lại có trong dòng', ($a2['gpsFlag'] ?? '') === 'OUT_OF_RANGE' && (float) $a2['distanceM'] === 850.0 && str_contains($a2['note'] ?? '', 'thiết bị khác'), $a2);

echo "== Một buổi / cả môn ==\n";
$r = call('GET', ['action' => 'adminCheckinAudit', 'token' => $gv, 'classId' => 'AUD_C1', 'sessionId' => 'AUD_SS2']);
check('một buổi → 1 buổi, 3 dòng', ok($r) && count($r['data']['sessions']) === 1 && count($r['data']['rows']) === 3, $r);
$r = call('GET', ['action' => 'adminCheckinAudit', 'token' => $gv, 'courseId' => 'AUD_CO']);
check('cả môn → 2 lớp, 3 buổi, 7 dòng', ok($r) && count($r['data']['classes']) === 2 && count($r['data']['sessions']) === 3 && count($r['data']['rows']) === 7, $r['message'] ?? null);

echo "== SV đã rút khỏi lớp vẫn hiện lượt điểm danh ==\n";
$pdo->exec("UPDATE enrollments SET Status = 'INACTIVE' WHERE EnrollmentID = 'AUD_E2'");
$r = call('GET', ['action' => 'adminCheckinAudit', 'token' => $gv, 'classId' => 'AUD_C1', 'sessionId' => 'AUD_SS1']);
$a2 = $row($r['data'], 'AUD_SS1', '99500002');
check('vẫn có dòng, enrolled=false', ($a2['enrolled'] ?? null) === false && ($a2['status'] ?? '') === 'LATE', $a2);

$after = (int) $pdo->query("SELECT COUNT(*) FROM attendance a JOIN sessions s ON s.SessionID = a.SessionID WHERE s.ClassID LIKE 'AUD\\_%'")->fetchColumn();
check('API chỉ đọc — không thêm bản ghi điểm danh', $before === $after, [$before, $after]);

// Xuất dữ liệu mẫu cho kiểm thử phía trình duyệt (tools/test_checkin_audit.js)
$r = call('GET', ['action' => 'adminCheckinAudit', 'token' => $gv, 'courseId' => 'AUD_CO']);
file_put_contents(sys_get_temp_dir() . '/audit-sample.json', json_encode($r['data'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

$cleanup($pdo);
echo "\nKết quả: $pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
