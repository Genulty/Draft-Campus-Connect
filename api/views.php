<?php
// Read-only dashboard pages for each role. Every page returns
// ['title', 'subtitle', 'blocks'], where a block is a row of stat cards, a set of
// filters, a form or a table. The browser draws them (public/login.js).
declare(strict_types=1);

require_once __DIR__ . '/registration-requirements.php';
require_once __DIR__ . '/registration-prerequisites.php';
require_once __DIR__ . '/registration-course-groups.php';
require_once __DIR__ . '/registration-restrictions.php';

// A table block: column names come from the query's column aliases.
function table(string $title, string $sql, array $params = [], ?string $note = null): array
{
    $stmt = run($sql, $params);
    $columns = [];
    for ($i = 0; $i < $stmt->columnCount(); $i++) $columns[] = $stmt->getColumnMeta($i)['name'];
    return ['type' => 'table', 'title' => $title, 'note' => $note, 'columns' => $columns, 'rows' => $stmt->fetchAll(PDO::FETCH_NUM)];
}

function stats(array $items): array
{
    return ['type' => 'stats', 'items' => array_map(fn ($i) => ['label' => $i[0], 'value' => $i[1] ?? '—'], $items)];
}

// The current semester is the latest one that has started; the next is the first one that hasn't.
function currentSemester(): array
{
    return one('SELECT semester_ID AS id, semester_Name AS name FROM Semester WHERE start_Date <= CURDATE() ORDER BY start_Date DESC LIMIT 1') ?? [];
}
function nextSemester(): array
{
    return one('SELECT semester_ID AS id, semester_Name AS name FROM Semester WHERE start_Date > CURDATE() ORDER BY start_Date LIMIT 1') ?? [];
}

// Display the existing course-number convention without changing registration rules.
// Graduate classification comes from course_Type; unfamiliar undergraduate codes stay unclassified.
const COURSE_LEVEL = "CASE
  WHEN c.course_Type = 'Graduate' THEN 'Graduate'
  WHEN c.course_Type = 'Undergraduate' AND c.course_ID REGEXP '^[A-Za-z]+[1-4][0-9]{2,3}$'
    THEN CASE LEFT(REGEXP_SUBSTR(c.course_ID, '[0-9]+'), 1)
      WHEN '1' THEN 'Freshman' WHEN '2' THEN 'Sophomore'
      WHEN '3' THEN 'Junior' WHEN '4' THEN 'Senior' END
  ELSE 'Unclassified' END";

// Columns shared by course-section lists, including the credits used by the major browser.
const SCHEDULE_DETAILS = "c.course_Name AS Title, cs.section_No AS Section,
  c.course_Credits AS Credits, " . COURSE_LEVEL . " AS Level,
  (SELECT GROUP_CONCAT(d.day_ID ORDER BY FIELD(d.day_ID,'M','T','W','R','F') SEPARATOR '')
     FROM Time_Slot_Day d WHERE d.time_Slot_ID = cs.time_Slot_ID) AS Days";
const SECTION_COLUMNS = "cs.CRN, cs.course_ID AS Course, " . SCHEDULE_DETAILS;
const SCHEDULE_COLUMNS = "cs.CRN, " . SCHEDULE_DETAILS;
const TIME_ROOM = "CONCAT(TIME_FORMAT(p.start_Time, '%l:%i %p'), ' – ', TIME_FORMAT(p.end_Time, '%l:%i %p')) AS Time,
  CONCAT(b.building_Name, ' ', r.room_No) AS Room";
const SECTION_JOINS = 'JOIN Course c ON c.course_ID = cs.course_ID
  JOIN Time_Slot_Period tp ON tp.time_Slot_ID = cs.time_Slot_ID
  JOIN Period p ON p.period_ID = tp.period_ID
  JOIN Room r ON r.room_ID = cs.room_ID
  JOIN Building b ON b.building_ID = r.building_ID
  LEFT JOIN User fu ON fu.user_ID = cs.faculty_ID';
const INSTRUCTOR = "CONCAT(fu.first_Name, ' ', fu.last_Name) AS Instructor";
const SEATS = 'cs.available_Seats AS `Open seats`';
const ORDER_BY_TIME = "ORDER BY FIELD(LEFT(Days, 1),'M','T','W','R','F'), p.start_Time";

// A section's separate lab meeting (Course_Section_Lab), alongside its lecture columns above.
// Blank/— for sections without one (every section except the four-credit Biology ones) --
// LAB_JOINS is all LEFT JOINs, so CONCAT()/the subquery naturally come back NULL, not an error.
const LAB_COLUMNS = "(SELECT GROUP_CONCAT(ld.day_ID ORDER BY FIELD(ld.day_ID,'M','T','W','R','F') SEPARATOR '')
     FROM Time_Slot_Day ld WHERE ld.time_Slot_ID = csl.time_Slot_ID) AS `Lab days`,
  CONCAT(TIME_FORMAT(lp.start_Time, '%l:%i %p'), ' – ', TIME_FORMAT(lp.end_Time, '%l:%i %p')) AS `Lab time`,
  CONCAT(lb.building_Name, ' ', lr.room_No) AS `Lab room`";
const LAB_JOINS = 'LEFT JOIN Course_Section_Lab csl ON csl.CRN = cs.CRN
  LEFT JOIN Time_Slot_Period ltp ON ltp.time_Slot_ID = csl.time_Slot_ID
  LEFT JOIN Period lp ON lp.period_ID = ltp.period_ID
  LEFT JOIN Room lr ON lr.room_ID = csl.lab_ID
  LEFT JOIN Building lb ON lb.building_ID = lr.building_ID';
const GPA_POINTS = "CASE h.grade WHEN 'A' THEN 4 WHEN 'A-' THEN 3.7 WHEN 'B+' THEN 3.3 WHEN 'B' THEN 3 WHEN 'B-' THEN 2.7
  WHEN 'C+' THEN 2.3 WHEN 'C' THEN 2 WHEN 'C-' THEN 1.7 WHEN 'D+' THEN 1.3 WHEN 'D' THEN 1 ELSE 0 END";

// One student's sections in one semester. Includes each section's lab meeting
// (Course_Section_Lab), when it has one, alongside its lecture.
function studentSchedule(string $title, int $studentId, string $semesterId, ?string $note = null, bool $showCourseId = true): array
{
    $columns = $showCourseId ? SECTION_COLUMNS : SCHEDULE_COLUMNS;
    return table($title, 'SELECT ' . $columns . ', ' . INSTRUCTOR . ', ' . TIME_ROOM . ', ' . LAB_COLUMNS . ' FROM Enrollment e
      JOIN Course_Section cs ON cs.CRN = e.CRN ' . SECTION_JOINS . ' ' . LAB_JOINS . '
      WHERE e.student_ID = ? AND cs.semester_ID = ? ' . ORDER_BY_TIME, [$studentId, $semesterId], $note);
}

// The current semester and next registration window for the welcome page (no sign-in needed).
function welcomeInfo(): array
{
    $cur = currentSemester();
    $next = nextSemester();
    $window = $next ? one("SELECT DATE_FORMAT(add_Start, '%b %e') AS opens, DATE_FORMAT(add_End, '%b %e, %Y') AS closes,
        CURDATE() BETWEEN add_Start AND add_End AS is_open FROM Semester WHERE semester_ID = ?", [$next['id']]) : null;
    return ['current' => $cur['name'] ?? null, 'next' => $next['name'] ?? null, 'registration' => $window];
}

function departments(): array
{
    return rows('SELECT dept_ID, dept_Name FROM Department ORDER BY dept_Name');
}

// Semester (and optional department) filters, validated against the database.
function semesterFilter(array $q, bool $withDept = true): array
{
    $sems = rows('SELECT semester_ID, semester_Name FROM Semester ORDER BY start_Date');
    $depts = departments();
    $semester = in_array($q['semester'] ?? null, array_column($sems, 'semester_ID'), true) ? $q['semester'] : currentSemester()['id'];
    $deptId = in_array($q['dept'] ?? null, array_column($depts, 'dept_ID'), true) ? $q['dept'] : '';
    $filters = [['name' => 'semester', 'label' => 'Semester', 'value' => $semester,
        'options' => array_map(fn ($s) => [$s['semester_ID'], $s['semester_Name']], $sems)]];
    if ($withDept) {
        $filters[] = ['name' => 'dept', 'label' => 'Department', 'value' => $deptId,
            'options' => array_merge([['', 'All departments']], array_map(fn ($d) => [$d['dept_ID'], $d['dept_Name']], $depts))];
    }
    return [$semester, $deptId, ['type' => 'filters', 'filters' => $filters]];
}

function shortDate(string $date): string
{
    return date('M j, Y', strtotime($date));
}

// ---------------- Student ----------------

// One read of the selected registrations and their recorded lecture/lab meetings.
// The outer joins keep registered sections visible even when schedule details are missing.
function overviewSections(int $studentId, string $semesterId): array
{
    $records = rows("WITH registered AS (
        SELECT cs.CRN, cs.course_ID AS code, c.course_Name AS title, cs.section_No AS section,
          c.course_Credits AS credits, " . COURSE_LEVEL . " AS level,
          " . INSTRUCTOR . ", cs.time_Slot_ID, cs.room_ID
        FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN
        JOIN Course c ON c.course_ID = cs.course_ID
        LEFT JOIN User fu ON fu.user_ID = cs.faculty_ID
        WHERE e.student_ID = ? AND cs.semester_ID = ?
      ), meeting_slots AS (
        SELECT CRN, time_Slot_ID, room_ID, 'Lecture' AS kind FROM registered
        UNION ALL
        SELECT lab.CRN, lab.time_Slot_ID, lab.lab_ID, 'Lab'
        FROM registered JOIN Course_Section_Lab lab USING (CRN)
      )
      SELECT DISTINCT reg.CRN, reg.code, reg.title, reg.section, reg.credits, reg.level, reg.Instructor AS instructor,
        ms.kind, d.week_Day AS day, p.start_Time AS starts_at, p.end_Time AS ends_at,
        CONCAT(TIME_FORMAT(p.start_Time, '%l:%i %p'), ' – ', TIME_FORMAT(p.end_Time, '%l:%i %p')) AS time_label,
        CONCAT(b.building_Name, ' ', r.room_No) AS room
      FROM registered reg JOIN meeting_slots ms USING (CRN)
      LEFT JOIN Time_Slot_Day tsd ON tsd.time_Slot_ID = ms.time_Slot_ID
      LEFT JOIN Day d ON d.day_ID = tsd.day_ID
      LEFT JOIN Time_Slot_Period tsp ON tsp.time_Slot_ID = ms.time_Slot_ID
      LEFT JOIN Period p ON p.period_ID = tsp.period_ID
      LEFT JOIN Room r ON r.room_ID = ms.room_ID
      LEFT JOIN Building b ON b.building_ID = r.building_ID
      ORDER BY reg.code, reg.CRN, ms.kind, p.start_Time, p.end_Time,
        FIELD(d.week_Day, 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'), d.week_Day",
        [$studentId, $semesterId]);

    $sections = [];
    foreach ($records as $record) {
        $crn = $record['CRN'];
        $sections[$crn] ??= [
            'crn' => $crn, 'code' => $record['code'], 'title' => $record['title'], 'section' => $record['section'],
            'credits' => $record['credits'], 'level' => $record['level'], 'instructor' => $record['instructor'],
            'meetings' => [],
        ];
        $sections[$crn]['meetings'][] = [
            'kind' => $record['kind'], 'day' => $record['day'], 'starts_at' => $record['starts_at'],
            'time' => $record['time_label'], 'room' => $record['room'],
        ];
    }
    return array_values($sections);
}

function viewOverview(array $u, array $q): array
{
    $studentId = (int) $u['id'];
    $audit = loadDegreeAudit($studentId, false);
    $page = ['title' => "Welcome, {$u['name']}", 'subtitle' => '', 'blocks' => []];
    if ($audit === null) {
        $page['blocks'][] = ['type' => 'message', 'ok' => false, 'heading' => 'Academic profile unavailable',
            'message' => 'No student academic profile is recorded for this account.'];
        return $page;
    }

    $profile = $audit['profile'];
    $page['subtitle'] = implode(' · ', array_filter([$profile['type'], $profile['year'], $profile['enrollment_status']]));
    $gpa = one('SELECT ROUND(SUM(' . GPA_POINTS . ' * c.course_Credits) / SUM(c.course_Credits), 2) AS gpa
      FROM Student_History h JOIN Course_Section cs ON cs.CRN = h.CRN JOIN Course c ON c.course_ID = cs.course_ID
      WHERE h.student_ID = ?', [$studentId])['gpa'];

    $semesters = rows('SELECT semester_ID AS id, semester_Name AS name, start_Date <= CURDATE() AS started
      FROM Semester ORDER BY start_Date, semester_ID');
    $semester = $semesters[0] ?? null;
    foreach ($semesters as $term) {
        if ($term['id'] === ($q['semester'] ?? null)) {
            $semester = $term;
            break;
        }
        if ($term['started']) $semester = $term;
    }

    $sections = $semester ? overviewSections($studentId, $semester['id']) : [];
    $courseCredits = array_column($sections, 'credits', 'code');
    $holdTypes = array_column(rows("SELECT h.hold_Type AS type, sh.hold_Date AS placed
      FROM Hold h LEFT JOIN Student_Hold sh ON sh.hold_ID = h.hold_ID AND sh.student_ID = ?
      ORDER BY h.hold_Type", [$studentId]), 'placed', 'type');
    $holdRecords = array_filter($holdTypes, static fn ($date) => $date !== null);
    $holdDetails = [];
    foreach (array_unique(['Academic', 'Disciplinary', ...array_keys($holdRecords)]) as $type) {
        $holdDetails[] = ['type' => $type, 'status' => match (true) {
            !array_key_exists($type, $holdTypes) => 'Hold type unavailable',
            $holdTypes[$type] === null => 'No record on file',
            default => 'Filed ' . shortDate($holdTypes[$type]),
        }];
    }

    $page['blocks'][] = [
        'type' => 'student-overview',
        'semester' => $semester['name'] ?? null,
        'filter' => $semester ? ['type' => 'filters', 'filters' => [
            ['name' => 'semester', 'label' => 'Semester', 'value' => $semester['id'],
                'options' => array_map(static fn ($term) => [$term['id'], $term['name']], $semesters)],
        ]] : null,
        'programs' => array_map(static fn ($program) => array_intersect_key($program, array_flip(['kind', 'name', 'is_primary', 'declared'])),
            $audit['programs']),
        'gpa' => $gpa === null ? null : number_format((float) $gpa, 2, '.', ''),
        'provisional_credits' => $audit['credits']['earned_provisional'],
        'stored_credits' => $profile['stored_credits'] === null ? null : (int) $profile['stored_credits'],
        'enrolled_credits' => array_sum($courseCredits),
        'hold_count' => count($holdRecords),
        'holds' => $holdDetails,
        'sections' => $sections,
    ];
    return $page;
}

function viewSchedule(array $u, array $q): array
{
    $cur = currentSemester();
    $next = nextSemester();
    $blocks = [studentSchedule("{$cur['name']} (current semester)", $u['id'], $cur['id'], showCourseId: false)];
    if ($next) $blocks[] = studentSchedule("{$next['name']} (next semester)", $u['id'], $next['id'], 'Add or drop sections on the Register page.', showCourseId: false);
    return ['title' => 'My schedule', 'blocks' => $blocks];
}

function viewTranscript(array $u, array $q): array
{
    return ['title' => 'Unofficial transcript', 'blocks' => transcriptBlocks((int) $u['id'])];
}

// One student's transcript: cumulative GPA, earned credits and every recorded attempt in semester order, then the
// current and upcoming registrations that have no final grade yet ("In Progress"). Those registrations never count
// toward GPA, earned credits or courses completed. Shared by the Student portal and the Admin student lookup.
function transcriptBlocks(int $studentId, string $suffix = ''): array
{
    $gpa = one("SELECT ROUND(SUM(" . GPA_POINTS . " * c.course_Credits) / SUM(c.course_Credits), 2) AS gpa,
        COUNT(*) AS courses
      FROM Student_History h JOIN Course_Section cs ON cs.CRN = h.CRN JOIN Course c ON c.course_ID = cs.course_ID
      WHERE h.student_ID = ?", [$studentId]);
    return [
        stats([['Cumulative GPA', $gpa['gpa']], ['Credits earned', studentEarnedCredits($studentId)], ['Courses completed', $gpa['courses']]]),
        table("Completed courses$suffix", 'SELECT sem.semester_Name AS Semester, cs.course_ID AS Course, c.course_Name AS Title,
            c.course_Credits AS Credits, h.grade AS Grade
          FROM Student_History h JOIN Course_Section cs ON cs.CRN = h.CRN JOIN Course c ON c.course_ID = cs.course_ID
          JOIN Semester sem ON sem.semester_ID = h.semester_ID
          WHERE h.student_ID = ? ORDER BY sem.start_Date, cs.course_ID', [$studentId]),
        // A registration leaves this list as soon as its final grade is on the transcript, so no attempt appears twice.
        table("Courses in progress$suffix", "SELECT sem.semester_Name AS Semester, cs.course_ID AS Course, c.course_Name AS Title,
            c.course_Credits AS Credits, 'In Progress' AS Grade
          FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN JOIN Course c ON c.course_ID = cs.course_ID
          JOIN Semester sem ON sem.semester_ID = cs.semester_ID
          WHERE e.student_ID = ? AND e.grade IS NULL AND sem.end_Date >= CURDATE()
            AND NOT EXISTS (SELECT 1 FROM Student_History h WHERE h.student_ID = e.student_ID AND h.CRN = e.CRN)
          ORDER BY sem.start_Date, cs.course_ID", [$studentId],
            'Registered for the current or upcoming semester. Not counted in GPA, earned credits or courses completed until a final grade is posted.'),
    ];
}

function viewHoldsAdvisors(array $u, array $q): array
{
    return ['title' => 'Holds & advisors', 'blocks' => [
        table('Active holds', "SELECT h.hold_Type AS Hold, DATE_FORMAT(sh.hold_Date, '%b %e, %Y') AS `Placed on`
          FROM Student_Hold sh JOIN Hold h ON h.hold_ID = sh.hold_ID WHERE sh.student_ID = ?", [$u['id']],
            'A student with an active hold cannot register.'),
        table('My advisors', "SELECT CONCAT(u.first_Name, ' ', u.last_Name) AS Advisor, f.`rank` AS `Rank`,
            (SELECT GROUP_CONCAT(d.dept_Name SEPARATOR ', ') FROM Faculty_Department fd JOIN Department d ON d.dept_ID = fd.dept_ID WHERE fd.faculty_ID = f.faculty_ID) AS Department,
            l.user_Email AS Email, CONCAT(ro.building_ID, '-', ro.room_No) AS Office
          FROM Advisor a JOIN Faculty f ON f.faculty_ID = a.faculty_ID JOIN User u ON u.user_ID = f.faculty_ID
          JOIN Login l ON l.user_ID = f.faculty_ID LEFT JOIN Room ro ON ro.room_ID = f.office_ID
          WHERE a.student_ID = ?", [$u['id']]),
    ]];
}

// Use earlier registered or transcript terms as evidence of progression. A class standing
// or a requirement's position in the catalog does not establish a term-by-term plan.
function registrationPlanning(int $studentId, array $semester): ?array
{
    $terms = (int) one('SELECT COUNT(*) AS n FROM (
        SELECT h.semester_ID FROM Student_History h WHERE h.student_ID = ?
        UNION
        SELECT cs.semester_ID FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN WHERE e.student_ID = ?
      ) attended JOIN Semester earlier USING (semester_ID) WHERE earlier.start_Date < ?',
        [$studentId, $studentId, $semester['start_Date']])['n'];
    if ($terms > 1) return null;

    // Recommend open requirements only. A same-term registration can cover a category
    // for planning purposes, but only transcript grades satisfy completion.
    try {
        $mappings = rows("SELECT o.course_ID, r.requirement_Name
          FROM Gen_Ed_Requirement r JOIN Gen_Ed_Requirement_Course o USING (requirement_ID)
          WHERE NOT EXISTS (
            SELECT 1 FROM Gen_Ed_Requirement_Course pick
            JOIN Student_History h ON h.course_ID = pick.course_ID
            JOIN Course_Section cs ON cs.CRN = h.CRN AND cs.course_ID = h.course_ID AND cs.semester_ID = h.semester_ID
            JOIN Semester taken ON taken.semester_ID = h.semester_ID
            WHERE pick.requirement_ID = r.requirement_ID AND h.student_ID = ? AND taken.start_Date <= ?
              AND FIELD(pick.min_Grade_Req, " . GRADE_ORDER . ") > 0 AND h.grade <> 'F'
              AND FIELD(h.grade, " . GRADE_ORDER . ") >= FIELD(pick.min_Grade_Req, " . GRADE_ORDER . ")
          ) AND NOT EXISTS (
            SELECT 1 FROM Gen_Ed_Requirement_Course pick
            JOIN Course_Section cs ON cs.course_ID = pick.course_ID
            JOIN Enrollment e ON e.CRN = cs.CRN
            WHERE pick.requirement_ID = r.requirement_ID AND e.student_ID = ?
              AND cs.semester_ID = ? AND e.grade IS NULL
          )
          ORDER BY CASE r.requirement_ID WHEN 'WRITING' THEN 0 WHEN 'MATH' THEN 1 ELSE 2 END,
            r.requirement_Name, o.course_ID",
            [$studentId, $semester['start_Date'], $studentId, $semester['semester_ID']]);
    } catch (PDOException $error) {
        // Installations without the Gen Ed migration can still browse and register.
        if ($error->getCode() !== '42S02') throw $error;
        return null;
    }

    $suggestions = [];
    foreach ($mappings as $mapping) {
        $suggestions[$mapping['course_ID']] ??= ['order' => count($suggestions), 'name' => $mapping['requirement_Name']];
    }
    return ['suggestions' => $suggestions, 'prior_terms' => $terms];
}

// Registration (S-R22, S-R23): a semester is accessible while either window is open.
function viewRegister(array $u, array $q): array
{
    $open = rows('SELECT semester_ID, semester_Name, start_Date, add_Start, add_End, drop_Start, drop_End,
        CURDATE() BETWEEN add_Start AND add_End AS add_open,
        CURDATE() BETWEEN drop_Start AND drop_End AS drop_open FROM Semester
      WHERE (CURDATE() BETWEEN add_Start AND add_End)
         OR (CURDATE() BETWEEN drop_Start AND drop_End) ORDER BY start_Date');
    if (!$open) return ['title' => 'Register', 'subtitle' => 'No semester is open for adding or dropping right now.', 'blocks' => []];
    $sem = end($open);
    foreach ($open as $o) if ($o['semester_ID'] === ($q['semester'] ?? null)) $sem = $o;
    $addOpen = (bool) $sem['add_open'];
    $dropOpen = (bool) $sem['drop_open'];
    $status = !$addOpen ? 'Registration closed — drops still permitted.'
        : ($dropOpen ? 'Adding and dropping are permitted.' : 'Adding permitted — drop period closed.');
    $depts = departments();
    $departmentNames = array_column($depts, 'dept_Name', 'dept_ID');
    $me = one('SELECT COALESCE(ug.undergraduate_Student_Type, g.graduate_Student_Type) AS load_type,
        s.student_Type FROM Student s LEFT JOIN Undergraduate_Student ug ON ug.student_ID = s.student_ID
        LEFT JOIN Graduate_Student g ON g.student_ID = s.student_ID WHERE s.student_ID = ?', [$u['id']]);
    $requestedDept = $q['dept'] ?? '';
    $deptId = is_string($requestedDept) && isset($departmentNames[$requestedDept]) ? $requestedDept : '';
    $load = $me['load_type'];
    $credits = one('SELECT COALESCE(SUM(c.course_Credits), 0) AS n FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN
      JOIN Course c ON c.course_ID = cs.course_ID WHERE e.student_ID = ? AND cs.semester_ID = ?', [$u['id'], $sem['semester_ID']]);
    $holds = one("SELECT GROUP_CONCAT(h.hold_Type SEPARATOR ', ') AS list FROM Student_Hold sh JOIN Hold h ON h.hold_ID = sh.hold_ID
      WHERE sh.student_ID = ?", [$u['id']]);

    $mine = studentSchedule("My {$sem['semester_Name']} registration", $u['id'], $sem['semester_ID']);
    $mine['layout'] = 'registration';
    $mine['action'] = ['label' => 'Drop', 'endpoint' => 'drop-section', 'column' => 'CRN',
        'style' => 'danger', 'disabled' => !$dropOpen, 'confirm' => 'Drop this section from your registration?'];
    if (!$dropOpen) $mine['note'] = 'The drop period is closed. Existing registrations cannot be dropped.';
    $offered = table('Sections you can add', 'SELECT ' . SECTION_COLUMNS . ', ' . INSTRUCTOR . ', ' . TIME_ROOM . ', ' . LAB_COLUMNS . ', ' . SEATS . ",
        COALESCE((SELECT GROUP_CONCAT(CONCAT(cp.prerequisite_Course_ID, ' · ', pc.course_Name,
            ' (', cp.min_Grade_Req, ' or better)') ORDER BY cp.prerequisite_Course_ID SEPARATOR '\n')
          FROM Course_Prerequisite cp JOIN Course pc ON pc.course_ID = cp.prerequisite_Course_ID
          WHERE cp.course_ID = c.course_ID), '—') AS Prerequisites
      FROM Course_Section cs " . SECTION_JOINS . ' ' . LAB_JOINS . '
      WHERE cs.semester_ID = ? AND c.course_Type = ?' . ($deptId === '' ? '' : ' AND c.dept_ID = ?') . '
        AND cs.CRN NOT IN (SELECT CRN FROM Enrollment WHERE student_ID = ?)
      ORDER BY cs.course_ID, cs.section_No',
        [$sem['semester_ID'], $me['student_Type'], ...($deptId === '' ? [] : [$deptId]), $u['id']],
        'Open a course to compare its sections. Each Add rechecks eligibility. Provisional matches require academic approval.');

    $audit = loadDegreeAudit((int) $u['id']);
    $catalog = [];
    foreach ($offered['rows'] as $row) {
        $values = array_combine($offered['columns'],$row);
        $catalog[$values['Course']] = ['code'=>$values['Course'],'title'=>$values['Title'],'credits'=>(int)($values['Credits']??0)];
    }
    $matchDetails = [];
    if ($audit) {
        $primary = array_values(array_filter($audit['programs'],static fn($p)=>$p['kind']==='Major'&&!empty($p['is_primary'])))[0]??null;
        $policy = $primary ? loadDegreeCreditPolicy($primary['id']) : null;
        $planning = ['semester'=>$sem['semester_ID'],'catalog'=>array_values($catalog),'credit_policy'=>$policy,
            'supplemental'=>$policy ? loadAuditSupplementalPolicy($policy['id'],(int)$u['id'],$audit['profile']['as_of']) : [],
            'electives'=>$policy ? loadAuditElectivePolicy($policy['id']) : []];
        $matchDetails = registrationRequirementMatchDetails($audit,$sem['semester_ID'],$planning);
    }
    $requirementMatches = array_map(static fn($list)=>$list[0]['label'],$matchDetails);
    $prerequisiteEvidence = registrationPrerequisiteEvidence((int)$u['id'],array_keys($catalog));
    $unmetOnly = ($q['unmet'] ?? '') === '1';
    $courseAt = array_search('Course', $offered['columns'], true);
    $prerequisiteAt = array_search('Prerequisites', $offered['columns'], true);
    $matchAt = $prerequisiteAt === false ? count($offered['columns']) : $prerequisiteAt + 1;
    array_splice($offered['columns'], $matchAt, 0, ['Requirement match']);
    foreach ($offered['rows'] as &$row) {
        array_splice($row, $matchAt, 0, [$requirementMatches[$row[$courseAt]] ?? null]);
    }
    unset($row);
    if ($unmetOnly) {
        $offered['rows'] = array_values(array_filter($offered['rows'],
            static fn ($row) => isset($requirementMatches[$row[$courseAt]])));
    }

    // The filter affects candidates only. Validation always sees the full semester schedule.
    $crnAt = array_search('CRN', $offered['columns'], true);
    $canAdd = [];
    $cannot = [];
    $restrictionDetails = [];
    $allRestrictions = [];
    $restrictionContext = null;
    $earnedCredits = $me['student_Type'] === 'Undergraduate' && $offered['rows'] ? studentEarnedCredits((int) $u['id']) : null;
    foreach ($offered['rows'] as $row) {
        $reason = whyCannotAdd($u['id'], (int) $row[$crnAt], $earnedCredits);
        if ($reason === null) $canAdd[] = $row;
        else {
            $cannot[] = [...$row, $reason];
            $restrictionContext ??= registrationRestrictionContext((int) $u['id'], $sem['semester_ID'], $earnedCredits);
            $allRestrictions[(string) $row[$crnAt]] = registrationRestrictionDetails($restrictionContext, (int) $row[$crnAt], $reason);
            if (str_starts_with($reason, 'Missing prerequisite ')) {
                $restrictionDetails[(string) $row[$crnAt]] = missingRegistrationPrerequisites((int) $u['id'], $row[$courseAt]);
            }
        }
    }
    $blockedColumns = [...$offered['columns'], 'Reason'];
    $offered['layout'] = 'registration';
    $planning = $addOpen && $me['student_Type'] === 'Undergraduate' ? registrationPlanning($u['id'], $sem) : null;
    if ($planning !== null && $canAdd) {
        $courseAt = array_search('Course', $offered['columns'], true);
        $suggestions = array_intersect_key($planning['suggestions'], $requirementMatches);
        $rank = static fn ($row) => $suggestions[$row[$courseAt]]['order'] ?? PHP_INT_MAX;
        usort($canAdd, static fn ($a, $b) => $rank($a) <=> $rank($b));
        if ($rank($canAdd[0]) !== PHP_INT_MAX) {
            $term = $planning['prior_terms'] ? 'Second-term' : 'First-term';
            $offered['note'] .= " $term suggestions appear first, based on General Education mappings (provisional).";
            $offered['columns'][] = 'Planning suggestion';
            foreach ($canAdd as &$row) $row[] = $suggestions[$row[$courseAt]]['name'] ?? null;
            unset($row);
        }
        $offered['note'] .= ' Check with your advisor for a term-by-term major plan.';
    }
    $available = array_merge($offered, ['rows' => $canAdd, 'action' => ['label' => 'Add', 'endpoint' => 'add-section', 'column' => 'CRN', 'disabled' => !$addOpen]]);
    if (!$canAdd && $deptId !== '') {
        $available['empty'] = [
            'text' => "No eligible sections in {$departmentNames[$deptId]}",
            'button' => 'Show all departments',
            'params' => ['semester' => $sem['semester_ID'], 'dept' => '', ...($unmetOnly ? ['unmet' => '1'] : [])],
        ];
    }
    if (!$canAdd && $unmetOnly && $deptId === '') {
        $available['emptyText'] = 'No addable sections match an unmet requirement for this term.';
    }
    $blocked = ['type' => 'table', 'title' => "Sections you can't add",
        'note' => $addOpen ? 'Each section lists the rule that currently blocks it.'
            : 'The add period is closed. These sections cannot be added.',
        'layout' => 'registration', 'columns' => $blockedColumns, 'rows' => $cannot,
        'prerequisitesNeeded' => $restrictionDetails, 'restrictions' => $allRestrictions];
    if ($unmetOnly && !$cannot) $blocked['emptyText'] = 'No blocked sections match an unmet requirement for this term.';


    $available['prerequisitesByCourse'] = $blocked['prerequisitesByCourse'] = $prerequisiteEvidence;
    $available['requirementMatchesByCourse'] = $blocked['requirementMatchesByCourse'] = $matchDetails;
    [$available['courseGroups'],$blocked['courseGroups']] = registrationCourseGroups($available,$blocked);
    if (!$blocked['courseGroups'] && $cannot) $blocked['emptyText'] = 'Restricted sections are shown inside the available course groups above.';

    $registered = (int) $credits['n'];
    $loadStats = [['Registered credits', "$registered of " . (MAX_CREDITS[$load] ?? '—')]];
    if ($me['student_Type'] === 'Undergraduate' && $load === 'Full-time') {
        $goal = 12;
        $remaining = $goal - $registered;
        $loadStats[] = ["Credit Goal: $goal", $remaining <= 0 ? 'Goal reached'
            : $remaining . ($remaining === 1 ? ' credit to go' : ' credits to go')];
    }
    $loadStats[] = ['Recorded enrollment status', $load];

    return ['title' => "Register for {$sem['semester_Name']}", 'subtitle' => $status, 'blocks' => [
        ['type' => 'filters', 'filters' => [
            ['name' => 'semester', 'label' => 'Semester', 'value' => $sem['semester_ID'],
                'options' => array_map(fn ($x) => [$x['semester_ID'], $x['semester_Name']], $open)],
            ['name' => 'dept', 'label' => 'Department', 'value' => $deptId,
                'options' => [['', 'All Departments'], ...array_map(fn ($d) => [$d['dept_ID'], $d['dept_Name']], $depts)]],
            ['name' => 'unmet', 'label' => 'Requirement matches', 'value' => $unmetOnly ? '1' : '',
                'options' => [['', 'All courses'], ['1', 'Courses for my degree']]],
        ]],
        stats([...$loadStats, ['Active holds', $holds['list'] ?: 'None'],
            ['Add period', shortDate($sem['add_Start']) . ' – ' . shortDate($sem['add_End'])],
            ['Drop period', shortDate($sem['drop_Start']) . ' – ' . shortDate($sem['drop_End'])]]),
        $mine,
        $available,
        $blocked,
    ]];
}

// Semester grades (S-R7): one semester at a time, with that semester's GPA.
function viewGrades(array $u, array $q): array
{
    $sems = rows('SELECT DISTINCT sem.semester_ID, sem.semester_Name, sem.start_Date FROM Semester sem
      WHERE sem.semester_ID IN (SELECT h.semester_ID FROM Student_History h WHERE h.student_ID = ?)
         OR sem.semester_ID IN (SELECT cs.semester_ID FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN WHERE e.student_ID = ?)
      ORDER BY sem.start_Date', [$u['id'], $u['id']]);
    if (!$sems) return ['title' => 'Semester grades', 'subtitle' => 'You have no courses yet.', 'blocks' => []];
    $graded = array_column(rows('SELECT DISTINCT semester_ID FROM Student_History WHERE student_ID = ?', [$u['id']]), 'semester_ID');
    $default = end($sems)['semester_ID'];
    foreach ($sems as $x) if (in_array($x['semester_ID'], $graded, true)) $default = $x['semester_ID'];
    $sem = in_array($q['semester'] ?? null, array_column($sems, 'semester_ID'), true) ? $q['semester'] : $default;
    $name = array_values(array_filter($sems, fn ($x) => $x['semester_ID'] === $sem))[0]['semester_Name'];
    $sum = one("SELECT ROUND(SUM(" . GPA_POINTS . " * c.course_Credits) / SUM(c.course_Credits), 2) AS gpa,
        SUM(IF(h.grade <> 'F', c.course_Credits, 0)) AS earned, COUNT(*) AS n
      FROM Student_History h JOIN Course c ON c.course_ID = h.course_ID WHERE h.student_ID = ? AND h.semester_ID = ?", [$u['id'], $sem]);
    return ['title' => 'Semester grades', 'blocks' => [
        ['type' => 'filters', 'filters' => [['name' => 'semester', 'label' => 'Semester', 'value' => $sem,
            'options' => array_map(fn ($x) => [$x['semester_ID'], $x['semester_Name']], $sems)]]],
        stats([["$name GPA", $sum['n'] ? $sum['gpa'] : 'No grades yet'], ['Credits earned', $sum['earned'] ?? 0], ['Courses graded', $sum['n']]]),
        table("$name grades", "SELECT c.course_ID AS Course, c.course_Name AS Title, c.course_Credits AS Credits, h.grade AS Grade
          FROM Student_History h JOIN Course c ON c.course_ID = h.course_ID
          WHERE h.student_ID = ? AND h.semester_ID = ?
          UNION ALL
          SELECT c.course_ID, c.course_Name, c.course_Credits, 'In progress'
          FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN JOIN Course c ON c.course_ID = cs.course_ID
          WHERE e.student_ID = ? AND cs.semester_ID = ?
            AND e.CRN NOT IN (SELECT CRN FROM Student_History WHERE student_ID = ?)
          ORDER BY Course", [$u['id'], $sem, $u['id'], $sem, $u['id']]),
    ]];
}

// Degree audit (S-R9): use only the signed-in student's records and stored program requirements.
require_once __DIR__ . '/degree-audit.php';
function viewDegreeAudit(array $u, array $q): array
{
    $selection = $q['preview_major'] ?? '';
    if (!is_string($selection)) fail('Choose an undeclared major offered at your academic level.');
    $audit = loadDegreeAudit((int) $u['id'], previewMajorId: $selection === '' ? null : $selection);
    $options = $audit === null ? [] : ($audit['preview']['options'] ?? degreeAuditMajorOptions($audit['profile']['type'], $audit['programs']));
    unset($audit['preview']['options']);
    return ['title' => 'Degree Audit',
        'blocks' => $audit === null
            ? [['type' => 'message', 'ok' => false, 'heading' => 'Academic profile unavailable', 'message' => 'No student academic profile is recorded for this account.']]
            : [['type' => 'degree-audit', 'audit' => $audit, 'major_options' => $options]]];
}

// A student's majors and minors, with the forms to declare, change and drop them (S-R24 to S-R30).
function viewMyPrograms(array $u, array $q): array
{
    $mine = rows("SELECT m.major_ID AS `Major ID`, m.major_Name AS Major, d.dept_Name AS Department,
        DATE_FORMAT(sm.date_Of_Choice, '%b %e, %Y') AS `Declared on`, IF(s.major_ID = m.major_ID, 'Primary', 'Second') AS `Role`
      FROM Student_Major sm JOIN Major m ON m.major_ID = sm.major_ID JOIN Department d ON d.dept_ID = m.dept_ID
      JOIN Student s ON s.student_ID = sm.student_ID WHERE sm.student_ID = ? ORDER BY s.major_ID = m.major_ID DESC", [$u['id']]);
    $myMinors = rows("SELECT n.minor_ID AS `Minor ID`, n.minor_Name AS Minor, d.dept_Name AS Department,
        DATE_FORMAT(sm.date_Of_Choice, '%b %e, %Y') AS `Declared on`
      FROM Student_Minor sm JOIN Minor n ON n.minor_ID = sm.minor_ID JOIN Department d ON d.dept_ID = n.dept_ID WHERE sm.student_ID = ?", [$u['id']]);
    $majorIds = array_column($mine, 'Major ID');
    $minorIds = array_column($myMinors, 'Minor ID');
    $mark = fn (string $id, string $name, array $have) => [$id, $name . (in_array($id, $have, true) ? ' (yours)' : '')];
    $majors = array_map(fn ($m) => $mark($m['major_ID'], $m['major_Name'], $majorIds), rows('SELECT major_ID, major_Name FROM Major ORDER BY major_Name'));
    $minors = array_map(fn ($n) => $mark($n['minor_ID'], $n['minor_Name'], $minorIds), rows('SELECT minor_ID, minor_Name FROM Minor ORDER BY minor_Name'));
    $firstOther = fn (array $options, array $have) => (array_values(array_filter($options, fn ($o) => !in_array($o[0], $have, true)))[0] ?? $options[0])[0];
    $asTable = fn (string $title, array $list, string $empty) => ['type' => 'table', 'title' => $title, 'note' => $list ? null : $empty,
        'columns' => $list ? array_keys($list[0]) : [], 'rows' => array_map('array_values', $list)];
    // Changes are requests: an administrator approves them (api/program-requests.php). One request at a time.
    $pendingRequest = one("SELECT 1 AS ok FROM Program_Change_Request WHERE student_ID = ? AND status = 'Pending'", [$u['id']]);
    $form = fn (string $title, string $endpoint, string $submit, array $fields) =>
        ['type' => 'form', 'title' => "Request: $title", 'endpoint' => $endpoint, 'submit' => 'Send request', 'fields' => $fields, 'disabled' => (bool) $pendingRequest,
            'note' => $pendingRequest ? 'You have a request waiting for approval. Cancel it below to send a different one.' : null];
    $requests = table('My requests', "SELECT r.request_ID AS Request, r.request_Type AS `Request type`,
        COALESCE(fm.major_Name, fn.minor_Name, '—') AS `From`, COALESCE(tm.major_Name, tn.minor_Name, '—') AS `To`, r.status AS Status,
        DATE_FORMAT(r.requested_At, '%b %e, %Y') AS Submitted
      FROM Program_Change_Request r
      LEFT JOIN Major fm ON fm.major_ID = r.from_ID LEFT JOIN Minor fn ON fn.minor_ID = r.from_ID
      LEFT JOIN Major tm ON tm.major_ID = r.to_ID LEFT JOIN Minor tn ON tn.minor_ID = r.to_ID
      WHERE r.student_ID = ? ORDER BY r.requested_At DESC, r.request_ID DESC LIMIT 10", [$u['id']],
        'An administrator approves or rejects each request. Your majors and minors above change only after approval.');
    if ($pendingRequest) $requests['action'] = ['label' => 'Cancel', 'endpoint' => 'cancel-program-request', 'column' => 'Request', 'field' => 'request_ID',
        'confirm' => 'Cancel this request?'];
    $myMajorOptions = array_map(fn ($m) => [$m['Major ID'], $m['Major']], $mine);
    $myMinorOptions = $myMinors ? array_map(fn ($n) => [$n['Minor ID'], $n['Minor']], $myMinors) : [['', 'You have no minor']];

    return ['title' => 'My majors & minors', 'subtitle' => 'You can have up to 2 majors and 1 minor, and your advisors follow your programs. To add, change or drop one, send a request: an administrator approves it.', 'blocks' => [
        $asTable('My majors', $mine, ''),
        $asTable('My minor', $myMinors, 'You have not declared a minor.'),
        $requests,
        $form('Add a major', 'add-major', 'Add major', [
            ['name' => 'major_ID', 'label' => 'Major', 'value' => $firstOther($majors, $majorIds), 'options' => $majors]]),
        $form('Change a major', 'change-major', 'Change major', [
            ['name' => 'from_ID', 'label' => 'Current major', 'value' => $myMajorOptions[0][0], 'options' => $myMajorOptions],
            ['name' => 'major_ID', 'label' => 'New major', 'value' => $firstOther($majors, $majorIds), 'options' => $majors]]),
        $form('Drop a major', 'drop-major', 'Drop major', [
            ['name' => 'major_ID', 'label' => 'Major', 'value' => $majorIds[0] ?? '', 'options' => $majors]]),
        $form('Add a minor', 'add-minor', 'Add minor', [
            ['name' => 'minor_ID', 'label' => 'Minor', 'value' => $firstOther($minors, $minorIds), 'options' => $minors]]),
        $form('Change a minor', 'change-minor', 'Change minor', [
            ['name' => 'from_ID', 'label' => 'Current minor', 'value' => $myMinorOptions[0][0], 'options' => $myMinorOptions],
            ['name' => 'minor_ID', 'label' => 'New minor', 'value' => $firstOther($minors, $minorIds), 'options' => $minors]]),
        $form('Drop a minor', 'drop-minor', 'Drop minor', [
            ['name' => 'minor_ID', 'label' => 'Minor', 'value' => $minorIds[0] ?? $minors[0][0], 'options' => $minors]]),
        table('My advisors', "SELECT CONCAT(u.first_Name, ' ', u.last_Name) AS Advisor,
            (SELECT GROUP_CONCAT(d.dept_Name SEPARATOR ', ') FROM Faculty_Department fd JOIN Department d ON d.dept_ID = fd.dept_ID WHERE fd.faculty_ID = a.faculty_ID) AS Department,
            DATE_FORMAT(a.date_Of_Appointment, '%b %e, %Y') AS Since
          FROM Advisor a JOIN User u ON u.user_ID = a.faculty_ID WHERE a.student_ID = ?", [$u['id']]),
    ]];
}

// ---------------- Faculty ----------------

// Lab records share their parent section's CRN and faculty assignment; they are not new sections.
function facultyTeachingSchedule(int $facultyId, string $semesterId, string $semesterName): array
{
    return table("$semesterName teaching schedule", 'SELECT cs.meeting_Type AS Meeting, ' . SECTION_COLUMNS . ', ' . INSTRUCTOR . ', ' . TIME_ROOM . ', ' . SEATS . '
      FROM (
        SELECT CRN, course_ID, section_No, faculty_ID, time_Slot_ID, room_ID, semester_ID, available_Seats,
          \'Lecture\' AS meeting_Type FROM Course_Section
        UNION ALL
        SELECT parent.CRN, parent.course_ID, parent.section_No, parent.faculty_ID, lab.time_Slot_ID,
          lab.lab_ID AS room_ID, parent.semester_ID, parent.available_Seats, \'Lab\' AS meeting_Type
        FROM Course_Section parent JOIN Course_Section_Lab lab ON lab.CRN = parent.CRN
      ) cs ' . SECTION_JOINS . '
      WHERE cs.faculty_ID = ? AND cs.semester_ID = ? ' . ORDER_BY_TIME . ', cs.CRN, cs.meeting_Type',
        [$facultyId, $semesterId],
        'Lecture and Lab are existing meetings of the same course section and share its CRN and recorded instructor. Open seats apply to the parent section.');
}

// Keep class year consistent in existing student lists without exposing extra record fields.
function studentListStanding(array $table): array
{
    $idColumn = array_search('Student ID', $table['columns'], true);
    $yearColumn = array_search('Year', $table['columns'], true);
    foreach ($table['rows'] as &$row) {
        $student = one('SELECT student_Type FROM Student WHERE student_ID = ?', [(int) $row[$idColumn]]);
        if ($student['student_Type'] === 'Undergraduate') {
            $row[$yearColumn] = undergraduateClassYear(studentEarnedCredits((int) $row[$idColumn]));
        }
    }
    unset($row);
    return $table;
}

function viewTeaching(array $u, array $q): array
{
    $f = one("SELECT f.`rank`, f.faculty_Type, f.specialty,
        (SELECT GROUP_CONCAT(CONCAT(d.dept_Name, ' (', fd.percent_Time, '%)') SEPARATOR ', ') FROM Faculty_Department fd
          JOIN Department d ON d.dept_ID = fd.dept_ID WHERE fd.faculty_ID = f.faculty_ID) AS depts,
        CONCAT(ro.building_ID, '-', ro.room_No) AS office
      FROM Faculty f LEFT JOIN Room ro ON ro.room_ID = f.office_ID WHERE f.faculty_ID = ?", [$u['id']]);
    $cur = currentSemester();
    $semesters = rows('SELECT semester_ID, semester_Name FROM Semester ORDER BY start_Date');
    $selected = ['semester_ID' => $cur['id'], 'semester_Name' => $cur['name']];
    foreach ($semesters as $semester) {
        if ($semester['semester_ID'] === ($q['semester'] ?? null)) $selected = $semester;
    }
    $advisees = one('SELECT COUNT(*) AS n FROM Advisor WHERE faculty_ID = ?', [$u['id']]);
    $mine = rows('SELECT cs.CRN, cs.course_ID FROM Course_Section cs WHERE cs.faculty_ID = ? AND cs.semester_ID = ? ORDER BY cs.CRN',
        [$u['id'], $selected['semester_ID']]);
    $blocks = [
        ['type' => 'filters', 'filters' => [['name' => 'semester', 'label' => 'Semester',
            'value' => $selected['semester_ID'],
            'options' => array_map(fn ($s) => [$s['semester_ID'], $s['semester_Name']], $semesters)]]],
        stats([['Rank', $f['rank']], ['Type', $f['faculty_Type']], ['Department(s)', $f['depts']], ['Office', $f['office']],
            ["{$selected['semester_Name']} sections", count($mine)], ['Advisees', $advisees['n']]]),
        facultyTeachingSchedule((int) $u['id'], $selected['semester_ID'], $selected['semester_Name']),
    ];
    foreach ($mine as $s) {
        $blocks[] = studentListStanding(table("Roster: {$s['course_ID']} (CRN {$s['CRN']})", "SELECT u.user_ID AS `Student ID`,
            CONCAT(u.first_Name, ' ', u.last_Name) AS Student, st.student_Year AS Year, l.user_Email AS Email,
            CONCAT(ROUND(100 * AVG(a.attendance_Status = 'Present')), '%') AS Attendance
          FROM Enrollment e JOIN User u ON u.user_ID = e.student_ID JOIN Student st ON st.student_ID = e.student_ID
          JOIN Login l ON l.user_ID = e.student_ID
          LEFT JOIN Attendance a ON a.CRN = e.CRN AND a.student_ID = e.student_ID
          WHERE e.CRN = ? GROUP BY u.user_ID, st.student_Year, l.user_Email ORDER BY u.last_Name", [$s['CRN']]));

        // Take attendance: open only while this section is meeting (campus time). record-attendance
        // enforces the same window, so a closed panel cannot be saved through the API either.
        $window = attendanceWindow((int) $s['CRN']);
        $attendance = table("Take attendance: {$s['course_ID']} (CRN {$s['CRN']})", "SELECT u.user_ID AS `Student ID`,
            CONCAT(u.first_Name, ' ', u.last_Name) AS Student,
            COALESCE(a.attendance_Status, '—') AS `Today's status`
          FROM Enrollment e JOIN User u ON u.user_ID = e.student_ID
          LEFT JOIN Attendance a ON a.CRN = e.CRN AND a.student_ID = e.student_ID AND a.attendance_Date = ?
          WHERE e.CRN = ? ORDER BY u.last_Name", [$window['date'], $s['CRN']], $window['message']);
        $attendance['action'] = ['label' => 'Save', 'endpoint' => 'record-attendance', 'column' => 'Student ID', 'field' => 'student_ID',
            'extra' => ['CRN' => $s['CRN']], 'disabled' => !$window['open'],
            'select' => ['name' => 'status', 'defaultColumn' => "Today's status",
                'options' => [['Present', 'Present'], ['Absent', 'Absent']]]];
        $blocks[] = $attendance;

        // Enter grades: only saves while the semester's grading window (Semester.grade_Start to
        // grade_End) is open; record-grade enforces it and leaves an existing grade untouched otherwise.
        $grading = table("Enter grades: {$s['course_ID']} (CRN {$s['CRN']})", "SELECT u.user_ID AS `Student ID`,
            CONCAT(u.first_Name, ' ', u.last_Name) AS Student, COALESCE(e.grade, '—') AS `Current grade`
          FROM Enrollment e JOIN User u ON u.user_ID = e.student_ID WHERE e.CRN = ? ORDER BY u.last_Name", [$s['CRN']],
            'Only saved while the grading window for this semester is open.');
        $grading['action'] = ['label' => 'Save', 'endpoint' => 'record-grade', 'column' => 'Student ID', 'field' => 'student_ID',
            'extra' => ['CRN' => $s['CRN']],
            'select' => ['name' => 'grade', 'defaultColumn' => 'Current grade',
                'options' => array_map(fn ($g) => [$g, $g], VALID_GRADES)]];
        $blocks[] = $grading;
    }
    return ['title' => "Welcome, {$u['name']}", 'subtitle' => $f['specialty'] ? "Specialty: {$f['specialty']}" : '', 'blocks' => $blocks];
}

function viewAdvisees(array $u, array $q): array
{
    return ['title' => 'My advisees', 'subtitle' => 'Full-time faculty advise at most 15 students.', 'blocks' => [
        studentListStanding(table('Advisees', "SELECT st.student_ID AS `Student ID`, CONCAT(u.first_Name, ' ', u.last_Name) AS Student,
            st.student_Type AS Level, st.student_Year AS Year,
            (SELECT GROUP_CONCAT(m.major_Name SEPARATOR ', ') FROM Student_Major sm JOIN Major m ON m.major_ID = sm.major_ID WHERE sm.student_ID = st.student_ID) AS Major,
            (SELECT GROUP_CONCAT(h.hold_Type SEPARATOR ', ') FROM Student_Hold sh JOIN Hold h ON h.hold_ID = sh.hold_ID WHERE sh.student_ID = st.student_ID) AS Holds,
            DATE_FORMAT(a.date_Of_Appointment, '%b %e, %Y') AS `Advising since`
          FROM Advisor a JOIN Student st ON st.student_ID = a.student_ID JOIN User u ON u.user_ID = st.student_ID
          WHERE a.faculty_ID = ? ORDER BY u.last_Name", [$u['id']])),
    ]];
}

// ---------------- Admin ----------------

// Admin security levels (A-R2): Read-Write admins can view and update records; Read-Only admins can only view them.
const READ_ONLY_NOTICE = 'Read-Only access: you can view this page, but only Read-Write admins can make changes.';
function adminLevelLabel(int $adminId): string
{
    return adminCanUpdate($adminId) ? 'Read-Write (view and update)' : 'Read-Only (view only)';
}

function viewAdminOverview(array $u, array $q): array
{
    $a = one('SELECT security_Level FROM Admin WHERE admin_ID = ?', [$u['id']]);
    $cur = currentSemester();
    $c = one('SELECT
        (SELECT COUNT(*) FROM Student) AS students, (SELECT COUNT(*) FROM Faculty) AS faculty,
        (SELECT COUNT(*) FROM Department) AS depts, (SELECT COUNT(*) FROM Course) AS courses,
        (SELECT COUNT(*) FROM Course_Section WHERE semester_ID = ?) AS sections,
        (SELECT COUNT(*) FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN WHERE cs.semester_ID = ?) AS enrollments,
        (SELECT COUNT(DISTINCT student_ID) FROM Student_Hold) AS holds,
        (SELECT COUNT(*) FROM Login WHERE lock_Var = 1) AS locked', [$cur['id'], $cur['id']]);
    $subtitle = $a['security_Level'] === 'Read-Write'
        ? 'Read-Write administrator: you can view and update records.'
        : 'Read-Only administrator: you can view records but not change them.';
    return ['title' => "Welcome, {$u['name']}", 'subtitle' => $subtitle, 'blocks' => [
        stats([['Security level', adminLevelLabel((int) $u['id'])], ['Students', $c['students']], ['Faculty', $c['faculty']], ['Departments', $c['depts']], ['Courses', $c['courses']],
            ["{$cur['name']} sections", $c['sections']], ["{$cur['name']} enrollments", $c['enrollments']],
            ['Students with holds', $c['holds']], ['Locked accounts', $c['locked']]]),
        table('Departments', "SELECT d.dept_ID AS ID, d.dept_Name AS Department, CONCAT(u.first_Name, ' ', u.last_Name) AS Chair,
            d.dept_Manager AS Manager, d.phone_No AS Phone, d.email AS Email,
            (SELECT COUNT(*) FROM Faculty_Department fd WHERE fd.dept_ID = d.dept_ID) AS Faculty,
            (SELECT COUNT(*) FROM Course c WHERE c.dept_ID = d.dept_ID) AS Courses
          FROM Department d LEFT JOIN User u ON u.user_ID = d.chair_ID ORDER BY d.dept_Name"),
    ]];
}

function viewHolds(array $u, array $q): array
{
    $canUpdate = adminCanUpdate((int) $u['id']);
    $holdTypes = rows('SELECT hold_Type FROM Hold ORDER BY hold_Type');
    $place = ['type' => 'form', 'title' => 'Place a hold', 'endpoint' => 'place-hold', 'disabled' => !$canUpdate, 'submit' => 'Place hold', 'keep' => true,
        'note' => $canUpdate ? null : READ_ONLY_NOTICE, 'fields' => [
        ['name' => 'student_ID', 'label' => 'Student ID', 'type' => 'number', 'required' => true, 'value' => ''],
        ['name' => 'hold_Type', 'label' => 'Hold type', 'value' => $holdTypes[0]['hold_Type'] ?? '',
            'options' => array_map(fn ($h) => [$h['hold_Type'], $h['hold_Type']], $holdTypes)],
    ]];
    $active = table('Active holds', "SELECT sh.student_ID AS `Student ID`, CONCAT(u.first_Name, ' ', u.last_Name) AS Student,
            h.hold_Type AS Hold, DATE_FORMAT(sh.hold_Date, '%b %e, %Y') AS `Placed on`
          FROM Student_Hold sh JOIN Hold h ON h.hold_ID = sh.hold_ID JOIN User u ON u.user_ID = sh.student_ID
          ORDER BY sh.hold_Date DESC");
    $active['action'] = ['label' => 'Remove', 'endpoint' => 'remove-hold', 'column' => 'Student ID', 'field' => 'student_ID', 'style' => 'danger',
        'disabled' => !$canUpdate, 'select' => ['name' => 'hold_Type', 'defaultColumn' => 'Hold',
            'options' => array_map(fn ($h) => [$h['hold_Type'], $h['hold_Type']], $holdTypes)]];
    return ['title' => 'Student holds', 'subtitle' => $canUpdate ? null : READ_ONLY_NOTICE, 'blocks' => [$place, $active]];
}

// Admin review of students' submitted alternate/personal recovery emails (Student_Recovery_Email).
// A student submits these from the sign-in page's Forgot Password flow when they cannot reach
// their campus inbox (e.g. a locked account); approving one here is not one-time -- it is used
// for every later forgot-password code until the student submits a different email.
function viewRecoveryEmailRequests(array $u, array $q): array
{
    $canUpdate = adminCanUpdate((int) $u['id']);
    $list = table('Submitted recovery emails', "SELECT sre.student_ID AS `Student ID`,
            CONCAT(usr.first_Name, ' ', usr.last_Name) AS Student, sre.email AS `Submitted email`,
            sre.status AS Status, DATE_FORMAT(sre.requested_At, '%b %e, %Y %l:%i %p') AS Submitted,
            DATE_FORMAT(sre.reviewed_At, '%b %e, %Y %l:%i %p') AS Reviewed
          FROM Student_Recovery_Email sre JOIN User usr ON usr.user_ID = sre.student_ID
          ORDER BY sre.status = 'Pending' DESC, sre.requested_At DESC", [],
        'Submitted from the sign-in page when a student cannot reach their campus inbox. Approving one applies to every later forgot-password request, not just the one pending now.');
    $list['action'] = ['label' => 'Submit', 'endpoint' => 'review-recovery-email', 'column' => 'Student ID', 'field' => 'student_ID',
        'disabled' => !$canUpdate, 'select' => ['name' => 'decision', 'defaultColumn' => null,
            'options' => [['Approve', 'Approve'], ['Reject', 'Reject']]]];
    return ['title' => 'Recovery email requests', 'subtitle' => $canUpdate ? null : READ_ONLY_NOTICE, 'blocks' => [$list]];
}

// Faculty workload / department roster: every faculty member, which department(s) they belong
// to, and how much they're teaching in the chosen semester. A read-only report; no security gate.
function viewFacultyRoster(array $u, array $q): array
{
    [$semester, $deptId, $filters] = semesterFilter($q);
    $rows = rows("SELECT f.faculty_ID AS `Faculty ID`, CONCAT(u.first_Name, ' ', u.last_Name) AS Faculty,
        d.dept_Name AS Department, fd.percent_Time AS `% time`, f.faculty_Type AS Type, f.`rank` AS `Rank`,
        (SELECT COUNT(*) FROM Course_Section cs WHERE cs.faculty_ID = f.faculty_ID AND cs.semester_ID = ?) AS Sections,
        (SELECT COALESCE(SUM(c.course_Credits), 0) FROM Course_Section cs JOIN Course c ON c.course_ID = cs.course_ID
          WHERE cs.faculty_ID = f.faculty_ID AND cs.semester_ID = ?) AS `Credit hours`,
        (SELECT COALESCE(SUM((SELECT COUNT(*) FROM Enrollment e WHERE e.CRN = cs.CRN)), 0)
          FROM Course_Section cs WHERE cs.faculty_ID = f.faculty_ID AND cs.semester_ID = ?) AS Students
      FROM Faculty f JOIN User u ON u.user_ID = f.faculty_ID
      JOIN Faculty_Department fd ON fd.faculty_ID = f.faculty_ID
      JOIN Department d ON d.dept_ID = fd.dept_ID
      WHERE ? = '' OR d.dept_ID = ?
      ORDER BY d.dept_Name, u.last_Name", [$semester, $semester, $semester, $deptId, $deptId]);
    $cur = currentSemester();
    $sems = rows('SELECT semester_ID, semester_Name FROM Semester ORDER BY start_Date');
    $semName = 'that semester';
    foreach ($sems as $s) if ($s['semester_ID'] === $semester) $semName = $s['semester_Name'];
    return ['title' => 'Faculty workload & department roster', 'subtitle' => "Sections, credit hours, and students taught in $semName.", 'blocks' => [
        $filters,
        ['type' => 'table', 'title' => 'Faculty', 'note' => null,
            'columns' => $rows ? array_keys($rows[0]) : ['Faculty ID', 'Faculty', 'Department', '% time', 'Type', 'Rank', 'Sections', 'Credit hours', 'Students'],
            'rows' => array_map('array_values', $rows)],
    ]];
}

// Update a user's personal information upon their request -- a correction to their name, gender,
// date of birth, or address that only an admin can make (unlike the student/faculty self-service
// address update on the Account page). The request itself (phone call, email, in person) happens
// outside the system; this just applies it and logs it, the same as every other admin-assisted
// action here (e.g. registration) that has no in-system "request" record either.
function viewUpdateUserInfo(array $u, array $q): array
{
    $canUpdate = adminCanUpdate((int) $u['id']);
    $raw = $q['user'] ?? '';
    $term = is_string($raw) ? trim($raw) : '';
    $blocks = [[
        'type' => 'form', 'title' => 'Find a user', 'method' => 'view', 'submit' => 'Find',
        'fields' => [['name' => 'user', 'label' => 'User ID or campus email', 'value' => $term,
            'placeholder' => '100001 or name@campus.edu']],
        'note' => 'Use this to apply a change a user requested by phone, email, or in person -- e.g. a name correction, a date-of-birth fix, or an address update. Every change is recorded in the Audit Log.',
    ]];
    if ($term === '') return ['title' => 'Update user information', 'subtitle' => $canUpdate ? null : READ_ONLY_NOTICE, 'blocks' => $blocks];

    $isId = ctype_digit($term);
    if (!$isId && !filter_var($term, FILTER_VALIDATE_EMAIL)) {
        $blocks[] = ['type' => 'message', 'ok' => false, 'heading' => 'Check the lookup', 'message' => 'Enter a valid user ID or campus email.'];
        return ['title' => 'Update user information', 'subtitle' => $canUpdate ? null : READ_ONLY_NOTICE, 'blocks' => $blocks];
    }
    $column = $isId ? 'u.user_ID' : 'l.user_Email';
    $existing = one("SELECT u.user_ID, u.first_Name, u.middle_Name, u.last_Name, u.gender, u.DOB,
        u.street, u.city, u.state, u.zip_Code, u.user_Type, l.user_Email
      FROM User u LEFT JOIN Login l ON l.user_ID = u.user_ID WHERE $column = ?", [$isId ? (int) $term : $term]);
    if (!$existing) {
        $blocks[] = ['type' => 'message', 'ok' => false, 'heading' => 'User not found', 'message' => 'No user matches that ID or campus email.'];
        return ['title' => 'Update user information', 'subtitle' => $canUpdate ? null : READ_ONLY_NOTICE, 'blocks' => $blocks];
    }
    $blocks[] = stats([['Name', trim("{$existing['first_Name']} " . ($existing['middle_Name'] ? "{$existing['middle_Name']} " : '') . $existing['last_Name'])],
        ['Role', $existing['user_Type']], ['Campus email', $existing['user_Email'] ?? 'Not on file']]);
    $blocks[] = ['type' => 'form', 'title' => ($canUpdate ? 'Edit information for ' : 'User information for ') . "{$existing['first_Name']} {$existing['last_Name']} (ID {$existing['user_ID']})",
        'endpoint' => 'update-user-info', 'disabled' => !$canUpdate, 'submit' => 'Save changes',
        'note' => $canUpdate ? 'The ID and campus email cannot be changed here.' : READ_ONLY_NOTICE,
        'fields' => [
            ['name' => 'user_ID', 'label' => 'User ID', 'type' => 'hidden', 'value' => (string) $existing['user_ID']],
            ['name' => 'first_Name', 'label' => 'First name', 'required' => true, 'value' => $existing['first_Name']],
            ['name' => 'middle_Name', 'label' => 'Middle name', 'value' => $existing['middle_Name'] ?? ''],
            ['name' => 'last_Name', 'label' => 'Last name', 'required' => true, 'value' => $existing['last_Name']],
            ['name' => 'gender', 'label' => 'Gender', 'value' => $existing['gender'] ?? '',
                'options' => [['', '— Unspecified —'], ['Male', 'Male'], ['Female', 'Female'], ['Other', 'Other']]],
            ['name' => 'DOB', 'label' => 'Date of birth', 'type' => 'date', 'value' => $existing['DOB'] ?? ''],
            ['name' => 'street', 'label' => 'Street', 'value' => $existing['street'] ?? ''],
            ['name' => 'city', 'label' => 'City', 'value' => $existing['city'] ?? ''],
            ['name' => 'state', 'label' => 'State (2 letters)', 'value' => $existing['state'] ?? ''],
            ['name' => 'zip_Code', 'label' => 'ZIP code', 'value' => $existing['zip_Code'] ?? ''],
        ]];
    return ['title' => 'Update user information', 'subtitle' => $canUpdate ? null : READ_ONLY_NOTICE, 'blocks' => $blocks];
}

// Room/building availability: for a chosen semester and standard time slot, which classrooms and
// labs are free vs. already booked -- the same information Create Section checks one room at a
// time, browsable here across the whole inventory. A read-only report; no security gate.
function viewRoomAvailability(array $u, array $q): array
{
    $sems = rows('SELECT semester_ID, semester_Name FROM Semester ORDER BY start_Date');
    $semester = in_array($q['semester'] ?? null, array_column($sems, 'semester_ID'), true) ? $q['semester'] : (currentSemester()['id'] ?? ($sems[0]['semester_ID'] ?? null));
    $slots = rows("SELECT ts.time_Slot_ID AS id,
        CONCAT((SELECT GROUP_CONCAT(d.day_ID ORDER BY FIELD(d.day_ID,'M','T','W','R','F') SEPARATOR '') FROM Time_Slot_Day d WHERE d.time_Slot_ID = ts.time_Slot_ID),
          ' ', TIME_FORMAT(p.start_Time, '%l:%i %p'), ' – ', TIME_FORMAT(p.end_Time, '%l:%i %p')) AS label
      FROM Time_Slot ts JOIN Time_Slot_Period tp ON tp.time_Slot_ID = ts.time_Slot_ID JOIN Period p ON p.period_ID = tp.period_ID
      ORDER BY ts.time_Slot_ID");
    $slotId = in_array($q['slot'] ?? null, array_column($slots, 'id'), true) ? $q['slot'] : ($slots[0]['id'] ?? null);
    $filters = ['type' => 'filters', 'filters' => [
        ['name' => 'semester', 'label' => 'Semester', 'value' => $semester, 'reload' => 'semester',
            'options' => array_map(fn ($s) => [$s['semester_ID'], $s['semester_Name']], $sems)],
        ['name' => 'slot', 'label' => 'Time slot', 'value' => (string) $slotId, 'reload' => 'slot',
            'options' => array_map(fn ($t) => [(string) $t['id'], $t['label']], $slots)],
    ]];
    $rows = rows('SELECT r.room_ID AS `Room`, b.building_Name AS Building, r.room_No AS `Room No.`, r.room_Type AS Type,
            COALESCE(lab.work_Stations, lec.seats) AS Capacity,
            CASE WHEN m.CRN IS NULL THEN \'Free\' ELSE \'Occupied\' END AS Status,
            m.CRN AS CRN, m.course_ID AS Course, CONCAT(fu.first_Name, \' \', fu.last_Name) AS Instructor
          FROM Room r
          JOIN Building b ON b.building_ID = r.building_ID
          LEFT JOIN Lab lab ON lab.lab_ID = r.room_ID
          LEFT JOIN Lecture lec ON lec.lecture_ID = r.room_ID
          LEFT JOIN (' . MEETINGS . ') m ON m.room_ID = r.room_ID AND m.semester_ID = ? AND m.time_Slot_ID = ?
          LEFT JOIN User fu ON fu.user_ID = m.faculty_ID
          WHERE r.room_Type IN (\'Lecture\', \'Lab\')
          ORDER BY b.building_Name, r.room_No', [$semester, $slotId]);
    return ['title' => 'Room & building availability', 'blocks' => [
        $filters,
        ['type' => 'table', 'title' => 'Classrooms & labs', 'note' => $rows ? null : 'No semester or time slot is set up yet.',
            'columns' => $rows ? array_keys($rows[0]) : ['Room', 'Building', 'Room No.', 'Type', 'Capacity', 'Status', 'CRN', 'Course', 'Instructor'],
            'rows' => array_map('array_values', $rows)],
        table('Offices (not time-based; shows the assigned faculty, if any)',
            "SELECT r.room_ID AS Office, b.building_Name AS Building, r.room_No AS `Room No.`, o.no_Of_Desks AS Desks,
                CONCAT(u.first_Name, ' ', u.last_Name) AS `Assigned to`
              FROM Room r JOIN Building b ON b.building_ID = r.building_ID JOIN Office o ON o.office_ID = r.room_ID
              LEFT JOIN Faculty f ON f.office_ID = r.room_ID LEFT JOIN User u ON u.user_ID = f.faculty_ID
              WHERE r.room_Type = 'Office' ORDER BY b.building_Name, r.room_No"),
    ]];
}

function viewAudit(array $u, array $q): array
{
    return ['title' => 'Audit log', 'subtitle' => 'Every admin update to user information.', 'blocks' => [
        table('Entries', "SELECT l.log_ID AS `#`, DATE_FORMAT(l.date_Time, '%b %e, %Y %l:%i %p') AS `Date & time`,
            CONCAT(au.first_Name, ' ', au.last_Name) AS Admin, CONCAT(uu.first_Name, ' ', uu.last_Name, ' (', l.user_ID, ')') AS `Affected user`,
            l.action_Type AS Action, l.field_Name AS Field, l.old_Value AS `Old value`, l.new_Value AS `New value`
          FROM Audit_Log l JOIN User au ON au.user_ID = l.admin_ID JOIN User uu ON uu.user_ID = l.user_ID
          ORDER BY l.date_Time DESC"),
    ]];
}

// Create a course section (A-R26) for an upcoming semester.
function viewCreateCourse(array $u, array $q): array
{
    $depts = departments();
    $deptId = in_array($q['dept_ID'] ?? null, array_column($depts, 'dept_ID'), true) ? $q['dept_ID'] : '';
    // The chosen department's current courses, so a new course doesn't repeat one.
    $existing = $deptId === '' ? null : table("Courses already in {$deptId}", "SELECT c.course_ID AS Course, c.course_Name AS Title,
        c.course_Credits AS Credits, c.course_Type AS Level,
        COALESCE((SELECT GROUP_CONCAT(CONCAT(cp.prerequisite_Course_ID, ' (', cp.min_Grade_Req, ')') ORDER BY cp.prerequisite_Course_ID SEPARATOR ', ')
          FROM Course_Prerequisite cp WHERE cp.course_ID = c.course_ID), '—') AS Prerequisites
        FROM Course c WHERE c.dept_ID = ? ORDER BY c.course_ID", [$deptId]);
    if (!adminCanUpdate((int) $u['id'])) {
        // Read-Only admins see no creation form at all (the catalog is on the Courses page).
        return ['title' => 'Create a course', 'subtitle' => READ_ONLY_NOTICE, 'blocks' => []];
    }
    $v = fn (string $name) => is_string($q[$name] ?? null) ? $q[$name] : '';
    // Prerequisite choices: every catalog course, with the chosen department's courses listed first.
    $catalog = rows('SELECT p.course_ID, p.course_Name, p.dept_ID FROM Course p ORDER BY p.dept_ID <> ?, p.course_ID', [$deptId]);
    $prereqFields = [];
    for ($i = 1; $i <= PREREQ_SLOTS; $i++) {
        $prereqFields[] = ['name' => "prereq_$i", 'label' => "Prerequisite $i (optional)", 'value' => $v("prereq_$i"),
            'options' => array_merge([['', 'None']], array_map(fn ($c) => [$c['course_ID'], "{$c['course_ID']} {$c['course_Name']}"], $catalog))];
        $prereqFields[] = ['name' => "prereq_grade_$i", 'label' => 'Minimum grade', 'value' => $v("prereq_grade_$i") ?: 'C',
            'options' => array_map(fn ($g) => [$g, "$g or better"], PREREQ_GRADES)];
    }
    return ['title' => 'Create a course', 'subtitle' => 'Adds a course to the catalog. Sections are scheduled separately on Create section.', 'blocks' => [
        ['type' => 'form', 'title' => 'New catalog course', 'endpoint' => 'create-course', 'submit' => 'Create course', 'keep' => true,
            'note' => 'Course ID: the department code and a 3-digit number, for example CHEM350. Undergraduate courses use 100–499 and graduate courses 500–699. Prerequisites are optional: a student must pass each one with at least the grade shown before registering.',
            'fields' => [
            ['name' => 'dept_ID', 'label' => 'Department', 'value' => $deptId, 'required' => true, 'reload' => 'dept_ID', 'keepOnReload' => true,
                'options' => array_merge([['', 'Choose a department']], array_map(fn ($d) => [$d['dept_ID'], $d['dept_Name']], $depts))],
            ['name' => 'course_ID', 'label' => 'Course ID', 'value' => $v('course_ID'), 'required' => true, 'maxLength' => 7,
                'placeholder' => $deptId === '' ? 'e.g. CHEM350' : "e.g. {$deptId}350"],
            ['name' => 'course_Name', 'label' => 'Course title', 'value' => $v('course_Name'), 'required' => true, 'maxLength' => 100],
            ['name' => 'course_Credits', 'label' => 'Credits', 'value' => $v('course_Credits') ?: '3', 'type' => 'number', 'min' => 1, 'max' => 6, 'step' => 1, 'required' => true],
            ['name' => 'course_Type', 'label' => 'Course level', 'value' => $v('course_Type') ?: 'Undergraduate', 'required' => true,
                'options' => [['Undergraduate', 'Undergraduate (100–499)'], ['Graduate', 'Graduate (500–699)']]],
            ['name' => 'course_Desc', 'label' => 'Description (optional)', 'value' => $v('course_Desc'), 'maxLength' => 500],
            ...$prereqFields,
        ]],
        ...($existing ? [$existing] : []),
    ]];
}

function viewCreateSection(array $u, array $q): array
{
    $sems = rows('SELECT semester_ID, semester_Name FROM Semester WHERE start_Date > CURDATE() ORDER BY start_Date');
    if (!$sems) return ['title' => 'Create a course section', 'subtitle' => 'There is no upcoming semester.', 'blocks' => []];
    $sem = $sems[0];
    foreach ($sems as $s) if ($s['semester_ID'] === ($q['semester'] ?? null)) $sem = $s;
    $newest = table("Newest {$sem['semester_Name']} sections", 'SELECT ' . SECTION_COLUMNS . ', ' . INSTRUCTOR . ', ' . TIME_ROOM . ' FROM Course_Section cs ' . SECTION_JOINS . '
      WHERE cs.semester_ID = ? ORDER BY cs.CRN DESC LIMIT 5', [$sem['semester_ID']]);
    if (!adminCanUpdate((int) $u['id'])) {
        return ['title' => 'Create a course section', 'subtitle' => READ_ONLY_NOTICE, 'blocks' => [$newest]];
    }
    $courses = rows('SELECT course_ID, course_Name, course_Type, course_Credits, dept_ID FROM Course ORDER BY course_ID');
    $courseId = is_string($q['course_ID'] ?? null) ? $q['course_ID'] : '';
    $department = array_column($courses, 'dept_ID', 'course_ID')[$courseId] ?? null;
    $fac = $department === null ? [] : rows("SELECT f.faculty_ID, CONCAT(u.first_Name, ' ', u.last_Name) AS name, f.faculty_Type,
        (SELECT COUNT(*) FROM Course_Section cs WHERE cs.faculty_ID = f.faculty_ID AND cs.semester_ID = ?) AS teaching
      FROM Faculty f JOIN User u ON u.user_ID = f.faculty_ID
      JOIN Faculty_Department fd ON fd.faculty_ID = f.faculty_ID
      WHERE fd.dept_ID = ? ORDER BY u.last_Name, u.first_Name, f.faculty_ID", [$sem['semester_ID'], $department]);
    $facultyIds = array_map('strval', array_column($fac, 'faculty_ID'));
    $facultyId = in_array($q['faculty_ID'] ?? null, $facultyIds, true) ? $q['faculty_ID'] : '';
    $slots = rows("SELECT ts.time_Slot_ID AS id,
        CONCAT((SELECT GROUP_CONCAT(d.day_ID ORDER BY FIELD(d.day_ID,'M','T','W','R','F') SEPARATOR '') FROM Time_Slot_Day d WHERE d.time_Slot_ID = ts.time_Slot_ID),
          ' ', TIME_FORMAT(p.start_Time, '%l:%i %p'), ' – ', TIME_FORMAT(p.end_Time, '%l:%i %p')) AS label
      FROM Time_Slot ts JOIN Time_Slot_Period tp ON tp.time_Slot_ID = ts.time_Slot_ID JOIN Period p ON p.period_ID = tp.period_ID
      ORDER BY ts.time_Slot_ID");
    // Only Lecture and Lab rooms can hold a class (not an Office); capacity comes from whichever
    // subtype table the room matches (Lecture.seats or Lab.work_Stations).
    $rooms = rows("SELECT r.room_ID, b.building_Name, r.room_No, r.room_Type,
        COALESCE(lab.work_Stations, lec.seats) AS capacity
      FROM Room r
      JOIN Building b ON b.building_ID = r.building_ID
      LEFT JOIN Lab lab ON lab.lab_ID = r.room_ID
      LEFT JOIN Lecture lec ON lec.lecture_ID = r.room_ID
      WHERE r.room_Type IN ('Lecture', 'Lab')
      ORDER BY r.room_ID");
    $v = fn (string $name, string $fallback) => isset($q[$name]) ? (string) $q[$name] : $fallback;
    return ['title' => 'Create a course section', 'blocks' => [
        ['type' => 'form', 'title' => "New section for {$sem['semester_Name']}", 'endpoint' => 'create-section', 'submit' => 'Create section', 'preview' => 'Check conflicts', 'keep' => true,
            'note' => 'Faculty options follow the selected course’s department. Check conflicts previews validation without saving. Capacity: a whole number from 5 to 10 students. Undergraduate courses need at least two distinct meeting days; three-credit undergraduate courses need exactly two 80-minute meetings (160 minutes weekly). Four-credit undergraduate lecture/lab details remain unresolved; no duration or lab requirement is imposed here. Three-credit graduate courses may meet once for 180 minutes; graduate courses are not restricted to once-weekly schedules.', 'fields' => [
            ['name' => 'semester_ID', 'label' => 'Semester', 'value' => $sem['semester_ID'], 'reload' => 'semester', 'keepOnReload' => true,
                'options' => array_map(fn ($x) => [$x['semester_ID'], $x['semester_Name']], $sems)],
            ['name' => 'course_ID', 'label' => 'Course', 'value' => $department === null ? '' : $courseId,
                'reload' => 'course_ID', 'keepOnReload' => true, 'required' => true,
                'options' => array_merge([['', 'Choose a course']], array_map(fn ($c) => [$c['course_ID'], "{$c['course_ID']} {$c['course_Name']} ({$c['course_Type']}, {$c['course_Credits']} credits)"], $courses))],
            ['name' => 'faculty_ID', 'label' => 'Faculty', 'value' => $facultyId, 'required' => true,
                'options' => array_merge([['', $department === null ? 'Choose a course first' : ($fac ? 'Choose faculty' : 'No faculty in this department')]], array_map(fn ($f) => [(string) $f['faculty_ID'],
                    "{$f['name']} ({$f['faculty_Type']}, teaching {$f['teaching']} of " . TEACH_LOAD[$f['faculty_Type']]
                    . ($f['teaching'] >= TEACH_LOAD[$f['faculty_Type']] ? ' — at limit)' : ')')], $fac))],
            ['name' => 'time_Slot_ID', 'label' => 'Time slot', 'value' => $v('time_Slot_ID', '1'),
                'options' => array_map(fn ($t) => [(string) $t['id'], $t['label']], $slots)],
            ['name' => 'room_ID', 'label' => 'Room', 'value' => $v('room_ID', $rooms[0]['room_ID'] ?? ''),
                'options' => array_map(fn ($r) => [$r['room_ID'], "{$r['building_Name']} {$r['room_No']} ({$r['room_Type']}, {$r['capacity']} seats)"], $rooms)],
            ['name' => 'max_Seats', 'label' => 'Max seats (5–10)', 'type' => 'number', 'min' => 5, 'max' => 10, 'step' => 1, 'required' => true, 'value' => $v('max_Seats', '10')],
        ]],
        $newest,
    ]];
}

function viewManageDepartments(array $u, array $q): array
{
    $canUpdate = adminCanUpdate((int) $u['id']);
    $depts = rows('SELECT dept_ID, dept_Name, chair_ID, email, phone_No, office_ID FROM Department ORDER BY dept_Name');
    $editId = (string) ($q['edit'] ?? '');
    $editing = null;
    foreach ($depts as $d) if ($d['dept_ID'] === $editId) { $editing = $d; break; }
    $v = fn (string $name, string $fallback) => $editing !== null && $editing[$name] !== null ? (string) $editing[$name]
        : (isset($q[$name]) ? (string) $q[$name] : $fallback);
    $faculty = rows("SELECT f.faculty_ID, CONCAT(u.first_Name, ' ', u.last_Name) AS name,
        (SELECT GROUP_CONCAT(dept_ID SEPARATOR '/') FROM Faculty_Department fd WHERE fd.faculty_ID = f.faculty_ID) AS depts
      FROM Faculty f JOIN User u ON u.user_ID = f.faculty_ID ORDER BY u.last_Name");
    $offices = rows("SELECT r.room_ID, b.building_Name, r.room_No FROM Room r JOIN Building b ON b.building_ID = r.building_ID
      WHERE r.room_Type = 'Office' ORDER BY r.room_ID");
    return ['title' => 'Manage departments', 'subtitle' => $canUpdate
            ? 'Adding or updating a department is logged to the Audit Log.'
            : READ_ONLY_NOTICE, 'blocks' => [
        ['type' => 'form', 'title' => $editing ? "Edit {$editing['dept_Name']}" : 'Add a new department',
            'endpoint' => 'upsert-department', 'disabled' => !$canUpdate, 'submit' => $editing ? 'Save changes' : 'Create department', 'keep' => true,
            'note' => 'Pick an existing department above to edit it; leaving it on "Add a new department" and entering a department ID that does not exist yet creates one.', 'fields' => [
            ['name' => 'edit', 'label' => 'Edit existing department', 'value' => $editId, 'reload' => 'edit',
                'options' => array_merge([['', '— Add a new department —']],
                    array_map(fn ($d) => [$d['dept_ID'], "{$d['dept_ID']} {$d['dept_Name']}"], $depts))],
            ['name' => 'dept_ID', 'label' => 'Department ID (e.g. CS)', 'value' => $v('dept_ID', ''), 'required' => true],
            ['name' => 'dept_Name', 'label' => 'Name', 'value' => $v('dept_Name', ''), 'required' => true],
            ['name' => 'chair_ID', 'label' => 'Chair', 'value' => $v('chair_ID', ''),
                'options' => array_merge([['', '— None —']], array_map(fn ($f) => [(string) $f['faculty_ID'], "{$f['name']} ({$f['depts']})"], $faculty))],
            ['name' => 'office_ID', 'label' => 'Office', 'value' => $v('office_ID', ''),
                'options' => array_merge([['', '— None —']], array_map(fn ($r) => [$r['room_ID'], "{$r['building_Name']} {$r['room_No']}"], $offices))],
            ['name' => 'email', 'label' => 'Email (optional)', 'value' => $v('email', '')],
            ['name' => 'phone_No', 'label' => 'Phone (optional)', 'value' => $v('phone_No', '')],
        ]],
        table('Departments', "SELECT d.dept_ID AS ID, d.dept_Name AS Department, CONCAT(u.first_Name, ' ', u.last_Name) AS Chair,
            d.email AS Email, d.phone_No AS Phone, d.office_ID AS Office
          FROM Department d LEFT JOIN User u ON u.user_ID = d.chair_ID ORDER BY d.dept_Name"),
    ]];
}

// Reassign faculty or change the time slot on an existing course section. Both actions are
// blocked once the semester has started; reassignFaculty()/updateSectionTimeSlot() enforce that
// (and every other constraint) -- this page just offers the two forms.
function viewEditSection(array $u, array $q): array
{
    $canUpdate = adminCanUpdate((int) $u['id']);
    $sections = rows("SELECT cs.CRN, cs.course_ID, cs.time_Slot_ID, cs.faculty_ID, s.semester_Name, s.start_Date <= CURDATE() AS started,
        CONCAT(u.first_Name, ' ', u.last_Name) AS faculty_name
      FROM Course_Section cs JOIN Semester s ON s.semester_ID = cs.semester_ID LEFT JOIN User u ON u.user_ID = cs.faculty_ID
      ORDER BY s.start_Date DESC, cs.CRN");
    if (!$sections) return ['title' => 'Edit a course section', 'subtitle' => 'There are no course sections yet.', 'blocks' => []];
    $editCrn = (string) ($q['CRN'] ?? $sections[0]['CRN']);
    $editing = null;
    foreach ($sections as $s) if ((string) $s['CRN'] === $editCrn) { $editing = $s; break; }
    if (!$editing) $editing = $sections[0];
    $fac = rows("SELECT f.faculty_ID, CONCAT(u.first_Name, ' ', u.last_Name) AS name, f.faculty_Type,
        (SELECT GROUP_CONCAT(fd.dept_ID SEPARATOR '/') FROM Faculty_Department fd WHERE fd.faculty_ID = f.faculty_ID) AS depts
      FROM Faculty f JOIN User u ON u.user_ID = f.faculty_ID ORDER BY depts, u.last_Name");
    $slots = rows("SELECT ts.time_Slot_ID AS id,
        CONCAT((SELECT GROUP_CONCAT(d.day_ID ORDER BY FIELD(d.day_ID,'M','T','W','R','F') SEPARATOR '') FROM Time_Slot_Day d WHERE d.time_Slot_ID = ts.time_Slot_ID),
          ' ', TIME_FORMAT(p.start_Time, '%l:%i %p'), ' – ', TIME_FORMAT(p.end_Time, '%l:%i %p')) AS label
      FROM Time_Slot ts JOIN Time_Slot_Period tp ON tp.time_Slot_ID = ts.time_Slot_ID JOIN Period p ON p.period_ID = tp.period_ID
      ORDER BY ts.time_Slot_ID");
    $crnOptions = array_map(fn ($s) => [(string) $s['CRN'],
        "{$s['CRN']} {$s['course_ID']} ({$s['semester_Name']}" . ($s['started'] ? ', started' : '') . ", now {$s['faculty_name']})"], $sections);
    $note = $editing['started']
        ? "{$editing['semester_Name']} has already started; both actions below will be refused for this section."
        : 'Allowed only before the semester starts.';
    return ['title' => 'Edit a course section', 'subtitle' => $canUpdate ? null : READ_ONLY_NOTICE, 'blocks' => [
        ['type' => 'form', 'title' => 'Reassign faculty', 'endpoint' => 'reassign-faculty', 'disabled' => !$canUpdate, 'submit' => 'Reassign', 'keep' => true, 'note' => $note, 'fields' => [
            ['name' => 'CRN', 'label' => 'Course section', 'value' => $editCrn, 'reload' => 'CRN', 'options' => $crnOptions],
            ['name' => 'faculty_ID', 'label' => 'New faculty', 'value' => (string) $editing['faculty_ID'],
                'options' => array_map(fn ($f) => [(string) $f['faculty_ID'], "{$f['name']} ({$f['depts']}, {$f['faculty_Type']})"], $fac)],
        ]],
        ['type' => 'form', 'title' => 'Change time slot', 'endpoint' => 'update-section-time-slot', 'disabled' => !$canUpdate, 'submit' => 'Change time slot', 'keep' => true, 'note' => $note, 'fields' => [
            ['name' => 'CRN', 'label' => 'Course section', 'value' => $editCrn, 'reload' => 'CRN', 'options' => $crnOptions],
            ['name' => 'time_Slot_ID', 'label' => 'New time slot', 'value' => (string) $editing['time_Slot_ID'],
                'options' => array_map(fn ($t) => [(string) $t['id'], $t['label']], $slots)],
        ]],
    ]];
}

// Cancel a low-enrollment, not-yet-started section, which emails and drops every student enrolled
// in it -- cancelSection() does both as one step.
function viewCancelSections(array $u, array $q): array
{
    $canUpdate = adminCanUpdate((int) $u['id']);
    $block = table('Under-enrolled upcoming sections', "SELECT cs.CRN, cs.course_ID AS Course, c.course_Name AS Title, s.semester_Name AS Semester,
        (SELECT COUNT(*) FROM Enrollment e WHERE e.CRN = cs.CRN) AS Enrolled
      FROM Course_Section cs JOIN Course c ON c.course_ID = cs.course_ID JOIN Semester s ON s.semester_ID = cs.semester_ID
      WHERE s.start_Date > CURDATE() AND (SELECT COUNT(*) FROM Enrollment e WHERE e.CRN = cs.CRN) < 5
      ORDER BY s.start_Date, cs.CRN", [],
        'Cancelling emails every enrolled student a cancellation notice and drops them from the section.');
    $block['action'] = ['label' => 'Cancel', 'endpoint' => 'cancel-section', 'column' => 'CRN', 'style' => 'danger', 'disabled' => !$canUpdate];
    return ['title' => 'Cancel a low-enrollment section', 'subtitle' => $canUpdate ? null : READ_ONLY_NOTICE, 'blocks' => [$block]];
}

// Register a student into a section on their behalf: every constraint checkAdd() uses for the
// student's own Register page applies here too, so the error (when any fail) names the exact
// reason, same as the student would see.
function viewAdminRegister(array $u, array $q): array
{
    $canUpdate = adminCanUpdate((int) $u['id']);
    $studentId = filter_var($q['student_ID'] ?? null, FILTER_VALIDATE_INT);
    [$semester, $deptId, $filters] = semesterFilter($q);
    $studentField = ['name' => 'student_ID', 'label' => 'Student ID', 'type' => 'number', 'required' => true,
        'value' => $studentId === false ? '' : (string) $studentId];
    $browseFields = [
        ['name' => 'semester', 'type' => 'hidden', 'value' => $semester],
        ['name' => 'dept', 'type' => 'hidden', 'value' => $deptId],
    ];
    $blocks = [
        ['type' => 'form', 'title' => 'Find a student schedule', 'method' => 'view', 'submit' => 'Find',
            'fields' => [$studentField, ...$browseFields]],
    ];
    if ($canUpdate) {
        $crn = filter_var($q['CRN'] ?? null, FILTER_VALIDATE_INT);
        $blocks[] = ['type' => 'form', 'title' => 'Register a student', 'endpoint' => 'register-student', 'submit' => 'Register', 'keep' => true,
            'note' => 'Every rule checked for the student’s own registration also applies here.',
            'fields' => [$studentField, ...$browseFields,
                ['name' => 'CRN', 'label' => 'CRN', 'type' => 'number', 'required' => true, 'value' => $crn === false ? '' : (string) $crn]]];
    }
    if ($studentId !== false) {
        $stu = one("SELECT CONCAT(u.first_Name, ' ', u.last_Name) AS name, s.student_Type, s.student_Year
          FROM Student s JOIN User u ON u.user_ID = s.student_ID WHERE s.student_ID = ?", [$studentId]);
        if ($stu) {
            $cur = currentSemester();
            $earned = studentEarnedCredits($studentId);
            $year = $stu['student_Type'] === 'Undergraduate' ? undergraduateClassYear($earned) : $stu['student_Year'];
            $currentSchedule = studentSchedule("{$cur['name']} schedule", $studentId, $cur['id']);
            $courseColumn = array_search('Course', $currentSchedule['columns'], true);
            $creditColumn = array_search('Credits', $currentSchedule['columns'], true);
            $currentCredits = array_column($currentSchedule['rows'], $creditColumn, $courseColumn);
            $blocks[] = stats([['Student', $stu['name']], ['Type', $stu['student_Type']], ['Year', $year],
                ['Earned credits (provisional)', $earned], ["{$cur['name']} enrolled credits", array_sum($currentCredits)]]);
            $blocks[] = $currentSchedule;
        } else {
            $blocks[] = ['type' => 'message', 'ok' => false, 'heading' => 'Student not found', 'message' => "No student with ID $studentId was found."];
        }
    }
    if ($studentId !== false) $filters['params'] = ['student_ID' => (string) $studentId];
    $blocks[] = $filters;
    $blocks[] = table('Course sections (to find a CRN)', 'SELECT ' . SECTION_COLUMNS . ', ' . INSTRUCTOR . ', ' . TIME_ROOM . ', ' . SEATS . '
      FROM Course_Section cs ' . SECTION_JOINS . " WHERE cs.semester_ID = ? AND (? = '' OR c.dept_ID = ?) ORDER BY cs.course_ID, cs.section_No",
        [$semester, $deptId, $deptId]);
    return ['title' => 'Register a student (admin-assisted)', 'subtitle' => $canUpdate ? null : READ_ONLY_NOTICE, 'blocks' => $blocks];
}

require_once __DIR__ . "/stat-analytics.php";

// ---------------- Statistics department ----------------

function viewStats(array $u, array $q): array
{
    $cur = currentSemester();
    $c = one("SELECT
        (SELECT COUNT(*) FROM Student WHERE student_Type = 'Undergraduate') AS ug,
        (SELECT COUNT(*) FROM Student WHERE student_Type = 'Graduate') AS gr,
        (SELECT COUNT(*) FROM Faculty WHERE faculty_Type = 'Full-time') AS ft,
        (SELECT COUNT(*) FROM Faculty WHERE faculty_Type = 'Part-time') AS pt,
        (SELECT COUNT(*) FROM Course_Section WHERE semester_ID = ?) AS sections,
        (SELECT SUM(max_Seats) FROM Course_Section WHERE semester_ID = ?) AS seats,
        (SELECT COUNT(*) FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN WHERE cs.semester_ID = ?) AS filled",
        [$cur['id'], $cur['id'], $cur['id']]);
    $gradePoints = GPA_POINTS;
    $gradeColumns = 'COUNT(*) AS Grades, ROUND(AVG(' . GPA_POINTS . "), 2) AS `Avg grade points`,
        SUM(h.grade LIKE 'A%') AS A, SUM(h.grade LIKE 'B%') AS B, SUM(h.grade LIKE 'C%') AS C,
        SUM(h.grade LIKE 'D%') AS D, SUM(h.grade = 'F') AS F";
    $overall = one('SELECT ROUND(AVG(' . GPA_POINTS . '), 2) AS gpa, COUNT(*) AS n FROM Student_History h');
    return ['title' => "Welcome, {$u['name']}", 'subtitle' => 'Aggregate data only: no student is identified.', 'blocks' => [
        stats([['Overall grade average (all departments)', $overall['n'] ? number_format((float) $overall['gpa'], 2) . ' / 4.00' : '—'], ['Undergraduate students', $c['ug']], ['Graduate students', $c['gr']], ['Full-time faculty', $c['ft']], ['Part-time faculty', $c['pt']],
            ["{$cur['name']} sections", $c['sections']], ["{$cur['name']} seats filled", "{$c['filled']} of {$c['seats']}"]]),
        table('Students per major', 'SELECT m.major_Name AS Major, COUNT(sm.student_ID) AS Students
          FROM Major m LEFT JOIN Student_Major sm ON sm.major_ID = m.major_ID GROUP BY m.major_ID, m.major_Name ORDER BY Students DESC'),
        // All 10 departments (a department with no grades yet shows 0 and —), then all departments together.
        table('Grades by department', "SELECT Department, Grades, `Avg grade points`, A, B, C, D, F FROM (
            SELECT 0 AS sort_Key, d.dept_Name AS Department, COUNT(h.grade) AS Grades,
                IF(COUNT(h.grade) = 0, '—', ROUND(AVG(IF(h.grade IS NULL, NULL, $gradePoints)), 2)) AS `Avg grade points`,
                COALESCE(SUM(h.grade LIKE 'A%'), 0) AS A, COALESCE(SUM(h.grade LIKE 'B%'), 0) AS B,
                COALESCE(SUM(h.grade LIKE 'C%'), 0) AS C, COALESCE(SUM(h.grade LIKE 'D%'), 0) AS D,
                COALESCE(SUM(h.grade = 'F'), 0) AS F
              FROM Department d LEFT JOIN Course c ON c.dept_ID = d.dept_ID
              LEFT JOIN Course_Section cs ON cs.course_ID = c.course_ID LEFT JOIN Student_History h ON h.CRN = cs.CRN
              GROUP BY d.dept_ID, d.dept_Name
            UNION ALL
            SELECT 1, 'All departments', $gradeColumns FROM Student_History h
          ) g ORDER BY sort_Key, Department", [], 'Grade points: A = 4.0, B = 3.0, C = 2.0, D = 1.0, F = 0 (plus and minus grades in between).'),
    ]];
}

function viewEnrollmentCounts(array $u, array $q): array
{
    [$semester, $deptId, $filters] = semesterFilter($q);
    return ['title' => 'Enrollment counts', 'subtitle' => 'Number of students per section, without names.', 'blocks' => [
        $filters,
        table('Sections', "SELECT cs.CRN, cs.course_ID AS Course, c.course_Name AS Title, cs.section_No AS Section,
            COUNT(e.student_ID) AS Registered, cs.max_Seats AS `Max seats`, cs.available_Seats AS Available
          FROM Course_Section cs JOIN Course c ON c.course_ID = cs.course_ID LEFT JOIN Enrollment e ON e.CRN = cs.CRN
          WHERE cs.semester_ID = ? AND (? = '' OR c.dept_ID = ?)
          GROUP BY cs.CRN, cs.course_ID, c.course_Name, cs.section_No, cs.max_Seats, cs.available_Seats ORDER BY cs.course_ID, cs.section_No",
            [$semester, $deptId, $deptId]),
    ]];
}

// ---------------- Pages shared by several roles ----------------

// Public course explorer on the welcome page: pick a semester and a major to see its courses and sections.
function publicMajorBrowser(array $q): array
{
    // The current semester and any upcoming ones, from MySQL.
    $current = currentSemester();
    $semesters = rows(
        'SELECT semester_ID, semester_Name
         FROM Semester
         WHERE start_Date >= (SELECT start_Date FROM Semester WHERE semester_ID = ?)
         ORDER BY start_Date',
        [$current['id'] ?? '']
    );


    // Get the actual majors from MySQL.
    $majors = rows(
        'SELECT major_ID, major_Name
         FROM Major
         ORDER BY major_Name'
    );

    // Use the current semester by default.
    $semester = (string) ($q['semester'] ?? '');
    if (!in_array($semester, array_column($semesters, 'semester_ID'), true)) {
        $semester = $current['id'];
    }

    // No major selected by default.
    $major = (string) ($q['major'] ?? '');

    $majorIds = array_map(
        'strval',
        array_column($majors, 'major_ID')
    );

    if (!in_array($major, $majorIds, true)) {
        $major = '';
    }

    // Build the semester and major dropdowns.
    $filters = [
        'type' => 'filters',
        'filters' => [
            [
                'name' => 'semester',
                'label' => 'Semester',
                'value' => $semester,
                'options' => array_map(
                    fn ($s) => [
                        $s['semester_ID'],
                        $s['semester_Name']
                    ],
                    $semesters
                )
            ],
            [
                'name' => 'major',
                'label' => 'Choose Major',
                'value' => $major,
                'options' => array_merge(
                    [['', 'Choose a major']],
                    array_map(
                        fn ($m) => [
                            (string) $m['major_ID'],
                            $m['major_Name']
                        ],
                        $majors
                    )
                )
            ]
        ]
    ];

    // Display the welcome message until
    // the visitor selects a major.
    if ($major === '') {
        return [
            $filters,
            [
                'type' => 'empty-major',
                'message' =>
                    'Select a major above to explore available courses.'
            ]
        ];
    }
    // Retrieve real course sections for the selected major.
    $sections = rows(
        'SELECT DISTINCT ' .
        SECTION_COLUMNS . ', ' .
        INSTRUCTOR . ', ' .
        TIME_ROOM . ', ' .
        LAB_COLUMNS . ', ' .
        SEATS . '
        FROM Course_Section cs
        ' . SECTION_JOINS . '
        ' . LAB_JOINS . '
        JOIN Major_Course_Requirement mcr
          ON mcr.course_ID = cs.course_ID
        WHERE cs.semester_ID = ?
          AND mcr.major_ID = ?
        ORDER BY cs.course_ID, cs.section_No',
        [$semester, $major]
    );

    // Group multiple sections under each course.
    $grouped = [];

    foreach ($sections as $row) {
        $code = $row['Course'];

        if (!isset($grouped[$code])) {
            $grouped[$code] = [
                'code' => $code,
                'title' => $row['Title'],
                'credits' => $row['Credits'],
                'level' => $row['Level'],
                'sections' => []
            ];
        }

        $grouped[$code]['sections'][] = [
            'section' => $row['Section'],
            'crn' => $row['CRN'],
            'days' => $row['Days'] ?? '—',
            'time' => $row['Time'] ?? '—',
            'room' => $row['Room'] ?? '—',
            'instructor' => $row['Instructor'] ?? 'TBA',
            'seats' => $row['Open seats'],
            'labDays' => $row['Lab days'] ?? null,
            'labTime' => $row['Lab time'] ?? null,
            'labRoom' => $row['Lab room'] ?? null
        ];
    }

    return [
        $filters,
        [
            'type' => 'course-cards',
            'title' => 'Available courses',
            'courses' => array_values($grouped)
        ]
    ];
}

// The semester master schedule (filters + every section). Public: the welcome page shows it without signing in.
function masterSchedule(array $q): array
{
    [$semester, $deptId, $filters] = semesterFilter($q);

    // Course and Faculty choices depend on the selected semester and department: only courses of that
    // department with sections offered in the semester, and only faculty teaching those sections.
    // A course or faculty choice that is no longer offered is dropped; a valid one is kept.
    $courseOpt = rows("SELECT DISTINCT cs.course_ID FROM Course_Section cs JOIN Course c ON c.course_ID = cs.course_ID
        WHERE cs.semester_ID = ? AND (? = '' OR c.dept_ID = ?) ORDER BY cs.course_ID", [$semester, $deptId, $deptId]);
    $courseId = in_array($q['course'] ?? null, array_column($courseOpt, 'course_ID'), true) ? $q['course'] : '';

    $facOpt = rows("SELECT DISTINCT cs.faculty_ID, CONCAT(u.first_Name, ' ', u.last_Name) AS name
        FROM Course_Section cs JOIN User u ON u.user_ID = cs.faculty_ID JOIN Course c ON c.course_ID = cs.course_ID
        WHERE cs.semester_ID = ? AND (? = '' OR c.dept_ID = ?) ORDER BY name", [$semester, $deptId, $deptId]);
    $facOpt = array_map(fn ($f) => ['faculty_ID' => (string) $f['faculty_ID'], 'name' => $f['name']], $facOpt);
    $facId = in_array($q['faculty'] ?? null, array_column($facOpt, 'faculty_ID'), true) ? $q['faculty'] : '';

    $day = in_array($q['day'] ?? null, ['M', 'T', 'W', 'R', 'F'], true) ? $q['day'] : '';

    $periods = rows("SELECT p.period_ID, CONCAT('Period ', p.period_ID, ' · ',
        TIME_FORMAT(p.start_Time, '%l:%i %p'), ' – ', TIME_FORMAT(p.end_Time, '%l:%i %p')) AS label
        FROM Period p WHERE EXISTS (
          SELECT 1 FROM (
            SELECT semester_ID, time_Slot_ID FROM Course_Section
            UNION ALL
            SELECT cs.semester_ID, lab.time_Slot_ID FROM Course_Section_Lab lab JOIN Course_Section cs USING (CRN)
          ) meeting JOIN Time_Slot_Period tp ON tp.time_Slot_ID = meeting.time_Slot_ID
          WHERE meeting.semester_ID = ? AND tp.period_ID = p.period_ID
        ) ORDER BY CAST(p.period_ID AS UNSIGNED), p.period_ID", [$semester]);
    $periodId = in_array($q['period'] ?? null, array_map('strval', array_column($periods, 'period_ID')), true) ? $q['period'] : '';

    $buildings = rows("SELECT DISTINCT b.building_ID, b.building_Name FROM Building b
        JOIN Room r ON r.building_ID = b.building_ID WHERE r.room_Type IN ('Lecture', 'Lab')
        ORDER BY b.building_Name, b.building_ID");
    $buildingId = in_array($q['building'] ?? null, array_column($buildings, 'building_ID'), true) ? $q['building'] : '';

    $roomOpt = rows("SELECT room_ID FROM Room WHERE room_Type IN ('Lecture', 'Lab') ORDER BY room_ID");
    $roomId = in_array($q['room'] ?? null, array_column($roomOpt, 'room_ID'), true) ? $q['room'] : '';

    $filters['filters'] = array_merge($filters['filters'], [
        ['name' => 'course', 'label' => 'Course', 'value' => $courseId,
            'options' => array_merge([['', 'All courses']], array_map(fn ($c) => [$c['course_ID'], $c['course_ID']], $courseOpt))],
        ['name' => 'faculty', 'label' => 'Faculty', 'value' => $facId,
            'options' => array_merge([['', 'All faculty']], array_map(fn ($f) => [$f['faculty_ID'], $f['name']], $facOpt))],
        ['name' => 'day', 'label' => 'Day', 'value' => $day,
            'options' => [['', 'Any day'], ['M', 'Monday'], ['T', 'Tuesday'], ['W', 'Wednesday'], ['R', 'Thursday'], ['F', 'Friday']]],
        ['name' => 'period', 'label' => 'Period', 'value' => $periodId,
            'options' => [['', 'Any period'], ...array_map(fn ($p) => [(string) $p['period_ID'], $p['label']], $periods)]],
        ['name' => 'building', 'label' => 'Building', 'value' => $buildingId,
            'options' => [['', 'All buildings'], ...array_map(fn ($b) => [$b['building_ID'], $b['building_Name']], $buildings)]],
        ['name' => 'room', 'label' => 'Room', 'value' => $roomId,
            'options' => array_merge([['', 'All rooms']], array_map(fn ($r) => [$r['room_ID'], $r['room_ID']], $roomOpt))],
    ]);

    $hasFilters = $deptId !== '' || $courseId !== '' || $facId !== '' || $day !== '' ||
        $periodId !== '' || $buildingId !== '' || $roomId !== '';
    $filters['clearParams'] = ['semester' => $semester];
    $filters['clearDisabled'] = !$hasFilters;

    // Require all meeting filters to match the same lecture or the same linked lab.
    $lecture = $lab = $meetingParams = [];
    foreach ([
        [$day, 'EXISTS (SELECT 1 FROM Time_Slot_Day d WHERE d.time_Slot_ID = cs.time_Slot_ID AND d.day_ID = ?)',
            'EXISTS (SELECT 1 FROM Time_Slot_Day d WHERE d.time_Slot_ID = csl.time_Slot_ID AND d.day_ID = ?)'],
        [$periodId, 'p.period_ID = ?', 'lp.period_ID = ?'],
        [$buildingId, 'r.building_ID = ?', 'lr.building_ID = ?'],
        [$roomId, 'cs.room_ID = ?', 'csl.lab_ID = ?'],
    ] as [$value, $lectureCondition, $labCondition]) {
        if ($value === '') continue;
        $lecture[] = $lectureCondition;
        $lab[] = $labCondition;
        $meetingParams[] = $value;
    }
    $meetingFilter = $meetingParams
        ? ' AND ((' . implode(' AND ', $lecture) . ') OR (csl.CRN IS NOT NULL AND ' . implode(' AND ', $lab) . '))'
        : '';
    $sections = table('Course sections', 'SELECT ' . SCHEDULE_COLUMNS . ', ' . INSTRUCTOR . ', ' . TIME_ROOM . ', ' . LAB_COLUMNS . ', ' . SEATS . '
          FROM Course_Section cs ' . SECTION_JOINS . ' ' . LAB_JOINS . "
          WHERE cs.semester_ID = ? AND (? = '' OR c.dept_ID = ?)
            AND (? = '' OR cs.course_ID = ?) AND (? = '' OR cs.faculty_ID = ?)
          $meetingFilter ORDER BY cs.course_ID, cs.section_No",
        [$semester, $deptId, $deptId, $courseId, $courseId, $facId, $facId, ...$meetingParams, ...$meetingParams]);
    if ($hasFilters) $sections['emptyText'] = 'No course sections match these filters.';
    return [$filters, $sections];
}

function viewMasterSchedule(array $u, array $q): array
{
    return ['title' => 'Semester master schedule', 'blocks' => masterSchedule($q)];
}

function viewCatalog(array $u, array $q): array
{
    $depts = departments();
    $deptId = in_array($q['dept'] ?? null, array_column($depts, 'dept_ID'), true) ? $q['dept'] : $depts[0]['dept_ID'];
    $cur = currentSemester();
    return ['title' => 'Course catalog', 'blocks' => [
        table('University departments', "SELECT d.dept_Name AS Department, CONCAT(u.first_Name, ' ', u.last_Name) AS Chair,
            CONCAT(b.building_Name, ' ', r.room_No) AS Office, d.phone_No AS Phone, d.email AS Email,
            (SELECT COUNT(*) FROM Course c WHERE c.dept_ID = d.dept_ID) AS Courses
          FROM Department d LEFT JOIN User u ON u.user_ID = d.chair_ID LEFT JOIN Room r ON r.room_ID = d.office_ID
          LEFT JOIN Building b ON b.building_ID = r.building_ID ORDER BY d.dept_Name"),
        ['type' => 'filters', 'filters' => [['name' => 'dept', 'label' => 'Department', 'value' => $deptId,
            'options' => array_map(fn ($d) => [$d['dept_ID'], $d['dept_Name']], $depts)]]],
        table('Courses in this department', "SELECT c.course_ID AS Course, c.course_Name AS Title, c.course_Credits AS Credits, c.course_Type AS Type, " . COURSE_LEVEL . " AS Level,
            COALESCE((SELECT GROUP_CONCAT(CONCAT(cp.prerequisite_Course_ID, ' (min ', cp.min_Grade_Req, ')') SEPARATOR ', ')
              FROM Course_Prerequisite cp WHERE cp.course_ID = c.course_ID), '—') AS Prerequisites
          FROM Course c WHERE c.dept_ID = ? ORDER BY c.course_ID", [$deptId]),
        table("{$cur['name']} sections offered", 'SELECT ' . SECTION_COLUMNS . ', ' . INSTRUCTOR . ', ' . TIME_ROOM . ', ' . SEATS . '
          FROM Course_Section cs ' . SECTION_JOINS . "
          WHERE cs.semester_ID = ? AND c.dept_ID = ? " . ORDER_BY_TIME, [$cur['id'], $deptId],
            'Who is teaching each section this semester, and when and where it meets.'),
        table('Majors and minors', "SELECT 'Major' AS Type, m.major_Name AS Program,
            (SELECT GROUP_CONCAT(r.course_ID ORDER BY r.course_ID SEPARATOR ', ') FROM Major_Course_Requirement r WHERE r.major_ID = m.major_ID) AS `Required courses`
          FROM Major m WHERE m.dept_ID = ?
          UNION ALL SELECT 'Minor', n.minor_Name,
            (SELECT GROUP_CONCAT(r.course_ID ORDER BY r.course_ID SEPARATOR ', ') FROM Minor_Course_Requirement r WHERE r.minor_ID = n.minor_ID)
          FROM Minor n WHERE n.dept_ID = ?", [$deptId, $deptId]),
    ]];
}

// Majors and minors offered (S-R14, S-R16) and the course requirements of a selected one (S-R15, S-R17).
function viewPrograms(array $u, array $q): array
{
    $majors = rows("SELECT m.major_ID, m.major_Name, d.dept_Name,
        (SELECT c.course_Type FROM Major_Course_Requirement r JOIN Course c ON c.course_ID = r.course_ID WHERE r.major_ID = m.major_ID LIMIT 1) AS level,
        (SELECT COUNT(*) FROM Major_Course_Requirement r WHERE r.major_ID = m.major_ID) AS n
      FROM Major m JOIN Department d ON d.dept_ID = m.dept_ID ORDER BY d.dept_Name, level DESC");
    $minors = rows('SELECT n.minor_ID, n.minor_Name, d.dept_Name, (SELECT COUNT(*) FROM Minor_Course_Requirement r WHERE r.minor_ID = n.minor_ID) AS n
      FROM Minor n JOIN Department d ON d.dept_ID = n.dept_ID ORDER BY d.dept_Name');
    $options = [...array_map(fn ($m) => ["major:{$m['major_ID']}", "Major: {$m['major_Name']}"], $majors),
        ...array_map(fn ($n) => ["minor:{$n['minor_ID']}", "Minor: {$n['minor_Name']}"], $minors)];
    $pick = in_array($q['program'] ?? null, array_column($options, 0), true) ? $q['program'] : $options[0][0];
    [$kind, $id] = explode(':', $pick);
    $name = substr(array_values(array_filter($options, fn ($o) => $o[0] === $pick))[0][1], 7);
    $table = $kind === 'major' ? 'Major_Course_Requirement' : 'Minor_Course_Requirement';
    return ['title' => 'Majors & minors', 'blocks' => [
        ['type' => 'table', 'title' => 'Majors offered', 'note' => null, 'columns' => ['Major', 'Department', 'Level', 'Required courses'],
            'rows' => array_map(fn ($m) => [$m['major_Name'], $m['dept_Name'], $m['level'], $m['n']], $majors)],
        ['type' => 'table', 'title' => 'Minors offered', 'note' => null, 'columns' => ['Minor', 'Department', 'Required courses'],
            'rows' => array_map(fn ($n) => [$n['minor_Name'], $n['dept_Name'], $n['n']], $minors)],
        ['type' => 'filters', 'filters' => [['name' => 'program', 'label' => 'Show requirements for', 'value' => $pick, 'options' => $options]]],
        table("Course requirements: $name", "SELECT c.course_ID AS Course, c.course_Name AS Title, c.course_Credits AS Credits,
            r.min_Grade_Req AS `Minimum grade`,
            COALESCE((SELECT GROUP_CONCAT(cp.prerequisite_Course_ID SEPARATOR ', ') FROM Course_Prerequisite cp WHERE cp.course_ID = c.course_ID), '—') AS Prerequisites
          FROM $table r JOIN Course c ON c.course_ID = r.course_ID WHERE r.{$kind}_ID = ? ORDER BY c.course_ID", [$id]),
    ]];
}

// Prerequisite search (S-R19): find a course by its ID or part of its title.
function viewPrereqSearch(array $u, array $q): array
{
    $term = trim((string) ($q['course'] ?? ''));
    $blocks = [['type' => 'form', 'title' => 'Search for a course', 'method' => 'view', 'submit' => 'Search', 'fields' => [
        ['name' => 'course', 'label' => 'Course ID or title', 'value' => $term, 'placeholder' => 'For example CS455 or Calculus']]]];
    if ($term === '') return ['title' => 'Prerequisite search', 'subtitle' => 'See which courses you must pass first, and the minimum grade.', 'blocks' => $blocks];

    $id = strtoupper(preg_replace('/\s+/', '', $term));
    $courses = rows('SELECT course_ID, course_Name FROM Course WHERE course_ID = ? OR course_Name LIKE ? ORDER BY course_ID',
        [$id, '%' . addcslashes($term, '%_\\') . '%']);
    if (!$courses) {
        $blocks[] = ['type' => 'message', 'ok' => false, 'heading' => 'No result', 'message' => "No course matches \"$term\". Check the course ID, for example CS455."];
    } else {
        $ids = array_column($courses, 'course_ID');
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        $result = table('Prerequisites', "SELECT cp.course_ID AS Course, c.course_Name AS Title, cp.prerequisite_Course_ID AS Prerequisite,
            p.course_Name AS `Prerequisite title`, cp.min_Grade_Req AS `Minimum grade`
          FROM Course_Prerequisite cp JOIN Course c ON c.course_ID = cp.course_ID JOIN Course p ON p.course_ID = cp.prerequisite_Course_ID
          WHERE cp.course_ID IN ($marks) ORDER BY cp.course_ID, cp.prerequisite_Course_ID", $ids);
        if (!$result['rows']) {
            $list = implode(', ', array_map(fn ($c) => "{$c['course_ID']} {$c['course_Name']}", array_slice($courses, 0, 5)));
            $blocks[] = ['type' => 'message', 'ok' => false, 'heading' => 'No result', 'message' => "No prerequisite record was found: $list " . (count($courses) === 1 ? 'has' : 'have') . ' no prerequisites.'];
        } else {
            $without = array_diff($ids, array_column($result['rows'], 0));
            if ($without) $result['note'] = 'Also matched, with no prerequisites: ' . implode(', ', $without) . '.';
            $blocks[] = $result;
        }
    }
    return ['title' => 'Prerequisite search', 'subtitle' => 'See which courses you must pass first, and the minimum grade.', 'blocks' => $blocks];
}

// Admin-only lookup inside the existing account view. Uses the shared read-only form/table renderer.
function adminStudentAccountBlocks(array $me, array $q): array
{
    if (($me['role'] ?? null) !== 'Admin') return [];

    $raw = $q['student'] ?? '';
    $term = is_string($raw) ? trim($raw) : '';
    $blocks = [[
        'type' => 'form', 'title' => 'Student account lookup', 'method' => 'view', 'submit' => 'View student',
        'fields' => [['name' => 'student', 'label' => 'Student ID or campus email', 'value' => $term,
            'placeholder' => '100001 or student@campus.edu']],
        'note' => 'Read-only student information for administrators. Your account settings above apply only to you.',
    ]];
    if ($raw === '') return $blocks;
    if (!is_string($raw) || $term === '' || strlen($term) > 254
        || (ctype_digit($term) && filter_var($term, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]) === false)) {
        $blocks[] = ['type' => 'message', 'ok' => false, 'heading' => 'Check the student lookup',
            'message' => 'Enter a valid student ID or campus email.'];
        return $blocks;
    }

    // Both identifiers are bound parameters. Only the trusted column fragment varies.
    $column = ctype_digit($term) ? 's.student_ID' : 'l.user_Email';
    $student = one("SELECT s.student_ID, s.student_Type, s.student_Year,
        u.first_Name, u.middle_Name, u.last_Name, l.user_Email,
        ug.undergraduate_Student_Type AS undergraduate_status,
        g.graduate_Student_Type AS graduate_status,
        ah.hold_ID AS academic_definition, ash.hold_ID AS academic_hold, ash.hold_Date AS academic_date,
        dh.hold_ID AS disciplinary_definition, dsh.hold_ID AS disciplinary_hold, dsh.hold_Date AS disciplinary_date
      FROM Student s
      JOIN User u ON u.user_ID = s.student_ID
      LEFT JOIN Login l ON l.user_ID = s.student_ID
      LEFT JOIN Undergraduate_Student ug ON ug.student_ID = s.student_ID AND s.student_Type = 'Undergraduate'
      LEFT JOIN Graduate_Student g ON g.student_ID = s.student_ID AND s.student_Type = 'Graduate'
      LEFT JOIN Hold ah ON ah.hold_Type = 'Academic'
      LEFT JOIN Student_Hold ash ON ash.student_ID = s.student_ID AND ash.hold_ID = ah.hold_ID
      LEFT JOIN Hold dh ON dh.hold_Type = 'Disciplinary'
      LEFT JOIN Student_Hold dsh ON dsh.student_ID = s.student_ID AND dsh.hold_ID = dh.hold_ID
      WHERE $column = ?", [ctype_digit($term) ? (int) $term : $term]);
    if (!$student) {
        $blocks[] = ['type' => 'message', 'ok' => false, 'heading' => 'Student not found',
            'message' => 'No student account matches that ID or campus email.'];
        return $blocks;
    }

    $status = match ($student['student_Type']) {
        'Undergraduate' => $student['undergraduate_status'],
        'Graduate' => $student['graduate_status'],
        default => null,
    };
    $status = in_array($status, ['Full-time', 'Part-time'], true) ? $status : 'Unknown / not on file';
    $earned = studentEarnedCredits((int) $student['student_ID']);
    $year = $student['student_Type'] === 'Undergraduate' ? undergraduateClassYear($earned) : $student['student_Year'];
    $hold = static function (string $kind) use ($student): string {
        if ($student[$kind . '_definition'] === null) return 'Unknown (hold type unavailable)';
        return $student[$kind . '_hold'] === null ? 'No record on file' : 'Yes (record on file)';
    };
    $blocks[] = [
        'type' => 'table', 'title' => 'Student Account Information',
        'note' => 'Enrollment status comes from the student subtype record, not enrolled credits. Hold indicators report linked records only. The database has no resolved flag or end date, so current active/resolved status cannot be established separately.',
        'columns' => ['Field', 'Value'],
        'rows' => [
            ['Student ID', $student['student_ID']],
            ['Student name', trim(implode(' ', array_filter([$student['first_Name'], $student['middle_Name'], $student['last_Name']], static fn ($part) => $part !== null && $part !== '')))],
            ['Campus email', $student['user_Email'] ?? 'Not on file'],
            ['Student type', $student['student_Type']],
            ['Student year', $year],
            ['Earned credits (provisional)', $earned],
            ['Enrollment status', $status],
            ['Academic Hold', $hold('academic')],
            ['Academic Hold placed on', $student['academic_date'] !== null ? shortDate($student['academic_date']) : '—'],
            ['Disciplinary Hold', $hold('disciplinary')],
            ['Disciplinary Hold placed on', $student['disciplinary_date'] !== null ? shortDate($student['disciplinary_date']) : '—'],
        ],
    ];
    // Read-only transcript of the student found above (never the signed-in administrator), the same blocks
    // the Student portal shows. The button reloads this lookup by the student's ID with the transcript open or closed.
    $id = (int) $student['student_ID'];
    $open = ($q['transcript'] ?? '') === '1';
    $name = trim(implode(' ', array_filter([$student['first_Name'], $student['last_Name']], static fn ($part) => $part !== null && $part !== '')));
    $blocks[] = ['type' => 'form', 'title' => 'Academic transcript', 'method' => 'view', 'submit' => $open ? 'Hide Transcript' : 'View Transcript',
        'fields' => [['name' => 'student', 'label' => '', 'type' => 'hidden', 'value' => (string) $id],
            ['name' => 'transcript', 'label' => '', 'type' => 'hidden', 'value' => $open ? '' : '1']],
        'note' => 'Read-only. Every recorded course attempt, in semester order, as the student sees it on the Transcript page.'];
    if ($open) array_push($blocks, ...transcriptBlocks($id, " — $name ($id)"));
    return $blocks;
}

// The signed-in user's own account: address (S-R20) and password (S-R21). The ID and email can't be changed (S-F14, S-F15).
function viewAccount(array $me, array $q): array
{
    $u = one('SELECT u.*, l.user_Email FROM User u JOIN Login l ON l.user_ID = u.user_ID WHERE u.user_ID = ?', [$me['id']]);
    return ['title' => 'My account', 'subtitle' => 'Your ID and campus email cannot be changed.', 'blocks' => [
        stats([['Name', trim("{$u['first_Name']} " . ($u['middle_Name'] ? "{$u['middle_Name']} " : '') . $u['last_Name'])],
            ['ID', $u['user_ID']], ['Campus email', $u['user_Email']],
            ['Address', $u['street'] ? "{$u['street']}, {$u['city']}, {$u['state']} {$u['zip_Code']}" : 'Not on file']]),
        ['type' => 'form', 'title' => 'Update address', 'endpoint' => 'update-address', 'submit' => 'Save address', 'fields' => [
            ['name' => 'street', 'label' => 'Street', 'value' => $u['street'] ?? ''],
            ['name' => 'city', 'label' => 'City', 'value' => $u['city'] ?? ''],
            ['name' => 'state', 'label' => 'State (2 letters)', 'value' => $u['state'] ?? ''],
            ['name' => 'zip_Code', 'label' => 'ZIP code', 'value' => $u['zip_Code'] ?? ''],
        ]],
        ...passwordChangeBlocks($me['id']),
        ...adminStudentAccountBlocks($me, $q),
    ]];
}

// Changing your own password takes three steps: current password, then the emailed code, then the new
// password. Which step shows depends on what this browser has done so far (kept in the session).
function passwordChangeBlocks(int $userId): array
{
    if (!function_exists('demoRecoveryEnabled') || !demoRecoveryEnabled()) {
        return [['type' => 'message', 'ok' => false, 'heading' => 'Password recovery delivery unavailable',
            'message' => 'Contact your administrator. Secure external delivery is not configured; the local-demo inbox is disabled.']];
    }
    $pending = one('SELECT reset_ID FROM Password_Reset WHERE user_ID = ? AND purpose = \'Change\' AND used_At IS NULL
      AND expires_At > NOW() AND attempts < ' . RESET_MAX_TRIES . ' ORDER BY reset_ID DESC LIMIT 1', [$userId]);
    $mine = ($_SESSION['reset_user'] ?? null) === $userId;
    $request = ['type' => 'form', 'title' => $pending && $mine ? 'Send a new code' : 'Change password', 'endpoint' => 'request-password-change',
        'submit' => 'Create local demo code', 'fields' => [['name' => 'current', 'label' => 'Current password', 'type' => 'password', 'value' => '']],
        'note' => 'Local development only: a 6-digit code appears in your authenticated Inbox for 15 minutes. No real email is sent.'];
    if ($pending && $mine && ($_SESSION['reset_verified'] ?? null) === (int) $pending['reset_ID']) {
        return [['type' => 'form', 'title' => 'Choose a new password', 'endpoint' => 'complete-password-change', 'submit' => 'Save new password', 'fields' => [
            ['name' => 'password', 'label' => 'New password', 'type' => 'password', 'value' => ''],
            ['name' => 'confirm', 'label' => 'Confirm new password', 'type' => 'password', 'value' => ''],
        ], 'note' => 'At least 8 characters, with a letter and a number.']];
    }
    if ($pending && $mine) {
        return [['type' => 'form', 'title' => 'Enter your code', 'endpoint' => 'verify-password-code', 'submit' => 'Check code', 'fields' => [
            ['name' => 'code', 'label' => '6-digit code from your Inbox', 'value' => '', 'placeholder' => '123456'],
        ], 'note' => 'Open Inbox in the menu to find the email "Your Campus Connect verification code".'], $request];
    }
    return [$request];
}

// Campus mail: every email the system sent this user (newest first). Opening it marks them read.
function viewInbox(array $u, array $q): array
{
    $messages = inbox($u['id']);
    run('UPDATE Email_Message SET read_At = NOW() WHERE user_ID = ? AND read_At IS NULL', [$u['id']]);
    return ['title' => 'Inbox', 'subtitle' => "Campus mail for {$u['email']}. In this project, emails are kept here instead of being delivered.",
        'blocks' => [['type' => 'mail', 'messages' => $messages]]];
}

// Admin: send a user a password-reset email (A-R6). The admin never sees or sets the new password.
// A direct, no-email alternative to the code-based reset below: the admin types a new password
// themselves and it applies right away. Shown regardless of whether campus-mail/real email
// delivery is configured or working, since that's exactly the situation it's meant to cover.
function directSetPasswordForm(bool $canUpdate): array
{
    return ['type' => 'form', 'title' => 'Set a temporary password', 'endpoint' => 'admin-set-password', 'disabled' => !$canUpdate,
        'submit' => 'Set password', 'note' => $canUpdate
            ? 'Applies immediately -- no email or code involved. Give the password to the student directly, and have them change it after signing in.'
            : READ_ONLY_NOTICE,
        'fields' => [
            ['name' => 'login', 'label' => 'User email or ID', 'value' => '', 'placeholder' => 'student@campus.edu or 100001'],
            ['name' => 'password', 'label' => 'New password', 'type' => 'password', 'value' => ''],
            ['name' => 'confirm', 'label' => 'Confirm password', 'type' => 'password', 'value' => ''],
        ]];
}

function viewResetPassword(array $u, array $q): array
{
    $canUpdate = adminCanUpdate((int) $u['id']);
    if (!$canUpdate) {
        return ['title' => 'Reset a password', 'subtitle' => READ_ONLY_NOTICE, 'blocks' => [directSetPasswordForm(false), recentResetsTable()]];
    }
    if (!function_exists('demoRecoveryEnabled') || !demoRecoveryEnabled()) {
        return ['title' => 'Reset a password', 'blocks' => array_merge([directSetPasswordForm(true)], passwordChangeBlocks((int) $u['id']))];
    }
    $level = one('SELECT security_Level FROM Admin WHERE admin_ID = ?', [$u['id']])['security_Level'];
    return ['title' => 'Reset a password', 'subtitle' => $level === 'Read-Write'
            ? 'Local development only: a code and link appear in the owner’s authenticated Inbox; no real email is sent.'
            : 'You are a Read-Only admin, so sending a reset will be refused.', 'blocks' => [
        directSetPasswordForm(true),
        ['type' => 'form', 'title' => 'Send a password reset', 'endpoint' => 'send-password-reset', 'submit' => 'Create local demo reset', 'fields' => [
            ['name' => 'login', 'label' => 'User email or ID', 'value' => '', 'placeholder' => 'student@campus.edu or 100001'],
        ], 'note' => 'The code and link work for 15 minutes. The reset is recorded in the audit log.'],
        recentResetsTable(),
    ]];
}

function recentResetsTable(): array
{
    return table('Recent password resets', "SELECT CONCAT(u.first_Name, ' ', u.last_Name, ' (', r.user_ID, ')') AS User,
        CASE r.purpose WHEN 'Forgot' THEN 'Forgot password' WHEN 'Change' THEN 'Changed own password' ELSE 'Sent by admin' END AS Reason,
        COALESCE(CONCAT(au.first_Name, ' ', au.last_Name), '—') AS `Sent by`,
        DATE_FORMAT(r.created_At, '%b %e, %Y %l:%i %p') AS Sent,
        CASE WHEN r.used_At IS NOT NULL THEN 'Password changed' WHEN r.expires_At <= NOW() THEN 'Expired' ELSE 'Waiting for the user' END AS Status
      FROM Password_Reset r JOIN User u ON u.user_ID = r.user_ID LEFT JOIN User au ON au.user_ID = r.requested_By
      ORDER BY r.reset_ID DESC LIMIT 15");
}

// Create a user (A-R5). The fields depend on the type of user, so choosing a type reloads the form.
function viewCreateUser(array $u, array $q): array
{
    $roles = [['Student', 'Student'], ['Faculty', 'Faculty'], ['Admin', 'Admin'], ['StatDept', 'Stat-Dept member']];
    $role = in_array($q['role'] ?? null, array_column($roles, 0), true) ? $q['role'] : 'Student';
    $level = one('SELECT security_Level FROM Admin WHERE admin_ID = ?', [$u['id']])['security_Level'];
    $fields = [
        ['name' => 'role', 'label' => 'Type of user', 'value' => $role, 'options' => $roles, 'reload' => 'role'],
        ['name' => 'first_Name', 'label' => 'First name', 'value' => ''],
        ['name' => 'middle_Name', 'label' => 'Middle name (optional)', 'value' => ''],
        ['name' => 'last_Name', 'label' => 'Last name', 'value' => ''],
        ['name' => 'gender', 'label' => 'Gender', 'value' => '', 'options' => [['', 'Choose…'], ['Female', 'Female'], ['Male', 'Male'], ['Other', 'Other']]],
        ['name' => 'DOB', 'label' => 'Date of birth', 'type' => 'date', 'value' => ''],
    ];
    $load = ['name' => 'load', 'label' => 'Status', 'value' => 'Full-time', 'options' => [['Full-time', 'Full-time'], ['Part-time', 'Part-time']]];
    if ($role === 'Student') {
        $majors = rows("SELECT m.major_ID, m.major_Name, (SELECT c.course_Type FROM Major_Course_Requirement r JOIN Course c ON c.course_ID = r.course_ID
            WHERE r.major_ID = m.major_ID LIMIT 1) AS level FROM Major m ORDER BY level DESC, m.major_Name");
        $fields[] = ['name' => 'level', 'label' => 'Level', 'value' => 'Undergraduate', 'options' => [['Undergraduate', 'Undergraduate'], ['Graduate', 'Graduate']]];
        $fields[] = $load;
        $fields[] = ['name' => 'major_ID', 'label' => 'Major', 'value' => '', 'options' => array_merge([['', 'Choose…']],
            array_map(fn ($m) => [$m['major_ID'], "{$m['major_Name']} ({$m['level']})"], $majors))];
    } elseif ($role === 'Faculty') {
        $deptOptions = array_map(fn ($d) => [$d['dept_ID'], $d['dept_Name']], departments());
        $fields[] = ['name' => 'dept_ID', 'label' => 'Main department', 'value' => '', 'options' => array_merge([['', 'Choose…']], $deptOptions)];
        // Optional extra departments (full-time faculty can belong to up to 3; part-time to 1).
        $fields[] = ['name' => 'dept_ID_2', 'label' => 'Second department (optional)', 'value' => '', 'options' => array_merge([['', 'None']], $deptOptions)];
        $fields[] = ['name' => 'dept_ID_3', 'label' => 'Third department (optional)', 'value' => '', 'options' => array_merge([['', 'None']], $deptOptions)];
        $fields[] = $load;
        $fields[] = ['name' => 'rank', 'label' => 'Rank', 'value' => 'Assistant Professor', 'options' => array_map(fn ($r) => [$r, $r], FACULTY_RANKS)];
        $fields[] = ['name' => 'specialty', 'label' => 'Specialty (optional)', 'value' => ''];
    } elseif ($role === 'Admin') {
        $fields[] = ['name' => 'security_Level', 'label' => 'Security level', 'value' => 'Read-Only',
            'options' => [['Read-Only', 'Read-Only (view only)'], ['Read-Write', 'Read-Write (view and update)']]];
    }
    array_push($fields,
        ['name' => 'street', 'label' => 'Street (optional)', 'value' => ''],
        ['name' => 'city', 'label' => 'City (optional)', 'value' => ''],
        ['name' => 'state', 'label' => 'State (optional)', 'value' => ''],
        ['name' => 'zip_Code', 'label' => 'ZIP code (optional)', 'value' => ''],
        ['name' => 'password', 'label' => 'Starting password', 'type' => 'password', 'value' => ''],
        ['name' => 'confirm', 'label' => 'Confirm password', 'type' => 'password', 'value' => '']);
    $created = table('Accounts created by admins', "SELECT l.user_ID AS ID, CONCAT(uu.first_Name, ' ', uu.last_Name) AS Name,
            IF(uu.user_Type = 'StatDept', 'Stat-Dept', uu.user_Type) AS Type,
            lg.user_Email AS Email, CONCAT(au.first_Name, ' ', au.last_Name) AS `Created by`, DATE_FORMAT(l.date_Time, '%b %e, %Y %l:%i %p') AS `Created on`
          FROM Audit_Log l JOIN User uu ON uu.user_ID = l.user_ID JOIN User au ON au.user_ID = l.admin_ID JOIN Login lg ON lg.user_ID = l.user_ID
          WHERE l.action_Type = 'Create' ORDER BY l.date_Time DESC, l.log_ID DESC LIMIT 10");
    if ($level !== 'Read-Write') return ['title' => 'Create a user', 'subtitle' => READ_ONLY_NOTICE, 'blocks' => [$created]];
    return ['title' => 'Create a user', 'subtitle' => 'The new user gets an ID and a campus email to sign in with.', 'blocks' => [
        ['type' => 'form', 'title' => 'New user', 'endpoint' => 'create-user', 'submit' => 'Create user', 'fields' => $fields,
            'note' => 'The password needs at least 8 characters, with a letter and a number.'
                . ($role === 'Faculty' ? ' Full-time faculty can belong to up to 3 departments; part-time faculty to 1. Time is split 100%, 75/25 or 60/20/20, with the most on the main department.' : '')],
        $created,
    ]];
}

// Every page: id => [sidebar label, roles allowed, function that builds it]. The order is the sidebar order.
const VIEWS = [
    'overview' => ['Overview', ['Student'], 'viewOverview'],
    'schedule' => ['My schedule', ['Student'], 'viewSchedule'],
    'register' => ['Register', ['Student'], 'viewRegister'],
    'grades' => ['Grades', ['Student'], 'viewGrades'],
    'attendance' => ['Attendance', ['Student'], 'viewStudentAttendance'],
    'transcript' => ['Transcript', ['Student'], 'viewTranscript'],
    'degree-audit' => ['Degree audit', ['Student'], 'viewDegreeAudit'],
    'holds-advisors' => ['Holds & advisors', ['Student'], 'viewHoldsAdvisors'],
    'my-programs' => ['My majors & minors', ['Student'], 'viewMyPrograms'],
    'teaching' => ['My teaching', ['Faculty'], 'viewTeaching'],
    'attendance-records' => ['Attendance records', ['Faculty'], 'viewFacultyAttendance'],
    'advisees' => ['Advisees', ['Faculty'], 'viewAdvisees'],
    'admin-overview' => ['Overview', ['Admin'], 'viewAdminOverview'],
    'create-user' => ['Create user', ['Admin'], 'viewCreateUser'],
    'reset-password' => ['Reset a password', ['Admin'], 'viewResetPassword'],
    'create-course' => ['Create course', ['Admin'], 'viewCreateCourse'],
    'edit-course' => ['Edit a course', ['Admin'], 'viewEditCourse'],
    'create-section' => ['Create section', ['Admin'], 'viewCreateSection'],
    'manage-departments' => ['Manage departments', ['Admin'], 'viewManageDepartments'],
    'manage-programs' => ['Edit majors & minors', ['Admin'], 'viewManagePrograms'],
    'faculty-departments' => ['Faculty departments', ['Admin'], 'viewFacultyDepartments'],
    'buildings-rooms' => ['Buildings & rooms', ['Admin'], 'viewBuildingsRooms'],
    'edit-section' => ['Edit a section', ['Admin'], 'viewEditSection'],
    'cancel-sections' => ['Cancel a section', ['Admin'], 'viewCancelSections'],
    'admin-register' => ['Register a student', ['Admin'], 'viewAdminRegister'],
    'holds' => ['Student holds', ['Admin'], 'viewHolds'],
    'recovery-emails' => ['Recovery email requests', ['Admin'], 'viewRecoveryEmailRequests'],
    'faculty-roster' => ['Faculty workload', ['Admin'], 'viewFacultyRoster'],
    'update-user-info' => ['Update user info', ['Admin'], 'viewUpdateUserInfo'],
    'student-records' => ['Student records', ['Admin'], 'viewStudentRecords'],
    'program-requests' => ['Major & minor requests', ['Admin'], 'viewProgramRequests'],
    'room-availability' => ['Room availability', ['Admin'], 'viewRoomAvailability'],
    'audit' => ['Audit log', ['Admin'], 'viewAudit'],
    'stats' => ['Institutional Overview', ['StatDept'], 'viewIROverview'],
    'student-enrollment' => ['Student Enrollment', ['StatDept'], 'viewIRStudents'],
    'course-analytics' => ['Course Analytics', ['StatDept'], 'viewIRCourses'],
    'academic-outcomes' => ['Academic Outcomes', ['StatDept'], 'viewIROutcomes'],
    'ir-progression' => ['Progression & Retention', ['StatDept'], 'viewIRProgression'],
    'ir-faculty' => ['Faculty & Departments', ['StatDept'], 'viewIRFaculty'],
    'ir-reports' => ['Reports', ['StatDept'], 'viewIRReports'],
    'academic-reference' => ['Academic Reference', ['StatDept'], 'viewIRReference'],
    'enrollment-counts' => ['Enrollment Counts', ['StatDept'], 'viewIREnrollmentCounts'],
    'master-schedule' => ['Master schedule', ['Faculty', 'Admin', 'Student'], 'viewMasterSchedule'],
    'catalog' => ['Course catalog', ['Student', 'Faculty', 'Admin', 'StatDept'], 'viewCatalog'],
    'programs' => ['Majors & minors', ['Student', 'Faculty', 'Admin', 'StatDept'], 'viewPrograms'],
    'prereq-search' => ['Prerequisite search', ['Student', 'Faculty', 'Admin', 'StatDept'], 'viewPrereqSearch'],
    'inbox' => ['Inbox', ['Student', 'Faculty', 'Admin', 'StatDept'], 'viewInbox'],
    'account' => ['My account', ['Student', 'Faculty', 'Admin', 'StatDept'], 'viewAccount'],
];

function viewsFor(string $role): array
{
    if ($role === 'StatDept') return [
        ['id'=>'stats','label'=>'Institutional Overview'],
        ['id'=>'student-enrollment','label'=>'Student Enrollment'],
        ['id'=>'course-analytics','label'=>'Course Analytics'],
        ['id'=>'academic-outcomes','label'=>'Academic Outcomes'],
        ['id'=>'ir-faculty','label'=>'Faculty & Departments'],
        ['id'=>'ir-reports','label'=>'Institutional Reports'],
        ['id'=>'catalog','label'=>'Course Catalog'],
        ['id'=>'programs','label'=>'Majors & Minors'],
        ['id'=>'inbox','label'=>'Inbox'],
        ['id'=>'account','label'=>'My Account'],
    ];
    $list = [];
    foreach (VIEWS as $id => [$label, $roles]) if (in_array($role, $roles, true)) $list[] = ['id' => $id, 'label' => $label];
    return $list;
}

function buildView(array $user, string $id, array $query): ?array
{
    $view = VIEWS[$id] ?? null;
    if (!$view || !in_array($user['role'], $view[1], true)) return null;
    $page = $view[2]($user, $query);
    if ($user['role'] === 'StatDept') {
        $labels = array_column(viewsFor('StatDept'), 'label', 'id');
        if (isset($labels[$id])) $page['title'] = $labels[$id];
    }
    return $page;
}
