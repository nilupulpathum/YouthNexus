<?php
if (PHP_SAPI!=='cli') { http_response_code(403); exit(1); }
require __DIR__.'/../app/core/ClubAssetReceiptRules.php';
$n=0;
function ok66($v,$label){global $n;if(!$v)throw new RuntimeException('FAIL '.$label);++$n;echo "PASS $label\n";}
function denied66($fn,$label){try{$fn();}catch(InvalidArgumentException|RuntimeException $e){ok66(true,$label);return;}throw new RuntimeException('FAIL accepted '.$label);}
foreach(['0','-1','1.0','1e2','1.5','2147483648','abc','01',[],true] as $v) denied66(fn()=>ClubAssetReceiptRules::quantity($v),'invalid quantity '.json_encode($v));
ok66(ClubAssetReceiptRules::quantity('2147483647')===2147483647,'maximum signed INT');
ok66(ClubAssetReceiptRules::quantity('0',true)===0,'zero observation');
denied66(fn()=>ClubAssetReceiptRules::date('2025-02-30'),'impossible date');
denied66(fn()=>ClubAssetReceiptRules::date('2999-01-01'),'future date');
denied66(fn()=>ClubAssetReceiptRules::token('abc'),'invalid dispatch token');
$proof=['mime'=>'application/pdf','data'=>'%PDF-test','size'=>9,'hash'=>hash('sha256','%PDF-test')];
ClubAssetReceiptRules::proof($proof);ok66(true,'valid evidence metadata');
denied66(fn()=>ClubAssetReceiptRules::proof(array_replace($proof,['hash'=>str_repeat('0',64)])),'hash mismatch');
denied66(fn()=>ClubAssetReceiptRules::proof(array_replace($proof,['size'=>8])),'size mismatch');
denied66(fn()=>ClubAssetReceiptRules::proof(array_replace($proof,['mime'=>'image/png'])),'content signature mismatch');
function event66($id,$type,$q,$related=null,$prior=null,$reason=null){return (object)['event_id'=>$id,'event_type'=>$type,'quantity'=>$q,'related_event_id'=>$related,'previous_received'=>$prior,'reason_code'=>$reason];}
$events=[event66(1,'Dispatch',20)];
$s=ClubAssetReceiptRules::state(20,$events);ok66($s['received']===0&&$s['remaining']===20,'dispatch posts no club receipt');
denied66(fn()=>ClubAssetReceiptRules::transition($s,'Receipt',21),'overreceipt');
denied66(fn()=>ClubAssetReceiptRules::transition($s,'Receipt',0),'zero receipt');
denied66(fn()=>ClubAssetReceiptRules::transition($s,'Observation',20,'ShortDelivery'),'inconsistent shortage');
denied66(fn()=>ClubAssetReceiptRules::transition($s,'Observation',1,'NotReceived'),'inconsistent no delivery');
$events[]=event66(2,'Receipt',15,1,0);$s=ClubAssetReceiptRules::state(20,$events);ok66($s['received']===15&&$s['remaining']===5,'partial receipt');
$events[]=event66(3,'Observation',0,2,null,'NotReceived');$s=ClubAssetReceiptRules::state(20,$events);denied66(fn()=>ClubAssetReceiptRules::transition($s,'Receipt',5),'open issue holds receipt');
$events[]=event66(4,'Response',null,3);$s=ClubAssetReceiptRules::state(20,$events);denied66(fn()=>ClubAssetReceiptRules::transition($s,'Accept',4),'premature acceptance');
$events[]=event66(5,'Reject',0,4,null,'Damaged');$s=ClubAssetReceiptRules::state(20,$events);ok66($s['issue']==='Open','rejection reopens');
$events[]=event66(6,'Response',null,5);$events[]=event66(7,'Accept',5,6);$s=ClubAssetReceiptRules::state(20,$events);ok66($s['issue']==='Accepted'&&$s['received']===15,'acceptance does not credit');
denied66(fn()=>ClubAssetReceiptRules::transition($s,'Receipt',4),'accepted resolution requires full balance');
denied66(fn()=>ClubAssetReceiptRules::state(20,[...$events,event66(8,'Receipt',5,7,0)]),'duplicate prior quantity rejected');
denied66(fn()=>ClubAssetReceiptRules::state(20,[...$events,event66(8,'Receipt',5,6,15)]),'broken chain rejected');
$events[]=event66(8,'Receipt',5,7,15);$s=ClubAssetReceiptRules::state(20,$events);ok66($s['remaining']===0&&$s['received']===20,'completion exact');
denied66(fn()=>ClubAssetReceiptRules::transition($s,'Receipt',1),'completed transfer rejects further receipt');
echo "$n rule tests passed. No database or email accessed.\n";
