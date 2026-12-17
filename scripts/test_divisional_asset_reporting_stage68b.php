<?php
// Synthetic fixtures only, no database or mail access.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require_once __DIR__.'/../app/core/Model.php';
require_once __DIR__.'/../app/models/DivisionalReportModel.php';
require_once __DIR__.'/../app/core/DivisionalReportPdf.php';
$count=0;
function ok68b(bool $ok,string $label):void { global $count; if (!$ok) throw new RuntimeException('FAIL '.$label); ++$count; echo "PASS $label\n"; }
function t68b(int $id,string $status='In-Transit',string $unit='Sets',int $qty=3,int $club=1):object {
    return (object)['transfer_id'=>$id,'to_owner_id'=>$club,'club_name'=>'Synthetic Club '.$club,'item_name'=>'Training equipment','category'=>'Sports','unit'=>$unit,'quantity'=>$qty,'transfer_date'=>'2026-12-10','status'=>$status,'notes'=>'S68B TEST'];
}
function e68b(int $id,string $type,?int $q,?int $prev=null,?int $rel=null,?string $reason=null):object {
    return (object)['event_id'=>$id,'event_type'=>$type,'quantity'=>$q,'previous_received'=>$prev,'related_event_id'=>$rel,'reason_code'=>$reason];
}
function c68b(int $id,string $action,int $actor,?int $rel=null,int $rv=1):object { return (object)['event_id'=>$id,'action'=>$action,'actor_user_id'=>$actor,'related_event_id'=>$rel,'receipt_version'=>$rv]; }
function detail68b(array $data,int $id):array { foreach($data['rows'] as $row) if($row['reference']==='TRF-'.str_pad((string)$id,4,'0',STR_PAD_LEFT))return $row; throw new RuntimeException('Missing detail'); }
function build68b(object $t,array $r=[],array $c=[]):array { return DivisionalAssetReporting::build([$t],[$t->transfer_id=>$r],[$t->transfer_id=>$c]); }
class ReportFixture68b extends DivisionalReportModel {
    public array $calls=[]; public array $fixtures=[];
    public function __construct() {}
    protected function resultSet($sql,$params=[]) { $this->calls[]=[$sql,$params]; return $this->fixtures; }
}
try {
    $d=e68b(1,'Dispatch',3); $p=e68b(2,'Receipt',1,0,1); $full=e68b(2,'Receipt',3,0,1);
    $obs=e68b(3,'Observation',0,null,2,'NotReceived'); $resp=e68b(4,'Response',null,null,3); $acc=e68b(5,'Accept',2,null,4); $rej=e68b(5,'Reject',0,null,4,'NotReceived');
    $request=c68b(1,'Request',10); $approve=c68b(2,'Approve',11,1); $execute=c68b(3,'Execute',10,2); $reject=c68b(2,'Reject',11,1); $withdraw=c68b(3,'Withdraw',10,2);
    $x=detail68b(build68b(t68b(1),[$d]),1); ok68b($x['quantity']===3&&$x['received']===0&&$x['outstanding']===3,'dispatch remains outstanding');
    $x=detail68b(build68b(t68b(1),[$d,$p]),1); ok68b($x['received']===1&&$x['outstanding']===2&&$x['status']==='Partially received','partial credit only');
    $x=detail68b(build68b(t68b(1,'Completed'),[$d,$full]),1); ok68b($x['received']===3&&$x['outstanding']===0&&$x['status']==='Completed / verified','full receipt');
    $x=detail68b(build68b(t68b(1),[$d,$p,$obs]),1); ok68b($x['received']===1&&$x['disputed']===2,'observation holds outstanding only');
    $x=detail68b(build68b(t68b(1),[$d,$p,$obs,$resp]),1); ok68b($x['status']==='Response awaiting review'&&$x['disputed']===2,'sender response remains disputed');
    $x=detail68b(build68b(t68b(1),[$d,$p,$obs,$resp,$rej]),1); ok68b($x['status']==='Discrepancy open'&&$x['disputed']===2,'rejected resolution reopens issue');
    $x=detail68b(build68b(t68b(1),[$d,$p,$obs,$resp,$acc]),1); ok68b($x['received']===1&&$x['outstanding']===2&&$x['disputed']===0,'acceptance not inventory credit');
    $x=detail68b(build68b(t68b(1,'Completed'),[$d,$p,$obs,$resp,$acc,e68b(6,'Receipt',2,1,5)]),1); ok68b($x['received']===3&&$x['outstanding']===0,'final reconciled receipt');
    $x=detail68b(build68b(t68b(1),[$d],[$request]),1); ok68b($x['held']===3&&$x['restored']===0&&$x['net']===3,'request holds but does not restore');
    $x=detail68b(build68b(t68b(1),[$d],[$request,$approve]),1); ok68b($x['held']===3&&$x['restored']===0&&$x['status']==='Deletion approved','approval not restoration');
    $x=detail68b(build68b(t68b(1,'Cancelled'),[$d],[$request,$approve,$execute]),1); ok68b($x['restored']===3&&$x['net']===0&&$x['held']===0&&$x['outstanding']===0,'executed cancellation restores once');
    $x=detail68b(build68b(t68b(1),[$d],[$request,$reject]),1); ok68b($x['held']===0&&$x['outstanding']===3&&str_contains($x['status'],'rejected'),'rejection releases hold');
    $x=detail68b(build68b(t68b(1,'Completed'),[$d,$full],[$request,$approve,$withdraw]),1); ok68b($x['received']===3&&$x['held']===0&&str_contains($x['status'],'withdrawn'),'withdrawal permits later receipt');
    foreach(['Completed','Cancelled','Pending','In-Transit'] as $status) { $x=detail68b(build68b(t68b(1,$status)),1); ok68b($x['quantity']===3&&$x['received']==='-'&&$x['restored']==='-'&&$x['outstanding']==='-'&&str_starts_with($x['status'],'Legacy:'),'legacy '.$status.' not inferred'); }
    foreach([
        [t68b(1,'Completed'),[$d],[]], [t68b(1,'Cancelled'),[$d],[]], [t68b(1),[$d,e68b(2,'Receipt',4,0,1)],[]],
        [t68b(1),[$d,e68b(2,'Receipt',1,0,99)],[]], [t68b(1),[$d,$p],[$request]], [t68b(1),[],[$request]],
        [t68b(1),[$d],[$request,$execute]], [t68b(1),[$d],[c68b(1,'Request',10,null,999)]],
        [t68b(1,'In-Transit','',3),[$d],[]], [t68b(1),[e68b(1,'Dispatch',2)],[]]
    ] as $i=>$bad) { $r=build68b(...$bad); $x=detail68b($r,1); ok68b($x['status']==='REVIEW: inconsistent history'&&$x['received']==='-'&&count($r['rows'])===1&&$r['kpis'][3]['value']===1,'invalid history excluded '.($i+1)); }
    $transfers=[t68b(6,'Cancelled'),t68b(7,'Completed','Kits'),t68b(8,'Completed','Sets',3,2),t68b(9,'In-Transit','Sets',3,2),t68b(10,'Completed','Sets')];
    $r=[6=>[$d],7=>[$d,$full],8=>[$d,$full],9=>[$d,$p,$obs]]; $c=[6=>[$request,$approve,$execute]];
    $data=DivisionalAssetReporting::build($transfers,$r,$c);
    $tot=[]; foreach($data['rows'] as $row) if($row['reference']==='MANAGED TOTAL')$tot[$row['unit']]=$row;
    ok68b(count($tot)===2&&$tot['Kits']['received']===3,'units not combined');
    ok68b($tot['Sets']['quantity']===9&&$tot['Sets']['received']===4&&$tot['Sets']['restored']===3&&$tot['Sets']['outstanding']===2&&$tot['Sets']['net']===6,'managed quantity conservation and net');
    ok68b($tot['Sets']['disputed']===2&&$tot['Sets']['held']===0,'disputed subset not additional movement');
    $groups=array_values(array_filter($data['rows'],fn($x)=>$x['reference']==='BREAKDOWN'));
    ok68b(count($groups)===3&&count(array_filter($groups,fn($x)=>$x['club']==='Synthetic Club 2'&&$x['quantity']===6))===1,'club/category/unit grouping');
    ok68b($data['detail_count']===5&&array_column($data['kpis'],'value')===[4,1,1,0],'detail count excludes summary rows');
    ok68b(DivisionalAssetReporting::build([],[],[])['rows']===[],'empty report');
    $joined=[]; foreach($transfers as $t) { $id=$t->transfer_id; foreach($r[$id]??[] as $e){$p=clone $e;$p->event_quantity=$p->quantity;unset($p->quantity);$joined[]=(object)(array_merge((array)$t,(array)$p,['history_kind'=>'Receipt']));}foreach($c[$id]??[] as $e)$joined[]=(object)(array_merge((array)$t,(array)$e,['history_kind'=>'Cancellation']));if(!isset($r[$id])&&!isset($c[$id]))$joined[]=(object)(array_merge((array)$t,['history_kind'=>null])); }
    $m=new ReportFixture68b; $m->fixtures=$joined; $record=(object)['type_name'=>'Asset Transfer Report','date_range_start'=>'2026-12-01','date_range_end'=>'2026-12-31','report_id'=>123,'generated_at'=>'2026-12-10 15:00:00','generated_by_name'=>'Synthetic Officer'];
    ok68b($m->buildReport(7,$record)===$data,'joined history and model output identical');
    [$sql,$params]=$m->calls[0]; ok68b($params===[7,7,'2026-12-01','2026-12-31']&&str_contains($sql,'c.division_id = ?')&&str_contains($sql,"t.from_owner_level = 'Divisional'")&&str_contains($sql,"t.to_owner_level = 'Club'")&&str_contains($sql,'UNION ALL')&&!str_contains($sql,'evidence_data'),'scoped cohort query without evidence blobs');
    $old=['kpis'=>[['label'=>'Old','value'=>6]],'columns'=>['quantity'=>'Quantity'],'rows'=>[['quantity'=>6]]]; $record->data_snapshot=json_encode($old);$before=count($m->calls);ok68b($m->getReportData(7,$record)===$old&&count($m->calls)===$before,'historical snapshot unchanged');
    $record->data_snapshot='';ok68b($m->getReportData(7,$record)['rebuilt']===true,'missing snapshot explicitly rebuilt');
    $record->data_snapshot=json_encode($data);ok68b($m->getReportData(7,$record)===$data,'new report snapshot preserved');
    $pdf=DivisionalReportPdf::render($record,(object)['division_name'=>'Synthetic Division'],$data);ok68b(str_starts_with($pdf,'%PDF-1.4')&&str_contains($pdf,'MANAGED')&&str_contains($pdf,'restored'),'PDF uses same data');
    $long=$data; $long['rows'][2]['notes']=str_repeat('Long synthetic note for page continuation. ',120);$multi=DivisionalReportPdf::render($record,(object)['division_name'=>'Synthetic Division'],$long);ok68b(substr_count($multi,'/Type /Page ')>1&&str_contains($multi,'continued'),'oversized notes paginate');
    // Optional isolated fixture output for development, never writes into application.
    if (isset($argv[1])&&$argv[1]==='--json-fixture') echo json_encode($data,JSON_THROW_ON_ERROR).PHP_EOL;
    if (isset($argv[1])&&$argv[1]==='--print-query') echo json_encode(['sql'=>$sql,'params'=>$params],JSON_THROW_ON_ERROR).PHP_EOL;
    if (isset($argv[1])&&$argv[1]==='--pdf-base64') echo base64_encode($pdf).PHP_EOL;
    echo "$count Stage 6.8b reporting checks passed. No database or email accessed.\n";
} catch(Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1); }
