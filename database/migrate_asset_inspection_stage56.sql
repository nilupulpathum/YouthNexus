-- Stage 5.6. Run ONCE against the explicitly selected database after backup.
-- MariaDB DDL auto-commits; stop on any error. No data backfill or stock changes.
CREATE TABLE clubassetacquisition (
    acquisition_id INT NOT NULL AUTO_INCREMENT,
    club_id INT NOT NULL,
    inspection_item_id INT NOT NULL,
    corrective_action_id INT NOT NULL,
    evidence_id INT NOT NULL,
    verified_by INT NOT NULL,
    acquisition_reference VARCHAR(80) NOT NULL,
    asset_name VARCHAR(200) NOT NULL,
    quantity INT NOT NULL,
    catalog_item_id INT NULL,
    stock_id INT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (acquisition_id),
    UNIQUE KEY uq_caa_item (inspection_item_id),
    UNIQUE KEY uq_caa_action (corrective_action_id),
    UNIQUE KEY uq_caa_reference (club_id, acquisition_reference),
    UNIQUE KEY uq_caa_name (club_id, asset_name),
    KEY idx_caa_club_catalog (club_id, catalog_item_id),
    CONSTRAINT fk_caa_club FOREIGN KEY (club_id) REFERENCES club(club_id),
    CONSTRAINT fk_caa_item FOREIGN KEY (inspection_item_id) REFERENCES assetinspectionitem(inspection_item_id),
    CONSTRAINT fk_caa_action FOREIGN KEY (corrective_action_id) REFERENCES assetinspectioncorrectiveaction(corrective_action_id),
    CONSTRAINT fk_caa_evidence FOREIGN KEY (evidence_id) REFERENCES assetinspectionevidence(evidence_id),
    CONSTRAINT fk_caa_actor FOREIGN KEY (verified_by) REFERENCES user(user_id),
    CONSTRAINT fk_caa_catalog FOREIGN KEY (catalog_item_id) REFERENCES assetcatalogitem(catalog_item_id),
    -- stock_id is the historical identity, deliberately not a FK to live stock.
    CONSTRAINT chk_caa_quantity CHECK (quantity > 0),
    CONSTRAINT chk_caa_stock CHECK ((catalog_item_id IS NULL AND stock_id IS NULL) OR (catalog_item_id IS NOT NULL AND stock_id IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE assetinspectionitem
    MODIFY source_type ENUM('CatalogStock','RegistrationAsset','Discovered','AcquiredAsset') NOT NULL,
    ADD COLUMN acquisition_id INT NULL,
    ADD UNIQUE KEY uq_aii_acquisition (inspection_id, acquisition_id),
    ADD CONSTRAINT fk_aii_acquisition FOREIGN KEY (acquisition_id) REFERENCES clubassetacquisition(acquisition_id);

DELIMITER $$
CREATE TRIGGER trg_caa_stage56_insert BEFORE INSERT ON clubassetacquisition FOR EACH ROW
BEGIN
    DECLARE v_valid INT DEFAULT 0;
    SELECT COUNT(*) INTO v_valid FROM assetinspectioncorrectiveaction a
        JOIN assetinspectionfinding f ON f.finding_id=a.finding_id AND f.inspection_id=a.inspection_id
        JOIN assetinspectionitem i ON i.inspection_item_id=f.inspection_item_id AND i.inspection_id=a.inspection_id
        JOIN assetinspection ai ON ai.inspection_id=a.inspection_id
        JOIN assetinspectionevidence e ON e.evidence_id=NEW.evidence_id AND e.inspection_id=ai.inspection_id AND e.finding_id=f.finding_id
        WHERE a.corrective_action_id=NEW.corrective_action_id AND a.action_type='RegisterAsset' AND a.status='Completed'
          AND ai.status='Approved' AND ai.club_id=NEW.club_id AND ai.coordinator_id=NEW.verified_by AND a.verified_by=NEW.verified_by
          AND f.coordinator_decision='AcceptExplanation' AND f.discrepancy_type='DiscoveredUnregistered'
          AND i.inspection_item_id=NEW.inspection_item_id AND i.source_type='Discovered' AND i.verification_status='Verified'
          AND i.book_quantity=0 AND i.physical_quantity=NEW.quantity AND i.reconciliation_status='None'
          AND i.approved_absorbed_quantity=0 AND i.proposed_absorbed_quantity=0 AND i.reconciled_with_item_id IS NULL
          AND i.verification_issues IN ('','UnrecordedDonation')
          AND e.uploader_role='ClubPresident' AND e.uploader_id=ai.president_id AND e.response_id IS NULL AND e.inspection_item_id IS NULL;
    IF v_valid <> 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Acquisition requires verified discovered asset and completed authorized action'; END IF;
    IF NEW.catalog_item_id IS NOT NULL THEN
        SELECT COUNT(*) INTO v_valid FROM assetstock s WHERE s.stock_id=NEW.stock_id AND s.owner_level='Club' AND s.owner_id=NEW.club_id AND s.catalog_item_id=NEW.catalog_item_id AND s.quantity=NEW.quantity AND s.allocated_quantity=0;
        IF v_valid <> 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Acquisition stock identity or quantity mismatch'; END IF;
    END IF;
END$$
CREATE TRIGGER trg_caa_stage56_update BEFORE UPDATE ON clubassetacquisition FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Acquisition registration history is immutable'; END$$
CREATE TRIGGER trg_caa_stage56_delete BEFORE DELETE ON clubassetacquisition FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Acquisition registration history cannot be deleted'; END$$
CREATE TRIGGER trg_aii_stage56_acquisition_insert BEFORE INSERT ON assetinspectionitem FOR EACH ROW
BEGIN
    DECLARE v_valid INT DEFAULT 0;
    IF NEW.source_type='AcquiredAsset' THEN
        SELECT COUNT(*) INTO v_valid FROM clubassetacquisition a JOIN assetinspection i ON i.club_id=a.club_id
          WHERE a.acquisition_id=NEW.acquisition_id AND i.inspection_id=NEW.inspection_id AND a.catalog_item_id IS NULL
            AND NEW.catalog_item_id IS NULL AND NEW.registration_asset_id IS NULL
            AND BINARY NEW.custom_item_name=BINARY a.asset_name AND NEW.book_quantity=a.quantity;
        IF v_valid <> 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid acquired-asset snapshot source'; END IF;
    ELSEIF NEW.acquisition_id IS NOT NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Only acquired-asset snapshots may reference an acquisition';
    END IF;
END$$
CREATE TRIGGER trg_aii_stage56_acquisition_update BEFORE UPDATE ON assetinspectionitem FOR EACH ROW
BEGIN
    IF NOT (NEW.acquisition_id <=> OLD.acquisition_id) OR ((NEW.source_type='AcquiredAsset' OR OLD.source_type='AcquiredAsset') AND (NEW.source_type<>OLD.source_type OR NEW.inspection_id<>OLD.inspection_id OR NOT (BINARY NEW.custom_item_name <=> BINARY OLD.custom_item_name) OR NEW.book_quantity<>OLD.book_quantity OR NOT (NEW.catalog_item_id <=> OLD.catalog_item_id) OR NOT (NEW.registration_asset_id <=> OLD.registration_asset_id))) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Acquired asset snapshot identity cannot be changed';
    END IF;
END$$
DELIMITER ;
