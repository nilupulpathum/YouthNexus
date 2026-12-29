[CmdletBinding()]
param(
    [string]$SourceDatabase = 'youthnexus',
    [string]$Mysql = 'C:\xampp\mysql\bin\mysql.exe',
    [string]$Mysqldump = 'C:\xampp\mysql\bin\mysqldump.exe',
    [string]$ClientDefaultsFile = '',
    [switch]$CreateDisposableSchemas
)
$ErrorActionPreference = 'Stop'
if (!$CreateDisposableSchemas) { throw 'Pass -CreateDisposableSchemas to explicitly authorize creation of four new local databases.' }
if ($SourceDatabase -cnotmatch '^[A-Za-z0-9_]+$' -or $SourceDatabase -like 'youthnexus_qi_test_*') { throw 'Select the normal local application database as the schema source.' }
if ($env:YN_DB_NAME -and $env:YN_DB_NAME -ne $SourceDatabase) { throw 'Source does not match configured YN_DB_NAME.' }
if ($env:YN_DB_HOST -and $env:YN_DB_HOST -notin @('localhost','127.0.0.1')) { throw 'Local MariaDB only.' }
foreach ($exe in @($Mysql,$Mysqldump)) { if (!(Test-Path -LiteralPath $exe -PathType Leaf)) { throw "Missing $exe" } }
$client = @()
if ($ClientDefaultsFile) {
    # Must be first argument. Keep passwords in a private local option file, not the command or repository.
    $client += "--defaults-extra-file=$((Resolve-Path -LiteralPath $ClientDefaultsFile).Path)"
}
$client += @('--host=127.0.0.1','--port=3306','--user=root')
$stamp = (Get-Date -Format 'yyyyMMdd_HHmmss') + '_' + (Get-Random -Minimum 100000 -Maximum 999999)
$folder = Join-Path $env:TEMP "YouthNexusAcceptance_$stamp"
New-Item -ItemType Directory -Path $folder | Out-Null
$schema = Join-Path $folder 'schema-only.sql'
# Read definitions only. No routines/events (which can have side effects), no business data, no table locks.
& $Mysqldump @client --no-data --triggers --skip-routines --skip-events --skip-lock-tables --skip-add-drop-table "--result-file=$schema" $SourceDatabase
if ($LASTEXITCODE -ne 0) { throw 'Schema-only export failed. No test suites started.' }
$sql = [System.IO.File]::ReadAllText($schema)
$source = [regex]::Escape($SourceDatabase)
# Reject unexpected database selection or explicit references to the original database before import.
if ($sql -match '(?im)^\s*USE\s+' -or $sql -match '(?i)\b(?:CREATE|DROP|ALTER)\s+(?:DATABASE|SCHEMA)\b' -or
    $sql -match ('(?i)(?:`' + $source + '`|\b' + $source + '\b)\s*\.')) {
    throw "Dump contains database-specific SQL. Inspect $schema locally; no imports performed."
}
$dbs = @(1..4 | ForEach-Object { "youthnexus_qi_test_${stamp}_$_" })
$sourceFile = $schema.Replace('\','/')
foreach ($db in $dbs) {
    Write-Host "Creating fresh schema: $db"
    # CREATE without IF NOT EXISTS deliberately refuses collisions. Never DROP or overwrite.
    & $Mysql @client "--execute=CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci"
    if ($LASTEXITCODE -ne 0) { throw "Could not create $db; stop. Existing schemas were not overwritten." }
    & $Mysql @client "--database=$db" "--execute=source $sourceFile"
    if ($LASTEXITCODE -ne 0) { throw "Import into $db failed. Stop; do not reuse a partial schema." }
}
Write-Host "Four empty schema-only clones created. No production rows copied. Definitions at $schema"
Write-Host 'Save the following command; it runs three financial/stock suites and the event/attendance/announcement suite:'
Write-Host ("& .\scripts\test_divisional_acceptance.ps1 -Integration -TestDatabases @('" + ($dbs -join "','") + "')")
