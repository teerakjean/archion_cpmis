<?php
/**
 * ARCHION CWIMS — config/database.php
 *
 * Central database configuration and connection helper.
 *
 * Usage (from any page):
 *   require_once __DIR__ . '/config/database.php';
 *   $pdo = db();
 *
 * Settings are read from environment variables first, then fall back to the
 * defaults below. On a shared host, either edit the defaults or set the
 * variables (CWIMS_DB_HOST, CWIMS_DB_NAME, CWIMS_DB_USER, CWIMS_DB_PASS).
 * Never commit real production credentials to version control.
 */

declare(strict_types=1);

if (!defined('CWIMS_BOOTSTRAPPED')) {
    define('CWIMS_BOOTSTRAPPED', true);

    // -----------------------------------------------------------
    // DATABASE SETTINGS
    // -----------------------------------------------------------
    define('DB_HOST',    getenv('CWIMS_DB_HOST') ?: 'localhost');
    define('DB_PORT',    getenv('CWIMS_DB_PORT') ?: '3306');
    define('DB_NAME',    getenv('CWIMS_DB_NAME') ?: 'archion_cwims');
    define('DB_USER',    getenv('CWIMS_DB_USER') ?: 'root');
    define('DB_PASS',    getenv('CWIMS_DB_PASS') ?: '');
    define('DB_CHARSET', 'utf8mb4');

    // -----------------------------------------------------------
    // APPLICATION SETTINGS
    // -----------------------------------------------------------
    define('APP_NAME',  'ARCHION CWIMS');
    define('APP_ENV',   getenv('CWIMS_ENV') ?: 'development');   // development | production
    define('APP_TZ',    'Asia/Manila');

    // Landing pages after login (see FR-03: role-specific dashboards)
    define('REDIRECT_ADMIN', 'admin/dashboard.php');
    define('REDIRECT_STAFF', 'staff/dashboard.php');
    define('REDIRECT_PM',    'project_manager/dashboard.php');

    // Role keys stored in roles.role_key (the only three roles in the system)
    define('ROLE_ADMIN', 'admin');
    define('ROLE_STAFF', 'staff');                         // displayed as "Staff (Site Engineer)"
    define('ROLE_PM',    'project_manager');

    // Login protection
    define('MAX_LOGIN_ATTEMPTS', 5);
    define('LOGIN_LOCKOUT_SECS', 300);

    // Idle session timeout (seconds)
    define('SESSION_TIMEOUT', 1800);

    date_default_timezone_set(APP_TZ);

    // Show errors while developing; log only in production.
    if (APP_ENV === 'production') {
        ini_set('display_errors', '0');
        error_reporting(E_ALL);
        ini_set('log_errors', '1');
    } else {
        ini_set('display_errors', '1');
        error_reporting(E_ALL);
    }
}

/**
 * Returns a shared PDO connection (created on first use).
 *
 * @throws PDOException if the connection cannot be established.
 */
function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        DB_HOST, DB_PORT, DB_NAME, DB_CHARSET
    );

    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+08:00'",
    ]);

    return $pdo;
}

/**
 * Writes an entry to the audit log (FR-19, AT-12).
 * Never throws: a logging failure must not break the user's action.
 */
function audit_log(?int $userId, string $action, string $entity = '', ?int $recordId = null, string $remarks = ''): void
{
    try {
        $stmt = db()->prepare(
            'INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks, ip_address)
             VALUES (:u, :a, :e, :r, :m, :ip)'
        );
        $stmt->execute([
            ':u'  => $userId,
            ':a'  => $action,
            ':e'  => $entity !== '' ? $entity : null,
            ':r'  => $recordId,
            ':m'  => $remarks !== '' ? $remarks : null,
            ':ip' => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (Throwable $e) {
        error_log('[CWIMS audit_log] ' . $e->getMessage());
    }
}