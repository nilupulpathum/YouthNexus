<?php
/**
 * Database Migration Script: Divisional Physical Asset Inspection
 *
 * Feature: Divisional Physical Asset Inspection
 * Architecture: Architecture Freeze Candidate 2.7 (Snapshot & Audit Integrity Hardening)
 *
 * Creates the 7 core inspection tables and 20 integrity triggers:
 * 1. AssetInspection (Header & Workflow state machine)
 * 2. AssetInspectionItem (Physical inventory observations, condition breakdown & reconciliation)
 * 3. AssetInspectionFinding (Audit discrepancies & coordinator decisions)
 * 4. AssetInspectionFindingResponse (President responses & explanations)
 * 5. AssetInspectionEvidence (Photographic & document attachments)
 * 6. AssetInspectionActionLog (Immutable audit trail & state transitions)
 * 7. AssetInspectionEmailOutbox (Guaranteed notification delivery)
 *
 * Usage:
 *   php database/migrate_divisional_asset_inspection.php
 */

require_once __DIR__ . '/../app/core/config.php';

try {
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    echo "Connected to database: " . DB_NAME . "\n";

    // =========================================================================
    // 0. Verify Prerequisite Tables
    // =========================================================================
    $requiredTables = [
        'Club',
        'Division',
        'User',
        'AssetCatalogItem',
        'AssetStock',
        'ClubAsset',
        'Notification',
        'AuditLog',
    ];

    $checkStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?"
    );

    foreach ($requiredTables as $table) {
        $checkStmt->execute([$table]);
        if ((int) $checkStmt->fetchColumn() === 0) {
            throw new RuntimeException("Prerequisite table `{$table}` does not exist. Run initial migrations first.");
        }
    }
    echo "All prerequisite tables verified.\n\n";

    // =========================================================================
    // 1. Table: AssetInspection
    // =========================================================================
    echo "Creating table `AssetInspection`... ";
    $pdo->exec("CREATE TABLE IF NOT EXISTS `AssetInspection` (
        `inspection_id` INT AUTO_INCREMENT PRIMARY KEY,
        `inspection_reference` VARCHAR(50) NOT NULL UNIQUE,
        `club_id` INT NOT NULL,
        `division_id` INT NOT NULL,
        `treasurer_id` INT NOT NULL,
        `coordinator_id` INT NULL,
        `president_id` INT NULL,
        `inspection_date` DATE NOT NULL,
        `status` ENUM(
            'Draft',
            'UnderPresidentReview',
            'PresidentResponded',
            'UnderCoordinatorReview',
            'ClarificationRequested',
            'PresidentClarified',
            'Approved',
            'ReinspectionRequested',
            'Escalated',
            'Cancelled'
        ) NOT NULL DEFAULT 'Draft',
        `original_inspection_id` INT NULL,
        `reinspection_reason` TEXT NULL,
        `acknowledgement_type` ENUM('None','FindingResponse','ZeroDiscrepancyConfirmation') NOT NULL DEFAULT 'None',
        `acknowledgement_by` INT NULL,
        `acknowledged_at` DATETIME NULL,
        `submitted_at` DATETIME NULL,
        `sources_snapshotted_at` DATETIME NULL,
        `decided_at` DATETIME NULL,
        `coordinator_notes` TEXT NULL,
        `active_club_id` INT GENERATED ALWAYS AS (
            CASE
                WHEN `status` IN ('Cancelled','Approved','ReinspectionRequested') THEN NULL
                ELSE `club_id`
            END
        ) STORED,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

        CONSTRAINT `fk_ai_club` FOREIGN KEY (`club_id`) REFERENCES `Club` (`club_id`) ON DELETE RESTRICT,
        CONSTRAINT `fk_ai_division` FOREIGN KEY (`division_id`) REFERENCES `Division` (`division_id`) ON DELETE RESTRICT,
        CONSTRAINT `fk_ai_treasurer` FOREIGN KEY (`treasurer_id`) REFERENCES `User` (`user_id`) ON DELETE RESTRICT,
        CONSTRAINT `fk_ai_coordinator` FOREIGN KEY (`coordinator_id`) REFERENCES `User` (`user_id`) ON DELETE RESTRICT,
        CONSTRAINT `fk_ai_president` FOREIGN KEY (`president_id`) REFERENCES `User` (`user_id`) ON DELETE RESTRICT,
        CONSTRAINT `fk_ai_original_inspection` FOREIGN KEY (`original_inspection_id`) REFERENCES `AssetInspection` (`inspection_id`) ON DELETE RESTRICT,
        CONSTRAINT `fk_ai_acknowledgement_by` FOREIGN KEY (`acknowledgement_by`) REFERENCES `User` (`user_id`) ON DELETE RESTRICT,

        UNIQUE KEY `uk_ai_single_active_per_club` (`active_club_id`),
        INDEX `idx_ai_club_status` (`club_id`, `status`),
        INDEX `idx_ai_division_status` (`division_id`, `status`),
        INDEX `idx_ai_treasurer` (`treasurer_id`),
        INDEX `idx_ai_coordinator` (`coordinator_id`),
        INDEX `idx_ai_president` (`president_id`),
        INDEX `idx_ai_original_inspection` (`original_inspection_id`),

        CONSTRAINT `chk_ai_reinspection_link` CHECK (
            (`original_inspection_id` IS NULL AND `reinspection_reason` IS NULL) OR
            (`original_inspection_id` IS NOT NULL)
        ),
        CONSTRAINT `chk_ai_acknowledgement` CHECK (
            (`acknowledgement_type` = 'None' AND `acknowledgement_by` IS NULL AND `acknowledged_at` IS NULL) OR
            (`acknowledgement_type` != 'None' AND `acknowledgement_by` IS NOT NULL AND `acknowledged_at` IS NOT NULL)
        ),
        CONSTRAINT `chk_ai_status_timestamps` CHECK (
            (`status` IN ('Draft', 'Cancelled') AND `submitted_at` IS NULL) OR
            (`status` NOT IN ('Draft', 'Cancelled') AND `submitted_at` IS NOT NULL)
        )
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "OK\n";

    // =========================================================================
    // 2. Table: AssetInspectionItem
    // Registration-source details are copied into snapshot columns so later
    // changes to ClubAsset cannot rewrite the inspection's historical record.
    // =========================================================================
    echo "Creating table `AssetInspectionItem`... ";
    $pdo->exec("CREATE TABLE IF NOT EXISTS `AssetInspectionItem` (
        `inspection_item_id` INT AUTO_INCREMENT PRIMARY KEY,
        `inspection_id` INT NOT NULL,
        `source_type` ENUM('CatalogStock','RegistrationAsset','Discovered') NOT NULL,
        `catalog_item_id` INT NULL,
        `registration_asset_id` INT NULL,
        `registration_asset_name_snapshot` VARCHAR(200) NULL,
        `registration_asset_condition_snapshot` ENUM('Excellent','Good','Fair','Poor') NULL,
        `registration_asset_photo_path_snapshot` VARCHAR(500) NULL,
        `custom_item_name` VARCHAR(200) NULL,
        `book_quantity` INT NOT NULL DEFAULT 0,
        `physical_quantity` INT NOT NULL DEFAULT 0,
        `qty_excellent` INT NOT NULL DEFAULT 0,
        `qty_good` INT NOT NULL DEFAULT 0,
        `qty_fair` INT NOT NULL DEFAULT 0,
        `qty_poor` INT NOT NULL DEFAULT 0,
        `storage_location` VARCHAR(150) NOT NULL,
        `custodian_name` VARCHAR(100) NULL,
        `reconciliation_status` ENUM('None','ProposedByTreasurer','ApprovedByCoordinator','RejectedByCoordinator') NOT NULL DEFAULT 'None',
        `reconciled_with_item_id` INT NULL,
        `proposed_absorbed_quantity` INT NOT NULL DEFAULT 0,
        `approved_absorbed_quantity` INT NOT NULL DEFAULT 0,
        `treasurer_notes` TEXT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

        CONSTRAINT `fk_aii_inspection` FOREIGN KEY (`inspection_id`) REFERENCES `AssetInspection` (`inspection_id`) ON DELETE CASCADE,
        CONSTRAINT `fk_aii_catalog` FOREIGN KEY (`catalog_item_id`) REFERENCES `AssetCatalogItem` (`catalog_item_id`) ON DELETE RESTRICT,
        CONSTRAINT `fk_aii_reg_asset` FOREIGN KEY (`registration_asset_id`) REFERENCES `ClubAsset` (`asset_id`) ON DELETE RESTRICT,
        CONSTRAINT `fk_aii_reconciled_with` FOREIGN KEY (`reconciled_with_item_id`) REFERENCES `AssetInspectionItem` (`inspection_item_id`) ON DELETE RESTRICT,

        UNIQUE KEY `uk_aii_inspection_catalog` (`inspection_id`, `catalog_item_id`),
        UNIQUE KEY `uk_aii_inspection_reg_asset` (`inspection_id`, `registration_asset_id`),
        INDEX `idx_aii_inspection_source` (`inspection_id`, `source_type`),
        INDEX `idx_aii_reconciled_with` (`reconciled_with_item_id`),

        CONSTRAINT `chk_aii_non_negative_qty` CHECK (
            `book_quantity` >= 0 AND
            `physical_quantity` >= 0 AND
            `qty_excellent` >= 0 AND
            `qty_good` >= 0 AND
            `qty_fair` >= 0 AND
            `qty_poor` >= 0 AND
            `proposed_absorbed_quantity` >= 0 AND
            `approved_absorbed_quantity` >= 0
        ),
        CONSTRAINT `chk_aii_condition_qty_sum` CHECK (
            `physical_quantity` = (`qty_excellent` + `qty_good` + `qty_fair` + `qty_poor`)
        ),
        CONSTRAINT `chk_aii_source_discriminator` CHECK (
            (`source_type` = 'CatalogStock' AND `catalog_item_id` IS NOT NULL AND `registration_asset_id` IS NULL AND `registration_asset_name_snapshot` IS NULL AND `registration_asset_condition_snapshot` IS NULL AND `registration_asset_photo_path_snapshot` IS NULL AND `custom_item_name` IS NULL) OR
            (`source_type` = 'RegistrationAsset' AND `catalog_item_id` IS NULL AND `registration_asset_id` IS NOT NULL AND `registration_asset_name_snapshot` IS NOT NULL AND `custom_item_name` IS NULL) OR
            (`source_type` = 'Discovered' AND `catalog_item_id` IS NULL AND `registration_asset_id` IS NULL AND `registration_asset_name_snapshot` IS NULL AND `registration_asset_condition_snapshot` IS NULL AND `registration_asset_photo_path_snapshot` IS NULL AND `custom_item_name` IS NOT NULL AND `book_quantity` = 0)
        ),
        CONSTRAINT `chk_aii_reconciliation_source_rules` CHECK (
            (`reconciliation_status` = 'None' AND `reconciled_with_item_id` IS NULL AND `proposed_absorbed_quantity` = 0 AND `approved_absorbed_quantity` = 0) OR
            (
                `source_type` IN ('RegistrationAsset','Discovered') AND
                `reconciliation_status` IN ('ProposedByTreasurer','ApprovedByCoordinator','RejectedByCoordinator') AND
                `reconciled_with_item_id` IS NOT NULL AND
                `proposed_absorbed_quantity` > 0 AND
                (
                    (`reconciliation_status` = 'ProposedByTreasurer' AND `approved_absorbed_quantity` = 0) OR
                    (`reconciliation_status` = 'ApprovedByCoordinator' AND `approved_absorbed_quantity` = `proposed_absorbed_quantity`) OR
                    (`reconciliation_status` = 'RejectedByCoordinator' AND `approved_absorbed_quantity` = 0)
                )
            )
        )
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "OK\n";

    // =========================================================================
    // 3. Table: AssetInspectionFinding
    //
    // Idempotency Architecture Contract:
    // Finding generation must NOT use `ON DUPLICATE KEY UPDATE updated_at = updated_at`.
    // Instead, callers must query existing findings under the active inspection transaction.
    // An existing finding with matching (inspection_item_id, discrepancy_type) must be left
    // completely unchanged, preserving its original creation state and immutability.
    // Any unexpected collision or parameter drift must be detected and reported explicitly.
    // =========================================================================
    echo "Creating table `AssetInspectionFinding`... ";
    $pdo->exec("CREATE TABLE IF NOT EXISTS `AssetInspectionFinding` (
        `finding_id` INT AUTO_INCREMENT PRIMARY KEY,
        `inspection_id` INT NOT NULL,
        `inspection_item_id` INT NOT NULL,
        `discrepancy_type` ENUM(
            'QuantityShortage',
            'QuantitySurplus',
            'DamagedCondition',
            'PoorCondition',
            'MissingRegistrationAsset',
            'DiscoveredUnregistered'
        ) NOT NULL,
        `severity` ENUM('Low','Medium','High','Critical') NOT NULL,
        `system_notes` TEXT NULL,
        `coordinator_decision` ENUM('Pending','AcceptExplanation','RequireReinspection','EscalateToBoard','Dismissed') NOT NULL DEFAULT 'Pending',
        `coordinator_decision_notes` TEXT NULL,
        `coordinator_decision_at` DATETIME NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

        CONSTRAINT `fk_aif_inspection` FOREIGN KEY (`inspection_id`) REFERENCES `AssetInspection` (`inspection_id`) ON DELETE CASCADE,
        CONSTRAINT `fk_aif_item` FOREIGN KEY (`inspection_item_id`) REFERENCES `AssetInspectionItem` (`inspection_item_id`) ON DELETE CASCADE,

        UNIQUE KEY `uk_aif_item_discrepancy` (`inspection_item_id`, `discrepancy_type`),
        INDEX `idx_aif_inspection` (`inspection_id`),
        INDEX `idx_aif_decision` (`coordinator_decision`),

        CONSTRAINT `chk_aif_coordinator_decision_meta` CHECK (
            (`coordinator_decision` = 'Pending' AND `coordinator_decision_at` IS NULL) OR
            (`coordinator_decision` != 'Pending' AND `coordinator_decision_at` IS NOT NULL)
        )
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "OK\n";

    // =========================================================================
    // 4. Table: AssetInspectionFindingResponse
    // =========================================================================
    echo "Creating table `AssetInspectionFindingResponse`... ";
    $pdo->exec("CREATE TABLE IF NOT EXISTS `AssetInspectionFindingResponse` (
        `response_id` INT AUTO_INCREMENT PRIMARY KEY,
        `finding_id` INT NOT NULL,
        `inspection_id` INT NOT NULL,
        `president_id` INT NOT NULL,
        `response_round` INT NOT NULL DEFAULT 1,
        `explanation` TEXT NOT NULL,
        `is_clarification` BOOLEAN NOT NULL DEFAULT FALSE,
        `clarification_requested_by` INT NULL,
        `clarification_prompt` TEXT NULL,
        `submitted_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

        CONSTRAINT `fk_aifr_finding` FOREIGN KEY (`finding_id`) REFERENCES `AssetInspectionFinding` (`finding_id`) ON DELETE CASCADE,
        CONSTRAINT `fk_aifr_inspection` FOREIGN KEY (`inspection_id`) REFERENCES `AssetInspection` (`inspection_id`) ON DELETE CASCADE,
        CONSTRAINT `fk_aifr_president` FOREIGN KEY (`president_id`) REFERENCES `User` (`user_id`) ON DELETE RESTRICT,
        CONSTRAINT `fk_aifr_clarification_by` FOREIGN KEY (`clarification_requested_by`) REFERENCES `User` (`user_id`) ON DELETE RESTRICT,

        UNIQUE KEY `uk_aifr_finding_round` (`finding_id`, `response_round`),
        INDEX `idx_aifr_inspection` (`inspection_id`),
        INDEX `idx_aifr_president` (`president_id`),

        CONSTRAINT `chk_aifr_clarification_meta` CHECK (
            (`is_clarification` = 0 AND `clarification_requested_by` IS NULL AND `clarification_prompt` IS NULL) OR
            (`is_clarification` = 1 AND `clarification_requested_by` IS NOT NULL AND `clarification_prompt` IS NOT NULL)
        ),
        CONSTRAINT `chk_aifr_response_round_positive` CHECK (
            `response_round` >= 1
        )
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "OK\n";

    // =========================================================================
    // 5. Table: AssetInspectionEvidence
    // =========================================================================
    echo "Creating table `AssetInspectionEvidence`... ";
    $pdo->exec("CREATE TABLE IF NOT EXISTS `AssetInspectionEvidence` (
        `evidence_id` INT AUTO_INCREMENT PRIMARY KEY,
        `inspection_id` INT NOT NULL,
        `inspection_item_id` INT NULL,
        `finding_id` INT NULL,
        `response_id` INT NULL,
        `uploader_id` INT NOT NULL,
        `uploader_role` ENUM('DivisionalTreasurer','ClubPresident','DivisionalCoordinator') NOT NULL,
        `file_path` VARCHAR(500) NOT NULL,
        `file_name` VARCHAR(255) NOT NULL,
        `file_type` VARCHAR(100) NOT NULL,
        `file_size_bytes` INT NOT NULL,
        `sha256_hash` CHAR(64) NOT NULL,
        `caption` VARCHAR(255) NULL,
        `uploaded_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

        CONSTRAINT `fk_aie_inspection` FOREIGN KEY (`inspection_id`) REFERENCES `AssetInspection` (`inspection_id`) ON DELETE CASCADE,
        CONSTRAINT `fk_aie_item` FOREIGN KEY (`inspection_item_id`) REFERENCES `AssetInspectionItem` (`inspection_item_id`) ON DELETE CASCADE,
        CONSTRAINT `fk_aie_finding` FOREIGN KEY (`finding_id`) REFERENCES `AssetInspectionFinding` (`finding_id`) ON DELETE CASCADE,
        CONSTRAINT `fk_aie_response` FOREIGN KEY (`response_id`) REFERENCES `AssetInspectionFindingResponse` (`response_id`) ON DELETE CASCADE,
        CONSTRAINT `fk_aie_uploader` FOREIGN KEY (`uploader_id`) REFERENCES `User` (`user_id`) ON DELETE RESTRICT,

        INDEX `idx_aie_inspection` (`inspection_id`),
        INDEX `idx_aie_item` (`inspection_item_id`),
        INDEX `idx_aie_finding` (`finding_id`),
        INDEX `idx_aie_response` (`response_id`),
        INDEX `idx_aie_uploader` (`uploader_id`),

        CONSTRAINT `chk_aie_file_size_positive` CHECK (
            `file_size_bytes` > 0
        ),
        CONSTRAINT `chk_aie_attachment_arity` CHECK (
            (`inspection_item_id` IS NULL AND `finding_id` IS NULL AND `response_id` IS NULL) OR
            (`inspection_item_id` IS NOT NULL AND `finding_id` IS NULL AND `response_id` IS NULL) OR
            (`inspection_item_id` IS NULL AND `finding_id` IS NOT NULL AND `response_id` IS NULL) OR
            (`inspection_item_id` IS NULL AND `finding_id` IS NOT NULL AND `response_id` IS NOT NULL)
        )
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "OK\n";

    // =========================================================================
    // 6. Table: AssetInspectionActionLog
    // =========================================================================
    echo "Creating table `AssetInspectionActionLog`... ";
    $pdo->exec("CREATE TABLE IF NOT EXISTS `AssetInspectionActionLog` (
        `log_id` INT AUTO_INCREMENT PRIMARY KEY,
        `inspection_id` INT NOT NULL,
        `actor_id` INT NOT NULL,
        `actor_role` ENUM('DivisionalTreasurer','ClubPresident','DivisionalCoordinator','System') NOT NULL,
        `action_type` VARCHAR(60) NOT NULL,
        `from_status` VARCHAR(50) NULL,
        `to_status` VARCHAR(50) NULL,
        `sequence_number` INT NOT NULL,
        `details` JSON NULL,
        `ip_address` VARCHAR(45) NULL,
        `user_agent` VARCHAR(255) NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

        CONSTRAINT `fk_aial_inspection` FOREIGN KEY (`inspection_id`) REFERENCES `AssetInspection` (`inspection_id`) ON DELETE CASCADE,
        CONSTRAINT `fk_aial_actor` FOREIGN KEY (`actor_id`) REFERENCES `User` (`user_id`) ON DELETE RESTRICT,

        UNIQUE KEY `uk_aial_inspection_sequence` (`inspection_id`, `sequence_number`),
        INDEX `idx_aial_inspection` (`inspection_id`),
        INDEX `idx_aial_actor` (`actor_id`),
        INDEX `idx_aial_action_type` (`action_type`),

        CONSTRAINT `chk_aial_sequence_positive` CHECK (
            `sequence_number` >= 1
        )
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "OK\n";

    // =========================================================================
    // 7. Table: AssetInspectionEmailOutbox
    // =========================================================================
    echo "Creating table `AssetInspectionEmailOutbox`... ";
    $pdo->exec("CREATE TABLE IF NOT EXISTS `AssetInspectionEmailOutbox` (
        `outbox_id` INT AUTO_INCREMENT PRIMARY KEY,
        `inspection_id` INT NOT NULL,
        `recipient_email` VARCHAR(150) NOT NULL,
        `recipient_user_id` INT NULL,
        `email_subject` VARCHAR(255) NOT NULL,
        `email_body_html` MEDIUMTEXT NOT NULL,
        `dispatch_status` ENUM('Pending','Sending','Sent','Failed') NOT NULL DEFAULT 'Pending',
        `lease_token` CHAR(36) NULL,
        `lease_expires_at` DATETIME NULL,
        `attempts` INT NOT NULL DEFAULT 0,
        `max_attempts` INT NOT NULL DEFAULT 3,
        `last_error` TEXT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `sent_at` DATETIME NULL,

        CONSTRAINT `fk_aieo_inspection` FOREIGN KEY (`inspection_id`) REFERENCES `AssetInspection` (`inspection_id`) ON DELETE RESTRICT,
        CONSTRAINT `fk_aieo_recipient` FOREIGN KEY (`recipient_user_id`) REFERENCES `User` (`user_id`) ON DELETE RESTRICT,

        INDEX `idx_aieo_dispatch` (`dispatch_status`, `lease_expires_at`, `attempts`),
        INDEX `idx_aieo_inspection` (`inspection_id`),

        CONSTRAINT `chk_aieo_attempts_positive` CHECK (
            `attempts` >= 0 AND `max_attempts` > 0
        ),
        CONSTRAINT `chk_aieo_lease_consistency` CHECK (
            (`dispatch_status` = 'Sending' AND `lease_token` IS NOT NULL AND `lease_expires_at` IS NOT NULL) OR
            (`dispatch_status` != 'Sending')
        ),
        CONSTRAINT `chk_aieo_sent_timestamp` CHECK (
            (`dispatch_status` = 'Sent' AND `sent_at` IS NOT NULL) OR
            (`dispatch_status` != 'Sent')
        )
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "OK\n\n";

    // =========================================================================
    // 8. Triggers (20 Triggers for Immutability, Cross-Table Integrity & State Gating)
    // =========================================================================
    echo "Deploying integrity triggers...\n";

    // Trigger 1: Division cross-check on AssetInspection INSERT
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_ai_verify_club_division_insert`");
    $pdo->exec("CREATE TRIGGER `trg_ai_verify_club_division_insert`
    BEFORE INSERT ON `AssetInspection`
    FOR EACH ROW
    BEGIN
        DECLARE v_club_div INT;
        SELECT `division_id` INTO v_club_div FROM `Club` WHERE `club_id` = NEW.`club_id`;
        IF v_club_div IS NULL OR v_club_div <> NEW.`division_id` THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Integrity violation: Target club does not belong to the specified division.';
        END IF;
    END");
    echo " - trg_ai_verify_club_division_insert created.\n";

    // Trigger 2: Division cross-check on AssetInspection UPDATE
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_ai_verify_club_division_update`");
    $pdo->exec("CREATE TRIGGER `trg_ai_verify_club_division_update`
    BEFORE UPDATE ON `AssetInspection`
    FOR EACH ROW
    BEGIN
        DECLARE v_club_div INT;
        IF (NEW.`club_id` <> OLD.`club_id` OR NEW.`division_id` <> OLD.`division_id`) THEN
            SELECT `division_id` INTO v_club_div FROM `Club` WHERE `club_id` = NEW.`club_id`;
            IF v_club_div IS NULL OR v_club_div <> NEW.`division_id` THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Integrity violation: Target club does not belong to the specified division.';
            END IF;
        END IF;

        -- Snapshot completion is a one-way transition: NULL -> timestamp.
        IF NOT (NEW.`sources_snapshotted_at` <=> OLD.`sources_snapshotted_at`) THEN
            IF OLD.`sources_snapshotted_at` IS NOT NULL
               OR NEW.`sources_snapshotted_at` IS NULL
               OR NEW.`status` <> 'Draft' THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Integrity violation: Source snapshot completion can only be recorded once while Draft.';
            END IF;
        END IF;

        -- Submission requires a completed source snapshot; cancellation is allowed.
        IF OLD.`status` = 'Draft'
           AND NEW.`status` NOT IN ('Draft', 'Cancelled')
           AND NEW.`sources_snapshotted_at` IS NULL THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Workflow violation: Complete the source inventory snapshot before submission.';
        END IF;
    END");
    echo " - trg_ai_verify_club_division_update created.\n";

    // Trigger 3: Prevent item insertion after inspection has been submitted
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_aii_prevent_insert_after_submit`");
    $pdo->exec("CREATE TRIGGER `trg_aii_prevent_insert_after_submit`
    BEFORE INSERT ON `AssetInspectionItem`
    FOR EACH ROW
    BEGIN
        DECLARE v_status VARCHAR(50);
        DECLARE v_snapshot_at DATETIME;
        SELECT `status`, `sources_snapshotted_at` INTO v_status, v_snapshot_at
        FROM `AssetInspection` WHERE `inspection_id` = NEW.`inspection_id`;
        IF v_status <> 'Draft'
           OR (v_snapshot_at IS NOT NULL AND NEW.`source_type` <> 'Discovered') THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Immutability violation: Source snapshot rows are closed after snapshot completion; only Treasurer-discovered items may be added while Draft.';
        END IF;
    END");
    echo " - trg_aii_prevent_insert_after_submit created.\n";

    // Trigger 4: Protect Treasurer observations after submission
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_aii_prevent_update_after_submit`");
    $pdo->exec("CREATE TRIGGER `trg_aii_prevent_update_after_submit`
    BEFORE UPDATE ON `AssetInspectionItem`
    FOR EACH ROW
    BEGIN
        DECLARE v_status VARCHAR(50);
        IF NEW.`inspection_id` <> OLD.`inspection_id` THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Immutability violation: An inspection item cannot be moved to another inspection.';
        END IF;
        SELECT `status` INTO v_status FROM `AssetInspection` WHERE `inspection_id` = OLD.`inspection_id`;
        IF v_status <> 'Draft' THEN
            IF (NEW.`source_type` <> OLD.`source_type`
                OR (NEW.`catalog_item_id` <=> OLD.`catalog_item_id`) = 0
                OR (NEW.`registration_asset_id` <=> OLD.`registration_asset_id`) = 0
                OR (NEW.`registration_asset_name_snapshot` <=> OLD.`registration_asset_name_snapshot`) = 0
                OR (NEW.`registration_asset_condition_snapshot` <=> OLD.`registration_asset_condition_snapshot`) = 0
                OR (NEW.`registration_asset_photo_path_snapshot` <=> OLD.`registration_asset_photo_path_snapshot`) = 0
                OR (NEW.`custom_item_name` <=> OLD.`custom_item_name`) = 0
                OR NEW.`book_quantity` <> OLD.`book_quantity`
                OR NEW.`physical_quantity` <> OLD.`physical_quantity`
                OR NEW.`qty_excellent` <> OLD.`qty_excellent`
                OR NEW.`qty_good` <> OLD.`qty_good`
                OR NEW.`qty_fair` <> OLD.`qty_fair`
                OR NEW.`qty_poor` <> OLD.`qty_poor`
                OR NEW.`storage_location` <> OLD.`storage_location`
                OR (NEW.`custodian_name` <=> OLD.`custodian_name`) = 0
                OR (NEW.`treasurer_notes` <=> OLD.`treasurer_notes`) = 0
                OR NEW.`proposed_absorbed_quantity` <> OLD.`proposed_absorbed_quantity`
                OR (NEW.`reconciled_with_item_id` <=> OLD.`reconciled_with_item_id`) = 0) THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Immutability violation: Original inspection item observations cannot be modified after submission.';
            END IF;
        END IF;
    END");
    echo " - trg_aii_prevent_update_after_submit created.\n";

    // Trigger 5: Prevent item deletion after inspection submission
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_aii_prevent_delete_after_submit`");
    $pdo->exec("CREATE TRIGGER `trg_aii_prevent_delete_after_submit`
    BEFORE DELETE ON `AssetInspectionItem`
    FOR EACH ROW
    BEGIN
        DECLARE v_status VARCHAR(50);
        SELECT `status` INTO v_status FROM `AssetInspection` WHERE `inspection_id` = OLD.`inspection_id`;
        IF v_status <> 'Draft' THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Immutability violation: Cannot delete inspection items from an inspection that has already been submitted.';
        END IF;
    END");
    echo " - trg_aii_prevent_delete_after_submit created.\n";

    // Trigger 6: Cross-table verification and aggregate limits for reconciliation target on INSERT
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_aii_verify_reconciliation_target_insert`");
    $pdo->exec("CREATE TRIGGER `trg_aii_verify_reconciliation_target_insert`
    BEFORE INSERT ON `AssetInspectionItem`
    FOR EACH ROW
    BEGIN
        DECLARE v_target_insp INT;
        DECLARE v_target_source VARCHAR(30);
        DECLARE v_target_book INT;
        DECLARE v_target_phys INT;
        DECLARE v_total_absorbed INT;

        IF NEW.`reconciled_with_item_id` IS NOT NULL THEN
            SELECT `inspection_id`, `source_type`, `book_quantity`, `physical_quantity`
              INTO v_target_insp, v_target_source, v_target_book, v_target_phys
            FROM `AssetInspectionItem`
            WHERE `inspection_item_id` = NEW.`reconciled_with_item_id`;

            IF v_target_insp IS NULL OR v_target_insp <> NEW.`inspection_id` THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Integrity violation: Reconciliation target must belong to the same inspection.';
            END IF;

            IF v_target_source <> 'CatalogStock' THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Integrity violation: Reconciliation target must be a CatalogStock item.';
            END IF;

            IF NEW.`reconciliation_status` = 'ApprovedByCoordinator' THEN
                SELECT COALESCE(SUM(`approved_absorbed_quantity`), 0) INTO v_total_absorbed
                FROM `AssetInspectionItem`
                WHERE `reconciled_with_item_id` = NEW.`reconciled_with_item_id`
                  AND `reconciliation_status` = 'ApprovedByCoordinator';

                IF (v_total_absorbed + NEW.`approved_absorbed_quantity`) > GREATEST(0, v_target_book - v_target_phys) THEN
                    SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'Integrity violation: Total approved absorbed quantity cannot exceed catalog item shortage.';
                END IF;
            END IF;
        END IF;
    END");
    echo " - trg_aii_verify_reconciliation_target_insert created.\n";

    // Trigger 7: Cross-table verification and aggregate limits for reconciliation target on UPDATE
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_aii_verify_reconciliation_target_update`");
    $pdo->exec("CREATE TRIGGER `trg_aii_verify_reconciliation_target_update`
    BEFORE UPDATE ON `AssetInspectionItem`
    FOR EACH ROW
    BEGIN
        DECLARE v_target_insp INT;
        DECLARE v_target_source VARCHAR(30);
        DECLARE v_target_book INT;
        DECLARE v_target_phys INT;
        DECLARE v_total_absorbed INT;

        IF NEW.`reconciled_with_item_id` IS NOT NULL THEN
            IF NEW.`reconciled_with_item_id` = NEW.`inspection_item_id` THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Integrity violation: Item cannot reconcile with itself.';
            END IF;

            SELECT `inspection_id`, `source_type`, `book_quantity`, `physical_quantity`
              INTO v_target_insp, v_target_source, v_target_book, v_target_phys
            FROM `AssetInspectionItem`
            WHERE `inspection_item_id` = NEW.`reconciled_with_item_id`;

            IF v_target_insp IS NULL OR v_target_insp <> NEW.`inspection_id` THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Integrity violation: Reconciliation target must belong to the same inspection.';
            END IF;

            IF v_target_source <> 'CatalogStock' THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Integrity violation: Reconciliation target must be a CatalogStock item.';
            END IF;

            IF NEW.`reconciliation_status` = 'ApprovedByCoordinator' THEN
                SELECT COALESCE(SUM(`approved_absorbed_quantity`), 0) INTO v_total_absorbed
                FROM `AssetInspectionItem`
                WHERE `reconciled_with_item_id` = NEW.`reconciled_with_item_id`
                  AND `inspection_item_id` <> NEW.`inspection_item_id`
                  AND `reconciliation_status` = 'ApprovedByCoordinator';

                IF (v_total_absorbed + NEW.`approved_absorbed_quantity`) > GREATEST(0, v_target_book - v_target_phys) THEN
                    SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'Integrity violation: Total approved absorbed quantity cannot exceed catalog item shortage.';
                END IF;
            END IF;
        END IF;
    END");
    echo " - trg_aii_verify_reconciliation_target_update created.\n";

    // Trigger 8: Protect original finding details
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_aif_protect_original_finding`");
    $pdo->exec("CREATE TRIGGER `trg_aif_protect_original_finding`
    BEFORE UPDATE ON `AssetInspectionFinding`
    FOR EACH ROW
    BEGIN
        IF (NEW.`discrepancy_type` <> OLD.`discrepancy_type`
            OR NEW.`severity` <> OLD.`severity`
            OR (NEW.`system_notes` <=> OLD.`system_notes`) = 0
            OR NEW.`inspection_id` <> OLD.`inspection_id`
            OR NEW.`inspection_item_id` <> OLD.`inspection_item_id`) THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Immutability violation: Original finding details and discrepancy classifications cannot be modified.';
        END IF;
    END");
    echo " - trg_aif_protect_original_finding created.\n";

    // Trigger 9: Prevent deletion of findings after submission
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_aif_prevent_delete_finding`");
    $pdo->exec("CREATE TRIGGER `trg_aif_prevent_delete_finding`
    BEFORE DELETE ON `AssetInspectionFinding`
    FOR EACH ROW
    BEGIN
        DECLARE v_status VARCHAR(50);
        SELECT `status` INTO v_status FROM `AssetInspection` WHERE `inspection_id` = OLD.`inspection_id`;
        IF v_status <> 'Draft' THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Immutability violation: Inspection findings cannot be deleted after inspection submission.';
        END IF;
    END");
    echo " - trg_aif_prevent_delete_finding created.\n";

    // Trigger 10: Prevent finding generation / insertion after inspection submission
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_aif_prevent_insert_after_submit`");
    $pdo->exec("CREATE TRIGGER `trg_aif_prevent_insert_after_submit`
    BEFORE INSERT ON `AssetInspectionFinding`
    FOR EACH ROW
    BEGIN
        DECLARE v_status VARCHAR(50);
        SELECT `status` INTO v_status FROM `AssetInspection` WHERE `inspection_id` = NEW.`inspection_id`;
        IF v_status <> 'Draft' THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Immutability violation: Cannot insert findings into an inspection that has already been submitted.';
        END IF;
    END");
    echo " - trg_aif_prevent_insert_after_submit created.\n";

    // Trigger 11: Cross-table verification for findings (item must belong to same inspection)
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_aif_verify_item_inspection_insert`");
    $pdo->exec("CREATE TRIGGER `trg_aif_verify_item_inspection_insert`
    BEFORE INSERT ON `AssetInspectionFinding`
    FOR EACH ROW
    BEGIN
        DECLARE v_item_insp INT;
        SELECT `inspection_id` INTO v_item_insp
        FROM `AssetInspectionItem`
        WHERE `inspection_item_id` = NEW.`inspection_item_id`;

        IF v_item_insp IS NULL OR v_item_insp <> NEW.`inspection_id` THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Integrity violation: Finding inspection_item_id must belong to the same inspection.';
        END IF;
    END");
    echo " - trg_aif_verify_item_inspection_insert created.\n";

    // Trigger 12: Enforce append-only on President responses (no updates)
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_aifr_prevent_response_update`");
    $pdo->exec("CREATE TRIGGER `trg_aifr_prevent_response_update`
    BEFORE UPDATE ON `AssetInspectionFindingResponse`
    FOR EACH ROW
    BEGIN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Immutability violation: President finding responses are append-only and cannot be modified.';
    END");
    echo " - trg_aifr_prevent_response_update created.\n";

    // Trigger 13: Enforce append-only on President responses (no deletes)
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_aifr_prevent_response_delete`");
    $pdo->exec("CREATE TRIGGER `trg_aifr_prevent_response_delete`
    BEFORE DELETE ON `AssetInspectionFindingResponse`
    FOR EACH ROW
    BEGIN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Immutability violation: President finding responses cannot be deleted.';
    END");
    echo " - trg_aifr_prevent_response_delete created.\n";

    // Trigger 14: Cross-table verification for responses (finding must belong to same inspection)
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_aifr_verify_finding_inspection_insert`");
    $pdo->exec("CREATE TRIGGER `trg_aifr_verify_finding_inspection_insert`
    BEFORE INSERT ON `AssetInspectionFindingResponse`
    FOR EACH ROW
    BEGIN
        DECLARE v_finding_insp INT;
        SELECT `inspection_id` INTO v_finding_insp
        FROM `AssetInspectionFinding`
        WHERE `finding_id` = NEW.`finding_id`;

        IF v_finding_insp IS NULL OR v_finding_insp <> NEW.`inspection_id` THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Integrity violation: Response finding_id must belong to the same inspection.';
        END IF;
    END");
    echo " - trg_aifr_verify_finding_inspection_insert created.\n";

    // Trigger 15: Evidence record immutability (no updates)
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_aie_protect_evidence_update`");
    $pdo->exec("CREATE TRIGGER `trg_aie_protect_evidence_update`
    BEFORE UPDATE ON `AssetInspectionEvidence`
    FOR EACH ROW
    BEGIN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Immutability violation: Evidence records are immutable and cannot be modified.';
    END");
    echo " - trg_aie_protect_evidence_update created.\n";

    // Trigger 16: Prevent evidence deletion after submission
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_aie_prevent_evidence_delete`");
    $pdo->exec("CREATE TRIGGER `trg_aie_prevent_evidence_delete`
    BEFORE DELETE ON `AssetInspectionEvidence`
    FOR EACH ROW
    BEGIN
        DECLARE v_status VARCHAR(50);
        SELECT `status` INTO v_status FROM `AssetInspection` WHERE `inspection_id` = OLD.`inspection_id`;
        IF v_status <> 'Draft' THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Immutability violation: Evidence cannot be deleted once an inspection has been submitted.';
        END IF;
    END");
    echo " - trg_aie_prevent_evidence_delete created.\n";

    // Trigger 17: Cross-table verification for evidence attachments
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_aie_verify_attachment_inspection_insert`");
    $pdo->exec("CREATE TRIGGER `trg_aie_verify_attachment_inspection_insert`
    BEFORE INSERT ON `AssetInspectionEvidence`
    FOR EACH ROW
    BEGIN
        DECLARE v_item_insp INT;
        DECLARE v_finding_insp INT;
        DECLARE v_resp_insp INT;
        DECLARE v_resp_finding INT;

        IF NEW.`inspection_item_id` IS NOT NULL THEN
            SELECT `inspection_id` INTO v_item_insp
            FROM `AssetInspectionItem`
            WHERE `inspection_item_id` = NEW.`inspection_item_id`;

            IF v_item_insp IS NULL OR v_item_insp <> NEW.`inspection_id` THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Integrity violation: Evidence inspection_item_id must belong to the same inspection.';
            END IF;
        END IF;

        IF NEW.`finding_id` IS NOT NULL THEN
            SELECT `inspection_id` INTO v_finding_insp
            FROM `AssetInspectionFinding`
            WHERE `finding_id` = NEW.`finding_id`;

            IF v_finding_insp IS NULL OR v_finding_insp <> NEW.`inspection_id` THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Integrity violation: Evidence finding_id must belong to the same inspection.';
            END IF;
        END IF;

        IF NEW.`response_id` IS NOT NULL THEN
            SELECT `inspection_id`, `finding_id` INTO v_resp_insp, v_resp_finding
            FROM `AssetInspectionFindingResponse`
            WHERE `response_id` = NEW.`response_id`;

            IF v_resp_insp IS NULL OR v_resp_insp <> NEW.`inspection_id` THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Integrity violation: Evidence response_id must belong to the same inspection.';
            END IF;

            IF NEW.`finding_id` IS NULL OR v_resp_finding <> NEW.`finding_id` THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Integrity violation: Evidence response_id must belong to the specified finding_id.';
            END IF;
        END IF;
    END");
    echo " - trg_aie_verify_attachment_inspection_insert created.\n";

    // Trigger 18: Action log immutability (no updates)
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_aial_prevent_log_update`");
    $pdo->exec("CREATE TRIGGER `trg_aial_prevent_log_update`
    BEFORE UPDATE ON `AssetInspectionActionLog`
    FOR EACH ROW
    BEGIN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Immutability violation: Action audit logs cannot be modified.';
    END");
    echo " - trg_aial_prevent_log_update created.\n";

    // Trigger 19: Action log immutability (no deletes)
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_aial_prevent_log_delete`");
    $pdo->exec("CREATE TRIGGER `trg_aial_prevent_log_delete`
    BEFORE DELETE ON `AssetInspectionActionLog`
    FOR EACH ROW
    BEGIN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Immutability violation: Action audit logs cannot be deleted.';
    END");
    echo " - trg_aial_prevent_log_delete created.\n";

    // Trigger 20: Inspection headers are permanent roots of the audit history.
    // This prevents parent deletion from cascading around child-table delete triggers.
    $pdo->exec("DROP TRIGGER IF EXISTS `trg_ai_prevent_inspection_delete`");
    $pdo->exec("CREATE TRIGGER `trg_ai_prevent_inspection_delete`
    BEFORE DELETE ON `AssetInspection`
    FOR EACH ROW
    BEGIN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Immutability violation: Inspection records and their audit history cannot be deleted.';
    END");
    echo " - trg_ai_prevent_inspection_delete created.\n\n";

    echo "=== Divisional Physical Asset Inspection Migration Completed Successfully ===\n";

} catch (Throwable $e) {
    echo "\n[ERROR] Migration failed: " . $e->getMessage() . "\n";
    echo "File: " . $e->getFile() . " on line " . $e->getLine() . "\n";
    exit(1);
}
