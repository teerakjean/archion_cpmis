<?php
/*
 * ARCHION admin new schedule / task creation (FR-03)
 * Insert flow; mirrors project_new.php and schedule_details.php.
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
if (!function_exists('h')) { function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('nice')) { function nice($s): string { return ucfirst(str_replace('_', ' ', (string)$s)); } }
if (!function_exists('user_initials')) {
    function user_initials(string $name): string {
        $p = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY);
        if (!$p) return '?';
        $out = mb_substr($p[0], 0, 1);
        if (count($p) > 1) $out .= mb_substr(end($p), 0, 1);
        return mb_strtoupper($out);
    }
}

$dbErrors = [];
$validStatuses = ['planned', 'in_progress', 'completed', 'delayed', 'cancelled'];

/* Fetch active projects for the project selector dropdown */
$projects = [];
try {
    $projects = db()->query("SELECT project_id, project_name FROM projects WHERE archived_at IS NULL ORDER BY project_name")->fetchAll();
} catch (Throwable $e) {
    $dbErrors[] = "Could not load projects: " . $e->getMessage();
}

/* Pre-select project if passed via GET (e.g. creating task directly from a project detail view) */
$defaultProjectId = filter_input(INPUT_GET, 'project_id', FILTER_VALIDATE_INT) ?: 0;

/* ---- handle submission ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $task_name   = trim($_POST['task_name']   ?? '');
    $project_id  = filter_var($_POST['project_id'] ?? 0, FILTER_VALIDATE_INT);
    $assigned_to = trim($_POST['assigned_to'] ?? '');
    $start_date  = trim($_POST['start_date']  ?? '');
    $end_date    = trim($_POST['end_date']    ?? '');
    $status      = $_POST['status'] ?? 'planned';

    if ($task_name === '')                                      $dbErrors[] = 'Task name is required.';
    if (!$project_id || $project_id <= 0)                       $dbErrors[] = 'A valid project is required.';
    if ($start_date === '' || !strtotime($start_date))          $dbErrors[] = 'A valid start date is required.';
    if ($end_date !== '' && !strtotime($end_date))              $dbErrors[] = 'End date is not a valid date.';
    if ($end_date !== '' && strtotime($end_date) < strtotime($start_date)) {
        $dbErrors[] = 'End date must be on or after the start date.';
    }
    if (!in_array($status, $validStatuses, true))               $status = 'planned';

    if (!$dbErrors) {
        try {
            db()->beginTransaction();

            $stmt = db()->prepare("
                INSERT INTO work_schedules
                    (project_id, task_name, assigned_to, start_date, end_date, status, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $project_id,
                $task_name,
                $assigned_to !== '' ? $assigned_to : null,
                $start_date,
                $end_date !== '' ? $end_date : null,
                $status,
                $user['user_id'] ?? 1
            ]);
            $newSid = (int)db()->lastInsertId();

            $log = db()->prepare("
                INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks)
                VALUES (?, 'Create Schedule', 'work_schedules', ?, ?)
            ");
            $log->execute([$user['user_id'] ?? 1, $newSid, "Created schedule task: $task_name (" . nice($status) . ")"]);

            db()->commit();

            header("Location: schedule_details.php?id=$newSid");
            exit;
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            $dbErrors[] = 'Database error: ' . $e->getMessage();
        }
    }
}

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
} catch (Throwable $e) {}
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

function ico(string $n): string {
    static $p = [
        'dashboard' => '<rect x="3" y="3" width="7" height="9"/><rect x="14" y="3" width="7" height="5"/><rect x="14" y="12" width="7" height="9"/><rect x="3" y="16" width="7" height="5"/>',
        'projects'  => '<path d="M3 21h18M5 21V7l7-4 7 4v14M9 9h1M14 9h1M9 13h1M14 13h1M9 17h6"/>',
        'workers'   => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 1 0 7.75"/>',
        'materials' => '<path d="M21 8l-9-5-9 5v8l9 5 9-5z"/><path d="M3 8l9 5 9-5M12 13v8"/>',
        'equipment' => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9L7 7M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1"/>',
        'schedule'  => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'progress'  => '<path d="M3 17l6-6 4 4 8-8M15 7h6v6"/>',
        'requests'  => '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2M9 12h6M9 16h4"/>',
        'expenses'  => '<path d="M3 7a2 2 0 0 1 2-2h14v4M3 7v12a2 2 0 0 0 2 2h16V9H5a2 2 0 0 1-2-2zM16 15h2"/>',
        'reports'   => '<path d="M3 3v18h18M8 17V9M13 17V5M18 17v-6"/>',
        'users'     => '<circle cx="12" cy="8" r="4"/><path d="M4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1"/>',
        'audit'     => '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/>',
        'logout'    => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
        'menu'      => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'warning'   => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01"/>',
        'plus'      => '<path d="M12 5v14M5 12h14"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
}

/* FIXED: Added use ($defaultProjectId) so the closure can access it */
$v = function (string $key, $fallback = '') use ($defaultProjectId) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && array_key_exists($key, $_POST)) {
        return $_POST[$key];
    }
    if ($key === 'project_id' && $defaultProjectId > 0) return $defaultProjectId;
    return $fallback;
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>New Task | ARCHION</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root{
  --lime:#C6E86B;--lime-d:#B3D84F;--forest:#0F2019;--forest-2:#16302A;
  --ink:#111;--grey:#EDEDEC;--paper:#F6F6F4;--muted:#5d6560;--line:#e6e6e2;
  --err:#8a2a22;--err-bg:#fdf2f1;--err-border:#f3c3bf;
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
h1{letter-spacing:-.03em;line-height:1.12}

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
.btn.ghost{background:transparent;color:#cfd8d2;border:1px solid rgba(255,255,255,.18);display:inline-flex;align-items:center;gap:8px;font-weight:700;font-size:.85rem;padding:10px 16px;border-radius:8px;transition:all .2s}
.btn.ghost:hover{background:rgba(255,255,255,.07)}
.btn svg{width:16px;height:16px;flex:none}

.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .crumb{flex:1;min-width:0;display:flex;align-items:center;gap:8px;font-size:.85rem;font-weight:600;color:var(--muted);overflow:hidden}
.topbar .crumb a{color:var(--muted);white-space:nowrap}
.topbar .crumb a:hover{color:var(--ink)}
.topbar .crumb span.sep{opacity:.5}
.topbar .crumb strong{color:var(--ink);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:700}

.content{padding:clamp(16px,3vw,32px);display:grid;gap:24px;width:100%;max-width:1120px;margin:0 auto}

.page-head{display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:16px}
.page-head h1{font-size:clamp(1.7rem,3.2vw,2.4rem);font-weight:800}
.page-head p{color:var(--muted);font-size:.92rem;margin-top:6px}

.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:clamp(22px,3vw,34px);box-shadow:var(--shadow-sm)}
.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:22px 24px}
@media(max-width:720px){.form-grid{grid-template-columns:1fr}}
.form-group{display:flex;flex-direction:column;gap:6px}
.form-group.full{grid-column:1 / -1}
.form-group label{font-size:.82rem;font-weight:700;color:var(--ink)}
.form-group label span{color:var(--err)}
.form-control{width:100%;font-family:inherit;font-size:.9rem;color:var(--ink);background:var(--paper);border:1px solid var(--line);border-radius:8px;padding:10px 12px;transition:border-color .2s, background .2s}
.form-control:hover{background:#fff}
.form-control:focus{outline:none;border-color:var(--lime-d);background:#fff;box-shadow:0 0 0 3px rgba(198,232,107,.18)}
select.form-control{cursor:pointer}

.form-actions{display:flex;justify-content:flex-end;gap:12px;margin-top:28px;padding-top:22px;border-top:1px solid var(--line)}
.btn{display:inline-flex;align-items:center;gap:8px;font-weight:700;font-size:.9rem;padding:10px 20px;border-radius:8px;transition:all .2s;border:none}
.btn-primary{background:var(--lime);color:var(--ink)}
.btn-primary:hover{background:var(--lime-d);box-shadow:0 4px 12px rgba(198,232,107,.3)}
.btn-outline{background:#fff;color:var(--ink);border:1px solid var(--line)}
.btn-outline:hover{background:var(--paper)}

.msg{display:flex;align-items:flex-start;gap:12px;padding:14px 18px;font-size:.88rem;border-left:4px solid;border-radius:6px;box-shadow:var(--shadow-sm);background:#fff;margin-bottom:20px}
.msg svg{width:18px;height:18px;flex:none;margin-top:2px}
.msg.err{color:var(--err);border-color:var(--err);background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err)}

.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0 8px;font-weight:500}
@media(max-width:980px){
  .app{grid-template-columns:minmax(0,1fr)}
  .side{position:fixed;z-index:60;left:0;top:0;bottom:0;width:min(290px,86vw);transform:translateX(-102%)}
}
</style>
</head>
<body>
<div class="app">
<aside class="side" aria-label="Main navigation">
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
        <div class="who"><div class="avatar"><?= h($initials) ?></div><div style="min-width:0"><strong><?= h($userName) ?></strong><small>Administrator</small></div></div>
        <a class="btn ghost" href="../logout.php"><?= ico('logout') ?>Log out</a>
    </div>
</aside>

<div class="main">
<header class="topbar">
    <div class="crumb">
        <a href="schedules.php">Schedules</a>
        <span class="sep">/</span>
        <strong>New Task</strong>
    </div>
</header>

<main class="content">
    <section class="page-head">
        <div>
            <h1>New Schedule Task</h1>
            <p>Add a new timeline task and assign team members.</p>
        </div>
    </section>

    <?php if ($dbErrors): ?>
        <div class="msg err" role="alert">
            <?= ico('warning') ?>
            <div>
                <strong>Please fix the following error(s):</strong><br>
                <?= h(implode(' ', $dbErrors)) ?>
            </div>
        </div>
    <?php endif; ?>

    <section class="card">
        <form method="POST" action="schedule_new.php" novalidate>
            <div class="form-grid">
                <div class="form-group full">
                    <label for="task_name">Task Name <span>*</span></label>
                    <input type="text" id="task_name" name="task_name" class="form-control"
                           value="<?= h($v('task_name')) ?>" placeholder="e.g. Foundation Pouring & Curing" required autofocus>
                </div>

                <div class="form-group full">
                    <label for="project_id">Project <span>*</span></label>
                    <select id="project_id" name="project_id" class="form-control" required>
                        <option value="">Select project...</option>
                        <?php $curPrj = (int)$v('project_id'); ?>
                        <?php foreach ($projects as $p): ?>
                            <option value="<?= (int)$p['project_id'] ?>" <?= $curPrj === (int)$p['project_id'] ? 'selected' : '' ?>>
                                <?= h($p['project_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="start_date">Start Date <span>*</span></label>
                    <input type="date" id="start_date" name="start_date" class="form-control"
                           value="<?= h($v('start_date', date('Y-m-d'))) ?>" required>
                </div>

                <div class="form-group">
                    <label for="end_date">End Date</label>
                    <input type="date" id="end_date" name="end_date" class="form-control"
                           value="<?= h($v('end_date')) ?>">
                </div>

                <div class="form-group">
                    <label for="status">Status</label>
                    <select id="status" name="status" class="form-control">
                        <?php $curStat = $v('status', 'planned'); ?>
                        <?php foreach ($validStatuses as $st): ?>
                            <option value="<?= h($st) ?>" <?= $curStat === $st ? 'selected' : '' ?>><?= h(nice($st)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group full">
                    <label for="assigned_to">Assigned To <span style="color:var(--muted);font-weight:normal">(comma-separated names)</span></label>
                    <input type="text" id="assigned_to" name="assigned_to" class="form-control"
                           value="<?= h($v('assigned_to')) ?>" placeholder="e.g. Carlos Reyes, Miguel Santos">
                </div>
            </div>

            <div class="form-actions">
                <a href="schedules.php" class="btn btn-outline">Cancel</a>
                <button type="submit" class="btn btn-primary"><?= ico('plus') ?>Create Task</button>
            </div>
        </form>
    </section>

    <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
</main>
</div>
</div>
</body>
</html>