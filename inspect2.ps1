$req = Invoke-WebRequest -Uri 'http://localhost:3000' -UseBasicParsing
$content = $req.Content
$lower = $content.ToLower()
# Look for common auth form patterns
$patterns = @('login', 'sign in', 'signin', 'auth', 'username', 'email', 'password', 'submit', 'button', 'form')
foreach ($pattern in $patterns) {
    $pos = $lower.IndexOf($pattern)
    if ($pos -ge 0) {
        $start = [math]::Max(0, $pos - 20)
        $end = [math]::Min($content.Length, $pos + 50)
        Write-Host "Found `'$pattern`' at $pos"
    }
}
# Also check if there's a form element
$formPos = $lower.IndexOf('form')
if ($formPos -ge 0) {
    Write-Host "Form found at $formPos"
    $start = [math]::Max(0, $formPos - 20)
    $end = [math]::Min($content.Length, $formPos + 200)
    Write-Host "Form context: $($content.Substring($start, $end - $start))"
}