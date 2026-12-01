<?php
/**
 * api/lib/khtd_giamsat.php — Giám sát chống gian lận cho phiếu online (docs/04 mục 39).
 *
 *  - Phiếu bật giám sát khi SchemaJSON có 'giam_sat' => ['max' => 3, 'blur_grace_sec' => 3] (vd phiếu thử Đ&KV số 6).
 *  - Trình duyệt (js/ui/KhtdGiamSat.js) báo sự kiện: rời trang, mất tiêu điểm lâu, chia đôi / thu nhỏ màn hình,
 *    sao chép / cắt / dán, phím công cụ nhà phát triển, PrintScreen. Lúc SV bấm "Chụp ảnh" / "Chọn ảnh" mẫu thì
 *    tạm ngưng theo dõi (mở camera là rời trang hợp lệ). Logic phát hiện lấy từ KIEMTRA (kiemtra/assets/sv.js).
 *  - Đủ 'max' lần vi phạm → KHOÁ bài: máy chủ từ chối lưu nháp / nộp / tải ảnh. Giảng viên đến bàn, nhập PIN 6 số
 *    của phiếu trên máy SV (khtdGsUnlock) → mở, cho thêm 1 lượt (ngưỡng = số vi phạm lúc mở + 1); vi phạm tiếp lại khoá (giống KIEMTRA).
 *    PIN = HMAC(WorksheetID) với khoá lấy từ config.php (không lưu, không có trong Git); GV xem ở trang Duyệt phiếu.
 *  - Sự kiện ghi vào audit_log (Action 'khtdGiamSat', TargetType 'khtd_gs', TargetID = WorksheetID, Actor = StudentID)
 *    → không thêm bảng, không migration, không đụng AnswersJSON (không tranh ghi với lưu nháp).
 *  - Mất kết nối (thi thực hành Đ&KV phiếu 7): 'giam_sat' => [..., 'mat_ket_noi_giay' => 180]. Trình duyệt gửi nhịp 'hb'
 *    mỗi ~15 giây; máy chủ giữ MỘT dòng 'khtd_gs_hb' / SV / phiếu (UPDATE, không phình audit_log). Hai nhịp cách nhau quá
 *    ngưỡng (rớt mạng, tắt máy, đóng trình duyệt rồi mở lại) → ghi 'netlock' → KHOÁ, chỉ mở bằng PIN (như vi phạm).
 *    Trình duyệt cũng tự hiện màn khoá khi tự đo mất kết nối quá ngưỡng (máy chủ không với tới được thì không chờ máy chủ).
 *  - Tín hiệu từ trình duyệt có thể bị tắt hoặc giả; đây là công cụ hỗ trợ giám thị, không phải bằng chứng duy nhất.
 */

const KHTD_GS_COUNTED = ['hidden', 'blur', 'split', 'copy', 'cut', 'paste', 'devtools', 'printscreen'];
const KHTD_GS_CLIENT_INFO = ['start', 'back', 'photo', 'offline', 'online', 'stop', 'hb', 'netlock'];   // trình duyệt được báo
const KHTD_GS_SERVER_INFO = ['unlock', 'pin_fail', 'netlock', 'may_khac', 'may_doi', 'reset'];                         // máy chủ ghi (netlock: cả hai phía)
const KHTD_GS_MAX_EVENTS = 400;      // chặn spam: tối đa số sự kiện / SV / phiếu
const KHTD_GS_PIN_TRIES = 5;         // nhập sai PIN tối đa / 10 phút / SV / phiếu

/** Cấu hình giám sát của phiếu, null nếu phiếu không bật. */
function khtd_giamsat_cfg(array $schema): ?array
{
    $g = $schema['giam_sat'] ?? null;
    if (!is_array($g)) return null;
    return [
        'max'          => max(1, min(20, (int) ($g['max'] ?? 3))),
        'blurGraceSec' => max(0, min(30, (int) ($g['blur_grace_sec'] ?? 3))),
        'netLockSec'   => isset($g['mat_ket_noi_giay']) ? max(30, min(1800, (int) $g['mat_ket_noi_giay'])) : 0,   // 0 = không khoá khi mất mạng
        'noPhoto'      => !empty($g['khong_anh']),
    ];
}

/** PIN giám thị 6 số của một phiếu (ổn định, không lưu; khoá bí mật lấy từ config.php). */
function khtd_giamsat_pin(string $worksheetId): string
{
    $cfg = app_config();
    $key = (string) ($cfg['app']['giamsat_secret'] ?? '');
    if ($key === '') $key = 'gs|' . (string) ($cfg['db']['pass'] ?? '') . '|' . (string) ($cfg['db']['name'] ?? '') . '|' . (string) ($cfg['gemini']['api_key'] ?? '');
    $h = hash_hmac('sha256', 'khtd_gs_pin|' . $worksheetId, $key);
    return str_pad((string) (hexdec(substr($h, 0, 8)) % 1000000), 6, '0', STR_PAD_LEFT);
}

/** Nhật ký sự kiện của một SV trên một phiếu, cũ → mới. */
function khtd_giamsat_events(string $worksheetId, string $studentId): array
{
    $stmt = db()->prepare("SELECT `Time`, `Data` FROM audit_log WHERE TargetType = 'khtd_gs' AND TargetID = :w AND Actor = :s");
    $stmt->execute(['w' => $worksheetId, 's' => $studentId]);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $d = json_decode((string) $r['Data'], true) ?: [];
        $out[] = ['at' => (string) $r['Time'], 'ts' => (float) ($d['ts'] ?? 0), 'type' => (string) ($d['type'] ?? ''), 'detail' => (string) ($d['detail'] ?? ''),
                  'attemptNo' => (int) ($d['attemptNo'] ?? 0), 'counted' => in_array($d['type'] ?? '', KHTD_GS_COUNTED, true)];
    }
    // `Time` chỉ chính xác tới giây → xếp theo dấu thời gian micro giây ghi trong Data.
    usort($out, static fn ($a, $b) => [$a['at'], $a['ts']] <=> [$b['at'], $b['ts']]);
    foreach ($out as &$e) unset($e['ts']);
    unset($e);
    return $out;
}

/** Trạng thái giám sát của một SV: số vi phạm, số lần mở khoá, ngưỡng hiện tại, có đang khoá không. */
function khtd_giamsat_state(string $worksheetId, string $studentId, array $cfg, ?array $events = null): array
{
    $ev = $events ?? khtd_giamsat_events($worksheetId, $studentId);
    // Mỗi lần mở khoá: ngưỡng mới = số vi phạm lúc mở + 1 (vi phạm phát sinh trong lúc đang khoá không cộng dồn).
    // 'netlock' (mất kết nối quá ngưỡng) khoá ngay, không cộng vào số vi phạm; mở bằng PIN như thường.
    $v = 0; $u = 0; $limit = $cfg['max']; $net = false; $netN = 0;
    foreach ($ev as $e) {
        if ($e['counted']) $v++;
        elseif ($e['type'] === 'netlock') { if (!$net) $netN++; $net = true; }
        elseif ($e['type'] === 'unlock') { $u++; $limit = $v + 1; $net = false; }
        elseif ($e['type'] === 'reset') { $v = 0; $u = 0; $limit = $cfg['max']; $net = false; $netN = 0; }   // GV xoá bài: làm lại từ đầu
    }
    $out = ['violations' => $v, 'unlocks' => $u, 'limit' => $limit, 'max' => $cfg['max'], 'locked' => $v >= $limit || $net,
            'netLocked' => $net, 'netLocks' => $netN, 'netLockSec' => $cfg['netLockSec'] ?? 0];
    if (!empty($cfg['netLockSec'])) $out['lastSeen'] = khtd_giamsat_hb_get($worksheetId, $studentId)['at'] ?? null;
    return $out;
}

/** Nhịp kết nối cuối cùng của SV trên phiếu: ['at' => 'Y-m-d H:i:s', 'ago' => giây] hoặc []. */
function khtd_giamsat_hb_get(string $worksheetId, string $studentId): array
{
    $st = db()->prepare("SELECT `Time`, TIMESTAMPDIFF(SECOND, `Time`, NOW()) AS ago FROM audit_log WHERE TargetType = 'khtd_gs_hb' AND TargetID = :w AND Actor = :s LIMIT 1");
    $st->execute(['w' => $worksheetId, 's' => $studentId]);
    $r = $st->fetch();
    return $r ? ['at' => (string) $r['Time'], 'ago' => (int) $r['ago']] : [];
}

/**
 * Ghi nhịp kết nối (một dòng / SV / phiếu, cập nhật tại chỗ). Trả số giây kể từ nhịp trước (null nếu nhịp đầu).
 * Nhịp đầu tiên của một phiên làm bài ('start') thì không so khoảng cách (SV vừa mở phiếu).
 */
function khtd_giamsat_hb_touch(string $worksheetId, string $studentId, bool $fresh): ?int
{
    $prev = khtd_giamsat_hb_get($worksheetId, $studentId);
    if ($prev) {
        db()->prepare("UPDATE audit_log SET `Time` = NOW() WHERE TargetType = 'khtd_gs_hb' AND TargetID = :w AND Actor = :s")
            ->execute(['w' => $worksheetId, 's' => $studentId]);
    } else {
        log_audit($studentId, 'STUDENT', 'khtdGiamSatHb', 'khtd_gs_hb', $worksheetId, ['type' => 'hb']);
    }
    return ($prev && !$fresh) ? $prev['ago'] : null;
}

/** Số vi phạm của cả lớp: khoá "WorksheetID|StudentID" → số lần. */
function khtd_giamsat_class_counts(string $classId): array
{
    $in = "'" . implode("','", KHTD_GS_COUNTED) . "'";
    $stmt = db()->prepare(
        "SELECT a.TargetID, a.Actor, COUNT(*) AS n FROM audit_log a JOIN khtd_worksheets w ON w.WorksheetID = a.TargetID " .
        "WHERE a.TargetType = 'khtd_gs' AND w.ClassID = :c AND JSON_UNQUOTE(JSON_EXTRACT(a.`Data`, '$.type')) IN ($in) GROUP BY a.TargetID, a.Actor"
    );
    $stmt->execute(['c' => $classId]);
    $out = [];
    foreach ($stmt->fetchAll() as $r) $out[$r['TargetID'] . '|' . $r['Actor']] = (int) $r['n'];
    return $out;
}

/** Sự kiện giám sát cuối cùng của SV trên phiếu ('' nếu chưa có) — dùng nhận ra "giảng viên vừa xoá bài". */
function khtd_giamsat_last_type(string $worksheetId, string $studentId): string
{
    $st = db()->prepare("SELECT `Data` FROM audit_log WHERE TargetType = 'khtd_gs' AND TargetID = :w AND Actor = :s ORDER BY `Time` DESC, LogID DESC LIMIT 1");
    $st->execute(['w' => $worksheetId, 's' => $studentId]);
    $d = json_decode((string) ($st->fetchColumn() ?: ''), true) ?: [];
    return (string) ($d['type'] ?? '');
}

/** Lần làm mới nhất của SV trên phiếu (null nếu chưa có). */
function khtd_giamsat_latest(array $ws, string $studentId): ?array
{
    $sum = khtd_attempt_summary($ws, khtd_student_attempts($ws['WorksheetID'], $studentId), khtd_extra_attempts($ws['WorksheetID'], $studentId));
    return $sum['latest'] ?: null;
}

function khtd_giamsat_log(string $studentId, string $worksheetId, string $type, string $detail, ?array $latest): void
{
    $cnt = db()->prepare("SELECT COUNT(*) FROM audit_log WHERE TargetType = 'khtd_gs' AND TargetID = :w AND Actor = :s");
    $cnt->execute(['w' => $worksheetId, 's' => $studentId]);
    if ((int) $cnt->fetchColumn() >= KHTD_GS_MAX_EVENTS && !in_array($type, KHTD_GS_SERVER_INFO, true)) return;
    if ($type === 'hb') return;   // nhịp kết nối ghi riêng (khtd_giamsat_hb_touch), không vào nhật ký
    log_audit($studentId, 'STUDENT', 'khtdGiamSat', 'khtd_gs', $worksheetId,
        ['type' => $type, 'detail' => $detail, 'attemptNo' => $latest ? (int) $latest['AttemptNo'] : 1, 'ts' => microtime(true)]);
}

/**
 * Chặn ghi khi bài đang khoá (gọi ở lưu nháp / nộp / tải ảnh). Trả true nếu được phép; false thì đã api_fail.
 */
function khtd_giamsat_guard(array $ws, string $studentId): bool
{
    $cfg = khtd_giamsat_cfg($ws['schema']);
    if (!$cfg) return true;
    $st = khtd_giamsat_state($ws['WorksheetID'], $studentId, $cfg);
    if (!$st['locked']) return true;
    api_fail('Bài đang bị khoá do vi phạm giám sát ' . $st['violations'] . ' lần. Giơ tay gọi giảng viên nhập mã PIN để mở khoá.');
    return false;
}

/** POST khtdLogEvent {token, worksheetId, type, detail?} — SV báo một sự kiện giám sát. Trả trạng thái (có khoá không). */
function action_khtd_log_event(array $params): void
{
    $me = khtd_require_student((string) ($params['token'] ?? ''));
    $ws = khtd_worksheet((string) ($params['worksheetId'] ?? ''));
    khtd_assert_enrolled($me['studentId'], (string) $ws['ClassID']);
    $cfg = khtd_giamsat_cfg($ws['schema']);
    if (!$cfg) { api_fail('Phiếu này không bật giám sát.'); return; }
    if (!empty($me['review'])) { api_fail('Chế độ ôn tập ở nhà không làm phiếu có giám sát.'); return; }
    $type = trim((string) ($params['type'] ?? ''));
    if (!in_array($type, KHTD_GS_COUNTED, true) && !in_array($type, KHTD_GS_CLIENT_INFO, true)) { api_fail('Loại sự kiện không hợp lệ.'); return; }
    if (!khtd_may_guard($me, $ws, $params)) return;   // một MSSV — một máy (mục 39d)
    $detail = mb_substr(trim((string) ($params['detail'] ?? '')), 0, 160);
    $latest = khtd_giamsat_latest($ws, $me['studentId']);
    // Chỉ ghi khi đang làm (chưa có lần nào, hoặc lần mới nhất còn là nháp) — đã nộp thì bỏ qua lặng lẽ.
    if ($latest && $latest['Status'] !== 'DRAFT') {
        api_ok(khtd_giamsat_state($ws['WorksheetID'], $me['studentId'], $cfg) + ['ignored' => true, 'submitted' => true]);
        return;
    }
    // Giảng viên vừa xoá bài (sự kiện cuối là 'reset', chưa có bài mới) → trang SV tải lại để làm từ đầu.
    if (!$latest && $type !== 'start' && khtd_giamsat_last_type($ws['WorksheetID'], $me['studentId']) === 'reset') {
        api_ok(khtd_giamsat_state($ws['WorksheetID'], $me['studentId'], $cfg) + ['reload' => true]);
        return;
    }
    if (!empty($cfg['netLockSec'])) {
        // Mỗi sự kiện (kể cả nhịp 'hb') là một lần "còn kết nối". Khoảng lặng quá ngưỡng → khoá (chỉ khi chưa khoá vì mạng).
        $gap = khtd_giamsat_hb_touch($ws['WorksheetID'], $me['studentId'], $type === 'start' && !$latest);
        $st0 = khtd_giamsat_state($ws['WorksheetID'], $me['studentId'], $cfg);
        if ($gap !== null && $gap > $cfg['netLockSec'] && !$st0['netLocked']) {
            khtd_giamsat_log($me['studentId'], $ws['WorksheetID'], 'netlock', 'Mất kết nối ' . gmdate($gap >= 3600 ? 'G:i:s' : 'i:s', $gap) . ' (máy chủ đo) — quá ' . $cfg['netLockSec'] . ' giây', $latest);
        }
        if ($type === 'netlock' && $st0['netLocked']) $type = 'hb';   // đã khoá rồi thì không ghi trùng
    }
    if ($type === 'netlock' && empty($cfg['netLockSec'])) $type = 'offline';
    khtd_giamsat_log($me['studentId'], $ws['WorksheetID'], $type, $detail, $latest);
    api_ok(khtd_giamsat_state($ws['WorksheetID'], $me['studentId'], $cfg) + array_filter(['thi' => khtd_thi_clock($ws, $me['studentId'])]));
}

/** POST khtdGsUnlock {token, worksheetId, pin} — giảng viên nhập PIN trên máy SV để mở khoá (+1 lượt vi phạm). */
function action_khtd_gs_unlock(array $params): void
{
    $me = khtd_require_student((string) ($params['token'] ?? ''));
    $ws = khtd_worksheet((string) ($params['worksheetId'] ?? ''));
    khtd_assert_enrolled($me['studentId'], (string) $ws['ClassID']);
    $cfg = khtd_giamsat_cfg($ws['schema']);
    if (!$cfg) { api_fail('Phiếu này không bật giám sát.'); return; }
    if (!empty($me['review'])) { api_fail('Chế độ ôn tập ở nhà không làm phiếu có giám sát.'); return; }
    if (!khtd_may_guard($me, $ws, $params)) return;   // một MSSV — một máy (mục 39d)
    $st = khtd_giamsat_state($ws['WorksheetID'], $me['studentId'], $cfg);
    if (!$st['locked']) { api_ok($st); return; }
    $fails = db()->prepare("SELECT COUNT(*) FROM audit_log WHERE TargetType = 'khtd_gs' AND TargetID = :w AND Actor = :s AND `Time` > NOW() - INTERVAL 10 MINUTE AND JSON_UNQUOTE(JSON_EXTRACT(`Data`, '$.type')) = 'pin_fail'");
    $fails->execute(['w' => $ws['WorksheetID'], 's' => $me['studentId']]);
    if ((int) $fails->fetchColumn() >= KHTD_GS_PIN_TRIES) { api_fail('Nhập sai mã PIN quá ' . KHTD_GS_PIN_TRIES . ' lần — chờ 10 phút rồi thử lại.'); return; }
    $pin = preg_replace('/\D/', '', (string) ($params['pin'] ?? ''));
    $latest = khtd_giamsat_latest($ws, $me['studentId']);
    if (!hash_equals(khtd_giamsat_pin($ws['WorksheetID']), (string) $pin)) {
        khtd_giamsat_log($me['studentId'], $ws['WorksheetID'], 'pin_fail', 'Nhập sai mã PIN', $latest);
        api_fail('Mã PIN không đúng.');
        return;
    }
    khtd_giamsat_log($me['studentId'], $ws['WorksheetID'], 'unlock', 'Giảng viên mở khoá bằng PIN' . ($st['netLocked'] ? ' (khoá do mất kết nối)' : '') . ' sau ' . $st['violations'] . ' vi phạm', $latest);
    if (!empty($cfg['netLockSec'])) khtd_giamsat_hb_touch($ws['WorksheetID'], $me['studentId'], true);   // tính lại nhịp từ lúc mở khoá
    api_ok(khtd_giamsat_state($ws['WorksheetID'], $me['studentId'], $cfg));
}

/**
 * GET khtdGsBoard {token, worksheetId} — bảng giám sát trực tiếp cho giảng viên (thi thực hành Đ&KV phiếu 7):
 * mỗi SV của lớp một dòng: chưa vào / đang làm / đã nộp, số vi phạm, có đang khoá (vi phạm hay mất kết nối),
 * nhịp kết nối cuối cách đây bao nhiêu giây. Trang quản lý gọi lại mỗi 10 giây.
 */
function action_khtd_gs_board(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    $ws = khtd_worksheet((string) ($params['worksheetId'] ?? ''));
    assert_class_access($me, (string) $ws['ClassID']);
    $cfg = khtd_giamsat_cfg($ws['schema']);
    if (!$cfg) { api_fail('Phiếu này không bật giám sát.'); return; }
    $wid = $ws['WorksheetID'];

    $st = db()->prepare("SELECT s.StudentID, s.MSSV, s.FullName FROM enrollments e JOIN students s ON s.StudentID = e.StudentID WHERE e.ClassID = :c AND e.Status = 'ACTIVE' ORDER BY s.MSSV");
    $st->execute(['c' => $ws['ClassID']]);
    $students = $st->fetchAll();

    $ev = [];
    $q = db()->prepare("SELECT Actor, `Time`, `Data` FROM audit_log WHERE TargetType = 'khtd_gs' AND TargetID = :w");
    $q->execute(['w' => $wid]);
    foreach ($q->fetchAll() as $r) {
        $d = json_decode((string) $r['Data'], true) ?: [];
        $ev[$r['Actor']][] = ['at' => (string) $r['Time'], 'ts' => (float) ($d['ts'] ?? 0), 'type' => (string) ($d['type'] ?? ''), 'detail' => (string) ($d['detail'] ?? ''),
                              'counted' => in_array($d['type'] ?? '', KHTD_GS_COUNTED, true)];
    }
    $hb = [];
    $q = db()->prepare("SELECT Actor, TIMESTAMPDIFF(SECOND, `Time`, NOW()) AS ago FROM audit_log WHERE TargetType = 'khtd_gs_hb' AND TargetID = :w");
    $q->execute(['w' => $wid]);
    foreach ($q->fetchAll() as $r) $hb[$r['Actor']] = (int) $r['ago'];
    $mays = [];
    $q = db()->prepare("SELECT Actor, `Data` FROM audit_log WHERE TargetType = 'khtd_may' AND TargetID = :w");
    $q->execute(['w' => $wid]);
    foreach ($q->fetchAll() as $r) { $d = json_decode((string) $r['Data'], true) ?: []; if (!empty($d['d'])) $mays[$r['Actor']] = (string) ($d['ua'] ?? ''); }
    $sub = [];
    $q = db()->prepare('SELECT SubmissionID, StudentID, Status, AttemptNo, UpdatedAt, AiScore, FinalScore, EmailSentAt FROM khtd_submissions WHERE WorksheetID = :w ORDER BY AttemptNo');
    $q->execute(['w' => $wid]);
    foreach ($q->fetchAll() as $r) $sub[$r['StudentID']] = $r;   // lần mới nhất ghi đè

    $cfgNoHb = ['netLockSec' => 0] + $cfg;
    $thiCfg = khtd_thi_cfg($ws['schema']); $thiState = $thiCfg ? khtd_thi_state($wid) : null;   // giờ thi (mục 39c)
    $rows = []; $sum = ['total' => count($students), 'doing' => 0, 'submitted' => 0, 'locked' => 0, 'netWarn' => 0, 'notIn' => 0];
    foreach ($students as $s) {
        $sid = $s['StudentID'];
        $e = $ev[$sid] ?? [];
        usort($e, static fn ($a, $b) => [$a['at'], $a['ts']] <=> [$b['at'], $b['ts']]);
        $state = khtd_giamsat_state($wid, $sid, $cfgNoHb, $e);
        $status = !isset($sub[$sid]) ? 'NOT_IN' : ($sub[$sid]['Status'] === 'DRAFT' ? 'DOING' : 'SUBMITTED');
        $ago = $hb[$sid] ?? null;
        $last = $e ? end($e) : null;
        $lastViol = null;
        foreach (array_reverse($e) as $x) if ($x['counted'] || $x['type'] === 'netlock') { $lastViol = $x['detail'] . ' (' . substr($x['at'], 11, 8) . ')'; break; }
        $may = $mays[$sid] ?? null;
        $mayKhac = null;
        foreach (array_reverse($e) as $x) { if ($x['type'] === 'may_doi') break; if ($x['type'] === 'may_khac') { $mayKhac = substr($x['at'], 11, 8); break; } }
        $rows[] = ['mssv' => $s['MSSV'], 'name' => $s['FullName'], 'status' => $status, 'may' => $may, 'mayKhac' => $mayKhac,
                   'subId' => isset($sub[$sid]) ? (string) $sub[$sid]['SubmissionID'] : null,
                   'lan' => isset($sub[$sid]) ? (int) $sub[$sid]['AttemptNo'] : 0,
                   'cham' => isset($sub[$sid]) ? ($sub[$sid]['Status'] === 'SUBMITTED' ? 'chua' : ($sub[$sid]['Status'] === 'AI_GRADED' ? 'tam' : ($sub[$sid]['Status'] === 'FINAL' ? 'chot' : ''))) : '',
                   'diem' => isset($sub[$sid]) ? ($sub[$sid]['FinalScore'] ?? $sub[$sid]['AiScore']) : null,
                   'email' => isset($sub[$sid]) && !empty($sub[$sid]['EmailSentAt']), 'luuLuc' => isset($sub[$sid]) ? substr((string) $sub[$sid]['UpdatedAt'], 11, 8) : null,
                   'violations' => $state['violations'], 'limit' => $state['limit'], 'locked' => $state['locked'] && $status === 'DOING',
                   'netLocked' => $state['netLocked'] && $status === 'DOING', 'unlocks' => $state['unlocks'],
                   'ago' => $ago, 'lastViolation' => $lastViol, 'lastEvent' => $last ? $last['detail'] : null]
                + ($thiCfg ? ['thi' => array_intersect_key((array) khtd_thi_clock($ws, $sid, $thiState ?: [], $thiCfg), ['phase' => 1, 'conLai' => 1, 'them' => 1, 'endAt' => 1])] : []);
        if ($status === 'NOT_IN') $sum['notIn']++;
        elseif ($status === 'SUBMITTED') $sum['submitted']++;
        else {
            $sum['doing']++;
            if ($state['locked']) $sum['locked']++;
            elseif ($cfg['netLockSec'] && $ago !== null && $ago > 45) $sum['netWarn']++;
        }
    }
    api_ok(['worksheetId' => $wid, 'title' => $ws['Title'], 'pin' => khtd_giamsat_pin($wid), 'max' => $cfg['max'],
            'netLockSec' => $cfg['netLockSec'], 'summary' => $sum, 'rows' => $rows, 'now' => date('H:i:s'),
            'thi' => $thiCfg ? khtd_thi_clock($ws, '', $thiState ?: [], $thiCfg) : null]);
}
