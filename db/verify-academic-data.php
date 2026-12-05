<?php
// Read-only checks for the synthetic academic records, for a staging copy or the live database.
//
//   php db/verify-academic-data.php --inputs  [--keep-students=ID,...]   before the rebuild
//   php db/verify-academic-data.php           [--keep-students=ID,...]   after the rebuild
//
// The database is the one in the server config file, or the file named by CAMPUS_CONFIG.
//
// --inputs compares everything db/build-academic-records.php reads with the repository seed
//   (db/academic-data-expected.json): students, programs, holds, graduate records, catalog, requirements,
//   sections, faculty and terms. The rebuild reproduces the tested dataset exactly only when they match. Any
//   difference is listed by table and key, so it can be identified before anything is rebuilt.
//
// The default mode checks the rules on the rebuilt data and compares the academic tables with the tested build:
//   sections of 5-10 (Spring sections may be pending), teaching loads, faculty/room/student conflicts, Senior
//   Capstone, Faculty 200001, History staffing, standing against earned credits, stored class counts and every
//   foreign key.
//
// --keep-students lists undergraduates added after the seed (the same list given to the builder); their rows
// are left out of the comparison. Nothing is written: the checks run inside a READ ONLY transaction.
//
// Exit code 0 means every check passed and the data matches; 1 means a check failed or the data differs.
//
// Maintainers regenerate the expected values only on a disposable fixture from this checkout:
//   --write-expected=inputs (fresh seed) or --write-expected=outputs (after the builder and the Faculty 200001 step).
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/api/db.php';
require $root . '/api/actions.php';

$opt = static function (string $name) use ($argv): ?string {
    foreach ($argv as $a) if (str_starts_with($a, "--$name=")) return substr($a, strlen($name) + 3);
    return in_array("--$name", $argv, true) ? '' : null;
};
$keep = array_values(array_filter(array_map('intval', explode(',', (string) $opt('keep-students')))));
$keepList = $keep ? implode(',', $keep) : '0';
$expectedFile = $root . '/db/academic-data-expected.json';
$write = $opt('write-expected');
if ($write !== null) {
    $socket = config()['socket'];
    if (!in_array($write, ['inputs', 'outputs'], true) || !str_contains($socket, '/campus-student-review-db.')) {
        fwrite(STDERR, "Refusing: --write-expected=inputs|outputs runs only against a disposable fixture.\n");
        exit(2);
    }
}

db()->exec('SET SESSION TRANSACTION READ ONLY');
db()->beginTransaction();
$database = one('SELECT DATABASE() AS d')['d'];

// Rows of a table as key => md5 of the row, ordered by primary key. $where filters, $drop removes derived columns.
$tableRows = static function (string $table, string $where = '', array $drop = []) use ($database): array {
    $cols = array_column(rows('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$database, $table]), 'COLUMN_NAME');
    if (!$cols) return ['missing' => 'table not found'];
    $pk = array_column(rows("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY ORDINAL_POSITION", [$database, $table]), 'COLUMN_NAME') ?: $cols;
    $cols = array_values(array_diff($cols, $drop));
    $list = implode(', ', array_map(static fn ($c) => "`$c`", $cols));
    $out = [];
    foreach (rows("SELECT $list FROM `$table` " . ($where ? "WHERE $where " : '') . 'ORDER BY ' . implode(', ', array_map(static fn ($c) => "`$c`", $pk))) as $r) {
        $key = implode('|', array_map(static fn ($c) => (string) $r[$c], array_intersect($pk, $cols) ?: $cols));
        $out[$key] = substr(md5(json_encode(array_values(array_map(static fn ($v) => $v === null ? null : (string) $v, $r)))), 0, 12);
    }
    // Large tables are summarised per first key column (a student, faculty member or section), which still
    // names exactly which student or section differs while keeping db/academic-data-expected.json small.
    if (count($out) > 600) {
        $grouped = [];
        foreach ($out as $key => $hash) $grouped[explode('|', (string) $key)[0]][] = "$key=$hash";
        $out = array_map(static fn ($list) => substr(md5(implode(',', $list)), 0, 12), $grouped);
    }
    return $out;
};
$notKept = "student_ID NOT IN ($keepList)";
$graduates = "student_ID IN (SELECT student_ID FROM Student WHERE student_Type <> 'Undergraduate')";
$catalog = ['Department', 'Course', 'Course_Prerequisite', 'Major', 'Major_Course_Requirement', 'Minor', 'Minor_Course_Requirement',
    'Gen_Ed_Requirement', 'Gen_Ed_Requirement_Course', 'Degree_Audit_Program', 'Degree_Audit_Program_Major', 'Degree_Audit_Liberal_Arts_Course',
    'Degree_Audit_Elective_Rule', 'Degree_Audit_Elective_Course', 'Degree_Audit_Supplemental_Rule', 'Degree_Audit_Supplemental_Course',
    'Degree_Audit_Placement_Criterion', 'Student_Placement_Result', 'Building', 'Room', 'Time_Slot', 'Time_Slot_Day', 'Time_Slot_Period', 'Period'];
$fingerprints = [
    'inputs' => static function () use ($tableRows, $notKept, $graduates, $catalog): array {
        $set = [
            'Student' => $tableRows('Student', $notKept),
            'Undergraduate_Student' => $tableRows('Undergraduate_Student', $notKept),
            'Student_Major' => $tableRows('Student_Major', $notKept),
            'Student_Minor' => $tableRows('Student_Minor', $notKept),
            'Student_Hold' => $tableRows('Student_Hold', $notKept),
            'Enrollment (graduate students)' => $tableRows('Enrollment', $graduates),
            'Student_History (graduate students)' => $tableRows('Student_History', $graduates),
            'Course_Section' => $tableRows('Course_Section', '', ['available_Seats']),
            'Course_Section_Lab' => $tableRows('Course_Section_Lab'),
            'Semester' => $tableRows('Semester'),
            'Faculty' => $tableRows('Faculty'),
            'Faculty_Department' => $tableRows('Faculty_Department'),
        ];
        foreach ($catalog as $t) $set[$t] = $tableRows($t);
        return $set;
    },
    'outputs' => static function () use ($tableRows, $notKept): array {
        return [
            'Student_History' => $tableRows('Student_History', $notKept),
            'Enrollment' => $tableRows('Enrollment', $notKept),
            'Attendance' => $tableRows('Attendance', $notKept),
            'Student (standing)' => $tableRows('Student', $notKept),
            'Full_Time_Undergraduate' => $tableRows('Full_Time_Undergraduate', $notKept),
            'Part_Time_Undergraduate' => $tableRows('Part_Time_Undergraduate', $notKept),
            'Course_Section' => $tableRows('Course_Section', '', ['available_Seats']),   // registrations are compared above
            'Course_Section_Lab' => $tableRows('Course_Section_Lab'),
            'Faculty_History' => $tableRows('Faculty_History'),
            'Semester' => $tableRows('Semester'),
            'Faculty' => $tableRows('Faculty'),
            'Faculty_Department' => $tableRows('Faculty_Department'),
            'Full_Time_Faculty' => $tableRows('Full_Time_Faculty'),
            'Part_Time_Faculty' => $tableRows('Part_Time_Faculty'),
        ];
    },
];

if ($write !== null) {
    $expected = is_file($expectedFile) ? json_decode((string) file_get_contents($expectedFile), true) : [];
    $expected[$write] = $fingerprints[$write]();
    file_put_contents($expectedFile, json_encode($expected, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    db()->rollBack();
    echo "Wrote the expected $write to db/academic-data-expected.json.\n";
    exit(0);
}

$failed = 0;
$report = static function (bool $ok, string $label, string $detail = '') use (&$failed): void {
    if (!$ok) $failed++;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $label, $detail === '' ? '' : " — $detail");
};
// Compare a fingerprint set with the expected one; list differing keys (a few per table).
$compare = static function (string $mode) use ($fingerprints, $expectedFile, $report): void {
    $expected = json_decode((string) @file_get_contents($expectedFile), true)[$mode] ?? null;
    if (!$expected) { $report(false, "Expected $mode values", 'db/academic-data-expected.json is missing them'); return; }
    foreach ($fingerprints[$mode]() as $table => $rowsNow) {
        $want = $expected[$table] ?? [];
        $added = array_diff_key($rowsNow, $want);
        $removed = array_diff_key($want, $rowsNow);
        $changed = array_keys(array_diff_assoc(array_intersect_key($rowsNow, $want), $want));
        $n = count($added) + count($removed) + count($changed);
        $sample = static fn (array $keys) => implode(', ', array_slice($keys, 0, 8)) . (count($keys) > 8 ? ', ...' : '');
        $report($n === 0, "$mode: $table matches the " . ($mode === 'inputs' ? 'repository seed' : 'tested build'),
            $n === 0 ? count($rowsNow) . ' keys' : implode('; ', array_filter([
                $added ? count($added) . ' extra (' . $sample(array_keys($added)) . ')' : '',
                $removed ? count($removed) . ' missing (' . $sample(array_keys($removed)) . ')' : '',
                $changed ? count($changed) . ' changed (' . $sample($changed) . ')' : ''])));
    }
};

echo "Database: $database" . ($keep ? '; kept students: ' . implode(', ', $keep) : '') . "\n";
if ($opt('inputs') !== null) {
    $compare('inputs');
    db()->rollBack();
    echo $failed ? "\n$failed difference(s): the rebuild will not reproduce the tested dataset exactly until they are explained.\n" : "\nInputs match the repository seed: the rebuild will reproduce the tested dataset.\n";
    exit($failed ? 1 : 0);
}

// ---------- rules ----------
$counts = rows("SELECT cs.CRN, cs.course_ID, cs.semester_ID, c.course_Type, (SELECT COUNT(*) FROM Enrollment e WHERE e.CRN = cs.CRN) AS n
    FROM Course_Section cs JOIN Course c ON c.course_ID = cs.course_ID WHERE cs.semester_ID IN ('FA26', 'SP27')");
$fallSmall = array_filter($counts, static fn ($s) => $s['semester_ID'] === 'FA26' && $s['course_Type'] === 'Undergraduate' && $s['n'] < 5);
$over = array_filter($counts, static fn ($s) => $s['n'] > 10);
$report(!$fallSmall, 'Fall 2026 undergraduate sections have at least 5 students', $fallSmall ? implode(', ', array_map(static fn ($s) => "{$s['course_ID']} {$s['CRN']} ({$s['n']})", $fallSmall)) : '');
$report(!$over, 'No Fall 2026 / Spring 2027 section has more than 10 students', $over ? implode(', ', array_map(static fn ($s) => "{$s['course_ID']} {$s['CRN']} ({$s['n']})", $over)) : '');
$pending = count(array_filter($counts, static fn ($s) => $s['semester_ID'] === 'SP27' && $s['course_Type'] === 'Undergraduate' && $s['n'] < 5));
echo "INFO  Spring 2027 undergraduate sections under 5 students (pending Fall grades; the rule applies at the add deadline): $pending\n";

$overload = rows("SELECT cs.faculty_ID, cs.semester_ID, COUNT(*) AS n FROM Course_Section cs JOIN Faculty f ON f.faculty_ID = cs.faculty_ID
    WHERE cs.semester_ID IN ('FA26', 'SP27') GROUP BY cs.faculty_ID, cs.semester_ID, f.faculty_Type HAVING COUNT(*) > IF(f.faculty_Type = 'Full-time', 2, 1)");
$report(!$overload, 'Faculty teaching loads (full-time 2, part-time 1 per term)', $overload ? implode(', ', array_map(static fn ($r) => "{$r['faculty_ID']} {$r['semester_ID']} ({$r['n']})", $overload)) : '');

$overlap = 'EXISTS (SELECT 1 FROM Time_Slot_Day d1 JOIN Time_Slot_Day d2 ON d2.day_ID = d1.day_ID
    JOIN Time_Slot_Period tp1 ON tp1.time_Slot_ID = d1.time_Slot_ID JOIN Period p1 ON p1.period_ID = tp1.period_ID
    JOIN Time_Slot_Period tp2 ON tp2.time_Slot_ID = d2.time_Slot_ID JOIN Period p2 ON p2.period_ID = tp2.period_ID
    WHERE d1.time_Slot_ID = a.time_Slot_ID AND d2.time_Slot_ID = b.time_Slot_ID AND p1.start_Time < p2.end_Time AND p2.start_Time < p1.end_Time)';
$meetings = MEETINGS;
foreach (['faculty' => 'faculty_ID', 'room' => 'room_ID'] as $what => $col) {
    $n = (int) one("SELECT COUNT(*) AS n FROM $meetings a JOIN $meetings b ON a.$col = b.$col AND a.semester_ID = b.semester_ID AND a.CRN < b.CRN
        WHERE a.semester_ID IN ('FA26', 'SP27') AND a.$col IS NOT NULL AND $overlap")['n'];
    $report($n === 0, "No $what double-booking in Fall 2026 / Spring 2027", $n ? "$n overlapping pairs" : '');
}
$n = (int) one("SELECT COUNT(*) AS n FROM Enrollment ea JOIN Enrollment eb ON eb.student_ID = ea.student_ID AND ea.CRN < eb.CRN
    JOIN $meetings a ON a.CRN = ea.CRN JOIN $meetings b ON b.CRN = eb.CRN AND b.semester_ID = a.semester_ID
    WHERE a.semester_ID IN ('FA26', 'SP27') AND $overlap")['n'];
$report($n === 0, 'No student schedule conflicts in Fall 2026 / Spring 2027', $n ? "$n overlapping pairs" : '');

$cap = rows("SELECT e.student_ID, s.student_Year FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN JOIN Student s ON s.student_ID = e.student_ID
    WHERE cs.semester_ID = 'FA26' AND cs.course_ID IN ('" . implode("','", SENIOR_CAPSTONE_COURSES) . "')");
$report(count($cap) >= 5 && count($cap) <= 10, 'Fall 2026 Senior Capstone runs with 5-10 students', count($cap) . ' students');
$report(!array_filter($cap, static fn ($c) => $c['student_Year'] !== 'Senior'), 'Every Capstone student is a Senior');

$fall200001 = array_column(rows("SELECT course_ID FROM Course_Section WHERE faculty_ID = 200001 AND semester_ID = 'FA26'"), 'course_ID');
$spring200001 = array_column(rows("SELECT course_ID FROM Course_Section WHERE faculty_ID = 200001 AND semester_ID = 'SP27'"), 'course_ID');
$report(in_array('CS335', $fall200001, true), 'Faculty 200001 teaches Fall 2026 CS335', implode(', ', $fall200001) ?: 'no Fall 2026 sections');
$report((bool) $spring200001, 'Faculty 200001 teaches in Spring 2027', implode(', ', $spring200001) ?: 'no Spring 2027 sections');
$hist = (int) one("SELECT COUNT(*) AS n FROM Faculty_Department fd JOIN Faculty f USING (faculty_ID) WHERE fd.dept_ID = 'HIST' AND f.faculty_Type = 'Full-time'")['n'];
$report($hist >= 6, 'History has at least 6 full-time faculty', "$hist");

$mismatch = [];
foreach (rows("SELECT student_ID, student_Year FROM Student WHERE student_Type = 'Undergraduate'") as $s)
    if ($s['student_Year'] !== undergraduateClassYear(studentEarnedCredits((int) $s['student_ID']))) $mismatch[] = $s['student_ID'];
$report(!$mismatch, 'Every undergraduate standing matches earned credits', $mismatch ? implode(', ', array_slice($mismatch, 0, 10)) : '');
$n = (int) one("SELECT COUNT(*) AS n FROM Full_Time_Faculty f WHERE f.no_Of_Classes <> (SELECT COUNT(*) FROM Course_Section cs WHERE cs.faculty_ID = f.faculty_ID AND cs.semester_ID = 'FA26')")['n']
   + (int) one("SELECT COUNT(*) AS n FROM Part_Time_Faculty f WHERE f.no_Of_Classes <> (SELECT COUNT(*) FROM Course_Section cs WHERE cs.faculty_ID = f.faculty_ID AND cs.semester_ID = 'FA26')")['n'];
$report($n === 0, 'Stored Fall 2026 class counts match the sections', $n ? "$n faculty" : '');

$orphans = [];
foreach (rows('SELECT k.TABLE_NAME AS t, k.COLUMN_NAME AS c, k.REFERENCED_TABLE_NAME AS rt, k.REFERENCED_COLUMN_NAME AS rc
    FROM information_schema.KEY_COLUMN_USAGE k WHERE k.TABLE_SCHEMA = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL', [$database]) as $fk) {
    $n = (int) one("SELECT COUNT(*) AS n FROM `{$fk['t']}` x WHERE x.`{$fk['c']}` IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `{$fk['rt']}` y WHERE y.`{$fk['rc']}` = x.`{$fk['c']}`)")['n'];
    if ($n) $orphans[] = "{$fk['t']}.{$fk['c']} ($n)";
}
$report(!$orphans, 'Every foreign key has its parent row', implode(', ', $orphans));

echo "\n";
$compare('outputs');
db()->rollBack();
echo $failed ? "\n$failed check(s) failed.\n" : "\nAll checks passed and the academic tables match the tested build.\n";
exit($failed ? 1 : 0);
