<?php

/**
 * AssetInspectionItemModel
 *
 * Captures the source inventory as an inspection-specific snapshot.
 *
 * Important: this model only READS AssetStock, ClubAsset and ClubAssetAcquisition. It never changes
 * operational inventory or registration records.
 */
class AssetInspectionItemModel extends Model
{
    /**
     * Copy the club's current operational and registration assets into a Draft
     * inspection. The caller owns the transaction so this snapshot can be
     * committed atomically with the inspection workflow.
     *
     * @return array{catalog_items:int,registration_assets:int,acquired_assets:int,total_items:int}
     */
    public function snapshotSources(PDO $pdo, int $inspectionId): array
    {
        $this->requireActiveTransaction($pdo);

        // Lock and validate the parent first. Draft-only insertion is also
        // enforced by the database trigger, not just this application check.
        $inspectionStmt = $pdo->prepare(
            "SELECT ai.`inspection_id`, ai.`status`, ai.`club_id`,
                    ai.`sources_snapshotted_at`, c.`source_application_id`
             FROM `AssetInspection` ai
             INNER JOIN `Club` c ON c.`club_id` = ai.`club_id`
             WHERE ai.`inspection_id` = :inspection_id
             FOR UPDATE"
        );
        $inspectionStmt->execute([':inspection_id' => $inspectionId]);
        $inspection = $inspectionStmt->fetch(PDO::FETCH_ASSOC);

        if (!$inspection) {
            throw new RuntimeException('The requested inspection does not exist.');
        }
        if ($inspection['status'] !== 'Draft') {
            throw new RuntimeException('Inventory can only be snapshotted while the inspection is in Draft.');
        }

        // The completion marker also protects the valid zero-source-items case.
        if ($inspection['sources_snapshotted_at'] !== null) {
            throw new RuntimeException('The source inventory snapshot has already been completed.');
        }

        // Retain a defensive check for partial or legacy data.
        $existingStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM `AssetInspectionItem`
             WHERE `inspection_id` = :inspection_id"
        );
        $existingStmt->execute([':inspection_id' => $inspectionId]);
        if ((int) $existingStmt->fetchColumn() > 0) {
            throw new RuntimeException('This inspection already contains items; refusing to create a duplicate snapshot.');
        }

        $clubId = (int) $inspection['club_id'];

        // Use the same source and quantity semantics as ClubAssetModel:
        // AssetStock.quantity is the recorded club inventory quantity.
        $stockStmt = $pdo->prepare(
            "SELECT s.`catalog_item_id`, s.`quantity`, s.`stock_id`, s.`inspection_revision`
             FROM `AssetStock` s
             WHERE s.`owner_level` = 'Club'
               AND s.`owner_id` = :club_id
             ORDER BY s.`catalog_item_id`
             FOR UPDATE"
        );
        $stockStmt->execute([':club_id' => $clubId]);
        $stockRows = $stockStmt->fetchAll(PDO::FETCH_ASSOC);

        $insertCatalog = $pdo->prepare(
            "INSERT INTO `AssetInspectionItem` (
                `inspection_id`, `source_type`, `catalog_item_id`,
                `book_quantity`, `physical_quantity`,
                `qty_excellent`, `qty_good`, `qty_fair`, `qty_poor`,
                `storage_location`, `snapshot_stock_id`, `snapshot_stock_revision`
             ) VALUES (
                :inspection_id, 'CatalogStock', :catalog_item_id,
                :book_quantity, 0, 0, 0, 0, 0, '', :stock_id, :stock_revision
             )"
        );

        foreach ($stockRows as $stock) {
            $quantity = (int) $stock['quantity'];
            if ($quantity < 0) {
                throw new RuntimeException('A club inventory row contains a negative quantity.');
            }

            $insertCatalog->execute([
                ':inspection_id'  => $inspectionId,
                ':catalog_item_id' => (int) $stock['catalog_item_id'],
                ':book_quantity'   => $quantity,
                ':stock_id' => (int) $stock['stock_id'],
                ':stock_revision' => $stock['inspection_revision'],
            ]);
        }

        $registrationRows = [];
        if ($inspection['source_application_id'] !== null) {
            // Registration assets are historical free-text records. Preserve
            // their original details instead of mapping them to the catalogue.
            $registrationStmt = $pdo->prepare(
                "SELECT `asset_id`, `asset_name`, `quantity`, `condition`, `photo_path`
                 FROM `ClubAsset`
                 WHERE `application_id` = :application_id
                 ORDER BY `asset_id`
                 FOR UPDATE"
            );
            $registrationStmt->execute([
                ':application_id' => (int) $inspection['source_application_id'],
            ]);
            $registrationRows = $registrationStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $insertRegistration = $pdo->prepare(
            "INSERT INTO `AssetInspectionItem` (
                `inspection_id`, `source_type`, `registration_asset_id`,
                `registration_asset_name_snapshot`,
                `registration_asset_condition_snapshot`,
                `registration_asset_photo_path_snapshot`,
                `book_quantity`, `physical_quantity`,
                `qty_excellent`, `qty_good`, `qty_fair`, `qty_poor`,
                `storage_location`
             ) VALUES (
                :inspection_id, 'RegistrationAsset', :registration_asset_id,
                :asset_name, :asset_condition, :photo_path,
                :book_quantity, 0, 0, 0, 0, 0, ''
             )"
        );

        foreach ($registrationRows as $asset) {
            $quantity = (int) $asset['quantity'];
            if ($quantity < 0) {
                throw new RuntimeException('A registration asset contains a negative quantity.');
            }

            $insertRegistration->execute([
                ':inspection_id'        => $inspectionId,
                ':registration_asset_id' => (int) $asset['asset_id'],
                ':asset_name'            => $asset['asset_name'],
                ':asset_condition'       => $asset['condition'],
                ':photo_path'            => $asset['photo_path'],
                ':book_quantity'         => $quantity,
            ]);
        }

        // Non-catalogue acquisitions are independent official records. Catalogue
        // acquisitions already appear through AssetStock; never snapshot them twice.
        $acquiredStmt = $pdo->prepare("SELECT acquisition_id, asset_name, quantity FROM ClubAssetAcquisition WHERE club_id=? AND catalog_item_id IS NULL ORDER BY acquisition_id FOR UPDATE");
        $acquiredStmt->execute([$clubId]); $acquiredRows = $acquiredStmt->fetchAll(PDO::FETCH_ASSOC);
        $insertAcquired = $pdo->prepare("INSERT INTO AssetInspectionItem (inspection_id,source_type,acquisition_id,custom_item_name,book_quantity,physical_quantity,qty_excellent,qty_good,qty_fair,qty_poor,storage_location) VALUES (?,'AcquiredAsset',?,?,?,0,0,0,0,0,'')");
        foreach ($acquiredRows as $asset) {
            if ((int)$asset['quantity'] < 1) throw new RuntimeException('Invalid acquired inventory quantity.');
            $insertAcquired->execute([$inspectionId,$asset['acquisition_id'],$asset['asset_name'],$asset['quantity']]);
        }

        // Mark completion only after every source row has been copied. The
        // caller-owned transaction makes the inserts and marker atomic.
        $completeStmt = $pdo->prepare(
            "UPDATE `AssetInspection`
             SET `sources_snapshotted_at` = CURRENT_TIMESTAMP
             WHERE `inspection_id` = :inspection_id
               AND `status` = 'Draft'
               AND `sources_snapshotted_at` IS NULL"
        );
        $completeStmt->execute([':inspection_id' => $inspectionId]);
        if ($completeStmt->rowCount() !== 1) {
            throw new RuntimeException('Could not mark the source inventory snapshot as completed.');
        }

        $catalogCount = count($stockRows);
        $registrationCount = count($registrationRows);

        return [
            'catalog_items'       => $catalogCount,
            'registration_assets' => $registrationCount,
            'acquired_assets'     => count($acquiredRows),
            'total_items'         => $catalogCount + $registrationCount + count($acquiredRows),
        ];
    }

    /**
     * Retrieve inspection items with their source metadata.
     *
     * Registration snapshot fields are returned from AssetInspectionItem,
     * never re-read from ClubAsset, so historical details remain stable.
     * Catalogue labels are currently joined live from AssetCatalogItem.
     */
    public function getItemsByInspection(int $inspectionId): array
    {
        $sql = "
            SELECT
                i.*,
                c.`category` AS catalog_category,
                c.`item_name` AS catalog_item_name,
                c.`sku` AS catalog_sku,
                c.`unit` AS catalog_unit
            FROM `AssetInspectionItem` i
            LEFT JOIN `AssetCatalogItem` c
                ON c.`catalog_item_id` = i.`catalog_item_id`
            WHERE i.`inspection_id` = :inspection_id
            ORDER BY i.`source_type`, i.`inspection_item_id`
        ";

        $stmt = $this->query($sql, [':inspection_id' => $inspectionId]);
        return $stmt->fetchAll(PDO::FETCH_OBJ);
    }

    private function requireActiveTransaction(PDO $pdo): void
    {
        if (!$pdo->inTransaction()) {
            throw new LogicException('Asset inspection item operations must run inside the caller-owned transaction.');
        }
    }
}
