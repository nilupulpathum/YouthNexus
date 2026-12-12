<?php
// Explicit, test-only, additive DDL. Never invoke through the generic migration runner.
if (PHP_SAPI!=='cli') { http_response_code(403); exit(1); }
require_once __DIR__.'/../app/core/config.php';
try {
    $expected='youthnexus_stage52_test';
    if (strcasecmp(str_replace('\\','/',realpath(dirname(__DIR__))), 'C:/xampp/htdocs/YouthNexus_test')!==0) throw new RuntimeException('Migration requires the exact Windows testing application path.');
    if (($argv[1]??'')!==$expected || DB_NAME!==$expected || ($argv[2]??'')!=='--install-club-fund-cancellation' || MAIL_USER!=='' || MAIL_PASS!=='') throw new RuntimeException('Requires configured testing database, explicit database name, install flag and disabled SMTP credentials.');
    $pdo=new PDO('mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset='.DB_CHARSET,DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    if ($pdo->query('SELECT DATABASE()')->fetchColumn()!==$expected) throw new RuntimeException('Wrong database.');
    $tables=[]; foreach ($pdo->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'")->fetchAll(PDO::FETCH_ASSOC) as $r) $tables[strtolower($r['TABLE_NAME'])]=$r;
    if (isset($tables['clubfundcancellationevent'])) throw new RuntimeException('Stage 6.7 table already exists; do not rerun.');
    if (count($tables)!==62 || (int)$pdo->query('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()')->fetchColumn()!==35 || isset($tables['assetinspectionschedule']) || isset($tables['assetinspectionscheduleevent'])) throw new RuntimeException('Unexpected Stage 6.6b schema; stop.');
    foreach (['fundallocation','ledger','ledgerentry','bankaccount','voidrequest','user','club','division','auditlog','notification','clubfundreconciliation','divisionreceiptissue','clubassetreceiptevent','clubassetcancellationevent'] as $name) if (!isset($tables[$name]) || strcasecmp($tables[$name]['ENGINE'],'InnoDB')!==0) throw new RuntimeException('Missing expected InnoDB table: '.$name);
    $q=static fn($n)=>'`'.str_replace('`','``',$tables[$n]['TABLE_NAME']).'`';
    $fund=$q('fundallocation'); $user=$q('user'); $entry=$q('ledgerentry');
    $pdo->exec("CREATE TABLE clubfundcancellationevent (
      event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      allocation_id INT NOT NULL, actor_user_id INT NOT NULL,
      actor_role ENUM('DivisionalTreasurer','ClubTreasurer','DivisionalCoordinator') NOT NULL,
      action ENUM('Request','Confirm','Approve','Reject','Withdraw','Execute') NOT NULL,
      reconciliation_version BIGINT UNSIGNED NOT NULL, related_event_id BIGINT UNSIGNED NULL, first_marker INT NULL,
      settlement_mode ENUM('NoDebit','Returned') NULL, returned_amount DECIMAL(15,2) NULL, bank_reference VARCHAR(150) NULL, bank_date DATE NULL,
      settlement_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
      notes VARCHAR(500) NOT NULL, evidence_mime VARCHAR(40) NULL, evidence_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL, evidence_size INT UNSIGNED NULL, evidence_data MEDIUMBLOB NULL,
      reversal_entry_id INT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY(event_id), KEY ix_cfce_allocation(allocation_id,event_id),
      UNIQUE KEY uq_cfce_first(first_marker), UNIQUE KEY uq_cfce_chain(related_event_id), UNIQUE KEY uq_cfce_settlement(settlement_key), UNIQUE KEY uq_cfce_reversal(reversal_entry_id),
      CONSTRAINT fk_cfce_allocation FOREIGN KEY(allocation_id) REFERENCES $fund(allocation_id),
      CONSTRAINT fk_cfce_user FOREIGN KEY(actor_user_id) REFERENCES $user(user_id),
      CONSTRAINT fk_cfce_recon FOREIGN KEY(reconciliation_version) REFERENCES clubfundreconciliation(event_id),
      CONSTRAINT fk_cfce_chain FOREIGN KEY(related_event_id) REFERENCES clubfundcancellationevent(event_id),
      CONSTRAINT fk_cfce_entry FOREIGN KEY(reversal_entry_id) REFERENCES $entry(entry_id),
      CONSTRAINT ck_cfce_chain CHECK((related_event_id IS NULL AND first_marker IS NOT NULL AND first_marker=allocation_id AND action='Request') OR (related_event_id IS NOT NULL AND first_marker IS NULL)),
      CONSTRAINT ck_cfce_execute CHECK((action='Execute' AND reversal_entry_id IS NOT NULL AND settlement_key IS NOT NULL) OR (action<>'Execute' AND reversal_entry_id IS NULL AND settlement_key IS NULL)),
      CONSTRAINT ck_cfce_settlement CHECK((action IN ('Request','Execute') AND settlement_mode IS NOT NULL AND returned_amount IS NOT NULL AND bank_reference IS NOT NULL AND bank_date IS NOT NULL AND ((settlement_mode='NoDebit' AND returned_amount=0) OR (settlement_mode='Returned' AND returned_amount>0))) OR (action NOT IN ('Request','Execute') AND settlement_mode IS NULL AND returned_amount IS NULL AND bank_reference IS NULL AND bank_date IS NULL)),
      CONSTRAINT ck_cfce_proof CHECK((action IN ('Request','Confirm','Execute') AND evidence_mime IS NOT NULL AND evidence_mime IN ('application/pdf','image/jpeg','image/png') AND evidence_hash IS NOT NULL AND evidence_size IS NOT NULL AND evidence_size BETWEEN 1 AND 5242880 AND evidence_data IS NOT NULL AND OCTET_LENGTH(evidence_data)=evidence_size) OR (action IN ('Approve','Reject','Withdraw') AND evidence_mime IS NULL AND evidence_hash IS NULL AND evidence_size IS NULL AND evidence_data IS NULL))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "Stage 6.7 cancellation table created in $expected. Existing records not changed.\n";
} catch(Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1); }
