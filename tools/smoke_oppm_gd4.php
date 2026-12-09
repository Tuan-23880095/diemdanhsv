<?php
declare(strict_types=1);

/**
 * tools/smoke_oppm_gd4.php — Kiểm thử OPPM giai đoạn 4 (docs/04 mục 49): công thức thống kê (α, kappa trọng số, r, d_z,
 * độ khó/độ phân biệt câu, SUS) đối chiếu số tính độc lập; khảo sát cuối kỳ; bảng kiểm định chỉ dùng người đồng ý
 * nghiên cứu; xuất dữ liệu dạng dài ẩn danh; lưu trữ xoá sạch. CLI-ONLY, CHỈ chạy trên CSDL THỬ.
 *
 *   php tools/smoke_oppm_gd4.php --config=../private/config.test.php
 *
 * Dữ liệu demo tiền tố OP4_ (MSSV 995700x), dọn trước và sau khi chạy.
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
ini_set('error_log', sys_get_temp_dir() . '/diemdanhsv-smoke-oppm4.log');
foreach (['response', 'config', 'db', 'audit', 'ratelimit', 'mailer', 'auth', 'gradeauth', 'roles', 'grading', 'oppm', 'oppm_project', 'oppm_grade', 'oppm_research', 'actions'] as $lib) require $root . '/api/lib/' . $lib . '.php';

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
    foreach ($pdo->query("SELECT CohortID FROM oppm_cohorts WHERE ClassID LIKE 'OP4\\_%'")->fetchAll(PDO::FETCH_COLUMN) as $c) {
        db_transaction(static function (PDO $pdo) use ($c): void {
            $run = static function (string $l, string $sql, array $p) use ($pdo): void { $pdo->prepare($sql)->execute($p); };
            $cls = $pdo->query('SELECT ClassID FROM oppm_cohorts WHERE CohortID = ' . $pdo->quote($c))->fetchColumn();
            oppm_archive_delete($pdo, (string) $cls, $run);
        });
    }
    $pdo->exec("DELETE FROM oppm_agreement_acceptances WHERE PartyID LIKE 'OP4\\_%'");
    $pdo->exec("DELETE FROM audit_log WHERE Actor LIKE 'OP4\\_%' OR TargetID LIKE 'OP4\\_%'");
    $pdo->exec("DELETE FROM student_group_members WHERE ClassID LIKE 'OP4\\_%'");
    $pdo->exec("DELETE FROM student_groups WHERE ClassID LIKE 'OP4\\_%'");
    $pdo->exec("DELETE FROM grades WHERE ClassID LIKE 'OP4\\_%'");
    $pdo->exec("DELETE FROM grade_columns WHERE ClassID LIKE 'OP4\\_%'");
    foreach (['auth_tokens' => 'SubjectID', 'enrollments' => 'StudentID', 'students' => 'StudentID'] as $t => $col) $pdo->exec("DELETE FROM $t WHERE $col LIKE 'OP4\\_%'");
    $pdo->exec("DELETE FROM classes WHERE ClassID LIKE 'OP4\\_%'");
    $pdo->exec("DELETE FROM courses WHERE CourseID LIKE 'OP4\\_%'");
    $pdo->exec("DELETE FROM users WHERE UserID LIKE 'OP4\\_%'");
    $pdo->exec("DELETE FROM rate_limits WHERE ClientKey = '127.0.0.1' OR ClientKey LIKE 'lrn\\_%'");
};
$cleanup($pdo);
$ins = static function (string $t, array $row) use ($pdo): void {
    $pdo->prepare("INSERT INTO `$t` (" . implode(',', array_keys($row)) . ') VALUES (:' . implode(',:', array_keys($row)) . ')')->execute($row);
};
$h = password_hash('x', PASSWORD_DEFAULT);
$ins('users', ['UserID' => 'OP4_ADM', 'Username' => 'op4_admin', 'FullName' => 'Quản trị Bốn', 'PasswordHash' => $h, 'Role' => 'ADMIN']);
$ins('users', ['UserID' => 'OP4_U1', 'Username' => 'op4_gv', 'FullName' => 'Giảng Viên Dự Án', 'PasswordHash' => $h, 'Role' => 'LECTURER']);
$ins('courses', ['CourseID' => 'OP4_C1', 'CourseCode' => 'OP4101', 'CourseName' => 'Môn thử OPPM GĐ4']);
$ins('classes', ['ClassID' => 'OP4_K1', 'CourseID' => 'OP4_C1', 'LecturerID' => 'OP4_U1', 'ClassCode' => 'OP4-01']);
$N = [1 => 'Trịnh Văn An', 2 => 'Hồ Thị Bình', 3 => 'Lâm Văn Cường', 4 => 'Kha Thị Dung', 5 => 'Đào Văn Em'];
foreach ($N as $i => $n) {
    $ins('students', ['StudentID' => "OP4_S$i", 'MSSV' => "995700$i", 'FullName' => $n]);
    $ins('enrollments', ['EnrollmentID' => "OP4_E$i", 'StudentID' => "OP4_S$i", 'ClassID' => 'OP4_K1']);
}
$adm = issue_token('LECTURER', 'OP4_ADM', 3600); $gv = issue_token('LECTURER', 'OP4_U1', 3600);

$near = static fn ($a, $b, float $eps = 0.0005) => $a !== null && abs((float) $a - (float) $b) < $eps;
echo "1) Công thức thống kê (đối chiếu số tính độc lập)\n";
$al = oppm_st_alpha([[2, 3, 3, 4], [1, 2, 2, 2], [3, 3, 4, 4], [4, 4, 4, 3], [2, 2, 3, 3], [1, 1, 2, 1]]);
check('Cronbach α = 0,9348 (6 người × 4 mục)', $near($al['alpha'], 0.934767) && $al['n'] === 6 && $al['k'] === 4, $al);
check('α bỏ dòng thiếu, < 3 dòng đủ thì không tính', oppm_st_alpha([[1, 2], [2, null], [3, 3]]) === null);
$ag = oppm_st_agreement([[1, 1], [2, 2], [3, 4], [4, 4], [2, 3], [3, 3], [4, 2], [1, 2]]);
check('Kappa trọng số bậc hai = 0,6111; khớp đúng 50%, khớp ±1 87,5%', $near($ag['qwk'], 0.611111) && $near($ag['exact'], 0.5) && $near($ag['adjacent'], 0.875), $ag);
check('Hai người chấm giống hệt: kappa = 1', $near(oppm_st_agreement([[1, 1], [2, 2], [3, 3], [4, 4]])['qwk'], 1.0));
check('Pearson r = 0,8', $near(oppm_st_pearson([[1, 2], [2, 1], [3, 4], [4, 3], [5, 5]]), 0.8));
$pp = oppm_st_paired([[5, 6], [6, 7.5], [4, 4.5], [7, 8], [5.5, 7]]);
check('Tiến bộ cặp: d_z = 2,6295; t = 5,8797', $near($pp['dz'], 2.629503) && $near($pp['t'], 5.879747) && $near($pp['meanDiff'], 1.1), $pp);
$it = array_column(oppm_st_items([['q1' => 1, 'q2' => 1, 'q3' => 0], ['q1' => 1, 'q2' => 0, 'q3' => 0], ['q1' => 1, 'q2' => 1, 'q3' => 1], ['q1' => 0, 'q2' => 0, 'q3' => 0], ['q1' => 1, 'q2' => 1, 'q3' => 0]]), null, 'id');
check('Câu trắc nghiệm: p (0,8; 0,6; 0,2), r điểm-hai-chuỗi (0,535; 0,645; 0,375)', $near($it['q1']['p'], 0.8) && $near($it['q1']['rpb'], 0.534522) && $near($it['q2']['rpb'], 0.645497)
      && $near($it['q3']['p'], 0.2) && $near($it['q3']['rpb'], 0.375), $it);
$all5 = []; $all3 = []; for ($i = 1; $i <= 10; $i++) { $all5['S' . $i] = $i % 2 ? 5 : 1; $all3['S' . $i] = 3; }
check('SUS: trả lời tốt nhất = 100, toàn "phân vân" = 50, thiếu câu = không tính', oppm_sus_score($all5) === 100.0 && oppm_sus_score($all3) === 50.0 && oppm_sus_score(['S1' => 3]) === null);
check('Diễn giải SUS: 86 xuất sắc, 72 tốt, 60 tạm được, 40 kém', oppm_sus_label(86) === 'xuất sắc' && oppm_sus_label(72) === 'tốt' && oppm_sus_label(60) === 'tạm được' && oppm_sus_label(40) === 'kém');

echo "2) Lớp thử: 5 SV, 4 đồng ý nghiên cứu\n";
P(['action' => 'oppmSeed', 'token' => $adm]);
$me = G(['action' => 'oppmGvMe', 'token' => $gv]);
P(['action' => 'oppmGvAccept', 'token' => $gv, 'agreementId' => $me['data']['commitment']['agreementId'], 'signerName' => 'Giảng Viên Dự Án']);
$cid = P(['action' => 'oppmGvSaveCohort', 'token' => $gv, 'classId' => 'OP4_K1', 'label' => 'OPPM GĐ4'])['data']['cohortId'];
$code = P(['action' => 'oppmGvJoinCode', 'token' => $gv, 'cohortId' => $cid, 'op' => 'create', 'days' => 30])['data']['joinCode'];
P(['action' => 'oppmGvSaveTeams', 'token' => $gv, 'cohortId' => $cid, 'teams' => [['name' => 'Nhóm A', 'leader' => '9957001', 'members' => ['9957001', '9957002', '9957003']], ['name' => 'Nhóm B', 'leader' => '9957004', 'members' => ['9957004', '9957005']]]]);
$bank = G(['action' => 'oppmGvBank', 'token' => $gv, 'cohortId' => $cid]);
$ex = array_column($bank['data']['exercises'], 'exerciseId', 'code');
P(['action' => 'oppmGvAssign', 'token' => $gv, 'cohortId' => $cid, 'items' => [['exerciseId' => $ex['KC1-B01'], 'assigned' => true, 'maxAttempts' => 2, 'scorePolicy' => 'BEST']]]);
$sc = []; foreach (G(['action' => 'oppmGvScenarios', 'token' => $gv, 'cohortId' => $cid])['data']['scenarios'] as $x) $sc[$x['code']] = $x['scenarioId'];
$aid = P(['action' => 'oppmGvSaveAssignment', 'token' => $gv, 'cohortId' => $cid, 'scenarioId' => $sc['SEM-GTN-01'], 'mode' => 'GROUP', 'periodCount' => 1, 'status' => 'OPEN'])['data']['assignmentId'];
$apre = P(['action' => 'oppmGvSaveAssignment', 'token' => $gv, 'cohortId' => $cid, 'scenarioId' => $sc['TRUNG-BAY-01'], 'mode' => 'INDIVIDUAL_PRE', 'periodCount' => 1, 'status' => 'OPEN'])['data']['assignmentId'];
$apost = P(['action' => 'oppmGvSaveAssignment', 'token' => $gv, 'cohortId' => $cid, 'scenarioId' => $sc['TRUNG-BAY-01'], 'mode' => 'INDIVIDUAL_POST', 'periodCount' => 1, 'status' => 'OPEN'])['data']['assignmentId'];
$T = []; $L = [];
foreach ([1, 2, 3, 4, 5] as $i) {
    $r = P(['action' => 'oppmLogin', 'mssv' => '995700' . $i, 'code' => $code]);
    $T[$i] = $r['data']['token'];
    $m = G(['action' => 'oppmMe', 'token' => $T[$i], 'cohortId' => $cid]);
    P(['action' => 'oppmAccept', 'token' => $T[$i], 'cohortId' => $cid, 'agreementId' => $m['data']['agreement']['agreementId'], 'signerName' => $N[$i], 'researchOptIn' => $i !== 5]);
}
$right = ['q1' => 2, 'q2' => 1, 'q3' => 2, 'q4' => 1, 'q5' => 1, 'q6' => 1];
foreach ([1 => [], 2 => ['q1' => 0], 3 => ['q1' => 0, 'q3' => 0], 4 => ['q1' => 0, 'q2' => 0, 'q3' => 0], 5 => []] as $i => $wrong) {
    P(['action' => 'oppmSubmit', 'token' => $T[$i], 'cohortId' => $cid, 'exerciseId' => $ex['KC1-B01'], 'answers' => array_merge($right, $wrong)]);
}
$content = static fn (array $own) => ['project' => ['title' => 'Sụt lún đất ở ĐBSCL'],
    'objectives' => [['id' => 'x1', 'text' => 'Trả lời câu hỏi: tốc độ sụt lún ở ĐBSCL là bao nhiêu cm/năm, dùng ít nhất 5 nguồn tin cậy', 'type' => 'DE_TAI'],
                     ['id' => 'x2', 'text' => 'Mọi thành viên đứng tên A ít nhất 1 việc, họp nhóm 1 lần/tuần', 'type' => 'KY_NANG']],
    'tasks' => array_map(static fn ($o, $i) => ['code' => 'T' . ($i + 1), 'title' => 'Việc số ' . ($i + 1), 'objectives' => ['x1', 'x2'], 'owner' => $o, 'helpers' => [], 'start' => 1, 'end' => 1, 'planCost' => 5], $own, array_keys($own)),
    'summary' => 'Nhóm làm seminar về sụt lún đất ở ĐBSCL, tuần này chốt câu hỏi, tìm nguồn và làm slide để tập thuyết trình.',
    'forecast' => 'Rủi ro lớn nhất là số liệu mâu thuẫn giữa các nguồn; nhóm sẽ chấm nguồn theo C.R.A.A.P và hỏi giảng viên sớm.'];
$submitSheet = static function (string $tok, string $pid, array $own) use ($cid, $content): void {
    $p = G(['action' => 'oppmProject', 'token' => $tok, 'cohortId' => $cid, 'projectId' => $pid]);
    $s = P(['action' => 'oppmSaveSheet', 'token' => $tok, 'cohortId' => $cid, 'projectId' => $pid, 'content' => $content($own), 'baseHash' => $p['data']['sheet']['hash']]);
    P(['action' => 'oppmSubmitSheet', 'token' => $tok, 'cohortId' => $cid, 'projectId' => $pid, 'baseHash' => $s['data']['hash'] ?? '']);
};
$prj = static function (string $tok, string $mode) use ($cid): string {
    return array_values(array_filter(G(['action' => 'oppmProjects', 'token' => $tok, 'cohortId' => $cid])['data']['projects'], static fn ($x) => $x['mode'] === $mode))[0]['projectId'];
};
$pA = $prj($T[1], 'GROUP'); $pB = $prj($T[4], 'GROUP');
$mA = array_column(G(['action' => 'oppmProject', 'token' => $T[1], 'cohortId' => $cid, 'projectId' => $pA])['data']['members'], 'learnerId', 'mssv');
$mB = array_column(G(['action' => 'oppmProject', 'token' => $T[4], 'cohortId' => $cid, 'projectId' => $pB])['data']['members'], 'learnerId', 'mssv');
foreach ([1, 2, 3] as $i) $L[$i] = $mA['995700' . $i]; foreach ([4, 5] as $i) $L[$i] = $mB['995700' . $i];
$submitSheet($T[1], $pA, [$L[1], $L[2], $L[3]]); $submitSheet($T[4], $pB, [$L[4], $L[5]]);
$grade = static function (string $pid, array $lv) use ($gv): array {
    $sid = G(['action' => 'oppmGvProject', 'token' => $gv, 'projectId' => $pid])['data']['sheets'][0]['sheetId'];
    return P(['action' => 'oppmGvGradeSheet', 'token' => $gv, 'sheetId' => $sid, 'levels' => $lv, 'score' => array_sum($lv) / 6 * 2.5, 'note' => 'Duyệt theo thang, đối chiếu kiểm tra của hệ thống']);
};
$r1 = $grade($pA, ['NL1' => 4, 'NL2' => 4, 'NL3' => 3, 'NL4' => 4, 'NL5' => 3, 'NL6' => 3]);
$r2 = $grade($pB, ['NL1' => 3, 'NL2' => 2, 'NL3' => 3, 'NL4' => 4, 'NL5' => 2, 'NL6' => 3]);
check('Hai phiếu nhóm đã duyệt', ok($r1) && ok($r2), [$r1, $r2]);
foreach ([[$apre, 6], [$apost, 8]] as [$asgId, $base]) foreach ([1, 2, 3, 4] as $i) {
    $pid = array_values(array_filter(G(['action' => 'oppmProjects', 'token' => $T[$i], 'cohortId' => $cid])['data']['projects'], static fn ($x) => $x['assignmentId'] === $asgId))[0]['projectId'] ?? null;
    if (!$pid) continue;
    $submitSheet($T[$i], $pid, [$L[$i]]);
    $lv = min(4, max(1, (int) round(($base + $i % 3) / 2.5)));
    $grade($pid, array_fill_keys(array_keys(OPPM_NL), $lv));
}
P(['action' => 'oppmGvPeerOpen', 'token' => $gv, 'assignmentId' => $aid, 'open' => true]);
$refl = ['lam_duoc' => 'Tôi tìm đủ năm nguồn đúng hạn và chấm điểm từng nguồn cẩn thận theo tiêu chí', 'chua_duoc' => 'Tôi chưa cập nhật chi phí thực tế mỗi tuần vì quên ghi giờ tự học vào phiếu',
         'bai_hoc' => 'Chia việc nhỏ và có hạn rõ giúp cả nhóm theo dõi tiến độ dễ hơn nhiều so với trước', 'lan_sau' => 'Lần sau tôi sẽ ghi giờ làm ngay sau mỗi buổi và nhắc nhóm cập nhật phiếu đúng ngày'];
$peer = static function (int $who, string $pid, array $team, array $lv, int $self) use ($T, $L, $cid, $refl): array {
    $rev = [];
    foreach ($team as $j) { $kn = array_fill_keys(['KN1', 'KN2', 'KN3', 'KN4'], $lv[$j]); if ($j === $team[0]) $kn['KN5'] = 3;
        $rev[] = ['revieweeId' => $L[$j], 'kn' => $kn, 'keep' => 'Bạn luôn đúng giờ và chuẩn bị kỹ trước mỗi buổi họp', 'change' => 'Nên báo sớm hơn khi gặp khó khăn trong việc được giao']; }
    return P(['action' => 'oppmPeerSubmit', 'token' => $T[$who], 'cohortId' => $cid, 'projectId' => $pid, 'reviews' => $rev, 'reflection' => $refl, 'selfLevel' => $self]);
};
$peer(1, $pA, [1, 2, 3], [1 => 3, 2 => 2, 3 => 2], 3); $peer(2, $pA, [1, 2, 3], [1 => 3, 2 => 3, 3 => 2], 3); $peer(3, $pA, [1, 2, 3], [1 => 3, 2 => 2, 3 => 3], 3);
$r = $peer(4, $pB, [4, 5], [4 => 3, 5 => 2], 4);
check('Đánh giá chéo hai nhóm', ok($r), $r);
$res = P(['action' => 'oppmGvComputeResults', 'token' => $gv, 'cohortId' => $cid, 'groupAsgId' => $aid, 'postAsgId' => $apost, 'preAsgId' => $apre]);
check('Tính điểm 5 người', ok($res) && $res['data']['computed'] === 5, $res['data']['notJoined'] ?? $res);

echo "3) Khảo sát cuối kỳ\n";
$S = static fn (int $i) => G(['action' => 'oppmSurvey', 'token' => $T[$i], 'cohortId' => $cid]);
$s = $S(1);
check('Bảng hỏi: 10 câu SUS, 6 câu hữu ích, 3 câu mở; đang đóng', ok($s) && count($s['data']['sus']) === 10 && count($s['data']['use']) === 6 && count($s['data']['open_q']) === 3 && $s['data']['open'] === false, $s);
$sus = static fn (int $odd, int $even) => array_combine(array_map(static fn ($i) => 'S' . $i, range(1, 10)), array_map(static fn ($i) => $i % 2 ? $odd : $even, range(1, 10)));
$use = array_fill_keys(array_keys(OPPM_USE), 4);
$open = ['O1' => 'Sổ minh chứng giúp nhóm biết rõ ai làm gì', 'O2' => 'Nên có thêm ví dụ phiếu mẫu cho kỳ đầu', 'O3' => ''];
$SS = static fn (int $i, array $x) => P(array_merge(['action' => 'oppmSurveySubmit', 'token' => $T[$i], 'cohortId' => $cid], $x));
check('Khảo sát đang đóng thì không nộp được', !ok($SS(1, ['sus' => $sus(5, 1), 'use' => $use, 'open' => $open])));
check('SV không mở được khảo sát', !ok(P(['action' => 'oppmGvSurveyOpen', 'token' => $T[1], 'cohortId' => $cid, 'open' => true])));
$r = P(['action' => 'oppmGvSurveyOpen', 'token' => $gv, 'cohortId' => $cid, 'open' => true]);
check('GV mở khảo sát', ok($r) && $r['data']['surveyOpen'] === true, $r);
check('Thiếu câu SUS bị từ chối', !ok($SS(1, ['sus' => array_slice($sus(5, 1), 0, 9), 'use' => $use, 'open' => $open])));
check('Câu mở quá ngắn bị từ chối', !ok($SS(1, ['sus' => $sus(5, 1), 'use' => $use, 'open' => ['O1' => 'tốt', 'O2' => 'không']])));
check('SV1 nộp (SUS 100)', ok($SS(1, ['sus' => $sus(5, 1), 'use' => $use, 'open' => $open])));
$SS(2, ['sus' => $sus(4, 2), 'use' => $use, 'open' => $open]);           // 75
$SS(3, ['sus' => $sus(3, 3), 'use' => array_fill_keys(array_keys(OPPM_USE), 2), 'open' => $open]); // 50
$SS(5, ['sus' => $sus(1, 5), 'use' => $use, 'open' => $open]);           // 0 — không đồng ý nghiên cứu
$SS(1, ['sus' => $sus(5, 1), 'use' => $use, 'open' => $open]);           // nộp lại: ghi đè
check('Nộp lại thì ghi đè (4 phiếu), điểm SUS lưu đúng', (int) $pdo->query("SELECT COUNT(*) FROM oppm_surveys WHERE CohortID = " . $pdo->quote($cid))->fetchColumn() === 4
      && (float) $pdo->query("SELECT SusScore FROM oppm_surveys WHERE LearnerID = " . $pdo->quote($L[2]))->fetchColumn() === 75.0);
check('Mẫu hiện lại bài đã nộp', ($S(1)['data']['mine']['sus']['S1'] ?? 0) === 5);

echo "4) Bảng kiểm định (chỉ người đồng ý nghiên cứu)\n";
$v = G(['action' => 'oppmGvValidity', 'token' => $gv, 'cohortId' => $cid]);
$st = $v['data']['stats'] ?? [];
check('4/5 người đồng ý; mặc định chọn dự án nhóm', ok($v) && $v['data']['consented'] === 4 && $v['data']['learners'] === 5 && $v['data']['groupAsgId'] === $aid, $v['data'] ?? $v);
check('Khảo sát: n = 3 (bỏ SV5 không đồng ý), SUS trung bình 75 — "tốt"', ($st['survey']['n'] ?? 0) === 3 && $near($st['survey']['susMean'], 75) && $st['survey']['susLabel'] === 'tốt', $st['survey'] ?? null);
check('Mức hữu ích U1: trung bình 3,33; 67% đồng ý', $near($st['survey']['use']['U1']['mean'], 3.333) && $near($st['survey']['use']['U1']['agree'], 0.667), $st['survey']['use']['U1'] ?? null);
check('Câu mở được gom, không kèm tên', count($st['survey']['open']['O1'] ?? []) === 3 && !str_contains(json_encode($st['survey']['open'], JSON_UNESCAPED_UNICODE), $N[1]));
check('Phiếu đã duyệt: 2 nhóm + 4 trước + 4 sau = 10 (phiếu của SV5 không vào)', ($st['sheets']['n'] ?? 0) === 10, $st['sheets']['n'] ?? $st);
check('Đồng thuận hệ thống–GV từng NL có n, khớp đúng, kappa', isset($st['sheets']['agreement']['NL1']['n'], $st['sheets']['agreement']['ALL']['exact']) && $st['sheets']['agreement']['ALL']['n'] === 60, $st['sheets']['agreement']['ALL'] ?? null);
check('α trên NL1–NL6 có giá trị (10 phiếu × 6 mục)', ($st['sheets']['alpha']['n'] ?? 0) === 10 && $st['sheets']['alpha']['k'] === 6, $st['sheets']['alpha'] ?? null);
check('Kỹ năng nhóm: 4 người, α KN có 5 mục, tự đánh giá so với bạn có số liệu', ($st['skills']['n'] ?? 0) === 4 && ($st['skills']['alphaKN']['k'] ?? 0) === 5 && isset($st['skills']['selfPeer']['KN1']['bias']), $st['skills'] ?? null);
check('Hệ số f: 4 người có f tính được', ($st['skills']['f']['n'] ?? 0) === 4, $st['skills']['f'] ?? null);
check('Tiến bộ trước → sau: 4 cặp, có d_z', ($st['results']['prepost']['n'] ?? 0) === 4 && array_key_exists('dz', $st['results']['prepost']), $st['results']['prepost'] ?? null);
check('Tương quan thành phần: ma trận 6×6, đường chéo = 1', count($st['results']['corr'] ?? []) === 6 && $st['results']['corr']['G']['G'] == 1, $st['results']['corr']['G'] ?? null);
$q1 = $st['quiz'][0] ?? [];
$items = array_column($q1['items'] ?? [], null, 'id');
check('Câu trắc nghiệm KC1-B01: 4 người, q1 đúng 1/4 → p 0,25; q4 đúng cả 4 → p 1, gắn cờ "quá dễ"', ($q1['n'] ?? 0) === 4 && $near($items['q1']['p'], 0.25) && $near($items['q4']['p'], 1.0) && in_array('quá dễ', $items['q4']['flags'], true), $q1);
check('Xem bảng kiểm định ghi nhật ký quản trị', (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE Actor = 'OP4_U1' AND Action = 'oppmGvValidity'")->fetchColumn() === 1);
check('Chọn bài giao không phải nhóm bị từ chối', !ok(G(['action' => 'oppmGvValidity', 'token' => $gv, 'cohortId' => $cid, 'groupAsgId' => $apre])));
check('SV không xem được bảng kiểm định', !ok(G(['action' => 'oppmGvValidity', 'token' => $T[1], 'cohortId' => $cid])));

echo "5) Dữ liệu nghiên cứu dạng dài\n";
$x = G(['action' => 'oppmGvExportLong', 'token' => $gv, 'cohortId' => $cid, 'groupAsgId' => $aid]);
$csv = $x['data']['csv'] ?? '';
$lines = explode("\r\n", trim($csv));
check('Có tiêu đề cột, 4 người, nhiều dòng', ok($x) && str_contains($lines[0], 'ma_gia,nhom_gia,loai,tieu_chi,ky,nguon,gia_tri') && $x['data']['learners'] === 4 && count($lines) > 100, ['rows' => $x['data']['rows'] ?? null]);
$raw = $csv;
check('Không có MSSV, họ tên, mã người học thật', !preg_match('/995700\d/', $raw) && !str_contains($raw, $N[1]) && !str_contains($raw, $L[1]) && !str_contains($raw, $L[5]));
$kinds = array_unique(array_map(static fn ($l) => explode(',', $l)[2] ?? '', array_slice($lines, 1)));
check('Đủ loại quan sát: NL theo chế độ, KN, TD, KC_ITEM, KHAO_SAT, THANH_PHAN', !array_diff(['NL_GROUP', 'NL_INDIVIDUAL_PRE', 'NL_INDIVIDUAL_POST', 'KN', 'TD', 'KC_ITEM', 'KHAO_SAT', 'THANH_PHAN'], $kinds), array_values($kinds));
check('Nguồn chấm KN tách SELF / PEER / SYS / FINAL (KN1 không có SYS vì lớp thử chưa họp)', str_contains($raw, ',KN,KN1,,SELF,') && str_contains($raw, ',KN,KN1,,PEER1,')
      && str_contains($raw, ',KN,KN3,,SYS,') && str_contains($raw, ',KN,KN1,,FINAL,') && !str_contains($raw, ',KN,KN1,,SYS,'));
$sus5 = count(array_filter($lines, static fn ($l) => str_contains($l, ',KHAO_SAT,SUS,')));
check('SUS: 3 dòng (người không đồng ý không có mặt)', $sus5 === 3, $sus5);

echo "6) Lưu trữ cuối kỳ\n";
$dump = oppm_archive_dump('OP4_K1');
check('Gói lưu trữ có 4 phiếu khảo sát', count($dump['oppm_surveys'] ?? []) === 4, array_map('count', $dump));
$cleanup($pdo);
check('Sau lưu trữ không còn khảo sát, lớp OPPM', (int) $pdo->query("SELECT COUNT(*) FROM oppm_surveys WHERE CohortID = " . $pdo->quote($cid))->fetchColumn() === 0
      && (int) $pdo->query("SELECT COUNT(*) FROM oppm_cohorts WHERE ClassID = 'OP4_K1'")->fetchColumn() === 0);

echo "\nKết quả: $pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
