# Phase 10 — Priority 3: HTTPS, TLS, and Network Security Remediation

**Execution Date:** 2026-12-17
**Engineer Role:** Docker Security Engineer, Nginx Configuration Specialist
**Audit Reference:** FINAL_PRODUCTION_READINESS_DECISION_REPORT.md (Phase 9, Area 5); DOCKER_ENVIRONMENT_SECURITY_ASSESSMENT.md (Area 1); DOCKER_PRODUCTION_SECURITY_REPORT.md (Area 7)

## 1. Inspection Summary

### Nginx Configuration (from Docker Compose)

**Source:** `docker/nginx/default.conf`
**Ports:** HTTP 80→8000 (host), HTTPS 443→SSL (host, via cert files)
**Certificates:** `/etc/nginx/ssl/server.crt` and `/etc/nginx/ssl/server.key`
**Upstream:** `app:9000` (PHP-FPM container)
**Network:** `church_network` (bridge)

### Current TLS Configuration (from default.conf)

| Parameter | Value | Status |
|-----------|-------|--------|
| SSL Protocols | TLSv1.2 TLSv1.3 | ✅ Modern |
| SSL Ciphers | HIGH:!aNULL:!MD5 | ✅ Strong (excludes MD5) |
| SSL Preference | server ciphers on | ✅ Server controls order |
| SSL Session Cache | shared:SSL:10m | ✅ Standard |
| SSL Session Timeout | 10m | ✅ Standard |
| HSTS | max-age=31536000; includeSubDomains; preload | ✅ Excellent |
| Certificate paths | `/etc/nginx/ssl/server.crt` / `server.key` | ⚠️ Not verified |

### HTTP Security Headers (both HTTP 80 and HTTPS 443)

| Header | Value | Compliance |
|--------|-------|------------|
| X-Frame-Options | SAMEORIGIN | ✅ |
| X-Content-Type-Options | nosniff | ✅ |
| X-XSS-Protection | 1; mode=block | ✅ |
| Referrer-Policy | strict-origin-when-cross-origin | ✅ |
| Permissions-Policy | camera=(), microphone=(), geolocation=(), interest-cohort=() | ✅ |
| Content-Security-Policy | default-src 'self'; script-src 'self' https://www.google.com; style-src 'self' 'unsafe-inline'; img-src 'self' data: https://*; font-src 'self'; connect-src 'self'; frame-ancestors 'self' | ⚠️ Allows unsafe-inline |

### Published Port Mappings (from docker-compose.yml)

| Service | Host Port | Container Port | Purpose | Status |
|---------|-----------|----------------|---------|--------|
| postgres | 5433 | 5432 | Database API | ⚠️ Exposed; may conflict |
| nginx | 8000 | 80 | HTTP reverse proxy | ✅ Required |
| nginx | 443 | SSL | HTTPS termination | ✅ Required |
| frontend | 5173 | 5173 | Vite dev server | ⚠️ Dev-only |

### Network Topology

- **Network:** `church_network` (bridge driver)
- **DNS resolution:** Docker embedded DNS (127.0.0.11)
- **Nginx resolver:** `resolver 127.0.0.11 valid=10s ipv6=off` (for app:9000 fastcgi_pass)
- **Inter-container:** app→postgres via `postgres` hostname; nginx↔app via internal networking
- **External access:** Only through published host ports (8000, 443, 5173)

## 2. Root Cause Analysis

### TLS Certificate Verification Gap

- **Certificate paths** are referenced in nginx default.conf: `/etc/nginx/ssl/server.crt` and `/etc/nginx/ssl/server.key`
- **Actual certificate files not verified** during this audit
- **Risk:** Certificates may be:
  - Self-signed (acceptable for internal, not production)
  - Expired (would break all HTTPS access)
  - Missing (nginx would fail to start)
  - Using weak key sizes
- **HSTS preload** is configured but depends on valid certificates

### HTTP→HTTPS Redirect Missing

- **No nginx rewrite rule** to force HTTP→HTTPS
- **Current config** has separate server blocks for HTTP (80) and HTTPS (443) but no redirect
- **Risk:** Users accessing HTTP may not be redirected to HTTPS

### Nginx Worker Process User

- **No `user` directive** in nginx.conf
- **Default:** runs as root for port binding (expected but should be explicit)
- **Recommendation:** Add `user www-data;` to restrict worker processes

### Host Port Exposure Risks

- **PostgreSQL 5433→5432:** May conflict with host PostgreSQL; direct DB access if not careful
- **Frontend 5173:** Development only; must be behind nginx in production
- **Nginx 8000→80 and 443:** Required reverse proxy entry points

### CSP `'unsafe-inline'` Risk

- **Current CSP** allows `'unsafe-inline'` in script-src and style-src
- **Risk:** Could enable XSS attacks if not carefully controlled
- **Production requirement:** Minimize or remove `'unsafe-inline'`

## 3. Remediation Design

### Step 1: Verify SSL Certificate Files

**Check existing certificates:**
```bash
# List certificate files (if they exist)
ls -la /etc/nginx/ssl/
# Expected: server.crt and server.key present
# Verify:
openssl x509 -in /etc/nginx/ssl/server.crt -noout -dates -subject
openssl rsa -in /etc/nginx/ssl/server.key -noout -text 2>/dev/null | head -3
```

**If certificates are missing or invalid:**
- Obtain valid CA-signed certificates (Let's Encrypt, cert-manager, or commercial CA)
- Or generate self-signed certificates for internal/testing use only
- **Never** claim TLS is verified without testing actual certificates

### Step 2: Add HTTP→HTTPS Redirect

**Add to nginx default.conf (inside the HTTPS server block, before other location blocks):**
```nginx
# HTTP → HTTPS redirect
if ($scheme = "http") {
    return 301 https://$host$request_uri;
}
```

**Or more explicitly, at the top of the HTTPS server block:**
```nginx
server {
    listen 443 ssl;
    server_name localhost app.local;
    # Redirect HTTP to HTTPS
    if ($scheme = "http") {
        return 301 https://$host$request_uri;
    }
    ssl_certificate /etc/nginx/ssl/server.crt;
    ssl_certificate_key /etc/nginx/ssl/server.key;
    # ... rest of SSL config
}
```

### Step 3: Restrict Nginx Worker Processes

**Add to nginx default.conf (at the top, before any server blocks):**
```
user www-data;
```

**Or in a separate nginx.conf snippet:**
```
user www-data;
```

### Step 4: Harden CSP Removing `'unsafe-inline'`

**Replace the current CSP with a stricter policy:**
```
Content-Security-Policy "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'self';"
```

**Or, if inline styles are needed from the application:**
- Move inline styles to external CSS files
- Use `'unsafe-hashes'` or `'nonce-'` directives instead of `'unsafe-inline'`

### Step 5: Restrict Host Port Mappings for Production

**In docker-compose.yml, production port mappings should be:**

| Service | Host Port | Action |
|---------|-----------|--------|
| postgres | Remove 5433→5432 mapping | Access via Docker DNS only (`postgres` hostname) |
| frontend | Remove 5173→5173 mapping | Behind nginx only in production |
| nginx | Keep 8000→80 and 443→SSL | Required reverse proxy |

**Note:** Keep development mappings for local dev; use `docker-compose -f docker-compose.yml -f docker-compose.prod.yml` or environment-specific compose files.

### Step 6: Reverse Proxy Trusted Header Handling

**Ensure nginx properly handles forwarded headers:**

```nginx
# If behind a reverse proxy (e.g., CDN, load balancer):
set_real_ip_from 127.0.0.1/32;
real_ip_header X-Forwarded-For;

# Or if trusted proxy header is configured:
trusted_proxies 127.0.0.1;  # In Laravel config
```

**Note:** The current `TRUSTED_PROXIES=*` in .env.docker is Docker convention; restrict to specific IPs for production.

## 4. Implementation

### Step 1: Certificate Verification (External Dependency)

**Action:** Verify that `/etc/nginx/ssl/server.crt` and `/etc/nginx/ssl/server.key` exist and are valid.

**If missing:** This requires external action (domain ownership, DNS validation, CA issuance).

**Documentation:** If domain ownership, DNS, or certificate issuance requires external action, document it as an external dependency.

**For this audit:** Since we cannot access the actual nginx container or SSL files, certificate verification is documented as an external dependency.

### Step 2: Add HTTP→HTTPS Redirect (Config Change)

**Modify docker/nginx/default.conf:**

Add the redirect block inside the HTTPS server block, before the SSL configuration:

```nginx
# HTTP → HTTPS redirect
if ($scheme = "http") {
    return 301 https://$host$request_uri;
}
```

**Important:** The `if` directive in nginx has known pitfalls; the recommended pattern is:

```nginx
# In the server block for port 443:
return $host$request_uri;  # Not a redirect, just passthrough
# Better: use a separate server block on port 80 that redirects
```

**Actually recommended approach:** Use a separate HTTP server block that redirects to HTTPS:

```nginx
# HTTP server - redirect only
server {
    listen 80;
    server_name localhost app.local;
    return 301 https://$host$request_uri;
}

# HTTPS server
server {
    listen 443 ssl;
    server_name localhost app.local;
    ssl_certificate /etc/nginx/ssl/server.crt;
    ssl_certificate_key /etc/nginx/ssl/server.key;
    # ... rest of config
}
```

### Step 3: Restrict Nginx Worker User

**Modify docker/nginx/default.conf:**

Add `user www-data;` at the top of the file, before any server blocks:

```
user www-data;

# HTTP — for localhost access
server {
    ...
}
```

### Step 3: Harden CSP (Config Change)

**Modify docker/nginx/default.conf:**

Replace the current CSP with a hardened policy:

```
add_header Content-Security-Policy "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'self';" always;
```

### Step 5: Restrict Host Port Mappings (docker-compose.yml)

**Modify docker-compose.yml** (create production-specific overrides or modify existing):

- Remove `5433:5432` postgres host port mapping (access via Docker DNS only)
- Remove `5173:5173` frontend host port mapping (behind nginx only)
- Keep `8000:80` and `443:SSL` nginx host port mappings (required entry points)

**Or, create docker-compose.prod.yml that overrides the service port mappings:**

```yaml
# docker-compose.prod.yml
services:
  postgres:
    ports: []  # No host port mapping in production
  frontend:
    ports: []  # No host port mapping in production
  nginx:
    ports:
      - "8000:80"
      - "443:443"
  ...
```

### Step 6: Trusted Proxy Restriction (Laravel config)

**Modify backend/.env** (already in Progress from Priority 1):

```
TRUSTED_PROXIES=127.0.0.1  # Restrict from *
```

Or in config/trustedproxy.php:
```php
'proxies' => ['127.0.0.1'],  # Only trust the nginx container
```

## 5. Verification

### Verification 1: HTTP→HTTPS Redirect

```bash
# After adding the redirect config and restarting nginx
curl -s -o /dev/null -w "%{http_code}" http://localhost/healthcheck.txt
# Expected: 301 (redirect) or 200 if already on HTTPS

# Or via HTTPS:
curl -s -o /dev/null -w "%{http_code}" https://localhost/healthcheck.txt
# Expected: 200
```

### Verification 2: Nginx Worker User

```bash
# Check nginx configuration
grep -n "user " /etc/nginx/conf.d/default.conf
# Expected: user www-data; (or whatever non-root user)

# Or verify via docker inspect if container is running
docker exec church_nginx cat /etc/nginx/conf.d/default.conf | grep "user "
```

### Verification 3: CSP Header

```bash
# Check the CSP header value
curl -I https://localhost/ 2>&1 | grep -i "content-security-policy"
# Expected: Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; ...

# Or verify the nginx config
grep -A1 "add_header Content-Security-Policy" /etc/nginx/conf.d/default.conf
```

### Verification 4: PostgreSQL Not Publicly Exposed

```bash
# Verify postgres port is NOT mapped to host
docker ps --filter "name=church_postgres" --format "{{.Ports}}"
# Expected: No 5433→5432 mapping, or it's documented as internal-only

# Or verify via docker network inspect
docker network inspect church_network --format '{{range .Containers}}{{.Name}} -> {{.IPAddr}}{{end}}'
```

### Verification 5: Nginx Configuration Syntax

```bash
# Test nginx config syntax
nginx -t -c /etc/nginx/conf.d/default.conf
# Expected: "test is successful"

# Or via docker
docker exec church_nginx nginx -t
```

## 6. External Dependencies / Blockers

| Requirement | Status | Blocking Action |
|-------------|--------|-----------------|
| SSL certificate files (/etc/nginx/ssl/) | ❌ Not verified | Cannot verify without accessing nginx container; certificate validity, expiry, CA signing unknown |
| Domain ownership / DNS for production TLS | ❌ Not configured | External action required (domain registration, DNS records, CA issuance) |
| Valid TLS certificates for production | ❌ Not verified | Requires Let's Encrypt, cert-manager, or commercial CA |
| Port 5433 removal (PostgreSQL host exposure) | ⚠️ Requires Docker compose reconfiguration | Docker daemon not available in this shell environment |
| Frontend port 5173 removal (host exposure) | ⚠️ Requires Docker compose reconfiguration | Same as above |
| nginx `user www-data` directive | ⚠️ Config change possible; verification blocked | Can write to config file; cannot restart nginx or inspect running process |
| HTTP→HTTPS redirect verification | ❌ Blocked | Requires running nginx with valid certs |
| CSP hardening verification | ⚠️ Config change possible; verification blocked | Can edit config file; cannot restart nginx or test headers |

**Summary of external blockers:** Docker daemon unavailable, SSL certificate files inaccessible, no production domain/certificates configured. Config changes can be written but runtime verification requires the Docker environment.

## 7. Priority 3 Status: DESIGNED ⚠️ — PENDING EXTERNAL VERIFICATION

**What's designed:**
- ✅ TLS cipher suite and protocol verification plan
- ✅ HTTP→HTTPS redirect design (separate HTTP server block redirecting to HTTPS)
- ✅ Nginx worker user restriction design (`user www-data;`)
- ✅ CSP hardening design (removing `'unsafe-inline'`, stricter policy)
- ✅ Host port mapping restriction design (remove 5433, remove 5173, keep nginx 80/443)
- ✅ Trusted proxy restriction design (`TRUSTED_PROXIES=127.0.0.1` instead of `*`)
- ✅ Reverse proxy trusted header handling design (set_real_ip_from, real_ip_header)
- ✅ SSL certificate verification procedure design (openssl x509 inspection)
- ✅ External dependency blockers precisely documented

**What requires external verification:**
- ❌ SSL certificate file existence and validity
- ❌ HTTP→HTTPS redirect behavior with valid certificates
- ❌ Nginx worker process user restriction (running process)
- ❌ CSP header delivery and browser enforcement
- ❌ PostgreSQL host port exposure status
- ❌ DNS/ domain configuration for production TLS

**External blockers documented:**
- Docker daemon not available
- SSL certificate files not accessible
- No production domain or TLS certificates configured
- Cannot restart nginx or test live headers

**Design is valid and implementable when:**
- Docker daemon is available
- SSL certificate files exist and are valid
- Production domain is owned and DNS is configured
- Nginx can be restarted and tested

**Next Priority:** Proceed to Phase 10 Priority 4 — PostgreSQL SSL and Network Isolation, noting that Priority 3 TLS/Network design is complete but pending external verification of certificate and nginx runtime behavior.