<?php
// Senior Capstone final-semester eligibility through the real Student and Admin enrollment
// functions, on an owned private fixture started from this checkout:
//   bash tests/statdept-demo.sh PORT --local-demo
//   DB_SOCKET=$(cat ../integration-PORT.socket) php tests/capstone-eligibility.php
// Creates test-only students, terms and sections (IDs 1995xx, 99xxx, Z*) and removes them afterwards.
declare(strict_types=1);

$socket = getenv('DB_SOCKET') ?: '';
$owner = is_file(dirname($socket) . '/statdept-owner.json') ? json_decode(file_get_contents(dirname($socket) . '/statdept-owner.json'), true) : null;
if (!str_contains($socket, '/campus-student-review-db.') || ($owner['worktree'] ?? '') !== realpath(__DIR__ . '/..')) {
    fwrite(STDERR, "Owned private fixture required (DB_SOCKET from a launcher started in this worktree).\n");
    exit(2);
}
putenv('CAMPUS_CONFIG=' . dirname($socket) . '/unused.php');
putenv('DB_HOST=localhost');
putenv('DB_USER=root');
putenv('DB_PASSWORD=');
require __DIR__ . '/../api/db.php';
require __DIR__ . '/../api/actions.php';
require __DIR__ . '/../api/accounts.php';
require __DIR__ . '/../api/mail.php';
require __DIR__ . '/../api/views.php';
set_error_handler(static function ($severity, $message, $file, $line): never { throw new ErrorException($message, 0, $severity, $file, $line); });

$checks = 0;
function check(bool $ok, string $message): void { global $checks; if (!$ok) throw new RuntimeException("FAIL: $message"); $checks++; }
function denied(callable $call): ?string { try { $call(); return null; } catch (RuleError $e) { return $e->getMessage(); } }
function openCodes(int $id, string $semester): array
{
    return array_column(rows('SELECT cs.course_ID FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN
      WHERE e.student_ID = ? AND cs.semester_ID = ? ORDER BY cs.course_ID', [$id, $semester]), 'course_ID');
}

const MAJOR = ['CS110', 'CS115', 'CS220', 'CS225', 'CS330', 'CS335', 'CS340', 'CS445', 'CS450', 'CS455', 'CS460', 'MATH360'];
const GEN_ED = ['ENG110', 'ENG115', 'MATH110', 'BIO110', 'PSY110', 'HIST110', 'HIST220'];
const OTHER = ['PSY225', 'CS350', 'CS360', 'BUS110', 'BUS115', 'BUS220'];  // Diversity, 2 major electives, 9 free-elective credits
const LIBERAL = ['ENG220', 'ENG225', 'ENG335', 'ENG340', 'HIST115', 'HIST225', 'HIST330', 'HIST335', 'MATH115', 'MATH220', 'MATH225', 'ECON110', 'ECON115', 'ECON220'];
const FILLER = 'ECON225';  // keeps the credit total when a scenario omits one course
const CAPSTONE = 99902; const CS470 = 99901; const LATER = 99903;  // SP27 CS480, SP27 CS470, FA27 CHEM110
$students = [
    'eligible' => [199501, []],
    'missing_required' => [199502, ['CS460']],      // credits still reach 120 with Capstone; CS460 never scheduled
    'missing_prerequisite' => [199503, ['CS335']],  // CS480 requires CS335 (C)
    'not_final' => [199504, []],                    // also registered in Fall 2027
    'short_credits' => [199505, ['ENG220', 'ENG225', 'ENG335', 'ENG340']], // 106 + 6 projected < 120
    'admin_eligible' => [199506, []],
];
$admin = (int) one("SELECT admin_ID FROM Admin WHERE security_Level = 'Read-Write' ORDER BY admin_ID LIMIT 1")['admin_ID'];
$historyBefore = (int) one('SELECT COUNT(*) AS n FROM Student_History')['n'];
$terms = ['ZT1' => '2022-08-29', 'ZT2' => '2023-01-23', 'ZT3' => '2023-08-28', 'ZT4' => '2024-01-22',
    'ZT5' => '2024-08-26', 'ZT6' => '2025-01-21', 'ZT7' => '2025-08-25', 'ZT8' => '2026-01-20'];

$cleanup = static function () use ($students): void {
    $ids = array_column($students, 0);
    $in = implode(',', $ids);
    run("DELETE FROM Attendance WHERE student_ID IN ($in)");
    run("DELETE FROM Student_History WHERE student_ID IN ($in)");
    run("DELETE FROM Enrollment WHERE student_ID IN ($in)");
    run("DELETE FROM Enrollment WHERE CRN BETWEEN 99000 AND 99999");
    run("DELETE FROM Course_Section WHERE CRN BETWEEN 99000 AND 99999");
    run("DELETE FROM Semester WHERE semester_ID LIKE 'Z%'");
    run("DELETE FROM Email_Message WHERE user_ID IN ($in)");
    foreach (['Student_Major', 'Full_Time_Undergraduate', 'Undergraduate_Student', 'Student', 'Login', 'User'] as $table) {
        run("DELETE FROM $table WHERE " . (in_array($table, ['User', 'Login'], true) ? 'user_ID' : 'student_ID') . " IN ($in)");
    }
};
$cleanup();
try {
    // ---------- test-only terms, sections and Senior transcripts ----------
    foreach ($terms as $id => $start) {
        $end = date('Y-m-d', strtotime("$start +16 weeks"));
        run('INSERT INTO Semester VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [$id, "Test $id", (int) substr($start, 0, 4), $start, $end, $start, $start, $start, $start, $end, $end]);
    }
    run("INSERT INTO Semester VALUES ('ZF27', 'Test Fall 2027', 2027, '2027-08-25', '2027-12-17', '2026-10-01', '2027-09-01', '2026-10-01', '2027-09-15', '2027-12-10', '2027-12-24')");
    $all = [...MAJOR, ...GEN_ED, ...OTHER, ...LIBERAL, FILLER];
    $crnOf = [];
    foreach ($all as $i => $code) {  // test terms hold nothing else: one room, one instructor, a different slot per course
        $crnOf[$code] = 99000 + $i;
        run("INSERT INTO Course_Section (CRN, course_ID, section_No, faculty_ID, time_Slot_ID, room_ID, semester_ID, max_Seats) VALUES (?, ?, '901', 200001, ?, 'ACB-101', ?, 10)",
            [$crnOf[$code], $code, intdiv($i, 8) + 1, array_keys($terms)[$i % 8]]);
    }
    // Spring 2027 test sections in a room and with an instructor that are free at those times.
    $free = static fn (int $slot) => one("SELECT r.room_ID, f.faculty_ID FROM Room r JOIN Faculty f
        WHERE r.room_ID NOT IN (SELECT room_ID FROM Course_Section WHERE semester_ID = 'SP27' AND time_Slot_ID = ?)
          AND f.faculty_ID NOT IN (SELECT faculty_ID FROM Course_Section WHERE semester_ID = 'SP27' AND time_Slot_ID = ?)
        ORDER BY r.room_ID, f.faculty_ID LIMIT 1", [$slot, $slot]);
    foreach ([[CS470, 'CS470', 1], [CAPSTONE, 'CS480', 8]] as [$crn, $code, $slot]) {
        $at = $free($slot);
        run("INSERT INTO Course_Section (CRN, course_ID, section_No, faculty_ID, time_Slot_ID, room_ID, semester_ID, max_Seats) VALUES (?, ?, '901', ?, ?, ?, 'SP27', 10)",
            [$crn, $code, $at['faculty_ID'], $slot, $at['room_ID']]);
    }
    run("INSERT INTO Course_Section (CRN, course_ID, section_No, faculty_ID, time_Slot_ID, room_ID, semester_ID, max_Seats) VALUES (99903, 'CHEM110', '901', 200001, 1, 'ACB-101', 'ZF27', 10)");
    foreach ($students as $name => [$id, $omit]) {
        run("INSERT INTO User (user_ID, first_Name, last_Name, DOB, user_Type) VALUES (?, 'Test', ?, '2004-01-01', 'Student')", [$id, "Capstone $name"]);
        // Mail for section cancellations needs a login address; the password is random and unusable.
        run("INSERT INTO Login (user_ID, user_Email, user_Password, user_Type) VALUES (?, ?, ?, 'Student')",
            [$id, "capstone.test.$id@example.test", password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)]);
        run("INSERT INTO Student VALUES (?, 'CS-BS', 'Senior', 'Undergraduate')", [$id]);
        run("INSERT INTO Undergraduate_Student VALUES (?, 'CS', 'Full-time')", [$id]);
        run('INSERT INTO Full_Time_Undergraduate (student_ID) VALUES (?)', [$id]);
        run("INSERT INTO Student_Major VALUES (?, 'CS-BS', '2022-08-15')", [$id]);
        $courses = array_diff([...MAJOR, ...GEN_ED, ...OTHER, ...LIBERAL], $omit);
        if ($omit && $name !== 'short_credits') $courses[] = FILLER;
        foreach ($courses as $code) {
            $crn = $crnOf[$code];
            $sem = one('SELECT semester_ID FROM Course_Section WHERE CRN = ?', [$crn])['semester_ID'];
            run("INSERT INTO Student_History (student_ID, CRN, semester_ID, grade) VALUES (?, ?, ?, 'A')", [$id, $crn, $sem]);
        }
    }
    $credits = static fn (string $name) => studentEarnedCredits($students[$name][0]);
    check($credits('eligible') === 118 && undergraduateClassYear($credits('eligible')) === 'Senior', 'Eligible Senior has 118 earned credits');
    check($credits('missing_required') === 118 && $credits('short_credits') === 106, 'Scenario credit totals');

    // ---------- 1. Junior: denied with the exact message ----------
    check(studentEarnedCredits(100001) < 88, '100001 is below Senior by earned credits');
    check(whyCannotAdd(100001, CAPSTONE) === CAPSTONE_DENIED, 'Junior 100001 preview shows the Capstone message');
    check(denied(fn () => addSection(100001, CAPSTONE)) === CAPSTONE_DENIED, 'Junior 100001 Student add denied');
    check(denied(fn () => adminRegister($admin, ['student_ID' => 100001, 'CRN' => CAPSTONE])) === CAPSTONE_DENIED, 'Junior 100001 Admin register denied');

    // ---------- 2-5. Seniors, each with all other remaining requirements scheduled ----------
    foreach (['eligible', 'missing_required', 'missing_prerequisite', 'not_final', 'short_credits'] as $name) {
        $id = $students[$name][0];
        addSection($id, CS470);
        if ($name === 'not_final') addSection($id, LATER);
    }
    $reason = static function (string $name) use ($students): ?string {
        $id = $students[$name][0];
        $regs = capstoneOpenRegistrations($id);
        $section = one("SELECT cs.CRN AS crn, cs.course_ID AS code, c.course_Name AS title, c.course_Credits AS credits, cs.semester_ID AS semester_id,
            s.semester_Name AS semester, s.start_Date AS term_start, s.end_Date AS term_end FROM Course_Section cs JOIN Course c USING (course_ID)
            JOIN Semester s ON s.semester_ID = cs.semester_ID WHERE cs.CRN = ?", [CAPSTONE]);
        return capstoneIneligibility($id, 'CS480', $section, [...$regs, $section]);
    };
    check(str_contains((string) $reason('not_final'), 'would not be your final semester'), 'Senior registered after the Capstone term: not final');
    check(str_contains((string) $reason('missing_prerequisite'), 'CS335'), 'Senior missing CS335: prerequisite reason');
    check(str_contains((string) $reason('missing_required'), 'Major'), 'Senior at the credit threshold but missing CS460: major outstanding');
    check(str_contains((string) $reason('short_credits'), 'below your program'), 'Senior short of 120 projected credits');
    foreach (['not_final', 'missing_prerequisite', 'missing_required', 'short_credits'] as $name) {
        $id = $students[$name][0];
        check(whyCannotAdd($id, CAPSTONE) === CAPSTONE_DENIED, "$name: preview denied");
        check(denied(fn () => addSection($id, CAPSTONE)) === CAPSTONE_DENIED, "$name: Student add denied");
        check(denied(fn () => adminRegister($admin, ['student_ID' => $id, 'CRN' => CAPSTONE])) === CAPSTONE_DENIED, "$name: Admin register denied identically");
        check(!in_array('CS480', openCodes($id, 'SP27'), true), "$name: no Capstone row written");
    }
    check($reason('eligible') === null, 'Eligible Senior: every condition holds');
    $before = studentEarnedCredits($students['eligible'][0]);
    check(whyCannotAdd($students['eligible'][0], CAPSTONE) === null, 'Eligible Senior preview allows Capstone');
    addSection($students['eligible'][0], CAPSTONE);
    check(openCodes($students['eligible'][0], 'SP27') === ['CS470', 'CS480'], 'Eligible Senior registered for CS470 and CS480 together in the final term');
    check(studentEarnedCredits($students['eligible'][0]) === $before
        && (int) one('SELECT COUNT(*) AS n FROM Student_History WHERE student_ID = ? AND semester_ID IN (\'SP27\', \'ZF27\')', [$students['eligible'][0]])['n'] === 0,
        'Projected completion is never stored as earned credit or transcript rows');

    // Admin registration reaches the same approval for an identical eligible Senior.
    $adminId = $students['admin_eligible'][0];
    check(denied(fn () => adminRegister($admin, ['student_ID' => $adminId, 'CRN' => CAPSTONE])) === CAPSTONE_DENIED, 'Admin: Capstone before CS470 is scheduled is denied');
    adminRegister($admin, ['student_ID' => $adminId, 'CRN' => CS470]);
    adminRegister($admin, ['student_ID' => $adminId, 'CRN' => CAPSTONE]);
    check(openCodes($adminId, 'SP27') === ['CS470', 'CS480'], 'Admin registration approves the eligible Senior with the same rule');

    // ---------- 6. Drops and later terms while Capstone is held ----------
    $eligible = $students['eligible'][0];
    $msg = denied(fn () => dropSection($eligible, CS470));
    check($msg !== null && str_contains($msg, 'Drop Senior Capstone first'), "Dropping CS470 while holding Capstone is refused: $msg");
    check(openCodes($eligible, 'SP27') === ['CS470', 'CS480'], 'Refused drop leaves the schedule unchanged');
    $msg = denied(fn () => addSection($eligible, LATER));
    check($msg !== null && str_contains($msg, 'must be your final semester'), "Adding a Fall 2027 course while holding Capstone is refused: $msg");
    dropSection($eligible, CAPSTONE);
    dropSection($eligible, CS470);
    check(openCodes($eligible, 'SP27') === [], 'Dropping Capstone first, then CS470, is allowed');
    // Section cancellation: the Admin-registered Senior still needs CS470 for Capstone.
    foreach (['missing_required', 'missing_prerequisite', 'short_credits'] as $name) dropSection($students[$name][0], CS470);
    dropSection($students['not_final'][0], LATER);
    dropSection($students['not_final'][0], CS470);
    $msg = denied(fn () => cancelSection($admin, ['CRN' => CS470]));
    check($msg !== null && str_contains($msg, 'Senior Capstone'), "Cancelling CS470 that a Capstone student needs is refused: $msg");
    check(openCodes($adminId, 'SP27') === ['CS470', 'CS480'] && one('SELECT 1 AS ok FROM Course_Section WHERE CRN = ?', [CS470]), 'Refused cancellation changed nothing');
    addSection($students['missing_required'][0], CS470); // re-register for the audit checks below

    // ---------- 7. Degree Audit separates completed, in-progress and outstanding ----------
    // A current-term (Fall 2026) course the student has not taken, inserted directly for the audit view only.
    $current = one("SELECT cs.CRN, cs.course_ID FROM Course_Section cs JOIN Course c USING (course_ID)
        WHERE cs.semester_ID = 'FA26' AND c.course_Type = 'Undergraduate' AND cs.available_Seats > 0 AND cs.course_ID NOT IN
          (SELECT course_ID FROM Student_History WHERE student_ID = ?) ORDER BY cs.CRN LIMIT 1", [$students['missing_required'][0]]);
    run('INSERT INTO Enrollment (student_ID, CRN, grade) VALUES (?, ?, NULL)', [$students['missing_required'][0], $current['CRN']]);
    $audit = loadDegreeAudit($students['missing_required'][0]);
    $major = array_column($audit['programs'][0]['requirements'], null, 'code');
    check($major['CS110']['status'] === 'Completed', 'Audit: CS110 Completed');
    check($major['CS470']['status'] === 'In progress' && $major['CS470']['detail'] === 'Registered for Spring 2027. A qualifying final grade is still required.', 'Audit: CS470 registered for Spring 2027 shown In progress with its semester, not completed');
    check($major['CS460']['status'] === 'Not completed' && $major['CS460']['detail'] === 'No qualifying course record is on file.', 'Audit: CS460 outstanding with no record');
    check(in_array($current['course_ID'], array_column($audit['in_progress'], 'code'), true), 'Audit: current-term course listed as in progress');
    check($audit['credits']['earned_provisional'] === 118, 'Audit earned credits exclude registrations');
} finally {
    $cleanup();
}
check((int) one('SELECT COUNT(*) AS n FROM Student_History')['n'] === $historyBefore, 'Fixture restored');
echo "PASS: $checks Senior Capstone checks — Junior, not-final, missing prerequisite, missing required course and short-credit Seniors denied with the same message for Student and Admin; eligible Senior approved with remaining requirements in the same term; drop/later-term revalidation; audit statuses; no projected credit stored.\n";
