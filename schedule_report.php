<?php
/*
 * ARCHION Project Manager — Schedule Reports (schedule_report.php)
 * Generates printable and exportable schedule reports for projects
 * supervised by the signed-in Project Manager (projects.manager_id).
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('project_manager');
$user['name'] = $user['name'] ?? $user['full_name'] ?? 'Project Manager';

if (function_exists('has_permission') && !has_permission('schedules.report')) {
    http_response_code(403);
    exit('Access denied: you do not have permission to generate schedule reports.');
}

require_once __DIR__ . '/_sidebar.php';

/* ---- helpers ---- */
if (!function_exists('h'))    { function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('nice')) { function nice($s): string { return ucfirst(str_replace('_', ' ', (string)$s)); } }
if (!function_exists('dfmt')) { function dfmt($d): string { return $d ? date('M j, Y', strtotime((string)$d)) : '—'; } }

function sched_days(array $s): int {
    if (empty($s['start_date']) || empty($s['end_date'])) return 0;
    return max(0, (int)round((strtotime((string)$s['end_date']) - strtotime((string)$s['start_date'])) / 86400) + 1);
}

function sched_visual_status(array $s): string {
    $st = strtolower((string)($s['status'] ?? ''));
    if (($s['project_status'] ?? '') === 'on_hold' && !in_array($st, ['completed', 'cancelled'], true)) {
        return 'halted';
    }
    if (!in_array($st, ['completed', 'cancelled'], true)
        && !empty($s['end_date']) && strtotime((string)$s['end_date']) < strtotime(date('Y-m-d'))) {
        return 'delayed';
    }
    return match ($st) {
        'pending'     => 'planned',
        'in_progress' => 'in_progress',
        'completed'   => 'completed',
        'cancelled'   => 'cancelled',
        default       => 'planned',
    };
}

function sched_badge_cls(string $vStatus): string {
    return match ($vStatus) {
        'in_progress', 'completed'       => 'ok',
        'planned'                        => 'warn',
        'delayed', 'halted', 'cancelled' => 'bad',
        default                          => '',
    };
}

function sched_elapsed_pct(array $s): int {
    $st = strtolower((string)($s['status'] ?? ''));
    if ($st === 'completed') return 100;
    if (in_array($st, ['cancelled', 'pending'], true)) return 0;
    $start = !empty($s['start_date']) ? strtotime((string)$s['start_date']) : null;
    $end   = !empty($s['end_date']) ? strtotime((string)$s['end_date']) : null;
    if (!$start || !$end || $end <= $start) return 50;
    return (int)min(99, max(0, round(((time() - $start) / ($end - $start)) * 100)));
}

/* ---- database connection fallback ---- */
$dbConfig = __DIR__ . '/../config/database.php';
if (!function_exists('db') && is_file($dbConfig)) require_once $dbConfig;

$managerId = (int)($user['id'] ?? $user['user_id'] ?? 0);
$dbErrors  = [];
$cnt       = ['progress' => 0, 'materials' => 0, 'equipment' => 0, 'expenses' => 0];
$pmProjects = [];
$allTasks   = [];

try {
    $stCnt = db()->prepare("
        SELECT 'progress' AS kind, COUNT(*) AS n
        FROM progress_reports x JOIN projects p ON p.id = x.project_id
        WHERE x.status = 'pending' AND p.manager_id = ?
        UNION ALL
        SELECT 'materials', COUNT(*)
        FROM material_requests x JOIN projects p ON p.id = x.project_id
        WHERE x.status = 'pending' AND p.manager_id = ?
        UNION ALL
        SELECT 'equipment', COUNT(*)
        FROM equipment_requests x JOIN projects p ON p.id = x.project_id
        WHERE x.status = 'pending' AND p.manager_id = ?
        UNION ALL
        SELECT 'expenses', COUNT(*)
        FROM expenses x JOIN projects p ON p.id = x.project_id
        WHERE x.status = 'pending' AND p.manager_id = ?
    ");
    $stCnt->execute([$managerId, $managerId, $managerId, $managerId]);
    foreach ($stCnt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cnt[$r['kind']] = (int)$r['n'];
    }

    $stProj = db()->prepare("
        SELECT id, project_code, project_name, status
        FROM projects
        WHERE manager_id = ?
        ORDER BY project_name ASC
    ");
    $stProj->execute([$managerId]);
    $pmProjects = $stProj->fetchAll(PDO::FETCH_ASSOC);

    /* ---- read filters ---- */
    $fProject = isset($_GET['project_id']) && $_GET['project_id'] !== '' ? (int)$_GET['project_id'] : 0;
    $fStatus  = strtolower(trim((string)($_GET['status'] ?? 'all')));
    $fFrom    = trim((string)($_GET['date_from'] ?? ''));
    $fTo      = trim((string)($_GET['date_to'] ?? ''));
    $fSearch  = trim((string)($_GET['q'] ?? ''));

    $sql = "
        SELECT s.id AS schedule_id, s.project_id, s.task_name, s.description,
               s.start_date, s.end_date, s.status, s.updated_at,
               u.full_name AS assigned_name,
               p.project_code, p.project_name, p.status AS project_status,
               issues.issues_encountered AS delay_reason
        FROM work_schedules s
        JOIN projects p ON p.id = s.project_id
        LEFT JOIN users u ON u.id = s.assigned_to
        LEFT JOIN progress_reports issues ON issues.id = (
            SELECT pr.id FROM progress_reports pr
            WHERE pr.project_id = s.project_id
              AND pr.status = 'approved'
              AND pr.issues_encountered IS NOT NULL
              AND TRIM(pr.issues_encountered) <> ''
            ORDER BY pr.report_date DESC, pr.id DESC
            LIMIT 1
        )
        WHERE p.manager_id = ?
    ";
    $params = [$managerId];

    if ($fProject > 0) {
        $sql .= " AND s.project_id = ?";
        $params[] = $fProject;
    }
    if ($fFrom !== '') {
        $sql .= " AND s.end_date >= ?";
        $params[] = $fFrom;
    }
    if ($fTo !== '') {
        $sql .= " AND s.start_date <= ?";
        $params[] = $fTo;
    }
    if ($fSearch !== '') {
        $sql .= " AND (s.task_name LIKE ? OR p.project_name LIKE ? OR COALESCE(u.full_name, '') LIKE ?)";
        $like = '%' . $fSearch . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }
    $sql .= " ORDER BY p.project_name ASC, s.start_date ASC, s.id ASC";

    $stTasks = db()->prepare($sql);
    $stTasks->execute($params);
    $rawTasks = $stTasks->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rawTasks as $row) {
        $vs = sched_visual_status($row);
        if ($fStatus !== 'all' && $vs !== $fStatus) {
            continue;
        }
        $row['visual_status'] = $vs;
        $row['duration_days'] = sched_days($row);
        $row['elapsed_pct']   = sched_elapsed_pct($row);
        $allTasks[] = $row;
    }
} catch (Throwable $e) {
    $dbErrors[] = $e->getMessage();
    error_log('[ARCHION schedule_report] ' . $e->getMessage());
}

/* ---- KPI & project summary ---- */
$kpi = [
    'total'       => count($allTasks),
    'in_progress' => 0,
    'planned'     => 0,
    'completed'   => 0,
    'delayed'     => 0,
    'halted'      => 0,
    'cancelled'   => 0,
];
$byProject = [];

foreach ($allTasks as $t) {
    $vs = $t['visual_status'];
    if (isset($kpi[$vs])) $kpi[$vs]++;

    $pid = (int)$t['project_id'];
    if (!isset($byProject[$pid])) {
        $byProject[$pid] = [
            'project_code'   => $t['project_code'] ?? '',
            'project_name'   => $t['project_name'] ?? '',
            'project_status' => $t['project_status'] ?? '',
            'total'          => 0,
            'completed'      => 0,
            'delayed'        => 0,
            'halted'         => 0,
            'in_progress'    => 0,
        ];
    }
    $byProject[$pid]['total']++;
    if ($vs === 'completed')   $byProject[$pid]['completed']++;
    if ($vs === 'delayed')     $byProject[$pid]['delayed']++;
    if ($vs === 'halted')      $byProject[$pid]['halted']++;
    if ($vs === 'in_progress') $byProject[$pid]['in_progress']++;
}

/* ---- CSV export ---- */
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="schedule_report_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, [
        'Schedule ID', 'Project Code', 'Project Name', 'Task Name',
        'Assigned Staff', 'Start Date', 'End Date', 'Duration (Days)',
        'Status', 'Elapsed %', 'Latest Approved Site Issue',
    ]);
    foreach ($allTasks as $t) {
        fputcsv($out, [
            $t['schedule_id'],
            $t['project_code'],
            $t['project_name'],
            $t['task_name'],
            $t['assigned_name'] ?: 'Unassigned',
            $t['start_date'],
            $t['end_date'],
            $t['duration_days'],
            nice($t['visual_status']),
            $t['elapsed_pct'] . '%',
            trim((string)($t['delay_reason'] ?? '')),
        ]);
    }
    fclose($out);
    exit;
}

$csvQuery = http_build_query(array_merge($_GET, ['export' => 'csv']));
$completionRate = $kpi['total'] > 0 ? round(($kpi['completed'] / $kpi['total']) * 100, 1) : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>Schedule Reports | ARCHION</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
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
button{font-family:inherit;cursor:pointer}
svg{display:block}
h1,h2{letter-spacing:-.03em;line-height:1.12}
<?= admin_sidebar_css() ?>
.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .grow{flex:1;min-width:0;font-size:.86rem;font-weight:600;color:var(--muted)}
.btn{display:inline-flex;align-items:center;gap:8px;background:var(--lime);color:var(--ink);font-weight:700;font-size:.84rem;padding:9px 15px;border-radius:8px;border:none;transition:background .2s}
.btn:hover{background:var(--lime-d)}
.btn.line{background:#fff;border:1px solid #dcdcd8}
.btn.line:hover{background:var(--paper)}
.btn svg{width:16px;height:16px}
.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}
.page-head{display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:14px}
.page-head h1{font-size:clamp(1.7rem,3vw,2.3rem);font-weight:800}
.page-head p{color:var(--muted);font-size:.9rem;margin-top:4px}
.head-actions{display:flex;gap:10px;flex-wrap:wrap}
.print-meta{display:none;font-size:.82rem;color:var(--muted);border-bottom:2px solid var(--forest);padding-bottom:10px;margin-bottom:6px}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:20px;box-shadow:var(--shadow-sm);min-width:0}
.card h2{font-size:1.05rem;font-weight:800;margin-bottom:4px}
.card .sub{font-size:.82rem;color:var(--muted);margin-bottom:14px}
.filters{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;align-items:end}
.field label{display:block;font-size:.72rem;font-weight:800;text-transform:uppercase;color:var(--muted);margin-bottom:5px;letter-spacing:.03em}
.field input,.field select{width:100%;padding:8px 11px;border:1px solid var(--line);border-radius:8px;background:var(--paper);font-family:inherit;font-size:.84rem;color:var(--ink)}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:14px}
.kpi{background:#fff;border:1px solid var(--line);border-radius:14px;padding:18px;box-shadow:var(--shadow-sm)}
.kpi .lbl{font-size:.72rem;font-weight:800;text-transform:uppercase;color:var(--muted);letter-spacing:.03em}
.kpi .val{font-size:2rem;font-weight:800;line-height:1.15;margin-top:4px}
.kpi .val.ok{color:var(--ok-ink)}.kpi .val.warn{color:var(--warn)}.kpi .val.bad{color:var(--err)}
.table-wrap{overflow-x:auto}
table{width:100%;border-collapse:collapse;font-size:.84rem;text-align:left}
th{background:var(--paper);padding:11px 14px;font-size:.72rem;font-weight:800;text-transform:uppercase;letter-spacing:.03em;color:var(--muted);border-bottom:1px solid var(--line);white-space:nowrap}
td{padding:11px 14px;border-bottom:1px solid var(--line);vertical-align:top}
tr:last-child td{border-bottom:none}
.pill{display:inline-block;padding:2px 9px;border-radius:999px;font-size:.7rem;font-weight:800;background:var(--grey);color:var(--muted);white-space:nowrap}
.pill.ok{background:var(--ok-bg);color:var(--ok-ink)}.pill.warn{background:var(--warn-bg);color:var(--warn)}.pill.bad{background:var(--err-bg);color:var(--err)}
.bar{height:6px;border-radius:999px;background:var(--grey);overflow:hidden;min-width:80px}
.bar i{display:block;height:100%;background:var(--lime-d)}
.bar i.late{background:var(--err)}.bar i.planned{background:var(--warn)}
.err-box{padding:12px 16px;border-radius:8px;background:var(--err-bg);border:1px solid var(--err-border);color:var(--err);font-size:.85rem}
.empty{color:var(--muted);font-size:.86rem;padding:18px 0;text-align:center}
@media print{
  .side,.topbar,.scrim,.no-print{display:none !important}
  .app{display:block !important}
  body{background:#fff}
  .content{padding:0;max-width:none}
  .card,.kpi{box-shadow:none;border-color:#ccc;break-inside:avoid}
  .print-meta{display:flex;justify-content:space-between;align-items:flex-end}
}
</style>
</head>
<body>
<div class="app">
<?php pm_sidebar_render($user, $cnt); ?>
<div class="main">
  <header class="topbar no-print">
    <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu"><?= admin_sidebar_ico('menu') ?></button>
    <div class="grow"><?= h(date('l, F j, Y')) ?></div>
    <a class="btn line" href="?<?= h($csvQuery) ?>">Export CSV</a>
    <button class="btn" type="button" onclick="window.print()">Print / Save PDF</button>
  </header>

  <main class="content">
    <div class="print-meta">
      <div>
        <strong style="font-size:1.1rem;color:#0F2019">ARCHION CWIMS — Schedule Report</strong><br>
        <span>Project Manager: <?= h($user['name']) ?></span>
      </div>
      <div style="text-align:right">
        Generated: <?= h(date('M j, Y g:i A')) ?><br>
        Matching Tasks: <?= (int)$kpi['total'] ?>
      </div>
    </div>

    <section class="page-head no-print">
      <div>
        <h1>Schedule Reports</h1>
        <p>Filter, review, print, or export task timelines across your supervised projects.</p>
      </div>
      <div class="head-actions">
        <a class="btn line" href="schedules.php">Back to Schedules</a>
      </div>
    </section>

    <?php if ($dbErrors): ?>
      <div class="err-box"><strong>Could not load report data:</strong> <?= h($dbErrors[0]) ?></div>
    <?php endif; ?>

    <section class="card no-print">
      <h2>Filter Report</h2>
      <p class="sub">Narrow down tasks by project, schedule status, date overlap, or keyword.</p>
      <form method="get" class="filters">
        <div class="field">
          <label for="project_id">Project</label>
          <select name="project_id" id="project_id">
            <option value="">All supervised projects</option>
            <?php foreach ($pmProjects as $p): ?>
              <option value="<?= (int)$p['id'] ?>"<?= $fProject === (int)$p['id'] ? ' selected' : '' ?>>
                <?= h($p['project_name']) ?> (<?= h($p['project_code']) ?>)
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="status">Status</label>
          <select name="status" id="status">
            <?php foreach (['all' => 'All statuses', 'in_progress' => 'In Progress', 'planned' => 'Planned', 'delayed' => 'Delayed', 'halted' => 'Halted (On Hold)', 'completed' => 'Completed', 'cancelled' => 'Cancelled'] as $val => $lbl): ?>
              <option value="<?= h($val) ?>"<?= $fStatus === $val ? ' selected' : '' ?>><?= h($lbl) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="date_from">From Date</label>
          <input type="date" name="date_from" id="date_from" value="<?= h($fFrom) ?>">
        </div>
        <div class="field">
          <label for="date_to">To Date</label>
          <input type="date" name="date_to" id="date_to" value="<?= h($fTo) ?>">
        </div>
        <div class="field">
          <label for="q">Search</label>
          <input type="text" name="q" id="q" placeholder="Task, project, or staff..." value="<?= h($fSearch) ?>">
        </div>
        <div style="display:flex;gap:8px">
          <button class="btn" type="submit">Apply</button>
          <a class="btn line" href="schedule_report.php">Reset</a>
        </div>
      </form>
    </section>

    <section class="kpis">
      <div class="kpi"><div class="lbl">Total Tasks</div><div class="val"><?= (int)$kpi['total'] ?></div></div>
      <div class="kpi"><div class="lbl">Completed</div><div class="val ok"><?= (int)$kpi['completed'] ?></div></div>
      <div class="kpi"><div class="lbl">In Progress</div><div class="val ok"><?= (int)$kpi['in_progress'] ?></div></div>
      <div class="kpi"><div class="lbl">Planned</div><div class="val warn"><?= (int)$kpi['planned'] ?></div></div>
      <div class="kpi"><div class="lbl">Delayed</div><div class="val bad"><?= (int)$kpi['delayed'] ?></div></div>
      <div class="kpi"><div class="lbl">Completion Rate</div><div class="val"><?= $completionRate ?>%</div></div>
    </section>

    <section class="card">
      <h2>Project Summary</h2>
      <p class="sub">Schedule health grouped by supervised project.</p>
      <?php if (!$byProject): ?>
        <p class="empty">No matching projects found for the selected filters.</p>
      <?php else: ?>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Project</th>
                <th>Project Status</th>
                <th>Total Tasks</th>
                <th>In Progress</th>
                <th>Completed</th>
                <th>Delayed</th>
                <th>Halted</th>
                <th>Done %</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($byProject as $bp):
                $pct = $bp['total'] > 0 ? round(($bp['completed'] / $bp['total']) * 100) : 0;
              ?>
              <tr>
                <td><strong><?= h($bp['project_name']) ?></strong><div style="font-size:.75rem;color:var(--muted)"><?= h($bp['project_code']) ?></div></td>
                <td><span class="pill <?= $bp['project_status'] === 'on_hold' ? 'bad' : 'ok' ?>"><?= h(nice($bp['project_status'])) ?></span></td>
                <td><?= (int)$bp['total'] ?></td>
                <td><?= (int)$bp['in_progress'] ?></td>
                <td><?= (int)$bp['completed'] ?></td>
                <td style="<?= $bp['delayed'] > 0 ? 'color:var(--err);font-weight:800' : '' ?>"><?= (int)$bp['delayed'] ?></td>
                <td><?= (int)$bp['halted'] ?></td>
                <td>
                  <div style="font-size:.74rem;font-weight:700;margin-bottom:3px"><?= $pct ?>%</div>
                  <div class="bar"><i style="width:<?= $pct ?>%"></i></div>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>

    <section class="card">
      <h2>Detailed Task Schedule</h2>
      <p class="sub">Elapsed % reflects timeline duration passed, not reported physical accomplishment.</p>
      <?php if (!$allTasks): ?>
        <p class="empty">No schedule records match your current filters.</p>
      <?php else: ?>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Task &amp; Project</th>
                <th>Assigned Staff</th>
                <th>Start</th>
                <th>End</th>
                <th>Days</th>
                <th>Elapsed</th>
                <th>Status</th>
                <th>Latest Site Issue</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($allTasks as $t):
                $vs = $t['visual_status'];
                $barCls = in_array($vs, ['delayed', 'halted', 'cancelled'], true) ? 'late' : ($vs === 'planned' ? 'planned' : '');
              ?>
              <tr>
                <td>
                  <strong><a href="schedule_details.php?id=<?= (int)$t['schedule_id'] ?>"><?= h($t['task_name']) ?></a></strong>
                  <div style="font-size:.75rem;color:var(--muted)"><?= h($t['project_name']) ?></div>
                </td>
                <td><?= h($t['assigned_name'] ?: 'Unassigned') ?></td>
                <td style="white-space:nowrap"><?= h(dfmt($t['start_date'])) ?></td>
                <td style="white-space:nowrap"><?= h(dfmt($t['end_date'])) ?></td>
                <td><?= (int)$t['duration_days'] ?></td>
                <td>
                  <div style="font-size:.72rem;font-weight:700;margin-bottom:2px"><?= (int)$t['elapsed_pct'] ?>%</div>
                  <div class="bar"><i class="<?= $barCls ?>" style="width:<?= (int)$t['elapsed_pct'] ?>%"></i></div>
                </td>
                <td><span class="pill <?= sched_badge_cls($vs) ?>"><?= h(nice($vs)) ?></span></td>
                <td style="font-size:.78rem;color:var(--muted);max-width:240px"><?= trim((string)($t['delay_reason'] ?? '')) !== '' ? h($t['delay_reason']) : '—' ?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>
  </main>
</div>
</div>
</body>
</html>