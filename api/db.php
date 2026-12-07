<?php
// MySQL connection (PDO) and small query helpers shared by the whole API.
// Connection settings come from /etc/campus-connect/config.php on the server
// (written by deploy/lightsail-setup.sh), then environment variables, then local defaults
// (user campus, password campus, MySQL on 127.0.0.1) for testing on your own computer.
declare(strict_types=1);

// A broken rule or bad input. The message is shown to the user (HTTP 422).
class RuleError extends Exception {}

function fail(string $message): never
{
    throw new RuleError($message);
}

function config(): array
{
    static $config = null;
    if ($config === null) {
        $file = getenv('CAMPUS_CONFIG') ?: '/etc/campus-connect/config.php';
        $fromFile = is_readable($file) ? require $file : [];
        $config = [
            'host' => $fromFile['host'] ?? (getenv('DB_HOST') ?: '127.0.0.1'),
            'port' => (int) ($fromFile['port'] ?? (getenv('DB_PORT') ?: 3306)),
            'socket' => $fromFile['socket'] ?? (getenv('DB_SOCKET') ?: '/tmp/mysql.sock'),
            'user' => $fromFile['user'] ?? (getenv('DB_USER') ?: 'campus'),
            'password' => $fromFile['password'] ?? (getenv('DB_PASSWORD') !== false ? getenv('DB_PASSWORD') : 'campus'),
            'database' => $fromFile['database'] ?? (getenv('DB_NAME') ?: 'campus_connect'),
            'campus_mail_recovery' => ($fromFile['campus_mail_recovery'] ?? false) === true,
            // Set only on a server whose database holds fictional demonstration records (the class site).
            'fictional_demo_data' => ($fromFile['fictional_demo_data'] ?? false) === true,
            // Real outbound mail (api/mail.php sendRealMail): off unless the server's config file sets a user,
            // password and From address. Defaults to Gmail SMTP with STARTTLS.
            'smtp_host' => (string) ($fromFile['smtp_host'] ?? 'smtp.gmail.com'),
            'smtp_port' => (int) ($fromFile['smtp_port'] ?? 587),
            'smtp_user' => (string) ($fromFile['smtp_user'] ?? ''),
            'smtp_password' => (string) ($fromFile['smtp_password'] ?? ''),
            'smtp_from' => (string) ($fromFile['smtp_from'] ?? ''),
            'smtp_from_name' => (string) ($fromFile['smtp_from_name'] ?? 'Harvest Hill University'),
        ];
    }
    return $config;
}

function db(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $c = config();

        $dsn = $c['host'] === 'localhost'
            ? "mysql:unix_socket={$c['socket']};dbname={$c['database']};charset=utf8mb4"
            : "mysql:host={$c['host']};port={$c['port']};dbname={$c['database']};charset=utf8mb4";

        $pdo = new PDO(
            $dsn,
            $c['user'],
            $c['password'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
    }

    return $pdo;
}

// Runs a prepared statement. Every value is sent as a parameter, never pasted into the SQL.
function run(string $sql, array $params = []): PDOStatement
{
    $stmt = db()->prepare($sql);
    foreach (array_values($params) as $i => $value) {
        $stmt->bindValue($i + 1, $value, match (true) {
            is_int($value) => PDO::PARAM_INT,
            $value === null => PDO::PARAM_NULL,
            default => PDO::PARAM_STR,
        });
    }
    $stmt->execute();
    return $stmt;
}

// All rows as associative arrays.
function rows(string $sql, array $params = []): array
{
    return run($sql, $params)->fetchAll();
}

// The first row, or null.
function one(string $sql, array $params = []): ?array
{
    $row = run($sql, $params)->fetch();
    return $row === false ? null : $row;
}

// Runs $work inside a transaction: everything is saved, or nothing is.
function transaction(callable $work): mixed
{
    $pdo = db();
    // Nested call (an Admin action reusing a Student action): run inside the caller's transaction,
    // so the change and its audit record commit or roll back together.
    if ($pdo->inTransaction()) return $work();
    $pdo->beginTransaction();
    try {
        $result = $work();
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
