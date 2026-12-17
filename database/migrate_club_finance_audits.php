<?php
/** Guarded additive extension of the verified quantity-inspection + notes schema. */
if(PHP_SAPI!=='cli'){http_response_code(403);exit(1);}
require_once __DIR__.'/migrate_quantity_inspections.php';
function caReference(): array {
    $id='int(11)';$money='decimal(15,2)';$status="enum('InProgress','AwaitingReview','Returned','Completed','Cancelled')";
    $defs=[
      'clubaudit'=>[
        'columns'=>['audit_id'=>[$id,false,true],'club_id'=>[$id,false],'division_id'=>[$id,false],'ledger_id'=>[$id,false],'active_club_id'=>[$id,true],'period_start'=>['date',false],'period_end'=>['date',false],'status'=>[$status,false],'revision'=>[$id,false],'version'=>[$id,false],'source_hash'=>['varchar(64)',false],'opening_balance'=>[$money,false],'total_income'=>[$money,false],'total_expenses'=>[$money,false],'closing_balance'=>[$money,false],'created_by'=>[$id,false],'created_at'=>['datetime',false],'submitted_by'=>[$id,true],'submitted_at'=>['datetime',true],'completed_by'=>[$id,true],'completed_at'=>['datetime',true],'outcome'=>["enum('NoFindings','WithFindings')",true]],
        'keys'=>['PRIMARY'=>[true,['audit_id']],'uq_ca_active'=>[true,['active_club_id']],'idx_ca_division'=>[false,['division_id','status']]],
        'fk'=>['fk_ca_club'=>['club_id','club','club_id'],'fk_ca_division'=>['division_id','division','division_id'],'fk_ca_ledger'=>['ledger_id','ledger','ledger_id'],'fk_ca_creator'=>['created_by','user','user_id'],'fk_ca_submitter'=>['submitted_by','user','user_id'],'fk_ca_completer'=>['completed_by','user','user_id']],
        'checks'=>['ck_ca_active'=>"(status IN ('InProgress','AwaitingReview','Returned') AND active_club_id IS NOT NULL AND active_club_id=club_id) OR (status IN ('Completed','Cancelled') AND active_club_id IS NULL)",'ck_ca_period'=>'period_start<=period_end AND revision>=1 AND version>=0','ck_ca_submit'=>"(status NOT IN ('AwaitingReview','Completed','Returned')) OR (submitted_by IS NOT NULL AND submitted_at IS NOT NULL)",'ck_ca_complete'=>"(status='Completed' AND completed_by IS NOT NULL AND completed_at IS NOT NULL AND outcome IS NOT NULL) OR (status<>'Completed' AND completed_by IS NULL AND completed_at IS NULL AND outcome IS NULL)"]],
      'clubauditentryreview'=>[
        'columns'=>['review_id'=>[$id,false,true],'audit_id'=>[$id,false],'revision'=>[$id,false],'entry_id'=>[$id,false],'snapshot_json'=>['longtext',false],'ledger_amount'=>[$money,false],'entry_status'=>["enum('Pending','Approved','Rejected','Voided')",false],'entry_type'=>["enum('Income','Expense')",false],'evidence_mime'=>['varchar(50)',true],'evidence_hash'=>['varchar(64)',true],'evidence_blob'=>['mediumblob',true],'receipt_amount'=>[$money,true],'review_status'=>["enum('Unverified','Matched','Mismatch','MissingReceipt')",false],'reviewed_by'=>[$id,true],'reviewed_at'=>['datetime',true],'coordinator_status'=>["enum('Pending','Confirmed','CorrectionRequired')",false],'coordinator_by'=>[$id,true],'coordinator_at'=>['datetime',true]],
        'keys'=>['PRIMARY'=>[true,['review_id']],'uq_cae_revision'=>[true,['audit_id','revision','entry_id']]],
        'fk'=>['fk_cae_audit'=>['audit_id','clubaudit','audit_id'],'fk_cae_reviewer'=>['reviewed_by','user','user_id'],'fk_cae_coordinator'=>['coordinator_by','user','user_id']],
        'checks'=>['ck_cae_review'=>"(review_status='Unverified' AND receipt_amount IS NULL AND reviewed_by IS NULL AND reviewed_at IS NULL) OR (review_status='MissingReceipt' AND receipt_amount IS NULL AND reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL) OR (review_status IN ('Matched','Mismatch') AND receipt_amount IS NOT NULL AND receipt_amount>=0 AND reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL)",'ck_cae_evidence'=>"(evidence_blob IS NULL AND evidence_hash IS NULL AND evidence_mime IS NULL) OR (evidence_blob IS NOT NULL AND evidence_hash IS NOT NULL AND evidence_mime IS NOT NULL)",'ck_cae_coord'=>"(coordinator_status='Pending' AND coordinator_by IS NULL AND coordinator_at IS NULL) OR (coordinator_status<>'Pending' AND coordinator_by IS NOT NULL AND coordinator_at IS NOT NULL)"]],
      'clubauditentrynote'=>[
        'columns'=>['note_id'=>[$id,false,true],'audit_id'=>[$id,false],'review_id'=>[$id,true],'revision'=>[$id,false],'actor_id'=>[$id,false],'actor_role'=>['varchar(30)',false],'action'=>['varchar(50)',false],'note'=>['text',true],'details'=>['longtext',true],'created_at'=>['datetime',false]],
        'keys'=>['PRIMARY'=>[true,['note_id']],'idx_can_audit'=>[false,['audit_id','note_id']]],
        'fk'=>['fk_can_audit'=>['audit_id','clubaudit','audit_id'],'fk_can_review'=>['review_id','clubauditentryreview','review_id'],'fk_can_actor'=>['actor_id','user','user_id']],'checks'=>[]]
    ];
    $out=[];foreach($defs as $table=>$def){$columns=[];$keys=[];$fk=[];$parts=[];
        foreach($def['columns'] as $name=>$spec){[$type,$nullable]=$spec;$auto=$spec[2]??false;$text=str_starts_with($type,'varchar')||str_starts_with($type,'enum')||in_array($type,['text','longtext'],true);$columns[$name]=['type'=>$type,'nullable'=>$nullable,'auto'=>$auto,'charset'=>$text?'utf8mb4':null,'collation'=>$text?'utf8mb4_unicode_ci':null,'default'=>null];$parts[]=s71ident($name).' '.$type.($nullable?' NULL DEFAULT NULL':' NOT NULL').($auto?' AUTO_INCREMENT':'');}
        foreach($def['keys'] as $name=>[$unique,$fields]){$keys[$name]=['unique'=>$unique,'columns'=>$fields];$parts[]=($name==='PRIMARY'?'PRIMARY KEY':($unique?'UNIQUE KEY ':'KEY ').s71ident($name)).' ('.implode(',',array_map('s71ident',$fields)).')';}
        foreach($def['fk'] as $name=>[$field,$parent,$reference]){$fk[$name]=['columns'=>[$field],'table'=>$parent,'references'=>[$reference]];$parts[]='CONSTRAINT '.s71ident($name).' FOREIGN KEY ('.s71ident($field).') REFERENCES '.s71ident($parent).' ('.s71ident($reference).')';}
        foreach($def['checks'] as $name=>$expr)$parts[]='CONSTRAINT '.s71ident($name).' CHECK ('.$expr.')';
        $out[$table]=['columns'=>$columns,'keys'=>$keys,'fk'=>$fk,'checks'=>$def['checks'],'ddl'=>'CREATE TABLE '.s71ident($table)." (\n".implode(",\n",$parts)."\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"];
    }return $out;
}
function caProfile(bool $installed): array {
    $ref=json_decode(file_get_contents(__DIR__.'/stage71_schema_reference.json'),true,512,JSON_THROW_ON_ERROR);$ref['workflow']+=qiReference();if($installed)$ref['workflow']+=caReference();return $ref;
}
function caMigration(array $args):int {
    try{$o=s71args($args);s71need(in_array($o['mode'],['review','verify','apply'],true),'Invalid mode.');foreach(array_keys($o) as $k)s71need(in_array($k,['mode','--database','--backup','--maintenance-confirmed','--rehearsal'],true),'Unsupported option '.$k);
        require_once __DIR__.'/../app/core/config.php';$db=$o['--database']??'';s71need(preg_match('/^[A-Za-z0-9_]{1,64}$/D',$db),'Explicit database required.');
        if(isset($o['--rehearsal']))s71need($db!==DB_NAME&&preg_match('/^youthnexus_(?:ca|qi)_test_[0-9_]+$/D',$db),'Dedicated disposable database required.');else s71need($db===DB_NAME,'Database must match application configuration.');
        $p=new PDO('mysql:host='.DB_HOST.';dbname='.$db.';charset='.DB_CHARSET,DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        s71need($p->query('SELECT DATABASE()')->fetchColumn()===$db,'Wrong database.');s71need(str_contains(strtolower((string)$p->query('SELECT VERSION()')->fetchColumn()),'mariadb')&&(int)$p->query('SELECT @@lower_case_table_names')->fetchColumn()===1,'Reviewed Windows MariaDB required.');
        $p->exec("SET SESSION sql_mode=IF(FIND_IN_SET('STRICT_TRANS_TABLES',@@SESSION.sql_mode)>0 OR FIND_IN_SET('STRICT_ALL_TABLES',@@SESSION.sql_mode)>0,@@SESSION.sql_mode,CONCAT_WS(',',NULLIF(@@SESSION.sql_mode,''),'STRICT_TRANS_TABLES'))");$p->exec('SET SESSION sql_quote_show_create=1');
        $tables=s71names($p,"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'");$new=caReference();$count=count(array_intersect($tables,array_keys($new)));s71need($count===0||$count===count($new),'Partial club audit extension; stop.');$installed=$count>0;
        s71need(s71profile($p,caProfile($installed))==='stage71','Verified quantity-inspection notes schema required.');
        echo "Database: $db; quantity inspection + notes verified; club audit extension: ".($installed?'installed':'not installed').PHP_EOL;
        echo 'Legacy club audits not completed/cancelled (historical; not automatically resolved): '.s71count($p,"SELECT COUNT(*) FROM Audit WHERE scope_level='Club' AND audit_status NOT IN ('Completed','Cancelled')").PHP_EOL;
        if($o['mode']==='verify'){s71need($installed,'Club audit extension not installed.');echo "CLUB FINANCE AUDIT SCHEMA VERIFIED.\n";return 0;}
        if($o['mode']==='review'){echo "CLUB FINANCE AUDIT REVIEW PASSED. No DDL executed.\n";return 0;}
        s71need(isset($o['--maintenance-confirmed'],$o['--backup'])&&is_file($o['--backup'])&&filesize($o['--backup'])>10000,'Stopped writers and private full backup required.');if($installed){echo "Already installed; no DDL executed.\n";return 0;}
        $before=s71snapshot($p,$tables);foreach($new as $name=>$def){$p->exec($def['ddl']);s71workflow($p,$name,$def);echo "Created $name\n";}
        s71need(s71profile($p,caProfile(true))==='stage71','Extended schema verification failed.');s71need(s71snapshot($p,$tables,$before)===$before,'Existing data changed; keep writers stopped.');echo "CLUB FINANCE AUDIT SCHEMA VERIFIED. Existing table fingerprints unchanged.\n";return 0;
    }catch(Throwable $e){fwrite(STDERR,'FAIL Club Finance Audit: '.($e instanceof PDOException?'SQLSTATE '.$e->getCode().'; inspect local database log.':$e->getMessage())."\nDDL auto-commits. If apply started, keep writers stopped; do not retry blindly.\n");return 1;}
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__)exit(caMigration(array_slice($argv,1)));
