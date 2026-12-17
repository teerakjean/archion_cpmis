<?php
/*
 * ARCHION admin equipment details (FR-03)
 * Read-focused drill-down for a single equipment record. Aggregates
 * maintenance history, project assignment, and the audit trail through live queries.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('Admin');
require_once __DIR__ . '/_sidebar.php';

/* ---- database connection ---- */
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

/* ---- helpers ---- */
if (!function_exists('h'))     { function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('nice'))  { function nice($s): string { return ucfirst(str_replace('_', ' ', (string)$s)); } }
if (!function_exists('dfmt'))  { function dfmt($d): string { return $d ? date('M j, Y', strtotime($d)) : '—'; } }
if (!function_exists('peso'))  { function peso($n): string { $n = (float)$n; return $n >= 1000000 ? '₱' . number_format($n / 1000000, 2) . 'M' : '₱' . number_format($n, 2); } }
if (!function_exists('ago')) {
    function ago($ts): string {
        if (!$ts) return '—';
        $d = time() - strtotime($ts);
        if ($d < 60) return 'just now';
        if ($d < 3600) return floor($d / 60) . ' min ago';
        if ($d < 86400) return floor($d / 3600) . ' h ago';
        return floor($d / 86400) . ' d ago';
    }
}
if (!function_exists('user_initials')) {
    function user_initials(string $name): string {
        $p = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY);
        if (!$p) return '?';
        $out = mb_substr($p[0], 0, 1);
        if (count($p) > 1) $out .= mb_substr(end($p), 0, 1);
        return mb_strtoupper($out);
    }
}
if (!function_exists('equipment_state')) {
    function equipment_state(string $avail): array {
        return match ($avail) {
            'under_maintenance' => ['needs_attention', 'warn', 'Under Maintenance'],
            'unavailable'       => ['needs_attention', 'bad',  'Unavailable'],
            'in_use'            => ['in_use',          'warn', 'In Use'],
            default             => ['available',       'ok',   'Available'],
        };
    }
}
if (!function_exists('maintenance_badge')) {
    function maintenance_badge(?string $status): array {
        return match ($status) {
            'completed'                                 => ['ok',   'Completed'],
            'in_progress', 'in progress', 'in-progress' => ['warn', 'In Progress'],
            'scheduled'                                 => ['',     'Scheduled'],
            'cancelled'                                 => ['bad',  'Cancelled'],
            default                                     => ['',     $status ? nice($status) : 'Logged'],
        };
    }
}

/* ------------------------------------------------------------------
 * Resolve the equipment ID.
 * ------------------------------------------------------------------ */
$eid = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$eid || $eid <= 0) { header('Location: equipment.php'); exit; }

/* ------------------------------------------------------------------
 * Queries
 * ------------------------------------------------------------------ */
$Q = [
    'equipment' => ['tables' => ['equipment', 'categories', 'equipment_allocations', 'projects'], 'sql' => trim(<<<SQL
SELECT e.*,
       e.equipment_code AS asset_code,
       c.name AS category_name,
       ea.id AS allocation_id,
       ea.quantity AS allocated_qty,
       ea.allocated_at,
       p.id AS project_id,
       p.project_name,
       p.status AS project_status,
       p.end_date AS project_target,
       p.location AS project_location
FROM equipment e
LEFT JOIN categories c ON c.id = e.category_id
LEFT JOIN equipment_allocations ea
       ON ea.equipment_id = e.id AND ea.status = 'allocated'
LEFT JOIN projects p ON p.id = ea.project_id
WHERE e.id = {$eid}
LIMIT 1
SQL)],

    'maintenance' => ['tables' => ['equipment_maintenance', 'users'], 'sql' => trim(<<<SQL
SELECT em.id AS maintenance_id,
       em.maintenance_date,
       em.maintenance_type,
       em.description,
       em.cost,
       em.quantity,
       em.next_due_date,
       em.status,
       em.created_at,
       u.full_name AS performed_by
FROM equipment_maintenance em
LEFT JOIN users u ON u.id = em.recorded_by
WHERE em.equipment_id = {$eid}
ORDER BY COALESCE(em.maintenance_date, em.created_at) DESC
LIMIT 20
SQL)],

    'audit' => ['tables' => ['audit_log', 'users'], 'sql' => trim(<<<SQL
SELECT a.action, a.entity_name, a.remarks, a.created_at, u.full_name
FROM audit_log a
LEFT JOIN users u ON u.id = a.user_id
WHERE a.entity_name = 'equipment' AND a.record_id = {$eid}
ORDER BY a.id DESC
LIMIT 10
SQL)],
];

$dbErrors = [];
function run(string $sql): array {
    global $dbErrors;
    if (trim($sql) === '') return [];
    try { return db()->query($sql)->fetchAll(); }
    catch (Throwable $e) { $dbErrors[] = $e->getMessage(); return []; }
}
function q(string $key): array  { global $Q; return run($Q[$key]['sql']); }
function q1(string $key): array { return q($key)[0] ?? []; }

/* ---- UI pieces ---- */
function sqlbtn(): string {
    return '<button class="sqlbtn" type="button" aria-expanded="false" title="Show the SQL behind this section">' . ico('code') . 'SQL</button>';
}
function sqlbox(string ...$keys): string {
    global $Q;
    $o = '<div class="sql">';
    foreach ($keys as $k) {
        $t = $Q[$k]['tables'];
        $o .= '<div class="sql-src">' . ico('database') . ' Reads ' . ($t ? implode(' ', array_map(fn($x) => '<code>' . h($x) . '</code>', $t)) : 'server info') . '</div><pre>' . h($Q[$k]['sql']) . '</pre>';
    }
    return $o . '</div>';
}
function ico(string $n): string {
    static $p = [
        'dashboard'  => '<rect x="3" y="3" width="7" height="9"/><rect x="14" y="3" width="7" height="5"/><rect x="14" y="12" width="7" height="9"/><rect x="3" y="16" width="7" height="5"/>',
        'projects'   => '<path d="M3 21h18M5 21V7l7-4 7 4v14M9 9h1M14 9h1M9 13h1M14 13h1M9 17h6"/>',
        'workers'    => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
        'materials'  => '<path d="M21 8l-9-5-9 5v8l9 5 9-5z"/><path d="M3 8l9 5 9-5M12 13v8"/>',
        'equipment'  => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9L7 7M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1"/>',
        'schedule'   => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'progress'   => '<path d="M3 17l6-6 4 4 8-8M15 7h6v6"/>',
        'requests'   => '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2M9 12h6M9 16h4"/>',
        'expenses'   => '<path d="M3 7a2 2 0 0 1 2-2h14v4M3 7v12a2 2 0 0 0 2 2h16V9H5a2 2 0 0 1-2-2zM16 15h2"/>',
        'reports'    => '<path d="M3 3v18h18M8 17V9M13 17V5M18 17v-6"/>',
        'users'      => '<circle cx="12" cy="8" r="4"/><path d="M4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1"/>',
        'audit'      => '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/>',
        'mail'       => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
        'logout'     => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
        'menu'       => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'code'       => '<path d="M16 18l6-6-6-6M8 6l-6 6 6 6"/>',
        'database'   => '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>',
        'plus'       => '<path d="M12 5v14M5 12h14"/>',
        'warning'    => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01"/>',
        'arrow-left' => '<path d="M19 12H5M12 19l-7-7 7-7"/>',
        'arrow-right'=> '<path d="M5 12h14M12 5l7 7-7 7"/>',
        'print'      => '<path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2M6 14h12v8H6z"/>',
        'edit'       => '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4z"/>',
        'clock'      => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
        'check'      => '<path d="M20 6L9 17l-5-5"/>',
        'calendar'   => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'location'   => '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>',
        'wrench'     => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
        'link'       => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
        'tag'        => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.83z"/><line x1="7" y1="7" x2="7.01" y2="7"/>',
        'clipboard'  => '<path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1"/>',
        'peso'       => '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 12h.01M18 12h.01"/>',
        'history'    => '<path d="M3 12a9 9 0 1 0 9-9 9 9 0 0 0-6.36 2.64L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l4 2"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
}

/* ------------------------------------------------------------------
 * Fetch data & 404 handling
 * ------------------------------------------------------------------ */
$equipment = q1('equipment');
if (!$equipment) {
    http_response_code(404);
    $userName = $user['name'] ?? 'Admin';
    $year     = date('Y');
    ?>
    <!DOCTYPE html>
    <html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Equipment not found | ARCHION</title>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
    :root{--lime:#C6E86B;--forest:#0F2019;--ink:#111;--paper:#F6F6F4;--line:#e6e6e2;--muted:#5d6560;--font:'Manrope',system-ui,sans-serif}
    *{margin:0;padding:0;box-sizing:border-box}
    body{font-family:var(--font);background:var(--paper);color:var(--ink);line-height:1.55;min-height:100vh;display:grid;place-items:center;padding:24px}
    .box{max-width:520px;text-align:center;background:#fff;border:1px solid var(--line);border-radius:20px;padding:48px 32px;box-shadow:0 12px 30px rgba(0,0,0,.06)}
    .box h1{font-size:1.8rem;letter-spacing:-.03em;margin-bottom:8px}
    .box p{color:var(--muted);margin-bottom:24px;font-size:.95rem}
    .btn{display:inline-flex;align-items:center;gap:8px;background:var(--lime);color:var(--ink);font-weight:800;font-size:.9rem;padding:11px 20px;border-radius:10px;text-decoration:none;border:none;cursor:pointer}
    .btn:hover{filter:brightness(.95)}
    .btn svg{width:16px;height:16px}
    </style></head><body>
    <div class="box">
      <div style="font-size:3rem;line-height:1;margin-bottom:12px">⚙️</div>
      <h1>Equipment not found</h1>
      <p>This equipment record may have been removed or the link is incorrect.</p>
      <a href="equipment.php" class="btn"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>Back to equipment</a>
    </div>
    </body></html>
    <?php
    exit;
}

$maintenance = q('maintenance');
$audit       = q('audit');

/* ---- derived values ---- */
$avail = $equipment['availability_status'];
[$statusKey, $badgeCls, $statusLabel] = equipment_state($avail);

$availCls = match ($avail) {
    'available'         => 'ok',
    'in_use'            => 'warn',
    'under_maintenance' => 'warn',
    default             => 'bad',
};

$daysOwned = null;
if (!empty($equipment['created_at'])) {
    $daysOwned = (int)floor((time() - strtotime($equipment['created_at'])) / 86400);
}

$lastServiced = null;
$maintenanceCost = 0.0;
foreach ($maintenance as $m) {
    if (!empty($m['cost'])) $maintenanceCost += (float)$m['cost'];
    if (($m['status'] ?? '') === 'completed' && !empty($m['maintenance_date'])) {
        if ($lastServiced === null || $m['maintenance_date'] > $lastServiced) {
            $lastServiced = $m['maintenance_date'];
        }
    }
}

$userName = $user['name'] ?? 'Admin';
$initials = user_initials($userName);
$year     = date('Y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title><?= h($equipment['equipment_name']) ?> | ARCHION</title>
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
button{font-family:inherit;cursor:pointer}
svg{display:block}
:focus-visible{outline:3px solid var(--lime-d);outline-offset:2px}
h1,h2,h3{letter-spacing:-.03em;line-height:1.15}

::-webkit-scrollbar{width:8px;height:8px}
::-webkit-scrollbar-track{background:transparent}
::-webkit-scrollbar-thumb{background:#d1d5db;border-radius:4px}
::-webkit-scrollbar-thumb:hover{background:#9ca3af}
.side::-webkit-scrollbar-thumb{background:rgba(255,255,255,.2)}

.logo{display:inline-flex;align-items:center;gap:10px;font-weight:800;font-size:1.25rem;letter-spacing:-.02em;color:#fff}
.logo b{width:30px;height:30px;background:var(--lime);color:var(--forest);display:grid;place-items:center;font-size:1rem;clip-path:polygon(0 0,100% 0,100% 100%,0 100%,0 30%,35% 0)}

.app{display:grid;grid-template-columns:268px minmax(0,1fr);min-height:100vh}
.side{position:sticky;top:0;height:100vh;height:100dvh;overflow-y:auto;background:var(--forest);color:#cfd8d2;padding:26px 16px 18px;display:flex;flex-direction:column;gap:22px;isolation:isolate}
.side .shape{position:absolute;z-index:-1;background:rgba(198,232,107,.07);transform:skewX(-35deg);right:-60px;bottom:22%;width:200px;height:90px;pointer-events:none}
.side .logo{padding:0 8px}
.nav-group h3{font-size:.72rem;font-weight:700;color:#8fa096;padding:0 12px 6px}
.nav-item{display:flex;align-items:center;gap:12px;padding:9px 12px;border-radius:8px;font-size:.88rem;font-weight:600;color:#cfd8d2;transition:all .2s}
.nav-item svg{width:18px;height:18px;flex:none}
a.nav-item:hover{background:rgba(255,255,255,.07);color:#fff;transform:translateX(2px)}
.nav-item.on{background:var(--lime);color:var(--forest);box-shadow:0 4px 12px rgba(198,232,107,.2)}
.nav-item.soon{opacity:.55;cursor:default}
.nav-item .bd{margin-left:auto;background:var(--lime);color:var(--forest);font-size:.7rem;font-weight:800;border-radius:999px;padding:1px 8px}
.nav-item.on .bd{background:var(--forest);color:var(--lime)}
.side-foot{margin-top:auto;border-top:1px solid rgba(255,255,255,.1);padding-top:16px;display:grid;gap:10px}
.who{display:flex;align-items:center;gap:10px;padding:0 4px;min-width:0}
.who strong{display:block;font-size:.86rem;color:#fff;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.who small{color:#8fa096;font-size:.74rem}
.avatar{width:38px;height:38px;border-radius:50%;background:var(--lime);color:var(--forest);display:grid;place-items:center;font-weight:800;font-size:.82rem;flex:none}
.scrim{display:none}
.btn{display:inline-flex;align-items:center;gap:8px;background:var(--lime);color:var(--ink);font-weight:700;font-size:.85rem;padding:10px 16px;border-radius:8px;transition:all .2s;border:none}
.btn:hover{background:var(--lime-d);box-shadow:0 4px 12px rgba(198,232,107,.3)}
.btn svg{width:16px;height:16px}
.btn.ghost{background:transparent;color:#cfd8d2;border:1px solid rgba(255,255,255,.18);box-shadow:none}
.btn.ghost:hover{background:rgba(255,255,255,.07)}
.btn.outline{background:#fff;color:var(--ink);border:1px solid var(--line)}
.btn.outline:hover{background:var(--paper);box-shadow:var(--shadow-sm)}
.btn.small{padding:8px 12px;font-size:.8rem}

.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .crumb{flex:1;min-width:0;display:flex;align-items:center;gap:8px;font-size:.85rem;font-weight:600;color:var(--muted);overflow:hidden}
.topbar .crumb a{color:var(--muted);white-space:nowrap}
.topbar .crumb a:hover{color:var(--ink)}
.topbar .crumb span.sep{opacity:.5}
.topbar .crumb strong{color:var(--ink);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:700}
.pillbtn{display:inline-flex;align-items:center;gap:8px;border:1px solid #dcdcd8;background:#fff;color:var(--ink);font-weight:700;font-size:.82rem;border-radius:8px;padding:9px 14px;transition:all .2s;box-shadow:var(--shadow-sm)}
.pillbtn:hover{background:var(--paper);box-shadow:var(--shadow-md)}
.pillbtn svg{width:16px;height:16px}
.pillbtn[aria-pressed=true]{background:var(--forest);color:var(--lime);border-color:var(--forest)}

.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}

/* ---- Hero ---- */
.hero{position:relative;background:#fff;border:1px solid var(--line);border-radius:20px;overflow:hidden;box-shadow:var(--shadow-sm)}
.hero-stripe{height:6px;width:100%}
.hero-stripe.available{background:var(--lime-d)}
.hero-stripe.in_use{background:var(--warn)}
.hero-stripe.needs_attention{background:var(--err)}
.hero-body{padding:clamp(20px,3vw,30px);display:flex;flex-direction:column;gap:16px}
.hero-head{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap}
.hero-head h1{font-size:clamp(1.6rem,3vw,2.3rem);font-weight:800;line-height:1.15;display:flex;align-items:center;gap:16px;flex-wrap:wrap}
.hero-meta{display:flex;flex-wrap:wrap;gap:8px 22px;font-size:.86rem;color:var(--muted);font-weight:500;align-items:center;margin-top:14px}
.hero-meta svg{width:14px;height:14px;vertical-align:-2px;margin-right:4px;color:var(--muted)}
.hero-actions{display:flex;gap:8px;flex-wrap:wrap}
.badge{display:inline-flex;align-items:center;gap:6px;padding:4px 12px;border-radius:999px;font-size:.74rem;font-weight:800;letter-spacing:.02em;background:var(--grey);color:var(--muted);white-space:nowrap}
.badge.ok{background:var(--ok-bg);color:var(--ok-ink)}
.badge.warn{background:var(--warn-bg);color:var(--warn)}
.badge.bad{background:var(--err-bg);color:var(--err)}

.equipment-avatar-lg{
    width:64px;height:64px;border-radius:16px;
    background:var(--forest);color:var(--lime);
    display:grid;place-items:center;flex:none;
    box-shadow:0 4px 12px rgba(15,32,25,.15);
}
.equipment-avatar-lg svg{width:30px;height:30px}

.asset-badge{
    font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
    background:var(--forest);color:var(--lime);
    padding:2px 8px;border-radius:4px;
    font-size:.75rem;font-weight:700;letter-spacing:.02em;
}

/* ---- KPI strip ---- */
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,190px),1fr));gap:16px}
.kpi{background:#fff;border:1px solid var(--line);border-radius:16px;padding:20px;display:flex;flex-direction:column;gap:6px;box-shadow:var(--shadow-sm);transition:transform .2s,box-shadow .2s}
.kpi:hover{transform:translateY(-2px);box-shadow:var(--shadow-md)}
.kpi .lbl{font-size:.78rem;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.04em;display:flex;align-items:center;gap:6px}
.kpi .lbl svg{width:14px;height:14px}
.kpi .val{font-size:clamp(1.6rem,2.8vw,2.1rem);font-weight:800;letter-spacing:-.03em;line-height:1.15}
.kpi .val.ok{color:var(--ok-ink)}
.kpi .val.warn{color:var(--warn)}
.kpi .val.bad{color:var(--err)}
.kpi .val.muted{color:var(--muted)}
.kpi .val a{color:var(--forest);text-decoration:underline;text-decoration-color:var(--line);font-size:1rem;font-weight:700;letter-spacing:0}
.kpi .val a:hover{text-decoration-color:var(--ink)}
.kpi .foot{font-size:.78rem;color:var(--muted);font-weight:500}

/* ---- Cards / sections ---- */
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-sm);transition:box-shadow .2s}
.card:hover{box-shadow:var(--shadow-md)}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:16px}
.card-head h2{font-size:1.1rem;font-weight:800}
.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}
.head-r{display:flex;align-items:center;gap:8px;flex:none;flex-wrap:wrap}

/* ---- Layout grids ---- */
.split{display:grid;grid-template-columns:minmax(0,1.15fr) minmax(0,1fr);gap:20px}
@media(max-width:1050px){.split{grid-template-columns:minmax(0,1fr)}}

/* ---- rows / items ---- */
.rows{display:grid;gap:14px}
.row{display:flex;align-items:flex-start;gap:12px;min-width:0;padding:10px 0;border-bottom:1px dashed var(--line)}
.row:last-child{border-bottom:none}
.row .t{flex:1;min-width:0}
.row .t strong{display:block;font-size:.9rem;font-weight:700;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.row .t small{display:block;color:var(--muted);font-size:.76rem;margin-top:2px;line-height:1.4}
.row .t small b{color:var(--ink);font-weight:700}
.chip{display:inline-block;padding:2px 9px;border-radius:999px;font-size:.7rem;font-weight:800;background:var(--grey);color:var(--muted);flex:none;white-space:nowrap;letter-spacing:.02em}
.chip.ok{background:var(--ok-bg);color:var(--ok-ink)}
.chip.warn{background:var(--warn-bg);color:var(--warn)}
.chip.bad{background:var(--err-bg);color:var(--err)}
.chip.dark{background:var(--forest);color:var(--lime)}
.empty{color:var(--muted);font-size:.86rem;padding:22px;border:1px dashed #cfcfca;border-radius:12px;text-align:center;background:var(--paper)}
.empty a{color:var(--forest);text-decoration:underline;text-decoration-color:var(--line);font-weight:700}

.txn-icon{
    width:36px;height:36px;border-radius:10px;
    display:grid;place-items:center;flex:none;
    background:var(--paper);border:1px solid var(--line);color:var(--muted);
}
.txn-icon svg{width:16px;height:16px}
.txn-icon.ok{background:var(--ok-bg);color:var(--ok-ink);border-color:var(--lime-d)}
.txn-icon.warn{background:var(--warn-bg);color:var(--warn);border-color:#f4dfa7}
.txn-icon.bad{background:var(--err-bg);color:var(--err);border-color:var(--err-border)}

/* ---- kv grid ---- */
.kv{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:14px}
.kv .item{display:flex;flex-direction:column;gap:2px}
.kv .item span{font-size:.72rem;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.03em}
.kv .item b{font-size:.92rem;font-weight:700;color:var(--ink)}
.kv .item b .asset-badge{font-size:.75rem}

/* ---- project block ---- */
.project-block{display:flex;flex-direction:column;gap:12px}
.project-head{display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap}
.project-title{font-size:1.05rem;font-weight:800;color:var(--ink)}
.project-title a:hover{text-decoration:underline}
.project-meta{display:flex;flex-wrap:wrap;gap:6px 18px;font-size:.82rem;color:var(--muted);font-weight:500}
.project-meta svg{width:13px;height:13px;vertical-align:-2px;margin-right:4px;color:var(--muted)}

/* ---- sql panel ---- */
.sqlbtn{display:inline-flex;align-items:center;gap:6px;border:1px solid #dcdcd8;background:#fff;color:var(--muted);font-size:.72rem;font-weight:800;border-radius:6px;padding:5px 10px;transition:all .2s}
.sqlbtn svg{width:13px;height:13px}
.sqlbtn:hover,.sqlbtn[aria-expanded=true]{background:var(--forest);color:var(--lime);border-color:var(--forest);box-shadow:0 2px 8px rgba(15,32,25,.2)}
.sql{display:none;margin-top:16px;background:var(--forest);border-radius:10px;padding:14px;color:#dfe6e1;box-shadow:inset 0 2px 10px rgba(0,0,0,.2)}
.host.sql-open>.sql{display:block;animation:fadeIn .3s ease}
.sql-src{display:flex;flex-wrap:wrap;align-items:center;gap:6px;font-size:.72rem;font-weight:700;color:#8fa096;margin-bottom:8px}
.sql-src svg{width:13px;height:13px}
.sql-src code{background:rgba(198,232,107,.14);color:var(--lime);padding:1px 7px;border-radius:999px;font-weight:700}
.sql pre{font:500 .76rem/1.6 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;white-space:pre-wrap;word-break:break-word;color:#e8efe9}
.sql pre+.sql-src{margin-top:14px;padding-top:12px;border-top:1px solid rgba(255,255,255,.1)}

/* ---- misc ---- */
.msg{display:flex;align-items:flex-start;gap:12px;padding:14px 18px;font-size:.88rem;border-left:4px solid;border-radius:6px;box-shadow:var(--shadow-sm);background:#fff}
.msg svg{width:18px;height:18px;flex:none;margin-top:2px}
.msg.err{color:var(--err);border-color:var(--err);background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err)}
.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0 8px;font-weight:500}

@media(prefers-reduced-motion:no-preference){
  .kpi,.card{animation:up .35s both}
  @keyframes up{from{opacity:0;transform:translateY(8px)}}
  @keyframes fadeIn{from{opacity:0;transform:translateY(-5px)}}
}
@media(max-width:980px){
  .app{grid-template-columns:minmax(0,1fr)}
  .side{position:fixed;z-index:60;left:0;top:0;bottom:0;width:min(290px,86vw);transform:translateX(-102%)}
  .side.open{transform:none;box-shadow:0 0 60px rgba(0,0,0,.4)}
  .scrim.on{display:block;position:fixed;inset:0;z-index:50;background:rgba(15,32,25,.55);backdrop-filter:blur(2px)}
  .iconbtn{display:inline-flex}
}
@media(max-width:560px){
  .card{padding:18px}
  .topbar .pillbtn span{display:none}
}
.iconbtn{display:none;align-items:center;justify-content:center;border:1px solid #dcdcd8;background:#fff;color:var(--ink);border-radius:8px;padding:9px;box-shadow:var(--shadow-sm)}
.iconbtn svg{width:16px;height:16px}
@media print{
  *{-webkit-print-color-adjust:exact;print-color-adjust:exact;animation:none!important}
  body{background:#fff}
  .side,.topbar,.scrim,.sqlbtn,.sql,.hero-actions,.iconbtn{display:none!important}
  .app{display:block}
  .content{padding:0;max-width:none}
  .card,.kpi,.hero{box-shadow:none;break-inside:avoid}
}
</style>
</head>
<body>
<div class="app">

<?php admin_sidebar_render($user, 'equipment.php'); ?>

<div class="main">
<header class="topbar">
    <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu" aria-expanded="false"><?= ico('menu') ?></button>
    <div class="crumb">
        <a href="equipment.php">Equipment</a>
        <span class="sep">/</span>
        <strong><?= h($equipment['equipment_name']) ?></strong>
    </div>
    <button class="pillbtn" id="printBtn" type="button" title="Print this record"><?= ico('print') ?><span>Print</span></button>
    <button class="pillbtn" id="sqlAll" type="button" aria-pressed="false" title="Show the SQL behind every section"><?= ico('code') ?><span>Show SQL</span></button>
</header>

<main class="content">

    <?php if ($dbErrors): ?>
        <div class="msg err" role="alert">
            <?= ico('warning') ?>
            <div>
                <strong>Some sections could not load.</strong> Check database connectivity.<br>
                <small style="opacity:.8"><?= h($dbErrors[0]) ?></small>
            </div>
        </div>
    <?php endif; ?>

    <!-- ---------- HERO ---------- -->
    <section class="hero" aria-labelledby="equipmentTitle">
        <div class="hero-stripe <?= h($statusKey) ?>"></div>
        <div class="hero-body">
            <div class="hero-head">
                <div style="min-width:0">
                    <h1 id="equipmentTitle">
                        <div class="equipment-avatar-lg"><?= ico('equipment') ?></div>
                        <?= h($equipment['equipment_name']) ?>
                    </h1>
                    <div class="hero-meta">
                        <span><code class="asset-badge"><?= h($equipment['asset_code'] ?: 'NO-CODE') ?></code></span>
                        <?php if (!empty($equipment['category_name'])): ?>
                            <span><?= ico('tag') ?> <?= h($equipment['category_name']) ?></span>
                        <?php endif; ?>
                        <span><?= ico('location') ?> <?= !empty($equipment['project_location']) ? h($equipment['project_location']) : '<span style="font-style:italic;opacity:.7">No site location set</span>' ?></span>
                        <span><?= ico('calendar') ?>Added <?= h(dfmt($equipment['created_at'] ?? null)) ?></span>
                        <span class="badge <?= $badgeCls ?>"><?= h($statusLabel) ?></span>
                    </div>
                </div>
                <div class="hero-actions">
                    <a class="btn outline small" href="equipment_edit.php?id=<?= $eid ?>"><?= ico('edit') ?>Edit Equipment</a>
                    <a class="btn outline small" href="equipment.php"><?= ico('arrow-left') ?>All equipment</a>
                </div>
            </div>
        </div>
    </section>

    <!-- ---------- KPI strip ---------- -->
    <section class="kpis" aria-label="Key equipment figures">
        <article class="kpi">
            <span class="lbl"><?= ico('check') ?>Available Units</span>
            <span class="val <?= $availCls ?>"><?= (int)$equipment['available_quantity'] ?> <span style="font-size:1rem;font-weight:600;color:var(--muted)">/ <?= (int)$equipment['total_quantity'] ?></span></span>
            <span class="foot"><?= (int)$equipment['allocated_quantity'] ?> allocated · <?= (int)$equipment['maintenance_quantity'] ?> in maintenance</span>
        </article>
        <article class="kpi">
            <span class="lbl"><?= ico('equipment') ?>Availability</span>
            <span class="val <?= $availCls ?>"><?= h(nice($avail)) ?></span>
            <span class="foot"><?= (int)$equipment['unavailable_quantity'] ?> unavailable unit(s)</span>
        </article>
        <article class="kpi">
            <span class="lbl"><?= ico('projects') ?>Assigned Project</span>
            <?php if ($equipment['project_name']): ?>
                <span class="val"><a href="project_details.php?id=<?= (int)$equipment['project_id'] ?>"><?= h($equipment['project_name']) ?></a></span>
                <span class="foot"><?= (int)$equipment['allocated_qty'] ?> unit(s) allocated · <?= h(nice($equipment['project_status'] ?? '')) ?></span>
            <?php else: ?>
                <span class="val muted">Unassigned</span>
                <span class="foot"><a href="equipment_assign.php?id=<?= $eid ?>" style="color:var(--forest);text-decoration:underline">Assign now &rarr;</a></span>
            <?php endif; ?>
        </article>
        <article class="kpi">
            <span class="lbl"><?= ico('clock') ?>Days Owned</span>
            <span class="val"><?= $daysOwned !== null ? $daysOwned . ' <span style="font-size:1rem;font-weight:600;color:var(--muted)">days</span>' : '—' ?></span>
            <span class="foot"><?= $lastServiced ? 'Last serviced ' . h(ago($lastServiced)) : 'No completed service yet' ?></span>
        </article>
    </section>

    <!-- ---------- Details + Project ---------- -->
    <div class="split">
        <section class="card host" aria-labelledby="ovTitle">
            <div class="card-head">
                <div><h2 id="ovTitle">Equipment Information</h2><p>Stock quantities, category, and record metadata</p></div>
                <div class="head-r"><?= sqlbtn() ?></div>
            </div>

            <div class="kv" style="margin-top:20px">
                <div class="item"><span>Equipment Name</span><b><?= h($equipment['equipment_name']) ?></b></div>
                <div class="item"><span>Equipment Code</span><b><code class="asset-badge"><?= h($equipment['asset_code'] ?: '—') ?></code></b></div>
                <div class="item"><span>Category</span><b><?= h($equipment['category_name'] ?: '—') ?></b></div>
                <div class="item"><span>Availability</span><b><?= h(nice($avail)) ?></b></div>
                <div class="item"><span>Total / Available</span><b><?= (int)$equipment['total_quantity'] ?> total / <?= (int)$equipment['available_quantity'] ?> avail</b></div>
                <div class="item"><span>Allocated / Maint.</span><b><?= (int)$equipment['allocated_quantity'] ?> alloc / <?= (int)$equipment['maintenance_quantity'] ?> maint</b></div>
                <div class="item"><span>Date Added</span><b><?= h(dfmt($equipment['created_at'] ?? null)) ?></b></div>
                <div class="item"><span>Last Updated</span><b><?= h(ago($equipment['updated_at'] ?? null)) ?></b></div>
            </div>
            <?= sqlbox('equipment') ?>
        </section>

        <section class="card" aria-labelledby="prjTitle">
            <div class="card-head">
                <div><h2 id="prjTitle">Assigned Project</h2><p>Active allocation from equipment_allocations</p></div>
                <div class="head-r"><span class="chip <?= $equipment['project_name'] ? 'dark' : '' ?>"><?= $equipment['project_name'] ? 'Active' : 'None' ?></span></div>
            </div>

            <?php if ($equipment['project_name']): ?>
                <div class="project-block">
                    <div class="project-head">
                        <div class="project-title">
                            <a href="project_details.php?id=<?= (int)$equipment['project_id'] ?>"><?= h($equipment['project_name']) ?></a>
                        </div>
                        <?php
                            $pstat = $equipment['project_status'] ?? '';
                            $pcls  = $pstat === 'ongoing' ? 'ok' : ($pstat === 'on_hold' ? 'warn' : '');
                        ?>
                        <span class="chip <?= $pcls ?>"><?= h(nice($pstat)) ?></span>
                    </div>
                    <div class="project-meta">
                        <span><?= ico('equipment') ?><strong><?= (int)$equipment['allocated_qty'] ?></strong> unit(s) allocated</span>
                        <span><?= ico('calendar') ?>Target <?= h(dfmt($equipment['project_target'] ?? null)) ?></span>
                        <?php if (!empty($equipment['project_location'])): ?>
                            <span><?= ico('location') ?><?= h($equipment['project_location']) ?></span>
                        <?php endif; ?>
                    </div>
                    <a href="project_details.php?id=<?= (int)$equipment['project_id'] ?>" class="btn outline small" style="align-self:flex-start;margin-top:4px;">
                        <?= ico('arrow-right') ?>Open project
                    </a>
                </div>
            <?php else: ?>
                <div class="empty">
                    Not currently allocated to any project.
                    <a href="equipment_assign.php?id=<?= $eid ?>">Assign now</a>.
                </div>
            <?php endif; ?>
        </section>
    </div>

    <!-- ---------- Maintenance History ---------- -->
    <section class="card host" aria-labelledby="maintTitle">
        <div class="card-head">
            <div><h2 id="maintTitle">Maintenance History</h2><p>Service visits, repairs, and inspections</p></div>
            <div class="head-r">
                <?php if ($maintenance): ?>
                    <span class="chip dark"><?= count($maintenance) ?> record<?= count($maintenance) === 1 ? '' : 's' ?></span>
                    <?php if ($maintenanceCost > 0): ?>
                        <span class="chip"><?= h(peso($maintenanceCost)) ?> total</span>
                    <?php endif; ?>
                <?php endif; ?>
                <a href="equipment_maintenance.php?id=<?= $eid ?>" class="sqlbtn" style="text-decoration:none;background:var(--lime);color:var(--ink);border-color:var(--lime);" title="Log a maintenance visit">
                    <?= ico('plus') ?>Log Maintenance
                </a>
                <?= sqlbtn() ?>
            </div>
        </div>

        <?php if (!$maintenance): ?>
            <div class="empty">
                No maintenance recorded yet for this equipment.
                <a href="equipment_maintenance.php?id=<?= $eid ?>">Log the first visit</a>.
            </div>
        <?php else: ?>
            <div class="rows">
            <?php foreach ($maintenance as $m):
                [$mCls, $mLabel] = maintenance_badge($m['status'] ?? null);
                $mDate = $m['maintenance_date'] ?? null;
                $mCost = $m['cost'] ?? null;
                $mType = $m['maintenance_type'] ?? '';
                $mTypeLower = strtolower($mType);
                $mIcon = str_contains($mTypeLower, 'repair') ? 'wrench' : (str_contains($mTypeLower, 'inspect') ? 'clipboard' : 'check');
            ?>
                <div class="row">
                    <div class="txn-icon <?= $mCls ?>"><?= ico($mIcon) ?></div>
                    <div class="t">
                        <strong><?= h($m['description'] ?: nice($mType ?: 'Maintenance')) ?></strong>
                        <small>
                            <?= h(nice($mType ?: 'maintenance')) ?>
                            · <b><?= (int)($m['quantity'] ?? 1) ?></b> unit(s)
                            <?= !empty($m['performed_by']) ? ' · by <b>' . h($m['performed_by']) . '</b>' : '' ?>
                            <?= $mDate ? ' · ' . h(dfmt($mDate)) : '' ?>
                            <?= !empty($m['next_due_date']) ? ' · next due ' . h(dfmt($m['next_due_date'])) : '' ?>
                            <?= $mCost !== null && (float)$mCost > 0 ? ' · <b>' . h(peso($mCost)) . '</b>' : '' ?>
                        </small>
                    </div>
                    <span class="chip <?= $mCls ?>"><?= h($mLabel) ?></span>
                </div>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?= sqlbox('maintenance') ?>
    </section>

    <!-- ---------- Recent Activity ---------- -->
    <section class="card host" aria-labelledby="aTitle">
        <div class="card-head">
            <div><h2 id="aTitle">Recent Activity</h2><p>Audit trail entries for this equipment</p></div>
            <div class="head-r"><?= sqlbtn() ?></div>
        </div>
        <div class="rows">
        <?php if (!$audit): ?>
            <div class="empty">No activity recorded yet. Changes and maintenance actions will appear here.</div>
        <?php endif; ?>
        <?php foreach ($audit as $a):
            $bad = stripos($a['action'], 'archive') !== false || stripos($a['action'], 'delete') !== false;
        ?>
            <div class="row">
                <div class="txn-icon <?= $bad ? 'bad' : '' ?>"><?= ico('history') ?></div>
                <div class="t">
                    <strong><?= h($a['full_name'] ?? 'System') ?> · <?= h($a['action']) ?></strong>
                    <small><?= $a['remarks'] ? h($a['remarks']) : 'No additional detail' ?></small>
                </div>
                <span class="chip <?= $bad ? 'bad' : '' ?>"><?= h(ago($a['created_at'])) ?></span>
            </div>
        <?php endforeach; ?>
        </div>
        <?= sqlbox('audit') ?>
    </section>

    <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
</main>
</div>
</div>

<script>
(() => {
  const $ = s => document.querySelector(s);
  const side = $('#side'), scrim = $('#scrim'), menu = $('#menuBtn');
  if (side && scrim && menu) {
    const nav = o => { side.classList.toggle('open', o); scrim.classList.toggle('on', o); menu.setAttribute('aria-expanded', o); };
    menu.addEventListener('click', () => nav(!side.classList.contains('open')));
    scrim.addEventListener('click', () => nav(false));
    document.addEventListener('keydown', e => { if (e.key === 'Escape') nav(false); });
  }

  const printBtn = $('#printBtn');
  if (printBtn) printBtn.addEventListener('click', () => window.print());

  const sqlBtns = document.querySelectorAll('.sqlbtn');
  const allBtn  = $('#sqlAll');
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