<?php
declare(strict_types=1);
/**
 * khtd/xuat-pdf.php — tải "phiếu đánh giá điểm" PDF (docs/04-API-PHP.md mục 31). CHỈ giảng viên/admin
 * có quyền với lớp. Token qua header X-Token (trang quanly.html tải bằng fetch) hoặc tham số token.
 *
 *   ?submissionId=SUB_…            một bài (đúng bản gửi kèm email cho sinh viên)
 *   ?worksheetId=WSH_…             cả lớp cho một phiếu (buổi): trang tổng hợp + phiếu của từng SV (lần được tính điểm)
 *   ?worksheetId=WSH_…&dang=zip    ZIP: mỗi SV một tệp PDF (MSSV_HoTen.pdf) + DanhSach.csv — lưu minh chứng "Bài thi"
 *   ?worksheetId=WSH_…&dang=csv    CSV (UTF-8, mở bằng Excel): mỗi SV một dòng, mỗi ô bài làm một cột (lần được tính điểm)
 */
$root = dirname(__DIR__);
foreach (['response', 'config', 'db', 'audit', 'roles', 'mailer', 'ratelimit', 'khtd', 'khtd_stats', 'khtd_pdf'] as $lib) {
    require $root . '/api/lib/' . $lib . '.php';
}
date_default_timezone_set('Asia/Ho_Chi_Minh');

function khtd_xp_fail(int $code, string $msg): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $msg;
    exit;
}

/** ZIP: mỗi SV đã nộp một PDF (đúng bản gửi kèm email) + DanhSach.csv (cả lớp, có SV chưa nộp). */
function khtd_xp_zip(array $cls, array $stats): array
{
    if (!class_exists('ZipArchive')) throw new RuntimeException('Máy chủ chưa bật ZipArchive — dùng "PDF gộp" thay thế.');
    $tmp = tempnam(sys_get_temp_dir(), 'kz');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Không tạo được tệp ZIP.');
    $base = preg_replace('/[^A-Za-z0-9.\-]/', '', khtd_ascii((string) $cls['ClassCode'], false) . '-Phieu' . $stats['no']);
    $csv = "\xEF\xBB\xBFSTT,MSSV,Họ tên,Trạng thái,Lần được tính,Điểm,Tệp PDF\r\n";
    $i = 0;
    foreach ($stats['roster'] as $r) {
        $i++;
        $file = '';
        if ($r['submissionId']) {
            $one = khtd_pdf_one((string) $r['submissionId']);
            $file = preg_replace('/[^A-Za-z0-9_.\-]/', '', $r['mssv'] . '_' . khtd_ascii((string) $r['name'])) . '.pdf';
            $zip->addFromString($base . '/' . $file, $one['data']);
            db_ensure_alive();
        }
        $cell = static fn ($v) => '"' . str_replace('"', '""', (string) $v) . '"';
        $csv .= implode(',', [$i, $cell($r['mssv']), $cell($r['name']), $cell($r['state']), $r['attemptNo'] ?? '', $r['score'] === null ? '' : str_replace('.', ',', (string) $r['score']), $cell($file)]) . "\r\n";
    }
    $zip->addFromString($base . '/DanhSach.csv', $csv);
    $zip->close();
    $data = (string) file_get_contents($tmp);
    @unlink($tmp);   // tệp tạm của chính lần tải này
    return [$base . '-BaiLam-' . date('Ymd') . '.zip', $data];
}

/** CSV bài làm cả lớp: cột = từng ô của các bảng (Bảng A KV 1 – Số hiệu…), câu hỏi; lần được tính điểm của mỗi SV. */
function khtd_xp_csv(array $cls, array $ws, array $stats): array
{
    $schema = $ws['schema'];
    $cols = [];
    foreach ($schema['sections'] ?? [] as $s) {
        if (($s['type'] ?? '') === 'table') {
            foreach ($s['rows'] ?? [] as $ri => $rn) foreach ($s['columns'] ?? [] as $ci => $cn) $cols[] = [$s['id'], $ri, $ci, $rn . ' – ' . $cn];
        } elseif (($s['type'] ?? '') === 'questions') {
            foreach ($s['items'] ?? [] as $q) $cols[] = [$q['id'], null, null, (string) ($q['text'] ?? $q['id'])];
        } elseif (($s['type'] ?? '') === 'text') {
            $cols[] = [$s['id'], null, null, (string) ($s['title'] ?? $s['id'])];
        }
    }
    $cell = static fn ($v) => '"' . str_replace('"', '""', preg_replace('/\s+/u', ' ', (string) $v)) . '"';
    $out = "\xEF\xBB\xBF" . implode(',', array_map($cell, array_merge(['STT', 'MSSV', 'Họ tên', 'Trạng thái', 'Lần', 'Nộp lúc', 'Điểm'], array_column($cols, 3)))) . "\r\n";
    $q = db()->prepare('SELECT AnswersJSON, SubmittedAt FROM khtd_submissions WHERE SubmissionID = :id');
    $i = 0;
    foreach ($stats['roster'] as $r) {
        $i++;
        $a = []; $at = '';
        if ($r['submissionId']) {
            $q->execute(['id' => $r['submissionId']]);
            $row = $q->fetch() ?: [];
            $a = json_decode((string) ($row['AnswersJSON'] ?? ''), true) ?: [];
            $at = (string) ($row['SubmittedAt'] ?? '');
        }
        $vals = [$i, $r['mssv'], $r['name'], $r['state'], $r['attemptNo'] ?? '', $at, $r['score'] === null ? '' : str_replace('.', ',', (string) $r['score'])];
        foreach ($cols as [$id, $ri, $ci]) $vals[] = $ri === null ? (is_string($a[$id] ?? null) ? $a[$id] : '') : (is_array($a[$id][$ri] ?? null) ? (string) ($a[$id][$ri][$ci] ?? '') : '');
        $out .= implode(',', array_map($cell, $vals)) . "\r\n";
    }
    $base = preg_replace('/[^A-Za-z0-9.\-]/', '', khtd_ascii((string) $cls['ClassCode'], false) . '-Phieu' . $stats['no']);
    return [$base . '-BaiLam-' . date('Ymd') . '.csv', $out];
}

$token = trim((string) ($_SERVER['HTTP_X_TOKEN'] ?? ($_GET['token'] ?? '')));
try {
    $me = require_role($token, ['LECTURER', 'ADMIN']);
} catch (Throwable $e) {
    khtd_xp_fail(403, 'Chỉ giảng viên mới tải được phiếu điểm. ' . $e->getMessage());
}
khtd_long_request();
@ini_set('memory_limit', '512M');

try {
    $subId = trim((string) ($_GET['submissionId'] ?? ''));
    $wsId = trim((string) ($_GET['worksheetId'] ?? ''));
    if ($subId !== '') {
        $q = db()->prepare('SELECT w.ClassID FROM khtd_submissions sub JOIN khtd_worksheets w ON w.WorksheetID = sub.WorksheetID WHERE sub.SubmissionID = :id');
        $q->execute(['id' => $subId]);
        $classId = (string) ($q->fetchColumn() ?: '');
        if ($classId === '') khtd_xp_fail(404, 'Không tìm thấy bài nộp.');
        assert_class_access($me, $classId);
        $out = khtd_pdf_one($subId);
        $name = $out['name']; $data = $out['data'];
    } elseif ($wsId !== '') {
        $ws = khtd_worksheet($wsId);
        assert_class_access($me, (string) $ws['ClassID']);
        $stats = array_values(array_filter(khtd_class_stats((string) $ws['ClassID']), static fn ($x) => $x['worksheetId'] === $wsId))[0] ?? null;
        if (!$stats) khtd_xp_fail(404, 'Không tìm thấy phiếu.');
        $dang = (string) ($_GET['dang'] ?? 'pdf');
        $cls = khtd_class_info((string) $ws['ClassID']);
        if ($dang === 'zip') {
            [$name, $data] = khtd_xp_zip($cls, $stats);
            $mime = 'application/zip';
        } elseif ($dang === 'csv') {
            [$name, $data] = khtd_xp_csv($cls, $ws, $stats);
            $mime = 'text/csv; charset=utf-8';
        } else {
            $out = khtd_pdf_worksheet_all($cls, $stats);
            $name = $out['name']; $data = $out['data'];
        }
        log_audit((string) ($me['userId'] ?? ($me['UserID'] ?? '')), 'LECTURER', 'khtdExportPdf', 'worksheet', $wsId, ['students' => count(array_filter($stats['roster'], static fn ($r) => $r['submissionId']))]);
    } else {
        khtd_xp_fail(400, 'Thiếu submissionId hoặc worksheetId.');
    }
} catch (Throwable $e) {
    error_log('khtd xuat-pdf: ' . get_class($e) . ': ' . $e->getMessage());
    khtd_xp_fail(500, $e instanceof RuntimeException ? $e->getMessage() : 'Lỗi tạo PDF. Vui lòng thử lại.');
}

header('Content-Type: ' . ($mime ?? 'application/pdf'));
header('Content-Disposition: attachment; filename="' . $name . '"');
header('Content-Length: ' . strlen($data));
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
echo $data;
