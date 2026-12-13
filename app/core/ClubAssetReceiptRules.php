<?php
require_once __DIR__.'/ClubFundEvidence.php';

/** Physical assets only. No banking, inspection scheduling or email. */
final class ClubAssetReceiptRules {
    public const REASONS = ['ShortDelivery'=>'Short delivery','NotReceived'=>'Not received','Damaged'=>'Damaged items','WrongItem'=>'Incorrect item','Excess'=>'Excess delivery','Documentation'=>'Documentation mismatch','Other'=>'Other'];
    public static function quantity($value, bool $zero=false): int {
        if (!is_string($value) && !is_int($value)) throw new InvalidArgumentException('Enter a whole-number quantity.');
        $s=(string)$value;
        if (!preg_match('/^(0|[1-9][0-9]{0,9})$/D',$s) || (float)$s>2147483647 || (!$zero && $s==='0')) throw new InvalidArgumentException('Enter a valid whole-number quantity.');
        return (int)$s;
    }
    public static function date(string $value): string {
        $d=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        if (!$d || $d->format('Y-m-d')!==$value || $value<'1900-01-01' || $value>date('Y-m-d')) throw new InvalidArgumentException('Enter a valid physical verification date, not in the future.');
        return $value;
    }
    public static function proof(array $proof): void {
        $data=$proof['data']??null; $mime=$proof['mime']??null;
        $prefix=['application/pdf'=>'%PDF-','image/png'=>"\x89PNG\r\n\x1a\n",'image/jpeg'=>"\xFF\xD8\xFF"];
        if (!is_string($data) || !is_string($mime) || !isset($prefix[$mime]) || !str_starts_with($data,$prefix[$mime]) || strlen($data)<1 || strlen($data)>5242880 || ($proof['size']??null)!==strlen($data) || ($proof['hash']??null)!==hash('sha256',$data)) throw new InvalidArgumentException('Invalid evidence data.');
    }
    public static function token(string $token): string {
        if (!preg_match('/^[a-f0-9]{64}$/D',$token)) throw new InvalidArgumentException('Refresh the dispatch form.');
        return $token;
    }
    /** Rebuild state from append-only history; fail closed on inconsistent history. */
    public static function state(int $expected,array $events): array {
        $s=['version'=>0,'received'=>0,'remaining'=>$expected,'issue'=>'None','last'=>null];
        if ($expected<1 || !$events) throw new RuntimeException('Managed dispatch history is missing.');
        foreach ($events as $i=>$e) {
            $id=(int)$e->event_id; $type=$e->event_type; $q=$e->quantity===null?null:(int)$e->quantity;
            if ($id<=$s['version'] || ($i===0 && ($type!=='Dispatch' || $q!==$expected || $e->related_event_id!==null))) throw new RuntimeException('Invalid dispatch history.');
            if ($i>0) {
                if ((int)$e->related_event_id!==$s['version']) throw new RuntimeException('Invalid receipt event chain.');
                self::transition($s,$type,$q,$e->reason_code??'');
                if ($type==='Receipt') {
                    if ((int)$e->previous_received!==$s['received'] || $e->previous_received===null) throw new RuntimeException('Invalid receipt quantity chain.');
                    $s['received']+=$q; $s['remaining']-=$q; $s['issue']='None';
                } elseif ($type==='Observation' || $type==='Reject') $s['issue']='Open';
                elseif ($type==='Response') $s['issue']='Responded';
                elseif ($type==='Accept') $s['issue']='Accepted';
            }
            $s['version']=$id; $s['last']=$e;
        }
        return $s;
    }
    public static function transition(array $s,string $type,?int $q,string $reason=''): void {
        $remaining=$s['remaining']; $issue=$s['issue'];
        if ($remaining<1) throw new RuntimeException('This delivery is already complete.');
        $allowed=['None'=>['Receipt','Observation'],'Open'=>['Response'],'Responded'=>['Accept','Reject'],'Accepted'=>['Receipt','Observation']];
        if (!in_array($type,$allowed[$issue]??[],true)) throw new RuntimeException('This action is not available in the current receipt state.');
        if ($type==='Response') {
            if ($q!==null) throw new InvalidArgumentException('A response does not record stock.');
            return;
        }
        if ($q===null || $q<0 || $q>$remaining) throw new InvalidArgumentException('Quantity must not exceed the outstanding dispatch.');
        if ($type==='Receipt' && ($q<1 || ($issue==='Accepted' && $q!==$remaining))) throw new InvalidArgumentException('Confirm a positive quantity; after acceptance confirm the full verified outstanding balance or report a new discrepancy.');
        if ($type==='Accept' && $q!==$remaining) throw new InvalidArgumentException('Accept only after all outstanding correct, serviceable units are physically verified.');
        if (in_array($type,['Observation','Reject'],true)) {
            if (!isset(self::REASONS[$reason]) || ($reason==='NotReceived' && $q!==0) || ($reason==='ShortDelivery' && $q>=$remaining)) throw new InvalidArgumentException('Choose a discrepancy reason consistent with the verified quantity.');
        }
    }
}
