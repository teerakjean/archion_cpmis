<?php
/*
 * ARCHION Staff: Materials & consumption.
 * Record materials used on assigned projects and void mistakes without editing history.
 * Stock changes are performed by database triggers; this page validates inputs, logs
 * to audit_log (when available), and keeps full history with search, filters, pagination, and CSV export.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('staff');
require_once __DIR__ . '/_sidebar.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$uid = (int)($user['id'] ?? 0);

/* ---- helpers ---- */
if (!function_exists('h')) {
    function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('rows')) {
    function rows(string $sql, array $a = []): array {
        $s = db()->prepare($sql);
        $s->execute($a);
        return $s->fetchAll();
    }
}
if (!function_exists('qty_fmt')) {
    function qty_fmt($n): string {
        $s = number_format((float)$n, 2, '.', '');
        return rtrim(rtrim($s, '0'), '.');
    }
}
if (!function_exists('dfmt')) {
    function dfmt($d): string {
        return $d ? date('M j, Y', strtotime((string)$d)) : '—';
    }
}
if (!function_exists('dtfmt')) {
    function dtfmt($ts): string {
        return $ts ? date('M j, Y g:i A', strtotime((string)$ts)) : '—';
    }
}
if (!function_exists('valid_ymd')) {
    function valid_ymd(string $d): bool {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $d);
        return $dt !== false && $dt->format('Y-m-d') === $d;
    }
}
if (!function_exists('csv_safe')) {
    function csv_safe($v): string {
        $s = (string)$v;
        if ($s !== '' && preg_match('/^[=+\-@\t\r]/', $s)) {
            return "'" . $s;
        }
        return $s;
    }
}
if (!function_exists('build_stock_url')) {
    function build_stock_url(array $base, array $overrides = []): string {
        $params = array_merge($base, $overrides);
        $params = array_filter($params, static fn($v) => $v !== null && $v !== '');
        return 'stock.php' . ($params ? '?' . http_build_query($params) : '');
    }
}
if (!function_exists('log_stock_audit')) {
    function log_stock_audit(int $actorId, string $action, int $recordId, string $remarks): void {
        try {
            if (function_exists('audit_log')) {
                audit_log($actorId ?: null, $action, 'material_consumption', $recordId, $remarks);
                return;
            }
            db()->prepare(
                'INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                $actorId ?: null,
                $action,
                'material_consumption',
                $recordId,
                $remarks,
                $_SERVER['REMOTE_ADDR'] ?? null,
            ]);
        } catch (Throwable $e) {
            error_log('[ARCHION stock audit] ' . $e->getMessage());
        }
    }
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

/* ---- resolve assigned active projects ---- */
$dbError = '';
$assignedProjects = [];
try {
    $assignedProjects = rows(
        "SELECT p.id, p.project_name, p.location, p.status
         FROM project_staff ps
         JOIN projects p ON p.id = ps.project_id
         WHERE ps.user_id = ? AND ps.status = 'active'
         ORDER BY p.project_name ASC",
        [$uid]
    );
} catch (Throwable $e) {
    $dbError = 'Could not load your assigned projects.';
    error_log('[ARCHION stock projects] ' . $e->getMessage());
}

$requestedPid = (int)($_POST['project_id'] ?? $_GET['project_id'] ?? 0);
$project = null;
foreach ($assignedProjects as $p) {
    if ((int)$p['id'] === $requestedPid) {
        $project = $p;
        break;
    }
}
if (!$project && $assignedProjects) {
    $project = $assignedProjects[0];
}
$pid = (int)($project['id'] ?? 0);

$canRecord = has_permission('consumption.record');
$canVoid   = has_permission('consumption.void');

$flash    = $_SESSION['flash'] ?? null;
$flashOld = $_SESSION['flash_old'] ?? [];
unset($_SESSION['flash'], $_SESSION['flash_old']);

/* ---- POST handlers (record / void) ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfOk = hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''));
    $action = (string)($_POST['do'] ?? '');
    $redirectUrl = build_stock_url(count($assignedProjects) > 1 && $pid ? ['project_id' => $pid] : []);

    $pdo = null;
    try {
        if (!$csrfOk) {
            throw new RuntimeException('Your session expired. Please refresh and try again.');
        }
        if (!$pid) {
            throw new RuntimeException('No active project is assigned to you.');
        }

        if ($action === 'record') {
            if (!$canRecord) {
                throw new RuntimeException('You do not have permission to record consumption.');
            }

            $matIdRaw = trim((string)($_POST['material_id'] ?? ''));
            $qtyRaw   = trim((string)($_POST['quantity'] ?? ''));
            $date     = trim((string)($_POST['date_used'] ?? ''));
            $remarks  = trim((string)($_POST['remarks'] ?? ''));

            $_SESSION['flash_old'] = [
                'material_id' => $matIdRaw,
                'quantity'    => $qtyRaw,
                'date_used'   => $date,
                'remarks'     => $remarks,
            ];

            if ($matIdRaw === '' || filter_var($matIdRaw, FILTER_VALIDATE_INT) === false || (int)$matIdRaw <= 0) {
                throw new RuntimeException('Please select a valid material.');
            }
            $matId = (int)$matIdRaw;

            if ($qtyRaw === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $qtyRaw)) {
                throw new RuntimeException('Enter a valid positive quantity (up to 2 decimal places).');
            }
            $qty = round((float)$qtyRaw, 2);
            if (!is_finite($qty) || $qty <= 0 || $qty > 99999999.99) {
                throw new RuntimeException('Enter a quantity greater than zero and within stock limits.');
            }

            if (!valid_ymd($date) || $date > date('Y-m-d')) {
                throw new RuntimeException('Enter a valid date (YYYY-MM-DD) that is not in the future.');
            }
            if (mb_strlen($remarks) > 255) {
                throw new RuntimeException('Remarks must be 255 characters or fewer.');
            }

            $pdo = db();
            $pdo->beginTransaction();

            $mStmt = $pdo->prepare(
                'SELECT id, material_name, unit, stock_quantity, reorder_level
                 FROM materials WHERE id = ? FOR UPDATE'
            );
            $mStmt->execute([$matId]);
            $mat = $mStmt->fetch();
            if (!$mat) {
                throw new RuntimeException('The selected material could not be found.');
            }

            $avail = round((float)$mat['stock_quantity'], 2);
            if ($qty > $avail) {
                throw new RuntimeException(
                    "Insufficient stock for {$mat['material_name']}. Only " . qty_fmt($avail) . " {$mat['unit']} available."
                );
            }

            $ins = $pdo->prepare(
                'INSERT INTO material_consumption (project_id, material_id, quantity_used, date_used, remarks, recorded_by)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([$pid, $matId, $qty, $date, $remarks !== '' ? $remarks : null, $uid]);
            $newId = (int)$pdo->lastInsertId();

            /* Re-read post-trigger stock quantity */
            $balStmt = $pdo->prepare('SELECT stock_quantity FROM materials WHERE id = ?');
            $balStmt->execute([$matId]);
            $newBalance = round((float)$balStmt->fetchColumn(), 2);
            $reorderLvl = round((float)($mat['reorder_level'] ?? 0), 2);

            log_stock_audit(
                $uid,
                'Record consumption',
                $newId,
                'Recorded ' . qty_fmt($qty) . " {$mat['unit']} of {$mat['material_name']} on {$project['project_name']}"
            );

            $pdo->commit();
            unset($_SESSION['flash_old']);

            $msg = 'Recorded ' . qty_fmt($qty) . " {$mat['unit']} of {$mat['material_name']}. Remaining stock: " . qty_fmt($newBalance) . " {$mat['unit']}.";
            $tone = 'ok';
            if ($newBalance <= 0) {
                $msg .= ' This item is now out of stock.';
                $tone = 'warn';
            } elseif ($newBalance <= $reorderLvl) {
                $msg .= ' Stock is now at or below the reorder level (' . qty_fmt($reorderLvl) . ').';
                $tone = 'warn';
            }
            $_SESSION['flash'] = [$tone, $msg];

        } elseif ($action === 'void') {
            if (!$canVoid) {
                throw new RuntimeException('You do not have permission to void consumption records.');
            }

            $cidRaw = trim((string)($_POST['id'] ?? ''));
            $reason = trim((string)($_POST['reason'] ?? ''));

            if ($cidRaw === '' || filter_var($cidRaw, FILTER_VALIDATE_INT) === false || (int)$cidRaw <= 0) {
                throw new RuntimeException('Invalid consumption record selected.');
            }
            $cid = (int)$cidRaw;

            if ($reason === '') {
                throw new RuntimeException('Please give a reason for voiding this record.');
            }
            if (mb_strlen($reason) > 255) {
                throw new RuntimeException('Void reason must be 255 characters or fewer.');
            }

            $pdo = db();
            $pdo->beginTransaction();

            $sel = $pdo->prepare(
                'SELECT c.id, c.project_id, c.material_id, c.quantity_used, c.status, c.recorded_by,
                        m.material_name, m.unit
                 FROM material_consumption c
                 JOIN materials m ON m.id = c.material_id
                 WHERE c.id = ? FOR UPDATE'
            );
            $sel->execute([$cid]);
            $rec = $sel->fetch();

            if (!$rec) {
                throw new RuntimeException('That consumption record was not found.');
            }
            if ((int)$rec['project_id'] !== $pid) {
                throw new RuntimeException('That record does not belong to the selected project.');
            }
            if ((int)$rec['recorded_by'] !== $uid) {
                throw new RuntimeException('You can only void records that you entered.');
            }
            if ($rec['status'] !== 'recorded') {
                throw new RuntimeException('That record has already been voided.');
            }

            $upd = $pdo->prepare(
                "UPDATE material_consumption
                 SET status = 'voided', voided_by = ?, voided_at = NOW(), void_reason = ?
                 WHERE id = ? AND project_id = ? AND recorded_by = ? AND status = 'recorded'"
            );
            $upd->execute([$uid, $reason, $cid, $pid, $uid]);

            if (!$upd->rowCount()) {
                throw new RuntimeException('That record could not be voided.');
            }

            log_stock_audit(
                $uid,
                'Void consumption',
                $cid,
                'Voided ' . qty_fmt($rec['quantity_used']) . " {$rec['unit']} of {$rec['material_name']} on {$project['project_name']}. Reason: {$reason}"
            );

            $pdo->commit();
            $_SESSION['flash'] = [
                'ok',
                'Voided ' . qty_fmt($rec['quantity_used']) . " {$rec['unit']} of {$rec['material_name']}. Stock was automatically returned.",
            ];
        } else {
            throw new RuntimeException('Unknown action requested.');
        }
    } catch (PDOException $e) {
        if ($pdo && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $sqlState = $e->errorInfo[0] ?? (string)$e->getCode();
        $msg = ($sqlState === '45000' && !empty($e->errorInfo[2]))
            ? (string)$e->errorInfo[2]
            : 'Could not save your changes. Please try again.';
        $_SESSION['flash'] = ['err', $msg];
        error_log('[ARCHION stock] ' . $e->getMessage());
    } catch (RuntimeException $e) {
        if ($pdo && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['flash'] = ['err', $e->getMessage()];
    }

    header('Location: ' . $redirectUrl);
    exit;
}

/* ---- history filter parameters ---- */
$hQuery  = trim((string)($_GET['h_q'] ?? ''));
$hStatus = (string)($_GET['h_status'] ?? 'all');
if (!in_array($hStatus, ['all', 'recorded', 'voided'], true)) {
    $hStatus = 'all';
}
$hFrom = trim((string)($_GET['h_from'] ?? ''));
if ($hFrom !== '' && !valid_ymd($hFrom)) $hFrom = '';
$hTo = trim((string)($_GET['h_to'] ?? ''));
if ($hTo !== '' && !valid_ymd($hTo)) $hTo = '';
if ($hFrom !== '' && $hTo !== '' && $hFrom > $hTo) {
    [$hFrom, $hTo] = [$hTo, $hFrom];
}
$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;

$baseParams = array_filter([
    'project_id' => count($assignedProjects) > 1 && $pid ? $pid : null,
    'h_q'        => $hQuery !== '' ? $hQuery : null,
    'h_status'   => $hStatus !== 'all' ? $hStatus : null,
    'h_from'     => $hFrom !== '' ? $hFrom : null,
    'h_to'       => $hTo !== '' ? $hTo : null,
], static fn($v) => $v !== null);

/* ---- build history WHERE clause ---- */
$whereParts = ['c.project_id = ?'];
$whereArgs  = [$pid];
if ($hStatus !== 'all') {
    $whereParts[] = 'c.status = ?';
    $whereArgs[]  = $hStatus;
}
if ($hFrom !== '') {
    $whereParts[] = 'c.date_used >= ?';
    $whereArgs[]  = $hFrom;
}
if ($hTo !== '') {
    $whereParts[] = 'c.date_used <= ?';
    $whereArgs[]  = $hTo;
}
if ($hQuery !== '') {
    $like = '%' . $hQuery . '%';
    $whereParts[] = "(m.material_name LIKE ? OR COALESCE(c.remarks, '') LIKE ? OR COALESCE(c.void_reason, '') LIKE ? OR COALESCE(u.full_name, '') LIKE ?)";
    array_push($whereArgs, $like, $like, $like, $like);
}
$whereSql = implode(' AND ', $whereParts);

/* ---- CSV export ---- */
if (($_GET['export'] ?? '') === 'csv' && $pid) {
    try {
        $exportRows = rows(
            "SELECT c.id, c.date_used, m.material_name, c.quantity_used, m.unit, c.status,
                    c.remarks, u.full_name AS recorded_by_name,
                    vu.full_name AS voided_by_name, c.voided_at, c.void_reason
             FROM material_consumption c
             JOIN materials m ON m.id = c.material_id
             LEFT JOIN users u  ON u.id  = c.recorded_by
             LEFT JOIN users vu ON vu.id = c.voided_by
             WHERE {$whereSql}
             ORDER BY c.date_used DESC, c.id DESC
             LIMIT 2000",
            $whereArgs
        );
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $slug = preg_replace('/[^a-zA-Z0-9_-]+/', '_', (string)$project['project_name']);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="consumption_' . trim($slug, '_') . '_' . date('Ymd') . '.csv"');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['ID', 'Date Used', 'Material', 'Quantity', 'Unit', 'Status', 'Remarks', 'Recorded By', 'Voided By', 'Voided At', 'Void Reason'], ',', '"', '');
        foreach ($exportRows as $r) {
            fputcsv($out, [
                (int)$r['id'],
                csv_safe($r['date_used']),
                csv_safe($r['material_name']),
                qty_fmt($r['quantity_used']),
                csv_safe($r['unit']),
                csv_safe($r['status']),
                csv_safe($r['remarks'] ?? ''),
                csv_safe($r['recorded_by_name'] ?? ''),
                csv_safe($r['voided_by_name'] ?? ''),
                csv_safe($r['voided_at'] ?? ''),
                csv_safe($r['void_reason'] ?? ''),
            ], ',', '"', '');
        }
        fclose($out);
        exit;
    } catch (Throwable $e) {
        error_log('[ARCHION stock csv] ' . $e->getMessage());
        $_SESSION['flash'] = ['err', 'Could not export CSV right now. Please try again.'];
        header('Location: ' . build_stock_url($baseParams));
        exit;
    }
}

/* ---- load materials, KPIs, and paginated history ---- */
$materials    = [];
$history      = [];
$historyTotal = 0;
$totalPages   = 1;
$stats        = ['total_recorded' => 0, 'total_voided' => 0, 'month_recorded' => 0];

try {
    $materials = rows(
        'SELECT m.id, m.material_code, m.material_name, m.unit, m.stock_quantity,
                m.reorder_level, m.unit_cost, c.name AS category_name
         FROM materials m
         LEFT JOIN categories c ON c.id = m.category_id
         ORDER BY m.material_name ASC'
    );
} catch (Throwable $e) {
    $dbError = $dbError ?: 'Could not load materials inventory.';
    error_log('[ARCHION stock materials] ' . $e->getMessage());
}

if ($pid) {
    try {
        $monthStart = date('Y-m-01');
        $monthEnd   = date('Y-m-t');
        $statsRow = rows(
            "SELECT
                COALESCE(SUM(status = 'recorded'), 0) AS total_recorded,
                COALESCE(SUM(status = 'voided'), 0)   AS total_voided,
                COALESCE(SUM(status = 'recorded' AND date_used BETWEEN ? AND ?), 0) AS month_recorded
             FROM material_consumption
             WHERE project_id = ?",
            [$monthStart, $monthEnd, $pid]
        )[0] ?? null;
        if ($statsRow) {
            $stats = [
                'total_recorded' => (int)$statsRow['total_recorded'],
                'total_voided'   => (int)$statsRow['total_voided'],
                'month_recorded' => (int)$statsRow['month_recorded'],
            ];
        }

        $cntRow = rows(
            "SELECT COUNT(*) AS n
             FROM material_consumption c
             JOIN materials m ON m.id = c.material_id
             LEFT JOIN users u ON u.id = c.recorded_by
             WHERE {$whereSql}",
            $whereArgs
        )[0] ?? ['n' => 0];
        $historyTotal = (int)$cntRow['n'];
        $totalPages   = max(1, (int)ceil($historyTotal / $perPage));
        $page         = min($page, $totalPages);
        $offset       = ($page - 1) * $perPage;

        $history = rows(
            "SELECT c.*,
                    m.material_name,
                    m.unit,
                    u.full_name  AS recorded_by_name,
                    vu.full_name AS voided_by_name
             FROM material_consumption c
             JOIN materials m ON m.id = c.material_id
             LEFT JOIN users u  ON u.id  = c.recorded_by
             LEFT JOIN users vu ON vu.id = c.voided_by
             WHERE {$whereSql}
             ORDER BY c.date_used DESC, c.id DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $whereArgs
        );
    } catch (Throwable $e) {
        $dbError = $dbError ?: 'Could not load consumption history.';
        error_log('[ARCHION stock history] ' . $e->getMessage());
    }
}

/* ---- stock KPI counts ---- */
$matTotal   = count($materials);
$matLow     = 0;
$matOut     = 0;
$matHealthy = 0;
foreach ($materials as $m) {
    $s = round((float)$m['stock_quantity'], 2);
    $r = round((float)($m['reorder_level'] ?? 0), 2);
    if ($s <= 0) {
        $matOut++;
    } elseif ($s <= $r) {
        $matLow++;
    } else {
        $matHealthy++;
    }
}

/* ---- sidebar badge counts (matches dashboard.php if helper is absent) ---- */
$cnt = ['progress' => 0, 'materials' => 0, 'equipment' => 0, 'expenses' => 0];
if (function_exists('staff_sidebar_counts')) {
    $cnt = staff_sidebar_counts($uid);
} else {
    try {
        foreach ([
            'progress'  => ['progress_reports',   'submitted_by'],
            'materials' => ['material_requests',  'requested_by'],
            'equipment' => ['equipment_requests', 'requested_by'],
            'expenses'  => ['expenses',           'submitted_by'],
        ] as $key => [$table, $byCol]) {
            $cnt[$key] = (int)(rows("SELECT COUNT(*) AS n FROM {$table} WHERE {$byCol} = ? AND status = 'pending'", [$uid])[0]['n'] ?? 0);
        }
    } catch (Throwable $e) {
        error_log('[ARCHION stock sidebar counts] ' . $e->getMessage());
    }
}

/* ---- form defaults (preserving old input on validation failure) ---- */
$oldMatId   = (string)($flashOld['material_id'] ?? ($_GET['material_id'] ?? ''));
$oldQty     = (string)($flashOld['quantity'] ?? '');
$oldDate    = (string)($flashOld['date_used'] ?? date('Y-m-d'));
$oldRemarks = (string)($flashOld['remarks'] ?? '');

$hasVoidActionColumn = false;
if ($canVoid) {
    foreach ($history as $c) {
        if ($c['status'] === 'recorded' && (int)$c['recorded_by'] === $uid) {
            $hasVoidActionColumn = true;
            break;
        }
    }
}

$hasActiveFilters = ($hQuery !== '' || $hStatus !== 'all' || $hFrom !== '' || $hTo !== '');
$showingFrom = $historyTotal > 0 ? (($page - 1) * $perPage) + 1 : 0;
$showingTo   = min($historyTotal, $page * $perPage);
$formAction  = build_stock_url(count($assignedProjects) > 1 && $pid ? ['project_id' => $pid] : []);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Materials &amp; consumption | ARCHION</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root{
  --lime:#C6E86B;--lime-d:#B3D84F;--forest:#0F2019;--ink:#111;
  --paper:#F6F6F4;--muted:#5d6560;--line:#e6e6e2;--grey:#EDEDEC;
  --err:#8a2a22;--err-bg:#fdf2f1;--err-border:#f3c3bf;
  --warn:#8a5a00;--warn-bg:#fdf0d5;--warn-border:#f4dfa7;
  --ok-bg:#e6f1d2;--ok-ink:#2c4a14;
  --shadow-sm:0 2px 8px rgba(0,0,0,.03);
  --shadow-md:0 6px 20px rgba(0,0,0,.06);
  --shadow-lg:0 16px 40px rgba(15,32,25,.18);
}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:'Manrope',system-ui,sans-serif;color:var(--ink);background:var(--paper);line-height:1.5;overflow-x:hidden}
a{text-decoration:none;color:inherit}
button,input,select,textarea{font-family:inherit}
svg{display:block}
:focus-visible{outline:3px solid var(--lime-d);outline-offset:2px}
<?= admin_sidebar_css() ?>

.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .grow{flex:1;min-width:0;font-size:.86rem;font-weight:600;color:var(--muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.pillbtn{display:inline-flex;align-items:center;gap:7px;border:1px solid #dcdcd8;background:#fff;color:var(--ink);font-weight:700;font-size:.8rem;border-radius:8px;padding:8px 13px;cursor:pointer;box-shadow:var(--shadow-sm);transition:all .15s;white-space:nowrap}
.pillbtn:hover{background:var(--paper);box-shadow:var(--shadow-md)}
.pillbtn svg{width:15px;height:15px}

.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1360px}
.page-head{display:flex;justify-content:space-between;align-items:flex-end;gap:16px;flex-wrap:wrap}
h1{font-size:clamp(1.65rem,3vw,2.2rem);letter-spacing:-.03em;line-height:1.15;font-weight:800}
h2{font-size:1.08rem;letter-spacing:-.02em;font-weight:800}
.muted{color:var(--muted);font-size:.86rem}
.proj-switch{display:flex;align-items:center;gap:8px}
.proj-switch label{font-size:.76rem;font-weight:800;text-transform:uppercase;letter-spacing:.03em;color:var(--muted)}
.proj-switch select{font-size:.86rem;font-weight:700;padding:8px 12px;border:1px solid #dcdcd8;border-radius:8px;background:#fff;color:var(--ink);width:auto}

/* KPIs */
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,190px),1fr));gap:14px}
.kpi{background:#fff;border:1px solid var(--line);border-radius:16px;padding:18px 20px;display:flex;flex-direction:column;gap:4px;box-shadow:var(--shadow-sm)}
.kpi .lbl{font-size:.74rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)}
.kpi .val{font-size:clamp(1.7rem,3vw,2.2rem);font-weight:800;letter-spacing:-.03em;line-height:1.1}
.kpi .val.ok{color:var(--ok-ink)}
.kpi .val.warn{color:var(--warn)}
.kpi .val.bad{color:var(--err)}
.kpi .foot{font-size:.76rem;color:var(--muted)}

/* Cards */
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;min-width:0;box-shadow:var(--shadow-sm)}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:14px}
.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}

/* Flash / notices */
.msg{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;padding:13px 16px;border-radius:8px;font-size:.88rem;border:1px solid;border-left:4px solid;box-shadow:var(--shadow-sm)}
.msg.ok{background:var(--ok-bg);border-color:var(--lime-d);border-left-color:#6f9a1f;color:var(--ok-ink)}
.msg.warn{background:var(--warn-bg);border-color:var(--warn-border);border-left-color:var(--warn);color:var(--warn)}
.msg.err{background:var(--err-bg);border-color:var(--err-border);border-left-color:var(--err);color:var(--err)}
.msg-close{background:none;border:0;color:inherit;font-size:1.1rem;line-height:1;cursor:pointer;opacity:.7;padding:0 4px}
.msg-close:hover{opacity:1}

/* Forms */
form.f{display:grid;grid-template-columns:minmax(220px,1.6fr) minmax(130px,.9fr) minmax(150px,1fr) minmax(180px,1.3fr) auto;gap:12px;align-items:end}
@media(max-width:960px){form.f{grid-template-columns:repeat(auto-fit,minmax(170px,1fr))}}
label.field{display:grid;gap:5px;font-size:.75rem;font-weight:800;text-transform:uppercase;letter-spacing:.03em;color:var(--muted)}
input,select,textarea{font:inherit;font-size:.9rem;font-weight:500;padding:10px 12px;border:1px solid #dcdcd8;border-radius:8px;background:#fff;color:var(--ink);width:100%}
input:focus,select:focus,textarea:focus{border-color:var(--forest);outline:none}
textarea{resize:vertical;min-height:86px}

.preview-bar{margin-top:14px;display:flex;flex-wrap:wrap;align-items:center;gap:10px 22px;padding:12px 14px;background:var(--paper);border:1px solid var(--line);border-radius:10px;font-size:.82rem}
.preview-bar span{color:var(--muted);font-weight:600}
.preview-bar b{color:var(--ink);font-weight:800}
.preview-bar b.ok{color:var(--ok-ink)}
.preview-bar b.warn{color:var(--warn)}
.preview-bar b.bad{color:var(--err)}
.preview-warn{margin-top:10px;display:none;padding:9px 12px;border-radius:8px;font-size:.82rem;font-weight:600;border:1px solid}
.preview-warn.show{display:block}
.preview-warn.warn{background:var(--warn-bg);border-color:var(--warn-border);color:var(--warn)}
.preview-warn.bad{background:var(--err-bg);border-color:var(--err-border);color:var(--err)}

/* Buttons */
.btn{display:inline-flex;align-items:center;justify-content:center;gap:7px;background:var(--lime);border:0;color:var(--ink);font-family:inherit;font-weight:800;font-size:.85rem;padding:11px 18px;border-radius:8px;cursor:pointer;transition:all .15s;white-space:nowrap}
.btn:hover{background:var(--lime-d);box-shadow:0 4px 12px rgba(198,232,107,.3)}
.btn:disabled{opacity:.5;cursor:not-allowed;box-shadow:none}
.btn.sm{padding:6px 11px;font-size:.76rem;background:#fff;border:1px solid #dcdcd8;font-weight:700}
.btn.sm:hover{background:var(--paper);box-shadow:none}
.btn.danger{background:var(--err);color:#fff}
.btn.danger:hover{background:#73221b;box-shadow:none}
.btn.danger-outline{background:#fff;color:var(--err);border:1px solid var(--err-border)}
.btn.danger-outline:hover{background:var(--err-bg)}
.cell-actions{display:flex;gap:6px;flex-wrap:wrap;align-items:center}

/* Controls & Tabs */
.controls{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin-bottom:14px;padding:10px 12px;background:var(--paper);border:1px solid var(--line);border-radius:12px}
.controls-group{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.controls input[type="search"],.controls input[type="text"],.controls input[type="date"],.controls select{padding:7px 10px;font-size:.82rem;border-radius:7px;width:auto;min-width:130px}
.controls input[type="search"]{min-width:210px;flex:1}
.tabs{display:inline-flex;flex-wrap:wrap;background:#fff;padding:3px;border-radius:8px;border:1px solid var(--line)}
.tab-btn{padding:5px 11px;font-size:.76rem;font-weight:700;border-radius:6px;border:0;background:transparent;color:var(--muted);cursor:pointer;white-space:nowrap}
.tab-btn.active{background:var(--forest);color:var(--lime)}

/* Tables */
.table-wrap{width:100%;overflow-x:auto;border:1px solid var(--line);border-radius:12px}
table{width:100%;border-collapse:collapse;font-size:.84rem;min-width:600px}
thead th{text-align:left;padding:11px 12px;background:var(--paper);border-bottom:1px solid var(--line);font-size:.72rem;font-weight:800;text-transform:uppercase;letter-spacing:.03em;color:var(--muted);white-space:nowrap}
tbody td{text-align:left;padding:11px 12px;border-bottom:1px solid var(--line);vertical-align:top}
tbody tr:last-child td{border-bottom:none}
tbody tr:hover td{background:#fafaf8}
.num{font-variant-numeric:tabular-nums;white-space:nowrap}
.sub{display:block;font-size:.75rem;color:var(--muted);margin-top:2px;line-height:1.35}
.stock-meter{height:6px;background:var(--grey);border-radius:999px;overflow:hidden;margin-top:5px;max-width:110px}
.stock-meter span{display:block;height:100%;border-radius:999px}
.stock-meter span.ok{background:var(--lime-d)}
.stock-meter span.warn{background:var(--warn)}
.stock-meter span.bad{background:var(--err)}

.pill{display:inline-block;font-size:.72rem;font-weight:800;border-radius:999px;padding:2px 10px;background:var(--ok-bg);color:var(--ok-ink);white-space:nowrap}
.pill.warn{background:var(--warn-bg);color:var(--warn)}
.pill.bad{background:var(--err-bg);color:var(--err)}
.pill.dark{background:var(--forest);color:var(--lime)}
.row-voided td{opacity:.72}
.row-voided .mat-name{text-decoration:line-through}
.empty{text-align:center;color:var(--muted);padding:24px 16px;font-size:.86rem}

/* Pagination */
.pager{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-top:14px;font-size:.8rem;color:var(--muted)}
.pager-btns{display:flex;gap:6px;align-items:center;flex-wrap:wrap}
.pager-btns a,.pager-btns span{display:inline-flex;align-items:center;justify-content:center;min-width:34px;height:32px;padding:0 10px;border-radius:7px;border:1px solid #dcdcd8;background:#fff;font-weight:700;font-size:.78rem;color:var(--ink)}
.pager-btns span.cur{background:var(--forest);color:var(--lime);border-color:var(--forest)}
.pager-btns span.dis{opacity:.45;cursor:default}
.pager-btns a:hover{background:var(--paper)}

/* Modal */
.modal-backdrop{display:none;position:fixed;inset:0;z-index:100;background:rgba(15,32,25,.55);backdrop-filter:blur(2px);align-items:center;justify-content:center;padding:16px}
.modal-backdrop.open{display:flex}
.modal{width:100%;max-width:460px;background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-lg);display:grid;gap:14px}
.modal-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px}
.modal h3{font-size:1.1rem;font-weight:800;letter-spacing:-.02em}
.modal-close{background:none;border:0;color:var(--muted);font-size:1.3rem;line-height:1;cursor:pointer;padding:2px 6px;border-radius:6px}
.modal-close:hover{background:var(--paper);color:var(--ink)}
.modal-summary{background:var(--paper);border:1px solid var(--line);border-radius:10px;padding:12px 14px;display:grid;gap:4px;font-size:.84rem}
.modal-summary strong{font-size:.92rem;font-weight:800}
.modal-note{font-size:.8rem;color:var(--muted)}
.modal-actions{display:flex;justify-content:flex-end;gap:10px;flex-wrap:wrap}

@media(max-width:640px){
  .controls{flex-direction:column;align-items:stretch}
  .controls-group{width:100%}
  .controls input[type="search"],.controls input[type="date"],.controls select{width:100%;min-width:0}
  .topbar .pillbtn span{display:none}
}
@media print{
  .side,.topbar,.scrim,.no-print,.modal-backdrop{display:none !important}
  .app{display:block}
  .content{max-width:none;padding:0}
  .card{box-shadow:none;break-inside:avoid}
  .table-wrap{overflow:visible}
}
</style>
</head>
<body>
<div class="app">
<?php staff_sidebar_render($user, $cnt); ?>
<div class="main">
<header class="topbar">
    <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu"><?= admin_sidebar_ico('menu') ?></button>
    <div class="grow">Materials &amp; consumption · <?= h(date('l, F j, Y')) ?></div>
    <?php if ($pid): ?>
        <a class="pillbtn no-print" href="<?= h(build_stock_url($baseParams, ['export' => 'csv'])) ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
            <span>Export CSV</span>
        </a>
    <?php endif; ?>
    <button class="pillbtn no-print" type="button" onclick="window.print()">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
        <span>Print</span>
    </button>
</header>

<main class="content">
    <section class="page-head">
        <div>
            <h1>Materials &amp; consumption</h1>
            <p class="muted">
                <?php if ($project): ?>
                    <?= h($project['project_name']) ?><?= $project['location'] ? ' · ' . h($project['location']) : '' ?> · Warehouse stock deducts automatically when consumption is recorded.
                <?php else: ?>
                    Monitor warehouse stock levels and record materials used on site.
                <?php endif; ?>
            </p>
        </div>
        <?php if (count($assignedProjects) > 1): ?>
            <form method="get" action="stock.php" class="proj-switch no-print">
                <label for="projectSwitch">Project</label>
                <select id="projectSwitch" name="project_id" onchange="this.form.submit()">
                    <?php foreach ($assignedProjects as $p): ?>
                        <option value="<?= (int)$p['id'] ?>" <?= (int)$p['id'] === $pid ? 'selected' : '' ?>><?= h($p['project_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        <?php endif; ?>
    </section>

    <?php if ($flash): [$fTone, $fMsg] = $flash; ?>
        <div class="msg <?= h(in_array($fTone, ['ok', 'warn', 'err'], true) ? $fTone : 'ok') ?>" role="status">
            <div><?= h($fMsg) ?></div>
            <button type="button" class="msg-close" aria-label="Dismiss message">&times;</button>
        </div>
    <?php endif; ?>

    <?php if ($dbError !== ''): ?>
        <div class="msg err" role="alert"><div><?= h($dbError) ?></div></div>
    <?php endif; ?>

    <?php if (!$project && $dbError === ''): ?>
        <div class="msg warn" role="alert">
            <div><strong>No active project is assigned to you yet.</strong> You can still check warehouse stock below, but ask your Project Manager to assign you to a project before recording consumption.</div>
        </div>
    <?php endif; ?>

    <!-- KPI summary -->
    <section class="kpis" aria-label="Stock summary">
        <div class="kpi">
            <div class="lbl">Catalogued materials</div>
            <div class="val"><?= (int)$matTotal ?></div>
            <div class="foot"><?= (int)$matHealthy ?> at healthy levels</div>
        </div>
        <div class="kpi">
            <div class="lbl">Low stock</div>
            <div class="val <?= $matLow > 0 ? 'warn' : 'ok' ?>"><?= (int)$matLow ?></div>
            <div class="foot">At or below reorder level</div>
        </div>
        <div class="kpi">
            <div class="lbl">Out of stock</div>
            <div class="val <?= $matOut > 0 ? 'bad' : 'ok' ?>"><?= (int)$matOut ?></div>
            <div class="foot">Send a material request to replenish</div>
        </div>
        <div class="kpi">
            <div class="lbl">Recorded this month</div>
            <div class="val"><?= (int)$stats['month_recorded'] ?></div>
            <div class="foot"><?= (int)$stats['total_recorded'] ?> active · <?= (int)$stats['total_voided'] ?> voided</div>
        </div>
    </section>

    <!-- Record consumption form -->
    <section class="card no-print" id="recordCard">
        <div class="card-head">
            <div>
                <h2>Record consumption</h2>
                <p>Enter materials used on your project. Stock and ledger entries update automatically.</p>
            </div>
            <a class="btn sm" href="materials.php?action=new">Request materials</a>
        </div>

        <?php if (!$pid): ?>
            <p class="empty">Assigning an active project enables consumption recording.</p>
        <?php elseif (!$canRecord): ?>
            <p class="empty">Your account does not have permission to record consumption entries.</p>
        <?php elseif (!$materials): ?>
            <p class="empty">No materials are registered in the warehouse catalogue yet.</p>
        <?php else: ?>
            <form method="post" action="<?= h($formAction) ?>" class="f" id="recordForm" novalidate>
                <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                <input type="hidden" name="do" value="record">
                <input type="hidden" name="project_id" value="<?= (int)$pid ?>">

                <label class="field">
                    Material
                    <select name="material_id" id="matSelect" required>
                        <option value="">Select a material…</option>
                        <?php foreach ($materials as $m):
                            $stk = round((float)$m['stock_quantity'], 2);
                            $reo = round((float)($m['reorder_level'] ?? 0), 2);
                            $sel = ((string)$m['id'] === $oldMatId) ? 'selected' : '';
                            $statusTag = $stk <= 0 ? ' — OUT OF STOCK' : ($stk <= $reo ? ' — LOW' : '');
                        ?>
                            <option
                                value="<?= (int)$m['id'] ?>"
                                data-name="<?= h($m['material_name']) ?>"
                                data-code="<?= h($m['material_code'] ?? '') ?>"
                                data-unit="<?= h($m['unit']) ?>"
                                data-stock="<?= h(number_format($stk, 2, '.', '')) ?>"
                                data-reorder="<?= h(number_format($reo, 2, '.', '')) ?>"
                                <?= $sel ?>
                            ><?= h($m['material_name']) ?> (<?= h(qty_fmt($stk)) ?> <?= h($m['unit']) ?> available<?= h($statusTag) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label class="field">
                    Quantity used
                    <input
                        type="number"
                        name="quantity"
                        id="qtyInput"
                        step="0.01"
                        min="0.01"
                        max="99999999.99"
                        inputmode="decimal"
                        placeholder="0.00"
                        value="<?= h($oldQty) ?>"
                        required
                    >
                </label>

                <label class="field">
                    Date used
                    <input
                        type="date"
                        name="date_used"
                        id="dateInput"
                        max="<?= h(date('Y-m-d')) ?>"
                        value="<?= h($oldDate) ?>"
                        required
                    >
                </label>

                <label class="field">
                    Remarks <span style="font-weight:500;text-transform:none">(optional)</span>
                    <input
                        type="text"
                        name="remarks"
                        id="remarksInput"
                        maxlength="255"
                        placeholder="e.g. Level 6 slab pour"
                        value="<?= h($oldRemarks) ?>"
                    >
                </label>

                <button type="submit" class="btn" id="recordSubmit">Record usage</button>
            </form>

            <div class="preview-bar" id="previewBar" hidden>
                <div><span>Current stock:</span> <b id="pvCur">—</b></div>
                <div><span>Deducting:</span> <b id="pvUse">—</b></div>
                <div><span>Remaining:</span> <b id="pvRem">—</b></div>
                <div><span>Reorder level:</span> <b id="pvReo">—</b></div>
            </div>
            <div class="preview-warn" id="previewWarn" role="alert"></div>
        <?php endif; ?>
    </section>

    <!-- Current warehouse inventory -->
    <section class="card">
        <div class="card-head">
            <div>
                <h2>Warehouse stock levels</h2>
                <p>Live inventory balances across all catalogued materials</p>
            </div>
        </div>

        <?php if (!$materials): ?>
            <p class="empty">No materials found in the warehouse catalogue.</p>
        <?php else: ?>
            <div class="controls no-print">
                <div class="controls-group" style="flex:1">
                    <input type="search" id="invSearch" placeholder="Search material, code, category, or unit…" aria-label="Search warehouse materials">
                </div>
                <div class="controls-group">
                    <div class="tabs" role="tablist" aria-label="Filter stock status">
                        <button type="button" class="tab-btn active" data-filter="all">All (<?= (int)$matTotal ?>)</button>
                        <button type="button" class="tab-btn" data-filter="healthy">Healthy (<?= (int)$matHealthy ?>)</button>
                        <button type="button" class="tab-btn" data-filter="low">Low (<?= (int)$matLow ?>)</button>
                        <button type="button" class="tab-btn" data-filter="out">Out (<?= (int)$matOut ?>)</button>
                    </div>
                </div>
            </div>

            <div class="table-wrap">
                <table id="invTable">
                    <thead>
                        <tr>
                            <th>Material</th>
                            <th>Category</th>
                            <th>In stock</th>
                            <th>Reorder level</th>
                            <th>Status</th>
                            <th class="no-print">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($materials as $m):
                        $stk = round((float)$m['stock_quantity'], 2);
                        $reo = round((float)($m['reorder_level'] ?? 0), 2);
                        if ($stk <= 0) {
                            $stKey = 'out'; $stCls = 'bad'; $stLbl = 'Out of stock'; $meterPct = 0;
                        } elseif ($stk <= $reo) {
                            $stKey = 'low'; $stCls = 'warn'; $stLbl = 'Low stock';
                            $meterPct = $reo > 0 ? max(4, min(100, ($stk / ($reo * 2)) * 100)) : 25;
                        } else {
                            $stKey = 'healthy'; $stCls = 'ok'; $stLbl = 'Healthy';
                            $meterPct = $reo > 0 ? max(15, min(100, ($stk / ($reo * 2)) * 100)) : 100;
                        }
                        $searchText = strtolower(trim(implode(' ', [
                            (string)$m['material_name'],
                            (string)($m['material_code'] ?? ''),
                            (string)($m['category_name'] ?? ''),
                            (string)$m['unit'],
                        ])));
                    ?>
                        <tr data-status="<?= h($stKey) ?>" data-search="<?= h($searchText) ?>">
                            <td>
                                <strong><?= h($m['material_name']) ?></strong>
                                <?php if (!empty($m['material_code'])): ?>
                                    <span class="sub"><?= h($m['material_code']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td><?= h($m['category_name'] ?: '—') ?></td>
                            <td class="num">
                                <strong><?= h(qty_fmt($stk)) ?></strong> <?= h($m['unit']) ?>
                                <div class="stock-meter" aria-hidden="true"><span class="<?= h($stCls) ?>" style="width:<?= round($meterPct) ?>%"></span></div>
                            </td>
                            <td class="num"><?= h(qty_fmt($reo)) ?> <?= h($m['unit']) ?></td>
                            <td><span class="pill <?= $stCls === 'ok' ? '' : h($stCls) ?>"><?= h($stLbl) ?></span></td>
                            <td class="no-print">
                                <div class="cell-actions">
                                    <?php if ($pid && $canRecord && $stk > 0): ?>
                                        <button type="button" class="btn sm js-use-mat" data-mat-id="<?= (int)$m['id'] ?>">Use</button>
                                    <?php endif; ?>
                                    <?php if ($stKey !== 'healthy'): ?>
                                        <a class="btn sm" href="materials.php?action=new">Request</a>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                        <tr id="invNoMatch" hidden>
                            <td colspan="6" class="empty">No materials match your current search or filter.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <!-- Consumption history -->
    <section class="card" id="history">
        <div class="card-head">
            <div>
                <h2>Consumption history</h2>
                <p>
                    <?php if ($project): ?>
                        Project log for <?= h($project['project_name']) ?>. Entries cannot be deleted — void mistakes to return stock.
                    <?php else: ?>
                        Project consumption entries will appear here once a project is assigned.
                    <?php endif; ?>
                </p>
            </div>
        </div>

        <?php if ($pid): ?>
            <form method="get" action="stock.php" class="controls no-print">
                <?php if (count($assignedProjects) > 1): ?>
                    <input type="hidden" name="project_id" value="<?= (int)$pid ?>">
                <?php endif; ?>
                <div class="controls-group" style="flex:1">
                    <input type="search" name="h_q" value="<?= h($hQuery) ?>" placeholder="Search material, remarks, reason, or staff…" aria-label="Search consumption history">
                </div>
                <div class="controls-group">
                    <select name="h_status" aria-label="Filter by status">
                        <option value="all" <?= $hStatus === 'all' ? 'selected' : '' ?>>All statuses</option>
                        <option value="recorded" <?= $hStatus === 'recorded' ? 'selected' : '' ?>>Recorded</option>
                        <option value="voided" <?= $hStatus === 'voided' ? 'selected' : '' ?>>Voided</option>
                    </select>
                    <input type="date" name="h_from" value="<?= h($hFrom) ?>" aria-label="From date" title="From date">
                    <input type="date" name="h_to" value="<?= h($hTo) ?>" aria-label="To date" title="To date">
                    <button type="submit" class="btn sm">Filter</button>
                    <?php if ($hasActiveFilters): ?>
                        <a class="btn sm" href="<?= h(build_stock_url(count($assignedProjects) > 1 ? ['project_id' => $pid] : [])) ?>">Reset</a>
                    <?php endif; ?>
                </div>
            </form>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Date used</th>
                            <th>Material</th>
                            <th>Quantity</th>
                            <th>Remarks</th>
                            <th>Recorded by</th>
                            <th>Status</th>
                            <?php if ($hasVoidActionColumn): ?>
                                <th class="no-print">Action</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$history): ?>
                        <tr>
                            <td colspan="<?= $hasVoidActionColumn ? 7 : 6 ?>" class="empty">
                                <?= $hasActiveFilters ? 'No consumption records match your filters.' : 'No material consumption has been recorded for this project yet.' ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($history as $c):
                            $isVoided = ($c['status'] === 'voided');
                            $canVoidRow = $canVoid && !$isVoided && (int)$c['recorded_by'] === $uid;
                        ?>
                            <tr class="<?= $isVoided ? 'row-voided' : '' ?>">
                                <td class="num">
                                    <?= h(dfmt($c['date_used'])) ?>
                                    <span class="sub">#<?= (int)$c['id'] ?></span>
                                </td>
                                <td><strong class="mat-name"><?= h($c['material_name']) ?></strong></td>
                                <td class="num"><strong><?= h(qty_fmt($c['quantity_used'])) ?></strong> <?= h($c['unit']) ?></td>
                                <td><?= $c['remarks'] !== null && $c['remarks'] !== '' ? h($c['remarks']) : '<span class="muted">—</span>' ?></td>
                                <td>
                                    <?= h($c['recorded_by_name'] ?: 'Unknown') ?>
                                    <span class="sub"><?= h(dtfmt($c['created_at'])) ?></span>
                                </td>
                                <td>
                                    <?php if ($isVoided): ?>
                                        <span class="pill bad">Voided</span>
                                        <span class="sub">
                                            <?= h($c['voided_by_name'] ?: 'Unknown') ?><?= $c['voided_at'] ? ' · ' . h(dtfmt($c['voided_at'])) : '' ?>
                                            <?php if (!empty($c['void_reason'])): ?>
                                                <br>Reason: <?= h($c['void_reason']) ?>
                                            <?php endif; ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="pill">Recorded</span>
                                    <?php endif; ?>
                                </td>
                                <?php if ($hasVoidActionColumn): ?>
                                    <td class="no-print">
                                        <?php if ($canVoidRow): ?>
                                            <button
                                                type="button"
                                                class="btn sm danger-outline js-open-void"
                                                data-id="<?= (int)$c['id'] ?>"
                                                data-material="<?= h($c['material_name']) ?>"
                                                data-qty="<?= h(qty_fmt($c['quantity_used'])) ?>"
                                                data-unit="<?= h($c['unit']) ?>"
                                                data-date="<?= h(dfmt($c['date_used'])) ?>"
                                            >Void</button>
                                        <?php else: ?>
                                            <span class="muted">—</span>
                                        <?php endif; ?>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($historyTotal > 0): ?>
                <div class="pager no-print">
                    <div>Showing <strong><?= (int)$showingFrom ?>–<?= (int)$showingTo ?></strong> of <strong><?= (int)$historyTotal ?></strong> record<?= $historyTotal === 1 ? '' : 's' ?></div>
                    <?php if ($totalPages > 1): ?>
                        <nav class="pager-btns" aria-label="Consumption history pages">
                            <?php if ($page > 1): ?>
                                <a href="<?= h(build_stock_url($baseParams, ['page' => $page - 1])) ?>#history">Prev</a>
                            <?php else: ?>
                                <span class="dis">Prev</span>
                            <?php endif; ?>
                            <?php
                                $startP = max(1, $page - 2);
                                $endP   = min($totalPages, $page + 2);
                                for ($i = $startP; $i <= $endP; $i++):
                                    if ($i === $page): ?>
                                        <span class="cur" aria-current="page"><?= $i ?></span>
                                    <?php else: ?>
                                        <a href="<?= h(build_stock_url($baseParams, ['page' => $i])) ?>#history"><?= $i ?></a>
                                    <?php endif;
                                endfor;
                            ?>
                            <?php if ($page < $totalPages): ?>
                                <a href="<?= h(build_stock_url($baseParams, ['page' => $page + 1])) ?>#history">Next</a>
                            <?php else: ?>
                                <span class="dis">Next</span>
                            <?php endif; ?>
                        </nav>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <p class="empty">No project assigned yet.</p>
        <?php endif; ?>
    </section>
</main>
</div>
</div>

<?php if ($pid && $canVoid): ?>
<div class="modal-backdrop no-print" id="voidModal" role="dialog" aria-modal="true" aria-labelledby="voidModalTitle">
    <div class="modal">
        <div class="modal-head">
            <h3 id="voidModalTitle">Void consumption record</h3>
            <button type="button" class="modal-close" id="voidClose" aria-label="Close modal">&times;</button>
        </div>
        <div class="modal-summary">
            <strong id="vmMaterial">—</strong>
            <span id="vmDetails">—</span>
        </div>
        <p class="modal-note">Voiding keeps the entry in the audit trail and automatically returns the deducted quantity to warehouse stock. This cannot be undone.</p>
        <form method="post" action="<?= h($formAction) ?>" id="voidForm" style="display:grid;gap:14px">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <input type="hidden" name="do" value="void">
            <input type="hidden" name="project_id" value="<?= (int)$pid ?>">
            <input type="hidden" name="id" id="voidRecordId" value="">
            <label class="field">
                Reason for voiding
                <textarea name="reason" id="voidReason" maxlength="255" placeholder="e.g. Entered wrong quantity; will re-record correctly" required></textarea>
            </label>
            <div class="modal-actions">
                <button type="button" class="btn sm" id="voidCancel">Cancel</button>
                <button type="submit" class="btn danger" id="voidSubmit">Confirm void</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
(() => {
  /* Dismissible flash banner */
  document.addEventListener('click', (e) => {
    const closeBtn = e.target.closest('.msg-close');
    if (closeBtn) {
      const msg = closeBtn.closest('.msg');
      if (msg) msg.remove();
    }
  });

  /* Live consumption stock preview */
  const matSelect    = document.getElementById('matSelect');
  const qtyInput     = document.getElementById('qtyInput');
  const previewBar   = document.getElementById('previewBar');
  const previewWarn  = document.getElementById('previewWarn');
  const recordSubmit = document.getElementById('recordSubmit');
  const pvCur        = document.getElementById('pvCur');
  const pvUse        = document.getElementById('pvUse');
  const pvRem        = document.getElementById('pvRem');
  const pvReo        = document.getElementById('pvReo');

  const fmtQty = (n) => {
    const rounded = Math.round((Number(n) + Number.EPSILON) * 100) / 100;
    return rounded.toFixed(2).replace(/\.?0+$/, '');
  };

  const updatePreview = () => {
    if (!matSelect || !qtyInput || !previewBar || !previewWarn) return;
    const opt = matSelect.options[matSelect.selectedIndex];
    if (!opt || !opt.value) {
      previewBar.hidden = true;
      previewWarn.className = 'preview-warn';
      previewWarn.textContent = '';
      if (recordSubmit) recordSubmit.disabled = false;
      return;
    }

    const stock   = Math.round((parseFloat(opt.dataset.stock || '0') + Number.EPSILON) * 100) / 100;
    const reorder = Math.round((parseFloat(opt.dataset.reorder || '0') + Number.EPSILON) * 100) / 100;
    const unit    = opt.dataset.unit || '';
    const rawQty  = qtyInput.value.trim();
    const qty     = rawQty === '' ? 0 : Math.round((parseFloat(rawQty) + Number.EPSILON) * 100) / 100;
    const rem     = Math.round(((stock - qty) + Number.EPSILON) * 100) / 100;

    previewBar.hidden = false;
    pvCur.textContent = `${fmtQty(stock)} ${unit}`;
    pvUse.textContent = qty > 0 ? `${fmtQty(qty)} ${unit}` : `0 ${unit}`;
    pvRem.textContent = `${fmtQty(rem)} ${unit}`;
    pvReo.textContent = `${fmtQty(reorder)} ${unit}`;

    pvRem.className = '';
    previewWarn.className = 'preview-warn';
    previewWarn.textContent = '';
    if (recordSubmit) recordSubmit.disabled = false;

    if (stock <= 0) {
      pvRem.className = 'bad';
      previewWarn.className = 'preview-warn show bad';
      previewWarn.textContent = 'This material is currently out of stock. Submit a material request to replenish it.';
      if (recordSubmit) recordSubmit.disabled = true;
    } else if (qty > stock) {
      pvRem.className = 'bad';
      previewWarn.className = 'preview-warn show bad';
      previewWarn.textContent = `Insufficient stock: only ${fmtQty(stock)} ${unit} available.`;
      if (recordSubmit) recordSubmit.disabled = true;
    } else if (qty > 0 && rem <= 0) {
      pvRem.className = 'warn';
      previewWarn.className = 'preview-warn show warn';
      previewWarn.textContent = 'Recording this will deplete warehouse stock to 0.';
    } else if (qty > 0 && rem <= reorder) {
      pvRem.className = 'warn';
      previewWarn.className = 'preview-warn show warn';
      previewWarn.textContent = `Remaining stock will fall at or below the reorder level (${fmtQty(reorder)} ${unit}).`;
    } else {
      pvRem.className = 'ok';
    }
  };

  if (matSelect && qtyInput) {
    matSelect.addEventListener('change', updatePreview);
    qtyInput.addEventListener('input', updatePreview);
    updatePreview();
  }

  /* Quick-use button from warehouse table */
  document.addEventListener('click', (e) => {
    const useBtn = e.target.closest('.js-use-mat');
    if (!useBtn || !matSelect || !qtyInput) return;
    matSelect.value = useBtn.dataset.matId || '';
    updatePreview();
    const card = document.getElementById('recordCard');
    if (card) card.scrollIntoView({ behavior: 'smooth', block: 'start' });
    setTimeout(() => qtyInput.focus(), 200);
  });

  /* Warehouse inventory search & status tabs */
  const invSearch  = document.getElementById('invSearch');
  const invTable   = document.getElementById('invTable');
  const invNoMatch = document.getElementById('invNoMatch');
  const tabBtns    = document.querySelectorAll('.tab-btn[data-filter]');
  let activeFilter = 'all';

  const filterInventory = () => {
    if (!invTable) return;
    const q = (invSearch ? invSearch.value : '').trim().toLowerCase();
    const rows = invTable.querySelectorAll('tbody tr[data-status]');
    let shown = 0;
    rows.forEach((tr) => {
      const okStatus = activeFilter === 'all' || tr.dataset.status === activeFilter;
      const okSearch = !q || (tr.dataset.search || '').includes(q);
      const visible = okStatus && okSearch;
      tr.hidden = !visible;
      if (visible) shown++;
    });
    if (invNoMatch) invNoMatch.hidden = shown > 0;
  };

  tabBtns.forEach((btn) => {
    btn.addEventListener('click', () => {
      tabBtns.forEach((b) => b.classList.remove('active'));
      btn.classList.add('active');
      activeFilter = btn.dataset.filter || 'all';
      filterInventory();
    });
  });
  if (invSearch) invSearch.addEventListener('input', filterInventory);

  /* Void confirmation modal */
  const voidModal    = document.getElementById('voidModal');
  const voidRecordId = document.getElementById('voidRecordId');
  const voidReason   = document.getElementById('voidReason');
  const vmMaterial   = document.getElementById('vmMaterial');
  const vmDetails    = document.getElementById('vmDetails');
  const voidClose    = document.getElementById('voidClose');
  const voidCancel   = document.getElementById('voidCancel');

  const closeVoid = () => {
    if (!voidModal) return;
    voidModal.classList.remove('open');
    if (voidRecordId) voidRecordId.value = '';
    if (voidReason) voidReason.value = '';
  };

  document.addEventListener('click', (e) => {
    const btn = e.target.closest('.js-open-void');
    if (!btn || !voidModal) return;
    voidRecordId.value = btn.dataset.id || '';
    vmMaterial.textContent = btn.dataset.material || 'Material record';
    vmDetails.textContent = `Entry #${btn.dataset.id || ''} · ${btn.dataset.qty || '0'} ${btn.dataset.unit || ''} · Used on ${btn.dataset.date || '—'}`;
    voidReason.value = '';
    voidModal.classList.add('open');
    setTimeout(() => voidReason.focus(), 50);
  });

  if (voidClose) voidClose.addEventListener('click', closeVoid);
  if (voidCancel) voidCancel.addEventListener('click', closeVoid);
  if (voidModal) {
    voidModal.addEventListener('click', (e) => {
      if (e.target === voidModal) closeVoid();
    });
  }
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && voidModal && voidModal.classList.contains('open')) {
      closeVoid();
    }
  });

  /* Prevent double submission */
  const lockSubmit = (formId, btnId, label) => {
    const form = document.getElementById(formId);
    const btn  = document.getElementById(btnId);
    if (!form || !btn) return;
    form.addEventListener('submit', () => {
      if (!form.checkValidity()) return;
      btn.disabled = true;
      btn.textContent = label;
    });
  };
  lockSubmit('recordForm', 'recordSubmit', 'Saving…');
  lockSubmit('voidForm', 'voidSubmit', 'Voiding…');
})();
</script>
</body>
</html>