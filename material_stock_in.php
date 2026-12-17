<?php
require_once __DIR__ . '/../config/auth.php';
$user = require_role('Admin');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/_sidebar.php';
if (!function_exists('h')) { function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('qty')) { function qty($v): string { return rtrim(rtrim(number_format((float)$v, 2, '.', ','), '0'), '.'); } }
if (empty($_SESSION['materials_csrf'])) $_SESSION['materials_csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['materials_csrf'];
$mid = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$mid || $mid < 1) { header('Location: materials.php'); exit; }
$errors = [];
try {
    $st = db()->prepare("SELECT m.*, c.name AS category_name FROM materials m LEFT JOIN categories c ON c.id=m.category_id AND c.category_type='material' WHERE m.id=?");
    $st->execute([$mid]);
    $material = $st->fetch();
    if (!$material) { header('Location: materials.php'); exit; }
} catch (Throwable $e) { http_response_code(500); exit('Database error.'); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) $errors[] = 'Your session expired. Please refresh and try again.';
    $rawQty = trim((string)($_POST['quantity'] ?? ''));
    $quantity = is_numeric($rawQty) ? (float)$rawQty : null;
    $remarks = trim((string)($_POST['remarks'] ?? ''));
    if ($quantity === null || $quantity <= 0) $errors[] = 'Stock-in quantity must be greater than zero.';
    if ($quantity !== null && $quantity > 9999999999) $errors[] = 'Stock-in quantity is too large.';
    if (mb_strlen($remarks) > 500) $errors[] = 'Remarks must be 500 characters or fewer.';
    if (!$errors) {
        try {
            db()->beginTransaction();
            $lock = db()->prepare('SELECT id, stock_quantity FROM materials WHERE id=? FOR UPDATE');
            $lock->execute([$mid]);
            $row = $lock->fetch();
            if (!$row) throw new RuntimeException('Material record no longer exists.');
            db()->prepare('UPDATE materials SET stock_quantity = stock_quantity + ? WHERE id=?')->execute([$quantity, $mid]);
            db()->prepare("INSERT INTO material_transactions (material_id, quantity, transaction_type, recorded_by, remarks) VALUES (?, ?, 'in', ?, ?)")
                ->execute([$mid, $quantity, $user['id'] ?? null, $remarks !== '' ? $remarks : 'Stock-in']);
            db()->commit();
            audit_log($user['id'] ?? null, 'Stock in Material', 'materials', (int)$mid, 'Added ' . qty($quantity) . ' ' . $material['unit'] . ' to ' . $material['material_name']);
            header('Location: material_details.php?id=' . (int)$mid);
            exit;
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            $errors[] = 'Could not record stock-in: ' . $e->getMessage();
        }
    }
}
$current = (float)$material['stock_quantity'];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Stock In | ARCHION</title><link rel="preconnect" href="https://fonts.googleapis.com"><link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet"><style>
:root{--lime:#C6E86B;--lime-d:#B3D84F;--forest:#0F2019;--ink:#111;--paper:#F6F6F4;--muted:#5d6560;--line:#e6e6e2;--err:#8a2a22;--err-bg:#fdf2f1;--font:'Manrope',system-ui,sans-serif}*{box-sizing:border-box;margin:0}body{font-family:var(--font);background:var(--paper);color:var(--ink);line-height:1.55}a{color:inherit;text-decoration:none}svg{display:block}<?= admin_sidebar_css() ?>.main{min-width:0}.topbar{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line);font-size:.85rem;color:var(--muted);font-weight:700}.topbar .crumb{flex:1;min-width:0;display:flex;align-items:center;gap:8px;overflow:hidden}.topbar .crumb a:hover{color:var(--ink)}.content{width:min(760px,100%);margin:auto;padding:clamp(20px,4vw,48px);display:grid;gap:20px}.head h1{font-size:clamp(1.7rem,3vw,2.4rem);font-weight:800;letter-spacing:-.03em}.head p{color:var(--muted);margin-top:6px}.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:clamp(22px,4vw,34px);box-shadow:0 2px 8px #00000008}.meta{display:flex;flex-wrap:wrap;gap:10px 22px;background:var(--paper);border:1px solid var(--line);border-radius:10px;padding:12px 14px;color:var(--muted);font-size:.82rem;font-weight:600;margin-bottom:22px}.meta b{color:var(--ink)}.form{display:grid;gap:18px}.group{display:grid;gap:6px}.group label{font-size:.83rem;font-weight:800}.group small{font-size:.75rem;color:var(--muted)}input,textarea{width:100%;font:inherit;background:var(--paper);border:1px solid var(--line);border-radius:8px;padding:11px 12px}input:focus,textarea:focus{outline:3px solid #c6e86b55;border-color:var(--lime-d);background:#fff}textarea{min-height:110px;resize:vertical}.actions{display:flex;justify-content:flex-end;gap:10px;border-top:1px solid var(--line);padding-top:20px;margin-top:4px}.btn{display:inline-flex;text-decoration:none;border:0;border-radius:8px;padding:10px 16px;font:700 .88rem var(--font);cursor:pointer}.primary{background:var(--lime)}.primary:hover{background:var(--lime-d)}.outline{background:#fff;color:var(--ink);border:1px solid var(--line)}.msg{padding:14px 16px;border-left:4px solid var(--err);background:var(--err-bg);color:var(--err);border-radius:8px;font-size:.87rem}.foot{text-align:center;color:var(--muted);font-size:.76rem}@media(max-width:520px){.content{padding:20px 14px}.actions{flex-direction:column-reverse}.btn{justify-content:center;width:100%}}
</style></head><body><div class="app"><?php admin_sidebar_render($user, 'materials.php', null, true, true); ?><main class="main"><div class="topbar"><button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu" aria-expanded="false"><?= admin_sidebar_ico('menu') ?></button><div class="crumb"><a href="materials.php">Materials</a> / <a href="material_details.php?id=<?= (int)$mid ?>"><?= h($material['material_name']) ?></a> / Stock in</div></div><section class="content"><header class="head"><h1>Record Stock In</h1><p>Add received inventory and keep the material transaction history complete.</p></header><?php if($errors): ?><div class="msg"><?= h(implode(' ', $errors)) ?></div><?php endif; ?><section class="card"><div class="meta"><span>Material <b><?= h($material['material_name']) ?></b></span><span>Code <b><?= h($material['material_code'] ?: '—') ?></b></span><span>Current stock <b><?= h(qty($current)) ?> <?= h($material['unit']) ?></b></span></div><form class="form" method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><div class="group"><label for="quantity">Quantity received *</label><input id="quantity" name="quantity" type="number" min="0.01" step="0.01" value="<?= h($_POST['quantity'] ?? '') ?>" required autofocus><small>This amount increases the material stock and creates an <code>in</code> transaction.</small></div><div class="group"><label for="remarks">Remarks</label><textarea id="remarks" name="remarks" maxlength="500" placeholder="Supplier delivery, purchase order, or receiving note..."><?= h($_POST['remarks'] ?? '') ?></textarea></div><div class="actions"><a class="btn outline" href="material_details.php?id=<?= (int)$mid ?>">Cancel</a><button class="btn primary" type="submit">Record Stock In</button></div></form></section><div class="foot">&copy; <?= date('Y') ?> ARCHION CWIMS. All rights reserved.</div></section></main></div></body></html>
