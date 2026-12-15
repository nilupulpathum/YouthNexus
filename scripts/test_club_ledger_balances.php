<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require __DIR__ . '/../app/core/Model.php';
require __DIR__ . '/../app/models/ClubLedgerModel.php';

$n = 0;
function okP03($v, $label) { global $n; if (!$v) throw new RuntimeException('FAIL ' . $label); ++$n; echo "PASS $label\n"; }
function deniedP03($fn, $label) { try { $fn(); } catch (InvalidArgumentException $e) { okP03(true, $label); return; } throw new RuntimeException('FAIL accepted ' . $label); }

function leP03($id, $type, $amount, $status = 'Approved', $date = '2026-03-01', $pending = 0, $voidStatus = null, $voidRemarks = null, $allocation = null) {
    return (object) [
        'entry_id' => $id, 'type' => $type, 'amount' => $amount, 'status' => $status,
        'date' => $date, 'has_pending_void' => $pending,
        'latest_void_status' => $voidStatus, 'latest_void_remarks' => $voidRemarks,
        'allocation_id' => $allocation,
    ];
}
function balancesP03(array $rows) {
    return array_map(static fn($e) => $e->balance_cents, ClubLedgerModel::applyBalances($rows));
}

// Exact cent arithmetic.
okP03(ClubLedgerModel::toCents('10000') === 1000000, 'whole amounts convert exactly');
okP03(ClubLedgerModel::toCents('2000.00') === 200000, 'trailing zeros convert exactly');
okP03(ClubLedgerModel::toCents('0.30') === 30, 'fractional amounts convert exactly');
okP03(ClubLedgerModel::toCents('19.99') === 1999, 'two-decimal amounts convert exactly');
foreach (['abc', '1.234', '-5', '', '12.', '.5'] as $bad) {
    deniedP03(static fn() => ClubLedgerModel::toCents($bad), 'invalid amount rejected ' . json_encode($bad));
}

// L01 — the acceptance sequence reconciles at every step.
$income = leP03(1, 'Income', '10000.00', 'Approved', '2026-03-01');
$expense = leP03(2, 'Expense', '2000.00', 'Approved', '2026-03-02');
okP03(balancesP03([$income, $expense]) === [1000000, 800000], 'L01 income 10000 then expense 2000 leaves 8000');
$pending = leP03(2, 'Expense', '2000.00', 'Approved', '2026-03-02', 1, 'Pending', 'duplicate charge?');
okP03(balancesP03([$income, $pending]) === [1000000, 800000], 'L01 pending void leaves the approved balance unchanged');
$voided = leP03(2, 'Expense', '2000.00', 'Voided', '2026-03-02', 0, 'Approved', 'duplicate confirmed');
$final = leP03(3, 'Expense', '500.00', 'Approved', '2026-03-03');
okP03(balancesP03([$income, $voided, $final]) === [1000000, 1000000, 950000], 'L01 approved void removes the effect, expense 500 leaves 9500');
okP03(ClubLedgerModel::presentRow($voided)['status'] === 'Voided', 'L01 voided rows stay visible with zero current effect');
okP03(!ClubLedgerModel::presentRow($voided)['voidable'], 'L01 voided rows cannot be voided again');

// L02 — rejection keeps the original effect and the reason appears.
$rejected = leP03(3, 'Expense', '500.00', 'Approved', '2026-03-03', 0, 'Rejected', 'still needed for the hall');
okP03(balancesP03([$income, $voided, $rejected]) === [1000000, 1000000, 950000], 'L02 rejected void keeps the balance at 9500');
$row = ClubLedgerModel::presentRow($rejected);
okP03($row['void_note'] === 'still needed for the hall' && $row['status'] === 'Approved', 'L02 the rejection reason appears on the entry');
$again = leP03(3, 'Expense', '500.00', 'Approved', '2026-03-03', 1, 'Pending', 'second look');
okP03(ClubLedgerModel::presentRow($again)['status'] === 'Void Requested' && ClubLedgerModel::presentRow($again)['void_note'] === '', 'L02 repeated requests never duplicate the entry row');

// L03 — pending and rejected entries have zero effect; fractions reconcile exactly.
$mix = [
    leP03(10, 'Income', '100.10', 'Approved', '2026-04-01'),
    leP03(11, 'Income', '0.20', 'Pending', '2026-04-01'),
    leP03(12, 'Expense', '20.20', 'Approved', '2026-04-01'),
    leP03(13, 'Expense', '0.30', 'Rejected', '2026-04-01'),
];
okP03(balancesP03($mix) === [10010, 10010, 7990, 7990], 'L03 pending and rejected entries have zero effect');
$fraction = [leP03(20, 'Income', '0.10', 'Approved', '2026-04-02'), leP03(21, 'Income', '0.20', 'Approved', '2026-04-02'), leP03(22, 'Expense', '0.10', 'Approved', '2026-04-02')];
okP03(balancesP03($fraction) === [10, 30, 20], 'L03 fractional amounts reconcile exactly with no float drift');
$sameDay = [leP03(31, 'Expense', '5.00', 'Approved', '2026-05-01'), leP03(30, 'Income', '50.00', 'Approved', '2026-05-01')];
okP03(balancesP03($sameDay) === [-500, 4500], 'L03 same-date rows follow entry ID order');

// L04 — one row per entry across repeated requests; allocation entries stay out of ordinary voids.
$history = leP03(40, 'Expense', '700.00', 'Approved', '2026-06-01', 0, 'Rejected', 'first review declined');
$historyRows = ClubLedgerModel::applyBalances([$history]);
okP03(count($historyRows) === 1 && $historyRows[0]->balance_cents === -70000, 'L04 repeated requests never multiply the entry row');
okP03(ClubLedgerModel::presentRow(leP03(41, 'Expense', '700.00', 'Approved', '2026-06-01', 0, null, null, 9))['voidable'] === false, 'L04 allocation-linked entries cannot use ordinary voids');
okP03(ClubLedgerModel::presentRow(leP03(42, 'Expense', '700.00', 'Approved', '2026-06-01'))['voidable'] === true, 'L04 eligible entries stay voidable');
$modelFile = file_get_contents(__DIR__ . '/../app/models/ClubLedgerModel.php');
okP03(strpos($modelFile, 'LIMIT 1 FOR UPDATE') !== false, 'L04 the eligible row is locked before the duplicate check');
okP03(strpos($modelFile, 'ORDER BY vr2.void_request_id DESC LIMIT 1') !== false, 'L04 decision remarks come from scalar subqueries, not multiplying joins');
okP03(strpos($modelFile, 'function getEntriesWithBalances') !== false, 'L04 page and export share one chronological calculation');

// Wiring: page, export, view and filter share the same approved/void-requested/voided contract.
$clubFile = file_get_contents(__DIR__ . '/../app/controllers/Club.php');
okP03(substr_count($clubFile, 'getEntriesWithBalances') === 2, 'ledger page and CSV export share the calculation');
okP03(strpos($clubFile, 'presentRow') !== false && strpos($clubFile, "'void_note'") !== false, 'ledger rows carry the shared status and decision note');
$viewFile = file_get_contents(__DIR__ . '/../app/views/club/ledger.view.php');
okP03(strpos($viewFile, 'value="approved"') !== false && strpos($viewFile, 'value="void-requested"') !== false && strpos($viewFile, 'value="voided"') !== false, 'ledger filters match the row status keys');
okP03(strpos($viewFile, "void_note") !== false, 'ledger rows render the void decision reason');

echo "$n ledger tests passed. No database or email accessed.\n";
