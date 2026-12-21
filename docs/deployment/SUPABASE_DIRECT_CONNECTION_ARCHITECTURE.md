# Supabase Direct Connection Production Architecture

## Architecture Overview

This document describes the production database architecture change from local PostgreSQL to Supabase PostgreSQL Direct Connection.

### Connection Parameters

| Parameter | Value | Source |
|-----------|-------|--------|
| **Host** | `db.<project-ref>.supabase.co` | Supabase Dashboard → Settings → Connection string |
| **Port** | `5432` | Supabase Direct Connection port |
| **Database** | `postgres` (or dedicated database name) | Supabase Dashboard |
| **Username** | `church_app` (dedicated least-privilege role) | Created via Supabase CLI/SQL (not `postgres`) |
| **Password** | PostgreSQL password of the `church_app` database role — **not** the Supabase `service_role` API key | Securely provided by project owner |
| **SSL Mode** | `verify-full` | Supabase Direct Connection requirement |
| **CA Certificate** | Supabase-provided root certificate | Mounted read-only in production container at `PGSSLROOTCERT` |

### Credential terminology (do not mix these up)

| # | Credential | What it is | Where it belongs |
|---|-----------|------------|------------------|
| A | PostgreSQL database password | Password of the PostgreSQL role used by `pg` connections (e.g. `church_app`) | `DB_PASSWORD` (hosting secret store only) |
| B | PostgreSQL application role credentials | Username + password of a least-privilege PostgreSQL role (`church_app` runtime, optional `church_backup` read-only) | `DB_USERNAME` + `DB_PASSWORD` |
| C | Supabase `anon` / publishable API key | Low-privilege PostgREST/Storage key | Only if a client-side Supabase SDK is used; never grants DB access |
| D | Supabase `service_role` / secret API key | Privileged PostgREST/Storage JWT that bypasses Row Level Security | Backend only (`SUPABASE_SERVICE_ROLE_KEY`, consumed by `config/supabase-storage.php`). **Never** in frontend code, **never** used as `DB_PASSWORD` |

A Supabase `service_role` key is a JWT for the HTTP APIs; it is not a
PostgreSQL password and will not authenticate a PostgreSQL connection. The
database connection (`config/database.php`) reads only
`DB_HOST`/`DB_PORT`/`DB_DATABASE`/`DB_USERNAME`/`DB_PASSWORD`/`DB_SSLMODE`.

### TLS Configuration

- **sslmode=verify-full**: Ensures TLS encryption with hostname validation against the Supabase-provided CA certificate.
- **sslrootcert**: Path to the Supabase root CA certificate, mounted read-only at runtime in the production Docker container.
- **Hostname validation**: The `DB_HOST` value (e.g., `db.<project-ref>.supabase.co`) must match the Common Name (CN) in the Supabase root CA certificate. Mismatch causes connection failure.

### Effective Laravel Configuration

> This section was corrected in Phase 12.5. The previous text showed a
> configuration that did not exist in `backend/config/database.php` (it read
> `DB_SUPABASE_*`, used a non-existent `PDO::ATTR_SSLMODE` constant and
> declared `sslrootcert`). The actual connection is:

```php
'pgsql' => [
    'driver' => 'pgsql',
    'url' => env('DATABASE_URL') ?: null,
    'host' => env('DB_HOST', '127.0.0.1'),
    'port' => env('DB_PORT', '5432'),
    'database' => env('DB_DATABASE', 'church_management'),
    'username' => env('DB_USERNAME', 'postgres'),
    'password' => env('DB_PASSWORD', ''),
    'search_path' => 'public',
    'sslmode' => env('DB_SSLMODE', 'require'),
    'sslrootcert' => env('PGSSLROOTCERT') ?: null, // DSN sslrootcert, only when set
    'options' => extension_loaded('pdo_pgsql') ? array_filter([
        PDO::PGSQL_ATTR_DISABLE_PREPARES => true,
        PDO::ATTR_EMULATE_PREPARES => env('DB_EMULATE_PREPARES', false) ? true : null,
    ]) : [],
],
```

Laravel's `PostgresConnector` maps `sslmode` and `sslrootcert` into the PDO
DSN (`addSslOptions`); there is no `PDO::ATTR_SSLMODE` constant in PHP's
pdo_pgsql extension. `PGSSLROOTCERT` is also honoured by libpq directly, but
passing it through config makes the dependency explicit and testable.

### Environment Variables

| Variable | Development | Testing | Production |
|----------|-------------|---------|------------|
| `APP_ENV` | `local` | `testing` | `production` |
| `DB_HOST` | `127.0.0.1` (local Docker) | `postgres` (test container) | `db.<project-ref>.supabase.co` |
| `DB_PORT` | `5433` | `5432` | `5432` |
| `DB_DATABASE` | `church_management` | `church_management_test` | Supabase database name |
| `DB_USERNAME` | `postgres` | `postgres` | `church_app` (dedicated role) |
| `DB_PASSWORD` | `postgres` | `postgres` | PostgreSQL password of `church_app` (not a Supabase API key) |
| `DB_SSLMODE` | `prefer` | `prefer` (also forced in `phpunit.xml` and `phpunit.postgres.xml`) | `verify-full` (enforced by the production entrypoint) |
| `PGSSLROOTCERT` | (empty) | (empty) | Path to Supabase CA cert (read-only mount) |

> **`DB_SUPABASE_*` are not read by `config/database.php`.** They were removed
> from the tracked Compose files and Docker examples during the production
> remediation; a local gitignored `backend/.env` may still contain unused empty
> placeholders. The Laravel connection reads only `DB_*`. Production must set
> `DB_HOST` (Supabase Direct host), `DB_PORT=5432`, `DB_DATABASE`,
> `DB_USERNAME=church_app`, `DB_PASSWORD`, `DB_SSLMODE=verify-full` and
> `PGSSLROOTCERT` in the hosting platform environment.
>
> `docker-compose.production.yml` no longer loads `backend/.env`; its
> production-mode environment is explicit and does not use client-controlled
> overrides. Development and testing continue to use `DB_SSLMODE=prefer`.

### IPv6 Verification

Supabase Direct Connection uses IPv6 by default. Verification requirements:

- **DNS resolution**: `dig +tls @dns.supabase.co db.<project-ref>.supabase.co` must resolve over IPv6.
- **Outbound connectivity**: Docker container must allow outbound TCP/5432 over IPv6.
- **Network policy**: Production hosting environment must support IPv6 egress.
- **Blocker documentation**: If IPv6 is unavailable, the connection mode cannot be Direct Connection; alternatives (Session Pooler with `sslmode=require`) must be used.

### Supabase CA Certificate Mounting

The Supabase-provided root CA certificate must be mounted read-only into the production container:

```bash
# Host-side: obtain the CA cert from Supabase Dashboard
# Container-side: PGSSLROOTCERT=/run/pg-tls/ca.crt

# In docker-compose.production.yml or orchestration:
volumes:
  - ./tls/ca.crt:/run/pg-tls/ca.crt:ro  # read-only mount
```

The certificate must never be embedded in Dockerfiles, source code, or committed Compose files.

### Database Role Security

Do not use the `postgres` administrative account as the application runtime role. Instead:

1. **Create a dedicated role**: `church_app` with least-privilege permissions
2. **Runtime permissions**: SELECT, INSERT, UPDATE, DELETE on tables the CMS needs
3. **Migration permissions**: Separate role for `pg_migrate` or manual schema maintenance
4. **Administrative operations**: Reserved for `postgres` account, not used in runtime

See `docs/security/PHASE_11_POSTGRESQL_APPLICATION_USER.md` for the verified
`church_app` role model (CRUD on all tables, no DDL, no table ownership, no
access to the test database). The same role shape should be created in the
Supabase project by the project owner; remote role changes are **not** executed
by the audit and require explicit owner authorization. A separate read-only
role (`church_backup`) is recommended for backups
(`docs/deployment/SUPABASE_BACKUP_RESTORE_PLAN.md`).

### Tenant Isolation

Church tenant isolation is enforced by the `BelongsToChurch` trait + `ChurchScope` global scope on all tenant-sensitive models. The Supabase connection does not change this - all queries remain scoped via `church_id` and the application-level authorization policies.

### TLS Evidence Collection

After configuration, verify TLS is working by running:

```sql
-- After establishing a connection, retrieve SSL status:
SELECT ssl, version, cipher, bits
FROM pg_stat_ssl
WHERE pid = pg_backend_pid();
-- Expected: ssl=true
```

If `ssl=false`, the connection is falling back to plaintext. If `ssl=true` but `version` or `cipher` are unexpected, the CA certificate or hostname validation may be misconfigured.

### Unresolved Blockers

- Supabase project hostname, database name, the PostgreSQL password for the
  dedicated `church_app` role, and the CA certificate must be obtained from the
  project owner before production deployment. These are database credentials,
  never the Supabase `service_role` API key.
- IPv6 compatibility must be verified in the production hosting environment.
- The Supabase CA certificate must be obtained and mounted read-only before the
  production container can establish TLS connections.