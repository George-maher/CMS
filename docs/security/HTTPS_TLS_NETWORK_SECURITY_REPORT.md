# HTTPS/TLS & Network Security Report

**Audit Date:** 2026-12-17
**Project:** Church Management System
**Network Infrastructure:** Nginx reverse proxy (Docker) + Bridge network

## 1. TLS/SSL Configuration

### Nginx HTTPS Server Block
| Parameter | Value | Status |
|-----------|-------|--------|
| Listen port | 443 ssl | ✅ |
| SSL Certificate | `/etc/nginx/ssl/server.crt` | ⚠️ Path referenced, not verified |
| SSL Certificate Key | `/etc/nginx/ssl/server.key` | ⚠️ Path referenced, not verified |
| SSL Protocols | TLSv1.2 TLSv1.3 | ✅ Modern |
| SSL Ciphers | HIGH:!aNULL:!MD5 | ✅ Strong (excludes MD5) |
| SSL Preference | server ciphers on | ✅ Server controls order |
| SSL Session Cache | shared:SSL:10m | ✅ Standard |
| SSL Session Timeout | 10m | ✅ Standard |
| HSTS | max-age=31536000; includeSubDomains; preload | ✅ Excellent |

### ⚠️ Critical: SSL Certificate Verification
- **Certificate paths referenced** in nginx default.conf
- **Actual certificate files not verified** during this audit
- **Risk:** Certificates may be:
  - Self-signed (acceptable for internal testing, not production)
  - Expired (would break all HTTPS access)
  - Missing (nginx would fail to start)
  - Using default weak keys
- **Requirement:** Verify certificate validity, expiry, and CA signing

### SSL/TLS Best Practices Compliance
| Requirement | Status | Notes |
|-------------|--------|-------|
| TLS 1.2+ only | ✅ | TLSv1.3 enabled |
| Weak cipher exclusion | ✅ | !aNULL:!MD5 |
| Session resumption | ✅ | 10m cache/timeout |
| HSTS preload | ✅ | Max age 1 year |
| OCSP stapling | ❌ Not configured | Not in nginx config |
| Perfect Forward Secrecy | ⚠️ Possible | Depends on DH parameters (not explicitly configured) |
| Certificate transparency | ❌ Not verified | No evidence of CT logging |

## 2. HTTP Security Headers

### Header Compliance (Both HTTP 80 & HTTPS 443)

| Header | Value | Compliance | Notes |
|--------|-------|------------|-------|
| X-Frame-Options | SAMEORIGIN | ✅ | Prevents clickjacking |
| X-Content-Type-Options | nosniff | ✅ | Prevents MIME sniffing |
| X-XSS-Protection | 1; mode=block | ✅ | Legacy XSS protection |
| Referrer-Policy | strict-origin-when-cross-origin | ✅ | Balanced referrer leakage |
| Permissions-Policy | camera=(), microphone=(), geolocation=(), interest-cohort=() | ✅ | Restricts device access |
| Content-Security-Policy | default-src 'self'; script-src 'self' https://www.google.com; style-src 'self' 'unsafe-inline'; img-src 'self' data: https://*; font-src 'self'; connect-src 'self'; frame-ancestors 'self' | ✅ | Comprehensive but allows inline (risk) |

### CSP Analysis
- **Positive:** `default-src 'self'` restricts most resources
- **Positive:** `script-src 'self' https://www.google.com` allows Google APIs
- **Positive:** `frame-ancestors 'self'` prevents iframe embedding from other origins
- **⚠️ Concern:** `'unsafe-inline'` allowed in style-src and script-src - could enable XSS attacks if not carefully controlled
- **⚠️ Concern:** `data:` scheme in img-src could be exploited for data exfiltration

## 3. Network Topology & Isolation

### Docker Network Configuration
| Network | Driver | Scope | Communication |
|---------|--------|-------|---------------|
| `church_network` | bridge | Internal | Inter-container only |

### Published Ports (Host Exposure)
| Service | Host Port | Container Port | Purpose | Risk |
|---------|-----------|----------------|---------|------|
| postgres | 5433 | 5432 | Database API | ⚠️ Host conflict risk |
| nginx | 8000 | 80 | HTTP reverse proxy | ✅ Required |
| frontend | 5173 | 5173 | Vite dev server | ✅ Development only |

### ⚠️ Host Port Exposure Risks
- **PostgreSQL 5433:** May conflict with host PostgreSQL installations
- **Frontend 5173:** Development only; must be behind nginx in production
- **Nginx 8000:** Entry point; must be reverse proxy in production

### Internal Communication
- **app→postgres:** Via Docker DNS hostname `postgres` ✅
- **nginx↔app:** Via internal container networking ✅
- **frontend↔nginx:** Via proxy `/api` → nginx ✅
- **No external network access** beyond published ports ✅

### ✅ Positive Network Findings
- Bridge network isolation prevents accidental external exposure
- All inter-service communication occurs within Docker network
- No host-level port bindings that expose internal services
- Nginx provides the only external entry point

## 4. Recommended Security Improvements

### SSL/TLS Hardening
1. **Verify SSL certificates:** Check `/etc/nginx/ssl/server.crt` and `server.key`
   - Validity period
   - CA signing (prefer CA-signed over self-signed)
   - Key strength (at least 2048-bit RSA or ECDSA)
2. **Enable OCSP stapling:**
   ```
   ssl_stapling on;
   ssl_stapling_verify on;
   ssl_trusted_certificate /etc/nginx/ssl/ca-bundle.crt;
   ```
3. **Configure DH parameters** for forward secrecy:
   - Generate: `openssl dhparam -out /etc/nginx/ssl/dhparams.pem 2048`
   - Add to nginx: `ssl_dhparam /etc/nginx/ssl/dhparams.pem;`
4. **Force HTTPS redirect** from HTTP to HTTPS:
   ```
   if ($scheme = "http") {
       return 301 https://$host$request_uri;
   }
   ```

### Network Hardening
1. **Remove host port mapping for PostgreSQL** if host has PostgreSQL:
   - Publish only within Docker network, not to host
   - Or use different host port that won't conflict
2. **Restrict frontend port** in production:
   - Remove `5173:5173` mapping
   - Frontend should only be accessible via nginx
3. **Implement network policies** if using Kubernetes (not Docker Compose)

### Header & CSP Hardening
1. **Consider removing `'unsafe-inline'`** from CSP - move to external files
2. **Add base-uri 'self'** to prevent base tag injection
3. **Add form-action 'self'** to prevent form submission hijacking
4. **Consider strict CSP** for production:
   ```
   default-src 'self';
   script-src 'self';
   style-src 'self';
   img-src 'self' data:;
   ```

## 5. HTTPS/TLS & Network Security Status: CONDITIONAL GO

### Pass
- ✅ TLS 1.2 and 1.3 supported
- ✅ Strong cipher suite (HIGH:!aNULL:!MD5)
- ✅ HSTS with preload enabled
- ✅ Comprehensive security headers (both HTTP and HTTPS)
- ✅ Permissions-Policy restricts device access
- ✅ Bridge network isolation
- ✅ No external exposure beyond intended ports

### Fail
- ❌ SSL certificate validity NOT verified
- ❌ OCSP stapling not configured
- ❌ DH parameters not explicitly configured (may weaken PFS)
- ❌ No HTTP→HTTPS redirect configuration
- ❌ Host port 5433 may conflict with host PostgreSQL

### Conditional
- ⚠️ CSP allows `'unsafe-inline'` - review for production
- ⚠️ Header configuration is identical for HTTP and HTTPS - may need stricter HTTPS-only headers
- ⚠️ Certificate paths exist but not audited for production validity

### Required Actions
1. **Verify SSL certificate validity and CA signing** before production
2. **Enable OCSP stapling** for better TLS performance and trust
3. **Configure DH parameters** for perfect forward secrecy
4. **Add HTTP→HTTPS redirect** configuration
5. **Restrict host port mappings** for production deployment
6. **Review CSP** to minimize `'unsafe-inline'` usage

### Production Decision Required
**CONDITIONAL GO** pending SSL certificate verification and additional hardening steps.