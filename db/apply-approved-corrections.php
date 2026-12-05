<?php
// Approved corrections for the hosted academic-data migration. Repeatable: finished items are reported and skipped.
//
//   php db/apply-approved-corrections.php --database=NAME --admin=ID --corrections   [--apply]   before the rebuild
//   php db/apply-approved-corrections.php --database=NAME --admin=ID --registrations [--apply]   after the rebuild
//
// The database comes from the server config file (or CAMPUS_CONFIG), and --database must name it: the script
// refuses to run against any other database. --admin names the Read-Write admin who approved the changes; every
// change is recorded in Audit_Log under that admin, which is also how a repeated run recognises finished items. Without --apply everything runs inside a transaction that is
// rolled back (a dry run that prints exactly what would change). With --apply it is committed only if every
// step succeeds; any error rolls back the whole run.
//
// --corrections (the team's approved data decisions):
//   * remove section CRN 10625, only while nothing refers to it;
//   * remove graduate course CS600, only while nothing refers to it;
//   * set student 100001's declaration date for the primary major to 2024-08-15.
// --registrations (students added on the hosted site whose own registrations could not be re-added after the
// rebuild): try the approved replacement sections in order; if one fails, try other open, degree-applicable
// 1000-level sections in the same term. checkAdd() must accept every registration. A different course must also
// count toward an outstanding requirement in the student's Degree Audit (the Register page's requirement
// matching); another section of the student's own original course needs only checkAdd().
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/api/db.php';
require $root . '/api/actions.php';
require $root . '/api/registration-requirements.php';

const REMOVE_SECTION = 10625;
const REMOVE_COURSE = 'CS600';
const MAJOR_DATE = [100001, '2024-08-15'];
// [student, registration that could not be re-added, approved replacement CRNs in order of preference]
const REGISTRATION_EXCEPTIONS = [
    [107902, 'PSY115', [10931]],   // HIST110
    [108480, 'CS110', [10551]],    // CS110, another section
    [108480, 'ENG115', [10555]],   // MATH110
    [120176, 'CS110', [10551]],    // CS110, another section
];

$arg = static function (string $name) use ($argv): ?string {
    foreach ($argv as $a) if (str_starts_with($a, "--$name=")) return substr($a, strlen($name) + 3);
    return in_array("--$name", $argv, true) ? '' : null;
};
$target = (string) $arg('database');
$adminId = (int) $arg('admin');
$step = $arg('corrections') !== null ? 'corrections' : ($arg('registrations') !== null ? 'registrations' : null);
$apply = $arg('apply') !== null;
$current = one('SELECT DATABASE() AS d')['d'] ?? '';
if ($target === '' || $target !== $current || $step === null) {
    fwrite(STDERR, "Refusing: name the target with --database (connected to '$current') and choose --corrections or --registrations.\n");
    exit(2);
}
if (($admin = one('SELECT security_Level FROM Admin WHERE admin_ID = ?', [$adminId])) === null || $admin['security_Level'] !== 'Read-Write') {
    fwrite(STDERR, "Refusing: --admin must name a Read-Write admin in $current.\n");
    exit(2);
}
echo ($apply ? 'APPLY' : 'DRY RUN (rolled back)') . " — $step on database $current\n";

// Rows in other tables that refer to $table.$column = $value, through every foreign key in this database.
$references = static function (string $table, string $column, string|int $value, array $ignore = []) use ($current): array {
    $found = [];
    foreach (rows('SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = ?', [$current, $table, $column]) as $fk) {
        if (in_array($fk['t'], $ignore, true)) continue;
        $n = (int) one("SELECT COUNT(*) AS n FROM `{$fk['t']}` WHERE `{$fk['c']}` = ?", [$value])['n'];
        if ($n) $found[] = "{$fk['t']}.{$fk['c']} ($n)";
    }
    return $found;
};
$unresolved = 0;

$db = db();
$db->beginTransaction();
try {
    if ($step === 'corrections') {
        $section = one('SELECT CRN, course_ID, semester_ID FROM Course_Section WHERE CRN = ?', [REMOVE_SECTION]);
        if (!$section) echo 'Section ' . REMOVE_SECTION . ": already removed.\n";
        else {
            $refs = $references('Course_Section', 'CRN', REMOVE_SECTION, ['Course_Section_Lab']);
            if ($refs) throw new RuntimeException('Section ' . REMOVE_SECTION . ' is still referenced: ' . implode(', ', $refs) . '. Nothing was changed.');
            run('DELETE FROM Course_Section_Lab WHERE CRN = ?', [REMOVE_SECTION]);
            run('DELETE FROM Course_Section WHERE CRN = ?', [REMOVE_SECTION]);
            logUpdate($adminId, 'Delete', 'Course_Section', "CRN " . REMOVE_SECTION . " {$section['course_ID']} {$section['semester_ID']}", null);
            echo 'Section ' . REMOVE_SECTION . " ({$section['course_ID']}, {$section['semester_ID']}): removed (no students, grades, attendance or teaching history).\n";
        }

        $course = one('SELECT course_ID, course_Type FROM Course WHERE course_ID = ?', [REMOVE_COURSE]);
        if (!$course) echo 'Course ' . REMOVE_COURSE . ": already removed.\n";
        else {
            if ($course['course_Type'] !== 'Graduate') throw new RuntimeException(REMOVE_COURSE . ' is not a graduate course. Nothing was changed.');
            $refs = $references('Course', 'course_ID', REMOVE_COURSE);
            if ($refs) throw new RuntimeException(REMOVE_COURSE . ' is still referenced: ' . implode(', ', $refs) . '. Nothing was changed.');
            run('DELETE FROM Course WHERE course_ID = ?', [REMOVE_COURSE]);
            logUpdate($adminId, 'Delete', 'Course', REMOVE_COURSE, null);
            echo 'Course ' . REMOVE_COURSE . ": removed (no sections, records or requirements use it).\n";
        }

        [$student, $date] = MAJOR_DATE;
        $major = one('SELECT m.major_ID, m.date_Of_Choice FROM Student s JOIN Student_Major m ON m.student_ID = s.student_ID AND m.major_ID = s.major_ID WHERE s.student_ID = ?', [$student]);
        if (!$major) throw new RuntimeException("Student $student has no declaration row for the primary major. Nothing was changed.");
        if ($major['date_Of_Choice'] === $date) echo "Student $student {$major['major_ID']} declaration date: already $date.\n";
        else {
            run('UPDATE Student_Major SET date_Of_Choice = ? WHERE student_ID = ? AND major_ID = ?', [$date, $student, $major['major_ID']]);
            logUpdate($adminId, 'Update', 'Major declaration date', "{$major['major_ID']} {$major['date_Of_Choice']}", "{$major['major_ID']} $date", $student);
            echo "Student $student {$major['major_ID']} declaration date: {$major['date_Of_Choice']} -> $date.\n";
        }
        // Stored Fall 2026 class counts follow the sections, as the academic records builder keeps them.
        run("UPDATE Full_Time_Faculty f SET no_Of_Classes = (SELECT COUNT(*) FROM Course_Section cs WHERE cs.faculty_ID = f.faculty_ID AND cs.semester_ID = 'FA26')");
        run("UPDATE Part_Time_Faculty f SET no_Of_Classes = (SELECT COUNT(*) FROM Course_Section cs WHERE cs.faculty_ID = f.faculty_ID AND cs.semester_ID = 'FA26')");
    } else {
        // The Degree Audit requirement a course would count toward now, exactly as the Register page labels it.
        $applies = static function (int $id, array $course, string $term): ?string {
            $audit = loadDegreeAudit($id);
            if (!$audit) return null;
            $primary = array_values(array_filter($audit['programs'], static fn ($p) => $p['kind'] === 'Major' && !empty($p['is_primary'])))[0] ?? null;
            $policy = $primary ? loadDegreeCreditPolicy($primary['id']) : null;
            $planning = ['semester' => $term, 'catalog' => [$course], 'credit_policy' => $policy,
                'supplemental' => $policy ? loadAuditSupplementalPolicy($policy['id'], $id, $audit['profile']['as_of']) : [],
                'electives' => $policy ? loadAuditElectivePolicy($policy['id']) : []];
            return registrationRequirementMatchDetails($audit, $term, $planning)[$course['code']][0]['label'] ?? null;
        };
        $sectionInfo = static fn (int $crn) => one('SELECT cs.CRN, cs.semester_ID, c.course_ID AS code, c.course_Name AS title, c.course_Credits AS credits
            FROM Course_Section cs JOIN Course c ON c.course_ID = cs.course_ID WHERE cs.CRN = ?', [$crn]);
        // checkAdd() at the reference time the rebuild used for that term (Fall 2026 during its add period).
        $tryAdd = static function (int $id, int $crn, string $term): ?string {
            run($term === 'FA26' ? "SET timestamp = UNIX_TIMESTAMP('2026-08-24 12:00:00')" : 'SET timestamp = DEFAULT');
            try { checkAdd($id, $crn, true); } catch (RuleError $e) { return $e->getMessage(); } finally { run('SET timestamp = DEFAULT'); }
            run('INSERT INTO Enrollment (student_ID, CRN, grade) VALUES (?, ?, NULL)', [$id, $crn]);
            return null;
        };
        // Pass 1: the approved sections for every exception. Pass 2: an alternative for each one still open, so an
        // alternative never takes a section approved for another exception. Finished exceptions are recognised by
        // their Audit_Log entry ("Registration exception", old value "<course> not re-added (<term>)").
        $open = [];
        foreach (REGISTRATION_EXCEPTIONS as $i => [$id, $original, $candidates]) {
            if (!one("SELECT 1 AS ok FROM Student WHERE student_ID = ? AND student_Type = 'Undergraduate'", [$id])) throw new RuntimeException("Student $id is not an undergraduate in this database. Nothing was changed.");
            $first = $sectionInfo($candidates[0]);
            if (!$first) throw new RuntimeException("Approved section {$candidates[0]} does not exist. Nothing was changed.");
            $term = $first['semester_ID'];
            $key = "$original not re-added ($term)";
            $label = "$id (instead of $original, $term)";
            $logged = one("SELECT new_Value FROM Audit_Log WHERE user_ID = ? AND field_Name = 'Registration exception' AND old_Value = ?", [$id, $key]);
            if ($logged) { echo "$label: already handled — {$logged['new_Value']}.\n"; continue; }
            $placed = false;
            foreach ($candidates as $crn) {
                $s = $sectionInfo($crn);
                if (!$s || $s['semester_ID'] !== $term) { echo "$label: CRN $crn is not a $term section; skipped.\n"; continue; }
                // Another section of the student's own course restores their choice; a different course must count
                // toward an outstanding requirement.
                $match = $s['code'] === $original ? 'same course as the original registration'
                    : $applies($id, ['code' => $s['code'], 'title' => $s['title'], 'credits' => (int) $s['credits']], $term);
                if (!$match) { echo "$label: approved {$s['code']} CRN $crn does not count toward an outstanding requirement.\n"; continue; }
                $why = $tryAdd($id, $crn, $term);
                if ($why !== null) { echo "$label: approved {$s['code']} CRN $crn refused by registration rules: $why\n"; continue; }
                logUpdate($adminId, 'Create', 'Registration exception', $key, "{$s['code']} CRN $crn (approved)", $id);
                echo "$label: registered in approved {$s['code']} CRN $crn — $match.\n";
                $placed = true;
                break;
            }
            if (!$placed) $open[] = [$id, $term, $key, $label];
        }
        foreach ($open as [$id, $term, $key, $label]) {
            // Another open, degree-applicable freshman (1000-level) section in the same term; requirements before free electives.
            $options = [];
            foreach (rows("SELECT cs.CRN, c.course_ID AS code, c.course_Name AS title, c.course_Credits AS credits
                FROM Course_Section cs JOIN Course c ON c.course_ID = cs.course_ID
                WHERE cs.semester_ID = ? AND c.course_Type = 'Undergraduate' AND c.course_ID REGEXP '^[A-Z]+1[0-9]{2}$' AND cs.available_Seats > 0
                  AND cs.CRN NOT IN (SELECT CRN FROM Enrollment WHERE student_ID = ?)
                ORDER BY cs.available_Seats DESC, cs.CRN", [$term, $id]) as $s) {
                $match = $applies($id, ['code' => $s['code'], 'title' => $s['title'], 'credits' => (int) $s['credits']], $term);
                if ($match) $options[] = $s + ['match' => $match, 'rank' => str_contains($match, 'Free Electives') ? 1 : 0];
            }
            usort($options, static fn ($a, $b) => $a['rank'] <=> $b['rank']);
            $placed = false;
            foreach ($options as $s) {
                if ($tryAdd($id, (int) $s['CRN'], $term) !== null) continue;
                logUpdate($adminId, 'Create', 'Registration exception', $key, "{$s['code']} CRN {$s['CRN']} (alternative)", $id);
                echo "$label: registered in alternative {$s['code']} CRN {$s['CRN']} — {$s['match']}.\n";
                $placed = true;
                break;
            }
            if (!$placed) { $unresolved++; echo "$label: UNRESOLVED — no open, degree-applicable 1000-level section passes the registration rules.\n"; }
        }
    }
    if ($apply) { $db->commit(); echo "Committed.\n"; }
    else { $db->rollBack(); echo "Dry run complete: nothing was saved. Re-run with --apply to commit.\n"; }
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    fwrite(STDERR, 'Rolled back: ' . $e->getMessage() . "\n");
    exit(1);
}
if ($unresolved) echo "$unresolved registration(s) unresolved; they are left unregistered.\n";
