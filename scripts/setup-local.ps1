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
& $phpExecutable -r 'exit(extension_loaded("pdo_pgsql") ? 0 : 1);'
if ($LASTEXITCODE -ne 0) { throw 'PostgreSQL PHP extension pdo_pgsql is required. Check scripts/php-runtime.ps1 and PHP ext.' }
if (-not (Select-String -LiteralPath '.env' -Pattern '^DB_CONNECTION=pgsql$' -Quiet)) {
    throw 'Set DB_CONNECTION=pgsql and configure the PostgreSQL credentials in .env before setup.'
}
if (-not (Get-Command pg_dump.exe -ErrorAction SilentlyContinue) -or -not (Get-Command pg_restore.exe -ErrorAction SilentlyContinue)) {
    throw 'PostgreSQL client tools pg_dump and pg_restore are required and must be on PATH or installed under C:\Program Files\PostgreSQL.'
}
& $phpExecutable artisan migrate --force
if ($LASTEXITCODE -ne 0) { throw 'PostgreSQL migration failed. Confirm the server is running and the configured database exists and is accessible.' }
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
