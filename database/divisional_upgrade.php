<?php
/** Explicit, guarded extension sequence for a verified Stage 7.1 installation. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require_once __DIR__.'/migrate_club_finance_audits.php';

function duOptions(array $args): array {
    $o=s71args($args);
    s71need(in_array($o['mode'],['review','verify','apply'],true),'Use review (default), --verify or --apply.');
    foreach(array_keys($o) as $k) s71need(in_array($k,['mode','--database','--backup','--maintenance-confirmed','--rehearsal'],true),'Unsupported option '.$k);
    require_once __DIR__.'/../app/core/config.php';
    $db=$o['--database']??'';
    s71need((bool)preg_match('/^[A-Za-z0-9_]{1,64}$/D',$db),'Explicit database required.');
    if(isset($o['--rehearsal'])) s71need($db!==DB_NAME&&preg_match('/^youthnexus_qi_test_[0-9_]+$/D',$db),'Rehearsal requires a separate youthnexus_qi_test_ database.');
    else s71need($db===DB_NAME,'Database must match application configuration.');
    if($o['mode']==='apply') s71need(isset($o['--maintenance-confirmed'],$o['--backup'])&&is_file($o['--backup'])&&filesize($o['--backup'])>10000,'Apply requires stopped writers and a private full backup.');
    return $o;
}

function duConnection(array $o): PDO {
    $db=$o['--database'];
    $p=new PDO('mysql:host='.DB_HOST.';dbname='.$db.';charset='.DB_CHARSET,DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    s71need($p->query('SELECT DATABASE()')->fetchColumn()===$db,'Wrong database.');
    s71need(str_contains(strtolower((string)$p->query('SELECT VERSION()')->fetchColumn()),'mariadb')&&(int)$p->query('SELECT @@lower_case_table_names')->fetchColumn()===1,'Reviewed Windows MariaDB configuration required.');
    $p->exec("SET SESSION sql_mode=IF(FIND_IN_SET('STRICT_TRANS_TABLES',@@SESSION.sql_mode)>0 OR FIND_IN_SET('STRICT_ALL_TABLES',@@SESSION.sql_mode)>0,@@SESSION.sql_mode,CONCAT_WS(',',NULLIF(@@SESSION.sql_mode,''),'STRICT_TRANS_TABLES'))");
    $p->exec('SET SESSION sql_quote_show_create=1');
    return $p;
}

/** Recognize all supported complete extension states without weakening exact verification. */
function duReference(array $tables,bool $notes): array {
    $q=count(array_intersect($tables,array_keys(qiReference())));$a=count(array_intersect($tables,array_keys(caReference())));
    s71need(in_array($q,[0,3],true)&&in_array($a,[0,3],true),'Partial extension; stop for review.');
    s71need((!$notes||$q===3)&&($a===0||($q===3&&$notes)),'Invalid extension dependency.');
    $ref=json_decode(file_get_contents(__DIR__.'/stage71_schema_reference.json'),true,512,JSON_THROW_ON_ERROR);
    if($q) $ref['workflow']+=qiReference($notes);
    if($a) $ref['workflow']+=caReference();
    return ['reference'=>$ref,'state'=>$a?'audit':($q?($notes?'quantity-notes':'quantity'):'stage71')];
}
function duProfile(PDO $p): string {
    $tables=s71names($p,"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'");
    $notes=s71count($p,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='quantityinspectionitem' AND COLUMN_NAME='additional_notes'")===1;
    $r=duReference($tables,$notes);
    s71need(s71profile($p,$r['reference'])==='stage71','Verified Stage 7.1 baseline required; see docs/stage71-integration.md.');
    return $r['state'];
}
function duMigration(array $args): int {
    try {
        $o=duOptions($args);$p=duConnection($o);$state=duProfile($p);
        echo 'Database: '.$o['--database'].'; exact profile: '.$state.PHP_EOL;
        if($o['mode']==='review') {
            echo 'Schema upgrade plan: '.($state==='audit'?'already current':($state==='quantity-notes'?'club finance audit extension':'quantity inspection + notes, then club finance audit extension')).PHP_EOL;
            echo "DIVISIONAL UPGRADE REVIEW PASSED. No changes.\n";return 0;
        }
        if($o['mode']==='apply'&&$state!=='audit') {
            if($state!=='quantity-notes') s71need(qiMigration($args)===0,'Quantity migration failed; stop.');
            s71need(duProfile($p)==='quantity-notes','Quantity notes profile required.');
            s71need(caMigration($args)===0,'Club audit migration failed; stop.');
        }
        s71need(duProfile($p)==='audit','Final club audit extension not installed.');
        echo "DIVISIONAL SCHEMA VERIFIED (69 tables; 35 triggers).\n";return 0;
    } catch(Throwable $e) {
        fwrite(STDERR,'FAIL divisional upgrade: '.($e instanceof PDOException?'SQLSTATE '.$e->getCode():$e->getMessage())."\nIf apply started, keep writers stopped; DDL auto-commits. Do not retry blindly.\n");return 1;
    }
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) exit(duMigration(array_slice($argv,1)));
