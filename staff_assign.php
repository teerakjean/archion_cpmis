<?php
/* ARCHION Project Manager: Staff assignment. Assign Staff (Site Engineers) to your own projects. One active project per engineer. */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('project_manager');
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
$csrf = $_SESSION['pm_csrf'] ??= bin2hex(random_bytes(32));
$isLive = isset($_GET['live']);
if ($isLive) session_write_close();

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function peso($n): string { return '₱' . number_format((float)$n, 2); }
function rows(string $sql, array $args = []): array { $st = db()->prepare($sql); $st->execute($args); return $st->fetchAll(); }
function ago(?string $d): string { return $d ? date('M j', strtotime($d)) : ''; }
function ico(string $n): string { return admin_sidebar_ico($n); }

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
@media(max-width:1100px){.split{grid-template-columns:minmax(0,1fr)}}
@media print{.side,.topbar,.scrim{display:none}.app{display:block}}
CSS;
}

require_once __DIR__ . '/_sidebar.php';

function d(?string $v): string { return $v ? date('M j, Y', strtotime($v)) : 'Not set'; }
function run(string $sql, array $a = []): int { $st = db()->prepare($sql); $st->execute($a); return $st->rowCount(); }
function post(string $k): string { return trim((string)($_POST[$k] ?? '')); }
/** Dropdown options. $items is value => label. */
function opts(array $items, $selected = ''): string {
    $o = '';
    foreach ($items as $val => $label) $o .= '<option value="' . h($val) . '"' . ((string)$val === (string)$selected ? ' selected' : '') . '>' . h($label) . '</option>';
    return $o;
}
/** Value of a dropdown that also allows typing your own. */
function choice(string $k): string { return post($k) === '__other' ? post($k . '_other') : post($k); }

const ROLES = ['Lead Site Engineer', 'Site Engineer', 'Assistant Site Engineer', 'QA/QC Engineer', 'Safety Officer'];
const DUTIES = ['Daily site inspection and progress reporting', 'Supervise slab and foundation works', 'Prepare and update work schedules', 'Record material consumption'];
const RESPONSIBILITIES = ['Quality of structural works and accuracy of site records', 'Safety compliance on site', 'Material and equipment requests for the site'];

$uid = (int)$user['id'];
$msg = '';
$mine = 'JOIN projects p ON p.id=ps.project_id WHERE p.manager_id=?';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($csrf, post('csrf'))) throw new InvalidArgumentException('Your form expired. Try again.');
        $do = post('do'); $row = (int)post('row'); $pid = (int)post('project_id');
        if (!in_array($do, ['assign', 'update', 'end'], true)) throw new InvalidArgumentException('Unknown action.');
        $old = null;
        if ($do !== 'assign') {
            $old = rows("SELECT ps.* FROM project_staff ps $mine AND ps.id=? AND ps.status='active'", [$uid, $row])[0] ?? null;
            if (!$old) throw new InvalidArgumentException('That assignment is no longer active.');
        }
        // A quick edit sends only project and role, so keep the saved text for the rest
        $role = choice('project_role');
        $duties = isset($_POST['duties']) ? choice('duties') : (string)($old['duties'] ?? '');
        $resp = isset($_POST['responsibilities']) ? choice('responsibilities') : (string)($old['responsibilities'] ?? '');
        if ($do !== 'end') {
            if (!preg_match('/^.{1,100}$/su', $role)) throw new InvalidArgumentException('Choose a role of up to 100 characters.');
            $moving = !$old || $pid !== (int)$old['project_id'];
            if ($moving && !rows("SELECT id FROM projects WHERE id=? AND manager_id=? AND status<>'completed'", [$pid, $uid])) throw new InvalidArgumentException('Choose one of your open projects.');
        }
        $insert = 'INSERT INTO project_staff (project_id, user_id, project_role, duties, responsibilities, assigned_by) VALUES (?,?,?,?,?,?)';
        $close = "UPDATE project_staff SET status='ended', ended_at=NOW() WHERE id=?";

        db()->beginTransaction();
        if ($do === 'assign') {
            $sid = (int)post('user_id');
            if (!rows("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND r.role_key='staff' AND u.status='active'", [$sid])) throw new InvalidArgumentException('Choose an engineer.');
            if (rows("SELECT id FROM project_staff WHERE user_id=? AND status='active'", [$sid])) throw new InvalidArgumentException('That engineer already has an active project.');
            run($insert, [$pid, $sid, $role, $duties, $resp, $uid]);
            $row = (int)db()->lastInsertId();
        } elseif ($do === 'end') {
            run($close, [$row]);
        } elseif ($moving) {
            // Transfer: close the old assignment so it stays in history, then open a new one
            run($close, [$row]);
            run($insert, [$pid, $old['user_id'], $role, $duties, $resp, $uid]);
            $row = (int)db()->lastInsertId();
        } else {
            run('UPDATE project_staff SET project_role=?, duties=?, responsibilities=? WHERE id=?', [$role, $duties, $resp, $row]);
        }
        run('INSERT INTO audit_log (user_id, action, entity_name, record_id, ip_address) VALUES (?,?,?,?,?)', [$uid, "staff_$do", 'project_staff', $row, $_SERVER['REMOTE_ADDR'] ?? null]);
        db()->commit();
        header('Location: ' . basename(__FILE__) . '?saved=1');
        exit;
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        if ($e instanceof InvalidArgumentException) $msg = $e->getMessage();
        else { error_log('[ARCHION pm assign] ' . $e->getMessage()); $msg = 'The change could not be saved.'; }
    }
}

$error = false; $active = $past = $free = $projects = $staff = $used = []; $edit = null;
$cnt = ['progress' => 0, 'materials' => 0, 'equipment' => 0, 'expenses' => 0];
try {
    $all = rows("SELECT ps.id, ps.project_role, ps.duties, ps.responsibilities, ps.status, ps.assigned_at, ps.ended_at, ps.project_id, u.full_name, p.project_name,
            (SELECT COUNT(*) FROM work_schedules s WHERE s.project_id=ps.project_id AND s.assigned_to=ps.user_id AND s.status IN ('pending','in_progress')) AS tasks
        FROM project_staff ps JOIN users u ON u.id=ps.user_id $mine ORDER BY p.project_name, u.full_name", [$uid]);
    $active = array_values(array_filter($all, fn($a) => $a['status'] === 'active'));
    $past = array_values(array_filter($all, fn($a) => $a['status'] !== 'active'));
    usort($past, fn($a, $b) => strcmp((string)$b['ended_at'], (string)$a['ended_at']));
    foreach ($active as $a) if ((int)$a['id'] === (int)($_GET['edit'] ?? 0)) $edit = $a;
    $free = rows("SELECT u.id, u.full_name FROM users u JOIN roles r ON r.id=u.role_id WHERE r.role_key='staff' AND u.status='active'
        AND NOT EXISTS (SELECT 1 FROM project_staff ps WHERE ps.user_id=u.id AND ps.status='active') ORDER BY u.full_name");
    $projects = rows("SELECT id, project_name FROM projects WHERE manager_id=? AND status<>'completed' ORDER BY project_name", [$uid]);
    $staff = rows("SELECT u.id, u.full_name, (SELECT COUNT(*) FROM project_staff ps WHERE ps.user_id=u.id AND ps.status='active') AS busy
        FROM users u JOIN roles r ON r.id=u.role_id WHERE r.role_key='staff' AND u.status='active' ORDER BY busy, u.full_name");
    $used = rows("SELECT ps.project_role, ps.duties, ps.responsibilities FROM project_staff ps $mine", [$uid]);
    foreach (['progress' => 'progress_reports', 'materials' => 'material_requests', 'equipment' => 'equipment_requests', 'expenses' => 'expenses'] as $k => $t) {
        $cnt[$k] = (int)rows("SELECT COUNT(*) AS n FROM $t x JOIN projects p ON p.id=x.project_id WHERE p.manager_id=? AND x.status='pending'", [$uid])[0]['n'];
    }
} catch (Throwable $e) { $error = true; error_log('[ARCHION pm assign] ' . $e->getMessage()); }

$pick = function (array $preset, string $col) use ($used): array {
    $all = array_values(array_unique(array_filter([...$preset, ...array_column($used, $col)])));
    return array_combine($all, $all);
};
$roles = $pick(ROLES, 'project_role');
$projectOpts = array_column($projects, 'project_name', 'id');

function render_live(array $active, array $past, array $free, array $projects, string $csrf, array $roles): void {
?>
<section class="kpis">
    <?= ui_kpi('forest', 'Assigned engineers', count($active), 'On your projects') ?>
    <?= ui_kpi('lime', 'Available engineers', count($free), 'No active project') ?>
    <?= ui_kpi('white', 'Open projects', count($projects), 'Not yet completed') ?>
</section>
<section class="card">
    <?= ui_head('Current assignments', 'Change the project or role, then save') ?>
    <div class="rows">
    <?php foreach ($active as $a): $options = array_column($projects, 'project_name', 'id') + [$a['project_id'] => $a['project_name']]; ?>
        <div class="row"><div class="t"><strong><?= h($a['full_name']) ?></strong><small><?= h('Since ' . d($a['assigned_at']) . ' · ' . (int)$a['tasks'] . ' open tasks') ?></small></div>
            <form class="quick" method="post" data-project="<?= (int)$a['project_id'] ?>" onsubmit="return this.project_id.value === this.dataset.project || confirm('Move this engineer to the other project? Open tasks stay on the old project.')">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="update"><input type="hidden" name="row" value="<?= (int)$a['id'] ?>">
                <select name="project_id" aria-label="Project"><?= opts($options, $a['project_id']) ?></select>
                <select name="project_role" aria-label="Role"><?= opts($roles, $a['project_role']) ?></select>
                <button class="pillbtn">Save</button>
            </form>
            <a class="view-all" href="?edit=<?= (int)$a['id'] ?>#assignForm">Details</a>
            <form method="post" onsubmit="return confirm('End this assignment?')"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="end"><input type="hidden" name="row" value="<?= (int)$a['id'] ?>"><button class="pillbtn">End</button></form></div>
    <?php endforeach; ?>
    <?php if (!$active): ?><p class="empty">No engineers are assigned to your projects.</p><?php endif; ?>
    </div>
</section>
    <section class="card">
        <?= ui_head('Available engineers') ?>
        <div class="rows">
        <?php foreach ($free as $u): ?>
            <div class="row"><div class="t"><strong><?= h($u['full_name']) ?></strong></div><span class="pill ok">Available</span></div>
        <?php endforeach; ?>
        <?php if (!$free): ?><p class="empty">Every engineer has an active project. End an assignment to free one.</p><?php endif; ?>
        </div>
    </section>
<section class="card">
    <?= ui_head('Assignment history') ?>
    <div class="rows">
    <?php foreach ($past as $a): ?>
        <div class="row"><div class="t"><strong><?= h($a['full_name']) ?></strong><small><?= h($a['project_name'] . ' · ' . $a['project_role'] . ' · ' . d($a['assigned_at']) . ' to ' . d($a['ended_at'])) ?></small></div><?= ui_pill('ended') ?></div>
    <?php endforeach; ?>
    <?php if (!$past): ?><p class="empty">No ended assignments yet.</p><?php endif; ?>
    </div>
</section>
<?php
}
if ($isLive) {
    header('X-Archion-Live: 1');
    header('Cache-Control: no-store');
    if ($error) { http_response_code(503); exit; }
    render_live($active, $past, $free, $projects, $csrf, $roles);
    exit;
}
// Use whichever render function this folder's _sidebar.php defines
$sidebar = current(array_filter(get_defined_functions()['user'], fn($n) => str_ends_with($n, 'sidebar_render')));
?>
<!DOCTYPE html>
<html lang="en">
<head><?= ui_head_tags('Staff assignment') ?><style>#live{display:grid;gap:20px;min-width:0}.fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:12px}.fields label{display:grid;gap:4px;font-size:.78rem;font-weight:700}.fields input,.fields select{font:inherit;font-size:.9rem;padding:9px;border:1px solid #dcdcd8;border-radius:8px;min-width:0}.quick{display:flex;gap:8px;flex-wrap:wrap}.quick select{font:inherit;font-size:.82rem;padding:7px;border:1px solid #dcdcd8;border-radius:8px;max-width:220px}#live .row{flex-wrap:wrap}#live .row .t{min-width:180px}button{cursor:pointer}.fields+.btn{margin-top:16px;border:0;cursor:pointer}</style></head>
<body>
<div class="app">
<?php if ($sidebar) $sidebar($user, $cnt); ?>
<div class="main">
<?= ui_topbar() ?>
<main class="content">
    <section class="hello"><h1>Staff assignment</h1><p>Assign site engineers to your projects. Each engineer can have one active project.</p><p id="liveState" role="status">Updates automatically</p></section>
    <?php if ($msg): ?><div class="msg err" role="alert"><?= h($msg) ?></div><?php elseif (isset($_GET['saved'])): ?><div class="msg">Changes saved.</div><?php endif; ?>
    <?php if ($error): ?><div class="msg err">Assignments could not be loaded. Refresh the page.</div><?php endif; ?>

    <form class="card" method="post" id="assignForm">
        <?= ui_head($edit ? 'Edit assignment' : 'Assign an engineer', $edit ? $edit['full_name'] . ' · ' . $edit['project_name'] : '', $edit ? basename(__FILE__) : '', 'Cancel') ?>
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="<?= $edit ? 'update' : 'assign' ?>"><input type="hidden" name="row" value="<?= (int)($edit['id'] ?? 0) ?>">
        <div class="fields">
            <?php if (!$edit): ?>
            <label>Engineer<select name="user_id" required><option value="">Choose</option><?php foreach ($staff as $u): ?><option value="<?= (int)$u['id'] ?>"<?= $u['busy'] ? ' disabled' : '' ?><?= (int)post('user_id') === (int)$u['id'] ? ' selected' : '' ?>><?= h($u['full_name'] . ($u['busy'] ? ' (already assigned)' : '')) ?></option><?php endforeach; ?></select></label>
            <?php endif; ?>
            <label>Project<select name="project_id" required><option value="">Choose</option><?= opts($projectOpts + ($edit ? [$edit['project_id'] => $edit['project_name']] : []), $_POST['project_id'] ?? $edit['project_id'] ?? '') ?></select></label>
            <?php foreach ([['project_role', 'Role', $roles, 'Site Engineer'], ['duties', 'Duties', $pick(DUTIES, 'duties'), ''], ['responsibilities', 'Responsibilities', $pick(RESPONSIBILITIES, 'responsibilities'), '']] as [$name, $label, $list, $def]):
                $sel = $_POST[$name] ?? $edit[$name] ?? $def; ?>
            <label><?= h($label) ?>
                <select name="<?= $name ?>" data-other="<?= $name ?>_other"><?= $name === 'project_role' ? '' : '<option value="">None</option>' ?><?= opts($list + ['__other' => 'Other (type your own)'], $sel) ?></select>
                <input name="<?= $name ?>_other" value="<?= h(post($name . '_other')) ?>" placeholder="Type the <?= h(strtolower($label)) ?>" aria-label="Own <?= h(strtolower($label)) ?>"<?= $name === 'project_role' ? ' maxlength="100"' : '' ?> hidden>
            </label>
            <?php endforeach; ?>
        </div>
        <button class="btn"><?= $edit ? 'Save changes' : 'Assign engineer' ?></button>
    </form>

    <div id="live"><?php render_live($active, $past, $free, $projects, $csrf, $roles); ?></div>
</main>
</div>
</div>
<script>
(() => {
    const box = document.getElementById('live'), state = document.getElementById('liveState');
    const url = new URL(location.href);
    url.searchParams.set('live', '1');
    let last = null, busy = false, dirty = false;
    box.addEventListener('change', () => { dirty = true; state.textContent = 'Updates paused until you save or reload.'; });
    document.querySelectorAll('select[data-other]').forEach(sel => {
        const input = sel.form.elements[sel.dataset.other];
        const sync = () => { input.required = sel.value === '__other'; input.hidden = !input.required; };
        sel.addEventListener('change', sync);
        sync();
    });
    async function refresh() {
        if (busy || dirty || document.hidden || box.contains(document.activeElement)) return;
        busy = true;
        try {
            const res = await fetch(url, {cache: 'no-store', credentials: 'same-origin'});
            if (!res.headers.has('X-Archion-Live')) {
                // Signed out or access changed: reload so the normal login check runs
                if (res.ok || res.redirected || res.status === 401 || res.status === 403) return location.reload();
                throw new Error(res.status);
            }
            if (!res.ok) throw new Error(res.status);
            const html = await res.text();
            if (dirty) return;
            if (html !== last) { box.innerHTML = html; last = html; }
            state.textContent = 'Live. Last checked ' + new Date().toLocaleTimeString();
        } catch (e) {
            state.textContent = 'Connection lost. Showing the last loaded data and retrying.';
        } finally { busy = false; }
    }
    setInterval(refresh, 5000);
    document.addEventListener('visibilitychange', refresh);
})();
</script>
</body>
</html>