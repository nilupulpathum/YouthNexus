<?php

/**
 * Zonal fund allocation (D10). Zone -> Division disbursements over
 * FundAllocation / Ledger / LedgerEntry / BankAccount, scoped to the
 * treasurer's zone. Sender expense and recipient income are posted atomically.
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
             WHERE owner_level = 'Zonal' AND owner_id = ? AND status = 'Active' AND verification_status = 'Verified'
             ORDER BY bank_account_id",
            [$zonalId]
        );
    }

    /**
     * Latest active verified recipient account for a division in this zone
     * (mirrors the NYSC verified-recipient rule, scoped to the division).
     */
    public function getVerifiedAccountForDivision(int $zonalId, int $divisionId) {
        return $this->single(
            "SELECT ba.*, d.division_name
             FROM BankAccount ba
             JOIN Division d ON d.division_id = ba.owner_id AND d.zonal_id = ?
             WHERE ba.owner_level = 'Divisional' AND ba.owner_id = ?
               AND ba.status = 'Active' AND ba.verification_status = 'Verified'
             ORDER BY ba.created_at DESC, ba.bank_account_id DESC
             LIMIT 1",
            [$zonalId, $divisionId]
        );
    }

    /** Verified recipient account per division in this zone, keyed by division_id (allocate modal preload). */
    public function getDivisionRecipientAccounts(int $zonalId): array {
        $map = [];
        foreach ($this->getDivisions($zonalId) as $division) {
            $acc = $this->getVerifiedAccountForDivision($zonalId, (int) $division->division_id);
            if (!$acc) {
                continue;
            }
            $clean = preg_replace('/[^\d]/', '', (string) $acc->account_number);
            $map[(int) $division->division_id] = [
                'bank_account_id' => (int) $acc->bank_account_id,
                'bank_name' => $acc->bank_name,
                'branch_name' => $acc->branch_name,
                'account_number' => $acc->account_number,
                'masked_account' => strlen($clean) >= 4 ? '****-' . substr($clean, -4) : '****-' . substr((string) $acc->account_number, -4),
                'account_label' => $acc->account_label,
            ];
        }
        return $map;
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
        $quarterTotal = $this->single(
            "SELECT COALESCE(SUM(amount), 0) AS total FROM FundAllocation
             WHERE from_level = 'Zonal' AND from_id = ? AND status = 'Completed'
               AND transfer_date BETWEEN ? AND ?",
            [$zonalId, $qStart, $qEnd]
        );
        $inFlight = $this->single("SELECT COUNT(*) AS count_pending, COALESCE(SUM(amount),0) AS total FROM FundAllocation WHERE from_level = 'Zonal' AND from_id = ? AND to_level = 'Divisional' AND status = 'Processing'", [$zonalId]);
        $ledger = $this->ensureZoneLedger($zonalId);
        $accounts = $this->getBankAccounts($zonalId);
        $receivedTotal = (float) ($received->total ?? 0);
        $allocatedTotal = (float) ($allocated->total ?? 0);
        return [
            'quarter_label' => 'Q' . $quarter . ' ' . $year,
            'quarter_total' => (float) ($quarterTotal->total ?? 0),
            'in_flight_count' => (int)$inFlight->count_pending,
            'in_flight_total' => (float)$inFlight->total,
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
                       rb.bank_name AS recipient_bank_name, rb.branch_name AS recipient_branch_name,
                       rb.account_number AS recipient_account_number, rb.account_label AS recipient_account_label,
                       CONCAT_WS(' ', u.first_name, u.last_name) AS authorized_by_name,
                       u.role AS authorizer_role
                FROM FundAllocation fa
                LEFT JOIN Division d ON d.division_id = fa.to_id AND fa.to_level = 'Divisional'
                LEFT JOIN BankAccount b ON b.bank_account_id = fa.source_bank_account_id
                LEFT JOIN BankAccount rb ON rb.bank_account_id = fa.recipient_bank_account_id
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
        if (!empty($filters['date_from'])) {
            $sql .= " AND fa.transfer_date >= ?";
            $params[] = $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $sql .= " AND fa.transfer_date <= ?";
            $params[] = $filters['date_to'];
        }
        $sql .= " ORDER BY fa.transfer_date DESC, fa.allocation_id DESC";
        return $this->resultSet($sql, $params);
    }

    public function find(int $zonalId, int $allocationId) {
        return $this->single(
            "SELECT fa.*, d.division_name AS target_zone_name,
                    b.account_label AS bank_label, b.bank_name, b.branch_name,
                    b.account_number, b.account_label AS bank_account_name,
                    b.bank_name AS source_bank_name, b.branch_name AS source_branch_name,
                    b.account_number AS source_account_number, b.account_label AS source_account_label,
                    rb.bank_name AS recipient_bank_name, rb.branch_name AS recipient_branch_name,
                    rb.account_number AS recipient_account_number, rb.account_label AS recipient_account_label,
                    z.zonal_name AS from_zone_name,
                    CONCAT_WS(' ', u.first_name, u.last_name) AS authorized_by_name,
                    u.role AS authorizer_role
             FROM FundAllocation fa
             LEFT JOIN Division d ON d.division_id = fa.to_id AND fa.to_level = 'Divisional'
             LEFT JOIN BankAccount b ON b.bank_account_id = fa.source_bank_account_id
             LEFT JOIN BankAccount rb ON rb.bank_account_id = fa.recipient_bank_account_id
             LEFT JOIN Zone z ON z.zonal_id = fa.from_id AND fa.from_level = 'Zonal'
             LEFT JOIN User u ON u.user_id = fa.authorized_by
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
     * Dispatch zone funds to a division. Records the sender debit in one transaction.
     * The recipient ledger is credited in the same transaction. Returns allocation_id.
     */
    public function createAllocation(int $zonalId, int $userId, array $data): int {
        $divisionId = (int) ($data['division_id'] ?? 0);
        $bankId = (int) ($data['bank_account_id'] ?? 0);
        $amount = trim((string) ($data['amount'] ?? ''));
        $date = trim($data['transfer_date'] ?? '');
        $reference = trim($data['reference'] ?? '');
        $purpose = trim($data['purpose'] ?? '');
        $receiptUrl = trim((string) ($data['receipt_url'] ?? ''));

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
             WHERE bank_account_id = ? AND owner_level = 'Zonal' AND owner_id = ? AND status = 'Active' AND verification_status = 'Verified' LIMIT 1",
            [$bankId, $zonalId]
        );
        if (!$bank) {
            throw new InvalidArgumentException('Select a valid zonal bank account.');
        }
        // Recipient is resolved server-side (posted recipient ids are never
        // trusted), mirroring the NYSC verified-recipient rule at zonal scope.
        $recipient = $this->getVerifiedAccountForDivision($zonalId, $divisionId);
        if (!$recipient) {
            throw new InvalidArgumentException('No verified bank account registered for this division. Transfers cannot be authorized without a registered recipient account.');
        }
        $recipientId = (int) $recipient->bank_account_id;
        if ($receiptUrl === '') {
            throw new InvalidArgumentException('A receipt upload is mandatory.');
        }
        if (!preg_match('/^\d{1,13}(?:\.\d{1,2})?$/D', $amount) || !preg_match('/[1-9]/', $amount)) {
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
            if (!$this->single("SELECT user_id FROM User WHERE user_id = ? AND role = 'ZonalTreasurer' AND status = 'Active' AND zonal_id = ? FOR UPDATE", [$userId, $zonalId])) {
                throw new RuntimeException('Your zonal assignment is no longer valid.');
            }
            if (!$this->single('SELECT division_id FROM Division WHERE division_id = ? AND zonal_id = ? FOR UPDATE', [$divisionId, $zonalId])) {
                throw new RuntimeException('The division is no longer in your zone.');
            }
            if (!$this->single("SELECT bank_account_id FROM BankAccount WHERE bank_account_id = ? AND owner_level = 'Zonal' AND owner_id = ? AND status = 'Active' AND verification_status = 'Verified' FOR UPDATE", [$bankId, $zonalId])) {
                throw new RuntimeException('The source bank account is no longer available.');
            }
            if (!$this->single("SELECT bank_account_id FROM BankAccount WHERE bank_account_id = ? AND owner_level = 'Divisional' AND owner_id = ? AND status = 'Active' AND verification_status = 'Verified' FOR UPDATE", [$recipientId, $divisionId])) {
                throw new RuntimeException('The division recipient bank account is no longer verified and active.');
            }
            $zoneLedger = $pdo->prepare("SELECT ledger_id, current_balance FROM Ledger WHERE owner_type = 'Zone' AND owner_level = 'Zonal' AND owner_id = ? AND status = 'Active' FOR UPDATE");
            $zoneLedger->execute([$zonalId]);
            $zl = $zoneLedger->fetch(PDO::FETCH_ASSOC);
            if (!$zl) {
                throw new RuntimeException('No ledger exists for your zone.');
            }

            $alloc = $pdo->prepare(
                "INSERT INTO FundAllocation (from_level, from_id, to_level, to_id,
                    source_bank_account_id, recipient_bank_account_id, amount, transfer_date, reference_no,
                    purpose_description, receipt_url, status, authorized_by, created_at)
                 VALUES ('Zonal', ?, 'Divisional', ?, ?, ?, ?, ?, ?, ?, ?, 'Completed', ?, NOW())"
            );
            $alloc->execute([$zonalId, $divisionId, $bankId, $recipientId, $amount, $date, $reference, $purpose, $receiptUrl, $userId]);
            $allocationId = (int) $pdo->lastInsertId();

            $out = $pdo->prepare(
                "INSERT INTO LedgerEntry (ledger_id, amount, type, category, description, status, date, created_by, created_at, allocation_id)
                 VALUES (?, ?, 'Expense', 'Allocation', ?, 'Approved', ?, ?, NOW(), ?)"
            );
            $out->execute([(int) $zl['ledger_id'], $amount, "Allocation to {$division->division_name} ({$reference}) - {$purpose}", $date, $userId, $allocationId]);

            // Debit sender and credit recipient atomically.
            $updZone = $pdo->prepare("UPDATE Ledger SET current_balance = current_balance - CAST(? AS DECIMAL(15,2)) WHERE ledger_id = ? AND current_balance >= CAST(? AS DECIMAL(15,2)) AND status = 'Active'");
            $updZone->execute([$amount, (int) $zl['ledger_id'], $amount]);
            if ($updZone->rowCount() !== 1) {
                throw new InvalidArgumentException('Insufficient zonal balance for this allocation.');
            }

            $recipient = $this->single("SELECT ledger_id, status, owner_level FROM Ledger WHERE owner_type='Division' AND owner_id=? FOR UPDATE", [$divisionId]);
            if (!$recipient) {
                $this->query("INSERT INTO Ledger (owner_type,owner_level,owner_id,current_balance,status) VALUES ('Division','Divisional',?,0,'Active')", [$divisionId]);
                $recipient = (object)['ledger_id' => (int)$pdo->lastInsertId(), 'status' => 'Active', 'owner_level' => 'Divisional'];
            }
            if ($recipient->status !== 'Active' || $recipient->owner_level !== 'Divisional') throw new RuntimeException('An active divisional ledger is required.');
            $pdo->prepare("INSERT INTO LedgerEntry (ledger_id,amount,type,category,description,status,date,created_by,allocation_id) VALUES (?,?,'Income','Allocation',?,'Approved',?,?,?)")
                ->execute([$recipient->ledger_id,$amount,'Allocation from zone ('.$reference.') - '.$purpose,$date,$userId,$allocationId]);
            if ($this->query("UPDATE Ledger SET current_balance=current_balance+CAST(? AS DECIMAL(15,2)) WHERE ledger_id=? AND status='Active'", [$amount,$recipient->ledger_id])->rowCount() !== 1) throw new RuntimeException('Unable to credit division ledger.');
            $audit = $pdo->prepare("INSERT INTO AuditLog (actor_user_id, action_type, target_entity, target_id, details) VALUES (?, 'DivisionFundTransferred', 'FundAllocation', ?, ?)");
            $audit->execute([$userId, $allocationId, "Dispatched {$amount} to {$division->division_name} ({$reference}); both ledgers posted."]);
            $pdo->commit();
            return $allocationId;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }
}
