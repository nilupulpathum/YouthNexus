<?php
// Database-independent report policy and model-routing tests. No mail or database connection.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require_once __DIR__ . '/../app/core/Model.php';
require_once __DIR__ . '/../app/models/DivisionalReportModel.php';
require_once __DIR__ . '/../app/core/DivisionalReportPdf.php';
$checks=0;
function check68(bool $ok,string $label): void { global $checks; if (!$ok) throw new RuntimeException('FAIL '.$label); $checks++; echo "PASS $label\n"; }
function raises68(callable $fn,string $label):void { try { $fn(); } catch (Throwable $e) { check68(true,$label); return; } check68(false,$label); }
function entry68(string $amount,string $type,string $category,int $rev=0,int $reconciled=0): object { return (object)['amount'=>$amount,'type'=>$type,'category'=>$category,'allocation_reversal'=>$rev,'reconciled'=>$reconciled]; }
function alloc68(string $ref,string $status,string $amount,string $committed='0',string $restored='0',string $credit='0',int $receipt=0,int $issue=0,?string $action=null):object {
    return (object)['reference_no'=>$ref,'club_name'=>'Synthetic Club','transfer_date'=>'2026-01-02','fund_category'=>'Digital Skills','disbursement_method'=>'RTGS','status'=>$status,'amount'=>$amount,'committed'=>$committed,'restored'=>$restored,'club_credit'=>$credit,'receipt_event'=>$receipt,'open_issue'=>$issue,'cancellation_action'=>$action];
}
try {
    $f=DivisionalFinancialReporting::class;
    check68($f::cents('0.01')===1,'exact cents');
    check68($f::cents('9999999999999.99')===999999999999999,'large DECIMAL exact');
    check68($f::cents('-1.20')===-120,'signed decimal');
    check68($f::money(-123456789)==='LKR -1,234,567.89','signed amount formatting');
    raises68(fn()=>$f::cents('1.001'),'fractional cent refused');
    raises68(fn()=>$f::cents('92233720368547758.08'),'decimal overflow refused');
    raises68(fn()=>$f::add(PHP_INT_MAX,1),'total overflow refused');
    raises68(fn()=>$f::add(-PHP_INT_MAX,-1),'negative overflow refused');
    $ledger=[entry68('10000.01','Income','Grant',0,1),entry68('1000.00','Expense','Equipment'),entry68('1000.00','Income','Equipment',1),entry68('250.25','Expense','Operations'),entry68('5.00','Income','Allocation Reversal')];
    $summary=$f::financial($ledger); $total=end($summary['rows']);
    check68($total['income']==='LKR 10,005.01','only linked reversal excluded from income');
    check68($total['gross']==='LKR 1,250.25','original expenses retained');
    check68($total['restored']==='LKR 1,000.00','full commitment restoration');
    check68($total['net']==='LKR 250.25','net expenses');
    check68($total['movement']==='LKR 9,754.76','net movement equals signed ledger postings');
    check68($total['entries']===5 && $total['reconciled']===1,'entry and reconciliation counts preserved');
    $equipment=array_values(array_filter($summary['rows'],fn($r)=>$r['category']==='Equipment'))[0];
    check68($equipment['net']==='LKR 0.00','offset original category');
    $later=$f::financial([entry68('1000.00','Income','Equipment',1)]); $t=end($later['rows']);
    check68($t['income']==='LKR 0.00' && $t['net']==='LKR -1,000.00' && $t['movement']==='LKR 1,000.00','later-period restoration negative net expense');
    check68($f::financial([])['rows']===[] && $f::financial([])['kpis'][0]['value']==='LKR 0.00','empty ledger report');
    $a=[alloc68('REVERSED','Failed','1000','1000','1000','0',0,0,'Execute'),alloc68('COMPLETE','Completed','250','250','0','250',1),alloc68('PENDING','PendingApproval','500'),alloc68('REJECTED','Rejected','100'),alloc68('DISPUTED','Processing','800','800','0','0',0,1),alloc68('HELD','Processing','100','100','0','0',0,0,'Approve'),alloc68('FAILED','Failed','50','50'),alloc68('LEGACY','Completed','20'),alloc68('CREDIT','Completed','30','30','0','30')];
    $report=$f::allocations($a); $r=array_column($report['rows'],null,'reference');
    check68($r['TOTAL']['amount']==='LKR 2,850.00','record amounts separate from commitments');
    check68($r['TOTAL']['committed']==='LKR 2,230.00','gross posted commitments');
    check68($r['TOTAL']['net']==='LKR 1,230.00','net posted commitments');
    check68($r['TOTAL']['restored']==='LKR 1,000.00','reversal total counted once');
    check68($r['TOTAL']['outstanding']==='LKR 900.00','only Processing commitments outstanding');
    check68($r['TOTAL']['club_credit']==='LKR 280.00','posted club credits including historical credit');
    check68($r['REVERSED']['status']==='Cancelled / reversed','executed cancellation status');
    check68($r['COMPLETE']['status']==='Completed — evidenced credit','evidenced completed receipt');
    check68($r['PENDING']['net']==='LKR 0.00' && $r['REJECTED']['net']==='LKR 0.00','pending and rejected requests not committed');
    check68($r['DISPUTED']['status']==='Processing — discrepancy','unresolved discrepancy');
    check68($r['HELD']['status']==='Held — reversal pending' && $r['HELD']['net']==='LKR 100.00','approval not restoration');
    check68($r['FAILED']['status']==='Failed — not reversed here' && $r['FAILED']['net']==='LKR 50.00','legacy failed commitment retained');
    check68(str_contains($r['LEGACY']['status'],'not verified') && $r['LEGACY']['club_credit']==='LKR 0.00','legacy completion does not fabricate credit');
    check68(str_contains($r['CREDIT']['status'],'not verified'),'legacy credit not represented as evidenced receipt');
    check68($r['COMPLETE']['category']==='Digital Skills' && $r['COMPLETE']['method']==='RTGS','original category and method retained');
    check68($f::allocations([])['rows']===[],'empty allocation report');
    check68(str_contains($f::allocations([alloc68('BAD','Processing','10')])['rows'][0]['status'],'review ledger'),'unposted processing allocation flagged');
    check68(str_contains($f::allocations([alloc68('BAD','Failed','10','10','0','0',0,0,'Execute')])['rows'][0]['status'],'review ledger'),'unmatched executed reversal flagged');
    check68(str_contains($f::allocations([alloc68('R','Processing','10','10','0','0',0,0,'Request')])['rows'][0]['status'],'club confirmation'),'request hold');
    check68(str_contains($f::allocations([alloc68('R','Processing','10','10','0','0',0,0,'Confirm')])['rows'][0]['status'],'coordinator approval'),'club confirmation hold');
    check68(str_contains($f::allocations([alloc68('R','Processing','10','10','0','0',0,0,'Reject')])['rows'][0]['status'],'awaiting receipt'),'rejected request releases report hold');
    class ReportFixture68 extends DivisionalReportModel {
        public array $calls=[]; public array $fixtures=[];
        public function __construct() {}
        protected function resultSet($sql,$params=[]){$this->calls[]=[$sql,$params];return $this->fixtures;}
    }
    $m=new ReportFixture68; $m->fixtures=$ledger;
    $record=(object)['type_name'=>'Financial Summary','date_range_start'=>'2026-01-01','date_range_end'=>'2026-12-31','report_id'=>123,'generated_at'=>'2026-12-10 12:00:00','generated_by_name'=>'Synthetic Officer'];
    check68($m->buildReport(7,$record)===$summary && $m->calls[0][1]===[7,'2026-01-01','2026-12-31'],'financial model uses scoped period query');
    $old=['kpis'=>[['label'=>'Old','value'=>'Historical']],'columns'=>['old'=>'Old'],'rows'=>[['old'=>'unchanged']]];
    $record->data_snapshot=json_encode($old); $before=count($m->calls);
    check68($m->getReportData(7,$record)===$old && count($m->calls)===$before,'saved report snapshot unchanged and no rebuild');
    $record->data_snapshot=''; check68($m->getReportData(7,$record)['rebuilt']===true,'missing snapshot rebuild explicitly labelled');
    $record->type_name='fund allocation report'; $m->fixtures=$a;
    check68($m->buildReport(7,$record)===$report && end($m->calls)[1]===[7,7,'2026-01-01','2026-12-31'],'allocation model uses scoped cohort query');
    $pdf=DivisionalReportPdf::render($record,(object)['division_name'=>'Synthetic Division'],$report);
    check68(str_starts_with($pdf,'%PDF-1.4') && str_contains($pdf,'Net committed') && str_contains($pdf,'TOTAL'),'actual PDF renderer includes report totals');
    echo "$checks Stage 6.8a reporting checks passed. No MariaDB or email accessed.\n";
} catch(Throwable $e) { fwrite(STDERR,$e->getMessage()."\n");exit(1); }
