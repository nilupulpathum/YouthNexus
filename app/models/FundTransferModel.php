<?php

/**
 * FundTransferModel
 *
 * Manages FundAllocation records, BankAccount lookups,
 * FundBudget tracking, and paired double-entry accounting in Ledger & LedgerEntry.
 */
class FundTransferModel extends Model {

    /**
     * Get all fund allocations with optional filters.
     *
     * @param  array $filters  search, zone_id, status, quarter, date_from, date_to
     * @return array
     */
    public function getTransfers(array $filters = []) {
        $sql = "SELECT
                    fa.allocation_id,
                    fa.allocation_id AS transfer_id,
                    fa.from_level,
                    fa.from_id,
                    fa.to_level,
                    fa.to_id,
                    fa.to_id AS target_zonal_id,
                    fa.source_bank_account_id,
                    fa.recipient_bank_account_id,
                    fa.amount,
                    fa.transfer_date,
                    fa.reference_no,
                    fa.reference_no AS reference_number,
                    fa.purpose_description,
                    fa.purpose_description AS purpose,
                    fa.receipt_url,
                    fa.status,
                    fa.authorized_by,
                    fa.created_at,
                    z.zonal_name           AS target_zone_name,
                    z.province             AS target_province,
                    z.hub_name             AS target_hub_name,
                    ba.bank_name           AS source_bank_name,
                    ba.branch_name         AS source_branch_name,
                    ba.account_number      AS source_account_number,
                    ba.account_label       AS source_account_name,
                    ba.bank_name,
                    ba.branch_name,
                    ba.account_number,
                    ba.account_label       AS bank_account_name,
                    rba.bank_name          AS recipient_bank_name,
                    rba.branch_name        AS recipient_branch_name,
                    rba.account_number     AS recipient_account_number,
                    rba.account_label      AS recipient_account_name,
                    CONCAT(u.first_name, ' ', u.last_name) AS authorized_by_name,
                    u.role                 AS authorizer_role
                FROM FundAllocation fa
                LEFT JOIN Zone z        ON (fa.to_level = 'Zonal' AND fa.to_id = z.zonal_id)
                LEFT JOIN BankAccount ba ON fa.source_bank_account_id = ba.bank_account_id
                LEFT JOIN BankAccount rba ON (
                    (fa.recipient_bank_account_id IS NOT NULL AND fa.recipient_bank_account_id = rba.bank_account_id)
                    OR
                    (fa.recipient_bank_account_id IS NULL AND rba.owner_level = 'Zonal' AND rba.owner_id = fa.to_id AND rba.status = 'Active')
                )
                LEFT JOIN User u         ON fa.authorized_by = u.user_id
                WHERE 1=1";

        $params = [];

        if (!empty($filters['zone_id'])) {
            $sql .= " AND fa.to_id = :zone_id";
            $params['zone_id'] = (int)$filters['zone_id'];
        }

        if (!empty($filters['status']) && $filters['status'] !== 'All') {
            $sql .= " AND fa.status = :status";
            $params['status'] = $filters['status'];
        }

        if (!empty($filters['date_from'])) {
            $sql .= " AND fa.transfer_date >= :date_from";
            $params['date_from'] = $filters['date_from'];
        }

        if (!empty($filters['date_to'])) {
            $sql .= " AND fa.transfer_date <= :date_to";
            $params['date_to'] = $filters['date_to'];
        }

        if (!empty($filters['quarter'])) {
            switch ($filters['quarter']) {
                case 'Q1': $sql .= " AND MONTH(fa.transfer_date) BETWEEN 1 AND 3"; break;
                case 'Q2': $sql .= " AND MONTH(fa.transfer_date) BETWEEN 4 AND 6"; break;
                case 'Q3': $sql .= " AND MONTH(fa.transfer_date) BETWEEN 7 AND 9"; break;
                case 'Q4': $sql .= " AND MONTH(fa.transfer_date) BETWEEN 10 AND 12"; break;
            }
        }

        if (!empty($filters['search'])) {
            $search = '%' . trim($filters['search']) . '%';
            $sql .= " AND (fa.reference_no LIKE :s_ref
                           OR z.zonal_name LIKE :s_zone
                           OR z.province LIKE :s_prov
                           OR z.hub_name LIKE :s_hub
                           OR fa.purpose_description LIKE :s_purp
                           OR ba.bank_name LIKE :s_bank
                           OR ba.account_number LIKE :s_acc)";
            $params['s_ref']  = $search;
            $params['s_zone'] = $search;
            $params['s_prov'] = $search;
            $params['s_hub']  = $search;
            $params['s_purp'] = $search;
            $params['s_bank'] = $search;
            $params['s_acc']  = $search;
        }

        $sql .= " ORDER BY fa.transfer_date DESC, fa.allocation_id DESC";

        return $this->resultSet($sql, $params);
    }

    /**
     * Find a single allocation by ID.
     *
     * @param  int $allocationId
     * @return object|false
     */
    public function findById($allocationId) {
        $sql = "SELECT
                    fa.allocation_id,
                    fa.allocation_id AS transfer_id,
                    fa.from_level,
                    fa.from_id,
                    fa.to_level,
                    fa.to_id,
                    fa.to_id AS target_zonal_id,
                    fa.source_bank_account_id,
                    fa.recipient_bank_account_id,
                    fa.amount,
                    fa.transfer_date,
                    fa.reference_no,
                    fa.reference_no AS reference_number,
                    fa.purpose_description,
                    fa.purpose_description AS purpose,
                    fa.receipt_url,
                    fa.status,
                    fa.authorized_by,
                    fa.created_at,
                    z.zonal_name           AS target_zone_name,
                    z.province             AS target_province,
                    z.hub_name             AS target_hub_name,
                    ba.bank_name           AS source_bank_name,
                    ba.branch_name         AS source_branch_name,
                    ba.account_number      AS source_account_number,
                    ba.account_label       AS source_account_name,
                    ba.bank_name,
                    ba.branch_name,
                    ba.account_number,
                    ba.account_label       AS bank_account_name,
                    rba.bank_name          AS recipient_bank_name,
                    rba.branch_name        AS recipient_branch_name,
                    rba.account_number     AS recipient_account_number,
                    rba.account_label      AS recipient_account_name,
                    CONCAT(u.first_name, ' ', u.last_name) AS authorized_by_name,
                    u.role                 AS authorizer_role
                FROM FundAllocation fa
                LEFT JOIN Zone z        ON (fa.to_level = 'Zonal' AND fa.to_id = z.zonal_id)
                LEFT JOIN BankAccount ba ON fa.source_bank_account_id = ba.bank_account_id
                LEFT JOIN BankAccount rba ON (
                    (fa.recipient_bank_account_id IS NOT NULL AND fa.recipient_bank_account_id = rba.bank_account_id)
                    OR
                    (fa.recipient_bank_account_id IS NULL AND rba.owner_level = 'Zonal' AND rba.owner_id = fa.to_id AND rba.status = 'Active')
                )
                LEFT JOIN User u         ON fa.authorized_by = u.user_id
                WHERE fa.allocation_id = ?
                LIMIT 1";

        return $this->single($sql, [(int)$allocationId]);
    }

    /**
     * Aggregate statistics for stat cards:
     * 1. Quarter fiscal window total
     * 2. In-flight transfers count & amount
     * 3. Annual budget cap, utilized, remaining & percentage
     * 4. Core bank account details
     *
     * @return array
     */
    public function getStats() {
        $currentYear  = (int)date('Y');
        $currentMonth = (int)date('n');
        $quarterNum   = ceil($currentMonth / 3);
        $quarterCode  = 'Q' . $quarterNum;
        $qStartMonth  = (($quarterNum - 1) * 3) + 1;
        $qEndMonth    = $qStartMonth + 2;

        // 1. Current quarter total disbursed from National
        $qTotal = $this->single(
            "SELECT COALESCE(SUM(amount), 0) AS total
             FROM FundAllocation
             WHERE from_level = 'National'
               AND YEAR(transfer_date) = ?
               AND MONTH(transfer_date) BETWEEN ? AND ?",
            [$currentYear, $qStartMonth, $qEndMonth]
        );

        // 2. In-flight (Processing) transfers
        $inFlight = $this->single(
            "SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total
             FROM FundAllocation
             WHERE status = 'Processing'"
        );

        // 3. Fiscal Year Total disbursed
        $yearTotal = $this->single(
            "SELECT COALESCE(SUM(amount), 0) AS total
             FROM FundAllocation
             WHERE from_level = 'National'
               AND YEAR(transfer_date) = ?",
            [$currentYear]
        );

        // 4. Budget cap from FundBudget table
        //    Prefer the year-level ('ANNUAL') row set from the dashboard,
        //    falling back to the legacy per-quarter row for existing installs.
        $budgetCap = $this->getBudgetCap($currentYear, $quarterCode);
        $yearTotalAmt = (float)($yearTotal->total ?? 0);
        $remaining = max(0, $budgetCap - $yearTotalAmt);
        $utilizedPct = $budgetCap > 0 ? min(100, round(($yearTotalAmt / $budgetCap) * 100)) : 0;

        // 5. Verified Core Bank Account
        $coreAccount = $this->single(
            "SELECT * FROM BankAccount
             WHERE owner_level = 'National' AND status = 'Active'
             ORDER BY bank_account_id ASC
             LIMIT 1"
        );

        return [
            'fiscal_year'        => $currentYear,
            'budget_year'        => $currentYear,
            'quarter_label'      => $quarterCode . ' ' . $currentYear,
            'quarter_total'      => (float)($qTotal->total ?? 0),
            'in_flight_count'    => (int)($inFlight->cnt ?? 0),
            'in_flight_total'    => (float)($inFlight->total ?? 0),
            'year_total'         => $yearTotalAmt,
            'budget_cap'         => $budgetCap,
            'remaining_budget'   => $remaining,
            'utilized_pct'       => $utilizedPct,
            'annual_budget'      => $budgetCap,
            'core_account'       => $coreAccount,
        ];
    }

    /**
     * Resolve the budget cap displayed on the dashboard for a fiscal year.
     *
     * Order of preference:
     *   1. Year-level row (`quarter = 'ANNUAL'`) — set from the dashboard.
     *   2. Legacy per-quarter row for the current quarter.
     *   3. Zero — no budget configured yet (e.g. a fresh fiscal year).
     *
     * @param  int         $year
     * @param  string|null $quarterCode  e.g. 'Q3'
     * @return float
     */
    public function getBudgetCap(int $year, ?string $quarterCode = null): float {
        $annual = $this->single(
            "SELECT total_cap FROM FundBudget
             WHERE fiscal_year = ? AND quarter = 'ANNUAL'
             LIMIT 1",
            [$year]
        );
        if ($annual) {
            return (float)$annual->total_cap;
        }

        if ($quarterCode !== null) {
            $quarterly = $this->single(
                "SELECT total_cap FROM FundBudget
                 WHERE fiscal_year = ? AND quarter = ?
                 LIMIT 1",
                [$year, $quarterCode]
            );
            if ($quarterly) {
                return (float)$quarterly->total_cap;
            }
        }

        return 0.0;
    }

    /**
     * Create or update the annual budget cap for a fiscal year.
     *
     * The cap may be increased (top-up), lowered, or reset to 0 to close
     * the year. Setting a future fiscal year pre-loads next year's budget.
     *
     * @param  int   $year
     * @param  float $amount
     * @param  int   $userId  NYSC administrator performing the change
     * @return void
     */
    public function setAnnualBudget(int $year, float $amount, int $userId): void {
        $pdo = Database::getInstance()->getConnection();
        $stmt = $pdo->prepare(
            "INSERT INTO FundBudget (fiscal_year, quarter, total_cap, set_by, created_at)
             VALUES (?, 'ANNUAL', ?, ?, NOW())
             ON DUPLICATE KEY UPDATE
                total_cap = VALUES(total_cap),
                set_by    = VALUES(set_by)"
        );
        $stmt->execute([$year, $amount, $userId]);
    }

    /**
     * Create a new FundAllocation and post the sender-side double entry.
     *
     * Two-phase workflow: the national ledger is debited immediately and a
     * 'NationalFundDispatched' audit marker is written, but the zone ledger is
     * credited ONLY when the zone confirms the bank receipt through
     * ZoneFundModel::confirmNationalReceipt(). This mirrors the receiving-side
     * approval pattern used by the other fund flows.
     *
     * @param  array $data
     * @return int   Created allocation_id
     * @throws Exception
     */
    public function createTransfer(array $data) {
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();

        try {
            // 1. Actor guard: an active NYSC administrator must still exist.
            $actor = $pdo->prepare(
                "SELECT 1 FROM User WHERE user_id = ? AND role = 'NYSCAdministrator'
                 AND status = 'Active' FOR UPDATE"
            );
            $actor->execute([(int) $data['authorized_by']]);
            if (!$actor->fetchColumn()) {
                throw new RuntimeException('Your administrator assignment is no longer valid.');
            }

            // 2. Source account guard: the national paying account stays active.
            $source = $pdo->prepare(
                "SELECT 1 FROM BankAccount WHERE bank_account_id = ?
                 AND owner_level = 'National' AND status = 'Active' FOR UPDATE"
            );
            $source->execute([(int) $data['source_account_id']]);
            if (!$source->fetchColumn()) {
                throw new RuntimeException('National source bank account is no longer active.');
            }

            // 3. Recipient account guard: the zone account stays verified.
            $recipient = $pdo->prepare(
                "SELECT 1 FROM BankAccount WHERE bank_account_id = ? AND owner_level = 'Zonal'
                 AND owner_id = ? AND status = 'Active' AND verification_status = 'Verified'
                 FOR UPDATE"
            );
            $recipient->execute([
                (int) ($data['recipient_account_id'] ?? 0),
                (int) $data['target_zonal_id'],
            ]);
            if (!$recipient->fetchColumn()) {
                throw new RuntimeException('Zonal recipient bank account is no longer verified and active.');
            }
            $amount = is_scalar($data['amount'] ?? null) && !is_bool($data['amount']) ? (string) $data['amount'] : '';
            if (!preg_match('/^[0-9]{1,13}(?:\.[0-9]{1,2})?$/D', $amount) || !preg_match('/[1-9]/', $amount)) {
                throw new InvalidArgumentException('Invalid allocation amount.');
            }

            // 4. Insert FundAllocation record (Processing = dispatched, awaiting receipt).
            $sqlAlloc = "INSERT INTO FundAllocation (
                            from_level,
                            from_id,
                            to_level,
                            to_id,
                            source_bank_account_id,
                            recipient_bank_account_id,
                            amount,
                            transfer_date,
                            reference_no,
                            purpose_description,
                            receipt_url,
                            status,
                            authorized_by,
                            created_at
                        ) VALUES (
                            'National',
                            NULL,
                            'Zonal',
                            ?,
                            ?,
                            ?,
                            ?,
                            ?,
                            ?,
                            ?,
                            ?,
                            ?,
                            ?,
                            NOW()
                        )";

            $stmtAlloc = $pdo->prepare($sqlAlloc);
            $stmtAlloc->execute([
                (int)$data['target_zonal_id'],
                (int)$data['source_account_id'],
                !empty($data['recipient_account_id']) ? (int)$data['recipient_account_id'] : null,
                $amount,
                $data['transfer_date'],
                $data['reference_no'],
                $data['purpose_description'],
                !empty($data['receipt_url']) ? $data['receipt_url'] : null,
                'Processing', // recipient credit is not yet posted
                (int)$data['authorized_by'],
            ]);

            $allocationId = (int)$pdo->lastInsertId();

            // 5. Fetch destination Zone name for ledger/audit descriptions.
            $stmtZone = $pdo->prepare("SELECT zonal_name FROM Zone WHERE zonal_id = ?");
            $stmtZone->execute([(int)$data['target_zonal_id']]);
            $zoneName = $stmtZone->fetchColumn() ?: ('Zone #' . $data['target_zonal_id']);

            // 6. Locate the single active National Ledger under lock.
            // Never fabricate a national opening balance when the ledger is missing.
            $stmtNat = $pdo->query(
                "SELECT ledger_id FROM Ledger WHERE owner_level = 'National'
                 AND status = 'Active' FOR UPDATE"
            );
            $nationalLedgers = $stmtNat->fetchAll(PDO::FETCH_COLUMN);
            if (count($nationalLedgers) !== 1) {
                throw new RuntimeException('A single active national ledger must be configured before allocation.');
            }
            $natLedgerId = (int) $nationalLedgers[0];

            // 7. Sender side: national Expense entry plus guarded debit.
            $stmtEntry = $pdo->prepare("INSERT INTO LedgerEntry (
                                            ledger_id,
                                            amount,
                                            type,
                                            category,
                                            description,
                                            status,
                                            date,
                                            created_by,
                                            created_at,
                                            allocation_id
                                        ) VALUES (?, ?, ?, ?, ?, 'Approved', ?, ?, NOW(), ?)");

            $stmtEntry->execute([
                $natLedgerId,
                $amount,
                'Expense',
                'Zonal Fund Allocation',
                'Disbursement to ' . $zoneName . ' (' . $data['reference_no'] . ')',
                $data['transfer_date'],
                (int)$data['authorized_by'],
                $allocationId,
            ]);

            $stmtUpdNat = $pdo->prepare(
                "UPDATE Ledger SET current_balance = current_balance - CAST(? AS DECIMAL(15,2))
                 WHERE ledger_id = ? AND status = 'Active'
                   AND current_balance >= CAST(? AS DECIMAL(15,2))"
            );
            $stmtUpdNat->execute([$amount, $natLedgerId, $amount]);
            if ($stmtUpdNat->rowCount() !== 1) {
                throw new RuntimeException('Insufficient national ledger balance.');
            }

            // 8. Dispatch marker so the zone receipt queue can find this row.
            $stmtAudit = $pdo->prepare(
                "INSERT INTO AuditLog (actor_user_id, action_type, target_entity, target_id, details)
                 VALUES (?, 'NationalFundDispatched', 'FundAllocation', ?, ?)"
            );
            $stmtAudit->execute([
                (int)$data['authorized_by'],
                $allocationId,
                'Disbursed ' . $data['amount'] . ' to ' . $zoneName
                    . ' (' . $data['reference_no'] . '); awaiting zonal receipt.',
            ]);

            // 9. The zone ledger is NOT touched here. It is credited only by
            //    ZoneFundModel::confirmNationalReceipt() after the zone verifies
            //    the bank receipt.

            $pdo->commit();

            return $allocationId;

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Generate sequential reference number:
     * TRF-YYYY-XXXX
     *
     * @return string
     */
    public function generateReferenceNumber() {
        $prefix = 'TRF';
        $year   = date('Y');
        $like   = "{$prefix}-{$year}-%";

        $last = $this->single(
            "SELECT reference_no FROM FundAllocation
             WHERE reference_no LIKE ?
             ORDER BY allocation_id DESC LIMIT 1",
            [$like]
        );

        $nextSeq = 1;
        if ($last && !empty($last->reference_no)) {
            $parts = explode('-', $last->reference_no);
            $num   = (int)end($parts);
            if ($num > 0) {
                $nextSeq = $num + 1;
            }
        }

        return "{$prefix}-{$year}-" . str_pad($nextSeq, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Fetch all active zones with formatted display names and details.
     *
     * @return array
     */
    public function getAllZones() {
        return $this->resultSet(
            "SELECT zonal_id, zonal_name, province, hub_name
             FROM Zone
             ORDER BY zonal_name ASC"
        );
    }

    /**
     * Zones that do NOT own any zonal bank account (any status).
     * Powers the "Target Zonal Office" dropdown of the Register form:
     * a zone that already has an account must not be selectable again.
     *
     * @return array
     */
    public function getZonesWithoutBankAccount() {
        return $this->resultSet(
            "SELECT z.zonal_id, z.zonal_name, z.province, z.hub_name
             FROM Zone z
             WHERE NOT EXISTS (
                 SELECT 1
                 FROM BankAccount ba
                 WHERE ba.owner_level = 'Zonal'
                   AND ba.owner_id = z.zonal_id
             )
             ORDER BY z.zonal_name ASC"
        );
    }

    /**
     * True when the zone already owns a bank account row (Active or Inactive).
     *
     * @param  int      $zoneId
     * @param  int|null $excludeAccountId  Account to ignore — the record being
     *                                     edited must not count as its own duplicate.
     * @return bool
     */
    public function zoneHasBankAccount($zoneId, $excludeAccountId = null) {
        $sql = "SELECT bank_account_id
                FROM BankAccount
                WHERE owner_level = 'Zonal'
                  AND owner_id = ?";
        $params = [(int)$zoneId];

        if (!empty($excludeAccountId)) {
            $sql .= " AND bank_account_id <> ?";
            $params[] = (int)$excludeAccountId;
        }

        $sql .= " LIMIT 1";
        return (bool)$this->single($sql, $params);
    }

    /**
     * Fetch active national disbursement bank accounts.
     *
     * @return array
     */
    public function getActiveBankAccounts() {
        return $this->resultSet(
            "SELECT bank_account_id, bank_name, branch_name, account_number, account_label, status
             FROM BankAccount
             WHERE status = 'Active'
             ORDER BY (owner_level = 'National') DESC, bank_account_id ASC"
        );
    }

    /**
     * Fetch destination ledger and entries for a zone (used by Zonal Treasurer or audit).
     *
     * @param  int $zoneId
     * @return object|null
     */
    public function getZoneLedger($zoneId) {
        return $this->single(
            "SELECT l.*, z.zonal_name, z.province
             FROM Ledger l
             JOIN Zone z ON l.owner_id = z.zonal_id
             WHERE l.owner_type = 'Zone' AND l.owner_id = ?
             LIMIT 1",
            [(int)$zoneId]
        );
    }

    /**
     * Fetch all registered zonal bank accounts.
     *
     * @return array
     */
    public function getAllZonalBankAccounts() {
        return $this->resultSet(
            "SELECT ba.*, z.zonal_name, z.province, z.hub_name
             FROM BankAccount ba
             JOIN Zone z ON ba.owner_id = z.zonal_id
             WHERE ba.owner_level = 'Zonal'
             ORDER BY z.zonal_name ASC, ba.status ASC, ba.bank_account_id DESC"
        );
    }

    /**
     * Fetch active verified recipient account for a specific zone.
     *
     * @param  int $zoneId
     * @return object|null
     */
    public function getVerifiedAccountForZone($zoneId) {
        return $this->single(
            "SELECT ba.*, z.zonal_name, z.province, z.hub_name
             FROM BankAccount ba
             JOIN Zone z ON ba.owner_id = z.zonal_id
             WHERE ba.owner_level = 'Zonal'
               AND ba.owner_id = ?
               AND ba.status = 'Active'
             LIMIT 1",
            [(int)$zoneId]
        );
    }

    /**
     * Fetch a bank account by primary key ID.
     *
     * @param  int $id
     * @return object|null
     */
    public function getBankAccountById($id) {
        return $this->single(
            "SELECT ba.*, z.zonal_name, z.province
             FROM BankAccount ba
             LEFT JOIN Zone z ON ba.owner_id = z.zonal_id
             WHERE ba.bank_account_id = ?
             LIMIT 1",
            [(int)$id]
        );
    }

    /**
     * Register a new zonal bank account.
     *
     * @param  array $data
     * @return int Created bank_account_id
     */
    public function createZonalBankAccount(array $data) {
        $sql = "INSERT INTO BankAccount (
                    owner_level,
                    owner_id,
                    bank_name,
                    branch_name,
                    account_number,
                    account_label,
                    status,
                    created_at
                ) VALUES (
                    'Zonal',
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    'Active',
                    NOW()
                )";

        $this->query($sql, [
            (int)$data['zone_id'],
            trim($data['bank_name']),
            trim($data['branch_name']),
            trim($data['account_number']),
            trim($data['account_label']),
        ]);

        return (int)Database::getInstance()->getConnection()->lastInsertId();
    }

    /**
     * Update an existing zonal bank account.
     *
     * @param  int   $id
     * @param  array $data
     * @return bool
     */
    public function updateZonalBankAccount($id, array $data) {
        $sql = "UPDATE BankAccount SET
                    owner_id = ?,
                    bank_name = ?,
                    branch_name = ?,
                    account_number = ?,
                    account_label = ?
                WHERE bank_account_id = ? AND owner_level = 'Zonal'";

        $stmt = $this->query($sql, [
            (int)$data['zone_id'],
            trim($data['bank_name']),
            trim($data['branch_name']),
            trim($data['account_number']),
            trim($data['account_label']),
            (int)$id,
        ]);

        return $stmt->rowCount() >= 0;
    }

    /**
     * Soft toggle bank account status (Active <-> Inactive). Preserves transfer history references.
     *
     * @param  int $id
     * @return bool
     */
    public function toggleAccountStatus($id) {
        $acc = $this->getBankAccountById($id);
        if (!$acc) return false;

        $newStatus = ($acc->status === 'Active') ? 'Inactive' : 'Active';
        $stmt = $this->query(
            "UPDATE BankAccount SET status = ? WHERE bank_account_id = ?",
            [$newStatus, (int)$id]
        );
        return $stmt->rowCount() > 0;
    }
}
