<?php
/**
 * Asset Approval Workflow Migration
 *
 * Extends AssetRequest for zone-to-national requests and adds decision
 * tracking columns to AssetTransfer. All changes are additive and the
 * script is safe to run more than once.
 *
 * Usage: php database/migrate_asset_approval_workflow.php
 */

require_once __DIR__ . '/../app/core/config.php';

try {
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME
         . ';charset=' . DB_CHARSET;
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    echo "Connected to database " . DB_NAME . ".\n";

    // Helper: current ENUM definition of a column.
    $enumOf = function ($table, $column) use ($pdo) {
        $q = $pdo->prepare(
            "SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
               AND COLUMN_NAME = ?"
        );
        $q->execute([$table, $column]);
        return (string) ($q->fetchColumn() ?: '');
    };

    // ------------------------------------------------------------------
    // 1. AssetRequest ENUM extensions (append-only, never reorder).
    // ------------------------------------------------------------------
    $extensions = [
        ['requester_level', "ENUM('Club','Divisional','Zonal') NOT NULL", 'Zonal'],
        ['requested_to_level', "ENUM('Divisional','Zonal','National') NOT NULL", 'National'],
        ['scope_direction', "ENUM('ClubToDivision','DivisionToZonal','ZonalToNational') NOT NULL", 'ZonalToNational'],
    ];
    foreach ($extensions as [$column, $definition, $requiredValue]) {
        $current = $enumOf('AssetRequest', $column);
        if ($current === '') {
            die('AssetRequest.' . $column
                . " is missing - run migrate_divisional_asset_management.php first.\n");
        }
        if (strpos($current, "'" . $requiredValue . "'") === false) {
            $pdo->exec("ALTER TABLE AssetRequest MODIFY $column $definition");
            echo "AssetRequest.$column extended with '$requiredValue'.\n";
        } else {
            echo "AssetRequest.$column already current.\n";
        }
    }

    // ------------------------------------------------------------------
    // 2. AssetTransfer: decision tracking columns.
    // ------------------------------------------------------------------
    $columns = $pdo->query(
        "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'AssetTransfer'"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('decided_by', $columns, true)) {
        $pdo->exec("ALTER TABLE AssetTransfer
            ADD decided_by INT NULL AFTER transferred_by,
            ADD decided_at TIMESTAMP NULL DEFAULT NULL AFTER decided_by,
            ADD decision_note VARCHAR(500) NULL AFTER decided_at");
        echo "AssetTransfer decision columns added.\n";
    } else {
        echo "AssetTransfer decision columns already present.\n";
    }

    // ------------------------------------------------------------------
    // 3. AssetTransfer.status: append 'Rejected'.
    // ------------------------------------------------------------------
    $statusType = $enumOf('AssetTransfer', 'status');
    if ($statusType === '') {
        die("AssetTransfer.status is missing - run migrate_manage_assets.php first.\n");
    }
    if (strpos($statusType, "'Rejected'") === false) {
        $pdo->exec("ALTER TABLE AssetTransfer MODIFY status
            ENUM('Completed','Pending','In-Transit','Cancelled','Rejected')
            NOT NULL DEFAULT 'Completed'");
        echo "AssetTransfer.status extended with 'Rejected'.\n";
    } else {
        echo "AssetTransfer.status already current.\n";
    }

    // ------------------------------------------------------------------
    // 4. Optional FK for decided_by (matches AssetRequest pattern).
    // ------------------------------------------------------------------
    $foreignKeys = $pdo->query(
        "SELECT CONSTRAINT_NAME FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'AssetTransfer'
           AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('fk_asset_transfer_decided_by', $foreignKeys, true)) {
        $pdo->exec("ALTER TABLE AssetTransfer
            ADD CONSTRAINT fk_asset_transfer_decided_by
            FOREIGN KEY (decided_by) REFERENCES User(user_id)");
        echo "FK fk_asset_transfer_decided_by added.\n";
    } else {
        echo "FK fk_asset_transfer_decided_by already present.\n";
    }

    echo "\n=== Asset Approval Workflow Migration Completed ===\n";
} catch (Throwable $exception) {
    die("Migration failed: " . $exception->getMessage() . "\n");
}
