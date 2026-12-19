[CmdletBinding()]
param(
    [ValidateRange(1, 65535)]
    [int]$Port = 5011,
    [string]$PhpPath
)

$ErrorActionPreference = 'Stop'

function Resolve-PhpExecutable {
    param([string]$ExplicitPath)

    if (-not [string]::IsNullOrWhiteSpace($ExplicitPath)) {
        if (-not (Test-Path -LiteralPath $ExplicitPath -PathType Leaf)) {
            throw "Specified PHP executable was not found: $ExplicitPath"
        }
        return (Resolve-Path -LiteralPath $ExplicitPath).Path
    }

    $phpCommand = Get-Command php -ErrorAction SilentlyContinue
    if ($phpCommand) {
        return $phpCommand.Source
    }

    $registryPaths = @(
        [Environment]::GetEnvironmentVariable('Path', 'User'),
        [Environment]::GetEnvironmentVariable('Path', 'Machine')
    ) -join ';' -split ';' | Where-Object { -not [string]::IsNullOrWhiteSpace($_) } | Select-Object -Unique

    foreach ($dir in $registryPaths) {
        $candidate = Join-Path $dir.Trim('"') 'php.exe'
        if (Test-Path -LiteralPath $candidate -PathType Leaf) {
            return $candidate
        }
    }

    $commonPatterns = @(
        (Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Packages\*PHP*\php.exe'),
        (Join-Path $env:USERPROFILE 'scoop\shims\php.exe'),
        'C:\xampp\php\php.exe',
        'C:\laragon\bin\php\*\php.exe',
        'C:\wamp64\bin\php\*\php.exe',
        'C:\php\php.exe',
        'C:\tools\php*\php.exe'
    )

    foreach ($pattern in $commonPatterns) {
        $match = Get-Item -Path $pattern -ErrorAction SilentlyContinue | Sort-Object FullName -Descending | Select-Object -First 1
        if ($match) {
            return $match.FullName
        }
    }

    return $null
}

$phpExe = Resolve-PhpExecutable -ExplicitPath $PhpPath
if (-not $phpExe) {
    throw 'PHP CLI was not found. Install PHP and add it to PATH (or pass -PhpPath), then try again.'
}

$publicDirectory = Join-Path $PSScriptRoot 'public'
$router = Join-Path $publicDirectory 'index.php'
if (-not (Test-Path -LiteralPath $router -PathType Leaf)) {
    throw "API entry point not found: $router"
}

Write-Host "Using PHP: $phpExe"
Write-Host "Starting MotionLab API at http://127.0.0.1:$Port"
Write-Host 'Press Ctrl+C to stop the server.'

& $phpExe -S "127.0.0.1:$Port" -t $publicDirectory $router
if ($LASTEXITCODE -ne 0) {
    throw "PHP server exited with code $LASTEXITCODE."
}
