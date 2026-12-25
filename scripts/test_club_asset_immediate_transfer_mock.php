<?php
// New transfers use immediate paired stock posting. The required harness first
// exercises retained historical receipt models on synthetic legacy fixtures.
if(PHP_SAPI!=='cli'){http_response_code(403);exit(1);}
require __DIR__.'/test_club_asset_receipt_mock.php';
$n=0;$c=new ClubAssetCancellationModel;
function snapshotImmediate66(): string {
    global $p;
    return serialize([$p->transfers,$p->events,$p->requests,$p->audits,$p->notices,$p->cancellations,$p->divisionStock,$p->clubStock,$p->allocated,$p->revision,$p->last]);
}
$startDivision=$p->divisionStock;$startClub=$p->clubStock;$startAllocated=$p->allocated;
$token=str_repeat('8',64);$id=count($p->transfers)+1;
$d->transferToClub(1,5,2,7,23,'Synthetic immediate transfer',$token,$proof);
ok($p->transfers[$id]->status==='Completed','new dispatch completes immediately');
ok($p->divisionStock===$startDivision-7&&$p->clubStock===$startClub+7&&$p->allocated===$startAllocated+7,'sender stock and club inventory updated together');
ok($p->divisionStock+$p->clubStock===$startDivision+$startClub,'physical book quantity conserved');
$events=array_values(array_filter($p->events,fn($e)=>$e->transfer_id===$id));
ok(count($events)===1&&$events[0]->event_type==='Dispatch'&&$events[0]->quantity===7&&$events[0]->evidence_hash===$proof['hash'],'sender evidence retained without fabricated recipient receipt');
$before=snapshotImmediate66();
denied(fn()=>$d->transferToClub(1,5,2,7,23,'Replay',$token,$proof),'duplicate immediate dispatch blocked');
ok(snapshotImmediate66()===$before,'duplicate leaves all mock records unchanged');
denied(fn()=>action66('Receipt',7,'',$id),'completed immediate transfer cannot receive again');
denied(fn()=>$c->update($id,23,1,'DivisionalTreasurer',0,state66($id)['version'],'Request','Synthetic obsolete cancellation',$proof,true),'completed immediate transfer cannot enter legacy cancellation');
ok(snapshotImmediate66()===$before,'retired recipient actions cannot change completed transfer');
denied(fn()=>$d->transferToClub(1,5,2,1,24,'Wrong officer',str_repeat('9',64),$proof),'out-of-scope sender refused');
denied(fn()=>$d->transferToClub(1,5,99,1,23,'Wrong club',str_repeat('9',64),$proof),'out-of-scope club refused');
denied(fn()=>$d->transferToClub(1,5,2,$p->divisionStock+1,23,'Too much',str_repeat('9',64),$proof),'insufficient stock refused');
denied(fn()=>$d->transferToClub(1,5,2,1,23,'Missing proof',str_repeat('9',64),[]),'sender proof required');
ok(snapshotImmediate66()===$before,'invalid dispatches leave records unchanged');
$p->failAudit=true;denied(fn()=>$d->transferToClub(1,5,2,3,23,'Injected audit failure',str_repeat('9',64),$proof),'audit failure aborts immediate transfer');$p->failAudit=false;
ok(snapshotImmediate66()===$before,'audit failure rolls back both inventories, evidence and transfer');
$p->requests[20]=(object)['status'=>'Pending','catalog_item_id'=>5,'requester_id'=>2,'quantity'=>4,'club_name'=>'Synthetic Club','requested_by'=>9];
$before=snapshotImmediate66();$p->failAudit=true;denied(fn()=>$d->decideClubRequest(1,20,23,'approve','Synthetic request',$proof),'approval audit failure aborts');$p->failAudit=false;
ok(snapshotImmediate66()===$before,'failed approval leaves request pending and stocks unchanged');
$d->decideClubRequest(1,20,23,'approve','Synthetic request',$proof);$requestTransfer=$id+1;
ok($p->requests[20]->status==='Approved'&&$p->transfers[$requestTransfer]->status==='Completed'&&$p->divisionStock===$startDivision-11&&$p->clubStock===$startClub+11&&$p->allocated===$startAllocated+11,'approved request moves stock exactly once');
$linked=array_values(array_filter($p->events,fn($e)=>$e->transfer_id===$requestTransfer));
ok(count($linked)===1&&$linked[0]->request_id===20&&$linked[0]->evidence_hash===$proof['hash'],'request and evidence links preserved');
$before=snapshotImmediate66();denied(fn()=>$d->decideClubRequest(1,20,23,'approve','Replay',$proof),'request approval replay blocked');ok(snapshotImmediate66()===$before,'request replay leaves records unchanged');
echo "$n immediate asset transfer mock checks passed. No MariaDB or email accessed.\n";
