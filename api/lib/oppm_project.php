<?php
declare(strict_types=1);

/**
 * api/lib/oppm_project.php — OPPM giai đoạn 2: dự án theo tình huống, phiếu OPPM theo kỳ báo cáo, biến cố mô phỏng,
 * họp nhóm, tự học; giảng viên lập nhóm, giao tình huống, mở kỳ, xem dự án (docs/04 mục 47, docs/08 mục 2, 6, 8, 9).
 * Dùng chung xác thực, nhật ký, thỏa thuận của api/lib/oppm.php (nạp trước file này).
 *
 * Phiếu OPPM (oppm_sheets.ContentJSON) — một bản cho mỗi kỳ; kỳ 0 = lập phiếu, kỳ k = báo cáo sau tuần k:
 *   {project:{title}, objectives:[{id:'O1', text, type:'DE_TAI'|'KY_NANG'}],
 *    tasks:[{code:'T1', title, objectives:['O1'], owner:LearnerID (người A), helpers:[LearnerID] (người B),
 *            start, end (tuần), planCost, status, actualCost, note}], summary, forecast}
 * Phiếu kỳ mới tự chép từ kỳ trước. Cả nhóm cùng sửa: mỗi lần lưu gửi baseHash (băm nội dung đã tải) để không ghi đè
 * bản bạn khác vừa lưu. Nộp kỳ → hệ thống kiểm tra NL1–NL6 (điểm đề xuất); GV duyệt ở giai đoạn 3.
 */

const OPPM_TASK_STATUS = ['NOT_STARTED', 'ON_TRACK', 'AT_RISK', 'LATE', 'DONE'];
const OPPM_STATUS_LABEL = ['NOT_STARTED' => 'Chưa đến hạn', 'ON_TRACK' => 'Đúng tiến độ', 'AT_RISK' => 'Chậm nhẹ / thiếu', 'LATE' => 'Trễ, cần xử lý', 'DONE' => 'Xong'];
const OPPM_NL = ['NL1' => 'Xác định mục tiêu', 'NL2' => 'Chia nhỏ công việc', 'NL3' => 'Lập lịch', 'NL4' => 'Phân vai',
                 'NL5' => 'Kiểm soát chi phí/nguồn lực & rủi ro', 'NL6' => 'Báo cáo & dự báo'];

/* ------------------------------------------------------------------ */
/* Đọc dữ liệu                                                          */
/* ------------------------------------------------------------------ */

function oppm_scenario(string $id): array
{
    $st = db()->prepare('SELECT * FROM oppm_scenarios WHERE ScenarioID = :s LIMIT 1');
    $st->execute(['s' => $id]);
    $r = $st->fetch();
    if (!$r) throw new RuntimeException('Không tìm thấy tình huống.');
    $r['brief'] = json_decode((string) $r['BriefJSON'], true) ?: [];
    $r['events'] = json_decode((string) ($r['EventsJSON'] ?? '[]'), true) ?: [];
    return $r;
}

function oppm_assignment(string $id): array
{
    $st = db()->prepare('SELECT * FROM oppm_assignments WHERE AssignmentID = :a LIMIT 1');
    $st->execute(['a' => $id]);
    $r = $st->fetch();
    if (!$r) throw new RuntimeException('Không tìm thấy dự án được giao.');
    return $r;
}

/** Số tuần trên lưới thời gian = số kỳ báo cáo GV đặt (kỳ k = báo cáo sau tuần k). */
function oppm_weeks(array $asg, array $scn): int
{
    return max(1, min(12, (int) ($asg['PeriodCount'] ?: ($scn['brief']['so_tuan'] ?? 4))));
}

/** Nhóm của người học trong lớp OPPM (null nếu chưa có nhóm). */
function oppm_team_of(string $cohortId, string $learnerId): ?array
{
    $st = db()->prepare("SELECT t.* FROM oppm_teams t JOIN oppm_team_members m ON m.TeamID = t.TeamID WHERE t.CohortID = :c AND m.LearnerID = :l AND t.Status = 'ACTIVE' LIMIT 1");
    $st->execute(['c' => $cohortId, 'l' => $learnerId]);
    return $st->fetch() ?: null;
}

/** Thành viên dự án: nhóm (theo thứ tự trưởng nhóm trước) hoặc một người. */
function oppm_project_members(array $prj): array
{
    if (!empty($prj['TeamID'])) {
        $st = db()->prepare("SELECT l.LearnerID, l.DisplayName, s.MSSV, m.Role FROM oppm_team_members m JOIN oppm_learners l ON l.LearnerID = m.LearnerID " .
                            "LEFT JOIN students s ON l.Source = 'SV' AND s.StudentID = l.RefID WHERE m.TeamID = :t ORDER BY m.Role = 'LEADER' DESC, s.MSSV");
        $st->execute(['t' => $prj['TeamID']]);
    } else {
        $st = db()->prepare("SELECT l.LearnerID, l.DisplayName, s.MSSV, 'LEADER' AS Role FROM oppm_learners l LEFT JOIN students s ON l.Source = 'SV' AND s.StudentID = l.RefID WHERE l.LearnerID = :l");
        $st->execute(['l' => $prj['LearnerID']]);
    }
    return array_map(static fn ($r) => ['learnerId' => $r['LearnerID'], 'name' => $r['DisplayName'], 'mssv' => $r['MSSV'] ?? '', 'role' => $r['Role']], $st->fetchAll());
}

/** Dự án của người học cho một bài giao (tạo khi chưa có). Nhóm: cần đã được xếp nhóm. */
function oppm_project_for(array $asg, array $me): ?array
{
    $group = $asg['Mode'] === 'GROUP';
    if ($group) {
        $team = oppm_team_of((string) $asg['CohortID'], $me['learnerId']);
        if (!$team) return null;
        $st = db()->prepare('SELECT * FROM oppm_projects WHERE AssignmentID = :a AND TeamID = :t LIMIT 1');
        $st->execute(['a' => $asg['AssignmentID'], 't' => $team['TeamID']]);
    } else {
        $st = db()->prepare('SELECT * FROM oppm_projects WHERE AssignmentID = :a AND LearnerID = :l LIMIT 1');
        $st->execute(['a' => $asg['AssignmentID'], 'l' => $me['learnerId']]);
    }
    $p = $st->fetch();
    if ($p) return $p;
    return oppm_project_create($asg, $group ? (string) $team['TeamID'] : null, $group ? null : $me['learnerId']);
}

function oppm_project_create(array $asg, ?string $teamId, ?string $learnerId): array
{
    $id = new_id('OPJ');
    try {
        db()->prepare('INSERT INTO oppm_projects (ProjectID, AssignmentID, TeamID, LearnerID, CurrentPeriod) VALUES (:id, :a, :t, :l, :p)')
            ->execute(['id' => $id, 'a' => $asg['AssignmentID'], 't' => $teamId, 'l' => $learnerId, 'p' => (int) $asg['CurrentPeriod']]);
    } catch (PDOException $e) {
        if ($e->getCode() !== '23000') throw $e;   // hai thành viên mở cùng lúc
    }
    $st = db()->prepare('SELECT * FROM oppm_projects WHERE AssignmentID = :a AND ' . ($teamId ? 'TeamID = :x' : 'LearnerID = :x') . ' LIMIT 1');
    $st->execute(['a' => $asg['AssignmentID'], 'x' => $teamId ?? $learnerId]);
    $p = $st->fetch();
    oppm_release_events($p, $asg);
    return $p;
}

/** Phát các biến cố của tình huống có kỳ ≤ kỳ đang mở mà dự án chưa nhận. */
function oppm_release_events(array $prj, array $asg): int
{
    $scn = oppm_scenario((string) $asg['ScenarioID']);
    $cur = (int) $asg['CurrentPeriod'];
    $have = db()->prepare('SELECT EventCode FROM oppm_events WHERE ProjectID = :p');
    $have->execute(['p' => $prj['ProjectID']]);
    $got = array_flip($have->fetchAll(PDO::FETCH_COLUMN));
    $n = 0;
    foreach ($scn['events'] as $e) {
        if ((int) ($e['period'] ?? 99) > $cur || isset($got[$e['code']])) continue;
        db()->prepare('INSERT INTO oppm_events (EventID, ProjectID, PeriodNo, EventCode, PayloadJSON) VALUES (:id, :p, :n, :c, :j)')
            ->execute(['id' => new_id('OEV'), 'p' => $prj['ProjectID'], 'n' => (int) $e['period'], 'c' => $e['code'], 'j' => oppm_json($e)]);
        oppm_log((string) $asg['CohortID'], null, 'released', 'event', (string) $e['code'], ['title' => $e['title'] ?? ''], null, (string) $prj['ProjectID'], (int) $e['period']);
        $n++;
    }
    return $n;
}

function oppm_sheet_row(string $projectId, int $period): ?array
{
    $st = db()->prepare('SELECT * FROM oppm_sheets WHERE ProjectID = :p AND PeriodNo = :n LIMIT 1');
    $st->execute(['p' => $projectId, 'n' => $period]);
    return $st->fetch() ?: null;
}

/** Nội dung phiếu của kỳ: bản đã lưu, hoặc chép từ kỳ gần nhất trước đó, hoặc phiếu trống. */
function oppm_sheet_content(string $projectId, int $period, array $scn): array
{
    $row = oppm_sheet_row($projectId, $period);
    if ($row) return json_decode((string) $row['ContentJSON'], true) ?: [];
    $st = db()->prepare('SELECT ContentJSON FROM oppm_sheets WHERE ProjectID = :p AND PeriodNo < :n ORDER BY PeriodNo DESC LIMIT 1');
    $st->execute(['p' => $projectId, 'n' => $period]);
    $prev = $st->fetchColumn();
    if ($prev) {
        $c = json_decode((string) $prev, true) ?: [];
        $c['summary'] = ''; $c['forecast'] = '';   // mỗi kỳ viết tóm tắt, dự báo mới
        return $c;
    }
    return ['project' => ['title' => (string) ($scn['Title'] ?? '')], 'objectives' => [], 'tasks' => [], 'summary' => '', 'forecast' => ''];
}

function oppm_content_hash(?array $row): string
{
    return $row ? sha1((string) $row['ContentJSON']) : '';
}

/* ------------------------------------------------------------------ */
/* Ngữ cảnh người học                                                   */
/* ------------------------------------------------------------------ */

/** Người học + dự án (phải là thành viên). Trả [me, cohort, asg, prj, members, scn]. */
function oppm_project_ctx(array $params): array
{
    [$me, $cohort] = oppm_learner_ctx($params);
    $st = db()->prepare('SELECT * FROM oppm_projects WHERE ProjectID = :p LIMIT 1');
    $st->execute(['p' => (string) ($params['projectId'] ?? '')]);
    $prj = $st->fetch();
    if (!$prj) throw new RuntimeException('Không tìm thấy dự án.');
    $asg = oppm_assignment((string) $prj['AssignmentID']);
    if ((string) $asg['CohortID'] !== (string) $cohort['CohortID'] || in_array($asg['Status'], ['DRAFT', 'HIDDEN'], true)) throw new RuntimeException('Không tìm thấy dự án.');
    $members = oppm_project_members($prj);
    if (!in_array($me['learnerId'], array_column($members, 'learnerId'), true)) throw new RuntimeException('Bạn không thuộc nhóm của dự án này.');
    return [$me, $cohort, $asg, $prj, $members, oppm_scenario((string) $asg['ScenarioID'])];
}

function oppm_asg_open(array $asg): bool
{
    if ($asg['Status'] !== 'OPEN') return false;
    if (!empty($asg['OpenAt']) && strtotime((string) $asg['OpenAt']) > time()) return false;
    if (!empty($asg['CloseAt']) && strtotime((string) $asg['CloseAt']) < time()) return false;
    return true;
}

/* ------------------------------------------------------------------ */
/* Người học: danh sách, chi tiết dự án                                 */
/* ------------------------------------------------------------------ */

/** GET oppmProjects {token, cohortId} — dự án được giao cho tôi (nhóm hoặc cá nhân). */
function action_oppm_projects(array $params): void
{
    [$me, $cohort] = oppm_learner_ctx($params);
    $st = db()->prepare("SELECT a.*, s.Title AS ScnTitle FROM oppm_assignments a JOIN oppm_scenarios s ON s.ScenarioID = a.ScenarioID " .
                        "WHERE a.CohortID = :c AND a.Status IN ('OPEN','CLOSED') ORDER BY a.CreatedAt");
    $st->execute(['c' => $cohort['CohortID']]);
    $out = [];
    foreach ($st->fetchAll() as $a) {
        $prj = oppm_project_for($a, $me);
        $team = $a['Mode'] === 'GROUP' ? oppm_team_of((string) $cohort['CohortID'], $me['learnerId']) : null;
        $sheet = $prj ? oppm_sheet_row((string) $prj['ProjectID'], (int) $a['CurrentPeriod']) : null;
        $ev = null;
        if ($prj) {
            $q = db()->prepare('SELECT COUNT(*) n, SUM(RespondedAt IS NULL) open FROM oppm_events WHERE ProjectID = :p');
            $q->execute(['p' => $prj['ProjectID']]);
            $ev = $q->fetch();
        }
        $out[] = ['assignmentId' => $a['AssignmentID'], 'title' => $a['Title'], 'scenario' => $a['ScnTitle'], 'mode' => $a['Mode'],
                  'period' => (int) $a['CurrentPeriod'], 'periodCount' => (int) $a['PeriodCount'], 'open' => oppm_asg_open($a), 'closeAt' => $a['CloseAt'],
                  'projectId' => $prj['ProjectID'] ?? null, 'team' => $team['Name'] ?? null,
                  'needTeam' => $a['Mode'] === 'GROUP' && !$team,
                  'sheetStatus' => $sheet['Status'] ?? null, 'eventsOpen' => $ev ? (int) $ev['open'] : 0];
    }
    api_ok(['projects' => $out]);
}

/** Toàn bộ dữ liệu một dự án (người học và GV dùng chung). */
function oppm_team_name(array $prj): string
{
    if (empty($prj['TeamID'])) return '';
    $q = db()->prepare('SELECT Name FROM oppm_teams WHERE TeamID = :t');
    $q->execute(['t' => $prj['TeamID']]);
    return (string) ($q->fetchColumn() ?: '');
}

function oppm_project_payload(array $asg, array $prj, array $members, array $scn, ?string $viewerLearnerId): array
{
    $cur = (int) $asg['CurrentPeriod'];
    $row = oppm_sheet_row((string) $prj['ProjectID'], $cur);
    $names = array_column($members, 'name', 'learnerId');
    $content = oppm_sheet_content((string) $prj['ProjectID'], $cur, $scn);
    $hist = db()->prepare('SELECT SheetID, PeriodNo, Status, SubmittedAt, SubmittedBy, SysScore, SysJSON, FinalScore, FinalNote, UpdatedAt, UpdatedBy, ContentJSON FROM oppm_sheets WHERE ProjectID = :p ORDER BY PeriodNo');
    $hist->execute(['p' => $prj['ProjectID']]);
    $sheets = [];
    foreach ($hist->fetchAll() as $h) {
        $sheets[] = ['sheetId' => $h['SheetID'], 'gvLevels' => $h['Status'] === 'FINAL' ? oppm_sheet_gv_levels((string) $h['SheetID']) : null, 'period' => (int) $h['PeriodNo'], 'status' => $h['Status'], 'submittedAt' => $h['SubmittedAt'], 'submittedBy' => $names[$h['SubmittedBy']] ?? '',
                     'sysScore' => $h['SysScore'] !== null ? (float) $h['SysScore'] : null, 'sys' => $h['SysJSON'] ? json_decode((string) $h['SysJSON'], true) : null,
                     'finalScore' => $h['FinalScore'] !== null ? (float) $h['FinalScore'] : null, 'finalNote' => $h['FinalNote'],
                     'updatedAt' => $h['UpdatedAt'], 'updatedBy' => $names[$h['UpdatedBy']] ?? '', 'content' => json_decode((string) $h['ContentJSON'], true)];
    }
    $ev = db()->prepare('SELECT * FROM oppm_events WHERE ProjectID = :p ORDER BY PeriodNo, ReleasedAt');
    $ev->execute(['p' => $prj['ProjectID']]);
    $events = array_map(static fn ($e) => ['eventId' => $e['EventID'], 'period' => (int) $e['PeriodNo'], 'code' => $e['EventCode'],
        'payload' => json_decode((string) $e['PayloadJSON'], true), 'releasedAt' => $e['ReleasedAt'], 'respondedAt' => $e['RespondedAt'],
        'respondedBy' => $names[$e['RespondedBy']] ?? '', 'response' => $e['ResponseJSON'] ? json_decode((string) $e['ResponseJSON'], true) : null], $ev->fetchAll());
    $mt = db()->prepare('SELECT * FROM oppm_meetings WHERE ProjectID = :p ORDER BY HeldAt, CreatedAt');
    $mt->execute(['p' => $prj['ProjectID']]);
    $meetings = []; $mNo = 0;
    foreach ($mt->fetchAll() as $m) {
        $mNo++;
        $at = db()->prepare('SELECT * FROM oppm_meeting_attendance WHERE MeetingID = :m');
        $at->execute(['m' => $m['MeetingID']]);
        $meetings[] = ['meetingId' => $m['MeetingID'], 'no' => $mNo, 'period' => $m['PeriodNo'] !== null ? (int) $m['PeriodNo'] : null, 'heldAt' => $m['HeldAt'], 'mode' => $m['Mode'],
                       'minutes' => json_decode((string) ($m['MinutesJSON'] ?? '{}'), true) ?: [], 'recordedBy' => $m['RecordedBy'], 'recordedByName' => $names[$m['RecordedBy']] ?? '',
                       'attendance' => array_map(static fn ($a) => ['learnerId' => $a['LearnerID'], 'name' => $names[$a['LearnerID']] ?? '', 'status' => $a['Status'],
                                                                    'contributions' => (int) $a['Contributions'], 'confirmedAt' => $a['ConfirmedAt']], $at->fetchAll())];
    }
    $meetings = array_reverse($meetings);   // mới nhất trước; 'no' = cuộc họp thứ mấy
    $rows = [];
    if ($members) {
        $ids = array_column($members, 'learnerId');
        $sq = db()->prepare('SELECT * FROM oppm_self_study WHERE AssignmentID = ? AND LearnerID IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY WeekNo, CreatedAt');
        $sq->execute(array_merge([$asg['AssignmentID']], $ids));
        $rows = $sq->fetchAll();
    }
    $study = []; $studySum = [];
    foreach ($rows as $s) {
        $k = $s['LearnerID'] . '|' . $s['WeekNo'];
        $studySum[$k] = $studySum[$k] ?? ['learnerId' => $s['LearnerID'], 'name' => $names[$s['LearnerID']] ?? '', 'week' => (int) $s['WeekNo'], 'plan' => 0, 'done' => 0, 'logs' => 0];
        if ($s['Kind'] === 'PLAN') $studySum[$k]['plan'] = (int) $s['Minutes']; else { $studySum[$k]['done'] += (int) $s['Minutes']; $studySum[$k]['logs']++; }
        if ($viewerLearnerId === null || $s['LearnerID'] === $viewerLearnerId) {
            $study[] = ['studyId' => $s['StudyID'], 'learnerId' => $s['LearnerID'], 'kind' => $s['Kind'], 'week' => (int) $s['WeekNo'], 'minutes' => (int) $s['Minutes'],
                        'goal' => $s['Goal'], 'sourceTitle' => $s['SourceTitle'], 'sourceUrl' => $s['SourceURL'],
                        'craap' => $s['CraapJSON'] ? json_decode((string) $s['CraapJSON'], true) : null, 'learned' => $s['Learned'], 'taskId' => $s['TaskID'], 'at' => $s['CreatedAt']];
        }
    }
    return [
        'assignment' => ['assignmentId' => $asg['AssignmentID'], 'title' => $asg['Title'], 'mode' => $asg['Mode'], 'period' => $cur,
                         'periodCount' => (int) $asg['PeriodCount'], 'open' => oppm_asg_open($asg), 'closeAt' => $asg['CloseAt'], 'peerOpen' => (int) ($asg['PeerOpen'] ?? 0) === 1],
        'scenario' => ['code' => $scn['Code'], 'title' => $scn['Title'], 'brief' => $scn['brief'], 'weeks' => oppm_weeks($asg, $scn)],
        'projectId' => $prj['ProjectID'], 'members' => $members, 'viewerId' => $viewerLearnerId, 'teamName' => oppm_team_name($prj),
        'sheet' => ['period' => $cur, 'content' => $content, 'status' => $row['Status'] ?? 'DRAFT', 'saved' => (bool) $row,
                    'hash' => oppm_content_hash($row), 'updatedAt' => $row['UpdatedAt'] ?? null, 'updatedBy' => $row ? ($names[$row['UpdatedBy']] ?? '') : ''],
        'sheets' => $sheets, 'events' => $events, 'meetings' => $meetings, 'study' => $study, 'studySummary' => array_values($studySum),
        'tasks' => oppm_task_board((string) $prj['ProjectID'], $names), 'taskStates' => OPPM_TASK_STATE,
        'statusLabels' => OPPM_STATUS_LABEL, 'nl' => OPPM_NL,
    ];
}

/** GET oppmProject {token, cohortId, projectId} */
function action_oppm_project(array $params): void
{
    [$me, $cohort, $asg, $prj, $members, $scn] = oppm_project_ctx($params);
    oppm_release_events($prj, $asg);
    oppm_log((string) $cohort['CohortID'], $me['learnerId'], 'viewed', 'sheet', (string) $prj['ProjectID'], null, null, (string) $prj['ProjectID'], (int) $asg['CurrentPeriod']);
    api_ok(oppm_project_payload($asg, $prj, $members, $scn, $me['learnerId']));
}

/* ------------------------------------------------------------------ */
/* Phiếu OPPM: làm sạch, lưu, nộp                                       */
/* ------------------------------------------------------------------ */

function oppm_num($v): ?float
{
    if ($v === null || $v === '') return null;
    $v = str_replace([' ', ','], ['', '.'], (string) $v);
    return is_numeric($v) ? max(0.0, round((float) $v, 2)) : null;
}

/** Chuẩn hoá nội dung phiếu theo khuôn, thành viên và số tuần. */
function oppm_clean_sheet($raw, array $members, int $weeks, int $period): array
{
    $raw = is_array($raw) ? $raw : [];
    $ids = array_column($members, 'learnerId');
    $out = ['project' => ['title' => mb_substr(trim((string) ($raw['project']['title'] ?? '')), 0, 200)], 'objectives' => [], 'tasks' => [],
            'summary' => mb_substr(trim((string) ($raw['summary'] ?? '')), 0, 4000), 'forecast' => mb_substr(trim((string) ($raw['forecast'] ?? '')), 0, 4000)];
    $oi = 0;
    foreach (array_slice((array) ($raw['objectives'] ?? []), 0, 8) as $o) {
        $t = mb_substr(trim((string) ($o['text'] ?? '')), 0, 500);
        if ($t === '') continue;
        $oi++;
        $out['objectives'][] = ['id' => 'O' . $oi, 'text' => $t, 'type' => ($o['type'] ?? '') === 'KY_NANG' ? 'KY_NANG' : 'DE_TAI', '_old' => (string) ($o['id'] ?? '')];
    }
    $map = [];
    foreach ($out['objectives'] as $o) if ($o['_old'] !== '') $map[$o['_old']] = $o['id'];
    foreach ($out['objectives'] as &$o) unset($o['_old']);
    unset($o);
    $ti = 0;
    foreach (array_slice((array) ($raw['tasks'] ?? []), 0, 30) as $t) {
        $title = mb_substr(trim((string) ($t['title'] ?? '')), 0, 200);
        if ($title === '') continue;
        $ti++;
        $code = preg_match('/^T\d{1,2}$/', (string) ($t['code'] ?? '')) ? (string) $t['code'] : 'T' . $ti;
        $objs = [];
        foreach ((array) ($t['objectives'] ?? []) as $x) if (isset($map[(string) $x])) $objs[] = $map[(string) $x];
        $owner = in_array((string) ($t['owner'] ?? ''), $ids, true) ? (string) $t['owner'] : '';
        $helpers = array_values(array_unique(array_filter((array) ($t['helpers'] ?? []), static fn ($h) => in_array((string) $h, $ids, true) && (string) $h !== $owner)));
        $s = max(1, min($weeks, (int) ($t['start'] ?? 1)));
        $e = max(1, min($weeks, (int) ($t['end'] ?? $s)));
        $task = ['code' => $code, 'title' => $title, 'objectives' => array_values(array_unique($objs)), 'owner' => $owner, 'helpers' => array_slice($helpers, 0, 3),
                 'start' => $s, 'end' => $e, 'planCost' => oppm_num($t['planCost'] ?? null)];
        if ($period >= 1) {
            $task['status'] = in_array($t['status'] ?? '', OPPM_TASK_STATUS, true) ? $t['status'] : 'NOT_STARTED';
            $task['actualCost'] = oppm_num($t['actualCost'] ?? null);
            $task['note'] = mb_substr(trim((string) ($t['note'] ?? '')), 0, 300);
        }
        $out['tasks'][] = $task;
    }
    // Mã việc phải duy nhất
    $seen = [];
    foreach ($out['tasks'] as $i => $t) { if (isset($seen[$t['code']])) $out['tasks'][$i]['code'] = 'T' . (count($out['tasks']) + $i + 1); $seen[$out['tasks'][$i]['code']] = 1; }
    return $out;
}

/** Đồng bộ bảng oppm_tasks / oppm_task_status theo phiếu (để tính đóng góp cá nhân, tiến độ). */
function oppm_sync_tasks(PDO $pdo, string $projectId, array $content, int $period, string $by): void
{
    $codes = [];
    foreach ($content['tasks'] as $i => $t) {
        $codes[] = $t['code'];
        $q = $pdo->prepare('SELECT TaskID, OwnerLearnerID FROM oppm_tasks WHERE ProjectID = :p AND Code = :c');
        $q->execute(['p' => $projectId, 'c' => $t['code']]);
        $cur = $q->fetch() ?: [];
        $tid = $cur['TaskID'] ?? false;
        $prevOwner = (string) ($cur['OwnerLearnerID'] ?? '');
        $args = ['t' => $t['title'], 'o' => $t['owner'] !== '' ? $t['owner'] : null, 's' => $t['start'], 'e' => $t['end'], 'pc' => $t['planCost'], 'so' => $i];
        if ($tid) {
            $pdo->prepare("UPDATE oppm_tasks SET Title = :t, OwnerLearnerID = :o, PlanStart = :s, PlanEnd = :e, PlanCost = :pc, SortOrder = :so, Status = 'ACTIVE' WHERE TaskID = :id")
                ->execute($args + ['id' => $tid]);
        } else {
            $tid = new_id('OTK');
            $pdo->prepare('INSERT INTO oppm_tasks (TaskID, ProjectID, Code, Title, OwnerLearnerID, PlanStart, PlanEnd, PlanCost, SortOrder) VALUES (:id, :p, :c, :t, :o, :s, :e, :pc, :so)')
                ->execute($args + ['id' => $tid, 'p' => $projectId, 'c' => $t['code']]);
        }
        if ($t['owner'] !== '' && $t['owner'] !== $prevOwner) {
            // Minh chứng "giao việc khi nào": mỗi lần phiếu đổi người chịu trách nhiệm (A) ghi một dòng sổ nhiệm vụ.
            $pdo->prepare("INSERT INTO oppm_task_logs (TaskID, ProjectID, Kind, ActorLearnerID, OwnerLearnerID, PeriodNo, Body, Source) VALUES (:t, :p, 'ASSIGNED', :by, :o, :n, :b, 'SHEET')")
                ->execute(['t' => $tid, 'p' => $projectId, 'by' => $by, 'o' => $t['owner'], 'n' => $period,
                           'b' => ($prevOwner === '' ? 'Phân công' : 'Đổi người chịu trách nhiệm') . ' trên phiếu OPPM kỳ ' . $period . ': ' . $t['title']]);
        }
        if ($period >= 1) {
            $pdo->prepare('INSERT INTO oppm_task_status (TaskID, PeriodNo, Status, ActualCost, Note, UpdatedBy) VALUES (:id, :n, :s, :a, :no, :by) ' .
                          'ON DUPLICATE KEY UPDATE Status = VALUES(Status), ActualCost = VALUES(ActualCost), Note = VALUES(Note), UpdatedBy = VALUES(UpdatedBy)')
                ->execute(['id' => $tid, 'n' => $period, 's' => $t['status'], 'a' => $t['actualCost'], 'no' => $t['note'] !== '' ? $t['note'] : null, 'by' => $by]);
        }
    }
    $sql = "UPDATE oppm_tasks SET Status = 'INACTIVE' WHERE ProjectID = ?";
    if ($codes) $sql .= ' AND Code NOT IN (' . implode(',', array_fill(0, count($codes), '?')) . ')';
    $pdo->prepare($sql)->execute(array_merge([$projectId], $codes));
}

/** Tóm tắt thay đổi giữa hai bản phiếu (ghi nhật ký: ai sửa gì). */
function oppm_sheet_diff(array $old, array $new): array
{
    $d = [];
    $idx = static function (array $c): array { $o = []; foreach ($c['tasks'] ?? [] as $t) $o[$t['code']] = $t; return $o; };
    $a = $idx($old); $b = $idx($new);
    $added = array_values(array_diff(array_keys($b), array_keys($a)));
    $removed = array_values(array_diff(array_keys($a), array_keys($b)));
    $changed = [];
    foreach ($b as $k => $t) {
        if (!isset($a[$k])) continue;
        foreach (['title', 'owner', 'helpers', 'start', 'end', 'planCost', 'status', 'actualCost', 'note', 'objectives'] as $f) {
            if (($a[$k][$f] ?? null) != ($t[$f] ?? null)) { $changed[$k][] = $f; }
        }
    }
    if ($added) $d['tasksAdded'] = $added;
    if ($removed) $d['tasksRemoved'] = $removed;
    if ($changed) $d['tasksChanged'] = $changed;
    if (count($old['objectives'] ?? []) !== count($new['objectives'] ?? []) || array_column($old['objectives'] ?? [], 'text') !== array_column($new['objectives'] ?? [], 'text')) $d['objectives'] = count($new['objectives']);
    foreach (['summary', 'forecast'] as $f) if (($old[$f] ?? '') !== ($new[$f] ?? '')) $d[$f] = oppm_words((string) ($new[$f] ?? ''));
    if (($old['project']['title'] ?? '') !== ($new['project']['title'] ?? '')) $d['title'] = true;
    return $d;
}

/** POST oppmSaveSheet {token, cohortId, projectId, content, baseHash} — lưu phiếu của kỳ đang mở. */
function action_oppm_save_sheet(array $params): void
{
    [$me, $cohort, $asg, $prj, $members, $scn] = oppm_project_ctx($params);
    $cur = (int) $asg['CurrentPeriod'];
    if (!oppm_asg_open($asg)) { api_fail('Dự án đang đóng, không sửa được phiếu.'); return; }
    $row = oppm_sheet_row((string) $prj['ProjectID'], $cur);
    if ($row && $row['Status'] !== 'DRAFT') { api_fail('Phiếu kỳ ' . $cur . ' đã nộp. Chờ giảng viên mở kỳ tiếp theo.'); return; }
    if (oppm_content_hash($row) !== (string) ($params['baseHash'] ?? '')) {
        $names = array_column($members, 'name', 'learnerId');
        api_fail('Phiếu vừa được ' . ($names[$row['UpdatedBy'] ?? ''] ?? 'bạn khác') . ' lưu lúc ' . ($row['UpdatedAt'] ?? '') . '. Tải lại phiếu để xem bản mới rồi sửa tiếp (thay đổi của bạn chưa lưu).');
        return;
    }
    $weeks = oppm_weeks($asg, $scn);
    $content = oppm_clean_sheet($params['content'] ?? [], $members, $weeks, $cur);
    $json = oppm_json($content);
    if (strlen($json) > OPPM_ANSWERS_MAX) { api_fail('Phiếu quá dài.'); return; }
    $old = $row ? (json_decode((string) $row['ContentJSON'], true) ?: []) : oppm_sheet_content((string) $prj['ProjectID'], $cur, $scn);
    db_transaction(static function (PDO $pdo) use ($row, $prj, $cur, $json, $me, $content): void {
        if ($row) {
            $u = $pdo->prepare("UPDATE oppm_sheets SET ContentJSON = :j, UpdatedBy = :by WHERE SheetID = :id AND Status = 'DRAFT' AND SHA1(ContentJSON) = :h");
            $u->execute(['j' => $json, 'by' => $me['learnerId'], 'id' => $row['SheetID'], 'h' => sha1((string) $row['ContentJSON'])]);
            if ($u->rowCount() === 0 && $json !== (string) $row['ContentJSON']) throw new RuntimeException('Phiếu vừa được bạn khác lưu. Tải lại phiếu rồi sửa tiếp.');
        } else {
            try {
                $pdo->prepare('INSERT INTO oppm_sheets (SheetID, ProjectID, PeriodNo, ContentJSON, UpdatedBy) VALUES (:id, :p, :n, :j, :by)')
                    ->execute(['id' => new_id('OSH'), 'p' => $prj['ProjectID'], 'n' => $cur, 'j' => $json, 'by' => $me['learnerId']]);
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') throw new RuntimeException('Phiếu vừa được bạn khác lưu. Tải lại phiếu rồi sửa tiếp.');
                throw $e;
            }
        }
        oppm_sync_tasks($pdo, (string) $prj['ProjectID'], $content, $cur, $me['learnerId']);
    });
    oppm_log((string) $cohort['CohortID'], $me['learnerId'], 'edited', 'sheet', (string) $prj['ProjectID'], oppm_sheet_diff($old, $content) + ['period' => $cur], null, (string) $prj['ProjectID'], $cur);
    $row = oppm_sheet_row((string) $prj['ProjectID'], $cur);
    api_ok(['hash' => oppm_content_hash($row), 'updatedAt' => $row['UpdatedAt'], 'content' => $content]);
}

/** POST oppmSubmitSheet {token, cohortId, projectId, baseHash} — nộp phiếu kỳ đang mở; hệ thống kiểm tra NL1–NL6. */
function action_oppm_submit_sheet(array $params): void
{
    [$me, $cohort, $asg, $prj, $members, $scn] = oppm_project_ctx($params);
    $cur = (int) $asg['CurrentPeriod'];
    if (!oppm_asg_open($asg)) { api_fail('Dự án đang đóng.'); return; }
    $row = oppm_sheet_row((string) $prj['ProjectID'], $cur);
    if (!$row) { api_fail('Chưa lưu phiếu kỳ ' . $cur . '. Lưu phiếu trước khi nộp.'); return; }
    if ($row['Status'] !== 'DRAFT') { api_fail('Phiếu kỳ ' . $cur . ' đã nộp.'); return; }
    if (oppm_content_hash($row) !== (string) ($params['baseHash'] ?? '')) { api_fail('Phiếu vừa được bạn khác sửa. Tải lại, xem lại rồi mới nộp.'); return; }
    $content = json_decode((string) $row['ContentJSON'], true) ?: [];
    $states = array_column(oppm_task_board((string) $prj['ProjectID'], array_column($members, 'name', 'learnerId')), 'state', 'code');
    $chk = oppm_sheet_checks($content, $members, $scn, $cur, oppm_weeks($asg, $scn), $asg['Mode'] === 'GROUP', $states);
    $u = db()->prepare("UPDATE oppm_sheets SET Status = 'SYS_GRADED', SubmittedBy = :by, SubmittedAt = NOW(), SysScore = :s, SysJSON = :j, SysGradedAt = NOW() " .
                       "WHERE SheetID = :id AND Status = 'DRAFT'");
    $u->execute(['by' => $me['learnerId'], 's' => $chk['score'], 'j' => oppm_json($chk), 'id' => $row['SheetID']]);
    if ($u->rowCount() === 0) { api_fail('Phiếu vừa được bạn khác nộp.'); return; }
    oppm_log((string) $cohort['CohortID'], $me['learnerId'], 'submitted', 'sheet', (string) $prj['ProjectID'], ['period' => $cur, 'sysScore' => $chk['score']], null, (string) $prj['ProjectID'], $cur);
    api_ok(['period' => $cur, 'sys' => $chk]);
}

/**
 * Hệ thống kiểm tra phần đo được của NL1–NL6 (docs/08 mục 8.1). Mỗi năng lực: tỉ lệ kiểm tra đạt → mức gợi ý 1–4.
 * Điểm đề xuất = trung bình tỉ lệ × 10. Phần định tính do giảng viên chấm (giai đoạn 3).
 */
function oppm_sheet_checks(array $c, array $members, array $scn, int $period, int $weeks, bool $group, ?array $taskStates = null): array
{
    $obj = $c['objectives'] ?? []; $tasks = $c['tasks'] ?? [];
    $ids = array_column($members, 'learnerId'); $names = array_column($members, 'name', 'learnerId');
    $budget = (float) ($scn['brief']['nguon_luc']['ngan_sach'] ?? 0); $unit = (string) ($scn['brief']['nguon_luc']['don_vi'] ?? '');
    $R = [];
    $add = static function (string $nl, bool $ok, string $msg, string $detail = '') use (&$R): void { $R[$nl][] = ['ok' => $ok, 'msg' => $msg, 'detail' => $detail]; };

    $n = count($obj);
    $add('NL1', $n >= 2 && $n <= 5, 'Có 2–5 mục tiêu', $n . ' mục tiêu');
    $noNum = array_column(array_filter($obj, static fn ($o) => !preg_match('/\d/', $o['text'])), 'id');
    $add('NL1', $n > 0 && !$noNum, 'Mỗi mục tiêu có con số đo được hoặc mốc thời gian', $noNum ? 'Thiếu ở ' . implode(', ', $noNum) : '');
    $types = array_unique(array_column($obj, 'type'));
    $add('NL1', in_array('DE_TAI', $types, true) && in_array('KY_NANG', $types, true), 'Có cả mục tiêu đề tài và mục tiêu kỹ năng');

    $nt = count($tasks);
    $add('NL2', $nt >= 4, 'Có ít nhất 4 nhiệm vụ', $nt . ' nhiệm vụ');
    $loose = array_column(array_filter($tasks, static fn ($t) => !$t['objectives']), 'code');
    $add('NL2', $nt > 0 && !$loose, 'Mỗi nhiệm vụ phục vụ ít nhất một mục tiêu', $loose ? 'Chưa nối: ' . implode(', ', $loose) : '');
    $used = []; foreach ($tasks as $t) foreach ($t['objectives'] as $o) $used[$o] = 1;
    $orphan = array_values(array_filter(array_column($obj, 'id'), static fn ($o) => !isset($used[$o])));
    $add('NL2', $n > 0 && !$orphan, 'Mỗi mục tiêu có ít nhất một nhiệm vụ', $orphan ? 'Chưa có việc: ' . implode(', ', $orphan) : '');

    $bad = array_column(array_filter($tasks, static fn ($t) => $t['start'] > $t['end']), 'code');
    $add('NL3', $nt > 0 && !$bad, 'Tuần bắt đầu không sau tuần kết thúc', $bad ? implode(', ', $bad) : '');
    $last = count(array_filter($tasks, static fn ($t) => $t['end'] === $weeks));
    $add('NL3', $nt > 0 && $last <= max(1, (int) floor($nt * 0.6)), 'Không dồn quá 60% việc vào tuần cuối', $last . '/' . $nt . ' việc kết thúc tuần ' . $weeks);
    $milestone = count(array_filter($tasks, static fn ($t) => $t['end'] < $weeks));
    $add('NL3', $milestone >= 2, 'Có ít nhất 2 việc xong trước tuần cuối (mốc kiểm tra giữa chừng)', $milestone . ' việc');

    $noA = array_column(array_filter($tasks, static fn ($t) => $t['owner'] === ''), 'code');
    $add('NL4', $nt > 0 && !$noA, 'Mỗi nhiệm vụ có đúng một người chịu trách nhiệm (A)', $noA ? 'Chưa có A: ' . implode(', ', $noA) : '');
    $load = array_fill_keys($ids, 0); foreach ($tasks as $t) if (isset($load[$t['owner']])) $load[$t['owner']]++;
    if ($group) {
        $none = array_values(array_map(static fn ($l) => $names[$l] ?? $l, array_keys(array_filter($load, static fn ($v) => $v === 0))));
        $add('NL4', !$none, 'Mỗi thành viên đứng tên A ít nhất một việc', $none ? 'Chưa có việc: ' . implode(', ', $none) : '');
        $mx = $load ? max($load) : 0; $mn = $load ? min($load) : 0;
        $add('NL4', $mx > 0 && $mx <= max(2, 2 * max(1, $mn)), 'Tải việc A không lệch quá 2 lần giữa các thành viên', 'nhiều nhất ' . $mx . ', ít nhất ' . $mn);
    }

    $plan = array_sum(array_map(static fn ($t) => (float) ($t['planCost'] ?? 0), $tasks));
    $withCost = count(array_filter($tasks, static fn ($t) => $t['planCost'] !== null));
    $add('NL5', $nt > 0 && $withCost === $nt, 'Mọi nhiệm vụ có ' . mb_strtolower((string) ($scn['brief']['nguon_luc']['nhan'] ?? 'chi phí')) . ' dự kiến', $withCost . '/' . $nt);
    if ($budget > 0) $add('NL5', $plan > 0 && $plan <= $budget, 'Tổng dự kiến không vượt ' . number_format($budget, 0, ',', '.') . ' ' . $unit, number_format($plan, 0, ',', '.') . ' ' . $unit);

    if ($period === 0) {
        $add('NL5', oppm_words((string) ($c['forecast'] ?? '')) >= 15, 'Nêu rủi ro dự kiến và cách xử lý (ô Dự báo, ≥ 15 chữ)', oppm_words((string) ($c['forecast'] ?? '')) . ' chữ');
        $add('NL6', oppm_words((string) ($c['summary'] ?? '')) >= 20, 'Ô Tóm tắt nêu ý chính của kế hoạch (≥ 20 chữ)', oppm_words((string) ($c['summary'] ?? '')) . ' chữ');
    } else {
        $started = array_filter($tasks, static fn ($t) => ($t['status'] ?? 'NOT_STARTED') !== 'NOT_STARTED');
        $noActual = array_column(array_filter($started, static fn ($t) => $t['actualCost'] === null), 'code');
        $add('NL5', !$noActual, 'Ghi thực tế cho mọi việc đã bắt đầu', $noActual ? 'Thiếu: ' . implode(', ', $noActual) : '');
        $act = array_sum(array_map(static fn ($t) => (float) ($t['actualCost'] ?? 0), $tasks));
        if ($budget > 0) $add('NL5', $act <= $budget || oppm_words((string) ($c['forecast'] ?? '')) >= 20, 'Thực tế không vượt ngân sách, hoặc có giải trình trong ô Dự báo', number_format($act, 0, ',', '.') . ' ' . $unit);
        $add('NL6', oppm_words((string) ($c['summary'] ?? '')) >= 20, 'Tóm tắt kỳ này (≥ 20 chữ)', oppm_words((string) ($c['summary'] ?? '')) . ' chữ');
        $add('NL6', oppm_words((string) ($c['forecast'] ?? '')) >= 15, 'Dự báo kỳ tới (≥ 15 chữ)', oppm_words((string) ($c['forecast'] ?? '')) . ' chữ');
        $wrong = [];
        foreach ($tasks as $t) {
            $s = $t['status'] ?? 'NOT_STARTED';
            if ($t['end'] <= $period && !in_array($s, ['DONE', 'AT_RISK', 'LATE'], true)) $wrong[] = $t['code'] . ' (đã quá hạn tuần ' . $t['end'] . ')';
            elseif ($t['start'] > $period && $s !== 'NOT_STARTED' && $s !== 'DONE') $wrong[] = $t['code'] . ' (chưa đến tuần bắt đầu)';
            elseif (in_array($s, ['AT_RISK', 'LATE'], true) && trim((string) ($t['note'] ?? '')) === '') $wrong[] = $t['code'] . ' (vàng/đỏ cần ghi chú)';
        }
        $add('NL6', !$wrong, 'Màu trạng thái khớp lịch; việc vàng/đỏ có ghi chú', implode('; ', $wrong));
        if ($group && $taskStates !== null) {
            $noProof = array_column(array_filter($tasks, static fn ($t) => ($t['status'] ?? '') === 'DONE' && ($taskStates[$t['code']] ?? '') !== 'DA_DUYET'), 'code');
            $add('NL6', !$noProof, 'Việc báo "Xong" có kết quả đã nộp và được thành viên khác duyệt (sổ minh chứng)', $noProof ? 'Chưa duyệt: ' . implode(', ', $noProof) : '');
        }
    }

    $out = []; $sum = 0.0; $cnt = 0;
    foreach (OPPM_NL as $code => $name) {
        $list = $R[$code] ?? [];
        if (!$list) continue;
        $ratio = count(array_filter($list, static fn ($x) => $x['ok'])) / count($list);
        $level = $ratio >= 0.9 ? 4 : ($ratio >= 0.7 ? 3 : ($ratio >= 0.5 ? 2 : 1));
        $out[] = ['code' => $code, 'name' => $name, 'ratio' => round($ratio, 2), 'level' => $level, 'checks' => $list];
        $sum += $ratio; $cnt++;
    }
    return ['by' => 'he_thong', 'kind' => 'SHEET', 'period' => $period, 'score' => $cnt ? round($sum / $cnt * 10, 2) : 0.0, 'nl' => $out,
            'note' => 'Hệ thống chỉ kiểm tra phần đo được; giảng viên sẽ đánh giá nội dung và duyệt điểm.'];
}

/* ------------------------------------------------------------------ */
/* Vòng đời nhiệm vụ: giao → nhận → làm → nộp → kiểm tra → duyệt / sửa  */
/* ------------------------------------------------------------------ */

const OPPM_TASK_STATE = ['CHUA_GIAO' => 'Chưa giao', 'CHO_NHAN' => 'Chờ người A nhận', 'DANG_LAM' => 'Đang làm', 'CHO_DUYET' => 'Chờ kiểm tra',
                         'CAN_SUA' => 'Trả lại — cần sửa', 'DA_DUYET' => 'Đã duyệt'];

/** Trạng thái suy ra từ sổ nhiệm vụ: [state, lần nộp gần nhất, lần được duyệt, người nộp lần chờ kiểm tra]. */
function oppm_task_state(array $logs): array
{
    $state = 'CHUA_GIAO'; $attempt = 0; $approved = null; $pendingBy = null;
    foreach ($logs as $l) {
        switch ($l['Kind']) {
            // Phiếu đổi/giao người A → bắt đầu lại từ "chờ nhận"; bổ sung thông tin giao việc (tay) không đổi trạng thái.
            case 'ASSIGNED':  if (($l['Source'] ?? '') === 'SHEET' || $state === 'CHUA_GIAO') $state = 'CHO_NHAN'; break;
            case 'RECEIVED':  if ($state === 'CHO_NHAN') $state = 'DANG_LAM'; break;
            case 'SUBMITTED': $attempt = (int) $l['AttemptNo']; $state = 'CHO_DUYET'; $pendingBy = $l['ActorLearnerID']; break;
            case 'REVIEWED':  if ($l['Decision'] === 'APPROVED') { $state = 'DA_DUYET'; $approved = (int) $l['AttemptNo']; } else { $state = 'CAN_SUA'; } $pendingBy = null; break;
        }
    }
    return [$state, $attempt, $approved, $pendingBy];
}

/** Sổ nhiệm vụ của dự án theo mã việc (kèm trạng thái suy ra) và số thứ tự cuộc họp. */
function oppm_task_board(string $projectId, array $names): array
{
    $mt = db()->prepare('SELECT MeetingID, HeldAt FROM oppm_meetings WHERE ProjectID = :p ORDER BY HeldAt, CreatedAt');
    $mt->execute(['p' => $projectId]);
    $mno = []; $i = 0;
    foreach ($mt->fetchAll() as $m) $mno[$m['MeetingID']] = ['no' => ++$i, 'heldAt' => $m['HeldAt']];
    $ts = db()->prepare("SELECT * FROM oppm_tasks WHERE ProjectID = :p AND Status = 'ACTIVE' ORDER BY SortOrder");
    $ts->execute(['p' => $projectId]);
    $lg = db()->prepare('SELECT * FROM oppm_task_logs WHERE ProjectID = :p ORDER BY LogID');
    $lg->execute(['p' => $projectId]);
    $by = [];
    foreach ($lg->fetchAll() as $l) $by[$l['TaskID']][] = $l;
    $out = [];
    foreach ($ts->fetchAll() as $t) {
        $logs = $by[$t['TaskID']] ?? [];
        [$state, $attempt, $approved, $pendingBy] = oppm_task_state($logs);
        $out[] = ['taskId' => $t['TaskID'], 'code' => $t['Code'], 'title' => $t['Title'], 'owner' => $t['OwnerLearnerID'], 'ownerName' => $names[$t['OwnerLearnerID']] ?? '',
                  'state' => $state, 'stateLabel' => OPPM_TASK_STATE[$state], 'attempt' => $attempt, 'approvedAttempt' => $approved, 'pendingBy' => $pendingBy,
                  'logs' => array_map(static fn ($l) => ['id' => (int) $l['LogID'], 'kind' => $l['Kind'], 'attempt' => $l['AttemptNo'] !== null ? (int) $l['AttemptNo'] : null,
                      'actor' => $names[$l['ActorLearnerID']] ?? ($l['ActorLearnerID'] ? '(đã rời nhóm)' : ''), 'actorId' => $l['ActorLearnerID'], 'owner' => $names[$l['OwnerLearnerID']] ?? '',
                      'meeting' => $l['MeetingID'] && isset($mno[$l['MeetingID']]) ? $mno[$l['MeetingID']] : null, 'period' => $l['PeriodNo'] !== null ? (int) $l['PeriodNo'] : null,
                      'body' => $l['Body'], 'evidence' => $l['EvidenceJSON'] ? json_decode((string) $l['EvidenceJSON'], true) : [], 'percent' => $l['Percent'] !== null ? (int) $l['Percent'] : null,
                      'decision' => $l['Decision'], 'fixRequest' => $l['FixRequest'], 'dueAt' => $l['DueAt'], 'source' => $l['Source'], 'at' => $l['CreatedAt']], $logs)];
    }
    return $out;
}

/** Danh sách minh chứng [{url,label}] — chỉ nhận đường dẫn http(s). */
function oppm_clean_evidence($raw): array
{
    $out = [];
    foreach (array_slice((array) $raw, 0, 10) as $e) {
        $url = trim((string) (is_array($e) ? ($e['url'] ?? '') : $e));
        if (!preg_match('#^https?://\S+\.\S+#i', $url)) continue;
        $out[] = ['url' => mb_substr($url, 0, 500), 'label' => mb_substr(trim((string) (is_array($e) ? ($e['label'] ?? '') : '')), 0, 120)];
    }
    return $out;
}

/**
 * POST oppmTaskAction {token, cohortId, projectId, taskCode, kind, ...}
 *   ASSIGN  (bổ sung thông tin giao việc khi đang chờ nhận): meetingId?, dueAt?, body (yêu cầu, tiêu chí đạt)
 *   RECEIVE (người A xác nhận đã nhận): body (nhận thế nào), meetingId?
 *   WORK    (người A hoặc B — "tôi đã làm gì"): body ≥ 10 chữ, evidence[]
 *   SUBMIT  (người A nộp kết quả, lần n): body ≥ 10 chữ, evidence[] ≥ 1, percent (tự đánh giá)
 *   REVIEW  (thành viên KHÁC người nộp kiểm tra): decision APPROVED|REVISE, percent (mức đạt), body (đạt gì, chưa đạt gì), fixRequest + dueAt khi REVISE
 */
function action_oppm_task_action(array $params): void
{
    [$me, $cohort, $asg, $prj, $members] = oppm_project_ctx($params);
    if (!oppm_asg_open($asg)) { api_fail('Dự án đang đóng.'); return; }
    $q = db()->prepare("SELECT * FROM oppm_tasks WHERE ProjectID = :p AND Code = :c AND Status = 'ACTIVE'");
    $q->execute(['p' => $prj['ProjectID'], 'c' => (string) ($params['taskCode'] ?? '')]);
    $task = $q->fetch();
    if (!$task) { api_fail('Không tìm thấy nhiệm vụ trên phiếu đã lưu.'); return; }
    $l = db()->prepare('SELECT * FROM oppm_task_logs WHERE TaskID = :t ORDER BY LogID');
    $l->execute(['t' => $task['TaskID']]);
    [$state, $attempt, , $pendingBy] = oppm_task_state($l->fetchAll());
    $kind = (string) ($params['kind'] ?? '');
    $owner = (string) ($task['OwnerLearnerID'] ?? '');
    $isOwner = $owner === $me['learnerId'];
    $body = mb_substr(trim((string) ($params['body'] ?? '')), 0, 4000);
    $ev = oppm_clean_evidence($params['evidence'] ?? []);
    $pct = isset($params['percent']) && $params['percent'] !== '' ? max(0, min(100, (int) $params['percent'])) : null;
    $meeting = null;
    if (!empty($params['meetingId'])) {
        $m = db()->prepare('SELECT MeetingID FROM oppm_meetings WHERE MeetingID = :m AND ProjectID = :p');
        $m->execute(['m' => (string) $params['meetingId'], 'p' => $prj['ProjectID']]);
        $meeting = $m->fetchColumn() ?: null;
        if (!$meeting) { api_fail('Biên bản họp không thuộc dự án này.'); return; }
    }
    $due = oppm_dt_or_null($params['dueAt'] ?? '');
    $row = ['kind' => null, 'att' => null, 'dec' => null, 'fix' => null];
    switch ($kind) {
        case 'ASSIGN':
            if ($owner === '') { api_fail('Nhiệm vụ chưa có người chịu trách nhiệm (A) trên phiếu. Chọn người A và lưu phiếu trước.'); return; }
            if ($state !== 'CHO_NHAN') { api_fail('Chỉ bổ sung thông tin giao việc khi người A chưa nhận.'); return; }
            if (oppm_words($body) < 5 && !$meeting) { api_fail('Ghi yêu cầu, tiêu chí đạt (ít nhất 5 chữ) hoặc chọn biên bản họp đã giao việc.'); return; }
            $row['kind'] = 'ASSIGNED';
            break;
        case 'RECEIVE':
            if (!$isOwner) { api_fail('Chỉ người chịu trách nhiệm (A) xác nhận nhận việc.'); return; }
            if ($state !== 'CHO_NHAN') { api_fail('Việc này không ở trạng thái chờ nhận.'); return; }
            $row['kind'] = 'RECEIVED';
            break;
        case 'WORK':
            $helpers = [];
            foreach ((json_decode((string) (oppm_sheet_row((string) $prj['ProjectID'], (int) $asg['CurrentPeriod'])['ContentJSON'] ?? '{}'), true)['tasks'] ?? []) as $t) if ($t['code'] === $task['Code']) $helpers = $t['helpers'] ?? [];
            if (!$isOwner && !in_array($me['learnerId'], $helpers, true)) { api_fail('Chỉ người A hoặc người B của việc này ghi "tôi đã làm gì".'); return; }
            if (oppm_words($body) < 10) { api_fail('Ghi cụ thể bạn đã làm gì (ít nhất 10 chữ).'); return; }
            $row['kind'] = 'WORK';
            break;
        case 'SUBMIT':
            if (!$isOwner) { api_fail('Chỉ người chịu trách nhiệm (A) nộp kết quả.'); return; }
            if (!in_array($state, ['DANG_LAM', 'CAN_SUA'], true)) { api_fail($state === 'CHO_NHAN' ? 'Xác nhận nhận việc trước khi nộp.' : ($state === 'DA_DUYET' ? 'Việc đã được duyệt.' : 'Đang chờ kiểm tra lần nộp trước.')); return; }
            if (oppm_words($body) < 10) { api_fail('Mô tả kết quả nộp (ít nhất 10 chữ).'); return; }
            if (!$ev) { api_fail('Cần ít nhất một đường dẫn minh chứng (Google Drive, Docs, ảnh…).'); return; }
            $row['kind'] = 'SUBMITTED'; $row['att'] = $attempt + 1;
            break;
        case 'REVIEW':
            if ($state !== 'CHO_DUYET') { api_fail('Không có lần nộp nào đang chờ kiểm tra.'); return; }
            if ($asg['Mode'] !== 'GROUP') { api_fail('Dự án cá nhân do giảng viên kiểm tra.'); return; }
            if ($pendingBy === $me['learnerId']) { api_fail('Người nộp không tự kiểm tra kết quả của mình. Nhờ thành viên khác hoặc nhóm trưởng.'); return; }
            $dec = ($params['decision'] ?? '') === 'APPROVED' ? 'APPROVED' : (($params['decision'] ?? '') === 'REVISE' ? 'REVISE' : '');
            if ($dec === '') { api_fail('Chọn Duyệt hoặc Trả lại cần sửa.'); return; }
            if ($pct === null) { api_fail('Ghi mức đạt (%).'); return; }
            if (oppm_words($body) < 10) { api_fail('Nhận xét đạt gì, chưa đạt gì (ít nhất 10 chữ).'); return; }
            $fix = mb_substr(trim((string) ($params['fixRequest'] ?? '')), 0, 3000);
            if ($dec === 'REVISE' && (oppm_words($fix) < 5 || !$due)) { api_fail('Trả lại cần ghi yêu cầu sửa (ít nhất 5 chữ) và hạn sửa.'); return; }
            $row['kind'] = 'REVIEWED'; $row['att'] = $attempt; $row['dec'] = $dec; $row['fix'] = $dec === 'REVISE' ? $fix : null;
            break;
        default:
            api_fail('Thao tác không hợp lệ.'); return;
    }
    db()->prepare('INSERT INTO oppm_task_logs (TaskID, ProjectID, Kind, AttemptNo, ActorLearnerID, OwnerLearnerID, MeetingID, PeriodNo, Body, EvidenceJSON, Percent, Decision, FixRequest, DueAt) ' .
                  'VALUES (:t, :p, :k, :a, :by, :o, :m, :n, :b, :e, :pc, :d, :f, :due)')
        ->execute(['t' => $task['TaskID'], 'p' => $prj['ProjectID'], 'k' => $row['kind'], 'a' => $row['att'], 'by' => $me['learnerId'], 'o' => $owner ?: null, 'm' => $meeting,
                   'n' => (int) $asg['CurrentPeriod'], 'b' => $body !== '' ? $body : null, 'e' => $ev ? oppm_json($ev) : null, 'pc' => $pct, 'd' => $row['dec'], 'f' => $row['fix'], 'due' => $due]);
    $verb = ['ASSIGNED' => 'assigned', 'RECEIVED' => 'received', 'WORK' => 'worked', 'SUBMITTED' => 'submitted', 'REVIEWED' => 'reviewed'][$row['kind']];
    oppm_log((string) $cohort['CohortID'], $me['learnerId'], $verb, 'task', (string) $task['Code'],
             ['attempt' => $row['att'], 'decision' => $row['dec'], 'percent' => $pct, 'evidence' => count($ev), 'words' => oppm_words($body), 'meeting' => $meeting !== null],
             null, (string) $prj['ProjectID'], (int) $asg['CurrentPeriod']);
    api_ok(['task' => array_values(array_filter(oppm_task_board((string) $prj['ProjectID'], array_column($members, 'name', 'learnerId')), static fn ($x) => $x['code'] === $task['Code']))[0] ?? null]);
}

/* ------------------------------------------------------------------ */
/* Biến cố, họp nhóm, tự học                                            */
/* ------------------------------------------------------------------ */

/** POST oppmRespondEvent {token, cohortId, projectId, eventId, response, actions} */
function action_oppm_respond_event(array $params): void
{
    [$me, $cohort, $asg, $prj] = oppm_project_ctx($params);
    $st = db()->prepare('SELECT * FROM oppm_events WHERE EventID = :e AND ProjectID = :p');
    $st->execute(['e' => (string) ($params['eventId'] ?? ''), 'p' => $prj['ProjectID']]);
    $ev = $st->fetch();
    if (!$ev) { api_fail('Không tìm thấy biến cố.'); return; }
    if (!oppm_asg_open($asg)) { api_fail('Dự án đang đóng.'); return; }
    $text = mb_substr(trim((string) ($params['response'] ?? '')), 0, 3000);
    if (oppm_words($text) < 10) { api_fail('Viết cách nhóm xử lý biến cố (ít nhất 10 chữ).'); return; }
    $actions = array_values(array_intersect((array) ($params['actions'] ?? []), ['phan_lai_viec', 'doi_lich', 'dieu_chinh_chi_phi', 'them_viec', 'bao_giang_vien', 'khac']));
    db()->prepare('UPDATE oppm_events SET RespondedAt = NOW(), RespondedBy = :by, ResponseJSON = :j WHERE EventID = :e')
        ->execute(['by' => $me['learnerId'], 'j' => oppm_json(['text' => $text, 'actions' => $actions, 'period' => (int) $asg['CurrentPeriod']]), 'e' => $ev['EventID']]);
    oppm_log((string) $cohort['CohortID'], $me['learnerId'], 'responded', 'event', (string) $ev['EventCode'],
             ['words' => oppm_words($text), 'actions' => $actions, 'hoursAfterRelease' => round((time() - strtotime((string) $ev['ReleasedAt'])) / 3600, 1)],
             null, (string) $prj['ProjectID'], (int) $asg['CurrentPeriod']);
    api_ok(['responded' => true]);
}

/** POST oppmSaveMeeting {token, cohortId, projectId, meetingId?, heldAt, mode, minutes{muc_tieu,noi_dung,quyet_dinh,phan_cong}, attendance[{learnerId,status,contributions}]} */
function action_oppm_save_meeting(array $params): void
{
    [$me, $cohort, $asg, $prj, $members] = oppm_project_ctx($params);
    if ($asg['Mode'] !== 'GROUP') { api_fail('Biên bản họp chỉ dùng cho dự án nhóm.'); return; }
    if (!oppm_asg_open($asg)) { api_fail('Dự án đang đóng.'); return; }
    $t = strtotime(str_replace('T', ' ', (string) ($params['heldAt'] ?? '')));
    if (!$t || $t > time() + 3600) { api_fail('Thời điểm họp không hợp lệ (không ghi trước buổi họp).'); return; }
    $m = (array) ($params['minutes'] ?? []);
    $min = [];
    foreach (['muc_tieu', 'noi_dung', 'quyet_dinh', 'phan_cong'] as $k) $min[$k] = mb_substr(trim((string) ($m[$k] ?? '')), 0, 4000);
    if (oppm_words($min['noi_dung'] . ' ' . $min['quyet_dinh']) < 15) { api_fail('Biên bản cần ghi nội dung và quyết định (ít nhất 15 chữ).'); return; }
    $att = [];
    foreach ((array) ($params['attendance'] ?? []) as $a) {
        $lid = (string) ($a['learnerId'] ?? '');
        if (!in_array($lid, array_column($members, 'learnerId'), true)) continue;
        $att[$lid] = ['status' => in_array($a['status'] ?? '', ['PRESENT', 'LATE', 'ABSENT_EXCUSED', 'ABSENT'], true) ? $a['status'] : 'ABSENT',
                      'contributions' => max(0, min(50, (int) ($a['contributions'] ?? 0)))];
    }
    foreach ($members as $mb) $att[$mb['learnerId']] = $att[$mb['learnerId']] ?? ['status' => 'ABSENT', 'contributions' => 0];
    $mid = (string) ($params['meetingId'] ?? '');
    if ($mid !== '') {
        $q = db()->prepare('SELECT * FROM oppm_meetings WHERE MeetingID = :m AND ProjectID = :p');
        $q->execute(['m' => $mid, 'p' => $prj['ProjectID']]);
        $old = $q->fetch();
        if (!$old) { api_fail('Không tìm thấy biên bản.'); return; }
        if ($old['RecordedBy'] !== $me['learnerId']) { api_fail('Chỉ người ghi biên bản được sửa.'); return; }
        if (strtotime((string) $old['CreatedAt']) < time() - 48 * 3600) { api_fail('Biên bản chỉ sửa được trong 48 giờ sau khi ghi.'); return; }
    }
    db_transaction(static function (PDO $pdo) use (&$mid, $prj, $asg, $t, $params, $min, $me, $att): void {
        $mode = ($params['mode'] ?? '') === 'ONLINE' ? 'ONLINE' : 'OFFLINE';
        if ($mid === '') {
            $mid = new_id('OMT');
            $pdo->prepare('INSERT INTO oppm_meetings (MeetingID, ProjectID, PeriodNo, HeldAt, Mode, MinutesJSON, RecordedBy) VALUES (:id, :p, :n, :h, :m, :j, :by)')
                ->execute(['id' => $mid, 'p' => $prj['ProjectID'], 'n' => (int) $asg['CurrentPeriod'], 'h' => date('Y-m-d H:i:s', $t), 'm' => $mode, 'j' => oppm_json($min), 'by' => $me['learnerId']]);
        } else {
            $pdo->prepare('UPDATE oppm_meetings SET HeldAt = :h, Mode = :m, MinutesJSON = :j WHERE MeetingID = :id')
                ->execute(['h' => date('Y-m-d H:i:s', $t), 'm' => $mode, 'j' => oppm_json($min), 'id' => $mid]);
        }
        foreach ($att as $lid => $a) {
            $pdo->prepare('INSERT INTO oppm_meeting_attendance (MeetingID, LearnerID, Status, Contributions, ConfirmedAt) VALUES (:m, :l, :s, :c, :cf) ' .
                          'ON DUPLICATE KEY UPDATE Status = VALUES(Status), Contributions = VALUES(Contributions), ConfirmedAt = IF(LearnerID = :me2, NOW(), NULL)')
                ->execute(['m' => $mid, 'l' => $lid, 's' => $a['status'], 'c' => $a['contributions'], 'cf' => $lid === $me['learnerId'] ? date('Y-m-d H:i:s') : null, 'me2' => $me['learnerId']]);
        }
    });
    oppm_log((string) $cohort['CohortID'], $me['learnerId'], ($params['meetingId'] ?? '') === '' ? 'created' : 'edited', 'meeting', $mid,
             ['words' => oppm_words(implode(' ', $min)), 'present' => count(array_filter($att, static fn ($a) => in_array($a['status'], ['PRESENT', 'LATE'], true)))],
             null, (string) $prj['ProjectID'], (int) $asg['CurrentPeriod']);
    api_ok(['meetingId' => $mid]);
}

/** POST oppmConfirmMeeting {token, cohortId, projectId, meetingId} — thành viên xác nhận biên bản đúng. */
function action_oppm_confirm_meeting(array $params): void
{
    [$me, $cohort, $asg, $prj] = oppm_project_ctx($params);
    $u = db()->prepare('UPDATE oppm_meeting_attendance a JOIN oppm_meetings m ON m.MeetingID = a.MeetingID SET a.ConfirmedAt = NOW() ' .
                       'WHERE a.MeetingID = :m AND m.ProjectID = :p AND a.LearnerID = :l');
    $u->execute(['m' => (string) ($params['meetingId'] ?? ''), 'p' => $prj['ProjectID'], 'l' => $me['learnerId']]);
    if ($u->rowCount() === 0) { api_fail('Không tìm thấy biên bản có tên bạn.'); return; }
    oppm_log((string) $cohort['CohortID'], $me['learnerId'], 'confirmed', 'meeting', (string) $params['meetingId'], null, null, (string) $prj['ProjectID'], (int) $asg['CurrentPeriod']);
    api_ok(['confirmed' => true]);
}

/** POST oppmSaveStudy {token, cohortId, projectId, kind: PLAN|LOG, week, minutes, goal | sourceTitle, sourceUrl, craap{c,r,a1,a2,p}, learned, taskCode} */
function action_oppm_save_study(array $params): void
{
    [$me, $cohort, $asg, $prj, , $scn] = oppm_project_ctx($params);
    $kind = ($params['kind'] ?? '') === 'PLAN' ? 'PLAN' : 'LOG';
    $week = max(1, min(oppm_weeks($asg, $scn), (int) ($params['week'] ?? 1)));
    $minutes = max(0, min(3000, (int) ($params['minutes'] ?? 0)));
    if ($minutes < 5) { api_fail('Số phút tối thiểu là 5.'); return; }
    $row = ['id' => new_id('OST'), 'a' => $asg['AssignmentID'], 'l' => $me['learnerId'], 'k' => $kind, 'w' => $week, 'm' => $minutes,
            'g' => null, 'st' => null, 'su' => null, 'cr' => null, 'le' => null, 't' => null];
    if ($kind === 'PLAN') {
        $row['g'] = mb_substr(trim((string) ($params['goal'] ?? '')), 0, 500);
        if (oppm_words((string) $row['g']) < 5) { api_fail('Ghi mục tiêu học tuần này (ít nhất 5 chữ).'); return; }
        db()->prepare("DELETE FROM oppm_self_study WHERE AssignmentID = :a AND LearnerID = :l AND Kind = 'PLAN' AND WeekNo = :w")
            ->execute(['a' => $asg['AssignmentID'], 'l' => $me['learnerId'], 'w' => $week]);
    } else {
        $row['st'] = mb_substr(trim((string) ($params['sourceTitle'] ?? '')), 0, 300);
        $url = trim((string) ($params['sourceUrl'] ?? ''));
        $row['su'] = preg_match('#^https?://\S+$#i', $url) ? mb_substr($url, 0, 500) : null;
        $row['le'] = mb_substr(trim((string) ($params['learned'] ?? '')), 0, 3000);
        if ($row['st'] === '' || oppm_words((string) $row['le']) < 15) { api_fail('Ghi tên tài liệu và điều học được (ít nhất 15 chữ).'); return; }
        $cr = (array) ($params['craap'] ?? []);
        $cc = [];
        foreach (['c', 'r', 'a1', 'a2', 'p'] as $k) if (isset($cr[$k]) && in_array((int) $cr[$k], [1, 2, 3], true)) $cc[$k] = (int) $cr[$k];
        $row['cr'] = $cc ? oppm_json($cc) : null;
        $code = (string) ($params['taskCode'] ?? '');
        if ($code !== '') {
            $q = db()->prepare("SELECT TaskID FROM oppm_tasks WHERE ProjectID = :p AND Code = :c AND Status = 'ACTIVE'");
            $q->execute(['p' => $prj['ProjectID'], 'c' => $code]);
            $row['t'] = $q->fetchColumn() ?: null;
        }
    }
    db()->prepare('INSERT INTO oppm_self_study (StudyID, AssignmentID, LearnerID, Kind, WeekNo, Minutes, Goal, SourceTitle, SourceURL, CraapJSON, Learned, TaskID) ' .
                  'VALUES (:id, :a, :l, :k, :w, :m, :g, :st, :su, :cr, :le, :t)')->execute($row);
    oppm_log((string) $cohort['CohortID'], $me['learnerId'], $kind === 'PLAN' ? 'planned' : 'studied', 'study', $row['id'],
             ['week' => $week, 'minutes' => $minutes, 'craap' => $row['cr'] !== null], $kind === 'LOG' ? $minutes * 60 : null, (string) $prj['ProjectID'], (int) $asg['CurrentPeriod']);
    api_ok(['studyId' => $row['id']]);
}

/* ------------------------------------------------------------------ */
/* Giảng viên: nhóm, giao tình huống, mở kỳ, xem dự án                  */
/* ------------------------------------------------------------------ */

/** Người học cho SV đã ghi danh lớp gốc (tạo nếu chưa có, thêm vào lớp OPPM). */
function oppm_ensure_learner_sv(array $cohort, string $mssv): ?string
{
    $st = db()->prepare("SELECT s.* FROM students s JOIN enrollments e ON e.StudentID = s.StudentID WHERE s.MSSV = :m AND e.ClassID = :c AND e.Status = 'ACTIVE' LIMIT 1");
    $st->execute(['m' => trim($mssv), 'c' => $cohort['ClassID']]);
    $s = $st->fetch();
    if (!$s) return null;
    $q = db()->prepare("SELECT LearnerID FROM oppm_learners WHERE Source = 'SV' AND RefID = :r");
    $q->execute(['r' => $s['StudentID']]);
    $lid = (string) ($q->fetchColumn() ?: '');
    if ($lid === '') {
        $lid = new_id('LRN');
        db()->prepare("INSERT INTO oppm_learners (LearnerID, Source, RefID, DisplayName, Level) VALUES (:id, 'SV', :r, :n, :lv)")
            ->execute(['id' => $lid, 'r' => $s['StudentID'], 'n' => $s['FullName'], 'lv' => $cohort['Level']]);
    }
    db()->prepare("INSERT INTO oppm_cohort_members (CohortID, LearnerID) VALUES (:c, :l) ON DUPLICATE KEY UPDATE Status = 'ACTIVE'")
        ->execute(['c' => $cohort['CohortID'], 'l' => $lid]);
    return $lid;
}

/** GET oppmGvTeams {token, cohortId} — nhóm hiện có, SV chưa có nhóm, nhóm ở trang điểm (student_groups). */
function action_oppm_gv_teams(array $params): void
{
    $me = oppm_teacher($params);
    $c = oppm_teacher_cohort($me, (string) ($params['cohortId'] ?? ''));
    $teams = db()->prepare("SELECT * FROM oppm_teams WHERE CohortID = :c AND Status = 'ACTIVE' ORDER BY Name");
    $teams->execute(['c' => $c['CohortID']]);
    $out = []; $inTeam = [];
    foreach ($teams->fetchAll() as $t) {
        $m = oppm_project_members(['TeamID' => $t['TeamID']]);
        foreach ($m as $x) $inTeam[$x['mssv']] = 1;
        $out[] = ['teamId' => $t['TeamID'], 'name' => $t['Name'], 'members' => $m, 'fromGroup' => $t['SourceGroupID'] !== null];
    }
    $r = db()->prepare("SELECT s.MSSV, s.FullName FROM enrollments e JOIN students s ON s.StudentID = e.StudentID WHERE e.ClassID = :c AND e.Status = 'ACTIVE' ORDER BY s.MSSV");
    $r->execute(['c' => $c['ClassID']]);
    $free = array_values(array_filter($r->fetchAll(), static fn ($s) => !isset($inTeam[$s['MSSV']])));
    $groups = 0;
    if (function_exists('archive_has_clo_tables') ? archive_has_clo_tables() : true) {
        $g = db()->prepare('SELECT COUNT(*) FROM student_groups WHERE ClassID = :c');
        $g->execute(['c' => $c['ClassID']]);
        $groups = (int) $g->fetchColumn();
    }
    api_ok(['teams' => $out, 'unassigned' => array_map(static fn ($s) => ['mssv' => $s['MSSV'], 'name' => $s['FullName']], $free), 'studentGroups' => $groups]);
}

/**
 * POST oppmGvSaveTeams {token, cohortId, teams:[{name, leader: mssv, members:[mssv]}], fromGroups?: true}
 * Thay toàn bộ cách chia nhóm của lớp OPPM. Nhóm đã có dự án thì giữ (đổi thành viên được), nhóm không còn trong danh sách
 * và chưa có dự án thì xoá. fromGroups: lấy nguyên nhóm ở trang điểm (student_groups) của lớp gốc.
 */
function action_oppm_gv_save_teams(array $params): void
{
    $me = oppm_teacher($params);
    $c = oppm_teacher_cohort($me, (string) ($params['cohortId'] ?? ''));
    $spec = [];
    if (!empty($params['fromGroups'])) {
        $g = db()->prepare('SELECT g.GroupID, g.Name, s.MSSV FROM student_groups g JOIN student_group_members m ON m.GroupID = g.GroupID ' .
                           'JOIN students s ON s.StudentID = m.StudentID WHERE g.ClassID = :c ORDER BY g.SortOrder, g.Name, s.MSSV');
        $g->execute(['c' => $c['ClassID']]);
        foreach ($g->fetchAll() as $r) {
            $spec[$r['Name']] = $spec[$r['Name']] ?? ['name' => $r['Name'], 'groupId' => $r['GroupID'], 'leader' => $r['MSSV'], 'members' => []];
            $spec[$r['Name']]['members'][] = $r['MSSV'];
        }
        if (!$spec) { api_fail('Lớp gốc chưa chia nhóm ở trang Nhập điểm & CLO. Nhập nhóm trực tiếp ở đây.'); return; }
    } else {
        foreach ((array) ($params['teams'] ?? []) as $t) {
            $name = mb_substr(trim((string) ($t['name'] ?? '')), 0, 60);
            if ($name === '') continue;
            $mem = array_values(array_unique(array_filter(array_map(static fn ($x) => trim((string) $x), (array) ($t['members'] ?? [])))));
            $spec[$name] = ['name' => $name, 'groupId' => null, 'leader' => trim((string) ($t['leader'] ?? ($mem[0] ?? ''))), 'members' => $mem];
        }
    }
    $seen = []; $unknown = []; $dup = [];
    foreach ($spec as $t) foreach ($t['members'] as $m) { if (isset($seen[$m])) $dup[] = $m; $seen[$m] = 1; }
    if ($dup) { api_fail('MSSV có ở hai nhóm: ' . implode(', ', array_unique($dup)) . '.'); return; }
    $res = db_transaction(static function (PDO $pdo) use ($spec, $c, &$unknown): array {
        $keep = [];
        foreach ($spec as $t) {
            $q = $pdo->prepare('SELECT TeamID FROM oppm_teams WHERE CohortID = :c AND Name = :n');
            $q->execute(['c' => $c['CohortID'], 'n' => $t['name']]);
            $tid = (string) ($q->fetchColumn() ?: '');
            if ($tid === '') {
                $tid = new_id('OTM');
                $pdo->prepare('INSERT INTO oppm_teams (TeamID, CohortID, SourceGroupID, Name) VALUES (:id, :c, :g, :n)')
                    ->execute(['id' => $tid, 'c' => $c['CohortID'], 'g' => $t['groupId'], 'n' => $t['name']]);
            } else {
                $pdo->prepare("UPDATE oppm_teams SET Status = 'ACTIVE', SourceGroupID = COALESCE(:g, SourceGroupID) WHERE TeamID = :id")->execute(['g' => $t['groupId'], 'id' => $tid]);
            }
            $keep[] = $tid;
            $pdo->prepare('DELETE FROM oppm_team_members WHERE TeamID = :t')->execute(['t' => $tid]);
            foreach ($t['members'] as $mssv) {
                $lid = oppm_ensure_learner_sv($c, $mssv);
                if (!$lid) { $unknown[] = $mssv; continue; }
                $pdo->prepare('INSERT INTO oppm_team_members (TeamID, LearnerID, Role) VALUES (:t, :l, :r)')
                    ->execute(['t' => $tid, 'l' => $lid, 'r' => $mssv === $t['leader'] ? 'LEADER' : 'MEMBER']);
            }
        }
        $q = $pdo->prepare("SELECT t.TeamID, (SELECT COUNT(*) FROM oppm_projects p WHERE p.TeamID = t.TeamID) n FROM oppm_teams t WHERE t.CohortID = :c");
        $q->execute(['c' => $c['CohortID']]);
        $removed = 0; $hidden = 0;
        foreach ($q->fetchAll() as $r) {
            if (in_array($r['TeamID'], $keep, true)) continue;
            if ((int) $r['n'] > 0) { $pdo->prepare("UPDATE oppm_teams SET Status = 'INACTIVE' WHERE TeamID = :t")->execute(['t' => $r['TeamID']]); $pdo->prepare('DELETE FROM oppm_team_members WHERE TeamID = :t')->execute(['t' => $r['TeamID']]); $hidden++; }
            else { $pdo->prepare('DELETE FROM oppm_team_members WHERE TeamID = :t')->execute(['t' => $r['TeamID']]); $pdo->prepare('DELETE FROM oppm_teams WHERE TeamID = :t')->execute(['t' => $r['TeamID']]); $removed++; }
        }
        return ['teams' => count($keep), 'removed' => $removed, 'hidden' => $hidden];
    });
    log_audit($me['userId'], $me['role'], 'oppmGvSaveTeams', 'oppm_cohort', (string) $c['CohortID'], $res + ['unknown' => $unknown]);
    api_ok($res + ['unknown' => $unknown]);
}

/** GET oppmGvScenarios {token, cohortId} — tình huống cùng cấp học + bài giao của lớp. */
function action_oppm_gv_scenarios(array $params): void
{
    $me = oppm_teacher($params);
    $c = oppm_teacher_cohort($me, (string) ($params['cohortId'] ?? ''));
    $s = db()->prepare("SELECT * FROM oppm_scenarios WHERE Level = :lv AND Status = 'ACTIVE' ORDER BY Code");
    $s->execute(['lv' => $c['Level']]);
    $scn = array_map(static fn ($r) => ['scenarioId' => $r['ScenarioID'], 'code' => $r['Code'], 'title' => $r['Title'], 'brief' => json_decode((string) $r['BriefJSON'], true),
                                        'events' => json_decode((string) ($r['EventsJSON'] ?? '[]'), true)], $s->fetchAll());
    $a = db()->prepare("SELECT a.*, s.Title AS ScnTitle, (SELECT COUNT(*) FROM oppm_projects p WHERE p.AssignmentID = a.AssignmentID) Projects FROM oppm_assignments a " .
                       "JOIN oppm_scenarios s ON s.ScenarioID = a.ScenarioID WHERE a.CohortID = :c ORDER BY a.CreatedAt");
    $a->execute(['c' => $c['CohortID']]);
    $asg = array_map(static fn ($r) => ['assignmentId' => $r['AssignmentID'], 'title' => $r['Title'], 'scenarioId' => $r['ScenarioID'], 'scenario' => $r['ScnTitle'],
        'mode' => $r['Mode'], 'periodCount' => (int) $r['PeriodCount'], 'period' => (int) $r['CurrentPeriod'], 'status' => $r['Status'], 'peerOpen' => (int) ($r['PeerOpen'] ?? 0) === 1,
        'openAt' => $r['OpenAt'], 'closeAt' => $r['CloseAt'], 'projects' => (int) $r['Projects']], $a->fetchAll());
    api_ok(['scenarios' => $scn, 'assignments' => $asg]);
}

/** POST oppmGvSaveAssignment {token, cohortId, assignmentId?, scenarioId, mode, title, periodCount, openAt, closeAt, status} */
function action_oppm_gv_save_assignment(array $params): void
{
    $me = oppm_teacher($params);
    $c = oppm_teacher_cohort($me, (string) ($params['cohortId'] ?? ''));
    $scn = oppm_scenario((string) ($params['scenarioId'] ?? ''));
    $mode = in_array($params['mode'] ?? '', ['GROUP', 'INDIVIDUAL_PRE', 'INDIVIDUAL_POST', 'INDIVIDUAL'], true) ? $params['mode'] : 'GROUP';
    $title = mb_substr(trim((string) ($params['title'] ?? '')), 0, 200) ?: $scn['Title'];
    $periods = max(1, min(12, (int) ($params['periodCount'] ?? ($scn['brief']['so_tuan'] ?? 4))));
    $status = in_array($params['status'] ?? '', ['DRAFT', 'OPEN', 'CLOSED', 'HIDDEN'], true) ? $params['status'] : 'OPEN';
    $rub = db()->prepare("SELECT RubricID FROM oppm_rubrics WHERE Level = :lv AND Status = 'ACTIVE' ORDER BY CreatedAt LIMIT 1");
    $rub->execute(['lv' => $c['Level']]);
    $rubricId = $rub->fetchColumn();
    if (!$rubricId) { api_fail('Chưa có thang đánh giá. Quản trị bấm Nạp dữ liệu mẫu.'); return; }
    $args = ['s' => $scn['ScenarioID'], 'm' => $mode, 't' => $title, 'pc' => $periods, 'o' => oppm_dt_or_null($params['openAt'] ?? ''), 'cl' => oppm_dt_or_null($params['closeAt'] ?? ''), 'st' => $status];
    $id = (string) ($params['assignmentId'] ?? '');
    if ($id !== '') {
        $a = oppm_assignment($id);
        if ((string) $a['CohortID'] !== (string) $c['CohortID']) { api_fail('Không tìm thấy dự án được giao.'); return; }
        $q = db()->prepare('SELECT COUNT(*) FROM oppm_projects WHERE AssignmentID = :a');
        $q->execute(['a' => $id]);
        if ((int) $q->fetchColumn() > 0 && ($a['ScenarioID'] !== $scn['ScenarioID'] || $a['Mode'] !== $mode)) { api_fail('Đã có nhóm làm dự án này: không đổi được tình huống hay chế độ.'); return; }
        if ($periods < (int) $a['CurrentPeriod']) { api_fail('Số kỳ không được nhỏ hơn kỳ đang mở (' . $a['CurrentPeriod'] . ').'); return; }
        db()->prepare('UPDATE oppm_assignments SET ScenarioID = :s, Mode = :m, Title = :t, PeriodCount = :pc, OpenAt = :o, CloseAt = :cl, Status = :st WHERE AssignmentID = :id')->execute($args + ['id' => $id]);
    } else {
        $id = new_id('OAS');
        db()->prepare('INSERT INTO oppm_assignments (AssignmentID, CohortID, ScenarioID, RubricID, Mode, Title, PeriodCount, OpenAt, CloseAt, Status, CreatedBy, WeightsJSON) ' .
                      'VALUES (:id, :c, :s, :r, :m, :t, :pc, :o, :cl, :st, :by, :w)')
            ->execute($args + ['id' => $id, 'c' => $c['CohortID'], 'r' => $rubricId, 'by' => $me['userId'],
                       'w' => oppm_json(['group' => 35, 'individual' => 20, 'basic' => 15, 'skill' => 15, 'attitude' => 15, 'peer_min' => 0.8, 'peer_max' => 1.1])]);
    }
    log_audit($me['userId'], $me['role'], 'oppmGvSaveAssignment', 'oppm_assignment', $id, ['mode' => $mode, 'status' => $status, 'scenario' => $scn['Code']]);
    api_ok(['assignmentId' => $id]);
}

function oppm_teacher_assignment(array $me, string $id): array
{
    $a = oppm_assignment($id);
    oppm_teacher_cohort($me, (string) $a['CohortID']);
    return $a;
}

/** POST oppmGvAdvance {token, assignmentId, period} — mở kỳ báo cáo; phát biến cố của kỳ cho mọi dự án. */
function action_oppm_gv_advance(array $params): void
{
    $me = oppm_teacher($params);
    $a = oppm_teacher_assignment($me, (string) ($params['assignmentId'] ?? ''));
    $p = (int) ($params['period'] ?? -1);
    if ($p < 0 || $p > (int) $a['PeriodCount']) { api_fail('Kỳ phải từ 0 đến ' . $a['PeriodCount'] . '.'); return; }
    $countEv = static function () use ($a): int {
        $q = db()->prepare('SELECT COUNT(*) FROM oppm_events e JOIN oppm_projects p ON p.ProjectID = e.ProjectID WHERE p.AssignmentID = :a');
        $q->execute(['a' => $a['AssignmentID']]);
        return (int) $q->fetchColumn();
    };
    $before = $countEv();
    db()->prepare('UPDATE oppm_assignments SET CurrentPeriod = :p WHERE AssignmentID = :a')->execute(['p' => $p, 'a' => $a['AssignmentID']]);
    db()->prepare('UPDATE oppm_projects SET CurrentPeriod = :p WHERE AssignmentID = :a')->execute(['p' => $p, 'a' => $a['AssignmentID']]);
    $a['CurrentPeriod'] = $p;
    // Dự án nhóm: tạo sẵn cho mọi nhóm để biến cố tới đủ các nhóm
    if ($a['Mode'] === 'GROUP') {
        $t = db()->prepare("SELECT TeamID FROM oppm_teams WHERE CohortID = :c AND Status = 'ACTIVE'");
        $t->execute(['c' => $a['CohortID']]);
        foreach ($t->fetchAll(PDO::FETCH_COLUMN) as $tid) {
            $q = db()->prepare('SELECT 1 FROM oppm_projects WHERE AssignmentID = :a AND TeamID = :t');
            $q->execute(['a' => $a['AssignmentID'], 't' => $tid]);
            if (!$q->fetch()) oppm_project_create($a, (string) $tid, null);
        }
    }
    $prj = db()->prepare('SELECT * FROM oppm_projects WHERE AssignmentID = :a');
    $prj->execute(['a' => $a['AssignmentID']]);
    foreach ($prj->fetchAll() as $x) oppm_release_events($x, $a);
    $released = $countEv() - $before;   // gồm cả biến cố phát khi vừa tạo dự án cho nhóm
    log_audit($me['userId'], $me['role'], 'oppmGvAdvance', 'oppm_assignment', (string) $a['AssignmentID'], ['period' => $p, 'eventsReleased' => $released]);
    api_ok(['period' => $p, 'eventsReleased' => $released]);
}

/** GET oppmGvProjects {token, assignmentId} — các dự án: phiếu từng kỳ, biến cố, họp, tự học, hoạt động. */
function action_oppm_gv_projects(array $params): void
{
    $me = oppm_teacher($params);
    $a = oppm_teacher_assignment($me, (string) ($params['assignmentId'] ?? ''));
    $prj = db()->prepare("SELECT p.*, t.Name AS TeamName, l.DisplayName FROM oppm_projects p LEFT JOIN oppm_teams t ON t.TeamID = p.TeamID " .
                         "LEFT JOIN oppm_learners l ON l.LearnerID = p.LearnerID WHERE p.AssignmentID = :a ORDER BY t.Name, l.DisplayName");
    $prj->execute(['a' => $a['AssignmentID']]);
    $out = [];
    foreach ($prj->fetchAll() as $p) {
        $pid = (string) $p['ProjectID'];
        $sh = db()->prepare('SELECT PeriodNo, Status, SysScore, FinalScore, UpdatedAt FROM oppm_sheets WHERE ProjectID = :p ORDER BY PeriodNo');
        $sh->execute(['p' => $pid]);
        $q = static function (string $sql) use ($pid): array { $s = db()->prepare($sql); $s->execute(['p' => $pid]); return $s->fetch() ?: []; };
        $ev = $q('SELECT COUNT(*) n, SUM(RespondedAt IS NOT NULL) done FROM oppm_events WHERE ProjectID = :p');
        $mt = $q('SELECT COUNT(*) n FROM oppm_meetings WHERE ProjectID = :p');
        $ac = $q('SELECT COUNT(*) n, MAX(CreatedAt) last FROM oppm_activity WHERE ProjectID = :p');
        $members = oppm_project_members($p);
        $ids = array_column($members, 'learnerId');
        $study = 0;
        if ($ids) {
            $s = db()->prepare("SELECT COALESCE(SUM(Minutes),0) FROM oppm_self_study WHERE AssignmentID = ? AND Kind = 'LOG' AND LearnerID IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
            $s->execute(array_merge([$a['AssignmentID']], $ids));
            $study = (int) $s->fetchColumn();
        }
        $out[] = ['projectId' => $pid, 'name' => $p['TeamName'] ?? $p['DisplayName'], 'members' => count($members),
                  'sheets' => array_map(static fn ($r) => ['period' => (int) $r['PeriodNo'], 'status' => $r['Status'], 'sysScore' => $r['SysScore'] !== null ? (float) $r['SysScore'] : null,
                                                           'finalScore' => $r['FinalScore'] !== null ? (float) $r['FinalScore'] : null, 'updatedAt' => $r['UpdatedAt']], $sh->fetchAll()),
                  'events' => (int) ($ev['n'] ?? 0), 'eventsDone' => (int) ($ev['done'] ?? 0), 'meetings' => (int) ($mt['n'] ?? 0),
                  'studyMinutes' => $study, 'activities' => (int) ($ac['n'] ?? 0), 'lastActivity' => $ac['last'] ?? null];
    }
    api_ok(['assignment' => ['assignmentId' => $a['AssignmentID'], 'title' => $a['Title'], 'mode' => $a['Mode'], 'period' => (int) $a['CurrentPeriod'], 'periodCount' => (int) $a['PeriodCount']],
            'projects' => $out]);
}

/** GET oppmGvProject {token, projectId} — giảng viên xem toàn bộ một dự án (ghi audit_log). */
function action_oppm_gv_project(array $params): void
{
    $me = oppm_teacher($params);
    $st = db()->prepare('SELECT * FROM oppm_projects WHERE ProjectID = :p');
    $st->execute(['p' => (string) ($params['projectId'] ?? '')]);
    $prj = $st->fetch();
    if (!$prj) { api_fail('Không tìm thấy dự án.'); return; }
    $a = oppm_teacher_assignment($me, (string) $prj['AssignmentID']);
    log_audit($me['userId'], $me['role'], 'oppmGvProject', 'oppm_project', (string) $prj['ProjectID'], null);
    api_ok(oppm_project_payload($a, $prj, oppm_project_members($prj), oppm_scenario((string) $a['ScenarioID']), null));
}
