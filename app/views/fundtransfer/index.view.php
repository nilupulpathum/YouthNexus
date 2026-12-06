<?php
/**
 * Fund Transfer — NYSC Administration
 * Main dashboard showing transfer ledger, aggregate stats, and reactive popup modals.
 */
$title                   = $title ?? 'Fund Transfer — YouthNexus';
$pageTitle               = $pageTitle ?? ($isZonalDemo ? 'Zonal Fund Distribution & Division Ledger' : 'National Fund Disbursement & Zonal Ledger');
$pageDescription         = $pageDescription ?? ($isZonalDemo ? 'Demo: distribute NYSC funds received by Gampaha Zone to its divisions.' : 'Manage inter-governmental grants, RTGS clearance, and zonal treasury allocations.');
$transferRoute = $transferRoute ?? 'fundtransfer';
$listRoute = $listRoute ?? $transferRoute;
$isZonalDemo = $isZonalDemo ?? false;
$currentRoute = $listRoute;
$unreadNotificationCount = $isZonalDemo ? 2 : 0;
$pageStyles = [ROOT . '/assets/css/fundtransfer.css?v=20261207'];

require __DIR__ . '/../layouts/dashboard-start.view.php';

// Formatters
$fmtLKR  = fn($v) => 'LKR ' . number_format((float)$v, 2);
$fmtDate = fn($d) => $d ? date('Y-m-d', strtotime($d)) : '—';
$fmtDisplayDate = fn($d) => $d ? date('M j, Y', strtotime($d)) : '—';

$qLabel       = $stats['quarter_label'] ?? ('Q4 ' . date('Y'));
$budgetCap    = (float)($stats['budget_cap'] ?? 0);
$yearTotal    = (float)($stats['year_total'] ?? 0);
$remBudget    = (float)($stats['remaining_budget'] ?? max(0, $budgetCap - $yearTotal));
$utilizedPct  = (int)($stats['utilized_pct'] ?? 0);
$coreAccount  = $stats['core_account'] ?? null;
$budgetYear   = (int)($stats['budget_year'] ?? date('Y'));

// Filter states
$activeSearch  = htmlspecialchars($filters['search'] ?? '', ENT_QUOTES);
$activeZone    = (int)($filters['zone_id'] ?? 0);
$activeStatus  = $filters['status'] ?? 'All';
$activeQuarter = $filters['quarter'] ?? '';

// Flash session
$old          = $_SESSION['form_old']    ?? [];
$errors       = $_SESSION['form_errors'] ?? [];
$flashSuccess = $_SESSION['flash_success'] ?? null;
$budgetErrors = $_SESSION['budget_errors'] ?? [];
$budgetOld    = $_SESSION['budget_old'] ?? [];
unset(
    $_SESSION['form_old'],
    $_SESSION['form_errors'],
    $_SESSION['flash_success'],
    $_SESSION['budget_errors'],
    $_SESSION['budget_old']
);

$budgetHasError   = !empty($budgetErrors);
$budgetFormYear   = !empty($budgetOld['fiscal_year']) ? (int)$budgetOld['fiscal_year'] : $budgetYear;
$budgetFormAmount = (isset($budgetOld['amount']) && $budgetOld['amount'] !== '')
    ? $budgetOld['amount']
    : number_format($budgetCap, 2, '.', '');
?>


<div class="fund-transfer-module">

    <!-- Top Action Bar -->
    <div class="ft-header-bar ft-action-row db-action-row">
        <div class="ft-header-actions">
            <a href="<?= ROOT ?>/fundtransfer/accounts" class="ft-btn ft-btn-outline" id="btnManageBankAccounts" title="Configure receiving accounts for provincial zones">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="21" width="18" height="2" rx="1"/><polygon points="12 2 2 7 22 7"/><line x1="5" y1="10" x2="5" y2="18"/><line x1="10" y1="10" x2="10" y2="18"/><line x1="14" y1="10" x2="14" y2="18"/><line x1="19" y1="10" x2="19" y2="18"/></svg>
                Manage Bank Accounts
            </a>
            <a href="<?= ROOT ?>/<?= htmlspecialchars($transferRoute) ?>/exportledger?<?= http_build_query($filters) ?>" class="ft-btn ft-btn-outline db-secondary-action" id="btnDownloadLedger" title="Export Ledger to CSV">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                Download Ledger
            </a>
            <button type="button" class="ft-btn ft-btn-primary db-primary-action" id="btnOpenCreateModal" aria-haspopup="dialog">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                New Fund Allocation
            </button>
        </div>
    </div>

    <?php if (!empty($flashSuccess)): ?>
        <div class="ft-alert ft-alert-success" role="status">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M20 6L9 17l-5-5"/></svg>
            <span><?= htmlspecialchars($flashSuccess, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
    <?php endif; ?>
    <?php if (!empty($errors['general'])): ?>
        <div class="ft-alert ft-alert-error" role="alert"><?= htmlspecialchars($errors['general'], ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if (!empty($budgetErrors['general'])): ?>
        <div class="ft-alert ft-alert-error" role="alert"><?= htmlspecialchars($budgetErrors['general'], ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if (!empty($budgetErrors['fiscal_year']) || !empty($budgetErrors['amount'])): ?>
        <div class="ft-alert ft-alert-error" role="alert">
            <?= htmlspecialchars(implode(' ', array_filter([$budgetErrors['fiscal_year'] ?? '', $budgetErrors['amount'] ?? ''])), ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <!-- Stat Cards (3 Cards) -->
    <div class="ft-cards-row">
        <!-- 1. Disbursed This Quarter -->
        <div class="ft-stat-card">
            <div class="ft-stat-head">
                <span class="ft-stat-title">Disbursed This Quarter</span>
                <span class="ft-badge ft-badge-blue"><?= htmlspecialchars($qLabel) ?></span>
            </div>
            <div class="ft-stat-big"><?= $fmtLKR($stats['quarter_total'] ?? 0) ?></div>
            <div class="ft-stat-sub">Total across <?= count($zones) ?> <?= $isZonalDemo ? 'Divisions' : 'Zonal Offices' ?></div>
        </div>

        <!-- 2. Awaiting Settlement -->
        <div class="ft-stat-card">
            <div class="ft-stat-head">
                <span class="ft-stat-title">Awaiting Settlement</span>
                <?php if (($stats['in_flight_count'] ?? 0) > 0): ?>
                    <span class="ft-badge ft-badge-yellow">Needs Action</span>
                <?php endif; ?>
            </div>
            <div class="ft-stat-big">
                <?= (int)($stats['in_flight_count'] ?? 0) ?>
                <span class="ft-stat-unit">Transfers in-flight</span>
            </div>
            <div class="ft-stat-sub"><?= $fmtLKR($stats['in_flight_total'] ?? 0) ?> awaiting settlement</div>
        </div>

        <!-- 3. Budget Cap & Utilization -->
        <div class="ft-stat-card ft-stat-card-budget">
            <div class="ft-stat-head">
                <span class="ft-stat-title"><?= $isZonalDemo ? 'NYSC FUNDS RECEIVED' : 'ANNUAL BUDGET' ?> <?= $budgetYear ?></span>
                <div class="ft-stat-head-actions">
                    <span class="ft-badge ft-badge-blue"><?= $utilizedPct ?>% Utilized</span>
                    <?php if (!$isZonalDemo): ?>
                        <button type="button" class="ft-btn-edit-budget" id="btnEditBudget" title="Edit annual budget" aria-haspopup="dialog" aria-controls="budgetEditModal">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
                            Edit
                        </button>
                    <?php endif; ?>
                </div>
            </div>
            <div class="ft-stat-big"><?= $fmtLKR($budgetCap) ?></div>
            <div class="ft-stat-sub">Available: <?= $fmtLKR($remBudget) ?></div><div class="ft-stat-sub">Cap: LKR <?= number_format($budgetCap / 1000000, 1) ?>M &nbsp;&bull;&nbsp; Rem: LKR <?= number_format($remBudget / 1000000, 1) ?>M</div>
            <div class="ft-progress-wrap" title="<?= $utilizedPct ?>% Utilized">
                <div class="ft-progress-bar" style="width: <?= min(100, $utilizedPct) ?>%;"></div>
            </div>
        </div>
    </div>

    <!-- Search & Filters (attendance-style toolbar) -->
    <?php
    $ftActiveFilters = 0;
    if ($activeZone > 0) $ftActiveFilters++;
    if (!empty($activeQuarter)) $ftActiveFilters++;
    if ($activeStatus !== 'All') $ftActiveFilters++;
    ?>
    <form method="GET" action="<?= ROOT ?>/<?= htmlspecialchars($listRoute) ?>" id="ftFilterForm">
        <div class="ft-toolbar">
            <div class="ft-search-group">
                <div class="ft-search-input-wrapper">
                    <input type="text" name="search" id="ftSearchInput" class="ft-search-input" placeholder="Search recipient, reference, or purpose..." aria-label="Search fund transfers" autocomplete="off" value="<?= htmlspecialchars($activeSearch ?? '', ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <span class="ft-search-icon" aria-hidden="true">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                </span>
            </div>
            <button type="button" class="ft-filter-btn" id="ftFilterBtn" aria-expanded="<?= $ftActiveFilters > 0 ? 'true' : 'false' ?>" aria-controls="ftFilterPanel">
                Filters
                <span class="ft-filter-count<?= $ftActiveFilters > 0 ? '' : ' hidden' ?>" id="ftFilterCount"><?= $ftActiveFilters ?></span>
            </button>
        </div>

        <div class="ft-filter-panel<?= $ftActiveFilters > 0 ? ' open' : '' ?>" id="ftFilterPanel">
            <div class="ft-filter-grid">
                <div class="ft-filter-field">
                    <label for="ftFilterZone"><?= $isZonalDemo ? 'TARGET DIVISION' : 'ZONAL OFFICE' ?></label>
                    <select name="zone_id" id="ftFilterZone">
                        <option value=""><?= $isZonalDemo ? 'All Divisions' : 'All Zones' ?> (<?= count($zones) ?>)</option>
                        <?php foreach ($zones as $z): ?>
                            <option value="<?= (int)$z->zonal_id ?>" <?= $activeZone === (int)$z->zonal_id ? 'selected' : '' ?>>
                                <?= htmlspecialchars($z->zonal_name) ?><?= !empty($z->province) ? ' — ' . htmlspecialchars($z->province) : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="ft-filter-field">
                    <label for="ftFilterQuarter">FISCAL QUARTER</label>
                    <select name="quarter" id="ftFilterQuarter">
                        <option value="">All Quarters (current: <?= htmlspecialchars($qLabel) ?>)</option>
                        <option value="Q1" <?= $activeQuarter === 'Q1' ? 'selected' : '' ?>>Quarter 1 (Q1 <?= date('Y') ?>)</option>
                        <option value="Q2" <?= $activeQuarter === 'Q2' ? 'selected' : '' ?>>Quarter 2 (Q2 <?= date('Y') ?>)</option>
                        <option value="Q3" <?= $activeQuarter === 'Q3' ? 'selected' : '' ?>>Quarter 3 (Q3 <?= date('Y') ?>)</option>
                        <option value="Q4" <?= $activeQuarter === 'Q4' ? 'selected' : '' ?>>Quarter 4 (Q4 <?= date('Y') ?>)</option>
                    </select>
                </div>

                <div class="ft-filter-field">
                    <label for="ftFilterStatus">TRANSFER STATUS</label>
                    <select name="status" id="ftFilterStatus">
                        <option value="All" <?= $activeStatus === 'All' ? 'selected' : '' ?>>All Statuses</option>
                        <option value="Processing" <?= $activeStatus === 'Processing' ? 'selected' : '' ?>>Processing</option>
                        <option value="Completed" <?= $activeStatus === 'Completed' ? 'selected' : '' ?>>Completed</option>
                        <option value="Failed" <?= $activeStatus === 'Failed' ? 'selected' : '' ?>>Failed</option>
                    </select>
                </div>
            </div>

            <div class="ft-filter-actions">
                <button type="submit" class="ft-btn ft-btn-sm ft-btn-filter">Apply Filters</button>
                <a href="<?= ROOT ?>/<?= htmlspecialchars($listRoute) ?>" class="ft-btn ft-btn-sm ft-btn-clear">Reset</a>
            </div>
        </div>
    </form>

    <!-- Transfers Table -->
    <div class="ft-table-card">
        <table class="ft-table" id="transfersTable">
            <thead>
                <tr>
                    <th>DATE &amp; REF</th>
                    <th><?= $isZonalDemo ? 'TARGET DIVISION' : 'TARGET ZONAL OFFICE' ?></th>
                    <th>ACCOUNT &amp; PURPOSE</th>
                    <th>AMOUNT (LKR)</th>
                    <th>STATUS</th>
                    <th>ACTIONS</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($transfers)): ?>
                    <tr>
                        <td colspan="6" class="ft-empty-td">
                            <div class="ft-empty-state">
                            <span class="ft-empty-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" width="38" height="38" fill="none" stroke="currentColor" stroke-width="1.4"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                            </span>
                                <h3>No fund transfers match your criteria</h3>
                                <p>Try adjusting your search terms or filters above, or authorize a new allocation.</p>
                            </div>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($transfers as $t):
                        $isProcessing = ($t->status === 'Processing');
                        $accountText  = 'A/C •••• ' . substr($t->account_number ?? '0000', -4);
                        $hubDetail    = trim(($t->target_province ?? '') . ($t->target_hub_name ? ' - ' . $t->target_hub_name : ''));
                    ?>
                    <tr class="ft-row" id="rowAlloc<?= (int)$t->allocation_id ?>">
                        <td class="ft-td-date">
                            <strong class="ft-val-date"><?= $fmtDate($t->transfer_date) ?></strong>
                            <div class="ft-val-ref"><?= htmlspecialchars($t->reference_no) ?></div>
                        </td>
                        <td class="ft-td-zone">
                            <strong class="ft-val-zone"><?= htmlspecialchars($t->target_zone_name ?? 'Zonal Office') ?></strong>
                            <div class="ft-val-sub"><?= htmlspecialchars($hubDetail ?: 'Zonal Administrative Hub') ?></div>
                        </td>
                        <td class="ft-td-method">
                            <div class="ft-val-method"><?= htmlspecialchars($accountText) ?></div>
                            <div class="ft-val-sub" title="<?= htmlspecialchars($t->purpose_description) ?>">
                                <?= htmlspecialchars(mb_strimwidth($t->purpose_description, 0, 42, '…')) ?>
                            </div>
                        </td>
                        <td class="ft-td-amount">
                            <span class="ft-amount-outflow">- LKR <?= number_format((float)$t->amount, 2) ?></span>
                        </td>
                        <td class="ft-td-status">
                            <?php if ($isProcessing): ?>
                                <span class="ft-badge ft-badge-yellow">Processing</span>
                            <?php elseif ($t->status === 'Completed'): ?>
                                <span class="ft-badge ft-badge-green">Completed</span>
                            <?php else: ?>
                                <span class="ft-badge ft-badge-red"><?= htmlspecialchars($t->status) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="ft-td-actions">
                            <button type="button" class="ft-link-btn ft-btn-view-details"
                                data-id="<?= (int)$t->allocation_id ?>"
                                data-ref="<?= htmlspecialchars($t->reference_no, ENT_QUOTES) ?>"
                                data-status="<?= htmlspecialchars($t->status, ENT_QUOTES) ?>"
                                data-amount="<?= number_format((float)$t->amount, 2) ?>"
                                data-datetime="<?= date('Y-m-d - h:i A', strtotime($t->created_at)) ?>"
                                data-date="<?= date('F j, Y', strtotime($t->transfer_date)) ?>"
                                data-zone="<?= htmlspecialchars(($t->target_zone_name ?? '') . ($hubDetail ? " ({$hubDetail})" : ''), ENT_QUOTES) ?>"
                                data-sender-bank="<?= htmlspecialchars($t->source_bank_name ?? $t->bank_name ?? 'Bank of Ceylon', ENT_QUOTES) ?>"
                                data-sender-branch="<?= htmlspecialchars($t->source_branch_name ?? $t->branch_name ?? 'Colombo Fort (001)', ENT_QUOTES) ?>"
                                data-sender-account="<?= htmlspecialchars($t->source_account_number ?? $t->account_number ?? '8620-0012-3456-7890', ENT_QUOTES) ?>"
                                data-sender-label="<?= htmlspecialchars($t->source_account_name ?? $t->bank_account_name ?? 'NYSC Colombo Operational Fund', ENT_QUOTES) ?>"
                                data-recipient-bank="<?= htmlspecialchars($t->recipient_bank_name ?? 'People\'s Bank', ENT_QUOTES) ?>"
                                data-recipient-branch="<?= htmlspecialchars($t->recipient_branch_name ?? 'Zonal Branch', ENT_QUOTES) ?>"
                                data-recipient-account="<?= htmlspecialchars($t->recipient_account_number ?? '—', ENT_QUOTES) ?>"
                                data-recipient-label="<?= htmlspecialchars($t->recipient_account_name ?? 'Zonal Treasury Fund', ENT_QUOTES) ?>"
                                data-bank="<?= htmlspecialchars($t->recipient_bank_name ?? $t->bank_name ?? 'Bank of Ceylon', ENT_QUOTES) ?>"
                                data-branch="<?= htmlspecialchars($t->recipient_branch_name ?? $t->branch_name ?? 'Colombo Fort', ENT_QUOTES) ?>"
                                data-account="<?= htmlspecialchars($t->recipient_account_number ?? $t->account_number ?? '', ENT_QUOTES) ?>"
                                data-authorized="<?= htmlspecialchars($t->authorized_by_name ? $t->authorized_by_name . ' (' . ($t->authorizer_role ?? 'NYSC Admin') . ')' : 'NYSC Administrator', ENT_QUOTES) ?>"
                                data-purpose="<?= htmlspecialchars($t->purpose_description, ENT_QUOTES) ?>"
                                data-receipt="<?= !empty($t->receipt_url) ? htmlspecialchars(ROOT . '/financereceipt/showallocation/' . (int)$t->allocation_id, ENT_QUOTES) : '' ?>"
                                id="btnViewAlloc<?= (int)$t->allocation_id ?>">
                                View Details
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <!-- Table Footer -->
        <div class="ft-table-footer">
            <div class="ft-footer-count">
                Showing <strong><?= count($transfers) ?></strong> recorded <?= $isZonalDemo ? 'division' : 'zonal' ?> transfer<?= count($transfers) !== 1 ? 's' : '' ?> in FY <?= date('Y') ?>
            </div>
            <div class="ft-pages">
                <span class="ft-page-link ft-page-active">1</span>
            </div>
        </div>
    </div>

</div>

<!-- =========================================================================
     POPUP MODAL 0: Edit Annual Budget
     ========================================================================= -->
<?php if (!$isZonalDemo): ?>
<div class="ft-overlay" id="budgetEditModal" hidden aria-hidden="true" role="dialog" aria-labelledby="budgetModalTitle">
    <div class="ft-popup ft-popup-sm" id="budgetEditPopup">

        <div class="ft-popup-header">
            <div class="ft-popup-title">
                <div class="ft-header-icon" aria-hidden="true"></div>
                <div>
                    <h1 id="budgetModalTitle">Edit Annual Budget</h1>
                    <p>Increase the budget, reset it to zero, or start a new fiscal year.</p>
                </div>
            </div>
            <button type="button" class="ft-close-btn" id="btnCloseBudgetModal" aria-label="Close dialog">&times;</button>
        </div>

        <form method="POST" action="<?= ROOT ?>/fundtransfer/editbudget" id="budgetEditForm" class="ft-popup-body">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES) ?>">

            <div id="budgetErrorAlert" class="ft-alert ft-alert-error" hidden></div>

            <div class="ft-form-row">
                <div class="ft-field">
                    <label for="budget_fiscal_year">Fiscal Year <span class="ft-required">*</span></label>
                    <input type="number" class="ft-input" name="fiscal_year" id="budget_fiscal_year" min="2000" max="2100" step="1" value="<?= $budgetFormYear ?>" required>
                    <div class="ft-hint">Use next year to pre-load a fresh budget.</div>
                </div>
                <div class="ft-field">
                    <label for="budget_amount">Annual Budget (LKR) <span class="ft-required">*</span></label>
                    <div class="ft-amount-wrap">
                        <span class="ft-currency">LKR</span>
                        <input type="text" class="ft-input ft-amount-input" name="amount" id="budget_amount" inputmode="decimal" autocomplete="off" value="<?= htmlspecialchars($budgetFormAmount, ENT_QUOTES) ?>" required>
                    </div>
                    <div class="ft-hint">Set to 0 to close the year's budget.
                        <button type="button" class="ft-link-btn" id="btnResetBudgetZero">Reset to 0</button>
                    </div>
                </div>
            </div>

            <div class="ft-budget-note">
                <strong>Current utilization:</strong>
                <?= $fmtLKR($yearTotal) ?> disbursed of <?= $fmtLKR($budgetCap) ?>.
                Increasing the cap raises the available balance; setting it to 0 closes the year,
                and a new fiscal year can then be added for the next budget cycle.
            </div>
        </form>

        <div class="ft-popup-footer">
            <div class="ft-footer-buttons">
                <button type="button" class="ft-btn ft-btn-cancel" id="btnCancelBudgetModal">Cancel</button>
                <button type="submit" form="budgetEditForm" class="ft-btn ft-btn-authorize" id="btnSubmitBudget">
                    Save Annual Budget
                </button>
            </div>
        </div>

    </div>
</div>
<?php endif; ?>

<!-- =========================================================================
     POPUP MODAL 1: New Fund Allocation (from fundAllocation.php)
     ========================================================================= -->
<div class="ft-overlay" id="fundAllocationModal" hidden aria-hidden="true" role="dialog" aria-labelledby="allocModalTitle">
    <div class="ft-popup" id="fundAllocationPopup">

        <!-- Popup Header -->
        <div class="ft-popup-header">
            <div class="ft-popup-title">
                <div class="ft-header-icon" aria-hidden="true"></div>
                <div>
                    <h1 id="allocModalTitle">New Fund Allocation</h1>
                    <p><?= $isZonalDemo ? 'Transfer demo funds to a division under Gampaha Zone' : 'Transfer funds to zonal office ledger' ?></p>
                </div>
            </div>
            <button type="button" class="ft-close-btn" id="btnCloseAllocModal" aria-label="Close dialog">&times;</button>
        </div>

        <!-- Popup Form Body -->
        <form method="POST" action="<?= ROOT ?>/<?= htmlspecialchars($transferRoute) ?>/create" id="fundAllocationForm" class="ft-popup-body" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES) ?>">

            <div id="allocErrorAlert" class="ft-alert ft-alert-error" hidden></div>

            <!-- Target recipient -->
            <div class="ft-field">
                <label for="alloc_zone_id"><?= $isZonalDemo ? 'Target Division' : 'Target Zonal Office' ?> <span class="ft-required">*</span></label>
                <select class="ft-input" name="zone_id" id="alloc_zone_id" required>
                    <option value="">— Select <?= $isZonalDemo ? 'Target Division' : 'Target Zonal Office' ?> —</option>
                    <?php foreach ($zones as $z): ?>
                        <option value="<?= (int)$z->zonal_id ?>">
                            <?= htmlspecialchars($z->zonal_name) ?><?= !empty($z->province) ? ' — ' . htmlspecialchars($z->province) : '' ?><?= !empty($z->hub_name) ? ' (' . htmlspecialchars($z->hub_name) . ')' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Paired Settlement Accounts (Paying from -> Crediting to) -->
            <div class="ft-paired-accounts">
                <!-- 1. Sender: Paying From (NYSC HQ Core Account) -->
                <div class="ft-bank-box ft-bank-box-sender">
                    <div class="ft-bank-label">
                        <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 8 8 12 12 16"/><line x1="16" y1="12" x2="8" y2="12"/></svg>
                        Paying From (NYSC HQ)
                    </div>
                    <div class="ft-bank-content-row">
                        <div class="ft-bank-info">
                            <div class="ft-bank-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="21" width="18" height="2" rx="1"/><polygon points="12 2 2 7 22 7"/><line x1="5" y1="10" x2="5" y2="18"/><line x1="10" y1="10" x2="10" y2="18"/><line x1="14" y1="10" x2="14" y2="18"/><line x1="19" y1="10" x2="19" y2="18"/></svg>
                            </div>
                            <div>
                                <h2><?= htmlspecialchars($coreAccount->bank_name ?? 'Bank of Ceylon') ?>
                                    <span class="ft-bank-sub">(<?= htmlspecialchars($coreAccount->branch_name ?? 'Colombo Fort 001') ?>)</span>
                                </h2>
                                <p>Account: <?= htmlspecialchars($coreAccount->account_number ?? '8620-0012-3456-7890') ?> &nbsp;&bull;&nbsp; <?= htmlspecialchars($coreAccount->account_label ?? 'NYSC Colombo Operational Fund') ?></p>
                            </div>
                        </div>
                        <span class="ft-verified-badge"><?= $isZonalDemo ? 'Demo Zonal Account' : 'Verified Core Account' ?></span>
                    </div>
                    <input type="hidden" name="bank_account_id" value="<?= (int)($coreAccount->bank_account_id ?? 1) ?>">
                </div>

                <!-- 2. Recipient: Crediting To (Target Zonal Office Account) -->
                <div class="ft-bank-box ft-bank-box-recipient ft-state-empty" id="recipientAccountBox">
                    <div class="ft-bank-label">
                        <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 16 16 12 12 8"/><line x1="8" y1="12" x2="16" y2="12"/></svg>
                        Crediting To (Zonal Recipient)
                    </div>

                    <!-- State A: No zone selected yet -->
                    <div class="ft-bank-empty" id="recipientEmptyState">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                        <span>Select a target zonal office above to load registered recipient account.</span>
                    </div>

                    <!-- State B: Verified Account loaded -->
                    <div class="ft-bank-content-row" id="recipientLoadedState">
                        <div class="ft-bank-info">
                            <div class="ft-bank-icon ft-bank-icon-recipient" aria-hidden="true">
                                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
                            </div>
                            <div>
                                <h2 id="recipientBankName">— <span class="ft-bank-sub" id="recipientBranchName">—</span></h2>
                                <p>Account: <strong id="recipientAccountMasked" class="ft-account-code">—</strong> &nbsp;&bull;&nbsp; <span id="recipientAccountLabel">—</span></p>
                            </div>
                        </div>
                        <span class="ft-verified-badge" id="recipientBadge">Verified Zonal Account</span>
                    </div>

                    <!-- State C: Amber Warning when zone has no verified account -->
                    <div class="ft-bank-warning" id="recipientWarningState">
                        <div class="ft-warning-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                        </div>
                        <div class="ft-warning-text">
                            <strong>No verified bank account registered for this zone.</strong>
                            <p>An official commercial receiving account must be registered before tranches can be dispatched. You cannot enter an account number inline.</p>
                            <a href="<?= ROOT ?>/fundtransfer/accounts" class="ft-warning-link" target="_blank">
                                <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                                Register Zonal Bank Account in Management &rarr;
                            </a>
                        </div>
                    </div>

                    <input type="hidden" name="recipient_bank_account_id" id="alloc_recipient_bank_account_id" value="">
                </div>
            </div>

            <!-- Amount + Date Row -->
            <div class="ft-form-row">
                <div class="ft-field">
                    <label for="alloc_amount">Disbursement Amount (LKR) <span class="ft-required">*</span></label>
                    <div class="ft-amount-wrap">
                        <span class="ft-currency">LKR</span>
                        <input type="text" class="ft-input ft-amount-input" name="amount" id="alloc_amount" placeholder="500,000.00" required>
                    </div>
                    <div class="ft-hint" id="alloc_amount_words">Enter disbursement sum in Sri Lankan Rupees</div>
                </div>
                <div class="ft-field">
                    <label for="alloc_date">Transfer Date <span class="ft-required">*</span></label>
                    <input type="date" class="ft-input" name="transfer_date" id="alloc_date" value="<?= date('Y-m-d') ?>" required>
                    <div class="ft-hint">Value date for central settlement</div>
                </div>
            </div>

            <!-- Reference -->
            <div class="ft-field">
                <label for="alloc_reference">Reference / Cheque No. <span class="ft-required">*</span></label>
                <input type="text" class="ft-input" name="reference" id="alloc_reference" value="<?= htmlspecialchars($nextReference) ?>" required>
            </div>

            <!-- Receipt upload -->
            <div class="ft-field">
                <label for="alloc_receipt">Transfer Receipt <span class="ft-required">*</span></label>
                <input type="file" class="ft-input ft-file-input" name="receipt" id="alloc_receipt"
                       accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required>
                <div class="ft-hint">Upload the payment receipt (PDF, JPG or PNG, up to 5 MB). This is mandatory.</div>
            </div>

            <!-- Purpose & Description -->
            <div class="ft-field">
                <label for="alloc_purpose">Purpose &amp; Description <span class="ft-required">*</span></label>
                <textarea class="ft-input ft-textarea" name="purpose" id="alloc_purpose" rows="3" placeholder="e.g. Q4 Zonal Youth Club Grants &amp; Vocational Development Training Facility Support" required></textarea>
            </div>
        </form>

        <!-- Popup Footer -->
        <div class="ft-popup-footer">
    
            <div class="ft-footer-buttons">
                <button type="button" class="ft-btn ft-btn-cancel" id="btnCancelAllocModal">Cancel</button>
                <button type="submit" form="fundAllocationForm" class="ft-btn ft-btn-authorize" id="btnSubmitAlloc">
                    Authorize Transfer
                </button>
            </div>
        </div>

    </div>
</div>

<!-- =========================================================================
     POPUP MODAL 2: Transaction Details (from transferDetails.php)
     ========================================================================= -->
<div class="ft-overlay" id="transferDetailsModal" hidden aria-hidden="true" role="dialog" aria-labelledby="dtModalTitle">
    <div class="ft-popup ft-popup-wide" id="transferDetailsPopup">
        <div class="ft-top-strip"></div>

        <!-- Details Header -->
        <div class="ft-popup-header ft-details-header">
            <div class="ft-header-left">
                <h1 id="dtModalTitle">Transaction Details</h1>
                <span class="ft-ref-chip" id="dtModalRef">TRF-2026-0048</span>
        <span class="ft-status-chip" id="dtModalStatusChip">Processing</span>
                <p id="dtModalSubtitle">Fund disbursement for Divisional Secretariat Western Province Hub</p>
            </div>
            <button type="button" class="ft-close-btn ft-details-close" id="btnCloseDetailsModal" aria-label="Close dialog">&times;</button>
        </div>

        <!-- Amount Band -->
        <div class="ft-amount-band">
            <div>
                <div class="ft-amount-band-label">TRANSFER AMOUNT</div>
                <div class="ft-amount-band-value" id="dtModalAmount">LKR 750,000.00</div>
            </div>
            <div class="ft-amount-band-datetime" id="dtModalDatetime">2026-10-28 - 10:42 AM</div>
        </div>

        <!-- Three Info Cards Grid: Paying Account, Crediting Account, Payment & Clearance -->
        <div class="ft-details-grid ft-details-grid-3">
            <!-- 1. Paying Account (Source) -->
            <div class="ft-detail-info-card">
                <h2>Paying Account (HQ Source)</h2>
                <div class="ft-detail-row">
                    <span class="ft-dk">Source Organization</span>
                    <span class="ft-dv">NYSC Central Headquarters</span>
                </div>
                <div class="ft-detail-row">
                    <span class="ft-dk">Bank &amp; Branch</span>
                    <span class="ft-dv" id="dtModalSenderBank">Bank of Ceylon (Colombo Fort 001)</span>
                </div>
                <div class="ft-detail-row">
                    <span class="ft-dk">Account Number</span>
                    <span class="ft-dv">
                        <strong id="dtModalSenderAccount">8620-0012-3456-7890</strong>
                        <span class="ft-verified-tag" id="dtModalSenderBadge">(Verified Core Account)</span>
                    </span>
                </div>
                <div class="ft-detail-row">
                    <span class="ft-dk">Account Title</span>
                    <span class="ft-dv" id="dtModalSenderLabel">NYSC Colombo Operational Fund</span>
                </div>
            </div>

            <!-- 2. Crediting Account (Recipient) -->
            <div class="ft-detail-info-card">
                <h2>Crediting Account (Recipient)</h2>
                <div class="ft-detail-row">
                    <span class="ft-dk"><?= $isZonalDemo ? 'Target Division' : 'Target Zonal Office' ?></span>
                    <span class="ft-dv" id="dtModalZone">Colombo Zone</span>
                </div>
                <div class="ft-detail-row">
                    <span class="ft-dk">Receiving Bank</span>
                    <span class="ft-dv" id="dtModalRecipientBank">People's Bank</span>
                </div>
                <div class="ft-detail-row">
                    <span class="ft-dk">Account Number</span>
                    <span class="ft-dv">
                        <strong id="dtModalRecipientAccount">—</strong>
                        <span class="ft-verified-tag" id="dtModalRecipientBadge">(Verified Zonal Account)</span>
                    </span>
                </div>
                <div class="ft-detail-row">
                    <span class="ft-dk">Beneficiary Title</span>
                    <span class="ft-dv" id="dtModalRecipientLabel">Zonal Treasury Fund</span>
                </div>
            </div>

            <!-- 3. Payment & Central Authorization -->
            <div class="ft-detail-info-card">
                <h2>Payment &amp; Clearance</h2>
                <div class="ft-detail-row">
                    <span class="ft-dk">Reference No.</span>
                    <span class="ft-dv" id="dtModalRef2">TRF-2026-0048</span>
                </div>
                <div class="ft-detail-row">
                    <span class="ft-dk">Value Date</span>
                    <span class="ft-dv" id="dtModalDate">October 28, 2026</span>
                </div>
                <div class="ft-detail-row">
                    <span class="ft-dk">Authorized By</span>
                    <span class="ft-dv" id="dtModalAuthorized">N. Fernando (Divisional Secretariat)</span>
                </div>
            </div>
        </div>

        <!-- Purpose & Description Box -->
        <div class="ft-purpose-wrap">
            <h2>Purpose &amp; Description</h2>
            <div class="ft-purpose-box" id="dtModalPurpose">
                Annual Youth Club Tech Grants &amp; Agro Seed Capital Tranche 2
            </div>
        </div>

        <!-- Details Footer -->
        <div class="ft-popup-footer ft-details-footer">
            <button type="button" class="ft-btn ft-btn-close" id="btnCloseDetailsModal2">Close</button>
            <a href="#" class="ft-btn ft-btn-outline" id="btnViewReceipt" target="_blank" rel="noopener" hidden>
                View Uploaded Receipt
            </a>
            <a href="#" class="ft-btn ft-btn-download" id="btnReceiptDownload" target="_blank">
                Print Receipt / Save PDF
            </a>
        </div>

    </div>
</div>

<script>
    window.YouthNexusFundTransfer = {
        rootUrl: <?= json_encode(ROOT) ?>,
        route: <?= json_encode($transferRoute) ?>,
        listRoute: <?= json_encode($listRoute) ?>,
        csrfToken: <?= json_encode($csrf_token) ?>,
        zonalAccounts: <?= json_encode($zonalAccountsMap ?? []) ?>,
        budgetOpenOnLoad: <?= $budgetHasError ? 'true' : 'false' ?>,
    };

    // Filter panel toggle (attendance-style)
    (function () {
        var filterBtn   = document.getElementById('ftFilterBtn');
        var filterPanel = document.getElementById('ftFilterPanel');
        if (filterBtn && filterPanel) {
            filterBtn.addEventListener('click', function () {
                var open = filterPanel.classList.toggle('open');
                filterBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
        }
    })();
</script>
<script src="<?= ROOT ?>/assets/js/fundtransfer.js?v=20261207" defer></script>

<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
