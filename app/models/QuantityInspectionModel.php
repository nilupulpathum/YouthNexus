<?php
require_once __DIR__ . '/../core/QuantityInspectionRules.php';

/** Quantity-only workflow. Legacy inspections and their evidence remain untouched. */
class QuantityInspectionModel extends Model
{
    private function pdo(): PDO {
        return Database::getInstance()->getConnection();
    }

    private function executeQuery(PDO $pdo, string $sql, array $args = []): PDOStatement {
        $s = $pdo->prepare($sql);
        $s->execute($args);
        return $s;
    }

    private function inTransaction(callable $work) {
        $pdo = $this->pdo();
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->beginTransaction();
        try {
            $result = $work($pdo);
            $pdo->commit();
            return $result;
        }
        catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private function actor(PDO $pdo, int $user, string $role, int $division, bool $lock = false): void {
        if (!in_array($role, ['DivisionalCoordinator', 'DivisionalTreasurer'], true) || $user < 1 || $division < 1) throw new RuntimeException('Access denied.');
        $row = $this->executeQuery($pdo, "SELECT user_id FROM User WHERE user_id=? AND role=? AND division_id=? AND status='Active'" . ($lock?' FOR UPDATE': ''), [$user, $role, $division])->fetchColumn();
        if (!$row) throw new RuntimeException('Your active account is outside this inspection scope.');
    }

    private function club(PDO $pdo, int $division, int $club, bool $lock = true): object {
        $r = $this->executeQuery($pdo, "SELECT club_id,club_name,status FROM Club WHERE club_id=? AND division_id=?" . ($lock?' FOR UPDATE': ''), [$club, $division])->fetch();
        if (!$r) throw new RuntimeException('Club is outside your division.');
        return $r;
    }

    private function header(PDO $pdo, int $division, int $id, bool $lock = false): object {
        $r = $this->executeQuery($pdo, "SELECT q.*,c.club_name,c.status AS club_status,d.division_name,CONCAT_WS(' ',u.first_name,u.last_name) AS coordinator_name FROM quantityinspection q JOIN Club c ON c.club_id=q.club_id AND c.division_id=q.division_id JOIN Division d ON d.division_id=q.division_id JOIN User u ON u.user_id=q.created_by WHERE q.inspection_id=? AND q.division_id=?" . ($lock?' FOR UPDATE': ''), [$id, $division])->fetch();
        if (!$r) throw new RuntimeException('Inspection not found in your division.');
        return $r;
    }

    private function lockHeader(PDO $pdo, int $division, int $id): object {
        // Match the ordinary dispatch order: lock club before its stock.
        $r = $this->executeQuery($pdo, 'SELECT club_id FROM quantityinspection WHERE inspection_id=? AND division_id=?', [$id, $division])->fetchColumn();
        if (!$r) throw new RuntimeException('Inspection not found in your division.');
        $this->club($pdo, $division, (int) $r);
        return $this->header($pdo, $division, $id, true);
    }

    private function items(PDO $pdo, int $id, bool $lock = false): array {
        return $this->executeQuery($pdo, 'SELECT * FROM quantityinspectionitem WHERE inspection_id=? ORDER BY catalog_item_id' . ($lock?' FOR UPDATE': ''), [$id])->fetchAll();
    }

    private function inventory(PDO $pdo, int $club, bool $lock = false): array {
        // All recorded catalogue rows (including zero), never registration-only/discovered assets.
        return $this->executeQuery($pdo, "SELECT s.stock_id,s.catalog_item_id,s.quantity,s.inspection_revision,c.item_name,c.sku,c.unit FROM AssetStock s FORCE INDEX (idx_owner) STRAIGHT_JOIN AssetCatalogItem c ON c.catalog_item_id=s.catalog_item_id WHERE s.owner_level='Club' AND s.owner_id=? ORDER BY s.catalog_item_id" . ($lock?' FOR UPDATE': ''), [$club])->fetchAll();
    }

    private function fresh(PDO $pdo, object $h, array $items): bool {
        return QuantityInspectionRules::sameInventory($items, $this->inventory($pdo, (int) $h->club_id, true));
    }

    private function audit(PDO $pdo, int $user, int $id, string $action, string $details): void {
        $this->executeQuery($pdo, "INSERT INTO AuditLog (actor_user_id,action_type,target_entity,target_id,details) VALUES (?,?,'QuantityInspection',?,?)", [$user, $action, $id, $details]);
    }

    public function listing(int $user, string $role, int $division): array {
        $pdo = $this->pdo();
        $this->actor($pdo, $user, $role, $division);
        $visible = $role === 'DivisionalTreasurer'?" AND q.status<>'Draft' AND q.submitted_at IS NOT NULL": '';
        $rows = $this->executeQuery($pdo, "SELECT q.*,c.club_name,(SELECT COUNT(*) FROM quantityinspectionitem i WHERE i.inspection_id=q.inspection_id) AS item_count FROM quantityinspection q JOIN Club c ON c.club_id=q.club_id AND c.division_id=q.division_id WHERE q.division_id=? $visible ORDER BY q.created_at DESC,q.inspection_id DESC", [$division])->fetchAll();
        $clubs = $role === 'DivisionalCoordinator'?$this->executeQuery($pdo, "SELECT c.club_id,c.club_name,c.club_code FROM Club c WHERE c.division_id=? AND c.status IN ('Active','Flagged') AND NOT EXISTS (SELECT 1 FROM quantityinspection q WHERE q.active_club_id=c.club_id) ORDER BY c.club_name", [$division])->fetchAll(): [];
        return ['inspections' => $rows, 'clubs' => $clubs];
    }

    public function detail(int $user, string $role, int $division, int $id): array {
        // One consistent snapshot for the report, stock amounts and journal.
        return $this->inTransaction(function (PDO $pdo) use ($user, $role, $division, $id) {
            $this->actor($pdo, $user, $role, $division);
            $h = $this->header($pdo, $division, $id);
            if ($role === 'DivisionalTreasurer' && $h->submitted_at === null) throw new RuntimeException('Draft reports are not available to the Treasurer.');
            $items = $this->items($pdo, $id);
            $stale = !QuantityInspectionRules::sameInventory($items, $this->inventory($pdo, (int) $h->club_id));
            $stock = $this->executeQuery($pdo, "SELECT catalog_item_id,quantity FROM AssetStock WHERE owner_level='Divisional' AND owner_id=?", [$division])->fetchAll();
            $available = [];
            foreach ($stock as $r) $available[(int) $r->catalog_item_id] = (int) $r->quantity;
            $journal = $this->executeQuery($pdo, "SELECT j.*,i.item_name,i.sku,CONCAT_WS(' ',u.first_name,u.last_name) AS actor_name FROM quantityinspectiondistribution j JOIN quantityinspectionitem i ON i.item_id=j.item_id JOIN User u ON u.user_id=j.distributed_by WHERE i.inspection_id=? ORDER BY j.distribution_id", [$id])->fetchAll();
            $logs = $this->executeQuery($pdo, "SELECT a.action_type,a.details,a.timestamp,CONCAT_WS(' ',u.first_name,u.last_name) AS actor_name FROM AuditLog a JOIN User u ON u.user_id=a.actor_user_id WHERE a.target_entity='QuantityInspection' AND a.target_id=? ORDER BY a.log_id", [$id])->fetchAll();
            return ['inspection' => $h, 'items' => $items, 'available' => $available, 'journal' => $journal, 'logs' => $logs, 'stale' => $stale];
        });
    }

    public function create(int $user, int $division, int $club, string $date): int {
        QuantityInspectionRules::date($date);
        return $this->inTransaction(function (PDO $pdo) use ($user, $division, $club, $date) {
            $this->actor($pdo, $user, 'DivisionalCoordinator', $division, true);
            $c = $this->club($pdo, $division, $club);
            if (!in_array($c->status, ['Active', 'Flagged'], true)) throw new RuntimeException('Select an active or flagged club.');
            if ($this->executeQuery($pdo, 'SELECT inspection_id FROM quantityinspection WHERE active_club_id=? FOR UPDATE', [$club])->fetchColumn()) throw new RuntimeException('This club already has an open quantity inspection.');
            $rows = $this->inventory($pdo, $club, true);
            foreach ($rows as $r) if ((int) $r->quantity < 0) throw new RuntimeException('Invalid negative recorded stock. Contact the inventory administrator.');
            $this->executeQuery($pdo, "INSERT INTO quantityinspection (club_id,division_id,created_by,inspection_date,status,active_club_id,created_at) VALUES (?,?,?,?,'Draft',?,NOW())", [$club, $division, $user, $date, $club]);
            $id = (int) $pdo->lastInsertId();
            foreach ($rows as $r) $this->executeQuery($pdo, "INSERT INTO quantityinspectionitem (inspection_id,catalog_item_id,stock_id,stock_revision,item_name,sku,unit,book_quantity) VALUES (?,?,?,?,?,?,?,?)", [$id, $r->catalog_item_id, $r->stock_id, $r->inspection_revision, $r->item_name, $r->sku, $r->unit, $r->quantity]);
            $this->audit($pdo, $user, $id, 'QuantityInspectionCreated', 'Recorded catalogue types: ' . count($rows));
            return $id;
        });
    }

    public function validateItem(int $user, int $division, int $id, int $item, int $physical, int $version, $notes = null): void {
        QuantityInspectionRules::quantity($physical);
        $notes = QuantityInspectionRules::notes($notes);
        $this->inTransaction(function (PDO $pdo) use ($user, $division, $id, $item, $physical, $version, $notes) {
            $this->actor($pdo, $user, 'DivisionalCoordinator', $division, true);
            $h = $this->lockHeader($pdo, $division, $id);
            if ($h->status !== 'Draft') throw new RuntimeException('Submitted observations are locked.');
            $c = $this->club($pdo, $division, (int) $h->club_id);
            if (!in_array($c->status, ['Active', 'Flagged'], true)) throw new RuntimeException('Club is no longer eligible.');
            $rows = $this->items($pdo, $id, true);
            if (!$this->fresh($pdo, $h, $rows)) throw new RuntimeException('Inventory changed. Cancel this draft and create a fresh inspection.');
            $r = $this->executeQuery($pdo, 'SELECT * FROM quantityinspectionitem WHERE inspection_id=? AND item_id=? FOR UPDATE', [$id, $item])->fetch();
            if (!$r || (int) $r->version !== $version) throw new RuntimeException('This item has changed. Reload and validate again.');
            $this->executeQuery($pdo, 'UPDATE quantityinspectionitem SET physical_quantity=?,additional_notes=?,validated_by=?,validated_at=NOW(),version=version+1 WHERE item_id=?', [$physical, $notes, $user, $item]);
            $this->audit($pdo, $user, $id, 'QuantityItemValidated', "Item {$item}; previous physical " . ($r->physical_quantity ?? 'not recorded') . "; physical {$physical}; recorded {$r->book_quantity}; notes " . (($r->additional_notes ?? null) === $notes?'unchanged.': 'updated.'));
        });
    }

    public function submit(int $user, int $division, int $id, array $versions): void {
        $this->inTransaction(function (PDO $pdo) use ($user, $division, $id, $versions) {
            $this->actor($pdo, $user, 'DivisionalCoordinator', $division, true);
            $h = $this->lockHeader($pdo, $division, $id);
            if ($h->status !== 'Draft') throw new RuntimeException('This report has already been submitted or cancelled.');
            $c = $this->club($pdo, $division, (int) $h->club_id);
            if (!in_array($c->status, ['Active', 'Flagged'], true)) throw new RuntimeException('Club is no longer eligible.');
            $items = $this->items($pdo, $id, true);
            if (!$this->fresh($pdo, $h, $items)) throw new RuntimeException('Inventory changed. Cancel this draft and create a fresh inspection.');
            if (count($versions) !== count($items)) throw new RuntimeException('Reload the report and validate every item.');
            $remaining = 0;
            foreach ($items as $r) {
                if ($r->validated_at === null || $r->validated_by === null || $r->physical_quantity === null || !isset($versions[$r->item_id]) || QuantityInspectionRules::quantity($versions[$r->item_id]) !== (int) $r->version) throw new RuntimeException('Validate every asset and reload if observations changed.');
                $remaining += QuantityInspectionRules::shortage((int) $r->book_quantity, (int) $r->physical_quantity);
            }
            $status = QuantityInspectionRules::status($remaining, 0);
            $this->executeQuery($pdo, 'UPDATE quantityinspection SET status=?,submitted_at=NOW(),submitted_by=?,active_club_id=?,completed_at=IF(?=\'Completed\',NOW(),NULL) WHERE inspection_id=?', [$status, $user, $status === 'Completed'?null: $h->club_id, $status, $id]);
            $this->audit($pdo, $user, $id, 'QuantityInspectionSubmitted', "Report submitted; shortage units {$remaining}; {$status}.");
        });
    }

    public function distribute(int $user, int $division, int $id, int $item, int $version, int $shownQuantity): void {
        $this->inTransaction(function (PDO $pdo) use ($user, $division, $id, $item, $version, $shownQuantity) {
            $this->actor($pdo, $user, 'DivisionalTreasurer', $division, true);
            $h = $this->lockHeader($pdo, $division, $id);
            if (!in_array($h->status, ['AwaitingDistribution', 'PartiallyDistributed'], true)) throw new RuntimeException('This report is not awaiting distribution.');
            $c = $this->club($pdo, $division, (int) $h->club_id);
            if (!in_array($c->status, ['Active', 'Flagged'], true)) throw new RuntimeException('Club is no longer eligible.');
            $items = $this->items($pdo, $id, true);
            if (!$this->fresh($pdo, $h, $items)) throw new RuntimeException('Recorded club inventory changed after inspection. Ask the Coordinator to close this stale report and verify again.');
            $r = null;
            foreach ($items as $candidate) if ((int) $candidate->item_id === $item) $r = $candidate;
            if (!$r || (int) $r->version !== $version || $r->physical_quantity === null || $r->validated_at === null) throw new RuntimeException('Invalid or already updated item. Reload the report.');
            $remaining = QuantityInspectionRules::remaining((int) $r->book_quantity, (int) $r->physical_quantity, (int) $r->distributed_quantity);
            $stock = $this->executeQuery($pdo, "SELECT stock_id,quantity FROM AssetStock WHERE owner_level='Divisional' AND owner_id=? AND catalog_item_id=? FOR UPDATE", [$division, $r->catalog_item_id])->fetch();
            $before = $stock?(int) $stock->quantity: 0;
            $amount = QuantityInspectionRules::supply($remaining, $before);
            if ($amount < 1 || $amount !== $shownQuantity) throw new RuntimeException('Available stock or remaining gap changed. Reload before confirming physical distribution.');
            // Only replacement stock leaves the division; the club book quantity/entitlement is unchanged.
            $updated = $this->executeQuery($pdo, 'UPDATE AssetStock SET quantity=quantity-? WHERE stock_id=? AND quantity>=?', [$amount, $stock->stock_id, $amount]);
            if ($updated->rowCount() !== 1) throw new RuntimeException('Insufficient divisional stock.');
            $this->executeQuery($pdo, 'INSERT INTO quantityinspectiondistribution (item_id,distributed_by,source_stock_id,quantity,stock_before,stock_after,item_version,distributed_at) VALUES (?,?,?,?,?,?,?,NOW())', [$item, $user, $stock->stock_id, $amount, $before, $before-$amount, $version]);
            $this->executeQuery($pdo, 'UPDATE quantityinspectionitem SET distributed_quantity=distributed_quantity+?,version=version+1 WHERE item_id=?', [$amount, $item]);
            $all = $this->items($pdo, $id, true);
            $left = 0;
            $supplied = 0;
            foreach ($all as $x) {
                $left += QuantityInspectionRules::remaining((int) $x->book_quantity, (int) $x->physical_quantity, (int) $x->distributed_quantity);
                $supplied += (int) $x->distributed_quantity;
            }
            $status = QuantityInspectionRules::status($left, $supplied);
            $this->executeQuery($pdo, "UPDATE quantityinspection SET status=?,active_club_id=?,completed_at=IF(?='Completed',NOW(),NULL) WHERE inspection_id=?", [$status, $status === 'Completed'?null: $h->club_id, $status, $id]);
            $this->audit($pdo, $user, $id, 'QuantityInspectionReplenished', "Item {$item}; distributed {$amount}; division stock {$before} to " . ($before-$amount) . "; remaining shortage units {$left}.");
        });
    }

    public function cancel(int $user, int $division, int $id, string $reason): void {
        $reason = trim($reason);
        if ($reason === '' || preg_match_all('/./us', $reason) > 500 || !preg_match('//u', $reason)) throw new InvalidArgumentException('Enter a cancellation reason (1–500 characters).');
        $this->inTransaction(function (PDO $pdo) use ($user, $division, $id, $reason) {
            $this->actor($pdo, $user, 'DivisionalCoordinator', $division, true);
            $h = $this->lockHeader($pdo, $division, $id);
            $draft = $h->status === 'Draft';
            $open = in_array($h->status, ['AwaitingDistribution', 'PartiallyDistributed'], true);
            $c = $this->club($pdo, $division, (int) $h->club_id);
            if (!$draft && (!$open || ($this->fresh($pdo, $h, $this->items($pdo, $id, true)) && in_array($c->status, ['Active', 'Flagged'], true)))) throw new RuntimeException('Only a draft, stale open report or ineligible club report can be closed.');
            $this->executeQuery($pdo, "UPDATE quantityinspection SET status='Cancelled',active_club_id=NULL,cancelled_by=?,cancelled_at=NOW(),cancel_reason=? WHERE inspection_id=?", [$user, $reason, $id]);
            $this->audit($pdo, $user, $id, 'QuantityInspectionCancelled', 'Closed without reversing any previous distributions.');
        });
    }

    public function movementHistory(int $user, int $division, ?int $catalog): array {
        $pdo = $this->pdo();
        $this->actor($pdo, $user, 'DivisionalTreasurer', $division);
        $args = [$division];
        if ($catalog !== null) $args[] = $catalog;
        return $this->executeQuery($pdo, "SELECT j.*,i.item_name,i.sku,i.unit,q.inspection_id,c.club_name,CONCAT_WS(' ',u.first_name,u.last_name) AS actor_name FROM quantityinspectiondistribution j JOIN quantityinspectionitem i ON i.item_id=j.item_id JOIN quantityinspection q ON q.inspection_id=i.inspection_id JOIN Club c ON c.club_id=q.club_id AND c.division_id=q.division_id JOIN User u ON u.user_id=j.distributed_by WHERE q.division_id=?" . ($catalog !== null?' AND i.catalog_item_id=?': '') . ' ORDER BY j.distribution_id DESC', $args)->fetchAll();
    }
}
