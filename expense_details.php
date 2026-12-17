<?php
/*
 * ARCHION Staff: Expense Details
 * Full read-out of one expense claim owned by the signed-in Staff user.
 * Mirrors admin/progress_details.php — hero + KPI strip + split context + audit.
 *
 * Read-only. All write actions funnel back through expenses.php so the
 * approval workflow stays in one place.
 *
 * Sidebar is identical to the Staff dashboard/expenses/projects pages
 * (Overview · Project information · My work · Reports) so navigation stays
 * consistent when clicking "View details" from the expenses list.
 */
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/database.php';
$user = require_role('Staff');

if (session_status() !== PHP_SESSION_ACTIVE) session_start();

/* ---------- identity ---------- */
$uid       = (int)($user['id'] ?? $user['user_id'] ?? 0);
$userName  = trim((string)($user['name'] ?? 'Staff'));
$nameParts = preg_split('/\s+/', $userName, -1, PREG_SPLIT_NO_EMPTY) ?: ['Staff'];
$initials  = strtoupper(substr($nameParts[0], 0, 1) . (count($nameParts) > 1 ? substr(end($nameParts), 0, 1) : ''));
$today     = date('l, F j, Y');
$year      = date('Y');

/* ---------- helpers ---------- */
function st_e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function st_money($v): string { return '₱' . number_format((float)$v, 2); }
function st_date(?string $d): string { return $d ? date('M j, Y', strtotime($d)) : '—'; }
function st_datetime(?string $d): string { return $d ? date('M j, Y · g:i A', strtotime($d)) : '—'; }
function st_nice(string $v): string { return ucfirst(str_replace('_', ' ', $v)); }

function st_ago($ts): string {
    if (!$ts) return '—';
    $d = time() - strtotime($ts);
    if ($d < 60) return 'just now';
    if ($d < 3600) return floor($d / 60) . ' min ago';
    if ($d < 86400) return floor($d / 3600) . ' h ago';
    return floor($d / 86400) . ' d ago';
}

function st_status_class(string $status): string {
    return [
        'approved' => 'ok',
        'pending'  => 'warn',
        'returned' => 'bad',
        'rejected' => 'bad',
    ][$status] ?? '';
}

function prog_badge(?string $status): array {
    return match ($status) {
        'approved' => ['ok',   'Approved'],
        'pending'  => ['warn', 'Pending review'],
        'returned' => ['bad',  'Returned for correction'],
        'rejected' => ['bad',  'Rejected'],
        default    => ['',     $status ? st_nice($status) : '—'],
    };
}

function cat_slug(string $cat): string {
    static $map = [
        'materials' => 'materials', 'labor' => 'labor',
        'equipment rental' => 'equipment_rental', 'fuel' => 'fuel',
        'food & beverage' => 'food_beverage', 'food and beverage' => 'food_beverage',
        'repairs & maintenance' => 'repairs_maintenance',
        'repairs and maintenance' => 'repairs_maintenance',
        'transportation' => 'transportation', 'utilities' => 'utilities',
    ];
    return $map[strtolower(trim($cat))] ?? 'other';
}

function st_receipt_column(PDO $pdo, string $table): ?string {
    static $cache = [];
    if (array_key_exists($table, $cache)) return $cache[$table];
    $cache[$table] = null;
    try {
        $st = $pdo->prepare(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t
                AND (COLUMN_NAME LIKE '%attach%' OR COLUMN_NAME LIKE '%photo%'
                     OR COLUMN_NAME LIKE '%image%'  OR COLUMN_NAME LIKE '%evidence%'
                     OR COLUMN_NAME LIKE '%receipt%')
              LIMIT 1"
        );
        $st->execute([':t' => $table]);
        $col = (string)$st->fetchColumn();
        if ($col !== '' && preg_match('/^[A-Za-z0-9_]+$/', $col)) $cache[$table] = $col;
    } catch (Throwable $e) {}
    return $cache[$table];
}

function st_receipt_href(string $v): string {
    $v = trim($v);
    if ($v === '') return '';
    if (preg_match('#^\s*(javascript|vbscript):#i', $v)) return '';
    if (preg_match('#^\s*data:#i', $v)
        && !preg_match('#^data:(image/(jpeg|jpg|png|webp|gif)|application/pdf);base64,#i', $v)) {
        return '';
    }
    return $v;
}

function st_is_image(string $url): bool {
    if (preg_match('#^data:image/#i', $url)) return true;
    return (bool)preg_match('#\.(jpe?g|png|webp|gif)(\?|$)#i', $url);
}

function st_icon(string $name): string {
    static $p = [
        'dashboard' => '<rect x="3" y="3" width="7" height="9"/><rect x="14" y="3" width="7" height="5"/><rect x="14" y="12" width="7" height="9"/><rect x="3" y="16" width="7" height="5"/>',
        'progress'  => '<path d="M3 17l6-6 4 4 8-8M15 7h6v6"/>',
        'materials' => '<path d="M21 8l-9-5-9 5v8l9 5 9-5z"/><path d="M3 8l9 5 9-5M12 13v8"/>',
        'expenses'  => '<path d="M3 7a2 2 0 0 1 2-2h14v4M3 7v12a2 2 0 0 0 2 2h16V9H5a2 2 0 0 1-2-2zM16 15h2"/>',
        'projects'  => '<path d="M3 21h18M5 21V7l7-4 7 4v14M9 9h1M14 9h1M9 13h1M14 13h1M9 17h6"/>',
        'schedule'  => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'workers'   => '<circle cx="9" cy="8" r="3.2"/><path d="M3 20v-1a5 5 0 0 1 5-5h2a5 5 0 0 1 5 5v1M16 4.5a3.2 3.2 0 0 1 0 6M21 20v-1a5 5 0 0 0-3.5-4.8"/>',
        'equipment' => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9L7 7M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1"/>',
        'reports'   => '<path d="M6 3h9l4 4v14H6z"/><path d="M14 3v5h5M9 13h7M9 17h7M9 9h2"/>',
        'clipboard' => '<rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4.5h6M9 10h6M9 14h6M9 18h3"/><path d="M9 3h6v3H9z"/>',
        'logout'    => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
        'menu'      => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'warning'   => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01"/>',
        'check'     => '<path d="M20 6L9 17l-5-5"/>',
        'calendar'  => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'edit'      => '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4z"/>',
        'copy'      => '<rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
        'trash'     => '<polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>',
        'clip'      => '<path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/>',
        'print'     => '<path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2M6 14h12v8H6z"/>',
        'arrow-left'=> '<path d="M19 12H5M12 19l-7-7 7-7"/>',
        'clock'     => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
        'user'      => '<circle cx="12" cy="8" r="4"/><path d="M4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1"/>',
        'location'  => '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>',
        'info'      => '<circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/>',
        'history'   => '<path d="M3 12a9 9 0 1 0 9-9 9 9 0 0 0-6.36 2.64L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l4 2"/>',
        'trending'  => '<path d="M23 6l-9.5 9.5-5-5L1 18"/>',
        'file'      => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/>',
        'cat_materials'           => '<path d="M21 8l-9-5-9 5v8l9 5 9-5z"/><path d="M3 8l9 5 9-5M12 13v8"/>',
        'cat_labor'               => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
        'cat_equipment_rental'    => '<path d="M1 3h15v13H1zM16 8h4l3 3v5h-7V8z"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/>',
        'cat_fuel'                => '<path d="M12 2.69l5.66 5.66a8 8 0 1 1-11.31 0z"/>',
        'cat_food_beverage'       => '<path d="M18 8h1a4 4 0 0 1 0 8h-1M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8zM6 1v3M10 1v3M14 1v3"/>',
        'cat_repairs_maintenance' => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
        'cat_transportation'      => '<path d="M14 16H9m10 0h4v-3.76a2 2 0 0 0-1.11-1.79l-1.78-.9A2 2 0 0 1 19 7.76V6a2 2 0 0 0-2-2H7a2 2 0 0 0-2 2v1.76a2 2 0 0 1-1.11 1.79l-1.78.9A2 2 0 0 0 1 12.24V16h4"/><circle cx="6.5" cy="16.5" r="2.5"/><circle cx="17.5" cy="16.5" r="2.5"/>',
        'cat_utilities'           => '<path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/>',
        'cat_other'               => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$name] ?? '') . '</svg>';
}

/* ---------- resolve id + fetch (ownership scoped) ---------- */
$eid = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$eid || $eid <= 0) { header('Location: expenses.php'); exit; }

$expense  = null;
$audit    = [];
$siblings = [];
$dbError  = false;

try {
    $pdo = db();
    $receiptCol    = st_receipt_column($pdo, 'expenses');
    $receiptSelect = $receiptCol ? ", ex.`$receiptCol` AS receipt_ref" : ", NULL AS receipt_ref";

    $st = $pdo->prepare(
        "SELECT ex.expense_id, ex.project_id, ex.expense_date, ex.category, ex.amount,
                ex.description, ex.status, ex.remarks, ex.submitted_at,
                ex.reviewed_by, ex.review_date,
                su.full_name AS submitter_name,
                ru.full_name AS reviewer_name,
                p.project_name, p.location, p.client, p.status AS project_status,
                p.start_date AS project_start, p.target_end_date
                $receiptSelect
           FROM expenses ex
           JOIN projects p ON p.project_id = ex.project_id
           LEFT JOIN users su ON su.user_id = ex.submitted_by
           LEFT JOIN users ru ON ru.user_id = ex.reviewed_by
          WHERE ex.expense_id = :id AND ex.submitted_by = :u"
    );
    $st->execute([':id' => $eid, ':u' => $uid]);
    $expense = $st->fetch(PDO::FETCH_ASSOC) ?: null;

    if (!$expense) { header('Location: expenses.php'); exit; }

    /* Audit trail for this claim */
    try {
        $a = $pdo->prepare(
            "SELECT a.action, a.entity_name, a.remarks, a.created_at, u.full_name
               FROM audit_log a
               LEFT JOIN users u ON u.user_id = a.user_id
              WHERE a.entity_name = 'expenses' AND a.record_id = ?
              ORDER BY a.log_id DESC
              LIMIT 20"
        );
        $a->execute([$eid]);
        $audit = $a->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $ex) {
        error_log('[CWIMS Staff expense details] audit: ' . $ex->getMessage());
    }

    /* Other claims by this staff member on the same project */
    try {
        $s = $pdo->prepare(
            "SELECT status, COUNT(*) AS n, SUM(amount) AS total
               FROM expenses
              WHERE submitted_by = ? AND project_id = ? AND expense_id <> ?
              GROUP BY status"
        );
        $s->execute([$uid, (int)$expense['project_id'], $eid]);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $siblings[$r['status']] = ['n' => (int)$r['n'], 'total' => (float)$r['total']];
        }
    } catch (Throwable $ex) {
        error_log('[CWIMS Staff expense details] siblings: ' . $ex->getMessage());
    }

} catch (Throwable $ex) {
    $dbError = true;
    error_log('[CWIMS Staff expense details] ' . $ex->getMessage());
    die('Database error. Please try again.');
}

/* ---------- derived values ---------- */
$isPending   = $expense['status'] === 'pending';
$canFix      = in_array($expense['status'], ['pending','returned','rejected'], true);
$isResubmit  = in_array($expense['status'], ['returned','rejected'], true);
$canCancel   = $isPending;
$receiptHref = !empty($expense['receipt_ref']) ? st_receipt_href((string)$expense['receipt_ref']) : '';
$receiptImg  = $receiptHref !== '' && st_is_image($receiptHref);
$slug        = cat_slug($expense['category']);
[$badgeCls, $statusLabel] = prog_badge($expense['status']);
$publicId    = '#EXP-' . str_pad((string)$expense['expense_id'], 4, '0', STR_PAD_LEFT);

/* ---------- sidebar data (same queries as expenses.php / dashboard.php) ---------- */
$kindPending    = ['progress' => 0, 'material' => 0, 'expense' => 0];
$lateTasks      = 0;
$lowStockCount  = 0;
$equipAttention = 0;
try {
    $navPdo = db();

    $st = $navPdo->prepare(
        "SELECT 'progress' AS kind, COUNT(*) AS n FROM progress_reports  WHERE submitted_by = ? AND status = 'pending'
         UNION ALL
         SELECT 'material',         COUNT(*)      FROM material_requests WHERE submitted_by = ? AND status = 'pending'
         UNION ALL
         SELECT 'expense',          COUNT(*)      FROM expenses          WHERE submitted_by = ? AND status = 'pending'"
    );
    $st->execute([$uid, $uid, $uid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $kindPending[$r['kind']] = (int)$r['n'];

    $st = $navPdo->prepare(
        "SELECT project_id FROM project_staff      WHERE user_id = ?
         UNION
         SELECT project_id FROM progress_reports   WHERE submitted_by = ?
         UNION
         SELECT project_id FROM material_requests  WHERE submitted_by = ?
         UNION
         SELECT project_id FROM expenses           WHERE submitted_by = ?"
    );
    $st->execute([$uid, $uid, $uid, $uid]);
    $navProjectIds = array_values(array_unique(array_map('intval', array_column($st->fetchAll(PDO::FETCH_NUM), 0))));

    if ($navProjectIds) {
        $in = implode(',', array_fill(0, count($navProjectIds), '?'));

        $st = $navPdo->prepare(
            "SELECT COUNT(*) FROM work_schedules s
              WHERE s.project_id IN ($in)
                AND (s.status = 'delayed' OR (s.end_date < CURDATE() AND s.status IN ('planned','in_progress')))"
        );
        $st->execute($navProjectIds);
        $lateTasks = (int)$st->fetchColumn();

        $st = $navPdo->prepare(
            "SELECT COUNT(*) FROM equipment
              WHERE archived_at IS NULL AND (project_id IS NULL OR project_id IN ($in))
                AND `condition` IN ('needs_repair', 'out_of_service')"
        );
        $st->execute($navProjectIds);
        $equipAttention = (int)$st->fetchColumn();
    }

    $lowStockCount = (int)$navPdo->query(
        "SELECT COUNT(*) FROM (SELECT 1 FROM materials
          WHERE archived_at IS NULL AND current_quantity <= reorder_level LIMIT 5) t"
    )->fetchColumn();
} catch (Throwable $ex) {
    error_log('[CWIMS Staff expense details] sidebar: ' . $ex->getMessage());
}

/* ---------- sidebar (identical to the Staff dashboard/expenses) ---------- */
$nav = [
    'Overview' => [['Dashboard', 'dashboard', 'dashboard.php', 0]],
    'Project information' => [
        ['My projects', 'projects',  'projects.php',  0],
        ['Schedules',   'schedule',  'schedules.php', $lateTasks],
        ['Workers',     'workers',   'workers.php',   0],
        ['Materials',   'materials', 'stock.php',     $lowStockCount],
        ['Equipment',   'equipment', 'equipment.php', $equipAttention],
    ],
    'My work' => [
        ['Daily progress',    'progress',  'progress.php',  $kindPending['progress']],
        ['Material requests', 'clipboard', 'materials.php', $kindPending['material']],
        ['Expenses',          'expenses',  'expenses.php',  $kindPending['expense']],
    ],
    'Reports' => [['Reports', 'reports', 'reports.php', 0]],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title><?= st_e($publicId . ' · ' . $expense['category']) ?> | Staff | ARCHION</title>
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
html{scroll-behavior:smooth}
body{font-family:var(--font);color:var(--ink);background:var(--paper);line-height:1.55;overflow-x:hidden}
a{color:inherit;text-decoration:none}
button{font:inherit;cursor:pointer}
svg{display:block}
:focus-visible{outline:3px solid var(--lime-d);outline-offset:3px}
h1,h2,h3{letter-spacing:-.03em;line-height:1.12}
[id]{scroll-margin-top:72px}

::-webkit-scrollbar{width:8px;height:8px}
::-webkit-scrollbar-track{background:transparent}
::-webkit-scrollbar-thumb{background:#d1d5db;border-radius:4px}
::-webkit-scrollbar-thumb:hover{background:#9ca3af}
.side::-webkit-scrollbar-thumb{background:rgba(255,255,255,.2)}

/* ---- shell ---- */
.logo{display:inline-flex;align-items:center;gap:10px;font-weight:800;font-size:1.25rem;letter-spacing:-.02em;color:#fff}
.logo b{width:30px;height:30px;background:var(--lime);color:var(--forest);display:grid;place-items:center;font-size:1rem;clip-path:polygon(0 0,100% 0,100% 100%,0 100%,0 30%,35% 0)}
.app{display:grid;grid-template-columns:268px minmax(0,1fr);min-height:100vh}
.side{position:sticky;top:0;height:100vh;height:100dvh;overflow-y:auto;background:var(--forest);color:#cfd8d2;padding:26px 16px 18px;display:flex;flex-direction:column;gap:22px;isolation:isolate}
.side .shape{position:absolute;z-index:-1;background:rgba(198,232,107,.07);transform:skewX(-35deg);right:-60px;bottom:22%;width:200px;height:90px;pointer-events:none}
.side .logo{padding:0 8px}
.nav-group h3{font-size:.72rem;font-weight:700;color:#8fa096;padding:0 12px 6px}
.nav-group + .nav-group{margin-top:2px}
.nav-item{display:flex;align-items:center;gap:12px;padding:9px 12px;border-radius:8px;font-size:.88rem;font-weight:600;color:#cfd8d2;transition:all .2s}
.nav-item svg{width:18px;height:18px;flex:none}
a.nav-item:hover{background:rgba(255,255,255,.08);color:#fff;transform:translateX(2px)}
.nav-item.on{background:var(--lime);color:var(--forest);box-shadow:0 4px 12px rgba(198,232,107,.2)}
.nav-item .bd{margin-left:auto;background:var(--lime);color:var(--forest);font-size:.7rem;font-weight:800;border-radius:999px;padding:1px 8px}
.nav-item.on .bd{background:var(--forest);color:var(--lime)}
.side-foot{margin-top:auto;border-top:1px solid rgba(255,255,255,.12);padding-top:16px;display:grid;gap:12px}
.who{display:flex;align-items:center;gap:10px;padding:0 4px;min-width:0}
.who strong{display:block;font-size:.86rem;color:#fff;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.who small{color:#8fa096;font-size:.74rem}
.avatar{width:38px;height:38px;border-radius:50%;background:var(--lime);color:var(--forest);display:grid;place-items:center;font-weight:800;font-size:.82rem;flex:none}
.scrim{display:none}

.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .crumb{flex:1;min-width:0;display:flex;align-items:center;gap:8px;font-size:.85rem;font-weight:600;color:var(--muted);overflow:hidden}
.topbar .crumb a{white-space:nowrap}
.topbar .crumb a:hover{color:var(--ink)}
.topbar .crumb .sep{opacity:.5}
.topbar .crumb strong{color:var(--ink);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:800}
.iconbtn{display:none;align-items:center;justify-content:center;border:1px solid #dcdcd8;background:#fff;color:var(--ink);border-radius:8px;padding:9px;box-shadow:var(--shadow-sm);transition:all .2s}
.iconbtn:hover{background:var(--paper);box-shadow:var(--shadow-md)}
.iconbtn svg{width:18px;height:18px}

.btn{display:inline-flex;align-items:center;gap:8px;background:var(--lime);color:var(--ink);font-weight:700;font-size:.85rem;padding:10px 16px;border-radius:8px;transition:all .2s;border:0}
.btn:hover{background:var(--lime-d);box-shadow:0 4px 12px rgba(198,232,107,.3)}
.btn svg{width:16px;height:16px}
.btn.line{background:#fff;color:var(--ink);border:1px solid #dcdcd8;box-shadow:var(--shadow-sm)}
.btn.line:hover{background:var(--paper);box-shadow:var(--shadow-md)}
.btn.ghost{background:transparent;color:#cfd8d2;border:1px solid rgba(255,255,255,.18);box-shadow:none}
.btn.ghost:hover{background:rgba(255,255,255,.07)}
.btn.danger{background:transparent;color:var(--err);border:1px solid var(--err-border)}
.btn.danger:hover{background:var(--err-bg);border-color:var(--err)}
.btn.sm{padding:6px 12px;font-size:.78rem}

.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}

/* ---- hero ---- */
.hero{position:relative;background:#fff;border:1px solid var(--line);border-radius:20px;overflow:hidden;box-shadow:var(--shadow-sm)}
.hero-stripe{height:6px;width:100%}
.hero-stripe.pending{background:var(--warn)}
.hero-stripe.approved{background:var(--lime-d)}
.hero-stripe.returned{background:var(--err)}
.hero-stripe.rejected{background:var(--err)}
.hero-body{padding:clamp(20px,3vw,30px);display:flex;flex-direction:column;gap:16px}
.hero-head{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap}
.hero-head .hero-main{min-width:0;flex:1}
.hero-cat-row{display:flex;align-items:center;gap:10px;margin-bottom:12px;flex-wrap:wrap}
.hero-cat{display:inline-flex;align-items:center;gap:6px;padding:4px 12px 4px 9px;border-radius:999px;font-size:.74rem;font-weight:800;background:var(--grey);color:var(--muted);letter-spacing:.01em}
.hero-cat svg{width:14px;height:14px;flex:none}
.hero-cat[data-cat="materials"]            {background:#e8f1d2;color:#2c4a14}
.hero-cat[data-cat="labor"]                {background:#f0e0e8;color:#5a1a4a}
.hero-cat[data-cat="equipment_rental"]     {background:#e8e0d2;color:#5a3a14}
.hero-cat[data-cat="fuel"]                 {background:#fde8d2;color:#7a3a14}
.hero-cat[data-cat="food_beverage"]        {background:#f0e0d8;color:#6a2a1a}
.hero-cat[data-cat="repairs_maintenance"]  {background:#d2e8e8;color:#145a5a}
.hero-cat[data-cat="transportation"]       {background:#d2dde8;color:#1a3a5a}
.hero-cat[data-cat="utilities"]            {background:#f0ead2;color:#6a5a14}
.hero h1{font-size:clamp(2rem,4vw,3rem);font-weight:800;letter-spacing:-.04em;line-height:1.05;margin-bottom:14px;display:flex;align-items:baseline;gap:8px}
.hero h1 small{font-size:.5em;font-weight:700;color:var(--muted);letter-spacing:0}
.badge{display:inline-flex;align-items:center;gap:6px;padding:4px 12px;border-radius:999px;font-size:.74rem;font-weight:800;letter-spacing:.02em;background:var(--grey);color:var(--muted);white-space:nowrap}
.badge.ok{background:var(--ok-bg);color:var(--ok-ink)}
.badge.warn{background:var(--warn-bg);color:var(--warn)}
.badge.bad{background:var(--err-bg);color:var(--err)}
.hero-meta{display:flex;flex-wrap:wrap;gap:8px 22px;font-size:.86rem;color:var(--muted);font-weight:500;align-items:center}
.hero-meta svg{width:14px;height:14px;vertical-align:-2px;margin-right:4px;color:var(--muted)}
.hero-meta strong{color:var(--ink);font-weight:800}
.hero-actions{display:flex;gap:8px;flex-wrap:wrap}

/* ---- KPI strip ---- */
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,190px),1fr));gap:16px}
.kpi{background:#fff;border:1px solid var(--line);border-radius:16px;padding:20px;display:flex;flex-direction:column;gap:6px;box-shadow:var(--shadow-sm);transition:transform .2s,box-shadow .2s;min-width:0}
.kpi:hover{transform:translateY(-2px);box-shadow:var(--shadow-md)}
.kpi .lbl{font-size:.76rem;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.04em;display:flex;align-items:center;gap:6px}
.kpi .lbl svg{width:14px;height:14px}
.kpi .val{font-size:clamp(1.5rem,2.6vw,2rem);font-weight:800;letter-spacing:-.03em;line-height:1.15;color:var(--ink)}
.kpi .val.ok{color:var(--ok-ink)}
.kpi .val.warn{color:var(--warn)}
.kpi .val.bad{color:var(--err)}
.kpi .foot{font-size:.76rem;color:var(--muted);font-weight:500}

/* ---- split layout ---- */
.split{display:grid;grid-template-columns:minmax(0,1.5fr) minmax(0,1fr);gap:20px;align-items:start}
@media(max-width:1050px){.split{grid-template-columns:minmax(0,1fr)}}

.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-sm);transition:box-shadow .2s;min-width:0}
.card:hover{box-shadow:var(--shadow-md)}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:16px}
.card-head h2{font-size:1.1rem;font-weight:800}
.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}
.head-r{display:flex;align-items:center;gap:8px;flex:none;flex-wrap:wrap}

/* ---- description block ---- */
.desc-block{background:var(--paper);border:1px solid var(--line);border-radius:10px;padding:16px;font-size:.9rem;line-height:1.6;color:var(--ink);white-space:pre-line;overflow-wrap:anywhere}
.desc-block.empty{color:var(--muted);font-style:italic}

/* ---- remark block ---- */
.remark-box{padding:14px 16px;border-radius:10px;font-size:.86rem;overflow-wrap:anywhere;line-height:1.5}
.remark-box.attention{background:var(--err-bg);border:1px solid var(--err-border);color:var(--err)}
.remark-box.info{background:var(--warn-bg);border:1px solid #f4dfa7;color:var(--warn)}
.remark-box strong{display:block;font-weight:800;margin-bottom:4px;letter-spacing:.02em;text-transform:uppercase;font-size:.72rem}
.remark-box p{margin:0;white-space:pre-line}

/* ---- receipt ---- */
.receipt-wrap{display:flex;flex-direction:column;gap:12px}
.receipt-preview{border:1px solid var(--line);border-radius:10px;overflow:hidden;background:var(--paper);display:flex;align-items:center;justify-content:center;min-height:120px;max-height:420px;position:relative}
.receipt-preview img{max-width:100%;height:auto;display:block;max-height:420px;object-fit:contain}
.receipt-preview .placeholder{display:flex;flex-direction:column;align-items:center;gap:8px;padding:28px 20px;color:var(--muted);font-size:.84rem;font-weight:600;text-align:center}
.receipt-preview .placeholder svg{width:32px;height:32px;opacity:.6}
.receipt-link{display:inline-flex;align-items:center;gap:8px;align-self:flex-start;padding:8px 14px;background:var(--forest);color:var(--lime);border-radius:8px;font-weight:800;font-size:.82rem;transition:all .18s}
.receipt-link:hover{background:var(--forest-2);box-shadow:0 4px 12px rgba(15,32,25,.25)}

/* ---- form / actions ---- */
.action-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px}
.action-tile{display:flex;flex-direction:column;align-items:flex-start;gap:4px;padding:14px;border:1px solid var(--line);border-radius:12px;background:var(--paper);font-weight:700;font-size:.86rem;transition:all .18s;color:var(--ink)}
.action-tile:hover{background:#fff;border-color:#dcdcd8;box-shadow:var(--shadow-sm)}
.action-tile svg{width:18px;height:18px;margin-bottom:2px;color:var(--muted)}
.action-tile .sub{font-size:.72rem;color:var(--muted);font-weight:600}
.action-tile.primary{background:var(--forest);border-color:var(--forest);color:#fff}
.action-tile.primary svg{color:var(--lime)}
.action-tile.primary .sub{color:rgba(255,255,255,.75)}
.action-tile.primary:hover{background:var(--forest-2);border-color:var(--forest-2)}
.action-tile.danger{background:var(--err-bg);border-color:var(--err-border);color:var(--err)}
.action-tile.danger svg{color:var(--err)}
.action-tile.danger .sub{color:var(--err)}
.action-tile.danger:hover{background:#fce7e5;border-color:var(--err)}

/* ---- kv list ---- */
.kv{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:14px}
.kv .item{display:flex;flex-direction:column;gap:2px;min-width:0}
.kv .item span{font-size:.7rem;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.03em}
.kv .item b{font-size:.9rem;font-weight:700;color:var(--ink);overflow-wrap:anywhere}

/* ---- project block ---- */
.project-title{font-size:1.05rem;font-weight:800;line-height:1.25;margin-bottom:6px}
.project-title a:hover{text-decoration:underline}
.project-meta{display:flex;flex-wrap:wrap;gap:6px 18px;font-size:.82rem;color:var(--muted);font-weight:500}
.project-meta svg{width:13px;height:13px;vertical-align:-2px;margin-right:4px;color:var(--muted)}

/* ---- rows / audit ---- */
.rows{display:grid;gap:0}
.row{display:flex;align-items:flex-start;gap:12px;min-width:0;padding:12px 0;border-bottom:1px dashed var(--line)}
.row:last-child{border-bottom:none}
.row .t{flex:1;min-width:0}
.row .t strong{display:block;font-size:.88rem;font-weight:800;overflow-wrap:anywhere}
.row .t small{display:block;color:var(--muted);font-size:.76rem;margin-top:2px;line-height:1.4;overflow-wrap:anywhere}
.txn-icon{width:34px;height:34px;border-radius:9px;display:grid;place-items:center;flex:none;background:var(--paper);border:1px solid var(--line);color:var(--muted)}
.txn-icon.bad{background:var(--err-bg);border-color:var(--err-border);color:var(--err)}
.txn-icon svg{width:15px;height:15px}
.chip{display:inline-flex;align-items:center;padding:3px 9px;border-radius:999px;font-size:.68rem;font-weight:800;background:var(--grey);color:var(--muted);flex:none;white-space:nowrap;letter-spacing:.02em}
.chip.ok{background:var(--ok-bg);color:var(--ok-ink)}
.chip.warn{background:var(--warn-bg);color:var(--warn)}
.chip.bad{background:var(--err-bg);color:var(--err)}
.chip.dark{background:var(--forest);color:var(--lime)}

/* ---- sibling stat chips ---- */
.siblings{display:grid;grid-template-columns:repeat(2,1fr);gap:8px}
.sibling{background:var(--paper);border:1px solid var(--line);border-radius:10px;padding:10px 12px;font-size:.78rem}
.sibling .lbl{font-size:.68rem;text-transform:uppercase;letter-spacing:.03em;font-weight:700;color:var(--muted);display:flex;align-items:center;gap:4px}
.sibling .lbl::before{content:'';width:6px;height:6px;border-radius:50%;background:var(--muted)}
.sibling[data-status="pending"] .lbl::before {background:var(--warn)}
.sibling[data-status="approved"] .lbl::before {background:var(--ok-ink)}
.sibling[data-status="returned"] .lbl::before,
.sibling[data-status="rejected"] .lbl::before {background:var(--err)}
.sibling b{display:block;font-size:.92rem;font-weight:800;color:var(--ink);margin-top:2px}
.sibling small{display:block;font-size:.72rem;color:var(--muted);margin-top:1px}

/* ---- misc ---- */
.empty{color:var(--muted);font-size:.86rem;padding:22px;border:1px dashed #cfcfca;border-radius:12px;text-align:center;background:var(--paper)}
.empty strong{display:block;color:var(--ink);font-size:.9rem;margin-bottom:3px}
.foot-note{text-align:center;font-size:.74rem;color:var(--muted);padding:12px 0 8px;font-weight:500}

@media(prefers-reduced-motion:no-preference){
    .kpi,.card,.hero{animation:up .35s both}
    @keyframes up{from{opacity:0;transform:translateY(8px)}}
}
@media(max-width:980px){
    .app{grid-template-columns:minmax(0,1fr)}
    .side{position:fixed;z-index:60;left:0;top:0;bottom:0;width:min(290px,86vw);transform:translateX(-102%)}
    .side.open{transform:none;box-shadow:0 0 60px rgba(0,0,0,.4)}
    .scrim.on{display:block;position:fixed;inset:0;z-index:50;background:rgba(15,32,25,.55);backdrop-filter:blur(2px)}
    .iconbtn{display:inline-flex}
}
@media(max-width:700px){
    .siblings{grid-template-columns:repeat(2,1fr)}
    .hero-actions .btn{flex:1;justify-content:center}
}
@media(max-width:560px){
    .card{padding:18px}
    .hero h1{font-size:clamp(1.7rem,7vw,2.2rem)}
    .kv{grid-template-columns:repeat(2,1fr)}
    .hero-meta{font-size:.8rem;gap:6px 14px}
}
@media print{
    *{-webkit-print-color-adjust:exact;print-color-adjust:exact;animation:none!important}
    .side,.topbar,.scrim,.hero-actions,.action-grid{display:none!important}
    .app{display:block}
    .content{padding:0;max-width:none}
    .card,.kpi,.hero{box-shadow:none;break-inside:avoid}
}
</style>
</head>
<body>
<div class="app">

    <aside class="side" id="side" aria-label="Staff navigation">
        <i class="shape" aria-hidden="true"></i>
        <a class="logo" href="dashboard.php"><b>A</b>ARCHION</a>

        <nav aria-label="Main menu">
            <?php foreach ($nav as $group => $items): ?>
                <div class="nav-group" style="margin-bottom:12px">
                    <h3><?= st_e($group) ?></h3>
                    <?php foreach ($items as [$label, $icon, $href, $badge]): ?>
                        <?php $on = $href === 'expenses.php'; ?>
                        <a class="nav-item<?= $on ? ' on' : '' ?>" href="<?= st_e($href) ?>"<?= $on ? ' aria-current="page"' : '' ?>>
                            <?= st_icon($icon) ?><?= st_e($label) ?>
                            <?php if ($badge): ?><span class="bd"><?= (int)$badge ?></span><?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </nav>

        <div class="side-foot">
            <div class="who">
                <div class="avatar" aria-hidden="true"><?= st_e($initials) ?></div>
                <div style="min-width:0">
                    <strong><?= st_e($userName) ?></strong>
                    <small>Staff account</small>
                </div>
            </div>
            <a class="btn ghost" href="../logout.php"><?= st_icon('logout') ?>Log out</a>
        </div>
    </aside>

    <div class="scrim" id="scrim"></div>

    <div class="main">
        <header class="topbar">
            <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu" aria-expanded="false">
                <?= st_icon('menu') ?>
            </button>
            <div class="crumb">
                <a href="expenses.php">Expenses</a>
                <span class="sep">/</span>
                <strong><?= st_e($publicId) ?> · <?= st_e($expense['category']) ?></strong>
            </div>
            <button class="btn line sm" type="button" id="printBtn"><?= st_icon('print') ?>Print</button>
        </header>

        <main class="content">

            <!-- ---------- HERO ---------- -->
            <section class="hero" aria-labelledby="heroTitle">
                <div class="hero-stripe <?= st_e($expense['status']) ?>"></div>
                <div class="hero-body">
                    <div class="hero-head">
                        <div class="hero-main">
                            <div class="hero-cat-row">
                                <span class="hero-cat" data-cat="<?= st_e($slug) ?>">
                                    <?= st_icon('cat_' . $slug) ?><?= st_e($expense['category']) ?>
                                </span>
                                <span class="badge <?= $badgeCls ?>"><?= st_e($statusLabel) ?></span>
                                <span class="chip dark"><?= st_e($publicId) ?></span>
                            </div>

                            <h1 id="heroTitle">
                                <?= st_e(st_money($expense['amount'])) ?>
                                <small><?= st_e($expense['category']) ?></small>
                            </h1>

                            <div class="hero-meta">
                                <span><?= st_icon('projects') ?><strong><?= st_e($expense['project_name']) ?></strong></span>
                                <span><?= st_icon('calendar') ?>Expense date <?= st_e(st_date($expense['expense_date'])) ?></span>
                                <span><?= st_icon('clock') ?>Submitted <?= st_e(st_date($expense['submitted_at'])) ?></span>
                            </div>
                        </div>

                        <div class="hero-actions">
                            <?php if ($canFix): ?>
                                <a class="btn" href="expenses.php?id=<?= (int)$expense['expense_id'] ?>&amp;action=edit#formCard">
                                    <?= st_icon('edit') ?><?= $isPending ? 'Edit claim' : 'Resubmit claim' ?>
                                </a>
                            <?php endif; ?>
                            <?php if ($canCancel): ?>
                                <a class="btn danger" href="expenses.php?id=<?= (int)$expense['expense_id'] ?>&amp;action=cancel">
                                    <?= st_icon('trash') ?>Cancel
                                </a>
                            <?php endif; ?>
                            <a class="btn line" href="expenses.php"><?= st_icon('arrow-left') ?>Back to expenses</a>
                        </div>
                    </div>
                </div>
            </section>

            <!-- ---------- KPI strip ---------- -->
            <section class="kpis" aria-label="Key figures for this claim">
                <article class="kpi">
                    <span class="lbl"><?= st_icon('trending') ?>Amount</span>
                    <span class="val"><?= st_e(st_money($expense['amount'])) ?></span>
                    <span class="foot"><?= st_e($expense['category']) ?></span>
                </article>
                <article class="kpi">
                    <span class="lbl"><?= st_icon('calendar') ?>Expense date</span>
                    <span class="val" style="font-size:1.15rem"><?= st_e(st_date($expense['expense_date'])) ?></span>
                    <span class="foot"><?= st_e(st_ago($expense['submitted_at']) . ' submission') ?></span>
                </article>
                <article class="kpi">
                    <span class="lbl"><?= st_icon('clock') ?>Submitted</span>
                    <span class="val" style="font-size:1.1rem"><?= st_e(st_datetime($expense['submitted_at'])) ?></span>
                    <span class="foot"><?= st_e($expense['submitter_name'] ?? $userName) ?></span>
                </article>
                <article class="kpi">
                    <span class="lbl"><?= st_icon('check') ?>Review status</span>
                    <span class="val <?= $badgeCls ?>" style="font-size:1.05rem"><?= st_e($statusLabel) ?></span>
                    <span class="foot">
                        <?php if ($expense['reviewer_name']): ?>
                            <?= st_e($expense['reviewer_name']) ?> · <?= st_e(st_ago($expense['review_date'])) ?>
                        <?php else: ?>
                            Waiting for administrator
                        <?php endif; ?>
                    </span>
                </article>
            </section>

            <!-- ---------- Split: main + sidebar ---------- -->
            <div class="split">

                <!-- MAIN (left) -->
                <div style="display:grid;gap:20px;min-width:0">

                    <?php if (!empty($expense['remarks'])): ?>
                        <section class="card" aria-labelledby="rmkTitle">
                            <div class="card-head">
                                <div>
                                    <h2 id="rmkTitle">Administrator's remarks</h2>
                                    <p>Feedback from the reviewer of this claim</p>
                                </div>
                                <div class="head-r">
                                    <span class="chip <?= $isResubmit ? 'bad' : 'warn' ?>">
                                        <?= $isResubmit ? 'Action needed' : 'Note' ?>
                                    </span>
                                </div>
                            </div>
                            <div class="remark-box <?= $isResubmit ? 'attention' : 'info' ?>">
                                <strong>From reviewer<?= $expense['reviewer_name'] ? ' · ' . st_e($expense['reviewer_name']) : '' ?></strong>
                                <p><?= nl2br(st_e($expense['remarks'])) ?></p>
                            </div>
                            <?php if ($isResubmit): ?>
                                <div style="margin-top:14px">
                                    <a class="btn" href="expenses.php?id=<?= (int)$expense['expense_id'] ?>&amp;action=edit#formCard">
                                        <?= st_icon('edit') ?>Edit and resubmit
                                    </a>
                                </div>
                            <?php endif; ?>
                        </section>
                    <?php endif; ?>

                    <section class="card" aria-labelledby="descTitle">
                        <div class="card-head">
                            <div><h2 id="descTitle">Description</h2><p>What this claim was for</p></div>
                        </div>
                        <?php if (trim((string)$expense['description']) !== ''): ?>
                            <div class="desc-block"><?= nl2br(st_e($expense['description'])) ?></div>
                        <?php else: ?>
                            <div class="desc-block empty">No description was provided.</div>
                        <?php endif; ?>
                    </section>

                    <section class="card" aria-labelledby="rcptTitle">
                        <div class="card-head">
                            <div><h2 id="rcptTitle">Receipt / attachment</h2><p>Supporting documentation for this claim</p></div>
                        </div>

                        <?php if ($receiptHref === ''): ?>
                            <div class="empty">
                                <strong>No receipt attached</strong>
                                The schema does not store a receipt on this claim yet, or one was not provided.
                            </div>
                        <?php else: ?>
                            <div class="receipt-wrap">
                                <?php if ($receiptImg): ?>
                                    <div class="receipt-preview">
                                        <a href="<?= st_e($receiptHref) ?>" target="_blank" rel="noopener noreferrer">
                                            <img src="<?= st_e($receiptHref) ?>" alt="Receipt for <?= st_e($publicId) ?>" loading="lazy">
                                        </a>
                                    </div>
                                <?php else: ?>
                                    <div class="receipt-preview">
                                        <div class="placeholder">
                                            <?= st_icon('file') ?>
                                            <span>Receipt file attached · preview not available</span>
                                        </div>
                                    </div>
                                <?php endif; ?>
                                <a class="receipt-link" href="<?= st_e($receiptHref) ?>" target="_blank" rel="noopener noreferrer">
                                    <?= st_icon('clip') ?>Open receipt in new tab
                                </a>
                            </div>
                        <?php endif; ?>
                    </section>

                    <section class="card" aria-labelledby="actTitle">
                        <div class="card-head">
                            <div><h2 id="actTitle">Available actions</h2><p>What you can do with this claim right now</p></div>
                        </div>

                        <div class="action-grid">
                            <?php if ($isPending): ?>
                                <a class="action-tile primary" href="expenses.php?id=<?= (int)$expense['expense_id'] ?>&amp;action=edit#formCard">
                                    <?= st_icon('edit') ?>
                                    Edit claim
                                    <span class="sub">Fix typos or adjust the amount</span>
                                </a>
                                <a class="action-tile danger" href="expenses.php?id=<?= (int)$expense['expense_id'] ?>&amp;action=cancel">
                                    <?= st_icon('trash') ?>
                                    Cancel claim
                                    <span class="sub">Permanently remove this request</span>
                                </a>
                            <?php elseif ($isResubmit): ?>
                                <a class="action-tile primary" href="expenses.php?id=<?= (int)$expense['expense_id'] ?>&amp;action=edit#formCard">
                                    <?= st_icon('edit') ?>
                                    Edit and resubmit
                                    <span class="sub">Correct and return to review queue</span>
                                </a>
                            <?php else: ?>
                                <div class="action-tile" style="cursor:default">
                                    <?= st_icon('check') ?>
                                    Approved
                                    <span class="sub">No further action from your side</span>
                                </div>
                            <?php endif; ?>

                            <button class="action-tile" type="button" onclick="copyId(<?= (int)$expense['expense_id'] ?>)">
                                <?= st_icon('copy') ?>
                                Copy claim ID
                                <span class="sub"><?= st_e($publicId) ?></span>
                            </button>

                            <button class="action-tile" type="button" onclick="window.print()">
                                <?= st_icon('print') ?>
                                Print / save as PDF
                                <span class="sub">For your records</span>
                            </button>

                            <a class="action-tile" href="expenses.php">
                                <?= st_icon('arrow-left') ?>
                                Back to list
                                <span class="sub">See all claims</span>
                            </a>
                        </div>
                    </section>

                    <section class="card" aria-labelledby="auditTitle">
                        <div class="card-head">
                            <div><h2 id="auditTitle">Activity</h2><p>Everything that has happened to this claim</p></div>
                            <div class="head-r">
                                <span class="chip"><?= count($audit) ?> event<?= count($audit) === 1 ? '' : 's' ?></span>
                            </div>
                        </div>
                        <div class="rows">
                            <?php if (!$audit): ?>
                                <div class="empty">No activity recorded yet for this claim.</div>
                            <?php endif; ?>
                            <?php foreach ($audit as $a):
                                $bad = (bool)preg_match('/cancel|reject|return|delete|fail/i', (string)$a['action']);
                            ?>
                                <div class="row">
                                    <div class="txn-icon <?= $bad ? 'bad' : '' ?>"><?= st_icon('history') ?></div>
                                    <div class="t">
                                        <strong><?= st_e($a['full_name'] ?? 'System') ?> · <?= st_e($a['action']) ?></strong>
                                        <small><?= $a['remarks'] ? st_e($a['remarks']) : 'No additional detail' ?></small>
                                    </div>
                                    <span class="chip <?= $bad ? 'bad' : '' ?>"><?= st_e(st_ago($a['created_at'])) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>

                </div>

                <!-- SIDEBAR (right) -->
                <div style="display:grid;gap:20px;min-width:0">

                    <section class="card" aria-labelledby="projTitle">
                        <div class="card-head">
                            <div><h2 id="projTitle">Project</h2><p>The claim belongs to this site</p></div>
                            <div class="head-r">
                                <span class="chip <?= st_e(st_status_class($expense['project_status'])) ?>">
                                    <?= st_e(st_nice($expense['project_status'])) ?>
                                </span>
                            </div>
                        </div>
                        <div class="project-title"><?= st_e($expense['project_name']) ?></div>
                        <div class="project-meta">
                            <?php if (!empty($expense['location'])): ?>
                                <span><?= st_icon('location') ?><?= st_e($expense['location']) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($expense['client'])): ?>
                                <span><?= st_icon('user') ?><?= st_e($expense['client']) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($expense['target_end_date'])): ?>
                                <span><?= st_icon('calendar') ?>Target <?= st_e(st_date($expense['target_end_date'])) ?></span>
                            <?php endif; ?>
                        </div>
                    </section>

                    <section class="card" aria-labelledby="infoTitle">
                        <div class="card-head">
                            <div><h2 id="infoTitle">Claim information</h2></div>
                        </div>
                        <div class="kv">
                            <div class="item"><span>Claim ID</span><b><?= st_e($publicId) ?></b></div>
                            <div class="item"><span>Amount</span><b><?= st_e(st_money($expense['amount'])) ?></b></div>
                            <div class="item"><span>Category</span><b><?= st_e($expense['category']) ?></b></div>
                            <div class="item"><span>Expense date</span><b><?= st_e(st_date($expense['expense_date'])) ?></b></div>
                            <div class="item"><span>Submitted</span><b><?= st_e(st_date($expense['submitted_at'])) ?></b></div>
                            <div class="item"><span>Submitted by</span><b><?= st_e($expense['submitter_name'] ?? '—') ?></b></div>
                            <div class="item"><span>Reviewed by</span><b><?= st_e($expense['reviewer_name'] ?? 'Not yet reviewed') ?></b></div>
                            <div class="item"><span>Review date</span><b><?= st_e($expense['review_date'] ? st_date($expense['review_date']) : '—') ?></b></div>
                        </div>
                    </section>

                    <section class="card" aria-labelledby="siblingsTitle">
                        <div class="card-head">
                            <div><h2 id="siblingsTitle">Other claims on this project</h2><p>Your other claims on the same site</p></div>
                        </div>
                        <?php if (!$siblings): ?>
                            <div class="empty">
                                <strong>No other claims</strong>
                                This is your only claim on this project so far.
                            </div>
                        <?php else: ?>
                            <div class="siblings">
                                <?php foreach ($siblings as $status => $info): ?>
                                    <div class="sibling" data-status="<?= st_e($status) ?>">
                                        <span class="lbl"><?= st_e(st_nice($status)) ?></span>
                                        <b><?= (int)$info['n'] ?> <?= $info['n'] === 1 ? 'claim' : 'claims' ?></b>
                                        <small><?= st_e(st_money($info['total'])) ?></small>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </section>

                </div>
            </div>

            <footer class="foot-note">
                &copy; <?= (int)$year ?> ARCHION CWIMS. Signed out automatically after <?= defined('SESSION_TIMEOUT') ? (int)(SESSION_TIMEOUT / 60) : 30 ?> minutes of inactivity.
            </footer>

        </main>
    </div>
</div>

<script>
(() => {
    const side  = document.getElementById('side');
    const scrim = document.getElementById('scrim');
    const menu  = document.getElementById('menuBtn');
    if (!side || !scrim || !menu) return;
    const setMenu = (open) => {
        side.classList.toggle('open', open);
        scrim.classList.toggle('on', open);
        menu.setAttribute('aria-expanded', open ? 'true' : 'false');
    };
    menu.addEventListener('click', () => setMenu(!side.classList.contains('open')));
    scrim.addEventListener('click', () => setMenu(false));
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') setMenu(false); });
})();

document.getElementById('printBtn')?.addEventListener('click', () => window.print());

function copyId(id) {
    const txt = '#EXP-' + String(id).padStart(4, '0');
    if (navigator.clipboard) {
        navigator.clipboard.writeText(txt).then(() => toast('Copied ' + txt));
    } else {
        toast(txt);
    }
}

function toast(msg) {
    const el = document.createElement('div');
    el.textContent = msg;
    Object.assign(el.style, {
        position: 'fixed', bottom: '20px', left: '50%', transform: 'translateX(-50%)',
        background: 'var(--forest)', color: 'var(--lime)', padding: '10px 16px',
        borderRadius: '8px', fontSize: '.82rem', fontWeight: '700', zIndex: 9999,
        boxShadow: '0 8px 24px rgba(0,0,0,.2)',
    });
    document.body.appendChild(el);
    setTimeout(() => el.remove(), 1600);
}
</script>
</body>
</html>