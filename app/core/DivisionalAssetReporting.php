<?php
require_once __DIR__.'/ClubAssetCancellationRules.php';

/** Read-only reporting. Never posts stock, changes events, or infers legacy receipts. */
final class DivisionalAssetReporting {
    public const BASIS = 'Selected by original transfer date; lifecycle state and catalog labels at report generation, not at period end. Managed quantities only in totals; legacy/invalid rows are excluded and show recorded quantity only. Disputed and held are subsets of outstanding (open qty). Recv qty is historical verified receipt only; direct postings have zero outstanding and no receipt event; restored means stock returned; net dispatch = gross less restored. Totals and breakdowns repeat detail quantities; do not sum across row types. Not a current stock report.';
    private const AMOUNTS = ['quantity','received','outstanding','restored','net','disputed','held'];

    /** A single scoped query returns one row per event (not a receipt x cancellation join). */
    public static function fromJoinedRows(array $joined): array {
        $transfers=[]; $receipts=[]; $cancellations=[];
        foreach ($joined as $r) {
            $id=(int)$r->transfer_id;
            $transfers[$id]=$r;
            if ($r->history_kind==='Receipt') {
                $event=clone $r; $event->quantity=$r->event_quantity; $receipts[$id][]=$event;
            }
            elseif ($r->history_kind==='Cancellation') $cancellations[$id][]=$r;
        }
        return self::build(array_values($transfers),$receipts,$cancellations);
    }

    public static function build(array $transfers,array $receipts,array $cancellations): array {
        $rows=[]; $units=[]; $groups=[]; $managed=0; $legacy=0; $invalid=0; $outstandingTransfers=0;
        foreach ($transfers as $t) {
            $id=(int)$t->transfer_id;
            $events=$receipts[$id]??[]; $cancels=$cancellations[$id]??[];
            $row=['reference'=>'TRF-'.str_pad((string)$id,4,'0',STR_PAD_LEFT),'club'=>$t->club_name,
                'item'=>$t->item_name.' / '.$t->category,'unit'=>$t->unit,'date'=>$t->transfer_date,
                'quantity'=>(int)$t->quantity,'received'=>'-','outstanding'=>'-','restored'=>'-','net'=>'-',
                'disputed'=>'-','held'=>'-','status'=>'','notes'=>$t->notes?:'-'];
            if (!$events && !$cancels) {
                $legacy++; $row['status']='Legacy: '.$t->status.' (unverified)';
                $rows[]=$row; continue;
            }
            try {
                $q=ClubAssetReceiptRules::quantity($t->quantity);
                $s=ClubAssetReceiptRules::state($q,$events);
                $c=ClubAssetCancellationRules::state($cancels);
                foreach ($cancels as $ce) {
                    // A cancellation can only be initiated while dispatch is the sole receipt event.
                    if ((int)$ce->receipt_version!==(int)$events[0]->event_id) throw new RuntimeException('Invalid cancellation receipt reference.');
                }
                $executed=$c['action']==='Execute'; $hold=ClubAssetCancellationRules::held($c['action']);
                if (($executed || $hold) && (count($events)!==1 || $s['received']!==0)) throw new RuntimeException('Receipt conflicts with cancellation.');
                $direct = !empty($t->direct_posting);
                if ($direct && ($t->status !== 'Completed' || count($events) !== 1 || $cancels || $s['received'] !== 0)) throw new RuntimeException('Direct transfer history inconsistent.');
                $expected=$direct?'Completed':($executed?'Cancelled':($s['remaining']===0?'Completed':'In-Transit'));
                if ($t->status!==$expected) throw new RuntimeException('Stored transfer status conflicts with events.');
                if (trim((string)$t->unit)==='') throw new RuntimeException('Catalog unit missing.');
                $row['received']=$s['received']; $row['restored']=$executed?$q:0;
                $row['outstanding']=($executed || $direct)?0:$s['remaining'];
                $row['net']=$q-$row['restored'];
                $row['disputed']=in_array($s['issue'],['Open','Responded'],true)?$row['outstanding']:0;
                $row['held']=$hold?$row['outstanding']:0;
                $row['status']=match(true) {
                    $direct=>'Completed / direct posting', $executed=>'Cancelled / restored', $hold && $c['action']==='Approve'=>'Deletion approved', $hold=>'Deletion pending',
                    $s['issue']==='Open'=>'Discrepancy open', $s['issue']==='Responded'=>'Response awaiting review',
                    $s['issue']==='Accepted'=>'Resolution accepted; receipt pending', $s['remaining']===0=>'Completed / verified',
                    $s['received']>0=>'Partially received', default=>'Awaiting receipt',
                };
                if (in_array($c['action'],['Reject','Withdraw'],true)) $row['status'].='; deletion '.strtolower($c['action']==='Reject'?'rejected':'withdrawn');
            } catch (RuntimeException|InvalidArgumentException $e) {
                $invalid++; $row['status']='REVIEW: inconsistent history';
                $row['notes']=$e->getMessage().' | '.$row['notes'];
                $rows[]=$row; continue;
            }
            $managed++; if ($row['outstanding']>0) $outstandingTransfers++;
            $unitKey=json_encode([(string)$t->unit],JSON_THROW_ON_ERROR);
            $groupKey=json_encode([(int)$t->to_owner_id,(string)$t->category,(string)$t->unit],JSON_THROW_ON_ERROR);
            if (!isset($units[$unitKey])) $units[$unitKey]=self::summary('MANAGED TOTAL','All clubs','All categories',$t->unit);
            if (!isset($groups[$groupKey])) $groups[$groupKey]=self::summary('BREAKDOWN',$t->club_name,$t->category,$t->unit);
            foreach (self::AMOUNTS as $key) {
                $units[$unitKey][$key]=self::add($units[$unitKey][$key],$row[$key]);
                $groups[$groupKey][$key]=self::add($groups[$groupKey][$key],$row[$key]);
            }
            $rows[]=$row;
        }
        $detailCount=count($rows);
        ksort($units); ksort($groups);
        $rows=array_merge(array_values($units),$rows,array_values($groups));
        return ['asset_reporting_version'=>1,'detail_count'=>$detailCount,'basis'=>self::BASIS,
            'kpis'=>[
                ['label'=>'Managed transfers','value'=>$managed],['label'=>'Outstanding transfers','value'=>$outstandingTransfers],
                ['label'=>'Legacy transfers','value'=>$legacy],['label'=>'Histories to review','value'=>$invalid],
            ],'columns'=>['reference'=>'Transfer / row type','club'=>'Club','item'=>'Asset / category','unit'=>'Unit','date'=>'Dispatch date',
                'quantity'=>'Recorded qty / gross','received'=>'Verified receipt','outstanding'=>'Outstanding','restored'=>'Restored','net'=>'Net dispatch','disputed'=>'Disputed','held'=>'Deletion held','status'=>'Lifecycle state','notes'=>'Notes'],
            'rows'=>$rows];
    }
    private static function summary(string $ref,string $club,string $item,string $unit): array {
        return ['reference'=>$ref,'club'=>$club,'item'=>$item,'unit'=>$unit,'date'=>'-',
            'quantity'=>0,'received'=>0,'outstanding'=>0,'restored'=>0,'net'=>0,'disputed'=>0,'held'=>0,
            'status'=>'Managed only','notes'=>'-'];
    }
    private static function add(int $a,int $b): int {
        if ($a<0 || $b<0 || $a>PHP_INT_MAX-$b) throw new RuntimeException('Report quantity overflow.');
        return $a+$b;
    }
}
