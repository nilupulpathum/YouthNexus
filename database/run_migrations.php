<?php
/**
 * Master Migration Runner for YouthNexus
 *
 * Stage 7.1: explicit guarded upgrade; legacy migration replay is separate.
 *
 * Usage: php database/run_migrations.php --stage71 [options]
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
// Existing installations must choose the reviewed upgrade instead of replaying legacy migrations.
if (($argv[1] ?? '') === '--stage71') {
    require_once __DIR__ . '/stage71_upgrade.php';
    exit(stage71Main(array_slice($argv, 2), dirname(__DIR__)));
}
if (($argv[1] ?? '') === '--divisional-upgrade') {
    require_once __DIR__ . '/divisional_upgrade.php';
    exit(duMigration(array_slice($argv, 2)));
}
if (($argv[1] ?? '') === '--national-receipts') {
    require_once __DIR__ . '/migrate_national_receipt_two_phase.php';
    exit(nrMigration(array_slice($argv, 2)));
}
if (($argv[1] ?? '') !== '--legacy-bootstrap' || count($argv) !== 2) {
    fwrite(STDERR, "Use --stage71, --divisional-upgrade or --national-receipts for guarded operations. --legacy-bootstrap is only for separately approved legacy setup. See docs/divisional-dev-integration.md.\n");
    exit(1);
}
require_once __DIR__ . '/../app/core/config.php';

$php = PHP_BINARY ?: 'php';

// Order matters for initial table dependencies
$orderedMigrations = [
    'migrate_fund_transfer.php',
    'migrate_broadcast_announcements.php',
    'migrate_announcement_archive_restore.php',
    'migrate_divisional_reports.php',
    'migrate_manage_reports.php',
    'migrate_national_analytics.php',
    'migrate_divisional_club_health.php',
    'migrate_annual_audit.php',
    'migrate_annual_audit_v2.php',
    'migrate_divisional_club_audit.php',
    'migrate_zonal_audit_flags.php',
    'migrate_divisional_treasurer.php',
    'migrate_divisional_void_request.php',
    'migrate_divisional_asset_management.php',
    'migrate_manage_assets.php',
    'migrate_divisional_lifecycle.php',
    'migrate_event_rsvp.php',
    'migrate_event_budget.php',
    'migrate_handover_log.php',
    'migrate_manage_user.php',
    'migrate_cv_skill_endorsement.php',
    'migrate_notification_prefs.php',
    'migrate_recipient_bank_accounts.php',
    'migrate_fund_receipts.php',
    'migrate_zonal_account_uniqueness.php',
    'migrate_notification_align.php',
    'migrate_report_catalog_cleanup.php',
    'migrate_password_reset_otp.php',
];

echo "=== YouthNexus Master Migration Runner ===\n\n";

$allPassed = true;

foreach ($orderedMigrations as $file) {
    $fullPath = __DIR__ . '/' . $file;
    if (!file_exists($fullPath)) {
        continue;
    }

    echo "Running: $file ... ";
    $output = [];
    $returnCode = 0;
    exec("\"$php\" \"$fullPath\" 2>&1", $output, $returnCode);

    if ($returnCode === 0) {
        echo "OK\n";
    } else {
        echo "FAILED (code $returnCode)\n";
        echo "--- Details ---\n" . implode("\n", $output) . "\n---------------\n";
        $allPassed = false;
    }
}

echo "\n" . ($allPassed ? "=== Legacy migrations completed; Stage 7.1 was NOT applied. ===" : "=== Some legacy migrations encountered issues. ===") . "\n";
exit($allPassed ? 0 : 1);
