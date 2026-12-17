<?php
/**
 * ARCHION admin: Roles & permissions.
 *
 * The three system roles (Admin, Staff, Project Manager) and their permission
 * grants are fixed by the system design, so the policy itself is VIEW-ONLY.
 * This page makes that policy easy to inspect and verify:
 *   - role overview with coverage per module
 *   - per-role detail: grouped permissions + member accounts (links to accounts.php)
 *   - comparison matrix with filters, column toggles and CSV export
 *   - policy health checks (orphan permissions, privilege boundaries, active admin)
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('Admin');
require_once __DIR__ . '/_sidebar.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

/* ---- database connection (same fallback pattern as accounts.php / dashboard.php) ---- */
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
    error_log('[ARCHION roles] time_zone: ' . $e->getMessage());
}

/* ---- helpers ---- */
if (!function_exists('h')) {
    function h($v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('nice')) {
    function nice($s): string
    {
        return ucfirst(str_replace('_', ' ', (string)$s));
    }
}
if (!function_exists('user_initials')) {
    function user_initials(string $name): string
    {
        $p = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY);
        if (!$p) {
            return '?';
        }
        $out = mb_substr($p[0], 0, 1);
        if (count($p) > 1) {
            $out .= mb_substr(end($p), 0, 1);
        }
        return mb_strtoupper($out);
    }
}
function roles_when($d): string
{
    return $d ? date('M j, Y g:i A', strtotime((string)$d)) : 'Never';
}
function roles_ico(string $n): string
{
    static $p = [
        'search'   => '<circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/>',
        'shield'   => '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/>',
        'warning'  => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01"/>',
        'check'    => '<polyline points="20 6 9 17 4 12"/>',
        'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
        'print'    => '<polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/>',
        'external' => '<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>',
        'reset'    => '<polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
}
function roles_badge_class(string $roleKey): string
{
    return match ($roleKey) {
        'admin'           => 'dark',
        'project_manager' => 'ok',
        default           => '',
    };
}
function roles_audit(string $action, string $remarks): void
{
    global $user;
    try {
        $st = db()->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $st->execute(['audit_log']);
        if ((int)$st->fetchColumn() < 1) return;
        db()->prepare('INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks, ip_address) VALUES (?, ?, ?, NULL, ?, ?)')
            ->execute([isset($user['id']) ? (int)$user['id'] : null, mb_substr($action, 0, 100), 'roles', $remarks, mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)]);
    } catch (Throwable $e) {
        error_log('[ARCHION roles] audit: ' . $e->getMessage());
    }
}

/* ------------------------------------------------------------------
 * QUERIES
 * ------------------------------------------------------------------ */
$errors = [];
$Q = [
    'roles' => ['tables' => ['roles', 'users'], 'sql' => trim(<<<'SQL'
SELECT r.id, r.role_key, r.role_name, r.description,
       (SELECT COUNT(*) FROM users u WHERE u.role_id = r.id) AS user_count,
       (SELECT COUNT(*) FROM users u WHERE u.role_id = r.id AND u.status = 'active') AS active_user_count
FROM roles r
ORDER BY r.id ASC
SQL)],
    'permissions' => ['tables' => ['permissions'], 'sql' => trim(<<<'SQL'
SELECT id, permission_key, module, description
FROM permissions
ORDER BY module ASC, permission_key ASC
SQL)],
    'grants' => ['tables' => ['role_permissions'], 'sql' => 'SELECT role_id, permission_id FROM role_permissions'],
    'members' => ['tables' => ['users'], 'sql' => trim(<<<'SQL'
SELECT id, role_id, full_name, username, email, status, last_login_at
FROM users
ORDER BY status ASC, full_name ASC
SQL)],
];
function rq(string $key): array
{
    global $Q, $errors;
    try {
        return db()->query($Q[$key]['sql'])->fetchAll();
    } catch (Throwable $e) {
        error_log('[ARCHION roles] ' . $key . ': ' . $e->getMessage());
        $errors[] = $e->getMessage();
        return [];
    }
}
function sqlbox(string ...$keys): string
{
    global $Q;
    $o = '<div class="sql">';
    foreach ($keys as $k) {
        $o .= '<div class="sql-src">' . admin_sidebar_ico('database') . ' Reads '
            . implode(' ', array_map(fn($x) => '<code>' . h($x) . '</code>', $Q[$k]['tables']))
            . '</div><pre>' . h($Q[$k]['sql']) . '</pre>';
    }
    return $o . '</div>';
}

$roles = rq('roles');
$perms = rq('permissions');
$granted = [];          // [role_id][permission_id] => true
foreach (rq('grants') as $row) {
    $granted[(int)$row['role_id']][(int)$row['permission_id']] = true;
}
$membersByRole = [];    // [role_id] => [users]
foreach (rq('members') as $m) {
    $membersByRole[(int)$m['role_id']][] = $m;
}

/* ---- derived data ---- */
$byModule = [];
foreach ($perms as $p) {
    $byModule[(string)($p['module'] ?: 'General')][] = $p;
}
$totalPerms   = count($perms);
$totalRoles   = count($roles);
$grantCount   = [];     // [permission_id] => number of roles holding it
$modTotal     = [];     // [module] => permissions in module
$modGranted   = [];     // [module][role_id] => granted in module
foreach ($byModule as $mod => $list) {
    $modTotal[$mod] = count($list);
    foreach ($list as $p) {
        $pid = (int)$p['id'];
        foreach ($roles as $r) {
            $rid = (int)$r['id'];
            if (!empty($granted[$rid][$pid])) {
                $grantCount[$pid] = ($grantCount[$pid] ?? 0) + 1;
                $modGranted[$mod][$rid] = ($modGranted[$mod][$rid] ?? 0) + 1;
            }
        }
    }
}
$permByKey = [];
foreach ($perms as $p) {
    $permByKey[(string)$p['permission_key']] = (int)$p['id'];
}

/* ---- policy health checks ---- */
$adminOnly = ['users.manage', 'requests.accounts', 'roles.view', 'settings.manage', 'system.maintenance', 'audit.view', 'messages.broadcast'];
$checks = [];
$adminRole = null;
foreach ($roles as $r) {
    if ($r['role_key'] === 'admin') $adminRole = $r;
}

$checks[] = [
    'ok' => $totalRoles > 0 && $totalPerms > 0,
    'title' => 'Permission catalogue loaded',
    'detail' => $totalRoles . ' role(s) and ' . $totalPerms . ' permission(s) across ' . count($byModule) . ' module(s).',
];

$orphans = [];
foreach ($perms as $p) {
    if (empty($grantCount[(int)$p['id']])) $orphans[] = $p['permission_key'];
}
$checks[] = [
    'ok' => !$orphans,
    'title' => 'Every permission is granted to a role',
    'detail' => $orphans ? 'Granted to nobody: ' . implode(', ', $orphans) : 'No orphaned permissions.',
];

$emptyRoles = [];
foreach ($roles as $r) {
    if (empty($granted[(int)$r['id']])) $emptyRoles[] = $r['role_name'];
}
$checks[] = [
    'ok' => !$emptyRoles,
    'title' => 'Every role has permissions',
    'detail' => $emptyRoles ? 'No permissions: ' . implode(', ', $emptyRoles) : 'All roles hold at least one permission.',
];

if ($adminRole) {
    $need = ['users.manage', 'requests.accounts', 'roles.view', 'messages.broadcast'];
    $missing = [];
    foreach ($need as $k) {
        if (!isset($permByKey[$k]) || empty($granted[(int)$adminRole['id']][$permByKey[$k]])) $missing[] = $k;
    }
    $checks[] = [
        'ok' => !$missing,
        'title' => 'Admin keeps its control permissions',
        'detail' => $missing ? 'Admin is missing: ' . implode(', ', $missing) : 'Accounts, requests, roles and messaging are all granted.',
    ];
} else {
    $checks[] = ['ok' => false, 'title' => 'Admin keeps its control permissions', 'detail' => 'No role with key "admin" exists.'];
}

$leaks = [];
foreach ($roles as $r) {
    if ($r['role_key'] === 'admin') continue;
    foreach ($adminOnly as $k) {
        if (isset($permByKey[$k]) && !empty($granted[(int)$r['id']][$permByKey[$k]])) $leaks[] = ($r['role_name'] ?: $r['role_key']) . ' → ' . $k;
    }
}
$checks[] = [
    'ok' => !$leaks,
    'title' => 'Non-admin roles hold no administrator permissions',
    'detail' => $leaks ? 'Privilege leak: ' . implode('; ', $leaks) : 'Staff and Project Manager are kept clear of admin-only permissions.',
];

$activeAdmins = 0;
if ($adminRole) {
    foreach ($membersByRole[(int)$adminRole['id']] ?? [] as $m) {
        if ($m['status'] === 'active') $activeAdmins++;
    }
}
$checks[] = [
    'ok' => $activeAdmins >= 1,
    'title' => 'At least one active administrator',
    'detail' => $activeAdmins . ' active administrator account(s).' . ($activeAdmins === 1 ? ' Consider adding a second one as a backup.' : ''),
];
$issues = count(array_filter($checks, fn($c) => !$c['ok']));

/* ---- CSV export of the permission matrix ---- */
if (($_GET['export'] ?? '') === 'matrix') {
    roles_audit('Export role matrix', $totalPerms . ' permission(s) x ' . $totalRoles . ' role(s) exported');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="archion-role-matrix-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_merge(['Module', 'Permission', 'Description'], array_map(fn($r) => $r['role_name'] ?: $r['role_key'], $roles)), ',', '"', '\\');
    foreach ($byModule as $mod => $list) {
        foreach ($list as $p) {
            $row = [$mod, $p['permission_key'], $p['description']];
            foreach ($roles as $r) {
                $row[] = !empty($granted[(int)$r['id']][(int)$p['id']]) ? 'Yes' : 'No';
            }
            fputcsv($out, $row, ',', '"', '\\');
        }
    }
    fclose($out);
    exit;
}

/* ---- selected role (deep-linkable: roles.php?role=staff) ---- */
$selKey = (string)($_GET['role'] ?? '');
$selected = $roles[0]['role_key'] ?? '';
foreach ($roles as $r) {
    if ($r['role_key'] === $selKey) $selected = $selKey;
}

$cnt      = admin_sidebar_counts();
$cols     = $totalRoles + 1;
$userName = $user['name'] ?? $user['full_name'] ?? 'Admin';
$year     = date('Y');
$totalAccounts = array_sum(array_map(fn($r) => (int)$r['user_count'], $roles));
$activeAccounts = array_sum(array_map(fn($r) => (int)$r['active_user_count'], $roles));
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Roles &amp; Permissions | ARCHION</title>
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
.content [hidden]{display:none!important}
body{font-family:var(--font);color:var(--ink);background:var(--paper);line-height:1.55;overflow-x:hidden}
a{color:inherit;text-decoration:none}
button,input,select{font-family:inherit}
button{cursor:pointer}
svg{display:block}
:focus-visible{outline:3px solid var(--lime-d);outline-offset:2px}
h1,h2{letter-spacing:-.03em;line-height:1.12}
.card h3,.rl-panel h3{letter-spacing:-.02em;line-height:1.2}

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
.head-actions .pillbtn{white-space:nowrap}

.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}
.content>*{min-width:0}
.page-head{display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:16px}
.page-head h1{font-size:clamp(1.7rem,3.2vw,2.4rem);font-weight:800}
.page-head p{color:var(--muted);font-size:.92rem;margin-top:6px;max-width:62ch}
.head-actions{display:flex;gap:10px;flex-wrap:wrap;align-items:center}

.msg{display:flex;align-items:flex-start;gap:12px;padding:14px 18px;font-size:.88rem;border-radius:8px;box-shadow:var(--shadow-sm);background:#fff}
.msg svg{width:18px;height:18px;flex:none;margin-top:2px}
.msg.err{color:var(--err);background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err)}

.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,170px),1fr));gap:14px}
.kpi{display:flex;flex-direction:column;gap:4px;padding:18px 20px;background:#fff;border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow-sm)}
.kpi.forest{background:var(--forest);color:#fff;border-color:var(--forest)}
.kpi.lime{background:var(--lime);color:var(--forest);border-color:var(--lime-d)}
.kpi .lbl{font-size:.74rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;opacity:.8}
.kpi .val{font-size:clamp(1.7rem,3vw,2.2rem);font-weight:800;letter-spacing:-.03em;line-height:1.1}
.kpi .val.bad{color:var(--err)}

.card{position:relative;background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-sm);min-width:0}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:14px;flex-wrap:wrap}
.card-head h2{font-size:1.1rem;font-weight:800}
.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}

.rl-checks{display:grid;gap:8px}
.rl-check{display:flex;gap:12px;align-items:flex-start;padding:10px 14px;border-radius:10px;border:1px solid var(--line);background:var(--paper);font-size:.84rem}
.rl-check .rl-dot{flex:none;width:22px;height:22px;border-radius:50%;display:grid;place-items:center;background:var(--lime);color:var(--forest)}
.rl-check .rl-dot svg{width:13px;height:13px;stroke-width:3}
.rl-check.bad{background:var(--err-bg);border-color:var(--err-border)}
.rl-check.bad .rl-dot{background:var(--err);color:#fff}
.rl-check b{display:block;font-weight:800}
.rl-check span{color:var(--muted);font-size:.8rem;overflow-wrap:anywhere}
.rl-check.bad span{color:var(--err)}

.roles{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,280px),1fr));gap:16px}
a.role-card{display:block;transition:transform .2s,box-shadow .2s,border-color .2s}
a.role-card:hover{transform:translateY(-2px);box-shadow:var(--shadow-md)}
a.role-card.selected{border-color:var(--forest);box-shadow:0 0 0 2px var(--forest)}
.card-top{display:flex;justify-content:space-between;align-items:flex-start;gap:10px}
.role-card h2{font-size:1.1rem;font-weight:800}
.key{display:inline-block;font:700 .72rem ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;color:var(--muted);background:var(--paper);border:1px solid var(--line);padding:2px 8px;border-radius:6px;margin-top:6px}
.role-card p{color:var(--muted);font-size:.84rem;margin-top:10px}
.rl-cover{margin-top:14px}
.rl-bar{height:8px;border-radius:999px;background:var(--grey);overflow:hidden}
.rl-bar i{display:block;height:100%;background:var(--forest);border-radius:999px}
.rl-cover small{display:block;font-size:.74rem;color:var(--muted);margin-top:5px;font-weight:600}
.rl-chips{display:flex;flex-wrap:wrap;gap:6px;margin-top:12px}
.rl-chip{font-size:.7rem;font-weight:700;padding:3px 9px;border-radius:999px;background:var(--paper);border:1px solid var(--line);color:var(--muted)}
.stat{display:flex;gap:18px;margin-top:14px;padding-top:14px;border-top:1px solid var(--line);font-size:.78rem;color:var(--muted)}
.stat b{display:block;font-size:1.35rem;font-weight:800;color:var(--ink);letter-spacing:-.02em;line-height:1.15}

.pc-badge{display:inline-block;padding:3px 9px;border-radius:999px;font-size:.7rem;font-weight:800;letter-spacing:.02em;white-space:nowrap;background:var(--grey);color:var(--muted)}
.pc-badge.ok{background:var(--ok-bg);color:var(--ok-ink)}
.pc-badge.dark{background:var(--forest);color:var(--lime)}
.pc-badge.bad{background:var(--err-bg);color:var(--err)}

/* role detail */
.detail-head{display:flex;justify-content:space-between;gap:14px;flex-wrap:wrap;align-items:flex-start}
.detail-head h2{font-size:1.35rem;font-weight:800}
.detail-head p{color:var(--muted);font-size:.86rem;margin-top:6px;max-width:70ch}
.rl-tabs{display:flex;gap:18px;border-bottom:1px solid var(--line);margin:16px 0 14px;overflow-x:auto}
.rl-tab{background:none;border:none;border-bottom:2px solid transparent;padding:10px 2px;font-size:.86rem;font-weight:700;color:var(--muted);white-space:nowrap}
.rl-tab:hover{color:var(--ink)}
.rl-tab[aria-selected=true]{color:var(--ink);border-bottom-color:var(--forest)}
.rl-seg{display:inline-flex;border:1px solid var(--line);border-radius:8px;overflow:hidden;background:var(--paper)}
.rl-seg button{border:none;background:transparent;padding:7px 14px;font-size:.78rem;font-weight:700;color:var(--muted)}
.rl-seg button[aria-pressed=true]{background:var(--forest);color:var(--lime)}
.tool-row{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px}
.mod-block{margin-bottom:14px}
.mod-block h3{font-size:.74rem;font-weight:800;text-transform:uppercase;letter-spacing:.08em;color:var(--muted);display:flex;justify-content:space-between;gap:10px;padding:0 2px 6px}
.perm-list{display:grid;gap:6px}
.perm-item{display:flex;gap:12px;align-items:flex-start;padding:10px 14px;border:1px solid var(--line);border-radius:10px;background:#fff}
.perm-item.off{background:var(--paper);opacity:.75}
.perm-item .tick{flex:none;width:22px;height:22px;border-radius:50%;display:grid;place-items:center;font-size:.76rem;font-weight:800}
.perm-item.on .tick{background:var(--lime);color:var(--forest)}
.perm-item.off .tick{background:var(--grey);color:#9aa09b}
.perm-item code{font-weight:700;font-size:.8rem;overflow-wrap:anywhere}
.perm-item small{display:block;color:var(--muted);font-size:.76rem;margin-top:1px}
.rl-member-list{display:grid;gap:8px}
.rl-member{display:flex;align-items:center;gap:12px;padding:10px 14px;border:1px solid var(--line);border-radius:12px;background:#fff;flex-wrap:wrap}
.rl-avatar{width:38px;height:38px;border-radius:50%;background:var(--forest);color:var(--lime);display:grid;place-items:center;font-weight:800;font-size:.8rem;flex:none}
.rl-avatar.off{background:var(--muted);color:#fff}
.rl-member .who{flex:1;min-width:150px}
.rl-member .who b{display:block;font-size:.9rem}
.rl-member .who span{font-size:.76rem;color:var(--muted);overflow-wrap:anywhere}
.rl-member .when{font-size:.76rem;color:var(--muted)}
.btn-sm{display:inline-flex;align-items:center;gap:6px;padding:8px 12px;font-size:.78rem;font-weight:700;border-radius:8px;border:1px solid var(--line);background:#fff;color:var(--ink);white-space:nowrap}
.btn-sm:hover{background:var(--paper)}
.btn-sm svg{width:14px;height:14px}

/* matrix controls */
.controls-bar{display:flex;flex-direction:column;gap:12px;background:#fff;padding:14px 16px;border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow-sm)}
.controls-row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.search-box{display:flex;align-items:center;gap:8px;background:var(--paper);border:1px solid var(--line);border-radius:8px;padding:7px 12px;flex:1 1 240px;max-width:380px}
.search-box svg{width:16px;height:16px;color:var(--muted);flex:none}
.search-box input{border:none;background:transparent;outline:none;font-size:.85rem;color:var(--ink);width:100%}
.select-ctrl{background:var(--paper);border:1px solid var(--line);color:var(--ink);font-weight:600;font-size:.82rem;padding:8px 12px;border-radius:8px;outline:none;max-width:100%}
.coltogs{display:flex;gap:8px;flex-wrap:wrap;align-items:center;font-size:.76rem;font-weight:700;color:var(--muted)}
.coltogs label{display:inline-flex;gap:6px;align-items:center;padding:5px 10px;border:1px solid var(--line);border-radius:999px;background:var(--paper);color:var(--ink);cursor:pointer}
.coltogs input{accent-color:var(--forest)}
.count-note{font-size:.76rem;color:var(--muted);font-weight:600}

.wrap{overflow:auto;max-height:72vh;border:1px solid var(--line);border-radius:16px;background:#fff;box-shadow:var(--shadow-sm)}
table{width:100%;border-collapse:separate;border-spacing:0;min-width:620px}
th,td{padding:11px 16px;text-align:left;font-size:.84rem;border-bottom:1px solid var(--line)}
thead th{position:sticky;top:0;z-index:3;background:var(--paper);font-size:.72rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)}
th.c,td.c{text-align:center;width:140px}
tbody td:first-child,thead th:first-child{position:sticky;left:0;z-index:2;background:#fff;min-width:240px}
thead th:first-child{z-index:4;background:var(--paper)}
tr.mod td{background:var(--forest)!important;color:var(--lime);font-size:.72rem;font-weight:800;text-transform:uppercase;letter-spacing:.08em;padding:9px 16px}
tr.mod td.c{font-weight:700;letter-spacing:.02em}
tbody tr.perm-row:hover td{background:#fafaf7}
tbody tr.perm-row:hover td:first-child{background:#fafaf7}
tfoot td{background:var(--paper)!important;font-weight:800;position:sticky;bottom:0;z-index:2;border-top:1px solid var(--line);border-bottom:none}
tfoot td:first-child{left:0;z-index:3}
td small{display:block;color:var(--muted);font-size:.75rem;margin-top:2px}
td code{font-weight:700;font-size:.8rem;color:var(--ink);overflow-wrap:anywhere}
.yes{display:inline-grid;place-items:center;width:24px;height:24px;border-radius:50%;background:var(--lime);color:var(--forest);font-weight:800;font-size:.82rem}
.no{color:#b5b9b4;font-weight:700}
.empty{color:var(--muted);font-size:.86rem;padding:20px;text-align:center;background:var(--paper)}
.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0 8px;font-weight:500}

/* SQL viewer (same pattern as accounts.php) */
.sqlbtn{display:inline-flex;align-items:center;gap:6px;border:1px solid #dcdcd8;background:#fff;color:var(--muted);font-size:.72rem;font-weight:800;border-radius:6px;padding:5px 10px;transition:all .2s}
.sqlbtn svg{width:13px;height:13px}
.sqlbtn:hover,.sqlbtn[aria-expanded=true]{background:var(--forest);color:var(--lime);border-color:var(--forest)}
.sql{display:none;margin-top:10px;background:var(--forest);border-radius:10px;padding:14px;color:#dfe6e1}
.host.sql-open>.sql{display:block;animation:fadeIn .25s ease}
.sql-src{display:flex;flex-wrap:wrap;align-items:center;gap:6px;font-size:.72rem;font-weight:700;color:#8fa096;margin:10px 0 8px}
.sql-src:first-child{margin-top:0}
.sql-src svg{width:13px;height:13px}
.sql-src code{background:rgba(198,232,107,.14);color:var(--lime);padding:1px 7px;border-radius:999px;font-weight:700}
.sql pre{font:500 .76rem/1.6 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;white-space:pre-wrap;word-break:break-word;color:#e8efe9}
@keyframes fadeIn{from{opacity:0;transform:translateY(-4px)}}

/* ---------- responsive ---------- */
@media(max-width:900px){
  .detail-head .head-actions{width:100%}
}
@media(max-width:720px){
  .card{padding:18px}
  .search-box{max-width:none}
  .stat{gap:14px}
  /* permission matrix becomes a list of cards, one per permission */
  .wrap{max-height:none;overflow:visible;border:none;background:transparent;box-shadow:none;border-radius:0}
  table{min-width:0;display:block}
  thead,tfoot{display:none}
  tbody{display:grid;gap:10px}
  tr.mod{display:block}
  tr.mod td{display:block;border:none;border-radius:10px}
  tr.mod td.c{display:none}
  tr.perm-row{display:block;background:#fff;border:1px solid var(--line);border-radius:12px;padding:12px 14px}
  tr.perm-row td{display:inline-flex;border:none;padding:0;background:transparent!important}
  tr.perm-row td:first-child{display:block;position:static;min-width:0;margin-bottom:8px}
  tr.perm-row td.c{width:auto;align-items:center;gap:6px;margin:4px 8px 0 0;padding:4px 10px;border:1px solid var(--line);border-radius:999px;font-size:.74rem}
  tr.perm-row td.c::before{content:attr(data-label);font-weight:700;color:var(--muted)}
  .rl-member{align-items:flex-start}
}

@media print{
  .topbar,.no-print,.sidebar,aside,nav,.sqlbtn,.sql{display:none!important}
  body{background:#fff}
  .content{padding:0;max-width:none}
  .card,.wrap{box-shadow:none}
  .wrap{max-height:none;overflow:visible}
  thead th,tbody td:first-child,tfoot td{position:static}
  a.role-card{break-inside:avoid}
}
</style>
</head>
<body>
<div class="app">

<?php admin_sidebar_render($user, 'roles.php', $cnt, true, true); ?>

<div class="main">
<header class="topbar">
    <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu" aria-expanded="false"><?= admin_sidebar_ico('menu') ?></button>
    <div class="grow"><?= h(date('l, F j, Y')) ?></div>
    <a class="pillbtn" href="accounts.php"><?= admin_sidebar_ico('users') ?><span>Accounts &amp; messages</span></a>
</header>

<main class="content">
    <section class="page-head">
        <div>
            <h1>Roles &amp; permissions</h1>
            <p>See exactly what each role is allowed to do, who holds it, and how the roles compare. The roles and their grants are fixed by the system design, so this page is view-only.</p>
        </div>
        <div class="head-actions no-print">
            <span class="pc-badge dark">Read-only policy</span>
            <a class="pillbtn" href="roles.php?export=matrix" title="Download the permission matrix as CSV"><?= roles_ico('download') ?>Export CSV</a>
            <button class="pillbtn" type="button" onclick="window.print()"><?= roles_ico('print') ?>Print</button>
        </div>
    </section>

    <?php if ($errors): ?>
        <div class="msg err" role="alert">
            <?= roles_ico('warning') ?>
            <div>
                <strong>Some role data could not load.</strong> Check database connectivity and permissions schema.<br>
                <small style="opacity:.85"><?= h($errors[0]) ?></small>
            </div>
        </div>
    <?php endif; ?>

    <section class="kpis" aria-label="Summary">
        <div class="kpi forest"><span class="lbl">Roles</span><span class="val"><?= $totalRoles ?></span></div>
        <div class="kpi lime"><span class="lbl">Permissions</span><span class="val"><?= $totalPerms ?></span></div>
        <div class="kpi"><span class="lbl">Modules</span><span class="val"><?= count($byModule) ?></span></div>
        <div class="kpi"><span class="lbl">Accounts</span><span class="val"><?= $activeAccounts ?><small style="font-size:.9rem;font-weight:700;color:var(--muted)"> / <?= $totalAccounts ?> active</small></span></div>
        <div class="kpi"><span class="lbl">Policy checks</span><span class="val <?= $issues ? 'bad' : '' ?>"><?= $issues ? $issues . ' to review' : 'All pass' ?></span></div>
    </section>

    <section class="card" aria-label="Policy health checks">
        <div class="card-head">
            <div><h2>Policy health</h2><p>Automatic checks on the role and permission data.</p></div>
        </div>
        <div class="rl-checks">
            <?php foreach ($checks as $c): ?>
                <div class="rl-check <?= $c['ok'] ? '' : 'bad' ?>">
                    <div class="rl-dot"><?= roles_ico($c['ok'] ? 'check' : 'warning') ?></div>
                    <div><b><?= h($c['title']) ?></b><span><?= h($c['detail']) ?></span></div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="roles" aria-label="System roles">
    <?php foreach ($roles as $r):
        $rid        = (int)$r['id'];
        $roleKey    = (string)($r['role_key'] ?? '');
        $permCount  = count($granted[$rid] ?? []);
        $userCount  = (int)($r['user_count'] ?? 0);
        $activeUser = (int)($r['active_user_count'] ?? 0);
        $pct        = $totalPerms ? (int)round($permCount / $totalPerms * 100) : 0;
        $modChips   = [];
        foreach ($byModule as $mod => $list) {
            if (!empty($modGranted[$mod][$rid])) $modChips[$mod] = $modGranted[$mod][$rid];
        }
        arsort($modChips);
    ?>
        <a class="card role-card <?= $roleKey === $selected ? 'selected' : '' ?>" href="roles.php?role=<?= h(urlencode($roleKey)) ?>#roleDetail" data-role="<?= h($roleKey) ?>" aria-current="<?= $roleKey === $selected ? 'true' : 'false' ?>">
            <div class="card-top">
                <div>
                    <h2><?= h($r['role_name'] ?: nice($roleKey)) ?></h2>
                    <span class="key"><?= h($roleKey) ?></span>
                </div>
                <span class="pc-badge <?= roles_badge_class($roleKey) ?>"><?= $permCount ?> granted</span>
            </div>
            <p><?= h($r['description'] ?: 'System-defined access role.') ?></p>
            <div class="rl-cover">
                <div class="rl-bar" role="img" aria-label="<?= $pct ?> percent of all permissions"><i style="width:<?= $pct ?>%"></i></div>
                <small><?= $permCount ?> of <?= $totalPerms ?> permissions (<?= $pct ?>%)</small>
            </div>
            <div class="rl-chips">
                <?php $shown = 0; foreach ($modChips as $mod => $n): if ($shown++ >= 5) break; ?>
                    <span class="rl-chip"><?= h(nice($mod)) ?> <?= $n ?>/<?= $modTotal[$mod] ?></span>
                <?php endforeach; ?>
                <?php if (count($modChips) > 5): ?><span class="rl-chip">+<?= count($modChips) - 5 ?> more</span><?php endif; ?>
            </div>
            <div class="stat">
                <div><b><?= $userCount ?></b>account<?= $userCount === 1 ? '' : 's' ?> (<?= $activeUser ?> active)</div>
                <div><b><?= $permCount ?></b>permission<?= $permCount === 1 ? '' : 's' ?></div>
            </div>
        </a>
    <?php endforeach; ?>
    </section>

    <?php foreach ($roles as $r):
        $rid     = (int)$r['id'];
        $roleKey = (string)$r['role_key'];
        $members = $membersByRole[$rid] ?? [];
        $permCount = count($granted[$rid] ?? []);
    ?>
    <section class="card rl-panel" id="<?= $roleKey === $selected ? 'roleDetail' : 'roleDetail-' . h($roleKey) ?>" data-role="<?= h($roleKey) ?>" <?= $roleKey === $selected ? '' : 'hidden' ?> aria-label="<?= h($r['role_name']) ?> details">
        <div class="detail-head">
            <div>
                <h2><?= h($r['role_name'] ?: nice($roleKey)) ?> <span class="pc-badge <?= roles_badge_class($roleKey) ?>" style="vertical-align:middle"><?= h($roleKey) ?></span></h2>
                <p><?= h($r['description'] ?: 'System-defined access role.') ?></p>
            </div>
            <div class="head-actions no-print">
                <a class="btn-sm" href="accounts.php"><?= roles_ico('external') ?> Manage accounts</a>
            </div>
        </div>

        <div class="rl-tabs no-print" role="tablist">
            <button class="rl-tab" type="button" role="tab" data-tab="perms" aria-selected="true">Permissions (<?= $permCount ?>/<?= $totalPerms ?>)</button>
            <button class="rl-tab" type="button" role="tab" data-tab="members" aria-selected="false">Members (<?= count($members) ?>)</button>
        </div>

        <div class="rl-tabpane" data-pane="perms">
            <div class="tool-row no-print">
                <div class="rl-seg" role="group" aria-label="Show permissions">
                    <button type="button" data-show="granted" aria-pressed="true">Granted</button>
                    <button type="button" data-show="denied" aria-pressed="false">Not granted</button>
                    <button type="button" data-show="all" aria-pressed="false">All</button>
                </div>
                <span class="count-note"></span>
            </div>
            <?php foreach ($byModule as $mod => $list): ?>
                <div class="mod-block">
                    <h3><span><?= h(nice($mod)) ?></span><span><?= (int)($modGranted[$mod][$rid] ?? 0) ?>/<?= $modTotal[$mod] ?></span></h3>
                    <div class="perm-list">
                    <?php foreach ($list as $p):
                        $on = !empty($granted[$rid][(int)$p['id']]);
                    ?>
                        <div class="perm-item <?= $on ? 'on' : 'off' ?>" data-on="<?= $on ? '1' : '0' ?>">
                            <span class="tick" aria-label="<?= $on ? 'Allowed' : 'Not allowed' ?>"><?= $on ? '&#10003;' : '&mdash;' ?></span>
                            <div><code><?= h($p['permission_key']) ?></code><small><?= h($p['description']) ?></small></div>
                        </div>
                    <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <div class="empty" data-none hidden>Nothing to show for this filter.</div>
        </div>

        <div class="rl-tabpane" data-pane="members" hidden>
            <?php if (!$members): ?>
                <div class="empty">No accounts hold this role yet.</div>
            <?php else: ?>
            <div class="rl-member-list">
                <?php foreach ($members as $m): $off = $m['status'] !== 'active'; ?>
                    <div class="rl-member">
                        <div class="rl-avatar <?= $off ? 'off' : '' ?>"><?= h(user_initials((string)$m['full_name'])) ?></div>
                        <div class="who">
                            <b><?= h($m['full_name']) ?></b>
                            <span>@<?= h($m['username']) ?><?= $m['email'] ? ' &middot; ' . h($m['email']) : '' ?></span>
                        </div>
                        <span class="pc-badge <?= $off ? 'bad' : 'ok' ?>"><?= $off ? 'Inactive' : 'Active' ?></span>
                        <span class="when">Last login: <?= h(roles_when($m['last_login_at'])) ?></span>
                        <a class="btn-sm no-print" href="accounts.php?uid=<?= (int)$m['id'] ?>"><?= roles_ico('external') ?> Open</a>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>
    <?php endforeach; ?>

    <section class="controls-bar no-print" aria-label="Filter permission matrix">
        <div class="controls-row">
            <div class="search-box">
                <?= roles_ico('search') ?>
                <input type="search" id="permSearch" placeholder="Search permission key or description..." aria-label="Search permissions">
            </div>
            <select class="select-ctrl" id="moduleFilter" aria-label="Filter by module">
                <option value="">All modules (<?= count($byModule) ?>)</option>
                <?php foreach (array_keys($byModule) as $modName): ?>
                    <option value="<?= h(mb_strtolower($modName)) ?>"><?= h(nice($modName)) ?></option>
                <?php endforeach; ?>
            </select>
            <select class="select-ctrl" id="modeFilter" aria-label="Compare mode">
                <option value="">All permissions</option>
                <option value="shared">Granted to every role</option>
                <option value="exclusive">Held by only one role</option>
                <option value="differ">Differs between roles</option>
            </select>
            <button class="pillbtn" type="button" id="resetFilters"><?= roles_ico('reset') ?>Reset</button>
        </div>
        <div class="controls-row">
            <div class="coltogs" id="colToggles">
                <span>Compare roles:</span>
                <?php foreach ($roles as $r): ?>
                    <label><input type="checkbox" value="<?= (int)$r['id'] ?>" checked> <?= h($r['role_name'] ?: nice((string)$r['role_key'])) ?></label>
                <?php endforeach; ?>
            </div>
            <span class="count-note" id="matrixCount" aria-live="polite"></span>
        </div>
    </section>

    <div class="wrap">
        <table id="permTable">
            <thead>
                <tr>
                    <th>Permission</th>
                    <?php foreach ($roles as $r): ?>
                        <th class="c" data-rid="<?= (int)$r['id'] ?>"><?= h($r['role_name'] ?: nice((string)$r['role_key'])) ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
            <?php if (!$perms): ?>
                <tr><td colspan="<?= $cols ?>" class="empty">No permissions found.</td></tr>
            <?php endif; ?>
            <?php foreach ($byModule as $module => $list):
                $modLower = mb_strtolower($module);
            ?>
                <tr class="mod" data-mod="<?= h($modLower) ?>">
                    <td><?= h(nice($module)) ?></td>
                    <?php foreach ($roles as $r): ?>
                        <td class="c" data-rid="<?= (int)$r['id'] ?>"><?= (int)($modGranted[$module][(int)$r['id']] ?? 0) ?>/<?= $modTotal[$module] ?></td>
                    <?php endforeach; ?>
                </tr>
                <?php foreach ($list as $p):
                    $searchBlob = mb_strtolower(($p['permission_key'] ?? '') . ' ' . ($p['description'] ?? '') . ' ' . $module);
                    $gc = (int)($grantCount[(int)$p['id']] ?? 0);
                ?>
                <tr class="perm-row" data-mod="<?= h($modLower) ?>" data-search="<?= h($searchBlob) ?>" data-gc="<?= $gc ?>">
                    <td>
                        <code><?= h($p['permission_key']) ?></code>
                        <?php if (!empty($p['description'])): ?>
                            <small><?= h($p['description']) ?></small>
                        <?php endif; ?>
                    </td>
                    <?php foreach ($roles as $r):
                        $allowed = !empty($granted[(int)$r['id']][(int)$p['id']]);
                    ?>
                        <td class="c" data-rid="<?= (int)$r['id'] ?>" data-label="<?= h($r['role_name'] ?: nice((string)$r['role_key'])) ?>">
                            <?= $allowed
                                ? '<span class="yes" title="Allowed" aria-label="Allowed">&#10003;</span>'
                                : '<span class="no" title="Not allowed" aria-label="Not allowed">&mdash;</span>' ?>
                        </td>
                    <?php endforeach; ?>
                </tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
            <?php if ($perms): ?>
            <tfoot>
                <tr>
                    <td>Total granted</td>
                    <?php foreach ($roles as $r): ?>
                        <td class="c" data-rid="<?= (int)$r['id'] ?>"><?= count($granted[(int)$r['id']] ?? []) ?>/<?= $totalPerms ?></td>
                    <?php endforeach; ?>
                </tr>
            </tfoot>
            <?php endif; ?>
        </table>
        <div class="empty" id="noPermMatch" hidden>No permissions match your filters.</div>
    </div>

    <section class="card host no-print" id="sqlCard">
        <div class="card-head">
            <div><h2>Data source</h2><p>The queries that power this page.</p></div>
            <button class="sqlbtn" type="button" aria-expanded="false"><?= admin_sidebar_ico('database') ?>SQL</button>
        </div>
        <?= sqlbox('roles', 'permissions', 'grants', 'members') ?>
    </section>

    <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
</main>
</div>
</div>

<script>
(() => {
  const $  = (s, c = document) => c.querySelector(s);
  const $$ = (s, c = document) => Array.from(c.querySelectorAll(s));

  /* ---------- role cards <-> detail panels ---------- */
  const cards  = $$('a.role-card');
  const panels = $$('.rl-panel');
  function showRole(key, push) {
    panels.forEach(p => { p.hidden = p.dataset.role !== key; p.id = p.dataset.role === key ? 'roleDetail' : 'roleDetail-' + p.dataset.role; });
    cards.forEach(c => {
      const on = c.dataset.role === key;
      c.classList.toggle('selected', on);
      c.setAttribute('aria-current', on ? 'true' : 'false');
    });
    if (push) {
      try { history.replaceState(null, '', 'roles.php?role=' + encodeURIComponent(key) + '#roleDetail'); } catch (e) {}
    }
  }
  cards.forEach(c => c.addEventListener('click', ev => {
    ev.preventDefault();
    showRole(c.dataset.role, true);
    const panel = $('.rl-panel:not([hidden])');
    if (panel) panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }));

  /* ---------- inside each panel: tabs + granted/denied filter ---------- */
  panels.forEach(panel => {
    const tabs  = $$('.rl-tab', panel);
    const panes = $$('.rl-tabpane', panel);
    tabs.forEach(t => t.addEventListener('click', () => {
      tabs.forEach(x => x.setAttribute('aria-selected', x === t ? 'true' : 'false'));
      panes.forEach(p => p.hidden = p.dataset.pane !== t.dataset.tab);
    }));

    const segBtns = $$('.rl-seg button', panel);
    const items   = $$('.perm-item', panel);
    const blocks  = $$('.mod-block', panel);
    const none    = $('[data-none]', panel);
    const note    = $('.count-note', panel);
    function applyShow(mode) {
      segBtns.forEach(b => b.setAttribute('aria-pressed', b.dataset.show === mode ? 'true' : 'false'));
      let n = 0;
      items.forEach(i => {
        const on = i.dataset.on === '1';
        const vis = mode === 'all' || (mode === 'granted' && on) || (mode === 'denied' && !on);
        i.hidden = !vis;
        if (vis) n++;
      });
      blocks.forEach(b => { b.hidden = !$$('.perm-item', b).some(i => !i.hidden); });
      none.hidden = n > 0;
      note.textContent = n + ' of ' + items.length + ' shown';
    }
    segBtns.forEach(b => b.addEventListener('click', () => applyShow(b.dataset.show)));
    applyShow('granted');
  });

  /* ---------- comparison matrix filters ---------- */
  const search = $('#permSearch'), modSel = $('#moduleFilter'), modeSel = $('#modeFilter');
  const noMatch = $('#noPermMatch'), countEl = $('#matrixCount');
  const rows = $$('#permTable tbody tr.perm-row');
  const modRows = $$('#permTable tbody tr.mod');
  const colChecks = $$('#colToggles input');
  const totalRoles = colChecks.length;

  function filterMatrix() {
    const q = search.value.trim().toLowerCase();
    const mod = modSel.value, mode = modeSel.value;
    let shown = 0;
    const visibleMods = new Set();
    rows.forEach(r => {
      const gc = parseInt(r.dataset.gc || '0', 10);
      const modeOk = !mode
        || (mode === 'shared' && gc === totalRoles)
        || (mode === 'exclusive' && gc === 1)
        || (mode === 'differ' && gc > 0 && gc < totalRoles);
      const ok = (!mod || r.dataset.mod === mod) && (!q || (r.dataset.search || '').includes(q)) && modeOk;
      r.hidden = !ok;
      if (ok) { shown++; visibleMods.add(r.dataset.mod); }
    });
    modRows.forEach(m => m.hidden = !visibleMods.has(m.dataset.mod));
    if (noMatch) noMatch.hidden = rows.length === 0 || shown > 0;
    if (countEl) countEl.textContent = 'Showing ' + shown + ' of ' + rows.length + ' permissions';
  }

  function applyColumns() {
    const on = new Set(colChecks.filter(c => c.checked).map(c => c.value));
    $$('#permTable [data-rid]').forEach(el => { el.hidden = !on.has(el.dataset.rid); });
  }
  colChecks.forEach(c => c.addEventListener('change', () => {
    if (!colChecks.some(x => x.checked)) { c.checked = true; return; }   // keep at least one column
    applyColumns();
  }));

  [search, modSel, modeSel].forEach(el => el && el.addEventListener(el === search ? 'input' : 'change', filterMatrix));
  const reset = $('#resetFilters');
  if (reset) reset.addEventListener('click', () => {
    search.value = ''; modSel.value = ''; modeSel.value = '';
    colChecks.forEach(c => c.checked = true);
    applyColumns(); filterMatrix();
  });
  filterMatrix();

  /* ---------- SQL viewer ---------- */
  const allBtn = $('#sqlAll');
  const sqlBtns = $$('.sqlbtn');
  const hosts = $$('.host');
  function syncAll() {
    const open = hosts.length > 0 && hosts.every(h => h.classList.contains('sql-open'));
    if (allBtn) {
      allBtn.setAttribute('aria-pressed', open ? 'true' : 'false');
      allBtn.querySelector('span').textContent = open ? 'Hide SQL' : 'Show SQL';
    }
  }
  sqlBtns.forEach(b => b.addEventListener('click', () => {
    const host = b.closest('.host');
    if (!host) return;
    const on = host.classList.toggle('sql-open');
    b.setAttribute('aria-expanded', on ? 'true' : 'false');
    syncAll();
  }));
  if (allBtn) allBtn.addEventListener('click', () => {
    const on = allBtn.getAttribute('aria-pressed') !== 'true';
    hosts.forEach(h => h.classList.toggle('sql-open', on));
    sqlBtns.forEach(b => b.setAttribute('aria-expanded', on ? 'true' : 'false'));
    syncAll();
    if (on) { const c = $('#sqlCard'); if (c) c.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
  });
})();
</script>
</body>
</html>