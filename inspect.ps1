$req = Invoke-WebRequest -Uri 'http://localhost:3000' -UseBasicParsing
$content = $req.Content
$lower = $content.ToLower()
Write-Host "Content length: $($content.Length)"
Write-Host "First 500 chars: $($content.Substring(0, [math]::Min(500, $content.Length)))"
Write-Host "lowercase first 200: $($lower.Substring(0, [math]::Min(200, $lower.Length)))"
# Search for common terms
foreach ($term in @('button', 'form', 'input', 'div', 'span', 'a', 'href', 'src')) {
    $pos = $lower.IndexOf($term)
    if ($pos -ge 0) {
        Write-Host "Found '$term' at position $pos"
    }
}