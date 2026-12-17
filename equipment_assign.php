<?php
/*
 * ARCHION admin equipment assignment (FR-03)
 * Assigns available equipment quantities to projects via equipment_allocations
 * (letting DB triggers adjust available_quantity and allocated_quantity) and
 * supports returning active allocations.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('Admin');
require_once __DIR__ . '/_sidebar.php';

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
if (!function_exists('h'))     { function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('nice'))  { function nice($s): string { return ucfirst(str_replace('_', ' ', (string)$s)); } }
if (!function_exists('dfmt'))  { function dfmt($d): string { return $d ? date('M j, Y', strtotime($d)) : '—'; } }
if (!function_exists('ago')) {
    function ago($ts): string {
        if (!$ts) return '—';
        $d = time() - strtotime($ts);
        if ($d < 60) return 'just now';
        if ($d < 3600) return floor($d / 60) . ' min ago';
        if ($d < 86400) return floor($d / 3600) . ' h ago';
        return floor($d / 86400) . ' d ago';
    }
}
if (!function_exists('user_initials')) {
    function user_initials(string $name): string {
        $p = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY);
        if (!$p) return '?';
        $out = mb_substr($p[0], 0, 1);
        if (count($p) > 1) $out .= mb_substr(end($p), 0, 1);
        return mb_strtoupper($out);
    }
}
if (!function_exists('equipment_bucket')) {
    function equipment_bucket(string $avail): array {
        return match ($avail) {
            'under_maintenance', 'unavailable' => ['needs_attention', 'bad'],
            'in_use'                           => ['in_use',          'warn'],
            default                            => ['available',       'ok'],
        };
    }
}
if (!function_exists('ico')) {
    function ico(string $n): string {
        static $p = [
            'equipment'   => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9L7 7M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1"/>',
            'projects'    => '<path d="M3 21h18M5 21V7l7-4 7 4v14M9 9h1M14 9h1M9 13h1M14 13h1M9 17h6"/>',
            'menu'        => '<path d="M4 6h16M4 12h16M4 18h16"/>',
            'code'        => '<path d="M16 18l6-6-6-6M8 6l-6 6 6 6"/>',
            'database'    => '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>',
            'warning'     => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01"/>',
            'check'       => '<path d="M20 6L9 17l-5-5"/>',
            'link'        => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
            'arrow-left'  => '<path d="M19 12H5M12 19l-7-7 7-7"/>',
            'location'    => '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>',
            'history'     => '<path d="M3 12a9 9 0 1 0 9-9 9 9 0 0 0-6.36 2.64L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l4 2"/>',
        ];
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
    }
}

$preselectedId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
$selectedEqId  = filter_input(INPUT_POST, 'equipment_id', FILTER_VALIDATE_INT) ?: $preselectedId;
$selectedPrjId = filter_input(INPUT_POST, 'project_id', FILTER_VALIDATE_INT) ?: 0;
$qtyInput      = filter_input(INPUT_POST, 'quantity', FILTER_VALIDATE_INT) ?: 1;

$flashError = '';
$flashOk    = '';
$dbErrors   = [];
$actorId    = (int)($user['id'] ?? 0);

/* ---- handle POST actions (assign or return) ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? 'assign');

    if ($action === 'return_allocation') {
        $allocId = filter_input(INPUT_POST, 'allocation_id', FILTER_VALIDATE_INT) ?: 0;
        if ($allocId <= 0) {
            $flashError = 'Invalid allocation selected to return.';
        } else {
            try {
                $pdo = db();
                $pdo->beginTransaction();

                $stmt = $pdo->prepare(
                    "SELECT ea.id, ea.equipment_id, ea.project_id, ea.quantity, ea.status,
                            e.equipment_name, p.project_name
                     FROM equipment_allocations ea
                     JOIN equipment e ON e.id = ea.equipment_id
                     JOIN projects p ON p.id = ea.project_id
                     WHERE ea.id = :id FOR UPDATE"
                );
                $stmt->execute([':id' => $allocId]);
                $alloc = $stmt->fetch();

                if (!$alloc) {
                    throw new RuntimeException('Allocation record not found.');
                }
                if ($alloc['status'] !== 'allocated') {
                    throw new RuntimeException('This allocation has already been returned.');
                }

                $upd = $pdo->prepare(
                    "UPDATE equipment_allocations
                     SET status = 'returned', returned_at = NOW()
                     WHERE id = :id AND status = 'allocated'"
                );
                $upd->execute([':id' => $allocId]);

                if (function_exists('audit_log')) {
                    audit_log(
                        $actorId ?: null,
                        'Return equipment',
                        'equipment',
                        (int)$alloc['equipment_id'],
                        "Returned {$alloc['quantity']} unit(s) of {$alloc['equipment_name']} from {$alloc['project_name']}"
                    );
                } else {
                    $aud = $pdo->prepare(
                        "INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks, ip_address)
                         VALUES (:uid, 'Return equipment', 'equipment', :rid, :rem, :ip)"
                    );
                    $aud->execute([
                        ':uid' => $actorId ?: null,
                        ':rid' => (int)$alloc['equipment_id'],
                        ':rem' => "Returned {$alloc['quantity']} unit(s) of {$alloc['equipment_name']} from {$alloc['project_name']}",
                        ':ip'  => $_SERVER['REMOTE_ADDR'] ?? null,
                    ]);
                }

                $pdo->commit();
                $selectedEqId = (int)$alloc['equipment_id'];
                $flashOk = "Returned {$alloc['quantity']} unit(s) of {$alloc['equipment_name']} from {$alloc['project_name']}.";
            } catch (Throwable $e) {
                if (db()->inTransaction()) db()->rollBack();
                $flashError = $e->getMessage();
            }
        }
    } else {
        // Assign equipment to project
        if ($selectedEqId <= 0 || $selectedPrjId <= 0 || $qtyInput <= 0) {
            $flashError = 'Please select an equipment item, a target project, and a valid quantity (at least 1).';
        } else {
            try {
                $pdo = db();
                $pdo->beginTransaction();

                $eqStmt = $pdo->prepare(
                    "SELECT id, equipment_code, equipment_name, available_quantity, total_quantity
                     FROM equipment WHERE id = :id FOR UPDATE"
                );
                $eqStmt->execute([':id' => $selectedEqId]);
                $eqRow = $eqStmt->fetch();
                if (!$eqRow) {
                    throw new RuntimeException('Selected equipment was not found.');
                }

                $prjStmt = $pdo->prepare("SELECT id, project_name, status FROM projects WHERE id = :id LIMIT 1");
                $prjStmt->execute([':id' => $selectedPrjId]);
                $prjRow = $prjStmt->fetch();
                if (!$prjRow) {
                    throw new RuntimeException('Selected project was not found.');
                }

                if ($qtyInput > (int)$eqRow['available_quantity']) {
                    throw new RuntimeException(
                        "Only " . (int)$eqRow['available_quantity'] . " unit(s) of {$eqRow['equipment_name']} are currently available."
                    );
                }

                // Trigger trg_alloc_bi checks stock and trg_alloc_ai updates available_quantity & allocated_quantity
                $ins = $pdo->prepare(
                    "INSERT INTO equipment_allocations
                        (equipment_id, project_id, request_id, quantity, status, allocated_by)
                     VALUES
                        (:eid, :pid, NULL, :qty, 'allocated', :by)"
                );
                $ins->execute([
                    ':eid' => $selectedEqId,
                    ':pid' => $selectedPrjId,
                    ':qty' => $qtyInput,
                    ':by'  => $actorId ?: null,
                ]);

                $remark = "Assigned {$qtyInput} unit(s) of {$eqRow['equipment_name']} to {$prjRow['project_name']}";
                if (function_exists('audit_log')) {
                    audit_log($actorId ?: null, 'Assign equipment', 'equipment', $selectedEqId, $remark);
                } else {
                    $aud = $pdo->prepare(
                        "INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks, ip_address)
                         VALUES (:uid, 'Assign equipment', 'equipment', :rid, :rem, :ip)"
                    );
                    $aud->execute([
                        ':uid' => $actorId ?: null,
                        ':rid' => $selectedEqId,
                        ':rem' => $remark,
                        ':ip'  => $_SERVER['REMOTE_ADDR'] ?? null,
                    ]);
                }

                $pdo->commit();
                $flashOk = $remark . '.';
                $qtyInput = 1;
            } catch (Throwable $e) {
                if (db()->inTransaction()) db()->rollBack();
                $flashError = $e->getMessage();
            }
        }
    }
}

/* ------------------------------------------------------------------
 * QUERIES (matching SQL inspector pattern)
 * ------------------------------------------------------------------ */
$Q = [
    'equipment_list' => ['tables' => ['equipment', 'categories'], 'sql' => trim(<<<'SQL'
SELECT e.id,
       e.equipment_code,
       e.equipment_name,
       e.total_quantity,
       e.available_quantity,
       e.allocated_quantity,
       e.maintenance_quantity,
       e.unavailable_quantity,
       e.availability_status,
       c.name AS category_name
FROM equipment e
LEFT JOIN categories c ON c.id = e.category_id
ORDER BY e.equipment_name ASC
SQL)],

    'projects_list' => ['tables' => ['projects', 'users'], 'sql' => trim(<<<'SQL'
SELECT p.id,
       p.project_code,
       p.project_name,
       p.location,
       p.status,
       u.full_name AS manager_name
FROM projects p
LEFT JOIN users u ON u.id = p.manager_id
WHERE p.status IN ('planned', 'ongoing', 'on_hold')
ORDER BY p.status = 'ongoing' DESC, p.project_name ASC
SQL)],

    'allocations' => ['tables' => ['equipment_allocations', 'equipment', 'projects', 'users'], 'sql' => trim(<<<'SQL'
SELECT ea.id AS allocation_id,
       ea.equipment_id,
       ea.project_id,
       ea.quantity,
       ea.status,
       ea.allocated_at,
       ea.returned_at,
       e.equipment_code,
       e.equipment_name,
       p.project_name,
       p.location,
       u.full_name AS allocated_by_name
FROM equipment_allocations ea
JOIN equipment e ON e.id = ea.equipment_id
JOIN projects p  ON p.id = ea.project_id
LEFT JOIN users u ON u.id = ea.allocated_by
ORDER BY ea.status = 'allocated' DESC, ea.allocated_at DESC
LIMIT 25
SQL)],
];

function run(string $sql): array {
    global $dbErrors;
    try { return db()->query($sql)->fetchAll(); }
    catch (Throwable $e) { $dbErrors[] = $e->getMessage(); return []; }
}
function q(string $key): array { global $Q; return run($Q[$key]['sql']); }

function sqlbtn(): string {
    return '<button class="sqlbtn" type="button" aria-expanded="false" title="Show the SQL behind this section">' . ico('code') . 'SQL</button>';
}
function sqlbox(string ...$keys): string {
    global $Q;
    $o = '<div class="sql">';
    foreach ($keys as $k) {
        $t = $Q[$k]['tables'];
        $o .= '<div class="sql-src">' . ico('database') . ' Reads ' . ($t ? implode(' ', array_map(fn($x) => '<code>' . h($x) . '</code>', $t)) : 'server info') . '</div><pre>' . h($Q[$k]['sql']) . '</pre>';
    }
    return $o . '</div>';
}

$equipmentList = q('equipment_list');
$projectsList  = q('projects_list');
$allocations   = q('allocations');

$activeEq = null;
foreach ($equipmentList as $item) {
    if ((int)$item['id'] === (int)$selectedEqId) {
        $activeEq = $item;
        break;
    }
}
if (!$activeEq && $equipmentList) {
    foreach ($equipmentList as $item) {
        if ((int)$item['available_quantity'] > 0) {
            $activeEq = $item;
            $selectedEqId = (int)$item['id'];
            break;
        }
    }
    if (!$activeEq) {
        $activeEq = $equipmentList[0];
        $selectedEqId = (int)$activeEq['id'];
    }
}

$maxAvail     = $activeEq ? max(0, (int)$activeEq['available_quantity']) : 0;
$safeQtyValue = $maxAvail > 0 ? max(1, min($maxAvail, (int)$qtyInput)) : 1;
$year         = date('Y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>Assign Equipment | ARCHION</title>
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
button,input,select{font-family:inherit}
button{cursor:pointer}
svg{display:block}
:focus-visible{outline:3px solid var(--lime-d);outline-offset:2px}
h1,h2{letter-spacing:-.03em;line-height:1.12}

::-webkit-scrollbar{width:8px;height:8px}
::-webkit-scrollbar-track{background:transparent}
::-webkit-scrollbar-thumb{background:#d1d5db;border-radius:4px}
::-webkit-scrollbar-thumb:hover{background:#9ca3af}
.side::-webkit-scrollbar-thumb{background:rgba(255,255,255,.2)}
.side::-webkit-scrollbar-thumb:hover{background:rgba(255,255,255,.3)}

.logo{display:inline-flex;align-items:center;gap:10px;font-weight:800;font-size:1.25rem;letter-spacing:-.02em;color:#fff}
.logo b{width:30px;height:30px;background:var(--lime);color:var(--forest);display:grid;place-items:center;font-size:1rem;clip-path:polygon(0 0,100% 0,100% 100%,0 100%,0 30%,35% 0)}

/* layout & sidebar (matches main sidebar design) */
.app{display:grid;grid-template-columns:268px minmax(0,1fr);min-height:100vh}
.side{position:sticky;top:0;height:100vh;height:100dvh;overflow-y:auto;background:var(--forest);color:#cfd8d2;padding:26px 16px 18px;display:flex;flex-direction:column;gap:22px;isolation:isolate}
.side .shape{position:absolute;z-index:-1;background:rgba(198,232,107,.07);transform:skewX(-35deg);right:-60px;bottom:22%;width:200px;height:90px;pointer-events:none}
.side .logo{padding:0 8px}
.nav-group h3{font-size:.72rem;font-weight:700;color:#8fa096;padding:0 12px 6px}
.nav-item{display:flex;align-items:center;gap:12px;padding:9px 12px;border-radius:8px;font-size:.88rem;font-weight:600;color:#cfd8d2;transition:all .2s}
.nav-item svg{width:18px;height:18px;flex:none}
a.nav-item:hover{background:rgba(255,255,255,.07);color:#fff;transform:translateX(2px)}
.nav-item.on{background:var(--lime);color:var(--forest);box-shadow:0 4px 12px rgba(198,232,107,.2)}
.nav-item.soon{opacity:.55;cursor:default}
.nav-item .bd{margin-left:auto;background:var(--lime);color:var(--forest);font-size:.7rem;font-weight:800;border-radius:999px;padding:1px 8px}
.nav-item.on .bd{background:var(--forest);color:var(--lime)}
.side-foot{margin-top:auto;border-top:1px solid rgba(255,255,255,.1);padding-top:16px;display:grid;gap:10px}
.who{display:flex;align-items:center;gap:10px;padding:0 4px;min-width:0}
.who strong{display:block;font-size:.86rem;color:#fff;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.who small{color:#8fa096;font-size:.74rem}
.avatar{width:38px;height:38px;border-radius:50%;background:var(--lime);color:var(--forest);display:grid;place-items:center;font-weight:800;font-size:.82rem;flex:none}
.scrim{display:none}

.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .crumb{flex:1;min-width:0;display:flex;align-items:center;gap:8px;font-size:.85rem;font-weight:600;color:var(--muted);overflow:hidden}
.topbar .crumb a{color:var(--muted);white-space:nowrap}
.topbar .crumb a:hover{color:var(--ink)}
.topbar .crumb span.sep{opacity:.5}
.topbar .crumb strong{color:var(--ink);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:700}
.iconbtn,.pillbtn{display:inline-flex;align-items:center;gap:8px;border:1px solid #dcdcd8;background:#fff;color:var(--ink);font-weight:700;font-size:.82rem;border-radius:8px;padding:9px 14px;transition:all .2s;box-shadow:var(--shadow-sm)}
.iconbtn:hover,.pillbtn:hover{background:var(--paper);box-shadow:var(--shadow-md)}
.iconbtn svg,.pillbtn svg{width:16px;height:16px}
.iconbtn{display:none;padding:9px}
.pillbtn[aria-pressed=true]{background:var(--forest);color:var(--lime);border-color:var(--forest)}

.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;background:var(--lime);color:var(--ink);font-weight:700;font-size:.85rem;padding:10px 16px;border-radius:8px;transition:all .2s;border:none}
.btn:hover{background:var(--lime-d);box-shadow:0 4px 12px rgba(198,232,107,.3)}
.btn:disabled{opacity:.5;cursor:not-allowed;box-shadow:none}
.btn svg{width:16px;height:16px}
.btn.ghost{background:transparent;color:#cfd8d2;border:1px solid rgba(255,255,255,.18);box-shadow:none}
.btn.ghost:hover{background:rgba(255,255,255,.07)}
.btn.outline{background:#fff;color:var(--ink);border:1px solid var(--line)}
.btn.outline:hover{background:var(--paper);box-shadow:var(--shadow-sm)}
.btn.small{padding:7px 12px;font-size:.78rem}

.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}
.page-head{display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:16px}
.page-head h1{font-size:clamp(1.7rem,3.2vw,2.4rem);font-weight:800}
.page-head p{color:var(--muted);font-size:.92rem;margin-top:6px}

.split{display:grid;grid-template-columns:minmax(0,1.05fr) minmax(0,1.25fr);gap:20px;align-items:start}
@media(max-width:1050px){.split{grid-template-columns:minmax(0,1fr)}}

.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-sm)}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:18px}
.card-head h2{font-size:1.1rem;font-weight:800}
.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}
.head-r{display:flex;align-items:center;gap:8px;flex:none}

.form-grid{display:grid;gap:16px}
.field{display:flex;flex-direction:column;gap:6px}
.field label{font-size:.78rem;font-weight:800;text-transform:uppercase;letter-spacing:.03em;color:var(--muted)}
.ctrl{width:100%;background:var(--paper);border:1px solid var(--line);border-radius:10px;padding:10px 12px;font-size:.9rem;font-weight:600;color:var(--ink)}
.ctrl:focus{background:#fff;border-color:var(--forest);outline:none}

.asset-badge{
    font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
    background:var(--forest);color:var(--lime);
    padding:2px 8px;border-radius:4px;font-size:.75rem;font-weight:700;letter-spacing:.02em;
}
.stock-box{
    display:grid;grid-template-columns:repeat(3,1fr);gap:10px;
    background:var(--paper);border:1px solid var(--line);border-radius:12px;padding:12px;
}
.stock-box div{display:flex;flex-direction:column;gap:2px}
.stock-box span{font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)}
.stock-box b{font-size:1.05rem;font-weight:800}
.stock-box b.ok{color:var(--ok-ink)}
.stock-box b.warn{color:var(--warn)}

.chip{display:inline-block;padding:3px 10px;border-radius:999px;font-size:.7rem;font-weight:800;background:var(--grey);color:var(--muted);white-space:nowrap}
.chip.ok{background:var(--ok-bg);color:var(--ok-ink)}
.chip.warn{background:var(--warn-bg);color:var(--warn)}
.chip.bad{background:var(--err-bg);color:var(--err)}
.chip.dark{background:var(--forest);color:var(--lime)}

.table-wrap{overflow-x:auto;border:1px solid var(--line);border-radius:12px}
table.tbl{width:100%;border-collapse:collapse;font-size:.84rem;text-align:left}
table.tbl th{background:var(--paper);padding:10px 14px;font-size:.72rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);border-bottom:1px solid var(--line)}
table.tbl td{padding:11px 14px;border-bottom:1px solid var(--line);vertical-align:middle}
table.tbl tr:last-child td{border-bottom:none}
table.tbl tr:hover td{background:var(--paper)}

.empty{color:var(--muted);font-size:.86rem;padding:22px;border:1px dashed #cfcfca;border-radius:12px;text-align:center;background:var(--paper)}
.msg{display:flex;align-items:flex-start;gap:12px;padding:14px 18px;font-size:.88rem;border-left:4px solid;border-radius:6px;box-shadow:var(--shadow-sm);background:#fff}
.msg svg{width:18px;height:18px;flex:none;margin-top:2px}
.msg.err{color:var(--err);border-color:var(--err);background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err)}
.msg.ok{color:var(--ok-ink);border-color:var(--lime-d);background:var(--ok-bg);border:1px solid var(--lime-d);border-left:4px solid var(--ok-ink)}

.sqlbtn{display:inline-flex;align-items:center;gap:6px;border:1px solid #dcdcd8;background:#fff;color:var(--muted);font-size:.72rem;font-weight:800;border-radius:6px;padding:5px 10px;transition:all .2s}
.sqlbtn svg{width:13px;height:13px}
.sqlbtn:hover,.sqlbtn[aria-expanded=true]{background:var(--forest);color:var(--lime);border-color:var(--forest)}
.sql{display:none;margin-top:16px;background:var(--forest);border-radius:10px;padding:14px;color:#dfe6e1}
.host.sql-open>.sql{display:block;animation:fadeIn .25s ease}
.sql-src{display:flex;flex-wrap:wrap;align-items:center;gap:6px;font-size:.72rem;font-weight:700;color:#8fa096;margin-bottom:8px}
.sql-src svg{width:13px;height:13px}
.sql-src code{background:rgba(198,232,107,.14);color:var(--lime);padding:1px 7px;border-radius:999px;font-weight:700}
.sql pre{font:500 .76rem/1.6 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;white-space:pre-wrap;word-break:break-word;color:#e8efe9}
.sql pre+.sql-src{margin-top:14px;padding-top:12px;border-top:1px solid rgba(255,255,255,.1)}

.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0 8px;font-weight:500}

@keyframes fadeIn{from{opacity:0;transform:translateY(-4px)}}
@media(max-width:980px){
  .app{grid-template-columns:minmax(0,1fr)}
  .side{position:fixed;z-index:60;left:0;top:0;bottom:0;width:min(290px,86vw);transform:translateX(-102%);transition:transform .25s}
  .side.open{transform:none;box-shadow:0 0 60px rgba(0,0,0,.4)}
  .scrim.on{display:block;position:fixed;inset:0;z-index:50;background:rgba(15,32,25,.55);backdrop-filter:blur(2px)}
  .iconbtn{display:inline-flex}
}
</style>
</head>
<body>
<div class="app">

<?php admin_sidebar_render($user, 'equipment.php'); ?>

<div class="main">
<header class="topbar">
    <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu" aria-expanded="false"><?= ico('menu') ?></button>
    <div class="crumb">
        <a href="equipment.php">Equipment</a>
        <span class="sep">/</span>
        <strong>Assign to Project</strong>
    </div>
    <button class="pillbtn" id="sqlAll" type="button" aria-pressed="false" title="Show the SQL behind every section"><?= ico('code') ?><span>Show SQL</span></button>
</header>

<main class="content">
    <section class="page-head">
        <div>
            <h1>Assign Equipment</h1>
            <p>Allocate available units to a project or return active site allocations.</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <?php if ($activeEq): ?>
                <a class="btn outline" href="equipment_details.php?id=<?= (int)$activeEq['id'] ?>"><?= ico('equipment') ?>Equipment Details</a>
            <?php endif; ?>
            <a class="btn outline" href="equipment.php"><?= ico('arrow-left') ?>All Equipment</a>
        </div>
    </section>

    <?php if ($dbErrors): ?>
        <div class="msg err" role="alert">
            <?= ico('warning') ?>
            <div>
                <strong>Database query warning.</strong><br>
                <small><?= h($dbErrors[0]) ?></small>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($flashError): ?>
        <div class="msg err" role="alert">
            <?= ico('warning') ?>
            <div><strong>Could not complete action:</strong> <?= h($flashError) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($flashOk): ?>
        <div class="msg ok" role="status">
            <?= ico('check') ?>
            <div><?= h($flashOk) ?></div>
        </div>
    <?php endif; ?>

    <div class="split">
        <!-- Assignment Form -->
        <section class="card host" aria-labelledby="assignFormTitle">
            <div class="card-head">
                <div>
                    <h2 id="assignFormTitle">New Project Allocation</h2>
                    <p>Quantities update automatically via <code>equipment_allocations</code> triggers</p>
                </div>
                <div class="head-r"><?= sqlbtn() ?></div>
            </div>

            <form method="post" class="form-grid" id="assignForm">
                <input type="hidden" name="action" value="assign">

                <div class="field">
                    <label for="equipmentSelect">Equipment Asset</label>
                    <select class="ctrl" id="equipmentSelect" name="equipment_id" required onchange="onEquipmentChange(this)">
                        <?php foreach ($equipmentList as $eq):
                            $eidOption = (int)$eq['id'];
                            $availOpt  = (int)$eq['available_quantity'];
                        ?>
                        <option value="<?= $eidOption ?>"
                                data-code="<?= h($eq['equipment_code'] ?: 'NO-CODE') ?>"
                                data-avail="<?= $availOpt ?>"
                                data-alloc="<?= (int)$eq['allocated_quantity'] ?>"
                                data-total="<?= (int)$eq['total_quantity'] ?>"
                                data-status="<?= h(nice($eq['availability_status'])) ?>"
                                <?= $eidOption === (int)$selectedEqId ? 'selected' : '' ?>>
                            <?= h($eq['equipment_name']) ?> (<?= h($eq['equipment_code'] ?: 'NO-CODE') ?>) — <?= $availOpt ?> avail
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="stock-box" id="stockPreview">
                    <div>
                        <span>Available</span>
                        <b class="<?= $maxAvail > 0 ? 'ok' : 'warn' ?>" id="prevAvail"><?= $maxAvail ?></b>
                    </div>
                    <div>
                        <span>Allocated</span>
                        <b id="prevAlloc"><?= $activeEq ? (int)$activeEq['allocated_quantity'] : 0 ?></b>
                    </div>
                    <div>
                        <span>Total Units</span>
                        <b id="prevTotal"><?= $activeEq ? (int)$activeEq['total_quantity'] : 0 ?></b>
                    </div>
                </div>

                <div class="field">
                    <label for="projectSelect">Target Project</label>
                    <select class="ctrl" id="projectSelect" name="project_id" required>
                        <option value="">— Select a project —</option>
                        <?php foreach ($projectsList as $prj):
                            $pidOption = (int)$prj['id'];
                        ?>
                        <option value="<?= $pidOption ?>" <?= $pidOption === (int)$selectedPrjId ? 'selected' : '' ?>>
                            <?= h($prj['project_name']) ?><?= !empty($prj['location']) ? ' (' . h($prj['location']) . ')' : '' ?> · <?= h(nice($prj['status'])) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label for="qtyInput">Quantity to Assign</label>
                    <input class="ctrl" type="number" id="qtyInput" name="quantity"
                           min="1" max="<?= max(1, $maxAvail) ?>" value="<?= $safeQtyValue ?>"
                           <?= $maxAvail <= 0 ? 'disabled' : 'required' ?>>
                </div>

                <div style="display:flex;gap:10px;flex-wrap:wrap;padding-top:4px;">
                    <button class="btn" type="submit" id="submitAssignBtn" <?= $maxAvail <= 0 ? 'disabled' : '' ?>>
                        <?= ico('link') ?>Assign to Project
                    </button>
                    <a class="btn outline" href="equipment.php">Cancel</a>
                </div>
            </form>

            <?= sqlbox('equipment_list', 'projects_list') ?>
        </section>

        <!-- Active & Recent Allocations -->
        <section class="card host" aria-labelledby="allocListTitle">
            <div class="card-head">
                <div>
                    <h2 id="allocListTitle">Allocations Log</h2>
                    <p>Active site allocations and recent returns</p>
                </div>
                <div class="head-r">
                    <span class="chip dark"><?= count($allocations) ?> recent</span>
                    <?= sqlbtn() ?>
                </div>
            </div>

            <?php if (!$allocations): ?>
                <div class="empty">No equipment allocations recorded yet.</div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="tbl">
                        <thead>
                            <tr>
                                <th>Equipment</th>
                                <th>Project</th>
                                <th>Qty</th>
                                <th>Status</th>
                                <th style="text-align:right">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($allocations as $al):
                                $isActive = ($al['status'] === 'allocated');
                            ?>
                            <tr>
                                <td>
                                    <div style="font-weight:700"><?= h($al['equipment_name']) ?></div>
                                    <code class="asset-badge" style="margin-top:3px;display:inline-block"><?= h($al['equipment_code'] ?: 'NO-CODE') ?></code>
                                </td>
                                <td>
                                    <div style="font-weight:700">
                                        <a href="project_details.php?id=<?= (int)$al['project_id'] ?>" style="text-decoration:underline;text-decoration-color:var(--line)">
                                            <?= h($al['project_name']) ?>
                                        </a>
                                    </div>
                                    <small style="color:var(--muted);display:block">
                                        <?= $isActive ? 'Assigned ' . h(ago($al['allocated_at'])) : 'Returned ' . h(ago($al['returned_at'])) ?>
                                        <?= !empty($al['allocated_by_name']) ? ' · by ' . h($al['allocated_by_name']) : '' ?>
                                    </small>
                                </td>
                                <td><strong><?= (int)$al['quantity'] ?></strong></td>
                                <td>
                                    <span class="chip <?= $isActive ? 'warn' : 'ok' ?>"><?= h(nice($al['status'])) ?></span>
                                </td>
                                <td style="text-align:right;white-space:nowrap">
                                    <?php if ($isActive): ?>
                                        <form method="post" style="display:inline" onsubmit="return confirm('Mark this allocation as returned to available stock?');">
                                            <input type="hidden" name="action" value="return_allocation">
                                            <input type="hidden" name="allocation_id" value="<?= (int)$al['allocation_id'] ?>">
                                            <button class="btn outline small" type="submit">Return</button>
                                        </form>
                                    <?php else: ?>
                                        <span style="color:var(--muted);font-size:.78rem"><?= h(dfmt($al['returned_at'])) ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?= sqlbox('allocations') ?>
        </section>
    </div>

    <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
</main>
</div>
</div>

<script>
function onEquipmentChange(selectEl) {
    const opt   = selectEl.options[selectEl.selectedIndex];
    const avail = parseInt(opt ? opt.getAttribute('data-avail') : '0', 10) || 0;
    const alloc = parseInt(opt ? opt.getAttribute('data-alloc') : '0', 10) || 0;
    const total = parseInt(opt ? opt.getAttribute('data-total') : '0', 10) || 0;

    const prevAvail = document.getElementById('prevAvail');
    const prevAlloc = document.getElementById('prevAlloc');
    const prevTotal = document.getElementById('prevTotal');
    const qtyInput  = document.getElementById('qtyInput');
    const submitBtn = document.getElementById('submitAssignBtn');

    if (prevAvail) {
        prevAvail.textContent = avail;
        prevAvail.className = avail > 0 ? 'ok' : 'warn';
    }
    if (prevAlloc) prevAlloc.textContent = alloc;
    if (prevTotal) prevTotal.textContent = total;

    if (qtyInput && submitBtn) {
        if (avail > 0) {
            qtyInput.disabled = false;
            qtyInput.required = true;
            qtyInput.max = String(avail);
            if (parseInt(qtyInput.value || '1', 10) > avail) qtyInput.value = String(avail);
            if (parseInt(qtyInput.value || '0', 10) < 1) qtyInput.value = '1';
            submitBtn.disabled = false;
        } else {
            qtyInput.value = '1';
            qtyInput.disabled = true;
            qtyInput.required = false;
            submitBtn.disabled = true;
        }
    }
}

(() => {
  const $ = s => document.querySelector(s);
  const side = $('#side'), scrim = $('#scrim'), menu = $('#menuBtn');
  if (side && scrim && menu) {
    const nav = o => { side.classList.toggle('open', o); scrim.classList.toggle('on', o); menu.setAttribute('aria-expanded', o); };
    menu.addEventListener('click', () => nav(!side.classList.contains('open')));
    scrim.addEventListener('click', () => nav(false));
    document.addEventListener('keydown', e => { if (e.key === 'Escape') nav(false); });
  }

  const sqlBtns = document.querySelectorAll('.sqlbtn');
  const allBtn  = $('#sqlAll');
  if (allBtn) {
    const allSpan = allBtn.querySelector('span');
    function syncAllBtn() {
      const total = document.querySelectorAll('.host').length;
      const open  = document.querySelectorAll('.host.sql-open').length;
      const all   = total > 0 && open === total;
      allBtn.setAttribute('aria-pressed', all ? 'true' : 'false');
      allSpan.textContent = all ? 'Hide SQL' : 'Show SQL';
    }
    sqlBtns.forEach(b => b.addEventListener('click', () => {
      const host = b.closest('.host');
      if (!host) return;
      const on = host.classList.toggle('sql-open');
      b.setAttribute('aria-expanded', on ? 'true' : 'false');
      syncAllBtn();
    }));
    allBtn.addEventListener('click', () => {
      const on = allBtn.getAttribute('aria-pressed') !== 'true';
      document.querySelectorAll('.host').forEach(h => h.classList.toggle('sql-open', on));
      sqlBtns.forEach(b => b.setAttribute('aria-expanded', on ? 'true' : 'false'));
      allBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
      allSpan.textContent = on ? 'Hide SQL' : 'Show SQL';
    });
  }
})();
</script>
</body>
</html>