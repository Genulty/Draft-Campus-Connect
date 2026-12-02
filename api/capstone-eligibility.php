<?php
// Senior Capstone: only in a student's final semester. Used by every enrollment writer in
// actions.php (Student add/drop, Admin register, section cancellation) and by the Register page
// preview, so the rule is enforced on the server, never only in the browser.
declare(strict_types=1);

require_once __DIR__ . '/degree-audit.php';

// Courses that are a Senior Capstone. The schema has no capstone flag, so list them explicitly.
const SENIOR_CAPSTONE_COURSES = ['CS480'];
const CAPSTONE_DENIED = 'Senior Capstone may only be taken during your final semester after all prerequisites are satisfied and remaining graduation requirements are scheduled for completion.';

function isSeniorCapstone(string $courseId): bool
{
    return in_array($courseId, SENIOR_CAPSTONE_COURSES, true);
}

// The student's ungraded registrations (not yet on the transcript), with their term dates.
function capstoneOpenRegistrations(int $studentId): array
{
    return rows('SELECT e.CRN AS crn, cs.course_ID AS code, c.course_Name AS title, c.course_Credits AS credits,
        cs.semester_ID AS semester_id, s.semester_Name AS semester, s.start_Date AS term_start, s.end_Date AS term_end
      FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN JOIN Course c ON c.course_ID = cs.course_ID
      JOIN Semester s ON s.semester_ID = cs.semester_ID
      WHERE e.student_ID = ? AND e.grade IS NULL
        AND NOT EXISTS (SELECT 1 FROM Student_History h WHERE h.student_ID = e.student_ID AND h.CRN = e.CRN)
      ORDER BY s.start_Date, cs.course_ID', [$studentId]);
}

// Why the student may not hold Senior Capstone in $term, or null when every condition holds:
//  1. Senior standing from earned credits;  2. Capstone prerequisites met;
//  3/5. every degree requirement completed, or registered no later than the Capstone term, and
//       nothing registered after it (that term is the final semester);
//  4. projected credits at the end of that term reach the program's own credit target.
// $registrations is the schedule to test (current registrations, plus a course being added).
// Conditions 3-5 come from the existing Degree Audit, run on a projected transcript.
function capstoneIneligibility(int $studentId, string $capstoneCode, array $term, array $registrations): ?string
{
    $student = one('SELECT student_Type FROM Student WHERE student_ID = ?', [$studentId]);
    if (($student['student_Type'] ?? null) !== 'Undergraduate') return 'Senior Capstone is an undergraduate course.';
    $earned = studentEarnedCredits($studentId);
    if (undergraduateClassYear($earned) !== 'Senior') {
        return "Senior standing is required ($earned earned credits; Senior begins at 88).";
    }
    if ($missing = missingRegistrationPrerequisites($studentId, $capstoneCode)) {
        return 'Missing prerequisite ' . implode(', ', array_map(fn ($m) => "{$m['id']} (grade {$m['min']} or better)", $missing)) . '.';
    }
    $later = array_values(array_filter($registrations, static fn ($r) => $r['term_start'] > $term['term_start']));
    if ($later) {
        return "{$term['semester']} would not be your final semester: you are registered for {$later[0]['code']} in {$later[0]['semester']}.";
    }
    // Projected completion of everything registered through the Capstone term. In memory only.
    $attempts = array_map(static fn ($r) => [
        'crn' => $r['crn'], 'code' => $r['code'], 'title' => $r['title'], 'credits' => $r['credits'], 'grade' => 'A',
        'semester_id' => $r['semester_id'], 'semester' => $r['semester'], 'term_start' => $r['term_start'],
        'section_course' => $r['code'], 'section_semester' => $r['semester_id'],
        'enrollment_course' => $r['code'], 'enrollment_grade' => null,
    ], $registrations);
    $audit = loadDegreeAudit($studentId, true, null, ['as_of' => $term['term_end'], 'attempts' => $attempts]);
    $degree = $audit['degree_requirements'] ?? null;
    if (!$degree || $degree['credits_required'] === null) {
        return 'Your program has no configured graduation credit requirement, so final-semester eligibility cannot be confirmed.';
    }
    if ($degree['status'] !== 'Credit target met') {
        return "Projected credits after {$term['semester']} ({$degree['credits_applied']}) are below your program's {$degree['credits_required']}-credit requirement.";
    }
    $open = array_column(array_filter($degree['checklist'], static fn ($item) => $item['status'] !== 'Completed'), 'name');
    if ($open) return 'Not completed or scheduled by the end of ' . $term['semester'] . ': ' . implode(', ', $open) . '.';
    return null;
}

// Registration preview/add: the course being added, checked against the resulting schedule.
// Returns a denial message or null. Only Capstone adds run the audit; other adds only need to
// stay within an existing Capstone semester.
function capstoneAddProblem(int $studentId, array $section): ?string
{
    $registrations = capstoneOpenRegistrations($studentId);
    $candidate = one('SELECT cs.CRN AS crn, cs.course_ID AS code, c.course_Name AS title, c.course_Credits AS credits,
        cs.semester_ID AS semester_id, s.semester_Name AS semester, s.start_Date AS term_start, s.end_Date AS term_end
      FROM Course_Section cs JOIN Course c ON c.course_ID = cs.course_ID JOIN Semester s ON s.semester_ID = cs.semester_ID
      WHERE cs.CRN = ?', [(int) $section['CRN']]);
    $after = [...$registrations, $candidate];
    if (isSeniorCapstone($candidate['code'])) {
        return capstoneIneligibility($studentId, $candidate['code'], $candidate, $after) === null ? null : CAPSTONE_DENIED;
    }
    foreach ($registrations as $r) {
        if (isSeniorCapstone($r['code']) && $candidate['term_start'] > $r['term_start']) {
            return "You are registered for {$r['code']} Senior Capstone in {$r['semester']}, which must be your final semester.";
        }
    }
    return null;
}

// After a drop or cancellation: every Capstone the student still holds must remain eligible.
function capstoneScheduleProblem(int $studentId): ?string
{
    $registrations = capstoneOpenRegistrations($studentId);
    foreach ($registrations as $r) {
        if (!isSeniorCapstone($r['code'])) continue;
        $reason = capstoneIneligibility($studentId, $r['code'], $r, $registrations);
        if ($reason !== null) {
            return "This change would leave your {$r['code']} Senior Capstone registration in {$r['semester']} ineligible ($reason) Drop Senior Capstone first if you no longer plan to finish that semester.";
        }
    }
    return null;
}
