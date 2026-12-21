$req = Invoke-WebRequest -Uri 'http://localhost:3000' -UseBasicParsing
$content = $req.Content
$content | Out-File -Encoding utf8 D:\xampp\htdocs\CHproject\page_content.txt
Write-Host "Saved content length: $($req.Content.Length)"