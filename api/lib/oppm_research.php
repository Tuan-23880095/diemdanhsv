<?php
declare(strict_types=1);

/**
 * api/lib/oppm_research.php — OPPM giai đoạn 4: khảo sát cuối kỳ và kiểm định thang đánh giá (docs/04 mục 49, docs/09).
 *
 *   - Khảo sát (OPPM-KS-v1): thang SUS 10 câu (mức dễ dùng, Brooke 1996), mức hữu ích của 6 phần, 3 câu hỏi mở.
 *   - Kiểm định: độ tin cậy Cronbach α; đồng thuận hệ thống–giảng viên (kappa trọng số bậc hai, khớp đúng, khớp ±1);
 *     tự đánh giá so với bạn chấm; tương quan các thành phần điểm; tiến bộ đầu kỳ → cuối kỳ (Cohen d_z);
 *     phân tích câu trắc nghiệm KC (độ khó p, độ phân biệt điểm-hai-chuỗi); phân bố hệ số f; kết quả khảo sát.
 *   - CHỈ dùng dữ liệu người học đồng ý nghiên cứu (Thỏa thuận hiện hành, chưa rút lại) — docs/08 mục 4, 11.
 */

const OPPM_SURVEY_CODE = 'OPPM-KS-v1';
const OPPM_SUS = [
    'S1' => 'Tôi nghĩ tôi sẽ muốn dùng hệ thống này thường xuyên.',
    'S2' => 'Tôi thấy hệ thống phức tạp một cách không cần thiết.',
    'S3' => 'Tôi thấy hệ thống dễ dùng.',
    'S4' => 'Tôi nghĩ tôi cần người hỗ trợ kỹ thuật mới dùng được hệ thống này.',
    'S5' => 'Tôi thấy các chức năng của hệ thống gắn kết với nhau tốt.',
    'S6' => 'Tôi thấy hệ thống có quá nhiều chỗ không nhất quán.',
    'S7' => 'Tôi nghĩ hầu hết mọi người sẽ học cách dùng hệ thống này rất nhanh.',
    'S8' => 'Tôi thấy hệ thống rất rườm rà khi dùng.',
    'S9' => 'Tôi thấy rất tự tin khi dùng hệ thống.',
    'S10' => 'Tôi phải học nhiều thứ trước khi dùng được hệ thống này.',
];
const OPPM_USE = [
    'U1' => 'Phiếu OPPM một trang giúp tôi lập và theo dõi kế hoạch dự án.',
    'U2' => 'Sổ minh chứng nhiệm vụ giúp nhóm biết rõ ai làm gì, đến đâu.',
    'U3' => 'Biến cố mô phỏng giúp tôi tập xử lý tình huống phát sinh.',
    'U4' => 'Đánh giá chéo và hệ số đóng góp là công bằng.',
    'U5' => 'Các bài tập kỹ năng cơ bản (KC1–KC4) hữu ích cho việc học của tôi.',
    'U6' => 'Tôi sẽ dùng phiếu OPPM cho dự án hoặc bài tập lớn sau này.',
];
const OPPM_OPEN = ['O1' => 'Điều bạn thấy hữu ích nhất', 'O2' => 'Điều cần sửa hoặc làm rõ hơn', 'O3' => 'Góp ý khác (không bắt buộc)'];
const OPPM_LIKERT = [1 => 'Rất không đồng ý', 2 => 'Không đồng ý', 3 => 'Phân vân', 4 => 'Đồng ý', 5 => 'Rất đồng ý'];

/* ------------------------------------------------------------------ */
/* Thống kê thuần (không truy cập CSDL) — kiểm thử ở tools/smoke_oppm_gd4.php */
/* ------------------------------------------------------------------ */

function oppm_st_mean(array $x): ?float { return $x ? array_sum($x) / count($x) : null; }

/** Phương sai mẫu (n − 1). */
function oppm_st_var(array $x): ?float
{
    $n = count($x);
    if ($n < 2) return null;
    $m = array_sum($x) / $n;
    return array_sum(array_map(static fn ($v) => ($v - $m) ** 2, $x)) / ($n - 1);
}

function oppm_st_sd(array $x): ?float { $v = oppm_st_var($x); return $v === null ? null : sqrt($v); }

/** Hệ số tương quan Pearson của các cặp [x, y]; null nếu < 3 cặp hoặc một biến không đổi. */
function oppm_st_pearson(array $pairs): ?float
{
    $pairs = array_values(array_filter($pairs, static fn ($p) => $p[0] !== null && $p[1] !== null));
    $n = count($pairs);
    if ($n < 3) return null;
    $mx = array_sum(array_column($pairs, 0)) / $n; $my = array_sum(array_column($pairs, 1)) / $n;
    $sxy = 0.0; $sxx = 0.0; $syy = 0.0;
    foreach ($pairs as [$x, $y]) { $sxy += ($x - $mx) * ($y - $my); $sxx += ($x - $mx) ** 2; $syy += ($y - $my) ** 2; }
    return ($sxx > 0 && $syy > 0) ? $sxy / sqrt($sxx * $syy) : null;
}

/** Cronbach α trên ma trận [người][mục] — chỉ dùng dòng đủ mọi mục; null nếu < 3 dòng hoặc < 2 mục. */
function oppm_st_alpha(array $rows): ?array
{
    $rows = array_values(array_filter($rows, static fn ($r) => !in_array(null, $r, true)));
    $n = count($rows);
    $k = $n ? count($rows[0]) : 0;
    if ($n < 3 || $k < 2) return null;
    $itemVar = 0.0;
    for ($j = 0; $j < $k; $j++) $itemVar += oppm_st_var(array_column($rows, $j)) ?? 0.0;
    $totVar = oppm_st_var(array_map('array_sum', $rows));
    if (!$totVar) return ['alpha' => null, 'n' => $n, 'k' => $k];
    return ['alpha' => $k / ($k - 1) * (1 - $itemVar / $totVar), 'n' => $n, 'k' => $k];
}

/** Đồng thuận hai người chấm trên thang 1..$K: khớp đúng, khớp ±1, kappa trọng số bậc hai (QWK). */
function oppm_st_agreement(array $pairs, int $K = 4): ?array
{
    $pairs = array_values(array_filter($pairs, static fn ($p) => $p[0] !== null && $p[1] !== null));
    $n = count($pairs);
    if (!$n) return null;
    $O = array_fill(1, $K, array_fill(1, $K, 0.0));
    $ra = array_fill(1, $K, 0.0); $rb = array_fill(1, $K, 0.0);
    $exact = 0; $adj = 0;
    foreach ($pairs as [$a, $b]) {
        $a = max(1, min($K, (int) round($a))); $b = max(1, min($K, (int) round($b)));
        $O[$a][$b]++; $ra[$a]++; $rb[$b]++;
        if ($a === $b) $exact++;
        if (abs($a - $b) <= 1) $adj++;
    }
    $num = 0.0; $den = 0.0;
    for ($i = 1; $i <= $K; $i++) for ($j = 1; $j <= $K; $j++) {
        $w = (($i - $j) ** 2) / (($K - 1) ** 2);
        $num += $w * $O[$i][$j];
        $den += $w * $ra[$i] * $rb[$j] / $n;
    }
    return ['n' => $n, 'exact' => $exact / $n, 'adjacent' => $adj / $n, 'qwk' => $den > 0 ? 1 - $num / $den : null,
            'meanDiff' => array_sum(array_map(static fn ($p) => $p[0] - $p[1], $pairs)) / $n];
}

/** So sánh cặp (trước, sau): chênh lệch trung bình, độ lệch chuẩn, Cohen d_z, t, số cặp. */
function oppm_st_paired(array $pairs): ?array
{
    $pairs = array_values(array_filter($pairs, static fn ($p) => $p[0] !== null && $p[1] !== null));
    $n = count($pairs);
    if ($n < 2) return $n ? ['n' => $n, 'meanDiff' => $pairs[0][1] - $pairs[0][0], 'sd' => null, 'dz' => null, 't' => null] : null;
    $d = array_map(static fn ($p) => $p[1] - $p[0], $pairs);
    $m = array_sum($d) / $n; $sd = oppm_st_sd($d);
    return ['n' => $n, 'meanBefore' => oppm_st_mean(array_column($pairs, 0)), 'meanAfter' => oppm_st_mean(array_column($pairs, 1)),
            'meanDiff' => $m, 'sd' => $sd, 'dz' => $sd ? $m / $sd : null, 't' => $sd ? $m / ($sd / sqrt($n)) : null];
}

/** Phân tích câu trắc nghiệm: $resp = [người => [mã câu => 0/1]]. Độ khó p, độ phân biệt r điểm-hai-chuỗi (bỏ chính câu đó khỏi tổng). */
function oppm_st_items(array $resp): array
{
    $resp = array_values($resp);
    $n = count($resp);
    if (!$n) return [];
    $ids = array_keys($resp[0]);
    $out = [];
    foreach ($ids as $q) {
        $col = array_map(static fn ($r) => (int) ($r[$q] ?? 0), $resp);
        $p = array_sum($col) / $n;
        $rest = array_map(static fn ($r) => array_sum($r) - (int) ($r[$q] ?? 0), $resp);
        $r = oppm_st_pearson(array_map(null, $col, $rest));
        $flag = [];
        if ($p < 0.2) $flag[] = 'quá khó';
        if ($p > 0.9) $flag[] = 'quá dễ';
        if ($r !== null && $r < 0.2) $flag[] = 'phân biệt kém';
        $out[] = ['id' => $q, 'p' => $p, 'rpb' => $r, 'flags' => $flag];
    }
    return $out;
}

/** Điểm SUS 0–100: câu lẻ (điểm − 1), câu chẵn (5 − điểm), tổng × 2,5. */
function oppm_sus_score(array $sus): ?float
{
    $t = 0;
    for ($i = 1; $i <= 10; $i++) {
        $v = (int) ($sus['S' . $i] ?? 0);
        if ($v < 1 || $v > 5) return null;
        $t += $i % 2 ? $v - 1 : 5 - $v;
    }
    return $t * 2.5;
}

/** Diễn giải SUS theo thang tính từ của Bangor và cộng sự (2009). */
function oppm_sus_label(?float $s): string
{
    if ($s === null) return '';
    return $s >= 85 ? 'xuất sắc' : ($s >= 71 ? 'tốt' : ($s >= 51 ? 'tạm được' : 'kém'));
}

/** Làm tròn số trong mảng kết quả để trả về giao diện. */
function oppm_st_round($v, int $d = 3)
{
    if (is_float($v)) return round($v, $d);
    if (is_array($v)) return array_map(static fn ($x) => oppm_st_round($x, $d), $v);
    return $v;
}

/* ------------------------------------------------------------------ */
/* Khảo sát cuối kỳ                                                     */
/* ------------------------------------------------------------------ */

function oppm_survey_open(array $cohort): bool { return (int) ($cohort['SurveyOpen'] ?? 0) === 1; }

/** GET oppmSurvey {token, cohortId} */
function action_oppm_survey(array $params): void
{
    [$me, $cohort] = oppm_learner_ctx($params);
    $st = db()->prepare('SELECT AnswersJSON, UpdatedAt FROM oppm_surveys WHERE CohortID = :c AND LearnerID = :l AND Code = :k');
    $st->execute(['c' => $cohort['CohortID'], 'l' => $me['learnerId'], 'k' => OPPM_SURVEY_CODE]);
    $r = $st->fetch();
    api_ok(['open' => oppm_survey_open($cohort), 'code' => OPPM_SURVEY_CODE, 'sus' => OPPM_SUS, 'use' => OPPM_USE, 'open_q' => OPPM_OPEN, 'likert' => OPPM_LIKERT,
            'mine' => $r ? json_decode((string) $r['AnswersJSON'], true) : null, 'updatedAt' => $r['UpdatedAt'] ?? null]);
}

/** POST oppmSurveySubmit {token, cohortId, sus:{S1..S10}, use:{U1..U6}, open:{O1, O2, O3}} */
function action_oppm_survey_submit(array $params): void
{
    [$me, $cohort] = oppm_learner_ctx($params);
    if (!oppm_survey_open($cohort)) { api_fail('Giảng viên chưa mở (hoặc đã đóng) khảo sát.'); return; }
    $ans = ['sus' => [], 'use' => [], 'open' => []];
    foreach (['sus' => OPPM_SUS, 'use' => OPPM_USE] as $part => $items) {
        foreach (array_keys($items) as $k) {
            $v = (int) (((array) ($params[$part] ?? []))[$k] ?? 0);
            if ($v < 1 || $v > 5) { api_fail('Trả lời đủ mọi câu (' . $k . ').'); return; }
            $ans[$part][$k] = $v;
        }
    }
    foreach (array_keys(OPPM_OPEN) as $k) $ans['open'][$k] = mb_substr(trim((string) (((array) ($params['open'] ?? []))[$k] ?? '')), 0, 1500);
    if (oppm_words($ans['open']['O1']) < 5 || oppm_words($ans['open']['O2']) < 5) { api_fail('Hai câu hỏi mở đầu tiên: mỗi câu ít nhất 5 chữ.'); return; }
    $score = oppm_sus_score($ans['sus']);
    db()->prepare('INSERT INTO oppm_surveys (CohortID, LearnerID, Code, AnswersJSON, SusScore) VALUES (:c, :l, :k, :j, :s) ' .
                  'ON DUPLICATE KEY UPDATE AnswersJSON = VALUES(AnswersJSON), SusScore = VALUES(SusScore)')
        ->execute(['c' => $cohort['CohortID'], 'l' => $me['learnerId'], 'k' => OPPM_SURVEY_CODE, 'j' => oppm_json($ans), 's' => $score]);
    oppm_log((string) $cohort['CohortID'], $me['learnerId'], 'submitted', 'survey', OPPM_SURVEY_CODE);
    api_ok(['saved' => true]);
}

/** POST oppmGvSurveyOpen {token, cohortId, open} */
function action_oppm_gv_survey_open(array $params): void
{
    $me = oppm_teacher($params);
    $c = oppm_teacher_cohort($me, (string) ($params['cohortId'] ?? ''));
    $open = !empty($params['open']) ? 1 : 0;
    db()->prepare('UPDATE oppm_cohorts SET SurveyOpen = :o WHERE CohortID = :c')->execute(['o' => $open, 'c' => $c['CohortID']]);
    log_audit($me['userId'], $me['role'], 'oppmGvSurveyOpen', 'oppm_cohort', (string) $c['CohortID'], ['open' => $open]);
    api_ok(['surveyOpen' => $open === 1]);
}

/* ------------------------------------------------------------------ */
/* Kiểm định thang                                                      */
/* ------------------------------------------------------------------ */

/** LearnerID của người học trong lớp OPPM đã đồng ý nghiên cứu (Thỏa thuận hiện hành, chưa rút lại). */
function oppm_research_ids(array $c): array
{
    $agr = oppm_agreement_active('LEARNER', (string) $c['Level']);
    if (!$agr) return [];
    $out = [];
    foreach (oppm_cohort_learners((string) $c['CohortID']) as $L) {
        $acc = oppm_acceptance((string) $agr['AgreementID'], 'LEARNER', (string) $L['LearnerID'], (string) $c['CohortID']);
        if ($acc && hash_equals((string) $acc['BodySha256'], (string) $agr['BodySha256']) && (int) $acc['ResearchOptIn'] === 1 && $acc['WithdrawnAt'] === null) $out[] = (string) $L['LearnerID'];
    }
    return $out;
}

/** Dùng chung cho kiểm định và xuất dữ liệu dạng dài. */
function oppm_validity_data(array $c, array $ids, ?array $groupAsg): array
{
    $idSet = array_flip($ids);
    $in = $ids ? implode(',', array_fill(0, count($ids), '?')) : "''";
    // A. Phiếu: mức GV hiện hành (Seq lớn nhất) so với mức hệ thống, chỉ phiếu có ít nhất một thành viên đồng ý nghiên cứu
    $sheets = [];
    $q = db()->prepare("SELECT s.SheetID, s.PeriodNo, s.SysJSON, s.SysScore, s.FinalScore, p.ProjectID, p.TeamID, p.LearnerID, a.Mode FROM oppm_sheets s JOIN oppm_projects p ON p.ProjectID = s.ProjectID " .
                       "JOIN oppm_assignments a ON a.AssignmentID = p.AssignmentID WHERE a.CohortID = :c AND s.Status = 'FINAL'");
    $q->execute(['c' => $c['CohortID']]);
    foreach ($q->fetchAll() as $s) {
        $members = array_column(oppm_project_members($s), 'learnerId');
        if (!array_intersect($members, $ids)) continue;
        $sys = [];
        foreach ((json_decode((string) $s['SysJSON'], true)['nl'] ?? []) as $n) $sys[$n['code']] = (int) $n['level'];
        $sheets[] = ['sheetId' => $s['SheetID'], 'period' => (int) $s['PeriodNo'], 'mode' => $s['Mode'], 'gv' => oppm_sheet_gv_levels((string) $s['SheetID']), 'sys' => $sys,
                     'sysScore' => $s['SysScore'] !== null ? (float) $s['SysScore'] : null, 'final' => (float) $s['FinalScore']];
    }
    // B. Kỹ năng nhóm & thái độ theo dự án nhóm
    $skills = [];
    if ($groupAsg) foreach (oppm_skills_table($groupAsg)['rows'] as $r) if (isset($idSet[$r['learnerId']])) $skills[$r['learnerId']] = $r;
    // C. Kết quả tổng hợp
    $res = [];
    foreach (oppm_results_rows((string) $c['CohortID'])['rows'] as $r) if (isset($idSet[$r['learnerId']])) $res[$r['learnerId']] = $r;
    // D. Trắc nghiệm KC: lần nộp đầu tiên của mỗi người
    $quiz = [];
    if ($ids) {
        $x = db()->prepare("SELECT x.LearnerID, x.AnswersJSON, x.AttemptNo, e.ExerciseID, e.Code, e.Title, e.SkillCode, e.SchemaJSON FROM oppm_exercise_submissions x JOIN oppm_exercises e ON e.ExerciseID = x.ExerciseID " .
                           "WHERE x.CohortID = ? AND e.Kind = 'QUIZ' AND x.Status <> 'DRAFT' AND x.LearnerID IN ($in) ORDER BY x.AttemptNo");
        $x->execute(array_merge([$c['CohortID']], $ids));
        foreach ($x->fetchAll() as $s) {
            if (isset($quiz[$s['ExerciseID']]['resp'][$s['LearnerID']])) continue;
            $schema = json_decode((string) $s['SchemaJSON'], true) ?: [];
            $g = oppm_grade_quiz($schema, json_decode((string) $s['AnswersJSON'], true) ?: []);
            $quiz[$s['ExerciseID']] = $quiz[$s['ExerciseID']] ?? ['code' => $s['Code'], 'title' => $s['Title'], 'skill' => $s['SkillCode'], 'resp' => []];
            $quiz[$s['ExerciseID']]['resp'][$s['LearnerID']] = array_column(array_map(static fn ($i) => [$i['id'], $i['ok'] ? 1 : 0], $g['items']), 1, 0);
        }
    }
    // E. Khảo sát
    $surveys = [];
    if ($ids) {
        $sv = db()->prepare("SELECT LearnerID, AnswersJSON, SusScore FROM oppm_surveys WHERE CohortID = ? AND Code = ? AND LearnerID IN ($in)");
        $sv->execute(array_merge([$c['CohortID'], OPPM_SURVEY_CODE], $ids));
        foreach ($sv->fetchAll() as $r) $surveys[$r['LearnerID']] = ['answers' => json_decode((string) $r['AnswersJSON'], true), 'sus' => $r['SusScore'] !== null ? (float) $r['SusScore'] : null];
    }
    return ['sheets' => $sheets, 'skills' => $skills, 'results' => $res, 'quiz' => $quiz, 'surveys' => $surveys];
}

function oppm_validity(array $c, array $ids, ?array $groupAsg): array
{
    $D = oppm_validity_data($c, $ids, $groupAsg);
    $nlCodes = array_keys(OPPM_NL);
    // 1. Phiếu: đồng thuận hệ thống–GV từng NL, α trên NL1–NL6 (đơn vị = phiếu)
    $agree = [];
    foreach ($nlCodes as $k) $agree[$k] = oppm_st_agreement(array_map(static fn ($s) => [$s['sys'][$k] ?? null, $s['gv'][$k] ?? null], $D['sheets']));
    $agree['ALL'] = oppm_st_agreement(array_merge(...array_map(static fn ($s) => array_map(static fn ($k) => [$s['sys'][$k] ?? null, $s['gv'][$k] ?? null], $nlCodes), $D['sheets'] ?: [[]])) ?: []);
    $scoreAgree = oppm_st_pearson(array_map(static fn ($s) => [$s['sysScore'], $s['final']], $D['sheets']));
    $nlAlpha = oppm_st_alpha(array_map(static fn ($s) => array_map(static fn ($k) => $s['gv'][$k] ?? null, $nlCodes), $D['sheets']));
    $nlDist = [];
    foreach ($nlCodes as $k) { $nlDist[$k] = array_fill(1, 4, 0); foreach ($D['sheets'] as $s) if (isset($s['gv'][$k])) $nlDist[$k][$s['gv'][$k]]++; }
    // 2. KN/TD: α, phân bố, tự đánh giá so với bạn, hệ thống so với GV
    $kn = ['KN1', 'KN2', 'KN3', 'KN4', 'KN6']; $td = array_keys(OPPM_TD);
    $fin = static fn (array $r, string $k) => $r['criteria'][$k]['final'] ?? null;
    $knAlpha = oppm_st_alpha(array_map(static fn ($r) => array_map(static fn ($k) => $fin($r, $k), $kn), $D['skills']));
    $tdAlpha = oppm_st_alpha(array_map(static fn ($r) => array_map(static fn ($k) => $fin($r, $k), $td), $D['skills']));
    $selfPeer = []; $sysGv = []; $dist = [];
    foreach (array_merge(array_keys(OPPM_KN), $td) as $k) {
        $pairs = []; $pairs2 = []; $dist[$k] = array_fill(1, 4, 0);
        foreach ($D['skills'] as $r) {
            $c0 = $r['criteria'][$k] ?? null;
            if (!$c0) continue;
            if ($c0['final'] !== null) $dist[$k][max(1, min(4, (int) round($c0['final'])))]++;
            $peers = $c0['sources']['peers'] ?? [];
            if (($c0['sources']['self'] ?? null) !== null && $peers) $pairs[] = [(float) $c0['sources']['self'], array_sum($peers) / count($peers)];
            if (($c0['sources']['sys'] ?? null) !== null && $c0['gv'] !== null) $pairs2[] = [(float) $c0['sources']['sys'], (float) $c0['gv']];
        }
        if ($pairs) $selfPeer[$k] = ['n' => count($pairs), 'bias' => oppm_st_mean(array_map(static fn ($p) => $p[0] - $p[1], $pairs)), 'r' => oppm_st_pearson($pairs)];
        if ($pairs2) $sysGv[$k] = oppm_st_agreement($pairs2);
    }
    // 3. Hệ số f
    $fs = array_values(array_filter(array_map(static fn ($r) => $r['fRaw'], $D['skills']), static fn ($v) => $v !== null));
    $w = $groupAsg ? oppm_weights($groupAsg) : OPPM_WEIGHTS_DEFAULT;
    $fStats = $fs ? ['n' => count($fs), 'mean' => oppm_st_mean($fs), 'sd' => oppm_st_sd($fs), 'min' => min($fs), 'max' => max($fs),
                     'atMin' => count(array_filter($fs, static fn ($v) => $v <= $w['peer_min'])), 'atMax' => count(array_filter($fs, static fn ($v) => $v >= $w['peer_max']))] : null;
    // 4. Tương quan thành phần, tiến bộ đầu → cuối kỳ
    $parts = ['G', 'I', 'C', 'K', 'T', 'final'];
    $corr = [];
    foreach ($parts as $a) foreach ($parts as $b) $corr[$a][$b] = $a === $b ? 1.0 : oppm_st_pearson(array_map(static fn ($r) => [$r[$a], $r[$b]], $D['results']));
    $desc = [];
    foreach ($parts as $a) { $v = array_values(array_filter(array_column($D['results'], $a), static fn ($x) => $x !== null)); $desc[$a] = ['n' => count($v), 'mean' => oppm_st_mean($v), 'sd' => oppm_st_sd($v), 'min' => $v ? min($v) : null, 'max' => $v ? max($v) : null]; }
    $prepost = oppm_st_paired(array_map(static fn ($r) => [$r['pre'], $r['I']], $D['results']));
    // 5. Câu trắc nghiệm KC
    $items = [];
    foreach ($D['quiz'] as $eid => $q) {
        $totals = array_map('array_sum', $q['resp']);
        $items[] = ['exerciseId' => $eid, 'code' => $q['code'], 'title' => $q['title'], 'skill' => $q['skill'], 'n' => count($q['resp']),
                    'alpha' => oppm_st_alpha(array_map('array_values', array_values($q['resp']))), 'meanCorrect' => oppm_st_mean($totals), 'items' => oppm_st_items($q['resp'])];
    }
    // 6. Khảo sát
    $sus = array_values(array_filter(array_column($D['surveys'], 'sus'), static fn ($v) => $v !== null));
    $use = [];
    foreach (array_keys(OPPM_USE) as $k) { $v = array_values(array_filter(array_map(static fn ($s) => $s['answers']['use'][$k] ?? null, $D['surveys']))); $use[$k] = ['n' => count($v), 'mean' => oppm_st_mean($v), 'agree' => $v ? count(array_filter($v, static fn ($x) => $x >= 4)) / count($v) : null]; }
    $susAlpha = oppm_st_alpha(array_map(static function ($s): array {
        $o = [];
        for ($i = 1; $i <= 10; $i++) { $v = $s['answers']['sus']['S' . $i] ?? null; $o[] = $v === null ? null : ($i % 2 ? $v - 1 : 5 - $v); }
        return $o;
    }, array_values($D['surveys'])));
    $open = [];
    foreach ($D['surveys'] as $s) foreach (OPPM_OPEN as $k => $label) if (trim((string) ($s['answers']['open'][$k] ?? '')) !== '') $open[$k][] = $s['answers']['open'][$k];
    foreach ($open as &$list) shuffle($list);
    unset($list);
    $susMean = oppm_st_mean($sus);
    return oppm_st_round([
        'sheets' => ['n' => count($D['sheets']), 'agreement' => $agree, 'scoreR' => $scoreAgree, 'alpha' => $nlAlpha, 'dist' => $nlDist],
        'skills' => ['n' => count($D['skills']), 'alphaKN' => $knAlpha, 'alphaTD' => $tdAlpha, 'dist' => $dist, 'selfPeer' => $selfPeer, 'sysGv' => $sysGv, 'f' => $fStats],
        'results' => ['n' => count($D['results']), 'desc' => $desc, 'corr' => $corr, 'prepost' => $prepost],
        'quiz' => $items,
        'survey' => ['n' => count($D['surveys']), 'susMean' => $susMean, 'susSd' => oppm_st_sd($sus), 'susLabel' => oppm_sus_label($susMean), 'susAlpha' => $susAlpha, 'use' => $use, 'open' => $open],
    ]);
}

/** GET oppmGvValidity {token, cohortId, groupAsgId?} */
function action_oppm_gv_validity(array $params): void
{
    $me = oppm_teacher($params);
    $c = oppm_teacher_cohort($me, (string) ($params['cohortId'] ?? ''));
    $g = null;
    $gid = trim((string) ($params['groupAsgId'] ?? ''));
    $a = db()->prepare("SELECT AssignmentID, Title, Mode FROM oppm_assignments WHERE CohortID = :c ORDER BY CreatedAt");
    $a->execute(['c' => $c['CohortID']]);
    $asgs = $a->fetchAll();
    $groups = array_values(array_filter($asgs, static fn ($x) => $x['Mode'] === 'GROUP'));
    if ($gid === '' && $groups) $gid = (string) $groups[0]['AssignmentID'];
    if ($gid !== '') { $g = oppm_assignment($gid); if ((string) $g['CohortID'] !== (string) $c['CohortID'] || $g['Mode'] !== 'GROUP') { api_fail('Bài giao không phải dự án nhóm của lớp này.'); return; } }
    $ids = oppm_research_ids($c);
    $total = count(oppm_cohort_learners((string) $c['CohortID']));
    $out = ['consented' => count($ids), 'learners' => $total, 'groupAsgId' => $gid, 'surveyOpen' => oppm_survey_open($c),
            'groups' => array_map(static fn ($x) => ['assignmentId' => $x['AssignmentID'], 'title' => $x['Title']], $groups),
            'labels' => ['nl' => OPPM_NL, 'kn' => OPPM_KN, 'td' => OPPM_TD, 'use' => OPPM_USE, 'open' => OPPM_OPEN]];
    $out['stats'] = $ids ? oppm_validity($c, $ids, $g) : null;
    log_audit($me['userId'], $me['role'], 'oppmGvValidity', 'oppm_cohort', (string) $c['CohortID'], ['consented' => count($ids)]);
    api_ok($out);
}

/**
 * GET oppmGvExportLong {token, cohortId, groupAsgId?} — dữ liệu nghiên cứu dạng dài (một dòng một quan sát):
 * ma_gia, nhom_gia, loai (NL_<chế độ>|KN|TD|KC_ITEM|KHAO_SAT|THANH_PHAN), tieu_chi, ky, nguon (SYS|GV|SELF|PEER|FINAL|SV), gia_tri.
 * Chỉ người đồng ý nghiên cứu; mã giả theo lớp, nhóm giả hoá.
 */
function action_oppm_gv_export_long(array $params): void
{
    $me = oppm_teacher($params);
    $c = oppm_teacher_cohort($me, (string) ($params['cohortId'] ?? ''));
    $gid = trim((string) ($params['groupAsgId'] ?? ''));
    $g = null;
    if ($gid !== '') { $g = oppm_assignment($gid); if ((string) $g['CohortID'] !== (string) $c['CohortID'] || $g['Mode'] !== 'GROUP') { api_fail('Bài giao không phải dự án nhóm của lớp này.'); return; } }
    $ids = oppm_research_ids($c);
    $salt = hash('sha256', (string) $c['CohortID'] . '|' . (string) $c['CreatedAt']);
    $pseudo = static fn (string $id, string $p = '') => $p . substr(hash('sha256', $salt . $id), 0, 10);
    $D = oppm_validity_data($c, $ids, $g);
    $rows = [];
    $add = static function (string $who, string $team, string $kind, string $code, $period, string $src, $val) use (&$rows): void {
        if ($val === null || $val === '') return;
        $rows[] = [$who, $team, $kind, $code, $period === null ? '' : (string) $period, $src, is_float($val) ? number_format($val, 3, '.', '') : (string) $val];
    };
    foreach ($D['sheets'] as $s) {
        $unit = $pseudo($s['sheetId'], 'P'); $kind = 'NL_' . $s['mode'];      // đơn vị = một phiếu (nhóm hoặc cá nhân)
        foreach ($s['sys'] as $k => $v) $add($unit, '', $kind, $k, $s['period'], 'SYS', $v);
        foreach ($s['gv'] as $k => $v) $add($unit, '', $kind, $k, $s['period'], 'GV', $v);
        $add($unit, '', $kind, 'DIEM_PHIEU', $s['period'], 'GV', $s['final']);
    }
    foreach ($D['skills'] as $lid => $r) {
        $who = $pseudo($lid); $team = $pseudo((string) $r['team'], 'N');
        foreach ($r['criteria'] as $k => $cr) {
            $kind = str_starts_with($k, 'TD') ? 'TD' : 'KN';
            $add($who, $team, $kind, $k, null, 'SELF', $cr['sources']['self'] ?? null);
            foreach (($cr['sources']['peers'] ?? []) as $i => $p) $add($who, $team, $kind, $k, null, 'PEER' . ($i + 1), $p);
            $add($who, $team, $kind, $k, null, 'SYS', $cr['sources']['sys'] ?? null);
            $add($who, $team, $kind, $k, null, 'GV', $cr['gv']);
            $add($who, $team, $kind, $k, null, 'FINAL', $cr['final']);
        }
        $add($who, $team, 'THANH_PHAN', 'f_tinh', null, 'SYS', $r['fRaw']);
    }
    foreach ($D['results'] as $lid => $r) foreach (['G', 'f', 'I', 'pre', 'C', 'K', 'T', 'final'] as $k) $add($pseudo($lid), isset($D['skills'][$lid]) ? $pseudo((string) $D['skills'][$lid]['team'], 'N') : '', 'THANH_PHAN', $k, null, 'FINAL', $k === 'f' ? ($r['fOverride'] ?? $r['f']) : $r[$k]);
    foreach ($D['quiz'] as $q) foreach ($q['resp'] as $lid => $items) foreach ($items as $qid => $ok) $add($pseudo($lid), '', 'KC_ITEM', $q['code'] . '.' . $qid, null, 'SV', $ok);
    foreach ($D['surveys'] as $lid => $s) {
        foreach (($s['answers']['sus'] ?? []) as $k => $v) $add($pseudo($lid), '', 'KHAO_SAT', $k, null, 'SV', $v);
        foreach (($s['answers']['use'] ?? []) as $k => $v) $add($pseudo($lid), '', 'KHAO_SAT', $k, null, 'SV', $v);
        $add($pseudo($lid), '', 'KHAO_SAT', 'SUS', null, 'SV', $s['sus']);
    }
    usort($rows, static fn ($a, $b) => [$a[2], $a[0], $a[3], $a[5]] <=> [$b[2], $b[0], $b[3], $b[5]]);
    $csv = "\u{FEFF}ma_gia,nhom_gia,loai,tieu_chi,ky,nguon,gia_tri\r\n" . implode('', array_map(static fn ($r) => implode(',', $r) . "\r\n", $rows));
    log_audit($me['userId'], $me['role'], 'oppmGvExportLong', 'oppm_cohort', (string) $c['CohortID'], ['learners' => count($ids), 'rows' => count($rows)]);
    api_ok(['filename' => 'oppm-nghien-cuu-dang-dai-' . preg_replace('/[^A-Za-z0-9]/', '', (string) $c['CohortID']) . '.csv', 'csv' => $csv, 'rows' => count($rows), 'learners' => count($ids)]);
}
