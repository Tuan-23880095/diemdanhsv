<?php
declare(strict_types=1);

/**
 * tools/sim_oppm_pilot.php — Sinh một lớp OPPM MÔ PHỎNG trên CSDL THỬ để xem trước tab "Kiểm định thang" và
 * "Chấm & tổng hợp" khi chưa có lớp thật (docs/09 mục 5). Đi qua đúng API như người dùng thật: Thỏa thuận, bài trắc
 * nghiệm KC1–KC4, phiếu OPPM nhóm 2 kỳ, họp, sổ nhiệm vụ, tự học, biến cố, phiếu cá nhân đầu/cuối kỳ, đánh giá chéo,
 * tự nhìn lại, khảo sát, GV duyệt/chốt, tính điểm. Mỗi người học có "năng lực ẩn" ngẫu nhiên (có hạt giống) chi phối
 * mọi hành vi, nên số liệu có cấu trúc giống thật. KHÔNG phải dữ liệu thật, không dùng cho báo cáo.
 *
 *   php tools/sim_oppm_pilot.php --config=../private/config.test.php [--n=24] [--seed=7] [--clean]
 *
 * Tạo giảng viên sim_gv / mật khẩu demo123 (chỉ CSDL thử), lớp SIM_K1. --clean: chỉ xoá dữ liệu mô phỏng.
 * CLI-ONLY. Từ chối chạy nếu cấu hình có gemini.api_key (dấu hiệu CSDL thật).
 */

if (php_sapi_name() !== 'cli') { http_response_code(403); exit('Chỉ chạy được từ CLI.'); }
$root = dirname(__DIR__);
$opt = ['config' => null, 'n' => 24, 'seed' => 7, 'clean' => false];
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--config=')) $opt['config'] = realpath(substr($a, 9)) ?: null;
    elseif (str_starts_with($a, '--n=')) $opt['n'] = max(6, min(60, (int) substr($a, 4)));
    elseif (str_starts_with($a, '--seed=')) $opt['seed'] = (int) substr($a, 7);
    elseif ($a === '--clean') $opt['clean'] = true;
}
if ($opt['config'] === null) { fwrite(STDERR, "Bắt buộc --config=<file cấu hình CSDL THỬ>.\n"); exit(2); }
$cfg = require $opt['config'];
if (!empty($cfg['gemini']['api_key'])) { fwrite(STDERR, "Cấu hình có gemini.api_key — có vẻ là CSDL thật. Dừng.\n"); exit(2); }

define('API_INPROCESS', true);
putenv('DIEMDANH_CONFIG=' . $opt['config']);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
date_default_timezone_set('Asia/Ho_Chi_Minh');
foreach (['response', 'config', 'db', 'audit', 'ratelimit', 'mailer', 'auth', 'gradeauth', 'roles', 'attendance', 'queries', 'admin', 'grading', 'oppm', 'oppm_project', 'oppm_grade', 'oppm_research', 'actions'] as $lib) {
    if (is_file("$root/api/lib/$lib.php")) require "$root/api/lib/$lib.php";
}

function call(string $m, array $p): array
{
    try { api_dispatch((string) $p['action'], $m, $p); return ['status' => 'error', 'message' => '(không phản hồi)', 'data' => null]; }
    catch (ApiResponse $r) { return json_decode(json_encode($r->payload, JSON_UNESCAPED_UNICODE), true); }
    catch (Throwable $e) { return ['status' => 'error', 'message' => get_class($e) . ': ' . $e->getMessage(), 'data' => null]; }
}
function G(array $p): array { return call('GET', $p); }
function P(array $p): array { $r = call('POST', $p); if (($r['status'] ?? '') !== 'success') fwrite(STDERR, '  (bỏ qua) ' . $p['action'] . ': ' . ($r['message'] ?? '') . "\n"); return $r; }
function rnd(): float { return mt_rand() / mt_getrandmax(); }
function gauss(): float { return sqrt(-2 * log(max(1e-9, rnd()))) * cos(2 * M_PI * rnd()); }
function clampi(float $v, int $lo, int $hi): int { return (int) max($lo, min($hi, round($v))); }
function sigm(float $x): float { return 1 / (1 + exp(-$x)); }

$pdo = db();
$cleanup = static function (PDO $pdo): void {
    foreach ($pdo->query("SELECT CohortID FROM oppm_cohorts WHERE ClassID = 'SIM_K1'")->fetchAll(PDO::FETCH_COLUMN) as $c) {
        db_transaction(static function (PDO $pdo): void { oppm_archive_delete($pdo, 'SIM_K1', static function (string $l, string $sql, array $p) use ($pdo): void { $pdo->prepare($sql)->execute($p); }); });
    }
    $pdo->exec("DELETE FROM oppm_agreement_acceptances WHERE PartyID LIKE 'SIM\\_%'");
    $pdo->exec("DELETE FROM audit_log WHERE Actor LIKE 'SIM\\_%'");
    $pdo->exec("DELETE FROM grades WHERE ClassID = 'SIM_K1'");
    $pdo->exec("DELETE FROM grade_columns WHERE ClassID = 'SIM_K1'");
    foreach (['auth_tokens' => 'SubjectID', 'enrollments' => 'StudentID', 'students' => 'StudentID'] as $t => $col) $pdo->exec("DELETE FROM $t WHERE $col LIKE 'SIM\\_%'");
    $pdo->exec("DELETE FROM classes WHERE ClassID = 'SIM_K1'");
    $pdo->exec("DELETE FROM courses WHERE CourseID = 'SIM_C1'");
    $pdo->exec("DELETE FROM users WHERE UserID = 'SIM_U1'");
    $pdo->exec("DELETE FROM rate_limits WHERE ClientKey = '127.0.0.1' OR ClientKey LIKE 'lrn\\_%'");
};
$cleanup($pdo);
if ($opt['clean']) { echo "Đã xoá dữ liệu mô phỏng.\n"; exit(0); }

mt_srand($opt['seed']);
$ins = static function (string $t, array $row) use ($pdo): void {
    $pdo->prepare("INSERT INTO `$t` (" . implode(',', array_keys($row)) . ') VALUES (:' . implode(',:', array_keys($row)) . ')')->execute($row);
};
$ins('users', ['UserID' => 'SIM_U1', 'Username' => 'sim_gv', 'FullName' => 'Giảng viên mô phỏng', 'PasswordHash' => password_hash('demo123', PASSWORD_DEFAULT), 'Role' => 'LECTURER']);
$ins('courses', ['CourseID' => 'SIM_C1', 'CourseCode' => 'SIM101', 'CourseName' => 'Lớp mô phỏng OPPM (không phải dữ liệu thật)']);
$ins('classes', ['ClassID' => 'SIM_K1', 'CourseID' => 'SIM_C1', 'LecturerID' => 'SIM_U1', 'ClassCode' => 'SIM-01', 'Semester' => '1', 'AcademicYear' => '2026-2027']);
$ho = ['Nguyễn', 'Trần', 'Lê', 'Phạm', 'Hoàng', 'Võ', 'Đặng', 'Bùi', 'Đỗ', 'Hồ', 'Ngô', 'Dương'];
$ten = ['An', 'Bình', 'Chi', 'Dũng', 'Giang', 'Hà', 'Khánh', 'Linh', 'Minh', 'Nam', 'Ngọc', 'Phúc', 'Quân', 'Sơn', 'Thảo', 'Trang', 'Tú', 'Vy'];
$n = $opt['n'];
$S = [];
for ($i = 1; $i <= $n; $i++) {
    $name = $ho[($i * 7) % count($ho)] . ' ' . ['Văn', 'Thị', 'Minh', 'Ngọc'][$i % 4] . ' ' . $ten[($i * 5) % count($ten)];
    $mssv = (string) (9960000 + $i);
    $ins('students', ['StudentID' => "SIM_S$i", 'MSSV' => $mssv, 'FullName' => $name]);
    $ins('enrollments', ['EnrollmentID' => "SIM_E$i", 'StudentID' => "SIM_S$i", 'ClassID' => 'SIM_K1']);
    $S[$i] = ['mssv' => $mssv, 'name' => $name, 'a' => gauss(), 'consent' => rnd() < 0.85];
}
$gv = issue_token('LECTURER', 'SIM_U1', 7200);
$adm = $pdo->query("SELECT UserID FROM users WHERE Role = 'ADMIN' LIMIT 1")->fetchColumn();
if ($adm) P(['action' => 'oppmSeed', 'token' => issue_token('LECTURER', (string) $adm, 600)]);
$me = G(['action' => 'oppmGvMe', 'token' => $gv]);
if (empty($me['data']['commitment'])) { fwrite(STDERR, "Chưa có Cam kết bảo mật: nạp dữ liệu mẫu (oppmSeed) trước.\n"); exit(1); }
P(['action' => 'oppmGvAccept', 'token' => $gv, 'agreementId' => $me['data']['commitment']['agreementId'], 'signerName' => 'Giảng viên mô phỏng']);
$cid = P(['action' => 'oppmGvSaveCohort', 'token' => $gv, 'classId' => 'SIM_K1', 'label' => 'OPPM — lớp mô phỏng'])['data']['cohortId'];
$code = P(['action' => 'oppmGvJoinCode', 'token' => $gv, 'cohortId' => $cid, 'op' => 'create', 'days' => 30])['data']['joinCode'];
echo "Lớp OPPM $cid — mã $code — $n người học\n";

// Nhóm 4 người (nhóm cuối có thể 3–5), trưởng nhóm = người có năng lực cao nhất nhóm
$ids = range(1, $n); shuffle($ids);
$teams = array_chunk($ids, 4);
if (count(end($teams)) < 3 && count($teams) > 1) { $last = array_pop($teams); $teams[count($teams) - 1] = array_merge($teams[count($teams) - 1], $last); }
$spec = [];
foreach ($teams as $k => $mem) {
    usort($mem, static fn ($x, $y) => $S[$y]['a'] <=> $S[$x]['a']);
    $teams[$k] = $mem;
    $spec[] = ['name' => 'Nhóm ' . ($k + 1), 'leader' => $S[$mem[0]]['mssv'], 'members' => array_map(static fn ($i) => $S[$i]['mssv'], $mem)];
}
P(['action' => 'oppmGvSaveTeams', 'token' => $gv, 'cohortId' => $cid, 'teams' => $spec]);

// Bài trắc nghiệm KC1–KC4
$bank = G(['action' => 'oppmGvBank', 'token' => $gv, 'cohortId' => $cid])['data']['exercises'];
$quiz = array_values(array_filter($bank, static fn ($e) => $e['kind'] === 'QUIZ'));
P(['action' => 'oppmGvAssign', 'token' => $gv, 'cohortId' => $cid, 'items' => array_map(static fn ($e) => ['exerciseId' => $e['exerciseId'], 'assigned' => true, 'maxAttempts' => 2, 'scorePolicy' => 'BEST'], $quiz)]);
$sc = []; foreach (G(['action' => 'oppmGvScenarios', 'token' => $gv, 'cohortId' => $cid])['data']['scenarios'] as $x) $sc[$x['code']] = $x['scenarioId'];
$aid = P(['action' => 'oppmGvSaveAssignment', 'token' => $gv, 'cohortId' => $cid, 'scenarioId' => $sc['SEM-GTN-01'], 'mode' => 'GROUP', 'periodCount' => 2, 'status' => 'OPEN'])['data']['assignmentId'];
$apre = P(['action' => 'oppmGvSaveAssignment', 'token' => $gv, 'cohortId' => $cid, 'scenarioId' => $sc['TRUNG-BAY-01'], 'mode' => 'INDIVIDUAL_PRE', 'title' => 'Phiếu cá nhân đầu kỳ', 'periodCount' => 1, 'status' => 'OPEN'])['data']['assignmentId'];
$apost = P(['action' => 'oppmGvSaveAssignment', 'token' => $gv, 'cohortId' => $cid, 'scenarioId' => $sc['TRUNG-BAY-01'], 'mode' => 'INDIVIDUAL_POST', 'title' => 'Phiếu cá nhân cuối kỳ', 'periodCount' => 1, 'status' => 'OPEN'])['data']['assignmentId'];

// Vào lớp, chấp thuận, làm trắc nghiệm
foreach ($S as $i => &$s) {
    $r = P(['action' => 'oppmLogin', 'mssv' => $s['mssv'], 'code' => $code]);
    $s['t'] = $r['data']['token'];
    $m = G(['action' => 'oppmMe', 'token' => $s['t'], 'cohortId' => $cid]);
    P(['action' => 'oppmAccept', 'token' => $s['t'], 'cohortId' => $cid, 'agreementId' => $m['data']['agreement']['agreementId'], 'signerName' => $s['name'], 'researchOptIn' => $s['consent']]);
    $s['lid'] = (string) $pdo->query("SELECT LearnerID FROM oppm_learners WHERE Source = 'SV' AND RefID = 'SIM_S$i'")->fetchColumn();
    foreach ($quiz as $qi => $e) {
        $schema = oppm_exercise_row($e['exerciseId'])['schema'];
        $ans = [];
        foreach ($schema['questions'] as $k => $q) {
            $b = 1.2 - 0.5 * (($k + $qi) % 5);                       // câu dễ/khó khác nhau
            $ans[$q['id']] = rnd() < sigm(1.3 * $s['a'] + $b) ? (int) $q['answer'] : ((int) $q['answer'] + 1) % max(2, count($q['options'] ?? [1, 2]));
        }
        P(['action' => 'oppmSubmit', 'token' => $s['t'], 'cohortId' => $cid, 'exerciseId' => $e['exerciseId'], 'answers' => $ans]);
    }
}
unset($s);
echo "Đã vào lớp và làm trắc nghiệm.\n";

$pt = static fn (string $tok, string $mode, string $asg) => array_values(array_filter(G(['action' => 'oppmProjects', 'token' => $tok, 'cohortId' => $cid])['data']['projects'], static fn ($x) => $x['assignmentId'] === $asg && $x['mode'] === $mode))[0]['projectId'] ?? null;
$sheet = static function (float $q, array $owners, int $weeks): array {
    $good = $q > -0.3;
    $obj = [['id' => 'x1', 'text' => $good ? 'Trả lời câu hỏi khoa học bằng ít nhất 5 nguồn tin cậy trước tuần 2' : 'Tìm hiểu về đề tài và làm seminar', 'type' => 'DE_TAI'],
            ['id' => 'x2', 'text' => 'Mỗi thành viên đứng tên A ít nhất 1 việc, họp nhóm 1 lần/tuần', 'type' => 'KY_NANG']];
    if ($q > 0.6) $obj[] = ['id' => 'x3', 'text' => 'Bài nói 12–15 phút, tập trước 2 lần', 'type' => 'DE_TAI'];
    $tasks = [];
    $titles = ['Chọn câu hỏi khoa học', 'Tìm và chấm nguồn', 'Viết nội dung', 'Thiết kế slide', 'Tập thuyết trình'];
    foreach ($titles as $k => $t) {
        $owner = $owners[$k % count($owners)];
        if (!$good && $k === 4) $owner = '';                          // nhóm yếu bỏ trống người A
        $tasks[] = ['code' => 'T' . ($k + 1), 'title' => $t, 'objectives' => [$k < 3 ? 'x1' : 'x2'], 'owner' => $owner, 'helpers' => [], 'start' => $k < 2 ? 1 : $weeks, 'end' => $k < 1 ? 1 : $weeks, 'planCost' => $good ? 8 : 20];
    }
    return ['project' => ['title' => 'Seminar khoa học'], 'objectives' => $obj, 'tasks' => $tasks,
            'summary' => $q > -0.8 ? 'Nhóm đã chốt câu hỏi và chia việc theo phiếu; tiến độ đúng kế hoạch, cần tập trung vào phần số liệu.' : '',
            'forecast' => $q > 0 ? 'Rủi ro là số liệu mâu thuẫn giữa các nguồn; nhóm sẽ chấm nguồn theo C.R.A.A.P và hỏi giảng viên sớm.' : ''];
};
$submit = static function (string $tok, string $pid, array $content) use ($cid): void {
    $p = G(['action' => 'oppmProject', 'token' => $tok, 'cohortId' => $cid, 'projectId' => $pid]);
    $s = P(['action' => 'oppmSaveSheet', 'token' => $tok, 'cohortId' => $cid, 'projectId' => $pid, 'content' => $content, 'baseHash' => $p['data']['sheet']['hash']]);
    P(['action' => 'oppmSubmitSheet', 'token' => $tok, 'cohortId' => $cid, 'projectId' => $pid, 'baseHash' => $s['data']['hash'] ?? '']);
};
$gvGrade = static function (string $pid, float $q) use ($gv): void {
    $pr = G(['action' => 'oppmGvProject', 'token' => $gv, 'projectId' => $pid])['data'];
    foreach ($pr['sheets'] as $sh) {
        if (!in_array($sh['status'], ['SUBMITTED', 'SYS_GRADED'], true)) continue;
        $sys = array_column($sh['sys']['nl'] ?? [], 'level', 'code');
        $lv = [];
        foreach (array_keys(OPPM_NL) as $k) $lv[$k] = clampi(0.55 * ($sys[$k] ?? 3) + 0.45 * (2.6 + 0.9 * $q) + 0.45 * gauss(), 1, 4);
        P(['action' => 'oppmGvGradeSheet', 'token' => $gv, 'sheetId' => $sh['sheetId'], 'levels' => $lv]);
    }
};

// Dự án nhóm: kỳ 0 → kỳ 1, họp, sổ nhiệm vụ, tự học, biến cố
foreach ($teams as $k => $mem) {
    $q = array_sum(array_map(static fn ($i) => $S[$i]['a'], $mem)) / count($mem);
    $lead = $mem[0]; $tok = $S[$lead]['t'];
    $pid = $pt($tok, 'GROUP', $aid);
    $teams[$k] = ['mem' => $mem, 'q' => $q, 'pid' => $pid];
    $submit($tok, $pid, $sheet($q, array_map(static fn ($i) => $S[$i]['lid'], $mem), 2));
}
P(['action' => 'oppmGvAdvance', 'token' => $gv, 'assignmentId' => $aid, 'period' => 1]);
foreach ($teams as $T) {
    $tok = $S[$T['mem'][0]]['t']; $pid = $T['pid'];
    foreach ([2, 1] as $daysAgo) {
        $att = array_map(static fn ($i) => ['learnerId' => $S[$i]['lid'], 'status' => rnd() < sigm(1.6 + 1.2 * $S[$i]['a']) ? 'PRESENT' : (rnd() < 0.5 ? 'LATE' : 'ABSENT'), 'contributions' => clampi(2 + 1.5 * $S[$i]['a'] + gauss(), 0, 8)], $T['mem']);
        P(['action' => 'oppmSaveMeeting', 'token' => $tok, 'cohortId' => $cid, 'projectId' => $pid, 'heldAt' => date('Y-m-d\TH:i', time() - $daysAgo * 86400), 'mode' => 'ONLINE',
           'minutes' => ['noi_dung' => 'Rà tiến độ các việc trên phiếu và thống nhất cách xử lý số liệu mâu thuẫn', 'quyet_dinh' => 'Giữ lịch, bổ sung một nguồn số liệu chính thức cho phần nội dung'], 'attendance' => $att]);
    }
    $board = G(['action' => 'oppmProject', 'token' => $tok, 'cohortId' => $cid, 'projectId' => $pid])['data'];
    foreach ($board['tasks'] as $t) {
        $own = null; foreach ($T['mem'] as $i) if ($S[$i]['lid'] === $t['owner']) $own = $i;
        if ($own === null || rnd() > sigm(1.0 + 1.5 * $S[$own]['a'])) continue;
        $TA = static fn (int $who, array $x) => P(array_merge(['action' => 'oppmTaskAction', 'token' => $S[$who]['t'], 'cohortId' => $cid, 'projectId' => $pid, 'taskCode' => $t['code']], $x));
        $TA($own, ['kind' => 'RECEIVE', 'body' => 'Nhận việc tại cuộc họp số 1, đồng ý hạn đã ghi']);
        $TA($own, ['kind' => 'WORK', 'body' => 'Tôi đã đọc tài liệu, ghi chú ý chính và làm bản nháp đầu tiên cho việc này']);
        if (rnd() > sigm(0.5 + 1.5 * $S[$own]['a'])) continue;
        $TA($own, ['kind' => 'SUBMIT', 'body' => 'Nộp kết quả việc được giao, đã đối chiếu với tiêu chí trong biên bản họp', 'evidence' => ['https://drive.google.com/file/d/mo-phong'], 'percent' => 90]);
        $rev = null; foreach ($T['mem'] as $i) if ($i !== $own) { $rev = $i; break; }
        if ($rev) $TA($rev, ['kind' => 'REVIEW', 'decision' => 'APPROVED', 'percent' => clampi(80 + 10 * $S[$own]['a'], 50, 100), 'body' => 'Đạt yêu cầu chính, trình bày rõ, có thể dùng cho bài seminar của nhóm']);
    }
    foreach ($board['events'] as $e) if (rnd() < sigm(0.5 + 2 * $T['q'])) {
        $who = $T['mem'][mt_rand(0, count($T['mem']) - 1)];
        P(['action' => 'oppmRespondEvent', 'token' => $S[$who]['t'], 'cohortId' => $cid, 'projectId' => $pid, 'eventId' => $e['eventId'],
           'response' => 'Nhóm phân lại việc cho bạn vắng, dời một mốc nhỏ và báo giảng viên nếu ảnh hưởng ngày báo cáo', 'actions' => ['phan_lai_viec', 'doi_lich']]);
    }
    foreach ($T['mem'] as $i) {
        P(['action' => 'oppmSaveStudy', 'token' => $S[$i]['t'], 'cohortId' => $cid, 'projectId' => $pid, 'kind' => 'PLAN', 'week' => 1, 'minutes' => 120, 'goal' => 'Đọc tài liệu cho phần việc của mình và tóm tắt']);
        $min = clampi(120 * (0.55 + 0.3 * $S[$i]['a'] + 0.15 * gauss()), 0, 180);
        if ($min > 0) P(['action' => 'oppmSaveStudy', 'token' => $S[$i]['t'], 'cohortId' => $cid, 'projectId' => $pid, 'kind' => 'LOG', 'week' => 1, 'minutes' => $min, 'sourceTitle' => 'Bài báo về đề tài',
                         'sourceUrl' => $S[$i]['a'] > -0.5 ? 'https://example.org/bai-bao' : '', 'learned' => 'Hiểu thêm phương pháp đo và cách trình bày số liệu, áp dụng vào phần việc của tôi trên phiếu']);
    }
    $submit($tok, $pid, $sheet($T['q'] + 0.3, array_map(static fn ($i) => $S[$i]['lid'], $T['mem']), 2));
    $gvGrade($pid, $T['q']);
}
echo "Đã chạy dự án nhóm 2 kỳ và duyệt phiếu.\n";

// Phiếu cá nhân đầu kỳ / cuối kỳ (tiến bộ trung bình ~ +0,6 mức)
foreach ($S as $i => $s) {
    foreach ([[$apre, -0.6], [$apost, 0.2]] as [$asg, $shift]) {
        $pid = $pt($s['t'], $asg === $apre ? 'INDIVIDUAL_PRE' : 'INDIVIDUAL_POST', $asg);
        if (!$pid) continue;
        $submit($s['t'], $pid, $sheet($s['a'] + $shift, [$s['lid']], 1));
        $gvGrade($pid, $s['a'] + $shift);
    }
}
echo "Đã duyệt phiếu cá nhân đầu kỳ, cuối kỳ.\n";

// Đánh giá chéo + tự nhìn lại (tự chấm cao hơn thực tế một chút)
P(['action' => 'oppmGvPeerOpen', 'token' => $gv, 'assignmentId' => $aid, 'open' => true]);
$refl = ['lam_duoc' => 'Tôi hoàn thành phần việc được giao đúng hạn và ghi sổ minh chứng đầy đủ cho nhóm',
         'chua_duoc' => 'Tôi chưa cập nhật chi phí thực tế mỗi tuần vì quên ghi giờ tự học vào phiếu nhóm',
         'bai_hoc' => 'Chia việc nhỏ có người chịu trách nhiệm và hạn rõ giúp nhóm theo dõi tiến độ dễ hơn nhiều',
         'lan_sau' => 'Lần sau tôi sẽ ghi giờ làm ngay sau mỗi buổi và nhắc nhóm cập nhật phiếu đúng ngày họp'];
foreach ($teams as $T) foreach ($T['mem'] as $r) {
    if (rnd() < 0.08) continue;                                         // vài người không nộp
    $rev = [];
    foreach ($T['mem'] as $j) {
        $base = 2 + 0.7 * $S[$j]['a'] + ($r === $j ? 0.4 : 0);
        $kn = []; foreach (['KN1', 'KN2', 'KN3', 'KN4'] as $k) $kn[$k] = clampi($base + 0.5 * gauss(), 1, 3);
        if ($j === $T['mem'][0]) $kn['KN5'] = clampi($base + 0.5 * gauss(), 1, 3);
        $rev[] = ['revieweeId' => $S[$j]['lid'], 'kn' => $kn, 'keep' => 'Bạn chuẩn bị kỹ và đúng giờ trong các buổi họp nhóm', 'change' => 'Nên báo sớm hơn khi gặp khó khăn với việc được giao'];
    }
    P(['action' => 'oppmPeerSubmit', 'token' => $S[$r]['t'], 'cohortId' => $cid, 'projectId' => $T['pid'], 'reviews' => $rev, 'reflection' => $refl, 'selfLevel' => clampi(2.8 + 0.6 * $S[$r]['a'] + 0.4 * gauss(), 1, 4)]);
}

// GV chốt KN1, KN2, TD1 gần với gợi ý của hệ thống (để đo đồng thuận hệ thống–GV)
$sk = G(['action' => 'oppmGvSkills', 'token' => $gv, 'assignmentId' => $aid])['data']['rows'];
$items = [];
foreach ($sk as $r) foreach (['KN1', 'KN2', 'TD1'] as $k) if (($r['criteria'][$k]['sources']['sys'] ?? null) !== null)
    $items[] = ['learnerId' => $r['learnerId'], 'code' => $k, 'level' => clampi($r['criteria'][$k]['sources']['sys'] - 0.3 + 0.6 * gauss(), 1, 4)];
P(['action' => 'oppmGvSaveSkills', 'token' => $gv, 'assignmentId' => $aid, 'items' => $items, 'factors' => []]);

// Khảo sát cuối kỳ
P(['action' => 'oppmGvSurveyOpen', 'token' => $gv, 'cohortId' => $cid, 'open' => true]);
$likes = ['Sổ minh chứng giúp nhóm biết rõ ai làm gì', 'Phiếu một trang dễ theo dõi tiến độ', 'Biến cố làm bài tập giống thật hơn'];
$fixes = ['Nên có phiếu mẫu cho kỳ đầu tiên', 'Giao diện trên điện thoại hơi chật', 'Cần hướng dẫn cách chấm đánh giá chéo'];
foreach ($S as $i => $s) {
    if (rnd() < 0.15) continue;
    $u = 3.6 + 0.5 * $s['a'];
    $sus = []; for ($k = 1; $k <= 10; $k++) $sus['S' . $k] = clampi($k % 2 ? $u + 0.6 * gauss() : 6 - $u + 0.6 * gauss(), 1, 5);
    $use = []; foreach (array_keys(OPPM_USE) as $k) $use[$k] = clampi($u + 0.7 * gauss(), 1, 5);
    P(['action' => 'oppmSurveySubmit', 'token' => $s['t'], 'cohortId' => $cid, 'sus' => $sus, 'use' => $use, 'open' => ['O1' => $likes[$i % 3], 'O2' => $fixes[$i % 3], 'O3' => '']]);
}

$res = P(['action' => 'oppmGvComputeResults', 'token' => $gv, 'cohortId' => $cid, 'groupAsgId' => $aid, 'postAsgId' => $apost, 'preAsgId' => $apre]);
$cons = count(array_filter($S, static fn ($s) => $s['consent']));
echo "Xong: tính điểm " . ($res['data']['computed'] ?? 0) . " người; $cons/$n đồng ý nghiên cứu.\n";
echo "Xem: oppm/gv.html — đăng nhập sim_gv / demo123, lớp SIM-01, tab Kiểm định thang. Xoá: thêm --clean.\n";
