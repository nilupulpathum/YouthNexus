<?php
$e = static fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$money = static fn($v) => 'LKR ' . number_format((float) $v, 2);
$dateLabel = static fn($v) => $v ? date('d M Y', strtotime((string) $v)) : '—';
$title = 'Club Funds - YouthNexus';
$pageTitle = 'Club Funds';
$pageDescription = 'Request divisional funds and view allocation history.';
$currentRoute = 'clubfunds';
$pageStyles = [ROOT . '/assets/css/tokens.css', ROOT . '/assets/css/divisional-workflows.css', ROOT . '/assets/css/club-funds.css?v=64a'];
$pageScripts = [
    ROOT . '/assets/js/divisional-workflows.js',
    ROOT . '/assets/js/divisional-pagination.js',
    ROOT . '/assets/js/club-funds.js',
];
require __DIR__ . '/../layouts/dashboard-start.view.php';
$open = [];
foreach ($issues as $issue) {
    if ($issue->status !== 'Resolved') $open[(int) $issue->allocation_id] = $issue;
}
$incoming = array_values(array_filter($records, static fn($r) => $r->status === 'Processing' && $r->managed_dispatch));
$history = array_values(array_filter($records, static fn($r) => !($r->status === 'Processing' && $r->managed_dispatch)));
$statusLabels = ['PendingApproval' => 'Pending approval', 'Processing' => 'Processing', 'Completed' => 'Completed', 'Rejected' => 'Rejected', 'Failed' => 'Failed'];
$categories = ['Sports Development', 'Digital Skills', 'Cultural Arts', 'Leadership Training', 'General Youth Programs', 'Community Service', 'Equipment Grant', 'Event Grant', 'Transport', 'Other'];
?>
<div class="dw-page cf-page" data-club-funds>
    <?php if ($flash): ?>
        <div class="dw-alert dw-alert--<?= $flash['type'] === 'success' ? 'success' : 'error' ?>" role="<?= $flash['type'] === 'success' ? 'status' : 'alert' ?>"><?= $e($flash['message']) ?></div>
    <?php endif; ?>
    <div class="cf-toolbar cf-actions"><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/clubfundcancel"><?= yn_icon('file') ?> Cancellation requests &amp; history</a><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/club/ledger"><?= yn_icon('file') ?> View club ledger</a></div>
    <section class="dw-panel">
        <header class="dw-panel__header"><div><h2>Request funds</h2><p>Submit a request to your division. New completed allocations credit your club ledger when the division records the full disbursement.</p></div></header>
        <div class="dw-panel__body">
            <form class="cf-form" method="post" action="<?= ROOT ?>/clubfunds/request">
                <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
                <input type="hidden" name="request_token" value="<?= $e($requestToken) ?>">
                <label class="dw-field"><span class="cf-label">Amount (LKR) <span aria-hidden="true">*</span></span><input type="number" name="amount" min="0.01" max="9999999999999.99" step="0.01" placeholder="0.00" required></label>
                <label class="dw-field"><span class="cf-label">Category <span aria-hidden="true">*</span></span><select name="category" required><option value="" disabled selected>Select fund category</option><?php foreach ($categories as $category): ?><option value="<?= $e($category) ?>"><?= $e($category) ?></option><?php endforeach; ?></select></label>
                <label class="dw-field"><span class="cf-label">Preferred payment method</span><select name="method"><option value="RTGS">Bank transfer / RTGS</option><option value="ChequeSLIPS">Cheque / SLIPS</option></select></label>
                <label class="dw-field cf-wide"><span class="cf-label">Purpose &amp; description <span aria-hidden="true">*</span></span><textarea name="purpose" maxlength="2000" rows="3" placeholder="Describe what the funding will be used for" required></textarea></label>
                <div class="cf-form-actions cf-wide"><button class="dw-button dw-button--primary" type="submit"><?= yn_icon('plus') ?> Submit request</button><span>Active, verified receiving account required. For Other, describe the category in the purpose field.</span></div>
            </form>
        </div>
    </section>
    <section class="dw-panel cf-records">
        <header class="dw-panel__header"><div><h2>Incoming funds</h2><p>Legacy pending transfers only; settle these before deploying the direct-posting workflow.</p></div><span class="dw-status dw-status--processing"><?= count($incoming) ?> awaiting receipt</span></header>
        <?php if (!$incoming): ?>
            <?php $emptyTitle = 'No funds awaiting receipt'; $emptyMessage = 'New allocations appear in history as completed transfers.'; $emptyVisible = true; $emptyIcon = 'file'; $emptyClass = 'cf-empty'; require __DIR__ . '/../partials/empty-state.view.php'; ?>
        <?php else: ?>
            <div class="dw-table-wrap"><table class="dw-table yn-table cf-table"><thead><tr><th>Reference / date</th><th>Purpose</th><th>Amount</th><th>Status</th><th>Action</th></tr></thead><tbody>
            <?php foreach ($incoming as $r): $id = (int) $r->allocation_id; $issue = $open[$id] ?? null; $held=in_array($r->cancellation_action??null,['Request','Confirm','Approve'],true); ?>
                <tr>
                    <td><strong class="cf-reference"><?= $e($r->reference_no) ?></strong><span class="cf-muted"><?= $e($dateLabel($r->transfer_date)) ?></span></td>
                    <td><strong><?= $e($r->fund_category ?: 'General') ?></strong><span class="cf-muted"><?= $e($r->purpose_description) ?></span></td>
                    <td class="cf-amount"><?= $money($r->amount) ?></td>
                    <td><span class="dw-status dw-status--<?= $issue ? 'open' : 'processing' ?>"><?= $held ? 'Cancellation review' : ($issue ? 'Receipt held' : 'Awaiting receipt') ?></span><?php if ($issue): ?><span class="cf-muted"><?= $e($issue->status) ?></span><?php endif; ?></td>
                    <td><div class="cf-actions"><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/clubfundreconcile/index/<?= $id ?>">View historical evidence</a></div></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
    </section>
    <section class="dw-panel cf-records">
        <header class="dw-panel__header"><div><h2>Request &amp; allocation history</h2><p>Submitted requests, decisions and completed transfers.</p></div><span class="dw-count" data-cf-history-count><?= count($history) ?> <?= count($history) === 1 ? 'record' : 'records' ?></span></header>
        <?php if ($history): ?>
            <div class="dw-panel__body">
                <div class="dw-toolbar" aria-label="Filter fund history">
                    <div class="dw-toolbar__search dw-search dw-search--plain">
                        <label class="visually-hidden" for="cf-history-search">Search fund history</label>
                        <input id="cf-history-search" type="search" placeholder="Search reference, category, or purpose..." autocomplete="off">
                    </div>
                    <select id="cf-history-status" class="dw-input" aria-label="Filter by status">
                        <option value="">All statuses</option>
                        <option value="pendingapproval">Pending approval</option>
                        <option value="processing">Processing</option>
                        <option value="completed">Completed</option>
                        <option value="rejected">Rejected</option>
                        <option value="failed">Failed</option>
                    </select>
                    <button type="button" class="dw-button dw-button--secondary" data-cf-history-reset>Reset</button>
                </div>
            </div>
        <?php endif; ?>
        <?php if (!$history): ?>
            <?php $emptyTitle = 'No fund records yet'; $emptyMessage = 'Your submitted requests and completed allocations will appear here.'; $emptyVisible = true; $emptyIcon = 'file'; $emptyClass = 'cf-empty'; require __DIR__ . '/../partials/empty-state.view.php'; ?>
        <?php else: ?>
            <div class="dw-table-wrap"><table class="dw-table yn-table cf-table"><thead><tr><th>Reference / date</th><th>Purpose</th><th>Amount</th><th>Status</th><th>Details</th></tr></thead><tbody id="cf-history-body">
            <?php foreach ($history as $r): ?>
                <tr data-filter-match="true"
                    data-search="<?= $e(strtolower(implode(' ', [$r->reference_no ?? '', $r->fund_category ?? '', $r->purpose_description ?? '']))) ?>"
                    data-status="<?= $e(strtolower((string) ($r->status ?? ''))) ?>"><td><strong class="cf-reference"><?= $e($r->reference_no) ?></strong><span class="cf-muted"><?= $e($dateLabel($r->transfer_date)) ?></span></td><td><strong><?= $e($r->fund_category ?: 'General') ?></strong><span class="cf-muted"><?= $e($r->purpose_description) ?></span></td><td class="cf-amount"><?= $money($r->amount) ?></td><td><span class="dw-status dw-status--<?= $e(strtolower($r->status)) ?>"><?= $e(($r->cancellation_action??null)==='Execute'?'Cancelled / reversed':($statusLabels[$r->status] ?? $r->status)) ?></span></td><td>
                    <?php if ($r->status === 'Rejected'): ?><span class="cf-muted"><?= $e($r->rejection_reason ?: 'Reason not recorded') ?></span>
                    <?php elseif ($r->status === 'Processing'): ?><span class="cf-muted">Legacy transfer; contact the division for reconciliation.</span>
                    <?php elseif ($r->status === 'Completed'): ?><span class="cf-muted"><?= $r->managed_dispatch ? 'Completed allocation' : 'Historical completed transfer' ?></span>
                    <?php elseif (($r->cancellation_action??null)==='Execute'): ?><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/clubfundcancel/index/<?= (int)$r->allocation_id ?>">Cancellation history</a><?php elseif ($r->status === 'PendingApproval'): ?><span class="cf-muted">Awaiting division review</span>
                    <?php else: ?>—<?php endif; ?>
                    <?php if ($r->status==='Completed' || (in_array($r->status,['Processing','Failed'],true) && $r->managed_dispatch)): ?><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/clubfundreconcile/index/<?= (int)$r->allocation_id ?>">Evidence &amp; history</a><?php endif; ?>
                </td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
            <nav class="yn-pagination" data-yn-pagination data-yn-page-target="cf-history-body" data-yn-page-size="10"></nav>
            <?php $emptyTitle = 'No matching fund records'; $emptyMessage = 'Try clearing or adjusting your search and status filter.'; $emptyVisible = false; require __DIR__ . '/../partials/divisional/empty-state.view.php'; ?>
        <?php endif; ?>
    </section>
    <div id="cf-issues">
        <?php $issueSender = false; $issueBase = 'clubfunds/resolveissue'; $clubFundUi = true; require __DIR__ . '/../partials/divisional/club-fund-issues.view.php'; ?>
    </div>

</div>
<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
