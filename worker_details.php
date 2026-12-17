<?php
/*
 * ARCHION admin worker details: digital worker portfolio & deployment history
 * Opened from workers.php  ->  worker_details.php?id=<worker id>
 *
 * Integration notes
 *  - Reads existing archion_cwims tables (workers, positions, project_assignments, projects, users, audit_log).
 *  - Auto-creates three additive portfolio tables (worker_profiles, worker_files, worker_credentials)
 *    with CREATE TABLE IF NOT EXISTS (gracefully degrades if DB user lacks CREATE privilege).
 *  - Uploaded files are kept outside the web root (../storage/worker_files) and served strictly
 *    through this script after the Admin role check.
 */
require_once __DIR__ . '/../config/auth.php';
$user = require_role('Admin');
require_once __DIR__ . '/_sidebar.php';
if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }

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
try { db()->exec("SET time_zone = '" . date('P') . "'"); }
catch (Throwable $e) { error_log('[ARCHION worker_details] time_zone: ' . $e->getMessage()); }

/* ---- small helpers ---- */
if (!function_exists('h'))      { function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('peso'))   { function peso($n): string { $n = (float)$n; return $n >= 1000000 ? '₱' . number_format($n / 1000000, 2) . 'M' : '₱' . number_format($n, 0); } }
if (!function_exists('pshort')) { function pshort($n): string { $n = (float)$n; if ($n >= 1000000) return '₱' . round($n / 1000000, 1) . 'M'; if ($n >= 1000) return '₱' . round($n / 1000) . 'k'; return '₱' . round($n); } }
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
function wd_money($n): string { return '₱' . number_format((float)$n, 0); }
function wd_bytes($b): string {
    $b = (float)$b;
    if ($b >= 1048576) return round($b / 1048576, 1) . ' MB';
    if ($b >= 1024)    return round($b / 1024) . ' KB';
    return (int)$b . ' B';
}

$dbErrors = [];
$SQLLOG   = [];
function wd_run(string $sql, array $params = [], ?array $tables = null): array {
    global $dbErrors, $SQLLOG;
    if ($tables !== null) $SQLLOG[] = ['tables' => $tables, 'sql' => $sql];
    try {
        $st = db()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    } catch (Throwable $e) {
        error_log('[ARCHION worker_details] ' . $e->getMessage());
        $dbErrors[] = $e->getMessage();
        return [];
    }
}
function wd_has_table(string $t): bool {
    static $c = [];
    if (!isset($c[$t])) {
        try {
            $st = db()->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
            $st->execute([$t]);
            $c[$t] = (int)$st->fetchColumn() > 0;
        } catch (Throwable $e) { $c[$t] = false; }
    }
    return $c[$t];
}

/* ------------------------------------------------------------------
 * Portfolio tables (additive) and protected file storage
 * ------------------------------------------------------------------ */
const WD_MAX_BYTES = 26214400; // 25 MB
const WD_CATS = [
    'portrait'    => 'Profile portrait',
    'cover'       => 'Portfolio cover banner',
    'showcase'    => 'Completed work / craft showcase',
    'certificate' => 'TESDA / Trade certificate',
    'license'     => 'Government ID / License',
    'clearance'   => 'NBI / Medical / Safety clearance',
    'field'       => 'On-site work photo',
    'document'    => 'Resume / Other document',
];
const WD_IMAGE_CATS = ['portrait', 'cover', 'showcase', 'field'];
const WD_ALLOWED = [
    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif',
    'pdf' => 'application/pdf',
    'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'xls' => 'application/vnd.ms-excel', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'zip' => 'application/zip', 'txt' => 'text/plain', 'csv' => 'text/csv',
];
const WD_IMAGE_EXT = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
const WD_CRED_TYPES = [
    'certification' => 'Trade / TESDA Certification',
    'safety'        => 'Safety & Health Training',
    'license'       => 'Trade License / Accreditation',
    'achievement'   => 'Site Commendation / Milestone',
];

function wd_ensure_schema(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    $need = ['worker_profiles', 'worker_files', 'worker_credentials'];
    $missing = array_filter($need, fn($t) => !wd_has_table($t));
    if (!$missing) return $ok = true;

    $ddl = [
        'worker_profiles' => "CREATE TABLE IF NOT EXISTS worker_profiles (
            worker_id INT(11) NOT NULL PRIMARY KEY,
            headline VARCHAR(160) NULL,
            bio TEXT NULL,
            skills VARCHAR(500) NULL,
            years_experience DECIMAL(4,1) NULL,
            address VARCHAR(255) NULL,
            emergency_name VARCHAR(120) NULL,
            emergency_relation VARCHAR(60) NULL,
            emergency_phone VARCHAR(40) NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        'worker_files' => "CREATE TABLE IF NOT EXISTS worker_files (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            worker_id INT(11) NOT NULL,
            category VARCHAR(20) NOT NULL DEFAULT 'document',
            title VARCHAR(160) NOT NULL,
            description VARCHAR(255) NULL,
            original_name VARCHAR(255) NOT NULL,
            stored_name VARCHAR(80) NOT NULL,
            mime_type VARCHAR(100) NOT NULL,
            size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
            taken_on DATE NULL,
            expires_on DATE NULL,
            uploaded_by INT(11) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_wf_worker_cat (worker_id, category)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        'worker_credentials' => "CREATE TABLE IF NOT EXISTS worker_credentials (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            worker_id INT(11) NOT NULL,
            cred_type VARCHAR(30) NOT NULL DEFAULT 'certification',
            title VARCHAR(160) NOT NULL,
            issuer VARCHAR(140) NULL,
            credential_no VARCHAR(80) NULL,
            issued_date DATE NULL,
            expiry_date DATE NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'verified',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_wc_worker (worker_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];

    try {
        foreach ($missing as $t) db()->exec($ddl[$t]);
        return $ok = true;
    } catch (Throwable $e) {
        error_log('[ARCHION worker_details] schema: ' . $e->getMessage());
        return $ok = false;
    }
}

function wd_storage_dir(int $wid): string {
    $root = __DIR__ . '/../storage/worker_files';
    if (!is_dir($root)) @mkdir($root, 0755, true);
    if (!is_dir($root)) {
        $root = __DIR__ . '/worker_files_storage';
        if (!is_dir($root)) @mkdir($root, 0755, true);
    }
    if (is_dir($root) && !is_file($root . '/.htaccess')) {
        @file_put_contents($root . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        @file_put_contents($root . '/index.html', '');
    }
    $dir = $root . '/' . $wid;
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    return $dir;
}
function wd_file_path(array $f): string {
    return wd_storage_dir((int)$f['worker_id']) . '/' . basename((string)$f['stored_name']);
}

/* ------------------------------------------------------------------
 * Load the worker
 * ------------------------------------------------------------------ */
$self     = basename($_SERVER['SCRIPT_NAME'] ?? 'worker_details.php');
$workerId = (int)($_GET['id'] ?? $_POST['worker_id'] ?? 0);
$adminId  = isset($user['id']) ? (int)$user['id'] : null;

$worker = $workerId > 0 ? (wd_run("
    SELECT w.id, w.worker_code, w.full_name, w.position_id, pos.position_name,
           w.daily_rate, w.contact_number, w.status, w.created_at
    FROM workers w
    JOIN positions pos ON pos.id = w.position_id
    WHERE w.id = ?
    LIMIT 1
", [$workerId], ['workers', 'positions'])[0] ?? null) : null;

$schemaOk = $worker ? wd_ensure_schema() : false;

if (empty($_SESSION['wk_csrf'])) {
    $_SESSION['wk_csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['wk_csrf'];

/* ---- Protected file delivery: worker_details.php?id=1&file=7[&dl=1] ---- */
if ($worker && $schemaOk && isset($_GET['file'])) {
    $row  = wd_run('SELECT * FROM worker_files WHERE id = ? AND worker_id = ? LIMIT 1', [(int)$_GET['file'], $workerId])[0] ?? null;
    $path = $row ? wd_file_path($row) : '';
    if (!$row || !is_file($path)) { http_response_code(404); exit('File not found.'); }
    $ext    = strtolower(pathinfo($row['stored_name'], PATHINFO_EXTENSION));
    $inline = empty($_GET['dl']) && in_array($ext, array_merge(WD_IMAGE_EXT, ['pdf']), true);
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: ' . (WD_ALLOWED[$ext] ?? 'application/octet-stream'));
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=300');
    $dlName = preg_replace('/[^A-Za-z0-9._ -]/', '_', (string)$row['original_name']);
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $dlName . '"; filename*=UTF-8\'\'' . rawurlencode((string)$row['original_name']));
    readfile($path);
    exit;
}

/* ------------------------------------------------------------------
 * POST Actions
 * ------------------------------------------------------------------ */
function wd_audit(string $action, string $entity, ?int $recordId, string $remarks): void {
    global $user;
    if (!wd_has_table('audit_log')) return;
    try {
        db()->prepare('INSERT INTO audit_log (user_id, action, entity_name, record_id, remarks, ip_address) VALUES (?,?,?,?,?,?)')
            ->execute([
                isset($user['id']) ? (int)$user['id'] : null,
                mb_substr($action, 0, 100),
                mb_substr($entity, 0, 100),
                $recordId,
                $remarks,
                mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)
            ]);
    } catch (Throwable $e) { error_log('[ARCHION worker_details] audit: ' . $e->getMessage()); }
}
function wd_flash(string $type, string $msg): void { $_SESSION['wd_flash'] = [$type, $msg]; }
function wd_go(int $wid, string $anchor = ''): void {
    global $self;
    header('Location: ' . $self . '?id=' . $wid . ($anchor ? '#' . $anchor : ''));
    exit;
}
function wd_clean_date($v): ?string {
    $v = trim((string)$v);
    if ($v === '') return null;
    $d = DateTime::createFromFormat('Y-m-d', $v);
    return ($d && $d->format('Y-m-d') === $v) ? $v : null;
}
function wd_text($v, int $max): string { return mb_substr(trim((string)$v), 0, $max); }
function wd_anchor_for(string $cat): string {
    return [
        'portrait'    => 'top',
        'cover'       => 'top',
        'showcase'    => 'gallery',
        'certificate' => 'credentials',
        'license'     => 'credentials',
        'clearance'   => 'credentials',
        'field'       => 'fieldphotos',
        'document'    => 'downloads',
    ][$cat] ?? 'downloads';
}

if ($worker && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        wd_flash('err', 'The upload is larger than the server allows (post_max_size ' . ini_get('post_max_size') . ').');
        wd_go($workerId);
    }
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        wd_flash('err', 'Your session expired. Please try again.');
        wd_go($workerId);
    }

    $action = (string)($_POST['action'] ?? '');
    try {
        switch ($action) {
            case 'update_worker': {
                $fullName = wd_text($_POST['full_name'] ?? '', 150);
                $codeRaw  = strtoupper(wd_text($_POST['worker_code'] ?? '', 50));
                $posId    = (int)($_POST['position_id'] ?? 0);
                $rate     = max(0, round((float)($_POST['daily_rate'] ?? 0), 2));
                $contact  = wd_text($_POST['contact_number'] ?? '', 50);
                $status   = in_array($_POST['status'] ?? 'active', ['active', 'inactive'], true) ? $_POST['status'] : 'active';

                if ($fullName === '' || $posId <= 0) {
                    wd_flash('err', 'Full name and position are required.');
                    wd_go($workerId, 'overview');
                }
                if ($codeRaw !== '') {
                    $chk = db()->prepare('SELECT COUNT(*) FROM workers WHERE worker_code = ? AND id <> ?');
                    $chk->execute([$codeRaw, $workerId]);
                    if ((int)$chk->fetchColumn() > 0) {
                        wd_flash('err', 'Worker code "' . $codeRaw . '" is already in use.');
                        wd_go($workerId, 'overview');
                    }
                }

                db()->beginTransaction();
                db()->prepare('UPDATE workers SET worker_code = ?, full_name = ?, position_id = ?, daily_rate = ?, contact_number = ?, status = ? WHERE id = ?')
                    ->execute([$codeRaw !== '' ? $codeRaw : null, $fullName, $posId, $rate, $contact !== '' ? $contact : null, $status, $workerId]);

                if ($schemaOk) {
                    $headline = wd_text($_POST['headline'] ?? '', 160);
                    $bio      = wd_text($_POST['bio'] ?? '', 4000);
                    $skills   = wd_text($_POST['skills'] ?? '', 500);
                    $expRaw   = trim((string)($_POST['years_experience'] ?? ''));
                    $exp      = $expRaw !== '' ? max(0, min(70, round((float)$expRaw, 1))) : null;
                    $address  = wd_text($_POST['address'] ?? '', 255);
                    $emName   = wd_text($_POST['emergency_name'] ?? '', 120);
                    $emRel    = wd_text($_POST['emergency_relation'] ?? '', 60);
                    $emPhone  = wd_text($_POST['emergency_phone'] ?? '', 40);

                    db()->prepare('INSERT INTO worker_profiles (worker_id, headline, bio, skills, years_experience, address, emergency_name, emergency_relation, emergency_phone)
                                   VALUES (?,?,?,?,?,?,?,?,?)
                                   ON DUPLICATE KEY UPDATE
                                     headline = VALUES(headline),
                                     bio = VALUES(bio),
                                     skills = VALUES(skills),
                                     years_experience = VALUES(years_experience),
                                     address = VALUES(address),
                                     emergency_name = VALUES(emergency_name),
                                     emergency_relation = VALUES(emergency_relation),
                                     emergency_phone = VALUES(emergency_phone)')
                        ->execute([
                            $workerId,
                            $headline !== '' ? $headline : null,
                            $bio !== '' ? $bio : null,
                            $skills !== '' ? $skills : null,
                            $exp,
                            $address !== '' ? $address : null,
                            $emName !== '' ? $emName : null,
                            $emRel !== '' ? $emRel : null,
                            $emPhone !== '' ? $emPhone : null,
                        ]);
                }

                db()->commit();
                wd_audit('Update worker portfolio', 'workers', $workerId, $fullName);
                wd_flash('ok', 'Worker profile and portfolio details updated.');
                wd_go($workerId, 'overview');
            }

            case 'assign_project': {
                $projectId  = (int)($_POST['project_id'] ?? 0);
                $role       = wd_text($_POST['assigned_role'] ?? '', 100);
                $assignDate = wd_clean_date($_POST['assigned_date'] ?? '') ?: date('Y-m-d');
                $remarks    = wd_text($_POST['remarks'] ?? '', 500);
                $reassign   = !empty($_POST['reassign_existing']);

                if ($projectId <= 0) {
                    wd_flash('err', 'Select a target project.');
                    wd_go($workerId, 'deployments');
                }

                db()->beginTransaction();
                $dup = db()->prepare("SELECT id FROM project_assignments WHERE worker_id = ? AND project_id = ? AND status = 'active' LIMIT 1");
                $dup->execute([$workerId, $projectId]);
                if ($dup->fetchColumn()) {
                    db()->rollBack();
                    wd_flash('err', 'Worker is already actively assigned to this project.');
                    wd_go($workerId, 'deployments');
                }

                $stP = db()->prepare('SELECT project_code, project_name FROM projects WHERE id = ? LIMIT 1');
                $stP->execute([$projectId]);
                $pRow = $stP->fetch();
                if (!$pRow) {
                    db()->rollBack();
                    wd_flash('err', 'Selected project not found.');
                    wd_go($workerId, 'deployments');
                }

                if ($reassign) {
                    $note = 'Reassigned to ' . ($pRow['project_code'] ?: $pRow['project_name']);
                    db()->prepare("UPDATE project_assignments
                                   SET status = 'reassigned',
                                       ended_date = ?,
                                       remarks = CASE WHEN remarks IS NULL OR remarks = '' THEN ? ELSE CONCAT(remarks, ' · ', ?) END
                                   WHERE worker_id = ? AND status = 'active'")
                        ->execute([$assignDate, $note, $note, $workerId]);
                }

                if ($worker['status'] === 'inactive') {
                    db()->prepare("UPDATE workers SET status = 'active' WHERE id = ?")->execute([$workerId]);
                }

                db()->prepare('INSERT INTO project_assignments (project_id, worker_id, assigned_role, assigned_date, status, assigned_by, remarks) VALUES (?,?,?,?,?,?,?)')
                    ->execute([$projectId, $workerId, $role !== '' ? $role : $worker['position_name'], $assignDate, 'active', $adminId, $remarks !== '' ? $remarks : null]);

                db()->commit();
                wd_audit($reassign ? 'Reassign worker' : 'Assign worker', 'project_assignments', $workerId, $worker['full_name'] . ' -> ' . $pRow['project_name']);
                wd_flash('ok', 'Deployed to ' . $pRow['project_name'] . '.');
                wd_go($workerId, 'deployments');
            }

            case 'end_assignment': {
                $assignId = (int)($_POST['assignment_id'] ?? 0);
                $endState = in_array($_POST['end_status'] ?? 'completed', ['completed', 'removed'], true) ? $_POST['end_status'] : 'completed';
                db()->prepare("UPDATE project_assignments SET status = ?, ended_date = CURDATE() WHERE id = ? AND worker_id = ? AND status = 'active'")
                    ->execute([$endState, $assignId, $workerId]);
                wd_audit('End worker assignment', 'project_assignments', $assignId, 'Marked ' . $endState);
                wd_flash('ok', 'Assignment marked as ' . nice($endState) . '.');
                wd_go($workerId, 'deployments');
            }

            case 'upload_file': {
                if (!$schemaOk) { wd_flash('err', 'Portfolio tables are not installed.'); wd_go($workerId); }
                $cat = (string)($_POST['category'] ?? 'document');
                if (!isset(WD_CATS[$cat])) $cat = 'document';
                $title   = wd_text($_POST['title'] ?? '', 160);
                $desc    = wd_text($_POST['description'] ?? '', 255);
                $taken   = wd_clean_date($_POST['taken_on'] ?? '');
                $expires = wd_clean_date($_POST['expires_on'] ?? '');

                $f = $_FILES['files'] ?? null;
                if (!$f || !is_array($f['name'])) { wd_flash('err', 'Choose at least one file to upload.'); wd_go($workerId, wd_anchor_for($cat)); }
                $names = array_values(array_filter($f['name'], fn($n) => $n !== ''));
                if (!$names) { wd_flash('err', 'Choose at least one file to upload.'); wd_go($workerId, wd_anchor_for($cat)); }

                $okN = 0; $errs = [];
                $finfo = class_exists('finfo') ? new finfo(FILEINFO_MIME_TYPE) : null;

                foreach ($f['name'] as $i => $orig) {
                    if ($orig === '') continue;
                    $err = (int)$f['error'][$i];
                    if ($err !== UPLOAD_ERR_OK) {
                        $errs[] = $orig . ': ' . ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE ? 'exceeds server limit (' . ini_get('upload_max_filesize') . ')' : 'upload error (' . $err . ')');
                        continue;
                    }
                    $size = (int)$f['size'][$i];
                    $ext  = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
                    if (!isset(WD_ALLOWED[$ext])) { $errs[] = $orig . ': .' . $ext . ' is not allowed'; continue; }
                    if (in_array($cat, WD_IMAGE_CATS, true) && !in_array($ext, WD_IMAGE_EXT, true)) {
                        $errs[] = $orig . ': this section accepts images only (JPG, PNG, WebP, GIF)';
                        continue;
                    }
                    if ($size <= 0 || $size > WD_MAX_BYTES) { $errs[] = $orig . ': must be under ' . wd_bytes(WD_MAX_BYTES); continue; }
                    $tmp = $f['tmp_name'][$i];
                    if (!is_uploaded_file($tmp)) { $errs[] = $orig . ': invalid upload'; continue; }
                    if ($finfo) {
                        $real = (string)$finfo->file($tmp);
                        if (in_array($ext, WD_IMAGE_EXT, true) && strpos($real, 'image/') !== 0) { $errs[] = $orig . ': not a valid image'; continue; }
                        if ($ext === 'pdf' && $real !== 'application/pdf') { $errs[] = $orig . ': not a valid PDF'; continue; }
                    }

                    $stored = bin2hex(random_bytes(12)) . '.' . $ext;
                    $dir    = wd_storage_dir($workerId);
                    if (!is_dir($dir) || !is_writable($dir)) { $errs[] = $orig . ': storage folder is not writable'; continue; }
                    if (!move_uploaded_file($tmp, $dir . '/' . $stored)) { $errs[] = $orig . ': could not save file'; continue; }

                    if ($cat === 'cover') {
                        db()->prepare("UPDATE worker_files SET category = 'showcase' WHERE worker_id = ? AND category = 'cover'")->execute([$workerId]);
                    }
                    if ($cat === 'portrait') {
                        db()->prepare("UPDATE worker_files SET category = 'showcase' WHERE worker_id = ? AND category = 'portrait'")->execute([$workerId]);
                    }

                    $t = (count($names) === 1 && $title !== '') ? $title : wd_text(pathinfo($orig, PATHINFO_FILENAME), 160);
                    db()->prepare('INSERT INTO worker_files (worker_id, category, title, description, original_name, stored_name, mime_type, size_bytes, taken_on, expires_on, uploaded_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                        ->execute([
                            $workerId,
                            $cat,
                            $t,
                            $desc !== '' ? $desc : null,
                            wd_text($orig, 255),
                            $stored,
                            WD_ALLOWED[$ext],
                            $size,
                            $taken,
                            in_array($cat, ['certificate', 'license', 'clearance'], true) ? $expires : null,
                            $adminId,
                        ]);

                    wd_audit('Upload worker file', 'workers', $workerId, WD_CATS[$cat] . ': ' . wd_text($orig, 120));
                    $okN++;
                }

                if ($okN) wd_flash($errs ? 'err' : 'ok', $okN . ' file' . ($okN > 1 ? 's' : '') . ' uploaded.' . ($errs ? ' Skipped: ' . implode('; ', $errs) : ''));
                else      wd_flash('err', 'Nothing was uploaded. ' . implode('; ', $errs));
                wd_go($workerId, wd_anchor_for($cat));
            }

            case 'delete_file': {
                if (!$schemaOk) wd_go($workerId);
                $row = wd_run('SELECT * FROM worker_files WHERE id = ? AND worker_id = ? LIMIT 1', [(int)($_POST['file_id'] ?? 0), $workerId])[0] ?? null;
                if ($row) {
                    $p = wd_file_path($row);
                    if (is_file($p)) @unlink($p);
                    db()->prepare('DELETE FROM worker_files WHERE id = ? AND worker_id = ?')->execute([(int)$row['id'], $workerId]);
                    wd_audit('Delete worker file', 'workers', $workerId, wd_text($row['original_name'], 120));
                    wd_flash('ok', 'File removed.');
                }
                wd_go($workerId, wd_anchor_for((string)($row['category'] ?? '')));
            }

            case 'set_cover':
            case 'set_portrait': {
                if (!$schemaOk) wd_go($workerId);
                $targetCat = $action === 'set_cover' ? 'cover' : 'portrait';
                $row = wd_run('SELECT * FROM worker_files WHERE id = ? AND worker_id = ? LIMIT 1', [(int)($_POST['file_id'] ?? 0), $workerId])[0] ?? null;
                if ($row && in_array(strtolower(pathinfo($row['stored_name'], PATHINFO_EXTENSION)), WD_IMAGE_EXT, true)) {
                    db()->prepare('UPDATE worker_files SET category = ? WHERE worker_id = ? AND category = ?')->execute(['showcase', $workerId, $targetCat]);
                    db()->prepare('UPDATE worker_files SET category = ? WHERE id = ? AND worker_id = ?')->execute([$targetCat, (int)$row['id'], $workerId]);
                    wd_audit('Set worker ' . $targetCat, 'workers', $workerId, wd_text($row['original_name'], 120));
                    wd_flash('ok', $targetCat === 'cover' ? 'Portfolio cover updated.' : 'Profile portrait updated.');
                }
                wd_go($workerId, 'top');
            }

            case 'add_credential': {
                if (!$schemaOk) wd_go($workerId);
                $title = wd_text($_POST['title'] ?? '', 160);
                if ($title === '') { wd_flash('err', 'Enter the certification or credential title.'); wd_go($workerId, 'credentials'); }
                $ctype = isset(WD_CRED_TYPES[$_POST['cred_type'] ?? '']) ? $_POST['cred_type'] : 'certification';
                $st    = in_array($_POST['status'] ?? 'verified', ['verified', 'pending', 'expired'], true) ? $_POST['status'] : 'verified';

                db()->prepare('INSERT INTO worker_credentials (worker_id, cred_type, title, issuer, credential_no, issued_date, expiry_date, status) VALUES (?,?,?,?,?,?,?,?)')
                    ->execute([
                        $workerId,
                        $ctype,
                        $title,
                        wd_text($_POST['issuer'] ?? '', 140) ?: null,
                        wd_text($_POST['credential_no'] ?? '', 80) ?: null,
                        wd_clean_date($_POST['issued_date'] ?? ''),
                        wd_clean_date($_POST['expiry_date'] ?? ''),
                        $st,
                    ]);
                wd_audit('Add worker credential', 'workers', $workerId, $title);
                wd_flash('ok', 'Credential added to portfolio.');
                wd_go($workerId, 'credentials');
            }

            case 'update_credential': {
                if (!$schemaOk) wd_go($workerId);
                $st = (string)($_POST['status'] ?? 'verified');
                if (in_array($st, ['verified', 'pending', 'expired'], true)) {
                    db()->prepare('UPDATE worker_credentials SET status = ? WHERE id = ? AND worker_id = ?')
                        ->execute([$st, (int)($_POST['credential_id'] ?? 0), $workerId]);
                    wd_audit('Update worker credential', 'workers', $workerId, 'Credential #' . (int)($_POST['credential_id'] ?? 0) . ' -> ' . $st);
                    wd_flash('ok', 'Credential status updated.');
                }
                wd_go($workerId, 'credentials');
            }

            case 'delete_credential': {
                if (!$schemaOk) wd_go($workerId);
                db()->prepare('DELETE FROM worker_credentials WHERE id = ? AND worker_id = ?')->execute([(int)($_POST['credential_id'] ?? 0), $workerId]);
                wd_audit('Delete worker credential', 'workers', $workerId, 'Credential #' . (int)($_POST['credential_id'] ?? 0));
                wd_flash('ok', 'Credential removed.');
                wd_go($workerId, 'credentials');
            }
        }
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        error_log('[ARCHION worker_details] action ' . $action . ': ' . $e->getMessage());
        wd_flash('err', 'Could not complete action: ' . $e->getMessage());
    }
    wd_go($workerId);
}

$flash = $_SESSION['wd_flash'] ?? null;
unset($_SESSION['wd_flash']);

/* ------------------------------------------------------------------
 * Gather Everything for the Worker Portfolio
 * ------------------------------------------------------------------ */
$assignments = [];
$positions   = [];
$projects    = [];
$logs        = [];
$profile     = [];
$files       = [];
$credentials = [];

if ($worker) {
    $assignments = wd_run("
        SELECT pa.id, pa.project_id, pa.assigned_role, pa.assigned_date, pa.ended_date,
               pa.status, pa.remarks,
               p.project_code, p.project_name, p.client_name, p.location, p.status AS project_status,
               u.full_name AS assigned_by_name,
               GREATEST(DATEDIFF(COALESCE(pa.ended_date, CURDATE()), pa.assigned_date) + 1, 1) AS deployed_days
        FROM project_assignments pa
        JOIN projects p ON p.id = pa.project_id
        LEFT JOIN users u ON u.id = pa.assigned_by
        WHERE pa.worker_id = ?
        ORDER BY pa.status = 'active' DESC, pa.assigned_date DESC, pa.id DESC
    ", [$workerId], ['project_assignments', 'projects', 'users']);

    $positions = wd_run("SELECT id, position_name FROM positions ORDER BY position_name ASC", [], ['positions']);
    $projects  = wd_run("SELECT id, project_code, project_name, status FROM projects WHERE status IN ('ongoing','planned','on_hold') ORDER BY status = 'ongoing' DESC, project_name ASC", [], ['projects']);

    $logs = wd_run("
        SELECT a.action, a.remarks, a.created_at, u.full_name AS actor_name
        FROM audit_log a
        LEFT JOIN users u ON u.id = a.user_id
        WHERE a.entity_name IN ('workers', 'project_assignments') AND a.record_id = ?
        ORDER BY a.created_at DESC
        LIMIT 12
    ", [$workerId], ['audit_log', 'users']);

    if ($schemaOk) {
        $profile     = wd_run('SELECT * FROM worker_profiles WHERE worker_id = ? LIMIT 1', [$workerId], ['worker_profiles'])[0] ?? [];
        $files       = wd_run('SELECT * FROM worker_files WHERE worker_id = ? ORDER BY created_at DESC, id DESC', [$workerId], ['worker_files']);
        $credentials = wd_run('SELECT * FROM worker_credentials WHERE worker_id = ? ORDER BY expiry_date IS NULL, expiry_date ASC, id DESC', [$workerId], ['worker_credentials']);
    }
}

$fileUrl = fn(array $f, bool $dl = false): string => $self . '?id=' . $workerId . '&file=' . (int)$f['id'] . ($dl ? '&dl=1' : '');
$isImg   = fn(array $f): bool => in_array(strtolower(pathinfo($f['stored_name'], PATHINFO_EXTENSION)), WD_IMAGE_EXT, true);
$byCatF  = fn(array $cats): array => array_values(array_filter($files, fn($f) => in_array($f['category'], $cats, true)));

$portraitF = $byCatF(['portrait'])[0] ?? null;
$coverF    = $byCatF(['cover'])[0] ?? ($byCatF(['showcase'])[0] ?? null);
$galleryF  = array_values(array_filter($byCatF(['cover', 'portrait', 'showcase']), fn($f) => $isImg($f)));
$certFiles = $byCatF(['certificate', 'license', 'clearance']);
$fieldF    = array_values(array_filter($byCatF(['field']), fn($f) => $isImg($f)));

$activeSites = array_values(array_filter($assignments, fn($a) => $a['status'] === 'active'));
$uniqueProj  = count(array_unique(array_column($assignments, 'project_id')));
$totalDays   = array_sum(array_column($assignments, 'deployed_days'));
$dailyRate   = $worker ? (float)$worker['daily_rate'] : 0.0;
$estLaborVal = $totalDays * $dailyRate;

/* Aggregate deployed days & labor value per project */
$byProject = [];
foreach ($assignments as $a) {
    $pKey = (int)$a['project_id'];
    if (!isset($byProject[$pKey])) {
        $byProject[$pKey] = [
            'project_id'   => $pKey,
            'project_code' => $a['project_code'] ?? '',
            'project_name' => $a['project_name'],
            'days'         => 0,
            'value'        => 0.0,
            'is_active'    => false,
        ];
    }
    $d = (int)$a['deployed_days'];
    $byProject[$pKey]['days']  += $d;
    $byProject[$pKey]['value'] += $d * $dailyRate;
    if ($a['status'] === 'active') $byProject[$pKey]['is_active'] = true;
}
usort($byProject, fn($a, $b) => $b['days'] <=> $a['days']);

$skillTags = array_values(array_filter(array_map('trim', explode(',', (string)($profile['skills'] ?? '')))));

/* ---- Sidebar queue counts ---- */
$queueSql = [
  'progress'  => "SELECT COUNT(*) AS n FROM progress_reports  WHERE status = 'pending'",
  'materials' => "SELECT COUNT(*) AS n FROM material_requests WHERE status = 'pending'",
  'equipment' => "SELECT COUNT(*) AS n FROM equipment_requests WHERE status = 'pending'",
  'expenses'  => "SELECT COUNT(*) AS n FROM expenses          WHERE status = 'pending'",
  'oversight' => "SELECT COUNT(*) AS n FROM v_high_cost_expenses WHERE awaiting_admin_oversight = 1",
  'accounts'  => "SELECT COUNT(*) AS n FROM account_requests  WHERE status = 'pending'",
  'messages'  => "SELECT COUNT(*) AS n FROM admin_messages m
                  JOIN users u ON u.id = m.receiver_id
                  JOIN roles r ON r.id = u.role_id AND r.role_key = 'admin'
                  WHERE m.is_read = 0",
];
$cnt = [];
$navErrBefore = count($dbErrors);
foreach ($queueSql as $k => $sql) { $cnt[$k] = (int)(wd_run($sql)[0]['n'] ?? 0); }
$dbErrors = array_slice($dbErrors, 0, $navErrBefore);
$adminReq = (int)(($cnt['accounts'] ?? 0) + ($cnt['messages'] ?? 0));

$userName = $user['name'] ?? $user['full_name'] ?? 'Admin';
$initials = user_initials($userName);
$today    = date('Y-m-d');
$year     = date('Y');

if (!function_exists('ico')) {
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
        'logout'    => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
        'menu'      => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'code'      => '<path d="M16 18l6-6-6-6M8 6l-6 6 6 6"/>',
        'database'  => '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>',
        'plus'      => '<path d="M12 5v14M5 12h14"/>',
        'location'  => '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>',
        'warning'   => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01"/>',
        'edit'      => '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4z"/>',
        'lookups'   => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><path d="M7 7h.01"/>',
        'badge'     => '<circle cx="12" cy="8" r="6"/><path d="M15.48 12.89L17 22l-5-3-5 3 1.52-9.11"/>',
        'equipreq'  => '<path d="M1 3h15v13H1zM16 8h4l3 3v5h-7z"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/>',
        'oversight' => '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>',
        'idcard'    => '<rect x="2" y="5" width="20" height="14" rx="2"/><circle cx="8" cy="12" r="2"/><path d="M13 10h5M13 14h4"/>',
        'key'       => '<circle cx="8" cy="15" r="4"/><path d="M10.85 12.15L21 2M18 5l3 3M15 8l2 2"/>',
        'sliders'   => '<path d="M4 21v-7M4 10V3M12 21v-9M12 8V3M20 21v-5M20 12V3M1 14h6M9 8h6M17 16h6"/>',
        'back'      => '<path d="M19 12H5M12 19l-7-7 7-7"/>',
        'image'     => '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/>',
        'download'  => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/>',
        'trash'     => '<path d="M3 6h18M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6M10 11v6M14 11v6"/>',
        'print'     => '<path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/>',
        'star'      => '<path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01z"/>',
        'x'         => '<path d="M18 6L6 18M6 6l12 12"/>',
        'check'     => '<path d="M20 6L9 17l-5-5"/>',
        'phone'     => '<path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/>',
        'assign'    => '<path d="M16 3h5v5M4 20L21 3M21 16v5h-5M15 15l6 6M4 4l5 5"/>',
        'camera'    => '<path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
}
}

function wd_ftype(array $f): array {
    $ext = strtolower(pathinfo((string)$f['stored_name'], PATHINFO_EXTENSION));
    $map = [
        'pdf' => '#b3261e', 'doc' => '#2b5fa8', 'docx' => '#2b5fa8',
        'xls' => '#1f7a45', 'xlsx' => '#1f7a45', 'csv' => '#1f7a45',
        'zip' => '#5d6560', 'txt' => '#5d6560',
    ];
    return [strtoupper($ext), $map[$ext] ?? '#0F2019'];
}

function wd_tile(array $f, string $url, string $dl, bool $img, string $csrf, string $today): string {
    [$ext, $col] = wd_ftype($f);
    $exp = $f['expires_on'] ?? null;
    $expBadge = '';
    if ($exp) {
        if ($exp < $today) {
            $expBadge = ' <span class="pc-badge bad" style="margin-left:4px">Expired ' . h(dfmt($exp)) . '</span>';
        } elseif ($exp <= date('Y-m-d', strtotime('+30 days'))) {
            $expBadge = ' <span class="pc-badge warn" style="margin-left:4px">Expires ' . h(dfmt($exp)) . '</span>';
        } else {
            $expBadge = ' <span class="pc-badge ok" style="margin-left:4px">Valid thru ' . h(dfmt($exp)) . '</span>';
        }
    }
    $o  = '<article class="pf-doc">';
    $o .= $img
        ? '<a class="pf-doc-thumb" href="' . h($url) . '" data-lb data-cap="' . h($f['title']) . '"><img loading="lazy" src="' . h($url) . '" alt="' . h($f['title']) . '"></a>'
        : '<a class="pf-doc-thumb type" href="' . h($url) . '" target="_blank" rel="noopener" style="--tc:' . h($col) . '"><b>' . h($ext) . '</b></a>';
    $o .= '<div class="pf-doc-body"><strong title="' . h($f['title']) . '">' . h($f['title']) . '</strong>';
    $o .= '<small>' . h(WD_CATS[$f['category']] ?? 'File') . ' · ' . h(wd_bytes($f['size_bytes'])) . '</small>';
    if ($expBadge !== '') $o .= '<div style="margin-top:4px">' . $expBadge . '</div>';
    if (!empty($f['description'])) $o .= '<small class="d">' . h($f['description']) . '</small>';
    $o .= '<div class="pf-doc-actions"><a class="pf-link" href="' . h($dl) . '">' . ico('download') . 'Download</a>';
    $o .= '<form method="post" onsubmit="return confirm(\'Delete this file permanently?\')">'
        . '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="action" value="delete_file"><input type="hidden" name="file_id" value="' . (int)$f['id'] . '">'
        . '<button class="pf-del" type="submit" title="Delete file" aria-label="Delete ' . h($f['title']) . '">' . ico('trash') . '</button></form></div>';
    return $o . '</div></article>';
}

/* Server-side SVG career deployment chart */
function wd_chart(array $assignments): string {
    $spans = [];
    foreach ($assignments as $a) {
        $s = strtotime((string)($a['assigned_date'] ?? ''));
        $e = !empty($a['ended_date']) ? strtotime((string)$a['ended_date']) : time();
        if ($s) {
            if ($e < $s) $e = $s;
            $spans[] = [
                'project_id' => (int)$a['project_id'],
                's'          => $s,
                'e'          => $e,
                'label'      => ($a['project_code'] ? $a['project_code'] . ' · ' : '') . $a['project_name'],
                'role'       => $a['assigned_role'] ?: 'General',
                'status'     => $a['status'],
                'days'       => (int)$a['deployed_days'],
            ];
        }
    }
    if (!$spans) return '';
    $spans = array_slice(array_reverse($spans), -8); // chronological, up to 8 most recent spans
    $t0 = min(array_column($spans, 's'));
    $t1 = max(max(array_column($spans, 'e')), time());
    if ($t1 <= $t0) $t1 = $t0 + 86400;

    $rowH = 30;
    $pt   = 14;
    $pb   = 28;
    $pl   = 150;
    $pr   = 16;
    $W    = 660;
    $H    = $pt + $pb + count($spans) * $rowH;

    $x = fn($t) => round($pl + ($t - $t0) / ($t1 - $t0) * ($W - $pl - $pr), 1);

    $colors = [
        'active'     => '#C6E86B',
        'completed'  => '#16302A',
        'reassigned' => '#8fa096',
        'removed'    => '#c2493d',
    ];

    $o = '<svg class="pf-chart" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="Project deployment timeline">';
    $tx = $x(time());
    $o .= '<line x1="' . $tx . '" x2="' . $tx . '" y1="' . $pt . '" y2="' . ($H - $pb) . '" stroke="#16302A" stroke-opacity=".35" stroke-dasharray="3 4"/>';
    $o .= '<text x="' . $tx . '" y="' . ($H - 8) . '" text-anchor="middle" font-size="11" fill="#5d6560">Today</text>';

    foreach ($spans as $idx => $sp) {
        $y   = $pt + $idx * $rowH;
        $bx  = $x($sp['s']);
        $bw  = max(8, round($x($sp['e']) - $bx, 1));
        $col = $colors[$sp['status']] ?? '#8fa096';
        $shortLbl = mb_strlen($sp['label']) > 20 ? mb_substr($sp['label'], 0, 19) . '…' : $sp['label'];
        $projHref = 'project_details.php?id=' . (int)$sp['project_id'];

        $o .= '<line x1="' . $pl . '" x2="' . ($W - $pr) . '" y1="' . ($y + 22) . '" y2="' . ($y + 22) . '" stroke="#f0f0ed"/>';
        $o .= '<a href="' . h($projHref) . '">'
            . '<text x="' . ($pl - 10) . '" y="' . ($y + 16) . '" text-anchor="end" font-size="11" font-weight="700" fill="#0F2019" style="cursor:pointer">' . h($shortLbl) . '</text>'
            . '<rect x="' . $bx . '" y="' . ($y + 5) . '" width="' . $bw . '" height="14" rx="7" fill="' . $col . '" stroke="#0F2019" stroke-width="1" style="cursor:pointer">'
            . '<title>' . h($sp['label'] . ' (' . $sp['role'] . ') — ' . $sp['days'] . ' days [' . nice($sp['status']) . '] · Click to open project') . '</title>'
            . '</rect></a>';
    }

    $o .= '<text x="' . $pl . '" y="' . ($H - 8) . '" font-size="11" fill="#5d6560" text-anchor="start">' . h(date('M j, Y', $t0)) . '</text>';
    $o .= '<text x="' . ($W - $pr) . '" y="' . ($H - 8) . '" font-size="11" fill="#5d6560" text-anchor="end">' . h(date('M j, Y', $t1)) . '</text>';
    $o .= '</svg>';
    return $o;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title><?= $worker ? h($worker['full_name']) . ' | ' : '' ?>Worker Portfolio | ARCHION</title>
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
  --shadow-sm:0 2px 8px rgba(0,0,0,.03);--shadow-md:0 6px 20px rgba(0,0,0,.06);--shadow-lg:0 12px 30px rgba(0,0,0,.1);
}
*{margin:0;padding:0;box-sizing:border-box}
[hidden]{display:none!important}
html{scroll-behavior:smooth}
body{font-family:var(--font);color:var(--ink);background:var(--paper);line-height:1.55;overflow-x:hidden}
a{color:inherit;text-decoration:none}
button{font-family:inherit;cursor:pointer}
svg{display:block}
img{max-width:100%}
:focus-visible{outline:3px solid var(--lime-d);outline-offset:2px}
h1,h2,h3{letter-spacing:-.03em;line-height:1.12}
::-webkit-scrollbar{width:8px;height:8px}::-webkit-scrollbar-track{background:transparent}::-webkit-scrollbar-thumb{background:#d1d5db;border-radius:4px}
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
.scrim{display:none}
.main{min-width:0}
.topbar{position:sticky;top:0;z-index:40;display:flex;align-items:center;gap:12px;padding:12px clamp(16px,3vw,32px);background:rgba(246,246,244,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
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
.btn.line{background:#fff;border:1px solid #dcdcd8;box-shadow:var(--shadow-sm)}
.btn.line:hover{background:var(--paper)}
.content{padding:clamp(16px,3vw,32px);display:grid;gap:22px;max-width:1560px}
.msg{display:flex;align-items:flex-start;gap:12px;padding:14px 18px;font-size:.88rem;border-radius:6px;box-shadow:var(--shadow-sm);background:#fff;border:1px solid var(--line)}
.msg svg{width:18px;height:18px;flex:none;margin-top:2px}
.msg.err{color:var(--err);background:var(--err-bg);border:1px solid var(--err-border);border-left:4px solid var(--err)}
.msg.ok{color:var(--ok-ink);background:var(--ok-bg);border:1px solid #cfe3ad;border-left:4px solid var(--lime-d)}
.msg.note{border-left:4px solid var(--warn);background:var(--warn-bg);color:var(--warn);border-color:#ecd49a}
.empty{color:var(--muted);font-size:.86rem;padding:24px;border:1px dashed #cfcfca;border-radius:16px;text-align:center;background:var(--paper)}
.foot-note{text-align:center;font-size:.76rem;color:var(--muted);padding:12px 0 8px;font-weight:500}
.pc-badge{display:inline-block;padding:3px 10px;border-radius:999px;font-size:.72rem;font-weight:800;letter-spacing:.02em;white-space:nowrap;background:var(--grey);color:var(--muted)}
.pc-badge.ok{background:var(--ok-bg);color:var(--ok-ink)}.pc-badge.warn{background:var(--warn-bg);color:var(--warn)}.pc-badge.bad{background:var(--err-bg);color:var(--err)}
.bar{height:7px;border-radius:999px;background:var(--grey);overflow:hidden}
.bar i{display:block;height:100%;border-radius:999px;background:var(--lime-d)}

.sqlbtn{display:inline-flex;align-items:center;gap:6px;border:1px solid #dcdcd8;background:#fff;color:var(--muted);font-size:.72rem;font-weight:800;border-radius:6px;padding:5px 10px;transition:all .2s}
.sqlbtn svg{width:13px;height:13px}
.sqlbtn:hover,.sqlbtn[aria-expanded=true]{background:var(--forest);color:var(--lime);border-color:var(--forest)}
.sql{display:none;margin-top:16px;background:var(--forest);border-radius:10px;padding:14px;color:#dfe6e1;box-shadow:inset 0 2px 10px rgba(0,0,0,.2)}
.host.sql-open>.sql{display:block}
.sql-src{display:flex;flex-wrap:wrap;align-items:center;gap:6px;font-size:.72rem;font-weight:700;color:#8fa096;margin:10px 0 8px}
.sql-src:first-child{margin-top:0}
.sql-src svg{width:13px;height:13px}
.sql-src code{background:rgba(198,232,107,.14);color:var(--lime);padding:1px 7px;border-radius:999px;font-weight:700}
.sql pre{font:500 .76rem/1.6 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;white-space:pre-wrap;word-break:break-word;color:#e8efe9}

/* ===== portfolio ===== */
.pf-crumb{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.pf-crumb a.back{display:inline-flex;align-items:center;gap:8px;font-weight:700;font-size:.85rem;color:var(--muted)}
.pf-crumb a.back:hover{color:var(--ink)}
.pf-crumb a.back svg{width:16px;height:16px}
.pf-actions{display:flex;gap:10px;flex-wrap:wrap}

.pf-hero{position:relative;border-radius:20px;overflow:hidden;min-height:clamp(300px,38vw,440px);background:var(--forest);color:#fff;display:flex;align-items:flex-end;isolation:isolate;box-shadow:var(--shadow-lg)}
.pf-hero>img.bg{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;z-index:-2}
.pf-hero::after{content:"";position:absolute;inset:0;z-index:-1;background:linear-gradient(to top,rgba(15,32,25,.94) 0%,rgba(15,32,25,.65) 45%,rgba(15,32,25,.15) 85%)}
.pf-hero.blank::before{content:"";position:absolute;z-index:-1;inset:0;background:
  linear-gradient(135deg,transparent 0 62%,rgba(198,232,107,.09) 62% 78%,transparent 78%),
  linear-gradient(135deg,transparent 0 40%,rgba(198,232,107,.06) 40% 52%,transparent 52%),
  linear-gradient(var(--forest-2),var(--forest))}
.pf-hero-in{width:100%;padding:clamp(20px,3.5vw,42px);display:flex;justify-content:space-between;align-items:flex-end;gap:24px;flex-wrap:wrap}
.pf-hero-id{display:flex;align-items:flex-end;gap:20px;min-width:0;max-width:860px;flex-wrap:wrap}
.pf-portrait{position:relative;width:96px;height:96px;border-radius:22px;background:var(--lime);color:var(--forest);display:grid;place-items:center;font-weight:800;font-size:2rem;flex:none;overflow:hidden;border:3px solid rgba(255,255,255,.25);box-shadow:var(--shadow-lg)}
.pf-portrait img{width:100%;height:100%;object-fit:cover}
.pf-hero-text{min-width:0;flex:1}
.pf-hero h1{font-size:clamp(1.85rem,4.5vw,3.1rem);font-weight:800;margin:8px 0 6px;text-wrap:balance}
.pf-headline{font-size:1.02rem;font-weight:600;color:var(--lime);margin-bottom:10px}
.pf-hero .meta{display:flex;flex-wrap:wrap;gap:8px 20px;font-size:.9rem;font-weight:600;color:#dfe6e1}
.pf-hero .meta span{display:inline-flex;align-items:center;gap:7px}
.pf-hero .meta svg{width:16px;height:16px;color:var(--lime)}
.pf-hero .tags{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.pf-code{font-size:.74rem;font-weight:800;letter-spacing:.04em;padding:3px 10px;border-radius:999px;border:1px solid rgba(255,255,255,.35);color:#fff}
.pf-hero .pc-badge{background:rgba(255,255,255,.16);color:#fff;backdrop-filter:blur(4px)}
.pf-hero .pc-badge.ok{background:var(--lime);color:var(--forest)}
.pf-hero .pc-badge.warn{background:var(--warn-bg);color:var(--warn)}

.pf-hero-projects{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px}
.pf-hero-proj{display:inline-flex;align-items:center;gap:7px;padding:6px 14px;border-radius:999px;background:rgba(198,232,107,.16);border:1px solid rgba(198,232,107,.45);color:var(--lime);font-size:.82rem;font-weight:700;transition:all .2s}
.pf-hero-proj:hover{background:var(--lime);color:var(--forest)}
.pf-hero-proj svg{width:15px;height:15px;flex:none}

.pf-rate-box{background:rgba(15,32,25,.85);border:1px solid rgba(198,232,107,.35);backdrop-filter:blur(6px);border-radius:18px;padding:16px 22px;text-align:right;flex:none}
.pf-rate-box span{display:block;font-size:.72rem;font-weight:800;text-transform:uppercase;letter-spacing:.05em;color:#aebbb3}
.pf-rate-box b{font-size:2rem;font-weight:800;color:var(--lime);letter-spacing:-.03em;line-height:1.1}
.pf-rate-box small{font-size:.82rem;color:#dfe6e1;font-weight:600}

.pf-hero-cta{position:absolute;top:16px;right:16px;display:flex;gap:8px;flex-wrap:wrap;z-index:2}
.pf-hero-cta .btn{background:rgba(255,255,255,.92);box-shadow:var(--shadow-md);padding:8px 13px;font-size:.8rem}
.pf-hero-cta .btn:hover{background:#fff}

.pf-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,210px),1fr));gap:14px;margin-top:-6px}
.pf-stat{background:#fff;border:1px solid var(--line);border-radius:16px;padding:18px 20px;box-shadow:var(--shadow-sm);display:flex;flex-direction:column;gap:3px}
.pf-stat .l{font-size:.76rem;font-weight:700;color:var(--muted)}
.pf-stat .v{font-size:1.55rem;font-weight:800;letter-spacing:-.03em;line-height:1.15}
.pf-stat .v.ok{color:var(--ok-ink)}.pf-stat .v.warn{color:var(--warn)}
.pf-stat small{font-size:.78rem;color:var(--muted);font-weight:600}

/* Clickable project links & cards */
.proj-link{color:var(--forest);font-weight:800;transition:color .15s}
.proj-link:hover{color:#1f7a45;text-decoration:underline}
.pf-stat .proj-link{font-size:.8rem;font-weight:700}

.pf-nav{position:sticky;top:57px;z-index:30;display:flex;gap:4px;overflow-x:auto;background:rgba(255,255,255,.94);backdrop-filter:blur(10px);border:1px solid var(--line);border-radius:12px;padding:5px;box-shadow:var(--shadow-sm);scrollbar-width:none}
.pf-nav::-webkit-scrollbar{display:none}
.pf-nav a{padding:7px 14px;border-radius:8px;font-size:.82rem;font-weight:700;color:var(--muted);white-space:nowrap;transition:all .2s}
.pf-nav a:hover{color:var(--ink);background:var(--paper)}
.pf-nav a.on{background:var(--forest);color:var(--lime)}

.pf-sec{background:#fff;border:1px solid var(--line);border-radius:20px;padding:clamp(18px,2.6vw,30px);box-shadow:var(--shadow-sm);scroll-margin-top:124px}
.pf-sec-head{display:flex;justify-content:space-between;align-items:flex-start;gap:14px;flex-wrap:wrap;margin-bottom:20px}
.pf-sec-head h2{font-size:1.45rem;font-weight:800}
.pf-sec-head p{font-size:.86rem;color:var(--muted);margin-top:4px;max-width:62ch}
.pf-add{display:inline-flex;align-items:center;gap:7px;border:1px dashed #b9bfb9;background:var(--paper);color:var(--ink);font-weight:700;font-size:.8rem;padding:8px 13px;border-radius:8px;transition:all .2s}
.pf-add svg{width:14px;height:14px}
.pf-add:hover{background:var(--lime);border-color:var(--lime-d);border-style:solid}
.pf-sub{font-size:.8rem;font-weight:800;color:var(--muted);margin:22px 0 10px}
.pf-sub:first-child{margin-top:0}

.pf-two{display:grid;grid-template-columns:minmax(0,1.5fr) minmax(0,1fr);gap:clamp(18px,3vw,36px)}
.pf-prose{font-size:1rem;line-height:1.75;max-width:68ch;white-space:pre-line;color:#26302b}
.skill-chips{display:flex;flex-wrap:wrap;gap:7px;margin-top:14px}
.skill-chip{background:var(--ok-bg);color:var(--ok-ink);font-size:.76rem;font-weight:800;padding:4px 11px;border-radius:999px;border:1px solid #cfe3ad}

.pf-dl{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:1px;background:var(--line);border:1px solid var(--line);border-radius:12px;overflow:hidden;margin-top:22px}
.pf-dl div{background:#fff;padding:12px 14px}
.pf-dl dt{font-size:.72rem;font-weight:700;color:var(--muted)}
.pf-dl dd{font-size:.92rem;font-weight:700;overflow-wrap:anywhere}
.pf-dl .long{grid-column:1/-1}.pf-dl .long dd{font-weight:500;white-space:pre-line}

.pf-people{display:grid;gap:10px}
.pf-person{display:flex;gap:12px;align-items:flex-start;padding:13px;border:1px solid var(--line);border-radius:12px;background:var(--paper)}
a.pf-person.is-link{transition:all .2s}
a.pf-person.is-link:hover{border-color:var(--forest);background:#fff;box-shadow:var(--shadow-md);transform:translateY(-1px)}
a.pf-person.is-link .go{display:inline-flex;align-items:center;gap:4px;margin-top:6px;font-size:.76rem;font-weight:800;color:var(--forest)}
.pf-person .av{width:40px;height:40px;border-radius:50%;background:var(--forest);color:var(--lime);display:grid;place-items:center;font-weight:800;font-size:.8rem;flex:none}
.pf-person .av.em{background:var(--warn-bg);color:var(--warn)}
.pf-person>div{min-width:0;flex:1}
.pf-person strong{display:block;font-size:.92rem;line-height:1.3}
.pf-person .role{font-size:.78rem;color:var(--muted);font-weight:600}
.pf-person .ct{display:flex;flex-wrap:wrap;gap:4px 14px;margin-top:6px;font-size:.78rem;font-weight:600}
.pf-person .ct a{display:inline-flex;gap:5px;align-items:center;color:#2b5fa8}
.pf-person .ct svg{width:13px;height:13px}

/* Gallery */
.pf-gallery{columns:3 260px;column-gap:14px}
.pf-shot{position:relative;display:block;break-inside:avoid;margin-bottom:14px;border-radius:14px;overflow:hidden;background:var(--grey);border:1px solid var(--line)}
.pf-shot img{width:100%;height:auto;display:block;transition:transform .5s}
.pf-shot:hover img{transform:scale(1.03)}
.pf-shot .cap{position:absolute;left:0;right:0;bottom:0;padding:26px 12px 10px;background:linear-gradient(transparent,rgba(15,32,25,.88));color:#fff;font-size:.78rem;font-weight:700;opacity:0;transition:opacity .25s}
.pf-shot:hover .cap,.pf-shot:focus-within .cap{opacity:1}
.pf-shot-tools{position:absolute;top:8px;right:8px;display:flex;gap:6px;opacity:0;transition:opacity .2s}
.pf-shot:hover .pf-shot-tools,.pf-shot:focus-within .pf-shot-tools{opacity:1}
.pf-shot-tools button{background:rgba(255,255,255,.95);border:none;border-radius:7px;padding:6px;display:grid;place-items:center;color:var(--ink);box-shadow:var(--shadow-md)}
.pf-shot-tools button svg{width:14px;height:14px}
.pf-shot-tools button.d:hover{color:var(--err)}
.pf-shot .tag{position:absolute;top:8px;left:8px;background:var(--lime);color:var(--forest);font-size:.68rem;font-weight:800;padding:2px 9px;border-radius:999px}
@media (hover:none){.pf-shot .cap,.pf-shot-tools{opacity:1}}

/* Credentials & Docs */
.pf-docs{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,230px),1fr));gap:14px}
.pf-doc{border:1px solid var(--line);border-radius:14px;overflow:hidden;background:#fff;display:flex;flex-direction:column;transition:box-shadow .2s}
.pf-doc:hover{box-shadow:var(--shadow-md)}
.pf-doc-thumb{display:block;aspect-ratio:4/3;background:var(--grey);overflow:hidden}
.pf-doc-thumb img{width:100%;height:100%;object-fit:cover}
.pf-doc-thumb.type{display:grid;place-items:center;background:color-mix(in srgb,var(--tc) 9%,#fff)}
.pf-doc-thumb.type b{font-size:1.5rem;font-weight:800;color:#fff;background:var(--tc);padding:14px 18px;border-radius:12px;letter-spacing:.02em;clip-path:polygon(0 0,76% 0,100% 24%,100% 100%,0 100%)}
.pf-doc-body{padding:12px 14px 12px;display:flex;flex-direction:column;gap:2px;flex:1}
.pf-doc-body strong{font-size:.9rem;line-height:1.3;overflow:hidden;text-overflow:ellipsis;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical}
.pf-doc-body small{font-size:.74rem;color:var(--muted);font-weight:600}
.pf-doc-body small.d{font-weight:500;margin-top:2px}
.pf-doc-actions{display:flex;justify-content:space-between;align-items:center;margin-top:auto;padding-top:10px}
.pf-link{display:inline-flex;align-items:center;gap:6px;font-size:.78rem;font-weight:800;color:var(--forest)}
.pf-link svg{width:14px;height:14px}
.pf-link:hover{text-decoration:underline}
.pf-del{background:transparent;border:none;color:#9aa39d;padding:5px;border-radius:6px;display:inline-grid;place-items:center}
.pf-del:hover{background:var(--err-bg);color:var(--err)}
.pf-del svg{width:15px;height:15px}

/* Credential Timeline */
.pf-ms{list-style:none;position:relative;display:grid;gap:0;margin-top:6px}
.pf-ms::before{content:"";position:absolute;left:11px;top:8px;bottom:8px;width:2px;background:var(--line)}
.pf-ms li{position:relative;display:flex;gap:16px;padding:11px 0;align-items:flex-start}
.pf-ms .dot{position:relative;z-index:1;width:24px;height:24px;border-radius:50%;border:2px solid #cfd3cf;background:#fff;flex:none;display:grid;place-items:center;margin-top:2px}
.pf-ms .dot svg{width:12px;height:12px;color:var(--forest)}
.pf-ms .verified .dot{background:var(--lime);border-color:var(--lime-d)}
.pf-ms .pending .dot{border-color:var(--warn);background:var(--warn-bg)}
.pf-ms .expired .dot{border-color:#c2493d;background:var(--err-bg)}
.pf-ms .body{flex:1;min-width:0}
.pf-ms .body strong{font-size:.98rem}
.pf-ms .body p{font-size:.84rem;color:var(--muted);margin-top:1px}
.pf-ms .when{font-size:.78rem;font-weight:700;color:var(--muted);margin-top:2px}
.pf-ms .when.bad{color:var(--err)}
.pf-ms .tools{display:flex;gap:6px;align-items:center}
.pf-ms select{border:1px solid var(--line);background:var(--paper);border-radius:8px;padding:5px 8px;font:700 .76rem var(--font);color:var(--ink)}

/* Deployments & Chart */
.pf-timeline-top{display:grid;grid-template-columns:minmax(0,1.4fr) minmax(0,1fr);gap:clamp(18px,3vw,36px);margin-bottom:22px}
.pf-chart{width:100%;height:auto;display:block}
.pf-keydates{display:grid;gap:10px;align-content:start}
.pf-kd{display:flex;justify-content:space-between;gap:12px;padding:12px 14px;border:1px solid var(--line);border-radius:12px;background:var(--paper)}
.pf-kd span{font-size:.8rem;color:var(--muted);font-weight:700}
.pf-kd b{font-size:.92rem}

.st-badge{display:inline-block;padding:2px 9px;border-radius:999px;font-size:.72rem;font-weight:800}
.st-badge.active{background:var(--ok-bg);color:var(--ok-ink)}
.st-badge.reassigned,.st-badge.completed{background:var(--grey);color:var(--muted)}
.st-badge.removed{background:var(--err-bg);color:var(--err)}
.mini-btn{padding:4px 9px;border-radius:6px;font-size:.72rem;font-weight:800;border:1px solid var(--line);background:#fff;color:var(--ink)}
.mini-btn:hover{background:var(--ok-bg);color:var(--ok-ink)}
.mini-btn.rm:hover{background:var(--err-bg);color:var(--err)}

/* Earnings Breakdown */
.pf-budget{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,190px),1fr));gap:12px;margin-bottom:22px}
.pf-bx{border:1px solid var(--line);border-radius:14px;padding:16px 18px;background:var(--paper)}
.pf-bx span{font-size:.76rem;font-weight:700;color:var(--muted)}
.pf-bx b{display:block;font-size:1.4rem;font-weight:800;letter-spacing:-.03em;margin-top:2px}
.pf-cat{display:grid;grid-template-columns:180px minmax(0,1fr) 130px;align-items:center;gap:12px;padding:8px 0;font-size:.86rem;font-weight:600}
.pf-cat span:last-child{text-align:right;font-weight:800}
.pf-cat span:first-child,.pf-cat a:first-child{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;display:block}

/* Field Journal */
.pf-journal{display:grid;gap:26px}
.pf-month h3{font-size:1.05rem;font-weight:800;margin-bottom:12px;display:flex;align-items:center;gap:10px}
.pf-month h3::after{content:"";height:1px;background:var(--line);flex:1}
.pf-strip{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,210px),1fr));gap:12px}
.pf-ph{position:relative;border-radius:14px;overflow:hidden;border:1px solid var(--line);background:#fff;display:flex;flex-direction:column}
.pf-ph a{display:block;aspect-ratio:4/3;overflow:hidden;background:var(--grey)}
.pf-ph img{width:100%;height:100%;object-fit:cover;transition:transform .4s}
.pf-ph:hover img{transform:scale(1.04)}
.pf-ph .t{padding:9px 12px 11px;font-size:.78rem;font-weight:700;display:flex;flex-direction:column;gap:1px}
.pf-ph .t small{font-size:.74rem;color:var(--muted);font-weight:500;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.pf-ph .pf-del{position:absolute;bottom:8px;right:8px;background:rgba(255,255,255,.95)}

/* Tables */
.pf-table-wrap{overflow-x:auto;border:1px solid var(--line);border-radius:14px}
.pf-table{width:100%;border-collapse:collapse;font-size:.85rem;min-width:650px}
.pf-table th{background:var(--paper);text-align:left;padding:11px 16px;font-size:.74rem;font-weight:800;color:var(--muted);border-bottom:1px solid var(--line)}
.pf-table td{padding:11px 16px;border-bottom:1px solid var(--line);vertical-align:middle}
.pf-table tr:last-child td{border-bottom:none}
.pf-table tr:hover td{background:var(--paper)}
.pf-table .ft{display:inline-block;min-width:42px;text-align:center;font-size:.68rem;font-weight:800;color:#fff;border-radius:6px;padding:3px 6px;margin-right:10px;background:var(--tc)}

/* Dialogs */
dialog{border:none;border-radius:18px;padding:0;width:min(560px,calc(100vw - 28px));box-shadow:0 30px 80px rgba(0,0,0,.35);color:var(--ink);font-family:var(--font);margin:auto}
dialog::backdrop{background:rgba(15,32,25,.6);backdrop-filter:blur(3px)}
.dlg-h{display:flex;justify-content:space-between;align-items:center;padding:18px 22px;border-bottom:1px solid var(--line)}
.dlg-h h3{font-size:1.15rem;font-weight:800}
.dlg-b{padding:20px 22px;display:grid;gap:14px;max-height:76vh;overflow-y:auto}
.dlg-f{padding:14px 22px 20px;display:flex;justify-content:flex-end;gap:10px;border-top:1px solid var(--line);background:var(--paper);border-radius:0 0 18px 18px}
.fld{display:grid;gap:5px}
.fld label{font-size:.78rem;font-weight:700;color:var(--muted)}
.fld input,.fld select,.fld textarea{font:600 .9rem var(--font);border:1px solid #d6d8d4;border-radius:9px;padding:10px 12px;background:#fff;width:100%;color:var(--ink)}
.fld input[type=file]{padding:9px;background:var(--paper);border-style:dashed}
.fld small{font-size:.74rem;color:var(--muted)}
.row2{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.chk-row{display:flex;align-items:flex-start;gap:9px;padding:10px 12px;background:var(--paper);border:1px solid var(--line);border-radius:9px;font-size:.82rem;font-weight:600;cursor:pointer}

/* Lightbox */
.lb{position:fixed;inset:0;z-index:200;background:rgba(10,18,14,.94);display:none;align-items:center;justify-content:center;flex-direction:column;gap:12px;padding:20px}
.lb.on{display:flex}
.lb img{max-width:min(1200px,94vw);max-height:78vh;border-radius:10px;box-shadow:0 20px 60px rgba(0,0,0,.5)}
.lb p{color:#dfe6e1;font-weight:700;font-size:.9rem;text-align:center;max-width:70ch}
.lb button{position:absolute;background:rgba(255,255,255,.12);border:none;color:#fff;border-radius:50%;width:44px;height:44px;display:grid;place-items:center}
.lb button:hover{background:rgba(255,255,255,.25)}
.lb button svg{width:20px;height:20px}
.lb .x{top:18px;right:18px}.lb .pv{left:18px;top:50%}.lb .nx{right:18px;top:50%}

@media (prefers-reduced-motion:reduce){*{transition:none!important;scroll-behavior:auto!important}}
@media(max-width:980px){
  .app{grid-template-columns:minmax(0,1fr)}
  .side{position:fixed;z-index:60;left:0;top:0;bottom:0;width:min(290px,86vw);transform:translateX(-102%)}
  .side.open{transform:none;box-shadow:0 0 60px rgba(0,0,0,.4)}
  .scrim.on{display:block;position:fixed;inset:0;z-index:50;background:rgba(15,32,25,.55);backdrop-filter:blur(2px)}
  .iconbtn{display:inline-flex}
  .pf-two,.pf-timeline-top{grid-template-columns:minmax(0,1fr)}
}
@media(max-width:560px){
  .pf-cat{grid-template-columns:110px minmax(0,1fr) 90px}
  .row2{grid-template-columns:1fr}
}
@media print{
  .side,.topbar,.pf-nav,.pf-actions,.pf-add,.pf-del,.pf-hero-cta,.scrim,.host,.pf-shot-tools,.lb,.pf-ms .tools{display:none!important}
  .app{display:block}body{background:#fff}
  .pf-sec,.pf-stat{box-shadow:none;break-inside:avoid}.pf-hero{box-shadow:none;-webkit-print-color-adjust:exact;print-color-adjust:exact}
}
</style>
</head>
<body>
<div class="app">

<?php admin_sidebar_render($user, 'workers.php'); ?>

<div class="main">
<header class="topbar">
    <button class="iconbtn" id="menuBtn" type="button" aria-label="Open menu" aria-expanded="false"><?= ico('menu') ?></button>
    <div class="grow"><?= $worker ? 'Workers / ' . h($worker['full_name']) : h(date('l, F j, Y')) ?></div>
    <button class="pillbtn" id="sqlAll" type="button" aria-pressed="false" title="Show the SQL behind this page"><?= ico('code') ?><span>Show SQL</span></button>
</header>

<main class="content" id="top">
<?php if (!$worker): ?>
    <div class="pf-crumb"><a class="back" href="workers.php"><?= ico('back') ?>Back to workers</a></div>
    <div class="empty" style="padding:56px 24px">
        <strong style="display:block;font-size:1.1rem;color:var(--ink);margin-bottom:6px">Worker not found</strong>
        No record with ID #<?= (int)$workerId ?> exists in <code>workers</code>. <a href="workers.php" style="font-weight:800;text-decoration:underline">Return to all workers</a>.
    </div>
<?php else: ?>

    <div class="pf-crumb">
        <a class="back" href="workers.php"><?= ico('back') ?>All workers</a>
        <div class="pf-actions">
            <button class="btn line" type="button" onclick="window.print()"><?= ico('print') ?>Print portfolio</button>
            <button class="btn line" type="button" data-open="dlgEdit"><?= ico('edit') ?>Edit profile &amp; bio</button>
            <button class="btn" type="button" data-open="dlgAssign"><?= ico('assign') ?>Deploy to project</button>
        </div>
    </div>

    <?php if ($flash): ?>
        <div class="msg <?= $flash[0] === 'ok' ? 'ok' : 'err' ?>" role="status"><?= ico($flash[0] === 'ok' ? 'check' : 'warning') ?><div><?= h($flash[1]) ?></div></div>
    <?php endif; ?>
    <?php if ($dbErrors): ?>
        <div class="msg err" role="alert"><?= ico('warning') ?><div><strong>Some worker data could not be loaded.</strong><br><small style="opacity:.8"><?= h($dbErrors[0]) ?></small></div></div>
    <?php endif; ?>
    <?php if (!$schemaOk): ?>
        <div class="msg note" role="alert"><?= ico('warning') ?><div><strong>Extended portfolio tables are not installed.</strong> Photo uploads, certifications, and bio fields require CREATE privilege on <code>archion_cwims</code>. Core deployment records still work.</div></div>
    <?php endif; ?>

    <!-- HERO -->
    <section class="pf-hero<?= $coverF ? '' : ' blank' ?>" aria-label="Worker portfolio overview">
        <?php if ($coverF): ?><img class="bg" src="<?= h($fileUrl($coverF)) ?>" alt="<?= h($coverF['title']) ?>"><?php endif; ?>
        <?php if ($schemaOk): ?>
        <div class="pf-hero-cta">
            <button class="btn" type="button" data-open="dlgUpload" data-cat="portrait"><?= ico('camera') ?><?= $portraitF ? 'Change portrait' : 'Add portrait' ?></button>
            <button class="btn" type="button" data-open="dlgUpload" data-cat="cover"><?= ico('image') ?><?= $coverF ? 'Change cover' : 'Add cover' ?></button>
        </div>
        <?php endif; ?>
        <div class="pf-hero-in">
            <div class="pf-hero-id">
                <div class="pf-portrait" aria-hidden="true">
                    <?php if ($portraitF): ?>
                        <img src="<?= h($fileUrl($portraitF)) ?>" alt="<?= h($worker['full_name']) ?>">
                    <?php else: ?>
                        <?= h(user_initials($worker['full_name'])) ?>
                    <?php endif; ?>
                </div>
                <div class="pf-hero-text">
                    <div class="tags">
                        <?php if (!empty($worker['worker_code'])): ?><span class="pf-code"><?= h($worker['worker_code']) ?></span><?php endif; ?>
                        <span class="pc-badge <?= $worker['status'] === 'active' ? 'ok' : 'warn' ?>"><?= h(nice($worker['status'])) ?></span>
                        <span class="pc-badge"><?= h($worker['position_name']) ?></span>
                    </div>
                    <h1><?= h($worker['full_name']) ?></h1>
                    <?php if (!empty($profile['headline'])): ?>
                        <div class="pf-headline"><?= h($profile['headline']) ?></div>
                    <?php endif; ?>
                    <div class="meta">
                        <span><?= ico('phone') ?><?= h($worker['contact_number'] ?: 'No contact number') ?></span>
                        <?php if (!empty($profile['address'])): ?><span><?= ico('location') ?><?= h($profile['address']) ?></span><?php endif; ?>
                        <?php if (!empty($profile['years_experience'])): ?><span><?= ico('badge') ?><?= rtrim(rtrim(number_format((float)$profile['years_experience'], 1), '0'), '.') ?> yrs experience</span><?php endif; ?>
                        <span><?= ico('schedule') ?>Joined <?= h(dfmt($worker['created_at'])) ?></span>
                    </div>
                    <?php if ($activeSites): ?>
                    <div class="pf-hero-projects">
                        <?php foreach ($activeSites as $as): ?>
                        <a class="pf-hero-proj" href="project_details.php?id=<?= (int)$as['project_id'] ?>" title="Open project details for <?= h($as['project_name']) ?>">
                            <?= ico('projects') ?>
                            <span>Current Project: <?= h(($as['project_code'] ? $as['project_code'] . ' · ' : '') . $as['project_name']) ?> &rarr;</span>
                        </a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="pf-rate-box">
                <span>Standard Daily Rate</span>
                <b><?= h(peso($dailyRate)) ?></b><small>/day</small>
            </div>
        </div>
    </section>

    <!-- KEY NUMBERS -->
    <section class="pf-stats" aria-label="Career figures">
        <div class="pf-stat">
            <span class="l">Active Site Deployments</span>
            <span class="v <?= $activeSites ? 'ok' : '' ?>"><?= count($activeSites) ?></span>
            <small>
                <?php if ($activeSites): ?>
                    <?php foreach ($activeSites as $idx => $as): ?><?= $idx > 0 ? ', ' : '' ?><a class="proj-link" href="project_details.php?id=<?= (int)$as['project_id'] ?>" title="Open project details"><?= h($as['project_name']) ?> &rarr;</a><?php endforeach; ?>
                <?php else: ?>
                    Available for deployment
                <?php endif; ?>
            </small>
        </div>
        <div class="pf-stat">
            <span class="l">Projects Served</span>
            <span class="v"><?= $uniqueProj ?></span>
            <small><?= count($assignments) ?> total assignment<?= count($assignments) === 1 ? '' : 's' ?></small>
        </div>
        <div class="pf-stat">
            <span class="l">Cumulative Deployed Days</span>
            <span class="v"><?= number_format($totalDays) ?></span>
            <small>Across all recorded site assignments</small>
        </div>
        <div class="pf-stat">
            <span class="l">Est. Cumulative Labor Value</span>
            <span class="v"><?= h(pshort($estLaborVal)) ?></span>
            <small><?= h(wd_money($estLaborVal)) ?> at <?= h(peso($dailyRate)) ?>/day</small>
        </div>
    </section>

    <nav class="pf-nav" id="pfNav" aria-label="Worker portfolio sections">
        <a href="#overview">Overview</a>
        <a href="#gallery">Work Showcase</a>
        <a href="#credentials">Certifications &amp; IDs</a>
        <a href="#deployments">Deployments</a>
        <a href="#earnings">Labor Breakdown</a>
        <a href="#fieldphotos">Field Journal</a>
        <a href="#downloads">Downloads</a>
        <a href="#audit">Audit Trail</a>
    </nav>

    <!-- OVERVIEW & BIO -->
    <section class="pf-sec" id="overview">
        <div class="pf-sec-head">
            <div><h2>Craftsmanship profile &amp; overview</h2></div>
            <button class="pf-add" type="button" data-open="dlgEdit"><?= ico('edit') ?>Edit profile</button>
        </div>
        <div class="pf-two">
            <div>
                <?php if (!empty($profile['bio'])): ?>
                    <p class="pf-prose"><?= h($profile['bio']) ?></p>
                <?php else: ?>
                    <div class="empty">No craftsmanship summary or bio written yet. Click <strong>Edit profile</strong> to add specialties, tools, and field background.</div>
                <?php endif; ?>

                <?php if ($skillTags): ?>
                    <h3 class="pf-sub" style="margin-top:22px">Trade skills &amp; specialties</h3>
                    <div class="skill-chips">
                        <?php foreach ($skillTags as $tag): ?>
                            <span class="skill-chip"><?= h($tag) ?></span>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <h3 class="pf-sub" style="margin-top:24px">Record specifications</h3>
                <dl class="pf-dl">
                    <div><dt>Worker code</dt><dd><?= h($worker['worker_code'] ?: '—') ?></dd></div>
                    <div><dt>Primary trade</dt><dd><?= h($worker['position_name']) ?></dd></div>
                    <div><dt>Employment status</dt><dd><?= h(nice($worker['status'])) ?></dd></div>
                    <div><dt>Daily rate</dt><dd><?= h(wd_money($dailyRate)) ?> / day</dd></div>
                    <div><dt>Contact number</dt><dd><?= h($worker['contact_number'] ?: '—') ?></dd></div>
                    <div><dt>Record created</dt><dd><?= h(dfmt($worker['created_at'])) ?></dd></div>
                    <?php if (!empty($profile['address'])): ?>
                        <div class="long"><dt>Home address</dt><dd><?= h($profile['address']) ?></dd></div>
                    <?php endif; ?>
                </dl>
            </div>

            <aside>
                <div class="pf-sec-head" style="margin-bottom:12px">
                    <div><h3 style="font-size:1.1rem;font-weight:800">Emergency &amp; site contacts</h3></div>
                </div>
                <div class="pf-people">
                    <div class="pf-person">
                        <div class="av em" aria-hidden="true"><?= h(user_initials((string)($profile['emergency_name'] ?? '') ?: 'ICE')) ?></div>
                        <div>
                            <strong><?= !empty($profile['emergency_name']) ? h($profile['emergency_name']) : 'No emergency contact set' ?></strong>
                            <span class="role"><?= !empty($profile['emergency_relation']) ? h($profile['emergency_relation']) . ' · Emergency contact' : 'Emergency contact (ICE)' ?></span>
                            <?php if (!empty($profile['emergency_phone'])): ?>
                                <div class="ct"><a href="tel:<?= h(preg_replace('/[^0-9+]/', '', (string)$profile['emergency_phone'])) ?>"><?= ico('phone') ?><?= h($profile['emergency_phone']) ?></a></div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php foreach ($activeSites as $as): ?>
                    <a class="pf-person is-link" href="project_details.php?id=<?= (int)$as['project_id'] ?>" title="Open project details for <?= h($as['project_name']) ?>">
                        <div class="av" aria-hidden="true"><?= ico('projects') ?></div>
                        <div>
                            <strong><?= h($as['project_name']) ?></strong>
                            <span class="role">Active deployment · <?= h($as['assigned_role'] ?: $worker['position_name']) ?></span>
                            <div class="ct"><span>Since <?= h(dfmt($as['assigned_date'])) ?><?= $as['assigned_by_name'] ? ' · By ' . h($as['assigned_by_name']) : '' ?></span></div>
                            <span class="go">View project details &rarr;</span>
                        </div>
                    </a>
                    <?php endforeach; ?>
                </div>
            </aside>
        </div>
    </section>

    <!-- WORK SHOWCASE GALLERY -->
    <section class="pf-sec" id="gallery">
        <div class="pf-sec-head">
            <div><h2>Work showcase gallery</h2><p>Completed structures, masonry, formwork, installations, and craftsmanship samples built by this worker.</p></div>
            <?php if ($schemaOk): ?><button class="pf-add" type="button" data-open="dlgUpload" data-cat="showcase"><?= ico('plus') ?>Add work photos</button><?php endif; ?>
        </div>
        <?php if ($galleryF): ?>
        <div class="pf-gallery">
            <?php foreach ($galleryF as $f): $u = $fileUrl($f); ?>
            <div class="pf-shot">
                <a href="<?= h($u) ?>" data-lb data-cap="<?= h($f['title'] . ($f['description'] ? ' — ' . $f['description'] : '')) ?>"><img loading="lazy" src="<?= h($u) ?>" alt="<?= h($f['title']) ?>"></a>
                <?php if ($f['category'] === 'cover'): ?><span class="tag">Cover</span>
                <?php elseif ($f['category'] === 'portrait'): ?><span class="tag">Portrait</span><?php endif; ?>
                <span class="cap"><?= h($f['title']) ?></span>
                <div class="pf-shot-tools">
                    <?php if ($f['category'] !== 'portrait'): ?>
                    <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="set_portrait"><input type="hidden" name="file_id" value="<?= (int)$f['id'] ?>">
                        <button type="submit" title="Use as profile portrait" aria-label="Use <?= h($f['title']) ?> as portrait"><?= ico('idcard') ?></button></form>
                    <?php endif; ?>
                    <?php if ($f['category'] !== 'cover'): ?>
                    <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="set_cover"><input type="hidden" name="file_id" value="<?= (int)$f['id'] ?>">
                        <button type="submit" title="Use as cover banner" aria-label="Use <?= h($f['title']) ?> as cover"><?= ico('star') ?></button></form>
                    <?php endif; ?>
                    <form method="post" onsubmit="return confirm('Delete this image permanently?')"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="delete_file"><input type="hidden" name="file_id" value="<?= (int)$f['id'] ?>">
                        <button class="d" type="submit" title="Delete" aria-label="Delete <?= h($f['title']) ?>"><?= ico('trash') ?></button></form>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?><div class="empty">No work showcase images yet. Upload photos of completed work to build this worker's visual portfolio.</div><?php endif; ?>
    </section>

    <!-- CERTIFICATIONS, LICENSES & CLEARANCES -->
    <section class="pf-sec" id="credentials">
        <div class="pf-sec-head">
            <div><h2>Certifications, licenses &amp; clearances</h2><p>TESDA National Certificates, safety training, government IDs, and medical/NBI clearances.</p></div>
            <?php if ($schemaOk): ?>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <button class="pf-add" type="button" data-open="dlgCred"><?= ico('plus') ?>Add credential</button>
                <button class="pf-add" type="button" data-open="dlgUpload" data-cat="certificate"><?= ico('plus') ?>Upload certificate / ID</button>
            </div>
            <?php endif; ?>
        </div>

        <?php if ($credentials): ?>
        <h3 class="pf-sub">Verified qualifications</h3>
        <ol class="pf-ms">
            <?php foreach ($credentials as $c):
                $cExp = $c['expiry_date'] && $c['expiry_date'] < $today;
                $rowCls = $cExp ? 'expired' : $c['status']; ?>
            <li class="<?= h($rowCls) ?>">
                <span class="dot"><?= $rowCls === 'verified' ? ico('check') : '' ?></span>
                <div class="body">
                    <strong><?= h($c['title']) ?></strong>
                    <p><?= h(WD_CRED_TYPES[$c['cred_type']] ?? nice($c['cred_type'])) ?><?= $c['issuer'] ? ' · Issued by ' . h($c['issuer']) : '' ?><?= $c['credential_no'] ? ' · No. ' . h($c['credential_no']) : '' ?></p>
                    <div class="when <?= $cExp ? 'bad' : '' ?>">
                        <?= $c['issued_date'] ? 'Issued ' . h(dfmt($c['issued_date'])) : 'Issue date not recorded' ?>
                        <?php if ($c['expiry_date']): ?> · <?= $cExp ? 'Expired ' : 'Expires ' ?><?= h(dfmt($c['expiry_date'])) ?><?php endif; ?>
                    </div>
                </div>
                <div class="tools">
                    <form method="post">
                        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                        <input type="hidden" name="action" value="update_credential">
                        <input type="hidden" name="credential_id" value="<?= (int)$c['id'] ?>">
                        <select name="status" onchange="this.form.submit()" aria-label="Status of <?= h($c['title']) ?>">
                            <?php foreach (['verified' => 'Verified', 'pending' => 'Pending', 'expired' => 'Expired'] as $sv => $sl): ?>
                            <option value="<?= $sv ?>"<?= $c['status'] === $sv ? ' selected' : '' ?>><?= $sl ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                    <form method="post" onsubmit="return confirm('Remove this credential?')">
                        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                        <input type="hidden" name="action" value="delete_credential">
                        <input type="hidden" name="credential_id" value="<?= (int)$c['id'] ?>">
                        <button class="pf-del" type="submit" aria-label="Remove <?= h($c['title']) ?>"><?= ico('trash') ?></button>
                    </form>
                </div>
            </li>
            <?php endforeach; ?>
        </ol>
        <?php endif; ?>

        <?php if ($certFiles): ?>
            <h3 class="pf-sub" style="margin-top:22px">Scanned certificates, IDs &amp; clearances</h3>
            <div class="pf-docs"><?php foreach ($certFiles as $f) echo wd_tile($f, $fileUrl($f), $fileUrl($f, true), $isImg($f), $csrf, $today); ?></div>
        <?php elseif (!$credentials): ?>
            <div class="empty">No certifications, licenses, or clearance records on file yet.</div>
        <?php endif; ?>
    </section>

    <!-- PROJECT DEPLOYMENT HISTORY -->
    <section class="pf-sec" id="deployments">
        <div class="pf-sec-head">
            <div><h2>Project deployment history</h2><p>Chronological site assignments, roles performed, and deployment durations.</p></div>
            <button class="pf-add" type="button" data-open="dlgAssign"><?= ico('assign') ?>Deploy / Reassign</button>
        </div>

        <?php $svg = wd_chart($assignments); if ($svg): ?>
        <div class="pf-timeline-top">
            <div>
                <?= $svg ?>
                <p style="font-size:.76rem;color:var(--muted);font-weight:600;margin-top:6px">Lime: active deployment · Dark green: completed · Grey: reassigned · Red: removed. Click any project to open details.</p>
            </div>
            <div class="pf-keydates">
                <div class="pf-kd"><span>First deployment</span><b><?= h(dfmt(end($assignments)['assigned_date'] ?? null)) ?></b></div>
                <div class="pf-kd"><span>Latest deployment</span><b><?= h(dfmt($assignments[0]['assigned_date'] ?? null)) ?></b></div>
                <div class="pf-kd"><span>Total site days</span><b><?= number_format($totalDays) ?> day<?= $totalDays === 1 ? '' : 's' ?></b></div>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!$assignments): ?>
            <div class="empty">This worker has no project assignment records yet.</div>
        <?php else: ?>
            <div class="pf-table-wrap">
                <table class="pf-table">
                    <thead>
                        <tr>
                            <th>Project</th>
                            <th>Assigned Role</th>
                            <th>Start Date</th>
                            <th>End Date</th>
                            <th>Days</th>
                            <th>Assigned By</th>
                            <th>Status</th>
                            <th>Remarks</th>
                            <th style="text-align:right">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($assignments as $a): ?>
                        <tr>
                            <td>
                                <a class="proj-link" href="project_details.php?id=<?= (int)$a['project_id'] ?>" title="Open project details">
                                    <?= h($a['project_name']) ?>
                                </a>
                                <div style="font-size:.74rem;color:var(--muted)"><?= h(($a['project_code'] ? $a['project_code'] . ' · ' : '') . ($a['location'] ?? '')) ?></div>
                            </td>
                            <td><?= h($a['assigned_role'] ?: '—') ?></td>
                            <td><?= h(dfmt($a['assigned_date'])) ?></td>
                            <td><?= h(dfmt($a['ended_date'])) ?></td>
                            <td><b><?= (int)$a['deployed_days'] ?></b></td>
                            <td><?= h($a['assigned_by_name'] ?: '—') ?></td>
                            <td><span class="st-badge <?= h($a['status']) ?>"><?= h(nice($a['status'])) ?></span></td>
                            <td style="color:var(--muted);max-width:220px"><?= h($a['remarks'] ?: '—') ?></td>
                            <td style="text-align:right">
                                <?php if ($a['status'] === 'active'): ?>
                                    <form method="post" style="display:inline-flex;gap:4px" onsubmit="return confirm('Update this active assignment?')">
                                        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                                        <input type="hidden" name="action" value="end_assignment">
                                        <input type="hidden" name="worker_id" value="<?= $workerId ?>">
                                        <input type="hidden" name="assignment_id" value="<?= (int)$a['id'] ?>">
                                        <button class="mini-btn" type="submit" name="end_status" value="completed">Complete</button>
                                        <button class="mini-btn rm" type="submit" name="end_status" value="removed">Remove</button>
                                    </form>
                                <?php else: ?>
                                    <span style="color:var(--muted);font-size:.76rem">Closed</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <!-- LABOR & EARNINGS BREAKDOWN -->
    <section class="pf-sec" id="earnings">
        <div class="pf-sec-head">
            <div><h2>Estimated labor breakdown by project</h2><p>Computed from recorded assignment spans multiplied by the worker's current daily rate (<?= h(wd_money($dailyRate)) ?>/day).</p></div>
        </div>
        <div class="pf-budget">
            <div class="pf-bx"><span>Standard daily rate</span><b><?= h(wd_money($dailyRate)) ?></b></div>
            <div class="pf-bx"><span>Active daily run-rate</span><b><?= h(wd_money(count($activeSites) * $dailyRate)) ?></b></div>
            <div class="pf-bx"><span>Cumulative deployed days</span><b><?= number_format($totalDays) ?></b></div>
            <div class="pf-bx"><span>Est. cumulative labor value</span><b><?= h(wd_money($estLaborVal)) ?></b></div>
        </div>
        <?php if ($byProject):
            $mxDays = max(array_map(fn($r) => (int)$r['days'], $byProject)) ?: 1; ?>
            <h3 class="pf-sub">Deployment share by project</h3>
            <?php foreach ($byProject as $bp): ?>
            <div class="pf-cat">
                <a class="proj-link" href="project_details.php?id=<?= (int)$bp['project_id'] ?>" title="Open project details for <?= h($bp['project_name']) ?>"><?= h($bp['project_name']) ?></a>
                <div class="bar"><i style="width:<?= round($bp['days'] / $mxDays * 100) ?>%"></i></div>
                <span><?= (int)$bp['days'] ?>d · <?= h(pshort($bp['value'])) ?></span>
            </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="empty">No project deployments recorded yet to compute labor allocation.</div>
        <?php endif; ?>
    </section>

    <!-- FIELD PHOTO JOURNAL -->
    <section class="pf-sec" id="fieldphotos">
        <div class="pf-sec-head">
            <div><h2>On-site work journal</h2><p>Field snapshots of this worker in action across construction sites, organized chronologically.</p></div>
            <?php if ($schemaOk): ?><button class="pf-add" type="button" data-open="dlgUpload" data-cat="field"><?= ico('plus') ?>Add field photos</button><?php endif; ?>
        </div>
        <?php if ($fieldF):
            usort($fieldF, fn($a, $b) => strcmp((string)($a['taken_on'] ?: $a['created_at']), (string)($b['taken_on'] ?: $b['created_at'])));
            $byMonth = [];
            foreach ($fieldF as $f) {
                $dStr = $f['taken_on'] ?: substr((string)$f['created_at'], 0, 10);
                $mk   = $dStr ? date('F Y', strtotime($dStr)) : 'Undated';
                $byMonth[$mk][] = $f;
            } ?>
        <div class="pf-journal">
            <?php foreach ($byMonth as $month => $items): ?>
            <div class="pf-month">
                <h3><?= h($month) ?></h3>
                <div class="pf-strip">
                    <?php foreach ($items as $f):
                        $dStr = $f['taken_on'] ?: substr((string)$f['created_at'], 0, 10);
                        $cap  = trim($f['title'] . ($f['description'] ? ' — ' . $f['description'] : '')); ?>
                    <figure class="pf-ph">
                        <a href="<?= h($fileUrl($f)) ?>" data-lb data-cap="<?= h(dfmt($dStr) . ($cap ? ' — ' . $cap : '')) ?>"><img loading="lazy" src="<?= h($fileUrl($f)) ?>" alt="<?= h($f['title']) ?>"></a>
                        <figcaption class="t"><?= h(dfmt($dStr)) ?><small><?= h($cap) ?></small></figcaption>
                        <form method="post" onsubmit="return confirm('Delete this photo permanently?')">
                            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                            <input type="hidden" name="action" value="delete_file">
                            <input type="hidden" name="file_id" value="<?= (int)$f['id'] ?>">
                            <button class="pf-del" type="submit" aria-label="Delete photo"><?= ico('trash') ?></button>
                        </form>
                    </figure>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?><div class="empty">No field work photos uploaded yet.</div><?php endif; ?>
    </section>

    <!-- DOWNLOADS -->
    <section class="pf-sec" id="downloads">
        <div class="pf-sec-head">
            <div><h2>Downloads &amp; attachments</h2><p><?= count($files) ?> file<?= count($files) === 1 ? '' : 's' ?> · <?= h(wd_bytes(array_sum(array_map(fn($f) => (int)$f['size_bytes'], $files)))) ?> in total.</p></div>
            <?php if ($schemaOk): ?><button class="pf-add" type="button" data-open="dlgUpload" data-cat="document"><?= ico('plus') ?>Add document</button><?php endif; ?>
        </div>
        <?php if ($files): ?>
        <div class="pf-table-wrap"><table class="pf-table">
            <thead><tr><th>File</th><th>Category</th><th>Size</th><th>Added</th><th style="text-align:right">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($files as $f): [$ext, $col] = wd_ftype($f); ?>
            <tr>
                <td><span class="ft" style="--tc:<?= h($col) ?>"><?= h($ext) ?></span><strong><?= h($f['title']) ?></strong></td>
                <td><?= h(WD_CATS[$f['category']] ?? 'File') ?></td>
                <td><?= h(wd_bytes($f['size_bytes'])) ?></td>
                <td><?= h(dfmt(substr((string)$f['created_at'], 0, 10))) ?></td>
                <td style="text-align:right;white-space:nowrap">
                    <a class="pf-link" href="<?= h($fileUrl($f)) ?>" target="_blank" rel="noopener">View</a>
                    <a class="pf-link" style="margin-left:10px" href="<?= h($fileUrl($f, true)) ?>"><?= ico('download') ?>Download</a>
                    <form method="post" style="display:inline-flex;margin-left:8px" onsubmit="return confirm('Delete this file permanently?')">
                        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                        <input type="hidden" name="action" value="delete_file">
                        <input type="hidden" name="file_id" value="<?= (int)$f['id'] ?>">
                        <button class="pf-del" type="submit" aria-label="Delete <?= h($f['title']) ?>"><?= ico('trash') ?></button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php else: ?><div class="empty">Nothing to download yet. Every file uploaded to this worker's portfolio is listed here.</div><?php endif; ?>
    </section>

    <!-- AUDIT TRAIL -->
    <section class="pf-sec" id="audit">
        <div class="pf-sec-head">
            <div><h2>Audit trail</h2><p>Recent administrative actions recorded for this worker.</p></div>
        </div>
        <?php if ($logs): ?>
        <div class="pf-table-wrap"><table class="pf-table">
            <thead><tr><th>Action</th><th>Details</th><th>Recorded By</th><th>Timestamp</th></tr></thead>
            <tbody>
                <?php foreach ($logs as $lg): ?>
                <tr>
                    <td><b><?= h($lg['action']) ?></b></td>
                    <td><?= h($lg['remarks'] ?: '—') ?></td>
                    <td><?= h($lg['actor_name'] ?: 'System') ?></td>
                    <td><?= h(date('M j, Y g:i A', strtotime($lg['created_at']))) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php else: ?>
            <div class="empty">No audit trail entries recorded for this worker yet.</div>
        <?php endif; ?>
    </section>

    <!-- SQL INSPECTOR -->
    <section class="host" style="margin-top:-6px">
        <div style="display:flex;justify-content:flex-end"><button class="sqlbtn" type="button" aria-expanded="false" title="Show the SQL behind this page"><?= ico('code') ?>SQL</button></div>
        <div class="sql">
            <?php foreach ($SQLLOG as $q): ?>
            <div class="sql-src"><?= ico('database') ?> Reads <?= implode(' ', array_map(fn($x) => '<code>' . h($x) . '</code>', $q['tables'])) ?></div>
            <pre><?= h($q['sql']) ?></pre>
            <?php endforeach; ?>
            <div class="sql-src" style="margin-top:12px">Every query above is run with <code>worker_id = <?= (int)$workerId ?></code> bound as a prepared-statement parameter.</div>
        </div>
    </section>

    <div class="foot-note">&copy; <?= $year ?> ARCHION CWIMS. All rights reserved.</div>

    <!-- DIALOG: EDIT WORKER & PORTFOLIO BIO -->
    <dialog id="dlgEdit" aria-labelledby="dlgEditT">
        <form method="post">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="update_worker">
            <input type="hidden" name="worker_id" value="<?= $workerId ?>">
            <div class="dlg-h">
                <h3 id="dlgEditT">Edit Worker &amp; Portfolio Profile</h3>
                <button class="pf-del" type="button" data-close aria-label="Close"><?= ico('x') ?></button>
            </div>
            <div class="dlg-b">
                <div class="row2">
                    <div class="fld">
                        <label>Full Name *</label>
                        <input name="full_name" required maxlength="150" value="<?= h($worker['full_name']) ?>">
                    </div>
                    <div class="fld">
                        <label>Worker Code</label>
                        <input name="worker_code" maxlength="50" value="<?= h($worker['worker_code'] ?? '') ?>">
                    </div>
                </div>
                <div class="row2">
                    <div class="fld">
                        <label>Primary Position *</label>
                        <select name="position_id" required>
                            <?php foreach ($positions as $pos): ?>
                                <option value="<?= (int)$pos['id'] ?>" <?= (int)$pos['id'] === (int)$worker['position_id'] ? 'selected' : '' ?>><?= h($pos['position_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="fld">
                        <label>Daily Rate (₱)</label>
                        <input type="number" name="daily_rate" min="0" step="0.01" required value="<?= h(number_format((float)$worker['daily_rate'], 2, '.', '')) ?>">
                    </div>
                </div>
                <div class="row2">
                    <div class="fld">
                        <label>Contact Number</label>
                        <input name="contact_number" maxlength="50" value="<?= h($worker['contact_number'] ?? '') ?>">
                    </div>
                    <div class="fld">
                        <label>Employment Status</label>
                        <select name="status">
                            <option value="active" <?= $worker['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                            <option value="inactive" <?= $worker['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                        </select>
                    </div>
                </div>
                <?php if ($schemaOk): ?>
                <div class="row2">
                    <div class="fld">
                        <label>Portfolio Headline</label>
                        <input name="headline" maxlength="160" placeholder="e.g. Master Mason & Structural Formwork Lead" value="<?= h($profile['headline'] ?? '') ?>">
                    </div>
                    <div class="fld">
                        <label>Years of Experience</label>
                        <input type="number" name="years_experience" min="0" max="70" step="0.5" placeholder="e.g. 8.5" value="<?= h($profile['years_experience'] ?? '') ?>">
                    </div>
                </div>
                <div class="fld">
                    <label>Craftsmanship Summary / Bio</label>
                    <textarea name="bio" rows="3" maxlength="4000" placeholder="Describe work experience, specialties, blueprint reading, tool proficiency..."><?= h($profile['bio'] ?? '') ?></textarea>
                </div>
                <div class="fld">
                    <label>Trade Skills <small>(comma-separated tags)</small></label>
                    <input name="skills" maxlength="500" placeholder="e.g. Concrete Pouring, Rebar Fabrication, Tile Setting, Scaffolding" value="<?= h($profile['skills'] ?? '') ?>">
                </div>
                <div class="fld">
                    <label>Home Address</label>
                    <input name="address" maxlength="255" value="<?= h($profile['address'] ?? '') ?>">
                </div>
                <div class="row2">
                    <div class="fld">
                        <label>Emergency Contact Name</label>
                        <input name="emergency_name" maxlength="120" value="<?= h($profile['emergency_name'] ?? '') ?>">
                    </div>
                    <div class="fld">
                        <label>Relationship</label>
                        <input name="emergency_relation" maxlength="60" placeholder="e.g. Spouse, Parent" value="<?= h($profile['emergency_relation'] ?? '') ?>">
                    </div>
                </div>
                <div class="fld">
                    <label>Emergency Contact Phone</label>
                    <input name="emergency_phone" maxlength="40" value="<?= h($profile['emergency_phone'] ?? '') ?>">
                </div>
                <?php endif; ?>
            </div>
            <div class="dlg-f">
                <button class="btn line" type="button" data-close>Cancel</button>
                <button class="btn" type="submit"><?= ico('check') ?>Save Profile</button>
            </div>
        </form>
    </dialog>

    <!-- DIALOG: DEPLOY / REASSIGN -->
    <dialog id="dlgAssign" aria-labelledby="dlgAssignT">
        <form method="post">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="assign_project">
            <input type="hidden" name="worker_id" value="<?= $workerId ?>">
            <div class="dlg-h">
                <h3 id="dlgAssignT">Deploy <?= h($worker['full_name']) ?></h3>
                <button class="pf-del" type="button" data-close aria-label="Close"><?= ico('x') ?></button>
            </div>
            <div class="dlg-b">
                <div class="fld">
                    <label>Target Project *</label>
                    <select name="project_id" required>
                        <option value="">— Select project —</option>
                        <?php foreach ($projects as $p): ?>
                            <option value="<?= (int)$p['id'] ?>"><?= h(($p['project_code'] ? $p['project_code'] . ' · ' : '') . $p['project_name'] . ' (' . nice($p['status']) . ')') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="row2">
                    <div class="fld">
                        <label>Assigned Role</label>
                        <input name="assigned_role" maxlength="100" value="<?= h($worker['position_name']) ?>">
                    </div>
                    <div class="fld">
                        <label>Start Date</label>
                        <input type="date" name="assigned_date" required value="<?= h($today) ?>">
                    </div>
                </div>
                <div class="fld">
                    <label>Remarks</label>
                    <input name="remarks" maxlength="500" placeholder="Optional deployment notes">
                </div>
                <?php if ($activeSites): ?>
                <label class="chk-row">
                    <input type="checkbox" name="reassign_existing" value="1" checked style="width:16px;height:16px;margin-top:2px;accent-color:var(--forest)">
                    <span>Reassign from current active project(s) (marks current active deployment as <em>reassigned</em>)</span>
                </label>
                <?php endif; ?>
            </div>
            <div class="dlg-f">
                <button class="btn line" type="button" data-close>Cancel</button>
                <button class="btn" type="submit"><?= ico('assign') ?>Confirm Deployment</button>
            </div>
        </form>
    </dialog>

    <?php if ($schemaOk): ?>
    <!-- DIALOG: UPLOAD PORTFOLIO FILES -->
    <dialog id="dlgUpload" aria-labelledby="dlgUploadT">
        <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="upload_file">
            <div class="dlg-h"><h3 id="dlgUploadT">Upload portfolio files</h3><button class="pf-del" type="button" data-close aria-label="Close"><?= ico('x') ?></button></div>
            <div class="dlg-b">
                <div class="fld"><label for="upCat">Portfolio section</label>
                    <select id="upCat" name="category"><?php foreach (WD_CATS as $ck => $cl): ?><option value="<?= $ck ?>"><?= h($cl) ?></option><?php endforeach; ?></select></div>
                <div class="fld"><label for="upFiles">Files</label><input id="upFiles" type="file" name="files[]" multiple required>
                    <small id="upHint">Up to <?= wd_bytes(WD_MAX_BYTES) ?> each. JPG, PNG, WebP, GIF, PDF, Word, Excel, ZIP, TXT, CSV.</small></div>
                <div class="fld"><label for="upTitle">Title <small>(optional; used when uploading one file)</small></label><input id="upTitle" name="title" maxlength="160"></div>
                <div class="fld"><label for="upDesc">Short description <small>(optional)</small></label><input id="upDesc" name="description" maxlength="255"></div>
                <div class="row2">
                    <div class="fld" id="upTakenW"><label for="upTaken">Date taken / issued</label><input id="upTaken" type="date" name="taken_on" max="<?= h($today) ?>" value="<?= h($today) ?>"></div>
                    <div class="fld" id="upExpW" hidden><label for="upExp">Expiry date <small>(optional)</small></label><input id="upExp" type="date" name="expires_on"></div>
                </div>
            </div>
            <div class="dlg-f"><button class="btn line" type="button" data-close>Cancel</button><button class="btn" type="submit"><?= ico('plus') ?>Upload</button></div>
        </form>
    </dialog>

    <!-- DIALOG: ADD CREDENTIAL -->
    <dialog id="dlgCred" aria-labelledby="dlgCredT">
        <form method="post">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="add_credential">
            <div class="dlg-h"><h3 id="dlgCredT">Add certification or qualification</h3><button class="pf-del" type="button" data-close aria-label="Close"><?= ico('x') ?></button></div>
            <div class="dlg-b">
                <div class="fld">
                    <label for="cType">Credential Type</label>
                    <select id="cType" name="cred_type">
                        <?php foreach (WD_CRED_TYPES as $tk => $tl): ?>
                            <option value="<?= $tk ?>"><?= h($tl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fld">
                    <label for="cTitle">Title *</label>
                    <input id="cTitle" name="title" maxlength="160" required placeholder="e.g. TESDA Masonry NC II">
                </div>
                <div class="row2">
                    <div class="fld">
                        <label for="cIssuer">Issuing Body</label>
                        <input id="cIssuer" name="issuer" maxlength="140" placeholder="e.g. TESDA / DOLE">
                    </div>
                    <div class="fld">
                        <label for="cNo">Certificate / License No.</label>
                        <input id="cNo" name="credential_no" maxlength="80" placeholder="e.g. NC2-2026-00412">
                    </div>
                </div>
                <div class="row2">
                    <div class="fld">
                        <label for="cIss">Issued Date</label>
                        <input id="cIss" type="date" name="issued_date">
                    </div>
                    <div class="fld">
                        <label for="cExp">Expiry Date <small>(optional)</small></label>
                        <input id="cExp" type="date" name="expiry_date">
                    </div>
                </div>
                <div class="fld">
                    <label for="cSt">Verification Status</label>
                    <select id="cSt" name="status">
                        <option value="verified">Verified</option>
                        <option value="pending">Pending review</option>
                        <option value="expired">Expired</option>
                    </select>
                </div>
            </div>
            <div class="dlg-f"><button class="btn line" type="button" data-close>Cancel</button><button class="btn" type="submit">Add Credential</button></div>
        </form>
    </dialog>
    <?php endif; ?>

    <!-- LIGHTBOX -->
    <div class="lb" id="lb" role="dialog" aria-modal="true" aria-label="Image viewer">
        <button class="x" type="button" aria-label="Close"><?= ico('x') ?></button>
        <button class="pv" type="button" aria-label="Previous image"><?= ico('back') ?></button>
        <button class="nx" type="button" aria-label="Next image" style="transform:scaleX(-1)"><?= ico('back') ?></button>
        <img alt=""><p></p>
    </div>
<?php endif; ?>
</main>
</div>
</div>

<script>
(() => {
  const $ = s => document.querySelector(s), $$ = s => Array.from(document.querySelectorAll(s));

  /* Sidebar toggle */
  const side = $('#side'), scrim = $('#scrim'), menu = $('#menuBtn');
  if (side && scrim && menu) {
    const nav = o => { side.classList.toggle('open', o); scrim.classList.toggle('on', o); menu.setAttribute('aria-expanded', o); };
    menu.addEventListener('click', () => nav(!side.classList.contains('open')));
    scrim.addEventListener('click', () => nav(false));
    document.addEventListener('keydown', e => { if (e.key === 'Escape') nav(false); });
  }

  /* Show SQL */
  const allBtn = $('#sqlAll');
  if (allBtn) {
    const span = allBtn.querySelector('span');
    const set = on => {
      $$('.host').forEach(h => h.classList.toggle('sql-open', on));
      $$('.sqlbtn').forEach(b => b.setAttribute('aria-expanded', on));
      allBtn.setAttribute('aria-pressed', on);
      span.textContent = on ? 'Hide SQL' : 'Show SQL';
    };
    allBtn.addEventListener('click', () => set(allBtn.getAttribute('aria-pressed') !== 'true'));
    $$('.sqlbtn').forEach(b => b.addEventListener('click', () => set(!b.closest('.host').classList.contains('sql-open'))));
  }

  /* Dialogs */
  const hints = {
    portrait:    'Images only (JPG, PNG, WebP, GIF). Replaces the current profile portrait.',
    cover:       'Images only (JPG, PNG, WebP, GIF). Replaces the current portfolio cover banner.',
    showcase:    'Images only (JPG, PNG, WebP, GIF). Completed project work and craftsmanship photos.',
    field:       'Images only (JPG, PNG, WebP, GIF). On-site work journal photos.',
    certificate: 'PDF or image scan of TESDA NC or trade certificate.',
    license:     'PDF or image scan of government ID or trade license.',
    clearance:   'PDF or image scan of NBI, medical, or safety clearance.',
  };
  $$('[data-open]').forEach(b => b.addEventListener('click', () => {
    const d = document.getElementById(b.dataset.open);
    if (!d) return;
    if (b.dataset.cat) {
      const s = d.querySelector('#upCat');
      if (s) { s.value = b.dataset.cat; s.dispatchEvent(new Event('change')); }
    }
    d.showModal();
  }));
  $$('dialog').forEach(d => {
    d.addEventListener('click', e => { if (e.target === d) d.close(); });
    d.querySelectorAll('[data-close]').forEach(c => c.addEventListener('click', () => d.close()));
  });

  const cat = $('#upCat');
  if (cat) cat.addEventListener('change', () => {
    const imgOnly = ['portrait', 'cover', 'showcase', 'field'].includes(cat.value);
    const hasExp  = ['certificate', 'license', 'clearance'].includes(cat.value);
    $('#upExpW').hidden = !hasExp;
    const f = $('#upFiles');
    f.accept = imgOnly ? 'image/*' : '';
    $('#upHint').textContent = hints[cat.value] || 'Up to 25 MB each. PDF, Word, Excel, images, ZIP, TXT, CSV.';
  });

  /* Sticky section nav highlight */
  const links = $$('#pfNav a');
  if (links.length && 'IntersectionObserver' in window) {
    const map = new Map(links.map(a => [a.getAttribute('href').slice(1), a]));
    const io = new IntersectionObserver(es => es.forEach(e => {
      if (e.isIntersecting) {
        links.forEach(l => l.classList.remove('on'));
        const l = map.get(e.target.id);
        if (l) { l.classList.add('on'); l.scrollIntoView({ block: 'nearest', inline: 'center' }); }
      }
    }), { rootMargin: '-30% 0px -60% 0px' });
    map.forEach((_, id) => { const s = document.getElementById(id); if (s) io.observe(s); });
  }

  /* Lightbox */
  const lb = $('#lb');
  if (lb) {
    const items = $$('[data-lb]'), img = lb.querySelector('img'), cap = lb.querySelector('p');
    let i = 0;
    const show = n => {
      if (!items.length) return;
      i = (n + items.length) % items.length;
      img.src = items[i].getAttribute('href');
      cap.textContent = items[i].dataset.cap || '';
    };
    const close = () => lb.classList.remove('on');
    items.forEach((a, n) => a.addEventListener('click', e => { e.preventDefault(); show(n); lb.classList.add('on'); }));
    lb.querySelector('.x').addEventListener('click', close);
    lb.querySelector('.pv').addEventListener('click', () => show(i - 1));
    lb.querySelector('.nx').addEventListener('click', () => show(i + 1));
    lb.addEventListener('click', e => { if (e.target === lb) close(); });
    document.addEventListener('keydown', e => {
      if (!lb.classList.contains('on')) return;
      if (e.key === 'Escape') close();
      if (e.key === 'ArrowLeft') show(i - 1);
      if (e.key === 'ArrowRight') show(i + 1);
    });
  }
})();
</script>
</body>
</html>
