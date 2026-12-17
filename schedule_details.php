<?php
/*
 * ARCHION admin schedule details (FR-03)
 * Single-task drill-down: view, edit, change status, assign workers.
 * Handles ?action=complete / ?action=delay / ?action=assign from schedules.php.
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
if (!function_exists('sched_pct')) {
    function sched_pct(array $s): int {
        $status = $s['status'] ?? '';
        if ($status === 'completed') return 100;
        if ($status === 'cancelled' || $status === 'planned') return 0;
        $start = !empty($s['start_date']) ? strtotime($s['start_date']) : null;
        $end   = !empty($s['end_date'])   ? strtotime($s['end_date'])   : null;
        if (!$start || !$end || $end <= $start) return $status === 'in_progress' ? 50 : ($status === 'delayed' ? 25 : 0);
        $total   = $end - $start;
        $elapsed = time() - $start;
        if ($elapsed <= 0) return 0;
        if ($elapsed >= $total) return $status === 'delayed' ? 75 : 99;
        return (int)min(99, max(0, round(($elapsed / $total) * 100)));
    }
}
if (!function_exists('sched_days')) {
    function sched_days(array $s): int {
        if (empty($s['start_date']) || empty($s['end_date'])) return 0;
        $d = (strtotime($s['end_date']) - strtotime($s['start_date'])) / 86400;
        return max(0, (int)round($d));
    }
}
if (!function_exists('sched_badge_cls')) {
    function sched_badge_cls(string $status): string {
        return match ($status) {
            'in_progress' => 'ok',
            'planned'     => 'warn',
            'delayed', 'cancelled' => 'bad',
            'completed'   => 'ok',
            default       => '',
        };
    }
}

/* ------------------------------------------------------------------
 * Resolve + verify the schedule ID
 * ------------------------------------------------------------------ */
$sid = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$sid || $sid <= 0) { header('Location: schedules.php'); exit; }

try {
    $check = db()->prepare("SELECT 1 FROM work_schedules WHERE schedule_id = ?");
    $check->execute([$sid]);
    if (!$check->fetchColumn()) { header('Location: schedules.php'); exit; }
} catch (Throwable $e) { die('Database error.'); }

$dbErrors = [];
$flash    = null;
$flashType = 'ok';

/* ------------------------------------------------------------------
 * Handle quick actions from schedules.php
 * ------------------------------------------------------------------ */
$action = $_GET['action'] ?? '';

if ($action === 'complete' || $action === 'delay') {
    $newStatus = $action === 'complete' ? 'completed' : 'delayed';
    try {
        db()->prepare("UPDATE work_schedules SET status = ? WHERE schedule_id = ?")
            ->execute([$newStatus, $sid]);
        db()->prepare("INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks) VALUES (?, 'Update Schedule', 'work_schedules', ?, ?)")
            ->execute([$user['user_id'] ?? 1, $sid, "Marked schedule as " . nice($newStatus) . " via quick action"]);
        $flash = "Schedule marked as " . nice($newStatus) . ".";
    } catch (Throwable $e) {
        $flashType = 'err';
        $flash = "Could not update status: " . $e->getMessage();
    }
} elseif ($action === 'assign') {
    header("Location: schedule_details.php?id=$sid#assign");
    exit;
}

/* ------------------------------------------------------------------
 * Handle POST (edit form / delete)
 * ------------------------------------------------------------------ */
$postedAction = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['action'] ?? 'save') : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $postedAction === 'delete') {
    try {
        db()->prepare("DELETE FROM work_schedules WHERE schedule_id = ?")->execute([$sid]);
        db()->prepare("INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks) VALUES (?, 'Delete Schedule', 'work_schedules', ?, ?)")
            ->execute([$user['user_id'] ?? 1, $sid, "Deleted schedule #$sid"]);
        header('Location: schedules.php');
        exit;
    } catch (Throwable $e) {
        $dbErrors[] = "Could not delete: " . $e->getMessage();
        $flashType = 'err';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $postedAction === 'save') {
    $task_name   = trim($_POST['task_name']   ?? '');
    $project_id  = filter_var($_POST['project_id'] ?? 0, FILTER_VALIDATE_INT);
    $assigned_to = trim($_POST['assigned_to'] ?? '');
    $start_date  = trim($_POST['start_date']  ?? '');
    $end_date    = trim($_POST['end_date']    ?? '');
    $status      = $_POST['status'] ?? 'planned';

    $validStatuses = ['planned', 'in_progress', 'completed', 'delayed', 'cancelled'];

    if ($task_name === '')                                      $dbErrors[] = 'Task name is required.';
    if (!$project_id || $project_id <= 0)                       $dbErrors[] = 'A valid project is required.';
    if ($start_date === '' || !strtotime($start_date))          $dbErrors[] = 'A valid start date is required.';
    if ($end_date !== '' && !strtotime($end_date))              $dbErrors[] = 'End date is not a valid date.';
    if ($end_date !== '' && strtotime($end_date) < strtotime($start_date)) {
        $dbErrors[] = 'End date must be on or after the start date.';
    }
    if (!in_array($status, $validStatuses, true))               $dbErrors[] = 'Invalid status.';

    if (!$dbErrors) {
        try {
            db()->prepare("
                UPDATE work_schedules
                SET task_name = ?, project_id = ?, assigned_to = ?, start_date = ?, end_date = ?, status = ?
                WHERE schedule_id = ?
            ")->execute([
                $task_name,
                $project_id,
                $assigned_to !== '' ? $assigned_to : null,
                $start_date,
                $end_date !== '' ? $end_date : null,
                $status,
                $sid,
            ]);
            db()->prepare("INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks) VALUES (?, 'Update Schedule', 'work_schedules', ?, ?)")
                ->execute([$user['user_id'] ?? 1, $sid, "Updated schedule: $task_name (" . nice($status) . ")"]);
            $flash = "Schedule updated successfully.";
        } catch (Throwable $e) {
            $dbErrors[] = "Database error: " . $e->getMessage();
            $flashType = 'err';
        }
    } else {
        $flashType = 'err';
    }
}

/* ------------------------------------------------------------------
 * Fetch full data
 * ------------------------------------------------------------------ */
try {
    $stmt = db()->prepare("
        SELECT s.*,
               p.project_name, p.status AS project_status, p.target_end_date AS project_target,
               p.client, p.location, p.description AS project_description,
               u.full_name AS created_by_name
        FROM work_schedules s
        JOIN projects p ON p.project_id = s.project_id
        LEFT JOIN users u ON u.user_id = s.created_by
        WHERE s.schedule_id = ?
    ");
    $stmt->execute([$sid]);
    $schedule = $stmt->fetch();
    if (!$schedule) { header('Location: schedules.php'); exit; }
} catch (Throwable $e) { die('Database error.'); }

/* Project list for the project selector */
$projects = [];
try { $projects = db()->query("SELECT project_id, project_name FROM projects WHERE archived_at IS NULL ORDER BY project_name")->fetchAll(); }
catch (Throwable $e) { $dbErrors[] = $e->getMessage(); }

/* Workers + staff on the same project (for quick-assign chips) */
$projectWorkers = [];
$projectStaff   = [];
try {
    $w = db()->prepare("
        SELECT w.worker_id, w.full_name, w.position
        FROM project_assignments pa
        JOIN workers w ON w.worker_id = pa.worker_id
        WHERE pa.project_id = ? AND w.archived_at IS NULL
        ORDER BY w.full_name
    ");
    $w->execute([$schedule['project_id']]);
    $projectWorkers = $w->fetchAll();

    $s = db()->prepare("
        SELECT u.user_id, u.full_name, u.username, u.role
        FROM project_staff ps
        JOIN users u ON u.user_id = ps.user_id
        WHERE ps.project_id = ? AND u.account_status = 'active'
        ORDER BY u.full_name
    ");
    $s->execute([$schedule['project_id']]);
    $projectStaff = $s->fetchAll();
} catch (Throwable $e) { /* ignore — likely empty project */ }

/* Audit trail for this schedule */
$audit = [];
try {
    $a = db()->prepare("
        SELECT a.action, a.entity_name, a.remarks, a.created_at, u.full_name
        FROM audit_log a
        LEFT JOIN users u ON u.user_id = a.user_id
        WHERE a.entity_name = 'work_schedules' AND a.record_id = ?
        ORDER BY a.log_id DESC
        LIMIT 12
    ");
    $a->execute([$sid]);
    $audit = $a->fetchAll();
} catch (Throwable $e) { $dbErrors[] = $e->getMessage(); }

/* ---- derived values ---- */
$statusKey  = $schedule['status'];
$badgeCls   = sched_badge_cls($statusKey);
$pct        = sched_pct($schedule);
$duration   = sched_days($schedule);
$todayTs    = strtotime(date('Y-m-d'));
$endTs      = !empty($schedule['end_date']) ? strtotime($schedule['end_date']) : null;
$daysLeft   = $endTs ? (int)floor(($endTs - $todayTs) / 86400) : null;
$isLate     = $daysLeft !== null && $daysLeft < 0 && !in_array($statusKey, ['completed', 'cancelled'], true);

/* Team count from comma-separated names */
$teamCount = 0;
if (!empty($schedule['assigned_to'])) {
    $teamCount = count(array_filter(array_map('trim', explode(',', $schedule['assigned_to']))));
}
$teamNames = $teamCount > 0 ? array_filter(array_map('trim', explode(',', $schedule['assigned_to']))) : [];

/* Form value fallback (POST > existing) */
$v = function (string $key, $fallback = '') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && array_key_exists($key, $_POST)) return $_POST[$key];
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
} catch (Throwable $e) { $dbErrors[] = $e->getMessage(); }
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

/* ---- UI pieces ---- */
function sqlbtn(): string {
    return '<button class="sqlbtn" type="button" aria-expanded="false" title="Show the SQL behind this section">' . ico('code') . 'SQL</button>';
}
function sqlbox(array $queries, string $label = ''): string {
    if (!$queries) return '';
    $o = '<div class="sql">';
    foreach ($queries as $q) {
        $o .= '<div class="sql-src">' . ico('database') . ' Reads ' .
              implode(' ', array_map(fn($x) => '<code>' . h($x) . '</code>', $q['tables'])) .
              '</div><pre>' . h($q['sql']) . '</pre>';
    }
    return $o . '</div>';
}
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
        'database'  => '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>',
        'plus'      => '<path d="M12 5v14M5 12h14"/>',
        'warning'   => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01"/>',
        'arrow-left'=> '<path d="M19 12H5M12 19l-7-7 7-7"/>',
        'arrow-right'=> '<path d="M5 12h14M12 5l7 7-7 7"/>',
        'print'     => '<path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2M6 14h12v8H6z"/>',
        'edit'      => '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4z"/>',
        'clock'     => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
        'check'     => '<path d="M20 6L9 17l-5-5"/>',
        'x'         => '<path d="M18 6L6 18M6 6l12 12"/>',
        'calendar'  => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'location'  => '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>',
        'user-plus' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/>',
        'history'   => '<path d="M3 12a9 9 0 1 0 9-9 9 9 0 0 0-6.36 2.64L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l4 2"/>',
        'trash'     => '<polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M10 11v6M14 11v6"/>',
        'info'      => '<circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/>',
        'link'      => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
}

/* SQL payloads for the SQL panels */
$SQL = [
  'schedule' => ['tables' => ['work_schedules', 'projects', 'users'], 'sql' => trim(<<<SQL
SELECT s.*, p.project_name, p.status AS project_status,
       p.target_end_date AS project_target, p.client, p.location,
       u.full_name AS created_by_name
FROM work_schedules s
JOIN projects p ON p.project_id = s.project_id
LEFT JOIN users u ON u.user_id = s.created_by
WHERE s.schedule_id = {$sid}
SQL)],
  'workers' => ['tables' => ['project_assignments', 'workers'], 'sql' => trim(<<<SQL
SELECT w.worker_id, w.full_name, w.position
FROM project_assignments pa
JOIN workers w ON w.worker_id = pa.worker_id
WHERE pa.project_id = {$schedule['project_id']}
  AND w.archived_at IS NULL
ORDER BY w.full_name
SQL)],
  'staff' => ['tables' => ['project_staff', 'users'], 'sql' => trim(<<<SQL
SELECT u.user_id, u.full_name, u.username, u.role
FROM project_staff ps
JOIN users u ON u.user_id = ps.user_id
WHERE ps.project_id = {$schedule['project_id']}
  AND u.account_status = 'active'
ORDER BY u.full_name
SQL)],
  'audit' => ['tables' => ['audit_log', 'users'], 'sql' => trim(<<<SQL
SELECT a.action, a.entity_name, a.remarks, a.created_at, u.full_name
FROM audit_log a
LEFT JOIN users u ON u.user_id = a.user_id
WHERE a.entity_name = 'work_schedules' AND a.record_id = {$sid}
ORDER BY a.log_id DESC
LIMIT 12
SQL)],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title><?= h($schedule['task_name']) ?> | ARCHION</title>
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
.btn.danger{background:transparent;color:var(--err);border:1px solid var(--err-border)}
.btn.danger:hover{background:var(--err-bg);border-color:var(--err)}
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

/* flash */
.flash{display:flex;align-items:flex-start;gap:12px;padding:14px 18px;font-size:.88rem;border-radius:10px;border:1px solid;box-shadow:var(--shadow-sm)}
.flash svg{width:18px;height:18px;flex:none;margin-top:2px}
.flash.ok{background:var(--ok-bg);border-color:var(--lime-d);color:var(--ok-ink)}
.flash.err{background:var(--err-bg);border-color:var(--err-border);color:var(--err)}
.flash strong{display:block;font-weight:800}

/* hero */
.hero{position:relative;background:#fff;border:1px solid var(--line);border-radius:20px;overflow:hidden;box-shadow:var(--shadow-sm)}
.hero-stripe{height:6px;width:100%}
.hero-stripe.planned{background:#4a5568}
.hero-stripe.in_progress{background:var(--lime-d)}
.hero-stripe.delayed{background:var(--err)}
.hero-stripe.completed{background:#2b6cb0}
.hero-stripe.cancelled{background:var(--muted)}
.hero-body{padding:clamp(20px,3vw,30px);display:flex;flex-direction:column;gap:16px}
.hero-head{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap}
.hero-head h1{font-size:clamp(1.6rem,3vw,2.3rem);font-weight:800;line-height:1.15}
.hero-meta{display:flex;flex-wrap:wrap;gap:8px 22px;font-size:.86rem;color:var(--muted);font-weight:500;align-items:center;margin-top:10px}
.hero-meta svg{width:14px;height:14px;vertical-align:-2px;margin-right:4px;color:var(--muted)}
.hero-actions{display:flex;gap:8px;flex-wrap:wrap}
.badge{display:inline-flex;align-items:center;gap:6px;padding:4px 12px;border-radius:999px;font-size:.74rem;font-weight:800;letter-spacing:.02em;background:var(--grey);color:var(--muted);white-space:nowrap}
.badge.ok{background:var(--ok-bg);color:var(--ok-ink)}
.badge.warn{background:var(--warn-bg);color:var(--warn)}
.badge.bad{background:var(--err-bg);color:var(--err)}

/* progress bar inside hero */
.progress-strip{margin-top:6px}
.progress-strip-meta{display:flex;justify-content:space-between;align-items:flex-end;margin-bottom:6px;font-size:.8rem;font-weight:700;color:var(--muted)}
.progress-strip-meta b{font-size:1rem;color:var(--ink);font-weight:800;line-height:1}

/* kpis */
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
.kpi .foot{font-size:.78rem;color:var(--muted);font-weight:500}

/* layout */
.split{display:grid;grid-template-columns:minmax(0,1.4fr) minmax(0,1fr);gap:20px}
@media(max-width:1050px){.split{grid-template-columns:minmax(0,1fr)}}

.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-sm);transition:box-shadow .2s}
.card:hover{box-shadow:var(--shadow-md)}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:16px}
.card-head h2{font-size:1.1rem;font-weight:800}
.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}
.head-r{display:flex;align-items:center;gap:8px;flex:none;flex-wrap:wrap}

/* form */
.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:18px 22px}
@media(max-width:640px){.form-grid{grid-template-columns:1fr}}
.form-group{display:flex;flex-direction:column;gap:6px}
.form-group.full{grid-column:1 / -1}
.form-group label{font-size:.82rem;font-weight:700;color:var(--ink);display:flex;align-items:center;justify-content:space-between;gap:8px}
.form-group label span.req{color:var(--err)}
.form-group label .hint{font-size:.72rem;font-weight:500;color:var(--muted)}
.form-control{width:100%;font-family:inherit;font-size:.9rem;color:var(--ink);background:var(--paper);border:1px solid var(--line);border-radius:8px;padding:10px 12px;transition:border-color .2s, background .2s}
.form-control:hover{background:#fff}
.form-control:focus{outline:none;border-color:var(--lime-d);background:#fff;box-shadow:0 0 0 3px rgba(198,232,107,.18)}
textarea.form-control{resize:vertical;min-height:90px}
select.form-control{cursor:pointer}
.form-help{font-size:.76rem;color:var(--muted);line-height:1.4}

/* assign chips */
.chip-list{display:flex;flex-wrap:wrap;gap:6px;margin-top:6px}
.chip-pick{display:inline-flex;align-items:center;gap:6px;background:var(--paper);border:1px solid var(--line);border-radius:999px;padding:3px 4px 3px 3px;font-size:.78rem;font-weight:600;color:var(--ink);transition:all .2s;cursor:pointer}
.chip-pick:hover{background:#fff;border-color:var(--lime-d);box-shadow:var(--shadow-sm)}
.chip-pick:disabled{opacity:.45;cursor:not-allowed}
.chip-pick .as-avatar{width:20px;height:20px;border-radius:50%;background:var(--forest);color:var(--lime);display:grid;place-items:center;font-size:.62rem;font-weight:800;flex:none}
.chip-pick .as-name{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:140px}
.chip-pick.staff .as-avatar{background:#2b6cb0}
.chip-hint{font-size:.74rem;color:var(--muted);margin-top:8px}

/* current team */
.current-team{display:flex;flex-wrap:wrap;gap:6px;margin-top:6px}
.team-tag{display:inline-flex;align-items:center;gap:6px;background:var(--forest);color:var(--lime);padding:3px 10px 3px 3px;border-radius:999px;font-size:.78rem;font-weight:700}
.team-tag .as-avatar{width:20px;height:20px;border-radius:50%;background:var(--lime);color:var(--forest);display:grid;place-items:center;font-size:.62rem;font-weight:800;flex:none}

/* kv */
.kv{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:14px}
.kv .item{display:flex;flex-direction:column;gap:2px}
.kv .item span{font-size:.72rem;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.03em}
.kv .item b{font-size:.92rem;font-weight:700;color:var(--ink)}

/* project block */
.project-block{display:flex;flex-direction:column;gap:12px}
.project-title{font-size:1.05rem;font-weight:800;color:var(--ink)}
.project-title a:hover{text-decoration:underline}
.project-meta{display:flex;flex-wrap:wrap;gap:6px 18px;font-size:.82rem;color:var(--muted);font-weight:500}
.project-meta svg{width:13px;height:13px;vertical-align:-2px;margin-right:4px;color:var(--muted)}

/* rows / audit */
.rows{display:grid;gap:14px}
.row{display:flex;align-items:flex-start;gap:12px;min-width:0;padding:10px 0;border-bottom:1px dashed var(--line)}
.row:last-child{border-bottom:none}
.row .t{flex:1;min-width:0}
.row .t strong{display:block;font-size:.9rem;font-weight:700;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.row .t small{display:block;color:var(--muted);font-size:.76rem;margin-top:2px;line-height:1.4}
.txn-icon{width:36px;height:36px;border-radius:10px;display:grid;place-items:center;flex:none;background:var(--paper);border:1px solid var(--line);color:var(--muted)}
.txn-icon svg{width:16px;height:16px}
.chip{display:inline-block;padding:2px 9px;border-radius:999px;font-size:.7rem;font-weight:800;background:var(--grey);color:var(--muted);flex:none;white-space:nowrap;letter-spacing:.02em}
.chip.ok{background:var(--ok-bg);color:var(--ok-ink)}
.chip.warn{background:var(--warn-bg);color:var(--warn)}
.chip.bad{background:var(--err-bg);color:var(--err)}
.chip.dark{background:var(--forest);color:var(--lime)}

/* danger zone */
.danger-zone{margin-top:16px;padding:18px;background:#fff;border:1px solid var(--err-border);border-radius:14px;display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap}
.danger-zone h3{color:var(--err);font-size:.92rem;font-weight:800;display:flex;align-items:center;gap:8px}
.danger-zone h3 svg{width:16px;height:16px}
.danger-zone p{color:var(--muted);font-size:.82rem;margin-top:4px;max-width:520px}

/* sql */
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

.msg{display:flex;align-items:flex-start;gap:12px;padding:14px 18px;font-size:.88rem;border-left:4px solid;border-radius:6px;box-shadow:var(--shadow-sm);background:#fff}
.msg svg{width:18px;height:18px;flex:none;margin-top:2px}
.msg.err{color:var(--err);border-color:var(--err);background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err)}
.empty{color:var(--muted);font-size:.86rem;padding:22px;border:1px dashed #cfcfca;border-radius:12px;text-align:center;background:var(--paper)}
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
  .side,.topbar,.scrim,.sqlbtn,.sql,.hero-actions,.iconbtn,.danger-zone,.form-actions{display:none!important}
  .app{display:block}
  .content{padding:0;max-width:none}
  .card,.kpi,.hero{box-shadow:none;break-inside:avoid}
}
</style>
</head>
<body>
<div class="app">

<aside class="side" id="side" aria-label="Main navigation">
    <i class="shape"></i>
    <a class="logo" href="dashboard.php"><b>A</b>ARCHION</a>
    <nav>
        <?php foreach ($nav as $group => $items): ?>
        <div class="nav-group" style="margin-bottom:14px">
            <h3><?= h($group) ?></h3>
            <?php foreach ($items as [$label, $icon, $href, $badge]): ?>
                <?php $on = $href === 'schedules.php'; ?>
                <a class="nav-item<?= $on ? ' on' : '' ?>" href="<?= h($href) ?>"<?= $on ? ' aria-current="page"' : '' ?>><?= ico($icon) ?><?= h($label) ?><?php if ($badge): ?><span class="bd"><?= (int)$badge ?></span><?php endif; ?></a>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
    </nav>
    <div class="side-foot">
        <div class="who"><div class="avatar" aria-hidden="true"><?= h($initials) ?></div><div style="min-width:0"><strong><?= h($userName) ?></strong><small>Administrator</small></div></div>
        <a class="btn ghost" href="../logout.php"><?= ico('logout') ?>Log out</a>
    </div>
</aside>
<div class="scrim" id="scrim"></div>

<div class="main">
<header class="topbar">
    <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu" aria-expanded="false"><?= ico('menu') ?></button>
    <div class="crumb">
        <a href="schedules.php">Schedules</a>
        <span class="sep">/</span>
        <a href="project_details.php?id=<?= (int)$schedule['project_id'] ?>"><?= h($schedule['project_name']) ?></a>
        <span class="sep">/</span>
        <strong><?= h($schedule['task_name']) ?></strong>
    </div>
    <button class="pillbtn" id="printBtn" type="button" title="Print this task"><?= ico('print') ?><span>Print</span></button>
    <button class="pillbtn" id="sqlAll" type="button" aria-pressed="false" title="Show the SQL behind every section"><?= ico('code') ?><span>Show SQL</span></button>
</header>

<main class="content">

    <?php if ($flash): ?>
        <div class="flash <?= h($flashType) ?>" role="status">
            <?= ico($flashType === 'err' ? 'warning' : 'check') ?>
            <div><strong><?= $flashType === 'err' ? 'Action failed' : 'Done' ?></strong><?= h($flash) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($dbErrors): ?>
        <div class="msg err" role="alert">
            <?= ico('warning') ?>
            <div>
                <strong>Some sections could not load.</strong><br>
                <small style="opacity:.8"><?= h($dbErrors[0]) ?></small>
            </div>
        </div>
    <?php endif; ?>

    <!-- ---------- HERO ---------- -->
    <section class="hero" aria-labelledby="taskTitle">
        <div class="hero-stripe <?= h($statusKey) ?>"></div>
        <div class="hero-body">
            <div class="hero-head">
                <div style="min-width:0">
                    <h1 id="taskTitle"><?= h($schedule['task_name']) ?></h1>
                    <div class="hero-meta">
                        <span><?= ico('projects') ?><a href="project_details.php?id=<?= (int)$schedule['project_id'] ?>" style="color:var(--ink);font-weight:700;text-decoration:underline;text-decoration-color:var(--line)"><?= h($schedule['project_name']) ?></a></span>
                        <span><?= ico('calendar') ?><?= h(dfmt($schedule['start_date'])) ?> &rarr; <?= h(dfmt($schedule['end_date'])) ?></span>
                        <span><?= ico('user-plus') ?><?= $teamCount > 0 ? $teamCount . ' assigned' : 'Unassigned' ?></span>
                        <span class="badge <?= $badgeCls ?>"><?= h(nice($statusKey)) ?></span>
                    </div>
                </div>
                <div class="hero-actions">
                    <?php if ($statusKey !== 'completed'): ?>
                        <a class="btn small" href="schedule_details.php?id=<?= $sid ?>&action=complete" onclick="return confirm('Mark this schedule as Completed?');"><?= ico('check') ?>Mark Completed</a>
                    <?php endif; ?>
                    <?php if ($statusKey !== 'delayed' && $statusKey !== 'completed'): ?>
                        <a class="btn outline small" href="schedule_details.php?id=<?= $sid ?>&action=delay" onclick="return confirm('Flag this schedule as Delayed?');"><?= ico('warning') ?>Mark Delayed</a>
                    <?php endif; ?>
                    <a class="btn outline small" href="schedules.php"><?= ico('arrow-left') ?>All schedules</a>
                </div>
            </div>

            <div class="progress-strip">
                <div class="progress-strip-meta">
                    <span>Elapsed time vs planned window</span>
                    <b><?= $pct ?>%</b>
                </div>
                <div class="bar" role="progressbar" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100" style="height:8px;border-radius:999px;background:var(--grey);overflow:hidden">
                    <i class="<?= $statusKey === 'delayed' ? 'late' : ($statusKey === 'planned' ? 'planned' : '') ?>" style="display:block;height:100%;border-radius:999px;background:<?= $statusKey === 'delayed' ? 'var(--err)' : ($statusKey === 'planned' ? 'var(--warn)' : 'var(--lime-d)') ?>;width:<?= $pct ?>%"></i>
                </div>
            </div>
        </div>
    </section>

    <!-- ---------- KPI strip ---------- -->
    <section class="kpis" aria-label="Key schedule figures">
        <article class="kpi">
            <span class="lbl"><?= ico('schedule') ?>Status</span>
            <span class="val <?= $badgeCls ?>"><?= h(nice($statusKey)) ?></span>
            <span class="foot"><?= h(ago($schedule['updated_at'])) ?> last updated</span>
        </article>
        <article class="kpi">
            <span class="lbl"><?= ico('clock') ?>Duration</span>
            <span class="val"><?= $duration > 0 ? $duration . ' <span style="font-size:1rem;font-weight:600;color:var(--muted)">days</span>' : '—' ?></span>
            <span class="foot"><?= $schedule['end_date'] ? 'Ends ' . h(dfmt($schedule['end_date'])) : 'No end date set' ?></span>
        </article>
        <article class="kpi">
            <span class="lbl"><?= ico('calendar') ?><?= $isLate ? 'Overdue' : 'Days left' ?></span>
            <?php if ($daysLeft === null): ?>
                <span class="val muted">—</span>
                <span class="foot">No end date</span>
            <?php elseif ($isLate): ?>
                <span class="val bad"><?= abs($daysLeft) ?></span>
                <span class="foot">Days past target date</span>
            <?php else: ?>
                <span class="val"><?= $daysLeft ?></span>
                <span class="foot">Days remaining</span>
            <?php endif; ?>
        </article>
        <article class="kpi">
            <span class="lbl"><?= ico('user-plus') ?>Assigned</span>
            <span class="val"><?= $teamCount ?></span>
            <span class="foot"><?= $teamCount > 0 ? 'Named team members' : 'No one assigned yet' ?></span>
        </article>
    </section>

    <!-- ---------- Edit form + Project ---------- -->
    <div class="split">
        <section class="card host" id="edit" aria-labelledby="editTitle">
            <div class="card-head">
                <div><h2 id="editTitle">Task Details</h2><p>Edit the schedule. All changes are logged.</p></div>
                <div class="head-r"><?= sqlbtn() ?></div>
            </div>

            <form method="POST" action="schedule_details.php?id=<?= $sid ?>" id="scheduleForm">
                <input type="hidden" name="action" value="save">

                <div class="form-grid">
                    <div class="form-group full">
                        <label for="task_name">Task name <span class="req">*</span></label>
                        <input type="text" id="task_name" name="task_name" class="form-control" required
                               value="<?= h($v('task_name', $schedule['task_name'])) ?>">
                    </div>

                    <div class="form-group full">
                        <label for="project_id">Project <span class="req">*</span></label>
                        <select id="project_id" name="project_id" class="form-control" required>
                            <?php $curProject = (int)$v('project_id', $schedule['project_id']); ?>
                            <?php foreach ($projects as $p): ?>
                                <option value="<?= (int)$p['project_id'] ?>" <?= (int)$p['project_id'] === $curProject ? 'selected' : '' ?>>
                                    <?= h($p['project_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="start_date">Start date <span class="req">*</span></label>
                        <input type="date" id="start_date" name="start_date" class="form-control" required
                               value="<?= h($v('start_date', $schedule['start_date'])) ?>">
                    </div>

                    <div class="form-group">
                        <label for="end_date">End date <span class="hint">optional</span></label>
                        <input type="date" id="end_date" name="end_date" class="form-control"
                               value="<?= h($v('end_date', $schedule['end_date'])) ?>">
                    </div>

                    <div class="form-group">
                        <label for="status">Status</label>
                        <select id="status" name="status" class="form-control">
                            <?php $curStatus = $v('status', $schedule['status']); ?>
                            <?php foreach (['planned','in_progress','completed','delayed','cancelled'] as $s): ?>
                                <option value="<?= $s ?>" <?= $curStatus === $s ? 'selected' : '' ?>><?= h(nice($s)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group full">
                        <label for="assigned_to">
                            Assigned to <span class="hint">comma-separated names</span>
                        </label>
                        <input type="text" id="assigned_to" name="assigned_to" class="form-control"
                               value="<?= h($v('assigned_to', $schedule['assigned_to'])) ?>"
                               placeholder="e.g. Carlos Reyes, Miguel Santos">
                        <div class="form-help">Quick-pick from workers and staff already on this project:</div>

                        <?php if ($projectWorkers): ?>
                            <div style="font-size:.72rem;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.04em;margin-top:10px">Workers</div>
                            <div class="chip-list">
                                <?php foreach ($projectWorkers as $w): ?>
                                    <button type="button" class="chip-pick" onclick="addName(<?= json_encode($w['full_name']) ?>)">
                                        <span class="as-avatar"><?= h(user_initials($w['full_name'])) ?></span>
                                        <span class="as-name"><?= h($w['full_name']) ?></span>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <?php if ($projectStaff): ?>
                            <div style="font-size:.72rem;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.04em;margin-top:10px">Staff</div>
                            <div class="chip-list">
                                <?php foreach ($projectStaff as $st): ?>
                                    <button type="button" class="chip-pick staff" onclick="addName(<?= json_encode($st['full_name']) ?>)">
                                        <span class="as-avatar"><?= h(user_initials($st['full_name'])) ?></span>
                                        <span class="as-name"><?= h($st['full_name']) ?></span>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <?php if ($teamCount > 0): ?>
                            <div style="font-size:.72rem;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.04em;margin-top:14px">Currently assigned</div>
                            <div class="current-team">
                                <?php foreach ($teamNames as $n): ?>
                                    <span class="team-tag">
                                        <span class="as-avatar"><?= h(user_initials($n)) ?></span>
                                        <?= h($n) ?>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="form-actions" style="display:flex;justify-content:flex-end;gap:12px;margin-top:22px;padding-top:18px;border-top:1px solid var(--line)">
                    <a href="schedules.php" class="btn outline small">Cancel</a>
                    <button type="submit" class="btn small"><?= ico('check') ?>Save Changes</button>
                </div>
            </form>

            <div class="danger-zone">
                <div>
                    <h3><?= ico('trash') ?>Delete schedule</h3>
                    <p>This permanently removes the task. Audit history about it is preserved in the audit trail.</p>
                </div>
                <form method="POST" action="schedule_details.php?id=<?= $sid ?>" onsubmit="return confirm('Delete this schedule?\n\nThis cannot be undone.');">
                    <input type="hidden" name="action" value="delete">
                    <button type="submit" class="btn danger small"><?= ico('trash') ?>Delete task</button>
                </form>
            </div>

            <?= sqlbox([$SQL['schedule']]) ?>
        </section>

        <section class="card" aria-labelledby="prjTitle">
            <div class="card-head">
                <div><h2 id="prjTitle">Project</h2><p>The site this task belongs to</p></div>
                <div class="head-r"><span class="chip <?= $schedule['project_status'] === 'ongoing' ? 'ok' : ($schedule['project_status'] === 'on_hold' ? 'warn' : '') ?>"><?= h(nice($schedule['project_status'])) ?></span></div>
            </div>

            <div class="project-block">
                <div class="project-title">
                    <a href="project_details.php?id=<?= (int)$schedule['project_id'] ?>"><?= h($schedule['project_name']) ?></a>
                </div>
                <div class="project-meta">
                    <span><?= ico('calendar') ?>Target <?= h(dfmt($schedule['project_target'])) ?></span>
                    <?php if (!empty($schedule['client'])): ?><span><?= ico('users') ?><?= h($schedule['client']) ?></span><?php endif; ?>
                    <?php if (!empty($schedule['location'])): ?><span><?= ico('location') ?><?= h($schedule['location']) ?></span><?php endif; ?>
                </div>
                <?php if (!empty($schedule['project_description'])): ?>
                    <div style="font-size:.86rem;color:var(--muted);line-height:1.55"><?= h(mb_strimwidth($schedule['project_description'], 0, 220, '…')) ?></div>
                <?php endif; ?>
                <a href="project_details.php?id=<?= (int)$schedule['project_id'] ?>" class="btn outline small" style="align-self:flex-start;margin-top:4px;"><?= ico('arrow-right') ?>Open project</a>
            </div>

            <div class="kv" style="margin-top:22px;padding-top:18px;border-top:1px solid var(--line)">
                <div class="item"><span>Created by</span><b><?= h($schedule['created_by_name'] ?: '—') ?></b></div>
                <div class="item"><span>Created</span><b><?= h(dfmt($schedule['created_at'])) ?></b></div>
                <div class="item"><span>Last update</span><b><?= h(ago($schedule['updated_at'])) ?></b></div>
                <div class="item"><span>Schedule ID</span><b>#<?= (int)$sid ?></b></div>
            </div>

            <?php if ($projectWorkers || $projectStaff): ?>
                <div class="card-head" style="margin-top:22px;margin-bottom:0">
                    <div><h3 style="font-size:.78rem;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.04em">Project pool · available to assign</h3></div>
                </div>
                <?php if ($projectWorkers): ?>
                    <div style="font-size:.72rem;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.04em;margin-top:10px">Workers</div>
                    <div class="chip-list">
                        <?php foreach ($projectWorkers as $w): ?>
                            <button type="button" class="chip-pick" onclick="addName(<?= json_encode($w['full_name']) ?>)">
                                <span class="as-avatar"><?= h(user_initials($w['full_name'])) ?></span>
                                <span class="as-name"><?= h($w['full_name']) ?></span>
                            </button>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php if ($projectStaff): ?>
                    <div style="font-size:.72rem;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.04em;margin-top:10px">Staff</div>
                    <div class="chip-list">
                        <?php foreach ($projectStaff as $st): ?>
                            <button type="button" class="chip-pick staff" onclick="addName(<?= json_encode($st['full_name']) ?>)">
                                <span class="as-avatar"><?= h(user_initials($st['full_name'])) ?></span>
                                <span class="as-name"><?= h($st['full_name']) ?></span>
                            </button>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </div>

    <!-- ---------- Audit ---------- -->
    <section class="card host" aria-labelledby="aTitle">
        <div class="card-head">
            <div><h2 id="aTitle">Activity</h2><p>Audit log entries for this schedule</p></div>
            <div class="head-r"><?= sqlbtn() ?></div>
        </div>
        <div class="rows">
        <?php if (!$audit): ?>
            <div class="empty">No activity recorded yet. Edits and status changes will appear here.</div>
        <?php endif; ?>
        <?php foreach ($audit as $a):
            $bad = stripos($a['action'], 'delete') !== false;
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
        <?= sqlbox([$SQL['audit']]) ?>
    </section>

    <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
</main>
</div>
</div>

<script>
/* --- Quick-assign helper: append a name to the assigned_to input --- */
function addName(name) {
    const input = document.getElementById('assigned_to');
    if (!input) return;
    const current = input.value.trim();
    const parts = current ? current.split(',').map(s => s.trim()).filter(Boolean) : [];
    if (!parts.includes(name)) {
        parts.push(name);
        input.value = parts.join(', ');
        input.focus();
    }
}

/* --- Sidebar + SQL toggles (same as the other admin pages) --- */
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