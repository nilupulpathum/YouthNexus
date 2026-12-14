<?php

/**
 * Zonal fund allocation (D10). Zone -> Division disbursements over
 * FundAllocation / Ledger / LedgerEntry / BankAccount, scoped to the
 * treasurer's zone. Mirrors FundTransferModel's paired-entry pattern.
 */
class ZoneFundModel extends Model {

    public function getZone(int $zonalId) {
        return $this->single(
            "SELECT zonal_id, zonal_name FROM Zone WHERE zonal_id = ? LIMIT 1",
            [$zonalId]
        );
    }

    public function getDivisions(int $zonalId): array {
        return $this->resultSet(
            "SELECT division_id, division_name FROM Division
             WHERE zonal_id = ? ORDER BY division_name",
            [$zonalId]
        );
    }

    public function getBankAccounts(int $zonalId): array {
        return $this->resultSet(
            "SELECT bank_account_id, bank_name, branch_name, account_number, account_label
             FROM BankAccount
             WHERE owner_level = 'Zonal' AND owner_id = ? AND status = 'Active'
             ORDER BY bank_account_id",
            [$zonalId]
        );
    }

    public function ensureZoneLedger(int $zonalId) {
        $ledger = $this->single(
            "SELECT * FROM Ledger WHERE owner_type = 'Zone' AND owner_id = ? LIMIT 1",
            [$zonalId]
        );
        if ($ledger) {
            return $ledger;
        }
        try {
            $this->query(
                "INSERT INTO Ledger (owner_type, owner_level, owner_id, current_balance, status)
                 VALUES ('Zone', 'Zonal', ?, 0.00, 'Active')",
                [$zonalId]
            );
        } catch (PDOException $exception) {
            if ((string) $exception->getCode() !== '23000') {
                throw $exception;
            }
        }
        return $this->single(
            "SELECT * FROM Ledger WHERE owner_type = 'Zone' AND owner_id = ? LIMIT 1",
            [$zonalId]
        );
    }

    public function getStats(int $zonalId): array {
        $year = date('Y');
        $quarter = (int) ceil(date('n') / 3);
        $qStart = sprintf('%d-%02d-01', $year, ($quarter - 1) * 3 + 1);
        $qEnd = date('Y-m-t', strtotime(sprintf('%d-%02d-01', $year, $quarter * 3)));
        $received = $this->single(
            "SELECT COALESCE(SUM(amount), 0) AS total FROM FundAllocation
             WHERE to_level = 'Zonal' AND to_id = ? AND status = 'Completed'",
            [$zonalId]
        );
        $allocated = $this->single(
            "SELECT COALESCE(SUM(amount), 0) AS total FROM FundAllocation
             WHERE from_level = 'Zonal' AND from_id = ? AND status = 'Completed'",
            [$zonalId]
        );
        $inFlight = $this->single(
            "SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total FROM FundAllocation
             WHERE from_level = 'National' AND to_level = 'Zonal' AND to_id = ?
               AND status = 'Processing'",
            [$zonalId]
        );
        $quarterTotal = $this->single(
            "SELECT COALESCE(SUM(amount), 0) AS total FROM FundAllocation
             WHERE from_level = 'Zonal' AND from_id = ? AND status = 'Completed'
               AND transfer_date BETWEEN ? AND ?",
            [$zonalId, $qStart, $qEnd]
        );
        $ledger = $this->ensureZoneLedger($zonalId);
        $accounts = $this->getBankAccounts($zonalId);
        $receivedTotal = (float) ($received->total ?? 0);
        $allocatedTotal = (float) ($allocated->total ?? 0);
        return [
            'quarter_label' => 'Q' . $quarter . ' ' . $year,
            'quarter_total' => (float) ($quarterTotal->total ?? 0),
            'in_flight_count' => (int) ($inFlight->cnt ?? 0),
            'in_flight_total' => (float) ($inFlight->total ?? 0),
            'budget_cap' => $receivedTotal,
            'year_total' => $allocatedTotal,
            'remaining_budget' => (float) ($ledger->current_balance ?? 0),
            'utilized_pct' => $receivedTotal > 0 ? (int) round($allocatedTotal * 100 / $receivedTotal) : 0,
            'core_account' => $accounts[0] ?? null,
            'received' => $receivedTotal,
            'allocated' => $allocatedTotal,
            'available' => (float) ($ledger->current_balance ?? 0),
        ];
    }

    public function getTransfers(int $zonalId, array $filters = []): array {
        $sql = "SELECT fa.*, d.division_name AS target_zone_name,
                       b.account_label AS bank_label, b.bank_name, b.branch_name, b.account_number,
                       CONCAT_WS(' ', u.first_name, u.last_name) AS authorized_by_name,
                       u.role AS authorizer_role
                FROM FundAllocation fa
                LEFT JOIN Division d ON d.division_id = fa.to_id AND fa.to_level = 'Divisional'
                LEFT JOIN BankAccount b ON b.bank_account_id = fa.source_bank_account_id
                LEFT JOIN User u ON u.user_id = fa.authorized_by
                WHERE fa.from_level = 'Zonal' AND fa.from_id = ?";
        $params = [$zonalId];
        if (!empty($filters['search'])) {
            $sql .= " AND (fa.reference_no LIKE ? OR fa.purpose_description LIKE ? OR d.division_name LIKE ?)";
            $like = '%' . $filters['search'] . '%';
            array_push($params, $like, $like, $like);
        }
        if (!empty($filters['status'])) {
            $sql .= " AND fa.status = ?";
            $params[] = $filters['status'];
        }
        $sql .= " ORDER BY fa.transfer_date DESC, fa.allocation_id DESC";
        return $this->resultSet($sql, $params);
    }

    public function find(int $zonalId, int $allocationId) {
        return $this->single(
            "SELECT fa.*, d.division_name AS target_zone_name,
                    b.account_label AS bank_label, b.bank_name, b.branch_name,
                    b.account_number, z.zonal_name AS from_zone_name
             FROM FundAllocation fa
             LEFT JOIN Division d ON d.division_id = fa.to_id AND fa.to_level = 'Divisional'
             LEFT JOIN BankAccount b ON b.bank_account_id = fa.source_bank_account_id
             LEFT JOIN Zone z ON z.zonal_id = fa.from_id AND fa.from_level = 'Zonal'
             WHERE fa.allocation_id = ? AND fa.from_level = 'Zonal' AND fa.from_id = ? LIMIT 1",
            [$allocationId, $zonalId]
        );
    }

    public function generateReferenceNumber(): string {
        $prefix = 'TRF';
        $like = "{$prefix}-" . date('Y') . '-%';
        $last = $this->single(
            "SELECT reference_no FROM FundAllocation
             WHERE reference_no LIKE ? ORDER BY allocation_id DESC LIMIT 1",
            [$like]
        );
        $nextSeq = 1;
        if ($last && !empty($last->reference_no)) {
            $parts = explode('-', $last->reference_no);
            $num = (int) end($parts);
            if ($num > 0) {
                $nextSeq = $num + 1;
            }
        }
        return "{$prefix}-" . date('Y') . '-' . str_pad($nextSeq, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Allocate zone funds to a division. Transactional with paired ledger
     * entries and balance guard. Returns the new allocation_id.
     */
    public function createAllocation(int $zonalId, int $userId, array $data): int {
        $divisionId = (int) ($data['division_id'] ?? 0);
        $bankId = (int) ($data['bank_account_id'] ?? 0);
        $amount = (float) ($data['amount'] ?? 0);
        $date = trim($data['transfer_date'] ?? '');
        $reference = trim($data['reference'] ?? '');
        $purpose = trim($data['purpose'] ?? '');

        $division = $this->single(
            "SELECT division_id, division_name FROM Division
             WHERE division_id = ? AND zonal_id = ? LIMIT 1",
            [$divisionId, $zonalId]
        );
        if (!$division) {
            throw new InvalidArgumentException('Select a division in your zone.');
        }
        $bank = $this->single(
            "SELECT bank_account_id FROM BankAccount
             WHERE bank_account_id = ? AND owner_level = 'Zonal' AND owner_id = ? AND status = 'Active' LIMIT 1",
            [$bankId, $zonalId]
        );
        if (!$bank) {
            throw new InvalidArgumentException('Select a valid zonal bank account.');
        }
        if ($amount <= 0) {
            throw new InvalidArgumentException('Enter a positive amount.');
        }
        if ($date === '' || !strtotime($date)) {
            throw new InvalidArgumentException('Enter a valid transfer date.');
        }
        if ($purpose === '') {
            throw new InvalidArgumentException('A purpose is required.');
        }
        if ($reference === '') {
            $reference = $this->generateReferenceNumber();
        }
        $dup = $this->single("SELECT allocation_id FROM FundAllocation WHERE reference_no = ? LIMIT 1", [$reference]);
        if ($dup) {
            throw new InvalidArgumentException('Reference number already used. Refresh for a new one.');
        }

        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $zoneLedger = $pdo->prepare("SELECT ledger_id, current_balance FROM Ledger WHERE owner_type = 'Zone' AND owner_id = ? FOR UPDATE");
            $zoneLedger->execute([$zonalId]);
            $zl = $zoneLedger->fetch(PDO::FETCH_ASSOC);
            if (!$zl) {
                throw new RuntimeException('No ledger exists for your zone.');
            }
            if ((float) $zl['current_balance'] < $amount) {
                throw new InvalidArgumentException('Insufficient zonal balance for this allocation.');
            }

            $alloc = $pdo->prepare(
                "INSERT INTO FundAllocation (from_level, from_id, to_level, to_id,
                    source_bank_account_id, amount, transfer_date, reference_no,
                    purpose_description, status, authorized_by, created_at)
                 VALUES ('Zonal', ?, 'Divisional', ?, ?, ?, ?, ?, ?, 'Completed', ?, NOW())"
            );
            $alloc->execute([$zonalId, $divisionId, $bankId, $amount, $date, $reference, $purpose, $userId]);
            $allocationId = (int) $pdo->lastInsertId();

            $out = $pdo->prepare(
                "INSERT INTO LedgerEntry (ledger_id, amount, type, category, description, status, date, created_by, created_at, allocation_id)
                 VALUES (?, ?, 'Expense', 'Allocation', ?, 'Approved', ?, ?, NOW(), ?)"
            );
            $out->execute([(int) $zl['ledger_id'], $amount, "Allocation to {$division->division_name} ({$reference}) - {$purpose}", $date, $userId, $allocationId]);

            $divLedger = $pdo->prepare("SELECT ledger_id FROM Ledger WHERE owner_type = 'Division' AND owner_id = ? LIMIT 1");
            $divLedger->execute([$divisionId]);
            $dlId = $divLedger->fetchColumn();
            if (!$dlId) {
                $newDl = $pdo->prepare("INSERT INTO Ledger (owner_type, owner_level, owner_id, current_balance, status) VALUES ('Division', 'Divisional', ?, 0.00, 'Active')");
                $newDl->execute([$divisionId]);
                $dlId = (int) $pdo->lastInsertId();
            }
            $in = $pdo->prepare(
                "INSERT INTO LedgerEntry (ledger_id, amount, type, category, description, status, date, created_by, created_at, allocation_id)
                 VALUES (?, ?, 'Income', 'Allocation', ?, 'Approved', ?, ?, NOW(), ?)"
            );
            $in->execute([(int) $dlId, $amount, "Allocation from zone ({$reference}) - {$purpose}", $date, $userId, $allocationId]);

            $updZone = $pdo->prepare("UPDATE Ledger SET current_balance = current_balance - ? WHERE ledger_id = ?");
            $updZone->execute([$amount, (int) $zl['ledger_id']]);
            $updDiv = $pdo->prepare("UPDATE Ledger SET current_balance = current_balance + ? WHERE ledger_id = ?");
            $updDiv->execute([$amount, (int) $dlId]);

            $audit = $pdo->prepare("INSERT INTO AuditLog (actor_user_id, action_type, target_entity, target_id, details) VALUES (?, 'ALLOCATE_FUNDS', 'FundAllocation', ?, ?)");
            $audit->execute([$userId, $allocationId, "Allocated {$amount} to {$division->division_name} ({$reference})"]);
            $pdo->commit();
            return $allocationId;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Incoming National -> Zonal transfers awaiting receipt confirmation.
     *
     * Rows without the 'NationalFundDispatched' marker are legacy stragglers
     * settled by database/migrate_national_receipt_two_phase.php and are
     * deliberately excluded.
     */
    public function incomingNationalFunds(int $zonalId): array {
        return $this->resultSet(
            "SELECT f.*,
                    CONCAT_WS(' ', u.first_name, u.last_name) AS authorized_by_name,
                    ba.bank_name AS source_bank_name,
                    ba.branch_name AS source_branch_name
             FROM FundAllocation f
             LEFT JOIN User u ON u.user_id = f.authorized_by
             LEFT JOIN BankAccount ba ON ba.bank_account_id = f.source_bank_account_id
             WHERE f.from_level = 'National' AND f.to_level = 'Zonal' AND f.to_id = ?
               AND f.status = 'Processing'
               AND EXISTS (SELECT 1 FROM AuditLog a
                           WHERE a.target_entity = 'FundAllocation'
                             AND a.target_id = f.allocation_id
                             AND a.action_type = 'NationalFundDispatched')
             ORDER BY f.allocation_id DESC",
            [$zonalId]
        );
    }

    /**
     * Completed national disbursements with their confirmation timestamp.
     */
    public function nationalReceiptHistory(int $zonalId): array {
        return $this->resultSet(
            "SELECT f.*,
                    (SELECT MAX(a.timestamp) FROM AuditLog a
                     WHERE a.target_entity = 'FundAllocation'
                       AND a.target_id = f.allocation_id
                       AND a.action_type = 'ZonalFundReceived') AS received_at
             FROM FundAllocation f
             WHERE f.from_level = 'National' AND f.to_level = 'Zonal' AND f.to_id = ?
               AND f.status = 'Completed'
             ORDER BY f.transfer_date DESC, f.allocation_id DESC",
            [$zonalId]
        );
    }

    /**
     * Two-phase settlement of a National -> Zonal allocation.
     *
     * The zone treasurer confirms the bank-verified amount; only then is the
     * zonal ledger credited and the allocation flipped to Completed. Any
     * failed guard rolls the whole transaction back.
     */
    public function confirmNationalReceipt(
        int $zonalId, int $id, int $user, string $actualInput, string $receiptReference
    ): void {
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            // 1. Actor guard: active ZonalTreasurer bound to this zone (under lock).
            if (!$this->single(
                "SELECT user_id FROM User WHERE user_id = ? AND role = 'ZonalTreasurer'
                 AND status = 'Active' AND zonal_id = ? FOR UPDATE",
                [$user, $zonalId]
            )) {
                throw new RuntimeException('Your zonal assignment is no longer valid.');
            }

            // 2. Row guard: national scope, Processing, dispatch marker present.
            $f = $this->single(
                "SELECT f.* FROM FundAllocation f
                 WHERE f.allocation_id = ? AND f.from_level = 'National'
                   AND f.to_level = 'Zonal' AND f.to_id = ? AND f.status = 'Processing'
                   AND EXISTS (SELECT 1 FROM AuditLog a
                               WHERE a.target_entity = 'FundAllocation'
                                 AND a.target_id = f.allocation_id
                                 AND a.action_type = 'NationalFundDispatched')
                 FOR UPDATE",
                [$id, $zonalId]
            );
            if (!$f || (float) $f->amount <= 0) {
                throw new RuntimeException('This disbursement is not awaiting receipt in your zone.');
            }

            // 3. Amount guard: cents-exact match with the verified bank figure.
            if ($this->moneyCents($actualInput) !== $this->moneyCents((string) $f->amount)) {
                throw new RuntimeException(
                    'The verified bank receipt does not equal the disbursement amount.'
                    . ' No ledger credit was posted.'
                );
            }

            // 4. Receipt reference is mandatory evidence.
            $receiptReference = trim($receiptReference);
            if ($receiptReference === '' || strlen($receiptReference) > 150) {
                throw new InvalidArgumentException('Enter the bank statement or receipt reference.');
            }

            // 5. Zonal ledger must exist (created on demand, one per zone).
            $ledger = $this->ensureZoneLedger($zonalId);
            if (!$ledger) {
                throw new RuntimeException('An active zonal ledger is required.');
            }
            $ledger = $this->single(
                "SELECT ledger_id, current_balance FROM Ledger WHERE ledger_id = ? FOR UPDATE",
                [(int) $ledger->ledger_id]
            );
            if (!$ledger) {
                throw new RuntimeException('An active zonal ledger is required.');
            }

            // 6. Sender-integrity guard: exactly ONE approved national debit and
            //    no zonal income yet. This also makes replay impossible.
            $entries = $this->resultSet(
                "SELECT le.*, l.owner_type, l.owner_level, l.owner_id
                 FROM LedgerEntry le JOIN Ledger l ON l.ledger_id = le.ledger_id
                 WHERE le.allocation_id = ? FOR UPDATE",
                [$id]
            );
            if (count($entries) !== 1
                || $entries[0]->type !== 'Expense'
                || $entries[0]->status !== 'Approved'
                || $entries[0]->owner_level !== 'National'
                || $this->moneyCents((string) $entries[0]->amount)
                    !== $this->moneyCents((string) $f->amount)) {
                throw new RuntimeException(
                    'The national ledger does not match this disbursement.'
                    . ' Contact an administrator.'
                );
            }

            // 7. Recipient income entry (same category as the historical credit).
            $this->query(
                "INSERT INTO LedgerEntry (
                    ledger_id, amount, type, category, description, status,
                    date, created_by, allocation_id
                 ) VALUES (?, ?, 'Income', 'National Grant / Zonal Allocation',
                           ?, 'Approved', CURDATE(), ?, ?)",
                [
                    (int) $ledger->ledger_id,
                    $f->amount,
                    'Confirmed receipt from NYSC National (' . $f->reference_no
                        . '); bank receipt: ' . $receiptReference
                        . ' - ' . $f->purpose_description,
                    $user,
                    $id,
                ]
            );

            // 8. Guarded credit + guarded status flip; both must affect one row.
            if ($this->query(
                    "UPDATE Ledger SET current_balance = current_balance
                      + CAST(? AS DECIMAL(15,2)) WHERE ledger_id = ? AND status = 'Active'",
                    [$f->amount, (int) $ledger->ledger_id]
                )->rowCount() !== 1
                || $this->query(
                    "UPDATE FundAllocation SET status = 'Completed'
                     WHERE allocation_id = ? AND status = 'Processing'",
                    [$id]
                )->rowCount() !== 1) {
                throw new RuntimeException('The allocation or zonal ledger changed. No credit was posted.');
            }

            // 9. Settlement audit row (also the "confirmed at" timestamp source).
            $this->query(
                "INSERT INTO AuditLog (actor_user_id, action_type, target_entity, target_id, details)
                 VALUES (?, 'ZonalFundReceived', 'FundAllocation', ?, ?)",
                [$user, $id,
                 'Fund receipt confirmed; zonal ledger credited. Bank reference: '
                 . $receiptReference]
            );

            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Integer-cents comparison shared with the divisional implementation.
     */
    private function moneyCents(string $input): int {
        $input = trim($input);
        if (!preg_match('/^([0-9]{1,13})(?:\.([0-9]{1,2}))?$/D', $input, $m)) {
            throw new InvalidArgumentException('Enter the verified amount with at most two decimal places.');
        }
        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }
}
