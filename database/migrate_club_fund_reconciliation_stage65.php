<?php
// Additive, explicit migration only. Never invoke through the web or migration runner.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require_once __DIR__ . '/../app/core/config.php';
try {
    $expected = $argv[1] ?? '';
    if (!in_array($expected, ['youthnexus_stage52_test','youthnexus'], true) || DB_NAME !== $expected || ($argv[2] ?? '') !== '--install-club-fund-evidence') {
        throw new RuntimeException('Explicit database name and --install-club-fund-evidence required; configured database must match.');
    }
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== $expected) throw new RuntimeException('Unexpected database.');
    $rows=$pdo->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")->fetchAll(PDO::FETCH_ASSOC);
    $tables=[]; foreach ($rows as $row) $tables[strtolower($row['TABLE_NAME'])]=$row;
    if (isset($tables['clubfundreconciliation'])) throw new RuntimeException('Stage 6.5 table already exists. Do not rerun this migration.');
    if (isset($tables['assetinspectionschedule']) || isset($tables['assetinspectionscheduleevent'])) throw new RuntimeException('Stage 6.1 retirement must already be complete.');
    foreach (['fundallocation','divisionreceiptissue','user','ledger','ledgerentry','bankaccount','auditlog'] as $name) {
        if (!isset($tables[$name]) || strcasecmp($tables[$name]['ENGINE']??'','InnoDB')!==0) throw new RuntimeException('Expected InnoDB table missing: '.$name);
    }
    $q=static fn($name)=>'`'.str_replace('`','``',$tables[$name]['TABLE_NAME']).'`';
    $fund=$q('fundallocation'); $issue=$q('divisionreceiptissue'); $user=$q('user');
    $pdo->exec("CREATE TABLE clubfundreconciliation (
        event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        allocation_id INT NOT NULL,
        issue_id INT NULL,
        related_event_id BIGINT UNSIGNED NULL,
        event_type ENUM('Payment','Supplement','Correction','Observation','Response','Accept','Reject','Receipt') NOT NULL,
        amount DECIMAL(15,2) NULL,
        bank_reference VARCHAR(150) NULL,
        reference_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
        bank_date DATE NULL,
        reason_code VARCHAR(40) NULL,
        notes VARCHAR(500) NULL,
        evidence_mime VARCHAR(40) NULL,
        evidence_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
        evidence_size INT UNSIGNED NULL,
        evidence_data MEDIUMBLOB NULL,
        actor_user_id INT NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY(event_id),
        UNIQUE KEY uq_cfr_reference(reference_key),
        KEY ix_cfr_allocation(allocation_id,event_id),
        KEY ix_cfr_issue(issue_id,event_id),
        CONSTRAINT fk_cfr_allocation FOREIGN KEY(allocation_id) REFERENCES $fund(allocation_id),
        CONSTRAINT fk_cfr_issue FOREIGN KEY(issue_id) REFERENCES $issue(issue_id),
        CONSTRAINT fk_cfr_related FOREIGN KEY(related_event_id) REFERENCES clubfundreconciliation(event_id),
        CONSTRAINT fk_cfr_actor FOREIGN KEY(actor_user_id) REFERENCES $user(user_id),
        CONSTRAINT ck_cfr_amount CHECK(amount IS NULL OR amount >= 0),
        CONSTRAINT ck_cfr_evidence CHECK((evidence_data IS NULL AND evidence_mime IS NULL AND evidence_hash IS NULL AND evidence_size IS NULL) OR (evidence_data IS NOT NULL AND evidence_mime IS NOT NULL AND evidence_size IS NOT NULL AND evidence_mime IN ('application/pdf','image/jpeg','image/png') AND evidence_hash IS NOT NULL AND evidence_size BETWEEN 1 AND 5242880 AND OCTET_LENGTH(evidence_data)=evidence_size))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "Stage 6.5 evidence table created in $expected. Existing records unchanged.\n";
} catch (Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1); }
