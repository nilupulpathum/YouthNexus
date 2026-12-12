<?php
// Synthetic report projection, PDF and CSV checks only. No database or mail access.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require_once __DIR__.'/../app/core/DivisionalAssetReportPresentation.php';
require_once __DIR__.'/../app/core/DivisionalReportPdf.php';
require_once __DIR__.'/../app/core/Controller.php';
require_once __DIR__.'/../app/controllers/Divisionalreports.php';
function fixtureCompact68b(): array {
    $base=['reference'=>'TRF-0006','date'=>'2026-12-10','club'=>'Synthetic Club','item'=>'Training equipment / Sports','unit'=>'Sets','quantity'=>3,'received'=>0,'outstanding'=>0,'restored'=>3,'net'=>0,'disputed'=>0,'held'=>0,'status'=>'Cancelled / restored','notes'=>'Internal evidence note'];
    $rows=[array_replace($base,['reference'=>'MANAGED TOTAL']),$base,
        array_replace($base,['reference'=>'TRF-0007','item'=>'Laptop kit / Education','unit'=>'Kits','received'=>3,'restored'=>0,'net'=>3,'status'=>'Completed / verified']),
        array_replace($base,['reference'=>'TRF-0008','received'=>1,'outstanding'=>2,'restored'=>0,'disputed'=>2,'net'=>3,'status'=>'Discrepancy open']),
        array_replace($base,['reference'=>'TRF-0009','received'=>'-','outstanding'=>'-','restored'=>'-','net'=>'-','status'=>'Legacy: Completed (unverified)']),
        array_replace($base,['reference'=>'TRF-0010','received'=>'-','outstanding'=>'-','restored'=>'-','status'=>'REVIEW: inconsistent history']),
        array_replace($base,['reference'=>'BREAKDOWN'])];
    return ['asset_reporting_version'=>1,'detail_count'=>5,'basis'=>'Original stored reporting basis.', 'kpis'=>[['label'=>'Managed transfers','value'=>3],['label'=>'Outstanding transfers','value'=>1],['label'=>'Legacy transfers','value'=>1],['label'=>'Histories to review','value'=>1]],'columns'=>array_combine(array_keys($base),array_keys($base)),'rows'=>$rows];
}
class CompactCsvModel68b {
    public function getReport($division,$id,$role) { if ($division!==7 || $role!=='DivisionalTreasurer') throw new RuntimeException('Wrong scope'); return (object)['report_id'=>$id]; }
    public function getReportData($division,$report) { $data=fixtureCompact68b(); $data['rows'][1]['club']='=1+1'; return $data; }
}
class CompactCsvController68b extends Divisionalreports { public function model($m) { return new CompactCsvModel68b(); } }
if (($argv[1]??'')==='--csv-fixture') {
    $_SESSION=['user_id'=>1,'division_id'=>7,'user_role'=>'DivisionalTreasurer'];
    (new CompactCsvController68b())->export(123);
}
$count=0;
function checkCompact68b(bool $pass,string $label): void { global $count; if (!$pass) throw new RuntimeException('FAIL '.$label); ++$count; echo "PASS $label\n"; }
try {
    $data=fixtureCompact68b(); $original=serialize($data); $compact=DivisionalAssetReportPresentation::compact($data);
    checkCompact68b(count($compact['rows'])===5 && $compact['detail_count']===5,'one row per transfer; summary and breakdown rows removed');
    checkCompact68b(serialize($data)===$original,'stored report data not modified');
    checkCompact68b(array_keys($compact['columns'])===['reference','date','club','item','unit','quantity','received','outstanding','restored','status'],'only standard transfer columns');
    checkCompact68b($compact['rows'][0]['restored']===3 && $compact['rows'][1]['received']===3,'receipt and restoration quantities unchanged');
    checkCompact68b($compact['rows'][2]['outstanding']===2 && $compact['rows'][2]['status']==='Discrepancy open','disputed transfer remains visible');
    checkCompact68b($compact['rows'][3]['received']==='-' && str_starts_with($compact['rows'][3]['status'],'Legacy:'),'legacy quantities not inferred');
    checkCompact68b($compact['rows'][4]['received']==='-' && str_starts_with($compact['rows'][4]['status'],'REVIEW:'),'inconsistent history visible');
    checkCompact68b(array_column($compact['kpis'],'value')===[5,1,1,1],'summary counts preserved');
    checkCompact68b(DivisionalAssetReportPresentation::compact($compact)===$compact,'projection idempotent');
    $legacy=['kpis'=>[],'rows'=>[['quantity'=>6]],'columns'=>['quantity'=>'Quantity']];
    checkCompact68b(DivisionalAssetReportPresentation::compact($legacy)===$legacy,'pre-6.8b and other report formats unchanged');
    $empty=$data; $empty['rows']=[]; $empty['kpis']=[]; $empty=DivisionalAssetReportPresentation::compact($empty);
    checkCompact68b($empty['rows']===[] && $empty['detail_count']===0,'empty report supported');
    $record=(object)['type_name'=>'Asset Transfer Report','report_id'=>123,'date_range_start'=>'2026-12-01','date_range_end'=>'2026-12-31','generated_at'=>'2026-12-10 15:00:00','generated_by_name'=>'Synthetic Treasurer'];
    $division=(object)['division_name'=>'Synthetic Division'];
    $pdf=DivisionalReportPdf::render($record,$division,$compact);
    checkCompact68b(str_starts_with($pdf,'%PDF-1.4') && !str_contains($pdf,'MANAGED TOTAL') && !str_contains($pdf,'BREAKDOWN') && str_contains($pdf,'TRF-0006') && str_contains($pdf,'RESTORED'),'compact PDF retains transfer detail only');
    $long=$compact; $long['rows'][0]['item']=str_repeat('Long synthetic asset name ',300); $multi=DivisionalReportPdf::render($record,$division,$long);
    checkCompact68b(substr_count($multi,'/Type /Page ')>1 && str_contains($multi,'continued'),'long asset names still paginate');
    if (($argv[1]??'')==='--pdf-base64') echo base64_encode($pdf).PHP_EOL;
    echo "$count compact report checks passed. No database or email accessed.\n";
} catch(Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1); }
