<?php

/**
 * Zonal treasurer workspace (D12): asset inventory, zone ledger and
 * division void decisions, all scoped to the treasurer's zone.
 */
class ZoneTreasuryModel extends Model {

    public function getDivisions(int $zonalId): array {
        return $this->resultSet(
            "SELECT division_id, division_name FROM Division
             WHERE zonal_id = ? ORDER BY division_name",
            [$zonalId]
        );
    }

    // ------------------------------------------------------------------
    // ASSETS (owner_level = 'Zonal')
    // ------------------------------------------------------------------

    public function getCatalog(): array {
        return $this->resultSet(
            "SELECT catalog_item_id, category, item_name, sku, unit
             FROM AssetCatalogItem ORDER BY category, item_name"
        );
    }

    public function getInventory(int $zonalId): array {
        return $this->resultSet(
            "SELECT s.stock_id, s.catalog_item_id, s.quantity, s.updated_at,
                    c.category, c.item_name, c.sku, c.unit, c.zonal_required_threshold
             FROM AssetStock s
             INNER JOIN AssetCatalogItem c ON c.catalog_item_id = s.catalog_item_id
             WHERE s.owner_level = 'Zonal' AND s.owner_id = ?
             ORDER BY c.category, c.item_name",
            [$zonalId]
        );
    }

    public function getAssetSummary(int $zonalId): array {
        $stock = $this->single(
            "SELECT COALESCE(SUM(quantity), 0) AS total_units, COUNT(*) AS item_types
             FROM AssetStock WHERE owner_level = 'Zonal' AND owner_id = ? AND quantity > 0",
            [$zonalId]
        );
        return [
            'units' => (int) ($stock->total_units ?? 0),
            'items' => (int) ($stock->item_types ?? 0),
        ];
    }

    /**
     * National dispatches addressed to this zone, pending first.
     */
    public function getIncomingTransfers(int $zonalId, int $limit = 100): array {
        return $this->resultSet(
            "SELECT t.transfer_id, t.catalog_item_id, t.from_owner_level, t.quantity,
                    t.transfer_date, t.status, t.notes, t.decided_by, t.decided_at,
                    t.decision_note, t.created_at,
                    c.category, c.item_name, c.sku, c.unit,
                    CONCAT_WS(' ', u.first_name, u.last_name) AS transferred_by_name,
                    CONCAT_WS(' ', du.first_name, du.last_name) AS decided_by_name
             FROM AssetTransfer t
             INNER JOIN AssetCatalogItem c ON c.catalog_item_id = t.catalog_item_id
             LEFT JOIN User u ON u.user_id = t.transferred_by
             LEFT JOIN User du ON du.user_id = t.decided_by
             WHERE t.from_owner_level = 'National'
               AND t.to_owner_level = 'Zonal'
               AND t.to_owner_id = ?
             ORDER BY (t.status = 'Pending') DESC, t.created_at DESC, t.transfer_id DESC
             LIMIT ?",
            [$zonalId, (int) $limit]
        );
    }

    /**
     * Accept or reject an incoming national dispatch.
     *
     * Acceptance credits the zonal inventory; rejection returns the already
     * deducted quantity to the national warehouse.
     */
    public function decideIncomingTransfer(int $zonalId, int $transferId, int $userId, string $decision, string $remarks): void {
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new InvalidArgumentException('Invalid decision.');
        }
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $this->assertActiveZoneOfficer($pdo, $zonalId, $userId);
            $stmt = $pdo->prepare(
                "SELECT t.*, c.item_name, c.sku, c.unit
                 FROM AssetTransfer t
                 INNER JOIN AssetCatalogItem c ON c.catalog_item_id = t.catalog_item_id
                 WHERE t.transfer_id = ?
                   AND t.from_owner_level = 'National'
                   AND t.to_owner_level = 'Zonal'
                   AND t.to_owner_id = ?
                   AND t.status = 'Pending'
                 FOR UPDATE"
            );
            $stmt->execute([$transferId, $zonalId]);
            $transfer = $stmt->fetch();
            if (!$transfer) {
                throw new RuntimeException('This transfer is no longer pending.');
            }

            if ($decision === 'approve') {
                $this->creditZonalStock($pdo, (int) $transfer->catalog_item_id, $zonalId, (int) $transfer->quantity);
                $newStatus = 'Completed';
                $auditType = 'AssetDispatchAccepted';
            } else {
                $this->restoreNationalStock($pdo, (int) $transfer->catalog_item_id, (int) $transfer->quantity);
                $newStatus = 'Rejected';
                $auditType = 'AssetDispatchRejected';
            }

            $update = $pdo->prepare(
                "UPDATE AssetTransfer
                 SET status = ?, decided_by = ?, decided_at = NOW(), decision_note = ?
                 WHERE transfer_id = ? AND status = 'Pending'"
            );
            $update->execute([$newStatus, $userId, $remarks !== '' ? $remarks : null, $transferId]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('This transfer is no longer pending.');
            }

            $this->writeAudit(
                $pdo,
                $userId,
                $auditType,
                'AssetTransfer',
                $transferId,
                sprintf(
                    '%s dispatch TRF-%04d of %d %s of %s.%s',
                    $decision === 'approve' ? 'Accepted' : 'Rejected',
                    $transferId,
                    (int) $transfer->quantity,
                    $transfer->unit,
                    $transfer->item_name,
                    $remarks !== '' ? ' Note: ' . $remarks : ''
                )
            );

            $admins = $pdo->prepare("SELECT user_id FROM User WHERE role = 'NYSCAdministrator' AND status = 'Active'");
            $admins->execute();
            $notify = $pdo->prepare(
                "INSERT INTO Notification (recipient_id, type, message, related_entity_type, related_entity_id, read_status)
                 VALUES (?, ?, ?, 'AssetTransfer', ?, 0)"
            );
            $notificationType = $decision === 'approve' ? 'AssetTransferCompleted' : 'AssetTransferRejected';
            $message = sprintf(
                'Zone %d %s dispatch TRF-%04d of %d %s of %s.',
                $zonalId,
                $decision === 'approve' ? 'accepted' : 'rejected',
                $transferId,
                (int) $transfer->quantity,
                $transfer->unit,
                $transfer->item_name
            );
            foreach ($admins->fetchAll(PDO::FETCH_COLUMN) as $recipientId) {
                $notify->execute([$recipientId, $notificationType, $message, $transferId]);
            }

            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Raise an asset request from this zone to the national warehouse.
     */
    public function requestFromNational(int $zonalId, int $catalogItemId, int $quantity, int $userId, string $reason): void {
        $quantity = (int) $quantity;
        $reason = trim($reason);
        if ($quantity < 1 || $reason === '') {
            throw new InvalidArgumentException('Select an asset, quantity, and reason.');
        }
        $zone = $this->single("SELECT zonal_id, zonal_name FROM Zone WHERE zonal_id = ?", [$zonalId]);
        if (!$zone) {
            throw new RuntimeException('The zone could not be found.');
        }
        $item = $this->single("SELECT catalog_item_id, item_name FROM AssetCatalogItem WHERE catalog_item_id = ?", [$catalogItemId]);
        if (!$item) {
            throw new RuntimeException('The selected catalog item was not found.');
        }
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $this->assertActiveZoneOfficer($pdo, $zonalId, $userId);
            $insert = $pdo->prepare(
                "INSERT INTO AssetRequest
                    (catalog_item_id, requester_level, requester_id, requested_to_level,
                     requested_to_id, scope_direction, quantity, reason, requested_by)
                 VALUES (?, 'Zonal', ?, 'National', 0, 'ZonalToNational', ?, ?, ?)"
            );
            $insert->execute([$catalogItemId, $zonalId, $quantity, $reason, $userId]);
            $requestId = (int) $pdo->lastInsertId();

            $admins = $pdo->prepare("SELECT user_id FROM User WHERE role = 'NYSCAdministrator' AND status = 'Active'");
            $admins->execute();
            $notify = $pdo->prepare(
                "INSERT INTO Notification (recipient_id, type, message, related_entity_type, related_entity_id, read_status)
                 VALUES (?, 'AssetRequest', ?, 'AssetRequest', ?, 0)"
            );
            foreach ($admins->fetchAll(PDO::FETCH_COLUMN) as $recipientId) {
                $notify->execute([
                    $recipientId,
                    sprintf('%s requested %d unit(s) of %s from the national warehouse.', $zone->zonal_name, $quantity, $item->item_name),
                    $requestId,
                ]);
            }

            $this->writeAudit(
                $pdo,
                $userId,
                'ZoneAssetRequested',
                'AssetRequest',
                $requestId,
                sprintf('Requested %d unit(s) of %s from the national warehouse.', $quantity, $item->item_name)
            );

            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Reject a pending division asset request with mandatory remarks.
     * No stock moves; the division sees the decision on its request row.
     */
    public function rejectDivisionRequest(int $zonalId, int $requestId, int $userId, string $remarks): void {
        $remarks = trim($remarks);
        $length = function_exists('mb_strlen') ? mb_strlen($remarks) : strlen($remarks);
        if ($requestId < 1) throw new InvalidArgumentException('Select a pending request.');
        if ($remarks === '' || $length > 1000) throw new InvalidArgumentException('Provide rejection remarks of 1000 characters or fewer.');
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $this->assertActiveZoneOfficer($pdo, $zonalId, $userId);
            $request = $this->single(
                "SELECT asset_request_id FROM AssetRequest
                 WHERE asset_request_id = ? AND scope_direction = 'DivisionToZonal'
                   AND requester_level = 'Divisional' AND requested_to_level = 'Zonal'
                   AND requested_to_id = ? AND status = 'Pending' FOR UPDATE",
                [$requestId, $zonalId]
            );
            if (!$request) throw new RuntimeException('The asset request is no longer pending in your zone.');
            $pdo->prepare("UPDATE AssetRequest SET status = 'Rejected', remarks = ?, decided_by = ?, decided_at = NOW() WHERE asset_request_id = ?")
                ->execute([$remarks, $userId, $requestId]);
            $this->writeAudit($pdo, $userId, 'DivisionAssetRequestRejected', 'AssetRequest', $requestId, "Rejected request #{$requestId}: {$remarks}");
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        }
    }

    private function creditZonalStock(PDO $pdo, int $catalogItemId, int $zonalId, int $quantity): void {
        $pdo->prepare(
            "INSERT INTO AssetStock (catalog_item_id, owner_level, owner_id, quantity, allocated_quantity)
             VALUES (?, 'Zonal', ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                quantity = quantity + VALUES(quantity),
                allocated_quantity = allocated_quantity + VALUES(allocated_quantity),
                updated_at = CURRENT_TIMESTAMP"
        )->execute([$catalogItemId, $zonalId, $quantity, $quantity]);
    }

    private function restoreNationalStock(PDO $pdo, int $catalogItemId, int $quantity): void {
        $select = $pdo->prepare(
            "SELECT stock_id FROM AssetStock
             WHERE catalog_item_id = ? AND owner_level = 'National' AND owner_id IS NULL
             FOR UPDATE"
        );
        $select->execute([$catalogItemId]);
        $stockIds = $select->fetchAll(PDO::FETCH_COLUMN);
        if (count($stockIds) !== 1) { throw new RuntimeException("National stock identity is missing or ambiguous."); }
        $stockId = $stockIds[0];
        $pdo->prepare("UPDATE AssetStock SET quantity = quantity + ?, updated_at = CURRENT_TIMESTAMP WHERE stock_id = ?")
            ->execute([$quantity, $stockId]);
    }

    public function addStock(int $zonalId, int $catalogItemId, int $quantity, int $userId, string $notes): void {
        if ($quantity < 1 || !$this->single("SELECT catalog_item_id FROM AssetCatalogItem WHERE catalog_item_id = ?", [$catalogItemId])) {
            throw new InvalidArgumentException('Select a valid asset and enter a positive quantity.');
        }
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO AssetStock (catalog_item_id, owner_level, owner_id, quantity, allocated_quantity)
                 VALUES (?, 'Zonal', ?, ?, 0)
                 ON DUPLICATE KEY UPDATE quantity = quantity + VALUES(quantity), updated_at = CURRENT_TIMESTAMP"
            );
            $stmt->execute([$catalogItemId, $zonalId, $quantity]);
            $this->writeAudit($pdo, $userId, 'ZonalStockAdded', 'AssetStock', $catalogItemId,
                "Recorded {$quantity} unit(s) in zonal inventory. " . $notes);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        }
    }

    public function updateStock(int $zonalId, int $catalogItemId, int $quantity, int $userId, string $note): void {
        if ($quantity < 0) {
            throw new InvalidArgumentException('Quantity cannot be negative.');
        }
        $note = trim($note);
        if ($note === '') {
            throw new InvalidArgumentException('A correction note is required.');
        }
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $this->assertActiveZoneOfficer($pdo, $zonalId, $userId);
            $stmt = $pdo->prepare(
                "SELECT stock_id, quantity FROM AssetStock
                 WHERE catalog_item_id = ? AND owner_level = 'Zonal' AND owner_id = ? LIMIT 1 FOR UPDATE"
            );
            $stmt->execute([$catalogItemId, $zonalId]);
            $stock = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$stock) {
                throw new InvalidArgumentException('This item is not in the zonal inventory.');
            }
            $pdo->prepare(
                "UPDATE AssetStock SET quantity = ?, updated_at = CURRENT_TIMESTAMP WHERE stock_id = ?"
            )->execute([$quantity, (int) $stock['stock_id']]);
            $this->writeAudit($pdo, $userId, 'ZonalStockEdited', 'AssetStock', $catalogItemId,
                "Corrected stock of item {$catalogItemId} from {$stock['quantity']} to {$quantity}. {$note}");
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        }
    }

    /**
     * Delete a zonal stock row. Refused while units remain on hand or custody
     * transfers are recorded for the item, so the inventory history survives.
     *
     * @return array{deleted: bool, blockers: string[]}
     */
    public function deleteStock(int $zonalId, int $catalogItemId, int $userId, string $note): array {
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $this->assertActiveZoneOfficer($pdo, $zonalId, $userId);
            $stmt = $pdo->prepare(
                "SELECT stock_id, quantity FROM AssetStock
                 WHERE catalog_item_id = ? AND owner_level = 'Zonal' AND owner_id = ? LIMIT 1 FOR UPDATE"
            );
            $stmt->execute([$catalogItemId, $zonalId]);
            $stock = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$stock) {
                $pdo->rollBack();
                return ['deleted' => false, 'blockers' => ['This item is not in the zonal inventory.']];
            }
            $blockers = [];
            if ((int) $stock['quantity'] > 0) {
                $blockers[] = "Stock quantity is {$stock['quantity']} - correct it to 0 before deleting.";
            }
            $transfers = $pdo->prepare(
                "SELECT COUNT(*) FROM AssetTransfer
                 WHERE catalog_item_id = ? AND from_owner_level = 'Zonal' AND from_owner_id = ?"
            );
            $transfers->execute([$catalogItemId, $zonalId]);
            if ((int) $transfers->fetchColumn() > 0) {
                $blockers[] = 'Custody transfers are recorded for this item.';
            }
            if ($blockers) {
                $pdo->rollBack();
                return ['deleted' => false, 'blockers' => $blockers];
            }
            $pdo->prepare('DELETE FROM AssetStock WHERE stock_id = ?')->execute([(int) $stock['stock_id']]);
            $this->writeAudit($pdo, $userId, 'ZonalStockDeleted', 'AssetStock', $catalogItemId,
                "Removed item {$catalogItemId} from the zonal inventory. " . trim($note));
            $pdo->commit();
            return ['deleted' => true, 'blockers' => []];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        }
    }

    public function transferCustody(int $zonalId, int $catalogItemId, string $custodian, string $note, int $userId): void {
        $stock = $this->single(
            "SELECT stock_id FROM AssetStock
             WHERE catalog_item_id = ? AND owner_level = 'Zonal' AND owner_id = ? AND quantity > 0 LIMIT 1",
            [$catalogItemId, $zonalId]
        );
        if (!$stock) {
            throw new InvalidArgumentException('This item is not available in the zonal inventory.');
        }
        if (trim($custodian) === '' || trim($note) === '') {
            throw new InvalidArgumentException('Custodian and history note are required.');
        }
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO AssetTransfer (catalog_item_id, from_owner_level, from_owner_id,
                                            to_owner_level, to_owner_id, quantity, transfer_date,
                                            transferred_by, status, notes)
                 VALUES (?, 'Zonal', ?, 'Zonal', ?, 1, CURDATE(), ?, 'Completed', ?)"
            );
            $stmt->execute([$catalogItemId, $zonalId, $zonalId, $userId, "Custody: {$custodian}. {$note}"]);
            $this->writeAudit($pdo, $userId, 'ZonalCustodyTransfer', 'AssetTransfer',
                (int) $pdo->lastInsertId(), "Custody of item {$catalogItemId} to {$custodian}. {$note}");
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        }
    }

    // ------------------------------------------------------------------
    // LEDGER (owner_type = 'Zone')
    // ------------------------------------------------------------------

    public function ensureZoneLedger(int $zonalId) {
        $ledger = $this->single(
            "SELECT * FROM Ledger WHERE owner_type = 'Zone' AND owner_id = ? LIMIT 1",
            [$zonalId]
        );
        if ($ledger) {
            return $ledger;
        }
        try {
            $this->query(
                "INSERT INTO Ledger (owner_type, owner_level, owner_id, current_balance, status)
                 VALUES ('Zone', 'Zonal', ?, 0.00, 'Active')",
                [$zonalId]
            );
        } catch (PDOException $exception) {
            if ((string) $exception->getCode() !== '23000') {
                throw $exception;
            }
        }
        return $this->single(
            "SELECT * FROM Ledger WHERE owner_type = 'Zone' AND owner_id = ? LIMIT 1",
            [$zonalId]
        );
    }

    public function getLedgerSummary(int $ledgerId): array {
        $row = $this->single(
            "SELECT l.current_balance,
                    COALESCE(SUM(CASE WHEN le.type = 'Income' AND le.status = 'Approved' THEN le.amount ELSE 0 END), 0) AS income_total,
                    COALESCE(SUM(CASE WHEN le.type = 'Expense' AND le.status = 'Approved' THEN le.amount ELSE 0 END), 0) AS expense_total
             FROM Ledger l LEFT JOIN LedgerEntry le ON le.ledger_id = l.ledger_id
             WHERE l.ledger_id = ?",
            [$ledgerId]
        );
        return [
            'balance' => (float) ($row->current_balance ?? 0),
            'income' => (float) ($row->income_total ?? 0),
            'expenses' => (float) ($row->expense_total ?? 0),
        ];
    }

    public function getLedgerEntries(int $ledgerId): array {
        return $this->resultSet(
            "SELECT le.* FROM LedgerEntry le
             WHERE le.ledger_id = ?
             ORDER BY le.date ASC, le.entry_id ASC",
            [$ledgerId]
        );
    }

    public function logTransaction(int $ledgerId, int $userId, array $data): int {
        $amount = (float) ($data['amount'] ?? 0);
        if ($amount <= 0 || !in_array($data['type'] ?? '', ['Income', 'Expense'], true)) {
            throw new InvalidArgumentException('Enter a positive amount and a valid type.');
        }
        if (trim($data['description'] ?? '') === '' || trim($data['date'] ?? '') === '') {
            throw new InvalidArgumentException('Description and date are required.');
        }
        if (empty($data['attachment_url'])) {
            throw new InvalidArgumentException('A receipt upload is mandatory.');
        }
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare(
                "INSERT INTO LedgerEntry
                    (ledger_id, amount, type, category, description, attachment_url,
                     status, reconciled, created_by, date, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, 'Approved', 0, ?, ?, NOW())"
            );
            $statement->execute([
                $ledgerId, $amount, $data['type'], $data['category'] ?? 'General',
                $data['description'], $data['attachment_url'], $userId, $data['date'],
            ]);
            $entryId = (int) $pdo->lastInsertId();
            $delta = $data['type'] === 'Income' ? $amount : -$amount;
            $balance = $pdo->prepare("UPDATE Ledger SET current_balance = current_balance + ? WHERE ledger_id = ? AND status = 'Active'");
            $balance->execute([$delta, $ledgerId]);
            if ($balance->rowCount() !== 1) {
                throw new RuntimeException('The zone ledger is not active.');
            }
            $audit = $pdo->prepare("INSERT INTO AuditLog (actor_user_id, action_type, target_entity, target_id, details) VALUES (?, 'LOG_TRANSACTION', 'LedgerEntry', ?, ?)");
            $audit->execute([$userId, $entryId, substr($data['description'], 0, 200)]);
            $pdo->commit();
            return $entryId;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    // ------------------------------------------------------------------
    // VOIDS (Division -> Zonal, decided by the zonal treasurer)
    // ------------------------------------------------------------------

    public function getVoidRequests(int $zonalId): array {
        return $this->resultSet(
            "SELECT vr.*, d.division_name AS division,
                    le.description, le.amount, le.date AS entry_date,
                    COALESCE(fa.reference_no, CONCAT('LDG-', LPAD(le.entry_id, 4, '0'))) AS reference,
                    CONCAT_WS(' ', u.first_name, u.last_name) AS requester_name
             FROM VoidRequest vr
             INNER JOIN LedgerEntry le ON le.entry_id = vr.entry_id
             INNER JOIN Ledger l ON l.ledger_id = le.ledger_id AND l.owner_type = 'Division'
             INNER JOIN Division d ON d.division_id = l.owner_id AND d.zonal_id = ?
             LEFT JOIN FundAllocation fa ON fa.allocation_id = le.allocation_id
             LEFT JOIN User u ON u.user_id = vr.requested_by
             WHERE vr.scope_direction = 'DivisionToZonal'
             ORDER BY (vr.status = 'Pending') DESC, vr.requested_at DESC",
            [$zonalId]
        );
    }

    public function decideVoid(int $zonalId, int $requestId, int $decidedBy, string $decision, string $remarks): void {
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new InvalidArgumentException('Invalid decision.');
        }
        $remarks = trim($remarks);
        if ($remarks === '' || (function_exists('mb_strlen') ? mb_strlen($remarks) : strlen($remarks)) > 1000) {
            throw new InvalidArgumentException('A decision remark is required.');
        }
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $select = $pdo->prepare(
                "SELECT vr.void_request_id, vr.status AS request_status,
                        le.entry_id, le.status AS entry_status, le.amount, le.type,
                        l.ledger_id, l.status AS ledger_status
                 FROM VoidRequest vr
                 INNER JOIN LedgerEntry le ON le.entry_id = vr.entry_id
                 INNER JOIN Ledger l ON l.ledger_id = le.ledger_id AND l.owner_type = 'Division'
                 INNER JOIN Division d ON d.division_id = l.owner_id AND d.zonal_id = ?
                 WHERE vr.void_request_id = ? AND vr.scope_direction = 'DivisionToZonal'
                 FOR UPDATE"
            );
            $select->execute([$zonalId, $requestId]);
            $request = $select->fetch(PDO::FETCH_ASSOC);
            if (!$request || $request['request_status'] !== 'Pending') {
                throw new RuntimeException('This void request is no longer pending.');
            }
            if ($request['entry_status'] !== 'Approved') {
                throw new RuntimeException('The ledger entry is no longer eligible to be voided.');
            }
            if ($request['ledger_status'] !== 'Active') {
                throw new RuntimeException('The division ledger is not active.');
            }
            if ($decision === 'approve') {
                $entryUpdate = $pdo->prepare("UPDATE LedgerEntry SET status = 'Voided', reconciled = 0 WHERE entry_id = ? AND status = 'Approved'");
                $entryUpdate->execute([$request['entry_id']]);
                if ($entryUpdate->rowCount() !== 1) {
                    throw new RuntimeException('The ledger entry is no longer eligible to be voided.');
                }
                $delta = $request['type'] === 'Income' ? -(float) $request['amount'] : (float) $request['amount'];
                $pdo->prepare("UPDATE Ledger SET current_balance = current_balance + ? WHERE ledger_id = ?")
                    ->execute([$delta, $request['ledger_id']]);
            }
            $newStatus = $decision === 'approve' ? 'Approved' : 'Rejected';
            $pdo->prepare("UPDATE VoidRequest SET status = ?, remarks = ?, decided_by = ?, decided_at = NOW() WHERE void_request_id = ? AND status = 'Pending'")
                ->execute([$newStatus, $remarks, $decidedBy, $requestId]);
            $notify = $pdo->prepare(
                "INSERT INTO Notification (recipient_id, type, message, related_entity_type, related_entity_id, read_status, created_at)
                 SELECT requested_by, 'VoidRequest', ?, 'VoidRequest', ?, 0, NOW() FROM VoidRequest WHERE void_request_id = ?"
            );
            $notify->execute(["Your void request was " . strtolower($newStatus) . ".", $requestId, $requestId]);
            $audit = $pdo->prepare("INSERT INTO AuditLog (actor_user_id, action_type, target_entity, target_id, details) VALUES (?, 'DECIDE_VOID', 'VoidRequest', ?, ?)");
            $audit->execute([$decidedBy, $requestId, substr($remarks, 0, 200)]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function writeAudit($pdo, int $userId, string $action, string $entity, int $targetId, string $details): void {
        $stmt = $pdo->prepare("INSERT INTO AuditLog (actor_user_id, action_type, target_entity, target_id, details) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$userId, $action, $entity, $targetId, substr($details, 0, 500)]);
    }
    private function assertActiveZoneOfficer(PDO $pdo, int $zonalId, int $userId): void {
        $s = $pdo->prepare("SELECT 1 FROM User WHERE user_id=? AND role='ZonalTreasurer' AND status='Active' AND zonal_id=? FOR UPDATE");
        $s->execute([$userId, $zonalId]);
        if (!$s->fetchColumn()) { throw new RuntimeException('Your zonal assignment is no longer valid.'); }
    }
}
