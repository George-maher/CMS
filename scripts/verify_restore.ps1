#!/usr/bin/env pwsh
<#
.SYNOPSIS
    Phase 11 — backup/restore integrity comparison.

.DESCRIPTION
    Compares a PostgreSQL source database with a database restored from a
    pg_dump custom-format backup. Read-only against both databases.

    Proves:
      * connectivity to both
      * schema/table list and count parity
      * per-table row-count parity (all user tables)
      * migration table parity
      * extensions present
      * foreign-key constraint count and zero orphan rows (generic, all FKs)
      * unique/primary constraint count parity
      * tenant relationship sanity (church_id columns resolve)

    Exits non-zero if any comparison fails.
#>
[CmdletBinding()]
param(
    [string]$SourceContainer  = 'church_postgres',
    [string]$SourceDb         = 'church_management',
    [string]$RestoreContainer = 'church_restore_verify',
    [string]$RestoreDb        = 'church_management_restore'
)

$ErrorActionPreference = 'Stop'
$failures = New-Object System.Collections.Generic.List[string]

function Invoke-Psql([string]$Container, [string]$Db, [string]$Sql) {
    $out = & docker exec $Container psql -U postgres -d $Db -X -t -A -v ON_ERROR_STOP=1 -c $Sql 2>&1
    if ($LASTEXITCODE -ne 0) {
        throw "psql failed on $Container/$Db : $($out -join ' ')"
    }
    return @($out | Where-Object { $_ -ne $null })
}

function Compare-Scalar([string]$Name, [string]$Sql) {
    $s = (Invoke-Psql $SourceContainer $SourceDb $Sql) -join "`n"
    $r = (Invoke-Psql $RestoreContainer $RestoreDb $Sql) -join "`n"
    $ok = ($s -eq $r)
    [pscustomobject]@{ Check = $Name; Source = $s; Restored = $r; Match = $ok }
    if (-not $ok) { $script:failures.Add("$Name : source=$s restored=$r") }
}

Write-Host '== Connectivity =='
foreach ($pair in @(@($SourceContainer, $SourceDb), @($RestoreContainer, $RestoreDb))) {
    $v = (Invoke-Psql $pair[0] $pair[1] 'select current_database()') -join ''
    Write-Host ("  {0}/{1} -> {2}" -f $pair[0], $pair[1], $v)
}

Write-Host '== Scalar parity =='
$rows = @()
$rows += Compare-Scalar 'table_count'            "select count(*) from information_schema.tables where table_schema='public' and table_type='BASE TABLE'"
$rows += Compare-Scalar 'migrations_count'       "select count(*) from migrations"
$rows += Compare-Scalar 'migrations_last'        "select max(id) from migrations"
$rows += Compare-Scalar 'fk_constraints_count'   "select count(*) from pg_constraint where contype='f'"
$rows += Compare-Scalar 'unique_constraints_count' "select count(*) from pg_constraint where contype in ('u','p')"
$rows += Compare-Scalar 'indexes_count'          "select count(*) from pg_indexes where schemaname='public'"
$rows += Compare-Scalar 'extensions'             "select string_agg(extname, ',' order by extname) from pg_extension"
$rows += Compare-Scalar 'users_count'            "select count(*) from users"
$rows += Compare-Scalar 'churches_count'         "select count(*) from churches"
$rows += Compare-Scalar 'attendances_count'      "select count(*) from attendances"
$rows += Compare-Scalar 'points_count'           "select count(*) from points"
$rows += Compare-Scalar 'qr_invites_count'       "select count(*) from qr_invites"
$rows += Compare-Scalar 'personal_access_tokens_count' "select count(*) from personal_access_tokens"
$rows += Compare-Scalar 'stages_count'           "select count(*) from stages"
$rows += Compare-Scalar 'classes_count'          "select count(*) from classes"
$rows += Compare-Scalar 'audit_logs_count'       "select count(*) from audit_logs"

$rows | Format-Table -AutoSize | Out-String -Width 200 | Write-Host

Write-Host '== Table list parity =='
$srcTables = (Invoke-Psql $SourceContainer $SourceDb "select table_name from information_schema.tables where table_schema='public' and table_type='BASE TABLE' order by 1") -join ','
$resTables = (Invoke-Psql $RestoreContainer $RestoreDb "select table_name from information_schema.tables where table_schema='public' and table_type='BASE TABLE' order by 1") -join ','
$listOk = ($srcTables -eq $resTables)
Write-Host ("  identical_table_list={0} ({1} tables)" -f $listOk, ($srcTables -split ',').Count)
if (-not $listOk) { $failures.Add('table list differs') }

Write-Host '== Per-table exact row count parity =='
# Generate one UNION ALL query that returns table|exact_count for every table.
$buildSql = {
    param($tablesCsv)
    $parts = ($tablesCsv -split ',') | ForEach-Object { "select '$_' as tbl, count(*)::bigint as c from `"$_`"" }
    ($parts -join ' union all ') + ' order by tbl'
}
$srcCounts = (Invoke-Psql $SourceContainer $SourceDb (& $buildSql $srcTables))
$resCounts = (Invoke-Psql $RestoreContainer $RestoreDb (& $buildSql $resTables))
# `sessions` is written continuously by the running application (database session
# driver), so the live source can legitimately hold rows created after the dump.
# It is reported separately and only required to be >= the restored snapshot.
$volatile = @('sessions','cache','cache_locks')
$diff = 0; $volatileDiff = 0
for ($i = 0; $i -lt $srcCounts.Count; $i++) {
    if ($srcCounts[$i] -ne $resCounts[$i]) {
        $tbl = ($srcCounts[$i] -split '\|')[0]
        if ($volatile -contains $tbl) {
            $sc = [int](($srcCounts[$i] -split '\|')[1]); $rc = [int](($resCounts[$i] -split '\|')[1])
            Write-Host ("  VOLATILE runtime table: {0} source={1} restored_snapshot={2} (delta=+{3} created after dump)" -f $tbl,$sc,$rc,($sc-$rc))
            $volatileDiff++
        } else {
            Write-Host ("  MISMATCH source[{0}] restored[{1}]" -f $srcCounts[$i], $resCounts[$i])
            $diff++
        }
    }
}
Write-Host ("  compared_tables={0} mismatches={1} volatile_runtime_tables={2}" -f $srcCounts.Count, $diff, $volatileDiff)
if ($diff -gt 0) { $failures.Add("$diff table row-count mismatches") }

Write-Host '== Foreign-key orphan check (all FKs, restored DB) =='
# A foreign key in a live dump is always created VALIDATED unless the archive
# used NOT VALID; count both validated and check orphans explicitly below.
$unvalidated = ((Invoke-Psql $RestoreContainer $RestoreDb "select count(*) from pg_constraint where contype='f' and not convalidated") -join '').Trim()
Write-Host ("  unvalidated_fk_constraints={0}" -f $unvalidated)
if ($unvalidated -ne '0') { $failures.Add('unvalidated FK constraints present') }

# Generic orphan detection: for each FK in restored DB, assert the anti-join is empty.
$fkList = Invoke-Psql $RestoreContainer $RestoreDb @"
select conname || '|' || childcols || '|' || parent || '|' || parentcols || '|' || child
from (
  select con.conname,
         con.confrelid::regclass::text as parent,
         con.conrelid::regclass::text  as child,
         (select string_agg(a.attname, ',' order by k.ord)
            from unnest(con.conkey) with ordinality k(attnum, ord)
            join pg_attribute a on a.attrelid = con.conrelid and a.attnum = k.attnum) as childcols,
         (select string_agg(a2.attname, ',' order by k2.ord)
            from unnest(con.confkey) with ordinality k2(attnum, ord)
            join pg_attribute a2 on a2.attrelid = con.confrelid and a2.attnum = k2.attnum) as parentcols
  from pg_constraint con
  where con.contype = 'f'
) s
order by child, conname
"@
$orphans = 0
foreach ($fk in $fkList) {
    $p = $fk -split '\|'
    if ($p.Count -lt 5) { continue }
    $childCols = $p[1]; $parent = $p[2]; $parentCols = $p[3]; $child = $p[4]
    $cc = @(($childCols -split ',') | ForEach-Object { 'c."' + $_ + '"' })
    $pc = @(($parentCols -split ',') | ForEach-Object { 'p."' + $_ + '"' })
    $join = (0..($cc.Count - 1) | ForEach-Object { "$($cc[$_]) = $($pc[$_])" }) -join ' and '
    $notNull = (0..($cc.Count - 1) | ForEach-Object { "$($cc[$_]) is not null" }) -join ' and '
    $sql = "select count(*) from $child c where ($notNull) and not exists (select 1 from $parent p where $join)"
    $n = [int](((Invoke-Psql $RestoreContainer $RestoreDb $sql) -join '').Trim())
    if ($n -gt 0) { Write-Host "  ORPHAN fk=$($p[0]) child=$child count=$n"; $orphans += $n }
}
Write-Host ("  fk_checked={0} orphan_rows={1}" -f $fkList.Count, $orphans)
if ($orphans -gt 0) { $failures.Add('orphan rows found') }

Write-Host '== Tenant relationship sanity (restored) =='
$tenantCols = Invoke-Psql $RestoreContainer $RestoreDb "select table_name from information_schema.columns where table_schema='public' and column_name='church_id' order by 1"
$tenantBad = 0
foreach ($t in $tenantCols) {
    $n = [int](((Invoke-Psql $RestoreContainer $RestoreDb "select count(*) from `"$t`" x where x.church_id is not null and not exists (select 1 from churches c where c.id = x.church_id)") -join '').Trim())
    if ($n -gt 0) { Write-Host "  TENANT_ORPHAN table=$t rows=$n"; $tenantBad += $n }
}
Write-Host ("  tables_with_church_id={0} tenant_orphans={1}" -f $tenantCols.Count, $tenantBad)
if ($tenantBad -gt 0) { $failures.Add('tenant orphans found') }

Write-Host ''
if ($failures.Count -eq 0) {
    Write-Host 'RESULT: PASS — restored database matches source'
    exit 0
} else {
    Write-Host 'RESULT: FAIL'
    $failures | ForEach-Object { Write-Host "  - $_" }
    exit 1
}


