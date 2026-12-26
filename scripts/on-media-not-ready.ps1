param(
    [string]$Path = $env:MTX_PATH
)

$ErrorActionPreference = 'Stop'

$normalized = ([string]$Path).Trim()
if ($normalized -eq '' -or $normalized -notmatch '(?:^|/)stream-[0-9]+$') {
    exit 0
}

$repoRoot = Split-Path -Parent $PSScriptRoot
$artisanPath = Join-Path $repoRoot 'apps\web-php\artisan'
if (-not (Test-Path -LiteralPath $artisanPath)) {
    exit 0
}

$phpCommand = Get-Command php.exe -ErrorAction SilentlyContinue
if (-not $phpCommand) {
    exit 0
}

& $phpCommand.Source $artisanPath 'streams:reset-live' "--path=$normalized"
exit $LASTEXITCODE
