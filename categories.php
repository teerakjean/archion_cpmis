<?php
/*
 * ARCHION Admin — Categories (Master Data: master.categories)
 * Aligned with _sidebar.php, dashboard.php, equipment.php, and archion_cwims schema.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('Admin');
require_once __DIR__ . '/_sidebar.php';

/* ---- database connection (same fallback pattern as dashboard.php / login.php) ---- */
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
    error_log('[CWIMS categories] time_zone: ' . $e->getMessage());
}

/* ---- helpers ---- */
if (!function_exists('h')) {
    function h($v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}

const CATEGORY_TYPES = [
    'material'  => 'Material',
    'equipment' => 'Equipment',
    'expense'   => 'Expense',
];

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
if (empty($_SESSION['csrf_categories'])) {
    $_SESSION['csrf_categories'] = bin2hex(random_bytes(24));
}
$csrfToken = (string)$_SESSION['csrf_categories'];

function log_category_audit(string $action, ?int $recordId, string $remarks): void
{
    global $user;
    if (function_exists('audit_log')) {
        try {
            audit_log($action, 'categories', $recordId, $remarks);
            return;
        } catch (Throwable $e) {
            // fallback below
        }
    }
    try {
        $stmt = db()->prepare(
            "INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks, ip_address)
             VALUES (:uid, :act, 'categories', :rid, :rem, :ip)"
        );
        $stmt->execute([
            ':uid' => $user['id'] ?? null,
            ':act' => $action,
            ':rid' => $recordId,
            ':rem' => $remarks,
            ':ip'  => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (Throwable $e) {
        error_log('[CWIMS categories audit] ' . $e->getMessage());
    }
}

/* ---- handle POST actions ---- */
$flashErr = '';
$flashOk  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrfToken, $postedToken)) {
        $flashErr = 'Invalid form token. Please refresh the page and try again.';
    } else {
        $action = (string)($_POST['action'] ?? '');

        try {
            if ($action === 'create') {
                $type = strtolower(trim((string)($_POST['category_type'] ?? '')));
                $name = trim((string)($_POST['name'] ?? ''));

                if (!array_key_exists($type, CATEGORY_TYPES)) {
                    $flashErr = 'Please select a valid category type.';
                } elseif ($name === '' || mb_strlen($name) > 100) {
                    $flashErr = 'Category name is required and must be 100 characters or fewer.';
                } else {
                    $chk = db()->prepare(
                        "SELECT id FROM categories WHERE category_type = :t AND LOWER(name) = LOWER(:n) LIMIT 1"
                    );
                    $chk->execute([':t' => $type, ':n' => $name]);
                    if ($chk->fetch()) {
                        $flashErr = "A {$type} category named \"{$name}\" already exists.";
                    } else {
                        $ins = db()->prepare(
                            "INSERT INTO categories (category_type, name) VALUES (:t, :n)"
                        );
                        $ins->execute([':t' => $type, ':n' => $name]);
                        $newId = (int)db()->lastInsertId();
                        log_category_audit('Create category', $newId, "Type: {$type}, Name: {$name}");
                        $flashOk = "Added {$type} category \"{$name}\".";
                    }
                }
            } elseif ($action === 'update') {
                $id   = (int)($_POST['id'] ?? 0);
                $type = strtolower(trim((string)($_POST['category_type'] ?? '')));
                $name = trim((string)($_POST['name'] ?? ''));

                if ($id <= 0) {
                    $flashErr = 'Invalid category ID.';
                } elseif (!array_key_exists($type, CATEGORY_TYPES)) {
                    $flashErr = 'Please select a valid category type.';
                } elseif ($name === '' || mb_strlen($name) > 100) {
                    $flashErr = 'Category name is required and must be 100 characters or fewer.';
                } else {
                    $curStmt = db()->prepare("SELECT id, category_type, name FROM categories WHERE id = :id");
                    $curStmt->execute([':id' => $id]);
                    $cur = $curStmt->fetch();
                    if (!$cur) {
                        $flashErr = 'Category not found.';
                    } else {
                        $dup = db()->prepare(
                            "SELECT id FROM categories WHERE category_type = :t AND LOWER(name) = LOWER(:n) AND id <> :id LIMIT 1"
                        );
                        $dup->execute([':t' => $type, ':n' => $name, ':id' => $id]);
                        if ($dup->fetch()) {
                            $flashErr = "Another {$type} category named \"{$name}\" already exists.";
                        } else {
                            $upd = db()->prepare(
                                "UPDATE categories SET category_type = :t, name = :n WHERE id = :id"
                            );
                            $upd->execute([':t' => $type, ':n' => $name, ':id' => $id]);
                            log_category_audit(
                                'Update category',
                                $id,
                                "From [{$cur['category_type']}] {$cur['name']} -> [{$type}] {$name}"
                            );
                            $flashOk = "Updated category to \"{$name}\".";
                        }
                    }
                }
            } elseif ($action === 'delete') {
                $id = (int)($_POST['id'] ?? 0);
                if ($id <= 0) {
                    $flashErr = 'Invalid category ID.';
                } else {
                    $curStmt = db()->prepare("SELECT id, category_type, name FROM categories WHERE id = :id");
                    $curStmt->execute([':id' => $id]);
                    $cur = $curStmt->fetch();
                    if (!$cur) {
                        $flashErr = 'Category not found.';
                    } else {
                        $del = db()->prepare("DELETE FROM categories WHERE id = :id");
                        $del->execute([':id' => $id]);
                        log_category_audit(
                            'Delete category',
                            $id,
                            "Deleted [{$cur['category_type']}] {$cur['name']}"
                        );
                        $flashOk = "Deleted category \"{$cur['name']}\". Linked records (if any) are now uncategorized.";
                    }
                }
            }
        } catch (PDOException $e) {
            error_log('[CWIMS categories POST] ' . $e->getMessage());
            $flashErr = 'Database error while saving category changes.';
        }
    }
}

/* ---- filters & queries ---- */
$filterType = strtolower(trim((string)($_GET['type'] ?? 'all')));
if ($filterType !== 'all' && !array_key_exists($filterType, CATEGORY_TYPES)) {
    $filterType = 'all';
}
$search = trim((string)($_GET['q'] ?? ''));
$editId = (int)($_GET['edit'] ?? 0);

$dbErr = '';
$typeCounts = ['total' => 0, 'material' => 0, 'equipment' => 0, 'expense' => 0];
$categories = [];
$cnt = admin_sidebar_counts();

try {
    $cntRows = db()->query(
        "SELECT category_type, COUNT(*) AS n FROM categories GROUP BY category_type"
    )->fetchAll();
    foreach ($cntRows as $r) {
        $t = (string)$r['category_type'];
        $n = (int)$r['n'];
        if (isset($typeCounts[$t])) {
            $typeCounts[$t] = $n;
        }
        $typeCounts['total'] += $n;
    }

    $sql = "SELECT
                c.id,
                c.category_type,
                c.name,
                COALESCE(m.cnt, 0) AS material_count,
                COALESCE(eq.cnt, 0) AS equipment_count,
                COALESCE(ex.cnt, 0) AS expense_count
            FROM categories c
            LEFT JOIN (
                SELECT category_id, COUNT(*) AS cnt FROM materials WHERE category_id IS NOT NULL GROUP BY category_id
            ) m ON m.category_id = c.id
            LEFT JOIN (
                SELECT category_id, COUNT(*) AS cnt FROM equipment WHERE category_id IS NOT NULL GROUP BY category_id
            ) eq ON eq.category_id = c.id
            LEFT JOIN (
                SELECT category_id, COUNT(*) AS cnt FROM expenses WHERE category_id IS NOT NULL GROUP BY category_id
            ) ex ON ex.category_id = c.id
            WHERE 1 = 1";

    $params = [];
    if ($filterType !== 'all') {
        $sql .= " AND c.category_type = :type";
        $params[':type'] = $filterType;
    }
    if ($search !== '') {
        $sql .= " AND (c.name LIKE :q OR CAST(c.id AS CHAR) LIKE :q_id)";
        $params[':q'] = '%' . $search . '%';
        $params[':q_id'] = $search . '%';
    }
    $sql .= " ORDER BY FIELD(c.category_type, 'material', 'equipment', 'expense'), c.name ASC, c.id ASC";

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $categories = $stmt->fetchAll();
} catch (Throwable $e) {
    error_log('[CWIMS categories load] ' . $e->getMessage());
    $dbErr = 'Unable to load categories from the database.';
}

$year = date('Y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>Categories | ARCHION</title>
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
.side{overflow-x:hidden}
.side-foot{min-width:0;max-width:100%}
.side-foot .btn.ghost{width:100%;max-width:100%;justify-content:center}

.main{min-width:0}
.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.topbar .grow{flex:1;min-width:0;font-size:.86rem;font-weight:600;color:var(--muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.pillbtn{display:inline-flex;align-items:center;gap:8px;border:1px solid #dcdcd8;background:#fff;color:var(--ink);font-weight:700;font-size:.82rem;border-radius:8px;padding:9px 14px;transition:all .2s;box-shadow:var(--shadow-sm)}
.pillbtn:hover{background:var(--paper);box-shadow:var(--shadow-md)}
.pillbtn svg{width:16px;height:16px}

.content{padding:clamp(16px,3vw,32px);display:grid;gap:20px;max-width:1560px}
.hello{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:flex-end;gap:14px}
.hello h1{font-size:clamp(1.7rem,3vw,2.2rem);font-weight:800}
.hello p{color:var(--muted);font-size:.9rem;margin-top:4px}

.kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media(max-width:900px){.kpis{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:520px){.kpis{grid-template-columns:minmax(0,1fr)}}
.kpi{background:#fff;border:1px solid var(--line);border-radius:16px;padding:20px 22px;box-shadow:var(--shadow-sm);transition:transform .2s,box-shadow .2s}
.kpi:hover{transform:translateY(-2px);box-shadow:var(--shadow-md)}
.kpi .lbl{display:block;font-size:.74rem;font-weight:800;text-transform:uppercase;letter-spacing:.05em;color:var(--muted)}
.kpi .val{font-size:clamp(1.85rem,2.8vw,2.35rem);font-weight:800;letter-spacing:-.03em;line-height:1.12;margin-top:8px;color:var(--ink)}
.kpi .val.ok{color:var(--ok-ink)}
.kpi .val.warn{color:var(--warn)}
.kpi .val.info{color:#1e427a}

.filter-bar{background:#fff;border:1px solid var(--line);border-radius:16px;padding:14px 18px;box-shadow:var(--shadow-sm);display:flex;flex-wrap:wrap;gap:12px;justify-content:space-between;align-items:center}
.search-wrap{position:relative;flex:1 1 280px;max-width:440px}
.search-wrap input{width:100%;padding:9px 14px;border:1px solid #d6d6d2;border-radius:10px;background:#fff;color:var(--ink);font-size:.88rem;font-weight:500}
.search-wrap input:focus{outline:none;border-color:var(--forest)}
.filter-right{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.tabs{display:flex;flex-wrap:wrap;gap:6px}
.tab{padding:7px 13px;border-radius:999px;font-size:.8rem;font-weight:700;background:var(--paper);color:var(--muted);border:1px solid var(--line);transition:all .15s}
.tab:hover{background:#fff;color:var(--ink)}
.tab.on{background:var(--forest);color:var(--lime);border-color:var(--forest)}

.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:var(--shadow-sm)}
.card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:16px}
.card-head h2{font-size:1.1rem;font-weight:800}
.card-head p{color:var(--muted);font-size:.82rem;margin-top:2px}

.msg{padding:13px 16px;border-radius:10px;font-size:.86rem;font-weight:600;border-left:4px solid}
.msg.err{background:var(--err-bg);color:var(--err);border:1px solid var(--err-border);border-left-width:4px;border-left-color:var(--err)}
.msg.ok{background:var(--ok-bg);color:var(--ok-ink);border:1px solid var(--lime-d);border-left-width:4px;border-left-color:#4f8a1e}

.create-form{display:grid;grid-template-columns:minmax(180px,240px) minmax(220px,1fr) auto;gap:12px;align-items:end}
@media(max-width:760px){.create-form{grid-template-columns:minmax(0,1fr)}}
.field label{display:block;font-size:.74rem;font-weight:800;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);margin-bottom:6px}
.field input,.field select{width:100%;padding:10px 12px;border:1px solid #d6d6d2;border-radius:10px;background:#fff;color:var(--ink);font-size:.88rem;font-weight:600}
.field input:focus,.field select:focus{outline:none;border-color:var(--forest)}

.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;background:var(--lime);color:var(--forest);border:1px solid var(--lime-d);font-weight:800;font-size:.84rem;padding:10px 16px;border-radius:10px;transition:all .2s}
.btn:hover{background:var(--lime-d)}
.btn.dark{background:var(--forest);color:#fff;border-color:var(--forest)}
.btn.dark:hover{background:var(--forest-2)}
.btn.sm{padding:6px 11px;font-size:.78rem;border-radius:8px}
.btn.outline{background:#fff;color:var(--ink);border-color:#d6d6d2}
.btn.outline:hover{background:var(--paper)}
.btn.danger{background:var(--err-bg);color:var(--err);border-color:var(--err-border)}
.btn.danger:hover{background:#f9e2e0}

.tbl-wrap{overflow-x:auto}
table{width:100%;border-collapse:collapse;font-size:.88rem}
th,td{padding:12px;text-align:left;border-bottom:1px solid var(--line);vertical-align:middle}
th{font-size:.74rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);background:var(--paper)}
tr:hover td{background:#fafaf8}

.chip{display:inline-block;padding:3px 10px;border-radius:999px;font-size:.72rem;font-weight:800;letter-spacing:.02em}
.chip.material{background:var(--ok-bg);color:var(--ok-ink)}
.chip.equipment{background:var(--warn-bg);color:var(--warn)}
.chip.expense{background:#e7effc;color:#1e427a}
.chip.muted{background:var(--grey);color:var(--muted)}

.usage{display:flex;flex-wrap:wrap;gap:6px}
.acts{display:flex;flex-wrap:wrap;gap:6px;justify-content:flex-end}
.inline-edit{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.inline-edit input,.inline-edit select{padding:7px 10px;border:1px solid #c9c9c4;border-radius:8px;font-size:.84rem;font-weight:600;background:#fff}
.empty{color:var(--muted);font-size:.88rem;padding:24px;border:1px dashed #cfcfca;border-radius:12px;text-align:center;background:var(--paper)}
.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0 8px;font-weight:500}
</style>
</head>
<body>
<div class="app">

<?php admin_sidebar_render($user, 'categories.php', $cnt, true, true); ?>

<div class="main">
    <header class="topbar">
        <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu" aria-expanded="false"><?= admin_sidebar_ico('menu') ?></button>
        <div class="grow"><?= h(date('l, F j, Y')) ?></div>
        <a class="pillbtn" href="dashboard.php">Dashboard</a>
    </header>

    <main class="content">
        <section class="hello">
            <div>
                <h1>Categories</h1>
                <p>Manage shared categories for materials, equipment, and expenses.</p>
            </div>
        </section>

        <?php if ($flashErr !== ''): ?>
            <div class="msg err" role="alert"><?= h($flashErr) ?></div>
        <?php elseif ($flashOk !== ''): ?>
            <div class="msg ok" role="status"><?= h($flashOk) ?></div>
        <?php endif; ?>

        <?php if ($dbErr !== ''): ?>
            <div class="msg err" role="alert"><?= h($dbErr) ?></div>
        <?php endif; ?>

        <section class="kpis" aria-label="Category counts">
            <div class="kpi">
                <span class="lbl">Total categories</span>
                <div class="val"><?= (int)$typeCounts['total'] ?></div>
            </div>
            <div class="kpi">
                <span class="lbl">Material</span>
                <div class="val ok"><?= (int)$typeCounts['material'] ?></div>
            </div>
            <div class="kpi">
                <span class="lbl">Equipment</span>
                <div class="val warn"><?= (int)$typeCounts['equipment'] ?></div>
            </div>
            <div class="kpi">
                <span class="lbl">Expense</span>
                <div class="val info"><?= (int)$typeCounts['expense'] ?></div>
            </div>
        </section>

        <section class="card" aria-labelledby="addCatTitle">
            <div class="card-head">
                <div>
                    <h2 id="addCatTitle">Add category</h2>
                    <p>Create a lookup entry for materials, equipment, or expenses.</p>
                </div>
            </div>
            <form method="post" class="create-form">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="action" value="create">

                <div class="field">
                    <label for="catType">Category type</label>
                    <select id="catType" name="category_type" required>
                        <?php foreach (CATEGORY_TYPES as $key => $label): ?>
                            <option value="<?= h($key) ?>" <?= $filterType === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label for="catName">Category name</label>
                    <input id="catName" name="name" type="text" maxlength="100" placeholder="e.g., Electrical Supplies" required>
                </div>

                <button type="submit" class="btn">Save category</button>
            </form>
        </section>

        <form method="get" class="filter-bar" aria-label="Filter categories">
            <div class="search-wrap">
                <input type="search" name="q" value="<?= h($search) ?>" placeholder="Search category name or ID...">
            </div>
            <div class="filter-right">
                <div class="tabs" role="tablist" aria-label="Filter by category type">
                    <?php
                    $tabs = ['all' => 'All'] + CATEGORY_TYPES;
                    foreach ($tabs as $tKey => $tLabel):
                        $url = 'categories.php?type=' . urlencode($tKey) . ($search !== '' ? '&q=' . urlencode($search) : '');
                    ?>
                        <a class="tab<?= $filterType === $tKey ? ' on' : '' ?>" href="<?= h($url) ?>"><?= h($tLabel) ?></a>
                    <?php endforeach; ?>
                </div>
                <?php if ($filterType !== 'all'): ?>
                    <input type="hidden" name="type" value="<?= h($filterType) ?>">
                <?php endif; ?>
                <button type="submit" class="btn sm outline">Search</button>
                <?php if ($search !== '' || $filterType !== 'all'): ?>
                    <a class="btn sm outline" href="categories.php">Reset</a>
                <?php endif; ?>
            </div>
        </form>

        <section class="card" aria-labelledby="catListTitle">
            <div class="card-head">
                <div>
                    <h2 id="catListTitle">Category directory</h2>
                    <p>Showing <?= count($categories) ?> matching <?= count($categories) === 1 ? 'category' : 'categories' ?>.</p>
                </div>
            </div>

            <?php if (!$categories): ?>
                <div class="empty">No categories match your current filter.</div>
            <?php else: ?>
                <div class="tbl-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Type</th>
                                <th>Name</th>
                                <th>Linked items</th>
                                <th style="text-align:right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($categories as $row):
                                $id = (int)$row['id'];
                                $type = (string)$row['category_type'];
                                $name = (string)$row['name'];
                                $mCnt = (int)$row['material_count'];
                                $eqCnt = (int)$row['equipment_count'];
                                $exCnt = (int)$row['expense_count'];
                                $isEditing = ($editId === $id);
                            ?>
                                <tr>
                                    <td>#<?= $id ?></td>
                                    <?php if ($isEditing): ?>
                                        <td colspan="4">
                                            <form method="post" class="inline-edit">
                                                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                                <input type="hidden" name="action" value="update">
                                                <input type="hidden" name="id" value="<?= $id ?>">
                                                <select name="category_type" aria-label="Category type">
                                                    <?php foreach (CATEGORY_TYPES as $k => $lbl): ?>
                                                        <option value="<?= h($k) ?>" <?= $type === $k ? 'selected' : '' ?>><?= h($lbl) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <input type="text" name="name" value="<?= h($name) ?>" maxlength="100" required aria-label="Category name">
                                                <button type="submit" class="btn sm dark">Update</button>
                                                <a class="btn sm outline" href="categories.php">Cancel</a>
                                            </form>
                                        </td>
                                    <?php else: ?>
                                        <td><span class="chip <?= h($type) ?>"><?= h(CATEGORY_TYPES[$type] ?? ucfirst($type)) ?></span></td>
                                        <td><strong><?= h($name) ?></strong></td>
                                        <td>
                                            <div class="usage">
                                                <?php if ($mCnt > 0): ?><span class="chip muted"><?= $mCnt ?> material<?= $mCnt === 1 ? '' : 's' ?></span><?php endif; ?>
                                                <?php if ($eqCnt > 0): ?><span class="chip muted"><?= $eqCnt ?> equipment</span><?php endif; ?>
                                                <?php if ($exCnt > 0): ?><span class="chip muted"><?= $exCnt ?> expense<?= $exCnt === 1 ? '' : 's' ?></span><?php endif; ?>
                                                <?php if ($mCnt === 0 && $eqCnt === 0 && $exCnt === 0): ?><span class="chip muted">Unused</span><?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="acts">
                                                <a class="btn sm outline" href="categories.php?edit=<?= $id ?><?= $filterType !== 'all' ? '&type=' . urlencode($filterType) : '' ?><?= $search !== '' ? '&q=' . urlencode($search) : '' ?>">Edit</a>
                                                <form method="post" style="display:inline" onsubmit="return confirm('Delete category &quot;<?= h(addslashes($name)) ?>&quot;?');">
                                                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="id" value="<?= $id ?>">
                                                    <button type="submit" class="btn sm danger">Delete</button>
                                                </form>
                                            </div>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>
    </main>
</div>
</div>
</body>
</html>