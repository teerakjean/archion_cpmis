<?php
/* ARCHION Project Manager messages (inbox & broadcasts from Admin). */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('project_manager');

require_once __DIR__ . '/_sidebar.php';
if (!function_exists('h')) {
    function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('rows')) {
    function rows(string $sql, array $args = []): array { $st = db()->prepare($sql); $st->execute($args); return $st->fetchAll(); }
}
if (!function_exists('ico')) {
    function ico(string $n): string { return admin_sidebar_ico($n); }
}
if (!function_exists('ui_topbar')) {
    function ui_topbar(): string {
        return '<header class="topbar"><button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu">' . ico('menu')
            . '</button><div class="grow">' . h(date('l, F j, Y')) . '</div><button class="pillbtn" type="button" onclick="window.print()">Export</button></header>';
    }
}
if (!function_exists('ui_css')) {
    function ui_css(): string {
        $css = <<<'CSS'
:root{--lime:#C6E86B;--lime-d:#B3D84F;--forest:#0F2019;--ink:#111;--paper:#F6F6F4;--muted:#5d6560;--line:#e6e6e2;--err:#8a2a22;--err-bg:#fdf2f1;--warn:#8a5a00;--warn-bg:#fdf0d5;--ok-bg:#e6f1d2;--ok-ink:#2c4a14;--font:'Manrope',system-ui,sans-serif;--shadow-sm:0 2px 8px rgba(0,0,0,.03);--shadow-md:0 6px 20px rgba(0,0,0,.06)}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:var(--font);color:var(--ink);background:var(--paper);line-height:1.55;overflow-x:hidden}
a{color:inherit;text-decoration:none} svg{display:block} h1,h2{letter-spacing:-.03em;line-height:1.12}
CSS;
        $css .= admin_sidebar_css();
        $css .= <<<'CSS'

.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .grow{flex:1;font-size:.86rem;font-weight:600;color:var(--muted)}
.pillbtn,.view-all{border:1px solid #dcdcd8;background:#fff;border-radius:999px;padding:7px 14px;font:700 .8rem var(--font);color:var(--ink);cursor:pointer}
.btn{display:inline-flex;align-items:center;gap:8px;background:var(--lime);color:var(--ink);font-weight:700;font-size:.85rem;padding:9px 14px;border-radius:8px;border:0;cursor:pointer;transition:all .2s}
.btn:hover{background:var(--lime-d)} .btn svg{width:16px;height:16px} .btn.line{background:#fff;border:1px solid #dcdcd8}
.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}
.hello h1{font-size:clamp(1.7rem,3.2vw,2.4rem);font-weight:800}
.hello p{color:var(--muted);font-size:.92rem;margin-top:6px}
.msg{padding:14px 18px;font-size:.88rem;border-radius:6px;background:var(--warn-bg);border:1px solid #f4dfa7;border-left:4px solid #d9a21b;color:var(--warn)}
.msg.err{background:var(--err-bg);border-color:#f3c3bf;border-left-color:var(--err);color:var(--err)}
.msg.ok{background:var(--ok-bg);border-color:#cde0a8;border-left-color:var(--lime-d);color:var(--ok-ink)}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;min-width:0;box-shadow:var(--shadow-sm)}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:16px;flex-wrap:wrap}
.card-head h2{font-size:1.12rem;font-weight:800} .card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,190px),1fr));gap:16px}
.kpi{clip-path:polygon(0 0,calc(100% - 30px) 0,100% 30px,100% 100%,0 100%);display:flex;flex-direction:column;gap:6px;padding:22px}
.kpi.forest{background:var(--forest);color:#fff} .kpi.lime{background:var(--lime);color:var(--forest)} .kpi.white{background:#fff;border:1px solid var(--line)}
.kpi .lbl{font-size:.84rem;font-weight:700;opacity:.85}.kpi .val{font-size:clamp(2rem,3.2vw,2.6rem);font-weight:800;letter-spacing:-.03em;line-height:1.1}.kpi .foot{font-size:.78rem;opacity:.75}
.toolbar{display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:16px;align-items:center}
.tabs{display:flex;gap:8px;flex-wrap:wrap}
.tab{padding:7px 14px;border-radius:999px;border:1px solid #dcdcd8;background:#fff;font-size:.8rem;font-weight:700;color:var(--muted)}
.tab.on{background:var(--forest);color:#fff;border-color:var(--forest)}
.search{display:flex;gap:8px;flex-wrap:wrap}
.search input{border:1px solid #dcdcd8;border-radius:8px;padding:8px 12px;font:500 .85rem var(--font);background:#fff;min-width:220px}
.msg-list{display:grid;gap:10px}
.m-item{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:6px 16px;padding:16px 18px;border:1px solid var(--line);border-radius:12px;background:#fff;transition:all .15s}
.m-item:hover{border-color:#cfd2cc;box-shadow:var(--shadow-sm)}
.m-item.unread{background:#fbfdf5;border-color:var(--lime-d)}
.m-item.selected{border-color:var(--forest);box-shadow:var(--shadow-md)}
.m-top{display:flex;align-items:center;gap:8px;flex-wrap:wrap;min-width:0}
.m-subj{font-size:.95rem;font-weight:800;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.m-meta{font-size:.78rem;color:var(--muted)}
.m-preview{font-size:.85rem;color:var(--muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;grid-column:1/-1}
.m-side{text-align:right;font-size:.78rem;color:var(--muted);display:flex;flex-direction:column;align-items:flex-end;gap:6px}
.pill{display:inline-block;font-size:.72rem;font-weight:800;border-radius:999px;padding:2px 10px;background:#eee;color:#444}
.pill.ok{background:var(--ok-bg);color:var(--ok-ink)}.pill.warn{background:var(--warn-bg);color:var(--warn)}
.reader-box{border:1px solid var(--line);border-radius:12px;padding:20px;background:var(--paper)}
.reader-head{display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;padding-bottom:14px;border-bottom:1px solid var(--line);margin-bottom:16px}
.reader-head h3{font-size:1.15rem;font-weight:800;letter-spacing:-.02em}
.reader-body{white-space:pre-line;font-size:.92rem;color:var(--ink)}
.empty{color:var(--muted);font-size:.88rem;padding:12px 0}
@media print{.side,.topbar,.scrim,.toolbar,.btn,.pillbtn{display:none!important}.app{display:block}}
CSS;
        return $css;
}
}
if (!function_exists('ui_head_tags')) {
    function ui_head_tags(string $title): string {
        return '<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . h($title) . ' | ARCHION</title>'
            . '<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet"><style>' . ui_css() . '</style>';
    }
}

$uid = (int)$user['id'];
if (empty($_SESSION['pm_msg_csrf'])) {
    $_SESSION['pm_msg_csrf'] = bin2hex(random_bytes(24));
}
$csrf = $_SESSION['pm_msg_csrf'];

$flashErr = '';
$flashOk  = '';
$error    = false;

// Handle read-state updates via POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf, $token)) {
        $flashErr = 'Invalid request token. Please refresh and try again.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        try {
            if ($action === 'mark_read') {
                $mid = (int)($_POST['message_id'] ?? 0);
                if ($mid > 0) {
                    $st = db()->prepare(
                        'UPDATE admin_messages SET is_read = 1 WHERE id = ? AND (receiver_id = ? OR receiver_id IS NULL)'
                    );
                    $st->execute([$mid, $uid]);
                    $flashOk = 'Message marked as read.';
                }
            } elseif ($action === 'mark_unread') {
                $mid = (int)($_POST['message_id'] ?? 0);
                if ($mid > 0) {
                    $st = db()->prepare(
                        'UPDATE admin_messages SET is_read = 0 WHERE id = ? AND (receiver_id = ? OR receiver_id IS NULL)'
                    );
                    $st->execute([$mid, $uid]);
                    $flashOk = 'Message marked as unread.';
                }
            } elseif ($action === 'mark_all_read') {
                $st = db()->prepare(
                    'UPDATE admin_messages SET is_read = 1 WHERE is_read = 0 AND (receiver_id = ? OR receiver_id IS NULL)'
                );
                $st->execute([$uid]);
                $flashOk = 'All visible messages marked as read.';
            }
        } catch (Throwable $e) {
            $flashErr = 'Could not update message status.';
            error_log('[ARCHION pm messages post] ' . $e->getMessage());
        }
    }
}

$filter = (string)($_GET['filter'] ?? 'all');
if (!in_array($filter, ['all', 'unread', 'direct', 'broadcast'], true)) {
    $filter = 'all';
}
$q          = trim((string)($_GET['q'] ?? ''));
$selectedId = (int)($_GET['id'] ?? 0);

$messages   = [];
$allRows    = [];
$selected   = null;
$cntSidebar = ['progress' => 0, 'materials' => 0, 'equipment' => 0, 'expenses' => 0];

try {
    // Keep pending review counts accurate on the sidebar
    if (has_permission('progress.review')) {
        $cntSidebar['progress'] = (int)rows(
            "SELECT COUNT(*) AS c FROM progress_reports r JOIN projects p ON p.id=r.project_id WHERE p.manager_id=? AND r.status='pending'",
            [$uid]
        )[0]['c'];
    }
    if (has_permission('materials.review')) {
        $cntSidebar['materials'] = (int)rows(
            "SELECT COUNT(*) AS c FROM material_requests m JOIN projects p ON p.id=m.project_id WHERE p.manager_id=? AND m.status='pending'",
            [$uid]
        )[0]['c'];
    }
    if (has_permission('equipment.review')) {
        $cntSidebar['equipment'] = (int)rows(
            "SELECT COUNT(*) AS c FROM equipment_requests e JOIN projects p ON p.id=e.project_id WHERE p.manager_id=? AND e.status='pending'",
            [$uid]
        )[0]['c'];
    }
    if (has_permission('expenses.review')) {
        $cntSidebar['expenses'] = (int)rows(
            "SELECT COUNT(*) AS c FROM expenses ex JOIN projects p ON p.id=ex.project_id WHERE p.manager_id=? AND ex.status='pending'",
            [$uid]
        )[0]['c'];
    }

    $allRows = rows(
        'SELECT m.id, m.sender_id, m.receiver_id, m.subject, m.message, m.is_read, m.created_at,
                u.full_name AS sender_name, u.username AS sender_username, r.role_name AS sender_role
         FROM admin_messages m
         JOIN users u ON u.id = m.sender_id
         LEFT JOIN roles r ON r.id = u.role_id
         WHERE m.receiver_id = ? OR m.receiver_id IS NULL
         ORDER BY m.created_at DESC, m.id DESC',
        [$uid]
    );

    foreach ($allRows as $row) {
        if ($filter === 'unread' && (int)$row['is_read'] !== 0) {
            continue;
        }
        if ($filter === 'direct' && (int)$row['receiver_id'] !== $uid) {
            continue;
        }
        if ($filter === 'broadcast' && $row['receiver_id'] !== null) {
            continue;
        }
        if ($q !== '') {
            $hay = mb_strtolower($row['subject'] . ' ' . $row['message'] . ' ' . $row['sender_name']);
            if (mb_strpos($hay, mb_strtolower($q)) === false) {
                continue;
            }
        }
        $messages[] = $row;
    }

    if ($selectedId > 0) {
        foreach ($allRows as $row) {
            if ((int)$row['id'] === $selectedId) {
                $selected = $row;
                break;
            }
        }
        // Auto-mark as read when opened via ?id=
        if ($selected && (int)$selected['is_read'] === 0 && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $st = db()->prepare(
                'UPDATE admin_messages SET is_read = 1 WHERE id = ? AND (receiver_id = ? OR receiver_id IS NULL)'
            );
            $st->execute([$selectedId, $uid]);
            $selected['is_read'] = 1;
            foreach ($allRows as &$ar) {
                if ((int)$ar['id'] === $selectedId) {
                    $ar['is_read'] = 1;
                }
            }
            unset($ar);
        }
    } elseif (!empty($messages)) {
        $selected = $messages[0];
    }
} catch (Throwable $e) {
    $error = true;
    error_log('[ARCHION pm messages] ' . $e->getMessage());
}

$totalCount     = count($allRows);
$unreadCount    = count(array_filter($allRows, fn($r) => (int)$r['is_read'] === 0));
$directCount    = count(array_filter($allRows, fn($r) => (int)$r['receiver_id'] === $uid));
$broadcastCount = count(array_filter($allRows, fn($r) => $r['receiver_id'] === null));

function msg_query(array $overrides = []): string {
    global $filter, $q, $selectedId;
    $params = array_merge([
        'filter' => $filter,
        'q'      => $q,
        'id'     => $selectedId,
    ], $overrides);
    $clean = [];
    foreach ($params as $k => $v) {
        if ($v !== '' && $v !== 0 && !($k === 'filter' && $v === 'all')) {
            $clean[$k] = $v;
        }
    }
    return $clean ? '?' . http_build_query($clean) : 'messages.php';
}
?>
<!DOCTYPE html>
<html lang="en">
<head><?= ui_head_tags('Messages') ?></head>
<body>
<div class="app">
<?php pm_sidebar_render($user, $cntSidebar); ?>
<div class="main">
<?= ui_topbar() ?>
<main class="content">
    <section class="hello">
        <h1>Messages</h1>
        <p>Direct messages and system-wide broadcasts from the Administrator.</p>
    </section>

    <?php if ($error): ?>
        <div class="msg err"><strong>Messages could not be loaded.</strong> Refresh the page or contact the administrator.</div>
    <?php endif; ?>
    <?php if ($flashErr !== ''): ?>
        <div class="msg err"><?= h($flashErr) ?></div>
    <?php endif; ?>
    <?php if ($flashOk !== ''): ?>
        <div class="msg ok"><?= h($flashOk) ?></div>
    <?php endif; ?>

    <section class="kpis">
        <div class="kpi forest">
            <div class="lbl">Total messages</div>
            <div class="val"><?= (int)$totalCount ?></div>
            <div class="foot">Direct and broadcast</div>
        </div>
        <div class="kpi lime">
            <div class="lbl">Unread</div>
            <div class="val"><?= (int)$unreadCount ?></div>
            <div class="foot">Waiting for you to read</div>
        </div>
        <div class="kpi white">
            <div class="lbl">Direct to you</div>
            <div class="val"><?= (int)$directCount ?></div>
            <div class="foot">Sent to your account</div>
        </div>
        <div class="kpi white">
            <div class="lbl">Broadcasts</div>
            <div class="val"><?= (int)$broadcastCount ?></div>
            <div class="foot">Sent to all users</div>
        </div>
    </section>

    <section class="card">
        <div class="card-head">
            <div>
                <h2>Inbox</h2>
                <p>Select a message to read the full notice.</p>
            </div>
            <?php if ($unreadCount > 0): ?>
                <form method="post" action="<?= h(msg_query()) ?>">
                    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                    <input type="hidden" name="action" value="mark_all_read">
                    <button class="btn line" type="submit">Mark all as read</button>
                </form>
            <?php endif; ?>
        </div>

        <div class="toolbar">
            <div class="tabs" role="tablist" aria-label="Filter messages">
                <a class="tab<?= $filter === 'all' ? ' on' : '' ?>" href="<?= h(msg_query(['filter' => 'all', 'id' => 0])) ?>">All (<?= (int)$totalCount ?>)</a>
                <a class="tab<?= $filter === 'unread' ? ' on' : '' ?>" href="<?= h(msg_query(['filter' => 'unread', 'id' => 0])) ?>">Unread (<?= (int)$unreadCount ?>)</a>
                <a class="tab<?= $filter === 'direct' ? ' on' : '' ?>" href="<?= h(msg_query(['filter' => 'direct', 'id' => 0])) ?>">Direct (<?= (int)$directCount ?>)</a>
                <a class="tab<?= $filter === 'broadcast' ? ' on' : '' ?>" href="<?= h(msg_query(['filter' => 'broadcast', 'id' => 0])) ?>">Broadcasts (<?= (int)$broadcastCount ?>)</a>
            </div>
            <form class="search" method="get" action="messages.php">
                <?php if ($filter !== 'all'): ?>
                    <input type="hidden" name="filter" value="<?= h($filter) ?>">
                <?php endif; ?>
                <input type="search" name="q" value="<?= h($q) ?>" placeholder="Search subject, body, sender…">
                <button class="btn" type="submit">Search</button>
                <?php if ($q !== ''): ?>
                    <a class="btn line" href="<?= h(msg_query(['q' => '', 'id' => 0])) ?>">Clear</a>
                <?php endif; ?>
            </form>
        </div>

        <?php if ($selected): ?>
            <div class="reader-box" style="margin-bottom:20px">
                <div class="reader-head">
                    <div>
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px">
                            <?php if ($selected['receiver_id'] === null): ?>
                                <span class="pill ok">Broadcast</span>
                            <?php else: ?>
                                <span class="pill warn">Direct</span>
                            <?php endif; ?>
                            <span class="pill"><?= (int)$selected['is_read'] === 1 ? 'Read' : 'Unread' ?></span>
                        </div>
                        <h3><?= h($selected['subject']) ?></h3>
                        <p class="m-meta" style="margin-top:4px">
                            From <strong><?= h($selected['sender_name']) ?></strong>
                            <?php if (!empty($selected['sender_role'])): ?> (<?= h($selected['sender_role']) ?>)<?php endif; ?>
                            · <?= h(date('M j, Y g:i A', strtotime((string)$selected['created_at']))) ?>
                        </p>
                    </div>
                    <form method="post" action="<?= h(msg_query(['id' => (int)$selected['id']])) ?>">
                        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                        <?php if ((int)$selected['is_read'] === 1): ?>
                            <input type="hidden" name="action" value="mark_unread">
                            <input type="hidden" name="message_id" value="<?= (int)$selected['id'] ?>">
                            <button class="btn line" type="submit">Mark as unread</button>
                        <?php else: ?>
                            <input type="hidden" name="action" value="mark_read">
                            <input type="hidden" name="message_id" value="<?= (int)$selected['id'] ?>">
                            <button class="btn" type="submit">Mark as read</button>
                        <?php endif; ?>
                    </form>
                </div>
                <div class="reader-body"><?= h($selected['message']) ?></div>
            </div>
        <?php endif; ?>

        <div class="msg-list">
            <?php foreach ($messages as $m):
                $isUnread = (int)$m['is_read'] === 0;
                $isSel    = $selected && (int)$selected['id'] === (int)$m['id'];
                $itemHref = msg_query(['id' => (int)$m['id']]);
            ?>
                <a class="m-item<?= $isUnread ? ' unread' : '' ?><?= $isSel ? ' selected' : '' ?>" href="<?= h($itemHref) ?>">
                    <div>
                        <div class="m-top">
                            <?php if ($isUnread): ?><span class="pill warn">Unread</span><?php endif; ?>
                            <span class="pill <?= $m['receiver_id'] === null ? 'ok' : '' ?>">
                                <?= $m['receiver_id'] === null ? 'Broadcast' : 'Direct' ?>
                            </span>
                            <span class="m-subj"><?= h($m['subject']) ?></span>
                        </div>
                        <div class="m-meta" style="margin-top:3px">
                            From <?= h($m['sender_name']) ?>
                        </div>
                    </div>
                    <div class="m-side">
                        <span><?= h(date('M j, Y', strtotime((string)$m['created_at']))) ?></span>
                        <span><?= h(date('g:i A', strtotime((string)$m['created_at']))) ?></span>
                    </div>
                    <div class="m-preview"><?= h(mb_strimwidth((string)$m['message'], 0, 140, '…')) ?></div>
                </a>
            <?php endforeach; ?>
            <?php if (!$messages): ?>
                <p class="empty">No messages match your current filter.</p>
            <?php endif; ?>
        </div>
    </section>
</main>
</div>
</div>
</body>
</html>