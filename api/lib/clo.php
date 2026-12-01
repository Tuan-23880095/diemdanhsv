<?php

/**
 * api/lib/clo.php — Nhập / xuất điểm theo môn, lớp (nhóm lớp), nhóm sinh viên, có tính CLO
 * (trang pages/diem-clo.html, migration 011, docs/04-API-PHP.md mục 44).
 *
 * Mô hình:
 *   - CLO thuộc MÔN (course_clos), dùng chung mọi lớp của môn; ngưỡng đạt ở clo_settings.
 *   - Cột điểm thuộc LỚP (grade_columns, như cũ) + CloMode:
 *       NONE   — không tính CLO;
 *       MAP    — cả cột góp vào các CLO theo tỉ lệ % (Share, tổng 100);
 *       DIRECT — cột chia phần theo CLO, Share = điểm tối đa của phần (tổng 10); GV chấm từng
 *                phần (grade_clo_scores), điểm cột = tổng các phần đã chấm.
 *   - Điểm CLO của SV = trung bình có trọng số (thang 10) của mọi phần đóng góp đã chấm,
 *     trọng số = trọng số cột × tỉ lệ phần. SV đạt CLO khi ≥ PassPct% × 10.
 *     Lớp/môn đạt CLO khi tỉ lệ SV đạt ≥ TargetPct.
 *   - Nhóm SV (student_groups): chỉ để tổ chức và nhập điểm nhóm nhanh; điểm vẫn lưu theo từng SV.
 *
 * Quyền: LECTURER chỉ lớp mình đứng tên (D.9, assert_class_access); CLO của môn sửa được khi
 * đứng tên ít nhất một lớp của môn đó; ADMIN mọi thứ. Mọi thao tác ghi đều log_audit.
 */

declare(strict_types=1);

const CLO_MODES = ['NONE', 'MAP', 'DIRECT'];

/** Quy đổi điểm học phần — Quy chế đào tạo Trường ĐH KHTN 2021 (QĐ 1175/QĐ-KHTN), Điều 11 khoản 1. */
const CLO_LETTER_SCALE = [
    [9.0, 'A+', 4.0], [8.0, 'A', 3.5], [7.0, 'B+', 3.0], [6.0, 'B', 2.5],
    [5.0, 'C', 2.0], [4.0, 'D+', 1.5], [3.0, 'D', 1.0], [0.0, 'F', 0.0],
];

function clo_letter(?float $score): array
{
    if ($score === null) {
        return ['letter' => '', 'gpa4' => null];
    }
    foreach (CLO_LETTER_SCALE as [$min, $letter, $g]) {
        if ($score + 1e-9 >= $min) {
            return ['letter' => $letter, 'gpa4' => $g];
        }
    }
    return ['letter' => 'F', 'gpa4' => 0.0];
}

/**
 * CSDL đã chạy migration 011 chưa — nếu chưa, báo rõ cách sửa thay vì "Lỗi máy chủ"
 * (lỗi PDO "Unknown column CloMode" bị index.php giấu đi vì lý do bảo mật).
 */
function clo_require_schema(): void
{
    static $ok = false;
    if ($ok) return;
    $col = (int) db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'grade_columns' AND COLUMN_NAME = 'CloMode'")->fetchColumn();
    $tab = (int) db()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('course_clos','clo_settings','grade_column_clos','grade_clo_scores','student_groups','student_group_members')")->fetchColumn();
    if ($col < 1 || $tab < 6) {
        throw new RuntimeException('CSDL chưa được cập nhật cho trang Điểm & CLO (thiếu ' . ($col < 1 ? 'cột grade_columns.CloMode' : '') .
            ($col < 1 && $tab < 6 ? ' và ' : '') . ($tab < 6 ? (6 - $tab) . ' bảng CLO/nhóm' : '') .
            '). Vào hPanel → phpMyAdmin → chọn CSDL → tab SQL → dán toàn bộ file db/phpmyadmin/011-clo-groups.sql → Go, rồi tải lại trang.');
    }
    $ok = true;
}

/* ------------------------------------------------------------------ */
/*  Quyền & nạp dữ liệu                                                 */
/* ------------------------------------------------------------------ */

/** Môn + kiểm quyền: ADMIN, hoặc GV đứng tên ít nhất một lớp của môn. */
function clo_course_access(array $me, string $courseId): array
{
    if ($courseId === '') {
        throw new RuntimeException('Thiếu mã môn (courseId).');
    }
    $stmt = db()->prepare('SELECT * FROM courses WHERE CourseID = :id LIMIT 1');
    $stmt->execute(['id' => $courseId]);
    $course = $stmt->fetch();
    if (!$course) {
        throw new RuntimeException(not_found_message($me, 'môn', $courseId));
    }
    if ($me['role'] !== 'ADMIN' && !clo_course_classes($me, $courseId)) {
        throw new RuntimeException(CLASS_ACCESS_DENIED_MESSAGE);
    }
    return $course;
}

/** Các lớp của môn mà người gọi được xem. */
function clo_course_classes(array $me, string $courseId): array
{
    $stmt = db()->prepare('SELECT * FROM classes WHERE CourseID = :co ORDER BY ClassCode ASC');
    $stmt->execute(['co' => $courseId]);
    $rows = $stmt->fetchAll();
    if ($me['role'] !== 'ADMIN') {
        $rows = array_values(array_filter($rows, static fn (array $c): bool =>
            class_has_lecturer((string) $c['LecturerID'], $me['userId'])));
    }
    return $rows;
}

function clo_list(string $courseId, bool $activeOnly = true): array
{
    $stmt = db()->prepare('SELECT CloID, Code, Description, PloCode, SortOrder, Status FROM course_clos WHERE CourseID = :co' .
        ($activeOnly ? " AND Status = 'ACTIVE'" : '') . ' ORDER BY SortOrder ASC, Code ASC');
    $stmt->execute(['co' => $courseId]);
    return array_map(static fn (array $c): array => [
        'cloId' => (string) $c['CloID'], 'code' => (string) $c['Code'], 'description' => (string) $c['Description'],
        'ploCode' => (string) ($c['PloCode'] ?? ''), 'sortOrder' => (int) $c['SortOrder'], 'status' => (string) $c['Status'],
    ], $stmt->fetchAll());
}

function clo_settings(string $courseId): array
{
    $stmt = db()->prepare('SELECT PassPct, TargetPct FROM clo_settings WHERE CourseID = :co');
    $stmt->execute(['co' => $courseId]);
    $r = $stmt->fetch();
    return ['passPct' => $r ? (float) $r['PassPct'] : 50.0, 'targetPct' => $r ? (float) $r['TargetPct'] : 70.0];
}

/** Cột điểm ACTIVE của lớp kèm chế độ CLO và các phần. */
function clo_columns(string $classId): array
{
    $stmt = db()->prepare("SELECT GradeColumnID, Name, Weight, SortOrder, CloMode FROM grade_columns WHERE ClassID = :cid AND Status = 'ACTIVE' ORDER BY SortOrder ASC, Name ASC");
    $stmt->execute(['cid' => $classId]);
    $cols = $stmt->fetchAll();
    if (!$cols) {
        return [];
    }
    $ids = array_map(static fn ($c) => (string) $c['GradeColumnID'], $cols);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = db()->prepare("SELECT x.GradeColumnID, x.CloID, x.Share FROM grade_column_clos x LEFT JOIN course_clos c ON c.CloID = x.CloID WHERE x.GradeColumnID IN ($in) ORDER BY c.SortOrder, c.Code");
    $st->execute($ids);
    $shares = [];
    foreach ($st->fetchAll() as $s) {
        $shares[(string) $s['GradeColumnID']][] = ['cloId' => (string) $s['CloID'], 'share' => (float) $s['Share']];
    }
    return array_map(static fn (array $c): array => [
        'columnId' => (string) $c['GradeColumnID'], 'name' => (string) $c['Name'], 'weight' => (float) $c['Weight'],
        'sortOrder' => (int) $c['SortOrder'], 'cloMode' => (string) $c['CloMode'], 'shares' => $shares[(string) $c['GradeColumnID']] ?? [],
    ], $cols);
}

/** SV đang học lớp (ACTIVE) kèm nhóm. */
function clo_roster(string $classId): array
{
    $stmt = db()->prepare(
        "SELECT s.StudentID, s.MSSV, s.FullName, g.GroupID, g.Name AS GroupName FROM enrollments en " .
        "JOIN students s ON s.StudentID = en.StudentID " .
        "LEFT JOIN student_group_members m ON m.ClassID = en.ClassID AND m.StudentID = s.StudentID " .
        "LEFT JOIN student_groups g ON g.GroupID = m.GroupID " .
        "WHERE en.ClassID = :cid AND en.Status = 'ACTIVE' ORDER BY s.MSSV ASC"
    );
    $stmt->execute(['cid' => $classId]);
    return array_map(static fn (array $r): array => [
        'studentId' => (string) $r['StudentID'], 'mssv' => (string) $r['MSSV'], 'fullName' => (string) $r['FullName'],
        'groupId' => (string) ($r['GroupID'] ?? ''), 'group' => (string) ($r['GroupName'] ?? ''),
    ], $stmt->fetchAll());
}

function clo_groups(string $classId): array
{
    $stmt = db()->prepare('SELECT g.GroupID, g.Name, COUNT(m.StudentID) AS N FROM student_groups g LEFT JOIN student_group_members m ON m.GroupID = g.GroupID WHERE g.ClassID = :cid GROUP BY g.GroupID, g.Name, g.SortOrder ORDER BY g.SortOrder, g.Name');
    $stmt->execute(['cid' => $classId]);
    return array_map(static fn ($g) => ['groupId' => (string) $g['GroupID'], 'name' => (string) $g['Name'], 'members' => (int) $g['N']], $stmt->fetchAll());
}

function clo_num($v, float $min, float $max, string $what): ?float
{
    if ($v === null || $v === '') {
        return null;
    }
    $s = str_replace(',', '.', trim((string) $v));
    if (!is_numeric($s)) {
        throw new RuntimeException($what . ': "' . $v . '" không phải số.');
    }
    $f = round((float) $s, 2);
    if ($f < $min - 1e-9 || $f > $max + 1e-9) {
        throw new RuntimeException($what . ': ' . $f . ' ngoài khoảng ' . $min . '–' . $max . '.');
    }
    return $f;
}

/* ------------------------------------------------------------------ */
/*  Đọc                                                                 */
/* ------------------------------------------------------------------ */

/** cloCourseSetup — GET {courseId}. CLO (cả ngưng), ngưỡng, các lớp được xem. */
function action_clo_course_setup(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    clo_require_schema();
    $courseId = trim((string) ($params['courseId'] ?? ''));
    $course = clo_course_access($me, $courseId);
    api_ok([
        'course'   => ['courseId' => $courseId, 'code' => $course['CourseCode'], 'name' => $course['CourseName'], 'credits' => $course['Credits']],
        'clos'     => clo_list($courseId, false),
        'settings' => clo_settings($courseId),
        'classes'  => array_map(static fn ($c) => ['classId' => $c['ClassID'], 'classCode' => $c['ClassCode'], 'semester' => $c['Semester'],
            'academicYear' => $c['AcademicYear'], 'status' => $c['Status']], clo_course_classes($me, $courseId)),
    ]);
}

/** cloClassSetup — GET {classId}. Cột điểm + CLO + nhóm + danh sách SV. */
function action_clo_class_setup(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    clo_require_schema();
    $classId = trim((string) ($params['classId'] ?? ''));
    $cls = admin_load_class($me, $classId);
    api_ok([
        'classId'  => $classId,
        'classCode' => $cls['ClassCode'],
        'courseId' => $cls['CourseID'],
        'clos'     => clo_list((string) $cls['CourseID']),
        'settings' => clo_settings((string) $cls['CourseID']),
        'columns'  => clo_columns($classId),
        'groups'   => clo_groups($classId),
        'roster'   => clo_roster($classId),
    ]);
}

/** cloScores — GET {classId, columnId}. Lưới nhập điểm một cột (kèm phần CLO nếu DIRECT). */
function action_clo_scores(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    clo_require_schema();
    $classId = trim((string) ($params['classId'] ?? ''));
    admin_load_class($me, $classId);
    $col = clo_find_column($classId, trim((string) ($params['columnId'] ?? '')));

    $st = db()->prepare('SELECT StudentID, Score FROM grades WHERE GradeColumnID = :c');
    $st->execute(['c' => $col['columnId']]);
    $scores = [];
    foreach ($st->fetchAll() as $g) {
        $scores[(string) $g['StudentID']] = $g['Score'] === null ? null : (float) $g['Score'];
    }
    $parts = [];
    if ($col['cloMode'] === 'DIRECT') {
        $st = db()->prepare('SELECT StudentID, CloID, Score FROM grade_clo_scores WHERE GradeColumnID = :c');
        $st->execute(['c' => $col['columnId']]);
        foreach ($st->fetchAll() as $p) {
            $parts[(string) $p['StudentID']][(string) $p['CloID']] = $p['Score'] === null ? null : (float) $p['Score'];
        }
    }
    $rows = [];
    foreach (clo_roster($classId) as $r) {
        $rows[] = $r + ['score' => $scores[$r['studentId']] ?? null, 'parts' => (object) ($parts[$r['studentId']] ?? [])];
    }
    api_ok(['column' => $col, 'rows' => $rows]);
}

function clo_find_column(string $classId, string $columnId): array
{
    foreach (clo_columns($classId) as $c) {
        if ($c['columnId'] === $columnId) {
            return $c;
        }
    }
    throw new RuntimeException('Không tìm thấy cột điểm này trong lớp.');
}

/**
 * Bảng điểm + CLO của MỘT lớp (dùng cho cloReport và xuất file).
 * @return array{classId:string, classCode:string, columns:array, rows:array, cloStats:array}
 */
function clo_class_report(array $cls, array $clos, array $settings): array
{
    $classId = (string) $cls['ClassID'];
    $cols = clo_columns($classId);
    $roster = clo_roster($classId);
    $stats = attendance_stats($classId);

    $st = db()->prepare('SELECT StudentID, GradeColumnID, Score FROM grades WHERE ClassID = :cid');
    $st->execute(['cid' => $classId]);
    $scores = [];
    foreach ($st->fetchAll() as $g) {
        $scores[(string) $g['StudentID']][(string) $g['GradeColumnID']] = $g['Score'] === null ? null : (float) $g['Score'];
    }
    $st = db()->prepare('SELECT StudentID, GradeColumnID, CloID, Score FROM grade_clo_scores WHERE ClassID = :cid');
    $st->execute(['cid' => $classId]);
    $parts = [];
    foreach ($st->fetchAll() as $p) {
        $parts[(string) $p['StudentID']][(string) $p['GradeColumnID']][(string) $p['CloID']] = $p['Score'] === null ? null : (float) $p['Score'];
    }

    $cloIds = array_column($clos, 'cloId');
    $passScore = $settings['passPct'] / 10.0;
    $agg = array_fill_keys($cloIds, ['assessed' => 0, 'passed' => 0, 'sum' => 0.0]);

    // Trọng số mỗi CLO trong cấu trúc điểm của lớp (để GV thấy CLO nào chưa được đánh giá)
    $coverage = array_fill_keys($cloIds, 0.0);
    foreach ($cols as $c) {
        foreach ($c['shares'] as $sh) {
            if (!isset($coverage[$sh['cloId']])) continue;
            if ($c['cloMode'] === 'MAP') $coverage[$sh['cloId']] += $c['weight'] * $sh['share'] / 100;
            if ($c['cloMode'] === 'DIRECT') $coverage[$sh['cloId']] += $c['weight'] * $sh['share'] / 10;
        }
    }

    $rows = [];
    foreach ($roster as $r) {
        $sid = $r['studentId'];
        $line = [];
        $num = array_fill_keys($cloIds, 0.0);
        $den = array_fill_keys($cloIds, 0.0);
        foreach ($cols as $c) {
            $s = $scores[$sid][$c['columnId']] ?? null;
            $line[] = ['weight' => $c['weight'], 'score' => $s];
            foreach ($c['shares'] as $sh) {
                $cid = $sh['cloId'];
                if (!isset($num[$cid]) || $sh['share'] <= 0) continue;
                if ($c['cloMode'] === 'MAP' && $s !== null) {
                    $w = $c['weight'] * $sh['share'] / 100;
                    $num[$cid] += $w * $s;
                    $den[$cid] += $w;
                } elseif ($c['cloMode'] === 'DIRECT') {
                    $p = $parts[$sid][$c['columnId']][$cid] ?? null;
                    if ($p !== null) {
                        $w = $c['weight'] * $sh['share'] / 10;
                        $num[$cid] += $w * ($p / $sh['share'] * 10);
                        $den[$cid] += $w;
                    }
                }
            }
        }
        $tot = grading_total($line);
        $rounded = $tot['total'] === null ? null : round($tot['total'], 1);
        $cloScores = [];
        foreach ($cloIds as $cid) {
            $v = $den[$cid] > 0 ? round($num[$cid] / $den[$cid], 2) : null;
            $cloScores[$cid] = $v;
            if ($v !== null) {
                $agg[$cid]['assessed']++;
                $agg[$cid]['sum'] += $v;
                if ($v + 1e-9 >= $passScore) $agg[$cid]['passed']++;
            }
        }
        $att = $stats['rows'][$sid] ?? null;
        $rows[] = [
            'mssv' => $r['mssv'], 'fullName' => $r['fullName'], 'group' => $r['group'], 'classCode' => (string) $cls['ClassCode'],
            'scores' => array_map(static fn ($l) => $l['score'], $line),
            'total' => $tot['total'], 'rounded' => $rounded, 'weightDone' => $tot['weightDone'],
            'banned' => $att ? (bool) $att['banned'] : false,
        ] + clo_letter($rounded) + ['clo' => (object) $cloScores];
    }

    $cloStats = [];
    foreach ($clos as $c) {
        $a = $agg[$c['cloId']];
        $pct = $a['assessed'] ? round($a['passed'] * 100 / $a['assessed'], 1) : null;
        $cloStats[] = [
            'cloId' => $c['cloId'], 'code' => $c['code'], 'coverage' => round($coverage[$c['cloId']], 2),
            'assessed' => $a['assessed'], 'passed' => $a['passed'], 'passRate' => $pct,
            'average' => $a['assessed'] ? round($a['sum'] / $a['assessed'], 2) : null,
            'met' => $pct === null ? null : $pct + 1e-9 >= $settings['targetPct'],
        ];
    }

    return [
        'classId' => $classId, 'classCode' => (string) $cls['ClassCode'],
        'semester' => (string) ($cls['Semester'] ?? ''), 'academicYear' => (string) ($cls['AcademicYear'] ?? ''),
        'columns' => array_map(static fn ($c) => ['columnId' => $c['columnId'], 'name' => $c['name'], 'weight' => $c['weight'], 'cloMode' => $c['cloMode'], 'shares' => $c['shares']], $cols),
        'rows' => $rows, 'cloStats' => $cloStats,
    ];
}

/** Gộp thống kê CLO của nhiều lớp (cấp môn). */
function clo_merge_stats(array $reports, array $clos, array $settings): array
{
    $out = [];
    foreach ($clos as $i => $c) {
        $assessed = 0; $passed = 0; $sum = 0.0; $cov = [];
        foreach ($reports as $r) {
            $s = $r['cloStats'][$i];
            $assessed += $s['assessed']; $passed += $s['passed'];
            $sum += ($s['average'] ?? 0) * $s['assessed'];
            $cov[] = $s['coverage'];
        }
        $pct = $assessed ? round($passed * 100 / $assessed, 1) : null;
        $out[] = ['cloId' => $c['cloId'], 'code' => $c['code'], 'coverage' => $cov ? min($cov) : 0,
            'assessed' => $assessed, 'passed' => $passed, 'passRate' => $pct,
            'average' => $assessed ? round($sum / $assessed, 2) : null,
            'met' => $pct === null ? null : $pct + 1e-9 >= $settings['targetPct']];
    }
    return $out;
}

/** cloReport — GET {classId} hoặc {courseId[, classId rỗng]}. Bảng điểm + CLO. Chỉ đọc. */
function action_clo_report(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    clo_require_schema();
    $classId = trim((string) ($params['classId'] ?? ''));
    $courseId = trim((string) ($params['courseId'] ?? ''));
    if ($classId !== '') {
        $classes = [admin_load_class($me, $classId)];
        $courseId = (string) $classes[0]['CourseID'];
    } elseif ($courseId !== '') {
        clo_course_access($me, $courseId);
        $classes = clo_course_classes($me, $courseId);
    } else {
        throw new RuntimeException('Hãy chọn môn học hoặc lớp.');
    }
    $st = db()->prepare('SELECT CourseCode, CourseName, Credits FROM courses WHERE CourseID = :id');
    $st->execute(['id' => $courseId]);
    $course = $st->fetch() ?: ['CourseCode' => '', 'CourseName' => '', 'Credits' => null];
    $clos = clo_list($courseId);
    $settings = clo_settings($courseId);
    $reports = array_map(static fn ($c) => clo_class_report($c, $clos, $settings), $classes);

    $lecturers = [];
    $users = [];
    foreach (db()->query('SELECT UserID, FullName FROM users')->fetchAll() as $u) $users[(string) $u['UserID']] = (string) $u['FullName'];
    foreach ($classes as $c) {
        foreach (preg_split('/[,;.\s]+/', trim((string) $c['LecturerID'])) ?: [] as $id) {
            if ($id !== '' && isset($users[$id])) $lecturers[$users[$id]] = true;
        }
    }

    api_ok([
        'course'    => ['courseId' => $courseId, 'code' => $course['CourseCode'], 'name' => $course['CourseName'], 'credits' => $course['Credits']],
        'lecturers' => array_keys($lecturers),
        'clos'      => $clos,
        'settings'  => $settings,
        'letterScale' => array_map(static fn ($l) => ['min' => $l[0], 'letter' => $l[1], 'gpa4' => $l[2]], CLO_LETTER_SCALE),
        'classes'   => $reports,
        'cloStats'  => count($reports) > 1 ? clo_merge_stats($reports, $clos, $settings) : ($reports[0]['cloStats'] ?? []),
        'generatedAt' => db_stamp_to_iso(db_now()),
    ]);
}

/* ------------------------------------------------------------------ */
/*  Ghi                                                                 */
/* ------------------------------------------------------------------ */

/** cloSaveClo — POST {courseId, cloId?, code, description, ploCode, sortOrder, status}. */
function action_clo_save_clo(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    clo_require_schema();
    $courseId = trim((string) ($params['courseId'] ?? ''));
    clo_course_access($me, $courseId);
    $cloId = trim((string) ($params['cloId'] ?? ''));
    $code = strtoupper(preg_replace('/\s+/', '', (string) ($params['code'] ?? '')));
    if (!preg_match('/^[A-Z0-9._-]{1,20}$/', $code)) {
        throw new RuntimeException('Mã CLO chỉ gồm chữ, số, dấu chấm/gạch, tối đa 20 ký tự (vd CLO1).');
    }
    $desc = mb_substr(trim((string) ($params['description'] ?? '')), 0, 500);
    $plo = mb_substr(trim((string) ($params['ploCode'] ?? '')), 0, 60);
    $order = (int) ($params['sortOrder'] ?? 0);
    $status = ($params['status'] ?? 'ACTIVE') === 'INACTIVE' ? 'INACTIVE' : 'ACTIVE';

    $dup = db()->prepare('SELECT CloID FROM course_clos WHERE CourseID = :co AND Code = :code AND CloID <> :id');
    $dup->execute(['co' => $courseId, 'code' => $code, 'id' => $cloId]);
    if ($dup->fetch()) {
        throw new RuntimeException('Môn đã có ' . $code . '.');
    }
    if ($cloId === '') {
        $cloId = new_id('CLO');
        if ($order === 0) {
            $m = db()->prepare('SELECT COALESCE(MAX(SortOrder),0) FROM course_clos WHERE CourseID = :co');
            $m->execute(['co' => $courseId]);
            $order = (int) $m->fetchColumn() + 1;
        }
        db()->prepare('INSERT INTO course_clos (CloID, CourseID, Code, Description, PloCode, SortOrder, Status) VALUES (:id, :co, :code, :d, :p, :o, :s)')
            ->execute(['id' => $cloId, 'co' => $courseId, 'code' => $code, 'd' => $desc, 'p' => $plo, 'o' => $order, 's' => $status]);
    } else {
        $u = db()->prepare('UPDATE course_clos SET Code = :code, Description = :d, PloCode = :p, SortOrder = :o, Status = :s WHERE CloID = :id AND CourseID = :co');
        $u->execute(['id' => $cloId, 'co' => $courseId, 'code' => $code, 'd' => $desc, 'p' => $plo, 'o' => $order, 's' => $status]);
    }
    log_audit($me['userId'], $me['role'], 'CLO_SAVE', 'COURSE', $courseId, ['cloId' => $cloId, 'code' => $code, 'status' => $status]);
    api_ok(['cloId' => $cloId, 'clos' => clo_list($courseId, false)]);
}

/** cloSaveSettings — POST {courseId, passPct, targetPct}. */
function action_clo_save_settings(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    clo_require_schema();
    $courseId = trim((string) ($params['courseId'] ?? ''));
    clo_course_access($me, $courseId);
    $pass = clo_num($params['passPct'] ?? 50, 0, 100, 'Ngưỡng đạt của SV (%)') ?? 50.0;
    $target = clo_num($params['targetPct'] ?? 70, 0, 100, 'Chỉ tiêu % SV đạt') ?? 70.0;
    db()->prepare('INSERT INTO clo_settings (CourseID, PassPct, TargetPct, UpdatedBy) VALUES (:co, :p, :t, :by) ON DUPLICATE KEY UPDATE PassPct = VALUES(PassPct), TargetPct = VALUES(TargetPct), UpdatedBy = VALUES(UpdatedBy)')
        ->execute(['co' => $courseId, 'p' => $pass, 't' => $target, 'by' => $me['userId']]);
    log_audit($me['userId'], $me['role'], 'CLO_SETTINGS', 'COURSE', $courseId, ['passPct' => $pass, 'targetPct' => $target]);
    api_ok(clo_settings($courseId));
}

/**
 * cloSaveColumn — POST {classId, columnId?, name, weight, sortOrder?, cloMode, shares:[{cloId, share}], status?}.
 * MAP: tổng share = 100. DIRECT: tổng share = 10 (điểm tối đa từng phần). status INACTIVE = ẩn cột (không xoá điểm).
 */
function action_clo_save_column(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    clo_require_schema();
    $classId = trim((string) ($params['classId'] ?? ''));
    $cls = admin_load_class($me, $classId);
    $result = db_transaction(static fn (PDO $pdo): array => clo_write_column($pdo, $cls, $params, $me));
    log_audit($me['userId'], $me['role'], 'CLO_SAVE_COLUMN', 'CLASS', $classId, $result);
    api_ok(['columnId' => $result['columnId'], 'columns' => clo_columns($classId)]);
}

function clo_write_column(PDO $pdo, array $cls, array $p, array $me): array
{
    $classId = (string) $cls['ClassID'];
    $columnId = trim((string) ($p['columnId'] ?? ''));
    $name = mb_substr(trim((string) ($p['name'] ?? '')), 0, 100);
    if ($name === '') {
        throw new RuntimeException('Thiếu tên cột điểm.');
    }
    $weight = clo_num($p['weight'] ?? 0, 0, 100, 'Trọng số') ?? 0.0;
    $mode = strtoupper((string) ($p['cloMode'] ?? 'NONE'));
    if (!in_array($mode, CLO_MODES, true)) {
        throw new RuntimeException('Chế độ CLO không hợp lệ.');
    }
    $status = ($p['status'] ?? 'ACTIVE') === 'INACTIVE' ? 'INACTIVE' : 'ACTIVE';
    $valid = array_column(clo_list((string) $cls['CourseID']), 'code', 'cloId');
    $shares = [];
    foreach ((array) ($p['shares'] ?? []) as $sh) {
        $cid = (string) ($sh['cloId'] ?? '');
        $v = clo_num($sh['share'] ?? null, 0, 100, 'Tỉ lệ CLO');
        if ($v === null || $v <= 0) continue;
        if (!isset($valid[$cid])) {
            throw new RuntimeException('CLO không thuộc môn của lớp này.');
        }
        $shares[$cid] = $v;
    }
    if ($mode === 'NONE') {
        $shares = [];
    } else {
        $need = $mode === 'MAP' ? 100.0 : 10.0;
        if (!$shares) {
            throw new RuntimeException('Cột "' . $name . '" chưa gán CLO nào.');
        }
        if (abs(array_sum($shares) - $need) > 0.01) {
            throw new RuntimeException('Cột "' . $name . '": tổng ' . ($mode === 'MAP' ? 'tỉ lệ CLO phải là 100%' : 'điểm các phần CLO phải là 10') .
                ' (đang ' . round(array_sum($shares), 2) . ').');
        }
    }

    $dup = $pdo->prepare('SELECT GradeColumnID FROM grade_columns WHERE ClassID = :cid AND Name = :n AND GradeColumnID <> :id');
    $dup->execute(['cid' => $classId, 'n' => $name, 'id' => $columnId]);
    if ($dup->fetch()) {
        throw new RuntimeException('Lớp đã có cột "' . $name . '".');
    }
    if ($columnId === '') {
        $m = $pdo->prepare('SELECT COALESCE(MAX(SortOrder),0) FROM grade_columns WHERE ClassID = :cid');
        $m->execute(['cid' => $classId]);
        $columnId = new_id('GCL');
        $pdo->prepare('INSERT INTO grade_columns (GradeColumnID, ClassID, Name, Weight, SortOrder, CloMode, Status) VALUES (:id, :cid, :n, :w, :o, :m, :s)')
            ->execute(['id' => $columnId, 'cid' => $classId, 'n' => $name, 'w' => $weight, 'o' => (int) ($p['sortOrder'] ?? 0) ?: (int) $m->fetchColumn() + 1, 'm' => $mode, 's' => $status]);
    } else {
        $chk = $pdo->prepare('SELECT CloMode, SortOrder FROM grade_columns WHERE GradeColumnID = :id AND ClassID = :cid FOR UPDATE');
        $chk->execute(['id' => $columnId, 'cid' => $classId]);
        $old = $chk->fetch();
        if (!$old) {
            throw new RuntimeException('Không tìm thấy cột điểm này trong lớp.');
        }
        $pdo->prepare('UPDATE grade_columns SET Name = :n, Weight = :w, SortOrder = :o, CloMode = :m, Status = :s WHERE GradeColumnID = :id')
            ->execute(['id' => $columnId, 'n' => $name, 'w' => $weight, 'o' => isset($p['sortOrder']) && $p['sortOrder'] !== '' ? (int) $p['sortOrder'] : (int) $old['SortOrder'], 'm' => $mode, 's' => $status]);
    }
    $pdo->prepare('DELETE FROM grade_column_clos WHERE GradeColumnID = :id')->execute(['id' => $columnId]);
    $ins = $pdo->prepare('INSERT INTO grade_column_clos (GradeColumnID, CloID, Share) VALUES (:c, :clo, :s)');
    foreach ($shares as $cid => $v) {
        $ins->execute(['c' => $columnId, 'clo' => $cid, 's' => $v]);
    }
    // Phần CLO đã chấm mà không còn trong cấu trúc DIRECT → bỏ (điểm cột tính lại bên dưới)
    if ($mode === 'DIRECT') {
        $keep = array_keys($shares);
        $in = implode(',', array_fill(0, count($keep), '?'));
        $pdo->prepare("DELETE FROM grade_clo_scores WHERE GradeColumnID = ? AND CloID NOT IN ($in)")->execute(array_merge([$columnId], $keep));
        clo_recompute_direct($pdo, $classId, $columnId, $me['userId']);
    }
    return ['columnId' => $columnId, 'name' => $name, 'weight' => $weight, 'cloMode' => $mode, 'shares' => $shares, 'status' => $status];
}

/** Điểm cột DIRECT = tổng các phần đã chấm (null nếu chưa chấm phần nào). */
function clo_recompute_direct(PDO $pdo, string $classId, string $columnId, string $by, ?array $studentIds = null): void
{
    $st = $pdo->prepare('SELECT StudentID, COUNT(Score) AS n, SUM(Score) AS s FROM grade_clo_scores WHERE GradeColumnID = :c GROUP BY StudentID');
    $st->execute(['c' => $columnId]);
    $sums = [];
    foreach ($st->fetchAll() as $r) {
        $sums[(string) $r['StudentID']] = (int) $r['n'] > 0 ? round((float) $r['s'], 2) : null;
    }
    foreach ($studentIds ?? array_keys($sums) as $sid) {
        $v = $sums[$sid] ?? null;
        clo_set_grade($pdo, $classId, (string) $sid, $columnId, $v === null ? null : min(10.0, $v), $by);
    }
}

function clo_set_grade(PDO $pdo, string $classId, string $studentId, string $columnId, ?float $score, string $by): void
{
    if ($score === null) {
        $pdo->prepare('DELETE FROM grades WHERE StudentID = :s AND GradeColumnID = :c')->execute(['s' => $studentId, 'c' => $columnId]);
        return;
    }
    grading_upsert_score($pdo, $classId, $studentId, $columnId, $score, $by);
}

/** cloCopyStructure — POST {fromClassId, toClassId}. Chép cột + CLO sang lớp khác CÙNG MÔN (theo tên cột; không chép điểm). */
function action_clo_copy_structure(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    clo_require_schema();
    $from = admin_load_class($me, trim((string) ($params['fromClassId'] ?? '')));
    $to = admin_load_class($me, trim((string) ($params['toClassId'] ?? '')));
    if ($from['CourseID'] !== $to['CourseID'] || $from['ClassID'] === $to['ClassID']) {
        throw new RuntimeException('Chỉ chép được sang một lớp KHÁC của cùng môn.');
    }
    $cols = clo_columns((string) $from['ClassID']);
    $n = db_transaction(static function (PDO $pdo) use ($cols, $to, $me): int {
        $existing = [];
        $st = $pdo->prepare('SELECT GradeColumnID, Name FROM grade_columns WHERE ClassID = :cid');
        $st->execute(['cid' => $to['ClassID']]);
        foreach ($st->fetchAll() as $r) $existing[(string) $r['Name']] = (string) $r['GradeColumnID'];
        foreach ($cols as $c) {
            clo_write_column($pdo, $to, ['columnId' => $existing[$c['name']] ?? '', 'name' => $c['name'], 'weight' => $c['weight'],
                'sortOrder' => $c['sortOrder'], 'cloMode' => $c['cloMode'], 'shares' => $c['shares'], 'status' => 'ACTIVE'], $me);
        }
        return count($cols);
    });
    log_audit($me['userId'], $me['role'], 'CLO_COPY_STRUCTURE', 'CLASS', (string) $to['ClassID'], ['from' => $from['ClassID'], 'columns' => $n]);
    api_ok(['copied' => $n]);
}

/** cloSaveGroups — POST {classId, assignments:[{mssv, group}]}. Thay toàn bộ phân nhóm của lớp; nhóm trống tự xoá. */
function action_clo_save_groups(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    clo_require_schema();
    $classId = trim((string) ($params['classId'] ?? ''));
    admin_load_class($me, $classId);
    $roster = [];
    foreach (clo_roster($classId) as $r) $roster[$r['mssv']] = $r['studentId'];
    $plan = [];
    $unknown = [];
    foreach ((array) ($params['assignments'] ?? []) as $a) {
        $mssv = trim((string) ($a['mssv'] ?? ''));
        $g = mb_substr(trim((string) ($a['group'] ?? '')), 0, 60);
        if ($mssv === '') continue;
        if (!isset($roster[$mssv])) { $unknown[] = $mssv; continue; }
        if ($g !== '') $plan[$roster[$mssv]] = $g;
    }
    if ($unknown) {
        throw new RuntimeException('MSSV không có trong lớp: ' . implode(', ', array_slice($unknown, 0, 20)) . (count($unknown) > 20 ? '…' : ''));
    }
    $counts = db_transaction(static function (PDO $pdo) use ($classId, $plan): array {
        $st = $pdo->prepare('SELECT GroupID, Name FROM student_groups WHERE ClassID = :cid');
        $st->execute(['cid' => $classId]);
        $groups = [];
        foreach ($st->fetchAll() as $g) $groups[mb_strtolower((string) $g['Name'])] = (string) $g['GroupID'];
        $pdo->prepare('DELETE FROM student_group_members WHERE ClassID = :cid')->execute(['cid' => $classId]);
        $insG = $pdo->prepare('INSERT INTO student_groups (GroupID, ClassID, Name, SortOrder) VALUES (:id, :cid, :n, :o)');
        $insM = $pdo->prepare('INSERT INTO student_group_members (ClassID, StudentID, GroupID) VALUES (:cid, :sid, :g)');
        $names = array_values(array_unique($plan));
        natcasesort($names);
        $order = 0;
        foreach ($names as $n) {
            $order++;
            $k = mb_strtolower($n);
            if (!isset($groups[$k])) {
                $groups[$k] = new_id('GRP');
                $insG->execute(['id' => $groups[$k], 'cid' => $classId, 'n' => $n, 'o' => $order]);
            } else {
                $pdo->prepare('UPDATE student_groups SET SortOrder = :o WHERE GroupID = :id')->execute(['o' => $order, 'id' => $groups[$k]]);
            }
        }
        foreach ($plan as $sid => $n) {
            $insM->execute(['cid' => $classId, 'sid' => $sid, 'g' => $groups[mb_strtolower($n)]]);
        }
        $pdo->prepare('DELETE g FROM student_groups g LEFT JOIN student_group_members m ON m.GroupID = g.GroupID WHERE g.ClassID = :cid AND m.GroupID IS NULL')
            ->execute(['cid' => $classId]);
        return ['groups' => count($names), 'members' => count($plan)];
    });
    log_audit($me['userId'], $me['role'], 'CLO_SAVE_GROUPS', 'CLASS', $classId, $counts);
    api_ok($counts + ['groupList' => clo_groups($classId), 'roster' => clo_roster($classId)]);
}

/**
 * cloSaveScores — POST {classId, columnId, rows:[{mssv, score?, parts?:{cloId: điểm}}]}.
 * Ô rỗng / null = XOÁ điểm đã có (chưa chấm). Cột DIRECT nhận parts, điểm cột = tổng phần.
 * Chỉ ghi các dòng gửi lên.
 */
function action_clo_save_scores(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    clo_require_schema();
    $classId = trim((string) ($params['classId'] ?? ''));
    admin_load_class($me, $classId);
    $col = clo_find_column($classId, trim((string) ($params['columnId'] ?? '')));
    $roster = [];
    foreach (clo_roster($classId) as $r) $roster[$r['mssv']] = $r['studentId'];
    $maxPart = [];
    foreach ($col['shares'] as $sh) $maxPart[$sh['cloId']] = $sh['share'];

    $plan = [];
    $errors = [];
    foreach ((array) ($params['rows'] ?? []) as $i => $r) {
        $mssv = trim((string) ($r['mssv'] ?? ''));
        try {
            if (!isset($roster[$mssv])) throw new RuntimeException('không có trong lớp');
            if ($col['cloMode'] === 'DIRECT') {
                $parts = [];
                foreach ($maxPart as $cid => $max) {
                    $raw = is_array($r['parts'] ?? null) ? ($r['parts'][$cid] ?? null) : null;
                    $parts[$cid] = clo_num($raw, 0, $max, 'phần CLO (tối đa ' . $max . ')');
                }
                $plan[] = ['sid' => $roster[$mssv], 'parts' => $parts];
            } else {
                $plan[] = ['sid' => $roster[$mssv], 'score' => clo_num($r['score'] ?? null, 0, 10, 'điểm')];
            }
        } catch (RuntimeException $e) {
            $errors[] = ($mssv !== '' ? $mssv : 'dòng ' . ($i + 1)) . ': ' . $e->getMessage();
        }
    }
    if ($errors) {
        throw new RuntimeException('Chưa lưu gì. ' . implode('; ', array_slice($errors, 0, 15)) . (count($errors) > 15 ? '…' : ''));
    }
    $n = db_transaction(static function (PDO $pdo) use ($plan, $col, $classId, $me): int {
        $up = $pdo->prepare('INSERT INTO grade_clo_scores (StudentID, GradeColumnID, CloID, ClassID, Score, UpdatedBy) VALUES (:s, :c, :clo, :cid, :v, :by) ON DUPLICATE KEY UPDATE Score = VALUES(Score), UpdatedBy = VALUES(UpdatedBy)');
        $del = $pdo->prepare('DELETE FROM grade_clo_scores WHERE StudentID = :s AND GradeColumnID = :c AND CloID = :clo');
        foreach ($plan as $p) {
            if (isset($p['parts'])) {
                foreach ($p['parts'] as $cid => $v) {
                    if ($v === null) $del->execute(['s' => $p['sid'], 'c' => $col['columnId'], 'clo' => $cid]);
                    else $up->execute(['s' => $p['sid'], 'c' => $col['columnId'], 'clo' => $cid, 'cid' => $classId, 'v' => $v, 'by' => $me['userId']]);
                }
            } else {
                clo_set_grade($pdo, $classId, $p['sid'], $col['columnId'], $p['score'], $me['userId']);
            }
        }
        if ($col['cloMode'] === 'DIRECT') {
            clo_recompute_direct($pdo, $classId, $col['columnId'], $me['userId'], array_column($plan, 'sid'));
        }
        return count($plan);
    });
    log_audit($me['userId'], $me['role'], 'CLO_SAVE_SCORES', 'CLASS', $classId, ['columnId' => $col['columnId'], 'column' => $col['name'], 'rows' => $n]);
    api_ok(['saved' => $n]);
}

/* ------------------------------------------------------------------ */
/*  Lấy dữ liệu từ Kiểm tra online (kiemtra/, bảng kt_*) — CHỈ ĐỌC     */
/* ------------------------------------------------------------------ */

/** Đã cài kiemtra (có bảng kt_exams) chưa. */
function clo_kt_available(): bool
{
    static $has = null;
    if ($has === null) {
        $has = (int) db()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('kt_exams','kt_attempts','kt_exam_items','kt_clos','kt_questions')")->fetchColumn() === 5;
    }
    return $has;
}

/** cloKtExams — GET {classId}. Các đề kiểm tra online của lớp (đề đã thu bài mới lấy điểm được). */
function action_clo_kt_exams(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    clo_require_schema();
    $classId = trim((string) ($params['classId'] ?? ''));
    admin_load_class($me, $classId);
    $sheets = clo_khtd_sheets($classId);   // phiếu online có gắn CLO (vd thi thực hành Đ&KV phiếu 7)
    if (!clo_kt_available()) {
        api_ok(['available' => (bool) $sheets, 'exams' => $sheets]);
        return;
    }
    $st = db()->prepare("SELECT e.ExamID, e.Title, e.Status, e.StartedAt, e.ClosedAt, " .
        "(SELECT COUNT(*) FROM kt_attempts a WHERE a.ExamID = e.ExamID AND a.Status = 'SUBMITTED') AS Submitted " .
        "FROM kt_exams e WHERE e.ClassID = :c ORDER BY COALESCE(e.StartedAt, e.CreatedAt) DESC");
    $st->execute(['c' => $classId]);
    $exams = array_map(static fn ($e) => [
        'examId' => (string) $e['ExamID'], 'title' => (string) $e['Title'], 'status' => (string) $e['Status'],
        'startedAt' => $e['StartedAt'] ? db_stamp_to_iso((string) $e['StartedAt']) : '',
        'closedAt' => $e['ClosedAt'] ? db_stamp_to_iso((string) $e['ClosedAt']) : '', 'submitted' => (int) $e['Submitted'],
    ], $st->fetchAll());
    api_ok(['available' => true, 'exams' => array_merge($sheets, $exams)]);
}

/**
 * cloKtScores — GET {classId, examId}. Điểm thang 10 + điểm theo từng CLO (theo câu hỏi đã gắn CLO
 * trong đề, nội dung đóng băng kt_exam_items.SnapshotJSON) của mọi bài ĐÃ NỘP. CLO của kiemtra
 * (kt_clos) được ghép với CLO của môn (course_clos) theo MÃ (CLO1 ↔ CLO1, không phân biệt hoa thường).
 */
function action_clo_kt_scores(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    clo_require_schema();
    $classId = trim((string) ($params['classId'] ?? ''));
    $cls = admin_load_class($me, $classId);
    $examId = trim((string) ($params['examId'] ?? ''));
    if (str_starts_with($examId, 'khtd:')) { clo_khtd_scores($cls, substr($examId, 5)); return; }   // phiếu online gắn CLO
    if (!clo_kt_available()) {
        throw new RuntimeException('Hệ thống Kiểm tra online chưa được cài trên CSDL này.');
    }
    $st = db()->prepare('SELECT * FROM kt_exams WHERE ExamID = :e AND ClassID = :c');
    $st->execute(['e' => trim((string) ($params['examId'] ?? '')), 'c' => $classId]);
    $exam = $st->fetch();
    if (!$exam) {
        throw new RuntimeException('Không tìm thấy bài kiểm tra này trong lớp.');
    }
    if ($exam['Status'] !== 'CLOSED') {
        throw new RuntimeException('Bài kiểm tra chưa thu bài (đóng phòng) — điểm chưa chốt.');
    }

    // Mã CLO của kiemtra và của môn
    $kt = [];
    $st = db()->prepare('SELECT CloID, Code FROM kt_clos WHERE CourseID = :co');
    $st->execute(['co' => $cls['CourseID']]);
    foreach ($st->fetchAll() as $c) $kt[(string) $c['CloID']] = (string) $c['Code'];
    $course = [];
    foreach (clo_list((string) $cls['CourseID']) as $c) $course[mb_strtoupper($c['code'])] = $c['cloId'];

    // Câu hỏi trong đề → CLO + điểm tối đa
    $st = db()->prepare('SELECT i.QuestionID, i.Points, i.SnapshotJSON, q.CloID AS BankClo FROM kt_exam_items i LEFT JOIN kt_questions q ON q.QuestionID = i.QuestionID WHERE i.ExamID = :e');
    $st->execute(['e' => $exam['ExamID']]);
    $qClo = [];
    $cloMax = [];
    $total = 0.0;
    foreach ($st->fetchAll() as $it) {
        $snap = json_decode((string) $it['SnapshotJSON'], true) ?: [];
        $ktId = (string) ($snap['cloId'] ?? $it['BankClo'] ?? '');
        $code = $ktId !== '' ? ($kt[$ktId] ?? ($snap['cloCode'] ?? '(CLO đã xoá)')) : '(chưa gắn CLO)';
        $qClo[(string) $it['QuestionID']] = $code;
        $cloMax[$code] = ($cloMax[$code] ?? 0) + (float) $it['Points'];
        $total += (float) $it['Points'];
    }
    ksort($cloMax, SORT_NATURAL);
    $clos = [];
    foreach ($cloMax as $code => $m) {
        $clos[] = ['code' => $code, 'cloId' => $course[mb_strtoupper($code)] ?? null, 'maxPoints' => round($m, 2),
            'weightPct' => $total > 0 ? round($m / $total * 100, 1) : 0];
    }

    $st = db()->prepare("SELECT StudentID, MSSV, FullName, Score10, DetailJSON, Violations FROM kt_attempts WHERE ExamID = :e AND Status = 'SUBMITTED' ORDER BY MSSV");
    $st->execute(['e' => $exam['ExamID']]);
    $rows = [];
    $taken = [];
    foreach ($st->fetchAll() as $a) {
        $det = json_decode((string) $a['DetailJSON'], true) ?: [];
        $got = array_fill_keys(array_keys($cloMax), 0.0);
        foreach ($det as $qid => $d) {
            $code = $qClo[(string) $qid] ?? null;
            if ($code !== null) $got[$code] += (float) ($d['e'] ?? 0);
        }
        $rows[] = ['mssv' => (string) $a['MSSV'], 'fullName' => (string) $a['FullName'],
            'score10' => $a['Score10'] === null ? null : (float) $a['Score10'], 'violations' => (int) $a['Violations'],
            'clo' => (object) array_map(static fn ($v) => round($v, 2), $got)];
        $taken[(string) $a['StudentID']] = true;
    }
    $notTaken = array_values(array_map(static fn ($r) => $r['mssv'], array_filter(clo_roster($classId), static fn ($r) => !isset($taken[$r['studentId']]))));

    api_ok(['exam' => ['examId' => (string) $exam['ExamID'], 'title' => (string) $exam['Title'],
        'startedAt' => $exam['StartedAt'] ? db_stamp_to_iso((string) $exam['StartedAt']) : '', 'maxPoints' => round($total, 2)],
        'clos' => $clos, 'rows' => $rows, 'notTaken' => $notTaken]);
}

/** cloImportKtClos — POST {courseId}. Chép CLO đang dùng ở kiemtra (kt_clos) sang CLO của môn; mã đã có thì bỏ qua. */
function action_clo_import_kt_clos(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    clo_require_schema();
    $courseId = trim((string) ($params['courseId'] ?? ''));
    clo_course_access($me, $courseId);
    if (!clo_kt_available()) {
        throw new RuntimeException('Hệ thống Kiểm tra online chưa được cài trên CSDL này.');
    }
    $st = db()->prepare("SELECT Code, Description, SortOrder FROM kt_clos WHERE CourseID = :co AND Status = 'ACTIVE' ORDER BY SortOrder, Code");
    $st->execute(['co' => $courseId]);
    $src = $st->fetchAll();
    $have = array_map('mb_strtoupper', array_column(clo_list($courseId, false), 'code'));
    $added = [];
    foreach ($src as $c) {
        $code = strtoupper(preg_replace('/\s+/', '', (string) $c['Code']));
        if ($code === '' || in_array(mb_strtoupper($code), $have, true) || !preg_match('/^[A-Z0-9._-]{1,20}$/', $code)) continue;
        db()->prepare('INSERT INTO course_clos (CloID, CourseID, Code, Description, SortOrder) VALUES (:id, :co, :code, :d, :o)')
            ->execute(['id' => new_id('CLO'), 'co' => $courseId, 'code' => $code, 'd' => mb_substr((string) $c['Description'], 0, 500), 'o' => (int) $c['SortOrder']]);
        $have[] = $code;
        $added[] = $code;
    }
    if ($added) {
        log_audit($me['userId'], $me['role'], 'CLO_IMPORT_KT', 'COURSE', $courseId, ['added' => $added]);
    }
    api_ok(['added' => $added, 'found' => count($src), 'clos' => clo_list($courseId, false)]);
}

/* ------------------------------------------------------------------ */
/*  Lấy điểm theo CLO từ phiếu online (module khtd, vd Đ&KV phiếu 7)  */
/* ------------------------------------------------------------------ */

/**
 * Phiếu online của lớp có gắn CLO (SchemaJSON 'clo'), trả cùng khuôn cloKtExams; examId = 'khtd:<WorksheetID>'.
 * status 'CLOSED' khi phiếu không còn mở (đã thi xong) — trang Điểm & CLO chỉ cho chọn đề CLOSED.
 */
function clo_khtd_sheets(string $classId): array
{
    try {
        $st = db()->prepare("SELECT w.WorksheetID, w.No, w.Title, w.Status, w.SchemaJSON, w.CreatedAt, " .
            "(SELECT COUNT(DISTINCT s.StudentID) FROM khtd_submissions s WHERE s.WorksheetID = w.WorksheetID AND s.Status <> 'DRAFT') AS Submitted " .
            "FROM khtd_worksheets w WHERE w.ClassID = :c ORDER BY w.No");
        $st->execute(['c' => $classId]);
    } catch (Throwable $e) {
        return [];   // CSDL chưa có module phiếu
    }
    $out = [];
    foreach ($st->fetchAll() as $w) {
        $sc = json_decode((string) $w['SchemaJSON'], true) ?: [];
        if (!is_array($sc['clo'] ?? null)) continue;
        $out[] = ['examId' => 'khtd:' . $w['WorksheetID'], 'title' => 'Phiếu ' . $w['No'] . ' – ' . $w['Title'] . ' (phiếu online)',
            'status' => $w['Status'] === 'OPEN' ? 'OPEN' : 'CLOSED', 'startedAt' => '', 'closedAt' => '', 'submitted' => (int) $w['Submitted']];
    }
    return $out;
}

/**
 * Điểm thang 10 + điểm theo CLO của mọi SV đã nộp một phiếu online gắn CLO (cùng khuôn trả về của cloKtScores).
 * Điểm bài = điểm chính thức (GV đã chốt) hoặc điểm hệ thống; phần CLO = cộng điểm từng mục rubric theo
 * bảng 'clo.gan' (khtd_clo_diem), nhân tỉ lệ nếu GV đã chốt điểm khác. Mã CLO ghép với CLO của môn theo MÃ.
 */
function clo_khtd_scores(array $cls, string $worksheetId): void
{
    $ws = khtd_worksheet($worksheetId);
    if ((string) $ws['ClassID'] !== (string) $cls['ClassID']) throw new RuntimeException('Phiếu này không thuộc lớp đang chọn.');
    $schema = $ws['schema'];
    if (!is_array($schema['clo'] ?? null)) throw new RuntimeException('Phiếu này chưa gắn CLO.');
    $course = [];
    foreach (clo_list((string) $cls['CourseID']) as $c) $course[mb_strtoupper($c['code'])] = $c['cloId'];

    $st = db()->prepare("SELECT sub.StudentID, sub.AttemptNo, sub.Status, sub.AiScore, sub.FinalScore, sub.AiJSON, s.MSSV, s.FullName " .
        "FROM khtd_submissions sub JOIN students s ON s.StudentID = sub.StudentID WHERE sub.WorksheetID = :w AND sub.Status <> 'DRAFT' ORDER BY s.MSSV, sub.AttemptNo");
    $st->execute(['w' => $worksheetId]);
    $last = [];
    foreach ($st->fetchAll() as $r) $last[$r['StudentID']] = $r;   // lần nộp mới nhất (phiếu thi chỉ 1 lần)

    $gs = function_exists('khtd_giamsat_class_counts') ? khtd_giamsat_class_counts((string) $cls['ClassID']) : [];
    $maxByCode = []; $rows = []; $noClo = [];
    foreach ($last as $sid => $r) {
        $ai = $r['AiJSON'] ? json_decode((string) $r['AiJSON'], true) : null;
        $final = $r['FinalScore'] !== null ? (float) $r['FinalScore'] : null;
        $clo = khtd_clo_diem($schema, is_array($ai) ? $ai : null, $final);
        $got = [];
        if ($clo) foreach ($clo as $c) { $got[$c['code']] = $c['diem']; $maxByCode[$c['code']] = $c['toi_da']; }
        else { $noClo[] = (string) $r['MSSV']; continue; }   // bài chấm trước khi có điểm từng mục → không điền (GV bấm "Chấm lại")
        $score = $final ?? ($r['AiScore'] !== null ? (float) $r['AiScore'] : null);
        $rows[] = ['mssv' => (string) $r['MSSV'], 'fullName' => (string) $r['FullName'], 'score10' => $score,
            'violations' => (int) ($gs[$worksheetId . '|' . $sid] ?? 0), 'clo' => (object) $got, 'final' => $final !== null];
    }
    if (!$maxByCode) {   // chưa bài nào có điểm từng mục → lấy tối đa từ cấu hình
        $fake = ['criteria' => array_map(static fn ($c) => ['id' => $c['id'], 'muc' => []], $schema['rubric']['criteria'] ?? [])];
        foreach ((array) khtd_clo_diem($schema, $fake) as $c) $maxByCode[$c['code']] = $c['toi_da'];
    }
    ksort($maxByCode, SORT_NATURAL);
    $total = array_sum($maxByCode);
    $clos = [];
    foreach ($maxByCode as $code => $m) {
        $clos[] = ['code' => $code, 'cloId' => $course[mb_strtoupper($code)] ?? null, 'maxPoints' => $m, 'weightPct' => $total > 0 ? round($m / $total * 100, 1) : 0];
    }
    $taken = array_flip(array_keys($last));
    $notTaken = array_values(array_map(static fn ($r) => $r['mssv'], array_filter(clo_roster((string) $cls['ClassID']), static fn ($r) => !isset($taken[$r['studentId']]))));
    foreach ($noClo as $m) $notTaken[] = $m . ' (chưa có điểm từng mục — mở bài, bấm Chấm lại)';
    api_ok(['exam' => ['examId' => 'khtd:' . $worksheetId, 'title' => 'Phiếu ' . $ws['No'] . ' – ' . $ws['Title'], 'startedAt' => '', 'maxPoints' => round($total, 2)],
        'clos' => $clos, 'rows' => $rows, 'notTaken' => $notTaken, 'noClo' => $noClo]);
}
