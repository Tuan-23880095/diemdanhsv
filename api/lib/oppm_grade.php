<?php
declare(strict_types=1);

/**
 * api/lib/oppm_grade.php — OPPM giai đoạn 3: chấm điểm có căn cứ, đánh giá chéo, tổng hợp, đẩy vào sổ điểm.
 * Thiết kế: docs/08 mục 5 (công thức, hệ số f theo WebPA), 8 (thang NL/KN/TD). API: docs/04 mục 48.
 *
 *   - GV duyệt phiếu từng kỳ theo NL1–NL6 (mức 1–4) → oppm_sheets.FinalScore = trung bình mức × 2,5 (GV sửa được),
 *     mỗi mức ghi một dòng oppm_rubric_scores (Source GV, SheetID) kèm căn cứ là kết quả kiểm tra của hệ thống.
 *   - Người học đánh giá chéo KN1–KN5 (Kém/Khá/Tốt) cả nhóm kể cả mình, mỗi người một lời khen (Keep) và một lời
 *     khuyên (Change); kèm tự nhìn lại cuối kỳ (oppm_reflections, PeriodNo 0). Chỉ khi GV mở (PeerOpen).
 *   - Hệ thống gợi ý mức KN1–KN6, TD1–TD3 từ nhật ký (họp, sổ nhiệm vụ, biến cố, tự học, điểm danh lớp); GV chốt.
 *   - Điểm cuối = w.group × min(10; G × f) + w.individual × I + w.basic × C + w.skill × K + w.attitude × T.
 *   - Đẩy điểm cuối vào một cột điểm của lớp gốc (grades) — chỉ người học là SV.
 */

const OPPM_KN = ['KN1' => 'Tham dự & phối hợp', 'KN2' => 'Quản lý công việc', 'KN3' => 'Giao tiếp', 'KN4' => 'Giải quyết vấn đề',
                 'KN5' => 'Lãnh đạo (nhóm trưởng)', 'KN6' => 'Tự học'];
const OPPM_TD = ['TD1' => 'Chuyên cần', 'TD2' => 'Nghiêm túc', 'TD3' => 'Mức độ tham gia đóng góp'];
const OPPM_PEER_KN = ['KN1', 'KN2', 'KN3', 'KN4', 'KN5'];          // đánh giá chéo chấm KN1–KN5 (KN5 chỉ cho nhóm trưởng)
const OPPM_PEER_LEVEL = [1 => 1.0, 2 => 2.5, 3 => 4.0];            // Kém/Khá/Tốt → thang 1–4 (docs/08 mục 8)
const OPPM_REFLECT_Q = ['lam_duoc' => 'Việc tôi đã làm tốt', 'chua_duoc' => 'Việc tôi chưa làm tốt và vì sao',
                        'bai_hoc' => 'Điều tôi học được về quản lý dự án', 'lan_sau' => 'Lần sau tôi sẽ làm khác thế nào'];
const OPPM_WEIGHTS_DEFAULT = ['group' => 35, 'individual' => 20, 'basic' => 15, 'skill' => 15, 'attitude' => 15, 'peer_min' => 0.8, 'peer_max' => 1.1];

/** Tỉ lệ 0–1 → mức 1–4 (≥ 0,9 → 4; ≥ 0,75 → 3; ≥ 0,5 → 2). */
function oppm_level_of(float $r): int
{
    return $r >= 0.9 ? 4 : ($r >= 0.75 ? 3 : ($r >= 0.5 ? 2 : 1));
}

/** Trung bình cắt: bỏ cao nhất và thấp nhất khi có ≥ 4 nguồn (docs/08 mục 8.2). */
function oppm_trimmed_mean(array $v): ?float
{
    $v = array_values(array_filter($v, static fn ($x) => $x !== null));
    if (!$v) return null;
    sort($v);
    if (count($v) >= 4) { array_shift($v); array_pop($v); }
    return round(array_sum($v) / count($v), 2);
}

function oppm_weights(array $asg): array
{
    $w = json_decode((string) ($asg['WeightsJSON'] ?? ''), true);
    return array_merge(OPPM_WEIGHTS_DEFAULT, is_array($w) ? $w : []);
}

/** Mức GV đã chốt mới nhất cho (bài giao, người học) theo mã tiêu chí: [code => [level, note, at]]. */
function oppm_gv_levels(string $assignmentId, string $learnerId): array
{
    $st = db()->prepare("SELECT CriterionCode, LevelNo, Note, CreatedAt FROM oppm_rubric_scores WHERE AssignmentID = :a AND LearnerID = :l AND Source = 'GV' AND SheetID IS NULL ORDER BY Seq");
    $st->execute(['a' => $assignmentId, 'l' => $learnerId]);
    $out = [];
    foreach ($st->fetchAll() as $r) $out[$r['CriterionCode']] = ['level' => (int) $r['LevelNo'], 'note' => $r['Note'], 'at' => $r['CreatedAt']];
    return $out;
}

/** Mức GV đã duyệt NL1–NL6 cho một phiếu. */
function oppm_sheet_gv_levels(string $sheetId): array
{
    $st = db()->prepare("SELECT CriterionCode, LevelNo FROM oppm_rubric_scores WHERE SheetID = :s AND Source = 'GV' ORDER BY Seq");
    $st->execute(['s' => $sheetId]);
    $out = [];
    foreach ($st->fetchAll() as $r) $out[$r['CriterionCode']] = (int) $r['LevelNo'];
    return $out;
}

/* ------------------------------------------------------------------ */
/* 1. GV duyệt phiếu OPPM theo NL1–NL6                                 */
/* ------------------------------------------------------------------ */

/** POST oppmGvGradeSheet {token, sheetId, levels:{NL1..NL6: 1–4}, score?, note} */
function action_oppm_gv_grade_sheet(array $params): void
{
    $me = oppm_teacher($params);
    $st = db()->prepare('SELECT s.*, p.AssignmentID FROM oppm_sheets s JOIN oppm_projects p ON p.ProjectID = s.ProjectID WHERE s.SheetID = :s');
    $st->execute(['s' => (string) ($params['sheetId'] ?? '')]);
    $sh = $st->fetch();
    if (!$sh) { api_fail('Không tìm thấy phiếu.'); return; }
    $a = oppm_teacher_assignment($me, (string) $sh['AssignmentID']);
    if ($sh['Status'] === 'DRAFT') { api_fail('Phiếu kỳ này chưa nộp.'); return; }
    $levels = [];
    foreach (array_keys(OPPM_NL) as $code) {
        $v = (int) (($params['levels'] ?? [])[$code] ?? 0);
        if ($v < 1 || $v > 4) { api_fail('Chọn mức 1–4 cho đủ ' . implode(', ', array_keys(OPPM_NL)) . '.'); return; }
        $levels[$code] = $v;
    }
    $suggest = round(array_sum($levels) / count($levels) * 2.5, 2);
    $score = isset($params['score']) && $params['score'] !== '' && $params['score'] !== null ? round((float) $params['score'], 2) : $suggest;
    if ($score < 0 || $score > 10) { api_fail('Điểm phải từ 0 đến 10.'); return; }
    $note = mb_substr(trim((string) ($params['note'] ?? '')), 0, 4000);
    if (abs($score - $suggest) > 1.0 && oppm_words($note) < 5) { api_fail('Điểm khác mức quy đổi (' . $suggest . ') quá 1 điểm: ghi nhận xét ít nhất 5 chữ để làm căn cứ.'); return; }
    $sys = $sh['SysJSON'] ? json_decode((string) $sh['SysJSON'], true) : null;
    $sysBy = [];
    foreach (($sys['nl'] ?? []) as $n) $sysBy[$n['code']] = ['level' => $n['level'], 'ratio' => $n['ratio']];
    $c = oppm_cohort((string) $a['CohortID']);
    db_transaction(static function (PDO $pdo) use ($sh, $a, $c, $levels, $score, $note, $sysBy, $me): void {
        $ins = $pdo->prepare('INSERT INTO oppm_rubric_scores (ScoreID, CohortID, SheetID, AssignmentID, PeriodNo, LearnerID, CriterionCode, LevelNo, Source, ScoredBy, EvidenceJSON, Note) ' .
                             "VALUES (:id, :c, :s, :a, :p, NULL, :k, :l, 'GV', :by, :ev, :n)");
        foreach ($levels as $k => $lv) {
            $ins->execute(['id' => new_id('ORS'), 'c' => $c['CohortID'], 's' => $sh['SheetID'], 'a' => $a['AssignmentID'], 'p' => $sh['PeriodNo'], 'k' => $k, 'l' => $lv,
                           'by' => $me['userId'], 'ev' => oppm_json(['sys' => $sysBy[$k] ?? null, 'sysScore' => $sh['SysScore'] !== null ? (float) $sh['SysScore'] : null]), 'n' => mb_substr($note, 0, 500) ?: null]);
        }
        $pdo->prepare("UPDATE oppm_sheets SET Status = 'FINAL', FinalScore = :f, FinalNote = :n, GradedBy = :by, GradedAt = NOW() WHERE SheetID = :s")
            ->execute(['f' => $score, 'n' => $note !== '' ? $note : null, 'by' => $me['userId'], 's' => $sh['SheetID']]);
    });
    log_audit($me['userId'], $me['role'], 'oppmGvGradeSheet', 'oppm_sheet', (string) $sh['SheetID'], ['levels' => $levels, 'score' => $score, 'sys' => $sh['SysScore']]);
    api_ok(['sheetId' => $sh['SheetID'], 'finalScore' => $score, 'suggested' => $suggest]);
}

/* ------------------------------------------------------------------ */
/* 2. Đánh giá chéo + tự nhìn lại (người học)                          */
/* ------------------------------------------------------------------ */

function oppm_peer_ctx(array $params): array
{
    [$me, $cohort, $asg, $prj, $members, $scn] = oppm_project_ctx($params);
    if ($asg['Mode'] !== 'GROUP' || empty($prj['TeamID'])) throw new RuntimeException('Đánh giá chéo chỉ có ở dự án nhóm.');
    return [$me, $cohort, $asg, $prj, $members];
}

/** GET oppmPeerForm {token, cohortId, projectId} */
function action_oppm_peer_form(array $params): void
{
    [$me, $cohort, $asg, $prj, $members] = oppm_peer_ctx($params);
    $st = db()->prepare('SELECT RevieweeID, ScoresJSON, UpdatedAt FROM oppm_peer_reviews WHERE AssignmentID = :a AND PeriodNo = 0 AND ReviewerID = :r');
    $st->execute(['a' => $asg['AssignmentID'], 'r' => $me['learnerId']]);
    $mine = [];
    foreach ($st->fetchAll() as $r) $mine[$r['RevieweeID']] = json_decode((string) $r['ScoresJSON'], true) + ['updatedAt' => $r['UpdatedAt']];
    $rf = db()->prepare('SELECT AnswersJSON, SelfLevel, UpdatedAt FROM oppm_reflections WHERE AssignmentID = :a AND LearnerID = :l AND PeriodNo = 0');
    $rf->execute(['a' => $asg['AssignmentID'], 'l' => $me['learnerId']]);
    $r = $rf->fetch();
    oppm_log((string) $cohort['CohortID'], $me['learnerId'], 'viewed', 'peer_form', (string) $asg['AssignmentID'], null, null, (string) $prj['ProjectID']);
    api_ok(['open' => (int) $asg['PeerOpen'] === 1, 'members' => $members, 'viewerId' => $me['learnerId'], 'criteria' => array_intersect_key(OPPM_KN, array_flip(OPPM_PEER_KN)),
            'levels' => [1 => 'Kém', 2 => 'Khá', 3 => 'Tốt'], 'questions' => OPPM_REFLECT_Q, 'mine' => $mine,
            'reflection' => $r ? ['answers' => json_decode((string) $r['AnswersJSON'], true), 'selfLevel' => $r['SelfLevel'] !== null ? (int) $r['SelfLevel'] : null, 'updatedAt' => $r['UpdatedAt']] : null]);
}

/** POST oppmPeerSubmit {token, cohortId, projectId, reviews:[{revieweeId, kn:{KN1..KN5:1–3}, keep, change}], reflection:{lam_duoc..}, selfLevel} */
function action_oppm_peer_submit(array $params): void
{
    [$me, $cohort, $asg, $prj, $members] = oppm_peer_ctx($params);
    if ((int) $asg['PeerOpen'] !== 1) { api_fail('Giảng viên chưa mở (hoặc đã đóng) đánh giá chéo.'); return; }
    $byId = array_column($members, null, 'learnerId');
    $given = [];
    foreach ((array) ($params['reviews'] ?? []) as $r) $given[(string) ($r['revieweeId'] ?? '')] = (array) $r;
    $rows = [];
    foreach ($members as $m) {
        $r = $given[$m['learnerId']] ?? null;
        $who = $m['learnerId'] === $me['learnerId'] ? 'chính bạn' : $m['name'];
        if (!$r) { api_fail('Chưa đánh giá ' . $who . '. Cần đánh giá mọi thành viên, kể cả mình.'); return; }
        $kn = [];
        foreach (OPPM_PEER_KN as $k) {
            if ($k === 'KN5' && $m['role'] !== 'LEADER') continue;
            $v = (int) (((array) ($r['kn'] ?? []))[$k] ?? 0);
            if ($v < 1 || $v > 3) { api_fail('Chọn Kém/Khá/Tốt cho ' . $k . ' của ' . $who . '.'); return; }
            $kn[$k] = $v;
        }
        $keep = mb_substr(trim((string) ($r['keep'] ?? '')), 0, 500);
        $change = mb_substr(trim((string) ($r['change'] ?? '')), 0, 500);
        if (oppm_words($keep) < 5 || oppm_words($change) < 5) { api_fail('Lời khen (Keep) và lời khuyên (Change) cho ' . $who . ' mỗi ý ít nhất 5 chữ.'); return; }
        $role = $m['learnerId'] === $me['learnerId'] ? 'SELF' : ((($byId[$me['learnerId']]['role'] ?? '') === 'LEADER') ? 'LEADER' : 'PEER');
        $total = 0.0;
        foreach ($kn as $k => $v) if ($k !== 'KN5') $total += OPPM_PEER_LEVEL[$v];
        $rows[] = ['reviewee' => $m['learnerId'], 'role' => $role, 'json' => oppm_json(['kn' => $kn, 'keep' => $keep, 'change' => $change]), 'total' => $total];
    }
    $ans = [];
    foreach (OPPM_REFLECT_Q as $k => $label) {
        $ans[$k] = mb_substr(trim((string) (((array) ($params['reflection'] ?? []))[$k] ?? '')), 0, 2000);
        if (oppm_words($ans[$k]) < 10) { api_fail('Tự nhìn lại — "' . $label . '": viết ít nhất 10 chữ.'); return; }
    }
    $self = (int) ($params['selfLevel'] ?? 0);
    if ($self < 1 || $self > 4) { api_fail('Tự xếp mức 1–4 cho cả quá trình.'); return; }
    db_transaction(static function (PDO $pdo) use ($rows, $asg, $prj, $me, $ans, $self): void {
        $up = $pdo->prepare('INSERT INTO oppm_peer_reviews (AssignmentID, ReviewerID, RevieweeID, ReviewerRole, PeriodNo, TeamID, ScoresJSON, Total) VALUES (:a, :r, :e, :role, 0, :t, :j, :tot) ' .
                            'ON DUPLICATE KEY UPDATE ReviewerRole = VALUES(ReviewerRole), ScoresJSON = VALUES(ScoresJSON), Total = VALUES(Total)');
        foreach ($rows as $x) $up->execute(['a' => $asg['AssignmentID'], 'r' => $me['learnerId'], 'e' => $x['reviewee'], 'role' => $x['role'], 't' => $prj['TeamID'], 'j' => $x['json'], 'tot' => $x['total']]);
        $pdo->prepare('INSERT INTO oppm_reflections (AssignmentID, LearnerID, PeriodNo, AnswersJSON, SelfLevel) VALUES (:a, :l, 0, :j, :s) ' .
                      'ON DUPLICATE KEY UPDATE AnswersJSON = VALUES(AnswersJSON), SelfLevel = VALUES(SelfLevel)')
            ->execute(['a' => $asg['AssignmentID'], 'l' => $me['learnerId'], 'j' => oppm_json($ans), 's' => $self]);
    });
    oppm_log((string) $asg['CohortID'], $me['learnerId'], 'submitted', 'peer_review', (string) $asg['AssignmentID'], ['members' => count($rows)], null, (string) $prj['ProjectID']);
    api_ok(['saved' => count($rows)]);
}

/* ------------------------------------------------------------------ */
/* 3. Hệ số f (WebPA) và gợi ý mức KN/TD từ nhật ký                    */
/* ------------------------------------------------------------------ */

/**
 * f(i) = Σ_r [điểm r cho i / tổng điểm r đã cho] × N / S, giới hạn [peer_min; peer_max]. N = số thành viên, S = số người đã nộp.
 * Điểm = tổng KN1–KN4 đã quy đổi (KN5 chỉ chấm nhóm trưởng nên không tính vào f).
 */
function oppm_peer_factors(string $assignmentId, string $teamId, array $memberIds, array $w): array
{
    $st = db()->prepare('SELECT ReviewerID, RevieweeID, Total FROM oppm_peer_reviews WHERE AssignmentID = :a AND TeamID = :t AND PeriodNo = 0');
    $st->execute(['a' => $assignmentId, 't' => $teamId]);
    $given = [];
    foreach ($st->fetchAll() as $r) {
        if (!in_array($r['ReviewerID'], $memberIds, true) || !in_array($r['RevieweeID'], $memberIds, true)) continue;
        $given[$r['ReviewerID']][$r['RevieweeID']] = (float) $r['Total'];
    }
    $N = count($memberIds);
    $submitters = array_values(array_filter(array_keys($given), static fn ($r) => count($given[$r]) === $N));
    $S = count($submitters);
    $out = [];
    foreach ($memberIds as $i) {
        if ($S === 0 || $N < 2) { $out[$i] = ['raw' => null, 'f' => 1.0, 'submitted' => isset($given[$i])]; continue; }
        $sum = 0.0;
        foreach ($submitters as $r) { $tot = array_sum($given[$r]); if ($tot > 0) $sum += ($given[$r][$i] ?? 0) / $tot; }
        $raw = $sum * $N / $S;
        $out[$i] = ['raw' => round($raw, 3), 'f' => round(max((float) $w['peer_min'], min((float) $w['peer_max'], $raw)), 3), 'submitted' => in_array($i, $submitters, true)];
    }
    return ['factors' => $out, 'submitters' => $S, 'members' => $N];
}

/** Mọi số liệu hệ thống cần cho một bài giao nhóm: dự án theo nhóm, thành viên, sổ nhiệm vụ, họp, biến cố, tự học, đánh giá chéo. */
function oppm_asg_data(array $asg): array
{
    $c = oppm_cohort((string) $asg['CohortID']);
    $prj = db()->prepare('SELECT * FROM oppm_projects WHERE AssignmentID = :a');
    $prj->execute(['a' => $asg['AssignmentID']]);
    $w = oppm_weights($asg);
    $attendance = [];
    try { foreach (attendance_stats((string) $c['ClassID'])['rows'] as $sid => $r) $attendance[(string) $sid] = $r['score'] !== null ? (float) $r['score'] : null; }
    catch (Throwable $e) { $attendance = []; }
    $teams = [];
    foreach ($prj->fetchAll() as $p) {
        $members = oppm_project_members($p);
        $ids = array_column($members, 'learnerId');
        $names = array_column($members, 'name', 'learnerId');
        $tasks = oppm_task_board((string) $p['ProjectID'], $names);
        $mt = db()->prepare('SELECT a.LearnerID, a.Status, a.Contributions FROM oppm_meeting_attendance a JOIN oppm_meetings m ON m.MeetingID = a.MeetingID WHERE m.ProjectID = :p');
        $mt->execute(['p' => $p['ProjectID']]);
        $nMeet = db()->prepare('SELECT COUNT(*) FROM oppm_meetings WHERE ProjectID = :p');
        $nMeet->execute(['p' => $p['ProjectID']]);
        $ev = db()->prepare('SELECT RespondedBy, RespondedAt FROM oppm_events WHERE ProjectID = :p');
        $ev->execute(['p' => $p['ProjectID']]);
        $sh = db()->prepare("SELECT PeriodNo, Status, FinalScore FROM oppm_sheets WHERE ProjectID = :p ORDER BY PeriodNo");
        $sh->execute(['p' => $p['ProjectID']]);
        $teams[] = ['project' => $p, 'members' => $members, 'ids' => $ids, 'tasks' => $tasks, 'attendance' => $mt->fetchAll(), 'meetings' => (int) $nMeet->fetchColumn(),
                    'events' => $ev->fetchAll(), 'sheets' => $sh->fetchAll(),
                    'factors' => !empty($p['TeamID']) ? oppm_peer_factors((string) $asg['AssignmentID'], (string) $p['TeamID'], $ids, $w) : null];
    }
    $study = db()->prepare("SELECT LearnerID, Kind, SUM(Minutes) m, SUM(Kind = 'LOG' AND SourceURL IS NOT NULL AND SourceURL <> '') src FROM oppm_self_study WHERE AssignmentID = :a GROUP BY LearnerID, Kind");
    $study->execute(['a' => $asg['AssignmentID']]);
    $st = [];
    foreach ($study->fetchAll() as $r) { $st[$r['LearnerID']][$r['Kind']] = (int) $r['m']; if ($r['Kind'] === 'LOG') $st[$r['LearnerID']]['src'] = (int) $r['src']; }
    $pr = db()->prepare('SELECT * FROM oppm_peer_reviews WHERE AssignmentID = :a AND PeriodNo = 0');
    $pr->execute(['a' => $asg['AssignmentID']]);
    $peer = [];
    foreach ($pr->fetchAll() as $r) $peer[$r['RevieweeID']][] = $r;
    $rf = db()->prepare('SELECT LearnerID, SelfLevel, AnswersJSON FROM oppm_reflections WHERE AssignmentID = :a AND PeriodNo = 0');
    $rf->execute(['a' => $asg['AssignmentID']]);
    $refl = [];
    foreach ($rf->fetchAll() as $r) $refl[$r['LearnerID']] = $r;
    return ['cohort' => $c, 'weights' => $w, 'teams' => $teams, 'study' => $st, 'peer' => $peer, 'refl' => $refl, 'attendance' => $attendance,
            'weeks' => max(1, (int) $asg['PeriodCount']), 'period' => (int) $asg['CurrentPeriod']];
}

/** Gợi ý KN1–KN6, TD1–TD3 cho một người học trong một nhóm: nguồn (tự, bạn, hệ thống) + căn cứ. */
function oppm_skill_suggest(array $D, array $team, array $m): array
{
    $lid = $m['learnerId']; $W = $D['weeks'];
    $sys = []; $ev = [];
    // KN1 — họp nhóm
    $att = array_values(array_filter($team['attendance'], static fn ($a) => $a['LearnerID'] === $lid));
    $pts = array_sum(array_map(static fn ($a) => ['PRESENT' => 1, 'LATE' => 0.5, 'ABSENT_EXCUSED' => 0.5, 'ABSENT' => 0][$a['Status']] ?? 0, $att));
    $contrib = array_sum(array_map(static fn ($a) => (int) $a['Contributions'], $att));
    $meetRatio = $team['meetings'] ? $pts / $team['meetings'] : null;
    if ($meetRatio !== null) { $sys['KN1'] = oppm_level_of($meetRatio); $ev['KN1'] = 'Có mặt ' . round($meetRatio * 100) . '% của ' . $team['meetings'] . ' cuộc họp; ' . $contrib . ' ý kiến'; }
    // KN2 — việc đứng tên A
    $own = array_values(array_filter($team['tasks'], static fn ($t) => $t['owner'] === $lid));
    if ($own) {
        $score = 0.0; $late = 0;
        foreach ($own as $t) {
            if ($t['state'] === 'DA_DUYET') {
                $score += 1;
                $due = null; $ok = null;
                foreach ($t['logs'] as $l) { if ($l['dueAt']) $due = $l['dueAt']; if ($l['kind'] === 'REVIEWED' && $l['decision'] === 'APPROVED') $ok = $l['at']; }
                if ($due && $ok && strtotime((string) $ok) > strtotime((string) $due)) { $score -= 0.25; $late++; }
            } elseif ($t['state'] === 'CHO_DUYET') $score += 0.5;
        }
        $sys['KN2'] = oppm_level_of($score / count($own));
        $ev['KN2'] = count(array_filter($own, static fn ($t) => $t['state'] === 'DA_DUYET')) . '/' . count($own) . ' việc đứng tên A đã duyệt' . ($late ? ', ' . $late . ' việc duyệt sau hạn' : '');
    }
    // KN3 — ghi sổ, kiểm tra cho bạn
    $lines = 0; $reviews = 0;
    foreach ($team['tasks'] as $t) foreach ($t['logs'] as $l) if ($l['actorId'] === $lid) { if ($l['kind'] !== 'ASSIGNED' || $l['source'] !== 'SHEET') $lines++; if ($l['kind'] === 'REVIEWED') $reviews++; }
    $sys['KN3'] = $lines >= 3 * $W ? 4 : ($lines >= 2 * $W ? 3 : ($lines >= $W ? 2 : 1));
    $ev['KN3'] = $lines . ' dòng sổ nhiệm vụ do bạn ghi, ' . $reviews . ' lần kiểm tra kết quả của bạn khác';
    // KN4 — biến cố
    $nEv = count($team['events']);
    if ($nEv) {
        $done = count(array_filter($team['events'], static fn ($e) => $e['RespondedAt'] !== null));
        $mine = count(array_filter($team['events'], static fn ($e) => $e['RespondedBy'] === $lid));
        $sys['KN4'] = min(4, oppm_level_of($done / $nEv) + ($mine ? 1 : 0));
        $ev['KN4'] = 'Nhóm xử lý ' . $done . '/' . $nEv . ' biến cố; bạn trực tiếp phản hồi ' . $mine;
    }
    // KN6 — tự học
    $plan = $D['study'][$lid]['PLAN'] ?? 0; $done = $D['study'][$lid]['LOG'] ?? 0; $src = $D['study'][$lid]['src'] ?? 0;
    $ratio = $plan > 0 ? min(1.0, $done / $plan) : ($done > 0 ? 0.5 : 0.0);
    $sys['KN6'] = min(4, oppm_level_of($ratio) + ($src >= 3 ? 1 : 0));
    $ev['KN6'] = $done . '/' . $plan . ' phút tự học (thực hiện/cam kết), ' . $src . ' nguồn có đường dẫn';
    // TD1 — điểm danh lớp + họp
    $mssvStudent = $m['studentId'] ?? null;
    $cls = $mssvStudent !== null ? ($D['attendance'][$mssvStudent] ?? null) : null;
    $parts = array_values(array_filter([$cls !== null ? $cls / 10 : null, $meetRatio], static fn ($x) => $x !== null));
    if ($parts) { $sys['TD1'] = oppm_level_of(array_sum($parts) / count($parts)); $ev['TD1'] = ($cls !== null ? 'Điểm chuyên cần lớp ' . $cls . '/10; ' : '') . ($meetRatio !== null ? 'họp nhóm ' . round($meetRatio * 100) . '%' : ''); }
    // TD2 — nộp phiếu các kỳ
    $due = min($D['period'], $W) + 1;
    $sub = count(array_filter($team['sheets'], static fn ($s) => $s['Status'] !== 'DRAFT' && (int) $s['PeriodNo'] < $due));
    $sys['TD2'] = oppm_level_of($sub / $due);
    $ev['TD2'] = 'Nhóm đã nộp ' . $sub . '/' . $due . ' kỳ phiếu';
    // TD3 — đánh giá chéo, tự nhìn lại, đóng góp
    $didPeer = ($team['factors']['factors'][$lid]['submitted'] ?? false) ? 1 : 0;
    $didRefl = isset($D['refl'][$lid]) ? 1 : 0;
    $sys['TD3'] = min(4, 1 + $didPeer + $didRefl + ($lines >= 2 * $W ? 1 : ($lines >= $W ? 0.5 : 0)));
    $sys['TD3'] = (int) floor($sys['TD3']);
    $ev['TD3'] = ($didPeer ? 'đã' : 'CHƯA') . ' nộp đánh giá chéo; ' . ($didRefl ? 'đã' : 'CHƯA') . ' tự nhìn lại; ' . $lines . ' dòng sổ';

    // Nguồn từ đánh giá chéo
    $self = null; $peers = [];
    foreach ($D['peer'][$lid] ?? [] as $r) {
        $kn = json_decode((string) $r['ScoresJSON'], true)['kn'] ?? [];
        $conv = array_map(static fn ($v) => OPPM_PEER_LEVEL[(int) $v] ?? null, $kn);
        if ($r['ReviewerID'] === $lid) $self = $conv; else $peers[] = $conv;
    }
    $reflLevel = isset($D['refl'][$lid]) && $D['refl'][$lid]['SelfLevel'] !== null ? (float) $D['refl'][$lid]['SelfLevel'] : null;
    $out = [];
    foreach (OPPM_KN as $k => $name) {
        if ($k === 'KN5' && $m['role'] !== 'LEADER') continue;
        $src = ['self' => $k === 'KN6' ? $reflLevel : ($self[$k] ?? null), 'peers' => array_values(array_filter(array_map(static fn ($p) => $p[$k] ?? null, $peers), static fn ($x) => $x !== null)), 'sys' => $sys[$k] ?? null];
        $out[$k] = ['name' => $name, 'sources' => $src, 'evidence' => $ev[$k] ?? '', 'suggested' => oppm_trimmed_mean(array_merge([$src['self'], $src['sys']], $src['peers']))];
    }
    foreach (OPPM_TD as $k => $name) $out[$k] = ['name' => $name, 'sources' => ['sys' => $sys[$k] ?? null], 'evidence' => $ev[$k] ?? '', 'suggested' => isset($sys[$k]) ? (float) $sys[$k] : null];
    return $out;
}

/** Bảng KN/TD đầy đủ của một bài giao nhóm (GV). */
function oppm_skills_table(array $asg): array
{
    $D = oppm_asg_data($asg);
    $rows = [];
    foreach ($D['teams'] as $team) {
        $teamName = '';
        if (!empty($team['project']['TeamID'])) { $q = db()->prepare('SELECT Name FROM oppm_teams WHERE TeamID = :t'); $q->execute(['t' => $team['project']['TeamID']]); $teamName = (string) $q->fetchColumn(); }
        foreach ($team['members'] as $m) {
            $sid = db()->prepare("SELECT RefID FROM oppm_learners WHERE LearnerID = :l AND Source = 'SV'");
            $sid->execute(['l' => $m['learnerId']]);
            $m['studentId'] = $sid->fetchColumn() ?: null;
            $sug = oppm_skill_suggest($D, $team, $m);
            $gv = oppm_gv_levels((string) $asg['AssignmentID'], $m['learnerId']);
            foreach ($sug as $k => &$x) { $x['gv'] = $gv[$k]['level'] ?? null; $x['note'] = $gv[$k]['note'] ?? null; $x['final'] = $x['gv'] ?? ($x['suggested'] !== null ? round($x['suggested']) : null); }
            unset($x);
            $avg = static function (array $codes) use ($sug): ?float {
                $v = array_values(array_filter(array_map(static fn ($k) => $sug[$k]['final'] ?? null, $codes), static fn ($x) => $x !== null));
                return $v ? round(array_sum($v) / count($v) * 2.5, 2) : null;
            };
            $f = $team['factors']['factors'][$m['learnerId']] ?? ['raw' => null, 'f' => 1.0, 'submitted' => false];
            $rows[] = ['learnerId' => $m['learnerId'], 'name' => $m['name'], 'mssv' => $m['mssv'], 'role' => $m['role'], 'team' => $teamName, 'projectId' => $team['project']['ProjectID'],
                       'criteria' => $sug, 'k' => $avg(array_keys(OPPM_KN)), 't' => $avg(array_keys(OPPM_TD)),
                       'peerSubmitted' => $f['submitted'], 'reflection' => isset($D['refl'][$m['learnerId']]) ? json_decode((string) $D['refl'][$m['learnerId']]['AnswersJSON'], true) : null,
                       'selfLevel' => isset($D['refl'][$m['learnerId']]) ? (int) $D['refl'][$m['learnerId']]['SelfLevel'] : null,
                       'f' => $f['f'], 'fRaw' => $f['raw'], 'fSubmitters' => $team['factors']['submitters'] ?? 0, 'fMembers' => $team['factors']['members'] ?? count($team['members'])];
        }
    }
    $ov = db()->prepare('SELECT LearnerID, PeerFactorOverride FROM oppm_results WHERE CohortID = :c AND PeerFactorOverride IS NOT NULL');
    $ov->execute(['c' => $asg['CohortID']]);
    $over = array_column($ov->fetchAll(), 'PeerFactorOverride', 'LearnerID');
    $okIds = array_column(oppm_cohort_learners((string) $asg['CohortID'], true), 'LearnerID');
    foreach ($rows as &$r) { $r['fOverride'] = isset($over[$r['learnerId']]) ? (float) $over[$r['learnerId']] : null; $r['accepted'] = in_array($r['learnerId'], $okIds, true); }
    unset($r);
    usort($rows, static fn ($a, $b) => [$a['team'], $a['role'] !== 'LEADER', $a['mssv']] <=> [$b['team'], $b['role'] !== 'LEADER', $b['mssv']]);
    return ['rows' => $rows, 'weights' => $D['weights']];
}

/** GET oppmGvSkills {token, assignmentId} */
function action_oppm_gv_skills(array $params): void
{
    $me = oppm_teacher($params);
    $a = oppm_teacher_assignment($me, (string) ($params['assignmentId'] ?? ''));
    if ($a['Mode'] !== 'GROUP') { api_fail('Bảng kỹ năng nhóm chỉ có ở dự án nhóm.'); return; }
    $t = oppm_skills_table($a);
    log_audit($me['userId'], $me['role'], 'oppmGvSkills', 'oppm_assignment', (string) $a['AssignmentID'], ['rows' => count($t['rows'])]);
    api_ok(['assignment' => ['assignmentId' => $a['AssignmentID'], 'title' => $a['Title'], 'peerOpen' => (int) $a['PeerOpen'] === 1],
            'kn' => OPPM_KN, 'td' => OPPM_TD, 'questions' => OPPM_REFLECT_Q] + $t);
}

/** POST oppmGvPeerOpen {token, assignmentId, open} */
function action_oppm_gv_peer_open(array $params): void
{
    $me = oppm_teacher($params);
    $a = oppm_teacher_assignment($me, (string) ($params['assignmentId'] ?? ''));
    if ($a['Mode'] !== 'GROUP') { api_fail('Đánh giá chéo chỉ có ở dự án nhóm.'); return; }
    $open = !empty($params['open']) ? 1 : 0;
    db()->prepare('UPDATE oppm_assignments SET PeerOpen = :o WHERE AssignmentID = :a')->execute(['o' => $open, 'a' => $a['AssignmentID']]);
    log_audit($me['userId'], $me['role'], 'oppmGvPeerOpen', 'oppm_assignment', (string) $a['AssignmentID'], ['open' => $open]);
    api_ok(['peerOpen' => $open === 1]);
}

/** POST oppmGvSaveSkills {token, assignmentId, items:[{learnerId, code, level 1–4, note}], factors:[{learnerId, f (0,5–1,5) | null}]} */
function action_oppm_gv_save_skills(array $params): void
{
    $me = oppm_teacher($params);
    $a = oppm_teacher_assignment($me, (string) ($params['assignmentId'] ?? ''));
    $members = [];
    $st = db()->prepare('SELECT DISTINCT m.LearnerID FROM oppm_team_members m JOIN oppm_projects p ON p.TeamID = m.TeamID WHERE p.AssignmentID = :a');
    $st->execute(['a' => $a['AssignmentID']]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $l) $members[$l] = 1;
    $codes = array_merge(array_keys(OPPM_KN), array_keys(OPPM_TD));
    $items = []; $factors = [];
    foreach ((array) ($params['items'] ?? []) as $it) {
        $lid = (string) ($it['learnerId'] ?? ''); $code = (string) ($it['code'] ?? ''); $lv = (int) ($it['level'] ?? 0);
        if (!isset($members[$lid]) || !in_array($code, $codes, true) || $lv < 1 || $lv > 4) continue;
        $items[] = ['l' => $lid, 'k' => $code, 'v' => $lv, 'n' => mb_substr(trim((string) ($it['note'] ?? '')), 0, 500) ?: null];
    }
    foreach ((array) ($params['factors'] ?? []) as $f) {
        $lid = (string) ($f['learnerId'] ?? '');
        if (!isset($members[$lid])) continue;
        $v = $f['f'] ?? null;
        if ($v !== null && $v !== '' && ((float) $v < 0.5 || (float) $v > 1.5)) { api_fail('Hệ số f sửa tay phải từ 0,5 đến 1,5.'); return; }
        $factors[$lid] = ($v === null || $v === '') ? null : round((float) $v, 3);
    }
    // Chỉ ghi dòng mới khi mức khác mức GV đã chốt trước đó (sổ chỉ ghi thêm, tránh phình).
    $n = 0;
    db_transaction(static function (PDO $pdo) use ($items, $factors, $a, $me, &$n): void {
        $cache = [];
        $ins = $pdo->prepare('INSERT INTO oppm_rubric_scores (ScoreID, CohortID, SheetID, AssignmentID, PeriodNo, LearnerID, CriterionCode, LevelNo, Source, ScoredBy, EvidenceJSON, Note) ' .
                             "VALUES (:id, :c, NULL, :a, 0, :l, :k, :v, 'GV', :by, NULL, :n)");
        foreach ($items as $it) {
            $cache[$it['l']] = $cache[$it['l']] ?? oppm_gv_levels((string) $a['AssignmentID'], $it['l']);
            $prev = $cache[$it['l']][$it['k']] ?? null;
            if ($prev && $prev['level'] === $it['v'] && (string) $prev['note'] === (string) $it['n']) continue;
            $ins->execute(['id' => new_id('ORS'), 'c' => $a['CohortID'], 'a' => $a['AssignmentID'], 'l' => $it['l'], 'k' => $it['k'], 'v' => $it['v'], 'by' => $me['userId'], 'n' => $it['n']]);
            $n++;
        }
        $up = $pdo->prepare('INSERT INTO oppm_results (CohortID, LearnerID, PeerFactorOverride) VALUES (:c, :l, :f) ON DUPLICATE KEY UPDATE PeerFactorOverride = VALUES(PeerFactorOverride)');
        foreach ($factors as $lid => $f) $up->execute(['c' => $a['CohortID'], 'l' => $lid, 'f' => $f]);
    });
    log_audit($me['userId'], $me['role'], 'oppmGvSaveSkills', 'oppm_assignment', (string) $a['AssignmentID'], ['levels' => $n, 'factors' => $factors]);
    api_ok(['written' => $n, 'factors' => count($factors)]);
}

/* ------------------------------------------------------------------ */
/* 4. Tổng hợp điểm cuối, đẩy vào sổ điểm, xuất CSV ẩn danh            */
/* ------------------------------------------------------------------ */

/** Người học của lớp OPPM. $acceptedOnly: chỉ người đã chấp thuận Thỏa thuận hiện hành (căn cứ được xử lý dữ liệu). */
function oppm_cohort_learners(string $cohortId, bool $acceptedOnly = false): array
{
    $st = db()->prepare("SELECT l.LearnerID, l.DisplayName, l.Source, l.RefID, s.MSSV FROM oppm_cohort_members m JOIN oppm_learners l ON l.LearnerID = m.LearnerID " .
                        "LEFT JOIN students s ON l.Source = 'SV' AND s.StudentID = l.RefID WHERE m.CohortID = :c AND m.Status = 'ACTIVE' ORDER BY s.MSSV, l.DisplayName");
    $st->execute(['c' => $cohortId]);
    $rows = $st->fetchAll();
    if (!$acceptedOnly) return $rows;
    $agr = oppm_agreement_active('LEARNER', (string) oppm_cohort($cohortId)['Level']);
    return array_values(array_filter($rows, static function ($L) use ($agr, $cohortId): bool {
        $acc = $agr ? oppm_acceptance((string) $agr['AgreementID'], 'LEARNER', (string) $L['LearnerID'], $cohortId) : null;
        return $acc && hash_equals((string) $acc['BodySha256'], (string) $agr['BodySha256']);
    }));
}

/** Điểm C (KC1–KC4) của một người học — cùng cách tính với danh sách lớp (giai đoạn 1). */
function oppm_learner_basic(string $cohortId, string $learnerId): array
{
    $ces = db()->prepare("SELECT ce.*, e.SkillCode, e.Kind FROM oppm_cohort_exercises ce JOIN oppm_exercises e ON e.ExerciseID = ce.ExerciseID WHERE ce.CohortID = :c AND ce.Status <> 'HIDDEN'");
    $ces->execute(['c' => $cohortId]);
    $list = [];
    foreach ($ces->fetchAll() as $ce) $list[] = ['skill' => $ce['SkillCode'], 'summary' => oppm_attempts_summary($ce, (string) $ce['Kind'], oppm_learner_subs($cohortId, (string) $ce['ExerciseID'], $learnerId))];
    return oppm_basic_scores($list);
}

/** Trung bình điểm GV duyệt các kỳ của dự án (cá nhân hoặc nhóm) mà người học thuộc về. */
function oppm_project_final(string $assignmentId, string $learnerId): array
{
    $st = db()->prepare("SELECT p.ProjectID, s.PeriodNo, s.FinalScore, s.Status FROM oppm_projects p LEFT JOIN oppm_team_members m ON m.TeamID = p.TeamID " .
                        "LEFT JOIN oppm_sheets s ON s.ProjectID = p.ProjectID WHERE p.AssignmentID = :a AND (p.LearnerID = :l OR m.LearnerID = :l2) ORDER BY s.PeriodNo");
    $st->execute(['a' => $assignmentId, 'l' => $learnerId, 'l2' => $learnerId]);
    $per = []; $pid = null; $pending = 0;
    foreach ($st->fetchAll() as $r) {
        $pid = $r['ProjectID'];
        if ($r['Status'] === 'FINAL' && $r['FinalScore'] !== null) $per[(int) $r['PeriodNo']] = (float) $r['FinalScore'];
        elseif (in_array($r['Status'], ['SUBMITTED', 'SYS_GRADED'], true)) $pending++;
    }
    return ['projectId' => $pid, 'periods' => $per, 'pending' => $pending, 'score' => $per ? round(array_sum($per) / count($per), 2) : null];
}

/** POST oppmGvComputeResults {token, cohortId, groupAsgId, postAsgId?, preAsgId?} — tính và lưu oppm_results cho cả lớp OPPM. */
function action_oppm_gv_compute_results(array $params): void
{
    $me = oppm_teacher($params);
    $c = oppm_teacher_cohort($me, (string) ($params['cohortId'] ?? ''));
    $pick = static function (string $key, array $modes) use ($params, $c): ?array {
        $id = trim((string) ($params[$key] ?? ''));
        if ($id === '') return null;
        $a = oppm_assignment($id);
        if ((string) $a['CohortID'] !== (string) $c['CohortID'] || !in_array($a['Mode'], $modes, true)) throw new RuntimeException('Bài giao không đúng lớp hoặc sai chế độ.');
        return $a;
    };
    $g = $pick('groupAsgId', ['GROUP']);
    if (!$g) { api_fail('Chọn dự án nhóm dùng để tính G, f, K, T.'); return; }
    $post = $pick('postAsgId', ['INDIVIDUAL_POST', 'INDIVIDUAL']);
    $pre = $pick('preAsgId', ['INDIVIDUAL_PRE']);
    $w = oppm_weights($g);
    $skills = array_column(oppm_skills_table($g)['rows'], null, 'learnerId');
    $ov = db()->prepare('SELECT LearnerID, PeerFactorOverride FROM oppm_results WHERE CohortID = :c');
    $ov->execute(['c' => $c['CohortID']]);
    $over = array_column($ov->fetchAll(), 'PeerFactorOverride', 'LearnerID');
    $out = [];
    $accepted = oppm_cohort_learners((string) $c['CohortID'], true);
    $okIds = array_column($accepted, 'LearnerID');
    $notJoined = [];
    foreach (oppm_cohort_learners((string) $c['CohortID']) as $L) if (!in_array($L['LearnerID'], $okIds, true)) $notJoined[] = trim(($L['MSSV'] ?? '') . ' ' . $L['DisplayName']);
    // Người chưa chấp thuận: không tính, xoá kết quả cũ (nếu có) để không bị đẩy vào sổ điểm.
    if ($notJoined) {
        $del = db()->prepare('DELETE FROM oppm_results WHERE CohortID = :c AND LearnerID = :l AND PeerFactorOverride IS NULL');
        $clr = db()->prepare('UPDATE oppm_results SET ComputedAt = NULL, FinalScore = NULL WHERE CohortID = :c AND LearnerID = :l');
        foreach (oppm_cohort_learners((string) $c['CohortID']) as $L) if (!in_array($L['LearnerID'], $okIds, true)) {
            $del->execute(['c' => $c['CohortID'], 'l' => $L['LearnerID']]); $clr->execute(['c' => $c['CohortID'], 'l' => $L['LearnerID']]);
        }
    }
    foreach ($accepted as $L) {
        $lid = (string) $L['LearnerID'];
        $G = oppm_project_final((string) $g['AssignmentID'], $lid);
        $I = $post ? oppm_project_final((string) $post['AssignmentID'], $lid) : ['score' => null, 'periods' => [], 'pending' => 0];
        $P = $pre ? oppm_project_final((string) $pre['AssignmentID'], $lid) : ['score' => null];
        $C = oppm_learner_basic((string) $c['CohortID'], $lid);
        $S = $skills[$lid] ?? null;
        $fCalc = $S['f'] ?? 1.0;
        $f = isset($over[$lid]) && $over[$lid] !== null ? (float) $over[$lid] : $fCalc;
        $parts = ['group' => $G['score'] !== null ? min(10.0, $G['score'] * $f) : null, 'individual' => $I['score'], 'basic' => $C['c'], 'skill' => $S['k'] ?? null, 'attitude' => $S['t'] ?? null];
        $missing = []; $final = 0.0;
        foreach ($parts as $k => $v) { if ($v === null) $missing[] = $k; $final += (float) $w[$k] / 100 * (float) ($v ?? 0); }
        $final = round($final, 2);
        $notFinal = array_keys(array_filter(($S['criteria'] ?? []), static fn ($x) => $x['gv'] === null));
        $detail = ['G' => $G, 'f' => ['calc' => $fCalc, 'raw' => $S['fRaw'] ?? null, 'override' => isset($over[$lid]) && $over[$lid] !== null ? (float) $over[$lid] : null, 'submitters' => $S['fSubmitters'] ?? 0, 'members' => $S['fMembers'] ?? 0],
                   'I' => $I, 'C' => $C, 'K' => $S ? array_map(static fn ($x) => ['final' => $x['final'], 'gv' => $x['gv'], 'suggested' => $x['suggested']], array_intersect_key($S['criteria'], OPPM_KN)) : null,
                   'T' => $S ? array_map(static fn ($x) => ['final' => $x['final'], 'gv' => $x['gv'], 'suggested' => $x['suggested']], array_intersect_key($S['criteria'], OPPM_TD)) : null,
                   'parts' => $parts, 'missing' => $missing, 'notFinal' => $notFinal,
                   'formula' => $w['group'] / 100 . '×min(10;G×f) + ' . $w['individual'] / 100 . '×I + ' . $w['basic'] / 100 . '×C + ' . $w['skill'] / 100 . '×K + ' . $w['attitude'] / 100 . '×T'];
        $src = ['group' => $g['AssignmentID'], 'post' => $post['AssignmentID'] ?? null, 'pre' => $pre['AssignmentID'] ?? null, 'weights' => $w];
        db()->prepare('INSERT INTO oppm_results (CohortID, LearnerID, GroupScore, PeerFactor, IndividualScore, PreScore, BasicScore, SkillScore, AttitudeScore, FinalScore, DetailJSON, SourceJSON, ComputedAt) ' .
                      'VALUES (:c, :l, :g, :f, :i, :p, :b, :k, :t, :fin, :d, :s, NOW()) ON DUPLICATE KEY UPDATE GroupScore = VALUES(GroupScore), PeerFactor = VALUES(PeerFactor), ' .
                      'IndividualScore = VALUES(IndividualScore), PreScore = VALUES(PreScore), BasicScore = VALUES(BasicScore), SkillScore = VALUES(SkillScore), AttitudeScore = VALUES(AttitudeScore), ' .
                      'FinalScore = VALUES(FinalScore), DetailJSON = VALUES(DetailJSON), SourceJSON = VALUES(SourceJSON), ComputedAt = NOW()')
            ->execute(['c' => $c['CohortID'], 'l' => $lid, 'g' => $G['score'], 'f' => $fCalc, 'i' => $I['score'], 'p' => $P['score'], 'b' => $C['c'], 'k' => $S['k'] ?? null, 't' => $S['t'] ?? null,
                       'fin' => $final, 'd' => oppm_json($detail), 's' => oppm_json($src)]);
        $out[] = $lid;
    }
    log_audit($me['userId'], $me['role'], 'oppmGvComputeResults', 'oppm_cohort', (string) $c['CohortID'], ['learners' => count($out), 'group' => $g['AssignmentID'], 'post' => $post['AssignmentID'] ?? null]);
    api_ok(['computed' => count($out), 'notJoined' => $notJoined] + oppm_results_rows((string) $c['CohortID']));
}

function oppm_results_rows(string $cohortId): array
{
    $st = db()->prepare("SELECT r.*, l.DisplayName, l.Source, s.MSSV FROM oppm_results r JOIN oppm_learners l ON l.LearnerID = r.LearnerID " .
                        "LEFT JOIN students s ON l.Source = 'SV' AND s.StudentID = l.RefID WHERE r.CohortID = :c AND r.ComputedAt IS NOT NULL ORDER BY s.MSSV, l.DisplayName");
    $st->execute(['c' => $cohortId]);
    $n = static fn ($v) => $v === null ? null : (float) $v;
    $rows = array_map(static fn ($r) => ['learnerId' => $r['LearnerID'], 'name' => $r['DisplayName'], 'mssv' => $r['MSSV'] ?? '', 'G' => $n($r['GroupScore']), 'f' => $n($r['PeerFactor']),
        'fOverride' => $n($r['PeerFactorOverride']), 'I' => $n($r['IndividualScore']), 'pre' => $n($r['PreScore']), 'C' => $n($r['BasicScore']), 'K' => $n($r['SkillScore']), 'T' => $n($r['AttitudeScore']),
        'final' => $n($r['FinalScore']), 'detail' => json_decode((string) $r['DetailJSON'], true), 'computedAt' => $r['ComputedAt'], 'publishedAt' => $r['PublishedAt']], $st->fetchAll());
    $src = null;
    if ($rows) { $q = db()->prepare('SELECT SourceJSON FROM oppm_results WHERE CohortID = :c AND SourceJSON IS NOT NULL ORDER BY ComputedAt DESC LIMIT 1'); $q->execute(['c' => $cohortId]); $src = json_decode((string) $q->fetchColumn(), true); }
    return ['rows' => $rows, 'source' => $src];
}

/** GET oppmGvResults {token, cohortId} — kết quả đã tính + các bài giao để chọn. */
function action_oppm_gv_results(array $params): void
{
    $me = oppm_teacher($params);
    $c = oppm_teacher_cohort($me, (string) ($params['cohortId'] ?? ''));
    $a = db()->prepare('SELECT AssignmentID, Title, Mode, PeerOpen FROM oppm_assignments WHERE CohortID = :c ORDER BY CreatedAt');
    $a->execute(['c' => $c['CohortID']]);
    $cols = db()->prepare("SELECT GradeColumnID, Name, Weight, CloMode FROM grade_columns WHERE ClassID = :k AND Status = 'ACTIVE' ORDER BY SortOrder");
    $cols->execute(['k' => $c['ClassID']]);
    log_audit($me['userId'], $me['role'], 'oppmGvResults', 'oppm_cohort', (string) $c['CohortID'], null);
    api_ok(['assignments' => array_map(static fn ($r) => ['assignmentId' => $r['AssignmentID'], 'title' => $r['Title'], 'mode' => $r['Mode']], $a->fetchAll()),
            'columns' => array_map(static fn ($r) => ['columnId' => $r['GradeColumnID'], 'name' => $r['Name'], 'weight' => (float) $r['Weight'], 'cloMode' => $r['CloMode'] ?? 'NONE'], $cols->fetchAll()),
            'weights' => OPPM_WEIGHTS_DEFAULT] + oppm_results_rows((string) $c['CohortID']));
}

/** POST oppmGvPublish {token, cohortId, columnName, weight} — đẩy điểm cuối vào cột điểm của lớp gốc (chỉ SV). */
function action_oppm_gv_publish(array $params): void
{
    $me = oppm_teacher($params);
    $c = oppm_teacher_cohort($me, (string) ($params['cohortId'] ?? ''));
    $name = mb_substr(trim((string) ($params['columnName'] ?? '')), 0, 100);
    if ($name === '') { api_fail('Nhập tên cột điểm.'); return; }
    $weight = (float) ($params['weight'] ?? 0);
    if ($weight < 0 || $weight > 100) { api_fail('Trọng số cột từ 0 đến 100 (%).'); return; }
    $q = db()->prepare('SELECT CloMode FROM grade_columns WHERE ClassID = :k AND Name = :n');
    $q->execute(['k' => $c['ClassID'], 'n' => $name]);
    if ($q->fetchColumn() === 'DIRECT') { api_fail('Cột "' . $name . '" đang nhập điểm theo từng CLO (DIRECT). Chọn tên cột khác, hoặc đổi chế độ ở trang Nhập điểm & CLO.'); return; }
    $rows = db()->prepare("SELECT r.LearnerID, r.FinalScore, l.RefID FROM oppm_results r JOIN oppm_learners l ON l.LearnerID = r.LearnerID " .
                          "JOIN enrollments e ON e.StudentID = l.RefID AND e.ClassID = :k AND e.Status = 'ACTIVE' WHERE r.CohortID = :c AND l.Source = 'SV' AND r.FinalScore IS NOT NULL AND r.ComputedAt IS NOT NULL");
    $rows->execute(['k' => $c['ClassID'], 'c' => $c['CohortID']]);
    $list = $rows->fetchAll();
    if (!$list) { api_fail('Chưa có điểm cuối để đẩy. Bấm "Tính điểm" trước.'); return; }
    $res = db_transaction(static function (PDO $pdo) use ($c, $name, $weight, $list, $me): array {
        $col = grading_ensure_column($pdo, (string) $c['ClassID'], $name, $weight);
        foreach ($list as $r) grading_upsert_score($pdo, (string) $c['ClassID'], (string) $r['RefID'], $col['GradeColumnID'], (float) $r['FinalScore'], $me['userId']);
        $pdo->prepare('UPDATE oppm_results SET PublishedAt = NOW(), PublishedBy = :by WHERE CohortID = :c AND ComputedAt IS NOT NULL')->execute(['by' => $me['userId'], 'c' => $c['CohortID']]);
        return ['columnId' => $col['GradeColumnID'], 'created' => $col['created'], 'written' => count($list)];
    });
    log_audit($me['userId'], $me['role'], 'oppmGvPublish', 'oppm_cohort', (string) $c['CohortID'], $res + ['column' => $name, 'weight' => $weight]);
    api_ok($res);
}

/** GET oppmGvExport {token, cohortId} — CSV ẩn danh cho nghiên cứu: chỉ người học đồng ý nghiên cứu, mã giả hoá. */
function action_oppm_gv_export(array $params): void
{
    $me = oppm_teacher($params);
    $c = oppm_teacher_cohort($me, (string) ($params['cohortId'] ?? ''));
    $agr = oppm_agreement_active('LEARNER', (string) $c['Level']);
    $res = array_column(oppm_results_rows((string) $c['CohortID'])['rows'], null, 'learnerId');
    $salt = hash('sha256', (string) $c['CohortID'] . '|' . (string) $c['CreatedAt']);
    $head = ['ma_gia', 'G', 'f', 'I', 'Pre', 'C', 'K', 'T', 'Diem_cuoi', 'KC1', 'KC2', 'KC3', 'KC4', 'KN1', 'KN2', 'KN3', 'KN4', 'KN5', 'KN6', 'TD1', 'TD2', 'TD3', 'so_ky_G_duyet', 'so_hoat_dong'];
    $lines = [implode(',', $head)];
    $n = 0; $skipped = 0;
    $rowsOut = [];
    foreach (oppm_cohort_learners((string) $c['CohortID']) as $L) {
        $lid = (string) $L['LearnerID'];
        $acc = $agr ? oppm_acceptance((string) $agr['AgreementID'], 'LEARNER', $lid, (string) $c['CohortID']) : null;
        $ok = $acc && hash_equals((string) $acc['BodySha256'], (string) $agr['BodySha256']) && (int) $acc['ResearchOptIn'] === 1 && $acc['WithdrawnAt'] === null;
        if (!$ok) { $skipped++; continue; }
        $r = $res[$lid] ?? null; $d = $r['detail'] ?? [];
        $C = oppm_learner_basic((string) $c['CohortID'], $lid);
        $act = db()->prepare('SELECT COUNT(*) FROM oppm_activity WHERE CohortID = :c AND LearnerID = :l');
        $act->execute(['c' => $c['CohortID'], 'l' => $lid]);
        $lv = static fn (?array $x, string $k) => $x[$k]['final'] ?? '';
        $rowsOut[] = [substr(hash('sha256', $salt . $lid), 0, 10), $r['G'] ?? '', $r['fOverride'] ?? ($r['f'] ?? ''), $r['I'] ?? '', $r['pre'] ?? '', $C['c'] ?? '', $r['K'] ?? '', $r['T'] ?? '', $r['final'] ?? '',
                      $C['skills']['KC1'] ?? '', $C['skills']['KC2'] ?? '', $C['skills']['KC3'] ?? '', $C['skills']['KC4'] ?? '',
                      $lv($d['K'] ?? null, 'KN1'), $lv($d['K'] ?? null, 'KN2'), $lv($d['K'] ?? null, 'KN3'), $lv($d['K'] ?? null, 'KN4'), $lv($d['K'] ?? null, 'KN5'), $lv($d['K'] ?? null, 'KN6'),
                      $lv($d['T'] ?? null, 'TD1'), $lv($d['T'] ?? null, 'TD2'), $lv($d['T'] ?? null, 'TD3'), count($d['G']['periods'] ?? []), (int) $act->fetchColumn()];
        $n++;
    }
    usort($rowsOut, static fn ($a, $b) => strcmp($a[0], $b[0]));   // thứ tự theo mã giả, không theo MSSV
    foreach ($rowsOut as $row) $lines[] = implode(',', array_map(static fn ($v) => is_float($v) ? number_format($v, 2, '.', '') : (string) $v, $row));
    log_audit($me['userId'], $me['role'], 'oppmGvExport', 'oppm_cohort', (string) $c['CohortID'], ['rows' => $n, 'skippedNoConsent' => $skipped]);
    api_ok(['filename' => 'oppm-an-danh-' . preg_replace('/[^A-Za-z0-9]/', '', (string) $c['CohortID']) . '.csv', 'csv' => "\u{FEFF}" . implode("\r\n", $lines) . "\r\n",
            'rows' => $n, 'skippedNoConsent' => $skipped]);
}

/* ------------------------------------------------------------------ */
/* 5. Người học xem kết quả (sau khi GV đẩy điểm)                      */
/* ------------------------------------------------------------------ */

/** GET oppmMyResult {token, cohortId} */
function action_oppm_my_result(array $params): void
{
    [$me, $cohort] = oppm_learner_ctx($params);
    $st = db()->prepare('SELECT * FROM oppm_results WHERE CohortID = :c AND LearnerID = :l');
    $st->execute(['c' => $cohort['CohortID'], 'l' => $me['learnerId']]);
    $r = $st->fetch();
    oppm_log((string) $cohort['CohortID'], $me['learnerId'], 'viewed', 'result', null);
    if (!$r || $r['PublishedAt'] === null) { api_ok(['published' => false]); return; }
    $d = json_decode((string) $r['DetailJSON'], true) ?: [];
    $src = json_decode((string) $r['SourceJSON'], true) ?: [];
    // Lời khen / lời khuyên bạn cùng nhóm gửi: ẩn tên, xáo thứ tự
    $fb = [];
    if (!empty($src['group'])) {
        $p = db()->prepare('SELECT ScoresJSON FROM oppm_peer_reviews WHERE AssignmentID = :a AND RevieweeID = :l AND ReviewerID <> :l2 AND PeriodNo = 0');
        $p->execute(['a' => $src['group'], 'l' => $me['learnerId'], 'l2' => $me['learnerId']]);
        foreach ($p->fetchAll() as $x) { $j = json_decode((string) $x['ScoresJSON'], true); $fb[] = ['keep' => $j['keep'] ?? '', 'change' => $j['change'] ?? '']; }
        shuffle($fb);
    }
    $n = static fn ($v) => $v === null ? null : (float) $v;
    api_ok(['published' => true, 'publishedAt' => $r['PublishedAt'], 'final' => $n($r['FinalScore']),
            'G' => $n($r['GroupScore']), 'f' => $r['PeerFactorOverride'] !== null ? (float) $r['PeerFactorOverride'] : $n($r['PeerFactor']), 'I' => $n($r['IndividualScore']), 'pre' => $n($r['PreScore']),
            'C' => $n($r['BasicScore']), 'K' => $n($r['SkillScore']), 'T' => $n($r['AttitudeScore']), 'formula' => $d['formula'] ?? '', 'weights' => $src['weights'] ?? OPPM_WEIGHTS_DEFAULT,
            'kc' => $d['C']['skills'] ?? [], 'kn' => $d['K'] ?? [], 'td' => $d['T'] ?? [], 'periods' => $d['G']['periods'] ?? [], 'missing' => $d['missing'] ?? [],
            'labels' => ['kc' => OPPM_SKILLS, 'kn' => OPPM_KN, 'td' => OPPM_TD], 'feedback' => $fb]);
}
