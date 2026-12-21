<?php
/**
 * Standalone Self-Contained PHP + SQLite Backend API for ShipTech CUSAT
 * Compatible with PHP 7.0+ and PHP 8.x on any Apache / Nginx / cPanel / CUSAT server.
 */
error_reporting(0);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

$BASE_DIR = __DIR__;
$DB_PATH = $BASE_DIR . '/database/shiptech.db';
$SESSIONS_FILE = is_writable($BASE_DIR . '/database')
    ? ($BASE_DIR . '/database/sessions.json')
    : (rtrim(sys_get_temp_dir(), '/\\') . '/shiptech_cusat_sessions.json');

$ALLOWED_TABLES = [
    'faculty' => [
        'name', 'designation', 'specialization', 'email', 'phone', 'image',
        'profile_url', 'facebook', 'twitter', 'linkedin', 'sort_order',
        'bio', 'address', 'iqac_url', 'interests', 'experience',
        'education', 'publications', 'projects', 'other_info', 'is_active'
    ],
    'technical_staff' => ['name', 'designation', 'email', 'phone', 'image', 'sort_order', 'is_active'],
    'research_guides' => ['name', 'designation', 'research_areas', 'image', 'profile_url', 'sort_order', 'is_active'],
    'phd_awarded' => ['name', 'thesis_title', 'supervisor', 'year_of_award', 'sort_order', 'is_active'],
    'phd_students' => ['name', 'thesis_title', 'supervisor', 'year_of_registration', 'sort_order', 'is_active'],
    'mous' => ['title', 'year', 'description', 'image', 'sort_order', 'is_active'],
    'syllabi' => ['programme', 'title', 'file_url', 'sort_order', 'is_active'],
    'approvals' => ['title', 'year_badge', 'description', 'file_url', 'sort_order', 'is_active'],
    'recognitions' => ['name', 'designation', 'achievements', 'sort_order', 'is_active'],
    'banners' => ['title', 'subtitle', 'image', 'sort_order', 'is_active'],
    'news_items' => ['title', 'news_date', 'summary', 'image', 'file_url', 'sort_order', 'is_active'],
    'placement_stats' => ['programme', 'batch_title', 'highlights', 'image', 'sort_order', 'is_active'],
    'conference_presentations' => ['programme', 'title', 'image', 'sort_order', 'is_active'],
    'cesst_personnel' => ['name', 'designation', 'image', 'sort_order', 'is_active'],
    'cesst_projects' => ['project_type', 'title', 'details', 'sort_order', 'is_active'],
    'cesst_events' => ['title', 'event_date', 'image', 'sort_order', 'is_active'],
    'courses' => ['title', 'description', 'duration', 'image', 'link', 'sort_order', 'is_active'],
    'events' => ['title', 'event_date', 'description', 'image', 'link', 'is_active'],
    'gallery' => ['title', 'category', 'event_date', 'caption', 'image', 'photos', 'is_active'],
    'announcements' => ['title', 'link', 'is_active'],
    'testimonials' => ['name', 'role', 'content', 'image', 'is_active'],
    'placement_brochures' => ['title', 'file_path', 'image', 'sort_order', 'is_active'],
    'placement_coordinators' => ['name', 'role_type', 'email', 'phone', 'sort_order', 'is_active'],
    'inquiries' => ['type', 'name', 'email', 'subject_or_batch', 'category', 'message'],
];

function send_json($data, $status = 200) {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function get_db($db_path) {
    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        send_json(['ok' => false, 'error' => 'PDO SQLite extension is not enabled on this PHP server.'], 503);
    }
    $pdo = new PDO('sqlite:' . $db_path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
    @$pdo->exec('PRAGMA busy_timeout = 5000;');
    @$pdo->exec('PRAGMA foreign_keys = ON;');
    // Auto-migrate gallery multi-photo album columns & faculty detail columns if missing on older DBs
    try {
        $g_cols = [];
        foreach ($pdo->query('PRAGMA table_info(gallery)')->fetchAll() as $col_row) {
            $g_cols[$col_row['name']] = true;
        }
        if (!isset($g_cols['event_date'])) {
            @$pdo->exec("ALTER TABLE gallery ADD COLUMN event_date TEXT DEFAULT ''");
        }
        if (!isset($g_cols['caption'])) {
            @$pdo->exec("ALTER TABLE gallery ADD COLUMN caption TEXT DEFAULT ''");
        }
        if (!isset($g_cols['photos'])) {
            @$pdo->exec("ALTER TABLE gallery ADD COLUMN photos TEXT DEFAULT '[]'");
        }
        $f_cols = [];
        foreach ($pdo->query('PRAGMA table_info(faculty)')->fetchAll() as $fcol_row) {
            $f_cols[$fcol_row['name']] = true;
        }
        foreach (['bio', 'address', 'iqac_url', 'interests', 'experience', 'education', 'publications', 'projects', 'other_info'] as $fcol) {
            if (!isset($f_cols[$fcol])) {
                @$pdo->exec("ALTER TABLE faculty ADD COLUMN {$fcol} TEXT DEFAULT ''");
            }
        }
        // Auto-migrate universal is_active visibility flag on all content tables
        $content_tables = [
            'faculty', 'technical_staff', 'research_guides', 'phd_awarded', 'phd_students',
            'mous', 'syllabi', 'approvals', 'recognitions', 'banners', 'news_items',
            'placement_stats', 'conference_presentations', 'cesst_personnel', 'cesst_projects',
            'cesst_events', 'courses', 'events', 'gallery', 'announcements', 'testimonials',
            'placement_brochures', 'placement_coordinators'
        ];
        foreach ($content_tables as $ctbl) {
            $t_cols = [];
            foreach ($pdo->query("PRAGMA table_info({$ctbl})")->fetchAll() as $tc_row) {
                $t_cols[$tc_row['name']] = true;
            }
            if (!empty($t_cols) && !isset($t_cols['is_active'])) {
                @$pdo->exec("ALTER TABLE {$ctbl} ADD COLUMN is_active INTEGER NOT NULL DEFAULT 1");
            }
        }
        // Auto-create optimal composite indexes for active + sorted queries
        $index_sqls = [
            'CREATE INDEX IF NOT EXISTS idx_faculty_active_sort ON faculty(is_active, sort_order ASC, id ASC)',
            'CREATE INDEX IF NOT EXISTS idx_staff_active_sort ON technical_staff(is_active, sort_order ASC, id ASC)',
            'CREATE INDEX IF NOT EXISTS idx_research_guides_active_sort ON research_guides(is_active, sort_order ASC, id ASC)',
            'CREATE INDEX IF NOT EXISTS idx_phd_awarded_active_sort ON phd_awarded(is_active, sort_order ASC, id ASC)',
            'CREATE INDEX IF NOT EXISTS idx_phd_students_active_sort ON phd_students(is_active, sort_order ASC, id ASC)',
            'CREATE INDEX IF NOT EXISTS idx_mous_active_sort ON mous(is_active, sort_order ASC, id ASC)',
            'CREATE INDEX IF NOT EXISTS idx_syllabi_active_sort ON syllabi(is_active, programme, sort_order ASC, id ASC)',
            'CREATE INDEX IF NOT EXISTS idx_approvals_active_sort ON approvals(is_active, sort_order ASC, id ASC)',
            'CREATE INDEX IF NOT EXISTS idx_recognitions_active_sort ON recognitions(is_active, sort_order ASC, id ASC)',
            'CREATE INDEX IF NOT EXISTS idx_banners_active_sort ON banners(is_active, sort_order ASC, id ASC)',
            'CREATE INDEX IF NOT EXISTS idx_news_items_active_sort ON news_items(is_active, sort_order ASC, id DESC)',
            'CREATE INDEX IF NOT EXISTS idx_placement_stats_active_sort ON placement_stats(is_active, programme, sort_order ASC, id ASC)',
            'CREATE INDEX IF NOT EXISTS idx_conf_pres_active_sort ON conference_presentations(is_active, programme, sort_order ASC, id ASC)',
            'CREATE INDEX IF NOT EXISTS idx_cesst_personnel_active_sort ON cesst_personnel(is_active, sort_order ASC, id ASC)',
            'CREATE INDEX IF NOT EXISTS idx_cesst_projects_active_sort ON cesst_projects(is_active, project_type, sort_order ASC, id ASC)',
            'CREATE INDEX IF NOT EXISTS idx_cesst_events_active_sort ON cesst_events(is_active, sort_order ASC, id DESC)',
            'CREATE INDEX IF NOT EXISTS idx_courses_active_sort ON courses(is_active, sort_order ASC, id ASC)',
            'CREATE INDEX IF NOT EXISTS idx_events_active_date ON events(is_active, event_date DESC, id DESC)',
            'CREATE INDEX IF NOT EXISTS idx_gallery_active_id ON gallery(is_active, id DESC)',
            'CREATE INDEX IF NOT EXISTS idx_testimonials_active_id ON testimonials(is_active, id ASC)',
            'CREATE INDEX IF NOT EXISTS idx_brochures_active_sort ON placement_brochures(is_active, sort_order ASC, id ASC)',
            'CREATE INDEX IF NOT EXISTS idx_coordinators_active_sort ON placement_coordinators(is_active, role_type, sort_order ASC, id ASC)',
        ];
        foreach ($index_sqls as $isql) {
            @$pdo->exec($isql);
        }
    } catch (Throwable $ignore) {}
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
        foreach (getallheaders() as $k => $v) {
            $headers[strtolower($k)] = $v;
        }
    }
    if (!empty($headers['x-admin-token'])) {
        return trim($headers['x-admin-token']);
    }
    if (!empty($_SERVER['HTTP_X_ADMIN_TOKEN'])) {
        return trim($_SERVER['HTTP_X_ADMIN_TOKEN']);
    }
    $auth = $headers['authorization'] ?? $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (stripos($auth, 'Bearer ') === 0) {
        return trim(substr($auth, 7));
    }
    return '';
}

function is_authenticated($sessions_file) {
    $token = get_bearer_token();
    if (!$token) return false;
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
        'db_writable' => is_writable($db_path) && is_writable(dirname($db_path)),
    ];
}

try {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($method === 'POST' && !empty($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'])) {
        $method = strtoupper($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']);
    }
    $route = $_GET['_route'] ?? '';
    if (!$route) {
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        if (preg_match('#/api/(.*)$#', $uri, $m)) {
            $route = '/api/' . $m[1];
        } else {
            $route = $uri;
        }
    }
    $route = parse_url($route, PHP_URL_PATH) ?: $route;
    $route = '/' . ltrim($route, '/');

    $raw_body = file_get_contents('php://input');
    $body = $raw_body ? (json_decode($raw_body, true) ?: []) : [];

    $pdo = get_db($DB_PATH);

    if ($method === 'GET' && $route === '/api/public-data') {
        $data = [
            'settings' => fetch_settings($pdo),
            'announcements' => fetch_table($pdo, 'SELECT * FROM announcements WHERE COALESCE(is_active, 1) = 1 ORDER BY id DESC'),
            'faculty' => fetch_table($pdo, 'SELECT * FROM faculty WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC'),
            'technical_staff' => fetch_table($pdo, 'SELECT * FROM technical_staff WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC'),
            'research_guides' => fetch_table($pdo, 'SELECT * FROM research_guides WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC'),
            'phd_awarded' => fetch_table($pdo, 'SELECT * FROM phd_awarded WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC'),
            'phd_students' => fetch_table($pdo, 'SELECT * FROM phd_students WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC'),
            'mous' => fetch_table($pdo, 'SELECT * FROM mous WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC'),
            'syllabi' => fetch_table($pdo, 'SELECT * FROM syllabi WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC'),
            'approvals' => fetch_table($pdo, 'SELECT * FROM approvals WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC'),
            'recognitions' => fetch_table($pdo, 'SELECT * FROM recognitions WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC'),
            'banners' => fetch_table($pdo, 'SELECT * FROM banners WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC'),
            'news_items' => fetch_table($pdo, 'SELECT * FROM news_items WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id DESC'),
            'placement_stats' => fetch_table($pdo, 'SELECT * FROM placement_stats WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC'),
            'conference_presentations' => fetch_table($pdo, 'SELECT * FROM conference_presentations WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC'),
            'cesst_personnel' => fetch_table($pdo, 'SELECT * FROM cesst_personnel WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC'),
            'cesst_projects' => fetch_table($pdo, 'SELECT * FROM cesst_projects WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC'),
            'cesst_events' => fetch_table($pdo, 'SELECT * FROM cesst_events WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id DESC'),
            'courses' => fetch_table($pdo, 'SELECT * FROM courses WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC'),
            'events' => fetch_table($pdo, 'SELECT * FROM events WHERE COALESCE(is_active, 1) = 1 ORDER BY event_date DESC, id DESC'),
            'gallery' => fetch_table($pdo, 'SELECT * FROM gallery WHERE COALESCE(is_active, 1) = 1 ORDER BY id DESC'),
            'testimonials' => fetch_table($pdo, 'SELECT * FROM testimonials WHERE COALESCE(is_active, 1) = 1 ORDER BY id ASC'),
            'placement_brochures' => fetch_table($pdo, 'SELECT * FROM placement_brochures WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC'),
            'placement_coordinators' => fetch_table($pdo, 'SELECT * FROM placement_coordinators WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC'),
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
        $allowed_exts = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'pdf'];
        $folder_map = [
            'gallery' => 'gallery_data/images',
            'faculty' => 'faculty_data/images',
            'technical_staff' => 'technical_staff_data/images',
            'research_guides' => 'uploads',
            'testimonials' => 'testimonials_data/images',
            'placement_brochures' => 'placement_data/brochures',
        ];
        $content_type = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));

        // Detect PHP post_max_size overflow (PHP empties $_POST and $_FILES silently when exceeded)
        $content_len = intval($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($content_len > 0 && empty($_FILES) && empty($_POST) && empty($body)) {
            $pmax = ini_get('post_max_size') ?: '8M';
            $umax = ini_get('upload_max_filesize') ?: '2M';
            send_json([
                'ok' => false,
                'error' => "Uploaded file is larger than the server PHP limit (upload_max_filesize={$umax}, post_max_size={$pmax}). Please ensure .user.ini is uploaded or increase PHP upload limits in cPanel/MultiPHP INI Editor."
            ], 413);
        }

        $filename = 'upload.jpg';
        $tab = '';
        $raw_bytes = null;
        $tmp_upload_path = null;

        if (!empty($_FILES['file'])) {
            $f = $_FILES['file'];
            $err_code = intval($f['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($err_code !== UPLOAD_ERR_OK) {
                $umax = ini_get('upload_max_filesize') ?: '2M';
                $pmax = ini_get('post_max_size') ?: '8M';
                if ($err_code === UPLOAD_ERR_INI_SIZE || $err_code === UPLOAD_ERR_FORM_SIZE) {
                    send_json(['ok' => false, 'error' => "File exceeds server PHP upload limit (upload_max_filesize={$umax}, post_max_size={$pmax}). Increase limits in .user.ini or cPanel MultiPHP INI Editor."], 413);
                }
                send_json(['ok' => false, 'error' => 'Upload failed with PHP error code ' . $err_code], 400);
            }
            $filename = basename((string)($f['name'] ?? 'upload.jpg'));
            $tab = (string)($_POST['tab'] ?? '');
            $tmp_upload_path = $f['tmp_name'];
            $file_size = intval($f['size'] ?? 0);
            if ($file_size <= 0 || $file_size > 32 * 1024 * 1024) {
                send_json(['ok' => false, 'error' => 'File is empty or exceeds 32 MB limit'], 400);
            }
        } else {
            $filename = basename((string)($body['filename'] ?? 'upload.jpg'));
            $tab = (string)($body['tab'] ?? '');
            $data_url = (string)($body['data'] ?? '');
            if (strpos($data_url, ',') !== false) {
                $data_url = explode(',', $data_url, 2)[1];
            }
            $raw_bytes = base64_decode($data_url);
            if (!$raw_bytes || strlen($raw_bytes) > 32 * 1024 * 1024) {
                send_json(['ok' => false, 'error' => 'File is empty or exceeds 32 MB limit'], 400);
            }
            $file_size = strlen($raw_bytes);
        }

        $safe_name = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename);
        $ext = strtolower(pathinfo($safe_name, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed_exts, true)) {
            send_json(['ok' => false, 'error' => 'File type not allowed. Only JPG, PNG, WEBP, GIF, and PDF files are permitted.'], 400);
        }
        $safe_name = time() . '_' . $safe_name;

        $rel_dir = ($ext === 'pdf') ? 'placement_data/brochures' : ($folder_map[$tab] ?? 'uploads');
        $target_dir = $BASE_DIR . '/' . $rel_dir;
        if (!is_dir($target_dir)) {
            @mkdir($target_dir, 0755, true);
        }
        $dest_path = $target_dir . '/' . $safe_name;
        if ($tmp_upload_path !== null) {
            if (!@move_uploaded_file($tmp_upload_path, $dest_path)) {
                send_json(['ok' => false, 'error' => 'Server folder "' . $rel_dir . '" is not writable. Please grant write permission (chmod 775) on the server.'], 500);
            }
        } else {
            if (@file_put_contents($dest_path, $raw_bytes) === false) {
                send_json(['ok' => false, 'error' => 'Server folder "' . $rel_dir . '" is not writable. Please grant write permission (chmod 775) on the server.'], 500);
            }
        }
        send_json(['ok' => true, 'path' => $rel_dir . '/' . $safe_name, 'size_kb' => round($file_size / 1024.0, 1)]);
    }

    // Firewall-safe POST toggle-active endpoint (enable/disable visibility on frontend without deleting)
    if ($method === 'POST' && $route === '/api/admin/toggle-active') {
        $table = (string)($body['table'] ?? '');
        $rec_id = intval($body['id'] ?? 0);
        $is_active = !empty($body['is_active']) ? 1 : 0;
        if (!isset($ALLOWED_TABLES[$table]) || $table === 'inquiries' || $rec_id <= 0) {
            send_json(['ok' => false, 'error' => 'Invalid table or record ID'], 400);
        }
        $stmt = $pdo->prepare("UPDATE {$table} SET is_active = ? WHERE id = ?");
        $stmt->execute([$is_active, $rec_id]);
        send_json(['ok' => true, 'id' => $rec_id, 'is_active' => $is_active]);
    }

    // Firewall-safe POST delete endpoint (avoids Apache/WAF blocking HTTP DELETE method)
    if ($method === 'POST' && $route === '/api/admin/delete') {
        $table = (string)($body['table'] ?? '');
        $rec_id = intval($body['id'] ?? 0);
        if (!isset($ALLOWED_TABLES[$table]) || $rec_id <= 0) {
            send_json(['ok' => false, 'error' => 'Invalid table or record ID'], 400);
        }
        $stmt = $pdo->prepare("DELETE FROM {$table} WHERE id = ?");
        $stmt->execute([$rec_id]);
        send_json(['ok' => true, 'deleted' => $stmt->rowCount()]);
    }

    if ($method === 'POST' && preg_match('#^/api/admin/([a-z_]+)$#', $route, $m)) {
        $table = $m[1];
        if (!isset($ALLOWED_TABLES[$table])) {
            send_json(['ok' => false, 'error' => 'Invalid table'], 400);
        }
        $cols = [];
        foreach ($ALLOWED_TABLES[$table] as $c) {
            if (array_key_exists($c, $body)) {
                $cols[] = $c;
            }
        }
        if (!empty($body['id'])) {
            if ($table === 'faculty' && (empty($body['profile_url']) || strpos((string)$body['profile_url'], 'shiptech.cusat.ac.in') !== false || strpos((string)$body['profile_url'], 'id=') !== false)) {
                $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string)($body['name'] ?? ''))), '-');
                $body['profile_url'] = $slug ? ('faculty-details.php?name=' . $slug) : ('faculty-details.php?id=' . $body['id']);
                if (!in_array('profile_url', $cols, true)) {
                    $cols[] = 'profile_url';
                }
            }
            $set_parts = array_map(function($c) { return "$c = ?"; }, $cols);
            $vals = array_map(function($c) use ($body) { return $body[$c]; }, $cols);
            $vals[] = $body['id'];
            $stmt = $pdo->prepare("UPDATE {$table} SET " . implode(', ', $set_parts) . " WHERE id = ?");
            $stmt->execute($vals);
        } else {
            $col_names = implode(', ', $cols);
            $placeholders = implode(', ', array_fill(0, count($cols), '?'));
            $vals = array_map(function($c) use ($body) { return $body[$c]; }, $cols);
            $stmt = $pdo->prepare("INSERT INTO {$table} ({$col_names}) VALUES ({$placeholders})");
            $stmt->execute($vals);
            $new_id = $pdo->lastInsertId();
            if ($table === 'faculty' && (empty($body['profile_url']) || strpos((string)$body['profile_url'], 'shiptech.cusat.ac.in') !== false || strpos((string)$body['profile_url'], 'id=') !== false)) {
                $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string)($body['name'] ?? ''))), '-');
                $new_url = $slug ? ('faculty-details.php?name=' . $slug) : ('faculty-details.php?id=' . $new_id);
                $u_stmt = $pdo->prepare('UPDATE faculty SET profile_url = ? WHERE id = ?');
                $u_stmt->execute([$new_url, $new_id]);
            }
        }
        send_json(['ok' => true]);
    }

    if ($method === 'DELETE' && preg_match('#^/api/admin/([a-z_]+)/(\d+)$#', $route, $m)) {
        $table = $m[1];
        $rec_id = intval($m[2]);
        if (!isset($ALLOWED_TABLES[$table])) {
            send_json(['ok' => false, 'error' => 'Invalid table'], 400);
        }
        $stmt = $pdo->prepare("DELETE FROM {$table} WHERE id = ?");
        $stmt->execute([$rec_id]);
        send_json(['ok' => true, 'deleted' => $stmt->rowCount()]);
    }

    send_json(['ok' => false, 'error' => 'Not found'], 404);
} catch (Throwable $e) {
    $msg = $e->getMessage();
    if (stripos($msg, 'readonly') !== false || stripos($msg, 'unable to open') !== false) {
        send_json([
            'ok' => false,
            'error' => 'Database is read-only on the server. Please set write permissions on database/ and database/shiptech.db (chmod 775 database && chmod 664 database/shiptech.db).'
        ], 500);
    }
    send_json(['ok' => false, 'error' => 'Server error: ' . $msg], 500);
}
