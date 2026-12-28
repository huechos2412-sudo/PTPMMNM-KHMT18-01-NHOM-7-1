param(
    [string]$Path = $env:MTX_PATH,
    [string]$SegmentPath = $env:MTX_SEGMENT_PATH
)

$ErrorActionPreference = 'Stop'

$normalized = ([string]$Path).Trim()
if ($normalized -eq '' -or $normalized -notmatch '(?:^|/)stream-[0-9]+$') {
    exit 0
}

$rawFile = ([string]$SegmentPath).Trim()
if ($rawFile -eq '') {
    exit 0
}

try {
    $resolvedFile = (Resolve-Path -LiteralPath $rawFile -ErrorAction Stop).ProviderPath
} catch {
    exit 0
}

if (-not (Test-Path -LiteralPath $resolvedFile -PathType Leaf)) {
    exit 0
}

$fileItem = Get-Item -LiteralPath $resolvedFile
if ($fileItem.Length -le 0) {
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

& $phpCommand.Source $artisanPath 'streams:attach-recording' "--path=$normalized" "--file=$resolvedFile"
exit $LASTEXITCODE
