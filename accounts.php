<?php
/*
 * ARCHION admin accounts & messages (FR-03, Accounts & Messages Module)
 * Aligned with _sidebar.php, dashboard.php, roles.php, and workers.php.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('Admin');
require_once __DIR__ . '/_sidebar.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

/* ---- database connection (same fallback pattern as dashboard.php) ---- */
$dbConfig = __DIR__ . '/../config/database.php';
if (!function_exists('db') && is_file($dbConfig)) {
    require_once $dbConfig;
}
foreach (['DB_HOST' => 'localhost', 'DB_NAME' => 'archion_cwims', 'DB_USER' => 'root', 'DB_PASS' => ''] as $k => $v) {
    if (!defined($k)) {
        define($k, $v);
    }
}
if (!function_exists('db')) {
    function db(): PDO
    {
        static $pdo = null;
        if ($pdo === null) {
            $pdo = new PDO(
                'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]
            );
        }
        return $pdo;
    }
}

try {
    db()->exec("SET time_zone = '" . date('P') . "'");
} catch (Throwable $e) {
    error_log('[ARCHION accounts] time_zone: ' . $e->getMessage());
}

/* ---- small helpers ---- */
if (!function_exists('h')) {
    function h($v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('nice')) {
    function nice($s): string
    {
        return ucfirst(str_replace('_', ' ', (string)$s));
    }
}
if (!function_exists('dfmt')) {
    function dfmt($d): string
    {
        return $d ? date('M j, Y', strtotime($d)) : '—';
    }
}
if (!function_exists('user_initials')) {
    function user_initials(string $name): string
    {
        $p = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY);
        if (!$p) return '?';
        $out = mb_substr($p[0], 0, 1);
        if (count($p) > 1) $out .= mb_substr(end($p), 0, 1);
        return mb_strtoupper($out);
    }
}

function acc_has_table(string $t): bool
{
    static $c = [];
    if (!isset($c[$t])) {
        try {
            $st = db()->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
            $st->execute([$t]);
            $c[$t] = (int)$st->fetchColumn() > 0;
        } catch (Throwable $e) {
            $c[$t] = false;
        }
    }
    return $c[$t];
}

function acc_has_col(string $t, string $col): bool
{
    static $c = [];
    $key = $t . '.' . $col;
    if (!isset($c[$key])) {
        try {
            $st = db()->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
            $st->execute([$t, $col]);
            $c[$key] = (int)$st->fetchColumn() > 0;
        } catch (Throwable $e) {
            $c[$key] = false;
        }
    }
    return $c[$key];
}

function acc_audit(string $action, ?int $recordId, string $remarks, string $entity = 'users'): void
{
    global $user;
    if (!acc_has_table('audit_log')) return;
    try {
        db()->prepare(
            'INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks, ip_address)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            isset($user['id']) ? (int)$user['id'] : null,
            mb_substr($action, 0, 100),
            $entity,
            $recordId,
            $remarks,
            mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
        ]);
    } catch (Throwable $e) {
        error_log('[ARCHION accounts] audit: ' . $e->getMessage());
    }
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(24));
}

$pwCol = acc_has_col('users', 'password_hash') ? 'password_hash' : 'password';

/* ------------------------------------------------------------------
 * ACCOUNT CRUD, ACCOUNT REQUESTS, MESSAGING
 * ------------------------------------------------------------------ */
$dbErrors = [];
$adminId  = (int)($user['id'] ?? 0);
$flash    = ['ok' => '', 'error' => ''];
$roleOptions = [];
try {
    $roleOptions = db()->query('SELECT id, role_key, role_name FROM roles ORDER BY role_name')->fetchAll();
} catch (Throwable $e) {
    $dbErrors[] = $e->getMessage();
}
$roleKeyById = [];
foreach ($roleOptions as $r) {
    $roleKeyById[(int)$r['id']] = (string)$r['role_key'];
}

function acc_redirect(?int $uid = null, string $tab = 'account')
{
    $qs = [];
    if ($uid) $qs['uid'] = $uid;
    if ($tab !== 'account') $qs['tab'] = $tab;
    header('Location: accounts.php' . ($qs ? '?' . http_build_query($qs) : ''));
    exit;
}

/** Number of active admins other than $excludeId (protects against locking everyone out). */
function acc_other_active_admins(int $excludeId): int
{
    $st = db()->prepare(
        "SELECT COUNT(*) FROM users u JOIN roles r ON r.id = u.role_id
         WHERE r.role_key = 'admin' AND u.status = 'active' AND u.id <> ?"
    );
    $st->execute([$excludeId]);
    return (int)$st->fetchColumn();
}

function acc_password_error(string $p, string $username = ''): ?string
{
    if (mb_strlen($p) < 8) return 'Password must be at least 8 characters.';
    if (!preg_match('/[A-Za-z]/', $p) || !preg_match('/\d/', $p)) return 'Password must contain both letters and numbers.';
    if ($username !== '' && strtolower($p) === strtolower($username)) return 'Password cannot be the same as the username.';
    return null;
}

function acc_fetch_user(int $id): array
{
    $st = db()->prepare('SELECT u.id, u.username, u.role_id, u.status, r.role_key FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) throw new RuntimeException('Account not found.');
    return $row;
}

if (!empty($_SESSION['acc_flash']) && is_array($_SESSION['acc_flash'])) {
    $flash = array_merge($flash, $_SESSION['acc_flash']);
    unset($_SESSION['acc_flash']);
}
$selUid = (int)($_GET['uid'] ?? 0);
$selTab = in_array($_GET['tab'] ?? '', ['messages', 'activity'], true) ? $_GET['tab'] : 'account';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ok = '';
    $err = '';
    $redirUid = (int)($_POST['user_id'] ?? $_POST['return_uid'] ?? 0) ?: null;
    $redirTab = 'account';
    $pdo = db();
    try {
        if (!hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Your form expired. Refresh the page and try again.');
        }
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'create_user') {
            $name     = trim((string)($_POST['full_name'] ?? ''));
            $username = strtolower(trim((string)($_POST['username'] ?? '')));
            $email    = strtolower(trim((string)($_POST['email'] ?? '')));
            $password = (string)($_POST['password'] ?? '');
            $roleId   = (int)($_POST['role_id'] ?? 0);

            if (mb_strlen($name) < 3) throw new RuntimeException('Full name must be at least 3 characters.');
            if (!preg_match('/^[a-z0-9._]{4,50}$/', $username)) throw new RuntimeException('Username must be 4–50 lowercase letters, numbers, dots, or underscores.');
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Enter a valid email address.');
            if ($pe = acc_password_error($password, $username)) throw new RuntimeException($pe);
            if (!isset($roleKeyById[$roleId])) throw new RuntimeException('Choose a valid role.');

            $st = $pdo->prepare("INSERT INTO users (full_name, username, email, {$pwCol}, role_id, status) VALUES (?, ?, ?, ?, ?, 'active')");
            $st->execute([$name, $username, $email !== '' ? $email : null, password_hash($password, PASSWORD_DEFAULT), $roleId]);
            $redirUid = (int)$pdo->lastInsertId();
            acc_audit('Create account', $redirUid, 'username=' . $username . '; role=' . $roleKeyById[$roleId]);
            $ok = 'Account created successfully.';

        } elseif ($action === 'update_user') {
            $id       = (int)($_POST['user_id'] ?? 0);
            $name     = trim((string)($_POST['full_name'] ?? ''));
            $username = strtolower(trim((string)($_POST['username'] ?? '')));
            $email    = strtolower(trim((string)($_POST['email'] ?? '')));
            $roleId   = (int)($_POST['role_id'] ?? 0);

            if ($id < 1 || mb_strlen($name) < 3 || !preg_match('/^[a-z0-9._]{4,50}$/', $username) || !isset($roleKeyById[$roleId])) {
                throw new RuntimeException('Provide a valid name, username, and role.');
            }
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Enter a valid email address.');

            $cur = acc_fetch_user($id);
            $roleChanged = (int)$cur['role_id'] !== $roleId;
            if ($roleChanged) {
                if ($id === $adminId) {
                    throw new RuntimeException('You cannot change your own role. Ask another administrator to do it.');
                }
                if ($cur['role_key'] === 'admin' && $cur['status'] === 'active' && acc_other_active_admins($id) < 1) {
                    throw new RuntimeException('At least one active administrator must remain.');
                }
                if ($cur['role_key'] === 'staff' && $roleKeyById[$roleId] !== 'staff' && acc_has_table('project_staff')) {
                    $st = $pdo->prepare("SELECT COUNT(*) FROM project_staff WHERE user_id = ? AND status = 'active'");
                    $st->execute([$id]);
                    if ((int)$st->fetchColumn() > 0) {
                        throw new RuntimeException('This staff member has an active project assignment. End the assignment before changing their role.');
                    }
                }
            }
            $st = $pdo->prepare('UPDATE users SET full_name = ?, username = ?, email = ?, role_id = ? WHERE id = ?');
            $st->execute([$name, $username, $email !== '' ? $email : null, $roleId, $id]);
            acc_audit('Update account', $id, 'username=' . $username . ($roleChanged ? '; role ' . $cur['role_key'] . ' -> ' . $roleKeyById[$roleId] : ''));
            $ok = 'Account details updated.';

        } elseif ($action === 'toggle_user') {
            $id  = (int)($_POST['user_id'] ?? 0);
            $cur = acc_fetch_user($id);
            $new = $cur['status'] === 'active' ? 'inactive' : 'active';
            if ($new === 'inactive') {
                if ($id === $adminId) throw new RuntimeException('You cannot deactivate your own administrator account.');
                if ($cur['role_key'] === 'admin' && acc_other_active_admins($id) < 1) {
                    throw new RuntimeException('At least one active administrator must remain.');
                }
            }
            $pdo->prepare('UPDATE users SET status = ? WHERE id = ?')->execute([$new, $id]);
            acc_audit($new === 'active' ? 'Activate account' : 'Deactivate account', $id, 'username=' . $cur['username']);
            $ok = $new === 'active' ? 'Account reactivated.' : 'Account deactivated. The user can no longer sign in.';

        } elseif ($action === 'reset_password') {
            $id  = (int)($_POST['user_id'] ?? 0);
            $cur = acc_fetch_user($id);
            $password = (string)($_POST['new_password'] ?? '');
            if ($pe = acc_password_error($password, (string)$cur["username"])) throw new RuntimeException($pe);
            $pdo->prepare("UPDATE users SET {$pwCol} = ? WHERE id = ?")->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
            acc_audit('Reset account password', $id, 'Password reset by admin');
            $ok = 'Password reset successfully.';

        } elseif ($action === 'unlock_account') {
            $id  = (int)($_POST['user_id'] ?? 0);
            $cur = acc_fetch_user($id);
            if (!acc_has_table('login_attempts')) throw new RuntimeException('Login history is not available.');
            $st = $pdo->prepare('DELETE FROM login_attempts WHERE username = ? AND was_success = 0');
            $st->execute([$cur['username']]);
            acc_audit('Unlock account', $id, 'Cleared ' . $st->rowCount() . ' failed login attempt(s)');
            $ok = 'Failed login attempts cleared. The user can try signing in again.';

        } elseif ($action === 'approve_request' || $action === 'reject_request') {
            if (!acc_has_table('account_requests')) throw new RuntimeException('Account requests are not available.');
            $rid = (int)($_POST['request_id'] ?? 0);
            $pdo->beginTransaction();
            $st = $pdo->prepare('SELECT * FROM account_requests WHERE id = ? FOR UPDATE');
            $st->execute([$rid]);
            $req = $st->fetch();
            if (!$req || $req['status'] !== 'pending') {
                throw new RuntimeException('This request was already reviewed or no longer exists.');
            }
            if ($action === 'approve_request') {
                if (($roleKeyById[(int)$req['role_id']] ?? '') === 'admin' || !isset($roleKeyById[(int)$req['role_id']])) {
                    throw new RuntimeException('Requests for this role cannot be approved here. Create the account manually instead.');
                }
                $pdo->prepare("INSERT INTO users (full_name, username, email, {$pwCol}, role_id, status) VALUES (?, ?, ?, ?, ?, 'active')")
                    ->execute([$req['full_name'], strtolower($req['username']), $req['email'] ?: null, $req['password'], (int)$req['role_id']]);
                $newId = (int)$pdo->lastInsertId();
                $pdo->prepare("UPDATE account_requests SET status = 'approved', reviewed_by = ?, reviewed_at = NOW(), user_id = ? WHERE id = ?")
                    ->execute([$adminId, $newId, $rid]);
                $pdo->commit();
                $redirUid = $newId;
                acc_audit('Approve account request', $newId, 'request #' . $rid . '; username=' . $req['username'], 'account_requests');
                $ok = 'Request approved and the account was created.';
            } else {
                $remarks = mb_substr(trim((string)($_POST['remarks'] ?? '')), 0, 500);
                $pdo->prepare("UPDATE account_requests SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW(), remarks = ? WHERE id = ?")
                    ->execute([$adminId, $remarks !== '' ? $remarks : null, $rid]);
                $pdo->commit();
                $redirUid = null;
                acc_audit('Reject account request', $rid, 'username=' . $req['username'] . ($remarks !== '' ? '; reason=' . $remarks : ''), 'account_requests');
                $ok = 'Request rejected.';
            }

        } elseif ($action === 'send_message') {
            if (!acc_has_table('admin_messages')) throw new RuntimeException('Messaging is not available.');
            $receiver = (int)($_POST['receiver_id'] ?? 0);   // 0 = broadcast to everyone
            $subject  = trim((string)($_POST['subject'] ?? ''));
            $body     = trim((string)($_POST['message'] ?? ''));
            if ($body === '') throw new RuntimeException('Write a message before sending.');
            if (mb_strlen($body) > 2000) throw new RuntimeException('Messages are limited to 2,000 characters.');
            if ($receiver > 0) {
                $st = $pdo->prepare('SELECT COUNT(*) FROM users WHERE id = ?');
                $st->execute([$receiver]);
                if ((int)$st->fetchColumn() < 1) throw new RuntimeException('Recipient not found.');
            }
            if ($subject === '') $subject = $receiver > 0 ? 'Direct message' : 'Announcement';
            $pdo->prepare('INSERT INTO admin_messages (sender_id, receiver_id, subject, message) VALUES (?, ?, ?, ?)')
                ->execute([$adminId, $receiver > 0 ? $receiver : null, mb_substr($subject, 0, 200), $body]);
            acc_audit($receiver > 0 ? 'Send message' : 'Broadcast message', $receiver > 0 ? $receiver : null, 'subject=' . mb_substr($subject, 0, 80));
            $ok = $receiver > 0 ? 'Message sent.' : 'Announcement sent to all users.';
            $redirUid = $receiver > 0 ? $receiver : $redirUid;
            $redirTab = 'messages';

        } elseif ($action === 'delete_message') {
            $mid = (int)($_POST['message_id'] ?? 0);
            $st = $pdo->prepare('DELETE FROM admin_messages WHERE id = ?');
            $st->execute([$mid]);
            if ($st->rowCount() < 1) throw new RuntimeException('Message not found.');
            acc_audit('Delete message', $mid, 'Message #' . $mid . ' deleted');
            $ok = 'Message deleted.';
            $redirTab = 'messages';
        } else {
            throw new RuntimeException('Unknown action.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $err = ($e instanceof PDOException && ($e->errorInfo[0] ?? '') === '23000')
            ? 'That username or email is already in use.'
            : $e->getMessage();
        error_log('[ARCHION accounts] ' . $e->getMessage());
    }
    // Post/Redirect/Get: refreshing the page must never re-submit a form.
    $_SESSION['acc_flash'] = $err !== '' ? ['error' => $err] : ['ok' => $ok];
    acc_redirect($redirUid, $redirTab);
}

/* ------------------------------------------------------------------
 * THE QUERIES
 * ------------------------------------------------------------------ */
$hasMsg = acc_has_table('admin_messages');
$hasReq = acc_has_table('account_requests');
$msgUnreadSql = ($hasMsg && acc_has_col('admin_messages', 'is_read'))
    ? 'SELECT COUNT(*) FROM admin_messages WHERE is_read = 0 AND receiver_id IS NOT NULL'
    : 'SELECT 0';
$reqPendingSql = $hasReq ? "SELECT COUNT(*) FROM account_requests WHERE status = 'pending'" : 'SELECT 0';

$Q = [
    'kpis' => ['tables' => ['users', 'roles', 'admin_messages', 'account_requests'], 'sql' => trim(<<<SQL
SELECT
    (SELECT COUNT(*) FROM users) AS total_users,
    (SELECT COUNT(*) FROM users WHERE status = 'active') AS active_users,
    (SELECT COUNT(*) FROM users u JOIN roles r ON r.id = u.role_id WHERE r.role_key = 'staff') AS field_staff,
    ({$reqPendingSql}) AS pending_requests,
    ({$msgUnreadSql}) AS unread_messages
SQL)],

    'users' => ['tables' => ['users', 'roles', 'project_staff', 'projects'], 'sql' => trim(<<<'SQL'
SELECT u.id AS user_id,
       u.full_name,
       u.username,
       u.email,
       u.role_id,
       r.role_key AS role,
       r.role_name,
       u.status AS account_status,
       u.created_at,
       u.last_login_at,
       GROUP_CONCAT(DISTINCT p.project_name ORDER BY p.project_name SEPARATOR ', ') AS assigned_projects
FROM users u
JOIN roles r ON r.id = u.role_id
LEFT JOIN project_staff ps ON ps.user_id = u.id AND ps.status = 'active'
LEFT JOIN projects p ON p.id = ps.project_id
GROUP BY u.id, u.full_name, u.username, u.email, u.role_id, r.role_key, r.role_name, u.status, u.created_at, u.last_login_at
ORDER BY r.role_key ASC, u.full_name ASC
SQL)],

    'requests' => ['tables' => ['account_requests', 'roles'], 'sql' => trim(<<<'SQL'
SELECT ar.id AS request_id,
       ar.full_name,
       ar.username,
       ar.email,
       ar.created_at,
       r.role_key,
       r.role_name
FROM account_requests ar
JOIN roles r ON r.id = ar.role_id
WHERE ar.status = 'pending'
ORDER BY ar.created_at ASC
SQL)],

    'messages' => ['tables' => ['admin_messages', 'users'], 'sql' => trim(<<<'SQL'
SELECT m.id AS message_id,
       m.sender_id,
       m.receiver_id,
       m.subject AS topic,
       m.message,
       m.is_read,
       m.created_at,
       COALESCE(s.full_name, 'System') AS sender_name,
       rc.username AS receiver_username
FROM admin_messages m
LEFT JOIN users s  ON s.id  = m.sender_id
LEFT JOIN users rc ON rc.id = m.receiver_id
ORDER BY m.created_at DESC, m.id DESC
LIMIT 500
SQL)],

    'activity' => ['tables' => ['audit_log', 'login_attempts'], 'sql' => trim(<<<'SQL'
-- Loaded on demand when the Activity tab is opened
SELECT a.action, a.remarks, a.created_at, COALESCE(x.full_name, 'System') AS actor
FROM audit_log a LEFT JOIN users x ON x.id = a.user_id
WHERE a.entity_name = 'users' AND a.record_id = :user_id
ORDER BY a.id DESC LIMIT 15;

SELECT was_success, ip_address, attempted_at
FROM login_attempts
WHERE username = :username
ORDER BY id DESC LIMIT 10;
SQL)],
];

function run(string $sql): array
{
    global $dbErrors;
    try {
        return db()->query($sql)->fetchAll();
    } catch (Throwable $e) {
        $dbErrors[] = $e->getMessage();
        return [];
    }
}
function q(string $key): array
{
    global $Q;
    return run($Q[$key]['sql']);
}
function q1(string $key): array
{
    return q($key)[0] ?? [];
}

/* ---- JSON endpoint: recent activity for one account (Activity tab) ---- */
if (($_GET['ajax'] ?? '') === 'activity') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $out = ['events' => [], 'logins' => [], 'failed_24h' => 0];
    try {
        $uid = (int)($_GET['uid'] ?? 0);
        $target = acc_fetch_user($uid);
        $iso = fn($d) => $d ? date('c', strtotime((string)$d)) : '';
        if (acc_has_table('audit_log')) {
            $st = db()->prepare(
                "SELECT a.action, a.remarks, a.created_at, COALESCE(x.full_name, 'System') AS actor
                 FROM audit_log a LEFT JOIN users x ON x.id = a.user_id
                 WHERE a.entity_name = 'users' AND a.record_id = ?
                 ORDER BY a.id DESC LIMIT 15"
            );
            $st->execute([$uid]);
            foreach ($st->fetchAll() as $r) {
                $out['events'][] = ['action' => $r['action'], 'remarks' => (string)$r['remarks'], 'actor' => $r['actor'], 'at' => $iso($r['created_at'])];
            }
        }
        if (acc_has_table('login_attempts')) {
            $st = db()->prepare('SELECT was_success, ip_address, attempted_at FROM login_attempts WHERE username = ? ORDER BY id DESC LIMIT 10');
            $st->execute([$target['username']]);
            foreach ($st->fetchAll() as $r) {
                $out['logins'][] = ['ok' => (bool)$r['was_success'], 'ip' => (string)$r['ip_address'], 'at' => $iso($r['attempted_at'])];
            }
            $st = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND was_success = 0 AND attempted_at >= (NOW() - INTERVAL 24 HOUR)');
            $st->execute([$target['username']]);
            $out['failed_24h'] = (int)$st->fetchColumn();
        }
    } catch (Throwable $e) {
        http_response_code(500);
        $out = ['error' => 'Could not load activity.'];
        error_log('[ARCHION accounts] activity: ' . $e->getMessage());
    }
    echo json_encode($out);
    exit;
}

/* ---- CSV export of all accounts (no password data) ---- */
if (($_GET['export'] ?? '') === 'users') {
    $rows = q('users');
    acc_audit('Export accounts', null, count($rows) . ' account(s) exported to CSV');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="archion-accounts-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    // Neutralise spreadsheet formula injection in user-supplied text.
    $safe = static fn($v) => (is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) ? "'" . $v : (string)$v;
    fputcsv($out, ['ID', 'Full name', 'Username', 'Email', 'Role', 'Status', 'Assigned projects', 'Created', 'Last login'], ',', '"', '\\');
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['user_id'], $safe($r['full_name']), $safe($r['username']), $safe((string)$r['email']),
            $safe((string)$r['role_name']), $r['account_status'], $safe((string)$r['assigned_projects']),
            $r['created_at'], $r['last_login_at'],
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

/* ---- UI pieces ---- */
function sqlbtn(): string
{
    return '<button class="sqlbtn" type="button" aria-expanded="false" title="Show the SQL behind this section">' . admin_sidebar_ico('database') . 'SQL</button>';
}
function sqlbox(string ...$keys): string
{
    global $Q;
    $o = '<div class="sql">';
    foreach ($keys as $k) {
        $t = $Q[$k]['tables'];
        $o .= '<div class="sql-src">' . admin_sidebar_ico('database') . ' Reads ' . ($t ? implode(' ', array_map(fn($x) => '<code>' . h($x) . '</code>', $t)) : 'server info') . '</div><pre>' . h($Q[$k]['sql']) . '</pre>';
    }
    return $o . '</div>';
}
function ico(string $n): string
{
    static $p = [
        'search'       => '<circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/>',
        'user-plus'    => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/>',
        'check'        => '<polyline points="20 6 9 17 4 12"/>',
        'message'      => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'key'          => '<path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"/>',
        'send'         => '<line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/>',
        'chevron-left' => '<polyline points="15 18 9 12 15 6"/>',
        'ban'          => '<circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/>',
        'warning'      => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01"/>',
        'download'     => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
        'unlock'       => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 9.9-1"/>',
        'trash'        => '<polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6m5 0V4a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2"/>',
        'x'            => '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
        'megaphone'    => '<path d="M3 11v2a1 1 0 0 0 1 1h3l5 4V6L7 10H4a1 1 0 0 0-1 1z"/><path d="M16 8a5 5 0 0 1 0 8"/>',
        'refresh'      => '<polyline points="23 4 23 10 17 10"/><path d="M20.5 15a9 9 0 1 1-2.1-9.4L23 10"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
}

/* ------------------------------------------------------------------
 * RUN THE QUERIES
 * ------------------------------------------------------------------ */
$cnt      = admin_sidebar_counts();
$kpis     = q1('kpis');
$users    = q('users');
$requests = $hasReq ? q('requests') : [];
$messages = [];
if ($hasMsg) {
    foreach (array_reverse(q('messages')) as $m) {   // newest 500, shown oldest -> newest
        $messages[] = [
            'message_id'        => (int)$m['message_id'],
            'sender_id'         => (int)$m['sender_id'],
            'receiver_id'       => $m['receiver_id'] === null ? null : (int)$m['receiver_id'],
            'receiver_username' => (string)($m['receiver_username'] ?? ''),
            'topic'             => (string)$m['topic'],
            'message'           => (string)$m['message'],
            'is_read'           => (int)$m['is_read'],
            'created_at'        => date('c', strtotime((string)$m['created_at'])),
            'sender_name'       => (string)$m['sender_name'],
        ];
    }
}

$userName = $user['name'] ?? $user['full_name'] ?? 'Admin';
$initials = user_initials((string)$userName);
$year     = date('Y');

function role_badge(string $role): string
{
    return match ($role) {
        'admin'           => 'dark',
        'staff'           => 'ok',
        'project_manager' => 'warn',
        default           => '',
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>Accounts &amp; Messages | ARCHION</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root{
  --lime:#C6E86B;--lime-d:#B3D84F;--forest:#0F2019;--forest-2:#16302A;
  --ink:#111;--grey:#EDEDEC;--paper:#F6F6F4;--muted:#5d6560;--line:#e6e6e2;
  --err:#8a2a22;--err-bg:#fdf2f1;--err-border:#f3c3bf;
  --warn:#8a5a00;--warn-bg:#fdf0d5;--ok-bg:#e6f1d2;--ok-ink:#2c4a14;
  --font:'Manrope',system-ui,sans-serif;
  --shadow-sm:0 2px 8px rgba(0,0,0,.03);
  --shadow-md:0 6px 20px rgba(0,0,0,.06);
  --shadow-lg:0 12px 30px rgba(0,0,0,.1);
}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:var(--font);color:var(--ink);background:var(--paper);line-height:1.55;overflow-x:hidden}
a{color:inherit;text-decoration:none}
button,input,select{font-family:inherit}
button{cursor:pointer}
svg{display:block}
:focus-visible{outline:3px solid var(--lime-d);outline-offset:2px}
h1,h2{letter-spacing:-.03em;line-height:1.12}

::-webkit-scrollbar{width:8px;height:8px}
::-webkit-scrollbar-track{background:transparent}
::-webkit-scrollbar-thumb{background:#d1d5db;border-radius:4px}
::-webkit-scrollbar-thumb:hover{background:#9ca3af}

<?= admin_sidebar_css() ?>

.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .grow{flex:1;min-width:0;font-size:.86rem;font-weight:600;color:var(--muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.pillbtn{display:inline-flex;align-items:center;gap:8px;border:1px solid #dcdcd8;background:#fff;color:var(--ink);font-weight:700;font-size:.82rem;border-radius:8px;padding:9px 14px;transition:all .2s;box-shadow:var(--shadow-sm)}
.pillbtn:hover{background:var(--paper);box-shadow:var(--shadow-md)}
.pillbtn svg{width:16px;height:16px}
.pillbtn[aria-pressed=true]{background:var(--forest);color:var(--lime);border-color:var(--forest)}
.btn{display:inline-flex;align-items:center;gap:8px;background:var(--lime);color:var(--ink);font-weight:700;font-size:.85rem;padding:10px 16px;border-radius:8px;transition:all .2s;border:none}
.btn:hover{background:var(--lime-d);box-shadow:0 4px 12px rgba(198,232,107,.3)}
.btn svg{width:16px;height:16px}

.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}
.page-head{display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:16px}
.page-head h1{font-size:clamp(1.7rem,3.2vw,2.4rem);font-weight:800}
.page-head p{color:var(--muted);font-size:.92rem;margin-top:6px}

.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,200px),1fr));gap:16px}
.kpi{position:relative;display:flex;flex-direction:column;gap:6px;padding:22px;background:#fff;border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow-sm);transition:transform .2s,box-shadow .2s}
.kpi:hover{transform:translateY(-2px);box-shadow:var(--shadow-md)}
.kpi.forest{background:var(--forest);color:#fff;border-color:var(--forest)}
.kpi.lime{background:var(--lime);color:var(--forest);border-color:var(--lime-d)}
.kpi .lbl{font-size:.82rem;font-weight:700;text-transform:uppercase;letter-spacing:.03em;opacity:.85}
.kpi .val{font-size:clamp(2rem,3.2vw,2.6rem);font-weight:800;letter-spacing:-.03em;line-height:1.1}
.kpi .val.ok{color:var(--ok-ink)}
.kpi .val.bad{color:var(--err)}

.card{position:relative;background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-sm)}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:16px}
.card-head h2{font-size:1.12rem;font-weight:800}
.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}

.split-view{display:grid;grid-template-columns:340px minmax(0,1fr);gap:20px;align-items:stretch;min-height:560px}
.contact-list{background:#fff;border:1px solid var(--line);border-radius:16px;overflow:hidden;box-shadow:var(--shadow-sm);display:flex;flex-direction:column}
.contact-search{padding:16px;border-bottom:1px solid var(--line);background:var(--paper)}
.contact-search .search-box{display:flex;align-items:center;gap:8px;background:#fff;border:1px solid var(--line);border-radius:8px;padding:8px 12px;width:100%}
.contact-search .search-box svg{width:16px;height:16px;flex-shrink:0;color:var(--muted)}
.contact-search input{border:none;background:transparent;outline:none;font-size:.85rem;width:100%}
.contact-items{overflow-y:auto;flex:1;max-height:540px}
.contact-item{display:flex;align-items:center;gap:12px;padding:14px 16px;border-bottom:1px solid var(--line);cursor:pointer;transition:background .2s}
.contact-item:hover{background:var(--paper)}
.contact-item.active{background:var(--ok-bg);border-left:3px solid var(--lime-d)}
.contact-avatar{width:40px;height:40px;border-radius:50%;background:var(--forest);color:var(--lime);display:grid;place-items:center;font-weight:800;font-size:.85rem;flex:none}
.contact-info{flex:1;min-width:0}
.contact-name{font-weight:700;font-size:.9rem;display:flex;justify-content:space-between;align-items:center;gap:8px}
.contact-role{font-size:.75rem;color:var(--muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}

.active-pane{background:#fff;border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow-sm);display:flex;flex-direction:column;overflow:hidden}
.pane-header{padding:20px;border-bottom:1px solid var(--line);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px}
.pane-title-group{display:flex;align-items:center;gap:12px}
.mobile-back-btn{display:none;background:none;border:none;padding:4px;margin-right:-4px;color:var(--muted)}
.mobile-back-btn svg{width:20px;height:20px}
.pane-title h2{font-size:1.25rem;font-weight:800;display:flex;align-items:center;gap:10px}
.pane-title p{font-size:.82rem;color:var(--muted);margin-top:2px}
.pane-actions{display:flex;gap:8px;align-items:center}

.pane-tabs{display:flex;gap:16px;border-bottom:1px solid var(--line);padding:0 20px;background:var(--paper)}
.pane-tab{padding:12px 4px;font-size:.85rem;font-weight:700;color:var(--muted);border-bottom:2px solid transparent;cursor:pointer;transition:all .2s}
.pane-tab:hover{color:var(--ink)}
.pane-tab.active{color:var(--ink);border-bottom-color:var(--forest)}
.pane-body{flex:1;overflow-y:auto;padding:20px;display:flex;flex-direction:column}

.profile-grid{display:grid;grid-template-columns:repeat(2,1fr);gap:16px;margin-bottom:20px}
.profile-field label{display:block;font-size:.7rem;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.03em;margin-bottom:4px}
.profile-field div{font-size:.9rem;font-weight:600;padding:8px 12px;background:var(--paper);border:1px solid var(--line);border-radius:8px}

.action-row{margin-top:20px;padding-top:20px;display:flex;gap:12px;flex-wrap:wrap;align-items:center;border-top:1px solid var(--line)}
.password-form{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.password-form input{padding:8px 12px;border:1px solid var(--line);border-radius:8px;font-size:.82rem;background:var(--paper)}
.btn-sm{display:inline-flex;align-items:center;justify-content:center;gap:6px;padding:9px 14px;font-size:.8rem;font-weight:700;border-radius:8px;border:1px solid var(--line);background:#fff;color:var(--ink);transition:all .2s}
.btn-sm:hover{background:var(--paper)}
.btn-sm svg{width:15px;height:15px}
.btn-sm.primary{background:var(--forest);color:var(--lime);border-color:var(--forest)}
.btn-sm.primary:hover{background:var(--forest-2)}
.btn-sm.danger{color:var(--err);border-color:var(--err-border);background:var(--err-bg)}
.btn-sm.danger:hover{background:#fbe3e1}

.chat-thread{display:flex;flex-direction:column;gap:14px;padding-bottom:20px;flex:1}
.chat-bubble{display:flex;gap:12px;max-width:80%}
.chat-bubble.mine{align-self:flex-end;flex-direction:row-reverse}
.chat-bubble.theirs{align-self:flex-start}
.chat-content{background:var(--paper);padding:12px 16px;border-radius:12px;border:1px solid var(--line);font-size:.85rem}
.chat-bubble.mine .chat-content{background:var(--ok-bg);border-color:var(--lime-d)}
.chat-meta{font-size:.7rem;color:var(--muted);margin-top:4px;display:flex;align-items:center;gap:4px}
.chat-bubble.mine .chat-meta{justify-content:flex-end}
.chat-input-area{padding:14px 20px;border-top:1px solid var(--line);background:var(--paper);display:flex;gap:12px;align-items:center}
.chat-input-area input{flex:1;padding:10px 16px;border:1px solid var(--line);border-radius:999px;font-size:.85rem;outline:none;background:#fff}
.chat-input-area .send-btn{background:var(--forest);color:var(--lime);border:none;width:40px;height:40px;border-radius:50%;display:grid;place-items:center;flex-shrink:0}
.chat-input-area .send-btn svg{width:18px;height:18px}

.pc-badge{display:inline-block;padding:2px 8px;border-radius:999px;font-size:.7rem;font-weight:800;letter-spacing:.02em;white-space:nowrap;background:var(--grey);color:var(--muted)}
.pc-badge.ok{background:var(--ok-bg);color:var(--ok-ink)}
.pc-badge.dark{background:var(--forest);color:var(--lime)}

.sqlbtn{display:inline-flex;align-items:center;gap:6px;border:1px solid #dcdcd8;background:#fff;color:var(--muted);font-size:.72rem;font-weight:800;border-radius:6px;padding:5px 10px;transition:all .2s}
.sqlbtn svg{width:13px;height:13px}
.sqlbtn:hover,.sqlbtn[aria-expanded=true]{background:var(--forest);color:var(--lime);border-color:var(--forest)}
.sql{display:none;margin:0 20px 20px;background:var(--forest);border-radius:10px;padding:14px;color:#dfe6e1}
.host.sql-open>.sql{display:block;animation:fadeIn .25s ease}
.sql-src{display:flex;flex-wrap:wrap;align-items:center;gap:6px;font-size:.72rem;font-weight:700;color:#8fa096;margin-bottom:8px}
.sql-src svg{width:13px;height:13px}
.sql-src code{background:rgba(198,232,107,.14);color:var(--lime);padding:1px 7px;border-radius:999px;font-weight:700}
.sql pre{font:500 .76rem/1.6 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;white-space:pre-wrap;word-break:break-word;color:#e8efe9}

.empty{color:var(--muted);font-size:.86rem;padding:24px;border:1px dashed #cfcfca;border-radius:16px;text-align:center;background:var(--paper);margin:auto}
.msg{display:flex;align-items:flex-start;gap:12px;padding:14px 18px;font-size:.88rem;border-left:4px solid;border-radius:6px;box-shadow:var(--shadow-sm);background:#fff}
.msg svg{width:18px;height:18px;flex:none;margin-top:2px}
.msg.err{color:var(--err);background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err)}
.msg.ok{color:var(--ok-ink);background:var(--ok-bg);border:1px solid var(--lime-d);border-left:4px solid #4f8a1e}

.account-form{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;align-items:end}
.account-form label{display:grid;gap:6px;font-size:.76rem;font-weight:800;color:var(--muted)}
.account-form input,.account-form select,.edit-control{width:100%;border:1px solid var(--line);border-radius:8px;background:var(--paper);padding:10px 12px;font-size:.85rem;color:var(--ink);outline:none}
.account-form input:focus,.account-form select:focus,.edit-control:focus{border-color:var(--lime-d);box-shadow:0 0 0 3px rgba(198,232,107,.25)}
.muted{color:var(--muted);font-size:.84rem}
.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0 8px;font-weight:500}

.head-actions{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
a.pillbtn{text-decoration:none}
.pc-badge.warn{background:var(--warn-bg);color:var(--warn)}
.pc-badge.bad{background:var(--err-bg);color:var(--err)}
.filter-row{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:10px}
.filter-row select{border:1px solid var(--line);border-radius:8px;background:#fff;padding:7px 10px;font-size:.78rem;font-weight:600;color:var(--ink)}
.contact-item:focus-visible{outline-offset:-3px}
.contact-name .you{font-style:normal;font-weight:600;color:var(--muted);font-size:.74rem}
.contact-role .inact{color:var(--err)}
.pw-row{display:flex;gap:6px}
.pw-row input{flex:1;min-width:0}
.req-list{display:grid;gap:10px}
.req-row{display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;padding:14px 16px;border:1px solid var(--line);border-radius:12px;background:var(--paper)}
.req-actions{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.req-actions input{padding:8px 12px;border:1px solid var(--line);border-radius:8px;font-size:.82rem;background:#fff}
.btn-sm:disabled{opacity:.5;cursor:not-allowed}
.msg-del{display:inline}
.msg-del button{background:none;border:none;color:var(--muted);font-size:1rem;line-height:1;padding:0 4px;opacity:.6}
.msg-del button:hover{color:var(--err);opacity:1}
.chat-input-area input[name=subject]{padding:10px 14px;border:1px solid var(--line);border-radius:999px;font-size:.85rem;background:#fff;outline:none}
.act-summary{padding:12px 16px;border-radius:10px;background:var(--ok-bg);color:var(--ok-ink);font-size:.86rem;margin-bottom:16px}
.act-summary.warn{background:var(--warn-bg);color:var(--warn)}
.act-h{font-size:.95rem;font-weight:800;margin:16px 0 8px}
.act-list{list-style:none;display:grid;gap:8px}
.act-list li{display:flex;justify-content:space-between;gap:12px;align-items:flex-start;padding:10px 14px;border:1px solid var(--line);border-radius:10px;background:var(--paper);font-size:.84rem}
.act-list time{font-size:.74rem;color:var(--muted);white-space:nowrap}
@media(max-width:768px){.filter-row{grid-template-columns:1fr}.chat-input-area{flex-wrap:wrap}.chat-input-area input[name=subject]{max-width:none!important;flex:1 1 100%}}

@keyframes fadeIn{from{opacity:0;transform:translateY(-4px)}}
@media(max-width:768px){
  .account-form{grid-template-columns:1fr}
  .split-view{display:block;min-height:0}
  .contact-list{max-height:480px;border-radius:16px}
  .active-pane{display:none;min-height:520px;border-radius:16px}
  .split-view.mobile-show .contact-list{display:none}
  .split-view.mobile-show .active-pane{display:flex}
  .mobile-back-btn{display:block}
  .profile-grid{grid-template-columns:1fr}
  .chat-bubble{max-width:90%}
}
</style>
</head>
<body>
<div class="app">

<?php admin_sidebar_render($user, 'accounts.php', $cnt, true, true); ?>

<div class="main">
<header class="topbar">
    <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu" aria-expanded="false"><?= admin_sidebar_ico('menu') ?></button>
    <div class="grow"><?= h(date('l, F j, Y')) ?></div>
    <button class="pillbtn" id="sqlAll" type="button" aria-pressed="false" title="Show the SQL behind this page"><?= admin_sidebar_ico('database') ?><span>Show SQL</span></button>
</header>

<main class="content">
    <section class="page-head">
        <div>
            <h1>Accounts &amp; Messages</h1>
            <p>Manage platform user roles, account status, sign-up requests, and internal site communications.</p>
        </div>
        <div class="head-actions">
            <a class="pillbtn" href="accounts.php?export=users" title="Download all accounts as CSV"><?= ico('download') ?>Export CSV</a>
            <?php if ($hasMsg): ?>
                <button class="pillbtn" type="button" onclick="toggleBox('broadcastBox')"><?= ico('megaphone') ?>Broadcast</button>
            <?php endif; ?>
            <button class="btn" type="button" onclick="toggleBox('createAccount')"><?= ico('user-plus') ?>Create Account</button>
        </div>
    </section>

    <?php if ($dbErrors): ?>
        <div class="msg err" role="alert">
            <?= ico('warning') ?>
            <div>
                <strong>Some account data could not load.</strong> Check database connectivity and schema columns.<br>
                <small style="opacity:.85"><?= h($dbErrors[0]) ?></small>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($flash['ok']): ?>
        <div class="msg ok" role="status"><?= ico('check') ?><strong><?= h($flash['ok']) ?></strong></div>
    <?php endif; ?>
    <?php if ($flash['error']): ?>
        <div class="msg err" role="alert"><?= ico('warning') ?><strong><?= h($flash['error']) ?></strong></div>
    <?php endif; ?>

    <section class="card" id="createAccount" hidden>
        <div class="card-head">
            <div><h2>Create account</h2><p>Add a user with a database-backed role and password.</p></div>
            <button class="pillbtn" type="button" onclick="toggleBox('createAccount')"><?= ico('x') ?>Close</button>
        </div>
        <form method="post" class="account-form">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <input type="hidden" name="action" value="create_user">
            <label>Full name<input name="full_name" required minlength="3" autocomplete="name"></label>
            <label>Username<input name="username" required pattern="[a-z0-9._]{4,50}" title="4–50 lowercase letters, numbers, dots or underscores" autocomplete="username"></label>
            <label>Email<input name="email" type="email" autocomplete="email"></label>
            <label>Temporary password
                <span class="pw-row">
                    <input name="password" id="newPw" type="text" required minlength="8" autocomplete="new-password" placeholder="Letters + numbers, min 8">
                    <button type="button" class="btn-sm" onclick="genPassword('newPw')" title="Generate a random password"><?= ico('refresh') ?></button>
                </span>
            </label>
            <label>Role
                <select name="role_id" required>
                    <option value="">Choose a role</option>
                    <?php foreach ($roleOptions as $r): ?>
                        <option value="<?= (int)$r['id'] ?>"><?= h($r['role_name'] ?: $r['role_key']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="btn" type="submit"><?= ico('check') ?>Create account</button>
        </form>
    </section>

    <?php if ($hasMsg): ?>
    <section class="card" id="broadcastBox" hidden>
        <div class="card-head">
            <div><h2>Broadcast announcement</h2><p>Sent to every user. It appears in each person's message thread.</p></div>
            <button class="pillbtn" type="button" onclick="toggleBox('broadcastBox')"><?= ico('x') ?>Close</button>
        </div>
        <form method="post" class="account-form">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <input type="hidden" name="action" value="send_message">
            <input type="hidden" name="receiver_id" value="0">
            <label>Subject<input name="subject" maxlength="200" placeholder="Announcement"></label>
            <label style="grid-column:span 2">Message<input name="message" required maxlength="2000" placeholder="Write the announcement..."></label>
            <button class="btn" type="submit"><?= ico('send') ?>Send to all users</button>
        </form>
    </section>
    <?php endif; ?>

    <section class="kpis" aria-label="Account summary">
        <div class="kpi forest">
            <span class="lbl">Total Accounts</span>
            <span class="val"><?= (int)($kpis['total_users'] ?? 0) ?></span>
        </div>
        <div class="kpi lime">
            <span class="lbl">Active Users</span>
            <span class="val ok"><?= (int)($kpis['active_users'] ?? 0) ?></span>
        </div>
        <div class="kpi">
            <span class="lbl">Field Staff</span>
            <span class="val"><?= (int)($kpis['field_staff'] ?? 0) ?></span>
        </div>
        <?php if ($hasReq): ?>
        <div class="kpi">
            <span class="lbl">Pending Requests</span>
            <span class="val <?= (int)($kpis['pending_requests'] ?? 0) > 0 ? 'bad' : '' ?>"><?= (int)($kpis['pending_requests'] ?? 0) ?></span>
        </div>
        <?php endif; ?>
        <?php if ($hasMsg): ?>
        <div class="kpi" title="Direct messages the recipient has not opened yet">
            <span class="lbl">Unread by Recipients</span>
            <span class="val" id="kpiUnread"><?= (int)($kpis['unread_messages'] ?? 0) ?></span>
        </div>
        <?php endif; ?>
    </section>

    <?php if ($requests): ?>
    <section class="card host" id="requestsCard">
        <div class="card-head">
            <div><h2>Pending account requests</h2><p>Self-service sign-ups waiting for administrator review.</p></div>
            <?= sqlbtn() ?>
        </div>
        <div class="req-list">
            <?php foreach ($requests as $rq): ?>
            <div class="req-row">
                <div class="req-info">
                    <div><strong><?= h($rq['full_name']) ?></strong> <span class="pc-badge <?= role_badge((string)$rq['role_key']) ?>"><?= h($rq['role_name']) ?></span></div>
                    <div class="muted">@<?= h($rq['username']) ?> &middot; <?= h($rq['email'] ?: 'no email') ?> &middot; requested <?= h(dfmt($rq['created_at'])) ?></div>
                </div>
                <div class="req-actions">
                    <form method="post" onsubmit="return confirm('Approve this request and create the account?')">
                        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                        <input type="hidden" name="action" value="approve_request">
                        <input type="hidden" name="request_id" value="<?= (int)$rq['request_id'] ?>">
                        <button class="btn-sm primary" type="submit"><?= ico('check') ?> Approve</button>
                    </form>
                    <form method="post" class="password-form" onsubmit="return confirm('Reject this request?')">
                        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                        <input type="hidden" name="action" value="reject_request">
                        <input type="hidden" name="request_id" value="<?= (int)$rq['request_id'] ?>">
                        <input name="remarks" maxlength="500" placeholder="Reason (optional)" aria-label="Rejection reason">
                        <button class="btn-sm danger" type="submit"><?= ico('x') ?> Reject</button>
                    </form>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?= sqlbox('requests') ?>
    </section>
    <?php endif; ?>

    <section class="split-view" id="splitView">
        <div class="contact-list">
            <div class="contact-search">
                <div class="search-box">
                    <?= ico('search') ?>
                    <input type="text" id="searchContacts" placeholder="Search name, username or project..." oninput="filterContacts()">
                </div>
                <div class="filter-row">
                    <select id="filterRole" onchange="filterContacts()" aria-label="Filter by role">
                        <option value="">All roles</option>
                        <?php foreach ($roleOptions as $r): ?>
                            <option value="<?= h($r['role_key']) ?>"><?= h($r['role_name'] ?: $r['role_key']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select id="filterStatus" onchange="filterContacts()" aria-label="Filter by status">
                        <option value="">Any status</option>
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                    </select>
                </div>
                <div class="muted" id="contactCount" style="margin-top:8px;font-size:.74rem"></div>
            </div>
            <div class="contact-items" id="contactItems">
                <?php if (!$users): ?>
                    <div class="empty" style="margin:16px;border:none;">No users found.</div>
                <?php endif; ?>
                <?php foreach ($users as $u):
                    $role_cls   = role_badge((string)$u['role']);
                    $last_login = !empty($u['last_login_at']) ? date('c', strtotime((string)$u['last_login_at'])) : '';
                    $created_at = !empty($u['created_at']) ? date('c', strtotime((string)$u['created_at'])) : '';
                    $isInactive = $u['account_status'] !== 'active';
                ?>
                <div class="contact-item"
                     id="contact-<?= (int)$u['user_id'] ?>"
                     tabindex="0" role="button"
                     data-uid="<?= (int)$u['user_id'] ?>"
                     data-self="<?= (int)$u['user_id'] === $adminId ? '1' : '0' ?>"
                     data-name="<?= h((string)$u['full_name']) ?>"
                     data-username="<?= h((string)$u['username']) ?>"
                     data-role="<?= h((string)$u['role']) ?>"
                     data-rolename="<?= h((string)($u['role_name'] ?: nice((string)$u['role']))) ?>"
                     data-status="<?= h((string)$u['account_status']) ?>"
                     data-projects="<?= h((string)($u['assigned_projects'] ?? 'None')) ?>"
                     data-login="<?= h($last_login) ?>"
                     data-created="<?= h($created_at) ?>"
                     data-email="<?= h((string)($u['email'] ?? '')) ?>"
                     data-roleid="<?= (int)($u['role_id'] ?? 0) ?>"
                     onclick="selectContactFromEl(this)"
                     onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();selectContactFromEl(this)}">
                    <div class="contact-avatar" style="background:<?= $isInactive ? 'var(--muted)' : 'var(--forest)' ?>;color:<?= $isInactive ? '#fff' : 'var(--lime)' ?>;">
                        <?= h(user_initials((string)$u['full_name'])) ?>
                    </div>
                    <div class="contact-info">
                        <div class="contact-name">
                            <span><?= h($u['full_name']) ?><?= (int)$u['user_id'] === $adminId ? ' <em class="you">(you)</em>' : '' ?></span>
                            <span class="pc-badge <?= $role_cls ?>"><?= h($u['role_name'] ?: nice((string)$u['role'])) ?></span>
                        </div>
                        <div class="contact-role"><?= $isInactive ? '<strong class="inact">Inactive</strong> &middot; ' : '' ?><?= h($u['assigned_projects'] ?: 'No projects') ?></div>
                    </div>
                </div>
                <?php endforeach; ?>
                <div class="empty" id="noMatch" style="margin:16px;border:none;display:none">No accounts match these filters.</div>
            </div>
        </div>

        <div class="active-pane host" id="activePane">
            <div class="pane-header">
                <div class="pane-title-group">
                    <button type="button" class="mobile-back-btn" onclick="closeMobileChat()" title="Back to Users"><?= ico('chevron-left') ?></button>
                    <div class="pane-title">
                        <h2 id="activeName">Select a user</h2>
                        <p id="activeRole"></p>
                    </div>
                </div>
                <div class="pane-actions">
                    <?php if ($hasMsg): ?>
                        <button type="button" class="btn-sm primary" id="btnMessageUser" onclick="switchTab('messages')"><?= ico('message') ?> Message</button>
                    <?php endif; ?>
                    <?= sqlbtn() ?>
                </div>
            </div>

            <div class="pane-tabs" role="tablist">
                <div class="pane-tab active" id="tabBtnAccount" role="tab" tabindex="0" onclick="switchTab('account')">Account Management</div>
                <?php if ($hasMsg): ?><div class="pane-tab" id="tabBtnMessages" role="tab" tabindex="0" onclick="switchTab('messages')">Direct Messages</div><?php endif; ?>
                <div class="pane-tab" id="tabBtnActivity" role="tab" tabindex="0" onclick="switchTab('activity')">Activity</div>
            </div>

            <div class="pane-body" id="tab-account" style="display:flex;">
                <div class="profile-grid">
                    <div class="profile-field"><label>System Role</label><div id="profileRole"></div></div>
                    <div class="profile-field"><label>Account Status</label><div id="profileStatus" style="font-weight:800;"></div></div>
                    <div class="profile-field"><label>Username</label><div id="profileUsername"></div></div>
                    <div class="profile-field"><label>Email</label><div id="profileEmail"></div></div>
                    <div class="profile-field"><label>Last Login</label><div id="profileLogin"></div></div>
                    <div class="profile-field"><label>Account Created</label><div id="profileCreated"></div></div>
                    <div class="profile-field" style="grid-column:1/-1"><label>Assigned Projects</label><div id="profileProjects"></div></div>
                </div>

                <form method="post" class="account-form" id="editUserForm">
                    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                    <input type="hidden" name="action" value="update_user">
                    <input type="hidden" name="user_id" id="editUserId" value="0">
                    <label>Full name<input class="edit-control" name="full_name" id="editFullName" required minlength="3"></label>
                    <label>Username<input class="edit-control" name="username" id="editUsername" required pattern="[a-z0-9._]{4,50}" title="4–50 lowercase letters, numbers, dots or underscores"></label>
                    <label>Email<input class="edit-control" name="email" id="editEmail" type="email"></label>
                    <label>Role
                        <select class="edit-control" name="role_id" id="editRoleId" required>
                            <?php foreach ($roleOptions as $r): ?>
                                <option value="<?= (int)$r['id'] ?>"><?= h($r['role_name'] ?: $r['role_key']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small class="muted" id="selfRoleNote" style="display:none;font-weight:600">You cannot change your own role.</small>
                    </label>
                    <button class="btn" type="submit"><?= ico('check') ?>Save account</button>
                </form>

                <h3 style="font-size:1rem;font-weight:800;margin-top:20px;margin-bottom:6px;">Role-based access</h3>
                <p class="muted">This account inherits permissions from its assigned role. View or manage permissions in <a href="roles.php" style="font-weight:800;color:var(--ok-ink);text-decoration:underline">Roles &amp; permissions</a>.</p>

                <div class="action-row">
                    <form method="post" id="toggleForm" onsubmit="return confirmToggle()">
                        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                        <input type="hidden" name="action" value="toggle_user">
                        <input type="hidden" name="user_id" id="toggleUserId" value="0">
                        <button class="btn-sm danger" type="submit" id="toggleUserBtn"><?= ico('ban') ?> <span>Deactivate account</span></button>
                    </form>
                    <form method="post" onsubmit="return confirm('Clear failed login attempts for this user?')">
                        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                        <input type="hidden" name="action" value="unlock_account">
                        <input type="hidden" name="user_id" id="unlockUserId" value="0">
                        <button class="btn-sm" type="submit"><?= ico('unlock') ?> Unlock login</button>
                    </form>
                    <form method="post" class="password-form" onsubmit="return confirm('Reset this user\'s password?')">
                        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                        <input type="hidden" name="action" value="reset_password">
                        <input type="hidden" name="user_id" id="resetUserId" value="0">
                        <input name="new_password" id="resetPw" type="text" minlength="8" required autocomplete="new-password" placeholder="New password (letters + numbers)" aria-label="New password">
                        <button type="button" class="btn-sm" onclick="genPassword('resetPw')" title="Generate a random password"><?= ico('refresh') ?></button>
                        <button class="btn-sm" type="submit"><?= ico('key') ?> Reset password</button>
                    </form>
                </div>
            </div>

            <?php if ($hasMsg): ?>
            <div class="pane-body" id="tab-messages" style="display:none;padding:0;">
                <div class="chat-thread" id="chatThread" style="padding:20px;"></div>
                <form method="post" class="chat-input-area" id="composeForm">
                    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                    <input type="hidden" name="action" value="send_message">
                    <input type="hidden" name="receiver_id" id="msgReceiver" value="0">
                    <input type="hidden" name="return_uid" id="msgReturn" value="0">
                    <input type="text" name="subject" id="msgSubject" maxlength="200" placeholder="Subject" aria-label="Subject" style="max-width:180px">
                    <input type="text" name="message" id="chatInput" required maxlength="2000" placeholder="Write a message to this user..." aria-label="Message" autocomplete="off">
                    <button type="submit" class="send-btn" title="Send"><?= ico('send') ?></button>
                </form>
            </div>
            <?php endif; ?>

            <div class="pane-body" id="tab-activity" style="display:none;">
                <div id="activityBody"><div class="empty" style="border:none">Select the Activity tab to load history.</div></div>
            </div>

            <?= sqlbox('users', 'messages', 'activity') ?>
        </div>
    </section>

    <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
</main>
</div>
</div>

<script>
const rawMessages = <?= json_encode($messages, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const currentAdminId = <?= (int)$adminId ?>;
const CSRF = <?= json_encode((string)$_SESSION['csrf'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const initialUid = <?= (int)$selUid ?>;
const initialTab = <?= json_encode($selTab) ?>;

let activeUid = 0;
let activeUsername = '';
let activeName = '';
let activeIsSelf = false;
let activeStatus = 'active';

function formatTime(dateStr) {
    if (!dateStr) return '—';
    const d = new Date(dateStr);
    if (Number.isNaN(d.getTime())) return '—';
    const diffMins = Math.floor((Date.now() - d.getTime()) / 60000);
    if (diffMins < 1) return 'Just now';
    if (diffMins < 60) return diffMins + 'm ago';
    const diffHours = Math.floor(diffMins / 60);
    if (diffHours < 24) return diffHours + 'h ago';
    return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
}

function formatFullDate(dateStr) {
    if (!dateStr) return 'Never';
    const d = new Date(dateStr);
    if (Number.isNaN(d.getTime())) return 'Never';
    return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

function escapeText(s) {
    const div = document.createElement('div');
    div.textContent = s == null ? '' : String(s);
    return div.innerHTML;
}

function getInitials(name) {
    if (!name) return '?';
    const parts = String(name).trim().split(/\s+/);
    let out = parts[0].charAt(0);
    if (parts.length > 1) out += parts[parts.length - 1].charAt(0);
    return out.toUpperCase();
}

function toggleBox(id) {
    const box = document.getElementById(id);
    if (!box) return;
    ['createAccount', 'broadcastBox'].forEach(other => {
        const o = document.getElementById(other);
        if (o && other !== id) o.hidden = true;
    });
    box.hidden = !box.hidden;
    if (!box.hidden) {
        box.scrollIntoView({ behavior: 'smooth', block: 'center' });
        const first = box.querySelector('input:not([type=hidden])');
        if (first) first.focus();
    }
}

function genPassword(inputId) {
    const letters = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ';
    const digits = '23456789';
    const all = letters + digits;
    const buf = new Uint32Array(12);
    crypto.getRandomValues(buf);
    let pw = letters[buf[0] % letters.length] + digits[buf[1] % digits.length];
    for (let i = 2; i < 12; i++) pw += all[buf[i] % all.length];
    document.getElementById(inputId).value = pw;
}

function selectContactFromEl(el, opts) {
    opts = opts || {};
    const d = el.dataset;
    activeUid = parseInt(d.uid || '0', 10);
    activeUsername = d.username || '';
    activeName = d.name || '';
    activeIsSelf = d.self === '1';
    activeStatus = d.status || 'active';

    ['editUserId', 'toggleUserId', 'resetUserId', 'unlockUserId', 'msgReturn'].forEach(id => {
        const f = document.getElementById(id);
        if (f) f.value = activeUid;
    });
    const rcv = document.getElementById('msgReceiver');
    if (rcv) rcv.value = activeUid;

    document.getElementById('editFullName').value = d.name || '';
    document.getElementById('editUsername').value = d.username || '';
    document.getElementById('editEmail').value = d.email || '';
    const roleSel = document.getElementById('editRoleId');
    roleSel.value = d.roleid || '';
    roleSel.disabled = activeIsSelf;               // server also refuses self role changes
    document.getElementById('selfRoleNote').style.display = activeIsSelf ? 'block' : 'none';
    if (activeIsSelf) roleSel.removeAttribute('name'); else roleSel.setAttribute('name', 'role_id');
    // A disabled select is not submitted, so carry the current role in a hidden field for self-edits.
    let hid = document.getElementById('selfRoleHidden');
    if (activeIsSelf) {
        if (!hid) {
            hid = document.createElement('input');
            hid.type = 'hidden'; hid.id = 'selfRoleHidden'; hid.name = 'role_id';
            document.getElementById('editUserForm').appendChild(hid);
        }
        hid.value = d.roleid || '';
    } else if (hid) {
        hid.remove();
    }

    document.querySelectorAll('.contact-item').forEach(c => c.classList.remove('active'));
    el.classList.add('active');

    const roleLabel = d.rolename || (d.role ? d.role.charAt(0).toUpperCase() + d.role.slice(1) : '');
    document.getElementById('activeName').textContent = (d.name || 'Select a user') + (activeIsSelf ? ' (you)' : '');
    document.getElementById('activeRole').textContent = roleLabel + ' · @' + (d.username || '');

    document.getElementById('profileRole').textContent = roleLabel;
    document.getElementById('profileUsername').textContent = d.username || '';
    document.getElementById('profileEmail').textContent = d.email || '—';
    document.getElementById('profileProjects').textContent = d.projects || 'None';
    document.getElementById('profileLogin').textContent = formatFullDate(d.login);
    document.getElementById('profileCreated').textContent = formatFullDate(d.created);

    const statusEl = document.getElementById('profileStatus');
    statusEl.textContent = activeStatus ? activeStatus.charAt(0).toUpperCase() + activeStatus.slice(1) : '—';
    statusEl.style.color = activeStatus === 'active' ? 'var(--ok-ink)' : 'var(--err)';

    const tBtn = document.getElementById('toggleUserBtn');
    tBtn.querySelector('span').textContent = activeStatus === 'active' ? 'Deactivate account' : 'Reactivate account';
    tBtn.classList.toggle('danger', activeStatus === 'active');
    tBtn.disabled = activeIsSelf && activeStatus === 'active';
    tBtn.title = tBtn.disabled ? 'You cannot deactivate your own account' : '';

    const sub = document.getElementById('msgSubject');
    if (sub) sub.value = '';
    const inp = document.getElementById('chatInput');
    if (inp) inp.value = '';
    activityLoadedFor = 0;

    switchTab(opts.tab || 'account');

    if (!opts.silent && window.innerWidth <= 768) {
        document.getElementById('splitView').classList.add('mobile-show');
    }
}

function closeMobileChat() {
    document.getElementById('splitView').classList.remove('mobile-show');
}

function switchTab(tab) {
    const hasMsgTab = !!document.getElementById('tab-messages');
    if (tab === 'messages' && !hasMsgTab) tab = 'account';
    ['account', 'messages', 'activity'].forEach(t => {
        const pane = document.getElementById('tab-' + t);
        const btn = document.getElementById('tabBtn' + t.charAt(0).toUpperCase() + t.slice(1));
        if (btn) btn.classList.toggle('active', t === tab);
        if (pane) pane.style.display = t === tab ? 'flex' : 'none';
    });
    if (tab === 'messages') renderChat(activeUsername);
    if (tab === 'activity') loadActivity(activeUid);
}

/* ---------- messages (persisted via send_message / delete_message) ---------- */
function renderChat(username) {
    const thread = document.getElementById('chatThread');
    if (!thread) return;
    thread.innerHTML = '';
    const msgs = rawMessages.filter(m => m.receiver_id === null || m.receiver_username === username);

    if (!msgs.length) {
        thread.innerHTML = '<div class="empty" style="border:none;margin-top:20px;">No messages for this user yet. Send the first one below.</div>';
        return;
    }

    msgs.forEach(msg => {
        const isMine = msg.sender_id === currentAdminId;
        const broadcast = msg.receiver_id === null;
        const status = broadcast ? 'Broadcast' : (isMine ? (msg.is_read ? 'Read' : 'Delivered, not read yet') : '');
        const del = `
            <form method="post" class="msg-del" onsubmit="return confirm('Delete this message for everyone?')">
                <input type="hidden" name="csrf" value="${escapeText(CSRF)}">
                <input type="hidden" name="action" value="delete_message">
                <input type="hidden" name="message_id" value="${msg.message_id}">
                <input type="hidden" name="return_uid" value="${activeUid}">
                <button type="submit" title="Delete message" aria-label="Delete message">&times;</button>
            </form>`;
        thread.insertAdjacentHTML('beforeend', `
            <div class="chat-bubble ${isMine ? 'mine' : 'theirs'}">
                <div class="contact-avatar" style="width:32px;height:32px;font-size:.7rem;background:${isMine ? 'var(--lime)' : 'var(--forest)'};color:${isMine ? 'var(--forest)' : 'var(--lime)'};">
                    ${escapeText(getInitials(msg.sender_name))}
                </div>
                <div>
                    <div class="chat-content">
                        <strong style="display:block;font-size:.75rem;margin-bottom:4px;color:var(--muted);">
                            ${isMine ? 'You' : escapeText(msg.sender_name)}
                            ${msg.topic ? ' &middot; <span style="font-weight:normal;font-style:italic;">#' + escapeText(msg.topic) + '</span>' : ''}
                        </strong>
                        ${escapeText(msg.message)}
                    </div>
                    <div class="chat-meta">${escapeText(formatTime(msg.created_at))}${status ? ' &middot; ' + escapeText(status) : ''} ${del}</div>
                </div>
            </div>`);
    });
    thread.scrollTop = thread.scrollHeight;
}

/* ---------- activity tab ---------- */
let activityLoadedFor = 0;
async function loadActivity(uid) {
    const box = document.getElementById('activityBody');
    if (!uid || activityLoadedFor === uid) return;
    box.innerHTML = '<div class="empty" style="border:none">Loading…</div>';
    try {
        const res = await fetch('accounts.php?ajax=activity&uid=' + encodeURIComponent(uid), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const data = await res.json();
        if (!res.ok || data.error) throw new Error(data.error || 'Request failed');
        if (uid !== activeUid) return;   // user switched while loading
        activityLoadedFor = uid;

        const events = (data.events || []).map(e => `
            <li><div><strong>${escapeText(e.action)}</strong> <span class="muted">by ${escapeText(e.actor)}</span>
            ${e.remarks ? '<div class="muted">' + escapeText(e.remarks) + '</div>' : ''}</div>
            <time>${escapeText(formatFullDate(e.at))}</time></li>`).join('');
        const logins = (data.logins || []).map(l => `
            <li><div><span class="pc-badge ${l.ok ? 'ok' : 'bad'}">${l.ok ? 'Success' : 'Failed'}</span>
            <span class="muted">${l.ip ? 'from ' + escapeText(l.ip) : ''}</span></div>
            <time>${escapeText(formatFullDate(l.at))}</time></li>`).join('');

        box.innerHTML = `
            <div class="act-summary ${data.failed_24h >= 3 ? 'warn' : ''}">
                <strong>${data.failed_24h}</strong> failed sign-in attempt${data.failed_24h === 1 ? '' : 's'} in the last 24 hours
                ${data.failed_24h >= 3 ? ' — the account may be locked. Use “Unlock login” on the Account tab.' : ''}
            </div>
            <h3 class="act-h">Account changes</h3>
            <ul class="act-list">${events || '<li class="muted">No recorded changes for this account.</li>'}</ul>
            <h3 class="act-h">Recent sign-in attempts</h3>
            <ul class="act-list">${logins || '<li class="muted">No sign-in attempts recorded.</li>'}</ul>`;
    } catch (err) {
        box.innerHTML = '<div class="empty" style="border:none">Could not load activity. Please try again.</div>';
    }
}

/* ---------- list filters ---------- */
function filterContacts() {
    const q = document.getElementById('searchContacts').value.trim().toLowerCase();
    const role = document.getElementById('filterRole').value;
    const status = document.getElementById('filterStatus').value;
    let shown = 0;
    const items = document.querySelectorAll('.contact-item');
    items.forEach(item => {
        const d = item.dataset;
        const hay = (d.name + ' ' + d.username + ' ' + d.rolename + ' ' + d.projects + ' ' + d.email).toLowerCase();
        const match = (!q || hay.includes(q)) && (!role || d.role === role) && (!status || d.status === status);
        item.style.display = match ? 'flex' : 'none';
        if (match) shown++;
    });
    document.getElementById('contactCount').textContent = 'Showing ' + shown + ' of ' + items.length + ' accounts';
    const nm = document.getElementById('noMatch');
    if (nm) nm.style.display = items.length && !shown ? 'block' : 'none';
}

function confirmToggle() {
    if (activeStatus === 'active') {
        return confirm('Deactivate ' + activeName + '? They will no longer be able to sign in.');
    }
    return confirm('Reactivate ' + activeName + '?');
}

document.addEventListener('DOMContentLoaded', () => {
    filterContacts();
    const target = (initialUid && document.getElementById('contact-' + initialUid)) || document.querySelector('.contact-item');
    if (target) {
        selectContactFromEl(target, { tab: initialUid ? initialTab : 'account', silent: !initialUid });
        target.scrollIntoView({ block: 'nearest' });
    }
});

(() => {
  const $ = s => document.querySelector(s);
  const sqlBtns = document.querySelectorAll('.sqlbtn');
  const allBtn  = $('#sqlAll');
  if (!allBtn) return;
  const allSpan = allBtn.querySelector('span');

  function syncAllBtn() {
    const total = document.querySelectorAll('.host').length;
    const open  = document.querySelectorAll('.host.sql-open').length;
    const all   = total > 0 && open === total;
    allBtn.setAttribute('aria-pressed', all ? 'true' : 'false');
    allSpan.textContent = all ? 'Hide SQL' : 'Show SQL';
  }

  sqlBtns.forEach(b => b.addEventListener('click', () => {
    const host = b.closest('.host');
    if (!host) return;
    const on = host.classList.toggle('sql-open');
    b.setAttribute('aria-expanded', on ? 'true' : 'false');
    syncAllBtn();
  }));

  allBtn.addEventListener('click', () => {
    const on = allBtn.getAttribute('aria-pressed') !== 'true';
    document.querySelectorAll('.host').forEach(h => h.classList.toggle('sql-open', on));
    sqlBtns.forEach(b => b.setAttribute('aria-expanded', on ? 'true' : 'false'));
    allBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
    allSpan.textContent = on ? 'Hide SQL' : 'Show SQL';
  });
})();
</script>
</body>
</html>