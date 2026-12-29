<?php

/** Registration-review queries used only by the Divisional Coordinator. */
class DivisionalRegistrationReviewModel extends Model {
    public function assetsForApplication(int $applicationId, int $divisionId): array {
        return $this->resultSet(
            "SELECT ca.asset_id, ca.application_id, ca.asset_name, ca.quantity, ca.`condition`, ca.photo_path
             FROM ClubAsset ca
             INNER JOIN ClubApplication a ON a.application_id = ca.application_id
             WHERE ca.application_id = ? AND a.proposed_division_id = ?
             ORDER BY ca.asset_id",
            [$applicationId, $divisionId]
        );
    }

    /** Must be called inside a transaction; competing decisions wait for the row lock. */
    public function lockPending(int $applicationId, int $divisionId) {
        return $this->single(
            "SELECT a.*, CONCAT(u.first_name, ' ', u.last_name) AS proposer_name, u.email AS proposer_email
             FROM ClubApplication a
             INNER JOIN User u ON u.user_id = a.proposer_user_id
             WHERE a.application_id = ? AND a.proposed_division_id = ? AND a.status = 'Pending'
             FOR UPDATE",
            [$applicationId, $divisionId]
        );
    }
}
