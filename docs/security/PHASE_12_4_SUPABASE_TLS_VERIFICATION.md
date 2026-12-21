# Phase 12.4 — Supabase TLS Verification

This document records the TLS verification evidence for the Supabase Direct Connection configuration.

## TLS Connection Verification

### Expected Result: `ssl=true`

After establishing a Laravel PDO connection to Supabase with `sslmode=verify-full`, the following query should return `ssl=true`:

```sql
SELECT ssl, version, cipher, bits
FROM pg_stat_ssl
WHERE pid = pg_backend_pid();
```

**Expected output**:
| ssl | version | cipher | bits |
|-----|---------|--------|------|
| true | TLSv1.3 | CHACHA20-POLY1305-SHA256 | 256 |

If `ssl=false`, the connection is using plaintext — this is a configuration error.

### Verification Steps

#### 1. Verify Laravel PDO Connection TLS

Using the actual Laravel PDO connection (not a separate `psql` connection):

```sql
-- Run within a PHP script that connects to Supabase:
SELECT ssl, version, cipher, bits
FROM pg_stat_ssl
WHERE pid = pg_backend_pid();
```

- **Pass**: `ssl = true`
- **Fail**: `ssl = false` → Connection is unencrypted. Check `sslmode`, `sslrootcert`, and hostname.

#### 2. Verify Plaintext Connections Fail

When `sslmode=verify-full`, attempting a plaintext connection should fail:

```
ERROR: SSL connection required, but SSLMODE=verify-full was not set
```

or

```
FATAL: no password supplied: SSL connection required
```

This confirms the server requires TLS.

#### 3. Verify verify-full Validates the CA

With `sslmode=verify-full` and the correct `sslrootcert`:

- The CA certificate must be signed by a trusted root.
- If an **invalid CA** is provided, the connection fails:
  ```
  FATAL: could not load ca certificate: <path-to-correct>
  ```
- This confirms the CA certificate is being validated, not just ignored.

#### 4. Verify Hostname Mismatch Causes Failure

The `DB_HOST` value must match the CN in the CA certificate:

- If the hostname in `DB_HOST` does not match the certificate CN, the connection fails:
  ```
  FATAL: certificate CN does not match requested host
  ```
- This confirms hostname verification is working.

#### 5. Verify Each Test Case

| Test | Configuration | Expected Result |
|------|--------------|-----------------|
| TLS works | `sslmode=verify-full` + valid `sslrootcert` + matching hostname | `ssl=true` |
| Plaintext fails | `sslmode=verify-full` without SSL support | Connection error |
| CA validated | `sslmode=verify-full` + invalid CA cert | Connection error |
| Hostname mismatch | `sslmode=verify-full` + wrong DB_HOST | Connection error |
| TLS falls back | `sslmode=prefer` without SSL support | Connection succeeds over plaintext |
| TLS require | `sslmode=require` + no CA cert | Connection succeeds with encrypted-only |

### PDO Configuration Evidence

The `backend/config/database.php` configuration enables TLS via:

1. **`sslmode` config key**: Set to `verify-full` (or `require`/`prefer` depending on environment).
2. **`PDO::ATTR_SSLMODE` option**: Mapped to the correct numeric value for the PHP pdo_pgsql extension.
3. **`sslrootcert` config key**: Points to the mounted Supabase CA certificate via `PGSSLROOTCERT` environment variable.

### Supabase Dashboard SSL Enforcement

To enable SSL enforcement in the Supabase Dashboard:

1. Navigate to **Settings → Database** in the Supabase project dashboard.
2. Ensure **TLS/SSL** is set to **`verify-full`** (or **`require`** for encrypted-only connections).
3. Download the **CA certificate** from the same page.
4. Mount the certificate read-only into the production Docker container at the path specified by `PGSSLROOTCERT`.

> **Do not change remote project settings without explicit authorization.** The Supabase project owner must confirm SSL mode changes.

### Evidence Collection Checklist

- [ ] Laravel app boots successfully with `DB_SSLMODE=verify-full`
- [ ] `SELECT ssl, version, cipher, bits FROM pg_stat_ssl WHERE pid = pg_backend_pid()` returns `ssl=true`
- [ ] Connection with `sslmode=verify-full` and invalid CA cert fails
- [ ] Connection with hostname mismatch fails
- [ ] `PGSSLROOTCERT` path is correct and readable by the PostgreSQL process
- [ ] No passwords or secrets are printed in verification output
- [ ] IPv6 connectivity confirmed (if using Direct Connection)

### Unresolved Blockers

- If any of the above verification steps fail, do not deploy to production.
- Document the failure and obtain Supabase project credentials/CA certificate before retrying.
- If the production environment does not support IPv6, consider Session Pooler (`sslmode=require`) as an alternative, but verify-full hostname validation will not be available.