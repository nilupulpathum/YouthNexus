<?php
/** Synthetic-only, full three-level financial test; requires an unused schema-only disposable database. */
if(PHP_SAPI!=='cli'){http_response_code(403);exit(1);}
require __DIR__.'/../database/migrate_national_receipt_two_phase.php';
require __DIR__.'/../app/core/config.php';require __DIR__.'/../app/core/Database.php';require __DIR__.'/../app/core/Model.php';
foreach(['FundTransferModel','ZoneFundModel','DivisionalAllocationModel','ClubFundReconciliationModel'] as $model)require __DIR__.'/../app/models/'.$model.'.php';
$db=$argv[2]??'';
if(count($argv)!==4||$argv[1]!=='--database'||$argv[3]!=='--allow-test-data'||!preg_match('/^youthnexus_qi_test_[0-9_]+$/D',$db)||$db===DB_NAME||!in_array(DB_HOST,['127.0.0.1','localhost'],true)){fwrite(STDERR,"Dedicated local disposable database required.\n");exit(1);}
$n=0;function itCheck(bool $ok,string $label):void{global $n;if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";$n++;}
function itRefuse(callable $f,string $label):void{try{$f();}catch(InvalidArgumentException|RuntimeException $e){itCheck(true,$label);return;}throw new RuntimeException('Expected refusal: '.$label);}
$p=null;
try {
    $o=['--database'=>$db];$p=duConnection($o);itCheck(duProfile($p)==='audit','exact final schema');
    foreach(['User','Ledger','LedgerEntry','FundAllocation','BankAccount'] as $table)s71need(s71count($p,'SELECT COUNT(*) FROM '.s71ident($table))===0,'Use a fresh schema-only database; existing fixtures are not altered.');
    $p->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_OBJ);
    $reflect=new ReflectionClass(Database::class);$instance=$reflect->newInstanceWithoutConstructor();$reflect->getProperty('pdo')->setValue($instance,$p);$reflect->getProperty('instance')->setValue(null,$instance);
    $run=static function(string $sql,array $args=[])use($p){$s=$p->prepare($sql);$s->execute($args);return $s;};
    $insert=static function(string $sql,array $args)use($p,$run){$run($sql,$args);return (int)$p->lastInsertId();};
    $tag=bin2hex(random_bytes(5));$date=date('Y-m-d');
    $p->beginTransaction();
    $z=$insert('INSERT INTO Zone (zonal_name) VALUES (?)',['Integration zone '.$tag]);$other=$insert('INSERT INTO Zone (zonal_name) VALUES (?)',['Integration other '.$tag]);$d=$insert('INSERT INTO Division (division_name,zonal_id) VALUES (?,?)',['Integration division '.$tag,$z]);
    $c=$insert("INSERT INTO Club (club_name,division_id,registration_date,status,club_code) VALUES (?,?,CURDATE(),'Active',?)",['Integration club '.$tag,$d,'INT'.$tag]);
    $user=static function(string $role,string $suffix,?int $zone=null,?int $div=null)use($insert,$tag){$name='int_'.$tag.$suffix;return $insert("INSERT INTO User (username,email,password_hash,status,first_name,last_name,role,zonal_id,division_id,email_notifications_enabled,announcement_email_enabled) VALUES (?,?,?,'Active','Synthetic','Integration',?,?,?,0,0)",[$name,$name.'@example.invalid',password_hash(bin2hex(random_bytes(24)),PASSWORD_DEFAULT),$role,$zone,$div]);};
    $nat=$user('NYSCAdministrator','n');$zt=$user('ZonalTreasurer','z',$z);$foreign=$user('ZonalTreasurer','f',$other);$dt=$user('DivisionalTreasurer','d',$z,$d);
    $bank=static function(string $level,?int $owner,string $suffix)use($insert,$tag){return $insert("INSERT INTO BankAccount (owner_level,owner_id,bank_name,branch_name,account_number,account_label,status,verification_status) VALUES (?,?,'Synthetic Bank','Fixture',?,?,'Active','Verified')",[$level,$owner,$tag.$suffix,'Synthetic '.$suffix]);};
    $nb=$bank('National',null,'N');$zb=$bank('Zonal',$z,'Z');$dbank=$bank('Divisional',$d,'D');$cb=$bank('Club',$c,'C');
    $nl=$insert("INSERT INTO Ledger (owner_type,owner_level,owner_id,current_balance,status) VALUES ('Zone','National',0,1000,'Active')",[]);
    $run("INSERT INTO LedgerEntry (ledger_id,amount,type,category,description,status,date,created_by) VALUES (?,1000,'Income','Opening Balance','Synthetic fixture','Approved',?,?)",[$nl,$date,$nat]);$p->commit();
    $balance=fn(string $level,int $owner)=>$run('SELECT current_balance FROM Ledger WHERE owner_level=? AND owner_id=?',[$level,$owner])->fetchColumn();
    $status=fn(int $id)=>$run('SELECT status FROM FundAllocation WHERE allocation_id=?',[$id])->fetchColumn();
    $entries=fn(int $id)=>$run('SELECT le.*,l.owner_level FROM LedgerEntry le JOIN Ledger l ON l.ledger_id=le.ledger_id WHERE le.allocation_id=? ORDER BY le.entry_id',[$id])->fetchAll();
    $paired=static function(int $id,string $amount,string $from,string $to)use($entries,$status){$r=$entries($id);return count($r)===2&&$status($id)==='Completed'&&$r[0]->type==='Expense'&&$r[1]->type==='Income'&&$r[0]->status==='Approved'&&$r[1]->status==='Approved'&&$r[0]->owner_level===$from&&$r[1]->owner_level===$to&&$r[0]->amount===$amount&&$r[1]->amount===$amount;};
    $national=new FundTransferModel();$zone=new ZoneFundModel();$division=new DivisionalAllocationModel();
    $input=['target_zonal_id'=>$z,'source_account_id'=>$nb,'recipient_account_id'=>$zb,'amount'=>'400.25','transfer_date'=>$date,'reference_no'=>'INT-N-'.$tag,'purpose_description'=>'Synthetic transfer integration','receipt_url'=>'/synthetic-model-fixture.png','status'=>'Completed','authorized_by'=>$nat];
    itRefuse(fn()=>$national->createTransfer(array_replace($input,['amount'=>'0.001'])),'National fractional cent refused');
    $a=$national->createTransfer($input);
    itCheck($status($a)==='Processing'&&count($entries($a))===1&&$balance('National',0)==='599.75'&&$balance('Zonal',$z)===false,'National dispatch debits only sender');
    itCheck(count($zone->incomingNationalFunds($z))===1&&count($zone->incomingNationalFunds($other))===0,'National queue scoped to zone');
    itRefuse(fn()=>$zone->confirmNationalReceipt($other,$a,$foreign,'400.25','INT-WRONG-ZONE'),'foreign zone refused');
    itRefuse(fn()=>$zone->confirmNationalReceipt($z,$a,$zt,'400.24','INT-WRONG-AMOUNT'),'wrong receipt amount refused');
    itRefuse(fn()=>$zone->confirmNationalReceipt($z,$a,$zt,'400.25',''),'receipt reference required');
    itCheck($status($a)==='Processing'&&count($entries($a))===1,'failed receipts do not post income');
    $zone->confirmNationalReceipt($z,$a,$zt,'400.25','INT-RECEIPT-'.$tag);
    itCheck($paired($a,'400.25','National','Zonal')&&$balance('Zonal',$z)==='400.25','National receipt credits exactly once');
    itRefuse(fn()=>$zone->confirmNationalReceipt($z,$a,$zt,'400.25','INT-REPLAY'),'duplicate receipt refused');
    $b=$zone->createAllocation($z,$zt,['division_id'=>$d,'bank_account_id'=>$zb,'amount'=>'200.10','transfer_date'=>$date,'reference'=>'INT-Z-'.$tag,'purpose'=>'Synthetic zonal transfer','receipt_url'=>'/synthetic-model-fixture.png']);
    itCheck($paired($b,'200.10','Zonal','Divisional')&&$balance('Zonal',$z)==='200.15'&&$balance('Divisional',$d)==='200.10','Zonal to Division posts both ledgers immediately');
    $dl=(int)$run("SELECT ledger_id FROM Ledger WHERE owner_level='Divisional' AND owner_id=?",[$d])->fetchColumn();
    $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLbtAAAAABJRU5ErkJggg==');
    $proof=['data'=>$png,'mime'=>'image/png','size'=>strlen($png),'hash'=>hash('sha256',$png)];
    $cAlloc=$division->createAllocation($d,$dl,$dt,['club_id'=>$c,'bank_account_id'=>$dbank,'recipient_bank_account_id'=>$cb,'amount'=>'75.05','fund_category'=>'Synthetic','transfer_date'=>$date,'reference_no'=>$division->generateReference(),'disbursement_method'=>'RTGS','purpose_description'=>'Synthetic division transfer','payment'=>['amount'=>'75.05','reference'=>'INT-PAY-'.$tag,'date'=>$date,'proof'=>$proof]]);
    itCheck($paired($cAlloc,'75.05','Divisional','Club')&&$balance('Divisional',$d)==='125.05'&&$balance('Club',$c)==='75.05','Division to Club posts both ledgers immediately');
    itCheck((int)$run("SELECT COUNT(*) FROM ClubFundReconciliation WHERE allocation_id=? AND event_type='Payment'",[$cAlloc])->fetchColumn()===1,'sender evidence retained');
    itCheck($balance('National',0)==='599.75'&&$balance('Zonal',$z)==='200.15','earlier ledger balances unchanged by lower transfers');
    $pending=$national->createTransfer(array_replace($input,['amount'=>'20.00','reference_no'=>'INT-PENDING-'.$tag]));
    $inspect=duConnection($o);$plan=nrPlan($inspect,false);itCheck($plan['pending']===[$pending]&&!$plan['legacy']&&!$plan['blocked'],'new marked dispatch excluded from legacy settlement');
    echo "$n live three-level checks passed on $db. Synthetic fixture $tag remains.\n";
}catch(Throwable $e){if($p&&$p->inTransaction())$p->rollBack();fwrite(STDERR,'FAIL integration: '.$e->getMessage()."\nDisposable fixture may remain; do not rerun against a populated schema.\n");exit(1);}
