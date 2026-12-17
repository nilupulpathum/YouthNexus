<?php
require_once __DIR__ . '/../core/ClubFundEvidence.php';
require_once __DIR__ . '/../core/ClubAssetReceiptRules.php';
/** Evidence-based reconciliation, Divisional -> Club only. All writers lock the allocation. */
class ClubFundReconciliationModel extends Model {
    private function transaction(callable $callback): void {
        $pdo=Database::getInstance()->getConnection(); $pdo->beginTransaction();
        try { $callback(); $pdo->commit(); }
        catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
    private function allocation(int $id,int $user,int $scope,bool $sender,bool $lock=false): object {
        $role=$sender?'DivisionalTreasurer':'ClubTreasurer'; $scopeColumn=$sender?'division_id':'club_id';
        if (!$this->single("SELECT user_id FROM User WHERE user_id=? AND role=? AND status='Active' AND $scopeColumn=?".($lock?' FOR UPDATE':''),[$user,$role,$scope])) throw new RuntimeException('Your officer assignment is no longer valid.');
        $filter=$sender?'f.from_id':'f.to_id';
        $row=$this->single("SELECT f.*,c.club_name,c.status AS club_status,d.division_name,rb.bank_name AS recipient_bank_name,RIGHT(rb.account_number,4) AS recipient_last4,
            EXISTS(SELECT 1 FROM AuditLog a WHERE a.target_entity='FundAllocation' AND a.target_id=f.allocation_id AND a.action_type='ClubFundDispatched') AS managed_dispatch
            FROM FundAllocation f JOIN Club c ON c.club_id=f.to_id AND c.division_id=f.from_id JOIN Division d ON d.division_id=f.from_id
            LEFT JOIN BankAccount rb ON rb.bank_account_id=f.recipient_bank_account_id
            WHERE f.allocation_id=? AND f.from_level='Divisional' AND f.to_level='Club' AND $filter=?".($lock?' FOR UPDATE':''),[$id,$scope]);
        if (!$row) throw new RuntimeException('Allocation not available in your scope.');
        return $row;
    }
    private function cancellationAction(int $id,bool $lock=false): ?string {
        $row=$this->single('SELECT action FROM clubfundcancellationevent WHERE allocation_id=? ORDER BY event_id DESC LIMIT 1'.($lock?' FOR UPDATE':''),[$id]);
        return $row?$row->action:null;
    }
    private function ensureProcessing(object $f): void {
        if (in_array($this->cancellationAction((int)$f->allocation_id,true),['Request','Confirm','Approve'],true)) throw new RuntimeException('Fund reconciliation is held for cancellation review.');
        if ($f->status!=='Processing' || !(int)$f->managed_dispatch || !in_array($f->club_status,['Active','Flagged'],true)) throw new RuntimeException('This allocation is not eligible for receipt reconciliation.');
        if (!(int)$f->source_bank_account_id || !(int)$f->recipient_bank_account_id) throw new RuntimeException('Allocation bank accounts are missing. Contact an administrator.');
    }
    private function events(int $id,bool $lock=false): array {
        return $this->resultSet('SELECT event_id,allocation_id,issue_id,related_event_id,event_type,amount,bank_reference,bank_date,reason_code,notes,evidence_mime,evidence_hash,evidence_size,actor_user_id,created_at FROM ClubFundReconciliation WHERE allocation_id=? ORDER BY event_id'.($lock?' FOR UPDATE':''),[$id]);
    }
    private function currentIssue(int $id,bool $lock=false): ?object {
        // Existing issues are retained, including pre-6.5 records. Refuse ambiguous multiple open issues.
        $rows=$this->resultSet("SELECT * FROM DivisionReceiptIssue WHERE allocation_id=? AND status<>'Resolved' ORDER BY issue_id DESC".($lock?' FOR UPDATE':''),[$id]);
        if (count($rows)>1) throw new RuntimeException('Multiple unresolved issues exist. Contact an administrator.');
        return $rows[0]??null;
    }
    public static function summarize(array $events): array {
        $payments=[]; $last=null; $observed=null; $accepted=null; $receipt=null;
        foreach ($events as $event) {
            $last=$event;
            if (in_array($event->event_type,['Payment','Supplement'],true)) $payments[(int)$event->event_id]=['original'=>$event,'effective'=>$event];
            elseif ($event->event_type==='Correction') {
                $key=(int)$event->related_event_id;
                if (!isset($payments[$key])) throw new RuntimeException('Payment correction history is invalid.');
                $payments[$key]['effective']=$event;
            } elseif (in_array($event->event_type,['Observation','Reject','Accept','Receipt'],true)) {
                $observed=$event;
                $accepted=$event->event_type==='Accept'?$event:null;
                if ($event->event_type==='Receipt') $receipt=$event;
            }
        }
        $paid=0;
        foreach ($payments as $p) $paid+=ClubFundEvidence::cents((string)$p['effective']->amount);
        return ['payments'=>$payments,'paid'=>$paid,'last'=>$last,'observed'=>$observed,'accepted'=>$accepted,'receipt'=>$receipt,'version'=>(int)($last->event_id??0)];
    }
    private function state(object $f,bool $lock=false): array {
        $id=(int)$f->allocation_id; $events=$this->events($id,$lock); $summary=self::summarize($events); $issue=$this->currentIssue($id,$lock);
        $issueEvent=null;
        if ($issue) foreach ($events as $event) if ((int)$event->issue_id===(int)$issue->issue_id && in_array($event->event_type,['Observation','Reject','Response'],true)) $issueEvent=$event;
        $cancel=$this->cancellationAction($id,$lock);
        return $summary+['cancellation'=>$cancel,'events'=>$events,'issue'=>$issue,'issueEvent'=>$issueEvent,'expected'=>ClubFundEvidence::cents((string)$f->amount),'active'=>!in_array($cancel,['Request','Confirm','Approve'],true) && $f->status==='Processing' && (int)$f->managed_dispatch && in_array($f->club_status,['Active','Flagged'],true)];
    }
    public function details(int $id,int $user,int $scope,bool $sender): array {
        $f=$this->allocation($id,$user,$scope,$sender);
        return ['fund'=>$f,'state'=>$this->state($f)];
    }
    private function version(array $state,int $version): void {
        if ($state['version']!==$version) throw new RuntimeException('This reconciliation has changed. Refresh the page before recording another action.');
    }
    private function add(object $f,int $user,string $type,array $data=[]): int {
        $pdo=Database::getInstance()->getConnection();
        if (!$pdo->inTransaction()) throw new LogicException('Evidence must be recorded in the allocation transaction.');
        $proof=$data['proof']??null;
        if ($proof!==null) ClubAssetReceiptRules::proof($proof);
        $values=[(int)$f->allocation_id,$data['issue_id']??null,$data['related']??null,$type,$data['amount']??null,$data['reference']??null,$data['key']??null,$data['date']??null,$data['reason']??null,$data['notes']??null,$proof['mime']??null,$proof['hash']??null,$proof['size']??null,$proof['data']??null,$user];
        $stmt=$pdo->prepare('INSERT INTO ClubFundReconciliation (allocation_id,issue_id,related_event_id,event_type,amount,bank_reference,reference_key,bank_date,reason_code,notes,evidence_mime,evidence_hash,evidence_size,evidence_data,actor_user_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($values as $i=>$value) $stmt->bindValue($i+1,$value,$value===null?PDO::PARAM_NULL:($i===13?PDO::PARAM_LOB:(is_int($value)?PDO::PARAM_INT:PDO::PARAM_STR)));
        try { $stmt->execute(); }
        catch (PDOException $e) { if ((int)($e->errorInfo[1]??0)===1062) throw new InvalidArgumentException('This bank reference has already been used for this account. Check the recorded payment or receipt.'); throw $e; }
        $event=(int)$pdo->lastInsertId();
        $this->query("INSERT INTO AuditLog (actor_user_id,action_type,target_entity,target_id,details) VALUES (?,?,'FundAllocation',?,?)",[$user,'ClubFundReconcile'.$type,(int)$f->allocation_id,'Reconciliation event #'.$event.' recorded; evidence retained.']);
        return $event;
    }
    private function paymentAllowed(array $s): void {
        if (($s['issue']->status??null)==='Responded' || $s['accepted']) throw new RuntimeException('The club must reject the current response or report a new discrepancy before payment records can change.');
    }
    private function addPayment(object $f,int $user,array $s,array $payment,int $correction=0,string $notes=''): void {
        $this->paymentAllowed($s);
        $amount=ClubFundEvidence::cents($payment['amount']);
        $reference=ClubFundEvidence::reference($payment['reference']);
        $date=ClubFundEvidence::bankDate($payment['date']);
        if ($correction) {
            $prior=$s['payments'][$correction]??null;
            if (!$prior) throw new InvalidArgumentException('Select an existing payment record to correct.');
            if ($reference!==$prior['original']->bank_reference || $date!==$prior['original']->bank_date) throw new InvalidArgumentException('A correction must retain the original bank reference and date.');
            $old=ClubFundEvidence::cents((string)$prior['effective']->amount);
            if ($amount===$old) throw new InvalidArgumentException('The corrected amount must differ from the current recorded amount.');
            if ($s['paid']-$old+$amount>$s['expected']) throw new InvalidArgumentException('Corrected payment total exceeds the allocation.');
            $this->add($f,$user,'Correction',['related'=>$correction,'amount'=>$payment['amount'],'reference'=>$reference,'date'=>$date,'notes'=>ClubFundEvidence::text($notes,500),'proof'=>$payment['proof'],'issue_id'=>$s['issue']->issue_id??null]);
        } else {
            if ($s['payments']) {
                $first=reset($s['payments']);
                if ($date<(string)$first['original']->bank_date) throw new InvalidArgumentException('A supplementary payment cannot predate the initial bank payment.');
            }
            if ($s['paid']+$amount>$s['expected']) throw new InvalidArgumentException('Recorded payments would exceed the allocation. Investigate or correct the original payment record before recording a supplement.');
            $this->add($f,$user,$s['payments']?'Supplement':'Payment',['amount'=>$payment['amount'],'reference'=>$reference,'date'=>$date,'key'=>ClubFundEvidence::referenceKey('sender',(int)$f->source_bank_account_id,$reference),'proof'=>$payment['proof'],'notes'=>$notes?:null,'issue_id'=>$s['issue']->issue_id??null]);
        }
    }
    /** Invoked inside the original dispatch transaction, after its existing ledger entry and audit. */
    public function recordInitial(int $id,int $user,int $division,array $payment): void {
        $f=$this->allocation($id,$user,$division,true,true); $this->ensureProcessing($f); $s=$this->state($f,true);
        if ($s['events'] || $s['issue']) throw new RuntimeException('Initial payment has already been recorded.');
        $this->addPayment($f,$user,$s,$payment);
    }
    public function recordPayment(int $id,int $user,int $division,int $version,array $payment,int $correction,string $notes): void {
        $this->transaction(function()use($id,$user,$division,$version,$payment,$correction,$notes){
            $f=$this->allocation($id,$user,$division,true,true); $this->ensureProcessing($f); $s=$this->state($f,true); $this->version($s,$version);
            $this->addPayment($f,$user,$s,$payment,$correction,$notes);
        });
    }
    private function verifyFullReceipt(array $s,int $actual,string $date): void {
        if ($actual!==$s['expected'] || $s['paid']!==$s['expected']) throw new RuntimeException('Full recorded payment and verified receipt amounts must match the allocation.');
        foreach ($s['payments'] as $p) if ($date<(string)$p['effective']->bank_date) throw new InvalidArgumentException('Receipt verification cannot predate a recorded payment.');
    }
    public const REASONS=['Underpayment','Overpayment','NotReceived','BankDelay','WrongAccount','IncorrectInformation','Other'];
    public const RESPONSES=['SupplementRecorded','PaymentRecordCorrected','BankInvestigation','RecordsChecked','Other'];
    public function report(int $id,int $user,int $club,int $version,string $action,string $amount,string $reference,string $date,string $reason,string $notes,array $proof): void {
        $actual=ClubFundEvidence::cents($amount,true); $reference=ClubFundEvidence::reference($reference,$actual===0); $date=ClubFundEvidence::bankDate($date); $notes=ClubFundEvidence::text($notes,500);
        if (!in_array($action,['report','reject','accept'],true)) throw new InvalidArgumentException('Invalid action.');
        $this->transaction(function()use($id,$user,$club,$version,$action,$actual,$reference,$date,$reason,$notes,$proof){
            $f=$this->allocation($id,$user,$club,false,true); $this->ensureProcessing($f); $s=$this->state($f,true); $this->version($s,$version); $issue=$s['issue'];
            if ($action==='accept') {
                if (!$issue || $issue->status!=='Responded' || ($s['issueEvent']->event_type??'')!=='Response') throw new RuntimeException('A structured sender response is required before acceptance.');
                $this->verifyFullReceipt($s,$actual,$date);
                $this->add($f,$user,'Accept',['issue_id'=>(int)$issue->issue_id,'related'=>(int)$s['issueEvent']->event_id,'amount'=>ClubFundEvidence::decimal($actual),'reference'=>$reference,'date'=>$date,'notes'=>$notes,'proof'=>$proof]);
                $this->query("UPDATE DivisionReceiptIssue SET status='Resolved',resolution=?,resolved_by=?,resolved_at=NOW() WHERE issue_id=? AND status='Responded'",[$notes,$user,$issue->issue_id]);
                return;
            }
            if (!in_array($reason,self::REASONS,true)) throw new InvalidArgumentException('Select a discrepancy reason.');
            if ($actual===0 && !in_array($reason,['NotReceived','BankDelay','WrongAccount','Other'],true)) throw new InvalidArgumentException('Select a reason consistent with no receipt.');
            if (($reason==='Underpayment' && !($actual>0 && $actual<$s['expected'])) || ($reason==='Overpayment' && $actual<=$s['expected']) || ($reason==='NotReceived' && $actual!==0)) throw new InvalidArgumentException('The discrepancy type does not match the reported amount.');
            if ($action==='reject') {
                if (!$issue || $issue->status!=='Responded') throw new RuntimeException('There is no sender response awaiting your decision.');
                // Preserve even an old text-only response before clearing it for a new round.
                if (($s['issueEvent']->event_type??'')!=='Response' && $issue->sender_response) {
                    if (!(int)$issue->responded_by) throw new RuntimeException('Legacy response has no recorded officer. Ask an administrator to review this issue.');
                    $this->add($f,(int)$issue->responded_by,'Response',['issue_id'=>(int)$issue->issue_id,'notes'=>$issue->sender_response,'reason'=>'LegacyResponse']);
                }
                $this->query("UPDATE DivisionReceiptIssue SET status='Open',sender_response=NULL,responded_by=NULL,responded_at=NULL,resolution=NULL,resolved_by=NULL,resolved_at=NULL WHERE issue_id=? AND status='Responded'",[$issue->issue_id]);
                $type='Reject'; $issueId=(int)$issue->issue_id;
            } else {
                if ($issue && ($issue->status!=='Open' || $s['issueEvent'])) throw new RuntimeException('An issue is already in progress. Review its status.');
                if ($issue) { $issueId=(int)$issue->issue_id; } // enrich old open issue, keep original reason
                else { $this->query('INSERT INTO DivisionReceiptIssue (allocation_id,reason,opened_by) VALUES (?,?,?)',[$id,$notes,$user]); $issueId=(int)$this->lastInsertId(); }
                $type='Observation';
            }
            $this->add($f,$user,$type,['issue_id'=>$issueId,'amount'=>ClubFundEvidence::decimal($actual),'reference'=>$reference?:null,'date'=>$date,'reason'=>$reason,'notes'=>$notes,'proof'=>$proof]);
        });
    }
    public function respond(int $id,int $user,int $division,int $version,string $action,string $notes): void {
        if (!in_array($action,self::RESPONSES,true)) throw new InvalidArgumentException('Select a corrective action.');
        $notes=ClubFundEvidence::text($notes,500);
        $this->transaction(function()use($id,$user,$division,$version,$action,$notes){
            $f=$this->allocation($id,$user,$division,true,true); $this->ensureProcessing($f); $s=$this->state($f,true); $this->version($s,$version); $issue=$s['issue'];
            if (!$issue || $issue->status!=='Open' || !in_array($s['issueEvent']->event_type??'',['Observation','Reject'],true)) throw new RuntimeException('The club must record a structured discrepancy first.');
            if ($action==='SupplementRecorded' && !array_filter($s['events'],static fn($e)=>$e->event_type==='Supplement' && (int)$e->issue_id===(int)$issue->issue_id)) throw new InvalidArgumentException('Record the supplementary payment with evidence first.');
            if ($action==='PaymentRecordCorrected' && !array_filter($s['events'],static fn($e)=>$e->event_type==='Correction' && (int)$e->issue_id===(int)$issue->issue_id)) throw new InvalidArgumentException('Record the payment correction with evidence first.');
            $this->add($f,$user,'Response',['issue_id'=>(int)$issue->issue_id,'related'=>(int)$s['issueEvent']->event_id,'reason'=>$action,'notes'=>$notes]);
            $this->query("UPDATE DivisionReceiptIssue SET status='Responded',sender_response=?,responded_by=?,responded_at=NOW() WHERE issue_id=? AND status='Open'",[$notes,$user,$issue->issue_id]);
        });
    }
    /** Called in the existing ledger receipt transaction; throws before any money is credited. */
    public function recordReceipt(int $id,int $user,int $club,int $version,string $amount,string $reference,string $date,?array $proof,int $acceptedId): array {
        $f=$this->allocation($id,$user,$club,false,true); $this->ensureProcessing($f); $s=$this->state($f,true); $this->version($s,$version);
        if ($s['issue'] || $s['receipt'] || $s['paid']!==$s['expected']) throw new RuntimeException('Full evidenced payment and no unresolved receipt issues are required.');
        if ($acceptedId) {
            $accepted=$s['accepted'];
            if (!$accepted || (int)$accepted->event_id!==$acceptedId || !$accepted->evidence_mime || $proof!==null) throw new RuntimeException('The accepted receipt evidence is no longer current.');
            $amount=(string)$accepted->amount; $reference=(string)$accepted->bank_reference; $date=(string)$accepted->bank_date;
        } elseif (!$proof) throw new InvalidArgumentException('Attach receiving evidence.');
        $actual=ClubFundEvidence::cents($amount); $reference=ClubFundEvidence::reference($reference); $date=ClubFundEvidence::bankDate($date);
        $this->verifyFullReceipt($s,$actual,$date);
        $this->add($f,$user,'Receipt',['related'=>$acceptedId?:null,'issue_id'=>$acceptedId?(int)$s['accepted']->issue_id:null,'amount'=>ClubFundEvidence::decimal($actual),'reference'=>$reference,'date'=>$date,'key'=>ClubFundEvidence::referenceKey('recipient',(int)$f->recipient_bank_account_id,$reference),'proof'=>$proof]);
        return [$actual,$reference];
    }
    public function evidence(int $allocationId,int $eventId,int $user,int $scope,bool $sender): object {
        $this->allocation($allocationId,$user,$scope,$sender);
        $row=$this->single('SELECT evidence_mime,evidence_hash,evidence_size,evidence_data FROM ClubFundReconciliation WHERE allocation_id=? AND event_id=? AND evidence_data IS NOT NULL',[$allocationId,$eventId]);
        if (!$row || !in_array($row->evidence_mime,['application/pdf','image/jpeg','image/png'],true) || strlen($row->evidence_data)!==(int)$row->evidence_size || !hash_equals($row->evidence_hash,hash('sha256',$row->evidence_data))) throw new RuntimeException('Evidence not available.');
        return $row;
    }
}
