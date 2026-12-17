<?php
/*
 * ARCHION admin client details
 * Opened from projects.php / project_details.php -> client_details.php?name=<client name>
 * There is no clients table: a client is the projects.client_name value, so this page gathers
 * every project for that client, their contacts (project_stakeholders + any client_* columns),
 * money totals and contract/permit paperwork. Read-only.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('Admin');
require_once __DIR__ . '/_sidebar.php';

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
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        }
        return $pdo;
    }
}
try { db()->exec("SET time_zone = '" . date('P') . "'"); } catch (Throwable $e) { error_log('[ARCHION client_details] time_zone: ' . $e->getMessage()); }

if (!function_exists('h'))      { function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('peso'))   { function peso($n): string { $n = (float)$n; return $n >= 1000000 ? '₱' . number_format($n / 1000000, 2) . 'M' : '₱' . number_format($n, 0); } }
if (!function_exists('nice'))   { function nice($s): string { return ucfirst(str_replace('_', ' ', (string)$s)); } }
if (!function_exists('dfmt'))   { function dfmt($d): string { return $d ? date('M j, Y', strtotime($d)) : '—'; } }
if (!function_exists('user_initials')) {
    function user_initials(string $name): string {
        $p = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY);
        if (!$p) return '?';
        $out = mb_substr($p[0], 0, 1);
        if (count($p) > 1) $out .= mb_substr(end($p), 0, 1);
        return mb_strtoupper($out);
    }
}

$dbErrors = [];
function cd_run(string $sql, array $params = []): array {
    global $dbErrors;
    try { $st = db()->prepare($sql); $st->execute($params); return $st->fetchAll(); }
    catch (Throwable $e) { error_log('[ARCHION client_details] ' . $e->getMessage()); $dbErrors[] = $e->getMessage(); return []; }
}
function cd_has_table(string $t): bool {
    try {
        $st = db()->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $st->execute([$t]); return (int)$st->fetchColumn() > 0;
    } catch (Throwable $e) { return false; }
}
function ico(string $n): string {
    static $p = [
        'menu'     => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'building' => '<rect x="4" y="2" width="16" height="20" rx="2" ry="2"/><path d="M9 22v-4h6v4M8 6h.01M16 6h.01M8 10h.01M16 10h.01M8 14h.01M16 14h.01"/>',
        'location' => '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>',
        'mail'     => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
        'phone'    => '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8.1 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/>',
        'back'     => '<path d="M19 12H5M12 19l-7-7 7-7"/>',
        'file'     => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M9 13h6M9 17h6"/>',
        'warning'  => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
}

/* ---- which client? ---- */
$wanted = trim((string)($_GET['name'] ?? ''));
if ($wanted === '' && isset($_GET['project'])) {            // ?project=<id> also works
    $wanted = trim((string)(cd_run('SELECT client_name FROM projects WHERE id = ?', [(int)$_GET['project']])[0]['client_name'] ?? ''));
}

$projects = [];
if ($wanted !== '') {
    $projects = cd_run("SELECT p.*,
            COALESCE((SELECT pr.percentage_complete FROM progress_reports pr WHERE pr.project_id = p.id AND pr.status = 'approved'
                      ORDER BY pr.report_date DESC, pr.id DESC LIMIT 1), 0) AS pct,
            COALESCE((SELECT SUM(e.amount) FROM expenses e WHERE e.project_id = p.id AND e.status = 'approved'), 0) AS total_spend,
            (SELECT u.full_name FROM users u WHERE u.id = p.manager_id) AS manager_name
        FROM projects p
        WHERE LOWER(TRIM(p.client_name)) = LOWER(?)
        ORDER BY p.status = 'ongoing' DESC, p.start_date DESC, p.id DESC", [$wanted]);
}
$client  = $projects ? trim((string)$projects[0]['client_name']) : $wanted;
$ids     = array_map(fn($p) => (int)$p['id'], $projects);
$today   = date('Y-m-d');

/* totals */
$totBudget = $totSpend = $pctSum = 0.0; $active = $late = $done = 0;
foreach ($projects as &$p) {
    $p['pct_v'] = $p['status'] === 'completed' ? 100.0 : max(0, min(100, (float)$p['pct']));
    $p['late']  = $p['end_date'] && $p['end_date'] < $today && $p['status'] !== 'completed';
    $totBudget += (float)$p['budget']; $totSpend += (float)$p['total_spend']; $pctSum += $p['pct_v'];
    if ($p['status'] === 'ongoing') $active++;
    if ($p['status'] === 'completed') $done++;
    if ($p['late']) $late++;
}
unset($p);
$avgPct = $projects ? round($pctSum / count($projects)) : 0;
$firstStart = null; $lastEnd = null;
foreach ($projects as $p) {
    if ($p['start_date'] && (!$firstStart || $p['start_date'] < $firstStart)) $firstStart = $p['start_date'];
    if ($p['end_date']   && (!$lastEnd   || $p['end_date']   > $lastEnd))   $lastEnd   = $p['end_date'];
}

/* contacts: stakeholders on any of the client's projects + any extra client_/contact_/owner_ columns on projects */
$people = []; $extra = [];
if ($ids && cd_has_table('project_stakeholders')) {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $rows = cd_run("SELECT s.*, p.project_code, p.project_name FROM project_stakeholders s JOIN projects p ON p.id = s.project_id
                    WHERE s.project_id IN ($in) ORDER BY s.id ASC", $ids);
    foreach ($rows as $r) {
        $key = strtolower(trim($r['name']) . '|' . trim((string)$r['email']));
        if (!isset($people[$key])) $people[$key] = $r + ['projects' => []];
        $people[$key]['projects'][] = $r['project_code'] ?: $r['project_name'];
    }
}
foreach ($projects as $p) {
    foreach ($p as $k => $v) {
        $lk = strtolower((string)$k);
        if ($lk === 'client_name' || $v === null || trim((string)$v) === '') continue;
        if (preg_match('/^client_|^contact_|^owner_/', $lk) && !isset($extra[$k])) $extra[$k] = $v;
    }
}
usort($people, function ($a, $b) {   // client-side roles first
    $ra = preg_match('/client|owner/i', (string)$a['role']) ? 0 : 1; $rb = preg_match('/client|owner/i', (string)$b['role']) ? 0 : 1;
    return $ra <=> $rb;
});

/* contracts, agreements and permits for those projects */
$legal = [];
if ($ids && cd_has_table('project_files')) {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $legal = cd_run("SELECT f.*, p.project_code, p.project_name FROM project_files f JOIN projects p ON p.id = f.project_id
                     WHERE f.project_id IN ($in) AND f.category IN ('contract','permit') ORDER BY f.created_at DESC, f.id DESC", $ids);
}
function cd_bytes($b): string { $b = (float)$b; return $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : ($b >= 1024 ? round($b / 1024) . ' KB' : (int)$b . ' B'); }

$userName = $user['name'] ?? $user['full_name'] ?? 'Admin';
$year = date('Y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title><?= h($client !== '' ? $client : 'Client') ?> | Client details | ARCHION</title>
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
  --shadow-lg:0 12px 30px rgba(0,0,0,.1);
}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:var(--font);color:var(--ink);background:var(--paper);line-height:1.55;overflow-x:hidden}
a{color:inherit;text-decoration:none}
button{font-family:inherit;cursor:pointer}
svg{display:block}
:focus-visible{outline:3px solid var(--lime-d);outline-offset:2px}
h1,h2{letter-spacing:-.03em;line-height:1.12}

::-webkit-scrollbar { width: 8px; height: 8px; }
::-webkit-scrollbar-track { background: transparent; }
::-webkit-scrollbar-thumb { background: #d1d5db; border-radius: 4px; }
::-webkit-scrollbar-thumb:hover { background: #9ca3af; }
.side::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.2); }
.side::-webkit-scrollbar-thumb:hover { background: rgba(255,255,255,0.3); }

.logo{display:inline-flex;align-items:center;gap:10px;font-weight:800;font-size:1.25rem;letter-spacing:-.02em;color:#fff}
.logo b{width:30px;height:30px;background:var(--lime);color:var(--forest);display:grid;place-items:center;font-size:1rem;clip-path:polygon(0 0,100% 0,100% 100%,0 100%,0 30%,35% 0)}

/* layout */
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
.topbar .grow{flex:1;min-width:0;font-size:.86rem;font-weight:600;color:var(--muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.iconbtn,.pillbtn{display:inline-flex;align-items:center;gap:8px;border:1px solid #dcdcd8;background:#fff;color:var(--ink);font-weight:700;font-size:.82rem;border-radius:8px;padding:9px 14px;transition:all .2s;box-shadow:var(--shadow-sm)}
.iconbtn:hover,.pillbtn:hover{background:var(--paper);box-shadow:var(--shadow-md)}
.iconbtn svg,.pillbtn svg{width:16px;height:16px}
.iconbtn{display:none;padding:9px}
.pillbtn[aria-pressed=true]{background:var(--forest);color:var(--lime);border-color:var(--forest)}
.btn{display:inline-flex;align-items:center;gap:8px;background:var(--lime);color:var(--ink);font-weight:700;font-size:.85rem;padding:10px 16px;border-radius:8px;transition:all .2s;border:none}
.btn:hover{background:var(--lime-d);box-shadow:0 4px 12px rgba(198,232,107,.3)}
.btn svg{width:16px;height:16px}
.btn.ghost{background:transparent;color:#cfd8d2;border:1px solid rgba(255,255,255,.18);box-shadow:none}
.btn.ghost:hover{background:rgba(255,255,255,.07)}

.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}
.page-head{display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:16px}
.page-head h1{font-size:clamp(1.7rem,3.2vw,2.4rem);font-weight:800}
.page-head p{color:var(--muted);font-size:.92rem;margin-top:6px}

/* KPI Strip */
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,200px),1fr));gap:16px}
.kpi{position:relative;display:flex;flex-direction:column;gap:6px;padding:22px;background:#fff;border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow-sm);transition:transform .2s, box-shadow .2s}
.kpi:hover{transform:translateY(-2px);box-shadow:var(--shadow-md)}
.kpi .lbl{font-size:.84rem;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.03em;opacity:.85}
.kpi .val{font-size:clamp(2rem,3.2vw,2.6rem);font-weight:800;letter-spacing:-.03em;line-height:1.1;color:var(--ink)}
.kpi .val.warn{color:var(--warn)}

/* Controls Bar */
.controls-bar{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:14px;background:#fff;padding:12px 16px;border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow-sm)}
.search-box{display:flex;align-items:center;gap:8px;background:var(--paper);border:1px solid var(--line);border-radius:8px;padding:7px 12px;width:100%;max-width:320px}
.search-box svg{width:16px;height:16px;color:var(--muted)}
.search-box input{border:none;background:transparent;outline:none;font-family:inherit;font-size:.85rem;color:var(--ink);width:100%}

.filter-group{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.tabs{display:inline-flex;background:var(--paper);padding:3px;border-radius:8px;border:1px solid var(--line)}
.tab-btn{padding:5px 12px;font-size:.78rem;font-weight:700;border-radius:6px;border:none;background:transparent;color:var(--muted);transition:all .2s}
.tab-btn.active{background:#fff;color:var(--ink);box-shadow:0 1px 3px rgba(0,0,0,.08)}

.select-ctrl{background:var(--paper);border:1px solid var(--line);color:var(--ink);font-weight:600;font-size:.82rem;padding:6px 10px;border-radius:8px;outline:none}

.view-switches{display:inline-flex;gap:4px;border-left:1px solid var(--line);padding-left:10px}
.v-btn{background:transparent;border:none;padding:6px;border-radius:6px;color:var(--muted);transition:all .2s}
.v-btn svg{width:18px;height:18px}
.v-btn.active{background:var(--paper);color:var(--ink)}

/* Compact Card Visual Header & Borders */
.projects-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(min(100%, 340px), 1fr));
    gap: 20px;
}
.project-card {
    position: relative;
    display: flex;
    flex-direction: column;
    background: #fff;
    border: 1px solid var(--line);
    border-radius: 16px;
    box-shadow: var(--shadow-sm);
    transition: transform .2s, box-shadow .2s;
    text-decoration: none;
    color: inherit;
    cursor: pointer;
}
.project-card:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-md);
}
.pc-cover{position:relative;aspect-ratio:16/7;min-height:132px;overflow:hidden;background:linear-gradient(135deg,var(--forest-2),var(--forest));border-radius:16px 16px 0 0}
.pc-cover::after{content:'';position:absolute;inset:0;background:linear-gradient(180deg,rgba(15,32,25,.04),rgba(15,32,25,.42));pointer-events:none}
.pc-cover img{width:100%;height:100%;object-fit:cover;display:block}
.pc-cover.blank{display:grid;place-items:center;color:rgba(198,232,107,.8)}
.pc-cover.blank svg{width:34px;height:34px}
.pc-cover .pc-cover-label{position:absolute;z-index:1;left:14px;bottom:10px;color:#fff;font-size:.7rem;font-weight:800;letter-spacing:.04em;text-transform:uppercase}

.pc-stripe { 
    height: 4px; 
    width: 100%; 
    border-radius: 16px 16px 0 0;
}
.pc-stripe.ongoing { background: var(--lime-d); }
.pc-stripe.planned { background: #4a5568; }
.pc-stripe.on_hold { background: var(--warn); }
.pc-stripe.completed { background: #2b6cb0; }
.pc-stripe.past_target { background: var(--err); }

.pc-body { padding: 22px; display: flex; flex-direction: column; flex: 1; }

.pc-header-row { display: flex; justify-content: space-between; align-items: flex-start; gap: 8px; margin-bottom: 6px; }
.pc-title { font-size: 1.12rem; font-weight: 800; line-height: 1.25; letter-spacing: -.01em; color: var(--ink); }

.pc-badge {
    display: inline-block;
    padding: 2px 8px;
    border-radius: 999px;
    font-size: .7rem;
    font-weight: 800;
    letter-spacing: .02em;
    white-space: nowrap;
    background: var(--grey);
    color: var(--muted);
}
.pc-badge.ok { background: var(--ok-bg); color: var(--ok-ink); }
.pc-badge.warn { background: var(--warn-bg); color: var(--warn); }
.pc-badge.bad { background: var(--err-bg); color: var(--err); }

.pc-client { font-size: .82rem; color: var(--muted); display: flex; align-items: center; gap: 4px; margin-bottom: 12px; flex-wrap: wrap; }
.pc-client svg { width: 13px; height: 13px; flex: none; }
.chip-placeholder { color: #8fa096; font-style: italic; background: var(--paper); padding: 1px 6px; border-radius: 4px; border: 1px dashed #d1d5db; font-size: .75rem; }

.pc-stats {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 8px;
    background: var(--paper);
    padding: 10px;
    border-radius: 8px;
    border: 1px solid var(--line);
    margin-bottom: 14px;
}
.pc-stat-item { display: flex; flex-direction: column; gap: 1px; }
.pc-stat-item span { font-size: .62rem; text-transform: uppercase; letter-spacing: .04em; font-weight: 700; color: var(--muted); }
.pc-stat-item b { font-size: .82rem; font-weight: 800; color: var(--ink); display: flex; align-items: center; gap: 3px; white-space: nowrap; }
.pc-stat-item b svg { width: 13px; height: 13px; color: var(--muted); }
.pc-stat-item b.warn { color: var(--warn); }

.pc-progress { margin-top: auto; }
.pc-progress-meta { display: flex; justify-content: space-between; align-items: flex-end; margin-bottom: 4px; }
.pc-progress-meta span { font-size: .75rem; font-weight: 700; color: var(--muted); }
.pc-progress-meta b { font-size: .95rem; font-weight: 800; color: var(--ink); line-height: 1; }
.bar{height:6px;border-radius:999px;background:var(--grey);overflow:hidden;}
.bar i{display:block;height:100%;border-radius:999px;background:var(--lime-d);transition:width 1s ease-out;}
.bar i.late{background:#d9a21b;}

/* Card Context Overflow Menu & Dropdown */
.pc-menu-container {
    position: relative;
    display: inline-flex;
}
.pc-menu-btn {
    background: transparent; border: none; padding: 4px; border-radius: 6px; color: var(--muted); display: inline-flex; transition: background .2s;
}
.pc-menu-btn:hover, .pc-menu-btn[aria-expanded="true"] { background: var(--paper); color: var(--ink); }
.pc-menu-btn svg { width: 16px; height: 16px; }

.pc-dropdown {
    position: absolute;
    top: calc(100% + 6px);
    right: 0;
    background: #fff;
    border: 1px solid var(--line);
    border-radius: 10px;
    box-shadow: var(--shadow-lg);
    min-width: 160px;
    z-index: 100;
    opacity: 0;
    visibility: hidden;
    transform: translateY(-8px);
    transition: opacity 0.2s, transform 0.2s, visibility 0.2s;
    display: flex;
    flex-direction: column;
    padding: 6px;
}
.pc-dropdown.show {
    opacity: 1;
    visibility: visible;
    transform: translateY(0);
}
.pc-dropdown a, .pc-dropdown button {
    display: flex; align-items: center; gap: 10px;
    padding: 8px 12px; font-size: 0.8rem; font-weight: 700; color: var(--ink);
    border-radius: 6px; background: transparent; border: none; width: 100%; text-align: left;
    cursor: pointer; transition: background 0.2s; text-decoration: none;
}
.pc-dropdown a:hover, .pc-dropdown button:hover { background: var(--paper); }
.pc-dropdown a svg, .pc-dropdown button svg { width: 14px; height: 14px; color: var(--muted); }
.pc-dropdown a.danger, .pc-dropdown button.danger { color: var(--err); }
.pc-dropdown a.danger svg, .pc-dropdown button.danger svg { color: var(--err); }
.pc-dropdown a.danger:hover, .pc-dropdown button.danger:hover { background: var(--err-bg); }

/* Table View Layout (Hidden by default) */
.projects-table-container { display: none; background: #fff; border: 1px solid var(--line); border-radius: 16px; overflow: hidden; box-shadow: var(--shadow-sm); }
.projects-table { width: 100%; border-collapse: collapse; text-align: left; font-size: .85rem; }
.projects-table th { background: var(--paper); padding: 12px 16px; font-weight: 700; color: var(--muted); font-size: .75rem; text-transform: uppercase; letter-spacing: .03em; border-bottom: 1px solid var(--line); }
.projects-table td { padding: 12px 16px; border-bottom: 1px solid var(--line); vertical-align: middle; }
.projects-table tr:last-child td { border-bottom: none; }
.projects-table tr:hover td { background: var(--paper); }

.sqlbtn{display:inline-flex;align-items:center;gap:6px;border:1px solid #dcdcd8;background:#fff;color:var(--muted);font-size:.72rem;font-weight:800;border-radius:6px;padding:5px 10px;transition:all .2s}
.sqlbtn svg{width:13px;height:13px}
.sqlbtn:hover,.sqlbtn[aria-expanded=true]{background:var(--forest);color:var(--lime);border-color:var(--forest);box-shadow:0 2px 8px rgba(15,32,25,.2)}
.sql{display:none;margin-top:16px;background:var(--forest);border-radius:10px;padding:14px;color:#dfe6e1;box-shadow:inset 0 2px 10px rgba(0,0,0,.2)}
.host.sql-open>.sql{display:block;animation:fadeIn .3s ease}
.sql-src{display:flex;flex-wrap:wrap;align-items:center;gap:6px;font-size:.72rem;font-weight:700;color:#8fa096;margin-bottom:8px}
.sql-src svg{width:13px;height:13px}
.sql-src code{background:rgba(198,232,107,.14);color:var(--lime);padding:1px 7px;border-radius:999px;font-weight:700}
.sql pre{font:500 .76rem/1.6 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;white-space:pre-wrap;word-break:break-word;color:#e8efe9}

.empty{color:var(--muted);font-size:.86rem;padding:24px;border:1px dashed #cfcfca;border-radius:16px;text-align:center;background:var(--paper);grid-column: 1 / -1;}
.msg{display:flex;align-items:flex-start;gap:12px;padding:14px 18px;font-size:.88rem;border-left:4px solid;border-radius:6px;box-shadow:var(--shadow-sm);background:#fff}
.msg svg{width:18px;height:18px;flex:none;margin-top:2px}
.msg.err{color:var(--err);border-color:var(--err);background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err)}

.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0 8px;font-weight:500}

@media (prefers-reduced-motion:no-preference){
  .project-card{animation:up .3s both}
  @keyframes up{from{opacity:0;transform:translateY(8px)}}
  @keyframes fadeIn{from{opacity:0;transform:translateY(-5px)}}
}
@media(max-width:980px){
  .app{grid-template-columns:minmax(0,1fr)}
  .side{position:fixed;z-index:60;left:0;top:0;bottom:0;width:min(290px,86vw);transform:translateX(-102%)}
  .side.open{transform:none;box-shadow:0 0 60px rgba(0,0,0,.4)}
  .scrim.on{display:block;position:fixed;inset:0;z-index:50;background:rgba(15,32,25,.55);backdrop-filter:blur(2px)}
  .iconbtn{display:inline-flex}
}
@media(max-width:700px){
  .content{padding:16px 12px}
  .page-head{align-items:stretch}
  .page-head>div:last-child,.page-head .btn{width:100%}
  .controls-bar{align-items:stretch;padding:10px}
  .search-box{max-width:none}
  .filter-group{display:grid;grid-template-columns:1fr auto;align-items:stretch}
  .tabs{grid-column:1/-1;display:flex;overflow-x:auto;max-width:100%;scrollbar-width:none}
  .tabs::-webkit-scrollbar{display:none}
  .tab-btn{white-space:nowrap}
  .select-ctrl{min-width:0;width:100%}
  .view-switches{justify-content:flex-end}
  .pc-body{padding:16px}
  .pc-title{font-size:1rem}
  .pc-stats{gap:5px;padding:8px}
  .pc-stat-item span{font-size:.56rem}
  .pc-stat-item b{font-size:.72rem;white-space:normal}
  .projects-table-container{overflow-x:auto}
  .projects-table{min-width:760px}
}
@media(max-width:390px){
  .filter-group{grid-template-columns:1fr}
  .view-switches{border-left:0;border-top:1px solid var(--line);padding:8px 0 0;justify-content:flex-start}
  .pc-cover{min-height:112px}
}
/* ---- client details ---- */
.crumb{display:inline-flex;align-items:center;gap:6px;font-size:.82rem;font-weight:700;color:var(--muted)}
.crumb svg{width:15px;height:15px}.crumb:hover{color:var(--ink)}
.cd-head{display:flex;align-items:center;gap:18px;flex-wrap:wrap;background:var(--forest);color:#fff;border-radius:16px;padding:26px;position:relative;overflow:hidden;isolation:isolate}
.cd-head::after{content:'';position:absolute;z-index:-1;right:-50px;bottom:-30px;width:260px;height:120px;background:rgba(198,232,107,.09);transform:skewX(-35deg)}
.cd-av{width:68px;height:68px;border-radius:16px;background:var(--lime);color:var(--forest);display:grid;place-items:center;font-weight:800;font-size:1.4rem;flex:none}
.cd-head h1{font-size:clamp(1.5rem,3vw,2.2rem);font-weight:800;color:#fff}
.cd-head .sub{color:#b9c6be;font-size:.88rem;margin-top:4px;display:flex;flex-wrap:wrap;gap:6px 16px}
.cd-head .sub span{display:inline-flex;align-items:center;gap:6px}.cd-head .sub svg{width:14px;height:14px}
.cd-grid{display:grid;grid-template-columns:minmax(0,1.5fr) minmax(0,1fr);gap:20px;align-items:start}
@media(max-width:980px){.cd-grid{grid-template-columns:minmax(0,1fr)}}
.panel{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-sm);min-width:0}
.panel h2{font-size:1.05rem;font-weight:800;margin-bottom:4px}.panel .hint{color:var(--muted);font-size:.8rem;margin-bottom:14px}
.kv{display:grid;grid-template-columns:130px minmax(0,1fr);gap:8px 12px;font-size:.86rem;margin-bottom:6px}
.kv dt{color:var(--muted);font-weight:700}.kv dd{font-weight:600;word-break:break-word}
.people{display:grid;gap:10px}
.person{display:flex;gap:12px;padding:12px;border:1px solid var(--line);border-radius:12px;background:var(--paper)}
.person .av{width:38px;height:38px;border-radius:50%;background:var(--forest);color:var(--lime);display:grid;place-items:center;font-weight:800;font-size:.8rem;flex:none}
.person .av.c{background:var(--lime);color:var(--forest)}
.person strong{display:block;font-size:.9rem;line-height:1.3}.person .role{font-size:.76rem;color:var(--muted);font-weight:600}
.person .ct{display:flex;flex-wrap:wrap;gap:4px 14px;margin-top:6px;font-size:.76rem;font-weight:600}
.person .ct a{display:inline-flex;gap:5px;align-items:center;color:#2b5fa8}.person .ct svg{width:13px;height:13px}
.docs{display:grid;gap:8px}
.doc{display:flex;align-items:center;gap:12px;padding:10px 12px;border:1px solid var(--line);border-radius:10px}
.doc:hover{background:var(--paper)}.doc svg{width:20px;height:20px;color:var(--muted);flex:none}
.doc b{display:block;font-size:.86rem}.doc small{color:var(--muted);font-size:.74rem}.doc .go{margin-left:auto;font-size:.78rem;font-weight:800;color:#2b5fa8}
.tblwrap{overflow-x:auto}
.tbl{width:100%;border-collapse:collapse;font-size:.85rem;min-width:720px}
.tbl th{background:var(--paper);padding:10px 12px;text-align:left;font-size:.72rem;text-transform:uppercase;letter-spacing:.03em;color:var(--muted);border-bottom:1px solid var(--line)}
.tbl td{padding:11px 12px;border-bottom:1px solid var(--line);vertical-align:middle}.tbl tr:last-child td{border-bottom:0}
.tbl tr:hover td{background:var(--paper)}.tbl a.pn{font-weight:800}.tbl a.pn:hover{text-decoration:underline}
.tbl small{color:var(--muted)}
</style>
</head>
<body>
<div class="app">

<?php admin_sidebar_render($user, 'projects.php'); ?>

<div class="main">
<header class="topbar">
    <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu" aria-expanded="false"><?= ico('menu') ?></button>
    <div class="grow"><?= h(date('l, F j, Y')) ?></div>
</header>

<main class="content">
    <a class="crumb" href="projects.php"><?= ico('back') ?>All projects</a>

    <?php if ($dbErrors): ?>
        <div class="msg err" role="alert"><?= ico('warning') ?><div><strong>Could not load client details.</strong> Check database connectivity.<br><small style="opacity:.8"><?= h($dbErrors[0]) ?></small></div></div>
    <?php endif; ?>

    <?php if (!$projects): ?>
        <div class="empty" style="padding:56px 24px">
            <?= $wanted === '' ? 'No client was selected.' : 'No projects were found for the client “' . h($wanted) . '”.' ?>
            <br><a href="projects.php" style="font-weight:800;text-decoration:underline">Back to projects</a>
        </div>
    <?php else: ?>

    <section class="cd-head" aria-label="Client">
        <div class="cd-av" aria-hidden="true"><?= h(user_initials($client)) ?></div>
        <div>
            <h1><?= h($client) ?></h1>
            <div class="sub">
                <span><?= ico('building') ?><?= count($projects) ?> project<?= count($projects) === 1 ? '' : 's' ?></span>
                <?php if ($firstStart || $lastEnd): ?><span>Working together <?= h(dfmt($firstStart)) ?> – <?= h(dfmt($lastEnd)) ?></span><?php endif; ?>
            </div>
        </div>
    </section>

    <section class="kpis" aria-label="Key figures">
        <div class="kpi"><span class="lbl">Projects</span><span class="val"><?= count($projects) ?></span></div>
        <div class="kpi"><span class="lbl">Active / Completed</span><span class="val"><?= $active ?> / <?= $done ?></span></div>
        <div class="kpi"><span class="lbl">Total contract value</span><span class="val"><?= h(peso($totBudget)) ?></span></div>
        <div class="kpi"><span class="lbl">Spent so far</span><span class="val<?= $totBudget > 0 && $totSpend > $totBudget ? ' warn' : '' ?>"><?= h(peso($totSpend)) ?></span></div>
        <div class="kpi"><span class="lbl">Avg. progress</span><span class="val"><?= $avgPct ?>%</span></div>
        <?php if ($late): ?><div class="kpi"><span class="lbl">Past target date</span><span class="val warn"><?= $late ?></span></div><?php endif; ?>
    </section>

    <div class="cd-grid">
        <section class="panel">
            <h2>Projects for this client</h2>
            <p class="hint">Click a project to open its full portfolio.</p>
            <div class="tblwrap"><table class="tbl">
                <thead><tr><th>Project</th><th>Status</th><th>Schedule</th><th>Spend / Budget</th><th style="width:130px">Progress</th></tr></thead>
                <tbody>
                <?php foreach ($projects as $p):
                    $badge = $p['late'] ? 'bad' : ($p['status'] === 'ongoing' ? 'ok' : ($p['status'] === 'on_hold' ? 'warn' : '')); ?>
                    <tr>
                        <td><a class="pn" href="project_details.php?id=<?= (int)$p['id'] ?>"><?= h($p['project_name']) ?></a><br>
                            <small><?= h($p['project_code'] ?: '') ?><?= $p['location'] ? ' · ' . h($p['location']) : '' ?></small></td>
                        <td><span class="pc-badge <?= $badge ?>"><?= $p['late'] ? 'Past target' : h(nice($p['status'])) ?></span></td>
                        <td><?= h(dfmt($p['start_date'])) ?><br><small>to <?= h(dfmt($p['end_date'])) ?></small></td>
                        <td><b><?= h(peso($p['total_spend'])) ?></b><br><small>of <?= h(peso($p['budget'])) ?></small></td>
                        <td><div style="font-weight:800;font-size:.75rem;text-align:right;margin-bottom:2px"><?= (int)round($p['pct_v']) ?>%</div>
                            <div class="bar"><i class="<?= $p['late'] ? 'late' : '' ?>" style="width:<?= (float)$p['pct_v'] ?>%"></i></div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </section>

        <aside style="display:grid;gap:20px">
            <section class="panel">
                <h2>Contact details</h2>
                <p class="hint">Client contacts recorded on this client’s projects.</p>
                <?php if ($extra): ?>
                <dl class="kv"><?php foreach ($extra as $k => $v): ?><dt><?= h(nice(preg_replace('/^client_|^owner_/', '', (string)$k))) ?></dt><dd><?= h($v) ?></dd><?php endforeach; ?></dl>
                <?php endif; ?>
                <div class="people">
                    <div class="person"><div class="av c" aria-hidden="true"><?= h(user_initials($client)) ?></div>
                        <div><strong><?= h($client) ?></strong><span class="role">Client / owner</span></div></div>
                    <?php foreach ($people as $s): ?>
                    <div class="person"><div class="av" aria-hidden="true"><?= h(user_initials((string)$s['name'])) ?></div>
                        <div><strong><?= h($s['name']) ?></strong>
                            <span class="role"><?= h($s['role']) ?><?= $s['organization'] ? ' · ' . h($s['organization']) : '' ?></span>
                            <?php if ($s['phone'] || $s['email']): ?><div class="ct">
                                <?php if ($s['phone']): ?><a href="tel:<?= h(preg_replace('/[^0-9+]/', '', (string)$s['phone'])) ?>"><?= ico('phone') ?><?= h($s['phone']) ?></a><?php endif; ?>
                                <?php if ($s['email']): ?><a href="mailto:<?= h($s['email']) ?>"><?= ico('mail') ?><?= h($s['email']) ?></a><?php endif; ?>
                            </div><?php endif; ?>
                            <div class="role" style="margin-top:4px">On: <?= h(implode(', ', array_unique($s['projects']))) ?></div>
                        </div></div>
                    <?php endforeach; ?>
                </div>
                <?php if (!$people && !$extra): ?><p class="hint" style="margin:12px 0 0">No phone or email is on file yet. Add stakeholders from a project’s page and they will show up here.</p><?php endif; ?>
            </section>

            <section class="panel">
                <h2>Contracts &amp; permits</h2>
                <p class="hint">Paperwork filed under this client’s projects.</p>
                <?php if ($legal): ?><div class="docs">
                    <?php foreach ($legal as $f): ?>
                    <a class="doc" href="project_details.php?id=<?= (int)$f['project_id'] ?>&amp;file=<?= (int)$f['id'] ?>" target="_blank" rel="noopener">
                        <?= ico('file') ?>
                        <div><b><?= h($f['title']) ?></b><small><?= h($f['category'] === 'permit' ? 'Permit' : 'Contract') ?> · <?= h($f['project_code'] ?: $f['project_name']) ?> · <?= h(cd_bytes($f['size_bytes'])) ?></small></div>
                        <span class="go">Open</span>
                    </a>
                    <?php endforeach; ?>
                </div><?php else: ?><div class="empty" style="padding:16px">No contract or permit files uploaded yet.</div><?php endif; ?>
            </section>
        </aside>
    </div>
    <?php endif; ?>

    <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
</main>
</div>
</div>

<script>
(() => {
  const $ = s => document.querySelector(s);
  const side = $('#side'), scrim = $('#scrim'), menu = $('#menuBtn');
  if (side && scrim && menu) {
    const nav = o => { side.classList.toggle('open', o); scrim.classList.toggle('on', o); menu.setAttribute('aria-expanded', o); };
    menu.addEventListener('click', () => nav(!side.classList.contains('open')));
    scrim.addEventListener('click', () => nav(false));
    document.addEventListener('keydown', e => { if (e.key === 'Escape') nav(false); });
  }
})();
</script>
</body>
</html>