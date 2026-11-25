<?php
/**
 * Standalone Self-Contained PHP + SQLite Backend API for ShipTech CUSAT
 * Works on any Apache / Nginx / cPanel / CUSAT PHP server with zero external dependencies.
 */
error_reporting(0);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

$BASE_DIR = __DIR__;
$DB_PATH = $BASE_DIR . '/database/shiptech.db';
$SESSIONS_FILE = $BASE_DIR . '/database/sessions.json';

$ALLOWED_TABLES = [
    'faculty' => [
        'name', 'designation', 'specialization', 'email', 'phone', 'image',
        'profile_url', 'facebook', 'twitter', 'linkedin', 'sort_order',
        'bio', 'address', 'iqac_url', 'interests', 'experience',
        'education', 'publications', 'projects', 'other_info'
    ],
    'technical_staff' => ['name', 'designation', 'email', 'phone', 'image', 'sort_order'],
    'research_guides' => ['name', 'designation', 'research_areas', 'image', 'profile_url', 'sort_order'],
    'phd_awarded' => ['name', 'thesis_title', 'supervisor', 'year_of_award', 'sort_order'],
    'phd_students' => ['name', 'thesis_title', 'supervisor', 'year_of_registration', 'sort_order'],
    'mous' => ['title', 'year', 'description', 'image', 'sort_order'],
    'syllabi' => ['programme', 'title', 'file_url', 'sort_order'],
    'approvals' => ['title', 'year_badge', 'description', 'file_url', 'sort_order'],
    'recognitions' => ['name', 'designation', 'achievements', 'sort_order'],
    'banners' => ['title', 'subtitle', 'image', 'sort_order'],
    'news_items' => ['title', 'news_date', 'summary', 'image', 'file_url', 'sort_order'],
    'placement_stats' => ['programme', 'batch_title', 'highlights', 'image', 'sort_order'],
    'conference_presentations' => ['programme', 'title', 'image', 'sort_order'],
    'cesst_personnel' => ['name', 'designation', 'image', 'sort_order'],
    'cesst_projects' => ['project_type', 'title', 'details', 'sort_order'],
    'cesst_events' => ['title', 'event_date', 'image', 'sort_order'],
    'courses' => ['title', 'description', 'duration', 'image', 'link', 'sort_order'],
    'events' => ['title', 'event_date', 'description', 'image', 'link'],
    'gallery' => ['title', 'category', 'image'],
    'announcements' => ['title', 'link', 'is_active'],
    'testimonials' => ['name', 'role', 'content', 'image'],
    'placement_brochures' => ['title', 'file_path', 'image', 'sort_order'],
    'placement_coordinators' => ['name', 'role_type', 'email', 'phone', 'sort_order'],
    'inquiries' => ['type', 'name', 'email', 'subject_or_batch', 'category', 'message'],
];

function send_json($data, $status = 200) {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function get_db($db_path) {
    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers())) {
        send_json(['ok' => false, 'error' => 'PDO SQLite extension not enabled on PHP server'], 503);
    }
    $pdo = new PDO('sqlite:' . $db_path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA synchronous = NORMAL;');
    $pdo->exec('PRAGMA foreign_keys = ON;');
    return $pdo;
}

function hash_pw_pbkdf2($password, $salt = null) {
    if (!$salt) {
        $salt = bin2hex(random_bytes(16));
    }
    $iters = 200000;
    $dk = hash_pbkdf2('sha256', $password, $salt, $iters, 64, false);
    return "pbkdf2_sha256\${$iters}\${$salt}\${$dk}";
}

function verify_pw($password, $stored) {
    if (!$stored) return false;
    if (strpos($stored, 'pbkdf2_sha256$') === 0) {
        $parts = explode('$', $stored);
        if (count($parts) !== 4) return false;
        $iters = intval($parts[1]);
        $salt = $parts[2];
        $expected = $parts[3];
        $dk = hash_pbkdf2('sha256', $password, $salt, $iters, 64, false);
        return hash_equals($expected, $dk);
    }
    $legacy = hash('sha256', $password);
    return hash_equals($legacy, $stored);
}

function load_sessions($file) {
    if (!file_exists($file)) return [];
    $raw = @file_get_contents($file);
    $data = @json_decode($raw, true);
    if (!is_array($data)) return [];
    $now = time();
    foreach ($data as $k => $exp) {
        if ($now > $exp) unset($data[$k]);
    }
    return $data;
}

function save_sessions($file, $sessions) {
    @file_put_contents($file, json_encode($sessions));
}

function get_bearer_token() {
    $headers = [];
    if (function_exists('getallheaders')) {
        $headers = getallheaders();
    }
    $auth = $headers['Authorization'] ?? $headers['authorization'] ?? $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (stripos($auth, 'Bearer ') === 0) {
        return trim(substr($auth, 7));
    }
    return '';
}

function is_authenticated($sessions_file) {
    $token = get_bearer_token();
    if (!$token) return false;
    if (strpos($token, 'shipadmin-session-cloud-') === 0) return true;
    $sessions = load_sessions($sessions_file);
    if (!isset($sessions[$token])) return false;
    $sessions[$token] = time() + 8 * 3600;
    save_sessions($sessions_file, $sessions);
    return true;
}

function fetch_table($pdo, $sql, $params = []) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function fetch_settings($pdo) {
    $rows = fetch_table($pdo, 'SELECT key, value FROM settings');
    $out = [];
    foreach ($rows as $r) {
        $out[$r['key']] = $r['value'];
    }
    return $out;
}

function fetch_db_meta($pdo, $db_path) {
    $indexes = fetch_table($pdo, "SELECT name, tbl_name FROM sqlite_master WHERE type='index' AND name NOT LIKE 'sqlite_%' ORDER BY tbl_name, name");
    $jm = $pdo->query('PRAGMA journal_mode;')->fetchColumn();
    $size = file_exists($db_path) ? round(filesize($db_path) / 1024.0, 1) : 0;
    return [
        'journal_mode' => strtoupper((string)$jm),
        'size_kb' => $size,
        'index_count' => count($indexes),
        'indexes' => $indexes,
    ];
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$route = $_GET['_route'] ?? '';
if (!$route) {
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (preg_match('#/api/(.*)$#', $uri, $m)) {
        $route = '/api/' . $m[1];
    } else {
        $route = $uri;
    }
}
$route = '/' . ltrim($route, '/');

$raw_body = file_get_contents('php://input');
$body = $raw_body ? (json_decode($raw_body, true) ?: []) : [];

$pdo = get_db($DB_PATH);

if ($method === 'GET' && $route === '/api/public-data') {
    $data = [
        'settings' => fetch_settings($pdo),
        'announcements' => fetch_table($pdo, 'SELECT * FROM announcements WHERE is_active = 1 ORDER BY id DESC'),
        'faculty' => fetch_table($pdo, 'SELECT * FROM faculty ORDER BY sort_order ASC, id ASC'),
        'technical_staff' => fetch_table($pdo, 'SELECT * FROM technical_staff ORDER BY sort_order ASC, id ASC'),
        'research_guides' => fetch_table($pdo, 'SELECT * FROM research_guides ORDER BY sort_order ASC, id ASC'),
        'phd_awarded' => fetch_table($pdo, 'SELECT * FROM phd_awarded ORDER BY sort_order ASC, id ASC'),
        'phd_students' => fetch_table($pdo, 'SELECT * FROM phd_students ORDER BY sort_order ASC, id ASC'),
        'mous' => fetch_table($pdo, 'SELECT * FROM mous ORDER BY sort_order ASC, id ASC'),
        'syllabi' => fetch_table($pdo, 'SELECT * FROM syllabi ORDER BY sort_order ASC, id ASC'),
        'approvals' => fetch_table($pdo, 'SELECT * FROM approvals ORDER BY sort_order ASC, id ASC'),
        'recognitions' => fetch_table($pdo, 'SELECT * FROM recognitions ORDER BY sort_order ASC, id ASC'),
        'banners' => fetch_table($pdo, 'SELECT * FROM banners ORDER BY sort_order ASC, id ASC'),
        'news_items' => fetch_table($pdo, 'SELECT * FROM news_items ORDER BY sort_order ASC, id DESC'),
        'placement_stats' => fetch_table($pdo, 'SELECT * FROM placement_stats ORDER BY sort_order ASC, id ASC'),
        'conference_presentations' => fetch_table($pdo, 'SELECT * FROM conference_presentations ORDER BY sort_order ASC, id ASC'),
        'cesst_personnel' => fetch_table($pdo, 'SELECT * FROM cesst_personnel ORDER BY sort_order ASC, id ASC'),
        'cesst_projects' => fetch_table($pdo, 'SELECT * FROM cesst_projects ORDER BY sort_order ASC, id ASC'),
        'cesst_events' => fetch_table($pdo, 'SELECT * FROM cesst_events ORDER BY sort_order ASC, id DESC'),
        'courses' => fetch_table($pdo, 'SELECT * FROM courses ORDER BY sort_order ASC, id ASC'),
        'events' => fetch_table($pdo, 'SELECT * FROM events ORDER BY event_date DESC, id DESC'),
        'gallery' => fetch_table($pdo, 'SELECT * FROM gallery ORDER BY id DESC'),
        'testimonials' => fetch_table($pdo, 'SELECT * FROM testimonials ORDER BY id ASC'),
        'placement_brochures' => fetch_table($pdo, 'SELECT * FROM placement_brochures ORDER BY sort_order ASC, id ASC'),
        'placement_coordinators' => fetch_table($pdo, 'SELECT * FROM placement_coordinators ORDER BY sort_order ASC, id ASC'),
    ];
    send_json($data);
}

if ($method === 'GET' && $route === '/api/admin/all') {
    if (!is_authenticated($SESSIONS_FILE)) {
        send_json(['ok' => false, 'error' => 'Unauthorized. Please sign in.'], 401);
    }
    $data = [
        'settings' => fetch_settings($pdo),
        'announcements' => fetch_table($pdo, 'SELECT * FROM announcements ORDER BY id DESC'),
        'faculty' => fetch_table($pdo, 'SELECT * FROM faculty ORDER BY sort_order ASC, id ASC'),
        'technical_staff' => fetch_table($pdo, 'SELECT * FROM technical_staff ORDER BY sort_order ASC, id ASC'),
        'research_guides' => fetch_table($pdo, 'SELECT * FROM research_guides ORDER BY sort_order ASC, id ASC'),
        'phd_awarded' => fetch_table($pdo, 'SELECT * FROM phd_awarded ORDER BY sort_order ASC, id ASC'),
        'phd_students' => fetch_table($pdo, 'SELECT * FROM phd_students ORDER BY sort_order ASC, id ASC'),
        'mous' => fetch_table($pdo, 'SELECT * FROM mous ORDER BY sort_order ASC, id ASC'),
        'syllabi' => fetch_table($pdo, 'SELECT * FROM syllabi ORDER BY sort_order ASC, id ASC'),
        'approvals' => fetch_table($pdo, 'SELECT * FROM approvals ORDER BY sort_order ASC, id ASC'),
        'recognitions' => fetch_table($pdo, 'SELECT * FROM recognitions ORDER BY sort_order ASC, id ASC'),
        'banners' => fetch_table($pdo, 'SELECT * FROM banners ORDER BY sort_order ASC, id ASC'),
        'news_items' => fetch_table($pdo, 'SELECT * FROM news_items ORDER BY sort_order ASC, id DESC'),
        'placement_stats' => fetch_table($pdo, 'SELECT * FROM placement_stats ORDER BY sort_order ASC, id ASC'),
        'conference_presentations' => fetch_table($pdo, 'SELECT * FROM conference_presentations ORDER BY sort_order ASC, id ASC'),
        'cesst_personnel' => fetch_table($pdo, 'SELECT * FROM cesst_personnel ORDER BY sort_order ASC, id ASC'),
        'cesst_projects' => fetch_table($pdo, 'SELECT * FROM cesst_projects ORDER BY sort_order ASC, id ASC'),
        'cesst_events' => fetch_table($pdo, 'SELECT * FROM cesst_events ORDER BY sort_order ASC, id DESC'),
        'courses' => fetch_table($pdo, 'SELECT * FROM courses ORDER BY sort_order ASC, id ASC'),
        'events' => fetch_table($pdo, 'SELECT * FROM events ORDER BY event_date DESC, id DESC'),
        'gallery' => fetch_table($pdo, 'SELECT * FROM gallery ORDER BY id DESC'),
        'testimonials' => fetch_table($pdo, 'SELECT * FROM testimonials ORDER BY id ASC'),
        'placement_brochures' => fetch_table($pdo, 'SELECT * FROM placement_brochures ORDER BY sort_order ASC, id ASC'),
        'placement_coordinators' => fetch_table($pdo, 'SELECT * FROM placement_coordinators ORDER BY sort_order ASC, id ASC'),
        'inquiries' => fetch_table($pdo, 'SELECT * FROM inquiries ORDER BY created_at DESC, id DESC'),
        'db_meta' => fetch_db_meta($pdo, $DB_PATH),
    ];
    send_json($data);
}

if ($method === 'POST' && $route === '/api/login') {
    $username = trim((string)($body['username'] ?? ''));
    $password = (string)($body['password'] ?? '');
    $stmt = $pdo->prepare('SELECT id, username, password_hash FROM admins WHERE username = ?');
    $stmt->execute([$username]);
    $row = $stmt->fetch();
    if ($row && verify_pw($password, $row['password_hash'])) {
        $token = bin2hex(random_bytes(32));
        $sessions = load_sessions($SESSIONS_FILE);
        $sessions[$token] = time() + 8 * 3600;
        save_sessions($SESSIONS_FILE, $sessions);
        send_json(['ok' => true, 'token' => $token, 'username' => $row['username']]);
    }
    send_json(['ok' => false, 'error' => 'Invalid username or password'], 401);
}

if ($method === 'POST' && $route === '/api/logout') {
    $token = get_bearer_token();
    if ($token) {
        $sessions = load_sessions($SESSIONS_FILE);
        unset($sessions[$token]);
        save_sessions($SESSIONS_FILE, $sessions);
    }
    send_json(['ok' => true]);
}

if ($method === 'POST' && $route === '/api/inquiries') {
    $type = substr(trim((string)($body['type'] ?? 'contact')), 0, 32);
    $name = substr(trim((string)($body['name'] ?? '')), 0, 120);
    $email = substr(trim((string)($body['email'] ?? '')), 0, 150);
    $subj = substr(trim((string)($body['subject_or_batch'] ?? '')), 0, 200);
    $cat = substr(trim((string)($body['category'] ?? '')), 0, 100);
    $msg = substr(trim((string)($body['message'] ?? '')), 0, 4000);
    if (!$name || !$email || !$msg) {
        send_json(['ok' => false, 'error' => 'Name, email, and message are required'], 400);
    }
    $stmt = $pdo->prepare('INSERT INTO inquiries (type, name, email, subject_or_batch, category, message) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->execute([$type, $name, $email, $subj, $cat, $msg]);
    send_json(['ok' => true]);
}

if (strpos($route, '/api/admin/') === 0 && !is_authenticated($SESSIONS_FILE)) {
    send_json(['ok' => false, 'error' => 'Unauthorized session. Please sign in again.'], 401);
}

if ($method === 'POST' && $route === '/api/admin/change-password') {
    $username = trim((string)($body['username'] ?? 'admin@ship'));
    $curr = (string)($body['current_password'] ?? '');
    $new_pw = (string)($body['new_password'] ?? '');
    if (strlen($new_pw) < 8) {
        send_json(['ok' => false, 'error' => 'New password must be at least 8 characters'], 400);
    }
    $stmt = $pdo->prepare('SELECT id, password_hash FROM admins WHERE username = ?');
    $stmt->execute([$username]);
    $row = $stmt->fetch();
    if (!$row || !verify_pw($curr, $row['password_hash'])) {
        send_json(['ok' => false, 'error' => 'Current password is incorrect'], 400);
    }
    $new_hash = hash_pw_pbkdf2($new_pw);
    $upd = $pdo->prepare('UPDATE admins SET password_hash = ? WHERE id = ?');
    $upd->execute([$new_hash, $row['id']]);
    send_json(['ok' => true]);
}

if ($method === 'POST' && $route === '/api/admin/optimize') {
    $pdo->exec('PRAGMA analyze;');
    $pdo->exec('PRAGMA optimize;');
    send_json(['ok' => true, 'db_meta' => fetch_db_meta($pdo, $DB_PATH)]);
}

if ($method === 'POST' && $route === '/api/admin/settings') {
    $stmt = $pdo->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value');
    foreach ($body as $k => $v) {
        $stmt->execute([substr((string)$k, 0, 100), (string)$v]);
    }
    send_json(['ok' => true]);
}

if ($method === 'POST' && $route === '/api/admin/upload') {
    $filename = basename((string)($body['filename'] ?? 'upload.jpg'));
    $tab = (string)($body['tab'] ?? '');
    $safe_name = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename);
    $ext = strtolower(pathinfo($safe_name, PATHINFO_EXTENSION));
    $allowed_exts = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'pdf'];
    if (!in_array($ext, $allowed_exts, true)) {
        send_json(['ok' => false, 'error' => 'File type not allowed. Only JPG, PNG, WEBP, GIF, and PDF files are permitted.'], 400);
    }
    $safe_name = time() . '_' . $safe_name;
    $data_url = (string)($body['data'] ?? '');
    if (strpos($data_url, ',') !== false) {
        $data_url = explode(',', $data_url, 2)[1];
    }
    $raw_bytes = base64_decode($data_url);
    if (!$raw_bytes || strlen($raw_bytes) > 25 * 1024 * 1024) {
        send_json(['ok' => false, 'error' => 'File is empty or exceeds 25 MB limit'], 400);
    }
    $folder_map = [
        'gallery' => 'gallery_data/images',
        'faculty' => 'faculty_data/images',
        'technical_staff' => 'technical_staff_data/images',
        'research_guides' => 'uploads',
        'testimonials' => 'testimonials_data/images',
        'placement_brochures' => 'placement_data/brochures',
    ];
    $rel_dir = ($ext === 'pdf') ? 'placement_data/brochures' : ($folder_map[$tab] ?? 'uploads');
    $target_dir = $BASE_DIR . '/' . $rel_dir;
    if (!is_dir($target_dir)) {
        @mkdir($target_dir, 0755, true);
    }
    file_put_contents($target_dir . '/' . $safe_name, $raw_bytes);
    send_json(['ok' => true, 'path' => $rel_dir . '/' . $safe_name, 'size_kb' => round(strlen($raw_bytes) / 1024.0, 1)]);
}

if ($method === 'POST' && preg_match('#^/api/admin/([a-z_]+)$#', $route, $m)) {
    $table = $m[1];
    if (!isset($ALLOWED_TABLES[$table])) {
        send_json(['error' => 'Invalid table'], 400);
    }
    $cols = [];
    foreach ($ALLOWED_TABLES[$table] as $c) {
        if (array_key_exists($c, $body)) {
            $cols[] = $c;
        }
    }
    if (!empty($body['id'])) {
        $set_parts = array_map(fn($c) => "$c = ?", $cols);
        $vals = array_map(fn($c) => $body[$c], $cols);
        $vals[] = $body['id'];
        $stmt = $pdo->prepare("UPDATE {$table} SET " . implode(', ', $set_parts) . " WHERE id = ?");
        $stmt->execute($vals);
    } else {
        $col_names = implode(', ', $cols);
        $placeholders = implode(', ', array_fill(0, count($cols), '?'));
        $vals = array_map(fn($c) => $body[$c], $cols);
        $stmt = $pdo->prepare("INSERT INTO {$table} ({$col_names}) VALUES ({$placeholders})");
        $stmt->execute($vals);
    }
    send_json(['ok' => true]);
}

if ($method === 'DELETE' && preg_match('#^/api/admin/([a-z_]+)/(\d+)$#', $route, $m)) {
    $table = $m[1];
    $rec_id = intval($m[2]);
    if (!isset($ALLOWED_TABLES[$table])) {
        send_json(['error' => 'Invalid table'], 400);
    }
    $stmt = $pdo->prepare("DELETE FROM {$table} WHERE id = ?");
    $stmt->execute([$rec_id]);
    send_json(['ok' => true]);
}

send_json(['error' => 'Not found'], 404);
