<?php
/*
 * ARCHION admin material edit (FR-03)
 * Update material details, adjust stock levels, and archive records.
 * All changes are written to the audit trail with delta tracking.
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
if (!function_exists('qty'))   { function qty($v): string { return rtrim(rtrim(number_format((float)$v, 2, '.', ','), '0'), '.'); } }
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

/* ------------------------------------------------------------------
 * Resolve the material ID.
 * ------------------------------------------------------------------ */
$mid = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$mid || $mid <= 0) { header('Location: materials.php'); exit; }

$dbErrors = [];
if (empty($_SESSION['materials_csrf'])) $_SESSION['materials_csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['materials_csrf'];
$categories = [];
try { $categories = db()->query("SELECT id, name FROM categories WHERE category_type = 'material' ORDER BY name")->fetchAll(); }
catch (Throwable $e) { $dbErrors[] = 'Could not load material categories.'; }

/* ---- fetch current data first (needed for validation & comparison) ---- */
try {
    $stmt = db()->prepare("SELECT m.*, c.name AS category_name FROM materials m LEFT JOIN categories c ON c.id = m.category_id AND c.category_type = 'material' WHERE m.id = ?");
    $stmt->execute([$mid]);
    $material = $stmt->fetch();
    if (!$material) { header('Location: materials.php'); exit; }
} catch (Throwable $e) {
    die('Database error.');
}

/* ---- request count (shown as context) ---- */
$requestCount = 0;
try {
    $rStmt = db()->prepare("SELECT COUNT(*) AS n FROM material_requests WHERE material_id = ?");
    $rStmt->execute([$mid]);
    $requestCount = (int)($rStmt->fetch()['n'] ?? 0);
} catch (Throwable $e) { /* ignore */ }

/* ---- handle submission ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'update';

    /* ---------- UPDATE ---------- */
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) $dbErrors[] = 'Your session expired. Please refresh and try again.';
    if ($action === 'update') {
        $code        = strtoupper(trim($_POST['material_code'] ?? ''));
        $name        = trim($_POST['material_name'] ?? '');
        $unit        = trim($_POST['unit'] ?? '');
        $catId       = (int)($_POST['category_id'] ?? 0);
        $qtyRaw      = $_POST['stock_quantity'] ?? '';
        $reorderRaw  = $_POST['reorder_level'] ?? '';
        $costRaw     = $_POST['unit_cost'] ?? '';

        if ($name === '')                                          $dbErrors[] = 'Material name is required.';
        if ($unit === '')                                          $dbErrors[] = 'Unit is required.';
        if ($code !== '' && !preg_match('/^[A-Z0-9][A-Z0-9._-]{0,49}$/', $code)) $dbErrors[] = 'Invalid material code.';
        if (!is_numeric($qtyRaw) || (float)$qtyRaw < 0)            $dbErrors[] = 'Current quantity must be a non-negative number.';
        if (!is_numeric($reorderRaw) || (float)$reorderRaw < 0)    $dbErrors[] = 'Reorder level must be a non-negative number.';
        if (!is_numeric($costRaw) || (float)$costRaw < 0)          $dbErrors[] = 'Unit cost must be a non-negative number.';

        if (!$dbErrors) {
            try {
                db()->beginTransaction();
                $oldQty     = (float)$material['stock_quantity'];
                $newQty     = (float)$qtyRaw;
                $newReorder = (float)$reorderRaw;
                $newCost    = (float)$costRaw;
                $delta      = $newQty - $oldQty;

                if ($catId > 0) {
                    $cat = db()->prepare("SELECT id FROM categories WHERE id = ? AND category_type = 'material'");
                    $cat->execute([$catId]);
                    if (!$cat->fetchColumn()) throw new RuntimeException('Selected category does not exist.');
                } else { $catId = null; }
                $dup = db()->prepare('SELECT COUNT(*) FROM materials WHERE material_code = ? AND id <> ?');
                if ($code !== '') { $dup->execute([$code, $mid]); if ((int)$dup->fetchColumn() > 0) throw new RuntimeException('Material code is already in use.'); }

                $stmt = db()->prepare("
                    UPDATE materials
                    SET material_code = ?, material_name = ?, category_id = ?, unit = ?, stock_quantity = ?, reorder_level = ?, unit_cost = ?
                    WHERE id = ?
                ");
                $stmt->execute([$code !== '' ? $code : null, $name, $catId, $unit, $newQty, $newReorder, $newCost, $mid]);
                if (abs($delta) > 0.001) {
                    db()->prepare("INSERT INTO material_transactions (material_id, quantity, transaction_type, recorded_by, remarks) VALUES (?, ?, ?, ?, ?)")
                        ->execute([$mid, abs($delta), $delta > 0 ? 'in' : 'out', $user['id'] ?? null, 'Manual stock adjustment']);
                }

                /* Audit trail — note any manual stock adjustment */
                $remark = "Updated material: $name";
                if (abs($delta) > 0.001) {
                    $sign   = $delta > 0 ? '+' : '';
                    $remark .= " · stock manually adjusted {$sign}{$delta} {$unit}";
                }
                audit_log($user['id'] ?? null, 'Update Material', 'materials', $mid, $remark);

                db()->commit();

                header("Location: material_details.php?id=$mid");
                exit;
            } catch (Throwable $e) {
                if (db()->inTransaction()) db()->rollBack();
                $dbErrors[] = 'Database error: ' . $e->getMessage();
            }
        }
    }
}

/* ---- Prefer submitted values on failed POST so edits are not lost ---- */
$v = function (string $key, $fallback = '') use ($material) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && array_key_exists($key, $_POST)) {
        return $_POST[$key];
    }
    return $material[$key] ?? $fallback;
};

/* ---- Original values for the live preview delta warning ---- */
$origQty     = (float)$material['stock_quantity'];
$origReorder = (float)$material['reorder_level'];
$origUnit    = $material['unit'] ?: 'pcs';

$userName = $user['name'] ?? 'Admin';
$initials = user_initials($userName);
$year     = date('Y');

function ico(string $n): string {
    static $p = [
        'dashboard' => '<rect x="3" y="3" width="7" height="9"/><rect x="14" y="3" width="7" height="5"/><rect x="14" y="12" width="7" height="9"/><rect x="3" y="16" width="7" height="5"/>',
        'projects'  => '<path d="M3 21h18M5 21V7l7-4 7 4v14M9 9h1M14 9h1M9 13h1M14 13h1M9 17h6"/>',
        'workers'   => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
        'materials' => '<path d="M21 8l-9-5-9 5v8l9 5 9-5z"/><path d="M3 8l9 5 9-5M12 13v8"/>',
        'equipment' => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9L7 7M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1"/>',
        'schedule'  => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'progress'  => '<path d="M3 17l6-6 4 4 8-8M15 7h6v6"/>',
        'requests'  => '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2M9 12h6M9 16h4"/>',
        'expenses'  => '<path d="M3 7a2 2 0 0 1 2-2h14v4M3 7v12a2 2 0 0 0 2 2h16V9H5a2 2 0 0 1-2-2zM16 15h2"/>',
        'reports'   => '<path d="M3 3v18h18M8 17V9M13 17V5M18 17v-6"/>',
        'users'     => '<circle cx="12" cy="8" r="4"/><path d="M4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1"/>',
        'audit'     => '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/>',
        'mail'      => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
        'logout'    => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
        'menu'      => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'code'      => '<path d="M16 18l6-6-6-6M8 6l-6 6 6 6"/>',
        'warning'   => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01"/>',
        'arrow-left'=> '<path d="M19 12H5M12 19l-7-7 7-7"/>',
        'archive'   => '<path d="M21 8v13H3V8M1 3h22v5H1zM10 12h4"/>',
        'box'       => '<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/>',
        'tag'       => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.83z"/><line x1="7" y1="7" x2="7.01" y2="7"/>',
        'calendar'  => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'clock'     => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>Edit Material | ARCHION</title>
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
button{font-family:inherit;cursor:pointer}
svg{display:block}
:focus-visible{outline:3px solid var(--lime-d);outline-offset:2px}
h1{letter-spacing:-.03em;line-height:1.12}

::-webkit-scrollbar{width:8px;height:8px}
::-webkit-scrollbar-track{background:transparent}
::-webkit-scrollbar-thumb{background:#d1d5db;border-radius:4px}
::-webkit-scrollbar-thumb:hover{background:#9ca3af}
.side::-webkit-scrollbar-thumb{background:rgba(255,255,255,.2)}

.logo{display:inline-flex;align-items:center;gap:10px;font-weight:800;font-size:1.25rem;letter-spacing:-.02em;color:#fff}
.logo b{width:30px;height:30px;background:var(--lime);color:var(--forest);display:grid;place-items:center;font-size:1rem;clip-path:polygon(0 0,100% 0,100% 100%,0 100%,0 30%,35% 0)}

.app{display:grid;grid-template-columns:268px minmax(0,1fr);min-height:100vh}
.side{position:sticky;top:0;height:100vh;height:100dvh;overflow-y:auto;background:var(--forest);color:#cfd8d2;padding:26px 16px 18px;display:flex;flex-direction:column;gap:22px;isolation:isolate}
.side .shape{position:absolute;z-index:-1;background:rgba(198,232,107,.07);transform:skewX(-35deg);right:-60px;bottom:22%;width:200px;height:90px;pointer-events:none}
.side .logo{padding:0 8px}
.nav-group h3{font-size:.72rem;font-weight:700;color:#8fa096;padding:0 12px 6px}
.nav-item{display:flex;align-items:center;gap:12px;padding:9px 12px;border-radius:8px;font-size:.88rem;font-weight:600;color:#cfd8d2;transition:all .2s}
.nav-item svg{width:18px;height:18px;flex:none}
a.nav-item:hover{background:rgba(255,255,255,.07);color:#fff;transform:translateX(2px)}
.nav-item.on{background:var(--lime);color:var(--forest);box-shadow:0 4px 12px rgba(198,232,107,.2)}
.nav-item .bd{margin-left:auto;background:var(--lime);color:var(--forest);font-size:.7rem;font-weight:800;border-radius:999px;padding:1px 8px}
.nav-item.on .bd{background:var(--forest);color:var(--lime)}
.side-foot{margin-top:auto;border-top:1px solid rgba(255,255,255,.1);padding-top:16px;display:grid;gap:10px}
.who{display:flex;align-items:center;gap:10px;padding:0 4px;min-width:0}
.who strong{display:block;font-size:.86rem;color:#fff;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.who small{color:#8fa096;font-size:.74rem}
.avatar{width:38px;height:38px;border-radius:50%;background:var(--lime);color:var(--forest);display:grid;place-items:center;font-weight:800;font-size:.82rem;flex:none}
.btn.ghost{background:transparent;color:#cfd8d2;border:1px solid rgba(255,255,255,.18);display:inline-flex;align-items:center;gap:8px;font-weight:700;font-size:.85rem;padding:10px 16px;border-radius:8px;transition:all .2s}
.btn.ghost:hover{background:rgba(255,255,255,.07)}
.btn svg{width:16px;height:16px;flex:none}

.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .crumb{flex:1;min-width:0;display:flex;align-items:center;gap:8px;font-size:.85rem;font-weight:600;color:var(--muted);overflow:hidden}
.topbar .crumb a{color:var(--muted);white-space:nowrap}
.topbar .crumb a:hover{color:var(--ink)}
.topbar .crumb span.sep{opacity:.5}
.topbar .crumb strong{color:var(--ink);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:700}

.content{
  padding:clamp(16px,3vw,32px);
  display:grid;
  gap:24px;
  width:100%;
  max-width:1120px;
  margin:0 auto;
}

.page-head{display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:16px}
.page-head h1{font-size:clamp(1.7rem,3.2vw,2.4rem);font-weight:800}
.page-head p{color:var(--muted);font-size:.92rem;margin-top:6px}
.page-head p strong{color:var(--ink);font-weight:700}

.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:clamp(22px,3vw,34px);box-shadow:var(--shadow-sm)}

/* ---- metadata strip at top of the card ---- */
.meta-strip{
  display:flex;flex-wrap:wrap;gap:10px 22px;
  padding:12px 16px;margin-bottom:24px;
  background:var(--paper);border:1px solid var(--line);border-radius:10px;
  font-size:.78rem;font-weight:600;color:var(--muted);
}
.meta-strip span{display:inline-flex;align-items:center;gap:6px}
.meta-strip svg{width:13px;height:13px;color:var(--muted)}
.meta-strip b{color:var(--ink);font-weight:700}

/* ---- form section headings ---- */
.form-section{margin-top:6px}
.form-section + .form-section{margin-top:26px;padding-top:24px;border-top:1px solid var(--line)}
.form-section h3{font-size:.72rem;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.05em;margin-bottom:16px}

.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:22px 24px}
@media(max-width:720px){.form-grid{grid-template-columns:1fr}}
.form-group{display:flex;flex-direction:column;gap:6px}
.form-group.full{grid-column:1 / -1}
.form-group label{font-size:.82rem;font-weight:700;color:var(--ink);display:flex;align-items:center;justify-content:space-between;gap:8px}
.form-group label span{color:var(--err)}
.form-group label .hint{font-size:.72rem;font-weight:500;color:var(--muted)}
.form-control{width:100%;font-family:inherit;font-size:.9rem;color:var(--ink);background:var(--paper);border:1px solid var(--line);border-radius:8px;padding:10px 12px;transition:border-color .2s, background .2s}
.form-control:hover{background:#fff}
.form-control:focus{outline:none;border-color:var(--lime-d);background:#fff;box-shadow:0 0 0 3px rgba(198,232,107,.18)}
textarea.form-control{resize:vertical;min-height:110px}
.form-control:disabled{opacity:.6;cursor:not-allowed}
.form-help{font-size:.76rem;color:var(--muted);line-height:1.4}
/* FIX: give warning helper flex context and size the icon so it doesn't blow up */
.form-help.warn{
  color:var(--warn);font-weight:600;
  display:flex;align-items:flex-start;gap:6px;
}
.form-help.warn svg{width:14px;height:14px;flex:none;margin-top:1px}

/* ---- live preview panel ---- */
.preview{
  grid-column:1 / -1;
  padding:16px 18px;
  background:var(--paper);border:1px solid var(--line);border-radius:12px;
  display:flex;flex-direction:column;gap:10px;
  transition:border-color .2s, background .2s;
}
.preview-head{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
.preview-title{font-size:.72rem;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.05em}
.preview-status{
  display:inline-flex;align-items:center;gap:6px;
  padding:3px 12px;border-radius:999px;
  font-size:.72rem;font-weight:800;letter-spacing:.02em;
  background:var(--grey);color:var(--muted);white-space:nowrap;
}
.preview-status.ok{background:var(--ok-bg);color:var(--ok-ink)}
.preview-status.warn{background:var(--warn-bg);color:var(--warn)}
.preview-status.bad{background:var(--err-bg);color:var(--err)}
.preview-bar{height:8px;border-radius:999px;background:var(--grey);overflow:hidden;position:relative}
.preview-bar i{display:block;height:100%;border-radius:999px;background:var(--lime-d);transition:width .4s ease, background .3s}
.preview-bar i.low{background:#d9a21b}
.preview-bar i.empty{background:var(--err)}
.preview-bar u{position:absolute;top:0;bottom:0;width:3px;background:var(--forest);border-radius:2px;opacity:.7;text-decoration:none}
.preview-delta{
  display:none;align-items:center;gap:8px;
  padding:8px 12px;border-radius:8px;
  background:var(--warn-bg);border:1px solid #f4dfa7;color:var(--warn);
  font-size:.78rem;font-weight:700;
}
.preview-delta.show{display:flex}
.preview-delta svg{width:15px;height:15px;flex:none}

/* ---- danger zone ---- */
.danger-zone{
  margin-top:8px;
  padding:20px;
  background:#fff;border:1px solid var(--err-border);border-radius:16px;
  display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;
}
.danger-zone h3{color:var(--err);font-size:.92rem;font-weight:800;letter-spacing:-.01em;display:flex;align-items:center;gap:8px}
.danger-zone h3 svg{width:16px;height:16px}
.danger-zone p{color:var(--muted);font-size:.82rem;margin-top:4px}
.btn-danger{background:transparent;color:var(--err);border:1px solid var(--err-border);display:inline-flex;align-items:center;gap:8px;font-weight:700;font-size:.85rem;padding:10px 16px;border-radius:8px;transition:all .2s}
.btn-danger:hover{background:var(--err-bg);border-color:var(--err)}
.btn-danger svg{width:15px;height:15px}

/* ---- form actions ---- */
.form-actions{display:flex;justify-content:flex-end;gap:12px;margin-top:28px;padding-top:22px;border-top:1px solid var(--line)}
.btn{display:inline-flex;align-items:center;gap:8px;font-weight:700;font-size:.9rem;padding:10px 20px;border-radius:8px;transition:all .2s;border:none}
.btn-primary{background:var(--lime);color:var(--ink)}
.btn-primary:hover{background:var(--lime-d);box-shadow:0 4px 12px rgba(198,232,107,.3)}
.btn-outline{background:#fff;color:var(--ink);border:1px solid var(--line)}
.btn-outline:hover{background:var(--paper)}

.msg{display:flex;align-items:flex-start;gap:12px;padding:14px 18px;font-size:.88rem;border-left:4px solid;border-radius:6px;box-shadow:var(--shadow-sm);background:#fff;margin-bottom:20px}
.msg svg{width:18px;height:18px;flex:none;margin-top:2px}
.msg.err{color:var(--err);border-color:var(--err);background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err)}

.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0 8px;font-weight:500}

.scrim{display:none}
.iconbtn{display:none;align-items:center;justify-content:center;border:1px solid #dcdcd8;background:#fff;color:var(--ink);font-weight:700;font-size:.82rem;border-radius:8px;padding:9px;box-shadow:var(--shadow-sm)}
.iconbtn svg{width:16px;height:16px}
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
<?php admin_sidebar_render($user, 'materials.php', null, true, true); ?>

<div class="main">
<header class="topbar">
    <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu" aria-expanded="false"><?= admin_sidebar_ico('menu') ?></button>
    <div class="crumb">
        <a href="materials.php">Materials</a>
        <span class="sep">/</span>
        <a href="material_details.php?id=<?= $mid ?>"><?= h($material['material_name']) ?></a>
        <span class="sep">/</span>
        <strong>Edit</strong>
    </div>
</header>

<main class="content">
    <section class="page-head">
        <div>
            <h1>Edit Material</h1>
            <p>Update the details for <strong><?= h($material['material_name']) ?></strong>.</p>
        </div>
    </section>

    <?php if ($dbErrors): ?>
        <div class="msg err" role="alert">
            <?= ico('warning') ?>
            <div>
                <strong>Please fix the following error(s):</strong><br>
                <?= h(implode(' ', $dbErrors)) ?>
            </div>
        </div>
    <?php endif; ?>

    <section class="card">
        <!-- Metadata strip -->
        <div class="meta-strip">
            <span><?= ico('clock') ?>Last updated <b><?= h(ago($material['updated_at'] ?? null)) ?></b></span>
            <span><?= ico('requests') ?><b><?= $requestCount ?></b> requests</span>
            <span><?= ico('box') ?>Stock on hand <b><?= h(qty($origQty)) ?> <?= h($origUnit) ?></b></span>
        </div>

                <form method="POST" action="material_edit.php?id=<?= $mid ?>" id="materialForm">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="update">

            <!-- Basic information -->
            <div class="form-section">
                <h3>Basic Information</h3>
                <div class="form-grid">
                    <div class="form-group full">
                        <label for="material_code">Material Code</label>
                        <input type="text" id="material_code" name="material_code" class="form-control" value="<?= h($v('material_code', $material['material_code'] ?? '')) ?>" maxlength="50" placeholder="MAT-001">
                    </div>
                    <div class="form-group full">
                        <label for="material_name">Material Name <span>*</span></label>
                        <input type="text" id="material_name" name="material_name" class="form-control"
                               value="<?= h($v('material_name')) ?>" required
                               placeholder="e.g. Portland Cement, Steel Rebar 12mm">
                    </div>

                    <div class="form-group">
                        <label for="category_id">Category</label>
                        <select id="category_id" name="category_id" class="form-control">
                            <option value="0">Uncategorized</option>
                            <?php foreach ($categories as $category): ?><option value="<?= (int)$category['id'] ?>" <?= (int)$v('category_id', $material['category_id'] ?? 0) === (int)$category['id'] ? 'selected' : '' ?>><?= h($category['name']) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="unit">Unit of Measure <span>*</span></label>
                        <input type="text" id="unit" name="unit" class="form-control"
                               value="<?= h($v('unit')) ?>" required list="unit-suggestions"
                               placeholder="e.g. pcs, kg, m">
                        <datalist id="unit-suggestions">
                            <option value="pcs"></option>
                            <option value="kg"></option>
                            <option value="g"></option>
                            <option value="tons"></option>
                            <option value="m"></option>
                            <option value="cm"></option>
                            <option value="m²"></option>
                            <option value="m³"></option>
                            <option value="L"></option>
                            <option value="mL"></option>
                            <option value="bags"></option>
                            <option value="boxes"></option>
                            <option value="rolls"></option>
                            <option value="sheets"></option>
                            <option value="gal"></option>
                        </datalist>
                    </div>

                    <div class="form-group">
                        <label for="stock_quantity">Current Quantity <span>*</span></label>
                        <input type="number" id="stock_quantity" name="stock_quantity" class="form-control"
                               value="<?= h($v('stock_quantity', $material['stock_quantity'])) ?>" required min="0" step="0.01">
                        <div class="form-help warn"><?= ico('warning') ?><span>Stock changes are recorded as an in/out transaction.</span></div>
                    </div>
                    <div class="form-group">
                        <label for="unit_cost">Unit Cost <span>*</span></label>
                        <input type="number" id="unit_cost" name="unit_cost" class="form-control" value="<?= h($v('unit_cost', $material['unit_cost'])) ?>" min="0" step="0.01" required>
                    </div>
                </div>
            </div>

            <!-- Stock levels -->
            <div class="form-section">
                <h3>Stock Levels</h3>
                <div class="form-grid">
                    <div class="form-group full">
                        <label for="reorder_level">Reorder Level <span>*</span></label>
                        <input type="number" id="reorder_level" name="reorder_level" class="form-control"
                               value="<?= h($v('reorder_level')) ?>" required min="0" step="0.01">
                        <div class="form-help">When stock falls to this level, restock is triggered.</div>
                    </div>

                    <!-- Live preview -->
                    <div class="preview" id="preview">
                        <div class="preview-head">
                            <span class="preview-title">Live preview</span>
                            <span class="preview-status" id="previewStatus">—</span>
                        </div>
                        <div class="preview-bar" id="previewBar">
                            <i id="previewBarFill" style="width:0%"></i>
                            <u id="previewMarker" style="left:50%"></u>
                        </div>
                        <div class="preview-delta" id="previewDelta">
                            <?= ico('warning') ?>
                            <span id="previewDeltaText">—</span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="form-actions">
                <a href="material_details.php?id=<?= $mid ?>" class="btn btn-outline">Cancel</a>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </section>

    <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
</main>
</div>
</div>

<script>
(() => {
  /* ---- live preview logic ---- */
  const qtyInput     = document.getElementById('stock_quantity');
  const reorderInput = document.getElementById('reorder_level');
  const statusEl     = document.getElementById('previewStatus');
  const barFill      = document.getElementById('previewBarFill');
  const marker       = document.getElementById('previewMarker');
  const deltaEl      = document.getElementById('previewDelta');
  const deltaText    = document.getElementById('previewDeltaText');
  const unitInput    = document.getElementById('unit');

  const origQty     = <?= json_encode($origQty) ?>;
  const origReorder = <?= json_encode($origReorder) ?>;
  const origUnit    = <?= json_encode($origUnit) ?>;

  function computeStatus(qty, reorder) {
    if (qty <= 0)          return { text: 'Out of Stock', cls: 'bad',  barCls: 'empty' };
    if (qty <= reorder)    return { text: 'Low Stock',    cls: 'warn', barCls: 'low'   };
    return                        { text: 'In Stock',     cls: 'ok',   barCls: ''      };
  }

  function computePct(qty, reorder) {
    if (reorder > 0) {
      if (qty >= reorder) return Math.min(100, 50 + ((qty - reorder) / reorder) * 50);
      return (qty / reorder) * 50;
    }
    return qty > 0 ? 100 : 0;
  }

  function fmtNum(n) {
    return (Math.round(n * 100) / 100).toString();
  }

  function refresh() {
    const qty     = parseFloat(qtyInput.value);
    const reorder = parseFloat(reorderInput.value);
    const unit    = (unitInput.value || origUnit || 'pcs').trim();

    if (isNaN(qty) || isNaN(reorder) || qty < 0 || reorder < 0) {
      statusEl.textContent = 'Enter valid numbers';
      statusEl.className   = 'preview-status';
      barFill.style.width  = '0%';
      marker.style.display = 'none';
      deltaEl.classList.remove('show');
      return;
    }

    const st  = computeStatus(qty, reorder);
    const pct = computePct(qty, reorder);

    statusEl.textContent = st.text;
    statusEl.className   = 'preview-status ' + st.cls;
    barFill.className    = st.barCls;
    barFill.style.width  = pct + '%';
    marker.style.display = reorder > 0 ? '' : 'none';

    // Delta warning when quantity is changed
    const delta = qty - origQty;
    if (Math.abs(delta) > 0.001) {
      const sign = delta > 0 ? '+' : '';
      deltaText.textContent = `Manual stock adjustment: ${sign}${fmtNum(delta)} ${unit} (was ${fmtNum(origQty)} ${origUnit}). This will be logged as a manual change.`;
      deltaEl.classList.add('show');
    } else {
      deltaEl.classList.remove('show');
    }
  }

  [qtyInput, reorderInput, unitInput].forEach(el => el.addEventListener('input', refresh));
  refresh();
})();
</script>
</body>
</html>
