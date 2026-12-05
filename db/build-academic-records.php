<?php
// Rebuilds synthetic UNDERGRADUATE academic records with realistic four-year progression.
//
//   php db/build-academic-records.php --apply            (disposable fixture from tests/*-demo.sh only)
//   php db/build-academic-records.php --apply --approved-database   (any database; needs the user's approval)
//   ... --keep-students=107902,108480     undergraduates added after the repository seed (for example by an Admin on
//                                         the hosted site): kept exactly as they are and left out of the rebuild, so
//                                         they do not change the deterministic result for everyone else (see below)
//
// Keeps every account, identity, declared program, hold, graduate record, catalog row and the
// Fall 2026 / Spring 2027 section offerings. Rebuilds: historical terms (adds FA22-SP24), their
// sections (cloned from the valid Fall 2026 / Spring 2027 layouts), undergraduate transcripts,
// Fall 2026 and Spring 2027 undergraduate registrations, Fall 2026 attendance, and the derived
// Student.student_Year / credits_Earned / status values. Deterministic for a given input database.
//
// Rules are the application's own: earned-credit standing (academic-standing.php), course level
// minimum standing, prerequisites with minimum grades, 10-seat sections, 5-student minimum for a
// section to run, credit limits, time conflicts including linked labs, faculty teaching limits,
// room/time uniqueness. Current and future registrations go through checkAdd() itself, which
// also applies holds and the Senior Capstone rule (api/capstone-eligibility.php).
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/api/db.php';
require $root . '/api/actions.php';

if (!in_array('--apply', $argv, true)) { fwrite(STDERR, "Add --apply to rebuild (destructive for undergraduate academic records).\n"); exit(2); }
$socket = config()['socket'];
$owner = is_file(dirname($socket) . '/statdept-owner.json') ? json_decode((string) file_get_contents(dirname($socket) . '/statdept-owner.json'), true) : null;
if (!in_array('--approved-database', $argv, true) && (!str_contains($socket, '/campus-student-review-db.') || ($owner['worktree'] ?? null) !== $root)) {
    fwrite(STDERR, "Refusing: not a disposable fixture started from this checkout. Use --approved-database only with the user's approval.\n");
    exit(2);
}
// Undergraduates to keep as they are. The rebuild is deterministic for a given set of students: every extra
// student draws from the same random sequence and changes every later grade, standing and seat choice. Kept
// students are left out of the rebuild entirely; their own registrations are re-added afterwards through
// checkAdd() where still valid, using only seats nobody in the rebuild needed.
$keepStudents = [];
foreach ($argv as $arg) if (str_starts_with($arg, '--keep-students=')) {
    foreach (array_filter(explode(',', substr($arg, 16)), 'strlen') as $v) {
        $id = filter_var(trim($v), FILTER_VALIDATE_INT);
        if ($id === false || !one("SELECT 1 AS ok FROM Student WHERE student_ID = ? AND student_Type = 'Undergraduate'", [$id])) {
            fwrite(STDERR, "Refusing: --keep-students value '$v' is not an undergraduate student in this database.\n");
            exit(2);
        }
        $keepStudents[$id] = true;
    }
}
$keepList = $keepStudents ? implode(',', array_keys($keepStudents)) : '0';
mt_srand(5910);

// ---------- helpers ----------
function rnd(): float { return mt_rand() / mt_getrandmax(); }
function gauss(float $mean, float $sd): float { return $mean + $sd * sqrt(-2 * log(max(rnd(), 1e-12))) * cos(2 * M_PI * rnd()); }
function level(string $code): int { return (int) substr(preg_replace('/\D/', '', $code), 0, 1); }
const STANDING_NEED = [2 => 'Sophomore', 3 => 'Junior', 4 => 'Senior'];
const STANDING_RANK = ['Freshman' => 1, 'Sophomore' => 2, 'Junior' => 3, 'Senior' => 4];
function standingAllows(int $credits, string $code): bool
{
    $need = STANDING_NEED[level($code)] ?? null;
    return $need === null || STANDING_RANK[undergraduateClassYear($credits)] >= STANDING_RANK[$need];
}
function letter(float $score): string
{
    foreach ([[3.85, 'A'], [3.5, 'A-'], [3.15, 'B+'], [2.85, 'B'], [2.5, 'B-'], [2.15, 'C+'], [1.85, 'C'], [1.5, 'C-'], [1.15, 'D+'], [0.8, 'D']] as [$min, $g]) {
        if ($score >= $min) return $g;
    }
    return 'F';
}

// ---------- catalog ----------
$courses = [];
foreach (rows('SELECT course_ID, course_Credits, dept_ID, course_Type FROM Course') as $c) {
    $courses[$c['course_ID']] = ['credits' => (int) $c['course_Credits'], 'dept' => $c['dept_ID'], 'grad' => $c['course_Type'] === 'Graduate'];
}
$prereqs = [];
foreach (rows('SELECT course_ID, prerequisite_Course_ID, min_Grade_Req FROM Course_Prerequisite') as $p) $prereqs[$p['course_ID']][] = [$p['prerequisite_Course_ID'], $p['min_Grade_Req']];
$majorReq = $minorReq = $genEd = [];
foreach (rows('SELECT major_ID, course_ID, min_Grade_Req FROM Major_Course_Requirement') as $r) $majorReq[$r['major_ID']][$r['course_ID']] = $r['min_Grade_Req'];
foreach (rows('SELECT minor_ID, course_ID, min_Grade_Req FROM Minor_Course_Requirement') as $r) $minorReq[$r['minor_ID']][$r['course_ID']] = $r['min_Grade_Req'];
foreach (registrationCatalogRows('SELECT requirement_ID, course_ID, min_Grade_Req FROM Gen_Ed_Requirement_Course ORDER BY requirement_ID, course_ID', []) as $r) $genEd[$r['requirement_ID']][$r['course_ID']] = $r['min_Grade_Req'];
$liberal = array_column(registrationCatalogRows("SELECT course_ID FROM Degree_Audit_Liberal_Arts_Course WHERE program_ID = 'BS-CS' ORDER BY course_ID", []), 'course_ID');
$majorElectives = array_column(registrationCatalogRows("SELECT course_ID FROM Degree_Audit_Elective_Course WHERE program_ID = 'BS-CS' AND elective_Type = 'MAJOR' ORDER BY course_ID", []), 'course_ID');
$supplemental = [];  // DIVERSITY, MATH and WRITING proficiency options for the B.S. in Computer Science
foreach (registrationCatalogRows("SELECT requirement_ID, course_ID, min_Grade_Req FROM Degree_Audit_Supplemental_Course WHERE program_ID = 'BS-CS' ORDER BY requirement_ID, course_ID", []) as $r) $supplemental[$r['requirement_ID']][$r['course_ID']] = $r['min_Grade_Req'];

// ---------- terms ----------
$newTerms = [
    ['FA22', 'Fall 2022', 2022, '2022-08-29', '2022-12-21', '2022-06-30', '2022-09-05', '2022-06-30', '2022-09-19', '2022-12-14', '2022-12-28'],
    ['SP23', 'Spring 2023', 2023, '2023-01-23', '2023-05-12', '2022-11-24', '2023-01-30', '2022-11-24', '2023-02-13', '2023-05-05', '2023-05-19'],
    ['FA23', 'Fall 2023', 2023, '2023-08-28', '2023-12-20', '2023-06-29', '2023-09-04', '2023-06-29', '2023-09-18', '2023-12-13', '2023-12-27'],
    ['SP24', 'Spring 2024', 2024, '2024-01-22', '2024-05-10', '2023-11-23', '2024-01-29', '2023-11-23', '2024-02-12', '2024-05-03', '2024-05-17'],
];
$db = db();
$db->beginTransaction();
try {
foreach ($newTerms as $t) {
    if (!one('SELECT 1 AS ok FROM Semester WHERE semester_ID = ?', [$t[0]])) run('INSERT INTO Semester VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', $t);
}
$terms = rows('SELECT semester_ID AS id, start_Date AS start, end_Date AS end, add_End FROM Semester ORDER BY start_Date');
$termIndex = array_flip(array_column($terms, 'id'));
$current = $termIndex['FA26'];
$historical = array_slice(array_column($terms, 'id'), 0, $current);
$isFall = static fn (string $id) => str_starts_with($id, 'FA');

// ---------- time slots: meetings for conflict checks ----------
$meet = [];
foreach (rows('SELECT d.time_Slot_ID AS s, d.day_ID AS d, TIME_TO_SEC(p.start_Time) AS a, TIME_TO_SEC(p.end_Time) AS b
    FROM Time_Slot_Day d JOIN Time_Slot_Period tp USING (time_Slot_ID) JOIN Period p USING (period_ID)') as $m) $meet[(int) $m['s']][] = [$m['d'], (int) $m['a'], (int) $m['b']];
$clash = static function (array $slotsA, array $slotsB) use ($meet): bool {
    foreach ($slotsA as $a) foreach ($slotsB as $b) foreach ($meet[$a] ?? [] as [$d1, $s1, $e1]) foreach ($meet[$b] ?? [] as [$d2, $s2, $e2]) {
        if ($d1 === $d2 && $s1 < $e2 && $s2 < $e1) return true;
    }
    return false;
};

// ---------- History staffing ----------
// Every undergraduate needs HIST110 (World History), HIST115 and HIST220 (The American Experience); four
// full-time History faculty (8 sections a term) cannot carry that. Two synthetic full-time History faculty
// are added (appointed Aug 2022), each with a new Library office and a login (the project's seed password).
if ((int) one("SELECT COUNT(*) AS n FROM Faculty_Department fd JOIN Faculty f USING (faculty_ID) WHERE fd.dept_ID = 'HIST' AND f.faculty_Type = 'Full-time'")['n'] < 6) {
    $hash = password_hash('Campus123!', PASSWORD_DEFAULT);
    foreach ([[200077, 'Nora', 'Whitfield', 'Female', '1983-04-12', 'Early American History', 'Assistant Professor', 'LIB-218'],
              [200078, 'Marcus', 'Bell', 'Male', '1979-09-30', 'African American History', 'Associate Professor', 'LIB-219']] as [$fid, $first, $last, $gender, $dob, $spec, $rank, $office]) {
        if (one('SELECT 1 AS ok FROM User WHERE user_ID = ?', [$fid])) continue;
        run("INSERT INTO Room (room_ID, building_ID, room_No, room_Type) VALUES (?, 'LIB', ?, 'Office')", [$office, substr($office, 4)]);
        run('INSERT INTO Office (office_ID, no_Of_Desks) VALUES (?, 1)', [$office]);
        run("INSERT INTO User (user_ID, first_Name, last_Name, gender, DOB, city, state, user_Type) VALUES (?, ?, ?, ?, ?, 'Old Westbury', 'NY', 'Faculty')", [$fid, $first, $last, $gender, $dob]);
        run("INSERT INTO Login (user_ID, user_Email, user_Password, user_Type) VALUES (?, ?, ?, 'Faculty')", [$fid, strtolower("$first.$last@campus.edu"), $hash]);
        run("INSERT INTO Faculty (faculty_ID, office_ID, specialty, `rank`, faculty_Type) VALUES (?, ?, ?, ?, 'Full-time')", [$fid, $office, $spec, $rank]);
        run('INSERT INTO Full_Time_Faculty (faculty_ID, no_Of_Classes) VALUES (?, 0)', [$fid]);
        run("INSERT INTO Faculty_Department (faculty_ID, dept_ID, percent_Time, date_Of_Appointment) VALUES (?, 'HIST', 100, '2022-08-15')", [$fid]);
    }
}

// ---------- faculty ----------
$faculty = [];
foreach (rows('SELECT f.faculty_ID AS id, f.faculty_Type AS type, MIN(fd.date_Of_Appointment) AS since
    FROM Faculty f JOIN Faculty_Department fd USING (faculty_ID) GROUP BY f.faculty_ID, f.faculty_Type') as $f) $faculty[(int) $f['id']] = $f;

// ---------- remove the old undergraduate academic records ----------
$ugIds = array_map('intval', array_column(rows("SELECT student_ID FROM Student WHERE student_Type = 'Undergraduate' AND student_ID NOT IN ($keepList) ORDER BY student_ID"), 'student_ID'));
$ugList = implode(',', $ugIds);
run("DELETE FROM Attendance WHERE student_ID IN ($ugList)");
run("DELETE FROM Student_History WHERE student_ID IN ($ugList)");
run("DELETE FROM Enrollment WHERE student_ID IN ($ugList)");
// Kept students: set aside their Fall 2026 / Spring 2027 registrations (with grades and attendance) so they hold
// no seats during the rebuild; they are re-added after it. Their earlier records stay where they are.
$currentCrns = implode(',', array_column(rows("SELECT CRN FROM Course_Section WHERE semester_ID IN ('FA26', 'SP27')"), 'CRN')) ?: '0';
$keptCurrent = rows("SELECT e.student_ID, e.CRN, e.grade, cs.course_ID, cs.semester_ID FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN
    WHERE e.student_ID IN ($keepList) AND e.CRN IN ($currentCrns) ORDER BY e.student_ID, e.CRN");
$keptHistory = rows("SELECT * FROM Student_History WHERE student_ID IN ($keepList) AND CRN IN ($currentCrns)");
$keptAttendance = rows("SELECT student_ID, CRN, attendance_Date, attendance_Status FROM Attendance WHERE student_ID IN ($keepList) AND CRN IN ($currentCrns)");
// Plain deletes (no join to Course_Section): the seat-count triggers update Course_Section.
run("DELETE FROM Attendance WHERE student_ID IN ($keepList) AND CRN IN ($currentCrns)");
run("DELETE FROM Student_History WHERE student_ID IN ($keepList) AND CRN IN ($currentCrns)");
run("DELETE FROM Enrollment WHERE student_ID IN ($keepList) AND CRN IN ($currentCrns)");
$histList = "'" . implode("','", $historical) . "'";
// Historical undergraduate sections now without anyone become candidates again; graduate ones stay.
$keepSections = [];
foreach (rows("SELECT cs.CRN, cs.course_ID, cs.section_No, cs.faculty_ID, cs.time_Slot_ID, cs.room_ID, cs.semester_ID, cs.max_Seats, l.time_Slot_ID AS lab_slot, l.lab_ID
    FROM Course_Section cs JOIN Course c USING (course_ID) LEFT JOIN Course_Section_Lab l ON l.CRN = cs.CRN
    WHERE cs.semester_ID IN ($histList) ORDER BY cs.CRN") as $s) $keepSections[] = $s;

// ---------- historical sections: existing ones, plus offerings placed like the original generator ----------
// Courses offered in a fall/spring term follow the Fall 2026 / Spring 2027 course lists; introductory and
// General Education courses get extra sections. Each is placed with an instructor from the course's
// department (appointed by then, within the 2 / 1 teaching limit, free at that time), a free lecture
// room and lecture slot, and a free Friday lab room/slot for four-credit courses. Sections that end
// with fewer than 5 students are cancelled below, as in the original generator.
$offered = ['FA' => [], 'SP' => []];
foreach (rows("SELECT DISTINCT cs.semester_ID, cs.course_ID FROM Course_Section cs JOIN Course c USING (course_ID)
    WHERE cs.semester_ID IN ('FA26', 'SP27') AND c.course_Type = 'Undergraduate' ORDER BY cs.course_ID") as $s) $offered[substr($s['semester_ID'], 0, 2)][] = $s['course_ID'];
// Foundational required courses (1000/2000-level) that gate later requirements of a held major run every
// fall and spring, so a prerequisite chain is not limited to one term a year (e.g. CS220 before CS330/335/340).
foreach (array_keys(array_flip(array_column(rows("SELECT DISTINCT m.major_ID FROM Student_Major m JOIN Student s USING (student_ID) WHERE s.student_Type = 'Undergraduate' AND s.student_ID NOT IN ($keepList)"), 'major_ID'))) as $m) {
    foreach (array_keys($majorReq[$m] ?? []) as $req) foreach ($prereqs[$req] ?? [] as [$pre]) {
        if (isset($majorReq[$m][$pre]) && level($pre) <= 2) foreach (['FA', 'SP'] as $t) if (!in_array($pre, $offered[$t], true)) $offered[$t][] = $pre;
    }
}
// Single-option General Education courses (HIST220 for The American Experience) run every fall and spring.
foreach (registrationCatalogRows('SELECT requirement_ID FROM Gen_Ed_Requirement_Course GROUP BY requirement_ID HAVING COUNT(*) = 1', []) as $r) {
    foreach (registrationCatalogRows('SELECT course_ID FROM Gen_Ed_Requirement_Course WHERE requirement_ID = ?', [$r['requirement_ID']]) as $c)
        foreach (['FA', 'SP'] as $t) if (!in_array($c['course_ID'], $offered[$t], true)) $offered[$t][] = $c['course_ID'];
}
$genEdCodes = array_fill_keys(array_merge(...array_map('array_keys', array_values($genEd))), true);
// Required by a major that undergraduates actually hold (History, Chemistry, ... have no majors yet).
$heldMajors = array_column(rows("SELECT DISTINCT m.major_ID FROM Student_Major m JOIN Student s USING (student_ID) WHERE s.student_Type = 'Undergraduate' AND s.student_ID NOT IN ($keepList)"), 'major_ID');
$requiredCodes = array_fill_keys(array_merge(...array_map(static fn ($m) => array_keys($majorReq[$m] ?? []), $heldMajors)), true);
$singleOption = array_fill_keys(array_merge(...array_map(static fn ($o) => count($o) === 1 ? array_keys($o) : [], array_values($genEd))), true);
foreach (array_keys($singleOption) as $code) foreach ($prereqs[$code] ?? [] as [$pre]) $singleOption[$pre] = true;   // e.g. HIST115 for HIST220
$genEdCategory = [];
foreach ($genEd as $cat => $options) foreach ($options as $code => $min) $genEdCategory[$code] ??= $cat;
$deptFaculty = [];
foreach (rows('SELECT dept_ID, faculty_ID FROM Faculty_Department ORDER BY faculty_ID') as $f) $deptFaculty[$f['dept_ID']][] = (int) $f['faculty_ID'];
$lectureRooms = array_column(rows('SELECT lecture_ID FROM Lecture ORDER BY lecture_ID'), 'lecture_ID');
$labRooms = array_column(rows('SELECT lab_ID FROM Lab ORDER BY lab_ID'), 'lab_ID');
$lectureSlots = array_map('intval', array_column(rows("SELECT DISTINCT time_Slot_ID FROM Course_Section WHERE semester_ID IN ('FA26','SP27') AND time_Slot_ID <= 14 ORDER BY time_Slot_ID"), 'time_Slot_ID'));
$labSlots = array_map('intval', array_column(rows("SELECT time_Slot_ID FROM Time_Slot_Day GROUP BY time_Slot_ID HAVING GROUP_CONCAT(day_ID) = 'F' ORDER BY time_Slot_ID"), 'time_Slot_ID'));
$shuffle = static function (array $list): array { for ($i = count($list) - 1; $i > 0; $i--) { $j = mt_rand(0, $i); [$list[$i], $list[$j]] = [$list[$j], $list[$i]]; } return $list; };
$sections = []; // term => crn => section
$nextCrn = max(30000, (int) one('SELECT MAX(CRN) AS n FROM Course_Section WHERE CRN < 99000')['n'] + 1);
foreach ($historical as $tid) {
    $start = $terms[$termIndex[$tid]]['start'];
    $load = $facBusy = $roomBusy = $courseNo = [];
    $sections[$tid] = [];
    $occupy = static function (int $fid, string $room, int $slot, ?string $lab, ?int $labSlot) use (&$load, &$facBusy, &$roomBusy): void {
        $load[$fid] = ($load[$fid] ?? 0) + 1;
        $facBusy[$fid][] = $slot; $roomBusy[$room][] = $slot;
        if ($lab !== null) { $facBusy[$fid][] = $labSlot; $roomBusy[$lab][] = $labSlot; }
    };
    foreach (array_filter($keepSections, static fn ($s) => $s['semester_ID'] === $tid) as $s) {
        $slots = array_values(array_filter([(int) $s['time_Slot_ID'], $s['lab_slot'] === null ? null : (int) $s['lab_slot']]));
        $sections[$tid][(int) $s['CRN']] = ['crn' => (int) $s['CRN'], 'code' => $s['course_ID'], 'faculty' => (int) $s['faculty_ID'], 'slots' => $slots,
            'students' => [], 'existing' => true, 'grad' => $courses[$s['course_ID']]['grad'], 'max' => (int) $s['max_Seats']];
        $occupy((int) $s['faculty_ID'], $s['room_ID'], (int) $s['time_Slot_ID'], $s['lab_ID'], $s['lab_slot'] === null ? null : (int) $s['lab_slot']);
        $courseNo[$s['course_ID']] = max($courseNo[$s['course_ID']] ?? 0, (int) $s['section_No']);
    }
    $wanted = [];
    foreach ($offered[substr($tid, 0, 2)] as $code) {
        if (isSeniorCapstone($code)) continue;
        $copies = 1 + (level($code) === 1 ? 2 : (level($code) === 2 ? 1 : 0)) + (isset($genEdCodes[$code]) ? 1 : 0) + (isset($singleOption[$code]) ? 2 : 0);
        $have = count(array_filter($sections[$tid], static fn ($x) => $x['code'] === $code));   // existing sections count
        for ($k = $have; $k < $copies; $k++) $wanted[] = [$k, $code];
    }
    // One of everything first (major requirements, then General Education, then the rest), then extra copies.
    $rank = static fn (string $c) => isset($singleOption[$c]) ? 0 : (isset($requiredCodes[$c]) ? 1 : (isset($genEdCodes[$c]) ? 2 : 3));
    usort($wanted, static fn ($a, $b) => $a[0] <=> $b[0] ?: $rank($a[1]) <=> $rank($b[1]) ?: strcmp($a[1], $b[1]));
    foreach ($wanted as [, $code]) {
        $isLab = $courses[$code]['credits'] === 4;
        $placed = null;
        foreach ($shuffle($deptFaculty[$courses[$code]['dept']] ?? []) as $fid) {
            if (($load[$fid] ?? 0) >= (TEACH_LOAD[$faculty[$fid]['type']] ?? 0) || $faculty[$fid]['since'] > $start) continue;
            foreach ($shuffle($lectureSlots) as $slot) {
                if ($clash([$slot], $facBusy[$fid] ?? [])) continue;
                $room = null;
                foreach ($shuffle($lectureRooms) as $r) if (!$clash([$slot], $roomBusy[$r] ?? [])) { $room = $r; break; }
                if ($room === null) continue;
                $lab = $labSlot = null;
                if ($isLab) {
                    foreach ($shuffle($labSlots) as $ls) {
                        if ($clash([$ls], $facBusy[$fid] ?? []) || $clash([$ls], [$slot])) continue;
                        foreach ($shuffle($labRooms) as $lr) if (!$clash([$ls], $roomBusy[$lr] ?? [])) { $lab = $lr; $labSlot = $ls; break 2; }
                    }
                    if ($lab === null) continue;
                }
                $placed = [$fid, $slot, $room, $lab, $labSlot];
                break 2;
            }
        }
        if ($placed === null) continue;                                                       // no teaching capacity left
        [$fid, $slot, $room, $lab, $labSlot] = $placed;
        $crn = $nextCrn++;
        $no = ($courseNo[$code] = ($courseNo[$code] ?? 0) + 1);
        $sections[$tid][$crn] = ['crn' => $crn, 'code' => $code, 'faculty' => $fid, 'slots' => array_values(array_filter([$slot, $labSlot])), 'students' => [],
            'existing' => false, 'grad' => false, 'max' => 10, 'row' => [$crn, $code, sprintf('%03d', $no), $fid, $slot, $room, $tid, 10],
            'lab' => $lab === null ? null : [$crn, $lab, $labSlot]];
        $occupy($fid, $room, $slot, $lab, $labSlot);
    }
}

// ---------- students: cohort, ability, programs ----------
$students = [];
foreach (rows("SELECT s.student_ID AS id, s.major_ID AS major, s.student_Year AS label, u.undergraduate_Student_Type AS type
    FROM Student s JOIN Undergraduate_Student u USING (student_ID) WHERE s.student_Type = 'Undergraduate' AND s.student_ID NOT IN ($keepList) ORDER BY s.student_ID") as $s) {
    $id = (int) $s['id'];
    $majors = array_column(rows('SELECT major_ID FROM Student_Major WHERE student_ID = ? ORDER BY date_Of_Choice, major_ID', [$id]), 'major_ID');
    if (!in_array($s['major'], $majors, true)) array_unshift($majors, $s['major']);
    $minors = array_column(rows('SELECT minor_ID FROM Student_Minor WHERE student_ID = ?', [$id]), 'minor_ID');
    $ft = $s['type'] === 'Full-time';
    // Intended class -> number of completed terms before Fall 2026, so the earned-credit thresholds produce it.
    $past = match ($s['label']) {
        'Freshman' => $ft ? (rnd() < 0.7 ? 0 : 1) : mt_rand(0, 2),
        'Sophomore' => $ft ? 2 : mt_rand(4, 5),
        'Junior' => $ft ? (rnd() < 0.75 ? 4 : 5) : mt_rand(7, 8),
        default => $ft ? (rnd() < 0.55 ? 7 : 6) : 8,
    };
    // Computer Science runs Senior Capstone in Fall 2026: most full-time CS Seniors are in their final semester.
    // The Computer Science graduating cohort: full-time CS students labelled Junior or Senior in the seed
    // (labels were random) are fourth-year students who entered in Spring 2023; 100001 stays the
    // representative Junior. Whether each one actually graduates still depends on their own grades.
    if ($ft && in_array($s['label'], ['Senior', 'Junior'], true) && $s['major'] === 'CS-BS') { rnd(); $past = 7; }
    $ability = min(3.95, max(0.9, gauss(2.85, 0.68)));
    if ($id === 100001) { $past = 4; $ability = 3.45; }           // representative Junior (fixed for presentations)
    $graduating = $ft && $past === 7;                                // completes in Fall 2026
    $students[$id] = ['id' => $id, 'major' => $s['major'], 'majors' => $majors, 'minors' => $minors, 'ft' => $ft, 'past' => $past,
        'entry' => $current - $past, 'ability' => $ability, 'graduating' => $graduating, 'attempts' => [], 'best' => []];
}

// ---------- planning: which course codes a student should take next ----------
$met = static function (array $st, string $code, string $min): bool {
    $g = $st['best'][$code] ?? null;
    return $g !== null && $g > 0 && $g >= auditGradeRank($min);
};
$earned = static function (array $st) use ($courses): int {
    $n = 0;
    foreach ($st['best'] as $code => $rank) if ($rank > 0) $n += $courses[$code]['credits'];
    return $n;
};
$fa26Codes = array_flip(array_column(rows("SELECT DISTINCT course_ID FROM Course_Section WHERE semester_ID = 'FA26'"), 'course_ID'));
$repeatMin = [];
foreach (array_keys($courses) as $c) $repeatMin[$c] = courseRepeatMinimum($c);
$plan = static function (array $st, int $credits) use ($majorReq, $minorReq, $genEd, $liberal, $majorElectives, $supplemental, $met, $fa26Codes, $courses, $prereqs, $repeatMin): array {
    $wants = [];
    $add = static function (string $code, float $priority) use (&$wants) { $wants[$code] = min($wants[$code] ?? 99.0, $priority); };
    foreach ($st['attempts'] as $a) if ($a['grade'] === 'F') $add($a['code'], 0);                      // retake failures
    // Retake a passed requirement or prerequisite whose grade is below the minimum a later rule needs.
    $needed = [];
    foreach ($st['majors'] as $m) foreach ($majorReq[$m] ?? [] as $c => $min) { $needed[$c] = true; foreach ($prereqs[$c] ?? [] as [$pre]) $needed[$pre] = true; }
    foreach ($st['minors'] as $m) foreach ($minorReq[$m] ?? [] as $c => $min) $needed[$c] = true;
    foreach ($genEd as $options) foreach ($options as $c => $min) $needed[$c] = true;
    foreach ($st['best'] as $c => $rank) if ($rank > 0 && isset($needed[$c]) && $rank < ($repeatMin[$c] ?? 0)) $add($c, 0.5);
    $gen = 0;
    foreach ($genEd as $options) {
        if (array_filter(array_keys($options), static fn ($c) => $met($st, $c, $options[$c]))) continue;
        $codes = array_keys($options);
        $first = $st['id'] % count($codes);                                                            // students prefer different options
        $priority = $gen++ < 2 || $credits < 45 || $st['graduating'] ? 1 : 3;                          // Gen Ed early
        foreach ([...array_slice($codes, $first), ...array_slice($codes, 0, $first)] as $k => $c) $add($c, $priority + $k / 100);
    }
    foreach ($st['majors'] as $i => $major) foreach ($majorReq[$major] ?? [] as $code => $min) {
        if ($met($st, $code, $min) || isSeniorCapstone($code)) continue;
        $p = 2 + level($code) / 10 + $i;
        if ($st['graduating'] && !isset($fa26Codes[$code])) $p -= 1;                                    // finish what Fall 2026 does not offer
        $add($code, $p);
    }
    foreach ($st['minors'] as $minor) foreach ($minorReq[$minor] ?? [] as $code => $min) if (!$met($st, $code, $min)) $add($code, 4);
    if ($st['major'] === 'CS-BS') {
        // Diversity and proficiency (minimum C) and two Major Electives: requirements like any other from Junior standing on.
        $upper = $st['graduating'] || $credits >= 57;
        foreach ($supplemental as $options) {
            if (array_filter(array_keys($options), static fn ($c) => $met($st, $c, $options[$c]))) continue;
            foreach (array_keys($options) as $k => $c) $add($c, ($upper ? 2.6 : 4) + $k / 100);
        }
        $done = count(array_filter($majorElectives, static fn ($c) => $met($st, $c, 'C')));
        $need = $st['graduating'] ? 3 : 2;                                                                // on-track graduates keep a margin
        if ($done < $need) foreach ($majorElectives as $k => $c) if (!isset($st['best'][$c])) $add($c, ($upper ? 2.6 : 5) + $k / 100);
    }
    // On-track graduates use applicable four-credit lab sciences (Liberal Arts / free elective) to keep a
    // credit margin: 8 terms of 3-credit courses leave no room for a single lighter term.
    if ($st['graduating']) foreach ($liberal as $c) if (($courses[$c]['credits'] ?? 3) === 4 && !isset($st['best'][$c])) $add($c, 2.9);
    $offset = $st['id'] % max(1, count($liberal));
    foreach ([...array_slice($liberal, $offset), ...array_slice($liberal, 0, $offset)] as $c) if (!isset($st['best'][$c]) && ($credits < 57 || level($c) >= 2)) $add($c, 6);
    foreach ($courses as $c => $info) if (!$info['grad'] && !isset($st['best'][$c]) && !isSeniorCapstone($c) && ($credits < 57 || level($c) >= 2)
        && in_array($info['dept'], array_map(static fn ($m) => explode('-', $m)[0], [...$st['majors'], ...$st['minors']]), true)) $add($c, 7);
    // General (lower-level, any department) electives only for Freshmen and Sophomores; upper-level
    // students fill with Liberal Arts, their own programs' departments and electives that apply.
    // Free electives toward the degree total: lower-level for Freshmen/Sophomores, 2000/3000-level (never
    // 1000-level filler) for Juniors and Seniors. Standing and prerequisites still apply when registering.
    foreach ($courses as $c => $info) if (!$info['grad'] && !isset($st['best'][$c]) && !isSeniorCapstone($c)
        && ($credits < 57 ? level($c) <= 2 : in_array(level($c), [2, 3], true))) $add($c, 8);
    // Plan unmet prerequisites ahead of the course that needs them (e.g. HIST115 before HIST220).
    for ($round = 0; $round < 3; $round++) foreach ($wants as $code => $priority) if ($priority < 6) foreach ($prereqs[$code] ?? [] as [$pre, $min]) {
        if (!$met($st, $pre, $min) && !isset($st['best'][$pre])) $add($pre, $priority - 0.05);
    }
    asort($wants);
    return array_keys($wants);
};
$eligibleNow = static function (array $st, string $code, int $credits) use ($prereqs, $met, $courses, $repeatMin): bool {
    if (!isset($courses[$code]) || $courses[$code]['grad'] || isSeniorCapstone($code)) return false;
    // A passed course is repeated only below the highest minimum a rule requires of it (checkAdd's rule).
    if (isset($st['best'][$code]) && $st['best'][$code] > 0 && $st['best'][$code] >= $repeatMin[$code]) return false;
    if (!standingAllows($credits, $code)) return false;
    foreach ($prereqs[$code] ?? [] as [$pre, $min]) if (!$met($st, $pre, $min)) return false;
    return true;
};

// A Gen Ed option that is not also required elsewhere: take at most one per category per term.
$plan_isGenEdPick = static function (array $st, string $code) use ($majorReq, $minorReq): bool {
    foreach ([...$st['majors']] as $m) if (isset($majorReq[$m][$code])) return false;
    foreach ($st['minors'] as $m) if (isset($minorReq[$m][$code])) return false;
    return true;
};

// ---------- historical terms ----------
foreach ($historical as $tid) {
    $ti = $termIndex[$tid];
    $attending = array_filter($students, static fn ($s) => $s['entry'] <= $ti);
    // Priority registration: students on track to graduate in Fall 2026 first, then by earned credits.
    uasort($attending, static fn ($a, $b) => ($b['graduating'] <=> $a['graduating']) ?: ($earned($b) <=> $earned($a)) ?: $a['id'] <=> $b['id']);
    $chosen = [];
    $register = static function (array $ids, array $excluded) use (&$students, &$sections, &$chosen, $tid, $plan, $eligibleNow, $earned, $courses, $clash, $genEdCategory, $plan_isGenEdPick) {
        foreach ($ids as $id) {
            $st = $students[$id];
            $credits = $earned($st);
            $target = $st['graduating'] ? 16 : ($st['ft'] ? mt_rand(15, 16) : mt_rand(6, 8));
            $have = array_sum(array_map(static fn ($crn) => $courses[$sections[$tid][$crn]['code']]['credits'], $chosen[$id] ?? []));
            $slots = [];
            foreach ($chosen[$id] ?? [] as $crn) $slots = [...$slots, ...$sections[$tid][$crn]['slots']];
            $codes = array_map(static fn ($crn) => $sections[$tid][$crn]['code'], $chosen[$id] ?? []);
            $cats = array_flip(array_filter(array_map(static fn ($c) => $genEdCategory[$c] ?? null, $codes)));
            foreach ($plan($st, $credits) as $code) {
                if ($have >= ($st['graduating'] ? $target : $target - 1)) break;
                if (in_array($code, $codes, true) || !$eligibleNow($st, $code, $credits)) continue;
                if (isset($genEdCategory[$code], $cats[$genEdCategory[$code]]) && $plan_isGenEdPick($st, $code)) continue;
                $cr = $courses[$code]['credits'];
                if ($have + $cr > ($st['ft'] ? 16 : 8)) continue;
                foreach ($sections[$tid] as $crn => $sec) {
                    if ($sec['code'] !== $code || isset($excluded[$crn]) || count($sec['students']) >= $sec['max'] || $clash($sec['slots'], $slots)) continue;
                    $sections[$tid][$crn]['students'][] = $id;
                    $chosen[$id][] = $crn; $codes[] = $code; $slots = [...$slots, ...$sec['slots']]; $have += $cr;
                    if (isset($genEdCategory[$code])) $cats[$genEdCategory[$code]] = true;
                    break;
                }
            }
        }
    };
    $register(array_keys($attending), []);
    $cancelled = [];
    for ($pass = 0; $pass < 4; $pass++) {                                                                  // a section needs 5 to run
        // Balance first: move students from a sibling section above the minimum into a small one
        // (as a registrar would), when the move causes no time conflict for that student.
        foreach ($sections[$tid] as $crn => $small) {
            if ($small['grad'] || isset($cancelled[$crn]) || count($small['students']) >= 5 || !$small['students']) continue;
            foreach ($sections[$tid] as $sib => $big) {
                if ($sib === $crn || $big['code'] !== $small['code']) continue;
                foreach ($sections[$tid][$sib]['students'] as $k => $sid) {
                    if (count($sections[$tid][$crn]['students']) >= 5 || count($sections[$tid][$sib]['students']) <= 5) break;
                    $others = [];
                    foreach ($chosen[$sid] as $c) if ($c !== $sib) $others = [...$others, ...$sections[$tid][$c]['slots']];
                    if ($clash($sections[$tid][$crn]['slots'], $others)) continue;
                    unset($sections[$tid][$sib]['students'][$k]);
                    $sections[$tid][$crn]['students'][] = $sid;
                    $chosen[$sid] = array_values(array_map(static fn ($c) => $c === $sib ? $crn : $c, $chosen[$sid]));
                }
                $sections[$tid][$sib]['students'] = array_values($sections[$tid][$sib]['students']);
            }
        }
        $small = array_filter($sections[$tid], static fn ($s) => !$s['grad'] && !isset($cancelled[$s['crn']]) && count($s['students']) < 5);
        if (!$small) break;
        $affected = [];
        foreach ($small as $crn => $s) {
            $cancelled[$crn] = true;
            foreach ($s['students'] as $id) { $chosen[$id] = array_values(array_diff($chosen[$id], [$crn])); $affected[$id] = true; }
            $sections[$tid][$crn]['students'] = [];
        }
        $register(array_keys(array_intersect_key($attending, $affected)), $cancelled);
    }
    foreach ($cancelled as $crn => $_) if (count($sections[$tid][$crn]['students']) < 5) {
        foreach ($sections[$tid][$crn]['students'] as $id) $chosen[$id] = array_values(array_diff($chosen[$id], [$crn]));
        $sections[$tid][$crn]['students'] = []; $sections[$tid][$crn]['cancelled'] = true;
    }
    // Grades: ability, course level and some noise. Failures are retaken later; credit counts once.
    foreach ($chosen as $id => $crns) foreach ($crns as $crn) {
        $code = $sections[$tid][$crn]['code'];
        $grade = letter(gauss($students[$id]['ability'] - 0.15 * (level($code) - 1), 0.75));
        $students[$id]['attempts'][] = ['code' => $code, 'crn' => $crn, 'term' => $tid, 'grade' => $grade];
        $rank = auditGradeRank($grade);
        if (!isset($students[$id]['best'][$code]) || $rank > $students[$id]['best'][$code]) $students[$id]['best'][$code] = $rank;
    }
}

// ---------- write historical sections and transcripts ----------
$insertSection = 'INSERT INTO Course_Section (CRN, course_ID, section_No, faculty_ID, time_Slot_ID, room_ID, semester_ID, max_Seats) VALUES (?, ?, ?, ?, ?, ?, ?, ?)';
foreach ($sections as $tid => $list) foreach ($list as $crn => $s) {
    $running = count($s['students']) >= 5 || $s['grad'];
    // A section that still holds a kept student's own earlier records is not removed.
    $keptHere = $keepStudents && one("SELECT 1 AS ok FROM Enrollment WHERE CRN = ? AND student_ID IN ($keepList)
        UNION SELECT 1 FROM Student_History WHERE CRN = ? AND student_ID IN ($keepList)", [$crn, $crn]);
    if ($s['existing'] && !$running && !$keptHere) {
        run('DELETE FROM Faculty_History WHERE CRN = ?', [$crn]);
        run('DELETE FROM Course_Section WHERE CRN = ?', [$crn]);
    } elseif (!$s['existing'] && $running) {
        run($insertSection, $s['row']);
        if ($s['lab']) run('INSERT INTO Course_Section_Lab (CRN, lab_ID, time_Slot_ID) VALUES (?, ?, ?)', $s['lab']);
    }
    if ($running && !$s['grad']) {
        run('INSERT IGNORE INTO Faculty_History (faculty_ID, CRN, semester_ID) VALUES (?, ?, ?)', [$s['faculty'], $crn, $tid]);
        // Seats reflect the enrollments inserted below through the existing trigger.
    }
}
foreach ($students as $id => $st) foreach ($st['attempts'] as $a) {
    run('INSERT INTO Enrollment (student_ID, CRN, grade) VALUES (?, ?, ?)', [$id, $a['crn'], $a['grade']]);
    run('INSERT INTO Student_History (student_ID, CRN, semester_ID, grade) VALUES (?, ?, ?, ?)', [$id, $a['crn'], $a['term'], $a['grade']]);
}

// ---------- current (Fall 2026) and future (Spring 2027): offerings sized to demand, registration through checkAdd() ----------
// Order per term: (1) measure demand from each student's planned, currently eligible courses; (2) reassign
// sections nobody needs to short courses in the same department (same instructor, room and time, so no new
// conflicts); (3) add sections only for any remaining shortfall, with the same checks as Admin Create Section;
// (4) register every student through checkAdd(); (5) cancel sections still under 5 students and re-register
// their students. Students who have completed their degree are not registered.
$degreeComplete = static function (int $id): bool {
    $d = loadDegreeAudit($id)['degree_requirements'] ?? null;
    return $d && $d['credits_required'] !== null && $d['status'] === 'Credit target met'
        && !array_filter($d['checklist'], static fn ($i) => $i['status'] !== 'Completed');
};
$termOf = static fn (string $tid) => one('SELECT semester_ID, start_Date, add_End FROM Semester WHERE semester_ID = ?', [$tid]);
$heldNow = static fn () => array_fill_keys(array_map('intval', array_column(rows('SELECT DISTINCT student_ID FROM Student_Hold'), 'student_ID')), true);
$registeredIn = static fn (int $id, string $tid) => array_column(rows('SELECT cs.course_ID FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN
    WHERE e.student_ID = ? AND cs.semester_ID = ?', [$id, $tid]), 'course_ID');
$loadIn = static fn (int $id, string $tid) => (int) one('SELECT COALESCE(SUM(c.course_Credits), 0) AS n FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN
    JOIN Course c ON c.course_ID = cs.course_ID WHERE e.student_ID = ? AND cs.semester_ID = ?', [$id, $tid])['n'];
$targetFor = static fn (array $st) => $st['graduating'] ? 12 : ($st['ft'] ? 15 : 7);
$capFor = static fn (array $st) => $st['graduating'] ? 13 : ($st['ft'] ? 16 : 8);   // graduating Seniors keep 3 credits for Capstone
// Courses a student would register for now, in plan order (eligible on the transcript, not already taken this or an earlier open term).
$wantsNow = static function (array $st, array $taking) use ($plan, $eligibleNow, $earned): array {
    $credits = $earned($st);
    return array_values(array_filter($plan($st, $credits), static fn ($c) => !in_array($c, $taking, true) && $eligibleNow($st, $c, $credits)));
};
// The checks Admin Create Section runs (department, load, meeting pattern, faculty/room conflicts, room capacity).
$sectionProblems = static function (string $code, int $fid, int $slot, string $room, string $tid): ?string {
    $course = one('SELECT course_ID, dept_ID, course_Type, course_Credits FROM Course WHERE course_ID = ?', [$code]);
    try { validateSectionSchedule($course, $slot); } catch (RuleError $e) { return $e->getMessage(); }
    if (!one('SELECT 1 AS ok FROM Faculty_Department WHERE faculty_ID = ? AND dept_ID = ?', [$fid, $course['dept_ID']])) return 'department';
    $type = one('SELECT faculty_Type FROM Faculty WHERE faculty_ID = ?', [$fid])['faculty_Type'];
    if ((int) one('SELECT COUNT(*) AS n FROM Course_Section WHERE faculty_ID = ? AND semester_ID = ?', [$fid, $tid])['n'] >= TEACH_LOAD[$type]) return 'load';
    if (one('SELECT 1 AS ok FROM ' . MEETINGS . ' m WHERE m.faculty_ID = ? AND m.semester_ID = ? AND ' . overlapsAny('m.time_Slot_ID', 1) . ' LIMIT 1', [$fid, $tid, $slot])) return 'faculty time';
    if (one('SELECT 1 AS ok FROM ' . MEETINGS . ' m WHERE m.room_ID = ? AND m.semester_ID = ? AND ' . overlapsAny('m.time_Slot_ID', 1) . ' LIMIT 1', [$room, $tid, $slot])) return 'room time';
    if ((int) (one('SELECT COALESCE(lab.work_Stations, lec.seats) AS cap FROM Room r LEFT JOIN Lab lab ON lab.lab_ID = r.room_ID LEFT JOIN Lecture lec ON lec.lecture_ID = r.room_ID WHERE r.room_ID = ?', [$room])['cap'] ?? 0) < 10) return 'room size';
    return null;
};
$nextSectionNo = static fn (string $code, string $tid) => sprintf('%03d', 1 + (int) one('SELECT COALESCE(MAX(CAST(section_No AS UNSIGNED)), 0) AS n FROM Course_Section WHERE course_ID = ? AND semester_ID = ?', [$code, $tid])['n']);
$offeringLog = ['reassigned' => [], 'added' => [], 'cancelled' => [], 'not_placed' => []];
$priorityClass = static function (string $code) use ($genEdCodes, $singleOption, $requiredCodes): int {
    if (isset($singleOption[$code]) || isset($genEdCodes[$code]) || level($code) === 1) return 0;   // Gen Ed and foundational
    if (isset($requiredCodes[$code])) return level($code) >= 4 ? 1 : 2;                              // Senior, then Junior/other major requirements
    return 3;
};
$addSection = static function (string $code, string $tid) use ($sectionProblems, $nextSectionNo, $courses, $lectureRooms, $labRooms, $lectureSlots, $labSlots, $deptFaculty, $shuffle, &$offeringLog): bool {
    foreach ($shuffle($deptFaculty[$courses[$code]['dept']] ?? []) as $fid) foreach ($shuffle($lectureSlots) as $slot) foreach ($shuffle($lectureRooms) as $room) {
        if ($sectionProblems($code, $fid, $slot, $room, $tid) !== null) continue;
        $lab = null;
        if ($courses[$code]['credits'] === 4) {   // four-credit courses also meet in a Friday lab with the same instructor
            foreach ($shuffle($labSlots) as $ls) foreach ($shuffle($labRooms) as $lr) {
                if (one('SELECT 1 AS ok FROM ' . MEETINGS . ' m WHERE (m.faculty_ID = ? OR m.room_ID = ?) AND m.semester_ID = ? AND ' . overlapsAny('m.time_Slot_ID', 1) . ' LIMIT 1', [$fid, $lr, $tid, $ls])) continue;
                $lab = [$lr, $ls]; break 2;
            }
            if ($lab === null) continue;
        }
        $crn = (int) one('SELECT COALESCE(MAX(CRN), 10000) + 1 AS n FROM Course_Section WHERE CRN < 99000')['n'];
        run('INSERT INTO Course_Section (CRN, course_ID, section_No, faculty_ID, time_Slot_ID, room_ID, semester_ID, max_Seats) VALUES (?, ?, ?, ?, ?, ?, ?, 10)',
            [$crn, $code, $nextSectionNo($code, $tid), $fid, $slot, $room, $tid]);
        if ($lab) run('INSERT INTO Course_Section_Lab (CRN, lab_ID, time_Slot_ID) VALUES (?, ?, ?)', [$crn, $lab[0], $lab[1]]);
        $offeringLog['added'][] = "$tid $code (CRN $crn)";
        return true;
    }
    return false;
};
$adjustOfferings = static function (string $tid, array $exclude) use (&$students, $wantsNow, $targetFor, $capFor, $earned, $majorReq, $courses, $registeredIn, $heldNow, $priorityClass, $addSection, $nextSectionNo, &$offeringLog): void {
    $held = $heldNow();
    $demand = $protected = [];
    foreach ($students as $id => $st) {
        if (isset($held[$id]) || isset($exclude[$id])) continue;
        $taking = $tid === 'SP27' ? $registeredIn($id, 'FA26') : [];
        $have = 0;
        // Seniors need every remaining major course to graduate: those offerings are kept, and all count as demand.
        if (undergraduateClassYear($earned($st)) === 'Senior') foreach ($wantsNow($st, $taking) as $code) {
            foreach ($st['majors'] as $m) if (isset($majorReq[$m][$code])) { $protected[$code] = true; $demand[$code] = ($demand[$code] ?? 0) + 1; $have += $courses[$code]['credits']; }
        }
        foreach ($wantsNow($st, $taking) as $code) {
            if (isset($protected[$code]) && undergraduateClassYear($earned($st)) === 'Senior') continue;
            if ($have >= $targetFor($st)) break;
            if ($have + $courses[$code]['credits'] > $capFor($st)) continue;
            $demand[$code] = ($demand[$code] ?? 0) + 1; $have += $courses[$code]['credits'];
        }
    }
    $sections = rows("SELECT cs.CRN, cs.course_ID, cs.max_Seats, cs.faculty_ID, cs.time_Slot_ID, l.CRN AS lab FROM Course_Section cs JOIN Course c USING (course_ID)
        LEFT JOIN Course_Section_Lab l ON l.CRN = cs.CRN WHERE cs.semester_ID = ? AND c.course_Type = 'Undergraduate' ORDER BY cs.CRN DESC", [$tid]);
    $capacity = [];
    foreach ($sections as $s) $capacity[$s['course_ID']] = ($capacity[$s['course_ID']] ?? 0) + (int) $s['max_Seats'];
    $short = static function () use (&$demand, &$capacity, $priorityClass): array {
        $list = array_filter(array_map(static fn ($c) => ($demand[$c] ?? 0) - ($capacity[$c] ?? 0), array_combine(array_keys($demand), array_keys($demand))), static fn ($n) => $n > 0);
        uksort($list, static fn ($a, $b) => $priorityClass($a) <=> $priorityClass($b) ?: $list[$b] <=> $list[$a] ?: strcmp($a, $b));
        return $list;
    };
    // Reassign: a section whose seats nobody needs (a whole spare section, or a single section wanted by fewer than 5).
    foreach ($sections as $s) {
        $code = $s['course_ID'];
        if (isSeniorCapstone($code) || $s['lab'] !== null || isset($protected[$code])) continue;
        $spare = ($capacity[$code] ?? 0) - ($demand[$code] ?? 0);
        $optional = $priorityClass($code) === 3;   // an optional elective yields to short General Education in its department
        $genEdShort = array_filter(array_keys($short()), static fn ($t) => $priorityClass($t) === 0 && $courses[$t]['dept'] === $courses[$code]['dept']);
        if ($spare < (int) $s['max_Seats'] && ($demand[$code] ?? 0) >= 5 && !($optional && $genEdShort)) continue;
        foreach (array_keys($short()) as $target) {
            if ($spare < (int) $s['max_Seats'] && ($demand[$code] ?? 0) >= 5 && $priorityClass($target) !== 0) continue;
            if ($courses[$target]['dept'] !== $courses[$code]['dept'] || $courses[$target]['credits'] !== 3 || isSeniorCapstone($target)) continue;
            try { validateSectionSchedule(one('SELECT course_ID, course_Type, course_Credits FROM Course WHERE course_ID = ?', [$target]), (int) $s['time_Slot_ID']); } catch (RuleError) { continue; }
            run('UPDATE Course_Section SET course_ID = ?, section_No = ? WHERE CRN = ?', [$target, $nextSectionNo($target, $tid), $s['CRN']]);
            $capacity[$code] -= (int) $s['max_Seats']; $capacity[$target] = ($capacity[$target] ?? 0) + (int) $s['max_Seats'];
            $offeringLog['reassigned'][] = "$tid CRN {$s['CRN']} $code -> $target";
            break;
        }
    }
    // Add sections for the remaining shortfall (at least 5 students' worth, so a new section can run).
    foreach ($short() as $code => $n) {
        for ($k = 0; $k < intdiv($n + 5, 10); $k++) {
            if (!$addSection($code, $tid)) { $offeringLog['not_placed'][] = "$tid $code"; break; }
            $capacity[$code] = ($capacity[$code] ?? 0) + 10;
        }
    }
};
$registerTerm = static function (string $tid, string $asOf, bool $hideLaterHolds, array $exclude, ?callable $offer, ?callable $addSection = null, ?callable $springPending = null) use (&$students, $wantsNow, $earned, $courses, $clash, $registeredIn, $loadIn, $targetFor, $capFor, $degreeComplete, &$offeringLog): array {
    $savedHolds = [];
    if ($hideLaterHolds) { // reconstructing registration during the add period: holds placed later did not exist yet
        $savedHolds = rows('SELECT * FROM Student_Hold WHERE hold_Date > ?', [substr($asOf, 0, 10)]);
        run('DELETE FROM Student_Hold WHERE hold_Date > ?', [substr($asOf, 0, 10)]);
    }
    run('SET @rebuild_saved_ts = @@timestamp');
    run('SET timestamp = UNIX_TIMESTAMP(?)', [$asOf]);
    foreach ($students as $id => $st) if ($degreeComplete($id)) $exclude[$id] = 'degree complete';
    if ($offer) $offer($tid, $exclude);
    $order = array_diff_key($students, $exclude);
    uasort($order, static fn ($a, $b) => ($b['graduating'] <=> $a['graduating']) ?: ($earned($b) <=> $earned($a)) ?: $a['id'] <=> $b['id']);
    $register = static function (array $ids, array $cancelled) use (&$students, $tid, $wantsNow, $courses, $clash, $registeredIn, $loadIn, $targetFor, $capFor): void {
        $sectionsByCode = $slotsOf = [];
        foreach (rows('SELECT cs.CRN, cs.course_ID, cs.time_Slot_ID, l.time_Slot_ID AS lab_slot FROM Course_Section cs LEFT JOIN Course_Section_Lab l ON l.CRN = cs.CRN
            WHERE cs.semester_ID = ? ORDER BY cs.CRN', [$tid]) as $s) {
            $sectionsByCode[$s['course_ID']][] = (int) $s['CRN'];
            $slotsOf[(int) $s['CRN']] = array_values(array_filter([(int) $s['time_Slot_ID'], $s['lab_slot'] === null ? null : (int) $s['lab_slot']]));
        }
        $capstoneSlots = [];
        foreach (SENIOR_CAPSTONE_COURSES as $cap) foreach ($sectionsByCode[$cap] ?? [] as $crn) $capstoneSlots = [...$capstoneSlots, ...$slotsOf[$crn]];
        foreach ($ids as $id) {
            $st = $students[$id];
            $have = $loadIn($id, $tid);
            $taking = [...$registeredIn($id, $tid), ...($tid === 'SP27' ? $registeredIn($id, 'FA26') : [])];
            foreach ($wantsNow($st, $taking) as $code) {
                if ($have >= $targetFor($st)) break;
                if (!isset($sectionsByCode[$code]) || $have + $courses[$code]['credits'] > $capFor($st)) continue;
                foreach ($sectionsByCode[$code] as $crn) {
                    if ($st['graduating'] && $clash($slotsOf[$crn], $capstoneSlots)) continue;          // keep Capstone's time free
                    try { checkAdd($id, $crn, false); } catch (RuleError) { continue; }
                    run('INSERT INTO Enrollment (student_ID, CRN, grade) VALUES (?, ?, NULL)', [$id, $crn]);
                    $have += $courses[$code]['credits'];
                    break;
                }
            }
            foreach (SENIOR_CAPSTONE_COURSES as $cap) foreach ($sectionsByCode[$cap] ?? [] as $crn) {   // the validator decides
                try { checkAdd($id, $crn, false); } catch (RuleError) { continue; }
                run('INSERT INTO Enrollment (student_ID, CRN, grade) VALUES (?, ?, NULL)', [$id, $crn]);
                break 2;
            }
        }
    };
    $register(array_keys($order), []);
    // A section needs 5 students to run: cancel the rest before the term, drop any Capstone that loses a
    // course it depends on, and register the affected students again.
    for ($pass = 0; $pass < 5; $pass++) {
        $small = rows("SELECT cs.CRN, cs.course_ID, COUNT(e.student_ID) AS n FROM Course_Section cs JOIN Course c USING (course_ID) LEFT JOIN Enrollment e ON e.CRN = cs.CRN
            WHERE cs.semester_ID = ? AND c.course_Type = 'Undergraduate' GROUP BY cs.CRN, cs.course_ID HAVING COUNT(e.student_ID) < 5", [$tid]);
        if ($springPending) $small = array_values(array_filter($small, static fn ($x) => isSeniorCapstone($x['course_ID']) || (int) $x['n'] + $springPending($x['course_ID']) < 5));
        if (!$small) break;
        $affected = [];
        foreach ($small as $s) {
            foreach (rows('SELECT student_ID FROM Enrollment WHERE CRN = ?', [$s['CRN']]) as $e) $affected[(int) $e['student_ID']] = true;
            run('DELETE FROM Enrollment WHERE CRN = ?', [$s['CRN']]);
            run('DELETE FROM Course_Section WHERE CRN = ?', [$s['CRN']]);
            $offeringLog['cancelled'][] = "$tid {$s['course_ID']} (CRN {$s['CRN']})";
        }
        foreach (array_keys($affected) as $id) if (capstoneScheduleProblem($id) !== null) {
            run('DELETE e FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN WHERE e.student_ID = ? AND cs.semester_ID = ? AND cs.course_ID IN (\'' . implode("','", SENIOR_CAPSTONE_COURSES) . '\')', [$id, $tid]);
        }
        $below = array_filter(array_keys($order), static fn ($id) => $loadIn($id, $tid) < $targetFor($students[$id]));
        $register(array_values(array_unique([...array_keys($affected), ...$below])), []);
    }
    // Under-loaded full-time students: pool all of their remaining eligible options; a course that at least 5 of
    // them can take gets a section (department capacity and conflict checks as above), then they register again.
    for ($round = 0; $round < 3 && $addSection !== null; $round++) {
        $below = array_values(array_filter(array_keys($order), static fn ($id) => $students[$id]['ft'] && $loadIn($id, $tid) < 12));
        if (!$below) break;
        $tally = [];
        foreach ($below as $id) {
            $taking = [...$registeredIn($id, $tid), ...($tid === 'SP27' ? $registeredIn($id, 'FA26') : [])];
            foreach ($wantsNow($students[$id], $taking) as $code) $tally[$code][] = $id;
        }
        $opened = false;
        uasort($tally, static fn ($a, $b) => count($b) <=> count($a));
        foreach ($tally as $code => $ids) {
            if (count($ids) < 5 || isSeniorCapstone($code)) continue;
            $free = (int) (one('SELECT COALESCE(SUM(available_Seats), 0) AS n FROM Course_Section WHERE course_ID = ? AND semester_ID = ?', [$code, $tid])['n']);
            if ($free >= count($ids)) continue;
            if ($addSection($code, $tid)) $opened = true;
        }
        if (!$opened) break;
        $register($below, []);
        foreach (rows("SELECT cs.CRN, cs.course_ID FROM Course_Section cs JOIN Course c USING (course_ID) LEFT JOIN Enrollment e ON e.CRN = cs.CRN
            WHERE cs.semester_ID = ? AND c.course_Type = 'Undergraduate' GROUP BY cs.CRN, cs.course_ID HAVING COUNT(e.student_ID) < 5", [$tid]) as $sm) {
            if ($springPending && !isSeniorCapstone($sm['course_ID']) && (int) one('SELECT COUNT(*) AS n FROM Enrollment WHERE CRN = ?', [$sm['CRN']])['n'] + $springPending($sm['course_ID']) >= 5) continue;
            $ids = array_map('intval', array_column(rows('SELECT student_ID FROM Enrollment WHERE CRN = ?', [$sm['CRN']]), 'student_ID'));
            run('DELETE FROM Enrollment WHERE CRN = ?', [$sm['CRN']]);
            run('DELETE FROM Course_Section WHERE CRN = ?', [$sm['CRN']]);
            $offeringLog['cancelled'][] = "$tid {$sm['course_ID']} (CRN {$sm['CRN']})";
            if ($ids) $register($ids, []);
        }
    }
    run('SET timestamp = @rebuild_saved_ts');
    foreach ($savedHolds as $h) run('INSERT INTO Student_Hold (student_ID, hold_ID, hold_Date) VALUES (?, ?, ?)', [$h['student_ID'], $h['hold_ID'], $h['hold_Date']]);
    $added = [];
    foreach (rows('SELECT e.student_ID, e.CRN FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN JOIN Student s ON s.student_ID = e.student_ID
        WHERE cs.semester_ID = ? AND s.student_Type = \'Undergraduate\'', [$tid]) as $e) $added[(int) $e['student_ID']][] = (int) $e['CRN'];
    return $added;
};
// Spring 2027 registration is still open and its prerequisites may be in progress this fall: a section is
// "pending" (kept) when at least 5 students need it for an open requirement and will meet its standing and
// prerequisites once their Fall 2026 courses are graded (projected, not stored).
$springPending = static function (string $code) use (&$students, $earned, $prereqs, $majorReq, $minorReq, $genEd, $met, $courses, $registeredIn): int {
    $n = 0;
    $held = array_fill_keys(array_map('intval', array_column(rows('SELECT DISTINCT student_ID FROM Student_Hold'), 'student_ID')), true);
    foreach ($students as $id => $st) {
        if (isset($held[$id]) || (isset($st['best'][$code]) && $st['best'][$code] > 0)) continue;
        $fall = $registeredIn($id, 'FA26');
        if (array_intersect($fall, SENIOR_CAPSTONE_COURSES) || in_array($code, $fall, true) || in_array($code, $registeredIn($id, 'SP27'), true)) continue;
        $needed = false;
        foreach ($st['majors'] as $m) $needed = $needed || isset($majorReq[$m][$code]);
        foreach ($st['minors'] as $m) $needed = $needed || isset($minorReq[$m][$code]);
        foreach ($genEd as $options) if (isset($options[$code]) && !array_filter(array_keys($options), static fn ($c) => $met($st, $c, $options[$c]))) $needed = true;
        if (!$needed) continue;
        $projected = $earned($st) + array_sum(array_map(static fn ($c) => $courses[$c]['credits'], $fall));
        if (!standingAllows($projected, $code)) continue;
        $ok = true;
        foreach ($prereqs[$code] ?? [] as [$pre, $min]) $ok = $ok && ($met($st, $pre, $min) || in_array($pre, $fall, true));
        if ($ok) $n++;
    }
    return $n;
};
// Spring 2027 Senior Capstone: offered when the department has it in its course list; it runs only if at
// least 5 students qualify through checkAdd(), otherwise the 5-student rule cancels it.
$capstoneOffer = static function (string $tid, array $exclude) use ($adjustOfferings, $addSection): void {
    $adjustOfferings($tid, $exclude);
    foreach (SENIOR_CAPSTONE_COURSES as $cap) if (!one('SELECT 1 AS ok FROM Course_Section WHERE course_ID = ? AND semester_ID = ?', [$cap, $tid])) $addSection($cap, $tid);
};
$fall = $registerTerm('FA26', '2026-08-24 12:00:00', true, [], $adjustOfferings, $addSection);
// Students who finish their degree in Fall 2026 (Capstone with every requirement registered) do not return in Spring 2027.
$finishing = [];
foreach (rows("SELECT DISTINCT e.student_ID FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN WHERE cs.semester_ID = 'FA26' AND cs.course_ID IN ('" . implode("','", SENIOR_CAPSTONE_COURSES) . "')") as $r) $finishing[(int) $r['student_ID']] = 'graduating Fall 2026';
$springAsOf = one('SELECT NOW() AS n')['n'];
$spring = $registerTerm('SP27', $springAsOf, false, $finishing, $capstoneOffer, $addSection, $springPending);
// Kept students: re-add each set-aside registration through checkAdd() at the same reference times the rebuild
// used, when the section still exists for the same course; restore its attendance and grade. Others are reported.
$keptReport = ['readded' => 0, 'not_readded' => []];
foreach ($keptCurrent as $k) {
    run('SET timestamp = UNIX_TIMESTAMP(?)', [$k['semester_ID'] === 'FA26' ? '2026-08-24 12:00:00' : $springAsOf]);
    $same = one('SELECT 1 AS ok FROM Course_Section WHERE CRN = ? AND course_ID = ?', [$k['CRN'], $k['course_ID']]);
    try { if (!$same) throw new RuleError('the section no longer runs'); checkAdd((int) $k['student_ID'], (int) $k['CRN'], false); }
    catch (RuleError $e) { $keptReport['not_readded'][] = "{$k['student_ID']} {$k['course_ID']} CRN {$k['CRN']}: " . $e->getMessage(); continue; }
    run('INSERT INTO Enrollment (student_ID, CRN, grade) VALUES (?, ?, ?)', [$k['student_ID'], $k['CRN'], $k['grade']]);
    foreach ($keptHistory as $h) if ($h['student_ID'] == $k['student_ID'] && $h['CRN'] == $k['CRN'])
        run('INSERT INTO Student_History (student_ID, CRN, semester_ID, grade) VALUES (?, ?, ?, ?)', [$h['student_ID'], $h['CRN'], $h['semester_ID'], $h['grade']]);
    foreach ($keptAttendance as $a) if ($a['student_ID'] == $k['student_ID'] && $a['CRN'] == $k['CRN'])
        run('INSERT IGNORE INTO Attendance (student_ID, CRN, attendance_Date, attendance_Status) VALUES (?, ?, ?, ?)', [$a['student_ID'], $a['CRN'], $a['attendance_Date'], $a['attendance_Status']]);
    $keptReport['readded']++;
}
run('SET timestamp = DEFAULT');
// Kept students' standing follows their own transcript, as for everyone else.
foreach (array_keys($keepStudents) as $id) {
    $credits = studentEarnedCredits($id);
    run('UPDATE Student SET student_Year = ? WHERE student_ID = ?', [undergraduateClassYear($credits), $id]);
    run('UPDATE Full_Time_Undergraduate SET credits_Earned = ? WHERE student_ID = ?', [$credits, $id]);
    run('UPDATE Part_Time_Undergraduate SET credits_Earned = ? WHERE student_ID = ?', [$credits, $id]);
}
// Fall 2026 teaching counts follow the final Fall 2026 sections.
run("UPDATE Full_Time_Faculty f SET no_Of_Classes = (SELECT COUNT(*) FROM Course_Section cs WHERE cs.faculty_ID = f.faculty_ID AND cs.semester_ID = 'FA26')");
run("UPDATE Part_Time_Faculty f SET no_Of_Classes = (SELECT COUNT(*) FROM Course_Section cs WHERE cs.faculty_ID = f.faculty_ID AND cs.semester_ID = 'FA26')");

// ---------- Fall 2026 attendance (same window as the existing data: term start to Oct 2, Labor Day off) ----------
$cutoff = '2026-10-02';
foreach ($fall as $id => $crns) foreach ($crns as $crn) {
    $days = array_column(rows('SELECT DISTINCT d.day_ID FROM ' . MEETINGS . ' m JOIN Time_Slot_Day d ON d.time_Slot_ID = m.time_Slot_ID WHERE m.CRN = ?', [$crn]), 'day_ID');
    $present = 0.82 + 0.04 * $students[$id]['ability'] / 4;
    for ($d = new DateTimeImmutable('2026-08-26'); $d->format('Y-m-d') <= $cutoff; $d = $d->modify('+1 day')) {
        $letter = [1 => 'M', 2 => 'T', 3 => 'W', 4 => 'R', 5 => 'F'][(int) $d->format('N')] ?? null;
        if ($letter === null || !in_array($letter, $days, true) || $d->format('Y-m-d') === '2026-09-07') continue;
        run('INSERT INTO Attendance (student_ID, CRN, attendance_Date, attendance_Status) VALUES (?, ?, ?, ?)', [$id, $crn, $d->format('Y-m-d'), rnd() < $present ? 'Present' : 'Absent']);
    }
}

// ---------- derived student fields ----------
foreach ($students as $id => $st) {
    $credits = $earned($st);
    $fails = count(array_filter($st['attempts'], static fn ($a) => $a['grade'] === 'F'));
    run('UPDATE Student SET student_Year = ? WHERE student_ID = ?', [undergraduateClassYear($credits), $id]);
    $table = $st['ft'] ? 'Full_Time_Undergraduate' : 'Part_Time_Undergraduate';
    run("UPDATE $table SET credits_Earned = ?, status = ? WHERE student_ID = ?", [$credits, $fails >= 2 ? 'Academic Probation' : 'Good Standing', $id]);
}
// Faculty no_Of_Classes stays the Fall 2026 count; Fall 2026 sections were not changed.
if (in_array('--dry-run', $argv, true)) {
    $dry = one("SELECT (SELECT COUNT(*) FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN WHERE cs.course_ID IN ('" . implode("','", SENIOR_CAPSTONE_COURSES) . "')) AS capstone,
      (SELECT COUNT(*) FROM Student WHERE student_Type = 'Undergraduate' AND student_Year = 'Senior') AS seniors");
    $db->rollBack();
    echo json_encode(['dry_run' => true] + $dry), "\n";
    exit(0);
}
$db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    fwrite(STDERR, 'Rolled back: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$summary = one("SELECT (SELECT COUNT(*) FROM Student_History) AS history, (SELECT COUNT(*) FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN WHERE cs.semester_ID = 'FA26') AS fall,
  (SELECT COUNT(*) FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN WHERE cs.semester_ID = 'SP27') AS spring,
  (SELECT COUNT(*) FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN WHERE cs.course_ID IN ('" . implode("','", SENIOR_CAPSTONE_COURSES) . "')) AS capstone");
echo json_encode(['rebuilt' => count($students), 'terms' => count($terms)] + $summary + ['offering_changes' => array_map('count', $offeringLog)]
    + ($keepStudents ? ['kept_students' => array_keys($keepStudents), 'kept_registrations' => $keptReport] : [])), "\n";
if (in_array('--log', $argv, true)) echo json_encode($offeringLog, JSON_PRETTY_PRINT), "\n";
