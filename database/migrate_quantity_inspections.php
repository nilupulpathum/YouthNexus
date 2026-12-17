<?php
/** Additive, guarded Stage 7.1 quantity-inspection extension. No legacy business DML. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require_once __DIR__ . '/stage71_upgrade.php';

function qiReference(bool $withNotes=true): array {
    // DDL and expected metadata derive from the same reviewed manifest, never from live tables.
    $id='int(11)'; $big='bigint(20) unsigned';
    $definitions=[
        'quantityinspection'=>[
            'columns'=>[
                'inspection_id'=>[$id,false,true], 'club_id'=>[$id,false], 'division_id'=>[$id,false], 'created_by'=>[$id,false],
                'inspection_date'=>['date',false], 'status'=>["enum('Draft','AwaitingDistribution','PartiallyDistributed','Completed','Cancelled')",false],
                'active_club_id'=>[$id,true], 'created_at'=>['datetime',false], 'submitted_by'=>[$id,true], 'submitted_at'=>['datetime',true],
                'completed_at'=>['datetime',true], 'cancelled_by'=>[$id,true], 'cancelled_at'=>['datetime',true], 'cancel_reason'=>['varchar(500)',true]
            ],
            'keys'=>['PRIMARY'=>[true,['inspection_id']], 'uq_qi_active_club'=>[true,['active_club_id']], 'idx_qi_division'=>[false,['division_id','status']]],
            'fk'=>['fk_qi_club'=>['club_id','club','club_id'],'fk_qi_division'=>['division_id','division','division_id'],'fk_qi_creator'=>['created_by','user','user_id'],'fk_qi_submitter'=>['submitted_by','user','user_id'],'fk_qi_canceller'=>['cancelled_by','user','user_id']],
            'checks'=>[
                'ck_qi_active'=>"(status IN ('Draft','AwaitingDistribution','PartiallyDistributed') AND active_club_id IS NOT NULL AND active_club_id=club_id) OR (status IN ('Completed','Cancelled') AND active_club_id IS NULL)",
                'ck_qi_submit'=>"(submitted_by IS NULL AND submitted_at IS NULL AND status IN ('Draft','Cancelled')) OR (submitted_by IS NOT NULL AND submitted_at IS NOT NULL AND status IN ('AwaitingDistribution','PartiallyDistributed','Completed','Cancelled'))",
                'ck_qi_complete'=>"(status='Completed' AND completed_at IS NOT NULL) OR (status<>'Completed' AND completed_at IS NULL)",
                'ck_qi_cancel'=>"(status='Cancelled' AND cancelled_by IS NOT NULL AND cancelled_at IS NOT NULL AND cancel_reason IS NOT NULL) OR (status<>'Cancelled' AND cancelled_by IS NULL AND cancelled_at IS NULL AND cancel_reason IS NULL)"
            ]
        ],
        'quantityinspectionitem'=>[
            'columns'=>[
                'item_id'=>[$id,false,true], 'inspection_id'=>[$id,false], 'catalog_item_id'=>[$id,false], 'stock_id'=>[$id,false], 'stock_revision'=>[$big,false],
                'item_name'=>['varchar(150)',false], 'sku'=>['varchar(50)',false], 'unit'=>['varchar(50)',false], 'book_quantity'=>[$id,false],
                'physical_quantity'=>[$id,true], 'validated_by'=>[$id,true], 'validated_at'=>['datetime',true],
                'distributed_quantity'=>[$id,false,false,'0'], 'version'=>[$id,false,false,'0']
            ],
            'keys'=>['PRIMARY'=>[true,['item_id']], 'uq_qii_catalog'=>[true,['inspection_id','catalog_item_id']]],
            'fk'=>['fk_qii_header'=>['inspection_id','quantityinspection','inspection_id'],'fk_qii_catalog'=>['catalog_item_id','assetcatalogitem','catalog_item_id'],'fk_qii_validator'=>['validated_by','user','user_id']],
            'checks'=>[
                'ck_qii_amounts'=>'book_quantity>=0 AND distributed_quantity>=0 AND distributed_quantity<=book_quantity AND version>=0',
                'ck_qii_validation'=>'(physical_quantity IS NULL AND validated_by IS NULL AND validated_at IS NULL AND distributed_quantity=0) OR (physical_quantity IS NOT NULL AND physical_quantity>=0 AND validated_by IS NOT NULL AND validated_at IS NOT NULL)'
            ]
        ],
        'quantityinspectiondistribution'=>[
            'columns'=>['distribution_id'=>[$id,false,true],'item_id'=>[$id,false],'distributed_by'=>[$id,false],'source_stock_id'=>[$id,false],'quantity'=>[$id,false],'stock_before'=>[$id,false],'stock_after'=>[$id,false],'item_version'=>[$id,false],'distributed_at'=>['datetime',false]],
            'keys'=>['PRIMARY'=>[true,['distribution_id']], 'uq_qid_version'=>[true,['item_id','item_version']]],
            'fk'=>['fk_qid_item'=>['item_id','quantityinspectionitem','item_id'],'fk_qid_actor'=>['distributed_by','user','user_id']],
            'checks'=>['ck_qid_amount'=>'quantity>0 AND stock_before>=quantity AND stock_after>=0 AND stock_after<stock_before AND item_version>=0']
        ]
    ];
    if ($withNotes) $definitions['quantityinspectionitem']['columns']['additional_notes']=['varchar(1000)',true];
    $out=[];
    foreach($definitions as $table=>$def) {
        $columns=[];$keys=[];$fk=[];$parts=[];
        foreach($def['columns'] as $name=>$spec) {
            [$type,$nullable]=$spec;$auto=$spec[2]??false;$default=$spec[3]??null;
            $text=str_starts_with($type,'varchar')||str_starts_with($type,'enum');
            $columns[$name]=['type'=>$type,'nullable'=>$nullable,'auto'=>$auto,'charset'=>$text?'utf8mb4':null,'collation'=>$text?'utf8mb4_unicode_ci':null,'default'=>$default];
            $parts[]=s71ident($name).' '.$type.($nullable?' NULL DEFAULT NULL':' NOT NULL').($auto?' AUTO_INCREMENT':'').($default!==null?' DEFAULT '.$default:'');
        }
        foreach($def['keys'] as $name=>[$unique,$fields]) {
            $keys[$name]=['unique'=>$unique,'columns'=>$fields];
            $parts[]=($name==='PRIMARY'?'PRIMARY KEY':($unique?'UNIQUE KEY ':'KEY ').s71ident($name)).' ('.implode(',',array_map('s71ident',$fields)).')';
        }
        foreach($def['fk'] as $name=>[$field,$parent,$reference]) {
            $fk[$name]=['columns'=>[$field],'table'=>$parent,'references'=>[$reference]];
            $parts[]='CONSTRAINT '.s71ident($name).' FOREIGN KEY ('.s71ident($field).') REFERENCES '.s71ident($parent).' ('.s71ident($reference).')';
        }
        foreach($def['checks'] as $name=>$expr) $parts[]='CONSTRAINT '.s71ident($name).' CHECK ('.$expr.')';
        $out[$table]=['columns'=>$columns,'keys'=>$keys,'fk'=>$fk,'checks'=>$def['checks'],'ddl'=>'CREATE TABLE '.s71ident($table)." (\n".implode(",\n",$parts)."\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"];
    }
    return $out;
}

function qiMigration(array $args): int {
    try {
        $o=s71args($args);s71need(in_array($o['mode'],['review','verify','apply'],true),'Only review, verify and apply are supported.');
        foreach(array_keys($o) as $k) s71need(in_array($k,['mode','--database','--backup','--maintenance-confirmed','--rehearsal'],true),'Unsupported option '.$k);
        require_once __DIR__.'/../app/core/config.php';
        $db=$o['--database']??'';s71need((bool)preg_match('/^[a-zA-Z0-9_]{1,64}$/D',$db),'Explicit valid database is required.');
        if(isset($o['--rehearsal'])) s71need($db!==DB_NAME&&preg_match('/^youthnexus_qi_test_[0-9_]+$/D',$db),'Rehearsal requires a dedicated disposable database name.');
        else s71need($db===DB_NAME,'Explicit database must match application configuration.');
        $p=new PDO('mysql:host='.DB_HOST.';dbname='.$db.';charset='.DB_CHARSET,DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        s71need($p->query('SELECT DATABASE()')->fetchColumn()===$db,'Wrong database.');
        s71need(str_contains(strtolower((string)$p->query('SELECT VERSION()')->fetchColumn()),'mariadb')&&(int)$p->query('SELECT @@lower_case_table_names')->fetchColumn()===1,'Reviewed Windows MariaDB configuration required.');
        $p->exec("SET SESSION sql_mode=IF(FIND_IN_SET('STRICT_TRANS_TABLES',@@SESSION.sql_mode)>0 OR FIND_IN_SET('STRICT_ALL_TABLES',@@SESSION.sql_mode)>0,@@SESSION.sql_mode,CONCAT_WS(',',NULLIF(@@SESSION.sql_mode,''),'STRICT_TRANS_TABLES'))");
        $p->exec('SET SESSION sql_quote_show_create=1');
        $base=json_decode(file_get_contents(__DIR__.'/stage71_schema_reference.json'),true,512,JSON_THROW_ON_ERROR);
        $new=qiReference();$target=$base;$target['workflow']+=$new;
        $tables=s71names($p,"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'");
        $existing=array_intersect(array_keys($new),$tables);
        s71need(count($existing)===0||count($existing)===count($new),'Partial quantity-inspection extension; stop and review.');
        $installed=count($existing)===count($new);
        $notesInstalled=$installed && s71count($p,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='quantityinspectionitem' AND COLUMN_NAME='additional_notes'")===1;
        $previous=$base;$previous['workflow']+=qiReference(false);
        s71need(s71profile($p,$installed?($notesInstalled?$target:$previous):$base)==='stage71','Stage 7.1 baseline required.');
        echo 'Per-asset notes: '.($notesInstalled?'installed':'not installed').PHP_EOL;
        echo "Database: $db; Stage 7.1 baseline verified; quantity extension: ".($installed?'installed':'not installed').PHP_EOL;
        // Historical records retain original states, but their application workflow is archived.
        echo 'Legacy open inspections (archived, not resolved): '.s71count($p,"SELECT COUNT(*) FROM assetinspection WHERE status NOT IN ('Approved','Cancelled','ReinspectionRequested')").PHP_EOL;
        echo 'Legacy unresolved corrective actions (archived, not resolved): '.s71count($p,"SELECT COUNT(*) FROM assetinspectioncorrectiveaction WHERE status NOT IN ('Completed','Rejected')").PHP_EOL;
        echo 'Legacy unsent email jobs (do not dispatch): '.s71count($p,"SELECT COUNT(*) FROM assetinspectionemailoutbox WHERE dispatch_status IN ('Pending','Sending','Failed')").PHP_EOL;
        if($o['mode']==='verify') { s71need($installed&&$notesInstalled,'Quantity extension or notes upgrade not installed.');echo "QUANTITY INSPECTION SCHEMA VERIFIED.\n";return 0; }
        if($o['mode']==='review') {echo "QUANTITY INSPECTION REVIEW PASSED. No DDL executed.\n";return 0;}
        s71need(isset($o['--maintenance-confirmed'],$o['--backup'])&&is_file($o['--backup'])&&filesize($o['--backup'])>10000,'Apply requires stopped writers and a private full database backup.');
        if($notesInstalled) { echo "Already installed; no DDL executed.\n";return 0; }
        $before=s71snapshot($p,$tables);
        if($installed) {
            $p->exec('ALTER TABLE quantityinspectionitem ADD COLUMN additional_notes VARCHAR(1000) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL');
            s71need(s71count($p,'SELECT COUNT(*) FROM quantityinspectionitem WHERE additional_notes IS NOT NULL')===0,'Existing notes unexpectedly populated.');
            echo "Added per-asset notes column.\n";
        } else {
            foreach($new as $name=>$definition) { $p->exec($definition['ddl']);s71workflow($p,$name,$definition);echo "Created $name\n"; }
        }
        s71need(s71profile($p,$target)==='stage71','Extension verification failed.');
        s71need(s71snapshot($p,$tables,$before)===$before,'Existing data changed. Keep writers stopped and review.');
        echo "QUANTITY INSPECTION SCHEMA VERIFIED. Existing table fingerprints unchanged.\n";return 0;
    } catch(Throwable $e) { fwrite(STDERR,'FAIL Quantity Inspection: '.($e instanceof PDOException?'Database operation failed (SQLSTATE '.$e->getCode().'). Inspect local database log.':$e->getMessage())."\nDDL auto-commits; if apply began, keep writers stopped and review before any retry.\n");return 1; }
}
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) exit(qiMigration(array_slice($argv,1)));
