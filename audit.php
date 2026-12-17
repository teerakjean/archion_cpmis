<?php
/*
 * ARCHION admin audit trail (FR-03, Audit Module, permission: audit.view)
 * Aligned with _sidebar.php, settings.php, high_cost_expenses.php,
 * and the archion_cwims database schema.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('Admin');
require_once __DIR__ . '/_sidebar.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

/* ---- database connection (same fallback pattern as settings.php / dashboard.php) ---- */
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
    error_log('[ARCHION audit] time_zone: ' . $e->getMessage());
}

/* ---- small helpers ---- */
if (!function_exists('h')) {
    function h($v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('dfmt')) {
    function dfmt($d): string
    {
        if (!$d) {
            return '—';
        }
        $ts = strtotime((string)$d);
        return $ts !== false ? date('M j, Y g:i A', $ts) : '—';
    }
}
if (!function_exists('user_initials')) {
    function user_initials(string $name): string
    {
        $p = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY);
        if (!$p) {
            return '?';
        }
        $out = mb_substr($p[0], 0, 1);
        if (count($p) > 1) {
            $out .= mb_substr(end($p), 0, 1);
        }
        return mb_strtoupper($out);
    }
}
function au_uid(): ?int
{
    global $user;
    $id = (int)($user['id'] ?? $user['user_id'] ?? $_SESSION['user_id'] ?? ($_SESSION['user']['id'] ?? 0));
    return $id > 0 ? $id : null;
}
function au_audit_export(int $rowCount): void
{
    try {
        db()->prepare(
            'INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks, ip_address)
             VALUES (?, ?, ?, NULL, ?, ?)'
        )->execute([
            au_uid(),
            'Export audit log',
            'audit_log',
            'Exported ' . $rowCount . ' audit log row(s) as CSV',
            mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
        ]);
    } catch (Throwable $e) {
        error_log('[ARCHION audit] export log: ' . $e->getMessage());
    }
}

/* Helper to map action names to severity badges & filter buckets */
function au_classify(string $action): array
{
    $a = strtolower(trim($action));
    if (strpos($a, 'fail') !== false || strpos($a, 'delete') !== false || strpos($a, 'void') !== false) {
        return ['alert', 'bad', 'alert-triangle', 'Security Alert'];
    }
    if (strpos($a, 'login') !== false || strpos($a, 'logout') !== false || strpos($a, 'export') !== false || strpos($a, 'seed') !== false) {
        return ['info', '', 'info', 'Information'];
    }
    if (strpos($a, 'approve') !== false || strpos($a, 'update') !== false || strpos($a, 'create') !== false || strpos($a, 'oversight') !== false || strpos($a, 'backup') !== false || strpos($a, 'optimize') !== false || strpos($a, 'prune') !== false) {
        return ['mod', 'ok', 'check-circle', 'Modification'];
    }
    return ['info', 'warn', 'info', 'Activity'];
}

/* ------------------------------------------------------------------
 * THE QUERIES
 * ------------------------------------------------------------------ */
$Q = [
    'kpis' => ['tables' => ['audit_log'], 'sql' => trim(<<<'SQL'
SELECT
    COUNT(*) AS total_logs,
    COALESCE(SUM(created_at >= (NOW() - INTERVAL 1 DAY)), 0) AS logs_24h,
    COALESCE(SUM(LOWER(action) LIKE '%fail%' OR LOWER(action) LIKE '%delete%' OR LOWER(action) LIKE '%void%'), 0) AS security_alerts,
    COALESCE(SUM(LOWER(action) LIKE '%approv%' OR LOWER(action) LIKE '%updat%' OR LOWER(action) LIKE '%creat%' OR LOWER(action) LIKE '%oversight%' OR LOWER(action) LIKE '%backup%' OR LOWER(action) LIKE '%optim%' OR LOWER(action) LIKE '%prun%'), 0) AS modifications
FROM audit_log
SQL)],

    'logs' => ['tables' => ['audit_log', 'users', 'roles'], 'sql' => trim(<<<'SQL'
SELECT a.id AS log_id,
       a.user_id,
       a.action,
       a.entity_name,
       a.record_id,
       a.remarks,
       a.ip_address,
       a.created_at,
       u.full_name AS actor_name,
       u.username,
       r.role_name,
       r.role_key
FROM audit_log a
LEFT JOIN users u ON u.id = a.user_id
LEFT JOIN roles r ON r.id = u.role_id
ORDER BY a.created_at DESC, a.id DESC
LIMIT 500
SQL)],
];

$dbErrors = [];
function run(string $sql): array
{
    global $dbErrors;
    try {
        return db()->query($sql)->fetchAll();
    } catch (Throwable $e) {
        error_log('[ARCHION audit] ' . $e->getMessage());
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
function au_ico(string $n): string
{
    static $p = [
        'search'         => '<circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/>',
        'download'       => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/>',
        'eye'            => '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>',
        'alert-triangle' => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01"/>',
        'check-circle'   => '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>',
        'info'           => '<circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/>',
        'x'              => '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
}

/* ------------------------------------------------------------------
 * RUN THE QUERIES
 * ------------------------------------------------------------------ */
$cnt  = admin_sidebar_counts();
$kpis = q1('kpis');
$logs = q('logs');

/* ---- CSV export handler ---- */
if (isset($_GET['export']) && $_GET['export'] === 'csv' && !headers_sent()) {
    $fname = 'archion_audit_log_' . date('Ymd_His') . '.csv';
    au_audit_export(count($logs));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('X-Content-Type-Options: nosniff');
    $out = fopen('php://output', 'w');
    if ($out !== false) {
        fputcsv($out, ['Log ID', 'Timestamp', 'Actor', 'Username', 'Role', 'Severity', 'Action', 'Module', 'Record ID', 'IP Address', 'Remarks']);
        foreach ($logs as $row) {
            [$sevBucket, , , $sevLabel] = au_classify((string)($row['action'] ?? ''));
            $actorName = !empty($row['actor_name']) ? (string)$row['actor_name'] : 'System / Guest';
            fputcsv($out, [
                (int)($row['log_id'] ?? 0),
                (string)($row['created_at'] ?? ''),
                $actorName,
                (string)($row['username'] ?? ''),
                (string)($row['role_name'] ?? ''),
                $sevLabel . ' (' . $sevBucket . ')',
                (string)($row['action'] ?? ''),
                (string)($row['entity_name'] ?? ''),
                (string)($row['record_id'] ?? ''),
                (string)($row['ip_address'] ?? ''),
                (string)($row['remarks'] ?? ''),
            ]);
        }
        fclose($out);
    }
    exit;
}

$modules = [];
foreach ($logs as $l) {
    $m = trim((string)($l['entity_name'] ?? ''));
    if ($m !== '') {
        $modules[$m] = true;
    }
}
ksort($modules);

$year = date('Y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>Audit Trail | ARCHION</title>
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
.kpi .lbl{font-size:.84rem;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.03em;opacity:.85}
.kpi .val{font-size:clamp(2rem,3.2vw,2.6rem);font-weight:800;letter-spacing:-.03em;line-height:1.1;color:var(--ink)}
.kpi .val.ok{color:var(--ok-ink)}
.kpi .val.warn{color:var(--warn)}
.kpi .val.bad{color:var(--err)}

.controls-bar{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:14px;background:#fff;padding:12px 16px;border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow-sm)}
.search-box{display:flex;align-items:center;gap:8px;background:var(--paper);border:1px solid var(--line);border-radius:8px;padding:7px 12px;width:100%;max-width:320px}
.search-box svg{width:16px;height:16px;color:var(--muted);flex:none}
.search-box input{border:none;background:transparent;outline:none;font-size:.85rem;color:var(--ink);width:100%}
.filter-group{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-left:auto}
.select-ctrl{background:var(--paper);border:1px solid var(--line);color:var(--ink);font-weight:600;font-size:.82rem;padding:7px 10px;border-radius:8px;outline:none}

.projects-table-container{background:#fff;border:1px solid var(--line);border-radius:16px;overflow-x:auto;box-shadow:var(--shadow-sm)}
.projects-table{width:100%;border-collapse:collapse;text-align:left;font-size:.85rem;min-width:740px}
.projects-table th{background:var(--paper);padding:12px 16px;font-weight:700;color:var(--muted);font-size:.75rem;text-transform:uppercase;letter-spacing:.03em;border-bottom:1px solid var(--line);white-space:nowrap}
.projects-table td{padding:12px 16px;border-bottom:1px solid var(--line);vertical-align:middle}
.projects-table tr:last-child td{border-bottom:none}
.projects-table tr:hover td{background:var(--paper)}

.tc-actor{display:flex;align-items:center;gap:8px;font-weight:600}
.tc-avatar{width:24px;height:24px;border-radius:50%;background:var(--forest);color:#fff;display:grid;place-items:center;font-size:.6rem;font-weight:800;flex:none}

.pc-badge{display:inline-flex;align-items:center;gap:4px;padding:3px 8px;border-radius:999px;font-size:.7rem;font-weight:800;letter-spacing:.02em;white-space:nowrap;background:var(--grey);color:var(--muted)}
.pc-badge svg{width:12px;height:12px}
.pc-badge.ok{background:var(--ok-bg);color:var(--ok-ink)}
.pc-badge.warn{background:var(--warn-bg);color:var(--warn)}
.pc-badge.bad{background:var(--err-bg);color:var(--err)}

.btn-sm{display:inline-flex;align-items:center;justify-content:center;gap:6px;padding:6px 10px;font-size:.75rem;font-weight:700;border-radius:6px;border:1px solid var(--line);background:#fff;color:var(--ink);transition:all .2s}
.btn-sm:hover{background:var(--paper)}
.btn-sm svg{width:14px;height:14px}

.modal-overlay{display:none;position:fixed;inset:0;z-index:100;background:rgba(15,32,25,.6);backdrop-filter:blur(4px);align-items:center;justify-content:center;padding:20px}
.modal-overlay.show{display:flex}
.modal-content{background:#fff;border-radius:16px;width:100%;max-width:500px;box-shadow:var(--shadow-lg);overflow:hidden;animation:modalIn .25s ease}
.modal-header{padding:20px;border-bottom:1px solid var(--line);display:flex;justify-content:space-between;align-items:flex-start}
.modal-title h3{font-size:1.15rem;font-weight:800}
.modal-title p{font-size:.82rem;color:var(--muted);margin-top:2px;font-weight:700}
.modal-close{background:none;border:none;color:var(--muted);padding:4px}
.modal-close:hover{color:var(--ink)}
.modal-close svg{width:20px;height:20px}
.modal-body{padding:20px}
.detail-row{display:flex;justify-content:space-between;padding:10px 0;border-bottom:1px dashed var(--line);font-size:.85rem;gap:12px}
.detail-row:last-child{border-bottom:none}
.detail-row span:first-child{color:var(--muted);font-weight:600}
.detail-row span:last-child{font-weight:700;text-align:right;max-width:65%;word-break:break-word}

.sqlbtn{display:inline-flex;align-items:center;gap:6px;border:1px solid #dcdcd8;background:#fff;color:var(--muted);font-size:.72rem;font-weight:800;border-radius:6px;padding:6px 11px;transition:all .2s}
.sqlbtn svg{width:13px;height:13px}
.sqlbtn:hover,.sqlbtn[aria-expanded=true]{background:var(--forest);color:var(--lime);border-color:var(--forest)}
.sql{display:none;margin-top:16px;background:var(--forest);border-radius:10px;padding:14px;color:#dfe6e1}
.host.sql-open>.sql{display:block;animation:fadeIn .25s ease}
.sql-src{display:flex;flex-wrap:wrap;align-items:center;gap:6px;font-size:.72rem;font-weight:700;color:#8fa096;margin-bottom:8px}
.sql-src svg{width:13px;height:13px}
.sql-src code{background:rgba(198,232,107,.14);color:var(--lime);padding:1px 7px;border-radius:999px;font-weight:700}
.sql pre{font:500 .76rem/1.6 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;white-space:pre-wrap;word-break:break-word;color:#e8efe9}

.empty{color:var(--muted);font-size:.86rem;padding:24px;border:1px dashed #cfcfca;border-radius:16px;text-align:center;background:var(--paper)}
.msg{display:flex;align-items:flex-start;gap:12px;padding:14px 18px;font-size:.88rem;border-left:4px solid;border-radius:6px;box-shadow:var(--shadow-sm);background:#fff}
.msg svg{width:18px;height:18px;flex:none;margin-top:2px}
.msg.err{color:var(--err);background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err)}
.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0 8px;font-weight:500}

@keyframes modalIn{from{opacity:0;transform:translateY(16px) scale(.97)}}
@keyframes fadeIn{from{opacity:0;transform:translateY(-4px)}}
@media(max-width:560px){
  .topbar .pillbtn span{display:none}
}
</style>
</head>
<body>
<div class="app">

<?php admin_sidebar_render($user, 'audit.php', $cnt, true, true); ?>

<div class="main">
<header class="topbar">
    <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu" aria-expanded="false"><?= admin_sidebar_ico('menu') ?></button>
    <div class="grow"><?= h(date('l, F j, Y')) ?></div>
    <button class="pillbtn" id="sqlAll" type="button" aria-pressed="false" title="Show the SQL behind this page"><?= admin_sidebar_ico('database') ?><span>Show SQL</span></button>
</header>

<main class="content">
    <section class="page-head">
        <div>
            <h1>Audit Trail</h1>
            <p>Chronological log of system activity, security events, and recorded changes from <code>audit_log</code>.</p>
        </div>
        <div>
            <a class="btn" href="audit.php?export=csv"><?= au_ico('download') ?>Export CSV</a>
        </div>
    </section>

    <?php if ($dbErrors): ?>
        <div class="msg err" role="alert">
            <?= au_ico('alert-triangle') ?>
            <div>
                <strong>Could not load audit logs.</strong> Check database connectivity and that <code>audit_log</code> exists.<br>
                <small style="opacity:.85"><?= h($dbErrors[0]) ?></small>
            </div>
        </div>
    <?php endif; ?>

    <section class="kpis" aria-label="Audit trail summary">
        <div class="kpi">
            <span class="lbl">Total Logs</span>
            <span class="val"><?= (int)($kpis['total_logs'] ?? 0) ?></span>
        </div>
        <div class="kpi">
            <span class="lbl">Activity (24h)</span>
            <span class="val ok"><?= (int)($kpis['logs_24h'] ?? 0) ?></span>
        </div>
        <div class="kpi">
            <span class="lbl">Security Alerts</span>
            <span class="val bad"><?= (int)($kpis['security_alerts'] ?? 0) ?></span>
        </div>
        <div class="kpi">
            <span class="lbl">Modifications</span>
            <span class="val warn"><?= (int)($kpis['modifications'] ?? 0) ?></span>
        </div>
    </section>

    <section class="controls-bar">
        <div class="search-box">
            <?= au_ico('search') ?>
            <input type="text" id="searchInput" placeholder="Search actor, action, module, or remarks...">
        </div>
        <div class="filter-group">
            <select class="select-ctrl" id="filterSeverity" aria-label="Filter by severity">
                <option value="all">All Severities</option>
                <option value="alert">Security Alerts</option>
                <option value="info">Information</option>
                <option value="mod">Modifications</option>
            </select>
            <select class="select-ctrl" id="filterModule" aria-label="Filter by module">
                <option value="all">All Modules</option>
                <?php foreach (array_keys($modules) as $modName): ?>
                    <option value="<?= h($modName) ?>"><?= h($modName) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </section>

    <section class="host" id="auditHost">
        <div style="display:flex; justify-content:flex-end; margin-bottom:12px;">
            <?= sqlbtn() ?>
        </div>

        <div class="projects-table-container">
            <table class="projects-table" id="auditTable">
                <thead>
                    <tr>
                        <th>Timestamp</th>
                        <th>Actor</th>
                        <th>Action</th>
                        <th>Module</th>
                        <th>Details</th>
                        <th>IP Address</th>
                        <th style="text-align:right">Inspect</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$logs): ?>
                        <tr><td colspan="7"><div class="empty" style="border:none; background:transparent;">No audit logs found.</div></td></tr>
                    <?php endif; ?>
                    <?php foreach ($logs as $l):
                        [$sevBucket, $badgeCls, $icon, $severityLabel] = au_classify((string)($l['action'] ?? ''));
                        $isSystem = empty($l['actor_name']);
                        $actor = $isSystem ? 'System / Guest' : (string)$l['actor_name'];
                        $initials = $isSystem ? '?' : user_initials($actor);
                        $entity = (string)($l['entity_name'] ?? '');

                        $payload = json_encode([
                            'id'        => (int)($l['log_id'] ?? 0),
                            'timestamp' => dfmt($l['created_at'] ?? null),
                            'actor'     => $actor . (!empty($l['username']) ? ' (@' . $l['username'] . ')' : ''),
                            'role'      => (string)($l['role_name'] ?? 'N/A'),
                            'action'    => (string)($l['action'] ?? ''),
                            'module'    => $entity !== '' ? $entity : 'N/A',
                            'record_id' => isset($l['record_id']) && $l['record_id'] !== null ? (string)$l['record_id'] : 'N/A',
                            'remarks'   => (string)($l['remarks'] ?? 'No additional remarks.'),
                            'ip'        => (string)($l['ip_address'] ?? 'N/A'),
                            'severity'  => $severityLabel,
                            'bucket'    => $sevBucket,
                        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                    ?>
                    <tr class="log-row"
                        data-severity="<?= h($sevBucket) ?>"
                        data-module="<?= h($entity) ?>"
                        data-text="<?= h(strtolower($actor . ' ' . ($l['username'] ?? '') . ' ' . ($l['action'] ?? '') . ' ' . $entity . ' ' . ($l['remarks'] ?? ''))) ?>">
                        <td style="white-space:nowrap; font-weight:600; color:var(--muted);">
                            <?= h(dfmt($l['created_at'] ?? null)) ?>
                        </td>
                        <td>
                            <div class="tc-actor">
                                <div class="tc-avatar" style="background:<?= $isSystem ? 'var(--muted)' : 'var(--forest)' ?>;">
                                    <?= h($initials) ?>
                                </div>
                                <span><?= h($actor) ?></span>
                            </div>
                        </td>
                        <td>
                            <span class="pc-badge <?= h($badgeCls) ?>">
                                <?= au_ico($icon) ?> <?= h($l['action'] ?? '') ?>
                            </span>
                        </td>
                        <td style="font-family:monospace; font-size:.8rem; font-weight:600;">
                            <?= h($entity !== '' ? $entity : '—') ?>
                        </td>
                        <td style="max-width:260px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; font-size:.8rem; color:var(--muted);">
                            <?= h(($l['remarks'] ?? '') !== '' ? $l['remarks'] : '—') ?>
                        </td>
                        <td style="font-family:monospace; font-size:.75rem;">
                            <?= h(($l['ip_address'] ?? '') !== '' ? $l['ip_address'] : '—') ?>
                        </td>
                        <td style="text-align:right;">
                            <button type="button" class="btn-sm inspect-btn" data-event="<?= h($payload) ?>" title="Inspect Event">
                                <?= au_ico('eye') ?> View
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?= sqlbox('logs', 'kpis') ?>
    </section>

    <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
</main>
</div>
</div>

<!-- Event Detail Modal -->
<div class="modal-overlay" id="eventModal" role="dialog" aria-modal="true" aria-labelledby="modalHeading">
    <div class="modal-content">
        <div class="modal-header">
            <div class="modal-title">
                <h3 id="modalHeading">Event Details</h3>
                <p id="modal-severity">Severity Level</p>
            </div>
            <button type="button" class="modal-close" id="modalCloseBtn" aria-label="Close modal"><?= au_ico('x') ?></button>
        </div>
        <div class="modal-body">
            <div class="detail-row"><span>Log ID</span> <span id="modal-id">—</span></div>
            <div class="detail-row"><span>Timestamp</span> <span id="modal-timestamp">—</span></div>
            <div class="detail-row"><span>Actor</span> <span id="modal-actor">—</span></div>
            <div class="detail-row"><span>Role</span> <span id="modal-role">—</span></div>
            <div class="detail-row"><span>Action Executed</span> <span id="modal-action">—</span></div>
            <div class="detail-row"><span>Target Module</span> <span id="modal-module">—</span></div>
            <div class="detail-row"><span>Record ID</span> <span id="modal-record">—</span></div>
            <div class="detail-row"><span>IP Address</span> <span id="modal-ip">—</span></div>
            <div class="detail-row" style="flex-direction:column; gap:8px; align-items:flex-start; border:none; padding-top:16px;">
                <span>Metadata / Remarks</span>
                <div style="background:var(--paper); padding:12px; border-radius:8px; border:1px solid var(--line); width:100%; font-family:monospace; font-size:.8rem; white-space:pre-wrap; word-break:break-word;" id="modal-remarks">—</div>
            </div>
        </div>
    </div>
</div>

<script>
(() => {
  const modal = document.getElementById('eventModal');
  const closeBtn = document.getElementById('modalCloseBtn');

  function openModalFromButton(btn) {
    if (!modal || !btn || !btn.dataset.event) return;
    let data;
    try {
      data = JSON.parse(btn.dataset.event);
    } catch (e) {
      return;
    }

    document.getElementById('modal-id').textContent = data.id ?? '—';
    document.getElementById('modal-timestamp').textContent = data.timestamp ?? '—';
    document.getElementById('modal-actor').textContent = data.actor ?? '—';
    document.getElementById('modal-role').textContent = data.role ?? 'N/A';
    document.getElementById('modal-action').textContent = data.action ?? '—';
    document.getElementById('modal-module').textContent = data.module ?? 'N/A';
    document.getElementById('modal-record').textContent = data.record_id ?? 'N/A';
    document.getElementById('modal-ip').textContent = data.ip ?? 'N/A';
    document.getElementById('modal-remarks').textContent = data.remarks ?? 'No additional remarks.';

    const sevEl = document.getElementById('modal-severity');
    sevEl.textContent = data.severity ?? '';
    sevEl.style.color = data.bucket === 'alert'
      ? 'var(--err)'
      : (data.bucket === 'mod' ? 'var(--ok-ink)' : 'var(--muted)');

    modal.classList.add('show');
  }

  function closeModal() {
    if (modal) modal.classList.remove('show');
  }

  document.querySelectorAll('.inspect-btn').forEach(btn => {
    btn.addEventListener('click', () => openModalFromButton(btn));
  });
  if (closeBtn) closeBtn.addEventListener('click', closeModal);
  if (modal) {
    modal.addEventListener('click', e => {
      if (e.target === modal) closeModal();
    });
  }
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape') closeModal();
  });

  const searchInput = document.getElementById('searchInput');
  const sevSelect = document.getElementById('filterSeverity');
  const modSelect = document.getElementById('filterModule');
  const rows = document.querySelectorAll('.log-row');

  function filterTable() {
    const q = (searchInput ? searchInput.value : '').toLowerCase().trim();
    const sev = sevSelect ? sevSelect.value : 'all';
    const mod = modSelect ? modSelect.value : 'all';

    rows.forEach(row => {
      const matchesText = !q || (row.dataset.text || '').includes(q);
      const matchesSev = sev === 'all' || row.dataset.severity === sev;
      const matchesMod = mod === 'all' || row.dataset.module === mod;
      row.style.display = (matchesText && matchesSev && matchesMod) ? '' : 'none';
    });
  }

  if (searchInput) searchInput.addEventListener('input', filterTable);
  if (sevSelect) sevSelect.addEventListener('change', filterTable);
  if (modSelect) modSelect.addEventListener('change', filterTable);

  const sqlBtns = document.querySelectorAll('.sqlbtn');
  const allBtn = document.getElementById('sqlAll');
  if (allBtn) {
    const allSpan = allBtn.querySelector('span');
    function syncAllBtn() {
      const total = document.querySelectorAll('.host').length;
      const open = document.querySelectorAll('.host.sql-open').length;
      const all = total > 0 && open === total;
      allBtn.setAttribute('aria-pressed', all ? 'true' : 'false');
      if (allSpan) allSpan.textContent = all ? 'Hide SQL' : 'Show SQL';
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
      if (allSpan) allSpan.textContent = on ? 'Hide SQL' : 'Show SQL';
    });
  }
})();
</script>
</body>
</html>