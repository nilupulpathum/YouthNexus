[CmdletBinding()]
param(
    [string]$Php = 'C:\xampp\php\php.exe',
    [switch]$Browser,
    [switch]$Integration,
    [string[]]$TestDatabases = @()
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Push-Location $root
try {
    if (!(Test-Path -LiteralPath $Php -PathType Leaf)) { throw "PHP CLI not found: $Php" }
    # Explicit allowlist: never run seed files, migrations or live tests by wildcard.
    $offline = @(
        'test_stage69_security.php',
        'test_stage71_schema_plan.php',
        'test_divisional_dev_integration_rules.php',
        'test_divisional_final_review.php',
        'test_divisional_report_snapshots.php',
        'test_divisional_financial_reporting_stage68a.php',
        'test_divisional_asset_reporting_stage68b.php',
        'test_divisional_asset_report_presentation.php',
        'test_club_finance_audit_rules.php',
        'test_club_finance_audit_print.php',
        'test_quantity_inspection_rules.php',
        'test_club_asset_receipt_rules.php',
        'test_club_asset_immediate_transfer_mock.php',
        'test_club_asset_receipt_mock.php',
        'test_club_asset_cancellation_mock.php',
        'test_club_fund_reconciliation_rules.php',
        'test_club_fund_reconciliation_mock.php',
        'test_club_fund_cancellation_mock.php'
    )
    $results = New-Object 'System.Collections.Generic.List[object]'
    function Record([string]$name, [string]$status) {
        $results.Add([pscustomobject]@{ Test = $name; Result = $status })
    }
    function Run-Php([string]$script, [string[]]$arguments = @()) {
        Write-Host "`n=== $script ==="
        if (!(Test-Path -LiteralPath "scripts/$script")) { Record $script 'FAIL (missing)'; return }
        & $Php "scripts/$script" @arguments
        if ($LASTEXITCODE -eq 0) { Record $script 'PASS' } else { Record $script 'FAIL' }
    }

    # Check syntax on the two new PHP test helpers before running the suites.
    foreach ($test in @('verify_divisional_test_database.php', 'test_divisional_event_integration.php')) {
        & $Php -l "scripts/$test"
        if ($LASTEXITCODE -eq 0) { Record "Syntax: $test" 'PASS' } else { Record "Syntax: $test" 'FAIL' }
    }
    foreach ($test in $offline) { Run-Php $test }

    Write-Host "`n=== UI contract lint ==="
    # Only the exact previously reported zonal issue is acknowledged; never suppress other errors.
    # Windows PowerShell 5 can treat redirected native stderr as a terminating error.
    $previousPreference = $ErrorActionPreference
    try {
        $ErrorActionPreference = 'Continue'
        $lint = @(& $Php scripts/lint_views.php 2>&1 | ForEach-Object { "$_" })
        $lintExit = $LASTEXITCODE
    } finally { $ErrorActionPreference = $previousPreference }
    $lint | ForEach-Object { Write-Host $_ }
    $known = 'app/views/zonaltreasurer/audit.view.php: static inline style: width:auto;margin:0;'
    $messages = @($lint | Where-Object { $_.Trim() -ne '' })
    if ($lintExit -eq 0) { Record 'UI contract lint' 'PASS' }
    elseif ($messages.Count -eq 1 -and $messages[0].Trim() -eq $known) {
        Record 'UI contract lint' 'KNOWN ZONAL ISSUE (not a pass)'
    } else { Record 'UI contract lint' 'FAIL' }

    if ($Browser) {
        Write-Host "`n=== Browser fixtures (no server/database) ==="
        & node scripts/test_divisional_browser.cjs
        if ($LASTEXITCODE -eq 0) { Record 'Browser fixtures' 'PASS' } else { Record 'Browser fixtures' 'FAIL' }
    } else { Record 'Browser fixtures' 'SKIPPED (use -Browser)' }

    if ($Integration) {
        # Each suite writes its own fixtures and expects a separate disposable schema.
        if ($TestDatabases.Count -ne 4 -or @($TestDatabases | Select-Object -Unique).Count -ne 4) {
            throw 'Supply four distinct empty test schemas via -TestDatabases (see docs).'
        }
        foreach ($db in $TestDatabases) {
            if ($db -cnotmatch '^youthnexus_qi_test_[0-9_]+$' -or $db -eq $env:YN_DB_NAME) {
                throw "Refusing non-disposable schema name: $db"
            }
        }
        if ($env:YN_DB_HOST -and $env:YN_DB_HOST -notin @('localhost','127.0.0.1')) {
            throw 'Integration tests are restricted to local MariaDB.'
        }
        # Verify every target before any suite can write fixtures.
        foreach ($db in $TestDatabases) {
            & $Php scripts/verify_divisional_test_database.php $db
            if ($LASTEXITCODE -ne 0) { throw "Unsafe or incomplete integration target: $db" }
        }
        $live = @('test_divisional_dev_integration.php', 'test_club_finance_audit_integration.php',
                  'test_quantity_inspection_integration.php', 'test_divisional_event_integration.php')
        for ($i = 0; $i -lt $live.Count; $i++) {
            Run-Php $live[$i] @('--database', $TestDatabases[$i], '--allow-test-data')
        }
    } else { Record 'Live MariaDB integration (4 suites)' 'SKIPPED (use -Integration)' }

    Write-Host "`n=== Final divisional test summary ==="
    $results | Format-Table -AutoSize
    if (@($results | Where-Object { $_.Result -like 'FAIL*' }).Count -gt 0) { exit 1 }
    Write-Host 'No failures in the executed tests. Skips and known issues are not passes.'
} finally { Pop-Location }
