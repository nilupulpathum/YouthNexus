<?php

/** Incoming Zone -> Division transfers. Existing completed transfers are never replayed. */
class DivisionalReceiptModel extends Model {
    private function actor(int $userId, string $role, string $column, int $scope): void {
        // Column is chosen by the server, not by request data.
        if (!in_array($column, ['division_id', 'zonal_id'], true) || !$this->single(
            "SELECT user_id FROM User WHERE user_id = ? AND role = ? AND status = 'Active' AND $column = ? FOR UPDATE",
            [$userId, $role, $scope]
        )) throw new RuntimeException('Your organizational assignment is no longer valid.');
    }

    private function audit(int $userId, string $action, string $entity, int $id, string $details): void {
        $this->query("INSERT INTO AuditLog (actor_user_id, action_type, target_entity, target_id, details) VALUES (?, ?, ?, ?, ?)",
            [$userId, $action, $entity, $id, $details]);
    }

    public function dispatchAsset(int $zone, int $division, int $item, int $quantity, int $user, string $notes, int $requestId = 0): void {
        if ($quantity < 1 || $item < 1 || $division < 1) throw new InvalidArgumentException('Select a division, asset and positive quantity.');
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $this->actor($user, 'ZonalTreasurer', 'zonal_id', $zone);
            if (!$this->single('SELECT division_id FROM Division WHERE division_id = ? AND zonal_id = ? FOR UPDATE', [$division, $zone]))
                throw new RuntimeException('Select a division in your zone.');
            if ($requestId > 0) {
                $request = $this->single("SELECT * FROM AssetRequest WHERE asset_request_id = ? AND scope_direction = 'DivisionToZonal' AND requester_level = 'Divisional' AND requester_id = ? AND requested_to_level = 'Zonal' AND requested_to_id = ? AND status = 'Pending' FOR UPDATE", [$requestId, $division, $zone]);
                if (!$request || (int)$request->catalog_item_id !== $item || (int)$request->quantity !== $quantity)
                    throw new RuntimeException('The asset request is no longer pending or does not match the dispatch.');
            }
            $stock = $this->single("SELECT stock_id, quantity FROM AssetStock WHERE owner_level = 'Zonal' AND owner_id = ? AND catalog_item_id = ? FOR UPDATE", [$zone, $item]);
            if (!$stock || (int)$stock->quantity < $quantity) throw new RuntimeException('Insufficient zonal stock.');
            $this->query('UPDATE AssetStock SET quantity = quantity - ? WHERE stock_id = ?', [$quantity, $stock->stock_id]);
            $this->query("INSERT INTO AssetTransfer (catalog_item_id, from_owner_level, from_owner_id, to_owner_level, to_owner_id, quantity, transfer_date, transferred_by, status, notes) VALUES (?, 'Zonal', ?, 'Divisional', ?, ?, CURDATE(), ?, 'Completed', ?)", [$item, $zone, $division, $quantity, $user, $notes]);
            $id = (int)$pdo->lastInsertId();
            $this->query("INSERT INTO AssetStock (catalog_item_id,owner_level,owner_id,quantity,allocated_quantity) VALUES (?,'Divisional',?,?,?) ON DUPLICATE KEY UPDATE quantity=quantity+VALUES(quantity),allocated_quantity=allocated_quantity+VALUES(allocated_quantity)", [$item,$division,$quantity,$quantity]);
            $this->audit($user, 'DivisionAssetTransferred', 'AssetTransfer', $id, "Dispatched {$quantity} unit(s); divisional stock credited. Request #{$requestId}.");
            if ($requestId > 0) $this->query("UPDATE AssetRequest SET status = 'Approved', decided_by = ?, decided_at = NOW(), remarks = ? WHERE asset_request_id = ?", [$user, 'Dispatched as TRF-' . $id . '; stock credited.', $requestId]);
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }

    public function pendingRequests(int $zone): array {
        return $this->resultSet("SELECT r.*, d.division_name, c.item_name FROM AssetRequest r JOIN Division d ON d.division_id = r.requester_id AND d.zonal_id = ? JOIN AssetCatalogItem c ON c.catalog_item_id = r.catalog_item_id WHERE r.scope_direction = 'DivisionToZonal' AND r.requester_level = 'Divisional' AND r.requested_to_level = 'Zonal' AND r.requested_to_id = ? AND r.status = 'Pending' ORDER BY r.requested_at", [$zone, $zone]);
    }

    public function assetHistory(int $division, ?int $item = null): array {
        $sql = "SELECT t.*, c.item_name, c.sku, c.unit,
                    CASE WHEN t.to_owner_level = 'Divisional' AND t.to_owner_id = ? THEN 'Incoming' ELSE 'Outgoing' END AS direction,
                    CASE WHEN t.to_owner_level = 'Divisional' AND t.to_owner_id = ? THEN COALESCE(z.zonal_name, t.from_owner_level) ELSE COALESCE(cl.club_name, t.to_owner_level) END AS counterpart,
                    CONCAT_WS(' ', u.first_name, u.last_name) AS sender_name,
                    (SELECT MAX(a.timestamp) FROM AuditLog a WHERE a.target_entity = 'AssetTransfer' AND a.target_id = t.transfer_id AND a.action_type = 'DivisionAssetReceived') AS received_at,
                    (SELECT SUM(r.quantity) FROM DivisionAssetReceipt r WHERE r.transfer_id=t.transfer_id) AS batch_received
                FROM AssetTransfer t JOIN AssetCatalogItem c ON c.catalog_item_id = t.catalog_item_id
                LEFT JOIN Zone z ON t.from_owner_level = 'Zonal' AND z.zonal_id = t.from_owner_id
                LEFT JOIN Club cl ON t.to_owner_level = 'Club' AND cl.club_id = t.to_owner_id
                LEFT JOIN User u ON u.user_id = t.transferred_by
                WHERE ((t.to_owner_level = 'Divisional' AND t.to_owner_id = ?) OR (t.from_owner_level = 'Divisional' AND t.from_owner_id = ?))";
        $params = [$division, $division, $division, $division];
        if ($item !== null) { $sql .= ' AND t.catalog_item_id = ?'; $params[] = $item; }
        return $this->resultSet($sql . ' ORDER BY t.transfer_date DESC, t.transfer_id DESC', $params);
    }

    public function incomingAssets(int $division): array {
        return $this->resultSet("SELECT t.*, c.item_name, c.unit, z.zonal_name, COALESCE((SELECT SUM(r.quantity) FROM DivisionAssetReceipt r WHERE r.transfer_id=t.transfer_id),0) AS received_quantity, (SELECT i.issue_id FROM DivisionReceiptIssue i WHERE i.transfer_id=t.transfer_id AND i.status <> 'Resolved' ORDER BY i.issue_id DESC LIMIT 1) AS open_issue_id FROM AssetTransfer t JOIN Division d ON d.division_id = t.to_owner_id AND d.zonal_id = t.from_owner_id JOIN Zone z ON z.zonal_id = t.from_owner_id JOIN AssetCatalogItem c ON c.catalog_item_id = t.catalog_item_id WHERE t.to_owner_level = 'Divisional' AND t.to_owner_id = ? AND t.from_owner_level = 'Zonal' AND t.status = 'In-Transit' AND EXISTS (SELECT 1 FROM AuditLog a WHERE a.target_entity = 'AssetTransfer' AND a.target_id = t.transfer_id AND a.action_type = 'DivisionAssetDispatched') ORDER BY t.transfer_id DESC", [$division]);
    }

    public function receiveAsset(int $division, int $id, int $user, string $quantityInput, string $previousInput, string $notes): void {
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $this->actor($user, 'DivisionalTreasurer', 'division_id', $division);
            $t = $this->single("SELECT t.* FROM AssetTransfer t JOIN Division d ON d.division_id = t.to_owner_id AND d.zonal_id = t.from_owner_id WHERE t.transfer_id = ? AND t.to_owner_level = 'Divisional' AND t.to_owner_id = ? AND t.from_owner_level = 'Zonal' AND t.status = 'In-Transit' AND EXISTS (SELECT 1 FROM AuditLog a WHERE a.target_entity = 'AssetTransfer' AND a.target_id = t.transfer_id AND a.action_type = 'DivisionAssetDispatched') FOR UPDATE", [$id, $division]);
            if (!$t || (int)$t->quantity < 1) throw new RuntimeException('This transfer is not awaiting receipt in your division.');
            $this->assertNoReceiptIssue('Asset', $id);
            $quantity = $this->wholeQuantity($quantityInput, false);
            $expected = $this->wholeQuantity($previousInput, true);
            // Read the current receipt chain under the parent dispatch lock.
            $batches = $this->resultSet("SELECT previous_received, quantity FROM DivisionAssetReceipt WHERE transfer_id=? ORDER BY previous_received FOR UPDATE", [$id]);
            $prior = 0;
            foreach ($batches as $batch) {
                $batchQuantity = (int)$batch->quantity;
                if ((int)$batch->previous_received !== $prior || $batchQuantity < 1 || $batchQuantity > (int)$t->quantity - $prior) {
                    throw new RuntimeException('The receipt history is inconsistent. Contact an administrator.');
                }
                $prior += $batchQuantity;
            }
            if ($prior !== $expected || $quantity > (int)$t->quantity - $prior) throw new RuntimeException('The receipt quantity exceeds the remaining dispatch or the page is stale. Refresh and count again.');
            $notes = trim($notes);
            if ($notes === '' || strlen($notes) > 500) throw new InvalidArgumentException('Provide a receipt reference or physical verification note (maximum 500 bytes).');
            $this->query("INSERT INTO DivisionAssetReceipt (transfer_id,previous_received,quantity,received_by,notes) VALUES (?,?,?,?,?)",[$id,$prior,$quantity,$user,$notes]);
            $this->query("INSERT INTO AssetStock (catalog_item_id, owner_level, owner_id, quantity, allocated_quantity) VALUES (?, 'Divisional', ?, ?, ?) ON DUPLICATE KEY UPDATE quantity = quantity + VALUES(quantity), allocated_quantity = allocated_quantity + VALUES(allocated_quantity)", [$t->catalog_item_id, $division, $quantity, $quantity]);
            $complete = $prior + $quantity === (int)$t->quantity;
            if ($complete && $this->query("UPDATE AssetTransfer SET status = 'Completed' WHERE transfer_id = ? AND status = 'In-Transit'", [$id])->rowCount() !== 1) {
                throw new RuntimeException('The dispatch status changed. No receipt was saved.');
            }
            $this->audit($user, $complete ? 'DivisionAssetReceived' : 'DivisionAssetPartialReceipt', 'AssetTransfer', $id, "Received {$quantity}; total " . ($prior+$quantity) . " of {$t->quantity}. Divisional stock credited only for this batch.");
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }

    public function incomingFunds(int $division): array {
        return $this->resultSet("SELECT f.*, z.zonal_name, (SELECT i.issue_id FROM DivisionReceiptIssue i WHERE i.allocation_id=f.allocation_id AND i.status <> 'Resolved' ORDER BY i.issue_id DESC LIMIT 1) AS open_issue_id FROM FundAllocation f JOIN Division d ON d.division_id = f.to_id AND d.zonal_id = f.from_id JOIN Zone z ON z.zonal_id = f.from_id WHERE f.to_level = 'Divisional' AND f.to_id = ? AND f.from_level = 'Zonal' AND f.status = 'Processing' AND EXISTS (SELECT 1 FROM AuditLog a WHERE a.target_entity = 'FundAllocation' AND a.target_id = f.allocation_id AND a.action_type = 'DivisionFundDispatched') ORDER BY f.allocation_id DESC", [$division]);
    }

    public function receiveFund(int $division, int $id, int $user, string $actualInput, string $receiptReference): void {
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $this->actor($user, 'DivisionalTreasurer', 'division_id', $division);
            $f = $this->single("SELECT f.* FROM FundAllocation f JOIN Division d ON d.division_id = f.to_id AND d.zonal_id = f.from_id WHERE f.allocation_id = ? AND f.from_level = 'Zonal' AND f.to_level = 'Divisional' AND f.to_id = ? AND f.status = 'Processing' AND EXISTS (SELECT 1 FROM AuditLog a WHERE a.target_entity = 'FundAllocation' AND a.target_id = f.allocation_id AND a.action_type = 'DivisionFundDispatched') FOR UPDATE", [$id, $division]);
            if (!$f || (float)$f->amount <= 0) throw new RuntimeException('This allocation is not awaiting receipt in your division.');
            $this->assertNoReceiptIssue('Fund',$id);
            if ($this->moneyCents($actualInput) !== $this->moneyCents((string)$f->amount)) throw new RuntimeException('The verified bank receipt does not equal the allocation. Report a receipt issue instead; no ledger credit was posted.');
            $receiptReference = trim($receiptReference);
            if ($receiptReference === '' || strlen($receiptReference)>150) throw new InvalidArgumentException('Enter the bank statement or receipt reference.');
            $ledger = $this->single("SELECT ledger_id FROM Ledger WHERE owner_type = 'Division' AND owner_level = 'Divisional' AND owner_id = ? AND status = 'Active' FOR UPDATE", [$division]);
            if (!$ledger) throw new RuntimeException('An active divisional ledger is required.');
            $entries = $this->resultSet("SELECT le.*, l.owner_type, l.owner_level, l.owner_id FROM LedgerEntry le JOIN Ledger l ON l.ledger_id = le.ledger_id WHERE le.allocation_id = ? FOR UPDATE", [$id]);
            // A single approved sender debit must exist, and no recipient credit or reversal.
            if (count($entries) !== 1 || $entries[0]->type !== 'Expense' || $entries[0]->status !== 'Approved' || $entries[0]->owner_type !== 'Zone' || $entries[0]->owner_level !== 'Zonal' || (int)$entries[0]->owner_id !== (int)$f->from_id || $entries[0]->reversal_of_entry_id !== null || $entries[0]->void_request_id !== null || $this->moneyCents((string)$entries[0]->amount) !== $this->moneyCents((string)$f->amount))
                throw new RuntimeException('The sender ledger does not match this allocation. Contact an administrator.');
            $this->query("INSERT INTO LedgerEntry (ledger_id, amount, type, category, description, status, date, created_by, allocation_id) VALUES (?, ?, 'Income', 'Allocation', ?, 'Approved', CURDATE(), ?, ?)", [$ledger->ledger_id, $f->amount, 'Confirmed receipt from zone (' . $f->reference_no . '); bank receipt: ' . $receiptReference . ' - ' . $f->purpose_description, $user, $id]);
            if ($this->query('UPDATE Ledger SET current_balance = current_balance + CAST(? AS DECIMAL(15,2)) WHERE ledger_id = ? AND status = \'Active\'', [$f->amount, $ledger->ledger_id])->rowCount() !== 1 ||
                $this->query("UPDATE FundAllocation SET status = 'Completed' WHERE allocation_id = ? AND status = 'Processing'", [$id])->rowCount() !== 1) {
                throw new RuntimeException('The allocation or recipient ledger changed. No credit was posted.');
            }
            $this->audit($user, 'DivisionFundReceived', 'FundAllocation', $id, 'Fund receipt confirmed; divisional ledger credited. Bank reference: ' . $receiptReference);
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
    private function wholeQuantity(string $input, bool $allowZero): int {
        if (!preg_match('/^[0-9]+$/D',$input) || (float)$input > 2147483647 || (!$allowZero && (int)$input < 1)) throw new InvalidArgumentException('Enter a valid whole receipt quantity.');
        return (int)$input;
    }

    private function moneyCents(string $input): int {
        $input = trim($input);
        if (!preg_match('/^([0-9]{1,13})(?:\.([0-9]{1,2}))?$/D',$input,$m)) throw new InvalidArgumentException('Enter the verified amount with at most two decimal places.');
        return (int)$m[1]*100+(int)str_pad($m[2] ?? '',2,'0');
    }

    private function assertNoReceiptIssue(string $kind,int $id): void {
        $column = $kind === 'Asset' ? 'transfer_id' : 'allocation_id';
        if ($this->single("SELECT issue_id FROM DivisionReceiptIssue WHERE $column=? AND status<>'Resolved' LIMIT 1 FOR UPDATE",[$id])) throw new RuntimeException('Resolve the open delivery or receipt issue before confirming additional receipts.');
    }

    private function lockReceiptTarget(string $kind,int $id,?int $division,?int $zone): object {
        if ($kind === 'Asset') {
            $sql = "SELECT t.transfer_id AS target_id,t.from_owner_id AS zone_id,t.to_owner_id AS division_id FROM AssetTransfer t JOIN Division d ON d.division_id=t.to_owner_id AND d.zonal_id=t.from_owner_id WHERE t.transfer_id=? AND t.from_owner_level='Zonal' AND t.to_owner_level='Divisional' AND t.status='In-Transit' AND EXISTS (SELECT 1 FROM AuditLog a WHERE a.target_entity='AssetTransfer' AND a.target_id=t.transfer_id AND a.action_type='DivisionAssetDispatched')";
            $divisionField='t.to_owner_id'; $zoneField='t.from_owner_id';
        } elseif ($kind === 'Fund') {
            $sql = "SELECT f.allocation_id AS target_id,f.from_id AS zone_id,f.to_id AS division_id FROM FundAllocation f JOIN Division d ON d.division_id=f.to_id AND d.zonal_id=f.from_id WHERE f.allocation_id=? AND f.from_level='Zonal' AND f.to_level='Divisional' AND f.status='Processing' AND EXISTS (SELECT 1 FROM AuditLog a WHERE a.target_entity='FundAllocation' AND a.target_id=f.allocation_id AND a.action_type='DivisionFundDispatched')";
            $divisionField='f.to_id'; $zoneField='f.from_id';
        } else throw new InvalidArgumentException('Unknown receipt type.');
        $params=[$id];
        if ($division !== null) { $sql.=" AND $divisionField=?"; $params[]=$division; }
        if ($zone !== null) { $sql.=" AND $zoneField=?"; $params[]=$zone; }
        $row=$this->single($sql.' FOR UPDATE',$params);
        if (!$row) throw new RuntimeException('This dispatch is not awaiting receipt in your scope.');
        return $row;
    }

    public function openReceiptIssue(string $kind,int $division,int $id,int $user,string $reason): void {
        $reason=trim($reason); if ($reason==='' || strlen($reason)>500) throw new InvalidArgumentException('Describe the receipt discrepancy (maximum 500 bytes).');
        $pdo=Database::getInstance()->getConnection(); $pdo->beginTransaction();
        try {
            $this->actor($user,'DivisionalTreasurer','division_id',$division);
            $this->lockReceiptTarget($kind,$id,$division,null); $this->assertNoReceiptIssue($kind,$id);
            $this->query("INSERT INTO DivisionReceiptIssue (transfer_id,allocation_id,reason,opened_by) VALUES (?,?,?,?)",[$kind==='Asset'?$id:null,$kind==='Fund'?$id:null,$reason,$user]);
            $issue=(int)$pdo->lastInsertId();
            $this->audit($user,'DivisionReceiptIssueOpened',$kind==='Asset'?'AssetTransfer':'FundAllocation',$id,'Receipt issue #'.$issue.' opened; further receipts are held.');
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }

    public function progressReceiptIssue(string $kind,int $scope,int $issueId,int $user,bool $sender,string $notes): void {
        $notes=trim($notes); if ($notes==='' || strlen($notes)>500) throw new InvalidArgumentException('Provide response or resolution notes (maximum 500 bytes).');
        if (!in_array($kind,['Asset','Fund'],true)) throw new InvalidArgumentException('Unknown receipt type.');
        $pdo=Database::getInstance()->getConnection(); $pdo->beginTransaction();
        try {
            $this->actor($user,$sender?'ZonalTreasurer':'DivisionalTreasurer',$sender?'zonal_id':'division_id',$scope);
            // Lock the parent dispatch before the issue row, matching receipt and issue creation lock order.
            $column=$kind==='Asset'?'transfer_id':'allocation_id';
            $id=$this->query("SELECT $column FROM DivisionReceiptIssue WHERE issue_id=?",[$issueId])->fetchColumn();
            if (!$id) throw new RuntimeException('Receipt issue not found.');
            $this->lockReceiptTarget($kind,(int)$id,$sender?null:$scope,$sender?$scope:null);
            $issue=$this->single("SELECT * FROM DivisionReceiptIssue WHERE issue_id=? AND $column=? FOR UPDATE",[$issueId,$id]);
            if (!$issue) throw new RuntimeException('Receipt issue not found.');
            if ($sender && $issue->status==='Open') {
                $this->query("UPDATE DivisionReceiptIssue SET status='Responded',sender_response=?,responded_by=?,responded_at=NOW() WHERE issue_id=?",[$notes,$user,$issueId]);
            } elseif (!$sender && $issue->status==='Responded') {
                $this->query("UPDATE DivisionReceiptIssue SET status='Resolved',resolution=?,resolved_by=?,resolved_at=NOW() WHERE issue_id=?",[$notes,$user,$issueId]);
            } else throw new RuntimeException('This receipt issue is not awaiting your action.');
            $this->audit($user,$sender?'DivisionReceiptIssueResponded':'DivisionReceiptIssueResolved',$kind==='Asset'?'AssetTransfer':'FundAllocation',(int)$id,'Receipt issue #'.$issueId.($sender?' responded to.':' resolved; no stock or ledger change was made.'));
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }

    public function receiptIssues(string $kind,int $scope,bool $sender): array {
        if ($kind==='Asset') {
            $sql="SELECT i.*,t.transfer_id AS reference_id,CONCAT('TRF-',t.transfer_id) AS reference,c.item_name AS subject,d.division_name,z.zonal_name FROM DivisionReceiptIssue i JOIN AssetTransfer t ON t.transfer_id=i.transfer_id JOIN AssetCatalogItem c ON c.catalog_item_id=t.catalog_item_id JOIN Division d ON d.division_id=t.to_owner_id AND d.zonal_id=t.from_owner_id JOIN Zone z ON z.zonal_id=t.from_owner_id WHERE t.from_owner_level='Zonal' AND t.to_owner_level='Divisional' AND ".($sender?'t.from_owner_id':'t.to_owner_id')."=?";
        } elseif ($kind==='Fund') {
            $sql="SELECT i.*,f.allocation_id AS reference_id,f.reference_no AS reference,f.amount AS subject,d.division_name,z.zonal_name FROM DivisionReceiptIssue i JOIN FundAllocation f ON f.allocation_id=i.allocation_id JOIN Division d ON d.division_id=f.to_id AND d.zonal_id=f.from_id JOIN Zone z ON z.zonal_id=f.from_id WHERE f.from_level='Zonal' AND f.to_level='Divisional' AND ".($sender?'f.from_id':'f.to_id')."=?";
        } else throw new InvalidArgumentException('Unknown receipt type.');
        return $this->resultSet($sql.' ORDER BY i.issue_id DESC',[$scope]);
    }

    public function assetReceiptEvents(int $division,?int $item): array {
        $sql="SELECT r.*,t.catalog_item_id,c.item_name,CONCAT_WS(' ',u.first_name,u.last_name) AS received_by_name FROM DivisionAssetReceipt r JOIN AssetTransfer t ON t.transfer_id=r.transfer_id JOIN AssetCatalogItem c ON c.catalog_item_id=t.catalog_item_id JOIN User u ON u.user_id=r.received_by WHERE t.to_owner_level='Divisional' AND t.to_owner_id=?";
        $params=[$division]; if ($item!==null) {$sql.=' AND t.catalog_item_id=?';$params[]=$item;}
        return $this->resultSet($sql.' ORDER BY r.receipt_id DESC',$params);
    }

    public function zoneDispatches(int $zone): array {
        return $this->resultSet("SELECT t.transfer_id,t.quantity,t.status,c.item_name,d.division_name,COALESCE((SELECT SUM(r.quantity) FROM DivisionAssetReceipt r WHERE r.transfer_id=t.transfer_id),0) AS received_quantity, (SELECT COUNT(*) FROM DivisionReceiptIssue i WHERE i.transfer_id=t.transfer_id AND i.status<>'Resolved') AS held FROM AssetTransfer t JOIN AssetCatalogItem c ON c.catalog_item_id=t.catalog_item_id JOIN Division d ON d.division_id=t.to_owner_id AND d.zonal_id=t.from_owner_id WHERE t.from_owner_level='Zonal' AND t.from_owner_id=? AND t.to_owner_level='Divisional' AND t.status='In-Transit' AND EXISTS (SELECT 1 FROM AuditLog a WHERE a.target_entity='AssetTransfer' AND a.target_id=t.transfer_id AND a.action_type='DivisionAssetDispatched') ORDER BY t.transfer_id DESC",[$zone]);
    }
}
