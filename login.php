<?php
/*
 * ARCHION login (FR-01 to FR-03, FR-20, AT-01 to AT-03, AT-11)
 * Matches archion_cwims.sql:
 *   users.role_id -> roles.role_key ('admin', 'project_manager', 'staff' = Site Engineer)
 *   role_permissions -> permissions    loaded into the session at sign-in
 *   login_attempts                     lockout (survives cleared cookies)
 *   audit_log, users.last_login_at     sign-in history
 */

$configFile = __DIR__ . '/config/database.php';
if (is_file($configFile)) {
    require_once $configFile;
}

$defaultStaffRedirect = is_dir(__DIR__ . '/staff') ? 'staff/dashboard.php' : 'site_engineer/dashboard.php';

$defaults = [
    'DB_HOST'            => 'localhost',
    'DB_NAME'            => 'archion_cwims',
    'DB_USER'            => 'root',
    'DB_PASS'            => '',
    'REDIRECT_ADMIN'     => 'admin/dashboard.php',
    'REDIRECT_PM'        => 'project_manager/dashboard.php',
    'REDIRECT_STAFF'     => $defaultStaffRedirect,
    'SESSION_TIMEOUT'    => 1800,   // 30 minutes of inactivity
    'MAX_LOGIN_ATTEMPTS' => 5,      // failures per account
    'LOGIN_LOCKOUT_SECS' => 300,    // 5 minutes
];
foreach ($defaults as $k => $v) {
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

function client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

function is_https_request(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    return false;
}

if (!function_exists('audit_log')) {
    function audit_log($userId, string $action, string $table = '', $recordId = null, string $details = ''): void
    {
        try {
            $st = db()->prepare(
                'INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $userId !== null ? (int)$userId : null,
                $action,
                $table !== '' ? $table : null,
                $recordId !== null ? (int)$recordId : null,
                $details !== '' ? $details : null,
                client_ip() ?: null,
            ]);
        } catch (Throwable $e) {
            error_log('[CWIMS audit] ' . $e->getMessage());
        }
    }
}

/** Find an account by username or email, with its role. */
function find_user(string $identifier): ?array
{
    $st = db()->prepare(
        'SELECT u.id, u.role_id, u.full_name, u.username, u.email, u.password, u.status,
                r.role_key, r.role_name
           FROM users u
           JOIN roles r ON r.id = u.role_id
          WHERE u.username = ? OR u.email = ?
          ORDER BY (u.username = ?) DESC, u.id ASC
          LIMIT 1'
    );
    $st->execute([$identifier, $identifier, $identifier]);
    $row = $st->fetch();
    return $row ?: null;
}

/** Too many recent failures for this account, or from this address? */
function is_locked_out(string $account): bool
{
    $window = max(1, (int)LOGIN_LOCKOUT_SECS);
    $maxAcc = max(1, (int)MAX_LOGIN_ATTEMPTS);
    $maxIp  = $maxAcc * 4;

    // Failures for this account since its last successful sign-in
    $st = db()->prepare(
        'SELECT COUNT(*)
           FROM login_attempts
          WHERE username = ?
            AND was_success = 0
            AND attempted_at > (NOW() - INTERVAL ? SECOND)
            AND id > COALESCE((
                SELECT MAX(id)
                  FROM login_attempts
                 WHERE username = ? AND was_success = 1
            ), 0)'
    );
    $st->execute([$account, $window, $account]);
    if ((int)$st->fetchColumn() >= $maxAcc) {
        return true;
    }

    // Higher limit per address to slow down credential stuffing
    $ip = client_ip();
    if ($ip !== '') {
        $st = db()->prepare(
            'SELECT COUNT(*)
               FROM login_attempts
              WHERE ip_address = ?
                AND was_success = 0
                AND attempted_at > (NOW() - INTERVAL ? SECOND)'
        );
        $st->execute([$ip, $window]);
        if ((int)$st->fetchColumn() >= $maxIp) {
            return true;
        }
    }

    return false;
}

function record_attempt(string $account, bool $success): void
{
    $st = db()->prepare(
        'INSERT INTO login_attempts (username, ip_address, was_success)
         VALUES (?, ?, ?)'
    );
    $st->execute([$account, client_ip() ?: null, $success ? 1 : 0]);
}

/** Permission keys granted to a role, e.g. 'materials.request'. */
function role_permissions(int $roleId): array
{
    $st = db()->prepare(
        'SELECT p.permission_key
           FROM role_permissions rp
           JOIN permissions p ON p.id = rp.permission_id
          WHERE rp.role_id = ?
          ORDER BY p.permission_key ASC'
    );
    $st->execute([$roleId]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

$redirects = [
    'admin'           => 'admin/dashboard.php',
    'project_manager' => 'project_manager/dashboard.php',
    'staff'           => $defaultStaffRedirect,
];

$year = date('Y');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => is_https_request(),
    ]);
    session_start();
}

// Already signed in and still active: go straight to the workspace
if (!empty($_SESSION['user']) && (time() - (int)($_SESSION['last'] ?? 0)) < (int)SESSION_TIMEOUT) {
    $activeRole = (string)($_SESSION['user']['role'] ?? '');
    if (isset($redirects[$activeRole])) {
        $_SESSION['last'] = time();
        header('Location: ' . $redirects[$activeRole]);
        exit;
    }
}

$error = '';
$notice = '';
if (isset($_GET['expired'])) {
    $notice = 'Your session expired. Please log in again.';
} elseif (isset($_GET['logout'])) {
    $notice = 'You have been logged out.';
}

$username = '';
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if (!hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        $error = 'Your form expired. Please try again.';
    } elseif ($username === '' || $password === '') {
        $error = 'Enter your username or email and password.';
    } else {
        try {
            $foundUser = find_user($username);
            // Count by the canonical username when found so username and email share one limit
            $account = $foundUser['username'] ?? mb_substr($username, 0, 80);

            if (is_locked_out($account)) {
                $mins = max(1, (int)ceil((int)LOGIN_LOCKOUT_SECS / 60));
                $error = 'Too many attempts. Please wait ' . $mins . ' minute' . ($mins === 1 ? '' : 's') . ' and try again.';
            } else {
                // Verify against a dummy hash when no account exists to keep timing consistent
                $dummyHash = '$2y$10$1N0n0wZjQGg6wr6UHvEDYuyy8U2H0zK0Rv9jAj47PMHZed88bv0mK';
                $hash = ($foundUser && !empty($foundUser['password'])) ? (string)$foundUser['password'] : $dummyHash;
                $roleKey = (string)($foundUser['role_key'] ?? '');
                $ok = password_verify($password, $hash)
                    && $foundUser !== null
                    && strtolower((string)($foundUser['status'] ?? '')) === 'active'
                    && isset($redirects[$roleKey]);

                record_attempt($account, $ok);

                if ($ok) {
                    $userId      = (int)$foundUser['id'];
                    $roleId      = (int)$foundUser['role_id'];
                    $permissions = role_permissions($roleId);

                    db()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$userId]);

                    session_regenerate_id(true);
                    $_SESSION = [
                        'user_id' => $userId,
                        'user'    => [
                            'id'          => $userId,
                            'name'        => (string)$foundUser['full_name'],
                            'username'    => (string)$foundUser['username'],
                            'email'       => (string)($foundUser['email'] ?? ''),
                            'role_id'     => $roleId,
                            'role'        => $roleKey,
                            'role_label'  => (string)$foundUser['role_name'],
                            'permissions' => $permissions,
                        ],
                        'last'    => time(),
                        'csrf'    => bin2hex(random_bytes(32)),
                    ];

                    audit_log($userId, 'Login', 'users', $userId, 'Role: ' . (string)$foundUser['role_name']);

                    header('Location: ' . $redirects[$roleKey]);
                    exit;
                }

                $failedId = $foundUser ? (int)$foundUser['id'] : null;
                audit_log($failedId, 'Login failed', 'users', $failedId, 'Identifier: ' . mb_substr($username, 0, 50));
                $error = 'Incorrect username/email or password.';
            }
        } catch (Throwable $e) {
            error_log('[CWIMS login] ' . $e->getMessage());
            $error = 'The system is unavailable right now. Please try again shortly.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Log in | ARCHION</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root{--lime:#C6E86B;--lime-d:#B3D84F;--forest:#0F2019;--ink:#111;--grey:#EDEDEC;--paper:#F6F6F4;--muted:#5d6560;--err:#8a2a22;--font:'Manrope',system-ui,sans-serif}
*{margin:0;padding:0;box-sizing:border-box}
html{overflow-y:scroll}
body{font-family:var(--font);color:var(--ink);background:#fff;line-height:1.6;min-height:100vh}
a{color:inherit;text-decoration:none}
button,input{font-family:inherit}
:focus-visible{outline:3px solid var(--lime-d);outline-offset:2px}
.logo{display:flex;align-items:center;gap:10px;font-weight:800;font-size:1.25rem;letter-spacing:-.02em}
.logo b{width:30px;height:30px;background:var(--forest);color:var(--lime);display:grid;place-items:center;font-size:1rem;clip-path:polygon(0 0,100% 0,100% 100%,0 100%,0 30%,35% 0)}
.logo.light{color:#fff}.logo.light b{background:var(--lime);color:var(--forest)}
.wrap{display:grid;grid-template-columns:1.1fr 1fr;min-height:100vh}

/* left showcase panel */
.show{position:relative;background:var(--forest);color:#fff;padding:48px 56px;display:flex;flex-direction:column;justify-content:space-between;overflow:hidden;clip-path:polygon(0 0,100% 0,92% 100%,0 100%);margin-right:-4vw;z-index:2}
.show>img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;filter:grayscale(1);opacity:.2}
.show>*{position:relative}
.shape{position:absolute!important;background:rgba(198,232,107,.12);transform:skewX(-35deg);pointer-events:none}
.s1{right:12%;top:18%;width:240px;height:110px}.s2{left:-60px;bottom:20%;width:300px;height:120px;background:rgba(255,255,255,.05)}
.show h1{font-size:clamp(2.2rem,4vw,3.4rem);letter-spacing:-.03em;line-height:1.08;font-weight:700;max-width:14ch}
.show .lead{color:#b7c2bb;margin-top:18px;max-width:42ch;font-size:.95rem}
.points{list-style:none;margin-top:32px;display:grid;gap:14px;max-width:46ch}
.points li{display:flex;gap:12px;font-size:.9rem;color:#dfe6e1}
.points svg{width:18px;height:18px;color:var(--lime);flex:none;margin-top:3px}
.secure{list-style:none;display:flex;gap:10px;flex-wrap:wrap}
.secure li{display:flex;align-items:center;gap:10px;font-size:.78rem;color:#cfd8d2;border:1px solid rgba(255,255,255,.14);padding:10px 14px;clip-path:polygon(0 0,calc(100% - 12px) 0,100% 12px,100% 100%,0 100%)}
.secure svg{width:18px;height:18px;color:var(--lime);flex:none}

/* right form panel */
.panel{display:flex;flex-direction:column;justify-content:flex-start;padding:40px 56px 32px 10vw;background:#fff}
.top{display:flex;justify-content:space-between;align-items:center;font-size:.86rem;font-weight:600}
.top a:hover{color:var(--muted)}
.form-box{max-width:520px;width:100%;margin:auto 0;padding:32px 0}
.form-box h2{font-size:2.1rem;letter-spacing:-.03em;line-height:1.1;font-weight:700}
.form-box>p{color:var(--muted);margin:10px 0 24px;font-size:.92rem}
.msg{padding:12px 14px;font-size:.88rem;margin-bottom:18px;border-left:4px solid}
.msg.err{background:#f9e6e4;color:var(--err);border-color:var(--err)}
.msg.ok{background:#e6f1d2;color:#2c4a14;border-color:var(--lime-d)}
label{display:block;font-size:.82rem;font-weight:700;margin-bottom:6px}
.field{margin-bottom:18px;position:relative}
input{width:100%;border:1px solid #dcdcd8;background:var(--paper);padding:14px;font-size:.95rem;border-radius:8px;transition:border-color .2s,background .2s}
input:focus{outline:none;border-color:var(--forest);background:#fff;box-shadow:0 0 0 3px rgba(198,232,107,.55)}
.toggle{position:absolute;right:6px;bottom:6px;background:none;border:0;padding:8px 12px;font-size:.78rem;font-weight:700;cursor:pointer;color:var(--muted)}
.btn{width:100%;display:flex;justify-content:center;align-items:center;gap:10px;background:var(--lime);color:var(--ink);border:0;font-weight:700;font-size:.95rem;padding:15px;border-radius:8px;cursor:pointer;transition:background .2s}
.btn:hover{background:var(--lime-d)}
.btn svg{width:16px;height:16px}
.help{margin-top:20px;font-size:.86rem;color:var(--muted)}
.help a{color:var(--ink);font-weight:700;text-decoration:underline;text-underline-offset:3px}
.role-note{margin-top:22px;padding-top:18px;border-top:1px solid #eee;font-size:.8rem;color:var(--muted)}
.foot{font-size:.76rem;color:var(--muted)}

.demo-box{margin-top:18px;border:1px solid #e2e5df;border-radius:8px;background:var(--paper);padding:12px 14px;font-size:.78rem}
.demo-box summary{font-weight:700;cursor:pointer;color:var(--forest);user-select:none}
.demo-grid{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:10px}
.demo-btn{text-align:left;background:#fff;border:1px solid #d8ddd6;border-radius:6px;padding:7px 10px;cursor:pointer;font-size:.75rem;transition:border-color .15s,background .15s}
.demo-btn:hover{border-color:var(--forest);background:#f0f6e3}
.demo-btn strong{display:block;color:var(--forest)}
.demo-btn span{color:var(--muted)}

@media (prefers-reduced-motion:no-preference){.form-box>*{animation:up .6s both}.form-box>*:nth-child(2){animation-delay:.08s}.form-box>*:nth-child(3){animation-delay:.16s}.form-box>*:nth-child(4){animation-delay:.24s}}
@keyframes up{from{opacity:0;transform:translateY(14px)}}

@media(max-width:900px){
.wrap{grid-template-columns:1fr}
.show{clip-path:polygon(0 0,100% 0,100% 94%,0 100%);margin:0;padding:32px 6% 64px;gap:28px}
.show h1{font-size:2rem}.points,.secure{display:none}
.panel{padding:8px 6% 28px}
.form-box{margin:auto 0;padding:28px 0}
.demo-grid{grid-template-columns:1fr}
}
</style>
</head>
<body>
<div class="wrap">
    <aside class="show">
        <img src="https://images.unsplash.com/photo-1486406146926-c627a92ad1ab?auto=format&fit=crop&w=1400&q=80" alt="">
        <i class="shape s1"></i><i class="shape s2"></i>
        <a href="index.php" class="logo light"><b>A</b>ARCHION</a>
        <div>
            <h1>Welcome back to your workspace.</h1>
            <p class="lead">Pick up where your site left off. Your database role routes you directly to your authorized workspace.</p>
            <ul class="points">
                <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l4 4 10-10"/></svg><strong>Administrators</strong> manage users, master records, and the full audit trail.</li>
                <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l4 4 10-10"/></svg><strong>Project Managers</strong> oversee assigned sites, review submissions, and approve requests.</li>
                <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l4 4 10-10"/></svg><strong>Site Engineers</strong> log daily progress, request materials, and submit field expenses.</li>
            </ul>
        </div>
        <ul class="secure" aria-label="Security">
            <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2 4 5v6c0 5 3.4 9.3 8 11 4.6-1.7 8-6 8-11V5l-8-3zM9 12l2 2 4-4"/></svg><span>Passwords are stored hashed</span></li>
            <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 7v5l3 2"/></svg><span>Auto sign-out after <?= (int)(SESSION_TIMEOUT / 60) ?> minutes</span></li>
            <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10h16v11H4zM8 10V7a4 4 0 0 1 8 0v3"/></svg><span>3-role access checked on the server</span></li>
        </ul>
    </aside>

    <main class="panel">
        <div class="top">
            <a href="index.php">&larr; Back to home</a>
            <a href="request_account.php">Request an account</a>
        </div>

        <div class="form-box">
            <h2>Log in to your workspace</h2>
            <p>Sign in with the username or email assigned by your administrator.</p>

            <div aria-live="polite">
                <?php if ($error): ?><div class="msg err" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
                <?php if ($notice && !$error): ?><div class="msg ok"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
            </div>

            <form method="post" action="login.php" novalidate>
                <input type="hidden" name="csrf" value="<?= htmlspecialchars((string)$_SESSION['csrf'], ENT_QUOTES, 'UTF-8') ?>">
                <div class="field">
                    <label for="username">Username or Email</label>
                    <input id="username" name="username" type="text" autocomplete="username" autocapitalize="none" spellcheck="false" required value="<?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?>" <?= $error ? '' : 'autofocus' ?>>
                </div>
                <div class="field">
                    <label for="password">Password</label>
                    <input id="password" name="password" type="password" autocomplete="current-password" required>
                    <button type="button" class="toggle" id="toggle" aria-controls="password" aria-pressed="false">Show</button>
                </div>
                <button class="btn" type="submit">Log in <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
            </form>

            <details class="demo-box">
                <summary>Demo Accounts (Click to autofill &middot; Password: <code>password</code>)</summary>
                <div class="demo-grid">
                    <button type="button" class="demo-btn" data-user="admin"><strong>Admin 1: admin</strong><span>System Administrator</span></button>
                    <button type="button" class="demo-btn" data-user="admin_clara"><strong>Admin 2: admin_clara</strong><span>Clara Mendoza</span></button>
                    <button type="button" class="demo-btn" data-user="pm_mark"><strong>PM 1: pm_mark</strong><span>Mark Jean Sala</span></button>
                    <button type="button" class="demo-btn" data-user="pm_elena"><strong>PM 2: pm_elena</strong><span>Elena Reyes</span></button>
                    <button type="button" class="demo-btn" data-user="engineer1"><strong>Engineer 1: engineer1</strong><span>Site Engineer User</span></button>
                    <button type="button" class="demo-btn" data-user="engineer2"><strong>Engineer 2: engineer2</strong><span>Mateo Santos</span></button>
                    <button type="button" class="demo-btn" data-user="engineer3"><strong>Engineer 3: engineer3</strong><span>Lara Dizon</span></button>
                </div>
            </details>

            <p class="help">Forgot your password or locked out?<br><a href="contact_admin.php?topic=password">Talk to your administrator</a></p>
            <p class="role-note">You'll be routed automatically to the <strong>Administrator</strong>, <strong>Project Manager</strong>, or <strong>Site Engineer</strong> workspace. Sessions expire after <?= (int)(SESSION_TIMEOUT / 60) ?> minutes of inactivity.</p>
        </div>

        <div class="foot">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
    </main>
</div>
<script>
const pw = document.getElementById('password'),
      tg = document.getElementById('toggle'),
      un = document.getElementById('username');

if (pw && tg) {
    tg.addEventListener('click', () => {
        const show = pw.type === 'password';
        pw.type = show ? 'text' : 'password';
        tg.textContent = show ? 'Hide' : 'Show';
        tg.setAttribute('aria-pressed', show ? 'true' : 'false');
    });
}

if (un && pw) {
    document.querySelectorAll('.demo-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            un.value = btn.dataset.user || '';
            pw.value = 'password';
            un.focus();
        });
    });
}
</script>
</body>
</html>