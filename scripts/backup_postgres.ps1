#!/usr/bin/env pwsh
<#
.SYNOPSIS
    Phase 11 — PostgreSQL logical backup for the church_management database.

.DESCRIPTION
    Creates a PostgreSQL custom-format dump (pg_dump -Fc, zlib level 9) of the
    database served by the `church_postgres` container.

    Design constraints (Phase 11 Section 2):
      * Custom format (-Fc) is a documented, consistent format that pg_restore
        can read selectively and verify with --list.
      * Never overwrites an existing backup: the file name carries a UTC
        timestamp and the script aborts if the target already exists.
      * No password ever appears in argv: the dump runs as the `postgres` OS
        user inside the container, using local-socket peer/trust auth
        (pg_hba.conf: `local all all trust`). No PGPASSWORD is used.
      * The binary dump is written inside the container and copied out with
        `docker cp`, because piping binary through a PowerShell text pipeline
        corrupts it.
      * Records timestamp, size, SHA-256 and pg_restore listing next to the dump.
      * Restrictive filesystem ACLs on Windows (current user + SYSTEM only).

.PARAMETER Database
    Database name. Default: church_management.

.PARAMETER BackupDir
    Destination directory. Default: <repo>/backups.

.PARAMETER RetentionDays
    Retention window in days (documented policy). Only applied with -Prune.

.PARAMETER Prune
    Delete .dump files older than RetentionDays. Without this switch the script
    only reports what would be deleted (dry run).

.EXAMPLE
    pwsh scripts/backup_postgres.ps1

.EXAMPLE
    pwsh scripts/backup_postgres.ps1 -Prune -RetentionDays 30
#>
[CmdletBinding()]
param(
    [string]$Database     = 'church_management',
    [string]$Container    = 'church_postgres',
    [string]$BackupDir    = '',
    [int]   $RetentionDays = 30,
    [switch]$Prune
)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest

function Write-Step([string]$Message) { Write-Host "[backup] $Message" }

# Resolve defaults after the param block: $PSScriptRoot is not reliably populated
# while PowerShell evaluates param() defaults under `-File` on Windows PowerShell 5.1.
if ([string]::IsNullOrWhiteSpace($BackupDir)) {
    $repoRoot  = Split-Path -Parent $PSScriptRoot
    $BackupDir = Join-Path $repoRoot 'backups'
}

# --- Preconditions -----------------------------------------------------------
$docker = Get-Command docker -ErrorAction SilentlyContinue
if (-not $docker) { throw 'docker CLI not found on PATH.' }

$running = (& docker inspect -f '{{.State.Running}}' $Container 2>$null)
if ($LASTEXITCODE -ne 0 -or $running.Trim() -ne 'true') {
    throw "Container '$Container' is not running. Refusing to back up."
}

if (-not (Test-Path -LiteralPath $BackupDir)) {
    New-Item -ItemType Directory -Path $BackupDir -Force | Out-Null
}

# --- Target path: timestamped, never overwritten -----------------------------
$stampUtc = (Get-Date).ToUniversalTime().ToString('yyyyMMddTHHmmssZ')
$fileName = "{0}_{1}.dump" -f $Database, $stampUtc
$target   = Join-Path $BackupDir $fileName

if (Test-Path -LiteralPath $target) {
    throw "Backup target already exists: $target. Refusing to overwrite."
}

$remoteTmp = "/tmp/$fileName"

Write-Step "Database : $Database"
Write-Step "Container: $Container"
Write-Step "Target   : $target"
Write-Step "Format   : pg_dump custom (-Fc, zlib -9, --no-owner --no-acl)"

# --- Dump inside the container (no password in argv) -------------------------
$dumpStart = (Get-Date).ToUniversalTime()
& docker exec -u postgres $Container pg_dump -Fc -Z 9 --no-owner --no-acl -d $Database -f $remoteTmp
$dumpExit = $LASTEXITCODE
if ($dumpExit -ne 0) { throw "pg_dump failed with exit code $dumpExit." }
$dumpEnd = (Get-Date).ToUniversalTime()

# --- Copy out ----------------------------------------------------------------
& docker cp "${Container}:${remoteTmp}" $target | Out-Null
if ($LASTEXITCODE -ne 0) { throw "docker cp failed with exit code $LASTEXITCODE." }
& docker exec -u root $Container rm -f $remoteTmp | Out-Null

if (-not (Test-Path -LiteralPath $target)) { throw 'Backup file was not created.' }
$size = (Get-Item -LiteralPath $target).Length
if ($size -lt 1024) { throw "Backup file is implausibly small ($size bytes)." }

# --- Integrity: pg_restore --list must parse the archive ---------------------
# The dump was removed from the container after the copy, so push the exact
# bytes we are keeping back in and ask pg_restore to read them. If the archive
# is truncated or corrupted, this exits non-zero and we refuse to certify it.
& docker cp $target "${Container}:${remoteTmp}" | Out-Null
$archiveEntries = @(& docker exec -u postgres $Container pg_restore --list $remoteTmp)
$listExit = $LASTEXITCODE
& docker exec -u root $Container rm -f $remoteTmp | Out-Null

if ($listExit -ne 0) { throw "pg_restore --list could not read the archive (exit $listExit). Backup is not restorable." }

# --- Checksums + metadata ----------------------------------------------------
$sha256 = (Get-FileHash -LiteralPath $target -Algorithm SHA256).Hash.ToLowerInvariant()

# Restrictive ACL: current user + SYSTEM only, inheritance removed.
try {
    $me = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
    & icacls $target /inheritance:r /grant:r "${me}:(F)" /grant:r "SYSTEM:(F)" | Out-Null
} catch {
    Write-Warning "Could not tighten ACL on $target : $($_.Exception.Message)"
}

$meta = [ordered]@{
    phase              = '11'
    database           = $Database
    source_container   = $Container
    format             = 'pg_dump custom (-Fc), zlib -9'
    postgres_version   = (& docker exec -u postgres $Container postgres --version).Trim()
    file               = $fileName
    bytes              = $size
    sha256             = $sha256
    started_utc        = $dumpStart.ToString('o')
    finished_utc       = $dumpEnd.ToString('o')
    duration_seconds   = [math]::Round(($dumpEnd - $dumpStart).TotalSeconds, 2)
    dump_exit_code     = $dumpExit
    pg_restore_list_ok = ($listExit -eq 0)
    archive_entries    = $archiveEntries.Count
    encrypted          = $false
    retention_days     = $RetentionDays
    tool               = 'scripts/backup_postgres.ps1'
}
$metaPath = [System.IO.Path]::ChangeExtension($target, '.meta.json')
$meta | ConvertTo-Json -Depth 4 | Out-File -LiteralPath $metaPath -Encoding utf8

# Also keep the restore listing for audit purposes.
$archiveEntries | Out-File -LiteralPath ([System.IO.Path]::ChangeExtension($target, '.toc.txt')) -Encoding utf8

# --- Retention (opt-in, never destructive by default) ------------------------
$cutoff = (Get-Date).ToUniversalTime().AddDays(-$RetentionDays)
$old = @(Get-ChildItem -LiteralPath $BackupDir -Filter "$Database`_*.dump" -File |
         Where-Object { $_.LastWriteTimeUtc -lt $cutoff })

if ($old.Count -eq 0) {
    Write-Step "Retention: no backups older than $RetentionDays days."
} elseif (-not $Prune) {
    Write-Step "Retention: $($old.Count) backup(s) older than $RetentionDays days (dry run; use -Prune to delete):"
    $old | ForEach-Object { Write-Step "  would delete $($_.Name)" }
} else {
    Write-Step "Retention: deleting $($old.Count) backup(s) older than $RetentionDays days:"
    $old | ForEach-Object {
        Write-Step "  delete $($_.Name)"
        Remove-Item -LiteralPath $_.FullName -Force
        $m = [System.IO.Path]::ChangeExtension($_.FullName, '.meta.json')
        $t = [System.IO.Path]::ChangeExtension($_.FullName, '.toc.txt')
        if (Test-Path -LiteralPath $m) { Remove-Item -LiteralPath $m -Force }
        if (Test-Path -LiteralPath $t) { Remove-Item -LiteralPath $t -Force }
    }
}

Write-Step "OK: $target ($size bytes, sha256=$sha256, archive entries=$($archiveEntries.Count))"
Write-Output $target
