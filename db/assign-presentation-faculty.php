<?php
// Targeted correction for faculty 200001 (Pavel Clarke, CS, specialty Databases), a primary test and
// presentation account that the academic records builder leaves without Fall 2026 / Spring 2027 sections.
//
//   php db/assign-presentation-faculty.php --apply                        (disposable fixture from this checkout)
//   php db/assign-presentation-faculty.php --apply --approved-database    (any database; needs the user's approval)
//
// Moves only the instructor of existing sections: Fall 2026 CS335 Database Systems (the only Database
// course offered in either term) and Spring 2027 CS350 Web Development. Enrollments, grades, attendance,
// rooms and meeting times are untouched. Each move uses the Admin Reassign Faculty checks (department
// membership, teaching load, meeting conflicts including linked labs), skips sections whose instructor would
// be left with no section that term, and is idempotent: a term where 200001 already teaches the course is skipped.
// Afterwards the stored Fall 2026 class counts (no_Of_Classes) are recalculated exactly as the builder does.
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/api/db.php';
require $root . '/api/actions.php';

const PRESENTATION_FACULTY = 200001;
const PRESENTATION_COURSES = [['FA26', 'CS335'], ['SP27', 'CS350']];

if (!in_array('--apply', $argv, true)) { fwrite(STDERR, "Add --apply to assign the sections.\n"); exit(2); }
$socket = config()['socket'];
$owner = is_file(dirname($socket) . '/statdept-owner.json') ? json_decode((string) file_get_contents(dirname($socket) . '/statdept-owner.json'), true) : null;
if (!in_array('--approved-database', $argv, true) && (!str_contains($socket, '/campus-student-review-db.') || ($owner['worktree'] ?? null) !== $root)) {
    fwrite(STDERR, "Refusing: not a disposable fixture started from this checkout. Use --approved-database only with the user's approval.\n");
    exit(2);
}

$fac = one("SELECT f.faculty_ID, f.faculty_Type, CONCAT(u.first_Name, ' ', u.last_Name) AS name
  FROM Faculty f JOIN User u ON u.user_ID = f.faculty_ID WHERE f.faculty_ID = ?", [PRESENTATION_FACULTY]);
if (!$fac) { fwrite(STDERR, 'Faculty ' . PRESENTATION_FACULTY . " does not exist; nothing changed.\n"); exit(1); }

transaction(function () use ($fac) {
    foreach (PRESENTATION_COURSES as [$semester, $course]) {
        if (one('SELECT CRN FROM Course_Section WHERE faculty_ID = ? AND semester_ID = ? AND course_ID = ?', [$fac['faculty_ID'], $semester, $course])) {
            echo "$semester $course: already taught by {$fac['name']}; unchanged.\n";
            continue;
        }
        $sections = rows('SELECT cs.CRN, cs.time_Slot_ID, cs.faculty_ID AS current_ID, c.dept_ID,
            (SELECT COUNT(*) FROM Course_Section o WHERE o.faculty_ID = cs.faculty_ID AND o.semester_ID = cs.semester_ID) AS current_Load
          FROM Course_Section cs JOIN Course c ON c.course_ID = cs.course_ID
          WHERE cs.semester_ID = ? AND cs.course_ID = ? ORDER BY current_Load DESC, cs.CRN FOR UPDATE', [$semester, $course]);
        $done = false;
        foreach ($sections as $sec) {
            $why = [];
            if ($sec['current_ID'] !== null && (int) $sec['current_Load'] < 2) $why[] = 'its instructor would have no other section';
            if (!one('SELECT 1 AS ok FROM Faculty_Department WHERE faculty_ID = ? AND dept_ID = ?', [$fac['faculty_ID'], $sec['dept_ID']])) $why[] = "not a {$sec['dept_ID']} member";
            $load = rows('SELECT CRN FROM Course_Section WHERE faculty_ID = ? AND semester_ID = ? AND CRN <> ?', [$fac['faculty_ID'], $semester, $sec['CRN']]);
            if (count($load) >= TEACH_LOAD[$fac['faculty_Type']]) $why[] = 'teaching load limit reached';
            $clash = one('SELECT m.CRN, m.course_ID FROM ' . MEETINGS . ' m WHERE m.faculty_ID = ? AND m.semester_ID = ? AND m.CRN <> ? AND '
                . overlapsAny('m.time_Slot_ID', 1), [$fac['faculty_ID'], $semester, $sec['CRN'], $sec['time_Slot_ID']]);
            if ($clash) $why[] = "meets at the same time as {$clash['course_ID']} (CRN {$clash['CRN']})";
            if ($why) { echo "$semester $course CRN {$sec['CRN']}: skipped (" . implode('; ', $why) . ").\n"; continue; }
            run('UPDATE Course_Section SET faculty_ID = ? WHERE CRN = ?', [$fac['faculty_ID'], $sec['CRN']]);
            echo "$semester $course CRN {$sec['CRN']}: now taught by {$fac['name']} (was {$sec['current_ID']}).\n";
            $done = true;
            break;
        }
        if (!$done) echo "$semester $course: no section could be assigned; unchanged.\n";
    }
    // Keep the stored Fall 2026 class counts in step with the sections, as the builder does.
    run("UPDATE Full_Time_Faculty f SET no_Of_Classes = (SELECT COUNT(*) FROM Course_Section cs WHERE cs.faculty_ID = f.faculty_ID AND cs.semester_ID = 'FA26')");
    run("UPDATE Part_Time_Faculty f SET no_Of_Classes = (SELECT COUNT(*) FROM Course_Section cs WHERE cs.faculty_ID = f.faculty_ID AND cs.semester_ID = 'FA26')");
});
