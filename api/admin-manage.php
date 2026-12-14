<?php
// Admin catalog and record maintenance (SRS A-R10 to A-R42): edit courses and prerequisites, majors and
// minors with their required courses, faculty department membership, buildings and rooms, and a student's
// registrations, programs, advisors and grades. Every route is Admin-only, so index.php already refuses
// Read-Only admins (A-F2); each page still shows Read-Only admins the records with its controls disabled.
// Changes to a person's record are written to the Audit_Log with that user (A-R43, A-R44, A-F15);
// catalog changes are logged against the acting admin, the same convention as departments.
declare(strict_types=1);

const ADMIN_GRADE_MINIMUMS = ['A', 'B', 'C', 'D'];

function formText(array $form, string $key): string
{
    return is_string($form[$key] ?? null) ? trim($form[$key]) : '';
}

// Reused Student actions speak to the student ("You ..."); an admin sees the same rule about the student.
function aboutStudent(string $message): string
{
    return str_replace(['You are', 'You already have', 'You have', 'You must', "You can't", 'You can', 'You already', 'you have', 'your ', 'Your ', 'You '],
        ['The student is', 'The student already has', 'The student has', 'The student must', "The student can't", 'The student can', 'The student already', 'they have', 'their ', 'Their ', 'The student '], $message);
}

function asAdmin(callable $studentAction): array
{
    try {
        $result = $studentAction();
    } catch (RuleError $e) {
        fail(aboutStudent($e->getMessage()));
    }
    $result['message'] = aboutStudent($result['message']);
    return $result;
}

function adminStudent(mixed $id): array
{
    $studentId = filter_var($id, FILTER_VALIDATE_INT);
    $student = $studentId === false ? null : one("SELECT s.student_ID, s.student_Type, CONCAT(u.first_Name, ' ', u.last_Name) AS name
      FROM Student s JOIN User u ON u.user_ID = s.student_ID WHERE s.student_ID = ?", [$studentId]);
    if (!$student) fail('That student account does not exist.');
    return $student;
}

// ---------- Courses (A-R10) and prerequisites (A-R11, A-R12) ----------
function updateCourse(int $adminId, array $form): array
{
    return transaction(function () use ($adminId, $form) {
        $id = strtoupper(formText($form, 'course_ID'));
        $course = one('SELECT course_ID, course_Name, dept_ID, course_Credits, course_Desc, course_Type FROM Course WHERE course_ID = ? FOR UPDATE', [$id]);
        if (!$course) fail('Choose a course to edit.');
        $name = formText($form, 'course_Name');
        $description = formText($form, 'course_Desc');
        $type = formText($form, 'course_Type');
        $credits = formText($form, 'course_Credits');
        if ($name === '' || preg_match('/\A.{1,100}\z/us', $name) !== 1) fail('Enter a course title of 1 to 100 characters.');
        if (preg_match('/\A.{0,500}\z/us', $description) !== 1) fail('Use at most 500 characters for the description.');
        if (!in_array($type, ['Undergraduate', 'Graduate'], true)) fail('Choose a course level.');
        if (!preg_match('/\A[1-6]\z/', $credits)) fail('Credits must be a whole number from 1 to 6.');
        $number = (int) substr($id, -3);
        if ($type === 'Undergraduate' && ($number < 100 || $number > 499)) fail("$id is numbered for a graduate course (500–699).");
        if ($type === 'Graduate' && ($number < 500 || $number > 699)) fail("$id is numbered for an undergraduate course (100–499).");

        $creditsChanged = (int) $credits !== (int) $course['course_Credits'];
        $typeChanged = $type !== $course['course_Type'];
        if (($creditsChanged || $typeChanged) && one('SELECT 1 AS ok FROM Course_Section WHERE course_ID = ? LIMIT 1', [$id])) {
            fail("$id already has course sections, so its credits and level stay the same: schedules, credit limits and posted grades depend on them.");
        }
        if ($typeChanged && (one('SELECT 1 AS ok FROM Major_Course_Requirement WHERE course_ID = ? LIMIT 1', [$id])
            || one('SELECT 1 AS ok FROM Minor_Course_Requirement WHERE course_ID = ? LIMIT 1', [$id]))) {
            fail("$id is a required course in a major or minor, so its level cannot change.");
        }
        $sameTitle = rows('SELECT c.course_ID FROM Course c WHERE c.dept_ID = ? AND LOWER(c.course_Name) = LOWER(?) AND c.course_ID <> ? LIMIT 1',
            [$course['dept_ID'], $name, $id]);
        if ($sameTitle) fail("{$course['dept_ID']} already has a course called \"$name\" ({$sameTitle[0]['course_ID']}).");

        $new = ['course_Name' => $name, 'course_Credits' => (string) (int) $credits, 'course_Desc' => $description, 'course_Type' => $type];
        $changed = 0;
        foreach ($new as $field => $value) {
            $old = (string) ($course[$field] ?? '');
            if ($old !== $value) { logUpdate($adminId, 'Update', "Course.$field", $old, mb_substr($value, 0, 255)); $changed++; }
        }
        if (!$changed) fail('Nothing changed.');
        run('UPDATE Course SET course_Name = ?, course_Credits = ?, course_Desc = ?, course_Type = ? WHERE course_ID = ?',
            [$name, (int) $credits, $description === '' ? null : $description, $type, $id]);
        return ['message' => "Updated $id — $name."];
    });
}

// True when $from already (directly or indirectly) requires $target, so adding target <- from would loop.
function prerequisiteLeadsTo(string $from, string $target): bool
{
    $seen = [];
    $queue = [$from];
    while ($queue) {
        $course = array_shift($queue);
        if ($course === $target) return true;
        if (isset($seen[$course])) continue;
        $seen[$course] = true;
        foreach (rows('SELECT prerequisite_Course_ID FROM Course_Prerequisite WHERE course_ID = ?', [$course]) as $p) $queue[] = $p['prerequisite_Course_ID'];
    }
    return false;
}

function savePrerequisite(int $adminId, array $form): array
{
    return transaction(function () use ($adminId, $form) {
        $id = strtoupper(formText($form, 'course_ID'));
        $prereq = strtoupper(formText($form, 'prerequisite_Course_ID'));
        $grade = formText($form, 'min_Grade_Req') ?: 'C';
        $course = one('SELECT course_ID, course_Type FROM Course WHERE course_ID = ? FOR UPDATE', [$id]);
        if (!$course) fail('Choose a course.');
        $required = one('SELECT course_ID, course_Type FROM Course WHERE course_ID = ?', [$prereq]);
        if (!$required) fail('Choose a prerequisite course from the catalog.');
        if (!in_array($grade, ADMIN_GRADE_MINIMUMS, true)) fail('Choose a minimum grade of A, B, C or D.');
        if ($prereq === $id) fail('A course cannot be its own prerequisite.');
        if ($course['course_Type'] === 'Undergraduate' && $required['course_Type'] === 'Graduate') fail("An undergraduate course cannot require the graduate course $prereq.");
        if (prerequisiteLeadsTo($prereq, $id)) fail("$prereq already requires $id (directly or through its own prerequisites), so $id cannot require $prereq.");
        $existing = one('SELECT min_Grade_Req FROM Course_Prerequisite WHERE course_ID = ? AND prerequisite_Course_ID = ? FOR UPDATE', [$id, $prereq]);
        if ($existing && $existing['min_Grade_Req'] === $grade) fail("$id already requires $prereq with a $grade or better.");
        if ($existing) {
            run('UPDATE Course_Prerequisite SET min_Grade_Req = ? WHERE course_ID = ? AND prerequisite_Course_ID = ?', [$grade, $id, $prereq]);
            logUpdate($adminId, 'Update', 'Course_Prerequisite', "$id needs $prereq ({$existing['min_Grade_Req']})", "$id needs $prereq ($grade)");
            return ['message' => "$id now requires $prereq with a $grade or better."];
        }
        run('INSERT INTO Course_Prerequisite (course_ID, prerequisite_Course_ID, min_Grade_Req) VALUES (?, ?, ?)', [$id, $prereq, $grade]);
        logUpdate($adminId, 'Create', 'Course_Prerequisite', null, "$id needs $prereq ($grade)");
        return ['message' => "Added $prereq ($grade or better) as a prerequisite of $id."];
    });
}

function removePrerequisite(int $adminId, array $form): array
{
    return transaction(function () use ($adminId, $form) {
        $id = strtoupper(formText($form, 'course_ID'));
        $prereq = strtoupper(formText($form, 'prerequisite_Course_ID'));
        $existing = one('SELECT min_Grade_Req FROM Course_Prerequisite WHERE course_ID = ? AND prerequisite_Course_ID = ? FOR UPDATE', [$id, $prereq]);
        if (!$existing) fail("$id does not require $prereq.");
        run('DELETE FROM Course_Prerequisite WHERE course_ID = ? AND prerequisite_Course_ID = ?', [$id, $prereq]);
        logUpdate($adminId, 'Delete', 'Course_Prerequisite', "$id needs $prereq ({$existing['min_Grade_Req']})", null);
        return ['message' => "$prereq is no longer a prerequisite of $id."];
    });
}

// ---------- Majors and minors (A-R13 to A-R16) and their required courses (A-R17 to A-R20) ----------
function programTables(string $kind): array
{
    return match ($kind) {
        'Major' => ['Major', 'major_ID', 'major_Name', 'Major_Course_Requirement', 'Student_Major'],
        'Minor' => ['Minor', 'minor_ID', 'minor_Name', 'Minor_Course_Requirement', 'Student_Minor'],
        default => fail('Choose major or minor.'),
    };
}

function saveProgram(int $adminId, array $form): array
{
    return transaction(function () use ($adminId, $form) {
        $kind = formText($form, 'kind');
        [$table, $idCol, $nameCol, , $declared] = programTables($kind);
        $id = strtoupper(formText($form, 'program_ID'));
        $name = formText($form, 'program_Name');
        $dept = formText($form, 'dept_ID');
        if (!preg_match('/\A[A-Z][A-Z0-9-]{1,9}\z/', $id)) fail("Enter a $kind ID of 2 to 10 letters, digits or dashes, for example CHEM-BS.");
        if ($name === '' || mb_strlen($name) > 100) fail("Enter a $kind name of 1 to 100 characters.");
        if (!one('SELECT dept_ID FROM Department WHERE dept_ID = ?', [$dept])) fail('Choose a department.');
        $sameName = one("SELECT $idCol AS id FROM $table WHERE LOWER($nameCol) = LOWER(?) AND $idCol <> ?", [$name, $id]);
        if ($sameName) fail("Another " . strtolower($kind) . " ({$sameName['id']}) is already called \"$name\".");
        $existing = one("SELECT $nameCol AS name, dept_ID FROM $table WHERE $idCol = ? FOR UPDATE", [$id]);
        if (!$existing) {
            run("INSERT INTO $table ($idCol, dept_ID, $nameCol) VALUES (?, ?, ?)", [$id, $dept, $name]);
            logUpdate($adminId, 'Create', $table, null, "$id $name ($dept)");
            return ['message' => "Created the $kind $id — $name. Add its required courses below."];
        }
        if ($existing['dept_ID'] !== $dept && one("SELECT 1 AS ok FROM $declared WHERE $idCol = ? LIMIT 1", [$id])) {
            fail("Students have declared $id, so its department stays {$existing['dept_ID']}: their advisors and department records depend on it.");
        }
        if ($existing['name'] === $name && $existing['dept_ID'] === $dept) fail('Nothing changed.');
        if ($existing['name'] !== $name) logUpdate($adminId, 'Update', "$table.$nameCol", $existing['name'], $name);
        if ($existing['dept_ID'] !== $dept) logUpdate($adminId, 'Update', "$table.dept_ID", $existing['dept_ID'], $dept);
        run("UPDATE $table SET $nameCol = ?, dept_ID = ? WHERE $idCol = ?", [$name, $dept, $id]);
        return ['message' => "Updated the $kind $id — $name."];
    });
}

function saveProgramCourse(int $adminId, array $form): array
{
    return transaction(function () use ($adminId, $form) {
        $kind = formText($form, 'kind');
        [$table, $idCol, $nameCol, $reqTable] = programTables($kind);
        $id = strtoupper(formText($form, 'program_ID'));
        $program = one("SELECT $nameCol AS name FROM $table WHERE $idCol = ? FOR UPDATE", [$id]);
        if (!$program) fail("Choose a $kind.");
        $courseId = strtoupper(formText($form, 'course_ID'));
        $course = one('SELECT course_ID, course_Type FROM Course WHERE course_ID = ?', [$courseId]);
        if (!$course) fail('Choose a course from the catalog.');
        $grade = formText($form, 'min_Grade_Req') ?: 'D';
        if (!in_array($grade, ADMIN_GRADE_MINIMUMS, true)) fail('Choose a minimum grade of A, B, C or D.');
        // A program is one level: its required courses decide whether it is undergraduate or graduate.
        if ($kind === 'Minor' && $course['course_Type'] !== 'Undergraduate') fail('Minors are for undergraduates, so they can only require undergraduate courses.');
        $level = one("SELECT c.course_Type FROM $reqTable r JOIN Course c ON c.course_ID = r.course_ID WHERE r.$idCol = ? AND r.course_ID <> ? LIMIT 1", [$id, $courseId]);
        if ($level && $level['course_Type'] !== $course['course_Type']) {
            fail("{$program['name']} is " . strtolower($level['course_Type']) . " and $courseId is " . strtolower($course['course_Type']) . '; a program cannot mix levels.');
        }
        $existing = one("SELECT min_Grade_Req FROM $reqTable WHERE $idCol = ? AND course_ID = ? FOR UPDATE", [$id, $courseId]);
        if ($existing && $existing['min_Grade_Req'] === $grade) fail("{$program['name']} already requires $courseId with a $grade or better.");
        if ($existing) {
            run("UPDATE $reqTable SET min_Grade_Req = ? WHERE $idCol = ? AND course_ID = ?", [$grade, $id, $courseId]);
            logUpdate($adminId, 'Update', $reqTable, "$id: $courseId ({$existing['min_Grade_Req']})", "$id: $courseId ($grade)");
            return ['message' => "{$program['name']} now requires $courseId with a $grade or better."];
        }
        run("INSERT INTO $reqTable ($idCol, course_ID, min_Grade_Req) VALUES (?, ?, ?)", [$id, $courseId, $grade]);
        logUpdate($adminId, 'Create', $reqTable, null, "$id: $courseId ($grade)");
        return ['message' => "Added $courseId ($grade or better) to {$program['name']}."];
    });
}

function removeProgramCourse(int $adminId, array $form): array
{
    return transaction(function () use ($adminId, $form) {
        $kind = formText($form, 'kind');
        [$table, $idCol, $nameCol, $reqTable, $declared] = programTables($kind);
        $id = strtoupper(formText($form, 'program_ID'));
        $courseId = strtoupper(formText($form, 'course_ID'));
        $program = one("SELECT $nameCol AS name FROM $table WHERE $idCol = ? FOR UPDATE", [$id]);
        $existing = $program ? one("SELECT min_Grade_Req FROM $reqTable WHERE $idCol = ? AND course_ID = ? FOR UPDATE", [$id, $courseId]) : null;
        if (!$existing) fail("That course is not a requirement of this $kind.");
        $count = one("SELECT COUNT(*) AS n FROM $reqTable WHERE $idCol = ?", [$id])['n'];
        if ((int) $count === 1 && one("SELECT 1 AS ok FROM $declared WHERE $idCol = ? LIMIT 1", [$id])) {
            fail("$courseId is the last required course of {$program['name']}, which students have declared. Add another course first.");
        }
        run("DELETE FROM $reqTable WHERE $idCol = ? AND course_ID = ?", [$id, $courseId]);
        logUpdate($adminId, 'Delete', $reqTable, "$id: $courseId ({$existing['min_Grade_Req']})", null);
        return ['message' => "$courseId is no longer required by {$program['name']}."];
    });
}

// ---------- Faculty department membership (A-R21, A-R22, F-F6, F-F7) ----------
function saveFacultyDepartments(int $adminId, array $form): array
{
    return transaction(function () use ($adminId, $form) {
        $facultyId = filter_var($form['faculty_ID'] ?? null, FILTER_VALIDATE_INT);
        $faculty = $facultyId === false ? null : one("SELECT f.faculty_ID, f.faculty_Type, CONCAT(u.first_Name, ' ', u.last_Name) AS name
          FROM Faculty f JOIN User u ON u.user_ID = f.faculty_ID WHERE f.faculty_ID = ? FOR UPDATE", [$facultyId]);
        if (!$faculty) fail('Choose a faculty member.');
        $depts = $percents = [];
        foreach ([1, 2, 3] as $i) {
            $dept = formText($form, "dept_$i");
            if ($dept === '') continue;
            if (!one('SELECT dept_ID FROM Department WHERE dept_ID = ?', [$dept])) fail('Choose departments from the list.');
            if (in_array($dept, $depts, true)) fail('Choose each department only once.');
            $depts[] = $dept;
            $percents[] = formText($form, "percent_$i");
        }
        if (!$depts) fail('Choose a main department.');
        if ($faculty['faculty_Type'] === 'Part-time' && count($depts) > 1) fail('Part-time faculty can belong to only one department.');
        if (array_filter($percents, fn ($p) => $p !== '')) {
            foreach ($percents as $p) if (!preg_match('/\A[1-9][0-9]?\z|\A100\z/', $p)) fail('Give every department a share of time from 1 to 100 percent.');
            $percents = array_map('intval', $percents);
            if (array_sum($percents) !== 100) fail('The shares of time must add up to 100 percent.');
        } else {
            $percents = [1 => [100], 2 => [75, 25], 3 => [60, 20, 20]][count($depts)];
        }

        $current = rows('SELECT dept_ID, percent_Time FROM Faculty_Department WHERE faculty_ID = ? ORDER BY percent_Time DESC, dept_ID FOR UPDATE', [$facultyId]);
        $removed = array_diff(array_column($current, 'dept_ID'), $depts);
        foreach ($removed as $dept) {
            // A-F4: never leave a faculty member teaching outside their departments.
            $teaching = one("SELECT cs.CRN, cs.course_ID FROM Course_Section cs JOIN Course c ON c.course_ID = cs.course_ID
              JOIN Semester s ON s.semester_ID = cs.semester_ID WHERE cs.faculty_ID = ? AND c.dept_ID = ? AND s.end_Date >= CURDATE() LIMIT 1", [$facultyId, $dept]);
            if ($teaching) fail("{$faculty['name']} teaches {$teaching['course_ID']} (CRN {$teaching['CRN']}) in $dept this term or next. Reassign that section before removing $dept.");
            if (one('SELECT 1 AS ok FROM Department WHERE dept_ID = ? AND chair_ID = ?', [$dept, $facultyId])) fail("{$faculty['name']} chairs $dept. Choose a new chair first.");
        }
        // Advisors serve students in their own departments (S-R11).
        foreach (rows("SELECT a.student_ID FROM Advisor a WHERE a.faculty_ID = ?", [$facultyId]) as $a) {
            $programDepts = array_column(rows('SELECT m.dept_ID FROM Student_Major sm JOIN Major m ON m.major_ID = sm.major_ID WHERE sm.student_ID = ?
              UNION SELECT n.dept_ID FROM Student_Minor sn JOIN Minor n ON n.minor_ID = sn.minor_ID WHERE sn.student_ID = ?', [$a['student_ID'], $a['student_ID']]), 'dept_ID');
            if (!array_intersect($programDepts, $depts)) fail("{$faculty['name']} advises student {$a['student_ID']}, whose programs are in " . implode('/', $programDepts) . '. Reassign that advisee first.');
        }

        $before = implode(', ', array_map(fn ($r) => "{$r['dept_ID']} {$r['percent_Time']}%", $current));
        $after = implode(', ', array_map(fn ($d, $p) => "$d $p%", $depts, $percents));
        if ($before === $after) fail('Nothing changed.');
        foreach ($removed as $dept) run('DELETE FROM Faculty_Department WHERE faculty_ID = ? AND dept_ID = ?', [$facultyId, $dept]);
        foreach ($depts as $i => $dept) {
            run('INSERT INTO Faculty_Department (faculty_ID, dept_ID, percent_Time, date_Of_Appointment) VALUES (?, ?, ?, CURDATE())
              ON DUPLICATE KEY UPDATE percent_Time = VALUES(percent_Time)', [$facultyId, $dept, $percents[$i]]);
        }
        logUpdate($adminId, 'Update', 'Faculty_Department', $before, $after, $facultyId);
        return ['message' => "{$faculty['name']} now belongs to $after."];
    });
}

// ---------- Buildings (A-R30, A-R31) and rooms (A-R32 to A-R34) ----------
const ROOM_CAPACITY = ['Lecture' => ['Lecture', 'lecture_ID', 'seats'], 'Lab' => ['Lab', 'lab_ID', 'work_Stations'], 'Office' => ['Office', 'office_ID', 'no_Of_Desks']];

function saveBuilding(int $adminId, array $form): array
{
    return transaction(function () use ($adminId, $form) {
        $id = strtoupper(formText($form, 'building_ID'));
        $name = formText($form, 'building_Name');
        $usage = formText($form, 'building_Usage');
        if (!preg_match('/\A[A-Z]{2,5}\z/', $id)) fail('Building ID must be 2 to 5 letters, for example ACB.');
        if ($name === '' || mb_strlen($name) > 50) fail('Enter a building name of 1 to 50 characters.');
        if (mb_strlen($usage) > 50) fail('Usage can be at most 50 characters.');
        $sameName = one('SELECT building_ID FROM Building WHERE LOWER(building_Name) = LOWER(?) AND building_ID <> ?', [$name, $id]);
        if ($sameName) fail("Building {$sameName['building_ID']} is already called \"$name\".");
        $existing = one('SELECT building_Name, building_Usage FROM Building WHERE building_ID = ? FOR UPDATE', [$id]);
        if (!$existing) {
            run('INSERT INTO Building (building_ID, building_Name, building_Usage) VALUES (?, ?, ?)', [$id, $name, $usage === '' ? null : $usage]);
            logUpdate($adminId, 'Create', 'Building', null, "$id $name");
            return ['message' => "Created building $id — $name. Add its rooms below."];
        }
        $changed = 0;
        foreach (['building_Name' => $name, 'building_Usage' => $usage] as $field => $value) {
            if ((string) ($existing[$field] ?? '') !== $value) { logUpdate($adminId, 'Update', "Building.$field", (string) ($existing[$field] ?? ''), $value); $changed++; }
        }
        if (!$changed) fail('Nothing changed.');
        run('UPDATE Building SET building_Name = ?, building_Usage = ? WHERE building_ID = ?', [$name, $usage === '' ? null : $usage, $id]);
        return ['message' => "Updated building $id — $name."];
    });
}

function saveRoom(int $adminId, array $form): array
{
    return transaction(function () use ($adminId, $form) {
        $building = strtoupper(formText($form, 'building_ID'));
        $number = strtoupper(formText($form, 'room_No'));
        $type = formText($form, 'room_Type');
        $capacity = formText($form, 'capacity');
        if (!one('SELECT building_ID FROM Building WHERE building_ID = ?', [$building])) fail('Choose a building.');
        if (!preg_match('/\A[0-9A-Z]{1,6}\z/', $number)) fail('Room number must be 1 to 6 letters or digits, for example 104.');
        if (!isset(ROOM_CAPACITY[$type])) fail('Choose Lecture, Lab or Office.');
        if (!preg_match('/\A[1-9][0-9]{0,2}\z/', $capacity)) fail('Capacity must be a whole number from 1 to 999.');
        $capacity = (int) $capacity;
        $roomId = "$building-$number";
        [$subTable, $subId, $subCol] = ROOM_CAPACITY[$type];
        $existing = one('SELECT room_Type FROM Room WHERE room_ID = ? FOR UPDATE', [$roomId]);
        // Rooms in use keep their type, and a teaching room must still hold the largest section scheduled in it.
        $lecture = (int) (one('SELECT MAX(max_Seats) AS n FROM Course_Section WHERE room_ID = ?', [$roomId])['n'] ?? 0);
        $lab = (int) (one('SELECT MAX(cs.max_Seats) AS n FROM Course_Section_Lab l JOIN Course_Section cs ON cs.CRN = l.CRN WHERE l.lab_ID = ?', [$roomId])['n'] ?? 0);
        $office = one('SELECT 1 AS ok FROM Department WHERE office_ID = ? UNION SELECT 1 FROM Faculty WHERE office_ID = ? LIMIT 1', [$roomId, $roomId]);
        if (!$existing) {
            run('INSERT INTO Room (room_ID, building_ID, room_No, room_Type) VALUES (?, ?, ?, ?)', [$roomId, $building, $number, $type]);
            run("INSERT INTO $subTable ($subId, $subCol) VALUES (?, ?)", [$roomId, $capacity]);
            logUpdate($adminId, 'Create', 'Room', null, "$roomId $type ($capacity)");
            return ['message' => "Created room $roomId ($type, capacity $capacity)."];
        }
        $oldType = $existing['room_Type'];
        [$oldTable, $oldId, $oldCol] = ROOM_CAPACITY[$oldType];
        $oldCapacity = (int) (one("SELECT $oldCol AS n FROM $oldTable WHERE $oldId = ?", [$roomId])['n'] ?? 0);
        if ($oldType !== $type && ($lecture || $lab || $office)) fail("$roomId is in use as a" . ($oldType === 'Office' ? 'n office' : " $oldType room") . ', so its type cannot change.');
        if ($type === 'Lecture' && $capacity < $lecture) fail("$roomId holds a section of up to $lecture students, so it needs at least $lecture seats.");
        if ($type === 'Lab' && $capacity < $lab) fail("$roomId holds a lab of up to $lab students, so it needs at least $lab work stations.");
        if ($oldType === $type && $oldCapacity === $capacity) fail('Nothing changed.');
        if ($oldType !== $type) {
            run("DELETE FROM $oldTable WHERE $oldId = ?", [$roomId]);
            run('UPDATE Room SET room_Type = ? WHERE room_ID = ?', [$type, $roomId]);
            run("INSERT INTO $subTable ($subId, $subCol) VALUES (?, ?)", [$roomId, $capacity]);
        } else {
            run("UPDATE $subTable SET $subCol = ? WHERE $subId = ?", [$capacity, $roomId]);
        }
        logUpdate($adminId, 'Update', 'Room', "$roomId $oldType ($oldCapacity)", "$roomId $type ($capacity)");
        return ['message' => "Updated room $roomId ($type, capacity $capacity)."];
    });
}

// ---------- A student's record: drop a section (A-R36), majors and minors (A-R37 to A-R40),
// advisors (A-R41, A-F12 to A-F14) and grade corrections (A-R42) ----------
function adminDropSection(int $adminId, array $form): array
{
    return transaction(function () use ($adminId, $form) {
        $student = adminStudent($form['student_ID'] ?? null);
        $crn = registrationCrn($form['CRN'] ?? null);
        $result = asAdmin(fn () => dropSection((int) $student['student_ID'], $crn));
        logUpdate($adminId, 'Delete', 'Enrollment', "CRN $crn", null, (int) $student['student_ID']);
        return ['message' => "{$student['name']}: " . $result['message']];
    });
}

function adminProgramChange(int $adminId, array $form, string $action): array
{
    return transaction(function () use ($adminId, $form, $action) {
        $student = adminStudent($form['student_ID'] ?? null);
        $id = (int) $student['student_ID'];
        [$function, $type, $field, $key] = match ($action) {
            'add-major' => ['addMajor', 'Create', 'Student_Major', 'major_ID'],
            'drop-major' => ['dropMajor', 'Delete', 'Student_Major', 'major_ID'],
            'add-minor' => ['addMinor', 'Create', 'Student_Minor', 'minor_ID'],
            'drop-minor' => ['dropMinor', 'Delete', 'Student_Minor', 'minor_ID'],
            'change-major' => ['changeMajor', 'Update', 'Student_Major', 'major_ID'],
            'change-minor' => ['changeMinor', 'Update', 'Student_Minor', 'minor_ID'],
        };
        $value = formText($form, $key);
        $from = formText($form, 'from_ID');
        $result = asAdmin(fn () => $function($id, [$key => $value, 'from_ID' => $from]));
        logUpdate($adminId, $type, $field, $type === 'Delete' ? $value : ($type === 'Update' ? $from : null), $type === 'Delete' ? null : $value, $id);
        return ['message' => "{$student['name']}: " . $result['message']];
    });
}

function assignAdvisor(int $adminId, array $form): array
{
    return transaction(function () use ($adminId, $form) {
        $student = adminStudent($form['student_ID'] ?? null);
        $studentId = (int) $student['student_ID'];
        $facultyId = filter_var($form['faculty_ID'] ?? null, FILTER_VALIDATE_INT);
        $faculty = $facultyId === false ? null : one("SELECT f.faculty_ID, f.faculty_Type, CONCAT(u.first_Name, ' ', u.last_Name) AS name
          FROM Faculty f JOIN User u ON u.user_ID = f.faculty_ID WHERE f.faculty_ID = ? FOR UPDATE", [$facultyId]);
        if (!$faculty) fail('Choose a faculty member.');
        if ($faculty['faculty_Type'] !== 'Full-time') fail('Part-time faculty cannot advise students.');  // A-F14, F-F10
        if (one('SELECT 1 AS ok FROM Advisor WHERE faculty_ID = ? AND student_ID = ?', [$facultyId, $studentId])) fail("{$faculty['name']} already advises {$student['name']}.");
        $advisors = (int) one('SELECT COUNT(*) AS n FROM Advisor WHERE student_ID = ? FOR UPDATE', [$studentId])['n'];
        if ($advisors >= MAX_ADVISORS) fail("{$student['name']} already has " . MAX_ADVISORS . ' advisors, the most allowed. Remove one first.');  // A-F12
        $advisees = (int) one('SELECT COUNT(*) AS n FROM Advisor WHERE faculty_ID = ?', [$facultyId])['n'];
        if ($advisees >= MAX_ADVISEES) fail("{$faculty['name']} already advises " . MAX_ADVISEES . ' students, the most allowed.');  // A-F13, F-F9
        $programDepts = array_column(rows('SELECT m.dept_ID FROM Student_Major sm JOIN Major m ON m.major_ID = sm.major_ID WHERE sm.student_ID = ?
          UNION SELECT n.dept_ID FROM Student_Minor sn JOIN Minor n ON n.minor_ID = sn.minor_ID WHERE sn.student_ID = ?', [$studentId, $studentId]), 'dept_ID');
        $facultyDepts = array_column(rows('SELECT dept_ID FROM Faculty_Department WHERE faculty_ID = ?', [$facultyId]), 'dept_ID');
        if (!array_intersect($programDepts, $facultyDepts)) {
            fail("{$faculty['name']} is not in a department of {$student['name']}'s majors or minor (" . implode('/', $programDepts) . ').');
        }
        run('INSERT INTO Advisor (faculty_ID, student_ID, date_Of_Appointment) VALUES (?, ?, CURDATE())', [$facultyId, $studentId]);
        logUpdate($adminId, 'Create', 'Advisor', null, "{$faculty['name']} ($facultyId)", $studentId);
        return ['message' => "{$faculty['name']} now advises {$student['name']}."];
    });
}

function removeAdvisor(int $adminId, array $form): array
{
    return transaction(function () use ($adminId, $form) {
        $student = adminStudent($form['student_ID'] ?? null);
        $facultyId = filter_var($form['faculty_ID'] ?? null, FILTER_VALIDATE_INT);
        $advisor = $facultyId === false ? null : one("SELECT CONCAT(u.first_Name, ' ', u.last_Name) AS name FROM Advisor a JOIN User u ON u.user_ID = a.faculty_ID
          WHERE a.faculty_ID = ? AND a.student_ID = ? FOR UPDATE", [$facultyId, $student['student_ID']]);
        if (!$advisor) fail("That faculty member does not advise {$student['name']}.");
        run('DELETE FROM Advisor WHERE faculty_ID = ? AND student_ID = ?', [$facultyId, $student['student_ID']]);
        logUpdate($adminId, 'Delete', 'Advisor', "{$advisor['name']} ($facultyId)", null, (int) $student['student_ID']);
        return ['message' => "{$advisor['name']} no longer advises {$student['name']}."];
    });
}

// A-R42: a Read-Write admin corrects a posted grade. The transcript (Student_History) and the enrollment keep
// the same grade, and earned credits follow a pass/fail change.
function adminUpdateGrade(int $adminId, array $form): array
{
    return transaction(function () use ($adminId, $form) {
        $student = adminStudent($form['student_ID'] ?? null);
        $studentId = (int) $student['student_ID'];
        $crn = registrationCrn($form['CRN'] ?? null);
        $grade = formText($form, 'grade');
        if (!in_array($grade, VALID_GRADES, true)) fail('Choose a valid letter grade.');
        $posted = one('SELECT h.grade, h.course_ID, c.course_Credits FROM Student_History h JOIN Course c ON c.course_ID = h.course_ID
          WHERE h.student_ID = ? AND h.CRN = ? FOR UPDATE', [$studentId, $crn]);
        if (!$posted) fail('Only a posted grade on the transcript can be corrected. Current-term grades are entered by the instructor.');
        if ($posted['grade'] === $grade) fail("{$posted['course_ID']} is already $grade.");
        run('UPDATE Student_History SET grade = ? WHERE student_ID = ? AND CRN = ?', [$grade, $studentId, $crn]);
        run('UPDATE Enrollment SET grade = ? WHERE student_ID = ? AND CRN = ?', [$grade, $studentId, $crn]);
        $delta = ((int) ($grade !== 'F') - (int) ($posted['grade'] !== 'F')) * (int) $posted['course_Credits'];
        if ($delta) {
            foreach (['Full_Time_Undergraduate', 'Part_Time_Undergraduate', 'Full_Time_Graduate_Student', 'Part_Time_Graduate_Student'] as $table) {
                run("UPDATE $table SET credits_Earned = GREATEST(credits_Earned + ?, 0) WHERE student_ID = ?", [$delta, $studentId]);
            }
        }
        logUpdate($adminId, 'Update', 'grade', "{$posted['course_ID']} CRN $crn: {$posted['grade']}", "{$posted['course_ID']} CRN $crn: $grade", $studentId);
        return ['message' => "{$student['name']}: {$posted['course_ID']} (CRN $crn) changed from {$posted['grade']} to $grade."];
    });
}

// ---------------- Pages ----------------
function adminPageSubtitle(bool $canUpdate, string $text): string
{
    return $canUpdate ? $text : READ_ONLY_NOTICE;
}

function gradeMinimumOptions(): array
{
    return array_map(fn ($g) => [$g, "$g or better"], ADMIN_GRADE_MINIMUMS);
}

function viewEditCourse(array $u, array $q): array
{
    $canUpdate = adminCanUpdate((int) $u['id']);
    $courses = rows('SELECT course_ID, course_Name, dept_ID FROM Course ORDER BY dept_ID, course_ID');
    $id = in_array($q['course_ID'] ?? null, array_column($courses, 'course_ID'), true) ? $q['course_ID'] : '';
    $pick = ['name' => 'course_ID', 'label' => 'Course', 'value' => $id, 'reload' => 'course_ID',
        'options' => array_merge([['', 'Choose a course']], array_map(fn ($c) => [$c['course_ID'], "{$c['course_ID']} {$c['course_Name']}"], $courses))];
    if ($id === '') {
        return ['title' => 'Edit a course', 'subtitle' => adminPageSubtitle($canUpdate, 'Update a catalog course and its prerequisites. Changes are logged to the Audit Log.'),
            'blocks' => [['type' => 'filters', 'filters' => [$pick]]]];
    }
    $c = one('SELECT course_ID, course_Name, dept_ID, course_Credits, course_Desc, course_Type,
        (SELECT COUNT(*) FROM Course_Section cs WHERE cs.course_ID = c.course_ID) AS sections FROM Course c WHERE course_ID = ?', [$id]);
    $prereqs = table("Prerequisites of $id", "SELECT p.prerequisite_Course_ID AS Prerequisite, c.course_Name AS Title, p.min_Grade_Req AS `Minimum grade`
        FROM Course_Prerequisite p JOIN Course c ON c.course_ID = p.prerequisite_Course_ID WHERE p.course_ID = ? ORDER BY p.prerequisite_Course_ID", [$id]);
    $prereqs['action'] = ['label' => 'Remove', 'endpoint' => 'remove-prerequisite', 'column' => 'Prerequisite', 'field' => 'prerequisite_Course_ID',
        'extra' => ['course_ID' => $id], 'disabled' => !$canUpdate, 'confirm' => "Remove this prerequisite from $id?"];
    $usedBy = table("Courses that require $id", 'SELECT p.course_ID AS Course, c.course_Name AS Title, p.min_Grade_Req AS `Minimum grade`
        FROM Course_Prerequisite p JOIN Course c ON c.course_ID = p.course_ID WHERE p.prerequisite_Course_ID = ? ORDER BY p.course_ID', [$id]);
    $locked = (int) $c['sections'] > 0;
    return ['title' => 'Edit a course', 'subtitle' => adminPageSubtitle($canUpdate, 'Update a catalog course and its prerequisites. Changes are logged to the Audit Log.'), 'blocks' => [
        ['type' => 'filters', 'filters' => [$pick]],
        ['type' => 'form', 'title' => "$id ({$c['dept_ID']})", 'endpoint' => 'update-course', 'submit' => 'Save course', 'disabled' => !$canUpdate,
            'note' => $locked ? "$id has {$c['sections']} section(s), so its credits and level cannot change. The course ID and department never change." : 'The course ID and department never change.',
            'fields' => [
            ['name' => 'course_ID', 'type' => 'hidden', 'value' => $id],
            ['name' => 'course_Name', 'label' => 'Course title', 'value' => $c['course_Name'], 'required' => true, 'maxLength' => 100],
            ['name' => 'course_Credits', 'label' => 'Credits', 'value' => (string) $c['course_Credits'], 'type' => 'number', 'min' => 1, 'max' => 6, 'step' => 1, 'required' => true],
            ['name' => 'course_Type', 'label' => 'Course level', 'value' => $c['course_Type'], 'options' => [['Undergraduate', 'Undergraduate (100–499)'], ['Graduate', 'Graduate (500–699)']]],
            ['name' => 'course_Desc', 'label' => 'Description (optional)', 'value' => (string) $c['course_Desc'], 'maxLength' => 500],
        ]],
        $prereqs,
        ['type' => 'form', 'title' => "Add or change a prerequisite of $id", 'endpoint' => 'save-prerequisite', 'submit' => 'Save prerequisite', 'disabled' => !$canUpdate,
            'note' => 'Choosing a course that is already a prerequisite changes its minimum grade.', 'fields' => [
            ['name' => 'course_ID', 'type' => 'hidden', 'value' => $id],
            ['name' => 'prerequisite_Course_ID', 'label' => 'Prerequisite course', 'value' => '',
                'options' => array_merge([['', 'Choose a course']], array_map(fn ($o) => [$o['course_ID'], "{$o['course_ID']} {$o['course_Name']}"], array_values(array_filter($courses, fn ($o) => $o['course_ID'] !== $id))))],
            ['name' => 'min_Grade_Req', 'label' => 'Minimum grade', 'value' => 'C', 'options' => gradeMinimumOptions()],
        ]],
        $usedBy,
    ]];
}

function viewManagePrograms(array $u, array $q): array
{
    $canUpdate = adminCanUpdate((int) $u['id']);
    $kind = ($q['kind'] ?? '') === 'Minor' ? 'Minor' : 'Major';
    [$table, $idCol, $nameCol, $reqTable, $declared] = programTables($kind);
    $programs = rows("SELECT p.$idCol AS id, p.$nameCol AS name, p.dept_ID, (SELECT COUNT(*) FROM $declared d WHERE d.$idCol = p.$idCol) AS students
      FROM $table p ORDER BY p.$nameCol");
    $id = in_array($q['program_ID'] ?? null, array_column($programs, 'id'), true) ? $q['program_ID'] : '';
    $program = $id === '' ? null : array_values(array_filter($programs, fn ($p) => $p['id'] === $id))[0];
    $depts = departments();
    $subtitle = adminPageSubtitle($canUpdate, 'Create and update majors and minors and the courses they require. Changes are logged to the Audit Log.');
    $blocks = [
        ['type' => 'filters', 'filters' => [
            ['name' => 'kind', 'label' => 'Program type', 'value' => $kind, 'options' => [['Major', 'Majors'], ['Minor', 'Minors']]],
            ['name' => 'program_ID', 'label' => $kind, 'value' => $id,
                'options' => array_merge([['', "— New " . strtolower($kind) . " —"]], array_map(fn ($p) => [$p['id'], "{$p['name']} ({$p['id']})"], $programs))],
        ]],
        ['type' => 'form', 'title' => $program ? "Edit {$program['name']}" : "Create a " . strtolower($kind), 'endpoint' => 'save-program',
            'submit' => $program ? 'Save changes' : "Create " . strtolower($kind), 'disabled' => !$canUpdate,
            'note' => $program ? ($program['students'] ? "{$program['students']} student(s) have declared it, so its department cannot change." : 'The ID never changes.')
                : 'IDs use the department code and degree, for example CHEM-BS for a major or CHEM-MIN for a minor.',
            'fields' => [
            ['name' => 'kind', 'type' => 'hidden', 'value' => $kind],
            $program ? ['name' => 'program_ID', 'type' => 'hidden', 'value' => $id] : ['name' => 'program_ID', 'label' => "$kind ID", 'value' => '', 'required' => true, 'maxLength' => 10],
            ['name' => 'program_Name', 'label' => "$kind name", 'value' => $program['name'] ?? '', 'required' => true, 'maxLength' => 100],
            ['name' => 'dept_ID', 'label' => 'Department', 'value' => $program['dept_ID'] ?? '',
                'options' => array_merge([['', 'Choose a department']], array_map(fn ($d) => [$d['dept_ID'], $d['dept_Name']], $depts))],
        ]],
    ];
    if ($program) {
        $courses = rows('SELECT course_ID, course_Name, course_Type FROM Course ' . ($kind === 'Minor' ? "WHERE course_Type = 'Undergraduate' " : '') . 'ORDER BY course_ID');
        $required = table("Courses required by {$program['name']}", "SELECT r.course_ID AS Course, c.course_Name AS Title, c.course_Credits AS Credits,
            c.course_Type AS Level, r.min_Grade_Req AS `Minimum grade` FROM $reqTable r JOIN Course c ON c.course_ID = r.course_ID WHERE r.$idCol = ? ORDER BY r.course_ID", [$id]);
        $required['action'] = ['label' => 'Remove', 'endpoint' => 'remove-program-course', 'column' => 'Course', 'field' => 'course_ID',
            'extra' => ['kind' => $kind, 'program_ID' => $id], 'disabled' => !$canUpdate, 'confirm' => "Remove this course from {$program['name']}?"];
        $blocks[] = $required;
        $blocks[] = ['type' => 'form', 'title' => "Add or change a required course", 'endpoint' => 'save-program-course', 'submit' => 'Save requirement', 'disabled' => !$canUpdate,
            'note' => 'Choosing a course that is already required changes its minimum grade. A program\'s courses are all undergraduate or all graduate.', 'fields' => [
            ['name' => 'kind', 'type' => 'hidden', 'value' => $kind],
            ['name' => 'program_ID', 'type' => 'hidden', 'value' => $id],
            ['name' => 'course_ID', 'label' => 'Course', 'value' => '',
                'options' => array_merge([['', 'Choose a course']], array_map(fn ($c) => [$c['course_ID'], "{$c['course_ID']} {$c['course_Name']}"], $courses))],
            ['name' => 'min_Grade_Req', 'label' => 'Minimum grade', 'value' => 'D', 'options' => gradeMinimumOptions()],
        ]];
    }
    $blocks[] = table($kind === 'Major' ? 'All majors' : 'All minors', "SELECT p.$idCol AS ID, p.$nameCol AS Name, d.dept_Name AS Department,
        (SELECT COUNT(*) FROM $reqTable r WHERE r.$idCol = p.$idCol) AS `Required courses`, (SELECT COUNT(*) FROM $declared s WHERE s.$idCol = p.$idCol) AS Students
      FROM $table p JOIN Department d ON d.dept_ID = p.dept_ID ORDER BY p.$nameCol");
    return ['title' => 'Edit majors & minors', 'subtitle' => $subtitle, 'blocks' => $blocks];
}

function viewFacultyDepartments(array $u, array $q): array
{
    $canUpdate = adminCanUpdate((int) $u['id']);
    $faculty = rows("SELECT f.faculty_ID, f.faculty_Type, CONCAT(u.first_Name, ' ', u.last_Name) AS name FROM Faculty f JOIN User u ON u.user_ID = f.faculty_ID ORDER BY u.last_Name, u.first_Name");
    $id = in_array((string) ($q['faculty_ID'] ?? ''), array_map(fn ($f) => (string) $f['faculty_ID'], $faculty), true) ? (string) $q['faculty_ID'] : '';
    $blocks = [['type' => 'filters', 'filters' => [['name' => 'faculty_ID', 'label' => 'Faculty member', 'value' => $id,
        'options' => array_merge([['', 'Choose a faculty member']], array_map(fn ($f) => [(string) $f['faculty_ID'], "{$f['name']} ({$f['faculty_Type']})"], $faculty))]]]];
    if ($id !== '') {
        $f = array_values(array_filter($faculty, fn ($x) => (string) $x['faculty_ID'] === $id))[0];
        $current = rows('SELECT dept_ID, percent_Time FROM Faculty_Department WHERE faculty_ID = ? ORDER BY percent_Time DESC, dept_ID', [$id]);
        $options = array_map(fn ($d) => [$d['dept_ID'], $d['dept_Name']], departments());
        $fields = [['name' => 'faculty_ID', 'type' => 'hidden', 'value' => $id]];
        foreach ([1, 2, 3] as $i) {
            if ($f['faculty_Type'] === 'Part-time' && $i > 1) break;
            $fields[] = ['name' => "dept_$i", 'label' => $i === 1 ? 'Main department' : ($i === 2 ? 'Second department (optional)' : 'Third department (optional)'),
                'value' => $current[$i - 1]['dept_ID'] ?? '', 'options' => array_merge([['', $i === 1 ? 'Choose…' : 'None']], $options)];
            $fields[] = ['name' => "percent_$i", 'label' => 'Share of time (%)', 'type' => 'number', 'min' => 1, 'max' => 100, 'step' => 1,
                'value' => isset($current[$i - 1]) ? (string) $current[$i - 1]['percent_Time'] : ''];
        }
        $blocks[] = ['type' => 'form', 'title' => "Departments of {$f['name']}", 'endpoint' => 'save-faculty-departments', 'submit' => 'Save departments', 'disabled' => !$canUpdate,
            'note' => ($f['faculty_Type'] === 'Part-time' ? 'Part-time faculty belong to exactly one department.' : 'Full-time faculty can belong to up to 3 departments.')
                . ' Shares of time must add up to 100%; leave them all blank to split 100, 75/25 or 60/20/20. A department cannot be removed while they teach, chair or advise in it.',
            'fields' => $fields];
        $blocks[] = table("Sections taught by {$f['name']}", "SELECT cs.CRN, cs.course_ID AS Course, c.dept_ID AS Department, s.semester_Name AS Semester
          FROM Course_Section cs JOIN Course c ON c.course_ID = cs.course_ID JOIN Semester s ON s.semester_ID = cs.semester_ID
          WHERE cs.faculty_ID = ? AND s.end_Date >= CURDATE() ORDER BY s.start_Date, cs.course_ID", [$id]);
    }
    $blocks[] = table('Faculty department membership', "SELECT f.faculty_ID AS ID, CONCAT(u.first_Name, ' ', u.last_Name) AS Faculty, f.faculty_Type AS Type,
        GROUP_CONCAT(CONCAT(fd.dept_ID, ' ', fd.percent_Time, '%') ORDER BY fd.percent_Time DESC, fd.dept_ID SEPARATOR ', ') AS Departments
      FROM Faculty f JOIN User u ON u.user_ID = f.faculty_ID LEFT JOIN Faculty_Department fd ON fd.faculty_ID = f.faculty_ID
      GROUP BY f.faculty_ID, u.first_Name, u.last_Name, f.faculty_Type ORDER BY u.last_Name, u.first_Name");
    return ['title' => 'Faculty departments', 'subtitle' => adminPageSubtitle($canUpdate, 'Assign faculty to departments. Each change is logged to the Audit Log under that faculty member.'), 'blocks' => $blocks];
}

function viewBuildingsRooms(array $u, array $q): array
{
    $canUpdate = adminCanUpdate((int) $u['id']);
    $buildings = rows('SELECT building_ID, building_Name, building_Usage FROM Building ORDER BY building_Name');
    $bId = in_array($q['building_ID'] ?? null, array_column($buildings, 'building_ID'), true) ? $q['building_ID'] : '';
    $b = $bId === '' ? null : array_values(array_filter($buildings, fn ($x) => $x['building_ID'] === $bId))[0];
    $rooms = $bId === '' ? [] : rows("SELECT r.room_ID, r.room_No, r.room_Type, COALESCE(l.seats, lb.work_Stations, o.no_Of_Desks) AS capacity
      FROM Room r LEFT JOIN Lecture l ON l.lecture_ID = r.room_ID LEFT JOIN Lab lb ON lb.lab_ID = r.room_ID LEFT JOIN Office o ON o.office_ID = r.room_ID
      WHERE r.building_ID = ? ORDER BY r.room_No", [$bId]);
    $rId = in_array($q['room_ID'] ?? null, array_column($rooms, 'room_ID'), true) ? $q['room_ID'] : '';
    $room = $rId === '' ? null : array_values(array_filter($rooms, fn ($x) => $x['room_ID'] === $rId))[0];
    $pickers = [['name' => 'building_ID', 'label' => 'Building', 'value' => $bId,
        'options' => array_merge([['', '— New building —']], array_map(fn ($x) => [$x['building_ID'], "{$x['building_Name']} ({$x['building_ID']})"], $buildings))]];
    if ($b) $pickers[] = ['name' => 'room_ID', 'label' => 'Room', 'value' => $rId,
        'options' => array_merge([['', '— New room —']], array_map(fn ($r) => [$r['room_ID'], "{$r['room_ID']} ({$r['room_Type']})"], $rooms))];
    $blocks = [
        ['type' => 'filters', 'filters' => $pickers],
        ['type' => 'form', 'title' => $b ? "Edit {$b['building_Name']}" : 'Create a building', 'endpoint' => 'save-building', 'submit' => $b ? 'Save building' : 'Create building',
            'disabled' => !$canUpdate, 'note' => 'The building ID never changes; rooms are named after it (for example ACB-104).', 'fields' => [
            $b ? ['name' => 'building_ID', 'type' => 'hidden', 'value' => $bId] : ['name' => 'building_ID', 'label' => 'Building ID (2–5 letters)', 'value' => '', 'required' => true, 'maxLength' => 5],
            ['name' => 'building_Name', 'label' => 'Name', 'value' => $b['building_Name'] ?? '', 'required' => true, 'maxLength' => 50],
            ['name' => 'building_Usage', 'label' => 'Usage (optional)', 'value' => (string) ($b['building_Usage'] ?? ''), 'maxLength' => 50],
        ]],
    ];
    if ($b) {
        $blocks[] = ['type' => 'form', 'title' => $room ? "Edit room $rId" : "Add a room to {$b['building_Name']}", 'endpoint' => 'save-room',
            'submit' => $room ? 'Save room' : 'Create room', 'disabled' => !$canUpdate,
            'note' => 'Capacity means seats for a lecture room, work stations for a lab, and desks for an office. Lecture rooms and labs are what Create section schedules into. A room in use keeps its type.',
            'fields' => [
            ['name' => 'building_ID', 'type' => 'hidden', 'value' => $bId],
            $room ? ['name' => 'room_No', 'type' => 'hidden', 'value' => $room['room_No']] : ['name' => 'room_No', 'label' => 'Room number', 'value' => '', 'required' => true, 'maxLength' => 6],
            ['name' => 'room_Type', 'label' => 'Room type', 'value' => $room['room_Type'] ?? 'Lecture', 'options' => [['Lecture', 'Lecture room'], ['Lab', 'Lab'], ['Office', 'Office']]],
            ['name' => 'capacity', 'label' => 'Capacity', 'type' => 'number', 'min' => 1, 'max' => 999, 'step' => 1, 'value' => isset($room) ? (string) $room['capacity'] : '', 'required' => true],
        ]];
        $blocks[] = table("Rooms in {$b['building_Name']}", "SELECT r.room_ID AS Room, r.room_Type AS Type, COALESCE(l.seats, lb.work_Stations, o.no_Of_Desks) AS Capacity,
            (SELECT COUNT(*) FROM Course_Section cs WHERE cs.room_ID = r.room_ID) + (SELECT COUNT(*) FROM Course_Section_Lab x WHERE x.lab_ID = r.room_ID) AS `Sections scheduled`
          FROM Room r LEFT JOIN Lecture l ON l.lecture_ID = r.room_ID LEFT JOIN Lab lb ON lb.lab_ID = r.room_ID LEFT JOIN Office o ON o.office_ID = r.room_ID
          WHERE r.building_ID = ? ORDER BY r.room_No", [$bId]);
    }
    $blocks[] = table('All buildings', "SELECT b.building_ID AS ID, b.building_Name AS Building, b.building_Usage AS `Usage`,
        SUM(r.room_Type = 'Lecture') AS `Lecture rooms`, SUM(r.room_Type = 'Lab') AS Labs, SUM(r.room_Type = 'Office') AS Offices
      FROM Building b LEFT JOIN Room r ON r.building_ID = b.building_ID GROUP BY b.building_ID, b.building_Name, b.building_Usage ORDER BY b.building_Name");
    return ['title' => 'Buildings & rooms', 'subtitle' => adminPageSubtitle($canUpdate, 'Create and update buildings and rooms. Changes are logged to the Audit Log.'), 'blocks' => $blocks];
}

// Read-only roster shown on Student records when no student is selected. Class standing uses the shared
// earned-credit calculation for undergraduates and the recorded year for graduate students.
function studentRoster(array $q): array
{
    $search = is_string($q['search'] ?? null) ? mb_substr(trim($q['search']), 0, 100) : '';
    $majors = rows('SELECT major_ID, major_Name FROM Major ORDER BY major_Name');
    $major = in_array($q['major'] ?? null, array_column($majors, 'major_ID'), true) ? $q['major'] : '';
    $status = in_array($q['status'] ?? null, ['Full-time', 'Part-time'], true) ? $q['status'] : '';
    $like = '%' . addcslashes($search, '%_\\') . '%';
    $students = rows("SELECT s.student_ID, CONCAT(u.first_Name, ' ', u.last_Name) AS name, l.user_Email,
        CONCAT_WS(', ', pm.major_Name, (SELECT GROUP_CONCAT(m.major_Name ORDER BY m.major_Name SEPARATOR ', ')
          FROM Student_Major sm JOIN Major m ON m.major_ID = sm.major_ID WHERE sm.student_ID = s.student_ID AND sm.major_ID <> s.major_ID)) AS majors,
        s.student_Type, s.student_Year, COALESCE(ug.undergraduate_Student_Type, g.graduate_Student_Type) AS load_Type
      FROM Student s JOIN User u ON u.user_ID = s.student_ID LEFT JOIN Login l ON l.user_ID = s.student_ID
      LEFT JOIN Major pm ON pm.major_ID = s.major_ID
      LEFT JOIN Undergraduate_Student ug ON ug.student_ID = s.student_ID LEFT JOIN Graduate_Student g ON g.student_ID = s.student_ID
      WHERE (? = '' OR CAST(s.student_ID AS CHAR) LIKE ? OR CONCAT(u.first_Name, ' ', u.last_Name) LIKE ? OR l.user_Email LIKE ?)
        AND (? = '' OR s.major_ID = ? OR EXISTS (SELECT 1 FROM Student_Major sm WHERE sm.student_ID = s.student_ID AND sm.major_ID = ?))
        AND (? = '' OR COALESCE(ug.undergraduate_Student_Type, g.graduate_Student_Type) = ?)
      ORDER BY u.last_Name, u.first_Name, s.student_ID", [$search, $like, $like, $like, $major, $major, $major, $status, $status]);
    $graduateYears = array_column(rows("SELECT DISTINCT student_Year FROM Student WHERE student_Type = 'Graduate' ORDER BY student_Year"), 'student_Year');
    $standings = array_merge(['Freshman', 'Sophomore', 'Junior', 'Senior'], $graduateYears);
    $standing = in_array($q['standing'] ?? null, $standings, true) ? $q['standing'] : '';
    $rows = [];
    foreach ($students as $s) {
        $year = $s['student_Type'] === 'Undergraduate' ? undergraduateClassYear(studentEarnedCredits((int) $s['student_ID'])) : $s['student_Year'];
        if ($standing !== '' && $year !== $standing) continue;
        $rows[] = [(int) $s['student_ID'], $s['name'], $s['user_Email'], $s['majors'], $s['student_Type'], $year, $s['load_Type']];
    }
    $select = fn ($name, $label, $value, $all, $options) => ['name' => $name, 'label' => $label, 'value' => $value, 'reload' => $name, 'keepOnReload' => true,
        'options' => array_merge([['', $all]], $options)];
    $filtered = $search !== '' || $major !== '' || $standing !== '' || $status !== '';
    return [
        ['type' => 'form', 'title' => 'Student roster', 'method' => 'view', 'submit' => 'Search', 'fields' => [
            ['name' => 'search', 'label' => 'Search by name, ID or campus email', 'value' => $search, 'maxLength' => 100, 'placeholder' => 'Name, 100001 or name@campus.edu'],
            $select('major', 'Major', $major, 'All majors', array_map(fn ($m) => [$m['major_ID'], $m['major_Name']], $majors)),
            $select('standing', 'Class standing', $standing, 'All class standings', array_map(fn ($y) => [$y, $y], $standings)),
            $select('status', 'Enrollment status', $status, 'Full-time and part-time', [['Full-time', 'Full-time'], ['Part-time', 'Part-time']]),
        ]],
        ['type' => 'table', 'title' => $filtered ? 'Matching students' : 'All students',
            'note' => "Select a student ID to open that student's records. Undergraduate class standing comes from posted earned credits; graduate students show their recorded year.",
            'columns' => ['Student ID', 'Student name', 'Campus email', 'Major', 'Level', 'Class standing', 'Enrollment status'],
            'rows' => $rows, 'link' => ['column' => 'Student ID', 'param' => 'student', 'label' => 'Open student records for'],
            'empty' => ['text' => 'No students match this search and these filters.', 'button' => 'Clear filters', 'params' => (object) []]],
    ];
}

function viewStudentRecords(array $u, array $q): array
{
    $canUpdate = adminCanUpdate((int) $u['id']);
    $term = is_string($q['student'] ?? null) ? trim($q['student']) : '';
    $find = ['type' => 'form', 'title' => 'Find a student', 'method' => 'view', 'submit' => 'Find',
        'fields' => [['name' => 'student', 'label' => 'Student ID or campus email', 'value' => $term, 'required' => true]]];
    $subtitle = adminPageSubtitle($canUpdate, "Manage a student's registrations, majors and minors, advisors and posted grades. Every change is logged to the Audit Log under that student.");
    if ($term === '') return ['title' => 'Student records', 'subtitle' => $subtitle, 'blocks' => [$find, ...studentRoster($q)]];
    $s = one("SELECT s.student_ID, s.student_Type, s.major_ID, CONCAT(u.first_Name, ' ', u.last_Name) AS name, l.user_Email
      FROM Student s JOIN User u ON u.user_ID = s.student_ID JOIN Login l ON l.user_ID = s.student_ID
      WHERE s.student_ID = ? OR l.user_Email = ?", [ctype_digit($term) ? (int) $term : 0, $term]);
    if (!$s) return ['title' => 'Student records', 'subtitle' => $subtitle, 'blocks' => [$find, ['type' => 'message', 'title' => 'Not found', 'message' => 'No student matches that ID or email.']]];
    $id = (int) $s['student_ID'];
    $who = ['student_ID' => $id];

    $registrations = table('Current and upcoming registrations', "SELECT cs.CRN, cs.course_ID AS Course, c.course_Name AS Title, c.course_Credits AS Credits,
        se.semester_Name AS Semester, IF(CURDATE() BETWEEN se.drop_Start AND se.drop_End, 'Open', CONCAT(se.drop_Start, ' to ', se.drop_End)) AS `Drop period`
      FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN JOIN Course c ON c.course_ID = cs.course_ID JOIN Semester se ON se.semester_ID = cs.semester_ID
      WHERE e.student_ID = ? AND e.grade IS NULL ORDER BY se.start_Date, cs.course_ID", [$id], 'A section can be dropped only during its drop period.');
    $registrations['action'] = ['label' => 'Drop', 'endpoint' => 'admin-drop-section', 'column' => 'CRN', 'extra' => $who, 'disabled' => !$canUpdate,
        'confirm' => "Drop this section from {$s['name']}'s schedule?"];

    $majors = table('Majors', "SELECT m.major_ID AS ID, m.major_Name AS Major, IF(m.major_ID = ?, 'Primary', 'Second') AS Role
      FROM Student_Major sm JOIN Major m ON m.major_ID = sm.major_ID WHERE sm.student_ID = ? ORDER BY m.major_ID = ? DESC", [$s['major_ID'], $id, $s['major_ID']]);
    $majors['action'] = ['label' => 'Drop', 'endpoint' => 'admin-drop-major', 'column' => 'ID', 'field' => 'major_ID', 'extra' => $who, 'disabled' => !$canUpdate,
        'confirm' => 'Drop this major?'];
    $minors = table('Minor', 'SELECT n.minor_ID AS ID, n.minor_Name AS Minor FROM Student_Minor sn JOIN Minor n ON n.minor_ID = sn.minor_ID WHERE sn.student_ID = ?', [$id]);
    $minors['action'] = ['label' => 'Drop', 'endpoint' => 'admin-drop-minor', 'column' => 'ID', 'field' => 'minor_ID', 'extra' => $who, 'disabled' => !$canUpdate, 'confirm' => 'Drop this minor?'];
    $level = $s['student_Type'];
    $majorOptions = array_map(fn ($m) => [$m['major_ID'], $m['major_Name']], array_values(array_filter(rows('SELECT major_ID, major_Name FROM Major ORDER BY major_Name'),
        fn ($m) => (findMajor($m['major_ID'])['level'] ?? null) === $level)));
    $minorOptions = array_map(fn ($n) => [$n['minor_ID'], $n['minor_Name']], rows('SELECT minor_ID, minor_Name FROM Minor ORDER BY minor_Name'));

    $advisors = table('Advisors', "SELECT a.faculty_ID AS ID, CONCAT(u.first_Name, ' ', u.last_Name) AS Advisor,
        (SELECT GROUP_CONCAT(fd.dept_ID SEPARATOR '/') FROM Faculty_Department fd WHERE fd.faculty_ID = a.faculty_ID) AS Departments, l.user_Email AS Email
      FROM Advisor a JOIN User u ON u.user_ID = a.faculty_ID JOIN Login l ON l.user_ID = a.faculty_ID WHERE a.student_ID = ? ORDER BY a.date_Of_Appointment", [$id]);
    $advisors['action'] = ['label' => 'Remove', 'endpoint' => 'remove-advisor', 'column' => 'ID', 'field' => 'faculty_ID', 'extra' => $who, 'disabled' => !$canUpdate, 'confirm' => 'Remove this advisor?'];
    $eligible = rows("SELECT f.faculty_ID, CONCAT(u.first_Name, ' ', u.last_Name) AS name, (SELECT COUNT(*) FROM Advisor a WHERE a.faculty_ID = f.faculty_ID) AS n,
        GROUP_CONCAT(DISTINCT fd.dept_ID SEPARATOR '/') AS depts
      FROM Faculty f JOIN User u ON u.user_ID = f.faculty_ID JOIN Faculty_Department fd ON fd.faculty_ID = f.faculty_ID
      WHERE f.faculty_Type = 'Full-time' AND fd.dept_ID IN (SELECT m.dept_ID FROM Student_Major sm JOIN Major m ON m.major_ID = sm.major_ID WHERE sm.student_ID = ?
          UNION SELECT n.dept_ID FROM Student_Minor sn JOIN Minor n ON n.minor_ID = sn.minor_ID WHERE sn.student_ID = ?)
        AND f.faculty_ID NOT IN (SELECT faculty_ID FROM Advisor WHERE student_ID = ?)
      GROUP BY f.faculty_ID, u.first_Name, u.last_Name ORDER BY u.last_Name", [$id, $id, $id]);

    $grades = table('Posted grades (transcript)', "SELECT h.CRN, h.course_ID AS Course, c.course_Name AS Title, se.semester_Name AS Semester, h.grade AS Grade
      FROM Student_History h JOIN Course c ON c.course_ID = h.course_ID JOIN Semester se ON se.semester_ID = h.semester_ID
      WHERE h.student_ID = ? ORDER BY se.start_Date, h.course_ID", [$id], 'A corrected grade updates the transcript and earned credits, and is logged.');
    $grades['action'] = ['label' => 'Change', 'endpoint' => 'admin-update-grade', 'column' => 'CRN', 'extra' => $who, 'disabled' => !$canUpdate,
        'select' => ['name' => 'grade', 'defaultColumn' => 'Grade', 'options' => array_map(fn ($g) => [$g, $g], VALID_GRADES)]];

    return ['title' => "Student records: {$s['name']}", 'subtitle' => $subtitle, 'blocks' => [
        $find,
        stats([['Student ID', $id], ['Email', $s['user_Email']], ['Level', $level]]),
        $registrations,
        $majors,
        ['type' => 'form', 'title' => 'Add a major', 'endpoint' => 'admin-add-major', 'submit' => 'Add major', 'disabled' => !$canUpdate,
            'note' => "Up to 2 majors at the student's level; not in the department of their minor.", 'fields' => [
            ['name' => 'student_ID', 'type' => 'hidden', 'value' => (string) $id],
            ['name' => 'major_ID', 'label' => 'Major', 'value' => '', 'options' => array_merge([['', 'Choose a major']], $majorOptions)]]],
        ['type' => 'form', 'title' => 'Change a major', 'endpoint' => 'admin-change-major', 'submit' => 'Change major', 'disabled' => !$canUpdate,
            'note' => 'Replaces one of the student\'s majors; changing the primary major makes the new one primary.', 'fields' => [
            ['name' => 'student_ID', 'type' => 'hidden', 'value' => (string) $id],
            ['name' => 'from_ID', 'label' => 'Current major', 'value' => '', 'options' => array_merge([['', 'Choose a current major']],
                array_map(fn ($r) => [$r[0], $r[1]], $majors['rows']))],
            ['name' => 'major_ID', 'label' => 'New major', 'value' => '', 'options' => array_merge([['', 'Choose a major']], $majorOptions)]]],
        $minors,
        ['type' => 'form', 'title' => 'Change a minor', 'endpoint' => 'admin-change-minor', 'submit' => 'Change minor', 'disabled' => !$canUpdate || !$minors['rows'],
            'fields' => [
            ['name' => 'student_ID', 'type' => 'hidden', 'value' => (string) $id],
            ['name' => 'from_ID', 'label' => 'Current minor', 'value' => '', 'options' => array_merge([['', $minors['rows'] ? 'Choose the current minor' : 'No minor declared']],
                array_map(fn ($r) => [$r[0], $r[1]], $minors['rows']))],
            ['name' => 'minor_ID', 'label' => 'New minor', 'value' => '', 'options' => array_merge([['', 'Choose a minor']], $minorOptions)]]],
        ['type' => 'form', 'title' => 'Add a minor', 'endpoint' => 'admin-add-minor', 'submit' => 'Add minor', 'disabled' => !$canUpdate || $level !== 'Undergraduate',
            'note' => 'Undergraduates only; one minor, outside the departments of their majors.', 'fields' => [
            ['name' => 'student_ID', 'type' => 'hidden', 'value' => (string) $id],
            ['name' => 'minor_ID', 'label' => 'Minor', 'value' => '', 'options' => array_merge([['', 'Choose a minor']], $minorOptions)]]],
        $advisors,
        ['type' => 'form', 'title' => 'Assign an advisor', 'endpoint' => 'assign-advisor', 'submit' => 'Assign advisor', 'disabled' => !$canUpdate,
            'note' => 'Full-time faculty in a department of the student\'s majors or minor. A student has at most 2 advisors; an advisor has at most 15 advisees.', 'fields' => [
            ['name' => 'student_ID', 'type' => 'hidden', 'value' => (string) $id],
            ['name' => 'faculty_ID', 'label' => 'Advisor', 'value' => '', 'options' => array_merge([['', 'Choose a faculty member']],
                array_map(fn ($f) => [(string) $f['faculty_ID'], "{$f['name']} ({$f['depts']}, {$f['n']} of " . MAX_ADVISEES . ' advisees)'], $eligible))]]],
        $grades,
    ]];
}
