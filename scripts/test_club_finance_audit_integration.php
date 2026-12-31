<?php
/** Real MariaDB integration test. Writes only to a named disposable schema and one temporary synthetic receipt file. */
if(PHP_SAPI!=='cli'){http_response_code(403);exit(1);}
require __DIR__.'/../app/core/config.php';require __DIR__.'/../app/core/Database.php';require __DIR__.'/../app/core/Model.php';require __DIR__.'/../app/models/ClubFinanceAuditModel.php';require __DIR__.'/../database/migrate_club_finance_audits.php';
$db=$argv[2]??'';if(count($argv)!==4||$argv[1]!=='--database'||$argv[3]!=='--allow-test-data'||!preg_match('/^youthnexus_(?:ca|qi)_test_[0-9_]+$/D',$db)||$db===DB_NAME){fwrite(STDERR,"Use --database youthnexus_ca_test_YYYYMMDD --allow-test-data on a disposable schema only.\n");exit(1);}
$n=0;$file=null;function tca(bool $ok,string $label):void{global $n;if(!$ok)throw new RuntimeException('FAIL '.$label);echo 'PASS '.$label.PHP_EOL;$n++;}function rca(callable $f,string $label):void{try{$f();}catch(InvalidArgumentException|RuntimeException $e){if($e instanceof PDOException)throw $e;tca(true,$label);return;}throw new RuntimeException('Expected refusal '.$label);}
$exit=0;try{
 $p=new PDO('mysql:host='.DB_HOST.';dbname='.$db.';charset='.DB_CHARSET,DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_OBJ]);tca($p->query('SELECT DATABASE()')->fetchColumn()===$db,'disposable target selected');Database::requireStrictSqlMode($p);$p->exec('SET SESSION sql_quote_show_create=1');tca(s71profile($p,caProfile(true))==='stage71','exact extended schema');
 $reflection=new ReflectionClass(Database::class);$instance=$reflection->newInstanceWithoutConstructor();$reflection->getProperty('pdo')->setValue($instance,$p);$reflection->getProperty('instance')->setValue(null,$instance);$m=new ClubFinanceAuditModel();$tag=bin2hex(random_bytes(5));
 $run=static function($sql,$args=[])use($p){$s=$p->prepare($sql);$s->execute($args);return $s;};$insert=static function($sql,$args)use($p,$run){$run($sql,$args);return (int)$p->lastInsertId();};
 $zone=$insert('INSERT INTO Zone (zonal_name) VALUES (?)',['CA zone '.$tag]);$d=$insert('INSERT INTO Division (division_name,zonal_id) VALUES (?,?)',['CA division '.$tag,$zone]);$other=$insert('INSERT INTO Division (division_name,zonal_id) VALUES (?,?)',['CA other '.$tag,$zone]);$club=$insert("INSERT INTO Club (club_name,division_id,registration_date,status,club_code) VALUES (?,?,CURDATE(),'Active',?)",['CA club '.$tag,$d,'CA'.$tag]);
 $user=static function($role,$div,$suffix)use($insert,$tag){return $insert("INSERT INTO User (username,email,password_hash,status,first_name,last_name,role,division_id) VALUES (?,?,?,'Active','Audit','Test',?,?)",['ca_'.$tag.$suffix,'ca_'.$tag.$suffix.'@example.invalid',password_hash(bin2hex(random_bytes(12)),PASSWORD_DEFAULT),$role,$div]);};$tr=$user('DivisionalTreasurer',$d,'t');$co=$user('DivisionalCoordinator',$d,'c');$foreign=$user('DivisionalCoordinator',$other,'o');
 $ledger=$insert("INSERT INTO Ledger (owner_type,owner_level,owner_id,current_balance,status) VALUES ('Club','Club',?,80,'Active')",[$club]);
 $dir=__DIR__.'/../public/uploads/ledger-receipts';if(!is_dir($dir)&&!mkdir($dir,0775,true))throw new RuntimeException('Cannot create fixture directory.');$name=bin2hex(random_bytes(16)).'.png';$file=$dir.'/'.$name;$url='/uploads/ledger-receipts/'.$name;$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aR1sAAAAASUVORK5CYII=');if(file_put_contents($file,$png)!==strlen($png))throw new RuntimeException('Cannot write synthetic receipt.');
 $date=date('Y-m-d');$prev=date('Y-m-d',strtotime('-1 day'));$add=static function($amt,$type,$status,$when,$receipt=null)use($insert,$ledger,$tr){return $insert('INSERT INTO LedgerEntry (ledger_id,amount,type,category,description,attachment_url,status,created_by,date) VALUES (?,?,?,?,?,?,?,?,?)',[$ledger,$amt,$type,'Test','Synthetic fixture',$receipt,$status,$tr,$when]);};
 $add('100.00','Income','Approved',$prev);$income=$add('30.00','Income','Approved',$date,$url);$expense=$add('50.00','Expense','Approved',$date);$void=$add('10.00','Expense','Voided',$date,$url);$add('20.00','Expense','Pending',$date);
 $before=$run('SELECT * FROM LedgerEntry WHERE ledger_id=? ORDER BY entry_id',[$ledger])->fetchAll(PDO::FETCH_ASSOC);$bal=$run('SELECT current_balance FROM Ledger WHERE ledger_id=?',[$ledger])->fetchColumn();
 $id=$m->create($tr,$d,$club,$date,$date);$get=fn($role='DivisionalTreasurer',$uid=null,$rev=null)=>$m->detail($uid??($role==='DivisionalTreasurer'?$tr:$co),$d,$role,$id,$rev);$version=fn()=>(int)$get()['audit']->version;$row=static function($data,$entry){foreach($data['items'] as $r)if((int)$r->entry_id===$entry)return $r;throw new RuntimeException('Missing entry fixture.');};
 tca($get()['summary']===['opening'=>'100.00','income'=>'30.00','expenses'=>'50.00','closing'=>'80.00'],'exact opening and approved-only totals');tca(count($get()['items'])===4,'pending and voided retained in history');rca(fn()=>$m->create($tr,$d,$club,$date,$date),'duplicate active audit refused');rca(fn()=>$m->create($co,$d,$club,$date,$date),'Coordinator cannot create');rca(fn()=>$get('DivisionalCoordinator'),'Coordinator cannot view unsubmitted report');rca(fn()=>$m->detail($foreign,$other,'DivisionalCoordinator',$id),'cross-division read refused');
 $i=(int)$row($get(),$income)->review_id;$x=(int)$row($get(),$expense)->review_id;$v=(int)$row($get(),$void)->review_id;
 tca($m->evidence($tr,$d,'DivisionalTreasurer',$id,$i)->evidence_blob===$png,'snapshot receipt bytes retained');rca(fn()=>$m->evidence($foreign,$other,'DivisionalCoordinator',$id,$i),'cross-division evidence denied');rca(fn()=>$m->submit($tr,$d,$id,$version()),'unreviewed submission blocked');rca(fn()=>$m->reviewEntry($tr,$d,$id,$v,$version(),'10',false,''),'voided entry cannot be verified');rca(fn()=>$m->reviewEntry($co,$d,$id,$i,$version(),'30',false,''),'Coordinator cannot edit receipt amount');rca(fn()=>$m->reviewEntry($tr,$d,$id,$i,$version(),'29',false,''),'mismatch note required');
 $m->reviewEntry($tr,$d,$id,$i,$version(),'29.00',false,'Receipt discrepancy');$m->addNote($tr,$d,$id,$i,$version(),'Second note');rca(fn()=>$m->reviewEntry($tr,$d,$id,$i,0,'30',false,''),'stale version denied');$m->reviewEntry($tr,$d,$id,$x,$version(),null,true,'Receipt missing');tca($row($get(),$expense)->receipt_amount===null,'missing receipt not zero');$m->submit($tr,$d,$id,$version());tca($get('DivisionalCoordinator')['audit']->status==='AwaitingReview','Coordinator receives submitted report');rca(fn()=>$m->reviewEntry($tr,$d,$id,$i,$version(),'30',false,''),'submitted review immutable');rca(fn()=>$m->complete($tr,$d,$id,$version(),''),'Treasurer cannot complete');rca(fn()=>$m->complete($co,$d,$id,$version(),''),'unconfirmed entries block completion');
 $m->confirmEntry($co,$d,$id,$x,$version(),false,'Missing evidence documented');$m->confirmEntry($co,$d,$id,$i,$version(),true,'Check receipt again');$m->returnAudit($co,$d,$id,$version(),'Correct reviewed amount');tca($get()['audit']->status==='Returned'&&(int)$get()['audit']->revision===2,'return creates new revision');$new=(int)$row($get(),$income)->review_id;rca(fn()=>$m->submit($tr,$d,$id,$version()),'unchanged flagged entry blocks resubmission');$m->reviewEntry($tr,$d,$id,$new,$version(),'30.00',false,'Corrected');tca($row($get('DivisionalTreasurer',null,1),$income)->receipt_amount==='29.00','prior submitted value preserved');
 // Evidence content changes are detected even without a ledger edit.
 file_put_contents($file,$png.'changed');rca(fn()=>$m->submit($tr,$d,$id,$version()),'changed receipt bytes block submission');file_put_contents($file,$png);
 $m->submit($tr,$d,$id,$version());$newX=(int)$row($get(),$expense)->review_id;
 tca($row($get(),$expense)->coordinator_status==='Confirmed','unchanged confirmation retained after resubmission');tca($row($get(),$income)->coordinator_status==='Pending','corrected entry needs independent review');rca(fn()=>$m->complete($co,$d,$id,$version(),''),'corrected entry blocks completion');$m->confirmEntry($co,$d,$id,$new,$version(),false,'Checked');
 // Another return with new notes on a formerly confirmed entry must invalidate only that entry.
 $m->returnAudit($co,$d,$id,$version(),'Add explanation');$new=(int)$row($get(),$income)->review_id;$newX=(int)$row($get(),$expense)->review_id;$m->addNote($tr,$d,$id,$newX,$version(),'Additional explanation');tca($row($get(),$expense)->coordinator_status==='Pending','additional note invalidates confirmation');$m->submit($tr,$d,$id,$version());tca($row($get(),$income)->coordinator_status==='Confirmed','unmodified entry remains confirmed across revisions');tca($row($get(),$expense)->coordinator_status==='Pending','note change requires review after submission');$m->confirmEntry($co,$d,$id,$newX,$version(),false,'Explanation checked');
 $run('UPDATE LedgerEntry SET description=? WHERE entry_id=?',['Changed fixture',$expense]);rca(fn()=>$m->complete($co,$d,$id,$version(),''),'changed ledger blocks completion');$run('UPDATE LedgerEntry SET description=? WHERE entry_id=?',['Synthetic fixture',$expense]);
 $m->complete($co,$d,$id,$version(),'Audit findings verified');$final=$get('DivisionalCoordinator');tca($final['audit']->status==='Completed'&&$final['audit']->outcome==='WithFindings','Coordinator completes with documented findings');tca(count(array_filter($final['logs'],fn($l)=>$l->note!==null))>=6,'notes and activity retained');rca(fn()=>$m->addNote($tr,$d,$id,$new,$version(),'after completion'),'completed report locked');tca($run('SELECT * FROM LedgerEntry WHERE ledger_id=? ORDER BY entry_id',[$ledger])->fetchAll(PDO::FETCH_ASSOC)===$before&&$run('SELECT current_balance FROM Ledger WHERE ledger_id=?',[$ledger])->fetchColumn()===$bal,'ledger and balance unchanged by audit');tca($m->evidence($co,$d,'DivisionalCoordinator',$id,$new)->evidence_blob===$png,'completed receipt remains accessible');
 // A fresh snapshot must never inherit confirmations, even if the period and values are unchanged.
 $id2=$m->create($tr,$d,$club,$date,$date);$g2=fn()=>$m->detail($tr,$d,'DivisionalTreasurer',$id2);$v2=fn()=>(int)$g2()['audit']->version;$i2=(int)$row($g2(),$income)->review_id;$x2=(int)$row($g2(),$expense)->review_id;$m->reviewEntry($tr,$d,$id2,$i2,$v2(),'30.00',false,'');$m->reviewEntry($tr,$d,$id2,$x2,$v2(),null,true,'Receipt missing');$m->submit($tr,$d,$id2,$v2());$m->confirmEntry($co,$d,$id2,$i2,$v2(),false,'');$m->returnAudit($co,$d,$id2,$v2(),'Refresh source');$m->refreshSnapshot($tr,$d,$id2,$v2(),'New snapshot');tca($row($g2(),$income)->coordinator_status==='Pending'&&$row($g2(),$income)->review_status==='Unverified','fresh snapshot resets previous confirmation');rca(fn()=>$m->submit($tr,$d,$id2,$v2()),'fresh snapshot requires all reviews');$m->cancel($tr,$d,$id2,$v2(),'Fixture closed');
 // Separate fixture audit of two genuine mismatches; actual void approval is exercised, not simulated by audit code.
 require_once __DIR__.'/../app/models/DivisionalVoidApprovalModel.php';
 $clubTr=$insert("INSERT INTO User (username,email,password_hash,status,first_name,last_name,role,division_id,club_id) VALUES (?,?,?,'Active','Club','Fixture','ClubTreasurer',?,?)",['ca_'.$tag.'ct','ca_'.$tag.'ct@example.invalid',password_hash(bin2hex(random_bytes(12)),PASSWORD_DEFAULT),$d,$club]);
 $extra=$add('31.00','Income','Approved',$date,$url);$run('UPDATE Ledger SET current_balance=current_balance+31 WHERE ledger_id=?',[$ledger]);
 $id3=$m->create($tr,$d,$club,$date,$date);$g3=fn($role='DivisionalTreasurer',$uid=null,$rev=null)=>$m->detail($uid??($role==='DivisionalTreasurer'?$tr:$co),$d,$role,$id3,$rev);$v3=fn()=>(int)$g3()['audit']->version;
 $i3=(int)$row($g3(),$income)->review_id;$x3=(int)$row($g3(),$expense)->review_id;$z3=(int)$row($g3(),$extra)->review_id;
 $m->reviewEntry($tr,$d,$id3,$i3,$v3(),'29.00',false,'Ledger amount error');$m->reviewEntry($tr,$d,$id3,$z3,$v3(),'29.00',false,'Second amount error');$m->reviewEntry($tr,$d,$id3,$x3,$v3(),null,true,'No receipt');$m->submit($tr,$d,$id3,$v3());
 rca(fn()=>$m->confirmEntry($co,$d,$id3,$i3,$v3(),false,'','ledger'),'classification requires independent remark');
 rca(fn()=>$m->confirmEntry($co,$d,$id3,$i3,$v3(),false,'wrong','evidence'),'invalid classification refused by model');
 $m->confirmEntry($co,$d,$id3,$i3,$v3(),false,'Actual ledger error','ledger');$m->confirmEntry($co,$d,$id3,$z3,$v3(),false,'Actual ledger error','ledger');$m->confirmEntry($co,$d,$id3,$x3,$v3(),false,'Evidence missing','evidence');
 tca(ClubFinanceAuditRules::findingLabel($row($g3(),$income),$g3()['logs'],1)==='Ledger amount error identified','classification persisted');
 rca(fn()=>$m->linkCorrection($tr,$d,$id3,$i3,$v3(),$extra,'Too early'),'link requires completed audit');
 $m->complete($co,$d,$id3,$v3(),'Findings documented');$originalReport=$g3();
 tca($originalReport['audit']->outcome==='WithFindings','financial correction not required for audit completion');
 rca(fn()=>$m->linkCorrection($tr,$d,$id3,$i3,$v3(),$extra,'No authorized void'),'link requires approved void');
 $vr=static function($entry)use($insert,$clubTr,$tr){return $insert("INSERT INTO VoidRequest (entry_id,requested_by,requested_to,scope_direction,reason,status) VALUES (?,?,?,'ClubToDivision','Synthetic audit correction','Pending')",[$entry,$clubTr,$tr]);};
 require_once __DIR__.'/../app/models/DivisionalDashboardModel.php';
 $voidModel = new DivisionalVoidApprovalModel();
 $dashboardModel = new DivisionalDashboardModel();
 $blocked = $vr($income);
 $balanceBeforeVoid = $run('SELECT current_balance FROM Ledger WHERE ledger_id=?', [$ledger])->fetchColumn();
 $run('UPDATE VoidRequest SET requested_to=? WHERE void_request_id=?', [$co, $blocked]);
 $pending = $voidModel->getPendingRequests($d);
 tca(count($pending) === 1 && (int)$pending[0]->void_request_id === $blocked
     && str_contains($pending[0]->review_issue ?? '', 'recorded recipient'), 'misassigned pending request has an explicit review block');
 try {
     $voidModel->decide($d, $blocked, $tr, 'approve', '');
     throw new LogicException('Misassigned request must not be approved');
 } catch (RuntimeException $e) {
     tca(str_contains($e->getMessage(), 'recorded recipient'), 'misassignment is not reported as already decided');
 }
 tca($run('SELECT status FROM VoidRequest WHERE void_request_id=?', [$blocked])->fetchColumn() === 'Pending'
     && $run('SELECT current_balance FROM Ledger WHERE ledger_id=?', [$ledger])->fetchColumn() === $balanceBeforeVoid,
     'refused request preserves pending state and ledger balance');
 // Repair only this synthetic fixture and reuse it for the ordinary rejection scenario.
 $run('UPDATE VoidRequest SET requested_to=? WHERE void_request_id=?', [$tr, $blocked]);
 rca(fn()=>$voidModel->decide($d,$blocked,$co,'approve','Wrong actor'),'Coordinator cannot approve club ledger void');
 $rejected=$blocked;$voidModel->decide($d,$rejected,$tr,'reject','Synthetic rejection');tca($g3()['followups'][$income]['status']==='Void request: Rejected','rejected request detected');
 $approved=$vr($income);tca($g3()['followups'][$income]['status']==='Void request: Pending','pending request detected');
 $pendingBefore = $voidModel->getSummary($d)['pending'];
 tca($pendingBefore === 1 && $dashboardModel->getSummary($d)['pending_voids'] === 1, 'pending approval shown on both workspace and dashboard');
 $voidModel->decide($d,$approved,$tr,'approve','Synthetic authorized correction');
 tca($voidModel->getSummary($d)['pending'] === 0 && $dashboardModel->getSummary($d)['pending_voids'] === 0
     && count($dashboardModel->getPendingVoidRequests($d)) === 0 && count($voidModel->getPendingRequests($d)) === 0,
     'approval removes request and updates both pending counts');
 tca(count(array_filter($voidModel->getDecidedRequests($d), fn($r)=>(int)$r->void_request_id===$approved && $r->status==='Approved')) === 1,
     'approved request appears exactly once in history');
 $balanceAfterVoid=$run('SELECT current_balance FROM Ledger WHERE ledger_id=?', [$ledger])->fetchColumn();
 tca((float)$balanceAfterVoid === (float)$balanceBeforeVoid - 30.0, 'approved income void adjusts club balance exactly once');
 rca(fn()=>$voidModel->decide($d,$approved,$tr,'approve','Duplicate'),'duplicate void approval refused');
 tca($run('SELECT current_balance FROM Ledger WHERE ledger_id=?', [$ledger])->fetchColumn() === $balanceAfterVoid, 'duplicate approval does not change balance');
 $voidModel->decide($d,$vr($extra),$tr,'approve','Synthetic authorized correction');
 tca($g3()['followups'][$income]['status']==='Void approved — replacement not linked','approved void detected automatically');
 $replacement=$add('29.00','Income','Approved',$date,$url);$wrong=$add('28.00','Income','Approved',$date,$url);$noEvidence=$add('29.00','Income','Approved',$date);$run('UPDATE Ledger SET current_balance=current_balance+86 WHERE ledger_id=?',[$ledger]);
 rca(fn()=>$m->linkCorrection($co,$d,$id3,$i3,$v3(),$replacement,'Wrong role'),'Coordinator cannot link');
 rca(fn()=>$m->linkCorrection($tr,$d,$id3,$x3,$v3(),$replacement,'Missing'),'missing evidence finding cannot link amount');
 rca(fn()=>$m->linkCorrection($tr,$d,$id3,$i3,$v3(),$wrong,'Wrong amount'),'wrong replacement amount refused');
 rca(fn()=>$m->linkCorrection($tr,$d,$id3,$i3,$v3(),$noEvidence,'Missing attachment'),'replacement evidence required');
 rca(fn()=>$m->correctionEvidence($foreign,$other,'DivisionalCoordinator',$id3,$i3,$replacement),'cross-division correction evidence denied');
 rca(fn()=>$m->correctionEvidence($co,$d,'DivisionalCoordinator',$id3,$i3,$replacement),'Coordinator cannot open unlinked candidate');
 tca($m->correctionEvidence($tr,$d,'DivisionalTreasurer',$id3,$i3,$replacement)->evidence_blob===$png,'Treasurer can preview eligible receipt');
 $beforeLink=$run('SELECT * FROM LedgerEntry WHERE ledger_id=? ORDER BY entry_id',[$ledger])->fetchAll(PDO::FETCH_ASSOC);$balanceLink=$run('SELECT current_balance FROM Ledger WHERE ledger_id=?',[$ledger])->fetchColumn();
 $m->linkCorrection($tr,$d,$id3,$i3,$v3(),$replacement,'Verified same transaction and replacement evidence');$afterLink=$g3('DivisionalCoordinator');
 tca($afterLink['followups'][$income]['status']==='Replacement linked — verified by officer','linked replacement tracked');
 tca($m->correctionEvidence($co,$d,'DivisionalCoordinator',$id3,$i3,$replacement)->evidence_blob===$png,'Coordinator can inspect linked evidence');
 rca(fn()=>$m->linkCorrection($tr,$d,$id3,$i3,$v3(),$replacement,'Duplicate'),'duplicate link refused');
 rca(fn()=>$m->linkCorrection($tr,$d,$id3,$z3,$v3(),$replacement,'Duplicate across entries'),'replacement cannot correct two originals');
 tca($afterLink['summary']===$originalReport['summary']&&$afterLink['audit']->outcome===$originalReport['audit']->outcome&&count($afterLink['logs'])===count($originalReport['logs'])&&$row($afterLink,$income)->receipt_amount===$row($originalReport,$income)->receipt_amount,'completed report unchanged; follow-up separated');
 tca($run('SELECT * FROM LedgerEntry WHERE ledger_id=? ORDER BY entry_id',[$ledger])->fetchAll(PDO::FETCH_ASSOC)===$beforeLink&&$run('SELECT current_balance FROM Ledger WHERE ledger_id=?',[$ledger])->fetchColumn()===$balanceLink,'link creates no financial postings');
 file_put_contents($file,$png.'changed');tca($g3()['followups'][$income]['status']==='Linked replacement changed — check again','changed replacement evidence detected');file_put_contents($file,$png);
 $run('UPDATE LedgerEntry SET description=? WHERE entry_id=?',['Changed replacement fixture',$replacement]);tca($g3()['followups'][$income]['status']==='Linked replacement changed — check again','changed replacement posting detected');$run('UPDATE LedgerEntry SET description=? WHERE entry_id=?',['Synthetic fixture',$replacement]);
 echo "$n live club finance audit integration checks passed on $db. Synthetic fixture $tag remains in this disposable database.\n";
}catch(Throwable $e){fwrite(STDERR,'FAIL '.$e->getMessage().PHP_EOL);$exit=1;}finally{if($file!==null&&is_file($file))unlink($file);}exit($exit);
