<?php
declare(strict_types=1);

/**
 * tools/smoke_clo.php — Kiểm thử nhập/xuất điểm theo CLO + nhóm SV (docs/04-API-PHP.md mục 44).
 * CLI-ONLY, CHỈ CSDL THỬ (đã chạy migration 011).
 *
 *   php tools/smoke_clo.php --config=../private/config.test.php
 *
 * Gieo dữ liệu demo tiền tố CLT_ (MSSV 9960000x), dọn sạch trước và sau.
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
ini_set('error_log', sys_get_temp_dir() . '/diemdanhsv-smoke-clo.log');
foreach (['response', 'config', 'db', 'audit', 'ratelimit', 'mailer', 'auth', 'gradeauth', 'roles', 'attendance', 'queries', 'admin', 'grading', 'checkin_audit', 'clo', 'archive', 'actions'] as $lib) {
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
function near($a, $b): bool { return $a !== null && abs((float) $a - (float) $b) < 0.006; }

$pdo = db();
$cleanup = static function (PDO $pdo): void {
    foreach (['kt_attempts', 'kt_exam_items'] as $t) $pdo->exec("DELETE FROM $t WHERE ExamID LIKE 'CLT\\_%'");
    $pdo->exec("DELETE FROM kt_exams WHERE ExamID LIKE 'CLT\\_%'");
    $pdo->exec("DELETE FROM kt_questions WHERE QuestionID LIKE 'CLT\\_%'");
    $pdo->exec("DELETE FROM kt_clos WHERE CloID LIKE 'CLT\\_%'");
    $pdo->exec("DELETE FROM grade_clo_scores WHERE ClassID LIKE 'CLT\\_%'");
    $pdo->exec("DELETE x FROM grade_column_clos x JOIN grade_columns c ON c.GradeColumnID = x.GradeColumnID WHERE c.ClassID LIKE 'CLT\\_%'");
    $pdo->exec("DELETE FROM grades WHERE ClassID LIKE 'CLT\\_%'");
    $pdo->exec("DELETE FROM grade_columns WHERE ClassID LIKE 'CLT\\_%'");
    $pdo->exec("DELETE FROM student_group_members WHERE ClassID LIKE 'CLT\\_%'");
    $pdo->exec("DELETE FROM student_groups WHERE ClassID LIKE 'CLT\\_%'");
    $pdo->exec("DELETE FROM course_clos WHERE CourseID LIKE 'CLT\\_%'");
    $pdo->exec("DELETE FROM clo_settings WHERE CourseID LIKE 'CLT\\_%'");
    foreach (['sessions', 'enrollments'] as $t) $pdo->exec("DELETE FROM $t WHERE ClassID LIKE 'CLT\\_%'");
    $pdo->exec("DELETE FROM auth_tokens WHERE SubjectID LIKE 'CLT\\_%'");
    $pdo->exec("DELETE FROM students WHERE StudentID LIKE 'CLT\\_%'");
    $pdo->exec("DELETE FROM classes WHERE ClassID LIKE 'CLT\\_%'");
    $pdo->exec("DELETE FROM courses WHERE CourseID LIKE 'CLT\\_%'");
    $pdo->exec("DELETE FROM users WHERE UserID LIKE 'CLT\\_%'");
};
$cleanup($pdo);
$ins = static function (string $t, array $r) use ($pdo): void { $c = implode(',', array_map(fn ($k) => "`$k`", array_keys($r))); $p = ':' . implode(',:', array_keys($r)); $pdo->prepare("INSERT INTO `$t` ($c) VALUES ($p)")->execute($r); };
$ins('users', ['UserID' => 'CLT_U1', 'Username' => 'clt_gv', 'FullName' => 'GV CLO', 'PasswordHash' => 'x', 'Role' => 'LECTURER', 'Status' => 'ACTIVE']);
$ins('users', ['UserID' => 'CLT_U2', 'Username' => 'clt_gv2', 'FullName' => 'GV Ngoài', 'PasswordHash' => 'x', 'Role' => 'LECTURER', 'Status' => 'ACTIVE']);
$ins('courses', ['CourseID' => 'CLT_CO', 'CourseCode' => 'CLT101', 'CourseName' => 'Môn CLO thử', 'Credits' => 3]);
$ins('classes', ['ClassID' => 'CLT_C1', 'CourseID' => 'CLT_CO', 'LecturerID' => 'CLT_U1', 'ClassCode' => 'CLT-N1']);
$ins('classes', ['ClassID' => 'CLT_C2', 'CourseID' => 'CLT_CO', 'LecturerID' => 'CLT_U1', 'ClassCode' => 'CLT-N2']);
foreach ([1, 2, 3, 4] as $n) {
    $ins('students', ['StudentID' => "CLT_S$n", 'MSSV' => "9960000$n", 'FullName' => "SV CLO $n"]);
    $ins('enrollments', ['EnrollmentID' => "CLT_E$n", 'StudentID' => "CLT_S$n", 'ClassID' => $n <= 3 ? 'CLT_C1' : 'CLT_C2']);
}
$tok = static function (string $sub) use ($pdo): string { $t = bin2hex(random_bytes(32)); $pdo->prepare("INSERT INTO auth_tokens (Token, Kind, SubjectID, ExpiresAt) VALUES (?, 'LECTURER', ?, NOW() + INTERVAL 1 HOUR)")->execute([$t, $sub]); return $t; };
$gv = $tok('CLT_U1'); $gv2 = $tok('CLT_U2');
echo "Đã gieo dữ liệu demo CLT_.\n";

echo "== CLO của môn ==\n";
check('GV không dạy môn → không sửa CLO', err(call('POST', ['action' => 'cloSaveClo', 'token' => $gv2, 'courseId' => 'CLT_CO', 'code' => 'CLO1']), 'không có quyền'));
$c1 = call('POST', ['action' => 'cloSaveClo', 'token' => $gv, 'courseId' => 'CLT_CO', 'code' => 'clo 1', 'description' => 'Nhận biết khoáng vật', 'ploCode' => 'PLO2']);
$c2 = call('POST', ['action' => 'cloSaveClo', 'token' => $gv, 'courseId' => 'CLT_CO', 'code' => 'CLO2', 'description' => 'Mô tả đá']);
check('tạo CLO1, CLO2 (mã chuẩn hoá hoa, bỏ khoảng trắng)', ok($c1) && ok($c2) && $c2['data']['clos'][0]['code'] === 'CLO1', $c1);
$clo1 = $c1['data']['cloId']; $clo2 = $c2['data']['cloId'];
check('trùng mã CLO → lỗi', err(call('POST', ['action' => 'cloSaveClo', 'token' => $gv, 'courseId' => 'CLT_CO', 'code' => 'CLO2']), 'đã có'));
$r = call('POST', ['action' => 'cloSaveSettings', 'token' => $gv, 'courseId' => 'CLT_CO', 'passPct' => '50', 'targetPct' => 60]);
check('đặt ngưỡng 50% / chỉ tiêu 60%', ok($r) && $r['data']['targetPct'] == 60.0, $r);
check('ngưỡng > 100 → lỗi', err(call('POST', ['action' => 'cloSaveSettings', 'token' => $gv, 'courseId' => 'CLT_CO', 'passPct' => 120]), 'ngoài khoảng'));

echo "== Cấu trúc điểm ==\n";
check('MAP tổng ≠ 100 → lỗi', err(call('POST', ['action' => 'cloSaveColumn', 'token' => $gv, 'classId' => 'CLT_C1', 'name' => 'Giữa kỳ', 'weight' => 30, 'cloMode' => 'MAP', 'shares' => [['cloId' => $clo1, 'share' => 60]]]), 'phải là 100'));
check('DIRECT tổng ≠ 10 → lỗi', err(call('POST', ['action' => 'cloSaveColumn', 'token' => $gv, 'classId' => 'CLT_C1', 'name' => 'Cuối kỳ', 'weight' => 50, 'cloMode' => 'DIRECT', 'shares' => [['cloId' => $clo1, 'share' => 4]]]), 'phải là 10'));
$gk = call('POST', ['action' => 'cloSaveColumn', 'token' => $gv, 'classId' => 'CLT_C1', 'name' => 'Giữa kỳ', 'weight' => 30, 'cloMode' => 'MAP', 'shares' => [['cloId' => $clo1, 'share' => 100]]]);
$ck = call('POST', ['action' => 'cloSaveColumn', 'token' => $gv, 'classId' => 'CLT_C1', 'name' => 'Cuối kỳ', 'weight' => 50, 'cloMode' => 'DIRECT', 'shares' => [['cloId' => $clo1, 'share' => 4], ['cloId' => $clo2, 'share' => 6]]]);
$nh = call('POST', ['action' => 'cloSaveColumn', 'token' => $gv, 'classId' => 'CLT_C1', 'name' => 'Bài nhóm', 'weight' => 20, 'cloMode' => 'MAP', 'shares' => [['cloId' => $clo2, 'share' => 100]]]);
check('tạo 3 cột: Giữa kỳ (MAP CLO1), Cuối kỳ (DIRECT 4+6), Bài nhóm (MAP CLO2)', ok($gk) && ok($ck) && ok($nh) && count($nh['data']['columns']) === 3, [$gk['message'] ?? '', $ck['message'] ?? '']);
$colGK = $gk['data']['columnId']; $colCK = $ck['data']['columnId']; $colNH = $nh['data']['columnId'];
check('GV ngoài không sửa cột lớp', err(call('POST', ['action' => 'cloSaveColumn', 'token' => $gv2, 'classId' => 'CLT_C1', 'name' => 'X', 'weight' => 1, 'cloMode' => 'NONE']), 'không có quyền'));

echo "== Nhóm SV ==\n";
check('MSSV ngoài lớp → lỗi', err(call('POST', ['action' => 'cloSaveGroups', 'token' => $gv, 'classId' => 'CLT_C1', 'assignments' => [['mssv' => '99600004', 'group' => 'Nhóm 1']]]), 'không có trong lớp'));
$r = call('POST', ['action' => 'cloSaveGroups', 'token' => $gv, 'classId' => 'CLT_C1', 'assignments' => [['mssv' => '99600001', 'group' => 'Nhóm 1'], ['mssv' => '99600002', 'group' => 'Nhóm 1'], ['mssv' => '99600003', 'group' => 'Nhóm 2']]]);
check('chia 2 nhóm, 3 SV', ok($r) && $r['data']['groups'] === 2 && $r['data']['members'] === 3, $r);
$r = call('POST', ['action' => 'cloSaveGroups', 'token' => $gv, 'classId' => 'CLT_C1', 'assignments' => [['mssv' => '99600001', 'group' => 'Nhóm 1'], ['mssv' => '99600002', 'group' => 'Nhóm 1'], ['mssv' => '99600003', 'group' => '']]]);
check('bỏ SV3 khỏi nhóm → Nhóm 2 trống tự xoá', ok($r) && count($r['data']['groupList']) === 1 && $r['data']['roster'][2]['group'] === '', $r['data']['groupList'] ?? $r);

echo "== Nhập điểm ==\n";
check('điểm > 10 → lỗi, không lưu gì', err(call('POST', ['action' => 'cloSaveScores', 'token' => $gv, 'classId' => 'CLT_C1', 'columnId' => $colGK, 'rows' => [['mssv' => '99600001', 'score' => 8], ['mssv' => '99600002', 'score' => 11]]]), 'Chưa lưu gì'));
$r = call('POST', ['action' => 'cloSaveScores', 'token' => $gv, 'classId' => 'CLT_C1', 'columnId' => $colGK, 'rows' => [['mssv' => '99600001', 'score' => '8,5'], ['mssv' => '99600002', 'score' => 4], ['mssv' => '99600003', 'score' => 7]]]);
check('lưu Giữa kỳ (nhận dấu phẩy thập phân)', ok($r) && $r['data']['saved'] === 3, $r);
check('phần CLO vượt tối đa → lỗi', err(call('POST', ['action' => 'cloSaveScores', 'token' => $gv, 'classId' => 'CLT_C1', 'columnId' => $colCK, 'rows' => [['mssv' => '99600001', 'parts' => [$clo1 => 5]]]]), 'tối đa 4'));
$r = call('POST', ['action' => 'cloSaveScores', 'token' => $gv, 'classId' => 'CLT_C1', 'columnId' => $colCK, 'rows' => [
    ['mssv' => '99600001', 'parts' => [$clo1 => 3, $clo2 => 5]], ['mssv' => '99600002', 'parts' => [$clo1 => 1, $clo2 => 2]], ['mssv' => '99600003', 'parts' => [$clo1 => 2, $clo2 => null]]]]);
check('lưu Cuối kỳ theo phần CLO', ok($r), $r);
$r = call('GET', ['action' => 'cloScores', 'token' => $gv, 'classId' => 'CLT_C1', 'columnId' => $colCK]);
check('điểm cột DIRECT = tổng phần (8; 3; 2)', ok($r) && near($r['data']['rows'][0]['score'], 8) && near($r['data']['rows'][1]['score'], 3) && near($r['data']['rows'][2]['score'], 2), $r['data']['rows'] ?? $r);
// Điểm nhóm: Nhóm 1 = 9 cho SV1, SV2; SV3 cá nhân 6
call('POST', ['action' => 'cloSaveScores', 'token' => $gv, 'classId' => 'CLT_C1', 'columnId' => $colNH, 'rows' => [['mssv' => '99600001', 'score' => 9], ['mssv' => '99600002', 'score' => 9], ['mssv' => '99600003', 'score' => 6]]]);

echo "== Báo cáo ==\n";
$r = call('GET', ['action' => 'cloReport', 'token' => $gv, 'classId' => 'CLT_C1']);
$d = $r['data'] ?? [];
$row = static fn (string $m) => array_values(array_filter($d['classes'][0]['rows'], static fn ($x) => $x['mssv'] === $m))[0] ?? [];
$s1 = $row('99600001'); $s2 = $row('99600002'); $s3 = $row('99600003');
// SV1: tổng = 8.5*.3 + 8*.5 + 9*.2 = 2.55+4+1.8 = 8.35 → 8.4 → A
check('SV1 tổng 8,35 → làm tròn 8,4 → A (3,5)', near($s1['total'] ?? null, 8.35) && near($s1['rounded'], 8.4) && $s1['letter'] === 'A' && $s1['gpa4'] == 3.5, $s1);
// CLO1 SV1: GK 30%×8.5 ; CK phần 3/4 → 7.5, trọng 50×0.4=20 → (30*8.5+20*7.5)/50 = (255+150)/50 = 8.1
check('SV1 CLO1 = (30×8,5 + 20×7,5)/50 = 8,1', near($s1['clo'][$clo1] ?? null, 8.1), $s1['clo'] ?? null);
// CLO2 SV1: CK phần 5/6 → 8.333, trọng 30; Nhóm 9 trọng 20 → (30*8.3333+20*9)/50 = (250+180)/50 = 8.6
check('SV1 CLO2 = (30×8,33 + 20×9)/50 = 8,6', near($s1['clo'][$clo2] ?? null, 8.6), $s1['clo'] ?? null);
// SV2: CLO1 = (30*4 + 20*2.5)/50 = (120+50)/50 = 3.4 → không đạt ; CLO2 = (30*3.333+20*9)/50 = (100+180)/50=5.6 đạt
check('SV2 CLO1 = 3,4 (không đạt), CLO2 = 5,6 (đạt)', near($s2['clo'][$clo1] ?? null, 3.4) && near($s2['clo'][$clo2] ?? null, 5.6), $s2['clo'] ?? null);
// SV3: CLO2 phần CK chưa chấm → chỉ từ Bài nhóm 6
check('SV3 phần CLO2 chưa chấm → CLO2 chỉ tính Bài nhóm = 6', near($s3['clo'][$clo2] ?? null, 6), $s3['clo'] ?? null);
$st = array_column($d['cloStats'], null, 'code');
// CLO1: SV1 8.1 đạt, SV2 3.4 không, SV3 (30*7+20*5)/50 = 6.2 đạt → 2/3 = 66.7% ≥ 60 đạt
check('Lớp CLO1: 2/3 SV đạt = 66,7% ≥ chỉ tiêu 60% → đạt', $st['CLO1']['passed'] === 2 && near($st['CLO1']['passRate'], 66.7) && $st['CLO1']['met'] === true, $st['CLO1'] ?? null);
check('Độ phủ CLO1 = 30 + 50×0,4 = 50%; CLO2 = 30 + 20 = 50%', near($st['CLO1']['coverage'], 50) && near($st['CLO2']['coverage'], 50), $st);
check('nhóm hiện trong báo cáo', ($s1['group'] ?? '') === 'Nhóm 1');

echo "== Chép cấu trúc + báo cáo cả môn ==\n";
$r = call('POST', ['action' => 'cloCopyStructure', 'token' => $gv, 'fromClassId' => 'CLT_C1', 'toClassId' => 'CLT_C2']);
check('chép 3 cột sang lớp N2', ok($r) && $r['data']['copied'] === 3, $r);
$r = call('GET', ['action' => 'cloClassSetup', 'token' => $gv, 'classId' => 'CLT_C2']);
check('lớp N2 có cột Cuối kỳ DIRECT 4+6', ok($r) && $r['data']['columns'][1]['cloMode'] === 'DIRECT' && count($r['data']['columns'][1]['shares']) === 2, $r['data']['columns'] ?? $r);
$r = call('GET', ['action' => 'cloReport', 'token' => $gv, 'courseId' => 'CLT_CO']);
check('báo cáo cả môn: 2 lớp, CLO1 gộp 3 SV được đánh giá', ok($r) && count($r['data']['classes']) === 2 && $r['data']['cloStats'][0]['assessed'] === 3, $r['data']['cloStats'] ?? $r);
check('GV ngoài xem cả môn → bị chặn', err(call('GET', ['action' => 'cloReport', 'token' => $gv2, 'courseId' => 'CLT_CO']), 'không có quyền'));

file_put_contents(sys_get_temp_dir() . '/clo-report-sample.json', json_encode(call('GET', ['action' => 'cloReport', 'token' => $gv, 'courseId' => 'CLT_CO'])['data'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

echo "== Đổi cấu trúc DIRECT ==\n";
$r = call('POST', ['action' => 'cloSaveColumn', 'token' => $gv, 'classId' => 'CLT_C1', 'columnId' => $colCK, 'name' => 'Cuối kỳ', 'weight' => 50, 'cloMode' => 'DIRECT', 'shares' => [['cloId' => $clo1, 'share' => 10]]]);
$r2 = call('GET', ['action' => 'cloScores', 'token' => $gv, 'classId' => 'CLT_C1', 'columnId' => $colCK]);
check('bỏ phần CLO2 → điểm cột tính lại từ phần còn lại (SV1: 3)', ok($r) && near($r2['data']['rows'][0]['score'], 3), $r2['data']['rows'][0] ?? $r);
echo "== Lấy từ Kiểm tra online (kiemtra) ==\n";
$ins('kt_clos', ['CloID' => 'CLT_K1', 'CourseID' => 'CLT_CO', 'Code' => 'CLO1', 'Description' => 'kt clo1']);
$ins('kt_clos', ['CloID' => 'CLT_K2', 'CourseID' => 'CLT_CO', 'Code' => 'CLO2', 'Description' => 'kt clo2']);
$ins('kt_clos', ['CloID' => 'CLT_K3', 'CourseID' => 'CLT_CO', 'Code' => 'CLO3', 'Description' => 'Vận dụng (chỉ có ở kiemtra)', 'SortOrder' => 3]);
foreach ([1 => 'CLT_K1', 2 => 'CLT_K1', 3 => 'CLT_K2', 4 => 'CLT_K2'] as $i => $k) {
    $ins('kt_questions', ['QuestionID' => "CLT_Q$i", 'CourseID' => 'CLT_CO', 'Stem' => "Câu $i", 'AnswerJSON' => '["A"]', 'CloID' => $k]);
}
$ins('kt_exams', ['ExamID' => 'CLT_X1', 'ClassID' => 'CLT_C1', 'Title' => 'Giữa kỳ online', 'Code' => 'CLTX01', 'Status' => 'CLOSED', 'SupervisorPin' => '123456', 'StartedAt' => '2026-11-20 08:00:00']);
$ins('kt_exams', ['ExamID' => 'CLT_X2', 'ClassID' => 'CLT_C1', 'Title' => 'Đang mở', 'Code' => 'CLTX02', 'Status' => 'RUNNING', 'SupervisorPin' => '123456']);
// Câu 1, 2 (CLO1) 2 điểm/câu; câu 3, 4 (CLO2) 3 điểm/câu → đề 10 điểm: CLO1 40%, CLO2 60%. Câu 4 snapshot ghi cloId riêng.
foreach ([1 => 2, 2 => 2, 3 => 3, 4 => 3] as $i => $pts) {
    $ins('kt_exam_items', ['ExamID' => 'CLT_X1', 'QuestionID' => "CLT_Q$i", 'Ord' => $i, 'Points' => $pts,
        'SnapshotJSON' => json_encode(['type' => 'single', 'cloId' => $i <= 2 ? 'CLT_K1' : 'CLT_K2', 'points' => $pts])]);
}
$ins('kt_attempts', ['AttemptID' => 'CLT_A1', 'ExamID' => 'CLT_X1', 'StudentID' => 'CLT_S1', 'MSSV' => '99600001', 'FullName' => 'SV CLO 1', 'TokenHash' => str_repeat('a', 64),
    'Status' => 'SUBMITTED', 'Score10' => 7, 'DetailJSON' => json_encode(['CLT_Q1' => ['e' => 2, 'm' => 2], 'CLT_Q2' => ['e' => 2, 'm' => 2], 'CLT_Q3' => ['e' => 3, 'm' => 3], 'CLT_Q4' => ['e' => 0, 'm' => 3]])]);
$ins('kt_attempts', ['AttemptID' => 'CLT_A2', 'ExamID' => 'CLT_X1', 'StudentID' => 'CLT_S2', 'MSSV' => '99600002', 'FullName' => 'SV CLO 2', 'TokenHash' => str_repeat('b', 64),
    'Status' => 'SUBMITTED', 'Score10' => 4.5, 'Violations' => 2, 'DetailJSON' => json_encode(['CLT_Q1' => ['e' => 0, 'm' => 2], 'CLT_Q2' => ['e' => 1.5, 'm' => 2], 'CLT_Q3' => ['e' => 3, 'm' => 3], 'CLT_Q4' => ['e' => 0, 'm' => 3]])]);
$r = call('GET', ['action' => 'cloKtExams', 'token' => $gv, 'classId' => 'CLT_C1']);
check('liệt kê 2 đề kiemtra của lớp, đề đã thu có 2 bài nộp', ok($r) && $r['data']['available'] === true && count($r['data']['exams']) === 2 &&
    array_column($r['data']['exams'], 'submitted', 'examId')['CLT_X1'] === 2, $r['data'] ?? $r);
check('GV ngoài không xem đề kiemtra của lớp', err(call('GET', ['action' => 'cloKtExams', 'token' => $gv2, 'classId' => 'CLT_C1']), 'không có quyền'));
check('đề chưa thu bài → không lấy điểm', err(call('GET', ['action' => 'cloKtScores', 'token' => $gv, 'classId' => 'CLT_C1', 'examId' => 'CLT_X2']), 'chưa thu bài'));
check('đề của lớp khác → không tìm thấy', err(call('GET', ['action' => 'cloKtScores', 'token' => $gv, 'classId' => 'CLT_C2', 'examId' => 'CLT_X1']), 'Không tìm thấy'));
$r = call('GET', ['action' => 'cloKtScores', 'token' => $gv, 'classId' => 'CLT_C1', 'examId' => 'CLT_X1']);
$d = $r['data'] ?? [];
$kc = array_column($d['clos'] ?? [], null, 'code');
check('CLO của đề: CLO1 4đ (40%), CLO2 6đ (60%), ghép đúng CLO của môn', ok($r) && near($kc['CLO1']['maxPoints'], 4) && near($kc['CLO2']['weightPct'], 60) &&
    $kc['CLO1']['cloId'] === $clo1 && $kc['CLO2']['cloId'] === $clo2, $d['clos'] ?? $r);
$k1 = array_column($d['rows'], null, 'mssv');
check('điểm SV1: thang 10 = 7; CLO1 4/4, CLO2 3/6', near($k1['99600001']['score10'], 7) && near($k1['99600001']['clo']['CLO1'], 4) && near($k1['99600001']['clo']['CLO2'], 3), $k1['99600001'] ?? null);
check('SV2 có số lần vi phạm; SV3 nằm trong danh sách chưa thi', $k1['99600002']['violations'] === 2 && $d['notTaken'] === ['99600003'], [$d['notTaken'] ?? null]);
$r = call('POST', ['action' => 'cloImportKtClos', 'token' => $gv, 'courseId' => 'CLT_CO']);
check('lấy CLO từ kiemtra: chỉ thêm CLO3 (CLO1, CLO2 đã có)', ok($r) && $r['data']['added'] === ['CLO3'] && count($r['data']['clos']) === 3, $r['data'] ?? $r);
$r = call('POST', ['action' => 'cloImportKtClos', 'token' => $gv, 'courseId' => 'CLT_CO']);
check('chạy lại không thêm trùng', ok($r) && $r['data']['added'] === [], $r['data'] ?? $r);
$n = (int) $pdo->query("SELECT COUNT(*) FROM kt_attempts WHERE ExamID = 'CLT_X1' AND Status = 'SUBMITTED'")->fetchColumn();
check('không đổi dữ liệu kiemtra', $n === 2);
file_put_contents(sys_get_temp_dir() . '/clo-kt-sample.json', json_encode(call('GET', ['action' => 'cloKtScores', 'token' => $gv, 'classId' => 'CLT_C1', 'examId' => 'CLT_X1'])['data'], JSON_UNESCAPED_UNICODE));

$dump = archive_dump_rows('CLT_C1');
check('gói lưu trữ cuối kỳ có cấu trúc CLO, điểm phần CLO, nhóm', count($dump['grade_column_clos']) === 3 && count($dump['grade_clo_scores']) > 0 && count($dump['student_groups']) === 1 && count($dump['student_group_members']) === 2,
    array_map('count', array_intersect_key($dump, array_flip(['grade_column_clos', 'grade_clo_scores', 'student_groups', 'student_group_members']))));
$n = (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE Action LIKE 'CLO\\_%' AND Actor = 'CLT_U1'")->fetchColumn();
check('mọi thao tác ghi có nhật ký', $n >= 10, $n);

$pdo->beginTransaction();
try {
    foreach (["DELETE FROM grades WHERE ClassID = 'CLT_C1'", "DELETE FROM grade_clo_scores WHERE ClassID = 'CLT_C1'",
        "DELETE x FROM grade_column_clos x JOIN grade_columns g ON g.GradeColumnID = x.GradeColumnID WHERE g.ClassID = 'CLT_C1'",
        "DELETE FROM student_group_members WHERE ClassID = 'CLT_C1'", "DELETE FROM student_groups WHERE ClassID = 'CLT_C1'",
        "DELETE FROM grade_columns WHERE ClassID = 'CLT_C1'", "DELETE FROM enrollments WHERE ClassID = 'CLT_C1'"] as $q) $pdo->exec($q);
    check('chuỗi xoá của lưu trữ cuối kỳ chạy được khi lớp có CLO + nhóm (không vướng khoá ngoại)', true);
} catch (Throwable $e) { check('chuỗi xoá của lưu trữ cuối kỳ chạy được khi lớp có CLO + nhóm', false, $e->getMessage()); }
$pdo->rollBack();
$pdo->exec("DELETE FROM audit_log WHERE Actor = 'CLT_U1'");
$cleanup($pdo);
echo "\nKết quả: $pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
