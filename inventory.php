<?php
require_once __DIR__ . '/../config/auth.php';
$user = require_role('project_manager');
require_once __DIR__ . '/_sidebar.php';

if (!function_exists('h')) {
    function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('peso')) {
    function peso($n): string { return '₱' . number_format((float)$n, 2); }
}
if (!function_exists('qty_fmt')) {
    function qty_fmt($n): string {
        $s = number_format((float)$n, 2, '.', ',');
        return rtrim(rtrim($s, '0'), '.');
    }
}
if (!function_exists('db_rows')) {
    function db_rows(string $sql, array $args = []): array {
        $st = db()->prepare($sql);
        $st->execute($args);
        return $st->fetchAll();
    }
}
if (!function_exists('ui_pill')) {
    function ui_pill(string $status): string {
        $map = [
            'recorded' => ['ok', 'Recorded'],
            'voided'   => ['bad', 'Voided'],
            'in'       => ['ok', 'Stock In'],
            'out'      => ['warn', 'Stock Out'],
        ];
        [$tone, $label] = $map[$status] ?? ['', ucfirst(str_replace('_', ' ', $status))];
        return '<span class="pill ' . $tone . '">' . h($label) . '</span>';
    }
}

$uid = (int)$user['id'];
$stockFilter = $_GET['stock'] ?? 'all';
if (!in_array($stockFilter, ['all', 'low', 'out'], true)) {
    $stockFilter = 'all';
}
$projectFilter = isset($_GET['project_id']) && $_GET['project_id'] !== '' ? (int)$_GET['project_id'] : 0;
$materialFilter = isset($_GET['material_id']) && $_GET['material_id'] !== '' ? (int)$_GET['material_id'] : 0;
$q = trim((string)($_GET['q'] ?? ''));

$error = false;
$materials = [];
$allMaterials = [];
$projects = [];
$consumptions = [];
$transactions = [];
$cnt = ['progress' => 0, 'materials' => 0, 'equipment' => 0, 'expenses' => 0];

try {
    $projects = db_rows(
        "SELECT id, project_code, project_name FROM projects WHERE manager_id = ? ORDER BY project_name",
        [$uid]
    );

    if (has_permission('progress.review')) {
        $r = db_rows("SELECT COUNT(*) AS c FROM progress_reports t JOIN projects p ON p.id = t.project_id WHERE p.manager_id = ? AND t.status = 'pending'", [$uid]);
        $cnt['progress'] = (int)($r[0]['c'] ?? 0);
    }
    if (has_permission('materials.review')) {
        $r = db_rows("SELECT COUNT(*) AS c FROM material_requests t JOIN projects p ON p.id = t.project_id WHERE p.manager_id = ? AND t.status = 'pending'", [$uid]);
        $cnt['materials'] = (int)($r[0]['c'] ?? 0);
    }
    if (has_permission('equipment.review')) {
        $r = db_rows("SELECT COUNT(*) AS c FROM equipment_requests t JOIN projects p ON p.id = t.project_id WHERE p.manager_id = ? AND t.status = 'pending'", [$uid]);
        $cnt['equipment'] = (int)($r[0]['c'] ?? 0);
    }
    if (has_permission('expenses.review')) {
        $r = db_rows("SELECT COUNT(*) AS c FROM expenses t JOIN projects p ON p.id = t.project_id WHERE p.manager_id = ? AND t.status = 'pending'", [$uid]);
        $cnt['expenses'] = (int)($r[0]['c'] ?? 0);
    }

    if (has_permission('inventory.monitor')) {
        $allMaterials = db_rows(
            "SELECT m.id, m.material_code, m.material_name, m.unit, m.stock_quantity,
                    m.reorder_level, m.unit_cost, c.name AS category_name,
                    v.needs_reorder, v.ledger_balance, v.variance
             FROM materials m
             LEFT JOIN categories c ON c.id = m.category_id
             LEFT JOIN v_material_stock_status v ON v.material_id = m.id
             ORDER BY m.material_name"
        );

        $mSql = "SELECT m.id, m.material_code, m.material_name, m.unit, m.stock_quantity,
                        m.reorder_level, m.unit_cost, c.name AS category_name,
                        v.needs_reorder, v.ledger_balance, v.variance
                 FROM materials m
                 LEFT JOIN categories c ON c.id = m.category_id
                 LEFT JOIN v_material_stock_status v ON v.material_id = m.id
                 WHERE 1=1";
        $mParams = [];

        if ($stockFilter === 'low') {
            $mSql .= " AND m.stock_quantity <= m.reorder_level";
        } elseif ($stockFilter === 'out') {
            $mSql .= " AND m.stock_quantity <= 0";
        }
        if ($materialFilter > 0) {
            $mSql .= " AND m.id = ?";
            $mParams[] = $materialFilter;
        }
        if ($q !== '') {
            $mSql .= " AND (m.material_name LIKE ? OR m.material_code LIKE ? OR c.name LIKE ?)";
            $like = '%' . $q . '%';
            $mParams[] = $like;
            $mParams[] = $like;
            $mParams[] = $like;
        }
        $mSql .= " ORDER BY (m.stock_quantity <= 0) DESC, (m.stock_quantity <= m.reorder_level) DESC, m.material_name";
        $materials = db_rows($mSql, $mParams);

        $cSql = "SELECT mc.id, mc.project_id, mc.material_id, mc.quantity_used, mc.date_used,
                        mc.remarks, mc.status, mc.voided_at, mc.void_reason, mc.created_at,
                        p.project_code, p.project_name,
                        m.material_code, m.material_name, m.unit, m.unit_cost,
                        u_rec.full_name AS recorded_by_name,
                        u_void.full_name AS voided_by_name
                 FROM material_consumption mc
                 JOIN projects p ON p.id = mc.project_id
                 JOIN materials m ON m.id = mc.material_id
                 JOIN users u_rec ON u_rec.id = mc.recorded_by
                 LEFT JOIN users u_void ON u_void.id = mc.voided_by
                 WHERE p.manager_id = ?";
        $cParams = [$uid];
        if ($projectFilter > 0) {
            $cSql .= " AND mc.project_id = ?";
            $cParams[] = $projectFilter;
        }
        if ($materialFilter > 0) {
            $cSql .= " AND mc.material_id = ?";
            $cParams[] = $materialFilter;
        }
        $cSql .= " ORDER BY mc.date_used DESC, mc.id DESC LIMIT 40";
        $consumptions = db_rows($cSql, $cParams);

        $tSql = "SELECT mt.id, mt.material_id, mt.project_id, mt.request_id, mt.consumption_id,
                        mt.transaction_type, mt.quantity, mt.remarks, mt.created_at,
                        m.material_code, m.material_name, m.unit,
                        p.project_name,
                        u.full_name AS recorded_by_name
                 FROM material_transactions mt
                 JOIN materials m ON m.id = mt.material_id
                 LEFT JOIN projects p ON p.id = mt.project_id
                 LEFT JOIN users u ON u.id = mt.recorded_by
                 WHERE (mt.project_id IN (SELECT id FROM projects WHERE manager_id = ?) OR mt.project_id IS NULL)";
        $tParams = [$uid];
        if ($projectFilter > 0) {
            $tSql .= " AND mt.project_id = ?";
            $tParams[] = $projectFilter;
        }
        if ($materialFilter > 0) {
            $tSql .= " AND mt.material_id = ?";
            $tParams[] = $materialFilter;
        }
        $tSql .= " ORDER BY mt.created_at DESC, mt.id DESC LIMIT 40";
        $transactions = db_rows($tSql, $tParams);
    }
} catch (Throwable $e) {
    $error = true;
    error_log('[ARCHION pm inventory] ' . $e->getMessage());
}

$totalCatalogue = count($allMaterials);
$lowCount = count(array_filter($allMaterials, fn($m) => (float)$m['stock_quantity'] <= (float)$m['reorder_level']));
$outCount = count(array_filter($allMaterials, fn($m) => (float)$m['stock_quantity'] <= 0));
$stockValue = array_sum(array_map(fn($m) => (float)$m['stock_quantity'] * (float)$m['unit_cost'], $allMaterials));
$varianceCount = count(array_filter($allMaterials, fn($m) => abs((float)($m['variance'] ?? 0)) > 0.0001));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Inventory | ARCHION</title>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root{--lime:#C6E86B;--lime-d:#B3D84F;--forest:#0F2019;--ink:#111;--paper:#F6F6F4;--muted:#5d6560;--line:#e6e6e2;--err:#8a2a22;--err-bg:#fdf2f1;--warn:#8a5a00;--warn-bg:#fdf0d5;--ok-bg:#e6f1d2;--ok-ink:#2c4a14;--font:'Manrope',system-ui,sans-serif;--shadow-sm:0 2px 8px rgba(0,0,0,.03)}
        *{margin:0;padding:0;box-sizing:border-box}
        body{font-family:var(--font);color:var(--ink);background:var(--paper);line-height:1.55;overflow-x:hidden}
        a{color:inherit;text-decoration:none}
        <?= admin_sidebar_css() ?>
        .main{min-width:0}
        .topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
        .topbar .grow{flex:1;font-size:.86rem;font-weight:600;color:var(--muted)}
        .pillbtn{border:1px solid #dcdcd8;background:#fff;border-radius:999px;padding:7px 14px;font:700 .8rem var(--font);color:var(--ink);cursor:pointer}
        .content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}
        .head-row{display:flex;justify-content:space-between;align-items:flex-end;gap:16px;flex-wrap:wrap}
        .head-row h1{font-size:clamp(1.6rem,3vw,2.2rem);font-weight:800;letter-spacing:-.03em}
        .head-row p{color:var(--muted);font-size:.9rem;margin-top:4px}
        .kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,200px),1fr));gap:16px}
        .kpi{clip-path:polygon(0 0,calc(100% - 30px) 0,100% 30px,100% 100%,0 100%);display:flex;flex-direction:column;gap:6px;padding:20px}
        .kpi.forest{background:var(--forest);color:#fff} .kpi.lime{background:var(--lime);color:var(--forest)} .kpi.white{background:#fff;border:1px solid var(--line)}
        .kpi .lbl{font-size:.82rem;font-weight:700;opacity:.85}.kpi .val{font-size:clamp(1.7rem,2.8vw,2.3rem);font-weight:800;letter-spacing:-.03em;line-height:1.1}.kpi .foot{font-size:.76rem;opacity:.75}
        .card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-sm)}
        .card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:16px;flex-wrap:wrap}
        .card-head h2{font-size:1.1rem;font-weight:800}.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}
        .filters{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:16px}
        .chip{padding:7px 14px;border-radius:999px;border:1px solid #dcdcd8;background:#fff;font-size:.8rem;font-weight:700}
        .chip.on{background:var(--forest);color:#fff;border-color:var(--forest)}
        select.sel,input.inp{padding:8px 12px;border-radius:8px;border:1px solid #dcdcd8;background:#fff;font:600 .82rem var(--font)}
        .table-wrap{overflow-x:auto}
        table{width:100%;border-collapse:collapse;font-size:.86rem}
        th,td{text-align:left;padding:11px 9px;border-bottom:1px solid var(--line);vertical-align:top}
        th{font-size:.74rem;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);font-weight:800}
        tr.low-row{background:#fffdf7}
        tr.out-row{background:#fff8f7}
        tr.void-row{opacity:.68}
        .pill{display:inline-block;font-size:.72rem;font-weight:800;border-radius:999px;padding:2px 10px;background:#eee;color:#444}
        .pill.ok{background:var(--ok-bg);color:var(--ok-ink)}.pill.warn{background:var(--warn-bg);color:var(--warn)}.pill.bad{background:var(--err-bg);color:var(--err)}
        .msg{padding:14px 18px;border-radius:8px;font-size:.88rem}
        .msg.err{background:var(--err-bg);color:var(--err);border:1px solid #f3c3bf}
        .msg.warn{background:var(--warn-bg);color:var(--warn);border:1px solid #f4dfa7}
        .empty{color:var(--muted);font-size:.86rem;padding:8px 0}
        @media print{.side,.topbar,.scrim,.filters,.pillbtn{display:none!important}.app{display:block}}
    </style>
</head>
<body>
<div class="app">
<?php pm_sidebar_render($user, $cnt); ?>
<div class="main">
    <header class="topbar">
        <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu"><?= admin_sidebar_ico('menu') ?></button>
        <div class="grow"><?= h(date('l, F j, Y')) ?></div>
        <button class="pillbtn" type="button" onclick="window.print()">Print / Export</button>
    </header>

    <main class="content">
        <div class="head-row">
            <div>
                <h1>Inventory &amp; material stock</h1>
                <p>Monitor material stock levels, reorder alerts, ledger balance integrity, and consumption history on your projects.</p>
            </div>
        </div>

        <?php if ($error): ?>
            <div class="msg err">Could not load inventory records right now. Please refresh or contact the administrator.</div>
        <?php elseif (!has_permission('inventory.monitor')): ?>
            <div class="msg err">You do not have permission to monitor inventory.</div>
        <?php else: ?>
            <?php if ($varianceCount > 0): ?>
                <div class="msg warn">
                    <strong>Ledger variance detected:</strong> <?= (int)$varianceCount ?> material(s) show a difference between <code>stock_quantity</code> and <code>ledger_balance</code> in <code>v_material_stock_status</code>.
                </div>
            <?php endif; ?>

            <section class="kpis">
                <div class="kpi forest">
                    <div class="lbl">Catalogue items</div>
                    <div class="val"><?= (int)$totalCatalogue ?></div>
                    <div class="foot">Tracked construction materials</div>
                </div>
                <div class="kpi lime">
                    <div class="lbl">Low / at reorder</div>
                    <div class="val"><?= (int)$lowCount ?></div>
                    <div class="foot"><?= (int)$outCount ?> completely out of stock</div>
                </div>
                <div class="kpi white">
                    <div class="lbl">On-hand valuation</div>
                    <div class="val"><?= h(peso($stockValue)) ?></div>
                    <div class="foot">Based on stock × unit cost</div>
                </div>
                <div class="kpi white">
                    <div class="lbl">Ledger variances</div>
                    <div class="val"><?= (int)$varianceCount ?></div>
                    <div class="foot">Stock vs. transaction ledger</div>
                </div>
            </section>

            <section class="card">
                <div class="card-head">
                    <div>
                        <h2>Material stock status</h2>
                        <p>Stock quantities update automatically via database triggers on consumption and voids.</p>
                    </div>
                </div>

                <form class="filters" method="get" action="inventory.php">
                    <?php foreach (['all' => 'All stock', 'low' => 'Low / Reorder', 'out' => 'Out of stock'] as $k => $lbl): ?>
                        <a class="chip <?= $stockFilter === $k ? 'on' : '' ?>"
                           href="inventory.php?stock=<?= h($k) ?><?= $projectFilter ? '&project_id=' . $projectFilter : '' ?><?= $materialFilter ? '&material_id=' . $materialFilter : '' ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>">
                            <?= h($lbl) ?>
                        </a>
                    <?php endforeach; ?>

                    <input type="hidden" name="stock" value="<?= h($stockFilter) ?>">
                    <select class="sel" name="project_id" onchange="this.form.submit()" aria-label="Filter logs by project">
                        <option value="">All my projects (logs)</option>
                        <?php foreach ($projects as $pr): ?>
                            <option value="<?= (int)$pr['id'] ?>" <?= $projectFilter === (int)$pr['id'] ? 'selected' : '' ?>>
                                <?= h(($pr['project_code'] ? $pr['project_code'] . ' · ' : '') . $pr['project_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <select class="sel" name="material_id" onchange="this.form.submit()" aria-label="Filter by material">
                        <option value="">All materials</option>
                        <?php foreach ($allMaterials as $am): ?>
                            <option value="<?= (int)$am['id'] ?>" <?= $materialFilter === (int)$am['id'] ? 'selected' : '' ?>>
                                <?= h(($am['material_code'] ? $am['material_code'] . ' · ' : '') . $am['material_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <input class="inp" type="text" name="q" value="<?= h($q) ?>" placeholder="Search code, name, category...">
                    <button class="pillbtn" type="submit">Filter</button>
                    <?php if ($stockFilter !== 'all' || $projectFilter || $materialFilter || $q !== ''): ?>
                        <a class="chip" href="inventory.php">Reset</a>
                    <?php endif; ?>
                </form>

                <?php if (!$materials): ?>
                    <p class="empty">No materials match your current filter.</p>
                <?php else: ?>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Code</th>
                                    <th>Material &amp; Category</th>
                                    <th>On Hand</th>
                                    <th>Reorder Level</th>
                                    <th>Ledger / Var.</th>
                                    <th>Unit Cost</th>
                                    <th>Stock Value</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($materials as $m):
                                $stk = (float)$m['stock_quantity'];
                                $lvl = (float)$m['reorder_level'];
                                $var = (float)($m['variance'] ?? 0);
                                $rowClass = $stk <= 0 ? 'out-row' : ($stk <= $lvl ? 'low-row' : '');
                            ?>
                                <tr class="<?= $rowClass ?>">
                                    <td><?= h($m['material_code'] ?: '—') ?></td>
                                    <td>
                                        <strong><?= h($m['material_name']) ?></strong><br>
                                        <small style="color:var(--muted)"><?= h($m['category_name'] ?? 'Uncategorized') ?></small>
                                    </td>
                                    <td><strong><?= h(qty_fmt($stk)) ?></strong> <?= h($m['unit']) ?></td>
                                    <td><?= h(qty_fmt($lvl)) ?> <?= h($m['unit']) ?></td>
                                    <td>
                                        <?= h(qty_fmt((float)($m['ledger_balance'] ?? 0))) ?>
                                        <?php if (abs($var) > 0.0001): ?>
                                            <br><span class="pill bad">Var: <?= h(qty_fmt($var)) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= h(peso($m['unit_cost'])) ?></td>
                                    <td><?= h(peso($stk * (float)$m['unit_cost'])) ?></td>
                                    <td>
                                        <?php if ($stk <= 0): ?>
                                            <span class="pill bad">Out of stock</span>
                                        <?php elseif ($stk <= $lvl): ?>
                                            <span class="pill warn">Low stock</span>
                                        <?php else: ?>
                                            <span class="pill ok">Healthy</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <section class="card">
                <div class="card-head">
                    <div>
                        <h2>Material consumption history</h2>
                        <p>Recorded usage on your supervised projects (voided entries restore stock automatically).</p>
                    </div>
                </div>
                <?php if (!$consumptions): ?>
                    <p class="empty">No material consumption recorded for the selected filter.</p>
                <?php else: ?>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Date Used</th>
                                    <th>Project</th>
                                    <th>Material</th>
                                    <th>Qty Used</th>
                                    <th>Recorded By</th>
                                    <th>Remarks / Void Info</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($consumptions as $c): ?>
                                <tr class="<?= $c['status'] === 'voided' ? 'void-row' : '' ?>">
                                    <td><?= h($c['date_used']) ?></td>
                                    <td>
                                        <strong><?= h($c['project_name']) ?></strong><br>
                                        <small style="color:var(--muted)"><?= h($c['project_code'] ?? '') ?></small>
                                    </td>
                                    <td><?= h($c['material_name']) ?></td>
                                    <td><strong><?= h(qty_fmt($c['quantity_used'])) ?></strong> <?= h($c['unit']) ?></td>
                                    <td><?= h($c['recorded_by_name']) ?></td>
                                    <td>
                                        <?= h($c['remarks'] ?: '—') ?>
                                        <?php if ($c['status'] === 'voided'): ?>
                                            <br><small style="color:var(--err)">
                                                Voided<?= $c['voided_by_name'] ? ' by ' . h($c['voided_by_name']) : '' ?>
                                                <?= $c['voided_at'] ? ' on ' . h($c['voided_at']) : '' ?>
                                                <?= $c['void_reason'] ? ' — ' . h($c['void_reason']) : '' ?>
                                            </small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= ui_pill((string)$c['status']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <section class="card">
                <div class="card-head">
                    <div>
                        <h2>Material transaction ledger</h2>
                        <p>Stock-in and stock-out entries from <code>material_transactions</code>.</p>
                    </div>
                </div>
                <?php if (!$transactions): ?>
                    <p class="empty">No material transactions found.</p>
                <?php else: ?>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Timestamp</th>
                                    <th>Type</th>
                                    <th>Material</th>
                                    <th>Project / Reference</th>
                                    <th>Quantity</th>
                                    <th>By</th>
                                    <th>Remarks</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($transactions as $t): ?>
                                <tr>
                                    <td><?= h($t['created_at']) ?></td>
                                    <td><?= ui_pill((string)$t['transaction_type']) ?></td>
                                    <td><?= h($t['material_name']) ?></td>
                                    <td>
                                        <?= h($t['project_name'] ?? 'General / Opening Stock') ?>
                                        <?php if ($t['consumption_id']): ?>
                                            <br><small style="color:var(--muted)">Consumption #<?= (int)$t['consumption_id'] ?></small>
                                        <?php elseif ($t['request_id']): ?>
                                            <br><small style="color:var(--muted)">Request #<?= (int)$t['request_id'] ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><strong><?= $t['transaction_type'] === 'in' ? '+' : '-' ?><?= h(qty_fmt($t['quantity'])) ?></strong> <?= h($t['unit']) ?></td>
                                    <td><?= h($t['recorded_by_name'] ?? 'System') ?></td>
                                    <td><?= h($t['remarks'] ?: '—') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </main>
</div>
</div>
</body>
</html>