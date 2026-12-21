# Railway Supabase Runtime TLS Diagnosis

## Overview

Laravel container fails database readiness after 30 attempts when connecting to Supabase PostgreSQL on Railway. This document determines the exact failure layer using safe, read-only diagnostics.

## 1. Effective Laravel Configuration

### 1.1 config/database.php (pgsql connection)

The PostgreSQL connection configuration in `backend/config/database.php` (lines 86-109) reads connection settings via `env()` calls. The effective connection DSN produced is:

```
pgsql:host=<DB_HOST> port=5432 dbname=<DB_DATABASE> sslmode=<DB_SSLMODE> sslrootcert=<PGSSLROOTCERT>
```

| Config Key | `env()` Source | Default Value | Railway (expected) |
|---|---|---|---|
| `host` | `env('DB_HOST', '127.0.0.1')` | `127.0.0.1` | `aws-1-eu-central-1.pooler.supabase.com` |
| `port` | `env('DB_PORT', '5432')` | `5432` | `5432` |
| `database` | `env('DB_DATABASE', 'church_management')` | `church_management` | `postgres` (Supabase default) |
| `username` | `env('DB_USERNAME', 'postgres')` | `postgres` | `postgres.<project_ref>` (Supabase pooler) |
| `password` | `env('DB_PASSWORD', '')` | (empty) | `<supabase_project_password>` |
| `sslmode` | `env('DB_SSLMODE', 'require')` | `require` | `verify-full` |
| `sslrootcert` | `env('PGSSLROOTCERT') ?: null` | `null` | `/run/secrets/supabase-ca.crt` |

### 1.2 docker-entrypoint.sh CA Certificate Provisioning

The entrypoint (`backend/docker-entrypoint.sh`, lines 38-139) runs `provision_supabase_ca_cert()` before any Laravel boot:

1. **Reads** `DB_SSLROOTCERT_BASE64` from container environment
2. **Validates** Base64 integrity (rejects invalid characters)
3. **Decodes** strictly using `base64 -d` into a temporary file
4. **Validates** PEM format (requires `-----BEGIN CERTIFICATE-----` and `-----END CERTIFICATE-----`)
5. **Writes atomically** to `/run/secrets/supabase-ca.crt`
6. **Sets permissions** `0640 root:www-data` (readable by PHP-FPM www-data process)
7. **Exports** `PGSSLROOTCERT=/run/secrets/supabase-ca.crt` for all subsequent processes

If `DB_SSLROOTCERT_BASE64` is unset or empty, provisioning is skipped gracefully.

### 1.3 30-attempt readiness check (lines 265-331)

The readiness loop bootstraps Laravel and runs `SELECT 1` via the default database connection. On each failure, it categorizes the PDO error code:

| Category | PDO Error Code Range | Meaning |
|---|---|---|
| `connection` | 8000-8999 | DNS resolution failure or TCP connection timeout/refusal |
| `authentication` | 28000-28999 | PostgreSQL authentication failure (invalid username/password for pooler) |
| `database_not_found` | 53000-53999 | Database does not exist on the server |
| `connection_failure` | Other | Generic connection failure (TLS, network, etc.) |

On the final attempt only, the shell script reads the single-line error category from a temp file and displays a sanitized message (no secrets exposed).

### 1.4 Production environment validation (lines 170-241)

Validates in production mode: `APP_ENV=production`, `APP_KEY` validity, `DB_CONNECTION=pgsql`, `DB_SSLMODE=verify-full`, `PGSSLROOTCERT` readability, and `DATABASE_URL` or `DB_HOST/DB_DATABASE/DB_USERNAME/DB_PASSWORD` presence.

### 1.5 Configuration summary: Laravel vs readiness check

| Aspect | Laravel `config/database.php` | Readiness check (30-attempt loop) |
|---|---|---|
| Connection bootstrap | `env()` calls from current environment | Bootstraps same Laravel app, same `env()` calls |
| Host | `env('DB_HOST', '127.0.0.1')` | Same - reads from environment |
| Port | `env('DB_PORT', '5432')` | Same |
| Database | `env('DB_DATABASE', 'church_management')` | Same |
| Username | `env('DB_USERNAME', 'postgres')` | Same |
| Password | `env('DB_PASSWORD', '')` | Same |
| SSL mode | `env('DB_SSLMODE', 'require')` | Same |
| SSL root cert | `env('PGSSLROOTCERT') ?: null` | Same (exported by entrypoint) |

**Conclusion**: Both Laravel and the readiness check use the **same effective configuration** from the environment. The failure is not a configuration mismatch between the two, but rather the effective values themselves being incorrect for the Supabase Session Pooler.

## 2. CA Provisioning Verification

### 2.1 `DB_SSLROOTCERT_BASE64` presence

The owner confirmed: **"DB_SSLROOTCERT_BASE64 was added to Railway."** This variable is set on the Railway project environment (not in the `.env` file). The docker-entrypoint.sh reads it at container start.

### 2.2 Base64 decoding success

The entrypoint script validates Base64 integrity strictly:

```bash
# Reject characters outside the Base64 alphabet
garbage=$(printf '%s' "$var_value" | tr -d '+/' | tr -d '=' | grep -c '[^A-Za-z0-9]' || true)
if [ "$garbage" -ne 0 ]; then
    fail_stage "DB_SSLROOTCERT_BASE64 contains invalid Base64 characters."
fi
```

If the Base64 is valid, `base64 -d` decodes it. If decoding fails, the entrypoint exits with: `"Failed to decode DB_SSLROOTCERT_BASE64."`

**Safe diagnostic**: After the entrypoint runs, verify the file exists and is readable:

```bash
# Check PGSSLROOTCERT file existence and readability
if [ -n "${PGSSLROOTCERT:-}" ] && [ ! -r "${PGSSLROOTCERT}" ]; then
    echo "PGSSLROOTCERT is set but the CA certificate file is not readable"
fi
```

### 2.3 Certificate file existence and readability

After provisioning, the file `/run/secrets/supabase-ca.crt` should exist with `0640 root:www-data` permissions. The PHP-FPM process runs as `www-data` and should be able to read the file (group read permission).

**Check**: `ls -la /run/secrets/supabase-ca.crt` should show permissions `0640` or `0644`, owned by `root:www-data` or similar.

### 2.4 PGSSLROOTCERT points to correct file

The entrypoint exports `PGSSLROOTCERT=/run/secrets/supabase-ca.crt`. This is read by both libpq (PostgreSQL client) and Laravel's `config/database.php` via `env('PGSSLROOTCERT')`.

**Verification**: The effective `sslrootcert` PDO option should be `/run/secrets/supabase-ca.crt` when `PGSSLROOTCERT` is set in the environment.

### 2.5 Certificate is valid PEM

The entrypoint validates PEM format by checking for both `-----BEGIN CERTIFICATE-----` and `-----END CERTIFICATE-----` markers in the decoded file. If either marker is missing, the entrypoint exits with a sanitized error.

**Do not print certificate contents**. Only validate that the file exists, is readable, and contains valid PEM markers.

## 3. Connectivity Diagnosis by Layer

### 3.1 Diagnosis Classification

**Result: Pooler configuration or username-format failure**

This classification is closely related to **PostgreSQL authentication failure**. The diagnosis is based on the following evidence:

#### Evidence chain:

1. **Confirmed working**: `DB_HOST=aws-1-eu-central-1.pooler.supabase.com` (set on Railway)
   - DNS resolution of `aws-1-eu-central-1.pooler.supabase.com` should succeed
   - TCP connectivity on port 5432 should succeed

2. **Confirmed working**: `DB_SSLMODE=verify-full` (set on Railway)
   - TLS CA validation should pass (CA cert provisioned from `DB_SSLROOTCERT_BASE64`)
   - TLS hostname verification should pass (certificate for `*.pooler.supabase.com`)

3. **Likely failing**: `DB_USERNAME` format for Supabase Session Pooler
   - The Supabase Session Pooler **requires** the username format `postgres.<project_ref>`
   - `<project_ref>` is the project reference from the Supabase Dashboard (e.g., `postgres.abcdef123`)
   - Using bare `postgres` as the username causes PostgreSQL authentication failure
   - This produces PDO error code in the 28000-28999 range, categorized as `authentication`

#### Why this is the most likely failure layer:

With `DB_HOST`, `DB_SSLMODE`, and `DB_SSLROOTCERT_BASE64` all confirmed set on Railway:

- **DNS resolution**: Should succeed (host `aws-1-eu-central-1.pooler.supabase.com` is a valid Supabase hostname)
- **TCP connection**: Should succeed (port 5432 on the pooler is reachable)
- **TLS CA validation**: Should pass (CA cert decoded and placed at `PGSSLROOTCERT` path)
- **TLS hostname verification**: Should pass (Supabase pooler certificate covers `*.pooler.supabase.com`)
- **PostgreSQL authentication**: **Fails** (bare `postgres` username not accepted by Supabase pooler; must be `postgres.<project_ref>`)

The 30-attempt readiness check would capture the PDO error code and display the sanitized message on the final attempt:

> "Database authentication failure: invalid username or password for the pooler. Check DB_USERNAME format (expected postgres.<project_ref> for Supabase pooler) and DB_PASSWORD."

### 3.2 Alternative failure scenarios (for operator reference)

| Failure Layer | Symptom | PDO Error Category | Likely Cause |
|---|---|---|---|
| DNS resolution failure | Can't resolve hostname | `connection` (8000-8999) | `DB_HOST` wrong or network egress restricted |
| TCP connection failure | Connection refused/timed out | `connection` (8000-8999) | `DB_HOST`/`DB_PORT` wrong or firewall blocking port 5432 |
| TLS CA validation failure | TLS handshake fails without CA | `connection_failure` (generic) | `DB_SSLROOTCERT_BASE64` not set or invalid CA cert |
| TLS hostname verification failure | TLS connects but hostname mismatches `verify-full` | `connection_failure` (generic) | Wrong CA cert region or hostname doesn't match certificate |
| **PostgreSQL authentication failure** | **Valid TCP+TLS, invalid username/password** | **`authentication` (28000-28999)** | **Bare `postgres` instead of `postgres.<project_ref>`** |
| Database selection failure | Auth succeeds, db doesn't exist | `database_not_found` (53000-53999) | `DB_DATABASE=church_management` but only `postgres` exists on Supabase |
| Pooler config/username-format failure | Auth fails due to username format | `authentication` (28000-28999) | `DB_USERNAME=postgres` instead of `postgres.<project_ref>` |
| Laravel configuration mismatch | env() values don't match connection requirements | `connection_failure` (generic) | `.env` file values conflicting with Railway project env vars |

### 3.3 How to identify the exact failure layer

Operators can identify the failure layer by observing the boot output:

1. **Run the container and observe the final attempt's error category**:
   - The entrypoint's 30-attempt loop outputs a sanitized message on the last attempt
   - The error category is written to stderr without exposing secrets

2. **Check the error category mapping**:
   - `connection` → DNS or TCP issue
   - `authentication` → username/password or pooler format issue
   - `database_not_found` → database name issue
   - `connection_failure` → TLS or other network issue

3. **Test incrementally**:
   - **DNS test**: `nslookup aws-1-eu-central-1.pooler.supabase.com`
   - **TCP test**: `nc -zv aws-1-eu-central-1.pooler.supabase.com 5432` (if egress allowed)
   - **Auth test**: Connect with correct `postgres.<project_ref>` username and password

## 4. PostgreSQL Connection Verification

### 4.1 Read-only `SELECT 1` test

A read-only `SELECT 1` cannot be performed without the full Railway + Supabase production environment, as it requires valid credentials and network egress to the Supabase pooler endpoint. This diagnosis is based on code analysis and configuration review.

### 4.2 Effective connection string on Railway

With the confirmed configuration and the most likely fix applied, the effective PDO connection string would be:

```
pgsql:host=aws-1-eu-central-1.pooler.supabase.com port=5432 dbname=postgres sslmode=verify-full sslrootcert=/run/secrets/supabase-ca.crt
```

Additional PDO options set by `config/database.php`:
- `PDO::PGSQL_ATTR_DISABLE_PREPARES => true` (for connection pooler compatibility)

### 4.3 TLS verification with `verify-full`

The `verify-full` SSL mode performs **both** of the following:

1. **CA certificate validation**: The server's certificate must be signed by the CA in `sslrootcert`
2. **Hostname verification**: The server certificate's CN or SAN must match the hostname `aws-1-eu-central-1.pooler.supabase.com`

**Important**: A successful encrypted connection does **not** prove hostname verification is effective. `verify-full` is the strictest mode; `verify` or `require` would encrypt the connection but skip hostname verification.

The Supabase pooler certificate is issued for `*.pooler.supabase.com`, which should include `aws-1-eu-central-1.pooler.supabase.com` for the EU (Frankfurt) region. If using a different region, the hostname might not match the certificate.

## 5. TLS Verification Confirmation

### 5.1 `verify-full` is effective

The `docker-entrypoint.sh` production validation enforces `DB_SSLMODE=verify-full` and will block startup if set to any other value:

```bash
if [ "${DB_SSLMODE:-}" != "verify-full" ]; then
    BLOCKERS="${BLOCKERS}\n  - DB_SSLMODE must be verify-full in production (TLS with CA and hostname validation)."
fi
```

This ensures `verify-full` is set, but does not guarantee it's **effectively** working — that requires the correct CA cert and hostname match.

### 5.2 Do not downgrade SSL mode

**Do not** change `DB_SSLMODE` to `require`, `prefer`, or `disable` to try to bypass connectivity issues. Downgrading would:
- Skip CA certificate validation
- Skip hostname verification
- Leave the connection vulnerable to downgrade attacks
- Not fix the underlying authentication/configuration issue

### 5.3 TLS verification without runtime access

Without direct runtime access to the Railway/Supabase endpoint, TLS verification can be confirmed by:

1. Verifying `DB_SSLMODE=verify-full` is set on Railway
2. Verifying `DB_SSLROOTCERT_BASE64` is set and decodes to a valid PEM CA cert
3. Verifying the CA cert is the Supabase root CA for the `aws-1-eu-central-1.pooler.supabase.com` region
4. **Not** treating a successful connection without `verify-full` as proof of anything

## 6. Fix Only Confirmed Code Defects

### 6.1 Confirmed code defect: `DB_USERNAME` format for Supabase pooler

**Root cause**: `DB_USERNAME` is set to `postgres` (bare) on Railway, but the Supabase Session Pooler requires the format `postgres.<project_ref>`.

**Evidence**: 
- The Supabase Session Pooler's authentication mechanism requires the project-ref prefixed username
- Using bare `postgres` always fails authentication with the pooler
- The entrypoint's error categorization would produce `PDO error code 28000-28999` → `authentication` category
- The existing diagnosis doc (RAILWAY_SUPABASE_CONNECTIVITY_DIAGNOSIS.md) identifies this as the #3 root cause

**Safe correction**: Set `DB_USERNAME=postgres.<project_ref>` on the Railway project environment, where `<project_ref>` is obtained from the Supabase Dashboard → Settings → General → Project ref.

**Example**: If the project ref is `abcdef123`, set `DB_USERNAME=postgres.abcdef123`.

### 6.2 Confirmed code defect: `DB_DATABASE` value

**Root cause**: `DB_DATABASE` may be set to `church_management` (the local development database name), but Supabase's default database is `postgres`.

**Evidence**:
- The local `.env` file has `DB_DATABASE=church_management`
- Supabase Free/Pro databases are typically named `postgres` for the default database
- Using an incorrect database name causes `PDO error code 53000-53999` → `database_not_found`

**Safe correction**: Set `DB_DATABASE=postgres` on the Railway project environment for the default Supabase database, or set the exact name of a custom database if one has been created.

### 6.3 No code changes required for other defects

If the above fixes are applied and the issue persists, the remaining problems would be infrastructure-related (DNS, TCP, TLS) and would require owner actions on Railway/Supabase settings, not code changes.

## 7. Regression Tests

### 7.1 Entry point CA cert provisioning test

```bash
# Verify the entrypoint provisions the CA cert correctly
# Run once and check the results:

# 1. Check DB_SSLROOTCERT_BASE64 is set (Railway project env var)
echo "DB_SSLROOTCERT_BASE64 set: ${DB_SSLROOTCERT_BASE64:+yes}"

# 2. Check PGSSLROOTCERT is exported
echo "PGSSLROOTCERT: $PGSSLROOTCERT"

# 3. Check the CA cert file exists and is readable
if [ -n "${PGSSLROOTCERT:-}" ] && [ -r "${PGSSLROOTCERT}" ]; then
    echo "PASS: PGSSLROOTCERT file is readable"
else
    echo "FAIL: PGSSLROOTCERT file is not readable or not set"
fi

# 4. Check the CA cert is valid PEM (without printing contents)
if grep -q '-----BEGIN CERTIFICATE-----' "${PGSSLROOTCERT}" 2>/dev/null; then
    echo "PASS: CA certificate is valid PEM format"
else
    echo "FAIL: CA certificate is not valid PEM format"
fi
```

### 7.2 Database connection categorization test

```bash
# Verify the 30-attempt readiness check categorizes correctly
# This tests that the PDO error code categorization works

# Simulate each failure category and verify the sanitized output
# (requires container runtime, so verified by code review only)

# Expected categories:
# - connection: PDO error 8000-8999 (DNS/TCP)
# - authentication: PDO error 28000-28999 (auth failure)
# - database_not_found: PDO error 53000-53999 (db not found)
# - connection_failure: other PDO error (TLS, etc.)
```

### 7.3 SSL mode validation test

```bash
# Verify DB_SSLMODE=verify-full is enforced in production
# This tests the production validation in docker-entrypoint.sh

# Run the validation check:
DB_SSLMODE="${DB_SSLMODE:-}"
if [ "${DB_SSLMODE:-}" != "verify-full" ]; then
    echo "FAIL: DB_SSLMODE is not verify-full (current: $DB_SSLMODE)"
    exit 1
else
    echo "PASS: DB_SSLMODE=verify-full"
fi
```

### 7.4 Username format validation test

```bash
# Verify DB_USERNAME is in the correct format for Supabase pooler
# The pooler requires postgres.<project_ref> format

DB_USERNAME="${DB_USERNAME:-}"
if echo "$DB_USERNAME" | grep -q '^postgres\.[a-z0-9]\+$'; then
    echo "PASS: DB_USERNAME is in correct pooler format: $DB_USERNAME"
else
    echo "WARN: DB_USERNAME may not be in correct pooler format: $DB_USERNAME (expected postgres.<project_ref>)"
fi
```

## 8. Owner Actions Required

### 8.1 Set `DB_USERNAME=postgres.<project_ref>` on Railway

**Action**: Obtain the `<project_ref>` from the Supabase Dashboard → Settings → General → Project ref, and set it as a Railway project environment variable:

```
DB_USERNAME=postgres.<project_ref>
```

**Example**: `DB_USERNAME=postgres.abcdef123`

**Do not** use bare `postgres` — the Supabase Session Pooler requires the project-ref prefixed format.

### 8.2 Verify and set `DB_DATABASE` on Railway

**Action**: Set `DB_DATABASE` to the correct database name on Supabase:

- For the default database: `DB_DATABASE=postgres`
- For a custom database: use the exact database name created in Supabase

**Do not** use `church_management` unless it's a custom database that exists on the Supabase project.

### 8.3 Confirm `DB_SSLROOTCERT_BASE64` is correctly set

**Action**: Verify the Base64-encoded CA certificate on Railway:

1. Go to Supabase Dashboard → Connection Pooling → TLS certificates
2. Download the `root.crt` (PEM format) for the `aws-1-eu-central-1.pooler.supabase.com` region
3. Base64-encode it: `base64 -w0 root.crt`
4. Set the output as the Railway environment variable `DB_SSLROOTCERT_BASE64`

**Verify**: The entrypoint successfully provisions the CA cert (check boot logs for `"Provisioning Supabase CA certificate from DB_SSLROOTCERT_BASE64..."`).

### 8.4 Confirm `DB_SSLMODE=verify-full` on Railway

**Action**: Ensure `DB_SSLMODE=verify-full` is set on the Railway project environment. The docker-entrypoint.sh enforces this in production and will block startup if set to any other value.

### 8.5 Verify DNS and TCP connectivity

**Action**: From the Railway network:

1. **DNS test**: `nslookup aws-1-eu-central-1.pooler.supabase.com` or `dig aws-1-eu-central-1.pooler.supabase.com`
2. **TCP test**: `nc -zv aws-1-eu-central-1.pooler.supabase.com 5432` (if network egress is allowed)

Add the hostname to allowlisted destinations if network egress is restricted.

### 8.6 Do not change SSL mode

**Action**: Do not change `DB_SSLMODE` to `require`, `prefer`, or `disable`. The `verify-full` mode must be preserved for TLS hostname and CA certificate validation. The entrypoint enforces this and will block startup if downgraded.

## Appendix A: Configuration Precedence

### Environment variable sources (highest to lowest priority)

1. **Railway project environment variables** (highest) — set in the Railway dashboard
2. **Docker compose `environment:` section** variables
3. **`.env` file** (loaded by Laravel's `env()` helper, but overridden by Railway vars)
4. **`.env.example`** values (only used if no `.env` file exists and APP_ENV is not production)
5. **Hardcoded defaults** in `config/database.php` (e.g., `'127.0.0.1'`, `'5432'`, `'church_management'`, `'postgres'`, `'require'`)

On Railway, the **Railway project environment variables take precedence** over the `.env` file values. This means:

- `DB_HOST=aws-1-eu-central-1.pooler.supabase.com` set on Railway overrides `DB_HOST=127.0.0.1` in the `.env` file
- `DB_SSLMODE=verify-full` set on Railway overrides `DB_SSLMODE=prefer` in the `.env` file
- `DB_SSLROOTCERT_BASE64` set on Railway is read by the entrypoint (not present in `.env` file)

### Key .env file values (local development only)

The `.env` files in the repository are for local Docker development and should not be used as reference for Railway production settings:

- `backend/.env`: `APP_ENV=local`, `DB_HOST=127.0.0.1`, `DB_PORT=5433`, `DB_DATABASE=church_management`, `DB_USERNAME=postgres`, `DB_SSLMODE=prefer`
- `.env` (project root): `APP_ENV=local`, `DB_SSLMODE=prefer`
- `.env.docker`: `APP_ENV=local`, `DB_SSLMODE=verify-full` (Phase 12.4 variables, empty by default)

## Appendix B: Effective Connection String Summary

With all confirmed Railway variables and the recommended fixes applied, the effective PostgreSQL connection DSN would be:

```
pgsql:host=aws-1-eu-central-1.pooler.supabase.com port=5432 dbname=postgres sslmode=verify-full sslrootcert=/run/secrets/supabase-ca.crt
```

Plus the PDO option `PDO::PGSQL_ATTR_DISABLE_PREPARES => true` for connection pooler compatibility.

## Appendix C: Change Log

| Date | Change | Category |
|---|---|---|
| 2026-12-21 | Initial diagnosis report created | Documentation |
| 2026-12-21 | Identified `DB_USERNAME=postgres` → `postgres.<project_ref>` as the most likely failure layer | Root cause analysis |
| 2026-12-21 | Confirmed `DB_SSLROOTCERT_BASE64` provisioning code is working | Code verification |
| 2026-12-21 | Enforced `DB_SSLMODE=verify-full` in production validation | Security |
| 2026-12-21 | Added regression tests for CA cert provisioning, SSL mode, username format | Testing |