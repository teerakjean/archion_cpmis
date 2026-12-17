<?php
/*
 * ARCHION request an account
 * Visitors submit a request; an administrator reviews it and creates the account.
 * Uses config/database.php exactly like login.php. No password is collected here.
 * Requires the account_requests table (see account_requests.sql; created automatically if missing).
 */

$configFile = __DIR__ . '/config/database.php';
if (is_file($configFile)) require_once $configFile;

$defaults = [
    'DB_HOST' => 'localhost', 'DB_NAME' => 'archion_cwims', 'DB_USER' => 'root', 'DB_PASS' => '',
    'REDIRECT_ADMIN' => 'admin/dashboard.php', 'REDIRECT_PM' => 'project_manager/dashboard.php',
    'REDIRECT_STAFF' => 'staff/dashboard.php',
    'SESSION_TIMEOUT' => 1800,
    'REQUEST_LIMIT_PER_HOUR' => 3,   // submissions allowed per browser session per hour
];
foreach ($defaults as $k => $v) { if (!defined($k)) define($k, $v); }
$requestLimitPerHour = defined('REQUEST_LIMIT_PER_HOUR')
    ? (int) constant('REQUEST_LIMIT_PER_HOUR')
    : (int) $defaults['REQUEST_LIMIT_PER_HOUR'];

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
if (!function_exists('audit_log')) {
    function audit_log($userId, string $action, string $table = '', $recordId = null, string $details = ''): void {
        error_log('[CWIMS audit] user=' . ($userId ?? 'none') . " action=$action table=$table record=" . ($recordId ?? '-') . ($details ? " $details" : ''));
    }
}

$contactEmail = "admin@example.com";   // same address as index.php and login.php
$redirects = [
    'admin' => REDIRECT_ADMIN,
    'project_manager' => REDIRECT_PM,
    'staff' => REDIRECT_STAFF,
];
$year = date("Y");

session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();

// Signed-in users do not need to request an account
if (!empty($_SESSION['user'])) {
    $lastActivity = (int) ($_SESSION['last'] ?? 0);
    if (time() - $lastActivity < SESSION_TIMEOUT) {
        $role = $_SESSION['user']['role'] ?? '';
        $redirect = $redirects[$role] ?? 'index.php';
        header('Location: ' . $redirect);
        exit;
    }
}
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

// Create the table on first use if it does not exist yet
function ensure_table(): void {
    db()->exec("CREATE TABLE IF NOT EXISTS account_requests (
        request_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        full_name VARCHAR(100) NOT NULL, email VARCHAR(120) NOT NULL, phone VARCHAR(30) NULL, position VARCHAR(100) NULL,
        username VARCHAR(50) NOT NULL, requested_role ENUM('Admin','Staff') NOT NULL DEFAULT 'Staff', reason TEXT NOT NULL,
        status ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending', remarks VARCHAR(255) NULL,
        reviewed_by INT UNSIGNED NULL, reviewed_at DATETIME NULL, ip_address VARCHAR(45) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_status (status), INDEX idx_email (email), INDEX idx_username (username)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// Success screen after redirect (post/redirect/get stops duplicate submissions on refresh)
$doneRef = '';
if (isset($_GET['done']) && !empty($_SESSION['request_ref'])) {
    $doneRef = $_SESSION['request_ref'];
}

$errors = [];
$old = ['full_name' => '', 'email' => '', 'phone' => '', 'position' => '', 'username' => '', 'requested_role' => 'Staff', 'reason' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$doneRef) {
    foreach ($old as $k => $_) $old[$k] = trim((string)($_POST[$k] ?? $old[$k]));
    $old['email'] = strtolower($old['email']);
    $old['username'] = strtolower($old['username']);

    // Rate limit: keep only submissions from the last hour
    $_SESSION['req_times'] = array_values(array_filter($_SESSION['req_times'] ?? [], fn($t) => $t > time() - 3600));

    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $errors['form'] = 'Your form expired. Please try again.';
    } elseif (!empty($_POST['website'])) {
        // Honeypot filled in: pretend success, store nothing
        $_SESSION['request_ref'] = 'REQ-00000'; header('Location: request_account.php?done=1'); exit;
    } elseif (count($_SESSION['req_times']) >= $requestLimitPerHour) {
        $errors['form'] = 'You have sent several requests already. Please wait before sending another, or contact your administrator.';
    } else {
        if (mb_strlen($old['full_name']) < 3 || mb_strlen($old['full_name']) > 100 || !preg_match("/^[\p{L}][\p{L} .'\-]+$/u", $old['full_name'])) $errors['full_name'] = 'Enter your full name (letters only, at least 3 characters).';
        if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($old['email']) > 120) $errors['email'] = 'Enter a valid email address.';
        if ($old['phone'] !== '' && !preg_match('/^[0-9 +()\-]{7,30}$/', $old['phone'])) $errors['phone'] = 'Enter a valid phone number or leave it blank.';
        if (mb_strlen($old['position']) > 100) $errors['position'] = 'Keep this under 100 characters.';
        if (!preg_match('/^[a-z0-9._]{4,30}$/', $old['username'])) $errors['username'] = '4 to 30 characters: lowercase letters, numbers, dot or underscore.';
        if (!in_array($old['requested_role'], ['Admin', 'Staff'], true)) $errors['requested_role'] = 'Choose a role.';
        if (mb_strlen($old['reason']) < 10) $errors['reason'] = 'Tell us briefly why you need access (at least 10 characters).';
        elseif (mb_strlen($old['reason']) > 500) $errors['reason'] = 'Keep this under 500 characters.';

        if (!$errors) {
            try {
                ensure_table();
                // Username already taken by an existing account?
                $st = db()->prepare('SELECT 1 FROM users WHERE username = ? LIMIT 1');
                $st->execute([$old['username']]);
                if ($st->fetch()) $errors['username'] = 'That username is already taken. Try another.';

                // Same email or username already waiting for review?
                if (!$errors) {
                    $st = db()->prepare("SELECT email, username FROM account_requests WHERE status = 'Pending' AND (email = ? OR username = ?) LIMIT 1");
                    $st->execute([$old['email'], $old['username']]);
                    if ($row = $st->fetch()) {
                        if ($row['email'] === $old['email']) $errors['form'] = 'A request for this email is already waiting for review. Your administrator will contact you.';
                        else $errors['username'] = 'Another pending request uses that username. Try another.';
                    }
                }
                if (!$errors) {
                    $st = db()->prepare('INSERT INTO account_requests (full_name, email, phone, position, username, requested_role, reason, ip_address) VALUES (?,?,?,?,?,?,?,?)');
                    $st->execute([$old['full_name'], $old['email'], $old['phone'] ?: null, $old['position'] ?: null, $old['username'], $old['requested_role'], $old['reason'], substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45)]);
                    $id = (int)db()->lastInsertId();
                    audit_log(null, 'Account requested', 'account_requests', $id, 'Username: ' . substr($old['username'], 0, 50) . ' Role: ' . $old['requested_role']);
                    $_SESSION['req_times'][] = time();
                    $_SESSION['request_ref'] = 'REQ-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT);
                    $_SESSION['csrf'] = bin2hex(random_bytes(32));
                    header('Location: request_account.php?done=1'); exit;
                }
            } catch (Throwable $e) {
                error_log('[CWIMS request_account] ' . $e->getMessage());
                $errors['form'] = 'The system is unavailable right now. Please try again shortly.';
            }
        }
    }
}
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function fe(array $errors, string $k): string { return isset($errors[$k]) ? '<small class="ferr" id="err-' . $k . '">' . e($errors[$k]) . '</small>' : ''; }
function inv(array $errors, string $k): string { return isset($errors[$k]) ? ' class="bad" aria-invalid="true" aria-describedby="err-' . $k . '"' : ''; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Request an account | ARCHION</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root{--lime:#C6E86B;--lime-d:#B3D84F;--forest:#0F2019;--ink:#111;--grey:#EDEDEC;--paper:#F6F6F4;--muted:#5d6560;--err:#8a2a22;--font:'Manrope',system-ui,sans-serif}
*{margin:0;padding:0;box-sizing:border-box}
html{overflow-y:scroll}
body{font-family:var(--font);color:var(--ink);background:#fff;line-height:1.6;min-height:100vh}
a{color:inherit;text-decoration:none}
button,input,select,textarea{font-family:inherit}
:focus-visible{outline:3px solid var(--lime-d);outline-offset:2px}
.logo{display:flex;align-items:center;gap:10px;font-weight:800;font-size:1.25rem;letter-spacing:-.02em}
.logo b{width:30px;height:30px;background:var(--forest);color:var(--lime);display:grid;place-items:center;font-size:1rem;clip-path:polygon(0 0,100% 0,100% 100%,0 100%,0 30%,35% 0)}
.logo.light{color:#fff}.logo.light b{background:var(--lime);color:var(--forest)}
.wrap{display:grid;grid-template-columns:1.1fr 1fr;min-height:100vh}

/* left showcase panel (same as login) */
.show{position:relative;background:var(--forest);color:#fff;padding:48px 56px;display:flex;flex-direction:column;justify-content:space-between;overflow:hidden;clip-path:polygon(0 0,100% 0,92% 100%,0 100%);margin-right:-4vw;z-index:2}
.show>img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;filter:grayscale(1);opacity:.2}
.show>*{position:relative}
.shape{position:absolute!important;background:rgba(198,232,107,.12);transform:skewX(-35deg);pointer-events:none}
.s1{right:12%;top:18%;width:240px;height:110px}.s2{left:-60px;bottom:20%;width:300px;height:120px;background:rgba(255,255,255,.05)}
.show h1{font-size:clamp(2.2rem,4vw,3.4rem);letter-spacing:-.03em;line-height:1.08;font-weight:700;max-width:14ch}
.show .lead{color:#b7c2bb;margin-top:18px;max-width:40ch;font-size:.95rem}
.points{list-style:none;margin-top:36px;display:grid;gap:14px;max-width:44ch}
.points li{display:flex;gap:12px;font-size:.9rem;color:#dfe6e1}
.points svg{width:18px;height:18px;color:var(--lime);flex:none;margin-top:3px}
.secure{list-style:none;display:flex;gap:10px;flex-wrap:wrap}
.secure li{display:flex;align-items:center;gap:10px;font-size:.78rem;color:#cfd8d2;border:1px solid rgba(255,255,255,.14);padding:10px 14px;clip-path:polygon(0 0,calc(100% - 12px) 0,100% 12px,100% 100%,0 100%)}
.secure svg{width:18px;height:18px;color:var(--lime);flex:none}

/* right form panel */
.panel{display:flex;flex-direction:column;justify-content:flex-start;padding:40px 56px 32px 10vw;background:#fff}
.top{display:flex;justify-content:space-between;align-items:center;font-size:.86rem;font-weight:600}
.top a:hover{color:var(--muted)}
.form-box{max-width:520px;width:100%;margin:48px 0 40px;flex:1}
.form-box h2{font-size:2.1rem;letter-spacing:-.03em;line-height:1.1;font-weight:700}
.form-box>p{color:var(--muted);margin:10px 0 26px;font-size:.92rem}
.msg{padding:12px 14px;font-size:.88rem;margin-bottom:18px;border-left:4px solid}
.msg.err{background:#f9e6e4;color:var(--err);border-color:var(--err)}
.msg.ok{background:#e6f1d2;color:#2c4a14;border-color:var(--lime-d)}
label{display:block;font-size:.82rem;font-weight:700;margin-bottom:6px}
label i{font-style:normal;font-weight:500;color:var(--muted)}
.row{display:grid;grid-template-columns:1fr 1fr;gap:0 16px}
.field{margin-bottom:18px;position:relative}
input,select,textarea{width:100%;border:1px solid #dcdcd8;background:var(--paper);padding:14px;font-size:.95rem;border-radius:8px;transition:border-color .2s,background .2s;color:var(--ink)}
textarea{resize:vertical;min-height:104px;line-height:1.5}
select{appearance:none;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%235d6560' stroke-width='2'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 12px center;background-size:18px;padding-right:40px}
input:focus,select:focus,textarea:focus{outline:none;border-color:var(--forest);background-color:#fff;box-shadow:0 0 0 3px rgba(198,232,107,.55)}
.bad{border-color:var(--err)!important;background-color:#fdf3f2!important}
.ferr{display:block;color:var(--err);font-size:.78rem;margin-top:5px;font-weight:600}
.hint{display:block;color:var(--muted);font-size:.76rem;margin-top:5px}
.count{position:absolute;right:10px;bottom:-20px;font-size:.72rem;color:var(--muted)}
.hp{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}
.btn{width:100%;display:flex;justify-content:center;align-items:center;gap:10px;background:var(--lime);color:var(--ink);border:0;font-weight:700;font-size:.95rem;padding:15px;border-radius:8px;cursor:pointer;transition:background .2s;margin-top:8px}
.btn:hover{background:var(--lime-d)}
.btn:disabled{opacity:.6;cursor:wait}
.btn svg{width:16px;height:16px}
.help{margin-top:22px;font-size:.86rem;color:var(--muted)}
.help a{color:var(--ink);font-weight:700;text-decoration:underline;text-underline-offset:3px}
.role-note{margin-top:24px;padding-top:20px;border-top:1px solid #eee;font-size:.8rem;color:var(--muted)}
.foot{font-size:.76rem;color:var(--muted)}

/* success */
.done{text-align:left}
.tick{width:56px;height:56px;background:var(--lime);display:grid;place-items:center;margin-bottom:22px;clip-path:polygon(0 0,calc(100% - 14px) 0,100% 14px,100% 100%,0 100%)}
.tick svg{width:28px;height:28px;color:var(--forest)}
.ref{display:inline-block;background:var(--forest);color:var(--lime);font-weight:800;letter-spacing:.06em;padding:8px 16px;margin:6px 0 22px;font-size:1rem}
.next{list-style:none;display:grid;gap:12px;margin:0 0 28px;counter-reset:n}
.next li{display:flex;gap:12px;font-size:.9rem;color:#333}
.next li::before{counter-increment:n;content:counter(n);flex:none;width:24px;height:24px;border-radius:50%;background:var(--paper);border:1px solid #dcdcd8;display:grid;place-items:center;font-size:.76rem;font-weight:800}
.btn.ghost{background:transparent;border:1px solid var(--ink)}.btn.ghost:hover{background:var(--ink);color:#fff}

@media (prefers-reduced-motion:no-preference){.form-box>*{animation:up .6s both}.form-box>*:nth-child(2){animation-delay:.08s}.form-box>*:nth-child(3){animation-delay:.16s}.form-box>*:nth-child(4){animation-delay:.24s}}
@keyframes up{from{opacity:0;transform:translateY(14px)}}

@media(max-width:900px){
.wrap{grid-template-columns:1fr}
.show{clip-path:polygon(0 0,100% 0,100% 94%,0 100%);margin:0;padding:32px 6% 64px;gap:28px}
.show h1{font-size:2rem}.points,.secure{display:none}
.panel{padding:8px 6% 28px}
.form-box{margin:28px 0}
.row{grid-template-columns:1fr}
}
</style>
</head>
<body>
<div class="wrap">
    <aside class="show">
        <img src="https://images.unsplash.com/photo-1429497419816-9ca5cfb4571a?auto=format&fit=crop&w=1400&q=80" alt="">
        <i class="shape s1"></i><i class="shape s2"></i>
        <a href="index.php" class="logo light"><b>A</b>ARCHION</a>
        <div>
            <h1>Get your seat on the site.</h1>
            <p class="lead">Accounts are created by an administrator. Tell us who you are and what you need, and we will take it from there.</p>
            <ul class="points">
                <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l4 4 10-10"/></svg>Send your details and the username you would like.</li>
                <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l4 4 10-10"/></svg>An administrator reviews the request and checks your role.</li>
                <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l4 4 10-10"/></svg>Your login details are shared with you directly once approved.</li>
            </ul>
        </div>
        <ul class="secure" aria-label="Security">
            <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2 4 5v6c0 5 3.4 9.3 8 11 4.6-1.7 8-6 8-11V5l-8-3zM9 12l2 2 4-4"/></svg><span>No password is collected here</span></li>
            <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10h16v11H4zM8 10V7a4 4 0 0 1 8 0v3"/></svg><span>Every request is logged</span></li>
            <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 7v5l3 2"/></svg><span>Reviewed by an administrator</span></li>
        </ul>
    </aside>

    <main class="panel">
        <div class="top">
            <a href="index.php">&larr; Back to home</a>
            <a href="login.php">Log in</a>
        </div>

        <div class="form-box">
        <?php if ($doneRef): ?>
            <div class="done">
                <div class="tick"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l4 4 10-10"/></svg></div>
                <h2>Request sent</h2>
                <p>Thank you. Your request is now waiting for review.</p>
                <div>
                    <small style="color:var(--muted);font-weight:600">Your reference number</small><br>
                    <span class="ref"><?php echo e($doneRef); ?></span>
                </div>
                <ul class="next">
                    <li>An administrator reviews your details and the role you asked for.</li>
                    <li>You are contacted at the email you gave once a decision is made.</li>
                    <li>If approved, you receive your username and a first password, then log in.</li>
                </ul>
                <a class="btn" href="index.php">Back to home</a>
                <p class="help">Need to follow up? Quote your reference when you <a href="mailto:<?php echo e($contactEmail); ?>?subject=<?php echo rawurlencode('ARCHION account request ' . $doneRef); ?>">email your administrator</a>.</p>
            </div>
        <?php else: ?>
            <h2>Request an account</h2>
            <p>Fill in the form and an administrator will review it. No password needed yet.</p>

            <div aria-live="polite">
                <?php if (!empty($errors['form'])): ?><div class="msg err" role="alert"><?php echo e($errors['form']); ?></div>
                <?php elseif ($errors): ?><div class="msg err" role="alert">Please fix the highlighted fields and send again.</div><?php endif; ?>
            </div>

            <form method="post" action="request_account.php" novalidate id="reqForm">
                <input type="hidden" name="csrf" value="<?php echo e($_SESSION['csrf']); ?>">
                <div class="hp" aria-hidden="true"><label>Leave this empty<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

                <div class="field">
                    <label for="full_name">Full name</label>
                    <input id="full_name" name="full_name" type="text" autocomplete="name" maxlength="100" required value="<?php echo e($old['full_name']); ?>"<?php echo inv($errors, 'full_name'); ?> <?php echo $errors ? '' : 'autofocus'; ?>>
                    <?php echo fe($errors, 'full_name'); ?>
                </div>

                <div class="row">
                    <div class="field">
                        <label for="email">Email</label>
                        <input id="email" name="email" type="email" autocomplete="email" maxlength="120" required value="<?php echo e($old['email']); ?>"<?php echo inv($errors, 'email'); ?>>
                        <?php echo fe($errors, 'email'); ?>
                    </div>
                    <div class="field">
                        <label for="phone">Phone <i>(optional)</i></label>
                        <input id="phone" name="phone" type="tel" autocomplete="tel" maxlength="30" value="<?php echo e($old['phone']); ?>"<?php echo inv($errors, 'phone'); ?>>
                        <?php echo fe($errors, 'phone'); ?>
                    </div>
                </div>

                <div class="row">
                    <div class="field">
                        <label for="username">Preferred username</label>
                        <input id="username" name="username" type="text" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="30" required value="<?php echo e($old['username']); ?>"<?php echo inv($errors, 'username'); ?>>
                        <?php echo fe($errors, 'username') ?: '<small class="hint">Lowercase letters, numbers, . or _</small>'; ?>
                    </div>
                    <div class="field">
                        <label for="requested_role">Role requested</label>
                        <select id="requested_role" name="requested_role"<?php echo inv($errors, 'requested_role'); ?>>
                            <option value="Staff" <?php echo $old['requested_role'] === 'Staff' ? 'selected' : ''; ?>>Staff (field work)</option>
                            <option value="Admin" <?php echo $old['requested_role'] === 'Admin' ? 'selected' : ''; ?>>Administrator</option>
                        </select>
                        <?php echo fe($errors, 'requested_role') ?: '<small class="hint">Final role is set by the reviewer</small>'; ?>
                    </div>
                </div>

                <div class="field">
                    <label for="position">Position or company <i>(optional)</i></label>
                    <input id="position" name="position" type="text" maxlength="100" value="<?php echo e($old['position']); ?>"<?php echo inv($errors, 'position'); ?>>
                    <?php echo fe($errors, 'position'); ?>
                </div>

                <div class="field">
                    <label for="reason">Why do you need access?</label>
                    <textarea id="reason" name="reason" maxlength="500" required<?php echo str_replace(' class="bad"', ' class="bad"', inv($errors, 'reason')); ?>><?php echo e($old['reason']); ?></textarea>
                    <?php echo fe($errors, 'reason') ?: '<small class="hint">Mention your project or site, and who can vouch for you.</small>'; ?>
                </div>

                <button class="btn" type="submit" id="submitBtn">Send request <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
            </form>

            <p class="help">Already have an account? <a href="login.php">Log in</a></p>
            <p class="role-note">Your details are used only to review this request. Approval is not automatic, and you will be contacted at the email you provide.</p>
        <?php endif; ?>
        </div>

        <div class="foot">&copy; <?php echo $year; ?> ARCHION CWIMS. All rights reserved.</div>
    </main>
</div>
<script>
const f=document.getElementById('reqForm');
if(f){
  const u=document.getElementById('username');
  u.addEventListener('input',()=>{u.value=u.value.toLowerCase().replace(/[^a-z0-9._]/g,'')});
  f.addEventListener('submit',()=>{const b=document.getElementById('submitBtn');b.disabled=true;b.firstChild.textContent='Sending... '});
}
</script>
</body>
</html>