<?php

/**
 * Seed the clean zone-1 (Western Zone) demo dataset for the zonal tier.
 *
 * Idempotent: every block checks for its marker row first, so re-running is
 * a no-op for anything already seeded. All seeded rows carry the
 * [DEMO-ZONAL] marker (or the DEMO-ZONAL- reference) so they stay
 * recognisable in the demo database.
 *
 * Usage: c:\xampp\php\php.exe database\seed_zonal_demo.php
 *
 * Requires: migrations run (database/run_migrations.php) and the three
 * zonal demo users assigned to zone 1 (database/fix_zonal_demo.php).
 */

require_once __DIR__ . '/../app/core/config.php';
require_once __DIR__ . '/../app/core/Database.php';
require_once __DIR__ . '/../app/core/Model.php';
require_once __DIR__ . '/../app/models/EventModel.php';
require_once __DIR__ . '/../app/models/ZoneReportModel.php';
require_once __DIR__ . '/../app/models/ZoneAuditModel.php';

$pdo = Database::getInstance()->getConnection();
$zonalId = 1;

$userInZone = static function (string $role) use ($pdo, $zonalId) {
    $id = (int) $pdo->query(
        "SELECT user_id FROM `User` WHERE role = '{$role}' AND zonal_id = {$zonalId} ORDER BY user_id LIMIT 1"
    )->fetchColumn();
    return $id;
};
$secretaryId = $userInZone('ZonalSecretary');
$coordinatorId = $userInZone('ZonalCoordinator');
$treasurerId = $userInZone('ZonalTreasurer');
if ($secretaryId < 1 || $coordinatorId < 1 || $treasurerId < 1) {
    fwrite(STDERR, "Zonal demo users for zone {$zonalId} are missing. Run database/fix_zonal_demo.php first.\n");
    exit(1);
}
$nyscAdminId = (int) $pdo->query(
    "SELECT user_id FROM `User` WHERE role = 'NYSCAdministrator' AND status = 'Active' ORDER BY user_id LIMIT 1"
)->fetchColumn();
$authorizerId = $nyscAdminId > 0 ? $nyscAdminId : $treasurerId;
echo "=== Zonal demo seed (zone {$zonalId}) ===\n";

// --- Clubs: one per division so the health monitor has zone coverage ---
$clubs = [
    ['Colombo Youth Development Club', 1, 'CLB-COL-2026-002', 32],
    ['Kalutara Youth Development Club', 3, 'CLB-KAL-2026-003', 27],
];
foreach ($clubs as [$name, $divisionId, $code, $members]) {
    $exists = (int) $pdo->query("SELECT COUNT(*) FROM Club WHERE club_code = '{$code}'")->fetchColumn();
    if ($exists > 0) {
        echo "club {$code}: present\n";
        continue;
    }
    $pdo->prepare(
        "INSERT INTO Club (club_name, description, division_id, registration_date, status, no_of_members, club_code)
         VALUES (?, ?, ?, CURDATE(), 'Active', ?, ?)"
    )->execute([$name, "[DEMO-ZONAL] Demo club for the zonal presentation.", $divisionId, $members, $code]);
    echo "club {$code}: seeded (#" . $pdo->lastInsertId() . ")\n";
}

// --- Funds: one Completed NYSC -> zone tranche with paired zone entry ---
$reference = 'DEMO-ZONAL-TRF-001';
$exists = (int) $pdo->query("SELECT COUNT(*) FROM FundAllocation WHERE reference_no = '{$reference}'")->fetchColumn();
if ($exists > 0) {
    echo "allocation {$reference}: present\n";
} else {
    $bankId = (int) $pdo->query(
        "SELECT bank_account_id FROM BankAccount WHERE owner_level = 'Zonal' AND owner_id = {$zonalId} AND status = 'Active' ORDER BY bank_account_id LIMIT 1"
    )->fetchColumn();
    $pdo->beginTransaction();
    try {
        $alloc = $pdo->prepare(
            "INSERT INTO FundAllocation (from_level, from_id, to_level, to_id, source_bank_account_id,
                amount, transfer_date, reference_no, disbursement_method, purpose_description, status, authorized_by, created_at)
             VALUES ('National', NULL, 'Zonal', ?, ?, 250000.00, CURDATE(), ?, 'RTGS', ?, 'Completed', ?, NOW())"
        );
        $alloc->execute([$zonalId, $bankId ?: null, $reference, '[DEMO-ZONAL] NYSC tranche for zone demo', $authorizerId]);
        $allocationId = (int) $pdo->lastInsertId();
        $entry = $pdo->prepare(
            "INSERT INTO LedgerEntry (ledger_id, amount, type, category, description, status, date, created_by, created_at, allocation_id)
             VALUES ((SELECT ledger_id FROM Ledger WHERE owner_type = 'Zone' AND owner_id = ?), 250000.00, 'Income', 'Allocation', ?, 'Approved', CURDATE(), ?, NOW(), ?)"
        );
        $entry->execute([$zonalId, "Allocation from NYSC ({$reference}) - [DEMO-ZONAL] NYSC tranche for zone demo", $authorizerId, $allocationId]);
        $pdo->prepare("UPDATE Ledger SET current_balance = current_balance + 250000.00 WHERE owner_type = 'Zone' AND owner_id = ?")
            ->execute([$zonalId]);
        $pdo->prepare("INSERT INTO AuditLog (actor_user_id, action_type, target_entity, target_id, details) VALUES (?, 'ALLOCATE_FUNDS', 'FundAllocation', ?, ?)")
            ->execute([$authorizerId, $allocationId, "Allocated 250000 to Western Zone ({$reference})"]);
        $pdo->commit();
        echo "allocation {$reference}: seeded (#{$allocationId})\n";
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// --- Events: one pending (coordinator queue) + one approved ---
$eventModel = new EventModel();
$seedEvent = static function (string $title, int $daysAhead, bool $approve) use ($pdo, $eventModel, $zonalId, $secretaryId, $coordinatorId) {
    $exists = (int) $pdo->query(
        "SELECT COUNT(*) FROM Event WHERE organizer_zonal_id = {$zonalId} AND title = " . $pdo->quote($title)
    )->fetchColumn();
    if ($exists > 0) {
        echo "event '{$title}': present\n";
        return;
    }
    $start = (new DateTimeImmutable("+{$daysAhead} days"))->setTime(10, 0);
    $id = $eventModel->createZonalEvent($zonalId, $secretaryId, [
        'title' => $title,
        'type' => 'Workshop',
        'location' => 'Western Zone Hall',
        'start' => $start->format('Y-m-d H:i:s'),
        'end' => $start->modify('+2 hours')->format('Y-m-d H:i:s'),
    ], null);
    if ($approve) {
        $eventModel->decideZonalEvent($zonalId, $id, $coordinatorId, 'approve', '[DEMO-ZONAL] Approved for the presentation calendar.');
    }
    echo "event '{$title}': seeded (#{$id}" . ($approve ? ', approved' : '') . ")\n";
};
$seedEvent('[DEMO-ZONAL] Western Zone Youth Leadership Forum', 30, false);
$seedEvent('[DEMO-ZONAL] Western Zone Sports Development Day', 14, true);

// --- Report: one Active zonal report generated by the secretary ---
$reportModel = new ZoneReportModel();
$existingReport = (int) $pdo->query(
    "SELECT COUNT(*) FROM Report WHERE scope_level = 'Zonal' AND scope_id = {$zonalId} AND generated_by = {$secretaryId} AND status = 'Active'"
)->fetchColumn();
if ($existingReport > 0) {
    echo "zonal report: present\n";
} else {
    $typeId = (int) $pdo->query(
        "SELECT report_type_id FROM ReportTypeCatalog WHERE type_name = 'Event Status Summary' LIMIT 1"
    )->fetchColumn();
    $reportId = $reportModel->createReport($zonalId, $secretaryId, 'ZonalSecretary', $typeId, '2026-01-01', '2026-06-30', 'OnScreen');
    echo "zonal report: seeded (#{$reportId})\n";
}

// --- Reconcile the demo division ledger opening balance ---
// The seed division ledger carries an opening balance with no entry behind
// it; add the matching Approved opening entry so balance == entry sum.
$demoDivisionId = (int) $pdo->query(
    "SELECT division_id FROM Division WHERE zonal_id = {$zonalId} ORDER BY division_id LIMIT 1"
)->fetchColumn();
$demoLedger = $pdo->query(
    "SELECT ledger_id, current_balance FROM Ledger WHERE owner_type = 'Division' AND owner_id = {$demoDivisionId} LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if ($demoLedger) {
    $entrySum = (float) $pdo->query(
        "SELECT COALESCE(SUM(CASE WHEN type='Income' THEN amount ELSE -amount END),0) FROM LedgerEntry WHERE ledger_id = {$demoLedger['ledger_id']} AND status = 'Approved'"
    )->fetchColumn();
    $diff = round((float) $demoLedger['current_balance'] - $entrySum, 2);
    if ($diff > 0) {
        $pdo->prepare(
            "INSERT INTO LedgerEntry (ledger_id, amount, type, category, description, status, date, created_by, created_at)
             VALUES (?, ?, 'Income', 'Opening Balance', ?, 'Approved', CURDATE(), ?, NOW())"
        )->execute([(int) $demoLedger['ledger_id'], $diff, '[DEMO-ZONAL] Opening balance (seed reconcile)', $treasurerId]);
        echo "division ledger opening reconcile: seeded (+{$diff})\n";
    } else {
        echo "division ledger opening reconcile: balanced\n";
    }
}

// --- Pending division void (treasurer demo queue) ---
$pendingVoid = (int) $pdo->query(
    "SELECT COUNT(*) FROM VoidRequest WHERE reason LIKE '%[DEMO-ZONAL]%' AND status = 'Pending'"
)->fetchColumn();
if ($pendingVoid > 0) {
    echo "pending demo void: present\n";
} else {
    $divisionId = (int) $pdo->query(
        "SELECT division_id FROM Division WHERE zonal_id = {$zonalId} ORDER BY division_id LIMIT 1"
    )->fetchColumn();
    $divLedger = $pdo->query(
        "SELECT ledger_id FROM Ledger WHERE owner_type = 'Division' AND owner_id = {$divisionId} LIMIT 1"
    )->fetchColumn();
    if (!$divLedger) {
        $pdo->prepare("INSERT INTO Ledger (owner_type, owner_level, owner_id, current_balance, status) VALUES ('Division', 'Divisional', ?, 0.00, 'Active')")
            ->execute([$divisionId]);
        $divLedger = (int) $pdo->lastInsertId();
    }
    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare(
            "INSERT INTO LedgerEntry (ledger_id, amount, type, category, description, status, date, created_by, created_at)
             VALUES (?, 15000.00, 'Income', 'Allocation', ?, 'Approved', CURDATE(), ?, NOW())"
        );
        $ins->execute([(int) $divLedger, '[DEMO-ZONAL] Allocation entry for void demo', $treasurerId]);
        $entryId = (int) $pdo->lastInsertId();
        $pdo->prepare("UPDATE Ledger SET current_balance = current_balance + 15000.00 WHERE ledger_id = ?")->execute([(int) $divLedger]);
        $pdo->prepare(
            "INSERT INTO VoidRequest (entry_id, requested_by, requested_to, scope_direction, reason, status, requested_at)
             VALUES (?, ?, ?, 'DivisionToZonal', ?, 'Pending', NOW())"
        )->execute([$entryId, $treasurerId, $treasurerId, '[DEMO-ZONAL] Duplicate allocation entry - demo void request']);
        $pdo->commit();
        echo "pending demo void: seeded (entry #{$entryId})\n";
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// --- Open audit flag (treasurer demo queue) ---
$flagExists = (int) $pdo->query("SELECT COUNT(*) FROM RedFlag WHERE reference = 'DEMO-ZONAL-001'")->fetchColumn();
if ($flagExists > 0) {
    echo "demo audit flag: present\n";
} else {
    $divisionId = (int) $pdo->query(
        "SELECT division_id FROM Division WHERE zonal_id = {$zonalId} ORDER BY division_id LIMIT 1"
    )->fetchColumn();
    $flagId = (new ZoneAuditModel())->raiseFlag(
        $zonalId, $treasurerId, $divisionId, 'MissingReceipt', 'DEMO-ZONAL-001', 15000.00,
        '[DEMO-ZONAL] Demo discrepancy: allocation receipt not attached to the division report.'
    );
    echo "demo audit flag: seeded (#{$flagId})\n";
}

echo "Done. Zone {$zonalId} demo dataset is seeded (idempotent).\n";
