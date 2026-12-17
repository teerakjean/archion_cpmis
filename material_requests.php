<?php
/*
 * ARCHION Project Manager — Material Requests (material_requests.php)
 * Review material requests submitted by Staff on projects where
 * projects.manager_id is the signed-in Project Manager.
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
function mr_badge(string $status): array {
    return match ($status) {
        'approved' => ['ok',   'Approved'],
        'pending'  => ['warn', 'Pending'],
        'rejected' => ['bad',  'Rejected'],
        'returned' => ['bad',  'Returned'],
        default    => ['',     nice($status)],
    };
}

$managerId  = (int)($user['id'] ?? $user['user_id'] ?? 0);
$dbErrors   = [];
$kpis       = ['total_requests' => 0, 'pending' => 0, 'approved' => 0, 'rejected' => 0];
$requests   = [];
$pmProjects = [];
$cnt        = ['progress' => 0, 'materials' => 0, 'equipment' => 0, 'expenses' => 0];

try {
    $stKpi = db()->prepare("
        SELECT COUNT(*) AS total_requests,
               COALESCE(SUM(mr.status = 'pending'), 0)  AS pending,
               COALESCE(SUM(mr.status = 'approved'), 0) AS approved,
               COALESCE(SUM(mr.status = 'rejected'), 0) AS rejected
        FROM material_requests mr
        JOIN projects p ON p.id = mr.project_id
        WHERE p.manager_id = ?
    ");
    $stKpi->execute([$managerId]);
    $kpiRow = $stKpi->fetch(PDO::FETCH_ASSOC);
    if ($kpiRow) {
        $kpis = [
            'total_requests' => (int)$kpiRow['total_requests'],
            'pending'        => (int)$kpiRow['pending'],
            'approved'       => (int)$kpiRow['approved'],
            'rejected'       => (int)$kpiRow['rejected'],
        ];
    }

    $stReq = db()->prepare("
        SELECT mr.id AS request_id, mr.project_id, mr.material_id,
               mr.quantity_requested, mr.purpose, mr.needed_date,
               mr.status, mr.remarks, mr.created_at, mr.reviewed_at,
               m.material_name, m.material_code, m.unit,
               m.stock_quantity, m.reorder_level,
               p.project_name, p.project_code,
               u.full_name AS submitter
        FROM material_requests mr
        JOIN materials m ON m.id = mr.material_id
        JOIN projects p  ON p.id = mr.project_id
        LEFT JOIN users u ON u.id = mr.requested_by
        WHERE p.manager_id = ?
        ORDER BY (mr.status = 'pending') DESC, mr.created_at DESC, mr.id DESC
    ");
    $stReq->execute([$managerId]);
    $requests = $stReq->fetchAll(PDO::FETCH_ASSOC);

    $stProj = db()->prepare("
        SELECT id, project_code, project_name
        FROM projects
        WHERE manager_id = ?
        ORDER BY project_name ASC
    ");
    $stProj->execute([$managerId]);
    $pmProjects = $stProj->fetchAll(PDO::FETCH_ASSOC);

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
    foreach ($stCnt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cnt[$row['kind']] = (int)$row['n'];
    }
} catch (Throwable $e) {
    $dbErrors[] = $e->getMessage();
    error_log('[ARCHION pm material_requests] ' . $e->getMessage());
}

$hasDetailsPage = is_file(__DIR__ . '/material_request_details.php');
$hasInventory   = is_file(__DIR__ . '/inventory.php');
$year = date('Y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>Material Requests | ARCHION</title>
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
:focus-visible{outline:3px solid var(--lime-d);outline-offset:2px}
h1,h2{letter-spacing:-.03em;line-height:1.12}
<?= admin_sidebar_css() ?>
.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .grow{flex:1;min-width:0;font-size:.86rem;font-weight:600;color:var(--muted)}
.pillbtn{border:1px solid #dcdcd8;background:#fff;border-radius:999px;padding:7px 14px;font:700 .8rem var(--font);color:var(--ink);cursor:pointer}
.btn{display:inline-flex;align-items:center;gap:8px;background:var(--lime);color:var(--ink);font-weight:700;font-size:.84rem;padding:9px 15px;border-radius:8px;border:none;transition:background .2s}
.btn:hover{background:var(--lime-d)}
.btn.line{background:#fff;border:1px solid #dcdcd8}
.btn.line:hover{background:var(--paper)}
.btn.sm{padding:6px 12px;font-size:.78rem}
.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}
.page-head{display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:16px}
.page-head h1{font-size:clamp(1.7rem,3.2vw,2.4rem);font-weight:800}
.page-head p{color:var(--muted);font-size:.92rem;margin-top:6px}
.head-actions{display:flex;gap:10px;flex-wrap:wrap}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:16px}
.kpi{background:#fff;border:1px solid var(--line);border-radius:16px;padding:20px;box-shadow:var(--shadow-sm)}
.kpi .lbl{font-size:.78rem;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.03em}
.kpi .val{font-size:clamp(1.9rem,3vw,2.5rem);font-weight:800;line-height:1.1;margin-top:4px}
.kpi .val.ok{color:var(--ok-ink)}.kpi .val.warn{color:var(--warn)}.kpi .val.bad{color:var(--err)}
.controls-bar{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;background:#fff;padding:12px 16px;border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow-sm)}
.search-box{display:flex;align-items:center;gap:8px;background:var(--paper);border:1px solid var(--line);border-radius:8px;padding:7px 12px;width:100%;max-width:300px}
.search-box svg{width:16px;height:16px;color:var(--muted)}
.search-box input{border:none;background:transparent;outline:none;font-family:inherit;font-size:.85rem;color:var(--ink);width:100%}
.filter-group{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-left:auto}
.tabs{display:inline-flex;background:var(--paper);padding:3px;border-radius:8px;border:1px solid var(--line)}
.tab-btn{padding:5px 12px;font-size:.78rem;font-weight:700;border-radius:6px;border:none;background:transparent;color:var(--muted)}
.tab-btn.active{background:#fff;color:var(--ink);box-shadow:0 1px 3px rgba(0,0,0,.08)}
.select-ctrl{background:var(--paper);border:1px solid var(--line);color:var(--ink);font-weight:600;font-size:.82rem;padding:6px 10px;border-radius:8px;outline:none}
.view-switches{display:inline-flex;gap:4px;border-left:1px solid var(--line);padding-left:10px}
.v-btn{background:transparent;border:none;padding:6px;border-radius:6px;color:var(--muted)}
.v-btn svg{width:18px;height:18px}
.v-btn.active{background:var(--paper);color:var(--ink)}
.projects-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,340px),1fr));gap:20px}
.project-card{display:flex;flex-direction:column;background:#fff;border:1px solid var(--line);border-radius:16px;overflow:hidden;box-shadow:var(--shadow-sm)}
.pc-stripe{height:4px;width:100%;background:var(--lime-d)}
.pc-stripe.pending{background:var(--warn)}.pc-stripe.rejected,.pc-stripe.returned{background:var(--err)}
.pc-body{padding:20px;display:flex;flex-direction:column;flex:1;gap:10px}
.pc-header-row{display:flex;justify-content:space-between;align-items:flex-start;gap:8px}
.pc-title{font-size:1.05rem;font-weight:800}
.pc-badge{padding:2px 8px;border-radius:999px;font-size:.7rem;font-weight:800;background:var(--grey);color:var(--muted);white-space:nowrap}
.pc-badge.ok{background:var(--ok-bg);color:var(--ok-ink)}.pc-badge.warn{background:var(--warn-bg);color:var(--warn)}.pc-badge.bad{background:var(--err-bg);color:var(--err)}
.pc-meta{font-size:.8rem;color:var(--muted)}
.pc-purpose{font-size:.82rem;color:var(--ink);background:var(--paper);padding:8px 10px;border-radius:8px;border:1px solid var(--line)}
.pc-stats{display:grid;grid-template-columns:repeat(2,1fr);gap:8px;background:var(--paper);padding:10px 12px;border-radius:8px;border:1px solid var(--line)}
.pc-stat-item span{display:block;font-size:.64rem;text-transform:uppercase;font-weight:700;color:var(--muted)}
.pc-stat-item b{font-size:.92rem;font-weight:800}
.pc-stat-item b.ok{color:var(--ok-ink)}.pc-stat-item b.bad{color:var(--err)}
.pc-foot{display:flex;justify-content:space-between;align-items:center;gap:8px;margin-top:auto;padding-top:4px;font-size:.76rem;color:var(--muted)}
.projects-table-container{display:none;background:#fff;border:1px solid var(--line);border-radius:16px;overflow:hidden;box-shadow:var(--shadow-sm)}
.projects-table{width:100%;border-collapse:collapse;font-size:.85rem;text-align:left}
.projects-table th{background:var(--paper);padding:12px 16px;font-size:.74rem;font-weight:800;text-transform:uppercase;color:var(--muted);border-bottom:1px solid var(--line)}
.projects-table td{padding:12px 16px;border-bottom:1px solid var(--line);vertical-align:top}
.projects-table tr:last-child td{border-bottom:none}
.msg.err{padding:14px 18px;border-radius:8px;background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err);color:var(--err);font-size:.86rem}
.empty{color:var(--muted);font-size:.86rem;padding:24px;border:1px dashed #cfcfca;border-radius:16px;text-align:center;background:var(--paper);grid-column:1/-1}
.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0}
@media print{.side,.topbar,.scrim,.controls-bar,.pillbtn,.head-actions{display:none!important}.app{display:block}}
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
        <h1>Material Requests</h1>
        <p>Review material requests submitted by Staff on your supervised projects.</p>
      </div>
      <div class="head-actions">
        <?php if ($hasInventory): ?>
          <a class="btn line" href="inventory.php">View Inventory</a>
        <?php endif; ?>
        <a class="btn line" href="dashboard.php">Dashboard</a>
      </div>
    </section>

    <section class="kpis">
      <div class="kpi"><span class="lbl">Total Requests</span><span class="val"><?= $kpis['total_requests'] ?></span></div>
      <div class="kpi"><span class="lbl">Pending Review</span><span class="val warn"><?= $kpis['pending'] ?></span></div>
      <div class="kpi"><span class="lbl">Approved</span><span class="val ok"><?= $kpis['approved'] ?></span></div>
      <div class="kpi"><span class="lbl">Rejected</span><span class="val bad"><?= $kpis['rejected'] ?></span></div>
    </section>

    <?php if ($dbErrors): ?>
      <div class="msg err"><strong>Could not load material requests:</strong> <?= h($dbErrors[0]) ?></div>
    <?php endif; ?>

    <section class="controls-bar">
      <div class="search-box">
        <?= admin_sidebar_ico('search') ?>
        <input type="text" id="searchInput" placeholder="Search material, purpose, or staff..." oninput="filterAndDisplay()">
      </div>
      <div class="filter-group">
        <select class="select-ctrl" id="projectFilter" onchange="filterAndDisplay()" aria-label="Filter by project">
          <option value="all">All Projects</option>
          <?php foreach ($pmProjects as $proj): ?>
            <option value="<?= (int)$proj['id'] ?>"><?= h($proj['project_name']) ?></option>
          <?php endforeach; ?>
        </select>
        <div class="tabs">
          <button class="tab-btn active" type="button" onclick="setFilter('all', this)">All</button>
          <button class="tab-btn" type="button" onclick="setFilter('pending', this)">Pending</button>
          <button class="tab-btn" type="button" onclick="setFilter('approved', this)">Approved</button>
          <button class="tab-btn" type="button" onclick="setFilter('rejected', this)">Rejected</button>
        </div>
        <select class="select-ctrl" id="sortSelect" onchange="filterAndDisplay()" aria-label="Sort requests">
          <option value="submitted_desc">Sort: Newest First</option>
          <option value="submitted_asc">Sort: Oldest First</option>
          <option value="needed_asc">Sort: Needed Date</option>
          <option value="qty_desc">Sort: Largest Quantity</option>
          <option value="name_asc">Sort: Material (A–Z)</option>
        </select>
        <div class="view-switches">
          <button class="v-btn active" id="btnGridView" type="button" onclick="switchView('grid')" title="Grid View"><?= admin_sidebar_ico('grid') ?></button>
          <button class="v-btn" id="btnListView" type="button" onclick="switchView('list')" title="List View"><?= admin_sidebar_ico('list') ?></button>
        </div>
      </div>
    </section>

    <div class="projects-grid" id="requestsGrid">
      <?php if (!$requests): ?>
        <div class="empty">No material requests found for your supervised projects.</div>
      <?php endif; ?>
      <?php foreach ($requests as $r):
        $status = (string)$r['status'];
        [$badgeCls, $statusLabel] = mr_badge($status);
        $reqQty  = (float)$r['quantity_requested'];
        $stock   = (float)$r['stock_quantity'];
        $covered = $stock >= $reqQty;
        $unit    = $r['unit'] ?: 'pcs';
      ?>
      <article class="project-card"
               data-project-id="<?= (int)$r['project_id'] ?>"
               data-name="<?= h(strtolower($r['material_name'])) ?>"
               data-project="<?= h(strtolower($r['project_name'])) ?>"
               data-submitter="<?= h(strtolower((string)($r['submitter'] ?? ''))) ?>"
               data-purpose="<?= h(strtolower((string)($r['purpose'] ?? ''))) ?>"
               data-status="<?= h($status) ?>"
               data-submitted="<?= h($r['created_at']) ?>"
               data-needed="<?= h((string)($r['needed_date'] ?? '9999-12-31')) ?>"
               data-qty="<?= $reqQty ?>">
        <div class="pc-stripe <?= h($status) ?>"></div>
        <div class="pc-body">
          <div class="pc-header-row">
            <div class="pc-title"><?= h($r['material_name']) ?></div>
            <span class="pc-badge <?= $badgeCls ?>"><?= h($statusLabel) ?></span>
          </div>
          <div class="pc-meta">
            <strong><?= h($r['project_name']) ?></strong> · Requested by <?= h($r['submitter'] ?: 'Unknown') ?>
          </div>
          <?php if (!empty($r['purpose'])): ?>
            <div class="pc-purpose"><?= h($r['purpose']) ?></div>
          <?php endif; ?>
          <div class="pc-stats">
            <div class="pc-stat-item">
              <span>Requested</span>
              <b><?= h(qty($reqQty)) ?> <?= h($unit) ?></b>
            </div>
            <div class="pc-stat-item">
              <span>Stock on Hand</span>
              <b class="<?= $covered ? 'ok' : 'bad' ?>"><?= h(qty($stock)) ?> <?= h($unit) ?></b>
            </div>
          </div>
          <div class="pc-foot">
            <span>Needed: <?= h(dfmt($r['needed_date'])) ?> · <?= h(ago($r['created_at'])) ?></span>
            <?php if ($hasDetailsPage): ?>
              <a class="btn line sm" href="material_request_details.php?id=<?= (int)$r['request_id'] ?>">
                <?= $status === 'pending' ? 'Review' : 'Details' ?>
              </a>
            <?php endif; ?>
          </div>
        </div>
      </article>
      <?php endforeach; ?>
    </div>

    <div class="projects-table-container" id="requestsList">
      <table class="projects-table" id="requestsTable">
        <thead>
          <tr>
            <th>Material &amp; Purpose</th>
            <th>Requested</th>
            <th>In Stock</th>
            <th>Project &amp; Staff</th>
            <th>Needed</th>
            <th>Status</th>
            <th style="text-align:right">Action</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($requests as $r):
            $status = (string)$r['status'];
            [$badgeCls, $statusLabel] = mr_badge($status);
            $reqQty  = (float)$r['quantity_requested'];
            $stock   = (float)$r['stock_quantity'];
            $covered = $stock >= $reqQty;
            $unit    = $r['unit'] ?: 'pcs';
          ?>
          <tr class="t-row"
              data-project-id="<?= (int)$r['project_id'] ?>"
              data-name="<?= h(strtolower($r['material_name'])) ?>"
              data-project="<?= h(strtolower($r['project_name'])) ?>"
              data-submitter="<?= h(strtolower((string)($r['submitter'] ?? ''))) ?>"
              data-purpose="<?= h(strtolower((string)($r['purpose'] ?? ''))) ?>"
              data-status="<?= h($status) ?>"
              data-submitted="<?= h($r['created_at']) ?>"
              data-needed="<?= h((string)($r['needed_date'] ?? '9999-12-31')) ?>"
              data-qty="<?= $reqQty ?>">
            <td>
              <strong><?= h($r['material_name']) ?></strong>
              <?php if (!empty($r['purpose'])): ?>
                <div style="font-size:.76rem;color:var(--muted)"><?= h($r['purpose']) ?></div>
              <?php endif; ?>
            </td>
            <td style="white-space:nowrap"><strong><?= h(qty($reqQty)) ?></strong> <?= h($unit) ?></td>
            <td style="white-space:nowrap;font-weight:700;color:<?= $covered ? 'var(--ok-ink)' : 'var(--err)' ?>">
              <?= h(qty($stock)) ?> <?= h($unit) ?>
            </td>
            <td>
              <div><?= h($r['project_name']) ?></div>
              <div style="font-size:.75rem;color:var(--muted)"><?= h($r['submitter'] ?: 'Unknown') ?> · <?= h(ago($r['created_at'])) ?></div>
            </td>
            <td style="white-space:nowrap"><?= h(dfmt($r['needed_date'])) ?></td>
            <td><span class="pc-badge <?= $badgeCls ?>"><?= h($statusLabel) ?></span></td>
            <td style="text-align:right;white-space:nowrap">
              <?php if ($hasDetailsPage): ?>
                <a class="btn <?= $status === 'pending' ? '' : 'line' ?> sm" href="material_request_details.php?id=<?= (int)$r['request_id'] ?>">
                  <?= $status === 'pending' ? 'Review' : 'Details' ?>
                </a>
              <?php else: ?>
                <span style="font-size:.76rem;color:var(--muted)">—</span>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
  </main>
</div>
</div>

<script>
let currentFilter = 'all';
let currentView   = 'grid';

function setFilter(status, btn) {
    currentFilter = status;
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');
    filterAndDisplay();
}

function switchView(type) {
    currentView = type;
    document.getElementById('requestsGrid').style.display = type === 'grid' ? 'grid' : 'none';
    document.getElementById('requestsList').style.display = type === 'list' ? 'block' : 'none';
    document.getElementById('btnGridView').classList.toggle('active', type === 'grid');
    document.getElementById('btnListView').classList.toggle('active', type === 'list');
}

function itemMatches(el) {
    const q = document.getElementById('searchInput').value.toLowerCase().trim();
    const projId = document.getElementById('projectFilter').value;
    if (projId !== 'all' && el.dataset.projectId !== projId) return false;
    if (currentFilter !== 'all' && el.dataset.status !== currentFilter) return false;
    if (!q) return true;
    return (el.dataset.name || '').includes(q)
        || (el.dataset.project || '').includes(q)
        || (el.dataset.submitter || '').includes(q)
        || (el.dataset.purpose || '').includes(q);
}

function sortEls(items, sort) {
    return items.sort((a, b) => {
        if (sort === 'submitted_asc') return (a.dataset.submitted || '').localeCompare(b.dataset.submitted || '');
        if (sort === 'needed_asc')    return (a.dataset.needed || '9999-12-31').localeCompare(b.dataset.needed || '9999-12-31');
        if (sort === 'qty_desc')      return parseFloat(b.dataset.qty || 0) - parseFloat(a.dataset.qty || 0);
        if (sort === 'name_asc')      return (a.dataset.name || '').localeCompare(b.dataset.name || '');
        return (b.dataset.submitted || '').localeCompare(a.dataset.submitted || '');
    });
}

function filterAndDisplay() {
    const sort = document.getElementById('sortSelect').value;

    const cards = sortEls(Array.from(document.querySelectorAll('#requestsGrid .project-card')), sort);
    const gridEl = document.getElementById('requestsGrid');
    cards.forEach(c => {
        c.style.display = itemMatches(c) ? '' : 'none';
        gridEl.appendChild(c);
    });

    const rows = sortEls(Array.from(document.querySelectorAll('#requestsTable tbody .t-row')), sort);
    const tbody = document.querySelector('#requestsTable tbody');
    rows.forEach(r => {
        r.style.display = itemMatches(r) ? '' : 'none';
        tbody.appendChild(r);
    });
}

filterAndDisplay();
</script>
</body>
</html>