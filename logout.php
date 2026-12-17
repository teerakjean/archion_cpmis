<?php
/*
 * ARCHION logout — simple centered confirmation card
 * Same design tokens, fonts, logo and backdrop as login.php.
 */

$configFile = __DIR__ . '/config/database.php';
if (is_file($configFile)) require_once $configFile;

$defaults = [
    'REDIRECT_ADMIN'  => 'admin/dashboard.php',
    'REDIRECT_PM'     => 'project_manager/dashboard.php',
    'REDIRECT_STAFF'  => 'staff/dashboard.php',
    'SESSION_TIMEOUT' => 1800,   // same default as login.php
];
foreach ($defaults as $k => $v) { if (!defined($k)) define($k, $v); }

$redirects = [
    'admin' => REDIRECT_ADMIN,
    'project_manager' => REDIRECT_PM,
    'staff' => REDIRECT_STAFF,
];

session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();

if (empty($_SESSION['user'])) {
    header('Location: login.php');
    exit;
}

// Idle too long: end the session, same rule as auth.php
if ((time() - (int)($_SESSION['last'] ?? 0)) >= SESSION_TIMEOUT) {
    $_SESSION = [];
    session_destroy();
    header('Location: login.php?expired=1');
    exit;
}

if (!function_exists('audit_log')) {
    function audit_log($userId, string $action, string $table = '', $recordId = null, string $details = ''): void {
        error_log('[CWIMS audit] user=' . ($userId ?? 'none') . " action=$action table=$table record=" . ($recordId ?? '-') . ($details ? " $details" : ''));
    }
}

if (!function_exists('user_initials')) {
    // "Juan Dela Cruz" -> "JC", "Maria" -> "M"
    function user_initials(string $name): string {
        $parts = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY);
        if (!$parts) return '?';
        $sub = function_exists('mb_substr') ? 'mb_substr' : 'substr';
        $up  = function_exists('mb_strtoupper') ? 'mb_strtoupper' : 'strtoupper';
        $out = $sub($parts[0], 0, 1);
        if (count($parts) > 1) $out .= $sub(end($parts), 0, 1);
        return $up($out);
    }
}

$userName = $_SESSION['user']['name'] ?? 'there';
$role     = $_SESSION['user']['role'] ?? '';
$userId   = (int)($_SESSION['user']['id'] ?? 0);
$backUrl  = $redirects[$role] ?? 'index.php';
$year     = date('Y');
$initials = user_initials($userName);

if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_logout'])) {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $error = 'Your session expired. Please try again.';
    } else {
        audit_log($userId ?: null, 'Logout', 'users', $userId ?: null);
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
        header('Location: login.php?logout=1');
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Log out | ARCHION</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root{--lime:#C6E86B;--lime-d:#B3D84F;--forest:#0F2019;--ink:#111;--grey:#EDEDEC;--paper:#F6F6F4;--muted:#5d6560;--err:#8a2a22;--ok-bg:#e6f1d2;--ok-ink:#2c4a14;--font:'Manrope',system-ui,sans-serif}
*{margin:0;padding:0;box-sizing:border-box}
html,body{min-height:100%}
body{font-family:var(--font);color:var(--ink);background:var(--forest);line-height:1.6;overflow-x:hidden}
a{color:inherit;text-decoration:none}
button{font-family:inherit}
:focus-visible{outline:3px solid var(--lime-d);outline-offset:2px}

.logo{display:inline-flex;align-items:center;gap:10px;font-weight:800;font-size:1.25rem;letter-spacing:-.02em;color:#fff}
.logo b{width:30px;height:30px;background:var(--lime);color:var(--forest);display:grid;place-items:center;font-size:1rem;clip-path:polygon(0 0,100% 0,100% 100%,0 100%,0 30%,35% 0)}

/* photo backdrop (same image as login) */
.backdrop{position:fixed;inset:0;z-index:0;overflow:hidden}
.backdrop img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;filter:grayscale(1) brightness(.85)}
.backdrop::after{content:"";position:absolute;inset:0;background:linear-gradient(135deg,rgba(15,32,25,.88) 0%,rgba(15,32,25,.74) 55%,rgba(15,32,25,.92) 100%)}

/* top chrome */
.top-bar{position:relative;z-index:2;display:flex;justify-content:space-between;align-items:center;padding:26px clamp(18px,4vw,44px);font-size:.86rem;font-weight:600}
.top-bar a:not(.logo){color:#dfe6e1;display:inline-flex;align-items:center;gap:8px}
.top-bar a:not(.logo):hover{color:var(--lime)}
.top-bar svg{width:14px;height:14px}

/* centered stage */
.stage{position:relative;z-index:1;display:flex;align-items:center;justify-content:center;
    min-height:calc(100vh - 124px);min-height:calc(100dvh - 124px);
    padding:12px clamp(18px,4vw,44px) 28px}

/* the card: wide landscape, art panel + content */
.modal{width:100%;max-width:760px;min-height:440px;background:#fff;border-radius:20px;overflow:hidden;
    display:grid;grid-template-columns:4fr 6fr;
    box-shadow:0 40px 100px rgba(0,0,0,.45),0 6px 20px rgba(0,0,0,.2)}

.modal-art{position:relative;background:var(--forest);display:grid;place-items:center;overflow:hidden;clip-path:polygon(0 0,100% 0,88% 100%,0 100%)}
.modal-art .shape{position:absolute;background:rgba(198,232,107,.12);transform:skewX(-35deg);pointer-events:none}
.modal-art .s1{right:14%;top:14%;width:150px;height:70px}
.modal-art .s2{left:-50px;bottom:16%;width:190px;height:80px;background:rgba(255,255,255,.06)}
.modal-icon{position:relative;width:88px;height:88px;border-radius:50%;background:var(--lime);color:var(--forest);display:grid;place-items:center}
.modal-icon svg{width:38px;height:38px}

.modal-content{display:flex;flex-direction:column;justify-content:center;padding:44px 44px 44px 24px}
.modal-content h2{font-size:1.9rem;letter-spacing:-.03em;line-height:1.12;font-weight:700}
.modal-content>p{color:var(--muted);font-size:.95rem;margin-top:10px}

.msg{padding:12px 14px;font-size:.86rem;margin-top:16px;border-left:4px solid}
.msg.err{background:#f9e6e4;color:var(--err);border-color:var(--err)}

.account{display:flex;align-items:center;gap:12px;margin:24px 0 28px;padding:12px 14px;background:var(--paper);border:1px solid #e6e6e2;border-radius:12px}
.avatar{width:40px;height:40px;border-radius:50%;background:var(--forest);color:var(--lime);display:grid;place-items:center;font-weight:800;font-size:.85rem;flex:none}
.account strong{flex:1;min-width:0;font-size:.95rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.chip{padding:3px 11px;border-radius:999px;background:var(--ok-bg);color:var(--ok-ink);font-size:.72rem;font-weight:800;flex:none}

.actions{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.btn{width:100%;display:flex;justify-content:center;align-items:center;gap:10px;background:var(--lime);color:var(--ink);border:0;font-weight:700;font-size:.95rem;padding:15px;border-radius:8px;cursor:pointer;transition:background .2s,transform .05s}
.btn:hover{background:var(--lime-d)}
.btn:active{transform:translateY(1px)}
.btn:disabled{opacity:.7;cursor:progress}
.btn svg{width:16px;height:16px}
.btn.ghost{background:#fff;border:1px solid #dcdcd8}
.btn.ghost:hover{background:var(--paper)}

.foot{position:relative;z-index:2;text-align:center;font-size:.76rem;color:rgba(255,255,255,.55);padding:0 16px 24px}

@media (prefers-reduced-motion:no-preference){
  .modal{animation:card-in .5s cubic-bezier(.2,.7,.2,1) both}
  .modal-content>*{animation:up .55s both}
  .modal-content>*:nth-child(2){animation-delay:.06s}
  .modal-content>*:nth-child(3){animation-delay:.12s}
  .modal-content>*:nth-child(4){animation-delay:.18s}
}
@keyframes card-in{from{opacity:0;transform:translateY(20px) scale(.97)}}
@keyframes up{from{opacity:0;transform:translateY(10px)}}

@media(max-width:700px){
  .modal{grid-template-columns:1fr;max-width:460px;min-height:0}
  .modal-art{height:120px;clip-path:polygon(0 0,100% 0,100% 85%,0 100%)}
  .modal-icon{width:64px;height:64px}
  .modal-icon svg{width:28px;height:28px}
  .modal-content{padding:24px 26px 30px}
  .modal-content h2{font-size:1.5rem}
}
@media(max-width:420px){.actions{grid-template-columns:1fr}}
</style>
</head>
<body>

<div class="backdrop" aria-hidden="true">
    <img src="https://images.unsplash.com/photo-1486406146926-c627a92ad1ab?auto=format&fit=crop&w=1600&q=80" alt="">
</div>

<div class="top-bar">
    <a href="index.php" class="logo"><b>A</b>ARCHION</a>
    <a href="<?= htmlspecialchars($backUrl) ?>">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 18l-6-6 6-6"/></svg>
        Back to dashboard
    </a>
</div>

<main class="stage">
    <section class="modal" role="dialog" aria-modal="true" aria-labelledby="logoutTitle" aria-describedby="logoutDesc">

        <div class="modal-art" aria-hidden="true">
            <i class="shape s1"></i><i class="shape s2"></i>
            <div class="modal-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
                    <path d="M16 17l5-5-5-5"/>
                    <path d="M21 12H9"/>
                </svg>
            </div>
        </div>

        <div class="modal-content">
            <h2 id="logoutTitle">Log out of your workspace?</h2>
            <p id="logoutDesc">You'll need to sign in again to get back to your projects.</p>

            <?php if ($error): ?>
                <div class="msg err" role="alert"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <div class="account">
                <div class="avatar" aria-hidden="true"><?= htmlspecialchars($initials) ?></div>
                <strong><?= htmlspecialchars($userName) ?></strong>
                <?php if ($role): ?><span class="chip"><?= htmlspecialchars($role) ?></span><?php endif; ?>
            </div>

            <div class="actions">
                <form method="post" action="logout.php" id="logoutForm">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                    <input type="hidden" name="confirm_logout" value="1">
                    <button class="btn" type="submit" id="logoutBtn">
                        <span>Yes, log out</span>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                    </button>
                </form>
                <a class="btn ghost" id="staySignedIn" href="<?= htmlspecialchars($backUrl) ?>">Stay signed in</a>
            </div>
        </div>
    </section>
</main>

<div class="foot">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>

<script>
const stay = document.getElementById('staySignedIn');
// Focus the safer action so Enter doesn't accidentally confirm the logout.
stay.focus();
// Escape cancels, like any modal.
document.addEventListener('keydown', e => { if (e.key === 'Escape') window.location.href = stay.href; });
// Prevent double submits.
document.getElementById('logoutForm').addEventListener('submit', () => {
    const b = document.getElementById('logoutBtn');
    b.disabled = true;
    b.querySelector('span').textContent = 'Logging out…';
});
</script>
</body>
</html>