<?php
/** Explicit data-only settlement of verified legacy National -> Zonal pairs. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require_once __DIR__.'/divisional_upgrade.php';

function nrCents(string $amount): int {
    s71need((bool)preg_match('/^([0-9]{1,13})(?:\.([0-9]{1,2}))?$/D',$amount,$m),'Invalid stored money amount.');
    return (int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
}
/** Classify only Processing rows; an ambiguous row is never auto-settled. */
function nrClassify(array $f,array $entries,array $markers): string {
    if($f['from_level']!=='National'||$f['to_level']!=='Zonal'||$f['status']!=='Processing') return 'outside';
    $amount=nrCents((string)$f['amount']);if($amount<=0) return 'blocked';
    if(in_array('ZonalFundReceived',$markers,true)||in_array('NationalFundLegacySettled',$markers,true)) return 'blocked';
    $dispatch=count(array_filter($markers,fn($m)=>$m==='NationalFundDispatched'));
    $debits=0;$credits=0;
    foreach($entries as $e) {
        if($e['status']!=='Approved'||nrCents((string)$e['amount'])!==$amount||$e['reversal_of_entry_id']!==null||$e['void_request_id']!==null||!empty($e['reversed'])) return 'blocked';
        if($e['type']==='Expense'&&$e['owner_level']==='National') $debits++;
        elseif($e['type']==='Income'&&$e['owner_level']==='Zonal'&&$e['owner_type']==='Zone'&&(int)$e['owner_id']===(int)$f['to_id']) $credits++;
        else return 'blocked';
    }
    if($dispatch===1&&count($entries)===1&&$debits===1) return 'pending';
    if($dispatch===0&&count($entries)===2&&$debits===1&&$credits===1) return 'legacy';
    return 'blocked';
}
function nrPlan(PDO $p,bool $lock): array {
    $suffix=$lock?' FOR UPDATE':'';
    $rows=$p->query("SELECT allocation_id,from_level,to_level,to_id,status,amount FROM FundAllocation WHERE from_level='National' AND to_level='Zonal' AND status='Processing' ORDER BY allocation_id".$suffix)->fetchAll();
    $entry=$p->prepare("SELECT e.*,l.owner_type,l.owner_level,l.owner_id,EXISTS(SELECT 1 FROM LedgerEntry r WHERE r.reversal_of_entry_id=e.entry_id) AS reversed FROM LedgerEntry e JOIN Ledger l ON l.ledger_id=e.ledger_id WHERE e.allocation_id=? ORDER BY e.entry_id".$suffix);
    $marker=$p->prepare("SELECT action_type FROM AuditLog WHERE target_entity='FundAllocation' AND target_id=? AND action_type IN ('NationalFundDispatched','ZonalFundReceived','NationalFundLegacySettled') ORDER BY log_id".$suffix);
    $plan=['legacy'=>[],'pending'=>[],'blocked'=>[]];
    foreach($rows as $f) {
        $id=(int)$f['allocation_id'];$entry->execute([$id]);$entries=$entry->fetchAll();$marker->execute([$id]);$markers=$marker->fetchAll(PDO::FETCH_COLUMN);
        $plan[nrClassify($f,$entries,$markers)][]=$id;
    }
    return $plan;
}
function nrMigration(array $args): int {
    $p=null;
    try {
        $o=duOptions($args);$p=duConnection($o);$state=duProfile($p);
        echo 'Database: '.$o['--database'].'; exact profile: '.$state.PHP_EOL;
        $apply=$o['mode']==='apply';if($apply) $p->beginTransaction();
        $plan=nrPlan($p,$apply);
        foreach($plan as $kind=>$ids) echo $kind.': '.count($ids).($ids?' (allocation IDs '.implode(', ',$ids).')':'').PHP_EOL;
        s71need(!$plan['blocked'],'Ambiguous National transfers require manual review; no settlement performed.');
        if($o['mode']==='verify') s71need(!$plan['legacy'],'Verified legacy pairs still await settlement.');
        if($apply&&$plan['legacy']) {
            $actor=(int)$p->query("SELECT user_id FROM User WHERE role='NYSCAdministrator' AND status='Active' ORDER BY user_id LIMIT 1 FOR UPDATE")->fetchColumn();
            s71need($actor>0,'Active NYSC administrator required for migration audit attribution.');
            $settle=$p->prepare("UPDATE FundAllocation SET status='Completed' WHERE allocation_id=? AND from_level='National' AND to_level='Zonal' AND status='Processing'");
            $audit=$p->prepare("INSERT INTO AuditLog (actor_user_id,action_type,target_entity,target_id,details) VALUES (?,'NationalFundLegacySettled','FundAllocation',?,'System migration: verified existing approved debit/credit pair; no new ledger posting. Actor is migration attribution, not a receipt confirmation.')");
            foreach($plan['legacy'] as $id) { $settle->execute([$id]);s71need($settle->rowCount()===1,'Allocation changed during settlement.');$audit->execute([$actor,$id]); }
            $after=nrPlan($p,true);s71need(!$after['legacy']&&!$after['blocked']&&$after['pending']===$plan['pending'],'Settlement postcondition failed.');
        }
        if($apply) $p->commit();
        echo $apply?"NATIONAL RECEIPT SETTLEMENT COMPLETE. No ledger entries or balances changed.\n":($o['mode']==='verify'?"NATIONAL RECEIPT DATA VERIFIED.\n":"NATIONAL RECEIPT REVIEW PASSED. No changes.\n");return 0;
    } catch(Throwable $e) {
        if($p&&$p->inTransaction()) $p->rollBack();
        fwrite(STDERR,'FAIL national receipts: '.($e instanceof PDOException?'SQLSTATE '.$e->getCode():$e->getMessage())."\nNo settlement committed by this failed run.\n");return 1;
    }
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) exit(nrMigration(array_slice($argv,1)));
