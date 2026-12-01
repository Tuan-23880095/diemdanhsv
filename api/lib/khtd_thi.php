<?php
/**
 * api/lib/khtd_thi.php — Điều khiển giờ thi cho phiếu online có giám sát (thi thực hành Đ&KV phiếu 7; docs/04 mục 39c).
 * Giống phòng thi KIEMTRA (kiemtra/): giảng viên bấm "Bắt đầu" → chờ N phút (đọc quy định, sắp mẫu) → tính giờ →
 * hết giờ trình duyệt SV tự nộp; giảng viên cộng giờ (cả lớp / từng SV), thu bài chung, thu bài từng SV (kể cả bài
 * đang khoá), mở khoá từ bảng giám sát không cần PIN.
 *
 *  - Bật khi SchemaJSON 'giam_sat' có 'thoi_gian_phut' (vd 60) — 'cho_phut' mặc định 5.
 *  - Trạng thái: MỘT dòng audit_log TargetType 'khtd_thi', TargetID = WorksheetID (UPDATE tại chỗ, không migration):
 *    Data = {startAt (unix, đã cộng thời gian chờ), choGiay, phut, them (phút cộng cả lớp), themSv {StudentID: phút},
 *    thuAt (unix | null — thu bài chung)}. Mọi thao tác ghi thêm log_audit 'khtdThi' để tra lại.
 *  - Pha: 'chua' (GV chưa bấm bắt đầu) · 'cho' (đếm ngược trước giờ làm) · 'lam' · 'het'. Máy chủ là chuẩn giờ.
 *  - Thu bài = chuyển nháp sang SUBMITTED (không chấm ngay vì chấm mỗi bài mất 10–30 giây); trang quản lý gọi
 *    khtdRegrade lần lượt từng bài vừa thu.
 */

const KHTD_THI_GRACE_SAVE = 60;    // giây: sau giờ kết thúc vẫn nhận lưu nháp (đồng hồ máy SV lệch, mạng chậm)
const KHTD_THI_GRACE_SUBMIT = 180; // giây: sau giờ kết thúc vẫn nhận SV tự nộp; quá nữa thì chờ giám thị thu

/** Cấu hình giờ thi của phiếu, null nếu phiếu không bật. */
function khtd_thi_cfg(array $schema): ?array
{
    $g = $schema['giam_sat'] ?? null;
    if (!is_array($g) || empty($g['thoi_gian_phut'])) return null;
    return ['phut' => max(1, min(300, (int) $g['thoi_gian_phut'])), 'cho' => max(0, min(30, (int) ($g['cho_phut'] ?? 5)))];
}

function khtd_thi_state(string $worksheetId): ?array
{
    $st = db()->prepare("SELECT `Data` FROM audit_log WHERE TargetType = 'khtd_thi' AND TargetID = :w LIMIT 1");
    $st->execute(['w' => $worksheetId]);
    $d = $st->fetchColumn();
    $d = $d === false ? null : json_decode((string) $d, true);
    return is_array($d) && !empty($d['startAt']) ? $d : null;
}

function khtd_thi_save(string $worksheetId, array $state, string $actor, string $op): void
{
    $json = json_encode($state, JSON_UNESCAPED_UNICODE);
    $up = db()->prepare("UPDATE audit_log SET `Data` = :d, `Time` = NOW() WHERE TargetType = 'khtd_thi' AND TargetID = :w");
    $up->execute(['d' => $json, 'w' => $worksheetId]);
    if ($up->rowCount() === 0 && !khtd_thi_state_row_exists($worksheetId)) {
        log_audit($actor, 'LECTURER', 'khtdThiState', 'khtd_thi', $worksheetId, $state);
    }
    log_audit($actor, 'LECTURER', 'khtdThi', 'worksheet', $worksheetId, ['op' => $op] + $state);
}

function khtd_thi_state_row_exists(string $worksheetId): bool
{
    $st = db()->prepare("SELECT 1 FROM audit_log WHERE TargetType = 'khtd_thi' AND TargetID = :w LIMIT 1");
    $st->execute(['w' => $worksheetId]);
    return (bool) $st->fetchColumn();
}

/**
 * Đồng hồ của một SV (hoặc của cả lớp khi $studentId = ''). Trả null nếu phiếu không bật giờ thi.
 * ['phase', 'now', 'startAt', 'endAt', 'conLai' (giây tới mốc kế tiếp), 'phut', 'them', 'thu' (đã thu chung)].
 */
function khtd_thi_clock(array $ws, string $studentId = '', ?array $state = null, ?array $cfg = null): ?array
{
    $cfg = $cfg ?? khtd_thi_cfg($ws['schema']);
    if (!$cfg) return null;
    $s = $state ?? khtd_thi_state((string) $ws['WorksheetID']);
    $now = time();
    if (!$s) return ['phase' => 'chua', 'now' => $now, 'startAt' => null, 'endAt' => null, 'conLai' => null, 'phut' => $cfg['phut'], 'cho' => $cfg['cho'], 'them' => 0, 'thu' => false];
    $them = (int) ($s['them'] ?? 0) + ($studentId !== '' ? (int) (((array) ($s['themSv'] ?? []))[$studentId] ?? 0) : 0);
    $start = (int) $s['startAt'];
    $end = $start + ((int) $s['phut'] + $them) * 60;
    if (!empty($s['thuAt'])) $end = min($end, (int) $s['thuAt']);
    $moLai = $studentId !== '' ? (int) (((array) ($s['moSv'] ?? []))[$studentId] ?? 0) : 0;   // giảng viên "Mở lại bài" cho riêng SV này
    if ($moLai > $end && $now >= $start) $end = $moLai;
    $phase = $now < $start ? 'cho' : ($now < $end ? 'lam' : 'het');
    return ['phase' => $phase, 'now' => $now, 'startAt' => $start, 'endAt' => $end,
            'conLai' => $phase === 'cho' ? $start - $now : ($phase === 'lam' ? $end - $now : 0),
            'phut' => (int) $s['phut'], 'cho' => (int) round(((int) ($s['choGiay'] ?? 0)) / 60), 'them' => $them, 'thu' => !empty($s['thuAt'])];
}

/**
 * Chặn lưu / nộp ngoài giờ (gọi ở lưu nháp, nộp, tải ảnh). Trả true nếu được phép; false thì đã api_fail.
 * Trước giờ làm vẫn cho lưu nháp rỗng (để SV hiện trong bảng giám sát), nhưng không cho nộp.
 */
function khtd_thi_guard(array $ws, string $studentId, string $kind): bool
{
    $c = khtd_thi_clock($ws, $studentId);
    if (!$c) return true;
    if ($c['phase'] === 'chua' || $c['phase'] === 'cho') {
        if ($kind === 'save') return true;
        api_fail($c['phase'] === 'chua' ? 'Giám thị chưa bắt đầu giờ thi.' : 'Chưa đến giờ làm bài — còn ' . $c['conLai'] . ' giây.');
        return false;
    }
    if ($c['phase'] === 'het') {
        $late = $c['now'] - $c['endAt'];
        if ($kind === 'save' && $late > KHTD_THI_GRACE_SAVE) { api_fail('Đã hết giờ làm bài — bấm "Nộp phiếu" ngay.'); return false; }
        if ($kind === 'submit' && $late > KHTD_THI_GRACE_SUBMIT) { api_fail('Đã hết giờ làm bài. Giơ tay để giám thị thu bài.'); return false; }
    }
    return true;
}

/** Chuyển bản nháp mới nhất của SV sang SUBMITTED (giảng viên thu bài). Trả SubmissionID hoặc null nếu không có nháp. */
function khtd_thi_collect_one(array $ws, string $studentId, string $by): ?string
{
    $sum = khtd_attempt_summary($ws, khtd_student_attempts($ws['WorksheetID'], $studentId), khtd_extra_attempts($ws['WorksheetID'], $studentId));
    $sub = $sum['latest'];
    if (!$sub || $sub['Status'] !== 'DRAFT') return null;
    $u = db()->prepare("UPDATE khtd_submissions SET Status = 'SUBMITTED', SubmittedAt = NOW() WHERE SubmissionID = :id AND Status = 'DRAFT'");
    $u->execute(['id' => $sub['SubmissionID']]);
    if ($u->rowCount() === 0) return null;
    log_audit($by, 'LECTURER', 'khtdThiCollect', 'submission', $sub['SubmissionID'], ['studentId' => $studentId, 'worksheetId' => $ws['WorksheetID']]);
    if (khtd_giamsat_cfg($ws['schema'])) khtd_giamsat_log($studentId, $ws['WorksheetID'], 'stop', 'Giảng viên thu bài', $sub);
    return (string) $sub['SubmissionID'];
}

/** Giám thị đã thu riêng bài của SV (collect_sv) mà chưa mở lại → không được "Làm lại" nộp thêm lần nữa. */
function khtd_thi_bi_khoa(array $ws, string $studentId): bool
{
    $s = khtd_thi_state((string) $ws['WorksheetID']);
    return $s && !empty(((array) ($s['khoaSv'] ?? []))[$studentId]);
}

function khtd_thi_set_khoa(string $wid, ?array &$s, string $sid, bool $on, string $by, string $op): void
{
    if (!$s) return;
    $k = (array) ($s['khoaSv'] ?? []);
    if ($on) $k[$sid] = time(); else unset($k[$sid]);
    $s['khoaSv'] = (object) $k;
    khtd_thi_save($wid, $s, $by, $op);
}

/** SV của lớp theo MSSV → StudentID (đã kiểm tra đang học lớp). */
function khtd_thi_student(string $classId, string $mssv): string
{
    $st = db()->prepare("SELECT s.StudentID FROM enrollments e JOIN students s ON s.StudentID = e.StudentID WHERE e.ClassID = :c AND e.Status = 'ACTIVE' AND s.MSSV = :m LIMIT 1");
    $st->execute(['c' => $classId, 'm' => $mssv]);
    $id = $st->fetchColumn();
    if (!$id) throw new RuntimeException('Không tìm thấy sinh viên ' . $mssv . ' trong lớp.');
    return (string) $id;
}

/**
 * POST khtdThi {token, worksheetId, op, phut?, cho?, mssv?} — giảng viên điều khiển giờ thi:
 *  start {phut, cho} · extend {phut} (cả lớp; cũng huỷ "thu chung" nếu đã thu nhầm) · extend_sv {mssv, phut}
 *  · collect_all · collect_sv {mssv} · unlock_sv {mssv} · doi_may {mssv} (bỏ gắn máy, máy kế tiếp vào được)
 *  · reopen_sv {mssv, phut} (mở lại bài đã nộp / bị thu nhầm thành nháp, cho làm thêm phut phút kể cả sau thu chung)
 *  · xoa_sv {mssv} (xoá bài của SV để làm lại từ đầu — bản sao lưu đầy đủ ghi vào audit_log 'khtdXoaBai')
 *  · reset (giờ thi về "chưa bắt đầu" — dùng cho phiên thi mới).
 * Trả {clock, collected: [SubmissionID…]} — trang quản lý chấm lần lượt các bài vừa thu bằng khtdRegrade.
 */
function action_khtd_thi(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    $ws = khtd_worksheet((string) ($params['worksheetId'] ?? ''));
    assert_class_access($me, (string) $ws['ClassID']);
    $cfg = khtd_thi_cfg($ws['schema']);
    $gs = khtd_giamsat_cfg($ws['schema']);
    $op = (string) ($params['op'] ?? '');
    $by = (string) ($me['userId'] ?? ($me['UserID'] ?? ''));
    $wid = (string) $ws['WorksheetID'];
    $s = khtd_thi_state($wid);
    $collected = [];
    $mssv = preg_replace('/\D/', '', (string) ($params['mssv'] ?? ''));
    $phut = max(-60, min(120, (int) ($params['phut'] ?? 0)));

    if (in_array($op, ['start', 'extend', 'extend_sv', 'collect_all', 'reset'], true) && !$cfg) { api_fail('Phiếu này chưa bật giờ thi (giam_sat.thoi_gian_phut).'); return; }
    switch ($op) {
        case 'start':
            $p = max(1, min(300, (int) ($params['phut'] ?? $cfg['phut'])));
            $c = max(0, min(30, (int) ($params['cho'] ?? $cfg['cho'])));
            $s = ['startAt' => time() + $c * 60, 'choGiay' => $c * 60, 'phut' => $p, 'them' => 0, 'themSv' => (object) [], 'moSv' => (object) [], 'thuAt' => null];
            if ($ws['Status'] !== 'OPEN') db()->prepare("UPDATE khtd_worksheets SET Status = 'OPEN' WHERE WorksheetID = :id")->execute(['id' => $wid]);
            khtd_thi_save($wid, $s, $by, $op);
            break;
        case 'extend':
            if (!$s) { api_fail('Chưa bắt đầu giờ thi.'); return; }
            $s['them'] = max(-60, (int) ($s['them'] ?? 0) + $phut);
            $s['thuAt'] = null;
            khtd_thi_save($wid, $s, $by, $op . ':' . $phut);
            break;
        case 'extend_sv':
            if (!$s) { api_fail('Chưa bắt đầu giờ thi.'); return; }
            $sid = khtd_thi_student((string) $ws['ClassID'], $mssv);
            $t = (array) ($s['themSv'] ?? []);
            $t[$sid] = (int) ($t[$sid] ?? 0) + $phut;
            $s['themSv'] = (object) $t;
            khtd_thi_save($wid, $s, $by, $op . ':' . $mssv . ':' . $phut);
            break;
        case 'collect_all':
            if ($s) { $s['thuAt'] = time(); khtd_thi_save($wid, $s, $by, $op); }
            $st = db()->prepare("SELECT DISTINCT StudentID FROM khtd_submissions WHERE WorksheetID = :w AND Status = 'DRAFT'");
            $st->execute(['w' => $wid]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                $id = khtd_thi_collect_one($ws, (string) $sid, $by);
                if ($id) $collected[] = $id;
            }
            break;
        case 'collect_sv':
            $sid = khtd_thi_student((string) $ws['ClassID'], $mssv);
            $id = khtd_thi_collect_one($ws, $sid, $by);
            khtd_thi_set_khoa($wid, $s, $sid, true, $by, $op . ':' . $mssv);   // thu bài = khoá hẳn (không "Làm lại" được nữa)
            if (!$id) { api_ok(['clock' => khtd_thi_clock($ws, '', $s, $cfg), 'collected' => [], 'note' => 'Bài của ' . $mssv . ' đã nộp trước đó — đã khoá, không nộp lại được nữa.']); return; }
            $collected[] = $id;
            break;
        case 'unlock_sv':
            if (!$gs) { api_fail('Phiếu này không bật giám sát.'); return; }
            $sid = khtd_thi_student((string) $ws['ClassID'], $mssv);
            $stt = khtd_giamsat_state($wid, $sid, $gs);
            if (!$stt['locked']) { api_fail('Bài của ' . $mssv . ' không bị khoá.'); return; }
            khtd_giamsat_log($sid, $wid, 'unlock', 'Giảng viên mở khoá từ bảng giám sát' . ($stt['netLocked'] ? ' (khoá do mất kết nối)' : '') . ' sau ' . $stt['violations'] . ' vi phạm', khtd_giamsat_latest($ws, $sid));
            if (!empty($gs['netLockSec'])) khtd_giamsat_hb_touch($wid, $sid, true);
            log_audit($by, 'LECTURER', 'khtdGsUnlockGv', 'worksheet', $wid, ['studentId' => $sid]);
            break;
        case 'doi_may':
            $sid = khtd_thi_student((string) $ws['ClassID'], $mssv);
            $cur = khtd_may_get($wid, $sid);
            db()->prepare("UPDATE audit_log SET `Data` = :d, `Time` = NOW() WHERE TargetType = 'khtd_may' AND TargetID = :w AND Actor = :s")
                ->execute(['d' => json_encode(['d' => '', 'ua' => '', 'old' => $cur ? ($cur['d'] !== '' ? $cur['d'] : $cur['old']) : '']), 'w' => $wid, 's' => $sid]);
            if ($gs) khtd_giamsat_log($sid, $wid, 'may_doi', 'Giảng viên cho đổi máy', khtd_giamsat_latest($ws, $sid));
            if ($gs && !empty($gs['netLockSec'])) khtd_giamsat_hb_touch($wid, $sid, true);   // không tính khoảng chuyển máy là mất kết nối
            log_audit($by, 'LECTURER', 'khtdDoiMay', 'worksheet', $wid, ['studentId' => $sid]);
            break;
        case 'reopen_sv':
            $sid = khtd_thi_student((string) $ws['ClassID'], $mssv);
            $sum = khtd_attempt_summary($ws, khtd_student_attempts($wid, $sid), khtd_extra_attempts($wid, $sid));
            $sub = $sum['latest'];
            if (!$sub) { api_fail($mssv . ' chưa có bài để mở lại.'); return; }
            if ($sub['Status'] === 'DRAFT') { api_fail('Bài của ' . $mssv . ' đang làm, không cần mở lại.'); return; }
            if ($sub['Status'] === 'FINAL') { api_fail('Bài của ' . $mssv . ' đã chốt điểm chính thức — không mở lại được. Dùng “Xoá bài” nếu thật sự cần làm lại.'); return; }
            $full = db()->prepare('SELECT * FROM khtd_submissions WHERE SubmissionID = :id');
            $full->execute(['id' => $sub['SubmissionID']]);
            log_audit($by, 'LECTURER', 'khtdMoLaiBai', 'submission', (string) $sub['SubmissionID'], ['saoLuu' => $full->fetch()]);   // giữ điểm / chấm cũ để tra lại
            db()->prepare("UPDATE khtd_submissions SET Status = 'DRAFT', SubmittedAt = NULL, AiScore = NULL, AiJSON = NULL, AiModel = NULL, AiGradedAt = NULL WHERE SubmissionID = :id")
                ->execute(['id' => $sub['SubmissionID']]);
            $p = $phut > 0 ? $phut : 10;
            if ($s) {
                $k = (array) ($s['khoaSv'] ?? []); unset($k[$sid]); $s['khoaSv'] = (object) $k;
                $m = (array) ($s['moSv'] ?? []);
                $m[$sid] = time() + $p * 60;
                $s['moSv'] = (object) $m;
                khtd_thi_save($wid, $s, $by, $op . ':' . $mssv . ':' . $p);
            }
            if ($gs) {
                $stt = khtd_giamsat_state($wid, $sid, $gs);
                khtd_giamsat_log($sid, $wid, $stt['locked'] ? 'unlock' : 'may_doi', 'Giảng viên mở lại bài (làm thêm ' . $p . ' phút)', khtd_giamsat_latest($ws, $sid));
                if (!empty($gs['netLockSec'])) khtd_giamsat_hb_touch($wid, $sid, true);
            }
            break;
        case 'xoa_sv':
            $sid = khtd_thi_student((string) $ws['ClassID'], $mssv);
            $all = db()->prepare('SELECT * FROM khtd_submissions WHERE WorksheetID = :w AND StudentID = :s ORDER BY AttemptNo');
            $all->execute(['w' => $wid, 's' => $sid]);
            $rows = $all->fetchAll();
            if (!$rows) { api_fail($mssv . ' chưa có bài nào để xoá.'); return; }
            foreach ($rows as $r) log_audit($by, 'LECTURER', 'khtdXoaBai', 'submission', (string) $r['SubmissionID'], ['saoLuu' => $r]);   // sao lưu đầy đủ trước khi xoá
            db()->prepare('DELETE FROM khtd_submissions WHERE WorksheetID = :w AND StudentID = :s')->execute(['w' => $wid, 's' => $sid]);
            db()->prepare("UPDATE audit_log SET `Data` = :d, `Time` = NOW() WHERE TargetType = 'khtd_may' AND TargetID = :w AND Actor = :s")
                ->execute(['d' => json_encode(['d' => '', 'ua' => '', 'old' => '']), 'w' => $wid, 's' => $sid]);   // gỡ gắn máy
            if ($gs) khtd_giamsat_log($sid, $wid, 'reset', 'Giảng viên xoá bài — làm lại từ đầu, xoá số vi phạm', null);
            if ($s) {
                $m = (array) ($s['moSv'] ?? []); unset($m[$sid]); $s['moSv'] = (object) $m;
                $k = (array) ($s['khoaSv'] ?? []); unset($k[$sid]); $s['khoaSv'] = (object) $k;
                $c = khtd_thi_clock($ws, $sid, $s, $cfg);
                if ($c && $c['phase'] === 'het') { $m[$sid] = time() + 10 * 60; $s['moSv'] = (object) $m; }   // đã hết giờ chung: cho 10 phút, GV cộng thêm nếu cần
                khtd_thi_save($wid, $s, $by, $op . ':' . $mssv);
            }
            if ($gs && !empty($gs['netLockSec'])) khtd_giamsat_hb_touch($wid, $sid, true);
            break;
        case 'reset':
            db()->prepare("UPDATE audit_log SET `Data` = :d, `Time` = NOW() WHERE TargetType = 'khtd_thi' AND TargetID = :w")
                ->execute(['d' => json_encode(['startAt' => null, 'reset' => true]), 'w' => $wid]);   // về "chưa bắt đầu"; nhật ký 'khtdThi' vẫn giữ
            log_audit($by, 'LECTURER', 'khtdThi', 'worksheet', $wid, ['op' => 'reset']);
            $s = null;
            break;
        default:
            api_fail('Thao tác không hợp lệ.');
            return;
    }
    api_ok(['clock' => khtd_thi_clock($ws, '', $s, $cfg), 'collected' => $collected]);
}

/* ------------------------------------------------------------------ */
/*  Một MSSV — một máy (phiếu có giám sát; mục 39d)                    */
/* ------------------------------------------------------------------ */
/*
 * Trình duyệt tạo mã máy ngẫu nhiên (localStorage 'khtd_may') và gửi kèm mọi lời gọi (APIService → deviceId).
 * Lần đầu SV mở phiếu thi, máy đó được gắn với bài: MỘT dòng audit_log TargetType 'khtd_may', TargetID = WorksheetID,
 * Actor = StudentID, Data = {d: mã máy, ua, at} (UPDATE tại chỗ). Máy khác vào cùng MSSV → bị chặn (ghi sự kiện
 * 'may_khac' cho giảng viên thấy) cho tới khi giảng viên bấm "Đổi máy" (khtdThi op doi_may) — máy kế tiếp vào sẽ được gắn.
 * Trước khi giảng viên bấm "Bắt đầu thi" (pha 'chua'), máy mới vào thay chỗ máy cũ (SV đổi máy lúc chuẩn bị).
 * Bài đã nộp / chế độ ôn tập: không kiểm tra.
 */

function khtd_may_get(string $worksheetId, string $studentId): ?array
{
    $st = db()->prepare("SELECT `Data`, `Time` FROM audit_log WHERE TargetType = 'khtd_may' AND TargetID = :w AND Actor = :s LIMIT 1");
    $st->execute(['w' => $worksheetId, 's' => $studentId]);
    $r = $st->fetch();
    if (!$r) return null;
    $d = json_decode((string) $r['Data'], true) ?: [];
    return ['d' => (string) ($d['d'] ?? ''), 'ua' => (string) ($d['ua'] ?? ''), 'old' => (string) ($d['old'] ?? ''), 'at' => (string) $r['Time'], 'exists' => true];
}

function khtd_may_set(string $worksheetId, string $studentId, string $device): void
{
    $data = json_encode(['d' => $device, 'ua' => khtd_may_ua()], JSON_UNESCAPED_UNICODE);
    $up = db()->prepare("UPDATE audit_log SET `Data` = :d, `Time` = NOW() WHERE TargetType = 'khtd_may' AND TargetID = :w AND Actor = :s");
    $up->execute(['d' => $data, 'w' => $worksheetId, 's' => $studentId]);
    if ($up->rowCount() === 0 && !khtd_may_get($worksheetId, $studentId)) {
        log_audit($studentId, 'STUDENT', 'khtdMay', 'khtd_may', $worksheetId, ['d' => $device, 'ua' => khtd_may_ua()]);
    }
}

/** Mô tả ngắn thiết bị (cho giảng viên nhận ra máy): hệ điều hành + trình duyệt. */
function khtd_may_ua(): string
{
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    $os = preg_match('/iPhone|iPad/i', $ua) ? 'iPhone/iPad' : (preg_match('/Android/i', $ua) ? 'Android' : (preg_match('/Windows/i', $ua) ? 'Windows' : (preg_match('/Mac OS/i', $ua) ? 'Mac' : (preg_match('/Linux/i', $ua) ? 'Linux' : 'Máy khác'))));
    $br = preg_match('/Edg\//', $ua) ? 'Edge' : (preg_match('/CriOS|Chrome\//', $ua) ? 'Chrome' : (preg_match('/Firefox|FxiOS/', $ua) ? 'Firefox' : (preg_match('/Safari\//', $ua) ? 'Safari' : 'trình duyệt khác')));
    return $os . ' · ' . $br;
}

/** Chặn máy thứ hai. Trả true nếu được phép; false thì đã api_fail. */
function khtd_may_guard(array $me, array $ws, array $params): bool
{
    if (!empty($me['review'])) return true;
    $gs = khtd_giamsat_cfg($ws['schema']);
    if (!$gs) return true;
    $sid = (string) $me['studentId']; $wid = (string) $ws['WorksheetID'];
    $latest = khtd_giamsat_latest($ws, $sid);
    if ($latest && $latest['Status'] !== 'DRAFT') return true;   // đã nộp: chỉ xem
    $dev = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($params['deviceId'] ?? ''));
    if (strlen($dev) < 8) { api_fail('Trình duyệt này không gửi được mã máy — tải lại trang (không dùng chế độ ẩn danh).'); return false; }
    $cur = khtd_may_get($wid, $sid);
    if (!$cur || $cur['d'] === '') {
        // Sau "Đổi máy": máy cũ (vẫn đang mở, gửi nhịp) không được tự gắn lại — chỉ máy khác mới được.
        if ($cur && $cur['old'] !== '' && hash_equals($cur['old'], $dev)) {
            api_fail('Giám thị đã chuyển bài của em sang máy khác — đăng nhập trên máy mới để làm tiếp.');
            return false;
        }
        khtd_may_set($wid, $sid, $dev);
        return true;
    }
    if (hash_equals($cur['d'], $dev)) return true;
    $c = khtd_thi_clock($ws, $sid);
    if ($c && $c['phase'] === 'chua') {   // chưa bắt đầu giờ thi: máy mới thay máy cũ
        khtd_may_set($wid, $sid, $dev);
        khtd_giamsat_log($sid, $wid, 'may_doi', 'Đổi sang ' . khtd_may_ua() . ' (trước giờ thi)', $latest);
        return true;
    }
    khtd_giamsat_log($sid, $wid, 'may_khac', 'Máy khác (' . khtd_may_ua() . ') vào cùng MSSV — đã chặn', $latest);
    api_fail('Bài thi của MSSV này đang làm trên một máy khác (' . $cur['ua'] . '). Mỗi sinh viên chỉ làm trên một máy. Cần đổi máy thì giơ tay để giám thị bấm “Đổi máy”.');
    return false;
}

/**
 * POST khtdMoPhongThi {token, worksheetId} — chuẩn bị buổi thi cho mã vào phòng (mục 39e):
 * dùng lại buổi "Thi thực hành …" của lớp trong NGÀY HÔM NAY nếu đã có, nếu chưa thì tạo buổi mới ghi ngày, giờ hệ thống
 * (SessionNo = lớn nhất hiện có + 1, tối thiểu 99 để không lẫn với các buổi thực tập). Trang quản lý gọi tiếp
 * openAttendance trên buổi này để sinh mã 4 ký tự (cùng cơ chế điểm danh; SV đăng nhập phòng thi bằng mã đó).
 */
function action_khtd_mo_phong_thi(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    $ws = khtd_worksheet((string) ($params['worksheetId'] ?? ''));
    $classId = (string) $ws['ClassID'];
    assert_class_access($me, $classId);
    $now = new DateTimeImmutable(db_now());
    $today = $now->format('Y-m-d');
    $prefix = 'Thi thực hành';
    $st = db()->prepare("SELECT SessionID, SessionNo, Content FROM sessions WHERE ClassID = :c AND `Date` = :d AND Content LIKE :p AND Status = 'ACTIVE' ORDER BY SessionNo DESC LIMIT 1");
    $st->execute(['c' => $classId, 'd' => $today, 'p' => $prefix . '%']);
    $ses = $st->fetch();
    if (!$ses) {
        $mx = db()->prepare('SELECT COALESCE(MAX(SessionNo), 0) FROM sessions WHERE ClassID = :c');
        $mx->execute(['c' => $classId]);
        $no = max(99, (int) $mx->fetchColumn() + 1);
        $content = $prefix . ' – ' . $ws['Title'] . ' (phiếu ' . $ws['No'] . ') – ' . $now->format('d/m/Y H:i');
        $id = new_id('SES');
        $thu = ['Chủ nhật', 'Thứ Hai', 'Thứ Ba', 'Thứ Tư', 'Thứ Năm', 'Thứ Sáu', 'Thứ Bảy'][(int) $now->format('w')];
        db()->prepare('INSERT INTO sessions (SessionID, ClassID, SessionNo, `Date`, DayOfWeek, StartTime, EndTime, Content, Status) ' .
            "VALUES (:id, :c, :no, :d, :dow, :st, NULL, :ct, 'ACTIVE')")
            ->execute(['id' => $id, 'c' => $classId, 'no' => $no, 'd' => $today, 'dow' => $thu, 'st' => $now->format('H:i'), 'ct' => mb_substr($content, 0, 250)]);
        log_audit((string) ($me['userId'] ?? ''), (string) ($me['role'] ?? 'LECTURER'), 'KHTD_PHONG_THI_SESSION', 'SESSION', $id, ['worksheetId' => $ws['WorksheetID'], 'sessionNo' => $no]);
        $ses = ['SessionID' => $id, 'SessionNo' => $no, 'Content' => $content];
    }
    api_ok(['sessionId' => (string) $ses['SessionID'], 'sessionNo' => (int) $ses['SessionNo'], 'content' => (string) $ses['Content'],
            'windowMinutes' => (int) ((app_config()['app']['max_window_minutes'] ?? 60) ?: 60)]);
}
