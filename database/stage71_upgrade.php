<?php
/** Portable Stage 6.0/7.0 -> 7.1 upgrade. No seeds, no business DML. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
function s71need($ok,string $message):void { if(!$ok) throw new RuntimeException($message); }
function s71ident(string $n):string { s71need((bool)preg_match('/^[A-Za-z0-9_]+$/D',$n),'Unsafe identifier.'); return '`'.$n.'`'; }
function s71count(PDO $p,string $sql):int { return (int)$p->query($sql)->fetchColumn(); }
function s71names(PDO $p,string $sql):array { $r=array_map('strtolower',$p->query($sql)->fetchAll(PDO::FETCH_COLUMN)); sort($r,SORT_STRING); return $r; }
function s71sameKeys(array $a,array $b):bool { sort($a,SORT_STRING);sort($b,SORT_STRING);return $a===$b; }
function s71shape(string $s):array {
    $s=preg_replace('/^CREATE TABLE\s+`?\w+`?\s*/i','',trim(str_replace("\r\n","\n",$s)));
    $s=preg_replace('/ AUTO_INCREMENT=\d+/','',$s);
    // MariaDB 10.4 SHOW CREATE renders inherited column/table collations explicitly; newer MariaDB omits them. Normalize both sides.
    $s=preg_replace('/ COLLATE[= ][A-Za-z0-9_]+/','',$s);
    $lines=array_map(static fn($v)=>rtrim(trim($v),','),explode("\n",$s));
    sort($lines,SORT_STRING); return $lines;
}
function s71expr(string $s):string {
    // MariaDB formats identifier quotes and SQL keywords in SHOW metadata.
    $s=preg_replace_callback("/'(?:''|[^'])*'|[^']+/s",static fn($m)=>$m[0][0]==="'"?$m[0]:strtolower(preg_replace('/[\s`]+/','',$m[0])),$s);
    // Only remove an outer balanced enclosing pair; preserve internal precedence.
    while(strlen($s)>1&&$s[0]==='('&&substr($s,-1)===')'){
        $d=0;$q=false;$outer=true;for($i=0;$i<strlen($s);$i++){if($s[$i]==="'")$q=!$q;if($q)continue;if($s[$i]==='(')$d++;if($s[$i]===')')$d--;if($d===0&&$i<strlen($s)-1){$outer=false;break;}}if(!$outer||$d!==0)break;$s=substr($s,1,-1);
    }return $s;
}
// Canonical boolean AST for the exact CHECK grammar used by the four workflow tables.
// MariaDB can remove redundant parentheses when rendering CHECK_CLAUSE. Preserve semantics,
// including AND/OR precedence and literal case; refuse syntax outside the reviewed grammar.
final class Stage71CheckParser {
    private array $tokens=[]; private int $at=0;
    public function __construct(string $sql) {
        $pattern="/\\G\\s*(?:('(?:''|[^'])*')|(`(?:``|[^`])+`)|([A-Za-z_][A-Za-z0-9_]*)|([0-9]+)|(<=>|<>|!=|>=|<=|=|>|<|[(),]))/A";
        $sql=trim($sql);$offset=0;
        while($offset<strlen($sql)){
            if(!preg_match($pattern,$sql,$m,PREG_UNMATCHED_AS_NULL,$offset))throw new RuntimeException('Unrecognized CHECK syntax.');
            $v=$m[1]??$m[2]??$m[3]??$m[4]??$m[5];
            if($m[1]===null)$v=strtolower(trim($v,'`'));if($v==='!=')$v='<>';
            $this->tokens[]=$v;$offset+=strlen($m[0]);
        }
    }
    private function peek():?string{return $this->tokens[$this->at]??null;}
    private function take():string{$v=$this->peek();s71need($v!==null,'Unexpected CHECK end.');$this->at++;return $v;}
    private function eat(string $v):bool{if($this->peek()!==$v)return false;$this->at++;return true;}
    private function expect(string $v):void{s71need($this->eat($v),'Expected CHECK token '.$v);}
    private function value():array{
        if($this->eat('(')){$v=$this->value();$this->expect(')');return $v;}
        $v=$this->take();s71need((bool)preg_match("/^(?:[a-z_][a-z0-9_]*|[0-9]+|'(?:''|[^'])*')$/sD",$v),'Invalid CHECK value.');
        if($this->eat('(')){$args=[];$args[]=$this->value();while($this->eat(','))$args[]=$this->value();$this->expect(')');return ['call',$v,$args];}
        return ['value',$v];
    }
    private function atom():array {
        if($this->eat('not'))return ['not',$this->atom()];
        if($this->eat('(')){$x=$this->disjunction();$this->expect(')');return $x;}
        $left=$this->value();$op=$this->take();
        if($op==='is'){$not=$this->eat('not');$this->expect('null');return [$not?'is-not-null':'is-null',$left];}
        $negated=$op==='not';if($negated)$op=$this->take();
        if($op==='in'){$this->expect('(');$list=[$this->value()];while($this->eat(','))$list[]=$this->value();$this->expect(')');$v=['in',$left,$list];return $negated?['not',$v]:$v;}
        s71need(!$negated,'Unknown negated CHECK comparison.');
        if($op==='between'){$low=$this->value();$this->expect('and');return ['between',$left,$low,$this->value()];}
        s71need(in_array($op,['=','<>','>=','<=','>','<','<=>'],true),'Unknown CHECK comparison.');return [$op,$left,$this->value()];
    }
    private function combine(string $op,array $x,array $y):array{
        return [$op,...($x[0]===$op?array_slice($x,1):[$x]),...($y[0]===$op?array_slice($y,1):[$y])];
    }
    private function conjunction():array{$v=$this->atom();while($this->eat('and'))$v=$this->combine('and',$v,$this->atom());return $v;}
    private function disjunction():array{$v=$this->conjunction();while($this->eat('or'))$v=$this->combine('or',$v,$this->conjunction());return $v;}
    public function parse():array{$v=$this->disjunction();s71need($this->peek()===null,'Trailing CHECK expression.');return $v;}
}
function s71checkExpr(string $s):array{return (new Stage71CheckParser($s))->parse();}
function s71metadata(PDO $p,string $sql,string $table):array { $s=$p->prepare($sql);$s->execute([$table]);return $s->fetchAll(PDO::FETCH_ASSOC); }
function s71workflow(PDO $p,string $name,array $e):void {
    $c=[];foreach(s71metadata($p,"SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,EXTRA,CHARACTER_SET_NAME,COLLATION_NAME,COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION",$name) as $r){$c[$r['COLUMN_NAME']]=['type'=>$r['COLUMN_TYPE'],'nullable'=>$r['IS_NULLABLE']==='YES','auto'=>str_contains($r['EXTRA'],'auto_increment'),'charset'=>$r['CHARACTER_SET_NAME'],'collation'=>$r['COLLATION_NAME'],'default'=>in_array($r['COLUMN_DEFAULT'],[null,'NULL'],true)?null:strtolower($r['COLUMN_DEFAULT'])];}
    s71need($c===$e['columns'],"Workflow columns differ: $name");
    $keys=[];foreach(s71metadata($p,"SELECT INDEX_NAME,NON_UNIQUE,COLUMN_NAME,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX",$name) as $r){s71need($r['SUB_PART']===null,"Unexpected prefix key: $name");$k=$r['INDEX_NAME'];$keys[$k]['unique']=(int)$r['NON_UNIQUE']===0;$keys[$k]['columns'][]=$r['COLUMN_NAME'];}
    foreach($e['keys'] as $k=>$v)s71need(($keys[$k]??null)===$v,"Workflow key differs: $name.$k");
    s71need(s71sameKeys(array_keys(array_filter($keys,static fn($v)=>$v['unique'])),array_keys(array_filter($e['keys'],static fn($v)=>$v['unique']))),"Unexpected workflow unique keys: $name");
    $fk=[];foreach(s71metadata($p,"SELECT k.CONSTRAINT_NAME,k.COLUMN_NAME,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,k.REFERENCED_TABLE_SCHEMA,r.UPDATE_RULE,r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME=? AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.CONSTRAINT_NAME,k.ORDINAL_POSITION",$name) as $r){s71need($r['REFERENCED_TABLE_SCHEMA']===$p->query('SELECT DATABASE()')->fetchColumn()&&in_array($r['UPDATE_RULE'],['RESTRICT','NO ACTION'],true)&&in_array($r['DELETE_RULE'],['RESTRICT','NO ACTION'],true),"Unexpected FK action/scope: $name");$k=$r['CONSTRAINT_NAME'];$fk[$k]['columns'][]=$r['COLUMN_NAME'];$fk[$k]['table']=strtolower($r['REFERENCED_TABLE_NAME']);$fk[$k]['references'][]=$r['REFERENCED_COLUMN_NAME'];}
    ksort($fk);$expected=$e['fk'];ksort($expected);s71need($fk===$expected,"Workflow FK differs: $name");
    // MariaDB 10.4 truncates information_schema.CHECK_CLAUSE for long checks; SHOW CREATE carries the full text.
    $ck=[];$showCreate=(string)($p->query('SHOW CREATE TABLE '.s71ident($name))->fetch(PDO::FETCH_NUM)[1]??'');
    foreach(explode("\n",$showCreate) as $line){if(preg_match('/CONSTRAINT\s+`([^`]+)` CHECK \((.*)\)(,?)$/',$line,$m))$ck[$m[1]]=s71checkExpr($m[2]);}
    $expected=array_map('s71checkExpr',$e['checks']);ksort($ck);ksort($expected);s71need($ck===$expected,"Workflow CHECK definitions differ: $name");
}
function s71classify(array $tables,array $triggers,array $shapes,array $ref):string {
    $old=array_keys($ref['tables']);$keep=array_values(array_diff($old,$ref['retired']));$new=array_keys($ref['workflow']);$target=array_merge($keep,$new);$tg=array_values(array_diff($ref['pre_triggers'],$ref['retired_triggers']));
    $stage60=s71sameKeys($tables,$old)&&s71sameKeys($triggers,$ref['pre_triggers']);$stage70=s71sameKeys($tables,$target)&&s71sameKeys($triggers,$tg);
    s71need($stage60||$stage70,'Unrecognized table/trigger profile. Do not run old migrations or force a partial upgrade.');
    $before=true;$after=true;foreach(($stage60?$old:$keep) as $n){$before=$before&&($shapes[$n]??null)===s71shape($ref['tables'][$n]);$after=$after&&($shapes[$n]??null)===s71shape($ref['post_tables'][$n]??$ref['tables'][$n]);}
    if($stage60&&$before)return 'stage60';if($stage70&&$before)return 'stage70';if($stage70&&$after)return 'stage71';throw new RuntimeException('Unexpected or partially upgraded table definitions. Review schema manually.');
}
function s71profile(PDO $p,array $ref):string {
    $tables=s71names($p,"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'");$tr=s71names($p,"SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()");
    s71need(s71count($p,"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND ENGINE<>'InnoDB'")===0,'Nontransactional table.');
    s71need(s71count($p,'SELECT @@SESSION.foreign_key_checks')===1&&s71count($p,'SELECT @@SESSION.check_constraint_checks')===1&&s71count($p,'SELECT @@SESSION.unique_checks')===1,'Constraints disabled.');
    $shapes=[];foreach($tables as $n){if(isset($ref['tables'][$n])){$r=$p->query('SHOW CREATE TABLE '.s71ident($n))->fetch(PDO::FETCH_NUM);$shapes[$n]=s71shape($r[1]);}}
    $profile=s71classify($tables,$tr,$shapes,$ref);
    $actual=$p->query("SELECT TRIGGER_NAME,ACTION_TIMING,EVENT_MANIPULATION,EVENT_OBJECT_TABLE,ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() ORDER BY EVENT_OBJECT_TABLE,ACTION_TIMING,EVENT_MANIPULATION,ACTION_ORDER")->fetchAll(PDO::FETCH_ASSOC);
    $expectedOrder=[];$actualOrder=[];
    foreach($ref['triggers'] as $n=>$e){if(in_array($n,$tr,true))$expectedOrder[$e['table'].'/'.$e['timing'].'/'.$e['event']][]=$n;}
    foreach($actual as $r){$n=strtolower($r['TRIGGER_NAME']);$e=$ref['triggers'][$n]??null;$key=strtolower($r['EVENT_OBJECT_TABLE']).'/'.$r['ACTION_TIMING'].'/'.$r['EVENT_MANIPULATION'];$actualOrder[$key][]=$n;
        s71need($e!==null&&$key===$e['table'].'/'.$e['timing'].'/'.$e['event']&&s71expr(preg_replace('/^\s*--[^\n]*/m','',$r['ACTION_STATEMENT']))===s71expr(preg_replace('/^\s*--[^\n]*/m','',$e['body'])),"Trigger definition differs: $n");}
    ksort($expectedOrder);ksort($actualOrder);s71need($expectedOrder===$actualOrder,'Trigger execution order differs.');
    if($profile!=='stage60')foreach($ref['workflow'] as $n=>$e)s71workflow($p,$n,$e);
    // Reject unreviewed routines, events and views rather than cloning or modifying them.
    foreach(['VIEWS'=>'TABLE_SCHEMA','ROUTINES'=>'ROUTINE_SCHEMA','EVENTS'=>'EVENT_SCHEMA'] as $t=>$k)s71need(s71count($p,"SELECT COUNT(*) FROM information_schema.$t WHERE $k=DATABASE()")===0,"Unexpected $t; review before migration.");
    return $profile;
}
function s71blockers(PDO $p,string $profile):void {
    if($profile==='stage71')return;
    $checks=[
        'Legacy national deliveries awaiting decision'=>"SELECT COUNT(*) FROM assettransfer WHERE from_owner_level='National' AND to_owner_level='Zonal' AND status IN ('Pending','In-Transit')",
        'Duplicate national stock identities'=>"SELECT COUNT(*) FROM (SELECT catalog_item_id FROM assetstock WHERE owner_level='National' AND owner_id IS NULL GROUP BY catalog_item_id HAVING COUNT(*)>1) x",
        'Invalid historical method values'=>"SELECT COUNT(*) FROM fundallocation WHERE disbursement_method IS NULL OR disbursement_method=''",
    ];
    if($profile==='stage60')$checks += [
        'Schedule rows'=>'SELECT COUNT(*) FROM assetinspectionschedule','Schedule events'=>'SELECT COUNT(*) FROM assetinspectionscheduleevent',
        'Unmanaged club asset deliveries'=>"SELECT COUNT(*) FROM assettransfer WHERE from_owner_level='Divisional' AND to_owner_level='Club' AND status IN ('Pending','In-Transit')",
        'Unreconciled club funds'=>"SELECT COUNT(*) FROM fundallocation WHERE from_level='Divisional' AND to_level='Club' AND status='Processing'",
        'Unexpected scheduling dependencies'=>"SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA=DATABASE() AND LOWER(REFERENCED_TABLE_NAME) IN ('assetinspectionschedule','assetinspectionscheduleevent') AND (TABLE_SCHEMA<>DATABASE() OR LOWER(TABLE_NAME) NOT IN ('assetinspectionschedule','assetinspectionscheduleevent'))",
        'Other views referencing scheduling'=>"SELECT COUNT(*) FROM information_schema.VIEWS WHERE LOWER(COALESCE(VIEW_DEFINITION,'')) LIKE '%assetinspectionschedule%'",
        'Other routines referencing scheduling'=>"SELECT COUNT(*) FROM information_schema.ROUTINES WHERE LOWER(COALESCE(ROUTINE_DEFINITION,'')) LIKE '%assetinspectionschedule%'",
        'Other events referencing scheduling'=>"SELECT COUNT(*) FROM information_schema.EVENTS WHERE LOWER(COALESCE(EVENT_DEFINITION,'')) LIKE '%assetinspectionschedule%'",
        'Other triggers referencing scheduling'=>"SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE LOWER(COALESCE(ACTION_STATEMENT,'')) LIKE '%assetinspectionschedule%' AND (TRIGGER_SCHEMA<>DATABASE() OR LOWER(EVENT_OBJECT_TABLE) NOT IN ('assetinspectionschedule','assetinspectionscheduleevent'))"
    ];$sum=0;foreach($checks as $label=>$sql){$n=s71count($p,$sql);echo "$label: $n\n";$sum+=$n;}s71need($sum===0,'Unresolved migration blockers. Do not change or cancel records to force this check.');
}
function s71snapshot(PDO $p,array $tables,?array $baseline=null):array {
    $out=[];sort($tables,SORT_STRING);foreach($tables as $name){$cols=$baseline[$name]['columns']??array_column(s71metadata($p,"SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION",$name),'COLUMN_NAME');s71need(count($cols)>0,'Missing snapshot columns');$q=$p->query('SELECT '.implode(',',array_map('s71ident',$cols)).' FROM '.s71ident($name));$hashes=[];while(($r=$q->fetch(PDO::FETCH_NUM))!==false)$hashes[]=hash('sha256',serialize($r));$q->closeCursor();sort($hashes,SORT_STRING);$out[$name]=['columns'=>$cols,'rows'=>count($hashes),'hash'=>hash('sha256',implode('',$hashes))];}return $out;
}
function s71ddl():array { return [
    "ALTER TABLE assettransfer MODIFY status ENUM('Completed','Pending','In-Transit','Cancelled','Rejected') NOT NULL DEFAULT 'Completed', ADD COLUMN decided_by INT NULL, ADD COLUMN decided_at DATETIME NULL, ADD COLUMN decision_note TEXT NULL, ADD KEY idx_at_decided_by (decided_by), ADD CONSTRAINT fk_at_decided_by FOREIGN KEY (decided_by) REFERENCES user(user_id)",
    "ALTER TABLE assetrequest MODIFY requester_level ENUM('Club','Divisional','Zonal') NOT NULL, MODIFY requested_to_level ENUM('Divisional','Zonal','National') NOT NULL, MODIFY scope_direction ENUM('ClubToDivision','DivisionToZonal','ZonalToNational') NOT NULL",
    "ALTER TABLE fundallocation ADD COLUMN receipt_url VARCHAR(255) NULL AFTER purpose_description, MODIFY disbursement_method ENUM('RTGS','ChequeSLIPS') NULL DEFAULT NULL"
]; }
function s71args(array $args):array {
    $out=['mode'=>'review'];while($args){$a=array_shift($args);if(in_array($a,['--apply','--verify','--bootstrap-empty'],true)){s71need($out['mode']==='review','Multiple modes.');$out['mode']=substr($a,2);}elseif(in_array($a,['--database','--backup','--fingerprint','--reference-root'],true)){s71need(!isset($out[$a])&&count($args)>0&&$args[0]!==''&&!str_starts_with($args[0],'--'),'Missing/duplicate argument '.$a);$out[$a]=array_shift($args);}elseif(in_array($a,['--rehearsal','--maintenance-confirmed','--approve-empty-schedules'],true)){s71need(!isset($out[$a]),'Duplicate flag.');$out[$a]=true;}else throw new RuntimeException('Unknown argument '.$a);}return $out;
}
function stage71Main(array $args,string $root):int {
    try{
        $o=s71args($args);$ref=json_decode(file_get_contents(__DIR__.'/stage71_schema_reference.json'),true,512,JSON_THROW_ON_ERROR);
        // Reference root is used only by the local packaging installer to load current main configuration.
        $configRoot=realpath($o['--reference-root']??$root);s71need($configRoot!==false&&is_file($configRoot.'/app/core/config.php'),'Application configuration not found.');
        require_once $configRoot.'/app/core/config.php';
        if(isset($o['--reference-root']))s71need(DB_NAME==='youthnexus'&&DB_HOST==='127.0.0.1','Package requires the reviewed local main configuration.');
        $db=$o['--database']??DB_NAME;s71need((bool)preg_match('/^[a-zA-Z0-9_]{1,64}$/D',$db),'Invalid database name.');
        $rehearsal=isset($o['--rehearsal']);if($rehearsal){s71need((bool)preg_match('/^youthnexus_stage71_rehearsal_[0-9_]+$/D',$db)&&$db!==DB_NAME,'Rehearsal must target a dedicated named clone.');}else s71need($db===DB_NAME,'Database must match application configuration.');
        if($o['mode']==='apply'){s71need(isset($o['--database'],$o['--maintenance-confirmed'],$o['--backup'],$o['--fingerprint']),'Apply requires explicit database, maintenance, private backup and fingerprint path.');s71need(is_file($o['--backup'])&&filesize($o['--backup'])>10000,'Private database backup required.');s71need(!file_exists($o['--fingerprint']),'Fingerprint path already exists.');}
        $p=new PDO('mysql:host='.DB_HOST.';dbname='.$db.';charset='.DB_CHARSET,DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        s71need($p->query('SELECT DATABASE()')->fetchColumn()===$db,'Wrong connected database.');if(isset($o['--reference-root']))s71need(s71count($p,'SELECT @@port')===3306,'Wrong local server port.');s71need(str_contains(strtolower((string)$p->query('SELECT VERSION()')->fetchColumn()),'mariadb'),'Reviewed MariaDB schema required.');s71need((int)$p->query('SELECT @@lower_case_table_names')->fetchColumn()===1,'Requires lower_case_table_names=1 (reviewed Windows-compatible schema).');
        $p->exec("SET SESSION sql_mode=IF(FIND_IN_SET('STRICT_TRANS_TABLES',@@SESSION.sql_mode)>0 OR FIND_IN_SET('STRICT_ALL_TABLES',@@SESSION.sql_mode)>0,@@SESSION.sql_mode,CONCAT_WS(',',NULLIF(@@SESSION.sql_mode,''),'STRICT_TRANS_TABLES'))");$p->exec('SET SESSION sql_quote_show_create=1');
        s71need((bool)preg_match('/(?:^|,)(STRICT_TRANS_TABLES|STRICT_ALL_TABLES)(?:,|$)/',(string)$p->query('SELECT @@SESSION.sql_mode')->fetchColumn()),'Strict SQL unavailable.');
        if($o['mode']==='bootstrap-empty'){
            s71need(isset($o['--database'],$o['--maintenance-confirmed']),'Empty bootstrap requires explicit database and maintenance authorization.');
            foreach(['TABLES'=>'TABLE_SCHEMA','TRIGGERS'=>'TRIGGER_SCHEMA','ROUTINES'=>'ROUTINE_SCHEMA','EVENTS'=>'EVENT_SCHEMA'] as $t=>$k)s71need(s71count($p,"SELECT COUNT(*) FROM information_schema.$t WHERE $k=DATABASE()")===0,'Bootstrap target is not empty.');
            // Schema-only: foreign-key checks are temporarily disabled solely for dependency ordering in a verified empty database.
            $mode=$p->query('SELECT @@SESSION.sql_mode')->fetchColumn();
            $p->exec('SET SESSION foreign_key_checks=0');
            try {foreach($ref['tables'] as $n=>$def){if(in_array($n,$ref['retired'],true))continue;$p->exec('CREATE TABLE '.s71ident($n).' '.preg_replace('/ AUTO_INCREMENT=\d+/','',$ref['post_tables'][$n]??$def));}foreach($ref['workflow'] as $e)$p->exec($e['ddl']);}
            finally{$p->exec('SET SESSION foreign_key_checks=1');}
            try{foreach($ref['triggers'] as $n=>$e){if(in_array($n,$ref['retired_triggers'],true))continue;$p->exec('SET SESSION sql_mode='.$p->quote($e['mode']));$p->exec('CREATE TRIGGER '.s71ident($n).' '.$e['timing'].' '.$e['event'].' ON '.s71ident($e['table']).' FOR EACH ROW '.$e['body']);}}
            finally{$p->exec('SET SESSION sql_mode='.$p->quote($mode));}
            s71need(s71profile($p,$ref)==='stage71','Bootstrap target schema differs.');foreach(s71names($p,"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'") as $n)s71need(s71count($p,'SELECT COUNT(*) FROM '.s71ident($n))===0,'Unexpected bootstrap records.');
            echo "STAGE 7.1 EMPTY SCHEMA VERIFIED. No users, credentials or demo records seeded.\n";return 0;
        }
        $profile=s71profile($p,$ref);echo "Database: $db; schema profile: $profile\n";s71blockers($p,$profile);
        if($o['mode']==='verify'){s71need($profile==='stage71','Stage 7.1 schema not present.');echo "STAGE 7.1 SCHEMA VERIFIED.\n";return 0;}
        if($o['mode']==='review'){echo "STAGE 7.1 DATABASE REVIEW PASSED. No DDL executed.\n";return 0;}
        if($profile==='stage71'){echo "Stage 7.1 already installed; no DDL needed.\n";return 0;}
        if($profile==='stage60')s71need(isset($o['--approve-empty-schedules']),'Explicit approval of empty schedule retirement required.');
        $keep=array_values(array_diff(array_keys($ref['tables']),$ref['retired']));if($profile==='stage70')$keep=array_merge($keep,array_keys($ref['workflow']));
        $before=s71snapshot($p,$keep);s71need(file_put_contents($o['--fingerprint'],json_encode($before,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),LOCK_EX)!==false,'Could not save private fingerprint.');
        s71need(s71profile($p,$ref)===$profile,'Schema changed since review.');s71blockers($p,$profile);s71need(s71snapshot($p,$keep,$before)===$before,'Records changed before DDL. Pause writers.');
        if($profile==='stage60'){foreach($ref['workflow'] as $name=>$e){$p->exec($e['ddl']);s71workflow($p,$name,$e);echo "Created $name\n";}s71blockers($p,$profile);$p->exec('DROP TABLE assetinspectionscheduleevent');$p->exec('DROP TABLE assetinspectionschedule');}
        foreach(s71ddl() as $i=>$sql){$p->exec($sql);echo 'Applied additive schema step '.($i+1).PHP_EOL;}
        s71need(s71profile($p,$ref)==='stage71','Post schema mismatch.');s71need(s71snapshot($p,$keep,$before)===$before,'Existing row values changed during schema upgrade. Keep writers stopped.');
        foreach(['decided_by','decided_at','decision_note'] as $c)s71need(s71count($p,'SELECT COUNT(*) FROM assettransfer WHERE '.s71ident($c).' IS NOT NULL')===0,'Unexpected populated decision metadata.');s71need(s71count($p,'SELECT COUNT(*) FROM fundallocation WHERE receipt_url IS NOT NULL')===0,'Unexpected receipt URLs.');
        echo 'PASS '.count($keep)." retained-table original-column fingerprints. New metadata NULL for existing rows.\nSTAGE 7.1 SCHEMA UPGRADE VERIFIED.\n";return 0;
    }catch(Throwable $e){fwrite(STDERR,'FAIL Stage 7.1: '.($e instanceof PDOException?'Database operation failed (SQLSTATE '.$e->getCode().'). Inspect private local server log.':$e->getMessage())."\nDDL auto-commits. If apply was started, do not rerun or restore blindly.\n");return 1;}
}
