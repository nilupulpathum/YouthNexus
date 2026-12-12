<?php
// In-memory PDO substitute: executes real PHP model branches, not MariaDB SQL.
// Never loads app configuration or connects to any database.
if (PHP_SAPI!=='cli') { http_response_code(403); exit(1); }
error_reporting(E_ALL); ini_set('display_errors','1');
class Database {
    private static $one;
    public $pdo;
    public static function getInstance(){ return self::$one??=new self; }
    function __construct(){ $this->pdo=new MockPDO65; }
    function getConnection(){ return $this->pdo; }
}
class MockStatement65 extends PDOStatement {
    private $db,$sql,$bound=[],$rows=[],$count=0;
    public function __construct($db,$sql){$this->db=$db;$this->sql=$sql;}
    public function bindValue(string|int $param,mixed $value,int $type=PDO::PARAM_STR):bool{$this->bound[$param]=$value;return true;}
    public function execute(?array $params=null):bool{if($params===null){ksort($this->bound);$params=array_values($this->bound);}[$this->rows,$this->count]=$this->db->run($this->sql,$params);return true;}
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0):mixed{return array_shift($this->rows)??false;}
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args):array{return $this->rows;}
    public function rowCount():int{return $this->count;}
}
class MockPDO65 extends PDO {
    public array $events=[],$issues=[],$audits=[],$funds=[],$entries=[],$ledgers=[],$cancellations=[];
    public bool $failCancelAudit=false;
    public $last=0; private $backup=null;
    public function __construct(){}
    public function prepare(string $query,array $options=[]):PDOStatement|false{return new MockStatement65($this,$query);}
    public function beginTransaction():bool{$this->backup=serialize([$this->events,$this->issues,$this->audits,$this->funds,$this->entries,$this->ledgers,$this->last,$this->cancellations]);return true;}
    public function inTransaction():bool{return $this->backup!==null;}
    public function commit():bool{$this->backup=null;return true;}
    public function rollBack():bool{[$this->events,$this->issues,$this->audits,$this->funds,$this->entries,$this->ledgers,$this->last,$this->cancellations]=unserialize($this->backup);$this->backup=null;return true;}
    public function lastInsertId(?string $name=null):string|false{return (string)$this->last;}
    public function run($sql,$p):array{
        if(str_starts_with($sql,'SELECT action FROM clubfundcancellationevent')){ $rows=array_values(array_filter($this->cancellations,fn($e)=>$e->allocation_id===$p[0]));return [$rows?[end($rows)]:[],0]; }
        if(str_starts_with($sql,'SELECT event_id,allocation_id,actor_user_id,actor_role'))return [array_values(array_filter($this->cancellations,fn($e)=>$e->allocation_id===$p[0])),0];
        if(str_starts_with($sql,'SELECT event_id FROM clubfundcancellationevent WHERE settlement_key'))return [array_values(array_filter($this->cancellations,fn($e)=>$e->settlement_key===$p[0])),0];
        if(str_starts_with($sql,'SELECT entry_id FROM LedgerEntry WHERE reversal_of_entry_id'))return [array_values(array_filter($this->entries,fn($e)=>$e->reversal_of_entry_id===$p[0])),0];
        if(str_starts_with($sql,'SELECT void_request_id FROM VoidRequest'))return [[],0];
        if(str_starts_with($sql,'SELECT bank_account_id FROM BankAccount'))return [[(object)['bank_account_id'=>$p[0]]],0];
        if(str_starts_with($sql,'SELECT log_id FROM AuditLog'))return [[],0];
        if(str_starts_with($sql,'SELECT user_id FROM User WHERE status='))return [[],0];
        if(str_starts_with($sql,'INSERT INTO clubfundcancellationevent')){
            $keys=['allocation_id','actor_user_id','actor_role','action','reconciliation_version','related_event_id','first_marker','settlement_mode','returned_amount','bank_reference','bank_date','settlement_key','notes','evidence_mime','evidence_hash','evidence_size','evidence_data','reversal_entry_id'];
            $this->last=count($this->cancellations)+1;$this->cancellations[]=(object)(array_combine($keys,$p)+['event_id'=>$this->last,'created_at'=>'2026-12-10']);return [[],1];
        }
        if(str_starts_with($sql,"UPDATE FundAllocation SET status='Failed'")){$this->funds[$p[0]]->status='Failed';return [[],1];}
        if(str_starts_with($sql,"UPDATE DivisionReceiptIssue SET status='Resolved'")&&str_contains($sql,'WHERE allocation_id=')){foreach($this->issues as $i)if($i->allocation_id===$p[2]&&$i->status!=='Resolved'){$i->status='Resolved';$i->resolution=$p[0];}return [[],1];}
        if(str_starts_with($sql,'INSERT INTO LedgerEntry')&&str_contains($sql,'reversal_of_entry_id')){$this->last=1000+count($this->entries);$this->entries[]=(object)['entry_id'=>$this->last,'ledger_id'=>$p[0],'amount'=>$p[1],'type'=>'Income','allocation_id'=>$p[4],'reversal_of_entry_id'=>$p[5],'status'=>'Approved','owner_type'=>'Division','owner_level'=>'Divisional','owner_id'=>1,'void_request_id'=>null,'ledger_status'=>'Active'];return [[],1];}
        if(str_starts_with($sql,'SELECT evidence_mime,evidence_hash,evidence_size,evidence_data FROM clubfundcancellationevent'))return [array_values(array_filter($this->cancellations,fn($e)=>$e->allocation_id===$p[0]&&$e->event_id===$p[1])),0];
        if(str_starts_with($sql,'SELECT user_id FROM User')){return [(($p[0]===23 && $p[1]==='DivisionalTreasurer' && $p[2]===1)||($p[0]===9 && $p[1]==='ClubTreasurer' && $p[2]===2)||($p[0]===30 && $p[1]==='DivisionalCoordinator' && $p[2]===1))?[(object)['user_id'=>$p[0]]]:[],0];}
        if(str_starts_with($sql,'SELECT c.club_id,c.division_id,c.club_name'))return [($p===[9,2])?[(object)['club_id'=>2,'division_id'=>1,'club_name'=>'Test Club']]:[],0];
        if(str_contains($sql,'FROM FundAllocation f JOIN Club c')){
            $f=$this->funds[$p[0]]??null; if(!$f)return [[],0];
            if(str_contains($sql,"f.status='Processing'") && $f->status!=='Processing')return [[],0];
            if(str_contains($sql,'AND f.to_id=?') && $p[1]!==$f->to_id)return [[],0];
            if(str_contains($sql,'AND f.from_id=?') && end($p)!==$f->from_id)return [[],0];
            return [[$f],0];
        }
        if(str_starts_with($sql,'SELECT event_id,allocation_id'))return [array_values(array_filter($this->events,fn($e)=>$e->allocation_id===$p[0])),0];
        if(str_starts_with($sql,'SELECT * FROM DivisionReceiptIssue'))return [array_values(array_filter($this->issues,fn($i)=>$i->allocation_id===$p[0] && $i->status!=='Resolved')),0];
        if(str_starts_with($sql,'INSERT INTO ClubFundReconciliation')){
            $keys=['allocation_id','issue_id','related_event_id','event_type','amount','bank_reference','reference_key','bank_date','reason_code','notes','evidence_mime','evidence_hash','evidence_size','evidence_data','actor_user_id'];
            foreach($this->events as $e)if($p[6]!==null && $e->reference_key===$p[6]){$ex=new PDOException('Duplicate');$ex->errorInfo=['23000',1062,'Duplicate'];throw $ex;}
            $this->last=count($this->events)+1;$this->events[]=(object)(array_combine($keys,$p)+['event_id'=>$this->last,'created_at'=>'2026-12-08']);return [[],1];
        }
        if(str_starts_with($sql,'INSERT INTO AuditLog')){if($this->failCancelAudit&&$p[1]==='ClubFundCancellationExecute')throw new RuntimeException('Injected cancellation audit failure');$this->audits[]=$p;return [[],1];}
        if(str_starts_with($sql,'INSERT INTO DivisionReceiptIssue')){$this->last=count($this->issues)+1;$this->issues[$this->last]=(object)['issue_id'=>$this->last,'allocation_id'=>$p[0],'reason'=>$p[1],'opened_by'=>$p[2],'status'=>'Open','sender_response'=>null,'responded_by'=>null];return [[],1];}
        if(str_starts_with($sql,'UPDATE DivisionReceiptIssue SET')){
            if(str_contains($sql,"status='Resolved'")){$i=$this->issues[$p[2]];$i->status='Resolved';$i->resolution=$p[0];}
            elseif(str_contains($sql,"status='Responded'" ) && str_contains($sql,'sender_response=?')){$i=$this->issues[$p[2]];$i->status='Responded';$i->sender_response=$p[0];$i->responded_by=$p[1];}
            else{$i=$this->issues[$p[0]];$i->status='Open';$i->sender_response=null;$i->responded_by=null;}return [[],1];
        }
        if(str_starts_with($sql,'SELECT e.*,l.owner_type'))return [array_values(array_filter($this->entries,fn($e)=>$e->allocation_id===$p[0])),0];
        if(str_starts_with($sql,"SELECT * FROM Ledger WHERE owner_type='Club'"))return [[$this->ledgers[2]],0];
        if(str_starts_with($sql,'INSERT INTO LedgerEntry')){$this->entries[]=(object)['allocation_id'=>$p[5],'type'=>'Income','amount'=>$p[1],'status'=>'Approved','owner_type'=>'Club','owner_level'=>'Club','owner_id'=>2,'reversal_of_entry_id'=>null,'void_request_id'=>null];return [[],1];}
        if(str_starts_with($sql,'UPDATE Ledger SET current_balance=current_balance+')){$this->ledgers[$p[1]]->current_balance+=floatval($p[0]);return [[],1];}
        if(str_starts_with($sql,"UPDATE FundAllocation SET status='Completed'")){$this->funds[$p[0]]->status='Completed';return [[],1];}
        throw new RuntimeException('Unexpected SQL: '.$sql);
    }
}
require __DIR__.'/../app/core/Model.php';
require __DIR__.'/../app/models/ClubFundReconciliationModel.php';
require __DIR__.'/../app/models/ClubFundAllocationModel.php';
$pdo=Database::getInstance()->getConnection();
function setup65($id,$amount='20000.00') { global $pdo; $pdo->funds[$id]=(object)['allocation_id'=>$id,'status'=>'Processing','managed_dispatch'=>1,'club_status'=>'Active','source_bank_account_id'=>7,'recipient_bank_account_id'=>8,'from_id'=>1,'to_id'=>2,'amount'=>$amount,'transfer_date'=>'2026-01-01','reference_no'=>'TEST-'.$id,'fund_category'=>'Test']; $pdo->entries[]=(object)['allocation_id'=>$id,'type'=>'Expense','amount'=>$amount,'status'=>'Approved','owner_type'=>'Division','owner_level'=>'Divisional','owner_id'=>1,'reversal_of_entry_id'=>null,'void_request_id'=>null]; }
setup65(100);setup65(101,'1000.00');
$pdo->ledgers[2]=(object)['owner_level'=>'Club','status'=>'Active','ledger_id'=>2,'current_balance'=>500];
$m=new ClubFundReconciliationModel;$a=new ClubFundAllocationModel;
$proof=['mime'=>'application/pdf','size'=>5,'hash'=>hash('sha256','%PDF-'),'data'=>'%PDF-'];
function pay65($amt,$ref){global $proof;return ['amount'=>$amt,'reference'=>$ref,'date'=>'2026-01-01','proof'=>$proof];}
function ok65($condition,$label){if(!$condition)throw new RuntimeException('FAIL: '.$label);echo "PASS $label\n";}
function fail65($callback,$label){try{$callback();}catch(Throwable $e){if(str_starts_with($e->getMessage(),'Unexpected SQL'))throw $e;echo "PASS $label (".$e->getMessage().")\n";return;}throw new RuntimeException('FAIL allowed '.$label);}
function v65($id=100){global $m;return $m->details($id,9,2,false)['state']['version'];}
function s65($id=100){global $m;return $m->details($id,9,2,false)['state'];}
$pdo->beginTransaction();$m->recordInitial(100,23,1,pay65('20000.00','P-001'));$pdo->commit();ok65(s65()['paid']===2000000,'initial evidence recorded');
fail65(fn()=>$m->details(100,9,99,false),'wrong club scope');
fail65(fn()=>$m->recordPayment(100,23,1,v65(),pay65('2000.00','P-002'),0,''),'over-allocation payment blocked');
fail65(fn()=>$a->receive(9,2,100,'18000.00','R-001','2026-01-02',$proof,v65()),'incorrect direct receipt blocked');
$m->report(100,9,2,v65(),'report','18000.00','R-001','2026-01-02','Underpayment','Only 18000 credited',$proof);ok65(s65()['issue']->status==='Open','structured issue opened');
fail65(fn()=>$a->receive(9,2,100,'20000.00','R-001','2026-01-02',$proof,v65()),'unresolved issue blocks credit');
$first=s65()['payments'][1]['original']->event_id;$m->recordPayment(100,23,1,v65(),pay65('18000.00','P-001'),$first,'Correct recorded amount');ok65(s65()['paid']===1800000,'correct original amount');
fail65(fn()=>$m->recordPayment(100,23,1,v65(),pay65('2000.00','P-001'),0,''),'duplicate sender reference blocked');
$m->recordPayment(100,23,1,v65(),pay65('2000.00','P-002'),0,'Outstanding payment');ok65(s65()['paid']===2000000,'supplement recorded, total exact');
$m->respond(100,23,1,v65(),'SupplementRecorded','Additional transfer');ok65(s65()['issue']->status==='Responded','structured sender response');
fail65(fn()=>$m->recordPayment(100,23,1,v65(),pay65('1000.00','P-001'),$first,'Wrong update'),'payment edits blocked during response review');
fail65(fn()=>$m->report(100,9,2,v65(),'accept','19000.00','R-002','2026-01-02','','Not complete',$proof),'premature acceptance blocked');
$m->report(100,9,2,v65(),'reject','18000.00','R-001','2026-01-02','Underpayment','Still awaiting payment',$proof);ok65(s65()['issue']->status==='Open','reject response returns issue to sender');
$m->respond(100,23,1,v65(),'RecordsChecked','Bank confirms settlement');
$m->report(100,9,2,v65(),'accept','20000.00','R-002','2026-01-02','','Full amount received',$proof);ok65(s65()['issue']===null&&s65()['accepted']!==null,'accept closes issue with evidence');
ok65(count($pdo->entries)===2&&$pdo->ledgers[2]->current_balance===500,'no credit at issue resolution');
$accepted=s65()['accepted']->event_id;$version=v65();
fail65(fn()=>$a->receive(9,2,100,'','','',null,$version-1,$accepted),'stale receipt blocked');
$a->receive(9,2,100,'','','',null,$version,$accepted);ok65($pdo->funds[100]->status==='Completed'&&$pdo->ledgers[2]->current_balance===20500.0&&count($pdo->entries)===3,'full receipt credits once');
fail65(fn()=>$a->receive(9,2,100,'','','',null,$version,$accepted),'duplicate receipt blocked');
$pdo->beginTransaction();$m->recordInitial(101,23,1,pay65('1000.00','P-003'));$pdo->commit();
fail65(fn()=>$a->receive(9,2,101,'1000.00','R-002','2026-01-02',$proof,v65(101)),'duplicate receiving reference blocked');
$a->receive(9,2,101,'1000.00','R-003','2026-01-02',$proof,v65(101));ok65($pdo->funds[101]->status==='Completed'&&$pdo->ledgers[2]->current_balance===21500.0,'direct evidenced receipt works');
echo "Mock PHP workflow completed; no MariaDB or email accessed.\n";
