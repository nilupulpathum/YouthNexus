<?php
/**
 * Manage Assets — NYSC Administration
 * National Asset Management & Logistics Module
 *
 * Layout and behaviour mirror the Divisional Treasurer Manage Assets screen:
 * three tabs (Pending Zone Requests, National Asset Catalog, Transfer History),
 * shared dw-* components and the status pill partial.
 */
require_once __DIR__ . '/../partials/icons.view.php';

$e = static fn($value) => htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
$requestRef = static fn($id) => 'AR-' . str_pad((string) $id, 4, '0', STR_PAD_LEFT);
$transferRef = static fn($id) => 'TRF-' . str_pad((string) $id, 4, '0', STR_PAD_LEFT);

$title                   = $title ?? 'Manage Assets — YouthNexus';
$pageTitle               = $pageTitle ?? 'National Asset Management & Logistics';
$pageDescription         = $pageDescription ?? 'Central logistics, zonal dispatch approvals, and inventory deficit surveillance.';
$currentRoute            = 'manageassets';
$pageStyles              = [
    ROOT . '/assets/css/divisional-workflows.css',
    ROOT . '/assets/css/divisional-tabs.css',
    ROOT . '/assets/css/manageassets.css?v=20261212',
];
$pageScripts             = [
    ROOT . '/assets/js/divisional-workflows.js',
    ROOT . '/assets/js/divisional-pagination.js',
    ROOT . '/assets/js/divisional-tabs.js',
    ROOT . '/assets/js/manageassets.js?v=20261212',
];

$pendingRequestCount = count($pendingZoneRequests ?? []);
$pendingDispatchCount = (int)($stats['pending_dispatches'] ?? 0);

$summaryCards = [
    [
        'value'    => number_format($stats['total_stock'] ?? 0),
        'label'    => 'Total Items In Stock',
        'badge'    => (int)($stats['catalog_count'] ?? 0) . ' catalog lines',
        'subtitle' => 'Units held at the national warehouse',
        'tone'     => 'blue',
        'target'   => 'catalog',
    ],
    [
        'value'    => number_format($stats['total_distributed'] ?? 0),
        'label'    => 'Total Distributed Assets',
        'badge'    => count($zones) . ' Zones',
        'subtitle' => 'Units accepted into zonal inventories',
        'tone'     => 'green',
        'target'   => 'transfers',
    ],
    [
        'value'    => number_format($pendingDispatchCount),
        'label'    => 'Dispatches Awaiting Acceptance',
        'badge'    => $pendingDispatchCount > 0 ? 'In Transit' : 'All Settled',
        'subtitle' => 'Pending zone acceptance',
        'tone'     => $pendingDispatchCount > 0 ? 'amber' : 'green',
        'target'   => 'transfers',
    ],
    [
        'value'    => number_format($pendingRequestCount),
        'label'    => 'Pending Zone Requests',
        'badge'    => $pendingRequestCount > 0 ? 'Needs Review' : 'Up to Date',
        'subtitle' => 'Requests waiting for a national decision',
        'tone'     => $pendingRequestCount > 0 ? 'amber' : 'green',
        'target'   => 'pending',
    ],
];

require __DIR__ . '/../layouts/dashboard-start.view.php';
?>

<section class="dw-page asset-module" aria-label="National asset management">

    <?php if (!empty($flashSuccess)): ?>
        <div class="dw-alert dw-alert--success" role="status">
            <?= yn_icon('check') ?><span><?= $e($flashSuccess) ?></span>
        </div>
    <?php endif; ?>
    <?php if (!empty($flashError)): ?>
        <div class="dw-alert dw-alert--error" role="status">
            <?= yn_icon('info') ?><span><?= $e($flashError) ?></span>
        </div>
    <?php endif; ?>

    <div class="dw-top-actions asset-actions">
        <a href="<?= ROOT ?>/manageassets/export?<?= http_build_query(['category' => $selCategory, 'search' => $searchQuery]) ?>" class="dw-button dw-button--secondary" id="btnExportReport" title="Export inventory to CSV">
            <?= yn_icon('download') ?> Export Inventory Report
        </a>
        <button type="button" class="dw-button dw-button--secondary" id="btnOpenDistribute">
            <?= yn_icon('upload') ?> Distribute to Zone
        </button>
        <button type="button" class="dw-button dw-button--primary db-primary-action" id="btnOpenAddStock">
            <?= yn_icon('plus') ?> Add National Stock
        </button>
    </div>

    <div class="dw-summary-grid" aria-label="National asset summary">
        <?php foreach ($summaryCards as $card): ?>
            <?php require __DIR__ . '/../partials/divisional/summary-card.view.php'; ?>
        <?php endforeach; ?>
    </div>

    <?php
    $selZone   = (int) ($selZone ?? 0);
    $selStatus = (string) ($selStatus ?? 'All');

    $amActiveFilters = 0;
    if ($selCategory !== '' && $selCategory !== 'All Categories') {
        $amActiveFilters++;
    }
    if ($selZone > 0) {
        $amActiveFilters++;
    }
    if ($selStatus !== '' && $selStatus !== 'All') {
        $amActiveFilters++;
    }
    $activeTab = in_array($_GET['tab'] ?? '', ['pending', 'catalog', 'transfers'], true) ? (string) $_GET['tab'] : '';
    ?>
    <form method="GET" action="<?= ROOT ?>/manageassets" id="filterForm" class="asset-filter-form" role="search" aria-label="Search the national asset catalog">
        <input type="hidden" name="tab" value="<?= $e($activeTab) ?>">
        <div class="am-filter-bar">
            <div class="am-search-wrap">
                <label class="visually-hidden" for="assetSearchInput">Search national assets</label>
                <input type="text" name="search" id="assetSearchInput" class="am-search-input"
                       placeholder="Search items, SKUs, zones, or references..."
                       aria-label="Search national assets"
                       value="<?= $e($searchQuery) ?>" autocomplete="off">
                <span class="am-search-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                </span>
            </div>

            <button type="button"
                    class="am-filter-btn"
                    id="amFilterBtn"
                    aria-expanded="<?= $amActiveFilters > 0 ? 'true' : 'false' ?>"
                    aria-controls="amFilterPanel">
                Filters
                <span class="am-filter-count<?= $amActiveFilters > 0 ? '' : ' hidden' ?>" id="amFilterCount"><?= $amActiveFilters ?></span>
            </button>
        </div>

        <div class="am-filter-panel<?= $amActiveFilters > 0 ? ' open' : '' ?>" id="amFilterPanel">
            <div class="am-filter-grid">
                <div class="am-filter-field">
                    <label for="filterZone">Zonal Office</label>
                    <select name="zone_id" id="filterZone">
                        <option value="">All Zones (<?= count($zones) ?>)</option>
                        <?php foreach ($zones as $zone): ?>
                            <option value="<?= (int) $zone->zonal_id ?>" <?= $selZone === (int) $zone->zonal_id ? 'selected' : '' ?>><?= $e($zone->zonal_name) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="am-filter-field">
                    <label for="filterCategory">Asset Category</label>
                    <select name="category" id="filterCategory">
                        <option value="All Categories" <?= ($selCategory === 'All Categories') ? 'selected' : '' ?>>All Categories</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= $e($cat) ?>" <?= ($selCategory === $cat) ? 'selected' : '' ?>><?= $e($cat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="am-filter-field">
                    <label for="filterStatus">Transfer Status</label>
                    <select name="status" id="filterStatus">
                        <option value="All" <?= $selStatus === 'All' ? 'selected' : '' ?>>All Statuses</option>
                        <option value="Pending" <?= $selStatus === 'Pending' ? 'selected' : '' ?>>Pending</option>
                        <option value="Completed" <?= $selStatus === 'Completed' ? 'selected' : '' ?>>Completed</option>
                        <option value="Rejected" <?= $selStatus === 'Rejected' ? 'selected' : '' ?>>Rejected</option>
                        <option value="In-Transit" <?= $selStatus === 'In-Transit' ? 'selected' : '' ?>>In Transit</option>
                        <option value="Cancelled" <?= $selStatus === 'Cancelled' ? 'selected' : '' ?>>Cancelled</option>
                    </select>
                </div>
            </div>

            <div class="am-filter-actions">
                <button type="submit" class="am-filter-apply">Apply Filters</button>
                <button type="button" class="am-filter-reset" id="am-reset-btn">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 .49-3.5"/></svg>
                    Reset
                </button>
            </div>
        </div>
    </form>

    <div class="dv-tabs-container" data-tab-container>
        <div class="dv-tablist" role="tablist" aria-label="National asset sections">
            <button class="dv-tab" type="button" role="tab" id="tab-pending" data-tab="pending" aria-controls="panel-pending" aria-selected="true" tabindex="0">
                <span>Pending Zone Requests</span>
                <span class="dv-tab__badge<?= $pendingRequestCount > 0 ? ' dv-tab__badge--attention' : '' ?>" data-tab-count="pending" data-tab-attention><?= $pendingRequestCount ?></span>
            </button>
            <button class="dv-tab" type="button" role="tab" id="tab-catalog" data-tab="catalog" aria-controls="panel-catalog" aria-selected="false" tabindex="-1">
                <span>National Asset Catalog</span>
                <span class="dv-tab__badge" data-tab-count="catalog"><?= count($inventory) ?></span>
            </button>
            <button class="dv-tab" type="button" role="tab" id="tab-transfers" data-tab="transfers" aria-controls="panel-transfers" aria-selected="false" tabindex="-1">
                <span>Transfer History</span>
                <span class="dv-tab__badge" data-tab-count="transfers"><?= count($transferHistory) ?></span>
            </button>
        </div>

        <!-- ================= PENDING ZONE REQUESTS ================= -->
        <div class="dv-tabpanel" role="tabpanel" id="panel-pending" aria-labelledby="tab-pending" data-tab="pending">
            <div class="dv-tab-search-hint" data-tab-hint hidden></div>
            <section class="dw-panel" aria-labelledby="zone-request-title">
                <header class="dw-panel__header">
                    <div>
                        <h2 id="zone-request-title">Pending Zone Requests</h2>
                        <p>Asset requests raised by zonal offices awaiting a national decision</p>
                    </div>
                    <span class="dw-count" data-zone-request-count><?= $pendingRequestCount ?> requests</span>
                </header>
                <div class="dw-table-wrap">
                    <table class="dw-table">
                        <thead>
                            <tr>
                                <th>Request</th>
                                <th>Zone</th>
                                <th>Item</th>
                                <th>Qty</th>
                                <th>National Available</th>
                                <th>Reason</th>
                                <th>Requested</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody id="zone-request-tbody" data-zone-request-body>
                            <?php foreach ($pendingZoneRequests as $request): ?>
                                <?php $search = strtolower(implode(' ', [$requestRef($request->asset_request_id), $request->zonal_name, $request->item_name, $request->category, $request->reason])); ?>
                                <tr data-asset-row data-filter-match="true"
                                    data-search="<?= $e($search) ?>"
                                    data-category="<?= $e(strtolower($request->category)) ?>"
                                    data-status="pending"
                                    data-quantity="<?= (int) $request->quantity ?>"
                                    data-date="<?= $e(substr($request->requested_at, 0, 10)) ?>">
                                    <td class="dw-table__reference"><?= $e($requestRef($request->asset_request_id)) ?></td>
                                    <td><?= $e($request->zonal_name) ?></td>
                                    <td class="dw-table__description"><?= $e($request->item_name) ?><br><small><?= $e($request->sku) ?></small></td>
                                    <td><?= (int) $request->quantity ?> <?= $e($request->unit) ?></td>
                                    <td><?= (int) $request->available_quantity ?> <?= $e($request->unit) ?></td>
                                    <td><?= $e($request->reason) ?></td>
                                    <td><?= $e(date('d M Y', strtotime($request->requested_at))) ?></td>
                                    <td>
                                        <button class="dw-button dw-button--primary" type="button"
                                                data-review-zrequest
                                                data-modal-open="review-zone-request"
                                                data-request-id="<?= (int) $request->asset_request_id ?>"
                                                data-request-ref="<?= $e($requestRef($request->asset_request_id)) ?>"
                                                data-zone="<?= $e($request->zonal_name) ?>"
                                                data-item="<?= $e($request->item_name) ?>"
                                                data-quantity-label="<?= (int) $request->quantity ?> <?= $e($request->unit) ?>"
                                                data-available-label="<?= (int) $request->available_quantity ?> <?= $e($request->unit) ?>"
                                                data-reason="<?= $e($request->reason) ?>"
                                                data-requester="<?= $e(trim((string) ($request->requester_name ?? '')) ?: 'Zonal Treasurer') ?>"
                                                data-date-label="<?= $e(date('d M Y, H:i', strtotime($request->requested_at))) ?>">Review</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <nav class="yn-pagination" data-yn-pagination data-yn-page-target="zone-request-tbody" data-yn-page-size="10"></nav>
                <?php
                $emptyTitle = 'No pending zone requests';
                $emptyMessage = 'Asset requests raised by zones appear here for national review.';
                $emptyVisible = $pendingRequestCount === 0;
                require __DIR__ . '/../partials/divisional/empty-state.view.php';
                ?>
            </section>
        </div>

        <!-- ================= NATIONAL ASSET CATALOG ================= -->
        <div class="dv-tabpanel" role="tabpanel" id="panel-catalog" aria-labelledby="tab-catalog" data-tab="catalog">
            <div class="dv-tab-search-hint" data-tab-hint hidden></div>
            <section class="dw-panel" aria-labelledby="national-catalog-title">
                <header class="dw-panel__header">
                    <div>
                        <h2 id="national-catalog-title">National Asset Catalog</h2>
                        <p>Central warehouse stock levels and per-item actions</p>
                    </div>
                    <div class="dw-row-actions">
                        <span class="dw-count" data-catalog-count><?= count($inventory) ?> items</span>
                        <a href="#" class="dw-button dw-button--secondary" id="btnRunReconcile">
                            <?= yn_icon('play') ?> Run Zonal Reconciliation
                        </a>
                    </div>
                </header>
                <div class="dw-table-wrap">
                    <table class="dw-table">
                        <thead>
                            <tr>
                                <th>Item Identifier &amp; Specification</th>
                                <th>Category</th>
                                <th>Warehouse Qty</th>
                                <th>Threshold</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody id="catalog-tbody" data-catalog-body>
                            <?php if (empty($inventory)): ?>
                                <tr>
                                    <td colspan="6" class="asset-empty-state">
                                        <?php
                                        $emptyTitle = 'No catalog assets matched your search filters.';
                                        $emptyMessage = 'Try changing the current search or filters.';
                                        $emptyVisible = true;
                                        require __DIR__ . '/../partials/divisional/empty-state.view.php';
                                        ?>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($inventory as $item): ?>
                                    <tr data-asset-row data-filter-match="true"
                                        data-search="<?= $e(strtolower(implode(' ', [$item->item_name, $item->sku, $item->category, $item->specifications]))) ?>"
                                        data-category="<?= $e(strtolower($item->category)) ?>"
                                        data-status=""
                                        data-quantity="<?= (int) $item->quantity ?>"
                                        data-date="<?= $e(substr($item->updated_at ?? '', 0, 10)) ?>">
                                        <td>
                                            <div class="dw-table__description"><?= $e($item->item_name) ?></div>
                                            <small><?= $e($item->sku) ?> &bull; <?= $e($item->specifications ?? '') ?></small>
                                        </td>
                                        <td><?= $e($item->category) ?></td>
                                        <td class="<?= ($item->status === 'Deficit' || $item->status === 'Low Stock') ? 'qty-red' : 'qty-green' ?>">
                                            <?= number_format($item->quantity) ?> <?= $e($item->unit) ?>
                                        </td>
                                        <td>Min: <?= (int) $item->national_low_stock_threshold ?> <?= $e($item->unit) ?></td>
                                        <td>
                                            <?php if ($item->status === 'Deficit'): ?>
                                                <span class="am-status-badge deficit">Deficit</span>
                                            <?php elseif ($item->status === 'Low Stock'): ?>
                                                <span class="am-status-badge lowstock">Low Stock</span>
                                            <?php else: ?>
                                                <span class="am-status-badge optimal">Optimal</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="dw-row-actions">
                                                <button type="button" class="dw-button dw-button--primary <?= ($item->quantity <= 0) ? 'disabled' : '' ?>"
                                                        data-action="distribute-row"
                                                        data-item-id="<?= (int) $item->catalog_item_id ?>"
                                                        data-category="<?= $e($item->category) ?>"
                                                        <?= ($item->quantity <= 0) ? 'disabled' : '' ?>>
                                                    Distribute
                                                </button>
                                                <button type="button" class="dw-button dw-button--ghost"
                                                        data-action="add-stock-row"
                                                        data-item-id="<?= (int) $item->catalog_item_id ?>"
                                                        data-category="<?= $e($item->category) ?>">
                                                    + Add Stock
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <nav class="yn-pagination" data-yn-pagination data-yn-page-target="catalog-tbody" data-yn-page-size="10"></nav>
                <?php
                $emptyTitle = 'No catalog assets match these filters';
                $emptyMessage = 'Try changing the current search or category filter.';
                $emptyVisible = count($inventory) === 0;
                require __DIR__ . '/../partials/divisional/empty-state.view.php';
                ?>
            </section>
        </div>

        <!-- ================= TRANSFER HISTORY ================= -->
        <div class="dv-tabpanel" role="tabpanel" id="panel-transfers" aria-labelledby="tab-transfers" data-tab="transfers">
            <div class="dv-tab-search-hint" data-tab-hint hidden></div>
            <section class="dw-panel" aria-labelledby="transfer-history-title">
                <header class="dw-panel__header">
                    <div>
                        <h2 id="transfer-history-title">Transfer History</h2>
                        <p>Every national dispatch to a zone and its acceptance decision</p>
                    </div>
                    <span class="dw-count" data-transfer-count><?= count($transferHistory) ?> transfers</span>
                </header>
                <div class="dw-table-wrap">
                    <table class="dw-table">
                        <thead>
                            <tr>
                                <th>Transfer</th>
                                <th>Zone</th>
                                <th>Item</th>
                                <th>Quantity</th>
                                <th>Dispatch Date</th>
                                <th>Authorised By</th>
                                <th>Status</th>
                                <th>Decision Note</th>
                            </tr>
                        </thead>
                        <tbody id="transfer-tbody" data-transfer-body>
                            <?php foreach ($transferHistory as $transfer): ?>
                                <?php
                                $search = strtolower(implode(' ', [
                                    $transferRef($transfer->transfer_id), $transfer->zonal_name,
                                    $transfer->item_name, $transfer->sku, $transfer->category,
                                    (string) $transfer->authorized_by_name, (string) $transfer->status,
                                    (string) ($transfer->notes ?? ''), (string) ($transfer->decision_note ?? ''),
                                ]));
                                ?>
                                <tr data-asset-row data-filter-match="true"
                                    data-search="<?= $e($search) ?>"
                                    data-category="<?= $e(strtolower($transfer->category)) ?>"
                                    data-status="<?= $e(strtolower((string) $transfer->status)) ?>"
                                    data-quantity="<?= (int) $transfer->quantity ?>"
                                    data-date="<?= $e($transfer->transfer_date) ?>">
                                    <td class="dw-table__reference"><?= $e($transferRef($transfer->transfer_id)) ?></td>
                                    <td><?= $e($transfer->zonal_name) ?></td>
                                    <td class="dw-table__description"><?= $e($transfer->item_name) ?><br><small><?= $e($transfer->sku) ?></small></td>
                                    <td><?= (int) $transfer->quantity ?> <?= $e($transfer->unit) ?></td>
                                    <td><?= $e(date('d M Y', strtotime($transfer->transfer_date))) ?></td>
                                    <td><?= $e(trim((string) ($transfer->authorized_by_name ?? '')) ?: 'National Administrator') ?></td>
                                    <td><?php $status = $transfer->status; require __DIR__ . '/../partials/divisional/status-pill.view.php'; ?></td>
                                    <td><?= $e($transfer->decision_note ?: '-') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <nav class="yn-pagination" data-yn-pagination data-yn-page-target="transfer-tbody" data-yn-page-size="10"></nav>
                <?php
                $emptyTitle = 'No national dispatches recorded';
                $emptyMessage = 'Dispatches to zones appear here with their acceptance status.';
                $emptyVisible = count($transferHistory) === 0;
                require __DIR__ . '/../partials/divisional/empty-state.view.php';
                ?>
            </section>
        </div>
    </div>
</section><!-- /dw-page -->

<!-- ============================================================
     REVIEW ZONE REQUEST MODAL
     ============================================================ -->
<div class="dw-modal" id="review-zone-request" role="dialog" aria-modal="true" aria-hidden="true" hidden>
    <div class="dw-modal__backdrop" data-modal-close></div>
    <form class="dw-modal__dialog" action="" method="post" data-review-zone-form data-decision-base="<?= ROOT ?>/manageassets/decidezrequest/">
        <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
        <header class="dw-modal__header">
            <h2>Review Zone Asset Request</h2>
            <button class="dw-modal__close" type="button" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
        </header>
        <div class="dw-modal__body">
            <dl class="dw-review-list dw-field--span-2">
                <div><dt>Request</dt><dd data-review-ref></dd></div>
                <div><dt>Zone</dt><dd data-review-zone></dd></div>
                <div><dt>Item</dt><dd data-review-item></dd></div>
                <div><dt>Quantity</dt><dd data-review-quantity></dd></div>
                <div><dt>National available</dt><dd data-review-available></dd></div>
                <div><dt>Reason</dt><dd data-review-reason></dd></div>
                <div><dt>Requested by</dt><dd data-review-requester></dd></div>
                <div><dt>Requested at</dt><dd data-review-date></dd></div>
            </dl>
            <div class="dw-field dw-field--span-2">
                <label for="zone-request-decision">Decision</label>
                <select id="zone-request-decision" name="decision" required data-zrequest-decision>
                    <option value="approve">Approve and dispatch stock</option>
                    <option value="reject">Reject request</option>
                </select>
            </div>
            <div class="dw-field dw-field--span-2">
                <label for="zone-request-remarks">Remarks <span data-zrequest-remarks-required hidden>(required when rejecting)</span></label>
                <textarea id="zone-request-remarks" name="remarks" maxlength="1000" data-zrequest-remarks></textarea>
            </div>
            <div class="dw-alert dw-alert--warning dw-field--span-2">
                <?= yn_icon('info') ?><span>Approval immediately deducts the quantity from the national warehouse and credits the requesting zone.</span>
            </div>
        </div>
        <footer class="dw-modal__footer">
            <button class="dw-button dw-button--secondary" type="button" data-modal-close>Cancel</button>
            <button class="dw-button dw-button--primary" type="submit">Submit Decision</button>
        </footer>
    </form>
</div>

<!-- ============================================================
     POPUP MODAL 1: ADD NATIONAL STOCK
     ============================================================ -->
<div class="am-overlay" id="addStockModal" role="dialog" aria-modal="true" aria-labelledby="addStockTitle">
    <div class="am-popup">
        <div class="am-popup-header">
            <div>
                <h2 class="am-popup-title" id="addStockTitle">Add National Stock</h2>
                <p class="am-popup-subtitle">Record verified warehouse receipts into NYSC national inventory.</p>
            </div>
            <button type="button" class="am-close-btn" data-close-modal="addStockModal" aria-label="Close modal">&times;</button>
        </div>

        <form method="POST" action="<?= ROOT ?>/manageassets/addstock" id="addStockForm">
            <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">

            <div class="am-popup-body">
                <label class="am-field-label" for="addStockCategory">
                    Asset Category <span class="am-required">*</span>
                </label>
                <select id="addStockCategory" class="am-field-input">
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?= $e($cat) ?>"><?= $e($cat) ?></option>
                    <?php endforeach; ?>
                </select>

                <div class="am-label-row">
                    <label class="am-field-label" for="addStockItemSelect">
                        Catalog Item <span class="am-required">*</span>
                    </label>
                    <span class="am-stock-info">
                        Current stock: <span class="am-stock-badge" id="addStockCurrentBadge">0 units</span>
                    </span>
                </div>
                <select id="addStockItemSelect" name="catalog_item_id" class="am-field-input" required>
                    <!-- Populated dynamically via JS -->
                </select>

                <div class="am-field-row">
                    <div class="am-field-col">
                        <label class="am-field-label" for="addStockQty">
                            Quantity Added <span class="am-required">*</span>
                        </label>
                        <input type="number" id="addStockQty" name="quantityAdded" class="am-field-input" min="1" value="10" required>
                    </div>

                    <div class="am-field-col">
                        <label class="am-field-label" for="addStockInvoice">
                            Procurement / Invoice Reference <span class="am-required">*</span>
                        </label>
                        <input type="text" id="addStockInvoice" name="invoiceRef" class="am-field-input" placeholder="e.g. INV-2026-0099" value="INV-2026-00<?= rand(10, 99) ?>" required>
                    </div>
                </div>
            </div>

            <div class="am-popup-footer">
                <button type="button" class="am-btn-cancel" data-close-modal="addStockModal">Cancel</button>
                <button type="submit" class="am-btn-confirm">
                    Add to Inventory
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ============================================================
     POPUP MODAL 2: DISTRIBUTE ASSETS TO ZONE
     ============================================================ -->
<div class="am-overlay" id="distributeModal" role="dialog" aria-modal="true" aria-labelledby="distributeTitle">
    <div class="am-popup">
        <div class="am-popup-header">
            <div>
                <h2 class="am-popup-title" id="distributeTitle">Distribute Assets to Zone</h2>
                <p class="am-popup-subtitle">Dispatch national warehouse stock to a zonal office. The zone must accept it before stock is credited.</p>
            </div>
            <button type="button" class="am-close-btn" data-close-modal="distributeModal" aria-label="Close modal">&times;</button>
        </div>

        <form method="POST" action="<?= ROOT ?>/manageassets/distribute" id="distributeForm">
            <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">

            <div class="am-popup-body">
                <div class="am-note-box" id="distNoteBox">
                    <span class="am-note-icon">
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                    </span>
                    <p class="am-note-text" id="distNoteText">
                        Note: Select an item and zone to analyze regional deficit requirements and recommended allocations.
                    </p>
                </div>

                <label class="am-field-label" for="distCategory">Asset Category</label>
                <select id="distCategory" class="am-field-input">
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?= $e($cat) ?>"><?= $e($cat) ?></option>
                    <?php endforeach; ?>
                </select>

                <div class="am-label-row">
                    <label class="am-field-label" for="distItemSelect">Catalog Item</label>
                    <span class="am-stock-badge" id="distAvailableBadge">Available stock: 0 units</span>
                </div>
                <select id="distItemSelect" name="catalog_item_id" class="am-field-input" required>
                    <!-- Populated dynamically via JS -->
                </select>

                <label class="am-field-label" for="distZoneSelect">Target Zonal Office</label>
                <select id="distZoneSelect" name="target_zone_id" class="am-field-input" required>
                    <?php foreach ($zones as $z): ?>
                        <option value="<?= (int) $z->zonal_id ?>"><?= $e($z->zonal_name) ?></option>
                    <?php endforeach; ?>
                </select>

                <div class="am-label-row">
                    <label class="am-field-label" for="distQuantityInput">Quantity to Distribute</label>
                    <span class="am-max-text" id="distMaxText">Maximum: 0</span>
                </div>
                <input type="number" id="distQuantityInput" name="quantity" class="am-field-input" min="1" value="2" required>

                <p class="am-hint-text">
                    Remaining national stock after transfer:
                    <span class="am-hint-blue" id="distRemainingText">0 units</span>.
                </p>
            </div>

            <div class="am-popup-footer">
                <button type="button" class="am-btn-cancel" data-close-modal="distributeModal">Cancel</button>
                <button type="submit" class="am-btn-confirm">Confirm Dispatch</button>
            </div>
        </form>
    </div>
</div>

<!-- Toast Notification -->
<div class="am-toast" id="assetToast"></div>

<!-- Embedded Data Context for Client-Side JS -->
<script>
    window.YouthNexusAssets = {
        rootUrl: '<?= ROOT ?>',
        csrfToken: '<?= $e($csrf_token) ?>'
    };
    window.YouthNexusAssetsCatalog = <?= json_encode(array_map(function ($it) {
        return [
            'catalog_item_id' => (int) $it->catalog_item_id,
            'category'        => $it->category,
            'item_name'       => $it->item_name,
            'sku'             => $it->sku,
            'unit'            => $it->unit,
            'specifications'  => $it->specifications
        ];
    }, $allCatalogItems)) ?>;
</script>

<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
