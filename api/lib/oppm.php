<?php
declare(strict_types=1);

/**
 * api/lib/oppm.php — Phân hệ "Thực hành kỹ năng và quản lý dự án trên một trang (OPPM)", giai đoạn 1
 * (thiết kế docs/08-THIETKE-OPPM.md, hợp đồng API docs/04 mục 46, CSDL db/migrations/012-oppm.sql).
 *
 * Giai đoạn 1 gồm: đăng nhập người học (MSSV + mã lớp OPPM 6 ký tự, token Kind 'OPPM'), Thỏa thuận tham gia /
 * Cam kết bảo mật (chưa chấp thuận thì không dùng được), nhật ký hoạt động, bộ bài tập kỹ năng cơ bản KC1–KC4
 * chấm online, giảng viên duyệt điểm có căn cứ.
 *
 * Quy ước của phân hệ:
 *   - Phần chấm tự động gọi là "hệ thống" (cột Sys*, nguồn SYS). Trắc nghiệm: điểm chính thức ngay.
 *     Thực hành, sản phẩm: hệ thống đề xuất theo các kiểm tra khai báo trong bài (checks), GV duyệt mới chính thức.
 *   - Mọi thao tác của người học ghi oppm_activity (chỉ INSERT); mọi lần GV xem dữ liệu người học, sửa điểm
 *     ghi audit_log. Không lưu IP/thiết bị trong bảng oppm_*.
 *   - Mỗi điểm chính thức ghi thêm một dòng oppm_rubric_scores kèm EvidenceJSON (căn cứ).
 */

const OPPM_TOKEN_TTL = 6 * 3600;        // phiên người học 6 giờ
const OPPM_CODE_LEN = 6;                // mã lớp OPPM
const OPPM_ANSWERS_MAX = 200000;        // byte, bài làm một lần
const OPPM_SKILLS = ['KC1' => 'Đặt mục tiêu', 'KC2' => 'Quản lý thời gian', 'KC3' => 'Đọc và tìm tài liệu', 'KC4' => 'Viết và trình bày văn bản'];
const OPPM_CLIENT_VERBS = ['viewed', 'read'];
const OPPM_CLIENT_OBJECTS = ['page', 'exercise', 'agreement', 'guide', 'activity'];

/* ------------------------------------------------------------------ */
/* Tiện ích chung                                                       */
/* ------------------------------------------------------------------ */

function oppm_json($v): string
{
    return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/** Ghi một dòng nhật ký học tập. Không làm hỏng nghiệp vụ chính nếu lỗi. Trả ActivityID hoặc 0. */
function oppm_log(string $cohortId, ?string $learnerId, string $verb, string $objectType, ?string $objectId = null,
                  $data = null, ?int $durationSec = null, ?string $projectId = null, ?int $periodNo = null): int
{
    try {
        $st = db()->prepare(
            'INSERT INTO oppm_activity (CohortID, ProjectID, LearnerID, Verb, ObjectType, ObjectID, PeriodNo, DurationSec, DataJSON) ' .
            'VALUES (:c, :p, :l, :v, :t, :o, :n, :d, :j)'
        );
        $st->execute(['c' => $cohortId, 'p' => $projectId, 'l' => $learnerId, 'v' => $verb, 't' => $objectType, 'o' => $objectId,
                      'n' => $periodNo, 'd' => $durationSec, 'j' => $data !== null ? oppm_json($data) : null]);
        return (int) db()->lastInsertId();
    } catch (Throwable $e) {
        error_log('oppm_log: ' . $e->getMessage());
        return 0;
    }
}

function oppm_cohort(string $cohortId): array
{
    $st = db()->prepare("SELECT * FROM oppm_cohorts WHERE CohortID = :c AND Status = 'ACTIVE' LIMIT 1");
    $st->execute(['c' => $cohortId]);
    $row = $st->fetch();
    if (!$row) throw new RuntimeException('Không tìm thấy lớp OPPM này.');
    return $row;
}

/** Văn bản đang hiệu lực mới nhất cho đối tượng và cấp học. */
function oppm_agreement_active(string $audience, string $level = 'DH'): ?array
{
    $st = db()->prepare(
        "SELECT * FROM oppm_agreements WHERE Audience = :a AND Status = 'ACTIVE' AND EffectiveAt <= NOW() " .
        "AND Level IN ('ALL', :l) ORDER BY EffectiveAt DESC, CreatedAt DESC LIMIT 1"
    );
    $st->execute(['a' => $audience, 'l' => $level]);
    return $st->fetch() ?: null;
}

function oppm_acceptance(string $agreementId, string $partyType, string $partyId, ?string $cohortId): ?array
{
    $sql = 'SELECT * FROM oppm_agreement_acceptances WHERE AgreementID = :a AND PartyType = :t AND PartyID = :p AND ' .
           ($cohortId === null ? 'CohortID IS NULL' : 'CohortID = :c') . ' ORDER BY AcceptedAt DESC LIMIT 1';
    $args = ['a' => $agreementId, 't' => $partyType, 'p' => $partyId];
    if ($cohortId !== null) $args['c'] = $cohortId;
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st->fetch() ?: null;
}

function oppm_agreement_public(?array $a): ?array
{
    if (!$a) return null;
    return ['agreementId' => $a['AgreementID'], 'code' => $a['Code'], 'version' => $a['Version'], 'title' => $a['Title'],
            'body' => $a['BodyMD'], 'effectiveAt' => $a['EffectiveAt']];
}

function oppm_random_code(int $len): string
{
    $alpha = 'ACDEFGHJKMNPQRTUVWXY34679';
    try {
        $alpha = (string) (app_config()['app']['code_alphabet'] ?? $alpha);
    } catch (Throwable $e) {
    }
    $code = '';
    for ($i = 0; $i < $len; $i++) $code .= $alpha[random_int(0, strlen($alpha) - 1)];
    return $code;
}

/** So khớp họ tên khi ký: chuẩn hoá Unicode NFC (Unikey "Unicode tổ hợp" gõ ra dạng tách dấu), gộp khoảng trắng, không phân biệt hoa thường. */
function oppm_same_name(string $a, string $b): bool
{
    $n = static function (string $x): string {
        if (class_exists('Normalizer')) $x = (string) Normalizer::normalize($x, Normalizer::FORM_C);
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $x)));
    };
    return $n($a) !== '' && $n($a) === $n($b);
}

/** Số chữ (tách theo khoảng trắng). */
function oppm_words(string $s): int
{
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    return $s === '' ? 0 : count(explode(' ', $s));
}

/* ------------------------------------------------------------------ */
/* Người học: xác thực                                                  */
/* ------------------------------------------------------------------ */

/** Báo rõ khi CSDL chưa có cấu trúc OPPM hiện hành (chưa chạy, hoặc còn bản nháp đầu của migration 012). */
function oppm_require_schema(): void
{
    if (!oppm_tables_ready()) {
        throw new RuntimeException('Phân hệ OPPM chưa sẵn sàng: cần chạy migration 012 bản hiện hành (php tools/migrate.php --yes, hoặc dán db/phpmyadmin/012-oppm.sql). Xem docs/04 mục 46.');
    }
}

/** @return array{learnerId:string, source:string, refId:string, name:string, level:string, mssv:string, email:string, researchConsent:bool} */
function oppm_require_learner(string $token): array
{
    oppm_require_schema();
    $token = trim($token);
    $msg = 'Phiên làm việc đã hết hạn. Vui lòng đăng nhập lại bằng MSSV và mã lớp.';
    if ($token === '') throw new RuntimeException($msg);
    $st = db()->prepare(
        "SELECT l.*, s.MSSV, s.Email FROM auth_tokens t JOIN oppm_learners l ON l.LearnerID = t.SubjectID " .
        "LEFT JOIN students s ON (l.Source = 'SV' AND s.StudentID = l.RefID) " .
        "WHERE t.Token = :t AND t.Kind = 'OPPM' AND t.ExpiresAt > NOW() AND l.Status = 'ACTIVE' LIMIT 1"
    );
    $st->execute(['t' => $token]);
    $r = $st->fetch();
    if (!$r) throw new RuntimeException($msg);
    return ['learnerId' => (string) $r['LearnerID'], 'source' => (string) $r['Source'], 'refId' => (string) $r['RefID'],
            'name' => (string) $r['DisplayName'], 'level' => (string) $r['Level'], 'mssv' => (string) ($r['MSSV'] ?? ''),
            'email' => (string) ($r['Email'] ?? ''), 'researchConsent' => (int) $r['ResearchConsent'] === 1];
}

/** Người học phải là thành viên lớp OPPM; với SV còn phải đang ghi danh lớp gốc. */
function oppm_require_member(array $me, string $cohortId): array
{
    $c = oppm_cohort($cohortId);
    $st = db()->prepare("SELECT 1 FROM oppm_cohort_members WHERE CohortID = :c AND LearnerID = :l AND Status = 'ACTIVE' LIMIT 1");
    $st->execute(['c' => $cohortId, 'l' => $me['learnerId']]);
    if (!$st->fetch()) throw new RuntimeException('Bạn không thuộc lớp OPPM này.');
    if ($me['source'] === 'SV' && !empty($c['ClassID'])) {
        $e = db()->prepare("SELECT 1 FROM enrollments WHERE StudentID = :s AND ClassID = :c AND Status = 'ACTIVE' LIMIT 1");
        $e->execute(['s' => $me['refId'], 'c' => $c['ClassID']]);
        if (!$e->fetch()) throw new RuntimeException('Bạn không còn trong danh sách lớp này.');
    }
    return $c;
}

/** Trạng thái Thỏa thuận của người học trong lớp: văn bản hiện hành + đã chấp thuận chưa. */
function oppm_learner_agreement_state(array $me, array $cohort): array
{
    $a = oppm_agreement_active('LEARNER', (string) $cohort['Level']);
    if (!$a) return ['agreement' => null, 'accepted' => false, 'acceptedAt' => null, 'researchOptIn' => false];
    $acc = oppm_acceptance((string) $a['AgreementID'], 'LEARNER', $me['learnerId'], (string) $cohort['CohortID']);
    $ok = $acc && hash_equals((string) $acc['BodySha256'], (string) $a['BodySha256']);
    return ['agreement' => $a, 'accepted' => (bool) $ok, 'acceptedAt' => $ok ? $acc['AcceptedAt'] : null,
            'researchOptIn' => $ok && (int) $acc['ResearchOptIn'] === 1 && $acc['WithdrawnAt'] === null];
}

/** Ngữ cảnh người học cho mọi action sau đăng nhập. $needAgreement = true: chặn khi chưa chấp thuận. */
function oppm_learner_ctx(array $params, bool $needAgreement = true): array
{
    $me = oppm_require_learner((string) ($params['token'] ?? ''));
    $cohortId = trim((string) ($params['cohortId'] ?? ''));
    $cohort = oppm_require_member($me, $cohortId);
    $state = oppm_learner_agreement_state($me, $cohort);
    if ($needAgreement && !$state['accepted']) {
        throw new RuntimeException('Bạn cần đọc và chấp thuận Thỏa thuận tham gia trước khi làm bài.');
    }
    return [$me, $cohort, $state];
}

/* ------------------------------------------------------------------ */
/* Người học: đăng nhập, thỏa thuận, nhật ký                            */
/* ------------------------------------------------------------------ */

/** POST oppmLogin {mssv, code} — MSSV (có trong lớp gốc) + mã lớp OPPM 6 ký tự do GV phát. */
function action_oppm_login(array $params): void
{
    oppm_require_schema();
    $ip = rate_limit_client_ip();
    rate_limit_guard('oppm_login_ip', $ip);
    $bad = static function (string $m) use ($ip): void { rate_limit_record('oppm_login_ip', $ip); api_fail($m); };
    $mssv = trim((string) ($params['mssv'] ?? ''));
    $code = strtoupper(preg_replace('/\s+/', '', (string) ($params['code'] ?? '')) ?? '');
    if (!preg_match('/^[A-Z0-9]{' . OPPM_CODE_LEN . '}$/', $code)) { $bad('Mã lớp gồm ' . OPPM_CODE_LEN . ' ký tự.'); return; }
    $st = db()->prepare("SELECT * FROM oppm_cohorts WHERE JoinCode = :c AND Status = 'ACTIVE' AND (JoinCodeExpiresAt IS NULL OR JoinCodeExpiresAt > NOW()) LIMIT 1");
    $st->execute(['c' => $code]);
    $cohort = $st->fetch();
    if (!$cohort || (string) $cohort['Source'] !== 'SV' || empty($cohort['ClassID'])) {
        $bad('Mã lớp không đúng hoặc đã hết hạn. Hỏi giảng viên mã lớp OPPM.'); return;
    }
    $who = identify_student($mssv, (string) $cohort['ClassID']);
    if (!$who['ok']) { $bad((string) $who['reason']); return; }
    $student = $who['student'];

    $learnerId = db_transaction(static function (PDO $pdo) use ($student, $cohort): string {
        $q = $pdo->prepare("SELECT LearnerID FROM oppm_learners WHERE Source = 'SV' AND RefID = :r LIMIT 1");
        $q->execute(['r' => $student['StudentID']]);
        $lid = (string) ($q->fetchColumn() ?: '');
        if ($lid === '') {
            $lid = new_id('LRN');
            $pdo->prepare("INSERT INTO oppm_learners (LearnerID, Source, RefID, DisplayName, Level) VALUES (:id, 'SV', :r, :n, :lv)")
                ->execute(['id' => $lid, 'r' => $student['StudentID'], 'n' => $student['FullName'], 'lv' => $cohort['Level']]);
        } else {
            $pdo->prepare('UPDATE oppm_learners SET DisplayName = :n WHERE LearnerID = :id')->execute(['n' => $student['FullName'], 'id' => $lid]);
        }
        $pdo->prepare("INSERT INTO oppm_cohort_members (CohortID, LearnerID) VALUES (:c, :l) ON DUPLICATE KEY UPDATE Status = 'ACTIVE'")
            ->execute(['c' => $cohort['CohortID'], 'l' => $lid]);
        return $lid;
    });

    $token = issue_token('OPPM', $learnerId, OPPM_TOKEN_TTL);
    oppm_log((string) $cohort['CohortID'], $learnerId, 'logged_in', 'page', 'login');
    api_ok(['token' => $token, 'cohortId' => $cohort['CohortID'], 'cohortLabel' => $cohort['Label'], 'name' => $student['FullName'],
            'mssv' => $student['MSSV'], 'expiresIn' => OPPM_TOKEN_TTL]);
}

/** GET oppmMe {token, cohortId} — hồ sơ, lớp, trạng thái Thỏa thuận (kèm toàn văn khi chưa chấp thuận). */
function action_oppm_me(array $params): void
{
    [$me, $cohort, $state] = oppm_learner_ctx($params, false);
    api_ok([
        'learner' => ['name' => $me['name'], 'mssv' => $me['mssv'], 'email' => $me['email'], 'level' => $me['level']],
        'cohort' => ['cohortId' => $cohort['CohortID'], 'label' => $cohort['Label'], 'level' => $cohort['Level']],
        'agreement' => oppm_agreement_public($state['agreement']),
        'accepted' => $state['accepted'], 'acceptedAt' => $state['acceptedAt'], 'researchOptIn' => $state['researchOptIn'],
        'skills' => OPPM_SKILLS,
    ]);
}

/** POST oppmAccept {token, cohortId, agreementId, signerName, researchOptIn} — chấp thuận Thỏa thuận tham gia. */
function action_oppm_accept(array $params): void
{
    [$me, $cohort, $state] = oppm_learner_ctx($params, false);
    $a = $state['agreement'];
    if (!$a) { api_fail('Chưa có Thỏa thuận tham gia hiệu lực. Báo giảng viên.'); return; }
    if ((string) ($params['agreementId'] ?? '') !== (string) $a['AgreementID']) {
        api_fail('Văn bản đã có phiên bản mới. Tải lại trang để đọc bản mới nhất.'); return;
    }
    $signer = trim((string) ($params['signerName'] ?? ''));
    if (!oppm_same_name($signer, $me['name'])) {
        api_fail('Gõ đúng họ tên của bạn (' . $me['name'] . ') để xác nhận.'); return;
    }
    $opt = !empty($params['researchOptIn']) ? 1 : 0;
    db_transaction(static function (PDO $pdo) use ($a, $me, $cohort, $signer, $opt): void {
        $pdo->prepare('DELETE FROM oppm_agreement_acceptances WHERE AgreementID = :a AND PartyType = \'LEARNER\' AND PartyID = :p AND CohortID = :c')
            ->execute(['a' => $a['AgreementID'], 'p' => $me['learnerId'], 'c' => $cohort['CohortID']]);
        $pdo->prepare('INSERT INTO oppm_agreement_acceptances (AcceptanceID, AgreementID, PartyType, PartyID, CohortID, SignerName, BodySha256, ResearchOptIn) ' .
                      "VALUES (:id, :a, 'LEARNER', :p, :c, :n, :h, :o)")
            ->execute(['id' => new_id('OAC'), 'a' => $a['AgreementID'], 'p' => $me['learnerId'], 'c' => $cohort['CohortID'],
                       'n' => $signer, 'h' => $a['BodySha256'], 'o' => $opt]);
        $pdo->prepare('UPDATE oppm_learners SET ResearchConsent = :o, ConsentAt = NOW() WHERE LearnerID = :l')->execute(['o' => $opt, 'l' => $me['learnerId']]);
    });
    oppm_log((string) $cohort['CohortID'], $me['learnerId'], 'accepted', 'agreement', (string) $a['AgreementID'],
             ['code' => $a['Code'], 'version' => $a['Version'], 'researchOptIn' => $opt]);
    api_ok(['accepted' => true, 'researchOptIn' => $opt === 1]);
}

/** POST oppmResearch {token, cohortId, optIn} — đổi tuỳ chọn dữ liệu nghiên cứu (rút lại bất kỳ lúc nào). */
function action_oppm_research(array $params): void
{
    [$me, $cohort, $state] = oppm_learner_ctx($params, true);
    $opt = !empty($params['optIn']) ? 1 : 0;
    $acc = oppm_acceptance((string) $state['agreement']['AgreementID'], 'LEARNER', $me['learnerId'], (string) $cohort['CohortID']);
    db()->prepare('UPDATE oppm_agreement_acceptances SET ResearchOptIn = :o, WithdrawnAt = ' . ($opt ? 'NULL' : 'NOW()') . ' WHERE AcceptanceID = :id')
        ->execute(['o' => $opt, 'id' => $acc['AcceptanceID']]);
    db()->prepare('UPDATE oppm_learners SET ResearchConsent = :o, ConsentAt = NOW() WHERE LearnerID = :l')->execute(['o' => $opt, 'l' => $me['learnerId']]);
    oppm_log((string) $cohort['CohortID'], $me['learnerId'], $opt ? 'opted_in' : 'withdrew', 'agreement', (string) $acc['AgreementID']);
    api_ok(['researchOptIn' => $opt === 1]);
}

/** POST oppmLog {token, cohortId, verb, objectType, objectId?, durationSec?} — trang ghi lượt xem/đọc. */
function action_oppm_log(array $params): void
{
    [$me, $cohort, $state] = oppm_learner_ctx($params, false);
    $verb = (string) ($params['verb'] ?? '');
    $type = (string) ($params['objectType'] ?? '');
    if (!in_array($verb, OPPM_CLIENT_VERBS, true) || !in_array($type, OPPM_CLIENT_OBJECTS, true)) { api_fail('Loại hoạt động không hợp lệ.'); return; }
    // Chưa chấp thuận Thỏa thuận: chỉ ghi lượt xem chính văn bản Thỏa thuận (căn cứ người học đã được cho đọc).
    if (!$state['accepted'] && $type !== 'agreement') { api_fail('Bạn cần chấp thuận Thỏa thuận tham gia trước.'); return; }
    $obj = mb_substr(trim((string) ($params['objectId'] ?? '')), 0, 40);
    $dur = isset($params['durationSec']) ? max(0, min(3600, (int) $params['durationSec'])) : null;
    oppm_log((string) $cohort['CohortID'], $me['learnerId'], $verb, $type, $obj !== '' ? $obj : null, null, $dur);
    api_ok(['logged' => true]);
}

/** Dòng nhật ký dạng công khai cho người học và GV. */
function oppm_activity_rows(string $cohortId, string $learnerId, int $limit = 500): array
{
    $st = db()->prepare('SELECT ActivityID, Verb, ObjectType, ObjectID, DurationSec, DataJSON, CreatedAt FROM oppm_activity ' .
                        'WHERE CohortID = :c AND LearnerID = :l ORDER BY ActivityID DESC LIMIT ' . max(1, min(2000, $limit)));
    $st->execute(['c' => $cohortId, 'l' => $learnerId]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = ['id' => (int) $r['ActivityID'], 'verb' => $r['Verb'], 'objectType' => $r['ObjectType'], 'objectId' => $r['ObjectID'],
                  'durationSec' => $r['DurationSec'] !== null ? (int) $r['DurationSec'] : null,
                  'data' => $r['DataJSON'] ? json_decode((string) $r['DataJSON'], true) : null, 'at' => $r['CreatedAt']];
    }
    return $out;
}

/** GET oppmMyActivity {token, cohortId} — người học xem toàn bộ nhật ký của mình (minh bạch, căn cứ chấm). */
function action_oppm_my_activity(array $params): void
{
    [$me, $cohort] = oppm_learner_ctx($params, false);
    api_ok(['activity' => oppm_activity_rows((string) $cohort['CohortID'], $me['learnerId'])]);
}

/* ------------------------------------------------------------------ */
/* Bài tập kỹ năng cơ bản                                               */
/* ------------------------------------------------------------------ */

function oppm_exercise_row(string $exerciseId): array
{
    $st = db()->prepare("SELECT * FROM oppm_exercises WHERE ExerciseID = :e AND Status = 'ACTIVE' LIMIT 1");
    $st->execute(['e' => $exerciseId]);
    $r = $st->fetch();
    if (!$r) throw new RuntimeException('Không tìm thấy bài tập.');
    $r['schema'] = json_decode((string) $r['SchemaJSON'], true) ?: [];
    return $r;
}

function oppm_cohort_exercise(string $cohortId, string $exerciseId): array
{
    $st = db()->prepare('SELECT * FROM oppm_cohort_exercises WHERE CohortID = :c AND ExerciseID = :e LIMIT 1');
    $st->execute(['c' => $cohortId, 'e' => $exerciseId]);
    $r = $st->fetch();
    if (!$r || $r['Status'] === 'HIDDEN') throw new RuntimeException('Bài tập này chưa được giao cho lớp.');
    return $r;
}

function oppm_ce_open(array $ce): bool
{
    if ($ce['Status'] !== 'OPEN') return false;
    $now = time();
    if (!empty($ce['OpenAt']) && strtotime((string) $ce['OpenAt']) > $now) return false;
    if (!empty($ce['CloseAt']) && strtotime((string) $ce['CloseAt']) < $now) return false;
    return true;
}

/** Điểm hiệu lực của một lần làm: FINAL → FinalScore; QUIZ đã chấm → SysScore; còn lại null (chờ GV). */
function oppm_effective_score(array $sub, string $kind): ?float
{
    if ($sub['Status'] === 'FINAL' && $sub['FinalScore'] !== null) return (float) $sub['FinalScore'];
    return null;
}

/** Tóm tắt các lần làm theo chính sách lấy điểm. */
function oppm_attempts_summary(array $ce, string $kind, array $subs): array
{
    $submitted = array_values(array_filter($subs, static fn ($s) => $s['Status'] !== 'DRAFT'));
    $draft = null;
    foreach ($subs as $s) if ($s['Status'] === 'DRAFT') $draft = $s;
    $scores = [];
    foreach ($submitted as $s) { $v = oppm_effective_score($s, $kind); if ($v !== null) $scores[(int) $s['AttemptNo']] = $v; }
    $score = null;
    if ($scores) {
        if ($ce['ScorePolicy'] === 'LAST') { ksort($scores); $score = end($scores); } else { $score = max($scores); }
    }
    $pending = count(array_filter($submitted, static fn ($s) => in_array($s['Status'], ['SUBMITTED', 'SYS_GRADED'], true)));
    $max = (int) $ce['MaxAttempts'];
    return ['submitted' => count($submitted), 'maxAttempts' => $max, 'canStartNew' => $max === 0 || count($submitted) < $max,
            'hasDraft' => $draft !== null, 'score' => $score, 'pending' => $pending];
}

function oppm_learner_subs(string $cohortId, string $exerciseId, string $learnerId): array
{
    $st = db()->prepare('SELECT * FROM oppm_exercise_submissions WHERE CohortID = :c AND ExerciseID = :e AND LearnerID = :l ORDER BY AttemptNo');
    $st->execute(['c' => $cohortId, 'e' => $exerciseId, 'l' => $learnerId]);
    return $st->fetchAll();
}

/** Lược đáp án khỏi schema cho người học (trừ khi đã nộp — khi đó hiện giải thích của lần đã nộp). */
function oppm_schema_for_learner(array $schema, string $kind): array
{
    if ($kind === 'QUIZ') {
        foreach ($schema['questions'] ?? [] as $i => $q) { unset($schema['questions'][$i]['answer'], $schema['questions'][$i]['explain']); }
    }
    unset($schema['rubric']);
    if (isset($schema['checks'])) {
        $schema['checks'] = array_map(static fn ($c) => ['msg' => $c['msg'] ?? '', 'points' => $c['points'] ?? 1], $schema['checks']);
    }
    return $schema;
}

function oppm_sub_public(array $s): array
{
    return ['submissionId' => $s['SubmissionID'], 'attemptNo' => (int) $s['AttemptNo'], 'status' => $s['Status'],
            'answers' => json_decode((string) $s['AnswersJSON'], true) ?: [],
            'sysScore' => $s['SysScore'] !== null ? (float) $s['SysScore'] : null,
            'sys' => $s['SysJSON'] ? json_decode((string) $s['SysJSON'], true) : null,
            'finalScore' => $s['FinalScore'] !== null ? (float) $s['FinalScore'] : null, 'finalNote' => $s['FinalNote'],
            'startedAt' => $s['StartedAt'], 'submittedAt' => $s['SubmittedAt'], 'gradedAt' => $s['GradedAt']];
}

/** GET oppmExercises {token, cohortId} — danh sách bài được giao theo 4 kỹ năng, kèm tình trạng của tôi. */
function action_oppm_exercises(array $params): void
{
    [$me, $cohort] = oppm_learner_ctx($params);
    $st = db()->prepare("SELECT e.ExerciseID, e.SkillCode, e.Code, e.Title, e.Kind, e.SortOrder, ce.* FROM oppm_cohort_exercises ce " .
                        "JOIN oppm_exercises e ON e.ExerciseID = ce.ExerciseID AND e.Status = 'ACTIVE' " .
                        "WHERE ce.CohortID = :c AND ce.Status <> 'HIDDEN' ORDER BY e.SkillCode, e.SortOrder");
    $st->execute(['c' => $cohort['CohortID']]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $subs = oppm_learner_subs((string) $cohort['CohortID'], (string) $r['ExerciseID'], $me['learnerId']);
        $out[] = ['exerciseId' => $r['ExerciseID'], 'skill' => $r['SkillCode'], 'code' => $r['Code'], 'title' => $r['Title'], 'kind' => $r['Kind'],
                  'open' => oppm_ce_open($r), 'openAt' => $r['OpenAt'], 'closeAt' => $r['CloseAt'],
                  'summary' => oppm_attempts_summary($r, (string) $r['Kind'], $subs)];
    }
    api_ok(['exercises' => $out, 'skills' => OPPM_SKILLS, 'basic' => oppm_basic_scores($out)]);
}

/** Điểm từng kỹ năng KC = trung bình các bài đã có điểm chính thức; C = trung bình các KC có điểm. */
function oppm_basic_scores(array $list): array
{
    $by = [];
    foreach ($list as $x) if ($x['summary']['score'] !== null) $by[$x['skill']][] = (float) $x['summary']['score'];
    $skills = [];
    foreach (array_keys(OPPM_SKILLS) as $k) $skills[$k] = isset($by[$k]) ? round(array_sum($by[$k]) / count($by[$k]), 2) : null;
    $have = array_values(array_filter($skills, static fn ($v) => $v !== null));
    return ['skills' => $skills, 'c' => $have ? round(array_sum($have) / count($have), 2) : null];
}

/** GET oppmExercise {token, cohortId, exerciseId} — đề (đã lược đáp án), bản nháp, các lần đã nộp. */
function action_oppm_exercise(array $params): void
{
    [$me, $cohort] = oppm_learner_ctx($params);
    $ex = oppm_exercise_row((string) ($params['exerciseId'] ?? ''));
    $ce = oppm_cohort_exercise((string) $cohort['CohortID'], (string) $ex['ExerciseID']);
    $subs = oppm_learner_subs((string) $cohort['CohortID'], (string) $ex['ExerciseID'], $me['learnerId']);
    $draft = null; $history = [];
    foreach ($subs as $s) { if ($s['Status'] === 'DRAFT') $draft = oppm_sub_public($s); else $history[] = oppm_sub_public($s); }
    oppm_log((string) $cohort['CohortID'], $me['learnerId'], 'viewed', 'exercise', (string) $ex['ExerciseID']);
    $sum = oppm_attempts_summary($ce, (string) $ex['Kind'], $subs);
    // Đáp án + giải thích trắc nghiệm chỉ hiện khi đã hết lượt (tránh dùng đáp án cho lần làm lại).
    $key = ($ex['Kind'] === 'QUIZ' && $history && !$sum['canStartNew'] && !$draft) ? oppm_quiz_key($ex['schema']) : null;
    api_ok(['key' => $key, 'exercise' => ['exerciseId' => $ex['ExerciseID'], 'skill' => $ex['SkillCode'], 'code' => $ex['Code'], 'title' => $ex['Title'],
                           'kind' => $ex['Kind'], 'schema' => oppm_schema_for_learner($ex['schema'], (string) $ex['Kind'])],
            'open' => oppm_ce_open($ce), 'closeAt' => $ce['CloseAt'], 'summary' => $sum,
            'draft' => $draft, 'history' => array_reverse($history)]);
}

/** Làm sạch bài làm theo khuôn của bài: chỉ giữ các ô có khai báo, cắt độ dài. */
function oppm_clean_answers(array $schema, string $kind, $raw): array
{
    $raw = is_array($raw) ? $raw : [];
    $out = [];
    if ($kind === 'QUIZ') {
        foreach ($schema['questions'] ?? [] as $q) {
            $v = $raw[$q['id']] ?? null;
            if ($v !== null && $v !== '' && is_numeric($v)) $out[$q['id']] = (int) $v;
        }
        return $out;
    }
    foreach ($schema['fields'] ?? [] as $f) {
        $id = (string) $f['id'];
        if (($f['type'] ?? '') === 'table') {
            $rows = is_array($raw[$id] ?? null) ? array_slice(array_values($raw[$id]), 0, (int) ($f['maxRows'] ?? 50)) : [];
            $clean = [];
            foreach ($rows as $i => $row) {
                $row = is_array($row) ? $row : [];
                $cr = [];
                foreach ($f['columns'] as $col) {
                    if (($col['type'] ?? '') === 'readonly') { $cr[$col['id']] = (string) ($f['defaultRows'][$i][$col['id']] ?? ''); continue; }
                    $cr[$col['id']] = mb_substr(trim((string) ($row[$col['id']] ?? '')), 0, 4000);
                }
                $filled = false;
                foreach ($f['columns'] as $col) if (($col['type'] ?? '') !== 'readonly' && $cr[$col['id']] !== '') { $filled = true; break; }
                if ($filled || !empty($f['fixedRows'])) $clean[] = $cr;   // bỏ dòng trống (trừ bảng có số dòng cố định)
            }
            $out[$id] = $clean;
        } else {
            $out[$id] = mb_substr(trim((string) ($raw[$id] ?? '')), 0, 20000);
        }
    }
    return $out;
}

/** Bản nháp hiện có hoặc tạo lần làm mới. */
function oppm_get_or_create_draft(array $cohort, array $ex, array $ce, array $me): array
{
    $subs = oppm_learner_subs((string) $cohort['CohortID'], (string) $ex['ExerciseID'], $me['learnerId']);
    foreach ($subs as $s) if ($s['Status'] === 'DRAFT') return $s;
    $sum = oppm_attempts_summary($ce, (string) $ex['Kind'], $subs);
    if (!$sum['canStartNew']) throw new RuntimeException('Bạn đã dùng hết ' . $sum['maxAttempts'] . ' lượt làm bài này.');
    $no = 1;
    foreach ($subs as $s) $no = max($no, (int) $s['AttemptNo'] + 1);
    $id = new_id('OXS');
    try {
        db()->prepare("INSERT INTO oppm_exercise_submissions (SubmissionID, CohortID, ExerciseID, LearnerID, AttemptNo, AnswersJSON) VALUES (:id, :c, :e, :l, :n, '{}')")
            ->execute(['id' => $id, 'c' => $cohort['CohortID'], 'e' => $ex['ExerciseID'], 'l' => $me['learnerId'], 'n' => $no]);
    } catch (PDOException $e) {
        // Hai lần lưu đồng thời (tự lưu + bấm Lưu) cùng tạo lượt mới → khoá trùng: dùng bản nháp yêu cầu kia vừa tạo.
        if ($e->getCode() !== '23000') throw $e;
        foreach (oppm_learner_subs((string) $cohort['CohortID'], (string) $ex['ExerciseID'], $me['learnerId']) as $s2) if ($s2['Status'] === 'DRAFT') return $s2;
        throw $e;
    }
    $st = db()->prepare('SELECT * FROM oppm_exercise_submissions WHERE SubmissionID = :id');
    $st->execute(['id' => $id]);
    return $st->fetch();
}

/** POST oppmSaveDraft {token, cohortId, exerciseId, answers} — lưu nháp (tự lưu). */
function action_oppm_save_draft(array $params): void
{
    [$me, $cohort] = oppm_learner_ctx($params);
    $ex = oppm_exercise_row((string) ($params['exerciseId'] ?? ''));
    $ce = oppm_cohort_exercise((string) $cohort['CohortID'], (string) $ex['ExerciseID']);
    if (!oppm_ce_open($ce)) { api_fail('Bài tập đang đóng.'); return; }
    $answers = oppm_clean_answers($ex['schema'], (string) $ex['Kind'], $params['answers'] ?? []);
    $json = oppm_json($answers);
    if (strlen($json) > OPPM_ANSWERS_MAX) { api_fail('Bài làm quá dài.'); return; }
    $draft = oppm_get_or_create_draft($cohort, $ex, $ce, $me);
    db()->prepare('UPDATE oppm_exercise_submissions SET AnswersJSON = :a WHERE SubmissionID = :id')->execute(['a' => $json, 'id' => $draft['SubmissionID']]);
    oppm_log((string) $cohort['CohortID'], $me['learnerId'], 'edited', 'exercise', (string) $ex['ExerciseID'],
             ['attempt' => (int) $draft['AttemptNo'], 'words' => oppm_words(oppm_answers_text($answers))]);
    api_ok(['saved' => true, 'submissionId' => $draft['SubmissionID'], 'attemptNo' => (int) $draft['AttemptNo']]);
}

/** Toàn bộ chữ trong bài làm (đếm chữ cho nhật ký). */
function oppm_answers_text(array $answers): string
{
    $parts = [];
    array_walk_recursive($answers, static function ($v) use (&$parts): void { if (is_string($v)) $parts[] = $v; });
    return implode(' ', $parts);
}

/** POST oppmSubmit {token, cohortId, exerciseId, answers} — nộp và chấm (trắc nghiệm: chính thức; còn lại: hệ thống đề xuất). */
function action_oppm_submit(array $params): void
{
    [$me, $cohort] = oppm_learner_ctx($params);
    rate_limit_guard('oppm_submit_learner', $me['learnerId']);
    $ex = oppm_exercise_row((string) ($params['exerciseId'] ?? ''));
    $ce = oppm_cohort_exercise((string) $cohort['CohortID'], (string) $ex['ExerciseID']);
    if (!oppm_ce_open($ce)) { api_fail('Bài tập đang đóng.'); return; }
    $answers = oppm_clean_answers($ex['schema'], (string) $ex['Kind'], $params['answers'] ?? []);
    $json = oppm_json($answers);
    if (strlen($json) > OPPM_ANSWERS_MAX) { api_fail('Bài làm quá dài.'); return; }
    $draft = oppm_get_or_create_draft($cohort, $ex, $ce, $me);
    rate_limit_record('oppm_submit_learner', $me['learnerId']);

    $kind = (string) $ex['Kind'];
    $grade = $kind === 'QUIZ' ? oppm_grade_quiz($ex['schema'], $answers) : oppm_run_checks($ex['schema'], $answers);
    $isQuiz = $kind === 'QUIZ';
    db()->prepare('UPDATE oppm_exercise_submissions SET AnswersJSON = :a, Status = :st, SubmittedAt = NOW(), SysScore = :s, SysJSON = :j, SysGradedAt = NOW()' .
                  ($isQuiz ? ', FinalScore = :f, GradedAt = NOW()' : '') . ' WHERE SubmissionID = :id')
        ->execute(array_merge(['a' => $json, 'st' => $isQuiz ? 'FINAL' : 'SYS_GRADED', 's' => $grade['score'], 'j' => oppm_json($grade), 'id' => $draft['SubmissionID']],
                              $isQuiz ? ['f' => $grade['score']] : []));
    $actId = oppm_log((string) $cohort['CohortID'], $me['learnerId'], 'submitted', 'exercise', (string) $ex['ExerciseID'],
                      ['attempt' => (int) $draft['AttemptNo'], 'sysScore' => $grade['score'], 'kind' => $kind,
                       'words' => $isQuiz ? null : oppm_words(oppm_answers_text($answers))]);
    if ($isQuiz) {
        oppm_record_skill_score((string) $cohort['CohortID'], $me['learnerId'], (string) $ex['SkillCode'], (float) $grade['score'], 'SYS', null,
                                ['submissionId' => $draft['SubmissionID'], 'exercise' => $ex['Code'], 'activityId' => $actId, 'correct' => $grade['correct'], 'total' => $grade['total']]);
    }
    $st = db()->prepare('SELECT * FROM oppm_exercise_submissions WHERE SubmissionID = :id');
    $st->execute(['id' => $draft['SubmissionID']]);
    $sub = oppm_sub_public($st->fetch());
    $out = ['submission' => $sub];
    // Đáp án + giải thích chỉ trả khi đã dùng hết lượt.
    if ($isQuiz && !oppm_attempts_summary($ce, $kind, oppm_learner_subs((string) $cohort['CohortID'], (string) $ex['ExerciseID'], $me['learnerId']))['canStartNew']) {
        $out['key'] = oppm_quiz_key($ex['schema']);
    }
    api_ok($out);
}

/* ------------------------------------------------------------------ */
/* Hệ thống chấm                                                        */
/* ------------------------------------------------------------------ */

function oppm_quiz_key(array $schema): array
{
    $k = [];
    foreach ($schema['questions'] ?? [] as $q) $k[$q['id']] = ['answer' => (int) $q['answer'], 'explain' => (string) ($q['explain'] ?? '')];
    return $k;
}

function oppm_grade_quiz(array $schema, array $answers): array
{
    $total = 0; $correct = 0; $items = [];
    foreach ($schema['questions'] ?? [] as $q) {
        $total++;
        $ok = isset($answers[$q['id']]) && (int) $answers[$q['id']] === (int) $q['answer'];
        if ($ok) $correct++;
        $items[] = ['id' => $q['id'], 'ok' => $ok];
    }
    $score = $total ? round($correct / $total * 10, 2) : 0.0;
    return ['by' => 'he_thong', 'kind' => 'QUIZ', 'score' => $score, 'correct' => $correct, 'total' => $total, 'items' => $items];
}

/** Dòng bảng có ít nhất một ô nhập (bỏ cột readonly). */
function oppm_nonempty_rows(array $schema, array $answers, string $table): array
{
    $cols = [];
    foreach ($schema['fields'] ?? [] as $f) if ($f['id'] === $table) foreach ($f['columns'] as $c) if (($c['type'] ?? '') !== 'readonly') $cols[] = $c['id'];
    $rows = [];
    foreach ((array) ($answers[$table] ?? []) as $r) {
        foreach ($cols as $c) if (trim((string) ($r[$c] ?? '')) !== '') { $rows[] = $r; break; }
    }
    return $rows;
}

function oppm_minutes(string $hhmm): ?int
{
    if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim($hhmm), $m)) return null;
    $h = (int) $m[1]; $i = (int) $m[2];
    return ($h > 23 || $i > 59) ? null : $h * 60 + $i;
}

function oppm_is_date(string $s): bool
{
    $s = trim($s);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) return false;
    return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

/**
 * Chạy các kiểm tra khai báo trong bài (schema.checks). Mỗi kiểm tra có points; điểm = tổng điểm đạt / tổng điểm × 10.
 * Kết quả là điểm HỆ THỐNG ĐỀ XUẤT — giảng viên duyệt mới chính thức.
 */
function oppm_run_checks(array $schema, array $answers): array
{
    $results = []; $got = 0.0; $sum = 0.0;
    foreach ($schema['checks'] ?? [] as $c) {
        $pts = (float) ($c['points'] ?? 1);
        $sum += $pts;
        [$ok, $detail] = oppm_check_one($schema, $answers, $c);
        if ($ok) $got += $pts;
        $results[] = ['msg' => (string) ($c['msg'] ?? ''), 'points' => $pts, 'ok' => $ok, 'detail' => $detail];
    }
    $score = $sum > 0 ? round($got / $sum * 10, 2) : 0.0;
    return ['by' => 'he_thong', 'kind' => 'CHECKS', 'score' => $score, 'got' => $got, 'max' => $sum, 'checks' => $results,
            'note' => 'Điểm do hệ thống đề xuất theo các tiêu chí hình thức; giảng viên sẽ đọc bài và duyệt điểm chính thức.'];
}

/** @return array{0:bool,1:string} */
function oppm_check_one(array $schema, array $a, array $c): array
{
    $type = (string) ($c['type'] ?? '');
    $fields = (array) ($c['fields'] ?? []);
    $txt = static fn (string $id): string => is_string($a[$id] ?? null) ? trim((string) $a[$id]) : '';
    $table = (string) ($c['table'] ?? '');
    $rows = $table !== '' ? oppm_nonempty_rows($schema, $a, $table) : [];
    $col = (string) ($c['col'] ?? '');
    $min = isset($c['min']) ? (float) $c['min'] : null;
    $max = isset($c['max']) ? (float) $c['max'] : null;
    switch ($type) {
        case 'required':
            $miss = array_values(array_filter($fields, static fn ($f) => $txt($f) === ''));
            return [!$miss, $miss ? 'Còn trống: ' . implode(', ', $miss) : ''];
        case 'words':
            $n = 0; foreach ($fields as $f) $n += oppm_words($txt($f));
            return [($min === null || $n >= $min) && ($max === null || $n <= $max), $n . ' chữ'];
        case 'digit':
            foreach ($fields as $f) if (!preg_match('/\d/', $txt($f))) return [false, 'Thiếu con số ở ' . $f];
            return [true, ''];
        case 'date':
            foreach ($fields as $f) if (!oppm_is_date($txt($f))) return [false, 'Ngày chưa hợp lệ ở ' . $f];
            return [true, ''];
        case 'regex':
            $n = 0; foreach ($fields as $f) $n += preg_match_all('~' . $c['pattern'] . '~iu', $txt($f));
            return [$n >= (int) ($min ?? 1), 'Tìm thấy ' . $n];
        case 'rows':
            return [count($rows) >= (int) $min, count($rows) . ' dòng'];
        case 'row_required':
            $full = 0;
            foreach ($rows as $r) { $ok = true; foreach ((array) $c['cols'] as $cc) if (trim((string) ($r[$cc] ?? '')) === '') { $ok = false; break; } if ($ok) $full++; }
            return [$full >= (int) ($min ?? 1) && $full === count($rows), $full . '/' . count($rows) . ' dòng đủ'];
        case 'row_digit':
        case 'row_date':
        case 'row_url':
        case 'row_year':
        case 'row_words':
            if (!$rows) return [false, 'Chưa có dòng nào'];
            $bad = 0;
            foreach ($rows as $r) {
                $v = trim((string) ($r[$col] ?? ''));
                $ok = match ($type) {
                    'row_digit' => (bool) preg_match('/\d/', $v),
                    'row_date' => oppm_is_date($v),
                    'row_url' => (bool) preg_match('#^https?://[^\s]+\.[^\s]+#i', $v),
                    'row_year' => preg_match('/^\d{4}$/', $v) && (int) $v >= 1900 && (int) $v <= (int) date('Y') + 1,
                    'row_words' => ($min === null || oppm_words($v) >= $min) && ($max === null || oppm_words($v) <= $max),
                };
                if (!$ok) $bad++;
            }
            return [$bad === 0, $bad ? $bad . ' dòng chưa đạt' : ''];
        case 'row_match':
            $n = 0; foreach ($rows as $r) if (preg_match('~' . $c['pattern'] . '~iu', (string) ($r[$col] ?? ''))) $n++;
            return [$n >= (int) ($min ?? 1), $n . ' dòng khớp'];
        case 'distinct':
            $vals = []; foreach ($rows as $r) { $v = mb_strtolower(trim((string) ($r[$col] ?? ''))); if ($v !== '') $vals[$v] = 1; }
            return [count($vals) >= (int) $min, count($vals) . ' giá trị khác nhau'];
        case 'no_overlap':
            $byDay = [];
            foreach ($rows as $r) {
                $s = oppm_minutes((string) ($r[$c['start']] ?? '')); $e = oppm_minutes((string) ($r[$c['end']] ?? ''));
                if ($s === null || $e === null || $e <= $s) return [false, 'Có khối giờ không hợp lệ'];
                $byDay[(string) ($r[$c['day']] ?? '')][] = [$s, $e];
            }
            foreach ($byDay as $d => $list) {
                usort($list, static fn ($x, $y) => $x[0] <=> $y[0]);
                for ($i = 1; $i < count($list); $i++) if ($list[$i][0] < $list[$i - 1][1]) return [false, 'Chồng giờ vào ' . $d];
            }
            return [true, ''];
        case 'time_share':
        case 'total_hours':
            $tot = 0; $hit = 0;
            foreach ($rows as $r) {
                $s = oppm_minutes((string) ($r[$c['start']] ?? '')); $e = oppm_minutes((string) ($r[$c['end']] ?? ''));
                if ($s === null || $e === null || $e <= $s) continue;
                $tot += $e - $s;
                if ($type === 'time_share' && (string) ($r[$col] ?? '') === (string) $c['value']) $hit += $e - $s;
            }
            if ($type === 'total_hours') { $h = $tot / 60; return [($min === null || $h >= $min) && ($max === null || $h <= $max), round($h, 1) . ' giờ']; }
            $pct = $tot ? $hit / $tot * 100 : 0;
            return [$pct >= (float) $min, round($pct) . '%'];
        case 'craap':
            if (!$rows) return [false, 'Chưa có nguồn'];
            foreach ($rows as $r) {
                $vals = array_map(static fn ($k) => (float) ($r[$k] ?? 0), (array) $c['cols']);
                if (in_array(0.0, $vals, true)) return [false, 'Chưa chấm đủ 5 tiêu chí'];
                $avg = array_sum($vals) / count($vals);
                $yes = (string) ($r[$c['verdict']] ?? '') === (string) $c['yes'];
                if ($yes !== ($avg >= (float) $c['threshold'])) return [false, 'Kết luận chưa khớp ở "' . mb_substr((string) ($r['ten'] ?? ''), 0, 40) . '" (TB ' . round($avg, 2) . ')'];
            }
            return [true, ''];
    }
    return [false, 'Kiểm tra chưa hỗ trợ: ' . $type];
}

/** Ghi điểm kỹ năng KC chính thức kèm căn cứ (thang 4 mức). */
function oppm_record_skill_score(string $cohortId, string $learnerId, string $skill, float $score, string $source, ?string $by, array $evidence): void
{
    $level = $score >= 8.5 ? 4 : ($score >= 7.0 ? 3 : ($score >= 5.0 ? 2 : 1));
    db()->prepare('INSERT INTO oppm_rubric_scores (ScoreID, CohortID, LearnerID, CriterionCode, LevelNo, Source, ScoredBy, EvidenceJSON, Note) ' .
                  'VALUES (:id, :c, :l, :k, :lv, :s, :by, :ev, :n)')
        ->execute(['id' => new_id('ORS'), 'c' => $cohortId, 'l' => $learnerId, 'k' => $skill, 'lv' => $level, 's' => $source, 'by' => $by,
                   'ev' => oppm_json($evidence), 'n' => 'Điểm bài tập ' . number_format($score, 2, ',', '')]);
}

/* ------------------------------------------------------------------ */
/* Giảng viên                                                            */
/* ------------------------------------------------------------------ */

/** Giảng viên đã đăng nhập; $needCommit = true: phải đã ký Cam kết bảo mật hiện hành. */
function oppm_teacher(array $params, bool $needCommit = true): array
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    oppm_require_schema();
    $a = oppm_agreement_active('TEACHER', 'DH');
    $acc = $a ? oppm_acceptance((string) $a['AgreementID'], 'TEACHER', $me['userId'], null) : null;
    $me['commitment'] = $a;
    $me['committed'] = $a && $acc && hash_equals((string) $acc['BodySha256'], (string) $a['BodySha256']);
    $me['committedAt'] = $me['committed'] ? $acc['AcceptedAt'] : null;
    if ($needCommit && !$me['committed']) throw new RuntimeException('Thầy/cô cần ký Cam kết bảo mật dữ liệu người học trước khi dùng phân hệ.');
    return $me;
}

/** Lớp OPPM mà giảng viên được thao tác (ADMIN mọi lớp; GV: người tạo hoặc GV của lớp gốc). */
function oppm_teacher_cohort(array $me, string $cohortId): array
{
    $c = oppm_cohort($cohortId);
    if ($me['role'] === 'ADMIN' || (string) $c['OwnerUserID'] === $me['userId']) return $c;
    if (!empty($c['ClassID'])) { assert_class_access($me, (string) $c['ClassID']); return $c; }
    throw new RuntimeException(CLASS_ACCESS_DENIED_MESSAGE);
}

/** GET oppmGvMe {token} — trạng thái Cam kết bảo mật (kèm toàn văn). */
function action_oppm_gv_me(array $params): void
{
    $me = oppm_teacher($params, false);
    api_ok(['name' => $me['name'], 'role' => $me['role'], 'commitment' => oppm_agreement_public($me['commitment']),
            'committed' => $me['committed'], 'committedAt' => $me['committedAt']]);
}

/** POST oppmGvAccept {token, agreementId, signerName} — ký Cam kết bảo mật. */
function action_oppm_gv_accept(array $params): void
{
    $me = oppm_teacher($params, false);
    $a = $me['commitment'];
    if (!$a) { api_fail('Chưa có Cam kết bảo mật hiệu lực. Chạy nạp dữ liệu mẫu (oppmSeed) trước.'); return; }
    if ((string) ($params['agreementId'] ?? '') !== (string) $a['AgreementID']) { api_fail('Văn bản đã có phiên bản mới. Tải lại trang.'); return; }
    $signer = trim((string) ($params['signerName'] ?? ''));
    if (!oppm_same_name($signer, $me['name'])) { api_fail('Gõ đúng họ tên (' . $me['name'] . ') để ký.'); return; }
    db()->prepare("DELETE FROM oppm_agreement_acceptances WHERE AgreementID = :a AND PartyType = 'TEACHER' AND PartyID = :p AND CohortID IS NULL")
        ->execute(['a' => $a['AgreementID'], 'p' => $me['userId']]);
    db()->prepare("INSERT INTO oppm_agreement_acceptances (AcceptanceID, AgreementID, PartyType, PartyID, CohortID, SignerName, BodySha256) " .
                  "VALUES (:id, :a, 'TEACHER', :p, NULL, :n, :h)")
        ->execute(['id' => new_id('OAC'), 'a' => $a['AgreementID'], 'p' => $me['userId'], 'n' => $signer, 'h' => $a['BodySha256']]);
    log_audit($me['userId'], $me['role'], 'oppmGvAccept', 'oppm_agreement', (string) $a['AgreementID'], ['version' => $a['Version']]);
    api_ok(['committed' => true]);
}

/** GET oppmGvClasses {token} — lớp gốc giảng viên phụ trách, kèm lớp OPPM đã tạo. */
function action_oppm_gv_classes(array $params): void
{
    $me = oppm_teacher($params);
    $rows = db()->query("SELECT c.ClassID, c.ClassCode, c.Semester, c.AcademicYear, c.LecturerID, co.CourseCode, co.CourseName FROM classes c " .
                        "JOIN courses co ON co.CourseID = c.CourseID WHERE c.Status = 'ACTIVE' ORDER BY c.CreatedAt DESC")->fetchAll();
    $cohorts = db()->query("SELECT * FROM oppm_cohorts WHERE Status = 'ACTIVE' ORDER BY CreatedAt")->fetchAll();
    $byClass = [];
    foreach ($cohorts as $c) $byClass[(string) $c['ClassID']][] = ['cohortId' => $c['CohortID'], 'label' => $c['Label'], 'level' => $c['Level'],
        'joinCode' => $c['JoinCode'], 'joinCodeExpiresAt' => $c['JoinCodeExpiresAt']];
    $out = [];
    foreach ($rows as $r) {
        if ($me['role'] !== 'ADMIN' && !class_has_lecturer((string) $r['LecturerID'], $me['userId'])) continue;
        $out[] = ['classId' => $r['ClassID'], 'classCode' => $r['ClassCode'], 'courseCode' => $r['CourseCode'], 'courseName' => $r['CourseName'],
                  'semester' => $r['Semester'], 'year' => $r['AcademicYear'], 'cohorts' => $byClass[(string) $r['ClassID']] ?? []];
    }
    api_ok(['classes' => $out]);
}

/** POST oppmGvSaveCohort {token, classId, label} — tạo lớp OPPM gắn lớp gốc. */
function action_oppm_gv_save_cohort(array $params): void
{
    $me = oppm_teacher($params);
    $classId = trim((string) ($params['classId'] ?? ''));
    assert_class_access($me, $classId);
    $label = mb_substr(trim((string) ($params['label'] ?? '')), 0, 120);
    if ($label === '') { api_fail('Nhập tên lớp OPPM.'); return; }
    $id = new_id('OCH');
    db()->prepare("INSERT INTO oppm_cohorts (CohortID, Source, ClassID, Label, Level, OwnerUserID) VALUES (:id, 'SV', :c, :l, 'DH', :u)")
        ->execute(['id' => $id, 'c' => $classId, 'l' => $label, 'u' => $me['userId']]);
    log_audit($me['userId'], $me['role'], 'oppmGvSaveCohort', 'oppm_cohort', $id, ['classId' => $classId, 'label' => $label]);
    api_ok(['cohortId' => $id]);
}

/** POST oppmGvJoinCode {token, cohortId, op: create|revoke, days?} — mã lớp 6 ký tự cho người học. */
function action_oppm_gv_join_code(array $params): void
{
    $me = oppm_teacher($params);
    $c = oppm_teacher_cohort($me, (string) ($params['cohortId'] ?? ''));
    $op = (string) ($params['op'] ?? '');
    if ($op === 'create') {
        $days = max(1, min(180, (int) ($params['days'] ?? 120)));
        for ($try = 0; $try < 8; $try++) {
            $code = oppm_random_code(OPPM_CODE_LEN);
            try {
                // Hạn tính theo đồng hồ CSDL (so sánh với NOW() khi đăng nhập) để không lệch múi giờ PHP/CSDL.
                db()->prepare("UPDATE oppm_cohorts SET JoinCode = :k, JoinCodeExpiresAt = TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL :d DAY), '23:59:59') WHERE CohortID = :c")
                    ->execute(['k' => $code, 'd' => $days, 'c' => $c['CohortID']]);
                break;
            } catch (PDOException $e) {
                if ($try === 7) throw $e;   // trùng mã (rất hiếm) → thử mã khác
            }
        }
    } elseif ($op === 'revoke') {
        db()->prepare('UPDATE oppm_cohorts SET JoinCode = NULL, JoinCodeExpiresAt = NULL WHERE CohortID = :c')->execute(['c' => $c['CohortID']]);
    } else {
        api_fail('Thao tác không hợp lệ.'); return;
    }
    log_audit($me['userId'], $me['role'], 'oppmGvJoinCode', 'oppm_cohort', (string) $c['CohortID'], ['op' => $op]);
    $c = oppm_cohort((string) $c['CohortID']);
    api_ok(['joinCode' => $c['JoinCode'], 'joinCodeExpiresAt' => $c['JoinCodeExpiresAt']]);
}

/** GET oppmGvBank {token, cohortId} — ngân hàng bài tập cùng cấp học, kèm cấu hình giao cho lớp. */
function action_oppm_gv_bank(array $params): void
{
    $me = oppm_teacher($params);
    $c = oppm_teacher_cohort($me, (string) ($params['cohortId'] ?? ''));
    $st = db()->prepare("SELECT e.ExerciseID, e.SkillCode, e.Code, e.Title, e.Kind, ce.OpenAt, ce.CloseAt, ce.MaxAttempts, ce.ScorePolicy, ce.Status AS CeStatus " .
                        "FROM oppm_exercises e LEFT JOIN oppm_cohort_exercises ce ON ce.ExerciseID = e.ExerciseID AND ce.CohortID = :c " .
                        "WHERE e.Status = 'ACTIVE' AND e.Level = :lv ORDER BY e.SkillCode, e.SortOrder");
    $st->execute(['c' => $c['CohortID'], 'lv' => $c['Level']]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = ['exerciseId' => $r['ExerciseID'], 'skill' => $r['SkillCode'], 'code' => $r['Code'], 'title' => $r['Title'], 'kind' => $r['Kind'],
                  'assigned' => $r['CeStatus'] !== null && $r['CeStatus'] !== 'HIDDEN', 'status' => $r['CeStatus'],
                  'openAt' => $r['OpenAt'], 'closeAt' => $r['CloseAt'], 'maxAttempts' => $r['MaxAttempts'] !== null ? (int) $r['MaxAttempts'] : 2,
                  'scorePolicy' => $r['ScorePolicy'] ?? 'BEST'];
    }
    api_ok(['exercises' => $out, 'skills' => OPPM_SKILLS]);
}

function oppm_dt_or_null($v): ?string
{
    $v = trim((string) $v);
    if ($v === '') return null;
    $t = strtotime(str_replace('T', ' ', $v));
    return $t ? date('Y-m-d H:i:s', $t) : null;
}

/** POST oppmGvAssign {token, cohortId, items:[{exerciseId, assigned, status?, openAt?, closeAt?, maxAttempts?, scorePolicy?}]} */
function action_oppm_gv_assign(array $params): void
{
    $me = oppm_teacher($params);
    $c = oppm_teacher_cohort($me, (string) ($params['cohortId'] ?? ''));
    $items = is_array($params['items'] ?? null) ? $params['items'] : [];
    $n = 0;
    foreach ($items as $it) {
        $exId = (string) ($it['exerciseId'] ?? '');
        $ex = oppm_exercise_row($exId);
        $want = (string) ($it['status'] ?? 'OPEN');
        $status = !empty($it['assigned']) ? (in_array($want, ['OPEN', 'CLOSED'], true) ? $want : 'OPEN') : 'HIDDEN';
        $policy = ($it['scorePolicy'] ?? 'BEST') === 'LAST' ? 'LAST' : 'BEST';
        db()->prepare('INSERT INTO oppm_cohort_exercises (CohortID, ExerciseID, OpenAt, CloseAt, MaxAttempts, ScorePolicy, Status) ' .
                      'VALUES (:c, :e, :o, :cl, :m, :p, :s) ON DUPLICATE KEY UPDATE OpenAt = VALUES(OpenAt), CloseAt = VALUES(CloseAt), ' .
                      'MaxAttempts = VALUES(MaxAttempts), ScorePolicy = VALUES(ScorePolicy), Status = VALUES(Status)')
            ->execute(['c' => $c['CohortID'], 'e' => $ex['ExerciseID'], 'o' => oppm_dt_or_null($it['openAt'] ?? ''), 'cl' => oppm_dt_or_null($it['closeAt'] ?? ''),
                       'm' => max(0, min(20, (int) ($it['maxAttempts'] ?? 2))), 'p' => $policy, 's' => $status]);
        $n++;
    }
    log_audit($me['userId'], $me['role'], 'oppmGvAssign', 'oppm_cohort', (string) $c['CohortID'], ['items' => $n]);
    api_ok(['updated' => $n]);
}

/** GET oppmGvRoster {token, cohortId} — danh sách lớp gốc: đã vào chưa, thỏa thuận, điểm KC1–KC4 và C, hoạt động. */
function action_oppm_gv_roster(array $params): void
{
    $me = oppm_teacher($params);
    $c = oppm_teacher_cohort($me, (string) ($params['cohortId'] ?? ''));
    $agr = oppm_agreement_active('LEARNER', (string) $c['Level']);
    $st = db()->prepare("SELECT s.StudentID, s.MSSV, s.FullName, l.LearnerID, m.Status AS MStatus FROM enrollments en " .
                        "JOIN students s ON s.StudentID = en.StudentID " .
                        "LEFT JOIN oppm_learners l ON l.Source = 'SV' AND l.RefID = s.StudentID " .
                        "LEFT JOIN oppm_cohort_members m ON m.CohortID = :c AND m.LearnerID = l.LearnerID " .
                        "WHERE en.ClassID = :cls AND en.Status = 'ACTIVE' ORDER BY s.MSSV");
    $st->execute(['c' => $c['CohortID'], 'cls' => $c['ClassID']]);
    $ces = db()->prepare("SELECT ce.*, e.SkillCode, e.Kind FROM oppm_cohort_exercises ce JOIN oppm_exercises e ON e.ExerciseID = ce.ExerciseID WHERE ce.CohortID = :c AND ce.Status <> 'HIDDEN'");
    $ces->execute(['c' => $c['CohortID']]);
    $ceList = $ces->fetchAll();
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $row = ['mssv' => $r['MSSV'], 'name' => $r['FullName'], 'learnerId' => $r['LearnerID'], 'joined' => $r['MStatus'] === 'ACTIVE',
                'accepted' => false, 'researchOptIn' => false, 'basic' => null, 'pending' => 0, 'activities' => 0, 'lastActivity' => null];
        if ($row['joined']) {
            $lid = (string) $r['LearnerID'];
            if ($agr) {
                $acc = oppm_acceptance((string) $agr['AgreementID'], 'LEARNER', $lid, (string) $c['CohortID']);
                $row['accepted'] = $acc && hash_equals((string) $acc['BodySha256'], (string) $agr['BodySha256']);
                $row['researchOptIn'] = $row['accepted'] && (int) $acc['ResearchOptIn'] === 1 && $acc['WithdrawnAt'] === null;
            }
            $list = [];
            foreach ($ceList as $ce) {
                $sum = oppm_attempts_summary($ce, (string) $ce['Kind'], oppm_learner_subs((string) $c['CohortID'], (string) $ce['ExerciseID'], $lid));
                $row['pending'] += $sum['pending'];
                $list[] = ['skill' => $ce['SkillCode'], 'summary' => $sum];
            }
            $row['basic'] = oppm_basic_scores($list);
            $a = db()->prepare('SELECT COUNT(*) n, MAX(CreatedAt) last FROM oppm_activity WHERE CohortID = :c AND LearnerID = :l');
            $a->execute(['c' => $c['CohortID'], 'l' => $lid]);
            $ar = $a->fetch();
            $row['activities'] = (int) $ar['n']; $row['lastActivity'] = $ar['last'];
        }
        $out[] = $row;
    }
    log_audit($me['userId'], $me['role'], 'oppmGvRoster', 'oppm_cohort', (string) $c['CohortID'], ['rows' => count($out)]);
    api_ok(['cohort' => ['cohortId' => $c['CohortID'], 'label' => $c['Label'], 'joinCode' => $c['JoinCode'], 'joinCodeExpiresAt' => $c['JoinCodeExpiresAt']],
            'roster' => $out, 'skills' => OPPM_SKILLS]);
}

/** GET oppmGvSubmissions {token, cohortId, status?} — bài đã nộp; mặc định bài chờ duyệt. */
function action_oppm_gv_submissions(array $params): void
{
    $me = oppm_teacher($params);
    $c = oppm_teacher_cohort($me, (string) ($params['cohortId'] ?? ''));
    $status = (string) ($params['status'] ?? 'PENDING');
    $where = $status === 'ALL' ? "x.Status <> 'DRAFT'" : ($status === 'FINAL' ? "x.Status = 'FINAL'" : "x.Status IN ('SUBMITTED','SYS_GRADED')");
    $st = db()->prepare("SELECT x.SubmissionID, x.AttemptNo, x.Status, x.SysScore, x.FinalScore, x.SubmittedAt, e.Code, e.Title, e.SkillCode, e.Kind, l.DisplayName, s.MSSV " .
                        "FROM oppm_exercise_submissions x JOIN oppm_exercises e ON e.ExerciseID = x.ExerciseID " .
                        "JOIN oppm_learners l ON l.LearnerID = x.LearnerID LEFT JOIN students s ON l.Source = 'SV' AND s.StudentID = l.RefID " .
                        "WHERE x.CohortID = :c AND $where ORDER BY x.SubmittedAt DESC LIMIT 1000");
    $st->execute(['c' => $c['CohortID']]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = ['submissionId' => $r['SubmissionID'], 'attemptNo' => (int) $r['AttemptNo'], 'status' => $r['Status'],
                  'sysScore' => $r['SysScore'] !== null ? (float) $r['SysScore'] : null, 'finalScore' => $r['FinalScore'] !== null ? (float) $r['FinalScore'] : null,
                  'submittedAt' => $r['SubmittedAt'], 'code' => $r['Code'], 'title' => $r['Title'], 'skill' => $r['SkillCode'], 'kind' => $r['Kind'],
                  'name' => $r['DisplayName'], 'mssv' => $r['MSSV']];
    }
    api_ok(['submissions' => $out]);
}

function oppm_teacher_submission(array $me, string $submissionId): array
{
    $st = db()->prepare('SELECT * FROM oppm_exercise_submissions WHERE SubmissionID = :id LIMIT 1');
    $st->execute(['id' => $submissionId]);
    $s = $st->fetch();
    if (!$s) throw new RuntimeException('Không tìm thấy bài nộp.');
    oppm_teacher_cohort($me, (string) $s['CohortID']);
    return $s;
}

/** GET oppmGvSubmission {token, submissionId} — bài làm đầy đủ, đề kèm đáp án và gợi ý chấm, kết quả hệ thống, căn cứ thời gian. */
function action_oppm_gv_submission(array $params): void
{
    $me = oppm_teacher($params);
    $s = oppm_teacher_submission($me, (string) ($params['submissionId'] ?? ''));
    $ex = oppm_exercise_row((string) $s['ExerciseID']);
    $ln = db()->prepare("SELECT l.DisplayName, s.MSSV FROM oppm_learners l LEFT JOIN students s ON l.Source = 'SV' AND s.StudentID = l.RefID WHERE l.LearnerID = :l");
    $ln->execute(['l' => $s['LearnerID']]);
    $who = $ln->fetch() ?: [];
    $act = db()->prepare("SELECT Verb, COUNT(*) n, MIN(CreatedAt) first_at, MAX(CreatedAt) last_at, COUNT(DISTINCT DATE(CreatedAt)) days FROM oppm_activity " .
                         "WHERE CohortID = :c AND LearnerID = :l AND ObjectType = 'exercise' AND ObjectID = :e GROUP BY Verb");
    $act->execute(['c' => $s['CohortID'], 'l' => $s['LearnerID'], 'e' => $s['ExerciseID']]);
    log_audit($me['userId'], $me['role'], 'oppmGvSubmission', 'oppm_submission', (string) $s['SubmissionID'], null);
    api_ok(['submission' => oppm_sub_public($s), 'learner' => ['name' => $who['DisplayName'] ?? '', 'mssv' => $who['MSSV'] ?? ''],
            'exercise' => ['exerciseId' => $ex['ExerciseID'], 'skill' => $ex['SkillCode'], 'code' => $ex['Code'], 'title' => $ex['Title'], 'kind' => $ex['Kind'], 'schema' => $ex['schema']],
            'evidence' => $act->fetchAll()]);
}

/** POST oppmGvGrade {token, submissionId, finalScore, note} — duyệt điểm chính thức; ghi điểm kỹ năng kèm căn cứ. */
function action_oppm_gv_grade(array $params): void
{
    $me = oppm_teacher($params);
    $s = oppm_teacher_submission($me, (string) ($params['submissionId'] ?? ''));
    if ($s['Status'] === 'DRAFT') { api_fail('Bài chưa nộp.'); return; }
    $raw = str_replace(',', '.', trim((string) ($params['finalScore'] ?? '')));
    if (!is_numeric($raw) || (float) $raw < 0 || (float) $raw > 10) { api_fail('Điểm phải từ 0 đến 10.'); return; }
    $score = round((float) $raw, 2);
    $note = mb_substr(trim((string) ($params['note'] ?? '')), 0, 4000);
    $ex = oppm_exercise_row((string) $s['ExerciseID']);
    db()->prepare("UPDATE oppm_exercise_submissions SET Status = 'FINAL', FinalScore = :f, FinalNote = :n, GradedBy = :by, GradedAt = NOW() WHERE SubmissionID = :id")
        ->execute(['f' => $score, 'n' => $note !== '' ? $note : null, 'by' => $me['userId'], 'id' => $s['SubmissionID']]);
    oppm_record_skill_score((string) $s['CohortID'], (string) $s['LearnerID'], (string) $ex['SkillCode'], $score, 'GV', $me['userId'],
                            ['submissionId' => $s['SubmissionID'], 'exercise' => $ex['Code'], 'sysScore' => $s['SysScore'] !== null ? (float) $s['SysScore'] : null,
                             'previousFinal' => $s['FinalScore'] !== null ? (float) $s['FinalScore'] : null]);
    oppm_log((string) $s['CohortID'], (string) $s['LearnerID'], 'graded', 'exercise', (string) $s['ExerciseID'],
             ['attempt' => (int) $s['AttemptNo'], 'finalScore' => $score, 'by' => 'giang_vien']);
    log_audit($me['userId'], $me['role'], 'oppmGvGrade', 'oppm_submission', (string) $s['SubmissionID'],
              ['finalScore' => $score, 'previous' => $s['FinalScore']]);
    api_ok(['finalScore' => $score]);
}

/** GET oppmGvActivity {token, cohortId, mssv} — nhật ký của một người học (GV xem → ghi audit_log). */
function action_oppm_gv_activity(array $params): void
{
    $me = oppm_teacher($params);
    $c = oppm_teacher_cohort($me, (string) ($params['cohortId'] ?? ''));
    $st = db()->prepare("SELECT l.LearnerID, l.DisplayName FROM oppm_learners l JOIN students s ON l.Source = 'SV' AND s.StudentID = l.RefID " .
                        "JOIN oppm_cohort_members m ON m.LearnerID = l.LearnerID AND m.CohortID = :c WHERE s.MSSV = :m LIMIT 1");
    $st->execute(['c' => $c['CohortID'], 'm' => trim((string) ($params['mssv'] ?? ''))]);
    $l = $st->fetch();
    if (!$l) { api_fail('Người học chưa vào lớp OPPM này.'); return; }
    log_audit($me['userId'], $me['role'], 'oppmGvActivity', 'oppm_learner', (string) $l['LearnerID'], ['cohortId' => $c['CohortID']]);
    api_ok(['name' => $l['DisplayName'], 'activity' => oppm_activity_rows((string) $c['CohortID'], (string) $l['LearnerID'])]);
}

/** POST oppmSeed {token} — ADMIN nạp Thỏa thuận/Cam kết (bất biến theo Code+Version) và bộ bài tập (cập nhật theo Code). */
function action_oppm_seed(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['ADMIN']);
    oppm_require_schema();
    $out = oppm_seed_run($me['userId']);
    log_audit($me['userId'], 'ADMIN', 'oppmSeed', 'oppm', null, $out);
    api_ok($out);
}

function oppm_seed_run(?string $by): array
{
    $agr = json_decode((string) file_get_contents(__DIR__ . '/oppm_seed_agreements.json'), true);
    $exs = json_decode((string) file_get_contents(__DIR__ . '/oppm_seed_exercises.json'), true);
    if (!is_array($agr) || !is_array($exs)) throw new RuntimeException('Không đọc được tệp dữ liệu mẫu OPPM.');
    $na = 0; $ne = 0; $nu = 0;
    foreach ($agr['agreements'] as $a) {
        $q = db()->prepare('SELECT 1 FROM oppm_agreements WHERE Code = :c AND Version = :v');
        $q->execute(['c' => $a['code'], 'v' => $a['version']]);
        if ($q->fetch()) continue;
        db()->prepare('INSERT INTO oppm_agreements (AgreementID, Code, Version, Audience, Level, Title, BodyMD, BodySha256) VALUES (:id, :c, :v, :au, :lv, :t, :b, :h)')
            ->execute(['id' => new_id('OAG'), 'c' => $a['code'], 'v' => $a['version'], 'au' => $a['audience'], 'lv' => $a['level'], 't' => $a['title'],
                       'b' => $a['body'], 'h' => hash('sha256', $a['body'])]);
        $na++;
    }
    foreach ($exs['exercises'] as $e) {
        $q = db()->prepare('SELECT ExerciseID FROM oppm_exercises WHERE Code = :c');
        $q->execute(['c' => $e['code']]);
        $id = $q->fetchColumn();
        $args = ['s' => $e['skill'], 'lv' => $e['level'] ?? 'DH', 'c' => $e['code'], 't' => $e['title'], 'k' => $e['kind'],
                 'j' => oppm_json($e['schema']), 'o' => (int) ($e['order'] ?? 0)];
        if ($id) {
            db()->prepare('UPDATE oppm_exercises SET SkillCode = :s, Level = :lv, Title = :t, Kind = :k, SchemaJSON = :j, SortOrder = :o WHERE Code = :c')->execute($args);
            $nu++;
        } else {
            db()->prepare('INSERT INTO oppm_exercises (ExerciseID, SkillCode, Level, Code, Title, Kind, SchemaJSON, SortOrder, CreatedBy) VALUES (:id, :s, :lv, :c, :t, :k, :j, :o, :by)')
                ->execute($args + ['id' => new_id('OEX'), 'by' => $by]);
            $ne++;
        }
    }
    // Giai đoạn 2: tình huống dự án (cập nhật theo Code) và thang đánh giá (thêm nếu chưa có).
    $ns = 0; $nsu = 0; $nr = 0;
    $sc = is_file(__DIR__ . '/oppm_seed_scenarios.json') ? json_decode((string) file_get_contents(__DIR__ . '/oppm_seed_scenarios.json'), true) : null;
    if (is_array($sc)) {
        foreach ($sc['scenarios'] ?? [] as $x) {
            $q = db()->prepare('SELECT ScenarioID FROM oppm_scenarios WHERE Code = :c');
            $q->execute(['c' => $x['code']]);
            $args = ['c' => $x['code'], 't' => $x['title'], 'lv' => $x['level'] ?? 'DH', 'b' => oppm_json($x['brief']), 'e' => oppm_json($x['events'] ?? [])];
            if ($q->fetchColumn()) {
                db()->prepare('UPDATE oppm_scenarios SET Title = :t, Level = :lv, BriefJSON = :b, EventsJSON = :e WHERE Code = :c')->execute($args);
                $nsu++;
            } else {
                db()->prepare('INSERT INTO oppm_scenarios (ScenarioID, Code, Title, Level, BriefJSON, EventsJSON, CreatedBy) VALUES (:id, :c, :t, :lv, :b, :e, :by)')
                    ->execute($args + ['id' => new_id('OSC'), 'by' => $by]);
                $ns++;
            }
        }
        foreach ($sc['rubrics'] ?? [] as $x) {
            $q = db()->prepare('SELECT 1 FROM oppm_rubrics WHERE Code = :c');
            $q->execute(['c' => $x['code']]);
            if ($q->fetch()) continue;
            db()->prepare('INSERT INTO oppm_rubrics (RubricID, Code, Level, CriteriaJSON) VALUES (:id, :c, :lv, :j)')
                ->execute(['id' => new_id('ORB'), 'c' => $x['code'], 'lv' => $x['level'] ?? 'DH', 'j' => oppm_json($x['criteria'])]);
            $nr++;
        }
    }
    return ['agreementsAdded' => $na, 'exercisesAdded' => $ne, 'exercisesUpdated' => $nu,
            'scenariosAdded' => $ns, 'scenariosUpdated' => $nsu, 'rubricsAdded' => $nr];
}

/* ------------------------------------------------------------------ */
/* Lưu trữ cuối học kỳ (api/lib/archive.php, docs/04 mục 32)            */
/* ------------------------------------------------------------------ */

/** Đã chạy migration 012 bản hiện hành chưa (bảng bài tập có, lớp OPPM có cột mã lớp). */
function oppm_tables_ready(): bool
{
    static $ok = null;
    if ($ok === null) {
        $ok = (int) db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND " .
                                "((TABLE_NAME = 'oppm_cohorts' AND COLUMN_NAME = 'JoinCode') OR (TABLE_NAME = 'oppm_exercise_submissions' AND COLUMN_NAME = 'SubmissionID'))")->fetchColumn() === 2;
    }
    return $ok;
}

/** CohortID các lớp OPPM gắn với lớp học phần. */
function oppm_class_cohorts(string $classId): array
{
    if (!oppm_tables_ready()) return [];
    $s = db()->prepare('SELECT CohortID FROM oppm_cohorts WHERE ClassID = :c');
    $s->execute(['c' => $classId]);
    return $s->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Bảng OPPM và câu lọc theo danh sách lớp OPPM, theo THỨ TỰ XOÁ an toàn khoá ngoại (con trước, cha sau).
 * {IN} được thay bằng danh sách tham số CohortID.
 */
/** Bảng oppm_* đang có trong CSDL (để lưu trữ không gãy khi máy chủ chưa chạy migration mới nhất). */
function oppm_existing_tables(): array
{
    static $t = null;
    if ($t === null) $t = array_flip(db()->query("SHOW TABLES LIKE 'oppm\\_%'")->fetchAll(PDO::FETCH_COLUMN));
    return $t;
}

function oppm_archive_tables(): array
{
    $byPrj = 'ProjectID IN (SELECT p.ProjectID FROM oppm_projects p JOIN oppm_assignments a ON a.AssignmentID = p.AssignmentID WHERE a.CohortID IN ({IN}))';
    $byAsg = 'AssignmentID IN (SELECT AssignmentID FROM oppm_assignments WHERE CohortID IN ({IN}))';
    return [
        'oppm_rubric_scores'         => 'CohortID IN ({IN})',
        'oppm_exercise_submissions'  => 'CohortID IN ({IN})',
        'oppm_cohort_exercises'      => 'CohortID IN ({IN})',
        'oppm_task_logs'             => $byPrj,
        'oppm_task_status'           => 'TaskID IN (SELECT TaskID FROM oppm_tasks WHERE ' . $byPrj . ')',
        'oppm_tasks'                 => $byPrj,
        'oppm_sheets'                => $byPrj,
        'oppm_events'                => $byPrj,
        'oppm_meeting_attendance'    => 'MeetingID IN (SELECT MeetingID FROM oppm_meetings WHERE ' . $byPrj . ')',
        'oppm_meetings'              => $byPrj,
        'oppm_peer_reviews'          => $byAsg,
        'oppm_reflections'           => $byAsg,
        'oppm_self_study'            => $byAsg,
        'oppm_projects'              => $byAsg,
        'oppm_assignments'           => 'CohortID IN ({IN})',
        'oppm_team_members'          => 'TeamID IN (SELECT TeamID FROM oppm_teams WHERE CohortID IN ({IN}))',
        'oppm_teams'                 => 'CohortID IN ({IN})',
        'oppm_results'               => 'CohortID IN ({IN})',
        'oppm_surveys'               => 'CohortID IN ({IN})',
        'oppm_activity'              => 'CohortID IN ({IN})',
        'oppm_agreement_acceptances' => 'CohortID IN ({IN})',
        'oppm_cohort_members'        => 'CohortID IN ({IN})',
        'oppm_cohorts'               => 'CohortID IN ({IN})',
    ];
}

function oppm_in(array $ids, string $where): array
{
    $ph = []; $args = [];
    foreach (array_values($ids) as $i => $id) { $ph[] = ':oc' . $i; $args['oc' . $i] = $id; }
    return [str_replace('{IN}', implode(',', $ph), $where), $args];
}

/** Dữ liệu OPPM của lớp cho gói lưu trữ / bản cứu (khoá oppm_*), kèm người học thuộc các lớp OPPM đó. */
function oppm_archive_dump(string $classId): array
{
    $ids = oppm_class_cohorts($classId);
    if (!$ids) return [];
    $out = [];
    foreach (array_reverse(oppm_archive_tables(), true) as $t => $w) {
        if (!isset(oppm_existing_tables()[$t])) continue;
        [$sql, $args] = oppm_in($ids, $w);
        $s = db()->prepare("SELECT * FROM $t WHERE $sql");
        $s->execute($args);
        $out[$t] = $s->fetchAll();
    }
    [$sql, $args] = oppm_in($ids, 'LearnerID IN (SELECT LearnerID FROM oppm_cohort_members WHERE CohortID IN ({IN}))');
    $s = db()->prepare("SELECT * FROM oppm_learners WHERE $sql");
    $s->execute($args);
    $out['oppm_learners'] = $s->fetchAll();
    return $out;
}

/**
 * Xoá dữ liệu OPPM của lớp (gọi TRONG transaction của archiveReset, TRƯỚC khi xoá grade_columns/student_groups).
 * Người học không còn thuộc lớp OPPM nào khác: xoá hồ sơ oppm_learners và token OPPM.
 */
function oppm_archive_delete(PDO $pdo, string $classId, callable $run): void
{
    $ids = oppm_class_cohorts($classId);
    if (!$ids) return;
    [$sql, $args] = oppm_in($ids, 'CohortID IN ({IN})');
    $s = $pdo->prepare("SELECT DISTINCT LearnerID FROM oppm_cohort_members WHERE $sql");
    $s->execute($args);
    $learners = $s->fetchAll(PDO::FETCH_COLUMN);
    foreach (oppm_archive_tables() as $t => $w) {
        if (!isset(oppm_existing_tables()[$t])) continue;
        [$sql, $args] = oppm_in($ids, $w);
        $run($t, "DELETE FROM $t WHERE $sql", $args);
    }
    foreach ($learners as $lid) {
        $c = $pdo->prepare('SELECT COUNT(*) FROM oppm_cohort_members WHERE LearnerID = :l');
        $c->execute(['l' => $lid]);
        if ((int) $c->fetchColumn() > 0) continue;
        // Dữ liệu của người học ở bảng khác (vd tự học, đánh giá chéo) đã xoá theo lớp ở trên.
        $run('auth_tokens', "DELETE FROM auth_tokens WHERE SubjectID = :l AND Kind = 'OPPM'", ['l' => $lid]);
        $run('oppm_learners', 'DELETE FROM oppm_learners WHERE LearnerID = :l', ['l' => $lid]);
    }
}

/** Thời điểm dữ liệu OPPM của lớp thay đổi gần nhất. */
function oppm_archive_last_change(string $classId): ?string
{
    $ids = oppm_class_cohorts($classId);
    if (!$ids) return null;
    [$sql, $args] = oppm_in($ids, 'CohortID IN ({IN})');
    $s = db()->prepare("SELECT GREATEST(COALESCE((SELECT MAX(CreatedAt) FROM oppm_activity WHERE $sql), '1970-01-01'), " .
                       "COALESCE((SELECT MAX(UpdatedAt) FROM oppm_exercise_submissions WHERE " . str_replace(':oc', ':od', $sql) . "), '1970-01-01'))");
    $args2 = [];
    foreach ($args as $k => $v) { $args2[$k] = $v; $args2[str_replace('oc', 'od', $k)] = $v; }
    $s->execute($args2);
    $v = (string) $s->fetchColumn();
    return $v === '' || str_starts_with($v, '1970') ? null : $v;
}

/** Thống kê ẩn danh giữ lại sau khi xoá: số người học, đã chấp thuận, đồng ý nghiên cứu, điểm KC1–KC4 và C (không định danh). */
function oppm_archive_stats(string $classId): ?array
{
    $ids = oppm_class_cohorts($classId);
    if (!$ids) return null;
    $out = [];
    foreach ($ids as $cid) {
        $c = oppm_cohort_any($cid);
        $m = db()->prepare("SELECT LearnerID FROM oppm_cohort_members WHERE CohortID = :c AND Status = 'ACTIVE'");
        $m->execute(['c' => $cid]);
        $learners = $m->fetchAll(PDO::FETCH_COLUMN);
        $ces = db()->prepare("SELECT ce.*, e.SkillCode, e.Kind, e.Code FROM oppm_cohort_exercises ce JOIN oppm_exercises e ON e.ExerciseID = ce.ExerciseID WHERE ce.CohortID = :c AND ce.Status <> 'HIDDEN'");
        $ces->execute(['c' => $cid]);
        $ceList = $ces->fetchAll();
        $skill = array_fill_keys(array_keys(OPPM_SKILLS), []); $cVals = []; $accepted = 0; $research = 0;
        $agr = oppm_agreement_active('LEARNER', (string) $c['Level']);
        foreach ($learners as $lid) {
            if ($agr) {
                $acc = oppm_acceptance((string) $agr['AgreementID'], 'LEARNER', (string) $lid, $cid);
                if ($acc) { $accepted++; if ((int) $acc['ResearchOptIn'] === 1 && $acc['WithdrawnAt'] === null) $research++; }
            }
            $list = [];
            foreach ($ceList as $ce) $list[] = ['skill' => $ce['SkillCode'], 'summary' => oppm_attempts_summary($ce, (string) $ce['Kind'], oppm_learner_subs($cid, (string) $ce['ExerciseID'], (string) $lid))];
            $b = oppm_basic_scores($list);
            foreach ($b['skills'] as $k => $v) if ($v !== null) $skill[$k][] = $v;
            if ($b['c'] !== null) $cVals[] = $b['c'];
        }
        $out[] = ['label' => $c['Label'], 'level' => $c['Level'], 'learners' => count($learners), 'accepted' => $accepted, 'researchOptIn' => $research,
                  'exercises' => array_column($ceList, 'Code'),
                  'skills' => array_map(static fn ($v) => function_exists('archive_describe') ? archive_describe($v, false) : ['n' => count($v)], $skill),
                  'c' => function_exists('archive_describe') ? archive_describe($cVals, false) : ['n' => count($cVals)]];
    }
    return $out;
}

/** Lớp OPPM kể cả đã ẩn (dùng khi lưu trữ). */
function oppm_cohort_any(string $cohortId): array
{
    $st = db()->prepare('SELECT * FROM oppm_cohorts WHERE CohortID = :c LIMIT 1');
    $st->execute(['c' => $cohortId]);
    return $st->fetch() ?: [];
}

/** Bảng CSV cho gói lưu trữ: điểm kỹ năng từng người học và danh sách bài nộp (tên tệp => các dòng). */
function oppm_archive_csv(string $classId): array
{
    $ids = oppm_class_cohorts($classId);
    if (!$ids) return [];
    $files = [];
    foreach ($ids as $cid) {
        $c = oppm_cohort_any($cid);
        $slug = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $cid);
        $agr = oppm_agreement_active('LEARNER', (string) $c['Level']);
        $ces = db()->prepare("SELECT ce.*, e.SkillCode, e.Kind, e.Code FROM oppm_cohort_exercises ce JOIN oppm_exercises e ON e.ExerciseID = ce.ExerciseID WHERE ce.CohortID = :c AND ce.Status <> 'HIDDEN' ORDER BY e.SkillCode, e.SortOrder");
        $ces->execute(['c' => $cid]);
        $ceList = $ces->fetchAll();
        $m = db()->prepare("SELECT l.LearnerID, l.DisplayName, s.MSSV FROM oppm_cohort_members m JOIN oppm_learners l ON l.LearnerID = m.LearnerID " .
                           "LEFT JOIN students s ON l.Source = 'SV' AND s.StudentID = l.RefID WHERE m.CohortID = :c ORDER BY s.MSSV");
        $m->execute(['c' => $cid]);
        $rows = [array_merge(['MSSV', 'Họ và tên', 'Chấp thuận thỏa thuận', 'Đồng ý nghiên cứu'], array_column($ceList, 'Code'), array_keys(OPPM_SKILLS), ['C', 'Số hoạt động'])];
        foreach ($m->fetchAll() as $l) {
            $acc = $agr ? oppm_acceptance((string) $agr['AgreementID'], 'LEARNER', (string) $l['LearnerID'], $cid) : null;
            $line = [$l['MSSV'], $l['DisplayName'], $acc ? $acc['AcceptedAt'] : '', $acc && (int) $acc['ResearchOptIn'] === 1 && $acc['WithdrawnAt'] === null ? 'Có' : ''];
            $list = [];
            foreach ($ceList as $ce) {
                $sum = oppm_attempts_summary($ce, (string) $ce['Kind'], oppm_learner_subs($cid, (string) $ce['ExerciseID'], (string) $l['LearnerID']));
                $line[] = $sum['score'] ?? '';
                $list[] = ['skill' => $ce['SkillCode'], 'summary' => $sum];
            }
            $b = oppm_basic_scores($list);
            foreach ($b['skills'] as $v) $line[] = $v ?? '';
            $line[] = $b['c'] ?? '';
            $a = db()->prepare('SELECT COUNT(*) FROM oppm_activity WHERE CohortID = :c AND LearnerID = :l');
            $a->execute(['c' => $cid, 'l' => $l['LearnerID']]);
            $line[] = (int) $a->fetchColumn();
            $rows[] = $line;
        }
        $files['oppm/' . $slug . '-diem-ky-nang.csv'] = $rows;
        $x = db()->prepare("SELECT s.MSSV, l.DisplayName, e.Code, e.Title, x.AttemptNo, x.Status, x.StartedAt, x.SubmittedAt, x.SysScore, x.FinalScore, x.FinalNote, x.GradedAt " .
                           "FROM oppm_exercise_submissions x JOIN oppm_exercises e ON e.ExerciseID = x.ExerciseID JOIN oppm_learners l ON l.LearnerID = x.LearnerID " .
                           "LEFT JOIN students s ON l.Source = 'SV' AND s.StudentID = l.RefID WHERE x.CohortID = :c AND x.Status <> 'DRAFT' ORDER BY s.MSSV, e.Code, x.AttemptNo");
        $x->execute(['c' => $cid]);
        $rows = [['MSSV', 'Họ và tên', 'Mã bài', 'Tên bài', 'Lần', 'Trạng thái', 'Bắt đầu', 'Nộp', 'Hệ thống đề xuất', 'Điểm chính thức', 'Nhận xét', 'Duyệt lúc']];
        foreach ($x->fetchAll(PDO::FETCH_NUM) as $r) $rows[] = $r;
        $files['oppm/' . $slug . '-bai-nop.csv'] = $rows;
    }
    return $files;
}
