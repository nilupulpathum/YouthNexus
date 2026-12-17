<?php
if(PHP_SAPI!=='cli'){http_response_code(403);exit(1);}
require __DIR__.'/../database/stage71_upgrade.php';
$r=json_decode(file_get_contents(__DIR__.'/../database/stage71_schema_reference.json'),true,512,JSON_THROW_ON_ERROR);
$old=array_keys($r['tables']);$keep=array_values(array_diff($old,$r['retired']));$final=array_merge($keep,array_keys($r['workflow']));$tg=array_values(array_diff($r['pre_triggers'],$r['retired_triggers']));
$pre=array_map('s71shape',$r['tables']);$post=$pre;foreach($r['post_tables'] as $n=>$d)$post[$n]=s71shape($d);
$n=0;function ok71($x,$m){global $n;if(!$x)throw new RuntimeException($m);echo 'PASS '.$m.PHP_EOL;$n++;}function bad71(callable $f,$m){try{$f();}catch(RuntimeException $e){ok71(true,$m);return;}throw new RuntimeException('Expected refusal: '.$m);}
ok71(count($old)===61&&count($r['pre_triggers'])===39,'original profile counts');
ok71(count($final)===63&&count($tg)===35,'target profile counts');
ok71(s71classify($old,$r['pre_triggers'],$pre,$r)==='stage60','stage60 detected');
ok71(s71classify($final,$tg,$pre,$r)==='stage70','stage70 detected');
ok71(s71classify($final,$tg,$post,$r)==='stage71','stage71 detected');
bad71(fn()=>s71classify(array_slice($final,1),$tg,$post,$r),'missing table refused');
bad71(fn()=>s71classify($final,array_slice($tg,1),$post,$r),'missing trigger refused');
$p=$pre;$p['assettransfer']=$post['assettransfer'];bad71(fn()=>s71classify($final,$tg,$p,$r),'partial upgrade refused');
$p=$post;$p['assettransfer'][0]='altered';bad71(fn()=>s71classify($final,$tg,$p,$r),'unexpected target definition refused');
ok71(s71shape("CREATE TABLE `x` (\n  `id` int(11) NOT NULL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB AUTO_INCREMENT=999")===s71shape("(\n  PRIMARY KEY (`id`),\n  `id` int(11) NOT NULL\n) ENGINE=InnoDB AUTO_INCREMENT=2"),'format and counter normalization');
ok71(s71expr("( `event_type` = 'Receipt' AND `quantity` > 0 )")===s71expr("event_type='Receipt' and quantity>0"),'constraint formatting normalization');
ok71(s71expr("event_type='Receipt'")!==s71expr("event_type='receipt'"),'literal case retained');
ok71(s71expr("a AND (b OR c)")!==s71expr("a AND b OR c"),'constraint precedence retained');
ok71(s71args([])['mode']==='review','read-only default');
ok71(s71args(['--database','test','--apply','--maintenance-confirmed'])['mode']==='apply','explicit apply parse');
bad71(fn()=>s71args(['--apply','--verify']),'multiple modes refused');
bad71(fn()=>s71args(['--database','--apply']),'missing database refused');
bad71(fn()=>s71args(['--database','a','--database','b']),'duplicate database refused');
bad71(fn()=>s71args(['--bad']),'unknown flag refused');
ok71(s71args(['--bootstrap-empty','--database','fresh'])['mode']==='bootstrap-empty','empty bootstrap explicit');
$sql=implode("\n",s71ddl());ok71(count(s71ddl())===3&&!preg_match('/\b(?:DROP|DELETE|UPDATE|INSERT|TRUNCATE)\b/i',$sql),'upstream delta has three DDL steps and no destructive DML');
ok71(str_contains($sql,"ENUM('Completed','Pending','In-Transit','Cancelled','Rejected')"),'existing transfer enum order retained');
ok71(str_contains($sql,"ENUM('RTGS','ChequeSLIPS') NULL DEFAULT NULL"),'historical method enum preserved');
foreach($r['workflow'] as $name=>$e){ok71(str_starts_with($e['ddl'],'CREATE TABLE '.$name.' (')&&count($e['checks'])>=2&&count($e['fk'])>=3&&isset($e['keys']['PRIMARY']),"workflow DDL and constraints: $name");}
ok71(count($r['triggers'])===39&&count(array_diff(array_keys($r['triggers']),$r['retired_triggers']))===35,'retained trigger definitions supplied');
$parsed=0;foreach($r['workflow'] as $w)foreach($w['checks'] as $c){s71checkExpr($c);$parsed++;}
ok71($parsed===12,'all twelve workflow CHECK definitions parse');
ok71(s71checkExpr("(a=1 AND b=2) OR (c=3 AND d=4)")===s71checkExpr("a=1 and b=2 or c=3 and d=4"),'CHECK redundant grouping normalized');
ok71(s71checkExpr("a=1 AND (b=2 OR c=3)")!==s71checkExpr("a=1 AND b=2 OR c=3"),'CHECK semantic grouping retained');
ok71(s71checkExpr("x NOT IN ('a','b')")===s71checkExpr("NOT (x IN ('a','b'))"),'CHECK equivalent negated membership');
ok71(s71checkExpr("x='A'")!==s71checkExpr("x='a'"),'CHECK literal case retained');
bad71(fn()=>s71checkExpr('a=1 + 2'),'unreviewed CHECK syntax refused');
echo "$n Stage 7.1 schema-planner checks passed. No MariaDB accessed.\n";
