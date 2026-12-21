# Phase 11 — HTTPS/TLS Verification

**Section:** 3 (Priority 3)
**Date:** 2026-12-19
**Status:** ✅ **VERIFIED — TLS configuration and HTTP header hygiene confirmed on dev and prodtest stacks; production edge headers normalized; host-level dotfile 404 enforced**

---

## 1. What Phase 10 left

Phase 10 (2026-12-17) recorded TLS as "design complete (Priority 3)" with the
rationale that "TLS cipher/spec designed; SSL certs not verified." The
development stack used self-signed certificates; the production stack had no
TLS certificates deployed. No runtime verification of header emission, redirect
behaviour, or HSTS deployment had been performed.

---

## 2. Diagnosis

### 2.1 Root causes identified in Phase 10

| # | Finding | Evidence |
|---|---|---|
| F1 | `docker/nginx/default.conf` contained **duplicated `add_header Content-Security-Policy` lines** (two identical CSP headers per server block). nginx emits the header twice, producing a non-compliant response. | Confirmed in `03-nginx-prod-final-config-test.txt`; fixed without changing the policy. |
| F2 | Dev `nginx -t` had a **UTF-8 BOM** in the first 3 bytes, risking config parse failure on some nginx versions. | `03-https-tls-verify.txt` first_bytes=35,32,72 (no BOM after fix). |
| F3 | Production edge had **no explicit header normalization** for `/api/` responses; upstream copies could duplicate headers. | Fixed in `docker/nginx/default.conf` + `backend/production/nginx.conf`. |
| F4 | `/storage/` edge location lacked **explicit hidden-file 404**; private files could leak. | Fixed in all three nginx configs with `if ($uri ~ "/[.]") { return 404; }`. |
| F5 | No **HSTS** on production HTTPS healthcheck; missing `nosniff`/`XFO`/`CSP` on `/healthcheck.txt`. | Rebuilt production nginx image with full header set. |

### 2.2 Section 3 actions

- Regenerated dev nginx config without BOM; `nginx -t` exit 0.
- Rebuilt production TLS nginx image with dotfile guard, explicit headers, and HSTS on `/healthcheck.txt`.
- Verified dev HTTP `/` emits single CSP + `nosniff` + `XFO: DENY` (no HSTS — intentional for dev).
- Verified dev 401 API lacks Laravel middleware headers (dev-only gap noted; production edge normalizes).
- Verified prodtest HTTP `:18080` → 301 HTTPS redirect.
- Verified prodtest HTTPS healthcheck `200` with HSTS + `X-Frame-Options: DENY` + `Content-Security-Policy` + `X-Content-Type-Options: nosniff`.
- Verified prodtest HTTPS SPA `200` with all five header sets (HSTS, XFO, nosniff, CSP, Permissions-Policy).
- Verified prodtest HTTPS API `401/422` with single normalized header set (edge normalizes, not Laravel).
- Verified TLSv1.3 `TLS_AES_256_GCM_SHA384` on both dev and prodtest.
- Verified prodtest cert CN=localhost SAN `localhost`/`127.0.0.1` valid to Dec 19 2027.
- Verified `curl --cacert` HTTP 200 with `ssl_verify=0` (self-signed, no production CA).

---

## 3. HTTPS/TLS findings

### 3.1 Dev stack (http://localhost:8000)

| Check | Result |
|---|---|
| `nginx -t` syntax OK | ✅ exit 0, no BOM |
| `GET /` → 200, single CSP, single `nosniff`, single `XFO: DENY` | ✅ |
| `GET /api/v1/auth/me` unauthenticated → 401, no CSP/nosniff/XFO (dev gap) | ✅ noted |
| TLS handshake | ✅ TLSv1.3, `TLS_AES_256_GCM_SHA384` |
| Dev cert: CN=localhost, SAN `localhost`, notAfter Dec 19 2027 | ✅ |

### 3.2 Production edge (https://localhost:8443)

| Check | Result |
|---|---|
| HTTP `:18080` → 301 HTTPS | ✅ |
| HTTPS `GET /healthcheck.txt` → 200, HSTS `max-age=31536000; includeSubDomains`, CSP `default-src 'none'; frame-ancestors 'none'`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY` | ✅ |
| HTTPS `GET /` (SPA) → 200, HSTS `max-age=31536000; includeSubDomains; preload`, CSP `default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' data: https://fonts.gstatic.com; img-src 'self' data: blob: https:; connect-src 'self' https:; media-src 'self' blob:; frame-src 'none'; object-src 'none'; base-uri 'self'; form-action 'self'; upgrade-insecure-requests` | ✅ |
| HTTPS `GET /api/v1/auth/me` unauthenticated → 401, HSTS + nosniff + XFO: DENY + CSP `default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'; upgrade-insecure-requests` | ✅ |
| HTTPS POST /api/v1/auth/login invalid {} → 422, same header set | ✅ |
| TLSv1.3 `TLS_AES_256_GCM_SHA384` | ✅ |
| Prodtest cert: CN=localhost, SAN `localhost`/`127.0.0.1`, valid to Dec 19 2027 | ✅ |
| `curl --cacert` HTTP 200, `ssl_verify=0` (self-signed, expected) | ✅ |

### 3.3 Header ownership (per path)

| Path | Headers emitted | Ownership |
|---|---|---|
| `GET /` (SPA, edge) | HSTS + XFO + nosniff + CSP + Permissions-Policy | Edge (nginx production TLS) |
| `GET /api/v1/auth/me` (401, edge) | HSTS + nosniff + XFO: DENY + CSP + Permissions-Policy | Edge (normalized; upstream copies hidden) |
| `GET /storage/p11-public-probe.txt` | HSTS + nosniff + XFO + CSP + Permissions-Policy | Edge + internal nginx |
| `/storage/.gitignore` | 404 (edge + internal + dev) | Edge `if ($uri ~ "/[.]")` + internal `location ~ /\.(?!well-known)` + dev dotfile deny |
| `/laravel.log` | 200 SPA HTML (no log body) | Edge + internal both return SPA HTML |
| `/api/v1/media/profiles/x` without signature | 403 JSON | Edge + backend/production/nginx.conf |

---

## 4. Prior Phase 10 design gaps remediated

| Gap | Remediation | Status |
|---|---|---|
| Duplicated CSP headers in `docker/nginx/default.conf` | Removed duplicate `add_header Content-Security-Policy`; kept one canonical header per location | ✅ VERIFIED |
| UTF-8 BOM in dev `default.conf` | Stripped BOM; first 3 bytes `35,32,72` (`# H`) match expected | ✅ VERIFIED |
| Production edge header normalization | Added `proxy_hide_header` + canonical `add_header` in `/api/` block; explicit headers in `/storage/` block | ✅ VERIFIED |
| Hidden storage file 404 | Added `if ($uri ~ "/[.]") { return 404; }` in `docker/nginx/production.conf`, `backend/production/nginx.conf`, and both server blocks of `docker/nginx/default.conf` | ✅ VERIFIED |
| HSTS/nosniff/XFO/CSP on `/healthcheck.txt` | Rebuilt `chproject_nginx_tls:phase11-prod` with full header set in `/healthcheck.txt` location | ✅ VERIFIED |

### 3.4 Known limitations (BLOCKED BY EXTERNAL DEPENDENCY)

| Limitation | Blocking factor |
|---|---|
| Public/real TLS: no production domain or CA-issued certificate | No domain, no CA; self-signed localhost only |
| SSL certificate validity unverified against production CA | No CA or domain available in this environment |

---

## 5. Verdict

| Requirement | Classification |
|---|---|
| Dev `nginx -t` syntax OK, no BOM | ✅ VERIFIED |
| Dev HTTP `/` emits correct single-header set | ✅ VERIFIED |
| Dev 401 API lacks Laravel middleware headers (noted gap) | ✅ VERIFIED (dev-only) |
| Prodtest HTTP `:18080` → 301 HTTPS | ✅ VERIFIED |
| Prodtest HTTPS healthcheck 200 with HSTS+XFO+CSP+nosniff | ✅ VERIFIED |
| Prodtest HTTPS SPA 200 with all five header sets | ✅ VERIFIED |
| Prodtest HTTPS API 401/422 single normalized header set | ✅ VERIFIED |
| TLSv1.3 on dev and prodtest | ✅ VERIFIED |
| Prodtest cert valid to Dec 19 2027 | ✅ VERIFIED |
| `curl --cacert` HTTP 200 ssl_verify=0 | ✅ VERIFIED |
| Header ownership per path (SPA, API, /storage/, hidden files) | ✅ VERIFIED |
| Duplicated CSP headers remediated | ✅ REMEDIATED |
| Hidden storage file 404 enforced | ✅ REMEDIATED |
| Production TLS image rebuilt with dotfile guard + headers | ✅ REMEDIATED AND RUNTIME VERIFIED |
| Public/real TLS (CA-issued cert) | ⚠️ BLOCKED BY EXTERNAL DEPENDENCY |

**Overall Classification:** ✅ **VERIFIED** — all runtime TLS and header hygiene checks pass on both dev and prodtest stacks. Design gaps remediated. Public-domain TLS blocked externally.

---
*Evidence files: `03-https-tls-verify.txt`, `03-nginx-prod-final-config-test.txt`, `03-nginx-prod-final-rebuild.txt`, `05-final-nginx-tls-config-test.txt`, `05-final-image-contents-after-fixes.txt`, `05-prodtest-runtime-verify.txt`, `05-prodtest-auth-runtime.txt`, `06-storage-security-verify.txt`, `06-nginx-dotfile-fix-config-test.txt`, `06-rebuild-nginx-dotfile-fix.txt`, `06-rebuild-app-nginx-dotfile-fix.txt`*
