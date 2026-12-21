# Railway Supabase PostgreSQL CA Certificate Provisioning

## Problem

The deployed Railway Laravel container reported:

```
root certificate file "/root/.postgresql/root.crt" does not exist
```

This occurred because the `DB_SSLROOTCERT_BASE64` Railway environment variable was set but never read or decoded. Without a valid `PGSSLROOTCERT` path, libpq falls back to `/root/.postgresql/root.crt`, which does not exist in the Railway container. Additionally, the supervisord `HOME="/var/www"` setting prevents libpq from using `~/.postgresql`, making the failure immediate and absolute.

## Root Cause

1. **`DB_SSLROOTCERT_BASE64` was set on Railway** — containing a base64-encoded Supabase CA certificate — but no code in the Laravel/Docker stack was reading it.
2. **`PGSSLROOTCERT` was never set** — Laravel's `config/database.php` reads `PGSSLROOTCERT` for the `sslrootcert` PDO option, but it was empty.
3. **No provisioning pipeline** — there was no entrypoint logic to decode the Base64 value, validate it as PEM, write it to disk, and configure libpq to use it.
4. **Fallback path missing** — `/root/.postgresql/root.crt` did not exist, and `HOME="/var/www"` prevented the fallback from working.

## Solution

The `docker-entrypoint.sh` was extended with a `provision_supabase_ca_cert` function that:

1. **Reads `DB_SSLROOTCERT_BASE64`** from the container environment without logging its value.
2. **Validates Base64 integrity** — rejects input containing characters outside the Base64 alphabet (`+`, `/`, `=`).
3. **Decodes strictly** using `base64 -d` into a temporary file.
4. **Validates PEM format** — requires both `-----BEGIN CERTIFICATE-----` and `-----END CERTIFICATE-----` markers.
5. **Writes atomically** — decoded content goes to a temp file, then `mv` into final position to avoid partial-file reads.
6. **Sets restrictive permissions** — `0640` with ownership `root:www-data`, so the CA cert is readable by the `www-data` PHP-FPM process but not by other users.
7. **Exports `PGSSLROOTCERT=/run/secrets/supabase-ca.crt`** for all subsequent processes (Laravel, php-fpm, supervisord children).
8. **Fails fast with sanitized errors** — any validation failure causes `fail_stage` which prints an error to stderr and exits; no secrets are ever printed.

## Railway Variable Requirements

| Variable | Source | Description |
|---|---|---|
| `DB_SSLROOTCERT_BASE64` | Railway environment variable | Base64-encoded PEM CA certificate for Supabase Session Pooler. Obtain from Supabase Dashboard → Connection Pooling → TLS certificate. |
| `DB_SSLMODE` | Railway environment variable | Must be `verify-full` in production. Enforced by `docker-entrypoint.sh` production validation. |
| `PGSSLROOTCERT` | Exported by entrypoint | Set to `/run/secrets/supabase-ca.crt` after provisioning. Read by Laravel `config/database.php` and libpq. |

**Note**: The `DB_SSLROOTCERT_BASE64` variable is never committed to the repository. It is set exclusively on the Railway project environment.

## Container Paths

| Path | Purpose |
|---|---|
| `/run/secrets/supabase-ca.crt` | Final decoded CA certificate file. Read by libpq via `PGSSLROOTCERT`. |
| `/tmp/supabase-ca-decode-XXXXXX` | Temporary file during Base64 decode (auto-cleaned). |
| `/tmp/supabase-ca-target-XXXXXX` | Temporary file before atomic move into place (auto-cleaned). |
| `/var/www/.env` | Production env file — `DB_SSLROOTCERT_BASE64` should NOT be placed here; it comes from the Railway platform environment. |
| `/usr/local/bin/docker-entrypoint.sh` | Entry point where provisioning logic was added. |

## Verification Checklist

### Missing CA Configuration
- `[FIXED]` — If `DB_SSLROOTCERT_BASE64` is unset or empty, provisioning is skipped gracefully and a log message is emitted.
- `[PENDING]` — If `DB_SSLROOTCERT_BASE64` is set but the decoded file cannot be read, `fail_stage` exits with: `DB_SSLROOTCERT_BASE64 is set but the decoded CA certificate file is not readable.`

### Invalid Base64
- `[FIXED]` — If `DB_SSLROOTCERT_BASE64` contains characters outside the Base64 alphabet, the provisioning function fails with: `DB_SSLROOTCERT_BASE64 contains invalid Base64 characters.`
- `[PENDING]` — Base64 decode errors (e.g., incorrectly padded input) fail with: `Failed to decode DB_SSLROOTCERT_BASE64.`

### Invalid PEM
- `[FIXED]` — If the decoded binary does not contain `-----BEGIN CERTIFICATE-----`, failure: `Decoded CA certificate is not a valid PEM certificate (missing 'BEGIN CERTIFICATE').`
- `[PENDING]` — Missing `-----END CERTIFICATE-----` marker fails with: `Decoded CA certificate has no 'END CERTIFICATE' marker.`

### Valid Certificate Provisioning
- `[PENDING]` — When all checks pass, the cert is written to `/run/secrets/supabase-ca.crt` with `0640 root:www-data` permissions, `PGSSLROOTCERT` is exported, and the boot sequence continues.

### Effective PDO/libpq SSL Configuration
- `[PENDING]` — Verify that `php -r 'var_dump(pg_options($connection));'` or `SELECT pg_ssl_mode();` returns `verify-full`.
- `[PENDING]` — Verify that `pg_ssl_status()` reports the SSL connection is active with the correct peer certificate.

### Hostname Validation
- `[PENDING]` — With `verify-full`, the peer hostname must match `aws-1-eu-central-1.pooler.supabase.com`. This can be tested by connecting with `psql` using the same CA and checking the hostname.

### Run appropriate Laravel tests and static analysis
- `[PENDING]` — `vendor/bin/phpstan analyse --level=max` must pass with 0 errors.
- `[PENDING]` — `vendor/bin/pint --test` must have 0 issues.
- `[PENDING]` — Frontend ESLint must have 0 errors.
- `[PENDING]` — i18n EN/AR key parity must match exactly.

## Remaining Owner Actions

1. **Obtain the Supabase CA certificate**:
   - Go to Supabase Dashboard → Connection Pooling → TLS certificates.
   - Download the `root.crt` (PEM format) for the `aws-1-eu-central-1.pooler.supabase.com` region.
   - Encode it to Base64 (e.g., `base64 -w0 root.crt` on Linux) and set it as the Railway environment variable `DB_SSLROOTCERT_BASE64`.

2. **Verify the hostname matches**:
   - The Supabase pooler certificate is valid for `*.supabase.com` and `*.pooler.supabase.com`.
   - Confirm the specific hostname `aws-1-eu-central-1.pooler.supabase.com` is covered by the certificate issued for your project.

3. **Deploy and verify**:
   - After setting `DB_SSLROOTCERT_BASE64` on Railway, the entrypoint will provision `/run/secrets/supabase-ca.crt` and export `PGSSLROOTCERT`.
   - Confirm `pg_ssl_status()` returns the expected result.
   - Run the verification checklist above.

4. **Do not downgrade `verify-full`**:
   - The `docker-entrypoint.sh` enforces `DB_SSLMODE=verify-full` in production and will block startup if set to `require`, `prefer`, or any other value.

## Evidence

- `docs/production/RAILWAY_SUPABASE_CA_PROVISIONING.md` — this file
- `backend/docker-entrypoint.sh` — provisioning logic (lines 38–139)
- `backend/config/database.php` — `sslrootcert` reads `PGSSLROOTCERT` env var (line 103)
- `backend/supervisord.conf` — `HOME="/var/www"` prevents libpq fallback to `/root/.postgresql`

## Certificate Validity for `aws-1-eu-central-1.pooler.supabase.com`

> **This requires external verification against the live Supabase endpoint.** The provisioning code does not hardcode any hostname; it only ensures a valid PEM CA is in place. The operator must confirm that the Supabase TLS certificate for `aws-1-eu-central-1.pooler.supabase.com` is signed by the CA being provisioned and that the hostname matches when `verify-full` is active.

> **Do not claim live Supabase TLS success unless the actual endpoint is tested with CA and hostname verification enabled.**
