<?php
// Uses the existing mock PDO (also re-runs the 20 Stage 6.5 checks). No actual database or email.
require __DIR__.'/test_club_fund_reconciliation_mock.php';
require __DIR__.'/../app/models/ClubFundCancellationModel.php';
$c=new ClubFundCancellationModel;
$pdo->ledgers[1]=(object)['ledger_id'=>1,'owner_level'=>'Divisional','status'=>'Active','current_balance'=>5000.00];
$checks=0;
function ok67($cond,$name){global $checks;ok65($cond,$name);$checks++;}
function fail67($fn,$name){global $checks;fail65($fn,$name);$checks++;}
function setup67(int $id,string $commit='1000.00',string $paid='800.00') {global $pdo,$m;setup65($id,$commit);$e=end($pdo->entries);$e->entry_id=$id;$e->ledger_id=1;$e->ledger_status='Active';$pdo->ledgers[1]->current_balance-=(float)$commit;$pdo->beginTransaction();$m->recordInitial($id,23,1,pay65($paid,'P67-'.$id));$pdo->commit();}
function act67(int $id,string $action,string $role='DivisionalTreasurer',array $settle=[],?int $v=null,?int $rv=null,bool $attest=true,bool $withProof=true){global $c,$proof;$actor=['DivisionalTreasurer'=>23,'DivisionalCoordinator'=>30,'ClubTreasurer'=>9][$role];$scope=$role==='ClubTreasurer'?2:1;$s=$c->details($id,$actor,$scope,$role);$c->update($id,$actor,$scope,$role,$v??$s['cancel']['version'],$rv??$s['recon']['version'],$action,'S67 TEST synthetic bank verification',in_array($action,['Request','Confirm','Execute'],true)&&$withProof?$proof:null,$attest,$settle);}
function detail67($id){global $c;return $c->details($id,23,1,'DivisionalTreasurer');}
function settlement67($id,$amount='800.00',$mode='Returned'){return ['mode'=>$mode,'amount'=>$amount,'reference'=>'RETURN-'.$id,'date'=>'2026-01-02'];}
setup67(200);$initial=$pdo->ledgers[1]->current_balance;$club=$pdo->ledgers[2]->current_balance;$count=count($pdo->entries);
fail67(fn()=>act67(200,'Execute'),'execute without approval blocked');
fail67(fn()=>act67(200,'Request','DivisionalTreasurer',settlement67(200,'700.00')),'partial return blocked');
fail67(fn()=>act67(200,'Request','DivisionalTreasurer',settlement67(200,'800.00','NoDebit')),'nonzero no-debit blocked');
fail67(fn()=>act67(200,'Request','DivisionalTreasurer',settlement67(200),null,null,false),'attestation required');
fail67(fn()=>act67(200,'Request','DivisionalTreasurer',settlement67(200),null,null,true,false),'evidence required');
fail67(fn()=>$c->details(200,30,2,'DivisionalCoordinator'),'cross-division denied');
fail67(fn()=>$c->details(200,9,99,'ClubTreasurer'),'cross-club denied');
act67(200,'Request','DivisionalTreasurer',settlement67(200));ok67($pdo->ledgers[1]->current_balance===$initial&&s65(200)['active']===false,'request holds reconciliation, no balance change');
fail67(fn()=>act67(200,'Approve','DivisionalCoordinator'),'coordinator cannot skip club confirmation');
fail67(fn()=>$a->receive(9,2,200,'1000.00','R67','2026-01-02',$proof,v65(200)),'held receipt blocked');
fail67(fn()=>$m->recordPayment(200,23,1,v65(200),pay65('200.00','SUP67'),0,''),'held supplementary payment blocked');
fail67(fn()=>$m->report(200,9,2,v65(200),'report','0','','2026-01-02','NotReceived','No funds',$proof),'held discrepancy blocked');
act67(200,'Reject','ClubTreasurer');ok67(s65(200)['active']===true&&$pdo->ledgers[1]->current_balance===$initial,'club rejection releases hold');
// Record an actual unresolved discrepancy before a later return.
$m->report(200,9,2,v65(200),'report','800.00','OBS67','2026-01-02','Underpayment','Synthetic observation',$proof);
fail67(fn()=>act67(200,'Request','DivisionalTreasurer',settlement67(200,'0','NoDebit')),'positive recipient observation blocks no-debit');
act67(200,'Request','DivisionalTreasurer',settlement67(200));
fail67(fn()=>act67(200,'Confirm','ClubTreasurer',[],0),'stale cancellation version blocked');
fail67(fn()=>act67(200,'Confirm','ClubTreasurer',[],null,1),'stale reconciliation version blocked');
act67(200,'Confirm','ClubTreasurer');ok67(detail67(200)['cancel']['action']==='Confirm'&&$pdo->ledgers[1]->current_balance===$initial,'club confirmation posts nothing');
fail67(fn()=>act67(200,'Approve','DivisionalTreasurer'),'treasurer self-approval blocked');
act67(200,'Reject','DivisionalCoordinator');ok67(s65(200)['active']===true,'coordinator rejection releases hold');
act67(200,'Request','DivisionalTreasurer',settlement67(200));act67(200,'Withdraw');ok67(s65(200)['active']===true,'withdrawal releases hold');
act67(200,'Request','DivisionalTreasurer',settlement67(200));act67(200,'Confirm','ClubTreasurer');act67(200,'Approve','DivisionalCoordinator');ok67($pdo->ledgers[1]->current_balance===$initial&&count($pdo->entries)===$count,'approval posts nothing');
$pdo->failCancelAudit=true;fail67(fn()=>act67(200,'Execute'),'injected audit failure');$pdo->failCancelAudit=false;ok67($pdo->funds[200]->status==='Processing'&&$pdo->ledgers[1]->current_balance===$initial&&count($pdo->entries)===$count&&detail67(200)['cancel']['action']==='Approve','execution rollback preserves allocation and balance');
act67(200,'Execute');$last=end($pdo->entries);ok67($pdo->funds[200]->status==='Failed'&&$pdo->ledgers[1]->current_balance===$initial+1000.00&&$pdo->ledgers[2]->current_balance===$club,'restore full commitment not refund amount, no club credit');ok67($last->reversal_of_entry_id===200&&$last->allocation_id===200&&$last->type==='Income'&&$last->amount==='1000.00','linked compensating entry preserves original expense');ok67(s65(200)['issue']===null,'open discrepancy closed after execution');
fail67(fn()=>act67(200,'Execute'),'duplicate reversal blocked');fail67(fn()=>act67(100,'Request','DivisionalTreasurer',settlement67(100)),'completed allocation protected');
$ev=detail67(200)['cancel']['request'];ok67($c->evidence(200,(int)$ev->event_id,30,1,'DivisionalCoordinator')->evidence_hash===$proof['hash'],'coordinator scoped evidence integrity');fail67(fn()=>$c->evidence(200,(int)$ev->event_id,9,99,'ClubTreasurer'),'cross-scope evidence denied');
setup67(201);act67(201,'Request','DivisionalTreasurer',settlement67(200));act67(201,'Confirm','ClubTreasurer');act67(201,'Approve','DivisionalCoordinator');fail67(fn()=>act67(201,'Execute'),'duplicate settlement reference blocked');act67(201,'Withdraw');ok67(s65(201)['active']===true,'unused approval can be withdrawn');
setup67(202,'1000.00','1000.00');$before=$pdo->ledgers[1]->current_balance;act67(202,'Request','DivisionalTreasurer',settlement67(202,'0','NoDebit'));act67(202,'Confirm','ClubTreasurer');act67(202,'Approve','DivisionalCoordinator');act67(202,'Execute');ok67($pdo->ledgers[1]->current_balance===$before+1000.00,'confirmed no-debit reverses commitment');
echo "$checks Stage 6.7 cancellation model checks passed. No MariaDB or email accessed.\n";
