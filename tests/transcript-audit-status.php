<?php
// Transcript and Degree Audit status lifecycle through the real actions, on a disposable fixture started from this
// checkout (tests/statdept-demo.sh or student-review-demo.sh, rebuilt or seed data). Every change is undone at the end.
//   register -> In progress (with its semester) and an "In Progress" transcript row; drop -> back to Not completed;
//   qualifying final grade -> Completed and the row moves to Completed courses; grade below the minimum -> not
//   Completed; a repeat registration never reverts Completed; registrations never change earned credits, GPA,
//   courses completed or standing. Exactly three statuses on every evaluated requirement.
// Usage: DB_SOCKET=$(cat ../integration-<port>.socket) php tests/transcript-audit-status.php
declare(strict_types=1);

$socket = getenv('DB_SOCKET') ?: '';
if (!str_contains($socket, '/campus-student-review-db.') || !is_file(dirname($socket) . '/statdept-owner.json')
    || json_decode((string) file_get_contents(dirname($socket) . '/statdept-owner.json'), true)['worktree'] !== realpath(__DIR__ . '/..')) {
    fwrite(STDERR, "Point DB_SOCKET at a disposable fixture started from this checkout.\n");
    exit(2);
}
putenv('CAMPUS_CONFIG=' . dirname($socket) . '/unused.php'); putenv('DB_HOST=localhost'); putenv('DB_USER=root'); putenv('DB_PASSWORD=');
require __DIR__ . '/../api/db.php';
require __DIR__ . '/../api/actions.php';
require __DIR__ . '/../api/views.php';

$checks = 0;
function check(bool $ok, string $message): void { global $checks; if (!$ok) throw new RuntimeException("FAIL: $message"); $checks++; }
$fingerprint = static fn () => json_encode([
    one("SELECT COUNT(*) AS n, BIT_XOR(CRC32(CONCAT_WS('|', student_ID, CRN, semester_ID, IFNULL(grade, '-')))) AS x FROM Student_History"),
    one("SELECT COUNT(*) AS n, BIT_XOR(CRC32(CONCAT_WS('|', student_ID, CRN, IFNULL(grade, '-')))) AS x FROM Enrollment"),
    one("SELECT BIT_XOR(CRC32(CONCAT_WS('|', CRN, available_Seats))) AS x FROM Course_Section")]);
$before = $fingerprint();

$id = 100001;
$requirement = static function (string $code, ?int $who = null) use ($id): ?array {
    foreach (loadDegreeAudit($who ?? $id)['programs'] as $p) foreach ($p['requirements'] as $r) if ($r['code'] === $code) return $r;
    return null;
};
$transcript = static function (?int $who = null) use ($id): array {
    $blocks = transcriptBlocks($who ?? $id);
    return ['stats' => array_column($blocks[0]['items'], 'value', 'label'), 'completed' => $blocks[1]['rows'], 'progress' => $blocks[2]['rows']];
};
$standing = static fn (?int $who = null) => one('SELECT student_Year FROM Student WHERE student_ID = ?', [$who ?? $id])['student_Year'];
$base = $transcript();
$baseYear = $standing();
$undo = [];
try {
    // Exactly three statuses wherever a requirement is evaluated (every student).
    $allowed = ['Completed', 'In progress', 'Not completed'];
    foreach (array_column(rows('SELECT student_ID FROM Student'), 'student_ID') as $sid) {
        $a = loadDegreeAudit((int) $sid);
        foreach ($a['programs'] as $p) foreach ($p['requirements'] as $r) check(in_array($r['status'], $allowed, true), "$sid {$p['kind']} {$r['code']}: {$r['status']}");
        foreach ($a['gen_ed'] as $g) check(in_array($g['status'], $allowed, true), "$sid Gen Ed {$g['name']}: {$g['status']}");
        foreach (['liberal_arts', 'major_electives', 'free_electives', 'diversity'] as $k)
            if (isset($a[$k]['status']) && $a[$k]['status'] !== 'Rules unavailable') check(in_array($a[$k]['status'], $allowed, true), "$sid $k: {$a[$k]['status']}");
        foreach ($a['proficiency'] ?? [] as $pr) if (is_array($pr) && isset($pr['status']) && $pr['status'] !== 'Rules unavailable') check(in_array($pr['status'], $allowed, true), "$sid proficiency: {$pr['status']}");
        foreach ($a['programs'] as $p) foreach ($p['requirements'] as $r)
            if ($r['status'] === 'In progress') check(!empty($r['course']['semester']) && str_contains($r['detail'], $r['course']['semester']), "$sid {$r['code']}: In progress shows its semester");
    }

    // 1. Drop (Student Drop action) a required Spring 2027 registration: re-evaluated to Not completed, row removed.
    // 2. Register again (Student Add action, Spring 2027 add period open): In progress with its semester, row back.
    $spring = array_values(array_filter(loadDegreeAudit($id)['programs'][0]['requirements'], static fn ($q) => $q['status'] === 'In progress' && $q['course']['semester'] === 'Spring 2027'));
    check($spring !== [], '100001 has a required course registered for Spring 2027');
    [$code, $crn] = [$spring[0]['code'], (int) $spring[0]['course']['crn']];
    $undo[] = static fn () => one('SELECT 1 AS ok FROM Enrollment WHERE student_ID = ? AND CRN = ?', [$id, $crn]) ? null : addSection($id, $crn);
    dropSection($id, $crn);
    $r = $requirement($code);
    check($r['status'] === 'Not completed', "drop $code: Not completed");
    $t = $transcript();
    check(!in_array($code, array_column($t['progress'], 1), true), "drop $code: transcript row removed");
    check($t['stats'] === $base['stats'] && $t['completed'] === $base['completed'], 'drop changes no GPA, earned credits or courses completed');
    addSection($id, $crn);
    $r = $requirement($code);
    check($r['status'] === 'In progress' && $r['course']['semester'] === 'Spring 2027' && str_contains($r['detail'], 'Spring 2027'), "register $code: In progress, Spring 2027");
    $t = $transcript();
    check(in_array(['Spring 2027', $code], array_map(static fn ($row) => [$row[0], $row[1]], $t['progress']), true), "register $code: transcript row In Progress");
    check(array_column($t['progress'], 4) === array_fill(0, count($t['progress']), 'In Progress'), 'every in-progress transcript row shows In Progress');
    check($t === $base && $standing() === $baseYear, 'registration changes no GPA, earned credits, courses completed or standing');

    // 3. A qualifying final grade for a current (Fall 2026) requirement: Completed, and it moves to Completed courses.
    db()->exec("SET timestamp = UNIX_TIMESTAMP('2026-12-15 12:00:00')");  // inside the Fall 2026 grading window
    $current = array_values(array_filter(loadDegreeAudit($id)['programs'][0]['requirements'], static fn ($q) => $q['status'] === 'In progress' && $q['course']['semester'] === 'Fall 2026'));
    check(count($current) >= 2, 'two Fall 2026 required courses in progress');
    [$good, $low] = $current;
    $grade = static function (array $q, string $letter) use ($id, &$undo): void {
        $sec = one('SELECT faculty_ID FROM Course_Section WHERE CRN = ?', [$q['course']['crn']]);
        $undo[] = static function () use ($id, $q): void {
            run('DELETE FROM Student_History WHERE student_ID = ? AND CRN = ?', [$id, $q['course']['crn']]);
            run('UPDATE Enrollment SET grade = NULL WHERE student_ID = ? AND CRN = ?', [$id, $q['course']['crn']]);
        };
        recordGrade((int) $sec['faculty_ID'], ['CRN' => $q['course']['crn'], 'student_ID' => $id, 'grade' => $letter]);
    };
    $grade($good, 'B');
    check($requirement($good['code'])['status'] === 'Completed', "grade B for {$good['code']}: Completed");
    $t = $transcript();
    check(in_array([$good['code'], 'B'], array_map(static fn ($row) => [$row[1], $row[4]], $t['completed']), true), "{$good['code']} moved to Completed courses with B");
    check(!in_array($good['code'], array_column($t['progress'], 1), true), "{$good['code']} no longer listed In Progress (no duplicate)");
    check((int) $t['stats']['Credits earned'] === (int) $base['stats']['Credits earned'] + (int) $good['credits']
        && (int) $t['stats']['Courses completed'] === (int) $base['stats']['Courses completed'] + 1, 'the posted grade now counts toward credits and courses completed');

    // 4. A final grade below the minimum: re-evaluated, never Completed.
    $min = auditGradeRank($low['minimum_grade']);
    $below = AUDIT_GRADES[max(0, $min - 1)];
    $grade($low, $below);
    $r = $requirement($low['code']);
    check($r['status'] === 'Not completed' && str_contains($r['detail'], $below === 'F' ? 'failing' : 'below'), "grade $below for {$low['code']} (minimum {$low['minimum_grade']}): Not completed");
    db()->exec('SET timestamp = DEFAULT');

    // 5. A repeat registration of a completed course does not revert it to In progress.
    $repeat = one("SELECT cs.CRN, cs.course_ID FROM Course_Section cs WHERE cs.semester_ID = 'SP27' AND cs.course_ID = ? LIMIT 1", [$good['code']])
        ?? one("SELECT cs.CRN, cs.course_ID FROM Course_Section cs JOIN Student_History h ON h.CRN <> cs.CRN JOIN Course_Section hc ON hc.CRN = h.CRN AND hc.course_ID = cs.course_ID
            JOIN Major_Course_Requirement m ON m.course_ID = cs.course_ID AND m.major_ID = 'CS-BS'
            WHERE cs.semester_ID = 'SP27' AND h.student_ID = ? AND h.grade IN ('A', 'A-', 'B+', 'B') LIMIT 1", [$id]);
    check($repeat !== null, 'a completed required course with a Spring 2027 section');
    check($requirement($repeat['course_ID'])['status'] === 'Completed', "{$repeat['course_ID']} Completed before the repeat");
    run('INSERT INTO Enrollment (student_ID, CRN, grade) VALUES (?, ?, NULL)', [$id, $repeat['CRN']]);   // evaluation only
    $undo[] = static fn () => run('DELETE FROM Enrollment WHERE student_ID = ? AND CRN = ?', [$id, $repeat['CRN']]);
    check($requirement($repeat['course_ID'])['status'] === 'Completed', "{$repeat['course_ID']} stays Completed with a repeat registration");
} finally {
    db()->exec('SET timestamp = DEFAULT');
    foreach (array_reverse($undo) as $u) $u();
}
check($fingerprint() === $before, 'all records restored');
echo "PASS: $checks transcript and Degree Audit status checks — three statuses for every student, register/drop/grade/below-minimum/repeat lifecycle, In Progress transcript rows, no credit, GPA or standing from registrations; records restored.\n";
