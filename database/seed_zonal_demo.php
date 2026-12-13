<?php

/**
 * Seed the zone-1 (Western Zone) demo dataset for the zonal tier on the
 * Stage 7.1 schema. Idempotent: every block checks its marker first.
 * All seeded rows carry the [DEMO-ZONAL] marker (or DEMO-ZONAL- reference).
 *
 * Requires the zonal demo users from database/fix_zonal_demo.php.
 * Usage: c:\xampp\php\php.exe database\seed_zonal_demo.php
 */

require_once __DIR__ . '/../app/core/config.php';
require_once __DIR__ . '/../app/core/Database.php';
require_once __DIR__ . '/../app/core/Model.php';
require_once __DIR__ . '/../app/models/EventModel.php';
require_once __DIR__ . '/../app/models/ZoneFundModel.php';
require_once __DIR__ . '/../app/models/ZoneTreasuryModel.php';
require_once __DIR__ . '/../app/models/ZoneAuditModel.php';
require_once __DIR__ . '/../app/models/ZoneReportModel.php';
require_once __DIR__ . '/../app/models/ZoneClubHealthModel.php';
require_once __DIR__ . '/../app/models/DivisionalReceiptModel.php';
require_once __DIR__ . '/../app/models/FundTransferModel.php';
require_once __DIR__ . '/../app/models/AnnouncementModel.php';

$pdo = Database::getInstance()->getConnection();
$zonalId = 1;
echo "=== Zonal demo seed v2 (zone {$zonalId}) ===\n";

$userByEmail = static function (string $email) use ($pdo) {
    $id = (int) $pdo->query("SELECT user_id FROM `User` WHERE email = " . $pdo->quote($email))->fetchColumn();
    return $id;
};
$ensureUser = static function (string $email, string $username, string $first, string $last, string $role, ?int $zone, ?int $division) use ($pdo, $userByEmail) {
    $id = $userByEmail($email);
    if ($id > 0) return $id;
    $pdo->prepare(
        "INSERT INTO `User` (username,email,password_hash,first_name,last_name,role,status,club_id,division_id,zonal_id,membership_status)
         VALUES (?,?,?,?,?,'{$role}','Active',NULL,?,?, 'Active')"
    )->execute([$username, $email, password_hash('YouthNexus@123', PASSWORD_DEFAULT), $first, $last, $division, $zone]);
    $id = (int) $pdo->lastInsertId();
    echo "user {$email}: seeded (#{$id})\n";
    return $id;
};
$ensureDivision = static function (string $name) use ($pdo, $zonalId) {
    $id = (int) $pdo->query(
        "SELECT division_id FROM Division WHERE zonal_id = {$zonalId} AND division_name = " . $pdo->quote($name)
    )->fetchColumn();
    if ($id === 0) {
        $pdo->prepare("INSERT INTO Division (division_name, zonal_id) VALUES (?, ?)")->execute([$name, $zonalId]);
        $id = (int) $pdo->lastInsertId();
        echo "division {$name}: seeded (#{$id})\n";
    }
    return $id;
};
$ledgerFor = static function (string $ownerType, string $ownerLevel, ?int $ownerId) use ($pdo) {
    $sel = $pdo->prepare("SELECT ledger_id FROM Ledger WHERE owner_type=? AND owner_level=? AND owner_id<=>? LIMIT 1");
    // Owner id 0 is used for the National ledger in the legacy seed shape.
    $sel->execute([$ownerType, $ownerLevel, $ownerId]);
    $id = $sel->fetchColumn();
    if ($id) return (int) $id;
    $pdo->prepare("INSERT INTO Ledger (owner_type, owner_level, owner_id, current_balance, status) VALUES (?,?,?,?, 'Active')")
        ->execute([$ownerType, $ownerLevel, $ownerId, 0]);
    return (int) $pdo->lastInsertId();
};
$receiptFile = static function (string $seed) {
    $name = md5($seed) . '.png';
    $path = dirname(__DIR__) . '/public/uploads/ledger-receipts/' . $name;
    if (!is_file($path)) {
        if (!is_dir(dirname($path))) mkdir(dirname($path), 0775, true);
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII='));
    }
    return '/uploads/ledger-receipts/' . $name;
};
$addEntry = static function (int $ledgerId, float $amount, string $type, string $category, string $desc, string $date, ?string $attachment, int $actor, ?int $allocationId = null) use ($pdo) {
    $exists = (int) $pdo->query(
        "SELECT COUNT(*) FROM LedgerEntry WHERE ledger_id = {$ledgerId} AND description = " . $pdo->quote($desc)
    )->fetchColumn();
    if ($exists > 0) return;
    $pdo->prepare(
        "INSERT INTO LedgerEntry (ledger_id, amount, type, category, description, attachment_url, status, reconciled, date, created_by, created_at, allocation_id)
         VALUES (?, ?, ?, ?, ?, ?, 'Approved', 0, ?, ?, NOW(), ?)"
    )->execute([$ledgerId, $amount, $type, $category, $desc, $attachment, $date, $actor, $allocationId]);
    $delta = $type === 'Income' ? $amount : -$amount;
    $pdo->prepare("UPDATE Ledger SET current_balance = current_balance + ? WHERE ledger_id = ?")->execute([$delta, $ledgerId]);
};

// --- Geography + people ----------------------------------------------------
$divColombo = $ensureDivision('Colombo Division');
$divGampaha = $ensureDivision('Gampaha Division');
$divKalutara = $ensureDivision('Kalutara Division');
$secretaryId = $ensureUser('zonalsec.western@youthnexus.com', 'zonalsec_western', 'Western', 'Secretary', 'ZonalSecretary', $zonalId, null);
$coordinatorId = $ensureUser('coord.kandy@youthnexus.com', 'kandy_coord', 'Regional', 'Coordinator', 'ZonalCoordinator', $zonalId, null);
$treasurerId = $ensureUser('treasurer.kandy@youthnexus.com', 'kandy_treasurer', 'M.', 'Perera', 'ZonalTreasurer', $zonalId, null);
$nyscId = $ensureUser('nysc.admin@youthnexus.com', 'nysc_admin', 'NYSC', 'Admin', 'NYSCAdministrator', null, null);
$divTreasGampaha = $ensureUser('divtreas.gampaha@youthnexus.com', 'divtreas_gampaha', 'Divisional', 'Treasurer', 'DivisionalTreasurer', $zonalId, $divGampaha);
$divTreasColombo = $ensureUser('colombo.divtreas@youthnexus.com', 'divtreas_colombo', 'Colombo', 'Treasurer', 'DivisionalTreasurer', $zonalId, $divColombo);
echo "people ready (sec={$secretaryId} coord={$coordinatorId} treas={$treasurerId} nysc={$nyscId})\n";

// --- Reference catalogs ------------------------------------------------------
$reportTypes = [
    ['Events', 'Event Approval Summary', 'Event approval requests and decisions within the selected period.', 1],
    ['Club Health', 'Club Health Summary', 'Latest calculated health score for each club in the selected period.', 1],
    ['Events', 'Event Status Summary', 'Divisional and club events grouped by their current status.', 2],
    ['Events', 'Event Attendance Rate', 'Recorded attendance and attendance rates for events in the division.', 3],
    ['Financial', 'Financial Summary', 'Income, expenses, net movement, and reconciliation by category.', 1],
    ['Financial', 'fund allocation report', 'Funds allocated from the division to clubs during the selected period.', 2],
    ['Financial', 'Void Request Activity', 'Club and divisional void requests and their decisions.', 3],
    ['Assets', 'Asset Transfer Report', 'Assets transferred from the division store to clubs.', 1],
];
foreach ($reportTypes as [$cat, $name, $desc, $ord]) {
    $exists = (int) $pdo->query("SELECT COUNT(*) FROM ReportTypeCatalog WHERE type_name = " . $pdo->quote($name))->fetchColumn();
    if ($exists === 0) {
        $pdo->prepare("INSERT INTO ReportTypeCatalog (category, type_name, description, sort_order) VALUES (?,?,?,?)")
            ->execute([$cat, $name, $desc, $ord]);
    }
}
echo "report catalog ready\n";

$catalogItems = [
    ['Sports & Recreation', 'Cricket Tournament Kit', 'SKU-SP-01', 'Grade A Match Grade', 'Kits', 30, 5],
    ['Sports & Recreation', 'Multi-Sport Volleyball Set', 'SKU-SP-02', 'Net, Posts & 10 Balls', 'Sets', 25, 5],
    ['Sports & Recreation', 'Football Training Equipment Set', 'SKU-SP-03', '10 Match Balls, Agility Ladders & Cones', 'Sets', 25, 4],
    ['Sports & Recreation', 'Table Tennis Full Set & Board', 'SKU-SP-04', 'Tournament Table, 4 Bats, 50 Balls & Net', 'Sets', 15, 2],
    ['Sports & Recreation', 'Athletics Track & Field Equipment Pack', 'SKU-SP-05', 'Stopwatches, Measuring Tapes, Relay Batons, Shot Put', 'Packs', 10, 2],
    ['Event & A/V Equipment', 'Professional PA Sound System', 'SKU-AV-01', '800W Active Dual', 'Units', 15, 2],
    ['Event & A/V Equipment', 'Heavy-duty Laser Projector', 'SKU-AV-02', '6500 ANSI Lumens', 'Units', 10, 1],
    ['Event & A/V Equipment', 'Digital Cordless Microphones (Pair)', 'SKU-AV-03', 'UHF Dual Channel', 'Pairs', 40, 6],
];
foreach ($catalogItems as [$cat, $item, $sku, $spec, $unit, $low, $req]) {
    $exists = (int) $pdo->query("SELECT COUNT(*) FROM AssetCatalogItem WHERE sku = " . $pdo->quote($sku))->fetchColumn();
    if ($exists === 0) {
        $pdo->prepare("INSERT INTO AssetCatalogItem (category, item_name, sku, specifications, unit, national_low_stock_threshold, zonal_required_threshold) VALUES (?,?,?,?,?,?,?)")
            ->execute([$cat, $item, $sku, $spec, $unit, $low, $req]);
    }
}
$catalogBySku = static function (string $sku) use ($pdo) {
    return (int) $pdo->query("SELECT catalog_item_id FROM AssetCatalogItem WHERE sku = " . $pdo->quote($sku))->fetchColumn();
};
echo "asset catalog ready\n";

// --- Clubs + activity (health scores, attendance rollups) --------------------
$clubRows = [
    ['Gampaha Youth Development Club', $divGampaha, 'CLB-GAM-2026-001', 45, '2026-01-15'],
    ['Colombo Youth Development Club', $divColombo, 'CLB-COL-2026-002', 32, '2026-02-01'],
    ['Kalutara Youth Development Club', $divKalutara, 'CLB-KAL-2026-003', 27, '2026-03-01'],
];
$clubByCode = [];
foreach ($clubRows as [$name, $div, $code, $members, $reg]) {
    $id = (int) $pdo->query("SELECT club_id FROM Club WHERE club_code = " . $pdo->quote($code))->fetchColumn();
    if ($id === 0) {
        $pdo->prepare("INSERT INTO Club (club_name, description, division_id, registration_date, status, no_of_members, club_code) VALUES (?,?,?,?,'Active',?,?)")
            ->execute([$name, '[DEMO-ZONAL] Demo club for the zonal presentation.', $div, $reg, $members, $code]);
        $id = (int) $pdo->lastInsertId();
        echo "club {$code}: seeded (#{$id})\n";
    }
    $clubByCode[$code] = $id;
}
$clubEvents = [
    // code, titles (past), attendance present/absent per event
    ['CLB-GAM-2026-001', ['Leadership Workshop', 'Sports Clinic', 'Environment Day', 'Career Guidance', 'Cultural Festival'], 6, 1],
    ['CLB-COL-2026-002', ['Youth Forum Colombo', 'First Aid Training', 'Sports Meet'], 5, 2],
    ['CLB-KAL-2026-003', ['Community Clean-Up Drive'], 4, 2],
];
// Demo club members per club (attendance needs distinct users per event).
$membersByClub = [];
foreach ($clubByCode as $code => $clubId) {
    $membersByClub[$code] = [];
    for ($i = 1; $i <= 8; $i++) {
        $email = 'demo.' . strtolower(str_replace('-', '', $code)) . ".m{$i}@youthnexus.com";
        $mid = $userByEmail($email);
        if ($mid === 0) {
            $pdo->prepare(
                "INSERT INTO `User` (username,email,password_hash,first_name,last_name,role,status,club_id,membership_status)
                 VALUES (?,?,?,?,?,'ClubMember','Active',?, 'Active')"
            )->execute(["demo_{$code}_m{$i}", $email, password_hash('YouthNexus@123', PASSWORD_DEFAULT), 'Demo', "Member {$code}-{$i}", $clubId]);
            $mid = (int) $pdo->lastInsertId();
        }
        $membersByClub[$code][] = $mid;
    }
}
echo "demo club members ready\n";
// Rebuild demo attendance from scratch each run (idempotent).
$pdo->exec("DELETE FROM Attendance WHERE event_id IN (SELECT event_id FROM Event WHERE title LIKE '[DEMO-ZONAL]%')");
foreach ($clubEvents as [$code, $titles, $present, $absent]) {
    $clubId = $clubByCode[$code];
    $clubLedger = $ledgerFor('Club', 'Club', $clubId);
    foreach ($titles as $i => $short) {
        $title = "[DEMO-ZONAL] {$short}";
        $exists = (int) $pdo->query("SELECT COUNT(*) FROM Event WHERE title = " . $pdo->quote($title))->fetchColumn();
        $daysAgo = 10 + $i * 9;
        $start = (new DateTimeImmutable("-{$daysAgo} days"))->setTime(10, 0);
        if ($exists === 0) {
            $pdo->prepare(
                "INSERT INTO Event (title, description, event_type, max_attendance, start_datetime, end_datetime, location, organizer_club_id, target_scope, status, created_by, approved_by, created_at)
                 VALUES (?,?, 'Workshop', 50, ?, ?, 'Community Hall', ?, 'AllInScope', 'Completed', ?, ?, ?)"
            )->execute([$title, '[DEMO-ZONAL] Completed club activity for health scoring.', $start->format('Y-m-d H:i:s'), $start->modify('+3 hours')->format('Y-m-d H:i:s'), $clubId, $secretaryId, $secretaryId, $start->format('Y-m-d H:i:s')]);
            $eventId = (int) $pdo->lastInsertId();
        } else {
            $eventId = (int) $pdo->query("SELECT event_id FROM Event WHERE title = " . $pdo->quote($title))->fetchColumn();
        }
        $pool = $membersByClub[$code];
        for ($a = 0; $a < $present; $a++) {
            $pdo->prepare("INSERT INTO Attendance (event_id, user_id, status, recorded_by) VALUES (?, ?, 'Present', ?)")
                ->execute([$eventId, $pool[$a % count($pool)], $secretaryId]);
        }
        for ($a = 0; $a < $absent; $a++) {
            $pdo->prepare("INSERT INTO Attendance (event_id, user_id, status, recorded_by) VALUES (?, ?, 'Absent', ?)")
                ->execute([$eventId, $pool[($present + $a) % count($pool)], $secretaryId]);
        }
    }
    // Club finance activity in the same window.
    $base = (new DateTimeImmutable('-45 days'))->format('Y-m-d');
    $addEntry($clubLedger, 85000, 'Income', 'Allocation', "[DEMO-ZONAL] Club grant income {$code}", $base, $receiptFile('club-income-' . $code), $secretaryId);
    $addEntry($clubLedger, 12000, 'Expense', 'General', "[DEMO-ZONAL] Club printing costs {$code}", (new DateTimeImmutable('-30 days'))->format('Y-m-d'), $receiptFile('club-expense-' . $code), $treasurerId);
    if ($code === 'CLB-GAM-2026-001') {
        $addEntry($clubLedger, 25000, 'Expense', 'General', "[DEMO-ZONAL] Club equipment purchase {$code}", (new DateTimeImmutable('-12 days'))->format('Y-m-d'), $receiptFile('club-equipment-' . $code), $treasurerId);
    }
}
echo "club activity ready\n";

// --- Funds: national ledger + accounts, NYSC tranche, zonal allocations -----
$ensureAccount = static function (string $level, ?int $owner, string $label, string $verification = 'Verified') use ($pdo) {
    $sel = $pdo->prepare("SELECT bank_account_id FROM BankAccount WHERE owner_level=? AND owner_id<=>? AND status='Active' AND verification_status=? ORDER BY bank_account_id LIMIT 1");
    $sel->execute([$level, $owner, $verification]);
    $id = $sel->fetchColumn();
    if ($id) return (int) $id;
    $pdo->prepare("INSERT INTO BankAccount (owner_level, owner_id, bank_name, branch_name, account_number, account_label, gateway_type, verification_status, status) VALUES (?,?,?,?,?,?,?,?,'Active')")
        ->execute([$level, $owner, 'Bank of Ceylon', 'Colombo Fort', '8620-0012-3456-7890', $label, 'RTGS', $verification]);
    return (int) $pdo->lastInsertId();
};
$natSourceId = $ensureAccount('National', null, 'NYSC Colombo Operational Fund');
$zonalSourceId = $ensureAccount('Zonal', $zonalId, 'Western Zone Operational Fund');
$recipientByDivision = [];
foreach ([$divColombo, $divGampaha, $divKalutara] as $div) {
    $recipientByDivision[$div] = $ensureAccount('Divisional', $div, '[DEMO-ZONAL] Divisional recipient');
}
$natLedgerId = $ledgerFor('Zone', 'National', 0);
$natBalance = (float) $pdo->query("SELECT current_balance FROM Ledger WHERE ledger_id = {$natLedgerId}")->fetchColumn();
if ($natBalance < 5000000) {
    $addEntry($natLedgerId, 50000000, 'Income', 'Opening Balance', '[DEMO-ZONAL] National opening balance', date('Y-m-d'), $receiptFile('national-opening'), $nyscId);
    echo "national ledger funded\n";
}
$zoneLedgerId = $ledgerFor('Zone', 'Zonal', $zonalId);

$nyscRef = 'DEMO-ZONAL-TRF-001';
if ((int) $pdo->query("SELECT COUNT(*) FROM FundAllocation WHERE reference_no = '{$nyscRef}'")->fetchColumn() === 0) {
    $newId = (new FundTransferModel())->createTransfer([
        'target_zonal_id' => $zonalId,
        'source_account_id' => $natSourceId,
        'recipient_account_id' => $zonalSourceId,
        'amount' => 2500000.00,
        'transfer_date' => date('Y-m-d'),
        'reference_no' => $nyscRef,
        'purpose_description' => '[DEMO-ZONAL] NYSC tranche for zone demo',
        'receipt_url' => $receiptFile('nysc-tranche'),
        'status' => 'Processing',
        'authorized_by' => $nyscId,
    ]);
    echo "NYSC tranche {$nyscRef}: seeded (#{$newId})\n";
} else {
    echo "NYSC tranche {$nyscRef}: present\n";
}

$fundModel = new ZoneFundModel();
$dispatch = static function (string $ref, int $division, float $amount, string $purpose) use ($pdo, $fundModel, $zonalId, $treasurerId, $zonalSourceId, $receiptFile) {
    $id = (int) $pdo->query("SELECT allocation_id FROM FundAllocation WHERE reference_no = " . $pdo->quote($ref))->fetchColumn();
    if ($id > 0) return $id;
    $id = $fundModel->createAllocation($zonalId, $treasurerId, [
        'division_id' => $division,
        'bank_account_id' => $zonalSourceId,
        'amount' => number_format($amount, 2, '.', ''),
        'transfer_date' => date('Y-m-d'),
        'reference' => $ref,
        'purpose' => $purpose,
        'receipt_url' => $receiptFile('zonal-dispatch-' . $ref),
    ]);
    echo "zonal dispatch {$ref}: seeded (#{$id})\n";
    return $id;
};
$completedAllocId = $dispatch('DEMO-ZONAL-TRF-002', $divGampaha, 750000, '[DEMO-ZONAL] Q4 divisional allocation');
$allocStatus = $pdo->query("SELECT status FROM FundAllocation WHERE allocation_id = {$completedAllocId}")->fetchColumn();
if ($allocStatus === 'Processing') {
    $ledgerFor('Division', 'Divisional', $divGampaha);
    (new DivisionalReceiptModel())->receiveFund($divGampaha, $completedAllocId, $divTreasGampaha, '750000.00', 'DEMO-BANK-REF-002');
    echo "zonal dispatch DEMO-ZONAL-TRF-002: confirmed receipt (Completed)\n";
}
$processingAllocId = $dispatch('DEMO-ZONAL-TRF-003', $divColombo, 500000, '[DEMO-ZONAL] Colombo allocation awaiting receipt');
if ((int) $pdo->query("SELECT COUNT(*) FROM DivisionReceiptIssue WHERE allocation_id = {$processingAllocId} AND status = 'Open'")->fetchColumn() === 0) {
    $pdo->prepare("INSERT INTO DivisionReceiptIssue (transfer_id, allocation_id, status, reason, opened_by, opened_at) VALUES (NULL, ?, 'Open', ?, ?, NOW())")
        ->execute([$processingAllocId, '[DEMO-ZONAL] Bank receipt shows a short credit - please verify with the bank.', $divTreasColombo]);
    echo "open receipt issue for DEMO-ZONAL-TRF-003: seeded\n";
}

// Division ledger activity so the zonal audit page shows division reports.
$divLedgerFor = static function (int $division) use ($ledgerFor) {
    return $ledgerFor('Division', 'Divisional', $division);
};
$addEntry($divLedgerFor($divColombo), 25000, 'Income', 'Opening Balance', '[DEMO-ZONAL] Colombo division opening', (new DateTimeImmutable('-40 days'))->format('Y-m-d'), $receiptFile('div-colombo-opening'), $divTreasColombo);
$addEntry($divLedgerFor($divColombo), 5000, 'Expense', 'General', '[DEMO-ZONAL] Colombo division office costs', (new DateTimeImmutable('-15 days'))->format('Y-m-d'), $receiptFile('div-colombo-expense'), $divTreasColombo);
$addEntry($divLedgerFor($divKalutara), 10000, 'Income', 'Opening Balance', '[DEMO-ZONAL] Kalutara division opening', (new DateTimeImmutable('-38 days'))->format('Y-m-d'), $receiptFile('div-kalutara-opening'), $treasurerId);
echo "funds ready\n";

// --- Zonal events -------------------------------------------------------------
$seedZonalEvent = static function (string $title, int $daysAhead, bool $approve) use ($pdo, $zonalId, $secretaryId, $coordinatorId) {
    $exists = (int) $pdo->query(
        "SELECT COUNT(*) FROM Event WHERE organizer_zonal_id = {$zonalId} AND title = " . $pdo->quote($title)
    )->fetchColumn();
    if ($exists > 0) return;
    $start = (new DateTimeImmutable("+{$daysAhead} days"))->setTime(10, 0);
    $id = (new EventModel())->createZonalEvent($zonalId, $secretaryId, [
        'title' => $title, 'type' => 'Workshop', 'location' => 'Western Zone Hall',
        'start' => $start->format('Y-m-d H:i:s'), 'end' => $start->modify('+2 hours')->format('Y-m-d H:i:s'),
    ], null);
    if ($approve) {
        (new EventModel())->decideZonalEvent($zonalId, $id, $coordinatorId, 'approve', '[DEMO-ZONAL] Approved for the presentation calendar.');
    }
    echo "zonal event seeded (#{$id})\n";
};
$seedZonalEvent('[DEMO-ZONAL] Western Zone Youth Leadership Forum', 30, false);
$seedZonalEvent('[DEMO-ZONAL] Western Zone Sports Development Day', 14, true);

// --- Zone ledger manual entries ----------------------------------------------
$zoneTreasury = new ZoneTreasuryModel();
$zoneLedger = $zoneTreasury->ensureZoneLedger($zonalId);
foreach ([
    [25000.00, 'Income', '[DEMO-ZONAL] Zone day event contributions'],
    [7500.00, 'Expense', '[DEMO-ZONAL] Zone office supplies'],
] as [$amt, $type, $desc]) {
    if ((int) $pdo->query("SELECT COUNT(*) FROM LedgerEntry WHERE description = " . $pdo->quote($desc))->fetchColumn() === 0) {
        $zoneTreasury->logTransaction((int) $zoneLedger->ledger_id, $treasurerId, [
            'amount' => $amt, 'type' => $type, 'category' => 'General', 'description' => $desc,
            'attachment_url' => $receiptFile('zone-ledger-' . $type), 'date' => date('Y-m-d'),
        ]);
        echo "zone ledger entry seeded ({$desc})\n";
    }
}

// --- Assets: stock, custody, incoming national dispatches ---------------------
$treasury = new ZoneTreasuryModel();
$stockSeeds = [
    ['SKU-SP-01', 12], ['SKU-SP-02', 8], ['SKU-AV-01', 3], ['SKU-AV-03', 20], ['SKU-SP-03', 15],
];
foreach ($stockSeeds as [$sku, $qty]) {
    $itemId = $catalogBySku($sku);
    $current = (int) $pdo->query(
        "SELECT COALESCE(SUM(quantity),0) FROM AssetStock WHERE catalog_item_id = {$itemId} AND owner_level = 'Zonal' AND owner_id = {$zonalId}"
    )->fetchColumn();
    if ($current === 0) {
        $treasury->addStock($zonalId, $itemId, $qty, $treasurerId, '[DEMO-ZONAL] Opening zonal stock');
        echo "stock {$sku}: seeded +{$qty}\n";
    }
}
$paItem = $catalogBySku('SKU-AV-01');
$hasCustody = (int) $pdo->query(
    "SELECT COUNT(*) FROM AssetTransfer t JOIN AuditLog a ON a.target_entity='AssetTransfer' AND a.target_id=t.transfer_id
      WHERE t.catalog_item_id = {$paItem} AND t.from_owner_level = 'Zonal' AND t.from_owner_id = {$zonalId} AND a.details LIKE '%[DEMO-ZONAL]%'"
)->fetchColumn();
if ($hasCustody === 0) {
    $treasury->transferCustody($zonalId, $paItem, 'Zone Store', '[DEMO-ZONAL] Custody for zone day events', $treasurerId);
    echo "custody transfer seeded\n";
}
$incomingPending = (int) $pdo->query(
    "SELECT COUNT(*) FROM AssetTransfer WHERE from_owner_level = 'National' AND to_owner_level = 'Zonal' AND to_owner_id = {$zonalId} AND status = 'Pending' AND notes LIKE '%[DEMO-ZONAL]%'"
)->fetchColumn();
if ($incomingPending === 0) {
    $itemId = $catalogBySku('SKU-SP-02');
    $pdo->prepare(
        "INSERT INTO AssetTransfer (catalog_item_id, from_owner_level, from_owner_id, to_owner_level, to_owner_id, quantity, transfer_date, transferred_by, status, notes)
         VALUES (?, 'National', NULL, 'Zonal', ?, 4, CURDATE(), ?, 'Pending', ?)"
    )->execute([$itemId, $zonalId, $nyscId, '[DEMO-ZONAL] National dispatch awaiting zonal acceptance']);
    echo "incoming national dispatch (pending): seeded\n";
}
$incomingDone = (int) $pdo->query(
    "SELECT COUNT(*) FROM AssetTransfer WHERE from_owner_level = 'National' AND to_owner_level = 'Zonal' AND to_owner_id = {$zonalId} AND status = 'Completed' AND notes LIKE '%[DEMO-ZONAL]%'"
)->fetchColumn();
if ($incomingDone === 0) {
    $itemId = $catalogBySku('SKU-SP-03');
    $pdo->prepare(
        "INSERT INTO AssetTransfer (catalog_item_id, from_owner_level, from_owner_id, to_owner_level, to_owner_id, quantity, transfer_date, transferred_by, status, notes, decided_by, decided_at, decision_note)
         VALUES (?, 'National', NULL, 'Zonal', ?, 6, CURDATE(), ?, 'Completed', ?, ?, NOW(), ?)"
    )->execute([$itemId, $zonalId, $nyscId, '[DEMO-ZONAL] National dispatch accepted into zonal stock', $treasurerId, '[DEMO-ZONAL] Accepted after physical count']);
    echo "incoming national dispatch (completed): seeded\n";
}

// --- Audit flags + pending void ------------------------------------------------
$auditModel = new ZoneAuditModel();
if ((int) $pdo->query("SELECT COUNT(*) FROM RedFlag WHERE reference = 'DEMO-ZONAL-001'")->fetchColumn() === 0) {
    $auditModel->raiseFlag($zonalId, $treasurerId, $divGampaha, 'MissingReceipt', 'DEMO-ZONAL-001', 15000.00, '[DEMO-ZONAL] Demo discrepancy: allocation receipt not attached to the division report.');
    echo "audit flag DEMO-ZONAL-001: seeded (Open)\n";
}
if ((int) $pdo->query("SELECT COUNT(*) FROM RedFlag WHERE reference = 'DEMO-ZONAL-002'")->fetchColumn() === 0) {
    $fid = $auditModel->raiseFlag($zonalId, $treasurerId, $divColombo, 'FundHoarding', 'DEMO-ZONAL-002', 8000.00, '[DEMO-ZONAL] Demo discrepancy: idle divisional balance.');
    $auditModel->clarifyFlag($zonalId, $fid, $treasurerId, '[DEMO-ZONAL] Please explain the idle balance with bank evidence.');
    $auditModel->resolveFlag($zonalId, $fid, $treasurerId, '[DEMO-ZONAL] Explained by confirmed programme commitments.');
    echo "audit flag DEMO-ZONAL-002: seeded (Resolved)\n";
}
if ((int) $pdo->query("SELECT COUNT(*) FROM VoidRequest WHERE reason LIKE '%[DEMO-ZONAL]%' AND status = 'Pending'")->fetchColumn() === 0) {
    $divLedgerId = $divLedgerFor($divGampaha);
    $entryDesc = '[DEMO-ZONAL] Allocation entry for void demo';
    $addEntry($divLedgerId, 15000, 'Income', 'Allocation', $entryDesc, date('Y-m-d'), $receiptFile('void-entry'), $divTreasGampaha);
    $entryId = (int) $pdo->query("SELECT entry_id FROM LedgerEntry WHERE ledger_id = {$divLedgerId} AND description = " . $pdo->quote($entryDesc))->fetchColumn();
    $pdo->prepare(
        "INSERT INTO VoidRequest (entry_id, requested_by, requested_to, scope_direction, reason, status, requested_at)
         VALUES (?, ?, ?, 'DivisionToZonal', ?, 'Pending', NOW())"
    )->execute([$entryId, $divTreasGampaha, $treasurerId, '[DEMO-ZONAL] Duplicate allocation entry - demo void request']);
    echo "pending demo void: seeded\n";
}

// --- Reports ---------------------------------------------------------------------
$reportModel = new ZoneReportModel();
$seedReport = static function (string $userRole, int $userId, string $typeName) use ($pdo, $reportModel, $zonalId) {
    $exists = (int) $pdo->query(
        "SELECT COUNT(*) FROM Report WHERE scope_level='Zonal' AND scope_id={$zonalId} AND generated_by={$userId} AND status='Active'"
    )->fetchColumn();
    if ($exists > 0) return;
    $typeId = (int) $pdo->query("SELECT report_type_id FROM ReportTypeCatalog WHERE type_name = " . $pdo->quote($typeName))->fetchColumn();
    if ($typeId === 0) return;
    $id = $reportModel->createReport($zonalId, $userId, $userRole, $typeId, '2026-01-01', '2026-06-30', 'OnScreen');
    echo "report ({$typeName}): seeded (#{$id})\n";
};
$seedReport('ZonalSecretary', $secretaryId, 'Event Status Summary');
$seedReport('ZonalTreasurer', $treasurerId, 'Financial Summary');

// --- Announcements ------------------------------------------------------------------
$announcementModel = new AnnouncementModel();
foreach ([
    ['[DEMO-ZONAL] Western Zone programme calendar announced', 'The Western Zone programme calendar for the coming quarter is now published. Divisions are requested to confirm their participation schedules with the Zonal Secretary.', 'Normal'],
    ['[DEMO-ZONAL] Financial documentation deadline', 'All divisions must submit complete financial documentation for the quarter by Friday. Late submissions will be escalated in the zonal audit review.', 'Urgent'],
] as [$title, $body, $priority]) {
    $exists = (int) $pdo->query("SELECT COUNT(*) FROM Announcement WHERE title = " . $pdo->quote($title))->fetchColumn();
    if ($exists > 0) continue;
    $annId = $announcementModel->create([
        'title' => $title, 'body' => $body, 'level' => 'Zonal',
        'organizer_zonal_id' => $zonalId, 'category' => 'General',
        'priority' => $priority, 'status' => 'Published', 'created_by' => $secretaryId,
    ]);
    foreach (['ZonalCoordinator', 'ZonalSecretary', 'ZonalTreasurer'] as $role) {
        $pdo->prepare("INSERT INTO AnnouncementAudience (announcement_id, target_role, selection_mode) VALUES (?, ?, 'All')")
            ->execute([$annId, $role]);
    }
    echo "announcement seeded (#{$annId})\n";
}

// --- Club health concern for the weakest club ---------------------------------------
if ((int) $pdo->query("SELECT COUNT(*) FROM ClubHealthFlag WHERE reason LIKE '%[DEMO-ZONAL]%'")->fetchColumn() === 0) {
    try {
        (new ZoneClubHealthModel())->raiseZoneFlag(
            $zonalId, $clubByCode['CLB-KAL-2026-003'], $coordinatorId, 'ZonalCoordinator',
            'GovernanceConcern', '[DEMO-ZONAL] Kalutara club shows minimal activity this quarter and needs coordinator attention.'
        );
        echo "club health flag: seeded\n";
    } catch (Throwable $e) {
        echo "club health flag skipped: " . $e->getMessage() . "\n";
    }
}

echo "Done. Zone {$zonalId} demo dataset is seeded (idempotent).\n";
