<?php

/**
 * AssetModel
 *
 * Data layer for the National Asset Management & Logistics module.
 * Implements dual-table transactions for stock replenishment and zonal distributions.
 */
class AssetModel extends Model {

    /**
     * Get all active zones from database.
     */
    public function getAllZones() {
        return $this->resultSet("SELECT zonal_id, zonal_name FROM Zone ORDER BY zonal_id ASC");
    }

    /**
     * Get distinct catalog categories.
     */
    public function getCategories() {
        return [
            'Sports & Recreation',
            'Event & A/V Equipment',
            'Community & Cleaning',
            'Official & Office'
        ];
    }

    /**
     * Get all catalog items, optionally filtered.
     */
    public function getCatalogItems($category = null, $search = null) {
        $sql = "SELECT * FROM AssetCatalogItem WHERE 1=1";
        $params = [];

        if (!empty($category) && $category !== 'All Categories') {
            $sql .= " AND category = ?";
            $params[] = $category;
        }

        if (!empty($search)) {
            $sql .= " AND (item_name LIKE ? OR sku LIKE ? OR specifications LIKE ?)";
            $searchTerm = '%' . $search . '%';
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $params[] = $searchTerm;
        }

        $sql .= " ORDER BY category ASC, item_name ASC";
        return $this->resultSet($sql, $params);
    }

    /**
     * Get single catalog item by ID.
     */
    public function getCatalogItemById($catalogItemId) {
        return $this->single("SELECT * FROM AssetCatalogItem WHERE catalog_item_id = ?", [$catalogItemId]);
    }

    /**
     * Get national warehouse inventory with status determination.
     */
    public function getNationalInventory($filters = []) {
        $category = $filters['category'] ?? null;
        $search   = $filters['search'] ?? null;

        $sql = "SELECT 
                    c.catalog_item_id,
                    c.category,
                    c.item_name,
                    c.sku,
                    c.specifications,
                    c.unit,
                    c.national_low_stock_threshold,
                    c.zonal_required_threshold,
                    COALESCE(s.quantity, 0) AS quantity,
                    COALESCE(s.allocated_quantity, 0) AS allocated_quantity,
                    s.updated_at
                FROM AssetCatalogItem c
                LEFT JOIN AssetStock s 
                    ON c.catalog_item_id = s.catalog_item_id 
                    AND s.owner_level = 'National'
                    AND s.owner_id IS NULL
                WHERE 1=1";
        $params = [];

        if (!empty($category) && $category !== 'All Categories') {
            $sql .= " AND c.category = ?";
            $params[] = $category;
        }

        if (!empty($search)) {
            $sql .= " AND (c.item_name LIKE ? OR c.sku LIKE ? OR c.specifications LIKE ?)";
            $searchTerm = '%' . $search . '%';
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $params[] = $searchTerm;
        }

        $sql .= " ORDER BY c.catalog_item_id ASC";
        $rows = $this->resultSet($sql, $params);

        foreach ($rows as $row) {
            $qty = (int)$row->quantity;
            $threshold = (int)$row->national_low_stock_threshold;

            if ($qty <= (int)ceil($threshold * 0.4)) {
                $row->status = 'Deficit';
            } elseif ($qty < $threshold) {
                $row->status = 'Low Stock';
            } else {
                $row->status = 'Optimal';
            }
        }

        return $rows;
    }

    /**
     * Get inventory allocated to a specific Zone with status determination.
     */
    public function getZoneInventory($zoneId, $filters = []) {
        $category = $filters['category'] ?? null;
        $search   = $filters['search'] ?? null;

        $sql = "SELECT 
                    c.catalog_item_id,
                    c.category,
                    c.item_name,
                    c.sku,
                    c.specifications,
                    c.unit,
                    c.national_low_stock_threshold,
                    c.zonal_required_threshold,
                    COALESCE(s.quantity, 0) AS available_quantity,
                    COALESCE(s.allocated_quantity, 0) AS allocated_quantity,
                    s.updated_at
                FROM AssetCatalogItem c
                LEFT JOIN AssetStock s 
                    ON c.catalog_item_id = s.catalog_item_id 
                    AND s.owner_level = 'Zonal' 
                    AND s.owner_id = ?
                WHERE 1=1";
        $params = [(int)$zoneId];

        if (!empty($category) && $category !== 'All Categories') {
            $sql .= " AND c.category = ?";
            $params[] = $category;
        }

        if (!empty($search)) {
            $sql .= " AND (c.item_name LIKE ? OR c.sku LIKE ? OR c.specifications LIKE ?)";
            $searchTerm = '%' . $search . '%';
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $params[] = $searchTerm;
        }

        $sql .= " ORDER BY c.catalog_item_id ASC";
        $rows = $this->resultSet($sql, $params);

        foreach ($rows as $row) {
            $available = (int)$row->available_quantity;
            $reqThreshold = (int)$row->zonal_required_threshold;

            if ($available == 0 || $available < (int)ceil($reqThreshold * 0.5)) {
                $row->status = 'Deficit';
            } elseif ($available < $reqThreshold) {
                $row->status = 'Low Stock';
            } else {
                $row->status = 'Optimal';
            }
        }

        return $rows;
    }

    /**
     * Calculate global warehouse & zonal inventory statistics.
     */
    public function getInventoryStats() {
        // Total items in national stock
        $totalStock = (int)$this->single("SELECT COALESCE(SUM(quantity), 0) as total FROM AssetStock WHERE owner_level = 'National'")->total;

        // Total distributed to zones
        $totalDistributed = (int)$this->single("SELECT COALESCE(SUM(quantity), 0) as total FROM AssetStock WHERE owner_level = 'Zonal'")->total;

        // Low stock SKUs buffer at national level
        $nationalItems = $this->getNationalInventory();
        $lowStockCount = 0;
        $lowStockNames = [];

        foreach ($nationalItems as $item) {
            if ($item->status === 'Deficit' || $item->status === 'Low Stock') {
                $lowStockCount++;
                if (count($lowStockNames) < 3) {
                    $lowStockNames[] = $item->item_name;
                }
            }
        }

        // Active zonal deficits across all zones
        $deficitSql = "SELECT COUNT(*) as deficit_count
                       FROM AssetCatalogItem c
                       CROSS JOIN Zone z
                       LEFT JOIN AssetStock s 
                           ON c.catalog_item_id = s.catalog_item_id 
                           AND s.owner_level = 'Zonal' 
                           AND s.owner_id = z.zonal_id
                       WHERE COALESCE(s.quantity, 0) < c.zonal_required_threshold";
        $activeDeficits = (int)$this->single($deficitSql)->deficit_count;

        // Priority deficit zones
        $priorityZonesSql = "SELECT z.zonal_name, COUNT(*) as gaps
                             FROM AssetCatalogItem c
                             CROSS JOIN Zone z
                             LEFT JOIN AssetStock s 
                                 ON c.catalog_item_id = s.catalog_item_id 
                                 AND s.owner_level = 'Zonal' 
                                 AND s.owner_id = z.zonal_id
                             WHERE COALESCE(s.quantity, 0) < c.zonal_required_threshold
                             GROUP BY z.zonal_id, z.zonal_name
                             ORDER BY gaps DESC
                             LIMIT 3";
        $priorityZones = $this->resultSet($priorityZonesSql);
        $priorityZoneNames = array_map(fn($pz) => preg_replace('/\s+Province|\s+Zone/i', '', $pz->zonal_name), $priorityZones);

        // National dispatches still waiting for zone acceptance.
        $pendingDispatches = $this->countPendingDispatches();

        // Zone-originated asset requests waiting for a national decision.
        $pendingZoneRequests = (int) $this->single(
            "SELECT COUNT(*) AS total FROM AssetRequest
             WHERE scope_direction = 'ZonalToNational'
               AND requested_to_level = 'National'
               AND status = 'Pending'"
        )->total;

        return [
            'total_stock'           => $totalStock,
            'total_distributed'     => $totalDistributed,
            'low_stock_count'       => $lowStockCount,
            'low_stock_names'       => $lowStockNames,
            'active_deficits'       => $activeDeficits,
            'priority_zone_names'   => $priorityZoneNames,
            'catalog_count'         => count($nationalItems),
            'pending_dispatches'    => $pendingDispatches,
            'pending_zone_requests' => $pendingZoneRequests,
        ];
    }

    /**
     * Fetch complete item context for interactive distribution / add modals.
     */
    public function getItemModalInfo($catalogItemId, $zoneId = null) {
        $item = $this->getCatalogItemById($catalogItemId);
        if (!$item) {
            return null;
        }

        // National warehouse available stock
        $natStockRow = $this->single("SELECT quantity FROM AssetStock WHERE catalog_item_id = ? AND owner_level = 'National'", [$catalogItemId]);
        $availableStock = $natStockRow ? (int)$natStockRow->quantity : 0;

        $zoneCurrent = 0;
        $zoneName = '';
        $zoneThreshold = (int)$item->zonal_required_threshold;

        if (!empty($zoneId)) {
            $zoneRow = $this->single("SELECT zonal_name FROM Zone WHERE zonal_id = ?", [$zoneId]);
            $zoneName = $zoneRow ? $zoneRow->zonal_name : 'Selected Zone';

            $zStockRow = $this->single("SELECT quantity FROM AssetStock WHERE catalog_item_id = ? AND owner_level = 'Zonal' AND owner_id = ?", [$catalogItemId, $zoneId]);
            $zoneCurrent = $zStockRow ? (int)$zStockRow->quantity : 0;
        }

        $recommended = max(0, $zoneThreshold - $zoneCurrent);

        return [
            'catalog_item_id' => (int)$item->catalog_item_id,
            'category'        => $item->category,
            'item_name'       => $item->item_name,
            'sku'             => $item->sku,
            'specifications'  => $item->specifications,
            'unit'            => $item->unit,
            'national_stock'  => $availableStock,
            'zone_id'         => $zoneId ? (int)$zoneId : null,
            'zone_name'       => $zoneName,
            'zone_current'    => $zoneCurrent,
            'zone_threshold'  => $zoneThreshold,
            'recommended'     => $recommended
        ];
    }

    /**
     * Add verified stock to the National Warehouse (Dual: Stock + AuditLog).
     */
    public function addNationalStock($catalogItemId, $quantity, $invoiceRef, $userId) {
        $quantity = (int)$quantity;
        if ($quantity <= 0) {
            throw new InvalidArgumentException("Quantity must be at least 1 unit.");
        }

        $item = $this->getCatalogItemById($catalogItemId);
        if (!$item) {
            throw new RuntimeException("Catalog item not found.");
        }

        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();

        try {
            // 1. Update National Stock
            $chk = $pdo->prepare("SELECT stock_id FROM AssetStock WHERE catalog_item_id = ? AND owner_level = 'National' AND owner_id IS NULL");
            $chk->execute([$catalogItemId]);
            $stockId = $chk->fetchColumn();

            if ($stockId) {
                $upd = $pdo->prepare("UPDATE AssetStock SET quantity = quantity + ?, updated_at = CURRENT_TIMESTAMP WHERE stock_id = ?");
                $upd->execute([$quantity, $stockId]);
            } else {
                $ins = $pdo->prepare("INSERT INTO AssetStock (catalog_item_id, owner_level, owner_id, quantity) VALUES (?, 'National', NULL, ?)");
                $ins->execute([$catalogItemId, $quantity]);
            }

            // 2. Log in AuditLog
            $auditStmt = $pdo->prepare("INSERT INTO AuditLog (actor_user_id, action_type, target_entity, target_id, details)
                                        VALUES (?, 'StockAdded', 'AssetStock', ?, ?)");
            $details = sprintf("Procurement receipt added: %d %s of '%s' (SKU: %s). Invoice Ref: %s",
                $quantity, $item->unit, $item->item_name, $item->sku, $invoiceRef);
            $auditStmt->execute([$userId, $catalogItemId, $details]);

            $pdo->commit();
            return true;
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Distribute assets from National Warehouse to a Regional Zonal Office.
     * Transaction: Dec National Stock -> Insert Pending AssetTransfer -> AuditLog -> Notify Zone.
     * Zonal stock is credited later, when the zone accepts the transfer.
     */
    public function distributeToZone($catalogItemId, $targetZoneId, $quantity, $userId, $notes = '') {
        $quantity = (int)$quantity;
        $targetZoneId = (int)$targetZoneId;

        if ($quantity <= 0) {
            throw new InvalidArgumentException("Distribution quantity must be greater than 0.");
        }

        $item = $this->getCatalogItemById($catalogItemId);
        if (!$item) {
            throw new RuntimeException("Catalog item does not exist.");
        }

        $zone = $this->single("SELECT zonal_id, zonal_name FROM Zone WHERE zonal_id = ?", [$targetZoneId]);
        if (!$zone) {
            throw new RuntimeException("Target Zone does not exist.");
        }

        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();

        try {
            $this->assertActiveNationalOfficer($pdo, (int) $userId);
            // 1. Check National available stock with locking
            $stockCheckStmt = $pdo->prepare("SELECT quantity FROM AssetStock WHERE catalog_item_id = ? AND owner_level = 'National' AND owner_id IS NULL FOR UPDATE");
            $stockCheckStmt->execute([$catalogItemId]);
            $nationalRows = $stockCheckStmt->fetchAll(PDO::FETCH_COLUMN);
            if (count($nationalRows) !== 1) { throw new RuntimeException("National stock identity is missing or ambiguous."); }
            $currentNatStock = (int)$nationalRows[0];

            if ($currentNatStock < $quantity) {
                throw new RuntimeException("Insufficient warehouse stock. Available: {$currentNatStock} units, Requested: {$quantity} units.");
            }

            // 2. Decrement National Stock
            $decStmt = $pdo->prepare("UPDATE AssetStock SET quantity = quantity - ?, updated_at = CURRENT_TIMESTAMP 
                                     WHERE catalog_item_id = ? AND owner_level = 'National' AND owner_id IS NULL");
            $decStmt->execute([$quantity, $catalogItemId]);

            // 3. Insert AssetTransfer as Pending zone acceptance.
            // National stock is deducted immediately (the goods are in transit),
            // but the zonal AssetStock row is credited only after the receiving
            // zone accepts the dispatch.
            $trfStmt = $pdo->prepare("INSERT INTO AssetTransfer 
                (catalog_item_id, from_owner_level, from_owner_id, to_owner_level, to_owner_id, quantity, transfer_date, transferred_by, status, notes)
                VALUES (?, 'National', NULL, 'Zonal', ?, ?, CURDATE(), ?, 'Pending', ?)");
            $trfStmt->execute([$catalogItemId, $targetZoneId, $quantity, $userId, $notes]);
            $transferId = $pdo->lastInsertId();

            // 4. Insert AuditLog Record
            $auditStmt = $pdo->prepare("INSERT INTO AuditLog (actor_user_id, action_type, target_entity, target_id, details)
                                        VALUES (?, 'AssetDispatchPending', 'AssetTransfer', ?, ?)");
            $details = sprintf("Dispatched %d %s of '%s' to %s pending zone acceptance. Transfer ID: #%d",
                $quantity, $item->unit, $item->item_name, $zone->zonal_name, $transferId);
            $auditStmt->execute([$userId, $transferId, $details]);

            // 5. Notify the receiving zone officers that acceptance is required.
            $coordStmt = $pdo->prepare("SELECT user_id FROM User WHERE (role = 'ZonalCoordinator' OR role = 'ZonalTreasurer') AND (zonal_id = ? OR zonal_id IS NULL) AND status = 'Active'");
            $coordStmt->execute([$targetZoneId]);
            $coordinators = $coordStmt->fetchAll(PDO::FETCH_COLUMN);

            if (!empty($coordinators)) {
                $notifStmt = $pdo->prepare("INSERT INTO Notification (recipient_id, type, message, related_entity_type, related_entity_id, read_status)
                                            VALUES (?, 'AssetTransferPending', ?, 'AssetTransfer', ?, 0)");
                $notifMsg = sprintf("Dispatch of %d %s of '%s' (SKU: %s) from National Warehouse is awaiting your acceptance in Zonal Assets. Transfer Ref #TRF-%04d.",
                    $quantity, $item->unit, $item->item_name, $item->sku, $transferId);

                foreach ($coordinators as $coordId) {
                    $notifStmt->execute([$coordId, $notifMsg, $transferId]);
                }
            }

            $pdo->commit();
            return [
                'success'     => true,
                'transfer_id' => $transferId,
                'item_name'   => $item->item_name,
                'quantity'    => $quantity,
                'zone_name'   => $zone->zonal_name
            ];
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Get the national-to-zone dispatch ledger, newest first.
     *
     * Optional filters: zone_id, status, category, search.
     */
    public function getTransferLog($limit = 50, $filters = []) {
        $sql = "SELECT 
                    t.*,
                    c.item_name,
                    c.sku,
                    c.unit,
                    c.category,
                    z.zonal_name,
                    CONCAT_WS(' ', u.first_name, u.last_name) AS authorized_by_name,
                    CONCAT_WS(' ', du.first_name, du.last_name) AS decided_by_name
                FROM AssetTransfer t
                INNER JOIN AssetCatalogItem c ON t.catalog_item_id = c.catalog_item_id
                INNER JOIN Zone z ON t.to_owner_id = z.zonal_id
                    AND t.to_owner_level = 'Zonal'
                LEFT JOIN User u ON t.transferred_by = u.user_id
                LEFT JOIN User du ON t.decided_by = du.user_id
                WHERE t.from_owner_level = 'National'";
        $params = [];

        $zoneId = (int) ($filters['zone_id'] ?? 0);
        if ($zoneId > 0) {
            $sql .= " AND t.to_owner_id = ?";
            $params[] = $zoneId;
        }

        $status = $filters['status'] ?? null;
        if (!empty($status) && $status !== 'All') {
            $sql .= " AND t.status = ?";
            $params[] = $status;
        }

        $category = $filters['category'] ?? null;
        if (!empty($category) && $category !== 'All Categories') {
            $sql .= " AND c.category = ?";
            $params[] = $category;
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $term = '%' . $search . '%';
            $sql .= " AND (c.item_name LIKE ? OR c.sku LIKE ? OR c.category LIKE ?
                        OR z.zonal_name LIKE ? OR t.status LIKE ? OR t.notes LIKE ?
                        OR t.decision_note LIKE ?
                        OR CONCAT_WS(' ', u.first_name, u.last_name) LIKE ?
                        OR CONCAT('TRF-', LPAD(t.transfer_id, 4, '0')) LIKE ?)";
            for ($i = 0; $i < 9; $i++) {
                $params[] = $term;
            }
        }

        $sql .= " ORDER BY t.created_at DESC, t.transfer_id DESC
                LIMIT ?";
        $params[] = (int) $limit;

        return $this->resultSet($sql, $params);
    }

    /**
     * Count national dispatches waiting for zone acceptance.
     */
    public function countPendingDispatches() {
        $row = $this->single(
            "SELECT COUNT(*) AS total FROM AssetTransfer
             WHERE from_owner_level = 'National' AND status = 'Pending'"
        );
        return (int) ($row->total ?? 0);
    }

    /**
     * Pending asset requests raised by zones to the national warehouse.
     *
     * Optional filters: zone_id, category, search.
     */
    public function getPendingZoneRequests($filters = []) {
        $sql = "SELECT ar.*,
                    z.zonal_name,
                    item.item_name, item.category, item.sku, item.unit,
                    COALESCE(stock.quantity, 0) AS available_quantity,
                    CONCAT_WS(' ', u.first_name, u.last_name) AS requester_name
             FROM AssetRequest ar
             INNER JOIN Zone z ON z.zonal_id = ar.requester_id
                AND ar.requester_level = 'Zonal'
             INNER JOIN AssetCatalogItem item ON item.catalog_item_id = ar.catalog_item_id
             LEFT JOIN AssetStock stock ON stock.catalog_item_id = ar.catalog_item_id
                AND stock.owner_level = 'National' AND stock.owner_id IS NULL
             LEFT JOIN User u ON u.user_id = ar.requested_by
             WHERE ar.scope_direction = 'ZonalToNational'
               AND ar.requested_to_level = 'National'
               AND ar.status = 'Pending'";
        $params = [];

        $zoneId = (int) ($filters['zone_id'] ?? 0);
        if ($zoneId > 0) {
            $sql .= " AND ar.requester_id = ?";
            $params[] = $zoneId;
        }

        $category = $filters['category'] ?? null;
        if (!empty($category) && $category !== 'All Categories') {
            $sql .= " AND item.category = ?";
            $params[] = $category;
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $term = '%' . $search . '%';
            $sql .= " AND (item.item_name LIKE ? OR item.sku LIKE ? OR item.category LIKE ?
                        OR z.zonal_name LIKE ? OR ar.reason LIKE ?
                        OR CONCAT('AR-', LPAD(ar.asset_request_id, 4, '0')) LIKE ?)";
            for ($i = 0; $i < 6; $i++) {
                $params[] = $term;
            }
        }

        $sql .= " ORDER BY ar.requested_at ASC, ar.asset_request_id ASC";

        return $this->resultSet($sql, $params);
    }

    /**
     * Zone-originated asset requests (all decisions), newest first.
     */
    public function getZoneRequests($limit = 100) {
        return $this->resultSet(
            "SELECT ar.*,
                    z.zonal_name,
                    item.item_name, item.category, item.sku, item.unit,
                    COALESCE(stock.quantity, 0) AS available_quantity,
                    CONCAT_WS(' ', u.first_name, u.last_name) AS requester_name,
                    CONCAT_WS(' ', du.first_name, du.last_name) AS decided_by_name
             FROM AssetRequest ar
             INNER JOIN Zone z ON z.zonal_id = ar.requester_id
                AND ar.requester_level = 'Zonal'
             INNER JOIN AssetCatalogItem item ON item.catalog_item_id = ar.catalog_item_id
             LEFT JOIN AssetStock stock ON stock.catalog_item_id = ar.catalog_item_id
                AND stock.owner_level = 'National' AND stock.owner_id IS NULL
             LEFT JOIN User u ON u.user_id = ar.requested_by
             LEFT JOIN User du ON du.user_id = ar.decided_by
             WHERE ar.scope_direction = 'ZonalToNational'
               AND ar.requested_to_level = 'National'
             ORDER BY ar.requested_at DESC, ar.asset_request_id DESC
             LIMIT ?",
            [(int)$limit]
        );
    }

    /**
     * Approve or reject a zone's request for national stock.
     *
     * Approval locks the request, moves the stock immediately (national ->
     * zonal) and records a Completed AssetTransfer referencing the request.
     */
    public function decideZoneRequest($requestId, $userId, $decision, $remarks = '') {
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new InvalidArgumentException('Invalid decision.');
        }
        $requestId = (int) $requestId;
        $userId = (int) $userId;

        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $this->assertActiveNationalOfficer($pdo, $userId);
            $stmt = $pdo->prepare(
                "SELECT ar.*, z.zonal_name, item.item_name, item.sku, item.unit
                 FROM AssetRequest ar
                 INNER JOIN Zone z ON z.zonal_id = ar.requester_id
                    AND ar.requester_level = 'Zonal'
                 INNER JOIN AssetCatalogItem item ON item.catalog_item_id = ar.catalog_item_id
                 WHERE ar.asset_request_id = ?
                   AND ar.scope_direction = 'ZonalToNational'
                   AND ar.requested_to_level = 'National'
                 FOR UPDATE"
            );
            $stmt->execute([$requestId]);
            $request = $stmt->fetch();
            if (!$request || $request->status !== 'Pending') {
                throw new RuntimeException('This asset request is no longer pending.');
            }

            $transferId = null;
            if ($decision === 'approve') {
                $transferId = $this->completeNationalDispatch(
                    $pdo,
                    (int) $request->catalog_item_id,
                    (int) $request->requester_id,
                    (int) $request->quantity,
                    $userId,
                    'Approved zone request AR-' . str_pad((string) $requestId, 4, '0', STR_PAD_LEFT)
                );
            }

            $status = $decision === 'approve' ? 'Approved' : 'Rejected';
            $update = $pdo->prepare(
                "UPDATE AssetRequest
                 SET status = ?, remarks = ?, decided_by = ?, decided_at = NOW()
                 WHERE asset_request_id = ? AND status = 'Pending'"
            );
            $update->execute([$status, $remarks !== '' ? $remarks : null, $userId, $requestId]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('This asset request is no longer pending.');
            }

            $audit = $pdo->prepare(
                "INSERT INTO AuditLog (actor_user_id, action_type, target_entity, target_id, details)
                 VALUES (?, ?, 'AssetRequest', ?, ?)"
            );
            $audit->execute([
                $userId,
                $decision === 'approve' ? 'ZoneRequestApproved' : 'ZoneRequestRejected',
                $requestId,
                sprintf(
                    'Zone request AR-%04d for %d %s of %s was %s.',
                    $requestId,
                    (int) $request->quantity,
                    $request->unit,
                    $request->item_name,
                    strtolower($status)
                ),
            ]);

            $notify = $pdo->prepare(
                "INSERT INTO Notification (recipient_id, type, message, related_entity_type, related_entity_id, read_status)
                 VALUES (?, 'AssetRequest', ?, 'AssetRequest', ?, 0)"
            );
            $message = $decision === 'approve'
                ? sprintf(
                    'Your request AR-%04d for %d %s of %s was approved%s.',
                    $requestId,
                    (int) $request->quantity,
                    $request->unit,
                    $request->item_name,
                    $transferId ? ' and dispatched as TRF-' . str_pad((string) $transferId, 4, '0', STR_PAD_LEFT) : ''
                )
                : sprintf('Your request AR-%04d for %s was rejected.', $requestId, $request->item_name);

            $recipients = $pdo->prepare(
                "SELECT user_id FROM User
                 WHERE zonal_id = ? AND role IN ('ZonalTreasurer','ZonalCoordinator') AND status = 'Active'"
            );
            $recipients->execute([(int) $request->requester_id]);
            foreach ($recipients->fetchAll(PDO::FETCH_COLUMN) as $recipientId) {
                $notify->execute([$recipientId, $message, $requestId]);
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
     * Move national stock to a zone as an immediately-completed transfer.
     *
     * Used when a national administrator approves a zone request. The caller
     * must already hold a transaction.
     */
    private function completeNationalDispatch(PDO $pdo, $catalogItemId, $zonalId, $quantity, $userId, $notes) {
        $quantity = (int) $quantity;
        if ($quantity < 1) {
            throw new InvalidArgumentException('Transfer quantity must be positive.');
        }

        $stockStmt = $pdo->prepare(
            "SELECT stock_id, quantity FROM AssetStock
             WHERE catalog_item_id = ? AND owner_level = 'National' AND owner_id IS NULL
             FOR UPDATE"
        );
        $stockStmt->execute([$catalogItemId]);
        $stockRows = $stockStmt->fetchAll();
        if (count($stockRows) !== 1) { throw new RuntimeException("National stock identity is missing or ambiguous."); }
        $stock = $stockRows[0];
        if ((int) $stock->quantity < $quantity) {
            $available = $stock ? (int) $stock->quantity : 0;
            throw new RuntimeException(
                "Insufficient national warehouse stock. Available: {$available} units, Requested: {$quantity} units."
            );
        }

        $pdo->prepare(
            "UPDATE AssetStock SET quantity = quantity - ?, updated_at = CURRENT_TIMESTAMP WHERE stock_id = ?"
        )->execute([$quantity, $stock->stock_id]);

        $pdo->prepare(
            "INSERT INTO AssetStock (catalog_item_id, owner_level, owner_id, quantity, allocated_quantity)
             VALUES (?, 'Zonal', ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                quantity = quantity + VALUES(quantity),
                allocated_quantity = allocated_quantity + VALUES(allocated_quantity),
                updated_at = CURRENT_TIMESTAMP"
        )->execute([$catalogItemId, $zonalId, $quantity, $quantity]);

        $pdo->prepare(
            "INSERT INTO AssetTransfer
                (catalog_item_id, from_owner_level, from_owner_id, to_owner_level, to_owner_id, quantity, transfer_date, transferred_by, status, notes)
             VALUES (?, 'National', NULL, 'Zonal', ?, ?, CURDATE(), ?, 'Completed', ?)"
        )->execute([$catalogItemId, $zonalId, $quantity, $userId, $notes]);
        $transferId = (int) $pdo->lastInsertId();

        $audit = $pdo->prepare(
            "INSERT INTO AuditLog (actor_user_id, action_type, target_entity, target_id, details)
             VALUES (?, 'AssetDispatchCompleted', 'AssetTransfer', ?, ?)"
        );
        $audit->execute([
            $userId,
            $transferId,
            sprintf('Approved zone request: transferred %d unit(s) to zone %d.', $quantity, $zonalId),
        ]);

        return $transferId;
    }
    private function assertActiveNationalOfficer(PDO $pdo, int $userId): void {
        $s = $pdo->prepare("SELECT 1 FROM User WHERE user_id=? AND role='NYSCAdministrator' AND status='Active' FOR UPDATE");
        $s->execute([$userId]);
        if (!$s->fetchColumn()) { throw new RuntimeException('Your administrator assignment is no longer valid.'); }
    }
}
