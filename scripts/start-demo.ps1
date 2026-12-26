param(
    [switch]$RestartProxy,
    [switch]$CheckOnly,
    [switch]$WithMedia,
    [string]$MediaMtxPath = '',
    [switch]$Stop,
    [switch]$Wait
)
$ErrorActionPreference = 'Stop'

$expectedBranch = 'dev-test-e2e'
$repoRoot = Split-Path -Parent $PSScriptRoot
$aiServicePath = Join-Path $repoRoot 'apps\ai-service'
$webAppPath = Join-Path $repoRoot 'apps\web-php'
$pythonPath = Join-Path $aiServicePath '.venv\Scripts\python.exe'
$artisanPath = Join-Path $webAppPath 'artisan'
$proxyScriptPath = Join-Path $repoRoot 'scripts\demo-proxy.py'
$neonPath = Join-Path $repoRoot '.neon'
$envPath = Join-Path $webAppPath '.env'
$backendPorts = @(8010, 8011, 8012, 8013)
$mediaDir = Join-Path $repoRoot 'infra\media'
$mediaConfigPath = Join-Path $mediaDir 'mediamtx.yml'
$mediaPorts = @(1935, 8888)
$env:MODERATION_ASYNC = 'true'
$env:DB_PERSISTENT = 'true'

function Resolve-MediaMtxExecutable([string]$customPath) {
    if ($customPath -and (Test-Path -LiteralPath $customPath)) {
        return (Resolve-Path -LiteralPath $customPath).Path
    }
    $localExe = Join-Path $mediaDir 'mediamtx.exe'
    if (Test-Path -LiteralPath $localExe) {
        return $localExe
    }
    $cmd = Get-Command mediamtx -ErrorAction SilentlyContinue
    if ($cmd) {
        return $cmd.Source
    }
    return $null
}

function Get-DemoPortListeners([int]$port) {
    return @(
        Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue |
            Select-Object LocalAddress, LocalPort, OwningProcess
    )
}

function Get-DemoProxyProcess([int]$processId, [string]$scriptPath) {
    $process = Get-CimInstance Win32_Process -Filter "ProcessId=$processId" -ErrorAction SilentlyContinue
    if (-not $process) {
        return $null
    }

    $commandLine = [string] $process.CommandLine
    $isDemoProxy = $commandLine -match '(?i)(demo-proxy\.py|scripts\\demo-proxy\.py)'
    if (-not $isDemoProxy) {
        return $null
    }

    $scriptLastWrite = (Get-Item $scriptPath).LastWriteTime
    $processStarted = [datetime] $process.CreationDate
    $matchesCurrentScript = $commandLine -match [regex]::Escape($scriptPath)
    $parentProcess = Get-CimInstance Win32_Process -Filter "ProcessId=$($process.ParentProcessId)" -ErrorAction SilentlyContinue
    $parentCommandLine = [string] $parentProcess.CommandLine
    $parentIsDemoProxy = $parentCommandLine -match '(?i)(demo-proxy\.py|scripts\\demo-proxy\.py)'

    return [pscustomobject]@{
        Pid = $processId
        CommandLine = $commandLine
        IsCurrent = $matchesCurrentScript -and $processStarted -ge $scriptLastWrite
        ParentPid = if ($parentIsDemoProxy) { [int] $process.ParentProcessId } else { $null }
    }
}

function Invoke-ResetLiveStreams([string]$phpExe) {
    & $phpExe $artisanPath 'streams:reset-live'
    if ($LASTEXITCODE -ne 0) {
        Write-Warning "Could not reset live streams (exit code $LASTEXITCODE)."
    }
}

function Assert-DemoEnvironment() {
    $gitBranch = (& git -C $repoRoot branch --show-current).Trim()
    if ($LASTEXITCODE -ne 0 -or $gitBranch -ne $expectedBranch) {
        throw "Demo operation is allowed only on git branch '$expectedBranch'."
    }

    if (-not (Test-Path $neonPath)) {
        throw 'Local .neon configuration is missing; set its branch to dev-test-e2e first.'
    }
    $neonConfig = Get-Content $neonPath -Raw | ConvertFrom-Json
    if ($neonConfig.branch -ne $expectedBranch) {
        throw "Local .neon branch must be '$expectedBranch'; no services were modified."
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
        throw 'APP_ENV=production is not allowed for demo operations.'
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
}

function Stop-DemoProcesses() {
    $stoppedPids = @()

    $mediaProcesses = @(Get-Process -Name mediamtx -ErrorAction SilentlyContinue)
    foreach ($proc in $mediaProcesses) {
        Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue
        $stoppedPids += $proc.Id
    }

    foreach ($listener in (Get-DemoPortListeners 8000)) {
        $proxyProcess = Get-DemoProxyProcess $listener.OwningProcess $proxyScriptPath
        if ($proxyProcess) {
            Stop-Process -Id $proxyProcess.Pid -Force -ErrorAction SilentlyContinue
            $stoppedPids += $proxyProcess.Pid
            if ($proxyProcess.ParentPid) {
                Stop-Process -Id $proxyProcess.ParentPid -Force -ErrorAction SilentlyContinue
                $stoppedPids += $proxyProcess.ParentPid
            }
        }
    }

    $allProcesses = @(Get-CimInstance Win32_Process -ErrorAction SilentlyContinue)
    foreach ($proc in $allProcesses) {
        $cmd = [string]$proc.CommandLine
        $isDemoWorker = (
            ($cmd -match '(?i)uvicorn\s+main:app' -and $cmd -match '--port\s+8001') -or
            ($cmd -match '(?i)artisan"?\s+serve\s+--host=127\.0\.0\.1\s+--port=801[0-3]') -or
            ($cmd -match '(?i)artisan"?\s+queue:work')
        )
        if ($isDemoWorker) {
            Stop-Process -Id $proc.ProcessId -Force -ErrorAction SilentlyContinue
            $stoppedPids += $proc.ProcessId
        }
    }

    $uniqueStopped = @($stoppedPids | Sort-Object -Unique)
    if ($uniqueStopped.Count -gt 0) {
        Write-Host "Stopped demo process PID(s): $($uniqueStopped -join ', ')."
    } else {
        Write-Host 'No matching demo processes were running.'
    }
}

function Test-MediaMtxActive() {
    $proc = @(Get-Process -Name mediamtx -ErrorAction SilentlyContinue)
    if ($proc.Count -gt 0) {
        return $true
    }
    $rtmp = @(Get-DemoPortListeners 1935)
    $hls = @(Get-DemoPortListeners 8888)
    return ($rtmp.Count -gt 0 -or $hls.Count -gt 0)
}

if ($CheckOnly) {
    Write-Host 'Check-only mode: no cache, process, or listener was changed.'
    foreach ($port in (@(8000, 8001) + $backendPorts + $mediaPorts)) {
        $listeners = Get-DemoPortListeners $port
        if ($listeners.Count -eq 0) {
            Write-Host "TCP ${port}: not listening"
        } else {
            $listeners | ForEach-Object {
                Write-Host "TCP ${port}: PID $($_.OwningProcess) at $($_.LocalAddress)"
            }
        }
    }
    foreach ($listener in (Get-DemoPortListeners 8000)) {
        $proxyProcess = Get-DemoProxyProcess $listener.OwningProcess $proxyScriptPath
        if ($proxyProcess) {
            $versionState = if ($proxyProcess.IsCurrent) { 'current' } else { 'stale or mismatched' }
            Write-Host "Port 8000 demo proxy PID: $($proxyProcess.Pid) ($versionState)"
        }
    }
    $mtxProcs = @(Get-Process -Name mediamtx -ErrorAction SilentlyContinue)
    if ($mtxProcs.Count -gt 0) {
        Write-Host "MediaMTX process PID(s): $(($mtxProcs | Select-Object -ExpandProperty Id) -join ', ')"
    } else {
        Write-Host 'MediaMTX process: not running'
    }
    exit 0
}

Assert-DemoEnvironment

if (-not (Test-Path $artisanPath)) {
    throw 'Laravel artisan was not found.'
}
$phpCommand = Get-Command php.exe -ErrorAction Stop

if ($Stop.IsPresent) {
    Stop-DemoProcesses
    Invoke-ResetLiveStreams $phpCommand.Source
    exit 0
}

$confirmation = Read-Host "Confirm apps/web-php/.env targets Neon '$expectedBranch' (type $expectedBranch)"
if ($confirmation -cne $expectedBranch) {
    throw 'Database branch was not confirmed; no caches were cleared and no services were started.'
}

if (-not (Test-Path $pythonPath)) {
    throw 'The AI service virtual environment is missing. Create apps/ai-service/.venv first.'
}
if (-not (Test-Path $proxyScriptPath)) {
    throw 'The demo proxy script was not found.'
}

$existingAiListeners = @(Get-DemoPortListeners 8001)
if ($existingAiListeners.Count -gt 0 -and @($existingAiListeners | Where-Object { $_.LocalAddress -ne '127.0.0.1' }).Count -gt 0) {
    throw 'Port 8001 is occupied by a listener that is not bound only to 127.0.0.1.'
}

$existingWebListeners = @(Get-DemoPortListeners 8000)
if ($existingWebListeners.Count -gt 0 -and @($existingWebListeners | Where-Object { $_.LocalAddress -ne '0.0.0.0' }).Count -gt 0) {
    throw 'Port 8000 is occupied by a listener that is not bound to 0.0.0.0.'
}

$existingProxyProcesses = @()
foreach ($listener in $existingWebListeners) {
    $proxyProcess = Get-DemoProxyProcess $listener.OwningProcess $proxyScriptPath
    if ($proxyProcess) {
        $existingProxyProcesses += $proxyProcess
    }
}
if ($existingWebListeners.Count -gt 0 -and $RestartProxy.IsPresent) {
    if ($existingProxyProcesses.Count -eq 0) {
        throw 'RestartProxy was requested, but port 8000 is not owned by a demo-proxy.py process.'
    }

    foreach ($proxyProcess in $existingProxyProcesses) {
        Stop-Process -Id $proxyProcess.Pid -Force
        if ($proxyProcess.ParentPid) {
            Stop-Process -Id $proxyProcess.ParentPid -Force
        }
        Write-Host "Stopped demo proxy PID $($proxyProcess.Pid)."
    }
    $existingWebListeners = @(Get-DemoPortListeners 8000)
}
elseif ($existingWebListeners.Count -gt 0) {
    $staleProxyProcesses = @($existingProxyProcesses | Where-Object { -not $_.IsCurrent })
    foreach ($proxyProcess in $staleProxyProcesses) {
        Stop-Process -Id $proxyProcess.Pid -Force
        if ($proxyProcess.ParentPid) {
            Stop-Process -Id $proxyProcess.ParentPid -Force
        }
        Write-Host "Stopped stale demo proxy PID $($proxyProcess.Pid)."
    }
    if ($staleProxyProcesses.Count -gt 0) {
        $existingWebListeners = @(Get-DemoPortListeners 8000)
    }
}

foreach ($command in @('view:clear', 'route:clear', 'config:clear')) {
    & $phpCommand.Source $artisanPath $command
    if ($LASTEXITCODE -ne 0) {
        throw "Laravel cache clear failed: $command"
    }
}

if (-not (Test-MediaMtxActive)) {
    Write-Host 'MediaMTX is not running; resetting any stale live streams to ended/offline...'
    Invoke-ResetLiveStreams $phpCommand.Source
} else {
    Write-Host 'MediaMTX is already active; leaving currently live streams untouched.'
}

$startedProcesses = @()

if ($existingAiListeners.Count -eq 0) {
    $startedProcesses += Start-Process `
        -FilePath $pythonPath `
        -ArgumentList @('-m', 'uvicorn', 'main:app', '--host', '127.0.0.1', '--port', '8001') `
        -WorkingDirectory $aiServicePath `
        -PassThru
} else {
    Write-Host 'FastAPI port 8001 already has a loopback listener; leaving it untouched.'
}

if ($existingWebListeners.Count -eq 0) {
    foreach ($backendPort in $backendPorts) {
        $backendListeners = Get-DemoPortListeners $backendPort
        if ($backendListeners.Count -eq 0) {
            $startedProcesses += Start-Process `
                -FilePath $phpCommand.Source `
                -ArgumentList ('"{0}" serve --host=127.0.0.1 --port={1}' -f $artisanPath, $backendPort) `
                -WorkingDirectory $webAppPath `
                -PassThru
        }
    }

    $proxyArguments = '"{0}" --listen 0.0.0.0 --port 8000 --backends 8010,8011,8012,8013' -f $proxyScriptPath
    $startedProcesses += Start-Process `
        -FilePath $pythonPath `
        -ArgumentList $proxyArguments `
        -WorkingDirectory $repoRoot `
        -PassThru
} else {
    Write-Host 'Laravel port 8000 already has a listener that is not a demo proxy; leaving it untouched.'
}

$queueWorkerRunning = @(Get-CimInstance Win32_Process |
    Where-Object { $_.CommandLine -like '*artisan*queue:work*' })
if ($queueWorkerRunning.Count -eq 0) {
    $startedProcesses += Start-Process `
        -FilePath $phpCommand.Source `
        -ArgumentList ('"{0}" queue:work --queue=default --sleep=1 --tries=3 --timeout=10' -f $artisanPath) `
        -WorkingDirectory $webAppPath `
        -PassThru
} else {
    Write-Host 'Laravel queue worker already running; leaving it untouched.'
}

if ($WithMedia.IsPresent) {
    $mediamtxExe = Resolve-MediaMtxExecutable $MediaMtxPath
    $rtmpListeners = @(Get-DemoPortListeners 1935)
    $hlsListeners = @(Get-DemoPortListeners 8888)
    if (-not $mediamtxExe) {
        Write-Warning "MediaMTX executable was not found (checked $mediaDir\mediamtx.exe and PATH). Skipping MediaMTX startup; Laravel and FastAPI continue normally."
    } elseif (-not (Test-Path -LiteralPath $mediaConfigPath)) {
        Write-Warning "MediaMTX config was not found at $mediaConfigPath. Skipping MediaMTX startup."
    } elseif ($rtmpListeners.Count -gt 0 -or $hlsListeners.Count -gt 0) {
        $existingMedia = @(Get-Process -Name mediamtx -ErrorAction SilentlyContinue)
        if ($existingMedia.Count -gt 0) {
            Write-Host 'MediaMTX already listening on port 1935/8888; leaving it untouched.'
        } else {
            Write-Warning 'Port 1935 or 8888 is already occupied by another process; skipping MediaMTX startup.'
        }
    } else {
        $startedProcesses += Start-Process `
            -FilePath $mediamtxExe `
            -ArgumentList ('"{0}"' -f $mediaConfigPath) `
            -WorkingDirectory $mediaDir `
            -PassThru
        Write-Host "Started MediaMTX using $mediaConfigPath (WorkingDirectory: $mediaDir)."
    }
}

$deadline = (Get-Date).AddSeconds(20)
do {
    Start-Sleep -Seconds 1
    $aiListeners = Get-DemoPortListeners 8001
    $webListeners = Get-DemoPortListeners 8000
} while (($aiListeners.Count -eq 0 -or $webListeners.Count -eq 0) -and (Get-Date) -lt $deadline)

Write-Host ''
Write-Host 'Listener status (no secrets or database connection details are displayed):'
$reportPorts = @(8000, 8001) + $backendPorts
if ($WithMedia.IsPresent) {
    $reportPorts += $mediaPorts
}
foreach ($port in $reportPorts) {
    $listeners = Get-DemoPortListeners $port
    if ($listeners.Count -eq 0) {
        Write-Warning "TCP $port has no listener."
    } else {
        $listeners | Format-Table -AutoSize
    }
}

Write-Host 'Demo URL: http://26.237.45.72:8000'
if ($WithMedia.IsPresent) {
    Write-Host 'MediaMTX: RTMP tcp/1935, HLS http://26.237.45.72:8888/live/{stream}/index.m3u8'
}
Write-Host 'Laravel demo server: threaded Python proxy -> four PHP backend workers.'
Write-Host 'No migration or seeder was run.'

if ($Wait.IsPresent) {
    Write-Host 'Wait mode active. Press Ctrl+C to stop started demo services and reset live streams to offline...'
    try {
        while ($true) {
            Start-Sleep -Seconds 2
        }
    } finally {
        Write-Host ''
        Write-Host 'Stopping demo services started by this session...'
        foreach ($proc in $startedProcesses) {
            if ($proc -and -not $proc.HasExited) {
                Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue
            }
        }
        Invoke-ResetLiveStreams $phpCommand.Source
    }
}
