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
 * Dữ liệu demo tiền tố OP3_ (MSSV 9955000x), dọn trước và sau khi chạy.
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
ini_set('error_log', sys_get_temp_dir() . '/diemdanhsv-smoke-oppm3.log');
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
    foreach ($pdo->query("SELECT CohortID FROM oppm_cohorts WHERE ClassID LIKE 'OP3\\_%'")->fetchAll(PDO::FETCH_COLUMN) as $c) {
        db_transaction(static function (PDO $pdo) use ($c): void {
            $run = static function (string $l, string $sql, array $p) use ($pdo): void { $pdo->prepare($sql)->execute($p); };
            $cls = $pdo->query('SELECT ClassID FROM oppm_cohorts WHERE CohortID = ' . $pdo->quote($c))->fetchColumn();
            oppm_archive_delete($pdo, (string) $cls, $run);
        });
    }
    $pdo->exec("DELETE FROM oppm_agreement_acceptances WHERE PartyID LIKE 'OP3\\_%'");
    $pdo->exec("DELETE FROM audit_log WHERE Actor LIKE 'OP3\\_%' OR TargetID LIKE 'OP3\\_%'");
    $pdo->exec("DELETE FROM student_group_members WHERE ClassID LIKE 'OP3\\_%'");
    $pdo->exec("DELETE FROM student_groups WHERE ClassID LIKE 'OP3\\_%'");
    $pdo->exec("DELETE FROM grades WHERE ClassID LIKE 'OP3\\_%'");
    $pdo->exec("DELETE FROM grade_columns WHERE ClassID LIKE 'OP3\\_%'");
    foreach (['auth_tokens' => 'SubjectID', 'enrollments' => 'StudentID', 'students' => 'StudentID'] as $t => $col) $pdo->exec("DELETE FROM $t WHERE $col LIKE 'OP3\\_%'");
    $pdo->exec("DELETE FROM classes WHERE ClassID LIKE 'OP3\\_%'");
    $pdo->exec("DELETE FROM courses WHERE CourseID LIKE 'OP3\\_%'");
    $pdo->exec("DELETE FROM users WHERE UserID LIKE 'OP3\\_%'");
    $pdo->exec("DELETE FROM rate_limits WHERE ClientKey = '127.0.0.1' OR ClientKey LIKE 'lrn\\_%'");
};
$cleanup($pdo);
$ins = static function (string $t, array $row) use ($pdo): void {
    $pdo->prepare("INSERT INTO `$t` (" . implode(',', array_keys($row)) . ') VALUES (:' . implode(',:', array_keys($row)) . ')')->execute($row);
};
$h = password_hash('x', PASSWORD_DEFAULT);
$ins('users', ['UserID' => 'OP3_ADM', 'Username' => 'op3_admin', 'FullName' => 'Quản trị Ba', 'PasswordHash' => $h, 'Role' => 'ADMIN']);
$ins('users', ['UserID' => 'OP3_U1', 'Username' => 'op3_gv', 'FullName' => 'Giảng Viên Dự Án', 'PasswordHash' => $h, 'Role' => 'LECTURER']);
$ins('courses', ['CourseID' => 'OP3_C1', 'CourseCode' => 'OP3101', 'CourseName' => 'Môn thử OPPM GĐ3']);
$ins('classes', ['ClassID' => 'OP3_K1', 'CourseID' => 'OP3_C1', 'LecturerID' => 'OP3_U1', 'ClassCode' => 'OP3-01']);
$N = [1 => 'Trịnh Văn An', 2 => 'Hồ Thị Bình', 3 => 'Lâm Văn Cường', 4 => 'Kha Thị Dung', 5 => 'Đào Văn Em'];
foreach ($N as $i => $n) {
    $ins('students', ['StudentID' => "OP3_S$i", 'MSSV' => "995600$i", 'FullName' => $n]);
    $ins('enrollments', ['EnrollmentID' => "OP3_E$i", 'StudentID' => "OP3_S$i", 'ClassID' => 'OP3_K1']);
}
$adm = issue_token('LECTURER', 'OP3_ADM', 3600); $gv = issue_token('LECTURER', 'OP3_U1', 3600);

$EV = ['https://drive.google.com/file/d/minh-chung'];
$words = static fn (string $s) => $s;
echo "1) Lớp, nhóm, giao dự án\n";
P(['action' => 'oppmSeed', 'token' => $adm]);
$me = G(['action' => 'oppmGvMe', 'token' => $gv]);
P(['action' => 'oppmGvAccept', 'token' => $gv, 'agreementId' => $me['data']['commitment']['agreementId'], 'signerName' => 'Giảng Viên Dự Án']);
$cid = P(['action' => 'oppmGvSaveCohort', 'token' => $gv, 'classId' => 'OP3_K1', 'label' => 'OPPM GĐ3'])['data']['cohortId'];
$code = P(['action' => 'oppmGvJoinCode', 'token' => $gv, 'cohortId' => $cid, 'op' => 'create', 'days' => 30])['data']['joinCode'];
$r = P(['action' => 'oppmGvSaveTeams', 'token' => $gv, 'cohortId' => $cid, 'teams' => [['name' => 'Nhóm A', 'leader' => '9956002', 'members' => ['9956002', '9956001', '9956003']], ['name' => 'Nhóm B', 'members' => ['9956004', '9956005']]]]);
check('Chia 2 nhóm, Nhóm A trưởng nhóm là SV2', ok($r) && $r['data']['teams'] === 2, $r);
$sc = []; foreach (G(['action' => 'oppmGvScenarios', 'token' => $gv, 'cohortId' => $cid])['data']['scenarios'] as $x) $sc[$x['code']] = $x['scenarioId'];
$aid = P(['action' => 'oppmGvSaveAssignment', 'token' => $gv, 'cohortId' => $cid, 'scenarioId' => $sc['SEM-GTN-01'], 'mode' => 'GROUP', 'periodCount' => 2, 'status' => 'OPEN'])['data']['assignmentId'];
$apost = P(['action' => 'oppmGvSaveAssignment', 'token' => $gv, 'cohortId' => $cid, 'scenarioId' => $sc['TRUNG-BAY-01'], 'mode' => 'INDIVIDUAL_POST', 'title' => 'Phiếu cá nhân cuối kỳ', 'periodCount' => 1, 'status' => 'OPEN'])['data']['assignmentId'];
check('Giao dự án nhóm (2 kỳ) và phiếu cá nhân cuối kỳ', $aid !== '' && $apost !== '');
$login = static function (string $mssv, string $name, bool $research = false) use ($code): string {
    $r = P(['action' => 'oppmLogin', 'mssv' => $mssv, 'code' => $code]);
    $t = $r['data']['token']; $c = $r['data']['cohortId'];
    $me = G(['action' => 'oppmMe', 'token' => $t, 'cohortId' => $c]);
    P(['action' => 'oppmAccept', 'token' => $t, 'cohortId' => $c, 'agreementId' => $me['data']['agreement']['agreementId'], 'signerName' => $name, 'researchOptIn' => $research]);
    return $t;
};
$t1 = $login('9956001', $N[1], true); $t2 = $login('9956002', $N[2]); $t3 = $login('9956003', $N[3]); $t4 = $login('9956004', $N[4]);
$ps = G(['action' => 'oppmProjects', 'token' => $t1, 'cohortId' => $cid])['data']['projects'];
$pid = array_values(array_filter($ps, static fn ($x) => $x['mode'] === 'GROUP'))[0]['projectId'];
$pind = array_values(array_filter($ps, static fn ($x) => $x['mode'] === 'INDIVIDUAL_POST'))[0]['projectId'];
$p1 = G(['action' => 'oppmProject', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid]);
$mem = array_column($p1['data']['members'], 'learnerId', 'mssv');
$L1 = $mem['9956001']; $L2 = $mem['9956002']; $L3 = $mem['9956003'];
$content = ['project' => ['title' => 'Sụt lún đất ở ĐBSCL'],
    'objectives' => [['id' => 'x1', 'text' => 'Trả lời câu hỏi: tốc độ sụt lún ở ĐBSCL là bao nhiêu cm/năm, dùng ít nhất 5 nguồn tin cậy', 'type' => 'DE_TAI'],
                     ['id' => 'x2', 'text' => 'Cả 3 thành viên đứng tên A ít nhất 1 việc, họp nhóm 1 lần/tuần', 'type' => 'KY_NANG']],
    'tasks' => [['code' => 'T1', 'title' => 'Chọn câu hỏi khoa học', 'objectives' => ['x1'], 'owner' => $L2, 'helpers' => [$L1], 'start' => 1, 'end' => 1, 'planCost' => 6],
                ['code' => 'T2', 'title' => 'Tìm và chấm nguồn', 'objectives' => ['x1'], 'owner' => $L1, 'helpers' => [], 'start' => 1, 'end' => 2, 'planCost' => 12],
                ['code' => 'T3', 'title' => 'Thiết kế slide và tập nói', 'objectives' => ['x2'], 'owner' => $L3, 'helpers' => [$L1], 'start' => 2, 'end' => 2, 'planCost' => 10]],
    'summary' => 'Nhóm làm seminar về sụt lún đất ở ĐBSCL trong hai tuần, tuần đầu chốt câu hỏi và tìm nguồn, tuần sau làm slide và tập nói.',
    'forecast' => 'Rủi ro lớn nhất là số liệu mâu thuẫn giữa các nguồn; nhóm sẽ chấm nguồn theo C.R.A.A.P và hỏi giảng viên sớm.'];
$r = P(['action' => 'oppmSaveSheet', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid, 'content' => $content, 'baseHash' => $p1['data']['sheet']['hash']]);
$r2 = P(['action' => 'oppmSubmitSheet', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid, 'baseHash' => $r['data']['hash'] ?? '']);
check('Nhóm A lưu và nộp phiếu kỳ 0', ok($r) && ok($r2), [$r, $r2]);

echo "2) GV duyệt phiếu theo NL1–NL6\n";
$pg = G(['action' => 'oppmGvProject', 'token' => $gv, 'projectId' => $pid]);
$sheetId = $pg['data']['sheets'][0]['sheetId'] ?? '';
check('Chi tiết dự án có mã phiếu từng kỳ', $sheetId !== '', $pg['data']['sheets'] ?? $pg);
$lv3 = array_fill_keys(['NL1', 'NL2', 'NL3', 'NL4', 'NL5', 'NL6'], 3);
check('Thiếu mức một năng lực bị từ chối', !ok(P(['action' => 'oppmGvGradeSheet', 'token' => $gv, 'sheetId' => $sheetId, 'levels' => array_slice($lv3, 0, 5)])));
$r = P(['action' => 'oppmGvGradeSheet', 'token' => $gv, 'sheetId' => $sheetId, 'levels' => $lv3, 'score' => 9.5]);
check('Điểm lệch mức quy đổi quá 1 mà không nhận xét bị từ chối', !ok($r) && str_contains($r['message'], '7.5'), $r);
$r = P(['action' => 'oppmGvGradeSheet', 'token' => $gv, 'sheetId' => $sheetId, 'levels' => $lv3]);
check('Duyệt mức 3 cả 6 năng lực → 7,5 điểm', ok($r) && abs($r['data']['finalScore'] - 7.5) < 0.001, $r);
$lv = ['NL1' => 4, 'NL2' => 4, 'NL3' => 3, 'NL4' => 4, 'NL5' => 3, 'NL6' => 4];
$r = P(['action' => 'oppmGvGradeSheet', 'token' => $gv, 'sheetId' => $sheetId, 'levels' => $lv, 'score' => 9, 'note' => 'Mục tiêu đo được, phân vai cân bằng, cần cập nhật chi phí thực tế đều hơn']);
check('Duyệt lại: mức mới, điểm 9 có nhận xét', ok($r) && $r['data']['suggested'] === 9.17 && $r['data']['finalScore'] == 9, $r);
$row = $pdo->query('SELECT Status, FinalScore, GradedBy FROM oppm_sheets WHERE SheetID = ' . $pdo->quote($sheetId))->fetch();
check('Phiếu chuyển FINAL, ghi người duyệt; sổ điểm giữ cả hai lần duyệt (12 dòng NL)', $row['Status'] === 'FINAL' && (float) $row['FinalScore'] == 9 && $row['GradedBy'] === 'OP3_U1'
      && (int) $pdo->query("SELECT COUNT(*) FROM oppm_rubric_scores WHERE SheetID = " . $pdo->quote($sheetId) . " AND Source = 'GV'")->fetchColumn() === 12, $row);
$p = G(['action' => 'oppmProject', 'token' => $t3, 'cohortId' => $cid, 'projectId' => $pid]);
check('Người học thấy mức GV duyệt mới nhất (NL3 = 3, NL1 = 4)', ($p['data']['sheets'][0]['gvLevels']['NL3'] ?? 0) === 3 && ($p['data']['sheets'][0]['gvLevels']['NL1'] ?? 0) === 4, $p['data']['sheets'][0] ?? $p);

echo "3) Nhật ký làm căn cứ: họp, nhiệm vụ, tự học\n";
$m = P(['action' => 'oppmSaveMeeting', 'token' => $t2, 'cohortId' => $cid, 'projectId' => $pid, 'heldAt' => date('Y-m-d\TH:i', time() - 7200), 'mode' => 'ONLINE',
        'minutes' => ['noi_dung' => 'Chốt câu hỏi khoa học và chia việc tìm nguồn theo phiếu kỳ 0', 'quyet_dinh' => 'An tìm nguồn, Bình chọn câu hỏi, Cường làm slide'],
        'attendance' => [['learnerId' => $L1, 'status' => 'PRESENT', 'contributions' => 3], ['learnerId' => $L2, 'status' => 'PRESENT', 'contributions' => 4], ['learnerId' => $L3, 'status' => 'ABSENT']]]);
check('Biên bản họp: SV3 vắng', ok($m), $m);
$TA = static fn (string $tok, array $x) => P(array_merge(['action' => 'oppmTaskAction', 'token' => $tok, 'cohortId' => $cid, 'projectId' => $pid], $x));
$TA($t1, ['taskCode' => 'T2', 'kind' => 'RECEIVE', 'body' => 'Nhận việc ở cuộc họp số 1']);
$TA($t1, ['taskCode' => 'T2', 'kind' => 'SUBMIT', 'body' => 'Nộp bảng 5 nguồn có số liệu sụt lún, đã chấm C.R.A.A.P từng nguồn', 'evidence' => $EV, 'percent' => 100]);
$r = $TA($t2, ['taskCode' => 'T2', 'kind' => 'REVIEW', 'decision' => 'APPROVED', 'percent' => 95, 'body' => 'Đủ năm nguồn, lý do chấm rõ ràng, dùng được cho phần cơ sở khoa học']);
check('T2 của SV1 được duyệt', ok($r) && $r['data']['task']['state'] === 'DA_DUYET', $r);
P(['action' => 'oppmSaveStudy', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid, 'kind' => 'PLAN', 'week' => 1, 'minutes' => 60, 'goal' => 'Đọc hai bài báo về sụt lún và tóm tắt']);
$r = P(['action' => 'oppmSaveStudy', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pid, 'kind' => 'LOG', 'week' => 1, 'minutes' => 60, 'sourceTitle' => 'Báo cáo sụt lún ĐBSCL',
        'sourceUrl' => 'https://example.org/bao-cao', 'learned' => 'Sụt lún chủ yếu do khai thác nước ngầm quá mức, tốc độ ở nhiều nơi cao hơn tốc độ nước biển dâng.']);
check('SV1 tự học đủ 60/60 phút', ok($r), $r);

echo "4) Đánh giá chéo (WebPA) và tự nhìn lại\n";
$PF = static fn (string $tok) => G(['action' => 'oppmPeerForm', 'token' => $tok, 'cohortId' => $cid, 'projectId' => $pid]);
$f = $PF($t1);
check('Mẫu đánh giá chéo: chưa mở, 3 thành viên, 4 câu tự nhìn lại', ok($f) && $f['data']['open'] === false && count($f['data']['members']) === 3 && count($f['data']['questions']) === 4, $f);
$refl = ['lam_duoc' => 'Tôi tìm đủ năm nguồn đúng hạn và chấm điểm từng nguồn cẩn thận theo tiêu chí',
         'chua_duoc' => 'Tôi chưa cập nhật chi phí thực tế mỗi tuần vì quên ghi giờ tự học vào phiếu',
         'bai_hoc' => 'Chia việc nhỏ và có hạn rõ giúp cả nhóm theo dõi tiến độ dễ hơn nhiều so với trước',
         'lan_sau' => 'Lần sau tôi sẽ ghi giờ làm ngay sau mỗi buổi và nhắc nhóm cập nhật phiếu đúng ngày'];
$rev = static function (array $levels) use ($L1, $L2, $L3): array {
    $out = [];
    foreach ([$L1, $L2, $L3] as $l) {
        $kn = array_fill_keys(['KN1', 'KN2', 'KN3', 'KN4'], $levels[$l]);
        if ($l === $L2) $kn['KN5'] = 3;
        $out[] = ['revieweeId' => $l, 'kn' => $kn, 'keep' => 'Bạn luôn đúng giờ và chuẩn bị kỹ trước mỗi buổi họp', 'change' => 'Nên báo sớm hơn khi gặp khó khăn trong việc được giao'];
    }
    return $out;
};
$good = [$L1 => 3, $L2 => 3, $L3 => 1];
$PS = static fn (string $tok, array $x) => P(array_merge(['action' => 'oppmPeerSubmit', 'token' => $tok, 'cohortId' => $cid, 'projectId' => $pid], $x));
check('Chưa mở thì không nộp được', !ok($PS($t1, ['reviews' => $rev($good), 'reflection' => $refl, 'selfLevel' => 3])));
check('SV không mở được đánh giá chéo thay GV', !ok(P(['action' => 'oppmGvPeerOpen', 'token' => $t1, 'assignmentId' => $aid, 'open' => true])));
$r = P(['action' => 'oppmGvPeerOpen', 'token' => $gv, 'assignmentId' => $aid, 'open' => true]);
check('GV mở đánh giá chéo', ok($r) && $r['data']['peerOpen'] === true, $r);
$sk0 = G(['action' => 'oppmGvSkills', 'token' => $gv, 'assignmentId' => $aid]);
$row0 = array_column($sk0['data']['rows'] ?? [], null, 'learnerId');
check('Chưa ai nộp: f = 1 cho mọi người', ok($sk0) && $row0[$L1]['f'] == 1 && $row0[$L3]['f'] == 1, $sk0);
check('Thiếu một thành viên bị từ chối', !ok($PS($t1, ['reviews' => array_slice($rev($good), 0, 2), 'reflection' => $refl, 'selfLevel' => 3])));
$bad = $rev($good); unset($bad[1]['kn']['KN5']);
check('Nhóm trưởng phải được chấm KN5', !ok($PS($t1, ['reviews' => $bad, 'reflection' => $refl, 'selfLevel' => 3])));
$bad = $rev($good); $bad[2]['change'] = 'cố lên';
check('Lời khuyên dưới 5 chữ bị từ chối', !ok($PS($t1, ['reviews' => $bad, 'reflection' => $refl, 'selfLevel' => 3])));
check('Tự nhìn lại quá ngắn bị từ chối', !ok($PS($t1, ['reviews' => $rev($good), 'reflection' => ['lam_duoc' => 'tốt'] + $refl, 'selfLevel' => 3])));
check('Thiếu tự xếp mức bị từ chối', !ok($PS($t1, ['reviews' => $rev($good), 'reflection' => $refl])));
$r = $PS($t1, ['reviews' => $rev($good), 'reflection' => $refl, 'selfLevel' => 3]);
check('SV1 nộp đánh giá 3 người + tự nhìn lại', ok($r) && $r['data']['saved'] === 3, $r);
$role = $pdo->query("SELECT ReviewerRole FROM oppm_peer_reviews WHERE ReviewerID = " . $pdo->quote($L2) . " LIMIT 1")->fetchColumn();
$PS($t2, ['reviews' => $rev($good), 'reflection' => $refl, 'selfLevel' => 4]);
$PS($t3, ['reviews' => $rev([$L1 => 2, $L2 => 3, $L3 => 1]), 'reflection' => $refl, 'selfLevel' => 2]);
$PS($t3, ['reviews' => $rev($good), 'reflection' => $refl, 'selfLevel' => 2]);   // sửa lại: ghi đè, không nhân đôi
check('Nộp lại thì ghi đè (9 dòng đánh giá, 3 bản tự nhìn lại)', (int) $pdo->query("SELECT COUNT(*) FROM oppm_peer_reviews WHERE AssignmentID = " . $pdo->quote($aid))->fetchColumn() === 9
      && (int) $pdo->query("SELECT COUNT(*) FROM oppm_reflections WHERE AssignmentID = " . $pdo->quote($aid))->fetchColumn() === 3);
check('Vai người chấm: nhóm trưởng ghi LEADER, tự chấm ghi SELF', $pdo->query("SELECT ReviewerRole FROM oppm_peer_reviews WHERE ReviewerID = " . $pdo->quote($L2) . " AND RevieweeID = " . $pdo->quote($L1))->fetchColumn() === 'LEADER'
      && $pdo->query("SELECT ReviewerRole FROM oppm_peer_reviews WHERE ReviewerID = " . $pdo->quote($L1) . " AND RevieweeID = " . $pdo->quote($L1))->fetchColumn() === 'SELF');
$f = $PF($t1);
check('Mẫu hiện lại bài đã nộp của chính mình', count($f['data']['mine']) === 3 && $f['data']['reflection']['selfLevel'] === 3, $f['data']['mine'] ?? $f);
$r = P(['action' => 'oppmPeerSubmit', 'token' => $t4, 'cohortId' => $cid, 'projectId' => $pid, 'reviews' => []]);
check('SV nhóm khác không đánh giá được Nhóm A', !ok($r));

echo "5) Bảng KN/TD: hệ số f, gợi ý từ nhật ký\n";
$sk = G(['action' => 'oppmGvSkills', 'token' => $gv, 'assignmentId' => $aid]);
$R = array_column($sk['data']['rows'] ?? [], null, 'learnerId');
// mỗi người chấm: An 16, Bình 16, Cường 4 → tổng 36; f(An) = 16/36×3×3/3 = 1,333 → 1,1; f(Cường) = 4/36×3 = 0,333 → 0,8
check('f theo WebPA: An 1,333 → giới hạn 1,1; Cường 0,333 → 0,8', abs(($R[$L1]['fRaw'] ?? 0) - 1.333) < 0.001 && $R[$L1]['f'] === 1.1 && abs($R[$L3]['fRaw'] - 0.333) < 0.001 && $R[$L3]['f'] === 0.8, $R[$L1] ?? $sk);
check('KN5 chỉ có ở nhóm trưởng', isset($R[$L2]['criteria']['KN5']) && !isset($R[$L1]['criteria']['KN5']));
check('KN1 hệ thống: An có mặt 100% → 4, Cường vắng → 1', $R[$L1]['criteria']['KN1']['sources']['sys'] === 4 && $R[$L3]['criteria']['KN1']['sources']['sys'] === 1, $R[$L3]['criteria']['KN1'] ?? null);
check('KN2 hệ thống: An 1/1 việc duyệt → 4, Cường 0/1 → 1', $R[$L1]['criteria']['KN2']['sources']['sys'] === 4 && $R[$L3]['criteria']['KN2']['sources']['sys'] === 1, $R[$L1]['criteria']['KN2'] ?? null);
check('KN6: An tự học 60/60 phút → hệ thống 4; tự xếp 3 (tự nhìn lại) → gợi ý 3,5', $R[$L1]['criteria']['KN6']['sources']['sys'] === 4 && $R[$L1]['criteria']['KN6']['sources']['self'] == 3 && $R[$L1]['criteria']['KN6']['suggested'] == 3.5, $R[$L1]['criteria']['KN6'] ?? null);
check('KN1 của Cường: trung bình cắt (tự 1, bạn 1 và 1, hệ thống 1) = 1', $R[$L3]['criteria']['KN1']['suggested'] == 1, $R[$L3]['criteria']['KN1'] ?? null);
check('KN1 của An: 4 nguồn (tự 4, bạn 4, 4, hệ thống 4) = 4; có căn cứ', $R[$L1]['criteria']['KN1']['suggested'] == 4 && str_contains($R[$L1]['criteria']['KN1']['evidence'], '100%'), $R[$L1]['criteria']['KN1']);
check('TD3: đã nộp đánh giá chéo và tự nhìn lại', str_contains($R[$L1]['criteria']['TD3']['evidence'], 'đã nộp đánh giá chéo') && $R[$L1]['criteria']['TD3']['sources']['sys'] >= 3, $R[$L1]['criteria']['TD3']);
check('Chưa chốt: mức cuối = mức gợi ý làm tròn; K, T có điểm', $R[$L1]['criteria']['KN1']['gv'] === null && $R[$L1]['criteria']['KN1']['final'] == 4 && $R[$L1]['k'] !== null && $R[$L1]['t'] !== null, $R[$L1]['k'] ?? null);
check('Xem bảng kỹ năng có ghi nhật ký quản trị', (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE Actor = 'OP3_U1' AND Action = 'oppmGvSkills'")->fetchColumn() === 2);
check('f sửa tay ngoài 0,5–1,5 bị từ chối', !ok(P(['action' => 'oppmGvSaveSkills', 'token' => $gv, 'assignmentId' => $aid, 'factors' => [['learnerId' => $L3, 'f' => 2]]])));
$save = ['action' => 'oppmGvSaveSkills', 'token' => $gv, 'assignmentId' => $aid,
         'items' => [['learnerId' => $L3, 'code' => 'KN1', 'level' => 2, 'note' => 'Vắng có báo trước, đã bù bằng ghi chú'], ['learnerId' => $L3, 'code' => 'TD1', 'level' => 9],
                     ['learnerId' => $L1, 'code' => 'KN5', 'level' => 3], ['learnerId' => 'LRN_KHONG_CO', 'code' => 'KN1', 'level' => 3]],
         'factors' => [['learnerId' => $L3, 'f' => 0.9]]];
$r = P($save);
check('GV chốt mức: chỉ nhận mức hợp lệ của thành viên (KN5 ghi cho người không phải trưởng nhóm vẫn bỏ qua ở bảng)', ok($r) && $r['data']['written'] === 2 && $r['data']['factors'] === 1, $r);
$r = P($save);
check('Lưu lại y nguyên không sinh dòng mới', ok($r) && $r['data']['written'] === 0, $r);
$R = array_column(G(['action' => 'oppmGvSkills', 'token' => $gv, 'assignmentId' => $aid])['data']['rows'], null, 'learnerId');
check('Bảng nhận mức GV (KN1 Cường = 2) và f sửa tay 0,9', $R[$L3]['criteria']['KN1']['gv'] === 2 && $R[$L3]['criteria']['KN1']['final'] === 2 && $R[$L3]['fOverride'] === 0.9, $R[$L3]['criteria']['KN1']);

echo "6) Phiếu cá nhân cuối kỳ, tổng hợp điểm\n";
$pi = G(['action' => 'oppmProject', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pind]);
$ci = $content; $ci['tasks'] = [['code' => 'T1', 'title' => 'Lên ý tưởng trưng bày', 'objectives' => ['x1', 'x2'], 'owner' => $L1, 'helpers' => [], 'start' => 1, 'end' => 1, 'planCost' => 500]];
$si = P(['action' => 'oppmSaveSheet', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pind, 'content' => $ci, 'baseHash' => $pi['data']['sheet']['hash']]);
P(['action' => 'oppmSubmitSheet', 'token' => $t1, 'cohortId' => $cid, 'projectId' => $pind, 'baseHash' => $si['data']['hash'] ?? '']);
$sid2 = G(['action' => 'oppmGvProject', 'token' => $gv, 'projectId' => $pind])['data']['sheets'][0]['sheetId'];
$r = P(['action' => 'oppmGvGradeSheet', 'token' => $gv, 'sheetId' => $sid2, 'levels' => array_fill_keys(array_keys($lv3), 4)]);
check('Duyệt phiếu cá nhân cuối kỳ: mức 4 → 10', ok($r) && $r['data']['finalScore'] == 10, $r);
check('Thiếu dự án nhóm thì không tính', !ok(P(['action' => 'oppmGvComputeResults', 'token' => $gv, 'cohortId' => $cid])));
check('Chọn sai chế độ (cá nhân vào ô nhóm) bị từ chối', !ok(P(['action' => 'oppmGvComputeResults', 'token' => $gv, 'cohortId' => $cid, 'groupAsgId' => $apost])));
$res = P(['action' => 'oppmGvComputeResults', 'token' => $gv, 'cohortId' => $cid, 'groupAsgId' => $aid, 'postAsgId' => $apost]);
$RS = array_column($res['data']['rows'] ?? [], null, 'learnerId');
check('Tính điểm cho 4 người đã chấp thuận; Em (xếp nhóm nhưng chưa vào lớp OPPM) không tính, được liệt kê', ok($res) && $res['data']['computed'] === 4
      && $res['data']['notJoined'] === ['9956005 ' . $N[5]] && count($res['data']['rows']) === 4, $res['data']['notJoined'] ?? $res);
$x = $RS[$L1];
$expect = round(0.35 * min(10, 9 * 1.1) + 0.20 * 10 + 0.15 * 0 + 0.15 * $x['K'] + 0.15 * $x['T'], 2);
check('An: G 9 × f 1,1 = 9,9; I 10; C thiếu (chưa giao bài KC) → đúng công thức', $x['G'] == 9 && $x['f'] === 1.1 && $x['I'] == 10 && $x['C'] === null && abs($x['final'] - $expect) < 0.01
      && in_array('basic', $x['detail']['missing'], true), ['got' => $x['final'], 'expect' => $expect, 'detail' => $x['detail']['parts'] ?? null]);
$y = $RS[$L3];
$expect3 = round(0.35 * min(10, 9 * 0.9) + 0.15 * $y['K'] + 0.15 * $y['T'], 2);
check('Cường: dùng f sửa tay 0,9 (f tính được 0,8 vẫn lưu), thiếu I', $y['f'] === 0.8 && $y['fOverride'] === 0.9 && abs($y['final'] - $expect3) < 0.01 && in_array('individual', $y['detail']['missing'], true), $y);
check('Kết quả ghi bài giao và tỉ trọng đã dùng', ($res['data']['source']['group'] ?? '') === $aid && ($res['data']['source']['weights']['group'] ?? 0) === 35, $res['data']['source'] ?? null);
$z = $RS[$mem['9956004'] ?? ''] ?? array_values(array_filter($res['data']['rows'], static fn ($q) => $q['mssv'] === '9956004'))[0];
check('Dung (Nhóm B, chưa có phiếu duyệt): G trống, vẫn có dòng', $z['G'] === null && in_array('group', $z['detail']['missing'], true), $z);
$mr = G(['action' => 'oppmMyResult', 'token' => $t1, 'cohortId' => $cid]);
check('Chưa đẩy điểm: người học chưa thấy kết quả', ok($mr) && $mr['data']['published'] === false, $mr);

echo "7) Đẩy điểm vào sổ điểm, người học xem kết quả\n";
check('Thiếu tên cột bị từ chối', !ok(P(['action' => 'oppmGvPublish', 'token' => $gv, 'cohortId' => $cid, 'columnName' => '', 'weight' => 20])));
$pdo->prepare("INSERT INTO grade_columns (GradeColumnID, ClassID, Name, Weight, CloMode) VALUES ('OP3_GCD', 'OP3_K1', 'Cột CLO trực tiếp', 10, 'DIRECT')")->execute();
check('Không đẩy vào cột đang nhập theo CLO trực tiếp', !ok(P(['action' => 'oppmGvPublish', 'token' => $gv, 'cohortId' => $cid, 'columnName' => 'Cột CLO trực tiếp', 'weight' => 20])));
$r = P(['action' => 'oppmGvPublish', 'token' => $gv, 'cohortId' => $cid, 'columnName' => 'OPPM — Kỹ năng & quản lý dự án', 'weight' => 20]);
check('Đẩy 4 điểm vào cột mới 20%', ok($r) && $r['data']['written'] === 4 && $r['data']['created'] === true, $r);
$g1 = $pdo->query("SELECT Score FROM grades WHERE StudentID = 'OP3_S1' AND GradeColumnID = " . $pdo->quote($r['data']['columnId']))->fetchColumn();
check('Sổ điểm của An đúng điểm cuối', abs((float) $g1 - $x['final']) < 0.01, $g1);
$r2 = P(['action' => 'oppmGvPublish', 'token' => $gv, 'cohortId' => $cid, 'columnName' => 'OPPM — Kỹ năng & quản lý dự án', 'weight' => 20]);
check('Đẩy lại không tạo cột thứ hai', ok($r2) && $r2['data']['created'] === false && (int) $pdo->query("SELECT COUNT(*) FROM grade_columns WHERE ClassID = 'OP3_K1'")->fetchColumn() === 2, $r2);
$mr = G(['action' => 'oppmMyResult', 'token' => $t1, 'cohortId' => $cid]);
check('An thấy kết quả: điểm cuối, thành phần, f', ok($mr) && $mr['data']['published'] === true && abs($mr['data']['final'] - $x['final']) < 0.01 && $mr['data']['f'] === 1.1 && $mr['data']['G'] == 9, $mr);
$fb = $mr['data']['feedback'] ?? [];
$raw = json_encode($fb, JSON_UNESCAPED_UNICODE);
check('An nhận 2 lời khen/khuyên của bạn (không kèm tên, không có tự đánh giá)', count($fb) === 2 && !str_contains($raw, $N[2]) && !str_contains($raw, 'reviewer'), $fb);
$mr3 = G(['action' => 'oppmMyResult', 'token' => $t3, 'cohortId' => $cid]);
check('Cường thấy f 0,9 (GV sửa)', ($mr3['data']['f'] ?? 0) === 0.9, $mr3);

echo "8) CSV ẩn danh cho nghiên cứu\n";
$r = G(['action' => 'oppmGvExport', 'token' => $gv, 'cohortId' => $cid]);
$csv = $r['data']['csv'] ?? '';
check('Chỉ người đồng ý nghiên cứu (1/5), không có MSSV, tên', ok($r) && $r['data']['rows'] === 1 && $r['data']['skippedNoConsent'] === 4 && !str_contains($csv, '9956001') && !str_contains($csv, 'An'), $r['data'] ?? $r);
check('CSV có cột thành phần và KN/TD', str_contains($csv, 'ma_gia,G,f,I,Pre,C,K,T,Diem_cuoi') && count(explode("\r\n", trim($csv))) === 2);
check('Xuất CSV ghi nhật ký quản trị', (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE Actor = 'OP3_U1' AND Action = 'oppmGvExport'")->fetchColumn() === 1);
check('SV không gọi được hàm của GV', !ok(G(['action' => 'oppmGvResults', 'token' => $t1, 'cohortId' => $cid])));

echo "9) Lưu trữ cuối kỳ xoá sạch\n";
$dump = oppm_archive_dump('OP3_K1');
check('Gói lưu trữ có đánh giá chéo (9), tự nhìn lại (3), kết quả (4), điểm GV', count($dump['oppm_peer_reviews']) === 9 && count($dump['oppm_reflections']) === 3 && count($dump['oppm_results']) === 4
      && count($dump['oppm_rubric_scores']) >= 18, array_map('count', $dump));
$cleanup($pdo);
check('Sau lưu trữ không còn dữ liệu của lớp', (int) $pdo->query("SELECT COUNT(*) FROM oppm_cohorts WHERE ClassID = 'OP3_K1'")->fetchColumn() === 0
      && (int) $pdo->query("SELECT COUNT(*) FROM grade_columns WHERE ClassID = 'OP3_K1'")->fetchColumn() === 0);

echo "\nKết quả: $pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
