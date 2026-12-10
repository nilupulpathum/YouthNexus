<?php
// Reuse existing receipt mock harness; real model methods, no SQL engine/email.
require __DIR__.'/test_club_asset_receipt_mock.php';
$n=0;$c=new ClubAssetCancellationModel;
function cstate($id=3){global $c;return $c->details($id,23,1,'DivisionalTreasurer')['cancellation'];}
function cancel66($action,$id=3,$user=null,$role=null,$scope=1,$version=null,$attested=true){global $c,$proof; $review=in_array($action,['Approve','Reject'],true);$role=$role??($review?'DivisionalCoordinator':'DivisionalTreasurer');$user=$user??($review?31:23);$c->update($id,$user,$scope,$role,$version??cstate($id)['version'],state66($id)['version'],$action,'Synthetic deletion evidence',in_array($action,['Request','Execute'],true)?$proof:null,$attested);}
$d->transferToClub(1,5,2,3,23,'Mistaken dispatch',str_repeat('d',64),$proof);
ok($p->divisionStock===74&&$p->clubStock===33,'synthetic mistaken dispatch deducts stock');
denied(fn()=>cancel66('Execute'),'execute before approval blocked');
denied(fn()=>cancel66('Request',3,24,'DivisionalTreasurer',99),'cross-division request blocked');
denied(fn()=>cancel66('Request',3,9,'ClubTreasurer'),'club cannot request deletion');
denied(fn()=>cancel66('Request',3,null,null,1,null,false),'missing physical attestation blocked');
cancel66('Request');ok(cstate()['action']==='Request'&&$p->divisionStock===74&&$p->clubStock===33,'request holds stock without restoring');
denied(fn()=>action66('Receipt',1,'',3),'receipt blocked during pending approval');
denied(fn()=>action66('Observation',0,'NotReceived',3),'discrepancy blocked during pending approval');
denied(fn()=>cancel66('Request'),'duplicate request blocked');
denied(fn()=>cancel66('Approve',3,23,'DivisionalTreasurer'),'treasurer cannot approve');
denied(fn()=>cancel66('Approve',3,32,'DivisionalCoordinator',99),'cross-division approval blocked');
denied(fn()=>cancel66('Approve',3,null,null,1,0),'stale approval blocked');
cancel66('Reject');ok(cstate()['action']==='Reject'&&$p->divisionStock===74,'reject releases hold without restoration');
cancel66('Request');cancel66('Approve');ok(cstate()['action']==='Approve'&&$p->divisionStock===74&&$p->clubStock===33,'approval does not restore stock');
denied(fn()=>action66('Receipt',3,'',3),'receipt held after approval');
denied(fn()=>cancel66('Execute',3,31,'DivisionalCoordinator'),'coordinator cannot execute');
$p->failAudit=true;denied(fn()=>cancel66('Execute'),'injected cancellation audit failure');$p->failAudit=false;ok($p->divisionStock===74&&$p->transfers[3]->status==='In-Transit'&&cstate()['action']==='Approve','restoration and status rolled back');
cancel66('Execute');ok($p->divisionStock===77&&$p->clubStock===33&&$p->transfers[3]->status==='Cancelled'&&cstate()['action']==='Execute','approved deletion restores exactly once; original retained');
denied(fn()=>cancel66('Execute'),'repeat execution blocked');
denied(fn()=>action66('Receipt',3,'',3),'cancelled transfer cannot receive');
denied(fn()=>cancel66('Request',1),'completed transfer protected');
$d->transferToClub(1,5,2,3,23,'Withdrawal test',str_repeat('e',64),$proof);cancel66('Request',4);cancel66('Approve',4);cancel66('Withdraw',4);ok(cstate(4)['action']==='Withdraw','unused approval withdrawn');action66('Receipt',1,'',4);denied(fn()=>cancel66('Request',4),'partially received transfer protected');
$d->transferToClub(1,5,2,2,23,'Discrepancy test',str_repeat('f',64),$proof);action66('Observation',0,'NotReceived',5);denied(fn()=>cancel66('Request',5),'disputed transfer protected');
$p->requests[12]=(object)['status'=>'Pending','catalog_item_id'=>5,'requester_id'=>2,'quantity'=>2,'club_name'=>'Synthetic Club','requested_by'=>9];$d->decideClubRequest(1,12,23,'approve','Synthetic request',$proof);cancel66('Request',6);cancel66('Approve',6);cancel66('Execute',6);ok($p->requests[12]->status==='Approved'&&$p->transfers[6]->status==='Cancelled','linked approval retained; dispatch cancelled');
ok($c->evidence(3,1,31,1,'DivisionalCoordinator')->evidence_hash===$proof['hash'],'coordinator can inspect request proof');
denied(fn()=>$c->evidence(3,1,32,99,'DivisionalCoordinator'),'cross-division proof denied');
denied(fn()=>$c->evidence(3,1,9,1,'ClubTreasurer'),'club cannot download internal cancellation evidence');
denied(fn()=>ClubAssetCancellationRules::authorize('DivisionalCoordinator','Approve',23,23,null),'requester cannot approve after a role change');
denied(fn()=>ClubAssetCancellationRules::authorize('DivisionalTreasurer','Execute',31,23,31),'approver cannot execute after a role change');
$d->transferToClub(1,5,2,2,23,'Stale form test',str_repeat('1',64),$proof);
$rv=state66(7)['version'];denied(fn()=>$c->update(7,23,1,'DivisionalTreasurer',0,$rv+1,'Request','Synthetic stale form',$proof,true),'stale receipt version blocked');
denied(fn()=>$c->update(7,23,1,'DivisionalTreasurer',0,$rv,'Request','Synthetic missing proof',null,true),'missing evidence rejected');
cancel66('Request',7);denied(fn()=>cancel66('Approve',7,null,null,1,null,false),'missing independent review attestation blocked');cancel66('Approve',7);
$stockBefore=$p->divisionStock;$p->divisionStock=2147483647;denied(fn()=>cancel66('Execute',7),'stock overflow blocked');$p->divisionStock=$stockBefore;cancel66('Withdraw',7);action66('Receipt',2,'',7);ok($p->transfers[7]->status==='Completed','withdrawal releases receipt hold');
echo "$n cancellation mock checks passed. No MariaDB or email accessed.\n";
