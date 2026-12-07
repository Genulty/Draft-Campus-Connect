<?php
// Major and minor changes (S-R24 to S-R30, A-R37 to A-R40). A student declares, changes or drops a major or minor
// by submitting a request; nothing changes on their record until a Read-Write admin approves it. Approval applies
// the same Student rules (S-F19 to S-F23) and syncs advisors, exactly as the direct Student action used to.
declare(strict_types=1);

// Student endpoint => [label, function that applies it, form keys it uses].
const PROGRAM_REQUESTS = [
    'add-major' => ['Add major', 'addMajor', ['major_ID']],
    'change-major' => ['Change major', 'changeMajor', ['from_ID', 'major_ID']],
    'drop-major' => ['Drop major', 'dropMajor', ['major_ID']],
    'add-minor' => ['Add minor', 'addMinor', ['minor_ID']],
    'change-minor' => ['Change minor', 'changeMinor', ['from_ID', 'minor_ID']],
    'drop-minor' => ['Drop minor', 'dropMinor', ['minor_ID']],
];

function programName(string $id): string
{
    $row = one('SELECT major_Name AS name FROM Major WHERE major_ID = ? UNION SELECT minor_Name FROM Minor WHERE minor_ID = ?', [$id, $id]);
    return $row['name'] ?? $id;
}

// The request's form values, and what it would change (from and to program IDs).
function programRequestParts(string $action, array $form): array
{
    [, , $keys] = PROGRAM_REQUESTS[$action];
    $payload = [];
    foreach ($keys as $key) $payload[$key] = is_string($form[$key] ?? null) ? trim($form[$key]) : '';
    $target = $payload['major_ID'] ?? $payload['minor_ID'];
    $from = str_starts_with($action, 'change-') ? $payload['from_ID'] : (str_starts_with($action, 'drop-') ? $target : null);
    $to = str_starts_with($action, 'drop-') ? null : $target;
    return [$payload, $from, $to];
}

// Student: submit a request. It is checked now with the real rules (the change is tried and always rolled back),
// so an invalid request is refused immediately; approval checks the rules again.
function submitProgramRequest(int $studentId, string $action, array $form): array
{
    [$label, $function] = PROGRAM_REQUESTS[$action];
    [$payload, $from, $to] = programRequestParts($action, $form);
    if (one("SELECT 1 AS ok FROM Program_Change_Request WHERE student_ID = ? AND status = 'Pending'", [$studentId])) {
        fail('You already have a request waiting for approval. Cancel it below or wait for an administrator to review it.');
    }
    $db = db();
    $db->beginTransaction();
    try {
        $function($studentId, $payload);
    } finally {
        $db->rollBack();
    }
    run('INSERT INTO Program_Change_Request (student_ID, request_Type, from_ID, to_ID) VALUES (?, ?, ?, ?)', [$studentId, $label, $from, $to]);
    $what = match (true) {
        $from !== null && $to !== null => programName($from) . ' to ' . programName($to),
        default => programName((string) ($to ?? $from)),
    };
    return ['message' => "Your request ($label: $what) was sent for approval. Your record changes once an administrator approves it."];
}

function cancelProgramRequest(int $studentId, array $form): array
{
    $id = filter_var($form['request_ID'] ?? null, FILTER_VALIDATE_INT);
    $request = $id === false ? null : one("SELECT request_ID FROM Program_Change_Request WHERE request_ID = ? AND student_ID = ? AND status = 'Pending'", [$id, $studentId]);
    if (!$request) fail('That request is not waiting for approval.');
    run("UPDATE Program_Change_Request SET status = 'Cancelled', reviewed_At = NOW() WHERE request_ID = ?", [$id]);
    return ['message' => 'Your request was cancelled.'];
}

// Admin: approve (apply with the Student rules and log it) or reject a pending request.
function reviewProgramRequest(int $adminId, array $form): array
{
    return transaction(function () use ($adminId, $form) {
        $id = filter_var($form['request_ID'] ?? null, FILTER_VALIDATE_INT);
        $r = $id === false ? null : one("SELECT r.request_ID, r.student_ID, r.request_Type, r.from_ID, r.to_ID, CONCAT(u.first_Name, ' ', u.last_Name) AS name
          FROM Program_Change_Request r JOIN User u ON u.user_ID = r.student_ID WHERE r.request_ID = ? AND r.status = 'Pending' FOR UPDATE", [$id]);
        if (!$r) fail('That request is no longer waiting for approval.');
        $decision = $form['decision'] ?? '';
        if (!in_array($decision, ['Approve', 'Reject'], true)) fail('Choose Approve or Reject.');
        $what = "{$r['request_Type']}: " . trim(($r['from_ID'] ? programName($r['from_ID']) : '') . ($r['from_ID'] && $r['to_ID'] ? ' to ' : '') . ($r['to_ID'] ? programName($r['to_ID']) : ''));
        if ($decision === 'Reject') {
            run("UPDATE Program_Change_Request SET status = 'Rejected', reviewed_By = ?, reviewed_At = NOW() WHERE request_ID = ?", [$adminId, $id]);
            return ['message' => "Rejected {$r['name']}'s request ($what)."];
        }
        $action = array_search($r['request_Type'], array_combine(array_keys(PROGRAM_REQUESTS), array_column(PROGRAM_REQUESTS, 0)), true);
        [, $function, $keys] = PROGRAM_REQUESTS[$action];
        $kind = str_ends_with($action, 'major') ? 'major_ID' : 'minor_ID';
        $payload = [$kind => (string) ($r['to_ID'] ?? $r['from_ID'])];
        if (in_array('from_ID', $keys, true)) $payload['from_ID'] = (string) $r['from_ID'];
        $result = asAdmin(fn () => $function((int) $r['student_ID'], $payload));
        logUpdate($adminId, $r['to_ID'] && $r['from_ID'] ? 'Update' : ($r['to_ID'] ? 'Create' : 'Delete'),
            $kind === 'major_ID' ? 'Student_Major' : 'Student_Minor', $r['from_ID'], $r['to_ID'], (int) $r['student_ID']);
        run("UPDATE Program_Change_Request SET status = 'Approved', reviewed_By = ?, reviewed_At = NOW() WHERE request_ID = ?", [$adminId, $id]);
        return ['message' => "Approved {$r['name']}'s request. " . $result['message']];
    });
}

function viewProgramRequests(array $u, array $q): array
{
    $canUpdate = adminCanUpdate((int) $u['id']);
    $pending = table('Waiting for approval', "SELECT r.request_ID AS Request, r.student_ID AS `Student ID`, CONCAT(u.first_Name, ' ', u.last_Name) AS Student,
        r.request_Type AS `Request type`, COALESCE(fm.major_Name, fn.minor_Name, '—') AS `From`, COALESCE(tm.major_Name, tn.minor_Name, '—') AS `To`,
        DATE_FORMAT(r.requested_At, '%b %e, %Y %l:%i %p') AS Submitted
      FROM Program_Change_Request r JOIN User u ON u.user_ID = r.student_ID
      LEFT JOIN Major fm ON fm.major_ID = r.from_ID LEFT JOIN Minor fn ON fn.minor_ID = r.from_ID
      LEFT JOIN Major tm ON tm.major_ID = r.to_ID LEFT JOIN Minor tn ON tn.minor_ID = r.to_ID
      WHERE r.status = 'Pending' ORDER BY r.requested_At, r.request_ID", [],
        'Approving applies the change with the usual rules (level, 2 majors, 1 minor, no minor in a major\'s department) and updates advisors.');
    $pending['action'] = ['label' => 'Submit', 'endpoint' => 'review-program-request', 'column' => 'Request', 'field' => 'request_ID', 'disabled' => !$canUpdate,
        'select' => ['name' => 'decision', 'options' => [['Approve', 'Approve'], ['Reject', 'Reject']]]];
    $recent = table('Recently reviewed', "SELECT r.request_ID AS Request, CONCAT(u.first_Name, ' ', u.last_Name) AS Student, r.request_Type AS `Request type`,
        COALESCE(fm.major_Name, fn.minor_Name, '—') AS `From`, COALESCE(tm.major_Name, tn.minor_Name, '—') AS `To`, r.status AS Status,
        COALESCE(CONCAT(a.first_Name, ' ', a.last_Name), 'Student') AS `Reviewed by`, DATE_FORMAT(r.reviewed_At, '%b %e, %Y %l:%i %p') AS `Reviewed on`
      FROM Program_Change_Request r JOIN User u ON u.user_ID = r.student_ID LEFT JOIN User a ON a.user_ID = r.reviewed_By
      LEFT JOIN Major fm ON fm.major_ID = r.from_ID LEFT JOIN Minor fn ON fn.minor_ID = r.from_ID
      LEFT JOIN Major tm ON tm.major_ID = r.to_ID LEFT JOIN Minor tn ON tn.minor_ID = r.to_ID
      WHERE r.status <> 'Pending' ORDER BY r.reviewed_At DESC, r.request_ID DESC LIMIT 20");
    return ['title' => 'Major & minor requests', 'subtitle' => $canUpdate
        ? 'Students request major and minor changes; their record changes only when you approve. Approvals are logged to the Audit Log.' : READ_ONLY_NOTICE,
        'blocks' => [$pending, $recent]];
}
