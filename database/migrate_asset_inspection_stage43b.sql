-- Stage 4.3b: additive MariaDB 10.4+ safeguards for Asset Inspection.
-- Select the intended database before running. Back up and test on a clone first.
-- DDL auto-commits; stop on error. No historical rows are rewritten or deleted.
-- Requires the original inspection migration and Stage 3.2 schema.
-- Before executing, check for duplicate non-rejected actions:
-- SELECT finding_id, COUNT(*) FROM assetinspectioncorrectiveaction
-- WHERE status <> 'Rejected' GROUP BY finding_id HAVING COUNT(*) > 1;
-- If any rows are returned, stop and investigate; do not delete history.

-- NULL permits multiple rejected proposals but only one non-rejected action per finding.
ALTER TABLE assetinspectioncorrectiveaction
    ADD COLUMN IF NOT EXISTS active_finding_id INT GENERATED ALWAYS AS
        (CASE WHEN status = 'Rejected' THEN NULL ELSE finding_id END) STORED;
CREATE UNIQUE INDEX IF NOT EXISTS uq_aica_active_finding
    ON assetinspectioncorrectiveaction (active_finding_id);

DELIMITER $$

-- The source snapshot is sealed when its parent receives sources_snapshotted_at.
-- Observations and reconciliation fields intentionally remain editable under existing rules.
CREATE TRIGGER IF NOT EXISTS trg_aii_stage43b_snapshot_update
BEFORE UPDATE ON assetinspectionitem FOR EACH ROW
BEGIN
    DECLARE v_sealed DATETIME;
    SELECT sources_snapshotted_at INTO v_sealed
      FROM assetinspection WHERE inspection_id = OLD.inspection_id;
    IF v_sealed IS NOT NULL AND (
        NEW.source_type <> OLD.source_type
        OR NOT (NEW.catalog_item_id <=> OLD.catalog_item_id)
        OR NOT (NEW.registration_asset_id <=> OLD.registration_asset_id)
        OR NOT (BINARY NEW.registration_asset_name_snapshot <=> BINARY OLD.registration_asset_name_snapshot)
        OR NOT (NEW.registration_asset_condition_snapshot <=> OLD.registration_asset_condition_snapshot)
        OR NOT (BINARY NEW.registration_asset_photo_path_snapshot <=> BINARY OLD.registration_asset_photo_path_snapshot)
        OR NOT (BINARY NEW.custom_item_name <=> BINARY OLD.custom_item_name)
        OR NEW.book_quantity <> OLD.book_quantity
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sealed inspection source details cannot be changed';
    END IF;
END$$

-- The application never deletes snapshot items, including discovered assets.
-- This also prevents cascading deletion of item-linked evidence from a sealed draft.
CREATE TRIGGER IF NOT EXISTS trg_aii_stage43b_snapshot_delete
BEFORE DELETE ON assetinspectionitem FOR EACH ROW
BEGIN
    DECLARE v_sealed DATETIME;
    SELECT sources_snapshotted_at INTO v_sealed
      FROM assetinspection WHERE inspection_id = OLD.inspection_id;
    IF v_sealed IS NOT NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sealed inspection items cannot be deleted';
    END IF;
END$$

-- Mirror AssetInspectionModel::TRANSITIONS, including the escalation outcome path.
-- Same-status updates (acknowledgement, snapshot completion) remain permitted.
CREATE TRIGGER IF NOT EXISTS trg_ai_stage43b_transition
BEFORE UPDATE ON assetinspection FOR EACH ROW
BEGIN
    IF NEW.status <> OLD.status AND NOT (
        (OLD.status = 'Draft' AND NEW.status IN ('UnderPresidentReview','Cancelled'))
        OR (OLD.status = 'UnderPresidentReview' AND NEW.status = 'PresidentResponded')
        OR (OLD.status IN ('PresidentResponded','PresidentClarified') AND NEW.status = 'UnderCoordinatorReview')
        OR (OLD.status = 'UnderCoordinatorReview' AND NEW.status IN ('ClarificationRequested','Approved','ReinspectionRequested','Escalated'))
        OR (OLD.status = 'ClarificationRequested' AND NEW.status = 'PresidentClarified')
        OR (OLD.status = 'Escalated' AND NEW.status IN ('Approved','ReinspectionRequested'))
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid inspection status transition';
    END IF;
    IF NEW.inspection_id <> OLD.inspection_id
        OR NOT (BINARY NEW.inspection_reference <=> BINARY OLD.inspection_reference)
        OR NEW.club_id <> OLD.club_id OR NEW.division_id <> OLD.division_id
        OR NEW.treasurer_id <> OLD.treasurer_id
        OR NOT (NEW.president_id <=> OLD.president_id)
        OR NOT (NEW.coordinator_id <=> OLD.coordinator_id)
        OR NEW.inspection_date <> OLD.inspection_date
        OR NOT (NEW.original_inspection_id <=> OLD.original_inspection_id)
        OR NOT (BINARY NEW.reinspection_reason <=> BINARY OLD.reinspection_reason) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Inspection identity and assignments cannot be changed';
    END IF;
END$$

-- Separate foreign keys do not guarantee that a finding belongs to this inspection.
CREATE TRIGGER IF NOT EXISTS trg_aica_stage43b_insert
BEFORE INSERT ON assetinspectioncorrectiveaction FOR EACH ROW
BEGIN
    DECLARE v_valid INT DEFAULT 0;
    SELECT COUNT(*) INTO v_valid
      FROM assetinspectionfinding f JOIN assetinspection i ON i.inspection_id = f.inspection_id
      WHERE f.finding_id = NEW.finding_id AND i.inspection_id = NEW.inspection_id
        AND i.status = 'Approved' AND f.coordinator_decision = 'AcceptExplanation'
        AND i.treasurer_id = NEW.proposed_by;
    IF v_valid <> 1 OR NEW.status <> 'Proposed' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Corrective action requires an approved inspection and accepted finding';
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS trg_aica_stage43b_update
BEFORE UPDATE ON assetinspectioncorrectiveaction FOR EACH ROW
BEGIN
    IF OLD.status IN ('Completed','Rejected') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Final corrective action cannot be modified';
    END IF;
    IF NEW.corrective_action_id <> OLD.corrective_action_id
        OR NEW.inspection_id <> OLD.inspection_id OR NEW.finding_id <> OLD.finding_id
        OR NEW.action_type <> OLD.action_type OR NEW.proposed_by <> OLD.proposed_by
        OR NOT (BINARY NEW.proposal_notes <=> BINARY OLD.proposal_notes) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Corrective action proposal identity cannot be changed';
    END IF;
    -- Stock adjustment writes quantity metadata while Proposed, then completes it.
    IF NEW.status <> OLD.status AND NOT (
        (OLD.status = 'Proposed' AND NEW.status = 'Rejected')
        OR (OLD.status = 'Proposed' AND OLD.action_type <> 'AdjustCatalogStock' AND NEW.status = 'Authorized')
        OR (OLD.status = 'Proposed' AND OLD.action_type = 'AdjustCatalogStock' AND NEW.status = 'Completed')
        OR (OLD.status = 'Authorized' AND NEW.status = 'Reported')
        OR (OLD.status = 'Reported' AND NEW.status IN ('Authorized','Completed'))
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid corrective action status transition';
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS trg_aica_stage43b_delete
BEFORE DELETE ON assetinspectioncorrectiveaction FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Corrective action history cannot be deleted';
END$$

DELIMITER ;
