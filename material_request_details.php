<?php
/*
 * ARCHION Project Manager — Material Request Details (material_request_details.php)
 * Review a single material request on a project where projects.manager_id = signed-in PM.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('project_manager');
$user['name'] = $user['name'] ?? $user['full_name'] ?? 'Project Manager';

if (function_exists('has_permission') && !has_permission('materials.review')) {
    http_response_code(403);
    exit('Access denied: you do not have permission to review material requests.');
}

require_once __DIR__ . '/_sidebar.php';

$dbConfig = __DIR__ . '/../config/database.php';
if (!function_exists('db') && is_file($dbConfig)) require_once $dbConfig;

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
if (empty($_SESSION['csrf_mr'])) {
    $_SESSION['csrf_mr'] = bin2hex(random_bytes(16));
}
$csrfToken = $_SESSION['csrf_mr'];

function verify_csrf(): bool {
    $t = $_POST['csrf_token'] ?? '';
    return is_string($t) && hash_equals($_SESSION['csrf_mr'] ?? '', $t);
}

if (!function_exists('h'))    { function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('qty'))  { function qty($v): string { return rtrim(rtrim(number_format((float)$v, 2, '.', ','), '0'), '.'); } }
if (!function_exists('nice')) { function nice($s): string { return ucfirst(str_replace('_', ' ', (string)$s)); } }
if (!function_exists('dfmt')) { function dfmt($d): string { return $d ? date('M j, Y', strtotime((string)$d)) : '—'; } }
if (!function_exists('ago')) {
    function ago($ts): string {
        if (!$ts) return '—';
        $d = time() - strtotime((string)$ts);
        if ($d < 60) return 'just now';
        if ($d < 3600) return floor($d / 60) . ' min ago';
        if ($d < 86400) return floor($d / 3600) . ' h ago';
        return floor($d / 86400) . ' d ago';
    }
}
function mr_badge(?string $status): array {
    return match ($status) {
        'approved' => ['ok',   'Approved'],
        'pending'  => ['warn', 'Pending'],
        'rejected' => ['bad',  'Rejected'],
        'returned' => ['bad',  'Returned'],
        default    => ['',     $status ? nice($status) : '—'],
    };
}

$managerId = (int)($user['id'] ?? $user['user_id'] ?? 0);
$rid = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$rid || $rid <= 0) {
    header('Location: material_requests.php');
    exit;
}

/* Verify request belongs to a project supervised by this PM */
try {
    $chk = db()->prepare("
        SELECT mr.id
        FROM material_requests mr
        JOIN projects p ON p.id = mr.project_id
        WHERE mr.id = ? AND p.manager_id = ?
    ");
    $chk->execute([$rid, $managerId]);
    if (!$chk->fetchColumn()) {
        header('Location: material_requests.php');
        exit;
    }
} catch (Throwable $e) {
    error_log('[ARCHION pm mr_details verify] ' . $e->getMessage());
    http_response_code(500);
    exit('Database error.');
}

$dbErrors  = [];
$flash     = null;
$flashType = 'ok';
$prefillReturn = (($_GET['action'] ?? '') === 'return');

if (isset($_GET['msg']) && $_GET['msg'] === 'saved') {
    $flash = 'Material request review saved.';
    $flashType = 'ok';
}

/* Handle POST review / delete */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $dbErrors[] = 'Invalid form token. Please refresh and try again.';
        $flashType = 'err';
    } else {
        $postedAction = $_POST['action'] ?? 'review';

        if ($postedAction === 'delete') {
            try {
                $txChk = db()->prepare("SELECT 1 FROM material_transactions WHERE request_id = ? LIMIT 1");
                $txChk->execute([$rid]);
                if ($txChk->fetchColumn()) {
                    $dbErrors[] = 'Cannot delete a request that already has linked material transactions.';
                    $flashType = 'err';
                } else {
                    db()->prepare("DELETE FROM material_requests WHERE id = ?")->execute([$rid]);
                    if (function_exists('audit_log')) {
                        @audit_log('Delete Material Request', 'material_requests', $rid, "Deleted material request #$rid");
                    } else {
                        @db()->prepare("INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks) VALUES (?, 'Delete Material Request', 'material_requests', ?, ?)")
                            ->execute([$managerId, $rid, "Deleted material request #$rid"]);
                    }
                    header('Location: material_requests.php');
                    exit;
                }
            } catch (Throwable $e) {
                $dbErrors[] = 'Could not delete request: ' . $e->getMessage();
                $flashType = 'err';
            }
        } elseif ($postedAction === 'review') {
            $newStatus = $_POST['status'] ?? 'pending';
            $remarks   = trim((string)($_POST['remarks'] ?? ''));
            $qtyRaw    = $_POST['quantity_requested'] ?? '';

            $validStatuses = ['pending', 'approved', 'returned', 'rejected'];
            $qtyVal = is_numeric($qtyRaw) ? (float)$qtyRaw : null;

            if (!in_array($newStatus, $validStatuses, true)) {
                $dbErrors[] = 'Invalid status selected.';
            }
            if ($qtyVal === null || $qtyVal <= 0) {
                $dbErrors[] = 'Requested quantity must be greater than zero.';
            }
            if (in_array($newStatus, ['returned', 'rejected'], true) && $remarks === '') {
                $dbErrors[] = 'Remarks are required when returning or rejecting a request.';
            }

            $prevRow = null;
            if (!$dbErrors) {
                try {
                    $stPrev = db()->prepare("SELECT status, remarks, quantity_requested FROM material_requests WHERE id = ?");
                    $stPrev->execute([$rid]);
                    $prevRow = $stPrev->fetch(PDO::FETCH_ASSOC);

                    if ($prevRow && $prevRow['status'] === 'approved' && (float)$prevRow['quantity_requested'] !== $qtyVal) {
                        $dbErrors[] = 'Quantity is locked once approved. Return the request first if quantity changes are needed.';
                    }
                } catch (Throwable $e) {
                    $dbErrors[] = $e->getMessage();
                }
            }

            if (!$dbErrors && $prevRow) {
                try {
                    $isFinalDecision = in_array($newStatus, ['approved', 'returned', 'rejected'], true);
                    $sql = "UPDATE material_requests
                            SET status = ?, quantity_requested = ?, remarks = ?,
                                reviewed_by = ?, reviewed_at = " . ($isFinalDecision ? 'NOW()' : 'reviewed_at') . "
                            WHERE id = ?";
                    db()->prepare($sql)->execute([
                        $newStatus,
                        $qtyVal,
                        $remarks !== '' ? $remarks : null,
                        $isFinalDecision ? $managerId : null,
                        $rid,
                    ]);

                    $actionLabel = match ($newStatus) {
                        'approved' => 'Approve Material Request',
                        'returned' => 'Return Material Request',
                        'rejected' => 'Reject Material Request',
                        default    => 'Update Material Request',
                    };
                    $auditRemark = "$actionLabel #$rid (qty: " . qty($qtyVal) . ")" . ($remarks !== '' ? " — $remarks" : '');
                    @db()->prepare("INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks) VALUES (?, ?, 'material_requests', ?, ?)")
                        ->execute([$managerId, $actionLabel, $rid, $auditRemark]);

                    header("Location: material_request_details.php?id=$rid&msg=saved");
                    exit;
                } catch (Throwable $e) {
                    $dbErrors[] = 'Could not save review: ' . $e->getMessage();
                    $flashType = 'err';
                }
            } else {
                $flashType = 'err';
            }
        }
    }
}

/* Load request & related context */
$request = null;
$otherRequests = [];
$recentTx = [];
$audit = [];
$cnt = ['progress' => 0, 'materials' => 0, 'equipment' => 0, 'expenses' => 0];

try {
    $stmt = db()->prepare("
        SELECT mr.*,
               m.material_name, m.material_code, m.unit, m.stock_quantity AS stock, m.reorder_level, m.unit_cost,
               c.name AS category_name,
               p.project_name, p.project_code, p.status AS project_status, p.location,
               su.full_name AS submitter_name,
               ru.full_name AS reviewer_name
        FROM material_requests mr
        JOIN materials m ON m.id = mr.material_id
        LEFT JOIN categories c ON c.id = m.category_id
        JOIN projects p ON p.id = mr.project_id
        LEFT JOIN users su ON su.id = mr.requested_by
        LEFT JOIN users ru ON ru.id = mr.reviewed_by
        WHERE mr.id = ? AND p.manager_id = ?
    ");
    $stmt->execute([$rid, $managerId]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$request) {
        header('Location: material_requests.php');
        exit;
    }

    $stSib = db()->prepare("
        SELECT mr.id, mr.quantity_requested, mr.status, mr.created_at, p.project_name
        FROM material_requests mr
        JOIN projects p ON p.id = mr.project_id
        WHERE mr.material_id = ? AND mr.id <> ? AND p.manager_id = ?
        ORDER BY (mr.status = 'pending') DESC, mr.created_at DESC
        LIMIT 6
    ");
    $stSib->execute([$request['material_id'], $rid, $managerId]);
    $otherRequests = $stSib->fetchAll(PDO::FETCH_ASSOC);

    $stTx = db()->prepare("
        SELECT mt.id, mt.transaction_type, mt.quantity, mt.remarks, mt.created_at, mt.request_id, mt.consumption_id,
               p.project_name
        FROM material_transactions mt
        LEFT JOIN projects p ON p.id = mt.project_id
        WHERE mt.material_id = ?
        ORDER BY mt.id DESC
        LIMIT 8
    ");
    $stTx->execute([$request['material_id']]);
    $recentTx = $stTx->fetchAll(PDO::FETCH_ASSOC);

    $stAud = db()->prepare("
        SELECT a.action, a.remarks, a.created_at, u.full_name
        FROM audit_log a
        LEFT JOIN users u ON u.id = a.user_id
        WHERE a.entity_name = 'material_requests' AND a.record_id = ?
        ORDER BY a.id DESC
        LIMIT 12
    ");
    $stAud->execute([$rid]);
    $audit = $stAud->fetchAll(PDO::FETCH_ASSOC);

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
} catch (Throwable $e) {
    $dbErrors[] = $e->getMessage();
    error_log('[ARCHION pm mr_details load] ' . $e->getMessage());
}

$need       = (float)($request['quantity_requested'] ?? 0);
$stock      = (float)($request['stock'] ?? 0);
$unit       = $request['unit'] ?: 'pcs';
$covered    = $stock >= $need;
$shortfall  = max(0, $need - $stock);
$afterStock = $stock - $need;
$coverPct   = $need > 0 ? min(100, round($stock / $need * 100)) : 0;
[$badgeCls, $statusLabel] = mr_badge((string)($request['status'] ?? 'pending'));
$qtyLocked = (($request['status'] ?? '') === 'approved');
$prefillStatus = $prefillReturn ? 'returned' : (string)($request['status'] ?? 'pending');
$year = date('Y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>Request #<?= (int)$rid ?> — <?= h($request['material_name'] ?? 'Material') ?> | ARCHION</title>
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
:focus-visible{outline:3px solid var(--lime-d);outline-offset:2px}
h1,h2,h3{letter-spacing:-.03em;line-height:1.15}
<?= admin_sidebar_css() ?>
.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .crumb{flex:1;min-width:0;display:flex;align-items:center;gap:8px;font-size:.85rem;font-weight:600;color:var(--muted);overflow:hidden}
.topbar .crumb a:hover{color:var(--ink)}
.topbar .crumb strong{color:var(--ink);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.pillbtn{border:1px solid #dcdcd8;background:#fff;border-radius:999px;padding:7px 14px;font:700 .8rem var(--font);color:var(--ink);cursor:pointer}
.btn{display:inline-flex;align-items:center;gap:8px;background:var(--lime);color:var(--ink);font-weight:700;font-size:.84rem;padding:9px 15px;border-radius:8px;border:none;transition:background .2s}
.btn:hover{background:var(--lime-d)}
.btn.outline{background:#fff;color:var(--ink);border:1px solid #dcdcd8}
.btn.outline:hover{background:var(--paper)}
.btn.danger{background:transparent;color:var(--err);border:1px solid var(--err-border)}
.btn.danger:hover{background:var(--err-bg)}
.btn.small{padding:7px 12px;font-size:.78rem}
.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}
.flash{padding:14px 18px;border-radius:10px;font-size:.88rem;border:1px solid}
.flash.ok{background:var(--ok-bg);border-color:var(--lime-d);color:var(--ok-ink)}
.flash.err{background:var(--err-bg);border-color:var(--err-border);color:var(--err)}
.msg.err{padding:14px 18px;border-radius:8px;background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err);color:var(--err);font-size:.86rem}
.hero{background:#fff;border:1px solid var(--line);border-radius:20px;overflow:hidden;box-shadow:var(--shadow-sm)}
.hero-stripe{height:6px;background:var(--lime-d)}.hero-stripe.pending{background:var(--warn)}.hero-stripe.rejected,.hero-stripe.returned{background:var(--err)}
.hero-body{padding:clamp(20px,3vw,28px);display:flex;flex-direction:column;gap:14px}
.hero-head{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap}
.hero-head h1{font-size:clamp(1.6rem,3vw,2.2rem);font-weight:800}
.hero-meta{display:flex;flex-wrap:wrap;gap:8px 20px;font-size:.86rem;color:var(--muted);align-items:center;margin-top:8px}
.hero-actions{display:flex;gap:8px;flex-wrap:wrap}
.badge{display:inline-flex;align-items:center;padding:3px 11px;border-radius:999px;font-size:.72rem;font-weight:800;background:var(--grey);color:var(--muted)}
.badge.ok{background:var(--ok-bg);color:var(--ok-ink)}.badge.warn{background:var(--warn-bg);color:var(--warn)}.badge.bad{background:var(--err-bg);color:var(--err)}
.bar{height:8px;border-radius:999px;background:var(--grey);overflow:hidden;margin-top:6px}
.bar i{display:block;height:100%;background:var(--lime-d)}.bar i.empty{background:var(--err)}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:16px}
.kpi{background:#fff;border:1px solid var(--line);border-radius:16px;padding:18px;box-shadow:var(--shadow-sm)}
.kpi .lbl{font-size:.74rem;font-weight:700;color:var(--muted);text-transform:uppercase}
.kpi .val{font-size:clamp(1.6rem,2.6vw,2.1rem);font-weight:800;margin-top:4px}
.kpi .val.ok{color:var(--ok-ink)}.kpi .val.bad{color:var(--err)}
.kpi .foot{font-size:.76rem;color:var(--muted);margin-top:4px}
.split{display:grid;grid-template-columns:minmax(0,1.35fr) minmax(0,1fr);gap:20px}
@media(max-width:1050px){.split{grid-template-columns:minmax(0,1fr)}}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-sm)}
.card-head{margin-bottom:16px}
.card-head h2{font-size:1.1rem;font-weight:800}.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}
.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:16px 20px}
@media(max-width:640px){.form-grid{grid-template-columns:1fr}}
.form-group{display:flex;flex-direction:column;gap:6px}.form-group.full{grid-column:1/-1}
.form-group label{font-size:.82rem;font-weight:700}
.form-control{width:100%;font-family:inherit;font-size:.9rem;color:var(--ink);background:var(--paper);border:1px solid var(--line);border-radius:8px;padding:10px 12px}
textarea.form-control{min-height:96px;resize:vertical}
.review-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:16px;padding-top:16px;border-top:1px solid var(--line)}
.note{padding:12px 14px;border-radius:10px;font-size:.84rem;margin-bottom:14px}
.note.warn{background:var(--warn-bg);border:1px solid #f4dfa7;color:var(--warn)}
.box{margin-top:14px;padding:12px 14px;background:var(--paper);border:1px solid var(--line);border-radius:10px;font-size:.86rem}
.box .lbl{font-size:.7rem;font-weight:800;color:var(--muted);text-transform:uppercase;margin-bottom:4px}
.kv{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px}
.kv .item span{display:block;font-size:.7rem;font-weight:700;color:var(--muted);text-transform:uppercase}
.kv .item b{font-size:.9rem}
.rows{display:grid;gap:10px}
.row{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;padding:10px 0;border-bottom:1px dashed var(--line);font-size:.86rem}
.row:last-child{border-bottom:none}
.row small{display:block;color:var(--muted);font-size:.76rem}
.danger-zone{margin-top:16px;padding:16px;border:1px solid var(--err-border);border-radius:12px;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
.danger-zone h3{color:var(--err);font-size:.9rem;font-weight:800}.danger-zone p{color:var(--muted);font-size:.8rem}
.empty{color:var(--muted);font-size:.84rem;padding:16px;border:1px dashed #cfcfca;border-radius:10px;text-align:center;background:var(--paper)}
.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0}
@media print{.side,.topbar,.scrim,.hero-actions,.review-actions,.danger-zone,.pillbtn{display:none!important}.app{display:block}}
</style>
</head>
<body>
<div class="app">
<?php pm_sidebar_render($user, $cnt); ?>
<div class="main">
  <header class="topbar">
    <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu"><?= admin_sidebar_ico('menu') ?></button>
    <div class="crumb">
      <a href="material_requests.php">Material requests</a>
      <span>/</span>
      <strong>Request #<?= (int)$rid ?></strong>
    </div>
    <button class="pillbtn" type="button" onclick="window.print()">Print</button>
  </header>

  <main class="content">
    <?php if ($flash): ?>
      <div class="flash <?= h($flashType) ?>" role="status"><strong>Done:</strong> <?= h($flash) ?></div>
    <?php endif; ?>
    <?php if ($dbErrors): ?>
      <div class="msg err" role="alert"><strong>Error:</strong> <?= h(implode(' ', $dbErrors)) ?></div>
    <?php endif; ?>

    <section class="hero">
      <div class="hero-stripe <?= h($request['status']) ?>"></div>
      <div class="hero-body">
        <div class="hero-head">
          <div>
            <h1><?= h($request['material_name']) ?></h1>
            <div class="hero-meta">
              <span><strong><?= h(qty($need)) ?> <?= h($unit) ?></strong> requested</span>
              <span>Project: <strong><?= h($request['project_name']) ?></strong></span>
              <span>By: <?= h($request['submitter_name'] ?: 'Unknown') ?></span>
              <span class="badge <?= $badgeCls ?>"><?= h($statusLabel) ?></span>
            </div>
          </div>
          <div class="hero-actions">
            <a class="btn outline small" href="material_requests.php">Back to list</a>
            <?php if (is_file(__DIR__ . '/inventory.php')): ?>
              <a class="btn outline small" href="inventory.php">Inventory</a>
            <?php endif; ?>
          </div>
        </div>
        <div>
          <div style="display:flex;justify-content:space-between;font-size:.8rem;font-weight:700;color:var(--muted)">
            <span>Stock availability relative to request</span>
            <span><?= (int)$coverPct ?>%</span>
          </div>
          <div class="bar"><i class="<?= $covered ? '' : 'empty' ?>" style="width:<?= $coverPct ?>%"></i></div>
        </div>
      </div>
    </section>

    <section class="kpis">
      <div class="kpi"><span class="lbl">Requested</span><div class="val"><?= h(qty($need)) ?></div><div class="foot"><?= h($unit) ?></div></div>
      <div class="kpi"><span class="lbl">Stock on hand</span><div class="val <?= $covered ? 'ok' : 'bad' ?>"><?= h(qty($stock)) ?></div><div class="foot"><?= $covered ? 'Covers request' : 'Short by ' . h(qty($shortfall)) . ' ' . h($unit) ?></div></div>
      <div class="kpi"><span class="lbl">Projected balance</span><div class="val"><?= h(qty($afterStock)) ?></div><div class="foot">If <?= h(qty($need)) ?> <?= h($unit) ?> issued</div></div>
      <div class="kpi"><span class="lbl">Submitted</span><div class="val" style="font-size:1.25rem"><?= h(ago($request['created_at'])) ?></div><div class="foot"><?= h(dfmt($request['created_at'])) ?></div></div>
    </section>

    <div class="split">
      <section class="card" id="review">
        <div class="card-head">
          <h2>Review &amp; Decision</h2>
          <p>Approve, return, or reject this request and record review remarks.</p>
        </div>

        <?php if (!$covered && $request['status'] === 'pending'): ?>
          <div class="note warn">
            <strong>Low / insufficient stock:</strong> <?= h(qty($need)) ?> <?= h($unit) ?> requested, <?= h(qty($stock)) ?> <?= h($unit) ?> currently on hand.
          </div>
        <?php endif; ?>

        <form method="POST" action="material_request_details.php?id=<?= (int)$rid ?>" id="reviewForm">
          <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
          <input type="hidden" name="action" value="review">
          <div class="form-grid">
            <div class="form-group">
              <label for="quantity_requested">Quantity requested (<?= h($unit) ?>)</label>
              <input type="number" step="0.01" min="0.01" class="form-control" id="quantity_requested" name="quantity_requested"
                     value="<?= h($_POST['quantity_requested'] ?? $need) ?>" <?= $qtyLocked ? 'readonly' : '' ?> required>
            </div>
            <div class="form-group">
              <label for="status">Status</label>
              <?php $curSt = $_POST['status'] ?? $prefillStatus; ?>
              <select class="form-control" id="status" name="status" required>
                <option value="pending"  <?= $curSt === 'pending'  ? 'selected' : '' ?>>Pending</option>
                <option value="approved" <?= $curSt === 'approved' ? 'selected' : '' ?>>Approved</option>
                <option value="returned" <?= $curSt === 'returned' ? 'selected' : '' ?>>Returned</option>
                <option value="rejected" <?= $curSt === 'rejected' ? 'selected' : '' ?>>Rejected</option>
              </select>
            </div>
            <div class="form-group full">
              <label for="remarks">Review remarks</label>
              <textarea class="form-control" id="remarks" name="remarks" placeholder="Add approval notes or required reason when returning/rejecting..."><?= h($_POST['remarks'] ?? ($request['remarks'] ?? '')) ?></textarea>
            </div>
          </div>
          <div class="review-actions">
            <button type="submit" class="btn small">Save Review</button>
            <button type="button" class="btn outline small" onclick="setQuickStatus('approved')">Approve</button>
            <button type="button" class="btn outline small" onclick="setQuickStatus('returned')">Return</button>
            <button type="button" class="btn danger small" onclick="setQuickStatus('rejected')">Reject</button>
          </div>
        </form>

        <div class="box">
          <div class="lbl">Purpose / Notes from Staff</div>
          <div><?= !empty(trim((string)($request['purpose'] ?? ''))) ? h($request['purpose']) : '<span style="color:var(--muted)">No purpose specified.</span>' ?></div>
        </div>

        <?php if ($request['status'] === 'pending'): ?>
          <div class="danger-zone">
            <div>
              <h3>Delete pending request</h3>
              <p>Removes this pending request if submitted in error.</p>
            </div>
            <form method="POST" action="material_request_details.php?id=<?= (int)$rid ?>" onsubmit="return confirm('Delete this pending material request?');">
              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
              <input type="hidden" name="action" value="delete">
              <button type="submit" class="btn danger small">Delete</button>
            </form>
          </div>
        <?php endif; ?>
      </section>

      <section class="card">
        <div class="card-head">
          <h2>Request Context</h2>
          <p>Project, material specifications, and review trail.</p>
        </div>
        <div class="kv">
          <div class="item"><span>Material Code</span><b><?= h($request['material_code'] ?: '—') ?></b></div>
          <div class="item"><span>Category</span><b><?= h($request['category_name'] ?: 'Uncategorized') ?></b></div>
          <div class="item"><span>Reorder Level</span><b><?= h(qty($request['reorder_level'])) ?> <?= h($unit) ?></b></div>
          <div class="item"><span>Needed Date</span><b><?= h(dfmt($request['needed_date'])) ?></b></div>
          <div class="item"><span>Project Code</span><b><?= h($request['project_code'] ?: '—') ?></b></div>
          <div class="item"><span>Location</span><b><?= h($request['location'] ?: '—') ?></b></div>
          <?php if (!empty($request['reviewer_name'])): ?>
            <div class="item"><span>Reviewed By</span><b><?= h($request['reviewer_name']) ?></b></div>
            <div class="item"><span>Reviewed At</span><b><?= h(dfmt($request['reviewed_at'])) ?></b></div>
          <?php endif; ?>
        </div>

        <h3 style="font-size:.8rem;font-weight:800;color:var(--muted);text-transform:uppercase;margin:18px 0 8px">Other requests on your projects</h3>
        <?php if (!$otherRequests): ?>
          <div class="empty">No other requests for this material on your projects.</div>
        <?php else: ?>
          <div class="rows">
            <?php foreach ($otherRequests as $o): [$ob, $ol] = mr_badge((string)$o['status']); ?>
              <div class="row">
                <div>
                  <strong><a href="material_request_details.php?id=<?= (int)$o['id'] ?>" style="text-decoration:underline"><?= h($o['project_name']) ?></a></strong>
                  <small><?= h(ago($o['created_at'])) ?></small>
                </div>
                <div style="text-align:right">
                  <strong><?= h(qty($o['quantity_requested'])) ?> <?= h($unit) ?></strong><br>
                  <span class="badge <?= $ob ?>"><?= h($ol) ?></span>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>
    </div>

    <section class="card">
      <div class="card-head">
        <h2>Recent Material Transactions</h2>
        <p>Latest ledger entries for <?= h($request['material_name']) ?>.</p>
      </div>
      <?php if (!$recentTx): ?>
        <div class="empty">No material transactions recorded yet.</div>
      <?php else: ?>
        <div class="rows">
          <?php foreach ($recentTx as $t): $isIn = (($t['transaction_type'] ?? '') === 'in'); ?>
            <div class="row">
              <div>
                <strong><?= $isIn ? 'Stock In' : 'Stock Out' ?> · <?= ($isIn ? '+' : '-') . h(qty($t['quantity'])) ?> <?= h($unit) ?></strong>
                <small><?= h($t['project_name'] ?: 'General') ?><?= !empty($t['remarks']) ? ' · ' . h($t['remarks']) : '' ?></small>
              </div>
              <small><?= h(dfmt($t['created_at'])) ?></small>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <section class="card">
      <div class="card-head">
        <h2>Audit Activity</h2>
        <p>Recorded changes for request #<?= (int)$rid ?>.</p>
      </div>
      <?php if (!$audit): ?>
        <div class="empty">No audit log entries recorded for this request yet.</div>
      <?php else: ?>
        <div class="rows">
          <?php foreach ($audit as $a): ?>
            <div class="row">
              <div>
                <strong><?= h($a['full_name'] ?: 'System') ?> · <?= h($a['action']) ?></strong>
                <small><?= h($a['remarks'] ?: '—') ?></small>
              </div>
              <small><?= h(ago($a['created_at'])) ?></small>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
  </main>
</div>
</div>

<script>
function setQuickStatus(status) {
    const sel = document.getElementById('status');
    const rem = document.getElementById('remarks');
    const form = document.getElementById('reviewForm');
    if (!sel || !form) return;
    sel.value = status;
    if ((status === 'returned' || status === 'rejected') && rem && !rem.value.trim()) {
        rem.focus();
        rem.scrollIntoView({ behavior: 'smooth', block: 'center' });
        return;
    }
    form.submit();
}
</script>
</body>
</html>