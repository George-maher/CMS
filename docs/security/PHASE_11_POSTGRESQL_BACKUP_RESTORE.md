# Phase 11 — PostgreSQL Backup and Restore Verification

**Section:** 2 (Priority 2)
**Date:** 2026-12-19
**Status:** ✅ **VERIFIED — backup created and restored into an isolated database; application compatibility confirmed**
**Encryption / offsite status:** ⚠️ BLOCKED BY EXTERNAL DEPENDENCY (documented in §6)

---

## 1. What Phase 10 left

`PHASE_10_PRIORITY_2_DATABASE_BACKUP_RECOVERY.md` designed a daily `pg_dump`
script and a restore procedure, but the Docker daemon was down, so neither a
backup nor a restore had been executed. Phase 11 unblocked Docker (§1) and
executed both.

A pre-existing Phase 10 script `backup_postgres.sh` existed at the repo root.
It used `pg_dump ... | gzip`, relied on a Windows path in a bash script, had no
overwrite guard, no integrity record, no checksum, and an implicit 7-day
`find -delete` that could delete on every run. It has been replaced (additive
in behaviour, see §3).

---

## 2. A. Backup mechanism (implemented)

| Requirement | Implementation | Where |
|---|---|---|
| Consistent documented format | **PostgreSQL custom format**: `pg_dump -Fc -Z 9 --no-owner --no-acl` | `scripts/backup_postgres.ps1`, `backup_postgres.sh` |
| Never overwrite | Timestamped name `church_management_<UTC yyyyMMddTHHmmssZ>.dump`; script aborts if target exists | Both scripts |
| Timestamped filename | UTC timestamp, e.g. `church_management_20261219T074729Z.dump` | `backups/` |
| Restrictive permissions | Windows: `icacls /inheritance:r /grant:r <user>:(F) /grant:r SYSTEM:(F)`; directory created 700; POSIX: `chmod 600` files / `chmod 700` dir | Both scripts |
| No password in argv | Runs as OS user `postgres` **inside** the container over the Unix socket (`pg_hba.conf`: `local all all trust`). No `PGPASSWORD`, no `-W`, no connection string in arguments | Both scripts |
| Secure credential mechanism | None needed for the local socket; for remote targets use `PGPASSFILE` (0600) or `DATABASE_URL` from the secret store — never argv | documented §5 |
| Record creation time + result | Sidecar `<name>.meta.json` (PowerShell) / `.meta.txt` (POSIX): UTC start/finish, duration, exit code | `backups/*.meta.json` |
| Record size + integrity | `bytes`, `sha256`, `pg_restore --list` verification and archive entry count; TOC saved as `.toc.txt` | Sidecars |
| Retention policy | **30 days** default; **dry-run** report unless `-Prune` / `PRUNE=1` is passed explicitly | Both scripts |
| Offsite requirement | Not satisfiable in this environment — no object storage / credentials. Documented as blocker | §6 |

### 2.1 Format rationale

Custom format (`-Fc`) is the PostgreSQL-native compressed archive. Unlike a
plain SQL text stream it:

- can be verified without restoring (`pg_restore --list`),
- supports selective / parallel restore (`pg_restore -j`),
- is self-describing (TOC records the source objects),
- fails fast on truncation (`pg_restore --exit-on-error --single-transaction`).

### 2.2 Live backup evidence (actual command, exit 0)

```
$ powershell.exe -NoProfile -ExecutionPolicy Bypass -File scripts/backup_postgres.ps1

[backup] Database : church_management
[backup] Container: church_postgres
[backup] Target   : D:\xampp\htdocs\CHproject\backups\church_management_20261219T074729Z.dump
[backup] Format   : pg_dump custom (-Fc, zlib -9, --no-owner --no-acl)
[backup] Retention: no backups older than 30 days.
[backup] OK: ...\church_management_20261219T074729Z.dump (238740 bytes, sha256=4f5b1c23...a5515, archive entries=573)
EXIT=0
```

Metadata (`backups/church_management_20261219T074729Z.meta.json`):

| Field | Value |
|---|---|
| source | `church_postgres` / `church_management` |
| PostgreSQL | 15.20 |
| format | `pg_dump -Fc`, zlib level 9 |
| bytes | 238,740 |
| sha256 | `4f5b1c235f5d8c2bac2617394ed53a9ad1bd435d0006ab81eb09b44b1d5a5515` |
| duration | 1.49 s |
| dump exit code | 0 |
| `pg_restore --list` | OK, 573 archive entries |
| encrypted | false |
| retention | 30 days |

A first run at `07:47:12Z` also produced a valid archive (238,661 bytes, 573
entries). Its only defect was a cleanup `rm` running as the wrong user (a
cosmetic temp-file permission error); the script was fixed to clean up as root
and the second run completed with exit 0. Both archives remain in `backups/`
and neither was overwritten.

Evidence: `docs/security/evidence/phase11/02-backup-run.txt`.

---

## 3. B. Restore test (mandatory) — EXECUTED

### 3.1 Isolated target design

A dedicated disposable PostgreSQL container was created **before** restoring:

| Property | Value | Why it is isolated |
|---|---|---|
| Container | `church_restore_verify` | Does not share the dev container or its volumes |
| Image | `chproject-postgres` (PostgreSQL 15.20) | Same engine version as source |
| Data volume | `p11_restore_data` (new) | Separate storage; never touches `chproject_postgres_data` |
| Network | `p11_restore_net` (new) | Not attached to `chproject_church_network` or the dev DB |
| Host port | **none** | Unreachable from the host/LAN; only internal DNS |
| Auth | `POSTGRES_HOST_AUTH_METHOD=trust` | Disposable, no credential to leak; no password in any argv |
| Target database | `church_management_restore` | Created fresh inside the disposable instance |
| Dev DB reachable from it? | **No** (different bridge network, no host port) | Cannot connect to or overwrite the source |

Pre-creation checks confirmed the container name, volume and network did not
exist (`docker volume ls`, `docker network ls`), and the database name
`church_management_restore` does not exist on the source server (`\l`).

> Note: a host port mapping `127.0.0.1:55432` was attempted first and rejected by
> the host's Hyper-V excluded port range. The container was created without a
> published port instead — which is *more* isolated — and all checks run via
> `docker exec` and container-internal DNS.

### 3.2 Restore command (actual, exit 0)

```
$ docker cp backups\church_management_20261219T074729Z.dump church_restore_verify:/tmp/restore.dump
$ docker exec church_restore_verify psql -U postgres -tAc "CREATE DATABASE church_management_restore;"
CREATE DATABASE
$ docker exec church_restore_verify pg_restore -U postgres -d church_management_restore \
      --no-owner --no-acl --exit-on-error --single-transaction /tmp/restore.dump
RESTORE_EXIT=0
```

`--single-transaction` guarantees an all-or-nothing restore; `--exit-on-error`
would have aborted on the first failing object.

### 3.3 Verification results (`scripts/verify_restore.ps1`, exit 0)

```
== Connectivity ==
  church_postgres/church_management -> church_management
  church_restore_verify/church_management_restore -> church_management_restore

Check                        Source   Restored  Match
table_count                  45       45        True
migrations_count             120      120       True
migrations_last              120      120       True
fk_constraints_count         116      116       True
unique_constraints_count     181      181       True
indexes_count                185      185       True
extensions                   pgcrypto,plpgsql,uuid-ossp  (same)  True
users_count                  22       22        True
churches_count               3        3         True
attendances_count            3        3         True
points_count                 3        3         True
qr_invites_count             7        7         True
personal_access_tokens_count 8        8         True
stages_count                 4        4         True
classes_count                3        3         True
audit_logs_count             42       42        True

== Table list parity ==
  identical_table_list=True (45 tables)

== Per-table exact row count parity ==
  VOLATILE runtime table: sessions source=182 restored_snapshot=177 (delta=+5 created after dump)
  compared_tables=45 mismatches=0 volatile_runtime_tables=1

== Foreign-key orphan check (all FKs, restored DB) ==
  unvalidated_fk_constraints=0
  fk_checked=116 orphan_rows=0

== Tenant relationship sanity (restored) ==
  tables_with_church_id=29 tenant_orphans=0

RESULT: PASS — restored database matches source
EXIT=0
```

**Interpretation of the `sessions` delta:** `sessions` is live runtime data
(`SESSION_DRIVER=database`) written continuously by the running dev app. The
dump captured 177 rows at 07:47:29Z; by the time of comparison the source had
grew to 182. Every non-runtime table matched exactly, and the restored snapshot
is internally consistent. This is expected behaviour, not data loss.

### 3.4 Application compatibility (test-only connection)

A one-off container from the existing `chproject_app` image was started on
`p11_restore_net` only, with the repository mounted **read-only**, pointed at
`church_restore_verify:5432 / church_management_restore`, and `APP_ENV=production`:

```
db=church_management_restore
driver=pgsql
users=22
churches=3
migrations=120
migrations_last_batch=2
migrate_status_exit=0
migrate_status_pending_rows=0
EXIT=0
```

Laravel booted against the restored database, Eloquent resolved tenant rows,
and `migrate:status` reported **zero pending migrations**. No write occurred to
the restored DB.

Evidence: `docs/security/evidence/phase11/02-restore-verify.txt`,
`02-app-compat-restore.txt`.

### 3.5 Restore duration (measured)

A second restore into a throwaway database `church_management_restore_timing`
(the same dump, then dropped) measured **2.85 s** wall-clock.

---

## 4. C. Recovery objectives (proposed targets — NOT production-validated)

| Objective | Proposed target | Status |
|---|---|---|
| **RPO** | 24 hours (daily logical backup) | Proposed. Achievable with this script on a daily schedule. Not yet scheduled (§5). |
| **RTO** | ≤ 4 hours for a full restore + verification + cutover | Proposed. The **data restore itself** for the dev-sized database measured 2.85 s; the 4 h budget covers provisioning, restore at production volume, validation and DNS cutover. Production-volume timing has **not** been measured. |
| Backup frequency | Daily 02:00 local + before every migration release | Proposed. Requires host cron/Task Scheduler (not configured — blocker). |
| Retention | 30 days local, opt-in prune; 90 days offsite | Local implemented (dry-run default). Offsite blocked (§6). |
| Recovery procedure | §3.2 commands against a fresh target; never restore over the source | Documented & exercised. |
| Failure notification | Alert when backup job exits non-zero or last backup age > 26 h | **Not implemented** — depends on monitoring/alert delivery (Section 7, no SMTP). |

> These are **targets**, not measured production guarantees. Phase 11 does not
> claim production RPO/RTO until a scheduler and offsite copy exist.

---

## 5. Operational guidance (for the deployment target)

```sh
# daily backup (POSIX host / cron)
0 2 * * *  cd /srv/chchurch && sh backup_postgres.sh >> /var/log/chchurch-backup.log 2>&1
```

For a **remote** PostgreSQL target, do not pass the password on the command
line. Either use a 0600 `~/.pgpass`/`PGPASSFILE` or a connection URI supplied
through the orchestrator's secret store, and ensure the backup directory is
mode 700 / files 600.

---

## 6. Explicit limitations / blockers

| Requirement | Status | Detail |
|---|---|---|
| Encryption at rest of backup files | ⚠️ **BLOCKED (external)** | No `gpg`/`age`/`7z`/KMS available on this host, and no key-management service is provisioned. Implementing ad-hoc encryption with a key stored next to the backup would be security theatre. Requires a KMS or pre-provisioned recipient key. Metadata records `encrypted=false` so nobody mistakes the files for encrypted. |
| Offsite / independent copy | ⚠️ **BLOCKED (external)** | No S3/MinIO/GCS bucket or credentials. Backups live on the same host as the database volume — this does **not** protect against host loss. |
| Scheduled execution | ⚠️ **NOT CONFIGURED** | No host cron/Task Scheduler or orchestrator job was created. Manual execution is verified. |
| Backup failure alerting | ⚠️ **BLOCKED (external)** | No SMTP relay (Section 7). |
| Production-volume RTO | ⚠️ **NOT MEASURED** | Only the 238 KB development dataset was restored. |

**A successful backup without a successful restore is not a pass — and here the
restore succeeded.** The remaining items are external-dependency or
scheduling items and are carried into the final decision as conditions.

---

## 7. Section verdict

| Check | Result |
|---|---|
| Backup created | ✅ 238,740 bytes, sha256 recorded, `pg_restore --list` 573 entries |
| Backup never overwrites | ✅ enforced by script + verified (two distinct files) |
| No password in command args | ✅ local socket as `postgres` user |
| Isolated restore target | ✅ separate container, volume, network, no host port |
| Restore exit code | ✅ 0 (`--single-transaction --exit-on-error`) |
| Schema / migrations / tables | ✅ 45 tables, 120 migrations |
| Record counts | ✅ 44/45 exact; `sessions` explained (volatile) |
| Foreign keys | ✅ 116 constraints, 0 orphans, 0 unvalidated |
| Unique/primary constraints | ✅ 181 (identical) |
| Tenant relationships | ✅ 29 church_id tables, 0 orphans |
| Application compatibility | ✅ Laravel boots, 0 pending migrations |
| Encryption / offsite | ⚠️ BLOCKED (external) |
