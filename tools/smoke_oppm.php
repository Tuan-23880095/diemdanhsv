<?php
declare(strict_types=1);

/**
 * tools/smoke_oppm.php — Kiểm thử phân hệ OPPM giai đoạn 1 (docs/04 mục 46, docs/08):
 * nạp dữ liệu mẫu, Cam kết bảo mật GV, tạo lớp OPPM + mã lớp, giao bài, đăng nhập người học bằng MSSV + mã lớp,
 * chặn khi chưa chấp thuận Thỏa thuận, chấm trắc nghiệm (chính thức) và thực hành (hệ thống đề xuất), GV duyệt có căn cứ,
 * giới hạn lượt làm, nhật ký người học, phân quyền GV khác lớp, tuỳ chọn dữ liệu nghiên cứu.
 * CLI-ONLY, CHỈ chạy trên CSDL THỬ.
 *
 *   php tools/smoke_oppm.php --config=../private/config.test.php
 *
 * Dữ liệu demo tiền tố OPT_ (MSSV 9944000x), dọn trước và sau khi chạy. Thỏa thuận và bài tập mẫu được giữ lại.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Chỉ chạy được từ CLI.');
}

$root = dirname(__DIR__);
$configPath = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--config=')) $configPath = realpath(substr($arg, 9)) ?: null;
}
if ($configPath === null) { fwrite(STDERR, "Bắt buộc --config=<file cấu hình CSDL THỬ>.\n"); exit(2); }
$cfg = require $configPath;
if (!empty($cfg['gemini']['api_key'])) { fwrite(STDERR, "CSDL thử không được có gemini.api_key.\n"); exit(2); }

define('API_INPROCESS', true);
putenv('DIEMDANH_CONFIG=' . $configPath);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
date_default_timezone_set('Asia/Ho_Chi_Minh');
ini_set('error_log', sys_get_temp_dir() . '/diemdanhsv-smoke-oppm.log');
foreach (['response', 'config', 'db', 'audit', 'ratelimit', 'mailer', 'auth', 'gradeauth', 'roles', 'oppm', 'actions'] as $lib) {
    require $root . '/api/lib/' . $lib . '.php';
}

$pass = 0; $fail = 0;
function check(string $name, bool $ok, $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; return; }
    $fail++;
    echo "  FAIL  $name" . ($detail !== '' ? '  → ' . (is_string($detail) ? $detail : mb_substr(json_encode($detail, JSON_UNESCAPED_UNICODE), 0, 500)) : '') . "\n";
}
function call(string $method, array $params): array
{
    try {
        api_dispatch((string) $params['action'], $method, $params);
        return ['status' => 'error', 'message' => '(không phản hồi)', 'data' => null];
    } catch (ApiResponse $r) {
        return json_decode(json_encode($r->payload, JSON_UNESCAPED_UNICODE), true);
    } catch (Throwable $e) {
        return ['status' => 'error', 'message' => get_class($e) . ': ' . $e->getMessage(), 'data' => null];
    }
}
function ok(array $r): bool { return ($r['status'] ?? '') === 'success'; }
function G(array $p): array { return call('GET', $p); }
function P(array $p): array { return call('POST', $p); }

$pdo = db();
$cleanup = static function (PDO $pdo): void {
    $lids = $pdo->query("SELECT LearnerID FROM oppm_learners WHERE RefID LIKE 'OPT\\_%'")->fetchAll(PDO::FETCH_COLUMN);
    $cids = $pdo->query("SELECT CohortID FROM oppm_cohorts WHERE ClassID LIKE 'OPT\\_%'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($cids as $c) {
        foreach (['oppm_rubric_scores', 'oppm_exercise_submissions', 'oppm_cohort_exercises', 'oppm_activity', 'oppm_cohort_members', 'oppm_agreement_acceptances'] as $t) {
            $pdo->prepare("DELETE FROM $t WHERE CohortID = :c")->execute(['c' => $c]);
        }
        $pdo->prepare('DELETE FROM oppm_cohorts WHERE CohortID = :c')->execute(['c' => $c]);
    }
    foreach ($lids as $l) {
        $pdo->prepare('DELETE FROM auth_tokens WHERE SubjectID = :l')->execute(['l' => $l]);
        $pdo->prepare('DELETE FROM oppm_learners WHERE LearnerID = :l')->execute(['l' => $l]);
    }
    $pdo->exec("DELETE FROM oppm_agreement_acceptances WHERE PartyID LIKE 'OPT\\_%'");
    $pdo->exec("DELETE FROM audit_log WHERE Actor LIKE 'OPT\\_%' OR TargetID LIKE 'OPT\\_%'");
    foreach (['auth_tokens' => 'SubjectID', 'enrollments' => 'StudentID', 'students' => 'StudentID'] as $t => $c) $pdo->exec("DELETE FROM $t WHERE $c LIKE 'OPT\\_%'");
    $pdo->exec("DELETE FROM grade_columns WHERE ClassID LIKE 'OPT\\_%'");
    $pdo->exec("DELETE FROM classes WHERE ClassID LIKE 'OPT\\_%'");
    $pdo->exec("DELETE FROM courses WHERE CourseID LIKE 'OPT\\_%'");
    $pdo->exec("DELETE FROM users WHERE UserID LIKE 'OPT\\_%'");
    $pdo->exec("DELETE FROM rate_limits WHERE ClientKey = '127.0.0.1' OR ClientKey LIKE 'lrn\\_%'");
};
$cleanup($pdo);
$ins = static function (string $table, array $row) use ($pdo): void {
    $cols = implode(',', array_keys($row)); $ph = ':' . implode(',:', array_keys($row));
    $pdo->prepare("INSERT INTO `$table` ($cols) VALUES ($ph)")->execute($row);
};
$hash = password_hash('x', PASSWORD_DEFAULT);
$ins('users', ['UserID' => 'OPT_ADM', 'Username' => 'opt_admin', 'FullName' => 'Quản trị Thử', 'PasswordHash' => $hash, 'Role' => 'ADMIN', 'Status' => 'ACTIVE']);
$ins('users', ['UserID' => 'OPT_U1', 'Username' => 'opt_gv1', 'FullName' => 'Giảng Viên Một', 'PasswordHash' => $hash, 'Role' => 'LECTURER', 'Status' => 'ACTIVE']);
$ins('users', ['UserID' => 'OPT_U2', 'Username' => 'opt_gv2', 'FullName' => 'Giảng Viên Hai', 'PasswordHash' => $hash, 'Role' => 'LECTURER', 'Status' => 'ACTIVE']);
$ins('courses', ['CourseID' => 'OPT_C1', 'CourseCode' => 'OPT101', 'CourseName' => 'Môn thử OPPM']);
$ins('classes', ['ClassID' => 'OPT_K1', 'CourseID' => 'OPT_C1', 'LecturerID' => 'OPT_U1', 'ClassCode' => 'OPT101-01']);
foreach ([1 => 'Nguyễn Văn An', 2 => 'Trần Thị Bình', 3 => 'Lê Văn Cường'] as $i => $n) {
    $ins('students', ['StudentID' => "OPT_S$i", 'MSSV' => "994400$i", 'FullName' => $n, 'Email' => "s$i@example.invalid"]);
    if ($i < 3) $ins('enrollments', ['EnrollmentID' => "OPT_E$i", 'StudentID' => "OPT_S$i", 'ClassID' => 'OPT_K1']);
}
$tok = static fn (string $uid): string => issue_token('LECTURER', $uid, 3600);
$adm = $tok('OPT_ADM'); $gv1 = $tok('OPT_U1'); $gv2 = $tok('OPT_U2');

echo "1) Nạp dữ liệu mẫu, Cam kết bảo mật\n";
$r = P(['action' => 'oppmSeed', 'token' => $gv1]);
check('GV thường không được nạp dữ liệu mẫu', !ok($r));
$r = P(['action' => 'oppmSeed', 'token' => $adm]);
check('ADMIN nạp dữ liệu mẫu', ok($r), $r);
$r2 = P(['action' => 'oppmSeed', 'token' => $adm]);
check('Nạp lại không nhân bản thỏa thuận, cập nhật 12 bài', ok($r2) && $r2['data']['agreementsAdded'] === 0 && $r2['data']['exercisesUpdated'] === 12, $r2);
$r = G(['action' => 'oppmGvClasses', 'token' => $gv1]);
check('Chưa ký Cam kết thì không xem được lớp', !ok($r) && str_contains($r['message'], 'Cam kết'), $r);
$me = G(['action' => 'oppmGvMe', 'token' => $gv1]);
check('oppmGvMe trả toàn văn Cam kết', ok($me) && !$me['data']['committed'] && str_contains($me['data']['commitment']['body'], 'Không chia sẻ'), $me);
$agrGv = $me['data']['commitment']['agreementId'];
$r = P(['action' => 'oppmGvAccept', 'token' => $gv1, 'agreementId' => $agrGv, 'signerName' => 'Người khác']);
check('Ký sai họ tên bị từ chối', !ok($r));
$r = P(['action' => 'oppmGvAccept', 'token' => $gv1, 'agreementId' => $agrGv, 'signerName' => 'giảng viên một']);
check('GV ký Cam kết', ok($r), $r);
P(['action' => 'oppmGvAccept', 'token' => $gv2, 'agreementId' => $agrGv, 'signerName' => 'Giảng Viên Hai']);

echo "2) Lớp OPPM, mã lớp, giao bài\n";
$r = P(['action' => 'oppmGvSaveCohort', 'token' => $gv2, 'classId' => 'OPT_K1', 'label' => 'Lớp lạ']);
check('GV không dạy lớp gốc không tạo được lớp OPPM', !ok($r));
$r = P(['action' => 'oppmGvSaveCohort', 'token' => $gv1, 'classId' => 'OPT_K1', 'label' => 'OPPM thử — K1']);
check('GV tạo lớp OPPM', ok($r), $r);
$cid = $r['data']['cohortId'] ?? '';
$r = P(['action' => 'oppmGvJoinCode', 'token' => $gv1, 'cohortId' => $cid, 'op' => 'create', 'days' => 30]);
check('Tạo mã lớp 6 ký tự', ok($r) && strlen((string) $r['data']['joinCode']) === 6, $r);
$code = (string) ($r['data']['joinCode'] ?? '');
$r = G(['action' => 'oppmGvRoster', 'token' => $gv2, 'cohortId' => $cid]);
check('GV khác lớp không xem được danh sách', !ok($r));
$bank = G(['action' => 'oppmGvBank', 'token' => $gv1, 'cohortId' => $cid]);
check('Ngân hàng có 12 bài, 4 kỹ năng', ok($bank) && count($bank['data']['exercises']) === 12, $bank);
$ex = [];
foreach ($bank['data']['exercises'] as $e) $ex[$e['code']] = $e['exerciseId'];
$items = [];
foreach ($ex as $c => $id) $items[] = ['exerciseId' => $id, 'assigned' => $c !== 'KC4-B03', 'maxAttempts' => 2, 'scorePolicy' => 'BEST'];
$r = P(['action' => 'oppmGvAssign', 'token' => $gv1, 'cohortId' => $cid, 'items' => $items]);
check('Giao 11 bài (ẩn KC4-B03)', ok($r) && $r['data']['updated'] === 12, $r);

echo "3) Người học: đăng nhập, Thỏa thuận\n";
$r = P(['action' => 'oppmLogin', 'mssv' => '9944001', 'code' => 'ZZZZZZ']);
check('Sai mã lớp bị từ chối', !ok($r));
$r = P(['action' => 'oppmLogin', 'mssv' => '9944003', 'code' => $code]);
check('SV không có trong lớp gốc bị từ chối', !ok($r) && str_contains($r['message'], 'không có trong danh sách'), $r);
$r = P(['action' => 'oppmLogin', 'mssv' => '9944001', 'code' => strtolower($code)]);
check('SV đăng nhập bằng MSSV + mã lớp', ok($r) && $r['data']['cohortId'] === $cid, $r);
$st1 = (string) ($r['data']['token'] ?? '');
$r = G(['action' => 'oppmExercises', 'token' => $st1, 'cohortId' => $cid]);
check('Chưa chấp thuận Thỏa thuận thì không làm bài được', !ok($r) && str_contains($r['message'], 'Thỏa thuận'), $r);
$me = G(['action' => 'oppmMe', 'token' => $st1, 'cohortId' => $cid]);
check('oppmMe trả Thỏa thuận chưa chấp thuận', ok($me) && !$me['data']['accepted'] && str_contains($me['data']['agreement']['body'], 'Lưu vết'), $me);
$agr = $me['data']['agreement']['agreementId'];
$r = P(['action' => 'oppmAccept', 'token' => $st1, 'cohortId' => $cid, 'agreementId' => $agr, 'signerName' => 'Nguyễn Văn Bê']);
check('Chấp thuận sai họ tên bị từ chối', !ok($r));
$r = P(['action' => 'oppmLog', 'token' => $st1, 'cohortId' => $cid, 'verb' => 'read', 'objectType' => 'guide']);
check('Chưa chấp thuận: không ghi được hoạt động ngoài văn bản Thỏa thuận', !ok($r));
$r = P(['action' => 'oppmLog', 'token' => $st1, 'cohortId' => $cid, 'verb' => 'viewed', 'objectType' => 'agreement', 'objectId' => $agr]);
check('Chưa chấp thuận: ghi được lượt xem văn bản Thỏa thuận', ok($r), $r);
$nfd = class_exists('Normalizer') ? Normalizer::normalize('nguyễn  văn an', Normalizer::FORM_D) : 'nguyễn  văn an';
$r = P(['action' => 'oppmAccept', 'token' => $st1, 'cohortId' => $cid, 'agreementId' => $agr, 'signerName' => $nfd, 'researchOptIn' => true]);
check('Chấp thuận (họ tên gõ kiểu Unicode tổ hợp, chữ thường, thừa khoảng trắng) + đồng ý nghiên cứu', ok($r) && $r['data']['researchOptIn'] === true, $r);
$r = G(['action' => 'oppmExercises', 'token' => $st1, 'cohortId' => $cid]);
check('Thấy 11 bài đã giao', ok($r) && count($r['data']['exercises']) === 11, $r);

echo "4) Trắc nghiệm: chấm chính thức ngay\n";
$q = G(['action' => 'oppmExercise', 'token' => $st1, 'cohortId' => $cid, 'exerciseId' => $ex['KC1-B01']]);
$qs = $q['data']['exercise']['schema']['questions'] ?? [];
check('Đề trắc nghiệm không lộ đáp án', ok($q) && $qs && !array_key_exists('answer', $qs[0]) && !array_key_exists('explain', $qs[0]), $q);
$right = ['q1' => 2, 'q2' => 1, 'q3' => 2, 'q4' => 1, 'q5' => 1, 'q6' => 1];
$wrong = $right; $wrong['q1'] = 0; $wrong['q2'] = 0; $wrong['q3'] = 0;
$r = P(['action' => 'oppmSubmit', 'token' => $st1, 'cohortId' => $cid, 'exerciseId' => $ex['KC1-B01'], 'answers' => $wrong]);
check('Lần 1 đúng 3/6 → 5 điểm, FINAL, chưa lộ đáp án (còn lượt)', ok($r) && $r['data']['submission']['status'] === 'FINAL' && $r['data']['submission']['finalScore'] == 5.0 && !isset($r['data']['key']), $r);
$r = P(['action' => 'oppmSubmit', 'token' => $st1, 'cohortId' => $cid, 'exerciseId' => $ex['KC1-B01'], 'answers' => $right]);
check('Lần 2 đúng hết → 10 điểm, hết lượt thì có đáp án + giải thích', ok($r) && $r['data']['submission']['finalScore'] == 10.0 && isset($r['data']['key']['q1']['explain']), $r);
$q = G(['action' => 'oppmExercise', 'token' => $st1, 'cohortId' => $cid, 'exerciseId' => $ex['KC1-B01']]);
check('Mở lại bài đã hết lượt thì thấy đáp án', ok($q) && isset($q['data']['key']['q3']['answer']), $q);
$r = P(['action' => 'oppmSubmit', 'token' => $st1, 'cohortId' => $cid, 'exerciseId' => $ex['KC1-B01'], 'answers' => $right]);
check('Hết 2 lượt thì không nộp thêm được', !ok($r) && str_contains($r['message'], 'hết'), $r);
$r = G(['action' => 'oppmExercises', 'token' => $st1, 'cohortId' => $cid]);
check('Điểm KC1 lấy lần cao nhất = 10', ok($r) && $r['data']['basic']['skills']['KC1'] == 10.0, $r['data']['basic'] ?? $r);

echo "5) Thực hành: hệ thống đề xuất, GV duyệt\n";
$lich = [];
$days = ['T2', 'T3', 'T4', 'T5', 'T6'];
foreach ($days as $i => $d) {
    $lich[] = ['thu' => $d, 'bat_dau' => '07:30', 'ket_thuc' => '09:30', 'viec' => 'Đọc bài báo về sụt lún', 'o_phan' => 'II', 'pomodoro' => '4'];
    $lich[] = ['thu' => $d, 'bat_dau' => '19:00', 'ket_thuc' => '20:00', 'viec' => $i === 4 ? 'Khối dự phòng' : 'Làm slide nhóm', 'o_phan' => $i % 2 ? 'I' : 'III', 'pomodoro' => '2'];
}
$good = ['lich' => $lich, 'ghi_chu' => 'Mình ưu tiên buổi sáng sớm để đọc tài liệu vì lúc đó tập trung nhất, buổi tối làm việc nhóm và để một khối dự phòng cuối tuần.'];
$r = P(['action' => 'oppmSaveDraft', 'token' => $st1, 'cohortId' => $cid, 'exerciseId' => $ex['KC2-B02'], 'answers' => ['lich' => array_slice($lich, 0, 2)]]);
check('Lưu nháp', ok($r), $r);
// Mô phỏng yêu cầu thứ hai đến khi đã có nháp lượt 1 nhưng nó chưa thấy: chèn trùng AttemptNo phải được nhận ra.
$dupOk = true;
try {
    $lidX = (string) $pdo->query("SELECT LearnerID FROM oppm_learners WHERE RefID = 'OPT_S1'")->fetchColumn();
    $pdo->prepare("INSERT INTO oppm_exercise_submissions (SubmissionID, CohortID, ExerciseID, LearnerID, AttemptNo, AnswersJSON) VALUES ('OPT_DUP', :c, :e, :l, 1, '{}')")
        ->execute(['c' => $cid, 'e' => $ex['KC2-B02'], 'l' => $lidX]);
    $dupOk = false;
} catch (PDOException $e) { $dupOk = $e->getCode() === '23000'; }
check('Khoá trùng lượt làm trả mã 23000 (nhánh xử lý lưu đồng thời)', $dupOk);
$r = P(['action' => 'oppmSubmit', 'token' => $st1, 'cohortId' => $cid, 'exerciseId' => $ex['KC2-B02'], 'answers' => $good]);
$sub = $r['data']['submission'] ?? [];
check('Lịch tuần đạt mọi kiểm tra → hệ thống đề xuất 10, chờ GV', ok($r) && $sub['status'] === 'SYS_GRADED' && $sub['sysScore'] == 10.0 && $sub['finalScore'] === null, $sub['sys'] ?? $r);
$subId = $sub['submissionId'] ?? '';
$bad = $good; $bad['lich'][1]['bat_dau'] = '08:00'; $bad['lich'][1]['ket_thuc'] = '09:00'; $bad['ghi_chu'] = '';
$checks = oppm_run_checks(oppm_exercise_row($ex['KC2-B02'])['schema'], oppm_clean_answers(oppm_exercise_row($ex['KC2-B02'])['schema'], 'PRACTICE', $bad));
$failed = array_values(array_filter($checks['checks'], static fn ($c) => !$c['ok']));
check('Lịch chồng giờ + thiếu giải thích bị trừ đúng 2 tiêu chí', count($failed) === 2 && $checks['score'] < 10, $checks);
$r = G(['action' => 'oppmExercises', 'token' => $st1, 'cohortId' => $cid]);
$k2 = array_values(array_filter($r['data']['exercises'], static fn ($x) => $x['code'] === 'KC2-B02'))[0]['summary'] ?? [];
check('Chưa duyệt thì chưa tính điểm KC2', array_key_exists('score', $k2) && $k2['score'] === null && $k2['pending'] === 1, $k2);
$r = G(['action' => 'oppmGvSubmissions', 'token' => $gv1, 'cohortId' => $cid]);
check('GV thấy 1 bài chờ duyệt', ok($r) && count($r['data']['submissions']) === 1, $r);
$r = G(['action' => 'oppmGvSubmission', 'token' => $gv1, 'submissionId' => $subId]);
check('GV xem bài: đề có gợi ý chấm, có căn cứ thời gian', ok($r) && !empty($r['data']['exercise']['schema']['rubric']) && !empty($r['data']['evidence']), $r);
$r = P(['action' => 'oppmGvGrade', 'token' => $gv1, 'submissionId' => $subId, 'finalScore' => '11']);
check('Điểm ngoài 0–10 bị từ chối', !ok($r));
$r = P(['action' => 'oppmGvGrade', 'token' => $gv1, 'submissionId' => $subId, 'finalScore' => '8,5', 'note' => 'Lịch tốt, nên thêm giờ nghỉ.']);
check('GV duyệt 8,5', ok($r) && $r['data']['finalScore'] == 8.5, $r);
$ev = $pdo->query("SELECT * FROM oppm_rubric_scores WHERE CohortID = " . $pdo->quote($cid) . " AND CriterionCode = 'KC2'")->fetch();
check('Điểm KC2 ghi kèm căn cứ, mức 4 (≥ 8,5)', $ev && (int) $ev['LevelNo'] === 4 && $ev['Source'] === 'GV' && str_contains((string) $ev['EvidenceJSON'], $subId), $ev);
$r = G(['action' => 'oppmGvRoster', 'token' => $gv1, 'cohortId' => $cid]);
$row = array_values(array_filter($r['data']['roster'] ?? [], static fn ($x) => $x['mssv'] === '9944001'))[0] ?? [];
$row2 = array_values(array_filter($r['data']['roster'] ?? [], static fn ($x) => $x['mssv'] === '9944002'))[0] ?? [];
check('Danh sách: SV1 đã vào, đã chấp thuận, C = (10 + 8,5)/2', ok($r) && $row['joined'] && $row['accepted'] && $row['researchOptIn'] && $row['basic']['c'] == 9.25, $row);
check('Danh sách: SV2 chưa vào', !$row2['joined'], $row2);

echo "6) Nhật ký, nghiên cứu, ghi audit GV\n";
P(['action' => 'oppmLog', 'token' => $st1, 'cohortId' => $cid, 'verb' => 'read', 'objectType' => 'guide', 'objectId' => 'smart', 'durationSec' => 120]);
$r = P(['action' => 'oppmLog', 'token' => $st1, 'cohortId' => $cid, 'verb' => 'submitted', 'objectType' => 'exercise']);
check('Trang không tự ghi được hoạt động "nộp bài"', !ok($r));
$r = G(['action' => 'oppmMyActivity', 'token' => $st1, 'cohortId' => $cid]);
$verbs = array_count_values(array_column($r['data']['activity'] ?? [], 'verb'));
check('Nhật ký của tôi có đăng nhập, chấp thuận, xem, sửa, nộp, đọc, được duyệt',
      ok($r) && isset($verbs['logged_in'], $verbs['accepted'], $verbs['viewed'], $verbs['edited'], $verbs['submitted'], $verbs['read'], $verbs['graded']), $verbs);
$r = G(['action' => 'oppmGvActivity', 'token' => $gv1, 'cohortId' => $cid, 'mssv' => '9944001']);
check('GV xem nhật ký người học', ok($r) && count($r['data']['activity']) > 5, $r);
$n = (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE Actor = 'OPT_U1' AND Action IN ('oppmGvActivity','oppmGvSubmission','oppmGvRoster','oppmGvGrade')")->fetchColumn();
check('Mọi lần GV xem/duyệt đều ghi audit_log', $n >= 4, (string) $n);
$r = P(['action' => 'oppmResearch', 'token' => $st1, 'cohortId' => $cid, 'optIn' => false]);
$w = $pdo->query("SELECT WithdrawnAt FROM oppm_agreement_acceptances WHERE CohortID = " . $pdo->quote($cid) . " AND PartyType = 'LEARNER'")->fetchColumn();
check('Rút đồng ý nghiên cứu: ghi thời điểm rút', ok($r) && $r['data']['researchOptIn'] === false && $w !== null, $r);
$ip = (int) $pdo->query("SELECT COUNT(*) FROM oppm_activity a JOIN oppm_cohorts c ON c.CohortID = a.CohortID WHERE c.ClassID = 'OPT_K1' AND a.DataJSON LIKE '%127.0.0.1%'")->fetchColumn();
check('Nhật ký học tập không chứa IP', $ip === 0);

echo "7) Phiên bản Thỏa thuận mới thì phải chấp thuận lại\n";
$pdo->prepare("UPDATE oppm_agreements SET EffectiveAt = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE AgreementID = :a")->execute(['a' => $agr]);
$pdo->prepare("INSERT INTO oppm_agreements (AgreementID, Code, Version, Audience, Level, Title, BodyMD, BodySha256, EffectiveAt) VALUES ('OPT_AG2', 'TT-NGUOIHOC', 'OPT-9', 'LEARNER', 'ALL', 't', 'b', :h, NOW())")
    ->execute(['h' => hash('sha256', 'b')]);
$r = G(['action' => 'oppmExercises', 'token' => $st1, 'cohortId' => $cid]);
check('Có bản mới → chặn đến khi chấp thuận lại', !ok($r), $r);
$pdo->exec("DELETE FROM oppm_agreement_acceptances WHERE AgreementID = 'OPT_AG2'");
$pdo->exec("DELETE FROM oppm_agreements WHERE AgreementID = 'OPT_AG2'");

echo "8) Lưu trữ cuối học kỳ (archive.php)\n";
$ins('grade_columns', ['GradeColumnID' => 'OPT_GC1', 'ClassID' => 'OPT_K1', 'Name' => 'Kỹ năng OPPM', 'Weight' => 15]);
$ins('oppm_scenarios', ['ScenarioID' => 'OPT_SC1', 'Code' => 'OPT-SC1', 'Title' => 'Tình huống thử', 'BriefJSON' => '{}']);
$ins('oppm_rubrics', ['RubricID' => 'OPT_RB1', 'Code' => 'OPT-RB1', 'CriteriaJSON' => '[]']);
$ins('oppm_assignments', ['AssignmentID' => 'OPT_AS1', 'CohortID' => $cid, 'ScenarioID' => 'OPT_SC1', 'RubricID' => 'OPT_RB1', 'Title' => 'Dự án thử', 'GradeColumnID' => 'OPT_GC1']);
$dump = oppm_archive_dump('OPT_K1');
check('Gói lưu trữ có dữ liệu OPPM (lớp, người học, bài nộp, nhật ký, thỏa thuận)',
      count($dump['oppm_cohorts'] ?? []) === 1 && count($dump['oppm_learners'] ?? []) === 1 && count($dump['oppm_exercise_submissions'] ?? []) >= 3
      && count($dump['oppm_activity'] ?? []) > 5 && count($dump['oppm_agreement_acceptances'] ?? []) === 1, array_map('count', $dump));
$csv = oppm_archive_csv('OPT_K1');
$first = array_values($csv)[0] ?? [];
check('Gói có CSV điểm kỹ năng và bài nộp', count($csv) === 2 && ($first[1][0] ?? '') === '9944001' && in_array('C', $first[0] ?? [], true), $csv);
$stats = oppm_archive_stats('OPT_K1');
check('Thống kê ẩn danh OPPM không chứa MSSV/tên', $stats && $stats[0]['learners'] === 1 && !str_contains(json_encode($stats, JSON_UNESCAPED_UNICODE), '9944001')
      && !str_contains(json_encode($stats, JSON_UNESCAPED_UNICODE), 'Nguyễn Văn An'), $stats);
check('Có mốc thay đổi gần nhất của OPPM (chặn xoá khi gói đã cũ)', oppm_archive_last_change('OPT_K1') !== null);
$lid1 = (string) $pdo->query("SELECT LearnerID FROM oppm_learners WHERE RefID = 'OPT_S1'")->fetchColumn();
$blocked = false;
try { $pdo->exec("DELETE FROM grade_columns WHERE GradeColumnID = 'OPT_GC1'"); } catch (PDOException $e) { $blocked = true; }
check('Chưa xoá OPPM thì khoá ngoại chặn xoá cột điểm (lý do phải xoá OPPM trước)', $blocked);
$counts = [];
db_transaction(static function (PDO $pdo) use (&$counts): void {
    $run = static function (string $label, string $sql, array $p) use ($pdo, &$counts): void { $st = $pdo->prepare($sql); $st->execute($p); $counts[$label] = ($counts[$label] ?? 0) + $st->rowCount(); };
    oppm_archive_delete($pdo, 'OPT_K1', $run);
    $run('grade_columns', "DELETE FROM grade_columns WHERE ClassID = 'OPT_K1'", []);
});
$left = 0;
foreach (array_keys(oppm_archive_tables()) as $t) $left += (int) $pdo->query("SELECT COUNT(*) FROM $t WHERE " . ($t === 'oppm_cohorts' ? "ClassID = 'OPT_K1'" : '1=0'))->fetchColumn();
check('Xoá OPPM rồi xoá cột điểm thành công trong một giao dịch', ($counts['grade_columns'] ?? 0) === 1 && ($counts['oppm_assignments'] ?? 0) === 1 && $left === 0, $counts);
$gone = (int) $pdo->query('SELECT COUNT(*) FROM oppm_learners WHERE LearnerID = ' . $pdo->quote($lid1))->fetchColumn() === 0
     && (int) $pdo->query("SELECT COUNT(*) FROM auth_tokens WHERE Kind = 'OPPM' AND SubjectID = " . $pdo->quote($lid1))->fetchColumn() === 0
     && (int) $pdo->query('SELECT COUNT(*) FROM oppm_activity WHERE LearnerID = ' . $pdo->quote($lid1))->fetchColumn() === 0;
check('Hồ sơ người học (họ tên), token và nhật ký bị xoá khi không còn lớp OPPM nào', $gone);
$pdo->exec("DELETE FROM oppm_scenarios WHERE ScenarioID = 'OPT_SC1'");
$pdo->exec("DELETE FROM oppm_rubrics WHERE RubricID = 'OPT_RB1'");

$cleanup($pdo);
echo "\nKết quả: $pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
