<?php
require_once __DIR__.'/../core/ClubFundCancellationRules.php';
require_once __DIR__.'/ClubFundReconciliationModel.php';
class ClubFundCancellationModel extends Model {
    private function officer(int $user,int $scope,string $role,bool $lock=false): void {
        if(!in_array($role,['DivisionalTreasurer','DivisionalCoordinator','ClubTreasurer'],true)||$scope<1) throw new RuntimeException('Invalid officer role.');
        $column=$role==='ClubTreasurer'?'club_id':'division_id';
        if(!$this->single("SELECT user_id FROM User WHERE user_id=? AND role=? AND status='Active' AND $column=?".($lock?' FOR UPDATE':''),[$user,$role,$scope])) throw new RuntimeException('Your officer assignment is no longer valid.');
    }
    private function fund(int $id,int $scope,string $role,bool $lock=false): object {
        $filter=$role==='ClubTreasurer'?'f.to_id':'f.from_id';
        $f=$this->single("SELECT f.*,c.club_name,c.status AS club_status,d.division_name,EXISTS(SELECT 1 FROM AuditLog a WHERE a.target_entity='FundAllocation' AND a.target_id=f.allocation_id AND a.action_type='ClubFundDispatched') AS managed_dispatch FROM FundAllocation f JOIN Club c ON c.club_id=f.to_id AND c.division_id=f.from_id JOIN Division d ON d.division_id=f.from_id WHERE f.allocation_id=? AND f.from_level='Divisional' AND f.to_level='Club' AND $filter=?".($lock?' FOR UPDATE':''),[$id,$scope]);
        if(!$f) throw new RuntimeException('Allocation not found in your scope.'); return $f;
    }
    private function history(int $id,bool $lock=false): array {
        return $this->resultSet('SELECT event_id,allocation_id,actor_user_id,actor_role,action,reconciliation_version,related_event_id,settlement_mode,returned_amount,bank_reference,bank_date,notes,evidence_mime,evidence_hash,evidence_size,reversal_entry_id,created_at FROM clubfundcancellationevent WHERE allocation_id=? ORDER BY event_id'.($lock?' FOR UPDATE':''),[$id]);
    }
    private function recon(int $id,bool $lock=false): array {
        $events=$this->resultSet('SELECT event_id,allocation_id,event_type,amount,related_event_id,bank_date,bank_reference,evidence_mime FROM ClubFundReconciliation WHERE allocation_id=? ORDER BY event_id'.($lock?' FOR UPDATE':''),[$id]);
        return ClubFundReconciliationModel::summarize($events)+['events'=>$events];
    }
    public function listing(int $user,int $scope,string $role): array {
        $this->officer($user,$scope,$role); $filter=$role==='ClubTreasurer'?'f.to_id':'f.from_id';
        return $this->resultSet("SELECT f.allocation_id,f.reference_no,f.amount,f.status,c.club_name,x.action FROM FundAllocation f JOIN Club c ON c.club_id=f.to_id AND c.division_id=f.from_id LEFT JOIN clubfundcancellationevent x ON x.event_id=(SELECT MAX(event_id) FROM clubfundcancellationevent WHERE allocation_id=f.allocation_id) WHERE f.from_level='Divisional' AND f.to_level='Club' AND $filter=? AND (x.event_id IS NOT NULL OR (f.status='Processing' AND ?='DivisionalTreasurer' AND EXISTS(SELECT 1 FROM AuditLog WHERE target_entity='FundAllocation' AND target_id=f.allocation_id AND action_type='ClubFundDispatched'))) ORDER BY f.allocation_id DESC",[$scope,$role]);
    }
    public function details(int $id,int $user,int $scope,string $role): array {
        $this->officer($user,$scope,$role); $f=$this->fund($id,$scope,$role);$history=$this->history($id);$r=$this->recon($id);
        return ['fund'=>$f,'history'=>$history,'cancel'=>ClubFundCancellationRules::state($history),'recon'=>$r];
    }
    public function evidence(int $id,int $event,int $user,int $scope,string $role,bool $original=false): object {
        $this->officer($user,$scope,$role);$this->fund($id,$scope,$role);
        $table=$original?'ClubFundReconciliation':'clubfundcancellationevent';
        $e=$this->single("SELECT evidence_mime,evidence_hash,evidence_size,evidence_data FROM $table WHERE allocation_id=? AND event_id=?",[$id,$event]);
        if(!$e||!$e->evidence_mime) throw new RuntimeException('Evidence not available.');
        ClubAssetReceiptRules::proof(['mime'=>$e->evidence_mime,'hash'=>$e->evidence_hash,'size'=>(int)$e->evidence_size,'data'=>$e->evidence_data]);return $e;
    }
    public function update(int $id,int $user,int $scope,string $role,int $version,int $rv,string $action,string $notes,?array $proof,bool $attested,array $settlement=[]): void {
        $notes=ClubFundEvidence::text($notes,500); if(strlen($notes)<5) throw new InvalidArgumentException('Provide a specific explanation.');
        $proofRequired=in_array($action,['Request','Confirm','Execute'],true);
        if($proofRequired){if(!$proof||!$attested) throw new InvalidArgumentException('Bank evidence and attestation required.');ClubAssetReceiptRules::proof($proof);}elseif($proof!==null)throw new InvalidArgumentException('Unexpected evidence.');
        if($action==='Approve'&&!$attested)throw new InvalidArgumentException('Independent review attestation required.');
        $pdo=Database::getInstance()->getConnection();$pdo->beginTransaction();
        try {
            $this->officer($user,$scope,$role,true);$f=$this->fund($id,$scope,$role,true); // serialize with receipt and payment writers
            $r=$this->recon($id,true);$s=ClubFundCancellationRules::state($this->history($id,true));
            if(!ClubFundCancellationRules::eligible($f,$r))throw new RuntimeException('Only evidenced Processing allocations without club ledger credit are eligible.');
            if($version!==$s['version']||$rv!==$r['version']||(ClubFundCancellationRules::held($s['action'])&&$rv!==(int)$s['request']->reconciliation_version))throw new RuntimeException('Allocation or cancellation changed. Refresh.');
            ClubFundCancellationRules::authorize($s,$action,$role,$user);
            $entries=$this->resultSet('SELECT e.*,l.owner_type,l.owner_level,l.owner_id,l.status AS ledger_status,l.current_balance FROM LedgerEntry e JOIN Ledger l ON l.ledger_id=e.ledger_id WHERE e.allocation_id=? FOR UPDATE',[$id]);
            $entry=ClubFundCancellationRules::sourceEntry($f,$entries);
            if(!$this->single("SELECT bank_account_id FROM BankAccount WHERE bank_account_id=? AND owner_level='Divisional' AND owner_id=? FOR UPDATE",[$f->source_bank_account_id,$f->from_id]) || !$this->single("SELECT bank_account_id FROM BankAccount WHERE bank_account_id=? AND owner_level='Club' AND owner_id=? FOR UPDATE",[$f->recipient_bank_account_id,$f->to_id])) throw new RuntimeException('Original bank account ownership does not match allocation.');
            if($this->single("SELECT log_id FROM AuditLog WHERE target_entity='FundAllocation' AND target_id=? AND action_type='ClubFundReceived' LIMIT 1 FOR UPDATE",[$id])) throw new RuntimeException('A club credit has already been recorded.');
            if($this->single('SELECT entry_id FROM LedgerEntry WHERE reversal_of_entry_id=? FOR UPDATE',[$entry->entry_id]))throw new RuntimeException('Commitment already reversed.');
            if($this->single("SELECT void_request_id FROM VoidRequest WHERE entry_id=? AND status='Pending' FOR UPDATE",[$entry->entry_id]))throw new RuntimeException('A ledger void request is pending.');
            $mode=$returned=$ref=$date=$key=$reversal=null;
            if($action==='Request') {
                [$mode,$returned,$ref,$date]=ClubFundCancellationRules::settlement($settlement['mode']??'',$settlement['amount']??'',$settlement['reference']??'',$settlement['date']??'',$r);
            }
            if($action==='Execute'){
                $req=$s['request']; [$mode,$returned,$ref,$date]=ClubFundCancellationRules::settlement($req->settlement_mode,(string)$req->returned_amount,$req->bank_reference,$req->bank_date,$r);
                // Reject reused external settlement references (one consolidated bank case per cancellation).
                $key=ClubFundEvidence::referenceKey('cancellation',(int)$f->source_bank_account_id,$ref);
                if($this->single('SELECT event_id FROM clubfundcancellationevent WHERE settlement_key=? FOR UPDATE',[$key]))throw new RuntimeException('Settlement reference already used.');
                $this->query("INSERT INTO LedgerEntry (ledger_id,amount,type,category,description,status,reconciled,created_by,date,allocation_id,reversal_of_entry_id) VALUES (?,?,'Income','Allocation Reversal',?,'Approved',0,?,CURDATE(),?,?)",[$entry->ledger_id,$f->amount,'Cancellation reversal of '.$f->reference_no,$user,$id,$entry->entry_id]);
                $reversal=(int)$this->lastInsertId();if($reversal<1)throw new RuntimeException('Reversal entry missing.');
                if($this->query("UPDATE Ledger SET current_balance=current_balance+CAST(? AS DECIMAL(15,2)) WHERE ledger_id=? AND status='Active' AND current_balance<=9999999999999.99-CAST(? AS DECIMAL(15,2))",[$f->amount,$entry->ledger_id,$f->amount])->rowCount()!==1)throw new RuntimeException('Unable to restore division ledger balance.');
                if($this->query("UPDATE FundAllocation SET status='Failed' WHERE allocation_id=? AND status='Processing'",[$id])->rowCount()!==1)throw new RuntimeException('Allocation state changed.');
                // Preserve original issue, response and evidence. Close outstanding issues explicitly as cancelled, not received.
                $this->query("UPDATE DivisionReceiptIssue SET status='Resolved',resolution=?,resolved_by=?,resolved_at=NOW() WHERE allocation_id=? AND status<>'Resolved'",['Closed by independently approved fund cancellation; no club ledger credit.',$user,$id]);
            }
            $this->query('INSERT INTO clubfundcancellationevent (allocation_id,actor_user_id,actor_role,action,reconciliation_version,related_event_id,first_marker,settlement_mode,returned_amount,bank_reference,bank_date,settlement_key,notes,evidence_mime,evidence_hash,evidence_size,evidence_data,reversal_entry_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[$id,$user,$role,$action,$rv,$version?:null,$version?null:$id,$mode,$returned,$ref,$date,$key,$notes,$proof['mime']??null,$proof['hash']??null,$proof['size']??null,$proof['data']??null,$reversal]);
            $this->query("INSERT INTO AuditLog (actor_user_id,action_type,target_entity,target_id,details) VALUES (?,?,'FundAllocation',?,?)",[$user,'ClubFundCancellation'.$action,$id,$action==='Execute'?'Approved cancellation; original commitment reversed once. No bank action or club ledger credit.':'Cancellation decision; no ledger change.']);
            $recipients=$this->resultSet("SELECT user_id FROM User WHERE status='Active' AND user_id<>? AND ((division_id=? AND role IN ('DivisionalTreasurer','DivisionalCoordinator')) OR (club_id=? AND role='ClubTreasurer'))",[$user,$f->from_id,$f->to_id]);
            foreach($recipients as $u)$this->query("INSERT INTO Notification (recipient_id,type,message,related_entity_type,related_entity_id,read_status) VALUES (?,'FundAllocation',?,'FundAllocation',?,0)",[$u->user_id,$f->reference_no.': '.ClubFundCancellationRules::label($action),$id]);
            $pdo->commit();
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
}
