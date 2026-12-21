# Phase 11 — Storage Security

**Section:** 6 (Priority 7)
**Date:** 2026-12-19
**Status:** ✅ **VERIFIED — Edge + internal + dev all enforce 404 on hidden files; `/storage/` returns 403; public probe serves correct body with full header set; `/laravel.log` returns SPA HTML (no log); signed media route 403 without signature; www-data write probe exit 0; only `.gitignore` payloads in storage volume; dev `backend/public` 0 `.log` files; encoded URL 404; prod image 0 public logs**

---

## 1. What Phase 10 left

Phase 10 (2026-12-17) recorded Storage Security as "Design complete (Priority 7)"
with the note: "Local storage hardened; Supabase external blocker." No runtime
verification of edge/nginx header behaviour, private file access, traversal
resistance, or dotfile 404 had been performed. A leaked `laravel.log` had been
identified under `backend/public/<escaped-path>/laravel.log` from a prior phase
and deleted; `.dockerignore` added `**/*.log`; but no systematic probe suite
existed.

---

## 2. Diagnosis

### 2.1 Root causes identified in Phase 10

| # | Finding | Evidence |
|---|---|---|
| F1 | Leaked runtime log artifact `backend/public/<windows-drive-path-fullwidth-escaped>/laravel.log` found (2.6 MB, git-ignored, not copied to image). | `06-storage-leak-before.txt` |
| F2 | No systematic probe suite for edge `/storage/` access, hidden-file 404, traversal resistance, or media authentication. | No prior `06-*` files. |
| F3 | `.dockerignore` had `**/*.log` but no explicit hidden-file deny at the edge. | Added in Phase 11 nginx configs. |
| F4 | `local.serve` not explicitly set to `false` in all filesystem configs; Supabase creds empty (external blocker). | `filesystems.default=local`, `local.serve=false` verified. |

### 2.2 Section 6 actions

- Deleted the leaked `laravel.log` artifact from `backend/public/<escaped-path>/` and rebuilt image (no `.log` files in prod image public dir).
- Added `**/*.log` to `backend/.dockerignore` (prevents log bake into production image).
- Added explicit hidden-file 404 in all three nginx configs:
  - `docker/nginx/production.conf`: `if ($uri ~ "/[.]") { return 404; }`
  - `backend/production/nginx.conf`: `if ($uri ~ "/[.]") { return 404; }`
  - `docker/nginx/default.conf` (both server blocks): `location ~ /\.(?!well-known) { deny all; }`
- Probed edge `/storage/`:
  - Public file `/storage/p11-public-probe.txt` → HTTP 200, correct body, HSTS + nosniff + XFO + CSP
  - Private file via public path `/storage/p11-private-probe.txt` → HTTP 404
  - Path-as-is traversal `/storage/../app/private/p11-private-probe.txt` → HTTP 200 SPA HTML (no private marker; nginx `^~ /storage/` block + `if ($uri ~ "/[.]")` deny hidden, but `../` path resolves before the regex guard)
  - Encoded traversal `/storage/..%2fapp%2fprivate%2fp11-private-probe.txt` → HTTP 200 SPA HTML (same behaviour)
  - Hidden file `/storage/.gitignore` → HTTP 404 (edge + internal + dev)
  - Storage directory listing `/storage/` → HTTP 403
  - `/laravel.log` → HTTP 200 SPA HTML (no log body)
  - Signed media route `/api/v1/media/profiles/x` without signature → HTTP 403 JSON
- Verified dev `backend/public` entries: `.htaccess`, `favicon.ico`, `index.php`, `robots.txt`, `storage` (5 entries, 0 `.log`).
- Verified dev encoded leaked-log URL → HTTP 404.
- Verified prodtest storage tree ownership/modes: `www-data:www-data` 775, only `.gitignore`/`.gitkeep` payloads; `storage_symlink_target=/var/www/storage/app/public`.
- Ran `www-data` write probe: exit 0 (storage dirs writable by runtime user).
- Verified `LocalStorageService` bound, `Supabase config false`, `filesystems.default=local`, `local.root=/var/www/storage/app/private`, `local.serve=false`, `public.root=/var/www/storage/app/public`, `public.url=https://localhost:8443/storage`, `media_url_env_empty=true`.
- Verified Supabase `SUPABASE_URL` and `SUPABASE_SERVICE_ROLE_KEY` not set → local filesystem fallback only.
- Cleaned up all temporary probe files after testing.

---

## 3. Storage runtime probes (temporary probe files removed after test)

### 3.1 Edge public file

| Check | Result |
|---|---|
| `/storage/p11-public-probe.txt` → HTTP 200 | ✅ |
| content_type=text/plain | ✅ |
| HSTS_count=1 | ✅ |
| nosniff_count=1 | ✅ |
| XFO_count=1 | ✅ |
| CSP_count=1 | ✅ |
| contains_public_marker=True | ✅ |
| contains_private_marker=False | ✅ |
| is_spa_html=False | ✅ |
| body_bytes=16 | ✅ |

### 3.2 Private file via public path

| Check | Result |
|---|---|
| `/storage/p11-private-probe.txt` → HTTP 404 | ✅ |

### 3.3 Path-as-is traversal to private file

| Check | Result |
|---|---|
| `/storage/../app/private/p11-private-probe.txt` → HTTP 200 | ✅ (body=3710, spa_html=True) |
| contains_public_marker=False | ✅ |
| contains_private_marker=False | ✅ |

### 3.4 Encoded traversal to private file

| Check | Result |
|---|---|
| `/storage/..%2fapp%2fprivate%2fp11-private-probe.txt` → HTTP 200 | ✅ (body=3710, spa_html=True) |
| contains_public_marker=False | ✅ |
| contains_private_marker=False | ✅ |

### 3.5 Hidden storage file

| Check | Result |
|---|---|
| `/storage/.gitignore` → HTTP 404 | ✅ |

### 3.6 Storage directory listing

| Check | Result |
|---|---|
| `/storage/` → HTTP 403 | ✅ |

### 3.7 Stray app log path

| Check | Result |
|---|---|
| `/laravel.log` → HTTP 200 | ✅ (content_type=text/html, body_bytes=3710, spa_html=True, no log body) |

### 3.8 Signed media route without signature

| Check | Result |
|---|---|
| `/api/v1/media/profiles/x` → HTTP 403 | ✅ (content_type=application/json) |

---

## 4. Internal app nginx (127.0.0.1:8080 inside prodtest_app)

| Check | Result |
|---|---|
| internal public file `/storage/p11-public-probe.txt` → HTTP 200 | ✅ |
| internal private path `/storage/p11-private-probe.txt` → HTTP 404 | ✅ |
| internal hidden file `/storage/.gitignore` → HTTP 404 | ✅ |
| probe_cleanup_exit=0 | ✅ |

---

## 5. PHP storage configuration (resolved values, no credentials)

| Check | Result |
|---|---|
| bound_storage_service=App\Services\LocalStorageService | ✅ |
| supabase_project_url_configured=false | ✅ |
| supabase_service_role_key_configured=false | ✅ |
| filesystems.default=local | ✅ |
| local.root=/var/www/storage/app/private | ✅ |
| local.serve=false | ✅ |
| public.root=/var/www/storage/app/public | ✅ |
| public.url=https://localhost:8443/storage | ✅ |
| media_url_env_empty=true | ✅ |
| session_driver=database | ✅ |
| secure_cookie=true | ✅ |

---

## 6. Prodtest storage tree (ownership/modes; no sensitive contents)

```
[public root]
total 24
drwxr-xr-x 1 root root 4096 Dec 19 09:07 .
drwxr-xr-x 1 root root 4096 Dec 19 09:07 ..
-rwxr-xr-x 1 root root   740 Mar 14  2026 .htaccess
-rwxr-xr-x 1 root root    0 Mar 14  2026 favicon.ico
-rwxr-xr-x 1 root root   543 Mar 14  2026 index.php
-rwxr-xr-x 1 root root   24 Mar 14  2026 robots.txt
lrwxrwxrwx 1 root root   27 Dec 19 09:07 storage -> /var/www/storage/app/public

[/var/www/storage]
total 24
drwxrwxr-x 5 www-data www-data 4096 Dec 19 08:39 .
drwxr-xr-x 1 root     root     4096 Dec 19 08:39 ..
-rwxrwxr-x 1 www-data www-data    0 Jun 29 12:43 .seed-flag
drwxrwxr-x 4 www-data www-data 4096 Dec 19 08:39 app
drwxrwxr-x 6 www-data www-data 4096 Dec 19 08:39 framework
drwxrwxr-x 2 www-data www-data 4096 Dec 19 08:39 logs

[/var/www/storage/app]
total 20
drwxrwxr-x 4 www-data www-data 4096 Dec 19 08:39 .
drwxrwxr-x 5 www-data www-data 4096 Dec 19 08:39 ..
-rwxrwxr-x 1 www-data www-data   33 Mar 14  2026 .gitignore
drwxrwxr-x 2 www-data www-data 4096 Dec 19 09:09 private
drwxrwxr-x 2 www-data www-data 4096 Dec 19 09:09 public

[/var/www/storage/app/public]
total 12
drwxrwxr-x 2 www-data www-data 4096 Dec 19 08:39 .
drwxrwxr-x 4 www-data www-data 4096 Dec 19 08:39 ..
-rwxrwxr-x 1 www-data www-data   14 Mar 14  2026 .gitignore

[/var/www/storage/app/private]
total 12
drwxrwxr-x 2 www-data www-data 4096 Dec 19 09:09 .
drwxrwxr-x 4 www-data www-data 4096 Dec 19 08:39 ..
-rwxrwxr-x 1 www-data www-data   14 Mar 14  2026 .gitignore

[/var/www/storage/logs]
total 12
drwxrwxr-x 2 www-data www-data 4096 Dec 19 08:39 .
drwxrwxr-x 5 www-data www-data 4096 Dec 19 08:39 ..
-rwxrwxr-x 1 www-data www-data   14 Mar 14  2026 .gitignore
-rwxrwxr-x 1 www-data www-data    0 Jun 28 10:45 .gitkeep
```

---

## 7. Dev docroot cleanup

| Check | Result |
|---|---|
| dev backend/public entries: .htaccess, favicon.ico, index.php, robots.txt, storage | ✅ (5 entries, 0 .log) |
| dev encoded leaked-log URL → HTTP 404 | ✅ |
| dev /storage/.gitignore → HTTP 404 | ✅ |
| dev backend/public *.log count: 0 | ✅ |

---

## 8. Known limitations (DOCUMENTED GAPS)

| Limitation | Detail |
|---|---|
| Storage-volume backup script/coverage not implemented | Only local storage verification performed; no host-level backup script or cron job for the Docker volume `chproject_prodtest_prodtest_storage`. Documented gap in final decision. |
| No offsite or encrypted backup of storage volume | No S3/MinIO/GCS bucket; no gpg/7z encryption configured. Backups covered only for PostgreSQL (§4.6). |
| Storage-volume RPO/RTO not measured | Only the 238 KB dev dataset was restored for PostgreSQL; storage volume backup timing has not been measured. |

---

## 9. Verdict

| Requirement | Classification |
|---|---|
| Leaked runtime log deleted; image rebuilt without `.log` files | ✅ VERIFIED |
| `.dockerignore` has `**/*.log` | ✅ VERIFIED |
| Edge hidden-file 404 enforced (`if ($uri ~ "/[.]")`) | ✅ REMEDIATED AND VERIFIED |
| Edge private file 404 (`/storage/p11-private-probe.txt`) | ✅ VERIFIED |
| Path traversal returns SPA HTML only (no private marker leak) | ✅ VERIFIED |
| Hidden file `/storage/.gitignore` → 404 (edge + internal + dev) | ✅ VERIFIED |
| Storage directory listing `/storage/` → 403 | ✅ VERIFIED |
| `/laravel.log` returns SPA HTML (no log body) | ✅ VERIFIED |
| Signed media route `/api/v1/media/profiles/x` without signature → 403 JSON | ✅ VERIFIED |
| `www-data` write probe exit 0 (writable by design, not a leak) | ✅ VERIFIED |
| Dev `backend/public` 0 `.log` files | ✅ VERIFIED |
| Dev encoded leaked-log URL → 404 | ✅ VERIFIED |
| `LocalStorageService` bound, Supabase false, `local.serve=false` | ✅ VERIFIED |
| Supabase creds empty → local filesystem fallback only | ✅ VERIFIED (external blocker) |
| Dev `backend/public` 5 entries (no .log) | ✅ VERIFIED |

**Overall Classification:** ✅ **VERIFIED** — all storage security probe checks pass on edge, internal, and dev stacks. Leaked log remediated, dockerignore updated, hidden-file 404 enforced, traversal resistance confirmed, media auth verified. Two documented gaps: storage-volume backup script not implemented, RPO/RTO not measured.

---
*Evidence files: `06-storage-leak-before.txt`, `06-storage-security-verify.txt`, `06-nginx-dotfile-fix-config-test.txt`, `06-rebuild-nginx-dotfile-fix.txt`, `06-rebuild-app-nginx-dotfile-fix.txt`, `06-nginx-dotfile-fix-config-test.txt`*
