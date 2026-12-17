<?php
/*
 * ARCHION talk to your administrator
 * Anyone who cannot sign in (forgot password, locked out, account problem) can send a message
 * to the administrators. No password is collected and no login is needed.
 * Uses config/database.php exactly like login.php and request_account.php.
 * Requires the admin_messages table (see admin_messages.sql; created automatically if missing).
 */

$configFile = __DIR__ . '/config/database.php';
if (is_file($configFile)) require_once $configFile;

$defaults = [
    'DB_HOST' => 'localhost', 'DB_NAME' => 'archion_cwims', 'DB_USER' => 'root', 'DB_PASS' => '',
    'REDIRECT_ADMIN' => 'admin/dashboard.php', 'REDIRECT_PM' => 'project_manager/dashboard.php',
    'REDIRECT_STAFF' => 'staff/dashboard.php',
    'SESSION_TIMEOUT' => 1800,
    'MESSAGE_LIMIT_PER_HOUR' => 3,   // messages allowed per browser session per hour
];
foreach ($defaults as $k => $v) { if (!defined($k)) define($k, $v); }
$messageLimitPerHour = defined('MESSAGE_LIMIT_PER_HOUR')
    ? (int) constant('MESSAGE_LIMIT_PER_HOUR')
    : (int) $defaults['MESSAGE_LIMIT_PER_HOUR'];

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

$contactEmail = "admin@example.com";   // same address as index.php, login.php and request_account.php
$redirects = [
    'admin' => REDIRECT_ADMIN,
    'project_manager' => REDIRECT_PM,
    'staff' => REDIRECT_STAFF,
];
$year = date("Y");

// Topics the sender can pick. The key is stored; the label is shown.
$topics = [
    'Forgot password'   => 'I forgot my password',
    'Account locked'    => 'My account is locked',
    'Request status'    => 'Status of my account request',
    'Wrong details'     => 'My name, email or role is wrong',
    'Other'             => 'Something else',
];
// Short links such as contact_admin.php?topic=password
$topicShortcuts = ['password' => 'Forgot password', 'locked' => 'Account locked', 'request' => 'Request status'];

session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();

// Signed-in users already have their workspace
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
    db()->exec("CREATE TABLE IF NOT EXISTS admin_messages (
        message_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        full_name VARCHAR(100) NOT NULL, email VARCHAR(120) NOT NULL, username VARCHAR(50) NULL,
        topic VARCHAR(40) NOT NULL DEFAULT 'Other', message TEXT NOT NULL,
        status ENUM('New','Read','Resolved') NOT NULL DEFAULT 'New', remarks VARCHAR(255) NULL,
        handled_by INT UNSIGNED NULL, handled_at DATETIME NULL, ip_address VARCHAR(45) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_status (status), INDEX idx_email (email), INDEX idx_topic (topic)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// Success screen after redirect (post/redirect/get stops duplicate submissions on refresh)
$doneRef = '';
if (isset($_GET['done']) && !empty($_SESSION['message_ref'])) {
    $doneRef = $_SESSION['message_ref'];
}

$errors = [];
$old = ['full_name' => '', 'email' => '', 'username' => '', 'topic' => 'Forgot password', 'message' => ''];
if (isset($_GET['topic'], $topicShortcuts[$_GET['topic']])) $old['topic'] = $topicShortcuts[$_GET['topic']];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$doneRef) {
    foreach ($old as $k => $_) $old[$k] = trim((string)($_POST[$k] ?? $old[$k]));
    $old['email'] = strtolower($old['email']);
    $old['username'] = strtolower($old['username']);

    // Rate limit: keep only submissions from the last hour
    $_SESSION['msg_times'] = array_values(array_filter($_SESSION['msg_times'] ?? [], fn($t) => $t > time() - 3600));

    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $errors['form'] = 'Your form expired. Please try again.';
    } elseif (!empty($_POST['website'])) {
        // Honeypot filled in: pretend success, store nothing
        $_SESSION['message_ref'] = 'MSG-00000'; header('Location: contact_admin.php?done=1'); exit;
    } elseif (count($_SESSION['msg_times']) >= $messageLimitPerHour) {
        $errors['form'] = 'You have sent several messages already. Please wait before sending another, or email your administrator directly.';
    } else {
        if (mb_strlen($old['full_name']) < 3 || mb_strlen($old['full_name']) > 100 || !preg_match("/^[\p{L}][\p{L} .'\-]+$/u", $old['full_name'])) $errors['full_name'] = 'Enter your full name (letters only, at least 3 characters).';
        if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($old['email']) > 120) $errors['email'] = 'Enter a valid email address so we can reply.';
        if ($old['username'] !== '' && !preg_match('/^[a-z0-9._]{4,30}$/', $old['username'])) $errors['username'] = '4 to 30 characters: lowercase letters, numbers, dot or underscore. Leave blank if you do not know it.';
        if (!isset($topics[$old['topic']])) $errors['topic'] = 'Choose a topic.';
        if (mb_strlen($old['message']) < 10) $errors['message'] = 'Tell us briefly what you need (at least 10 characters).';
        elseif (mb_strlen($old['message']) > 600) $errors['message'] = 'Keep this under 600 characters.';

        if (!$errors) {
            try {
                ensure_table();
                // Same sender already has an open message on this topic? Avoid duplicates in the inbox.
                $st = db()->prepare("SELECT 1 FROM admin_messages WHERE status = 'New' AND email = ? AND topic = ? LIMIT 1");
                $st->execute([$old['email'], $old['topic']]);
                if ($st->fetch()) {
                    $errors['form'] = 'You already have a message about this waiting for your administrator. They will contact you at the email you gave.';
                } else {
                    // The username is stored as typed and never checked here, so this form cannot be used to find out which accounts exist.
                    $st = db()->prepare('INSERT INTO admin_messages (full_name, email, username, topic, message, ip_address) VALUES (?,?,?,?,?,?)');
                    $st->execute([$old['full_name'], $old['email'], $old['username'] ?: null, $old['topic'], $old['message'], substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45)]);
                    $id = (int)db()->lastInsertId();
                    audit_log(null, 'Admin message sent', 'admin_messages', $id, 'Topic: ' . $old['topic'] . ($old['username'] !== '' ? ' Username: ' . substr($old['username'], 0, 50) : ''));
                    $_SESSION['msg_times'][] = time();
                    $_SESSION['message_ref'] = 'MSG-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT);
                    $_SESSION['csrf'] = bin2hex(random_bytes(32));
                    header('Location: contact_admin.php?done=1'); exit;
                }
            } catch (Throwable $e) {
                error_log('[CWIMS contact_admin] ' . $e->getMessage());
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
<title>Talk to your administrator | ARCHION</title>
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
.field.has-count{margin-bottom:30px}
input,select,textarea{width:100%;border:1px solid #dcdcd8;background:var(--paper);padding:14px;font-size:.95rem;border-radius:8px;transition:border-color .2s,background .2s;color:var(--ink)}
textarea{resize:vertical;min-height:120px;line-height:1.5}
select{appearance:none;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%235d6560' stroke-width='2'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 12px center;background-size:18px;padding-right:40px}
input:focus,select:focus,textarea:focus{outline:none;border-color:var(--forest);background-color:#fff;box-shadow:0 0 0 3px rgba(198,232,107,.55)}
.bad{border-color:var(--err)!important;background-color:#fdf3f2!important}
.ferr{display:block;color:var(--err);font-size:.78rem;margin-top:5px;font-weight:600}
.hint{display:block;color:var(--muted);font-size:.76rem;margin-top:5px}
.count{position:absolute;right:10px;bottom:-22px;font-size:.72rem;color:var(--muted)}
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
        <img src="https://images.unsplash.com/photo-1504307651254-35680f356dfd?auto=format&fit=crop&w=1400&q=80" alt="">
        <i class="shape s1"></i><i class="shape s2"></i>
        <a href="index.php" class="logo light"><b>A</b>ARCHION</a>
        <div>
            <h1>Locked out? We have your back.</h1>
            <p class="lead">Send a short message and an administrator will help you get back into your workspace.</p>
            <ul class="points">
                <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l4 4 10-10"/></svg>Pick what you need help with and tell us a little more.</li>
                <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l4 4 10-10"/></svg>An administrator reads your message and checks who you are.</li>
                <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l4 4 10-10"/></svg>You get a reply at the email you give. Passwords are never sent by message.</li>
            </ul>
        </div>
        <ul class="secure" aria-label="Security">
            <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2 4 5v6c0 5 3.4 9.3 8 11 4.6-1.7 8-6 8-11V5l-8-3zM9 12l2 2 4-4"/></svg><span>No password is collected here</span></li>
            <li><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10h16v11H4zM8 10V7a4 4 0 0 1 8 0v3"/></svg><span>Every message is logged</span></li>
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
                <h2>Message sent</h2>
                <p>Thank you. Your administrator has been notified.</p>
                <div>
                    <small style="color:var(--muted);font-weight:600">Your reference number</small><br>
                    <span class="ref"><?php echo e($doneRef); ?></span>
                </div>
                <ul class="next">
                    <li>An administrator reads your message and confirms it is really you.</li>
                    <li>You are contacted at the email you gave. Please keep an eye on your inbox and spam folder.</li>
                    <li>Once sorted out, you can <a href="login.php" style="font-weight:700;text-decoration:underline;text-underline-offset:3px">log in</a> again.</li>
                </ul>
                <a class="btn" href="login.php">Back to log in</a>
                <p class="help">Need to follow up? Quote your reference when you <a href="mailto:<?php echo e($contactEmail); ?>?subject=<?php echo rawurlencode('ARCHION message ' . $doneRef); ?>">email your administrator</a>.</p>
            </div>
        <?php else: ?>
            <h2>Talk to your administrator</h2>
            <p>Forgot your password or locked out? Send a message and an administrator will get back to you.</p>

            <div aria-live="polite">
                <?php if (!empty($errors['form'])): ?><div class="msg err" role="alert"><?php echo e($errors['form']); ?></div>
                <?php elseif ($errors): ?><div class="msg err" role="alert">Please fix the highlighted fields and send again.</div><?php endif; ?>
            </div>

            <form method="post" action="contact_admin.php" novalidate id="msgForm">
                <input type="hidden" name="csrf" value="<?php echo e($_SESSION['csrf']); ?>">
                <div class="hp" aria-hidden="true"><label>Leave this empty<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

                <div class="field">
                    <label for="topic">What do you need help with?</label>
                    <select id="topic" name="topic"<?php echo inv($errors, 'topic'); ?>>
                        <?php foreach ($topics as $key => $label): ?>
                        <option value="<?php echo e($key); ?>" <?php echo $old['topic'] === $key ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php echo fe($errors, 'topic'); ?>
                </div>

                <div class="field">
                    <label for="full_name">Full name</label>
                    <input id="full_name" name="full_name" type="text" autocomplete="name" maxlength="100" required value="<?php echo e($old['full_name']); ?>"<?php echo inv($errors, 'full_name'); ?> <?php echo $errors ? '' : 'autofocus'; ?>>
                    <?php echo fe($errors, 'full_name'); ?>
                </div>

                <div class="row">
                    <div class="field">
                        <label for="email">Email</label>
                        <input id="email" name="email" type="email" autocomplete="email" maxlength="120" required value="<?php echo e($old['email']); ?>"<?php echo inv($errors, 'email'); ?>>
                        <?php echo fe($errors, 'email') ?: '<small class="hint">We reply to this address</small>'; ?>
                    </div>
                    <div class="field">
                        <label for="username">Username <i>(optional)</i></label>
                        <input id="username" name="username" type="text" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="30" value="<?php echo e($old['username']); ?>"<?php echo inv($errors, 'username'); ?>>
                        <?php echo fe($errors, 'username') ?: '<small class="hint">Leave blank if you forgot it</small>'; ?>
                    </div>
                </div>

                <div class="field has-count">
                    <label for="message">Your message</label>
                    <textarea id="message" name="message" maxlength="600" required<?php echo inv($errors, 'message'); ?>><?php echo e($old['message']); ?></textarea>
                    <span class="count" id="count" aria-hidden="true">0 / 600</span>
                    <?php echo fe($errors, 'message') ?: '<small class="hint">Mention your project or site so we can confirm who you are. Never include your password.</small>'; ?>
                </div>

                <button class="btn" type="submit" id="submitBtn">Send message <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
            </form>

            <p class="help">Remembered it? <a href="login.php">Log in</a> &nbsp;&middot;&nbsp; No account yet? <a href="request_account.php">Request an account</a></p>
            <p class="role-note">Your details are used only to answer this message. An administrator will verify your identity before changing anything on your account. Prefer email? Write to <a href="mailto:<?php echo e($contactEmail); ?>?subject=ARCHION%20access%20help" style="font-weight:700;text-decoration:underline;text-underline-offset:3px"><?php echo e($contactEmail); ?></a>.</p>
        <?php endif; ?>
        </div>

        <div class="foot">&copy; <?php echo $year; ?> ARCHION CWIMS. All rights reserved.</div>
    </main>
</div>
<script>
const f=document.getElementById('msgForm');
if(f){
  const u=document.getElementById('username'),m=document.getElementById('message'),c=document.getElementById('count');
  u.addEventListener('input',()=>{u.value=u.value.toLowerCase().replace(/[^a-z0-9._]/g,'')});
  const upd=()=>{c.textContent=m.value.length+' / 600'};
  m.addEventListener('input',upd);upd();
  f.addEventListener('submit',()=>{const b=document.getElementById('submitBtn');b.disabled=true;b.firstChild.textContent='Sending... '});
}
</script>
</body>
</html>