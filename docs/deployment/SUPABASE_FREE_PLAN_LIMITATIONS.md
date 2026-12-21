# Supabase Free Plan Operational Limitations

This document outlines the limitations of the Supabase Free Plan and the operational mitigations for the Church Management System.

## Database Size Limit

- **Limit**: 500 MB maximum database size.
- **Impact**: The CMS must monitor database growth and purge unused data regularly.
- **Mitigation**:
  - Schedule regular reviews of large tables (audit logs, event history).
  - Archive old data to external storage (not within Supabase).
  - Do not store large binary files in the database; use Supabase Storage or local file system instead.
  - Set up alerts when database size approaches 400 MB (80% of limit).

## Project Pausing After Low Activity

- **Limit**: Supabase may pause the project after periods of low activity (no connections).
- **Impact**: After a period of inactivity, new connections may take longer to establish as the database restarts.
- **Mitigation**:
  - Configure a health-check mechanism that sends a lightweight query at regular intervals.
  - Do not create fake health-check traffic solely to evade platform inactivity policies (this violates platform terms).
  - Accept that initial connection after pausing may take a few seconds; the application should gracefully handle reconnection.
  - Monitor the Supabase dashboard for project status changes.

## No Automatic Daily Database Backups

- **Limit**: Supabase Free Plan does NOT provide automatic daily database backups.
- **Impact**: If the database is corrupted or data is accidentally deleted, there is no built-in backup restore.
- **Mitigation** (see `docs/deployment/SUPABASE_BACKUP_RESTORE_PLAN.md` for full details):
  - **Scheduled logical backups**: Use `pg_dump` via Supabase CLI or custom cron job to export the database daily.
  - **Encrypted backup artifacts**: Backups are encrypted with a symmetric key before storage.
  - **Storage outside Supabase**: Backup files are stored in an external object storage (e.g., AWS S3, MinIO, or self-hosted solution).
  - **Restricted backup access**: Backup encryption keys are separate from Supabase credentials; access is limited to authorized operations personnel.
  - **Retention policy**: 30 days of daily full logical backups (pg_dump has no incremental mode); optional weekly/monthly copies per `docs/deployment/SUPABASE_BACKUP_RESTORE_PLAN.md`.
  - **Restore procedure**: Documented step-by-step process to restore from backup into a disposable PostgreSQL database, then migrate data back.
  - **Integrity verification**: Backup checksums (SHA-256) are recorded and verified against the restored database.
  - **Test restores**: Periodically test the restore procedure in a separate disposable database to validate backup integrity.

> **Do not upload backups to public storage.** Backup files contain database data and must be stored in encrypted, access-controlled storage.

> **Do not delete existing backups.** Maintain the backup retention policy without manual deletion.

## IPv6 Requirement for Direct Connection

- **Limit**: Supabase Direct Connection uses IPv6 by default. Some network environments do not support IPv6 outbound egress.
- **Impact**: If the production hosting environment does not support IPv6, the Direct Connection will fail.
- **Mitigation**:
  - Verify IPv6 connectivity before committing to Direct Connection.
  - If IPv6 is unavailable, use Session Pooler (`sslmode=require`) as an alternative, but note that hostname verification (`verify-full`) will not be available.
  - Document the blocker and present alternatives to the project owner.

## Potential Impact on Church Attendance and Login Availability

- **Limit**: The Free Plan's 500 MB limit and project pausing may affect system availability.
- **Impact**:
  - Attendance recording could be delayed if the database is paused.
  - Login sessions may be disrupted during database restart.
  - Large event files or attachments could quickly consume the 500 MB limit.
- **Mitigation**:
  - Monitor database size and connection activity weekly.
  - Keep uploaded files (attachments, images) in Supabase Storage or local persistent storage, NOT in the database.
  - Have a rollback plan to Session Pooler if Free Plan limitations prove unacceptable for production workloads.

## Summary of Free Plan Constraints

| Constraint | Free Plan | Mitigation |
|------------|-----------|------------|
| Database size | 50 MB — 500 MB | Regular monitoring, data archiving |
| Automatic backups | None | Scheduled pg_dump backups, external storage |
| Project pausing | After low activity | Health-check pings, accept restart delay |
| IPv6 | Required for Direct Connection | Verify compatibility; fallback to pooler |
| Connection poolers | Transaction pooler only | Direct Connection requires custom setup |
| Maximum concurrent connections | ~100 | Monitor and optimize queries |
| Storage size | 1 GB — 100 GB (per bucket) | Use separate storage for media |

## Operational Monitoring and Backup Plan

1. **Daily**: Run `pg_dump` backup and upload to external encrypted storage.
2. **Weekly**: Check database size, compare against 500 MB limit.
3. **Weekly**: Send a lightweight query to keep the project "warm" (not fake traffic, just regular usage).
4. **Monthly**: Test restore from backup in disposable database.
5. **Ongoing**: Monitor Supabase dashboard for project status, connection counts, and storage usage.
6. **Contingency**: If 500 MB limit is reached, purge old audit logs or archived data before considering a plan upgrade.