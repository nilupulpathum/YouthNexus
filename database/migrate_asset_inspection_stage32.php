<?php
/** Run once (safe to rerun). Requires the original inspection migration. Back up first. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../app/core/config.php';
try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET,
        DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    // MariaDB 10.4+; DDL auto-commits. Each step is repeatable.
    $pdo->exec("ALTER TABLE AssetInspectionItem
        ADD COLUMN IF NOT EXISTS verification_status ENUM('Unchecked','Verified','Partial','Inaccessible','OnLoan','UnderRepair') NOT NULL DEFAULT 'Unchecked',
        ADD COLUMN IF NOT EXISTS verification_issues VARCHAR(255) NOT NULL DEFAULT '',
        ADD COLUMN IF NOT EXISTS location_breakdown TEXT NULL,
        ADD COLUMN IF NOT EXISTS observed_asset_tags TEXT NULL,
        ADD COLUMN IF NOT EXISTS snapshot_stock_id INT NULL,
        ADD COLUMN IF NOT EXISTS snapshot_stock_revision BIGINT UNSIGNED NULL");
    $pdo->exec("ALTER TABLE AssetInspectionFinding MODIFY discrepancy_type ENUM('QuantityShortage','QuantitySurplus','DamagedCondition','PoorCondition','MissingRegistrationAsset','DiscoveredUnregistered','VerificationException','ConditionDeterioration') NOT NULL");
    $pdo->exec("ALTER TABLE AssetStock ADD COLUMN IF NOT EXISTS inspection_revision BIGINT UNSIGNED NOT NULL DEFAULT 0");
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_assetstock_inspection_revision BEFORE UPDATE ON AssetStock FOR EACH ROW
        SET NEW.inspection_revision = OLD.inspection_revision + 1");
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_aii_stage32_protect BEFORE UPDATE ON AssetInspectionItem FOR EACH ROW BEGIN
        DECLARE v_status VARCHAR(50);
        SELECT status INTO v_status FROM AssetInspection WHERE inspection_id = OLD.inspection_id;
        IF v_status <> 'Draft' AND (NEW.verification_status <> OLD.verification_status OR NEW.verification_issues <> OLD.verification_issues OR NOT (NEW.location_breakdown <=> OLD.location_breakdown) OR NOT (NEW.observed_asset_tags <=> OLD.observed_asset_tags)) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Submitted verification cannot be changed';
        END IF;
        IF NOT (NEW.snapshot_stock_id <=> OLD.snapshot_stock_id) OR NOT (NEW.snapshot_stock_revision <=> OLD.snapshot_stock_revision) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Stock snapshot identity cannot be changed';
        END IF;
    END");
    $pdo->exec("CREATE TABLE IF NOT EXISTS AssetInspectionCorrectiveAction (
        corrective_action_id INT AUTO_INCREMENT PRIMARY KEY,
        inspection_id INT NOT NULL,
        finding_id INT NOT NULL,
        action_type ENUM('AdjustCatalogStock','Recover','Repair','RegisterAsset','VerifyOwnership','Investigate','FollowUpInspection','CorrectRecords') NOT NULL,
        status ENUM('Proposed','Authorized','Reported','Completed','Rejected') NOT NULL DEFAULT 'Proposed',
        proposed_by INT NOT NULL,
        proposal_notes TEXT NOT NULL,
        decision_by INT NULL,
        decision_notes TEXT NULL,
        reported_by INT NULL,
        completion_notes TEXT NULL,
        verified_by INT NULL,
        verification_notes TEXT NULL,
        applied_delta INT NULL,
        stock_before INT NULL,
        stock_after INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_aica_inspection (inspection_id), KEY idx_aica_finding (finding_id),
        FOREIGN KEY (inspection_id) REFERENCES AssetInspection(inspection_id),
        FOREIGN KEY (finding_id) REFERENCES AssetInspectionFinding(finding_id),
        FOREIGN KEY (proposed_by) REFERENCES User(user_id),
        FOREIGN KEY (decision_by) REFERENCES User(user_id),
        FOREIGN KEY (reported_by) REFERENCES User(user_id),
        FOREIGN KEY (verified_by) REFERENCES User(user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS DivisionAssetReceipt (
        receipt_id INT AUTO_INCREMENT PRIMARY KEY, transfer_id INT NOT NULL,
        previous_received INT NOT NULL, quantity INT NOT NULL, received_by INT NOT NULL,
        notes VARCHAR(500) NOT NULL, received_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uk_dar_transfer_previous (transfer_id,previous_received),
        FOREIGN KEY (transfer_id) REFERENCES AssetTransfer(transfer_id),
        FOREIGN KEY (received_by) REFERENCES User(user_id),
        CHECK (previous_received >= 0 AND quantity > 0)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS DivisionReceiptIssue (
        issue_id INT AUTO_INCREMENT PRIMARY KEY, transfer_id INT NULL, allocation_id INT NULL,
        status ENUM('Open','Responded','Resolved') NOT NULL DEFAULT 'Open',
        reason VARCHAR(500) NOT NULL, opened_by INT NOT NULL, opened_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        sender_response VARCHAR(500) NULL, responded_by INT NULL, responded_at DATETIME NULL,
        resolution VARCHAR(500) NULL, resolved_by INT NULL, resolved_at DATETIME NULL,
        KEY idx_dri_transfer (transfer_id,status), KEY idx_dri_allocation (allocation_id,status),
        FOREIGN KEY (transfer_id) REFERENCES AssetTransfer(transfer_id),
        FOREIGN KEY (allocation_id) REFERENCES FundAllocation(allocation_id),
        FOREIGN KEY (opened_by) REFERENCES User(user_id), FOREIGN KEY (responded_by) REFERENCES User(user_id), FOREIGN KEY (resolved_by) REFERENCES User(user_id),
        CHECK ((transfer_id IS NULL) <> (allocation_id IS NULL))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    echo "Stage 3.2 schema installed. Existing historical records were not rewritten.\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
