$ErrorActionPreference = 'Stop'
$projectRoot = [System.IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
$postgresBin = $null
$postgresClient = Get-Command pg_dump.exe -ErrorAction SilentlyContinue | Select-Object -First 1
if ($postgresClient) { $postgresBin = Split-Path $postgresClient.Source }
if (-not $postgresBin) {
    $postgresRoot = 'C:\Program Files\PostgreSQL'
    if (Test-Path -LiteralPath $postgresRoot -PathType Container) {
        foreach ($installation in (Get-ChildItem -LiteralPath $postgresRoot -Directory | Sort-Object Name -Descending)) {
            $candidate = Join-Path $installation.FullName 'bin\pg_dump.exe'
            if (Test-Path -LiteralPath $candidate -PathType Leaf) {
                $postgresBin = Split-Path $candidate
                break
            }
        }
    }
}
if ($postgresBin) { $env:Path = $postgresBin + ';' + $env:Path }
$candidates = @($env:NASAQ_PHP, (Get-Command php -ErrorAction SilentlyContinue | Select-Object -ExpandProperty Source), 'C:\php84\php.exe', 'C:\xampp\php\php.exe')
$phpExecutable = $null
foreach ($candidate in $candidates) {
    if (-not $candidate -or -not (Test-Path -LiteralPath $candidate -PathType Leaf)) { continue }
    & $candidate -r 'exit(PHP_VERSION_ID >= 80200 ? 0 : 1);' 2>$null
    if ($LASTEXITCODE -eq 0) { $phpExecutable = $candidate; break }
}
if (-not $phpExecutable) { throw 'PHP 8.2 or newer is required. Set NASAQ_PHP to its php.exe path.' }

# Enable bundled extensions locally without changing the machine PHP configuration.
$extensionDirectory = Join-Path (Split-Path $phpExecutable) 'ext'
$previousScanDirectory = $env:PHP_INI_SCAN_DIR
$env:PHP_INI_SCAN_DIR = ''
try {
    $loadedExtensions = @(& $phpExecutable -r 'echo implode(PHP_EOL, get_loaded_extensions());')
} finally {
    $env:PHP_INI_SCAN_DIR = $previousScanDirectory
}
$directives = @()
foreach ($extension in @('gd', 'zip', 'pdo_pgsql', 'sodium')) {
    if ($loadedExtensions -contains $extension) { continue }
    $extensionPath = Join-Path $extensionDirectory "php_$extension.dll"
    if (-not (Test-Path -LiteralPath $extensionPath)) { throw "Required PHP extension is missing: $extension" }
    $directives += 'extension="' + $extensionPath.Replace('\', '/') + '"'
}
$sqliteExtension = Join-Path $extensionDirectory 'php_pdo_sqlite.dll'
if (($loadedExtensions -notcontains 'pdo_sqlite') -and (Test-Path -LiteralPath $sqliteExtension)) {
    $directives += 'extension="' + $sqliteExtension.Replace('\', '/') + '"'
}
$scanDirectory = Join-Path $projectRoot 'storage\framework\php-runtime'
New-Item -ItemType Directory -Path $scanDirectory -Force | Out-Null
$directives | Set-Content -LiteralPath (Join-Path $scanDirectory 'nasaq.ini') -Encoding ascii
if ($env:PHP_INI_SCAN_DIR -ne $scanDirectory) {
    $env:PHP_INI_SCAN_DIR = if ($env:PHP_INI_SCAN_DIR) { $scanDirectory + ';' + $env:PHP_INI_SCAN_DIR } else { $scanDirectory }
}
$env:Path = (Split-Path $phpExecutable) + ';' + $env:Path
