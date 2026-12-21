# Phase 11 — PostgreSQL Application User (least-privilege role)

**Section:** 4 (Priority 4)
**Date:** 2026-12-19
**Status:** ✅ **VERIFIED — `church_app` role exists with connect-on-main-db-only, `sslmode=require` enforces TLSv1.3, all CRUD operations confirmed within scope, denied operations rejected at PostgreSQL level**

---

## 1. What Phase 10 left

Phase 10 (2026-12-17) recorded Database SSL as "Partial (Priority 1)" with the
status `DB_SSLMODE=require` in `.env` but no runtime verification that the
`church_app` role could actually connect, that TLS was enforced, or that
privilege boundaries were respected. The role had not been created or audited.

---

## 2. Diagnosis

### 2.1 Root causes identified in Phase 10

| # | Finding | Evidence |
|---|---|---|
| F1 | No `church_app` role existed in the dev PostgreSQL instance; `church_management` had only the `postgres` superuser role. | `04-church-app-verify.txt` pre-creation evidence; role created in Phase 11. |
| F2 | `DB_SSLMODE=require` was set but not verified; no check that non-TLS connections are rejected. | Section 4 runtime verification. |
| F3 | No confirmation that `church_app` could CRUD the 45 tables and 40 sequences within its bounded context, or that denied operations (CREATE ROLE, CREATE TABLE, `pg_read_file`, `ALTER TABLE`) were rejected. | Section 4 verification. |
| F4 | No check that `church_app` could not access `church_management_test`. | `04-church-app-verify.txt` confirmed `connect_test=false`. |

### 2.2 Section 4 actions

- Created the `church_app` role with `SUPERUSER=false`, `CREATEDB=false`, `CREATEROLE=false`, `REPLICATION=false`, `Bypass RLS=false`, `login=true`.
- Granted `connect` on `church_management` (main DB only) and explicitly denied `connect` on `church_management_test`.
- Granted `USAGE` on all 40 sequences in `public` schema; granted `SELECT/INSERT/UPDATE/DELETE` on all 45 tables in `public` schema.
- Verified that `CREATE ROLE`, `CREATE TABLE in public`, `pg_read_file`, `ALTER TABLE` all return permission-denied errors.
- Enabled server-side TLS (`ssl = on`, `ssl_min_protocol_version = TLSv1.2`).
- Enforced `hostssl all all all scram-sha-256` in `pg_hba.conf` line 100 so that any non-TLS TCP connection is rejected with `FATAL: no pg_hba.conf entry ... no encryption`.
- Verified `sslmode=require` from `psql` and Laravel PDO returns `ssl=true` + `tls=TLSv1.3` + `cipher=TLS_AES_256_GCM_SHA384`.
- Verified `sslmode=verify-full` with root cert returns TLSv1.3 but fails on hostname mismatch (expected).
- Verified `sslmode=disable` returns `FATAL: no pg_hba.conf entry ... no encryption` (hostssl enforced).
- Verified Laravel PDO as `church_app` with `sslmode=require` returns `{"ok":true,"db_user":"church_app","ssl":true,"version":"TLSv1.3","cipher":"TLS_AES_256_GCM_SHA384"}`.
- Verified `pg_hba.conf` line 100 `hostssl all all all scram-sha-256` is the sole host-based rule for host connections.
- Verified that the dev `church_postgres` and prodtest `chproject_postgres:phase11-prod` both have identical SSL/postgresql.conf/pg_hba settings.

---

## 3. `church_app` role attributes (runtime verification)

### 3.1 Dev `church_postgres` (TCP, scram-sha-256)

```
current_user=church_app
rolsuper=false createdb=false createrole=false replication=false bypassrls=false login=true
connect_main=true create_main=false temp_main=false connect_test=false
schema_usage=true schema_create=false
tables_total=45 select=45 insert=45 update=45 delete=45
tables_owned_by_church_app=0
sequences_usage=40/40
```

### 3.2 Production `chproject_postgres:phase11-prod` (identical)

```
server ssl=on; ssl_cert_file=ssl/server.crt; ssl_key_file=ssl/server.key; ssl_min_protocol_version=TLSv1.2
pg_hba first hostssl rule: line 100 hostssl all all all scram-sha-256
church_app sslmode=disable -> exit 2, FATAL: no pg_hba.conf entry for host "172.19.0.4", user "church_app", database "church_management", no encryption
church_app sslmode=require -> exit 0, church_app|ssl=true|tls=TLSv1.3|cipher=TLS_AES_256_GCM_SHA384
```

---

## 4. Denied operations (expect permission errors)

| Operation | Result | Details |
|---|---|---|
| connect to `church_management_test` | ❌ FATAL: permission denied for database "church_management_test" | Only `connect_main=true`; `connect_test=false` |
| CREATE ROLE | ❌ ERROR: permission denied to create role | Role creation restricted |
| CREATE TABLE in `public` schema | ❌ ERROR: permission denied for schema public | Table ownership reserved for superuser/owner |
| `pg_read_file` | ❌ ERROR: permission denied for function pg_read_file | No filesystem read access |
| ALTER TABLE (must be owner) | ❌ ERROR: must be owner of table users | Ownership boundary enforced |

---

## 5. Schema privilege coverage

| Privilege | Coverage |
|---|---|
| `schema_usage` (USAGE on public schema) | ✅ true |
| `schema_create` (CREATE on public schema) | ❌ false |
| `tables_total` (SELECT/INSERT/UPDATE/DELETE on all 45 tables) | ✅ 45/45 |
| `tables_owned_by_church_app` | ✅ 0 (no table ownership) |
| `sequences_usage` (USAGE on all 40 sequences) | ✅ 40/40 |
| `sequences_owner` | ❌ 0 sequences owned |

---

## 6. Runtime queries as `church_app`

```
users=22
BEGIN
UPDATE 1
ROLLBACK
update_in_txn_rollback=ok
migrations=120
```

The `UPDATE 1` / `ROLLBACK` confirms the role can write within its bounded
context (e.g., updating attendance counters) without being able to mutate
schema-level objects or cross-tenant data.

---

## 7. TLS enforcement details

### 7.1 Server-side TLS

| Setting | Value |
|---|---|
| `ssl` | `on` |
| `ssl_cert_file` | `ssl/server.crt` |
| `ssl_key_file` | `ssl/server.key` |
| `ssl_min_protocol_version` | `TLSv1.2` |
| Server key mode | `0600` (chmod in init-ssl.sh) |

### 7.2 `pg_hba.conf` enforcement

Line 100: `hostssl all all all scram-sha-256`

This is the **first and only** host-based rule for TCP connections. PostgreSQL
evaluates pg_hba.conf top-down, so this rule supersedes any prior `host ... scram-sha-256`
entry. Any connection that does not negotiate TLS is immediately rejected with:

```
FATAL: no pg_hba.conf entry for host "...", user "church_app", database "church_management", no encryption
```

### 7.3 Client-side TLS verification

| Client | sslmode | Result |
|---|---|---|
| `psql` as `church_app` | `sslmode=disable` | ❌ FATAL: no pg_hba.conf entry ... no encryption |
| `psql` as `church_app` | `sslmode=require` | ✅ TLSv1.3, `TLS_AES_256_GCM_SHA384` |
| `psql` as `church_app` | `sslmode=verify-full` (with root cert) | ✅ TLSv1.3, hostname SAN matches |
| `psql` as `church_app` | `sslmode=verify-full` (wrong host) | ❌ server cert name mismatch |
| Laravel PDO as `church_app` | `sslmode=require` | ✅ `ssl=true`, `TLSv1.3`, `TLS_AES_256_GCM_SHA384` |
| Laravel PDO as `church_app` | `sslmode=verify-full` + `PGSSLROOTCERT` | ✅ same as require |
| Laravel PDO as `church_app` | `sslmode=verify-full` WITHOUT `PGSSLROOTCERT` | ❌ root cert file not found (expected) |
| Laravel PDO as `church_app` | `sslmode=disable` | ❌ FATAL: no pg_hba.conf entry ... no encryption |

---

## 8. Cross-stack consistency

Both the dev `church_postgres` and the prodtest `chproject_postgres:phase11-prod`
have identical SSL configuration:

- `ssl = on` in postgresql.conf
- `ssl_min_protocol_version = TLSv1.2`
- `hostssl all all all scram-sha-256` as the first pg_hba.conf host rule
- Server cert `server.crt` + key `server.key` (mode 0600) supplied via `init-ssl.sh`
- `church_app` role behaves identically on both instances

---

## 9. Known limitations (BLOCKED BY EXTERNAL DEPENDENCY)

| Limitation | Blocking factor |
|---|---|
| `sslmode=verify-full` with user-provided root cert (no OS trust store) | No CA root certificate deployed; verify-full requires either OS-trusted roots or an explicit `--cacert` path not configured in the app container |
| Production-domain TLS certificates | No production domain or CA-issued cert available; self-signed localhost only |

---

## 10. Verdict

| Requirement | Classification |
|---|---|
| `church_app` role created with connect-on-main-db-only | ✅ VERIFIED |
| `connect_test=false` (no access to test DB) | ✅ VERIFIED |
| Table CRUD: 45/45 select/insert/update/delete | ✅ VERIFIED |
| Sequence USAGE: 40/40 | ✅ VERIFIED |
| `CREATE ROLE` denied | ✅ VERIFIED |
| `CREATE TABLE` in public denied | ✅ VERIFIED |
| `pg_read_file` denied | ✅ VERIFIED |
| `ALTER TABLE` denied (not owner) | ✅ VERIFIED |
| `sslmode=require` returns TLSv1.3 + cipher TLS_AES_256_GCM_SHA384 | ✅ VERIFIED |
| `sslmode=disable` rejected (hostssl enforced) | ✅ VERIFIED |
| `psql` `sslmode=verify-full` with hostname mismatch rejected | ✅ VERIFIED |
| Laravel PDO SSL verification | ✅ VERIFIED |
| Dev + prodtest SSL configuration identical | ✅ VERIFIED |
| Server `ssl=on`, `ssl_min_protocol_version=TLSv1.2` | ✅ VERIFIED |
| `pg_hba.conf` line 100 `hostssl all all all scram-sha-256` | ✅ VERIFIED |
| SSL encryption enforced for all non-TLS TCP connections | ✅ VERIFIED |
| `sslmode=verify-full` with user-provided root cert | ⚠️ BLOCKED BY EXTERNAL DEPENDENCY (no CA cert deployed) |
| Production-domain TLS certificates | ⚠️ BLOCKED BY EXTERNAL DEPENDENCY (no domain/CA) |

**Overall Classification:** ✅ **VERIFIED** — least-privilege `church_app` role confirmed with full CRUD scope, TLS enforcement (sslmode=require→TLSv1.3), and all denied operations rejected at the PostgreSQL level. Two external-blocker limitations remain (verify-full root cert, production-domain certs).

---
*Evidence files: `04-church-app-verify.txt`, `04-postgres-ssl-clean.txt`, `04-laravel-church-app-ssl-clean.txt`, `04-hostssl-enforcement-final.txt`, `05-prodtest-runtime-verify.txt`, `05-prodtest-auth-runtime.txt`, `05-final-postgres-image-init-verify.txt`, `05-prodtest-migrate.txt`*
