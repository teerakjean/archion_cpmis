<?php
/*
 * ARCHION Staff (Site Engineer): Equipment.
 * View the equipment catalogue, active allocations on your assigned project,
 * submit allocation/additional requests (including resubmitting rejected items),
 * return allocated equipment, and log/update maintenance records.
 *
 * Equipment quantity updates are performed by database triggers:
 *  - trg_alloc_bi / trg_alloc_ai / trg_alloc_au (equipment_allocations)
 *  - trg_eqreq_au (equipment_requests -> auto-allocates on PM approval)
 *  - trg_maint_ai / trg_maint_au (equipment_maintenance)
 *
 * Optional URL entry points:
 *   ?equipment_id=X -> highlight that catalogue item and scroll to it.
 *   ?action=new     -> open the request equipment modal on load.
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
if (!function_exists('peso')) {
    function peso($n): string { return '₱' . number_format((float)$n, 2); }
}
if (!function_exists('dfmt')) {
    function dfmt($d): string { return $d ? date('M j, Y', strtotime((string)$d)) : '—'; }
}
if (!function_exists('dtfmt')) {
    function dtfmt($ts): string { return $ts ? date('M j, Y g:i A', strtotime((string)$ts)) : '—'; }
}
if (!function_exists('valid_ymd')) {
    function valid_ymd(string $d): bool {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $d);
        return $dt !== false && $dt->format('Y-m-d') === $d;
    }
}
if (!function_exists('eq_nice')) {
    function eq_nice(string $v): string { return ucfirst(str_replace('_', ' ', $v)); }
}
if (!function_exists('eq_cls')) {
    function eq_cls(string $v): string {
        return [
            'available'         => 'ok',
            'approved'          => 'ok',
            'completed'         => 'ok',
            'returned'          => 'ok',
            'in_use'            => 'warn',
            'under_maintenance' => 'warn',
            'in_progress'       => 'warn',
            'scheduled'         => 'info',
            'pending'           => 'warn',
            'allocated'         => 'info',
            'unavailable'       => 'bad',
            'rejected'          => 'bad',
            'cancelled'         => 'bad',
        ][$v] ?? '';
    }
}
if (!function_exists('eq_ico')) {
    function eq_ico(string $name): string {
        static $p = [
            'search'  => '<circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/>',
            'grid'    => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>',
            'list'    => '<line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/>',
            'dots'    => '<circle cx="12" cy="5" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="12" cy="19" r="1"/>',
            'copy'    => '<rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
            'plus'    => '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
            'wrench'  => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
            'return'  => '<polyline points="9 14 4 9 9 4"/><path d="M20 20v-7a4 4 0 0 0-4-4H4"/>',
            'print'   => '<polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/>',
            'x'       => '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
            'tag'     => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/>',
            'warning' => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01"/>',
            'send'    => '<line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/>',
            'refresh' => '<polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/>',
        ];
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$name] ?? '') . '</svg>';
    }
}
if (!function_exists('build_eq_url')) {
    function build_eq_url(array $params = [], string $hash = ''): string {
        $params = array_filter($params, static fn($v) => $v !== null && $v !== '');
        return 'equipment.php' . ($params ? '?' . http_build_query($params) : '') . ($hash !== '' ? '#' . ltrim($hash, '#') : '');
    }
}
if (!function_exists('log_eq_audit')) {
    function log_eq_audit(int $actorId, string $action, string $entity, int $recordId, string $remarks): void {
        try {
            if (function_exists('audit_log')) {
                audit_log($actorId ?: null, $action, $entity, $recordId, $remarks);
                return;
            }
            db()->prepare(
                'INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                $actorId ?: null,
                $action,
                $entity,
                $recordId,
                $remarks,
                $_SERVER['REMOTE_ADDR'] ?? null,
            ]);
        } catch (Throwable $e) {
            error_log('[ARCHION equipment audit] ' . $e->getMessage());
        }
    }
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

/* ---- resolve assigned active project(s) ---- */
$dbError = '';
$assignedProjects = [];
try {
    $assignedProjects = rows(
        "SELECT p.id, p.project_name, p.project_code, p.location, p.status
         FROM project_staff ps
         JOIN projects p ON p.id = ps.project_id
         WHERE ps.user_id = ? AND ps.status = 'active'
         ORDER BY p.project_name ASC",
        [$uid]
    );
} catch (Throwable $e) {
    $dbError = 'Could not load your assigned project.';
    error_log('[ARCHION equipment projects] ' . $e->getMessage());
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

$canRequest  = has_permission('equipment.request');
$canReturn   = has_permission('equipment.return');
$canLogMaint = has_permission('equipment.log');

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$today = date('Y-m-d');

/* ---- POST handlers ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfOk  = hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''));
    $action  = (string)($_POST['do'] ?? '');
    $baseUrl = count($assignedProjects) > 1 && $pid ? ['project_id' => $pid] : [];
    $hash    = '';
    $pdo     = null;

    try {
        if (!$csrfOk) {
            throw new RuntimeException('Your session expired. Please refresh and try again.');
        }

        if ($action === 'request') {
            $hash = 'requests';
            if (!$canRequest) {
                throw new RuntimeException('You do not have permission to request equipment.');
            }
            if (!$pid) {
                throw new RuntimeException('No active project is assigned to you.');
            }

            $reqType = (string)($_POST['request_type'] ?? 'allocation');
            if (!in_array($reqType, ['allocation', 'additional'], true)) {
                throw new RuntimeException('Please choose a valid request type.');
            }

            $eqIdRaw = trim((string)($_POST['equipment_id'] ?? ''));
            $eqId    = null;
            if ($eqIdRaw !== '') {
                if (filter_var($eqIdRaw, FILTER_VALIDATE_INT) === false || (int)$eqIdRaw <= 0) {
                    throw new RuntimeException('Please select a valid equipment item.');
                }
                $eqId = (int)$eqIdRaw;
            }

            $eqDesc     = trim((string)($_POST['equipment_description'] ?? ''));
            $qtyRaw     = trim((string)($_POST['quantity_requested'] ?? ''));
            $neededDate = trim((string)($_POST['needed_date'] ?? ''));
            $purpose    = trim((string)($_POST['purpose'] ?? ''));

            if ($qtyRaw === '' || filter_var($qtyRaw, FILTER_VALIDATE_INT) === false || (int)$qtyRaw <= 0 || (int)$qtyRaw > 100000) {
                throw new RuntimeException('Enter a valid whole-number quantity of at least 1.');
            }
            $qty = (int)$qtyRaw;

            if ($neededDate !== '' && (!valid_ymd($neededDate) || $neededDate < $today)) {
                throw new RuntimeException('Needed date must be today or a future date.');
            }
            if ($purpose === '' || mb_strlen($purpose) > 1000) {
                throw new RuntimeException('Please describe the purpose for this request (max 1,000 characters).');
            }
            if (mb_strlen($eqDesc) > 255) {
                throw new RuntimeException('Equipment description must be 255 characters or fewer.');
            }

            $pdo = db();
            $pdo->beginTransaction();

            $eqRow = null;
            if ($eqId !== null) {
                $stmt = $pdo->prepare('SELECT id, equipment_name, available_quantity, total_quantity FROM equipment WHERE id = ? FOR UPDATE');
                $stmt->execute([$eqId]);
                $eqRow = $stmt->fetch();
                if (!$eqRow) {
                    throw new RuntimeException('The selected equipment could not be found.');
                }
            }

            if ($reqType === 'allocation') {
                if (!$eqRow) {
                    throw new RuntimeException('Please select a catalogue item for an allocation request.');
                }
                $avail = (int)$eqRow['available_quantity'];
                if ($avail <= 0) {
                    throw new RuntimeException("{$eqRow['equipment_name']} has no available units right now. Switch to \"Additional unit / new item\" if you need another unit.");
                }
                if ($qty > $avail) {
                    throw new RuntimeException("Only {$avail} unit(s) of {$eqRow['equipment_name']} are currently available. Reduce the quantity or submit an \"Additional unit / new item\" request.");
                }
                $eqDescDb = null;
            } else {
                if (!$eqRow && $eqDesc === '') {
                    throw new RuntimeException('Enter a description for the additional or non-catalogue equipment you need.');
                }
                $eqDescDb = $eqDesc !== '' ? $eqDesc : null;
            }

            $ins = $pdo->prepare(
                'INSERT INTO equipment_requests
                    (project_id, equipment_id, request_type, equipment_description, quantity_requested, purpose, needed_date, requested_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $pid,
                $eqId,
                $reqType,
                $eqDescDb,
                $qty,
                $purpose,
                $neededDate !== '' ? $neededDate : null,
                $uid,
            ]);
            $newId = (int)$pdo->lastInsertId();

            $label = $eqRow ? $eqRow['equipment_name'] : ($eqDescDb ?: 'Equipment');
            log_eq_audit(
                $uid,
                'Request equipment',
                'equipment_requests',
                $newId,
                "Requested {$qty} × {$label} ({$reqType}) for {$project['project_name']}"
            );

            $pdo->commit();
            $_SESSION['flash'] = ['ok', "Submitted {$reqType} request #{$newId} for {$qty} × {$label}. Your Project Manager will review it."];

        } elseif ($action === 'return') {
            $hash = 'allocations';
            if (!$canReturn) {
                throw new RuntimeException('You do not have permission to return allocated equipment.');
            }
            if (!$pid) {
                throw new RuntimeException('No active project is assigned to you.');
            }

            $allocRaw = trim((string)($_POST['allocation_id'] ?? ''));
            if ($allocRaw === '' || filter_var($allocRaw, FILTER_VALIDATE_INT) === false || (int)$allocRaw <= 0) {
                throw new RuntimeException('Invalid allocation selected.');
            }
            $allocId = (int)$allocRaw;

            $pdo = db();
            $pdo->beginTransaction();

            $sel = $pdo->prepare(
                'SELECT a.id, a.project_id, a.equipment_id, a.quantity, a.status, e.equipment_name
                 FROM equipment_allocations a
                 JOIN equipment e ON e.id = a.equipment_id
                 WHERE a.id = ? FOR UPDATE'
            );
            $sel->execute([$allocId]);
            $alloc = $sel->fetch();

            if (!$alloc) {
                throw new RuntimeException('Allocation record not found.');
            }
            if ((int)$alloc['project_id'] !== $pid) {
                throw new RuntimeException('That equipment allocation does not belong to your active project.');
            }
            if ($alloc['status'] !== 'allocated') {
                throw new RuntimeException('That allocation has already been marked returned.');
            }

            $upd = $pdo->prepare(
                "UPDATE equipment_allocations
                 SET status = 'returned', returned_at = NOW()
                 WHERE id = ? AND project_id = ? AND status = 'allocated'"
            );
            $upd->execute([$allocId, $pid]);
            if (!$upd->rowCount()) {
                throw new RuntimeException('Could not mark that allocation as returned.');
            }

            log_eq_audit(
                $uid,
                'Return equipment',
                'equipment_allocations',
                $allocId,
                "Returned {$alloc['quantity']} × {$alloc['equipment_name']} from {$project['project_name']}"
            );

            $pdo->commit();
            $_SESSION['flash'] = ['ok', "Returned {$alloc['quantity']} × {$alloc['equipment_name']}. Available stock was updated automatically."];

        } elseif ($action === 'maint_add') {
            $hash = 'maintenance';
            if (!$canLogMaint) {
                throw new RuntimeException('You do not have permission to log equipment maintenance.');
            }

            $eqIdRaw   = trim((string)($_POST['equipment_id'] ?? ''));
            $qtyRaw    = trim((string)($_POST['quantity'] ?? '1'));
            $mType     = trim((string)($_POST['maintenance_type'] ?? ''));
            $mDate     = trim((string)($_POST['maintenance_date'] ?? ''));
            $nextDue   = trim((string)($_POST['next_due_date'] ?? ''));
            $costRaw   = trim((string)($_POST['cost'] ?? '0'));
            $status    = (string)($_POST['status'] ?? 'scheduled');
            $desc      = trim((string)($_POST['description'] ?? ''));

            if ($eqIdRaw === '' || filter_var($eqIdRaw, FILTER_VALIDATE_INT) === false || (int)$eqIdRaw <= 0) {
                throw new RuntimeException('Please select a valid equipment item.');
            }
            $eqId = (int)$eqIdRaw;

            if ($qtyRaw === '' || filter_var($qtyRaw, FILTER_VALIDATE_INT) === false || (int)$qtyRaw <= 0) {
                throw new RuntimeException('Enter a valid whole-number quantity of at least 1.');
            }
            $qty = (int)$qtyRaw;

            if ($mType === '' || mb_strlen($mType) > 100) {
                throw new RuntimeException('Enter a maintenance type (max 100 characters).');
            }
            if (!valid_ymd($mDate)) {
                throw new RuntimeException('Enter a valid maintenance date.');
            }
            if ($nextDue !== '' && (!valid_ymd($nextDue) || $nextDue < $mDate)) {
                throw new RuntimeException('Next due date must be on or after the maintenance date.');
            }
            if ($costRaw === '') $costRaw = '0';
            if (!preg_match('/^\d+(\.\d{1,2})?$/', $costRaw)) {
                throw new RuntimeException('Enter a valid cost amount (up to 2 decimal places).');
            }
            $cost = round((float)$costRaw, 2);
            if ($cost < 0 || $cost > 9999999999.99) {
                throw new RuntimeException('Cost is out of the allowed range.');
            }
            if (!in_array($status, ['scheduled', 'in_progress', 'completed'], true)) {
                throw new RuntimeException('Invalid initial maintenance status.');
            }
            if (mb_strlen($desc) > 2000) {
                throw new RuntimeException('Description must be 2,000 characters or fewer.');
            }

            $pdo = db();
            $pdo->beginTransaction();

            $eqStmt = $pdo->prepare('SELECT id, equipment_name, total_quantity, available_quantity FROM equipment WHERE id = ? FOR UPDATE');
            $eqStmt->execute([$eqId]);
            $eq = $eqStmt->fetch();
            if (!$eq) {
                throw new RuntimeException('The selected equipment could not be found.');
            }
            if ($qty > (int)$eq['total_quantity']) {
                throw new RuntimeException("Quantity ({$qty}) exceeds total owned units ({$eq['total_quantity']}) for {$eq['equipment_name']}.");
            }
            /* Guard against INT UNSIGNED underflow in trg_maint_ai */
            if ($status === 'in_progress' && $qty > (int)$eq['available_quantity']) {
                throw new RuntimeException(
                    "Only {$eq['available_quantity']} available unit(s) of {$eq['equipment_name']} can be moved into active maintenance right now. Log as \"Scheduled\" if the units are currently allocated or unavailable."
                );
            }

            $ins = $pdo->prepare(
                'INSERT INTO equipment_maintenance
                    (equipment_id, quantity, maintenance_type, description, cost, maintenance_date, next_due_date, status, recorded_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $eqId,
                $qty,
                $mType,
                $desc !== '' ? $desc : null,
                $cost,
                $mDate,
                $nextDue !== '' ? $nextDue : null,
                $status,
                $uid,
            ]);
            $newId = (int)$pdo->lastInsertId();

            log_eq_audit(
                $uid,
                'Log maintenance',
                'equipment_maintenance',
                $newId,
                "Logged {$mType} ({$status}) for {$qty} × {$eq['equipment_name']}"
            );

            $pdo->commit();
            $_SESSION['flash'] = [
                'ok',
                "Logged maintenance ({$mType}) for {$qty} × {$eq['equipment_name']} as " . strtolower(eq_nice($status)) . '.',
            ];

        } elseif ($action === 'maint_update') {
            $hash = 'maintenance';
            if (!$canLogMaint) {
                throw new RuntimeException('You do not have permission to update equipment maintenance.');
            }

            $midRaw    = trim((string)($_POST['maintenance_id'] ?? ''));
            $newStatus = (string)($_POST['status'] ?? '');
            $nextDue   = trim((string)($_POST['next_due_date'] ?? ''));
            $costRaw   = trim((string)($_POST['cost'] ?? '0'));
            $desc      = trim((string)($_POST['description'] ?? ''));

            if ($midRaw === '' || filter_var($midRaw, FILTER_VALIDATE_INT) === false || (int)$midRaw <= 0) {
                throw new RuntimeException('Invalid maintenance record selected.');
            }
            $mid = (int)$midRaw;

            if (!in_array($newStatus, ['scheduled', 'in_progress', 'completed', 'cancelled'], true)) {
                throw new RuntimeException('Invalid maintenance status selected.');
            }
            if ($costRaw === '') $costRaw = '0';
            if (!preg_match('/^\d+(\.\d{1,2})?$/', $costRaw)) {
                throw new RuntimeException('Enter a valid cost amount (up to 2 decimal places).');
            }
            $cost = round((float)$costRaw, 2);
            if ($cost < 0 || $cost > 9999999999.99) {
                throw new RuntimeException('Cost is out of the allowed range.');
            }
            if (mb_strlen($desc) > 2000) {
                throw new RuntimeException('Description must be 2,000 characters or fewer.');
            }

            $pdo = db();
            $pdo->beginTransaction();

            $sel = $pdo->prepare(
                'SELECT mt.id, mt.equipment_id, mt.quantity, mt.maintenance_type, mt.maintenance_date,
                        mt.status, mt.recorded_by, e.equipment_name, e.available_quantity
                 FROM equipment_maintenance mt
                 JOIN equipment e ON e.id = mt.equipment_id
                 WHERE mt.id = ? FOR UPDATE'
            );
            $sel->execute([$mid]);
            $rec = $sel->fetch();

            if (!$rec) {
                throw new RuntimeException('Maintenance record not found.');
            }
            if ((int)$rec['recorded_by'] !== $uid) {
                throw new RuntimeException('You can only update maintenance logs that you recorded.');
            }
            if (in_array($rec['status'], ['completed', 'cancelled'], true)) {
                throw new RuntimeException('Completed or cancelled maintenance records cannot be changed. Log a new maintenance entry instead.');
            }
            if ($nextDue !== '' && (!valid_ymd($nextDue) || $nextDue < (string)$rec['maintenance_date'])) {
                throw new RuntimeException('Next due date must be on or after the maintenance date (' . dfmt($rec['maintenance_date']) . ').');
            }

            /* Guard against INT UNSIGNED underflow in trg_maint_au */
            if ($rec['status'] !== 'in_progress' && $newStatus === 'in_progress') {
                $avail = (int)$rec['available_quantity'];
                if ((int)$rec['quantity'] > $avail) {
                    throw new RuntimeException(
                        "Cannot start maintenance: only {$avail} available unit(s) of {$rec['equipment_name']}, need {$rec['quantity']}."
                    );
                }
            }

            /* Keep equipment_id and quantity immutable so trg_maint_au stays balanced */
            $upd = $pdo->prepare(
                'UPDATE equipment_maintenance
                 SET status = ?, next_due_date = ?, cost = ?, description = ?
                 WHERE id = ? AND recorded_by = ?'
            );
            $upd->execute([
                $newStatus,
                $nextDue !== '' ? $nextDue : null,
                $cost,
                $desc !== '' ? $desc : null,
                $mid,
                $uid,
            ]);

            log_eq_audit(
                $uid,
                'Update maintenance',
                'equipment_maintenance',
                $mid,
                "Updated maintenance #{$mid} ({$rec['equipment_name']}): {$rec['status']} -> {$newStatus}"
            );

            $pdo->commit();
            $_SESSION['flash'] = [
                'ok',
                "Updated maintenance #{$mid} ({$rec['equipment_name']}) to " . strtolower(eq_nice($newStatus)) . '.',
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
        error_log('[ARCHION equipment] ' . $e->getMessage());
    } catch (RuntimeException $e) {
        if ($pdo && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['flash'] = ['err', $e->getMessage()];
    }

    header('Location: ' . build_eq_url($baseUrl, $hash));
    exit;
}

/* ---- load data ---- */
$equipment       = [];
$categories      = [];
$allocations     = [];
$requests        = [];
$maintenanceLogs = [];
$myPendingReqs   = 0;
$myAllocUnits    = 0;
$myOpenMaint     = 0;

try {
    $equipment = rows(
        "SELECT e.id, e.equipment_code, e.equipment_name, e.category_id,
                c.name AS category_name, e.total_quantity, e.available_quantity,
                e.allocated_quantity, e.maintenance_quantity, e.unavailable_quantity,
                e.availability_status
         FROM equipment e
         LEFT JOIN categories c ON c.id = e.category_id
         ORDER BY (e.availability_status IN ('unavailable', 'under_maintenance')) DESC, e.equipment_name ASC"
    );
    $categories = rows(
        "SELECT id, name FROM categories WHERE category_type = 'equipment' ORDER BY name ASC"
    );
    $maintenanceLogs = rows(
        "SELECT mt.id, mt.equipment_id, mt.quantity, mt.maintenance_type, mt.description,
                mt.cost, mt.maintenance_date, mt.next_due_date, mt.status, mt.recorded_by,
                mt.created_at, e.equipment_name, e.equipment_code,
                u.full_name AS recorded_by_name
         FROM equipment_maintenance mt
         JOIN equipment e ON e.id = mt.equipment_id
         LEFT JOIN users u ON u.id = mt.recorded_by
         ORDER BY FIELD(mt.status, 'in_progress', 'scheduled', 'completed', 'cancelled'),
                  mt.maintenance_date DESC, mt.id DESC
         LIMIT 100"
    );
    $myOpenMaint = (int)(rows(
        "SELECT COUNT(*) AS n FROM equipment_maintenance
         WHERE recorded_by = ? AND status IN ('scheduled', 'in_progress')",
        [$uid]
    )[0]['n'] ?? 0);

    if ($pid) {
        $allocations = rows(
            "SELECT a.id, a.equipment_id, a.request_id, a.quantity, a.status,
                    a.allocated_at, a.returned_at,
                    e.equipment_name, e.equipment_code,
                    u.full_name AS allocated_by_name
             FROM equipment_allocations a
             JOIN equipment e ON e.id = a.equipment_id
             LEFT JOIN users u ON u.id = a.allocated_by
             WHERE a.project_id = ?
             ORDER BY (a.status = 'allocated') DESC, a.allocated_at DESC, a.id DESC
             LIMIT 100",
            [$pid]
        );
        $myAllocUnits = (int)(rows(
            "SELECT COALESCE(SUM(quantity), 0) AS n FROM equipment_allocations
             WHERE project_id = ? AND status = 'allocated'",
            [$pid]
        )[0]['n'] ?? 0);

        $requests = rows(
            "SELECT r.id, r.project_id, r.equipment_id, r.request_type, r.equipment_description,
                    r.quantity_requested, r.purpose, r.needed_date, r.requested_by,
                    r.status, r.remarks, r.reviewed_at, r.created_at,
                    e.equipment_name, e.equipment_code,
                    u.full_name  AS requested_by_name,
                    ru.full_name AS reviewed_by_name
             FROM equipment_requests r
             LEFT JOIN equipment e ON e.id = r.equipment_id
             LEFT JOIN users u  ON u.id  = r.requested_by
             LEFT JOIN users ru ON ru.id = r.reviewed_by
             WHERE r.project_id = ? OR r.requested_by = ?
             ORDER BY FIELD(r.status, 'pending', 'rejected', 'approved'), r.created_at DESC, r.id DESC
             LIMIT 100",
            [$pid, $uid]
        );
    } else {
        $requests = rows(
            "SELECT r.id, r.project_id, r.equipment_id, r.request_type, r.equipment_description,
                    r.quantity_requested, r.purpose, r.needed_date, r.requested_by,
                    r.status, r.remarks, r.reviewed_at, r.created_at,
                    e.equipment_name, e.equipment_code,
                    u.full_name  AS requested_by_name,
                    ru.full_name AS reviewed_by_name
             FROM equipment_requests r
             LEFT JOIN equipment e ON e.id = r.equipment_id
             LEFT JOIN users u  ON u.id  = r.requested_by
             LEFT JOIN users ru ON ru.id = r.reviewed_by
             WHERE r.requested_by = ?
             ORDER BY FIELD(r.status, 'pending', 'rejected', 'approved'), r.created_at DESC, r.id DESC
             LIMIT 100",
            [$uid]
        );
    }
    $myPendingReqs = (int)(rows(
        "SELECT COUNT(*) AS n FROM equipment_requests WHERE requested_by = ? AND status = 'pending'",
        [$uid]
    )[0]['n'] ?? 0);
} catch (Throwable $e) {
    $dbError = $dbError ?: 'Could not load equipment records.';
    error_log('[ARCHION equipment load] ' . $e->getMessage());
}

/* ---- KPI totals ---- */
$totalItems      = count($equipment);
$availableUnits  = 0;
$maintUnits      = 0;
$unavailItems    = 0;
foreach ($equipment as $row) {
    $availableUnits += (int)$row['available_quantity'];
    $maintUnits     += (int)$row['maintenance_quantity'];
    if ($row['availability_status'] === 'unavailable') {
        $unavailItems++;
    }
}

/* ---- sidebar badge counts (matches dashboard.php if helper is absent) ---- */
$cnt = ['progress' => 0, 'materials' => 0, 'equipment' => $myPendingReqs, 'expenses' => 0];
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
        error_log('[ARCHION equipment sidebar counts] ' . $e->getMessage());
    }
}

$preEquipmentId = (int)($_GET['equipment_id'] ?? 0);
$openNewModal   = (($_GET['action'] ?? '') === 'new') && $pid && $canRequest;
$formAction     = build_eq_url(count($assignedProjects) > 1 && $pid ? ['project_id' => $pid] : []);
$hasMyMaintLogs = false;
foreach ($maintenanceLogs as $mt) {
    if ((int)$mt['recorded_by'] === $uid) {
        $hasMyMaintLogs = true;
        break;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Equipment | ARCHION</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root{
  --lime:#C6E86B;--lime-d:#B3D84F;--forest:#0F2019;--forest-2:#16302A;--ink:#111;
  --paper:#F6F6F4;--muted:#5d6560;--line:#e6e6e2;--grey:#EDEDEC;
  --err:#8a2a22;--err-bg:#fdf2f1;--err-border:#f3c3bf;
  --warn:#8a5a00;--warn-bg:#fdf0d5;--warn-border:#f4dfa7;
  --info:#1d4468;--info-bg:#eef5fb;--info-border:#c9ddee;
  --ok-bg:#e6f1d2;--ok-ink:#2c4a14;
  --font:'Manrope',system-ui,sans-serif;
  --shadow-sm:0 2px 8px rgba(0,0,0,.03);
  --shadow-md:0 6px 20px rgba(0,0,0,.06);
  --shadow-lg:0 16px 40px rgba(15,32,25,.18);
}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:var(--font);color:var(--ink);background:var(--paper);line-height:1.5;overflow-x:hidden}
a{color:inherit;text-decoration:none}
button,input,select,textarea{font-family:inherit}
svg{display:block}
:focus-visible{outline:3px solid var(--lime-d);outline-offset:2px}
.sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
<?= admin_sidebar_css() ?>

.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .grow{flex:1;min-width:0;font-size:.86rem;font-weight:600;color:var(--muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.pillbtn{display:inline-flex;align-items:center;gap:7px;border:1px solid #dcdcd8;background:#fff;color:var(--ink);font-weight:700;font-size:.8rem;border-radius:8px;padding:8px 13px;cursor:pointer;box-shadow:var(--shadow-sm);transition:all .15s;white-space:nowrap}
.pillbtn:hover{background:var(--paper);box-shadow:var(--shadow-md)}
.pillbtn.primary{background:var(--lime);border-color:var(--lime-d);color:var(--forest)}
.pillbtn.primary:hover{background:var(--lime-d)}
.pillbtn svg{width:15px;height:15px}

.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1440px}
.page-head{display:flex;justify-content:space-between;align-items:flex-end;gap:16px;flex-wrap:wrap}
h1{font-size:clamp(1.65rem,3vw,2.2rem);letter-spacing:-.03em;line-height:1.15;font-weight:800}
h2{font-size:1.08rem;letter-spacing:-.02em;font-weight:800}
.muted{color:var(--muted);font-size:.86rem}
.head-actions{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.proj-switch{display:flex;align-items:center;gap:8px}
.proj-switch label{font-size:.74rem;font-weight:800;text-transform:uppercase;letter-spacing:.03em;color:var(--muted)}
.proj-switch select{font-size:.84rem;font-weight:700;padding:8px 12px;border:1px solid #dcdcd8;border-radius:8px;background:#fff;color:var(--ink)}

/* Flash / notices */
.msg{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;padding:13px 16px;border-radius:8px;font-size:.88rem;border:1px solid;border-left:4px solid;box-shadow:var(--shadow-sm)}
.msg.ok{background:var(--ok-bg);border-color:var(--lime-d);border-left-color:#6f9a1f;color:var(--ok-ink)}
.msg.warn{background:var(--warn-bg);border-color:var(--warn-border);border-left-color:var(--warn);color:var(--warn)}
.msg.err{background:var(--err-bg);border-color:var(--err-border);border-left-color:var(--err);color:var(--err)}
.msg-close{background:none;border:0;color:inherit;font-size:1.2rem;line-height:1;cursor:pointer;opacity:.7;padding:0 4px}
.msg-close:hover{opacity:1}

/* KPIs */
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,185px),1fr));gap:14px}
.kpi{display:flex;flex-direction:column;gap:4px;padding:18px 20px;background:#fff;border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow-sm);text-align:left;width:100%;transition:transform .15s,box-shadow .15s,border-color .15s}
button.kpi{cursor:pointer}
button.kpi:hover{transform:translateY(-2px);box-shadow:var(--shadow-md);border-color:var(--lime-d)}
.kpi.is-zero{opacity:.68}
.kpi.is-zero:hover{opacity:1}
.kpi .lbl{font-size:.74rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)}
.kpi .val{font-size:clamp(1.7rem,3vw,2.2rem);font-weight:800;letter-spacing:-.03em;line-height:1.1;color:var(--ink)}
.kpi .val.ok{color:var(--ok-ink)}
.kpi .val.warn{color:var(--warn)}
.kpi .val.bad{color:var(--err)}
.kpi .foot{font-size:.75rem;color:var(--muted)}

/* Cards & sections */
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;min-width:0;box-shadow:var(--shadow-sm)}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:14px}
.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}
.section-actions{display:flex;gap:8px;flex-wrap:wrap;align-items:center}

/* Buttons */
.btn{display:inline-flex;align-items:center;justify-content:center;gap:7px;background:var(--lime);border:1px solid transparent;color:var(--forest);font-weight:800;font-size:.84rem;padding:10px 16px;border-radius:8px;cursor:pointer;transition:all .15s;white-space:nowrap}
.btn:hover{background:var(--lime-d);box-shadow:0 4px 12px rgba(198,232,107,.3)}
.btn:disabled{opacity:.5;cursor:not-allowed;box-shadow:none}
.btn svg{width:15px;height:15px;flex:none}
.btn.sm{padding:6px 11px;font-size:.76rem;font-weight:700}
.btn.line{background:#fff;color:var(--ink);border:1px solid #dcdcd8}
.btn.line:hover{background:var(--paper);box-shadow:none}
.btn.danger{background:var(--err);color:#fff}
.btn.danger:hover{background:#73221b;box-shadow:none}
.btn.danger-outline{background:#fff;color:var(--err);border:1px solid var(--err-border)}
.btn.danger-outline:hover{background:var(--err-bg);box-shadow:none}

/* Controls bar */
.controls{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin-bottom:16px;padding:10px 12px;background:var(--paper);border:1px solid var(--line);border-radius:12px}
.controls-group{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.search-box{display:flex;align-items:center;gap:8px;background:#fff;border:1px solid #dcdcd8;border-radius:8px;padding:6px 10px;min-width:220px;flex:1}
.search-box svg{width:15px;height:15px;color:var(--muted);flex:none}
.search-box input{border:0;outline:0;background:transparent;width:100%;font-size:.84rem;color:var(--ink)}
.tabs{display:inline-flex;flex-wrap:wrap;background:#fff;padding:3px;border-radius:8px;border:1px solid var(--line)}
.tab-btn{padding:5px 11px;font-size:.76rem;font-weight:700;border-radius:6px;border:0;background:transparent;color:var(--muted);cursor:pointer;white-space:nowrap;transition:all .15s}
.tab-btn.active{background:var(--forest);color:var(--lime)}
.select-ctrl{background:#fff;border:1px solid #dcdcd8;color:var(--ink);font-weight:600;font-size:.8rem;padding:7px 10px;border-radius:8px;outline:none}
.view-switches{display:inline-flex;gap:4px;border-left:1px solid var(--line);padding-left:8px}
.v-btn{background:transparent;border:0;padding:6px;border-radius:6px;color:var(--muted);cursor:pointer}
.v-btn svg{width:17px;height:17px}
.v-btn.active{background:#fff;color:var(--ink);box-shadow:0 1px 3px rgba(0,0,0,.08)}

/* Badges */
.pill{display:inline-block;padding:2px 9px;border-radius:999px;font-size:.7rem;font-weight:800;letter-spacing:.02em;white-space:nowrap;background:var(--grey);color:var(--muted);border:1px solid transparent}
.pill.ok{background:var(--ok-bg);color:var(--ok-ink);border-color:var(--lime-d)}
.pill.warn{background:var(--warn-bg);color:var(--warn);border-color:var(--warn-border)}
.pill.info{background:var(--info-bg);color:var(--info);border-color:var(--info-border)}
.pill.bad{background:var(--err-bg);color:var(--err);border-color:var(--err-border)}

/* Equipment grid */
.eq-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,300px),1fr));gap:16px}
.eq-card{position:relative;display:flex;flex-direction:column;background:#fff;border:1px solid var(--line);border-radius:14px;overflow:hidden;box-shadow:var(--shadow-sm);transition:transform .15s,box-shadow .15s}
.eq-card:hover{transform:translateY(-2px);box-shadow:var(--shadow-md)}
.eq-card.highlight{outline:3px solid var(--lime-d);outline-offset:2px}
.eq-stripe{height:4px;width:100%;background:var(--grey)}
.eq-stripe.ok{background:var(--lime-d)}
.eq-stripe.warn{background:var(--warn)}
.eq-stripe.bad{background:var(--err)}
.eq-body{padding:16px;display:flex;flex-direction:column;gap:12px;flex:1;min-width:0}
.eq-top{display:flex;justify-content:space-between;align-items:flex-start;gap:8px;min-width:0}
.eq-title{font-size:1rem;font-weight:800;line-height:1.25;overflow-wrap:anywhere}
.eq-meta{display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin-top:4px;font-size:.74rem;color:var(--muted)}
.eq-code{display:inline-flex;align-items:center;gap:5px;padding:2px 8px;border-radius:999px;background:var(--paper);border:1px solid var(--line);font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:.7rem;font-weight:700;color:var(--muted)}
.eq-code svg{width:11px;height:11px}

.qty-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:6px;background:var(--paper);padding:9px;border-radius:8px;border:1px solid var(--line)}
.qty-cell{display:flex;flex-direction:column;gap:1px;min-width:0}
.qty-cell span{font-size:.6rem;text-transform:uppercase;letter-spacing:.04em;font-weight:700;color:var(--muted)}
.qty-cell b{font-size:.95rem;font-weight:800;font-variant-numeric:tabular-nums}
.qty-cell b.ok{color:var(--ok-ink)}
.qty-cell b.warn{color:var(--warn)}
.qty-cell b.bad{color:var(--err)}

.eq-foot{margin-top:auto;padding-top:12px;border-top:1px solid var(--line);display:flex;gap:8px;flex-wrap:wrap}
.eq-foot .btn{flex:1;min-width:110px}

/* Dropdown menu */
.menu-wrap{position:relative;display:inline-flex}
.menu-btn{background:transparent;border:0;padding:4px;border-radius:6px;color:var(--muted);cursor:pointer;display:inline-flex}
.menu-btn:hover,.menu-btn[aria-expanded="true"]{background:var(--paper);color:var(--ink)}
.menu-btn svg{width:16px;height:16px}
.dropdown{position:absolute;top:calc(100% + 4px);right:0;min-width:190px;background:#fff;border:1px solid var(--line);border-radius:10px;box-shadow:var(--shadow-lg);z-index:100;display:none;flex-direction:column;padding:5px}
.dropdown.show{display:flex}
.dropdown.fixed{position:fixed;right:auto}
.dropdown button,.dropdown a{display:flex;align-items:center;gap:8px;padding:8px 10px;font-size:.78rem;font-weight:700;color:var(--ink);border-radius:6px;background:transparent;border:0;width:100%;text-align:left;cursor:pointer}
.dropdown button:hover,.dropdown a:hover{background:var(--paper)}
.dropdown button:disabled{opacity:.45;cursor:not-allowed}
.dropdown svg{width:14px;height:14px;color:var(--muted);flex:none}
.dropdown .div{height:1px;background:var(--line);margin:4px 2px}

/* Tables */
.table-wrap{width:100%;overflow-x:auto;border:1px solid var(--line);border-radius:12px}
table{width:100%;border-collapse:collapse;font-size:.84rem;min-width:640px}
thead th{text-align:left;padding:11px 12px;background:var(--paper);border-bottom:1px solid var(--line);font-size:.72rem;font-weight:800;text-transform:uppercase;letter-spacing:.03em;color:var(--muted);white-space:nowrap}
tbody td{text-align:left;padding:11px 12px;border-bottom:1px solid var(--line);vertical-align:top}
tbody tr:last-child td{border-bottom:0}
tbody tr:hover td{background:#fafaf8}
tbody tr.highlight td{background:var(--ok-bg)}
.num{font-variant-numeric:tabular-nums;white-space:nowrap}
.sub{display:block;font-size:.74rem;color:var(--muted);margin-top:2px;line-height:1.35}
.cell-actions{display:flex;gap:6px;flex-wrap:wrap;align-items:center}
.empty{text-align:center;color:var(--muted);padding:24px 16px;font-size:.86rem;border:1px dashed #d6d6d1;border-radius:12px;background:var(--paper);grid-column:1/-1}
.empty strong{display:block;color:var(--ink);margin-bottom:2px}
td.empty{border:0;border-radius:0;background:transparent}
.cat-table-wrap{display:none}
.cat-table-wrap.show{display:block}
.eq-grid.hide{display:none}

/* Modals */
.modal-backdrop{display:none;position:fixed;inset:0;z-index:1000;background:rgba(15,32,25,.58);backdrop-filter:blur(2px);align-items:center;justify-content:center;padding:16px}
.modal-backdrop.open{display:flex}
.modal{width:100%;max-width:500px;max-height:92vh;overflow-y:auto;background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-lg);display:grid;gap:14px}
.modal-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px}
.modal h3{font-size:1.1rem;font-weight:800;letter-spacing:-.02em}
.modal-close{background:none;border:0;color:var(--muted);cursor:pointer;padding:4px;border-radius:6px}
.modal-close:hover{background:var(--paper);color:var(--ink)}
.modal-close svg{width:18px;height:18px}
.modal-summary{background:var(--paper);border:1px solid var(--line);border-radius:10px;padding:11px 13px;font-size:.82rem;display:grid;gap:3px}
.modal-summary strong{font-size:.92rem;font-weight:800}
.modal-note{font-size:.8rem;color:var(--muted)}
.modal-warn{padding:9px 12px;border-radius:8px;font-size:.8rem;font-weight:600;background:var(--warn-bg);border:1px solid var(--warn-border);color:var(--warn)}
.modal-err{padding:9px 12px;border-radius:8px;font-size:.8rem;font-weight:600;background:var(--err-bg);border:1px solid var(--err-border);color:var(--err)}
.form-grid{display:grid;gap:12px}
.form-row{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
label.field{display:grid;gap:5px;font-size:.73rem;font-weight:800;text-transform:uppercase;letter-spacing:.03em;color:var(--muted)}
label.field small{font-weight:500;text-transform:none;letter-spacing:0;color:var(--muted)}
input,select,textarea{font-size:.88rem;font-weight:500;padding:9px 11px;border:1px solid #dcdcd8;border-radius:8px;background:#fff;color:var(--ink);width:100%}
input:focus,select:focus,textarea:focus{border-color:var(--forest);outline:none}
textarea{resize:vertical;min-height:80px}
.modal-actions{display:flex;justify-content:flex-end;gap:10px;flex-wrap:wrap;padding-top:4px}

.toast{position:fixed;bottom:20px;left:50%;transform:translateX(-50%);background:var(--forest);color:var(--lime);padding:10px 16px;border-radius:8px;font-size:.82rem;font-weight:700;z-index:2000;box-shadow:0 8px 24px rgba(0,0,0,.22)}

@media(max-width:640px){
  .form-row{grid-template-columns:1fr}
  .view-switches{border-left:0;padding-left:0}
  .topbar .pillbtn span{display:none}
  .qty-grid{grid-template-columns:repeat(2,1fr)}
}
@media print{
  .side,.topbar,.scrim,.no-print,.modal-backdrop,.controls{display:none !important}
  .app{display:block}
  .content{max-width:none;padding:0}
  .card,.eq-card{box-shadow:none;break-inside:avoid}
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
    <div class="grow">Equipment · <?= h(date('l, F j, Y')) ?></div>
    <?php if ($pid && $canRequest): ?>
        <button class="pillbtn primary no-print js-open-request" type="button" data-type="allocation">
            <?= eq_ico('plus') ?><span>Request equipment</span>
        </button>
    <?php endif; ?>
    <?php if ($canLogMaint && $equipment): ?>
        <button class="pillbtn no-print js-open-maint-add" type="button">
            <?= eq_ico('wrench') ?><span>Log maintenance</span>
        </button>
    <?php endif; ?>
    <button class="pillbtn no-print" type="button" onclick="window.print()">
        <?= eq_ico('print') ?><span>Print</span>
    </button>
</header>

<main class="content">
    <section class="page-head">
        <div>
            <h1>Equipment</h1>
            <p class="muted">
                <?php if ($project): ?>
                    <?= h($project['project_name']) ?><?= $project['location'] ? ' · ' . h($project['location']) : '' ?> · Track availability, request units, return allocations, and log maintenance.
                <?php else: ?>
                    View warehouse equipment availability and maintenance records.
                <?php endif; ?>
            </p>
        </div>
        <?php if (count($assignedProjects) > 1): ?>
            <form method="get" action="equipment.php" class="proj-switch no-print">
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
            <div><strong>No active project is assigned to you yet.</strong> You can inspect the equipment catalogue below, but ask your Project Manager to assign you to a project before requesting or returning equipment.</div>
        </div>
    <?php endif; ?>

    <!-- KPI strip -->
    <section class="kpis" aria-label="Equipment summary">
        <button type="button" class="kpi <?= $totalItems === 0 ? 'is-zero' : '' ?>" id="kpiAll">
            <span class="lbl">Catalogue items</span>
            <span class="val"><?= (int)$totalItems ?></span>
            <span class="foot"><?= (int)$unavailItems ?> currently unavailable</span>
        </button>
        <button type="button" class="kpi <?= $availableUnits === 0 ? 'is-zero' : '' ?>" id="kpiAvail">
            <span class="lbl">Available units</span>
            <span class="val ok"><?= (int)$availableUnits ?></span>
            <span class="foot">Ready for allocation</span>
        </button>
        <a class="kpi <?= $myAllocUnits === 0 ? 'is-zero' : '' ?>" href="#allocations">
            <span class="lbl">On my project</span>
            <span class="val"><?= (int)$myAllocUnits ?></span>
            <span class="foot">Allocated unit<?= $myAllocUnits === 1 ? '' : 's' ?> on site</span>
        </a>
        <a class="kpi <?= $myPendingReqs === 0 ? 'is-zero' : '' ?>" href="#requests">
            <span class="lbl">Pending requests</span>
            <span class="val <?= $myPendingReqs > 0 ? 'warn' : '' ?>"><?= (int)$myPendingReqs ?></span>
            <span class="foot">Awaiting PM review</span>
        </a>
        <a class="kpi <?= ($maintUnits === 0 && $myOpenMaint === 0) ? 'is-zero' : '' ?>" href="#maintenance">
            <span class="lbl">In maintenance</span>
            <span class="val <?= $maintUnits > 0 ? 'warn' : '' ?>"><?= (int)$maintUnits ?></span>
            <span class="foot"><?= (int)$myOpenMaint ?> open log<?= $myOpenMaint === 1 ? '' : 's' ?> by you</span>
        </a>
    </section>

    <!-- Equipment catalogue -->
    <section class="card" id="catalogue">
        <div class="card-head">
            <div>
                <h2>Equipment catalogue</h2>
                <p>Live unit counts across available, allocated, maintenance, and unavailable stock</p>
            </div>
        </div>

        <div class="controls no-print">
            <div class="search-box">
                <?= eq_ico('search') ?>
                <label class="sr-only" for="searchInput">Search equipment</label>
                <input type="search" id="searchInput" placeholder="Search name, code, or category…" autocomplete="off">
            </div>
            <div class="controls-group">
                <div class="tabs" role="tablist" aria-label="Filter by availability">
                    <button type="button" class="tab-btn active" data-filter="all">All</button>
                    <button type="button" class="tab-btn" data-filter="available">Available</button>
                    <button type="button" class="tab-btn" data-filter="in_use">In use</button>
                    <button type="button" class="tab-btn" data-filter="under_maintenance">Maintenance</button>
                    <button type="button" class="tab-btn" data-filter="unavailable">Unavailable</button>
                </div>
                <?php if ($categories): ?>
                    <label class="sr-only" for="catSelect">Filter by category</label>
                    <select class="select-ctrl" id="catSelect">
                        <option value="0">All categories</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= (int)$cat['id'] ?>"><?= h($cat['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
                <label class="sr-only" for="sortSelect">Sort equipment</label>
                <select class="select-ctrl" id="sortSelect">
                    <option value="default">Sort: Attention first</option>
                    <option value="name_asc">Sort: Name</option>
                    <option value="code_asc">Sort: Code</option>
                    <option value="avail_desc">Sort: Most available</option>
                </select>
                <div class="view-switches">
                    <button type="button" class="v-btn active" id="btnGridView" title="Grid view" aria-label="Grid view"><?= eq_ico('grid') ?></button>
                    <button type="button" class="v-btn" id="btnTableView" title="List view" aria-label="List view"><?= eq_ico('list') ?></button>
                </div>
            </div>
        </div>

        <!-- Grid view -->
        <div class="eq-grid" id="eqGrid">
            <?php if (!$equipment): ?>
                <div class="empty"><strong>No equipment listed</strong>Equipment added by the administrator will appear here.</div>
            <?php endif; ?>

            <?php foreach ($equipment as $idx => $e):
                $eid   = (int)$e['id'];
                $st    = (string)$e['availability_status'];
                $cls   = eq_cls($st);
                $avail = (int)$e['available_quantity'];
                $alloc = (int)$e['allocated_quantity'];
                $maint = (int)$e['maintenance_quantity'];
                $unav  = (int)$e['unavailable_quantity'];
                $tot   = (int)$e['total_quantity'];
                $code  = (string)($e['equipment_code'] ?? '');
                $catId = (int)($e['category_id'] ?? 0);
                $catNm = (string)($e['category_name'] ?? 'Uncategorised');
                $searchStr = strtolower(trim($e['equipment_name'] . ' ' . $code . ' ' . $catNm));
                $isHit = ($preEquipmentId === $eid);
            ?>
            <article class="eq-card<?= $isHit ? ' highlight' : '' ?>"
                     id="equipment-<?= $eid ?>"
                     data-eid="<?= $eid ?>"
                     data-name="<?= h(strtolower($e['equipment_name'])) ?>"
                     data-code="<?= h(strtolower($code)) ?>"
                     data-search="<?= h($searchStr) ?>"
                     data-cat="<?= $catId ?>"
                     data-status="<?= h($st) ?>"
                     data-avail="<?= $avail ?>"
                     data-order="<?= (int)$idx ?>">
                <div class="eq-stripe <?= h($cls) ?>"></div>
                <div class="eq-body">
                    <div class="eq-top">
                        <div style="min-width:0">
                            <h3 class="eq-title"><?= h($e['equipment_name']) ?></h3>
                            <div class="eq-meta">
                                <?php if ($code !== ''): ?>
                                    <span class="eq-code"><?= eq_ico('tag') ?><?= h($code) ?></span>
                                <?php endif; ?>
                                <span><?= h($catNm) ?></span>
                            </div>
                        </div>
                        <div style="display:flex;align-items:center;gap:4px;flex:none">
                            <span class="pill <?= h($cls) ?>"><?= h(eq_nice($st)) ?></span>
                            <div class="menu-wrap no-print">
                                <button class="menu-btn" type="button" data-menu="menu-<?= $eid ?>" aria-label="Actions for <?= h($e['equipment_name']) ?>" aria-expanded="false" aria-haspopup="true"><?= eq_ico('dots') ?></button>
                                <div class="dropdown" id="menu-<?= $eid ?>" role="menu">
                                    <?php if ($pid && $canRequest): ?>
                                        <button type="button" role="menuitem" class="js-open-request"
                                                data-type="<?= $avail > 0 ? 'allocation' : 'additional' ?>"
                                                data-eq-id="<?= $eid ?>"
                                                data-desc="<?= $avail > 0 ? '' : h($e['equipment_name'] . ' (additional unit)') ?>">
                                            <?= eq_ico('send') ?><?= $avail > 0 ? 'Request allocation' : 'Request additional' ?>
                                        </button>
                                    <?php endif; ?>
                                    <?php if ($canLogMaint): ?>
                                        <button type="button" role="menuitem" class="js-open-maint-add" data-eq-id="<?= $eid ?>">
                                            <?= eq_ico('wrench') ?>Log maintenance
                                        </button>
                                    <?php endif; ?>
                                    <div class="div"></div>
                                    <button type="button" role="menuitem" data-copy="<?= h($code) ?>" <?= $code === '' ? 'disabled' : '' ?>>
                                        <?= eq_ico('copy') ?><?= $code !== '' ? 'Copy code' : 'No code set' ?>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="qty-grid">
                        <div class="qty-cell"><span>Available</span><b class="<?= $avail > 0 ? 'ok' : 'bad' ?>"><?= $avail ?></b></div>
                        <div class="qty-cell"><span>Allocated</span><b class="<?= $alloc > 0 ? 'warn' : '' ?>"><?= $alloc ?></b></div>
                        <div class="qty-cell"><span>Maint.</span><b class="<?= $maint > 0 ? 'warn' : '' ?>"><?= $maint ?></b></div>
                        <div class="qty-cell"><span>Total</span><b><?= $tot ?></b></div>
                    </div>
                    <?php if ($unav > 0): ?>
                        <div class="sub" style="margin-top:-6px;color:var(--err);font-weight:600"><?= $unav ?> unit<?= $unav === 1 ? '' : 's' ?> marked unavailable</div>
                    <?php endif; ?>

                    <div class="eq-foot no-print">
                        <?php if ($pid && $canRequest): ?>
                            <button type="button" class="btn sm js-open-request"
                                    data-type="<?= $avail > 0 ? 'allocation' : 'additional' ?>"
                                    data-eq-id="<?= $eid ?>"
                                    data-desc="<?= $avail > 0 ? '' : h($e['equipment_name'] . ' (additional unit)') ?>">
                                <?= eq_ico('send') ?><?= $avail > 0 ? 'Request' : 'Request more' ?>
                            </button>
                        <?php endif; ?>
                        <?php if ($canLogMaint): ?>
                            <button type="button" class="btn sm line js-open-maint-add" data-eq-id="<?= $eid ?>">
                                <?= eq_ico('wrench') ?>Log maint.
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            </article>
            <?php endforeach; ?>

            <div class="empty" id="noMatch" hidden><strong>No matching equipment</strong>Try a different search, category, or availability filter.</div>
        </div>

        <!-- Table view -->
        <div class="table-wrap cat-table-wrap" id="eqTableWrap">
            <table id="eqTable">
                <thead>
                    <tr>
                        <th>Equipment</th>
                        <th>Category</th>
                        <th>Available</th>
                        <th>Allocated</th>
                        <th>Maint.</th>
                        <th>Unavail.</th>
                        <th>Total</th>
                        <th>Status</th>
                        <th class="no-print">Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($equipment as $idx => $e):
                    $eid   = (int)$e['id'];
                    $st    = (string)$e['availability_status'];
                    $cls   = eq_cls($st);
                    $avail = (int)$e['available_quantity'];
                    $code  = (string)($e['equipment_code'] ?? '');
                    $catId = (int)($e['category_id'] ?? 0);
                    $catNm = (string)($e['category_name'] ?? 'Uncategorised');
                    $searchStr = strtolower(trim($e['equipment_name'] . ' ' . $code . ' ' . $catNm));
                    $isHit = ($preEquipmentId === $eid);
                ?>
                    <tr class="t-row<?= $isHit ? ' highlight' : '' ?>"
                        id="equipment-row-<?= $eid ?>"
                        data-name="<?= h(strtolower($e['equipment_name'])) ?>"
                        data-code="<?= h(strtolower($code)) ?>"
                        data-search="<?= h($searchStr) ?>"
                        data-cat="<?= $catId ?>"
                        data-status="<?= h($st) ?>"
                        data-avail="<?= $avail ?>"
                        data-order="<?= (int)$idx ?>">
                        <td>
                            <strong><?= h($e['equipment_name']) ?></strong>
                            <?php if ($code !== ''): ?><span class="sub" style="font-family:ui-monospace,monospace"><?= h($code) ?></span><?php endif; ?>
                        </td>
                        <td><?= h($catNm) ?></td>
                        <td class="num"><strong style="color:<?= $avail > 0 ? 'var(--ok-ink)' : 'var(--err)' ?>"><?= $avail ?></strong></td>
                        <td class="num"><?= (int)$e['allocated_quantity'] ?></td>
                        <td class="num"><?= (int)$e['maintenance_quantity'] ?></td>
                        <td class="num"><?= (int)$e['unavailable_quantity'] ?></td>
                        <td class="num"><strong><?= (int)$e['total_quantity'] ?></strong></td>
                        <td><span class="pill <?= h($cls) ?>"><?= h(eq_nice($st)) ?></span></td>
                        <td class="no-print">
                            <div class="cell-actions">
                                <?php if ($pid && $canRequest): ?>
                                    <button type="button" class="btn sm js-open-request"
                                            data-type="<?= $avail > 0 ? 'allocation' : 'additional' ?>"
                                            data-eq-id="<?= $eid ?>"
                                            data-desc="<?= $avail > 0 ? '' : h($e['equipment_name'] . ' (additional unit)') ?>">
                                        <?= $avail > 0 ? 'Request' : 'Request more' ?>
                                    </button>
                                <?php endif; ?>
                                <?php if ($canLogMaint): ?>
                                    <button type="button" class="btn sm line js-open-maint-add" data-eq-id="<?= $eid ?>">Maint.</button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                    <tr id="noMatchRow" hidden><td colspan="9" class="empty">No matching equipment.</td></tr>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Allocations on assigned project -->
    <section class="card" id="allocations">
        <div class="card-head">
            <div>
                <h2>Allocated to my project</h2>
                <p><?= $project ? 'Equipment assigned to ' . h($project['project_name']) . '. Returning units updates warehouse availability automatically.' : 'Active allocations appear here once a project is assigned.' ?></p>
            </div>
        </div>
        <?php if (!$pid): ?>
            <p class="empty">No active project assigned yet.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Equipment</th>
                            <th>Quantity</th>
                            <th>Allocated</th>
                            <th>Status</th>
                            <?php if ($canReturn): ?><th class="no-print">Action</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$allocations): ?>
                        <tr><td colspan="<?= $canReturn ? 5 : 4 ?>" class="empty">No equipment has been allocated to this project yet.</td></tr>
                    <?php else: foreach ($allocations as $a):
                        $isAlloc = ($a['status'] === 'allocated');
                    ?>
                        <tr>
                            <td>
                                <strong><?= h($a['equipment_name']) ?></strong>
                                <?php if (!empty($a['equipment_code'])): ?><span class="sub" style="font-family:ui-monospace,monospace"><?= h($a['equipment_code']) ?></span><?php endif; ?>
                            </td>
                            <td class="num"><strong>&times; <?= (int)$a['quantity'] ?></strong></td>
                            <td>
                                <?= h(dtfmt($a['allocated_at'])) ?>
                                <span class="sub"><?= $a['allocated_by_name'] ? 'By ' . h($a['allocated_by_name']) : '' ?><?= $a['request_id'] ? ($a['allocated_by_name'] ? ' · ' : '') . 'Request #' . (int)$a['request_id'] : '' ?></span>
                            </td>
                            <td>
                                <span class="pill <?= h(eq_cls((string)$a['status'])) ?>"><?= h(eq_nice((string)$a['status'])) ?></span>
                                <?php if (!$isAlloc && !empty($a['returned_at'])): ?>
                                    <span class="sub">Returned <?= h(dtfmt($a['returned_at'])) ?></span>
                                <?php endif; ?>
                            </td>
                            <?php if ($canReturn): ?>
                                <td class="no-print">
                                    <?php if ($isAlloc): ?>
                                        <button type="button" class="btn sm line js-open-return"
                                                data-id="<?= (int)$a['id'] ?>"
                                                data-name="<?= h($a['equipment_name']) ?>"
                                                data-qty="<?= (int)$a['quantity'] ?>">
                                            <?= eq_ico('return') ?>Return
                                        </button>
                                    <?php else: ?>
                                        <span class="muted">—</span>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <!-- Equipment requests -->
    <section class="card" id="requests">
        <div class="card-head">
            <div>
                <h2>Equipment requests</h2>
                <p>Track allocation and additional-equipment requests submitted for review</p>
            </div>
            <div class="section-actions no-print">
                <div class="tabs" role="tablist" aria-label="Filter requests">
                    <button type="button" class="tab-btn active js-req-tab" data-req-filter="all">All</button>
                    <button type="button" class="tab-btn js-req-tab" data-req-filter="pending">Pending</button>
                    <button type="button" class="tab-btn js-req-tab" data-req-filter="approved">Approved</button>
                    <button type="button" class="tab-btn js-req-tab" data-req-filter="rejected">Rejected</button>
                </div>
                <?php if ($pid && $canRequest): ?>
                    <button type="button" class="btn sm js-open-request" data-type="allocation"><?= eq_ico('plus') ?>New request</button>
                <?php endif; ?>
            </div>
        </div>
        <div class="table-wrap">
            <table id="reqTable">
                <thead>
                    <tr>
                        <th>Item</th>
                        <th>Type</th>
                        <th>Qty</th>
                        <th>Needed</th>
                        <th>Purpose</th>
                        <th>Status / remarks</th>
                        <?php if ($pid && $canRequest): ?><th class="no-print">Action</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$requests): ?>
                    <tr><td colspan="<?= ($pid && $canRequest) ? 7 : 6 ?>" class="empty">No equipment requests submitted yet.</td></tr>
                <?php else: foreach ($requests as $r):
                    $itemName = $r['equipment_name'] ?: ($r['equipment_description'] ?: 'Unspecified item');
                    $isRejected = ($r['status'] === 'rejected');
                    $isMine = ((int)$r['requested_by'] === $uid);
                ?>
                    <tr data-req-status="<?= h($r['status']) ?>">
                        <td>
                            <strong><?= h($itemName) ?></strong>
                            <?php if ($r['equipment_name'] && !empty($r['equipment_description'])): ?>
                                <span class="sub"><?= h($r['equipment_description']) ?></span>
                            <?php endif; ?>
                            <span class="sub">#<?= (int)$r['id'] ?> · <?= h(dtfmt($r['created_at'])) ?><?= !$isMine && !empty($r['requested_by_name']) ? ' · ' . h($r['requested_by_name']) : '' ?></span>
                        </td>
                        <td><span class="pill <?= $r['request_type'] === 'additional' ? 'info' : '' ?>"><?= $r['request_type'] === 'additional' ? 'Additional' : 'Allocation' ?></span></td>
                        <td class="num"><strong><?= (int)$r['quantity_requested'] ?></strong></td>
                        <td class="num"><?= h(dfmt($r['needed_date'])) ?></td>
                        <td style="max-width:240px"><?= h($r['purpose'] ?: '—') ?></td>
                        <td>
                            <span class="pill <?= h(eq_cls((string)$r['status'])) ?>"><?= h(eq_nice((string)$r['status'])) ?></span>
                            <?php if (!empty($r['remarks'])): ?>
                                <span class="sub"><?= h($r['remarks']) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($r['reviewed_by_name'])): ?>
                                <span class="sub">Reviewed by <?= h($r['reviewed_by_name']) ?><?= $r['reviewed_at'] ? ' · ' . h(dtfmt($r['reviewed_at'])) : '' ?></span>
                            <?php endif; ?>
                        </td>
                        <?php if ($pid && $canRequest): ?>
                            <td class="no-print">
                                <?php if ($isRejected && $isMine): ?>
                                    <button type="button" class="btn sm line js-open-request"
                                            data-type="<?= h($r['request_type']) ?>"
                                            data-eq-id="<?= $r['equipment_id'] ? (int)$r['equipment_id'] : '' ?>"
                                            data-desc="<?= h((string)($r['equipment_description'] ?? '')) ?>"
                                            data-qty="<?= (int)$r['quantity_requested'] ?>"
                                            data-needed="<?= ($r['needed_date'] && $r['needed_date'] >= $today) ? h($r['needed_date']) : '' ?>"
                                            data-purpose="<?= h((string)($r['purpose'] ?? '')) ?>"
                                            data-reject-note="<?= h((string)($r['remarks'] ?? 'No remarks left')) ?>">
                                        <?= eq_ico('refresh') ?>Resubmit
                                    </button>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; endif; ?>
                    <tr id="reqNoMatch" hidden><td colspan="<?= ($pid && $canRequest) ? 7 : 6 ?>" class="empty">No requests match this status.</td></tr>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Maintenance log -->
    <section class="card" id="maintenance">
        <div class="card-head">
            <div>
                <h2>Maintenance log</h2>
                <p>Moving maintenance to "In progress" automatically reserves available units until completed or cancelled.</p>
            </div>
            <div class="section-actions no-print">
                <?php if ($maintenanceLogs): ?>
                    <div class="tabs" role="tablist" aria-label="Filter maintenance logs">
                        <button type="button" class="tab-btn active js-maint-tab" data-maint-filter="all">All logs</button>
                        <button type="button" class="tab-btn js-maint-tab" data-maint-filter="mine">My logs</button>
                    </div>
                <?php endif; ?>
                <?php if ($canLogMaint && $equipment): ?>
                    <button type="button" class="btn sm js-open-maint-add"><?= eq_ico('wrench') ?>Log maintenance</button>
                <?php endif; ?>
            </div>
        </div>
        <div class="table-wrap">
            <table id="maintTable">
                <thead>
                    <tr>
                        <th>Equipment</th>
                        <th>Type / details</th>
                        <th>Qty</th>
                        <th>Dates</th>
                        <th>Cost</th>
                        <th>Status</th>
                        <?php if ($canLogMaint && $hasMyMaintLogs): ?><th class="no-print">Action</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$maintenanceLogs): ?>
                    <tr><td colspan="<?= ($canLogMaint && $hasMyMaintLogs) ? 7 : 6 ?>" class="empty">No maintenance records logged yet.</td></tr>
                <?php else: foreach ($maintenanceLogs as $mt):
                    $isMine = ((int)$mt['recorded_by'] === $uid);
                    $canEdit = $canLogMaint && $isMine && in_array($mt['status'], ['scheduled', 'in_progress'], true);
                    $isOverdue = ($mt['next_due_date'] && $mt['next_due_date'] < $today && in_array($mt['status'], ['scheduled', 'in_progress'], true));
                ?>
                    <tr data-maint-owner="<?= $isMine ? 'mine' : 'other' ?>">
                        <td>
                            <strong><?= h($mt['equipment_name']) ?></strong>
                            <?php if (!empty($mt['equipment_code'])): ?><span class="sub" style="font-family:ui-monospace,monospace"><?= h($mt['equipment_code']) ?></span><?php endif; ?>
                        </td>
                        <td style="max-width:250px">
                            <strong><?= h($mt['maintenance_type']) ?></strong>
                            <?php if (!empty($mt['description'])): ?><span class="sub"><?= h($mt['description']) ?></span><?php endif; ?>
                            <span class="sub">Logged by <?= h($mt['recorded_by_name'] ?: 'Unknown') ?></span>
                        </td>
                        <td class="num">&times; <?= (int)$mt['quantity'] ?></td>
                        <td class="num">
                            <?= h(dfmt($mt['maintenance_date'])) ?>
                            <?php if (!empty($mt['next_due_date'])): ?>
                                <span class="sub"<?= $isOverdue ? ' style="color:var(--err);font-weight:700"' : '' ?>>Next: <?= h(dfmt($mt['next_due_date'])) ?><?= $isOverdue ? ' (Overdue)' : '' ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="num"><?= h(peso($mt['cost'])) ?></td>
                        <td><span class="pill <?= h(eq_cls((string)$mt['status'])) ?>"><?= h(eq_nice((string)$mt['status'])) ?></span></td>
                        <?php if ($canLogMaint && $hasMyMaintLogs): ?>
                            <td class="no-print">
                                <?php if ($canEdit): ?>
                                    <button type="button" class="btn sm line js-open-maint-edit"
                                            data-id="<?= (int)$mt['id'] ?>"
                                            data-name="<?= h($mt['equipment_name']) ?>"
                                            data-type="<?= h($mt['maintenance_type']) ?>"
                                            data-qty="<?= (int)$mt['quantity'] ?>"
                                            data-status="<?= h($mt['status']) ?>"
                                            data-mdate="<?= h($mt['maintenance_date']) ?>"
                                            data-next="<?= h((string)($mt['next_due_date'] ?? '')) ?>"
                                            data-cost="<?= h(number_format((float)$mt['cost'], 2, '.', '')) ?>"
                                            data-desc="<?= h((string)($mt['description'] ?? '')) ?>">
                                        Update
                                    </button>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; endif; ?>
                    <tr id="maintNoMatch" hidden><td colspan="<?= ($canLogMaint && $hasMyMaintLogs) ? 7 : 6 ?>" class="empty">You have not logged any maintenance records yet.</td></tr>
                </tbody>
            </table>
        </div>
    </section>
</main>
</div>
</div>

<!-- Modal: Request Equipment -->
<?php if ($pid && $canRequest): ?>
<div class="modal-backdrop no-print" id="reqModal" role="dialog" aria-modal="true" aria-labelledby="reqModalTitle">
    <div class="modal">
        <div class="modal-head">
            <h3 id="reqModalTitle">Request equipment</h3>
            <button type="button" class="modal-close" data-close-modal="reqModal" aria-label="Close modal"><?= eq_ico('x') ?></button>
        </div>
        <div class="modal-warn" id="reqRejectNote" hidden></div>
        <form method="post" action="<?= h($formAction) ?>" id="reqForm" class="form-grid">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <input type="hidden" name="do" value="request">
            <input type="hidden" name="project_id" value="<?= (int)$pid ?>">

            <label class="field">
                Request type
                <select name="request_type" id="reqType">
                    <option value="allocation">Allocate from existing stock</option>
                    <option value="additional">Additional unit / item not in catalogue</option>
                </select>
            </label>

            <label class="field">
                Catalogue item <small id="reqEqHint">(required for allocation)</small>
                <select name="equipment_id" id="reqEqId">
                    <option value="">Not in catalogue / select equipment…</option>
                    <?php foreach ($equipment as $e): ?>
                        <option value="<?= (int)$e['id'] ?>" data-avail="<?= (int)$e['available_quantity'] ?>">
                            <?= h($e['equipment_name']) ?> (<?= (int)$e['available_quantity'] ?> available)
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label class="field" id="reqDescWrap" hidden>
                Equipment description <small>(required if no catalogue item selected)</small>
                <input type="text" name="equipment_description" id="reqDesc" maxlength="255" placeholder="e.g. Second tower crane (additional unit)">
            </label>

            <div class="form-row">
                <label class="field">
                    Quantity needed
                    <input type="number" name="quantity_requested" id="reqQty" min="1" max="100000" step="1" value="1" required>
                </label>
                <label class="field">
                    Needed date <small>(optional)</small>
                    <input type="date" name="needed_date" id="reqNeeded" min="<?= h($today) ?>">
                </label>
            </div>

            <div class="modal-err" id="reqStockWarn" hidden></div>

            <label class="field">
                Purpose
                <textarea name="purpose" id="reqPurpose" maxlength="1000" placeholder="Where and why is this equipment needed?" required></textarea>
            </label>

            <div class="modal-actions">
                <button type="button" class="btn line" data-close-modal="reqModal">Cancel</button>
                <button type="submit" class="btn" id="reqSubmit">Submit request</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- Modal: Return Allocation -->
<?php if ($pid && $canReturn): ?>
<div class="modal-backdrop no-print" id="returnModal" role="dialog" aria-modal="true" aria-labelledby="returnModalTitle">
    <div class="modal">
        <div class="modal-head">
            <h3 id="returnModalTitle">Return allocated equipment</h3>
            <button type="button" class="modal-close" data-close-modal="returnModal" aria-label="Close modal"><?= eq_ico('x') ?></button>
        </div>
        <div class="modal-summary">
            <strong id="retEqName">—</strong>
            <span id="retDetails">—</span>
        </div>
        <p class="modal-note">Marking this allocation as returned puts the units back into warehouse available stock automatically.</p>
        <form method="post" action="<?= h($formAction) ?>" id="returnForm" class="form-grid">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <input type="hidden" name="do" value="return">
            <input type="hidden" name="project_id" value="<?= (int)$pid ?>">
            <input type="hidden" name="allocation_id" id="retAllocId" value="">
            <div class="modal-actions">
                <button type="button" class="btn line" data-close-modal="returnModal">Cancel</button>
                <button type="submit" class="btn" id="retSubmit">Confirm return</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- Modal: Log Maintenance -->
<?php if ($canLogMaint && $equipment): ?>
<div class="modal-backdrop no-print" id="maintAddModal" role="dialog" aria-modal="true" aria-labelledby="maintAddTitle">
    <div class="modal">
        <div class="modal-head">
            <h3 id="maintAddTitle">Log equipment maintenance</h3>
            <button type="button" class="modal-close" data-close-modal="maintAddModal" aria-label="Close modal"><?= eq_ico('x') ?></button>
        </div>
        <form method="post" action="<?= h($formAction) ?>" id="maintAddForm" class="form-grid">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <input type="hidden" name="do" value="maint_add">
            <?php if ($pid): ?><input type="hidden" name="project_id" value="<?= (int)$pid ?>"><?php endif; ?>

            <label class="field">
                Equipment
                <select name="equipment_id" id="maEqId" required>
                    <option value="">Select equipment…</option>
                    <?php foreach ($equipment as $e): ?>
                        <option value="<?= (int)$e['id'] ?>" data-avail="<?= (int)$e['available_quantity'] ?>" data-total="<?= (int)$e['total_quantity'] ?>">
                            <?= h($e['equipment_name']) ?> (<?= (int)$e['available_quantity'] ?> avail. / <?= (int)$e['total_quantity'] ?> total)
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <div class="form-row">
                <label class="field">
                    Quantity
                    <input type="number" name="quantity" id="maQty" min="1" step="1" value="1" required>
                </label>
                <label class="field">
                    Status
                    <select name="status" id="maStatus">
                        <option value="scheduled">Scheduled</option>
                        <option value="in_progress">In progress</option>
                        <option value="completed">Completed</option>
                    </select>
                </label>
            </div>

            <div class="modal-err" id="maStockWarn" hidden></div>

            <label class="field">
                Maintenance type
                <input type="text" name="maintenance_type" maxlength="100" placeholder="e.g. Hydraulic service, oil change" required>
            </label>

            <div class="form-row">
                <label class="field">
                    Maintenance date
                    <input type="date" name="maintenance_date" id="maDate" value="<?= h($today) ?>" required>
                </label>
                <label class="field">
                    Next due date <small>(optional)</small>
                    <input type="date" name="next_due_date" id="maNext">
                </label>
            </div>

            <label class="field">
                Estimated / actual cost (₱)
                <input type="number" name="cost" min="0" step="0.01" value="0.00" inputmode="decimal">
            </label>

            <label class="field">
                Description <small>(optional)</small>
                <textarea name="description" maxlength="2000" placeholder="Work performed or parts needed…"></textarea>
            </label>

            <div class="modal-actions">
                <button type="button" class="btn line" data-close-modal="maintAddModal">Cancel</button>
                <button type="submit" class="btn" id="maSubmit">Save log</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Update Maintenance -->
<div class="modal-backdrop no-print" id="maintEditModal" role="dialog" aria-modal="true" aria-labelledby="maintEditTitle">
    <div class="modal">
        <div class="modal-head">
            <h3 id="maintEditTitle">Update maintenance log</h3>
            <button type="button" class="modal-close" data-close-modal="maintEditModal" aria-label="Close modal"><?= eq_ico('x') ?></button>
        </div>
        <div class="modal-summary">
            <strong id="meTitle">—</strong>
            <span id="meDetails">—</span>
        </div>
        <form method="post" action="<?= h($formAction) ?>" id="maintEditForm" class="form-grid">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <input type="hidden" name="do" value="maint_update">
            <?php if ($pid): ?><input type="hidden" name="project_id" value="<?= (int)$pid ?>"><?php endif; ?>
            <input type="hidden" name="maintenance_id" id="meId" value="">

            <div class="form-row">
                <label class="field">
                    Status
                    <select name="status" id="meStatus">
                        <option value="scheduled">Scheduled</option>
                        <option value="in_progress">In progress</option>
                        <option value="completed">Completed</option>
                        <option value="cancelled">Cancelled</option>
                    </select>
                </label>
                <label class="field">
                    Cost (₱)
                    <input type="number" name="cost" id="meCost" min="0" step="0.01" inputmode="decimal">
                </label>
            </div>

            <label class="field">
                Next due date <small>(optional)</small>
                <input type="date" name="next_due_date" id="meNext">
            </label>

            <label class="field">
                Description <small>(optional)</small>
                <textarea name="description" id="meDesc" maxlength="2000"></textarea>
            </label>

            <p class="modal-note">Setting status to Completed or Cancelled closes the record and returns any reserved units back to available stock.</p>

            <div class="modal-actions">
                <button type="button" class="btn line" data-close-modal="maintEditModal">Cancel</button>
                <button type="submit" class="btn" id="meSubmit">Save update</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
(() => {
  /* ---- toast & flash dismiss ---- */
  const toast = (msg) => {
    const el = document.createElement('div');
    el.className = 'toast';
    el.textContent = msg;
    document.body.appendChild(el);
    setTimeout(() => el.remove(), 1900);
  };
  document.addEventListener('click', (e) => {
    const x = e.target.closest('.msg-close');
    if (x) {
      const m = x.closest('.msg');
      if (m) m.remove();
    }
  });

  /* ---- modals ---- */
  const openModal = (id) => {
    const el = document.getElementById(id);
    if (!el) return;
    closeMenus();
    el.classList.add('open');
    const first = el.querySelector('select, input:not([type="hidden"]), textarea');
    if (first) setTimeout(() => first.focus(), 40);
  };
  const closeModal = (id) => {
    const el = document.getElementById(id);
    if (el) el.classList.remove('open');
  };
  const closeAllModals = () => {
    document.querySelectorAll('.modal-backdrop.open').forEach((m) => m.classList.remove('open'));
  };
  document.addEventListener('click', (e) => {
    const closeBtn = e.target.closest('[data-close-modal]');
    if (closeBtn) closeModal(closeBtn.dataset.closeModal);
    if (e.target.classList.contains('modal-backdrop')) e.target.classList.remove('open');
  });

  /* ---- dropdown menus ---- */
  const closeMenus = () => {
    document.querySelectorAll('.dropdown.show').forEach((d) => {
      d.classList.remove('show', 'fixed');
      d.style.top = d.style.left = '';
    });
    document.querySelectorAll('.menu-btn').forEach((b) => b.setAttribute('aria-expanded', 'false'));
    document.querySelectorAll('.eq-card').forEach((c) => { c.style.zIndex = ''; });
  };
  document.addEventListener('click', (e) => {
    const cp = e.target.closest('[data-copy]');
    if (cp) {
      const val = cp.dataset.copy || '';
      if (!val) return;
      if (navigator.clipboard) {
        navigator.clipboard.writeText(val).then(() => toast('Copied ' + val), () => toast(val));
      } else {
        toast(val);
      }
      closeMenus();
      return;
    }
    const btn = e.target.closest('.menu-btn');
    if (btn) {
      const dd = document.getElementById(btn.dataset.menu);
      if (!dd) return;
      const wasOpen = dd.classList.contains('show');
      closeMenus();
      if (!wasOpen) {
        dd.classList.add('show');
        btn.setAttribute('aria-expanded', 'true');
        const card = btn.closest('.eq-card');
        if (card) card.style.zIndex = '40';
      }
      return;
    }
    if (!e.target.closest('.dropdown')) closeMenus();
  });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      closeMenus();
      closeAllModals();
    }
  });
  window.addEventListener('resize', closeMenus);

  /* ---- catalogue search, filter, sort, view ---- */
  const grid       = document.getElementById('eqGrid');
  const tableWrap  = document.getElementById('eqTableWrap');
  const tableBody  = document.querySelector('#eqTable tbody');
  const searchEl   = document.getElementById('searchInput');
  const catEl      = document.getElementById('catSelect');
  const sortEl     = document.getElementById('sortSelect');
  const noMatch    = document.getElementById('noMatch');
  const noMatchRow = document.getElementById('noMatchRow');
  const btnGrid    = document.getElementById('btnGridView');
  const btnTable   = document.getElementById('btnTableView');
  const filterTabs = document.querySelectorAll('#catalogue .tab-btn[data-filter]');
  let activeFilter = 'all';

  const compareItems = (a, b, mode) => {
    if (mode === 'name_asc') return a.dataset.name.localeCompare(b.dataset.name);
    if (mode === 'code_asc') return (a.dataset.code || '~').localeCompare(b.dataset.code || '~') || a.dataset.name.localeCompare(b.dataset.name);
    if (mode === 'avail_desc') return (+b.dataset.avail) - (+a.dataset.avail) || a.dataset.name.localeCompare(b.dataset.name);
    return (+a.dataset.order) - (+b.dataset.order);
  };

  const applyFilters = () => {
    if (!grid) return;
    const q   = (searchEl ? searchEl.value : '').trim().toLowerCase();
    const cat = catEl ? catEl.value : '0';
    const mode = sortEl ? sortEl.value : 'default';

    const cards = Array.from(grid.querySelectorAll('.eq-card'));
    let shown = 0;
    cards.forEach((c) => {
      const ok = (activeFilter === 'all' || c.dataset.status === activeFilter)
              && (cat === '0' || c.dataset.cat === cat)
              && (!q || (c.dataset.search || '').includes(q));
      c.style.display = ok ? '' : 'none';
      if (ok) shown++;
    });
    cards.sort((a, b) => compareItems(a, b, mode)).forEach((c) => grid.insertBefore(c, noMatch));
    if (noMatch) noMatch.hidden = shown !== 0 || cards.length === 0;

    if (tableBody) {
      const trs = Array.from(tableBody.querySelectorAll('.t-row'));
      let rShown = 0;
      trs.forEach((r) => {
        const ok = (activeFilter === 'all' || r.dataset.status === activeFilter)
                && (cat === '0' || r.dataset.cat === cat)
                && (!q || (r.dataset.search || '').includes(q));
        r.style.display = ok ? '' : 'none';
        if (ok) rShown++;
      });
      trs.sort((a, b) => compareItems(a, b, mode)).forEach((r) => tableBody.insertBefore(r, noMatchRow));
      if (noMatchRow) noMatchRow.hidden = rShown !== 0 || trs.length === 0;
    }
  };

  const setFilter = (f) => {
    activeFilter = f;
    filterTabs.forEach((b) => b.classList.toggle('active', b.dataset.filter === f));
    applyFilters();
  };

  filterTabs.forEach((b) => b.addEventListener('click', () => setFilter(b.dataset.filter || 'all')));
  if (searchEl) searchEl.addEventListener('input', applyFilters);
  if (catEl) catEl.addEventListener('change', applyFilters);
  if (sortEl) sortEl.addEventListener('change', applyFilters);

  const kpiAll = document.getElementById('kpiAll');
  const kpiAvail = document.getElementById('kpiAvail');
  if (kpiAll) kpiAll.addEventListener('click', () => { setFilter('all'); document.getElementById('catalogue')?.scrollIntoView({ behavior: 'smooth' }); });
  if (kpiAvail) kpiAvail.addEventListener('click', () => { setFilter('available'); document.getElementById('catalogue')?.scrollIntoView({ behavior: 'smooth' }); });

  const setView = (type) => {
    const isTable = type === 'table';
    if (grid) grid.classList.toggle('hide', isTable);
    if (tableWrap) tableWrap.classList.toggle('show', isTable);
    if (btnGrid) btnGrid.classList.toggle('active', !isTable);
    if (btnTable) btnTable.classList.toggle('active', isTable);
    try { localStorage.setItem('archion_staff_equipment_view', type); } catch (e) {}
  };
  if (btnGrid) btnGrid.addEventListener('click', () => setView('grid'));
  if (btnTable) btnTable.addEventListener('click', () => setView('table'));
  try { if (localStorage.getItem('archion_staff_equipment_view') === 'table') setView('table'); } catch (e) {}
  applyFilters();

  /* ---- request table status tabs ---- */
  const reqTabs = document.querySelectorAll('.js-req-tab');
  const reqRows = document.querySelectorAll('#reqTable tbody tr[data-req-status]');
  const reqNoMatch = document.getElementById('reqNoMatch');
  reqTabs.forEach((tab) => {
    tab.addEventListener('click', () => {
      const f = tab.dataset.reqFilter || 'all';
      reqTabs.forEach((t) => t.classList.toggle('active', t === tab));
      let shown = 0;
      reqRows.forEach((tr) => {
        const vis = f === 'all' || tr.dataset.reqStatus === f;
        tr.hidden = !vis;
        if (vis) shown++;
      });
      if (reqNoMatch) reqNoMatch.hidden = reqRows.length === 0 || shown > 0;
    });
  });

  /* ---- maintenance table owner tabs ---- */
  const maintTabs = document.querySelectorAll('.js-maint-tab');
  const maintRows = document.querySelectorAll('#maintTable tbody tr[data-maint-owner]');
  const maintNoMatch = document.getElementById('maintNoMatch');
  maintTabs.forEach((tab) => {
    tab.addEventListener('click', () => {
      const f = tab.dataset.maintFilter || 'all';
      maintTabs.forEach((t) => t.classList.toggle('active', t === tab));
      let shown = 0;
      maintRows.forEach((tr) => {
        const vis = f === 'all' || tr.dataset.maintOwner === 'mine';
        tr.hidden = !vis;
        if (vis) shown++;
      });
      if (maintNoMatch) maintNoMatch.hidden = maintRows.length === 0 || shown > 0;
    });
  });

  /* ---- Request modal dynamic checks ---- */
  const reqType       = document.getElementById('reqType');
  const reqEqId       = document.getElementById('reqEqId');
  const reqEqHint     = document.getElementById('reqEqHint');
  const reqDescWrap   = document.getElementById('reqDescWrap');
  const reqDesc       = document.getElementById('reqDesc');
  const reqQty        = document.getElementById('reqQty');
  const reqNeeded     = document.getElementById('reqNeeded');
  const reqPurpose    = document.getElementById('reqPurpose');
  const reqStockWarn  = document.getElementById('reqStockWarn');
  const reqRejectNote = document.getElementById('reqRejectNote');
  const reqSubmit     = document.getElementById('reqSubmit');

  const syncReqUI = () => {
    if (!reqType || !reqEqId || !reqDescWrap || !reqStockWarn || !reqSubmit) return;
    const isAdd = reqType.value === 'additional';
    reqDescWrap.hidden = !isAdd;
    reqEqId.required = !isAdd;
    if (reqDesc) reqDesc.required = isAdd && !reqEqId.value;
    if (reqEqHint) reqEqHint.textContent = isAdd ? '(optional — link to catalogue item)' : '(required for allocation)';

    reqStockWarn.hidden = true;
    reqStockWarn.textContent = '';
    reqSubmit.disabled = false;

    if (!isAdd && reqEqId.value) {
      const opt = reqEqId.options[reqEqId.selectedIndex];
      const avail = parseInt(opt?.dataset.avail || '0', 10);
      const qty = parseInt(reqQty?.value || '1', 10) || 0;
      if (avail <= 0) {
        reqStockWarn.hidden = false;
        reqStockWarn.textContent = 'No units available for allocation. Switch to "Additional unit / item not in catalogue".';
        reqSubmit.disabled = true;
      } else if (qty > avail) {
        reqStockWarn.hidden = false;
        reqStockWarn.textContent = `Only ${avail} unit(s) currently available. Lower the quantity or switch to an additional request.`;
        reqSubmit.disabled = true;
      }
    }
  };

  if (reqType) reqType.addEventListener('change', syncReqUI);
  if (reqEqId) reqEqId.addEventListener('change', syncReqUI);
  if (reqQty)  reqQty.addEventListener('input', syncReqUI);

  document.addEventListener('click', (e) => {
    const btn = e.target.closest('.js-open-request');
    if (!btn || !reqType) return;
    reqType.value = btn.dataset.type || 'allocation';
    if (reqEqId) reqEqId.value = btn.dataset.eqId || '';
    if (reqDesc) reqDesc.value = btn.dataset.desc || '';
    if (reqQty) reqQty.value = btn.dataset.qty || '1';
    if (reqNeeded) reqNeeded.value = btn.dataset.needed || '';
    if (reqPurpose) reqPurpose.value = btn.dataset.purpose || '';
    if (reqRejectNote) {
      const note = btn.dataset.rejectNote || '';
      reqRejectNote.hidden = !note;
      reqRejectNote.textContent = note ? 'Previous PM remarks: ' + note : '';
    }
    syncReqUI();
    openModal('reqModal');
  });

  /* ---- Return modal ---- */
  const retAllocId = document.getElementById('retAllocId');
  const retEqName  = document.getElementById('retEqName');
  const retDetails = document.getElementById('retDetails');
  document.addEventListener('click', (e) => {
    const btn = e.target.closest('.js-open-return');
    if (!btn || !retAllocId) return;
    retAllocId.value = btn.dataset.id || '';
    if (retEqName) retEqName.textContent = btn.dataset.name || 'Equipment';
    if (retDetails) retDetails.textContent = `Allocation #${btn.dataset.id || ''} · Quantity: ${btn.dataset.qty || '0'}`;
    openModal('returnModal');
  });

  /* ---- Maintenance add modal + stock guard ---- */
  const maEqId      = document.getElementById('maEqId');
  const maQty       = document.getElementById('maQty');
  const maStatus    = document.getElementById('maStatus');
  const maStockWarn = document.getElementById('maStockWarn');
  const maSubmit    = document.getElementById('maSubmit');

  const syncMaintAddUI = () => {
    if (!maEqId || !maQty || !maStatus || !maStockWarn || !maSubmit) return;
    maStockWarn.hidden = true;
    maStockWarn.textContent = '';
    maSubmit.disabled = false;
    if (!maEqId.value) return;

    const opt = maEqId.options[maEqId.selectedIndex];
    const avail = parseInt(opt?.dataset.avail || '0', 10);
    const total = parseInt(opt?.dataset.total || '0', 10);
    const qty = parseInt(maQty.value || '1', 10) || 0;
    maQty.max = String(Math.max(1, total));

    if (qty > total) {
      maStockWarn.hidden = false;
      maStockWarn.textContent = `Quantity exceeds total owned units (${total}).`;
      maSubmit.disabled = true;
    } else if (maStatus.value === 'in_progress' && qty > avail) {
      maStockWarn.hidden = false;
      maStockWarn.textContent = `Only ${avail} available unit(s) can be moved into "In progress" right now. Choose "Scheduled" instead.`;
      maSubmit.disabled = true;
    }
  };
  if (maEqId) maEqId.addEventListener('change', syncMaintAddUI);
  if (maQty) maQty.addEventListener('input', syncMaintAddUI);
  if (maStatus) maStatus.addEventListener('change', syncMaintAddUI);

  document.addEventListener('click', (e) => {
    const btn = e.target.closest('.js-open-maint-add');
    if (!btn || !maEqId) return;
    const form = document.getElementById('maintAddForm');
    if (form) form.reset();
    maEqId.value = btn.dataset.eqId || '';
    syncMaintAddUI();
    openModal('maintAddModal');
  });

  /* ---- Maintenance edit modal ---- */
  const meId      = document.getElementById('meId');
  const meTitle   = document.getElementById('meTitle');
  const meDetails = document.getElementById('meDetails');
  const meStatus  = document.getElementById('meStatus');
  const meCost    = document.getElementById('meCost');
  const meNext    = document.getElementById('meNext');
  const meDesc    = document.getElementById('meDesc');

  document.addEventListener('click', (e) => {
    const btn = e.target.closest('.js-open-maint-edit');
    if (!btn || !meId) return;
    meId.value = btn.dataset.id || '';
    if (meTitle) meTitle.textContent = `${btn.dataset.name || 'Equipment'} — ${btn.dataset.type || ''}`;
    if (meDetails) meDetails.textContent = `Log #${btn.dataset.id || ''} · Qty: ${btn.dataset.qty || '1'} · Date: ${btn.dataset.mdate || '—'}`;
    if (meStatus) meStatus.value = btn.dataset.status || 'scheduled';
    if (meCost) meCost.value = btn.dataset.cost || '0.00';
    if (meNext) {
      meNext.value = btn.dataset.next || '';
      meNext.min = btn.dataset.mdate || '';
    }
    if (meDesc) meDesc.value = btn.dataset.desc || '';
    openModal('maintEditModal');
  });

  /* ---- prevent double submit ---- */
  [
    ['reqForm', 'reqSubmit', 'Submitting…'],
    ['returnForm', 'retSubmit', 'Returning…'],
    ['maintAddForm', 'maSubmit', 'Saving…'],
    ['maintEditForm', 'meSubmit', 'Saving…'],
  ].forEach(([fid, bid, label]) => {
    const f = document.getElementById(fid);
    const b = document.getElementById(bid);
    if (!f || !b) return;
    f.addEventListener('submit', () => {
      if (!f.checkValidity()) return;
      b.disabled = true;
      b.textContent = label;
    });
  });

  <?php if ($preEquipmentId > 0): ?>
  const hitCard = document.getElementById('equipment-<?= (int)$preEquipmentId ?>');
  const hitRow  = document.getElementById('equipment-row-<?= (int)$preEquipmentId ?>');
  const isTableMode = tableWrap && tableWrap.classList.contains('show');
  const target = isTableMode ? hitRow : hitCard;
  if (target) target.scrollIntoView({ behavior: 'smooth', block: 'center' });
  <?php elseif ($openNewModal): ?>
  syncReqUI();
  openModal('reqModal');
  <?php endif; ?>
})();
</script>
</body>
</html>