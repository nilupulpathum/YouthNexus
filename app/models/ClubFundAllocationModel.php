<?php
/** Divisional -> Club only; legacy completed transfers are never replayed. */
class ClubFundAllocationModel extends Model {
    private function transaction(callable $operation): mixed {
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try { $result = $operation(); $pdo->commit(); return $result; }
        catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
    private function audit(int $user, string $action, int $id, string $notes): void {
        $this->query("INSERT INTO AuditLog (actor_user_id,action_type,target_entity,target_id,details) VALUES (?,?,'FundAllocation',?,?)",[$user,$action,$id,$notes]);
    }
    private function clubActor(int $user, int $club, bool $lock = true): object {
        $row = $this->single("SELECT c.club_id,c.division_id,c.club_name FROM User u JOIN Club c ON c.club_id=u.club_id WHERE u.user_id=? AND u.role='ClubTreasurer' AND u.status='Active' AND c.club_id=? AND c.status IN ('Active','Flagged')".($lock?' FOR UPDATE':''),[$user,$club]);
        if (!$row) throw new RuntimeException('Your club assignment is no longer valid.');
        return $row;
    }
    private function cents(string $amount): int {
        if (!preg_match('/^([0-9]{1,13})(?:\.([0-9]{1,2}))?$/D',trim($amount),$m)) throw new InvalidArgumentException('Enter a valid amount with at most two decimal places.');
        $c=(int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
        if ($c<=0) throw new InvalidArgumentException('Enter a positive amount.');
        return $c;
    }
    private function text(string $value, int $max): string {
        $value=trim($value);
        if ($value==='' || strlen($value)>$max) throw new InvalidArgumentException('Provide the required text within the displayed length limit.');
        return $value;
    }
    public function records(int $user,int $club): array {
        $c=$this->clubActor($user,$club,false);
        return $this->resultSet("SELECT f.*, (SELECT action FROM clubfundcancellationevent WHERE allocation_id=f.allocation_id ORDER BY event_id DESC LIMIT 1) AS cancellation_action, (SELECT details FROM AuditLog WHERE target_entity='FundAllocation' AND target_id=f.allocation_id AND action_type='ClubFundRequestRejected' ORDER BY log_id DESC LIMIT 1) AS rejection_reason, EXISTS(SELECT 1 FROM AuditLog WHERE target_entity='FundAllocation' AND target_id=f.allocation_id AND action_type='ClubFundDispatched') AS managed_dispatch, rb.bank_name AS recipient_bank_name, RIGHT(rb.account_number,4) AS recipient_last4 FROM FundAllocation f LEFT JOIN BankAccount rb ON rb.bank_account_id=f.recipient_bank_account_id WHERE f.from_level='Divisional' AND f.from_id=? AND f.to_level='Club' AND f.to_id=? ORDER BY f.allocation_id DESC",[$c->division_id,$club]);
    }
    public function request(int $user,int $club,string $amount,string $category,string $purpose,string $method): void {
        $this->cents($amount); $category=$this->text($category,100); $purpose=$this->text($purpose,2000);
        if (!in_array($method,['RTGS','ChequeSLIPS'],true)) throw new InvalidArgumentException('Select a valid method.');
        $this->transaction(function() use($user,$club,$amount,$category,$purpose,$method) {
            $c=$this->clubActor($user,$club);
            $source=$this->single("SELECT bank_account_id FROM BankAccount WHERE owner_level='Divisional' AND owner_id=? AND status='Active' AND verification_status='Verified' ORDER BY bank_account_id LIMIT 1 FOR UPDATE",[$c->division_id]);
            $recipient=$this->single("SELECT bank_account_id FROM BankAccount WHERE owner_level='Club' AND owner_id=? AND status='Active' AND verification_status='Verified' ORDER BY created_at DESC,bank_account_id DESC LIMIT 1 FOR UPDATE",[$club]);
            if (!$source || !$recipient) throw new RuntimeException('Active division and verified club accounts are required. Contact your divisional treasurer.');
            $ref='REQ-'.strtoupper(bin2hex(random_bytes(12)));
            $this->query("INSERT INTO FundAllocation (from_level,from_id,to_level,to_id,source_bank_account_id,recipient_bank_account_id,amount,fund_category,transfer_date,reference_no,disbursement_method,purpose_description,status,authorized_by) VALUES ('Divisional',?,'Club',?,?,?,?,?,CURDATE(),?,?,?,'PendingApproval',?)",[$c->division_id,$club,$source->bank_account_id,$recipient->bank_account_id,trim($amount),$category,$ref,$method,$purpose,$user]);
            $this->audit($user,'ClubFundRequested',(int)$this->lastInsertId(),'Club fund request submitted; no ledger entry.');
        });
    }
    private function dispatch(int $id,?int $club,?int $division): object {
        $sql="SELECT f.* FROM FundAllocation f JOIN Club c ON c.club_id=f.to_id AND c.division_id=f.from_id WHERE f.allocation_id=? AND f.from_level='Divisional' AND f.to_level='Club' AND f.status='Processing' AND EXISTS(SELECT 1 FROM AuditLog WHERE target_entity='FundAllocation' AND target_id=f.allocation_id AND action_type='ClubFundDispatched')";
        $args=[$id]; if ($club!==null) { $sql.=' AND f.to_id=?'; $args[]=$club; } if ($division!==null) { $sql.=' AND f.from_id=?'; $args[]=$division; }
        $f=$this->single($sql.' FOR UPDATE',$args);
        if (!$f) throw new RuntimeException('This allocation is not awaiting receipt in your scope.');
        return $f;
    }
    public function receive(int $user,int $club,int $id,string $amount,string $reference,string $date,?array $proof,int $version,int $acceptedId=0): void {
        $this->transaction(function() use($user,$club,$id,$amount,$reference,$date,$proof,$version,$acceptedId) {
            $c=$this->clubActor($user,$club); $f=$this->dispatch($id,$club,(int)$c->division_id);
            [$actual,$reference]=(new ClubFundReconciliationModel())->recordReceipt($id,$user,$club,$version,$amount,$reference,$date,$proof,$acceptedId);
            $entries=$this->resultSet("SELECT e.*,l.owner_type,l.owner_level,l.owner_id FROM LedgerEntry e JOIN Ledger l ON l.ledger_id=e.ledger_id WHERE e.allocation_id=? FOR UPDATE",[$id]);
            if (count($entries)!==1 || $entries[0]->type!=='Expense' || $entries[0]->status!=='Approved' || $entries[0]->owner_type!=='Division' || $entries[0]->owner_level!=='Divisional' || (int)$entries[0]->owner_id!==(int)$f->from_id || $entries[0]->reversal_of_entry_id!==null || $entries[0]->void_request_id!==null || $this->cents((string)$entries[0]->amount)!==$actual) throw new RuntimeException('Sender ledger does not match the allocation. Contact an administrator.');
            $l=$this->single("SELECT * FROM Ledger WHERE owner_type='Club' AND owner_id=? FOR UPDATE",[$club]);
            if (!$l) { $this->query("INSERT INTO Ledger (owner_type,owner_level,owner_id,current_balance,status) VALUES ('Club','Club',?,0,'Active')",[$club]); $lid=(int)$this->lastInsertId(); }
            else { if ($l->owner_level!=='Club' || $l->status!=='Active') throw new RuntimeException('An active club ledger is required.'); $lid=(int)$l->ledger_id; }
            $this->query("INSERT INTO LedgerEntry (ledger_id,amount,type,category,description,status,reconciled,created_by,date,allocation_id) VALUES (?,?,'Income',?,?,'Approved',0,?,CURDATE(),?)",[$lid,$f->amount,$f->fund_category ?: 'Club Allocation','Confirmed receipt from division ('.$f->reference_no.'); bank reference: '.$reference,$user,$id]);
            if ($this->query("UPDATE Ledger SET current_balance=current_balance+CAST(? AS DECIMAL(15,2)) WHERE ledger_id=? AND status='Active'",[$f->amount,$lid])->rowCount()!==1 || $this->query("UPDATE FundAllocation SET status='Completed' WHERE allocation_id=? AND status='Processing'",[$id])->rowCount()!==1) throw new RuntimeException('Receipt changed; no credit posted.');
            $this->audit($user,'ClubFundReceived',$id,'Club ledger credited. Bank reference: '.$reference);
        });
    }
    public function issues(int $scope,bool $sender): array {
        return $this->resultSet("SELECT i.*, f.reference_no AS reference,f.allocation_id,c.club_name FROM DivisionReceiptIssue i JOIN FundAllocation f ON f.allocation_id=i.allocation_id JOIN Club c ON c.club_id=f.to_id AND c.division_id=f.from_id WHERE f.from_level='Divisional' AND f.to_level='Club' AND ".($sender?'f.from_id':'f.to_id')."=? ORDER BY i.issue_id DESC",[$scope]);
    }
}
