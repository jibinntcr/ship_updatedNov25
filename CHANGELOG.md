# ShipTech CUSAT Website — Updates & Deployment Guide

This document summarizes all recent backend, database, admin portal, and frontend updates pushed to the `main` branch for **Department of Ship Technology, CUSAT** (`https://shiptech.cusat.ac.in` and Vercel preview `https://shiptech-main.vercel.app`).

---

## 1. Backend & Database Upgrades (`api.php`, `server.py`, `database/schema.sql`, `database/shiptech.db`)

- **Database Engine:** Self-contained **SQLite 3** (`database/shiptech.db`, WAL mode, 24 managed tables).
- **43 Composite Performance Indexes:** Added 22 new composite `idx_*_active_sort` indexes on `(is_active, sort_order, id)` across all content tables so `/api/public-data` queries use indexed scans (`SEARCH ... USING INDEX`) with zero full-table scans.
- **Universal Disable / Hide Feature (`is_active`):**
  - Added `is_active INTEGER NOT NULL DEFAULT 1` to all **23 content tables** (`faculty`, `technical_staff`, `research_guides`, `phd_awarded`, `phd_students`, `mous`, `syllabi`, `approvals`, `recognitions`, `banners`, `news_items`, `placement_stats`, `conference_presentations`, `cesst_personnel`, `cesst_projects`, `cesst_events`, `courses`, `events`, `gallery`, `announcements`, `testimonials`, `placement_brochures`, `placement_coordinators`).
  - Added `POST /api/admin/toggle-active` to hide items from the public website while keeping them saved in the Admin Portal.
  - `/api/public-data` filters `WHERE COALESCE(is_active, 1) = 1`; `/api/admin/all` returns all rows (active + disabled).
- **Automatic Non-Destructive Schema Migration:** Both `api.php` (PHP 7.0+ / 8.x) and `server.py` (Python 3) automatically add missing `gallery` multi-photo columns (`event_date`, `caption`, `photos`), `faculty` detail columns (`bio`, `address`, `iqac_url`, `interests`, `experience`, `education`, `publications`, `projects`, `other_info`), `is_active`, and all composite indexes on startup/first request without losing existing live data.
- **32 MB Binary Multipart File Uploads (`/api/admin/upload`):**
  - Upgraded to accept binary `multipart/form-data` (`$_FILES['file']` in PHP, `BytesParser` in Python) in addition to JSON base64, eliminating the +33% base64 overhead.
  - Added `.user.ini` and updated `.htaccess` with `upload_max_filesize = 32M`, `post_max_size = 40M`, `memory_limit = 256M`.
  - Validates file extensions and magic bytes (blocks `.php`, `.exe`, and spoofed files).
- **Security Hardening:**
  - PBKDF2-HMAC-SHA256 password hashing, token sessions supporting both `Authorization: Bearer` and `X-Admin-Token` headers.
  - Firewall-safe `POST /api/admin/delete` and `POST /api/admin/toggle-active` endpoints (avoids WAF blocking HTTP `DELETE`/`PATCH`).
  - `.htaccess` blocks direct HTTP access to `database/`, `*.db`, `*.sql`, `*.py`, `partials/`, and dotfiles.

---

## 2. Admin Portal Upgrades (`shipadmin/index.html`)

- **Fixed Edit Modal Data Population on PHP Servers:**
  - Updated `openModal(id)` to match records by `Number(x.id) === Number(id) || String(x.id) === String(id)` (fixes PHP 7.x/8.0 `pdo_sqlite` returning string IDs like `"19"`), explicitly populates all inputs/textareas/selects, matches `<select>` values case-insensitively while preserving custom values, and safely handles non-ISO dates.
- **1-Click Visibility Toggle & Aligned Action Buttons:**
  - Added an **Eye / Eye-Slash** toggle button (`toggleRecordActive`) next to Edit & Delete on every table row, plus a **Website Visibility** selector inside every Add/Edit modal.
  - Disabled records show an amber **`Hidden on Site`** badge in Admin and are hidden on the public website.
  - Fixed action column CSS (`#list-tbody td.text-end > div`) so Eye, Profile, Edit, and Delete always stay aligned on a single horizontal row.
- **Multi-Photo Event Albums Manager:**
  - Redesigned Gallery management so admins can upload multiple photos per event (`<input type="file" multiple>`), set individual photo captions, pick a cover photo, set event date, category, and overall album caption.
- **Nginx Direct Routing & Read-Only DB Diagnostics:**
  - Automatically remembers `api.php?_route=` mode (`window.__USE_DIRECT_PHP_API__`) on nginx servers after the first 404 so subsequent saves and large PDF uploads never double-submit.
  - Added no-cache `<meta>` headers and a clear red banner whenever `db_meta.db_writable === false` on the server.

---

## 3. Frontend & Social Preview Upgrades

- **Multi-Photo Gallery (`gallery.php`, `gallery.html`):** Displays event dates, album captions, photo counts, mini photo strips, per-photo lightbox captions, and exact admin category filtering.
- **Top-Bar Site-Wide Search (`partials/header.php`, `js/site-data.js`):**
  - Added a secure, 100% client-side search button (`⌘K`) in the top utility bar next to **Admissions**, plus a sticky mobile quick-search button next to the hamburger menu.
  - Strict XSS escaping (`esc()`), URI sanitization (`normHref()`), and mobile-optimized swipeable filter chips.
- **Complete Frontend Data Sync (`js/site-data.js`, `placement-statistics-btech.php`, `placement-statistics-mtech.php`, `partials/footer.php`):**
  - Fixed Homepage Testimonials Owl Carousel so live `/api/public-data` refreshes cleanly destroy & re-initialize without stacking cards.
  - Wired live backend rendering for `news_items` (`news.php`) and `placement_stats` (B.Tech & M.Tech statistics pages).
  - Removed all public "Admin Portal" footer links and added `Cache-Control: public, max-age=0, must-revalidate` in `vercel.json`.
- **Branded Open Graph / WhatsApp Link Preview (`partials/og-meta.php`, `img/og-preview.jpg`):**
  - Created a `1200×630` (`158.5 KB`) branded preview card featuring the official DoST & CUSAT logos, programme badges, and deep maritime background, injected into all 22 PHP pages and synced across all 35 static `.html` pages.

---

## 4. CUSAT Production Server (`nginx` + PHP-FPM on Ubuntu) Setup

1. Pull `main` (or extract `shiptech_cusat_upload_bundle.zip`) into the web root.
2. Ensure the PHP **`pdo_sqlite`** extension is enabled.
3. Grant write permissions to the web server user (`www-data`) so saves and uploads succeed:
   ```bash
   sudo chown -R www-data:www-data database placement_data/brochures gallery_data/images uploads
   sudo chmod 775 database placement_data/brochures gallery_data/images uploads
   sudo chmod 664 database/shiptech.db
   ```
4. *(Optional)* To enable clean `/api/*` URLs on nginx (works automatically via `api.php?_route=` even without this):
   ```nginx
   location /api/ {
       rewrite ^/api/(.*)$ /api.php?_route=/api/$1 last;
   }
   ```
