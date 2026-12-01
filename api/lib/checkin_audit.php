<?php

/**
 * api/lib/checkin_audit.php — Đối chiếu giờ điểm danh (docs/04-API-PHP.md mục 43).
 *
 * adminCheckinAudit — GET, CHỈ ĐỌC. LECTURER/ADMIN. Trả dữ liệu thô để trang
 * admin.html (tab "Đối chiếu giờ") so giờ check-in của từng sinh viên với giờ
 * chuẩn của buổi học, xếp loại đúng giờ / trễ / vắng và gắn cờ nghi gian lận.
 * Việc XẾP LOẠI làm ở trình duyệt (js/views/AuditView.js) để giảng viên đổi
 * ngưỡng trễ / mốc chuẩn mà không phải gọi lại API.
 *
 * Tham số (một trong hai cách chọn phạm vi):
 *   - classId            → một lớp;
 *   - courseId (classId rỗng) → mọi lớp của môn mà người gọi có quyền (D.9).
 *   - sessionId (tuỳ chọn) → chỉ một buổi; buổi phải thuộc phạm vi trên.
 *
 * Không ghi gì vào CSDL, không đổi trạng thái điểm danh.
 */

declare(strict_types=1);

function action_admin_checkin_audit(array $params): void
{
    $me = require_role((string) ($params['token'] ?? ''), ['LECTURER', 'ADMIN']);
    $classId   = trim((string) ($params['classId'] ?? ''));
    $courseId  = trim((string) ($params['courseId'] ?? ''));
    $sessionId = trim((string) ($params['sessionId'] ?? ''));

    // ---- Phạm vi lớp ----
    if ($classId !== '') {
        $cls = admin_load_class($me, $classId); // kiểm quyền D.9 + L8
        $classes = [$cls];
    } elseif ($courseId !== '') {
        $stmt = db()->prepare('SELECT * FROM classes WHERE CourseID = :co ORDER BY ClassCode ASC');
        $stmt->execute(['co' => $courseId]);
        $classes = $stmt->fetchAll();
        if ($me['role'] !== 'ADMIN') {
            $classes = array_values(array_filter($classes, static fn (array $c): bool =>
                class_has_lecturer((string) $c['LecturerID'], $me['userId'])));
        }
        if (!$classes) {
            throw new RuntimeException('Môn này không có lớp nào bạn được xem.');
        }
    } else {
        throw new RuntimeException('Hãy chọn môn học hoặc lớp.');
    }

    $courseNames = [];
    foreach (db()->query('SELECT CourseID, CourseCode, CourseName FROM courses')->fetchAll() as $co) {
        $courseNames[(string) $co['CourseID']] = $co;
    }

    $classIds = array_map(static fn (array $c): string => (string) $c['ClassID'], $classes);
    $classOut = [];
    foreach ($classes as $c) {
        $co = $courseNames[(string) $c['CourseID']] ?? ['CourseCode' => '', 'CourseName' => ''];
        $classOut[] = [
            'classId'    => (string) $c['ClassID'],
            'classCode'  => (string) $c['ClassCode'],
            'courseCode' => (string) $co['CourseCode'],
            'courseName' => (string) $co['CourseName'],
            'status'     => (string) $c['Status'],
        ];
    }
    $classCodeById = array_column($classOut, 'classCode', 'classId');

    // ---- Buổi học ----
    $in = implode(',', array_fill(0, count($classIds), '?'));
    $sql = "SELECT * FROM sessions WHERE ClassID IN ($in)";
    $args = $classIds;
    if ($sessionId !== '') {
        $sql .= ' AND SessionID = ?';
        $args[] = $sessionId;
    }
    $sql .= ' ORDER BY `Date` ASC, SessionNo ASC';
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    $sessions = $stmt->fetchAll();
    if ($sessionId !== '' && !$sessions) {
        throw new RuntimeException(not_found_message($me, 'buổi học', $sessionId)); // L8
    }

    $sessionIds = array_map(static fn (array $s): string => (string) $s['SessionID'], $sessions);
    $keysBySession = [];
    $records = [];
    if ($sessionIds) {
        $inS = implode(',', array_fill(0, count($sessionIds), '?'));

        $stmt = db()->prepare("SELECT SessionID, StartTime, LateAfter, EndTime FROM attendance_keys WHERE SessionID IN ($inS) ORDER BY StartTime ASC");
        $stmt->execute($sessionIds);
        foreach ($stmt->fetchAll() as $k) {
            $keysBySession[(string) $k['SessionID']][] = [
                'start'     => db_stamp_to_iso((string) $k['StartTime']),
                'lateAfter' => db_stamp_to_iso((string) $k['LateAfter']),
                'end'       => db_stamp_to_iso((string) $k['EndTime']),
            ];
        }

        $stmt = db()->prepare(
            "SELECT a.*, s.MSSV, s.FullName FROM attendance a JOIN students s ON s.StudentID = a.StudentID " .
            "WHERE a.SessionID IN ($inS)"
        );
        $stmt->execute($sessionIds);
        $records = $stmt->fetchAll();
    }

    $sessionOut = [];
    foreach ($sessions as $s) {
        $sid = (string) $s['SessionID'];
        $sessionOut[] = [
            'sessionId' => $sid,
            'classId'   => (string) $s['ClassID'],
            'classCode' => $classCodeById[(string) $s['ClassID']] ?? '',
            'sessionNo' => (int) $s['SessionNo'],
            'date'      => (string) ($s['Date'] ?? ''),
            'startTime' => (string) ($s['StartTime'] ?? ''),
            'endTime'   => (string) ($s['EndTime'] ?? ''),
            'content'   => (string) ($s['Content'] ?? ''),
            'status'    => (string) $s['Status'],
            'keys'      => $keysBySession[$sid] ?? [],
        ];
    }

    // ---- Sinh viên đang ghi danh ----
    $stmt = db()->prepare(
        "SELECT en.ClassID, s.StudentID, s.MSSV, s.FullName FROM enrollments en " .
        "JOIN students s ON s.StudentID = en.StudentID " .
        "WHERE en.ClassID IN ($in) AND en.Status = 'ACTIVE'"
    );
    $stmt->execute($classIds);
    $enrolledByClass = [];
    foreach ($stmt->fetchAll() as $e) {
        $enrolledByClass[(string) $e['ClassID']][(string) $e['StudentID']] = $e;
    }

    // ---- Thiết bị dùng chung trong cùng buổi ----
    $deviceMap = [];   // sessionId => hash => [mssv…]
    $recordBy = [];    // sessionId => studentId => row
    foreach ($records as $r) {
        $sid = (string) $r['SessionID'];
        $recordBy[$sid][(string) $r['StudentID']] = $r;
        $dh = trim((string) ($r['DeviceHash'] ?? ''));
        if ($dh !== '') {
            $deviceMap[$sid][$dh][] = (string) $r['MSSV'];
        }
    }

    $rows = [];
    foreach ($sessions as $s) {
        $sid = (string) $s['SessionID'];
        $cid = (string) $s['ClassID'];
        $byStudent = $recordBy[$sid] ?? [];
        // Sinh viên đang ghi danh + mọi bản ghi đã có (kể cả SV đã rút khỏi lớp,
        // để không giấu lượt điểm danh nghi vấn).
        $studentIds = array_unique(array_merge(array_keys($enrolledByClass[$cid] ?? []), array_keys($byStudent)));
        foreach ($studentIds as $stId) {
            $stId = (string) $stId;
            $r = $byStudent[$stId] ?? null;
            $en = $enrolledByClass[$cid][$stId] ?? null;
            $mssv = (string) ($r['MSSV'] ?? $en['MSSV'] ?? $stId);
            $dh = trim((string) ($r['DeviceHash'] ?? ''));
            $shared = [];
            if ($dh !== '') {
                $shared = array_values(array_filter($deviceMap[$sid][$dh] ?? [], static fn ($m) => $m !== $mssv));
            }
            $rows[] = [
                'sessionId'   => $sid,
                'classId'     => $cid,
                'mssv'        => $mssv,
                'fullName'    => (string) ($r['FullName'] ?? $en['FullName'] ?? ''),
                'enrolled'    => $en !== null,
                'status'      => $r ? (string) $r['Status'] : '',
                'checkInTime' => ($r && $r['CheckInTime'] !== null) ? db_stamp_to_iso((string) $r['CheckInTime']) : '',
                'gpsFlag'     => (string) ($r['GpsFlag'] ?? ''),
                'distanceM'   => ($r && $r['DistanceM'] !== null) ? (float) $r['DistanceM'] : null,
                'gpsAccuracy' => ($r && $r['GpsAccuracy'] !== null) ? (float) $r['GpsAccuracy'] : null,
                'ip'          => (string) ($r['IP'] ?? ''),
                'os'          => (string) ($r['OS'] ?? ''),
                'browser'     => (string) ($r['Browser'] ?? ''),
                'deviceType'  => (string) ($r['DeviceType'] ?? ''),
                'device'      => $dh !== '' ? mb_substr($dh, 0, 8) : '',
                'sharedWith'  => $shared,
                'note'        => (string) ($r['Note'] ?? ''),
            ];
        }
    }

    usort($rows, static fn (array $a, array $b): int => [$a['sessionId'], $a['mssv']] <=> [$b['sessionId'], $b['mssv']]);

    api_ok([
        'classes'     => $classOut,
        'sessions'    => $sessionOut,
        'rows'        => $rows,
        'generatedAt' => db_stamp_to_iso(db_now()),
    ]);
}
