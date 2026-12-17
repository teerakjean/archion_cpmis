<?php
/*
 * ARCHION admin: Backup & maintenance (FR-03, permission: system.maintenance)
 * Aligned with _sidebar.php, settings.php, high_cost_expenses.php,
 * and the archion_cwims database schema.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('Admin');
require_once __DIR__ . '/_sidebar.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

/* ---- database connection (same fallback pattern as settings.php / dashboard.php) ---- */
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
    error_log('[ARCHION maintenance] time_zone: ' . $e->getMessage());
}

/* ---- small helpers ---- */
if (!function_exists('h')) {
    function h($v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('num')) {
    function num(array $r, string $k): float
    {
        return (float)($r[$k] ?? 0);
    }
}
if (!function_exists('qty')) {
    function qty($v): string
    {
        return rtrim(rtrim(number_format((float)$v, 2, '.', ','), '0'), '.');
    }
}
if (!function_exists('ago')) {
    function ago($ts): string
    {
        if (!$ts) {
            return '—';
        }
        $time = strtotime((string)$ts);
        if ($time === false) {
            return '—';
        }
        $d = time() - $time;
        if ($d < 60) {
            return 'just now';
        }
        if ($d < 3600) {
            return floor($d / 60) . ' min ago';
        }
        if ($d < 86400) {
            return floor($d / 3600) . ' h ago';
        }
        return floor($d / 86400) . ' d ago';
    }
}
function mt_bytes(int $bytes): string
{
    if ($bytes <= 0) {
        return '0 B';
    }
    $units = ['B', 'KB', 'MB', 'GB'];
    $i = min((int)floor(log($bytes, 1024)), count($units) - 1);
    return round($bytes / (1024 ** $i), 2) . ' ' . $units[$i];
}
function mt_uid(): ?int
{
    global $user;
    $id = (int)($user['id'] ?? $user['user_id'] ?? $_SESSION['user_id'] ?? ($_SESSION['user']['id'] ?? 0));
    return $id > 0 ? $id : null;
}
function mt_has_table(string $t): bool
{
    static $cache = [];
    if (!isset($cache[$t])) {
        try {
            $st = db()->prepare(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
            );
            $st->execute([$t]);
            $cache[$t] = (int)$st->fetchColumn() > 0;
        } catch (Throwable $e) {
            $cache[$t] = false;
        }
    }
    return $cache[$t];
}
function mt_audit(string $action, ?int $recordId, string $remarks): void
{
    if (!mt_has_table('audit_log')) {
        return;
    }
    try {
        db()->prepare(
            'INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks, ip_address)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            mt_uid(),
            mb_substr($action, 0, 100),
            'system',
            $recordId,
            $remarks,
            mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
        ]);
    } catch (Throwable $e) {
        error_log('[ARCHION maintenance] audit: ' . $e->getMessage());
    }
}
function mt_flash(string $type, string $msg): void
{
    $_SESSION['mt_flash'] = [$type, $msg];
}
function mt_go(): void
{
    $self = basename($_SERVER['SCRIPT_NAME'] ?? 'maintenance.php');
    header('Location: ' . $self);
    exit;
}

if (empty($_SESSION['mt_csrf'])) {
    $_SESSION['mt_csrf'] = bin2hex(random_bytes(24));
}
$csrf = $_SESSION['mt_csrf'];

$backupDir = __DIR__ . '/../backups';

/* ---- SQL dump builder for archion_cwims ---- */
function mt_build_sql_dump(PDO $pdo, string $dbName): string
{
    $out = [];
    $out[] = "-- ARCHION CWIMS SQL Backup";
    $out[] = "-- Database: `" . str_replace('`', '', $dbName) . "`";
    $out[] = "-- Generated: " . gmdate('Y-m-d H:i:s') . " UTC";
    $out[] = "";
    $out[] = "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";";
    $out[] = "START TRANSACTION;";
    $out[] = "SET time_zone = \"+00:00\";";
    $out[] = "SET FOREIGN_KEY_CHECKS = 0;";
    $out[] = "";

    $baseTables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
    foreach ($baseTables as $row) {
        $tbl = (string)$row[0];
        $createRow = $pdo->query("SHOW CREATE TABLE `" . str_replace('`', '', $tbl) . "`")->fetch(PDO::FETCH_ASSOC);
        $createSql = $createRow['Create Table'] ?? '';
        $out[] = "-- Table structure for `" . $tbl . "`";
        $out[] = "DROP TABLE IF EXISTS `" . $tbl . "`;";
        $out[] = $createSql . ";";
        $out[] = "";

        $stmt = $pdo->query("SELECT * FROM `" . str_replace('`', '', $tbl) . "`");
        $cols = null;
        while ($rec = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($cols === null) {
                $cols = array_keys($rec);
            }
            $vals = [];
            foreach ($rec as $v) {
                if ($v === null) {
                    $vals[] = 'NULL';
                } elseif (is_int($v) || is_float($v)) {
                    $vals[] = (string)$v;
                } else {
                    $vals[] = $pdo->quote((string)$v);
                }
            }
            $colList = '`' . implode('`, `', array_map(fn($c) => str_replace('`', '', (string)$c), $cols)) . '`';
            $out[] = "INSERT INTO `" . $tbl . "` (" . $colList . ") VALUES (" . implode(', ', $vals) . ");";
        }
        $out[] = "";
    }

    $views = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'VIEW'")->fetchAll(PDO::FETCH_NUM);
    foreach ($views as $row) {
        $vw = (string)$row[0];
        $createRow = $pdo->query("SHOW CREATE VIEW `" . str_replace('`', '', $vw) . "`")->fetch(PDO::FETCH_ASSOC);
        $createSql = $createRow['Create View'] ?? '';
        $out[] = "-- View structure for `" . $vw . "`";
        $out[] = "DROP VIEW IF EXISTS `" . $vw . "`;";
        $out[] = $createSql . ";";
        $out[] = "";
    }

    $triggers = $pdo->query("SHOW TRIGGERS")->fetchAll(PDO::FETCH_ASSOC);
    if ($triggers) {
        $out[] = "-- Triggers";
        $out[] = "DELIMITER $$";
        foreach ($triggers as $trg) {
            $tName = str_replace('`', '', (string)($trg['Trigger'] ?? ''));
            $timing = (string)($trg['Timing'] ?? 'BEFORE');
            $event = (string)($trg['Event'] ?? 'INSERT');
            $onTbl = str_replace('`', '', (string)($trg['Table'] ?? ''));
            $stmtSql = (string)($trg['Statement'] ?? '');
            $out[] = "DROP TRIGGER IF EXISTS `" . $tName . "`$$";
            $out[] = "CREATE TRIGGER `" . $tName . "` " . $timing . " " . $event . " ON `" . $onTbl . "` FOR EACH ROW";
            $out[] = $stmtSql . "$$";
        }
        $out[] = "DELIMITER ;";
        $out[] = "";
    }

    $out[] = "SET FOREIGN_KEY_CHECKS = 1;";
    $out[] = "COMMIT;";
    return implode("\n", $out) . "\n";
}

/* ------------------------------------------------------------------
 * POST ACTIONS (Backup export / Optimize tables / Prune login attempts)
 * ------------------------------------------------------------------ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        mt_flash('err', 'Your form session expired. Refresh the page and try again.');
        mt_go();
    }

    $action = (string)($_POST['action'] ?? '');

    try {
        $pdo = db();

        if ($action === 'create_backup') {
            $sqlDump = mt_build_sql_dump($pdo, DB_NAME);
            $stamp   = date('Ymd_His');
            $safeDb  = preg_replace('/[^a-zA-Z0-9_-]/', '_', DB_NAME) ?: 'archion_cwims';
            $fname   = $safeDb . '_' . $stamp . '.sql';

            $savedPath = null;
            if (@is_dir($backupDir) || @mkdir($backupDir, 0750, true)) {
                $candidate = $backupDir . DIRECTORY_SEPARATOR . $fname;
                if (@file_put_contents($candidate, $sqlDump) !== false) {
                    $savedPath = $candidate;
                }
            }

            mt_audit(
                'Database backup',
                null,
                'Generated SQL backup ' . $fname . ' (' . mt_bytes(strlen($sqlDump)) . ')' . ($savedPath ? ' and saved copy' : '')
            );

            if (!empty($_POST['download']) && !headers_sent()) {
                header('Content-Type: application/sql; charset=utf-8');
                header('Content-Disposition: attachment; filename="' . $fname . '"');
                header('Content-Length: ' . strlen($sqlDump));
                header('X-Content-Type-Options: nosniff');
                echo $sqlDump;
                exit;
            }

            mt_flash('ok', 'Backup created: ' . $fname . ' (' . mt_bytes(strlen($sqlDump)) . ').');
            mt_go();
        } elseif ($action === 'optimize_tables') {
            $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
            $count = 0;
            foreach ($tables as $row) {
                $tbl = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$row[0]);
                if ($tbl === '') {
                    continue;
                }
                $pdo->exec("OPTIMIZE TABLE `" . $tbl . "`");
                $count++;
            }
            mt_audit('Optimize database tables', null, 'Optimized ' . $count . ' base tables in ' . DB_NAME);
            mt_flash('ok', 'Table optimization completed across ' . $count . ' tables.');
            mt_go();
        } elseif ($action === 'prune_login_attempts') {
            $days = max(7, min(365, (int)($_POST['retention_days'] ?? 30)));
            $st = $pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL ? DAY)');
            $st->execute([$days]);
            $deleted = $st->rowCount();
            mt_audit('Prune login attempts', null, 'Removed ' . $deleted . ' login_attempts older than ' . $days . ' days');
            mt_flash('ok', 'Pruned ' . $deleted . ' login attempt record(s) older than ' . $days . ' days.');
            mt_go();
        } else {
            throw new RuntimeException('Unknown maintenance action.');
        }
    } catch (Throwable $e) {
        error_log('[ARCHION maintenance] ' . $e->getMessage());
        mt_flash('err', $e->getMessage());
        mt_go();
    }
}

$flash = $_SESSION['mt_flash'] ?? null;
unset($_SESSION['mt_flash']);

/* ------------------------------------------------------------------
 * QUERIES & DIAGNOSTICS
 * ------------------------------------------------------------------ */
$Q = [
    'db_meta' => ['tables' => [], 'sql' => trim(<<<'SQL'
SELECT DATABASE() AS db_name,
       VERSION() AS db_version,
       (SELECT COALESCE(SUM(data_length + index_length), 0)
        FROM information_schema.tables
        WHERE table_schema = DATABASE()) AS db_bytes,
       (SELECT COUNT(*)
        FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE') AS base_table_count
SQL)],

    'maint_stats' => ['tables' => ['login_attempts', 'audit_log'], 'sql' => trim(<<<'SQL'
SELECT (SELECT COUNT(*) FROM login_attempts) AS login_attempts_total,
       (SELECT COUNT(*) FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 30 DAY)) AS login_attempts_old_30d,
       (SELECT COUNT(*) FROM audit_log) AS audit_total,
       (SELECT MAX(created_at) FROM audit_log WHERE action = 'Database backup') AS last_backup_at
SQL)],

    'table_health' => ['tables' => ['information_schema.tables'], 'sql' => trim(<<<'SQL'
SELECT table_name,
       table_rows,
       (data_length + index_length) AS size_bytes,
       data_free AS free_bytes,
       engine,
       table_collation
FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND table_type = 'BASE TABLE'
ORDER BY (data_length + index_length) DESC, table_name ASC
SQL)],

    'stock_variance' => ['tables' => ['v_material_stock_status'], 'sql' => trim(<<<'SQL'
SELECT material_id,
       material_code,
       material_name,
       unit,
       stock_quantity,
       ledger_balance,
       variance,
       needs_reorder
FROM v_material_stock_status
WHERE ABS(variance) > 0.005
ORDER BY ABS(variance) DESC, material_name ASC
LIMIT 10
SQL)],
];

$dbErrors = [];
function run(string $sql): array
{
    global $dbErrors;
    try {
        return db()->query($sql)->fetchAll();
    } catch (Throwable $e) {
        error_log('[ARCHION maintenance] ' . $e->getMessage());
        $dbErrors[] = $e->getMessage();
        return [];
    }
}
function q(string $key): array
{
    global $Q;
    return run($Q[$key]['sql']);
}
function q1(string $key): array
{
    return q($key)[0] ?? [];
}

function sqlbtn(): string
{
    return '<button class="sqlbtn" type="button" aria-expanded="false" title="Show the SQL behind this section">' . admin_sidebar_ico('database') . 'SQL</button>';
}
function sqlbox(string ...$keys): string
{
    global $Q;
    $o = '<div class="sql">';
    foreach ($keys as $k) {
        $t = $Q[$k]['tables'];
        $o .= '<div class="sql-src">' . admin_sidebar_ico('database') . ' Reads ' . ($t ? implode(' ', array_map(fn($x) => '<code>' . h($x) . '</code>', $t)) : 'server info') . '</div><pre>' . h($Q[$k]['sql']) . '</pre>';
    }
    return $o . '</div>';
}
function mt_ico(string $n): string
{
    static $p = [
        'check'    => '<polyline points="20 6 9 17 4 12"/>',
        'warning'  => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01"/>',
        'refresh'  => '<path d="M21 12a9 9 0 1 1-3-6.7L21 8M21 3v5h-5"/>',
        'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/>',
        'wrench'   => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
        'trash'    => '<path d="M3 6h18M8 6V4h8v2M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6M10 11v6M14 11v6"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
}

$cnt       = admin_sidebar_counts();
$meta      = q1('db_meta');
$stats     = q1('maint_stats');
$tblHealth = q('table_health');
$variances = q('stock_variance');

$dbBytes       = (int)num($meta, 'db_bytes');
$baseTablesN   = (int)num($meta, 'base_table_count');
$oldAttempts30 = (int)num($stats, 'login_attempts_old_30d');
$totalAttempts = (int)num($stats, 'login_attempts_total');
$lastBackupAt  = $stats['last_backup_at'] ?? null;
$totalFree     = array_sum(array_map(fn($r) => (int)($r['free_bytes'] ?? 0), $tblHealth));

$savedBackups = [];
if (is_dir($backupDir)) {
    $files = glob($backupDir . DIRECTORY_SEPARATOR . '*.sql') ?: [];
    usort($files, fn($a, $b) => (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0));
    foreach (array_slice($files, 0, 8) as $f) {
        $savedBackups[] = [
            'name'  => basename($f),
            'size'  => (int)(@filesize($f) ?: 0),
            'mtime' => @filemtime($f) ?: 0,
        ];
    }
}

$year = date('Y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>Backup &amp; Maintenance | ARCHION</title>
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

<?= admin_sidebar_css() ?>

.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .grow{flex:1;min-width:0;font-size:.86rem;font-weight:600;color:var(--muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.pillbtn{display:inline-flex;align-items:center;gap:8px;border:1px solid #dcdcd8;background:#fff;color:var(--ink);font-weight:700;font-size:.82rem;border-radius:8px;padding:9px 14px;transition:all .2s;box-shadow:var(--shadow-sm)}
.pillbtn:hover{background:var(--paper);box-shadow:var(--shadow-md)}
.pillbtn svg{width:16px;height:16px}
.pillbtn[aria-pressed=true]{background:var(--forest);color:var(--lime);border-color:var(--forest)}
.btn{display:inline-flex;align-items:center;gap:8px;background:var(--lime);color:var(--ink);font-weight:700;font-size:.85rem;padding:10px 16px;border-radius:8px;border:1px solid transparent;transition:all .2s}
.btn:hover{background:var(--lime-d);box-shadow:0 4px 12px rgba(198,232,107,.3)}
.btn svg{width:16px;height:16px}
.btn.dark{background:var(--forest);color:var(--lime)}
.btn.dark:hover{background:var(--forest-2)}
.btn.secondary{background:#fff;color:var(--ink);border-color:#dcdcd8}
.btn.secondary:hover{background:var(--paper)}
.btn.sm{padding:7px 12px;font-size:.78rem}

.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}
.page-head{display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:16px}
.page-head h1{font-size:clamp(1.7rem,3.2vw,2.4rem);font-weight:800}
.page-head p{color:var(--muted);font-size:.92rem;margin-top:6px}

.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,210px),1fr));gap:16px}
.kpi{position:relative;display:flex;flex-direction:column;gap:6px;padding:22px;background:#fff;border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow-sm);transition:transform .2s,box-shadow .2s}
.kpi:hover{transform:translateY(-2px);box-shadow:var(--shadow-md)}
.kpi.forest{background:var(--forest);color:#fff;border-color:var(--forest)}
.kpi.lime{background:var(--lime);color:var(--forest);border-color:var(--lime-d)}
.kpi .lbl{font-size:.8rem;font-weight:700;text-transform:uppercase;letter-spacing:.03em;opacity:.85}
.kpi .val{font-size:clamp(1.85rem,3vw,2.4rem);font-weight:800;letter-spacing:-.03em;line-height:1.1}
.kpi .val.sm{font-size:clamp(1.3rem,2vw,1.65rem)}
.kpi .foot{font-size:.78rem;opacity:.78;font-weight:500}

.g2{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,380px),1fr));gap:20px}
.card{position:relative;background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-sm)}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:18px;flex-wrap:wrap}
.card-head h2{font-size:1.12rem;font-weight:800}
.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}
.head-r{display:flex;align-items:center;gap:8px;flex:none}

.msg{display:flex;align-items:flex-start;gap:12px;padding:14px 18px;font-size:.88rem;border-radius:8px;box-shadow:var(--shadow-sm);background:#fff}
.msg svg{width:18px;height:18px;flex:none;margin-top:2px}
.msg.ok{color:var(--ok-ink);background:var(--ok-bg);border:1px solid var(--lime-d);border-left:4px solid #4f8a1e}
.msg.err{color:var(--err);background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err)}
.msg code{background:rgba(0,0,0,.07);padding:2px 6px;border-radius:4px;font-size:.84em;font-weight:700}

.task-box{display:grid;gap:10px;padding:16px;background:var(--paper);border:1px solid var(--line);border-radius:12px;margin-bottom:14px}
.task-box strong{font-size:.92rem;font-weight:800}
.task-box p{font-size:.82rem;color:var(--muted)}
.task-actions{display:flex;flex-wrap:wrap;gap:10px;align-items:center}
.task-actions select{font:inherit;font-size:.84rem;font-weight:600;padding:8px 12px;border:1px solid #dcdcd8;border-radius:8px;background:#fff;color:var(--ink)}

.pc-badge{display:inline-block;padding:2px 8px;border-radius:999px;font-size:.7rem;font-weight:800;letter-spacing:.02em;white-space:nowrap;background:var(--grey);color:var(--muted)}
.pc-badge.ok{background:var(--ok-bg);color:var(--ok-ink)}
.pc-badge.warn{background:var(--warn-bg);color:var(--warn)}
.pc-badge.dark{background:var(--forest);color:var(--lime)}

.tbl-wrap{overflow-x:auto}
table.tbl{width:100%;border-collapse:collapse;font-size:.85rem;min-width:620px}
.tbl th{text-align:left;font-size:.7rem;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);font-weight:800;padding:10px 12px;border-bottom:1px solid var(--line);white-space:nowrap}
.tbl td{padding:11px 12px;border-bottom:1px solid var(--line);vertical-align:middle}
.tbl tr:last-child td{border-bottom:0}
.tbl .num{text-align:right;font-weight:700;white-space:nowrap}

.rows{display:grid;gap:10px}
.row{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:11px 14px;background:var(--paper);border:1px solid var(--line);border-radius:10px;font-size:.84rem}
.row strong{display:block;font-weight:700}
.row small{display:block;color:var(--muted);font-size:.75rem}

.sqlbtn{display:inline-flex;align-items:center;gap:6px;border:1px solid #dcdcd8;background:#fff;color:var(--muted);font-size:.72rem;font-weight:800;border-radius:6px;padding:6px 11px;transition:all .2s}
.sqlbtn svg{width:13px;height:13px}
.sqlbtn:hover,.sqlbtn[aria-expanded=true]{background:var(--forest);color:var(--lime);border-color:var(--forest)}
.sql{display:none;margin-top:16px;background:var(--forest);border-radius:10px;padding:14px;color:#dfe6e1}
.host.sql-open>.sql{display:block;animation:fadeIn .25s ease}
.sql-src{display:flex;flex-wrap:wrap;align-items:center;gap:6px;font-size:.72rem;font-weight:700;color:#8fa096;margin-bottom:8px}
.sql-src svg{width:13px;height:13px}
.sql-src code{background:rgba(198,232,107,.14);color:var(--lime);padding:1px 7px;border-radius:999px;font-weight:700}
.sql pre{font:500 .76rem/1.6 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;white-space:pre-wrap;word-break:break-word;color:#e8efe9}

.empty{color:var(--muted);font-size:.86rem;padding:20px;border:1px dashed #cfcfca;border-radius:12px;text-align:center;background:var(--paper)}
.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0 8px;font-weight:500}

@keyframes fadeIn{from{opacity:0;transform:translateY(-4px)}}
@media(max-width:560px){
  .topbar .pillbtn span{display:none}
}
</style>
</head>
<body>
<div class="app">

<?php admin_sidebar_render($user, 'maintenance.php', $cnt, true, true); ?>

<div class="main">
<header class="topbar">
    <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu" aria-expanded="false"><?= admin_sidebar_ico('menu') ?></button>
    <div class="grow"><?= h(date('l, F j, Y')) ?></div>
    <a class="pillbtn" href="maintenance.php" title="Reload maintenance status"><?= mt_ico('refresh') ?><span>Refresh</span></a>
    <button class="pillbtn" id="sqlAll" type="button" aria-pressed="false" title="Show the SQL behind this page"><?= admin_sidebar_ico('database') ?><span>Show SQL</span></button>
</header>

<main class="content">
    <section class="page-head">
        <div>
            <h1>Backup &amp; maintenance</h1>
            <p>Generate SQL database backups, reclaim fragmented space, and run routine housekeeping on <code><?= h(DB_NAME) ?></code>.</p>
        </div>
        <span class="pc-badge dark">System maintenance</span>
    </section>

    <?php if ($flash): ?>
        <div class="msg <?= $flash[0] === 'ok' ? 'ok' : 'err' ?>" role="<?= $flash[0] === 'ok' ? 'status' : 'alert' ?>">
            <?= mt_ico($flash[0] === 'ok' ? 'check' : 'warning') ?>
            <div><?= h($flash[1]) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($dbErrors): ?>
        <div class="msg err" role="alert">
            <?= mt_ico('warning') ?>
            <div>
                <strong>Some diagnostic queries could not load.</strong> Check database connectivity and privileges.<br>
                <small style="opacity:.85"><?= h($dbErrors[0]) ?></small>
            </div>
        </div>
    <?php endif; ?>

    <section class="kpis" aria-label="Database maintenance overview">
        <article class="kpi forest">
            <span class="lbl">Database footprint</span>
            <span class="val"><?= h(mt_bytes($dbBytes)) ?></span>
            <span class="foot"><?= $baseTablesN ?> base tables in <?= h($meta['db_name'] ?? DB_NAME) ?></span>
        </article>
        <article class="kpi lime">
            <span class="lbl">Reclaimable space</span>
            <span class="val"><?= h(mt_bytes($totalFree)) ?></span>
            <span class="foot">Free space reported across InnoDB tables</span>
        </article>
        <article class="kpi">
            <span class="lbl">Old login attempts</span>
            <span class="val"><?= $oldAttempts30 ?></span>
            <span class="foot">Older than 30 days (<?= $totalAttempts ?> total)</span>
        </article>
        <article class="kpi">
            <span class="lbl">Last SQL backup</span>
            <span class="val sm"><?= $lastBackupAt ? h(ago($lastBackupAt)) : 'Never' ?></span>
            <span class="foot"><?= $lastBackupAt ? h(date('M j, Y g:i A', strtotime((string)$lastBackupAt))) : 'No backup logged in audit_log' ?></span>
        </article>
    </section>

    <div class="g2">
        <section class="card host" id="backupHost">
            <div class="card-head">
                <div>
                    <h2>SQL backup export</h2>
                    <p>Exports tables, views, triggers, and rows from <code><?= h(DB_NAME) ?></code>.</p>
                </div>
                <div class="head-r">
                    <?= sqlbtn() ?>
                </div>
            </div>

            <div class="task-box">
                <strong>Generate SQL snapshot</strong>
                <p>Saves a timestamped <code>.sql</code> file under <code>backups/</code> when writable and can stream a copy directly to your browser.</p>
                <form method="post" class="task-actions">
                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                    <input type="hidden" name="action" value="create_backup">
                    <input type="hidden" name="download" value="1">
                    <button type="submit" class="btn"><?= mt_ico('download') ?>Download &amp; save .sql</button>
                </form>
            </div>

            <div style="font-size:.75rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);margin-bottom:10px">Recent saved backups</div>
            <?php if (!$savedBackups): ?>
                <div class="empty">No local <code>.sql</code> files found in <code>backups/</code> yet.</div>
            <?php else: ?>
                <div class="rows">
                    <?php foreach ($savedBackups as $b): ?>
                        <div class="row">
                            <div>
                                <strong><?= h($b['name']) ?></strong>
                                <small><?= $b['mtime'] ? h(date('M j, Y g:i A', $b['mtime'])) : '—' ?></small>
                            </div>
                            <span class="pc-badge"><?= h(mt_bytes($b['size'])) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?= sqlbox('maint_stats') ?>
        </section>

        <section class="card host" id="tasksHost">
            <div class="card-head">
                <div>
                    <h2>Routine maintenance tasks</h2>
                    <p>Every action is recorded in <code>audit_log</code> with your administrator account.</p>
                </div>
                <div class="head-r">
                    <?= sqlbtn() ?>
                </div>
            </div>

            <div class="task-box">
                <strong>Optimize database tables</strong>
                <p>Runs <code>OPTIMIZE TABLE</code> on all base tables to defragment data and refresh index statistics.</p>
                <form method="post" class="task-actions">
                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                    <input type="hidden" name="action" value="optimize_tables">
                    <button type="submit" class="btn dark"><?= mt_ico('wrench') ?>Optimize all tables</button>
                </form>
            </div>

            <div class="task-box" style="margin-bottom:0">
                <strong>Prune old login attempts</strong>
                <p>Removes historical rows from <code>login_attempts</code> past your chosen retention window.</p>
                <form method="post" class="task-actions">
                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                    <input type="hidden" name="action" value="prune_login_attempts">
                    <select name="retention_days" aria-label="Retention window in days">
                        <option value="30" selected>Older than 30 days</option>
                        <option value="60">Older than 60 days</option>
                        <option value="90">Older than 90 days</option>
                        <option value="180">Older than 180 days</option>
                    </select>
                    <button type="submit" class="btn secondary"><?= mt_ico('trash') ?>Prune records</button>
                </form>
            </div>

            <?= sqlbox('stock_variance') ?>
        </section>
    </div>

    <section class="card host" id="healthHost">
        <div class="card-head">
            <div>
                <h2>Table health &amp; ledger check</h2>
                <p>Storage footprint per table and any material stock vs. transaction ledger variance.</p>
            </div>
            <div class="head-r">
                <?= sqlbtn() ?>
            </div>
        </div>

        <?php if ($variances): ?>
            <div class="msg err" role="alert" style="margin-bottom:16px">
                <?= mt_ico('warning') ?>
                <div>
                    <strong>Material ledger variance detected (<?= count($variances) ?>):</strong>
                    <?php foreach ($variances as $v): ?>
                        <div style="margin-top:4px">
                            <code><?= h($v['material_code'] ?: ('#' . $v['material_id'])) ?></code>
                            <strong><?= h($v['material_name']) ?></strong>:
                            stock <?= h(qty($v['stock_quantity'])) ?> vs ledger <?= h(qty($v['ledger_balance'])) ?>
                            (diff <?= h(qty($v['variance'])) ?> <?= h($v['unit']) ?>)
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!$tblHealth): ?>
            <div class="empty">No table metadata available.</div>
        <?php else: ?>
            <div class="tbl-wrap">
                <table class="tbl">
                    <thead>
                        <tr>
                            <th>Table</th>
                            <th>Engine</th>
                            <th class="num">Rows (est.)</th>
                            <th class="num">Size</th>
                            <th class="num">Free space</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tblHealth as $t): ?>
                            <tr>
                                <td><code><?= h($t['table_name']) ?></code></td>
                                <td><?= h($t['engine'] ?? 'InnoDB') ?></td>
                                <td class="num"><?= number_format((int)($t['table_rows'] ?? 0)) ?></td>
                                <td class="num"><?= h(mt_bytes((int)($t['size_bytes'] ?? 0))) ?></td>
                                <td class="num"><?= h(mt_bytes((int)($t['free_bytes'] ?? 0))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <?= sqlbox('db_meta', 'table_health') ?>
    </section>

    <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
</main>
</div>
</div>

<script>
(() => {
  const sqlBtns = document.querySelectorAll('.sqlbtn');
  const allBtn  = document.getElementById('sqlAll');
  if (!allBtn) return;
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
})();
</script>
</body>
</html>