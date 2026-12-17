<?php
/*
 * ARCHION admin progress report details (FR-03)
 * Review a single progress report: approve / return / edit fields / delete.
 * Handles ?action=approve and ?action=return from progress.php.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('project_manager');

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
if (!function_exists('prog_badge')) {
    function prog_badge(?string $status): array {
        return match ($status) {
            'approved' => ['ok',   'Approved'],
            'pending'  => ['warn', 'Pending'],
            'rejected' => ['bad',  'Rejected'],
            'returned' => ['bad',  'Returned'],
            default    => ['',     $status ? nice($status) : '—'],
        };
    }
}

/* ------------------------------------------------------------------
 * Resolve + verify the progress report ID
 * ------------------------------------------------------------------ */
$rid = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$rid || $rid <= 0) { header('Location: progress.php'); exit; }

try {
    $chk = db()->prepare("SELECT 1 FROM progress_reports WHERE progress_id = ?");
    $chk->execute([$rid]);
    if (!$chk->fetchColumn()) { header('Location: progress.php'); exit; }
} catch (Throwable $e) { die('Database error.'); }

$dbErrors  = [];
$flash     = null;
$flashType = 'ok';

/* ------------------------------------------------------------------
 * Handle GET quick-actions from progress.php
 * ------------------------------------------------------------------ */
$getAction = $_GET['action'] ?? '';

if ($getAction === 'approve') {
    try {
        db()->prepare("
            UPDATE progress_reports
            SET status = 'approved', reviewed_by = ?, review_date = NOW()
            WHERE progress_id = ?
        ")->execute([$user['user_id'] ?? 1, $rid]);
        db()->prepare("INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks) VALUES (?, 'Approve Progress', 'progress_reports', ?, ?)")
            ->execute([$user['user_id'] ?? 1, $rid, 'Approved via quick action']);
        header("Location: progress_details.php?id=$rid&msg=approved");
        exit;
    } catch (Throwable $e) {
        $flashType = 'err';
        $flash = 'Could not approve: ' . $e->getMessage();
    }
} elseif ($getAction === 'return') {
    /* Don't mutate — just signal the form to prefill "returned" */
    $prefillReturn = true;
} elseif (isset($_GET['msg']) && $_GET['msg'] === 'approved') {
    $flash = 'Report approved.';
    $flashType = 'ok';
}

/* ------------------------------------------------------------------
 * Handle POST (review / edit / delete)
 * ------------------------------------------------------------------ */
$postedAction = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['action'] ?? '') : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $postedAction === 'delete') {
    try {
        db()->prepare("DELETE FROM progress_reports WHERE progress_id = ?")->execute([$rid]);
        db()->prepare("INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks) VALUES (?, 'Delete Progress', 'progress_reports', ?, ?)")
            ->execute([$user['user_id'] ?? 1, $rid, "Deleted progress report #$rid"]);
        header('Location: progress.php');
        exit;
    } catch (Throwable $e) {
        $dbErrors[] = 'Could not delete: ' . $e->getMessage();
        $flashType = 'err';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $postedAction === 'review') {
    $newStatus    = $_POST['status']           ?? 'pending';
    $remarks      = trim($_POST['remarks']     ?? '');
    $activity     = trim($_POST['activity']    ?? '');
    $description  = trim($_POST['description'] ?? '');
    $work_date    = trim($_POST['work_date']   ?? '');
    $percentRaw   = $_POST['percent_complete'] ?? '';
    $percent      = ($percentRaw === '') ? null : (float)$percentRaw;

    $validStatuses = ['pending', 'approved', 'rejected', 'returned'];

    if ($activity === '')                                       $dbErrors[] = 'Activity is required.';
    if ($work_date === '' || !strtotime($work_date))            $dbErrors[] = 'A valid work date is required.';
    if (!in_array($newStatus, $validStatuses, true))            $dbErrors[] = 'Invalid status.';
    if ($percent !== null && ($percent < 0 || $percent > 100))  $dbErrors[] = 'Percent complete must be between 0 and 100.';
    if (in_array($newStatus, ['returned', 'rejected'], true) && $remarks === '') {
        $dbErrors[] = 'A remark is required when returning or rejecting a report.';
    }

    if (!$dbErrors) {
        try {
            /* Was anything review-relevant changed? */
            $before = db()->prepare("SELECT status, remarks FROM progress_reports WHERE progress_id = ?");
            $before->execute([$rid]);
            $prev = $before->fetch();

            $isReview   = in_array($newStatus, ['approved', 'returned', 'rejected'], true);
            $setReview  = $isReview;
            $setRemark  = $setReview || $remarks !== ($prev['remarks'] ?? '');

            $sql = "UPDATE progress_reports
                    SET activity = ?, description = ?, work_date = ?, percent_complete = ?, status = ?";
            $params = [$activity, $description, $work_date, $percent, $newStatus];

            if ($setReview) {
                $sql .= ", reviewed_by = ?, review_date = NOW()";
                $params[] = $user['user_id'] ?? 1;
            }
            if ($setRemark) {
                $sql .= ", remarks = ?";
                $params[] = $remarks;
            }
            $sql .= " WHERE progress_id = ?";
            $params[] = $rid;

            db()->prepare($sql)->execute($params);

            /* Build an audit remark */
            $auditAction = 'Update Progress';
            if ($setReview && $newStatus !== ($prev['status'] ?? '')) {
                $auditAction = match ($newStatus) {
                    'approved' => 'Approve Progress',
                    'returned' => 'Return Progress',
                    'rejected' => 'Reject Progress',
                    default    => 'Update Progress',
                };
            }
            $auditRemark = "$auditAction for \"$activity\"";
            if ($setReview && $remarks !== '') {
                $auditRemark .= " · remarks: \"$remarks\"";
            }
            if ($percent !== null) {
                $auditRemark .= " · " . (int)round($percent) . '% complete';
            }
            db()->prepare("INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks) VALUES (?, ?, 'progress_reports', ?, ?)")
                ->execute([$user['user_id'] ?? 1, $auditAction, $rid, $auditRemark]);

            $flash = match ($auditAction) {
                'Approve Progress' => 'Report approved.',
                'Return Progress'  => 'Report returned to staff for changes.',
                'Reject Progress'  => 'Report rejected.',
                default            => 'Report updated.',
            };
            $flashType = 'ok';
        } catch (Throwable $e) {
            $dbErrors[] = 'Database error: ' . $e->getMessage();
            $flashType = 'err';
        }
    } else {
        $flashType = 'err';
    }
}

/* ------------------------------------------------------------------
 * Fetch data
 * ------------------------------------------------------------------ */
try {
    $stmt = db()->prepare("
        SELECT pr.*,
               p.project_name, p.status AS project_status, p.target_end_date,
               p.start_date AS project_start, p.client, p.location,
               su.full_name AS submitter_name, su.username AS submitter_username,
               ru.full_name AS reviewer_name
        FROM progress_reports pr
        JOIN projects p       ON p.project_id   = pr.project_id
        LEFT JOIN users su    ON su.user_id     = pr.submitted_by
        LEFT JOIN users ru    ON ru.user_id     = pr.reviewed_by
        WHERE pr.progress_id = ?
    ");
    $stmt->execute([$rid]);
    $report = $stmt->fetch();
    if (!$report) { header('Location: progress.php'); exit; }
} catch (Throwable $e) { die('Database error.'); }

/* Project context: current approved progress + other approved reports */
$projectApproved = 0;
$otherApproved = [];
try {
    $p = db()->prepare("
        SELECT pr.percent_complete, pr.work_date, pr.activity
        FROM progress_reports pr
        WHERE pr.project_id = ?
          AND pr.status = 'approved'
          AND pr.percent_complete IS NOT NULL
          AND pr.progress_id <> ?
        ORDER BY pr.work_date DESC, pr.progress_id DESC
        LIMIT 6
    ");
    $p->execute([$report['project_id'], $rid]);
    $otherApproved = $p->fetchAll();

    $cur = db()->prepare("
        SELECT COALESCE(pr.percent_complete, 0) AS pct
        FROM progress_reports pr
        WHERE pr.project_id = ?
          AND pr.status = 'approved'
          AND pr.percent_complete IS NOT NULL
        ORDER BY pr.work_date DESC, pr.progress_id DESC
        LIMIT 1
    ");
    $cur->execute([$report['project_id']]);
    $projectApproved = (float)($cur->fetchColumn() ?: 0);
} catch (Throwable $e) { $dbErrors[] = $e->getMessage(); }

/* Audit trail for this report */
$audit = [];
try {
    $a = db()->prepare("
        SELECT a.action, a.entity_name, a.remarks, a.created_at, u.full_name
        FROM audit_log a
        LEFT JOIN users u ON u.user_id = a.user_id
        WHERE a.entity_name = 'progress_reports' AND a.record_id = ?
        ORDER BY a.log_id DESC
        LIMIT 12
    ");
    $a->execute([$rid]);
    $audit = $a->fetchAll();
} catch (Throwable $e) { $dbErrors[] = $e->getMessage(); }

/* ---- derived values ---- */
[$badgeCls, $statusLabel] = prog_badge($report['status']);
$pct        = $report['percent_complete'] !== null ? (float)$report['percent_complete'] : 0;
$pctInt     = (int)round(max(0, min(100, $pct)));
$isPending  = $report['status'] === 'pending';
$isReviewed = in_array($report['status'], ['approved', 'returned', 'rejected'], true);

/* Would this report become the project's displayed % if approved? */
$wouldBecomeLatest = $report['work_date'] >= ($otherApproved[0]['work_date'] ?? '0000-00-00');
$futureApprovedPct = ($wouldBecomeLatest && $report['percent_complete'] !== null) ? $pctInt : (int)$projectApproved;
$progressDelta     = $futureApprovedPct - (int)$projectApproved;

/* Form fallback (POST > existing) */
$prefillStatus = $prefillReturn ?? false ? 'returned' : $report['status'];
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

/* ---- SQL payloads for the SQL panels ---- */
$SQL = [
  'report' => ['tables' => ['progress_reports', 'projects', 'users'], 'sql' => trim(<<<SQL
SELECT pr.*, p.project_name, p.status AS project_status,
       p.target_end_date, p.start_date AS project_start, p.client, p.location,
       su.full_name AS submitter_name, su.username AS submitter_username,
       ru.full_name AS reviewer_name
FROM progress_reports pr
JOIN projects p       ON p.project_id   = pr.project_id
LEFT JOIN users su    ON su.user_id     = pr.submitted_by
LEFT JOIN users ru    ON ru.user_id     = pr.reviewed_by
WHERE pr.progress_id = {$rid}
SQL)],
  'approved' => ['tables' => ['progress_reports'], 'sql' => trim(<<<SQL
SELECT pr.percent_complete, pr.work_date, pr.activity
FROM progress_reports pr
WHERE pr.project_id = {$report['project_id']}
  AND pr.status = 'approved'
  AND pr.percent_complete IS NOT NULL
  AND pr.progress_id <> {$rid}
ORDER BY pr.work_date DESC, pr.progress_id DESC
LIMIT 6
SQL)],
  'audit' => ['tables' => ['audit_log', 'users'], 'sql' => trim(<<<SQL
SELECT a.action, a.entity_name, a.remarks, a.created_at, u.full_name
FROM audit_log a
LEFT JOIN users u ON u.user_id = a.user_id
WHERE a.entity_name = 'progress_reports' AND a.record_id = {$rid}
ORDER BY a.log_id DESC
LIMIT 12
SQL)],
];

/* ---- UI pieces ---- */
function sqlbtn(): string {
    return '<button class="sqlbtn" type="button" aria-expanded="false" title="Show the SQL behind this section">' . ico('code') . 'SQL</button>';
}
function sqlbox(array $queries): string {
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
        'trending'  => '<path d="M23 6l-9.5 9.5-5-5L1 18"/>',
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
<title><?= h($report['activity']) ?> | ARCHION</title>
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
.hero-stripe.pending{background:var(--warn)}
.hero-stripe.approved{background:var(--lime-d)}
.hero-stripe.rejected{background:var(--err)}
.hero-stripe.returned{background:var(--err)}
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

/* progress strip */
.progress-strip{margin-top:6px}
.progress-strip-meta{display:flex;justify-content:space-between;align-items:flex-end;margin-bottom:6px;font-size:.8rem;font-weight:700;color:var(--muted)}
.progress-strip-meta b{font-size:1rem;color:var(--ink);font-weight:800;line-height:1}
.bar{height:8px;border-radius:999px;background:var(--grey);overflow:hidden;position:relative}
.bar i{display:block;height:100%;border-radius:999px;background:var(--lime-d);transition:width .8s ease}
.bar i.late{background:var(--err)}
.bar i.warn{background:var(--warn)}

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
.form-group label .req{color:var(--err)}
.form-group label .hint{font-size:.72rem;font-weight:500;color:var(--muted)}
.form-control{width:100%;font-family:inherit;font-size:.9rem;color:var(--ink);background:var(--paper);border:1px solid var(--line);border-radius:8px;padding:10px 12px;transition:border-color .2s, background .2s}
.form-control:hover{background:#fff}
.form-control:focus{outline:none;border-color:var(--lime-d);background:#fff;box-shadow:0 0 0 3px rgba(198,232,107,.18)}
textarea.form-control{resize:vertical;min-height:100px}
select.form-control{cursor:pointer}
.form-help{font-size:.76rem;color:var(--muted);line-height:1.4}

/* review actions bar */
.review-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:18px;padding-top:18px;border-top:1px solid var(--line)}
.review-actions .btn{flex:none}
.review-actions .btn-outline{background:#fff;color:var(--ink);border:1px solid var(--line)}
.review-actions .btn-outline:hover{background:var(--paper)}
.review-actions .btn-danger-soft{background:transparent;color:var(--err);border:1px solid var(--err-border)}
.review-actions .btn-danger-soft:hover{background:var(--err-bg);border-color:var(--err)}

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

/* description block */
.desc-block{margin-top:16px;padding:14px;background:var(--paper);border:1px solid var(--line);border-radius:10px}
.desc-label{font-size:.72rem;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.03em;margin-bottom:4px}
.desc-body{font-size:.9rem;color:var(--ink);line-height:1.55;white-space:pre-line}
.desc-body.empty{color:var(--muted);font-style:italic}

/* note / info */
.note{display:flex;align-items:flex-start;gap:10px;padding:12px 14px;font-size:.84rem;border-radius:10px;margin-top:14px}
.note svg{width:16px;height:16px;flex:none;margin-top:1px}
.note.info{background:var(--paper);border:1px solid var(--line);color:var(--muted)}
.note.warn{background:var(--warn-bg);border:1px solid #f4dfa7;color:var(--warn)}
.note.ok{background:var(--ok-bg);border:1px solid var(--lime-d);color:var(--ok-ink)}
.note b{color:inherit;font-weight:800}

/* prior approved list */
.prior-list{display:grid;gap:8px;margin-top:8px}
.prior-item{display:flex;align-items:center;gap:10px;padding:8px 10px;background:var(--paper);border:1px solid var(--line);border-radius:8px;font-size:.82rem}
.prior-item .t{flex:1;min-width:0}
.prior-item .t strong{display:block;font-weight:700;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.prior-item .t small{display:block;color:var(--muted);font-size:.74rem}
.prior-item .pct{font-weight:800;color:var(--ink);flex:none}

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

/* submitter chip */
.assignee{display:inline-flex;align-items:center;gap:6px;padding:2px 8px 2px 3px;border-radius:999px;background:var(--paper);border:1px solid var(--line);font-size:.78rem;font-weight:600;color:var(--ink);max-width:100%;overflow:hidden}
.assignee .as-avatar{width:20px;height:20px;border-radius:50%;background:var(--forest);color:var(--lime);display:grid;place-items:center;font-size:.62rem;font-weight:800;flex:none}
.assignee .as-name{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}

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
  .side,.topbar,.scrim,.sqlbtn,.sql,.hero-actions,.iconbtn,.danger-zone,.review-actions{display:none!important}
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
                <?php $on = $href === 'progress.php'; ?>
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
        <a href="progress.php">Daily progress</a>
        <span class="sep">/</span>
        <a href="project_details.php?id=<?= (int)$report['project_id'] ?>"><?= h($report['project_name']) ?></a>
        <span class="sep">/</span>
        <strong><?= h($report['activity']) ?></strong>
    </div>
    <button class="pillbtn" id="printBtn" type="button" title="Print this report"><?= ico('print') ?><span>Print</span></button>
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
                <strong>Please fix the following error(s):</strong><br>
                <?= h(implode(' ', $dbErrors)) ?>
            </div>
        </div>
    <?php endif; ?>

    <!-- ---------- HERO ---------- -->
    <section class="hero" aria-labelledby="taskTitle">
        <div class="hero-stripe <?= h($report['status']) ?>"></div>
        <div class="hero-body">
            <div class="hero-head">
                <div style="min-width:0">
                    <h1 id="taskTitle"><?= h($report['activity']) ?></h1>
                    <div class="hero-meta">
                        <span><?= ico('projects') ?><a href="project_details.php?id=<?= (int)$report['project_id'] ?>" style="color:var(--ink);font-weight:700;text-decoration:underline;text-decoration-color:var(--line)"><?= h($report['project_name']) ?></a></span>
                        <span><?= ico('calendar') ?>Work date <?= h(dfmt($report['work_date'])) ?></span>
                        <?php if (!empty($report['submitter_name'])): ?>
                            <span class="assignee">
                                <span class="as-avatar"><?= h(user_initials($report['submitter_name'])) ?></span>
                                <span class="as-name"><?= h($report['submitter_name']) ?></span>
                            </span>
                        <?php endif; ?>
                        <span class="badge <?= $badgeCls ?>"><?= h($statusLabel) ?></span>
                    </div>
                </div>
                <div class="hero-actions">
                    <?php if ($report['status'] !== 'approved'): ?>
                        <a class="btn small" href="progress_details.php?id=<?= $rid ?>&action=approve"
                           onclick="return confirm('Approve this progress report? This will update the project\'s overall progress.');">
                            <?= ico('check') ?>Approve
                        </a>
                    <?php endif; ?>
                    <?php if (!in_array($report['status'], ['returned','rejected'], true)): ?>
                        <a class="btn outline small" href="progress_details.php?id=<?= $rid ?>&action=return">
                            <?= ico('warning') ?>Return for changes
                        </a>
                    <?php endif; ?>
                    <a class="btn outline small" href="progress.php"><?= ico('arrow-left') ?>All reports</a>
                </div>
            </div>

            <div class="progress-strip">
                <div class="progress-strip-meta">
                    <span>Reported completion</span>
                    <b><?= $pctInt ?>%</b>
                </div>
                <div class="bar" role="progressbar" aria-valuenow="<?= $pctInt ?>" aria-valuemin="0" aria-valuemax="100">
                    <i class="<?= in_array($report['status'], ['rejected','returned'], true) ? 'late' : ($report['status'] === 'pending' ? 'warn' : '') ?>" style="width:<?= $pctInt ?>%"></i>
                </div>
            </div>
        </div>
    </section>

    <!-- ---------- KPI strip ---------- -->
    <section class="kpis" aria-label="Key progress figures">
        <article class="kpi">
            <span class="lbl"><?= ico('trending') ?>This report</span>
            <span class="val"><?= $pctInt ?>%</span>
            <span class="foot"><?= $report['percent_complete'] !== null ? 'Reported completion' : 'No percent recorded' ?></span>
        </article>
        <article class="kpi">
            <span class="lbl"><?= ico('projects') ?>Project approved</span>
            <span class="val"><?= (int)$projectApproved ?>%</span>
            <span class="foot">Latest approved report on record</span>
        </article>
        <article class="kpi">
            <span class="lbl"><?= ico('clock') ?>Submitted</span>
            <span class="val" style="font-size:1.2rem"><?= h(ago($report['submitted_at'])) ?></span>
            <span class="foot"><?= h(dfmt($report['submitted_at'])) ?></span>
        </article>
        <article class="kpi">
            <span class="lbl"><?= ico('users') ?>Reviewer</span>
            <?php if ($report['reviewer_name']): ?>
                <span class="val" style="font-size:1.05rem"><?= h($report['reviewer_name']) ?></span>
                <span class="foot">Reviewed <?= h(ago($report['review_date'])) ?></span>
            <?php else: ?>
                <span class="val muted" style="font-size:1.15rem">Not yet reviewed</span>
                <span class="foot">Waiting for an Admin to act</span>
            <?php endif; ?>
        </article>
    </section>

    <!-- ---------- Review form + Project context ---------- -->
    <div class="split">
        <section class="card host" id="review" aria-labelledby="reviewTitle">
            <div class="card-head">
                <div><h2 id="reviewTitle">Review & Edit</h2><p>Approve, return, or fix typos in this report</p></div>
                <div class="head-r"><?= sqlbtn() ?></div>
            </div>

            <?php if ($report['status'] === 'approved' && $wouldBecomeLatest && $progressDelta !== 0): ?>
                <div class="note warn">
                    <?= ico('warning') ?>
                    <div>
                        <b>Approving an edited version would shift the project.</b><br>
                        The project currently shows <b><?= (int)$projectApproved ?>%</b>. If the current percent (<b><?= $pctInt ?>%</b>) is saved as approved,
                        the project will display <b><?= $futureApprovedPct ?>%</b>
                        (<?= $progressDelta > 0 ? '+' : '' ?><?= $progressDelta ?> pts).
                    </div>
                </div>
            <?php elseif (!$wouldBecomeLatest && $report['percent_complete'] !== null && $report['status'] !== 'approved'): ?>
                <div class="note info">
                    <?= ico('info') ?>
                    <div>
                        This report is dated <b><?= h(dfmt($report['work_date'])) ?></b> but there is already a later approved report on
                        <b><?= h(dfmt($otherApproved[0]['work_date'] ?? '')) ?></b>. Approving it will <b>not</b> change the project's current
                        <b><?= (int)$projectApproved ?>%</b> displayed progress.
                    </div>
                </div>
            <?php endif; ?>

            <form method="POST" action="progress_details.php?id=<?= $rid ?>" id="reviewForm" style="margin-top:16px">
                <input type="hidden" name="action" value="review">

                <div class="form-grid">
                    <div class="form-group full">
                        <label for="activity">Activity <span class="req">*</span></label>
                        <input type="text" id="activity" name="activity" class="form-control" required
                               value="<?= h($v('activity', $report['activity'])) ?>">
                    </div>

                    <div class="form-group">
                        <label for="work_date">Work date <span class="req">*</span></label>
                        <input type="date" id="work_date" name="work_date" class="form-control" required
                               value="<?= h($v('work_date', $report['work_date'])) ?>">
                    </div>

                    <div class="form-group">
                        <label for="percent_complete">Percent complete <span class="hint">0–100</span></label>
                        <input type="number" id="percent_complete" name="percent_complete" class="form-control"
                               min="0" max="100" step="0.01"
                               value="<?= h($v('percent_complete', $report['percent_complete'] !== null ? (string)$pct : '')) ?>">
                    </div>

                    <div class="form-group full">
                        <label for="description">Description</label>
                        <textarea id="description" name="description" class="form-control"><?= h($v('description', $report['description'])) ?></textarea>
                    </div>

                    <div class="form-group full">
                        <label for="status">
                            Review status <span class="req">*</span>
                            <span class="hint">
                                <?php if ($prefillReturn ?? false): ?>
                                    Pre-selected "Returned" — add a remark to explain.
                                <?php endif; ?>
                            </span>
                        </label>
                        <select id="status" name="status" class="form-control" required>
                            <?php $curStatus = $v('status', $prefillStatus); ?>
                            <option value="pending"  <?= $curStatus === 'pending'  ? 'selected' : '' ?>>Pending — leave in queue</option>
                            <option value="approved" <?= $curStatus === 'approved' ? 'selected' : '' ?>>Approved</option>
                            <option value="returned" <?= $curStatus === 'returned' ? 'selected' : '' ?>>Returned for changes</option>
                            <option value="rejected" <?= $curStatus === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                        </select>
                        <div class="form-help">Choosing "Returned" or "Rejected" requires a remark.</div>
                    </div>

                    <div class="form-group full">
                        <label for="remarks">
                            Remarks
                            <span class="hint">Visible to the submitter when returned</span>
                        </label>
                        <textarea id="remarks" name="remarks" class="form-control"
                                  placeholder="e.g. Please add photos of the completed slab pour and clarify the cement used."><?= h($v('remarks', $report['remarks'] ?? '')) ?></textarea>
                    </div>
                </div>

                <div class="review-actions">
                    <button type="submit" class="btn small"><?= ico('check') ?>Save Changes</button>
                    <?php if ($report['status'] !== 'approved'): ?>
                        <button type="button" class="btn btn-outline small" onclick="quickStatus('approved')"><?= ico('check') ?>Approve</button>
                    <?php endif; ?>
                    <button type="button" class="btn btn-outline small" onclick="quickStatus('returned')"><?= ico('warning') ?>Return</button>
                    <button type="button" class="btn btn-danger-soft small" onclick="quickStatus('rejected')"><?= ico('x') ?>Reject</button>
                    <a href="progress.php" class="btn btn-outline small" style="margin-left:auto">Cancel</a>
                </div>
            </form>

            <div class="danger-zone">
                <div>
                    <h3><?= ico('trash') ?>Delete report</h3>
                    <p>This permanently removes the report. It cannot be undone. Audit history about it is kept in the audit trail.</p>
                </div>
                <form method="POST" action="progress_details.php?id=<?= $rid ?>" onsubmit="return confirm('Delete this progress report?\n\nThis cannot be undone.');">
                    <input type="hidden" name="action" value="delete">
                    <button type="submit" class="btn danger small"><?= ico('trash') ?>Delete report</button>
                </form>
            </div>

            <?= sqlbox([$SQL['report']]) ?>
        </section>

        <section class="card host" aria-labelledby="ctxTitle">
            <div class="card-head">
                <div><h2 id="ctxTitle">Project context</h2><p>What this report sits in front of</p></div>
                <div class="head-r"><span class="chip <?= $report['project_status'] === 'ongoing' ? 'ok' : ($report['project_status'] === 'on_hold' ? 'warn' : '') ?>"><?= h(nice($report['project_status'])) ?></span></div>
            </div>

            <div class="project-block">
                <div class="project-title">
                    <a href="project_details.php?id=<?= (int)$report['project_id'] ?>"><?= h($report['project_name']) ?></a>
                </div>
                <div class="project-meta">
                    <span><?= ico('calendar') ?>Target <?= h(dfmt($report['target_end_date'])) ?></span>
                    <?php if (!empty($report['client'])): ?><span><?= ico('users') ?><?= h($report['client']) ?></span><?php endif; ?>
                    <?php if (!empty($report['location'])): ?><span><?= ico('location') ?><?= h($report['location']) ?></span><?php endif; ?>
                </div>
            </div>

            <div class="kv" style="margin-top:20px;padding-top:18px;border-top:1px solid var(--line)">
                <div class="item"><span>Submitted by</span><b><?= h($report['submitter_name'] ?: 'Unknown') ?></b></div>
                <div class="item"><span>Submitted at</span><b><?= h(dfmt($report['submitted_at'])) ?></b></div>
                <div class="item"><span>Project progress</span><b><?= (int)$projectApproved ?>% approved</b></div>
                <div class="item"><span>Report ID</span><b>#<?= (int)$rid ?></b></div>
            </div>

            <?php if (!empty($report['description'])): ?>
                <div class="desc-block">
                    <div class="desc-label">Submitted description</div>
                    <div class="desc-body"><?= h($report['description']) ?></div>
                </div>
            <?php else: ?>
                <div class="desc-block">
                    <div class="desc-label">Submitted description</div>
                    <div class="desc-body empty">No description provided.</div>
                </div>
            <?php endif; ?>

            <div class="card-head" style="margin-top:22px;margin-bottom:8px">
                <div>
                    <h3 style="font-size:.78rem;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.04em">Other approved reports</h3>
                    <p style="font-size:.76rem;color:var(--muted);margin-top:2px">Approving an older report will not override these.</p>
                </div>
                <div class="head-r"><?= sqlbtn() ?></div>
            </div>
            <?php if (!$otherApproved): ?>
                <div class="empty" style="margin:0">No other approved reports on this project yet.</div>
            <?php else: ?>
                <div class="prior-list">
                    <?php foreach ($otherApproved as $o): ?>
                        <div class="prior-item">
                            <div class="t">
                                <strong><?= h($o['activity']) ?></strong>
                                <small><?= h(dfmt($o['work_date'])) ?></small>
                            </div>
                            <span class="pct"><?= (int)round($o['percent_complete']) ?>%</span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?= sqlbox([$SQL['approved']]) ?>
        </section>
    </div>

    <!-- ---------- Audit ---------- -->
    <section class="card host" aria-labelledby="aTitle">
        <div class="card-head">
            <div><h2 id="aTitle">Activity</h2><p>Audit log entries for this report</p></div>
            <div class="head-r"><?= sqlbtn() ?></div>
        </div>
        <div class="rows">
        <?php if (!$audit): ?>
            <div class="empty">No activity recorded yet. Reviews and edits will appear here.</div>
        <?php endif; ?>
        <?php foreach ($audit as $a):
            $bad = stripos($a['action'], 'delete') !== false || stripos($a['action'], 'reject') !== false || stripos($a['action'], 'return') !== false;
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
/* --- Quick status setter on the review form --- */
function quickStatus(status) {
    const sel = document.getElementById('status');
    const form = document.getElementById('reviewForm');
    if (!sel || !form) return;

    sel.value = status;

    if (status === 'returned' || status === 'rejected') {
        const r = document.getElementById('remarks');
        if (r && !r.value.trim()) {
            r.focus();
            r.scrollIntoView({ behavior: 'smooth', block: 'center' });
            return; // let the user type a reason before submitting
        }
    }

    if (status === 'approved' && !confirm('Approve this progress report?')) return;
    form.submit();
}

/* --- Sidebar + SQL toggles --- */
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

/* --- Scroll to the review form when ?action=return is used --- */
<?php if ($prefillReturn ?? false): ?>
document.addEventListener('DOMContentLoaded', () => {
  const el = document.getElementById('review');
  if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
  const r = document.getElementById('remarks');
  if (r) r.focus();
});
<?php endif; ?>
</script>
</body>
</html>