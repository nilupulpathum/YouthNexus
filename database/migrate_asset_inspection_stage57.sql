-- Stage 5.7: add the zonal reviewer to the audit-role domain; retain old enum order.
-- Run once after backup on the Stage 5.6 test database. No data rewriting statements.
ALTER TABLE AssetInspectionActionLog
  MODIFY actor_role ENUM('DivisionalTreasurer','ClubPresident','DivisionalCoordinator','System','ZonalCoordinator') NOT NULL;

DELIMITER $$
CREATE TRIGGER trg_aial_stage57_zonal_review_insert
BEFORE INSERT ON AssetInspectionActionLog FOR EACH ROW
BEGIN
    IF NEW.actor_role = 'ZonalCoordinator' OR NEW.action_type = 'ZonalEscalationReviewed' THEN
        IF NEW.actor_role <> 'ZonalCoordinator' OR NEW.action_type <> 'ZonalEscalationReviewed'
          OR NOT (NEW.from_status <=> 'Escalated') OR NOT (NEW.to_status <=> 'Escalated')
          OR NOT EXISTS (SELECT 1 FROM AssetInspection ai JOIN Division d ON d.division_id=ai.division_id
                         JOIN User u ON u.zonal_id=d.zonal_id WHERE ai.inspection_id=NEW.inspection_id
                         AND ai.status='Escalated' AND u.user_id=NEW.actor_id AND u.status='Active' AND u.role='ZonalCoordinator')
          OR COALESCE(JSON_UNQUOTE(JSON_EXTRACT(NEW.details,'$.outcome')), '') NOT IN ('approve','reinspection')
          OR CHAR_LENGTH(TRIM(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(NEW.details,'$.notes')), ''))) NOT BETWEEN 10 AND 4000 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid zonal escalation review';
        END IF;
    END IF;
END$$
DELIMITER ;

-- Defence in depth for direct status writes, in addition to application locks.
DELIMITER $$
CREATE TRIGGER trg_ai_stage57_escalation_close
BEFORE UPDATE ON AssetInspection FOR EACH ROW
BEGIN
    IF OLD.status = 'Escalated' AND NEW.status IN ('Approved','ReinspectionRequested') THEN
        IF NOT EXISTS (
            SELECT 1 FROM AssetInspectionActionLog l
            WHERE l.inspection_id=OLD.inspection_id AND l.actor_role='ZonalCoordinator'
              AND l.action_type='ZonalEscalationReviewed' AND l.from_status='Escalated' AND l.to_status='Escalated'
              AND JSON_UNQUOTE(JSON_EXTRACT(l.details,'$.outcome'))=IF(NEW.status='Approved','approve','reinspection')
              AND NOT EXISTS (SELECT 1 FROM AssetInspectionActionLog later WHERE later.inspection_id=l.inspection_id AND later.sequence_number>l.sequence_number)
        ) OR EXISTS (SELECT 1 FROM AssetInspectionFinding f WHERE f.inspection_id=OLD.inspection_id
                     AND (f.coordinator_decision='Pending' OR (NEW.status='Approved' AND f.coordinator_decision='RequireReinspection')))
          OR EXISTS (SELECT 1 FROM AssetInspectionItem i WHERE i.inspection_id=OLD.inspection_id AND i.reconciliation_status='ProposedByTreasurer') THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Current matching zonal review and complete decisions required';
        END IF;
    END IF;
END$$
DELIMITER ;
