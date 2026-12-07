<?php
// Past attendance (read only). Faculty see the students in the sections they teach (F-R10, F-R11);
// a student sees only their own record (S-F18). Attendance is still recorded on My teaching, during class.
declare(strict_types=1);

const ATTENDANCE_DATE = "DATE_FORMAT(a.attendance_Date, '%a %b %e, %Y')";

// The semesters a list of sections belongs to, oldest first, with the current semester (or the latest) chosen
// by default. Returns [chosen semester_ID, options].
function attendanceSemesters(array $semesterIds, mixed $requested): array
{
    $terms = $semesterIds ? rows('SELECT semester_ID, semester_Name FROM Semester WHERE semester_ID IN ('
        . implode(',', array_fill(0, count($semesterIds), '?')) . ') ORDER BY start_Date', array_values($semesterIds)) : [];
    $ids = array_column($terms, 'semester_ID');
    $current = currentSemester()['id'] ?? null;
    $chosen = in_array($requested, $ids, true) ? $requested : (in_array($current, $ids, true) ? $current : (end($ids) ?: ''));
    return [$chosen, array_map(fn ($t) => [$t['semester_ID'], $t['semester_Name']], $terms)];
}

function viewFacultyAttendance(array $u, array $q): array
{
    $facultyId = (int) $u['id'];
    $taught = rows('SELECT cs.CRN, cs.course_ID, cs.section_No, cs.semester_ID, c.course_Name
      FROM Course_Section cs JOIN Course c ON c.course_ID = cs.course_ID WHERE cs.faculty_ID = ? ORDER BY cs.course_ID, cs.section_No', [$facultyId]);
    [$semester, $semesterOptions] = attendanceSemesters(array_unique(array_column($taught, 'semester_ID')), $q['semester'] ?? null);
    $sections = array_values(array_filter($taught, fn ($s) => $s['semester_ID'] === $semester));
    $crns = array_map(fn ($s) => (string) $s['CRN'], $sections);
    $crn = in_array((string) ($q['crn'] ?? ''), $crns, true) ? (string) $q['crn'] : ($crns[0] ?? '');
    $roster = $crn === '' ? [] : rows("SELECT u.user_ID, CONCAT(u.first_Name, ' ', u.last_Name) AS name FROM Enrollment e
      JOIN User u ON u.user_ID = e.student_ID WHERE e.CRN = ? ORDER BY u.last_Name, u.first_Name", [$crn]);
    $student = in_array((string) ($q['student'] ?? ''), array_map(fn ($r) => (string) $r['user_ID'], $roster), true) ? (string) $q['student'] : '';

    $filters = ['type' => 'filters', 'filters' => [
        ['name' => 'semester', 'label' => 'Semester', 'value' => $semester, 'options' => $semesterOptions],
        ['name' => 'crn', 'label' => 'Section', 'value' => $crn,
            'options' => array_map(fn ($s) => [(string) $s['CRN'], "{$s['course_ID']}-{$s['section_No']} {$s['course_Name']} (CRN {$s['CRN']})"], $sections)],
        ['name' => 'student', 'label' => 'Student', 'value' => $student,
            'options' => array_merge([['', 'All students']], array_map(fn ($r) => [(string) $r['user_ID'], "{$r['name']} ({$r['user_ID']})"], $roster))],
    ]];
    $subtitle = 'Past attendance for the sections you teach. Attendance is taken on My teaching while class is in session.';
    if ($crn === '') return ['title' => 'Attendance records', 'subtitle' => $subtitle, 'blocks' => [$filters,
        ['type' => 'message', 'title' => 'No sections', 'message' => 'You have no sections in this semester.']]];

    $blocks = [$filters];
    $dates = (int) one('SELECT COUNT(DISTINCT attendance_Date) AS n FROM Attendance WHERE CRN = ?', [$crn])['n'];
    if ($student === '') {
        $blocks[] = table("Attendance by student (CRN $crn)", "SELECT u.user_ID AS `Student ID`, CONCAT(u.first_Name, ' ', u.last_Name) AS Student,
            SUM(a.attendance_Status = 'Present') AS Present, SUM(a.attendance_Status = 'Absent') AS Absent,
            IF(COUNT(a.attendance_Date) = 0, '—', CONCAT(ROUND(100 * AVG(a.attendance_Status = 'Present')), '%')) AS `Attendance rate`,
            COALESCE(DATE_FORMAT(MAX(IF(a.attendance_Status = 'Absent', a.attendance_Date, NULL)), '%b %e, %Y'), '—') AS `Last absence`
          FROM Enrollment e JOIN User u ON u.user_ID = e.student_ID
          LEFT JOIN Attendance a ON a.CRN = e.CRN AND a.student_ID = e.student_ID
          WHERE e.CRN = ? GROUP BY u.user_ID, u.first_Name, u.last_Name ORDER BY u.last_Name, u.first_Name", [$crn],
            "$dates class date(s) recorded. Choose a student above to see each date.");
    } else {
        $name = array_values(array_filter($roster, fn ($r) => (string) $r['user_ID'] === $student))[0]['name'];
        $sum = one("SELECT SUM(attendance_Status = 'Present') AS p, SUM(attendance_Status = 'Absent') AS a, COUNT(*) AS n
          FROM Attendance WHERE CRN = ? AND student_ID = ?", [$crn, $student]);
        $blocks[] = stats([['Student', "$name ($student)"], ['Present', (int) $sum['p']], ['Absent', (int) $sum['a']],
            ['Attendance rate', $sum['n'] ? round(100 * $sum['p'] / $sum['n']) . '%' : '—']]);
        $blocks[] = table("Attendance by date: $name", 'SELECT ' . ATTENDANCE_DATE . " AS Date, a.attendance_Status AS Status
          FROM Attendance a WHERE a.CRN = ? AND a.student_ID = ? ORDER BY a.attendance_Date DESC", [$crn, $student],
            'Most recent first.');
    }
    return ['title' => 'Attendance records', 'subtitle' => $subtitle, 'blocks' => $blocks];
}

function viewStudentAttendance(array $u, array $q): array
{
    $studentId = (int) $u['id'];
    $enrolled = rows('SELECT cs.CRN, cs.course_ID, cs.semester_ID, c.course_Name FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN
      JOIN Course c ON c.course_ID = cs.course_ID WHERE e.student_ID = ? ORDER BY cs.course_ID', [$studentId]);
    [$semester, $semesterOptions] = attendanceSemesters(array_unique(array_column($enrolled, 'semester_ID')), $q['semester'] ?? null);
    $classes = array_values(array_filter($enrolled, fn ($s) => $s['semester_ID'] === $semester));
    $crn = in_array((string) ($q['crn'] ?? ''), array_map(fn ($s) => (string) $s['CRN'], $classes), true) ? (string) $q['crn'] : '';
    $blocks = [['type' => 'filters', 'filters' => [
        ['name' => 'semester', 'label' => 'Semester', 'value' => $semester, 'options' => $semesterOptions],
        ['name' => 'crn', 'label' => 'Class', 'value' => $crn,
            'options' => array_merge([['', 'All classes']], array_map(fn ($s) => [(string) $s['CRN'], "{$s['course_ID']} {$s['course_Name']}"], $classes))],
    ]]];
    if (!$classes) {
        $blocks[] = ['type' => 'message', 'title' => 'No classes', 'message' => 'You have no classes in this semester.'];
    } elseif ($crn === '') {
        $blocks[] = table('Attendance by class', "SELECT cs.course_ID AS Course, c.course_Name AS Title,
            SUM(a.attendance_Status = 'Present') AS Present, SUM(a.attendance_Status = 'Absent') AS Absent,
            IF(COUNT(a.attendance_Date) = 0, 'Not recorded yet', CONCAT(ROUND(100 * AVG(a.attendance_Status = 'Present')), '%')) AS `Attendance rate`
          FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN JOIN Course c ON c.course_ID = cs.course_ID
          LEFT JOIN Attendance a ON a.CRN = e.CRN AND a.student_ID = e.student_ID
          WHERE e.student_ID = ? AND cs.semester_ID = ? GROUP BY cs.CRN, cs.course_ID, c.course_Name ORDER BY cs.course_ID", [$studentId, $semester],
            'Choose a class above to see each date.');
    } else {
        $blocks[] = table('Attendance by date', 'SELECT ' . ATTENDANCE_DATE . " AS Date, a.attendance_Status AS Status
          FROM Attendance a WHERE a.CRN = ? AND a.student_ID = ? ORDER BY a.attendance_Date DESC", [$crn, $studentId], 'Most recent first.');
    }
    return ['title' => 'Attendance', 'subtitle' => 'Your attendance as recorded by your instructors.', 'blocks' => $blocks];
}
