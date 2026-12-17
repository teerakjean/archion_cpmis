<?php
/*
 * ARCHION Admin — Positions (Master Data: master.workers / worker trades)
 * Aligned with _sidebar.php, dashboard.php, and archion_cwims schema.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('Admin');
require_once __DIR__ . '/_sidebar.php';

/* ---- database connection (same fallback pattern as dashboard.php / login.php) ---- */
$dbConfig = __DIR__ . '/../config/database.php';
if (!function_exists('db') && is_file($dbConfig)) {
    require_once $dbConfig;
}
foreach (['DB_HOST' => 'localhost', 'DB_NAME' => 'archion_cwims', 'DB_USER' => 'root', 'DB_PASS' => ''] as $k => $v) {
    if (!defined($k)) {
        define($k, $v);
    }
}
if (!function_exists('db')) {
    function db(): PDO
    {
        static $pdo = null;
        if ($pdo === null) {
            $pdo = new PDO(
                'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]
            );
        }
        return $pdo;
    }
}

try {
    db()->exec("SET time_zone = '" . date('P') . "'");
} catch (Throwable $e) {
    error_log('[CWIMS positions] time_zone: ' . $e->getMessage());
}

/* ---- helpers ---- */
if (!function_exists('h')) {
    function h($v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('peso')) {
    function peso($n): string
    {
        return '₱' . number_format((float)$n, 2);
    }
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
if (empty($_SESSION['csrf_positions'])) {
    $_SESSION['csrf_positions'] = bin2hex(random_bytes(24));
}
$csrfToken = (string)$_SESSION['csrf_positions'];

function log_position_audit(string $action, ?int $recordId, string $remarks): void
{
    global $user;
    if (function_exists('audit_log')) {
        try {
            audit_log($action, 'positions', $recordId, $remarks);
            return;
        } catch (Throwable $e) {
            // fallback below
        }
    }
    try {
        $stmt = db()->prepare(
            "INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks, ip_address)
             VALUES (:uid, :act, 'positions', :rid, :rem, :ip)"
        );
        $stmt->execute([
            ':uid' => $user['id'] ?? null,
            ':act' => $action,
            ':rid' => $recordId,
            ':rem' => $remarks,
            ':ip'  => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (Throwable $e) {
        error_log('[CWIMS positions audit] ' . $e->getMessage());
    }
}

/* ---- handle POST actions ---- */
$flashErr = '';
$flashOk  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrfToken, $postedToken)) {
        $flashErr = 'Invalid form token. Please refresh the page and try again.';
    } else {
        $action = (string)($_POST['action'] ?? '');

        try {
            if ($action === 'create') {
                $name = trim((string)($_POST['position_name'] ?? ''));

                if ($name === '' || mb_strlen($name) > 100) {
                    $flashErr = 'Position name is required and must be 100 characters or fewer.';
                } else {
                    $chk = db()->prepare(
                        "SELECT id FROM positions WHERE LOWER(position_name) = LOWER(:n) LIMIT 1"
                    );
                    $chk->execute([':n' => $name]);
                    if ($chk->fetch()) {
                        $flashErr = "A position named \"{$name}\" already exists.";
                    } else {
                        $ins = db()->prepare("INSERT INTO positions (position_name) VALUES (:n)");
                        $ins->execute([':n' => $name]);
                        $newId = (int)db()->lastInsertId();
                        log_position_audit('Create position', $newId, "Position: {$name}");
                        $flashOk = "Added position \"{$name}\".";
                    }
                }
            } elseif ($action === 'update') {
                $id   = (int)($_POST['id'] ?? 0);
                $name = trim((string)($_POST['position_name'] ?? ''));

                if ($id <= 0) {
                    $flashErr = 'Invalid position ID.';
                } elseif ($name === '' || mb_strlen($name) > 100) {
                    $flashErr = 'Position name is required and must be 100 characters or fewer.';
                } else {
                    $curStmt = db()->prepare("SELECT id, position_name FROM positions WHERE id = :id");
                    $curStmt->execute([':id' => $id]);
                    $cur = $curStmt->fetch();
                    if (!$cur) {
                        $flashErr = 'Position not found.';
                    } else {
                        $dup = db()->prepare(
                            "SELECT id FROM positions WHERE LOWER(position_name) = LOWER(:n) AND id <> :id LIMIT 1"
                        );
                        $dup->execute([':n' => $name, ':id' => $id]);
                        if ($dup->fetch()) {
                            $flashErr = "Another position named \"{$name}\" already exists.";
                        } else {
                            $upd = db()->prepare("UPDATE positions SET position_name = :n WHERE id = :id");
                            $upd->execute([':n' => $name, ':id' => $id]);
                            log_position_audit(
                                'Update position',
                                $id,
                                "From \"{$cur['position_name']}\" -> \"{$name}\""
                            );
                            $flashOk = "Updated position to \"{$name}\".";
                        }
                    }
                }
            } elseif ($action === 'delete') {
                $id = (int)($_POST['id'] ?? 0);
                if ($id <= 0) {
                    $flashErr = 'Invalid position ID.';
                } else {
                    $curStmt = db()->prepare("SELECT id, position_name FROM positions WHERE id = :id");
                    $curStmt->execute([':id' => $id]);
                    $cur = $curStmt->fetch();
                    if (!$cur) {
                        $flashErr = 'Position not found.';
                    } else {
                        // fk_workers_position has no ON DELETE CASCADE, so block deletion when workers use it
                        $inUseStmt = db()->prepare("SELECT COUNT(*) FROM workers WHERE position_id = :id");
                        $inUseStmt->execute([':id' => $id]);
                        $inUse = (int)$inUseStmt->fetchColumn();

                        if ($inUse > 0) {
                            $flashErr = "Cannot delete \"{$cur['position_name']}\" because {$inUse} worker "
                                . ($inUse === 1 ? 'record is' : 'records are') . ' assigned to it.';
                        } else {
                            $del = db()->prepare("DELETE FROM positions WHERE id = :id");
                            $del->execute([':id' => $id]);
                            log_position_audit('Delete position', $id, "Deleted \"{$cur['position_name']}\"");
                            $flashOk = "Deleted position \"{$cur['position_name']}\".";
                        }
                    }
                }
            }
        } catch (PDOException $e) {
            error_log('[CWIMS positions POST] ' . $e->getMessage());
            $flashErr = 'Database error while saving position changes.';
        }
    }
}

/* ---- filters & queries ---- */
$search = trim((string)($_GET['q'] ?? ''));
$editId = (int)($_GET['edit'] ?? 0);

$dbErr = '';
$summary = [
    'positions'      => 0,
    'in_use'         => 0,
    'workers_total'  => 0,
    'workers_active' => 0,
];
$positions = [];

try {
    $sumRow = db()->query(
        "SELECT
            (SELECT COUNT(*) FROM positions) AS positions_cnt,
            (SELECT COUNT(DISTINCT position_id) FROM workers) AS in_use_cnt,
            (SELECT COUNT(*) FROM workers) AS workers_total,
            (SELECT COUNT(*) FROM workers WHERE status = 'active') AS workers_active"
    )->fetch();

    if ($sumRow) {
        $summary['positions']      = (int)$sumRow['positions_cnt'];
        $summary['in_use']         = (int)$sumRow['in_use_cnt'];
        $summary['workers_total']  = (int)$sumRow['workers_total'];
        $summary['workers_active'] = (int)$sumRow['workers_active'];
    }

    $sql = "SELECT
                p.id,
                p.position_name,
                COALESCE(w.worker_cnt, 0) AS worker_cnt,
                COALESCE(w.active_cnt, 0) AS active_cnt,
                w.avg_rate
            FROM positions p
            LEFT JOIN (
                SELECT
                    position_id,
                    COUNT(*) AS worker_cnt,
                    SUM(status = 'active') AS active_cnt,
                    AVG(daily_rate) AS avg_rate
                FROM workers
                GROUP BY position_id
            ) w ON w.position_id = p.id
            WHERE 1 = 1";

    $params = [];
    if ($search !== '') {
        $sql .= " AND (p.position_name LIKE :q OR CAST(p.id AS CHAR) LIKE :q_id)";
        $params[':q']    = '%' . $search . '%';
        $params[':q_id'] = $search . '%';
    }
    $sql .= " ORDER BY p.position_name ASC, p.id ASC";

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $positions = $stmt->fetchAll();
} catch (Throwable $e) {
    error_log('[CWIMS positions load] ' . $e->getMessage());
    $dbErr = 'Unable to load positions from the database.';
}

$userName = $user['name'] ?? $user['full_name'] ?? 'Admin';
$year     = date('Y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>Positions | ARCHION</title>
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
button,input{font-family:inherit}
button{cursor:pointer}
svg{display:block}
:focus-visible{outline:3px solid var(--lime-d);outline-offset:2px}
h1,h2{letter-spacing:-.03em;line-height:1.12}

<?= admin_sidebar_css() ?>

.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .grow{flex:1;min-width:0;font-size:.86rem;font-weight:600;color:var(--muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.pillbtn{display:inline-flex;align-items:center;gap:8px;border:1px solid #dcdcd8;background:#fff;color:var(--ink);font-weight:700;font-size:.82rem;border-radius:8px;padding:9px 14px;transition:all .2s;box-shadow:var(--shadow-sm)}
.pillbtn:hover{background:var(--paper);box-shadow:var(--shadow-md)}

.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}
.hello h1{font-size:clamp(1.7rem,3vw,2.2rem);font-weight:800}
.hello p{color:var(--muted);font-size:.9rem;margin-top:4px}

.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:14px}
.kpi{background:#fff;border:1px solid var(--line);border-radius:14px;padding:18px;box-shadow:var(--shadow-sm)}
.kpi.forest{background:var(--forest);color:#fff;border-color:var(--forest)}
.kpi.lime{background:var(--lime);color:var(--forest);border-color:var(--lime-d)}
.kpi .lbl{font-size:.78rem;font-weight:700;opacity:.8}
.kpi .val{font-size:1.9rem;font-weight:800;letter-spacing:-.03em;line-height:1.15;margin-top:4px}

.layout{display:grid;grid-template-columns:minmax(290px,360px) minmax(0,1fr);gap:20px;align-items:start}
@media(max-width:1020px){.layout{grid-template-columns:minmax(0,1fr)}}

.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-sm)}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:16px}
.card-head h2{font-size:1.1rem;font-weight:800}
.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}

.msg{padding:13px 16px;border-radius:10px;font-size:.86rem;font-weight:600}
.msg.err{background:var(--err-bg);color:var(--err);border:1px solid var(--err-border);border-left:4px solid var(--err)}
.msg.ok{background:var(--ok-bg);color:var(--ok-ink);border:1px solid var(--lime-d);border-left:4px solid #4f8a1e}

.form-grid{display:grid;gap:14px}
.field label{display:block;font-size:.78rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);margin-bottom:6px}
.field input{width:100%;padding:10px 12px;border:1px solid #d6d6d2;border-radius:10px;background:var(--paper);color:var(--ink);font-size:.9rem;font-weight:600}
.field input:focus{outline:none;border-color:var(--forest);background:#fff}

.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;background:var(--lime);color:var(--forest);border:1px solid var(--lime-d);font-weight:800;font-size:.86rem;padding:10px 16px;border-radius:10px;transition:all .2s}
.btn:hover{background:var(--lime-d)}
.btn.dark{background:var(--forest);color:#fff;border-color:var(--forest)}
.btn.dark:hover{background:var(--forest-2)}
.btn.sm{padding:6px 11px;font-size:.78rem;border-radius:8px}
.btn.outline{background:#fff;color:var(--ink);border-color:#d6d6d2}
.btn.outline:hover{background:var(--paper)}
.btn.danger{background:var(--err-bg);color:var(--err);border-color:var(--err-border)}
.btn.danger:hover{background:#f9e2e0}
.btn[disabled]{opacity:.45;cursor:not-allowed}

.toolbar{display:flex;flex-wrap:wrap;gap:10px;justify-content:space-between;align-items:center;margin-bottom:16px}
.search-box{display:flex;gap:8px;min-width:220px;flex:1;max-width:380px}
.search-box input{flex:1;min-width:0;padding:8px 12px;border:1px solid #d6d6d2;border-radius:999px;background:var(--paper);font-size:.84rem;font-weight:600}

.tbl-wrap{overflow-x:auto}
table{width:100%;border-collapse:collapse;font-size:.88rem}
th,td{padding:11px 12px;text-align:left;border-bottom:1px solid var(--line);vertical-align:middle}
th{font-size:.74rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);background:var(--paper)}
tr:hover td{background:#fafaf8}

.chip{display:inline-block;padding:3px 10px;border-radius:999px;font-size:.72rem;font-weight:800;letter-spacing:.02em}
.chip.ok{background:var(--ok-bg);color:var(--ok-ink)}
.chip.muted{background:var(--grey);color:var(--muted)}

.acts{display:flex;flex-wrap:wrap;gap:6px;justify-content:flex-end}
.inline-edit{display:flex;flex-wrap:wrap;gap:6px;align-items:center}
.inline-edit input{padding:6px 9px;border:1px solid #c9c9c4;border-radius:8px;font-size:.82rem;font-weight:600}
.empty{color:var(--muted);font-size:.88rem;padding:24px;border:1px dashed #cfcfca;border-radius:12px;text-align:center;background:var(--paper)}
.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0 8px;font-weight:500}
</style>
</head>
<body>
<div class="app">

<?php admin_sidebar_render($user, 'positions.php', null, true, true); ?>

<div class="main">
    <header class="topbar">
        <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu" aria-expanded="false"><?= admin_sidebar_ico('menu') ?></button>
        <div class="grow">Records &rsaquo; Positions</div>
        <a class="pillbtn" href="workers.php">Workers</a>
        <a class="pillbtn" href="dashboard.php">Dashboard</a>
    </header>

    <main class="content">
        <section class="hello">
            <div>
                <h1>Positions</h1>
                <p>Manage worker trades and positions referenced by worker records.</p>
            </div>
        </section>

        <?php if ($flashErr !== ''): ?>
            <div class="msg err" role="alert"><?= h($flashErr) ?></div>
        <?php elseif ($flashOk !== ''): ?>
            <div class="msg ok" role="status"><?= h($flashOk) ?></div>
        <?php endif; ?>

        <?php if ($dbErr !== ''): ?>
            <div class="msg err" role="alert"><?= h($dbErr) ?></div>
        <?php endif; ?>

        <section class="kpis" aria-label="Position summary">
            <div class="kpi forest">
                <span class="lbl">Total positions</span>
                <div class="val"><?= (int)$summary['positions'] ?></div>
            </div>
            <div class="kpi lime">
                <span class="lbl">Positions in use</span>
                <div class="val"><?= (int)$summary['in_use'] ?></div>
            </div>
            <div class="kpi">
                <span class="lbl">Active workers</span>
                <div class="val"><?= (int)$summary['workers_active'] ?></div>
            </div>
            <div class="kpi">
                <span class="lbl">Total workers</span>
                <div class="val"><?= (int)$summary['workers_total'] ?></div>
            </div>
        </section>

        <div class="layout">
            <section class="card" aria-labelledby="addPosTitle">
                <div class="card-head">
                    <div>
                        <h2 id="addPosTitle">Add position</h2>
                        <p>Create a trade or job title for workers.</p>
                    </div>
                </div>
                <form method="post" class="form-grid">
                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="create">

                    <div class="field">
                        <label for="posName">Position name</label>
                        <input id="posName" name="position_name" type="text" maxlength="100" placeholder="e.g., Welder" required>
                    </div>

                    <button type="submit" class="btn dark">Save position</button>
                </form>
            </section>

            <section class="card" aria-labelledby="posListTitle">
                <div class="card-head">
                    <div>
                        <h2 id="posListTitle">Positions directory</h2>
                        <p>Showing <?= count($positions) ?> matching <?= count($positions) === 1 ? 'position' : 'positions' ?>.</p>
                    </div>
                </div>

                <div class="toolbar">
                    <form method="get" class="search-box">
                        <input type="search" name="q" value="<?= h($search) ?>" placeholder="Search position name or ID...">
                        <button type="submit" class="btn sm outline">Search</button>
                        <?php if ($search !== ''): ?>
                            <a class="btn sm outline" href="positions.php">Reset</a>
                        <?php endif; ?>
                    </form>
                </div>

                <?php if (!$positions): ?>
                    <div class="empty">No positions match your search.</div>
                <?php else: ?>
                    <div class="tbl-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Position</th>
                                    <th>Workers</th>
                                    <th>Avg. daily rate</th>
                                    <th style="text-align:right">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($positions as $row):
                                    $id      = (int)$row['id'];
                                    $name    = (string)$row['position_name'];
                                    $wCnt    = (int)$row['worker_cnt'];
                                    $actCnt  = (int)$row['active_cnt'];
                                    $avgRate = $row['avg_rate'] !== null ? peso($row['avg_rate']) : '—';
                                    $isEditing = ($editId === $id);
                                ?>
                                    <tr>
                                        <td>#<?= $id ?></td>
                                        <?php if ($isEditing): ?>
                                            <td colspan="4">
                                                <form method="post" class="inline-edit">
                                                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                                    <input type="hidden" name="action" value="update">
                                                    <input type="hidden" name="id" value="<?= $id ?>">
                                                    <input type="text" name="position_name" value="<?= h($name) ?>" maxlength="100" required aria-label="Position name">
                                                    <button type="submit" class="btn sm dark">Update</button>
                                                    <a class="btn sm outline" href="positions.php">Cancel</a>
                                                </form>
                                            </td>
                                        <?php else: ?>
                                            <td><strong><?= h($name) ?></strong></td>
                                            <td>
                                                <?php if ($wCnt > 0): ?>
                                                    <span class="chip ok"><?= $wCnt ?> total (<?= $actCnt ?> active)</span>
                                                <?php else: ?>
                                                    <span class="chip muted">0 workers</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= h($avgRate) ?></td>
                                            <td>
                                                <div class="acts">
                                                    <a class="btn sm outline" href="positions.php?edit=<?= $id ?><?= $search !== '' ? '&q=' . urlencode($search) : '' ?>">Edit</a>
                                                    <form method="post" style="display:inline" onsubmit="return confirm('Delete position &quot;<?= h(addslashes($name)) ?>&quot;?');">
                                                        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="id" value="<?= $id ?>">
                                                        <button type="submit" class="btn sm danger" <?= $wCnt > 0 ? 'disabled title="Assigned to workers"' : '' ?>>Delete</button>
                                                    </form>
                                                </div>
                                            </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        </div>

        <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
    </main>
</div>
</div>
</body>
</html>