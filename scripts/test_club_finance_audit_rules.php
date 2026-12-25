<?php
if(PHP_SAPI!=='cli'){http_response_code(403);exit(1);}
require __DIR__.'/../app/core/ClubFinanceAuditRules.php';
require __DIR__.'/../database/migrate_club_finance_audits.php';
require __DIR__.'/../app/core/Controller.php';require __DIR__.'/../app/core/App.php';require __DIR__.'/../app/controllers/Divisionalaudits.php';
$n=0;function okca(bool $ok,string $label):void{global $n;if(!$ok)throw new RuntimeException('FAIL '.$label);echo 'PASS '.$label.PHP_EOL;$n++;}
function badca(callable $f,string $label):void{try{$f();}catch(InvalidArgumentException|RuntimeException $e){okca(true,$label);return;}throw new RuntimeException('Expected refusal '.$label);}
foreach(['0'=>0,'1'=>100,'12.34'=>1234,'9999999999999.99'=>999999999999999,'0.01'=>1] as $v=>$c)okca(ClubFinanceAuditRules::amount($v)===$c,'exact cents '.$v);
foreach([null,'','-1','1.001','1e2',' 1','1,000',true,1.5,[],'10000000000000.00'] as $v)badca(fn()=>ClubFinanceAuditRules::amount($v),'invalid amount '.json_encode($v));
okca(ClubFinanceAuditRules::difference('100.00','99.99')==='0.01','positive cent difference');okca(ClubFinanceAuditRules::difference('100.00','101.00')==='-1.00','negative difference');okca(ClubFinanceAuditRules::difference('100.00',null)===null,'missing evidence is not zero');
okca(ClubFinanceAuditRules::review('100.00','100',false,true,'')['status']==='Matched','matched');okca(ClubFinanceAuditRules::review('100.00','0',false,true,'Zero amount on receipt')['status']==='Mismatch','explicit zero valid');okca(ClubFinanceAuditRules::review('100.00',null,true,false,'No receipt')['amount']===null,'document missing');badca(fn()=>ClubFinanceAuditRules::review('100.00','100',false,false,''),'no evidence cannot match');badca(fn()=>ClubFinanceAuditRules::review('100.00','90',false,true,''),'mismatch note required');badca(fn()=>ClubFinanceAuditRules::review('100.00',null,true,false,''),'missing note required');
okca(ClubFinanceAuditRules::note(' සිංහල ')==='සිංහල','Unicode notes');badca(fn()=>ClubFinanceAuditRules::note(str_repeat('a',2001)),'note length');badca(fn()=>ClubFinanceAuditRules::note([]),'note shape');badca(fn()=>ClubFinanceAuditRules::note("\xff"),'invalid UTF8');
foreach(['InProgress','Returned'] as $s)okca(ClubFinanceAuditRules::editable($s),'editable '.$s);foreach(['AwaitingReview','Completed','Cancelled'] as $s)okca(!ClubFinanceAuditRules::editable($s),'locked '.$s);
okca(ClubFinanceAuditRules::csv('=1+2')==="'=1+2",'CSV formula escaped');okca(ClubFinanceAuditRules::csv('  @SUM(A1)')==="'  @SUM(A1)",'CSV whitespace formula escaped');okca(ClubFinanceAuditRules::csv('ordinary')==='ordinary','CSV text retained');
foreach(['index','start','detail','entry','addnote','resnapshot','submit','inspect','returnaudit','finish','cancel','receipt','report','csv','review','export'] as $r)okca(App::routeAction(Divisionalaudits::class,$r,2),'route '.$r);
foreach(['refresh','note','complete','post','guard','m','data','version'] as $r)okca(!App::routeAction(Divisionalaudits::class,$r,2),'retired/private route '.$r);
$base=caProfile(false);$target=caProfile(true);okca(count($target['workflow'])===count($base['workflow'])+3,'three additive tables');okca(array_diff_key($base['workflow'],$target['workflow'])===[],'previous workflow preserved');foreach(caReference() as $name=>$d){okca(str_starts_with($d['ddl'],'CREATE TABLE'),'additive '.$name);foreach($d['checks'] as $k=>$expr)okca(is_array(s71checkExpr($expr)),'CHECK grammar '.$k);}
okca(caReference()['clubaudit']['keys']['uq_ca_active']['unique'],'unique active audit');okca(caReference()['clubauditentryreview']['keys']['uq_cae_revision']['unique'],'unique entry per revision');
$R=ClubFinanceAuditRules::class;
okca($R::findingDecision('ledger','Mismatch',false,'Actual posting error')['classification']==='ledger','ledger finding classification');
okca($R::findingDecision('evidence','MissingReceipt',false,'Receipt unavailable')['classification']==='evidence','missing evidence classification');
okca($R::findingDecision('confirm','Mismatch',false,'')['classification']==='confirm','confirmed discrepancy may remain open');
okca($R::findingDecision('flag','Matched',true,'Wrong observation')['classification']==='flag','audit correction classification');
badca(fn()=>$R::findingDecision('ledger','Matched',false,'wrong'),'matched cannot be classified as amount error');
badca(fn()=>$R::findingDecision('evidence','Mismatch',false,'wrong'),'missing classification requires missing receipt review');
badca(fn()=>$R::findingDecision('ledger','Mismatch',false,''),'ledger classification needs explanation');
badca(fn()=>$R::findingDecision('evidence','MissingReceipt',false,''),'missing classification needs explanation');
badca(fn()=>$R::findingDecision('flag','Mismatch',false,'bad'),'decision and flag cannot conflict');
badca(fn()=>$R::findingDecision('bogus','Mismatch',false,'bad'),'unknown classification refused');
$o=(object)['entry_id'=>1,'ledger_id'=>2,'status'=>'Voided','type'=>'Expense','allocation_id'=>null,'reversal_of_entry_id'=>null];
$x=(object)['entry_id'=>3,'ledger_id'=>2,'status'=>'Approved','type'=>'Expense','amount'=>'20.00','created_at'=>'2026-12-17 12:00:00','allocation_id'=>null,'reversal_of_entry_id'=>null];
$v=(object)['entry_id'=>1,'status'=>'Approved','scope_direction'=>'ClubToDivision','decided_at'=>'2026-12-17 11:00:00'];
okca($R::replacementEligible($o,$x,$v,'20.00'),'eligible replacement');
foreach(['entry_id'=>1,'ledger_id'=>9,'status'=>'Pending','type'=>'Income','amount'=>'19.99','created_at'=>'2026-12-17 10:59:59','allocation_id'=>9,'reversal_of_entry_id'=>8] as $k=>$value){$bad=clone $x;$bad->$k=$value;okca(!$R::replacementEligible($o,$bad,$v,'20.00'),'replacement rejects wrong '.$k);}
$bad=clone $v;$bad->status='Rejected';okca(!$R::replacementEligible($o,$x,$bad,'20.00'),'rejected void cannot support link');
$bad=clone $o;$bad->status='Approved';okca(!$R::replacementEligible($bad,$x,$v,'20.00'),'original must be voided');
$bad=clone $o;$bad->allocation_id=9;okca(!$R::replacementEligible($bad,$x,$v,'20.00'),'managed original excluded');
$row=(object)['entry_id'=>1,'review_status'=>'Mismatch','coordinator_status'=>'Confirmed'];
$log=[(object)['action'=>'Entry confirmed','entry_id'=>1,'revision'=>2,'details'=>'{"classification":"confirm"}'],(object)['action'=>'Entry confirmed','entry_id'=>1,'revision'=>1,'details'=>'{"classification":"ledger"}']];
okca($R::findingLabel($row,$log,1)==='Ledger amount error identified','historical classification unaffected by later confirmation');
okca($R::findingLabel($row,$log,2)==='Confirmed receipt discrepancy','latest confirmation replaces classification');
$row->coordinator_status='Pending';okca($R::findingLabel($row,$log,2)==='Receipt discrepancy','invalidated confirmation does not retain classification');
okca(App::routeAction(Divisionalaudits::class,'linkcorrection',1),'correction link route');
okca(App::routeAction(Divisionalaudits::class,'correctionreceipt',3),'correction receipt route');
okca(!App::routeAction(Divisionalaudits::class,'correctionreceipt',2),'correction receipt requires all identifiers');
echo "$n club finance audit rule/route/schema checks passed. No live database used.\n";
