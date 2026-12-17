<?php
/**
 * Migration: settle legacy National -> Zonal FundAllocation rows that are
 * stuck in 'Processing' although the money already moved (the legacy
 * one-phase dispatch credited the zone ledger immediately).
 *
 * Safe to re-run. Rows created by the two-phase createTransfer() carry exactly
 * ONE LedgerEntry (the national debit) and are intentionally left alone: the
 * zone must confirm them through POST /zonaltreasurer/confirmnationalreceipt/{id}.
 *
 * Usage: php database/migrate_national_receipt_two_phase.php
 */

require_once __DIR__ . '/../app/core/config.php';

try {
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    echo "Connected.\n";

    // Actor for the audit rows: the first active NYSC administrator.
    $actorId = (int) $pdo->query(
        "SELECT user_id FROM User WHERE role = 'NYSCAdministrator' AND status = 'Active'
         ORDER BY user_id LIMIT 1"
    )->fetchColumn();
    if (!$actorId) {
        echo "No active NYSCAdministrator found; skipping legacy settlement.\n";
        echo "=== National receipt two-phase migration complete (no changes) ===\n";
        exit(0);
    }

    // A row qualifies ONLY when both halves of the legacy double entry exist:
    // the national debit AND the zonal credit. Anything else is left alone.
    $rows = $pdo->query(
        "SELECT f.allocation_id, f.reference_no
         FROM FundAllocation f
         WHERE f.from_level = 'National' AND f.to_level = 'Zonal'
           AND f.status = 'Processing'
           AND EXISTS (SELECT 1 FROM LedgerEntry le JOIN Ledger l ON l.ledger_id = le.ledger_id
                       WHERE le.allocation_id = f.allocation_id AND le.type = 'Expense'
                         AND l.owner_level = 'National')
           AND EXISTS (SELECT 1 FROM LedgerEntry le JOIN Ledger l ON l.ledger_id = le.ledger_id
                       WHERE le.allocation_id = f.allocation_id AND le.type = 'Income'
                         AND l.owner_level = 'Zonal' AND l.owner_id = f.to_id)"
    )->fetchAll();
    echo 'Legacy national rows to settle: ' . count($rows) . "\n";

    $settle = $pdo->prepare(
        "UPDATE FundAllocation SET status = 'Completed'
         WHERE allocation_id = ? AND status = 'Processing'"
    );
    $audit = $pdo->prepare(
        "INSERT INTO AuditLog (actor_user_id, action_type, target_entity, target_id, details)
         VALUES (?, 'NationalFundLegacySettled', 'FundAllocation', ?, ?)"
    );

    foreach ($rows as $row) {
        $settle->execute([$row['allocation_id']]);
        if ($settle->rowCount() !== 1) {
            echo 'Skip (state changed): ' . $row['reference_no'] . "\n";
            continue;
        }
        $audit->execute([
            $actorId,
            $row['allocation_id'],
            'Legacy one-phase disbursement marked Completed during the two-phase'
            . ' migration; ledger entries already balanced.',
        ]);
        echo 'Settled: ' . $row['reference_no'] . "\n";
    }

    echo "=== National receipt two-phase migration complete ===\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
