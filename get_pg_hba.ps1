Get-Content -Path "C:/Program Files/Docker/Docker/Resources/bin/pg_hba.conf" -ErrorAction SilentlyContinue
# Try common Docker PostgreSQL paths
@(
    "/etc/postgresql/15/main/pg_hba.conf",
    "/var/lib/postgresql/data/pg_hba.conf",
    "/pg_data/pg_hba.conf"
) | ForEach-Object {
    $exists = Test-Path $_
    Write-Host "Path $_ exists: $exists"
    if ($exists) {
        Get-Content $_ | ForEach-Object { Write-Host $_ }
    }
}