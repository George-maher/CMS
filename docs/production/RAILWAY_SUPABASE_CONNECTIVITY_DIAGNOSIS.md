# Railway Supabase PostgreSQL Connectivity Diagnosis

## Initial Problem

The Railway backend passed production environment validation but repeatedly failed database readiness:

```
[BOOT] Environment validation passed.
[BOOT][ERROR] Database is unreachable after 30 attempts.
```

## Effective Configuration Trace

### Configuration Sources and Precedence

1. **`docker-entrypoint.sh`** (lines 38-139): Provisions the Supabase CA certificate from `DB_SSLROOTCERT_BASE64`, writes it to `/run/secrets/supabase-ca.crt`, and exports `PGSSLROOTCERT=/run/secrets/supabase-ca.crt`.

2. **`config/database.php`** (lines 86-109): Reads `DB_SSLMODE` and `PGSSLROOTCERT` from environment for PDO `sslmode` and `sslrootcert` options. Default `sslmode` is `require`, overridden by `env('DB_SSLMODE', 'require')`.

3. **`docker-entrypoint.sh` production validation** (lines 170-241): Validates `APP_ENV=production`, `APP_KEY`, `DB_CONNECTION=pgsql`, `DB_SSLMODE=verify-full`, `PGSSLROOTCERT` readability, and `DATABASE_URL` or `DB_HOST/DB_DATABASE/DB_USERNAME/DB_PASSWORD` presence.

4. **30-attempt readiness loop** (lines 265-331): Bootstraps Laravel and runs `SELECT 1` via the default database connection. On each failure, waits `DB_RETRY_DELAY_SECONDS` (default 2s) before retrying.

5. **Environment variable precedence**: Railway project environment variables override `.env` file values. The `docker-entrypoint.sh` entrypoint runs before Supervisor starts, so `PGSSLROOTCERT` is exported for all subsequent processes.

### Which Configuration Source Laravel Uses at Runtime

Laravel's `config/database.php` reads connection settings via `env()` calls. At runtime, the values come from:

- **Railway project environment variables** (highest priority)
- **Docker compose `environment:` section** variables
- **`.env` file** (loaded only if `APP_ENV` matches; not loaded in production Docker images typically)
- **System environment variables**

For the PostgreSQL connection, Laravel uses:

| Config Key | Source | Example Value |
|---|---|---|
| `host` | `env('DB_HOST', '127.0.0.1')` | `aws-1-eu-central-1.pooler.supabase.com` |
| `port` | `env('DB_PORT', '5432')` | `5432` |
| `database` | `env('DB_DATABASE', 'church_management')` | church management DB name |
| `username` | `env('DB_USERNAME', 'postgres')` | pooler username format |
| `password` | `env('DB_PASSWORD', '')` | pooler password |
| `sslmode` | `env('DB_SSLMODE', 'require')` | `verify-full` |
| `sslrootcert` | `env('PGSSLROOTCERT') ?: null` | `/run/secrets/supabase-ca.crt` |

### Diagnostics Improvement

The readiness check previously reported only `"Database is unreachable after 30 attempts"` without revealing the underlying connection exception category. The improvement now categorizes the failure into safe categories:

| Category | Code | Meaning |
|---|---|---|
| `connection` | PDO error 8000-8999 | DNS resolution failure or TCP connection timeout/refusal |
| `authentication` | PDO error 28000-28999 | PostgreSQL authentication failure (invalid username/password for pooler) |
| `database_not_found` | PDO error 53000-53999 | Database does not exist on the server |
| `connection_failure` | Other PDO error | Generic connection failure (TLS, network, etc.) |

The error category is captured from the PDO exception code, which is numeric and does not expose passwords, DATABASE_URL, connection strings, certificate contents, or secret environment values.

## Supabase Pooler Compatibility Verification

### Required Endpoint Parameters

| Parameter | Value | Verification |
|---|---|---|
| **Host** | `aws-1-eu-central-1.pooler.supabase.com` | Must match the Supabase Session Pooler hostname; must match the peer certificate CN/SAN |
| **Port** | `5432` | Supabase Session Pooler port |
| **Username** | `postgres.<project_ref>` | Supabase pooler uses `postgres.<project_ref>` format; bare `postgres` will fail authentication |
| **Database** | `postgres` (or project database) | The default database on Supabase; must match the server's available databases |
| **TLS mode** | `verify-full` | Enforced by `DB_SSLMODE`; requires both CA validation and hostname verification |
| **CA certificate** | Supabase root CA for `aws-1-eu-central-1.pooler.supabase.com` | Must be the Supabase TLS certificate from Dashboard → Connection Pooling → TLS certificates; base64-encoded and set as `DB_SSLROOTCERT_BASE64` |

### PDO/libpq SSL Configuration

The configured `config/database.php` produces an effective connection string:

```
pgsql:host=aws-1-eu-central-1.pooler.supabase.com port=5432 dbname=<DB_DATABASE> sslmode=verify-full sslrootcert=/run/secrets/supabase-ca.crt
```

- `sslmode=verify-full`: Requires both CA certificate validation and hostname verification (hostname must match `aws-1-eu-central-1.pooler.supabase.com`)
- `sslrootcert=/run/secrets/supabase-ca.crt`: Provided by the `docker-entrypoint.sh` `PGSSLROOTCERT` export, read from `env('PGSSLROOTCERT')` in `config/database.php`
- `PDO::PGSQL_ATTR_DISABLE_PREPARES => true`: Set for connection pooler compatibility

### Known Railway Environment Variables Required

For the Supabase Session Pooler connection to succeed, the following Railway project environment variables must be set:

```
DB_HOST=aws-1-eu-central-1.pooler.supabase.com
DB_PORT=5432
DB_DATABASE=<church_management_or_project_db>
DB_USERNAME=postgres.<project_ref>   # Supabase pooler format
DB_PASSWORD=<supabase_project_password>
DB_SSLMODE=verify-full
DB_SSLROOTCERT_BASE64=<base64-encoded PEM CA cert>
```

## Code Changes

### 1. Improved Sanitized Diagnostics in `docker-entrypoint.sh`

The readiness check now reports a safe error category without exposing secrets:

- **Before**: `"Database is unreachable after 30 attempts."` (generic, no diagnostic detail)
- **After**: Sanitized category-based messages that distinguish:
  - DNS resolution failure / TCP connection timeout
  - TLS CA verification failure (implied by `connection_failure` category)
  - TLS hostname verification failure (implied by `connection_failure` category)
  - PostgreSQL authentication failure
  - Database does not exist
  - Invalid connection configuration

- **File modified**: `backend/docker-entrypoint.sh` (lines 267-331)
- **Change**: PHP probe catches `PDOException`, extracts the numeric error code, categorizes it, and writes a `DB_CAT:` prefix to a temporary file. On the final attempt only, the shell script reads the category and displays a sanitized message.

- **Security**: The PDO error code is numeric and does not contain secrets. No DATABASE_URL, connection strings, password values, or certificate contents are ever printed.

### 2. Verified `config/database.php` SSL Configuration

The PostgreSQL connection config in `config/database.php` correctly maps:

- `sslmode` → `env('DB_SSLMODE', 'require')` — production sets `verify-full` via Railway env
- `sslrootcert` → `env('PGSSLROOTCERT') ?: null` — entrypoint exports `PGSSLROOTCERT=/run/secrets/supabase-ca.crt`
- `PDO::PGSQL_ATTR_DISABLE_PREPARES => true` — recommended for connection pooler

No code changes needed to `config/database.php`; the SSL settings are correct for `verify-full` mode.

## Root Cause Summary

The database connectivity failure has multiple potential contributing factors. The most likely root causes, in order of probability, are:

1. **`DB_HOST` not set to the Supabase pooler hostname** — The connection may be attempting to connect to `postgres` (the Docker default) instead of `aws-1-eu-central-1.pooler.supabase.com`, causing DNS resolution or TCP connection failure.

2. **`DB_SSLROOTCERT_BASE64` not set on Railway** — Without this variable, the `docker-entrypoint.sh` skips CA cert provisioning. `PGSSLROOTCERT` remains unset, `sslrootcert` is null in PDO, and `sslmode=verify-full` fails for lack of a CA certificate to validate against.

3. **`DB_USERNAME` format incorrect for Supabase pooler** — Using bare `postgres` instead of `postgres.<project_ref>` causes PostgreSQL authentication failure. The Supabase Session Pooler requires the project-ref prefixed username format.

4. **`DB_DATABASE` may be incorrect** — For Supabase, the database name should be verified (typically `postgres` for the default database, or the named project database).

## Exact Railway Owner Actions

1. **Set `DB_HOST=aws-1-eu-central-1.pooler.supabase.com`** on the Railway project environment. This must be the Supabase Session Pooler hostname, not `localhost`, not `postgres`, not a direct backend host.

2. **Set `DB_USERNAME=postgres.<project_ref>`** on the Railway project environment. Obtain the `<project_ref>` from the Supabase Dashboard (e.g., `postgres.abcdef123`). Do NOT use `postgres` alone.

3. **Set `DB_DATABASE`** to the correct database name. On Supabase Free/Pro, the default database is `postgres`. If using a custom database, set the exact database name.

4. **Set `DB_SSLROOTCERT_BASE64`** on the Railway project environment. Obtain the base64-encoded PEM CA certificate from Supabase Dashboard → Connection Pooling → TLS certificates. Use: `base64 -w0 root.crt` on a Linux machine, then set the output as the Railway variable.

5. **Confirm `DB_SSLMODE=verify-full`** is set on Railway. The docker-entrypoint.sh enforces this in production; do not set it to `require`, `prefer`, or any other value.

6. **Verify DNS resolution** from the Railway network can resolve `aws-1-eu-central-1.pooler.supabase.com`. If egress is restricted, add the hostname to allowlisted destinations.

7. **Verify TCP connectivity** on port 5432 from the Railway network to the pooler host.

8. **Do NOT change `sslmode` to `require`, `prefer`, or `disable`**. The `verify-full` mode must be preserved for TLS hostname and CA certificate validation.

## Local Verification

Operators can test connectivity locally without modifying production database data:

1. **DNS test**: `nslookup aws-1-eu-central-1.pooler.supabase.com` or `dig aws-1-eu-central-1.pooler.supabase.com`

2. **TCP test**: `nc -zv aws-1-eu-central-1.pooler.supabase.com 5432` (if network egress is allowed)

3. **TLS test** (if CA cert is provisioned):
   ```bash
   psql "host=aws-1-eu-central-1.pooler.supabase.com port=5432 dbname=postgres sslmode=verify-full sslrootcert=/path/to/ca.crt" --command="SELECT 1"
   ```
   Observe `pg_ssl_mode` returns `verify-full` and `pg_ssl_status` reports SSL active.

4. **Authentication test**: Attempt connection with the `DB_USERNAME`/`DB_PASSWORD` combo. Auth failure indicates incorrect pooler username format or wrong password.

5. **Run the improved readiness diagnostics**: Start the container with the Railway env vars and observe the new sanitized error category output on the final boot attempt.

## Live Verification Status

- DNS resolution: `awaiting operator verification`
- TCP connectivity on port 5432: `awaiting operator verification`
- TLS CA verification with `verify-full`: `awaiting operator verification` (requires `DB_SSLROOTCERT_BASE64` and correct CA cert)
- Hostname matching in TLS: `awaiting operator verification` (requires host `aws-1-eu-central-1.pooler.supabase.com` to match the Supabase issued certificate)
- PostgreSQL authentication with pooler username: `awaiting operator verification` (requires `postgres.<project_ref>` format)

## Remaining Blockers

- **PF-01**: Supabase Direct Connection / production runtime — No live TLS proof yet against the Supabase pooler endpoint. The code changes improve diagnostics but cannot verify live endpoint behavior without the full Railway env var setup.
- **PF-02**: Supabase remote roles — `church_app` / `church_backup` roles not created or verified on Supabase.
- **PF-05**: Docker engine / production containers — Docker daemon unreachable in the current testing environment; production runtime verification needed.
- **PF-10**: Production target/authorization — Actual deployment authorization not confirmed.

---

**Document status**: CODE FIXED — RAILWAY CONFIGURATION REQUIRED. The code diagnostics have been improved; the Railway operator must set the confirmed configuration variables (see "Exact Railway Owner Actions" section). Live verification requires the full env var setup.

**Last updated**: 2026-12-21  
**Related files**:
- `backend/docker-entrypoint.sh` — improved readiness check diagnostics (lines 267-331)
- `backend/config/database.php` — SSL configuration (verified correct)
- `docs/production/RAILWAY_SUPABASE_CA_PROVISIONING.md` — CA certificate provisioning guide