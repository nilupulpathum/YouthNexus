<?php

/**
 * Local regression test for the zonal fund allocation dispatch (NYSC parity,
 * zonal scope). Covers: verified recipient resolution, mandatory receipt,
 * Processing status with sender-only debit (recipient income posts on
 * division confirmation, divisional tier), zone-scoped find/list/date
 * filters, and blockers (missing receipt, unverified recipient/source,
 * foreign division, overdraft).
 *
 * Usage: c:\xampp\php\php.exe database\test_zonal_fund_allocation.php
 *
 * Synthetic data only ([DEMO-Z2D]). Every row created here is removed and
 * every balance restored before exit.
 */

require_once __DIR__ . '/../app/core/config.php';
require_once __DIR__ . '/../app/core/Database.php';
require_once __DIR__ . '/../app/core/Model.php';
require_once __DIR__ . '/../app/models/ZoneFundModel.php';

function expectZFA($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function expectZFAThrows(callable $fn, string $message) {
    try {
        $fn();
    } catch (Throwable $e) {
        return;
    }
    throw new RuntimeException($message);
}
function zfaBalance(PDO $pdo, int $ledgerId): float {
    return (float) $pdo->query("SELECT current_balance FROM Ledger WHERE ledger_id = {$ledgerId}")->fetchColumn();
}

$pdo = Database::getInstance()->getConnection();
$model = new ZoneFundModel();
$startedAt = (new DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s');
$created = [
    'allocations' => [], 'accounts' => [], 'fundingEntry' => 0, 'fundedAmount' => 0.0,
    'tempDivision' => 0, 'treasurerId' => 0, 'zoneLedgerId' => 0,
];

try {
    echo "=== Zonal Fund Allocation Regression Test ===\n";

    $zonalId = (int) $pdo->query(
        "SELECT z.zonal_id FROM Zone z JOIN Division d ON d.zonal_id = z.zonal_id
          GROUP BY z.zonal_id ORDER BY z.zonal_id LIMIT 1"
    )->fetchColumn();
    expectZFA($zonalId > 0, 'Need a zone with a division.');

    $divisionId = (int) $pdo->query(
        "SELECT division_id FROM Division WHERE zonal_id = {$zonalId} ORDER BY division_id LIMIT 1"
    )->fetchColumn();
    $treasurerId = (int) $pdo->query(
        "SELECT user_id FROM User WHERE role = 'ZonalTreasurer' AND zonal_id = {$zonalId} ORDER BY user_id LIMIT 1"
    )->fetchColumn();
    expectZFA($divisionId > 0 && $treasurerId > 0, 'Need a zonal treasurer and a division in the test zone.');
    $created['treasurerId'] = $treasurerId;
    $foreignZonalId = (int) $pdo->query("SELECT COALESCE(MAX(zonal_id),0) + 999 FROM Zone")->fetchColumn();
    $suffix = strtoupper(bin2hex(random_bytes(4)));
    $today = (new DateTimeImmutable())->format('Y-m-d');
    $receiptUrl = '/uploads/ledger-receipts/' . str_repeat('a', 32) . '.png';

    // --- Setup: verified source + recipient accounts, funded zone ledger --
    $ensureAccount = function (string $level, int $owner, string $label, string $verification) use ($pdo, &$created) {
        $sel = $pdo->prepare("SELECT bank_account_id FROM BankAccount WHERE owner_level=? AND owner_id=? AND status='Active' AND verification_status=? ORDER BY bank_account_id LIMIT 1");
        $sel->execute([$level, $owner, $verification]);
        $id = $sel->fetchColumn();
        if ($id) {
            return (int) $id;
        }
        $pdo->prepare("INSERT INTO BankAccount (owner_level, owner_id, bank_name, branch_name, account_number, account_label, gateway_type, verification_status, status) VALUES (?,?,'Bank of Ceylon','Colombo Fort','8620-0012-3456-7890',?,'RTGS',?,'Active')")
            ->execute([$level, $owner, $label, $verification]);
        $id = (int) $pdo->lastInsertId();
        $created['accounts'][] = $id;
        return $id;
    };
    $sourceId = $ensureAccount('Zonal', $zonalId, '[DEMO-Z2D] Zone source', 'Verified');
    $recipientId = $ensureAccount('Divisional', $divisionId, '[DEMO-Z2D] Division recipient', 'Verified');

    $zoneLedger = $model->ensureZoneLedger($zonalId);
    $created['zoneLedgerId'] = (int) $zoneLedger->ledger_id;
    if ((float) $zoneLedger->current_balance < 100000) {
        $pdo->prepare("INSERT INTO LedgerEntry (ledger_id, amount, type, category, description, status, date, created_by, created_at) VALUES (?, 1000000.00, 'Income', 'Opening Balance', '[DEMO-Z2D] test funding', 'Approved', CURDATE(), ?, NOW())")
            ->execute([$created['zoneLedgerId'], $treasurerId]);
        $created['fundingEntry'] = (int) $pdo->lastInsertId();
        $created['fundedAmount'] = 1000000.00;
        $pdo->prepare("UPDATE Ledger SET current_balance = current_balance + 1000000.00 WHERE ledger_id = ?")->execute([$created['zoneLedgerId']]);
    }

    $divLedgerId = (int) $pdo->query(
        "SELECT COALESCE(ledger_id,0) FROM Ledger WHERE owner_type = 'Division' AND owner_id = {$divisionId} LIMIT 1"
    )->fetchColumn();
    $divBalanceBefore = $divLedgerId > 0 ? zfaBalance($pdo, $divLedgerId) : 0.0;

    // --- 1. Dispatch: Processing, recipient+receipt stored, sender debited -
    $ref = "D2ZFA-{$suffix}";
    $zoneBefore = zfaBalance($pdo, $created['zoneLedgerId']);
    $allocationId = $model->createAllocation($zonalId, $treasurerId, [
        'division_id' => $divisionId,
        'bank_account_id' => $sourceId,
        'amount' => '100.00',
        'transfer_date' => $today,
        'reference' => $ref,
        'purpose' => "[DEMO-Z2D] allocation dispatch {$suffix}",
        'receipt_url' => $receiptUrl,
    ]);
    $created['allocations'][] = $allocationId;

    $found = $model->find($zonalId, $allocationId);
    expectZFA($found && $found->status === 'Processing', 'A dispatched allocation must be Processing until division confirmation.');
    expectZFA((int) $found->recipient_bank_account_id === $recipientId, 'The verified recipient account must be stored server-side.');
    expectZFA($found->receipt_url === $receiptUrl, 'The receipt URL must be stored.');
    expectZFA(!empty($found->recipient_bank_name) && !empty($found->source_bank_name), 'Details must carry recipient and source bank names.');
    expectZFA(!empty($found->authorized_by_name), 'Details must carry the authorizing officer.');
    expectZFA(abs(zfaBalance($pdo, $created['zoneLedgerId']) - ($zoneBefore - 100.00)) < 0.005, 'Zone ledger must be debited on dispatch.');
    $divIncome = (int) $pdo->query(
        "SELECT COUNT(*) FROM LedgerEntry WHERE allocation_id = {$allocationId} AND type = 'Income'"
    )->fetchColumn();
    expectZFA($divIncome === 0, 'No recipient income entry may exist before division confirmation.');
    if ($divLedgerId > 0) {
        expectZFA(abs(zfaBalance($pdo, $divLedgerId) - $divBalanceBefore) < 0.005, 'Division balance must be unchanged until receipt confirmation.');
    }
    expectZFA(empty($model->find($foreignZonalId, $allocationId)), 'Another zone must not read this allocation.');
    echo "1. Dispatch -> Processing + recipient/receipt + sender debit: PASS\n";

    // --- 2. Scoped list + date filters -------------------------------------
    $inList = false;
    foreach ($model->getTransfers($zonalId, ['search' => $ref]) as $row) {
        if ((int) $row->allocation_id === $allocationId) $inList = true;
    }
    expectZFA($inList, 'Allocation must appear in the zone transfer list.');
    expectZFA(count($model->getTransfers($zonalId, ['search' => $ref, 'date_from' => $today, 'date_to' => $today])) > 0, 'Date range covering today must include the allocation.');
    $tomorrow = (new DateTimeImmutable('+1 day'))->format('Y-m-d');
    expectZFA(count($model->getTransfers($zonalId, ['search' => $ref, 'date_from' => $tomorrow])) === 0, 'Date range starting tomorrow must exclude the allocation.');
    expectZFA(count($model->getTransfers($foreignZonalId, ['search' => $ref])) === 0, 'Another zone list must not contain the allocation.');
    $resolved = $model->getVerifiedAccountForDivision($zonalId, $divisionId);
    expectZFA($resolved && (int) $resolved->bank_account_id === $recipientId, 'Verified recipient resolution must return the division account.');
    expectZFA(empty($model->getVerifiedAccountForDivision($foreignZonalId, $divisionId)), 'Recipient resolution must be zone-scoped.');
    expectZFA(isset($model->getDivisionRecipientAccounts($zonalId)[$divisionId]), 'Recipient preload map must include the division.');
    echo "2. Scoped list, date filters, recipient resolution: PASS\n";

    // --- 3. Blockers ---------------------------------------------------------
    expectZFAThrows(function () use ($model, $zonalId, $treasurerId, $divisionId, $sourceId, $today, $suffix) {
        $model->createAllocation($zonalId, $treasurerId, [
            'division_id' => $divisionId, 'bank_account_id' => $sourceId, 'amount' => '10.00',
            'transfer_date' => $today, 'reference' => "D2NORECEIPT-{$suffix}",
            'purpose' => '[DEMO-Z2D] missing receipt probe', 'receipt_url' => '',
        ]);
    }, 'Dispatch without a receipt must be refused.');

    $pdo->prepare("INSERT INTO Division (division_name, zonal_id) VALUES ('[DEMO-Z2D] NoAccount Division', ?)")
        ->execute([$zonalId]);
    $created['tempDivision'] = (int) $pdo->lastInsertId();
    expectZFAThrows(function () use ($model, $zonalId, $treasurerId, $sourceId, $today, $suffix, $receiptUrl, &$created) {
        $model->createAllocation($zonalId, $treasurerId, [
            'division_id' => $created['tempDivision'], 'bank_account_id' => $sourceId, 'amount' => '10.00',
            'transfer_date' => $today, 'reference' => "D2NOACCT-{$suffix}",
            'purpose' => '[DEMO-Z2D] unverified recipient probe', 'receipt_url' => $receiptUrl,
        ]);
    }, 'Dispatch to a division with no verified recipient account must be refused.');

    expectZFAThrows(function () use ($model, $zonalId, $treasurerId, $divisionId, $sourceId, $today, $suffix, $receiptUrl) {
        $model->createAllocation($zonalId, $treasurerId, [
            'division_id' => $divisionId, 'bank_account_id' => $sourceId, 'amount' => '999999999.00',
            'transfer_date' => $today, 'reference' => "D2OVER-{$suffix}",
            'purpose' => '[DEMO-Z2D] overdraft probe', 'receipt_url' => $receiptUrl,
        ]);
    }, 'An overdraft dispatch must be refused.');

    expectZFAThrows(function () use ($model, $zonalId, $treasurerId, $sourceId, $today, $suffix, $receiptUrl) {
        $model->createAllocation($zonalId, $treasurerId, [
            'division_id' => 999999, 'bank_account_id' => $sourceId, 'amount' => '10.00',
            'transfer_date' => $today, 'reference' => "D2FOREIGN-{$suffix}",
            'purpose' => '[DEMO-Z2D] foreign division probe', 'receipt_url' => $receiptUrl,
        ]);
    }, 'Dispatch to a foreign division must be refused.');

    // One zonal account per zone (unique key), so flip the source account's
    // verification status for this probe and restore it in finally.
    $created['flippedSourceId'] = $sourceId;
    $pdo->prepare("UPDATE BankAccount SET verification_status = 'Unverified' WHERE bank_account_id = ?")->execute([$sourceId]);
    expectZFAThrows(function () use ($model, $zonalId, $treasurerId, $divisionId, $sourceId, $today, $suffix, $receiptUrl) {
        $model->createAllocation($zonalId, $treasurerId, [
            'division_id' => $divisionId, 'bank_account_id' => $sourceId, 'amount' => '10.00',
            'transfer_date' => $today, 'reference' => "D2UNVER{$suffix}",
            'purpose' => '[DEMO-Z2D] unverified source probe', 'receipt_url' => $receiptUrl,
        ]);
    }, 'Dispatch from an unverified source account must be refused.');
    $pdo->prepare("UPDATE BankAccount SET verification_status = 'Verified' WHERE bank_account_id = ?")->execute([$sourceId]);
    $created['flippedSourceId'] = 0;

    $persisted = (int) $pdo->query(
        "SELECT COUNT(*) FROM FundAllocation WHERE reference_no LIKE 'D2NORECEIPT-%' OR reference_no LIKE 'D2NOACCT-%' OR reference_no LIKE 'D2OVER-%' OR reference_no LIKE 'D2FOREIGN-%' OR reference_no LIKE 'D2UNVER%'"
    )->fetchColumn();
    expectZFA($persisted === 0, 'Refused dispatches must not persist.');
    echo "3. Blockers (receipt, recipient, overdraft, foreign, unverified source): PASS\n";

    echo "All zonal fund allocation checks passed.\n";
} finally {
    $pdo->prepare("DELETE FROM AuditLog WHERE actor_user_id = ? AND timestamp >= ?")
        ->execute([(int) ($created['treasurerId'] ?? 0), $startedAt]);
    foreach ($created['allocations'] as $allocationId) {
        $row = $pdo->query("SELECT amount, from_id FROM FundAllocation WHERE allocation_id = {$allocationId}")->fetch(PDO::FETCH_ASSOC);
        if ($row && !empty($created['zoneLedgerId'])) {
            $pdo->prepare("UPDATE Ledger SET current_balance = current_balance + ? WHERE ledger_id = ?")
                ->execute([(float) $row['amount'], $created['zoneLedgerId']]);
        }
        $pdo->prepare("DELETE FROM LedgerEntry WHERE allocation_id = ?")->execute([$allocationId]);
        $pdo->prepare("DELETE FROM FundAllocation WHERE allocation_id = ?")->execute([$allocationId]);
    }
    if (!empty($created['fundingEntry'])) {
        $pdo->prepare("UPDATE Ledger SET current_balance = current_balance - ? WHERE ledger_id = ?")
            ->execute([$created['fundedAmount'], $created['zoneLedgerId']]);
        $pdo->prepare("DELETE FROM LedgerEntry WHERE entry_id = ?")->execute([$created['fundingEntry']]);
    }
    if (!empty($created['flippedSourceId'])) {
        $pdo->prepare("UPDATE BankAccount SET verification_status = 'Verified' WHERE bank_account_id = ?")->execute([$created['flippedSourceId']]);
    }
    foreach ($created['accounts'] as $accountId) {
        $pdo->prepare("DELETE FROM BankAccount WHERE bank_account_id = ?")->execute([$accountId]);
    }
    if (!empty($created['tempDivision'])) {
        $pdo->prepare("DELETE FROM Division WHERE division_id = ?")->execute([$created['tempDivision']]);
    }
}
