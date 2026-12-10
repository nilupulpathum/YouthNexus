<?php
/** Pure rule tests only: never reads config, connects to a database, or sends mail. */
if (PHP_SAPI!=='cli') { http_response_code(403); exit(1); }
class Model {} // Pure summarize() does not require a database.
require_once __DIR__.'/../app/models/ClubFundReconciliationModel.php';
$count=0;
function check65(bool $ok,string $label): void { global $count; if (!$ok) throw new RuntimeException('FAIL: '.$label); ++$count; echo "PASS: $label\n"; }
function rejects65(callable $call,string $label): void { try { $call(); } catch (InvalidArgumentException|RuntimeException $e) { check65(true,$label); return; } check65(false,$label); }
function event65($id,$type,$amount=null,$related=null): object { return (object)['event_id'=>$id,'event_type'=>$type,'amount'=>$amount,'related_event_id'=>$related]; }
check65(ClubFundEvidence::cents('20000.01')===2000001,'exact cents');
check65(ClubFundEvidence::decimal(2000001)==='20000.01','decimal formatting');
check65(ClubFundEvidence::cents('0.00',true)===0,'zero observation allowed');
foreach (['0','-1','1.001','1e3','abc','10000000000000'] as $bad) rejects65(fn()=>ClubFundEvidence::cents($bad),'invalid payment '.$bad);
rejects65(fn()=>ClubFundEvidence::bankDate('2026-02-30'),'invalid calendar date');
rejects65(fn()=>ClubFundEvidence::bankDate('2999-01-01'),'future date');
rejects65(fn()=>ClubFundEvidence::reference(' '),'missing bank reference');
check65(ClubFundEvidence::reference('',true)==='','zero-receipt reference optional');
check65(ClubFundEvidence::referenceKey('sender',7,'REF 001')===ClubFundEvidence::referenceKey('sender',7,'ref001'),'duplicate reference normalization');
check65(ClubFundEvidence::referenceKey('sender',7,'REF001')!==ClubFundEvidence::referenceKey('sender',8,'REF001'),'reference scoped to account');
check65(ClubFundEvidence::referenceKey('sender',7,'REF001')!==ClubFundEvidence::referenceKey('recipient',7,'REF001'),'reference scoped to direction');
$events=[event65(1,'Payment','20000.00'),event65(2,'Observation','18000.00'),event65(3,'Correction','18000.00',1),event65(4,'Supplement','2000.00'),event65(5,'Response'),event65(6,'Accept','20000.00')];
$s=ClubFundReconciliationModel::summarize($events);
check65($s['paid']===2000000 && count($s['payments'])===2,'correction replaces effective amount without double counting');
check65($s['payments'][1]['original']->amount==='20000.00' && $s['payments'][1]['effective']->amount==='18000.00','historical original retained');
check65($s['accepted']->event_id===6 && $s['observed']->amount==='20000.00','acceptance snapshot retained');
$s=ClubFundReconciliationModel::summarize(array_merge($events,[event65(7,'Observation','19000.00')]));
check65($s['accepted']===null && $s['observed']->amount==='19000.00','new discrepancy invalidates prior acceptance');
$s=ClubFundReconciliationModel::summarize(array_merge($events,[event65(7,'Receipt','20000.00',6)]));
check65($s['receipt']->event_id===7 && $s['accepted']===null && $s['version']===7,'final receipt event tracked');
rejects65(fn()=>ClubFundReconciliationModel::summarize([event65(1,'Correction','100.00',999)]),'orphan correction refused');
echo "$count rule tests passed. No database accessed.\n";
