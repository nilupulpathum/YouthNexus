<?php
// Executes real model methods against an in-memory PDO double, not a SQL engine.
if(PHP_SAPI!=='cli'){http_response_code(403);exit(1);}
error_reporting(E_ALL);
class Database {
    private static $one; private $pdo;
    static function getInstance(){return self::$one??=new self;}
    function __construct(){$this->pdo=new MockAssetPDO66;}
    function getConnection(){return $this->pdo;}
}
class MockAssetStatement66 extends PDOStatement {
    private $rows=[],$count=0;
    function __construct(private $db,private $sql){}
    public function execute(?array $params=null):bool{[$this->rows,$this->count]=$this->db->run($this->sql,$params??[]);return true;}
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0):mixed{return array_shift($this->rows)??false;}
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args):array{return $mode===PDO::FETCH_COLUMN?array_map(fn($o)=>array_values((array)$o)[0],$this->rows):$this->rows;}
    public function rowCount():int{return $this->count;}
}
class MockAssetPDO66 extends PDO {
    public array $transfers=[],$events=[],$requests=[],$audits=[],$notices=[],$cancellations=[];
    public int $divisionStock=100,$clubStock=10,$allocated=2,$revision=0,$last=0;
    public bool $failAudit=false;
    private $backup=null;
    function __construct(){}
    public function prepare(string $query,array $options=[]):PDOStatement|false{return new MockAssetStatement66($this,$query);}
    public function beginTransaction():bool{$this->backup=serialize([$this->transfers,$this->events,$this->requests,$this->audits,$this->notices,$this->cancellations,$this->divisionStock,$this->clubStock,$this->allocated,$this->revision,$this->last]);return true;}
    public function inTransaction():bool{return $this->backup!==null;}
    public function commit():bool{$this->backup=null;return true;}
    public function rollBack():bool{[$this->transfers,$this->events,$this->requests,$this->audits,$this->notices,$this->cancellations,$this->divisionStock,$this->clubStock,$this->allocated,$this->revision,$this->last]=unserialize($this->backup);$this->backup=null;return true;}
    public function lastInsertId(?string $name=null):string|false{return (string)$this->last;}
    function run($sql,$p):array{
        $sql=preg_replace('/\s+/',' ',trim($sql));
        if(str_starts_with($sql,'SELECT user_id FROM User WHERE user_id='))return [in_array($p,[[23,'DivisionalTreasurer',1],[9,'ClubTreasurer',2],[8,'ClubPresident',2],[7,'ClubSecretary',2],[24,'DivisionalTreasurer',99],[19,'ClubTreasurer',99],[31,'DivisionalCoordinator',1],[32,'DivisionalCoordinator',99]],true)?[(object)['user_id'=>$p[0]]]:[],0];
        if(str_starts_with($sql,'SELECT club_id, club_name FROM Club'))return [$p===[2,1]?[(object)['club_id'=>2,'club_name'=>'Synthetic Club']]:[],0];
        if(str_starts_with($sql,'SELECT ar.*, c.club_name FROM AssetRequest'))return [$p[0]===1&&$p[2]===1&&isset($this->requests[$p[1]])?[$this->requests[$p[1]]]:[],0];
        if(str_starts_with($sql,'SELECT event_id FROM clubassetreceiptevent WHERE dispatch_token'))return [array_values(array_filter($this->events,fn($e)=>$e->dispatch_token===$p[0])),0];
        if(str_starts_with($sql,'SELECT stock_id,quantity FROM AssetStock'))return [$p===[5,1]?[(object)['stock_id'=>1,'quantity'=>$this->divisionStock]]:[],0];
        if(str_starts_with($sql,'UPDATE AssetStock SET quantity = quantity +')){$this->divisionStock+=$p[0];return [[],1];}
        if(str_starts_with($sql,'SELECT stock_id, quantity FROM AssetStock'))return [$p===[5,1]?[(object)['stock_id'=>1,'quantity'=>$this->divisionStock]]:[],0];
        if(str_starts_with($sql,'UPDATE AssetStock SET quantity = quantity -')){$this->divisionStock-=$p[0];return [[],1];}
        if(str_starts_with($sql,'INSERT INTO AssetTransfer')){[$item,$from,$to,$q,$date,$user,$notes]=$p;$this->last=count($this->transfers)+1;$this->transfers[$this->last]=(object)['transfer_id'=>$this->last,'catalog_item_id'=>$item,'from_owner_id'=>$from,'to_owner_id'=>$to,'quantity'=>$q,'transfer_date'=>$date,'transferred_by'=>$user,'status'=>str_contains($sql,"'Completed'")?'Completed':'In-Transit','club_status'=>'Active','notes'=>$notes];return [[],1];}
        if(str_starts_with($sql,'INSERT INTO clubassetreceiptevent')){
            $keys=['transfer_id','actor_user_id','event_type','quantity','previous_received','related_event_id','request_id','dispatch_token','dispatch_marker','reason_code','verified_date','notes','evidence_mime','evidence_hash','evidence_size','evidence_data'];
            $row=(object)array_combine($keys,$p);foreach($this->events as $e){foreach(['dispatch_token','dispatch_marker','request_id','related_event_id'] as $key)if($row->$key!==null&&$row->$key===$e->$key)throw new PDOException('Duplicate event');if($row->previous_received!==null&&$row->transfer_id===$e->transfer_id&&$row->previous_received===$e->previous_received)throw new PDOException('Duplicate batch');}
            $this->last=count($this->events)+1;$row->event_id=$this->last;$this->events[]=$row;return [[],1];}
        if(str_starts_with($sql,'SELECT user_id FROM User WHERE club_id'))return [[(object)['user_id'=>9],(object)['user_id'=>8]],0];
        if(str_starts_with($sql,'INSERT INTO Notification')){$this->notices[]=$p;return [[],1];}
        if(str_starts_with($sql,'UPDATE AssetRequest SET status')){$this->requests[$p[3]]->status=$p[0];return [[],1];}
        if(str_starts_with($sql,'SELECT t.*,c.club_name')){$t=$this->transfers[$p[0]]??null;$side=str_contains($sql,'AND t.from_owner_id=?')?'from_owner_id':'to_owner_id';return [$t&&$t->$side===$p[1]?[$t]:[],0];}
        if(str_starts_with($sql,'SELECT event_id,transfer_id,actor_user_id,event_type'))return [array_values(array_filter($this->events,fn($e)=>$e->transfer_id===$p[0])),0];
        if(str_starts_with($sql,'SELECT evidence_mime,evidence_hash'))return [array_values(array_filter(str_contains($sql,'clubassetcancellationevent')?$this->cancellations:$this->events,fn($e)=>$e->transfer_id===$p[0]&&$e->event_id===$p[1]&&(!str_contains($sql,"event_type='Dispatch'")||$e->event_type==='Dispatch'))),0];
        if(str_starts_with($sql,'INSERT INTO AssetStock')){$this->clubStock+=$p[2];$this->allocated+=$p[3];$this->revision++;return [[],1];}
        if(str_starts_with($sql,'UPDATE AssetTransfer SET status')){$this->transfers[$p[0]]->status=str_contains($sql,"'Cancelled'")?'Cancelled':'Completed';return [[],1];}
        if(str_starts_with($sql,'INSERT INTO AuditLog')){if($this->failAudit)throw new PDOException('Synthetic audit failure');$this->audits[]=$p;return [[],1];}
        if(str_starts_with($sql,'SELECT action FROM clubassetcancellationevent')){$a=array_values(array_filter($this->cancellations,fn($e)=>$e->transfer_id===$p[0]));return [$a?[end($a)]:[],0];}
        if(str_starts_with($sql,'SELECT event_id,transfer_id,actor_user_id,action'))return [array_values(array_filter($this->cancellations,fn($e)=>$e->transfer_id===$p[0])),0];
        if(str_starts_with($sql,'INSERT INTO clubassetcancellationevent')){
            $row=(object)array_combine(['transfer_id','actor_user_id','action','receipt_version','related_event_id','first_marker','notes','evidence_mime','evidence_hash','evidence_size','evidence_data'],$p);
            foreach($this->cancellations as $e) foreach(['first_marker','related_event_id'] as $key) if($row->$key!==null&&$row->$key===$e->$key)throw new PDOException('Duplicate cancellation event');
            $this->last=count($this->cancellations)+1;$row->event_id=$this->last;$this->cancellations[]=$row;return [[],1];}
        if(str_starts_with($sql,'SELECT user_id FROM User WHERE status='))return [[(object)['user_id'=>31],(object)['user_id'=>9]],0];
        throw new LogicException('Unexpected SQL: '.$sql);
    }
}
require __DIR__.'/../app/core/Model.php';
require __DIR__.'/../app/models/DivisionalAssetModel.php';
$p=Database::getInstance()->getConnection();$d=new DivisionalAssetModel;$m=new ClubAssetReceiptModel;
$proof=['mime'=>'application/pdf','data'=>'%PDF-test','size'=>9,'hash'=>hash('sha256','%PDF-test')];
$n=0;function ok($v,$label){global $n;if(!$v)throw new RuntimeException('FAIL '.$label);$n++;echo "PASS $label\n";}
function denied($fn,$label){try{$fn();}catch(InvalidArgumentException|RuntimeException|PDOException $e){ok(true,$label);return;}throw new RuntimeException('FAIL allowed '.$label);}
function state66($id=1){global $m;return $m->details($id,9,2,'ClubTreasurer')['state'];}
function action66($type,$qty=null,$reason='',$id=1,$version=null){global $m,$proof;$sender=$type==='Response';$m->update($id,$sender?23:9,$sender?1:2,$sender?'DivisionalTreasurer':'ClubTreasurer',$version??state66($id)['version'],$type,$qty,$reason,date('Y-m-d'),'Synthetic physical evidence',$proof);}
// Seed an already-dispatched historical record. New application dispatches no
// longer create In-Transit transfers, so those are not valid setup for this suite.
function seedLegacyDispatch66(int $qty,string $token,?int $request=null): int {
    global $p,$proof;
    $p->beginTransaction();
    try {
        if($qty<1||$p->divisionStock<$qty)throw new LogicException('Invalid historical fixture');
        $p->divisionStock-=$qty;
        $id=count($p->transfers)+1;
        $p->transfers[$id]=(object)['transfer_id'=>$id,'catalog_item_id'=>5,'from_owner_id'=>1,'to_owner_id'=>2,'quantity'=>$qty,'transfer_date'=>date('Y-m-d'),'transferred_by'=>23,'status'=>'In-Transit','club_status'=>'Active','notes'=>'Synthetic historical dispatch'];
        ClubAssetReceiptModel::recordDispatch($p,$id,23,$qty,$request,$token,'Synthetic historical dispatch',$proof);
        if($request!==null)$p->requests[$request]->status='Approved';
        $p->commit();return $id;
    } catch(Throwable $e) {if($p->inTransaction())$p->rollBack();throw $e;}
}
$token=str_repeat('a',64);
seedLegacyDispatch66(20,$token);ok($p->divisionStock===80&&$p->clubStock===10&&$p->transfers[1]->status==='In-Transit'&&count($p->events)===1,'historical sender-only dispatch fixture');
denied(fn()=>$d->transferToClub(1,5,2,20,23,'Duplicate',$token,$proof),'duplicate dispatch blocked');ok($p->divisionStock===80&&count($p->transfers)===1,'duplicate rollback intact');
denied(fn()=>$d->transferToClub(1,5,2,81,23,'Too much',str_repeat('b',64),$proof),'insufficient stock');
denied(fn()=>$d->transferToClub(1,5,2,1,24,'Wrong actor',str_repeat('b',64),$proof),'invalid sender assignment');
denied(fn()=>$m->details(1,19,99,'ClubTreasurer'),'cross-club read blocked');
denied(fn()=>$m->details(1,24,99,'DivisionalTreasurer'),'cross-division read blocked');
ok($m->details(1,8,2,'ClubPresident')['state']['received']===0,'president read-only access');
denied(fn()=>$m->update(1,8,2,'ClubPresident',1,'Receipt',1,'',date('Y-m-d'),'Not authorized',$proof),'president cannot credit');
denied(fn()=>action66('Receipt',21),'overreceipt blocked');
$v=state66()['version'];action66('Receipt',15);ok($p->clubStock===25&&$p->allocated===17&&$p->revision===1&&state66()['remaining']===5&&$p->transfers[1]->status==='In-Transit','partial verified stock only');
denied(fn()=>action66('Receipt',5,'',1,$v),'stale receipt rejected');
action66('Observation',0,'NotReceived');denied(fn()=>action66('Receipt',5),'unresolved discrepancy holds credit');
action66('Response');denied(fn()=>action66('Accept',4),'premature acceptance blocked');
action66('Reject',0,'Damaged');ok(state66()['issue']==='Open'&&$p->clubStock===25,'reject returns to sender without posting');
action66('Response');action66('Accept',5);ok(state66()['issue']==='Accepted'&&$p->clubStock===25,'acceptance does not credit');
$p->failAudit=true;denied(fn()=>action66('Receipt',5),'injected failure rolls back receipt');$p->failAudit=false;ok(state66()['issue']==='Accepted'&&$p->clubStock===25&&$p->transfers[1]->status==='In-Transit','receipt, stock and status rollback');
$v=state66()['version'];action66('Receipt',5);ok($p->clubStock===30&&$p->divisionStock===80&&$p->allocated===22&&$p->transfers[1]->status==='Completed','final receipt exact and completes');
denied(fn()=>action66('Receipt',5,'',1,$v),'completed receipt cannot replay');
ok($m->evidence(1,1,9,2,'ClubTreasurer')->evidence_hash===$proof['hash'],'evidence integrity and scope');
denied(fn()=>$m->evidence(1,1,19,99,'ClubTreasurer'),'cross-scope evidence denied');
$p->requests[10]=(object)['status'=>'Pending','catalog_item_id'=>5,'requester_id'=>2,'quantity'=>3,'club_name'=>'Synthetic Club','requested_by'=>9];
seedLegacyDispatch66(3,hash('sha256','request:10'),10);ok($p->requests[10]->status==='Approved'&&$p->divisionStock===77&&$p->clubStock===30&&state66(2)['remaining']===3,'historical approved request awaiting receipt');
denied(fn()=>$d->decideClubRequest(1,10,23,'approve','Retry',$proof),'request replay denied');
action66('Receipt',3,'',2);ok($p->clubStock===33&&$p->transfers[2]->status==='Completed','approved request receipt works');
$p->requests[11]=(object)['status'=>'Pending','catalog_item_id'=>5,'requester_id'=>2,'quantity'=>4,'club_name'=>'Synthetic Club','requested_by'=>9];
$d->decideClubRequest(1,11,23,'reject','Synthetic rejection');ok($p->requests[11]->status==='Rejected'&&$p->divisionStock===77&&count($p->transfers)===2,'rejected request moves no stock');
$p->failAudit=true;denied(fn()=>$d->transferToClub(1,5,2,2,23,'Failure',str_repeat('c',64),$proof),'dispatch audit failure');$p->failAudit=false;ok($p->divisionStock===77&&count($p->transfers)===2,'current dispatch rollback intact');
echo "$n historical receipt and shared dispatch mock checks passed. No MariaDB or email accessed.\n";
