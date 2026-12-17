<?php
/*
 * ARCHION admin equipment maintenance (FR-03)
 * Log service visits, repairs, and inspections against a single piece of equipment.
 * Optionally updates the equipment's condition and availability when a record is completed.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('Admin');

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
if (!function_exists('maintenance_badge')) {
    function maintenance_badge(?string $status): array {
        return match ($status) {
            'completed'                  => ['ok',   'Completed'],
            'in_progress', 'in progress' => ['warn', 'In Progress'],
            'scheduled'                  => ['',     'Scheduled'],
            'cancelled'                  => ['bad',  'Cancelled'],
            default                      => ['',     $status ? nice($status) : 'Logged'],
        };
    }
}

/* ------------------------------------------------------------------
 * Resolve the equipment ID.
 * ------------------------------------------------------------------ */
$eid = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$eid || $eid <= 0) { header('Location: equipment.php'); exit; }

$dbErrors = [];

/* ---- fetch equipment ---- */
try {
    $stmt = db()->prepare("
        SELECT e.*, p.project_name
        FROM equipment e
        LEFT JOIN projects p ON p.project_id = e.project_id
        WHERE e.equipment_id = ? AND e.archived_at IS NULL
    ");
    $stmt->execute([$eid]);
    $equipment = $stmt->fetch();
    if (!$equipment) { header('Location: equipment.php'); exit; }
} catch (Throwable $e) {
    die('Database error.');
}

/* ---- probe the maintenance table ---- */
$maintenanceAvailable = false;
$maintenance = [];
try {
    db()->query("SELECT 1 FROM equipment_maintenance LIMIT 1");
    $maintenanceAvailable = true;
    $mStmt = db()->prepare("
        SELECT maintenance_id, maintenance_date, maintenance_type, description,
               cost, performed_by, status, notes, created_at
        FROM equipment_maintenance
        WHERE equipment_id = ?
        ORDER BY COALESCE(maintenance_date, created_at) DESC, maintenance_id DESC
        LIMIT 20
    ");
    $mStmt->execute([$eid]);
    $maintenance = $mStmt->fetchAll();
} catch (Throwable $e) {
    /* table doesn't exist — page will fall back to the "setup" view */
}

/* ---- valid enum values ---- */
$validConditions    = ['good', 'fair', 'needs_repair', 'out_of_service'];
$validAvailability  = ['available', 'in_use', 'maintenance'];
$validStatuses      = ['scheduled', 'in_progress', 'completed', 'cancelled'];
$validTypes         = ['routine', 'inspection', 'repair', 'emergency'];

/* ---- derived state ---- */
$cond  = $equipment['condition'];
$avail = $equipment['availability_status'];
$isDamaged = in_array($cond, ['needs_repair', 'out_of_service'], true);

/* ---- last completed service (for the metadata strip) ---- */
$lastServicedDate = null;
$totalCost = 0.0;
foreach ($maintenance as $m) {
    if (!empty($m['cost'])) $totalCost += (float)$m['cost'];
    if (($m['status'] ?? '') === 'completed' && !empty($m['maintenance_date'])) {
        if ($lastServicedDate === null || $m['maintenance_date'] > $lastServicedDate) {
            $lastServicedDate = $m['maintenance_date'];
        }
    }
}

/* ---- handle submission ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$maintenanceAvailable) {
        $dbErrors[] = 'The equipment_maintenance table does not exist. Please run the setup SQL below first.';
    } else {
        $action = $_POST['action'] ?? 'log';

        /* ---------- DELETE (from the history list) ---------- */
        if ($action === 'delete') {
            $deleteId = filter_var($_POST['maintenance_id'] ?? 0, FILTER_VALIDATE_INT);
            if (!$deleteId || $deleteId <= 0) {
                $dbErrors[] = 'Invalid maintenance record.';
            } else {
                try {
                    $row = db()->prepare("SELECT description, maintenance_date FROM equipment_maintenance WHERE maintenance_id = ? AND equipment_id = ?");
                    $row->execute([$deleteId, $eid]);
                    $existing = $row->fetch();
                    if (!$existing) {
                        $dbErrors[] = 'That maintenance record could not be found.';
                    } else {
                        db()->prepare("DELETE FROM equipment_maintenance WHERE maintenance_id = ? AND equipment_id = ?")->execute([$deleteId, $eid]);
                        $remark = "Deleted maintenance record from " . dfmt($existing['maintenance_date']) . " for {$equipment['equipment_name']} ({$equipment['asset_code']}): \"{$existing['description']}\"";
                        db()->prepare("INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks) VALUES (?, 'Delete Maintenance', 'equipment', ?, ?)")
                            ->execute([$user['user_id'] ?? 1, $eid, $remark]);
                        header("Location: equipment_maintenance.php?id=$eid");
                        exit;
                    }
                } catch (Throwable $e) {
                    $dbErrors[] = 'Database error while deleting: ' . $e->getMessage();
                }
            }
        }

        /* ---------- LOG NEW MAINTENANCE ---------- */
        else {
            $mdate    = trim($_POST['maintenance_date'] ?? '');
            $mtype    = $_POST['maintenance_type'] ?? 'routine';
            $mstatus  = $_POST['status'] ?? 'completed';
            $mdesc    = trim($_POST['description'] ?? '');
            $mperf    = trim($_POST['performed_by'] ?? '');
            $mcostRaw = $_POST['cost'] ?? '';
            $mnotes   = trim($_POST['notes'] ?? '');

            /* Optional equipment updates that ship with the maintenance record */
            $newCondition = $_POST['update_condition'] ?? '';
            $newAvail     = $_POST['update_availability'] ?? '';

            /* Validation */
            if ($mdate === '')                                       $dbErrors[] = 'Maintenance date is required.';
            elseif (!strtotime($mdate))                              $dbErrors[] = 'Maintenance date is not a valid date.';
            if ($mdesc === '')                                       $dbErrors[] = 'Description is required.';
            if (!in_array($mtype, $validTypes, true))                $dbErrors[] = 'Invalid maintenance type.';
            if (!in_array($mstatus, $validStatuses, true))           $dbErrors[] = 'Invalid status.';
            if ($mcostRaw !== '' && (!is_numeric($mcostRaw) || (float)$mcostRaw < 0)) {
                $dbErrors[] = 'Cost must be a non-negative number (or left blank).';
            }
            if ($newCondition !== '' && !in_array($newCondition, $validConditions, true)) {
                $dbErrors[] = 'Invalid equipment condition value.';
            }
            if ($newAvail !== '' && !in_array($newAvail, $validAvailability, true)) {
                $dbErrors[] = 'Invalid equipment availability value.';
            }

            if (!$dbErrors) {
                try {
                    db()->beginTransaction();

                    /* Insert maintenance record */
                    $cost = ($mcostRaw === '' || $mcostRaw === null) ? null : (float)$mcostRaw;
                    $stmt = db()->prepare("
                        INSERT INTO equipment_maintenance
                            (equipment_id, maintenance_date, maintenance_type, description,
                             cost, performed_by, status, notes)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([
                        $eid, $mdate, $mtype, $mdesc,
                        $cost, $mperf ?: null, $mstatus, $mnotes ?: null
                    ]);

                    /* Optional equipment updates */
                    $equipChanges = [];
                    $setClauses = [];
                    $setParams  = [];
                    if ($newCondition !== '' && $newCondition !== $cond) {
                        $setClauses[] = "`condition` = ?";
                        $setParams[]  = $newCondition;
                        $equipChanges[] = "condition: {$cond} → {$newCondition}";
                    }
                    if ($newAvail !== '' && $newAvail !== $avail) {
                        $setClauses[] = "availability_status = ?";
                        $setParams[]  = $newAvail;
                        $equipChanges[] = "availability: {$avail} → {$newAvail}";
                    }
                    if ($setClauses) {
                        $setParams[] = $eid;
                        db()->prepare("UPDATE equipment SET " . implode(', ', $setClauses) . " WHERE equipment_id = ?")
                            ->execute($setParams);
                    }

                    /* Audit trail */
                    $remark = "Logged maintenance for {$equipment['equipment_name']} ({$equipment['asset_code']}): " . nice($mtype) . " on " . dfmt($mdate);
                    if ($cost !== null && $cost > 0) {
                        $remark .= " · cost " . peso($cost);
                    }
                    if ($mperf !== '') {
                        $remark .= " · by $mperf";
                    }
                    if ($equipChanges) {
                        $remark .= " · " . implode(' · ', $equipChanges);
                    }
                    db()->prepare("INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks) VALUES (?, 'Log Maintenance', 'equipment', ?, ?)")
                        ->execute([$user['user_id'] ?? 1, $eid, $remark]);

                    db()->commit();
                    header("Location: equipment_maintenance.php?id=$eid");
                    exit;
                } catch (Throwable $e) {
                    if (db()->inTransaction()) db()->rollBack();
                    $dbErrors[] = 'Database error: ' . $e->getMessage();
                }
            }
        }
    }
}

/* ---- Prefer submitted values on failed POST so the form stays filled ---- */
$v = function (string $key, $fallback = '') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && array_key_exists($key, $_POST)) {
        return $_POST[$key];
    }
    return $fallback;
};

/* ---- Sidebar counts ---- */
$cnt = [];
try {
    $cnt = array_column(db()->query("
        SELECT 'progress'  AS kind, COUNT(*) AS n FROM progress_reports  WHERE status='pending'
        UNION ALL SELECT 'materials', COUNT(*) FROM material_requests WHERE status='pending'
        UNION ALL SELECT 'expenses',  COUNT(*) FROM expenses          WHERE status='pending'
        UNION ALL SELECT 'accounts',  COUNT(*) FROM account_requests  WHERE status='Pending'
        UNION ALL SELECT 'messages',  COUNT(*) FROM admin_messages    WHERE status='New'
    ")->fetchAll(), 'n', 'kind');
} catch (Throwable $e) {}
$adminReq = (int)(($cnt['accounts'] ?? 0) + ($cnt['messages'] ?? 0));

$nav = [
  'Overview'       => [['Dashboard', 'dashboard', 'dashboard.php', 0]],
  'Records'        => [['Projects', 'projects', 'projects.php', 0], ['Workers', 'workers', 'workers.php', 0], ['Materials', 'materials', 'materials.php', 0], ['Equipment', 'equipment', 'equipment.php', 0], ['Schedules', 'schedule', 'schedules.php', 0]],
  'Reviews'        => [['Daily progress', 'progress', 'progress.php', $cnt['progress'] ?? 0], ['Material requests', 'requests', 'material_requests.php', $cnt['materials'] ?? 0], ['Expenses', 'expenses', 'expenses.php', $cnt['expenses'] ?? 0]],
  'Administration' => [['Reports', 'reports', 'reports.php', 0], ['Accounts & messages', 'users', 'accounts.php', $adminReq], ['Audit trail', 'audit', 'audit.php', 0]],
];

$userName = $user['name'] ?? 'Admin';
$initials = user_initials($userName);
$year     = date('Y');

function ico(string $n): string {
    static $p = [
        'dashboard' => '<rect x="3" y="3" width="7" height="9"/><rect x="14" y="3" width="7" height="5"/><rect x="14" y="12" width="7" height="9"/><rect x="3" y="16" width="7" height="5"/>',
        'projects'  => '<path d="M3 21h18M5 21V7l7-4 7 4v14M9 9h1M14 9h1M9 13h1M14 13h1M9 17h6"/>',
        'workers'   => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
        'materials' => '<path d="M21 8l-9-5-9 5v8l9 5 9-5z"/><path d="M3 8l9 5 9-5M12 13v8"/>',
        'equipment' => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9L7 7M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1"/>',
        'schedule'  => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'progress'  => '<path d="M3 17l6-6 4 4 8-8M15 7h6v6"/>',
        'requests'  => '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2M9 12h6M9 16h4"/>',
        'expenses'  => '<path d="M3 7a2 2 0 0 1 2-2h14v4M3 7v12a2 2 0 0 0 2 2h16V9H5a2 2 0 0 1-2-2zM16 15h2"/>',
        'reports'   => '<path d="M3 3v18h18M8 17V9M13 17V5M18 17v-6"/>',
        'users'     => '<circle cx="12" cy="8" r="4"/><path d="M4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1"/>',
        'audit'     => '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/>',
        'mail'      => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
        'logout'    => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
        'menu'      => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'code'      => '<path d="M16 18l6-6-6-6M8 6l-6 6 6 6"/>',
        'warning'   => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01"/>',
        'arrow-left'=> '<path d="M19 12H5M12 19l-7-7 7-7"/>',
        'arrow-right'=> '<path d="M5 12h14M12 5l7 7-7 7"/>',
        'wrench'    => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
        'clipboard' => '<path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1"/>',
        'check'     => '<path d="M20 6L9 17l-5-5"/>',
        'tag'       => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.83z"/><line x1="7" y1="7" x2="7.01" y2="7"/>',
        'calendar'  => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'clock'     => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
        'peso'      => '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 12h.01M18 12h.01"/>',
        'history'   => '<path d="M3 12a9 9 0 1 0 9-9 9 9 0 0 0-6.36 2.64L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l4 2"/>',
        'trash'     => '<polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M10 11v6M14 11v6"/>',
        'info'      => '<circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/>',
        'plus'      => '<path d="M12 5v14M5 12h14"/>',
        'link'      => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>Maintenance Log | ARCHION</title>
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
h1{letter-spacing:-.03em;line-height:1.12}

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
.nav-item .bd{margin-left:auto;background:var(--lime);color:var(--forest);font-size:.7rem;font-weight:800;border-radius:999px;padding:1px 8px}
.nav-item.on .bd{background:var(--forest);color:var(--lime)}
.side-foot{margin-top:auto;border-top:1px solid rgba(255,255,255,.1);padding-top:16px;display:grid;gap:10px}
.who{display:flex;align-items:center;gap:10px;padding:0 4px;min-width:0}
.who strong{display:block;font-size:.86rem;color:#fff;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.who small{color:#8fa096;font-size:.74rem}
.avatar{width:38px;height:38px;border-radius:50%;background:var(--lime);color:var(--forest);display:grid;place-items:center;font-weight:800;font-size:.82rem;flex:none}
.btn.ghost{background:transparent;color:#cfd8d2;border:1px solid rgba(255,255,255,.18);display:inline-flex;align-items:center;gap:8px;font-weight:700;font-size:.85rem;padding:10px 16px;border-radius:8px;transition:all .2s}
.btn.ghost:hover{background:rgba(255,255,255,.07)}
.btn svg{width:16px;height:16px;flex:none}

.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .crumb{flex:1;min-width:0;display:flex;align-items:center;gap:8px;font-size:.85rem;font-weight:600;color:var(--muted);overflow:hidden}
.topbar .crumb a{color:var(--muted);white-space:nowrap}
.topbar .crumb a:hover{color:var(--ink)}
.topbar .crumb span.sep{opacity:.5}
.topbar .crumb strong{color:var(--ink);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:700}

.content{
  padding:clamp(16px,3vw,32px);
  display:grid;
  gap:24px;
  width:100%;
  max-width:1120px;
  margin:0 auto;
}

.page-head{display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:16px}
.page-head h1{font-size:clamp(1.7rem,3.2vw,2.4rem);font-weight:800}
.page-head p{color:var(--muted);font-size:.92rem;margin-top:6px}
.page-head p strong{color:var(--ink);font-weight:700}

.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:clamp(22px,3vw,34px);box-shadow:var(--shadow-sm)}
.card + .card{margin-top:20px}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:16px}
.card-head h2{font-size:1.1rem;font-weight:800}
.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}
.head-r{display:flex;align-items:center;gap:8px;flex:none;flex-wrap:wrap}

/* metadata strip */
.meta-strip{
  display:flex;flex-wrap:wrap;gap:10px 22px;
  padding:12px 16px;margin-bottom:24px;
  background:var(--paper);border:1px solid var(--line);border-radius:10px;
  font-size:.78rem;font-weight:600;color:var(--muted);
}
.meta-strip span{display:inline-flex;align-items:center;gap:6px}
.meta-strip svg{width:13px;height:13px;color:var(--muted)}
.meta-strip b{color:var(--ink);font-weight:700}
.asset-badge{
    font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
    background:var(--forest);color:var(--lime);
    padding:2px 8px;border-radius:4px;
    font-size:.75rem;font-weight:700;letter-spacing:.02em;
}
.chip{display:inline-block;padding:2px 9px;border-radius:999px;font-size:.7rem;font-weight:800;background:var(--grey);color:var(--muted);white-space:nowrap;letter-spacing:.02em}
.chip.ok{background:var(--ok-bg);color:var(--ok-ink)}
.chip.warn{background:var(--warn-bg);color:var(--warn)}
.chip.bad{background:var(--err-bg);color:var(--err)}
.chip.dark{background:var(--forest);color:var(--lime)}

/* banners */
.banner{display:flex;align-items:flex-start;gap:12px;padding:14px 18px;font-size:.86rem;border-radius:10px;margin-bottom:20px}
.banner svg{width:18px;height:18px;flex:none;margin-top:1px}
.banner.warn{background:var(--warn-bg);border:1px solid #f4dfa7;color:var(--warn)}
.banner.info{background:var(--paper);border:1px solid var(--line);color:var(--muted)}
.banner.err{background:var(--err-bg);border:1px solid var(--err-border);color:var(--err)}
.banner strong{color:inherit}

/* form */
.form-section{margin-top:6px}
.form-section + .form-section{margin-top:26px;padding-top:24px;border-top:1px solid var(--line)}
.form-section h3{font-size:.72rem;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.05em;margin-bottom:16px}

.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:22px 24px}
@media(max-width:720px){.form-grid{grid-template-columns:1fr}}
.form-group{display:flex;flex-direction:column;gap:6px}
.form-group.full{grid-column:1 / -1}
.form-group label{font-size:.82rem;font-weight:700;color:var(--ink);display:flex;align-items:center;justify-content:space-between;gap:8px}
.form-group label span{color:var(--err)}
.form-group label .hint{font-size:.72rem;font-weight:500;color:var(--muted)}
.form-control{width:100%;font-family:inherit;font-size:.9rem;color:var(--ink);background:var(--paper);border:1px solid var(--line);border-radius:8px;padding:10px 12px;transition:border-color .2s, background .2s}
.form-control:hover{background:#fff}
.form-control:focus{outline:none;border-color:var(--lime-d);background:#fff;box-shadow:0 0 0 3px rgba(198,232,107,.18)}
textarea.form-control{resize:vertical;min-height:90px}
select.form-control{cursor:pointer}
.form-help{font-size:.76rem;color:var(--muted);line-height:1.4}

/* live preview */
.preview{
  grid-column:1 / -1;
  padding:16px 18px;
  background:var(--paper);border:1px solid var(--line);border-radius:12px;
  display:flex;flex-direction:column;gap:10px;
  transition:border-color .2s, background .2s;
}
.preview.empty{color:var(--muted);font-style:italic;text-align:center;padding:20px}
.preview-title{font-size:.72rem;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.05em}
.preview-head-line{font-size:1rem;font-weight:800;color:var(--ink)}
.preview-meta{display:flex;flex-wrap:wrap;gap:6px 18px;font-size:.82rem;color:var(--muted);font-weight:500}
.preview-meta svg{width:13px;height:13px;vertical-align:-2px;margin-right:4px;color:var(--muted)}
.preview-effect{
  display:flex;align-items:center;gap:8px;
  padding:8px 12px;border-radius:8px;
  background:#fff;border:1px solid var(--line);
  font-size:.8rem;font-weight:600;color:var(--ink);
}
.preview-effect svg{width:15px;height:15px;flex:none}
.preview-effect b{color:var(--forest);font-weight:800}

/* history rows */
.rows{display:grid;gap:14px}
.row{display:flex;align-items:flex-start;gap:12px;min-width:0;padding:12px 0;border-bottom:1px dashed var(--line)}
.row:last-child{border-bottom:none}
.row .t{flex:1;min-width:0}
.row .t strong{display:block;font-size:.9rem;font-weight:700;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.row .t small{display:block;color:var(--muted);font-size:.76rem;margin-top:2px;line-height:1.4}
.row .t small b{color:var(--ink);font-weight:700}
.row .t small em{font-style:italic;color:var(--muted)}
.row-actions{display:flex;align-items:center;gap:6px;flex:none}
.row-menu-btn{background:transparent;border:none;padding:4px;border-radius:6px;color:var(--muted);display:inline-flex;transition:background .2s;cursor:pointer}
.row-menu-btn:hover{background:var(--paper);color:var(--ink)}
.row-menu-btn svg{width:16px;height:16px}
.txn-icon{
    width:36px;height:36px;border-radius:10px;
    display:grid;place-items:center;flex:none;
    background:var(--paper);border:1px solid var(--line);color:var(--muted);
}
.txn-icon svg{width:16px;height:16px}
.txn-icon.ok{background:var(--ok-bg);color:var(--ok-ink);border-color:var(--lime-d)}
.txn-icon.warn{background:var(--warn-bg);color:var(--warn);border-color:#f4dfa7}
.txn-icon.bad{background:var(--err-bg);color:var(--err);border-color:var(--err-border)}

/* form actions */
.form-actions{display:flex;justify-content:flex-end;gap:12px;margin-top:28px;padding-top:22px;border-top:1px solid var(--line)}
.btn{display:inline-flex;align-items:center;gap:8px;font-weight:700;font-size:.9rem;padding:10px 20px;border-radius:8px;transition:all .2s;border:none}
.btn-primary{background:var(--lime);color:var(--ink)}
.btn-primary:hover{background:var(--lime-d);box-shadow:0 4px 12px rgba(198,232,107,.3)}
.btn-primary:disabled{opacity:.55;cursor:not-allowed}
.btn-outline{background:#fff;color:var(--ink);border:1px solid var(--line)}
.btn-outline:hover{background:var(--paper)}

/* danger zone */
.danger-zone{
  margin-top:8px;
  padding:20px;
  background:#fff;border:1px solid var(--err-border);border-radius:16px;
  display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;
}
.danger-zone h3{color:var(--err);font-size:.92rem;font-weight:800;letter-spacing:-.01em;display:flex;align-items:center;gap:8px}
.danger-zone h3 svg{width:16px;height:16px}
.danger-zone p{color:var(--muted);font-size:.82rem;margin-top:4px;max-width:560px}
.btn-danger{background:transparent;color:var(--err);border:1px solid var(--err-border);display:inline-flex;align-items:center;gap:8px;font-weight:700;font-size:.85rem;padding:10px 16px;border-radius:8px;transition:all .2s;cursor:pointer}
.btn-danger:hover{background:var(--err-bg);border-color:var(--err)}
.btn-danger svg{width:15px;height:15px}

/* setup / missing-table block */
.setup{background:#fff;border:1px solid var(--line);border-radius:16px;padding:clamp(22px,3vw,34px);box-shadow:var(--shadow-sm)}
.setup h2{font-size:1.15rem;font-weight:800;margin-bottom:8px}
.setup p{color:var(--muted);font-size:.9rem;margin-bottom:16px}
.setup pre{
  background:var(--forest);color:#e8efe9;
  border-radius:10px;padding:16px;font-size:.78rem;line-height:1.55;
  font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
  white-space:pre;overflow-x:auto;
}

/* misc */
.msg{display:flex;align-items:flex-start;gap:12px;padding:14px 18px;font-size:.88rem;border-left:4px solid;border-radius:6px;box-shadow:var(--shadow-sm);background:#fff;margin-bottom:20px}
.msg svg{width:18px;height:18px;flex:none;margin-top:2px}
.msg.err{color:var(--err);border-color:var(--err);background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err)}
.empty{color:var(--muted);font-size:.86rem;padding:22px;border:1px dashed #cfcfca;border-radius:12px;text-align:center;background:var(--paper)}
.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0 8px;font-weight:500}

@media(max-width:980px){
  .app{grid-template-columns:minmax(0,1fr)}
  .side{position:fixed;z-index:60;left:0;top:0;bottom:0;width:min(290px,86vw);transform:translateX(-102%)}
}
</style>
</head>
<body>
<div class="app">
<aside class="side" aria-label="Main navigation">
    <i class="shape"></i>
    <a class="logo" href="dashboard.php"><b>A</b>ARCHION</a>
    <nav>
        <?php foreach ($nav as $group => $items): ?>
        <div class="nav-group" style="margin-bottom:14px">
            <h3><?= h($group) ?></h3>
            <?php foreach ($items as [$label, $icon, $href, $badge]): ?>
                <?php $on = $href === 'equipment.php'; ?>
                <a class="nav-item<?= $on ? ' on' : '' ?>" href="<?= h($href) ?>"<?= $on ? ' aria-current="page"' : '' ?>><?= ico($icon) ?><?= h($label) ?><?php if ($badge): ?><span class="bd"><?= (int)$badge ?></span><?php endif; ?></a>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
    </nav>
    <div class="side-foot">
        <div class="who"><div class="avatar"><?= h($initials) ?></div><div style="min-width:0"><strong><?= h($userName) ?></strong><small>Administrator</small></div></div>
        <a class="btn ghost" href="../logout.php"><?= ico('logout') ?>Log out</a>
    </div>
</aside>

<div class="main">
<header class="topbar">
    <div class="crumb">
        <a href="equipment.php">Equipment</a>
        <span class="sep">/</span>
        <a href="equipment_details.php?id=<?= $eid ?>"><?= h($equipment['equipment_name']) ?></a>
        <span class="sep">/</span>
        <strong>Maintenance</strong>
    </div>
</header>

<main class="content">
    <section class="page-head">
        <div>
            <h1>Maintenance Log</h1>
            <p>Log service visits and repairs for <strong><?= h($equipment['equipment_name']) ?></strong>.</p>
        </div>
    </section>

    <?php if ($dbErrors): ?>
        <div class="msg err" role="alert">
            <?= ico('warning') ?>
            <div>
                <strong>Please fix the following error(s):</strong><br>
                <?= h(implode(' ', $dbErrors)) ?>
            </div>
        </div>
    <?php endif; ?>

    <!-- Setup / missing-table block -->
    <?php if (!$maintenanceAvailable): ?>
        <section class="setup">
            <h2>⚠ One-time setup required</h2>
            <p>The <code style="background:rgba(0,0,0,.06);padding:1px 6px;border-radius:4px">equipment_maintenance</code> table doesn't exist yet. Run this SQL in phpMyAdmin (or your MySQL client) once, then reload this page.</p>
            <pre>CREATE TABLE IF NOT EXISTS `equipment_maintenance` (
  `maintenance_id`   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `equipment_id`     INT UNSIGNED NOT NULL,
  `maintenance_date` DATE NOT NULL,
  `maintenance_type` ENUM('routine','inspection','repair','emergency') NOT NULL DEFAULT 'routine',
  `description`      VARCHAR(255) NOT NULL,
  `cost`             DECIMAL(12,2) DEFAULT NULL,
  `performed_by`     VARCHAR(120) DEFAULT NULL,
  `status`           ENUM('scheduled','in_progress','completed','cancelled') NOT NULL DEFAULT 'completed',
  `notes`            TEXT DEFAULT NULL,
  `created_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`maintenance_id`),
  KEY `idx_equip` (`equipment_id`),
  CONSTRAINT `fk_equip_maint` FOREIGN KEY (`equipment_id`)
    REFERENCES `equipment` (`equipment_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;</pre>
        </section>

        <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
        <?php
        /* Nothing more to render — bail out cleanly so we don't emit a broken form */
        echo '</main></div></div></body></html>';
        exit;
        ?>
    <?php endif; ?>

    <!-- Header / metadata -->
    <section class="card">
        <div class="meta-strip">
            <span><?= ico('tag') ?>Asset <b><code class="asset-badge"><?= h($equipment['asset_code']) ?></code></b></span>
            <span><?= ico('equipment') ?>Condition <b><?= h(nice($cond)) ?></b></span>
            <span><?= ico('check') ?>Availability <b><?= h(nice($avail)) ?></b></span>
            <span><?= ico('clock') ?>Last serviced <b><?= $lastServicedDate ? h(dfmt($lastServicedDate)) : 'Never' ?></b></span>
            <?php if ($totalCost > 0): ?>
                <span><?= ico('peso') ?>Total maintenance <b><?= h(peso($totalCost)) ?></b></span>
            <?php endif; ?>
        </div>

        <?php if ($isDamaged): ?>
            <div class="banner warn" role="alert">
                <?= ico('warning') ?>
                <div>
                    <strong>This equipment is currently marked "<?= h(nice($cond)) ?>".</strong><br>
                    If you're logging a completed repair, remember to update its condition in the form below.
                </div>
            </div>
        <?php endif; ?>

        <!-- Log form -->
        <form method="POST" action="equipment_maintenance.php?id=<?= $eid ?>" id="maintenanceForm">
            <input type="hidden" name="action" value="log">

            <div class="form-section">
                <h3>Maintenance Details</h3>
                <div class="form-grid">
                    <div class="form-group">
                        <label for="maintenance_date">Date <span>*</span></label>
                        <input type="date" id="maintenance_date" name="maintenance_date" class="form-control"
                               value="<?= h($v('maintenance_date', date('Y-m-d'))) ?>" required max="<?= h(date('Y-m-d')) ?>">
                    </div>

                    <div class="form-group">
                        <label for="maintenance_type">Type <span>*</span></label>
                        <select id="maintenance_type" name="maintenance_type" class="form-control" required>
                            <?php $curType = $v('maintenance_type', 'routine'); ?>
                            <option value="routine"     <?= $curType === 'routine'     ? 'selected' : '' ?>>Routine service</option>
                            <option value="inspection"  <?= $curType === 'inspection'  ? 'selected' : '' ?>>Inspection</option>
                            <option value="repair"      <?= $curType === 'repair'      ? 'selected' : '' ?>>Repair</option>
                            <option value="emergency"   <?= $curType === 'emergency'   ? 'selected' : '' ?>>Emergency</option>
                        </select>
                    </div>

                    <div class="form-group full">
                        <label for="description">Description <span>*</span></label>
                        <input type="text" id="description" name="description" class="form-control"
                               value="<?= h($v('description')) ?>" required
                               placeholder="e.g. Replaced hydraulic hose, checked oil levels">
                    </div>

                    <div class="form-group">
                        <label for="performed_by">Performed By <span class="hint">optional</span></label>
                        <input type="text" id="performed_by" name="performed_by" class="form-control"
                               value="<?= h($v('performed_by')) ?>"
                               placeholder="e.g. In-house team, ABC Mechanic Shop">
                    </div>

                    <div class="form-group">
                        <label for="cost">Cost (₱) <span class="hint">optional</span></label>
                        <input type="number" id="cost" name="cost" class="form-control"
                               value="<?= h($v('cost')) ?>" min="0" step="0.01"
                               placeholder="0.00">
                    </div>

                    <div class="form-group">
                        <label for="status">Status</label>
                        <select id="status" name="status" class="form-control">
                            <?php $curStatus = $v('status', 'completed'); ?>
                            <option value="scheduled"   <?= $curStatus === 'scheduled'   ? 'selected' : '' ?>>Scheduled (not started)</option>
                            <option value="in_progress" <?= $curStatus === 'in_progress' ? 'selected' : '' ?>>In Progress</option>
                            <option value="completed"   <?= $curStatus === 'completed'   ? 'selected' : '' ?>>Completed</option>
                            <option value="cancelled"   <?= $curStatus === 'cancelled'   ? 'selected' : '' ?>>Cancelled</option>
                        </select>
                    </div>

                    <div class="form-group full">
                        <label for="notes">Notes <span class="hint">optional</span></label>
                        <textarea id="notes" name="notes" class="form-control"
                                  placeholder="Additional details — parts used, follow-up needed, etc."><?= h($v('notes')) ?></textarea>
                    </div>
                </div>
            </div>

            <!-- Equipment updates -->
            <div class="form-section">
                <h3>Update Equipment (optional)</h3>
                <div class="form-grid">
                    <div class="form-group">
                        <label for="update_condition">Set condition to</label>
                        <select id="update_condition" name="update_condition" class="form-control">
                            <option value="">— Leave as-is (<?= h(nice($cond)) ?>) —</option>
                            <option value="good"           <?= $v('update_condition') === 'good'           ? 'selected' : '' ?>>Good</option>
                            <option value="fair"           <?= $v('update_condition') === 'fair'           ? 'selected' : '' ?>>Fair</option>
                            <option value="needs_repair"   <?= $v('update_condition') === 'needs_repair'   ? 'selected' : '' ?>>Needs Repair</option>
                            <option value="out_of_service" <?= $v('update_condition') === 'out_of_service' ? 'selected' : '' ?>>Out of Service</option>
                        </select>
                        <div class="form-help">If you just completed a repair, setting this to "Good" updates the equipment card immediately.</div>
                    </div>

                    <div class="form-group">
                        <label for="update_availability">Set availability to</label>
                        <select id="update_availability" name="update_availability" class="form-control">
                            <option value="">— Leave as-is (<?= h(nice($avail)) ?>) —</option>
                            <option value="available"   <?= $v('update_availability') === 'available'   ? 'selected' : '' ?>>Available</option>
                            <option value="in_use"      <?= $v('update_availability') === 'in_use'      ? 'selected' : '' ?>>In Use</option>
                            <option value="maintenance" <?= $v('update_availability') === 'maintenance' ? 'selected' : '' ?>>Maintenance</option>
                        </select>
                        <div class="form-help">Use "Maintenance" when the item is pulled from service for servicing.</div>
                    </div>

                    <!-- Live preview -->
                    <div class="preview empty" id="preview">
                        Fill in the form to preview this maintenance entry.
                    </div>
                </div>
            </div>

            <div class="form-actions">
                <a href="equipment_details.php?id=<?= $eid ?>" class="btn btn-outline">Cancel</a>
                <button type="submit" class="btn btn-primary">
                    <?= ico('plus') ?>Save Maintenance Record
                </button>
            </div>
        </form>
    </section>

    <!-- History -->
    <section class="card">
        <div class="card-head">
            <div>
                <h2>Maintenance History</h2>
                <p>All maintenance records for this equipment</p>
            </div>
            <div class="head-r">
                <?php if ($maintenance): ?>
                    <span class="chip dark"><?= count($maintenance) ?> record<?= count($maintenance) === 1 ? '' : 's' ?></span>
                    <?php if ($totalCost > 0): ?>
                        <span class="chip"><?= h(peso($totalCost)) ?> total</span>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!$maintenance): ?>
            <div class="empty">No maintenance recorded yet for this equipment. Use the form above to log the first visit.</div>
        <?php else: ?>
            <div class="rows">
            <?php foreach ($maintenance as $m):
                [$mCls, $mLabel] = maintenance_badge($m['status'] ?? null);
                $mDate = $m['maintenance_date'] ?? $m['created_at'] ?? null;
                $mCost = $m['cost'] ?? null;
                $mType = $m['maintenance_type'] ?? '';
                $mIcon = $mType === 'repair' ? 'wrench' : ($mType === 'inspection' ? 'clipboard' : 'check');
            ?>
                <div class="row">
                    <div class="txn-icon <?= $mCls ?>"><?= ico($mIcon) ?></div>
                    <div class="t">
                        <strong><?= h($m['description'] ?: nice($mType ?: 'Maintenance')) ?></strong>
                        <small>
                            <?= h(nice($mType ?: 'maintenance')) ?>
                            <?= !empty($m['performed_by']) ? ' · by <b>' . h($m['performed_by']) . '</b>' : '' ?>
                            <?= $mDate ? ' · ' . h(dfmt($mDate)) : '' ?>
                            <?= $mCost !== null && (float)$mCost > 0 ? ' · <b>' . h(peso($mCost)) . '</b>' : '' ?>
                        </small>
                        <?php if (!empty($m['notes'])): ?>
                            <small><em><?= h($m['notes']) ?></em></small>
                        <?php endif; ?>
                    </div>
                    <div class="row-actions">
                        <span class="chip <?= $mCls ?>"><?= h($mLabel) ?></span>
                        <form method="POST" action="equipment_maintenance.php?id=<?= $eid ?>"
                              onsubmit="return confirm('Delete this maintenance record?\n\nThis cannot be undone.');"
                              style="display:inline">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="maintenance_id" value="<?= (int)$m['maintenance_id'] ?>">
                            <button type="submit" class="row-menu-btn" title="Delete this record" style="color:var(--err)">
                                <?= ico('trash') ?>
                            </button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
</main>
</div>
</div>

<script>
(() => {
  /* ---- Live preview of the maintenance entry ---- */
  const dateInput  = document.getElementById('maintenance_date');
  const typeInput  = document.getElementById('maintenance_type');
  const descInput  = document.getElementById('description');
  const perfInput  = document.getElementById('performed_by');
  const costInput  = document.getElementById('cost');
  const statusInput= document.getElementById('status');
  const condInput  = document.getElementById('update_condition');
  const availInput = document.getElementById('update_availability');
  const preview    = document.getElementById('preview');

  const curCond  = <?= json_encode($cond) ?>;
  const curAvail = <?= json_encode($avail) ?>;

  function nice(s) {
    return (s || '').replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
  }

  function fmtDate(d) {
    if (!d) return '—';
    const dt = new Date(d + 'T00:00:00');
    if (isNaN(dt.getTime())) return d;
    return dt.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
  }

  function esc(s) {
    return String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  }

  function fmtCost(v) {
    const n = parseFloat(v);
    if (isNaN(n) || n <= 0) return '';
    return '₱' + n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  function refresh() {
    const date   = dateInput.value;
    const type   = typeInput.value;
    const desc   = descInput.value.trim();
    const perf   = perfInput.value.trim();
    const cost   = costInput.value;
    const status = statusInput.value;
    const nCond  = condInput.value;
    const nAvail = availInput.value;

    if (!date || !desc) {
      preview.className = 'preview empty';
      preview.innerHTML = 'Fill in the date and description to preview this entry.';
      return;
    }

    preview.className = 'preview';

    const statusChipCls = status === 'completed' ? 'ok'
                        : status === 'in_progress' ? 'warn'
                        : status === 'cancelled' ? 'bad' : '';

    // Compose the preview
    let html = '';
    html += '<div class="preview-title">Preview</div>';
    html += '<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap">';
    html +=   '<div class="preview-head-line">' + esc(desc) + '</div>';
    html +=   '<span class="chip ' + statusChipCls + '">' + esc(nice(status)) + '</span>';
    html += '</div>';

    html += '<div class="preview-meta">';
    html +=   '<span><?= ico('wrench') ?>' + esc(nice(type)) + '</span>';
    html +=   '<span><?= ico('calendar') ?>' + esc(fmtDate(date)) + '</span>';
    if (perf) html += '<span><?= ico('users') ?>' + esc(perf) + '</span>';
    if (fmtCost(cost)) html += '<span><?= ico('peso') ?>' + esc(fmtCost(cost)) + '</span>';
    html += '</div>';

    // Equipment update effects
    const effects = [];
    if (nCond && nCond !== curCond) {
      effects.push('<?= ico('equipment') ?><span>Condition: <b>' + esc(nice(curCond)) + ' → ' + esc(nice(nCond)) + '</b></span>');
    }
    if (nAvail && nAvail !== curAvail) {
      effects.push('<?= ico('check') ?><span>Availability: <b>' + esc(nice(curAvail)) + ' → ' + esc(nice(nAvail)) + '</b></span>');
    }
    if (effects.length) {
      effects.forEach(e => {
        html += '<div class="preview-effect">' + e + '</div>';
      });
    } else {
      html += '<div class="preview-effect" style="color:var(--muted)">' +
              '<?= ico('info') ?><span>Equipment condition and availability will not be changed.</span></div>';
    }

    preview.innerHTML = html;
  }

  [dateInput, typeInput, descInput, perfInput, costInput, statusInput, condInput, availInput]
    .forEach(el => el.addEventListener('input', refresh));
  [typeInput, statusInput, condInput, availInput]
    .forEach(el => el.addEventListener('change', refresh));

  refresh();
})();
</script>
</body>
</html>