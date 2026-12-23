$ErrorActionPreference = 'Stop'

$expectedBranch = 'dev-test-e2e'
$repoRoot = Split-Path -Parent $PSScriptRoot
$aiServicePath = Join-Path $repoRoot 'apps\ai-service'
$webAppPath = Join-Path $repoRoot 'apps\web-php'
$pythonPath = Join-Path $aiServicePath '.venv\Scripts\python.exe'
$artisanPath = Join-Path $webAppPath 'artisan'
$neonPath = Join-Path $repoRoot '.neon'
$envPath = Join-Path $webAppPath '.env'

$gitBranch = (& git -C $repoRoot branch --show-current).Trim()
if ($LASTEXITCODE -ne 0 -or $gitBranch -ne $expectedBranch) {
    throw "Demo startup is allowed only on git branch '$expectedBranch'."
}

if (-not (Test-Path $neonPath)) {
    throw 'Local .neon configuration is missing; set its branch to dev-test-e2e first.'
}
$neonConfig = Get-Content $neonPath -Raw | ConvertFrom-Json
if ($neonConfig.branch -ne $expectedBranch) {
    throw "Local .neon branch must be '$expectedBranch'; no services were started."
}

if (-not (Test-Path $envPath)) {
    throw 'apps/web-php/.env is missing; configure the verified dev/test environment first.'
}
$envValues = @{}
foreach ($line in Get-Content $envPath) {
    if ($line -match '^\s*([A-Z0-9_]+)\s*=\s*(.*?)\s*$') {
        $value = $Matches[2]
        if ($value.Length -ge 2 -and $value.StartsWith('"') -and $value.EndsWith('"')) {
            $value = $value.Substring(1, $value.Length - 2)
        } elseif ($value.Length -ge 2 -and $value.StartsWith("'") -and $value.EndsWith("'")) {
            $value = $value.Substring(1, $value.Length - 2)
        }
        $envValues[$Matches[1]] = $value
    }
}

if ($envValues['APP_ENV'] -eq 'production') {
    throw 'APP_ENV=production is not allowed for demo startup.'
}
if ($envValues['APP_URL'] -ne 'http://26.237.45.72:8000') {
    throw 'Set APP_URL to http://26.237.45.72:8000 in apps/web-php/.env.'
}
$databaseConfigIsValid = (
    $envValues['DB_CONNECTION'] -eq 'pgsql' -and
    $envValues['DB_DATABASE'] -eq 'Streaming_db' -and
    $envValues['DB_SSLMODE'] -eq 'require'
)
if (-not $databaseConfigIsValid) {
    throw 'Laravel .env must use the expected PostgreSQL/SSL demo configuration.'
}
try {
    $aiServiceUri = [uri]$envValues['AI_SERVICE_URL']
} catch {
    throw 'AI_SERVICE_URL is missing or invalid in apps/web-php/.env.'
}
if ($aiServiceUri.Host -ne '127.0.0.1' -or $aiServiceUri.Port -ne 8001) {
    throw 'AI_SERVICE_URL must target the local FastAPI service at 127.0.0.1:8001.'
}

$confirmation = Read-Host "Confirm apps/web-php/.env targets Neon '$expectedBranch' (type $expectedBranch)"
if ($confirmation -cne $expectedBranch) {
    throw 'Database branch was not confirmed; no caches were cleared and no services were started.'
}

if (-not (Test-Path $pythonPath)) {
    throw 'The AI service virtual environment is missing. Create apps/ai-service/.venv first.'
}
if (-not (Test-Path $artisanPath)) {
    throw 'Laravel artisan was not found.'
}

$phpCommand = Get-Command php.exe -ErrorAction Stop

function Get-DemoPortListeners([int]$port) {
    return @(
        Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue |
            Select-Object LocalAddress, LocalPort, OwningProcess
    )
}

$existingAiListeners = Get-DemoPortListeners 8001
if ($existingAiListeners.Count -gt 0 -and @($existingAiListeners | Where-Object { $_.LocalAddress -ne '127.0.0.1' }).Count -gt 0) {
    throw 'Port 8001 is occupied by a listener that is not bound only to 127.0.0.1.'
}

$existingWebListeners = Get-DemoPortListeners 8000
if ($existingWebListeners.Count -gt 0 -and @($existingWebListeners | Where-Object { $_.LocalAddress -ne '0.0.0.0' }).Count -gt 0) {
    throw 'Port 8000 is occupied by a listener that is not bound to 0.0.0.0.'
}

foreach ($command in @('view:clear', 'route:clear', 'config:clear')) {
    & $phpCommand.Source $artisanPath $command
    if ($LASTEXITCODE -ne 0) {
        throw "Laravel cache clear failed: $command"
    }
}

if ($existingAiListeners.Count -eq 0) {
    Start-Process `
        -FilePath $pythonPath `
        -ArgumentList @('-m', 'uvicorn', 'main:app', '--host', '127.0.0.1', '--port', '8001') `
        -WorkingDirectory $aiServicePath
} else {
    Write-Host 'FastAPI port 8001 already has a loopback listener; leaving it untouched.'
}

if ($existingWebListeners.Count -eq 0) {
    Start-Process `
        -FilePath $phpCommand.Source `
        -ArgumentList ('"{0}" serve --host=0.0.0.0 --port=8000' -f $artisanPath) `
        -WorkingDirectory $webAppPath
} else {
    Write-Host 'Laravel port 8000 already has an all-interface listener; leaving it untouched.'
}

$deadline = (Get-Date).AddSeconds(20)
do {
    Start-Sleep -Seconds 1
    $aiListeners = Get-DemoPortListeners 8001
    $webListeners = Get-DemoPortListeners 8000
} while (($aiListeners.Count -eq 0 -or $webListeners.Count -eq 0) -and (Get-Date) -lt $deadline)

Write-Host ''
Write-Host 'Listener status (no secrets or database connection details are displayed):'
foreach ($port in @(8000, 8001)) {
    $listeners = Get-DemoPortListeners $port
    if ($listeners.Count -eq 0) {
        Write-Warning "TCP $port has no listener."
    } else {
        $listeners | Format-Table -AutoSize
    }
}

Write-Host 'Demo URL: http://26.237.45.72:8000'
Write-Host 'No migration or seeder was run.'
