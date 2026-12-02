<?php
// Attendance window (85eee40): campus-time lecture/lab meeting windows, semester bounds, ownership
// and enrollment checks, server rejection without writes, and the Faculty view's disabled Save.
// Runs only against a private fixture started by tests/statdept-demo.sh or student-review-demo.sh
// from this worktree. It temporarily moves one linked lab into a fixture time slot that covers the
// current campus time, then restores it.
// Usage: DB_SOCKET=$(cat ../integration-<port>.socket) php tests/attendance-window.php
declare(strict_types=1);

$socket = getenv('DB_SOCKET') ?: '';
if (!str_contains($socket, '/campus-student-review-db.') || !is_file(dirname($socket) . '/statdept-owner.json')
    || json_decode(file_get_contents(dirname($socket) . '/statdept-owner.json'), true)['worktree'] !== realpath(__DIR__ . '/..')) {
    fwrite(STDERR, "Owned private fixture required (DB_SOCKET from a launcher started in this worktree).\n");
    exit(2);
}
putenv('CAMPUS_CONFIG=' . dirname($socket) . '/unused.php');
putenv('DB_HOST=localhost');
putenv('DB_USER=root');
putenv('DB_PASSWORD=');
require __DIR__ . '/../api/db.php';
require __DIR__ . '/../api/actions.php';
require __DIR__ . '/../api/views.php';
set_error_handler(static function ($severity, $message, $file, $line): never { throw new ErrorException($message, 0, $severity, $file, $line); });

$checks = 0;
function check(bool $ok, string $message): void { global $checks; if (!$ok) throw new RuntimeException("FAIL: $message"); $checks++; }
function eastern(string $local): DateTimeImmutable { return new DateTimeImmutable($local, new DateTimeZone('America/New_York')); }
function rejected(callable $call): ?string { try { $call(); return null; } catch (RuleError $e) { return $e->getMessage(); } }
function attendanceRows(): string { return hash('sha256', json_encode(rows('SELECT * FROM Attendance ORDER BY student_ID, CRN, attendance_Date'))); }

$crn = 10469; // BIO110 FA26: lecture Tue/Thu 13:00–14:20 (slot 11), linked lab Fri 08:00–09:20 (slot 15).
$section = one('SELECT cs.faculty_ID, cs.time_Slot_ID, l.time_Slot_ID AS lab_slot FROM Course_Section cs
  JOIN Course_Section_Lab l ON l.CRN = cs.CRN WHERE cs.CRN = ? AND cs.semester_ID = ?', [$crn, 'FA26']);
check($section !== null && (int) $section['time_Slot_ID'] === 11 && (int) $section['lab_slot'] === 15, 'Seed section 10469 has its documented lecture and lab slots');
$owner = (int) $section['faculty_ID'];
$other = (int) one('SELECT faculty_ID FROM Faculty WHERE faculty_ID <> ? ORDER BY faculty_ID LIMIT 1', [$owner])['faculty_ID'];
$student = (int) one('SELECT student_ID FROM Enrollment WHERE CRN = ? ORDER BY student_ID LIMIT 1', [$crn])['student_ID'];
$outsider = (int) one('SELECT s.student_ID FROM Student s WHERE NOT EXISTS (SELECT 1 FROM Enrollment e WHERE e.CRN = ? AND e.student_ID = s.student_ID) ORDER BY s.student_ID LIMIT 1', [$crn])['student_ID'];

// ---------- attendanceWindow with injected campus times ----------
$cases = [
    ['2026-12-01 12:59:59', false, 'one second before Tuesday lecture'],
    ['2026-12-01 13:00:00', true, 'Tuesday lecture start (inclusive)'],
    ['2026-12-01 13:45:00', true, 'Tuesday lecture middle'],
    ['2026-12-01 14:20:00', true, 'Tuesday lecture end (inclusive)'],
    ['2026-12-01 14:20:01', false, 'one second after Tuesday lecture'],
    ['2026-12-03 13:30:00', true, 'Thursday lecture'],
    ['2026-12-04 07:59:59', false, 'before Friday lab'],
    ['2026-12-04 08:30:00', true, 'Friday linked lab'],
    ['2026-12-04 13:30:00', false, 'lecture time on the lab-only day'],
    ['2026-11-30 13:30:00', false, 'Monday (section does not meet)'],
    ['2026-12-05 13:30:00', false, 'Saturday'],
    ['2026-08-25 13:30:00', false, 'Tuesday before the semester starts'],
    ['2026-08-27 13:30:00', true, 'first Thursday of the semester'],
    ['2026-12-18 08:30:00', true, 'Friday lab on the last semester day (inclusive)'],
    ['2026-12-22 13:30:00', false, 'Tuesday after the semester ends'],
];
foreach ($cases as [$local, $open, $label]) {
    $w = attendanceWindow($crn, eastern($local));
    check($w['open'] === $open, "$label: expected " . ($open ? 'open' : 'closed') . ", got {$w['message']}");
    check($w['date'] === substr($local, 0, 10), "$label: attendance date is the campus date");
}
check(str_contains(attendanceWindow($crn, eastern('2026-11-30 13:30:00'))['message'], 'does not meet today'), 'Off-day message');
check(str_contains(attendanceWindow($crn, eastern('2026-08-25 13:30:00'))['message'], '2026-08-26 to 2026-12-18'), 'Out-of-term message names the semester dates');
check(str_contains(attendanceWindow($crn, eastern('2026-12-01 14:20:01'))['message'], '1:00 PM–2:20 PM (it is now 2:20 PM)'), 'Out-of-class message names the meeting and current time');
check(attendanceWindow(999999, eastern('2026-12-01 13:30:00'))['open'] === false, 'Unknown CRN is closed');

// Campus time zone: campusNow is Eastern, and UTC instants map to Eastern meeting times in EDT and EST.
check(campusNow()->getTimezone()->getName() === 'America/New_York', 'campusNow uses America/New_York');
$tz = new DateTimeZone('America/New_York');
$edtIn = (new DateTimeImmutable('2026-09-01 17:30:00', new DateTimeZone('UTC')))->setTimezone($tz);   // 13:30 EDT Tue
$edtOut = (new DateTimeImmutable('2026-09-01 18:30:00', new DateTimeZone('UTC')))->setTimezone($tz);  // 14:30 EDT Tue
$estIn = (new DateTimeImmutable('2026-12-01 18:30:00', new DateTimeZone('UTC')))->setTimezone($tz);   // 13:30 EST Tue
$lateUtc = (new DateTimeImmutable('2026-12-02 03:00:00', new DateTimeZone('UTC')))->setTimezone($tz); // 22:00 EST Tue
check(attendanceWindow($crn, $edtIn)['open'] && !attendanceWindow($crn, $edtOut)['open'], 'EDT conversion: 17:30Z open, 18:30Z closed');
check(attendanceWindow($crn, $estIn)['open'], 'EST conversion: 18:30Z open');
check(attendanceWindow($crn, $lateUtc)['date'] === '2026-12-01', 'Late-evening UTC instant keeps the Eastern date');

// ---------- recordAttendance: authorization and enrollment precede the window; rejections write nothing ----------
$before = attendanceRows();
$msg = rejected(fn () => recordAttendance($other, ['CRN' => $crn, 'student_ID' => $student, 'status' => 'Present']));
check($msg === 'That is not one of your sections.', "Unassigned faculty rejected: $msg");
$msg = rejected(fn () => recordAttendance($owner, ['CRN' => $crn, 'student_ID' => $outsider, 'status' => 'Present']));
check($msg === 'That student is not enrolled in this section.', "Non-enrolled student rejected: $msg");
$msg = rejected(fn () => recordAttendance($owner, ['CRN' => $crn, 'student_ID' => $student, 'status' => 'Late']));
check($msg !== null && str_contains($msg, 'Present or Absent'), "Invalid status rejected: $msg");
$real = attendanceWindow($crn);
$msg = rejected(fn () => recordAttendance($owner, ['CRN' => $crn, 'student_ID' => $student, 'status' => 'Present']));
if (!$real['open']) check($msg === $real['message'], "Real-clock closed window rejected with the window message: $msg");
check(attendanceRows() === $before || $real['open'], 'Rejected attempts left Attendance unchanged');

// ---------- Open window at the real campus time via a fixture lab slot, then restore ----------
$now = campusNow();
$letter = todayLetter($now);
$minutes = (int) $now->format('G') * 60 + (int) $now->format('i');
if ($letter === null || $minutes < 15 || $minutes > 22 * 60) {
    echo "SKIP open-window write: campus time {$now->format('D H:i')} is a weekend or too close to midnight.\n";
} else {
    $slot = (int) one('SELECT MAX(time_Slot_ID) + 1 AS n FROM Time_Slot')['n'];
    $period = (int) one('SELECT MAX(period_ID) + 1 AS n FROM Period')['n'];
    $start = $now->modify('-10 minutes')->format('H:i:00');
    $end = $now->modify('+90 minutes')->format('H:i:00');
    $fixture = static function () use ($slot, $period, $start, $end, $letter, $crn): void {
        run('INSERT INTO Period (period_ID, start_Time, end_Time) VALUES (?, ?, ?)', [$period, $start, $end]);
        run('INSERT INTO Time_Slot (time_Slot_ID) VALUES (?)', [$slot]);
        run('INSERT INTO Time_Slot_Day (time_Slot_ID, day_ID) VALUES (?, ?)', [$slot, $letter]);
        run('INSERT INTO Time_Slot_Period (time_Slot_ID, period_ID) VALUES (?, ?)', [$slot, $period]);
        run('UPDATE Course_Section_Lab SET time_Slot_ID = ? WHERE CRN = ?', [$slot, $crn]);
    };
    $restore = static function () use ($slot, $period, $crn): void {
        run('UPDATE Course_Section_Lab SET time_Slot_ID = 15 WHERE CRN = ?', [$crn]);
        run('DELETE FROM Time_Slot WHERE time_Slot_ID = ?', [$slot]);
        run('DELETE FROM Period WHERE period_ID = ?', [$period]);
    };
    $today = $now->format('Y-m-d');
    run('DELETE FROM Attendance WHERE CRN = ? AND attendance_Date = ?', [$crn, $today]);
    $fixture();
    try {
        $w = attendanceWindow($crn);
        check($w['open'] && $w['date'] === $today, 'Fixture lab slot opens the real-clock window');
        $msg = rejected(fn () => recordAttendance($other, ['CRN' => $crn, 'student_ID' => $student, 'status' => 'Present']));
        check($msg === 'That is not one of your sections.', 'Unassigned faculty still rejected during class time');
        $msg = rejected(fn () => recordAttendance($owner, ['CRN' => $crn, 'student_ID' => $outsider, 'status' => 'Present']));
        check($msg === 'That student is not enrolled in this section.', 'Non-enrolled student still rejected during class time');
        check(one('SELECT COUNT(*) AS n FROM Attendance WHERE CRN = ? AND attendance_Date = ?', [$crn, $today])['n'] === 0, 'No rows written by rejected attempts during class time');
        recordAttendance($owner, ['CRN' => $crn, 'student_ID' => $student, 'status' => 'Present']);
        recordAttendance($owner, ['CRN' => $crn, 'student_ID' => $student, 'status' => 'Absent']);
        $saved = rows('SELECT attendance_Date, attendance_Status FROM Attendance WHERE CRN = ? AND student_ID = ? AND attendance_Date = ?', [$crn, $student, $today]);
        check(count($saved) === 1 && $saved[0]['attendance_Status'] === 'Absent', 'Assigned instructor saves once per campus date; resave updates');

        $panel = static function () use ($owner, $crn): array {
            $view = viewTeaching(['id' => $owner, 'role' => 'Faculty', 'name' => 'Fixture Faculty'], ['semester' => 'FA26']);
            foreach ($view['blocks'] as $b) if (str_starts_with($b['title'] ?? '', "Take attendance: BIO110 (CRN $crn)")) return $b;
            throw new RuntimeException('FAIL: attendance panel missing');
        };
        $open = $panel();
        check($open['action']['disabled'] === false && str_contains($open['note'], 'Class is in session'), 'Faculty view enables Save during class');
        $statusAt = array_search("Today's status", $open['columns'], true);
        $idAt = array_search('Student ID', $open['columns'], true);
        $mine = array_values(array_filter($open['rows'], fn ($r) => (int) $r[$idAt] === $student));
        check($mine && $mine[0][$statusAt] === 'Absent', "Faculty view shows today's saved status");
    } finally {
        $restore();
        run('DELETE FROM Attendance WHERE CRN = ? AND attendance_Date = ?', [$crn, $today]);
    }
    $closed = $panel();
    check($closed['action']['disabled'] === !attendanceWindow($crn)['open'], 'Faculty view Save disabled state follows the window after restore');
    check((int) one('SELECT time_Slot_ID FROM Course_Section_Lab WHERE CRN = ?', [$crn])['time_Slot_ID'] === 15, 'Lab slot restored');
}
check(attendanceRows() === $before, 'Attendance table restored to its starting contents');
echo "PASS: $checks attendance-window checks — lecture/lab boundaries, off-day/weekend/out-of-term, America/New_York EDT/EST, unassigned/non-enrolled/invalid rejections without writes, real-clock save and Faculty Save state.\n";
