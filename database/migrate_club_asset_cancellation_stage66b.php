<?php
// Explicit, test-only, additive DDL. Never invoke through the generic migration runner.
if (PHP_SAPI!=='cli') { http_response_code(403); exit(1); }
require_once __DIR__.'/../app/core/config.php';
try {
    $expected='youthnexus_stage52_test';
    if (strcasecmp(str_replace('\\','/',realpath(dirname(__DIR__))), 'C:/xampp/htdocs/YouthNexus_test')!==0) throw new RuntimeException('Migration requires the exact Windows testing application path.');
    if (($argv[1]??'')!==$expected || DB_NAME!==$expected || ($argv[2]??'')!=='--install-club-asset-cancellation' || MAIL_USER!=='' || MAIL_PASS!=='') throw new RuntimeException('Requires configured testing database, explicit database name, install flag and disabled SMTP credentials.');
    $pdo=new PDO('mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset='.DB_CHARSET,DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    if ($pdo->query('SELECT DATABASE()')->fetchColumn()!==$expected) throw new RuntimeException('Wrong database.');
    $tables=[]; foreach ($pdo->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'")->fetchAll(PDO::FETCH_ASSOC) as $r) $tables[strtolower($r['TABLE_NAME'])]=$r;
    if (isset($tables['clubassetcancellationevent'])) throw new RuntimeException('Stage 6.6b table already exists; do not rerun.');
    if (count($tables)!==61 || (int)$pdo->query('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()')->fetchColumn()!==35 || isset($tables['assetinspectionschedule']) || isset($tables['assetinspectionscheduleevent'])) throw new RuntimeException('Unexpected Stage 6.6a schema; stop.');
    foreach (['assettransfer','assetrequest','assetstock','user','club','division','auditlog','notification','clubfundreconciliation','divisionassetreceipt','divisionreceiptissue','clubassetreceiptevent'] as $name) if (!isset($tables[$name]) || strcasecmp($tables[$name]['ENGINE'],'InnoDB')!==0) throw new RuntimeException('Missing expected InnoDB table: '.$name);
    $q=static fn($n)=>'`'.str_replace('`','``',$tables[$n]['TABLE_NAME']).'`';
    $transfer=$q('assettransfer'); $user=$q('user');
    $pdo->exec("CREATE TABLE clubassetcancellationevent (
      event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      transfer_id INT NOT NULL, actor_user_id INT NOT NULL,
      action ENUM('Request','Approve','Reject','Withdraw','Execute') NOT NULL,
      receipt_version BIGINT UNSIGNED NOT NULL, related_event_id BIGINT UNSIGNED NULL, first_marker INT NULL,
      notes VARCHAR(500) NOT NULL, evidence_mime VARCHAR(40) NULL,
      evidence_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
      evidence_size INT UNSIGNED NULL, evidence_data MEDIUMBLOB NULL,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY(event_id), KEY ix_cace_transfer(transfer_id,event_id),
      UNIQUE KEY uq_cace_first(first_marker), UNIQUE KEY uq_cace_chain(related_event_id),
      CONSTRAINT fk_cace_transfer FOREIGN KEY(transfer_id) REFERENCES $transfer(transfer_id),
      CONSTRAINT fk_cace_user FOREIGN KEY(actor_user_id) REFERENCES $user(user_id),
      CONSTRAINT fk_cace_receipt FOREIGN KEY(receipt_version) REFERENCES clubassetreceiptevent(event_id),
      CONSTRAINT fk_cace_chain FOREIGN KEY(related_event_id) REFERENCES clubassetcancellationevent(event_id),
      CONSTRAINT ck_cace_chain CHECK((related_event_id IS NULL AND first_marker IS NOT NULL AND first_marker=transfer_id AND action='Request') OR (related_event_id IS NOT NULL AND first_marker IS NULL)),
      CONSTRAINT ck_cace_proof CHECK((action IN ('Request','Execute') AND evidence_mime IS NOT NULL AND evidence_mime IN ('application/pdf','image/jpeg','image/png') AND evidence_hash IS NOT NULL AND evidence_size IS NOT NULL AND evidence_size BETWEEN 1 AND 5242880 AND evidence_data IS NOT NULL AND OCTET_LENGTH(evidence_data)=evidence_size) OR (action IN ('Approve','Reject','Withdraw') AND evidence_mime IS NULL AND evidence_hash IS NULL AND evidence_size IS NULL AND evidence_data IS NULL))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "Stage 6.6b cancellation table created in $expected. Existing rows not changed.\n";
} catch(Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1); }
