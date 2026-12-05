# Upgrade the EXISTING Windows environment without replacing database passwords.
. "$PSScriptRoot/common.ps1"
$s=Read-Settings
& "$PSScriptRoot/start.ps1"
$php=Join-Path $s.php 'php.exe'
$ini=Join-Path $LocalDir 'php.ini'
foreach($script in @('backup.php','migrate.php','seed.php')) {
    & $php -c $ini (Join-Path $PSScriptRoot $script)
    if($LASTEXITCODE -ne 0){throw "Backend preparation failed: $script"}
}
$text=Get-Content -LiteralPath (Join-Path $ProjectRoot 'config/nginx.conf.template') -Raw -Encoding UTF8
$replacements=@{'@ROOT@'=$RuntimeProjectRoot;'@LOCAL@'=$LocalDir;'@NGINX@'=$s.nginx;'@HTTP@'=[string]$s.httpPort;'@FCGI@'=[string]$s.fcgiPort}
foreach($key in $replacements.Keys){$text=$text.Replace($key,$replacements[$key].Replace('\','/'))}
$candidate=Join-Path $LocalDir 'nginx-backend-candidate.conf'
Write-Utf8 $candidate $text
$nginx=Join-Path $s.nginx 'nginx.exe'
& $nginx -p ($s.nginx.Replace('\','/')+'/') -c $candidate -t
if($LASTEXITCODE -ne 0){throw 'Candidate nginx configuration failed. Existing config was preserved.'}
$stamp=Get-Date -Format 'yyyyMMdd-HHmmss-fff'
$nginxConfig=Join-Path $LocalDir 'nginx.conf'
$configPath=Join-Path $ProjectRoot 'config/local.json'
Copy-Item -LiteralPath $nginxConfig -Destination (Join-Path $LocalDir "nginx-before-backend-$stamp.conf")
Copy-Item -LiteralPath $configPath -Destination (Join-Path $LocalDir "config-before-backend-$stamp.json")
Write-Utf8 $nginxConfig $text
$config=Get-Content -LiteralPath $configPath -Raw -Encoding UTF8|ConvertFrom-Json
$config.mode='http'
Write-Utf8 $configPath ($config|ConvertTo-Json -Depth 8)
& $nginx -p ($s.nginx.Replace('\','/')+'/') -c $nginxConfig -s reload
if($LASTEXITCODE -ne 0){throw 'nginx reload failed. Backups of both configurations are in .local.'}
Write-Output "Backend enabled: http://127.0.0.1:$($s.httpPort). Accounts: .local/pilot-accounts.txt"
