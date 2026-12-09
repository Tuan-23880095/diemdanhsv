<?php
/**
 * api/lib/khtd.php — Module "Phiếu học tập online" cho thực tập Khoa học Trái đất (khtd/).
 *
 * Luồng:
 *  1. GV đăng nhập (token LECTURER) → khtdSeedWorksheets(classId) tạo 6 phiếu mặc định cho lớp;
 *     mở phiên điểm danh như bình thường (openAttendance) để có mã 4 ký tự.
 *  2. SV: khtdLogin(mssv, code) — mã 4 ký tự của phiên điểm danh đang OPEN → token Kind 'KHTD' (3 giờ).
 *     Dự phòng: token GRADE (mã gửi qua email, verifyGradeCode) cũng được chấp nhận.
 *  3. SV: khtdListWorksheets → khtdGetWorksheet → khtdSaveDraft (tự lưu) → khtdSubmit (một lần).
 *  4. khtdSubmit gọi Gemini chấm theo rubric trong SchemaJSON → lưu AiScore/AiJSON → trả phiếu báo điểm cho trang web
 *     (KHÔNG gửi email từ 24/10/2026). Không có key Gemini thì chỉ lưu SUBMITTED. SV chỉ thấy cách gọi "hệ thống chấm điểm".
 *  5. GV: khtdLecturerList(classId) → khtdLecturerGrade(submissionId, finalScore, note, sendEmail)
 *     → khtdExportCsv(classId) để dán vào bảng điểm.
 *
 * Cấu hình thêm trong ../private/config.php:
 *   'gemini' => ['api_key' => '...', 'model' => 'gemini-2.0-flash'],
 *   'app' => ['rate_limits' => ['khtd_login_ip' => ['limit'=>60,'window_sec'=>600]]] (tuỳ chọn)
 */

require_once __DIR__ . '/khtd_kb.php';
require_once __DIR__ . '/khtd_exam.php';
require_once __DIR__ . '/chd.php';
require_once __DIR__ . '/dkv.php';
require_once __DIR__ . '/td.php';
require_once __DIR__ . '/gtn.php';
require_once __DIR__ . '/khtd_giamsat.php';
require_once __DIR__ . '/khtd_thi.php';   // giờ thi: chờ, cộng giờ, thu bài (mục 39c)
require_once __DIR__ . '/khtd_ontap.php';

const KHTD_TOKEN_TTL = 3 * 3600;

/* ------------------------------------------------------------------ */
/* Xác thực sinh viên                                                  */
/* ------------------------------------------------------------------ */

/**
 * Kết quả chấm trước khi trả cho SINH VIÊN (trang web): bỏ phần chỉ GV xem (nguy cơ, phản biện, tên model)
 * và các câu nhắc tới AI / Gemini / trí tuệ nhân tạo trong nhận xét — sinh viên chỉ thấy "hệ thống chấm điểm".
 */
function khtd_ai_for_student(?array $ai): ?array
{
    if (!is_array($ai)) return null;
    unset($ai['ai_risk'], $ai['phan_bien'], $ai['model']);
    return dkv_loc_ai_ket_qua($ai);
}

/** Chấp nhận token Kind KHTD (làm phiếu trên lớp) hoặc GRADE (chế độ ôn tập ở nhà, mục 40). Trả về studentId, mssv, fullName, email, review. */
function khtd_require_student(string $token): array
{
    $token = trim($token);
    $msg = 'Phiên làm phiếu đã hết hạn. Vui lòng đăng nhập lại bằng MSSV và mã của buổi học.';
    if ($token === '') throw new RuntimeException($msg);
    $stmt = db()->prepare(
        "SELECT s.StudentID, s.MSSV, s.FullName, s.Email, t.Kind FROM auth_tokens t " .
        "JOIN students s ON s.StudentID = t.SubjectID " .
        "WHERE t.Token = :token AND t.Kind IN ('KHTD','GRADE') AND t.ExpiresAt > NOW() LIMIT 1"
    );
    $stmt->execute(['token' => $token]);
    $row = $stmt->fetch();
    if (!$row) throw new RuntimeException($msg);
    return ['studentId' => (string) $row['StudentID'], 'mssv' => (string) $row['MSSV'],
            'fullName' => (string) $row['FullName'], 'email' => (string) ($row['Email'] ?? ''),
            'review' => $row['Kind'] === 'GRADE'];
}

/** SV phải ghi danh lớp của phiếu. */
function khtd_assert_enrolled(string $studentId, string $classId): void
{
    $stmt = db()->prepare("SELECT 1 FROM enrollments WHERE StudentID = :s AND ClassID = :c AND Status = 'ACTIVE' LIMIT 1");
    $stmt->execute(['s' => $studentId, 'c' => $classId]);
    if (!$stmt->fetch()) throw new RuntimeException('Bạn không có trong danh sách lớp của phiếu này.');
}

/** POST khtdLogin {mssv, code} — mã 4 ký tự của phiên điểm danh đang mở. */
function action_khtd_login(array $params): void
{
    $ip = rate_limit_client_ip();
    rate_limit_guard('khtd_login_ip', $ip);
    $mssv = trim((string) ($params['mssv'] ?? ''));
    $code = strtoupper(trim((string) ($params['code'] ?? '')));
    if (!preg_match('/^[A-Z0-9]{4}$/', $code)) {
        rate_limit_record('khtd_login_ip', $ip);
        api_fail('Mã buổi học phải gồm 4 ký tự.'); return;
    }
    $stmt = db()->prepare(
        "SELECT k.*, se.ClassID FROM attendance_keys k JOIN sessions se ON se.SessionID = k.SessionID " .
        "WHERE k.Code = :code AND k.Status = 'OPEN' AND k.EndTime > NOW() ORDER BY k.CreatedAt DESC LIMIT 1"
    );
    $stmt->execute(['code' => $code]);
    $key = $stmt->fetch();
    if (!$key) {
        rate_limit_record('khtd_login_ip', $ip);
        api_fail('Mã không đúng hoặc buổi học chưa mở. Hỏi giảng viên mã của buổi hôm nay.'); return;
    }
    $who = identify_student($mssv, (string) $key['ClassID']);
    if (!$who['ok']) {
        rate_limit_record('khtd_login_ip', $ip);
        api_fail($who['reason']); return;
    }
    $st = $who['student'];
    $token = issue_token('KHTD', (string) $st['StudentID'], KHTD_TOKEN_TTL);
    log_audit((string) $st['StudentID'], 'STUDENT', 'khtdLogin', 'class', (string) $key['ClassID'], ['sessionId' => $key['SessionID']]);
    api_ok(['token' => $token, 'fullName' => $st['FullName'], 'mssv' => $st['MSSV'],
            'email' => $st['Email'] ?? '', 'classId' => $key['ClassID'], 'sessionId' => $key['SessionID'],
            'expiresIn' => KHTD_TOKEN_TTL]);
}

/* ------------------------------------------------------------------ */
/* Phiếu                                                                */
/* ------------------------------------------------------------------ */

function khtd_worksheet(string $id): array
{
    $stmt = db()->prepare('SELECT * FROM khtd_worksheets WHERE WorksheetID = :id LIMIT 1');
    $stmt->execute(['id' => $id]);
    $ws = $stmt->fetch();
    if (!$ws) throw new RuntimeException('Không tìm thấy phiếu.');
    $ws['schema'] = khtd_schema_normalize(json_decode((string) $ws['SchemaJSON'], true) ?: []);
    return $ws;
}

function khtd_is_open(array $ws): bool
{
    if ($ws['Status'] !== 'OPEN') return false;
    $now = db_now();
    if ($ws['OpenAt'] && $now < $ws['OpenAt']) return false;
    if ($ws['CloseAt'] && $now > $ws['CloseAt']) return false;
    return true;
}

/* ------------------------------------------------------------------ */
/* Nhiều lần làm (migration 007, docs/04 mục 28)                        */
/*  - khtd_worksheets.MaxAttempts: 1 = nộp một lần (mặc định), 0 = không */
/*    giới hạn; ScorePolicy: BEST (điểm cao nhất) | LAST (lần cuối).     */
/*  - Mỗi lần làm là một dòng khtd_submissions (AttemptNo 1, 2, …).       */
/*  - khtd_extra_attempts: lượt GV cấp thêm cho từng SV (bấm nhầm nộp).   */
/* ------------------------------------------------------------------ */

const KHTD_MAX_ATTEMPTS_CAP = 20;   // trần MaxAttempts và trần lượt cấp thêm

/** Điểm của một lần làm: điểm GV duyệt nếu có, không thì điểm AI; DRAFT/chưa chấm → null. */
function khtd_attempt_score(array $row): ?float
{
    if (($row['Status'] ?? 'DRAFT') === 'DRAFT') return null;
    if (isset($row['FinalScore']) && $row['FinalScore'] !== null) return (float) $row['FinalScore'];
    if (isset($row['AiScore']) && $row['AiScore'] !== null) return (float) $row['AiScore'];
    return null;
}

/**
 * Tổng hợp các lần làm của MỘT sinh viên cho MỘT phiếu.
 * $ws cần MaxAttempts, ScorePolicy, Status, OpenAt, CloseAt; $rows là các dòng khtd_submissions
 * (cần AttemptNo, Status, AiScore, FinalScore), thứ tự bất kỳ; $extra = lượt GV cấp thêm.
 *
 * @return array{latest:?array, used:int, allowed:?int, remaining:?int, counted:?array, countedNo:?int,
 *               score:?float, policy:string, maxAttempts:int, extra:int, canRetake:bool, rows:array}
 *         allowed/remaining = null nghĩa là không giới hạn.
 */
function khtd_attempt_summary(array $ws, array $rows, int $extra = 0): array
{
    usort($rows, static fn ($a, $b) => (int) $a['AttemptNo'] <=> (int) $b['AttemptNo']);
    $submitted = array_values(array_filter($rows, static fn ($r) => $r['Status'] !== 'DRAFT'));
    $max = (int) ($ws['MaxAttempts'] ?? 1);
    $policy = ($ws['ScorePolicy'] ?? 'BEST') === 'LAST' ? 'LAST' : 'BEST';
    $allowed = $max === 0 ? null : $max + $extra;
    $used = count($submitted);
    $counted = null; $score = null;
    if ($policy === 'LAST') {
        if ($submitted) { $counted = $submitted[count($submitted) - 1]; $score = khtd_attempt_score($counted); }
    } else {
        foreach ($submitted as $r) {            // điểm cao nhất; bằng nhau giữ lần sớm hơn
            $sc = khtd_attempt_score($r);
            if ($counted === null || ($sc !== null && ($score === null || $sc > $score))) { $counted = $r; $score = $sc; }
        }
    }
    $latest = $rows ? $rows[count($rows) - 1] : null;
    $remaining = $allowed === null ? null : max(0, $allowed - $used);
    $canRetake = $latest !== null && $latest['Status'] !== 'DRAFT' && ($remaining === null || $remaining > 0)
        && (int) $latest['AttemptNo'] < 255 && khtd_is_open($ws);
    return ['latest' => $latest, 'used' => $used, 'allowed' => $allowed, 'remaining' => $remaining,
            'counted' => $counted, 'countedNo' => $counted ? (int) $counted['AttemptNo'] : null, 'score' => $score,
            'policy' => $policy, 'maxAttempts' => $max, 'extra' => $extra, 'canRetake' => $canRetake, 'rows' => $rows];
}

/** Các lần làm của SV cho phiếu (không kèm AnswersJSON/AiJSON). */
function khtd_student_attempts(string $worksheetId, string $studentId): array
{
    $stmt = db()->prepare('SELECT SubmissionID, AttemptNo, Status, SubmittedAt, AiScore, FinalScore FROM khtd_submissions WHERE WorksheetID = :w AND StudentID = :s ORDER BY AttemptNo');
    $stmt->execute(['w' => $worksheetId, 's' => $studentId]);
    return $stmt->fetchAll();
}

function khtd_extra_attempts(string $worksheetId, string $studentId): int
{
    $stmt = db()->prepare('SELECT Extra FROM khtd_extra_attempts WHERE WorksheetID = :w AND StudentID = :s LIMIT 1');
    $stmt->execute(['w' => $worksheetId, 's' => $studentId]);
    return (int) ($stmt->fetchColumn() ?: 0);
}

/** Tóm tắt gọn để trả cho trình duyệt (SV hoặc GV). */
function khtd_attempt_public(array $sum): array
{
    return ['used' => $sum['used'], 'allowed' => $sum['allowed'], 'remaining' => $sum['remaining'],
            'maxAttempts' => $sum['maxAttempts'], 'extra' => $sum['extra'], 'policy' => $sum['policy'],
            'countedNo' => $sum['countedNo'], 'score' => $sum['score'], 'canRetake' => $sum['canRetake'],
            'currentNo' => $sum['latest'] ? (int) $sum['latest']['AttemptNo'] : null,
            'attempts' => array_map(static fn ($r) => ['no' => (int) $r['AttemptNo'], 'status' => $r['Status'],
                'submittedAt' => $r['SubmittedAt'], 'score' => khtd_attempt_score($r),
                'final' => isset($r['FinalScore']) && $r['FinalScore'] !== null,
                'counted' => $sum['countedNo'] !== null && (int) $r['AttemptNo'] === $sum['countedNo']], $sum['rows'])];
}

/** Một dòng mô tả lần nộp cho email kết quả (rỗng khi phiếu chỉ cho nộp một lần). */
function khtd_attempt_mail_line(array $sum, int $attemptNo): string
{
    if ($sum['allowed'] === 1) return '';
    $of = $sum['allowed'] === null ? '' : '/' . $sum['allowed'];
    $rule = $sum['policy'] === 'LAST' ? 'điểm LẦN NỘP CUỐI' : 'điểm CAO NHẤT trong các lần';
    $line = '• Lần nộp: ' . $attemptNo . $of . ' — điểm phiếu được tính theo ' . $rule;
    if ($sum['score'] !== null) $line .= ' (hiện tại: ' . number_format($sum['score'], 2) . '/10, lần ' . $sum['countedNo'] . ')';
    return $line . '.';
}

/** GET khtdListWorksheets {token} — phiếu của các lớp SV đang ghi danh + trạng thái bài làm (nhiều lần). */
function action_khtd_list_worksheets(array $params): void
{
    $me = khtd_require_student((string) ($params['token'] ?? ''));
    $stmt = db()->prepare(
        "SELECT w.WorksheetID, w.ClassID, c.ClassCode, co.CourseCode, co.CourseName, w.No, w.Title, w.Status, w.OpenAt, w.CloseAt, w.MaxAttempts, w.ScorePolicy, w.SchemaJSON " .
        "FROM khtd_worksheets w JOIN classes c ON c.ClassID = w.ClassID LEFT JOIN courses co ON co.CourseID = c.CourseID " .
        "JOIN enrollments e ON e.ClassID = w.ClassID AND e.StudentID = :sid AND e.Status = 'ACTIVE' " .
        "WHERE w.Status <> 'HIDDEN' ORDER BY c.ClassCode, w.No"
    );
    $stmt->execute(['sid' => $me['studentId']]);
    $list = $stmt->fetchAll();

    $subs = db()->prepare('SELECT SubmissionID, WorksheetID, AttemptNo, Status, SubmittedAt, AiScore, FinalScore, AiJSON FROM khtd_submissions WHERE StudentID = :s');
    $subs->execute(['s' => $me['studentId']]);
    $bySheet = [];
    foreach ($subs->fetchAll() as $r) $bySheet[$r['WorksheetID']][] = $r;
    $ext = db()->prepare('SELECT WorksheetID, Extra FROM khtd_extra_attempts WHERE StudentID = :s');
    $ext->execute(['s' => $me['studentId']]);
    $extra = [];
    foreach ($ext->fetchAll() as $r) $extra[$r['WorksheetID']] = (int) $r['Extra'];

    $forecast = ['practice' => [], 'describe' => ['samples' => 0, 'sum' => 0.0, 'perfect' => 0, 'sheets' => []]];
    foreach ($list as &$w) {
        $sum = khtd_attempt_summary($w, $bySheet[$w['WorksheetID']] ?? [], $extra[$w['WorksheetID']] ?? 0);
        $latest = $sum['latest']; $counted = $sum['counted'];
        // Giữ các khoá cũ (SubStatus = lần mới nhất; điểm = lần được tính) để trang cũ trong bộ đệm vẫn hiển thị đúng.
        $w['SubStatus'] = $latest['Status'] ?? null;
        $w['SubmittedAt'] = $counted['SubmittedAt'] ?? ($latest['SubmittedAt'] ?? null);
        $w['AiScore'] = $counted['AiScore'] ?? null;
        $w['FinalScore'] = $counted['FinalScore'] ?? null;
        $w['attempt'] = khtd_attempt_public($sum);
        unset($w['attempt']['attempts']);
        // Dự báo điểm bài thi nhận diện mẫu (ĐG1.1): luyện thi (phiếu có bấm giờ) + bảng mô tả mẫu của phiếu 1–6.
        $sc = json_decode((string) $w['SchemaJSON'], true) ?: [];
        unset($w['SchemaJSON']);
        if (khtd_an_diem($sc)) { $w['AiScore'] = null; $w['FinalScore'] = null; $w['attempt']['score'] = null; $w['AnDiem'] = true; }
        $w['IsExam'] = khtd_is_exam($sc);
        $w['IsOnTap'] = khtd_is_ontap($sc);
        $w['ReviewOnly'] = $me['review'] && !$w['IsOnTap'];   // ôn tập ở nhà: phiếu trên lớp chỉ xem lại
        if ($w['ReviewOnly']) $w['attempt']['canRetake'] = false;
        if ($w['IsExam']) {
            $p = khtd_practice_summary($sc, $bySheet[$w['WorksheetID']] ?? []);
            unset($p['attitude']);
            $forecast['practice'][] = ['no' => (int) $w['No'], 'title' => $w['Title']] + $p;
        } elseif ($counted && ($counted['Status'] ?? '') !== 'DRAFT') {
            $ans = db()->prepare('SELECT AnswersJSON FROM khtd_submissions WHERE SubmissionID = :id');
            $ans->execute(['id' => $counted['SubmissionID']]);
            $f = khtd_exam_forecast($sc, json_decode((string) $ans->fetchColumn(), true) ?: []);
            if ($f) { $forecast['describe']['samples'] += $f['samples']; $forecast['describe']['sum'] += $f['score10'] * $f['samples'] / 10; $forecast['describe']['perfect'] += $f['perfect']; $forecast['describe']['sheets'][] = (int) $w['No']; }
        }
    }
    unset($w);
    $d = &$forecast['describe'];
    $d['score10'] = $d['samples'] ? round($d['sum'] / $d['samples'] * 10 * 4) / 4 : null;
    unset($d['sum'], $d);
    foreach ($bySheet as &$rs) foreach ($rs as &$r) unset($r['AiJSON']);
    unset($rs, $r);
    api_ok(['student' => $me, 'worksheets' => $list, 'examForecast' => $forecast]);
}

/** GET khtdGetWorksheet {token, worksheetId} — cấu trúc phiếu (bỏ rubric/đáp án) + bài làm lần mới nhất + lịch sử các lần. */
function action_khtd_get_worksheet(array $params): void
{
    $me = khtd_require_student((string) ($params['token'] ?? ''));
    $ws = khtd_worksheet((string) ($params['worksheetId'] ?? ''));
    khtd_assert_enrolled($me['studentId'], (string) $ws['ClassID']);
    if (!khtd_may_guard($me, $ws, $params)) return;   // một MSSV — một máy (mục 39d)
    $schema = $ws['schema'];
    unset($schema['answer_hints'], $schema['answer_key'], $schema['reference']);   // không lộ đáp án cho SV
    $isExam = khtd_is_exam($ws['schema']);
    if ($isExam) unset($schema['exam']['key']);                                      // đáp án bộ mẫu chỉ GV xem
    $sum = khtd_attempt_summary($ws, khtd_student_attempts($ws['WorksheetID'], $me['studentId']), khtd_extra_attempts($ws['WorksheetID'], $me['studentId']));
    $sub = null;
    if ($sum['latest']) {
        $stmt = db()->prepare('SELECT SubmissionID, AttemptNo, AnswersJSON, Status, SubmittedAt, AiScore, AiJSON, FinalScore, FinalNote FROM khtd_submissions WHERE SubmissionID = :id LIMIT 1');
        $stmt->execute(['id' => $sum['latest']['SubmissionID']]);
        $sub = $stmt->fetch() ?: null;
    }
    if ($sub) {
        $sub['answers'] = json_decode((string) $sub['AnswersJSON'], true) ?: new stdClass();
        $sub['ai'] = $sub['AiJSON'] ? json_decode((string) $sub['AiJSON'], true) : null;
        if (is_array($sub['ai']) && !isset($sub['ai']['criteria'])) $sub['ai'] = null;   // bản ghi lỗi, không phải kết quả chấm
        // Bảng đối chiếu có ĐÁP ÁN: chỉ trả khi GV đã duyệt VÀ SV không còn làm lại được
        // (nếu không, SV nộp bừa để đọc đáp án rồi làm lại).
        // Phiếu luyện thi: SV được xem ngay dữ liệu chuẩn của mẫu mình đã gọi tên (mục đích học, điểm không vào tổng).
        if (is_array($sub['ai']) && !$isExam && !khtd_is_ontap($ws['schema']) && !($sub['Status'] === 'FINAL' && !$sum['canRetake'])) {
            unset($sub['ai']['doi_chieu']);
        }
        $sub['ai'] = khtd_ai_for_student(is_array($sub['ai']) ? $sub['ai'] : null);           // bỏ phần chỉ GV xem + lọc thuật ngữ
        $ansArr = json_decode((string) $sub['AnswersJSON'], true) ?: [];
        unset($sub['AnswersJSON'], $sub['AiJSON']);
    }
    $more = [];
    if ($isExam) {
        $cfg = khtd_exam_cfg($ws['schema']);
        $mine = db()->prepare('SELECT AttemptNo, Status, SubmittedAt, AiScore, FinalScore, AiJSON FROM khtd_submissions WHERE WorksheetID = :w AND StudentID = :s');
        $mine->execute(['w' => $ws['WorksheetID'], 's' => $me['studentId']]);
        $prac = khtd_practice_summary($ws['schema'], $mine->fetchAll());
        unset($prac['attitude']);                                  // xếp mức thái độ: chỉ GV xem
        $more['exam'] = ['secPerSample' => $cfg['secPerSample'], 'maxSamples' => $cfg['maxSamples'], 'graceSec' => $cfg['graceSec'],
                         'clock' => ($sub && $sub['Status'] === 'DRAFT') ? khtd_exam_clock($ws['schema'], $ansArr ?? []) : null,
                         'practice' => $prac, 'hasKey' => (bool) $cfg['key']];
    } elseif ($sub && $sub['Status'] !== 'DRAFT') {
        $more['forecast'] = khtd_exam_forecast($ws['schema'], $ansArr ?? []);
    }
    $reviewOnly = $me['review'] && !khtd_is_ontap($ws['schema']);
    if (khtd_is_ontap($ws['schema']) && $sub && $sub['Status'] !== 'DRAFT') $more['onTapKey'] = khtd_ontap_key($ws['schema']);   // mục 40
    if (!$reviewOnly && ($gs = khtd_giamsat_cfg($ws['schema']))) {   // giám sát chống gian lận (docs/04 mục 39)
        $more['giamSat'] = $gs + khtd_giamsat_state($ws['WorksheetID'], $me['studentId'], $gs);
        if ($thi = khtd_thi_clock($ws, $me['studentId'])) $more['thi'] = $thi;   // giờ thi (mục 39c)
    }
    $attPub = khtd_attempt_public($sum);
    if ($reviewOnly) $attPub['canRetake'] = false;
    if ($thiC = khtd_thi_clock($ws, $me['studentId'])) {   // phiếu thi: chỉ làm lại trong giờ, chưa bị thu / khoá
        if ($thiC['phase'] !== 'lam' || khtd_thi_bi_khoa($ws, $me['studentId'])) $attPub['canRetake'] = false;
    }
    if (khtd_an_diem($ws['schema'])) {   // ẩn điểm với SV (mục 39f)
        $attPub = khtd_an_diem_att($attPub);
        unset($more['forecast']);
        if ($sub) { $sub['AiScore'] = null; $sub['FinalScore'] = null; $sub['FinalNote'] = null; $sub['ai'] = null; $sub['anDiem'] = true; }
    }
    api_ok(['worksheet' => ['id' => $ws['WorksheetID'], 'no' => (int) $ws['No'], 'title' => $ws['Title'],
            'classId' => $ws['ClassID'], 'open' => khtd_is_open($ws) && !$reviewOnly, 'closeAt' => $ws['CloseAt'], 'schema' => $schema,
            'maxAttempts' => (int) $ws['MaxAttempts'], 'scorePolicy' => $ws['ScorePolicy'],
            'reviewOnly' => $reviewOnly, 'onTap' => khtd_is_ontap($ws['schema'])],
            'submission' => $sub, 'attempt' => $attPub, 'student' => $me] + $more);
}

function khtd_clean_answers($raw): array
{
    if (is_string($raw)) $raw = json_decode($raw, true);
    if (!is_array($raw)) throw new RuntimeException('Dữ liệu bài làm không hợp lệ.');
    $json = json_encode($raw, JSON_UNESCAPED_UNICODE);
    if ($json === false || strlen($json) > 200000) throw new RuntimeException('Bài làm quá dài.');
    return $raw;
}

/**
 * Mục 'choice' (ô đánh dấu, phiếu tham quan Bảo tàng — docs/04 mục 42) lưu chỉ số ô; đổi sang nhãn chữ để hệ thống chấm
 * và PDF đọc được. Dòng chọn một ô → chuỗi; dòng nhiều ô (item.multi) → các nhãn nối bằng dấu phẩy; chưa chọn → ''.
 */
function khtd_choice_labels(array $schema, array $answers): array
{
    foreach ($schema['sections'] ?? [] as $s) {
        if (($s['type'] ?? '') !== 'choice' || !isset($answers[$s['id']]) || !is_array($answers[$s['id']])) continue;
        $out = [];
        foreach ((array) ($s['items'] ?? []) as $i => $it) {
            $v = $answers[$s['id']][$i] ?? null;
            $ks = is_array($v) ? $v : ($v === null ? [] : [$v]);
            $labels = [];
            foreach ($ks as $k) if (is_numeric($k) && isset($it['options'][(int) $k])) $labels[] = (string) $it['options'][(int) $k];
            $out[(string) ($it['text'] ?? ('Dòng ' . ($i + 1)))] = implode(', ', $labels);
        }
        $answers[$s['id']] = $out;
    }
    return $answers;
}

/** Thông báo khi lần mới nhất đã nộp mà SV lại lưu/nộp tiếp (vd mở hai tab). */
function khtd_already_submitted_msg(array $sum): string
{
    $no = (int) $sum['latest']['AttemptNo'];
    if ($sum['canRetake']) return 'Bạn đã nộp lần ' . $no . '. Bấm "Làm lại" để bắt đầu lần mới.';
    return $sum['allowed'] === 1 ? 'Bạn đã nộp phiếu này, không sửa được nữa.' : 'Bạn đã nộp lần ' . $no . ' và đã dùng hết số lần làm phiếu này.';
}

/** POST khtdSaveDraft {token, worksheetId, answers} — lưu vào lần đang làm (DRAFT). */
function action_khtd_save_draft(array $params): void
{
    $me = khtd_require_student((string) ($params['token'] ?? ''));
    $ws = khtd_worksheet((string) ($params['worksheetId'] ?? ''));
    khtd_assert_enrolled($me['studentId'], (string) $ws['ClassID']);
    if (!khtd_is_open($ws)) { api_fail('Phiếu đã đóng, không lưu được nữa.'); return; }
    if (!khtd_review_guard($me, $ws)) return;   // chế độ ôn tập ở nhà (mục 40)
    if (!khtd_may_guard($me, $ws, $params)) return;   // một MSSV — một máy (mục 39d)
    if (!khtd_giamsat_guard($ws, $me['studentId'])) return;   // bài đang khoá do vi phạm giám sát (mục 39)
    if (!khtd_thi_guard($ws, $me['studentId'], 'save')) return;   // ngoài giờ thi (mục 39c)
    $answers = khtd_clean_meta(khtd_clean_photo_refs(khtd_clean_answers($params['answers'] ?? null), $ws, $me['studentId']));
    $sum = khtd_attempt_summary($ws, khtd_student_attempts($ws['WorksheetID'], $me['studentId']), khtd_extra_attempts($ws['WorksheetID'], $me['studentId']));
    $sub = $sum['latest'];
    if ($sub && $sub['Status'] !== 'DRAFT') { api_fail(khtd_already_submitted_msg($sum)); return; }
    if (!$sub && khtd_giamsat_cfg($ws['schema']) && khtd_giamsat_last_type($ws['WorksheetID'], $me['studentId']) === 'reset' && !empty($params['answers']) && khtd_co_noi_dung($answers)) {
        api_fail('Giám thị đã xoá bài cũ để em làm lại từ đầu — tải lại trang (F5).'); return;   // không để bản cũ còn trên màn hình ghi đè lại
    }
    if (khtd_is_exam($ws['schema'])) {
        $answers = khtd_exam_keep_state($answers, khtd_latest_answers_json($sub));
        $clock = khtd_exam_clock($ws['schema'], $answers);
        if (!$clock) { api_fail('Bấm "Bắt đầu tính giờ" trước khi làm bài.'); return; }
        if ($clock['over']) { api_fail('Đã hết giờ — bấm "Nộp bài" để được chấm.'); return; }
    }
    $json = json_encode($answers, JSON_UNESCAPED_UNICODE);
    if ($sub) {
        db()->prepare("UPDATE khtd_submissions SET AnswersJSON = :a WHERE SubmissionID = :id AND Status = 'DRAFT'")->execute(['a' => $json, 'id' => $sub['SubmissionID']]);
        $id = $sub['SubmissionID']; $no = (int) $sub['AttemptNo'];
    } else {
        $id = new_id('SUB'); $no = 1;
        db()->prepare('INSERT INTO khtd_submissions (SubmissionID, WorksheetID, StudentID, AttemptNo, AnswersJSON, Status) VALUES (:id, :w, :s, 1, :a, \'DRAFT\')')
            ->execute(['id' => $id, 'w' => $ws['WorksheetID'], 's' => $me['studentId'], 'a' => $json]);
    }
    api_ok(['submissionId' => $id, 'attemptNo' => $no, 'savedAt' => db_now()]);
}

/** POST khtdSubmit {token, worksheetId, answers} — nộp lần đang làm, hệ thống chấm theo rubric, trả phiếu báo điểm
 * hiển thị trên web (KHÔNG gửi email — email chỉ gửi khi giảng viên duyệt điểm, action_khtd_lecturer_grade). */
function action_khtd_submit(array $params): void
{
    $me = khtd_require_student((string) ($params['token'] ?? ''));
    $ws = khtd_worksheet((string) ($params['worksheetId'] ?? ''));
    khtd_assert_enrolled($me['studentId'], (string) $ws['ClassID']);
    if (!khtd_is_open($ws)) { api_fail('Phiếu đã đóng, không nộp được nữa.'); return; }
    if (!khtd_review_guard($me, $ws)) return;   // chế độ ôn tập ở nhà (mục 40)
    if (!khtd_may_guard($me, $ws, $params)) return;   // một MSSV — một máy (mục 39d)
    if (!khtd_giamsat_guard($ws, $me['studentId'])) return;   // bài đang khoá do vi phạm giám sát (mục 39)
    if (!khtd_thi_guard($ws, $me['studentId'], 'submit')) return;   // ngoài giờ thi (mục 39c)
    $ip = rate_limit_client_ip();
    rate_limit_guard('khtd_submit_ip', $ip);
    rate_limit_guard('khtd_submit_student', $me['studentId']);
    rate_limit_record('khtd_submit_ip', $ip);
    rate_limit_record('khtd_submit_student', $me['studentId']);
    $answers = khtd_clean_meta(khtd_clean_photo_refs(khtd_clean_answers($params['answers'] ?? null), $ws, $me['studentId']));
    $json = json_encode($answers, JSON_UNESCAPED_UNICODE);

    $extra = khtd_extra_attempts($ws['WorksheetID'], $me['studentId']);
    $sum = khtd_attempt_summary($ws, khtd_student_attempts($ws['WorksheetID'], $me['studentId']), $extra);
    $sub = $sum['latest'];
    if ($sub && $sub['Status'] !== 'DRAFT') { api_fail(khtd_already_submitted_msg($sum)); return; }
    if ($sum['remaining'] === 0) { api_fail('Bạn đã dùng hết ' . $sum['allowed'] . ' lần nộp phiếu này. Bấm nhầm nộp thì báo giảng viên để được cấp thêm lượt.'); return; }
    $isExam = khtd_is_exam($ws['schema']);
    if ($isExam) {   // giờ làm do máy chủ ghi: bắt đầu ở khtdStartExam, kết thúc ở đây
        $answers = khtd_exam_keep_state($answers, khtd_latest_answers_json($sub));
        $clock = khtd_exam_clock($ws['schema'], $answers);
        if (!$clock) { api_fail('Bấm "Bắt đầu tính giờ" trước khi làm bài.'); return; }
        $answers['_exam'] += ['submittedAt' => db_now(), 'elapsedSec' => $clock['elapsedSec'], 'overtimeSec' => max(0, $clock['elapsedSec'] - $clock['limitSec'])];
        $json = json_encode($answers, JSON_UNESCAPED_UNICODE);
    }
    $id = $sub ? $sub['SubmissionID'] : new_id('SUB');
    $no = $sub ? (int) $sub['AttemptNo'] : 1;
    if ($sub) {
        $u = db()->prepare("UPDATE khtd_submissions SET AnswersJSON = :a, Status = 'SUBMITTED', SubmittedAt = NOW() WHERE SubmissionID = :id AND Status = 'DRAFT'");
        $u->execute(['a' => $json, 'id' => $id]);
        if ($u->rowCount() === 0) { api_fail('Lần làm này vừa được nộp ở cửa sổ khác. Tải lại trang để xem kết quả.'); return; }
    } else {
        db()->prepare("INSERT INTO khtd_submissions (SubmissionID, WorksheetID, StudentID, AttemptNo, AnswersJSON, Status, SubmittedAt) VALUES (:id, :w, :s, 1, :a, 'SUBMITTED', NOW())")
            ->execute(['id' => $id, 'w' => $ws['WorksheetID'], 's' => $me['studentId'], 'a' => $json]);
    }
    log_audit($me['studentId'], 'STUDENT', 'khtdSubmit', 'worksheet', $ws['WorksheetID'], ['submissionId' => $id, 'attemptNo' => $no]);

    if (khtd_an_diem($ws['schema'])) {   // thi: không chấm lúc nộp, không trả điểm (giảng viên chấm, gửi email sau — mục 39f)
        $sum = khtd_attempt_summary($ws, khtd_student_attempts($ws['WorksheetID'], $me['studentId']), $extra);
        $attPub = khtd_an_diem_att(khtd_attempt_public($sum));
        if (($c = khtd_thi_clock($ws, $me['studentId'])) && ($c['phase'] !== 'lam' || khtd_thi_bi_khoa($ws, $me['studentId']))) $attPub['canRetake'] = false;
        api_ok(['submissionId' => $id, 'attemptNo' => $no, 'status' => 'SUBMITTED', 'ai' => null, 'anDiem' => true,
                'attempt' => $attPub, 'emailSent' => false, 'emailTo' => $me['email'], 'aiError' => null]);
        return;
    }
    // Chấm bằng Gemini (fail-open: lỗi AI không làm hỏng lượt nộp).
    khtd_long_request();
    $ai = null; $aiErr = null;
    try {
        $ai = khtd_grade($ws, $answers, $me);
        db_ensure_alive();
        if ($ai) {
            db()->prepare("UPDATE khtd_submissions SET Status = 'AI_GRADED', AiScore = :sc, AiJSON = :j, AiModel = :m, AiGradedAt = NOW() WHERE SubmissionID = :id")
                ->execute(['sc' => $ai['total'], 'j' => json_encode($ai, JSON_UNESCAPED_UNICODE), 'm' => $ai['model'], 'id' => $id]);
        }
    } catch (Throwable $e) {
        $aiErr = $e->getMessage();
        error_log('khtd gemini: ' . $aiErr);
    }
    db_ensure_alive();
    if (!$ai) {   // lưu lý do để giảng viên thấy trên trang duyệt (cột AI)
        db()->prepare('UPDATE khtd_submissions SET AiJSON = :j WHERE SubmissionID = :id')
            ->execute(['j' => json_encode(['error' => $aiErr ?: 'Chưa cấu hình Gemini', 'at' => date('Y-m-d H:i:s')], JSON_UNESCAPED_UNICODE), 'id' => $id]);
    }
    $sum = khtd_attempt_summary($ws, khtd_student_attempts($ws['WorksheetID'], $me['studentId']), $extra);
    // 24/10/2026: KHÔNG gửi email lúc nộp (hạn mức hộp thư ~100 thư/ngày). Sinh viên xem phiếu báo điểm ngay trên
    // trang, lưu PDF hoặc chụp màn hình; email (kèm PDF) chỉ gửi khi giảng viên duyệt và chốt điểm.
    if ($ai) {   // đáp án: SV chỉ xem sau khi GV duyệt (phiếu luyện thi: xem ngay)
        $ai = khtd_ai_for_student($ai);
        if (!$isExam && !khtd_is_ontap($ws['schema'])) unset($ai['doi_chieu']);
    }
    api_ok(['submissionId' => $id, 'attemptNo' => $no, 'status' => $ai ? 'AI_GRADED' : 'SUBMITTED', 'ai' => $ai,
            'attempt' => khtd_attempt_public($sum),
            'emailSent' => false, 'emailTo' => $me['email'],
            'aiError' => $ai ? null : 'Hệ thống chấm điểm chưa chấm được bài này — giảng viên sẽ chấm trực tiếp.']);
}

/**
 * POST khtdRetake {token, worksheetId} — bắt đầu lần làm mới (DRAFT) khi phiếu cho làm nhiều lần
 * hoặc GV đã cấp thêm lượt. Bài làm lần trước được chép sang để SV sửa tiếp, không phải làm lại từ đầu.
 */
function action_khtd_retake(array $params): void
{
    $me = khtd_require_student((string) ($params['token'] ?? ''));
    $ws = khtd_worksheet((string) ($params['worksheetId'] ?? ''));
    khtd_assert_enrolled($me['studentId'], (string) $ws['ClassID']);
    if (!khtd_is_open($ws)) { api_fail('Phiếu đã đóng, không làm lại được.'); return; }
    if (!khtd_review_guard($me, $ws)) return;   // chế độ ôn tập ở nhà (mục 40)
    $sum = khtd_attempt_summary($ws, khtd_student_attempts($ws['WorksheetID'], $me['studentId']), khtd_extra_attempts($ws['WorksheetID'], $me['studentId']));
    $latest = $sum['latest'];
    if (!$latest) { api_fail('Bạn chưa làm phiếu này — cứ làm và nộp bình thường.'); return; }
    if ($latest['Status'] === 'DRAFT') { api_ok(['attemptNo' => (int) $latest['AttemptNo'], 'submissionId' => $latest['SubmissionID'], 'already' => true]); return; }
    if ($c = khtd_thi_clock($ws, $me['studentId'])) {   // phiếu thi: chỉ nộp lại trong giờ làm bài và khi chưa bị giám thị thu
        if ($c['phase'] !== 'lam') { api_fail('Đã hết giờ làm bài — bài đã khoá.'); return; }
        if (khtd_thi_bi_khoa($ws, $me['studentId'])) { api_fail('Giám thị đã thu bài của em — bài đã khoá.'); return; }
        if (!khtd_may_guard($me, $ws, $params)) return;
    }
    if (!$sum['canRetake']) {
        api_fail($sum['allowed'] === 1
            ? 'Phiếu này chỉ cho nộp một lần. Nếu bấm nhầm nộp, hãy báo giảng viên để được cấp thêm một lượt làm lại.'
            : 'Bạn đã dùng hết ' . $sum['allowed'] . ' lần làm phiếu này. Nếu cần, hãy báo giảng viên để được cấp thêm lượt.');
        return;
    }
    $prev = db()->prepare('SELECT AnswersJSON FROM khtd_submissions WHERE SubmissionID = :id');
    $prev->execute(['id' => $latest['SubmissionID']]);
    $prevAns = json_decode((string) ($prev->fetchColumn() ?: '{}'), true) ?: [];
    unset($prevAns['_meta']);                         // đếm dán/gõ của lần mới bắt đầu lại từ 0
    if (khtd_is_exam($ws['schema'])) {                 // luyện thi: lần mới làm từ đầu, bấm giờ lại; chỉ giữ ảnh mẫu
        $prevAns = isset($prevAns['_photos']) ? ['_photos' => $prevAns['_photos']] : [];
    }
    $answers = json_encode($prevAns ?: new stdClass(), JSON_UNESCAPED_UNICODE);
    $no = (int) $latest['AttemptNo'] + 1;
    $id = new_id('SUB');
    try {
        db()->prepare("INSERT INTO khtd_submissions (SubmissionID, WorksheetID, StudentID, AttemptNo, AnswersJSON, Status) VALUES (:id, :w, :s, :n, :a, 'DRAFT')")
            ->execute(['id' => $id, 'w' => $ws['WorksheetID'], 's' => $me['studentId'], 'n' => $no, 'a' => $answers]);
    } catch (PDOException $e) {
        if ($e->getCode() !== '23000') throw $e;     // bấm hai lần liền: lần kia đã tạo xong
        api_ok(['attemptNo' => $no, 'already' => true]); return;
    }
    log_audit($me['studentId'], 'STUDENT', 'khtdRetake', 'worksheet', $ws['WorksheetID'], ['submissionId' => $id, 'attemptNo' => $no]);
    api_ok(['attemptNo' => $no, 'submissionId' => $id, 'already' => false]);
}

/* ------------------------------------------------------------------ */
/* Ảnh chụp mẫu vật (migration 008, docs/04 mục 30)                     */
/*  - Bảng có 'photos' => true trong SchemaJSON nhận ảnh theo từng hàng  */
/*    (mẫu). Phiếu đã tạo trước đây: bảng id mohs/mota/ontap mặc định có. */
/*  - Tệp lưu NGOÀI public_html (../private/khtd_uploads), xem qua         */
/*    khtd/anh.php có kiểm token. Bài làm giữ tham chiếu answers._photos =  */
/*    {sectionId: {rowIdx: [PhotoID, …]}} — làm lại thì ảnh đi theo bài.  */
/* ------------------------------------------------------------------ */

const KHTD_PHOTO_SECTIONS  = ['mohs', 'mota', 'ontap'];
const KHTD_PHOTO_PER_ROW   = 3;
const KHTD_PHOTO_PER_SHEET = 80;                 // mọi lần làm cộng lại, mỗi SV mỗi phiếu
const KHTD_PHOTO_MAX_BYTES = 4 * 1024 * 1024;    // sau giải mã base64 (trình duyệt đã nén ~200–400 KB)
const KHTD_PHOTO_MAX_SIDE  = 1600;               // cạnh dài tối đa khi máy chủ nén lại

/** Gắn cờ 'photos' cho các bảng mẫu vật của phiếu tạo trước khi có tính năng ảnh. */
function khtd_schema_normalize(array $schema): array
{
    foreach ($schema['sections'] ?? [] as $i => $s) {
        if (($s['type'] ?? '') === 'table' && !array_key_exists('photos', $s)) {
            $schema['sections'][$i]['photos'] = in_array((string) ($s['id'] ?? ''), KHTD_PHOTO_SECTIONS, true);
        }
    }
    return $schema;
}

function khtd_photo_section(array $schema, string $sectionId): ?array
{
    foreach ($schema['sections'] ?? [] as $s) {
        if (($s['id'] ?? '') === $sectionId && ($s['type'] ?? '') === 'table' && !empty($s['photos'])) return $s;
    }
    return null;
}

function khtd_upload_dir(): string
{
    $d = (string) (app_config()['khtd']['upload_dir'] ?? '');
    if ($d === '') $d = dirname(__DIR__, 2) . '/../private/khtd_uploads';
    return rtrim($d, '/\\');
}

/** Nén lại bằng GD (bỏ EXIF/GPS, thu cạnh dài về KHTD_PHOTO_MAX_SIDE). Không có GD → giữ nguyên. */
function khtd_photo_reencode(string $bin, array $info): array
{
    $mime = (string) $info['mime']; $w = (int) $info[0]; $h = (int) $info[1];
    if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) return [$bin, $mime, $w, $h];
    $src = @imagecreatefromstring($bin);
    if ($src === false) return [$bin, $mime, $w, $h];
    $scale = min(1, KHTD_PHOTO_MAX_SIDE / max($w, $h, 1));
    $nw = max(1, (int) round($w * $scale)); $nh = max(1, (int) round($h * $scale));
    $dst = imagecreatetruecolor($nw, $nh);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));   // nền trắng cho PNG trong suốt
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    ob_start(); imagejpeg($dst, null, 82); $out = (string) ob_get_clean();
    imagedestroy($src); imagedestroy($dst);
    return $out !== '' ? [$out, 'image/jpeg', $nw, $nh] : [$bin, $mime, $w, $h];
}

/**
 * Lọc answers._photos: chỉ giữ ảnh của chính SV, đúng phiếu, đúng bảng/hàng, tối đa KHTD_PHOTO_PER_ROW
 * ảnh mỗi hàng. Chặn gắn ảnh của người khác vào bài mình.
 */
function khtd_clean_photo_refs(array $answers, array $ws, string $studentId): array
{
    $refs = $answers['_photos'] ?? null;
    unset($answers['_photos']);
    if (!is_array($refs) || !$refs) return $answers;
    $stmt = db()->prepare('SELECT PhotoID, SectionID, RowIdx FROM khtd_photos WHERE WorksheetID = :w AND StudentID = :s');
    $stmt->execute(['w' => $ws['WorksheetID'], 's' => $studentId]);
    $own = [];
    foreach ($stmt->fetchAll() as $p) $own[$p['PhotoID']] = [(string) $p['SectionID'], (int) $p['RowIdx']];
    $out = [];
    foreach ($refs as $sec => $rows) {
        if (!is_array($rows)) continue;
        foreach ($rows as $r => $ids) {
            if (!is_array($ids)) continue;
            foreach ($ids as $pid) {
                $pid = (string) $pid;
                if (!isset($own[$pid]) || $own[$pid][0] !== (string) $sec || $own[$pid][1] !== (int) $r) continue;
                $cur = $out[(string) $sec][(string) $r] ?? [];
                if (count($cur) >= KHTD_PHOTO_PER_ROW || in_array($pid, $cur, true)) continue;
                $out[(string) $sec][(string) $r][] = $pid;
            }
        }
    }
    if ($out) $answers['_photos'] = $out;
    return $answers;
}

/**
 * POST khtdUploadPhoto {token, worksheetId, sectionId, row, image} — image là data URL/base64 JPEG/PNG/WebP
 * (trang đã nén ~1200 px). Trả photoId; trang tự thêm vào answers._photos rồi lưu nháp.
 */
function action_khtd_upload_photo(array $params): void
{
    $me = khtd_require_student((string) ($params['token'] ?? ''));
    $ws = khtd_worksheet((string) ($params['worksheetId'] ?? ''));
    khtd_assert_enrolled($me['studentId'], (string) $ws['ClassID']);
    if (!khtd_is_open($ws)) { api_fail('Phiếu đã đóng, không tải ảnh được nữa.'); return; }
    if (!khtd_review_guard($me, $ws)) return;   // chế độ ôn tập ở nhà (mục 40)
    if (!khtd_may_guard($me, $ws, $params)) return;   // một MSSV — một máy (mục 39d)
    if (!khtd_giamsat_guard($ws, $me['studentId'])) return;   // bài đang khoá do vi phạm giám sát (mục 39)
    if (!khtd_thi_guard($ws, $me['studentId'], 'save')) return;   // ngoài giờ thi (mục 39c)
    $ip = rate_limit_client_ip();
    rate_limit_guard('khtd_upload_ip', $ip);
    rate_limit_record('khtd_upload_ip', $ip);

    $secId = trim((string) ($params['sectionId'] ?? ''));
    $sec = khtd_photo_section($ws['schema'], $secId);
    if (!$sec) { api_fail('Bảng này không nhận ảnh.'); return; }
    $rowRaw = (string) ($params['row'] ?? '');
    $row = (int) $rowRaw;
    if (!preg_match('/^\d{1,3}$/', $rowRaw) || $row >= count($sec['rows'] ?? [])) { api_fail('Mẫu không hợp lệ.'); return; }

    $sum = khtd_attempt_summary($ws, khtd_student_attempts($ws['WorksheetID'], $me['studentId']), khtd_extra_attempts($ws['WorksheetID'], $me['studentId']));
    if ($sum['latest'] && $sum['latest']['Status'] !== 'DRAFT') { api_fail(khtd_already_submitted_msg($sum)); return; }
    if (khtd_is_exam($ws['schema'])) {
        $clock = khtd_exam_clock($ws['schema'], json_decode((string) khtd_latest_answers_json($sum['latest']), true) ?: []);
        if (!$clock) { api_fail('Bấm "Bắt đầu tính giờ" trước khi chụp ảnh mẫu.'); return; }
        if ($clock['over']) { api_fail('Đã hết giờ — bấm "Nộp bài".'); return; }
        if ($row >= $clock['count']) { api_fail('Lần luyện này chỉ có ' . $clock['count'] . ' mẫu.'); return; }
    }
    $cnt = db()->prepare('SELECT COUNT(*) FROM khtd_photos WHERE WorksheetID = :w AND StudentID = :s');
    $cnt->execute(['w' => $ws['WorksheetID'], 's' => $me['studentId']]);
    if ((int) $cnt->fetchColumn() >= KHTD_PHOTO_PER_SHEET) { api_fail('Bạn đã tải quá ' . KHTD_PHOTO_PER_SHEET . ' ảnh cho phiếu này.'); return; }

    $data = (string) ($params['image'] ?? '');
    if (preg_match('#^data:image/[a-z+.-]+;base64,#i', $data, $m)) $data = substr($data, strlen($m[0]));
    if ($data === '' || strlen($data) > (int) ceil(KHTD_PHOTO_MAX_BYTES * 4 / 3) + 8) { api_fail('Ảnh trống hoặc quá lớn (tối đa 4 MB).'); return; }
    $bin = base64_decode($data, true);
    $info = $bin === false ? false : @getimagesizefromstring($bin);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) { api_fail('Tệp không phải ảnh JPG/PNG/WebP.'); return; }
    [$bin, $mime, $w, $h] = khtd_photo_reencode($bin, $info);

    $base = khtd_upload_dir();
    $dir = $base . '/' . $ws['WorksheetID'];
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) { error_log('khtd photo: mkdir ' . $dir); api_fail('Máy chủ chưa lưu được ảnh. Báo giảng viên.'); return; }
    if (!is_file($base . '/.htaccess')) @file_put_contents($base . '/.htaccess', "Require all denied\nDeny from all\n");
    $id = new_id('PHO');
    $file = $id . ($mime === 'image/png' ? '.png' : ($mime === 'image/webp' ? '.webp' : '.jpg'));
    if (@file_put_contents($dir . '/' . $file, $bin, LOCK_EX) === false) { error_log('khtd photo: write ' . $dir . '/' . $file); api_fail('Máy chủ chưa lưu được ảnh. Báo giảng viên.'); return; }
    db()->prepare('INSERT INTO khtd_photos (PhotoID, WorksheetID, StudentID, SectionID, RowIdx, FileName, Mime, Bytes, Width, Height) VALUES (:id, :w, :s, :sec, :r, :f, :m, :b, :wd, :ht)')
        ->execute(['id' => $id, 'w' => $ws['WorksheetID'], 's' => $me['studentId'], 'sec' => $secId, 'r' => $row, 'f' => $file,
                   'm' => $mime, 'b' => strlen($bin), 'wd' => min($w, 65535), 'ht' => min($h, 65535)]);
    api_ok(['photoId' => $id, 'sectionId' => $secId, 'row' => $row, 'width' => $w, 'height' => $h, 'bytes' => strlen($bin)]);
}

/* ------------------------------------------------------------------ */
/* Gemini                                                               */
/* ------------------------------------------------------------------ */

/** Nới thời gian chạy PHP cho lượt gọi Gemini (hosting thường đặt max_execution_time 30 s — chấm phiếu dài có thể quá). */
function khtd_long_request(): void
{
    @set_time_limit(170);
    @ini_set('max_execution_time', '170');
    ignore_user_abort(true);
    // Hostinger đóng kết nối MySQL để yên lâu (wait_timeout ngắn) trong khi chờ Gemini chấm phiếu 10 mẫu
    // → câu UPDATE lưu điểm báo "MySQL server has gone away". Kéo dài cho riêng kết nối này; sau lời gọi mạng
    // vẫn gọi db_ensure_alive() phòng khi máy chủ không cho đặt.
    try { db()->exec('SET SESSION wait_timeout = 600'); } catch (Throwable $e) { error_log('[khtd] wait_timeout: ' . $e->getMessage()); }
}

/** Bài làm mẫu để chấm thử (khtdAiTest): điền ngắn gọn vào mọi ô của phiếu theo cấu trúc. */
function khtd_sample_answers(array $schema): array
{
    $out = [];
    foreach ($schema['sections'] ?? [] as $s) {
        $t = $s['type'] ?? '';
        if ($t === 'table') {
            $out[$s['id']] = array_map(fn($r) => array_map(fn($c) => 'Trả lời thử cho ' . $c, $s['columns'] ?? []), $s['rows'] ?? []);
        } elseif ($t === 'questions') {
            foreach ($s['items'] ?? [] as $q) $out[$q['id']] = 'Câu trả lời thử nghiệm của hệ thống (không phải sinh viên).';
        } elseif ($t === 'text') {
            $out[$s['id']] = 'Câu trả lời thử nghiệm của hệ thống.';
        }
    }
    return $out;
}

function khtd_gemini_config(): array
{
    $cfg = app_config();
    $g = is_array($cfg['gemini'] ?? null) ? $cfg['gemini'] : [];
    $pref = [];
    if (!empty($g['model'])) $pref[] = (string) $g['model'];
    if (is_array($g['models'] ?? null)) foreach ($g['models'] as $m) $pref[] = (string) $m;
    return ['key' => (string) ($g['api_key'] ?? ''), 'prefer' => array_values(array_unique(array_filter($pref)))];
}

/**
 * Hỏi Google xem key này dùng được model nào (endpoint ListModels). Tên model đổi theo thời gian
 * (gemini-2.0-flash, gemini-2.5-flash, gemini-3-flash…) nên KHÔNG ghi cứng trong code.
 * Kết quả lưu đệm 6 giờ ở thư mục tạm; lỗi đọc/ghi đệm không ảnh hưởng lượt gọi.
 *
 * @return array{ok:bool, models:string[], http?:int, loi?:string, status?:string, cache?:bool}
 */
function khtd_gemini_list_models(string $key, bool $fresh = false): array
{
    $cacheFile = sys_get_temp_dir() . '/khtd_gemini_models_v2_' . substr(sha1($key), 0, 12) . '.json';
    if (!$fresh && is_file($cacheFile) && (time() - (int) filemtime($cacheFile)) < 6 * 3600) {
        $c = json_decode((string) @file_get_contents($cacheFile), true);
        if (is_array($c['models'] ?? null) && $c['models']) return ['ok' => true, 'models' => $c['models'], 'cache' => true];
    }
    $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models?pageSize=200');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['x-goog-api-key: ' . $key]]);
    $resp = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $cerr = curl_error($ch);
    curl_close($ch);
    if ($resp === false) return ['ok' => false, 'models' => [], 'loi' => 'curl: ' . $cerr];
    $d = json_decode((string) $resp, true);
    if ($http !== 200) {
        return ['ok' => false, 'models' => [], 'http' => $http,
                'status' => (string) ($d['error']['status'] ?? ''),
                'loi' => substr((string) ($d['error']['message'] ?? $resp), 0, 300)];
    }
    $names = [];
    foreach ((array) ($d['models'] ?? []) as $m) {
        if (!in_array('generateContent', (array) ($m['supportedGenerationMethods'] ?? []), true)) continue;
        $id = preg_replace('#^models/#', '', (string) ($m['name'] ?? ''));
        if ($id === '' || preg_match('/embedding|aqa|tts|imagen|veo|audio|live|vision|image/i', $id)) continue;
        $names[] = $id;
    }
    // Ưu tiên bản flash (nhanh, rẻ), phiên bản mới hơn, tránh bản preview/exp và lite.
    usort($names, static function (string $a, string $b): int {
        $score = static function (string $n): float {
            $s = str_contains($n, 'flash') ? 1000 : (str_contains($n, 'pro') ? 500 : 200);
            if (preg_match('/(\d+(?:\.\d+)?)/', $n, $mm)) $s += ((float) $mm[1]) * 10;
            if (str_contains($n, 'lite')) $s -= 6;
            if (preg_match('/preview|exp|thinking/i', $n)) $s -= 12;
            return $s;
        };
        return $score($b) <=> $score($a);
    });
    @file_put_contents($cacheFile, json_encode(['at' => time(), 'models' => $names], JSON_UNESCAPED_UNICODE));
    return ['ok' => true, 'models' => $names, 'cache' => false];
}

/** Danh sách model sẽ thử lần lượt: tên trong config trước, rồi tên Google trả về. */
function khtd_gemini_candidates(array $g, bool $fresh = false): array
{
    $list = $g['prefer'];
    $disc = khtd_gemini_list_models($g['key'], $fresh);
    foreach ($disc['models'] as $m) $list[] = $m;
    $list = array_values(array_unique(array_filter($list)));
    return ['models' => array_slice($list, 0, 6), 'discover' => $disc];
}

/** Gọi một model. Trả ['http'=>int,'data'=>array|null,'msg'=>string]. */
function khtd_gemini_call(string $key, string $model, array $body): array
{
    $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent');
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $key],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
    ]);
    $resp = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $cerr = curl_error($ch);
    curl_close($ch);
    if ($resp === false) return ['http' => 0, 'data' => null, 'msg' => 'curl: ' . $cerr];
    $d = json_decode((string) $resp, true);
    return ['http' => $http, 'data' => is_array($d) ? $d : null,
            'msg' => substr((string) ($d['error']['message'] ?? $resp), 0, 250)];
}

/**
 * Gọi Gemini lần lượt qua các model ứng viên, trả [chữ trả về, model đã dùng]; ném RuntimeException khi không model nào dùng được.
 * Model 2.5+ mặc định "suy nghĩ" và có thể tiêu hết hạn mức token trước khi kịp xuất JSON → gửi kèm thinkingBudget = 0;
 * model nào không hiểu tham số này (HTTP 400) thì gọi lại không kèm. 404/429/5xx → model kế tiếp; 401/403 → dừng (lỗi key).
 */
function khtd_gemini_generate(array $models, string $key, array $body): array
{
    $lastErr = '';
    foreach ($models as $model) {
        foreach ([true, false] as $noThink) {
            $b = $body;
            if ($noThink) $b['generationConfig']['thinkingConfig'] = ['thinkingBudget' => 0];
            $r = khtd_gemini_call($key, $model, $b);
            if ($r['http'] === 200) {
                $t = (string) ($r['data']['candidates'][0]['content']['parts'][0]['text'] ?? '');
                if (trim($t) === '') {
                    $fr = (string) ($r['data']['candidates'][0]['finishReason'] ?? '?');
                    $lastErr = 'Gemini ' . $model . ' trả về rỗng (finishReason=' . $fr . ').';
                    break;                                  // model này không dùng được → model kế
                }
                return [$t, $model];
            }
            $lastErr = 'Gemini ' . $model . ' HTTP ' . $r['http'] . ': ' . $r['msg'];
            if ($noThink && $r['http'] === 400) continue;    // có thể do thinkingConfig → thử lại không kèm
            if (in_array($r['http'], [401, 403], true)) break 2;
            break;
        }
    }
    throw new RuntimeException($lastErr ?: 'Gemini không phản hồi.');
}

/** Danh sách "cần sửa" Gemini trả về: [{muc, van_de, cach_sua}], cắt độ dài. */
function khtd_clean_fixes($raw, int $max = 12): array
{
    $out = [];
    foreach ((array) $raw as $x) {
        if (!is_array($x)) continue;
        $v = mb_substr(trim((string) ($x['van_de'] ?? '')), 0, 300); $c = mb_substr(trim((string) ($x['cach_sua'] ?? '')), 0, 400);
        if ($v === '' && $c === '') continue;
        $out[] = ['muc' => mb_substr(trim((string) ($x['muc'] ?? '')), 0, 120), 'van_de' => $v, 'cach_sua' => $c];
        if (count($out) >= $max) break;
    }
    return $out;
}

function khtd_clean_list($raw, int $max): array
{
    return array_slice(array_values(array_filter(array_map(static fn ($x) => is_scalar($x) ? mb_substr(trim((string) $x), 0, 400) : '', (array) $raw), static fn ($x) => $x !== '')), 0, $max);
}

/** Chấm một bài: phiếu luyện thi → rubric nhận diện mẫu (luôn có điểm); phiếu thường → Gemini theo rubric. */
/**
 * Điểm từng mục rubric của một tiêu chí (phiếu có SchemaJSON 'clo' => ['muc_toi_da' => {A1: 0.2…}, 'gan' => {A1: 'CLO1'…}]).
 * Tiêu chí k* dùng mục A*, d* dùng mục B* (Đ&KV phiếu 7). Trả null nếu phiếu không gắn CLO hoặc AI không trả 'muc'.
 */
function khtd_clo_muc_chuan(array $schema, $raw, string $critId): ?array
{
    $cfg = $schema['clo'] ?? null;
    if (!is_array($cfg) || !is_array($cfg['muc_toi_da'] ?? null) || !is_array($raw)) return null;
    $pre = $critId !== '' && $critId[0] === 'd' ? 'B' : 'A';
    $out = [];
    foreach ($cfg['muc_toi_da'] as $k => $mx) {
        if ($k[0] !== $pre) continue;
        $out[$k] = khtd_lam_tron(max(0, min((float) $mx, (float) ($raw[$k] ?? 0))), 0.1);
    }
    return $out ?: null;
}

/**
 * Điểm theo CLO của một bài (thang điểm của bài, mặc định 10): cộng điểm các mục rubric theo bảng 'gan'.
 * Giảng viên đã chốt FinalScore khác điểm hệ thống → các phần CLO được nhân cùng tỉ lệ (tổng các phần = điểm chính thức).
 * Trả [['code','mo_ta','diem','toi_da']…] theo thứ tự mã, hoặc null nếu phiếu không gắn CLO / bài chưa có điểm từng mục.
 */
function khtd_clo_diem(array $schema, ?array $ai, $finalScore = null): ?array
{
    $cfg = $schema['clo'] ?? null;
    if (!is_array($cfg) || !is_array($cfg['gan'] ?? null) || !$ai || !is_array($ai['criteria'] ?? null)) return null;
    $nRow = ['A' => 0, 'B' => 0];
    foreach ($schema['rubric']['criteria'] ?? [] as $c) $nRow[($c['id'][0] ?? '') === 'd' ? 'B' : 'A']++;
    $max = []; $got = [];
    foreach ($cfg['gan'] as $k => $code) {
        $max[$code] = ($max[$code] ?? 0) + (float) ($cfg['muc_toi_da'][$k] ?? 0) * $nRow[$k[0]] ;
        $got[$code] = $got[$code] ?? 0.0;
    }
    $has = false; $sum = 0.0;
    foreach ($ai['criteria'] as $c) {
        if (!is_array($c['muc'] ?? null)) continue;
        $has = true;
        foreach ($c['muc'] as $k => $v) if (isset($cfg['gan'][$k])) { $got[$cfg['gan'][$k]] += (float) $v; $sum += (float) $v; }
    }
    if (!$has) return null;
    $k = ($finalScore !== null && $finalScore !== '' && $sum > 0) ? (float) $finalScore / $sum : 1.0;
    ksort($max, SORT_NATURAL);
    $out = [];
    foreach ($max as $code => $m) {
        $out[] = ['code' => $code, 'mo_ta' => (string) ($cfg['mo_ta'][$code] ?? ''), 'diem' => round(min($m, $got[$code] * $k), 2), 'toi_da' => round($m, 2)];
    }
    return $out;
}

/** Bài làm có ô nào đã điền chưa (bỏ qua _meta, _photos). */
function khtd_co_noi_dung(array $answers): bool
{
    $has = false;
    array_walk_recursive($answers, static function ($v, $k) use (&$has) { if (!$has && is_string($v) && trim($v) !== '') $has = true; });
    foreach (['_meta', '_photos'] as $k) unset($answers[$k]);
    if (!$has) return false;
    $has = false;
    array_walk_recursive($answers, static function ($v) use (&$has) { if (is_string($v) && trim($v) !== '') $has = true; });
    return $has;
}

/** Phiếu ẩn điểm với SV (thi thực hành Đ&KV phiếu 7): nộp không chấm ngay, trang SV không hiện điểm / nhận xét;
 * giảng viên chấm, duyệt rồi gửi kết quả qua email (mục 39f). */
function khtd_an_diem(array $schema): bool { return !empty($schema['an_diem']); }

/** Bỏ mọi điểm khỏi tóm tắt lần làm gửi SV (phiếu ẩn điểm). */
function khtd_an_diem_att(array $att): array
{
    $att['score'] = null;
    foreach ($att['attempts'] ?? [] as $i => $a) { $att['attempts'][$i]['score'] = null; $att['attempts'][$i]['final'] = false; }
    return $att;
}

/** Bước điểm của phiếu: SchemaJSON 'diem_buoc' (vd 0.1 cho bài thi thực hành Đ&KV phiếu 7), mặc định 0,25. */
function khtd_buoc(array $schema): float
{
    $b = (float) ($schema['diem_buoc'] ?? 0.25);
    return ($b >= 0.05 && $b <= 1) ? $b : 0.25;
}

/** Làm tròn điểm theo bước của phiếu (0,25 hoặc 0,1…). */
function khtd_lam_tron(float $x, float $buoc): float
{
    return round(round($x / $buoc) * $buoc, 2);
}

function khtd_grade(array $ws, array $answers, array $student): ?array
{
    return khtd_is_exam($ws['schema']) ? khtd_exam_grade($ws, $answers, $student) : khtd_gemini_grade($ws, $answers, $student);
}

/**
 * Lời dặn hệ thống cho Gemini khi chấm. Mặc định = phiếu KHTĐ (giữ nguyên văn bản cũ).
 * Phiếu của môn khác khai báo trong SchemaJSON: 'cham' => ['vai_tro', 'quy_tac_bang', 'quy_tac_sua'] (vd bộ CHĐ, api/lib/chd.php).
 */
function khtd_grade_system(array $schema): string
{
    $system = "Bạn là trợ giảng môn Khoa học Trái đất (ĐH Khoa học Tự nhiên, ĐHQG-HCM), chấm phiếu học tập thực tập của sinh viên ngành Kinh tế đất đai (không chuyên địa chất).\n"
            . "QUY TẮC CHẤM — PHẢI ĐỐI CHIẾU VỚI ĐÁP ÁN, KHÔNG chấm theo cảm tính:\n"
            . "1. Với mỗi câu trong 'dap_an': so sánh bài làm với đáp án, xác định ý đúng / ý thiếu / ý sai. Điểm tỉ lệ với số ý đúng.\n"
            . "2. Với bảng mô tả mẫu vật: KHÔNG có đáp án cố định theo số mẫu (mỗi trạm một mẫu khác nhau). Hãy đối chiếu với 'du_lieu_chuan': "
            . "(a) các tính chất sinh viên ghi có đúng với dữ liệu chuẩn của mẫu mà họ gọi tên không; (b) tên gọi có mâu thuẫn với mô tả không "
            . "(ví dụ gọi calcit nhưng ghi độ cứng 7 và không sủi HCl, hoặc gọi granit nhưng ghi kiến trúc ẩn tinh). Mâu thuẫn thì trừ điểm và chỉ rõ mâu thuẫn.\n"
            . "3. Ô để trống, chép lại đề bài, hoặc viết dài mà không có ý đúng theo đáp án → 0 điểm cho phần đó.\n"
            . "4. Điểm từng tiêu chí là bội số của 0,25 và không vượt mức tối đa.\n"
            . "5. Nhận xét ngắn gọn bằng tiếng Việt, nêu 1–2 điểm tốt và 1–2 điểm cần sửa CỤ THỂ (dẫn đúng ý sai và ý đúng tương ứng trong đáp án), không chép nguyên đáp án.\n"
            . "6. Ước lượng khả năng bài được viết bằng chatbot AI (0–100) vào 'nguy_co_ai': dấu hiệu như văn phong trơn tru kiểu máy, mở đầu 'Dưới đây là', định dạng markdown, thuật ngữ vượt trình độ sinh viên không chuyên, lý thuyết chung chung không gắn với mẫu cụ thể sinh viên quan sát. Chỉ là ước lượng; không trừ điểm vì lý do này. TUYỆT ĐỐI không nhắc tới AI, chatbot, trí tuệ nhân tạo trong 'comment', 'feedback', 'flags' (nhận xét được in vào phiếu điểm làm minh chứng) — chỉ ghi ở 'nguy_co_ai'.\n"
            . "7. 'sua_bai': liệt kê TỪNG chỗ sai hoặc thiếu (tối đa 12 mục) để sinh viên tự hoàn thiện bài: 'muc' = ô/câu (vd 'HĐ2 – Mẫu 3, cột Độ cứng', 'Câu 2'), 'van_de' = sai/thiếu gì, 'cach_sua' = nên sửa, thêm hoặc bỏ nội dung nào (gợi ý hướng, không chép nguyên đáp án). Nếu bảng có mô tả mẫu khoáng vật/đá, nhắc những ý còn thiếu để đạt 1 điểm/mẫu ở bài thi nhận diện mẫu cuối khóa (khoáng vật: số hiệu, tên, thành phần hóa học, độ cứng, cát khai, vết vạch/màu; đá: số hiệu, tên, nhóm đá, kiến trúc, khoáng vật chính, đặc điểm nhận diện).\n"
            . "8. 'phan_bien' (chỉ giảng viên xem): nếu thấy đáp án/dữ liệu chuẩn có chỗ sai, mơ hồ, hoặc rubric khó áp dụng cho bài này, ghi ngắn gọn từng ý; không có thì để mảng rỗng.\n"
            . "Chỉ trả về JSON hợp lệ theo mẫu: {\"doi_chieu\":[{\"muc\":\"...\",\"bai_lam\":\"...\",\"dap_an\":\"...\",\"ket_qua\":\"đúng|đúng một phần|thiếu|sai|trống\"}],"
            . "\"criteria\":[{\"id\":\"...\",\"score\":0,\"comment\":\"...\"}],\"sua_bai\":[{\"muc\":\"...\",\"van_de\":\"...\",\"cach_sua\":\"...\"}],\"feedback\":\"...\",\"flags\":[\"...\"],"
            . "\"phan_bien\":[\"...\"],\"nguy_co_ai\":{\"muc\":0,\"dau_hieu\":[\"...\"]}}";
    $buoc = khtd_buoc($schema);
    if ($buoc != 0.25) $system = str_replace('4. Điểm từng tiêu chí là bội số của 0,25', '4. Điểm từng tiêu chí là bội số của ' . str_replace('.', ',', (string) $buoc), $system);
    $ch = is_array($schema['cham'] ?? null) ? $schema['cham'] : [];
    if (!$ch) return $system;
    $lines = explode("\n", $system);
    $out = [];
    foreach ($lines as $ln) {
        if (str_starts_with($ln, 'Bạn là trợ giảng') && !empty($ch['vai_tro'])) { $out[] = (string) $ch['vai_tro']; continue; }
        if (str_starts_with($ln, '2. ') && !empty($ch['quy_tac_bang'])) { $out[] = '2. ' . $ch['quy_tac_bang']; continue; }
        if (str_starts_with($ln, '7. ') && !empty($ch['quy_tac_sua'])) {
            $out[] = "7. 'sua_bai': liệt kê TỪNG chỗ sai hoặc thiếu (tối đa 12 mục) để sinh viên tự hoàn thiện bài: 'muc' = ô/câu, 'van_de' = sai/thiếu gì, 'cach_sua' = nên sửa, thêm hoặc bỏ nội dung nào. " . $ch['quy_tac_sua'];
            continue;
        }
        $out[] = str_replace('thuật ngữ vượt trình độ sinh viên không chuyên, lý thuyết chung chung không gắn với mẫu cụ thể sinh viên quan sát',
                             'thuật ngữ vượt trình độ sinh viên, lý thuyết chung chung không gắn với số liệu thí nghiệm của chính nhóm', $ln);
    }
    return implode("\n", $out);
}

/** Trả về null nếu chưa cấu hình; ném RuntimeException nếu gọi lỗi. */
function khtd_gemini_grade(array $ws, array $answers, array $student): ?array
{
    $g = khtd_gemini_config();
    if ($g['key'] === '') return null;
    $cand = khtd_gemini_candidates($g);
    if (!$cand['models']) {
        $d = $cand['discover'];
        throw new RuntimeException('Không lấy được danh sách model Gemini' . (isset($d['loi']) ? ': ' . $d['loi'] : '') . '.');
    }
    $schema = $ws['schema'];
    $rubric = $schema['rubric'] ?? ['criteria' => []];
    $max = 0; foreach ($rubric['criteria'] as $c) $max += (float) $c['max'];

    $system = khtd_grade_system($schema);
    $user = [
        'phieu' => ['so' => (int) $ws['No'], 'tieu_de' => $ws['Title'], 'cau_truc' => array_map(function ($s) {
            return ['id' => $s['id'], 'type' => $s['type'], 'title' => $s['title'] ?? '', 'columns' => $s['columns'] ?? null, 'items' => $s['items'] ?? null, 'prompt' => $s['prompt'] ?? null];
        }, $schema['sections'] ?? [])],
        'rubric' => $rubric,
        'dap_an' => $schema['answer_key'] ?? [],
        'dap_an_tong_quat' => $schema['answer_hints'] ?? '',
        'du_lieu_chuan' => $schema['reference'] ?? '',
        'bai_lam_cua_sinh_vien' => khtd_choice_labels($schema, array_diff_key($answers, ['_photos' => 1, '_meta' => 1])),
        'so_anh_mau_dinh_kem' => array_sum(array_map(static fn ($rows) => is_array($rows) ? array_sum(array_map(static fn ($x) => is_array($x) ? count($x) : 0, $rows)) : 0, (array) ($answers['_photos'] ?? []))),
    ];
    $body = [
        'systemInstruction' => ['parts' => [['text' => $system]]],
        'contents' => [['role' => 'user', 'parts' => [['text' => json_encode($user, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)]]]],
        'generationConfig' => ['temperature' => 0.2, 'responseMimeType' => 'application/json', 'maxOutputTokens' => 8192],
    ];

    [$text, $used] = khtd_gemini_generate($cand['models'], $g['key'], $body);
    $out = json_decode($text, true);
    if (!is_array($out) || !isset($out['criteria'])) throw new RuntimeException('Gemini trả về không đúng JSON.');

    // Chuẩn hoá điểm theo rubric.
    $byId = []; foreach ($rubric['criteria'] as $c) $byId[$c['id']] = $c;
    $crit = []; $total = 0.0;
    foreach ($out['criteria'] as $c) {
        $id = (string) ($c['id'] ?? ''); if (!isset($byId[$id])) continue;
        $mx = (float) $byId[$id]['max'];
        $sc = khtd_lam_tron(max(0, min($mx, (float) ($c['score'] ?? 0))), khtd_buoc($schema));
        $muc = khtd_clo_muc_chuan($schema, $c['muc'] ?? null, $id);   // điểm từng mục rubric (phiếu có 'clo', vd Đ&KV phiếu 7)
        if ($muc !== null) $sc = khtd_lam_tron(min($mx, array_sum($muc)), khtd_buoc($schema));
        $crit[] = ['id' => $id, 'name' => $byId[$id]['name'], 'max' => $mx, 'score' => $sc, 'comment' => mb_substr((string) ($c['comment'] ?? ''), 0, 600)]
                + ($muc !== null ? ['muc' => $muc] : []);
        $total += $sc;
    }
    foreach ($byId as $id => $c) {          // tiêu chí AI bỏ sót → 0 điểm, ghi chú
        if (!in_array($id, array_column($crit, 'id'), true)) $crit[] = ['id' => $id, 'name' => $c['name'], 'max' => (float) $c['max'], 'score' => 0, 'comment' => 'Chưa chấm được — GV xem lại.'];
    }
    $total10 = $max > 0 ? khtd_lam_tron($total / $max * 10, khtd_buoc($schema)) : 0;
    $dc = [];
    foreach ((array) ($out['doi_chieu'] ?? []) as $x) {
        if (!is_array($x)) continue;
        $dc[] = ['muc' => mb_substr((string) ($x['muc'] ?? ''), 0, 200), 'bai_lam' => mb_substr((string) ($x['bai_lam'] ?? ''), 0, 400),
                 'dap_an' => mb_substr((string) ($x['dap_an'] ?? ''), 0, 400), 'ket_qua' => mb_substr((string) ($x['ket_qua'] ?? ''), 0, 30)];
        if (count($dc) >= 40) break;
    }
    return ['model' => $used, 'doi_chieu' => $dc, 'criteria' => $crit, 'raw_total' => $total, 'max' => $max, 'total' => $total10,
            'sua_bai' => khtd_clean_fixes($out['sua_bai'] ?? []), 'phan_bien' => khtd_clean_list($out['phan_bien'] ?? [], 6),
            'feedback' => mb_substr((string) ($out['feedback'] ?? ''), 0, 2000), 'flags' => array_slice((array) ($out['flags'] ?? []), 0, 5),
            'ai_risk' => is_array($out['nguy_co_ai'] ?? null) ? ['muc' => max(0, min(100, (int) ($out['nguy_co_ai']['muc'] ?? 0))),
                'dau_hieu' => array_map(static fn ($x) => mb_substr((string) $x, 0, 200), array_slice(array_filter((array) ($out['nguy_co_ai']['dau_hieu'] ?? []), 'is_scalar'), 0, 4))] : null];
}

/* ------------------------------------------------------------------ */
/* Email                                                                */
/* ------------------------------------------------------------------ */

function khtd_send_result_mail(array $student, array $ws, ?array $ai, ?float $final, ?string $note, string $attemptLine = '', array $attachments = []): bool
{
    $to = trim((string) $student['email']);
    if ($to === '') return false;
    $lines = [];
    $lines[] = 'Chào ' . $student['fullName'] . ' (' . $student['mssv'] . '),';
    $lines[] = '';
    $isExam = khtd_is_exam((array) ($ws['schema'] ?? []));
    $mon = khtd_mon((array) ($ws['schema'] ?? []));
    $lines[] = 'Kết quả Phiếu học tập số ' . $ws['No'] . ' – ' . $ws['Title'] . ' (' . $mon['ten'] . '):';
    if ($attemptLine !== '') $lines[] = $attemptLine;
    if ($isExam && $ai && $final === null) {
        $n = (int) ($ai['exam']['count'] ?? 0);
        $lines[] = '• DỰ BÁO ĐIỂM BÀI THI nhận diện mẫu (rubric ĐG1.1, ' . $n . ' mẫu): ' . number_format((float) $ai['total'], 2) . '/10';
        $lines[] = '  Phiếu luyện tập: KHÔNG tính vào điểm tổng thực tập; kết quả các lần luyện dùng để giảng viên xét điểm cộng.';
    } elseif ($final !== null) {
        $lines[] = '• ĐIỂM CHÍNH THỨC (giảng viên duyệt): ' . number_format($final, 2) . '/10';
        if ($note) { $lines[] = '• Nhận xét của giảng viên: ' . $note; }
    } elseif ($ai) {
        $lines[] = '• Điểm tạm tính (' . $mon['nhan_cham'] . '): ' . number_format((float) $ai['total'], 2) . '/10';
    }
    if ($ai) $ai = dkv_loc_ai_ket_qua($ai);   // nội dung gửi SV không nhắc tới AI / Gemini / trí tuệ nhân tạo
    if ($ai) {
        $lines[] = '';
        $lines[] = 'Chi tiết theo tiêu chí:';
        foreach ($ai['criteria'] as $c) $lines[] = '  - ' . $c['name'] . ': ' . $c['score'] . '/' . $c['max'] . ($c['comment'] ? ' — ' . $c['comment'] : '');
        if (!empty($ai['sua_bai'])) {
            $lines[] = '';
            $lines[] = 'CẦN SỬA / BỔ SUNG ĐỂ HOÀN THIỆN BÀI:';
            foreach ($ai['sua_bai'] as $i => $f) {
                $lines[] = '  ' . ($i + 1) . '. ' . ($f['muc'] !== '' ? $f['muc'] . ': ' : '') . $f['van_de'];
                if ($f['cach_sua'] !== '') $lines[] = '     → ' . $f['cach_sua'];
            }
        }
        foreach ((array) ($ai['flags'] ?? []) as $fl) if (is_scalar($fl) && str_starts_with((string) $fl, 'Nộp quá giờ')) $lines[] = '• ' . $fl;
        if (!empty($ai['feedback'])) { $lines[] = ''; $lines[] = 'Nhận xét chung: ' . $ai['feedback']; }
    }
    $lines[] = '';
    $lines[] = 'Bạn có thể xem lại bài làm tại ' . $mon['url'] . ' (đăng nhập bằng MSSV + mã buổi học). Thắc mắc về điểm: phản hồi trong 7 ngày với giảng viên.';
    $lines[] = '';
    $lines[] = 'ThS. Đinh Quốc Tuấn – Khoa Địa chất, Trường ĐH Khoa học Tự nhiên, ĐHQG-HCM';
    $lines[] = '(Email tự động từ hệ thống diemdanhsv.com — vui lòng không trả lời thư này.)';
    $subject = $isExam && $final === null && $ai
        ? '[' . $mon['ma'] . '] Luyện thi nhận diện mẫu: dự báo ' . number_format((float) $ai['total'], 2) . '/10'
        : '[' . $mon['ma'] . '] Kết quả Phiếu học tập số ' . $ws['No'] . ($final !== null ? ' (chính thức)' : ' (tạm tính)');
    if ($attachments) { $lines[] = ''; $lines[] = 'Đính kèm: phiếu đánh giá điểm (PDF) — ' . implode(', ', array_map(static fn ($a) => (string) $a['name'], $attachments)) . '.'; }
    return mail_send($to, $subject, implode("\n", $lines), $attachments);
}

/* ------------------------------------------------------------------ */
/* Giảng viên                                                           */
/* ------------------------------------------------------------------ */

/** POST khtdSeedWorksheets {token, classId} — tạo 6 phiếu mặc định cho lớp (bỏ qua phiếu đã có). */
function action_khtd_seed_worksheets(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    $classId = trim((string) ($params['classId'] ?? ''));
    assert_class_access($me, $classId);
    $created = []; $updated = [];
    $bo = strtolower(trim((string) ($params['bo'] ?? 'khtd')));
    $defs = $bo === 'chd' ? chd_default_worksheets() : ($bo === 'dkv' ? dkv_default_worksheets() : ($bo === 'gtn' ? gtn_default_worksheets() : ($bo === 'td' ? td_default_worksheets() : khtd_default_worksheets())));
    $chiSo = (int) ($params['chiSo'] ?? 0);   // trang phòng thi (quanly.html?thi=7): chỉ tạo / cập nhật đúng phiếu thi
    if ($chiSo > 0) $defs = array_intersect_key($defs, [$chiSo => 1]);
    foreach ($defs as $no => $def) {
        $stmt = db()->prepare('SELECT WorksheetID, SchemaJSON FROM khtd_worksheets WHERE ClassID = :c AND No = :n LIMIT 1');
        $stmt->execute(['c' => $classId, 'n' => $no]);
        if ($old = $stmt->fetch()) {
            // Bộ Đ&KV và bộ CHĐ: phiếu đã tạo nhưng CHƯA có bài làm nào (kể cả nháp) → cập nhật nội dung theo tệp *_phieu.json mới.
            if ($bo === 'dkv' || $bo === 'chd') {
                $cnt = db()->prepare('SELECT COUNT(*) FROM khtd_submissions WHERE WorksheetID = :w');
                $cnt->execute(['w' => $old['WorksheetID']]);
                $nd = $def; unset($nd['max_attempts'], $nd['score_policy'], $nd['status']);
                $json = json_encode($nd, JSON_UNESCAPED_UNICODE);
                $nSub = (int) $cnt->fetchColumn();
                if ($nSub === 0 && $json !== (string) $old['SchemaJSON']) {
                    db()->prepare('UPDATE khtd_worksheets SET Title = :t, SchemaJSON = :s WHERE WorksheetID = :id')
                        ->execute(['t' => $def['title'], 's' => $json, 'id' => $old['WorksheetID']]);
                    if ($chiSo > 0 && isset($def['max_attempts'])) db()->prepare('UPDATE khtd_worksheets SET MaxAttempts = :m, ScorePolicy = :p WHERE WorksheetID = :id')
                        ->execute(['m' => (int) $def['max_attempts'], 'p' => ($def['score_policy'] ?? 'BEST') === 'LAST' ? 'LAST' : 'BEST', 'id' => $old['WorksheetID']]);
                    $updated[] = ['no' => $no, 'id' => $old['WorksheetID']];
                } elseif ($nSub > 0) {
                    // Đã có bài làm: chỉ cập nhật cấu hình không đổi nội dung SV đã điền (giám sát, giờ thi, CLO, cách chấm, bước điểm).
                    $cur = json_decode((string) $old['SchemaJSON'], true) ?: [];
                    $chg = false;
                    foreach (['giam_sat', 'clo', 'cham', 'diem_buoc', 'an_diem', 'answer_key', 'answer_hints', 'reference'] as $k) {
                        if (array_key_exists($k, $nd) && ($cur[$k] ?? null) !== $nd[$k]) { $cur[$k] = $nd[$k]; $chg = true; }
                    }
                    // Lời dẫn, tên cột được cập nhật khi cấu trúc ô nhập GIỮ NGUYÊN (cùng id, số dòng, số cột) — bài đã làm không lệch ô.
                    $shape = static fn ($secs) => array_map(static fn ($x) => [$x['id'] ?? '', $x['type'] ?? '', count($x['rows'] ?? []), count($x['columns'] ?? []), count($x['items'] ?? [])], (array) $secs);
                    if (isset($nd['sections']) && ($cur['sections'] ?? null) !== $nd['sections'] && $shape($cur['sections'] ?? []) === $shape($nd['sections'])) { $cur['sections'] = $nd['sections']; $chg = true; }
                    if ($chiSo > 0 && isset($def['max_attempts'])) {   // trang phòng thi: số lần nộp, cách tính điểm theo cấu hình
                        db()->prepare('UPDATE khtd_worksheets SET MaxAttempts = :m, ScorePolicy = :p WHERE WorksheetID = :id')
                            ->execute(['m' => (int) $def['max_attempts'], 'p' => ($def['score_policy'] ?? 'BEST') === 'LAST' ? 'LAST' : 'BEST', 'id' => $old['WorksheetID']]);
                    }
                    if ($chg) {
                        db()->prepare('UPDATE khtd_worksheets SET SchemaJSON = :s WHERE WorksheetID = :id')
                            ->execute(['s' => json_encode($cur, JSON_UNESCAPED_UNICODE), 'id' => $old['WorksheetID']]);
                        $updated[] = ['no' => $no, 'id' => $old['WorksheetID'], 'chi_cau_hinh' => true];
                    }
                }
            }
            continue;
        }
        $id = new_id('WSH');
        $maxA = (int) ($def['max_attempts'] ?? 1); $pol = ($def['score_policy'] ?? 'BEST') === 'LAST' ? 'LAST' : 'BEST';
        $st = in_array($def['status'] ?? 'OPEN', ['OPEN', 'CLOSED', 'HIDDEN'], true) ? ($def['status'] ?? 'OPEN') : 'OPEN';   // vd mốc chuyên đề CHĐ tạo ở trạng thái Ẩn
        unset($def['max_attempts'], $def['score_policy'], $def['status']);
        db()->prepare('INSERT INTO khtd_worksheets (WorksheetID, ClassID, No, Title, SchemaJSON, CreatedBy, MaxAttempts, ScorePolicy, Status) VALUES (:id, :c, :n, :t, :s, :by, :ma, :sp, :st)')
            ->execute(['id' => $id, 'c' => $classId, 'n' => $no, 't' => $def['title'], 's' => json_encode($def, JSON_UNESCAPED_UNICODE), 'by' => $me['userId'] ?? ($me['UserID'] ?? null), 'ma' => $maxA, 'sp' => $pol, 'st' => $st]);
        $created[] = ['no' => $no, 'id' => $id];
    }
    log_audit((string) ($me['userId'] ?? ($me['UserID'] ?? '')), 'LECTURER', 'khtdSeedWorksheets', 'class', $classId, ['created' => count($created), 'updated' => count($updated), 'bo' => $bo]);
    api_ok(['created' => $created, 'updated' => $updated]);
}

/** POST khtdSetWorksheetStatus {token, worksheetId, status, closeAt?} */
function action_khtd_set_worksheet_status(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    $ws = khtd_worksheet((string) ($params['worksheetId'] ?? ''));
    assert_class_access($me, (string) $ws['ClassID']);
    $status = strtoupper(trim((string) ($params['status'] ?? 'OPEN')));
    if (!in_array($status, ['OPEN', 'CLOSED', 'HIDDEN'], true)) { api_fail('Trạng thái không hợp lệ.'); return; }
    $closeAt = trim((string) ($params['closeAt'] ?? '')) ?: null;
    db()->prepare('UPDATE khtd_worksheets SET Status = :s, CloseAt = :c WHERE WorksheetID = :id')->execute(['s' => $status, 'c' => $closeAt, 'id' => $ws['WorksheetID']]);
    api_ok(['worksheetId' => $ws['WorksheetID'], 'status' => $status, 'closeAt' => $closeAt]);
}

/** POST khtdSetWorksheetPolicy {token, worksheetId, maxAttempts, scorePolicy} — số lần làm (0 = không giới hạn) + cách tính điểm. */
function action_khtd_set_worksheet_policy(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    $ws = khtd_worksheet((string) ($params['worksheetId'] ?? ''));
    assert_class_access($me, (string) $ws['ClassID']);
    $raw = trim((string) ($params['maxAttempts'] ?? '1'));
    if (!preg_match('/^\d{1,2}$/', $raw) || (int) $raw > KHTD_MAX_ATTEMPTS_CAP) { api_fail('Số lần làm phải từ 1 đến ' . KHTD_MAX_ATTEMPTS_CAP . ' (hoặc 0 = không giới hạn).'); return; }
    $max = (int) $raw;
    $policy = strtoupper(trim((string) ($params['scorePolicy'] ?? 'BEST')));
    if (!in_array($policy, ['BEST', 'LAST'], true)) { api_fail('Cách tính điểm không hợp lệ.'); return; }
    db()->prepare('UPDATE khtd_worksheets SET MaxAttempts = :m, ScorePolicy = :p WHERE WorksheetID = :id')->execute(['m' => $max, 'p' => $policy, 'id' => $ws['WorksheetID']]);
    $uid = (string) ($me['userId'] ?? ($me['UserID'] ?? ''));
    log_audit($uid, 'LECTURER', 'khtdSetWorksheetPolicy', 'worksheet', $ws['WorksheetID'], ['maxAttempts' => $max, 'scorePolicy' => $policy]);
    api_ok(['worksheetId' => $ws['WorksheetID'], 'maxAttempts' => $max, 'scorePolicy' => $policy]);
}

/**
 * POST khtdGrantRetake {token, submissionId} — cấp thêm MỘT lượt làm lại cho sinh viên của bài nộp này
 * (vd bấm nhầm "Nộp phiếu"). SV vào phiếu, bấm "Làm lại": bài cũ được chép sang để sửa tiếp.
 */
function action_khtd_grant_retake(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    $stmt = db()->prepare('SELECT sub.StudentID, s.MSSV, s.FullName, w.* FROM khtd_submissions sub JOIN students s ON s.StudentID = sub.StudentID JOIN khtd_worksheets w ON w.WorksheetID = sub.WorksheetID WHERE sub.SubmissionID = :id LIMIT 1');
    $stmt->execute(['id' => trim((string) ($params['submissionId'] ?? ''))]);
    $row = $stmt->fetch();
    if (!$row) { api_fail('Không tìm thấy bài nộp.'); return; }
    assert_class_access($me, (string) $row['ClassID']);
    if ((int) $row['MaxAttempts'] === 0) { api_fail('Phiếu này không giới hạn số lần làm — sinh viên tự bấm "Làm lại" được.'); return; }
    if (khtd_extra_attempts($row['WorksheetID'], $row['StudentID']) >= KHTD_MAX_ATTEMPTS_CAP) { api_fail('Đã cấp tối đa ' . KHTD_MAX_ATTEMPTS_CAP . ' lượt thêm cho sinh viên này.'); return; }
    $uid = (string) ($me['userId'] ?? ($me['UserID'] ?? ''));
    db()->prepare('INSERT INTO khtd_extra_attempts (WorksheetID, StudentID, Extra, GrantedBy) VALUES (:w, :s, 1, :by) ON DUPLICATE KEY UPDATE Extra = Extra + 1, GrantedBy = :by2')
        ->execute(['w' => $row['WorksheetID'], 's' => $row['StudentID'], 'by' => $uid, 'by2' => $uid]);
    $sum = khtd_attempt_summary($row, khtd_student_attempts($row['WorksheetID'], $row['StudentID']), khtd_extra_attempts($row['WorksheetID'], $row['StudentID']));
    log_audit($uid, 'LECTURER', 'khtdGrantRetake', 'worksheet', $row['WorksheetID'], ['student' => $row['StudentID'], 'extra' => $sum['extra']]);
    api_ok(['mssv' => $row['MSSV'], 'fullName' => $row['FullName'], 'no' => (int) $row['No'], 'used' => $sum['used'],
            'allowed' => $sum['allowed'], 'remaining' => $sum['remaining'], 'extra' => $sum['extra'], 'worksheetOpen' => khtd_is_open($row)]);
}

/**
 * GET khtdActiveCode {token, classId} — mã vào lớp (4 ký tự) đang mở của lớp, dùng ở khtd/quanly.html.
 * Mã này chính là mã điểm danh (attendance_keys.Code, Status OPEN, chưa hết hạn) — sinh viên dùng
 * cùng một mã để điểm danh và đăng nhập làm phiếu. Trả thêm danh sách buổi ACTIVE để mở mã tại chỗ.
 */
function action_khtd_active_code(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    $classId = trim((string) ($params['classId'] ?? ''));
    assert_class_access($me, $classId);
    $k = db()->prepare(
        "SELECT k.Code, k.SessionID, k.StartTime, k.LateAfter, k.EndTime, se.SessionNo, se.Content " .
        "FROM attendance_keys k JOIN sessions se ON se.SessionID = k.SessionID " .
        "WHERE se.ClassID = :c AND k.Status = 'OPEN' AND k.EndTime > NOW() ORDER BY k.CreatedAt DESC LIMIT 1"
    );
    $k->execute(['c' => $classId]);
    $key = $k->fetch() ?: null;
    $s = db()->prepare("SELECT SessionID, SessionNo, `Date`, StartTime, Content FROM sessions WHERE ClassID = :c AND Status = 'ACTIVE' ORDER BY SessionNo");
    $s->execute(['c' => $classId]);
    api_ok(['key' => $key, 'sessions' => $s->fetchAll(), 'now' => date('Y-m-d H:i:s')]);
}

/** GET khtdLecturerList {token, classId} — phiếu + bài nộp (mọi lần làm) của cả lớp. */
function action_khtd_lecturer_list(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    $classId = trim((string) ($params['classId'] ?? ''));
    assert_class_access($me, $classId);
    $ws = db()->prepare('SELECT WorksheetID, No, Title, Status, OpenAt, CloseAt, MaxAttempts, ScorePolicy, SchemaJSON FROM khtd_worksheets WHERE ClassID = :c ORDER BY No');
    $ws->execute(['c' => $classId]);
    $sheets = $ws->fetchAll();
    foreach ($sheets as &$w) {
        $sc = json_decode((string) $w['SchemaJSON'], true) ?: [];
        $w['IsExam'] = khtd_is_exam($sc);
        if ($w['IsExam']) $w['ExamKey'] = khtd_exam_key_text($sc);
        if ($gs = khtd_giamsat_cfg($sc)) $w['GiamSat'] = $gs + ['pin' => khtd_giamsat_pin((string) $w['WorksheetID'])];   // PIN giám thị (mục 39)
        unset($w['SchemaJSON']);
    }
    unset($w);
    $subs = db()->prepare(
        "SELECT sub.SubmissionID, sub.WorksheetID, sub.StudentID, sub.AttemptNo, w.No, s.MSSV, s.FullName, s.Email, sub.Status, sub.SubmittedAt, sub.AiScore, sub.AiModel, sub.FinalScore, sub.FinalNote, sub.EmailSentAt, " .
        "CASE WHEN sub.AiScore IS NULL THEN JSON_UNQUOTE(JSON_EXTRACT(sub.AiJSON, '$.error')) END AS AiError " .
        "FROM khtd_submissions sub JOIN khtd_worksheets w ON w.WorksheetID = sub.WorksheetID JOIN students s ON s.StudentID = sub.StudentID " .
        "WHERE w.ClassID = :c ORDER BY w.No, s.FullName, sub.StudentID, sub.AttemptNo"
    );
    $subs->execute(['c' => $classId]);
    $rows = $subs->fetchAll();
    $sum = khtd_class_summaries($classId, $sheets, $rows);
    $gsCount = khtd_giamsat_class_counts($classId);
    foreach ($rows as &$r) {
        $x = $sum[$r['WorksheetID'] . '|' . $r['StudentID']];
        $r['Violations'] = $gsCount[$r['WorksheetID'] . '|' . $r['StudentID']] ?? null;
        $r['AttemptsUsed'] = $x['used']; $r['AttemptsAllowed'] = $x['allowed']; $r['Extra'] = $x['extra'];
        $r['IsCounted'] = $x['countedNo'] === (int) $r['AttemptNo'];
        $r['IsLatest'] = $x['latest'] && (int) $x['latest']['AttemptNo'] === (int) $r['AttemptNo'];
        unset($r['StudentID']);
    }
    unset($r);
    api_ok(['worksheets' => $sheets, 'submissions' => $rows]);
}

/**
 * Tóm tắt nhiều lần làm cho cả lớp: khoá "WorksheetID|StudentID" → khtd_attempt_summary().
 * $sheets: dòng khtd_worksheets của lớp; $rows: dòng khtd_submissions (cần WorksheetID, StudentID, AttemptNo, Status, AiScore, FinalScore).
 */
function khtd_class_summaries(string $classId, array $sheets, array $rows): array
{
    $wsById = [];
    foreach ($sheets as $w) $wsById[$w['WorksheetID']] = $w;
    $ext = db()->prepare('SELECT x.WorksheetID, x.StudentID, x.Extra FROM khtd_extra_attempts x JOIN khtd_worksheets w ON w.WorksheetID = x.WorksheetID WHERE w.ClassID = :c');
    $ext->execute(['c' => $classId]);
    $extra = [];
    foreach ($ext->fetchAll() as $e) $extra[$e['WorksheetID'] . '|' . $e['StudentID']] = (int) $e['Extra'];
    $group = [];
    foreach ($rows as $r) $group[$r['WorksheetID'] . '|' . $r['StudentID']][] = $r;
    $out = [];
    foreach ($group as $k => $g) {
        $wsId = explode('|', $k, 2)[0];
        if (!isset($wsById[$wsId])) continue;
        $out[$k] = khtd_attempt_summary($wsById[$wsId], $g, $extra[$k] ?? 0);
    }
    return $out;
}

/** GET khtdLecturerSubmission {token, submissionId} — bài làm đầy đủ + chấm AI. */
function action_khtd_lecturer_submission(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    $stmt = db()->prepare('SELECT sub.*, s.MSSV, s.FullName, s.Email, w.ClassID, w.No, w.Title, w.SchemaJSON FROM khtd_submissions sub JOIN students s ON s.StudentID = sub.StudentID JOIN khtd_worksheets w ON w.WorksheetID = sub.WorksheetID WHERE sub.SubmissionID = :id LIMIT 1');
    $stmt->execute(['id' => trim((string) ($params['submissionId'] ?? ''))]);
    $row = $stmt->fetch();
    if (!$row) { api_fail('Không tìm thấy bài nộp.'); return; }
    assert_class_access($me, (string) $row['ClassID']);
    $row['answers'] = json_decode((string) $row['AnswersJSON'], true);
    $row['ai'] = $row['AiJSON'] ? json_decode((string) $row['AiJSON'], true) : null;
    if (is_array($row['ai']) && !isset($row['ai']['criteria'])) { $row['aiError'] = $row['ai']['error'] ?? 'Chấm AI thất bại'; $row['ai'] = null; }
    $row['schema'] = khtd_schema_normalize(json_decode((string) $row['SchemaJSON'], true) ?: []);
    $row['clo'] = khtd_clo_diem($row['schema'], $row['ai'], $row['FinalScore'] ?? null);   // điểm theo CLO (phiếu có 'clo')
    $wsRow = khtd_worksheet((string) $row['WorksheetID']);
    $att = khtd_student_attempts((string) $row['WorksheetID'], (string) $row['StudentID']);
    $sum = khtd_attempt_summary($wsRow, $att, khtd_extra_attempts((string) $row['WorksheetID'], (string) $row['StudentID']));
    $row['attempt'] = khtd_attempt_public($sum);
    foreach ($row['attempt']['attempts'] as $i => &$a) $a['submissionId'] = $sum['rows'][$i]['SubmissionID'];
    unset($a);
    if ($gs = khtd_giamsat_cfg($row['schema'])) {
        $ev = khtd_giamsat_events((string) $row['WorksheetID'], (string) $row['StudentID']);
        $row['giamSat'] = $gs + khtd_giamsat_state((string) $row['WorksheetID'], (string) $row['StudentID'], $gs, $ev)
                        + ['events' => $ev, 'pin' => khtd_giamsat_pin((string) $row['WorksheetID'])];
    }
    unset($row['AnswersJSON'], $row['AiJSON'], $row['SchemaJSON']);
    api_ok($row);
}

/** POST khtdLecturerGrade {token, submissionId, finalScore, note, sendEmail} */
function action_khtd_lecturer_grade(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    $stmt = db()->prepare('SELECT sub.*, s.MSSV, s.FullName, s.Email, w.ClassID, w.No, w.Title, w.SchemaJSON AS WsSchema FROM khtd_submissions sub JOIN students s ON s.StudentID = sub.StudentID JOIN khtd_worksheets w ON w.WorksheetID = sub.WorksheetID WHERE sub.SubmissionID = :id LIMIT 1');
    $stmt->execute(['id' => trim((string) ($params['submissionId'] ?? ''))]);
    $row = $stmt->fetch();
    if (!$row) { api_fail('Không tìm thấy bài nộp.'); return; }
    assert_class_access($me, (string) $row['ClassID']);
    $score = (float) ($params['finalScore'] ?? 0);
    if ($score < 0 || $score > 10) { api_fail('Điểm phải trong 0–10.'); return; }
    $score = khtd_lam_tron($score, khtd_buoc(json_decode((string) ($row['WsSchema'] ?? ''), true) ?: []));   // bước 0,25 hoặc 0,1 theo phiếu
    unset($row['WsSchema']);
    $note = mb_substr(trim((string) ($params['note'] ?? '')), 0, 2000);
    $uid = (string) ($me['userId'] ?? ($me['UserID'] ?? ''));
    db()->prepare("UPDATE khtd_submissions SET Status = 'FINAL', FinalScore = :sc, FinalNote = :n, GradedBy = :by, GradedAt = NOW() WHERE SubmissionID = :id")
        ->execute(['sc' => $score, 'n' => $note, 'by' => $uid, 'id' => $row['SubmissionID']]);
    log_audit($uid, 'LECTURER', 'khtdLecturerGrade', 'submission', $row['SubmissionID'], ['score' => $score]);
    $mailed = false; $pdfName = null; $pdfErr = null;
    if (!empty($params['sendEmail'])) {
        [$mailed, $pdfName, $pdfErr] = khtd_gui_mail_ket_qua($row, $score, $note);
    }
    api_ok(['submissionId' => $row['SubmissionID'], 'finalScore' => $score, 'emailSent' => $mailed, 'pdfName' => $pdfName, 'pdfError' => $pdfErr]);
}

/** Gửi email kết quả (kèm phiếu đánh giá điểm PDF) cho một bài đã chốt điểm; ghi EmailSentAt. Trả [đã gửi, tên PDF, lỗi PDF]. */
function khtd_gui_mail_ket_qua(array $row, float $score, string $note): array
{
    $mailed = false; $pdfName = null; $pdfErr = null;
    {
        $ai = $row['AiJSON'] ? json_decode((string) $row['AiJSON'], true) : null;
        if (is_array($ai) && !isset($ai['criteria'])) $ai = null;
        // Phiếu đánh giá điểm PDF — lỗi tạo PDF vẫn gửi thư.
        $att = [];
        try {
            khtd_long_request();
            $pdf = khtd_pdf_one((string) $row['SubmissionID']);
            $att[] = ['name' => $pdf['name'], 'mime' => 'application/pdf', 'data' => $pdf['data']];
            $pdfName = $pdf['name'];
        } catch (Throwable $e) {
            $pdfErr = $e->getMessage();
            error_log('khtd pdf: ' . $pdfErr);
        }
        $student = ['email' => $row['Email'], 'fullName' => $row['FullName'], 'mssv' => $row['MSSV']];
        $wsRow = khtd_worksheet((string) $row['WorksheetID']);
        $sum = khtd_attempt_summary($wsRow, khtd_student_attempts((string) $row['WorksheetID'], (string) $row['StudentID']), khtd_extra_attempts((string) $row['WorksheetID'], (string) $row['StudentID']));
        $mailed = khtd_send_result_mail($student, $row, $ai, $score, $note, khtd_attempt_mail_line($sum, (int) $row['AttemptNo']), $att);
        db_ensure_alive();
        if ($mailed) db()->prepare('UPDATE khtd_submissions SET EmailSentAt = NOW(), EmailTo = :e WHERE SubmissionID = :id')->execute(['e' => $row['Email'], 'id' => $row['SubmissionID']]);
    }
    return [$mailed, $pdfName, $pdfErr];
}

/**
 * POST khtdGuiEmailBai {token, submissionId} — gửi (lại) email kết quả cho một bài ĐÃ CHỐT điểm (FINAL), dùng điểm và
 * nhận xét giảng viên đã lưu. Bảng giám sát phòng thi gọi lần lượt cho mọi bài đã duyệt mà chưa gửi (mục 39f).
 */
function action_khtd_gui_email_bai(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    $stmt = db()->prepare('SELECT sub.*, s.MSSV, s.FullName, s.Email, w.ClassID, w.No, w.Title FROM khtd_submissions sub JOIN students s ON s.StudentID = sub.StudentID JOIN khtd_worksheets w ON w.WorksheetID = sub.WorksheetID WHERE sub.SubmissionID = :id LIMIT 1');
    $stmt->execute(['id' => trim((string) ($params['submissionId'] ?? ''))]);
    $row = $stmt->fetch();
    if (!$row) { api_fail('Không tìm thấy bài nộp.'); return; }
    assert_class_access($me, (string) $row['ClassID']);
    if ($row['Status'] !== 'FINAL' || $row['FinalScore'] === null) { api_fail('Bài của ' . $row['MSSV'] . ' chưa chốt điểm chính thức — mở bài, nhập điểm, bấm Duyệt.'); return; }
    if (trim((string) $row['Email']) === '') { api_fail($row['MSSV'] . ' chưa có email.'); return; }
    khtd_long_request();
    [$mailed, $pdfName, $pdfErr] = khtd_gui_mail_ket_qua($row, (float) $row['FinalScore'], (string) ($row['FinalNote'] ?? ''));
    log_audit((string) ($me['userId'] ?? ''), 'LECTURER', 'khtdGuiEmailBai', 'submission', (string) $row['SubmissionID'], ['sent' => $mailed]);
    if (!$mailed) { api_fail('Chưa gửi được email cho ' . $row['MSSV'] . ' (kiểm tra cấu hình thư hoặc địa chỉ email).'); return; }
    api_ok(['submissionId' => $row['SubmissionID'], 'emailSent' => true, 'pdfName' => $pdfName, 'pdfError' => $pdfErr]);
}

/** GET khtdAiTest {token, fresh?} — chẩn đoán key Gemini: model dùng được + gọi thử một câu. */
function action_khtd_ai_test(array $params): void
{
    require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    khtd_long_request();
    $g = khtd_gemini_config();
    if ($g['key'] === '') { api_fail("Chưa có mục 'gemini' => ['api_key' => '...'] trong private/config.php."); return; }
    $fresh = !empty($params['fresh']);
    $out = ['key_duoi' => '…' . substr($g['key'], -4), 'model_trong_config' => $g['prefer']];
    $cand = khtd_gemini_candidates($g, $fresh);
    $d = $cand['discover'];
    $out['google_tra_ve'] = $d['ok']
        ? ['ok' => true, 'tu_bo_dem' => (bool) ($d['cache'] ?? false), 'so_model' => count($d['models']), 'models' => array_slice($d['models'], 0, 12)]
        : ['ok' => false, 'http' => $d['http'] ?? null, 'status' => $d['status'] ?? '', 'loi' => $d['loi'] ?? ''];
    if (!$d['ok']) {
        $out['goi_y'] = match ((int) ($d['http'] ?? 0)) {
            400 => 'Key sai định dạng — tạo lại key ở aistudio.google.com/apikey.',
            401, 403 => 'Key bị từ chối: key có giới hạn HTTP referrer (phải để None hoặc chặn theo IP), chưa bật Generative Language API cho project, hoặc tài khoản bị tổ chức khoá.',
            429 => 'Hết hạn mức tạm thời — thử lại sau ít phút.',
            default => 'Kiểm tra mạng ra Internet của hosting và trạng thái project trên Google Cloud.',
        };
        api_ok($out); return;
    }
    $out['se_thu_lan_luot'] = $cand['models'];
    foreach ($cand['models'] as $model) {
        $body = ['contents' => [['role' => 'user', 'parts' => [['text' => 'Trả lời đúng một từ: OK']]]],
                 'generationConfig' => ['temperature' => 0, 'maxOutputTokens' => 256, 'thinkingConfig' => ['thinkingBudget' => 0]]];
        $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $g['key']],
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE)]);
        $resp = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $r = json_decode((string) $resp, true);
        if ($http === 200) {
            $tl = trim((string) ($r['candidates'][0]['content']['parts'][0]['text'] ?? ''));
            if ($tl === '') {
                $out['thu_that_bai'][] = ['model' => $model, 'http' => 200,
                                          'loi' => 'trả về rỗng, finishReason=' . (string) ($r['candidates'][0]['finishReason'] ?? '?')];
                continue;
            }
            $out['goi_thu'] = ['ok' => true, 'model' => $model, 'tra_loi' => $tl];
            // Chấm thử thật sự một phiếu mẫu (phiếu 1) — đây mới là bước phiếu nộp sẽ đi qua.
            $out['php_max_execution_time'] = ini_get('max_execution_time');
            $def = khtd_default_worksheets()[1];
            $wsTest = ['No' => 1, 'Title' => $def['title'], 'schema' => $def];
            $t0 = microtime(true);
            try {
                $ai = khtd_gemini_grade($wsTest, khtd_sample_answers($def), ['email' => '', 'fullName' => 'Bài chấm thử', 'mssv' => '00000000']);
                $out['cham_thu'] = $ai
                    ? ['ok' => true, 'model' => $ai['model'], 'diem' => $ai['total'], 'so_tieu_chi' => count($ai['criteria'] ?? []),
                       'so_dong_doi_chieu' => count($ai['doi_chieu'] ?? []), 'giay' => round(microtime(true) - $t0, 1)]
                    : ['ok' => false, 'loi' => 'khtd_gemini_grade trả về null', 'giay' => round(microtime(true) - $t0, 1)];
            } catch (Throwable $e) {
                $out['cham_thu'] = ['ok' => false, 'loi' => $e->getMessage(), 'giay' => round(microtime(true) - $t0, 1)];
            }
            $out['ket_luan'] = !empty($out['cham_thu']['ok'])
                ? 'Gemini chấm được phiếu mẫu bằng model ' . $out['cham_thu']['model'] . ' trong ' . $out['cham_thu']['giay'] . ' giây. Phiếu nộp sẽ được chấm tự động.'
                : 'Gọi thử OK nhưng CHẤM PHIẾU THẤT BẠI — xem cham_thu.loi. Nếu giay ≈ 30 thì hosting cắt ở max_execution_time: nâng lên 120–180 s trong hPanel → PHP Configuration.';
            api_ok($out); return;
        }
        $out['thu_that_bai'][] = ['model' => $model, 'http' => $http,
                                  'loi' => substr((string) ($r['error']['message'] ?? $resp), 0, 200)];
        if (in_array($http, [400, 401, 403], true)) break;
    }
    $out['goi_thu'] = ['ok' => false];
    $out['ket_luan'] = 'Không model nào gọi được — xem mục thu_that_bai.';
    api_ok($out);
}

/** POST khtdRegrade {token, submissionId} — GV yêu cầu AI chấm lại (sau khi sửa key/model hoặc hết hạn mức). */
function action_khtd_regrade(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    $stmt = db()->prepare('SELECT sub.*, s.MSSV, s.FullName, s.Email, w.ClassID, w.No, w.Title, w.SchemaJSON FROM khtd_submissions sub JOIN students s ON s.StudentID = sub.StudentID JOIN khtd_worksheets w ON w.WorksheetID = sub.WorksheetID WHERE sub.SubmissionID = :id LIMIT 1');
    $stmt->execute(['id' => trim((string) ($params['submissionId'] ?? ''))]);
    $row = $stmt->fetch();
    if (!$row) { api_fail('Không tìm thấy bài nộp.'); return; }
    assert_class_access($me, (string) $row['ClassID']);
    if ($row['Status'] === 'DRAFT') { api_fail('Sinh viên chưa nộp.'); return; }
    $ws = ['No' => $row['No'], 'Title' => $row['Title'], 'schema' => json_decode((string) $row['SchemaJSON'], true) ?: []];
    $student = ['email' => $row['Email'], 'fullName' => $row['FullName'], 'mssv' => $row['MSSV']];
    khtd_long_request();
    try {
        $ai = khtd_grade($ws, json_decode((string) $row['AnswersJSON'], true) ?: [], $student);
    } catch (Throwable $e) { api_fail('Hệ thống chấm điểm lỗi: ' . $e->getMessage()); return; }
    db_ensure_alive();
    if (!$ai) { api_fail('Chưa cấu hình key Gemini trong private/config.php.'); return; }
    $newStatus = $row['Status'] === 'FINAL' ? 'FINAL' : 'AI_GRADED';
    db()->prepare("UPDATE khtd_submissions SET Status = :st, AiScore = :sc, AiJSON = :j, AiModel = :m, AiGradedAt = NOW() WHERE SubmissionID = :id")
        ->execute(['st' => $newStatus, 'sc' => $ai['total'], 'j' => json_encode($ai, JSON_UNESCAPED_UNICODE), 'm' => $ai['model'], 'id' => $row['SubmissionID']]);
    log_audit((string) ($me['userId'] ?? ''), 'LECTURER', 'khtdRegrade', 'submission', $row['SubmissionID'], ['model' => $ai['model']]);
    api_ok(['submissionId' => $row['SubmissionID'], 'ai' => $ai]);
}

/** GET khtdExportCsv {token, classId} — MSSV, Họ tên, Phiếu 1..6: điểm được TÍNH của mỗi phiếu
 *  (cao nhất các lần hoặc lần cuối, theo ScorePolicy; mỗi lần lấy điểm GV duyệt, chưa duyệt thì điểm AI). */
function action_khtd_export_csv(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    $classId = trim((string) ($params['classId'] ?? ''));
    assert_class_access($me, $classId);
    $ws = db()->prepare('SELECT WorksheetID, No, Title, Status, OpenAt, CloseAt, MaxAttempts, ScorePolicy, SchemaJSON FROM khtd_worksheets WHERE ClassID = :c ORDER BY No');
    $ws->execute(['c' => $classId]);
    $sheets = $ws->fetchAll();
    $boards = [];   // phiếu luyện thi: không vào điểm tổng — xuất cột riêng (dự báo, điểm cộng đề xuất, thái độ)
    $onTapNos = [];  // phiếu ôn tập ở nhà (mục 40): không vào điểm — chỉ xuất số lần làm
    foreach ($sheets as $w) {
        $sc = json_decode((string) $w['SchemaJSON'], true) ?: [];
        if (khtd_is_ontap($sc)) $onTapNos[$w['No']] = $w['WorksheetID'];
        if (khtd_is_exam($sc)) {
            $b = khtd_practice_board(['WorksheetID' => $w['WorksheetID'], 'ClassID' => $classId, 'No' => $w['No'], 'Title' => $w['Title'], 'schema' => $sc]);
            foreach ($b['rows'] as $r) $boards[$w['No']][$r['mssv']] = $r;
        }
    }
    $st = db()->prepare("SELECT s.StudentID, s.MSSV, s.FullName FROM enrollments e JOIN students s ON s.StudentID = e.StudentID WHERE e.ClassID = :c AND e.Status = 'ACTIVE' ORDER BY s.FullName");
    $st->execute(['c' => $classId]);
    $subs = db()->prepare('SELECT sub.WorksheetID, sub.StudentID, sub.AttemptNo, sub.Status, sub.AiScore, sub.FinalScore FROM khtd_submissions sub JOIN khtd_worksheets w ON w.WorksheetID = sub.WorksheetID WHERE w.ClassID = :c');
    $subs->execute(['c' => $classId]);
    $sum = khtd_class_summaries($classId, $sheets, $subs->fetchAll());
    $rows = [];
    foreach ($st->fetchAll() as $s) {
        $r = ['MSSV' => $s['MSSV'], 'HoTen' => $s['FullName']];
        foreach ($sheets as $w) {
            if (isset($boards[$w['No']]) || isset($onTapNos[$w['No']])) continue;   // luyện thi / ôn tập: không vào điểm phiếu
            $x = $sum[$w['WorksheetID'] . '|' . $s['StudentID']] ?? null;
            $r['Phieu' . $w['No']] = ($x && $x['score'] !== null) ? $x['score'] : '';
        }
        if ($onTapNos) {
            $n = 0;
            foreach ($onTapNos as $wid) { $x = $sum[$wid . '|' . $s['StudentID']] ?? null; $n += $x ? (int) $x['used'] : 0; }
            $r['OnTap_SoLanNop'] = $n;
        }
        foreach ($boards as $no => $b) {
            $p = $b[$s['MSSV']] ?? null;
            $r['LuyenThi' . $no . '_DuBaoCaoNhat'] = $p && $p['best'] !== null ? $p['best'] : '';
            $r['LuyenThi' . $no . '_SoLan'] = $p ? $p['attempts'] : 0;
            $r['LuyenThi' . $no . '_LoaiMauDaThao'] = $p ? $p['mastered'] : 0;
            $r['DiemCong_DeXuat'] = $p ? $p['bonus'] : 0;
            $r['ThaiDo_LuyenTap'] = $p ? $p['attitude'] : 'Chưa luyện';
        }
        $rows[] = $r;
    }
    api_ok(['rows' => $rows]);
}

/* ------------------------------------------------------------------ */
/* 6 phiếu mặc định (bám theo bản in khtd/phieu/*.html)                 */
/* ------------------------------------------------------------------ */

function khtd_default_worksheets(): array
{
    $rubric = function (array $items) {
        return ['criteria' => array_map(function ($i) { return ['id' => $i[0], 'name' => $i[1], 'max' => $i[2]]; }, $items)];
    };
    $self = function (array $items) { return ['id' => 'tdg', 'type' => 'self', 'title' => 'Tự đánh giá (Chưa / Tạm được / Tự tin)', 'items' => $items]; };
    $sdg = function (string $p) { return ['id' => 'sdg', 'type' => 'text', 'title' => 'Liên hệ SDGs / Net Zero', 'prompt' => $p]; };
    $qs = function (array $q) { $out = []; foreach ($q as $i => $t) $out[] = ['id' => 'q' . ($i + 1), 'text' => $t]; return ['id' => 'vandung', 'type' => 'questions', 'title' => 'Câu hỏi vận dụng', 'items' => $out]; };
    $tbl = function (string $id, string $title, array $cols, int $n, string $prefix = 'Mẫu') {
        return ['id' => $id, 'type' => 'table', 'title' => $title, 'columns' => $cols, 'rows' => array_map(fn($i) => $prefix . ' ' . $i, range(1, $n)),
                'photos' => in_array($id, KHTD_PHOTO_SECTIONS, true)];
    };
    $R = $rubric([['hd1', 'Hoạt động mở đầu', 2], ['bang', 'Bảng mô tả mẫu: đủ ô, thuật ngữ đúng', 3], ['ten', 'Gọi tên đúng', 2], ['vd', 'Câu hỏi vận dụng & SDG', 2], ['td', 'Thái độ, trình bày', 1]]);

    return [
        1 => ['title' => 'Khoáng vật – tính chất vật lý, 8 khoáng vật tạo đá, thang Mohs',
            'sections' => [
                $tbl('mohs', 'HĐ1 – Trạm Mohs: xếp 5 mẫu ẩn danh M1–M5', ['Móng tay 2,5 (✓/✗)', 'Đồng xu 3,5', 'Đinh/kính 5,5', 'Dũa 6,5', 'Khoảng độ cứng', 'Có thể là KV Mohs số…'], 5, 'M'),
                $tbl('mota', 'HĐ2 – Mô tả & gọi tên 8 khoáng vật tạo đá', ['Màu', 'Ánh', 'Độ cứng', 'Cát khai / vết vỡ', 'HCl', 'Dấu hiệu khác', 'Tên khoáng vật'], 8),
                $qs(['Hai mẫu đều trắng, ánh thủy tinh. X vạch được kính; Y bị đồng xu vạch và sủi bọt HCl. Gọi tên X, Y và nêu phép thử quyết định.',
                     'Vì sao biotit và muscovit tách thành lá mỏng dẻo, còn thạch anh thì không?',
                     'Mẫu có 2 hướng cát khai ~90°, màu hồng, độ cứng 6: orthoclase hay plagioclase? Cần quan sát gì thêm?',
                     'Thạch anh và olivin đều cứng 6,5–7. Phân biệt bằng dấu hiệu nào ngoài màu?']),
                $sdg('Olivin và silicat Mg phản ứng với CO₂ tạo carbonat bền (khoáng hóa carbon). Tính chất nào của khoáng vật quyết định tốc độ phản ứng này?'),
                $self(['Thực hiện phép thử độ cứng đúng cách', 'Phân biệt cát khai với vết vỡ', 'Gọi tên 8 khoáng vật với 2 dấu hiệu', 'Giải thích vì sao màu không đủ để nhận diện'])],
            'rubric' => $R,
            'answer_key' => ['q1' => 'X = thạch anh (độ cứng 7, vạch được kính, vết vỡ vỏ sò, không cát khai); Y = calcit (độ cứng 3, bị đồng xu vạch, cát khai 3 hướng khối thoi). Phép thử quyết định: nhỏ HCl 10 phần trăm — calcit sủi bọt mạnh, thạch anh không phản ứng; kết hợp thử độ cứng bằng mảnh kính.', 'q2' => 'Mica có cấu trúc lớp silicat, liên kết giữa các lớp yếu nên tách theo một hướng thành lá mỏng dẻo đàn hồi (cát khai hoàn toàn 1 hướng). Thạch anh có khung silicat ba chiều, liên kết bền đều mọi hướng nên không có cát khai, chỉ vỡ theo vết vỡ vỏ sò.', 'q3' => 'Nhiều khả năng là orthoclase vì màu hồng xám thịt. Cần quan sát thêm mặt cát khai: plagioclase có sọc song sinh song song mảnh như sợi tóc, orthoclase không có. Góc cát khai cũng khác nhẹ: orthoclase đúng 90 độ, plagioclase khoảng 86 đến 88 độ.', 'q4' => 'Màu: olivin lục oliu đặc trưng, thạch anh trong suốt đến trắng xám. Vết vỡ: thạch anh vỏ sò rõ, olivin dạng hạt và cát khai kém. Ánh: thạch anh ánh thủy tinh, olivin ánh thủy tinh đến ánh mỡ. Bối cảnh: olivin trong đá mafic và siêu mafic, thạch anh trong đá felsic.', 'sdg' => 'Yếu tố quyết định tốc độ khoáng hóa carbon: diện tích bề mặt tiếp xúc (hạt càng mịn càng nhanh), hàm lượng cation Mg và Ca, độ bền hóa học của khoáng vật (olivin phong hóa nhanh nên phản ứng nhanh), cùng nhiệt độ, áp suất CO2 và pH dung dịch.'],
            'reference' => 'Dữ liệu chuẩn 8 khoáng vật tạo đá. Thạch anh: không màu hoặc trắng, tím, ánh thủy tinh, độ cứng 7, không cát khai, vết vỡ vỏ sò, không sủi HCl. Orthoclase: hồng hoặc xám thịt, độ cứng 6, cát khai 2 hướng 90 độ, không sọc song sinh. Plagioclase: trắng xám, độ cứng 6, cát khai 2 hướng gần 90 độ, có sọc song sinh. Pyroxen: lục sẫm đến đen, độ cứng 5,5 đến 6, cát khai 2 hướng gần vuông góc, dạng trụ ngắn. Olivin: lục oliu, độ cứng 6,5 đến 7, cát khai kém, dạng hạt. Biotit: đen nâu, cát khai hoàn toàn 1 hướng, lá dẻo đàn hồi, độ cứng 2,5 đến 3. Muscovit: trong suốt đến vàng nhạt, cát khai 1 hướng, độ cứng 2 đến 2,5. Calcit: trắng trong, độ cứng 3, cát khai 3 hướng khối thoi, sủi bọt mạnh với HCl 10 phần trăm. Vật thử: móng tay 2,5; đồng xu 3,5; đinh sắt và mảnh kính 5,5; dũa thép 6,5.',
            'answer_hints' => 'X = thạch anh (H7, vạch kính, vết vỡ vỏ sò); Y = calcit (H3, sủi HCl, cát khai khối thoi). Mica: cấu trúc lớp silicat, liên kết yếu giữa lớp → cát khai 1 hướng hoàn hảo; thạch anh khung 3 chiều → không cát khai. Hồng + 2 cát khai 90° + H6 → orthoclase; cần kiểm tra không có sọc song sinh (plagioclase có sọc). Thạch anh vs olivin: thạch anh vết vỡ vỏ sò, không cát khai, thường trong/trắng, tinh thể lăng trụ; olivin lục oliu, dạng hạt, ánh mỡ, trong đá mafic. SDG: diện tích bề mặt/độ hạt, hàm lượng Mg–Fe, độ bền hóa học (olivin phong hóa nhanh), nhiệt độ – pH.'],
        2 => ['title' => 'Đá magma – kiến trúc, thành phần, 8 mẫu phổ biến',
            'sections' => [
                $tbl('cap', 'HĐ1 – So sánh 4 cặp mẫu cùng thành phần, khác kiến trúc', ['Giống nhau ở…', 'Khác nhau ở…', 'Mẫu nào nguội nhanh hơn? Vì sao?'], 4, 'Cặp'),
                $tbl('mota', 'HĐ2 – Mô tả & định danh 8 mẫu đá magma', ['Màu / chỉ số màu (%)', 'Kiến trúc', 'Khoáng vật nhận ra', 'Xâm nhập / phun trào', 'Nhóm thành phần', 'Tên đá', 'Điều kiện thành tạo'], 8),
                $qs(['Hai mẫu đen: một ẩn tinh nặng, một thủy tinh bóng vết vỡ vỏ sò. Tên và vì sao cùng đen nhưng khác nhóm thành phần?',
                     'Vì sao magma giàu SiO₂ thường phun nổ (rhyolit, đá bọt, tro), còn magma bazơ tạo dòng chảy basalt?',
                     'Mẫu ban trạng: ban tinh feldspar hồng 1 cm trên nền hạt mịn xám nhạt. Lịch sử nguội gồm mấy giai đoạn? Gọi tên đá.',
                     'Mô tả chu trình đá và vị trí của granit, basalt trong đó.']),
                $sdg('Basalt được dùng khoáng hóa CO₂ (CarbFix, Iceland). Vì sao basalt phù hợp hơn granit?'),
                $self(['Phân biệt 5 kiểu kiến trúc', 'Ước lượng chỉ số màu', 'Định danh 8 mẫu đá magma', 'Liên hệ kiến trúc với tốc độ nguội'])],
            'rubric' => $R,
            'answer_key' => ['q1' => 'Mẫu ẩn tinh nặng là basalt (mafic, phun trào). Mẫu thủy tinh đen bóng vết vỡ vỏ sò là obsidian (giàu silic, phun trào). Cùng màu đen nhưng khác nhóm vì màu obsidian do trạng thái thủy tinh và tạp chất, không phản ánh thành phần hóa học; phải dựa vào kiến trúc, tỷ trọng và bối cảnh thành tạo.', 'q2' => 'Magma giàu SiO2 có độ nhớt cao nên khí hòa tan khó thoát, tích áp rồi phun nổ tạo rhyolit, đá bọt, tro. Magma bazơ nghèo SiO2 độ nhớt thấp, khí thoát dễ, dung nham chảy tràn tạo dòng basalt và núi lửa dạng khiên sườn thoải.', 'q3' => 'Hai giai đoạn nguội: đầu tiên nguội chậm dưới sâu tạo ban tinh feldspar lớn, sau đó magma phun lên bề mặt nguội nhanh tạo nền hạt mịn. Gọi tên: rhyolit ban trạng (porphyr) nếu nền sáng màu.', 'q4' => 'Chu trình đá: magma kết tinh thành đá magma; đá lộ ra bị phong hóa, vận chuyển, lắng đọng, nén ép và xi măng hóa thành đá trầm tích; chôn vùi sâu chịu nhiệt độ và áp suất cao thành đá biến chất; nóng chảy trở lại thành magma. Granit ở nhánh xâm nhập (nguội chậm dưới sâu), basalt ở nhánh phun trào (nguội nhanh trên bề mặt).', 'sdg' => 'Basalt phù hợp hơn granit vì giàu cation Ca, Mg, Fe cần cho phản ứng tạo carbonat; thủy tinh núi lửa và khoáng vật mafic phong hóa nhanh; basalt nhiều lỗ hổng và khe nứt nên độ thấm tốt. Granit nghèo Ca và Mg, chủ yếu thạch anh và feldspar bền hóa học.'],
            'reference' => 'Dữ liệu chuẩn đá magma. Granit: xâm nhập, felsic, hiển tinh hạt thô, sáng màu, có thạch anh, K-feldspar hồng, mica. Rhyolit: phun trào, felsic, ẩn tinh hoặc ban trạng, sáng màu. Diorit: xâm nhập, trung tính, hiển tinh, đốm muối tiêu, plagioclase trắng và amphibol đen, hầu như không có thạch anh. Andesit: phun trào, trung tính, ẩn tinh hoặc ban trạng, xám. Gabro: xâm nhập, mafic, hiển tinh hạt thô, sẫm màu, nặng. Basalt: phun trào, mafic, ẩn tinh, đen xám, chắc, có thể có lỗ hổng. Obsidian: phun trào, thủy tinh, đen bóng, vết vỡ vỏ sò. Đá bọt: phun trào, nhiều bọt khí, rất nhẹ, nổi trên nước, sáng màu. Chỉ số màu: felsic dưới 15 phần trăm, trung tính 15 đến 40, mafic 40 đến 70, siêu mafic trên 70.',
            'answer_hints' => 'Basalt (mafic, ẩn tinh, nặng) vs obsidian (felsic, thủy tinh): màu đen của obsidian do tạp chất/thủy tinh, không phản ánh thành phần. SiO₂ cao → độ nhớt cao → khí khó thoát → phun nổ; bazơ ít nhớt → chảy tràn. Ban trạng: 2 giai đoạn (nguội chậm dưới sâu tạo ban tinh, rồi phun trào nguội nhanh) → rhyolit porphyr. Chu trình đá: magma→kết tinh→đá magma→phong hóa, vận chuyển, lắng, thành đá→trầm tích→biến chất (T,P)→nóng chảy→magma; granit xâm nhập, basalt phun trào. Basalt giàu Ca, Mg, Fe và có lỗ hổng/thấm tốt → kết tủa carbonat nhanh; granit nghèo cation hóa trị 2.'],
        3 => ['title' => 'Đá trầm tích – vụn cơ học, hóa học, sinh hóa, môi trường thành tạo',
            'sections' => [
                $tbl('hat', 'HĐ1 – Đọc hạt (T1-a, T1-b, T2-a, T2-b)', ['Cỡ hạt chủ đạo (mm) / cấp hạt', 'Chọn lọc (kém/vừa/tốt)', 'Mài tròn (góc cạnh…tròn)', 'Suy luận năng lượng & quãng đường'], 4, 'Trạm'),
                $tbl('mota', 'HĐ2 – Mô tả & định danh 7 mẫu đá trầm tích', ['Màu', 'Nhóm nguồn gốc', 'Cỡ hạt / tinh thể', 'Chọn lọc – mài tròn', 'HCl', 'Cấu tạo, hóa thạch, khác', 'Tên đá', 'Môi trường thành tạo'], 7),
                $qs(['Cát kết hạt tròn, chọn lọc tốt, chỉ thạch anh vs cát kết hạt góc cạnh, nhiều feldspar và mảnh đá: mẫu nào trưởng thành hơn, vì sao, gợi ý nguồn/khí hậu?',
                     'Vì sao đá vôi Hà Tiên – Kiên Lương chứa san hô, huệ biển? Điều kiện môi trường lúc thành tạo?',
                     'Laterit (đá ong) Củ Chi, Bình Dương hình thành thế nào? Vì sao thường ở đồi thấp, mực nước ngầm dao động?',
                     'Đá trầm tích chiếm ~75% diện tích bề mặt nhưng ~5% thể tích vỏ Trái đất. Giải thích.']),
                $sdg('Đá vôi là nguyên liệu xi măng (~0,8 t CO₂/t clinker). Đề xuất 1 cách giảm phát thải liên quan vật liệu địa chất.'),
                $self(['Dùng thang Wentworth gọi tên cấp hạt', 'Đánh giá chọn lọc, mài tròn', 'Định danh 7 mẫu trầm tích', 'Suy luận môi trường thành tạo'])],
            'rubric' => $R,
            'answer_key' => ['q1' => 'Cát kết hạt tròn, chọn lọc tốt, chỉ gồm thạch anh là trưởng thành hơn vì đã vận chuyển xa và phong hóa hóa học mạnh, các khoáng vật kém bền như feldspar bị phá hủy hết; gợi ý nguồn xa, khí hậu nóng ẩm, môi trường năng lượng ổn định như bãi biển hoặc cồn cát gió. Mẫu hạt góc cạnh nhiều feldspar và mảnh đá là chưa trưởng thành: nguồn gần, vận chuyển nhanh, khí hậu khô hoặc kiến tạo nâng mạnh.', 'q2' => 'Vì đó là đá vôi sinh hóa, hình thành do tích tụ bộ xương canxi cacbonat của sinh vật. Môi trường: biển nông, ấm, nước trong sạch, ít vật liệu vụn lục địa, độ muối bình thường, đủ ánh sáng cho rạn san hô phát triển.', 'q3' => 'Laterit hình thành do phong hóa hóa học mạnh trong khí hậu nhiệt đới ẩm: silic và cation kiềm bị rửa trôi, sắt và nhôm tích tụ dạng oxit hydroxit. Mực nước ngầm dao động theo mùa làm sắt luân phiên hòa tan rồi oxy hóa kết tủa, tạo kết vón và lớp đá ong, khi lộ ra không khí thì cứng lại. Vì vậy thường gặp ở đồi thấp và thềm cổ nơi mực nước ngầm nông và dao động.', 'q4' => 'Vì đá trầm tích chỉ là lớp phủ mỏng trên bề mặt nhưng trải rộng khắp lục địa và đáy biển, trong khi phần lớn thể tích vỏ Trái đất bên dưới là đá magma và đá biến chất có bề dày lớn hơn nhiều.', 'sdg' => 'Hướng giảm phát thải: thay một phần clinker bằng puzolan tự nhiên, tro bay, xỉ lò cao hoặc đất sét nung hoạt hóa (xi măng LC3); dùng bột đá vôi nghiền mịn làm phụ gia; tận dụng phế thải xây dựng; thu giữ CO2 từ lò nung. Nêu được một hướng kèm giải thích là đạt.'],
            'reference' => 'Dữ liệu chuẩn đá trầm tích. Cấp hạt theo Wentworth: trên 2 mm là cuội và sỏi; 2 đến 0,0625 mm là cát; 0,0625 đến 0,004 mm là bột; dưới 0,004 mm là sét. Cuội kết: hạt trên 2 mm tròn cạnh gắn kết. Dăm kết: hạt trên 2 mm sắc cạnh. Cát kết: cỡ cát, nhám tay, có thể phân lớp xiên. Bột kết và sét kết: rất mịn, mặt trơn, dễ tách lớp. Đá vôi chứa hóa thạch: sủi bọt mạnh HCl, thấy vỏ sò, san hô, huệ biển, biển nông ấm. Travertin: carbonat kết tủa từ nước ngầm hoặc suối khoáng, nhiều lỗ hổng, phân dải màu, sủi HCl. Laterit: nâu đỏ, kết vón sắt nhôm, lỗ hổng tổ ong, không sủi HCl, là sản phẩm phong hóa nhiệt đới. Độ chọn lọc tốt và mài tròn cao ứng với vận chuyển xa và môi trường năng lượng ổn định.',
            'answer_hints' => 'Cát kết thạch anh tròn, chọn lọc tốt = trưởng thành (vận chuyển xa, phong hóa hóa học mạnh, khí hậu ẩm; môi trường gió/bãi biển); arkose/greywacke góc cạnh = chưa trưởng thành, nguồn gần, khí hậu khô/kiến tạo nâng nhanh. Đá vôi Kiên Lương: biển nông ấm, trong, Permi, rạn san hô. Laterit: phong hóa nhiệt đới rửa trôi Si, kiềm, tích tụ Fe–Al; kết vón khi mực nước ngầm dao động (oxi hóa), lộ ra cứng hóa. 75%/5%: trầm tích là lớp phủ mỏng trên bề mặt; vỏ chủ yếu magma + biến chất. Giảm phát thải: thay clinker bằng puzolan, tro bay, xỉ, đất sét nung (LC3), đá vôi nghiền mịn.'],
        4 => ['title' => 'Đá biến chất – tác nhân, có phiến/không phiến, đá mẹ, chu trình đá',
            'sections' => [
                $tbl('ghep', 'HĐ1 – Ghép đá mẹ → đá biến chất (3 cặp)', ['Đá mẹ (tên, nhóm)', 'Đá biến chất', 'Điều gì thay đổi (khoáng vật / hạt / cấu tạo)', 'Tác nhân chính'], 3, 'Cặp'),
                $tbl('mota', 'HĐ2 – Mô tả & định danh 7 mẫu đá biến chất', ['Có phiến / không', 'Kích thước hạt', 'Khoáng vật nhận ra', 'HCl / độ cứng', 'Đá mẹ', 'Mức độ, kiểu biến chất', 'Tên đá'], 7),
                $qs(['Vì sao mica trong schist xếp song song? Lực nào gây ra, theo phương nào so với mặt phiến?',
                     'Mẫu sủi HCl, tinh thể lấp lánh, không hóa thạch, không phân lớp: đá vôi hay marble? Lập luận.',
                     'Mô tả chu trình đá đầy đủ, ghi tên quá trình trên mỗi mũi tên (kể cả đường tắt).',
                     'Marble Thanh Hóa, Yên Bái làm đá ốp lát: liên hệ với khối xâm nhập / biến chất khu vực của vùng?']),
                $sdg('Serpentinit và đá siêu mafic biến chất là bể chứa tiềm năng khoáng hóa CO₂ (vd Núi Nưa, Thanh Hóa). Cần dữ liệu gì để đánh giá tiềm năng?'),
                $self(['Phân biệt phiến – không phiến', 'Xếp chuỗi slate → gneiss theo mức độ', 'Xác định đá mẹ của 7 mẫu', 'Vẽ/mô tả chu trình đá đầy đủ'])],
            'rubric' => $R,
            'answer_key' => ['q1' => 'Mica xếp song song do áp suất định hướng trong biến chất khu vực: khoáng vật dạng tấm tái kết tinh và xoay sao cho mặt phẳng của chúng vuông góc với phương ứng suất nén lớn nhất; vì vậy mặt phiến vuông góc với hướng nén.', 'q2' => 'Là marble. Lập luận: vẫn sủi bọt HCl nên thành phần là calcit như đá vôi, nhưng tinh thể calcit lớn, khít và lấp lánh do tái kết tinh, đồng thời mất hết hóa thạch và cấu tạo phân lớp vốn có của đá vôi trầm tích, đó là dấu hiệu đã qua biến chất.', 'q3' => 'Chu trình đá đầy đủ: magma nguội và kết tinh thành đá magma; mọi loại đá lộ ra bị phong hóa, xói mòn, vận chuyển, lắng đọng rồi nén ép và xi măng hóa thành đá trầm tích; đá chịu nhiệt độ và áp suất cao cùng dung dịch hoạt tính thì tái kết tinh thành đá biến chất; biến chất tiếp tục đến nóng chảy thì trở lại thành magma. Đường tắt: đá magma có thể biến chất trực tiếp, đá biến chất có thể bị phong hóa thành trầm tích.', 'q4' => 'Marble ở các vùng này là sản phẩm biến chất khu vực của thành tạo đá vôi Paleozoi, gắn với đới nâng và biến dạng cùng nhiệt từ các khối magma xâm nhập lân cận. Nhiệt độ và áp suất làm đá vôi tái kết tinh thành marble hạt thô, ít tạp chất nên đạt yêu cầu đá ốp lát.', 'sdg' => 'Dữ liệu cần: thành phần khoáng vật (hàm lượng olivin, serpentin, pyroxen giàu Mg), trữ lượng và bề dày khối đá, độ rỗng và độ thấm, điều kiện địa chất thủy văn, khoảng cách tới nguồn phát thải CO2, chi phí và tác động môi trường.'],
            'reference' => 'Dữ liệu chuẩn đá biến chất. Slate: phiến rất mịn, tách tấm phẳng, từ sét kết, biến chất thấp. Phyllit: phiến gợn sóng, ánh lụa do mica vi tinh, từ slate. Schist: phiến rõ, mica hạt nhìn thấy lấp lánh, có thể có granat, biến chất trung bình. Gneiss: phân dải sáng tối gồm thạch anh và feldspar xen mica hoặc amphibol, hạt thô, biến chất cao, đá mẹ granit hoặc sét kết. Marble: không phiến, tinh thể calcit lấp lánh, sủi bọt HCl, độ cứng 3, từ đá vôi hoặc dolomit. Quartzit: không phiến, độ cứng 7, vỡ xuyên hạt, ánh mỡ, từ cát kết thạch anh. Hornfels: không phiến, hạt rất mịn, sẫm, chắc, biến chất tiếp xúc từ sét kết. Tác nhân biến chất: nhiệt độ trên 150 đến 200 độ C, áp suất trên 1.500 bar, dung dịch hoạt tính.',
            'answer_hints' => 'Mica định hướng vuông góc với ứng suất nén cực đại (áp suất định hướng) trong biến chất khu vực; mặt phiến vuông góc σ1. Marble: tái kết tinh xóa hóa thạch và phân lớp, tinh thể calcit khít lấp lánh; đá vôi hạt mịn, có hóa thạch/phân lớp. Chu trình: nóng chảy, kết tinh, nâng–phong hóa–vận chuyển–lắng đọng, thành đá (nén, xi măng), biến chất (T, P, dung dịch), đường tắt: đá magma→biến chất, trầm tích→phong hóa lại, biến chất→phong hóa. Marble Yên Bái/Thanh Hóa: biến chất khu vực đá vôi Paleozoi dọc đới Sông Hồng/các khối xâm nhập. Dữ liệu: thành phần khoáng (olivin, serpentin), độ rỗng/thấm, khối lượng đá, nguồn CO₂ gần, địa chất thủy văn, chi phí.'],
        5 => ['title' => 'Bản đồ địa hình (1) – tỷ lệ, đường đồng mức, độ cao, độ dốc, dạng địa hình',
            'sections' => [
                ['id' => 'diem', 'type' => 'table', 'title' => 'Bài tập 1 – 6 điểm A–F trên bản đồ Suối Kiết 1:25.000', 'columns' => ['Tọa độ lưới cục bộ (km Đông; km Bắc)', 'Độ cao đọc được (m) & cách suy ra', 'Dạng địa hình'], 'rows' => ['A', 'B', 'C', 'D', 'E', 'F']],
                ['id' => 'doc', 'type' => 'table', 'title' => 'Bài tập 2 – Khoảng cách và độ dốc', 'columns' => ['Khoảng cách bản đồ (cm)', 'Khoảng cách thực (m)', 'Chênh cao Δh (m)', 'Độ dốc (%)', 'Góc dốc (°)', 'Nhận xét'], 'rows' => ['A → B', 'A → D', 'B → C', 'E → F']],
                $qs(['Sông Dinh chảy theo hướng nào? Dựa vào quy tắc nào?',
                     'Nêu vị trí sườn dốc nhất (S) và vùng thoải nhất (G); giải thích bằng khoảng cách giữa các đường đồng mức.',
                     'Đồi 252 m (A) và đồi 299 m (D): đồi nào có sườn phía nam dốc hơn? Chứng minh bằng số.',
                     'Vì sao mảnh bản đồ có thêm đường phụ nét đứt 110 m, 130 m ở vùng thấp phía nam?']),
                $sdg('Với ngành Kinh tế đất đai: vùng nào trên bản đồ phù hợp canh tác/định cư, vùng nào nên giữ rừng phòng hộ? Vì sao?'),
                $self(['Đổi tỷ lệ và đo khoảng cách thực', 'Nội suy độ cao giữa 2 đường đồng mức', 'Nhận diện 5 dạng địa hình', 'Tính độ dốc % và góc dốc'])],
            'rubric' => $rubric([['hd1', 'Bảng 6 điểm: tọa độ, độ cao, dạng địa hình', 3], ['bang', 'Bảng khoảng cách – độ dốc', 3], ['vd', 'Câu hỏi 1–4 & SDG', 3], ['td', 'Trình bày, lập luận', 1]]),
            'answer_key' => ['q1' => 'Sông Dinh chảy về phía nam đến tây nam. Căn cứ: đường đồng mức cắt qua thung lũng uốn thành chữ V có đỉnh chỉ về phía thượng nguồn (phía bắc và đông bắc), đồng thời độ cao giảm dần về phía nam, từ trên 140 m xuống khoảng 100 đến 110 m ở vùng bãi bồi.', 'q2' => 'Sườn dốc nhất ở sườn phía nam của đồi 252 m và đồi 299 m, nơi các đường đồng mức xếp sít nhau nhất. Vùng thoải nhất là dải 100 đến 120 m ven sông Dinh phía nam, nơi đường đồng mức cách nhau rất xa, phải vẽ thêm đường phụ 110 m và 130 m.', 'q3' => 'Phải so sánh bằng số: đo khoảng cách ngang từ đỉnh tới một đường đồng mức thấp hơn ở sườn nam của mỗi đồi rồi lấy chênh cao chia khoảng cách. Chấp nhận kết luận nào có kèm phép tính và đọc đúng mật độ đường đồng mức; thông thường sườn nam đồi 252 m dốc hơn vì hạ 110 đến 130 m trên quãng ngắn hơn.', 'q4' => 'Vì vùng thấp phía nam rất thoải: với khoảng cao đều 20 m các đường đồng mức cách nhau quá xa, không thể hiện được gờ thềm, trũng nhỏ và hướng dốc. Đường phụ nét đứt bước 10 m được thêm để mô tả chi tiết địa hình bằng phẳng đó.', 'sdg' => 'Phù hợp canh tác và định cư: dải thềm thoải khoảng 110 đến 140 m gần nguồn nước, địa hình bằng, độ dốc dưới 8 phần trăm, nhưng tránh bãi bồi sát lòng sông vì nguy cơ ngập. Nên giữ rừng phòng hộ: sườn đồi 252 m và 299 m độ dốc trên 15 phần trăm, nơi đường đồng mức dày, vì dễ xói mòn và trượt lở, đồng thời là vùng đầu nguồn sinh thủy.'],
            'reference' => 'Số liệu bản đồ Suối Kiết tỷ lệ 1:25.000, khoảng cao đều 20 m, đường phụ 10 m. Tọa độ lưới cục bộ và độ cao: A (1,24; 1,86) đỉnh 252 m; B (2,60; 0,35) bãi bồi khoảng 105 đến 110 m; C (3,34; 0,52) điểm độ cao 136 m; D (2,82; 3,02) đỉnh 299 m; E (1,90; 2,50) sườn bắc khoảng 190 đến 200 m; F (3,60; 1,90) sườn đông khoảng 150 đến 160 m. Chấp nhận sai lệch trong một khoảng cao đều nếu sinh viên trình bày cách nội suy đúng. Khoảng cách thực: A đến B 2.030 m tức 8,1 cm trên bản đồ; A đến D 1.965 m; B đến C 758 m; E đến F 1.803 m. Độ dốc tham khảo: A đến B khoảng 7 phần trăm tức 4 độ; A đến D khoảng 2,4 phần trăm; B đến C khoảng 3,8 phần trăm. Công thức: khoảng cách thực bằng khoảng cách bản đồ nhân mẫu số tỷ lệ; độ dốc phần trăm bằng chênh cao chia khoảng cách ngang nhân 100; góc dốc bằng arctang của chênh cao chia khoảng cách ngang.',
            'answer_hints' => 'Tỷ lệ 1:25.000: 1 cm = 250 m. A (1,24; 1,86) đỉnh 252 m; B (2,60; 0,35) bãi bồi ~105–110 m (giữa 100 và 110); C (3,34; 0,52) điểm độ cao 136 m; D (2,82; 3,02) đỉnh 299 m; E (1,90; 2,50) sườn bắc ~190–200 m; F (3,60; 1,90) sườn đông ~150–160 m (chấp nhận ±1 khoảng cao đều nếu lập luận nội suy đúng). Khoảng cách thực: AB 2.030 m (8,1 cm), AD 1.965 m, BC 758 m, EF 1.803 m. Độ dốc AB ≈ (252−107)/2030 ≈ 7% ≈ 4°; AD ≈ 47/1965 ≈ 2,4%; BC ≈ 29/758 ≈ 3,8%. Sông Dinh chảy về phía tây-nam/nam (chữ V của đường đồng mức chỉ ngược dòng về đông bắc; độ cao giảm về phía nam). Sườn dốc nhất: sườn nam đồi 299 m / đồi 252 m nơi đường dày; thoải: vùng 100–120 m ven sông. Đường phụ 10 m vì vùng thấp quá thoải, 20 m không đủ thể hiện. SDG: thềm thoải 110–140 m gần nước phù hợp canh tác/định cư nhưng tránh bãi bồi ngập; đồi dốc >15% giữ rừng chống xói mòn.'],
        6 => ['title' => 'Bản đồ địa hình (2) – mặt cắt A–B, phóng đại đứng & ôn tập tổng hợp',
            'sections' => [
                ['id' => 'giao', 'type' => 'table', 'title' => 'Mặt cắt A–B: giao điểm với đường đồng mức', 'columns' => ['Khoảng cách từ A (m)', 'Độ cao (m)', 'Ghi chú (đỉnh, sườn, suối…)'], 'rows' => ['1', '2', '3', '4', '5', '6', '7', '8']],
                $qs(['Hệ số phóng đại đứng của mặt cắt (ngang 1:25.000, đứng 1 cm = 20 m) là bao nhiêu? Nếu không phóng đại, chiều cao cả mặt cắt còn bao nhiêu mm?',
                     'Đoạn nào trên tuyến dốc nhất? Tính độ dốc trung bình đoạn đó và so với toàn tuyến A–B.',
                     'Mô tả 3–4 câu địa hình dọc A–B từ A đến B (đỉnh, sườn, chân sườn, bậc thềm, bãi bồi, lòng sông).']),
                ['id' => 'ontap', 'type' => 'table', 'title' => 'Ôn tập – thi thử 10 mẫu', 'columns' => ['Khoáng vật / Đá', 'Nhóm', '2 dấu hiệu quyết định', 'Tên'], 'rows' => array_map(fn($i) => 'Mẫu ' . $i, range(1, 10)), 'photos' => true],
                ['id' => 'sododd', 'type' => 'text', 'title' => 'Sơ đồ quyết định nhanh', 'prompt' => 'Điền tên đá cho các nhánh: magma xâm nhập sáng/muối tiêu/sẫm; phun trào sáng/xám/đen nặng/đen bóng/nhẹ nổi; trầm tích >2 mm tròn/góc, cát, mịn, hóa thạch+HCl; biến chất phiến mịn, ánh lụa, mica lớn, dải, HCl, cứng 7.'],
                $self(['Dựng mặt cắt từ bản đồ đồng mức', 'Tính phóng đại đứng', 'Định danh 10 mẫu bất kỳ trong 30 phút', 'Nêu 2 dấu hiệu quyết định mỗi mẫu'])],
            'rubric' => $rubric([['hd1', 'Bảng giao điểm mặt cắt A–B', 3], ['vd', 'Câu hỏi 1–3', 3], ['bang', 'Thi thử 10 mẫu + sơ đồ quyết định', 3], ['td', 'Trình bày', 1]]),
            'answer_key' => ['q1' => 'Phóng đại đứng bằng tỷ lệ đứng chia tỷ lệ ngang: trục đứng 1 cm ứng 20 m tức 1:2.000, trục ngang 1:25.000, vậy hệ số là 12,5 lần. Nếu vẽ không phóng đại, chênh cao toàn tuyến khoảng 150 m chỉ cao 150 m chia 25.000 bằng 6 mm.', 'q2' => 'Đoạn dốc nhất là đoạn đầu từ A, khoảng 0 đến 700 m, hạ từ 252 m xuống khoảng 120 m, độ dốc trung bình khoảng 18 đến 19 phần trăm tức 10 đến 11 độ. Toàn tuyến A đến B dài 2.030 m với chênh cao khoảng 145 m nên độ dốc trung bình chỉ khoảng 7 phần trăm tức 4 độ; đoạn đầu dốc gấp khoảng 2,5 lần mức trung bình.', 'q3' => 'Trình tự đúng từ A đến B: đỉnh đồi A cao 252 m; sườn dốc đều đổ về phía đông nam với đường đồng mức dày; chân sườn ở khoảng 140 m độ dốc giảm hẳn; tiếp đến bề mặt thềm thoải lượn sóng ở 110 đến 120 m; cuối cùng là bãi bồi thấp và lòng sông Dinh tại B khoảng 105 đến 110 m.', 'sododd' => 'Magma xâm nhập: sáng là granit, muối tiêu là diorit, sẫm là gabro. Phun trào: sáng là rhyolit, xám là andesit, đen nặng là basalt, đen bóng thủy tinh là obsidian, nhẹ nổi trên nước là đá bọt. Trầm tích: hạt trên 2 mm tròn cạnh là cuội kết, góc cạnh là dăm kết, cỡ cát là cát kết, rất mịn là bột kết hoặc sét kết, có hóa thạch và sủi HCl là đá vôi. Biến chất: phiến rất mịn là slate, ánh lụa là phyllit, mica hạt lớn lấp lánh là schist, phân dải sáng tối là gneiss, sủi HCl và tinh thể lấp lánh là marble, cứng 7 vỡ xuyên hạt là quartzit.'],
            'reference' => 'Mặt cắt A đến B dài 2.030 m, từ đỉnh A 252 m tới bãi bồi B khoảng 105 đến 110 m. Giao điểm với đường đồng mức tính từ A: 118 m ứng cao độ 240; 175 m ứng 220; 242 m ứng 200; 334 m ứng 180; 418 m ứng 160; 636 m ứng 140; 704 m ứng 120; sau đó địa hình thoải, các giao điểm ở 939, 1.218, 1.259, 1.322 và 1.889 m đều ứng cao độ 120. Chấp nhận sai lệch khoảng cách dưới 50 m và cao độ trong một khoảng cao đều. Phóng đại đứng của lưới mặt cắt là 12,5 lần.',
            'answer_hints' => 'Giao điểm từ A (252 m): 118 m→240; 175→220; 242→200; 334→180; 418→160; 636→140; 704→120; rồi dao động 100–120 (939, 1218, 1259, 1322, 1889 m đều 120) đến B ~105–110 m; tổng 2.030 m. VE = 25.000/2.000 = 12,5×; không phóng đại: 150 m chênh cao → 6 mm. Dốc nhất: 0–700 m từ A (≈132 m/700 m ≈ 19% ≈ 11°) so với toàn tuyến ≈ 7%. Mô tả: đỉnh A → sườn dốc đều hướng ĐN → chân sườn ~140 m → bậc thềm thoải 110–120 m lượn sóng → bãi bồi và lòng sông Dinh tại B. Sơ đồ: granit/diorit/gabro; rhyolit/andesit/basalt/obsidian/đá bọt; cuội kết/dăm kết, cát kết, bột–sét kết, đá vôi hóa thạch; slate, phyllit, schist, gneiss, marble, quartzit. Thi thử: chấm theo tên đúng + 2 dấu hiệu quan sát được.'],
        7 => ['title' => 'Luyện thi cuối khóa – nhận diện khoáng vật & đá (3 phút/mẫu)',
            'max_attempts' => 0, 'score_policy' => 'BEST',
            'exam' => ['sec_per_sample' => 180, 'max_samples' => 10, 'grace_sec' => 60,
                       'bonus' => ['step' => 5, 'add' => 0.25, 'cap' => 1.0, 'min_level' => 0.75], 'key' => []],
            'sections' => [
                ['id' => 'nhandien', 'type' => 'table', 'layout' => 'specimens', 'photos' => true,
                 'title' => 'Bảng nhận diện khoáng vật / đá (theo mẫu bài thi ĐG1.1)',
                 'columns' => array_values(KHTD_EXAM_FIELDS), 'fields' => array_keys(KHTD_EXAM_FIELDS),
                 'rows' => array_map(fn($i) => 'Mẫu ' . $i, range(1, KHTD_EXAM_MAX_SAMPLES))],
            ],
            'rubric' => ['criteria' => array_map(fn($i) => ['id' => 'm' . $i, 'name' => 'Mẫu ' . $i, 'max' => 1], range(1, KHTD_EXAM_MAX_SAMPLES))],
            'rubric_text' => [
                'da' => ['1' => 'Đúng tên đá + có số hiệu + đúng nhóm đá + đúng kiến trúc + đủ và đúng khoáng vật chính + đúng đặc điểm nhận diện',
                         '0.75' => 'Đúng tên + số hiệu + nhóm đá + kiến trúc + khoáng vật chính',
                         '0.5' => 'Đúng tên + số hiệu + nhóm đá + kiến trúc', '0.25' => 'Đúng tên + có số hiệu', '0' => 'Sai tên đá hoặc không ghi số hiệu'],
                'kv' => ['1' => 'Có số hiệu + đúng tên + thành phần hóa học + độ cứng + cát khai + (vết vạch / màu / tính chất khác)',
                         '0.75' => 'Số hiệu + tên + thành phần hóa học + độ cứng + cát khai',
                         '0.5' => 'Số hiệu + tên + thành phần hóa học + (độ cứng hoặc cát khai)',
                         '0.25' => 'Số hiệu + tên + (thành phần hóa học hoặc độ cứng hoặc cát khai)', '0' => 'Không ghi số hiệu hoặc sai tên khoáng vật'],
            ],
            'reference' => 'Bộ tri thức chuẩn: api/lib/khtd_kb.php (giáo trình thực tập Địa chất đại cương – BM Địa chất cơ sở).',
        ],
    ];
}
