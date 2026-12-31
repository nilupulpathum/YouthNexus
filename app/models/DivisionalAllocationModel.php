<?php
require_once __DIR__ . "/../core/DivisionalFinancialReporting.php";

class DivisionalAllocationModel extends Model {
    public function getClubs(int $divisionId): array {
        return $this->resultSet(
            "SELECT club_id, club_name, status
             FROM Club
             WHERE division_id = ? AND status IN ('Active', 'Flagged')
             ORDER BY club_name",
            [$divisionId]
        );
    }

    public function getSourceAccount(int $divisionId) {
        return $this->single(
            "SELECT bank_account_id, bank_name, branch_name, account_number, account_label
             FROM BankAccount
             WHERE owner_level = 'Divisional' AND owner_id = ? AND status = 'Active' AND verification_status='Verified'
             ORDER BY bank_account_id ASC
             LIMIT 1",
            [$divisionId]
        );
    }

    public function getSummary(int $divisionId, int $ledgerId): array {
        $ledger = $this->single(
            'SELECT current_balance FROM Ledger WHERE ledger_id = ? LIMIT 1',
            [$ledgerId]
        );
        $pending = $this->single(
            "SELECT COUNT(*) AS total
             FROM FundAllocation fa
             INNER JOIN Club c ON fa.to_level = 'Club' AND fa.to_id = c.club_id
             WHERE fa.from_level = 'Divisional' AND fa.from_id = ?
               AND c.division_id = ? AND fa.status = 'PendingApproval'",
            [$divisionId, $divisionId]
        );

        $month = (int) date('n');
        $year = (int) date('Y');
        $quarter = (int) ceil($month / 3);
        $qStartMonth = ($quarter - 1) * 3 + 1;
        $qEndMonth = $quarter * 3;
        $quarterStart = sprintf('%04d-%02d-01', $year, $qStartMonth);
        $quarterEnd = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $year, $qEndMonth)));

        $quarterAllocated = DivisionalFinancialReporting::allocationTotals($this->resultSet(
            DivisionalFinancialReporting::allocationSql(), [$divisionId, $divisionId, $quarterStart, $quarterEnd]
        ));

        $totalAllocations = $this->single(
            "SELECT COUNT(*) AS total
             FROM FundAllocation fa
             INNER JOIN Club c ON fa.to_level = 'Club' AND fa.to_id = c.club_id
             WHERE fa.from_level = 'Divisional' AND fa.from_id = ?
               AND c.division_id = ? AND fa.status = 'Completed'",
            [$divisionId, $divisionId]
        );

        return [
            'balance' => (float) ($ledger->current_balance ?? 0),
            'quarter_allocated' => DivisionalFinancialReporting::decimal($quarterAllocated['net']),
            'quarter_label' => 'Q' . $quarter . ' ' . $year,
            'total_allocations' => (int) ($totalAllocations->total ?? 0),
            'pending' => (int) ($pending->total ?? 0),
        ];
    }

    public function getAllocationDetails(int $divisionId, int $allocationId) {
        return $this->single(
            "SELECT fa.*,
                    c.club_name,
                    c.status AS club_status,
                    ba.bank_name,
                    ba.branch_name,
                    ba.account_number,
                    ba.account_label, rb.bank_name AS recipient_bank_name, rb.branch_name AS recipient_branch_name, rb.account_number AS recipient_account_number,
                    CONCAT(u.first_name, ' ', u.last_name) AS authorized_by_name
             FROM FundAllocation fa
             INNER JOIN Club c ON fa.to_level = 'Club' AND fa.to_id = c.club_id
             LEFT JOIN BankAccount ba ON fa.source_bank_account_id = ba.bank_account_id
             LEFT JOIN BankAccount rb ON fa.recipient_bank_account_id = rb.bank_account_id
             LEFT JOIN User u ON fa.authorized_by = u.user_id
             WHERE fa.from_level = 'Divisional'
               AND fa.from_id = ?
               AND c.division_id = ?
               AND fa.allocation_id = ?
             LIMIT 1",
            [$divisionId, $divisionId, $allocationId]
        );
    }

    public function getPendingRequests(int $divisionId): array {
        return $this->resultSet(
            "SELECT fa.*, c.club_name, rb.bank_account_id AS review_account_id, rb.bank_name AS recipient_bank_name, RIGHT(rb.account_number,4) AS recipient_last4
             FROM FundAllocation fa
             INNER JOIN Club c ON fa.to_level = 'Club' AND fa.to_id = c.club_id
             LEFT JOIN BankAccount rb ON rb.bank_account_id=COALESCE(fa.recipient_bank_account_id,(SELECT b.bank_account_id FROM BankAccount b WHERE b.owner_level='Club' AND b.owner_id=c.club_id AND b.status='Active' AND b.verification_status='Verified' ORDER BY b.created_at DESC,b.bank_account_id DESC LIMIT 1)) AND rb.owner_level='Club' AND rb.owner_id=c.club_id AND rb.status='Active' AND rb.verification_status='Verified'
             WHERE fa.from_level = 'Divisional' AND fa.from_id = ?
               AND c.division_id = ? AND fa.status = 'PendingApproval'
             ORDER BY fa.created_at ASC, fa.allocation_id ASC",
            [$divisionId, $divisionId]
        );
    }

    public function getHistory(int $divisionId): array {
        return $this->resultSet(
            "SELECT fa.*, c.club_name, ba.bank_name, ba.branch_name, ba.account_number, ba.account_label,
                    CONCAT_WS(' ', u.first_name, u.last_name) AS authorized_by_name,
                    (SELECT action FROM clubfundcancellationevent WHERE allocation_id=fa.allocation_id ORDER BY event_id DESC LIMIT 1) AS cancellation_action,
                    (SELECT details FROM AuditLog WHERE target_entity='FundAllocation' AND target_id=fa.allocation_id AND action_type='ClubFundRequestRejected' ORDER BY log_id DESC LIMIT 1) AS rejection_reason
             FROM FundAllocation fa
             INNER JOIN Club c ON fa.to_level = 'Club' AND fa.to_id = c.club_id
             LEFT JOIN BankAccount ba ON ba.bank_account_id=fa.source_bank_account_id
             LEFT JOIN User u ON u.user_id=fa.authorized_by
             WHERE fa.from_level = 'Divisional' AND fa.from_id = ?
               AND c.division_id = ? AND fa.status <> 'PendingApproval'
             ORDER BY fa.transfer_date DESC, fa.allocation_id DESC",
            [$divisionId, $divisionId]
        );
    }

    public function getCategories(int $divisionId): array {
        return $this->query(
            "SELECT DISTINCT fa.fund_category
             FROM FundAllocation fa
             INNER JOIN Club c ON fa.to_level = 'Club' AND fa.to_id = c.club_id
             WHERE fa.from_level = 'Divisional' AND fa.from_id = ?
               AND c.division_id = ?
               AND fa.fund_category IS NOT NULL AND fa.fund_category <> ''
             ORDER BY fa.fund_category",
            [$divisionId, $divisionId]
        )->fetchAll(PDO::FETCH_COLUMN);
    }

    public function generateReference(): string {
        return 'DFA-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(8)));
    }

    public function createAllocation(int $divisionId, int $ledgerId, int $userId, array $data): int {
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();

        try {
            if (!$this->single("SELECT user_id FROM User WHERE user_id=? AND role='DivisionalTreasurer' AND division_id=? AND status='Active' FOR UPDATE", [$userId,$divisionId])) throw new RuntimeException('Your division assignment is no longer valid.');
            $club = $this->lockClub($pdo, $divisionId, (int) $data['club_id']);
            $account = $this->lockSourceAccount($pdo, $divisionId, (int) $data['bank_account_id']);
            $recipient = $this->lockRecipientAccount($pdo, (int)$club->club_id, (int)$data['recipient_bank_account_id']);
            $sourceLedger = $this->lockSourceLedger($pdo, $ledgerId, $divisionId);
            $amount = (string) $data['amount'];
            if ($this->amountCents((string)$sourceLedger->current_balance) < $this->amountCents($amount) || $this->amountCents($amount) <= 0) {
                throw new RuntimeException('The division ledger does not have enough funds for this allocation.');
            }

            $reference = (string)$data['reference_no'];
            if (!preg_match('/^DFA-[0-9]{4}-[A-F0-9]{16}$/D',$reference)) throw new InvalidArgumentException('Invalid allocation reference.');
            $insert = $pdo->prepare(
                "INSERT INTO FundAllocation
                    (from_level, from_id, to_level, to_id, source_bank_account_id, recipient_bank_account_id, amount,
                     fund_category, transfer_date, reference_no, disbursement_method,
                     purpose_description, status, authorized_by, created_at)
                 VALUES ('Divisional', ?, 'Club', ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Processing', ?, NOW())"
            );
            $insert->execute([
                $divisionId,
                $club->club_id,
                $account->bank_account_id,
                $recipient->bank_account_id,
                $amount,
                $data['fund_category'],
                $data['transfer_date'],
                $reference,
                $data['disbursement_method'],
                $data['purpose_description'],
                $userId,
            ]);
            $allocationId = (int) $pdo->lastInsertId();
            $this->postLedgerDispatch($pdo, $ledgerId, $club, $allocationId, $reference, $amount, $data, $userId);
            (new ClubFundReconciliationModel())->recordInitial($allocationId,$userId,$divisionId,$data['payment']);
            $this->completeClubAllocation($pdo, $allocationId, (int)$club->club_id, $userId, $amount, $data['payment'], $reference, $data['fund_category'], $data['transfer_date']);
            $pdo->commit();
            return $allocationId;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function approveRequest(int $divisionId, int $ledgerId, int $requestId, int $userId, int $recipientId, array $payment): void {
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();

        try {
            if (!$this->single("SELECT user_id FROM User WHERE user_id=? AND role='DivisionalTreasurer' AND division_id=? AND status='Active' FOR UPDATE", [$userId,$divisionId])) throw new RuntimeException('Your division assignment is no longer valid.');
            $request = $this->lockRequest($pdo, $divisionId, $requestId);
            $club = $this->lockClub($pdo, $divisionId, (int) $request->to_id);
            $this->lockSourceAccount($pdo, $divisionId, (int) $request->source_bank_account_id);
            if ($recipientId < 1 || ($request->recipient_bank_account_id !== null && (int)$request->recipient_bank_account_id !== $recipientId)) throw new RuntimeException('An active verified recipient account is required.');
            $recipient = $this->lockRecipientAccount($pdo, (int)$club->club_id, $recipientId);
            $sourceLedger = $this->lockSourceLedger($pdo, $ledgerId, $divisionId);
            if ($this->amountCents((string)$sourceLedger->current_balance) < $this->amountCents((string)$request->amount) || $this->amountCents((string)$request->amount) <= 0) {
                throw new RuntimeException('The division ledger does not have enough funds for this allocation.');
            }

            $update = $pdo->prepare(
                "UPDATE FundAllocation
                 SET status = 'Processing', authorized_by = ?, transfer_date = ?, recipient_bank_account_id = ?, disbursement_method = ?
                 WHERE allocation_id = ? AND status = 'PendingApproval'"
            );
            $update->execute([$userId, $payment['date'], $recipient->bank_account_id, $payment['method'], $requestId]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('This fund request has already been reviewed.');
            }

            $data = [
                'fund_category' => $request->fund_category ?: 'Club Allocation',
                'purpose_description' => $request->purpose_description,
                'transfer_date' => $payment['date'],
            ];
            $this->postLedgerDispatch(
                $pdo,
                $ledgerId,
                $club,
                $requestId,
                $request->reference_no,
                (string) $request->amount,
                $data,
                $userId
            );
            (new ClubFundReconciliationModel())->recordInitial($requestId,$userId,$divisionId,$payment);
            $this->completeClubAllocation($pdo, $requestId, (int)$club->club_id, $userId, (string)$request->amount, $payment, $request->reference_no, $data['fund_category'], $payment['date']);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function rejectRequest(int $divisionId, int $requestId, int $userId, string $reason): void {
        $reason = trim($reason);
        if ($reason === '' || strlen($reason) > 500) throw new InvalidArgumentException('Enter a rejection reason (maximum 500 bytes).');
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            if (!$this->single("SELECT user_id FROM User WHERE user_id=? AND role='DivisionalTreasurer' AND division_id=? AND status='Active' FOR UPDATE", [$userId,$divisionId])) throw new RuntimeException('Your division assignment is no longer valid.');
            $this->lockRequest($pdo, $divisionId, $requestId);
            $update = $pdo->prepare(
                "UPDATE FundAllocation SET status = 'Rejected', authorized_by = ?
                 WHERE allocation_id = ? AND status = 'PendingApproval'"
            );
            $update->execute([$userId, $requestId]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('This fund request has already been reviewed.');
            }
            $this->auditFund($userId, 'ClubFundRequestRejected', $requestId, $reason);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function lockClub(PDO $pdo, int $divisionId, int $clubId) {
        $statement = $pdo->prepare(
            "SELECT club_id, club_name FROM Club
             WHERE club_id = ? AND division_id = ? AND status IN ('Active', 'Flagged')
             FOR UPDATE"
        );
        $statement->execute([$clubId, $divisionId]);
        $club = $statement->fetch();
        if (!$club) {
            throw new RuntimeException('Select an eligible club from your division.');
        }
        return $club;
    }

    private function lockSourceAccount(PDO $pdo, int $divisionId, int $accountId) {
        $statement = $pdo->prepare(
            "SELECT bank_account_id FROM BankAccount
             WHERE bank_account_id = ? AND owner_level = 'Divisional'
               AND owner_id = ? AND status = 'Active' AND verification_status='Verified'
             FOR UPDATE"
        );
        $statement->execute([$accountId, $divisionId]);
        $account = $statement->fetch();
        if (!$account) {
            throw new RuntimeException('The division bank account is not available.');
        }
        return $account;
    }

    private function lockSourceLedger(PDO $pdo, int $ledgerId, int $divisionId) {
        $statement = $pdo->prepare(
            "SELECT ledger_id, current_balance FROM Ledger
             WHERE ledger_id = ? AND owner_type = 'Division' AND owner_level='Divisional' AND owner_id = ? AND status = 'Active'
             FOR UPDATE"
        );
        $statement->execute([$ledgerId, $divisionId]);
        $ledger = $statement->fetch();
        if (!$ledger) {
            throw new RuntimeException('The division ledger is not active.');
        }
        return $ledger;
    }

    private function lockRequest(PDO $pdo, int $divisionId, int $requestId) {
        $statement = $pdo->prepare(
            "SELECT fa.*
             FROM FundAllocation fa
             INNER JOIN Club c ON fa.to_level = 'Club' AND fa.to_id = c.club_id
             WHERE fa.allocation_id = ? AND fa.from_level = 'Divisional'
               AND fa.from_id = ? AND c.division_id = ? AND fa.status = 'PendingApproval'
             FOR UPDATE"
        );
        $statement->execute([$requestId, $divisionId, $divisionId]);
        $request = $statement->fetch();
        if (!$request) {
            throw new RuntimeException('This fund request is no longer pending.');
        }
        return $request;
    }

    private function amountCents(string $value): int {
        if (!preg_match('/^(-?)([0-9]{1,13})(?:\.([0-9]{1,2}))?$/D',$value,$m)) throw new InvalidArgumentException('Invalid money amount.');
        return ($m[1]==='-'?-1:1)*((int)$m[2]*100+(int)str_pad($m[3]??'',2,'0'));
    }

    private function lockRecipientAccount(PDO $pdo, int $clubId, int $accountId): object {
        $sql = "SELECT bank_account_id FROM BankAccount WHERE owner_level='Club' AND owner_id=? AND status='Active' AND verification_status='Verified'";
        $args = [$clubId];
        if ($accountId > 0) {
            $sql .= ' AND bank_account_id=?';
            $args[] = $accountId;
        }
        $row = $this->single($sql . ' ORDER BY created_at DESC,bank_account_id DESC LIMIT 1 FOR UPDATE', $args);
        if (!$row) throw new RuntimeException('An active verified recipient account is required.');
        return $row;
    }

    private function auditFund(int $userId, string $action, int $allocationId, string $details): void {
        $this->query("INSERT INTO AuditLog (actor_user_id,action_type,target_entity,target_id,details) VALUES (?,?,'FundAllocation',?,?)", [$userId,$action,$allocationId,$details]);
    }

    private function postLedgerDispatch(PDO $pdo, int $sourceLedgerId, object $club, int $allocationId, string $reference, string $amount, array $data, int $userId): void {
        $this->query("INSERT INTO LedgerEntry (ledger_id,amount,type,category,description,status,reconciled,created_by,date,created_at,allocation_id) VALUES (?,?,'Expense',?,?,'Approved',0,?,?,NOW(),?)", [$sourceLedgerId,$amount,$data['fund_category'] ?: 'Club Allocation','Allocation to '.$club->club_name.' ('.$reference.') - '.$data['purpose_description'],$userId,$data['transfer_date'],$allocationId]);
        if ($this->query("UPDATE Ledger SET current_balance=current_balance-CAST(? AS DECIMAL(15,2)) WHERE ledger_id=? AND status='Active' AND current_balance>=CAST(? AS DECIMAL(15,2))", [$amount,$sourceLedgerId,$amount])->rowCount() !== 1) throw new RuntimeException('The division balance could not be updated.');
        $this->auditFund($userId,'ClubFundDispatched',$allocationId,'Approved amount committed in division ledger.');
    }

    // Called only from a new allocation transaction, after sender payment evidence is recorded.
    private function completeClubAllocation(PDO $pdo, int $id, int $club, int $user, string $amount, array $payment, string $reference, string $category, string $date): void {
        if ($this->amountCents((string)$payment['amount']) !== $this->amountCents($amount)) throw new InvalidArgumentException('Record the full allocation amount; partial payments require the legacy workflow.');
        $ledger = $this->single("SELECT ledger_id,owner_level,status FROM Ledger WHERE owner_type='Club' AND owner_id=? FOR UPDATE", [$club]);
        if (!$ledger) {
            $this->query("INSERT INTO Ledger (owner_type,owner_level,owner_id,current_balance,status) VALUES ('Club','Club',?,0,'Active')", [$club]);
            $ledgerId = (int)$pdo->lastInsertId();
        } else {
            if ($ledger->status !== 'Active' || $ledger->owner_level !== 'Club') throw new RuntimeException('An active club ledger is required.');
            $ledgerId = (int)$ledger->ledger_id;
        }
        $this->query("INSERT INTO LedgerEntry (ledger_id,amount,type,category,description,status,reconciled,created_by,date,allocation_id) VALUES (?,?,'Income',?,?,'Approved',0,?,?,?)", [$ledgerId,$amount,$category,'Allocation from division ('.$reference.')',$user,$date,$id]);
        if ($this->query("UPDATE Ledger SET current_balance=current_balance+CAST(? AS DECIMAL(15,2)) WHERE ledger_id=? AND status='Active'", [$amount,$ledgerId])->rowCount() !== 1 || $this->query("UPDATE FundAllocation SET status='Completed' WHERE allocation_id=? AND status='Processing'", [$id])->rowCount() !== 1) throw new RuntimeException('Unable to complete allocation.');
        $this->auditFund($user,'ClubFundTransferred',$id,'Both ledgers posted atomically; no recipient receipt recorded.');
    }

    public function incomingHistory(int $divisionId): array {
        return $this->resultSet("SELECT f.*, z.zonal_name, (SELECT MAX(a.timestamp) FROM AuditLog a WHERE a.target_entity='FundAllocation' AND a.target_id=f.allocation_id AND a.action_type='DivisionFundReceived') AS received_at FROM FundAllocation f JOIN Division d ON d.division_id=f.to_id AND d.zonal_id=f.from_id JOIN Zone z ON z.zonal_id=f.from_id WHERE f.from_level='Zonal' AND f.to_level='Divisional' AND f.to_id=? AND f.status='Completed' ORDER BY f.transfer_date DESC,f.allocation_id DESC", [$divisionId]);
    }

    public function getAllClubBankAccounts(int $divisionId): array {
        return $this->query(
            "SELECT ba.*, c.club_name, c.club_code, d.division_name
             FROM BankAccount ba
             INNER JOIN Club c ON c.club_id = ba.owner_id
             INNER JOIN Division d ON d.division_id = c.division_id
             WHERE ba.owner_level = 'Club' AND c.division_id = ?
             ORDER BY c.club_name ASC, ba.created_at DESC",
            [$divisionId]
        )->fetchAll(PDO::FETCH_OBJ);
    }

    public function getVerifiedAccountForClub(int $clubId): ?object {
        $res = $this->query(
            "SELECT ba.*, c.club_name, c.club_code
             FROM BankAccount ba
             INNER JOIN Club c ON c.club_id = ba.owner_id
             WHERE ba.owner_level = 'Club' AND ba.owner_id = ? AND ba.status = 'Active' AND ba.verification_status = 'Verified'
             ORDER BY ba.created_at DESC, ba.bank_account_id DESC
             LIMIT 1",
            [$clubId]
        )->fetch(PDO::FETCH_OBJ);
        return $res ?: null;
    }

    public function getAllClubVerifiedAccounts(int $divisionId): array {
        $rows = $this->query(
            "SELECT ba.*, c.club_name, c.club_code
             FROM BankAccount ba
             INNER JOIN Club c ON c.club_id = ba.owner_id
             WHERE ba.owner_level = 'Club' AND c.division_id = ? AND ba.status = 'Active' AND ba.verification_status = 'Verified'
             ORDER BY ba.created_at DESC, ba.bank_account_id DESC",
            [$divisionId]
        )->fetchAll(PDO::FETCH_OBJ);
        $result = [];
        foreach ($rows as $r) {
            if (!isset($result[$r->owner_id])) {
                $clean = preg_replace('/[^\d]/', '', $r->account_number);
                $masked = strlen($clean) >= 4 ? '****-' . substr($clean, -4) : '****-' . substr($r->account_number, -4);
                $result[$r->owner_id] = [
                    'bank_account_id' => (int)$r->bank_account_id,
                    'bank_name'       => $r->bank_name,
                    'branch_name'     => $r->branch_name,
                                        'masked_account'  => $masked,
                    'account_label'   => $r->account_label,
                    'status'          => $r->status,
                    'club_name'       => $r->club_name,
                ];
            }
        }
        return $result;
    }

    public function getBankAccountById(int $bankAccountId): ?object {
        $res = $this->query(
            "SELECT ba.*, c.club_name, c.club_code, c.division_id
             FROM BankAccount ba
             LEFT JOIN Club c ON c.club_id = ba.owner_id
             WHERE ba.bank_account_id = ?
             LIMIT 1",
            [$bankAccountId]
        )->fetch(PDO::FETCH_OBJ);
        return $res ?: null;
    }

    public function createClubBankAccount(array $data): int {
        $pdo = Database::getInstance()->getConnection();
        $stmt = $pdo->prepare(
            "INSERT INTO BankAccount 
                (owner_level, owner_id, bank_name, branch_name, account_number, account_label, gateway_type, verification_status, status, created_at)
             VALUES ('Club', ?, ?, ?, ?, ?, 'RTGS', 'Verified', 'Active', NOW())"
        );
        $stmt->execute([
            $data['club_id'],
            $data['bank_name'],
            $data['branch_name'],
            $data['account_number'],
            $data['account_label']
        ]);
        return (int)$pdo->lastInsertId();
    }

    public function updateClubBankAccount(int $bankAccountId, array $data): bool {
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $account = $this->single("SELECT * FROM BankAccount WHERE bank_account_id=? AND owner_level='Club' AND owner_id=? FOR UPDATE", [$bankAccountId,$data['club_id']]);
            if (!$account) throw new RuntimeException('Bank account not found.');
            if ($this->single("SELECT allocation_id FROM FundAllocation WHERE source_bank_account_id=? OR recipient_bank_account_id=? LIMIT 1 FOR UPDATE",[$bankAccountId,$bankAccountId])) throw new RuntimeException('Register a new account instead of editing a transfer-linked account.');
            $this->query("UPDATE BankAccount SET bank_name=?,branch_name=?,account_number=?,account_label=? WHERE bank_account_id=?",[$data['bank_name'],$data['branch_name'],$data['account_number'],$data['account_label'],$bankAccountId]);
            $pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public function toggleAccountStatus(int $bankAccountId): bool {
        $stmt = $this->query(
            "UPDATE BankAccount
             SET status = CASE WHEN status = 'Active' THEN 'Inactive' ELSE 'Active' END
             WHERE bank_account_id = ? AND owner_level = 'Club'",
            [$bankAccountId]
        );
        return $stmt->rowCount() > 0;
    }
}
