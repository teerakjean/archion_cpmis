<?php
/*
 * ARCHION access guard. Include at the top of every protected page:
 *   require_once __DIR__ . '/../config/auth.php';
 * Requires a signed-in, active session. Pages inside admin/, project_manager/
 * or site_engineer/ are also limited to that role.
 */

if (is_file(__DIR__ . '/database.php')) require_once __DIR__ . '/database.php';

foreach (['DB_HOST' => 'localhost', 'DB_NAME' => 'archion_cwims', 'DB_USER' => 'root', 'DB_PASS' => '', 'SESSION_TIMEOUT' => 1800] as $k => $v) {
    if (!defined($k)) define($k, $v);
}

if (!function_exists('db')) {
    function db(): PDO {
        static $pdo = null;
        if ($pdo === null) {
            $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        }
        return $pdo;
    }
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
    session_start();
}

function current_user(): ?array {
    return $_SESSION['user'] ?? null;
}

function has_permission(string $key): bool {
    return in_array($key, $_SESSION['user']['permissions'] ?? [], true);
}

function deny_access(): void {
    http_response_code(403);
    exit('You do not have access to this page.');
}

function require_login(): void {
    if (empty($_SESSION['user'])) {
        header('Location: ../login.php');
        exit;
    }
    if (time() - (int)($_SESSION['last'] ?? 0) >= SESSION_TIMEOUT) {
        $_SESSION = [];
        session_destroy();
        header('Location: ../login.php?expired=1');
        exit;
    }
    $_SESSION['last'] = time();
}

/** require_role('admin') or require_role('admin', 'project_manager') */
function require_role(string|array ...$roles): array {
    require_login();
    $allowed = [];
    array_walk_recursive($roles, function ($r) use (&$allowed) { $allowed[] = strtolower($r); });
    if (!in_array($_SESSION['user']['role'], $allowed, true)) deny_access();
    return $_SESSION['user'];
}

function require_permission(string $key): void {
    require_login();
    if (!has_permission($key)) deny_access();
}

require_login();

// Limit each role folder to its own role
$folderRoles = ['admin' => 'admin', 'project_manager' => 'project_manager', 'site_engineer' => 'staff', 'staff' => 'staff'];
$folder = basename(dirname($_SERVER['SCRIPT_FILENAME']));
if (isset($folderRoles[$folder])) require_role($folderRoles[$folder]);