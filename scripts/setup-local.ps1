param([switch]$Seed)
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'php-runtime.ps1')
Set-Location -LiteralPath $projectRoot
& composer install --no-interaction --prefer-dist
if ($LASTEXITCODE -ne 0) { throw 'Composer installation failed.' }
if (-not (Test-Path -LiteralPath '.env')) { Copy-Item -LiteralPath '.env.example' -Destination '.env' }
if (-not (Select-String -LiteralPath '.env' -Pattern '^APP_KEY=.+$' -Quiet)) {
    & $phpExecutable artisan key:generate
    if ($LASTEXITCODE -ne 0) { throw 'Application key generation failed.' }
}
if (-not (Test-Path -LiteralPath 'database/database.sqlite')) {
    New-Item -ItemType File -Path 'database/database.sqlite' | Out-Null
}
& $phpExecutable artisan migrate --force
if ($LASTEXITCODE -ne 0) { throw 'Database migration failed.' }
if ($Seed) {
    & $phpExecutable artisan db:seed
    if ($LASTEXITCODE -ne 0) { throw 'Development database seeding failed.' }
}
Push-Location -LiteralPath (Join-Path $projectRoot 'frontend')
try {
    & npm.cmd ci --no-audit --no-fund
    if ($LASTEXITCODE -ne 0) { throw 'Frontend dependency installation failed.' }
    & npm.cmd run build
    if ($LASTEXITCODE -ne 0) { throw 'Frontend build failed.' }
} finally {
    Pop-Location
}
