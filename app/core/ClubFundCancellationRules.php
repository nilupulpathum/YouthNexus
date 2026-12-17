<?php
require_once __DIR__.'/ClubFundEvidence.php';
require_once __DIR__.'/ClubAssetReceiptRules.php';
final class ClubFundCancellationRules {
    public static function held(?string $a): bool { return in_array($a,['Request','Confirm','Approve'],true); }
    public static function label(?string $a): string { return match($a){'Request'=>'Awaiting club confirmation','Confirm'=>'Awaiting coordinator approval','Approve'=>'Approved — awaiting reversal','Reject'=>'Rejected','Withdraw'=>'Withdrawn','Execute'=>'Cancelled / reversed',default=>'No cancellation request'}; }
    public static function actions(?string $a,string $role): array {
        return match($role){
            'DivisionalTreasurer'=>match($a){null,'Reject','Withdraw'=>['Request'],'Request','Confirm'=>['Withdraw'],'Approve'=>['Execute','Withdraw'],default=>[]},
            'ClubTreasurer'=>$a==='Request'?['Confirm','Reject']:[],
            'DivisionalCoordinator'=>$a==='Confirm'?['Approve','Reject']:[], default=>[]};
    }
    public static function authorize(array $s,string $a,string $role,int $actor): void {
        if ($actor<1 || !in_array($a,self::actions($s['action'],$role),true)) throw new RuntimeException('Action not available for your role or current state.');
        if (($a==='Confirm'||$a==='Approve') && ($actor===$s['requester'] || $actor===$s['confirmer'])) throw new RuntimeException('Independent officers must review this request.');
        if ($a==='Execute' && (!$s['approver'] || !$s['confirmer'] || in_array($actor,[$s['approver'],$s['confirmer']],true))) throw new RuntimeException('Independent club confirmation and coordinator approval required.');
    }
    public static function state(array $events): array {
        $s=['action'=>null,'version'=>0,'requester'=>null,'confirmer'=>null,'approver'=>null,'request'=>null];
        foreach($events as $e){
            if ((int)$e->event_id<=$s['version'] || ($s['version']===0?$e->related_event_id!==null:(int)$e->related_event_id!==$s['version'])) throw new RuntimeException('Invalid cancellation history chain.');
            self::authorize($s,$e->action,$e->actor_role,(int)$e->actor_user_id);
            if ($e->action==='Request') { $s['request']=$e; $s['requester']=(int)$e->actor_user_id; $s['confirmer']=$s['approver']=null; }
            elseif ((int)$e->reconciliation_version!==(int)$s['request']->reconciliation_version) throw new RuntimeException('Cancellation reconciliation snapshot changed.');
            if($e->action==='Confirm') $s['confirmer']=(int)$e->actor_user_id;
            if($e->action==='Approve') $s['approver']=(int)$e->actor_user_id;
            $s['action']=$e->action; $s['version']=(int)$e->event_id;
        }
        return $s;
    }
    public static function eligible(object $f,array $r): bool {
        return $f->status==='Processing' && (int)$f->managed_dispatch===1 && in_array($f->club_status,['Active','Flagged'],true) && (int)$f->source_bank_account_id>0 && (int)$f->recipient_bank_account_id>0 && $r['paid']>0 && !$r['receipt'] && $r['paid']<=ClubFundEvidence::cents((string)$f->amount);
    }
    public static function settlement(string $mode,string $amount,string $ref,string $date,array $r): array {
        $c=ClubFundEvidence::cents($amount,true); $ref=ClubFundEvidence::reference($ref); $date=ClubFundEvidence::bankDate($date);
        if (!in_array($mode,['NoDebit','Returned'],true) || ($mode==='NoDebit'&&$c!==0) || ($mode==='Returned'&&($c!==$r['paid']||$c===0))) throw new InvalidArgumentException('Select confirmed no debit (zero), or full return of all recorded effective payments. Partial refunds are not eligible.');
        if ($mode==='NoDebit' && $r['observed'] && ClubFundEvidence::cents((string)$r['observed']->amount,true)>0) throw new InvalidArgumentException('A positive recipient observation requires documented return or independent investigation; no-debit cancellation is not available.');
        foreach($r['payments'] as $p) if ($date<(string)$p['original']->bank_date) throw new InvalidArgumentException('Settlement cannot predate a recorded payment.');
        return [$mode,ClubFundEvidence::decimal($c),$ref,$date];
    }
    public static function sourceEntry(object $f,array $entries): object {
        $e=$entries[0]??null;
        if(count($entries)!==1||!$e||$e->type!=='Expense'||$e->status!=='Approved'||$e->owner_type!=='Division'||$e->owner_level!=='Divisional'||(int)$e->owner_id!==(int)$f->from_id||$e->ledger_status!=='Active'||$e->reversal_of_entry_id!==null||$e->void_request_id!==null||ClubFundEvidence::cents((string)$e->amount)!==ClubFundEvidence::cents((string)$f->amount)) throw new RuntimeException('Original division commitment is not the sole eligible ledger entry.');
        return $e;
    }
}
