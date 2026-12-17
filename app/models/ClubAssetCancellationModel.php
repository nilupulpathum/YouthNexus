<?php
require_once __DIR__.'/../core/ClubAssetCancellationRules.php';

class ClubAssetCancellationModel extends Model {
    private function officer(int $user,int $division,string $role,bool $lock=false): void {
        if ($division<1 || !in_array($role,['DivisionalTreasurer','DivisionalCoordinator'],true) || !$this->single("SELECT user_id FROM User WHERE user_id=? AND role=? AND status='Active' AND division_id=?".($lock?' FOR UPDATE':''),[$user,$role,$division])) throw new RuntimeException('Your divisional officer assignment is not valid.');
    }
    private function transfer(int $id,int $division,bool $lock=false) {
        $t=$this->single("SELECT t.*,c.club_name,c.status AS club_status,d.division_name,i.item_name,i.unit FROM AssetTransfer t JOIN Club c ON c.club_id=t.to_owner_id AND c.division_id=t.from_owner_id JOIN Division d ON d.division_id=t.from_owner_id JOIN AssetCatalogItem i ON i.catalog_item_id=t.catalog_item_id WHERE t.transfer_id=? AND t.from_owner_level='Divisional' AND t.to_owner_level='Club' AND t.from_owner_id=?".($lock?' FOR UPDATE':''),[$id,$division]);
        if (!$t) throw new RuntimeException('Transfer not found in your division.');
        return $t;
    }
    private function history(int $id,bool $lock=false): array {
        return $this->resultSet('SELECT event_id,transfer_id,actor_user_id,action,receipt_version,related_event_id,notes,evidence_mime,evidence_hash,evidence_size,created_at FROM clubassetcancellationevent WHERE transfer_id=? ORDER BY event_id'.($lock?' FOR UPDATE':''),[$id]);
    }
    private function receipts($t,bool $lock=false): array {
        $events=$this->resultSet('SELECT event_id,transfer_id,actor_user_id,event_type,quantity,previous_received,related_event_id,request_id,reason_code,verified_date,notes,evidence_mime,evidence_hash,evidence_size,created_at FROM clubassetreceiptevent WHERE transfer_id=? ORDER BY event_id'.($lock?' FOR UPDATE':''),[$t->transfer_id]);
        return ['receipt'=>$events?ClubAssetReceiptRules::state((int)$t->quantity,$events):null,'dispatch'=>$events[0]??null];
    }
    public static function latest(PDO $pdo,int $id,bool $lock=false): ?string {
        $q=$pdo->prepare('SELECT action FROM clubassetcancellationevent WHERE transfer_id=? ORDER BY event_id DESC LIMIT 1'.($lock?' FOR UPDATE':''));
        $q->execute([$id]); $row=$q->fetch(); return $row?$row->action:null;
    }
    public function listing(int $user,int $division,string $role): array {
        $this->officer($user,$division,$role);
        return $this->resultSet("SELECT t.transfer_id,t.quantity,t.status,c.club_name,i.item_name,i.unit,i.category,e.action,e.created_at FROM AssetTransfer t JOIN Club c ON c.club_id=t.to_owner_id AND c.division_id=t.from_owner_id JOIN AssetCatalogItem i ON i.catalog_item_id=t.catalog_item_id JOIN clubassetcancellationevent e ON e.event_id=(SELECT MAX(x.event_id) FROM clubassetcancellationevent x WHERE x.transfer_id=t.transfer_id) WHERE t.from_owner_level='Divisional' AND t.to_owner_level='Club' AND t.from_owner_id=? ORDER BY (e.action='Request') DESC,(e.action='Approve') DESC,e.event_id DESC",[$division]);
    }
    public function details(int $id,int $user,int $division,string $role): array {
        $this->officer($user,$division,$role); $t=$this->transfer($id,$division); $history=$this->history($id);
        $s=ClubAssetCancellationRules::state($history);
        return ['transfer'=>$t,'history'=>$history,'cancellation'=>$s]+$this->receipts($t);
    }
    public function evidence(int $id,int $event,int $user,int $division,string $role,bool $dispatch=false) {
        $this->officer($user,$division,$role); $this->transfer($id,$division);
        $table=$dispatch?'clubassetreceiptevent':'clubassetcancellationevent';
        $row=$this->single("SELECT evidence_mime,evidence_hash,evidence_size,evidence_data FROM $table WHERE transfer_id=? AND event_id=?".($dispatch?" AND event_type='Dispatch'":''),[$id,$event]);
        if (!$row || !$row->evidence_mime) throw new RuntimeException('Evidence not available.');
        ClubAssetReceiptRules::proof(['mime'=>$row->evidence_mime,'hash'=>$row->evidence_hash,'size'=>(int)$row->evidence_size,'data'=>$row->evidence_data]);
        return $row;
    }
    public function update(int $id,int $user,int $division,string $role,int $version,int $receiptVersion,string $action,string $notes,?array $proof,bool $attested): void {
        if (!in_array($action,['Request','Approve','Reject','Withdraw','Execute'],true)) throw new InvalidArgumentException('Invalid deletion action.');
        $notes=ClubFundEvidence::text($notes,500);
        if (strlen($notes)<5) throw new InvalidArgumentException('Provide a specific reason or review remark.');
        $requiresProof=in_array($action,['Request','Execute'],true);
        if ($requiresProof) { if (!$attested || !$proof) throw new InvalidArgumentException('Confirm the physical stock and attach evidence.'); ClubAssetReceiptRules::proof($proof); }
        elseif ($proof!==null) throw new InvalidArgumentException('Unexpected evidence.');
        if ($action==='Approve' && !$attested) throw new InvalidArgumentException('Confirm the independent evidence review.');
        $pdo=Database::getInstance()->getConnection(); $pdo->beginTransaction();
        try {
            $this->officer($user,$division,$role,true);
            // Same transfer row lock as receipt posting; serialization is per delivery.
            $t=$this->transfer($id,$division,true);
            $r=$this->receipts($t,true); $s=ClubAssetCancellationRules::state($this->history($id,true));
            if (!ClubAssetCancellationRules::eligible($t,$r['receipt'])) throw new RuntimeException('Only an unreceived managed dispatch without receipt discrepancies can be deleted. Use a controlled return/reconciliation for other cases.');
            if ($version!==$s['version'] || $receiptVersion!==$r['receipt']['version'] || (ClubAssetCancellationRules::held($s['action']) && $receiptVersion!==$s['receipt_version'])) throw new RuntimeException('Delivery or deletion request changed. Refresh before continuing.');
            ClubAssetCancellationRules::transition($s['action'],$action);
            ClubAssetCancellationRules::authorize($role,$action,$user,$s['requester'],$s['approver']);
            if ($action==='Execute') {
                $stock=$this->single("SELECT stock_id,quantity FROM AssetStock WHERE catalog_item_id=? AND owner_level='Divisional' AND owner_id=? FOR UPDATE",[$t->catalog_item_id,$division]);
                if (!$stock || (int)$stock->quantity<0 || (int)$stock->quantity>2147483647-(int)$t->quantity) throw new RuntimeException('Source stock is missing or the restoration would overflow.');
                if ($this->query('UPDATE AssetStock SET quantity = quantity + ? WHERE stock_id = ?',[(int)$t->quantity,$stock->stock_id])->rowCount()!==1) throw new RuntimeException('Unable to restore divisional stock.');
                if ($this->query("UPDATE AssetTransfer SET status='Cancelled' WHERE transfer_id=? AND status='In-Transit'",[$id])->rowCount()!==1) throw new RuntimeException('Transfer status changed.');
            }
            $this->query('INSERT INTO clubassetcancellationevent (transfer_id,actor_user_id,action,receipt_version,related_event_id,first_marker,notes,evidence_mime,evidence_hash,evidence_size,evidence_data) VALUES (?,?,?,?,?,?,?,?,?,?,?)',[$id,$user,$action,$receiptVersion,$version?:null,$version?null:$id,$notes,$proof['mime']??null,$proof['hash']??null,$proof['size']??null,$proof['data']??null]);
            $this->query("INSERT INTO AuditLog (actor_user_id,action_type,target_entity,target_id,details) VALUES (?,?,'AssetTransfer',?,?)",[$user,'ClubAssetCancellation'.$action,$id,$action==='Execute'?"Approved cancellation executed; restored {$t->quantity} units to division; club stock unchanged.":'Deletion workflow decision; no stock posted.']);
            // In-app event notifications only. No email, no scheduling.
            $message='TRF-'.str_pad((string)$id,4,'0',STR_PAD_LEFT).': '.ClubAssetCancellationRules::label($action).'.';
            $recipients=$this->resultSet("SELECT user_id FROM User WHERE status='Active' AND user_id<>? AND ((division_id=? AND role IN ('DivisionalCoordinator','DivisionalTreasurer')) OR (club_id=? AND role IN ('ClubTreasurer','ClubPresident','ClubSecretary')))",[$user,$division,$t->to_owner_id]);
            foreach($recipients as $recipient) $this->query("INSERT INTO Notification (recipient_id,type,message,related_entity_type,related_entity_id,read_status) VALUES (?,'AssetTransfer',?,'AssetTransfer',?,0)",[$recipient->user_id,$message,$id]);
            $pdo->commit();
        } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
}
