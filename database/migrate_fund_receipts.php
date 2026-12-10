<?php
/**
 * Migration Script: Fund Allocation Receipts
 *
 * Adds `FundAllocation.receipt_url` — the stored upload that proves a fund
 * allocation transfer. The New Fund Allocation popup requires this receipt,
 * and the Transaction Details modal links back to it.
 *
 * Idempotent and safe to re-run.
 *
 * Usage: c:\xampp\php\php.exe database/migrate_fund_receipts.php
 */

require_once __DIR__ . '/../app/core/config.php';

try {
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    echo "Connected to database.\n";

    $tableCheck = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
    ");
    $tableCheck->execute(['FundAllocation']);

    if ((int) $tableCheck->fetchColumn() === 0) {
        throw new RuntimeException(
            'Required table `FundAllocation` does not exist. ' .
            'Run migrate_fund_transfer.php first, then retry.'
        );
    }

    $columns = $pdo->query('SHOW COLUMNS FROM `FundAllocation`')->fetchAll(PDO::FETCH_COLUMN);

    if (!in_array('receipt_url', $columns, true)) {
        $pdo->exec(
            'ALTER TABLE `FundAllocation`
             ADD COLUMN `receipt_url` VARCHAR(255) NULL AFTER `purpose_description`'
        );
        echo "Added `receipt_url` column to FundAllocation.\n";
    } else {
        echo "FundAllocation.receipt_url already present, skipping.\n";
    }

    echo "=== Fund allocation receipts migration complete ===\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
