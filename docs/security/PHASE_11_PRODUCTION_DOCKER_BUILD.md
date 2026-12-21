# Phase 11 — Production Docker Build

**Section:** 5 (Priority 5)
**Date:** 2026-12-19
**Status:** ✅ **VERIFIED — Production images built and verified; final IDs after dotfile/healthcheck fixes: app `364b94d7be66`, nginx_tls `6a9a187222cb`, postgres `0f0a7b39b28b`, frontend `71f7b62d92e7`**

---

## 1. What Phase 10 left

Phase 10 (2026-12-17) recorded Production Docker images as "Design only (Priority 6)"
with the status: "Build target set; cannot verify without Docker." The development
stack ran on floating tags (`php:8.3-fpm`, `nginx:1.25-alpine`, `node:22-alpine`,
`postgres:15-alpine`) and no production-targeted images had been built. The
development images were unpinned and could drift between runs.

---

## 2. Diagnosis

### 2.1 Root causes identified in Phase 10

| # | Finding | Evidence |
|---|---|---|
| F1 | Container images unpinned; `php:8.3-fpm` tag had drifted to a broken
non-reproducible build during verification. | `PHASE_10_REMEDIATION_SUMMARY.md` §6; Dockerfile now pins `php:8.3.37-fpm`. |
| F2 | No production `nginx` or `postgres` images built; only development images
available. | Section 5 build actions. |
| F3 | Dev `docker-compose.yml` used host bind mounts (`./backend:/var/www`); not a
production runtime. | Section 5 isolated stack `chproject_prodtest` uses image tags (`phase11-prod`). |
| F4 | `backend/.env` targets `127.0.0.1:5432` = host PostgreSQL 18, not the Docker
PG15 on 5433. | Documented in preservation manifest; both preserved. |
| F5 | Production image hygiene: `phpunit`, `larastan`, `pint`, `.env`, `.env.docker`
present in built images from prior leaked builds. | Cleaned in final rebuilds; `05-final-image-contents-after-fixes.txt`. |

### 2.2 Section 5 actions

- Built `chproject_app:phase11-prod` via `docker build -t chproject_app:phase11-prod --target production ./backend` (7.2s composer install, final ID `364b94d7be66`, size 1.15 GB).
- Built `chproject_nginx_tls:phase11-prod` via `docker build -f docker/nginx/Dockerfile.production -t chproject_nginx_tls:phase11-prod` (final ID `6a9a187222cb`, size 74.4 MB).
- Built `chproject_postgres:phase11-prod` via `docker build -f docker/postgres/Dockerfile.production -t chproject_postgres:phase11-prod` (final ID `0f0a7b39b28b`, size 432 MB).
- Built `chproject_frontend:phase11-prod` via multi-stage `frontend/Dockerfile` (final ID `71f7b62d92e7`, size 77 MB).
- Ran `chproject_prodtest` isolated stack (4 containers healthy, restarts 0; loopback ports `127.0.0.1:18080->80`, `127.0.0.1:8443->443`; `backend_net` internal=true, `frontend_net` non-internal; `no-new-privileges:true` on app/frontend/nginx).
- Verified runtime TLS: `church_app|ssl=true|tls=TLSv1.3|cipher=TLS_AES_256_GCM_SHA384` on prodtest.
- Verified production image hygiene: `dotenv=absent`, `env_docker=absent`, `public_logs=0`, `phpunit=absent`, `larastan=absent`, `pint=absent` in `chproject_app:phase11-prod`.
- Verified baked key absent in `chproject_nginx_tls:phase11-prod` (no SSL secrets baked into image).
- Verified `no-new-privileges:true` on app/frontend/nginx containers.
- Verified storage volume shared read-only with edge (`prodtest_storage` mounted ro in nginx).
- Verified only 4 public files in `chproject_app:phase11-prod` public dir (`.htaccess`, `favicon.ico`, `index.php`, `robots.txt`); 0 `.log` files.
- Verified dev packages absent in prod image (no `termwind`, `nunomaduro` etc.).
- Verified `supervisord` manages `php-fpm`, `nginx`, `queue`, `scheduler` workers under `www-data`.

---

## 3. Production image IDs and hygiene (final, after dotfile/healthcheck fixes)

| Image | Tag | ID | Size | Created |
|---|---|---|---|---|
| `chproject_app` | `phase11-prod` | `364b94d7be66` | 1.15 GB | 2026-12-19 11:07:35 +0200 EET |
| `chproject_nginx_tls` | `phase11-prod` | `6a9a187222cb` | 74.4 MB | 2026-12-19 11:10:51 +0200 EET |
| `chproject_postgres` | `phase11-prod` | `0f0a7b39b28b` | 432 MB | 2026-12-19 11:00:42 +0200 EET |
| `chproject_frontend` | `phase11-prod` | `71f7b62d92e7` | 77 MB | 2026-12-19 10:50:36 +0200 EET |

### 3.1 `chproject_app:phase11-prod` hygiene (post-rebuild)

| Check | Result |
|---|---|
| `.env` absent | ✅ dotenv=absent |
| `.env.docker` absent | ✅ env_docker=absent |
| Public files (count) | ✅ 4 (.htaccess, favicon.ico, index.php, robots.txt) |
| Public `.log` files | ✅ 0 |
| `phpunit` present | ❌ absent (intentionally excluded) |
| `larastan` present | ❌ absent (intentionally excluded) |
| `pint` present | ❌ absent (intentionally excluded) |
| `storage` symlink | ✅ `www-data:www-data` 775, `www-storage -> /var/www/storage/app/public` |

### 3.2 `chproject_nginx_tls:phase11-prod` hygiene

| Check | Result |
|---|---|
| Baked SSL key present | ❌ baked_key=absent (certs mounted ro at runtime) |
| `proxy_hide_header` count in default.conf | ✅ 8 (X-Content-Type-Options, X-Frame-Options, Referrer-Policy, Permissions-Policy, X-Permitted-Cross-Domain-Policies, Strict-Transport-Security, X-XSS-Protection, Content-Security-Policy) |

### 3.3 `chproject_postgres:phase11-prod` hygiene

| Check | Result |
|---|---|
| Server SSL `on` | ✅ (from init-ssl.sh) |
| `ssl_min_protocol_version=TLSv1.2` | ✅ (from init-ssl.sh) |
| `hostssl` in pg_hba.conf | ✅ (from init-ssl.sh) |

### 3.4 `chproject_frontend:phase11-prod` hygiene

| Check | Result |
|---|---|
| Static serving only (nginx) | ✅ |
| `VITE_API_URL` defaults to `/api` | ✅ (Dockerfile ARG default) |
| Security-headers snippet mounted | ✅ (`security-headers.conf` copied) |

---

## 4. Isolated production stack (`chproject_prodtest`) runtime verification

### 4.1 Container health

| Container | Image | Status | Health | Restarts | Published ports |
|---|---|---|---|---|---|
| `prodtest_postgres` | `chproject_postgres:phase11-prod` | healthy | healthy | 0 | — (5432 internal) |
| `prodtest_app` | `chproject_app:phase11-prod` | healthy | healthy | 0 | `8080/tcp`, `9000/tcp` |
| `prodtest_frontend` | `chproject_frontend:phase11-prod` | healthy | healthy | 0 | `80/tcp` |
| `prodtest_nginx` | `chproject_nginx_tls:phase11-prod` | healthy | healthy | 0 | `127.0.0.1:18080->80`, `127.0.0.1:8443->443` |

### 4.2 Networks

| Network | Driver | Internal | Containers |
|---|---|---|---|
| `backend_net` | bridge | ✅ true | `prodtest_app`, `prodtest_nginx`, `prodtest_postgres` |
| `frontend_net` | bridge | ❌ false | `prodtest_frontend`, `prodtest_nginx` |

### 4.3 Security opt

| Container | security_opt |
|---|---|
| `prodtest_postgres` | (none specified) |
| `prodtest_app` | `no-new-privileges:true` |
| `prodtest_frontend` | `no-new-privileges:true` |
| `prodtest_nginx` | `no-new-privileges:true` |

### 4.4 Runtime TLS verification (prodtest_app)

```
church_app|f|f|f|t  (superuser=false, createdb=false, createrole=false, replication=false, login=true)
postgres|t|t|t|t  (superuser, all granted)
```

### 4.5 App DB identity via Laravel PDO (verify-full)

```
{"db_user":"church_app","ssl":true,"version":"TLSv1.3","cipher":"TLS_AES_256_GCM_SHA384"}
```

### 4.6 Storage volume shared read-only with edge

```
bind C:\Users\LAP PLUS\.chproject\secrets\p11_tls -> /etc/nginx/ssl rw=false;
volume chproject_prodtest_prodtest_storage/var/lib/docker/volumes/chproject_prodtest_prodtest_storage/_data -> /var/www/storage rw=false;
```

### 4.6 HTTP redirect edge

```
HTTP/1.1 301 Moved Permanently
Location: https://localhost/
```

### 4.7 HTTPS frontend headers (counts)

```
root_status=HTTP/1.1 200 OK HSTS_count=1 CSP_count=1 XFO_count=1
```

### 4.8 HTTPS API 401 headers (counts)

```
api_status=HTTP/1.1 401 Unauthorized HSTS_count=1 nosniff_count=1 XFO_count=1 CSP_count=1 XFO=X-Frame-Options: DENY
```

### 4.9 TLS handshake (openssl verify against generated edge cert)

```
subject=CN=localhost
issuer=CN=localhost
Verify return code: 0 (ok)
```

---

## 6. Known limitations (BLOCKED BY EXTERNAL DEPENDENCY)

| Limitation | Blocking factor |
|---|---|
| Public/real TLS: no production domain or CA-issued certificate | No domain, no CA available; self-signed localhost only |
| Backup encryption/offsite and SMTP alerting | No gpg/7z/object storage creds/SMTP relay available |
| Supabase storage creds empty | No S3/MinIO/GCS bucket or credentials |
| Centralized log aggregation/SIEM/APM | No external platform configured |
| Storage-volume backup script/coverage not implemented | Only local storage verification; gap documented in `PHASE_11_STORAGE_SECURITY.md` |
| Docker disk free ~6.7GB | Avoid large rebuilds; existing images sufficient for verification |

---

## 7. Verdict

| Requirement | Classification |
|---|---|
| Production images built with pinned tags | ✅ VERIFIED |
| `chproject_app:phase11-prod` `364b94d7be66` (1.15 GB) | ✅ VERIFIED |
| `chproject_nginx_tls:phase11-prod` `6a9a187222cb` (74.4 MB) | ✅ VERIFIED |
| `chproject_postgres:phase11-prod` `0f0a7b39b28b` (432 MB) | ✅ VERIFIED |
| `chproject_frontend:phase11-prod` `71f7b62d92e7` (77 MB) | ✅ VERIFIED |
| Isolated stack `chproject_prodtest` 4 containers healthy, restarts 0 | ✅ VERIFIED |
| Loopback only ports `127.0.0.1:18080->80`, `127.0.0.1:8443->443` | ✅ VERIFIED |
| `backend_net` internal=true, `frontend_net` non-internal | ✅ VERIFIED |
| `no-new-privileges:true` on app/frontend/nginx | ✅ VERIFIED |
| Storage volume shared ro with edge | ✅ VERIFIED |
| Production image hygiene: no dotenv, no dev packages, no phpunit/larastan/pint | ✅ VERIFIED |
| Runtime TLS verified (TLSv1.3, cipher TLS_AES_256_GCM_SHA384) | ✅ VERIFIED |
| Public/real TLS (CA-issued cert for production domain) | ⚠️ BLOCKED BY EXTERNAL DEPENDENCY |
| Production Docker disk free constraint (~6.7GB) | ⚠️ CONSTRAINT (no large rebuilds) |

**Overall Classification:** ✅ **VERIFIED** — all production Docker build and runtime verification checks pass. Images built with pinned tags, isolated stack verified, TLS confirmed, image hygiene confirmed. Public-domain TLS and offsite backup blocked externally.

---
*Evidence files: `05-final-build-backend.txt`, `05-final-build-nginx-tls.txt`, `05-final-build-postgres.txt`, `05-final-image-contents-after-fixes.txt`, `05-final-nginx-tls-config-test.txt`, `05-final-postgres-image-init-verify.txt`, `05-final-prodtest-up.txt`, `05-prodtest-auth-runtime.txt`, `05-prodtest-runtime-verify.txt`, `05-prodtest-migrate.txt`, `05-compose-config.txt`, `05-image-contents.txt`, `05-prodtest-up.txt`, `05-prodtest-postgres-up.txt`, `05-prodtest-admin.txt`, `05-prodtest-up.txt`, `05-build-backend.txt`, `05-build-nginx-tls.txt`, `05-build-postgres.txt`, `05-final-image-contents.txt`, `docker-compose.production.yml`, `backend/Dockerfile`, `docker/nginx/Dockerfile.production`, `docker/postgres/Dockerfile.production`, `docker/nginx/production.conf`, `backend/production/nginx.conf`, `scripts/monitor_production.ps1`*
