import base64
import hashlib
import hmac
import http.server
import json
import os
import re
import secrets
import socketserver
import sqlite3
import threading
import time
import urllib.parse

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
DB_PATH = os.path.join(BASE_DIR, "database", "shiptech.db")
UPLOAD_DIR = os.path.join(BASE_DIR, "img", "uploads")

ALLOWED_TABLES = {
    "faculty": [
        "name", "designation", "specialization", "email", "phone", "image",
        "profile_url", "facebook", "twitter", "linkedin", "sort_order",
        "bio", "address", "iqac_url", "interests", "experience",
        "education", "publications", "projects", "other_info", "is_active"
    ],
    "technical_staff": ["name", "designation", "email", "phone", "image", "sort_order", "is_active"],
    "research_guides": ["name", "designation", "research_areas", "image", "profile_url", "sort_order", "is_active"],
    "phd_awarded": ["name", "thesis_title", "supervisor", "year_of_award", "sort_order", "is_active"],
    "phd_students": ["name", "thesis_title", "supervisor", "year_of_registration", "sort_order", "is_active"],
    "mous": ["title", "year", "description", "image", "sort_order", "is_active"],
    "syllabi": ["programme", "title", "file_url", "sort_order", "is_active"],
    "approvals": ["title", "year_badge", "description", "file_url", "sort_order", "is_active"],
    "recognitions": ["name", "designation", "achievements", "sort_order", "is_active"],
    "banners": ["title", "subtitle", "image", "sort_order", "is_active"],
    "news_items": ["title", "news_date", "summary", "image", "file_url", "sort_order", "is_active"],
    "placement_stats": ["programme", "batch_title", "highlights", "image", "sort_order", "is_active"],
    "conference_presentations": ["programme", "title", "image", "sort_order", "is_active"],
    "cesst_personnel": ["name", "designation", "image", "sort_order", "is_active"],
    "cesst_projects": ["project_type", "title", "details", "sort_order", "is_active"],
    "cesst_events": ["title", "event_date", "image", "sort_order", "is_active"],
    "courses": ["title", "description", "duration", "image", "link", "sort_order", "is_active"],
    "events": ["title", "event_date", "description", "image", "link", "is_active"],
    "gallery": ["title", "category", "event_date", "caption", "image", "photos", "is_active"],
    "announcements": ["title", "link", "is_active"],
    "testimonials": ["name", "role", "content", "image", "is_active"],
    "placement_brochures": ["title", "file_path", "image", "sort_order", "is_active"],
    "placement_coordinators": ["name", "role_type", "email", "phone", "sort_order", "is_active"],
    "inquiries": ["type", "name", "email", "subject_or_batch", "category", "message"],
}

CONTENT_TABLES = [t for t in ALLOWED_TABLES if t != "inquiries"]

# In-memory cache for fast public reads (< 1ms response time)
_CACHE_LOCK = threading.Lock()
_PUBLIC_DATA_CACHE = None

# Active admin session tokens and rate-limiting tracker
_AUTH_LOCK = threading.Lock()
_ACTIVE_SESSIONS = {}  # token -> expiry_timestamp
_LOGIN_ATTEMPTS = {}   # ip -> [failure_timestamps]
_INQUIRY_ATTEMPTS = {} # ip -> [submission_timestamps]
SESSION_TTL_SECONDS = 8 * 3600  # 8 hours
MAX_LOGIN_ATTEMPTS = 5
LOCKOUT_WINDOW_SECONDS = 300  # 5 minutes
MAX_INQUIRIES_PER_WINDOW = 10
INQUIRY_WINDOW_SECONDS = 300  # 5 minutes
MAX_JSON_PAYLOAD_BYTES = 35 * 1024 * 1024  # 35 MB max JSON request body (covers 25 MB base64 PDF upload)
ALLOWED_UPLOAD_EXTS = {".jpg", ".jpeg", ".png", ".webp", ".gif", ".pdf"}
PBKDF2_ITERATIONS = 200000


def hash_password(password: str, salt: str = None) -> str:
    if not salt:
        salt = secrets.token_hex(16)
    dk = hashlib.pbkdf2_hmac("sha256", password.encode("utf-8"), salt.encode("utf-8"), PBKDF2_ITERATIONS)
    return f"pbkdf2_sha256${PBKDF2_ITERATIONS}${salt}${dk.hex()}"


def verify_password(password: str, stored_hash: str) -> bool:
    if not stored_hash:
        return False
    if stored_hash.startswith("pbkdf2_sha256$"):
        parts = stored_hash.split("$")
        if len(parts) != 4:
            return False
        _, iters_str, salt, expected_hex = parts
        try:
            iters = int(iters_str)
        except ValueError:
            return False
        dk = hashlib.pbkdf2_hmac("sha256", password.encode("utf-8"), salt.encode("utf-8"), iters)
        return hmac.compare_digest(dk.hex(), expected_hex)
    # Legacy SHA-256 fallback (constant-time comparison)
    legacy_hex = hashlib.sha256(password.encode("utf-8")).hexdigest()
    return hmac.compare_digest(legacy_hex, stored_hash)


def invalidate_cache():
    global _PUBLIC_DATA_CACHE
    with _CACHE_LOCK:
        _PUBLIC_DATA_CACHE = None


def get_db():
    conn = sqlite3.connect(DB_PATH, timeout=10.0)
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA journal_mode = WAL;")
    conn.execute("PRAGMA synchronous = NORMAL;")
    conn.execute("PRAGMA foreign_keys = ON;")
    conn.execute("PRAGMA temp_store = MEMORY;")
    conn.execute("PRAGMA cache_size = -20000;")
    return conn


def ensure_gallery_columns():
    conn = get_db()
    try:
        cols = {r["name"] for r in conn.execute("PRAGMA table_info(gallery)").fetchall()}
        changed = False
        if "event_date" not in cols:
            conn.execute("ALTER TABLE gallery ADD COLUMN event_date TEXT DEFAULT ''")
            changed = True
        if "caption" not in cols:
            conn.execute("ALTER TABLE gallery ADD COLUMN caption TEXT DEFAULT ''")
            changed = True
        if "photos" not in cols:
            conn.execute("ALTER TABLE gallery ADD COLUMN photos TEXT DEFAULT '[]'")
            changed = True
        # Ensure universal is_active visibility flag on every content table
        for tbl in CONTENT_TABLES:
            t_cols = {r[1] for r in conn.execute(f"PRAGMA table_info({tbl})").fetchall()}
            if t_cols and "is_active" not in t_cols:
                conn.execute(f"ALTER TABLE {tbl} ADD COLUMN is_active INTEGER NOT NULL DEFAULT 1")
                changed = True
        # Ensure optimal composite indexes for active + sorted public reads
        index_sqls = [
            "CREATE INDEX IF NOT EXISTS idx_faculty_active_sort ON faculty(is_active, sort_order ASC, id ASC)",
            "CREATE INDEX IF NOT EXISTS idx_staff_active_sort ON technical_staff(is_active, sort_order ASC, id ASC)",
            "CREATE INDEX IF NOT EXISTS idx_research_guides_active_sort ON research_guides(is_active, sort_order ASC, id ASC)",
            "CREATE INDEX IF NOT EXISTS idx_phd_awarded_active_sort ON phd_awarded(is_active, sort_order ASC, id ASC)",
            "CREATE INDEX IF NOT EXISTS idx_phd_students_active_sort ON phd_students(is_active, sort_order ASC, id ASC)",
            "CREATE INDEX IF NOT EXISTS idx_mous_active_sort ON mous(is_active, sort_order ASC, id ASC)",
            "CREATE INDEX IF NOT EXISTS idx_syllabi_active_sort ON syllabi(is_active, programme, sort_order ASC, id ASC)",
            "CREATE INDEX IF NOT EXISTS idx_approvals_active_sort ON approvals(is_active, sort_order ASC, id ASC)",
            "CREATE INDEX IF NOT EXISTS idx_recognitions_active_sort ON recognitions(is_active, sort_order ASC, id ASC)",
            "CREATE INDEX IF NOT EXISTS idx_banners_active_sort ON banners(is_active, sort_order ASC, id ASC)",
            "CREATE INDEX IF NOT EXISTS idx_news_items_active_sort ON news_items(is_active, sort_order ASC, id DESC)",
            "CREATE INDEX IF NOT EXISTS idx_placement_stats_active_sort ON placement_stats(is_active, programme, sort_order ASC, id ASC)",
            "CREATE INDEX IF NOT EXISTS idx_conf_pres_active_sort ON conference_presentations(is_active, programme, sort_order ASC, id ASC)",
            "CREATE INDEX IF NOT EXISTS idx_cesst_personnel_active_sort ON cesst_personnel(is_active, sort_order ASC, id ASC)",
            "CREATE INDEX IF NOT EXISTS idx_cesst_projects_active_sort ON cesst_projects(is_active, project_type, sort_order ASC, id ASC)",
            "CREATE INDEX IF NOT EXISTS idx_cesst_events_active_sort ON cesst_events(is_active, sort_order ASC, id DESC)",
            "CREATE INDEX IF NOT EXISTS idx_courses_active_sort ON courses(is_active, sort_order ASC, id ASC)",
            "CREATE INDEX IF NOT EXISTS idx_events_active_date ON events(is_active, event_date DESC, id DESC)",
            "CREATE INDEX IF NOT EXISTS idx_gallery_active_id ON gallery(is_active, id DESC)",
            "CREATE INDEX IF NOT EXISTS idx_testimonials_active_id ON testimonials(is_active, id ASC)",
            "CREATE INDEX IF NOT EXISTS idx_brochures_active_sort ON placement_brochures(is_active, sort_order ASC, id ASC)",
            "CREATE INDEX IF NOT EXISTS idx_coordinators_active_sort ON placement_coordinators(is_active, role_type, sort_order ASC, id ASC)",
        ]
        for sql in index_sqls:
            conn.execute(sql)
        if changed:
            conn.execute("PRAGMA analyze;")
        conn.commit()
    finally:
        conn.close()


def fetch_table(conn, query, params=()):
    cur = conn.execute(query, params)
    return [dict(r) for r in cur.fetchall()]


def fetch_settings(conn):
    cur = conn.execute("SELECT key, value FROM settings")
    return {r["key"]: r["value"] for r in cur.fetchall()}


def get_public_data_payload():
    global _PUBLIC_DATA_CACHE
    with _CACHE_LOCK:
        if _PUBLIC_DATA_CACHE is not None:
            return _PUBLIC_DATA_CACHE

    conn = get_db()
    try:
        data = {
            "settings": fetch_settings(conn),
            "announcements": fetch_table(conn, "SELECT * FROM announcements WHERE COALESCE(is_active, 1) = 1 ORDER BY id DESC"),
            "faculty": fetch_table(conn, "SELECT * FROM faculty WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC"),
            "technical_staff": fetch_table(conn, "SELECT * FROM technical_staff WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC"),
            "research_guides": fetch_table(conn, "SELECT * FROM research_guides WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC"),
            "phd_awarded": fetch_table(conn, "SELECT * FROM phd_awarded WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC"),
            "phd_students": fetch_table(conn, "SELECT * FROM phd_students WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC"),
            "mous": fetch_table(conn, "SELECT * FROM mous WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC"),
            "syllabi": fetch_table(conn, "SELECT * FROM syllabi WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC"),
            "approvals": fetch_table(conn, "SELECT * FROM approvals WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC"),
            "recognitions": fetch_table(conn, "SELECT * FROM recognitions WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC"),
            "banners": fetch_table(conn, "SELECT * FROM banners WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC"),
            "news_items": fetch_table(conn, "SELECT * FROM news_items WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id DESC"),
            "placement_stats": fetch_table(conn, "SELECT * FROM placement_stats WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC"),
            "conference_presentations": fetch_table(conn, "SELECT * FROM conference_presentations WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC"),
            "cesst_personnel": fetch_table(conn, "SELECT * FROM cesst_personnel WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC"),
            "cesst_projects": fetch_table(conn, "SELECT * FROM cesst_projects WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC"),
            "cesst_events": fetch_table(conn, "SELECT * FROM cesst_events WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id DESC"),
            "courses": fetch_table(conn, "SELECT * FROM courses WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC"),
            "events": fetch_table(conn, "SELECT * FROM events WHERE COALESCE(is_active, 1) = 1 ORDER BY event_date DESC, id DESC"),
            "gallery": fetch_table(conn, "SELECT * FROM gallery WHERE COALESCE(is_active, 1) = 1 ORDER BY id DESC"),
            "testimonials": fetch_table(conn, "SELECT * FROM testimonials WHERE COALESCE(is_active, 1) = 1 ORDER BY id ASC"),
            "placement_brochures": fetch_table(conn, "SELECT * FROM placement_brochures WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC"),
            "placement_coordinators": fetch_table(conn, "SELECT * FROM placement_coordinators WHERE COALESCE(is_active, 1) = 1 ORDER BY sort_order ASC, id ASC"),
        }
        payload = json.dumps(data).encode("utf-8")
        with _CACHE_LOCK:
            _PUBLIC_DATA_CACHE = payload
        return payload
    finally:
        conn.close()


def fetch_db_meta(conn):
    indexes = fetch_table(
        conn,
        "SELECT name, tbl_name FROM sqlite_master WHERE type='index' AND name NOT LIKE 'sqlite_%' ORDER BY tbl_name, name",
    )
    journal_mode = conn.execute("PRAGMA journal_mode;").fetchone()[0]
    size_bytes = os.path.getsize(DB_PATH) if os.path.isfile(DB_PATH) else 0
    return {
        "journal_mode": journal_mode.upper(),
        "size_kb": round(size_bytes / 1024.0, 1),
        "index_count": len(indexes),
        "indexes": indexes,
    }


import socket

class ThreadedHTTPServer(socketserver.ThreadingMixIn, socketserver.TCPServer):
    allow_reuse_address = True
    daemon_threads = True
    address_family = socket.AF_INET6

    def server_bind(self):
        self.socket.setsockopt(socket.IPPROTO_IPV6, socket.IPV6_V6ONLY, 0)
        super().server_bind()


class ShiptechServerHandler(http.server.SimpleHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, format, *args):
        # Suppress noisy per-asset console logging for faster I/O
        pass

    def end_headers(self):
        path = urllib.parse.urlparse(self.path).path
        self.send_header("X-Content-Type-Options", "nosniff")
        self.send_header("X-Frame-Options", "SAMEORIGIN")
        self.send_header("Referrer-Policy", "strict-origin-when-cross-origin")
        self.send_header("Permissions-Policy", "geolocation=(), microphone=(), camera=()")
        self.send_header("X-XSS-Protection", "1; mode=block")
        if any(path.endswith(ext) for ext in (".jpg", ".jpeg", ".png", ".webp", ".gif", ".ico", ".woff", ".woff2", ".ttf", ".min.css", ".min.js")):
            self.send_header("Cache-Control", "public, max-age=86400")
        super().end_headers()

    def list_directory(self, path):
        # Disable directory listing to prevent file enumeration
        self.send_error(403, "Directory listing is forbidden")
        return None

    def send_json_bytes(self, body, status=200):
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(body)

    def send_json(self, data, status=200):
        self.send_json_bytes(json.dumps(data).encode("utf-8"), status=status)

    def is_admin_authenticated(self):
        token = (self.headers.get("X-Admin-Token") or "").strip()
        if not token:
            auth_header = self.headers.get("Authorization", "")
            if auth_header.startswith("Bearer "):
                token = auth_header[7:].strip()
        if not token:
            return False
        now = time.time()
        with _AUTH_LOCK:
            exp = _ACTIVE_SESSIONS.get(token)
            if not exp:
                return False
            if now > exp:
                _ACTIVE_SESSIONS.pop(token, None)
                return False
            # Sliding expiration
            _ACTIVE_SESSIONS[token] = now + SESSION_TTL_SECONDS
            return True

    def read_json(self, max_bytes=MAX_JSON_PAYLOAD_BYTES):
        try:
            length = int(self.headers.get("Content-Length", 0))
        except ValueError:
            return {}
        if length <= 0:
            return {}
        if length > max_bytes:
            raise ValueError("Payload too large")
        raw = self.rfile.read(length)
        return json.loads(raw.decode("utf-8"))

    def is_blocked_path(self, raw_path: str) -> bool:
        norm = urllib.parse.unquote(raw_path or "").replace("\\", "/")
        parts = [p for p in norm.split("/") if p]
        if not parts:
            return False
        # Block hidden dot-files (.git, .htaccess, .user.ini, .env, etc.)
        for p in parts:
            if p.startswith("."):
                return True
        first = parts[0].lower()
        # Block direct access to database folder, server scripts, and deployment configs
        if first in ("database", "partials", "server.py", "dockerfile", "render.yaml", "requirements.txt"):
            return True
        if norm.lower().endswith((".db", ".db-wal", ".db-shm", ".sql", ".py", ".ini", ".yaml", ".yml")):
            return True
        return False

    def do_GET(self):
        parsed = urllib.parse.urlparse(self.path)
        path = parsed.path

        if not path.startswith("/api/") and self.is_blocked_path(path):
            self.send_error(403, "Access denied")
            return

        if path == "/api/public-data":
            self.send_json_bytes(get_public_data_payload())
            return

        if path == "/api/admin/all":
            if not self.is_admin_authenticated():
                self.send_json({"ok": False, "error": "Unauthorized. Please sign in."}, status=401)
                return
            conn = get_db()
            try:
                data = {
                    "settings": fetch_settings(conn),
                    "announcements": fetch_table(conn, "SELECT * FROM announcements ORDER BY id DESC"),
                    "faculty": fetch_table(conn, "SELECT * FROM faculty ORDER BY sort_order ASC, id ASC"),
                    "technical_staff": fetch_table(conn, "SELECT * FROM technical_staff ORDER BY sort_order ASC, id ASC"),
                    "research_guides": fetch_table(conn, "SELECT * FROM research_guides ORDER BY sort_order ASC, id ASC"),
                    "phd_awarded": fetch_table(conn, "SELECT * FROM phd_awarded ORDER BY sort_order ASC, id ASC"),
                    "phd_students": fetch_table(conn, "SELECT * FROM phd_students ORDER BY sort_order ASC, id ASC"),
                    "mous": fetch_table(conn, "SELECT * FROM mous ORDER BY sort_order ASC, id ASC"),
                    "syllabi": fetch_table(conn, "SELECT * FROM syllabi ORDER BY sort_order ASC, id ASC"),
                    "approvals": fetch_table(conn, "SELECT * FROM approvals ORDER BY sort_order ASC, id ASC"),
                    "recognitions": fetch_table(conn, "SELECT * FROM recognitions ORDER BY sort_order ASC, id ASC"),
                    "banners": fetch_table(conn, "SELECT * FROM banners ORDER BY sort_order ASC, id ASC"),
                    "news_items": fetch_table(conn, "SELECT * FROM news_items ORDER BY sort_order ASC, id DESC"),
                    "placement_stats": fetch_table(conn, "SELECT * FROM placement_stats ORDER BY sort_order ASC, id ASC"),
                    "conference_presentations": fetch_table(conn, "SELECT * FROM conference_presentations ORDER BY sort_order ASC, id ASC"),
                    "cesst_personnel": fetch_table(conn, "SELECT * FROM cesst_personnel ORDER BY sort_order ASC, id ASC"),
                    "cesst_projects": fetch_table(conn, "SELECT * FROM cesst_projects ORDER BY sort_order ASC, id ASC"),
                    "cesst_events": fetch_table(conn, "SELECT * FROM cesst_events ORDER BY sort_order ASC, id DESC"),
                    "courses": fetch_table(conn, "SELECT * FROM courses ORDER BY sort_order ASC, id ASC"),
                    "events": fetch_table(conn, "SELECT * FROM events ORDER BY event_date DESC, id DESC"),
                    "gallery": fetch_table(conn, "SELECT * FROM gallery ORDER BY id DESC"),
                    "testimonials": fetch_table(conn, "SELECT * FROM testimonials ORDER BY id ASC"),
                    "placement_brochures": fetch_table(conn, "SELECT * FROM placement_brochures ORDER BY sort_order ASC, id ASC"),
                    "placement_coordinators": fetch_table(conn, "SELECT * FROM placement_coordinators ORDER BY sort_order ASC, id ASC"),
                    "inquiries": fetch_table(conn, "SELECT * FROM inquiries ORDER BY created_at DESC, id DESC"),
                    "db_meta": fetch_db_meta(conn),
                }
                self.send_json(data)
            finally:
                conn.close()
            return

        if path in ("/shipadmin", "/shipadmin/", "/shipadmin/index.php", "/shipadmin/index.html"):
            admin_file = os.path.join(BASE_DIR, "shipadmin", "index.html")
            if os.path.isfile(admin_file):
                with open(admin_file, "rb") as f:
                    data = f.read()
                self.send_response(200)
                self.send_header("Content-Type", "text/html; charset=utf-8")
                self.send_header("Content-Length", str(len(data)))
                self.send_header("Cache-Control", "no-cache")
                self.end_headers()
                self.wfile.write(data)
                return

        FACULTY_SLUGS = {
            "dr-a-mathiazhagan", "dr-satheesh-babu-pk", "dr-d-d-ebenezer",
            "dr-rajesh-p-nair", "dr-manoj-t-issac", "dr-favas-t-k",
            "akram-p-a", "dr-aravind-kr", "dr-beena-mary-john",
            "dr-haseena-k-a", "dr-k-sivaprasad"
        }
        slug_candidate = re.sub(r"\.(php|html)$", "", path.lstrip("/"), flags=re.I).lower()
        if slug_candidate in FACULTY_SLUGS:
            path = "/faculty-details.php"
        elif path in ("/", "/index.html"):
            path = "/index.php"
        elif path.endswith(".html") and not path.startswith("/shipadmin"):
            php_candidate = os.path.join(BASE_DIR, path.lstrip("/")[:-5] + ".php")
            if os.path.isfile(php_candidate):
                path = path[:-5] + ".php"

        filepath = os.path.join(BASE_DIR, path.lstrip("/"))
        if filepath.endswith(".php") and os.path.isfile(filepath):
            with open(filepath, "r", encoding="utf-8", errors="replace") as f:
                content = f.read()

            def repl(m):
                inc = os.path.join(BASE_DIR, m.group(1))
                if os.path.isfile(inc):
                    with open(inc, "r", encoding="utf-8", errors="replace") as inf:
                        return inf.read()
                return ""

            for _ in range(3):
                content = re.sub(r"<\?php\s+include\(\x27([^\x27]+)\x27\)\s*;?\s*\?>", repl, content)
            # Inject preloaded public data inline so pages render with zero extra API round-trip
            # Escape '</' as '<\/' to prevent script-tag breakout XSS
            public_json = get_public_data_payload().decode("utf-8").replace("</", "<\\/")
            inline_script = f"<script>window.__SHIPTECH_DATA__ = {public_json};</script>\n"
            content = re.sub(r"(<script\s+src=\"js/site-data\.js[^\"]*\"\s*></script>)", lambda m: inline_script + m.group(1), content, count=1)

            data = content.encode("utf-8")
            self.send_response(200)
            self.send_header("Content-Type", "text/html; charset=utf-8")
            self.send_header("Content-Length", str(len(data)))
            self.send_header("Cache-Control", "no-cache")
            self.end_headers()
            self.wfile.write(data)
            return

        super().do_GET()

    def do_POST(self):
        parsed = urllib.parse.urlparse(self.path)
        path = parsed.path

        if path == "/api/login":
            client_ip = self.client_address[0] if self.client_address else "unknown"
            now = time.time()
            with _AUTH_LOCK:
                attempts = [t for t in _LOGIN_ATTEMPTS.get(client_ip, []) if now - t < LOCKOUT_WINDOW_SECONDS]
                _LOGIN_ATTEMPTS[client_ip] = attempts
                if len(attempts) >= MAX_LOGIN_ATTEMPTS:
                    self.send_json({"ok": False, "error": "Too many failed sign-in attempts. Please wait 5 minutes before trying again."}, status=429)
                    return

            try:
                body = self.read_json(max_bytes=16384)
            except Exception:
                self.send_json({"ok": False, "error": "Invalid request payload"}, status=400)
                return
            username = str(body.get("username", "")).strip()
            password = str(body.get("password", ""))
            conn = get_db()
            try:
                cur = conn.execute(
                    "SELECT id, username, password_hash FROM admins WHERE username = ?",
                    (username,),
                )
                row = cur.fetchone()
                if row and verify_password(password, row["password_hash"]):
                    # Automatically upgrade legacy SHA-256 hash to salted PBKDF2-HMAC-SHA256
                    if not str(row["password_hash"]).startswith("pbkdf2_sha256$"):
                        upgraded_hash = hash_password(password)
                        conn.execute("UPDATE admins SET password_hash = ? WHERE id = ?", (upgraded_hash, row["id"]))
                        conn.commit()
                    token = secrets.token_hex(32)
                    with _AUTH_LOCK:
                        _LOGIN_ATTEMPTS.pop(client_ip, None)
                        _ACTIVE_SESSIONS[token] = now + SESSION_TTL_SECONDS
                    self.send_json({"ok": True, "token": token, "username": row["username"]})
                else:
                    with _AUTH_LOCK:
                        _LOGIN_ATTEMPTS.setdefault(client_ip, []).append(now)
                    self.send_json({"ok": False, "error": "Invalid username or password"}, status=401)
            finally:
                conn.close()
            return

        if path == "/api/logout":
            auth_header = self.headers.get("Authorization", "")
            if auth_header.startswith("Bearer "):
                token = auth_header[7:].strip()
                with _AUTH_LOCK:
                    _ACTIVE_SESSIONS.pop(token, None)
            self.send_json({"ok": True})
            return

        if path.startswith("/api/admin/"):
            if not self.is_admin_authenticated():
                self.send_json({"ok": False, "error": "Unauthorized session. Please sign in again."}, status=401)
                return

        if path == "/api/admin/change-password":
            try:
                body = self.read_json(max_bytes=16384)
            except Exception:
                self.send_json({"ok": False, "error": "Invalid request payload"}, status=400)
                return
            username = str(body.get("username", "admin@ship")).strip()
            current_password = str(body.get("current_password", ""))
            new_password = str(body.get("new_password", ""))
            if not new_password or len(new_password) < 8:
                self.send_json({"ok": False, "error": "New password must be at least 8 characters"}, status=400)
                return
            conn = get_db()
            try:
                cur = conn.execute(
                    "SELECT id, password_hash FROM admins WHERE username = ?",
                    (username,),
                )
                row = cur.fetchone()
                if not row or not verify_password(current_password, row["password_hash"]):
                    self.send_json({"ok": False, "error": "Current password is incorrect"}, status=400)
                    return
                new_hash = hash_password(new_password)
                conn.execute(
                    "UPDATE admins SET password_hash = ? WHERE id = ?",
                    (new_hash, row["id"]),
                )
                conn.commit()
                self.send_json({"ok": True})
            finally:
                conn.close()
            return

        if path == "/api/admin/optimize":
            conn = get_db()
            try:
                conn.execute("PRAGMA analyze;")
                conn.execute("PRAGMA optimize;")
                conn.commit()
                invalidate_cache()
                self.send_json({"ok": True, "db_meta": fetch_db_meta(conn)})
            finally:
                conn.close()
            return

        if path == "/api/inquiries":
            client_ip = self.client_address[0] if self.client_address else "unknown"
            now = time.time()
            with _AUTH_LOCK:
                subs = [t for t in _INQUIRY_ATTEMPTS.get(client_ip, []) if now - t < INQUIRY_WINDOW_SECONDS]
                if len(subs) >= MAX_INQUIRIES_PER_WINDOW:
                    self.send_json({"ok": False, "error": "Too many messages submitted recently. Please try again in a few minutes."}, status=429)
                    return
                subs.append(now)
                _INQUIRY_ATTEMPTS[client_ip] = subs

            try:
                body = self.read_json(max_bytes=32768)
            except Exception:
                self.send_json({"ok": False, "error": "Invalid inquiry payload"}, status=400)
                return

            inq_type = str(body.get("type", "contact")).strip()[:32]
            name = str(body.get("name", "")).strip()[:120]
            email = str(body.get("email", "")).strip()[:150]
            subject_or_batch = str(body.get("subject_or_batch", "")).strip()[:200]
            category = str(body.get("category", "")).strip()[:100]
            message = str(body.get("message", "")).strip()[:4000]
            if not name or not email or not message:
                self.send_json({"ok": False, "error": "Name, email, and message are required"}, status=400)
                return

            conn = get_db()
            try:
                conn.execute(
                    """INSERT INTO inquiries (type, name, email, subject_or_batch, category, message)
                       VALUES (?, ?, ?, ?, ?, ?)""",
                    (inq_type, name, email, subject_or_batch, category, message),
                )
                conn.commit()
                self.send_json({"ok": True})
            finally:
                conn.close()
            return

        if path == "/api/admin/settings":
            try:
                body = self.read_json(max_bytes=262144)
            except Exception:
                self.send_json({"ok": False, "error": "Invalid settings payload"}, status=400)
                return
            conn = get_db()
            try:
                for k, v in body.items():
                    conn.execute(
                        "INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value",
                        (str(k)[:100], str(v)),
                    )
                conn.commit()
                invalidate_cache()
                self.send_json({"ok": True})
            finally:
                conn.close()
            return

        if path == "/api/admin/upload":
            ct_header = self.headers.get("Content-Type", "")
            filename = "upload.jpg"
            tab = ""
            raw_bytes = b""
            max_bytes = 32 * 1024 * 1024  # 32 MB max (supports large placement brochures)

            if "multipart/form-data" in ct_header.lower():
                content_len = int(self.headers.get("Content-Length", "0") or 0)
                if content_len <= 0 or content_len > max_bytes + 1024 * 1024:
                    self.send_json({"ok": False, "error": "Upload payload is empty or exceeds 32 MB limit"}, status=413)
                    return
                raw_post = self.rfile.read(content_len)
                from email.parser import BytesParser
                from email.policy import default as email_policy
                header_bytes = f"Content-Type: {ct_header}\r\nMIME-Version: 1.0\r\n\r\n".encode("utf-8")
                msg = BytesParser(policy=email_policy).parsebytes(header_bytes + raw_post)
                if msg.is_multipart():
                    for part in msg.iter_parts():
                        disp_name = part.get_param("name", header="content-disposition")
                        if disp_name == "tab":
                            tab = str(part.get_content()).strip()
                        elif disp_name == "file":
                            filename = os.path.basename(str(part.get_filename() or "upload.jpg"))
                            raw_bytes = part.get_payload(decode=True) or b""
            else:
                try:
                    body = self.read_json(max_bytes=MAX_JSON_PAYLOAD_BYTES)
                except ValueError:
                    self.send_json({"ok": False, "error": "Upload payload exceeds maximum size limit"}, status=413)
                    return
                except Exception:
                    self.send_json({"ok": False, "error": "Invalid upload payload"}, status=400)
                    return
                filename = os.path.basename(str(body.get("filename", "upload.jpg")))
                tab = str(body.get("tab", ""))
                data_url = str(body.get("data", ""))
                if "," in data_url:
                    data_url = data_url.split(",", 1)[1]
                try:
                    raw_bytes = base64.b64decode(data_url, validate=False)
                except Exception:
                    self.send_json({"ok": False, "error": "Invalid base64 file data"}, status=400)
                    return

            safe_name = re.sub(r"[^a-zA-Z0-9._-]", "_", filename)
            _, ext = os.path.splitext(safe_name)
            ext = ext.lower()
            if ext not in ALLOWED_UPLOAD_EXTS:
                self.send_json({"ok": False, "error": f"File type '{ext or 'unknown'}' is not allowed. Only JPG, PNG, WEBP, GIF, and PDF files are permitted."}, status=400)
                return
            safe_name = f"{int(time.time())}_{safe_name}"
            if len(raw_bytes) > max_bytes or len(raw_bytes) < 8:
                self.send_json({"ok": False, "error": "File is empty or exceeds maximum allowed size of 32 MB"}, status=400)
                return

            # Validate magic bytes (file signature) against extension to prevent spoofed executables/HTML
            is_valid_magic = False
            if ext == ".pdf":
                is_valid_magic = raw_bytes.startswith(b"%PDF-")
            elif ext in (".jpg", ".jpeg"):
                is_valid_magic = raw_bytes.startswith(b"\xff\xd8\xff")
            elif ext == ".png":
                is_valid_magic = raw_bytes.startswith(b"\x89PNG\r\n\x1a\n")
            elif ext == ".gif":
                is_valid_magic = raw_bytes.startswith((b"GIF87a", b"GIF89a"))
            elif ext == ".webp":
                is_valid_magic = raw_bytes[:4] == b"RIFF" and raw_bytes[8:12] == b"WEBP"

            if not is_valid_magic:
                self.send_json({"ok": False, "error": "File content does not match its extension signature."}, status=400)
                return

            folder_map = {
                "gallery": "gallery_data/images",
                "faculty": "faculty_data/images",
                "technical_staff": "technical_staff_data/images",
                "research_guides": "uploads",
                "testimonials": "testimonials_data/images",
                "placement_brochures": "placement_data/brochures",
            }
            if ext == ".pdf":
                rel_dir = "placement_data/brochures"
            else:
                rel_dir = folder_map.get(tab, "uploads")
            target_dir = os.path.join(BASE_DIR, rel_dir)
            os.makedirs(target_dir, exist_ok=True)
            out_path = os.path.join(target_dir, safe_name)
            with open(out_path, "wb") as f:
                f.write(raw_bytes)
            self.send_json({"ok": True, "path": f"{rel_dir}/{safe_name}", "size_kb": round(len(raw_bytes) / 1024.0, 1)})
            return

        if path == "/api/admin/toggle-active":
            try:
                body = self.read_json(max_bytes=4096)
            except Exception:
                self.send_json({"ok": False, "error": "Invalid toggle payload"}, status=400)
                return
            table = str(body.get("table", ""))
            try:
                rec_id = int(body.get("id", 0))
            except (TypeError, ValueError):
                rec_id = 0
            is_active = 1 if body.get("is_active") else 0
            if table not in ALLOWED_TABLES or table == "inquiries" or rec_id <= 0:
                self.send_json({"ok": False, "error": "Invalid table or record ID"}, status=400)
                return
            conn = get_db()
            try:
                conn.execute(f"UPDATE {table} SET is_active = ? WHERE id = ?", (is_active, rec_id))
                conn.commit()
                invalidate_cache()
                self.send_json({"ok": True, "id": rec_id, "is_active": is_active})
            finally:
                conn.close()
            return

        if path == "/api/admin/delete":
            try:
                body = self.read_json(max_bytes=4096)
            except Exception:
                self.send_json({"ok": False, "error": "Invalid delete payload"}, status=400)
                return
            table = str(body.get("table", ""))
            try:
                rec_id = int(body.get("id", 0))
            except (TypeError, ValueError):
                rec_id = 0
            if table not in ALLOWED_TABLES or rec_id <= 0:
                self.send_json({"ok": False, "error": "Invalid table or record ID"}, status=400)
                return
            conn = get_db()
            try:
                cur = conn.execute(f"DELETE FROM {table} WHERE id = ?", (rec_id,))
                conn.commit()
                invalidate_cache()
                self.send_json({"ok": True, "deleted": cur.rowcount})
            finally:
                conn.close()
            return

        m = re.match(r"^/api/admin/([a-z_]+)$", path)
        if m:
            table = m.group(1)
            if table not in ALLOWED_TABLES:
                self.send_json({"error": "Invalid table"}, status=400)
                return
            body = self.read_json()
            cols = [c for c in ALLOWED_TABLES[table] if c in body]
            conn = get_db()
            try:
                if body.get("id"):
                    if table == "faculty" and (not body.get("profile_url") or "shiptech.cusat.ac.in" in str(body.get("profile_url", "")) or "id=" in str(body.get("profile_url", ""))):
                        slug = re.sub(r"[^a-z0-9]+", "-", str(body.get("name", "")).lower()).strip("-")
                        body["profile_url"] = f"faculty-details.php?name={slug}" if slug else f"faculty-details.php?id={body['id']}"
                        if "profile_url" not in cols:
                            cols.append("profile_url")
                    set_clause = ", ".join([f"{c} = ?" for c in cols])
                    vals = [body[c] for c in cols] + [body["id"]]
                    conn.execute(f"UPDATE {table} SET {set_clause} WHERE id = ?", vals)
                else:
                    col_names = ", ".join(cols)
                    placeholders = ", ".join(["?" for _ in cols])
                    vals = [body[c] for c in cols]
                    cur = conn.execute(f"INSERT INTO {table} ({col_names}) VALUES ({placeholders})", vals)
                    if table == "faculty" and (not body.get("profile_url") or "shiptech.cusat.ac.in" in str(body.get("profile_url", "")) or "id=" in str(body.get("profile_url", ""))):
                        slug = re.sub(r"[^a-z0-9]+", "-", str(body.get("name", "")).lower()).strip("-")
                        new_url = f"faculty-details.php?name={slug}" if slug else f"faculty-details.php?id={cur.lastrowid}"
                        conn.execute("UPDATE faculty SET profile_url = ? WHERE id = ?", (new_url, cur.lastrowid))
                conn.commit()
                invalidate_cache()
                self.send_json({"ok": True})
            finally:
                conn.close()
            return

        self.send_json({"error": "Not found"}, status=404)

    def do_DELETE(self):
        parsed = urllib.parse.urlparse(self.path)
        m = re.match(r"^/api/admin/([a-z_]+)/(\d+)$", parsed.path)
        if m:
            if not self.is_admin_authenticated():
                self.send_json({"ok": False, "error": "Unauthorized session. Please sign in again."}, status=401)
                return
            table = m.group(1)
            rec_id = int(m.group(2))
            if table not in ALLOWED_TABLES:
                self.send_json({"error": "Invalid table"}, status=400)
                return
            conn = get_db()
            try:
                conn.execute(f"DELETE FROM {table} WHERE id = ?", (rec_id,))
                conn.commit()
                invalidate_cache()
                self.send_json({"ok": True})
            finally:
                conn.close()
            return

        self.send_json({"error": "Not found"}, status=404)


if __name__ == "__main__":
    os.chdir(BASE_DIR)
    if not os.path.isfile(DB_PATH):
        from database.init_db import init_db
        init_db()
    ensure_gallery_columns()
    # Warm up cache on startup
    get_public_data_payload()
    port = int(os.environ.get("PORT", 8000))
    with ThreadedHTTPServer(("::", port), ShiptechServerHandler) as httpd:
        print(f"Dual-stack IPv6/IPv4 HTTP/1.1 Shiptech server running at http://localhost:{port}", flush=True)
        httpd.serve_forever()
