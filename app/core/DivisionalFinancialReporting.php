<?php
/** Read-only reporting policy for the divisional ledger and Divisional -> Club allocations.
 * Other ledger reversal/void mechanisms keep their existing accounting treatment.
 */
final class DivisionalFinancialReporting {
    public const BASIS_FINANCIAL = 'Approved ledger postings dated within the selected period. Allocation cancellation restorations offset the original expense category on the reversal posting date; other posting types retain their existing treatment. Net movement is not a bank balance.';
    public const BASIS_ALLOCATIONS = 'Allocations dated within the selected period; ledger postings and workflow status as at report generation, not the period end. Club credit is a posted ledger amount, not a bank payment. Only Processing commitments are outstanding; failed unreversed or legacy records may require review. A missing receipt event is not proof of non-delivery.';

    // Match an executed Stage 6.7 event, not a user-editable category or description.
    public const REVERSAL_JOINS = "LEFT JOIN clubfundcancellationevent cx ON cx.reversal_entry_id = le.entry_id AND cx.action = 'Execute' AND cx.allocation_id = le.allocation_id
        LEFT JOIN LedgerEntry orig ON orig.entry_id = le.reversal_of_entry_id AND orig.ledger_id = le.ledger_id
            AND orig.allocation_id = le.allocation_id AND orig.type = 'Expense' AND orig.status = 'Approved' AND orig.amount = le.amount";
    public const IS_REVERSAL = "(cx.event_id IS NOT NULL AND orig.entry_id IS NOT NULL AND le.type = 'Income')";

    public static function ledgerSql(): string {
        $reversal = self::IS_REVERSAL;
        return "SELECT le.entry_id, le.amount, le.type, le.reconciled,
                CASE WHEN $reversal THEN COALESCE(orig.category, 'Uncategorised') ELSE COALESCE(le.category, 'Uncategorised') END AS category,
                CASE WHEN $reversal THEN 1 ELSE 0 END AS allocation_reversal
            FROM Ledger l JOIN LedgerEntry le ON le.ledger_id = l.ledger_id " . self::REVERSAL_JOINS . "
            WHERE l.owner_type = 'Division' AND l.owner_id = ? AND le.status = 'Approved'
                AND le.date BETWEEN ? AND ? ORDER BY le.entry_id";
    }

    public static function allocationSql(): string {
        return "SELECT fa.allocation_id, fa.reference_no, c.club_name, fa.amount, fa.transfer_date, fa.status, fa.fund_category, fa.disbursement_method,
                COALESCE((SELECT SUM(e.amount) FROM LedgerEntry e JOIN Ledger l ON l.ledger_id = e.ledger_id
                    WHERE e.allocation_id = fa.allocation_id AND e.status = 'Approved' AND e.type = 'Expense'
                      AND e.reversal_of_entry_id IS NULL AND l.owner_type = 'Division' AND l.owner_id = fa.from_id), 0) AS committed,
                COALESCE((SELECT SUM(le.amount) FROM LedgerEntry le JOIN Ledger l ON l.ledger_id = le.ledger_id " . self::REVERSAL_JOINS . "
                    WHERE le.allocation_id = fa.allocation_id AND le.status = 'Approved' AND " . self::IS_REVERSAL . "
                      AND l.owner_type = 'Division' AND l.owner_id = fa.from_id), 0) AS restored,
                COALESCE((SELECT SUM(e.amount) FROM LedgerEntry e JOIN Ledger l ON l.ledger_id = e.ledger_id
                    WHERE e.allocation_id = fa.allocation_id AND e.status = 'Approved' AND e.type = 'Income'
                      AND e.reversal_of_entry_id IS NULL AND l.owner_type = 'Club' AND l.owner_id = fa.to_id), 0) AS club_credit,
                EXISTS(SELECT 1 FROM AuditLog a WHERE a.target_entity='FundAllocation' AND a.target_id=fa.allocation_id AND a.action_type='ClubFundTransferred') AS direct_posting,
                EXISTS(SELECT 1 FROM ClubFundReconciliation r WHERE r.allocation_id = fa.allocation_id AND r.event_type = 'Receipt' AND r.amount = fa.amount) AS receipt_event,
                EXISTS(SELECT 1 FROM DivisionReceiptIssue i WHERE i.allocation_id = fa.allocation_id AND i.status <> 'Resolved') AS open_issue,
                (SELECT x.action FROM clubfundcancellationevent x WHERE x.allocation_id = fa.allocation_id ORDER BY x.event_id DESC LIMIT 1) AS cancellation_action
            FROM FundAllocation fa JOIN Club c ON c.club_id = fa.to_id AND c.division_id = ?
            WHERE fa.from_level = 'Divisional' AND fa.from_id = ? AND fa.to_level = 'Club'
              AND fa.transfer_date BETWEEN ? AND ? ORDER BY fa.transfer_date DESC, fa.allocation_id DESC";
    }

    // Decimal strings from PDO, exact cents; refuse overflow rather than round silently.
    public static function cents($value): int {
        if (!is_string($value) && !is_int($value)) throw new UnexpectedValueException('Expected exact decimal reporting value.');
        if (!preg_match('/^(-?)([0-9]+)(?:\.([0-9]{1,2}))?$/D', (string)$value, $m)) throw new UnexpectedValueException('Invalid decimal reporting value.');
        $digits = ltrim($m[2] . str_pad($m[3] ?? '', 2, '0'), '0');
        $digits = $digits === '' ? '0' : $digits;
        $limit = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) throw new OverflowException('Financial report exceeds supported amount.');
        return ($m[1] === '-' ? -1 : 1) * (int)$digits;
    }
    public static function add(int $a, int $b): int {
        if (($b > 0 && $a > PHP_INT_MAX - $b) || ($b < 0 && $a < -PHP_INT_MAX - $b)) throw new OverflowException('Financial report exceeds supported total.');
        return $a + $b;
    }
    public static function decimal(int $cents): string {
        return ($cents < 0 ? '-' : '') . intdiv(abs($cents), 100) . '.' . str_pad((string)(abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }
    public static function money(int $cents): string {
        $decimal = self::decimal($cents);
        [$whole, $fraction] = explode('.', $decimal);
        return 'LKR ' . preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole) . '.' . $fraction;
    }
    private static function blankLedger(): array { return ['income'=>0, 'gross'=>0, 'restored'=>0, 'entries'=>0, 'reconciled'=>0]; }
    public static function ledgerTotals(array $rows): array {
        $total = self::blankLedger(); $groups = [];
        foreach ($rows as $r) {
            $category = (string)$r->category;
            $amount = self::cents($r->amount);
            $key = (int)$r->allocation_reversal === 1 ? 'restored' : ($r->type === 'Income' ? 'income' : 'gross');
            if (!isset($groups[$category])) $groups[$category] = self::blankLedger();
            $groups[$category][$key] = self::add($groups[$category][$key], $amount);
            $total[$key] = self::add($total[$key], $amount);
            $groups[$category]['entries']++; $total['entries']++;
            if ((int)$r->reconciled === 1) { $groups[$category]['reconciled']++; $total['reconciled']++; }
        }
        ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);
        return ['total'=>$total, 'groups'=>$groups];
    }
    private static function financialRow(string $label, array $v): array {
        $net = self::add($v['gross'], -$v['restored']);
        return ['category'=>$label, 'income'=>self::money($v['income']), 'gross'=>self::money($v['gross']), 'restored'=>self::money($v['restored']), 'net'=>self::money($net), 'movement'=>self::money(self::add($v['income'], -$net)), 'entries'=>$v['entries'], 'reconciled'=>$v['reconciled']];
    }
    public static function financial(array $rows): array {
        $summary = self::ledgerTotals($rows); $total = $summary['total']; $data = [];
        foreach ($summary['groups'] as $category=>$v) $data[] = self::financialRow((string)$category, $v);
        $all = self::financialRow('TOTAL', $total);
        if ($data) $data[] = $all;
        return ['basis'=>self::BASIS_FINANCIAL, 'kpis'=>[
            ['label'=>'Income excl. allocation reversals','value'=>$all['income']], ['label'=>'Allocation restorations','value'=>$all['restored']],
            ['label'=>'Net expenses','value'=>$all['net']], ['label'=>'Net ledger movement','value'=>$all['movement']],
        ], 'columns'=>['category'=>'Category','income'=>'Income excl. allocation reversals','gross'=>'Gross expenses','restored'=>'Allocation restorations','net'=>'Net expenses','movement'=>'Net ledger movement','entries'=>'Entries','reconciled'=>'Reconciled'], 'rows'=>$data];
    }

    private static function allocationAmounts(object $r): array {
        $v = ['amount'=>self::cents($r->amount), 'committed'=>self::cents($r->committed), 'restored'=>self::cents($r->restored), 'club_credit'=>self::cents($r->club_credit)];
        $v['net'] = self::add($v['committed'], -$v['restored']);
        // A Processing allocation is not a verified receipt. Never infer receipt from external payment events.
        $v['outstanding'] = $r->status === 'Processing' ? max(0, $v['net']) : 0;
        return $v;
    }
    public static function allocationTotals(array $rows): array {
        $total = array_fill_keys(['amount','committed','restored','club_credit','net','outstanding'], 0);
        foreach ($rows as $r) foreach (self::allocationAmounts($r) as $key=>$v) $total[$key] = self::add($total[$key], $v);
        return $total;
    }
    private static function allocationStatus(object $r, array $v): string {
        if ($r->cancellation_action === 'Execute') return $r->status === 'Failed' && $v['committed'] > 0 && $v['net'] === 0 && $v['club_credit'] === 0 ? 'Cancelled / reversed' : 'Cancellation — review ledger';
        if ($r->status === 'Completed' && !empty($r->direct_posting)) return $v['club_credit'] === $v['amount'] && $v['net'] === $v['amount'] ? 'Completed — direct ledger posting' : 'Completed — review ledger';
        if ($r->status === 'Completed') return (int)$r->receipt_event === 1 && $v['club_credit'] === $v['amount'] ? 'Completed — evidenced credit' : 'Completed — receipt/credit not verified here';
        if ($r->status === 'Processing') {
            $label = match ($r->cancellation_action) {
                'Request'=>'Held — club confirmation', 'Confirm'=>'Held — coordinator approval', 'Approve'=>'Held — reversal pending',
                default=>(int)$r->open_issue === 1 ? 'Processing — discrepancy' : 'Processing — awaiting receipt',
            };
            return $v['net'] !== $v['amount'] || $v['club_credit'] !== 0 ? $label . ' (review ledger)' : $label;
        }
        if ($r->status === 'Failed') return 'Failed — not reversed here';
        return $r->status === 'PendingApproval' ? 'Pending approval' : (string)$r->status;
    }
    private static function formattedAmounts(array $v): array { return array_map([self::class, 'money'], $v); }
    public static function allocations(array $rows): array {
        $data = []; $total = self::allocationTotals($rows);
        foreach ($rows as $r) {
            $v = self::allocationAmounts($r);
            $data[] = ['reference'=>$r->reference_no,'club'=>$r->club_name,'date'=>$r->transfer_date,'category'=>$r->fund_category ?? 'Uncategorised','method'=>$r->disbursement_method,'status'=>self::allocationStatus($r,$v)] + self::formattedAmounts($v);
        }
        $all = self::formattedAmounts($total);
        if ($data) $data[] = ['reference'=>'TOTAL','club'=>'','date'=>'','category'=>'','method'=>'','status'=>''] + $all;
        return ['basis'=>self::BASIS_ALLOCATIONS, 'kpis'=>[
            ['label'=>'Net committed','value'=>$all['net']], ['label'=>'Allocation restorations','value'=>$all['restored']],
            ['label'=>'Posted club credits','value'=>$all['club_credit']], ['label'=>'Processing commitments','value'=>$all['outstanding']],
        ], 'columns'=>['reference'=>'Reference','club'=>'Club','date'=>'Allocation date','category'=>'Fund category','method'=>'Method','amount'=>'Record amount','committed'=>'Gross committed','restored'=>'Restored','net'=>'Net committed','club_credit'=>'Posted club credit','outstanding'=>'Processing commitment','status'=>'Status at generation'], 'rows'=>$data];
    }
}
