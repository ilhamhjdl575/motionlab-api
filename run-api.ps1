[CmdletBinding()]
param(
    [ValidateRange(1, 65535)]
    [int]$Port = 5011
)

$ErrorActionPreference = 'Stop'

$php = Get-Command php -ErrorAction SilentlyContinue
if (-not $php) {
    throw 'PHP CLI was not found. Install PHP and add it to PATH, then try again.'
}

$publicDirectory = Join-Path $PSScriptRoot 'public'
$router = Join-Path $publicDirectory 'index.php'
if (-not (Test-Path -LiteralPath $router -PathType Leaf)) {
    throw "API entry point not found: $router"
}

Write-Host "Starting MotionLab API at http://127.0.0.1:$Port"
Write-Host 'Press Ctrl+C to stop the server.'

& $php.Source -S "127.0.0.1:$Port" -t $publicDirectory $router
if ($LASTEXITCODE -ne 0) {
    throw "PHP server exited with code $LASTEXITCODE."
}
