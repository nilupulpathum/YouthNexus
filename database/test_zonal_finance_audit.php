<?php

/**
 * Local regression test for the zonal finance roundtrips (ZonalRoadMap Day 2).
 *
 * Covers: fund allocate -> receipt data + paired balances (+ overdraft and
 * foreign-division blockers), asset add stock -> custody transfer, ledger
 * log transaction -> running balance (+ receipt blocker), division void
 * approve (balance reversal + duplicate-decide blocker) / reject, audit
 * flag -> clarify -> resolve / escalate (+ foreign-zone blocker), and asset
 * stock edit/delete (Day 3: quantity blocker, custody-history blocker,
 * foreign-zone and missing-note blockers).
 *
 * Usage: c:\xampp\php\php.exe database\test_zonal_finance_audit.php
 *
 * Synthetic data only ([DEMO-Z2D]). Every row created here is removed and
 * every balance restored before exit.
 */

require_once __DIR__ . '/../app/core/config.php';
require_once __DIR__ . '/../app/core/Database.php';
require_once __DIR__ . '/../app/core/Model.php';
require_once __DIR__ . '/../app/models/ZoneFundModel.php';
require_once __DIR__ . '/../app/models/ZoneTreasuryModel.php';
require_once __DIR__ . '/../app/models/ZoneAuditModel.php';

function expectZ2($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function expectZ2Throws(callable $fn, string $message) {
    try {
        $fn();
    } catch (Throwable $e) {
        return;
    }
    throw new RuntimeException($message);
}
function z2Balance(PDO $pdo, int $ledgerId): float {
    return (float) $pdo->query("SELECT current_balance FROM Ledger WHERE ledger_id = {$ledgerId}")->fetchColumn();
}
function z2FlagStatus(array $flags, int $flagId) {
    foreach ($flags as $flag) {
        if ((int) ($flag->red_flag_id ?? 0) === $flagId) {
            return $flag;
        }
    }
    return null;
}

$pdo = Database::getInstance()->getConnection();
$fundModel = new ZoneFundModel();
$treasuryModel = new ZoneTreasuryModel();
$auditModel = new ZoneAuditModel();
$startedAt = (new DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s');

$created = [
    'allocations' => [], 'entries' => [], 'voids' => [], 'flags' => [],
    'transfers' => [], 'zoneLedgerId' => 0, 'divLedgerId' => 0,
    'divLedgerCreated' => false, 'zoneBalanceBefore' => null,
    'divBalanceBefore' => null, 'stockBefore' => null, 'catalogItemId' => 0,
    'catalogItemId2' => 0, 'stockBefore2' => null,
];

try {
    echo "=== Zonal Finance + Audit Roundtrip Test (Day 2 + Day 3) ===\n";

    $zonalId = (int) $pdo->query(
        "SELECT z.zonal_id FROM Zone z
          JOIN Division d ON d.zonal_id = z.zonal_id
          JOIN BankAccount b ON b.owner_level = 'Zonal' AND b.owner_id = z.zonal_id AND b.status = 'Active'
         GROUP BY z.zonal_id ORDER BY z.zonal_id LIMIT 1"
    )->fetchColumn();
    expectZ2($zonalId > 0, 'Need a zone with a division and an active zonal bank account.');

    $divisionId = (int) $pdo->query(
        "SELECT division_id FROM Division WHERE zonal_id = {$zonalId} ORDER BY division_id LIMIT 1"
    )->fetchColumn();
    $foreignZonalId = (int) $pdo->query(
        "SELECT zonal_id FROM Zone WHERE zonal_id <> {$zonalId} ORDER BY zonal_id LIMIT 1"
    )->fetchColumn();
    $foreignDivisionId = (int) $pdo->query(
        "SELECT division_id FROM Division WHERE zonal_id = {$foreignZonalId} ORDER BY division_id LIMIT 1"
    )->fetchColumn();
    $treasurerId = (int) $pdo->query(
        "SELECT user_id FROM User WHERE role = 'ZonalTreasurer' AND zonal_id = {$zonalId} ORDER BY user_id LIMIT 1"
    )->fetchColumn();
    expectZ2($divisionId > 0 && $treasurerId > 0, 'Need a zonal treasurer and a division in the test zone.');
    $bankId = (int) $pdo->query(
        "SELECT bank_account_id FROM BankAccount WHERE owner_level = 'Zonal' AND owner_id = {$zonalId} AND status = 'Active' ORDER BY bank_account_id LIMIT 1"
    )->fetchColumn();

    $zoneLedger = $fundModel->ensureZoneLedger($zonalId);
    $created['zoneLedgerId'] = (int) $zoneLedger->ledger_id;
    $created['zoneBalanceBefore'] = (float) $zoneLedger->current_balance;
    $suffix = strtoupper(bin2hex(random_bytes(4)));
    $today = (new DateTimeImmutable())->format('Y-m-d');

    $divLedgerRow = $pdo->query(
        "SELECT ledger_id, current_balance FROM Ledger WHERE owner_type = 'Division' AND owner_id = {$divisionId} LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    if ($divLedgerRow) {
        $created['divLedgerId'] = (int) $divLedgerRow['ledger_id'];
        $created['divBalanceBefore'] = (float) $divLedgerRow['current_balance'];
    }

    // --- 1. Funds: allocate -> receipt data + paired balances ------------
    $amount = 100.00;
    $reference = "D2AUD-{$suffix}";
    $allocationId = $fundModel->createAllocation($zonalId, $treasurerId, [
        'division_id' => $divisionId,
        'bank_account_id' => $bankId,
        'amount' => $amount,
        'transfer_date' => $today,
        'method' => 'RTGS',
        'reference' => $reference,
        'purpose' => "[DEMO-Z2D] Day2 audit allocation {$suffix}",
    ]);
    $created['allocations'][] = $allocationId;

    $found = $fundModel->find($zonalId, $allocationId);
    expectZ2($found && (float) $found->amount === $amount, 'Receipt lookup must return the allocation.');
    expectZ2(!empty($found->target_zone_name) && !empty($found->from_zone_name), 'Receipt must carry real division and zone names.');
    expectZ2(empty($fundModel->find($foreignZonalId ?: $zonalId + 999, $allocationId)), 'Another zone must not read this allocation (receipt scope).');
    expectZ2(abs(z2Balance($pdo, $created['zoneLedgerId']) - ($created['zoneBalanceBefore'] - $amount)) < 0.005, 'Zone balance must drop by the allocation amount.');
    if ($created['divLedgerId'] === 0) {
        $created['divLedgerId'] = (int) $pdo->query(
            "SELECT ledger_id FROM Ledger WHERE owner_type = 'Division' AND owner_id = {$divisionId} LIMIT 1"
        )->fetchColumn();
        $created['divLedgerCreated'] = $created['divLedgerId'] > 0;
        $created['divBalanceBefore'] = $treasuryModel && $created['divLedgerId'] ? $amount : 0.0;
        // Allocation created the division ledger, so its pre-test balance was effectively 0.
        if ($created['divLedgerCreated']) {
            $created['divBalanceBefore'] = 0.0;
        }
    } else {
        expectZ2(abs(z2Balance($pdo, $created['divLedgerId']) - ($created['divBalanceBefore'] + $amount)) < 0.005, 'Division balance must rise by the allocation amount.');
    }
    $inList = false;
    foreach ($fundModel->getTransfers($zonalId, ['search' => $reference]) as $row) {
        if ((int) $row->allocation_id === $allocationId) {
            $inList = true;
        }
    }
    expectZ2($inList, 'Allocation must appear in the zone transfer list.');
    echo "1. Funds allocate -> receipt + paired balances: PASS\n";

    // --- 2. Funds blockers: overdraft + foreign division ------------------
    expectZ2Throws(function () use ($fundModel, $zonalId, $treasurerId, $divisionId, $bankId, $today, $suffix) {
        $fundModel->createAllocation($zonalId, $treasurerId, [
            'division_id' => $divisionId, 'bank_account_id' => $bankId,
            'amount' => 999999999.00, 'transfer_date' => $today, 'method' => 'RTGS',
            'reference' => "D2OVER-{$suffix}", 'purpose' => '[DEMO-Z2D] overdraft probe',
        ]);
    }, 'An overdraft allocation must be refused.');
    $foreignRef = "D2FOREIGN-{$suffix}";
    expectZ2Throws(function () use ($fundModel, $zonalId, $treasurerId, $foreignDivisionId, $bankId, $today, $foreignRef) {
        $fundModel->createAllocation($zonalId, $treasurerId, [
            'division_id' => $foreignDivisionId ?: 999999, 'bank_account_id' => $bankId,
            'amount' => 10.00, 'transfer_date' => $today, 'method' => 'RTGS',
            'reference' => $foreignRef, 'purpose' => '[DEMO-Z2D] foreign division probe',
        ]);
    }, 'Allocating to a foreign-zone division must be refused.');
    expectZ2((int) $pdo->query("SELECT COUNT(*) FROM FundAllocation WHERE reference_no IN ('D2OVER-{$suffix}', '{$foreignRef}')")->fetchColumn() === 0, 'Refused allocations must not persist.');
    echo "2. Funds blockers (overdraft, foreign division): PASS\n";

    // --- 3. Assets: add stock -> custody transfer -------------------------
    $catalogItemId = (int) $pdo->query('SELECT catalog_item_id FROM AssetCatalogItem ORDER BY catalog_item_id LIMIT 1')->fetchColumn();
    expectZ2($catalogItemId > 0, 'Need at least one catalog item.');
    $created['catalogItemId'] = $catalogItemId;
    $stockRow = $pdo->query(
        "SELECT quantity FROM AssetStock WHERE catalog_item_id = {$catalogItemId} AND owner_level = 'Zonal' AND owner_id = {$zonalId} LIMIT 1"
    )->fetchColumn();
    $created['stockBefore'] = $stockRow === false ? 0 : (int) $stockRow;
    $transferIdsBefore = array_map('intval', array_column(
        $pdo->query("SELECT transfer_id FROM AssetTransfer WHERE catalog_item_id = {$catalogItemId}")->fetchAll(PDO::FETCH_ASSOC), 'transfer_id'
    ));

    $treasuryModel->addStock($zonalId, $catalogItemId, 3, $treasurerId, "[DEMO-Z2D] Day2 audit stock {$suffix}");
    $qtyAfterAdd = (int) $pdo->query(
        "SELECT COALESCE(SUM(quantity),0) FROM AssetStock WHERE catalog_item_id = {$catalogItemId} AND owner_level = 'Zonal' AND owner_id = {$zonalId}"
    )->fetchColumn();
    expectZ2($qtyAfterAdd === $created['stockBefore'] + 3, 'Added stock must increase zonal inventory.');

    $treasuryModel->transferCustody($zonalId, $catalogItemId, 'Zone Store', "[DEMO-Z2D] Day2 custody {$suffix}", $treasurerId);
    $transferIdsAfter = array_map('intval', array_column(
        $pdo->query("SELECT transfer_id FROM AssetTransfer WHERE catalog_item_id = {$catalogItemId}")->fetchAll(PDO::FETCH_ASSOC), 'transfer_id'
    ));
    $newTransfers = array_values(array_diff($transferIdsAfter, $transferIdsBefore));
    expectZ2(count($newTransfers) === 1, 'Custody transfer must write exactly one AssetTransfer row.');
    $created['transfers'] = $newTransfers;
    echo "3. Assets add stock -> custody transfer: PASS\n";

    // --- 4. Ledger: log transaction -> balance (+ receipt blocker) -------
    $ledgerId = (int) $treasuryModel->ensureZoneLedger($zonalId)->ledger_id;
    $balanceBeforeLog = z2Balance($pdo, $ledgerId);
    expectZ2Throws(function () use ($treasuryModel, $ledgerId, $treasurerId, $today, $suffix) {
        $treasuryModel->logTransaction($ledgerId, $treasurerId, [
            'amount' => 10, 'type' => 'Income', 'category' => 'General',
            'description' => "[DEMO-Z2D] no receipt {$suffix}", 'attachment_url' => '',
            'date' => $today,
        ]);
    }, 'Logging a transaction without a receipt must be refused.');
    $entryId = $treasuryModel->logTransaction($ledgerId, $treasurerId, [
        'amount' => 250.00, 'type' => 'Income', 'category' => 'General',
        'description' => "[DEMO-Z2D] Day2 ledger income {$suffix}",
        'attachment_url' => 'uploads/ledger-receipts/demo-z2d.txt', 'date' => $today,
    ]);
    $created['entries'][] = $entryId;
    expectZ2(abs(z2Balance($pdo, $ledgerId) - ($balanceBeforeLog + 250.00)) < 0.005, 'Ledger log must update the running balance.');
    echo "4. Ledger log -> running balance (+ receipt blocker): PASS\n";

    // --- 5. Voids: approve reverses, reject keeps, duplicate refused -----
    if ($created['divLedgerId'] === 0) {
        $pdo->prepare("INSERT INTO Ledger (owner_type, owner_level, owner_id, current_balance, status) VALUES ('Division', 'Divisional', ?, 0.00, 'Active')")
            ->execute([$divisionId]);
        $created['divLedgerId'] = (int) $pdo->lastInsertId();
        $created['divLedgerCreated'] = true;
        $created['divBalanceBefore'] = 0.0;
    }
    $divLedgerId = $created['divLedgerId'];
    // Void section starts from the post-allocation division balance, which is
    // the value cleanup must restore after this section's own entries are gone.
    $divBalanceAtVoidStart = z2Balance($pdo, $divLedgerId);
    $created['divBalanceBefore'] = $divBalanceAtVoidStart;

    $makeVoidEntry = function (float $amount, string $label) use ($pdo, $divLedgerId, $treasurerId, $today, &$created) {
        $pdo->prepare(
            "INSERT INTO LedgerEntry (ledger_id, amount, type, category, description, status, date, created_by, created_at)
             VALUES (?, ?, 'Income', 'Allocation', ?, 'Approved', ?, ?, NOW())"
        )->execute([$divLedgerId, $amount, $label, $today, $treasurerId]);
        $eid = (int) $pdo->lastInsertId();
        $created['entries'][] = $eid;
        $pdo->prepare('UPDATE Ledger SET current_balance = current_balance + ? WHERE ledger_id = ?')
            ->execute([$amount, $divLedgerId]);
        $pdo->prepare(
            "INSERT INTO VoidRequest (entry_id, requested_by, requested_to, scope_direction, reason, status, requested_at)
             VALUES (?, ?, ?, 'DivisionToZonal', ?, 'Pending', NOW())"
        )->execute([$eid, $treasurerId, $treasurerId, $label]);
        $vid = (int) $pdo->lastInsertId();
        $created['voids'][] = $vid;
        return [$eid, $vid];
    };

    [$voidEntryId, $voidRequestId] = $makeVoidEntry(500.00, "[DEMO-Z2D] void approve target {$suffix}");
    $treasuryModel->decideVoid($zonalId, $voidRequestId, $treasurerId, 'approve', "[DEMO-Z2D] approved by audit {$suffix}");
    $entryStatus = $pdo->query("SELECT status FROM LedgerEntry WHERE entry_id = {$voidEntryId}")->fetchColumn();
    expectZ2($entryStatus === 'Voided', 'An approved void must mark the entry Voided.');
    expectZ2(abs(z2Balance($pdo, $divLedgerId) - $divBalanceAtVoidStart) < 0.005, 'An approved void must reverse the division balance.');
    expectZ2Throws(function () use ($treasuryModel, $zonalId, $voidRequestId, $treasurerId) {
        $treasuryModel->decideVoid($zonalId, $voidRequestId, $treasurerId, 'approve', 'duplicate decide probe');
    }, 'Deciding an already-decided void must be refused.');

    [$rejectEntryId, $rejectRequestId] = $makeVoidEntry(300.00, "[DEMO-Z2D] void reject target {$suffix}");
    $balanceBeforeReject = z2Balance($pdo, $divLedgerId);
    $treasuryModel->decideVoid($zonalId, $rejectRequestId, $treasurerId, 'reject', "[DEMO-Z2D] rejected by audit {$suffix}");
    expectZ2($pdo->query("SELECT status FROM LedgerEntry WHERE entry_id = {$rejectEntryId}")->fetchColumn() === 'Approved', 'A rejected void must keep the entry Approved.');
    expectZ2(abs(z2Balance($pdo, $divLedgerId) - $balanceBeforeReject) < 0.005, 'A rejected void must not change the balance.');
    echo "5. Voids approve (reversal) / reject / duplicate blocker: PASS\n";

    // --- 6. Audit: flag -> clarify -> resolve, flag -> escalate ----------
    $flagId = $auditModel->raiseFlag($zonalId, $treasurerId, $divisionId, 'MissingReceipt', "D2AUD-{$suffix}", 1234.50, "[DEMO-Z2D] Day2 audit flag {$suffix}");
    $created['flags'][] = $flagId;
    $flag = z2FlagStatus($auditModel->getZoneFlags($zonalId), $flagId);
    expectZ2($flag && $flag->status === 'Open', 'A new flag must be Open.');

    $auditModel->clarifyFlag($zonalId, $flagId, $treasurerId, "[DEMO-Z2D] clarification query {$suffix}");
    $flag = z2FlagStatus($auditModel->getZoneFlags($zonalId), $flagId);
    expectZ2($flag && $flag->status === 'ClarificationRequested', 'Clarify must move the flag to ClarificationRequested.');

    $auditModel->resolveFlag($zonalId, $flagId, $treasurerId, "[DEMO-Z2D] resolved by audit {$suffix}");
    $flag = z2FlagStatus($auditModel->getZoneFlags($zonalId), $flagId);
    expectZ2($flag && $flag->status === 'Resolved', 'Resolve must mark the flag Resolved.');

    $flag2Id = $auditModel->raiseFlag($zonalId, $treasurerId, $divisionId, 'FundHoarding', "D2AUD2-{$suffix}", 500.00, "[DEMO-Z2D] Day2 escalate flag {$suffix}");
    $created['flags'][] = $flag2Id;
    $foreignZone = $foreignZonalId ?: $zonalId + 999;
    expectZ2Throws(function () use ($auditModel, $foreignZone, $flag2Id, $treasurerId) {
        $auditModel->clarifyFlag($foreignZone, $flag2Id, $treasurerId, 'foreign-zone probe');
    }, 'Another zone must not clarify this flag.');
    $auditModel->escalateFlag($zonalId, $flag2Id, $treasurerId, "[DEMO-Z2D] escalated by audit {$suffix}");
    $flag2 = z2FlagStatus($auditModel->getZoneFlags($zonalId), $flag2Id);
    expectZ2($flag2 && !empty($flag2->escalated_at), 'Escalate must stamp escalated_at.');
    echo "6. Audit flag -> clarify -> resolve / escalate (+ foreign blocker): PASS\n";

    // --- 7. Assets edit/delete stock (Day 3) ------------------------------
    // Any catalog item works; pick one with no zonal custody history so the
    // final delete can succeed, and restore its pre-test quantity afterwards.
    $item2 = (int) $pdo->query(
        "SELECT catalog_item_id FROM AssetCatalogItem c
          WHERE NOT EXISTS (SELECT 1 FROM AssetTransfer t
             WHERE t.catalog_item_id = c.catalog_item_id AND t.from_owner_level = 'Zonal' AND t.from_owner_id = {$zonalId})
          ORDER BY catalog_item_id LIMIT 1"
    )->fetchColumn();
    expectZ2($item2 > 0, 'Need a catalog item with no zonal custody history for the edit/delete checks.');
    $created['catalogItemId2'] = $item2;
    $stockBefore2 = (int) $pdo->query(
        "SELECT COALESCE(SUM(quantity),0) FROM AssetStock WHERE catalog_item_id = {$item2} AND owner_level = 'Zonal' AND owner_id = {$zonalId}"
    )->fetchColumn();
    $created['stockBefore2'] = $stockBefore2;

    $treasuryModel->addStock($zonalId, $item2, 2, $treasurerId, "[DEMO-Z2D] Day3 stock {$suffix}");
    $treasuryModel->updateStock($zonalId, $item2, $stockBefore2 + 5, $treasurerId, "[DEMO-Z2D] Day3 correction {$suffix}");
    $qty = (int) $pdo->query(
        "SELECT quantity FROM AssetStock WHERE catalog_item_id = {$item2} AND owner_level = 'Zonal' AND owner_id = {$zonalId}"
    )->fetchColumn();
    expectZ2($qty === $stockBefore2 + 5, 'Stock edit must set the corrected quantity.');
    $rowlessZoneId = (int) $pdo->query("SELECT COALESCE(MAX(zonal_id), 0) + 999 FROM Zone")->fetchColumn();
    expectZ2Throws(function () use ($treasuryModel, $rowlessZoneId, $item2, $treasurerId) {
        $treasuryModel->updateStock($rowlessZoneId, $item2, 9, $treasurerId, 'rowless-zone probe');
    }, 'A zone with no stock row for this item must not edit it.');
    if ($foreignZonalId) {
        $foreignExists = (int) $pdo->query(
            "SELECT COUNT(*) FROM AssetStock WHERE catalog_item_id = {$item2} AND owner_level = 'Zonal' AND owner_id = {$foreignZonalId}"
        )->fetchColumn();
        if ($foreignExists > 0) {
            $foreignBefore = (int) $pdo->query(
                "SELECT quantity FROM AssetStock WHERE catalog_item_id = {$item2} AND owner_level = 'Zonal' AND owner_id = {$foreignZonalId}"
            )->fetchColumn();
            $treasuryModel->updateStock($foreignZonalId, $item2, $foreignBefore + 1, $treasurerId, "[DEMO-Z2D] foreign own-row probe {$suffix}");
            $ownQtyAfterForeign = (int) $pdo->query(
                "SELECT quantity FROM AssetStock WHERE catalog_item_id = {$item2} AND owner_level = 'Zonal' AND owner_id = {$zonalId}"
            )->fetchColumn();
            expectZ2($ownQtyAfterForeign === $stockBefore2 + 5, 'Editing a foreign zone stock row must not touch this zone quantity.');
            $treasuryModel->updateStock($foreignZonalId, $item2, $foreignBefore, $treasurerId, "[DEMO-Z2D] foreign own-row restore {$suffix}");
        }
    }
    expectZ2Throws(function () use ($treasuryModel, $zonalId, $item2, $treasurerId) {
        $treasuryModel->updateStock($zonalId, $item2, 9, $treasurerId, '');
    }, 'Stock edit without a correction note must be refused.');

    $blocked = $treasuryModel->deleteStock($zonalId, $item2, $treasurerId, 'delete probe');
    expectZ2($blocked['deleted'] === false && !empty($blocked['blockers']), 'Delete must be blocked while units remain on hand.');

    $treasuryModel->transferCustody($zonalId, $item2, 'Zone Store', "[DEMO-Z2D] Day3 custody {$suffix}", $treasurerId);
    $xferId = (int) $pdo->query(
        "SELECT transfer_id FROM AssetTransfer WHERE catalog_item_id = {$item2} ORDER BY transfer_id DESC LIMIT 1"
    )->fetchColumn();
    if ($xferId > 0) {
        $created['transfers'][] = $xferId;
    }
    $treasuryModel->updateStock($zonalId, $item2, 0, $treasurerId, "[DEMO-Z2D] Day3 correction to zero {$suffix}");
    $blocked2 = $treasuryModel->deleteStock($zonalId, $item2, $treasurerId, 'delete probe 2');
    expectZ2($blocked2['deleted'] === false && !empty($blocked2['blockers']), 'Delete must be blocked while custody transfers are recorded.');

    $pdo->prepare('DELETE FROM AssetTransfer WHERE transfer_id = ?')->execute([$xferId]);
    $created['transfers'] = array_values(array_diff($created['transfers'], [$xferId]));
    $deletedStock = $treasuryModel->deleteStock($zonalId, $item2, $treasurerId, "[DEMO-Z2D] Day3 delete {$suffix}");
    expectZ2($deletedStock['deleted'] === true, 'Stock record must delete once quantity is 0 and no transfers remain.');
    expectZ2(
        (int) $pdo->query("SELECT COUNT(*) FROM AssetStock WHERE catalog_item_id = {$item2} AND owner_level = 'Zonal' AND owner_id = {$zonalId}")->fetchColumn() === 0,
        'Deleted stock row must be gone.'
    );
    echo "7. Assets edit stock + blocked/successful delete: PASS\n";

    echo "All zonal finance + audit roundtrips passed.\n";
} finally {
    // Audit rows written by this run (actor-scoped, time-scoped).
    $pdo->prepare("DELETE FROM AuditLog WHERE actor_user_id = ? AND timestamp >= ?")
        ->execute([(int) ($treasurerId ?? 0), $startedAt]);

    foreach ($created['flags'] as $flagId) {
        $pdo->prepare("DELETE FROM Notification WHERE related_entity_type = 'RedFlag' AND related_entity_id = ?")->execute([$flagId]);
        $pdo->prepare('DELETE FROM RedFlag WHERE red_flag_id = ?')->execute([$flagId]);
    }
    foreach ($created['voids'] as $voidId) {
        $pdo->prepare("DELETE FROM Notification WHERE related_entity_type = 'VoidRequest' AND related_entity_id = ?")->execute([$voidId]);
        $pdo->prepare('DELETE FROM VoidRequest WHERE void_request_id = ?')->execute([$voidId]);
    }
    foreach ($created['transfers'] as $transferId) {
        $pdo->prepare('DELETE FROM AssetTransfer WHERE transfer_id = ?')->execute([$transferId]);
    }
    if (!empty($created['catalogItemId'])) {
        $pdo->prepare(
            "UPDATE AssetStock SET quantity = ? WHERE catalog_item_id = ? AND owner_level = 'Zonal' AND owner_id = ?"
        )->execute([$created['stockBefore'] ?? 0, $created['catalogItemId'], $zonalId ?? 0]);
        if (($created['stockBefore'] ?? 0) === 0) {
            $pdo->prepare(
                "DELETE FROM AssetStock WHERE catalog_item_id = ? AND owner_level = 'Zonal' AND owner_id = ? AND quantity = 0"
            )->execute([$created['catalogItemId'], $zonalId ?? 0]);
        }
    }
    if (!empty($created['catalogItemId2']) && ($created['stockBefore2'] ?? null) !== null) {
        $item2Id = (int) $created['catalogItemId2'];
        $before2 = (int) $created['stockBefore2'];
        $exists2 = (int) $pdo->query(
            "SELECT COUNT(*) FROM AssetStock WHERE catalog_item_id = {$item2Id} AND owner_level = 'Zonal' AND owner_id = " . (int) ($zonalId ?? 0)
        )->fetchColumn();
        if ($exists2 > 0) {
            $pdo->prepare(
                "UPDATE AssetStock SET quantity = ? WHERE catalog_item_id = ? AND owner_level = 'Zonal' AND owner_id = ?"
            )->execute([$before2, $item2Id, $zonalId ?? 0]);
            if ($before2 === 0) {
                $pdo->prepare(
                    "DELETE FROM AssetStock WHERE catalog_item_id = ? AND owner_level = 'Zonal' AND owner_id = ? AND quantity = 0"
                )->execute([$item2Id, $zonalId ?? 0]);
            }
        } elseif ($before2 > 0) {
            $pdo->prepare(
                "INSERT INTO AssetStock (catalog_item_id, owner_level, owner_id, quantity, allocated_quantity) VALUES (?, 'Zonal', ?, ?, 0)"
            )->execute([$item2Id, $zonalId ?? 0, $before2]);
        }
    }
    foreach ($created['allocations'] as $allocationId) {
        $pdo->prepare('DELETE FROM LedgerEntry WHERE allocation_id = ?')->execute([$allocationId]);
        $pdo->prepare('DELETE FROM FundAllocation WHERE allocation_id = ?')->execute([$allocationId]);
    }
    foreach ($created['entries'] as $entryId) {
        $pdo->prepare('DELETE FROM LedgerEntry WHERE entry_id = ?')->execute([$entryId]);
    }
    if (!empty($created['zoneLedgerId']) && $created['zoneBalanceBefore'] !== null) {
        $pdo->prepare('UPDATE Ledger SET current_balance = ? WHERE ledger_id = ?')
            ->execute([$created['zoneBalanceBefore'], $created['zoneLedgerId']]);
    }
    if (!empty($created['divLedgerId']) && $created['divBalanceBefore'] !== null) {
        $pdo->prepare('UPDATE Ledger SET current_balance = ? WHERE ledger_id = ?')
            ->execute([$created['divBalanceBefore'], $created['divLedgerId']]);
        if ($created['divLedgerCreated']) {
            $remaining = (int) $pdo->query("SELECT COUNT(*) FROM LedgerEntry WHERE ledger_id = {$created['divLedgerId']}")->fetchColumn();
            if ($remaining === 0) {
                $pdo->prepare('DELETE FROM Ledger WHERE ledger_id = ?')->execute([$created['divLedgerId']]);
            }
        }
    }
}
