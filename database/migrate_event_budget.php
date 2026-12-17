<?php
/**
 * Migration: club event estimated budget.
 *
 * Adds Event.budget (DECIMAL(12,2) NULL) so the secretary's create-event
 * budget is persisted instead of silently discarded. Idempotent — safe to
 * run repeatedly.
 *
 * Usage: c:\xampp\php\php.exe database/migrate_event_budget.php
 */

require_once __DIR__ . '/../app/core/config.php';

try {
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    $exists = $pdo->query(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Event' AND COLUMN_NAME = 'budget'"
    )->fetchColumn();

    if (!$exists) {
        $pdo->exec("ALTER TABLE `Event` ADD COLUMN `budget` DECIMAL(12,2) NULL");
        echo "Added column `Event.budget`." . PHP_EOL;
    } else {
        echo "Column `Event.budget` already exists - skipped." . PHP_EOL;
    }

    echo PHP_EOL . "=== Event Budget Migration Completed Successfully ===" . PHP_EOL;
} catch (Throwable $exception) {
    echo "MIGRATION FAILED: " . $exception->getMessage() . PHP_EOL;
    exit(1);
}
