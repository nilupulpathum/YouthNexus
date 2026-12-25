<?php
$escape = static function ($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); };
$totalBalance = (float)$income - (float)$expenses;
require __DIR__ . '/../partials/icons.view.php';
$pageStyles = [ROOT . '/assets/css/annualaudit.css'];
$pageScripts = [ROOT . '/assets/js/divisional-workflows.js', ROOT . '/assets/js/zonal.js'];
require __DIR__ . '/../layouts/dashboard-start.view.php';
?>

<section class="audit-content" aria-labelledby="zonal-audit-heading">
    <div class="audit-page-head">
        <div><h1 id="zonal-audit-heading">Audit Divisional Finance</h1><p><?= $escape($zoneName ?? 'Zone') ?> review of divisional reports. NYSC retains final sign-off and ledger-lock authority.</p></div>
        <div class="audit-head-right">
            <form class="audit-head-right" method="get" action="<?= ROOT ?>/zonaltreasurer/audit">
                <span class="audit-fy-badge">FY <b><?= (int) $year ?></b></span>
                <label class="visually-hidden" for="audit-year">Financial year</label>
                <select id="audit-year" name="year" class="audit-field-box" style="width:auto;margin:0;">
                    <?php foreach ($years as $y): ?><option value="<?= (int) $y ?>" <?= (int) $y === (int) $year ? 'selected' : '' ?>>FY <?= (int) $y ?></option><?php endforeach; ?>
                </select>
                <button class="audit-btn audit-btn-light" type="submit">Apply</button>
            </form>
            <a class="audit-btn audit-btn-light" href="<?= ROOT ?>/zonaltreasurer/exportaudit"><?= yn_icon('download') ?> Export audit summary</a>
            <button class="audit-btn audit-btn-blue" type="button" data-modal-open="flag-modal">Flag discrepancy</button>
        </div>
    </div>

    <?php if (!empty($flash)): ?><div class="audit-flash-alert <?= ($flash['type'] ?? '') === 'success' ? 'audit-flash-success' : '' ?>" role="status"><div><?= $escape($flash['message'] ?? '') ?></div></div><?php endif; ?>

    <div class="audit-stats" aria-label="Zonal audit summary">
        <article class="audit-stat-card"><h3>Divisional income reviewed</h3><div class="num">LKR <?= number_format((float)$income, 0) ?></div><div class="sub green"><?= $escape($zoneName ?? 'Zone') ?> divisions</div></article>
        <article class="audit-stat-card"><h3>Reported expenses</h3><div class="num">LKR <?= number_format((float)$expenses, 0) ?></div><div class="sub gray">Across <?= count($reports) ?> divisions</div></article>
        <article class="audit-stat-card"><h3>Net divisional balance</h3><div class="num num-amber">LKR <?= number_format($totalBalance, 0) ?></div><div class="sub amber">Income minus approved expenses</div></article>
        <article class="audit-stat-card audit-stat-alert"><h3>Open audit items</h3><div class="attention"><?= $escape($unresolvedCount) ?> require review</div><div class="sub red"><?= $reviewReady ? 'Zonal review can be exported' : 'Resolve or escalate each item' ?></div></article>
    </div>

    <section class="audit-panel" aria-labelledby="division-report-heading">
        <h2 id="division-report-heading">Divisional financial reports</h2>
        <div class="audit-ledger-steps">
            <?php foreach ($reports as $report): ?><article class="audit-step"><div class="step-label"><?= $escape($report['division']) ?></div><div class="step-value blue">LKR <?= number_format((float)$report['balance'], 0) ?></div><div class="step-label">Income <?= number_format((float)$report['income'], 0) ?> · Expenses <?= number_format((float)$report['expenses'], 0) ?></div><a class="audit-btn audit-btn-light" href="<?= ROOT ?>/zonaltreasurer/audit?year=<?= (int) $year ?>&amp;division_id=<?= (int) $report['division_id'] ?>">View report</a></article><?php endforeach; ?>
        </div>
        <div class="audit-ledger-result">Review scope is limited to <?= $escape(implode(', ', $divisionNames ?? [])) ?>. The Zonal Treasurer cannot sign off or lock a division ledger.</div>
    </section>

    <?php if (!empty($divisionDetail)): $detail = $divisionDetail; ?>
    <section class="audit-panel" aria-labelledby="division-detail-heading">
        <div class="audit-exceptions-head">
            <div class="left"><h2 id="division-detail-heading"><?= $escape($detail['division']->division_name) ?> · FY <?= (int) $year ?></h2><span class="audit-count-badge"><?= count($detail['entries']) ?> entries</span></div>
            <a class="audit-btn audit-btn-light" href="<?= ROOT ?>/zonaltreasurer/audit?year=<?= (int) $year ?>">Back to zone review</a>
        </div>
        <div class="audit-table-card">
            <table class="audit-table">
                <thead><tr><th>Date</th><th>Type</th><th>Category</th><th>Description</th><th>Amount (LKR)</th><th>Status</th><th>Reconciled</th></tr></thead>
                <tbody>
                    <?php if (!$detail['entries']): ?><tr><td colspan="7">No ledger entries recorded for this division in FY <?= (int) $year ?>.</td></tr><?php endif; ?>
                    <?php foreach ($detail['entries'] as $entry): ?>
                        <tr><td><?= $escape($entry->date) ?></td><td><?= $escape($entry->type) ?></td><td><?= $escape($entry->category) ?></td><td><?= $escape($entry->description) ?></td><td><?= number_format((float) $entry->amount, 2) ?></td><td><?= $escape($entry->status) ?></td><td><?= ((int) $entry->reconciled === 1) ? 'Yes' : 'No' ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="audit-exceptions-head"><div class="left"><h2>Recorded audits</h2></div></div>
        <div class="audit-table-card">
            <table class="audit-table">
                <thead><tr><th>Audit</th><th>Period</th><th>Status</th><th>Math check</th><th>Expected closing</th><th>Actual closing</th></tr></thead>
                <tbody>
                    <?php if (!$detail['audits']): ?><tr><td colspan="6">No audit records for this division.</td></tr><?php endif; ?>
                    <?php foreach ($detail['audits'] as $auditRow): ?>
                        <tr><td><?= $escape($auditRow->audit_type) ?> #<?= (int) $auditRow->audit_id ?></td><td><?= $escape($auditRow->period_start) ?> to <?= $escape($auditRow->period_end) ?></td><td><?= $escape($auditRow->audit_status) ?></td><td><?= $escape($auditRow->math_check_status) ?></td><td><?= number_format((float) $auditRow->expected_closing_balance, 2) ?></td><td><?= number_format((float) $auditRow->actual_closing_balance, 2) ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="audit-exceptions-head"><div class="left"><h2>Health flags</h2><span class="audit-count-badge"><?= count($detail['flags']) ?> items</span></div></div>
        <?php if (!$detail['flags']): ?><p>No health flags recorded for this division.</p><?php endif; ?>
        <?php foreach ($detail['flags'] as $detailFlag): ?>
            <?php $detailStatus = !empty($detailFlag->escalated_at) ? 'Escalated to NYSC' : $detailFlag->status; ?>
            <article class="audit-exception">
                <div class="audit-exception-info"><div class="top"><span class="audit-ex-tag <?= $detailStatus === 'Resolved' ? 'green' : ($detailStatus === 'Escalated to NYSC' ? 'orange' : 'red') ?>"><?= $escape($detailStatus) ?></span><span class="audit-ex-ref">RF-<?= (int) $detailFlag->red_flag_id ?></span></div><div class="title"><?= $escape($detailFlag->flag_type) ?></div><div class="detail">Amount: <b>LKR <?= number_format((float) $detailFlag->amount, 0) ?></b> · <?= $escape($detailFlag->description) ?><?php if (!empty($detailFlag->note)): ?><br>Latest note: <?= $escape($detailFlag->note) ?><?php endif; ?></div></div>
            </article>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <div class="audit-exceptions-head"><div class="left"><h2>Audit flags</h2><span class="audit-count-badge"><?= count($flags) ?> items</span></div></div>
    <?php foreach ($flags as $flag): ?>
        <?php $statusClass = $flag['status'] === 'Resolved' ? 'green' : ($flag['status'] === 'Escalated to NYSC' ? 'orange' : 'red'); ?>
        <?php $typeClass = ['MissingReceipt' => 'red', 'FundHoarding' => 'orange', 'HighVoidRate' => 'gray'][$flag['type_key'] ?? ''] ?? 'gray'; ?>
        <article class="audit-exception" data-flag="<?= $escape($flag['id']) ?>" data-division="<?= $escape($flag['division']) ?>" data-status="<?= $escape($flag['status']) ?>">
            <div class="audit-exception-info"><div class="top"><span class="audit-ex-tag <?= $typeClass ?>"><?= $escape($flag['type']) ?></span><span class="audit-ex-tag <?= $statusClass ?>"><?= $escape($flag['status']) ?></span><span class="audit-ex-ref"><?= $escape($flag['id']) ?> · <?= $escape($flag['reference']) ?></span></div><div class="title"><?= $escape($flag['type']) ?> — <?= $escape($flag['division']) ?></div><div class="detail">Amount: <b>LKR <?= number_format((float)$flag['amount'], 0) ?></b> · Reason: <?= $escape($flag['reason']) ?><?php if ($flag['note']): ?><br>Latest note: <?= $escape($flag['note']) ?><?php endif; ?></div></div>
            <div class="audit-head-right">
                <?php if (in_array($flag['status'], ['Open', 'Clarification requested'], true)): ?><button type="button" class="audit-btn-outline" data-modal-open="clarify-modal" data-flag-id="<?= (int) ($flag['flag_id'] ?? 0) ?>" data-division="<?= $escape($flag['division']) ?>">Request clarification</button><?php endif; ?>
                <?php if (!in_array($flag['status'], ['Resolved', 'Escalated to NYSC'], true)): ?><button type="button" class="audit-btn-outline" data-modal-open="resolve-modal" data-flag-id="<?= (int) ($flag['flag_id'] ?? 0) ?>">Resolve with note</button><?php endif; ?>
                <?php if (!in_array($flag['status'], ['Resolved', 'Escalated to NYSC'], true)): ?><button type="button" class="audit-btn-outline" data-modal-open="escalate-modal" data-flag-id="<?= (int) ($flag['flag_id'] ?? 0) ?>">Escalate to NYSC</button><?php endif; ?>
            </div>
        </article>
    <?php endforeach; ?>
    <?php if ($reviewReady): ?><div class="audit-ledger-result">All audit flags are resolved or escalated. Exporting this summary completes the zonal review; NYSC remains responsible for final sign-off.</div><?php endif; ?>
</section>

<div class="audit-overlay" id="flag-modal"><div class="audit-modal audit-clarify-modal"><div class="audit-modal-head"><div><h1>Flag discrepancy</h1><p>Only divisions in this zone can be audited here.</p></div><button type="button" class="audit-close-x" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button></div><form method="post" action="<?= ROOT ?>/zonaltreasurer/flag"><input type="hidden" name="csrf_token" value="<?= $escape($csrf_token) ?>"><div class="audit-modal-body"><label class="audit-field-label" for="audit-division">Division</label><select id="audit-division" class="audit-field-box" name="division_id"><?php foreach ($reports as $report): ?><option value="<?= (int) ($report['division_id'] ?? 0) ?>"><?= $escape($report['division']) ?></option><?php endforeach; ?></select><label class="audit-field-label" for="audit-type">Discrepancy type</label><select id="audit-type" class="audit-field-box" name="type"><option value="MissingReceipt">Missing receipt</option><option value="FundHoarding">Fund hoarding</option><option value="HighVoidRate">High void rate</option></select><label class="audit-field-label" for="audit-reference">Report or ledger reference</label><input id="audit-reference" class="audit-field-box" name="reference" required maxlength="100"><label class="audit-field-label" for="audit-amount">Amount (LKR)</label><input id="audit-amount" class="audit-field-box" name="amount" type="number" min="0.01" step="0.01" required><label class="audit-field-label" for="audit-reason">Discrepancy reason</label><textarea id="audit-reason" class="audit-textarea" name="reason" required maxlength="1000"></textarea></div><div class="audit-modal-foot-clarify"><button type="button" class="audit-btn-cancel-border" data-modal-close>Cancel</button><button type="submit" class="audit-btn-send">Create audit flag</button></div></form></div></div>

<div class="audit-overlay" id="clarify-modal"><div class="audit-modal audit-clarify-modal"><div class="audit-modal-head"><div><h1>Request clarification</h1><p>The request goes to the Divisional Treasurer; the Divisional Coordinator is notified.</p></div><button type="button" class="audit-close-x" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button></div><form method="post" action="<?= ROOT ?>/zonaltreasurer/clarify"><input type="hidden" name="csrf_token" value="<?= $escape($csrf_token) ?>"><input type="hidden" name="flag_id"><div class="audit-modal-body"><label class="audit-field-label">Audit query</label><textarea class="audit-textarea" name="query" required maxlength="1000" placeholder="Request the missing evidence or explanation."></textarea><div class="audit-field-box">Response deadline: 7 business days</div></div><div class="audit-modal-foot-clarify"><button type="button" class="audit-btn-cancel-border" data-modal-close>Cancel</button><button type="submit" class="audit-btn-send">Send clarification request</button></div></form></div></div>

<div class="audit-overlay" id="resolve-modal"><div class="audit-modal audit-clarify-modal"><div class="audit-modal-head"><div><h1>Resolve audit flag</h1><p>Resolving closes the flag in the zonal review; NYSC sign-off stays separate.</p></div><button type="button" class="audit-close-x" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button></div><form method="post" action="<?= ROOT ?>/zonaltreasurer/resolve"><input type="hidden" name="csrf_token" value="<?= $escape($csrf_token) ?>"><input type="hidden" name="flag_id"><div class="audit-modal-body"><label class="audit-field-label">Resolution note</label><textarea class="audit-textarea" name="resolution_note" required maxlength="1000"></textarea></div><div class="audit-modal-foot-clarify"><button type="button" class="audit-btn-cancel-border" data-modal-close>Cancel</button><button type="submit" class="audit-btn-send">Resolve flag</button></div></form></div></div>

<div class="audit-overlay" id="escalate-modal"><div class="audit-modal audit-clarify-modal"><div class="audit-modal-head"><div><h1>Escalate to NYSC</h1><p>NYSC provides final authority; this does not lock a division ledger.</p></div><button type="button" class="audit-close-x" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button></div><form method="post" action="<?= ROOT ?>/zonaltreasurer/escalate"><input type="hidden" name="csrf_token" value="<?= $escape($csrf_token) ?>"><input type="hidden" name="flag_id"><div class="audit-modal-body"><label class="audit-field-label">Escalation reason</label><textarea class="audit-textarea" name="escalation_reason" required maxlength="1000"></textarea></div><div class="audit-modal-foot-clarify"><button type="button" class="audit-btn-cancel-border" data-modal-close>Cancel</button><button type="submit" class="audit-btn-send">Escalate flag</button></div></form></div></div>


<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
