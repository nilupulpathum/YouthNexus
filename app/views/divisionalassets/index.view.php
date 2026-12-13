<?php
require_once __DIR__ . '/../partials/icons.view.php';
require_once __DIR__ . '/../../core/ClubAssetCancellationRules.php';
$e = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$requestRef = static fn($id) => 'AR-' . str_pad((string) $id, 4, '0', STR_PAD_LEFT);
$title = 'Manage Assets - YouthNexus';
$pageTitle = 'Manage Assets';
$pageDescription = 'Manage divisional inventory and club asset requests';
$currentRoute = 'divisionalassets';
$pageStyles = [
    ROOT . '/assets/css/divisional-workflows.css',
    ROOT . '/assets/css/divisional-tabs.css',
    ROOT . '/assets/css/divisional-asset-receipts.css?v=stage62',
    ROOT . '/assets/css/club-asset-receipt.css?v=stage66',
];
$pageScripts = [
    ROOT . '/assets/js/divisional-workflows.js',
    ROOT . '/assets/js/divisional-pagination.js',
    ROOT . '/assets/js/divisional-assets.js?v=stage68anav',
    ROOT . '/assets/js/divisional-tabs.js',
];
$summaryCards = [
    ['value' => $summary['units'], 'label' => 'Units In Division Store', 'badge' => $division->division_name, 'subtitle' => 'Equipment items in division store', 'tone' => 'blue', 'target' => 'inventory'],
    ['value' => $summary['items'], 'label' => 'Asset Types', 'badge' => 'Active Stock', 'subtitle' => 'Asset types in stock', 'tone' => 'green', 'target' => 'inventory'],
    ['value' => $summary['club_pending'], 'label' => 'Pending Club Requests', 'badge' => (int) $summary['club_pending'] > 0 ? 'Needs Review' : 'Up to Date', 'subtitle' => 'Waiting for your decision', 'tone' => (int) $summary['club_pending'] > 0 ? 'amber' : 'green', 'target' => 'pending'],
    ['value' => $summary['zonal_pending'], 'label' => 'Requests To Zonal', 'badge' => (int) $summary['zonal_pending'] > 0 ? 'Awaiting Zonal' : 'All Clear', 'subtitle' => 'Asset requests sent to zonal level', 'tone' => 'blue', 'target' => 'zonal'],
];
require __DIR__ . '/../layouts/dashboard-start.view.php';
?>
<section class="dw-page asset-receipts-page" aria-label="Divisional asset management">
  <?php if ($flash): ?>
    <div class="dw-alert dw-alert--<?= $flash['type'] === 'success' ? 'success' : 'error' ?>" role="status">
      <?= yn_icon($flash['type'] === 'success' ? 'check' : 'info') ?><span><?= $e($flash['message']) ?></span>
    </div>
  <?php endif; ?>

  <div class="dw-top-actions" style="display: flex; justify-content: flex-end; align-items: center; gap: 10px; margin-bottom: 16px;">
    <a class="dw-button dw-button--secondary" href="<?= ROOT ?>/clubassetreceipt">Outgoing delivery verification</a>
    <button class="dw-button dw-button--primary db-primary-action" type="button" data-modal-open="request-zonal-asset"><?= yn_icon('upload') ?> Request from Zonal</button>
  </div>

  <div class="dw-summary-grid" aria-label="Asset summary">
    <?php foreach ($summaryCards as $card): ?><?php require __DIR__ . '/../partials/divisional/summary-card.view.php'; ?><?php endforeach; ?>
  </div>

  <section class="dw-panel ar-receipt-panel" aria-labelledby="incoming-assets-title">
    <header class="dw-panel__header"><div><h2 id="incoming-assets-title">Incoming Assets</h2><p>Confirm delivered quantities or report a delivery problem.</p></div><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/divisionalassets/history">View movement history</a></header>
    <?php if (!$incomingAssets): ?><div class="ar-empty"><span><?= yn_icon('check') ?></span><div><strong>No deliveries awaiting confirmation</strong><p>New deliveries from your zone will appear here.</p></div></div><?php else: ?>
    <div class="dw-table-wrap"><table class="dw-table yn-table"><thead><tr><th>Transfer</th><th>From</th><th>Asset</th><th>Quantity</th><th>Dispatch date</th><th>Action</th></tr></thead><tbody>
      <?php foreach ($incomingAssets as $incoming): ?><tr>
        <td>TRF-<?= (int)$incoming->transfer_id ?></td><td><?= $e($incoming->zonal_name) ?></td><td><?= $e($incoming->item_name) ?></td><td><?= (int)$incoming->quantity ?> <?= $e($incoming->unit) ?><br><small>Received: <?= (int)$incoming->received_quantity ?> · Remaining: <?= (int)$incoming->quantity-(int)$incoming->received_quantity ?></small></td><td><?= $e($incoming->transfer_date) ?></td>
        <td><?php if (!$incoming->open_issue_id): ?>
          <form class="ar-receipt-form" method="post" action="<?= ROOT ?>/divisionalassets/receive/<?= (int)$incoming->transfer_id ?>" onsubmit="return confirm('Confirm this physically received batch?');">
            <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>"><input type="hidden" name="previous_received" value="<?= (int)$incoming->received_quantity ?>">
            <label class="dw-field">Quantity received now<input type="number" name="quantity" min="1" step="1" max="<?= (int)$incoming->quantity-(int)$incoming->received_quantity ?>" required></label>
            <label class="dw-field">Receipt reference or note<input name="notes" maxlength="500" required></label><button class="dw-button dw-button--primary" type="submit">Confirm receipt</button>
          </form>
          <details class="ar-disclosure"><summary>Report a delivery issue</summary><form method="post" action="<?= ROOT ?>/divisionalassets/reportreceiptissue/<?= (int)$incoming->transfer_id ?>"><input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>"><label class="dw-field">Describe the delivery problem<textarea name="notes" required maxlength="500" rows="2"></textarea></label><button type="submit" class="dw-button dw-button--secondary">Report issue</button></form></details>
          <?php else: ?><strong>On hold — issue #<?= (int)$incoming->open_issue_id ?></strong><?php endif; ?></td>
      </tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
  </section>

  <?php $issueSender=false; $issueRoute='divisionalassets/resolvereceiptissue'; $issueToken=$csrfToken; require __DIR__.'/../partials/divisional/receipt-issues.view.php'; ?>
  <div class="dw-toolbar" aria-label="Asset tools">
    <div class="dw-toolbar__search dw-search dw-search--plain">
      <label class="visually-hidden" for="asset-search">Search assets and requests</label>
      <input id="asset-search" type="search" placeholder="Search by item, category, club, or request" data-asset-search>
    </div>
    <button class="dw-button dw-button--secondary" type="button" data-filter-toggle aria-controls="asset-filters" aria-expanded="false">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
      Filters
    </button>
  </div>

  <section class="dw-filter-panel" id="asset-filters" hidden>
    <h2 class="dw-filter-panel__heading">Advanced Filters for Assets</h2>
    <div class="dw-filter-grid">
      <div class="dw-field"><label for="asset-category">Category</label><select id="asset-category" data-asset-category><option value="">All categories</option><?php foreach (array_unique(array_map(fn($i) => $i->category, $catalog)) as $category): ?><option value="<?= $e(strtolower($category)) ?>"><?= $e($category) ?></option><?php endforeach; ?></select></div>
      <div class="dw-field"><label for="asset-status">Status</label><select id="asset-status" data-asset-status><option value="">All statuses</option><option value="pending">Pending</option><option value="approved">Approved</option><option value="rejected">Rejected</option><option value="withdrawn">Withdrawn</option><option value="completed">Completed</option><option value="in-transit">In Transit</option><option value="cancelled">Cancelled</option></select></div>
      <div class="dw-field"><label for="asset-quantity">Minimum quantity</label><input id="asset-quantity" type="number" min="0" data-asset-quantity></div>
      <div class="dw-field"><label for="asset-sort">Sort by</label><select id="asset-sort" data-asset-sort><option value="name">Item name</option><option value="quantity-high">Quantity (high to low)</option><option value="quantity-low">Quantity (low to high)</option><option value="newest">Newest first</option></select></div>
    </div>
    <div class="dw-filter-actions"><button class="dw-button dw-button--secondary" type="button" data-asset-reset>Reset all</button><button class="dw-button dw-button--primary" type="button" data-asset-apply>Apply filters</button></div>
  </section>

  <div class="dv-tabs-container" data-tab-container>
    <div class="dv-tablist" role="tablist" aria-label="Asset management sections">
      <button class="dv-tab" type="button" role="tab" id="tab-pending" data-tab="pending" aria-controls="panel-pending" aria-selected="true" tabindex="0">
        <span>Pending Club Requests</span>
        <span class="dv-tab__badge<?= count($clubRequests) > 0 ? ' dv-tab__badge--attention' : '' ?>" data-tab-count="pending" data-tab-attention><?= count($clubRequests) ?></span>
      </button>
      <button class="dv-tab" type="button" role="tab" id="tab-inventory" data-tab="inventory" aria-controls="panel-inventory" aria-selected="false" tabindex="-1">
        <span>Division Inventory</span>
        <span class="dv-tab__badge" data-tab-count="inventory"><?= count($inventory) ?></span>
      </button>
      <button class="dv-tab" type="button" role="tab" id="tab-transfers" data-tab="transfers" aria-controls="panel-transfers" aria-selected="false" tabindex="-1">
        <span>Transfer History</span>
        <span class="dv-tab__badge" data-tab-count="transfers"><?= count($transferHistory) ?></span>
      </button>
      <button class="dv-tab" type="button" role="tab" id="tab-deletions" data-tab="deletions" aria-controls="panel-deletions" aria-selected="false" tabindex="-1">
        <span>Asset Deletion</span>
        <span class="dv-tab__badge" data-tab-count="deletions"><?= count($deletionRequests) ?></span>
      </button>
      <button class="dv-tab" type="button" role="tab" id="tab-zonal" data-tab="zonal" aria-controls="panel-zonal" aria-selected="false" tabindex="-1">
        <span>Requests to Zonal</span>
        <span class="dv-tab__badge" data-tab-count="zonal"><?= count($zonalRequests) ?></span>
      </button>
    </div>

    <div class="dv-tabpanel" role="tabpanel" id="panel-pending" aria-labelledby="tab-pending" data-tab="pending">
      <div class="dv-tab-search-hint" data-tab-hint hidden></div>
      <section class="dw-panel" aria-labelledby="club-asset-request-title">
        <header class="dw-panel__header"><div><h2 id="club-asset-request-title">Pending Club Requests</h2><p>Review requests from active clubs in your division</p></div><span class="dw-count" data-club-request-count><?= count($clubRequests) ?> requests</span></header>
        <div class="dw-table-wrap"><table class="dw-table yn-table"><thead><tr><th>Request</th><th>Club</th><th>Item</th><th>Qty</th><th>Available</th><th>Reason</th><th>Requested</th><th>Action</th></tr></thead><tbody id="club-request-tbody" data-club-request-body>
          <?php foreach ($clubRequests as $request): ?>
            <?php $search = strtolower(implode(' ', [$requestRef($request->asset_request_id), $request->club_name, $request->item_name, $request->category, $request->reason])); ?>
            <tr data-asset-row data-section="club-request" data-filter-match="true" data-search="<?= $e($search) ?>" data-category="<?= $e(strtolower($request->category)) ?>" data-status="pending" data-quantity="<?= (int) $request->quantity ?>" data-date="<?= $e(substr($request->requested_at, 0, 10)) ?>">
              <td class="dw-table__reference"><?= $e($requestRef($request->asset_request_id)) ?></td><td><?= $e($request->club_name) ?></td><td class="dw-table__description"><?= $e($request->item_name) ?></td><td><?= (int) $request->quantity ?> <?= $e($request->unit) ?></td><td><?= (int) $request->available_quantity ?> <?= $e($request->unit) ?></td><td><?= $e($request->reason) ?></td><td><?= $e(date('d M Y', strtotime($request->requested_at))) ?></td>
              <td><button class="dw-button dw-button--primary btn-review" type="button" data-review-request data-modal-open="review-club-asset" data-request-id="<?= (int) $request->asset_request_id ?>" data-request-ref="<?= $e($requestRef($request->asset_request_id)) ?>" data-club="<?= $e($request->club_name) ?>" data-item="<?= $e($request->item_name) ?>" data-quantity-label="<?= (int) $request->quantity ?> <?= $e($request->unit) ?>" data-available-label="<?= (int) $request->available_quantity ?> <?= $e($request->unit) ?>" data-reason="<?= $e($request->reason) ?>" data-requester="<?= $e(trim($request->requester_name)) ?>" data-date-label="<?= $e(date('d M Y, H:i', strtotime($request->requested_at))) ?>">Review</button></td>
            </tr>
          <?php endforeach; ?>
        </tbody></table></div>
        <nav class="yn-pagination" data-yn-pagination data-yn-page-target="club-request-tbody" data-yn-page-size="10"></nav>
        <div class="dw-empty-state<?= !$clubRequests ? ' is-visible' : '' ?>" data-club-request-empty><span class="dw-empty-state__icon"><?= yn_icon('check') ?></span><strong>No pending club requests</strong><p>New asset requests from clubs appear here.</p></div>
      </section>
    </div>

    <div class="dv-tabpanel" role="tabpanel" id="panel-inventory" aria-labelledby="tab-inventory" data-tab="inventory">
      <div class="dv-tab-search-hint" data-tab-hint hidden></div>
      <section class="dw-panel" aria-labelledby="division-inventory-title">
        <header class="dw-panel__header"><div><h2 id="division-inventory-title">Division Inventory</h2><p>Assets currently held by the division store</p></div><span class="dw-count" data-inventory-count><?= count($inventory) ?> items</span></header>
        <div class="dw-table-wrap"><table class="dw-table yn-table"><thead><tr><th>Item</th><th>SKU</th><th>Category</th><th>Quantity</th><th>Custodian</th><th>Updated</th><th>Action</th></tr></thead><tbody id="inventory-tbody" data-inventory-body>
          <?php foreach ($inventory as $item): ?>
            <?php $search = strtolower(implode(' ', [$item->item_name, $item->sku, $item->category, $item->specifications])); ?>
            <tr data-asset-row data-section="inventory" data-filter-match="true" data-search="<?= $e($search) ?>" data-category="<?= $e(strtolower($item->category)) ?>" data-status="" data-quantity="<?= (int) $item->quantity ?>" data-date="<?= $e(substr($item->updated_at, 0, 10)) ?>">
              <td class="dw-table__description"><a href="<?= ROOT ?>/divisionalassets/history/<?= (int)$item->catalog_item_id ?>"><?= $e($item->item_name) ?></a></td><td class="dw-table__reference"><?= $e($item->sku) ?></td><td><?= $e($item->category) ?></td><td><?= (int) $item->quantity ?> <?= $e($item->unit) ?></td><td>Division Store</td><td><?= $e(date('d M Y', strtotime($item->updated_at))) ?></td>
              <td><div class="dw-row-actions"><button class="dw-button dw-button--ghost" type="button" data-transfer-asset data-modal-open="transfer-divisional-asset" data-id="<?= (int) $item->catalog_item_id ?>" data-item="<?= $e($item->item_name) ?>" data-available="<?= (int) $item->quantity ?>">Transfer</button></div></td>
            </tr>
          <?php endforeach; ?>
        </tbody></table></div>
        <nav class="yn-pagination" data-yn-pagination data-yn-page-target="inventory-tbody" data-yn-page-size="10"></nav>
        <div class="dw-empty-state<?= !$inventory ? ' is-visible' : '' ?>" data-inventory-empty><span class="dw-empty-state__icon"><?= yn_icon('file') ?></span><strong>No divisional inventory</strong><p>Add an existing catalog asset or request stock from Zonal.</p></div>
      </section>
    </div>

    <div class="dv-tabpanel" role="tabpanel" id="panel-transfers" aria-labelledby="tab-transfers" data-tab="transfers">
      <div class="dv-tab-search-hint" data-tab-hint hidden></div>
      <section class="dw-panel" aria-labelledby="asset-transfer-history-title">
        <header class="dw-panel__header"><div><h2 id="asset-transfer-history-title">Transfer History</h2><p>Outgoing transfers to clubs</p></div><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/divisionalassets/history">All movements</a><span class="dw-count" data-transfer-count><?= count($transferHistory) ?> transfers</span></header>
        <div class="dw-table-wrap"><table class="dw-table yn-table"><thead><tr><th>Transfer</th><th>Club</th><th>Item</th><th>Quantity</th><th>Transfer Date</th><th>Authorized By</th><th>Status</th><th>Notes</th></tr></thead><tbody id="transfer-tbody" data-transfer-body>
          <?php foreach ($transferHistory as $transfer): ?>
            <?php
            $transferReference = 'TRF-' . str_pad((string) $transfer->transfer_id, 4, '0', STR_PAD_LEFT);
            $search = strtolower(implode(' ', [$transferReference, $transfer->club_name, $transfer->item_name, $transfer->sku, $transfer->category, $transfer->transferred_by_name, $transfer->status, $transfer->notes]));
            ?>
            <tr data-asset-row data-section="transfer-history" data-filter-match="true" data-search="<?= $e($search) ?>" data-category="<?= $e(strtolower($transfer->category)) ?>" data-status="<?= $e(strtolower($transfer->status)) ?>" data-quantity="<?= (int) $transfer->quantity ?>" data-date="<?= $e($transfer->transfer_date) ?>">
              <td class="dw-table__reference"><a href="<?= ROOT ?>/clubassetreceipt/index/<?= (int)$transfer->transfer_id ?>"><?= $e($transferReference) ?></a></td><td><?= $e($transfer->club_name) ?></td><td class="dw-table__description"><?= $e($transfer->item_name) ?><br><small><?= $e($transfer->sku) ?></small></td><td><?= (int) $transfer->quantity ?> <?= $e($transfer->unit) ?></td><td><?= $e(date('d M Y', strtotime($transfer->transfer_date))) ?></td><td><?= $e(trim((string) $transfer->transferred_by_name) ?: 'Divisional Treasurer') ?></td><td><?php $status = $transfer->status; require __DIR__ . '/../partials/divisional/status-pill.view.php'; ?></td><td><?= $e($transfer->notes ?: '-') ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody></table></div>
        <nav class="yn-pagination" data-yn-pagination data-yn-page-target="transfer-tbody" data-yn-page-size="10"></nav>
        <div class="dw-empty-state<?= !$transferHistory ? ' is-visible' : '' ?>" data-transfer-empty><span class="dw-empty-state__icon"><?= yn_icon('file') ?></span><strong>No club transfers recorded</strong><p>Direct transfers and approved club requests appear here.</p></div>
      </section>
    </div>

    <div class="dv-tabpanel" role="tabpanel" id="panel-deletions" aria-labelledby="tab-deletions" data-tab="deletions">
      <div class="dv-tab-search-hint" data-tab-hint hidden></div>
      <section class="dw-panel" aria-labelledby="asset-deletion-title">
        <header class="dw-panel__header">
          <div><h2 id="asset-deletion-title">Asset Deletion Requests</h2><p>Track coordinator decisions and execute approved cancellations. Approval alone does not restore inventory.</p></div>
          <a class="dw-button dw-button--secondary" href="<?= ROOT ?>/clubassetreceipt">Outgoing deliveries</a>
          <span class="dw-count" data-deletion-count><?= count($deletionRequests) ?> requests</span>
        </header>
        <?php if ($deletionListingUnavailable): ?>
          <div class="dw-panel__body"><div class="dw-alert dw-alert--error" role="alert">Deletion requests could not be loaded. Refresh the page or contact your administrator.</div></div>
        <?php else: ?>
          <div class="dw-table-wrap"><table class="dw-table yn-table"><thead><tr><th>Transfer</th><th>Club</th><th>Asset</th><th>Quantity</th><th>Deletion status</th><th>Action</th></tr></thead><tbody id="deletion-tbody">
          <?php foreach ($deletionRequests as $deletion): ?>
            <?php
              $deletionRef = 'TRF-' . str_pad((string) $deletion->transfer_id, 4, '0', STR_PAD_LEFT);
              $deletionLabel = ClubAssetCancellationRules::label($deletion->action);
              $deletionSearch = strtolower(implode(' ', [$deletionRef, $deletion->club_name, $deletion->item_name, $deletion->category, $deletionLabel, $deletion->status]));
            ?>
            <tr data-asset-row data-section="deletion" data-filter-match="true" data-search="<?= $e($deletionSearch) ?>" data-category="<?= $e(strtolower($deletion->category)) ?>" data-status="<?= $e(strtolower($deletion->status)) ?>" data-quantity="<?= (int) $deletion->quantity ?>" data-date="<?= $e($deletion->created_at) ?>">
              <td class="dw-table__reference"><?= $e($deletionRef) ?></td><td><?= $e($deletion->club_name) ?></td><td class="dw-table__description"><?= $e($deletion->item_name) ?></td><td><?= (int) $deletion->quantity ?> <?= $e($deletion->unit) ?></td>
              <td><span class="dw-status <?= ClubAssetCancellationRules::held($deletion->action) ? 'dw-status--processing' : 'car-status--legacy' ?>"><?= $e($deletionLabel) ?></span></td>
              <td><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/clubassetcancel/index/<?= (int) $deletion->transfer_id ?>"><?= $deletion->action === 'Approve' ? 'Review approved deletion' : ($deletion->action === 'Execute' ? 'View history' : 'View / review') ?></a></td>
            </tr>
          <?php endforeach; ?>
          </tbody></table></div>
          <nav class="yn-pagination" data-yn-pagination data-yn-page-target="deletion-tbody" data-yn-page-size="10"></nav>
          <div class="dw-empty-state<?= !$deletionRequests ? ' is-visible' : '' ?>" data-deletion-empty><span class="dw-empty-state__icon"><?= yn_icon('clipboard') ?></span><strong><?= $deletionRequests ? 'No matching deletion requests' : 'No deletion requests recorded' ?></strong><p><?= $deletionRequests ? 'Clear your search or filters to see all deletion requests.' : 'Open an eligible outgoing delivery to request deletion.' ?></p></div>
        <?php endif; ?>
      </section>
    </div>

    <div class="dv-tabpanel" role="tabpanel" id="panel-zonal" aria-labelledby="tab-zonal" data-tab="zonal">
      <div class="dv-tab-search-hint" data-tab-hint hidden></div>
      <section class="dw-panel" aria-labelledby="zonal-request-title">
        <header class="dw-panel__header"><div><h2 id="zonal-request-title">Requests to Zonal</h2><p>Track asset requests sent by your division</p></div><span class="dw-count" data-zonal-count><?= count($zonalRequests) ?> requests</span></header>
        <div class="dw-table-wrap"><table class="dw-table yn-table"><thead><tr><th>Request</th><th>Item</th><th>Quantity</th><th>Reason</th><th>Requested</th><th>Status</th><th>Remarks</th></tr></thead><tbody id="zonal-tbody" data-zonal-body>
          <?php foreach ($zonalRequests as $request): ?>
            <?php $search = strtolower(implode(' ', [$requestRef($request->asset_request_id), $request->item_name, $request->category, $request->reason, $request->status, $request->remarks])); ?>
            <tr data-asset-row data-section="zonal-request" data-filter-match="true" data-search="<?= $e($search) ?>" data-category="<?= $e(strtolower($request->category)) ?>" data-status="<?= $e(strtolower($request->status)) ?>" data-quantity="<?= (int) $request->quantity ?>" data-date="<?= $e(substr($request->requested_at, 0, 10)) ?>"><td class="dw-table__reference"><?= $e($requestRef($request->asset_request_id)) ?></td><td class="dw-table__description"><?= $e($request->item_name) ?></td><td><?= (int) $request->quantity ?> <?= $e($request->unit) ?></td><td><?= $e($request->reason) ?></td><td><?= $e(date('d M Y', strtotime($request->requested_at))) ?></td><td><?php $status = $request->status; require __DIR__ . '/../partials/divisional/status-pill.view.php'; ?></td><td><?= $e($request->remarks ?: '-') ?></td></tr>
          <?php endforeach; ?>
        </tbody></table></div>
        <nav class="yn-pagination" data-yn-pagination data-yn-page-target="zonal-tbody" data-yn-page-size="10"></nav>
        <div class="dw-empty-state<?= !$zonalRequests ? ' is-visible' : '' ?>" data-zonal-empty><span class="dw-empty-state__icon"><?= yn_icon('upload') ?></span><strong>No zonal asset requests</strong><p>Requests you send to Zonal appear here.</p></div>
      </section>
    </div>
  </div>
</section>

<?php
$assetOptions = function () use ($catalog, $e): void { foreach ($catalog as $item) echo '<option value="' . (int) $item->catalog_item_id . '">' . $e($item->item_name . ' - ' . $item->sku) . '</option>'; };
?>
<div class="dw-modal" id="request-zonal-asset" role="dialog" aria-modal="true" aria-hidden="true" hidden><div class="dw-modal__backdrop" data-modal-close></div><form class="dw-modal__dialog" action="<?= ROOT ?>/divisionalassets/requestzonal" method="post"><input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>"><header class="dw-modal__header"><h2>Request Asset from Zonal</h2><button class="dw-modal__close" type="button" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button></header><div class="dw-modal__body"><div class="dw-field dw-field--span-2"><label for="zonal-asset-item">Catalog item</label><select id="zonal-asset-item" name="catalog_item_id" required><option value="">Select an asset</option><?php $assetOptions(); ?></select></div><div class="dw-field"><label for="zonal-asset-quantity">Quantity</label><input id="zonal-asset-quantity" name="quantity" type="number" min="1" required></div><div class="dw-field"><label for="zonal-office">Requested from</label><input id="zonal-office" value="<?= $e($division->zonal_name) ?>" disabled></div><div class="dw-field dw-field--span-2"><label for="zonal-asset-reason">Reason</label><textarea id="zonal-asset-reason" name="reason" minlength="5" maxlength="1000" required></textarea></div></div><footer class="dw-modal__footer"><button class="dw-button dw-button--secondary" type="button" data-modal-close>Cancel</button><button class="dw-button dw-button--primary" type="submit">Submit Request</button></footer></form></div>

<div class="dw-modal" id="transfer-divisional-asset" role="dialog" aria-modal="true" aria-hidden="true" hidden><div class="dw-modal__backdrop" data-modal-close></div><form class="dw-modal__dialog" action="<?= ROOT ?>/divisionalassets/transfer" method="post" enctype="multipart/form-data" data-transfer-form><input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>"><input type="hidden" name="dispatch_token" value="<?= $e($dispatchToken) ?>"><input type="hidden" name="catalog_item_id" data-transfer-id><header class="dw-modal__header"><h2>Dispatch Asset to Club</h2><button class="dw-modal__close" type="button" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button></header><div class="dw-modal__body"><div class="dw-detail-box dw-field--span-2"><span>Asset</span><strong data-transfer-item></strong><small data-transfer-available></small></div><div class="dw-field"><label for="transfer-club">Club</label><select id="transfer-club" name="club_id" required><option value="">Select a club</option><?php foreach ($clubs as $club): ?><option value="<?= (int) $club->club_id ?>"><?= $e($club->club_name) ?></option><?php endforeach; ?></select></div><div class="dw-field"><label for="transfer-quantity">Quantity</label><input id="transfer-quantity" name="quantity" type="number" min="1" required data-transfer-quantity></div><div class="dw-field dw-field--span-2"><label for="transfer-notes">Transfer notes</label><textarea id="transfer-notes" name="notes" maxlength="500"></textarea></div><div class="dw-field dw-field--span-2"><label>Dispatch evidence (PDF, JPG or PNG, max 5 MB)<input type="file" name="dispatch_evidence" accept=".pdf,.jpg,.jpeg,.png" required></label><label class="car-dispatch-check"><input type="checkbox" name="dispatch_attested" value="1" required><span>I confirm these assets have been physically dispatched.</span></label></div></div><footer class="dw-modal__footer"><button class="dw-button dw-button--secondary" type="button" data-modal-close>Cancel</button><button class="dw-button dw-button--primary" type="submit">Record Dispatch</button></footer></form></div>

<div class="dw-modal" id="review-club-asset" role="dialog" aria-modal="true" aria-hidden="true" hidden><div class="dw-modal__backdrop" data-modal-close></div><form class="dw-modal__dialog" action="" method="post" enctype="multipart/form-data" data-review-form data-decision-base="<?= ROOT ?>/divisionalassets/decide/"><input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>"><header class="dw-modal__header"><h2>Review Club Asset Request</h2><button class="dw-modal__close" type="button" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button></header><div class="dw-modal__body"><dl class="dw-review-list dw-field--span-2"><div><dt>Request</dt><dd data-review-ref></dd></div><div><dt>Club</dt><dd data-review-club></dd></div><div><dt>Item</dt><dd data-review-item></dd></div><div><dt>Quantity</dt><dd data-review-quantity></dd></div><div><dt>Available in division</dt><dd data-review-available></dd></div><div><dt>Reason</dt><dd data-review-reason></dd></div><div><dt>Requested by</dt><dd data-review-requester></dd></div><div><dt>Requested at</dt><dd data-review-date></dd></div></dl><div class="dw-field dw-field--span-2"><label for="asset-decision">Decision</label><select id="asset-decision" name="decision" required data-decision><option value="approve">Approve and record dispatch</option><option value="reject">Reject Request</option></select></div><div class="dw-field dw-field--span-2"><label for="asset-remarks">Remarks <span data-remarks-required hidden>(required when rejecting)</span></label><textarea id="asset-remarks" name="remarks" maxlength="1000" data-remarks></textarea></div><div class="dw-field dw-field--span-2" data-dispatch-fields><label>Dispatch evidence (PDF, JPG or PNG, max 5 MB)<input type="file" name="dispatch_evidence" accept=".pdf,.jpg,.jpeg,.png" ></label><label class="car-dispatch-check"><input type="checkbox" name="dispatch_attested" value="1"><span>I confirm these assets have been physically dispatched.</span></label></div><div class="dw-alert dw-alert--warning dw-field--span-2"><?= yn_icon('info') ?><span>Approval records a physical dispatch and deducts divisional stock. Club stock is credited only after verified receipt. If assets have not been dispatched, leave the request pending.</span></div></div><footer class="dw-modal__footer"><button class="dw-button dw-button--secondary" type="button" data-modal-close>Cancel</button><button class="dw-button dw-button--primary" type="submit">Submit Decision</button></footer></form></div>
<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
