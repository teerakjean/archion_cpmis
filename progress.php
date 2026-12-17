<?php
/*
 * ARCHION Staff: Daily reports.
 * Staff work on ONE assigned project. They log a daily report (date, cumulative % complete, work accomplished,
 * issues), correct pending or rejected reports, and withdraw pending ones. The Project Manager reviews each report.
 * Entry points: progress.php | ?action=new[&date=YYYY-MM-DD] | ?action=edit&id=X | ?edit=X (legacy) | ?export=csv
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('staff');

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function peso($n): string { return '₱' . number_format((float)$n, 2); }
function rows(string $sql, array $args = []): array { $st = db()->prepare($sql); $st->execute($args); return $st->fetchAll(); }
function ago(?string $d): string { return $d ? date('M j', strtotime($d)) : ''; }
function ico(string $n): string { return admin_sidebar_ico($n); }
function staff_ok(string $href): bool { return $href !== '' && is_file(__DIR__ . '/' . strtok($href, '?#')); }
function staff_href(string $href): string { return staff_ok($href) ? 'href="' . h($href) . '"' : 'title="This page is not built yet"'; }
function ui_btn(string $href, string $label, string $cls = ''): string {
    return staff_ok($href) ? '<a class="btn ' . $cls . '" href="' . h($href) . '">' . h($label) . '</a>'
        : '<span class="btn line" style="opacity:.55;cursor:not-allowed" title="This page is not built yet">' . h($label) . '</span>';
}

function ui_pill(string $status): string {
    $tone = ['approved' => 'ok', 'completed' => 'ok', 'ongoing' => 'ok', 'pending' => 'warn', 'in_progress' => 'warn', 'rejected' => 'bad', 'cancelled' => 'bad'][$status] ?? '';
    return '<span class="pill ' . $tone . '">' . h(ucfirst(str_replace('_', ' ', $status))) . '</span>';
}
function ui_kpi(string $tone, string $label, $val, string $foot = '', ?float $meter = null, string $icon = ''): string {
    $m = $meter === null ? '' : '<div class="meter"><i style="width:' . max(0, min(100, $meter)) . '%"></i></div>';
    return "<div class=\"kpi $tone\"><div class=\"lbl\">" . h($label) . "</div><div class=\"val\">" . h($val) . "</div>$m<div class=\"foot\">" . h($foot) . '</div></div>';
}
function ui_tile(string $href, string $icon, $n, string $label): string {
    return '<a class="q' . ($n ? ' hot' : '') . '" href="' . h($href) . '">' . ico($icon) . '<div><b>' . (int)$n . '</b><span>' . h($label) . '</span></div></a>';
}
function ui_head(string $title, string $sub = '', string $href = '', string $link = 'View all'): string {
    return '<div class="card-head"><div><h2>' . h($title) . '</h2>' . ($sub ? '<p>' . h($sub) . '</p>' : '') . '</div>'
        . ($href && staff_ok($href) ? '<div class="head-r"><a class="view-all" href="' . h($href) . '">' . h($link) . '</a></div>' : '') . '</div>';
}
function ui_topbar(): string {
    return '<header class="topbar"><button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu">' . ico('menu')
        . '</button><div class="grow">' . h(date('l, F j, Y')) . '</div><button class="pillbtn" onclick="window.print()">Export</button></header>';
}
function ui_head_tags(string $title): string {
    return '<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . h($title) . ' | ARCHION</title>'
        . '<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet"><style>' . ui_css() . '</style>';
}
function ui_css(): string {
    return <<<'CSS'
:root{--lime:#C6E86B;--lime-d:#B3D84F;--forest:#0F2019;--ink:#111;--paper:#F6F6F4;--muted:#5d6560;--line:#e6e6e2;--err:#8a2a22;--err-bg:#fdf2f1;--warn:#8a5a00;--warn-bg:#fdf0d5;--ok-bg:#e6f1d2;--ok-ink:#2c4a14;--font:'Manrope',system-ui,sans-serif;--shadow-sm:0 2px 8px rgba(0,0,0,.03);--shadow-md:0 6px 20px rgba(0,0,0,.06)}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:var(--font);color:var(--ink);background:var(--paper);line-height:1.55;overflow-x:hidden}
a{color:inherit;text-decoration:none} svg{display:block} h1,h2{letter-spacing:-.03em;line-height:1.12}
CSS . admin_sidebar_css() . <<<'CSS'

.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .grow{flex:1;font-size:.86rem;font-weight:600;color:var(--muted)}
.pillbtn,.view-all{border:1px solid #dcdcd8;background:#fff;border-radius:999px;padding:7px 14px;font:700 .8rem var(--font);color:var(--ink)}
.btn{display:inline-flex;align-items:center;gap:8px;background:var(--lime);color:var(--ink);font-weight:700;font-size:.85rem;padding:10px 16px;border-radius:8px;transition:all .2s}
.btn:hover{background:var(--lime-d)} .btn svg{width:16px;height:16px} .btn.line{background:#fff;border:1px solid #dcdcd8}
.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}
.hello h1{font-size:clamp(1.7rem,3.2vw,2.4rem);font-weight:800}
.hello p{color:var(--muted);font-size:.92rem;margin-top:6px}
.msg{padding:14px 18px;font-size:.88rem;border-radius:6px;background:var(--warn-bg);border:1px solid #f4dfa7;border-left:4px solid #d9a21b;color:var(--warn)}
.msg.err{background:var(--err-bg);border-color:#f3c3bf;border-left-color:var(--err);color:var(--err)}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;min-width:0;box-shadow:var(--shadow-sm)}
.card-head{display:flex;justify-content:space-between;gap:12px;margin-bottom:16px}
.card-head h2{font-size:1.12rem;font-weight:800} .card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,200px),1fr));gap:16px}
.kpi{clip-path:polygon(0 0,calc(100% - 30px) 0,100% 30px,100% 100%,0 100%);display:flex;flex-direction:column;gap:6px;padding:22px}
.kpi.forest{background:var(--forest);color:#fff} .kpi.lime{background:var(--lime);color:var(--forest)} .kpi.white{background:#fff;border:1px solid var(--line)}
.kpi .lbl{font-size:.84rem;font-weight:700;opacity:.85}.kpi .val{font-size:clamp(2rem,3.2vw,2.6rem);font-weight:800;letter-spacing:-.03em;line-height:1.1}.kpi .foot{font-size:.78rem;opacity:.75}
.meter{height:8px;border-radius:999px;background:rgba(0,0,0,.1);overflow:hidden}.forest .meter{background:rgba(255,255,255,.16)}.meter i{display:block;height:100%;background:var(--lime);border-radius:999px}.card .meter i{background:#6f9a1f}
.queue{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px}
.q{display:flex;align-items:center;gap:14px;padding:16px;border:1px solid var(--line);border-radius:12px;background:var(--paper);transition:all .2s}
.q:hover{background:#fff;box-shadow:var(--shadow-sm)} .q svg{width:20px;height:20px;color:var(--muted)}
.q b{font-size:1.6rem;font-weight:800;line-height:1}.q span{display:block;font-size:.76rem;font-weight:600;color:var(--muted)}
.q.hot{background:var(--ok-bg);border-color:var(--lime-d)}
.split{display:grid;grid-template-columns:minmax(0,1.15fr) minmax(0,1fr);gap:20px}
.g3{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,300px),1fr));gap:20px}
.rows{display:grid;gap:14px}.row{display:flex;align-items:center;gap:12px;min-width:0}
.row .t{flex:1;min-width:0}.row .t strong{display:block;font-size:.9rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.row .t small{display:block;color:var(--muted);font-size:.76rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.row .r{text-align:right;font-size:.8rem;font-weight:700;flex:none}
.empty{color:var(--muted);font-size:.86rem;padding:8px 0}
.pill{display:inline-block;font-size:.72rem;font-weight:800;border-radius:999px;padding:2px 10px;background:#eee;color:#444}
.pill.ok{background:var(--ok-bg);color:var(--ok-ink)}.pill.warn{background:var(--warn-bg);color:var(--warn)}.pill.bad{background:var(--err-bg);color:var(--err)}
.acts{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,230px),1fr));gap:16px}
.act{display:grid;gap:10px;align-content:start}.act .ic{width:40px;height:40px;border-radius:8px;background:var(--forest);color:var(--lime);display:grid;place-items:center}.act .ic svg{width:20px;height:20px}
.act p{color:var(--muted);font-size:.84rem}.act .go{display:flex;gap:10px;flex-wrap:wrap}
.info{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:16px 24px}
.info div small{display:block;font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)}
.info div b{display:block;font-size:.92rem;font-weight:700;margin-top:2px;overflow-wrap:anywhere}
.tl{margin-top:18px}.tl .bar{height:10px;border-radius:999px;background:#eceee8;overflow:hidden}.tl .bar i{display:block;height:100%;background:#6f9a1f;border-radius:999px}
.tl .ends{display:flex;justify-content:space-between;font-size:.74rem;color:var(--muted);margin-top:6px;font-weight:600}
.trend{display:flex;align-items:flex-end;gap:10px;height:150px;padding-top:8px}
.trend .col{flex:1;min-width:0;display:flex;flex-direction:column;justify-content:flex-end;align-items:center;gap:6px;height:100%}
.trend .col i{display:block;width:100%;max-width:44px;background:var(--lime-d);border-radius:6px 6px 0 0;min-height:4px}
.trend .col b{font-size:.74rem;font-weight:800}.trend .col span{font-size:.68rem;color:var(--muted);font-weight:600}
.msg a{font-weight:800;text-decoration:underline;margin-left:6px}
.msg.info-msg{background:#eef5fb;border-color:#c9ddee;border-left-color:#3a7ab8;color:#1d4468}
.note{font-size:.84rem;color:var(--muted)} .note b{color:var(--ink)}
.dot{display:inline-block;width:8px;height:8px;border-radius:50%;background:#d9a21b;margin-right:6px}
.page-head{display:flex;justify-content:space-between;align-items:flex-end;gap:16px;flex-wrap:wrap}
.page-head h1{font-size:clamp(1.7rem,3.2vw,2.4rem);font-weight:800}.page-head p{color:var(--muted);font-size:.92rem;margin-top:6px;max-width:62ch}
.page-head .go{display:flex;gap:10px;flex-wrap:wrap}
button.btn{border:0;font-family:var(--font);cursor:pointer}button.btn.line{border:1px solid #dcdcd8}
.btn.sm{padding:7px 12px;font-size:.78rem}.btn.danger{background:var(--err-bg);color:var(--err);border:1px solid #f3c3bf}
.msg.ok{background:var(--ok-bg);border-color:#cfe3a8;border-left-color:#6f9a1f;color:var(--ok-ink)}.msg ul{margin:6px 0 0 18px}
.kpi[data-filter]{cursor:pointer}.kpi.kpi-active .lbl::after{content:' \25CF';color:#6f9a1f}
.week{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:8px}
.day{display:grid;gap:4px;justify-items:center;padding:10px 4px;border:1px solid var(--line);border-radius:12px;background:var(--paper);font-size:.74rem;font-weight:700;color:var(--muted)}
.day b{font-size:1.05rem;color:var(--ink)}.day i{width:10px;height:10px;border-radius:50%;background:#d7d9d3}
.day.approved i{background:#6f9a1f}.day.pending i{background:#d9a21b}.day.rejected i{background:var(--err)}
.day.today{border-color:var(--forest)}.day.miss{border-style:dashed}a.day:hover{background:#fff}
.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}.f{display:grid;gap:6px;align-content:start}.f.full{grid-column:1/-1}
.f label{font-size:.8rem;font-weight:800}.f label small{font-weight:600;color:var(--muted)}
.f input,.f textarea{font:500 .92rem var(--font);padding:11px 13px;border:1px solid #d6d8d2;border-radius:10px;background:#fff;width:100%}
.f textarea{min-height:120px;resize:vertical}.f input:focus,.f textarea:focus{outline:3px solid var(--lime-d);outline-offset:1px}
.hint{font-size:.76rem;color:var(--muted)}.form-actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:18px}
.ctx{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px}.chip{font-size:.76rem;font-weight:600;padding:5px 12px;border-radius:999px;background:var(--paper);border:1px solid var(--line)}
.remark{padding:10px 14px;font-size:.82rem;border-radius:8px;background:var(--err-bg);border-left:4px solid var(--err);color:var(--err)}
.remark.ok{background:var(--ok-bg);border-left-color:#6f9a1f;color:var(--ok-ink)}
.controls{display:flex;gap:12px;flex-wrap:wrap;align-items:center;justify-content:space-between}
.search{position:relative;flex:1;min-width:220px;max-width:380px}.search svg{position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--muted)}
.search input{width:100%;padding:10px 12px 10px 36px;border:1px solid #dcdcd8;border-radius:999px;font:500 .86rem var(--font);background:#fff}
.fg{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.tabs{display:flex;gap:4px;background:#fff;border:1px solid var(--line);border-radius:999px;padding:3px}
.tab{border:0;background:none;padding:6px 14px;border-radius:999px;font:700 .78rem var(--font);color:var(--muted);cursor:pointer}.tab.active{background:var(--forest);color:var(--lime)}
.sel{padding:8px 12px;border:1px solid #dcdcd8;border-radius:999px;background:#fff;font:700 .78rem var(--font)}
.vs{display:flex;gap:4px}.vb{width:36px;height:36px;border-radius:10px;border:1px solid #dcdcd8;background:#fff;display:grid;place-items:center;cursor:pointer}.vb.active{background:var(--forest);color:var(--lime)}
.rgrid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,340px),1fr));gap:16px}
.rcard{background:#fff;border:1px solid var(--line);border-radius:16px;overflow:hidden;display:grid;align-content:start;box-shadow:var(--shadow-sm)}
.stripe{height:5px;background:#d7d9d3}.stripe.approved{background:#6f9a1f}.stripe.pending{background:#d9a21b}.stripe.rejected{background:var(--err)}
.rcard .body{padding:18px;display:grid;gap:12px}
.rc-top{display:flex;justify-content:space-between;gap:10px;align-items:flex-start}.rc-top h3{font-size:1rem;font-weight:800}.rc-top small{color:var(--muted);font-size:.76rem}
.rc-txt{font-size:.86rem;color:#333;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
.stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px}.stats div{background:var(--paper);border-radius:10px;padding:8px 10px}
.stats span{display:block;font-size:.68rem;font-weight:700;color:var(--muted)}.stats b{font-size:.9rem}.up{color:var(--ok-ink);font-weight:800}
details.more summary{cursor:pointer;font-size:.78rem;font-weight:800;color:var(--muted)}details.more p{font-size:.84rem;margin-top:8px;white-space:pre-line}
.ra{display:flex;gap:8px;flex-wrap:wrap}.ra .btn svg{width:14px;height:14px}
.tw{background:#fff;border:1px solid var(--line);border-radius:16px;overflow:hidden}.tscroll{overflow-x:auto}
table.tb{width:100%;border-collapse:collapse;font-size:.86rem}
.tb th{text-align:left;font-size:.72rem;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);padding:12px 16px;border-bottom:1px solid var(--line);background:#fafaf8;white-space:nowrap}
.tb td{padding:12px 16px;border-bottom:1px solid var(--line);vertical-align:top}.tb tr:last-child td{border-bottom:0}
.tb .sub{display:block;color:var(--muted);font-size:.76rem;max-width:40ch;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.pg{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;font-size:.8rem;color:var(--muted)}
.pgb{display:flex;gap:4px}.pgb button{min-width:32px;height:32px;border:1px solid #dcdcd8;background:#fff;border-radius:8px;font:700 .78rem var(--font);cursor:pointer}
.pgb button.active{background:var(--forest);color:var(--lime)}.pgb button:disabled{opacity:.4;cursor:default}
.toast{position:fixed;bottom:20px;left:50%;transform:translateX(-50%);background:var(--forest);color:var(--lime);padding:10px 16px;border-radius:8px;font-size:.82rem;font-weight:700;z-index:99}
[hidden]{display:none!important}
@media(max-width:640px){.form-grid{grid-template-columns:1fr}.stats{grid-template-columns:repeat(2,1fr)}}
@media print{.controls,.form-card,.ra,.pg,.page-head .go{display:none}}
@media(max-width:1100px){.split{grid-template-columns:minmax(0,1fr)}}
@media print{.side,.topbar,.scrim{display:none}.app{display:block}}
CSS;
}

require_once __DIR__ . '/_sidebar.php';

function fdate(?string $d): string { return $d ? date('M j, Y', strtotime($d)) : '—'; }
function qty($v): string { return rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.') ?: '0'; }
function flash_go(string $type, string $msg, string $to = 'progress.php') { $_SESSION['flash_progress'] = [$type, $msg]; header('Location: ' . $to); exit; }
function prog_audit(int $uid, string $action, int $rid, string $remarks): void {
    try {
        db()->prepare("INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks, ip_address) VALUES (?, ?, 'progress_reports', ?, ?, ?)")
            ->execute([$uid, $action, $rid, mb_substr($remarks, 0, 250), $_SERVER['REMOTE_ADDR'] ?? null]);
    } catch (Throwable $e) { error_log('[ARCHION staff progress] audit: ' . $e->getMessage()); }
}
function pico(string $n): string {
    static $p = [
        'plus'   => '<path d="M12 5v14M5 12h14"/>',
        'search' => '<circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/>',
        'grid'   => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>',
        'list'   => '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
        'edit'   => '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.1 2.1 0 0 1 3 3L12 15l-4 1 1-4z"/>',
        'trash'  => '<path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6M10 11v6M14 11v6"/>',
        'copy'   => '<rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
        'check'  => '<path d="M20 6L9 17l-5-5"/>',
        'warn'   => '<path d="M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0zM12 9v4M12 17h.01"/>',
        'down'   => '<path d="M12 3v12m0 0l-4-4m4 4l4-4M4 21h16"/>',
    ];
    return '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
}
function ui_kpi_f(string $tone, string $label, $val, string $foot, string $filter, ?float $meter = null): string {
    $m = $meter === null ? '' : '<div class="meter"><i style="width:' . max(0, min(100, $meter)) . '%"></i></div>';
    return '<div class="kpi ' . $tone . '" data-filter="' . h($filter) . '" role="button" tabindex="0"><div class="lbl">' . h($label) . '</div><div class="val">' . h($val) . '</div>' . $m . '<div class="foot">' . h($foot) . '</div></div>';
}

$uid  = (int)$user['id'];
$today = date('Y-m-d');
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['csrf_progress'])) $_SESSION['csrf_progress'] = bin2hex(random_bytes(32));
$csrf  = $_SESSION['csrf_progress'];
$flash = $_SESSION['flash_progress'] ?? null;
unset($_SESSION['flash_progress']);

$dbError = false;
$errors = [];
$proj = $base = $editRow = null;
$canReport = false;
$ctx = ['workers' => 0, 'materials' => 0, 'tasks' => []];
$rows = [];
$counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
$cnt = ['progress' => 0, 'materials' => 0, 'equipment' => 0, 'expenses' => 0];
$reqNew = ($_GET['action'] ?? '') === 'new';
$form = ['report_date' => $today, 'percentage_complete' => '', 'work_accomplished' => '', 'issues_encountered' => ''];
$qd = (string)($_GET['date'] ?? '');
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $qd) && $qd <= $today) $form['report_date'] = $qd;

try {
    $pdo = db();
    $proj = rows("SELECT p.id, p.project_name, p.project_code, p.status, p.start_date, p.end_date
        FROM project_staff ps JOIN projects p ON p.id=ps.project_id WHERE ps.user_id=? AND ps.status='active' LIMIT 1", [$uid])[0] ?? null;
    $pid = $proj ? (int)$proj['id'] : 0;
    $canReport = $proj && $proj['status'] === 'ongoing';

    if ($proj) {
        $base = rows("SELECT percentage_complete AS pct, report_date FROM progress_reports WHERE project_id=? AND status='approved' ORDER BY report_date DESC, id DESC LIMIT 1", [$pid])[0] ?? null;
        $ctx['workers']   = (int)rows("SELECT COUNT(*) AS n FROM project_assignments WHERE project_id=? AND status='active' AND ended_date IS NULL", [$pid])[0]['n'];
        $ctx['materials'] = (int)rows("SELECT COUNT(*) AS n FROM material_consumption WHERE project_id=? AND date_used=? AND status='recorded'", [$pid, $today])[0]['n'];
        $ctx['tasks']     = rows("SELECT task_name FROM work_schedules WHERE project_id=? AND status='in_progress' ORDER BY end_date LIMIT 4", [$pid]);
        if ($base && $form['percentage_complete'] === '') $form['percentage_complete'] = qty($base['pct']);
    }

    /* Which report (if any) is being corrected? Pending and rejected reports can be edited. */
    $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
    $editId = $isPost ? (int)($_POST['id'] ?? 0) : ((($_GET['action'] ?? '') === 'edit' || isset($_GET['edit'])) ? (int)($_GET['id'] ?? $_GET['edit'] ?? 0) : 0);
    if ($editId > 0 && (!$isPost || ($_POST['do'] ?? 'save') === 'save')) {
        $editRow = rows("SELECT * FROM progress_reports WHERE id=? AND submitted_by=? AND status IN ('pending','rejected')", [$editId, $uid])[0] ?? null;
        if ($editRow && !($canReport && (int)$editRow['project_id'] === $pid)) $editRow = null;
        if ($editRow) {
            $form = ['report_date' => $editRow['report_date'], 'percentage_complete' => qty($editRow['percentage_complete']),
                     'work_accomplished' => $editRow['work_accomplished'], 'issues_encountered' => (string)$editRow['issues_encountered']];
        } elseif (!$isPost) {
            flash_go('err', 'That report cannot be edited. Only pending or rejected reports on your ongoing project can be changed.');
        }
    }

    if ($isPost) {
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) flash_go('err', 'Your session expired. Please try again.');
        $do = (string)($_POST['do'] ?? 'save');

        if ($do === 'withdraw') {
            $st = $pdo->prepare("DELETE FROM progress_reports WHERE id=? AND submitted_by=? AND status='pending'");
            $st->execute([$editId, $uid]);
            if ($st->rowCount()) { prog_audit($uid, 'Progress report withdrawn', $editId, 'Withdrawn by the submitter while pending'); flash_go('ok', 'Report withdrawn.'); }
            flash_go('err', 'Only pending reports can be withdrawn.');
        }

        foreach (array_keys($form) as $f) $form[$f] = trim((string)($_POST[$f] ?? ''));
        if ($editId > 0 && !$editRow) $errors[] = 'That report can no longer be edited.';
        if (!$canReport) $errors[] = 'You need an assigned ongoing project before you can submit a report.';

        $dt = DateTime::createFromFormat('Y-m-d', $form['report_date']);
        if (!$dt || $dt->format('Y-m-d') !== $form['report_date']) $errors[] = 'Enter a valid report date.';
        elseif ($form['report_date'] > $today) $errors[] = 'The report date cannot be in the future.';
        elseif ($proj && $proj['start_date'] && $form['report_date'] < $proj['start_date']) $errors[] = 'The report date is before the project start date (' . fdate($proj['start_date']) . ').';

        if ($form['work_accomplished'] === '') $errors[] = 'Describe the work accomplished.';
        elseif (mb_strlen($form['work_accomplished']) > 2000) $errors[] = 'Work accomplished must be 2000 characters or fewer.';
        if (mb_strlen($form['issues_encountered']) > 1000) $errors[] = 'Issues must be 1000 characters or fewer.';

        $pct = null;
        if ($form['percentage_complete'] === '' || !is_numeric($form['percentage_complete']) || (float)$form['percentage_complete'] < 0 || (float)$form['percentage_complete'] > 100) {
            $errors[] = 'Percentage complete must be a number from 0 to 100.';
        } else {
            $pct = round((float)$form['percentage_complete'], 2);
            if ($base && $form['report_date'] >= $base['report_date'] && $pct < (float)$base['pct']) {
                $errors[] = 'Percentage complete is cumulative for the whole project. It cannot be lower than the last approved report (' . qty($base['pct']) . '%).';
            }
        }
        if ($canReport && !$errors) {
            $dup = (int)rows("SELECT COUNT(*) AS n FROM progress_reports WHERE project_id=? AND submitted_by=? AND report_date=? AND id<>?",
                [$pid, $uid, $form['report_date'], $editRow ? (int)$editRow['id'] : 0])[0]['n'];
            if ($dup) $errors[] = 'You already have a report for ' . fdate($form['report_date']) . '. Edit that one instead (use Edit on a pending or rejected report).';
        }

        if (!$errors) {
            if ($editRow) {
                $pdo->prepare("UPDATE progress_reports SET report_date=?, work_accomplished=?, percentage_complete=?, issues_encountered=?, status='pending',
                        reviewed_by=NULL, reviewed_at=NULL, remarks=NULL WHERE id=? AND submitted_by=? AND status IN ('pending','rejected')")
                    ->execute([$form['report_date'], $form['work_accomplished'], $pct, $form['issues_encountered'] ?: null, (int)$editRow['id'], $uid]);
                $rid = (int)$editRow['id'];
                prog_audit($uid, 'Progress report resubmitted', $rid, 'Report for ' . $form['report_date'] . ($editRow['remarks'] ? ' (previous remark: ' . $editRow['remarks'] . ')' : ''));
                flash_go('ok', 'Report updated and sent for review again.');
            }
            $pdo->prepare("INSERT INTO progress_reports (project_id, submitted_by, report_date, work_accomplished, percentage_complete, issues_encountered, status) VALUES (?, ?, ?, ?, ?, ?, 'pending')")
                ->execute([$pid, $uid, $form['report_date'], $form['work_accomplished'], $pct, $form['issues_encountered'] ?: null]);
            $rid = (int)$pdo->lastInsertId();
            prog_audit($uid, 'Progress report submitted', $rid, 'Report for ' . $form['report_date'] . ' at ' . $pct . '%');
            flash_go('ok', 'Report submitted. Your Project Manager will review it.');
        }
    }

    $rows = rows("SELECT pr.id, pr.project_id, pr.report_date, pr.work_accomplished, pr.percentage_complete, pr.issues_encountered, pr.status, pr.remarks, pr.created_at, pr.reviewed_at,
            p.project_name, rv.full_name AS reviewer,
            (SELECT COUNT(*) FROM project_assignments pa WHERE pa.project_id=pr.project_id AND pa.assigned_date<=pr.report_date AND (pa.ended_date IS NULL OR pa.ended_date>=pr.report_date)) AS workers,
            (SELECT COUNT(*) FROM material_consumption mc WHERE mc.project_id=pr.project_id AND mc.date_used=pr.report_date AND mc.status='recorded') AS mats
        FROM progress_reports pr JOIN projects p ON p.id=pr.project_id LEFT JOIN users rv ON rv.id=pr.reviewed_by
        WHERE pr.submitted_by=? ORDER BY pr.report_date DESC, pr.id DESC LIMIT 500", [$uid]);

    foreach (['materials' => ['material_requests', 'requested_by'], 'equipment' => ['equipment_requests', 'requested_by'], 'expenses' => ['expenses', 'submitted_by']] as $k => [$t, $c]) {
        $cnt[$k] = (int)rows("SELECT COUNT(*) AS n FROM $t WHERE $c=? AND status='pending'", [$uid])[0]['n'];
    }
} catch (Throwable $e) {
    $dbError = true;
    error_log('[ARCHION staff progress] ' . $e->getMessage());
}

/* Change versus the previous report on the same project, and totals. */
$prevPct = [];
for ($i = count($rows) - 1; $i >= 0; $i--) {
    $pj = $rows[$i]['project_id'];
    $rows[$i]['gain'] = isset($prevPct[$pj]) ? (float)$rows[$i]['percentage_complete'] - $prevPct[$pj] : null;
    $prevPct[$pj] = (float)$rows[$i]['percentage_complete'];
    if (isset($counts[$rows[$i]['status']])) $counts[$rows[$i]['status']]++;
}
$cnt['progress'] = $counts['pending'];
$total = count($rows);
$multiProject = count(array_unique(array_column($rows, 'project_id'))) > 1;

/* CSV export of the Staff member's own reports. */
if (!$dbError && ($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="my-daily-reports-' . $today . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $safe = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : (string)$v;
    fputcsv($out, ['Report date', 'Project', 'Cumulative %', 'Status', 'Work accomplished', 'Issues', 'Reviewer', 'Reviewed', 'Remarks', 'Submitted']);
    foreach ($rows as $r) fputcsv($out, [$r['report_date'], $safe($r['project_name']), qty($r['percentage_complete']), $r['status'], $safe($r['work_accomplished']), $safe($r['issues_encountered']), $safe($r['reviewer']), $r['reviewed_at'], $safe($r['remarks']), $r['created_at']]);
    fclose($out);
    exit;
}

/* Last 7 days strip. */
$byDate = [];
foreach ($rows as $r) {
    $rank = ['approved' => 3, 'pending' => 2, 'rejected' => 1];
    if (!isset($byDate[$r['report_date']]) || $rank[$r['status']] > $rank[$byDate[$r['report_date']]]) $byDate[$r['report_date']] = $r['status'];
}
$week = [];
for ($i = 6; $i >= 0; $i--) { $dd = date('Y-m-d', strtotime("-$i day")); $week[] = [$dd, $byDate[$dd] ?? null]; }
$missed = count(array_filter($week, fn($w) => $w[1] === null));
$reportedToday = isset($byDate[$today]);

$isEdit   = (bool)$editRow;
$showForm = $canReport && ($isEdit || (bool)$errors || $reqNew || (!$rows && !$dbError));
$latest   = $base ? (float)$base['pct'] : 0.0;
?>
<!DOCTYPE html>
<html lang="en">
<head><?= ui_head_tags('Daily reports') ?></head>
<body>
<div class="app">
<?php staff_sidebar_render($user, $cnt); ?>
<div class="main">
<?= ui_topbar() ?>
<main class="content">
    <section class="page-head">
        <div>
            <h1>Daily reports</h1>
            <p>Record what was done on site each day. Your Project Manager reviews every report before it counts toward project progress.</p>
        </div>
        <div class="go">
            <?php if ($rows): ?><a class="btn line" href="?export=csv"><?= pico('down') ?>Export CSV</a><?php endif; ?>
            <?php if ($canReport): ?><button class="btn" id="newBtn" type="button"><?= pico('plus') ?>New report</button><?php endif; ?>
        </div>
    </section>

    <?php if ($flash): ?><div class="msg <?= $flash[0] === 'ok' ? 'ok' : 'err' ?>" role="<?= $flash[0] === 'ok' ? 'status' : 'alert' ?>"><?= h($flash[1]) ?></div><?php endif; ?>
    <?php if ($dbError): ?><div class="msg err" role="alert"><strong>Some information could not be loaded.</strong> Refresh the page, or contact the administrator if this keeps happening.</div><?php endif; ?>
    <?php if ($errors): ?><div class="msg err" role="alert"><strong>Please fix the following:</strong><ul><?php foreach ($errors as $er): ?><li><?= h($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <?php if (!$proj && !$dbError): ?><div class="msg"><strong>No project is assigned to you yet.</strong> Ask your Project Manager to assign you before submitting reports.</div><?php endif; ?>
    <?php if ($proj && !$canReport): ?><div class="msg"><strong><?= h($proj['project_name']) ?> is <?= h(str_replace('_', ' ', $proj['status'])) ?>.</strong> Daily reports can only be submitted while the project is ongoing. You can still review your past reports below.</div><?php endif; ?>
    <?php if ($canReport && !$reportedToday && !$showForm): ?><div class="msg"><strong>Today's report is not submitted yet.</strong> <a href="?action=new" style="font-weight:800;text-decoration:underline">Log it now</a></div><?php endif; ?>

    <section class="kpis" aria-label="Report summary">
        <?= ui_kpi_f('white', 'Total reports', $total, $proj ? $proj['project_name'] : 'No project', 'all') ?>
        <?= ui_kpi_f('white', 'Pending review', $counts['pending'], 'Waiting for your Project Manager', 'pending') ?>
        <?= ui_kpi_f('white', 'Approved', $counts['approved'], 'Counted toward progress', 'approved') ?>
        <?= ui_kpi_f($counts['rejected'] ? 'lime' : 'white', 'Rejected', $counts['rejected'], 'Read the remarks, then correct', 'rejected') ?>
        <?= ui_kpi('forest', 'Project progress', qty($latest) . '%', $base ? 'Approved ' . fdate($base['report_date']) : 'No approved report yet', $latest) ?>
    </section>

    <?php if ($canReport): ?>
    <section class="card">
        <?= ui_head('Last 7 days', $missed ? $missed . ' day' . ($missed === 1 ? '' : 's') . ' without a report. Tap a gap to fill it in.' : 'A report exists for every day this week.') ?>
        <div class="week">
        <?php foreach ($week as [$dd, $stt]): $isT = $dd === $today; $cls = 'day ' . ($stt ?: 'miss') . ($isT ? ' today' : ''); ?>
            <?php if ($stt === null): ?>
                <a class="<?= $cls ?>" href="?action=new&amp;date=<?= h($dd) ?>" title="No report. Add one"><span><?= h(date('D', strtotime($dd))) ?></span><b><?= h(date('j', strtotime($dd))) ?></b><i></i></a>
            <?php else: ?>
                <div class="<?= $cls ?>" title="<?= h(ucfirst($stt)) ?>"><span><?= h(date('D', strtotime($dd))) ?></span><b><?= h(date('j', strtotime($dd))) ?></b><i></i></div>
            <?php endif; ?>
        <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($canReport): ?>
    <section class="card form-card" id="formCard" <?= $showForm ? '' : 'hidden' ?>>
        <div class="card-head">
            <div><h2><?= $isEdit ? 'Correct and resubmit' : 'New daily report' ?></h2>
            <p><?= h($proj['project_name']) ?> · <?= $isEdit ? 'Saving sends it back to the review queue.' : 'It stays pending until your Project Manager reviews it.' ?></p></div>
            <div class="head-r"><?php if ($isEdit): ?><a class="btn line sm" href="progress.php">Cancel</a><?php else: ?><button class="btn line sm" type="button" id="hideForm">Close</button><?php endif; ?></div>
        </div>
        <?php if ($isEdit && $editRow['status'] === 'rejected' && $editRow['remarks']): ?><div class="remark" style="margin-bottom:16px"><strong>Reviewer remarks:</strong> <?= h($editRow['remarks']) ?></div><?php endif; ?>
        <div class="ctx">
            <span class="chip">Workers on site: <b><?= (int)$ctx['workers'] ?></b></span>
            <span class="chip">Materials logged today: <b><?= (int)$ctx['materials'] ?></b></span>
            <?php foreach ($ctx['tasks'] as $t): ?><span class="chip">In progress: <b><?= h(mb_strimwidth($t['task_name'], 0, 32, '…')) ?></b></span><?php endforeach; ?>
        </div>
        <form method="post" action="progress.php#formCard" novalidate>
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="do" value="save">
            <?php if ($isEdit): ?><input type="hidden" name="id" value="<?= (int)$editRow['id'] ?>"><?php endif; ?>
            <div class="form-grid">
                <div class="f"><label for="report_date">Report date</label>
                    <input type="date" id="report_date" name="report_date" required max="<?= h($today) ?>"<?= $proj['start_date'] ? ' min="' . h($proj['start_date']) . '"' : '' ?> value="<?= h($form['report_date']) ?>"></div>
                <div class="f"><label for="percentage_complete">Project complete (%)</label>
                    <input type="number" id="percentage_complete" name="percentage_complete" required min="<?= $base ? h(qty($base['pct'])) : 0 ?>" max="100" step="0.01" inputmode="decimal" value="<?= h($form['percentage_complete']) ?>">
                    <span class="hint">Cumulative for the whole project.<?= $base ? ' Last approved: ' . h(qty($base['pct'])) . '% on ' . h(fdate($base['report_date'])) . '.' : '' ?></span></div>
                <div class="f full"><label for="work_accomplished">Work accomplished</label>
                    <textarea id="work_accomplished" name="work_accomplished" maxlength="2000" required placeholder="e.g. Completed rebar tying for level 5 slab; started the pour (60%)"><?= h($form['work_accomplished']) ?></textarea>
                    <span class="hint" style="text-align:right"><span data-count="work_accomplished">0</span> / 2000</span></div>
                <div class="f full"><label for="issues_encountered">Issues encountered <small>(optional: delays, safety, shortages, weather)</small></label>
                    <textarea id="issues_encountered" name="issues_encountered" maxlength="1000" style="min-height:84px"><?= h($form['issues_encountered']) ?></textarea>
                    <span class="hint" style="text-align:right"><span data-count="issues_encountered">0</span> / 1000</span></div>
            </div>
            <div class="form-actions"><button class="btn" type="submit"><?= pico($isEdit ? 'check' : 'plus') ?><?= $isEdit ? 'Save and resubmit' : 'Submit report' ?></button></div>
        </form>
    </section>
    <?php endif; ?>

    <section class="controls" aria-label="Report controls">
        <div class="search"><?= pico('search') ?><input type="text" id="q" placeholder="Search work or issues…" aria-label="Search reports"></div>
        <div class="fg">
            <div class="tabs">
                <button type="button" class="tab active" data-filter="all">All</button>
                <button type="button" class="tab" data-filter="pending">Pending</button>
                <button type="button" class="tab" data-filter="approved">Approved</button>
                <button type="button" class="tab" data-filter="rejected">Rejected</button>
            </div>
            <?php if ($multiProject): ?>
            <select class="sel" id="projSel" aria-label="Project"><option value="0">All projects</option>
                <?php foreach (array_unique(array_map(fn($r) => $r['project_id'] . '|' . $r['project_name'], $rows)) as $pp): [$a, $b] = explode('|', $pp, 2); ?><option value="<?= (int)$a ?>"><?= h($b) ?></option><?php endforeach; ?>
            </select><?php endif; ?>
            <select class="sel" id="sortSel" aria-label="Sort">
                <option value="date_desc">Newest first</option><option value="date_asc">Oldest first</option>
                <option value="pct_desc">Highest %</option><option value="pct_asc">Lowest %</option>
            </select>
            <div class="vs"><button class="vb active" type="button" id="vGrid" aria-label="Card view"><?= pico('grid') ?></button><button class="vb" type="button" id="vList" aria-label="Table view"><?= pico('list') ?></button></div>
        </div>
    </section>

    <?php if (!$rows && !$dbError): ?><div class="card empty"><strong>No reports yet.</strong> Your daily reports will appear here after you submit them.</div><?php endif; ?>

    <section class="rgrid" id="gridView">
    <?php foreach ($rows as $r):
        $rid = (int)$r['id']; $pc = max(0, min(100, (float)$r['percentage_complete']));
        $editable = $canReport && (int)$r['project_id'] === ($pid ?? 0) && in_array($r['status'], ['pending', 'rejected'], true);
        $long = mb_strlen((string)$r['work_accomplished']) > 150 || $r['issues_encountered'];
    ?>
        <article class="rcard item" data-text="<?= h(mb_strtolower($r['work_accomplished'] . ' ' . $r['issues_encountered'] . ' ' . $r['project_name'])) ?>" data-status="<?= h($r['status']) ?>" data-pid="<?= (int)$r['project_id'] ?>" data-date="<?= h($r['report_date']) ?>" data-pct="<?= h($pc) ?>">
            <div class="stripe <?= h($r['status']) ?>"></div>
            <div class="body">
                <div class="rc-top"><div><h3><?= h(fdate($r['report_date'])) ?></h3><small><?= h($r['project_name']) ?> · #PRG-<?= str_pad((string)$rid, 4, '0', STR_PAD_LEFT) ?></small></div><?= ui_pill($r['status']) ?></div>
                <p class="rc-txt"><?= h($r['work_accomplished']) ?></p>
                <div class="meter"><i style="width:<?= $pc ?>%"></i></div>
                <div class="stats">
                    <div><span>Complete</span><b><?= h(qty($r['percentage_complete'])) ?>%</b></div>
                    <div><span>Change</span><b class="up"><?= $r['gain'] === null ? '—' : ($r['gain'] >= 0 ? '+' : '') . qty($r['gain']) . '%' ?></b></div>
                    <div><span>Workers</span><b><?= (int)$r['workers'] ?></b></div>
                    <div><span>Materials</span><b><?= (int)$r['mats'] ?></b></div>
                </div>
                <?php if ($long): ?><details class="more"><summary>Full details</summary>
                    <p><strong>Work accomplished</strong><br><?= h($r['work_accomplished']) ?></p>
                    <?php if ($r['issues_encountered']): ?><p><strong>Issues</strong><br><?= h($r['issues_encountered']) ?></p><?php endif; ?></details><?php endif; ?>
                <?php if ($r['status'] === 'rejected'): ?><div class="remark"><strong>Rejected<?= $r['reviewer'] ? ' by ' . h($r['reviewer']) : '' ?>:</strong> <?= h($r['remarks'] ?: 'No remarks left') ?></div>
                <?php elseif ($r['status'] === 'approved' && ($r['remarks'] || $r['reviewer'])): ?><div class="remark ok"><strong>Approved<?= $r['reviewer'] ? ' by ' . h($r['reviewer']) : '' ?><?= $r['reviewed_at'] ? ' · ' . h(ago($r['reviewed_at'])) : '' ?>.</strong> <?= h($r['remarks']) ?></div><?php endif; ?>
                <div class="ra">
                    <?php if ($editable): ?><a class="btn line sm" href="?action=edit&amp;id=<?= $rid ?>#formCard"><?= pico('edit') ?><?= $r['status'] === 'rejected' ? 'Correct' : 'Edit' ?></a><?php endif; ?>
                    <?php if ($r['status'] === 'pending'): ?>
                    <form method="post" action="progress.php" onsubmit="return confirm('Withdraw this pending report? This cannot be undone.')" style="display:inline">
                        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="withdraw"><input type="hidden" name="id" value="<?= $rid ?>">
                        <button class="btn sm danger" type="submit"><?= pico('trash') ?>Withdraw</button></form><?php endif; ?>
                    <button class="btn line sm" type="button" onclick="copyId(<?= $rid ?>)"><?= pico('copy') ?>Copy ID</button>
                </div>
            </div>
        </article>
    <?php endforeach; ?>
    </section>

    <section class="tw" id="listView" hidden><div class="tscroll">
        <table class="tb"><thead><tr><th>Date</th><th>Work accomplished</th><th>Complete</th><th>Change</th><th>Workers</th><th>Status</th><th>Reviewer</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $rid = (int)$r['id']; $pc = max(0, min(100, (float)$r['percentage_complete']));
            $editable = $canReport && (int)$r['project_id'] === ($pid ?? 0) && in_array($r['status'], ['pending', 'rejected'], true); ?>
            <tr class="item" data-text="<?= h(mb_strtolower($r['work_accomplished'] . ' ' . $r['issues_encountered'] . ' ' . $r['project_name'])) ?>" data-status="<?= h($r['status']) ?>" data-pid="<?= (int)$r['project_id'] ?>" data-date="<?= h($r['report_date']) ?>" data-pct="<?= h($pc) ?>">
                <td style="white-space:nowrap"><strong><?= h(fdate($r['report_date'])) ?></strong><span class="sub">#PRG-<?= str_pad((string)$rid, 4, '0', STR_PAD_LEFT) ?></span></td>
                <td><span class="sub" style="max-width:46ch"><?= h($r['work_accomplished']) ?></span><?php if ($r['status'] === 'rejected'): ?><span class="sub" style="color:var(--err)">Remark: <?= h($r['remarks'] ?: 'none') ?></span><?php endif; ?></td>
                <td style="white-space:nowrap"><?= h(qty($r['percentage_complete'])) ?>%</td>
                <td class="up" style="white-space:nowrap"><?= $r['gain'] === null ? '—' : ($r['gain'] >= 0 ? '+' : '') . qty($r['gain']) . '%' ?></td>
                <td><?= (int)$r['workers'] ?></td>
                <td><?= ui_pill($r['status']) ?></td>
                <td><?= h($r['reviewer'] ?: '—') ?></td>
                <td style="white-space:nowrap;text-align:right"><?php if ($editable): ?><a class="view-all" href="?action=edit&amp;id=<?= $rid ?>#formCard"><?= $r['status'] === 'rejected' ? 'Correct' : 'Edit' ?></a><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div></section>

    <?php if ($rows): ?>
    <div class="pg" id="pager"><span id="pgInfo"></span><div class="pgb" id="pgBtns"></div></div>
    <p class="empty" id="noMatch" hidden>No reports match your filters.</p>
    <?php endif; ?>
</main>
</div>
</div>
<script>
(() => {
    const $ = (s, r = document) => r.querySelector(s), $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
    const card = $('#formCard'), per = 9;
    let filter = 'all', page = 1, view = 'grid';

    /* form show / hide */
    $('#newBtn')?.addEventListener('click', () => { if (!card) return; card.hidden = false; card.scrollIntoView({ behavior: 'smooth', block: 'start' }); setTimeout(() => $('input,textarea', card)?.focus(), 300); });
    $('#hideForm')?.addEventListener('click', () => { card.hidden = true; });
    if (card && !card.hidden && /action=(new|edit)|edit=/.test(location.search)) card.scrollIntoView({ block: 'start' });

    /* character counters */
    $$('[data-count]').forEach(c => { const t = document.getElementById(c.dataset.count); if (!t) return; const u = () => c.textContent = t.value.length; t.addEventListener('input', u); u(); });

    /* filtering, sorting, paging for both views */
    const match = (el, q, pid) => (!q || el.dataset.text.includes(q)) && (filter === 'all' || el.dataset.status === filter) && (pid === '0' || el.dataset.pid === pid);
    function render() {
        const q = ($('#q')?.value || '').toLowerCase().trim(), pid = $('#projSel')?.value || '0', sort = $('#sortSel')?.value || 'date_desc';
        const cmp = { date_desc: (a, b) => b.dataset.date.localeCompare(a.dataset.date), date_asc: (a, b) => a.dataset.date.localeCompare(b.dataset.date),
                      pct_desc: (a, b) => b.dataset.pct - a.dataset.pct, pct_asc: (a, b) => a.dataset.pct - b.dataset.pct }[sort];
        const host = view === 'grid' ? $('#gridView') : $('#listView tbody');
        const all = $$('.item', host), hit = all.filter(el => match(el, q, pid)).sort(cmp);
        const pages = Math.max(1, Math.ceil(hit.length / per)); if (page > pages) page = pages;
        const from = (page - 1) * per, to = Math.min(from + per, hit.length);
        all.forEach(el => el.style.display = 'none');
        hit.forEach((el, i) => { host.appendChild(el); if (i >= from && i < to) el.style.display = ''; });
        $('#noMatch') && ($('#noMatch').hidden = hit.length > 0);
        const info = $('#pgInfo'); if (info) info.textContent = hit.length ? `Showing ${from + 1} to ${to} of ${hit.length} reports` : '';
        const b = $('#pgBtns'); if (!b) return; b.innerHTML = '';
        if (pages > 1) {
            const mk = (t, fn, dis, act) => { const x = document.createElement('button'); x.type = 'button'; x.innerHTML = t; x.disabled = !!dis; if (act) x.className = 'active'; x.onclick = fn; b.appendChild(x); };
            mk('&laquo;', () => { page--; render(); }, page === 1);
            for (let i = 1; i <= pages; i++) mk(i, () => { page = i; render(); }, false, i === page);
            mk('&raquo;', () => { page++; render(); }, page === pages);
        }
    }
    function setFilter(f) {
        filter = f; page = 1;
        $$('.tab').forEach(t => t.classList.toggle('active', t.dataset.filter === f));
        $$('.kpi[data-filter]').forEach(k => k.classList.toggle('kpi-active', k.dataset.filter === f && f !== 'all'));
        render();
    }
    function setView(v) {
        view = v; page = 1;
        $('#gridView').hidden = v !== 'grid'; $('#listView').hidden = v !== 'list';
        $('#vGrid').classList.toggle('active', v === 'grid'); $('#vList').classList.toggle('active', v === 'list');
        render();
    }
    $$('.tab').forEach(t => t.addEventListener('click', () => setFilter(t.dataset.filter)));
    $$('.kpi[data-filter]').forEach(k => { k.addEventListener('click', () => setFilter(k.dataset.filter)); k.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setFilter(k.dataset.filter); } }); });
    ['#q', '#projSel', '#sortSel'].forEach(s => $(s)?.addEventListener('input', () => { page = 1; render(); }));
    $('#vGrid')?.addEventListener('click', () => setView('grid')); $('#vList')?.addEventListener('click', () => setView('list'));
    if ($('#gridView')) render();
})();

function copyId(id) {
    const txt = '#PRG-' + String(id).padStart(4, '0');
    navigator.clipboard?.writeText(txt).then(() => {
        const t = document.createElement('div'); t.className = 'toast'; t.textContent = 'Copied ' + txt;
        document.body.appendChild(t); setTimeout(() => t.remove(), 1600);
    });
}
</script>
</body>
</html>