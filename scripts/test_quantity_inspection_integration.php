<?php
/** REAL DB integration test. Writes only to a dedicated disposable schema; never run on main. */
if(PHP_SAPI!=='cli'){http_response_code(403);exit(1);}
require __DIR__.'/../app/core/config.php';
require __DIR__.'/../app/core/Database.php';
require __DIR__.'/../app/core/Model.php';
require __DIR__.'/../app/models/QuantityInspectionModel.php';
require __DIR__.'/../database/divisional_upgrade.php';
$testDb=$argv[2]??'';
if(count($argv)!==4||$argv[1]!=='--database'||$argv[3]!=='--allow-test-data'||!preg_match('/^youthnexus_qi_test_[0-9_]+$/D',$testDb)||$testDb===DB_NAME){fwrite(STDERR,"Use --database youthnexus_qi_test_YYYYMMDD --allow-test-data on a disposable schema only.\n");exit(1);}
$n=0;
function tqi(bool $ok,string $label):void {global $n;if(!$ok)throw new RuntimeException('FAIL '.$label);echo 'PASS '.$label.PHP_EOL;$n++;}
function rejectqi(callable $f,string $label):void {try{$f();}catch(InvalidArgumentException|RuntimeException $e){if($e instanceof PDOException)throw $e;tqi(true,$label);return;}throw new RuntimeException('Expected refusal '.$label);}
try {
    $p=new PDO('mysql:host='.DB_HOST.';dbname='.$testDb.';charset='.DB_CHARSET,DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_OBJ]);
    tqi($p->query('SELECT DATABASE()')->fetchColumn()===$testDb,'disposable target selected');
    Database::requireStrictSqlMode($p);
    $p->exec('SET SESSION sql_quote_show_create=1');
    // Both supported inspection schemas include notes; the audit extension is additive.
    // Verify the complete recognized profile, not just the inspection tables.
    tqi(in_array(duProfile($p),['quantity-notes','audit'],true),'exact extended schema');
    // Inject the disposable PDO into the production Database singleton only in this CLI process.
    $reflection=new ReflectionClass(Database::class);$instance=$reflection->newInstanceWithoutConstructor();
    $connection=$reflection->getProperty('pdo');$connection->setValue($instance,$p);$singleton=$reflection->getProperty('instance');$singleton->setValue(null,$instance);
    $m=new QuantityInspectionModel();$tag=bin2hex(random_bytes(5));
    $insert=static function(string $sql,array $args)use($p):int{$s=$p->prepare($sql);$s->execute($args);return (int)$p->lastInsertId();};
    $exec=static function(string $sql,array $args)use($p):void{$s=$p->prepare($sql);$s->execute($args);};
    $one=static function(string $sql,array $args)use($p){$s=$p->prepare($sql);$s->execute($args);return $s->fetchColumn();};
    $zone=$insert('INSERT INTO Zone (zonal_name) VALUES (?)',['QI zone '.$tag]);
    $d=$insert('INSERT INTO Division (division_name,zonal_id) VALUES (?,?)',['QI division '.$tag,$zone]);
    $other=$insert('INSERT INTO Division (division_name,zonal_id) VALUES (?,?)',['QI other '.$tag,$zone]);
    $club=$insert("INSERT INTO Club (club_name,division_id,registration_date,status,club_code) VALUES (?,?,CURDATE(),'Active',?)",['QI club '.$tag,$d,'QI'.$tag]);
    $user=static function(string $role,int $division,string $suffix)use($insert,$tag):int{return $insert("INSERT INTO User (username,email,password_hash,status,first_name,last_name,role,division_id) VALUES (?,?,?,'Active','Quantity','Test',?,?)",['qi_'.$tag.$suffix,'qi_'.$tag.$suffix.'@example.invalid',password_hash(bin2hex(random_bytes(12)),PASSWORD_DEFAULT),$role,$division]);};
    $co=$user('DivisionalCoordinator',$d,'c');$tr=$user('DivisionalTreasurer',$d,'t');$foreign=$user('DivisionalTreasurer',$other,'o');
    $cat=$insert('INSERT INTO AssetCatalogItem (category,item_name,sku,unit) VALUES (?,?,?,?)',['Test','Test asset '.$tag,'QI-'.$tag,'Units']);
    $clubStock=$insert("INSERT INTO AssetStock (catalog_item_id,owner_level,owner_id,quantity,allocated_quantity) VALUES (?,'Club',?,10,10)",[$cat,$club]);
    $divStock=$insert("INSERT INTO AssetStock (catalog_item_id,owner_level,owner_id,quantity,allocated_quantity) VALUES (?,'Divisional',?,2,0)",[$cat,$d]);
    $id=$m->create($co,$d,$club,date('Y-m-d'));
    rejectqi(fn()=>$m->create($co,$d,$club,date('Y-m-d')),'duplicate active inspection denied');
    rejectqi(fn()=>$m->create($tr,$d,$club,date('Y-m-d')),'Treasurer cannot create');
    rejectqi(fn()=>$m->detail($tr,'DivisionalTreasurer',$d,$id),'Treasurer cannot view draft');
    rejectqi(fn()=>$m->detail($foreign,'DivisionalTreasurer',$other,$id),'cross-division read denied');
    $row=$m->detail($co,'DivisionalCoordinator',$d,$id)['items'][0];$item=(int)$row->item_id;
    tqi((int)$row->book_quantity===10&&$row->physical_quantity===null,'inventory snapshot starts unvalidated');
    rejectqi(fn()=>$m->submit($co,$d,$id,[$item=>0]),'unvalidated report denied');
    rejectqi(fn()=>$m->validateItem($tr,$d,$id,$item,7,0),'Treasurer cannot validate');
    rejectqi(fn()=>$m->validateItem($co,$d,$id,$item,7,0,str_repeat('a',1001)),'overlength notes refused');
    $m->validateItem($co,$d,$id,$item,7,0,'Count verified. Replacement required.');
    tqi($m->detail($co,'DivisionalCoordinator',$d,$id)['items'][0]->additional_notes==='Count verified. Replacement required.','notes saved with validated count');
    rejectqi(fn()=>$m->submit($co,$d,$id,[$item=>0]),'stale submission version denied');
    $m->submit($co,$d,$id,[$item=>1]);
    $b=$m->detail($tr,'DivisionalTreasurer',$d,$id);tqi($b['inspection']->status==='AwaitingDistribution','report routed to Treasurer');
    tqi($b['items'][0]->additional_notes==='Count verified. Replacement required.','Treasurer sees submitted notes');
    rejectqi(fn()=>$m->validateItem($co,$d,$id,$item,8,1,'changed'),'submitted counts and notes locked');
    rejectqi(fn()=>$m->distribute($co,$d,$id,$item,1,2),'Coordinator cannot distribute');
    rejectqi(fn()=>$m->distribute($foreign,$other,$id,$item,1,2),'cross-division write denied');
    rejectqi(fn()=>$m->distribute($tr,$d,$id,$item,1,3),'insufficient stock / stale displayed amount rejected');
    $m->distribute($tr,$d,$id,$item,1,2);
    $b=$m->detail($tr,'DivisionalTreasurer',$d,$id);tqi($b['inspection']->status==='PartiallyDistributed'&&(int)$b['items'][0]->distributed_quantity===2&&count($b['journal'])===1,'partial replenishment saved');
    tqi((int)$one('SELECT quantity FROM AssetStock WHERE stock_id=?',[$divStock])===0,'division stock deducted');
    tqi((int)$one('SELECT quantity FROM AssetStock WHERE stock_id=?',[$clubStock])===10&&(int)$one('SELECT allocated_quantity FROM AssetStock WHERE stock_id=?',[$clubStock])===10,'club book and allocation unchanged');
    rejectqi(fn()=>$m->distribute($tr,$d,$id,$item,1,2),'duplicate form denied');
    rejectqi(fn()=>$m->distribute($tr,$d,$id,$item,2,1),'zero available stock denied');
    // Simulate stock arriving in this isolated fixture only.
    $exec('UPDATE AssetStock SET quantity=4 WHERE stock_id=?',[$divStock]);
    $m->distribute($tr,$d,$id,$item,2,1);
    $b=$m->detail($tr,'DivisionalTreasurer',$d,$id);tqi($b['inspection']->status==='Completed'&&(int)$b['items'][0]->distributed_quantity===3&&count($b['journal'])===2,'full replenishment closes report');
    tqi((int)$one('SELECT quantity FROM AssetStock WHERE stock_id=?',[$divStock])===3,'second replenishment deducted one unit');
    tqi((int)$one('SELECT quantity FROM AssetStock WHERE stock_id=?',[$clubStock])===10,'no double-credit');
    tqi($b['items'][0]->additional_notes==='Count verified. Replacement required.','replenishment preserves notes');
    rejectqi(fn()=>$m->distribute($tr,$d,$id,$item,3,1),'completed inspection immutable');
    $id2=$m->create($co,$d,$club,date('Y-m-d'));$r=$m->detail($co,'DivisionalCoordinator',$d,$id2)['items'][0];$m->validateItem($co,$d,$id2,(int)$r->item_id,11,0);$m->submit($co,$d,$id2,[(int)$r->item_id=>1]);
    tqi($m->detail($tr,'DivisionalTreasurer',$d,$id2)['inspection']->status==='Completed','surplus does not generate distribution');
    $id3=$m->create($co,$d,$club,date('Y-m-d'));$r=$m->detail($co,'DivisionalCoordinator',$d,$id3)['items'][0];$m->validateItem($co,$d,$id3,(int)$r->item_id,9,0);
    $exec('UPDATE AssetStock SET quantity=quantity+1 WHERE stock_id=?',[$clubStock]);$exec('UPDATE AssetStock SET quantity=quantity-1 WHERE stock_id=?',[$clubStock]);
    rejectqi(fn()=>$m->submit($co,$d,$id3,[(int)$r->item_id=>1]),'changed-and-restored stock revision detected');
    $m->cancel($co,$d,$id3,'Test stale snapshot');tqi($m->detail($co,'DivisionalCoordinator',$d,$id3)['inspection']->status==='Cancelled','stale draft preserved and closed');
    tqi(count($m->movementHistory($tr,$d,$cat))===2,'movement journal visible and scoped');
    echo "$n live integration checks passed on disposable database $testDb. Test fixture $tag remains for inspection; discard the disposable schema after review.\n";
} catch(Throwable $e){fwrite(STDERR,'FAIL: '.$e->getMessage().PHP_EOL);exit(1);}
