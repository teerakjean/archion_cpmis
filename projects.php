<?php
/* ARCHION Staff: My project. Read-only. Staff work on ONE active project; ended assignments show as history.
 * No budget, create, edit or archive: those belong to the Project Manager and Administrator. */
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
$list = [];
try {
    $list = rows("SELECT p.id, p.project_code, p.project_name, p.location, p.client_name, p.start_date, p.end_date, p.status,
            m.full_name AS manager, ps.project_role, ps.status AS my_status, ps.assigned_at,
            (SELECT r.percentage_complete FROM progress_reports r WHERE r.project_id=p.id AND r.status='approved' ORDER BY r.report_date DESC, r.id DESC LIMIT 1) AS progress,
            (SELECT COUNT(*) FROM work_schedules s WHERE s.project_id=p.id AND s.status IN ('pending','in_progress')) AS open_tasks,
            (SELECT COUNT(*) FROM project_assignments a WHERE a.project_id=p.id AND a.status='active') AS workers
        FROM project_staff ps JOIN projects p ON p.id=ps.project_id LEFT JOIN users m ON m.id=p.manager_id
        WHERE ps.user_id=? ORDER BY ps.status='active' DESC, ps.assigned_at DESC", [$uid]);
    foreach (['progress' => ['progress_reports', 'submitted_by'], 'materials' => ['material_requests', 'requested_by'], 'equipment' => ['equipment_requests', 'requested_by'], 'expenses' => ['expenses', 'submitted_by']] as $k => [$t, $c]) {
        $cnt[$k] = (int)rows("SELECT COUNT(*) AS n FROM $t WHERE $c=? AND status='pending'", [$uid])[0]['n'];
    }
} catch (Throwable $e) { $error = true; error_log('[ARCHION staff projects] ' . $e->getMessage()); }
$active = array_values(array_filter($list, fn($x) => $x['my_status'] === 'active'));
$past   = array_values(array_filter($list, fn($x) => $x['my_status'] !== 'active'));
$cur = $active[0] ?? null;
?>
<!DOCTYPE html>
<html lang="en">
<head><?= ui_head_tags('My project') ?><style>.facts{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:16px}.facts small{display:block;color:var(--muted);font-size:.74rem;font-weight:700}.facts b{font-size:.92rem}.back{font-size:.84rem;font-weight:700;color:var(--muted)}</style></head>
<body>
<div class="app">
<?php staff_sidebar_render($user, $cnt); ?>
<div class="main">
<?= ui_topbar() ?>
<main class="content">
    <section class="hello">
        <h1>My project</h1>
        <p>The project your Project Manager assigned you to. You can view it and send reports, requests and expenses for it.</p>
    </section>
    <?php if ($error): ?><div class="msg err"><strong>The project could not be loaded.</strong> Refresh the page, or contact the administrator if this keeps happening.</div><?php endif; ?>
    <?php if (!$cur && !$error): ?><div class="msg"><strong>No active project.</strong> Ask your Project Manager to assign you to a project.</div><?php endif; ?>

    <?php if ($cur): $pr = (float)$cur['progress']; $pid = (int)$cur['id']; ?>
    <section class="kpis">
        <?= ui_kpi('forest', 'Project progress', $pr . '%', 'Latest approved daily report', $pr) ?>
        <?= ui_kpi('white', 'Open tasks', (int)$cur['open_tasks'], 'Pending or in progress') ?>
        <?= ui_kpi('white', 'Workers on site', (int)$cur['workers'], 'Currently assigned') ?>
        <?= ui_kpi('lime', 'Waiting for review', array_sum($cnt), 'Your pending submissions') ?>
    </section>

    <section class="card">
        <?= ui_head($cur['project_name'], $cur['project_code'] . ' · ' . $cur['location'], 'project_details.php?id=' . $pid, 'View details') ?>
        <div class="facts">
            <div><small>Status</small><?= ui_pill($cur['status']) ?></div>
            <div><small>Client</small><b><?= h($cur['client_name'] ?: 'Not set') ?></b></div>
            <div><small>Project Manager</small><b><?= h($cur['manager'] ?: 'Not assigned') ?></b></div>
            <div><small>Your role</small><b><?= h($cur['project_role'] ?: 'Site Engineer') ?></b></div>
            <div><small>Start</small><b><?= h(d($cur['start_date'])) ?></b></div>
            <div><small>Target end</small><b><?= h(d($cur['end_date'])) ?></b></div>
        </div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:20px">
            <?= ui_btn('progress.php?action=new&project_id=' . $pid, 'Log daily progress') ?>
            <?= ui_btn('stock.php', 'Record consumption', 'line') ?>
            <?= ui_btn('materials.php?action=new&project_id=' . $pid, 'Request materials', 'line') ?>
            <?= ui_btn('expenses.php?action=new&project_id=' . $pid, 'Submit expense', 'line') ?>
            <?= ui_btn('project_details.php?id=' . $pid, 'Full details', 'line') ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($past): ?>
    <section class="card">
        <?= ui_head('Previous assignments', 'Projects you were assigned to before') ?>
        <div class="rows">
        <?php foreach ($past as $x): ?>
            <a class="row" <?= staff_href('project_details.php?id=' . (int)$x['id']) ?>><div class="t"><strong><?= h($x['project_name']) ?></strong><small><?= h($x['project_code'] . ' · ' . $x['location']) ?> · <?= h($x['project_role']) ?></small></div><div class="r"><?= ui_pill($x['status']) ?></div></a>
        <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>
</main>
</div>
</div>
</body>
</html>