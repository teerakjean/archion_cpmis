<?php
/*
 * ARCHION Staff: Schedules.
 * Per the role permissions, a Site Engineer can view, create, edit and update the status of
 * schedule tasks for their ONE active project (schedules.view / create / edit / update).
 * Project Managers only view and report on schedules; they do not edit them here.
 * Finished (completed or cancelled) tasks are kept as history and cannot be changed.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('staff');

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
$uid = (int)$user['id'];
$error = false;
$today = date('Y-m-d');
$cnt = ['progress' => 0, 'materials' => 0, 'equipment' => 0, 'expenses' => 0];
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);

$project = null; $team = $tasks = [];
try {
    $project = rows("SELECT p.id, p.project_name, p.project_code FROM project_staff ps JOIN projects p ON p.id=ps.project_id
        WHERE ps.user_id=? AND ps.status='active' LIMIT 1", [$uid])[0] ?? null;
    $pid = (int)($project['id'] ?? 0);
    $team = $pid ? rows("SELECT u.id, u.full_name FROM project_staff ps JOIN users u ON u.id=ps.user_id
        WHERE ps.project_id=? AND ps.status='active' ORDER BY u.full_name", [$pid]) : [];
} catch (Throwable $e) { $error = true; $pid = 0; error_log('[ARCHION staff schedules] ' . $e->getMessage()); }

/* ---- actions: create, edit, status ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? '')) || !$pid) throw new RuntimeException('Your session expired or no project is assigned. Please try again.');
        $do = (string)($_POST['do'] ?? '');
        if ($do === 'save' && (has_permission('schedules.create') || has_permission('schedules.edit'))) {
            $id = (int)($_POST['id'] ?? 0);
            $name = trim((string)($_POST['task_name'] ?? ''));
            $start = (string)($_POST['start_date'] ?? ''); $end = (string)($_POST['end_date'] ?? '');
            $to = (int)($_POST['assigned_to'] ?? 0);
            if ($name === '' || !strtotime($start) || !strtotime($end)) throw new RuntimeException('Enter a task name, a start date and an end date.');
            if ($end < $start) throw new RuntimeException('The end date cannot be before the start date.');
            if (!in_array($to, array_map('intval', array_column($team, 'id')), true)) throw new RuntimeException('Choose someone assigned to this project.');
            $desc = trim((string)($_POST['description'] ?? '')) ?: null;
            if ($id) {
                if (!has_permission('schedules.edit')) throw new RuntimeException('You cannot edit schedules.');
                $st = db()->prepare("UPDATE work_schedules SET task_name=?, description=?, assigned_to=?, start_date=?, end_date=?, updated_by=?
                    WHERE id=? AND project_id=? AND status IN ('pending','in_progress')");
                $st->execute([$name, $desc, $to, $start, $end, $uid, $id, $pid]);
                $_SESSION['flash'] = ['ok', $st->rowCount() ? 'Task updated.' : 'Nothing was changed, or the task is already finished.'];
            } else {
                if (!has_permission('schedules.create')) throw new RuntimeException('You cannot create schedules.');
                db()->prepare("INSERT INTO work_schedules (project_id, task_name, description, assigned_to, start_date, end_date, status, created_by, updated_by)
                    VALUES (?,?,?,?,?,?,'pending',?,?)")->execute([$pid, $name, $desc, $to, $start, $end, $uid, $uid]);
                $_SESSION['flash'] = ['ok', 'Task added to the schedule.'];
            }
        } elseif ($do === 'status' && has_permission('schedules.update')) {
            $new = (string)($_POST['status'] ?? '');
            if (!in_array($new, ['pending', 'in_progress', 'completed', 'cancelled'], true)) throw new RuntimeException('Invalid status.');
            $st = db()->prepare("UPDATE work_schedules SET status=?, updated_by=? WHERE id=? AND project_id=? AND status IN ('pending','in_progress')");
            $st->execute([$new, $uid, (int)($_POST['id'] ?? 0), $pid]);
            $_SESSION['flash'] = ['ok', $st->rowCount() ? 'Status updated.' : 'That task is already finished and cannot be changed.'];
        } else {
            throw new RuntimeException('You do not have permission to do that.');
        }
    } catch (RuntimeException $e) {
        $_SESSION['flash'] = ['err', $e->getMessage()];
    } catch (Throwable $e) {
        $_SESSION['flash'] = ['err', 'Could not save. Please try again.'];
        error_log('[ARCHION staff schedules save] ' . $e->getMessage());
    }
    header('Location: schedules.php' . (!empty($_POST['id']) && ($_SESSION['flash'][0] ?? '') === 'err' ? '?edit=' . (int)$_POST['id'] : ''));
    exit;
}

/* ---- data ---- */
$filter = in_array($_GET['status'] ?? '', ['pending', 'in_progress', 'completed', 'cancelled', 'mine'], true) ? $_GET['status'] : 'all';
$edit = null;
try {
    if ($pid) {
        $tasks = rows("SELECT s.*, u.full_name AS assignee FROM work_schedules s LEFT JOIN users u ON u.id=s.assigned_to
            WHERE s.project_id=? ORDER BY s.status IN ('completed','cancelled'), s.end_date, s.id", [$pid]);
    }
    foreach (['progress' => ['progress_reports', 'submitted_by'], 'materials' => ['material_requests', 'requested_by'], 'equipment' => ['equipment_requests', 'requested_by'], 'expenses' => ['expenses', 'submitted_by']] as $k => [$t, $c]) {
        $cnt[$k] = (int)rows("SELECT COUNT(*) AS n FROM $t WHERE $c=? AND status='pending'", [$uid])[0]['n'];
    }
} catch (Throwable $e) { $error = true; error_log('[ARCHION staff schedules] ' . $e->getMessage()); }

$open = fn($t) => in_array($t['status'], ['pending', 'in_progress'], true);
$total = count(array_filter($tasks, fn($t) => $t['status'] !== 'cancelled'));
$done = count(array_filter($tasks, fn($t) => $t['status'] === 'completed'));
$doing = count(array_filter($tasks, fn($t) => $t['status'] === 'in_progress'));
$late = count(array_filter($tasks, fn($t) => $open($t) && $t['end_date'] < $today));
$mine = count(array_filter($tasks, fn($t) => $open($t) && (int)$t['assigned_to'] === $uid));
$shown = array_values(array_filter($tasks, fn($t) => $filter === 'all' || ($filter === 'mine' ? ($open($t) && (int)$t['assigned_to'] === $uid) : $t['status'] === $filter)));
if (isset($_GET['edit'])) foreach ($tasks as $t) if ((int)$t['id'] === (int)$_GET['edit'] && $open($t)) $edit = $t;
?>
<!DOCTYPE html>
<html lang="en">
<head><?= ui_head_tags('Schedules') ?><style>
.chips{display:flex;gap:8px;flex-wrap:wrap}.chip{border:1px solid #dcdcd8;background:#fff;border-radius:999px;padding:6px 14px;font-size:.8rem;font-weight:700}.chip.on{background:var(--forest);border-color:var(--forest);color:#fff}
.f{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:14px;align-items:end}.f .wide{grid-column:1/-1}
label{display:grid;gap:4px;font-size:.78rem;font-weight:700}
input,select,textarea{font:inherit;font-size:.9rem;padding:10px;border:1px solid #dcdcd8;border-radius:8px;background:#fff;width:100%}
button.btn{border:0;cursor:pointer;font-family:inherit}
.task{display:grid;gap:8px;padding:14px 0;border-bottom:1px solid var(--line)}.task:last-child{border:0}
.task .top{display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap}.task .top strong{font-size:.95rem}.task small{color:var(--muted);font-size:.78rem;display:block}
.task .ctl{display:flex;gap:8px;flex-wrap:wrap;align-items:center}.task select{width:auto;padding:6px 10px;font-size:.8rem}.task .btn{padding:6px 12px;font-size:.78rem}
</style></head>
<body>
<div class="app">
<?php staff_sidebar_render($user, $cnt); ?>
<div class="main">
<?= ui_topbar() ?>
<main class="content">
    <section class="hello">
        <h1>Schedules</h1>
        <p><?= $project ? h($project['project_name']) . '. Plan your tasks and keep their status up to date.' : 'The work schedule for your assigned project.' ?></p>
    </section>

    <?php if ($error): ?><div class="msg err"><strong>The schedule could not be loaded.</strong> Refresh the page, or contact the administrator if this keeps happening.</div><?php endif; ?>
    <?php if ($flash): ?><div class="msg <?= $flash[0] === 'err' ? 'err' : '' ?>" style="<?= $flash[0] === 'ok' ? 'background:var(--ok-bg);border-color:var(--lime-d);border-left-color:#6f9a1f;color:var(--ok-ink)' : '' ?>"><?= h($flash[1]) ?></div><?php endif; ?>
    <?php if (!$project && !$error): ?><div class="msg"><strong>No active project.</strong> Ask your Project Manager to assign you before you can plan tasks.</div><?php endif; ?>

    <?php if ($project): ?>
    <section class="kpis">
        <?= ui_kpi('forest', 'Schedule completed', $total ? round($done / $total * 100) . '%' : '0%', $done . ' of ' . $total . ' tasks done', $total ? $done / $total * 100 : 0) ?>
        <?= ui_kpi('white', 'In progress', $doing, 'Tasks being worked on') ?>
        <?= ui_kpi($late ? 'lime' : 'white', 'Overdue', $late, 'Open tasks past their end date') ?>
        <?= ui_kpi('white', 'Assigned to me', $mine, 'Open tasks') ?>
    </section>

    <?php if (has_permission('schedules.create') || ($edit && has_permission('schedules.edit'))): ?>
    <section class="card" id="form">
        <?= ui_head($edit ? 'Edit task' : 'Add a task', $edit ? 'Changes are saved to the project schedule' : 'New tasks start as Pending') ?>
        <form class="f" method="post" action="schedules.php">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="do" value="save"><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
            <label class="wide">Task name<input name="task_name" required maxlength="200" value="<?= h($edit['task_name'] ?? '') ?>"></label>
            <label>Assigned to<select name="assigned_to" required>
                <?php foreach ($team as $m): $sel = (int)($edit['assigned_to'] ?? $uid) === (int)$m['id']; ?><option value="<?= (int)$m['id'] ?>"<?= $sel ? ' selected' : '' ?>><?= h($m['full_name']) ?><?= (int)$m['id'] === $uid ? ' (me)' : '' ?></option><?php endforeach; ?>
            </select></label>
            <label>Start date<input type="date" name="start_date" required value="<?= h($edit['start_date'] ?? $today) ?>"></label>
            <label>End date<input type="date" name="end_date" required value="<?= h($edit['end_date'] ?? '') ?>"></label>
            <label class="wide">Description<textarea name="description" rows="2"><?= h($edit['description'] ?? '') ?></textarea></label>
            <div style="display:flex;gap:10px"><button class="btn" type="submit"><?= $edit ? 'Save changes' : 'Add task' ?></button><?php if ($edit): ?><a class="btn line" href="schedules.php">Cancel</a><?php endif; ?></div>
        </form>
    </section>
    <?php endif; ?>

    <section class="card">
        <?= ui_head('Project schedule', $project['project_code'] . ' · ' . count($shown) . ' task(s) shown') ?>
        <div class="chips" style="margin-bottom:6px">
            <?php foreach (['all' => 'All', 'mine' => 'Mine', 'pending' => 'Pending', 'in_progress' => 'In progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled'] as $k => $l): ?>
                <a class="chip<?= $filter === $k ? ' on' : '' ?>" href="schedules.php?status=<?= h($k) ?>"><?= h($l) ?></a>
            <?php endforeach; ?>
        </div>
        <?php foreach ($shown as $t): $isOpen = $open($t); $isLate = $isOpen && $t['end_date'] < $today; ?>
        <div class="task">
            <div class="top"><div><strong><?= h($t['task_name']) ?></strong>
                <small><?= h($t['assignee'] ?: 'Unassigned') ?><?= (int)$t['assigned_to'] === $uid ? ' (you)' : '' ?> · <?= h(d($t['start_date'])) ?> to <?= h(d($t['end_date'])) ?></small></div>
                <div><?= $isLate ? '<span class="pill bad">Overdue</span> ' : '' ?><?= ui_pill($t['status']) ?></div></div>
            <?php if ($t['description']): ?><small><?= h($t['description']) ?></small><?php endif; ?>
            <?php if ($isOpen): ?>
            <div class="ctl">
                <?php if (has_permission('schedules.update')): ?>
                <form method="post" action="schedules.php" class="ctl">
                    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="do" value="status"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                    <select name="status" aria-label="Status"><?php foreach (['pending' => 'Pending', 'in_progress' => 'In progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled'] as $k => $l): ?><option value="<?= $k ?>"<?= $t['status'] === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
                    <button class="btn" type="submit">Update status</button>
                </form><?php endif; ?>
                <?php if (has_permission('schedules.edit')): ?><a class="btn line" href="schedules.php?edit=<?= (int)$t['id'] ?>#form">Edit</a><?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endforeach; if (!$shown): ?><p class="empty">No tasks to show.</p><?php endif; ?>
    </section>
    <?php endif; ?>
</main>
</div>
</div>
</body>
</html>