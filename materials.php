<?php
/*
 * ARCHION Staff: Material requests.
 * Staff work on ONE assigned project. They request materials from the catalog (quantity, needed-by date, purpose),
 * correct pending or rejected requests, cancel pending ones, and follow the Project Manager's decision.
 * Entry points: materials.php | ?action=new | ?action=request&material_id=X[&qty=Q] | ?action=edit&id=X | ?id=X (highlight) | ?export=csv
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
.stockbar{display:grid;gap:6px}.sb-meta{display:flex;justify-content:space-between;gap:8px;font-size:.76rem;color:var(--muted);font-weight:600}.sb-meta b{color:var(--ink)}
.neg{color:var(--err)!important;font-weight:800}
.sbar{position:relative;height:10px;border-radius:999px;background:#eceee8;margin:4px 0}
.sbar i{position:absolute;left:0;top:0;bottom:0;background:#6f9a1f;border-radius:999px}.sbar i.low{background:#d9a21b}.sbar i.out{background:var(--err)}
.sbar .def{position:absolute;top:0;bottom:0;background:repeating-linear-gradient(45deg,var(--err) 0 4px,#f3c3bf 4px 8px);opacity:.85}
.sbar u{position:absolute;top:-4px;bottom:-4px;width:2px;background:var(--forest);text-decoration:none}
.sbar em{position:absolute;top:-4px;bottom:-4px;width:0;border-left:2px dashed var(--ink)}
.sb-legend{display:flex;gap:14px;flex-wrap:wrap;font-size:.68rem;font-weight:700;color:var(--muted)}
.sb-legend span{display:inline-flex;align-items:center;gap:5px}.sb-legend u{width:2px;height:10px;background:var(--forest)}.sb-legend em{height:10px;border-left:2px dashed var(--ink)}
.sb-legend b{width:12px;height:8px;background:repeating-linear-gradient(45deg,var(--err) 0 3px,#f3c3bf 3px 6px)}
.qty-badge{display:inline-flex;align-items:baseline;gap:6px;padding:6px 12px;border-radius:8px;background:var(--forest);color:var(--lime);font-weight:800;font-size:.88rem;line-height:1}
.qty-badge small{font-size:.7rem;font-weight:700;opacity:.85}
.short{display:inline-flex;gap:5px;align-items:center;font-size:.72rem;font-weight:800;color:var(--err);background:var(--err-bg);border:1px solid #f3c3bf;padding:4px 10px;border-radius:6px}
.short svg{width:13px;height:13px}
.hint.warn{color:var(--warn);font-weight:700}
.rcard.focus{outline:2px solid var(--lime-d);outline-offset:2px}
.f select{font:500 .92rem var(--font);padding:11px 13px;border:1px solid #d6d8d2;border-radius:10px;background:#fff;width:100%}
.f select:focus{outline:3px solid var(--lime-d);outline-offset:1px}
@media(max-width:1100px){.split{grid-template-columns:minmax(0,1fr)}}
@media print{.side,.topbar,.scrim{display:none}.app{display:block}}
CSS;
}

require_once __DIR__ . '/_sidebar.php';

function fdate(?string $d): string { return $d ? date('M j, Y', strtotime($d)) : '—'; }
function qty($v): string { return rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.') ?: '0'; }
function flash_go(string $type, string $msg, string $to = 'materials.php') { $_SESSION['flash_material'] = [$type, $msg]; header('Location: ' . $to); exit; }
function req_audit(int $uid, string $action, int $rid, string $remarks): void {
    try {
        db()->prepare("INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks, ip_address) VALUES (?, ?, 'material_requests', ?, ?, ?)")
            ->execute([$uid, $action, $rid, mb_substr($remarks, 0, 250), $_SERVER['REMOTE_ADDR'] ?? null]);
    } catch (Throwable $e) { error_log('[ARCHION staff materials] audit: ' . $e->getMessage()); }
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
        'repeat' => '<path d="M17 2l4 4-4 4M3 11V9a3 3 0 0 1 3-3h15M7 22l-4-4 4-4M21 13v2a3 3 0 0 1-3 3H3"/>',
    ];
    return '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
}
function ui_kpi_f(string $tone, string $label, $val, string $foot, string $filter): string {
    return '<div class="kpi ' . $tone . '" data-filter="' . h($filter) . '" role="button" tabindex="0"><div class="lbl">' . h($label) . '</div><div class="val">' . h($val) . '</div><div class="foot">' . h($foot) . '</div></div>';
}

$uid   = (int)$user['id'];
$today = date('Y-m-d');
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['csrf_material'])) $_SESSION['csrf_material'] = bin2hex(random_bytes(32));
$csrf  = $_SESSION['csrf_material'];
$flash = $_SESSION['flash_material'] ?? null;
unset($_SESSION['flash_material']);

$dbError = false;
$errors = [];
$proj = $editRow = null;
$pid = 0;
$canRequest = false;
$catalog = $matById = $used = $pendingFor = $rows = [];
$counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
$cnt = ['progress' => 0, 'materials' => 0, 'equipment' => 0, 'expenses' => 0];
$act = (string)($_GET['action'] ?? '');
$reqNew = in_array($act, ['new', 'request'], true);
$focusId = ($act === '' && !empty($_GET['id'])) ? (int)$_GET['id'] : 0;
$form = ['material_id' => '', 'quantity_requested' => '', 'needed_date' => '', 'purpose' => ''];

try {
    $pdo = db();
    $proj = rows("SELECT p.id, p.project_name, p.project_code, p.location, p.status, p.start_date, p.end_date
        FROM project_staff ps JOIN projects p ON p.id=ps.project_id WHERE ps.user_id=? AND ps.status='active' LIMIT 1", [$uid])[0] ?? null;
    $pid = $proj ? (int)$proj['id'] : 0;
    $canRequest = $proj && $proj['status'] === 'ongoing';

    $catalog = rows("SELECT m.id, m.material_code, m.material_name, m.unit, m.stock_quantity, m.reorder_level, c.name AS category
        FROM materials m LEFT JOIN categories c ON c.id=m.category_id ORDER BY m.material_name");
    foreach ($catalog as $m) $matById[(int)$m['id']] = $m;

    if ($proj) {
        foreach (rows("SELECT material_id, SUM(quantity_used) AS q FROM material_consumption WHERE project_id=? AND status='recorded' GROUP BY material_id", [$pid]) as $u) $used[(int)$u['material_id']] = (float)$u['q'];
        foreach (rows("SELECT material_id, id FROM material_requests WHERE requested_by=? AND project_id=? AND status='pending'", [$uid, $pid]) as $pr) $pendingFor[(int)$pr['material_id']] = (int)$pr['id'];
    }

    /* Prefill from links: ?action=request&material_id=X[&qty=Q] (stock page, "Request again", low-stock list). */
    $pre = (int)($_GET['material_id'] ?? 0);
    if ($pre && isset($matById[$pre])) {
        $form['material_id'] = (string)$pre;
        $q = $_GET['qty'] ?? '';
        if (is_numeric($q) && (float)$q > 0 && (float)$q <= 999999.99) $form['quantity_requested'] = qty($q);
        $reqNew = true;
    }

    /* A request being corrected. Pending and rejected requests can be edited. */
    $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
    $editId = $isPost ? (int)($_POST['id'] ?? 0) : ($act === 'edit' ? (int)($_GET['id'] ?? 0) : 0);
    if ($editId > 0 && (!$isPost || ($_POST['do'] ?? 'save') === 'save')) {
        $editRow = rows("SELECT * FROM material_requests WHERE id=? AND requested_by=? AND status IN ('pending','rejected')", [$editId, $uid])[0] ?? null;
        if ($editRow && !($canRequest && (int)$editRow['project_id'] === $pid)) $editRow = null;
        if ($editRow) {
            $form = ['material_id' => (string)$editRow['material_id'], 'quantity_requested' => qty($editRow['quantity_requested']),
                     'needed_date' => (string)$editRow['needed_date'], 'purpose' => (string)$editRow['purpose']];
        } elseif (!$isPost) {
            flash_go('err', 'That request cannot be edited. Only pending or rejected requests on your ongoing project can be changed.');
        }
    }

    if ($isPost) {
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) flash_go('err', 'Your session expired. Please try again.');
        $do = (string)($_POST['do'] ?? 'save');

        if ($do === 'withdraw') {
            $row = rows("SELECT m.material_name FROM material_requests r JOIN materials m ON m.id=r.material_id WHERE r.id=? AND r.requested_by=? AND r.status='pending'", [$editId, $uid])[0] ?? null;
            $st = $pdo->prepare("DELETE FROM material_requests WHERE id=? AND requested_by=? AND status='pending'");
            $st->execute([$editId, $uid]);
            if ($st->rowCount()) { req_audit($uid, 'Material request cancelled', $editId, 'Cancelled pending request for ' . ($row['material_name'] ?? '#')); flash_go('ok', 'Material request cancelled.'); }
            flash_go('err', 'That request is no longer pending, so it cannot be cancelled.');
        }

        foreach (array_keys($form) as $f) $form[$f] = trim((string)($_POST[$f] ?? ''));
        if ($editId > 0 && !$editRow) $errors[] = 'That request can no longer be edited.';
        if (!$canRequest) $errors[] = 'You need an assigned ongoing project before you can request materials.';

        $mid = (int)$form['material_id'];
        if ($mid <= 0 || !isset($matById[$mid])) $errors[] = 'Choose a material from the catalog.';

        $q = null;
        if ($form['quantity_requested'] === '' || !is_numeric($form['quantity_requested'])) $errors[] = 'Enter a numeric quantity.';
        elseif ((float)$form['quantity_requested'] <= 0) $errors[] = 'Quantity must be greater than zero.';
        elseif ((float)$form['quantity_requested'] > 999999.99) $errors[] = 'Quantity is too large (maximum 999,999.99).';
        else $q = round((float)$form['quantity_requested'], 2);

        if ($form['needed_date'] !== '') {
            $nd = DateTime::createFromFormat('Y-m-d', $form['needed_date']);
            if (!$nd || $nd->format('Y-m-d') !== $form['needed_date']) $errors[] = 'Enter a valid needed-by date.';
            elseif ($form['needed_date'] < $today && !($editRow && $editRow['needed_date'] === $form['needed_date'])) $errors[] = 'The needed-by date cannot be in the past.';
        }
        if ($form['purpose'] === '') $errors[] = 'Explain what the materials are needed for.';
        elseif (mb_strlen($form['purpose']) > 2000) $errors[] = 'Purpose must be 2000 characters or fewer.';

        if (!$errors && isset($pendingFor[$mid]) && (!$editRow || $pendingFor[$mid] !== (int)$editRow['id'])) {
            $errors[] = 'You already have a pending request for ' . $matById[$mid]['material_name'] . ' (#REQ-' . str_pad((string)$pendingFor[$mid], 4, '0', STR_PAD_LEFT) . '). Edit or cancel that one instead.';
        }

        if (!$errors) {
            $needed = $form['needed_date'] ?: null;
            $label = $matById[$mid]['material_name'] . ' · ' . qty($q) . ' ' . $matById[$mid]['unit'];
            if ($editRow) {
                $pdo->prepare("UPDATE material_requests SET material_id=?, quantity_requested=?, purpose=?, needed_date=?, status='pending',
                        reviewed_by=NULL, reviewed_at=NULL, remarks=NULL WHERE id=? AND requested_by=? AND status IN ('pending','rejected')")
                    ->execute([$mid, $q, $form['purpose'], $needed, (int)$editRow['id'], $uid]);
                req_audit($uid, 'Material request resubmitted', (int)$editRow['id'], $label . ($editRow['remarks'] ? ' (previous remark: ' . $editRow['remarks'] . ')' : ''));
                flash_go('ok', 'Request updated and sent for review again.');
            }
            $pdo->prepare("INSERT INTO material_requests (project_id, material_id, requested_by, quantity_requested, purpose, needed_date, status) VALUES (?, ?, ?, ?, ?, ?, 'pending')")
                ->execute([$pid, $mid, $uid, $q, $form['purpose'], $needed]);
            req_audit($uid, 'Material request submitted', (int)$pdo->lastInsertId(), $label);
            flash_go('ok', 'Material request submitted. Your Project Manager will review it.');
        }
    }

    $rows = rows("SELECT mr.id, mr.project_id, mr.material_id, mr.quantity_requested, mr.purpose, mr.needed_date, mr.status, mr.remarks, mr.created_at, mr.reviewed_at,
            m.material_code, m.material_name, m.unit, m.stock_quantity, m.reorder_level, c.name AS category, p.project_name, rv.full_name AS reviewer
        FROM material_requests mr JOIN materials m ON m.id=mr.material_id JOIN projects p ON p.id=mr.project_id
        LEFT JOIN categories c ON c.id=m.category_id LEFT JOIN users rv ON rv.id=mr.reviewed_by
        WHERE mr.requested_by=? ORDER BY mr.created_at DESC, mr.id DESC LIMIT 500", [$uid]);

    foreach (['progress' => ['progress_reports', 'submitted_by'], 'equipment' => ['equipment_requests', 'requested_by'], 'expenses' => ['expenses', 'submitted_by']] as $k => [$t, $c]) {
        $cnt[$k] = (int)rows("SELECT COUNT(*) AS n FROM $t WHERE $c=? AND status='pending'", [$uid])[0]['n'];
    }
} catch (Throwable $e) {
    $dbError = true;
    error_log('[ARCHION staff materials] ' . $e->getMessage());
}

foreach ($rows as $r) if (isset($counts[$r['status']])) $counts[$r['status']]++;
$cnt['materials'] = $counts['pending'];
$total = count($rows);
$low = array_values(array_filter($catalog, fn($m) => (float)$m['stock_quantity'] <= (float)$m['reorder_level']));
$dueSoon = count(array_filter($rows, fn($r) => $r['status'] === 'pending' && $r['needed_date'] && $r['needed_date'] <= date('Y-m-d', strtotime('+3 day'))));

/* CSV export of the Staff member's own requests. */
if (!$dbError && ($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="my-material-requests-' . $today . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $safe = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : (string)$v;
    fputcsv($out, ['Request', 'Submitted', 'Project', 'Material', 'Quantity', 'Unit', 'Needed by', 'Status', 'Purpose', 'Reviewer', 'Reviewed', 'Remarks']);
    foreach ($rows as $r) fputcsv($out, ['#REQ-' . str_pad((string)$r['id'], 4, '0', STR_PAD_LEFT), $r['created_at'], $safe($r['project_name']), $safe($r['material_name']), qty($r['quantity_requested']), $r['unit'], $r['needed_date'], $r['status'], $safe($r['purpose']), $safe($r['reviewer']), $r['reviewed_at'], $safe($r['remarks'])]);
    fclose($out);
    exit;
}

$isEdit   = (bool)$editRow;
$showForm = $canRequest && $catalog && ($isEdit || (bool)$errors || $reqNew || (!$rows && !$dbError));
$multiProject = count(array_unique(array_column($rows, 'project_id'))) > 1;
?>
<!DOCTYPE html>
<html lang="en">
<head><?= ui_head_tags('Material requests') ?></head>
<body>
<div class="app">
<?php staff_sidebar_render($user, $cnt); ?>
<div class="main">
<?= ui_topbar() ?>
<main class="content">
    <section class="page-head">
        <div>
            <h1>Material requests</h1>
            <p>Ask for the materials your project needs and follow each request. Your Project Manager reviews every request.</p>
        </div>
        <div class="go">
            <?php if ($rows): ?><a class="btn line" href="?export=csv"><?= pico('down') ?>Export CSV</a><?php endif; ?>
            <?php if ($canRequest && $catalog): ?><button class="btn" id="newBtn" type="button"><?= pico('plus') ?>New request</button><?php endif; ?>
        </div>
    </section>

    <?php if ($flash): ?><div class="msg <?= $flash[0] === 'ok' ? 'ok' : 'err' ?>" role="<?= $flash[0] === 'ok' ? 'status' : 'alert' ?>"><?= h($flash[1]) ?></div><?php endif; ?>
    <?php if ($dbError): ?><div class="msg err" role="alert"><strong>Some information could not be loaded.</strong> Refresh the page, or contact the administrator if this keeps happening.</div><?php endif; ?>
    <?php if ($errors): ?><div class="msg err" role="alert"><strong>Please fix the following:</strong><ul><?php foreach ($errors as $er): ?><li><?= h($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <?php if (!$proj && !$dbError): ?><div class="msg"><strong>No project is assigned to you yet.</strong> Ask your Project Manager to assign you before requesting materials.</div><?php endif; ?>
    <?php if ($proj && !$canRequest): ?><div class="msg"><strong><?= h($proj['project_name']) ?> is <?= h(str_replace('_', ' ', $proj['status'])) ?>.</strong> Requests can only be made while the project is ongoing. Your past requests are shown below.</div><?php endif; ?>
    <?php if ($canRequest && !$catalog && !$dbError): ?><div class="msg"><strong>The material catalog is empty.</strong> Ask the administrator to add materials before you submit requests.</div><?php endif; ?>

    <section class="kpis" aria-label="Request summary">
        <?= ui_kpi_f('white', 'Total requests', $total, $proj ? $proj['project_name'] : 'No project', 'all') ?>
        <?= ui_kpi_f('white', 'Pending review', $counts['pending'], $dueSoon ? $dueSoon . ' needed within 3 days' : 'Waiting for your Project Manager', 'pending') ?>
        <?= ui_kpi_f('white', 'Approved', $counts['approved'], 'Cleared by your Project Manager', 'approved') ?>
        <?= ui_kpi_f($counts['rejected'] ? 'lime' : 'white', 'Rejected', $counts['rejected'], 'Read the remarks, then correct', 'rejected') ?>
        <?= ui_kpi('forest', 'Low stock', count($low), count($low) ? 'Materials at or below reorder level' : 'Stock levels are healthy') ?>
    </section>

    <?php if ($canRequest && $low): ?>
    <section class="card">
        <?= ui_head('Running low', 'Warehouse stock at or below reorder level. Request a resupply for your project.', 'stock.php', 'Open stock') ?>
        <div class="rows">
        <?php foreach (array_slice($low, 0, 5) as $m): $mid = (int)$m['id']; $sq = (float)$m['stock_quantity']; ?>
            <div class="row"><div class="t"><strong><?= h($m['material_name']) ?></strong><small><?= h($m['category'] ?: 'Uncategorized') ?> · reorder at <?= h(qty($m['reorder_level'])) ?> <?= h($m['unit']) ?></small></div>
            <div class="r"><span class="pill <?= $sq <= 0 ? 'bad' : 'warn' ?>"><?= h(qty($sq)) ?> <?= h($m['unit']) ?></span>
                <?php if (isset($pendingFor[$mid])): ?><span class="pill">Request pending</span>
                <?php else: ?> <a class="view-all" style="padding:3px 12px;font-size:.72rem;margin-left:6px" href="?action=request&amp;material_id=<?= $mid ?>#formCard">Request</a><?php endif; ?></div></div>
        <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($canRequest && $catalog): ?>
    <section class="card form-card" id="formCard" <?= $showForm ? '' : 'hidden' ?>>
        <div class="card-head">
            <div><h2><?= $isEdit ? 'Correct and resubmit' : 'New material request' ?></h2>
            <p><?= h($proj['project_name']) ?> · <?= $isEdit ? 'Saving sends it back to the review queue.' : 'It stays pending until your Project Manager reviews it.' ?></p></div>
            <div class="head-r"><?php if ($isEdit): ?><a class="btn line sm" href="materials.php">Cancel</a><?php else: ?><button class="btn line sm" type="button" id="hideForm">Close</button><?php endif; ?></div>
        </div>
        <?php if ($isEdit && $editRow['status'] === 'rejected' && $editRow['remarks']): ?><div class="remark" style="margin-bottom:16px"><strong>Reviewer remarks:</strong> <?= h($editRow['remarks']) ?></div><?php endif; ?>
        <form method="post" action="materials.php#formCard" novalidate>
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="do" value="save">
            <?php if ($isEdit): ?><input type="hidden" name="id" value="<?= (int)$editRow['id'] ?>"><?php endif; ?>
            <div class="form-grid">
                <div class="f full"><label for="material_id">Material</label>
                    <select id="material_id" name="material_id" required>
                        <option value="">Select a material…</option>
                        <?php foreach ($catalog as $m): $mid = (int)$m['id']; $sq = (float)$m['stock_quantity']; $rl = (float)$m['reorder_level'];
                            $flag = $sq <= 0 ? 'out of stock' : ($sq <= $rl ? 'low stock' : qty($sq) . ' in stock'); ?>
                            <option value="<?= $mid ?>" data-unit="<?= h($m['unit']) ?>" data-stock="<?= h(qty($sq)) ?>" data-reorder="<?= h(qty($rl)) ?>" data-used="<?= isset($used[$mid]) ? h(qty($used[$mid])) : '' ?>"<?= (string)$mid === $form['material_id'] ? ' selected' : '' ?>>
                                <?= h($m['material_name']) ?> (<?= h($m['unit']) ?>) · <?= h($flag) ?></option>
                        <?php endforeach; ?>
                    </select></div>
                <div class="f"><label for="quantity_requested">Quantity <small id="qtyUnit"></small></label>
                    <input type="number" id="quantity_requested" name="quantity_requested" required min="0.01" max="999999.99" step="0.01" inputmode="decimal" value="<?= h($form['quantity_requested']) ?>">
                    <span class="hint" id="qtyHint">Choose a material to see its stock.</span></div>
                <div class="f"><label for="needed_date">Needed by <small>(optional)</small></label>
                    <input type="date" id="needed_date" name="needed_date" min="<?= h($today) ?>" value="<?= h($form['needed_date']) ?>">
                    <span class="hint">Helps your Project Manager prioritise.</span></div>
                <div class="f full"><label for="purpose">Purpose</label>
                    <textarea id="purpose" name="purpose" maxlength="2000" required placeholder="e.g. Level 6 slab pour: additional cement needed beyond the current allocation"><?= h($form['purpose']) ?></textarea>
                    <span class="hint" style="text-align:right"><span id="purposeCount">0</span> / 2000</span></div>
            </div>
            <div class="form-actions"><button class="btn" type="submit"><?= pico($isEdit ? 'check' : 'plus') ?><?= $isEdit ? 'Save and resubmit' : 'Submit request' ?></button></div>
        </form>
    </section>
    <?php endif; ?>

    <section class="controls" aria-label="Request controls">
        <div class="search"><?= pico('search') ?><input type="text" id="q" placeholder="Search material or purpose…" aria-label="Search requests"></div>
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
                <option value="new_desc">Newest first</option><option value="new_asc">Oldest first</option>
                <option value="need_asc">Needed soonest</option>
                <option value="qty_desc">Highest quantity</option><option value="qty_asc">Lowest quantity</option>
            </select>
            <div class="vs"><button class="vb active" type="button" id="vGrid" aria-label="Card view"><?= pico('grid') ?></button><button class="vb" type="button" id="vList" aria-label="Table view"><?= pico('list') ?></button></div>
        </div>
    </section>

    <?php if (!$rows && !$dbError): ?><div class="card empty"><strong>No requests yet.</strong> Your material requests will appear here after you submit one.</div><?php endif; ?>

    <section class="rgrid" id="gridView">
    <?php foreach ($rows as $r):
        $rid = (int)$r['id']; $pub = '#REQ-' . str_pad((string)$rid, 4, '0', STR_PAD_LEFT);
        $rq = (float)$r['quantity_requested']; $sq = (float)$r['stock_quantity']; $rl = (float)$r['reorder_level'];
        $isOut = $sq <= 0; $isLow = !$isOut && $sq <= $rl;
        $short = $r['status'] === 'pending' ? max(0, $rq - $sq) : 0;
        $scale = max($sq, $rq, $rl, 1) * 1.15;
        $sPct = min(100, round($sq / $scale * 100)); $rPct = min(100, round($rl / $scale * 100)); $qPct = min(100, round($rq / $scale * 100));
        $dPct = $short > 0 ? max(0, $qPct - $sPct) : 0;
        $editable = $canRequest && (int)$r['project_id'] === $pid && in_array($r['status'], ['pending', 'rejected'], true);
        $late = $r['status'] === 'pending' && $r['needed_date'] && $r['needed_date'] < $today;
        $long = mb_strlen((string)$r['purpose']) > 150;
    ?>
        <article class="rcard item<?= $focusId === $rid ? ' focus' : '' ?>" id="req-<?= $rid ?>" data-text="<?= h(mb_strtolower($r['material_name'] . ' ' . $r['purpose'] . ' ' . $r['project_name'] . ' ' . $pub)) ?>" data-status="<?= h($r['status']) ?>" data-pid="<?= (int)$r['project_id'] ?>" data-created="<?= h($r['created_at']) ?>" data-need="<?= h($r['needed_date'] ?: '9999-12-31') ?>" data-qty="<?= h($rq) ?>">
            <div class="stripe <?= h($r['status']) ?>"></div>
            <div class="body">
                <div class="rc-top"><div><h3><?= h($r['material_name']) ?></h3><small><?= h($r['category'] ?: 'Uncategorized') ?> · <?= h($r['project_name']) ?> · <?= h($pub) ?></small></div><?= ui_pill($r['status']) ?></div>
                <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
                    <span class="qty-badge">Requested <?= h(qty($rq)) ?> <small><?= h($r['unit']) ?></small></span>
                    <?php if ($short > 0): ?><span class="short"><?= pico('warn') ?>Short by <?= h(qty($short)) ?> <?= h($r['unit']) ?></span><?php endif; ?>
                </div>
                <div class="stockbar">
                    <div class="sb-meta"><span>In stock: <b class="<?= $isOut ? 'neg' : '' ?>"><?= h(qty($sq)) ?> <?= h($r['unit']) ?></b></span><span>Reorder at <?= h(qty($rl)) ?></span></div>
                    <div class="sbar" role="img" aria-label="Stock <?= h(qty($sq)) ?>, requested <?= h(qty($rq)) ?>, reorder at <?= h(qty($rl)) ?>">
                        <i class="<?= $isOut ? 'out' : ($isLow ? 'low' : '') ?>" style="width:<?= $sPct ?>%"></i>
                        <?php if ($dPct > 0): ?><span class="def" style="left:<?= $sPct ?>%;width:<?= $dPct ?>%"></span><?php endif; ?>
                        <?php if ($rl > 0): ?><u style="left:<?= $rPct ?>%" title="Reorder level"></u><?php endif; ?>
                        <em style="left:<?= max(0, $qPct - 1) ?>%" title="Requested quantity"></em>
                    </div>
                    <div class="sb-legend"><span><u></u>Reorder level</span><span><em></em>Requested</span><?php if ($dPct > 0): ?><span><b></b>Shortage</span><?php endif; ?></div>
                </div>
                <p class="rc-txt"><?= h($r['purpose']) ?></p>
                <?php if ($long): ?><details class="more"><summary>Full purpose</summary><p><?= h($r['purpose']) ?></p></details><?php endif; ?>
                <div class="stats" style="grid-template-columns:repeat(3,minmax(0,1fr))">
                    <div><span>Submitted</span><b><?= h(ago($r['created_at'])) ?></b></div>
                    <div><span>Needed by</span><b><?= $r['needed_date'] ? h(ago($r['needed_date'])) : '—' ?></b><?= $late ? ' <span class="pill bad">Late</span>' : '' ?></div>
                    <div><span>Reviewed</span><b><?= $r['reviewed_at'] ? h(ago($r['reviewed_at'])) : '—' ?></b></div>
                </div>
                <?php if ($r['status'] === 'rejected'): ?><div class="remark"><strong>Rejected<?= $r['reviewer'] ? ' by ' . h($r['reviewer']) : '' ?>:</strong> <?= h($r['remarks'] ?: 'No remarks left') ?></div>
                <?php elseif ($r['status'] === 'approved' && ($r['remarks'] || $r['reviewer'])): ?><div class="remark ok"><strong>Approved<?= $r['reviewer'] ? ' by ' . h($r['reviewer']) : '' ?>.</strong> <?= h($r['remarks']) ?></div><?php endif; ?>
                <div class="ra">
                    <?php if ($editable): ?><a class="btn line sm" href="?action=edit&amp;id=<?= $rid ?>#formCard"><?= pico('edit') ?><?= $r['status'] === 'rejected' ? 'Correct' : 'Edit' ?></a><?php endif; ?>
                    <?php if ($r['status'] === 'approved' && $canRequest && (int)$r['project_id'] === $pid): ?><a class="btn line sm" href="?action=request&amp;material_id=<?= (int)$r['material_id'] ?>&amp;qty=<?= h(qty($rq)) ?>#formCard"><?= pico('repeat') ?>Request again</a><?php endif; ?>
                    <?php if ($r['status'] === 'pending'): ?>
                    <form method="post" action="materials.php" onsubmit="return confirm('Cancel this pending request? This cannot be undone.')" style="display:inline">
                        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="withdraw"><input type="hidden" name="id" value="<?= $rid ?>">
                        <button class="btn sm danger" type="submit"><?= pico('trash') ?>Cancel</button></form><?php endif; ?>
                    <button class="btn line sm" type="button" onclick="copyId('<?= h($pub) ?>')"><?= pico('copy') ?>Copy ID</button>
                </div>
            </div>
        </article>
    <?php endforeach; ?>
    </section>

    <section class="tw" id="listView" hidden><div class="tscroll">
        <table class="tb"><thead><tr><th>Request</th><th>Material</th><th>Quantity</th><th>In stock</th><th>Needed by</th><th>Status</th><th>Reviewer</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $rid = (int)$r['id']; $pub = '#REQ-' . str_pad((string)$rid, 4, '0', STR_PAD_LEFT);
            $rq = (float)$r['quantity_requested']; $sq = (float)$r['stock_quantity'];
            $editable = $canRequest && (int)$r['project_id'] === $pid && in_array($r['status'], ['pending', 'rejected'], true); ?>
            <tr class="item" data-text="<?= h(mb_strtolower($r['material_name'] . ' ' . $r['purpose'] . ' ' . $r['project_name'] . ' ' . $pub)) ?>" data-status="<?= h($r['status']) ?>" data-pid="<?= (int)$r['project_id'] ?>" data-created="<?= h($r['created_at']) ?>" data-need="<?= h($r['needed_date'] ?: '9999-12-31') ?>" data-qty="<?= h($rq) ?>">
                <td style="white-space:nowrap"><strong><?= h($pub) ?></strong><span class="sub"><?= h(fdate($r['created_at'])) ?></span></td>
                <td><strong><?= h($r['material_name']) ?></strong><span class="sub"><?= h($r['purpose']) ?></span><?php if ($r['status'] === 'rejected'): ?><span class="sub" style="color:var(--err)">Remark: <?= h($r['remarks'] ?: 'none') ?></span><?php endif; ?></td>
                <td style="white-space:nowrap"><?= h(qty($rq)) ?> <?= h($r['unit']) ?></td>
                <td style="white-space:nowrap" class="<?= $r['status'] === 'pending' && $rq > $sq ? 'neg' : '' ?>"><?= h(qty($sq)) ?> <?= h($r['unit']) ?></td>
                <td style="white-space:nowrap"><?= $r['needed_date'] ? h(fdate($r['needed_date'])) : '—' ?></td>
                <td><?= ui_pill($r['status']) ?></td>
                <td><?= h($r['reviewer'] ?: '—') ?></td>
                <td style="white-space:nowrap;text-align:right"><?php if ($editable): ?><a class="view-all" href="?action=edit&amp;id=<?= $rid ?>#formCard"><?= $r['status'] === 'rejected' ? 'Correct' : 'Edit' ?></a><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div></section>

    <?php if ($rows): ?>
    <div class="pg" id="pager"><span id="pgInfo"></span><div class="pgb" id="pgBtns"></div></div>
    <p class="empty" id="noMatch" hidden>No requests match your filters.</p>
    <?php endif; ?>
</main>
</div>
</div>
<script>
(() => {
    const $ = (s, r = document) => r.querySelector(s), $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
    const card = $('#formCard'), per = 9, focusId = <?= (int)$focusId ?>;
    let filter = 'all', page = 1, view = 'grid';

    /* form show / hide */
    $('#newBtn')?.addEventListener('click', () => { if (!card) return; card.hidden = false; card.scrollIntoView({ behavior: 'smooth', block: 'start' }); setTimeout(() => $('select,input,textarea', card)?.focus(), 300); });
    $('#hideForm')?.addEventListener('click', () => { card.hidden = true; });
    if (card && !card.hidden && /action=(new|edit|request)|material_id=/.test(location.search)) card.scrollIntoView({ block: 'start' });

    /* character counter */
    const pu = $('#purpose'), pc = $('#purposeCount');
    if (pu && pc) { const u = () => pc.textContent = pu.value.length; pu.addEventListener('input', u); u(); }

    /* live stock hint for the chosen material and quantity */
    const sel = $('#material_id'), qIn = $('#quantity_requested'), unit = $('#qtyUnit'), hint = $('#qtyHint');
    function stockHint() {
        if (!sel) return;
        const o = sel.selectedOptions[0];
        if (!o || !o.value) { unit.textContent = ''; hint.textContent = 'Choose a material to see its stock.'; hint.className = 'hint'; return; }
        const s = parseFloat(o.dataset.stock), q = parseFloat(qIn.value), u = o.dataset.unit;
        unit.textContent = '(' + u + ')';
        let t = 'In stock: ' + o.dataset.stock + ' ' + u + ' · Reorder at ' + o.dataset.reorder;
        if (o.dataset.used) t += ' · Used on your project so far: ' + o.dataset.used;
        let warn = false;
        if (q > 0 && q > s) { t += ' · This is ' + String(+(q - s).toFixed(2)) + ' ' + u + ' more than is in stock. It can only be filled after resupply.'; warn = true; }
        hint.textContent = t; hint.className = 'hint' + (warn ? ' warn' : '');
    }
    sel?.addEventListener('change', stockHint); qIn?.addEventListener('input', stockHint); stockHint();

    /* filtering, sorting, paging for both views */
    const match = (el, q, pid) => (!q || el.dataset.text.includes(q)) && (filter === 'all' || el.dataset.status === filter) && (pid === '0' || el.dataset.pid === pid);
    function render() {
        const q = ($('#q')?.value || '').toLowerCase().trim(), pid = $('#projSel')?.value || '0', sort = $('#sortSel')?.value || 'new_desc';
        const cmp = { new_desc: (a, b) => b.dataset.created.localeCompare(a.dataset.created), new_asc: (a, b) => a.dataset.created.localeCompare(b.dataset.created),
                      need_asc: (a, b) => a.dataset.need.localeCompare(b.dataset.need), qty_desc: (a, b) => b.dataset.qty - a.dataset.qty, qty_asc: (a, b) => a.dataset.qty - b.dataset.qty }[sort];
        const host = view === 'grid' ? $('#gridView') : $('#listView tbody');
        const all = $$('.item', host), hit = all.filter(el => match(el, q, pid)).sort(cmp);
        const pages = Math.max(1, Math.ceil(hit.length / per)); if (page > pages) page = pages;
        const from = (page - 1) * per, to = Math.min(from + per, hit.length);
        all.forEach(el => el.style.display = 'none');
        hit.forEach((el, i) => { host.appendChild(el); if (i >= from && i < to) el.style.display = ''; });
        $('#noMatch') && ($('#noMatch').hidden = hit.length > 0);
        const info = $('#pgInfo'); if (info) info.textContent = hit.length ? `Showing ${from + 1} to ${to} of ${hit.length} requests` : '';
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
    render();

    /* ?id=X (no action): jump to that request, even if it is on another page */
    if (focusId) {
        const el = document.getElementById('req-' + focusId);
        if (el) { for (let p = 1; p <= 50 && el.style.display === 'none'; p++) { page = p; render(); } el.scrollIntoView({ block: 'center' }); }
    }
})();

function copyId(txt) {
    navigator.clipboard?.writeText(txt).then(() => {
        const t = document.createElement('div'); t.className = 'toast'; t.textContent = 'Copied ' + txt;
        document.body.appendChild(t); setTimeout(() => t.remove(), 1600);
    });
}
</script>
</body>
</html>