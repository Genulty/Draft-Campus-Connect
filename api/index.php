<?php
// Campus Connect API. Every request to /api/... comes here (nginx + PHP-FPM on the server,
// or PHP's built-in server for local testing) and is answered with JSON.
//
//   Local testing:  php -S 127.0.0.1:3000 -t public api/index.php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

// With PHP's built-in server, let it serve the website's files (public/) itself.
if (PHP_SAPI === 'cli-server' && !str_starts_with($path, '/api/')) {
    return false;
}

require __DIR__ . '/db.php';
require __DIR__ . '/actions.php';
require __DIR__ . '/accounts.php';
require __DIR__ . '/student.php';
require __DIR__ . '/mail.php';
require __DIR__ . '/views.php';
require __DIR__ . '/admin-manage.php';
require __DIR__ . '/attendance-records.php';
require __DIR__ . '/program-requests.php';

// Presentation metadata only; never an activation path for synthetic reporting.
function portalEnvironment(): array
{
    if (getenv('CAMPUS_STAT_DEMO') !== '1') return ['demo' => false];
    $verified = statSyntheticVerified();
    $date = one('SELECT CURDATE() AS value')['value'];
    statCloseSyntheticSnapshot();
    return ['demo' => true, 'synthetic_verified' => $verified, 'evaluation_date' => $date, 'generated_at' => (new DateTimeImmutable('now', new DateTimeZone('America/New_York')))->format(DATE_ATOM)];
}

function respond(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Unexpected errors: log the details for the server, show a plain message to the user.
set_exception_handler(function (Throwable $e) {
    if ($e instanceof StatAccessError) respond(403, ['error' => $e->getMessage()]);
    if ($e instanceof RuleError) respond(422, ['error' => $e->getMessage()]);
    error_log('Campus Connect API error (' . get_class($e) . ')');
    respond(500, ['error' => 'Something went wrong. Please try again.']);
});

// Sessions: a cookie scripts can't read, kept for 8 hours, sent only over HTTPS when the site uses it.
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
ini_set('session.gc_maxlifetime', '28800');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.use_trans_sid', '0');
session_name('campus_connect');
session_set_cookie_params(['lifetime' => 28800, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
session_start();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$body = json_decode(file_get_contents('php://input') ?: '[]', true);
if (!is_array($body)) $body = [];
$user = $_SESSION['user'] ?? null;

function requireUser(?array $user): array
{
    $validated = authenticatedSession($user);
    if (!$validated) respond(401, ['error' => 'Sign in again to continue.']);
    return $validated;
}

// ---------- Routes ----------
switch (true) {
    // Sign in / sign out / who am I
    case $method === 'POST' && $path === '/api/login':
        [$status, $response] = signIn($body);
        respond($status, $response);

    case $method === 'POST' && $path === '/api/logout':
        $_SESSION = [];
        session_destroy();
        respond(200, ['ok' => true]);

    case $method === 'GET' && $path === '/api/me':
        respond(200, ['user' => requireUser($user)]);

    // Welcome page (numbers and the master schedule) and password reset (public). New accounts are created by an admin (create-user below).
    case $method === 'GET' && $path === '/api/welcome':
        respond(200, welcomeInfo() + ['environment' => portalEnvironment()]);

    case $method === 'GET' && $path === '/api/master-schedule':
        respond(200, ['blocks' => masterSchedule($_GET)]);

    case $method === 'GET' && $path === '/api/major-browser':
        respond(200, ['blocks' => publicMajorBrowser($_GET)]);

    // Forgot password: email a code, check the code (or the emailed link), then choose a new password.
    case $method === 'POST' && $path === '/api/reset/request':
        respond(200, requestForgotReset($body));

    case $method === 'POST' && $path === '/api/reset/verify':
        respond(200, isset($body['token']) ? verifyResetLink($body) : verifyForgotCode($body));

    case $method === 'POST' && $path === '/api/reset/complete':
        respond(200, finishReset($body));

    // A student locked out of their campus inbox submits a personal email for admin approval.
    case $method === 'POST' && $path === '/api/reset/recovery-email':
        respond(200, requestRecoveryEmail($body));

    // Local-demo mail requires an authenticated owner; ID/DOB never authorize access.
    case $method === 'POST' && $path === '/api/demo-mail':
        respond(200, demoMail($body));

    case $method === 'GET' && $path === '/api/stat/export':
        statExport(requireUser($user), $_GET);

    // Dashboard pages for the signed-in user's role
    case $method === 'GET' && $path === '/api/views':
        respond(200, ['views' => viewsFor(requireUser($user)['role']), 'environment' => portalEnvironment()]);

    case $method === 'GET' && preg_match('#^/api/views/([a-z-]+)$#', $path, $m) === 1:
        $page = buildView(requireUser($user), $m[1], $_GET);
        if ($page === null) respond(404, ['error' => 'That page is not available for your role.']);
        respond(200, $page);

    // Actions that change the database, each limited to the roles allowed to make them
    case $method === 'POST' && preg_match('#^/api/actions/([a-z-]+)$#', $path, $m) === 1:
        $user = requireUser($user);
        $everyone = ['Student', 'Faculty', 'Admin', 'StatDept'];
        $allowed = [
            'add-section' => ['Student'], 'drop-section' => ['Student'],
            'add-major' => ['Student'], 'change-major' => ['Student'], 'drop-major' => ['Student'],
            'add-minor' => ['Student'], 'change-minor' => ['Student'], 'drop-minor' => ['Student'],
            'cancel-program-request' => ['Student'], 'review-program-request' => ['Admin'],
            'admin-change-major' => ['Admin'], 'admin-change-minor' => ['Admin'],
            'update-address' => $everyone, 'request-password-change' => $everyone,
            'verify-password-code' => $everyone, 'complete-password-change' => $everyone,
            'create-course' => ['Admin'], 'create-section' => ['Admin'], 'create-user' => ['Admin'], 'send-password-reset' => ['Admin'],
            'admin-set-password' => ['Admin'],
            'record-attendance' => ['Faculty'], 'record-grade' => ['Faculty'],
            'upsert-department' => ['Admin'], 'reassign-faculty' => ['Admin'], 'update-section-time-slot' => ['Admin'],
            'cancel-section' => ['Admin'], 'register-student' => ['Admin'], 'place-hold' => ['Admin'],
            'remove-hold' => ['Admin'], 'update-user-info' => ['Admin'], 'review-recovery-email' => ['Admin'],
            'update-course' => ['Admin'], 'save-prerequisite' => ['Admin'], 'remove-prerequisite' => ['Admin'],
            'save-program' => ['Admin'], 'save-program-course' => ['Admin'], 'remove-program-course' => ['Admin'],
            'save-faculty-departments' => ['Admin'], 'save-building' => ['Admin'], 'save-room' => ['Admin'],
            'admin-drop-section' => ['Admin'], 'admin-add-major' => ['Admin'], 'admin-drop-major' => ['Admin'],
            'admin-add-minor' => ['Admin'], 'admin-drop-minor' => ['Admin'], 'assign-advisor' => ['Admin'],
            'remove-advisor' => ['Admin'], 'admin-update-grade' => ['Admin'],
        ];
        if (!in_array($user['role'], $allowed[$m[1]] ?? [], true)) respond(403, ['error' => 'Your role cannot do that.']);
        // A-F2 applies to all Admin-only actions. Own-account actions remain available to every role.
        if ($allowed[$m[1]] === ['Admin'] && !adminCanUpdate((int) $user['id'])) {
            respond(403, ['error' => 'Your security level is Read-Only: you can view records but not change them.']);
        }
        respond(200, match ($m[1]) {
            'add-section' => addSection($user['id'], registrationCrn($body['CRN'] ?? null)),
            'drop-section' => dropSection($user['id'], registrationCrn($body['CRN'] ?? null)),
            'add-major' => submitProgramRequest((int) $user['id'], 'add-major', $body),  // a request an Admin approves
            'change-major' => submitProgramRequest((int) $user['id'], 'change-major', $body),  // a request an Admin approves
            'drop-major' => submitProgramRequest((int) $user['id'], 'drop-major', $body),  // a request an Admin approves
            'add-minor' => submitProgramRequest((int) $user['id'], 'add-minor', $body),  // a request an Admin approves
            'change-minor' => submitProgramRequest((int) $user['id'], 'change-minor', $body),  // a request an Admin approves
            'drop-minor' => submitProgramRequest((int) $user['id'], 'drop-minor', $body),  // a request an Admin approves
            'update-address' => updateAddress($user['id'], $body),
            'request-password-change' => requestPasswordChange($user['id'], $body),
            'verify-password-code' => verifyPasswordChangeCode($user['id'], $body),
            'complete-password-change' => finishReset($body, $user['id']),
            'create-course' => createCourse($user['id'], $body),
            'create-section' => createSection($user['id'], $body),
            'create-user' => createUser($user['id'], $body),
            'send-password-reset' => adminSendReset($user['id'], $body),
            'admin-set-password' => adminSetPassword((int) $user['id'], $body),
            'record-attendance' => recordAttendance($user['id'], $body),
            'record-grade' => recordGrade($user['id'], $body),
            'upsert-department' => upsertDepartment((int) $user['id'], $body),
            'reassign-faculty' => reassignFaculty((int) $user['id'], $body),
            'update-section-time-slot' => updateSectionTimeSlot((int) $user['id'], $body),
            'cancel-section' => cancelSection((int) $user['id'], $body),
            'register-student' => adminRegister((int) $user['id'], $body),
            'place-hold' => placeHold((int) $user['id'], $body),
            'remove-hold' => removeHold((int) $user['id'], $body),
            'update-user-info' => updateUserInfo((int) $user['id'], $body),
            'review-recovery-email' => reviewRecoveryEmail((int) $user['id'], $body),
            'update-course' => updateCourse((int) $user['id'], $body),
            'save-prerequisite' => savePrerequisite((int) $user['id'], $body),
            'remove-prerequisite' => removePrerequisite((int) $user['id'], $body),
            'save-program' => saveProgram((int) $user['id'], $body),
            'save-program-course' => saveProgramCourse((int) $user['id'], $body),
            'remove-program-course' => removeProgramCourse((int) $user['id'], $body),
            'save-faculty-departments' => saveFacultyDepartments((int) $user['id'], $body),
            'save-building' => saveBuilding((int) $user['id'], $body),
            'save-room' => saveRoom((int) $user['id'], $body),
            'admin-drop-section' => adminDropSection((int) $user['id'], $body),
            'admin-add-major' => adminProgramChange((int) $user['id'], $body, 'add-major'),
            'admin-drop-major' => adminProgramChange((int) $user['id'], $body, 'drop-major'),
            'admin-add-minor' => adminProgramChange((int) $user['id'], $body, 'add-minor'),
            'admin-drop-minor' => adminProgramChange((int) $user['id'], $body, 'drop-minor'),
            'admin-change-major' => adminProgramChange((int) $user['id'], $body, 'change-major'),
            'admin-change-minor' => adminProgramChange((int) $user['id'], $body, 'change-minor'),
            'cancel-program-request' => cancelProgramRequest((int) $user['id'], $body),
            'review-program-request' => reviewProgramRequest((int) $user['id'], $body),
            'assign-advisor' => assignAdvisor((int) $user['id'], $body),
            'remove-advisor' => removeAdvisor((int) $user['id'], $body),
            'admin-update-grade' => adminUpdateGrade((int) $user['id'], $body),
        });

    default:
        respond(404, ['error' => 'Not found.']);
}
