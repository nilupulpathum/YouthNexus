<?php
require_once __DIR__ . '/../core/ClubFinanceAuditRules.php';
require_once __DIR__ . '/../core/FinanceReceipt.php';

/** Independent club audit snapshots. No writes to Ledger, LedgerEntry, VoidRequest or legacy Audit. */
class ClubFinanceAuditModel extends Model {
    private function pdo(): PDO {
        return Database::getInstance()->getConnection();
    }

    private function executeQuery(PDO $pdo, string $sql, array $args = []): PDOStatement {
        $s = $pdo->prepare($sql);
        $s->execute($args);
        return $s;
    }

    private function inTransaction(callable $f) {
        $pdo = $this->pdo();
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->beginTransaction();
        try {
            $r = $f($pdo);
            $pdo->commit();
            return $r;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private function actor(PDO $pdo, int $user, int $division, string $role, bool $lock = false): void {
        if (!in_array($role, ['DivisionalTreasurer', 'DivisionalCoordinator'], true) || !$this->executeQuery($pdo, "SELECT user_id FROM User WHERE user_id=? AND division_id=? AND role=? AND status='Active'" . ($lock?' FOR UPDATE': ''), [$user, $division, $role])->fetchColumn()) throw new RuntimeException('Access denied.');
    }

    private function header(PDO $pdo, int $division, int $id, bool $lock = false): object {
        $h = $this->executeQuery($pdo, "SELECT a.*,c.club_name,d.division_name,CONCAT_WS(' ',t.first_name,t.last_name) AS treasurer_name,CONCAT_WS(' ',s.first_name,s.last_name) AS submitter_name,CONCAT_WS(' ',r.first_name,r.last_name) AS coordinator_name FROM clubaudit a JOIN Club c ON c.club_id=a.club_id AND c.division_id=a.division_id JOIN Division d ON d.division_id=a.division_id JOIN User t ON t.user_id=a.created_by LEFT JOIN User s ON s.user_id=a.submitted_by LEFT JOIN User r ON r.user_id=a.completed_by WHERE a.audit_id=? AND a.division_id=?" . ($lock?' FOR UPDATE': ''), [$id, $division])->fetch();
        if (!$h) throw new RuntimeException('Audit not found in your division.');
        return $h;
    }

    private function visible(object $h, string $role): void {
        if ($role === 'DivisionalCoordinator' && $h->submitted_at === null) throw new RuntimeException('Unsubmitted audits are not available for review.');
    }

    private function editable(object $h): void {
        if (!ClubFinanceAuditRules::editable($h->status)) throw new RuntimeException('This audit is locked against editing.');
    }

    private function version(object $h, int $v): void {
        if ((int) $h->version !== $v) throw new RuntimeException('This page is out of date. Reload the audit and try again.');
    }

    private function independent(object $h, int $user): void {
        if ((int) $h->created_by === $user || (int) $h->submitted_by === $user || $this->executeQuery($this->pdo(), "SELECT 1 FROM clubauditentrynote WHERE audit_id=? AND actor_id=? AND actor_role='DivisionalTreasurer' LIMIT 1", [$h->audit_id, $user])->fetchColumn()) throw new RuntimeException('Independent review requires a different officer.');
    }

    private function bump(PDO $pdo, object $h): void {
        $this->executeQuery($pdo, 'UPDATE clubaudit SET version=version+1 WHERE audit_id=?', [$h->audit_id]);
    }

    private function item(PDO $pdo, object $h, int $item): object {
        $r = $this->executeQuery($pdo, 'SELECT review_id,entry_id,ledger_amount,entry_status,receipt_amount,review_status,reviewed_by,coordinator_status,evidence_hash FROM clubauditentryreview WHERE review_id=? AND audit_id=? AND revision=? FOR UPDATE', [$item, $h->audit_id, $h->revision])->fetch();
        if (!$r) throw new RuntimeException('Entry not found in the current audit revision.');
        return $r;
    }

    private function log(PDO $pdo, object $h, int $actor, string $role, string $action, ?int $item = null, ?string $note = null, ?array $data = null): void {
        $this->executeQuery($pdo, 'INSERT INTO clubauditentrynote (audit_id,review_id,revision,actor_id,actor_role,action,note,details,created_at) VALUES (?,?,?,?,?,?,?,?,NOW())', [$h->audit_id, $item, $h->revision, $actor, $role, $action, $note, $data === null?null: json_encode($data, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
    }

    private function ledger(PDO $pdo, int $division, int $club, bool $lock): object {
        $r = $this->executeQuery($pdo, "SELECT c.club_id,l.ledger_id,l.current_balance FROM Club c JOIN Ledger l ON l.owner_type='Club' AND l.owner_id=c.club_id WHERE c.club_id=? AND c.division_id=? AND c.status IN ('Active','Flagged') AND l.status='Active'" . ($lock?' FOR UPDATE': ''), [$club, $division])->fetch();
        if (!$r) throw new RuntimeException('Select an eligible club with an active ledger in your division.');
        return $r;
    }

    private function receipt(?string $url): array {
        $path = FinanceReceiptStorage::resolvePath($url);
        if (!$path) return [null, null, null];
        // Read once, hash the actual bytes and store the same bytes in a protected DB snapshot.
        $root = realpath(__DIR__ . '/../../public/uploads/ledger-receipts');
        $real = realpath($path);
        if (!$root || !$real || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) return [null, null, null];
        $data = @file_get_contents($real, false, null, 0, 5242881);
        if ($data === false || $data === '' || strlen($data) > 5242880) return [null, null, null];
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($data);
        if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) return [null, null, null];
        return [$mime, hash('sha256', $data), $data];
    }
    /** Current as-of-period-end book basis, not an independently confirmed bank balance. */
    private function source(PDO $pdo, int $division, int $club, int $ledger, string $start, string $end, bool $lock, ?callable $store = null): array {
        $l = $this->ledger($pdo, $division, $club, $lock);
        if ((int) $l->ledger_id !== $ledger) throw new RuntimeException('Club ledger changed.');
        $entries = $this->executeQuery($pdo, 'SELECT * FROM LedgerEntry FORCE INDEX (idx_ledger_entry_ledger) WHERE ledger_id=? AND date<=? ORDER BY entry_id' . ($lock?' FOR UPDATE': ''), [$ledger, $end])->fetchAll();
        $hash = hash_init('sha256');
        $opening = 0;
        $income = 0;
        $expense = 0;
        $count = 0;
        foreach ($entries as $entry) {
            $data = (array) $entry;
            $c = DivisionalFinancialReporting::cents((string) $entry->amount);
            if ($c < 0) throw new RuntimeException('Negative ledger posting requires manual review outside this audit.');
            if ($entry->status === 'Approved') {
                if ($entry->date < $start) $opening = DivisionalFinancialReporting::add($opening, $entry->type === 'Income'?$c: -$c);
                elseif ($entry->type === 'Income') $income = DivisionalFinancialReporting::add($income, $c);
                else $expense = DivisionalFinancialReporting::add($expense, $c);
            }
            if ($entry->date < $start) {
                hash_update($hash, serialize($data));
                continue;
            }
            $allocation = null;
            if ($entry->allocation_id !== null) $allocation = $this->executeQuery($pdo, "SELECT reference_no,receipt_url,amount,status FROM FundAllocation WHERE allocation_id=? AND to_level='Club' AND to_id=?" . ($lock?' FOR UPDATE': ''), [$entry->allocation_id, $club])->fetch()?: null;
            // A direct allocation credit may have no entry attachment; its linked allocation evidence is labelled separately.
            $url = $entry->attachment_url?: ($allocation->receipt_url ?? null);
            [$mime, $digest, $bytes] = $this->receipt($url);
            $evidenceSource = $entry->attachment_url?'Ledger attachment': ($allocation && $allocation->receipt_url?'Linked fund allocation': 'None');
            if ($allocation && !$entry->attachment_url) {
                $payments = $this->executeQuery($pdo, "SELECT event_id,event_type,amount,bank_reference,bank_date,evidence_mime,evidence_hash,evidence_size FROM clubfundreconciliation WHERE allocation_id=? AND event_type IN ('Payment','Supplement','Correction') ORDER BY event_id" . ($lock?' FOR UPDATE': ''), [$entry->allocation_id])->fetchAll();
                $data['payment_events'] = $payments;
                // Direct posting normally has a single sender payment document; do not select an arbitrary receipt from a multi-payment legacy allocation.
                if ($digest === null && count($payments) === 1 && $payments[0]->event_type === 'Payment') {
                    $payment = $payments[0];
                    $candidate = $this->executeQuery($pdo, 'SELECT evidence_data FROM clubfundreconciliation WHERE event_id=?' . ($lock?' FOR UPDATE': ''), [$payment->event_id])->fetchColumn();
                    if (is_string($candidate) && strlen($candidate) > 0 && strlen($candidate) <= 5242880 && strlen($candidate) === (int) $payment->evidence_size && in_array($payment->evidence_mime, ['application/pdf', 'image/jpeg', 'image/png'], true) && hash_equals((string) $payment->evidence_hash, hash('sha256', $candidate)) && (new finfo(FILEINFO_MIME_TYPE))->buffer($candidate) === $payment->evidence_mime) {
                        $mime = $payment->evidence_mime;
                        $digest = $payment->evidence_hash;
                        $bytes = $candidate;
                        $evidenceSource = 'Sender payment evidence (not recipient receipt)';
                    }
                }
            }
            $data['reference_no'] = $allocation->reference_no ?? ('LDG-' . str_pad((string) $entry->entry_id, 4, '0', STR_PAD_LEFT));
            $data['allocation'] = $allocation;
            $data['evidence_source'] = $evidenceSource;
            $data['evidence_hash'] = $digest;
            $data['void_decisions'] = $this->executeQuery($pdo, "SELECT v.*,CONCAT_WS(' ',u.first_name,u.last_name) AS decided_name FROM VoidRequest v LEFT JOIN User u ON u.user_id=v.decided_by WHERE v.entry_id=? AND v.scope_direction='ClubToDivision' ORDER BY v.void_request_id" . ($lock?' FOR UPDATE': ''), [$entry->entry_id])->fetchAll();
            hash_update($hash, serialize($data));
            $count++;
            if ($store) $store($entry, $data, $mime, $digest, $bytes);
        }
        $close = DivisionalFinancialReporting::add(DivisionalFinancialReporting::add($opening, $income), -$expense);
        return ['hash' => hash_final($hash), 'opening' => ClubFinanceAuditRules::decimal($opening), 'income' => ClubFinanceAuditRules::decimal($income), 'expense' => ClubFinanceAuditRules::decimal($expense), 'closing' => ClubFinanceAuditRules::decimal($close), 'count' => $count];
    }

    private function snapshot(PDO $pdo, object $h): void {
        $s = $this->source($pdo, (int) $h->division_id, (int) $h->club_id, (int) $h->ledger_id, $h->period_start, $h->period_end, true, function ($e, $data, $mime, $hash, $bytes) use ($pdo, $h) {
            $this->executeQuery($pdo, "INSERT INTO clubauditentryreview (audit_id,revision,entry_id,snapshot_json,ledger_amount,entry_status,entry_type,evidence_mime,evidence_hash,evidence_blob,review_status,coordinator_status) VALUES (?,?,?,?,?,?,?,?,?,?,'Unverified','Pending')", [$h->audit_id, $h->revision, $e->entry_id, json_encode($data, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE), $e->amount, $e->status, $e->type, $mime, $hash, $bytes]);
        });
        $this->executeQuery($pdo, 'UPDATE clubaudit SET source_hash=?,opening_balance=?,total_income=?,total_expenses=?,closing_balance=? WHERE audit_id=?', [$s['hash'], $s['opening'], $s['income'], $s['expense'], $s['closing'], $h->audit_id]);
    }

    private function fresh(PDO $pdo, object $h): void {
        $s = $this->source($pdo, (int) $h->division_id, (int) $h->club_id, (int) $h->ledger_id, $h->period_start, $h->period_end, true);
        if (!hash_equals($h->source_hash, $s['hash'])) throw new RuntimeException('Ledger or receipt evidence changed. Return for correction if submitted, then refresh the snapshot and verify again.');
    }

    public function listing(int $user, int $division, string $role): array {
        $pdo = $this->pdo();
        $this->actor($pdo, $user, $division, $role);
        $co = $role === 'DivisionalCoordinator';
        $rows = $this->executeQuery($pdo, "SELECT a.*,c.club_name,(SELECT COUNT(*) FROM clubauditentryreview e WHERE e.audit_id=a.audit_id AND e.revision=a.revision AND e.entry_status='Approved') AS item_count,(SELECT COUNT(*) FROM clubauditentryreview e WHERE e.audit_id=a.audit_id AND e.revision=a.revision AND e.entry_status='Approved' AND e.review_status IN ('Mismatch','MissingReceipt')) AS findings FROM clubaudit a JOIN Club c ON c.club_id=a.club_id AND c.division_id=a.division_id WHERE a.division_id=?" . ($co?' AND a.submitted_at IS NOT NULL': '') . ' ORDER BY a.audit_id DESC', [$division])->fetchAll();
        $clubs = $co?[]: $this->executeQuery($pdo, "SELECT c.club_id,c.club_name,l.current_balance,(SELECT a.audit_id FROM clubaudit a WHERE a.club_id=c.club_id AND a.division_id=c.division_id ORDER BY a.audit_id DESC LIMIT 1) AS latest_audit,(SELECT a.status FROM clubaudit a WHERE a.club_id=c.club_id AND a.division_id=c.division_id ORDER BY a.audit_id DESC LIMIT 1) AS latest_status FROM Club c JOIN Ledger l ON l.owner_type='Club' AND l.owner_id=c.club_id AND l.status='Active' WHERE c.division_id=? AND c.status IN ('Active','Flagged') ORDER BY c.club_name", [$division])->fetchAll();
        $legacy = $this->executeQuery($pdo, "SELECT a.audit_id,a.audit_status,a.period_start,a.period_end,c.club_name FROM Audit a JOIN Club c ON a.scope_level='Club' AND a.scope_id=c.club_id WHERE c.division_id=? ORDER BY a.audit_id DESC", [$division])->fetchAll();
        return ['audits' => $rows, 'clubs' => $clubs, 'legacy' => $legacy];
    }

    public function detail(int $user, int $division, string $role, int $id, ?int $revision = null, bool $includeFollowups = true): array {
        return $this->inTransaction(function ($pdo) use ($user, $division, $role, $id, $revision, $includeFollowups) {
            $this->actor($pdo, $user, $division, $role);
            $h = $this->header($pdo, $division, $id);
            $this->visible($h, $role);
            $rev = $revision ?? (int) $h->revision;
            if ($rev < 1 || $rev > (int) $h->revision) throw new RuntimeException('Unknown audit revision.');
            // Returned reports are visible, but current unsubmitted changes are not an independent final review.
            $items = $this->executeQuery($pdo, 'SELECT review_id,audit_id,revision,entry_id,snapshot_json,ledger_amount,entry_status,entry_type,evidence_mime,evidence_hash,receipt_amount,review_status,reviewed_by,reviewed_at,coordinator_status,coordinator_by,coordinator_at FROM clubauditentryreview WHERE audit_id=? AND revision=? ORDER BY entry_id', [$id, $rev])->fetchAll();
            foreach ($items as $r) $r->snapshot = json_decode($r->snapshot_json, false, 512, JSON_THROW_ON_ERROR);
            $logs = $this->executeQuery($pdo, "SELECT n.*,e.entry_id,CONCAT_WS(' ',u.first_name,u.last_name) AS officer FROM clubauditentrynote n JOIN User u ON u.user_id=n.actor_id LEFT JOIN clubauditentryreview e ON e.review_id=n.review_id AND e.audit_id=n.audit_id WHERE n.audit_id=? ORDER BY n.note_id DESC", [$id])->fetchAll();
            $stale = false;
            if ($h->status !== 'Completed' && $h->status !== 'Cancelled') {
                try {
                    $s = $this->source($pdo, $division, (int) $h->club_id, (int) $h->ledger_id, $h->period_start, $h->period_end, false);
                    $stale = !hash_equals($h->source_hash, $s['hash']);
                } catch (RuntimeException $e) {
                    $stale = true;
                }
            }
            $summary = ['opening' => $h->opening_balance, 'income' => $h->total_income, 'expenses' => $h->total_expenses, 'closing' => $h->closing_balance];
            if ($rev !== (int) $h->revision) {
                foreach ($logs as $event) if ((int) $event->revision === $rev && in_array($event->action, ['Snapshot superseded', 'Returned for correction'], true)) {
                    $old = json_decode($event->details, true, 512, JSON_THROW_ON_ERROR);
                    $summary = array_intersect_key($old, $summary);
                    break;
                }
            }
            $followupEvents = array_values(array_filter($logs, fn($n) => $n->action === 'Ledger replacement linked'));
            $logs = array_values(array_filter($logs, fn($n) => $n->action !== 'Ledger replacement linked' && (int) $n->revision <= $rev));
            $followups = $includeFollowups && $h->status === 'Completed' && $rev === (int) $h->revision?$this->followupState($pdo, $h, $items, $followupEvents): [];
            return ['audit' => $h, 'items' => $items, 'logs' => $logs, 'revision' => $rev, 'stale' => $stale, 'summary' => $summary, 'followups' => $followups];
        });
    }

    public function create(int $user, int $division, int $club, string $start, string $end): int {
        $start = QuantityInspectionRules::date($start);
        $end = QuantityInspectionRules::date($end);
        if ($start > $end) throw new InvalidArgumentException('Invalid audit period.');
        return $this->inTransaction(function ($pdo) use ($user, $division, $club, $start, $end) {
            $this->actor($pdo, $user, $division, 'DivisionalTreasurer', true);
            $l = $this->ledger($pdo, $division, $club, true);
            if ($this->executeQuery($pdo, 'SELECT audit_id FROM clubaudit WHERE active_club_id=? FOR UPDATE', [$club])->fetchColumn()) throw new RuntimeException('This club already has an open audit.');
            $this->executeQuery($pdo, "INSERT INTO clubaudit (club_id,division_id,ledger_id,active_club_id,period_start,period_end,status,revision,version,source_hash,opening_balance,total_income,total_expenses,closing_balance,created_by,created_at) VALUES (?,?,?,?,?,?,'InProgress',1,0,'',0,0,0,0,?,NOW())", [$club, $division, $l->ledger_id, $club, $start, $end, $user]);
            $id = (int) $pdo->lastInsertId();
            $h = $this->header($pdo, $division, $id, true);
            $this->snapshot($pdo, $h);
            $this->log($pdo, $h, $user, 'DivisionalTreasurer', 'Audit created');
            return $id;
        });
    }

    public function reviewEntry(int $user, int $division, int $id, int $item, int $version, $amount, bool $missing, $note): void {
        $this->inTransaction(function ($pdo) use ($user, $division, $id, $item, $version, $amount, $missing, $note) {
            $this->actor($pdo, $user, $division, 'DivisionalTreasurer', true);
            $h = $this->header($pdo, $division, $id, true);
            $this->editable($h);
            $this->version($h, $version);
            $this->fresh($pdo, $h);
            $r = $this->item($pdo, $h, $item);
            if ($r->entry_status !== 'Approved') throw new RuntimeException('Only approved ledger entries can be verified.');
            $v = ClubFinanceAuditRules::review($r->ledger_amount, $amount, $missing, $r->evidence_hash !== null, $note);
            $this->executeQuery($pdo, "UPDATE clubauditentryreview SET receipt_amount=?,review_status=?,reviewed_by=?,reviewed_at=NOW(),coordinator_status='Pending',coordinator_by=NULL,coordinator_at=NULL WHERE review_id=?", [$v['amount'], $v['status'], $user, $item]);
            $this->log($pdo, $h, $user, 'DivisionalTreasurer', 'Entry verified', $item, $v['note'], ['before' => ['receipt' => $r->receipt_amount, 'status' => $r->review_status], 'after' => ['receipt' => $v['amount'], 'status' => $v['status']]]);
            $this->bump($pdo, $h);
        });
    }

    public function addNote(int $user, int $division, int $id, int $item, int $version, $note): void {
        $note = ClubFinanceAuditRules::note($note, true);
        $this->inTransaction(function ($pdo) use ($user, $division, $id, $item, $version, $note) {
            $this->actor($pdo, $user, $division, 'DivisionalTreasurer', true);
            $h = $this->header($pdo, $division, $id, true);
            $this->editable($h);
            $this->version($h, $version);
            $r = $this->item($pdo, $h, $item);
            if ($r->coordinator_status === 'Confirmed') $this->executeQuery($pdo, "UPDATE clubauditentryreview SET coordinator_status='Pending',coordinator_by=NULL,coordinator_at=NULL WHERE review_id=?", [$item]);
            $this->log($pdo, $h, $user, 'DivisionalTreasurer', 'Note added', $item, $note);
            $this->bump($pdo, $h);
        });
    }

    public function refreshSnapshot(int $user, int $division, int $id, int $version, $note): void {
        $note = ClubFinanceAuditRules::note($note, true);
        $this->inTransaction(function ($pdo) use ($user, $division, $id, $version, $note) {
            $this->actor($pdo, $user, $division, 'DivisionalTreasurer', true);
            $h = $this->header($pdo, $division, $id, true);
            $this->editable($h);
            $this->version($h, $version);
            $this->log($pdo, $h, $user, 'DivisionalTreasurer', 'Snapshot superseded', null, $note, ['opening' => $h->opening_balance, 'income' => $h->total_income, 'expenses' => $h->total_expenses, 'closing' => $h->closing_balance, 'hash' => $h->source_hash]);
            $h->revision++;
            $this->executeQuery($pdo, 'UPDATE clubaudit SET revision=?,version=version+1 WHERE audit_id=?', [$h->revision, $id]);
            $this->snapshot($pdo, $h);
            $this->log($pdo, $h, $user, 'DivisionalTreasurer', 'Snapshot refreshed');
        });
    }

    public function submit(int $user, int $division, int $id, int $version): void {
        $this->inTransaction(function ($pdo) use ($user, $division, $id, $version) {
            $this->actor($pdo, $user, $division, 'DivisionalTreasurer', true);
            $h = $this->header($pdo, $division, $id, true);
            $this->editable($h);
            $this->version($h, $version);
            $this->fresh($pdo, $h);
            if ($this->executeQuery($pdo, "SELECT COUNT(*) FROM clubauditentryreview WHERE audit_id=? AND revision=? AND entry_status='Approved' AND review_status='Unverified'", [$id, $h->revision])->fetchColumn() > 0) throw new RuntimeException('Review all approved entries before submitting.');
            // A returned revision copies independent confirmations. Only untouched entries may retain them.
            // Also invalidate confirmations for notes written in a returned draft before this refinement.
            $this->executeQuery($pdo, "UPDATE clubauditentryreview e SET coordinator_status='Pending',coordinator_by=NULL,coordinator_at=NULL WHERE e.audit_id=? AND e.revision=? AND e.coordinator_status='Confirmed' AND EXISTS (SELECT 1 FROM clubauditentrynote n WHERE n.audit_id=e.audit_id AND n.revision=e.revision AND n.review_id=e.review_id AND n.actor_role='DivisionalTreasurer')", [$id, $h->revision]);
            if ($this->executeQuery($pdo, "SELECT COUNT(*) FROM clubauditentryreview WHERE audit_id=? AND revision=? AND entry_status='Approved' AND coordinator_status='CorrectionRequired'", [$id, $h->revision])->fetchColumn() > 0) throw new RuntimeException('Review and save every flagged entry before resubmitting.');
            $retained = (int) $this->executeQuery($pdo, "SELECT COUNT(*) FROM clubauditentryreview WHERE audit_id=? AND revision=? AND entry_status='Approved' AND coordinator_status='Confirmed'", [$id, $h->revision])->fetchColumn();
            $this->executeQuery($pdo, "UPDATE clubaudit SET status='AwaitingReview',submitted_by=?,submitted_at=NOW(),version=version+1 WHERE audit_id=?", [$user, $id]);
            $this->log($pdo, $h, $user, 'DivisionalTreasurer', 'Report submitted', null, null, ['retained_confirmations' => $retained]);
        });
    }

    public function confirmEntry(int $user, int $division, int $id, int $item, int $version, bool $flag, $note, ?string $decision = null): void {
        $decision = $decision ?? ($flag?'flag': 'confirm');
        $this->inTransaction(function ($pdo) use ($user, $division, $id, $item, $version, $flag, $note, $decision) {
            $this->actor($pdo, $user, $division, 'DivisionalCoordinator', true);
            $h = $this->header($pdo, $division, $id, true);
            $this->independent($h, $user);
            $this->version($h, $version);
            if ($h->status !== 'AwaitingReview') throw new RuntimeException('Audit is not awaiting review.');
            $this->fresh($pdo, $h);
            $r = $this->item($pdo, $h, $item);
            if ($r->entry_status !== 'Approved' || $r->review_status === 'Unverified') throw new RuntimeException('Entry is not eligible for confirmation.');
            if ((int) $r->reviewed_by === $user) throw new RuntimeException('You cannot independently confirm your own audit entry.');
            $classification = ClubFinanceAuditRules::findingDecision($decision, $r->review_status, $flag, $note);
            $status = $flag?'CorrectionRequired': 'Confirmed';
            $this->executeQuery($pdo, 'UPDATE clubauditentryreview SET coordinator_status=?,coordinator_by=?,coordinator_at=NOW() WHERE review_id=?', [$status, $user, $item]);
            $this->log($pdo, $h, $user, 'DivisionalCoordinator', $flag?'Entry flagged': 'Entry confirmed', $item, $classification['note'], ['before' => $r->coordinator_status, 'after' => $status, 'classification' => $classification['classification']]);
            $this->bump($pdo, $h);
        });
    }

    public function returnAudit(int $user, int $division, int $id, int $version, $note): void {
        $note = ClubFinanceAuditRules::note($note, true);
        $this->inTransaction(function ($pdo) use ($user, $division, $id, $version, $note) {
            $this->actor($pdo, $user, $division, 'DivisionalCoordinator', true);
            $h = $this->header($pdo, $division, $id, true);
            $this->independent($h, $user);
            $this->version($h, $version);
            if ($h->status !== 'AwaitingReview') throw new RuntimeException('Audit is not awaiting review.');
            $this->log($pdo, $h, $user, 'DivisionalCoordinator', 'Returned for correction', null, $note, ['opening' => $h->opening_balance, 'income' => $h->total_income, 'expenses' => $h->total_expenses, 'closing' => $h->closing_balance, 'hash' => $h->source_hash]);
            // Preserve the submitted round, including evidence and reviewer decisions; edit a new copy only.
            $this->executeQuery($pdo, "INSERT INTO clubauditentryreview (audit_id,revision,entry_id,snapshot_json,ledger_amount,entry_status,entry_type,evidence_mime,evidence_hash,evidence_blob,receipt_amount,review_status,reviewed_by,reviewed_at,coordinator_status,coordinator_by,coordinator_at) SELECT audit_id,revision+1,entry_id,snapshot_json,ledger_amount,entry_status,entry_type,evidence_mime,evidence_hash,evidence_blob,receipt_amount,review_status,reviewed_by,reviewed_at,coordinator_status,coordinator_by,coordinator_at FROM clubauditentryreview WHERE audit_id=? AND revision=?", [$id, $h->revision]);
            $this->executeQuery($pdo, "UPDATE clubaudit SET status='Returned',revision=revision+1,version=version+1 WHERE audit_id=?", [$id]);
        });
    }

    public function complete(int $user, int $division, int $id, int $version, $note): void {
        $note = ClubFinanceAuditRules::note($note);
        $this->inTransaction(function ($pdo) use ($user, $division, $id, $version, $note) {
            $this->actor($pdo, $user, $division, 'DivisionalCoordinator', true);
            $h = $this->header($pdo, $division, $id, true);
            $this->independent($h, $user);
            $this->version($h, $version);
            if ($h->status !== 'AwaitingReview') throw new RuntimeException('Audit is not awaiting review.');
            $this->fresh($pdo, $h);
            $counts = $this->executeQuery($pdo, "SELECT COALESCE(SUM(coordinator_status<>'Confirmed' OR review_status='Unverified'),0) AS pending,COALESCE(SUM(review_status IN ('Mismatch','MissingReceipt')),0) AS findings,COALESCE(SUM(reviewed_by=?),0) AS own FROM clubauditentryreview WHERE audit_id=? AND revision=? AND entry_status='Approved'", [$user, $id, $h->revision])->fetch();
            if ((int) $counts->pending > 0 || (int) $counts->own > 0) throw new RuntimeException('All applicable entries must be independently confirmed.');
            $outcome = (int) $counts->findings > 0?'WithFindings': 'NoFindings';
            $this->executeQuery($pdo, "UPDATE clubaudit SET status='Completed',active_club_id=NULL,completed_by=?,completed_at=NOW(),outcome=?,version=version+1 WHERE audit_id=?", [$user, $outcome, $id]);
            $this->log($pdo, $h, $user, 'DivisionalCoordinator', 'Audit completed', null, $note, ['outcome' => $outcome]);
        });
    }

    public function cancel(int $user, int $division, int $id, int $version, $note): void {
        $note = ClubFinanceAuditRules::note($note, true);
        $this->inTransaction(function ($pdo) use ($user, $division, $id, $version, $note) {
            $this->actor($pdo, $user, $division, 'DivisionalTreasurer', true);
            $h = $this->header($pdo, $division, $id, true);
            $this->editable($h);
            $this->version($h, $version);
            $this->executeQuery($pdo, "UPDATE clubaudit SET status='Cancelled',active_club_id=NULL,version=version+1 WHERE audit_id=?", [$id]);
            $this->log($pdo, $h, $user, 'DivisionalTreasurer', 'Audit closed', null, $note);
        });
    }
    /** Later ledger events are a live appendix, never part of the submitted financial snapshot. */
    private function livePosting(PDO $pdo, object $h, int $entry, bool $lock = false): ?object {
        return $this->executeQuery($pdo, "SELECT e.* FROM LedgerEntry e JOIN Ledger l ON l.ledger_id=e.ledger_id AND l.owner_type='Club' AND l.owner_id=? JOIN Club c ON c.club_id=l.owner_id AND c.division_id=? WHERE e.ledger_id=? AND e.entry_id=?" . ($lock?' FOR UPDATE': ''), [$h->club_id, $h->division_id, $h->ledger_id, $entry])->fetch()?: null;
    }

    private function voidHistory(PDO $pdo, int $entry, bool $lock = false): array {
        return $this->executeQuery($pdo, "SELECT void_request_id,entry_id,scope_direction,status,reason,remarks,decided_at,decided_by FROM VoidRequest WHERE entry_id=? AND scope_direction='ClubToDivision' ORDER BY void_request_id DESC" . ($lock?' FOR UPDATE': ''), [$entry])->fetchAll();
    }

    private function approvedVoid(array $decisions): ?object {
        foreach ($decisions as $v) if ($v->status === 'Approved' && $v->decided_at !== null) return $v;
        return null;
    }

    private function followupState(PDO $pdo, object $h, array $items, array $events): array {
        $result = [];
        foreach ($items as $r) {
            if ($r->entry_status !== 'Approved' || $r->coordinator_status !== 'Confirmed' || !in_array($r->review_status, ['Mismatch', 'MissingReceipt'], true)) continue;
            $entry = (int) $r->entry_id;
            $original = $this->livePosting($pdo, $h, $entry);
            $decisions = $original?$this->voidHistory($pdo, $entry): [];
            $void = $this->approvedVoid($decisions);
            $history = array_values(array_filter($events, fn($n) => (int) $n->review_id === (int) $r->review_id));
            $link = $history?json_decode($history[0]->details, true, 512, JSON_THROW_ON_ERROR): null;
            $state = ['status' => 'Documented finding', 'decisions' => $decisions, 'history' => $history, 'link' => $link, 'canLink' => false, 'candidates' => []];
            if ($r->review_status === 'MissingReceipt') {
                $state['status'] = 'Evidence unavailable — documented';
                $result[$entry] = $state;
                continue;
            }
            if (!ClubFinanceAuditRules::ordinaryPosting($r->snapshot) || ($original && !ClubFinanceAuditRules::ordinaryPosting($original))) {
                $state['status'] = 'Managed posting — use its authorized workflow';
                $result[$entry] = $state;
                continue;
            }
            if (!$original || (string) $original->amount !== (string) $r->ledger_amount || $original->type !== $r->entry_type) {
                $state['status'] = 'Original posting changed — inspect ledger';
                $result[$entry] = $state;
                continue;
            }
            if ($original->status === 'Voided' && $void) {
                $state['status'] = 'Void approved — replacement not linked';
                // Do not infer the replacement from the amount. Offer only eligible, newer postings; the officer must explicitly select one.
                $candidates = $this->executeQuery($pdo, "SELECT e.* FROM LedgerEntry e WHERE e.ledger_id=? AND e.status='Approved' AND e.type=? AND e.amount=? AND e.created_at>=? AND e.entry_id<>? AND e.allocation_id IS NULL AND e.reversal_of_entry_id IS NULL AND NOT EXISTS (SELECT 1 FROM clubauditentryreview r WHERE r.audit_id=? AND r.revision=? AND r.entry_id=e.entry_id) ORDER BY e.entry_id DESC", [$h->ledger_id, $r->entry_type, $r->receipt_amount, $void->decided_at, $entry, $h->audit_id, $h->revision])->fetchAll();
                $state['candidates'] = $candidates;
                $state['canLink'] = true;
                if ($link) {
                    $replacement = $this->livePosting($pdo, $h, (int) $link['replacement_id']);
                    $valid = $replacement && ClubFinanceAuditRules::replacementEligible($original, $replacement, $void, (string) $r->receipt_amount) && (int) $void->void_request_id === (int) $link['void_request_id'];
                    if ($valid) {
                        [, $digest] = $this->receipt($replacement->attachment_url);
                        $valid = $digest !== null && hash_equals((string) $link['evidence_hash'], $digest) && hash_equals((string)($link['posting_hash'] ?? ''), hash('sha256', serialize((array) $replacement)));
                    }
                    $state['status'] = $valid?'Replacement linked — verified by officer': 'Linked replacement changed — check again';
                    $state['linkedEvidenceAvailable'] = $replacement && ClubFinanceAuditRules::replacementEligible($original, $replacement, $void, (string) $r->receipt_amount);
                    if ($valid) {
                        $state['candidates'] = array_values(array_filter($state['candidates'], fn($c) => (int) $c->entry_id !== (int) $link['replacement_id']));
                        $state['canLink'] = (bool) $state['candidates'];
                    }
                }
            } elseif ($original->status === 'Voided') {
                $state['status'] = 'Voided — no approved club void found';
            }
            elseif ($link) {
                $state['status'] = 'Linked correction no longer valid';
            }
            elseif ($void) {
                $state['status'] = 'Approved void not reflected in ledger — check';
            }
            elseif ($decisions) {
                $state['status'] = 'Void request: ' . $decisions[0]->status;
            }
            else {
                $state['status'] = 'Documented — no void request yet';
            }
            $result[$entry] = $state;
        }
        return $result;
    }
    /** Append a reference to an existing, authorized correction. Never post or alter a financial transaction. */
    public function linkCorrection(int $user, int $division, int $id, int $item, int $version, int $replacementId, $note): void {
        $note = ClubFinanceAuditRules::note($note, true);
        $this->inTransaction(function ($pdo) use ($user, $division, $id, $item, $version, $replacementId, $note) {
            $this->actor($pdo, $user, $division, 'DivisionalTreasurer', true);
            $h = $this->header($pdo, $division, $id, true);
            $this->version($h, $version);
            if ($h->status !== 'Completed') throw new RuntimeException('Complete the independent audit before recording a later ledger correction.');
            $r = $this->item($pdo, $h, $item);
            if ($r->entry_status !== 'Approved' || $r->review_status !== 'Mismatch' || $r->coordinator_status !== 'Confirmed' || $r->receipt_amount === null) throw new RuntimeException('Only confirmed amount discrepancies can be linked to a replacement.');
            $snapshot = json_decode($this->executeQuery($pdo, 'SELECT snapshot_json FROM clubauditentryreview WHERE review_id=?', [$item])->fetchColumn(), false, 512, JSON_THROW_ON_ERROR);
            if (!ClubFinanceAuditRules::ordinaryPosting($snapshot)) throw new RuntimeException('Managed postings must use their authorized financial workflow.');
            // Lock the shared ledger to serialize links across different audits of the same club.
            $this->ledger($pdo, $division, (int) $h->club_id, true);
            $original = $this->livePosting($pdo, $h, (int) $r->entry_id, true);
            $replacement = $this->livePosting($pdo, $h, $replacementId, true);
            $void = $original?$this->approvedVoid($this->voidHistory($pdo, (int) $r->entry_id, true)): null;
            if (!$original || !$replacement || !$void || (string) $original->amount !== (string) $r->ledger_amount || $original->type !== $snapshot->type || !ClubFinanceAuditRules::replacementEligible($original, $replacement, $void, (string) $r->receipt_amount)) throw new RuntimeException('Select an approved replacement in the same club ledger, for the verified amount and transaction type, after the original void was approved.');
            if ($this->executeQuery($pdo, 'SELECT 1 FROM clubauditentryreview WHERE audit_id=? AND revision=? AND entry_id=?', [$id, $h->revision, $replacementId])->fetchColumn()) throw new RuntimeException('The replacement must be a new posting, not another entry already in this audit.');
            [, $digest] = $this->receipt($replacement->attachment_url);
            if ($digest === null) throw new RuntimeException('The replacement requires accessible supporting evidence.');
            $previous = $this->executeQuery($pdo, "SELECT n.review_id,n.details,e.entry_id FROM clubauditentrynote n JOIN clubaudit a ON a.audit_id=n.audit_id JOIN clubauditentryreview e ON e.review_id=n.review_id AND e.audit_id=n.audit_id WHERE a.ledger_id=? AND n.action='Ledger replacement linked' ORDER BY n.note_id DESC FOR UPDATE", [$h->ledger_id])->fetchAll();
            $latest = null;
            foreach ($previous as $event) {
                $data = json_decode($event->details, true, 512, JSON_THROW_ON_ERROR);
                if ((int) $event->review_id === $item && $latest === null) $latest = $data;
                if ((int) $data['replacement_id'] === $replacementId && (int) $event->entry_id !== (int) $r->entry_id) throw new RuntimeException('That replacement is already linked to a different original posting.');
            }
            if ($latest && (int) $latest['replacement_id'] === $replacementId && (int) $latest['void_request_id'] === (int) $void->void_request_id && hash_equals((string) $latest['evidence_hash'], $digest) && hash_equals((string)($latest['posting_hash'] ?? ''), hash('sha256', serialize((array) $replacement)))) throw new RuntimeException('This replacement is already linked.');
            $this->log($pdo, $h, $user, 'DivisionalTreasurer', 'Ledger replacement linked', $item, $note, ['original_entry_id' => (int) $r->entry_id, 'void_request_id' => (int) $void->void_request_id, 'replacement_id' => $replacementId, 'amount' => (string) $replacement->amount, 'type' => $replacement->type, 'evidence_hash' => $digest, 'posting_hash' => hash('sha256', serialize((array) $replacement)), 'supersedes' => $latest['replacement_id'] ?? null]);
            $this->bump($pdo, $h);
        });
    }

    public function correctionEvidence(int $user, int $division, string $role, int $id, int $item, int $replacementId): object {
        return $this->inTransaction(function ($pdo) use ($user, $division, $role, $id, $item, $replacementId) {
            $this->actor($pdo, $user, $division, $role);
            $h = $this->header($pdo, $division, $id);
            $this->visible($h, $role);
            if ($h->status !== 'Completed') throw new RuntimeException('Correction evidence is not available.');
            $r = $this->item($pdo, $h, $item);
            if ($r->entry_status !== 'Approved' || $r->review_status !== 'Mismatch' || $r->coordinator_status !== 'Confirmed' || $r->receipt_amount === null) throw new RuntimeException('Correction evidence is not available.');
            $original = $this->livePosting($pdo, $h, (int) $r->entry_id);
            $replacement = $this->livePosting($pdo, $h, $replacementId);
            $void = $original?$this->approvedVoid($this->voidHistory($pdo, (int) $r->entry_id)): null;
            $snapshot = json_decode($this->executeQuery($pdo, 'SELECT snapshot_json FROM clubauditentryreview WHERE review_id=?', [$item])->fetchColumn(), false, 512, JSON_THROW_ON_ERROR);
            if (!$original || !$replacement || !$void || !ClubFinanceAuditRules::ordinaryPosting($snapshot) || (string) $original->amount !== (string) $r->ledger_amount || $original->type !== $snapshot->type || !ClubFinanceAuditRules::replacementEligible($original, $replacement, $void, (string) $r->receipt_amount) || $this->executeQuery($pdo, 'SELECT 1 FROM clubauditentryreview WHERE audit_id=? AND revision=? AND entry_id=?', [$id, $h->revision, $replacementId])->fetchColumn()) throw new RuntimeException('Correction evidence is not available.');
            if ($role === 'DivisionalCoordinator') {
                $last = $this->executeQuery($pdo, "SELECT details FROM clubauditentrynote WHERE audit_id=? AND review_id=? AND action='Ledger replacement linked' ORDER BY note_id DESC LIMIT 1", [$id, $item])->fetchColumn();
                $linked = $last?json_decode($last, true, 512, JSON_THROW_ON_ERROR): null;
                if (!$linked || (int) $linked['replacement_id'] !== $replacementId) throw new RuntimeException('Correction evidence is not available.');
            }
            [$mime, $digest, $bytes] = $this->receipt($replacement->attachment_url);
            if ($digest === null) throw new RuntimeException('Correction evidence is not available.');
            return (object)['evidence_mime' => $mime, 'evidence_hash' => $digest, 'evidence_blob' => $bytes];
        });
    }

    public function evidence(int $user, int $division, string $role, int $id, int $item): object {
        $pdo = $this->pdo();
        $this->actor($pdo, $user, $division, $role);
        $h = $this->header($pdo, $division, $id);
        $this->visible($h, $role);
        $r = $this->executeQuery($pdo, 'SELECT evidence_mime,evidence_hash,evidence_blob FROM clubauditentryreview WHERE audit_id=? AND review_id=?', [$id, $item])->fetch();
        if (!$r || $r->evidence_blob === null || !hash_equals($r->evidence_hash, hash('sha256', $r->evidence_blob)) || !in_array($r->evidence_mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) throw new RuntimeException('Receipt snapshot not available.');
        return $r;
    }
}
