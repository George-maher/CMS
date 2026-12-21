# Try login with platform admin from .env.docker
Write-Host "=== Testing Platform Admin Login (.env credentials) ==="
try {
    $req = Invoke-WebRequest -Uri 'http://localhost:8000/api/v1/auth/login' -Body @{email='admin@gmail.com'; password='password'} -Method POST -UseBasicParsing -TimeoutSec 10
    Write-Host "Status: $($req.StatusCode)"
    Write-Host "Response: $($req.Content)" | Out-String
} catch {
    Write-Host "Error: $_"
    if ($_.Exception.Response) {
        $stream = $_.Exception.Response.GetResponseStream()
        $reader = New-Object System.IO.StreamReader($stream)
        Write-Host "Error body: $($reader.ReadToEnd())"
    }
}

Write-Host ""
Write-Host "=== Testing Platform Admin via platform-secure-admin-login ==="
try {
    $req = Invoke-WebRequest -Uri 'http://localhost:8000/api/v1/auth/platform-secure-admin-login' -Body @{email='admin@gmail.com'; password='password'} -Method POST -UseBasicParsing -TimeoutSec 10
    Write-Host "Status: $($req.StatusCode)"
    Write-Host "Response: $($req.Content)" | Out-String
} catch {
    Write-Host "Error: $_"
}