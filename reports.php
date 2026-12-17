<?php
/*
 * ARCHION Project Manager — Project Reports (reports.php)
 * Consolidated reporting for projects supervised by the signed-in Project Manager:
 * Overview, Budget & Expenses, Progress & Schedules, Materials & Equipment, and Workforce.
 * Supports project filter, date-range filter, print layout, and CSV export.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('project_manager');
$user['name'] = $user['name'] ?? $user['full_name'] ?? 'Project Manager';

if (function_exists('has_permission') && !has_permission('reports.project')) {
    http_response_code(403);
    exit('Access denied: you do not have permission to view project reports.');
}

require_once __DIR__ . '/_sidebar.php';

$dbConfig = __DIR__ . '/../config/database.php';
if (!function_exists('db') && is_file($dbConfig)) require_once $dbConfig;

if (!function_exists('h'))    { function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('nice')) { function nice($s): string { return ucfirst(str_replace('_', ' ', (string)$s)); } }
if (!function_exists('peso')) { function peso($n): string { return '₱' . number_format((float)$n, 2); } }
if (!function_exists('dfmt')) { function dfmt($d): string { return $d ? date('M j, Y', strtotime((string)$d)) : '—'; } }

$managerId = (int)($user['id'] ?? $user['user_id'] ?? 0);

$validTabs = ['overview', 'financial', 'progress', 'resources', 'workforce'];
$tab = $_GET['tab'] ?? 'overview';
if (!in_array($tab, $validTabs, true)) $tab = 'overview';

$projectFilter = isset($_GET['project_id']) && $_GET['project_id'] !== '' ? (int)$_GET['project_id'] : 0;
$dateFrom = trim((string)($_GET['date_from'] ?? ''));
$dateTo   = trim((string)($_GET['date_to'] ?? ''));

if ($dateFrom !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) $dateFrom = '';
if ($dateTo   !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo))   $dateTo = '';

$dbErrors = [];
$pmProjects = [];
$cnt = ['progress' => 0, 'materials' => 0, 'equipment' => 0, 'expenses' => 0];

$summaryRows = [];
$expenseRows = [];
$expenseByCat = [];
$progressRows = [];
$scheduleRows = [];
$consumptionRows = [];
$allocationRows = [];
$staffRows = [];
$workerRows = [];

try {
    $pdo = db();

    $stProj = $pdo->prepare("SELECT id, project_code, project_name, status FROM projects WHERE manager_id = ? ORDER BY project_name ASC");
    $stProj->execute([$managerId]);
    $pmProjects = $stProj->fetchAll(PDO::FETCH_ASSOC);

    $stCnt = $pdo->prepare("
        SELECT 'progress' AS kind, COUNT(*) AS n FROM progress_reports x JOIN projects p ON p.id = x.project_id WHERE x.status = 'pending' AND p.manager_id = ?
        UNION ALL SELECT 'materials', COUNT(*) FROM material_requests x JOIN projects p ON p.id = x.project_id WHERE x.status = 'pending' AND p.manager_id = ?
        UNION ALL SELECT 'equipment', COUNT(*) FROM equipment_requests x JOIN projects p ON p.id = x.project_id WHERE x.status = 'pending' AND p.manager_id = ?
        UNION ALL SELECT 'expenses', COUNT(*) FROM expenses x JOIN projects p ON p.id = x.project_id WHERE x.status = 'pending' AND p.manager_id = ?
    ");
    $stCnt->execute([$managerId, $managerId, $managerId, $managerId]);
    foreach ($stCnt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cnt[$row['kind']] = (int)$row['n'];
    }

    // Helper scope clauses
    $pWhere = "p.manager_id = ?";
    $pArgs  = [$managerId];
    if ($projectFilter > 0) {
        $pWhere .= " AND p.id = ?";
        $pArgs[] = $projectFilter;
    }

    // 1. Project Summary (uses v_project_summary joined to projects for manager scoping)
    $stSum = $pdo->prepare("
        SELECT p.id, p.project_code, p.project_name, p.location, p.client_name,
               p.start_date, p.end_date, p.budget, p.status,
               COALESCE(v.approved_spend, 0) AS approved_spend,
               COALESCE(v.budget_remaining, p.budget) AS budget_remaining,
               COALESCE(v.latest_progress_pct, 0) AS latest_progress_pct,
               COALESCE(v.pending_submissions, 0) AS pending_submissions,
               (SELECT COUNT(*) FROM project_staff ps WHERE ps.project_id = p.id AND ps.status = 'active') AS active_staff,
               (SELECT COUNT(*) FROM project_assignments pa WHERE pa.project_id = p.id AND pa.status = 'active' AND pa.ended_date IS NULL) AS active_workers
        FROM projects p
        LEFT JOIN v_project_summary v ON v.project_id = p.id
        WHERE $pWhere
        ORDER BY p.status = 'ongoing' DESC, p.project_name ASC
    ");
    $stSum->execute($pArgs);
    $summaryRows = $stSum->fetchAll(PDO::FETCH_ASSOC);

    // 2. Expenses
    $eWhere = $pWhere;
    $eArgs  = $pArgs;
    if ($dateFrom !== '') { $eWhere .= " AND e.expense_date >= ?"; $eArgs[] = $dateFrom; }
    if ($dateTo   !== '') { $eWhere .= " AND e.expense_date <= ?"; $eArgs[] = $dateTo; }

    $stExp = $pdo->prepare("
        SELECT e.id, e.expense_date, p.project_code, p.project_name,
               COALESCE(c.name, 'Uncategorized') AS category_name,
               e.description, e.receipt_no, e.amount, e.status,
               u.full_name AS submitted_by_name,
               ru.full_name AS reviewed_by_name
        FROM expenses e
        JOIN projects p ON p.id = e.project_id
        LEFT JOIN categories c ON c.id = e.category_id
        JOIN users u ON u.id = e.submitted_by
        LEFT JOIN users ru ON ru.id = e.reviewed_by
        WHERE $eWhere
        ORDER BY e.expense_date DESC, e.id DESC
    ");
    $stExp->execute($eArgs);
    $expenseRows = $stExp->fetchAll(PDO::FETCH_ASSOC);

    $stExpCat = $pdo->prepare("
        SELECT COALESCE(c.name, 'Uncategorized') AS category_name,
               COUNT(*) AS item_count,
               SUM(CASE WHEN e.status = 'approved' THEN e.amount ELSE 0 END) AS approved_total,
               SUM(CASE WHEN e.status = 'pending' THEN e.amount ELSE 0 END) AS pending_total
        FROM expenses e
        JOIN projects p ON p.id = e.project_id
        LEFT JOIN categories c ON c.id = e.category_id
        WHERE $eWhere
        GROUP BY category_name
        ORDER BY approved_total DESC, pending_total DESC
    ");
    $stExpCat->execute($eArgs);
    $expenseByCat = $stExpCat->fetchAll(PDO::FETCH_ASSOC);

    // 3. Daily Progress Reports
    $prWhere = $pWhere;
    $prArgs  = $pArgs;
    if ($dateFrom !== '') { $prWhere .= " AND pr.report_date >= ?"; $prArgs[] = $dateFrom; }
    if ($dateTo   !== '') { $prWhere .= " AND pr.report_date <= ?"; $prArgs[] = $dateTo; }

    $stProg = $pdo->prepare("
        SELECT pr.id, pr.report_date, p.project_code, p.project_name,
               pr.work_accomplished, pr.percentage_complete, pr.issues_encountered,
               pr.status, u.full_name AS submitted_by_name
        FROM progress_reports pr
        JOIN projects p ON p.id = pr.project_id
        JOIN users u ON u.id = pr.submitted_by
        WHERE $prWhere
        ORDER BY pr.report_date DESC, pr.id DESC
    ");
    $stProg->execute($prArgs);
    $progressRows = $stProg->fetchAll(PDO::FETCH_ASSOC);

    // 4. Work Schedules
    $wsWhere = $pWhere;
    $wsArgs  = $pArgs;
    if ($dateFrom !== '') { $wsWhere .= " AND ws.end_date >= ?"; $wsArgs[] = $dateFrom; }
    if ($dateTo   !== '') { $wsWhere .= " AND ws.start_date <= ?"; $wsArgs[] = $dateTo; }

    $stSched = $pdo->prepare("
        SELECT ws.id, p.project_code, p.project_name, ws.task_name,
               ws.start_date, ws.end_date, ws.status,
               u.full_name AS assigned_to_name
        FROM work_schedules ws
        JOIN projects p ON p.id = ws.project_id
        LEFT JOIN users u ON u.id = ws.assigned_to
        WHERE $wsWhere
        ORDER BY (ws.status IN ('pending','in_progress') AND ws.end_date < CURDATE()) DESC, ws.end_date ASC
    ");
    $stSched->execute($wsArgs);
    $scheduleRows = $stSched->fetchAll(PDO::FETCH_ASSOC);

    // 5. Material Consumption
    $mcWhere = $pWhere . " AND mc.status = 'recorded'";
    $mcArgs  = $pArgs;
    if ($dateFrom !== '') { $mcWhere .= " AND mc.date_used >= ?"; $mcArgs[] = $dateFrom; }
    if ($dateTo   !== '') { $mcWhere .= " AND mc.date_used <= ?"; $mcArgs[] = $dateTo; }

    $stCons = $pdo->prepare("
        SELECT mc.id, mc.date_used, p.project_code, p.project_name,
               m.material_code, m.material_name, m.unit, m.unit_cost,
               mc.quantity_used, (mc.quantity_used * m.unit_cost) AS est_cost,
               mc.remarks, u.full_name AS recorded_by_name
        FROM material_consumption mc
        JOIN projects p ON p.id = mc.project_id
        JOIN materials m ON m.id = mc.material_id
        JOIN users u ON u.id = mc.recorded_by
        WHERE $mcWhere
        ORDER BY mc.date_used DESC, mc.id DESC
    ");
    $stCons->execute($mcArgs);
    $consumptionRows = $stCons->fetchAll(PDO::FETCH_ASSOC);

    // 6. Equipment Allocations
    $eaWhere = $pWhere;
    $eaArgs  = $pArgs;
    if ($dateFrom !== '') { $eaWhere .= " AND DATE(ea.allocated_at) >= ?"; $eaArgs[] = $dateFrom; }
    if ($dateTo   !== '') { $eaWhere .= " AND DATE(ea.allocated_at) <= ?"; $eaArgs[] = $dateTo; }

    $stAlloc = $pdo->prepare("
        SELECT ea.id, p.project_code, p.project_name,
               e.equipment_code, e.equipment_name,
               ea.quantity, ea.allocated_at, ea.returned_at, ea.status,
               u.full_name AS allocated_by_name
        FROM equipment_allocations ea
        JOIN projects p ON p.id = ea.project_id
        JOIN equipment e ON e.id = ea.equipment_id
        LEFT JOIN users u ON u.id = ea.allocated_by
        WHERE $eaWhere
        ORDER BY (ea.status = 'allocated') DESC, ea.allocated_at DESC
    ");
    $stAlloc->execute($eaArgs);
    $allocationRows = $stAlloc->fetchAll(PDO::FETCH_ASSOC);

    // 7. Assigned Staff & Workers
    $stStaff = $pdo->prepare("
        SELECT p.project_code, p.project_name, u.full_name, u.username,
               ps.project_role, ps.status, ps.assigned_at
        FROM project_staff ps
        JOIN projects p ON p.id = ps.project_id
        JOIN users u ON u.id = ps.user_id
        WHERE $pWhere
        ORDER BY (ps.status = 'active') DESC, p.project_name ASC, u.full_name ASC
    ");
    $stStaff->execute($pArgs);
    $staffRows = $stStaff->fetchAll(PDO::FETCH_ASSOC);

    $stWork = $pdo->prepare("
        SELECT p.project_code, p.project_name, w.worker_code, w.full_name,
               pos.position_name, pa.assigned_role, w.daily_rate,
               pa.assigned_date, pa.ended_date, pa.status
        FROM project_assignments pa
        JOIN projects p ON p.id = pa.project_id
        JOIN workers w ON w.id = pa.worker_id
        LEFT JOIN positions pos ON pos.id = w.position_id
        WHERE $pWhere
        ORDER BY (pa.status = 'active') DESC, p.project_name ASC, w.full_name ASC
    ");
    $stWork->execute($pArgs);
    $workerRows = $stWork->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    $dbErrors[] = $e->getMessage();
    error_log('[ARCHION pm reports] ' . $e->getMessage());
}

// CSV Export handler for current tab
if (($_GET['export'] ?? '') === 'csv' && !$dbErrors) {
    $filename = 'archion_report_' . $tab . '_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');

    if ($tab === 'overview') {
        fputcsv($out, ['Code', 'Project', 'Client', 'Status', 'Budget', 'Approved Spend', 'Remaining', 'Progress %', 'Active Staff', 'Active Workers', 'Pending Items']);
        foreach ($summaryRows as $r) {
            fputcsv($out, [$r['project_code'], $r['project_name'], $r['client_name'], $r['status'], $r['budget'], $r['approved_spend'], $r['budget_remaining'], $r['latest_progress_pct'], $r['active_staff'], $r['active_workers'], $r['pending_submissions']]);
        }
    } elseif ($tab === 'financial') {
        fputcsv($out, ['Date', 'Project', 'Category', 'Description', 'Receipt No', 'Amount', 'Status', 'Submitted By', 'Reviewed By']);
        foreach ($expenseRows as $r) {
            fputcsv($out, [$r['expense_date'], $r['project_name'], $r['category_name'], $r['description'], $r['receipt_no'], $r['amount'], $r['status'], $r['submitted_by_name'], $r['reviewed_by_name']]);
        }
    } elseif ($tab === 'progress') {
        fputcsv($out, ['Report Date', 'Project', 'Work Accomplished', 'Progress %', 'Issues', 'Status', 'Submitted By']);
        foreach ($progressRows as $r) {
            fputcsv($out, [$r['report_date'], $r['project_name'], $r['work_accomplished'], $r['percentage_complete'], $r['issues_encountered'], $r['status'], $r['submitted_by_name']]);
        }
    } elseif ($tab === 'resources') {
        fputcsv($out, ['Date Used', 'Project', 'Material Code', 'Material', 'Qty Used', 'Unit', 'Est. Cost', 'Recorded By', 'Remarks']);
        foreach ($consumptionRows as $r) {
            fputcsv($out, [$r['date_used'], $r['project_name'], $r['material_code'], $r['material_name'], $r['quantity_used'], $r['unit'], $r['est_cost'], $r['recorded_by_name'], $r['remarks']]);
        }
    } elseif ($tab === 'workforce') {
        fputcsv($out, ['Project', 'Worker Code', 'Name', 'Position', 'Assigned Role', 'Daily Rate', 'Assigned Date', 'Ended Date', 'Status']);
        foreach ($workerRows as $r) {
            fputcsv($out, [$r['project_name'], $r['worker_code'], $r['full_name'], $r['position_name'], $r['assigned_role'], $r['daily_rate'], $r['assigned_date'], $r['ended_date'], $r['status']]);
        }
    }
    fclose($out);
    exit;
}

// Totals for KPI strip
$totBudget    = array_sum(array_map(fn($r) => (float)$r['budget'], $summaryRows));
$totSpend     = array_sum(array_map(fn($r) => (float)$r['approved_spend'], $summaryRows));
$totRemain    = $totBudget - $totSpend;
$avgProgress  = $summaryRows ? array_sum(array_map(fn($r) => (float)$r['latest_progress_pct'], $summaryRows)) / count($summaryRows) : 0;
$totMatCost   = array_sum(array_map(fn($r) => (float)$r['est_cost'], $consumptionRows));
$overdueTasks = count(array_filter($scheduleRows, fn($s) => in_array($s['status'], ['pending', 'in_progress'], true) && $s['end_date'] < date('Y-m-d')));

function report_qs(array $overrides = []): string {
    $params = array_merge([
        'tab'        => $_GET['tab'] ?? 'overview',
        'project_id' => $_GET['project_id'] ?? '',
        'date_from'  => $_GET['date_from'] ?? '',
        'date_to'    => $_GET['date_to'] ?? '',
    ], $overrides);
    $params = array_filter($params, fn($v) => $v !== '' && $v !== null && $v !== 0);
    return 'reports.php' . ($params ? '?' . http_build_query($params) : '');
}
$year = date('Y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>Project Reports | ARCHION</title>
<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root{
  --lime:#C6E86B;--lime-d:#B3D84F;--forest:#0F2019;
  --ink:#111;--grey:#EDEDEC;--paper:#F6F6F4;--muted:#5d6560;--line:#e6e6e2;
  --err:#8a2a22;--err-bg:#fdf2f1;--err-border:#f3c3bf;
  --warn:#8a5a00;--warn-bg:#fdf0d5;--ok-bg:#e6f1d2;--ok-ink:#2c4a14;
  --font:'Manrope',system-ui,sans-serif;
  --shadow-sm:0 2px 8px rgba(0,0,0,.03);
}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:var(--font);color:var(--ink);background:var(--paper);line-height:1.55;overflow-x:hidden}
a{color:inherit;text-decoration:none}
button,input,select{font-family:inherit}
button{cursor:pointer}
:focus-visible{outline:3px solid var(--lime-d);outline-offset:2px}
h1,h2{letter-spacing:-.03em;line-height:1.12}
<?= admin_sidebar_css() ?>
.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .grow{flex:1;min-width:0;font-size:.86rem;font-weight:600;color:var(--muted)}
.pillbtn{border:1px solid #dcdcd8;background:#fff;border-radius:999px;padding:7px 14px;font:700 .8rem var(--font);color:var(--ink)}
.btn{display:inline-flex;align-items:center;gap:8px;background:var(--lime);color:var(--ink);font-weight:700;font-size:.82rem;padding:8px 14px;border-radius:8px;border:none}
.btn:hover{background:var(--lime-d)}
.btn.line{background:#fff;border:1px solid #dcdcd8}
.btn.line:hover{background:var(--paper)}
.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}
.page-head{display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:16px}
.page-head h1{font-size:clamp(1.7rem,3.2vw,2.4rem);font-weight:800}
.page-head p{color:var(--muted);font-size:.92rem;margin-top:6px}
.head-actions{display:flex;gap:10px;flex-wrap:wrap}
.tabs{display:flex;gap:8px;flex-wrap:wrap;border-bottom:1px solid var(--line);padding-bottom:10px}
.tab{padding:8px 16px;border-radius:999px;border:1px solid #dcdcd8;background:#fff;font-size:.82rem;font-weight:700;color:var(--ink)}
.tab.on{background:var(--forest);color:#fff;border-color:var(--forest)}
.filters{background:#fff;border:1px solid var(--line);border-radius:14px;padding:14px 16px;display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;box-shadow:var(--shadow-sm)}
.fld{display:grid;gap:4px}
.fld label{font-size:.72rem;font-weight:800;text-transform:uppercase;color:var(--muted);letter-spacing:.03em}
.fld select,.fld input{padding:7px 11px;border-radius:8px;border:1px solid #dcdcd8;background:#fff;font:600 .82rem var(--font)}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:16px}
.kpi{background:#fff;border:1px solid var(--line);border-radius:16px;padding:20px;box-shadow:var(--shadow-sm)}
.kpi.forest{background:var(--forest);color:#fff;border-color:var(--forest)}
.kpi.lime{background:var(--lime);color:var(--forest);border-color:var(--lime-d)}
.kpi .lbl{font-size:.74rem;font-weight:700;text-transform:uppercase;letter-spacing:.03em;opacity:.8}
.kpi .val{font-size:clamp(1.5rem,2.6vw,2.1rem);font-weight:800;line-height:1.15;margin-top:4px}
.kpi .foot{font-size:.76rem;opacity:.75;margin-top:4px}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-sm)}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:14px;flex-wrap:wrap}
.card-head h2{font-size:1.1rem;font-weight:800}.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}
.table-wrap{overflow-x:auto}
table{width:100%;border-collapse:collapse;font-size:.84rem;text-align:left}
th,td{padding:10px;border-bottom:1px solid var(--line);vertical-align:top}
th{font-size:.72rem;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);font-weight:800}
td.num,th.num{text-align:right;white-space:nowrap}
.badge{display:inline-block;padding:2px 10px;border-radius:999px;font-size:.72rem;font-weight:800;background:var(--grey);color:var(--muted);white-space:nowrap}
.badge.ok{background:var(--ok-bg);color:var(--ok-ink)}.badge.warn{background:var(--warn-bg);color:var(--warn)}.badge.bad{background:var(--err-bg);color:var(--err)}
.bar{height:7px;border-radius:999px;background:var(--grey);overflow:hidden;width:100px;margin-top:5px}
.bar i{display:block;height:100%;background:var(--lime-d)}
.msg.err{padding:14px 18px;border-radius:8px;background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err);color:var(--err);font-size:.86rem}
.empty{color:var(--muted);font-size:.86rem;padding:18px;border:1px dashed #cfcfca;border-radius:12px;text-align:center;background:var(--paper)}
.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0}
.print-meta{display:none;font-size:.82rem;color:var(--muted);margin-bottom:8px}
@media print{
  .side,.topbar,.scrim,.tabs,.filters,.head-actions,.pillbtn{display:none!important}
  .app{display:block}
  body{background:#fff}
  .content{padding:0;max-width:none}
  .card{box-shadow:none;border-color:#ccc;break-inside:avoid}
  .print-meta{display:block}
}
</style>
</head>
<body>
<div class="app">
<?php pm_sidebar_render($user, $cnt); ?>
<div class="main">
  <header class="topbar">
    <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu"><?= admin_sidebar_ico('menu') ?></button>
    <div class="grow"><?= h(date('l, F j, Y')) ?></div>
    <a class="pillbtn" href="<?= h(report_qs(['export' => 'csv'])) ?>">Export CSV</a>
    <button class="pillbtn" type="button" onclick="window.print()">Print Report</button>
  </header>

  <main class="content">
    <section class="page-head">
      <div>
        <h1>Project Reports</h1>
        <p>Consolidated budget, progress, schedule, material, equipment, and workforce reports for your supervised projects.</p>
      </div>
      <div class="head-actions">
        <a class="btn line" href="<?= h(report_qs(['export' => 'csv'])) ?>">Download CSV</a>
        <button class="btn" type="button" onclick="window.print()">Print / Save PDF</button>
      </div>
    </section>

    <div class="print-meta">
      Generated by <?= h($user['name']) ?> on <?= h(date('F j, Y g:i A')) ?>
      <?php if ($dateFrom || $dateTo): ?> · Range: <?= h($dateFrom ?: 'Start') ?> to <?= h($dateTo ?: 'Today') ?><?php endif; ?>
    </div>

    <nav class="tabs" aria-label="Report sections">
      <?php foreach ([
          'overview'  => 'Executive Overview',
          'financial' => 'Budget & Expenses',
          'progress'  => 'Progress & Schedules',
          'resources' => 'Materials & Equipment',
          'workforce' => 'Staff & Workers',
      ] as $k => $lbl): ?>
        <a class="tab <?= $tab === $k ? 'on' : '' ?>" href="<?= h(report_qs(['tab' => $k])) ?>"><?= h($lbl) ?></a>
      <?php endforeach; ?>
    </nav>

    <form class="filters" method="get" action="reports.php">
      <input type="hidden" name="tab" value="<?= h($tab) ?>">
      <div class="fld">
        <label for="project_id">Project</label>
        <select id="project_id" name="project_id">
          <option value="">All supervised projects</option>
          <?php foreach ($pmProjects as $pr): ?>
            <option value="<?= (int)$pr['id'] ?>" <?= $projectFilter === (int)$pr['id'] ? 'selected' : '' ?>>
              <?= h(($pr['project_code'] ? $pr['project_code'] . ' · ' : '') . $pr['project_name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="fld">
        <label for="date_from">From date</label>
        <input id="date_from" type="date" name="date_from" value="<?= h($dateFrom) ?>">
      </div>
      <div class="fld">
        <label for="date_to">To date</label>
        <input id="date_to" type="date" name="date_to" value="<?= h($dateTo) ?>">
      </div>
      <button class="btn" type="submit">Apply Filters</button>
      <?php if ($projectFilter || $dateFrom || $dateTo): ?>
        <a class="btn line" href="reports.php?tab=<?= h($tab) ?>">Reset</a>
      <?php endif; ?>
    </form>

    <?php if ($dbErrors): ?>
      <div class="msg err"><strong>Could not load report data:</strong> <?= h($dbErrors[0]) ?></div>
    <?php endif; ?>

    <section class="kpis">
      <div class="kpi forest">
        <div class="lbl">Total Budget</div>
        <div class="val"><?= peso($totBudget) ?></div>
        <div class="foot"><?= count($summaryRows) ?> project(s) in scope</div>
      </div>
      <div class="kpi lime">
        <div class="lbl">Approved Spend</div>
        <div class="val"><?= peso($totSpend) ?></div>
        <div class="foot"><?= $totBudget > 0 ? number_format(($totSpend / $totBudget) * 100, 1) : '0.0' ?>% of budget used</div>
      </div>
      <div class="kpi">
        <div class="lbl">Budget Remaining</div>
        <div class="val"><?= peso($totRemain) ?></div>
        <div class="foot">Est. material usage: <?= peso($totMatCost) ?></div>
      </div>
      <div class="kpi">
        <div class="lbl">Avg Progress</div>
        <div class="val"><?= number_format($avgProgress, 1) ?>%</div>
        <div class="foot"><?= $overdueTasks ?> overdue schedule task(s)</div>
      </div>
    </section>

    <?php if ($tab === 'overview'): ?>
      <section class="card">
        <div class="card-head">
          <div>
            <h2>Executive Project Summary</h2>
            <p>Combined snapshot from <code>v_project_summary</code> scoped to your supervised projects.</p>
          </div>
        </div>
        <?php if (!$summaryRows): ?>
          <div class="empty">No projects match the selected filter.</div>
        <?php else: ?>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Project</th>
                  <th>Client &amp; Dates</th>
                  <th>Status</th>
                  <th class="num">Budget</th>
                  <th class="num">Approved Spend</th>
                  <th class="num">Remaining</th>
                  <th>Progress</th>
                  <th class="num">Team</th>
                  <th class="num">Pending</th>
                </tr>
              </thead>
              <tbody>
              <?php foreach ($summaryRows as $r):
                $pct = min(100, max(0, (float)$r['latest_progress_pct']));
                $stCls = match ($r['status']) { 'ongoing', 'completed' => 'ok', 'on_hold' => 'warn', default => '' };
              ?>
                <tr>
                  <td>
                    <strong><?= h($r['project_name']) ?></strong><br>
                    <small style="color:var(--muted)"><?= h($r['project_code'] ?: '—') ?> · <?= h($r['location'] ?: '—') ?></small>
                  </td>
                  <td>
                    <?= h($r['client_name'] ?: '—') ?><br>
                    <small style="color:var(--muted)"><?= h(dfmt($r['start_date'])) ?> → <?= h(dfmt($r['end_date'])) ?></small>
                  </td>
                  <td><span class="badge <?= $stCls ?>"><?= h(nice($r['status'])) ?></span></td>
                  <td class="num"><?= peso($r['budget']) ?></td>
                  <td class="num"><?= peso($r['approved_spend']) ?></td>
                  <td class="num" style="color:<?= (float)$r['budget_remaining'] < 0 ? 'var(--err)' : 'inherit' ?>;font-weight:700"><?= peso($r['budget_remaining']) ?></td>
                  <td>
                    <strong><?= number_format($pct, 1) ?>%</strong>
                    <div class="bar"><i style="width:<?= $pct ?>%"></i></div>
                  </td>
                  <td class="num"><?= (int)$r['active_staff'] ?> staff / <?= (int)$r['active_workers'] ?> workers</td>
                  <td class="num"><?= (int)$r['pending_submissions'] ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <?php if ($tab === 'financial'): ?>
      <section class="card">
        <div class="card-head">
          <div>
            <h2>Expense Breakdown by Category</h2>
            <p>Approved and pending totals within the selected project and date range.</p>
          </div>
        </div>
        <?php if (!$expenseByCat): ?>
          <div class="empty">No expenses found for this filter.</div>
        <?php else: ?>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Category</th>
                  <th class="num">Entries</th>
                  <th class="num">Approved Total</th>
                  <th class="num">Pending Total</th>
                </tr>
              </thead>
              <tbody>
              <?php foreach ($expenseByCat as $c): ?>
                <tr>
                  <td><strong><?= h($c['category_name']) ?></strong></td>
                  <td class="num"><?= (int)$c['item_count'] ?></td>
                  <td class="num"><strong><?= peso($c['approved_total']) ?></strong></td>
                  <td class="num"><?= peso($c['pending_total']) ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>

      <section class="card">
        <div class="card-head">
          <div>
            <h2>Expense Ledger</h2>
            <p>Detailed expense records submitted on your supervised projects.</p>
          </div>
        </div>
        <?php if (!$expenseRows): ?>
          <div class="empty">No expense records found.</div>
        <?php else: ?>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Date</th>
                  <th>Project</th>
                  <th>Category &amp; Description</th>
                  <th>Receipt</th>
                  <th class="num">Amount</th>
                  <th>Status</th>
                </tr>
              </thead>
              <tbody>
              <?php foreach ($expenseRows as $e):
                $stCls = match ($e['status']) { 'approved' => 'ok', 'rejected' => 'bad', default => 'warn' };
              ?>
                <tr>
                  <td><?= h(dfmt($e['expense_date'])) ?></td>
                  <td><strong><?= h($e['project_name']) ?></strong></td>
                  <td>
                    <strong><?= h($e['category_name']) ?></strong><br>
                    <small style="color:var(--muted)"><?= h($e['description']) ?> · By <?= h($e['submitted_by_name']) ?></small>
                  </td>
                  <td><?= h($e['receipt_no'] ?: '—') ?></td>
                  <td class="num"><strong><?= peso($e['amount']) ?></strong></td>
                  <td><span class="badge <?= $stCls ?>"><?= h(nice($e['status'])) ?></span></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <?php if ($tab === 'progress'): ?>
      <section class="card">
        <div class="card-head">
          <div>
            <h2>Daily Progress Reports</h2>
            <p>Submitted site progress entries with percentage completion and issues logged.</p>
          </div>
        </div>
        <?php if (!$progressRows): ?>
          <div class="empty">No progress reports found for this filter.</div>
        <?php else: ?>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Date</th>
                  <th>Project</th>
                  <th>Work Accomplished &amp; Issues</th>
                  <th class="num">Complete</th>
                  <th>Submitted By</th>
                  <th>Status</th>
                </tr>
              </thead>
              <tbody>
              <?php foreach ($progressRows as $pr):
                $stCls = match ($pr['status']) { 'approved' => 'ok', 'rejected' => 'bad', default => 'warn' };
              ?>
                <tr>
                  <td><?= h(dfmt($pr['report_date'])) ?></td>
                  <td><strong><?= h($pr['project_name']) ?></strong></td>
                  <td>
                    <?= h($pr['work_accomplished']) ?>
                    <?php if (!empty($pr['issues_encountered'])): ?>
                      <br><small style="color:var(--err)">Issue: <?= h($pr['issues_encountered']) ?></small>
                    <?php endif; ?>
                  </td>
                  <td class="num"><strong><?= number_format((float)$pr['percentage_complete'], 1) ?>%</strong></td>
                  <td><?= h($pr['submitted_by_name']) ?></td>
                  <td><span class="badge <?= $stCls ?>"><?= h(nice($pr['status'])) ?></span></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>

      <section class="card">
        <div class="card-head">
          <div>
            <h2>Work Schedules</h2>
            <p>Overdue tasks appear first when active.</p>
          </div>
        </div>
        <?php if (!$scheduleRows): ?>
          <div class="empty">No schedule tasks found for this filter.</div>
        <?php else: ?>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Task</th>
                  <th>Project</th>
                  <th>Assigned To</th>
                  <th>Start</th>
                  <th>End</th>
                  <th>Status</th>
                </tr>
              </thead>
              <tbody>
              <?php foreach ($scheduleRows as $s):
                $isOverdue = in_array($s['status'], ['pending', 'in_progress'], true) && $s['end_date'] < date('Y-m-d');
                $stCls = $s['status'] === 'completed' ? 'ok' : ($isOverdue || $s['status'] === 'cancelled' ? 'bad' : 'warn');
              ?>
                <tr>
                  <td><strong><?= h($s['task_name']) ?></strong></td>
                  <td><?= h($s['project_name']) ?></td>
                  <td><?= h($s['assigned_to_name'] ?: '—') ?></td>
                  <td><?= h(dfmt($s['start_date'])) ?></td>
                  <td><?= h(dfmt($s['end_date'])) ?> <?= $isOverdue ? '<span class="badge bad">Overdue</span>' : '' ?></td>
                  <td><span class="badge <?= $stCls ?>"><?= h(nice($s['status'])) ?></span></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <?php if ($tab === 'resources'): ?>
      <section class="card">
        <div class="card-head">
          <div>
            <h2>Material Consumption Log</h2>
            <p>Recorded (non-voided) material usage and estimated cost at current unit cost.</p>
          </div>
        </div>
        <?php if (!$consumptionRows): ?>
          <div class="empty">No material consumption records found.</div>
        <?php else: ?>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Date</th>
                  <th>Project</th>
                  <th>Material</th>
                  <th class="num">Qty Used</th>
                  <th class="num">Est. Cost</th>
                  <th>Recorded By</th>
                </tr>
              </thead>
              <tbody>
              <?php foreach ($consumptionRows as $mc): ?>
                <tr>
                  <td><?= h(dfmt($mc['date_used'])) ?></td>
                  <td><strong><?= h($mc['project_name']) ?></strong></td>
                  <td>
                    <strong><?= h($mc['material_name']) ?></strong><br>
                    <small style="color:var(--muted)"><?= h($mc['material_code'] ?: '—') ?><?= $mc['remarks'] ? ' · ' . h($mc['remarks']) : '' ?></small>
                  </td>
                  <td class="num"><strong><?= number_format((float)$mc['quantity_used'], 2) ?></strong> <?= h($mc['unit']) ?></td>
                  <td class="num"><?= peso($mc['est_cost']) ?></td>
                  <td><?= h($mc['recorded_by_name']) ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>

      <section class="card">
        <div class="card-head">
          <div>
            <h2>Equipment Allocations</h2>
            <p>Equipment issued to and returned from your supervised projects.</p>
          </div>
        </div>
        <?php if (!$allocationRows): ?>
          <div class="empty">No equipment allocations found for this filter.</div>
        <?php else: ?>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Equipment</th>
                  <th>Project</th>
                  <th class="num">Qty</th>
                  <th>Allocated</th>
                  <th>Returned</th>
                  <th>Status</th>
                </tr>
              </thead>
              <tbody>
              <?php foreach ($allocationRows as $ea):
                $stCls = $ea['status'] === 'allocated' ? 'warn' : 'ok';
              ?>
                <tr>
                  <td><strong><?= h($ea['equipment_name']) ?></strong> <small style="color:var(--muted)"><?= h($ea['equipment_code'] ?: '') ?></small></td>
                  <td><?= h($ea['project_name']) ?></td>
                  <td class="num"><strong><?= (int)$ea['quantity'] ?></strong></td>
                  <td><?= h(dfmt($ea['allocated_at'])) ?></td>
                  <td><?= h(dfmt($ea['returned_at'])) ?></td>
                  <td><span class="badge <?= $stCls ?>"><?= h(nice($ea['status'])) ?></span></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <?php if ($tab === 'workforce'): ?>
      <section class="card">
        <div class="card-head">
          <div>
            <h2>Assigned Staff (Site Engineers)</h2>
            <p>Current and past staff assignments on your supervised projects.</p>
          </div>
        </div>
        <?php if (!$staffRows): ?>
          <div class="empty">No staff assignments found.</div>
        <?php else: ?>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Project</th>
                  <th>Name &amp; Username</th>
                  <th>Project Role</th>
                  <th>Assigned</th>
                  <th>Status</th>
                </tr>
              </thead>
              <tbody>
              <?php foreach ($staffRows as $sf): ?>
                <tr>
                  <td><strong><?= h($sf['project_name']) ?></strong></td>
                  <td><?= h($sf['full_name']) ?> <small style="color:var(--muted)">(@<?= h($sf['username']) ?>)</small></td>
                  <td><?= h($sf['project_role']) ?></td>
                  <td><?= h(dfmt($sf['assigned_at'])) ?></td>
                  <td><span class="badge <?= $sf['status'] === 'active' ? 'ok' : '' ?>"><?= h(nice($sf['status'])) ?></span></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>

      <section class="card">
        <div class="card-head">
          <div>
            <h2>Assigned Workers</h2>
            <p>Worker deployments with trade position and daily rate.</p>
          </div>
        </div>
        <?php if (!$workerRows): ?>
          <div class="empty">No worker assignments found.</div>
        <?php else: ?>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Project</th>
                  <th>Worker</th>
                  <th>Position &amp; Role</th>
                  <th class="num">Daily Rate</th>
                  <th>Dates</th>
                  <th>Status</th>
                </tr>
              </thead>
              <tbody>
              <?php foreach ($workerRows as $w):
                $stCls = $w['status'] === 'active' ? 'ok' : ($w['status'] === 'reassigned' ? 'warn' : '');
              ?>
                <tr>
                  <td><strong><?= h($w['project_name']) ?></strong></td>
                  <td><strong><?= h($w['full_name']) ?></strong> <small style="color:var(--muted)"><?= h($w['worker_code'] ?: '') ?></small></td>
                  <td><?= h($w['position_name'] ?: '—') ?><?= $w['assigned_role'] ? ' · ' . h($w['assigned_role']) : '' ?></td>
                  <td class="num"><?= peso($w['daily_rate']) ?></td>
                  <td><?= h(dfmt($w['assigned_date'])) ?> → <?= $w['ended_date'] ? h(dfmt($w['ended_date'])) : 'Present' ?></td>
                  <td><span class="badge <?= $stCls ?>"><?= h(nice($w['status'])) ?></span></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
  </main>
</div>
</div>
</body>
</html>