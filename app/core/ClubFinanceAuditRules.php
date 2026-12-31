<?php
require_once __DIR__ . '/DivisionalFinancialReporting.php';
require_once __DIR__ . '/QuantityInspectionRules.php';
final class ClubFinanceAuditRules {
    public static function amount($v): int {
        if (!is_string($v) && !is_int($v)) throw new InvalidArgumentException('Enter a valid receipt amount.');
        if (!preg_match('/^[0-9]{1,13}(?:\.[0-9]{1,2})?$/D', (string) $v)) throw new InvalidArgumentException('Enter a nonnegative amount with at most two decimal places.');
        return DivisionalFinancialReporting::cents($v);
    }

    public static function decimal(int $v): string {
        if ($v > 999999999999999 || $v < -999999999999999) throw new RuntimeException('Amount exceeds audit storage limits.');
        return DivisionalFinancialReporting::decimal($v);
    }

    public static function note($v, bool $required = false): ?string {
        if (!is_string($v) || !preg_match('//u', $v) || preg_match_all('/./us', $v) > 2000) throw new InvalidArgumentException('Enter valid notes of at most 2000 characters.');
        $v = trim($v);
        if ($required && $v === '') throw new InvalidArgumentException('A note is required.');
        return $v === ''?null: $v;
    }

    public static function review(string $book, $value, bool $missing, bool $evidence, $note): array {
        if ($missing) return ['status' => 'MissingReceipt', 'amount' => null, 'note' => self::note($note, true)];
        if (!$evidence) throw new InvalidArgumentException('No accessible receipt. Record the missing evidence and a note.');
        $c = self::amount($value);
        $status = DivisionalFinancialReporting::cents($book) === $c?'Matched': 'Mismatch';
        return ['status' => $status, 'amount' => self::decimal($c), 'note' => self::note($note, $status === 'Mismatch')];
    }

    public static function difference(string $book, ?string $receipt): ?string {
        return $receipt === null?null: DivisionalFinancialReporting::decimal(DivisionalFinancialReporting::cents($book)-self::amount($receipt));
    }
    /** Classification describes the evidence, not a financial posting instruction. */
    public static function findingDecision($decision, string $reviewStatus, bool $flag, $note): array {
        if (!is_string($decision) || !in_array($decision, ['confirm', 'flag', 'ledger', 'evidence'], true) || ($flag !== ($decision === 'flag'))) throw new InvalidArgumentException('Select a valid independent review decision.');
        if ($decision === 'ledger' && $reviewStatus !== 'Mismatch') throw new InvalidArgumentException('A ledger amount finding requires a recorded receipt discrepancy.');
        if ($decision === 'evidence' && $reviewStatus !== 'MissingReceipt') throw new InvalidArgumentException('Record missing or unreadable evidence in the audit review first.');
        return ['classification' => $decision, 'note' => self::note($note, $flag || in_array($decision, ['ledger', 'evidence'], true))];
    }

    public static function findingLabel(object $row, array $logs, int $revision): string {
        if ($row->coordinator_status === 'CorrectionRequired') return 'Audit correction required';
        if ($row->coordinator_status !== 'Confirmed') return $row->review_status === 'MissingReceipt'?'Missing / unreadable evidence': 'Receipt discrepancy';
        foreach ($logs as $event) {
            if ($event->action !== 'Entry confirmed' || (int) $event->entry_id !== (int) $row->entry_id || (int) $event->revision > $revision) continue;
            $d = json_decode($event->details ?? 'null', true);
            if (($d['classification'] ?? null) === 'ledger' && $row->review_status === 'Mismatch') return 'Ledger amount error identified';
            if (($d['classification'] ?? null) === 'evidence' && $row->review_status === 'MissingReceipt') return 'Missing evidence identified';
            break;
        }
        return $row->review_status === 'MissingReceipt'?'Missing evidence documented': 'Confirmed receipt discrepancy';
    }

    public static function ordinaryPosting(object $entry): bool {
        return ($entry->allocation_id ?? null) === null && ($entry->reversal_of_entry_id ?? null) === null;
    }
    /** The officer must also establish that this is the same underlying transaction. */
    public static function replacementEligible(object $original, object $replacement, object $void, string $expected): bool {
        return (int) $original->entry_id !== (int) $replacement->entry_id && (int) $original->ledger_id === (int) $replacement->ledger_id
            && $original->status === 'Voided' && $replacement->status === 'Approved' && $void->status === 'Approved'
            && (int) $void->entry_id === (int) $original->entry_id && $void->scope_direction === 'ClubToDivision' && $void->decided_at !== null
            && $replacement->created_at >= $void->decided_at && $original->type === $replacement->type
            && self::ordinaryPosting($original) && self::ordinaryPosting($replacement) && DivisionalFinancialReporting::cents((string) $replacement->amount) === self::amount($expected);
    }

    public static function editable(string $status): bool {
        return in_array($status, ['InProgress', 'Returned'], true);
    }

    public static function label(string $v): string {
        return ['InProgress' => 'In Progress', 'AwaitingReview' => 'Awaiting Review', 'Returned' => 'Returned for Correction', 'NoFindings' => 'No Findings', 'WithFindings' => 'With Findings', 'MissingReceipt' => 'Missing / Unreadable Receipt', 'CorrectionRequired' => 'Correction Required', 'Unverified' => 'Unverified'][$v] ?? $v;
    }

    public static function csv($v): string {
        $s = (string) $v;
        return preg_match('/^[\s\x00-\x1f]*[=+\-@]/u', $s) || preg_match('/^[\t\r\n]/', $s)?"'" . $s: $s;
    }
}
