<?php
/*
 * ARCHION - seed the project portfolio with starter content.
 * Put this file in /admin next to project_details.php, open it as Admin:
 *     seed_project_portfolio.php            -> pick a project (or all) and press the button
 * Fills ONLY what is empty, so it is safe to run twice. Everything it creates is labelled
 * "(sample)" so you can swap it for real uploads / edits from project_details.php.
 *
 * Fills: description, stakeholders, milestones (start date -> today), cover image,
 * design gallery, plans & drawings, contract + permit, progress photo journal, other documents.
 *
 * Run project_details.php?id=<any id> once first so the 3 portfolio tables exist.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('Admin');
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
if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
if (empty($_SESSION['seed_csrf'])) $_SESSION['seed_csrf'] = bin2hex(random_bytes(16));

function has_table(string $t): bool {
    $st = db()->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
    $st->execute([$t]); return (int)$st->fetchColumn() > 0;
}
function cols(string $t): array {
    $st = db()->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?');
    $st->execute([$t]); return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
}
function count_rows(string $table, int $pid, string $extra = '', array $p = []): int {
    $st = db()->prepare("SELECT COUNT(*) FROM $table WHERE project_id = ? $extra");
    $st->execute(array_merge([$pid], $p)); return (int)$st->fetchColumn();
}
function storage_dir(int $pid): string {
    $root = __DIR__ . '/../storage/project_files';
    if (!is_dir($root)) @mkdir($root, 0755, true);
    if (!is_dir($root)) { $root = __DIR__ . '/project_files_storage'; if (!is_dir($root)) @mkdir($root, 0755, true); }
    if (is_dir($root) && !is_file($root . '/.htaccess')) {
        @file_put_contents($root . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        @file_put_contents($root . '/index.html', '');
    }
    $dir = $root . '/' . $pid;
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    return $dir;
}

/* ---------- placeholder generators ---------- */
function big_text($img, string $s, int $x, int $y, int $col, int $scale = 3): void {
    $w = imagefontwidth(5) * strlen($s); $hgt = imagefontheight(5);
    $tmp = imagecreatetruecolor($w, $hgt); imagesavealpha($tmp, true);
    imagefill($tmp, 0, 0, imagecolorallocatealpha($tmp, 0, 0, 0, 127));
    imagestring($tmp, 5, 0, 0, $s, imagecolorallocate($tmp, 255, 255, 255));
    imagecopyresized($img, $tmp, $x, $y, 0, 0, $w * $scale, $hgt * $scale, $w, $hgt);
    imagedestroy($tmp);
}
function make_image(string $label, string $sub, float $pct, int $variant = 0): string {
    $W = 1280; $H = 720; $img = imagecreatetruecolor($W, $H);
    $skies = [[120,170,220],[240,170,120],[150,190,210],[90,120,170]];
    $s = $skies[$variant % 4];
    for ($y = 0; $y < $H; $y++) {
        $k = $y / $H;
        imageline($img, 0, $y, $W, $y, imagecolorallocate($img, (int)($s[0]+(255-$s[0])*$k*.6), (int)($s[1]+(255-$s[1])*$k*.6), (int)($s[2]+(255-$s[2])*$k*.5)));
    }
    imagefilledrectangle($img, 0, 560, $W, $H, imagecolorallocate($img, 90, 110, 70));
    imagefilledrectangle($img, 0, 600, $W, $H, imagecolorallocate($img, 120, 105, 85));
    $bw = 520; $bx = 380; $maxH = 400; $bh = max(14, (int)($maxH * min(100, $pct) / 100));
    $wall = imagecolorallocate($img, 205, 200, 190); $dark = imagecolorallocate($img, 60, 70, 80);
    $glass = imagecolorallocate($img, 120, 160, 190);
    imagefilledrectangle($img, $bx, 560 - $bh, $bx + $bw, 560, $wall);
    $floors = max(1, (int)floor($bh / 80));
    for ($f = 0; $f < $floors; $f++) for ($c = 0; $c < 6; $c++)
        imagefilledrectangle($img, $bx + 30 + $c * 82, 560 - ($f + 1) * 80 + 18, $bx + 30 + $c * 82 + 52, 560 - ($f + 1) * 80 + 58, $pct >= 95 ? $glass : $dark);
    if ($pct < 95) { // scaffolding + crane while building
        imagesetthickness($img, 4);
        imageline($img, $bx + $bw + 60, 560, $bx + $bw + 60, 130, imagecolorallocate($img, 230, 170, 30));
        imageline($img, $bx + 120, 130, $bx + $bw + 160, 130, imagecolorallocate($img, 230, 170, 30));
        imageline($img, $bx + 200, 130, $bx + 200, 130 + (int)(250 - $bh * .4), imagecolorallocate($img, 80, 80, 80));
        imagesetthickness($img, 1);
    } else {
        imagefilledrectangle($img, $bx - 10, 560 - $bh - 14, $bx + $bw + 10, 560 - $bh, $dark);
    }
    $bar = imagecolorallocatealpha($img, 15, 32, 25, 40);
    imagefilledrectangle($img, 0, 0, $W, 104, $bar);
    big_text($img, substr($label, 0, 46), 24, 8, 0, 3);
    big_text($img, substr($sub, 0, 60), 24, 64, 0, 2);
    ob_start(); imagejpeg($img, null, 82); imagedestroy($img); return (string)ob_get_clean();
}
function pdf_esc(string $s): string { return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], preg_replace('/[^\x20-\x7E]/', '?', $s)); }
function make_pdf(string $title, array $lines): string {
    $c = "BT /F1 20 Tf 56 780 Td (" . pdf_esc($title) . ") Tj ET\n";
    $y = 740; foreach ($lines as $l) { $c .= "BT /F1 11 Tf 56 $y Td (" . pdf_esc($l) . ") Tj ET\n"; $y -= 18; }
    $o = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
          3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
          4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
          5 => '<< /Length ' . strlen($c) . " >>\nstream\n$c" . 'endstream'];
    $pdf = "%PDF-1.4\n"; $off = [];
    foreach ($o as $n => $body) { $off[$n] = strlen($pdf); $pdf .= "$n 0 obj\n$body\nendobj\n"; }
    $x = strlen($pdf); $pdf .= "xref\n0 6\n0000000000 65535 f \n";
    foreach ($off as $v) $pdf .= sprintf("%010d 00000 n \n", $v);
    return $pdf . "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n$x\n%%EOF";
}

/* ---------- seeding one project ---------- */
function seed_project(array $p, int $uid): array {
    $log = []; $pid = (int)$p['id']; $today = date('Y-m-d');
    $name = (string)($p['project_name'] ?? 'Project'); $client = (string)($p['client_name'] ?? '');
    $start = $p['start_date'] ?: null; $end = $p['end_date'] ?: null; $status = (string)($p['status'] ?? 'ongoing');
    $st = db()->prepare("SELECT COALESCE((SELECT percentage_complete FROM progress_reports WHERE project_id = ? AND status = 'approved' ORDER BY report_date DESC, id DESC LIMIT 1), 0)");
    $st->execute([$pid]); $pct = (float)$st->fetchColumn(); if ($status === 'completed') $pct = 100;

    /* 1. description */
    $cands = ['description', 'project_description', 'overview', 'scope_of_work', 'scope', 'details', 'summary'];
    $have = array_map('strtolower', cols('projects')); $dcol = null;
    foreach ($cands as $c) if (in_array($c, $have, true)) { $dcol = $c; break; }
    if (!$dcol) { db()->exec('ALTER TABLE projects ADD COLUMN description TEXT NULL'); $dcol = 'description'; $log[] = 'Added projects.description column.'; }
    $cur = db()->prepare("SELECT `$dcol` FROM projects WHERE id = ?"); $cur->execute([$pid]);
    if (trim((string)$cur->fetchColumn()) === '') {
        $txt = "$name" . ($client !== '' ? " is a construction project for $client" : " is a construction project")
             . (!empty($p['location']) ? " located at " . $p['location'] : '') . ". "
             . "The scope covers site mobilization, earthworks and foundation, structural works, building envelope, mechanical-electrical-plumbing installation, finishes and turnover. "
             . ($start ? "Work started on " . date('F j, Y', strtotime($start)) . ($end ? " with a target completion of " . date('F j, Y', strtotime($end)) : '') . '. ' : '')
             . "(Sample description. Replace it with the approved scope of work.)";
        db()->prepare("UPDATE projects SET `$dcol` = ? WHERE id = ?")->execute([$txt, $pid]);
        $log[] = 'Wrote project description.';
    } else $log[] = 'Description already set. Skipped.';

    /* 2. stakeholders */
    if (!count_rows('project_stakeholders', $pid)) {
        $org = $client !== '' ? $client : null;
        $rows = [["Sample Client Rep", "Client / Owner", $org], ["Sample Structural Consultant", "Consultant", null],
                 ["Sample Building Official", "Government liaison", "Local Government Unit"], ["Sample Supplier Contact", "Supplier", null]];
        $ins = db()->prepare('INSERT INTO project_stakeholders (project_id, name, role, organization) VALUES (?,?,?,?)');
        foreach ($rows as $r) $ins->execute([$pid, $r[0], $r[1], $r[2]]);
        $log[] = 'Added ' . count($rows) . ' stakeholders.';
    } else $log[] = 'Stakeholders already exist. Skipped.';

    /* 3. milestones spread from start date to the target end, status tied to current progress */
    if (!count_rows('project_milestones', $pid)) {
        if ($start && $end && strtotime($end) > strtotime($start)) {
            $stages = ['Mobilization & site setup', 'Excavation & earthworks', 'Foundation complete', 'Structural frame complete',
                       'Roofing & building envelope', 'MEP rough-in', 'Interior finishes', 'Inspection & turnover'];
            $n = count($stages); $span = strtotime($end) - strtotime($start); $inprog = false;
            $ins = db()->prepare('INSERT INTO project_milestones (project_id, title, due_date, completed_date, status, sort_order) VALUES (?,?,?,?,?,?)');
            foreach ($stages as $i => $t) {
                $due = date('Y-m-d', strtotime($start) + (int)round($span * ($i + 1) / $n));
                $needPct = ($i + 1) / $n * 100;
                if ($status === 'completed' || $pct >= $needPct) { $s = 'done'; $comp = min($due, $today); }
                elseif ($due < $today) { $s = 'delayed'; $comp = null; }
                elseif (!$inprog && $start <= $today) { $s = 'in_progress'; $inprog = true; $comp = null; }
                else { $s = 'pending'; $comp = null; }
                $ins->execute([$pid, $t, $due, $comp, $s, $i]);
            }
            $log[] = "Added $n milestones from " . date('M j, Y', strtotime($start)) . ' to ' . date('M j, Y', strtotime($end)) . '.';
        } else $log[] = 'Milestones skipped: the project needs both a start date and an end date.';
    } else $log[] = 'Milestones already exist. Skipped.';

    /* 4. files (needs GD for images) */
    $gd = function_exists('imagecreatetruecolor');
    $dir = storage_dir($pid);
    $ins = db()->prepare('INSERT INTO project_files (project_id, category, title, description, original_name, stored_name, mime_type, size_bytes, taken_on, uploaded_by) VALUES (?,?,?,?,?,?,?,?,?,?)');
    $save = function (string $cat, string $title, string $orig, string $ext, string $mime, string $bytes, ?string $taken = null) use ($ins, $dir, $pid, $uid) {
        $stored = bin2hex(random_bytes(12)) . '.' . $ext;
        file_put_contents($dir . '/' . $stored, $bytes);
        $ins->execute([$pid, $cat, $title, 'Sample placeholder - replace with the real file', $orig, $stored, $mime, strlen($bytes), $taken, $uid ?: null]);
    };
    $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($name)); $slug = trim($slug, '-') ?: 'project';

    if (!$gd) {
        $log[] = 'PHP GD extension is not enabled, so sample images were skipped (enable extension=gd in php.ini).';
    } else {
        if (!count_rows('project_files', $pid, "AND category IN ('cover','render','gallery')")) {
            $save('cover', 'Project cover (sample)', "$slug-cover.jpg", 'jpg', 'image/jpeg', make_image($name, 'Cover image (sample)', 100, 0));
            foreach (['Front elevation', 'Side elevation', 'Aerial view'] as $i => $t)
                $save('render', "$t render (sample)", "$slug-render-" . ($i + 1) . '.jpg', 'jpg', 'image/jpeg', make_image($name, "$t - design render (sample)", 100, $i + 1));
            $log[] = 'Added cover image and 3 design renders.';
        } else $log[] = 'Cover/gallery images already exist. Skipped.';

        if (!count_rows('project_files', $pid, "AND category = 'progress'")) {
            if ($start && $start <= $today) {
                $last = ($status === 'completed' && $end) ? min($end, $today) : $today;
                $span = max(1, strtotime($last) - strtotime($start)); $shots = 6;
                for ($i = 0; $i < $shots; $i++) {
                    $ts = strtotime($start) + (int)round($span * $i / ($shots - 1)); $d = date('Y-m-d', $ts);
                    $pp = $pct * ($ts - strtotime($start)) / $span;
                    $save('progress', 'Site photo ' . date('M j, Y', $ts) . ' (sample)', "$slug-site-$d.jpg", 'jpg', 'image/jpeg', make_image($name, 'Site progress ' . date('M j, Y', $ts) . ' - ' . round($pp) . '% (sample)', max(4, $pp), $i), $d);
                }
                $log[] = "Added $shots progress photos dated from the start date to today.";
            } else $log[] = 'Progress photos skipped: project has not started yet.';
        } else $log[] = 'Progress photos already exist. Skipped.';
    }

    if (!count_rows('project_files', $pid, "AND category = 'plan'")) {
        foreach (['Architectural floor plans', 'Structural framing plan', 'MEP layout'] as $t)
            $save('plan', "$t (sample)", $slug . '-' . strtolower(str_replace(' ', '-', $t)) . '.pdf', 'pdf', 'application/pdf', make_pdf("$t - $name", ["Sample placeholder drawing sheet.", "Replace with the issued-for-construction drawing."]));
        $log[] = 'Added 3 plan / drawing PDFs.';
    } else $log[] = 'Plans already exist. Skipped.';

    if (!count_rows('project_files', $pid, "AND category IN ('contract','permit')")) {
        $save('contract', 'Construction contract (sample)', "$slug-contract.pdf", 'pdf', 'application/pdf', make_pdf("Construction Contract - $name", ["Client: " . ($client ?: 'n/a'), "Sample placeholder. Replace with the signed contract."]));
        $save('permit', 'Building permit (sample)', "$slug-building-permit.pdf", 'pdf', 'application/pdf', make_pdf("Building Permit - $name", ["Sample placeholder. Replace with the official permit."]));
        $log[] = 'Added a contract and a building permit.';
    } else $log[] = 'Contracts/permits already exist. Skipped.';

    if (!count_rows('project_files', $pid, "AND category = 'document'")) {
        $save('document', 'Scope of work (sample)', "$slug-scope-of-work.pdf", 'pdf', 'application/pdf', make_pdf("Scope of Work - $name", ["Sample placeholder document."]));
        $save('document', 'Bill of quantities (sample)', "$slug-bill-of-quantities.pdf", 'pdf', 'application/pdf', make_pdf("Bill of Quantities - $name", ["Sample placeholder document."]));
        $log[] = 'Added 2 documents for the Downloads list.';
    } else $log[] = 'Documents already exist. Skipped.';
    return $log;
}

/* ---------- page ---------- */
$msg = []; $err = null;
try {
    foreach (['project_files', 'project_milestones', 'project_stakeholders'] as $t)
        if (!has_table($t)) $err = "Table $t does not exist yet. Open project_details.php?id=1 once (it creates the tables), then come back.";
    $projects = db()->query('SELECT * FROM projects ORDER BY id')->fetchAll();
    if (!$err && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['seed_csrf'], (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('Session expired. Reload and try again.');
        $which = (string)($_POST['project'] ?? '');
        foreach ($projects as $p) {
            if ($which !== 'all' && (int)$which !== (int)$p['id']) continue;
            $msg[$p['project_name'] ?? ('#' . $p['id'])] = seed_project($p, (int)($user['id'] ?? 0));
        }
    }
} catch (Throwable $e) { $err = $e->getMessage(); error_log('[ARCHION seed] ' . $e->getMessage()); }
?><!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Seed project portfolio | ARCHION</title>
<style>body{font:15px/1.5 system-ui,sans-serif;max-width:720px;margin:40px auto;padding:0 16px;color:#111}
select,button{font:inherit;padding:9px 12px;border-radius:8px;border:1px solid #ccc}button{background:#C6E86B;border-color:#B3D84F;font-weight:700;cursor:pointer}
.err{background:#fdf2f1;border:1px solid #f3c3bf;color:#8a2a22;padding:12px;border-radius:8px}.card{border:1px solid #e6e6e2;border-radius:12px;padding:14px 18px;margin:14px 0}</style></head><body>
<h1>Seed project portfolio</h1>
<p>Fills the empty sections of the project page with clearly-labelled sample content. Sections that already have content are left alone.</p>
<?php if ($err): ?><div class="err"><?= h($err) ?></div><?php endif; ?>
<?php if (!$err): ?>
<form method="post"><input type="hidden" name="csrf" value="<?= h($_SESSION['seed_csrf']) ?>">
<select name="project"><option value="all">All projects</option>
<?php foreach ($projects as $p): ?><option value="<?= (int)$p['id'] ?>"><?= h(($p['project_code'] ?? '') . ' ' . ($p['project_name'] ?? '')) ?></option><?php endforeach; ?></select>
<button type="submit">Add sample content</button></form>
<?php foreach ($msg as $n => $lines): ?><div class="card"><strong><?= h($n) ?></strong><ul><?php foreach ($lines as $l): ?><li><?= h($l) ?></li><?php endforeach; ?></ul></div><?php endforeach; ?>
<?php endif; ?></body></html>