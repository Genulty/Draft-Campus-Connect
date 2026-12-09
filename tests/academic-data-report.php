<?php
// Read-only validation report for undergraduate academic data (before/after a rebuild).
//   DB_SOCKET=... php tests/academic-data-report.php [--json]
// Every number comes from the database through the application's own functions.
declare(strict_types=1);

$socket = getenv('DB_SOCKET') ?: '';
if (!str_contains($socket, '/campus-student-review-db.')) { fwrite(STDERR, "Point DB_SOCKET at a disposable fixture.\n"); exit(2); }
putenv('CAMPUS_CONFIG=' . dirname($socket) . '/unused.php'); putenv('DB_HOST=localhost'); putenv('DB_USER=root'); putenv('DB_PASSWORD=');
require __DIR__ . '/../api/db.php';
require __DIR__ . '/../api/actions.php';
require __DIR__ . '/../api/views.php';

function lvl(string $code): int { return (int) substr(preg_replace('/\D/', '', $code), 0, 1); }
const NEED = [2 => 'Sophomore', 3 => 'Junior', 4 => 'Senior'];
const RANK = ['Freshman' => 1, 'Sophomore' => 2, 'Junior' => 3, 'Senior' => 4];
$allows = static fn (string $standing, string $code) => !isset(NEED[lvl($code)]) || RANK[$standing] >= RANK[NEED[lvl($code)]];

$r = ['database_date' => one('SELECT CURDATE() AS d')['d']];
$ids = array_map('intval', array_column(rows("SELECT student_ID FROM Student WHERE student_Type = 'Undergraduate' ORDER BY student_ID"), 'student_ID'));
$r['undergraduates'] = count($ids);
$by = [];
$prereqs = [];
foreach (rows('SELECT course_ID, prerequisite_Course_ID AS id, min_Grade_Req AS min FROM Course_Prerequisite') as $p) $prereqs[$p['course_ID']][] = $p;
$hist = ['standing' => 0, 'prerequisite' => 0];
$filler = 0; // Junior/Senior current or future registrations in 1000-level courses that apply to no open requirement
$openCodes = static function (array $audit): array {
    $codes = [];
    foreach ($audit['programs'] as $p) foreach ($p['requirements'] as $q) if ($q['status'] !== 'Completed') $codes[$q['code']] = true;
    foreach ($audit['gen_ed'] as $g) if ($g['status'] !== 'Completed') foreach ($g['options'] as $o) $codes[$o['code']] = true;
    foreach (['major_electives', 'free_electives', 'diversity'] as $k) if (($audit[$k]['status'] ?? 'Completed') !== 'Completed') foreach ($audit[$k]['options'] ?? [] as $o) $codes[$o['code']] = true;
    foreach ($audit['liberal_arts']['courses'] ?? [] as $c) $codes[$c['code']] = true;
    return $codes;
};
$curr = ['standing' => 0, 'prerequisite' => 0];
$capInvalid = $capValid = [];
$audits = ['stored_credit_mismatch' => 0, 'review_items' => 0, 'label_mismatch' => 0];
$genEdBy = [];
$springNeed = [];
$examples = [];
foreach ($ids as $id) {
    $audit = loadDegreeAudit($id);
    $earned = (int) $audit['credits']['earned_provisional'];
    $standing = undergraduateClassYear($earned);
    $by[$standing][] = $earned;
    $stored = one('SELECT student_Year FROM Student WHERE student_ID = ?', [$id])['student_Year'];
    if ($stored !== $standing) $audits['label_mismatch']++;
    $audits['review_items'] += count($audit['review']);
    if (array_filter($audit['review'], static fn ($x) => str_contains($x['reason'], 'Stored student credit total'))) $audits['stored_credit_mismatch']++;
    $done = count(array_filter($audit['gen_ed'], static fn ($g) => $g['status'] === 'Completed'));
    $genEdBy[$standing][] = [$done, count($audit['gen_ed'])];

    $history = studentTranscriptAttempts($id);
    foreach ($history as $a) {
        $before = array_values(array_filter($history, static fn ($b) => $b['term_start'] < $a['term_start']));
        [, $then] = evaluateTranscriptCredits($before, $a['term_start']);
        if (!$allows(undergraduateClassYear(array_sum($then)), $a['code'])) $hist['standing']++;
        foreach ($prereqs[$a['code']] ?? [] as $p) {
            $ok = array_filter($before, static fn ($b) => $b['code'] === $p['id'] && auditGradeRank($b['grade']) > 0 && auditGradeRank($b['grade']) >= auditGradeRank($p['min']));
            if (!$ok) $hist['prerequisite']++;
        }
    }
    $regs = capstoneOpenRegistrations($id);
    $open = $openCodes($audit);
    foreach ($regs as $g) if (RANK[$standing] >= 3 && lvl($g['code']) === 1 && !isset($open[$g['code']])) $filler++;
    foreach ($regs as $g) {
        if (!$allows($standing, $g['code'])) $curr['standing']++;
        if (missingRegistrationPrerequisites($id, $g['code'])) $curr['prerequisite']++;
        if (isSeniorCapstone($g['code'])) {
            if (capstoneIneligibility($id, $g['code'], $g, $regs) === null) $capValid[] = $id; else $capInvalid[] = $id;
        }
    }
    if (!isset($examples[$standing]) || ($standing === 'Junior' && $id === 100001)) $examples[$standing] = $id;
    // Projected Spring 2027 need: open requirements this student will qualify for once Fall 2026 is graded.
    $fallCodes = array_column(rows("SELECT cs.course_ID FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN WHERE e.student_ID = ? AND cs.semester_ID = 'FA26'", [$id]), 'course_ID');
    if (!one('SELECT 1 AS ok FROM Student_Hold WHERE student_ID = ?', [$id]) && !array_intersect($fallCodes, SENIOR_CAPSTONE_COURSES)) {
        $projected = $earned + (int) one("SELECT COALESCE(SUM(c.course_Credits), 0) AS n FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN JOIN Course c ON c.course_ID = cs.course_ID WHERE e.student_ID = ? AND cs.semester_ID = 'FA26'", [$id])['n'];
        $need = [];
        foreach ($audit['programs'] as $p) foreach ($p['requirements'] as $q) if ($q['status'] === 'Not completed' && $q['course'] === null) $need[$q['code']] = true;
        foreach ($audit['gen_ed'] as $g) if ($g['status'] !== 'Completed' && !($g['status'] === 'In progress' && ($g['course']['semester_id'] ?? null) === 'SP27')) foreach ($g['options'] as $o) $need[$o['code']] = true;
        foreach (array_keys($need) as $code) {
            if (in_array($code, $fallCodes, true) || !$allows(undergraduateClassYear($projected), $code)) continue;
            if (array_diff(array_column(missingRegistrationPrerequisites($id, $code), 'id'), $fallCodes)) continue;
            $springNeed[$code] = ($springNeed[$code] ?? 0) + 1;
        }
    }
}
foreach ($by as $s => $list) $r['standing'][$s] = ['students' => count($list), 'min' => min($list), 'max' => max($list), 'avg' => round(array_sum($list) / count($list), 1)];
uksort($r['standing'], static fn ($a, $b) => RANK[$a] <=> RANK[$b]);
foreach ($genEdBy as $s => $list) $r['gen_ed_by_standing'][$s] = ['avg_completed' => round(array_sum(array_column($list, 0)) / count($list), 1) . ' of ' . $list[0][1],
    'all_completed_pct' => round(100 * count(array_filter($list, static fn ($x) => $x[0] === $x[1])) / count($list))];
uksort($r['gen_ed_by_standing'], static fn ($a, $b) => RANK[$a] <=> RANK[$b]);
$r['historical_sequencing_violations'] = $hist;
$r['current_future_violations'] = $curr + ['upper_level_unrelated_lower_level' => $filler];
$r['capstone'] = ['invalid' => count($capInvalid), 'valid' => count($capValid), 'valid_students' => $capValid];
$r['degree_audit'] = $audits;

// Documented reasons a full-time student may be under 12 credits in a term.
$exception = static function (int $id, string $t) {
    $asOf = $t === 'FA26' ? '2026-08-24' : one('SELECT CURDATE() AS d')['d'];
    if (one('SELECT 1 AS ok FROM Student_Hold WHERE student_ID = ? AND hold_Date <= ?', [$id, $asOf])) return 'hold at registration';
    if ($t === 'SP27' && one("SELECT 1 AS ok FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN WHERE e.student_ID = ? AND cs.semester_ID = 'FA26' AND cs.course_ID IN ('" . implode("','", SENIOR_CAPSTONE_COURSES) . "')", [$id])) return 'graduates in Fall 2026';
    $regs = array_values(array_filter(capstoneOpenRegistrations($id), static fn ($r) => $r['semester_id'] === $t));
    foreach ($regs as $r) if (isSeniorCapstone($r['code']) && capstoneIneligibility($id, $r['code'], $r, capstoneOpenRegistrations($id)) === null) return 'final semester needs fewer credits';
    $d = loadDegreeAudit($id)['degree_requirements'] ?? null;
    if ($d && $d['credits_required'] !== null && $d['status'] === 'Credit target met' && !array_filter($d['checklist'], static fn ($i) => $i['status'] !== 'Completed')) return 'degree requirements complete';
    return null;
};
foreach (['FA26', 'SP27'] as $t) {
    $loads = rows("SELECT u.student_ID, u.undergraduate_Student_Type AS type, COALESCE(SUM(c.course_Credits), 0) AS credits,
        EXISTS (SELECT 1 FROM Student_Hold h WHERE h.student_ID = u.student_ID) AS held
      FROM Undergraduate_Student u LEFT JOIN Enrollment e ON e.student_ID = u.student_ID
      LEFT JOIN Course_Section cs ON cs.CRN = e.CRN AND cs.semester_ID = ? LEFT JOIN Course c ON c.course_ID = cs.course_ID
      GROUP BY u.student_ID, u.undergraduate_Student_Type", [$t]);
    $ft = array_filter($loads, static fn ($l) => $l['type'] === 'Full-time');
    $below = array_filter($ft, static fn ($l) => (int) $l['credits'] < 12);
    $reasons = [];
    foreach ($below as $l) { $why = $exception((int) $l['student_ID'], $t) ?? 'UNEXPLAINED'; $reasons[$why][] = (int) $l['student_ID']; }
    $r['load'][$t]['below_12_by_reason'] = array_map(static fn ($ids) => count($ids), $reasons);
    if (isset($reasons['UNEXPLAINED'])) $r['load'][$t]['unexplained_students'] = array_slice($reasons['UNEXPLAINED'], 0, 20);
    $r['load'][$t] += ['full_time' => count($ft), 'full_time_below_12' => count($below), 'below_12_with_hold' => count(array_filter($below, static fn ($l) => $l['held'])),
        'full_time_avg_credits' => round(array_sum(array_column($ft, 'credits')) / max(1, count($ft)), 1),
        'part_time_over_8' => count(array_filter($loads, static fn ($l) => $l['type'] === 'Part-time' && (int) $l['credits'] > 8))];
    $sec = rows("SELECT cs.CRN, COUNT(e.student_ID) AS n FROM Course_Section cs JOIN Course c USING (course_ID) LEFT JOIN Enrollment e ON e.CRN = cs.CRN
        WHERE cs.semester_ID = ? AND c.course_Type = 'Undergraduate' GROUP BY cs.CRN", [$t]);
    if ($t === 'SP27') {
        $codeOf = array_column(rows("SELECT CRN, course_ID FROM Course_Section WHERE semester_ID = 'SP27'"), 'course_ID', 'CRN');
        $pending = array_filter($sec, static fn ($s) => $s['n'] < 5 && $s['n'] + ($springNeed[$codeOf[$s['CRN']]] ?? 0) >= 5);
        $r['sections'][$t]['below_5_pending_fall_grades'] = count($pending);
        $r['sections'][$t]['below_5_genuinely_low'] = count(array_filter($sec, static fn ($s) => $s['n'] < 5)) - count($pending);
    }
    $r['sections'][$t] = ($r['sections'][$t] ?? []) + ['undergraduate_sections' => count($sec), 'below_5' => count(array_filter($sec, static fn ($s) => $s['n'] < 5)),
        'empty' => count(array_filter($sec, static fn ($s) => $s['n'] == 0)), 'above_10' => count(array_filter($sec, static fn ($s) => $s['n'] > 10))];
}
$past = rows("SELECT cs.CRN, COUNT(e.student_ID) AS n FROM Course_Section cs JOIN Course c USING (course_ID) JOIN Semester s USING (semester_ID)
    LEFT JOIN Enrollment e ON e.CRN = cs.CRN WHERE s.start_Date < '2026-08-26' AND c.course_Type = 'Undergraduate' GROUP BY cs.CRN");
$r['sections']['past_terms'] = ['undergraduate_sections' => count($past), 'below_5' => count(array_filter($past, static fn ($s) => $s['n'] < 5)), 'above_10' => count(array_filter($past, static fn ($s) => $s['n'] > 10))];
// Scheduling rules for every term: teaching load, faculty / room / student time conflicts (lectures and labs).
$overlap = 'JOIN Time_Slot_Day d1 ON d1.time_Slot_ID = a.time_Slot_ID JOIN Time_Slot_Day d2 ON d2.time_Slot_ID = b.time_Slot_ID AND d2.day_ID = d1.day_ID
    JOIN Time_Slot_Period q1 ON q1.time_Slot_ID = a.time_Slot_ID JOIN Period p1 ON p1.period_ID = q1.period_ID
    JOIN Time_Slot_Period q2 ON q2.time_Slot_ID = b.time_Slot_ID JOIN Period p2 ON p2.period_ID = q2.period_ID
    WHERE a.semester_ID = b.semester_ID AND (a.CRN < b.CRN OR (a.CRN = b.CRN AND a.time_Slot_ID < b.time_Slot_ID)) AND p1.start_Time < p2.end_Time AND p2.start_Time < p1.end_Time';
$r['scheduling'] = one("SELECT
    (SELECT COUNT(*) FROM (SELECT cs.faculty_ID, cs.semester_ID, COUNT(*) n, f.faculty_Type FROM Course_Section cs JOIN Faculty f USING (faculty_ID)
       GROUP BY cs.faculty_ID, cs.semester_ID, f.faculty_Type HAVING n > IF(f.faculty_Type = 'Full-time', 2, 1)) x) AS teaching_load_violations,
    (SELECT COUNT(DISTINCT a.CRN, b.CRN) FROM " . MEETINGS . " a JOIN " . MEETINGS . " b ON b.faculty_ID = a.faculty_ID $overlap) AS faculty_conflicts,
    (SELECT COUNT(DISTINCT a.CRN, b.CRN) FROM " . MEETINGS . " a JOIN " . MEETINGS . " b ON b.room_ID = a.room_ID $overlap) AS room_conflicts,
    (SELECT COUNT(*) FROM Course_Section cs JOIN Course c USING (course_ID) JOIN Semester s USING (semester_ID) WHERE c.course_Type = 'Undergraduate'
       AND c.course_Credits = 3 AND s.start_Date >= '2026-08-26' AND cs.time_Slot_ID NOT IN (SELECT time_Slot_ID FROM Time_Slot_Period tp JOIN Period p USING (period_ID)
       WHERE TIME_TO_SEC(p.end_Time) - TIME_TO_SEC(p.start_Time) = 4800 GROUP BY time_Slot_ID HAVING COUNT(*) = 1)) AS three_credit_not_80_min,
    (SELECT COUNT(*) FROM Course_Section cs JOIN Course c USING (course_ID) WHERE c.course_Credits = 4 AND NOT EXISTS (SELECT 1 FROM Course_Section_Lab l WHERE l.CRN = cs.CRN)
       AND cs.semester_ID IN ('FA26', 'SP27')) AS four_credit_without_lab,
    (SELECT COUNT(*) FROM Course_Section cs JOIN Course c USING (course_ID) WHERE NOT EXISTS (SELECT 1 FROM Faculty_Department fd WHERE fd.faculty_ID = cs.faculty_ID AND fd.dept_ID = c.dept_ID)
       AND cs.semester_ID IN ('FA26', 'SP27')) AS faculty_outside_department");
$studentConflicts = 0;
foreach (rows("SELECT e.student_ID, cs.semester_ID, GROUP_CONCAT(e.CRN) AS crns FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN WHERE e.grade IS NULL GROUP BY e.student_ID, cs.semester_ID") as $g) {
    $studentConflicts += (int) one("SELECT COUNT(DISTINCT a.CRN, b.CRN) AS n FROM " . MEETINGS . " a JOIN " . MEETINGS . " b ON a.CRN <> b.CRN $overlap AND a.CRN IN ({$g['crns']}) AND b.CRN IN ({$g['crns']})")['n'];
}
$r['scheduling']['student_conflicts_current_future'] = $studentConflicts;
foreach (['FA26', 'SP27'] as $t) foreach (rows("SELECT SUBSTRING(REGEXP_REPLACE(cs.course_ID, '[A-Z]', ''), 1, 1) AS lvl, COUNT(*) AS sections, SUM(cs.max_Seats) AS seats,
    SUM(cs.max_Seats - cs.available_Seats) AS used FROM Course_Section cs JOIN Course c USING (course_ID) WHERE cs.semester_ID = ? AND c.course_Type = 'Undergraduate' GROUP BY lvl ORDER BY lvl", [$t]) as $l)
    $r['availability'][$t][$l['lvl'] . '000-level'] = "{$l['sections']} sections, {$l['used']}/{$l['seats']} seats";
$grades = rows("SELECT h.grade, COUNT(*) AS n FROM Student_History h JOIN Student s USING (student_ID) WHERE s.student_Type = 'Undergraduate' GROUP BY h.grade");
$total = array_sum(array_column($grades, 'n'));
foreach (AUDIT_GRADES as $g) $r['grades'][$g] = round(100 * (int) (array_column($grades, 'n', 'grade')[$g] ?? 0) / max(1, $total), 1);
$r['grades'] = array_reverse($r['grades'], true) + ['attempts' => $total,
    'students_with_a_failure' => (int) one("SELECT COUNT(DISTINCT h.student_ID) AS n FROM Student_History h JOIN Student s USING (student_ID) WHERE s.student_Type = 'Undergraduate' AND h.grade = 'F'")['n'],
    'repeated_courses' => (int) one("SELECT COUNT(*) AS n FROM (SELECT h.student_ID, h.course_ID FROM Student_History h JOIN Student s USING (student_ID) WHERE s.student_Type = 'Undergraduate' GROUP BY h.student_ID, h.course_ID HAVING COUNT(*) > 1) x")['n']];
$r['terms'] = array_column(rows('SELECT semester_ID FROM Semester ORDER BY start_Date'), 'semester_ID');

// Attendance and rosters: every attendance row belongs to a registration; every Fall 2026 registration has attendance;
// Faculty roster rows equal enrollments for each Fall 2026 section; Faculty_History covers every past section.
$r['consistency'] = one("SELECT
    (SELECT COUNT(*) FROM Attendance a LEFT JOIN Enrollment e ON e.student_ID = a.student_ID AND e.CRN = a.CRN WHERE e.CRN IS NULL) AS attendance_without_registration,
    (SELECT COUNT(*) FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN WHERE cs.semester_ID = 'FA26'
       AND NOT EXISTS (SELECT 1 FROM Attendance a WHERE a.student_ID = e.student_ID AND a.CRN = e.CRN)) AS fall_registration_without_attendance,
    (SELECT COUNT(*) FROM Student_History h LEFT JOIN Enrollment e ON e.student_ID = h.student_ID AND e.CRN = h.CRN WHERE e.grade IS NULL OR e.grade <> h.grade) AS transcript_enrollment_mismatch,
    (SELECT COUNT(*) FROM Course_Section cs JOIN Semester s USING (semester_ID) WHERE s.start_Date < '2026-08-26'
       AND EXISTS (SELECT 1 FROM Enrollment e WHERE e.CRN = cs.CRN) AND NOT EXISTS (SELECT 1 FROM Faculty_History f WHERE f.CRN = cs.CRN)) AS past_section_without_faculty_history,
    (SELECT COUNT(*) FROM Course_Section cs WHERE cs.available_Seats <> cs.max_Seats - (SELECT COUNT(*) FROM Enrollment e WHERE e.CRN = cs.CRN)) AS seat_count_mismatch");
$mismatch = 0;
foreach (rows("SELECT DISTINCT faculty_ID FROM Course_Section WHERE semester_ID = 'FA26'") as $f) {
    $view = viewTeaching(['id' => (int) $f['faculty_ID'], 'role' => 'Faculty', 'name' => 'Report'], ['semester' => 'FA26']);
    foreach ($view['blocks'] as $b) if (preg_match('/^Roster: \S+ \(CRN (\d+)\)$/', $b['title'] ?? '', $m)) {
        if (count($b['rows']) !== (int) one('SELECT COUNT(*) AS n FROM Enrollment WHERE CRN = ?', [(int) $m[1]])['n']) $mismatch++;
    }
}
$r['consistency']['faculty_roster_mismatch'] = $mismatch;
$r['examples'] = $examples;
echo json_encode($r, JSON_PRETTY_PRINT), "\n";
