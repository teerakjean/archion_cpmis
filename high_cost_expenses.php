<?php
/*
 * ARCHION admin: High-cost expense oversight (permission: expenses.oversight)
 *
 * An expense at or above the threshold needs Administrator oversight in addition to the
 * Project Manager's approval. The Administrator does NOT approve or reject it: marking an
 * expense as reviewed only records admin_reviewed_by, admin_reviewed_at and admin_remarks,
 * and writes the action to audit_log. Approval stays with the Project Manager.
 *
 * Source: expenses + system_settings.high_cost_expense_threshold (same rule as
 * v_high_cost_expenses, which feeds the sidebar badge and the dashboard).
 * The threshold itself is edited on settings.php.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('Admin');
require_once __DIR__ . '/_sidebar.php';

/* ---- database connection (same fallback pattern as dashboard.php) ---- */
$dbConfig = __DIR__ . '/../config/database.php';
if (!function_exists('db') && is_file($dbConfig)) require_once $dbConfig;
foreach (['DB_HOST' => 'localhost', 'DB_NAME' => 'archion_cwims', 'DB_USER' => 'root', 'DB_PASS' => ''] as $k => $v) {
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

/* Keep MySQL's clock on PHP's timezone so NOW(), CURDATE() and "x d waiting" agree. */
try { db()->exec("SET time_zone = '" . date('P') . "'"); }
catch (Throwable $e) { error_log('[ARCHION oversight] time_zone: ' . $e->getMessage()); }

if (session_status() !== PHP_SESSION_ACTIVE) session_start();

/* ---- small helpers ---- */
if (!function_exists('h'))    { function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('nice')) { function nice($s): string { return ucfirst(str_replace('_', ' ', (string)$s)); } }
if (!function_exists('dfmt')) { function dfmt($d): string { return $d ? date('M j, Y', strtotime($d)) : '—'; } }
if (!function_exists('money')) { function money($n): string { return '₱' . number_format((float)$n, 2); } }

/* prepared-statement helpers: errors are logged and collected, never fatal */
$dbErrors = [];
function hc_q(string $sql, array $params = []): array {
    global $dbErrors;
    try { $st = db()->prepare($sql); $st->execute($params); return $st->fetchAll(); }
    catch (Throwable $e) { error_log('[ARCHION oversight] ' . $e->getMessage()); $dbErrors[] = $e->getMessage(); return []; }
}
function hc_q1(string $sql, array $params = []): array { return hc_q($sql, $params)[0] ?? []; }

/* current admin's users.id (auth.php key names differ between projects, so try the usual ones) */
function hc_uid(): int {
    global $user;
    return (int)($user['id'] ?? $user['user_id'] ?? $_SESSION['user_id'] ?? ($_SESSION['user']['id'] ?? 0));
}
function hc_csrf(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function hc_csrf_ok(): bool {
    return isset($_POST['csrf'], $_SESSION['csrf']) && hash_equals($_SESSION['csrf'], (string)$_POST['csrf']);
}
function hc_audit(string $action, ?int $id, string $remarks): void {
    try {
        db()->prepare('INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks, ip_address) VALUES (?,?,?,?,?,?)')
            ->execute([hc_uid() ?: null, $action, 'expenses', $id, $remarks, substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null]);
    } catch (Throwable $e) { error_log('[ARCHION audit] ' . $e->getMessage()); }
}
function hc_ico(string $n): string {
    static $p = [
        'menu'    => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'print'   => '<path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2M6 14h12v8H6z"/>',
        'warning' => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01"/>',
        'check'   => '<path d="M20 6L9 17l-5-5"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
}

$self      = 'high_cost_expenses.php';
$thrRow    = hc_q1("SELECT setting_value FROM system_settings WHERE setting_key = 'high_cost_expense_threshold'");
$threshold = isset($thrRow['setting_value']) ? (float)$thrRow['setting_value'] : 100000.0;

/* ---- filters (whitelisted) ---- */
$views = ['awaiting', 'reviewed', 'all'];
$view  = in_array($_GET['view'] ?? '', $views, true) ? $_GET['view'] : 'awaiting';
$proj  = (int)($_GET['project'] ?? 0);

function hc_url(string $view, int $proj): string {
    global $self;
    $q = ['view' => $view];
    if ($proj > 0) $q['project'] = $proj;
    return $self . '?' . http_build_query($q);
}

/* ---- POST: mark one expense as reviewed by the administrator ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $backView = in_array($_POST['view'] ?? '', $views, true) ? $_POST['view'] : 'awaiting';
    $backProj = (int)($_POST['project'] ?? 0);

    if (!hc_csrf_ok()) {
        $_SESSION['hc_flash'] = ['err', 'Your session expired. Reload the page and try again.'];
    } elseif (hc_uid() <= 0) {
        $_SESSION['hc_flash'] = ['err', 'Could not identify the signed-in administrator, so nothing was saved.'];
    } else {
        $id      = (int)($_POST['id'] ?? 0);
        $remarks = mb_substr(trim((string)($_POST['remarks'] ?? '')), 0, 500);
        try {
            $st = db()->prepare("UPDATE expenses
                                 SET admin_reviewed_by = ?, admin_reviewed_at = NOW(), admin_remarks = ?
                                 WHERE id = ? AND admin_reviewed_by IS NULL AND amount >= ?");
            $st->execute([hc_uid(), $remarks !== '' ? $remarks : null, $id, $threshold]);
            if ($st->rowCount() === 1) {
                hc_audit('Expense oversight', $id, $remarks !== '' ? $remarks : 'Reviewed by administrator');
                $_SESSION['hc_flash'] = ['ok', 'Expense #' . $id . ' marked as reviewed.'];
            } else {
                $_SESSION['hc_flash'] = ['err', 'Expense #' . $id . ' was already reviewed or is below the high-cost threshold.'];
            }
        } catch (Throwable $e) {
            error_log('[ARCHION oversight] ' . $e->getMessage());
            $_SESSION['hc_flash'] = ['err', 'The review could not be saved. Please try again.'];
        }
    }
    header('Location: ' . hc_url($backView, $backProj));
    exit;
}
$flash = $_SESSION['hc_flash'] ?? null;
unset($_SESSION['hc_flash']);

/* ---- queries ---- */
$sum = hc_q1("SELECT COUNT(*) AS total,
                     COALESCE(SUM(admin_reviewed_by IS NULL), 0)     AS awaiting,
                     COALESCE(SUM(admin_reviewed_by IS NOT NULL), 0) AS reviewed,
                     COALESCE(SUM(amount), 0)                        AS total_amt,
                     COALESCE(SUM(CASE WHEN admin_reviewed_by IS NULL THEN amount END), 0) AS awaiting_amt
              FROM expenses WHERE amount >= ?", [$threshold]);

$where = ['x.amount >= ?']; $args = [$threshold];
if ($view === 'awaiting') $where[] = 'x.admin_reviewed_by IS NULL';
if ($view === 'reviewed') $where[] = 'x.admin_reviewed_by IS NOT NULL';
if ($proj > 0) { $where[] = 'x.project_id = ?'; $args[] = $proj; }

$rows = hc_q("
    SELECT x.id, x.description, x.amount, x.expense_date, x.receipt_no, x.status, x.remarks, x.reviewed_at,
           x.admin_reviewed_by, x.admin_reviewed_at, x.admin_remarks, x.created_at,
           p.id AS project_id, p.project_name, p.budget,
           c.name AS category,
           us.full_name AS submitter, ur.full_name AS reviewer, ua.full_name AS admin_name,
           DATEDIFF(CURDATE(), DATE(x.created_at)) AS days_waiting
    FROM expenses x
    JOIN projects p        ON p.id  = x.project_id
    LEFT JOIN categories c ON c.id  = x.category_id
    JOIN users us          ON us.id = x.submitted_by
    LEFT JOIN users ur     ON ur.id = x.reviewed_by
    LEFT JOIN users ua     ON ua.id = x.admin_reviewed_by
    WHERE " . implode(' AND ', $where) . "
    ORDER BY (x.admin_reviewed_by IS NULL) DESC, x.amount DESC, x.created_at DESC
    LIMIT 200", $args);

$projects = hc_q("SELECT DISTINCT p.id, p.project_name
                  FROM expenses x JOIN projects p ON p.id = x.project_id
                  WHERE x.amount >= ? ORDER BY p.project_name", [$threshold]);

$nAwait = (int)($sum['awaiting'] ?? 0);
$nRev   = (int)($sum['reviewed'] ?? 0);
$nAll   = (int)($sum['total'] ?? 0);
$statusLabel = ['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Sent back'];
$statusClass = ['pending' => 'warn',    'approved' => 'ok',       'rejected' => 'bad'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>High-cost Oversight | ARCHION</title>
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
  --shadow-sm:0 2px 8px rgba(0,0,0,.03);--shadow-md:0 6px 20px rgba(0,0,0,.06);
}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:var(--font);color:var(--ink);background:var(--paper);line-height:1.55;overflow-x:hidden}
a{color:inherit;text-decoration:none}
button{font-family:inherit;cursor:pointer}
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
.btn{display:inline-flex;align-items:center;gap:8px;border:0;background:var(--lime);color:var(--ink);font-weight:700;font-size:.85rem;padding:10px 16px;border-radius:8px;transition:all .2s}
.btn:hover{background:var(--lime-d);box-shadow:0 4px 12px rgba(198,232,107,.3)}
.btn.sm{padding:7px 12px;font-size:.78rem}
.btn.dark{background:var(--forest);color:var(--lime)}
.btn.dark:hover{background:var(--forest-2);box-shadow:0 4px 12px rgba(15,32,25,.25)}
.btn.line{background:#fff;border:1px solid #dcdcd8;color:var(--ink)}
.btn.line:hover{background:var(--paper);box-shadow:none}

.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}
.page-head{display:flex;justify-content:space-between;align-items:flex-end;gap:16px;flex-wrap:wrap}
.page-head h1{font-size:clamp(1.7rem,3.2vw,2.4rem);font-weight:800}
.page-head p{color:var(--muted);font-size:.92rem;margin-top:6px;max-width:70ch}

.msg{display:flex;align-items:flex-start;gap:12px;padding:14px 18px;font-size:.88rem;border-radius:6px;box-shadow:var(--shadow-sm);background:#fff}
.msg svg{width:18px;height:18px;flex:none;margin-top:2px}
.msg.err{color:var(--err);background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err)}
.msg.ok{color:var(--ok-ink);background:var(--ok-bg);border:1px solid var(--lime-d);border-left:4px solid #4f8a1e}
.msg code{background:rgba(0,0,0,.07);padding:2px 6px;border-radius:4px;font-size:.84em;font-weight:700}

.card,.kpi{position:relative;background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;min-width:0;box-shadow:var(--shadow-sm)}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:16px}
.card-head h2{font-size:1.12rem;font-weight:800}
.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}

.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,200px),1fr));gap:16px}
.kpi{border:0;border-radius:0;clip-path:polygon(0 0,calc(100% - 30px) 0,100% 30px,100% 100%,0 100%);display:flex;flex-direction:column;gap:6px;filter:drop-shadow(0 4px 10px rgba(0,0,0,.04))}
.kpi.forest{background:var(--forest);color:#fff}
.kpi.white{background:#fff;border:1px solid var(--line)}
.kpi .lbl{font-size:.84rem;font-weight:700;opacity:.85;padding-right:64px}
.kpi .val{font-size:clamp(2rem,3.2vw,2.6rem);font-weight:800;letter-spacing:-.03em;line-height:1.1}
.kpi .val.sm{font-size:clamp(1.5rem,2.4vw,2rem)}
.kpi .foot{font-size:.78rem;opacity:.75;font-weight:500}

.chip{display:inline-block;padding:3px 10px;border-radius:999px;font-size:.7rem;font-weight:800;background:var(--grey);color:var(--muted);white-space:nowrap;letter-spacing:.02em}
.chip.ok{background:var(--ok-bg);color:var(--ok-ink)}
.chip.warn{background:var(--warn-bg);color:var(--warn)}
.chip.bad{background:var(--err-bg);color:var(--err)}
.empty{color:var(--muted);font-size:.86rem;padding:18px;border:1px dashed #cfcfca;border-radius:12px;text-align:center;background:var(--paper)}

.tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px}
.tab{padding:8px 14px;border-radius:999px;font-size:.82rem;font-weight:700;background:#fff;border:1px solid var(--line);color:var(--muted);transition:all .2s}
.tab:hover{border-color:#cfcfca;color:var(--ink)}
.tab.on{background:var(--forest);color:var(--lime);border-color:var(--forest)}
.tab b{margin-left:6px;font-weight:800}
.tools{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin-bottom:18px}
.tools label{display:grid;gap:4px;font-size:.7rem;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.05em}
.tools select{font:inherit;font-size:.86rem;font-weight:600;padding:9px 12px;border:1px solid #dcdcd8;border-radius:8px;background:#fff;color:var(--ink);min-width:170px}

.tbl-wrap{overflow-x:auto;margin:0 -6px;padding:0 6px}
table.tbl{width:100%;border-collapse:collapse;font-size:.86rem;min-width:760px}
.tbl th{text-align:left;font-size:.7rem;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);font-weight:800;padding:10px 12px;border-bottom:1px solid var(--line);white-space:nowrap}
.tbl td{padding:14px 12px;border-bottom:1px solid var(--line);vertical-align:top}
.tbl tr:last-child td{border-bottom:0}
.tbl td strong{font-weight:700}
.tbl td small{display:block;color:var(--muted);font-size:.76rem;margin-top:2px}
.tbl td a:hover{text-decoration:underline}
.tbl .num{text-align:right;font-weight:800;white-space:nowrap}
.tbl tr.hl td{background:#fbfdf4}
details.ov summary{list-style:none;cursor:pointer;display:inline-flex}
details.ov summary::-webkit-details-marker{display:none}
details.ov form{margin-top:10px;display:grid;gap:8px;min-width:250px}
details.ov textarea{font:inherit;font-size:.84rem;padding:9px 12px;border:1px solid #dcdcd8;border-radius:8px;min-height:72px;resize:vertical;width:100%}
.note{font-size:.78rem;color:var(--muted);margin-top:14px}
.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0 8px;font-weight:500}

@media print{
  *{-webkit-print-color-adjust:exact;print-color-adjust:exact}
  body{background:#fff}
  .side,.topbar,.scrim,.tools,.tabs,details.ov,.btn{display:none!important}
  .app{display:block}
  .content{padding:0;max-width:none}
  .card,.kpi{box-shadow:none}
  .kpi{filter:none}
}
@media(max-width:560px){
  .card{padding:18px}
  .topbar .pillbtn span{display:none}
  .msg{font-size:.8rem;padding:12px}
}
</style>
</head>
<body>
<div class="app">

<?php admin_sidebar_render($user, 'high_cost_expenses.php', null, true, true); ?>

<div class="main">
<header class="topbar">
    <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu" aria-expanded="false"><?= hc_ico('menu') ?></button>
    <div class="grow"><?= h(date('l, F j, Y')) ?></div>
    <button class="pillbtn" id="printBtn" type="button" title="Print or save as PDF"><?= hc_ico('print') ?><span>Export</span></button>
</header>

<main class="content">
    <section class="page-head">
        <div>
            <h1>High-cost expense oversight</h1>
            <p>Expenses at or above <?= h(money($threshold)) ?> need an administrator check on top of the Project Manager’s approval.</p>
        </div>
        <?php if (is_file(__DIR__ . '/settings.php')): ?><a class="btn line" href="settings.php">Change threshold</a><?php endif; ?>
    </section>

    <?php if ($dbErrors): ?>
        <div class="msg err" role="alert">
            <?= hc_ico('warning') ?>
            <div>
                <strong>Some data could not load.</strong> Check <code>config/database.php</code> and that the latest <code>archion_cwims.sql</code> is imported.
                <details style="margin-top:6px"><summary style="cursor:pointer;font-weight:700">Show details (<?= count($dbErrors) ?>)</summary><small style="opacity:.85;display:block;margin-top:4px"><?= h($dbErrors[0]) ?></small></details>
            </div>
        </div>
    <?php endif; ?>
    <?php if ($flash): ?>
        <div class="msg <?= $flash[0] === 'ok' ? 'ok' : 'err' ?>" role="<?= $flash[0] === 'ok' ? 'status' : 'alert' ?>">
            <?= hc_ico($flash[0] === 'ok' ? 'check' : 'warning') ?><div><?= h($flash[1]) ?></div>
        </div>
    <?php endif; ?>

    <section class="kpis" aria-label="Oversight summary">
        <article class="kpi forest">
            <span class="lbl">Awaiting your review</span>
            <span class="val"><?= $nAwait ?></span>
            <span class="foot"><?= h(money($sum['awaiting_amt'] ?? 0)) ?> not yet checked</span>
        </article>
        <article class="kpi white">
            <span class="lbl">Reviewed by admin</span>
            <span class="val"><?= $nRev ?></span>
            <span class="foot">Oversight already recorded</span>
        </article>
        <article class="kpi white">
            <span class="lbl">High-cost total</span>
            <span class="val sm"><?= h(money($sum['total_amt'] ?? 0)) ?></span>
            <span class="foot"><?= $nAll ?> expense<?= $nAll === 1 ? '' : 's' ?> over the threshold</span>
        </article>
        <article class="kpi white">
            <span class="lbl">Threshold</span>
            <span class="val sm"><?= h(money($threshold)) ?></span>
            <span class="foot">From system settings</span>
        </article>
    </section>

    <section class="card" aria-labelledby="listTitle">
        <div class="card-head">
            <div><h2 id="listTitle">Expenses over the threshold</h2><p><?= count($rows) ?> shown<?= count($rows) === 200 ? ' (first 200)' : '' ?></p></div>
        </div>

        <nav class="tabs" aria-label="Filter by review status">
            <a class="tab<?= $view === 'awaiting' ? ' on' : '' ?>" href="<?= h(hc_url('awaiting', $proj)) ?>"<?= $view === 'awaiting' ? ' aria-current="page"' : '' ?>>Awaiting<b><?= $nAwait ?></b></a>
            <a class="tab<?= $view === 'reviewed' ? ' on' : '' ?>" href="<?= h(hc_url('reviewed', $proj)) ?>"<?= $view === 'reviewed' ? ' aria-current="page"' : '' ?>>Reviewed<b><?= $nRev ?></b></a>
            <a class="tab<?= $view === 'all' ? ' on' : '' ?>" href="<?= h(hc_url('all', $proj)) ?>"<?= $view === 'all' ? ' aria-current="page"' : '' ?>>All<b><?= $nAll ?></b></a>
        </nav>

        <form class="tools" method="get" action="<?= h($self) ?>">
            <input type="hidden" name="view" value="<?= h($view) ?>">
            <label>Project
                <select name="project">
                    <option value="0">All projects</option>
                    <?php foreach ($projects as $p): ?>
                    <option value="<?= (int)$p['id'] ?>"<?= $proj === (int)$p['id'] ? ' selected' : '' ?>><?= h($p['project_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="btn dark" type="submit">Apply</button>
            <?php if ($proj): ?><a class="btn line" href="<?= h(hc_url($view, 0)) ?>">Clear</a><?php endif; ?>
        </form>

        <?php if (!$rows): ?>
            <div class="empty">
                <?php if ($nAll === 0): ?>
                    No expense has reached <?= h(money($threshold)) ?> yet.
                <?php elseif ($view === 'awaiting' && !$proj): ?>
                    Nothing is waiting for oversight. Every high-cost expense has been reviewed.
                <?php else: ?>
                    No expenses match these filters.
                <?php endif; ?>
            </div>
        <?php else: ?>
        <div class="tbl-wrap">
        <table class="tbl">
            <thead>
                <tr>
                    <th>Expense</th><th>Project</th><th class="num">Amount</th>
                    <th>Project Manager</th><th>Administrator</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $r):
                $waiting = $r['admin_reviewed_by'] === null;
                $budget  = (float)$r['budget'];
                $share   = $budget > 0 ? round((float)$r['amount'] / $budget * 100, 1) : null; ?>
                <tr<?= $waiting ? ' class="hl"' : '' ?>>
                    <td>
                        <strong><?php if (is_file(__DIR__ . '/expense_details.php')): ?><a href="expense_details.php?id=<?= (int)$r['id'] ?>"><?= h($r['description']) ?></a><?php else: ?><?= h($r['description']) ?><?php endif; ?></strong>
                        <small><?= h($r['category'] ?: 'Uncategorised') ?> · <?= h(dfmt($r['expense_date'])) ?><?= $r['receipt_no'] ? ' · ' . h($r['receipt_no']) : '' ?></small>
                        <small>Submitted by <?= h($r['submitter']) ?></small>
                    </td>
                    <td>
                        <a href="project_details.php?id=<?= (int)$r['project_id'] ?>"><?= h($r['project_name']) ?></a>
                        <?php if ($share !== null): ?><small><?= h((string)$share) ?>% of project budget</small><?php endif; ?>
                    </td>
                    <td class="num"><?= h(money($r['amount'])) ?></td>
                    <td>
                        <span class="chip <?= h($statusClass[$r['status']] ?? '') ?>"><?= h($statusLabel[$r['status']] ?? nice($r['status'])) ?></span>
                        <?php if ($r['status'] === 'pending'): ?>
                            <small><?= (int)$r['days_waiting'] ?> d waiting</small>
                        <?php else: ?>
                            <small><?= h($r['reviewer'] ?: '—') ?> · <?= h(dfmt($r['reviewed_at'])) ?></small>
                            <?php if ($r['remarks']): ?><small>“<?= h($r['remarks']) ?>”</small><?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($waiting): ?>
                            <details class="ov">
                                <summary><span class="btn dark sm">Mark as reviewed</span></summary>
                                <form method="post" action="<?= h($self) ?>">
                                    <input type="hidden" name="csrf" value="<?= h(hc_csrf()) ?>">
                                    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                    <input type="hidden" name="view" value="<?= h($view) ?>">
                                    <input type="hidden" name="project" value="<?= (int)$proj ?>">
                                    <textarea name="remarks" maxlength="500" aria-label="Remarks" placeholder="Remarks (optional), e.g. receipt checked against permit fees"></textarea>
                                    <button class="btn dark sm" type="submit">Confirm review</button>
                                </form>
                            </details>
                        <?php else: ?>
                            <span class="chip ok">Reviewed</span>
                            <small><?= h($r['admin_name'] ?: '—') ?> · <?= h(dfmt($r['admin_reviewed_at'])) ?></small>
                            <?php if ($r['admin_remarks']): ?><small>“<?= h($r['admin_remarks']) ?>”</small><?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
        <p class="note">Marking an expense as reviewed records your name, the time and your remarks, and is written to the audit trail. It does not approve or reject the expense; that stays with the Project Manager.</p>
    </section>

    <div class="foot-note">&copy; <?= date('Y') ?> ARCHION CWIMS. All rights reserved.</div>
</main>
</div>
</div>

<script>
document.getElementById('printBtn').addEventListener('click', () => window.print());
</script>
</body>
</html>