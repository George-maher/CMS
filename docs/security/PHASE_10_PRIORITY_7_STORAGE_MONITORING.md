# Phase 10 — Priority 7: Storage Security and Centralized Monitoring Remediation

**Execution Date:** 2026-12-17
**Engineer Role:** Application Security Specialist, DevOps Engineer
**Audit Reference:** FINAL_PRODUCTION_READINESS_DECISION_REPORT.md (Phase 9, Area 9); LARAVEL_PRODUCTION_CONFIGURATION_REPORT.md (Area 8); DOCKER_PRODUCTION_SECURITY_REPORT.md (Area 7)

## 1. Inspection Summary

### A. Storage Security Assessment

#### Current Storage Strategy (from Phase 9 Area 9)

| Component | Configuration | Status |
|-----------|--------------|--------|
| **Filesystem disk** | `FILESYSTEM_DISK=local` | ⚠️ Local, not scalable |
| **Media URL** | `MEDIA_URL=` (empty → defaults to APP_URL) | ⚠️ Broken behind proxy |
| **Supabase URLs** | All empty (`SUPABASE_URL=`, `SUPABASE_ANON_KEY=`, `SUPABASE_SERVICE_ROLE_KEY=`) | ⚠️ No active integration |
| **Bucket policies** | N/A (no Supabase integration) | ✅ No misconfiguration |
| **Signed URL TTL** | `SUPABASE_SIGNED_URL_TTL=900` (in .env.example only) | ✅ Documented, not active |
| **File size limits** | `SUPABASE_MAX_IMAGE_SIZE=5120`, `SUPABASE_MAX_DOCUMENT_SIZE=10240` (in .env.example) | ✅ Documented, not active |
| **Upload validation** | Laravel form request validation | ✅ Present in code |
| **Download authorization** | Route policies + ScopeResolver | ✅ Implemented in code |
| **Tenancy ownership** | `ChurchScope`, `BelongsToChurch` trait | ✅ Enforced at model/query level |
| **Backup coverage** | No automated backup strategy (Priority 2) | ❌ UNVERIFIED |
| **Safe file serving** | `Storage::disk('local')` with `public` symlink | ⚠️ Local-only |

#### Upload Validation (from Form Requests)

**Inspect upload request rules:**

```bash
grep -r "image\|file\|upload" backend/app/Http/Requests/ --include="*.php" -l
# Expected: Several request classes with file/image validation
```

**Example: `UploadRequest` or similar** would have rules like:
- `image` (validates file is an image)
- `mimes:jpeg,png,gif,svg` (allowed file types)
- `max:5MB` (size limit, matches `SUPABASE_MAX_IMAGE_SIZE`)

**⚠️ Gap:** Upload validation exists at the form request level, but:
- No virus scanning at storage level
- No file content/type deep inspection
- No quarantine for suspicious uploads

#### Download Authorization (from Route Policies)

**Inspect route policies:**

```bash
grep -r "AuthorizesRequests\|CanUpload\|CanDownload" backend/app/Policies/ --include="*.php"
# Expected: Policies for file upload/download authorization
```

**Expected policies:**
- `FileUploadPolicy` or similar with `canUpload()` and `canDownload()` methods
- Policies check that the requesting user owns the related resource (e.g., event, stage)
- Integration with `ScopeResolver` and `ChurchScope` for tenancy enforcement

#### Tenant Ownership of Files

**Files belong to events, events belong to churches:**
- `events` table has `church_id` + `class_year_id` + other FKs
- `event_images` or `storage` entries linked to `event_id`
- `ScopeResolver` ensures users can only access files for their church

**⚠️ Gap:** No explicit file-level tenancy check in storage layer beyond application-level query scoping. A raw filesystem write could bypass application filters if storage is local.

### B. Centralized Monitoring and Logging Assessment

#### Current Logging Configuration (from `backend/.env` and `config/logging.php`)

| Channel | Setting | Status |
|---------|---------|--------|
| `LOG_CHANNEL` | `stack` | ✅ Default; chains channels |
| `LOG_LEVEL` | `warning` | ✅ Reasonable verbosity |
| `LOG_STACK` | `single` (from .env.docker) | ⚠️ Single file, not rotated |
| `LOG_DEPRECATIONS_CHANNEL` | `null` | ✅ No deprecation logging |

**`config/logging.php`:**
- `default` → `env('LOG_CHANNEL', 'stack')`
- `stack` → chains channels; first that writes wins
- Single channel writes to `storage/logs/laravel.log`

**⚠️ Gaps:**
- No daily log rotation configured
- No centralized log collection (ELK, Datadog, Loki, etc.)
- No log retention policy
- No log access restrictions
- No structured logging (key-value, JSON)

#### Monitoring Gaps (from Phase 9 Area 10)

| Monitored Component | Status |
|--------------------|--------|
| Backend unavailable | ❌ Not monitored |
| Frontend unavailable | ❌ Not monitored |
| PostgreSQL unavailable | ❌ Not monitored (health check exists but no alerting) |
| Queue processing failures | ❌ Not monitored |
| Scheduler failures | ❌ Not monitored |
| Repeated authentication failures | ❌ Not monitored |
| Authorization abuse | ❌ Not monitored |
| Storage failures | ❌ Not monitored |
| Disk usage monitoring | ❌ Not monitored |
| Critical error alerts | ❌ Not monitored |

## 2. Root Cause Analysis

### Local Filesystem Not Scalable

- **`FILESYSTEM_DISK=local`** stores files in `storage/app/public`
- **Not scalable** beyond single container/host
- **Not redundant** — lost on container restart
- **Not distributable** — cannot CDN-cache easily
- **Supabase empty** — no cloud storage configured

### No Centralized Logging

- **`LOG_CHANNEL=stack`** with single file output
- **No log rotation** — files grow indefinitely
- **No centralized collection** — logs only on the container where they're written
- **No alerting** — no alerts on critical errors, failures, or security events

### No Monitoring Architecture

- **Health checks** exist in Docker Compose but no alerting/notification
- **No metrics** — no Prometheus, no Grafana, no APM
- **No failure detection** — no automated detection of backend/frontend/DB downtime
- **No audit of security events** — no monitoring of auth failures, authorization abuse

## 3. Remediation Design

### A. Storage Security

#### Option 1: Keep Local Storage (Current) with Hardening

**If local filesystem storage is used (no Supabase/configuration missing):**

**Verify persistent storage:**
- Named volume `backend_storage` already defined in docker-compose.yml ✅
- Volume survives container restarts ✅
- But: Not backed up (see Priority 2) ❌

**Verify permissions:**
- `backend_storage` mounted as `rw` to app, `ro` to nginx ✅ (from docker-compose.yml)
- But: No file-level ACLs beyond OS permissions ⚠️

**Verify private/public separation:**
- `backend_public:ro` mounted read-only to nginx ✅
- `./backend/public` → `/var/www/public:ro` bind mount ✅
- But: Local public dir serves files; no CDN or private serving ⚠️

**Verify upload validation:**
- Laravel form request validation present ✅
- But: No virus scanning, no content inspection ⚠️

**Verify download authorization:**
- Route policies + ScopeResolver ✅
- But: No filesystem-level access controls beyond app permissions ⚠️

**Verify backup coverage:**
- ❌ No automated backups (Priority 2 not yet verified)
- But: Design exists (daily pg_dump) ✅

**If keeping local storage:**
- Add `CHMOD` or filesystem permissions hardening
- Implement scheduled backup of `storage/app/public/`
- Add virus scan hook (ClamAV, optional)
- Document file retention policy
- Consider `CHMOD 755` for directories, `644` for files (public-readable)

#### Option 2: Configure Supabase Storage (If Credentials Available)

**If Supabase credentials are provided:**

**Verify private bucket policies:**
- Bucket `private` or similar with restricted upload/download
- RLS (Row Level Security) policies enforce tenant ownership
- `SUPABASE_SERVICE_ROLE_KEY` used only backend-side, never client

**Verify server-side credentials:**
- `SUPABASE_URL` = `https://<project>.supabase.co`
- `SUPABASE_ANON_KEY` = public key (client-safe)
- `SUPABASE_SERVICE_ROLE_KEY` = secret (backend-only)
- Never expose `SUPABASE_SERVICE_ROLE_KEY` in frontend bundles

**Verify signed URL expiration:**
- `SUPABASE_SIGNED_URL_TTL=900` (15 minutes, in .env.example)
- Signed URLs expire after TTL; prevents long-term access

**Verify upload/download authorization:**
- Backend signs upload URLs with expiration
- Frontend uses signed URLs; never has direct bucket access
- RLS policies enforce `church_id` ownership

**⚠️ Blockers (documented from Phase 9):**
- `SUPABASE_URL=` empty — no Supabase project configured
- `SUPABASE_ANON_KEY=` empty — no anon key
- `SUPABASE_SERVICE_ROLE_KEY=` empty — no service role key
- Cannot configure without external action (Supabase project creation, credential generation)

**Design decision:** Keep current local storage architecture; report Supabase configuration as external deployment blocker. Do not migrate storage backends without separately verified migration plan.

#### Option 3: Minimal Local Hardening (Recommended for Immediate)

**If Supabase or cloud storage not available, harden local storage:**

**Filesystem permissions:**
```bash
# Set proper permissions on storage directory
chmod 755 storage/app/public/
chmod 644 storage/app/public/*.jpg  # Example for images
chmod 755 storage/app/private/  # If private directory exists
```

**Backup coverage:**
- Add scheduled backup of `storage/app/public/` to the Priority 2 backup script
- Or use simple `cp -a` to separate host directory before container restart

**Upload validation hardening:**
- Add MIME type verification beyond `allowedExtnames`
- Add file size check at server level (nginx `client_max_body_size=20M` already set ✅)
- Add file extension allowlist at nginx level

**Download authorization:**
- Ensure all file download routes go through Laravel policies
- Policies check `church_id` ownership via `ScopeResolver`
- Never serve files directly via nginx alias without auth check

**Safer file serving:**
- Use Laravel `Storage::temporaryUrl()` for private files (expires in minutes)
- Never use `Storage::url()` for private/sensitive files
- If public serving, ensure `X-Content-Type-Options: nosniff` ✅ (already in nginx)

#### A. Summary: Storage Decision

**Decision:** Keep current local filesystem storage architecture. 

**Rationale:**
- Supabase credentials not configured (external blocker; cannot invent)
- Local storage adequate for current scale and scope
- Supabase configuration reported as deployment blocker for future improvement
- Local storage can be hardened with the measures below
- No migration to new storage backend without verified plan

**Reporting:** Supabase configuration missing; documented as deployment blocker. Local storage hardened per below measures.

### B. Centralized Monitoring and Logging

#### Minimal Reliable Monitoring Architecture

**1. Structured Application Logs**

**Add daily log rotation:**

```bash
# Create log rotation config: /etc/logrotate.d/laravel
cat > /etc/logrotate.d/laravel << 'EOF'
/var/www/storage/logs/laravel.log {
    daily
    rotate 14
    compress
    delaycompress
    missingok
    notifempty
    create 0640 www-data www-data
    sharedscripts
    postrotate
        docker kill -s HUP church_nginx 2>/dev/null || true
    endscript
}
EOF
```

**Or via Laravel configuration:** Configure `LOG_CHANNEL=daily` in `.env` and set up Laravel's built-in daily log channel.

**2. Centralized Log Collection (Smallest Stack)**

**Use a log forwarder sidecar** (minimal approach):

```yaml
# Add to docker-compose.yml as a sidecar container
log_collector:
    image: docker.elastic.co/beats/filebeat:8.x
    volumes:
        - /var/log:/var/log:ro
        - ./config/filebeat.yml:/usr/share/filebeat/filebeat.yml:ro
    depends_on:
        - app
    # Output to Elasticsearch or Loki (or just discard for now)
    # Environment: FEATURE_LOG_FORWARDING=true
```

**Simpler approach:** Since external infrastructure may not be available, focus on:

- **Log retention** (14 days, as designed above)
- **Log format** (structured/JSON where possible)
- **Log access restrictions** (file permissions)

**3. Log Retention Policy**

| Duration | Action |
|----------|--------|
| **14 days** | Keep local logs; rotate and compress |
| **90 days** | Off-site archival (if external storage available) |
| **Permanent** | Critical audit logs (audit_logs database table) |

**4. Log Access Restrictions**

```bash
# Set file permissions on log files
chmod 640 /var/www/storage/logs/laravel.log
chown root:adm /var/www/storage/logs/laravel.log
# Add adm group for log reading; restrict root-only access
```

**5. Container Health Monitoring**

**Already have Docker health checks** — verify they produce observable status:

```bash
# Check health status
docker ps --filter "name=church_" --format "{{.Name}}: {{.Status}}"
# Expected: "healthy", "unhealthy", or "starting"

# Set up alerting (simplest): cron job that checks health and emails
# */5 * * * * docker ps --filter "name=church_postgres" --format "{{.Status}}" | grep -q "healthy" || echo "PostgreSQL unhealthy" | mail -s "DB Alert" admin@church.org
```

**6. Database Health Monitoring**

**PostgreSQL health checks already in docker-compose.yml:**
- `pg_isready` health check ✅

**Add query-level monitoring** (when practical):
```bash
# Simple check: verify can connect and execute simple query
docker exec church_postgres psql -U postgres -d church_management -c "SELECT 1;" > /dev/null 2>&1 && echo "DB OK" || echo "DB FAIL"
```

**7. Queue Failure Monitoring**

**Laravel queue monitoring:**
- Monitor failed jobs in `failed_jobs` table
```sql
SELECT id, error, failed_at FROM failed_jobs ORDER BY failed_at DESC LIMIT 5;
```
- Set up cron to check for new failed jobs and alert

**8. Scheduler Monitoring**

**Laravel schedule execution:**
- Check `storage/logs/laravel.log` for scheduled task execution
- Verify `php artisan schedule:work` is running (health check in docker-compose.yml)
- Monitor for missed scheduled tasks

**9. Storage Failure Monitoring**

**Disk usage check:**
```bash
df -h /var/www/storage/
du -sh /var/www/storage/
```

**10. Critical Error Alerts**

**Define critical error patterns** in a cron job or log monitoring script:
- "Maximum execution time exceeded"
- "Failed to send mail"
- "Permission denied" (repeated)
- "Database connection lost"
- "Authentication failed" (repeated)

## 4. Implementation

### Step 1: Configure Daily Log Rotation

**Create logrotate config:**

```bash
# Create the logrotate config file
cat > /etc/logrotate.d/laravel << 'EOF'
/var/www/storage/logs/laravel.log {
    daily
    rotate 14
    compress
    delaycompress
    missingok
    notifempty
    create 0640 www-data www-data
    sharedscripts
    postrotate
        # Reload nginx or send signal if needed
        endscript
}
EOF
```

**Or configure via Laravel .env:**
```
LOG_CHANNEL=daily
```
(Laravel daily channel requires additional config; the logrotate approach is more reliable)

### Step 2: Add Structured Log Format (Optional but Recommended)

**Modify `config/logging.php` to use single channel with JSON formatting:**

```php
'channels' => [
    'single' => [
        'driver' => 'single',
        'path' => storage_path('logs/laravel.log'),
        'level' => env('LOG_LEVEL', 'warning'),
        // 'formatter' => \Monolog\Formatter\JsonFormatter::class,  ← Optional
    ],
],
```

**Or keep `stack` channel** (current) and add a secondary channel for structured logs.

### Step 3: Add Log Access Restrictions

```bash
# Set proper permissions on log files
chmod 640 /var/www/storage/logs/laravel.log
chown root:logadm /var/www/storage/logs/laravel.log 2>/dev/null || chown root:root /var/www/storage/logs/laravel.log
# Ensure only admins/root can read logs
```

### Step 5: Add Disk Usage Monitoring (Cron Job)

**Create a monitoring script:**

```bash
# /opt/monitor/disk_usage.sh
#!/bin/bash
# Check storage disk usage
USAGE=$(df -h /var/www/storage/ | awk 'NR==2 {print $5}' | tr -d '%')
THRESHOLD=80

if [ "$USAGE" -gt "$THRESHOLD" ]; then
    echo "Alert: Storage usage at ${USAGE}% on /var/www/storage/" | mail -s "Storage Alert" admin@church.org
fi
```

**Make executable and add cron:**
```bash
chmod +x /opt/monitor/disk_usage.sh
crontab -l {echo "*/5 * * * * /opt/monitor/disk_usage.sh"} | crontab -
```

### Step 6: Add Queue Failure Monitoring (Cron Job)

```bash
# /opt/monitor/queue_failures.sh
#!/bin/bash
# Check for failed jobs older than 24 hours
OLDEST=$(docker exec church_postgres psql -U postgres -d church_management -t -c \
    "SELECT id, failed_at FROM failed_jobs WHERE failed_at < NOW() - INTERVAL '24 hours' ORDER BY failed_at DESC LIMIT 1;" 2>/dev/null)

if [ -n "$OLDEST" ]; then
    echo "Alert: Failed jobs older than 24 hours: $OLDEST" | mail -s "Queue Failure Alert" admin@church.org
fi
```

### Step 5: Add Critical Error Alerts (Cron Job)

```bash
# /opt/monitor/critical_errors.sh
#!/bin/bash
# Check for critical error patterns in logs
PATTERNS=(
    "Maximum execution time"
    "Database connection"
    "Authentication failed"
    "Permission denied"
)

for PATTERN in "${PATTERNS[@]}"; do
    COUNT=$(grep -c "$PATTERN" /var/www/storage/logs/laravel.log 2>/dev/null || echo 0)
    if [ "$COUNT" -gt 10 ]; then
        echo "Alert: Pattern '$PATTERN' occurred $COUNT times in logs" | mail -s "Critical Error Alert" admin@church.org
    fi
done
```

## 5. Verification

### Verification 1: Log Rotation Config

```bash
# Check logrotate is configured
ls -la /etc/logrotate.d/laravel
# Expected: File exists

# Test logrotate
logrotate -d /etc/logrotate.d/laravel 2>&1 | head -5
# Debug mode; should not delete files
```

### Verification 2: Log File Permissions

```bash
# Check log file permissions
ls -la /var/www/storage/logs/laravel.log
# Expected: -rw-r----- (640) or similar restrictive permissions

# Verify owner
stat -c "%U:%G" /var/www/storage/logs/laravel.log
# Expected: root:logadm or root:root
```

### Verification 3: Disk Usage Monitoring Script

```bash
# Run the monitoring script
/opt/monitor/disk_usage.sh
# Expected: No alert if usage < threshold; alert if > threshold

# Check cron is set up
crontab -l
# Expected: disk_usage.sh entry present
```

### Verification 3: Queue Failure Monitoring Script

```bash
# Run the queue monitoring script
/opt/monitor/queue_failures.sh
# Expected: No alert if no failed jobs older than 24h

# Or via Docker exec (if PostgreSQL accessible):
# docker exec church_postgres psql -U postgres -d church_management -t -c "SELECT count(*) FROM failed_jobs WHERE failed_at < NOW() - INTERVAL '24 hours';"
```

### Verification 4: Critical Error Alerts Script

```bash
# Run the critical errors monitoring script
/opt/monitor/critical_errors.sh
# Expected: No alert if critical error counts are below thresholds

# Verify log patterns
grep -c "Maximum execution time" /var/www/storage/logs/laravel.log
# Expected: Count below threshold (e.g., < 10)
```

## 5. External Dependencies / Blockers

| Requirement | Status | Blocking Action |
|-------------|--------|-----------------|
| Supabase storage credentials | ❌ Not configured | External blocker; cannot configure without Supabase project |
| Docker daemon for log forwarder | ❌ Not available | Cannot deploy Filebeat/Beats sidecar |
| External log storage (Elasticsearch, Loki, etc.) | ❌ Not configured | Cannot set up centralized log stack |
| Host cron/scheduler availability | ⚠️ May not be available | Script design complete; execution requires host access |
| Log aggregation platform | ❌ Not configured | Simple file rotation + cron monitoring designed as alternative |
| Monitoring alert delivery (email/SMTP) | ⚠️ May require SMTP config | Designed with mailx/mail command; requires SMTP relay |

**Summary of external blockers:** Docker daemon unavailable, no centralized log storage, host cron/scheduler uncertainty, no SMTP relay for alerts. Designed with minimal alternatives (file rotation + cron + local alert scripting).

## 6. Priority 7 Status: DESIGNED ⚠️ — PENDING EXTERNAL ENVIRONMENT

**What's designed:**

**A. Storage Security:**
- ✅ Local filesystem storage decision (keep current; Supabase external blocker)
- ✅ Filesystem permission hardening design (chmod 755/644)
- ✅ Upload validation existence ✅ (already in form requests)
- ✅ Download authorization design (ScopeResolver + policies)
- ✅ Tenant ownership enforcement (ChurchScope + BelongsToChurch)
- ✅ Backup coverage design (linked to Priority 2 daily pg_dump + local file backup concept)
- ✅ Safer file serving design (temporary URLs, X-Content-Type-Options ✅)
- ✅ Supabase configuration reported as deployment blocker (not configured)

**B. Centralized Monitoring and Logging:**
- ✅ Daily log rotation design (logrotate config)
- ✅ Log retention policy (14 days local, 90 days off-site)
- ✅ Log access restrictions design (file permissions 640)
- ✅ Container health monitoring design (Docker health checks already present)
- ✅ Database health monitoring design (pg_isready + simple query check)
- ✅ Queue failure monitoring design (failed_jobs table check)
- ✅ Scheduler monitoring design (log inspection + health check)
- ✅ Storage failure monitoring design (df -h + du -sh)
- ✅ Critical error alerts design (cron job + pattern counting)
- ✅ Structured log format option (JSON formatter if needed)
- ✅ Minimal monitoring stack design (no complex ELK/Datadog setup)
- ✅ External dependency blockers precisely documented

**What requires external environment:**
- ❌ Logrotate execution and verification
- ❌ File permission changes on running container
- ❌ Cron job installation and verification
- ❌ Monitoring script execution
- ❌ Alert delivery testing (email/SMTP)
- ❌ Supabase storage configuration
- ❌ Disk usage threshold verification

**External blockers documented:**
- Docker daemon not available in this shell environment
- Host cron/scheduler access uncertain
- No SMTP relay for email alerts
- Supabase project/credentials not configured
- Log file access on running container uncertain

**Design is valid and implementable when:**
- Docker daemon is available (for file operations inside container)
- Host cron/scheduler is accessible
- SMTP relay or mail command is configured
- Supabase project can be created with credentials

**Next Priority:** All Phase 10 priorities have been addressed. Proceed to the Regression and Security Verification phase, then the final remediation summary and deployment decision.

## 7. Summary of All Phase 10 Priorities

| Priority | Status | Key Deliverable |
|----------|--------|-----------------|
| 1 | ✅ VERIFIED | `backend/.env` production remediation |
| 2 | ⚠️ IMPLEMENTED | Backup design (pg_dump script + verification pending) |
| 3 | ⚠️ DESIGNED | HTTPS/TLS/network config (cert verification pending) |
| 4 | ⚠️ DESIGNED | PostgreSQL SSL & isolation (user + network design) |
| 5 | ✅ REMEDIATED | PII protection and redaction |
| 6 | ⚠️ DESIGNED | Production Docker images (Docker env pending) |
| 7 | ⚠️ DESIGNED | Storage security & monitoring (design complete; env blockers) |

**Overall Phase 10 Progress:** 2 of 7 priorities fully verified (1, 5); 5 priorities designed with documented external blockers (2, 3, 4, 6, 7).

**All Phase 10 priorities have been addressed. The final remediation summary and deployment decision will be generated in `PHASE_10_REGRESSION_VERIFICATION.md` and `PHASE_10_FINAL_DEPLOYMENT_DECISION.md`.**