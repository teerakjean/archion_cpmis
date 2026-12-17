<?php
/*
 * ARCHION admin: System settings (FR-03, permission: settings.manage)
 * Aligned with _sidebar.php, accounts.php, dashboard.php, projects.php,
 * workers.php, and the archion_cwims database schema.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('Admin');
require_once __DIR__ . '/_sidebar.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

/* ---- database connection (same fallback pattern as dashboard.php / accounts.php) ---- */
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
    error_log('[ARCHION settings] time_zone: ' . $e->getMessage());
}

/* ---- small helpers ---- */
if (!function_exists('h')) {
    function h($v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('peso')) {
    function peso($n): string
    {
        $n = (float)$n;
        return $n >= 1000000
            ? '₱' . number_format($n / 1000000, 2) . 'M'
            : '₱' . number_format($n, 2);
    }
}
if (!function_exists('nice')) {
    function nice($s): string
    {
        return ucfirst(str_replace('_', ' ', (string)$s));
    }
}
if (!function_exists('num')) {
    function num(array $r, string $k): float
    {
        return (float)($r[$k] ?? 0);
    }
}
if (!function_exists('ago')) {
    function ago($ts): string
    {
        if (!$ts) {
            return '—';
        }
        $time = strtotime((string)$ts);
        if ($time === false) {
            return '—';
        }
        $d = time() - $time;
        if ($d < 60) {
            return 'just now';
        }
        if ($d < 3600) {
            return floor($d / 60) . ' min ago';
        }
        if ($d < 86400) {
            return floor($d / 3600) . ' h ago';
        }
        return floor($d / 86400) . ' d ago';
    }
}

function st_has_table(string $t): bool
{
    static $c = [];
    if (!isset($c[$t])) {
        try {
            $st = db()->prepare(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
            );
            $st->execute([$t]);
            $c[$t] = (int)$st->fetchColumn() > 0;
        } catch (Throwable $e) {
            $c[$t] = false;
        }
    }
    return $c[$t];
}

function st_audit(string $action, string $remarks): void
{
    global $user;
    if (!st_has_table('audit_log')) {
        return;
    }
    try {
        db()->prepare(
            'INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks, ip_address)
             VALUES (?, ?, ?, NULL, ?, ?)'
        )->execute([
            isset($user['id']) ? (int)$user['id'] : null,
            mb_substr($action, 0, 100),
            'system_settings',
            $remarks,
            mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
        ]);
    } catch (Throwable $e) {
        error_log('[ARCHION settings] audit: ' . $e->getMessage());
    }
}

function st_flash(string $type, string $msg): void
{
    $_SESSION['st_flash'] = [$type, $msg];
}

function st_go(): void
{
    $self = basename($_SERVER['SCRIPT_NAME'] ?? 'settings.php');
    header('Location: ' . $self);
    exit;
}

if (empty($_SESSION['st_csrf'])) {
    $_SESSION['st_csrf'] = bin2hex(random_bytes(24));
}
$csrf = $_SESSION['st_csrf'];

/* ------------------------------------------------------------------
 * POST ACTIONS (Update existing settings / Add new setting)
 * ------------------------------------------------------------------ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        st_flash('err', 'Your form session expired. Refresh the page and try again.');
        st_go();
    }

    $action  = (string)($_POST['action'] ?? '');
    $adminId = isset($user['id']) && (int)$user['id'] > 0 ? (int)$user['id'] : null;

    try {
        $pdo = db();

        if ($action === 'save_settings') {
            $items = $_POST['settings'] ?? [];
            if (!is_array($items) || !$items) {
                throw new RuntimeException('No settings values were submitted.');
            }

            $pdo->beginTransaction();
            $stOld = $pdo->prepare('SELECT setting_key, setting_value, description FROM system_settings WHERE setting_key = ? FOR UPDATE');
            $stUpd = $pdo->prepare(
                'UPDATE system_settings
                 SET setting_value = ?, description = ?, updated_by = ?
                 WHERE setting_key = ?'
            );

            $updatedKeys = [];
            foreach ($items as $rawKey => $row) {
                $key = trim((string)$rawKey);
                if (!preg_match('/^[a-z0-9_]{2,100}$/', $key)) {
                    throw new RuntimeException('Invalid setting key "' . $key . '".');
                }
                if (!is_array($row)) {
                    continue;
                }

                $valRaw = trim((string)($row['setting_value'] ?? ''));
                $desc   = mb_substr(trim((string)($row['description'] ?? '')), 0, 255);

                if ($valRaw === '') {
                    throw new RuntimeException('Value for "' . nice($key) . '" cannot be empty.');
                }

                if ($key === 'high_cost_expense_threshold') {
                    $cleanNum = str_replace([',', '₱', ' '], '', $valRaw);
                    if (!is_numeric($cleanNum) || (float)$cleanNum < 0) {
                        throw new RuntimeException('High-cost expense threshold must be a non-negative number.');
                    }
                    $valRaw = number_format((float)$cleanNum, 2, '.', '');
                } else {
                    $valRaw = mb_substr($valRaw, 0, 255);
                }

                $stOld->execute([$key]);
                $oldRow = $stOld->fetch();
                if (!$oldRow) {
                    throw new RuntimeException('Setting "' . $key . '" does not exist.');
                }

                $finalDesc = $desc !== '' ? $desc : (string)($oldRow['description'] ?? '');
                $stUpd->execute([
                    $valRaw,
                    $finalDesc !== '' ? $finalDesc : null,
                    $adminId,
                    $key,
                ]);

                if ((string)$oldRow['setting_value'] !== $valRaw || (string)($oldRow['description'] ?? '') !== $finalDesc) {
                    $updatedKeys[] = $key . '=' . $valRaw;
                }
            }

            $pdo->commit();

            if ($updatedKeys) {
                st_audit('Update system settings', implode(', ', $updatedKeys));
                st_flash('ok', 'System settings saved (' . count($updatedKeys) . ' updated).');
            } else {
                st_flash('ok', 'System settings are up to date (no changes detected).');
            }
            st_go();
        } elseif ($action === 'add_setting') {
            $key    = strtolower(trim((string)($_POST['setting_key'] ?? '')));
            $valRaw = trim((string)($_POST['setting_value'] ?? ''));
            $desc   = mb_substr(trim((string)($_POST['description'] ?? '')), 0, 255);

            if (!preg_match('/^[a-z0-9_]{2,100}$/', $key)) {
                throw new RuntimeException('Setting key must be 2–100 lowercase letters, numbers, or underscores.');
            }
            if ($valRaw === '') {
                throw new RuntimeException('Setting value is required.');
            }

            if ($key === 'high_cost_expense_threshold') {
                $cleanNum = str_replace([',', '₱', ' '], '', $valRaw);
                if (!is_numeric($cleanNum) || (float)$cleanNum < 0) {
                    throw new RuntimeException('High-cost expense threshold must be a non-negative number.');
                }
                $valRaw = number_format((float)$cleanNum, 2, '.', '');
            } else {
                $valRaw = mb_substr($valRaw, 0, 255);
            }

            $chk = $pdo->prepare('SELECT COUNT(*) FROM system_settings WHERE setting_key = ?');
            $chk->execute([$key]);
            if ((int)$chk->fetchColumn() > 0) {
                throw new RuntimeException('Setting "' . $key . '" already exists.');
            }

            $ins = $pdo->prepare(
                'INSERT INTO system_settings (setting_key, setting_value, description, updated_by)
                 VALUES (?, ?, ?, ?)'
            );
            $ins->execute([
                $key,
                $valRaw,
                $desc !== '' ? $desc : null,
                $adminId,
            ]);

            st_audit('Create system setting', $key . '=' . $valRaw);
            st_flash('ok', 'Added setting "' . $key . '".');
            st_go();
        }
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        error_log('[ARCHION settings] action ' . $action . ': ' . $e->getMessage());
        st_flash('err', $e->getMessage());
        st_go();
    }
}

$flash = $_SESSION['st_flash'] ?? null;
unset($_SESSION['st_flash']);

/* ------------------------------------------------------------------
 * QUERIES & LIVE IMPACT
 * ------------------------------------------------------------------ */
$Q = [
    'settings' => ['tables' => ['system_settings', 'users'], 'sql' => trim(<<<'SQL'
SELECT s.setting_key,
       s.setting_value,
       s.description,
       s.updated_by,
       s.updated_at,
       u.full_name AS updated_by_name,
       u.username AS updated_by_username
FROM system_settings s
LEFT JOIN users u ON u.id = s.updated_by
ORDER BY s.setting_key ASC
SQL)],

    'threshold_impact' => ['tables' => ['system_settings', 'expenses', 'v_high_cost_expenses'], 'sql' => trim(<<<'SQL'
SELECT COALESCE((SELECT CAST(setting_value AS DECIMAL(15,2))
                 FROM system_settings
                 WHERE setting_key = 'high_cost_expense_threshold'
                 LIMIT 1), 100000.00) AS threshold_amount,
       (SELECT COUNT(*) FROM expenses) AS total_expenses,
       (SELECT COUNT(*) FROM v_high_cost_expenses) AS qualifying_high_cost,
       (SELECT COUNT(*) FROM v_high_cost_expenses WHERE awaiting_admin_oversight = 1) AS awaiting_oversight,
       (SELECT COALESCE(SUM(amount), 0) FROM v_high_cost_expenses WHERE awaiting_admin_oversight = 1) AS awaiting_amount
SQL)],
];

$dbErrors = [];
function run(string $sql): array
{
    global $dbErrors;
    try {
        return db()->query($sql)->fetchAll();
    } catch (Throwable $e) {
        error_log('[ARCHION settings] ' . $e->getMessage());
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
function st_ico(string $n): string
{
    static $p = [
        'check'   => '<polyline points="20 6 9 17 4 12"/>',
        'plus'    => '<path d="M12 5v14M5 12h14"/>',
        'warning' => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01"/>',
        'refresh' => '<path d="M21 12a9 9 0 1 1-3-6.7L21 8M21 3v5h-5"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
}

$cnt          = admin_sidebar_counts();
$settingsRows = q('settings');
$impact       = q1('threshold_impact');

$thresholdVal  = num($impact, 'threshold_amount');
$qualifyingN   = (int)num($impact, 'qualifying_high_cost');
$awaitingN     = (int)num($impact, 'awaiting_oversight');
$awaitingAmt   = num($impact, 'awaiting_amount');
$totalExpN     = (int)num($impact, 'total_expenses');
$year          = date('Y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>System Settings | ARCHION</title>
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
}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:var(--font);color:var(--ink);background:var(--paper);line-height:1.55;overflow-x:hidden}
a{color:inherit;text-decoration:none}
button,input,select,textarea{font-family:inherit}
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
.btn{display:inline-flex;align-items:center;gap:8px;background:var(--lime);color:var(--ink);font-weight:700;font-size:.85rem;padding:10px 16px;border-radius:8px;border:1px solid transparent;transition:all .2s}
.btn:hover{background:var(--lime-d);box-shadow:0 4px 12px rgba(198,232,107,.3)}
.btn svg{width:16px;height:16px}
.btn.secondary{background:#fff;color:var(--ink);border-color:#dcdcd8}
.btn.secondary:hover{background:var(--paper)}

.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}
.page-head{display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:16px}
.page-head h1{font-size:clamp(1.7rem,3.2vw,2.4rem);font-weight:800}
.page-head p{color:var(--muted);font-size:.92rem;margin-top:6px}

.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,210px),1fr));gap:16px}
.kpi{position:relative;display:flex;flex-direction:column;gap:6px;padding:22px;background:#fff;border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow-sm);transition:transform .2s,box-shadow .2s}
.kpi:hover{transform:translateY(-2px);box-shadow:var(--shadow-md)}
.kpi.forest{background:var(--forest);color:#fff;border-color:var(--forest)}
.kpi.lime{background:var(--lime);color:var(--forest);border-color:var(--lime-d)}
.kpi .lbl{font-size:.8rem;font-weight:700;text-transform:uppercase;letter-spacing:.03em;opacity:.85}
.kpi .val{font-size:clamp(1.85rem,3vw,2.4rem);font-weight:800;letter-spacing:-.03em;line-height:1.1}
.kpi .foot{font-size:.78rem;opacity:.78;font-weight:500}

.card{position:relative;background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-sm)}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:18px;flex-wrap:wrap}
.card-head h2{font-size:1.12rem;font-weight:800}
.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}
.head-r{display:flex;align-items:center;gap:8px;flex:none}

.msg{display:flex;align-items:flex-start;gap:12px;padding:14px 18px;font-size:.88rem;border-radius:8px;box-shadow:var(--shadow-sm);background:#fff}
.msg svg{width:18px;height:18px;flex:none;margin-top:2px}
.msg.ok{color:var(--ok-ink);background:var(--ok-bg);border:1px solid var(--lime-d);border-left:4px solid #4f8a1e}
.msg.err{color:var(--err);background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err)}
.msg code{background:rgba(0,0,0,.07);padding:2px 6px;border-radius:4px;font-size:.84em;font-weight:700}

.settings-list{display:grid;gap:14px}
.setting-row{display:grid;grid-template-columns:minmax(220px,1.1fr) minmax(200px,.9fr) minmax(240px,1.3fr);gap:14px;align-items:start;padding:18px;background:var(--paper);border:1px solid var(--line);border-radius:12px}
.setting-row.featured{background:#fff;border-color:var(--lime-d);box-shadow:inset 0 0 0 1px rgba(198,232,107,.35)}
.s-meta strong{display:block;font-size:.95rem;font-weight:800;color:var(--ink)}
.s-key{display:inline-block;margin-top:5px;font:700 .74rem ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;color:var(--muted);background:var(--grey);padding:2px 8px;border-radius:6px}
.s-updated{margin-top:8px;font-size:.75rem;color:var(--muted)}
.field{display:grid;gap:6px}
.field > span{font-size:.72rem;font-weight:800;text-transform:uppercase;letter-spacing:.03em;color:var(--muted)}
.field input,.field textarea{width:100%;border:1px solid #dcdcd8;border-radius:8px;background:#fff;padding:10px 12px;font-size:.88rem;color:var(--ink);outline:none}
.field input:focus,.field textarea:focus{border-color:var(--lime-d);box-shadow:0 0 0 3px rgba(198,232,107,.25)}
.field textarea{min-height:66px;resize:vertical}

.form-foot{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-top:18px;padding-top:16px;border-top:1px solid var(--line)}
.add-form{display:grid;grid-template-columns:repeat(3,minmax(0,1fr)) auto;gap:14px;align-items:end}

.pc-badge{display:inline-block;padding:2px 8px;border-radius:999px;font-size:.7rem;font-weight:800;letter-spacing:.02em;white-space:nowrap;background:var(--grey);color:var(--muted)}
.pc-badge.ok{background:var(--ok-bg);color:var(--ok-ink)}
.pc-badge.dark{background:var(--forest);color:var(--lime)}

.sqlbtn{display:inline-flex;align-items:center;gap:6px;border:1px solid #dcdcd8;background:#fff;color:var(--muted);font-size:.72rem;font-weight:800;border-radius:6px;padding:6px 11px;transition:all .2s}
.sqlbtn svg{width:13px;height:13px}
.sqlbtn:hover,.sqlbtn[aria-expanded=true]{background:var(--forest);color:var(--lime);border-color:var(--forest)}
.sql{display:none;margin-top:16px;background:var(--forest);border-radius:10px;padding:14px;color:#dfe6e1}
.host.sql-open>.sql{display:block;animation:fadeIn .25s ease}
.sql-src{display:flex;flex-wrap:wrap;align-items:center;gap:6px;font-size:.72rem;font-weight:700;color:#8fa096;margin-bottom:8px}
.sql-src svg{width:13px;height:13px}
.sql-src code{background:rgba(198,232,107,.14);color:var(--lime);padding:1px 7px;border-radius:999px;font-weight:700}
.sql pre{font:500 .76rem/1.6 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;white-space:pre-wrap;word-break:break-word;color:#e8efe9}

.empty{color:var(--muted);font-size:.86rem;padding:22px;border:1px dashed #cfcfca;border-radius:12px;text-align:center;background:var(--paper)}
.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0 8px;font-weight:500}

@keyframes fadeIn{from{opacity:0;transform:translateY(-4px)}}
@media(max-width:960px){
  .setting-row{grid-template-columns:1fr}
  .add-form{grid-template-columns:1fr}
}
@media(max-width:560px){
  .topbar .pillbtn span{display:none}
}
</style>
</head>
<body>
<div class="app">

<?php admin_sidebar_render($user, 'settings.php', $cnt, true, true); ?>

<div class="main">
<header class="topbar">
    <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu" aria-expanded="false"><?= admin_sidebar_ico('menu') ?></button>
    <div class="grow"><?= h(date('l, F j, Y')) ?></div>
    <a class="pillbtn" href="settings.php" title="Reload settings"><?= st_ico('refresh') ?><span>Refresh</span></a>
    <button class="pillbtn" id="sqlAll" type="button" aria-pressed="false" title="Show the SQL behind this page"><?= admin_sidebar_ico('database') ?><span>Show SQL</span></button>
</header>

<main class="content">
    <section class="page-head">
        <div>
            <h1>System settings</h1>
            <p>Configure system-wide thresholds and operational parameters stored in <code>system_settings</code>.</p>
        </div>
        <span class="pc-badge dark">Administrator control</span>
    </section>

    <?php if ($flash): ?>
        <div class="msg <?= $flash[0] === 'ok' ? 'ok' : 'err' ?>" role="<?= $flash[0] === 'ok' ? 'status' : 'alert' ?>">
            <?= st_ico($flash[0] === 'ok' ? 'check' : 'warning') ?>
            <div><?= h($flash[1]) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($dbErrors): ?>
        <div class="msg err" role="alert">
            <?= st_ico('warning') ?>
            <div>
                <strong>Some settings data could not load.</strong> Check database connectivity and that <code>system_settings</code> exists.<br>
                <small style="opacity:.85"><?= h($dbErrors[0]) ?></small>
            </div>
        </div>
    <?php endif; ?>

    <section class="kpis" aria-label="Oversight threshold impact">
        <article class="kpi forest">
            <span class="lbl">High-cost threshold</span>
            <span class="val"><?= h(peso($thresholdVal)) ?></span>
            <span class="foot">Expenses at or above this amount require oversight</span>
        </article>
        <article class="kpi lime">
            <span class="lbl">Awaiting admin oversight</span>
            <span class="val"><?= $awaitingN ?></span>
            <span class="foot"><?= h(peso($awaitingAmt)) ?> total pending review</span>
        </article>
        <article class="kpi">
            <span class="lbl">Matching high-cost claims</span>
            <span class="val"><?= $qualifyingN ?></span>
            <span class="foot">Out of <?= $totalExpN ?> total recorded expenses</span>
        </article>
        <article class="kpi">
            <span class="lbl">Configured keys</span>
            <span class="val"><?= count($settingsRows) ?></span>
            <span class="foot">Stored in <code>system_settings</code></span>
        </article>
    </section>

    <section class="card host" id="settingsHost">
        <div class="card-head">
            <div>
                <h2>Configuration entries</h2>
                <p>Changes to <code>high_cost_expense_threshold</code> immediately update <code>v_high_cost_expenses</code> and sidebar oversight badges.</p>
            </div>
            <div class="head-r">
                <?= sqlbtn() ?>
            </div>
        </div>

        <?php if (!$settingsRows): ?>
            <div class="empty">No rows found in <code>system_settings</code>. Use the form below to add a setting.</div>
        <?php else: ?>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="save_settings">

                <div class="settings-list">
                <?php foreach ($settingsRows as $s):
                    $key      = (string)$s['setting_key'];
                    $isThresh = ($key === 'high_cost_expense_threshold');
                    $who      = $s['updated_by_name'] ?: ($s['updated_by_username'] ? '@' . $s['updated_by_username'] : 'System');
                ?>
                    <div class="setting-row<?= $isThresh ? ' featured' : '' ?>">
                        <div class="s-meta">
                            <strong><?= h(nice($key)) ?><?= $isThresh ? ' <span class="pc-badge ok" style="margin-left:6px">Oversight rule</span>' : '' ?></strong>
                            <span class="s-key"><?= h($key) ?></span>
                            <div class="s-updated">
                                Last updated <?= h(ago($s['updated_at'] ?? null)) ?>
                                <?= !empty($s['updated_at']) ? ' by ' . h($who) : '' ?>
                            </div>
                        </div>

                        <label class="field">
                            <span><?= $isThresh ? 'Threshold amount (₱)' : 'Setting value' ?></span>
                            <?php if ($isThresh): ?>
                                <input type="number"
                                       step="0.01"
                                       min="0"
                                       name="settings[<?= h($key) ?>][setting_value]"
                                       value="<?= h(number_format((float)$s['setting_value'], 2, '.', '')) ?>"
                                       required>
                            <?php else: ?>
                                <input type="text"
                                       maxlength="255"
                                       name="settings[<?= h($key) ?>][setting_value]"
                                       value="<?= h((string)$s['setting_value']) ?>"
                                       required>
                            <?php endif; ?>
                        </label>

                        <label class="field">
                            <span>Description</span>
                            <textarea name="settings[<?= h($key) ?>][description]" maxlength="255"><?= h((string)($s['description'] ?? '')) ?></textarea>
                        </label>
                    </div>
                <?php endforeach; ?>
                </div>

                <div class="form-foot">
                    <span style="font-size:.82rem;color:var(--muted)">All updates are recorded in <code>audit_log</code> with your administrator account.</span>
                    <button type="submit" class="btn"><?= st_ico('check') ?>Save settings</button>
                </div>
            </form>
        <?php endif; ?>

        <?= sqlbox('settings', 'threshold_impact') ?>
    </section>

    <section class="card">
        <div class="card-head">
            <div>
                <h2>Add new setting</h2>
                <p>Insert an additional key-value parameter into <code>system_settings</code>.</p>
            </div>
        </div>

        <form method="post" class="add-form">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="add_setting">

            <label class="field">
                <span>Setting key *</span>
                <input type="text" name="setting_key" required pattern="[a-z0-9_]{2,100}" placeholder="e.g. default_page_size">
            </label>

            <label class="field">
                <span>Setting value *</span>
                <input type="text" name="setting_value" required maxlength="255" placeholder="e.g. 25">
            </label>

            <label class="field">
                <span>Description</span>
                <input type="text" name="description" maxlength="255" placeholder="What this setting controls">
            </label>

            <button type="submit" class="btn secondary"><?= st_ico('plus') ?>Add key</button>
        </form>
    </section>

    <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
</main>
</div>
</div>

<script>
(() => {
  const sqlBtns = document.querySelectorAll('.sqlbtn');
  const allBtn  = document.getElementById('sqlAll');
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