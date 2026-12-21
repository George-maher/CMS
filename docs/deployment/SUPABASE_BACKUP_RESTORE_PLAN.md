# Supabase Free Plan — Backup, Encryption & Recovery Plan

**Status:** DESIGN VERIFIED ON LOCAL POSTGRESQL ONLY — SUPABASE EXECUTION **BLOCKED**
(no Supabase project credentials / CA certificate are available in this environment).

## 1. Statement of the platform limit

The Supabase **Free Plan does not provide automatic daily database backups or
point-in-time recovery**. There is no built-in restore mechanism a Free Plan
project can fall back on. Every backup in this plan is **operator-scheduled and
operator-stored outside Supabase**. Do not describe the system as "backed up"
until the scheduled job has actually produced and verified at least one
encrypted artefact.

## 2. What is verified today

| Item | Result | Evidence |
|------|--------|----------|
| Logical backup (`pg_dump -Fc`) of a local PostgreSQL container | PASS | `docs/security/evidence/phase11/02-backup-run.txt` |
| SHA-256 recorded and TOC (`pg_restore --list`) validated | PASS | `scripts/backup_postgres.ps1`; same evidence file |
| Restore into an **isolated disposable** PostgreSQL container and full parity comparison | PASS | `docs/security/evidence/phase11/02-restore-verify.txt` |
| Retention flag (`-Prune -RetentionDays 30`) | PRESENT (dry-run by default) | `scripts/backup_postgres.ps1` |
| **Encryption of the dump at rest / in transit to external storage** | **NOT IMPLEMENTED** — the Phase 11 script records `encrypted = $false` | `scripts/backup_postgres.ps1` metadata block |
| Backup executed against Supabase | **BLOCKED** | No Supabase credentials configured (see `PHASE_12_5_INDEPENDENT_AUDIT.md`) |
| Restore of a Supabase backup | **BLOCKED** | Same |
| Scheduled execution (cron / Task Scheduler / CI schedule) | **NOT IMPLEMENTED** | No scheduler entry exists in the repository |

## 3. Backup design (target state)

### 3.1 Source and credential separation

* Run `pg_dump` against the Supabase **Direct Connection** hostname
  (`db.<project-ref>.supabase.co`, port `5432`) with `sslmode=verify-full` and
  the Supabase CA certificate (`PGSSLROOTCERT`).
* Use a **dedicated read-only backup role** (`church_backup`) that holds
  `CONNECT` and `SELECT` only (no `INSERT/UPDATE/DELETE`, no schema ownership,
  no `BYPASSRLS`). This is distinct from the runtime role `church_app` and from
  the project owner (`postgres`). Do not reuse the runtime role password and
  **never** use a Supabase `service_role` API key as a database password — the
  `service_role` key is a PostgREST/Storage JWT, not a PostgreSQL credential.
* The backup password lives in the operator secret store, never in the
  repository or in shell history (`PGPASSWORD` supplied via a protected
  environment file, not argv).

### 3.2 Artefact format and encryption

1. `pg_dump -Fc -Z 9 --no-owner --no-acl` (custom format, compressible and
   selectively restorable; verified with `pg_restore --list`).
2. Encrypt **before** the artefact leaves the operator host:
   * recommended: `age -r <backup-public-key> dump.pgc > dump.pgc.age`
     (or `gpg --encrypt --recipient <backup-key-id>`);
   * the private key / passphrase is stored in a separate secret manager and is
     **never** co-located with the backups.
3. Compute `SHA-256` of the **encrypted** artefact and record it alongside the
   object metadata.
4. Upload to object storage **outside Supabase** (S3, Backblaze B2, MinIO, or
   equivalent) with:
   * private ACLs, no public bucket;
   * server-side versioning and, where available, object lock / immutability;
   * lifecycle rules aligned with the retention policy in §5.

### 3.3 What must not be stored

* No backups in the repository working tree (`/backups` is local-only and must
  never be committed).
* No encryption keys or database passwords inside the backup bucket.
* No plaintext `.dump` files on shared or cloud-synced folders.

## 4. Integrity verification

Every backup job verifies, and a weekly job re-verifies, in this order:

1. `pg_restore --list` on the decrypted stream succeeds (TOC is readable).
2. SHA-256 of the encrypted artefact matches the recorded value.
3. A **test restore** is performed into an **isolated disposable PostgreSQL
   instance/container** (never into the production Supabase project and never
   into a database whose name does not end with `_test` or `_restore`):
   * schema/table count parity;
   * migration table parity;
   * exact per-table row-count parity (excluding volatile `sessions`/`cache`);
   * foreign-key orphan count = 0;
   * tenant sanity (`church_id` resolution) = 0 orphans.

`scripts/verify_restore.ps1` already implements checks 3 against the local
Docker PostgreSQL containers and exits non-zero on any mismatch
(`docs/security/evidence/phase11/02-restore-verify.txt`). A Supabase run of the
same checks is **BLOCKED** until credentials and an isolated restore target are
available.

## 5. Retention policy

| Tier | Retention | Notes |
|------|-----------|-------|
| Daily full logical backup | 30 days | One encrypted artefact per day, UTC timestamp in the name; never overwrite an existing file |
| Weekly full logical backup | 8 weeks (optional) | Copy of one daily artefact; logical dumps are always full — there is no incremental `pg_dump` |
| Monthly full logical backup | 12 months (optional, if storage permits) | Same artefact copied |
| Restore drill | Monthly | Restore + `verify_restore` comparison; record result |

> The earlier Free Plan limitations document mentioned "daily incremental
> backups". `pg_dump` produces full logical dumps only; the retention tiers
> above replace that wording.

## 6. Recovery procedure

1. Identify the last artefact that satisfies the recovery point objective
   (RPO = at most one day with a daily schedule; RTO depends on dump size and
   restore target).
2. Fetch the encrypted artefact and its SHA-256 from external storage; verify
   the checksum.
3. Decrypt on the operator host using the key from the secret manager.
4. Restore **only** into a disposable, isolated PostgreSQL database
   (container or throw-away instance) with a name ending in `_restore` or
   `_test`. Never restore over the live database in place.
5. Run the parity checks from §4.3 and record the output.
6. Recover the production Supabase project by one of:
   * a controlled `pg_restore --clean --if-exists`/reload performed by the
     project owner during a maintenance window, after taking a fresh pre-recovery
     backup; or
   * selective re-import of affected tables from the verified restore copy.
7. Confirm application health (`/up`), tenant isolation behaviour, and a
   smoke login after recovery.

## 7. Scheduling (operator responsibility on the Free Plan)

Because Supabase Free has no scheduled backups, the operator must schedule the
job externally (Railway cron, GitHub Actions scheduled workflow, or the
operator host's task scheduler) to run at least daily, and must alert on job
failure. No such schedule exists in this repository yet.

## 8. Open blockers

* Supabase credentials, hostname and CA certificate are not available:
  **backup execution against Supabase is BLOCKED**.
* Encryption is not yet part of `scripts/backup_postgres.ps1`
  (`encrypted = $false`): **NOT IMPLEMENTED**.
* No external storage target or encryption key management has been provisioned:
  **BLOCKED** (external dependency).
