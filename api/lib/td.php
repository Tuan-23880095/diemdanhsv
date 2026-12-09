<?php
/**
 * api/lib/td.php — Bộ phiếu online "Thực tập Trắc địa" chạy trên module phiếu học tập khtd
 * (cùng cách với bộ CHĐ api/lib/chd.php): không thêm bảng, không thêm action, không migration.
 * Dữ liệu lưu trong MySQL Hostinger: khtd_worksheets, khtd_submissions, khtd_photos.
 *
 *  - Nội dung phiếu ở api/lib/td_phieu.json, sinh bằng tools/td/build_td_phieu.py (thư mục api/lib bị .htaccess
 *    chặn web nên đáp án không lộ). Số 1–9 = 9 buổi thực tập, buổi 9 là thi thực hành tổng hợp.
 *  - khtdSeedWorksheets {token, classId, bo: 'td'} tạo các phiếu này cho lớp (bỏ qua số đã có).
 *  - Công cụ tính (độ-phút-giây, 2C, MO, lượng cự, bình sai tuyến): td/js/tracdia-calc.js, trang td/tinh-toan.html.
 */

/** Bộ phiếu Trắc địa: [No => định nghĩa] như khtd_default_worksheets(). */
function td_default_worksheets(): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $raw = @file_get_contents(__DIR__ . '/td_phieu.json');
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) throw new RuntimeException('Thiếu hoặc hỏng tệp td_phieu.json.');
    $out = [];
    foreach ($data as $no => $def) {
        if (!is_array($def) || !isset($def['title'], $def['sections'], $def['rubric'])) continue;
        $out[(int) $no] = $def;
    }
    ksort($out);
    return $cache = $out;
}
