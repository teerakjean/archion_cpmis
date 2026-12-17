<?php
/*
 * ARCHION Staff (Site Engineer) dashboard.
 * Responsibilities (IT307 documentation): works on ONE assigned project; manages schedules,
 * submits daily reports, requests materials and equipment, records consumption,
 * logs maintenance and expenses, and tracks the status of their own submissions.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('staff');

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function peso($n): string { return '₱' . number_format((float)$n, 2); }
function rows(string $sql, array $args = []): array { $st = db()->prepare($sql); $st->execute($args); return $st->fetchAll(); }
function ago(?string $d): string { return $d ? date('M j', strtotime($d)) : ''; }
function ico(string $n): string { return admin_sidebar_ico($n); }

function ui_pill(string $status): string {
    $tone = ['approved' => 'ok', 'completed' => 'ok', 'ongoing' => 'ok', 'pending' => 'warn', 'in_progress' => 'warn', 'rejected' => 'bad', 'cancelled' => 'bad'][$status] ?? '';
    return '<span class="pill ' . $tone . '">' . h(ucfirst(str_replace('_', ' ', $status))) . '</span>';
}
function ui_kpi(string $tone, string $label, $val, string $foot = '', ?float $meter = null, string $icon = ''): string {
    $m = $meter === null ? '' : '<div class="meter"><i style="width:' . max(0, min(100, $meter)) . '%"></i></div>';
    return "<div class=\"kpi $tone\"><div class=\"lbl\">" . h($label) . "</div><div class=\"val\">" . h($val) . "</div>$m<div class=\"foot\">" . h($foot) . '</div></div>';
}
function ui_tile(string $href, string $icon, $n, string $label): string {
    return '<a class="q' . ($n ? ' hot' : '') . '" href="' . h($href) . '">' . ico($icon) . '<div><b>' . (int)$n . '</b><span>' . h($label) . '</span></div></a>';
}
function ui_head(string $title, string $sub = '', string $href = '', string $link = 'View all'): string {
    return '<div class="card-head"><div><h2>' . h($title) . '</h2>' . ($sub ? '<p>' . h($sub) . '</p>' : '') . '</div>'
        . ($href ? '<div class="head-r"><a class="view-all" href="' . h($href) . '">' . h($link) . '</a></div>' : '') . '</div>';
}
function ui_topbar(): string {
    return '<header class="topbar"><button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu">' . ico('menu')
        . '</button><div class="grow">' . h(date('l, F j, Y')) . '</div><button class="pillbtn" onclick="window.print()">Export</button></header>';
}
function ui_head_tags(string $title): string {
    return '<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . h($title) . ' | ARCHION</title>'
        . '<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet"><style>' . ui_css() . '</style>';
}
function ui_css(): string {
    return <<<'CSS'
:root{--lime:#C6E86B;--lime-d:#B3D84F;--forest:#0F2019;--ink:#111;--paper:#F6F6F4;--muted:#5d6560;--line:#e6e6e2;--err:#8a2a22;--err-bg:#fdf2f1;--warn:#8a5a00;--warn-bg:#fdf0d5;--ok-bg:#e6f1d2;--ok-ink:#2c4a14;--font:'Manrope',system-ui,sans-serif;--shadow-sm:0 2px 8px rgba(0,0,0,.03);--shadow-md:0 6px 20px rgba(0,0,0,.06)}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:var(--font);color:var(--ink);background:var(--paper);line-height:1.55;overflow-x:hidden}
a{color:inherit;text-decoration:none} svg{display:block} h1,h2{letter-spacing:-.03em;line-height:1.12}
CSS . admin_sidebar_css() . <<<'CSS'

.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .grow{flex:1;font-size:.86rem;font-weight:600;color:var(--muted)}
.pillbtn,.view-all{border:1px solid #dcdcd8;background:#fff;border-radius:999px;padding:7px 14px;font:700 .8rem var(--font);color:var(--ink)}
.btn{display:inline-flex;align-items:center;gap:8px;background:var(--lime);color:var(--ink);font-weight:700;font-size:.85rem;padding:10px 16px;border-radius:8px;transition:all .2s}
.btn:hover{background:var(--lime-d)} .btn svg{width:16px;height:16px} .btn.line{background:#fff;border:1px solid #dcdcd8}
.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}
.hello h1{font-size:clamp(1.7rem,3.2vw,2.4rem);font-weight:800}
.hello p{color:var(--muted);font-size:.92rem;margin-top:6px}
.msg{padding:14px 18px;font-size:.88rem;border-radius:6px;background:var(--warn-bg);border:1px solid #f4dfa7;border-left:4px solid #d9a21b;color:var(--warn)}
.msg.err{background:var(--err-bg);border-color:#f3c3bf;border-left-color:var(--err);color:var(--err)}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;min-width:0;box-shadow:var(--shadow-sm)}
.card-head{display:flex;justify-content:space-between;gap:12px;margin-bottom:16px}
.card-head h2{font-size:1.12rem;font-weight:800} .card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,200px),1fr));gap:16px}
.kpi{clip-path:polygon(0 0,calc(100% - 30px) 0,100% 30px,100% 100%,0 100%);display:flex;flex-direction:column;gap:6px;padding:22px}
.kpi.forest{background:var(--forest);color:#fff} .kpi.lime{background:var(--lime);color:var(--forest)} .kpi.white{background:#fff;border:1px solid var(--line)}
.kpi .lbl{font-size:.84rem;font-weight:700;opacity:.85}.kpi .val{font-size:clamp(2rem,3.2vw,2.6rem);font-weight:800;letter-spacing:-.03em;line-height:1.1}.kpi .foot{font-size:.78rem;opacity:.75}
.meter{height:8px;border-radius:999px;background:rgba(0,0,0,.1);overflow:hidden}.forest .meter{background:rgba(255,255,255,.16)}.meter i{display:block;height:100%;background:var(--lime);border-radius:999px}.card .meter i{background:#6f9a1f}
.queue{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px}
.q{display:flex;align-items:center;gap:14px;padding:16px;border:1px solid var(--line);border-radius:12px;background:var(--paper);transition:all .2s}
.q:hover{background:#fff;box-shadow:var(--shadow-sm)} .q svg{width:20px;height:20px;color:var(--muted)}
.q b{font-size:1.6rem;font-weight:800;line-height:1}.q span{display:block;font-size:.76rem;font-weight:600;color:var(--muted)}
.q.hot{background:var(--ok-bg);border-color:var(--lime-d)}
.split{display:grid;grid-template-columns:minmax(0,1.15fr) minmax(0,1fr);gap:20px}
.g3{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,300px),1fr));gap:20px}
.rows{display:grid;gap:14px}.row{display:flex;align-items:center;gap:12px;min-width:0}
.row .t{flex:1;min-width:0}.row .t strong{display:block;font-size:.9rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.row .t small{display:block;color:var(--muted);font-size:.76rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.row .r{text-align:right;font-size:.8rem;font-weight:700;flex:none}
.empty{color:var(--muted);font-size:.86rem;padding:8px 0}
.pill{display:inline-block;font-size:.72rem;font-weight:800;border-radius:999px;padding:2px 10px;background:#eee;color:#444}
.pill.ok{background:var(--ok-bg);color:var(--ok-ink)}.pill.warn{background:var(--warn-bg);color:var(--warn)}.pill.bad{background:var(--err-bg);color:var(--err)}
.acts{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,230px),1fr));gap:16px}
.act{display:grid;gap:10px;align-content:start}.act .ic{width:40px;height:40px;border-radius:8px;background:var(--forest);color:var(--lime);display:grid;place-items:center}.act .ic svg{width:20px;height:20px}
.act p{color:var(--muted);font-size:.84rem}.act .go{display:flex;gap:10px;flex-wrap:wrap}
.info{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:16px 24px}
.info div small{display:block;font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)}
.info div b{display:block;font-size:.92rem;font-weight:700;margin-top:2px;overflow-wrap:anywhere}
.tl{margin-top:18px}.tl .bar{height:10px;border-radius:999px;background:#eceee8;overflow:hidden}.tl .bar i{display:block;height:100%;background:#6f9a1f;border-radius:999px}
.tl .ends{display:flex;justify-content:space-between;font-size:.74rem;color:var(--muted);margin-top:6px;font-weight:600}
.trend{display:flex;align-items:flex-end;gap:10px;height:150px;padding-top:8px}
.trend .col{flex:1;min-width:0;display:flex;flex-direction:column;justify-content:flex-end;align-items:center;gap:6px;height:100%}
.trend .col i{display:block;width:100%;max-width:44px;background:var(--lime-d);border-radius:6px 6px 0 0;min-height:4px}
.trend .col b{font-size:.74rem;font-weight:800}.trend .col span{font-size:.68rem;color:var(--muted);font-weight:600}
.msg a{font-weight:800;text-decoration:underline;margin-left:6px}
.msg.info-msg{background:#eef5fb;border-color:#c9ddee;border-left-color:#3a7ab8;color:#1d4468}
.note{font-size:.84rem;color:var(--muted)} .note b{color:var(--ink)}
.dot{display:inline-block;width:8px;height:8px;border-radius:50%;background:#d9a21b;margin-right:6px}
@media(max-width:1100px){.split{grid-template-columns:minmax(0,1fr)}}
@media print{.side,.topbar,.scrim{display:none}.app{display:block}}
CSS;
}

require_once __DIR__ . '/_sidebar.php';

$uid   = (int)$user['id'];
$first = explode(' ', trim((string)($user['name'] ?? $user['full_name'] ?? 'there')))[0];
$today = date('Y-m-d');
$error = false;
$project = null;
$mine = $fix = $tasks = $workers = $low = $usage = $onsite = $maint = $miles = $trend = $notes = [];
$cnt = ['progress' => 0, 'materials' => 0, 'equipment' => 0, 'expenses' => 0];
$progress = 0.0;
$logs = $maintOpen = $workerCount = 0;
$reportedToday = false;
$lastReport = null;
$taskStat = ['open' => 0, 'late' => 0, 'mine' => 0, 'done' => 0, 'all' => 0];
$spent = ['approved' => 0.0, 'pending' => 0.0];
$msDone = $msAll = 0;

/* [label, table, submitter column, detail expression, module page] */
$types = [
    'progress'  => ['Daily report', 'progress_reports', 'submitted_by', "CONCAT('Report for ', report_date)", 'progress.php'],
    'materials' => ['Material request', 'material_requests', 'requested_by', 'purpose', 'materials.php'],
    'equipment' => ['Equipment request', 'equipment_requests', 'requested_by', 'purpose', 'equipment.php'],
    'expenses'  => ['Expense', 'expenses', 'submitted_by', 'description', 'expenses.php'],
];
try {
    $project = rows("SELECT p.id, p.project_name, p.project_code, p.location, p.client_name, p.status, p.start_date, p.end_date, p.budget,
            m.full_name AS manager_name, ps.project_role, ps.duties, ps.responsibilities
        FROM project_staff ps JOIN projects p ON p.id=ps.project_id LEFT JOIN users m ON m.id=p.manager_id
        WHERE ps.user_id=? AND ps.status='active' LIMIT 1", [$uid])[0] ?? null;

    /* My submissions: recent items, rejected items and pending counts are fetched separately so nothing is capped wrongly. */
    foreach ($types as $key => [$label, $table, $by, $detail, $page]) {
        $cols = "'$label' AS type, '$page' AS page, $detail AS detail, status, remarks, created_at";
        foreach (rows("SELECT $cols FROM $table WHERE $by=? ORDER BY created_at DESC LIMIT 10", [$uid]) as $r) $mine[] = $r;
        foreach (rows("SELECT $cols FROM $table WHERE $by=? AND status='rejected' ORDER BY created_at DESC LIMIT 5", [$uid]) as $r) $fix[] = $r;
        $cnt[$key] = (int)(rows("SELECT COUNT(*) AS n FROM $table WHERE $by=? AND status='pending'", [$uid])[0]['n'] ?? 0);
    }
    usort($mine, fn($a, $b) => strcmp((string)$b['created_at'], (string)$a['created_at']));
    usort($fix,  fn($a, $b) => strcmp((string)$b['created_at'], (string)$a['created_at']));

    if ($project) {
        $pid = (int)$project['id'];
        $progress = (float)(rows("SELECT percentage_complete FROM progress_reports WHERE project_id=? AND status='approved' ORDER BY report_date DESC, id DESC LIMIT 1", [$pid])[0]['percentage_complete'] ?? 0);
        $trend = array_reverse(rows("SELECT report_date, percentage_complete FROM progress_reports WHERE project_id=? AND status='approved' ORDER BY report_date DESC, id DESC LIMIT 7", [$pid]));
        $reportedToday = (int)rows("SELECT COUNT(*) AS n FROM progress_reports WHERE project_id=? AND submitted_by=? AND report_date=?", [$pid, $uid, $today])[0]['n'] > 0;
        $lastReport = rows("SELECT MAX(report_date) AS d FROM progress_reports WHERE project_id=? AND submitted_by=?", [$pid, $uid])[0]['d'] ?? null;

        $tasks = rows("SELECT task_name, end_date, status, assigned_to FROM work_schedules WHERE project_id=? AND status IN ('pending','in_progress') ORDER BY end_date LIMIT 6", [$pid]);
        foreach (rows("SELECT status, COUNT(*) AS n, SUM(end_date<?) AS late, SUM(assigned_to=?) AS mine FROM work_schedules WHERE project_id=? GROUP BY status", [$today, $uid, $pid]) as $s) {
            $taskStat['all'] += (int)$s['n'];
            if ($s['status'] === 'completed') $taskStat['done'] += (int)$s['n'];
            if (in_array($s['status'], ['pending', 'in_progress'], true)) {
                $taskStat['open'] += (int)$s['n']; $taskStat['late'] += (int)$s['late']; $taskStat['mine'] += (int)$s['mine'];
            }
        }

        $workerCount = (int)rows("SELECT COUNT(*) AS n FROM project_assignments WHERE project_id=? AND ended_date IS NULL", [$pid])[0]['n'];
        $workers = rows("SELECT w.full_name, a.assigned_role FROM project_assignments a JOIN workers w ON w.id=a.worker_id WHERE a.project_id=? AND a.ended_date IS NULL ORDER BY w.full_name LIMIT 6", [$pid]);

        foreach (rows("SELECT status, SUM(amount) AS total FROM expenses WHERE project_id=? GROUP BY status", [$pid]) as $e) {
            if (isset($spent[$e['status']])) $spent[$e['status']] = (float)$e['total'];
        }
        $usage = rows("SELECT m.material_name, m.unit, c.quantity_used, c.date_used FROM material_consumption c JOIN materials m ON m.id=c.material_id
            WHERE c.project_id=? AND c.status='recorded' ORDER BY c.date_used DESC, c.id DESC LIMIT 5", [$pid]);
        $onsite = rows("SELECT e.equipment_name, a.quantity, a.allocated_at FROM equipment_allocations a JOIN equipment e ON e.id=a.equipment_id
            WHERE a.project_id=? AND a.status='allocated' ORDER BY a.allocated_at DESC LIMIT 5", [$pid]);
        $miles = rows("SELECT title, due_date, status FROM project_milestones WHERE project_id=? AND status<>'completed' ORDER BY due_date IS NULL, due_date, sort_order LIMIT 4", [$pid]);
        $ms = rows("SELECT COUNT(*) AS n, SUM(status='completed') AS d FROM project_milestones WHERE project_id=?", [$pid])[0] ?? [];
        $msAll = (int)($ms['n'] ?? 0); $msDone = (int)($ms['d'] ?? 0);
    }
    $low = rows('SELECT material_name, stock_quantity, unit FROM materials WHERE stock_quantity<=reorder_level ORDER BY stock_quantity LIMIT 5');
    $logs = (int)rows('SELECT COUNT(*) AS n FROM equipment_maintenance WHERE recorded_by=?', [$uid])[0]['n'];
    $maintOpen = (int)rows("SELECT COUNT(*) AS n FROM equipment_maintenance WHERE recorded_by=? AND status IN ('scheduled','in_progress')", [$uid])[0]['n'];
    $maint = rows("SELECT e.equipment_name, mt.maintenance_type, mt.status, mt.maintenance_date, mt.next_due_date FROM equipment_maintenance mt JOIN equipment e ON e.id=mt.equipment_id
        WHERE mt.recorded_by=? ORDER BY mt.maintenance_date DESC, mt.id DESC LIMIT 4", [$uid]);
    $notes = rows('SELECT subject, message, is_read, created_at FROM admin_messages WHERE receiver_id IS NULL OR receiver_id=? ORDER BY created_at DESC LIMIT 3', [$uid]);
} catch (Throwable $e) {
    $error = true;
    error_log('[ARCHION staff dashboard] ' . $e->getMessage());
}

$waiting = array_sum($cnt);
$late = $taskStat['late'];
$budget = $project ? (float)$project['budget'] : 0.0;
$budgetPct = $budget > 0 ? round($spent['approved'] / $budget * 100, 1) : 0.0;
$schedPct = $taskStat['all'] > 0 ? round($taskStat['done'] / $taskStat['all'] * 100) : 0;
$daysLeft = ($project && $project['end_date']) ? (int)floor((strtotime($project['end_date']) - strtotime($today)) / 86400) : null;
$timePct = 0.0;
if ($project && $project['start_date'] && $project['end_date']) {
    $span = strtotime($project['end_date']) - strtotime($project['start_date']);
    $timePct = $span > 0 ? max(0, min(100, (strtotime($today) - strtotime($project['start_date'])) / $span * 100)) : 0;
}
$actions = [
    ['progress',  'Log daily progress',  'Record work completed, percentage and issues for today.', 'progress.php?action=new', 'New report'],
    ['materials', 'Record consumption',  'Enter materials used. Stock is reduced automatically.',  'stock.php', 'Open stock'],
    ['requests',  'Request materials',   'Ask for materials your project needs.',                  'materials.php?action=new', 'New request'],
    ['equipment', 'Equipment',           'Request equipment and log maintenance.',                 'equipment.php', 'Open equipment'],
    ['expenses',  'Submit an expense',   'Send project expenses for review.',                      'expenses.php?action=new', 'New expense'],
    ['badge',     'Schedules',           'Create and update tasks for your project.',              'schedules.php', 'Open schedule'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head><?= ui_head_tags('Staff Dashboard') ?></head>
<body>
<div class="app">
<?php staff_sidebar_render($user, $cnt); ?>
<div class="main">
<?= ui_topbar() ?>
<main class="content">
    <section class="hello">
        <h1>Welcome back, <?= h($first) ?></h1>
        <p><?php if ($project): ?><?= h($project['project_name']) ?> · <?= h($project['location']) ?> · You are <?= h($project['project_role'] ?: 'Site Engineer') ?><?php else: ?>Your site work, submissions and tasks at a glance.<?php endif; ?></p>
    </section>

    <?php if ($error): ?><div class="msg err"><strong>Some dashboard information could not be loaded.</strong> Refresh the page, or contact the administrator if this keeps happening.</div><?php endif; ?>
    <?php if (!$project && !$error): ?><div class="msg"><strong>No project is assigned to you yet.</strong> Staff work on one project at a time. Ask your Project Manager to assign you before submitting reports or requests.</div><?php endif; ?>
    <?php if ($project && !$reportedToday): ?><div class="msg"><strong>Today's daily report is not submitted yet.</strong><?= $lastReport ? ' Your last report was for ' . h(date('M j', strtotime($lastReport))) . '.' : ' You have not submitted any report on this project.' ?><a href="progress.php?action=new">Log it now</a></div><?php endif; ?>
    <?php if ($late): ?><div class="msg err"><strong><?= (int)$late ?> task<?= $late === 1 ? ' is' : 's are' ?> overdue.</strong> Update the status or move the dates in your schedule.<a href="schedules.php">Open schedule</a></div><?php endif; ?>
    <?php foreach ($notes as $n): if ((int)$n['is_read'] === 0): ?>
        <div class="msg info-msg"><strong><?= h($n['subject']) ?></strong> · <?= h(mb_strimwidth((string)$n['message'], 0, 140, '…')) ?> <small>(<?= h(ago($n['created_at'])) ?>, from the Administrator)</small></div>
    <?php endif; endforeach; ?>

    <section class="kpis">
        <?= ui_kpi('forest', 'Project progress', $progress . '%', $project ? 'Latest approved daily report' : 'No project linked', $progress) ?>
        <?= ui_kpi('white', 'Waiting for review', $waiting, 'Your pending submissions') ?>
        <?= ui_kpi($fix ? 'lime' : 'white', 'Need your correction', count($fix), 'Rejected by the Project Manager') ?>
        <?= ui_kpi('white', 'Open tasks', $taskStat['open'], $late . ' overdue · ' . $taskStat['mine'] . ' assigned to you', $taskStat['all'] ? (float)$schedPct : null) ?>
        <?= ui_kpi('white', 'Approved expenses', peso($spent['approved']), $budget > 0 ? $budgetPct . '% of ' . peso($budget) . ' budget' : 'No budget set', $budget > 0 ? $budgetPct : null) ?>
        <?= ui_kpi('white', 'Days remaining', $daysLeft === null ? '—' : ($daysLeft < 0 ? abs($daysLeft) . ' over' : $daysLeft), $project && $project['end_date'] ? 'Target finish ' . date('M j, Y', strtotime($project['end_date'])) : 'No end date set', $project && $project['end_date'] ? $timePct : null) ?>
    </section>

    <?php if ($project): ?>
    <section class="split">
        <div class="card">
            <?= ui_head('Project overview', $project['project_name'], 'project_details.php', 'Details') ?>
            <div class="info">
                <div><small>Code</small><b><?= h($project['project_code'] ?: '—') ?></b></div>
                <div><small>Status</small><b><?= ui_pill((string)$project['status']) ?></b></div>
                <div><small>Project Manager</small><b><?= h($project['manager_name'] ?: 'Not assigned') ?></b></div>
                <div><small>Client</small><b><?= h($project['client_name'] ?: '—') ?></b></div>
                <div><small>Location</small><b><?= h($project['location'] ?: '—') ?></b></div>
                <div><small>Your role</small><b><?= h($project['project_role'] ?: 'Site Engineer') ?></b></div>
                <div><small>Workers on site</small><b><?= (int)$workerCount ?></b></div>
                <div><small>Milestones</small><b><?= $msAll ? $msDone . ' of ' . $msAll . ' done' : '—' ?></b></div>
                <div><small>Pending spend</small><b><?= h(peso($spent['pending'])) ?></b></div>
            </div>
            <?php if ($project['start_date'] && $project['end_date']): ?>
            <div class="tl"><div class="bar"><i style="width:<?= round($timePct) ?>%"></i></div>
                <div class="ends"><span><?= h(date('M j, Y', strtotime($project['start_date']))) ?></span><span><?= round($timePct) ?>% of schedule elapsed vs <?= h($progress) ?>% work complete</span><span><?= h(date('M j, Y', strtotime($project['end_date']))) ?></span></div></div>
            <?php endif; ?>
        </div>
        <div class="card">
            <?= ui_head('Progress trend', 'Approved daily reports, latest 7', 'progress.php') ?>
            <?php if ($trend): ?>
            <div class="trend">
            <?php foreach ($trend as $t): $pc = (float)$t['percentage_complete']; ?>
                <div class="col"><b><?= h(rtrim(rtrim(number_format($pc, 1), '0'), '.')) ?>%</b><i style="height:<?= max(3, min(100, $pc)) ?>%"></i><span><?= h(ago($t['report_date'])) ?></span></div>
            <?php endforeach; ?>
            </div>
            <?php else: ?><p class="empty">No approved reports yet. The chart appears once your Project Manager approves a report.</p><?php endif; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($fix): ?>
    <section class="card">
        <?= ui_head('Needs your correction', 'Read the remarks, then submit again') ?>
        <div class="rows">
        <?php foreach (array_slice($fix, 0, 4) as $r): ?>
            <a class="row" href="<?= h($r['page']) ?>"><div class="t"><strong><?= h($r['type']) ?>: <?= h(mb_strimwidth((string)$r['detail'], 0, 50, '…')) ?></strong><small><?= h($r['remarks'] ?: 'No remarks left') ?></small></div><div class="r"><?= ui_pill('rejected') ?></div></a>
        <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <section>
        <div class="card-head"><div><h2>Your field tasks</h2><p>One click to the module you need</p></div></div>
        <div class="acts">
        <?php foreach ($actions as [$icon, $title, $text, $href, $btn]): ?>
            <div class="card act"><div class="ic"><?= ico($icon) ?></div><h2 style="font-size:1rem"><?= h($title) ?></h2><p><?= h($text) ?></p><div class="go"><a class="btn" href="<?= h($href) ?>"><?= h($btn) ?></a></div></div>
        <?php endforeach; ?>
        </div>
    </section>

    <section class="split">
        <div class="card">
            <?= ui_head('My submissions', 'Status of everything you sent for review') ?>
            <div class="rows">
            <?php foreach (array_slice($mine, 0, 8) as $r): ?>
                <a class="row" href="<?= h($r['page']) ?>"><div class="t"><strong><?= h($r['type']) ?>: <?= h(mb_strimwidth((string)$r['detail'], 0, 46, '…')) ?></strong><small><?= h(ago($r['created_at'])) ?><?= $r['remarks'] ? ' · ' . h($r['remarks']) : '' ?></small></div><div class="r"><?= ui_pill($r['status']) ?></div></a>
            <?php endforeach; if (!$mine): ?><p class="empty">You have not submitted anything yet.</p><?php endif; ?>
            </div>
        </div>
        <div class="card">
            <?= ui_head('Schedule', $taskStat['open'] . ' open · ' . $taskStat['done'] . ' of ' . $taskStat['all'] . ' completed', 'schedules.php') ?>
            <div class="rows">
            <?php foreach ($tasks as $t): ?>
                <div class="row"><div class="t"><strong><?= h($t['task_name']) ?></strong><small><?= (int)$t['assigned_to'] === $uid ? 'Assigned to you' : 'Team task' ?></small></div>
                <div class="r"><?= $t['end_date'] < date('Y-m-d') ? '<span class="pill bad">Overdue</span><br>' : '' ?><?= h(ago($t['end_date'])) ?></div></div>
            <?php endforeach; if (!$tasks): ?><p class="empty">No open tasks.</p><?php endif; ?>
            </div>
        </div>
    </section>

    <section class="g3">
        <div class="card">
            <?= ui_head('Workers on site', $workerCount . ' currently assigned' . ($workerCount > 6 ? ' (showing 6)' : ''), 'workers.php') ?>
            <div class="rows">
            <?php foreach ($workers as $w): ?>
                <div class="row"><div class="t"><strong><?= h($w['full_name']) ?></strong><small><?= h($w['assigned_role'] ?: 'Worker') ?></small></div></div>
            <?php endforeach; if (!$workers): ?><p class="empty">No workers assigned yet.</p><?php endif; ?>
            </div>
        </div>
        <div class="card">
            <?= ui_head('Materials running low', 'Warehouse stock at or below reorder level', 'stock.php') ?>
            <div class="rows">
            <?php foreach ($low as $m): ?>
                <div class="row"><div class="t"><strong><?= h($m['material_name']) ?></strong></div><div class="r"><span class="pill <?= (float)$m['stock_quantity'] <= 0 ? 'bad' : 'warn' ?>"><?= (float)$m['stock_quantity'] ?> <?= h($m['unit']) ?></span><br><a class="view-all" style="padding:2px 10px;font-size:.7rem" href="materials.php?action=new">Request</a></div></div>
            <?php endforeach; if (!$low): ?><p class="empty">Stock levels are healthy.</p><?php endif; ?>
            </div>
        </div>
        <?php if ($project && ($project['duties'] || $project['responsibilities'])): ?>
        <div class="card">
            <?= ui_head('Your duties', 'As set by your Project Manager') ?>
            <?php if ($project['duties']): ?><p class="note"><b>Duties</b><br><?= nl2br(h($project['duties'])) ?></p><?php endif; ?>
            <?php if ($project['responsibilities']): ?><p class="note" style="margin-top:10px"><b>Responsibilities</b><br><?= nl2br(h($project['responsibilities'])) ?></p><?php endif; ?>
        </div>
        <?php endif; ?>
    </section>

    <?php if ($project): ?>
    <section class="g3">
        <div class="card">
            <?= ui_head('Recent consumption', 'Materials used on your project', 'stock.php') ?>
            <div class="rows">
            <?php foreach ($usage as $u): ?>
                <div class="row"><div class="t"><strong><?= h($u['material_name']) ?></strong><small><?= h(ago($u['date_used'])) ?></small></div><div class="r"><?= (float)$u['quantity_used'] ?> <?= h($u['unit']) ?></div></div>
            <?php endforeach; if (!$usage): ?><p class="empty">No consumption recorded yet.</p><?php endif; ?>
            </div>
        </div>
        <div class="card">
            <?= ui_head('Equipment on site', 'Allocated to your project', 'equipment.php') ?>
            <div class="rows">
            <?php foreach ($onsite as $q): ?>
                <div class="row"><div class="t"><strong><?= h($q['equipment_name']) ?></strong><small>Since <?= h(ago($q['allocated_at'])) ?></small></div><div class="r">× <?= (int)$q['quantity'] ?></div></div>
            <?php endforeach; if (!$onsite): ?><p class="empty">No equipment allocated. Send a request if you need some.</p><?php endif; ?>
            </div>
        </div>
        <div class="card">
            <?= ui_head('Maintenance log', $logs . ' recorded · ' . $maintOpen . ' open', 'equipment.php') ?>
            <div class="rows">
            <?php foreach ($maint as $mt): ?>
                <div class="row"><div class="t"><strong><?= h($mt['equipment_name']) ?></strong><small><?= h($mt['maintenance_type']) ?><?= $mt['next_due_date'] ? ' · next due ' . h(ago($mt['next_due_date'])) : '' ?></small></div><div class="r"><?= ui_pill((string)$mt['status']) ?></div></div>
            <?php endforeach; if (!$maint): ?><p class="empty">You have not logged any maintenance.</p><?php endif; ?>
            </div>
        </div>
    </section>

    <?php if ($miles): ?>
    <section class="card">
        <?= ui_head('Upcoming milestones', $msDone . ' of ' . $msAll . ' completed') ?>
        <div class="rows">
        <?php foreach ($miles as $ms): $over = $ms['due_date'] && $ms['due_date'] < $today; ?>
            <div class="row"><div class="t"><strong><?= h($ms['title']) ?></strong><small><?= $ms['due_date'] ? 'Due ' . h(date('M j, Y', strtotime($ms['due_date']))) : 'No due date' ?></small></div>
            <div class="r"><?= $over ? '<span class="pill bad">Overdue</span>' : ui_pill((string)$ms['status']) ?></div></div>
        <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>
    <?php endif; ?>
</main>
</div>
</div>
</body>
</html>