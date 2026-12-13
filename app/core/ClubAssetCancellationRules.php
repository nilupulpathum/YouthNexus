<?php
require_once __DIR__.'/ClubAssetReceiptRules.php';

/** Controlled deletion means cancellation, never removal of financial/inventory history. */
final class ClubAssetCancellationRules {
    public static function held(?string $action): bool { return in_array($action,['Request','Approve'],true); }
    public static function label(?string $action): string {
        return match($action){'Request'=>'Deletion approval pending','Approve'=>'Deletion approved — awaiting treasurer','Reject'=>'Deletion rejected','Withdraw'=>'Deletion request withdrawn','Execute'=>'Cancelled',default=>'No deletion request'};
    }
    public static function eligible($transfer,?array $receipt): bool {
        return $transfer->status==='In-Transit' && $receipt!==null && $receipt['received']===0 && $receipt['issue']==='None' && $receipt['last']->event_type==='Dispatch';
    }
    public static function transition(?string $previous,string $action): void {
        $allowed=match($previous){null,'Reject','Withdraw'=>['Request'],'Request'=>['Approve','Reject','Withdraw'],'Approve'=>['Execute','Withdraw'],default=>[]};
        if (!in_array($action,$allowed,true)) throw new RuntimeException('This deletion action is no longer available. Refresh the page.');
    }
    public static function authorize(string $role,string $action,int $actor,?int $requester,?int $approver): void {
        $expected=in_array($action,['Approve','Reject'],true)?'DivisionalCoordinator':'DivisionalTreasurer';
        if ($role!==$expected || $actor<1 || ($action!=='Request' && !$requester)) throw new RuntimeException('Deletion action not authorized.');
        if (in_array($action,['Approve','Reject'],true) && $actor===$requester) throw new RuntimeException('The requester cannot review their own deletion request.');
        if ($action==='Execute' && (!$approver || $actor===$approver)) throw new RuntimeException('An independent coordinator approval is required.');
    }
    public static function state(array $events): array {
        $s=['version'=>0,'action'=>null,'requester'=>null,'approver'=>null,'receipt_version'=>null];
        foreach($events as $e) {
            $id=(int)$e->event_id; $actor=(int)$e->actor_user_id; $type=$e->action;
            if ($id<=$s['version'] || ($s['version']===0 ? $e->related_event_id!==null : (int)$e->related_event_id!==$s['version'])) throw new RuntimeException('Invalid cancellation chain.');
            self::transition($s['action'],$type);
            self::authorize(in_array($type,['Approve','Reject'],true)?'DivisionalCoordinator':'DivisionalTreasurer',$type,$actor,$s['requester'],$s['approver']);
            if ($type==='Request') { $s['requester']=$actor; $s['approver']=null; $s['receipt_version']=(int)$e->receipt_version; }
            elseif ((int)$e->receipt_version!==$s['receipt_version']) throw new RuntimeException('Cancellation receipt version changed.');
            if ($type==='Approve') $s['approver']=$actor;
            $s['version']=$id; $s['action']=$type;
        }
        return $s;
    }
}
