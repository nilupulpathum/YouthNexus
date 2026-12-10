<?php
require_once __DIR__.'/../core/ClubAssetReceiptRules.php';
require_once __DIR__.'/ClubAssetCancellationModel.php';

class ClubAssetReceiptModel extends Model {
    public static function actor(PDO $pdo,int $user,string $role,int $scope,bool $lock=false): void {
        if (!in_array($role,['DivisionalTreasurer','ClubTreasurer','ClubPresident','ClubSecretary'],true) || $scope<1) throw new RuntimeException('Access denied.');
        $column=$role==='DivisionalTreasurer'?'division_id':'club_id';
        $q=$pdo->prepare("SELECT user_id FROM User WHERE user_id=? AND role=? AND status='Active' AND $column=?".($lock?' FOR UPDATE':''));
        $q->execute([$user,$role,$scope]);
        if (!$q->fetch()) throw new RuntimeException('Your officer assignment is no longer valid.');
    }
    private static function append(PDO $pdo,int $id,int $user,string $type,?int $qty,?int $prior,?int $related,?int $request,?string $token,?string $reason,string $date,string $notes,array $proof): void {
        if (!$pdo->inTransaction()) throw new LogicException('Receipt events require a transaction.');
        ClubAssetReceiptRules::proof($proof);
        $q=$pdo->prepare('INSERT INTO clubassetreceiptevent (transfer_id,actor_user_id,event_type,quantity,previous_received,related_event_id,request_id,dispatch_token,dispatch_marker,reason_code,verified_date,notes,evidence_mime,evidence_hash,evidence_size,evidence_data) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $q->execute([$id,$user,$type,$qty,$prior,$related,$request,$token,$type==='Dispatch'?$id:null,$reason,$date,$notes,$proof['mime'],$proof['hash'],$proof['size'],$proof['data']]);
    }
    /** Called only inside the existing divisional dispatch transaction. */
    public static function recordDispatch(PDO $pdo,int $id,int $user,int $quantity,?int $request,string $token,string $notes,array $proof): void {
        self::append($pdo,$id,$user,'Dispatch',$quantity,null,null,$request,ClubAssetReceiptRules::token($token),null,date('Y-m-d'),$notes,$proof);
    }
    private function transfer(int $id,int $scope,string $role,bool $lock=false) {
        $side=$role==='DivisionalTreasurer'?'t.from_owner_id':'t.to_owner_id';
        // Current club/division relationship must match original dispatch; no cross-scope access.
        $t=$this->single("SELECT t.*,c.club_name,c.status AS club_status,d.division_name,i.item_name,i.unit FROM AssetTransfer t JOIN Club c ON c.club_id=t.to_owner_id AND c.division_id=t.from_owner_id JOIN Division d ON d.division_id=t.from_owner_id JOIN AssetCatalogItem i ON i.catalog_item_id=t.catalog_item_id WHERE t.transfer_id=? AND t.from_owner_level='Divisional' AND t.to_owner_level='Club' AND $side=?".($lock?' FOR UPDATE':''),[$id,$scope]);
        if (!$t) throw new RuntimeException('Delivery not found in your scope.');
        return $t;
    }
    private function events(int $id,bool $lock=false): array {
        return $this->resultSet('SELECT event_id,transfer_id,actor_user_id,event_type,quantity,previous_received,related_event_id,request_id,reason_code,verified_date,notes,evidence_mime,evidence_hash,evidence_size,created_at FROM clubassetreceiptevent WHERE transfer_id=? ORDER BY event_id'.($lock?' FOR UPDATE':''),[$id]);
    }
    public function listing(int $user,int $scope,string $role): array {
        self::actor(Database::getInstance()->getConnection(),$user,$role,$scope);
        $side=$role==='DivisionalTreasurer'?'t.from_owner_id':'t.to_owner_id';
        return $this->resultSet("SELECT t.transfer_id,t.quantity,t.status,t.transfer_date,c.club_name,d.division_name,i.item_name,i.unit,
            (SELECT COUNT(*) FROM clubassetreceiptevent e WHERE e.dispatch_marker=t.transfer_id) AS managed,
            (SELECT COALESCE(SUM(e.quantity),0) FROM clubassetreceiptevent e WHERE e.transfer_id=t.transfer_id AND e.event_type='Receipt') AS received,
            (SELECT e.event_type FROM clubassetreceiptevent e WHERE e.transfer_id=t.transfer_id ORDER BY e.event_id DESC LIMIT 1) AS latest_event,
            (SELECT x.action FROM clubassetcancellationevent x WHERE x.transfer_id=t.transfer_id ORDER BY x.event_id DESC LIMIT 1) AS cancellation_action
            FROM AssetTransfer t JOIN Club c ON c.club_id=t.to_owner_id AND c.division_id=t.from_owner_id JOIN Division d ON d.division_id=t.from_owner_id JOIN AssetCatalogItem i ON i.catalog_item_id=t.catalog_item_id WHERE t.from_owner_level='Divisional' AND t.to_owner_level='Club' AND $side=? ORDER BY (t.status='In-Transit') DESC,t.transfer_id DESC",[$scope]);
    }
    public function details(int $id,int $user,int $scope,string $role): array {
        self::actor(Database::getInstance()->getConnection(),$user,$role,$scope);
        $t=$this->transfer($id,$scope,$role);
        $events=$this->events($id);
        return ['transfer'=>$t,'events'=>$events,'state'=>$events?ClubAssetReceiptRules::state((int)$t->quantity,$events):null,'cancellationAction'=>ClubAssetCancellationModel::latest(Database::getInstance()->getConnection(),$id)];
    }
    public function evidence(int $id,int $event,int $user,int $scope,string $role) {
        self::actor(Database::getInstance()->getConnection(),$user,$role,$scope);
        $this->transfer($id,$scope,$role);
        $row=$this->single('SELECT evidence_mime,evidence_hash,evidence_size,evidence_data FROM clubassetreceiptevent WHERE transfer_id=? AND event_id=?',[$id,$event]);
        if (!$row) throw new RuntimeException('Evidence not found.');
        ClubAssetReceiptRules::proof(['mime'=>$row->evidence_mime,'hash'=>$row->evidence_hash,'size'=>(int)$row->evidence_size,'data'=>$row->evidence_data]);
        return $row;
    }
    public function update(int $id,int $user,int $scope,string $role,int $version,string $type,?int $qty,string $reason,string $date,string $notes,array $proof): void {
        if (($role==='DivisionalTreasurer' && $type!=='Response') || ($role==='ClubTreasurer' && !in_array($type,['Observation','Reject','Accept','Receipt'],true)) || !in_array($role,['DivisionalTreasurer','ClubTreasurer'],true)) throw new RuntimeException('Action not allowed for your role.');
        $notes=ClubFundEvidence::text($notes,500); $date=ClubAssetReceiptRules::date($date); ClubAssetReceiptRules::proof($proof);
        $pdo=Database::getInstance()->getConnection(); $pdo->beginTransaction();
        try {
            self::actor($pdo,$user,$role,$scope,true);
            $t=$this->transfer($id,$scope,$role,true);
            if ($t->status!=='In-Transit' || $t->club_status!=='Active') throw new RuntimeException('This transfer is not awaiting receipt for an active club.');
            if ($date<$t->transfer_date) throw new InvalidArgumentException('Verification date cannot precede dispatch.');
            $s=ClubAssetReceiptRules::state((int)$t->quantity,$this->events($id,true));
            if (ClubAssetCancellationRules::held(ClubAssetCancellationModel::latest($pdo,$id,true))) throw new RuntimeException('A deletion request is pending or approved. Receipts and discrepancy actions are held until it is withdrawn or rejected.');
            if ($version!==$s['version']) throw new RuntimeException('This delivery has changed. Refresh before submitting another action.');
            ClubAssetReceiptRules::transition($s,$type,$qty,$reason);
            self::append($pdo,$id,$user,$type,$qty,$type==='Receipt'?$s['received']:null,$version,null,null,in_array($type,['Observation','Reject'],true)?$reason:null,$date,$notes,$proof);
            if ($type==='Receipt') {
                $this->query("INSERT INTO AssetStock (catalog_item_id,owner_level,owner_id,quantity,allocated_quantity) VALUES (?,'Club',?,?,?) ON DUPLICATE KEY UPDATE quantity=quantity+VALUES(quantity),allocated_quantity=allocated_quantity+VALUES(allocated_quantity),updated_at=CURRENT_TIMESTAMP",[$t->catalog_item_id,$t->to_owner_id,$qty,$qty]);
                if ($qty===$s['remaining'] && $this->query("UPDATE AssetTransfer SET status='Completed' WHERE transfer_id=? AND status='In-Transit'",[$id])->rowCount()!==1) throw new RuntimeException('Transfer status changed.');
            }
            $this->query("INSERT INTO AuditLog (actor_user_id,action_type,target_entity,target_id,details) VALUES (?,?,'AssetTransfer',?,?)",[$user,'ClubAsset'.$type,$id,$type==='Receipt'?"Verified $qty units; cumulative ".($s['received']+$qty)." of {$t->quantity}.":'Evidence recorded; no stock posted.']);
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
}
