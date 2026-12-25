<?php
// Standalone print document regression; no DB, sessions, mail or dashboard chrome.
if(PHP_SAPI!=='cli'){http_response_code(403);exit(1);}
require_once __DIR__.'/../app/core/ClubFinanceAuditRules.php';
define('ROOT','/synthetic');
$count=0;
function printCheck(bool $ok,string $label):void {global $count;if(!$ok)throw new RuntimeException('FAIL '.$label);++$count;echo "PASS $label\n";}
function auditPrintFixture(int $revision,bool $empty=false):string {
    $audit=(object)['audit_id'=>42,'revision'=>2,'club_name'=>'Synthetic <Club>','division_name'=>'Synthetic Division','period_start'=>'2026-12-01','period_end'=>'2026-12-15','status'=>'Completed','outcome'=>'WithFindings','treasurer_name'=>'Treasurer','created_at'=>'2026-12-15 12:00:00','submitter_name'=>'Treasurer','submitted_at'=>'2026-12-15 12:10:00','coordinator_name'=>'Coordinator','completed_at'=>'2026-12-15 12:30:00'];
    $summary=['opening'=>'1000.00','income'=>'500.00','expenses'=>'250.00','closing'=>'1250.00'];
    $row=(object)['review_id'=>21,'entry_id'=>19,'entry_type'=>'Expense','entry_status'=>'Approved','ledger_amount'=>'250.00','receipt_amount'=>'200.00','review_status'=>'Mismatch','coordinator_status'=>'Confirmed','evidence_hash'=>str_repeat('a',64),'snapshot'=>(object)['reference_no'=>'LDG-0019','date'=>'2026-12-10','description'=>'Synthetic <script>receipt</script>','evidence_source'=>'Synthetic evidence','void_decisions'=>[]]];
    $void=(object)['void_request_id'=>9,'status'=>'Approved','reason'=>'Duplicate','remarks'=>'Synthetic remark','decided_name'=>'Treasurer','decided_at'=>'2026-12-15'];
    $voided=clone $row;$voided->entry_id=20;$voided->entry_status='Voided';$voided->snapshot=clone $row->snapshot;$voided->snapshot->reference_no='LDG-0020';$voided->snapshot->void_decisions=[$void];
    $items=$empty?[]:[$row,$voided];
    $logs=$empty?[]:[(object)['revision'=>1,'entry_id'=>19,'officer'=>'Coordinator','actor_role'=>'DivisionalCoordinator','created_at'=>'2026-12-15','action'=>'Entry confirmed','note'=>'Compare original receipt','details'=>'{"classification":"ledger"}']];
    ob_start();try{require __DIR__.'/../app/views/print/club-finance-audit.view.php';return ob_get_clean();}catch(Throwable $e){ob_end_clean();throw $e;}
}
try {
    $controller=file_get_contents(__DIR__.'/../app/controllers/Divisionalaudits.php');
    printCheck(str_contains($controller,"\$this->view('print/club-finance-audit',\$this->data(\$id,\$revision,false))"),'existing report action uses standalone template and original data guard');
    $html=auditPrintFixture(2);
    printCheck(str_starts_with($html,'<!doctype html>')&&str_contains($html,'</html>'),'complete standalone HTML document');
    printCheck(str_contains($html,'/assets/css/asset-inspection-report.css')&&str_contains($html,'@media print')&&str_contains($html,'window.print()'),'print stylesheet and print action preserved');
    printCheck(str_contains($html,'/divisionalaudits/detail/42/2')&&str_contains($html,'CA-42 · Revision 2'),'back link and revision heading preserved');
    printCheck(!str_contains($html,'dashboard-sidebar')&&!str_contains($html,'dashboard-topbar'),'no dashboard chrome in print document');
    printCheck(substr_count($html,'<table>')===4,'all four original report tables rendered');
    printCheck(str_contains($html,'Financial summary')&&str_contains($html,'Calculated closing balance')&&str_contains($html,'1,250.00'),'financial summary retained');
    printCheck(str_contains($html,'Ledger amount error identified')&&str_contains($html,'LDG-0019')&&str_contains($html,'50.00'),'original discrepancy and independent review retained');
    printCheck(str_contains($html,'VR-9')&&str_contains($html,'Duplicate')&&str_contains($html,'LDG-0020'),'void history retained');
    printCheck(str_contains($html,'Compare original receipt')&&str_contains($html,'do not rewrite this report'),'original notes and immutable report explanation retained');
    printCheck(str_contains($html,'Synthetic &lt;Club&gt;')&&str_contains($html,'&lt;script&gt;receipt&lt;/script&gt;')&&!str_contains($html,'<script>receipt</script>'),'untrusted names and descriptions escaped');
    $historical=auditPrintFixture(1);
    printCheck(str_contains($historical,'Historical revision (not final)')&&str_contains($historical,'/divisionalaudits/detail/42/1')&&!str_contains($historical,'Completed by'),'historical revision does not imply final completion');
    $empty=auditPrintFixture(2,true);
    printCheck(str_contains($empty,'No ledger entries in period.')&&str_contains($empty,'No findings recorded in this revision.'),'empty report renders safely');
    echo "$count club finance audit print checks passed. No database or email accessed.\n";
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
