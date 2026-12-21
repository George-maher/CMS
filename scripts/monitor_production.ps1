#requires -Version 5.1
<#
.SYNOPSIS
Phase 11 production monitoring probe for the isolated production stack.

.DESCRIPTION
Performs read-only operational checks against the Phase 11 production compose
stack and reports PASS / WARN / FAIL lines. No passwords, tokens, cookies or
log message bodies are printed or transmitted; only counts and status values.

Checks:
  - container presence, running state, healthcheck status and restart count
  - explicit bounded container log configuration (local driver, 10m x 5)
  - application process roles (supervisord, php-fpm, nginx, queue, scheduler)
  - PostgreSQL readiness, TLS enforcement and least-privilege app role
  - failed_jobs count
  - storage volume usage and filesystem percentage
  - application log written to stderr (no laravel.log growth in storage)
  - recent ERROR/CRITICAL/FATAL line counts in app and database logs
  - optional public HTTPS health endpoint probe

Alerting:
  Set MONITOR_ALERT_WEBHOOK_URL to POST the JSON summary when any check is
  WARN or FAIL. The URL value itself is never printed. Without it, alerts are
  emitted to stdout only and this is reported as sink=stdout-only.

.EXAMPLE
  pwsh scripts/monitor_production.ps1
  powershell -NoProfile -File scripts/monitor_production.ps1
#>
[CmdletBinding()]
param(
    [string]$AppContainer = 'prodtest_app',
    [string]$PostgresContainer = 'prodtest_postgres',
    [string]$FrontendContainer = 'prodtest_frontend',
    [string]$NginxContainer = 'prodtest_nginx',
    [string]$Database = 'church_management',
    [string]$AppRole = 'church_app',
    [int]$DiskWarnPercent = 80,
    [int]$StorageWarnMb = 2048,
    [int]$FailedJobsWarn = 1,
    [int]$LogErrorWarn = 1,
    [string]$LogSince = '10m',
    [string]$PublicBaseUrl = 'https://localhost:8443',
    [switch]$InsecureTls
)

$ErrorActionPreference = 'Stop'
$checks = New-Object System.Collections.ArrayList

function Add-Check {
    param(
        [string]$Name,
        [ValidateSet('PASS', 'WARN', 'FAIL')]
        [string]$Status,
        [string]$Detail
    )
    $null = $checks.Add([pscustomobject]@{ Name = $Name; Status = $Status; Detail = $Detail })
}

function Invoke-Cmd {
    param([string]$CommandLine)
    $output = & cmd.exe /c $CommandLine 2>$null
    return [pscustomobject]@{
        ExitCode = $LASTEXITCODE
        Output   = (($output | Out-String).Trim())
    }
}

function Get-SingleLine {
    param([string]$CommandLine)
    $result = Invoke-Cmd $CommandLine
    if ($result.ExitCode -ne 0) { return '' }
    return (($result.Output -split "`r?`n") | Select-Object -First 1).Trim()
}

# ---------------------------------------------------------------------------
# 1. Containers: state, healthcheck, restarts, log configuration
# ---------------------------------------------------------------------------
$containers = @($PostgresContainer, $AppContainer, $FrontendContainer, $NginxContainer)
foreach ($container in $containers) {
    $result = Invoke-Cmd ("docker inspect " + $container)
    if ($result.ExitCode -ne 0) {
        Add-Check "container:$container" 'FAIL' 'missing'
        continue
    }
    try {
        $info = $result.Output | ConvertFrom-Json
    } catch {
        Add-Check "container:$container" 'FAIL' 'inspect_parse_error'
        continue
    }
    $state = [string]$info.State.Status
    $health = if ($info.State.PSObject.Properties.Name -contains 'Health' -and $info.State.Health) { [string]$info.State.Health.Status } else { 'none' }
    $restarts = [int]$info.RestartCount
    if ($state -ne 'running') {
        Add-Check "container:$container" 'FAIL' "state=$state health=$health restarts=$restarts"
    } elseif ($health -ne 'healthy') {
        Add-Check "container:$container" 'WARN' "state=$state health=$health restarts=$restarts"
    } elseif ($restarts -gt 0) {
        Add-Check "container:$container" 'WARN' "state=$state health=$health restarts=$restarts"
    } else {
        Add-Check "container:$container" 'PASS' "state=$state health=$health restarts=$restarts"
    }

    $logType = [string]$info.HostConfig.LogConfig.Type
    $logOpts = $info.HostConfig.LogConfig.Config
    $maxSize = if ($logOpts -and $logOpts.PSObject.Properties.Name -contains 'max-size') { [string]$logOpts.'max-size' } else { '' }
    $maxFile = if ($logOpts -and $logOpts.PSObject.Properties.Name -contains 'max-file') { [string]$logOpts.'max-file' } else { '' }
    if ($logType -eq 'local' -and $maxSize -eq '10m' -and $maxFile -eq '5') {
        Add-Check "logs:$container" 'PASS' "driver=$logType max-size=$maxSize max-file=$maxFile"
    } else {
        Add-Check "logs:$container" 'WARN' "driver=$logType max-size=$maxSize max-file=$maxFile"
    }
}

# ---------------------------------------------------------------------------
# 2. Application process roles
# ---------------------------------------------------------------------------
$psResult = Invoke-Cmd ("docker exec " + $AppContainer + " ps -eo user,args")
if ($psResult.ExitCode -ne 0) {
    Add-Check 'app:processes' 'FAIL' 'ps_unavailable'
} else {
    $psLines = $psResult.Output -split "`r?`n"
    $hasSupervisor = [bool]($psLines | Where-Object { $_ -match '^\s*root\s+.*supervisord' })
    $hasPhpFpm = [bool]($psLines | Where-Object { $_ -match '^\s*root\s+.*php-fpm: master process' })
    $fpmWorkers = @($psLines | Where-Object { $_ -match '^\s*www-data\s+.*php-fpm: pool www' }).Count
    $hasNginx = [bool]($psLines | Where-Object { $_ -match '^\s*root\s+.*nginx: master process' })
    $nginxWorkers = @($psLines | Where-Object { $_ -match '^\s*www-data\s+.*nginx: worker process' }).Count
    $hasQueue = [bool]($psLines | Where-Object { $_ -match '^\s*www-data\s+.*artisan queue:work' })
    $hasScheduler = [bool]($psLines | Where-Object { $_ -match '^\s*www-data\s+.*artisan schedule:work' })
    $details = "supervisord=$hasSupervisor php-fpm-master=$hasPhpFpm workers=$fpmWorkers nginx-master=$hasNginx nginx-workers=$nginxWorkers queue-www-data=$hasQueue scheduler-www-data=$hasScheduler"
    if ($hasSupervisor -and $hasPhpFpm -and $fpmWorkers -gt 0 -and $hasNginx -and $nginxWorkers -gt 0 -and $hasQueue -and $hasScheduler) {
        Add-Check 'app:processes' 'PASS' $details
    } else {
        Add-Check 'app:processes' 'FAIL' $details
    }
}

# ---------------------------------------------------------------------------
# 3. PostgreSQL readiness, TLS and least-privilege role
# ---------------------------------------------------------------------------
$pgReady = Get-SingleLine ("docker exec " + $PostgresContainer + " pg_isready -U postgres -d " + $Database)
if ($pgReady -match 'accepting connections') {
    Add-Check 'db:ready' 'PASS' $pgReady
} else {
    Add-Check 'db:ready' 'FAIL' "status=$pgReady"
}

$sslOn = Get-SingleLine ("docker exec " + $PostgresContainer + " psql -U postgres -d " + $Database + " -tAc ""select current_setting('ssl')""")
if ($sslOn -eq 'on') {
    Add-Check 'db:ssl' 'PASS' 'ssl=on'
} else {
    Add-Check 'db:ssl' 'FAIL' "ssl=$sslOn"
}

$roleLine = Get-SingleLine ("docker exec " + $PostgresContainer + " psql -U postgres -d " + $Database + " -tAc ""select rolname||'|'||rolsuper||'|'||rolcreatedb||'|'||rolcreaterole from pg_roles where rolname='" + $AppRole + "'""")
$expectedRole = "$AppRole|false|false|false"
if ($roleLine -eq $expectedRole) {
    Add-Check 'db:app_role' 'PASS' "$AppRole superuser=false createdb=false createrole=false"
} else {
    Add-Check 'db:app_role' 'FAIL' "role_check=$roleLine"
}

$failedJobsRaw = Get-SingleLine ("docker exec " + $PostgresContainer + " psql -U postgres -d " + $Database + " -tAc ""select count(*) from failed_jobs""")
$failedJobs = 0
if ([int]::TryParse($failedJobsRaw, [ref]$failedJobs)) {
    if ($failedJobs -ge $FailedJobsWarn) {
        Add-Check 'queue:failed_jobs' 'WARN' "count=$failedJobs"
    } else {
        Add-Check 'queue:failed_jobs' 'PASS' "count=$failedJobs"
    }
} else {
    Add-Check 'queue:failed_jobs' 'WARN' "count=unavailable"
}

# ---------------------------------------------------------------------------
# 4. Application configuration and storage/log hygiene
# ---------------------------------------------------------------------------
$logChannel = Get-SingleLine ("docker exec " + $AppContainer + " php -r ""require '/var/www/vendor/autoload.php'; `$a = require '/var/www/bootstrap/app.php'; `$a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo config('logging.default');""")
if ($logChannel -eq 'stderr') {
    Add-Check 'app:log_channel' 'PASS' 'stderr'
} else {
    Add-Check 'app:log_channel' 'WARN' "channel=$logChannel"
}

$laravelLog = Invoke-Cmd ("docker exec " + $AppContainer + " sh -c ""test -s /var/www/storage/logs/laravel.log && echo present || echo absent""")
if ($laravelLog.Output -eq 'absent') {
    Add-Check 'app:log_volume' 'PASS' 'no laravel.log in storage volume'
} else {
    Add-Check 'app:log_volume' 'WARN' 'laravel.log present in storage volume'
}

$storageKbRaw = Get-SingleLine ("docker exec " + $AppContainer + " du -sk /var/www/storage")
$storageKb = 0
if ($storageKbRaw -match '^(\d+)') { $storageKb = [int]$Matches[1] }
$storageMb = [math]::Round($storageKb / 1024, 2)
if ($storageMb -ge $StorageWarnMb) {
    Add-Check 'storage:usage' 'WARN' "size_mb=$storageMb threshold_mb=$StorageWarnMb"
} else {
    Add-Check 'storage:usage' 'PASS' "size_mb=$storageMb threshold_mb=$StorageWarnMb"
}

$diskPctRaw = Get-SingleLine ("docker exec " + $AppContainer + " sh -c ""df -P /var/www/storage | awk 'NR==2 {gsub(/%/,\""\"" ,`$5); print `$5}'""")
$diskPct = 0
if ([int]::TryParse($diskPctRaw, [ref]$diskPct)) {
    if ($diskPct -ge $DiskWarnPercent) {
        Add-Check 'storage:filesystem' 'WARN' "used_percent=$diskPct threshold=$DiskWarnPercent"
    } else {
        Add-Check 'storage:filesystem' 'PASS' "used_percent=$diskPct threshold=$DiskWarnPercent"
    }
} else {
    Add-Check 'storage:filesystem' 'WARN' 'unavailable'
}

# ---------------------------------------------------------------------------
# 5. Recent error line counts (counts only; message bodies are never copied)
# ---------------------------------------------------------------------------
function Get-RecentErrorCount {
    param([string]$Container)
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = 'docker'
    $psi.Arguments = "logs --since $LogSince $Container"
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    $psi.UseShellExecute = $false
    $proc = [System.Diagnostics.Process]::Start($psi)
    $stdout = $proc.StandardOutput.ReadToEnd()
    $stderr = $proc.StandardError.ReadToEnd()
    $proc.WaitForExit()
    $combined = $stdout + "`n" + $stderr
    $count = 0
    foreach ($line in ($combined -split "`r?`n")) {
        if ($line -cmatch '\b(ERROR|CRITICAL|FATAL|PANIC|Uncaught)\b') { $count++ }
    }
    return $count
}
$appErrors = Get-RecentErrorCount $AppContainer
if ($appErrors -ge $LogErrorWarn) {
    Add-Check 'logs:app_errors' 'WARN' "count_since_${LogSince}=$appErrors"
} else {
    Add-Check 'logs:app_errors' 'PASS' "count_since_${LogSince}=$appErrors"
}
$pgErrors = Get-RecentErrorCount $PostgresContainer
if ($pgErrors -ge $LogErrorWarn) {
    Add-Check 'logs:db_errors' 'WARN' "count_since_${LogSince}=$pgErrors"
} else {
    Add-Check 'logs:db_errors' 'PASS' "count_since_${LogSince}=$pgErrors"
}

# ---------------------------------------------------------------------------
# 6. Optional public HTTPS health endpoint
# ---------------------------------------------------------------------------
if ($PublicBaseUrl) {
    $insecureArg = if ($InsecureTls) { '-k' } else { '' }
    $probe = Invoke-Cmd ("curl.exe -sS " + $insecureArg + " -m 10 -o NUL -w ""%{http_code}"" """ + $PublicBaseUrl.TrimEnd('/') + "/healthcheck.txt""")
    if ($probe.ExitCode -eq 0 -and $probe.Output -eq '200') {
        Add-Check 'edge:https_health' 'PASS' 'http=200'
    } else {
        Add-Check 'edge:https_health' 'WARN' "http=$($probe.Output) exit=$($probe.ExitCode)"
    }
}

# ---------------------------------------------------------------------------
# 7. Summary and optional alert dispatch
# ---------------------------------------------------------------------------
$passCount = @($checks | Where-Object { $_.Status -eq 'PASS' }).Count
$warnCount = @($checks | Where-Object { $_.Status -eq 'WARN' }).Count
$failCount = @($checks | Where-Object { $_.Status -eq 'FAIL' }).Count

foreach ($c in $checks) {
    Write-Output ("{0} {1} {2}" -f $c.Status, $c.Name, $c.Detail)
}
Write-Output ("SUMMARY pass={0} warn={1} fail={2}" -f $passCount, $warnCount, $failCount)

$alertNeeded = ($warnCount -gt 0 -or $failCount -gt 0)
$webhook = $env:MONITOR_ALERT_WEBHOOK_URL
if (-not $alertNeeded) {
    Write-Output 'ALERT_SINK not-needed'
} elseif ([string]::IsNullOrWhiteSpace($webhook)) {
    Write-Output 'ALERT_SINK stdout-only (MONITOR_ALERT_WEBHOOK_URL not configured)'
} else {
    $payload = [pscustomobject]@{
        source   = 'church-management-system'
        project  = 'chproject_prodtest'
        summary  = [pscustomobject]@{ pass = $passCount; warn = $warnCount; fail = $failCount }
        checks   = @($checks | Where-Object { $_.Status -ne 'PASS' })
        checkedAtUtc = [DateTime]::UtcNow.ToString('yyyy-MM-ddTHH:mm:ssZ')
    } | ConvertTo-Json -Depth 5 -Compress
    try {
        Invoke-RestMethod -Method Post -Uri $webhook -ContentType 'application/json' -Body $payload -TimeoutSec 10 | Out-Null
        Write-Output 'ALERT_SINK webhook-delivered'
    } catch {
        Write-Output 'ALERT_SINK webhook-failed'
    }
}

if ($failCount -gt 0) { exit 1 }
exit 0
