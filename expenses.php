<?php
/*
 * ARCHION Staff (Site Engineer): Project Expenses.
 * Submit project expenses, inspect high-cost Administrator oversight status,
 * monitor assigned-project budget usage, edit/withdraw pending entries,
 * resubmit rejected expenses, and print or export filtered records to CSV.
 *
 * Schema tables used:
 *   expenses, projects, project_staff, categories (category_type = 'expense'),
 *   system_settings ('high_cost_expense_threshold'), users, audit_log.
 *
 * Optional URL entry points:
 *   ?action=new            -> scroll to and focus the Log Expense form.
 *   ?status=STATUS         -> pre-select filter tab (pending|approved|rejected|high_cost).
 *   ?expense_id=X          -> highlight expense #X and scroll to it.
 *   ?export=csv&...        -> download filtered expenses as UTF-8 CSV.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('staff');
require_once __DIR__ . '/_sidebar.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$uid   = (int)($user['id'] ?? 0);
$today = date('Y-m-d');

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
if (!function_exists('parse_money')) {
    function parse_money(string $raw): ?string {
        $clean = str_replace([',', ' ', '₱'], '', trim($raw));
        if ($clean === '' || !preg_match('/^(\d{1,13})(?:\.(\d{1,2}))?$/', $clean, $m)) {
            return null;
        }
        $intPart = ltrim($m[1], '0');
        $intPart = $intPart === '' ? '0' : $intPart;
        $decPart = str_pad($m[2] ?? '', 2, '0', STR_PAD_RIGHT);
        if ($intPart === '0' && $decPart === '00') {
            return null;
        }
        return $intPart . '.' . $decPart;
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
if (!function_exists('ui_pill')) {
    function ui_pill(string $status): string {
        $tone = ['approved' => 'ok', 'pending' => 'warn', 'rejected' => 'bad'][$status] ?? '';
        return '<span class="pill ' . $tone . '">' . h(ucfirst($status)) . '</span>';
    }
}
if (!function_exists('exp_ico')) {
    function exp_ico(string $name): string {
        static $p = [
            'search'   => '<circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/>',
            'plus'     => '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
            'print'    => '<polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/>',
            'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
            'eye'      => '<path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/>',
            'edit'     => '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/>',
            'trash'    => '<polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/>',
            'refresh'  => '<polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/>',
            'warning'  => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01"/>',
            'shield'   => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
            'x'        => '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
            'receipt'  => '<path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1z"/><line x1="8" y1="8" x2="16" y2="8"/><line x1="8" y1="12" x2="16" y2="12"/><line x1="8" y1="16" x2="12" y2="16"/>',
        ];
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$name] ?? '') . '</svg>';
    }
}
if (!function_exists('log_exp_audit')) {
    function log_exp_audit(int $actorId, string $action, string $entity, int $recordId, string $remarks): void {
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
            error_log('[ARCHION expenses audit] ' . $e->getMessage());
        }
    }
}
if (!function_exists('validate_expense_fields')) {
    function validate_expense_fields(PDO $pdo, array $src, string $today): array {
        $catRaw = trim((string)($src['category_id'] ?? ''));
        $catId  = null;
        if ($catRaw !== '') {
            if (filter_var($catRaw, FILTER_VALIDATE_INT) === false || (int)$catRaw <= 0) {
                throw new RuntimeException('Please select a valid expense category.');
            }
            $catId = (int)$catRaw;
            $chk = $pdo->prepare("SELECT id FROM categories WHERE id = ? AND category_type = 'expense'");
            $chk->execute([$catId]);
            if (!$chk->fetchColumn()) {
                throw new RuntimeException('The selected expense category does not exist.');
            }
        }

        $amount = parse_money((string)($src['amount'] ?? ''));
        if ($amount === null) {
            throw new RuntimeException('Enter a valid amount greater than ₱0.00 (up to 2 decimal places).');
        }

        $expenseDate = trim((string)($src['expense_date'] ?? ''));
        if (!valid_ymd($expenseDate)) {
            throw new RuntimeException('Enter a valid expense date (YYYY-MM-DD).');
        }
        if ($expenseDate > $today) {
            throw new RuntimeException('Expense date cannot be in the future.');
        }
        if ($expenseDate < '2000-01-01') {
            throw new RuntimeException('Enter a realistic expense date.');
        }

        $receiptNo = trim((string)($src['receipt_no'] ?? ''));
        if (mb_strlen($receiptNo) > 100) {
            throw new RuntimeException('Receipt / OR number must be 100 characters or fewer.');
        }

        $description = trim((string)($src['description'] ?? ''));
        if ($description === '') {
            throw new RuntimeException('Please provide a description for this expense.');
        }
        if (mb_strlen($description) > 2000) {
            throw new RuntimeException('Description must be 2,000 characters or fewer.');
        }

        return [
            'category_id'  => $catId,
            'amount'       => $amount,
            'expense_date' => $expenseDate,
            'receipt_no'   => $receiptNo !== '' ? $receiptNo : null,
            'description'  => $description,
        ];
    }
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$canSubmit   = has_permission('expenses.submit');
$canTrackOwn = has_permission('submissions.track_own');

$flash       = $_SESSION['flash'] ?? null;
$oldCreate   = $_SESSION['old_expense'] ?? null;
$reopenModal = $_SESSION['reopen_modal'] ?? null;
unset($_SESSION['flash'], $_SESSION['old_expense'], $_SESSION['reopen_modal']);

$dbError           = '';
$assignedProject   = null;
$categories        = [];
$highCostThreshold = 100000.00;
$myExpenses        = [];
$budgetStats       = ['budget' => 0.0, 'approved' => 0.0, 'pending' => 0.0];
$existingReceipts  = [];

/* ---- POST handlers ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfOk = hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''));
    $action = (string)($_POST['action'] ?? 'create');
    $hash   = '#history';
    $pdo    = null;

    try {
        if (!$csrfOk) {
            throw new RuntimeException('Your session expired. Please refresh the page and try again.');
        }

        $pdo = db();
        $stThr = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'high_cost_expense_threshold' LIMIT 1");
        $thrVal = $stThr ? $stThr->fetchColumn() : false;
        if ($thrVal !== false && is_numeric($thrVal) && (float)$thrVal > 0) {
            $highCostThreshold = (float)$thrVal;
        }

        if ($action === 'create') {
            $hash = '#logExpense';
            if (!$canSubmit) {
                throw new RuntimeException('You do not have permission to submit expenses.');
            }

            $pdo->beginTransaction();

            $stProj = $pdo->prepare(
                "SELECT p.id, p.project_name
                 FROM project_staff ps
                 JOIN projects p ON p.id = ps.project_id
                 WHERE ps.user_id = ? AND ps.status = 'active'
                 ORDER BY p.project_name ASC
                 LIMIT 1 FOR UPDATE"
            );
            $stProj->execute([$uid]);
            $proj = $stProj->fetch();
            if (!$proj) {
                throw new RuntimeException('You do not have an active project assignment.');
            }

            $f = validate_expense_fields($pdo, $_POST, $today);

            $dupId = null;
            if ($f['receipt_no'] !== null) {
                $dup = $pdo->prepare(
                    'SELECT id FROM expenses
                     WHERE LOWER(receipt_no) = LOWER(?) AND (submitted_by = ? OR project_id = ?)
                     LIMIT 1'
                );
                $dup->execute([$f['receipt_no'], $uid, (int)$proj['id']]);
                $dupId = $dup->fetchColumn() ?: null;
            }

            $ins = $pdo->prepare(
                "INSERT INTO expenses
                    (project_id, submitted_by, category_id, description, amount, expense_date, receipt_no, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'pending')"
            );
            $ins->execute([
                (int)$proj['id'],
                $uid,
                $f['category_id'],
                $f['description'],
                $f['amount'],
                $f['expense_date'],
                $f['receipt_no'],
            ]);
            $newId = (int)$pdo->lastInsertId();

            log_exp_audit(
                $uid,
                'expense_submit',
                'expenses',
                $newId,
                'Submitted ₱' . $f['amount'] . ' on ' . $proj['project_name'] . ': ' . mb_substr($f['description'], 0, 200)
            );
            $pdo->commit();

            $notes = [];
            if ((float)$f['amount'] >= $highCostThreshold) {
                $notes[] = 'Flagged for Administrator oversight (at or above ' . peso($highCostThreshold) . ').';
            }
            if ($dupId) {
                $notes[] = 'Note: Receipt ' . $f['receipt_no'] . ' already appears on expense #' . (int)$dupId . '.';
            }
            $msg = "Expense #{$newId} (" . peso($f['amount']) . ") submitted for Project Manager review.";
            if ($notes) {
                $msg .= ' ' . implode(' ', $notes);
            }
            $_SESSION['flash'] = [$dupId ? 'warn' : 'ok', $msg];
            $hash = '#expense-' . $newId;

        } elseif ($action === 'edit') {
            if (!$canSubmit) {
                throw new RuntimeException('You do not have permission to edit expenses.');
            }
            $expIdRaw = trim((string)($_POST['expense_id'] ?? ''));
            if ($expIdRaw === '' || filter_var($expIdRaw, FILTER_VALIDATE_INT) === false || (int)$expIdRaw <= 0) {
                throw new RuntimeException('Invalid expense record selected.');
            }
            $expId = (int)$expIdRaw;

            $pdo->beginTransaction();

            $sel = $pdo->prepare('SELECT id, project_id, submitted_by, status FROM expenses WHERE id = ? FOR UPDATE');
            $sel->execute([$expId]);
            $existing = $sel->fetch();

            if (!$existing || (int)$existing['submitted_by'] !== $uid) {
                throw new RuntimeException('You can only edit your own submitted expenses.');
            }
            if ($existing['status'] !== 'pending') {
                throw new RuntimeException('Only pending expenses can be edited directly. Rejected expenses can be resubmitted instead.');
            }

            $f = validate_expense_fields($pdo, $_POST, $today);

            $dupId = null;
            if ($f['receipt_no'] !== null) {
                $dup = $pdo->prepare(
                    'SELECT id FROM expenses
                     WHERE LOWER(receipt_no) = LOWER(?) AND id <> ? AND (submitted_by = ? OR project_id = ?)
                     LIMIT 1'
                );
                $dup->execute([$f['receipt_no'], $expId, $uid, (int)$existing['project_id']]);
                $dupId = $dup->fetchColumn() ?: null;
            }

            $upd = $pdo->prepare(
                "UPDATE expenses
                 SET category_id = ?, amount = ?, expense_date = ?, receipt_no = ?, description = ?
                 WHERE id = ? AND submitted_by = ? AND status = 'pending'"
            );
            $upd->execute([
                $f['category_id'],
                $f['amount'],
                $f['expense_date'],
                $f['receipt_no'],
                $f['description'],
                $expId,
                $uid,
            ]);

            log_exp_audit(
                $uid,
                'expense_update',
                'expenses',
                $expId,
                'Updated pending expense #' . $expId . ' to ₱' . $f['amount'] . ': ' . mb_substr($f['description'], 0, 200)
            );
            $pdo->commit();

            $msg = "Updated pending expense #{$expId} (" . peso($f['amount']) . ").";
            if ((float)$f['amount'] >= $highCostThreshold) {
                $msg .= ' Flagged for Administrator oversight.';
            }
            if ($dupId) {
                $msg .= ' Note: Receipt ' . $f['receipt_no'] . ' already appears on expense #' . (int)$dupId . '.';
            }
            $_SESSION['flash'] = [$dupId ? 'warn' : 'ok', $msg];
            $hash = '#expense-' . $expId;

        } elseif ($action === 'resubmit') {
            if (!$canSubmit || !$canTrackOwn) {
                throw new RuntimeException('You do not have permission to resubmit rejected expenses.');
            }
            $expIdRaw = trim((string)($_POST['expense_id'] ?? ''));
            if ($expIdRaw === '' || filter_var($expIdRaw, FILTER_VALIDATE_INT) === false || (int)$expIdRaw <= 0) {
                throw new RuntimeException('Invalid expense record selected.');
            }
            $expId = (int)$expIdRaw;

            $pdo->beginTransaction();

            $sel = $pdo->prepare('SELECT id, project_id, submitted_by, status FROM expenses WHERE id = ? FOR UPDATE');
            $sel->execute([$expId]);
            $existing = $sel->fetch();

            if (!$existing || (int)$existing['submitted_by'] !== $uid) {
                throw new RuntimeException('You can only resubmit your own rejected expenses.');
            }
            if ($existing['status'] !== 'rejected') {
                throw new RuntimeException('Only rejected expenses can be resubmitted.');
            }

            $f = validate_expense_fields($pdo, $_POST, $today);

            $dupId = null;
            if ($f['receipt_no'] !== null) {
                $dup = $pdo->prepare(
                    'SELECT id FROM expenses
                     WHERE LOWER(receipt_no) = LOWER(?) AND id <> ? AND (submitted_by = ? OR project_id = ?)
                     LIMIT 1'
                );
                $dup->execute([$f['receipt_no'], $expId, $uid, (int)$existing['project_id']]);
                $dupId = $dup->fetchColumn() ?: null;
            }

            /* Clear both PM review fields and any prior Admin oversight fields */
            $upd = $pdo->prepare(
                "UPDATE expenses
                 SET category_id = ?, amount = ?, expense_date = ?, receipt_no = ?, description = ?,
                     status = 'pending',
                     reviewed_by = NULL, remarks = NULL, reviewed_at = NULL,
                     admin_reviewed_by = NULL, admin_reviewed_at = NULL, admin_remarks = NULL
                 WHERE id = ? AND submitted_by = ? AND status = 'rejected'"
            );
            $upd->execute([
                $f['category_id'],
                $f['amount'],
                $f['expense_date'],
                $f['receipt_no'],
                $f['description'],
                $expId,
                $uid,
            ]);

            log_exp_audit(
                $uid,
                'expense_resubmit',
                'expenses',
                $expId,
                'Resubmitted rejected expense #' . $expId . ' (₱' . $f['amount'] . ')'
            );
            $pdo->commit();

            $msg = "Rejected expense #{$expId} resubmitted (" . peso($f['amount']) . ") for Project Manager review.";
            if ((float)$f['amount'] >= $highCostThreshold) {
                $msg .= ' Flagged for Administrator oversight.';
            }
            if ($dupId) {
                $msg .= ' Note: Receipt ' . $f['receipt_no'] . ' already appears on expense #' . (int)$dupId . '.';
            }
            $_SESSION['flash'] = [$dupId ? 'warn' : 'ok', $msg];
            $hash = '#expense-' . $expId;

        } elseif ($action === 'delete') {
            if (!$canSubmit) {
                throw new RuntimeException('You do not have permission to withdraw expenses.');
            }
            $expIdRaw = trim((string)($_POST['expense_id'] ?? ''));
            if ($expIdRaw === '' || filter_var($expIdRaw, FILTER_VALIDATE_INT) === false || (int)$expIdRaw <= 0) {
                throw new RuntimeException('Invalid expense record selected.');
            }
            $expId = (int)$expIdRaw;

            $pdo->beginTransaction();

            $sel = $pdo->prepare(
                'SELECT id, submitted_by, status, amount, receipt_no, description
                 FROM expenses WHERE id = ? FOR UPDATE'
            );
            $sel->execute([$expId]);
            $existing = $sel->fetch();

            if (!$existing || (int)$existing['submitted_by'] !== $uid) {
                throw new RuntimeException('You can only withdraw your own submitted expenses.');
            }
            if ($existing['status'] !== 'pending') {
                throw new RuntimeException('Only pending expenses can be withdrawn before review.');
            }

            $del = $pdo->prepare("DELETE FROM expenses WHERE id = ? AND submitted_by = ? AND status = 'pending'");
            $del->execute([$expId, $uid]);

            $recNote = ($existing['receipt_no'] !== null && $existing['receipt_no'] !== '')
                ? ' [Receipt: ' . $existing['receipt_no'] . ']'
                : '';
            log_exp_audit(
                $uid,
                'expense_withdraw',
                'expenses',
                $expId,
                'Withdrew pending expense #' . $expId . ' (₱' . $existing['amount'] . ')' . $recNote . ': ' . mb_substr((string)$existing['description'], 0, 180)
            );
            $pdo->commit();

            $_SESSION['flash'] = ['ok', "Withdrew pending expense #{$expId} (" . peso($existing['amount']) . ")."];
        } else {
            throw new RuntimeException('Unknown action requested.');
        }
    } catch (Throwable $e) {
        if ($pdo && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $isUserErr = $e instanceof RuntimeException;
        if (!$isUserErr) {
            error_log('[ARCHION staff expenses] ' . $e->getMessage());
        }
        $_SESSION['flash'] = ['err', $isUserErr ? $e->getMessage() : 'Unable to save your expense right now. Please try again.'];

        if ($action === 'create') {
            $_SESSION['old_expense'] = [
                'category_id'  => (string)($_POST['category_id'] ?? ''),
                'amount'       => (string)($_POST['amount'] ?? ''),
                'expense_date' => (string)($_POST['expense_date'] ?? $today),
                'receipt_no'   => (string)($_POST['receipt_no'] ?? ''),
                'description'  => (string)($_POST['description'] ?? ''),
            ];
            $hash = '#logExpense';
        } elseif (in_array($action, ['edit', 'resubmit'], true)) {
            $_SESSION['reopen_modal'] = [
                'mode'         => $action,
                'id'           => (int)($_POST['expense_id'] ?? 0),
                'category_id'  => (string)($_POST['category_id'] ?? ''),
                'amount'       => (string)($_POST['amount'] ?? ''),
                'expense_date' => (string)($_POST['expense_date'] ?? $today),
                'receipt_no'   => (string)($_POST['receipt_no'] ?? ''),
                'description'  => (string)($_POST['description'] ?? ''),
                'error'        => $isUserErr ? $e->getMessage() : 'Unable to save changes.',
            ];
            $hash = '#history';
        }
    }

    header('Location: expenses.php' . $hash);
    exit;
}

/* ---- load page data ---- */
try {
    $stThr = db()->query("SELECT setting_value FROM system_settings WHERE setting_key = 'high_cost_expense_threshold' LIMIT 1");
    $thrVal = $stThr ? $stThr->fetchColumn() : false;
    if ($thrVal !== false && is_numeric($thrVal) && (float)$thrVal > 0) {
        $highCostThreshold = (float)$thrVal;
    }

    $projRows = rows(
        "SELECT p.id, p.project_code, p.project_name, p.location, p.budget, p.status
         FROM project_staff ps
         JOIN projects p ON p.id = ps.project_id
         WHERE ps.user_id = ? AND ps.status = 'active'
         ORDER BY p.project_name ASC
         LIMIT 1",
        [$uid]
    );
    $assignedProject = $projRows[0] ?? null;

    if ($assignedProject) {
        $pid = (int)$assignedProject['id'];
        $agg = rows(
            "SELECT
                COALESCE(SUM(CASE WHEN status = 'approved' THEN amount ELSE 0 END), 0) AS approved_spend,
                COALESCE(SUM(CASE WHEN status = 'pending'  THEN amount ELSE 0 END), 0) AS pending_spend
             FROM expenses WHERE project_id = ?",
            [$pid]
        )[0] ?? [];
        $budgetStats = [
            'budget'   => (float)($assignedProject['budget'] ?? 0),
            'approved' => (float)($agg['approved_spend'] ?? 0),
            'pending'  => (float)($agg['pending_spend'] ?? 0),
        ];

        $rcRows = rows(
            "SELECT id, receipt_no FROM expenses
             WHERE receipt_no IS NOT NULL AND receipt_no <> '' AND (submitted_by = ? OR project_id = ?)",
            [$uid, $pid]
        );
    } else {
        $rcRows = rows(
            "SELECT id, receipt_no FROM expenses
             WHERE receipt_no IS NOT NULL AND receipt_no <> '' AND submitted_by = ?",
            [$uid]
        );
    }
    foreach ($rcRows as $rr) {
        $key = strtolower(trim((string)$rr['receipt_no']));
        if ($key !== '') {
            $existingReceipts[$key] = (int)$rr['id'];
        }
    }

    $categories = rows("SELECT id, name FROM categories WHERE category_type = 'expense' ORDER BY name ASC");

    $myExpenses = rows(
        "SELECT e.id, e.project_id, e.submitted_by, e.category_id, e.description, e.amount,
                e.expense_date, e.receipt_no, e.status,
                e.reviewed_by, e.remarks, e.reviewed_at,
                e.admin_reviewed_by, e.admin_reviewed_at, e.admin_remarks,
                e.created_at,
                p.project_name, p.project_code,
                c.name       AS category_name,
                ru.full_name AS reviewed_by_name,
                au.full_name AS admin_reviewed_by_name
         FROM expenses e
         JOIN projects p ON p.id = e.project_id
         LEFT JOIN categories c ON c.id = e.category_id
         LEFT JOIN users ru ON ru.id = e.reviewed_by
         LEFT JOIN users au ON au.id = e.admin_reviewed_by
         WHERE e.submitted_by = ?
         ORDER BY FIELD(e.status, 'rejected', 'pending', 'approved'), e.expense_date DESC, e.id DESC",
        [$uid]
    );
} catch (Throwable $e) {
    $dbError = 'Unable to load expense records right now.';
    error_log('[ARCHION staff expenses load] ' . $e->getMessage());
}

/* ---- CSV export (respects current filters) ---- */
if (($_GET['export'] ?? '') === 'csv') {
    $fStatus = trim((string)($_GET['status'] ?? 'all'));
    $fCat    = (int)($_GET['category_id'] ?? 0);
    $fFrom   = trim((string)($_GET['from'] ?? ''));
    $fTo     = trim((string)($_GET['to'] ?? ''));
    $fQ      = strtolower(trim((string)($_GET['q'] ?? '')));

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="my-expenses-' . $today . '.csv"');
    header('X-Content-Type-Options: nosniff');

    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [
        'ID', 'Expense Date', 'Submitted At', 'Project Code', 'Project Name',
        'Category', 'Receipt No.', 'Description', 'Amount (PHP)',
        'High-Cost Oversight', 'Status',
        'PM Reviewed By', 'PM Reviewed At', 'PM Remarks',
        'Admin Reviewed By', 'Admin Reviewed At', 'Admin Remarks',
    ], ',', '"', '\\');

    foreach ($myExpenses as $e) {
        $isHigh = ((float)$e['amount'] >= $highCostThreshold);
        if ($fStatus === 'high_cost' && !$isHigh) continue;
        if (in_array($fStatus, ['pending', 'approved', 'rejected'], true) && $e['status'] !== $fStatus) continue;
        if ($fCat > 0 && (int)($e['category_id'] ?? 0) !== $fCat) continue;
        if ($fFrom !== '' && valid_ymd($fFrom) && (string)$e['expense_date'] < $fFrom) continue;
        if ($fTo !== '' && valid_ymd($fTo) && (string)$e['expense_date'] > $fTo) continue;
        if ($fQ !== '') {
            $hay = strtolower(
                '#' . $e['id'] . ' ' . $e['description'] . ' ' . ($e['receipt_no'] ?? '') . ' '
                . ($e['category_name'] ?? '') . ' ' . $e['project_name'] . ' '
                . ($e['remarks'] ?? '') . ' ' . ($e['admin_remarks'] ?? '')
            );
            if (!str_contains($hay, $fQ)) continue;
        }
        $oversight = !$isHigh ? 'No' : (!empty($e['admin_reviewed_by']) ? 'Reviewed' : 'Awaiting Admin');
        fputcsv($out, [
            (int)$e['id'],
            csv_safe($e['expense_date']),
            csv_safe($e['created_at']),
            csv_safe($e['project_code'] ?? ''),
            csv_safe($e['project_name']),
            csv_safe($e['category_name'] ?? ''),
            csv_safe($e['receipt_no'] ?? ''),
            csv_safe($e['description']),
            number_format((float)$e['amount'], 2, '.', ''),
            $oversight,
            ucfirst((string)$e['status']),
            csv_safe($e['reviewed_by_name'] ?? ''),
            csv_safe($e['reviewed_at'] ?? ''),
            csv_safe($e['remarks'] ?? ''),
            csv_safe($e['admin_reviewed_by_name'] ?? ''),
            csv_safe($e['admin_reviewed_at'] ?? ''),
            csv_safe($e['admin_remarks'] ?? ''),
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

/* ---- KPI aggregates ---- */
$totalCount = count($myExpenses);
$totalAmt   = 0.0;
$appCount   = 0; $appAmt  = 0.0;
$pendCount  = 0; $pendAmt = 0.0;
$rejCount   = 0; $rejAmt  = 0.0;
$highCount  = 0; $awaitAdminCount = 0;

foreach ($myExpenses as $e) {
    $amt = (float)$e['amount'];
    $totalAmt += $amt;
    if ($e['status'] === 'approved') { $appCount++; $appAmt += $amt; }
    elseif ($e['status'] === 'pending') { $pendCount++; $pendAmt += $amt; }
    elseif ($e['status'] === 'rejected') { $rejCount++; $rejAmt += $amt; }
    if ($amt >= $highCostThreshold) {
        $highCount++;
        if (empty($e['admin_reviewed_by']) && $e['status'] !== 'rejected') {
            $awaitAdminCount++;
        }
    }
}

$budgetRem     = $budgetStats['budget'] - $budgetStats['approved'];
$projectedRem  = $budgetRem - $budgetStats['pending'];
$approvedPct   = $budgetStats['budget'] > 0 ? min(100, ($budgetStats['approved'] / $budgetStats['budget']) * 100) : 0;
$pendingPct    = $budgetStats['budget'] > 0 ? min(100 - $approvedPct, ($budgetStats['pending'] / $budgetStats['budget']) * 100) : 0;
$isOverBudget  = $budgetStats['budget'] > 0 && $projectedRem < 0;

/* ---- sidebar badge counts ---- */
$cnt = ['progress' => 0, 'materials' => 0, 'equipment' => 0, 'expenses' => $pendCount];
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
        error_log('[ARCHION expenses sidebar counts] ' . $e->getMessage());
    }
}

$allowedInitStatus = ['all', 'pending', 'approved', 'rejected', 'high_cost'];
$initStatus = in_array($_GET['status'] ?? '', $allowedInitStatus, true) ? (string)$_GET['status'] : 'all';
$preExpId   = (int)($_GET['expense_id'] ?? 0);
$focusNew   = (($_GET['action'] ?? '') === 'new') && $assignedProject && $canSubmit;

$formVals = [
    'category_id'  => (string)($oldCreate['category_id'] ?? ''),
    'amount'       => (string)($oldCreate['amount'] ?? ''),
    'expense_date' => (string)($oldCreate['expense_date'] ?? $today),
    'receipt_no'   => (string)($oldCreate['receipt_no'] ?? ''),
    'description'  => (string)($oldCreate['description'] ?? ''),
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Expenses | ARCHION</title>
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
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:10px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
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
.print-only{display:none}

/* Messages */
.msg{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;padding:13px 16px;border-radius:8px;font-size:.88rem;border:1px solid;border-left:4px solid;box-shadow:var(--shadow-sm)}
.msg.ok{background:var(--ok-bg);border-color:var(--lime-d);border-left-color:#6f9a1f;color:var(--ok-ink)}
.msg.warn{background:var(--warn-bg);border-color:var(--warn-border);border-left-color:var(--warn);color:var(--warn)}
.msg.err{background:var(--err-bg);border-color:var(--err-border);border-left-color:var(--err);color:var(--err)}
.msg-close{background:none;border:0;color:inherit;font-size:1.25rem;line-height:1;cursor:pointer;opacity:.7;padding:0 4px}
.msg-close:hover{opacity:1}

/* KPI strip */
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,195px),1fr));gap:14px}
.kpi{display:flex;flex-direction:column;gap:4px;padding:18px 20px;background:#fff;border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow-sm);text-align:left;width:100%;cursor:pointer;transition:transform .15s,box-shadow .15s,border-color .15s}
.kpi:hover{transform:translateY(-2px);box-shadow:var(--shadow-md);border-color:var(--lime-d)}
.kpi.is-active{border-color:var(--forest);box-shadow:0 0 0 2px var(--lime)}
.kpi.is-zero{opacity:.68}
.kpi.is-zero:hover,.kpi.is-active{opacity:1}
.kpi .lbl{font-size:.73rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)}
.kpi .val{font-size:clamp(1.35rem,2.4vw,1.75rem);font-weight:800;letter-spacing:-.03em;line-height:1.15;color:var(--ink);font-variant-numeric:tabular-nums}
.kpi .val.ok{color:var(--ok-ink)}
.kpi .val.warn{color:var(--warn)}
.kpi .val.bad{color:var(--err)}
.kpi .val.info{color:var(--info)}
.kpi .foot{font-size:.75rem;color:var(--muted)}

/* Cards */
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;min-width:0;box-shadow:var(--shadow-sm)}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:14px}
.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}

/* Budget snapshot */
.budget-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,155px),1fr));gap:12px;margin-bottom:12px}
.b-stat{background:var(--paper);border:1px solid var(--line);border-radius:10px;padding:11px 13px}
.b-stat span{display:block;font-size:.68rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)}
.b-stat strong{display:block;font-size:1.05rem;font-weight:800;font-variant-numeric:tabular-nums;margin-top:2px}
.b-stat strong.ok{color:var(--ok-ink)}
.b-stat strong.warn{color:var(--warn)}
.b-stat strong.bad{color:var(--err)}
.meter{height:10px;border-radius:999px;background:var(--grey);overflow:hidden;display:flex}
.meter .seg-ok{background:#7ea82a;height:100%}
.meter .seg-pend{background:#e2a93b;height:100%}
.meter .seg-over{background:var(--err);height:100%}
.meter-legend{display:flex;flex-wrap:wrap;gap:14px;font-size:.74rem;color:var(--muted);margin-top:8px;align-items:center}
.meter-legend i{display:inline-block;width:10px;height:10px;border-radius:3px;margin-right:5px;vertical-align:middle}

/* Forms */
.form-grid{display:grid;gap:14px}
.grid2{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,210px),1fr));gap:12px}
.form-row{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
label.field{display:grid;gap:5px;font-size:.73rem;font-weight:800;text-transform:uppercase;letter-spacing:.03em;color:var(--muted)}
label.field small{font-weight:500;text-transform:none;letter-spacing:0;color:var(--muted)}
.field-foot{display:flex;justify-content:space-between;align-items:center;font-size:.74rem;color:var(--muted);margin-top:2px}
input,select,textarea{font-size:.88rem;font-weight:500;padding:9px 12px;border:1px solid #dcdcd8;border-radius:8px;background:#fff;color:var(--ink);width:100%}
input:focus,select:focus,textarea:focus{border-color:var(--forest);outline:none}
textarea{min-height:84px;resize:vertical}
.inline-alert{display:flex;align-items:flex-start;gap:8px;padding:10px 12px;border-radius:8px;font-size:.82rem;font-weight:600;border:1px solid}
.inline-alert svg{width:16px;height:16px;flex:none;margin-top:1px}
.inline-alert.warn{background:var(--warn-bg);border-color:var(--warn-border);color:var(--warn)}
.inline-alert.info{background:var(--info-bg);border-color:var(--info-border);color:var(--info)}
.inline-alert.err{background:var(--err-bg);border-color:var(--err-border);color:var(--err)}
.form-actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap;padding-top:2px}

/* Buttons */
.btn{display:inline-flex;align-items:center;justify-content:center;gap:7px;background:var(--lime);border:1px solid transparent;color:var(--forest);font-weight:800;font-size:.84rem;padding:10px 16px;border-radius:8px;cursor:pointer;transition:all .15s;white-space:nowrap}
.btn:hover{background:var(--lime-d);box-shadow:0 4px 12px rgba(198,232,107,.3)}
.btn:disabled{opacity:.55;cursor:not-allowed;box-shadow:none}
.btn svg{width:14px;height:14px;flex:none}
.btn.sm{padding:5px 10px;font-size:.75rem;font-weight:700}
.btn.line{background:#fff;color:var(--ink);border:1px solid #dcdcd8}
.btn.line:hover{background:var(--paper);box-shadow:none}
.btn.danger{background:var(--err);color:#fff}
.btn.danger:hover{background:#73221b;box-shadow:none}
.btn.danger-outline{background:#fff;color:var(--err);border:1px solid var(--err-border)}
.btn.danger-outline:hover{background:var(--err-bg);box-shadow:none}

/* Controls bar */
.controls{display:grid;gap:10px;margin-bottom:12px;padding:12px;background:var(--paper);border:1px solid var(--line);border-radius:12px}
.controls-top,.controls-bot{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.search-box{display:flex;align-items:center;gap:8px;background:#fff;border:1px solid #dcdcd8;border-radius:8px;padding:6px 10px;min-width:220px;flex:1}
.search-box svg{width:15px;height:15px;color:var(--muted);flex:none}
.search-box input{border:0;outline:0;background:transparent;padding:2px 0;width:100%;font-size:.84rem;color:var(--ink)}
.tabs{display:inline-flex;flex-wrap:wrap;background:#fff;padding:3px;border-radius:8px;border:1px solid var(--line)}
.tab-btn{padding:5px 11px;font-size:.76rem;font-weight:700;border-radius:6px;border:0;background:transparent;color:var(--muted);cursor:pointer;white-space:nowrap;transition:all .15s}
.tab-btn.active{background:var(--forest);color:var(--lime)}
.ctrl-select,.ctrl-date{background:#fff;border:1px solid #dcdcd8;color:var(--ink);font-weight:600;font-size:.8rem;padding:7px 10px;border-radius:8px;width:auto}
.date-pair{display:inline-flex;align-items:center;gap:6px;font-size:.75rem;font-weight:700;color:var(--muted)}
.filter-meta{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;font-size:.8rem;color:var(--muted);margin-bottom:10px}
.filter-meta strong{color:var(--ink);font-variant-numeric:tabular-nums}

/* Pills & Table */
.pill{display:inline-flex;align-items:center;gap:4px;padding:2px 9px;border-radius:999px;font-size:.7rem;font-weight:800;letter-spacing:.02em;white-space:nowrap;background:var(--grey);color:var(--muted);border:1px solid transparent}
.pill svg{width:11px;height:11px}
.pill.ok{background:var(--ok-bg);color:var(--ok-ink);border-color:var(--lime-d)}
.pill.warn{background:var(--warn-bg);color:var(--warn);border-color:var(--warn-border)}
.pill.info{background:var(--info-bg);color:var(--info);border-color:var(--info-border)}
.pill.bad{background:var(--err-bg);color:var(--err);border-color:var(--err-border)}

.table-wrap{width:100%;overflow-x:auto;border:1px solid var(--line);border-radius:12px}
table{width:100%;border-collapse:collapse;font-size:.84rem;min-width:860px}
thead th{text-align:left;padding:11px 12px;background:var(--paper);border-bottom:1px solid var(--line);font-size:.71rem;font-weight:800;text-transform:uppercase;letter-spacing:.03em;color:var(--muted);white-space:nowrap}
tbody td{text-align:left;padding:12px;border-bottom:1px solid var(--line);vertical-align:top}
tbody tr:last-child td{border-bottom:0}
tbody tr:hover td{background:#fafaf8}
tbody tr.highlight td{background:var(--ok-bg)}
.num{font-variant-numeric:tabular-nums;white-space:nowrap}
th.r,td.r{text-align:right}
.sub{display:block;font-size:.74rem;color:var(--muted);margin-top:3px;line-height:1.35}
.code-tag{display:inline-flex;align-items:center;gap:4px;margin-top:4px;padding:1px 7px;border-radius:999px;background:var(--paper);border:1px solid var(--line);font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:.7rem;font-weight:700;color:var(--muted)}
.code-tag svg{width:11px;height:11px}
.desc-clip{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;max-width:260px;overflow-wrap:anywhere}
.remarks-box{max-width:220px;font-size:.8rem;overflow-wrap:anywhere}
.remarks-box b{display:block;font-size:.67rem;text-transform:uppercase;letter-spacing:.03em;color:var(--muted);margin-top:4px}
.remarks-box b:first-child{margin-top:0}
.status-stack{display:flex;flex-direction:column;align-items:flex-start;gap:4px}
.cell-actions{display:flex;gap:5px;flex-wrap:wrap;align-items:center}
.empty{text-align:center;color:var(--muted);padding:26px 16px;font-size:.86rem;border:1px dashed #d6d6d1;border-radius:12px;background:var(--paper)}
.empty strong{display:block;color:var(--ink);margin-bottom:3px}
td.empty{border:0;border-radius:0;background:transparent}

/* Modals */
.modal-backdrop{display:none;position:fixed;inset:0;z-index:1000;background:rgba(15,32,25,.58);backdrop-filter:blur(2px);align-items:center;justify-content:center;padding:16px}
.modal-backdrop.open{display:flex}
.modal{width:100%;max-width:540px;max-height:92vh;overflow-y:auto;background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-lg);display:grid;gap:14px}
.modal-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px}
.modal h3{font-size:1.1rem;font-weight:800;letter-spacing:-.02em}
.modal-close{background:none;border:0;color:var(--muted);cursor:pointer;padding:4px;border-radius:6px}
.modal-close:hover{background:var(--paper);color:var(--ink)}
.modal-close svg{width:18px;height:18px}
.modal-actions{display:flex;justify-content:flex-end;gap:10px;flex-wrap:wrap;padding-top:4px}
.detail-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
.d-item{background:var(--paper);border:1px solid var(--line);border-radius:10px;padding:10px 12px}
.d-item.full{grid-column:1/-1}
.d-item span{display:block;font-size:.67rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);margin-bottom:2px}
.d-item div{font-size:.86rem;font-weight:600;overflow-wrap:anywhere;white-space:pre-wrap}
.modal-summary{background:var(--paper);border:1px solid var(--line);border-radius:10px;padding:11px 13px;font-size:.84rem;display:grid;gap:3px}
.modal-summary strong{font-size:.94rem;font-weight:800}

@media(max-width:640px){
  .form-row,.detail-grid{grid-template-columns:1fr}
  .topbar .pillbtn span{display:none}
  .date-pair{width:100%}
  .ctrl-date{flex:1}
}
@media print{
  .side,.topbar,.scrim,.no-print,.modal-backdrop,.controls,#logExpense{display:none !important}
  .print-only{display:block !important;margin-bottom:10px;font-size:.82rem;color:#333;border-bottom:1px solid #ccc;padding-bottom:8px}
  .app{display:block}
  .content{max-width:none;padding:0}
  .card,.kpi{box-shadow:none;break-inside:avoid}
  .table-wrap{overflow:visible;border:1px solid #ccc}
  table{min-width:0;font-size:.76rem}
  .desc-clip{display:block;-webkit-line-clamp:unset;max-width:none}
  tr[hidden]{display:none !important}
}
</style>
</head>
<body>
<div class="app">
<?php staff_sidebar_render($user, $cnt); ?>
<div class="main">
<header class="topbar">
    <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu"><?= admin_sidebar_ico('menu') ?></button>
    <div class="grow">Project Expenses · <?= h(date('l, F j, Y')) ?></div>
    <?php if ($canSubmit && $assignedProject): ?>
        <a class="pillbtn primary no-print" href="#logExpense" id="jumpLogBtn">
            <?= exp_ico('plus') ?><span>Log expense</span>
        </a>
    <?php endif; ?>
    <a class="pillbtn no-print" id="csvExportBtn" href="expenses.php?export=csv">
        <?= exp_ico('download') ?><span>Export CSV</span>
    </a>
    <button class="pillbtn no-print" type="button" onclick="window.print()">
        <?= exp_ico('print') ?><span>Print</span>
    </button>
</header>

<main class="content">
    <div class="print-only">
        <strong>ARCHION CWIMS — Staff Expense Report</strong><br>
        Submitted by: <?= h($user['full_name'] ?? $user['name'] ?? 'Staff') ?>
        <?= $assignedProject ? ' · Project: ' . h($assignedProject['project_name']) . ($assignedProject['project_code'] ? ' (' . h($assignedProject['project_code']) . ')' : '') : '' ?>
        · Generated: <?= h(date('M j, Y g:i A')) ?>
        · High-cost threshold: <?= h(peso($highCostThreshold)) ?>
    </div>

    <section class="page-head">
        <div>
            <h1>Project Expenses</h1>
            <p class="muted">
                <?php if ($assignedProject): ?>
                    <?= h($assignedProject['project_name']) ?><?= $assignedProject['project_code'] ? ' (' . h($assignedProject['project_code']) . ')' : '' ?><?= $assignedProject['location'] ? ' · ' . h($assignedProject['location']) : '' ?> · High-cost threshold: <strong><?= h(peso($highCostThreshold)) ?></strong>
                <?php else: ?>
                    Track your submitted expenses and review status. Expenses at or above <strong><?= h(peso($highCostThreshold)) ?></strong> require Administrator oversight.
                <?php endif; ?>
            </p>
        </div>
    </section>

    <?php if ($flash): [$fTone, $fMsg] = $flash; ?>
        <div class="msg <?= h(in_array($fTone, ['ok', 'warn', 'err'], true) ? $fTone : 'ok') ?>" role="<?= $fTone === 'err' ? 'alert' : 'status' ?>">
            <div><?= h($fMsg) ?></div>
            <button type="button" class="msg-close" aria-label="Dismiss message">&times;</button>
        </div>
    <?php endif; ?>

    <?php if ($dbError !== ''): ?>
        <div class="msg err" role="alert"><div><?= h($dbError) ?></div></div>
    <?php endif; ?>

    <?php if (!$assignedProject && $dbError === ''): ?>
        <div class="msg warn" role="alert">
            <div><strong>No active project is assigned to you yet.</strong> You can review your past submissions below, but ask your Project Manager to assign you to a project before logging new expenses.</div>
        </div>
    <?php elseif (!$canSubmit): ?>
        <div class="msg warn" role="alert">
            <div><strong>Read-only access.</strong> Your account does not currently have permission to submit or modify expenses.</div>
        </div>
    <?php endif; ?>

    <!-- KPI strip (filters the history table) -->
    <section class="kpis" aria-label="Expense summary">
        <button type="button" class="kpi <?= $totalCount === 0 ? 'is-zero' : '' ?>" data-kpi-filter="all">
            <span class="lbl">Total submitted</span>
            <span class="val"><?= h(peso($totalAmt)) ?></span>
            <span class="foot"><?= (int)$totalCount ?> expense<?= $totalCount === 1 ? '' : 's' ?></span>
        </button>
        <button type="button" class="kpi <?= $appCount === 0 ? 'is-zero' : '' ?>" data-kpi-filter="approved">
            <span class="lbl">Approved</span>
            <span class="val ok"><?= h(peso($appAmt)) ?></span>
            <span class="foot"><?= (int)$appCount ?> approved</span>
        </button>
        <button type="button" class="kpi <?= $pendCount === 0 ? 'is-zero' : '' ?>" data-kpi-filter="pending">
            <span class="lbl">Pending review</span>
            <span class="val <?= $pendCount > 0 ? 'warn' : '' ?>"><?= h(peso($pendAmt)) ?></span>
            <span class="foot"><?= (int)$pendCount ?> awaiting PM</span>
        </button>
        <button type="button" class="kpi <?= $rejCount === 0 ? 'is-zero' : '' ?>" data-kpi-filter="rejected">
            <span class="lbl">Rejected</span>
            <span class="val <?= $rejCount > 0 ? 'bad' : '' ?>"><?= (int)$rejCount ?></span>
            <span class="foot"><?= $rejCount > 0 ? h(peso($rejAmt)) . ' · needs resubmit' : 'None rejected' ?></span>
        </button>
        <button type="button" class="kpi <?= $highCount === 0 ? 'is-zero' : '' ?>" data-kpi-filter="high_cost">
            <span class="lbl">High-cost (&ge; <?= h(number_format($highCostThreshold / 1000, $highCostThreshold >= 1000 && fmod($highCostThreshold, 1000) == 0 ? 0 : 1)) ?>k)</span>
            <span class="val <?= $awaitAdminCount > 0 ? 'info' : '' ?>"><?= (int)$highCount ?></span>
            <span class="foot"><?= (int)$awaitAdminCount ?> awaiting Admin oversight</span>
        </button>
    </section>

    <!-- Project Budget Snapshot -->
    <?php if ($assignedProject): ?>
    <section class="card" aria-label="Project budget summary">
        <div class="card-head" style="margin-bottom:10px">
            <div>
                <h2>Project budget snapshot</h2>
                <p>Combined approved and pending expenses across <?= h($assignedProject['project_name']) ?></p>
            </div>
            <?php if ($isOverBudget): ?>
                <span class="pill bad"><?= exp_ico('warning') ?>Projected overrun</span>
            <?php endif; ?>
        </div>
        <div class="budget-grid">
            <div class="b-stat">
                <span>Project budget</span>
                <strong><?= h(peso($budgetStats['budget'])) ?></strong>
            </div>
            <div class="b-stat">
                <span>Approved spend</span>
                <strong class="ok"><?= h(peso($budgetStats['approved'])) ?></strong>
            </div>
            <div class="b-stat">
                <span>Pending approval</span>
                <strong class="<?= $budgetStats['pending'] > 0 ? 'warn' : '' ?>"><?= h(peso($budgetStats['pending'])) ?></strong>
            </div>
            <div class="b-stat">
                <span>Remaining (approved)</span>
                <strong class="<?= $budgetRem < 0 ? 'bad' : '' ?>"><?= h(peso($budgetRem)) ?></strong>
            </div>
        </div>
        <?php if ($budgetStats['budget'] > 0): ?>
            <div class="meter" role="img" aria-label="Budget utilization">
                <div class="seg-ok" style="width:<?= number_format($approvedPct, 2, '.', '') ?>%"></div>
                <?php if ($isOverBudget): ?>
                    <div class="seg-over" style="width:<?= number_format(max(0, 100 - $approvedPct), 2, '.', '') ?>%"></div>
                <?php else: ?>
                    <div class="seg-pend" style="width:<?= number_format($pendingPct, 2, '.', '') ?>%"></div>
                <?php endif; ?>
            </div>
            <div class="meter-legend">
                <span><i style="background:#7ea82a"></i>Approved (<?= number_format(($budgetStats['approved'] / $budgetStats['budget']) * 100, 1) ?>%)</span>
                <span><i style="background:<?= $isOverBudget ? 'var(--err)' : '#e2a93b' ?>"></i>Pending (<?= number_format(($budgetStats['pending'] / $budgetStats['budget']) * 100, 1) ?>%)</span>
                <span>Projected remaining after pending: <strong style="color:<?= $projectedRem < 0 ? 'var(--err)' : 'var(--ink)' ?>"><?= h(peso($projectedRem)) ?></strong></span>
            </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <!-- Log Expense Card -->
    <?php if ($canSubmit && $assignedProject): ?>
    <section class="card no-print" id="logExpense">
        <div class="card-head">
            <div>
                <h2>Log new expense</h2>
                <p>Submitting to <?= h($assignedProject['project_name']) ?>. All new entries start as pending for Project Manager approval.</p>
            </div>
        </div>

        <form method="post" action="expenses.php" id="createExpenseForm" class="form-grid">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <input type="hidden" name="action" value="create">

            <div class="grid2">
                <label class="field">
                    Category <small>(optional)</small>
                    <select id="c_category_id" name="category_id">
                        <option value="">Uncategorised</option>
                        <?php foreach ($categories as $c): ?>
                            <option value="<?= (int)$c['id'] ?>" <?= (string)$c['id'] === $formVals['category_id'] ? 'selected' : '' ?>><?= h($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label class="field">
                    Amount (₱)
                    <input id="c_amount" type="number" step="0.01" min="0.01" max="9999999999999.99" inputmode="decimal"
                           name="amount" value="<?= h($formVals['amount']) ?>" placeholder="0.00" required>
                </label>

                <label class="field">
                    Expense date
                    <input id="c_expense_date" type="date" name="expense_date"
                           min="2000-01-01" max="<?= h($today) ?>" value="<?= h($formVals['expense_date']) ?>" required>
                </label>

                <label class="field">
                    Receipt / OR No. <small>(optional)</small>
                    <input id="c_receipt_no" type="text" name="receipt_no" maxlength="100"
                           value="<?= h($formVals['receipt_no']) ?>" placeholder="e.g., OR-10232">
                </label>
            </div>

            <div class="inline-alert info" id="c_highCostWarn" hidden>
                <?= exp_ico('shield') ?>
                <span>This amount is at or above the high-cost threshold (<strong><?= h(peso($highCostThreshold)) ?></strong>) and will require Administrator oversight in addition to Project Manager review.</span>
            </div>
            <div class="inline-alert warn" id="c_budgetWarn" hidden>
                <?= exp_ico('warning') ?>
                <span></span>
            </div>
            <div class="inline-alert warn" id="c_dupReceiptWarn" hidden>
                <?= exp_ico('warning') ?>
                <span></span>
            </div>

            <label class="field">
                Description
                <textarea id="c_description" name="description" maxlength="2000" required
                          placeholder="Describe the expense item, supplier, or service rendered…"><?= h($formVals['description']) ?></textarea>
                <div class="field-foot">
                    <span>Be specific to speed up Project Manager approval.</span>
                    <span id="c_descCount">0 / 2000</span>
                </div>
            </label>

            <div class="form-actions">
                <button class="btn" type="submit" id="c_submitBtn"><?= exp_ico('plus') ?>Submit expense</button>
                <button class="btn line" type="reset" id="c_resetBtn">Clear form</button>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <!-- History Table -->
    <section class="card" id="history">
        <div class="card-head">
            <div>
                <h2>My submitted expenses</h2>
                <p>Track PM approval, Administrator oversight for high-cost items, and revise pending or rejected entries.</p>
            </div>
        </div>

        <?php if ($myExpenses): ?>
        <div class="controls no-print">
            <div class="controls-top">
                <div class="search-box">
                    <?= exp_ico('search') ?>
                    <label class="sr-only" for="searchInput">Search expenses</label>
                    <input type="search" id="searchInput" placeholder="Search #ID, description, receipt, category, remarks…" autocomplete="off">
                </div>
                <div class="tabs" role="tablist" aria-label="Filter by status">
                    <button type="button" class="tab-btn<?= $initStatus === 'all' ? ' active' : '' ?>" data-status="all">All</button>
                    <button type="button" class="tab-btn<?= $initStatus === 'pending' ? ' active' : '' ?>" data-status="pending">Pending</button>
                    <button type="button" class="tab-btn<?= $initStatus === 'approved' ? ' active' : '' ?>" data-status="approved">Approved</button>
                    <button type="button" class="tab-btn<?= $initStatus === 'rejected' ? ' active' : '' ?>" data-status="rejected">Rejected</button>
                    <button type="button" class="tab-btn<?= $initStatus === 'high_cost' ? ' active' : '' ?>" data-status="high_cost">High-cost</button>
                </div>
            </div>
            <div class="controls-bot">
                <label class="sr-only" for="catFilter">Filter by category</label>
                <select id="catFilter" class="ctrl-select">
                    <option value="0">All categories</option>
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= (int)$c['id'] ?>"><?= h($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="date-pair">
                    <label for="fromDate">From</label>
                    <input type="date" id="fromDate" class="ctrl-date" max="<?= h($today) ?>">
                </div>
                <div class="date-pair">
                    <label for="toDate">To</label>
                    <input type="date" id="toDate" class="ctrl-date" max="<?= h($today) ?>">
                </div>
                <label class="sr-only" for="sortSelect">Sort expenses</label>
                <select id="sortSelect" class="ctrl-select">
                    <option value="default">Sort: Rejected / newest</option>
                    <option value="date_desc">Sort: Date (newest)</option>
                    <option value="date_asc">Sort: Date (oldest)</option>
                    <option value="amt_desc">Sort: Highest amount</option>
                    <option value="amt_asc">Sort: Lowest amount</option>
                </select>
                <button type="button" class="btn sm line" id="clearFiltersBtn" hidden>Clear filters</button>
            </div>
        </div>

        <div class="filter-meta">
            <span>Showing <strong id="visibleCount"><?= (int)$totalCount ?></strong> of <strong><?= (int)$totalCount ?></strong> expense<?= $totalCount === 1 ? '' : 's' ?></span>
            <span>Filtered total: <strong id="visibleTotal"><?= h(peso($totalAmt)) ?></strong></span>
        </div>
        <?php endif; ?>

        <?php if (!$myExpenses): ?>
            <div class="empty"><strong>No expenses submitted yet</strong>Once you log an expense above, you can track its approval and oversight status here.</div>
        <?php else: ?>
        <div class="table-wrap">
            <table id="expTable">
                <thead>
                    <tr>
                        <th>ID / Date</th>
                        <th>Project / Category</th>
                        <th>Description / Receipt</th>
                        <th class="r">Amount</th>
                        <th>Status / Oversight</th>
                        <th>Remarks</th>
                        <th class="no-print">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($myExpenses as $idx => $e):
                    $eid        = (int)$e['id'];
                    $amt        = (float)$e['amount'];
                    $isHigh     = ($amt >= $highCostThreshold);
                    $hasAdmin   = !empty($e['admin_reviewed_by']);
                    $rc         = ($e['receipt_no'] !== null && $e['receipt_no'] !== '') ? (string)$e['receipt_no'] : '';
                    $catName    = ($e['category_name'] !== null && $e['category_name'] !== '') ? (string)$e['category_name'] : 'Uncategorised';
                    $isHit      = ($preExpId === $eid);
                    $searchHay  = strtolower(trim(
                        '#' . $eid . ' ' . $e['description'] . ' ' . $rc . ' ' . $catName . ' '
                        . $e['project_name'] . ' ' . ($e['project_code'] ?? '') . ' '
                        . ($e['remarks'] ?? '') . ' ' . ($e['admin_remarks'] ?? '')
                    ));
                    $oversightLabel = !$isHigh ? '' : ($hasAdmin ? 'Admin reviewed' : ($e['status'] === 'rejected' ? 'High-cost' : 'Awaiting Admin'));
                ?>
                    <tr class="exp-row<?= $isHit ? ' highlight' : '' ?>"
                        id="expense-<?= $eid ?>"
                        data-id="<?= $eid ?>"
                        data-order="<?= (int)$idx ?>"
                        data-status="<?= h($e['status']) ?>"
                        data-high="<?= $isHigh ? '1' : '0' ?>"
                        data-cat="<?= (int)($e['category_id'] ?? 0) ?>"
                        data-date="<?= h($e['expense_date']) ?>"
                        data-amount="<?= h(number_format($amt, 2, '.', '')) ?>"
                        data-search="<?= h($searchHay) ?>"
                        data-project="<?= h($e['project_name']) ?>"
                        data-project-code="<?= h((string)($e['project_code'] ?? '')) ?>"
                        data-cat-name="<?= h($catName) ?>"
                        data-receipt="<?= h($rc) ?>"
                        data-desc="<?= h($e['description']) ?>"
                        data-created="<?= h(dtfmt($e['created_at'])) ?>"
                        data-reviewer="<?= h((string)($e['reviewed_by_name'] ?? '')) ?>"
                        data-reviewed-at="<?= h($e['reviewed_at'] ? dtfmt($e['reviewed_at']) : '') ?>"
                        data-remarks="<?= h((string)($e['remarks'] ?? '')) ?>"
                        data-admin-reviewer="<?= h((string)($e['admin_reviewed_by_name'] ?? '')) ?>"
                        data-admin-reviewed-at="<?= h($e['admin_reviewed_at'] ? dtfmt($e['admin_reviewed_at']) : '') ?>"
                        data-admin-remarks="<?= h((string)($e['admin_remarks'] ?? '')) ?>"
                        data-oversight="<?= h($oversightLabel) ?>">
                        <td class="num">
                            <strong>#<?= $eid ?></strong>
                            <span class="sub"><?= h(dfmt($e['expense_date'])) ?></span>
                            <span class="sub" style="font-size:.69rem">Logged <?= h(date('M j', strtotime((string)$e['created_at']))) ?></span>
                        </td>
                        <td>
                            <strong><?= h($e['project_name']) ?></strong>
                            <span class="sub"><?= h($catName) ?></span>
                        </td>
                        <td>
                            <div class="desc-clip"><?= h($e['description']) ?></div>
                            <?php if ($rc !== ''): ?>
                                <span class="code-tag"><?= exp_ico('receipt') ?><?= h($rc) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="num r">
                            <strong><?= h(peso($amt)) ?></strong>
                            <?php if ($isHigh): ?>
                                <span class="sub"><span class="pill info"><?= exp_ico('shield') ?>High-cost</span></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="status-stack">
                                <?= ui_pill((string)$e['status']) ?>
                                <?php if (!empty($e['reviewed_by_name'])): ?>
                                    <span class="sub">PM: <?= h($e['reviewed_by_name']) ?><?= $e['reviewed_at'] ? '<br>' . h(dtfmt($e['reviewed_at'])) : '' ?></span>
                                <?php endif; ?>
                                <?php if ($isHigh): ?>
                                    <?php if ($hasAdmin): ?>
                                        <span class="pill ok"><?= exp_ico('shield') ?>Admin reviewed</span>
                                        <span class="sub"><?= h($e['admin_reviewed_by_name'] ?? 'Admin') ?><?= $e['admin_reviewed_at'] ? '<br>' . h(dtfmt($e['admin_reviewed_at'])) : '' ?></span>
                                    <?php elseif ($e['status'] !== 'rejected'): ?>
                                        <span class="pill info">Awaiting Admin oversight</span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td class="remarks-box">
                            <?php if (!empty($e['remarks'])): ?>
                                <b>PM</b>
                                <div><?= h($e['remarks']) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($e['admin_remarks'])): ?>
                                <b>Admin</b>
                                <div><?= h($e['admin_remarks']) ?></div>
                            <?php endif; ?>
                            <?php if (empty($e['remarks']) && empty($e['admin_remarks'])): ?>
                                <span class="muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="no-print">
                            <div class="cell-actions">
                                <button type="button" class="btn sm line js-view" data-row="expense-<?= $eid ?>" title="View full details">
                                    <?= exp_ico('eye') ?>View
                                </button>
                                <?php if ($e['status'] === 'pending' && $canSubmit): ?>
                                    <button type="button" class="btn sm line js-edit" data-row="expense-<?= $eid ?>" title="Edit pending expense">
                                        <?= exp_ico('edit') ?>Edit
                                    </button>
                                    <button type="button" class="btn sm danger-outline js-delete" data-row="expense-<?= $eid ?>" title="Withdraw pending expense">
                                        <?= exp_ico('trash') ?>Withdraw
                                    </button>
                                <?php elseif ($e['status'] === 'rejected' && $canSubmit && $canTrackOwn): ?>
                                    <button type="button" class="btn sm js-resubmit" data-row="expense-<?= $eid ?>" title="Revise and resubmit">
                                        <?= exp_ico('refresh') ?>Resubmit
                                    </button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                    <tr id="noMatchRow" hidden><td colspan="7" class="empty">No expenses match your current filters.</td></tr>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</main>
</div>
</div>

<!-- Modal: View Expense Details -->
<div class="modal-backdrop no-print" id="viewModal" role="dialog" aria-modal="true" aria-labelledby="viewModalTitle">
    <div class="modal">
        <div class="modal-head">
            <h3 id="viewModalTitle">Expense Details</h3>
            <button type="button" class="modal-close" data-close-modal="viewModal" aria-label="Close modal"><?= exp_ico('x') ?></button>
        </div>
        <div class="detail-grid" id="viewBody"></div>
        <div class="modal-actions">
            <button type="button" class="btn line" data-close-modal="viewModal">Close</button>
        </div>
    </div>
</div>

<!-- Modal: Edit Pending / Resubmit Rejected Expense -->
<?php if ($canSubmit): ?>
<div class="modal-backdrop no-print" id="editModal" role="dialog" aria-modal="true" aria-labelledby="editModalTitle">
    <div class="modal">
        <div class="modal-head">
            <h3 id="editModalTitle">Edit Expense</h3>
            <button type="button" class="modal-close" data-close-modal="editModal" aria-label="Close modal"><?= exp_ico('x') ?></button>
        </div>
        <div class="inline-alert warn" id="m_rejectBanner" hidden>
            <?= exp_ico('warning') ?>
            <span id="m_rejectText"></span>
        </div>
        <div class="inline-alert err" id="m_errorBanner" hidden>
            <?= exp_ico('warning') ?>
            <span id="m_errorText"></span>
        </div>
        <form method="post" action="expenses.php" id="editExpenseForm" class="form-grid">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <input type="hidden" name="action" id="m_action" value="edit">
            <input type="hidden" name="expense_id" id="m_id" value="">

            <div class="form-row">
                <label class="field">
                    Category <small>(optional)</small>
                    <select name="category_id" id="m_category_id">
                        <option value="">Uncategorised</option>
                        <?php foreach ($categories as $c): ?>
                            <option value="<?= (int)$c['id'] ?>"><?= h($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="field">
                    Amount (₱)
                    <input type="number" step="0.01" min="0.01" max="9999999999999.99" inputmode="decimal"
                           name="amount" id="m_amount" required>
                </label>
            </div>

            <div class="form-row">
                <label class="field">
                    Expense date
                    <input type="date" name="expense_date" id="m_expense_date" min="2000-01-01" max="<?= h($today) ?>" required>
                </label>
                <label class="field">
                    Receipt / OR No. <small>(optional)</small>
                    <input type="text" name="receipt_no" id="m_receipt_no" maxlength="100" placeholder="e.g., OR-10232">
                </label>
            </div>

            <div class="inline-alert info" id="m_highCostWarn" hidden>
                <?= exp_ico('shield') ?>
                <span>At or above <strong><?= h(peso($highCostThreshold)) ?></strong> — requires Administrator oversight after PM review.</span>
            </div>

            <label class="field">
                Description
                <textarea name="description" id="m_description" maxlength="2000" required></textarea>
            </label>

            <div class="modal-actions">
                <button type="button" class="btn line" data-close-modal="editModal">Cancel</button>
                <button type="submit" class="btn" id="m_submitBtn">Save changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Confirm Withdraw Pending Expense -->
<div class="modal-backdrop no-print" id="deleteModal" role="dialog" aria-modal="true" aria-labelledby="deleteModalTitle">
    <div class="modal">
        <div class="modal-head">
            <h3 id="deleteModalTitle">Withdraw pending expense?</h3>
            <button type="button" class="modal-close" data-close-modal="deleteModal" aria-label="Close modal"><?= exp_ico('x') ?></button>
        </div>
        <div class="modal-summary">
            <strong id="delSummaryTitle">—</strong>
            <span id="delSummarySub">—</span>
        </div>
        <p class="muted" style="font-size:.82rem">This removes the pending expense record before Project Manager review. A record of the withdrawal will remain in the audit log.</p>
        <form method="post" action="expenses.php" id="deleteExpenseForm">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="expense_id" id="delId" value="">
            <div class="modal-actions">
                <button type="button" class="btn line" data-close-modal="deleteModal">Keep expense</button>
                <button type="submit" class="btn danger" id="delSubmitBtn">Withdraw expense</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
(() => {
  const THRESHOLD        = <?= json_encode($highCostThreshold) ?>;
  const PROJECT_BUDGET   = <?= json_encode($budgetStats['budget']) ?>;
  const PROJECT_REM      = <?= json_encode($projectedRem) ?>;
  const EXISTING_RECEIPT = <?= json_encode($existingReceipts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  const REOPEN_MODAL     = <?= json_encode($reopenModal, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

  const fmtPeso = (n) => '₱' + Number(n || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  /* ---- flash dismiss ---- */
  document.addEventListener('click', (e) => {
    const x = e.target.closest('.msg-close');
    if (x) x.closest('.msg')?.remove();
  });

  /* ---- modal helpers ---- */
  const openModal = (id) => {
    const el = document.getElementById(id);
    if (!el) return;
    el.classList.add('open');
    const first = el.querySelector('input:not([type="hidden"]), select, textarea');
    if (first) setTimeout(() => first.focus(), 40);
  };
  const closeModal = (id) => document.getElementById(id)?.classList.remove('open');
  document.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-close-modal]');
    if (btn) closeModal(btn.dataset.closeModal);
    if (e.target.classList.contains('modal-backdrop')) e.target.classList.remove('open');
  });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      document.querySelectorAll('.modal-backdrop.open').forEach((m) => m.classList.remove('open'));
    }
  });

  /* ---- Create form live helpers ---- */
  const cAmt      = document.getElementById('c_amount');
  const cReceipt  = document.getElementById('c_receipt_no');
  const cDesc     = document.getElementById('c_description');
  const cDescCnt  = document.getElementById('c_descCount');
  const cHighWarn = document.getElementById('c_highCostWarn');
  const cBudWarn  = document.getElementById('c_budgetWarn');
  const cDupWarn  = document.getElementById('c_dupReceiptWarn');
  const cReset    = document.getElementById('c_resetBtn');

  const syncCreateHints = () => {
    if (cDesc && cDescCnt) cDescCnt.textContent = `${cDesc.value.length} / 2000`;
    if (cAmt && cHighWarn) {
      const v = parseFloat(cAmt.value);
      cHighWarn.hidden = !(Number.isFinite(v) && v >= THRESHOLD);
      if (cBudWarn) {
        const over = Number.isFinite(v) && v > 0 && PROJECT_BUDGET > 0 && (PROJECT_REM - v) < 0;
        cBudWarn.hidden = !over;
        if (over) {
          cBudWarn.querySelector('span').textContent =
            `This expense will exceed the project budget by ${fmtPeso(Math.abs(PROJECT_REM - v))} (including pending expenses).`;
        }
      }
    }
    if (cReceipt && cDupWarn) {
      const k = cReceipt.value.trim().toLowerCase();
      const hitId = k && Object.prototype.hasOwnProperty.call(EXISTING_RECEIPT, k) ? EXISTING_RECEIPT[k] : 0;
      cDupWarn.hidden = !hitId;
      if (hitId) {
        cDupWarn.querySelector('span').textContent =
          `Receipt "${cReceipt.value.trim()}" already appears on expense #${hitId}. Double-check that this isn't a duplicate entry.`;
      }
    }
  };
  if (cAmt) cAmt.addEventListener('input', syncCreateHints);
  if (cReceipt) cReceipt.addEventListener('input', syncCreateHints);
  if (cDesc) cDesc.addEventListener('input', syncCreateHints);
  if (cReset) cReset.addEventListener('click', () => setTimeout(syncCreateHints, 0));
  syncCreateHints();

  /* ---- Filtering, sorting, KPI sync & CSV export link ---- */
  const tbody     = document.querySelector('#expTable tbody');
  const searchEl  = document.getElementById('searchInput');
  const catEl     = document.getElementById('catFilter');
  const fromEl    = document.getElementById('fromDate');
  const toEl      = document.getElementById('toDate');
  const sortEl    = document.getElementById('sortSelect');
  const clearBtn  = document.getElementById('clearFiltersBtn');
  const noMatch   = document.getElementById('noMatchRow');
  const visCntEl  = document.getElementById('visibleCount');
  const visTotEl  = document.getElementById('visibleTotal');
  const csvBtn    = document.getElementById('csvExportBtn');
  const tabs      = document.querySelectorAll('.tab-btn[data-status]');
  const kpiBtns   = document.querySelectorAll('.kpi[data-kpi-filter]');
  let activeStatus = <?= json_encode($initStatus) ?>;

  const updateCsvLink = () => {
    if (!csvBtn) return;
    const p = new URLSearchParams({ export: 'csv' });
    if (activeStatus && activeStatus !== 'all') p.set('status', activeStatus);
    if (catEl && catEl.value !== '0') p.set('category_id', catEl.value);
    if (fromEl && fromEl.value) p.set('from', fromEl.value);
    if (toEl && toEl.value) p.set('to', toEl.value);
    if (searchEl && searchEl.value.trim()) p.set('q', searchEl.value.trim());
    csvBtn.href = 'expenses.php?' + p.toString();
  };

  const applyFilters = () => {
    kpiBtns.forEach((b) => b.classList.toggle('is-active', b.dataset.kpiFilter === activeStatus));
    tabs.forEach((t) => t.classList.toggle('active', t.dataset.status === activeStatus));
    updateCsvLink();

    if (!tbody) return;
    const q    = (searchEl?.value || '').trim().toLowerCase();
    const cat  = catEl ? catEl.value : '0';
    const from = fromEl ? fromEl.value : '';
    const to   = toEl ? toEl.value : '';
    const mode = sortEl ? sortEl.value : 'default';

    const rows = Array.from(tbody.querySelectorAll('.exp-row'));
    let shown = 0, total = 0;

    rows.forEach((tr) => {
      const okStatus = activeStatus === 'all'
        || (activeStatus === 'high_cost' && tr.dataset.high === '1')
        || tr.dataset.status === activeStatus;
      const okCat  = cat === '0' || tr.dataset.cat === cat;
      const okFrom = !from || tr.dataset.date >= from;
      const okTo   = !to   || tr.dataset.date <= to;
      const okQ    = !q    || (tr.dataset.search || '').includes(q);
      const vis = okStatus && okCat && okFrom && okTo && okQ;
      tr.hidden = !vis;
      if (vis) {
        shown++;
        total += parseFloat(tr.dataset.amount || '0') || 0;
      }
    });

    rows.sort((a, b) => {
      if (mode === 'date_desc') return b.dataset.date.localeCompare(a.dataset.date) || (+b.dataset.id) - (+a.dataset.id);
      if (mode === 'date_asc')  return a.dataset.date.localeCompare(b.dataset.date) || (+a.dataset.id) - (+b.dataset.id);
      if (mode === 'amt_desc')  return (+b.dataset.amount) - (+a.dataset.amount);
      if (mode === 'amt_asc')   return (+a.dataset.amount) - (+b.dataset.amount);
      return (+a.dataset.order) - (+b.dataset.order);
    }).forEach((tr) => tbody.insertBefore(tr, noMatch));

    if (noMatch) noMatch.hidden = rows.length === 0 || shown > 0;
    if (visCntEl) visCntEl.textContent = String(shown);
    if (visTotEl) visTotEl.textContent = fmtPeso(total);
    if (clearBtn) {
      const dirty = activeStatus !== 'all' || cat !== '0' || !!from || !!to || !!q || mode !== 'default';
      clearBtn.hidden = !dirty;
    }
  };

  tabs.forEach((t) => t.addEventListener('click', () => {
    activeStatus = t.dataset.status || 'all';
    applyFilters();
  }));
  kpiBtns.forEach((b) => b.addEventListener('click', () => {
    activeStatus = b.dataset.kpiFilter || 'all';
    applyFilters();
    document.getElementById('history')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }));
  [searchEl, fromEl, toEl].forEach((el) => el && el.addEventListener('input', applyFilters));
  [catEl, sortEl].forEach((el) => el && el.addEventListener('change', applyFilters));
  if (clearBtn) {
    clearBtn.addEventListener('click', () => {
      activeStatus = 'all';
      if (searchEl) searchEl.value = '';
      if (catEl) catEl.value = '0';
      if (fromEl) fromEl.value = '';
      if (toEl) toEl.value = '';
      if (sortEl) sortEl.value = 'default';
      applyFilters();
    });
  }
  applyFilters();

  /* ---- View Details modal ---- */
  const viewBody  = document.getElementById('viewBody');
  const viewTitle = document.getElementById('viewModalTitle');
  const addDetail = (label, val, full = false) => {
    const wrap = document.createElement('div');
    wrap.className = 'd-item' + (full ? ' full' : '');
    const sp = document.createElement('span');
    sp.textContent = label;
    const dv = document.createElement('div');
    dv.textContent = val || '—';
    wrap.append(sp, dv);
    viewBody.appendChild(wrap);
  };
  document.addEventListener('click', (e) => {
    const btn = e.target.closest('.js-view');
    if (!btn || !viewBody) return;
    const tr = document.getElementById(btn.dataset.row);
    if (!tr) return;
    const d = tr.dataset;
    viewTitle.textContent = `Expense #${d.id}`;
    viewBody.innerHTML = '';
    addDetail('Project', d.projectCode ? `${d.project} (${d.projectCode})` : d.project);
    addDetail('Category', d.catName);
    addDetail('Amount', fmtPeso(d.amount));
    addDetail('Status', d.status.charAt(0).toUpperCase() + d.status.slice(1) + (d.oversight ? ` · ${d.oversight}` : ''));
    addDetail('Expense date', d.date);
    addDetail('Receipt / OR No.', d.receipt || '—');
    addDetail('Submitted at', d.created);
    addDetail('PM review', d.reviewer ? `${d.reviewer}${d.reviewedAt ? ' · ' + d.reviewedAt : ''}` : 'Not yet reviewed');
    addDetail('Description', d.desc, true);
    if (d.remarks) addDetail('PM remarks', d.remarks, true);
    if (d.high === '1') {
      addDetail('Admin oversight', d.adminReviewer ? `${d.adminReviewer}${d.adminReviewedAt ? ' · ' + d.adminReviewedAt : ''}` : (d.status === 'rejected' ? 'Rejected before Admin review' : 'Awaiting Administrator oversight'), true);
      if (d.adminRemarks) addDetail('Admin remarks', d.adminRemarks, true);
    }
    openModal('viewModal');
  });

  /* ---- Edit / Resubmit modal ---- */
  const mAction    = document.getElementById('m_action');
  const mId        = document.getElementById('m_id');
  const mCat       = document.getElementById('m_category_id');
  const mAmt       = document.getElementById('m_amount');
  const mDate      = document.getElementById('m_expense_date');
  const mReceipt   = document.getElementById('m_receipt_no');
  const mDesc      = document.getElementById('m_description');
  const mTitle     = document.getElementById('editModalTitle');
  const mSubmit    = document.getElementById('m_submitBtn');
  const mRejBanner = document.getElementById('m_rejectBanner');
  const mRejText   = document.getElementById('m_rejectText');
  const mErrBanner = document.getElementById('m_errorBanner');
  const mErrText   = document.getElementById('m_errorText');
  const mHighWarn  = document.getElementById('m_highCostWarn');

  const syncModalHighCost = () => {
    if (!mAmt || !mHighWarn) return;
    const v = parseFloat(mAmt.value);
    mHighWarn.hidden = !(Number.isFinite(v) && v >= THRESHOLD);
  };
  if (mAmt) mAmt.addEventListener('input', syncModalHighCost);

  const openEditOrResubmit = (mode, tr, override = null) => {
    if (!mAction) return;
    const isResub = mode === 'resubmit';
    const d = tr ? tr.dataset : {};
    mAction.value = mode;
    mId.value = override ? String(override.id) : (d.id || '');
    mCat.value = override ? override.category_id : (d.cat === '0' ? '' : (d.cat || ''));
    mAmt.value = override ? override.amount : (d.amount || '');
    mDate.value = override ? override.expense_date : (d.date || '');
    mReceipt.value = override ? override.receipt_no : (d.receipt || '');
    mDesc.value = override ? override.description : (d.desc || '');
    mTitle.textContent = isResub ? `Resubmit Expense #${mId.value}` : `Edit Pending Expense #${mId.value}`;
    mSubmit.textContent = isResub ? 'Resubmit for review' : 'Save changes';

    if (mRejBanner && mRejText) {
      const notes = [];
      if (isResub && d.remarks) notes.push('PM: ' + d.remarks);
      if (isResub && d.adminRemarks) notes.push('Admin: ' + d.adminRemarks);
      mRejBanner.hidden = !isResub || notes.length === 0;
      mRejText.textContent = notes.length ? 'Previous feedback — ' + notes.join(' | ') : '';
    }
    if (mErrBanner && mErrText) {
      const err = override?.error || '';
      mErrBanner.hidden = !err;
      mErrText.textContent = err;
    }
    syncModalHighCost();
    openModal('editModal');
  };

  document.addEventListener('click', (e) => {
    const editBtn = e.target.closest('.js-edit');
    if (editBtn) {
      openEditOrResubmit('edit', document.getElementById(editBtn.dataset.row));
      return;
    }
    const resubBtn = e.target.closest('.js-resubmit');
    if (resubBtn) {
      openEditOrResubmit('resubmit', document.getElementById(resubBtn.dataset.row));
    }
  });

  /* ---- Withdraw / Delete modal ---- */
  const delId    = document.getElementById('delId');
  const delTitle = document.getElementById('delSummaryTitle');
  const delSub   = document.getElementById('delSummarySub');
  document.addEventListener('click', (e) => {
    const btn = e.target.closest('.js-delete');
    if (!btn || !delId) return;
    const tr = document.getElementById(btn.dataset.row);
    if (!tr) return;
    const d = tr.dataset;
    delId.value = d.id || '';
    delTitle.textContent = `Expense #${d.id} · ${fmtPeso(d.amount)}`;
    delSub.textContent = `${d.date} · ${d.desc.length > 100 ? d.desc.slice(0, 100) + '…' : d.desc}`;
    openModal('deleteModal');
  });

  /* ---- prevent double submit ---- */
  [
    ['createExpenseForm', 'c_submitBtn', 'Submitting…'],
    ['editExpenseForm', 'm_submitBtn', 'Saving…'],
    ['deleteExpenseForm', 'delSubmitBtn', 'Withdrawing…'],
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

  /* ---- deep links & validation reopen ---- */
  if (REOPEN_MODAL && REOPEN_MODAL.id) {
    openEditOrResubmit(REOPEN_MODAL.mode, document.getElementById('expense-' + REOPEN_MODAL.id), REOPEN_MODAL);
  }
  <?php if ($preExpId > 0): ?>
  const hitRow = document.getElementById('expense-<?= (int)$preExpId ?>');
  if (hitRow) hitRow.scrollIntoView({ behavior: 'smooth', block: 'center' });
  <?php elseif ($focusNew): ?>
  document.getElementById('logExpense')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  setTimeout(() => document.getElementById('c_amount')?.focus(), 180);
  <?php endif; ?>
})();
</script>
</body>
</html>