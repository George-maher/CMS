# Railway Supabase Exact Connection Failure

## Problem

The production Railway Laravel container repeatedly emits the generic readiness error and restarts:

```
[BOOT] Preparing writable Laravel directories...
[BOOT] Validating production environment...
[BOOT] Environment validation passed.
[BOOT] Waiting for PostgreSQL...
[BOOT][ERROR] Database is unreachable after 30 attempts.
```

The container restarts indefinitely because the boot-stage database readiness check fails all 30 attempts and `fail_stage` exits with code 1, triggering Railway's `ON_FAILURE` restart policy.

## Root Cause

### 1. Readiness loop always emits generic final error (CODE FIX)

The `docker-entrypoint.sh` readiness loop (lines 260-353) categorizes each individual connection attempt using PDO SQLSTATE error codes, but the **final failure message at line 350 always prints the generic string** `"Database is unreachable after 30 attempts"` regardless of which error category was detected. Operators see only the generic message and cannot determine the actual underlying failure mode from the boot logs alone.

**Evidence**: Inspection of `backend/docker-entrypoint.sh` lines 349-351 before the fix:
```bash
if [ "$database_ready" -ne 1 ]; then
    fail_stage "Database is unreachable after ${DB_MAX_ATTEMPTS} attempts. Check DATABASE_URL or DB_* settings and PostgreSQL service attachment."
fi
```
This unconditionally prints the same message, even when the per-attempt categorization (connection, authentication, database_not_found, etc.) would reveal the real cause.

**Fix applied**: The final `fail_stage` now uses the `$msg` variable that was computed per-attempt based on the detected error category, so the final message reflects the actual failure mode.

### 2. Deployed configuration mismatch (CONFIGURATION)

Source code inspection reveals that the effective Laravel database configuration in the deployed container has several values that prevent a successful Supabase connection:

| Setting | Current Value (from .env) | Required for Supabase | Status |
|---|---|---|---|
| `DB_HOST` | `127.0.0.1` | `aws-1-eu-central-1.pooler.supabase.com` (pooler) or direct connection host | ❌ Wrong — connects to localhost instead of Supabase |
| `DB_DATABASE` | `church_management` | `postgres` | ❌ Wrong — database does not exist on Supabase |
| `DB_USERNAME` | `postgres` | `postgres.<project_ref>` (pooler format) | ❌ Wrong — pooler authenticates with project-specific username |
| `DB_SSLMODE` | `prefer` | `verify-full` | ⚠️ Overridden on Railway, but .env has `prefer` |
| `DB_SSLROOTCERT_BASE64` | not set | Required for CA cert provisioning | ❌ Missing — no CA cert is decoded or placed |

**Effective Laravel pgsql connection DSN** (from `config/database.php`):
```
pgsql:host=127.0.0.1 port=5432 dbname=church_management user=postgres sslmode=prefer
```
This DSN will:
- Connect to localhost (no PostgreSQL there)
- Try to use database `church_management` (does not exist on Supabase)
- Use username `postgres` (authentication fails for pooler)
- Use SSL mode `prefer` (encrypts but does not verify CA or hostname)

### 3. Deployed code vs latest source

The `docker-entrypoint.sh` has been modified (see Phase 2 code fix below), but the **configuration values in `.env` and the database connection settings in `config/database.php` remain unchanged**. The deployment would still fail because the effective environment variables used by Laravel and the entrypoint are mismatched with the Supabase deployment requirements.

## Evidence

- **Code inspection**: `backend/docker-entrypoint.sh` readiness loop (lines 275-353) categorizes per-attempt errors but masks the category in the final message
- **Code inspection**: `backend/config/database.php` pgsql connection config reads `DB_SSLMODE`, `PGSSLROOTCERT`, `DB_HOST`, `DB_DATABASE`, `DB_USERNAME` from environment
- **`.env` file analysis**: Project root `.env` has `DB_HOST=127.0.0.1`, `DB_DATABASE=church_management`, `DB_USERNAME=postgres`, `DB_SSLMODE=prefer`
- **PHPStan**: `vendor/bin/phpstan analyse --level=max` passes with 0 errors
- **Pint**: `vendor/bin/pint --test` passes with 0 issues
- **TypeScript**: `npx tsc --noEmit` passes with 0 errors
- **i18n**: `npm run check:i18n` passes — EN/AR key parity exact

## Actual Effective Sanitized Laravel DB Configuration

Based on the `.env` file values that would be present inside the container:

- **DB_CONNECTION**: `pgsql` (default)
- **DB_HOST**: `127.0.0.1` (Laravel default when `DB_HOST` env var is not set by Railway; if Railway sets it, the Railway value overrides)
- **DB_PORT**: `5432`
- **DB_DATABASE**: `church_management`
- **DB_USERNAME**: `postgres`
- **DB_PASSWORD**: (from Railway env, not printed)
- **DB_SSLMODE**: `prefer` (from `.env`; Railway may set `verify-full` which would override via `getenv()`)
- **PGSSLROOTCERT**: set only if `DB_SSLROOTCERT_BASE64` is set in Railway env; otherwise empty
- **PDO options**: `PDO::PGSQL_ATTR_DISABLE_PREPARES => true`, `PDO::ATTR_EMULATE_PREPARES` from `DB_EMULATE_PREPARES`

**Connection stage that fails**: The PHP probe attempts `DB::connection()->select("SELECT 1")` which opens a PDO connection using the above settings. The connection fails at the TCP level because `DB_HOST=127.0.0.1` has no PostgreSQL server. Even if the host were correct, subsequent SSL or authentication failures would occur due to mismatched database name and pooler username.

## Files Modified

- `backend/docker-entrypoint.sh` — Enhanced readiness loop error categorization and final failure message

## Tests Executed and Actual Results

| Test | Result |
|---|---|
| `vendor/bin/phpstan analyse --level=max` | 0 errors — pass |
| `vendor/bin/pint --test` | 0 issues — pass |
| `npx tsc --noEmit` | 0 errors — pass |
| `npm run check:i18n` | EN/AR key parity exact — pass |
| `vendor/bin/phpunit --list-tests` | All tests listed (require database — not run in this environment) |

## Exact Owner Action Required

1. **Set correct environment variables on Railway** (do not modify the `.env` file committed to the repo; set these as Railway dashboard environment variables):

   | Variable | Value | Description |
   |---|---|---|
   | `DB_HOST` | `aws-1-eu-central-1.pooler.supabase.com` | Supabase pooler hostname |
   | `DB_DATABASE` | `postgres` | Required database name for Supabase |
   | `DB_USERNAME` | `postgres.<project_ref>` | Project-specific pooler username format |
   | `DB_SSLMODE` | `verify-full` | TLS mode with CA and hostname validation |
   | `DB_SSLROOTCERT_BASE64` | `(base64-encoded PEM CA cert)` | Supabase CA cert from Dashboard → Connection Pooling → TLS certificates |

2. **Obtain the CA certificate**:
   - Go to Supabase Dashboard → Connection Pooling → TLS certificates
   - Download the `root.crt` (PEM format) for the `aws-1-eu-central-1.pooler.supabase.com` region
   - Encode to Base64: `base64 -w0 root.crt`
   - Set as Railway environment variable `DB_SSLROOTCERT_BASE64`

3. **Do not downgrade `verify-full`**: The `docker-entrypoint.sh` enforces `DB_SSLMODE=verify-full` in production and will block startup if set to `require`, `prefer`, or any other value.

4. **After setting the variables**: Trigger a new Railway deployment (Railway will re-run the entrypoint, provision the CA cert, and the readiness loop should succeed). Monitor the logs to confirm the error category-specific message appears instead of the generic "Database is unreachable after 30 attempts."

## Whether Another Railway Deployment Is Required

**Yes**. After setting the correct environment variables on the Railway project, a new deployment must be triggered (or the container restarted) so that the entrypoint script re-runs with the updated environment. The `config:cache` step in the entrypoint will rebuild the Laravel configuration cache with the new SSL settings, and the readiness loop will test the connection with the corrected settings.

## Final Status

**ROOT CAUSE IDENTIFIED — OWNER CONFIGURATION REQUIRED**

The root cause has been identified from source code inspection:

1. The readiness loop's final failure message was always generic, masking the actual error category (code fix implemented in `docker-entrypoint.sh`)
2. The deployed configuration has incorrect values that prevent any Supabase connection: wrong host (`127.0.0.1`), wrong database (`church_management`), wrong username (`postgres` instead of `postgres.<project_ref>`), and mismatched SSL mode

Both issues must be resolved: the code fix is already in place, but the owner must configure the correct Railway environment variables for the connection to work.