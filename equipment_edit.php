<?php
/*
 * ARCHION admin equipment edit (FR-03)
 * Updates core equipment metadata and stock levels inside a row-locked
 * transaction, protecting trigger-managed allocated and maintenance counts,
 * and logs changes to audit_log.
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
if (!function_exists('equipment_state')) {
    function equipment_state(string $avail): array {
        return match ($avail) {
            'under_maintenance' => ['needs_attention', 'warn', 'Under Maintenance'],
            'unavailable'       => ['needs_attention', 'bad',  'Unavailable'],
            'in_use'            => ['in_use',          'warn', 'In Use'],
            default             => ['available',       'ok',   'Available'],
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
            'arrow-left'  => '<path d="M19 12H5M12 19l-7-7 7-7"/>',
            'arrow-right' => '<path d="M5 12h14M12 5l7 7-7 7"/>',
            'eye'         => '<path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/>',
            'edit'        => '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4z"/>',
            'wrench'      => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
            'link'        => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
            'tag'         => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.83z"/><line x1="7" y1="7" x2="7.01" y2="7"/>',
            'calendar'    => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
            'location'    => '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>',
            'history'     => '<path d="M3 12a9 9 0 1 0 9-9 9 9 0 0 0-6.36 2.64L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l4 2"/>',
            'save'        => '<path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/>',
            'lock'        => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
        ];
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
    }
}

/* ------------------------------------------------------------------
 * Resolve the equipment ID.
 * ------------------------------------------------------------------ */
$eid = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$eid || $eid <= 0) {
    $eid = filter_input(INPUT_POST, 'equipment_id', FILTER_VALIDATE_INT);
}
if (!$eid || $eid <= 0) {
    header('Location: equipment.php');
    exit;
}

$allowedStatuses = [
    'available'         => 'Available',
    'in_use'            => 'In Use',
    'under_maintenance' => 'Under Maintenance',
    'unavailable'       => 'Unavailable',
];

$flashError = '';
$flashOk    = '';
$flashInfo  = '';
$dbErrors   = [];
$actorId    = (int)($user['id'] ?? 0);
$sessionOn  = (session_status() === PHP_SESSION_ACTIVE);

/* ---- CSRF token (when PHP session is active) ---- */
$csrfToken = '';
if ($sessionOn) {
    if (empty($_SESSION['eq_edit_csrf'])) {
        $_SESSION['eq_edit_csrf'] = bin2hex(random_bytes(32));
    }
    $csrfToken = (string)$_SESSION['eq_edit_csrf'];

    if (!empty($_SESSION['eq_edit_flash_ok'])) {
        $flashOk = (string)$_SESSION['eq_edit_flash_ok'];
        unset($_SESSION['eq_edit_flash_ok']);
    }
    if (!empty($_SESSION['eq_edit_flash_info'])) {
        $flashInfo = (string)$_SESSION['eq_edit_flash_info'];
        unset($_SESSION['eq_edit_flash_info']);
    }
}
if (!$flashOk && !$flashInfo && ($_GET['saved'] ?? '') === '1') {
    $flashOk = 'Equipment record updated successfully.';
}

/* ---- preserve user input on validation failure ---- */
$submittedForm = null;

/* ------------------------------------------------------------------
 * Handle POST update
 * ------------------------------------------------------------------ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nameInput   = trim((string)($_POST['equipment_name'] ?? ''));
    $codeRaw     = trim((string)($_POST['equipment_code'] ?? ''));
    $catRaw      = trim((string)($_POST['category_id'] ?? ''));
    $statusInput = trim((string)($_POST['availability_status'] ?? ''));
    $totalRaw    = trim((string)($_POST['total_quantity'] ?? ''));
    $unavailRaw  = trim((string)($_POST['unavailable_quantity'] ?? ''));

    $submittedForm = [
        'equipment_name'       => $nameInput,
        'equipment_code'       => $codeRaw,
        'category_id'          => $catRaw,
        'availability_status'  => $statusInput,
        'total_quantity'       => $totalRaw,
        'unavailable_quantity' => $unavailRaw,
    ];

    $pdo = null;
    try {
        if ($sessionOn) {
            $postedToken = (string)($_POST['csrf_token'] ?? '');
            if ($postedToken === '' || !hash_equals($csrfToken, $postedToken)) {
                throw new RuntimeException('Invalid or expired form session. Please refresh and try again.');
            }
        }

        if ($nameInput === '') {
            throw new RuntimeException('Equipment name is required.');
        }
        if (mb_strlen($nameInput) > 150) {
            throw new RuntimeException('Equipment name must be 150 characters or fewer.');
        }
        if (mb_strlen($codeRaw) > 60) {
            throw new RuntimeException('Equipment code must be 60 characters or fewer.');
        }
        if (!array_key_exists($statusInput, $allowedStatuses)) {
            throw new RuntimeException('Please select a valid availability status.');
        }
        if ($totalRaw === '' || filter_var($totalRaw, FILTER_VALIDATE_INT) === false) {
            throw new RuntimeException('Total quantity must be a whole number.');
        }
        if ($unavailRaw === '' || filter_var($unavailRaw, FILTER_VALIDATE_INT) === false) {
            throw new RuntimeException('Unavailable quantity must be a whole number.');
        }

        $newCode    = $codeRaw !== '' ? $codeRaw : null;
        $newTotal   = (int)$totalRaw;
        $newUnavail = (int)$unavailRaw;

        if ($newTotal < 0) {
            throw new RuntimeException('Total quantity cannot be negative.');
        }
        if ($newUnavail < 0) {
            throw new RuntimeException('Unavailable quantity cannot be negative.');
        }

        $newCatId = null;
        if ($catRaw !== '') {
            if (filter_var($catRaw, FILTER_VALIDATE_INT) === false || (int)$catRaw <= 0) {
                throw new RuntimeException('Please select a valid category.');
            }
            $newCatId = (int)$catRaw;
        }

        $pdo = db();
        $pdo->beginTransaction();

        /* Lock the equipment row so concurrent allocations/maintenance stay consistent */
        $lockStmt = $pdo->prepare(
            "SELECT id, equipment_name, equipment_code, category_id, availability_status,
                    total_quantity, available_quantity, allocated_quantity,
                    maintenance_quantity, unavailable_quantity
             FROM equipment
             WHERE id = :id
             FOR UPDATE"
        );
        $lockStmt->execute([':id' => $eid]);
        $locked = $lockStmt->fetch();

        if (!$locked) {
            throw new RuntimeException('Equipment record was not found.');
        }

        /* Ensure equipment_code is unique when provided */
        if ($newCode !== null) {
            $dupStmt = $pdo->prepare(
                "SELECT id, equipment_name
                 FROM equipment
                 WHERE equipment_code = :code AND id <> :id
                 LIMIT 1"
            );
            $dupStmt->execute([':code' => $newCode, ':id' => $eid]);
            $dup = $dupStmt->fetch();
            if ($dup) {
                throw new RuntimeException("Equipment code \"{$newCode}\" is already assigned to {$dup['equipment_name']}.");
            }
        }

        /* Verify category exists if selected and resolve names for audit log */
        $oldCatId   = ($locked['category_id'] !== null && (int)$locked['category_id'] > 0) ? (int)$locked['category_id'] : null;
        $oldCatName = 'Uncategorized';
        $newCatName = 'Uncategorized';

        if ($oldCatId !== null) {
            $cStmt = $pdo->prepare("SELECT name FROM categories WHERE id = :id LIMIT 1");
            $cStmt->execute([':id' => $oldCatId]);
            $oldCatName = (string)($cStmt->fetchColumn() ?: "Category #{$oldCatId}");
        }
        if ($newCatId !== null) {
            $cStmt = $pdo->prepare("SELECT name FROM categories WHERE id = :id LIMIT 1");
            $cStmt->execute([':id' => $newCatId]);
            $foundCat = $cStmt->fetchColumn();
            if ($foundCat === false) {
                throw new RuntimeException('Selected category does not exist.');
            }
            $newCatName = (string)$foundCat;
        }

        /* Enforce stock balance: total = available + allocated + maintenance + unavailable */
        $allocQty = (int)$locked['allocated_quantity'];
        $maintQty = (int)$locked['maintenance_quantity'];
        $newAvail = $newTotal - $allocQty - $maintQty - $newUnavail;

        if ($newAvail < 0) {
            $minTotal = $allocQty + $maintQty + $newUnavail;
            throw new RuntimeException(
                "Total quantity must be at least {$minTotal} to cover allocated ({$allocQty}), maintenance ({$maintQty}), and unavailable ({$newUnavail}) units."
            );
        }

        /* Detect actual changes for clean audit logging */
        $oldName   = (string)$locked['equipment_name'];
        $oldCode   = ($locked['equipment_code'] !== null && trim((string)$locked['equipment_code']) !== '')
                        ? trim((string)$locked['equipment_code'])
                        : null;
        $oldStatus = (string)$locked['availability_status'];
        $oldTotal  = (int)$locked['total_quantity'];
        $oldAvail  = (int)$locked['available_quantity'];
        $oldUnavail = (int)$locked['unavailable_quantity'];

        $changes = [];
        if ($oldName !== $nameInput) {
            $changes[] = "name ({$oldName} → {$nameInput})";
        }
        if ($oldCode !== $newCode) {
            $changes[] = "code (" . ($oldCode ?? 'none') . " → " . ($newCode ?? 'none') . ")";
        }
        if ($oldCatId !== $newCatId) {
            $changes[] = "category ({$oldCatName} → {$newCatName})";
        }
        if ($oldStatus !== $statusInput) {
            $changes[] = "status (" . nice($oldStatus) . " → " . nice($statusInput) . ")";
        }
        if ($oldTotal !== $newTotal) {
            $changes[] = "total_quantity ({$oldTotal} → {$newTotal})";
        }
        if ($oldUnavail !== $newUnavail) {
            $changes[] = "unavailable_quantity ({$oldUnavail} → {$newUnavail})";
        }
        if ($oldAvail !== $newAvail) {
            $changes[] = "available_quantity ({$oldAvail} → {$newAvail})";
        }

        if (!$changes) {
            $pdo->commit();
            if ($sessionOn) {
                $_SESSION['eq_edit_flash_info'] = 'No changes were made to this equipment record.';
                header('Location: equipment_edit.php?id=' . $eid);
                exit;
            }
            $flashInfo = 'No changes were made to this equipment record.';
            $submittedForm = null;
        } else {
            $upd = $pdo->prepare(
                "UPDATE equipment
                 SET equipment_name       = :name,
                     equipment_code       = :code,
                     category_id          = :cid,
                     availability_status  = :status,
                     total_quantity       = :total,
                     available_quantity   = :avail,
                     unavailable_quantity = :unavail,
                     updated_at           = NOW()
                 WHERE id = :id"
            );
            $upd->execute([
                ':name'    => $nameInput,
                ':code'    => $newCode,
                ':cid'     => $newCatId,
                ':status'  => $statusInput,
                ':total'   => $newTotal,
                ':avail'   => $newAvail,
                ':unavail' => $newUnavail,
                ':id'      => $eid,
            ]);

            $remark = "Updated {$nameInput}: " . implode(', ', $changes);
            if (function_exists('audit_log')) {
                audit_log($actorId ?: null, 'Edit equipment', 'equipment', $eid, $remark);
            } else {
                $aud = $pdo->prepare(
                    "INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks, ip_address)
                     VALUES (:uid, 'Edit equipment', 'equipment', :rid, :rem, :ip)"
                );
                $aud->execute([
                    ':uid' => $actorId ?: null,
                    ':rid' => $eid,
                    ':rem' => $remark,
                    ':ip'  => $_SERVER['REMOTE_ADDR'] ?? null,
                ]);
            }

            $pdo->commit();

            if ($sessionOn) {
                $_SESSION['eq_edit_flash_ok'] = $remark . '.';
            }
            header('Location: equipment_edit.php?id=' . $eid . '&saved=1');
            exit;
        }
    } catch (Throwable $e) {
        if ($pdo && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

/* ------------------------------------------------------------------
 * SQL definitions (for SQL inspector panel)
 * ------------------------------------------------------------------ */
$Q = [
    'equipment' => ['op' => 'Reads', 'tables' => ['equipment', 'categories', 'equipment_allocations', 'projects'], 'sql' => trim(<<<SQL
SELECT e.*,
       e.equipment_code AS asset_code,
       c.name AS category_name,
       ea.id AS allocation_id,
       ea.quantity AS allocated_qty,
       ea.allocated_at,
       p.id AS project_id,
       p.project_name,
       p.status AS project_status,
       p.location AS project_location
FROM equipment e
LEFT JOIN categories c ON c.id = e.category_id
LEFT JOIN equipment_allocations ea
       ON ea.equipment_id = e.id AND ea.status = 'allocated'
LEFT JOIN projects p ON p.id = ea.project_id
WHERE e.id = {$eid}
LIMIT 1
SQL)],

    'categories' => ['op' => 'Reads', 'tables' => ['categories'], 'sql' => trim(<<<'SQL'
SELECT id, name
FROM categories
ORDER BY name ASC
SQL)],

    'update_equipment' => ['op' => 'Writes', 'tables' => ['equipment', 'audit_log'], 'sql' => trim(<<<'SQL'
UPDATE equipment
SET equipment_name       = :name,
    equipment_code       = :code,
    category_id          = :cid,
    availability_status  = :status,
    total_quantity       = :total,
    available_quantity   = :avail,
    unavailable_quantity = :unavail,
    updated_at           = NOW()
WHERE id = :id
SQL)],

    'maintenance_count' => ['op' => 'Reads', 'tables' => ['equipment_maintenance'], 'sql' => trim(<<<SQL
SELECT COUNT(*) AS total_logs
FROM equipment_maintenance
WHERE equipment_id = {$eid}
SQL)],

    'audit' => ['op' => 'Reads', 'tables' => ['audit_log', 'users'], 'sql' => trim(<<<SQL
SELECT a.action, a.entity_name, a.remarks, a.created_at, u.full_name
FROM audit_log a
LEFT JOIN users u ON u.id = a.user_id
WHERE a.entity_name = 'equipment' AND a.record_id = {$eid}
ORDER BY a.id DESC
LIMIT 8
SQL)],
];

if (!function_exists('sqlbtn')) {
    function sqlbtn(): string {
        return '<button class="sqlbtn" type="button" aria-expanded="false" title="Show the SQL behind this section">' . ico('code') . 'SQL</button>';
    }
}
if (!function_exists('sqlbox')) {
    function sqlbox(string ...$keys): string {
        global $Q;
        $o = '<div class="sql">';
        foreach ($keys as $k) {
            $t  = $Q[$k]['tables'];
            $op = $Q[$k]['op'] ?? 'Reads';
            $o .= '<div class="sql-src">' . ico('database') . ' ' . h($op) . ' ' . ($t ? implode(' ', array_map(fn($x) => '<code>' . h($x) . '</code>', $t)) : 'server info') . '</div><pre>' . h($Q[$k]['sql']) . '</pre>';
        }
        return $o . '</div>';
    }
}

/* ------------------------------------------------------------------
 * Load data using prepared statements
 * ------------------------------------------------------------------ */
$equipment        = [];
$categories       = [];
$maintenanceCount = 0;
$audit            = [];

try {
    $stmt = db()->prepare(
        "SELECT e.*,
                e.equipment_code AS asset_code,
                c.name AS category_name,
                ea.id AS allocation_id,
                ea.quantity AS allocated_qty,
                ea.allocated_at,
                p.id AS project_id,
                p.project_name,
                p.status AS project_status,
                p.location AS project_location
         FROM equipment e
         LEFT JOIN categories c ON c.id = e.category_id
         LEFT JOIN equipment_allocations ea
                ON ea.equipment_id = e.id AND ea.status = 'allocated'
         LEFT JOIN projects p ON p.id = ea.project_id
         WHERE e.id = :id
         LIMIT 1"
    );
    $stmt->execute([':id' => $eid]);
    $equipment = $stmt->fetch() ?: [];
} catch (Throwable $e) {
    $dbErrors[] = $e->getMessage();
}

/* ---- 404 handling (matches equipment_details.php) ---- */
if (!$equipment && !$dbErrors) {
    http_response_code(404);
    ?>
    <!DOCTYPE html>
    <html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Equipment not found | ARCHION</title>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
    :root{--lime:#C6E86B;--forest:#0F2019;--ink:#111;--paper:#F6F6F4;--line:#e6e6e2;--muted:#5d6560;--font:'Manrope',system-ui,sans-serif}
    *{margin:0;padding:0;box-sizing:border-box}
    body{font-family:var(--font);background:var(--paper);color:var(--ink);line-height:1.55;min-height:100vh;display:grid;place-items:center;padding:24px}
    .box{max-width:520px;text-align:center;background:#fff;border:1px solid var(--line);border-radius:20px;padding:48px 32px;box-shadow:0 12px 30px rgba(0,0,0,.06)}
    .box h1{font-size:1.8rem;letter-spacing:-.03em;margin-bottom:8px}
    .box p{color:var(--muted);margin-bottom:24px;font-size:.95rem}
    .btn{display:inline-flex;align-items:center;gap:8px;background:var(--lime);color:var(--ink);font-weight:800;font-size:.9rem;padding:11px 20px;border-radius:10px;text-decoration:none;border:none;cursor:pointer}
    .btn:hover{filter:brightness(.95)}
    .btn svg{width:16px;height:16px}
    </style></head><body>
    <div class="box">
      <div style="font-size:3rem;line-height:1;margin-bottom:12px">⚙️</div>
      <h1>Equipment not found</h1>
      <p>This equipment record may have been removed or the link is incorrect.</p>
      <a href="equipment.php" class="btn"><?= ico('arrow-left') ?>Back to equipment</a>
    </div>
    </body></html>
    <?php
    exit;
}

try {
    $categories = db()->query($Q['categories']['sql'])->fetchAll();
} catch (Throwable $e) {
    $dbErrors[] = $e->getMessage();
}

try {
    $mStmt = db()->prepare("SELECT COUNT(*) FROM equipment_maintenance WHERE equipment_id = :id");
    $mStmt->execute([':id' => $eid]);
    $maintenanceCount = (int)$mStmt->fetchColumn();
} catch (Throwable $e) {
    $dbErrors[] = $e->getMessage();
}

try {
    $aStmt = db()->prepare(
        "SELECT a.action, a.entity_name, a.remarks, a.created_at, u.full_name
         FROM audit_log a
         LEFT JOIN users u ON u.id = a.user_id
         WHERE a.entity_name = 'equipment' AND a.record_id = :id
         ORDER BY a.id DESC
         LIMIT 8"
    );
    $aStmt->execute([':id' => $eid]);
    $audit = $aStmt->fetchAll();
} catch (Throwable $e) {
    $dbErrors[] = $e->getMessage();
}

/* ---- form & display values ---- */
$allocQty = (int)($equipment['allocated_quantity'] ?? 0);
$maintQty = (int)($equipment['maintenance_quantity'] ?? 0);

$formData = $submittedForm ?? [
    'equipment_name'       => (string)($equipment['equipment_name'] ?? ''),
    'equipment_code'       => (string)($equipment['equipment_code'] ?? ''),
    'category_id'          => ($equipment['category_id'] ?? null) !== null ? (string)(int)$equipment['category_id'] : '',
    'availability_status'  => (string)($equipment['availability_status'] ?? 'available'),
    'total_quantity'       => (string)(int)($equipment['total_quantity'] ?? 0),
    'unavailable_quantity' => (string)(int)($equipment['unavailable_quantity'] ?? 0),
];

$curTotalNum   = filter_var($formData['total_quantity'], FILTER_VALIDATE_INT) !== false ? (int)$formData['total_quantity'] : 0;
$curUnavailNum = filter_var($formData['unavailable_quantity'], FILTER_VALIDATE_INT) !== false ? (int)$formData['unavailable_quantity'] : 0;
$previewAvail  = $curTotalNum - $allocQty - $maintQty - $curUnavailNum;
$minTotalHtml  = $allocQty + $maintQty + max(0, $curUnavailNum);

$availStatus = (string)($equipment['availability_status'] ?? 'available');
[$statusKey, $badgeCls, $statusLabel] = equipment_state($availStatus);

$eqTitle = (string)($equipment['equipment_name'] ?? 'Equipment');
$year    = date('Y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>Edit <?= h($eqTitle) ?> | ARCHION</title>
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

/* layout & sidebar */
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
.page-head h1{font-size:clamp(1.7rem,3.2vw,2.4rem);font-weight:800;display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.page-head p{color:var(--muted);font-size:.92rem;margin-top:6px}

.split{display:grid;grid-template-columns:minmax(0,1.25fr) minmax(0,.95fr);gap:20px;align-items:start}
@media(max-width:1050px){.split{grid-template-columns:minmax(0,1fr)}}
.side-stack{display:grid;gap:20px}

.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-sm);overflow:hidden}
.card.striped{padding-top:0}
.card-stripe{height:5px;margin:0 -22px 18px;width:calc(100% + 44px)}
.card-stripe.available{background:var(--lime-d)}
.card-stripe.in_use{background:var(--warn)}
.card-stripe.needs_attention{background:var(--err)}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:18px}
.card-head h2{font-size:1.1rem;font-weight:800}
.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}
.head-r{display:flex;align-items:center;gap:8px;flex:none}

.form-grid{display:grid;gap:16px}
.form-row{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
@media(max-width:600px){.form-row{grid-template-columns:minmax(0,1fr)}}
.field{display:flex;flex-direction:column;gap:6px;min-width:0}
.field label{font-size:.76rem;font-weight:800;text-transform:uppercase;letter-spacing:.03em;color:var(--muted);display:flex;align-items:center;gap:6px}
.field label svg{width:13px;height:13px}
.field .hint{font-size:.74rem;color:var(--muted);line-height:1.4}
.ctrl{width:100%;background:var(--paper);border:1px solid var(--line);border-radius:10px;padding:10px 12px;font-size:.9rem;font-weight:600;color:var(--ink);transition:border-color .15s,background .15s}
.ctrl:focus{background:#fff;border-color:var(--forest);outline:none}
.ctrl.mono{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;letter-spacing:.02em}
.ctrl[readonly]{opacity:.75;cursor:not-allowed}

.section-divider{border:none;border-top:1px dashed var(--line);margin:4px 0}
.sub-label{font-size:.8rem;font-weight:800;color:var(--ink);display:flex;align-items:center;gap:6px}
.sub-label small{font-weight:500;color:var(--muted);font-size:.76rem}

.stock-box{
    display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;
    background:var(--paper);border:1px solid var(--line);border-radius:12px;padding:14px;
}
@media(max-width:560px){.stock-box{grid-template-columns:repeat(2,minmax(0,1fr))}}
.stock-box div{display:flex;flex-direction:column;gap:2px}
.stock-box span{font-size:.66rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);display:flex;align-items:center;gap:4px}
.stock-box span svg{width:11px;height:11px}
.stock-box b{font-size:1.1rem;font-weight:800}
.stock-box b.ok{color:var(--ok-ink)}
.stock-box b.warn{color:var(--warn)}
.stock-box b.bad{color:var(--err)}

.inline-warn{display:none;align-items:flex-start;gap:8px;padding:10px 12px;border-radius:8px;background:var(--err-bg);border:1px solid var(--err-border);color:var(--err);font-size:.8rem;font-weight:600}
.inline-warn.show{display:flex}
.inline-warn svg{width:16px;height:16px;flex:none;margin-top:1px}

.asset-badge{
    font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
    background:var(--forest);color:var(--lime);
    padding:2px 8px;border-radius:4px;font-size:.75rem;font-weight:700;letter-spacing:.02em;
}
.chip{display:inline-block;padding:3px 10px;border-radius:999px;font-size:.7rem;font-weight:800;background:var(--grey);color:var(--muted);white-space:nowrap}
.chip.ok{background:var(--ok-bg);color:var(--ok-ink)}
.chip.warn{background:var(--warn-bg);color:var(--warn)}
.chip.bad{background:var(--err-bg);color:var(--err)}
.chip.dark{background:var(--forest);color:var(--lime)}

.kv{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.kv .item{display:flex;flex-direction:column;gap:2px;min-width:0}
.kv .item span{font-size:.7rem;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.03em}
.kv .item b{font-size:.88rem;font-weight:700;color:var(--ink);overflow:hidden;text-overflow:ellipsis}
.kv .item b a{color:var(--forest);text-decoration:underline;text-decoration-color:var(--line)}
.kv .item b a:hover{text-decoration-color:var(--ink)}

.quick-links{display:flex;flex-wrap:wrap;gap:8px;margin-top:16px;padding-top:16px;border-top:1px solid var(--line)}

.rows{display:grid;gap:10px}
.row{display:flex;align-items:flex-start;gap:12px;min-width:0;padding:10px 0;border-bottom:1px dashed var(--line)}
.row:last-child{border-bottom:none;padding-bottom:0}
.row .t{flex:1;min-width:0}
.row .t strong{display:block;font-size:.86rem;font-weight:700;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.row .t small{display:block;color:var(--muted);font-size:.75rem;margin-top:2px;line-height:1.4}
.txn-icon{
    width:34px;height:34px;border-radius:10px;
    display:grid;place-items:center;flex:none;
    background:var(--paper);border:1px solid var(--line);color:var(--muted);
}
.txn-icon svg{width:15px;height:15px}
.txn-icon.bad{background:var(--err-bg);color:var(--err);border-color:var(--err-border)}

.empty{color:var(--muted);font-size:.84rem;padding:18px;border:1px dashed #cfcfca;border-radius:12px;text-align:center;background:var(--paper)}
.msg{display:flex;align-items:flex-start;gap:12px;padding:14px 18px;font-size:.88rem;border-left:4px solid;border-radius:6px;box-shadow:var(--shadow-sm);background:#fff}
.msg svg{width:18px;height:18px;flex:none;margin-top:2px}
.msg.err{color:var(--err);border-color:var(--err);background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err)}
.msg.ok{color:var(--ok-ink);border-color:var(--lime-d);background:var(--ok-bg);border:1px solid var(--lime-d);border-left:4px solid var(--ok-ink)}
.msg.info{color:var(--warn);border-color:var(--warn);background:var(--warn-bg);border:1px solid #f4dfa7;border-left:4px solid var(--warn)}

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
@media(max-width:560px){
  .card{padding:18px}
  .card.striped{padding-top:0}
  .card-stripe{margin:0 -18px 16px;width:calc(100% + 36px)}
  .topbar .pillbtn span{display:none}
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
        <a href="equipment_details.php?id=<?= $eid ?>"><?= h($eqTitle) ?></a>
        <span class="sep">/</span>
        <strong>Edit</strong>
    </div>
    <button class="pillbtn" id="sqlAll" type="button" aria-pressed="false" title="Show the SQL behind every section"><?= ico('code') ?><span>Show SQL</span></button>
</header>

<main class="content">
    <section class="page-head">
        <div>
            <h1>
                Edit Equipment
                <?php if (!empty($equipment['asset_code'])): ?>
                    <code class="asset-badge"><?= h($equipment['asset_code']) ?></code>
                <?php endif; ?>
            </h1>
            <p>Update asset details, category, availability status, and stock counts.</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a class="btn outline" href="equipment_details.php?id=<?= $eid ?>"><?= ico('eye') ?>View Details</a>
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
            <div><strong>Could not save changes:</strong> <?= h($flashError) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($flashOk): ?>
        <div class="msg ok" role="status">
            <?= ico('check') ?>
            <div><?= h($flashOk) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($flashInfo): ?>
        <div class="msg info" role="status">
            <?= ico('warning') ?>
            <div><?= h($flashInfo) ?></div>
        </div>
    <?php endif; ?>

    <div class="split">
        <!-- Edit Form -->
        <section class="card host" aria-labelledby="editFormTitle">
            <div class="card-head">
                <div>
                    <h2 id="editFormTitle">Equipment Details</h2>
                    <p>Changes are validated inside a transaction and recorded in <code>audit_log</code></p>
                </div>
                <div class="head-r"><?= sqlbtn() ?></div>
            </div>

            <form method="post" action="equipment_edit.php?id=<?= $eid ?>" class="form-grid" id="editForm" novalidate>
                <input type="hidden" name="equipment_id" value="<?= $eid ?>">
                <?php if ($csrfToken !== ''): ?>
                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <?php endif; ?>

                <div class="field">
                    <label for="equipment_name">Equipment Name *</label>
                    <input class="ctrl" type="text" id="equipment_name" name="equipment_name"
                           maxlength="150" required
                           value="<?= h($formData['equipment_name']) ?>"
                           placeholder="e.g. Hydraulic Excavator">
                </div>

                <div class="form-row">
                    <div class="field">
                        <label for="equipment_code"><?= ico('tag') ?>Equipment Code</label>
                        <input class="ctrl mono" type="text" id="equipment_code" name="equipment_code"
                               maxlength="60"
                               value="<?= h($formData['equipment_code']) ?>"
                               placeholder="e.g. EQ-001">
                        <span class="hint">Must be unique if provided. Leave blank if unassigned.</span>
                    </div>

                    <div class="field">
                        <label for="category_id">Category</label>
                        <select class="ctrl" id="category_id" name="category_id">
                            <option value="">— Uncategorized —</option>
                            <?php foreach ($categories as $cat):
                                $cidOption = (string)(int)$cat['id'];
                            ?>
                                <option value="<?= $cidOption ?>" <?= $formData['category_id'] === $cidOption ? 'selected' : '' ?>>
                                    <?= h($cat['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="field">
                    <label for="availability_status">Availability Status *</label>
                    <select class="ctrl" id="availability_status" name="availability_status" required>
                        <?php foreach ($allowedStatuses as $val => $label): ?>
                            <option value="<?= h($val) ?>" <?= $formData['availability_status'] === $val ? 'selected' : '' ?>>
                                <?= h($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <hr class="section-divider">

                <div class="sub-label">
                    Stock &amp; Unit Quantities
                    <small>Available = Total &minus; Allocated &minus; Maintenance &minus; Unavailable</small>
                </div>

                <div class="form-row">
                    <div class="field">
                        <label for="total_quantity">Total Quantity *</label>
                        <input class="ctrl" type="number" id="total_quantity" name="total_quantity"
                               step="1" min="<?= $minTotalHtml ?>" required
                               value="<?= h($formData['total_quantity']) ?>">
                        <span class="hint" id="minTotalHint">Minimum <?= $minTotalHtml ?> unit(s) to cover active/locked stock.</span>
                    </div>

                    <div class="field">
                        <label for="unavailable_quantity">Unavailable Units *</label>
                        <input class="ctrl" type="number" id="unavailable_quantity" name="unavailable_quantity"
                               step="1" min="0" required
                               value="<?= h($formData['unavailable_quantity']) ?>">
                        <span class="hint">Damaged, lost, or retired units not ready for use.</span>
                    </div>
                </div>

                <div class="stock-box" aria-live="polite"
                     data-alloc="<?= $allocQty ?>"
                     data-maint="<?= $maintQty ?>"
                     id="stockPreview">
                    <div>
                        <span>Available</span>
                        <b class="<?= $previewAvail > 0 ? 'ok' : ($previewAvail === 0 ? 'warn' : 'bad') ?>" id="prevAvail"><?= $previewAvail ?></b>
                    </div>
                    <div>
                        <span><?= ico('lock') ?>Allocated</span>
                        <b id="prevAlloc"><?= $allocQty ?></b>
                    </div>
                    <div>
                        <span><?= ico('lock') ?>Maintenance</span>
                        <b id="prevMaint"><?= $maintQty ?></b>
                    </div>
                    <div>
                        <span>Unavailable</span>
                        <b class="<?= $curUnavailNum > 0 ? 'bad' : '' ?>" id="prevUnavail"><?= $curUnavailNum ?></b>
                    </div>
                </div>

                <div class="inline-warn" id="stockWarn" role="alert">
                    <?= ico('warning') ?>
                    <span id="stockWarnText"></span>
                </div>

                <p style="font-size:.76rem;color:var(--muted);line-height:1.45;">
                    <strong>Allocated</strong> and <strong>Maintenance</strong> counts are locked here because they are updated automatically by
                    <a href="equipment_assign.php?id=<?= $eid ?>" style="color:var(--forest);text-decoration:underline;font-weight:700">allocations</a> and
                    <a href="equipment_maintenance.php?id=<?= $eid ?>" style="color:var(--forest);text-decoration:underline;font-weight:700">maintenance logs</a>.
                </p>

                <div style="display:flex;gap:10px;flex-wrap:wrap;padding-top:4px;">
                    <button class="btn" type="submit" id="saveBtn">
                        <?= ico('save') ?>Save Changes
                    </button>
                    <a class="btn outline" href="equipment_details.php?id=<?= $eid ?>">Cancel</a>
                </div>
            </form>

            <?= sqlbox('equipment', 'categories', 'update_equipment') ?>
        </section>

        <!-- Right column: Snapshot + Recent Activity -->
        <div class="side-stack">
            <section class="card striped" aria-labelledby="snapTitle">
                <div class="card-stripe <?= h($statusKey) ?>"></div>
                <div class="card-head">
                    <div>
                        <h2 id="snapTitle">Current Record</h2>
                        <p>Live status before saving changes</p>
                    </div>
                    <span class="chip <?= $badgeCls ?>"><?= h($statusLabel) ?></span>
                </div>

                <div class="kv">
                    <div class="item">
                        <span>Asset Code</span>
                        <b><code class="asset-badge"><?= h(($equipment['asset_code'] ?? '') ?: 'NO-CODE') ?></code></b>
                    </div>
                    <div class="item">
                        <span>Category</span>
                        <b><?= h(($equipment['category_name'] ?? '') ?: 'Uncategorized') ?></b>
                    </div>
                    <div class="item">
                        <span>Assigned Project</span>
                        <b>
                            <?php if (!empty($equipment['project_name'])): ?>
                                <a href="project_details.php?id=<?= (int)$equipment['project_id'] ?>"><?= h($equipment['project_name']) ?></a>
                            <?php else: ?>
                                <span style="color:var(--muted);font-weight:600">Unassigned</span>
                            <?php endif; ?>
                        </b>
                    </div>
                    <div class="item">
                        <span>Maintenance Logs</span>
                        <b><?= $maintenanceCount ?> record<?= $maintenanceCount === 1 ? '' : 's' ?></b>
                    </div>
                    <div class="item">
                        <span>Date Added</span>
                        <b><?= h(dfmt($equipment['created_at'] ?? null)) ?></b>
                    </div>
                    <div class="item">
                        <span>Last Updated</span>
                        <b><?= h(ago($equipment['updated_at'] ?? null)) ?></b>
                    </div>
                </div>

                <div class="quick-links">
                    <a class="btn outline small" href="equipment_assign.php?id=<?= $eid ?>"><?= ico('link') ?>Manage Allocation</a>
                    <a class="btn outline small" href="equipment_maintenance.php?id=<?= $eid ?>"><?= ico('wrench') ?>Log Maintenance</a>
                </div>
            </section>

            <section class="card host" aria-labelledby="auditTitle">
                <div class="card-head">
                    <div>
                        <h2 id="auditTitle">Recent Activity</h2>
                        <p>Latest edits and actions for this asset</p>
                    </div>
                    <div class="head-r"><?= sqlbtn() ?></div>
                </div>

                <div class="rows">
                    <?php if (!$audit): ?>
                        <div class="empty">No activity recorded yet. Saving changes will log an entry here.</div>
                    <?php endif; ?>
                    <?php foreach ($audit as $a):
                        $bad = stripos($a['action'], 'archive') !== false || stripos($a['action'], 'delete') !== false;
                    ?>
                        <div class="row">
                            <div class="txn-icon <?= $bad ? 'bad' : '' ?>"><?= ico('history') ?></div>
                            <div class="t">
                                <strong><?= h($a['full_name'] ?? 'System') ?> · <?= h($a['action']) ?></strong>
                                <small><?= $a['remarks'] ? h($a['remarks']) : 'No additional detail' ?></small>
                            </div>
                            <span class="chip <?= $bad ? 'bad' : '' ?>"><?= h(ago($a['created_at'])) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>

                <?= sqlbox('audit') ?>
            </section>
        </div>
    </div>

    <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
</main>
</div>
</div>

<script>
(() => {
  const $ = s => document.querySelector(s);

  /* ---- Sidebar & SQL panel ---- */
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

  /* ---- Live stock calculation & validation ---- */
  const stockBox    = $('#stockPreview');
  const totalInput  = $('#total_quantity');
  const unavailInput = $('#unavailable_quantity');
  const prevAvail   = $('#prevAvail');
  const prevUnavail = $('#prevUnavail');
  const minHint     = $('#minTotalHint');
  const stockWarn   = $('#stockWarn');
  const stockWarnTx = $('#stockWarnText');
  const saveBtn     = $('#saveBtn');
  const form        = $('#editForm');

  if (stockBox && totalInput && unavailInput) {
    const allocQty = parseInt(stockBox.getAttribute('data-alloc') || '0', 10) || 0;
    const maintQty = parseInt(stockBox.getAttribute('data-maint') || '0', 10) || 0;

    function updateStockPreview() {
      const totalVal   = totalInput.value.trim();
      const unavailVal = unavailInput.value.trim();
      const totalOk    = /^-?\d+$/.test(totalVal);
      const unavailOk  = /^-?\d+$/.test(unavailVal);

      const total   = totalOk ? parseInt(totalVal, 10) : 0;
      const unavail = unavailOk ? parseInt(unavailVal, 10) : 0;
      const minNeed = allocQty + maintQty + Math.max(0, unavail);

      totalInput.min = String(minNeed);
      if (minHint) minHint.textContent = `Minimum ${minNeed} unit(s) to cover active/locked stock.`;

      if (!totalOk || !unavailOk) {
        prevAvail.textContent = '—';
        prevAvail.className = 'bad';
        stockWarnTx.textContent = 'Enter whole numbers for total and unavailable quantities.';
        stockWarn.classList.add('show');
        saveBtn.disabled = true;
        return;
      }

      const avail = total - allocQty - maintQty - unavail;
      prevAvail.textContent = String(avail);
      prevAvail.className = avail > 0 ? 'ok' : (avail === 0 ? 'warn' : 'bad');

      prevUnavail.textContent = String(unavail);
      prevUnavail.className = unavail > 0 ? 'bad' : '';

      if (unavail < 0 || total < 0) {
        stockWarnTx.textContent = 'Quantities cannot be negative.';
        stockWarn.classList.add('show');
        saveBtn.disabled = true;
      } else if (avail < 0) {
        stockWarnTx.textContent = `Total quantity must be at least ${minNeed} to cover allocated (${allocQty}), maintenance (${maintQty}), and unavailable (${unavail}) units.`;
        stockWarn.classList.add('show');
        saveBtn.disabled = true;
      } else {
        stockWarn.classList.remove('show');
        stockWarnTx.textContent = '';
        saveBtn.disabled = false;
      }
    }

    totalInput.addEventListener('input', updateStockPreview);
    unavailInput.addEventListener('input', updateStockPreview);
    updateStockPreview();
  }

  /* ---- Unsaved changes warning ---- */
  if (form) {
    let dirty = false;
    let submitting = false;
    const markDirty = () => { dirty = true; };
    form.querySelectorAll('input, select').forEach(el => {
      el.addEventListener('input', markDirty);
      el.addEventListener('change', markDirty);
    });
    form.addEventListener('submit', () => { submitting = true; });
    window.addEventListener('beforeunload', e => {
      if (dirty && !submitting) {
        e.preventDefault();
        e.returnValue = '';
      }
    });
  }
})();
</script>
</body>
</html>