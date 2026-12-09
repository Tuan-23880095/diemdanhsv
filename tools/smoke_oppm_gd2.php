<?php
declare(strict_types=1);

/**
 * tools/smoke_oppm_gd2.php — Kiểm thử OPPM giai đoạn 2 (docs/04 mục 47): nạp tình huống, chia nhóm (từ nhóm ở trang điểm
 * và nhập tay), giao tình huống, phiếu OPPM kỳ 0 (cả nhóm cùng sửa — chống ghi đè), nộp và hệ thống kiểm tra NL1–NL6,
 * mở kỳ và phát biến cố, báo cáo kỳ 1 (màu khớp lịch), phản hồi biến cố, biên bản họp, tự học, dự án cá nhân,
 * quyền xem, GV xem dự án, lưu trữ cuối kỳ xoá sạch. CLI-ONLY, CHỈ chạy trên CSDL THỬ.
 *
 *   php tools/smoke_oppm_gd2.php --config=../private/config.test.php
 *
 * Dữ liệu demo tiền tố OP2_ (MSSV 9955000x), dọn trước và sau khi chạy.
 */

if (php_sapi_name() !== 'cli') { http_response_code(403); exit('Chỉ chạy được từ CLI.'); }
$root = dirname(__DIR__);
$configPath = null;
foreach (array_slice($argv, 1) as $arg) if (str_starts_with($arg, '--config=')) $configPath = realpath(substr($arg, 9)) ?: null;
if ($configPath === null) { fwrite(STDERR, "Bắt buộc --config=<file cấu hình CSDL THỬ>.\n"); exit(2); }
$cfg = require $configPath;
if (!empty($cfg['gemini']['api_key'])) { fwrite(STDERR, "CSDL thử không được có gemini.api_key.\n"); exit(2); }

define('API_INPROCESS', true);
putenv('DIEMDANH_CONFIG=' . $configPath);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
date_default_timezone_set('Asia/Ho_Chi_Minh');
ini_set('error_log', sys_get_temp_dir() . '/diemdanhsv-smoke-oppm2.log');
foreach (['response', 'config', 'db', 'audit', 'ratelimit', 'mailer', 'auth', 'gradeauth', 'roles', 'grading', 'oppm', 'oppm_project', 'oppm_grade', 'actions'] as $lib) require $root . '/api/lib/' . $lib . '.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; return; }
    $fail++;
    echo "  FAIL  $name" . ($detail !== '' ? '  → ' . (is_string($detail) ? $detail : mb_substr(json_encode($detail, JSON_UNESCAPED_UNICODE), 0, 600)) : '') . "\n";
}
function call(string $m, array $p): array
{
    try { api_dispatch((string) $p['action'], $m, $p); return ['status' => 'error', 'message' => '(không phản hồi)', 'data' => null]; }
    catch (ApiResponse $r) { return json_decode(json_encode($r->payload, JSON_UNESCAPED_UNICODE), true); }
    catch (Throwable $e) { return ['status' => 'error', 'message' => get_class($e) . ': ' . $e->getMessage(), 'data' => null]; }
}
function ok(array $r): bool { return ($r['status'] ?? '') === 'success'; }
function G(array $p): array { return call('GET', $p); }
function P(array $p): array { return call('POST', $p); }

$pdo = db();
$cleanup = static function (PDO $pdo): void {
    foreach ($pdo->query("SELECT CohortID FROM oppm_cohorts WHERE ClassID LIKE 'OP2\\_%'")->fetchAll(PDO::FETCH_COLUMN) as $c) {
        db_transaction(static function (PDO $pdo) use ($c): void {
            $run = static function (string $l, string $sql, array $p) use ($pdo): void { $pdo->prepare($sql)->execute($p); };
            $cls = $pdo->query('SELECT ClassID FROM oppm_cohorts WHERE CohortID = ' . $pdo->quote($c))->fetchColumn();
            oppm_archive_delete($pdo, (string) $cls, $run);
        });
    }
    $pdo->exec("DELETE FROM oppm_agreement_acceptances WHERE PartyID LIKE 'OP2\\_%'");
    $pdo->exec("DELETE FROM audit_log WHERE Actor LIKE 'OP2\\_%' OR TargetID LIKE 'OP2\\_%'");
    $pdo->exec("DELETE FROM student_group_members WHERE ClassID LIKE 'OP2\\_%'");
    $pdo->exec("DELETE FROM student_groups WHERE ClassID LIKE 'OP2\\_%'");
    foreach (['auth_tokens' => 'SubjectID', 'enrollments' => 'StudentID', 'students' => 'StudentID'] as $t => $col) $pdo->exec("DELETE FROM $t WHERE $col LIKE 'OP2\\_%'");
    $pdo->exec("DELETE FROM classes WHERE ClassID LIKE 'OP2\\_%'");
    $pdo->exec("DELETE FROM courses WHERE CourseID LIKE 'OP2\\_%'");
    $pdo->exec("DELETE FROM users WHERE UserID LIKE 'OP2\\_%'");
    $pdo->exec("DELETE FROM rate_limits WHERE ClientKey = '127.0.0.1' OR ClientKey LIKE 'lrn\\_%'");
};
$cleanup($pdo);
$ins = static function (string $t, array $row) use ($pdo): void {
    $pdo->prepare("INSERT INTO `$t` (" . implode(',', array_keys($row)) . ') VALUES (:' . implode(',:', array_keys($row)) . ')')->execute($row);
};
$h = password_hash('x', PASSWORD_DEFAULT);
$ins('users', ['UserID' => 'OP2_ADM', 'Username' => 'op2_admin', 'FullName' => 'Quản trị Hai', 'PasswordHash' => $h, 'Role' => 'ADMIN']);
$ins('users', ['UserID' => 'OP2_U1', 'Username' => 'op2_gv', 'FullName' => 'Giảng Viên Dự Án', 'PasswordHash' => $h, 'Role' => 'LECTURER']);
$ins('courses', ['CourseID' => 'OP2_C1', 'CourseCode' => 'OP2101', 'CourseName' => 'Môn thử OPPM GĐ2']);
$ins('classes', ['ClassID' => 'OP2_K1', 'CourseID' => 'OP2_C1', 'LecturerID' => 'OP2_U1', 'ClassCode' => 'OP2-01']);
$N = [1 => 'Phan Thị Một', 2 => 'Lý Văn Hai', 3 => 'Đỗ Thị Ba', 4 => 'Mai Văn Bốn'];
foreach ($N as $i => $n) {
    $ins('students', ['StudentID' => "OP2_S$i", 'MSSV' => "995500$i", 'FullName' => $n]);
    $ins('enrollments', ['EnrollmentID' => "OP2_E$i", 'StudentID' => "OP2_S$i", 'ClassID' => 'OP2_K1']);
}
$ins('student_groups', ['GroupID' => 'OP2_G1', 'ClassID' => 'OP2_K1', 'Name' => 'Nhóm 12']);
$ins('student_groups', ['GroupID' => 'OP2_G2', 'ClassID' => 'OP2_K1', 'Name' => 'Nhóm 13']);
foreach ([1 => 'OP2_G1', 2 => 'OP2_G1', 3 => 'OP2_G1', 4 => 'OP2_G2'] as $i => $g) $ins('student_group_members', ['ClassID' => 'OP2_K1', 'StudentID' => "OP2_S$i", 'GroupID' => $g]);
$adm = issue_token('LECTURER', 'OP2_ADM', 3600); $gv = issue_token('LECTURER', 'OP2_U1', 3600);

echo "1) Nạp tình huống, lớp, nhóm\n";
$r = P(['action' => 'oppmSeed', 'token' => $adm]);
check('Nạp dữ liệu mẫu có 3 tình huống và thang OPPM-DH-v1', ok($r) && ($r['data']['scenariosAdded'] + $r['data']['scenariosUpdated']) === 3 &&
      (int) $pdo->query("SELECT COUNT(*) FROM oppm_rubrics WHERE Code = 'OPPM-DH-v1'")->fetchColumn() === 1, $r);
$me = G(['action' => 'oppmGvMe', 'token' => $gv]);
P(['action' => 'oppmGvAccept', 'token' => $gv, 'agreementId' => $me['data']['commitment']['agreementId'], 'signerName' => 'Giảng Viên Dự Án']);
$cid = P(['action' => 'oppmGvSaveCohort', 'token' => $gv, 'classId' => 'OP2_K1', 'label' => 'OPPM GĐ2'])['data']['cohortId'];
$code = P(['action' => 'oppmGvJoinCode', 'token' => $gv, 'cohortId' => $cid, 'op' => 'create', 'days' => 30])['data']['joinCode'];
$r = G(['action' => 'oppmGvTeams', 'token' => $gv, 'cohortId' => $cid]);
check('Chưa có nhóm: 4 SV chưa xếp, lớp gốc có 2 nhóm', ok($r) && count($r['data']['unassigned']) === 4 && $r['data']['studentGroups'] === 2, $r);
$r = P(['action' => 'oppmGvSaveTeams', 'token' => $gv, 'cohortId' => $cid, 'fromGroups' => true]);
check('Lấy 2 nhóm từ trang điểm', ok($r) && $r['data']['teams'] === 2, $r);
$r = P(['action' => 'oppmGvSaveTeams', 'token' => $gv, 'cohortId' => $cid, 'teams' => [['name' => 'A', 'members' => ['9955001', '9955002']], ['name' => 'B', 'members' => ['9955002']]]]);
check('Một MSSV ở hai nhóm bị từ chối', !ok($r) && str_contains($r['message'], '9955002'), $r);
$r = P(['action' => 'oppmGvSaveTeams', 'token' => $gv, 'cohortId' => $cid, 'teams' => [
    ['name' => 'Nhóm 12', 'leader' => '9955002', 'members' => ['9955001', '9955002', '9955003', '1234567']], ['name' => 'Nhóm 13', 'members' => ['9955004']]]]);
check('Nhập tay: trưởng nhóm, báo MSSV không thuộc lớp', ok($r) && $r['data']['unknown'] === ['1234567'], $r);
$t = G(['action' => 'oppmGvTeams', 'token' => $gv, 'cohortId' => $cid]);
$n12 = array_values(array_filter($t['data']['teams'], static fn ($x) => $x['name'] === 'Nhóm 12'))[0] ?? [];
check('Nhóm 12 có 3 người, trưởng nhóm đứng đầu', count($n12['members'] ?? []) === 3 && $n12['members'][0]['mssv'] === '9955002' && $n12['members'][0]['role'] === 'LEADER', $n12);

echo "2) Giao tình huống\n";
$sc = G(['action' => 'oppmGvScenarios', 'token' => $gv, 'cohortId' => $cid]);
$scn = []; foreach ($sc['data']['scenarios'] ?? [] as $x) $scn[$x['code']] = $x['scenarioId'];
check('Có 3 tình huống', count($scn) === 3, $sc);
$r = P(['action' => 'oppmGvSaveAssignment', 'token' => $gv, 'cohortId' => $cid, 'scenarioId' => $scn['SEM-GTN-01'], 'mode' => 'GROUP', 'periodCount' => 4, 'status' => 'OPEN']);
check('Giao tình huống seminar cho nhóm, 4 kỳ', ok($r), $r);
$aid = $r['data']['assignmentId'];
$ai = P(['action' => 'oppmGvSaveAssignment', 'token' => $gv, 'cohortId' => $cid, 'scenarioId' => $scn['THUC-DIA-01'], 'mode' => 'INDIVIDUAL_PRE', 'title' => 'Phiếu cá nhân đầu kỳ', 'periodCount' => 1, 'status' => 'OPEN'])['data']['assignmentId'];

echo "3) Người học: phiếu kỳ 0, cả nhóm cùng sửa\n";
$login = static function (string $mssv, string $name) use ($code): array {
    $r = P(['action' => 'oppmLogin', 'mssv' => $mssv, 'code' => $code]);
    $t = $r['data']['token']; $c = $r['data']['cohortId'];
    $me = G(['action' => 'oppmMe', 'token' => $t, 'cohortId' => $c]);
    P(['action' => 'oppmAccept', 'token' => $t, 'cohortId' => $c, 'agreementId' => $me['data']['agreement']['agreementId'], 'signerName' => $name]);
    return [$t, $c];
};
[$t1, $c1] = $login('9955001', $N[1]); [$t2] = $login('9955002', $N[2]); [$t4] = $login('9955004', $N[4]);
$ps = G(['action' => 'oppmProjects', 'token' => $t1, 'cohortId' => $cid]);
check('Người học thấy 2 dự án (nhóm + cá nhân)', ok($ps) && count($ps['data']['projects']) === 2, $ps);
$gp = array_values(array_filter($ps['data']['projects'], static fn ($x) => $x['mode'] === 'GROUP'))[0];
$pid = $gp['projectId'];
check('Dự án nhóm gắn Nhóm 12, kỳ 0', $gp['team'] === 'Nhóm 12' && $gp['period'] === 0, $gp);
$r = G(['action' => 'oppmProject', 'token' => $t4, 'cohortId' => $cid, 'projectId' => $pid]);
check('SV nhóm khác không mở được dự án Nhóm 12', !ok($r), $r);
$p1 = G(['action' => 'oppmProject', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid]);
check('Mở dự án: 3 thành viên, phiếu trống, 4 tuần', ok($p1) && count($p1['data']['members']) === 3 && $p1['data']['sheet']['content']['tasks'] === [] && $p1['data']['scenario']['weeks'] === 4, $p1);
$mem = array_column($p1['data']['members'], 'learnerId', 'mssv');
$L1 = $mem['9955001']; $L2 = $mem['9955002']; $L3 = $mem['9955003'];
$content = ['project' => ['title' => 'Sụt lún đất ở ĐBSCL'],
    'objectives' => [['id' => 'x1', 'text' => 'Trả lời câu hỏi: tốc độ sụt lún ở ĐBSCL là bao nhiêu cm/năm, dùng ít nhất 5 nguồn tin cậy', 'type' => 'DE_TAI'],
                     ['id' => 'x2', 'text' => 'Cả 3 thành viên đứng tên A ít nhất 1 việc, họp nhóm 1 lần/tuần', 'type' => 'KY_NANG']],
    'tasks' => [
        ['code' => 'T1', 'title' => 'Chọn câu hỏi khoa học', 'objectives' => ['x1'], 'owner' => $L2, 'helpers' => [$L1], 'start' => 1, 'end' => 1, 'planCost' => 4],
        ['code' => 'T2', 'title' => 'Tìm và chấm nguồn', 'objectives' => ['x1'], 'owner' => $L1, 'helpers' => [], 'start' => 1, 'end' => 2, 'planCost' => 12],
        ['code' => 'T3', 'title' => 'Viết nội dung khoa học', 'objectives' => ['x1', 'x2'], 'owner' => $L3, 'helpers' => [$L1, $L2], 'start' => 2, 'end' => 3, 'planCost' => 12],
        ['code' => 'T4', 'title' => 'Thiết kế slide', 'objectives' => ['x2'], 'owner' => $L1, 'helpers' => [$L3], 'start' => 3, 'end' => 4, 'planCost' => 8],
        ['code' => 'T5', 'title' => 'Tập thuyết trình và phản biện', 'objectives' => ['x2'], 'owner' => $L2, 'helpers' => [$L1, $L3], 'start' => 4, 'end' => 4, 'planCost' => 6]],
    'summary' => 'Nhóm làm seminar về sụt lún đất ở ĐBSCL trong bốn tuần, tuần đầu chốt câu hỏi và tìm nguồn, tuần cuối tập thuyết trình.',
    'forecast' => 'Rủi ro lớn nhất là số liệu mâu thuẫn giữa các nguồn; nhóm sẽ chấm nguồn theo C.R.A.A.P và hỏi giảng viên sớm.'];
$base = $p1['data']['sheet']['hash'];
$r = P(['action' => 'oppmSaveSheet', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid, 'content' => $content, 'baseHash' => $base]);
check('SV1 lưu phiếu kỳ 0; mục tiêu đánh số lại O1, O2, việc nối đúng', ok($r) && $r['data']['content']['objectives'][0]['id'] === 'O1' && $r['data']['content']['tasks'][2]['objectives'] === ['O1', 'O2'], $r);
$h1 = $r['data']['hash'];
$r = P(['action' => 'oppmSaveSheet', 'token' => $t2, 'cohortId' => $cid, 'projectId' => $pid, 'content' => $content, 'baseHash' => $base]);
check('SV2 lưu bằng bản cũ → bị chặn, báo tên người vừa lưu', !ok($r) && str_contains($r['message'], $N[1]), $r);
$content['tasks'][3]['end'] = 3;
$r = P(['action' => 'oppmSaveSheet', 'token' => $t2, 'cohortId' => $cid, 'projectId' => $pid, 'content' => $content, 'baseHash' => $h1]);
check('SV2 tải lại rồi lưu được', ok($r), $r);
$h2 = $r['data']['hash'];
$diff = $pdo->query("SELECT DataJSON FROM oppm_activity WHERE ProjectID = " . $pdo->quote($pid) . " AND Verb = 'edited' AND LearnerID = " . $pdo->quote($L2) . ' ORDER BY ActivityID DESC LIMIT 1')->fetchColumn();
check('Nhật ký ghi đúng thay đổi của SV2 (T4: end)', str_contains((string) $diff, '"T4":["end"]'), (string) $diff);
check('Bảng nhiệm vụ đồng bộ 5 việc, T2 do SV1 đứng A', (int) $pdo->query("SELECT COUNT(*) FROM oppm_tasks WHERE ProjectID = " . $pdo->quote($pid) . " AND Status = 'ACTIVE'")->fetchColumn() === 5
      && $pdo->query("SELECT OwnerLearnerID FROM oppm_tasks WHERE ProjectID = " . $pdo->quote($pid) . " AND Code = 'T2'")->fetchColumn() === $L1);
$r = P(['action' => 'oppmSubmitSheet', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid, 'baseHash' => $h1]);
check('Nộp bằng bản cũ → bị chặn', !ok($r));
$r = P(['action' => 'oppmSubmitSheet', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid, 'baseHash' => $h2]);
$sys = $r['data']['sys'] ?? [];
check('Nộp kỳ 0: hệ thống chấm đủ NL1–NL6, phiếu tốt đạt 10', ok($r) && count($sys['nl']) === 6 && $sys['score'] == 10.0, $sys);
$r = P(['action' => 'oppmSaveSheet', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid, 'content' => $content, 'baseHash' => $h2]);
check('Đã nộp thì không sửa được kỳ 0', !ok($r) && str_contains($r['message'], 'đã nộp'), $r);
$bad = $content; $bad['objectives'][1]['text'] = 'Rèn kỹ năng làm việc nhóm'; $bad['tasks'][0]['owner'] = ''; $bad['tasks'][4]['planCost'] = 40;
$chk = oppm_sheet_checks(oppm_clean_sheet($bad, $p1['data']['members'], 4, 0), $p1['data']['members'], oppm_scenario($scn['SEM-GTN-01']), 0, 4, true);
$failNl = [];
foreach ($chk['nl'] as $x) foreach ($x['checks'] as $c) if (!$c['ok']) $failNl[] = $x['code'];
check('Phiếu thiếu con số, thiếu người A, vượt nguồn lực → trừ ở NL1, NL4, NL5', array_values(array_unique($failNl)) === ['NL1', 'NL4', 'NL5'] && $chk['score'] < 10, $failNl);

echo "4) Mở kỳ 1, biến cố, báo cáo\n";
$r = P(['action' => 'oppmGvAdvance', 'token' => $gv, 'assignmentId' => $aid, 'period' => 1]);
check('Mở kỳ 1: biến cố phát cho cả 2 nhóm', ok($r) && $r['data']['eventsReleased'] === 2, $r);
$p1 = G(['action' => 'oppmProject', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid]);
check('Kỳ 1: phiếu chép từ kỳ 0 (5 việc), tóm tắt để trống, có 1 biến cố', $p1['data']['sheet']['period'] === 1 && count($p1['data']['sheet']['content']['tasks']) === 5
      && $p1['data']['sheet']['content']['summary'] === '' && count($p1['data']['events']) === 1, $p1['data']['sheet'] ?? $p1);
$c1x = $p1['data']['sheet']['content'];
foreach ($c1x['tasks'] as &$tk) { $tk['status'] = 'NOT_STARTED'; $tk['actualCost'] = null; $tk['note'] = ''; }
unset($tk);
$c1x['tasks'][0]['status'] = 'DONE'; $c1x['tasks'][0]['actualCost'] = 5;
$c1x['tasks'][1]['status'] = 'ON_TRACK'; $c1x['tasks'][1]['actualCost'] = 6;
$c1x['summary'] = 'Tuần 1 nhóm đã chốt câu hỏi khoa học, đang tìm nguồn; một bạn ốm nên phần tìm tài liệu chậm hai ngày so với kế hoạch.';
$c1x['forecast'] = 'Tuần 2 dồn sức tìm và chấm nguồn, bạn Hai hỗ trợ phần tìm tài liệu thay bạn ốm.';
$r = P(['action' => 'oppmSaveSheet', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid, 'content' => $c1x, 'baseHash' => $p1['data']['sheet']['hash']]);
check('Lưu báo cáo kỳ 1 (trạng thái, thực tế)', ok($r), $r);
check('Trạng thái kỳ 1 ghi vào oppm_task_status', (int) $pdo->query("SELECT COUNT(*) FROM oppm_task_status s JOIN oppm_tasks t ON t.TaskID = s.TaskID WHERE t.ProjectID = " . $pdo->quote($pid) . ' AND s.PeriodNo = 1')->fetchColumn() === 5);
$chk = oppm_sheet_checks($r['data']['content'], $p1['data']['members'], oppm_scenario($scn['SEM-GTN-01']), 1, 4, true);
$nl6 = array_values(array_filter($chk['nl'], static fn ($x) => $x['code'] === 'NL6'))[0];
$color = array_values(array_filter($nl6['checks'], static fn ($c) => str_contains($c['msg'], 'Màu')))[0];
check('Hệ thống thấy màu chưa khớp lịch (T2 kết thúc tuần 2 — đúng; không lỗi) ', $color['ok'], $color);
$c1x['tasks'][1]['end'] = 1;
$chk = oppm_sheet_checks(oppm_clean_sheet($c1x, $p1['data']['members'], 4, 1), $p1['data']['members'], oppm_scenario($scn['SEM-GTN-01']), 1, 4, true);
$nl6 = array_values(array_filter($chk['nl'], static fn ($x) => $x['code'] === 'NL6'))[0];
$color = array_values(array_filter($nl6['checks'], static fn ($c) => str_contains($c['msg'], 'Màu')))[0];
check('Việc quá hạn mà vẫn "đúng tiến độ" → hệ thống báo', !$color['ok'] && str_contains($color['detail'], 'T2'), $color);
$ev = $p1['data']['events'][0];
$r = P(['action' => 'oppmRespondEvent', 'token' => $t2, 'cohortId' => $cid, 'projectId' => $pid, 'eventId' => $ev['eventId'], 'response' => 'Đã biết.']);
check('Phản hồi biến cố quá ngắn bị từ chối', !ok($r));
$r = P(['action' => 'oppmRespondEvent', 'token' => $t2, 'cohortId' => $cid, 'projectId' => $pid, 'eventId' => $ev['eventId'],
        'response' => 'Nhóm chuyển phần tìm tài liệu sang bạn Hai trong 5 ngày, lùi T2 thêm hai ngày và báo màu vàng.', 'actions' => ['phan_lai_viec', 'doi_lich', 'xxx']]);
check('Phản hồi biến cố, lọc hành động lạ', ok($r) && str_contains((string) $pdo->query("SELECT ResponseJSON FROM oppm_events WHERE EventID = " . $pdo->quote($ev['eventId']))->fetchColumn(), 'doi_lich')
      && !str_contains((string) $pdo->query("SELECT ResponseJSON FROM oppm_events WHERE EventID = " . $pdo->quote($ev['eventId']))->fetchColumn(), 'xxx'), $r);

echo "5) Họp nhóm, tự học\n";
$r = P(['action' => 'oppmSaveMeeting', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid, 'heldAt' => date('Y-m-d\TH:i', time() - 3600), 'mode' => 'ONLINE',
        'minutes' => ['muc_tieu' => 'Phân việc tuần 2', 'noi_dung' => 'Bàn về nguồn số liệu sụt lún và chia lại việc do bạn Ba ốm', 'quyet_dinh' => 'Bạn Hai làm T2 cùng bạn Một đến hết tuần 2', 'phan_cong' => 'T2: Một, Hai'],
        'attendance' => [['learnerId' => $L1, 'status' => 'PRESENT', 'contributions' => 4], ['learnerId' => $L2, 'status' => 'LATE', 'contributions' => 2]]]);
check('Ghi biên bản họp (SV3 vắng được tự điền)', ok($r) && (int) $pdo->query("SELECT COUNT(*) FROM oppm_meeting_attendance WHERE MeetingID = " . $pdo->quote($r['data']['meetingId'] ?? '') . " AND Status = 'ABSENT'")->fetchColumn() === 1, $r);
$mid = $r['data']['meetingId'] ?? '';
$r = P(['action' => 'oppmSaveMeeting', 'token' => $t2, 'cohortId' => $cid, 'projectId' => $pid, 'meetingId' => $mid, 'heldAt' => date('Y-m-d\TH:i'), 'minutes' => ['noi_dung' => str_repeat('sửa nội dung ', 10)]]);
check('Người không ghi biên bản không sửa được', !ok($r));
$r = P(['action' => 'oppmConfirmMeeting', 'token' => $t2, 'cohortId' => $cid, 'projectId' => $pid, 'meetingId' => $mid]);
check('Thành viên xác nhận biên bản', ok($r) && $pdo->query("SELECT ConfirmedAt FROM oppm_meeting_attendance WHERE MeetingID = " . $pdo->quote($mid) . ' AND LearnerID = ' . $pdo->quote($L2))->fetchColumn() !== null);
$r = P(['action' => 'oppmSaveMeeting', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid, 'heldAt' => date('Y-m-d\TH:i', time() + 86400), 'minutes' => ['noi_dung' => str_repeat('họp ', 20)]]);
check('Không ghi biên bản cho buổi họp chưa diễn ra', !ok($r));
$r = P(['action' => 'oppmSaveStudy', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid, 'kind' => 'PLAN', 'week' => 1, 'minutes' => 120, 'goal' => 'Đọc ba bài báo về sụt lún và tóm tắt']);
check('Lập kế hoạch tự học tuần 1', ok($r), $r);
P(['action' => 'oppmSaveStudy', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid, 'kind' => 'PLAN', 'week' => 1, 'minutes' => 150, 'goal' => 'Đọc bốn bài báo về sụt lún và tóm tắt']);
check('Kế hoạch tuần ghi lại thì thay bản cũ', (int) $pdo->query("SELECT COUNT(*) FROM oppm_self_study WHERE LearnerID = " . $pdo->quote($L1) . " AND Kind = 'PLAN' AND WeekNo = 1")->fetchColumn() === 1);
$r = P(['action' => 'oppmSaveStudy', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid, 'kind' => 'LOG', 'week' => 1, 'minutes' => 45, 'sourceTitle' => 'Bài báo X', 'learned' => 'ngắn']);
check('Nhật ký tự học thiếu điều học được bị từ chối', !ok($r));
$r = P(['action' => 'oppmSaveStudy', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid, 'kind' => 'LOG', 'week' => 1, 'minutes' => 45, 'sourceTitle' => 'Báo cáo sụt lún ĐBSCL',
        'sourceUrl' => 'https://example.org/bao-cao', 'craap' => ['c' => 3, 'r' => 3, 'a1' => 2, 'a2' => 3, 'p' => 9],
        'learned' => 'Sụt lún chủ yếu do khai thác nước ngầm quá mức, tốc độ ở nhiều nơi cao hơn tốc độ nước biển dâng; áp dụng vào phần cơ sở khoa học.', 'taskCode' => 'T2']);
$row = $pdo->query("SELECT * FROM oppm_self_study WHERE StudyID = " . $pdo->quote($r['data']['studyId'] ?? ''))->fetch();
check('Ghi nhật ký tự học: gắn việc T2, bỏ điểm C.R.A.A.P sai', ok($r) && $row['TaskID'] !== null && !str_contains((string) $row['CraapJSON'], '"p"'), $row ?: $r);
$p2 = G(['action' => 'oppmProject', 'token' => $t2, 'cohortId' => $cid, 'projectId' => $pid]);
check('Thành viên khác thấy tổng tự học của bạn nhưng không thấy chi tiết', count($p2['data']['study']) === 0 && array_sum(array_column($p2['data']['studySummary'], 'done')) === 45, $p2['data']['studySummary'] ?? $p2);

echo "5b) Vòng đời nhiệm vụ: giao, nhận, làm, nộp, kiểm tra, trả lại, duyệt\n";
$TA = static fn (string $tok, array $x) => P(array_merge(['action' => 'oppmTaskAction', 'token' => $tok, 'cohortId' => $cid, 'projectId' => $pid], $x));
$board = static function () use ($t1, $cid, $pid): array { $d = G(['action' => 'oppmProject', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid]); return array_column($d['data']['tasks'], null, 'code'); };
$b = $board();
check('Phiếu giao T2 cho SV1 → sổ tự ghi "giao việc" (từ phiếu), trạng thái chờ nhận', $b['T2']['state'] === 'CHO_NHAN' && $b['T2']['logs'][0]['kind'] === 'ASSIGNED' && $b['T2']['logs'][0]['source'] === 'SHEET', $b['T2'] ?? $b);
$r = $TA($t2, ['taskCode' => 'T2', 'kind' => 'ASSIGN', 'meetingId' => $mid, 'dueAt' => date('Y-m-d\TH:i', time() + 3 * 86400), 'body' => 'Tìm ít nhất 5 nguồn, chấm C.R.A.A.P từng nguồn']);
check('Bổ sung giao việc: gắn cuộc họp số 1, hạn, tiêu chí', ok($r) && ($r['data']['task']['logs'][1]['meeting']['no'] ?? 0) === 1 && $r['data']['task']['state'] === 'CHO_NHAN', $r);
check('Chưa nhận việc thì không nộp được', !ok($TA($t1, ['taskCode' => 'T2', 'kind' => 'SUBMIT', 'body' => str_repeat('kết quả ', 12), 'evidence' => ['https://drive.google.com/x']])));
check('Người không phải A không nhận việc thay', !ok($TA($t2, ['taskCode' => 'T2', 'kind' => 'RECEIVE'])));
$r = $TA($t1, ['taskCode' => 'T2', 'kind' => 'RECEIVE', 'body' => 'Nhận việc tại cuộc họp số 1, đồng ý hạn', 'meetingId' => $mid]);
check('Người A xác nhận nhận việc → đang làm', ok($r) && $r['data']['task']['state'] === 'DANG_LAM', $r);
[$t3] = $login('9955003', $N[3]);
check('SV3 không là A/B của T2 thì không ghi "tôi đã làm gì" cho T2', !ok($TA($t3, ['taskCode' => 'T2', 'kind' => 'WORK', 'body' => str_repeat('làm việc ', 12)])));
$r = $TA($t1, ['taskCode' => 'T2', 'kind' => 'WORK', 'body' => 'Tôi đã tìm được 4 bài báo trên Google Scholar và chấm C.R.A.A.P cho 2 bài', 'evidence' => [['url' => 'https://docs.google.com/a', 'label' => 'Bảng chấm nguồn']]]);
check('Người A ghi "tôi đã làm gì" kèm minh chứng', ok($r));
check('Nộp kết quả không có minh chứng bị từ chối', !ok($TA($t1, ['taskCode' => 'T2', 'kind' => 'SUBMIT', 'body' => str_repeat('kết quả ', 12), 'evidence' => ['khong-phai-link']])));
$r = $TA($t1, ['taskCode' => 'T2', 'kind' => 'SUBMIT', 'body' => 'Nộp bảng 5 nguồn đã chấm C.R.A.A.P, 4 nguồn dùng được, 1 nguồn loại', 'evidence' => ['https://docs.google.com/a'], 'percent' => 90]);
check('Nộp kết quả lần 1 → chờ kiểm tra', ok($r) && $r['data']['task']['state'] === 'CHO_DUYET' && $r['data']['task']['attempt'] === 1, $r);
check('Người nộp không tự kiểm tra', !ok($TA($t1, ['taskCode' => 'T2', 'kind' => 'REVIEW', 'decision' => 'APPROVED', 'percent' => 100, 'body' => str_repeat('tốt ', 12)])));
check('Trả lại mà thiếu yêu cầu sửa, hạn sửa bị từ chối', !ok($TA($t2, ['taskCode' => 'T2', 'kind' => 'REVIEW', 'decision' => 'REVISE', 'percent' => 60, 'body' => str_repeat('chưa đạt ', 12)])));
$r = $TA($t2, ['taskCode' => 'T2', 'kind' => 'REVIEW', 'decision' => 'REVISE', 'percent' => 60, 'body' => 'Đạt: đủ 5 nguồn. Chưa đạt: hai nguồn thiếu năm xuất bản và lý do chấm sơ sài',
               'fixRequest' => 'Bổ sung năm, tác giả và viết lại lý do chấm cho nguồn 2, 4', 'dueAt' => date('Y-m-d\TH:i', time() + 86400)]);
check('Thành viên khác kiểm tra: đạt 60%, trả lại cần sửa', ok($r) && $r['data']['task']['state'] === 'CAN_SUA', $r);
$r = $TA($t1, ['taskCode' => 'T2', 'kind' => 'SUBMIT', 'body' => 'Đã bổ sung năm, tác giả, viết lại lý do chấm cho nguồn 2 và 4 theo yêu cầu', 'evidence' => ['https://docs.google.com/a?v=2'], 'percent' => 100]);
check('Nộp lại → lần 2', ok($r) && $r['data']['task']['attempt'] === 2, $r);
$r = $TA($t2, ['taskCode' => 'T2', 'kind' => 'REVIEW', 'decision' => 'APPROVED', 'percent' => 95, 'body' => 'Đạt yêu cầu: đủ thông tin nguồn, lý do chấm rõ ràng, có thể dùng cho phần cơ sở khoa học']);
check('Duyệt lần 2 (95%) → đã duyệt, hoàn thành ở lần 2', ok($r) && $r['data']['task']['state'] === 'DA_DUYET' && $r['data']['task']['approvedAttempt'] === 2, $r);
check('Đã duyệt thì không nộp thêm', !ok($TA($t1, ['taskCode' => 'T2', 'kind' => 'SUBMIT', 'body' => str_repeat('nộp nữa ', 12), 'evidence' => ['https://x.org/a']])));
$kinds = array_column($board()['T2']['logs'], 'kind');
check('Sổ T2 đủ 8 bước theo thứ tự', $kinds === ['ASSIGNED', 'ASSIGNED', 'RECEIVED', 'WORK', 'SUBMITTED', 'REVIEWED', 'SUBMITTED', 'REVIEWED'], $kinds);
$p1n = G(['action' => 'oppmProject', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid]);
$states = array_column($p1n['data']['tasks'], 'state', 'code');
$cx = $p1n['data']['sheet']['content']; $cx['tasks'][1]['status'] = 'DONE';   // T2 xong (đã duyệt); T1 cũng báo xong nhưng chưa có kết quả duyệt
$chk = oppm_sheet_checks(oppm_clean_sheet($cx, $p1n['data']['members'], 4, 1), $p1n['data']['members'], oppm_scenario($scn['SEM-GTN-01']), 1, 4, true, $states);
$proof = null; foreach ($chk['nl'] as $x) foreach ($x['checks'] as $c) if (str_contains($c['msg'], 'minh chứng')) $proof = $c;
check('Phiếu báo T1 "Xong" khi chưa có kết quả được duyệt → hệ thống báo; T2 đã duyệt thì không', $proof && !$proof['ok'] && str_contains($proof['detail'], 'T1') && !str_contains($proof['detail'], 'T2'), $proof);
$cx['tasks'][1]['owner'] = $L2;
$r = P(['action' => 'oppmSaveSheet', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid, 'content' => $cx, 'baseHash' => $p1n['data']['sheet']['hash']]);
check('Đổi người A trên phiếu → sổ ghi giao lại, chờ người mới nhận', ok($r) && $board()['T2']['state'] === 'CHO_NHAN' && $board()['T2']['ownerName'] === $N[2]);
$acts = $pdo->query("SELECT Verb FROM oppm_activity WHERE ProjectID = " . $pdo->quote($pid) . " AND ObjectType = 'task'")->fetchAll(PDO::FETCH_COLUMN);
check('Nhật ký học tập ghi từng bước của người làm', count(array_intersect(['assigned', 'received', 'worked', 'submitted', 'reviewed'], $acts)) === 5, $acts);

echo "6) Dự án cá nhân, giảng viên xem\n";
$pi = array_values(array_filter($ps['data']['projects'], static fn ($x) => $x['assignmentId'] === $ai))[0]['projectId'];
$r = P(['action' => 'oppmSaveMeeting', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pi, 'heldAt' => date('Y-m-d\TH:i', time() - 60), 'minutes' => ['noi_dung' => str_repeat('họp ', 20)]]);
check('Dự án cá nhân không có biên bản họp', !ok($r));
$r = G(['action' => 'oppmProject', 'token' => $t2, 'cohortId' => $cid, 'projectId' => $pi]);
check('Không mở được dự án cá nhân của bạn khác', !ok($r));
$r = G(['action' => 'oppmGvProjects', 'token' => $gv, 'assignmentId' => $aid]);
$x12 = array_values(array_filter($r['data']['projects'] ?? [], static fn ($x) => $x['name'] === 'Nhóm 12'))[0] ?? [];
check('GV: 2 dự án; Nhóm 12 có phiếu kỳ 0 đã chấm, 1 biến cố đã xử lý, 1 buổi họp, 45 phút tự học',
      count($r['data']['projects'] ?? []) === 2 && $x12['sheets'][0]['status'] === 'SYS_GRADED' && $x12['eventsDone'] === 1 && $x12['meetings'] === 1 && $x12['studyMinutes'] === 45, $x12);
$r = G(['action' => 'oppmGvProject', 'token' => $gv, 'projectId' => $pid]);
check('GV xem dự án: thấy chi tiết tự học của mọi người (1 kế hoạch + 1 nhật ký), ghi audit', ok($r) && count($r['data']['study']) === 2
      && (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE Actor = 'OP2_U1' AND Action = 'oppmGvProject'")->fetchColumn() === 1, $r['data']['study'] ?? $r);
$r = P(['action' => 'oppmGvSaveAssignment', 'token' => $gv, 'cohortId' => $cid, 'assignmentId' => $aid, 'scenarioId' => $scn['THUC-DIA-01'], 'mode' => 'GROUP', 'periodCount' => 4]);
check('Đã có nhóm làm thì không đổi được tình huống', !ok($r));
$r = P(['action' => 'oppmGvAdvance', 'token' => $gv, 'assignmentId' => $aid, 'period' => 9]);
check('Mở kỳ ngoài phạm vi bị từ chối', !ok($r));

echo "7) Lưu trữ cuối kỳ xoá sạch dữ liệu dự án\n";
$cnt = static fn (string $t): int => (int) $pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn();
$before = ['oppm_sheets' => $cnt('oppm_sheets'), 'oppm_meetings' => $cnt('oppm_meetings'), 'oppm_self_study' => $cnt('oppm_self_study'), 'oppm_teams' => $cnt('oppm_teams')];
$dump = oppm_archive_dump('OP2_K1');
check('Gói lưu trữ có phiếu, biên bản, tự học, biến cố, nhóm, sổ nhiệm vụ', count($dump['oppm_task_logs'] ?? []) >= 9 && count($dump['oppm_sheets']) === 2 && count($dump['oppm_meetings']) === 1 && count($dump['oppm_self_study']) === 2
      && count($dump['oppm_events']) === 2 && count($dump['oppm_teams']) === 2, array_map('count', $dump));
$cleanup($pdo);
check('Sau lưu trữ: không còn dòng nào của lớp, không lỗi khoá ngoại',
      $cnt('oppm_sheets') === $before['oppm_sheets'] - 2 && $cnt('oppm_meetings') === $before['oppm_meetings'] - 1 && $cnt('oppm_self_study') === $before['oppm_self_study'] - 2
      && $cnt('oppm_teams') === $before['oppm_teams'] - 2 && (int) $pdo->query("SELECT COUNT(*) FROM oppm_cohorts WHERE ClassID = 'OP2_K1'")->fetchColumn() === 0);

echo "\nKết quả: $pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
