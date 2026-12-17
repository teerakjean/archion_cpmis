<?php
/*
 * ARCHION Project Manager — Equipment Requests (equipment_requests.php)
 * Review pending allocation and additional-equipment requests submitted by
 * Staff on projects supervised by the signed-in Project Manager.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('project_manager');
$user['name'] = $user['name'] ?? $user['full_name'] ?? 'Project Manager';

if (function_exists('has_permission') && !has_permission('equipment.review')) {
    http_response_code(403);
    exit('Access denied: you do not have permission to review equipment requests.');
}

require_once __DIR__ . '/_sidebar.php';

$dbConfig = __DIR__ . '/../config/database.php';
if (!function_exists('db') && is_file($dbConfig)) require_once $dbConfig;

if (!function_exists('h'))    { function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('nice')) { function nice($s): string { return ucfirst(str_replace('_', ' ', (string)$s)); } }
if (!function_exists('dfmt')) { function dfmt($d): string { return $d ? date('M j, Y', strtotime((string)$d)) : '—'; } }

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$managerId = (int)($user['id'] ?? $user['user_id'] ?? 0);
$flash = null;
$errorMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');
    $reqId = (int)($_POST['request_id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');
    $remarks = trim((string)($_POST['remarks'] ?? ''));

    if (!hash_equals($_SESSION['csrf_token'], $token)) {
        $errorMsg = 'Invalid request token. Please refresh the page and try again.';
    } elseif ($reqId <= 0 || !in_array($action, ['approve', 'reject'], true)) {
        $errorMsg = 'Invalid review action selected.';
    } elseif ($action === 'reject' && $remarks === '') {
        $errorMsg = 'Please provide remarks when rejecting an equipment request.';
    } else {
        try {
            $pdo = db();
            $pdo->beginTransaction();

            $stCheck = $pdo->prepare("
                SELECT er.id, er.project_id, er.equipment_id, er.request_type,
                       er.quantity_requested, er.status,
                       e.available_quantity, e.equipment_name
                FROM equipment_requests er
                JOIN projects p ON p.id = er.project_id
                LEFT JOIN equipment e ON e.id = er.equipment_id
                WHERE er.id = ? AND p.manager_id = ?
                FOR UPDATE
            ");
            $stCheck->execute([$reqId, $managerId]);
            $reqRow = $stCheck->fetch(PDO::FETCH_ASSOC);

            if (!$reqRow) {
                $pdo->rollBack();
                $errorMsg = 'Equipment request not found or does not belong to your supervised projects.';
            } elseif ($reqRow['status'] !== 'pending') {
                $pdo->rollBack();
                $errorMsg = 'This request has already been reviewed (' . nice($reqRow['status']) . ').';
            } else {
                if ($action === 'approve' && $reqRow['request_type'] === 'allocation') {
                    if (empty($reqRow['equipment_id'])) {
                        $pdo->rollBack();
                        $errorMsg = 'Allocation request has no catalogue equipment selected.';
                    } elseif ((int)$reqRow['quantity_requested'] > (int)$reqRow['available_quantity']) {
                        $pdo->rollBack();
                        $errorMsg = 'Insufficient available stock for ' . ($reqRow['equipment_name'] ?: 'selected equipment')
                            . ' (requested: ' . (int)$reqRow['quantity_requested']
                            . ', available: ' . (int)$reqRow['available_quantity'] . ').';
                    }
                }

                if ($errorMsg === '') {
                    $newStatus = $action === 'approve' ? 'approved' : 'rejected';
                    $stUpd = $pdo->prepare("
                        UPDATE equipment_requests
                        SET status = ?, reviewed_by = ?, remarks = ?, reviewed_at = NOW()
                        WHERE id = ? AND status = 'pending'
                    ");
                    $stUpd->execute([
                        $newStatus,
                        $managerId,
                        $remarks !== '' ? $remarks : null,
                        $reqId,
                    ]);

                    if (function_exists('audit_log')) {
                        audit_log(
                            $managerId,
                            $action === 'approve' ? 'Approve equipment request' : 'Reject equipment request',
                            'equipment_requests',
                            $reqId,
                            $remarks !== '' ? $remarks : "Status set to {$newStatus}"
                        );
                    }

                    $pdo->commit();
                    $_SESSION['equipreq_flash'] = [
                        'type' => 'ok',
                        'text' => 'Equipment request #' . $reqId . ' has been ' . $newStatus . '.',
                    ];
                    header('Location: equipment_requests.php?status=' . urlencode($_GET['status'] ?? 'pending')
                        . (!empty($_GET['project_id']) ? '&project_id=' . (int)$_GET['project_id'] : ''));
                    exit;
                }
            }
        } catch (Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errorMsg = $e->getMessage();
            error_log('[ARCHION pm equipment_requests] ' . $e->getMessage());
        }
    }
}

if (!empty($_SESSION['equipreq_flash'])) {
    $flash = $_SESSION['equipreq_flash'];
    unset($_SESSION['equipreq_flash']);
}

$statusFilter = $_GET['status'] ?? 'pending';
if (!in_array($statusFilter, ['pending', 'approved', 'rejected', 'all'], true)) {
    $statusFilter = 'pending';
}
$projectFilter = isset($_GET['project_id']) && $_GET['project_id'] !== '' ? (int)$_GET['project_id'] : 0;
$q = trim((string)($_GET['q'] ?? ''));

$dbErrors = [];
$requests = [];
$pmProjects = [];
$cnt = ['progress' => 0, 'materials' => 0, 'equipment' => 0, 'expenses' => 0];
$statusCounts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];

try {
    $stProj = db()->prepare("SELECT id, project_code, project_name FROM projects WHERE manager_id = ? ORDER BY project_name ASC");
    $stProj->execute([$managerId]);
    $pmProjects = $stProj->fetchAll(PDO::FETCH_ASSOC);

    $stCnt = db()->prepare("
        SELECT 'progress' AS kind, COUNT(*) AS n FROM progress_reports x JOIN projects p ON p.id = x.project_id WHERE x.status = 'pending' AND p.manager_id = ?
        UNION ALL SELECT 'materials', COUNT(*) FROM material_requests x JOIN projects p ON p.id = x.project_id WHERE x.status = 'pending' AND p.manager_id = ?
        UNION ALL SELECT 'equipment', COUNT(*) FROM equipment_requests x JOIN projects p ON p.id = x.project_id WHERE x.status = 'pending' AND p.manager_id = ?
        UNION ALL SELECT 'expenses', COUNT(*) FROM expenses x JOIN projects p ON p.id = x.project_id WHERE x.status = 'pending' AND p.manager_id = ?
    ");
    $stCnt->execute([$managerId, $managerId, $managerId, $managerId]);
    foreach ($stCnt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cnt[$row['kind']] = (int)$row['n'];
    }

    $stSc = db()->prepare("
        SELECT er.status, COUNT(*) AS n
        FROM equipment_requests er
        JOIN projects p ON p.id = er.project_id
        WHERE p.manager_id = ?
        GROUP BY er.status
    ");
    $stSc->execute([$managerId]);
    foreach ($stSc->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (isset($statusCounts[$r['status']])) {
            $statusCounts[$r['status']] = (int)$r['n'];
        }
    }

    $sql = "
        SELECT er.id, er.project_id, er.equipment_id, er.request_type,
               er.equipment_description, er.quantity_requested, er.purpose,
               er.needed_date, er.status, er.remarks, er.reviewed_at, er.created_at,
               p.project_code, p.project_name,
               e.equipment_code, e.equipment_name, e.available_quantity, e.total_quantity,
               req_u.full_name AS requested_by_name,
               rev_u.full_name AS reviewed_by_name
        FROM equipment_requests er
        JOIN projects p ON p.id = er.project_id
        JOIN users req_u ON req_u.id = er.requested_by
        LEFT JOIN equipment e ON e.id = er.equipment_id
        LEFT JOIN users rev_u ON rev_u.id = er.reviewed_by
        WHERE p.manager_id = ?
    ";
    $params = [$managerId];

    if ($statusFilter !== 'all') {
        $sql .= " AND er.status = ?";
        $params[] = $statusFilter;
    }
    if ($projectFilter > 0) {
        $sql .= " AND er.project_id = ?";
        $params[] = $projectFilter;
    }
    if ($q !== '') {
        $sql .= " AND (
            COALESCE(e.equipment_name, er.equipment_description, '') LIKE ?
            OR COALESCE(e.equipment_code, '') LIKE ?
            OR p.project_name LIKE ?
            OR req_u.full_name LIKE ?
            OR COALESCE(er.purpose, '') LIKE ?
        )";
        $like = '%' . $q . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }

    $sql .= " ORDER BY (er.status = 'pending') DESC, er.created_at ASC, er.id ASC";
    $stReq = db()->prepare($sql);
    $stReq->execute($params);
    $requests = $stReq->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $dbErrors[] = $e->getMessage();
    error_log('[ARCHION pm equipment_requests list] ' . $e->getMessage());
}

$totalAll = array_sum($statusCounts);
$year = date('Y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>Equipment Requests | ARCHION</title>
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
.btn{display:inline-flex;align-items:center;gap:6px;background:var(--lime);color:var(--ink);font-weight:700;font-size:.82rem;padding:8px 14px;border-radius:8px;border:none;transition:background .2s}
.btn:hover{background:var(--lime-d)}
.btn.line{background:#fff;border:1px solid #dcdcd8}
.btn.line:hover{background:var(--paper)}
.btn.bad{background:var(--err-bg);color:var(--err);border:1px solid var(--err-border)}
.btn.bad:hover{background:#fae3e1}
.btn.sm{padding:6px 11px;font-size:.76rem}
.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}
.page-head{display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:16px}
.page-head h1{font-size:clamp(1.7rem,3.2vw,2.4rem);font-weight:800}
.page-head p{color:var(--muted);font-size:.92rem;margin-top:6px}
.head-actions{display:flex;gap:10px;flex-wrap:wrap}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:16px}
.kpi{background:#fff;border:1px solid var(--line);border-radius:16px;padding:20px;box-shadow:var(--shadow-sm)}
.kpi .lbl{font-size:.76rem;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.03em}
.kpi .val{font-size:clamp(1.8rem,3vw,2.4rem);font-weight:800;line-height:1.1;margin-top:4px}
.kpi .val.ok{color:var(--ok-ink)}.kpi .val.warn{color:var(--warn)}.kpi .val.bad{color:var(--err)}
.kpi .foot{font-size:.76rem;color:var(--muted);margin-top:4px}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-sm)}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:16px;flex-wrap:wrap}
.card-head h2{font-size:1.1rem;font-weight:800}.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}
.filters{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:16px}
.chip{padding:7px 14px;border-radius:999px;border:1px solid #dcdcd8;background:#fff;font-size:.8rem;font-weight:700}
.chip.on{background:var(--forest);color:#fff;border-color:var(--forest)}
select.sel,input.inp{padding:8px 12px;border-radius:8px;border:1px solid #dcdcd8;background:#fff;font:600 .82rem var(--font)}
.msg{padding:14px 18px;border-radius:8px;font-size:.86rem}
.msg.ok{background:var(--ok-bg);border:1px solid var(--lime-d);border-left:4px solid var(--ok-ink);color:var(--ok-ink)}
.msg.err{background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err);color:var(--err)}
.table-wrap{overflow-x:auto}
table{width:100%;border-collapse:collapse;font-size:.84rem;text-align:left}
th,td{padding:11px 10px;border-bottom:1px solid var(--line);vertical-align:top}
th{font-size:.74rem;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);font-weight:800}
.badge{display:inline-block;padding:2px 10px;border-radius:999px;font-size:.72rem;font-weight:800;background:var(--grey);color:var(--muted);white-space:nowrap}
.badge.ok{background:var(--ok-bg);color:var(--ok-ink)}.badge.warn{background:var(--warn-bg);color:var(--warn)}.badge.bad{background:var(--err-bg);color:var(--err)}
.review-form{display:grid;gap:6px;min-width:220px}
.review-form input.rem{width:100%;padding:6px 9px;border-radius:6px;border:1px solid #dcdcd8;font-size:.78rem}
.review-btns{display:flex;gap:6px;flex-wrap:wrap}
.empty{color:var(--muted);font-size:.86rem;padding:18px;border:1px dashed #cfcfca;border-radius:12px;text-align:center;background:var(--paper)}
.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0}
@media print{.side,.topbar,.scrim,.filters,.pillbtn,.head-actions,.review-form{display:none!important}.app{display:block}}
</style>
</head>
<body>
<div class="app">
<?php pm_sidebar_render($user, $cnt); ?>
<div class="main">
  <header class="topbar">
    <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu"><?= admin_sidebar_ico('menu') ?></button>
    <div class="grow"><?= h(date('l, F j, Y')) ?></div>
    <button class="pillbtn" type="button" onclick="window.print()">Print</button>
  </header>

  <main class="content">
    <section class="page-head">
      <div>
        <h1>Equipment Requests</h1>
        <p>Review allocation and additional-equipment requests on your supervised projects.</p>
      </div>
      <div class="head-actions">
        <a class="btn line" href="equipment.php">Equipment Status</a>
        <a class="btn line" href="dashboard.php">Dashboard</a>
      </div>
    </section>

    <section class="kpis">
      <div class="kpi"><span class="lbl">Pending Review</span><div class="val warn"><?= (int)$statusCounts['pending'] ?></div><div class="foot">Awaiting your decision</div></div>
      <div class="kpi"><span class="lbl">Approved</span><div class="val ok"><?= (int)$statusCounts['approved'] ?></div><div class="foot">Allocations trigger stock update</div></div>
      <div class="kpi"><span class="lbl">Rejected</span><div class="val bad"><?= (int)$statusCounts['rejected'] ?></div><div class="foot">Declined requests</div></div>
      <div class="kpi"><span class="lbl">Total Requests</span><div class="val"><?= (int)$totalAll ?></div><div class="foot">Across your supervised projects</div></div>
    </section>

    <?php if ($flash): ?>
      <div class="msg <?= h($flash['type']) ?>"><?= h($flash['text']) ?></div>
    <?php endif; ?>
    <?php if ($errorMsg !== ''): ?>
      <div class="msg err"><strong>Action failed:</strong> <?= h($errorMsg) ?></div>
    <?php endif; ?>
    <?php if ($dbErrors): ?>
      <div class="msg err"><strong>Could not load equipment requests:</strong> <?= h($dbErrors[0]) ?></div>
    <?php endif; ?>

    <section class="card">
      <div class="card-head">
        <div>
          <h2>Requests Queue</h2>
          <p>Approving an <strong>Allocation</strong> request automatically records an allocation via database trigger when stock is available.</p>
        </div>
      </div>

      <form class="filters" method="get" action="equipment_requests.php">
        <?php foreach ([
            'pending'  => 'Pending',
            'approved' => 'Approved',
            'rejected' => 'Rejected',
            'all'      => 'All',
        ] as $k => $lbl): ?>
          <a class="chip <?= $statusFilter === $k ? 'on' : '' ?>"
             href="equipment_requests.php?status=<?= h($k) ?><?= $projectFilter ? '&project_id=' . $projectFilter : '' ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>">
            <?= h($lbl) ?>
          </a>
        <?php endforeach; ?>

        <input type="hidden" name="status" value="<?= h($statusFilter) ?>">
        <select class="sel" name="project_id" onchange="this.form.submit()" aria-label="Filter by project">
          <option value="">All my projects</option>
          <?php foreach ($pmProjects as $pr): ?>
            <option value="<?= (int)$pr['id'] ?>" <?= $projectFilter === (int)$pr['id'] ? 'selected' : '' ?>>
              <?= h(($pr['project_code'] ? $pr['project_code'] . ' · ' : '') . $pr['project_name']) ?>
            </option>
          <?php endforeach; ?>
        </select>

        <input class="inp" type="text" name="q" value="<?= h($q) ?>" placeholder="Search equipment, project, staff, purpose...">
        <button class="pillbtn" type="submit">Filter</button>
        <?php if ($statusFilter !== 'pending' || $projectFilter || $q !== ''): ?>
          <a class="chip" href="equipment_requests.php">Reset</a>
        <?php endif; ?>
      </form>

      <?php if (!$requests): ?>
        <div class="empty">No equipment requests found for this filter.</div>
      <?php else: ?>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>#</th>
                <th>Project &amp; Requester</th>
                <th>Equipment &amp; Type</th>
                <th>Qty / Stock</th>
                <th>Purpose &amp; Needed</th>
                <th>Status &amp; Remarks</th>
                <th>Review Action</th>
              </tr>
            </thead>
            <tbody>
            <?php foreach ($requests as $r):
              $isAlloc = ($r['request_type'] === 'allocation');
              $eqTitle = $r['equipment_name'] ?: ($r['equipment_description'] ?: 'Unspecified equipment');
              $qtyReq = (int)$r['quantity_requested'];
              $avail = $r['equipment_id'] !== null ? (int)$r['available_quantity'] : null;
              $st = (string)$r['status'];
              $stCls = match ($st) {
                  'approved' => 'ok',
                  'rejected' => 'bad',
                  default    => 'warn',
              };
            ?>
              <tr>
                <td><strong>#<?= (int)$r['id'] ?></strong></td>
                <td>
                  <strong><?= h($r['project_name']) ?></strong><br>
                  <small style="color:var(--muted)"><?= h($r['project_code'] ?: '') ?> · By <?= h($r['requested_by_name']) ?></small>
                </td>
                <td>
                  <strong><?= h($eqTitle) ?></strong><br>
                  <span class="badge"><?= h(nice($r['request_type'])) ?></span>
                  <?php if (!empty($r['equipment_code'])): ?>
                    <small style="color:var(--muted)"> <?= h($r['equipment_code']) ?></small>
                  <?php endif; ?>
                </td>
                <td>
                  <strong><?= $qtyReq ?></strong> requested<br>
                  <?php if ($isAlloc && $avail !== null): ?>
                    <small style="color:<?= $avail >= $qtyReq ? 'var(--ok-ink)' : 'var(--err)' ?>;font-weight:700">
                      <?= $avail ?> / <?= (int)$r['total_quantity'] ?> free
                    </small>
                  <?php else: ?>
                    <small style="color:var(--muted)">Non-catalogue / additional</small>
                  <?php endif; ?>
                </td>
                <td>
                  <div><?= h($r['purpose'] ?: '—') ?></div>
                  <small style="color:var(--muted)">Needed: <?= h(dfmt($r['needed_date'])) ?></small>
                </td>
                <td>
                  <span class="badge <?= $stCls ?>"><?= h(nice($st)) ?></span>
                  <?php if (!empty($r['remarks'])): ?>
                    <div style="font-size:.78rem;margin-top:4px"><?= h($r['remarks']) ?></div>
                  <?php endif; ?>
                  <?php if (!empty($r['reviewed_by_name'])): ?>
                    <small style="color:var(--muted)">By <?= h($r['reviewed_by_name']) ?> (<?= h(dfmt($r['reviewed_at'])) ?>)</small>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($st === 'pending'): ?>
                    <form class="review-form" method="post" action="equipment_requests.php?status=<?= h($statusFilter) ?><?= $projectFilter ? '&project_id=' . $projectFilter : '' ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>">
                      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
                      <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
                      <input class="rem" type="text" name="remarks" placeholder="Remarks (required to reject)">
                      <div class="review-btns">
                        <button class="btn sm" type="submit" name="action" value="approve">Approve</button>
                        <button class="btn sm bad" type="submit" name="action" value="reject">Reject</button>
                      </div>
                    </form>
                  <?php else: ?>
                    <span style="color:var(--muted);font-size:.78rem">Reviewed</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>

    <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
  </main>
</div>
</div>
</body>
</html>