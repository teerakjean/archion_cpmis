<?php
/* ARCHION Staff: Project details. Read-only, only for projects you are or were assigned to. No budget. */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('staff');

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function peso($n): string { return '₱' . number_format((float)$n, 2); }
function rows(string $sql, array $args = []): array { $st = db()->prepare($sql); $st->execute($args); return $st->fetchAll(); }
function ago(?string $d): string { return $d ? date('M j', strtotime($d)) : ''; }
function ico(string $n): string { return admin_sidebar_ico($n); }
function staff_ok(string $href): bool { return $href !== '' && is_file(__DIR__ . '/' . strtok($href, '?#')); }
function staff_href(string $href): string { return staff_ok($href) ? 'href="' . h($href) . '"' : 'title="This page is not built yet"'; }
function ui_btn(string $href, string $label, string $cls = ''): string {
    return staff_ok($href) ? '<a class="btn ' . $cls . '" href="' . h($href) . '">' . h($label) . '</a>'
        : '<span class="btn line" style="opacity:.55;cursor:not-allowed" title="This page is not built yet">' . h($label) . '</span>';
}

function ui_pill(string $status): string {
    $tone = ['approved' => 'ok', 'completed' => 'ok', 'ongoing' => 'ok', 'pending' => 'warn', 'planned' => 'warn', 'on_hold' => 'warn', 'ended' => 'bad', 'in_progress' => 'warn', 'rejected' => 'bad', 'cancelled' => 'bad'][$status] ?? '';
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
        . ($href && staff_ok($href) ? '<div class="head-r"><a class="view-all" href="' . h($href) . '">' . h($link) . '</a></div>' : '') . '</div>';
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
@media(max-width:1100px){.split{grid-template-columns:minmax(0,1fr)}}
@media print{.side,.topbar,.scrim{display:none}.app{display:block}}
CSS;
}

require_once __DIR__ . '/_sidebar.php';

function d(?string $v): string { return $v ? date('M j, Y', strtotime($v)) : 'Not set'; }
$uid = (int)$user['id'];
$error = false;
$cnt = ['progress' => 0, 'materials' => 0, 'equipment' => 0, 'expenses' => 0];
$pid = (int)($_GET['id'] ?? 0);
$p = null; $sched = $workers = $equip = $used = $reports = [];
$openTasks = 0;
try {
    /* No ?id= (for example from a bare link): fall back to the Staff member's active project. */
    if (!$pid) $pid = (int)(rows("SELECT project_id FROM project_staff WHERE user_id=? AND status='active' LIMIT 1", [$uid])[0]['project_id'] ?? 0);
    $p = rows("SELECT p.*, m.full_name AS manager, ps.project_role, ps.duties, ps.responsibilities, ps.status AS my_status
        FROM project_staff ps JOIN projects p ON p.id=ps.project_id LEFT JOIN users m ON m.id=p.manager_id
        WHERE ps.user_id=? AND p.id=? ORDER BY ps.status='active' DESC LIMIT 1", [$uid, $pid])[0] ?? null;
    if ($p) {
        $sched = rows("SELECT task_name, end_date, status, assigned_to FROM work_schedules WHERE project_id=? AND status<>'cancelled' ORDER BY (status IN ('pending','in_progress')) DESC, end_date LIMIT 8", [$pid]);
        $openTasks = (int)rows("SELECT COUNT(*) AS n FROM work_schedules WHERE project_id=? AND status IN ('pending','in_progress')", [$pid])[0]['n'];
        $workers = rows("SELECT w.full_name, a.assigned_role FROM project_assignments a JOIN workers w ON w.id=a.worker_id WHERE a.project_id=? AND a.status='active' ORDER BY w.full_name", [$pid]);
        $equip = rows("SELECT e.equipment_name, al.quantity FROM equipment_allocations al JOIN equipment e ON e.id=al.equipment_id WHERE al.project_id=? AND al.status='allocated' ORDER BY e.equipment_name", [$pid]);
        $used = rows("SELECT m.material_name, m.unit, SUM(c.quantity_used) AS qty FROM material_consumption c JOIN materials m ON m.id=c.material_id WHERE c.project_id=? AND c.status='recorded' GROUP BY m.id, m.material_name, m.unit ORDER BY qty DESC LIMIT 6", [$pid]);
        $reports = rows("SELECT report_date, percentage_complete, status, remarks FROM progress_reports WHERE project_id=? AND submitted_by=? ORDER BY report_date DESC, id DESC LIMIT 6", [$pid, $uid]);
        $row = rows("SELECT percentage_complete FROM progress_reports WHERE project_id=? AND status='approved' ORDER BY report_date DESC, id DESC LIMIT 1", [$pid]);
        $p['progress'] = $row ? $row[0]['percentage_complete'] : 0;
    }
    foreach (['progress' => ['progress_reports', 'submitted_by'], 'materials' => ['material_requests', 'requested_by'], 'equipment' => ['equipment_requests', 'requested_by'], 'expenses' => ['expenses', 'submitted_by']] as $k => [$t, $c]) {
        $cnt[$k] = (int)rows("SELECT COUNT(*) AS n FROM $t WHERE $c=? AND status='pending'", [$uid])[0]['n'];
    }
} catch (Throwable $e) { $error = true; error_log('[ARCHION staff project_details] ' . $e->getMessage()); }
if (!$p && !$error) http_response_code(404);
$isActive = $p && $p['my_status'] === 'active';
$pr = (float)($p['progress'] ?? 0);
?>
<!DOCTYPE html>
<html lang="en">
<head><?= ui_head_tags('Project details') ?><style>.facts{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:16px}.facts small{display:block;color:var(--muted);font-size:.74rem;font-weight:700}.facts b{font-size:.92rem}.back{font-size:.84rem;font-weight:700;color:var(--muted)}</style></head>
<body>
<div class="app">
<?php staff_sidebar_render($user, $cnt); ?>
<div class="main">
<?= ui_topbar() ?>
<main class="content">
    <a class="back" <?= staff_href('projects.php') ?>>&larr; Back to my project</a>
    <?php if ($error): ?><div class="msg err"><strong>The project could not be loaded.</strong> Refresh the page, or contact the administrator if this keeps happening.</div><?php endif; ?>
    <?php if (!$p && !$error): ?><div class="msg"><strong>Project not found.</strong> You can only open projects you are assigned to.</div><?php endif; ?>

    <?php if ($p): ?>
    <section class="hello">
        <h1><?= h($p['project_name']) ?></h1>
        <p><?= h($p['project_code']) ?> · <?= h($p['location']) ?> · <?= ui_pill($p['status']) ?><?= $isActive ? '' : ' ' . ui_pill('ended') ?></p>
    </section>

    <section class="kpis">
        <?= ui_kpi('forest', 'Project progress', $pr . '%', 'Latest approved daily report', $pr) ?>
        <?= ui_kpi('white', 'Open tasks', $openTasks, 'Pending or in progress') ?>
        <?= ui_kpi('white', 'Workers on site', count($workers), 'Currently assigned') ?>
        <?= ui_kpi('white', 'Equipment allocated', array_sum(array_column($equip, 'quantity')), 'Units on this project') ?>
    </section>

    <section class="card">
        <?= ui_head('Project information', 'Set by your Project Manager') ?>
        <div class="facts">
            <div><small>Client</small><b><?= h($p['client_name'] ?: 'Not set') ?></b></div>
            <div><small>Project Manager</small><b><?= h($p['manager'] ?: 'Not assigned') ?></b></div>
            <div><small>Your role</small><b><?= h($p['project_role'] ?: 'Site Engineer') ?></b></div>
            <div><small>Start</small><b><?= h(d($p['start_date'])) ?></b></div>
            <div><small>Target end</small><b><?= h(d($p['end_date'])) ?></b></div>
        </div>
        <?php if ($p['duties'] || $p['responsibilities']): ?>
        <div class="facts" style="margin-top:18px">
            <?php if ($p['duties']): ?><div><small>Your duties</small><b><?= nl2br(h($p['duties'])) ?></b></div><?php endif; ?>
            <?php if ($p['responsibilities']): ?><div><small>Your responsibilities</small><b><?= nl2br(h($p['responsibilities'])) ?></b></div><?php endif; ?>
        </div><?php endif; ?>
        <?php if ($isActive): ?>
        <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:20px">
            <?= ui_btn('progress.php?action=new&project_id=' . $pid, 'Log daily progress') ?>
            <?= ui_btn('stock.php', 'Record consumption', 'line') ?>
            <?= ui_btn('materials.php?action=new&project_id=' . $pid, 'Request materials', 'line') ?>
            <?= ui_btn('expenses.php?action=new&project_id=' . $pid, 'Submit expense', 'line') ?>
        </div><?php endif; ?>
    </section>

    <section class="split">
        <div class="card">
            <?= ui_head('Schedule', 'Tasks on this project', 'schedules.php') ?>
            <div class="rows">
            <?php foreach ($sched as $t): ?>
                <div class="row"><div class="t"><strong><?= h($t['task_name']) ?></strong><small><?= (int)$t['assigned_to'] === $uid ? 'Assigned to you' : 'Team task' ?> · Due <?= h(d($t['end_date'])) ?></small></div><div class="r"><?= ui_pill($t['status']) ?></div></div>
            <?php endforeach; if (!$sched): ?><p class="empty">No tasks scheduled.</p><?php endif; ?>
            </div>
        </div>
        <div class="card">
            <?= ui_head('My recent daily reports', 'Status and reviewer remarks', 'progress.php') ?>
            <div class="rows">
            <?php foreach ($reports as $r): ?>
                <div class="row"><div class="t"><strong><?= h(d($r['report_date'])) ?> · <?= (float)$r['percentage_complete'] ?>%</strong><small><?= h($r['remarks'] ?: 'No remarks') ?></small></div><div class="r"><?= ui_pill($r['status']) ?></div></div>
            <?php endforeach; if (!$reports): ?><p class="empty">You have not submitted a report for this project.</p><?php endif; ?>
            </div>
        </div>
    </section>

    <section class="g3">
        <div class="card">
            <?= ui_head('Workers on site', '', 'workers.php') ?>
            <div class="rows">
            <?php foreach ($workers as $w): ?>
                <div class="row"><div class="t"><strong><?= h($w['full_name']) ?></strong><small><?= h($w['assigned_role'] ?: 'Worker') ?></small></div></div>
            <?php endforeach; if (!$workers): ?><p class="empty">No workers assigned yet.</p><?php endif; ?>
            </div>
        </div>
        <div class="card">
            <?= ui_head('Equipment allocated', '', 'equipment.php') ?>
            <div class="rows">
            <?php foreach ($equip as $e): ?>
                <div class="row"><div class="t"><strong><?= h($e['equipment_name']) ?></strong></div><div class="r">Qty <?= (int)$e['quantity'] ?></div></div>
            <?php endforeach; if (!$equip): ?><p class="empty">No equipment allocated.</p><?php endif; ?>
            </div>
        </div>
        <div class="card">
            <?= ui_head('Materials used', '', 'stock.php') ?>
            <div class="rows">
            <?php foreach ($used as $u): ?>
                <div class="row"><div class="t"><strong><?= h($u['material_name']) ?></strong></div><div class="r"><?= (float)$u['qty'] ?> <?= h($u['unit']) ?></div></div>
            <?php endforeach; if (!$used): ?><p class="empty">No consumption recorded.</p><?php endif; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>
</main>
</div>
</div>
</body>
</html>