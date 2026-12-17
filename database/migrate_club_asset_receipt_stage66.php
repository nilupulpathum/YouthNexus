<?php
// Explicit, test-only, additive DDL. Never invoke through the generic migration runner.
if (PHP_SAPI!=='cli') { http_response_code(403); exit(1); }
require_once __DIR__.'/../app/core/config.php';
try {
    $expected='youthnexus_stage52_test';
    if (strcasecmp(str_replace('\\','/',realpath(dirname(__DIR__))), 'C:/xampp/htdocs/YouthNexus_test')!==0) throw new RuntimeException('Migration requires the exact Windows testing application path.');
    if (($argv[1]??'')!==$expected || DB_NAME!==$expected || ($argv[2]??'')!=='--install-club-asset-receipt' || MAIL_USER!=='' || MAIL_PASS!=='') throw new RuntimeException('Requires configured testing database, explicit database name, install flag and disabled SMTP credentials.');
    $pdo=new PDO('mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset='.DB_CHARSET,DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    if ($pdo->query('SELECT DATABASE()')->fetchColumn()!==$expected) throw new RuntimeException('Wrong database.');
    $tables=[]; foreach ($pdo->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'")->fetchAll(PDO::FETCH_ASSOC) as $r) $tables[strtolower($r['TABLE_NAME'])]=$r;
    if (isset($tables['clubassetreceiptevent'])) throw new RuntimeException('Stage 6.6 table already exists; do not rerun.');
    if (count($tables)!==60 || (int)$pdo->query('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()')->fetchColumn()!==35 || isset($tables['assetinspectionschedule']) || isset($tables['assetinspectionscheduleevent'])) throw new RuntimeException('Unexpected Stage 6.5a schema; stop.');
    foreach (['assettransfer','assetrequest','assetstock','user','club','division','auditlog','notification','clubfundreconciliation','divisionassetreceipt','divisionreceiptissue'] as $name) if (!isset($tables[$name]) || strcasecmp($tables[$name]['ENGINE'],'InnoDB')!==0) throw new RuntimeException('Missing expected InnoDB table: '.$name);
    $q=static fn($n)=>'`'.str_replace('`','``',$tables[$n]['TABLE_NAME']).'`';
    $transfer=$q('assettransfer'); $request=$q('assetrequest'); $user=$q('user');
    if ((int)$pdo->query("SELECT COUNT(*) FROM $transfer WHERE from_owner_level='Divisional' AND to_owner_level='Club' AND status IN ('Pending','In-Transit')")->fetchColumn()!==0) throw new RuntimeException('Unmanaged outgoing deliveries exist. Review before migration.');
    $pdo->exec("CREATE TABLE clubassetreceiptevent (
      event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      transfer_id INT NOT NULL, actor_user_id INT NOT NULL,
      event_type ENUM('Dispatch','Observation','Response','Accept','Reject','Receipt') NOT NULL,
      quantity INT NULL, previous_received INT NULL, related_event_id BIGINT UNSIGNED NULL,
      request_id INT NULL, dispatch_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL, dispatch_marker INT NULL,
      reason_code VARCHAR(40) NULL, verified_date DATE NOT NULL, notes VARCHAR(500) NOT NULL,
      evidence_mime VARCHAR(40) NOT NULL, evidence_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
      evidence_size INT UNSIGNED NOT NULL, evidence_data MEDIUMBLOB NOT NULL,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY(event_id), KEY ix_care_transfer(transfer_id,event_id),
      UNIQUE KEY uq_care_dispatch(dispatch_marker), UNIQUE KEY uq_care_token(dispatch_token), UNIQUE KEY uq_care_request(request_id),
      UNIQUE KEY uq_care_batch(transfer_id,previous_received), UNIQUE KEY uq_care_chain(related_event_id),
      CONSTRAINT fk_care_transfer FOREIGN KEY(transfer_id) REFERENCES $transfer(transfer_id),
      CONSTRAINT fk_care_user FOREIGN KEY(actor_user_id) REFERENCES $user(user_id),
      CONSTRAINT fk_care_request FOREIGN KEY(request_id) REFERENCES $request(asset_request_id),
      CONSTRAINT fk_care_related FOREIGN KEY(related_event_id) REFERENCES clubassetreceiptevent(event_id),
      CONSTRAINT ck_care_dispatch CHECK((event_type='Dispatch' AND dispatch_marker IS NOT NULL AND dispatch_marker=transfer_id AND dispatch_token IS NOT NULL AND related_event_id IS NULL) OR (event_type<>'Dispatch' AND dispatch_marker IS NULL AND dispatch_token IS NULL AND request_id IS NULL AND related_event_id IS NOT NULL)),
      CONSTRAINT ck_care_quantity CHECK((event_type IN ('Dispatch','Receipt','Accept') AND quantity IS NOT NULL AND quantity>0) OR (event_type IN ('Observation','Reject') AND quantity IS NOT NULL AND quantity>=0) OR (event_type='Response' AND quantity IS NULL)),
      CONSTRAINT ck_care_batch CHECK((event_type='Receipt' AND previous_received IS NOT NULL AND previous_received>=0) OR (event_type<>'Receipt' AND previous_received IS NULL)),
      CONSTRAINT ck_care_proof CHECK(evidence_mime IN ('application/pdf','image/jpeg','image/png') AND evidence_size BETWEEN 1 AND 5242880 AND OCTET_LENGTH(evidence_data)=evidence_size)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "Stage 6.6 event table created in $expected. Existing rows not changed.\n";
} catch (Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1); }
