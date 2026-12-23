<?php
/**
 * Zonal Assets — zonal-level asset inventory; register + transfer custody modals.
 * Reads and writes the live zonal inventory tables; backend contract unchanged.
 * UI follows the divisional standard (dw-* classes + shared partials).
 */
$e = static function ($value) {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
};

require __DIR__ . '/../partials/icons.view.php';

$title = 'Zonal Assets - YouthNexus';
$pageTitle = 'Zonal Assets';
$pageDescription = 'Record ownership and custody of zonal assets.';
$currentRoute = 'zonaltreasurer/assets';
$pageStyles = [ROOT . '/assets/css/divisional-workflows.css'];
$pageScripts = [
    ROOT . '/assets/js/divisional-workflows.js',
    ROOT . '/assets/js/divisional-pagination.js',
    ROOT . '/assets/js/zonal.js',
];

$summaryCards = [
    ['value' => (string) ($stats['units'] ?? 0), 'label' => 'Units on hand', 'note' => 'Zone inventory', 'icon' => 'file', 'tone' => 'blue'],
    ['value' => (string) ($stats['items'] ?? 0), 'label' => 'Item types', 'note' => 'Catalog items stocked', 'icon' => 'award', 'tone' => 'green'],
    ['value' => (string) ($stats['incoming_pending'] ?? 0), 'label' => 'Incoming Transfers', 'badge' => ((int) ($stats['incoming_pending'] ?? 0)) > 0 ? 'Needs Decision' : 'All Settled', 'note' => 'Dispatches awaiting your acceptance', 'tone' => ((int) ($stats['incoming_pending'] ?? 0)) > 0 ? 'amber' : 'green'],
];

require __DIR__ . '/../layouts/dashboard-start.view.php';
?>

<section class="dw-page" aria-labelledby="zonal-assets-heading">
    <h1 id="zonal-assets-heading" class="visually-hidden">Zonal assets</h1>

    <?php if (!empty($flash)): ?><div class="dw-alert dw-alert--<?= ($flash['type'] ?? '') === 'success' ? 'success' : 'error' ?>" role="status"><?= $e($flash['message'] ?? '') ?></div><?php endif; ?>

    <div class="dw-summary-grid dw-summary-grid--three" aria-label="Zonal asset summary">
        <?php foreach ($summaryCards as $card): ?>
            <?php require __DIR__ . '/../partials/divisional/summary-card.view.php'; ?>
        <?php endforeach; ?>
    </div>

    <div class="dw-toolbar" aria-label="Asset tools">
        <a class="dw-button dw-button--secondary" href="<?= ROOT ?>/zonaltreasurer/exportassets"><?= yn_icon('download') ?> Export</a>
        <button type="button" class="dw-button dw-button--secondary" data-modal-open="request-national-asset"><?= yn_icon('upload') ?> Request from National</button>
        <button type="button" class="dw-button dw-button--primary" data-modal-open="asset-register">Register asset</button>
    </div>

    <section class="dw-panel" aria-labelledby="dispatch-assets-title">
      <header class="dw-panel__header"><div><h2 id="dispatch-assets-title">Dispatch Assets to Division</h2><p>Dispatch deducts zonal stock; the division must confirm receipt before its inventory increases.</p></div></header>
      <form method="post" action="<?= ROOT ?>/zonaltreasurer/dispatchasset" class="dw-filter-panel" onsubmit="return confirm('Dispatch the selected quantity to this division?');">
        <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
        <div class="dw-filter-grid">
          <div class="dw-field"><label for="dispatch-division">Division</label><select id="dispatch-division" name="division_id" required><option value="">Select division</option><?php foreach ($dispatchDivisions as $d): ?><option value="<?= (int)$d->division_id ?>"><?= $e($d->division_name) ?></option><?php endforeach; ?></select></div>
          <div class="dw-field"><label for="dispatch-item">Asset</label><select id="dispatch-item" name="catalog_item_id" required><option value="">Select item</option><?php foreach ($catalog as $c): ?><option value="<?= (int)$c->catalog_item_id ?>"><?= $e($c->item_name) ?></option><?php endforeach; ?></select></div>
          <div class="dw-field"><label for="dispatch-quantity">Quantity</label><input id="dispatch-quantity" name="quantity" type="number" min="1" max="2147483647" required></div>
          <div class="dw-field"><label for="dispatch-notes">Notes</label><input id="dispatch-notes" name="notes" maxlength="500"></div>
        </div><div class="dw-filter-actions"><button class="dw-button dw-button--primary" type="submit">Dispatch asset</button></div>
      </form>
      <header class="dw-panel__header"><div><h2>Pending Division Requests</h2><p>Approve and dispatch the requested quantity.</p></div></header>
      <?php if (!$divisionRequests): ?><p>No pending requests.</p><?php else: ?>
      <div class="dw-table-wrap"><table class="dw-table"><thead><tr><th>Request</th><th>Division</th><th>Asset</th><th>Quantity</th><th>Reason</th><th>Action</th></tr></thead><tbody>
      <?php foreach ($divisionRequests as $r): ?><tr><td>AR-<?= (int)$r->asset_request_id ?></td><td><?= $e($r->division_name) ?></td><td><?= $e($r->item_name) ?></td><td><?= (int)$r->quantity ?></td><td><?= $e($r->reason) ?></td><td><form method="post" action="<?= ROOT ?>/zonaltreasurer/dispatchasset" onsubmit="return confirm('Approve this request and dispatch its full quantity?');"><input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>"><input type="hidden" name="request_id" value="<?= (int)$r->asset_request_id ?>"><input type="hidden" name="division_id" value="<?= (int)$r->requester_id ?>"><input type="hidden" name="catalog_item_id" value="<?= (int)$r->catalog_item_id ?>"><input type="hidden" name="quantity" value="<?= (int)$r->quantity ?>"><button class="dw-button dw-button--primary" type="submit">Approve &amp; dispatch</button></form><button class="dw-button dw-button--secondary" type="button" data-reject-request="<?= (int)$r->asset_request_id ?>" data-reject-ref="AR-<?= (int)$r->asset_request_id ?>" data-modal-open="reject-asset-request">Reject</button></td></tr><?php endforeach; ?>
      </tbody></table></div><?php endif; ?>
    </section>

    <section class="dw-panel"><header class="dw-panel__header"><div><h2>Dispatched assets awaiting receipt</h2><p>Monitor received batches and remaining quantities.</p></div></header>
    <?php if (!$outgoingDispatches): ?><p>No outstanding dispatches.</p><?php else: ?><div class="dw-table-wrap"><table class="dw-table"><thead><tr><th>Reference</th><th>Division</th><th>Asset</th><th>Dispatched</th><th>Received</th><th>Remaining</th><th>Status</th></tr></thead><tbody><?php foreach ($outgoingDispatches as $dispatch): ?><tr><td>TRF-<?= (int)$dispatch->transfer_id ?></td><td><?= $e($dispatch->division_name) ?></td><td><?= $e($dispatch->item_name) ?></td><td><?= (int)$dispatch->quantity ?></td><td><?= (int)$dispatch->received_quantity ?></td><td><?= (int)$dispatch->quantity-(int)$dispatch->received_quantity ?></td><td><?= $dispatch->held ? 'Held — receipt issue' : 'In transit' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
    <?php $issueSender=true; $issueRoute='zonaltreasurer/respondreceiptissue'; $issueToken=$csrf_token; require __DIR__.'/../partials/divisional/receipt-issues.view.php'; ?>
    <form method="get" action="<?= ROOT ?>/zonaltreasurer/assets" class="dw-filter-panel" role="search" aria-label="Filter zonal assets">
        <h2 class="dw-filter-panel__heading">Filter Zonal Assets</h2>
        <div class="dw-filter-grid">
            <div class="dw-field">
                <label for="zonal-asset-search">Search assets</label>
                <input id="zonal-asset-search" type="search" name="search" value="<?= $e($search) ?>" placeholder="Search asset or SKU">
            </div>
            <div class="dw-field">
                <label for="zonal-asset-category">Category</label>
                <select id="zonal-asset-category" name="category"><option value="">All categories</option><?php foreach ($categories as $item): ?><option value="<?= $e($item) ?>" <?= $category === $item ? 'selected' : '' ?>><?= $e($item) ?></option><?php endforeach; ?></select>
            </div>
            <div class="dw-field">
                <label for="zonal-asset-status">Status</label>
                <select id="zonal-asset-status" name="status"><option value="">All statuses</option><option value="available" <?= $status === 'available' ? 'selected' : '' ?>>Available</option><option value="low-stock" <?= $status === 'low-stock' ? 'selected' : '' ?>>Low stock</option></select>
            </div>
        </div>
        <div class="dw-filter-actions">
            <button type="submit" class="dw-button dw-button--primary">Apply filters</button>
        </div>
    </form>

    <section class="dw-panel" aria-labelledby="incoming-transfers-heading">
        <header class="dw-panel__header">
            <div>
                <p><?= $e($zoneName ?? 'Zone') ?></p>
                <h2 id="incoming-transfers-heading">Incoming Asset Transfers</h2>
                <p>National dispatches awaiting your acceptance. Stock enters the zone inventory only after you accept.</p>
            </div>
            <span class="dw-count"><?= count($incomingTransfers ?? []) ?> <?= count($incomingTransfers ?? []) === 1 ? 'transfer' : 'transfers' ?></span>
        </header>
        <div class="dw-table-wrap">
            <table class="dw-table">
                <thead>
                    <tr>
                        <th>Transfer</th>
                        <th>Item</th>
                        <th>Qty</th>
                        <th>Dispatch Date</th>
                        <th>Authorised By</th>
                        <th>Status</th>
                        <th>Decision Note</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody id="incoming-transfer-tbody">
                    <?php foreach (($incomingTransfers ?? []) as $transfer): ?>
                        <?php $trfRef = 'TRF-' . str_pad((string) $transfer->transfer_id, 4, '0', STR_PAD_LEFT); ?>
                        <tr data-filter-match="true">
                            <td class="dw-table__reference"><?= $e($trfRef) ?></td>
                            <td class="dw-table__description"><?= $e($transfer->item_name) ?><br><small><?= $e($transfer->sku) ?></small></td>
                            <td><?= (int) $transfer->quantity ?> <?= $e($transfer->unit) ?></td>
                            <td><?= $e(date('d M Y', strtotime($transfer->transfer_date))) ?></td>
                            <td><?= $e(trim((string) ($transfer->transferred_by_name ?? '')) ?: 'National Administrator') ?></td>
                            <td><?php $status = $transfer->status; require __DIR__ . '/../partials/divisional/status-pill.view.php'; ?></td>
                            <td><?= $e($transfer->decision_note ?: '-') ?></td>
                            <td>
                                <?php if ($transfer->status === 'Pending'): ?>
                                    <button class="dw-button dw-button--primary" type="button"
                                            data-incoming-review
                                            data-modal-open="incoming-transfer-decision"
                                            data-transfer-id="<?= (int) $transfer->transfer_id ?>"
                                            data-transfer-ref="<?= $e($trfRef) ?>"
                                            data-item="<?= $e($transfer->item_name) ?>"
                                            data-quantity-label="<?= (int) $transfer->quantity ?> <?= $e($transfer->unit) ?>"
                                            data-date-label="<?= $e(date('d M Y', strtotime($transfer->transfer_date))) ?>"
                                            data-notes="<?= $e($transfer->notes ?: '') ?>">
                                        Review
                                    </button>
                                <?php else: ?>
                                    <small><?= $e(trim((string) ($transfer->decided_by_name ?? '')) ?: 'Decision recorded') ?></small>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <nav class="yn-pagination" data-yn-pagination data-yn-page-target="incoming-transfer-tbody" data-yn-page-size="10"></nav>
        <?php
        $emptyTitle = 'No incoming transfers';
        $emptyMessage = 'National dispatches to your zone appear here for acceptance.';
        $emptyVisible = empty($incomingTransfers);
        require __DIR__ . '/../partials/divisional/empty-state.view.php';
        ?>
    </section>

    <section class="dw-panel" aria-labelledby="zonal-assets-list-heading">
        <header class="dw-panel__header">
            <div>
                <p><?= $e($zoneName ?? 'Zone') ?></p>
                <h2 id="zonal-assets-list-heading">Zonal asset inventory</h2>
                <p>Record ownership and custody of zonal assets. Physical asset verification is not a zonal workflow.</p>
            </div>
            <span class="dw-count"><?= count($assets) ?> <?= count($assets) === 1 ? 'asset' : 'assets' ?></span>
        </header>
        <div class="dw-table-wrap">
            <table class="dw-table">
                <thead>
                    <tr>
                        <th>Asset</th>
                        <th>Category</th>
                        <th>SKU</th>
                        <th>Qty</th>
                        <th>Threshold</th>
                        <th>Unit</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($assets as $asset): ?>
                        <tr>
                            <td><strong><?= $e($asset['name']) ?></strong></td>
                            <td><?= $e($asset['category']) ?></td>
                            <td><?= $e($asset['sku']) ?></td>
                            <td><?= (int) $asset['quantity'] ?><?php if (!empty($asset['low_stock'])): ?> <span class="dw-status dw-status--at-risk" title="Below the required zonal threshold">Low</span><?php endif; ?></td>
                            <td><?= (int) $asset['threshold'] ?></td>
                            <td><?= $e($asset['unit']) ?></td>
                            <td><?php $status = $asset['status']; require __DIR__ . '/../partials/divisional/status-pill.view.php'; ?></td>
                            <td>
                                <div class="dw-row-actions">
                                    <button type="button" class="dw-button dw-button--ghost" data-transfer="<?= (int) $asset['id'] ?>" data-name="<?= $e($asset['name']) ?>">Transfer custody</button>
                                    <button type="button" class="dw-button dw-button--ghost" data-edit-stock="<?= (int) $asset['id'] ?>" data-name="<?= $e($asset['name']) ?>" data-quantity="<?= (int) $asset['quantity'] ?>">Edit stock</button>
                                    <button type="button" class="dw-button dw-button--ghost" data-delete-stock="<?= (int) $asset['id'] ?>" data-name="<?= $e($asset['name']) ?>">Delete stock</button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
        $emptyTitle = 'No zonal assets match these filters';
        $emptyMessage = 'Try changing the current search or filters.';
        $emptyVisible = count($assets) === 0;
        require __DIR__ . '/../partials/divisional/empty-state.view.php';
        ?>
    </section>
</section>

<div id="asset-register" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="register-asset-title" aria-hidden="true" hidden>
    <div class="dw-modal__backdrop" data-modal-close></div>
    <div class="dw-modal__dialog">
        <header class="dw-modal__header">
            <div>
                <p>Zonal Treasurer action</p>
                <h2 id="register-asset-title">Register zonal asset</h2>
            </div>
            <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
        </header>
        <div class="dw-modal__body">
            <form id="asset-register-form" method="post" action="<?= ROOT ?>/zonaltreasurer/addasset">
                <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
                <div class="dw-field dw-field--span-2">
                    <label for="asset-item">Catalog item</label>
                    <select id="asset-item" name="catalog_item_id" required><option value="">Select item</option><?php foreach ($catalog as $item): ?><option value="<?= (int) $item->catalog_item_id ?>"><?= $e($item->item_name . ' (' . $item->category . ')') ?></option><?php endforeach; ?></select>
                </div>
                <div class="dw-field">
                    <label for="asset-qty">Quantity</label>
                    <input id="asset-qty" name="quantity" type="number" min="1" step="1" required>
                </div>
                <div class="dw-field dw-field--span-2">
                    <label for="asset-note">Note (optional)</label>
                    <input id="asset-note" name="note" type="text" maxlength="500" autocomplete="off">
                </div>
            </form>
        </div>
        <footer class="dw-modal__footer">
            <button type="button" class="dw-button dw-button--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="dw-button dw-button--primary" form="asset-register-form">Register asset</button>
        </footer>
    </div>
</div>

<div id="asset-transfer" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="transfer-title" aria-hidden="true" hidden>
    <div class="dw-modal__backdrop" data-modal-close></div>
    <div class="dw-modal__dialog">
        <header class="dw-modal__header">
            <div>
                <p>Zonal asset custody</p>
                <h2 id="transfer-title">Transfer custody</h2>
            </div>
            <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
        </header>
        <div class="dw-modal__body">
            <p id="transfer-asset-name" class="dw-field--span-2"></p>
            <form id="asset-transfer-form" method="post" action="<?= ROOT ?>/zonaltreasurer/transferasset">
                <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
                <input id="transfer-asset-id" type="hidden" name="catalog_item_id">
                <div class="dw-field">
                    <label for="asset-custodian">Custodian</label>
                    <select id="asset-custodian" name="custodian"><option>Zone Store</option><?php foreach ($divisions as $divisionName): ?><option><?= $e($divisionName) ?></option><?php endforeach; ?></select>
                </div>
                <div class="dw-field">
                    <label for="asset-transfer-note">Transfer note</label>
                    <textarea id="asset-transfer-note" name="note" rows="3" maxlength="500" required></textarea>
                </div>
            </form>
        </div>
        <footer class="dw-modal__footer">
            <button type="button" class="dw-button dw-button--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="dw-button dw-button--primary" form="asset-transfer-form">Record transfer</button>
        </footer>
    </div>
</div>

<div id="incoming-transfer-decision" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="incoming-decision-title" aria-hidden="true" hidden>
    <div class="dw-modal__backdrop" data-modal-close></div>
    <form class="dw-modal__dialog" action="" method="post" data-incoming-form data-decision-base="<?= ROOT ?>/zonaltreasurer/decideincoming/">
        <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
        <header class="dw-modal__header">
            <div>
                <p>Incoming dispatch</p>
                <h2 id="incoming-decision-title">Review Incoming Asset Transfer</h2>
            </div>
            <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
        </header>
        <div class="dw-modal__body">
            <dl class="dw-review-list dw-field--span-2">
                <div><dt>Transfer</dt><dd data-incoming-ref></dd></div>
                <div><dt>Item</dt><dd data-incoming-item></dd></div>
                <div><dt>Quantity</dt><dd data-incoming-quantity></dd></div>
                <div><dt>Dispatch date</dt><dd data-incoming-date></dd></div>
                <div><dt>Dispatch notes</dt><dd data-incoming-notes></dd></div>
            </dl>
            <div class="dw-field dw-field--span-2">
                <label for="incoming-decision">Decision</label>
                <select id="incoming-decision" name="decision" required data-incoming-decision>
                    <option value="approve">Accept and add to zone inventory</option>
                    <option value="reject">Reject and return to national</option>
                </select>
            </div>
            <div class="dw-field dw-field--span-2">
                <label for="incoming-remarks">Remarks <span data-incoming-remarks-required hidden>(required when rejecting)</span></label>
                <textarea id="incoming-remarks" name="remarks" maxlength="1000" data-incoming-remarks></textarea>
            </div>
            <div class="dw-alert dw-alert--warning dw-field--span-2">
                <?= yn_icon('info') ?><span>Acceptance credits the quantity to the zonal inventory. Rejection returns it to the national warehouse.</span>
            </div>
        </div>
        <footer class="dw-modal__footer">
            <button class="dw-button dw-button--secondary" type="button" data-modal-close>Cancel</button>
            <button class="dw-button dw-button--primary" type="submit">Submit Decision</button>
        </footer>
    </form>
</div>

<div id="request-national-asset" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="request-national-title" aria-hidden="true" hidden>
    <div class="dw-modal__backdrop" data-modal-close></div>
    <form class="dw-modal__dialog" action="<?= ROOT ?>/zonaltreasurer/requestnational" method="post">
        <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
        <header class="dw-modal__header">
            <div>
                <p>National asset request</p>
                <h2 id="request-national-title">Request Assets from National</h2>
            </div>
            <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
        </header>
        <div class="dw-modal__body">
            <div class="dw-field dw-field--span-2">
                <label for="national-asset-item">Catalog item</label>
                <select id="national-asset-item" name="catalog_item_id" required>
                    <option value="">Select an asset</option>
                    <?php foreach ($catalog as $item): ?>
                        <option value="<?= (int) $item->catalog_item_id ?>"><?= $e($item->item_name . ' - ' . $item->sku) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="dw-field">
                <label for="national-asset-quantity">Quantity</label>
                <input id="national-asset-quantity" name="quantity" type="number" min="1" required>
            </div>
            <div class="dw-field">
                <label for="national-asset-zone">Requested from</label>
                <input id="national-asset-zone" value="National Warehouse" disabled>
            </div>
            <div class="dw-field dw-field--span-2">
                <label for="national-asset-reason">Reason</label>
                <textarea id="national-asset-reason" name="reason" minlength="5" maxlength="1000" required></textarea>
            </div>
        </div>
        <footer class="dw-modal__footer">
            <button class="dw-button dw-button--secondary" type="button" data-modal-close>Cancel</button>
            <button class="dw-button dw-button--primary" type="submit">Submit Request</button>
        </footer>
    </form>
</div>

<div id="asset-edit" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="edit-stock-title" aria-hidden="true" hidden>
    <div class="dw-modal__backdrop" data-modal-close></div>
    <div class="dw-modal__dialog">
        <header class="dw-modal__header">
            <div>
                <p>Zonal asset stock</p>
                <h2 id="edit-stock-title">Correct stock quantity</h2>
            </div>
            <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
        </header>
        <div class="dw-modal__body">
            <p id="edit-asset-name" class="dw-field--span-2"></p>
            <form id="asset-edit-form" method="post" action="<?= ROOT ?>/zonaltreasurer/editasset">
                <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
                <input id="edit-asset-id" type="hidden" name="catalog_item_id">
                <div class="dw-field">
                    <label for="asset-edit-qty">Quantity on hand</label>
                    <input id="asset-edit-qty" name="quantity" type="number" min="0" step="1" required>
                </div>
                <div class="dw-field">
                    <label for="asset-edit-note">Correction note</label>
                    <textarea id="asset-edit-note" name="note" rows="3" maxlength="500" required></textarea>
                </div>
            </form>
        </div>
        <footer class="dw-modal__footer">
            <button type="button" class="dw-button dw-button--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="dw-button dw-button--primary" form="asset-edit-form">Save correction</button>
        </footer>
    </div>
</div>

<div id="asset-delete" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="delete-stock-title" aria-hidden="true" hidden>
    <div class="dw-modal__backdrop" data-modal-close></div>
    <div class="dw-modal__dialog">
        <header class="dw-modal__header">
            <div>
                <p>Zonal asset stock</p>
                <h2 id="delete-stock-title">Delete stock record</h2>
            </div>
            <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
        </header>
        <div class="dw-modal__body">
            <p id="delete-asset-name" class="dw-field--span-2"></p>
            <p class="dw-field--span-2">Deletion is refused while units remain on hand or custody transfers are recorded for this item.</p>
            <form id="asset-delete-form" method="post" action="<?= ROOT ?>/zonaltreasurer/deleteasset">
                <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
                <input id="delete-asset-id" type="hidden" name="catalog_item_id">
                <div class="dw-field dw-field--span-2">
                    <label for="asset-delete-note">Note (optional)</label>
                    <input id="asset-delete-note" name="note" type="text" maxlength="500" autocomplete="off">
                </div>
            </form>
        </div>
        <footer class="dw-modal__footer">
            <button type="button" class="dw-button dw-button--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="dw-button dw-button--primary" form="asset-delete-form">Delete stock record</button>
        </footer>
    </div>
</div>

<div id="reject-asset-request" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="reject-request-title" aria-hidden="true" hidden>
    <div class="dw-modal__backdrop" data-modal-close></div>
    <form class="dw-modal__dialog" method="post" action="<?= ROOT ?>/zonaltreasurer/rejectrequest">
        <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
        <input type="hidden" name="request_id" data-reject-id>
        <header class="dw-modal__header">
            <div><p>Zonal Treasurer action</p><h2 id="reject-request-title">Reject division request</h2></div>
            <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
        </header>
        <div class="dw-modal__body">
            <p class="dw-field--span-2 dw-muted-copy" data-reject-name></p>
            <div class="dw-field dw-field--span-2">
                <label for="reject-request-remarks">Remarks (required)</label>
                <textarea id="reject-request-remarks" name="remarks" rows="4" maxlength="1000" required></textarea>
            </div>
            <div class="dw-alert dw-alert--warning dw-field--span-2"><?= yn_icon('info') ?><span>The division sees the rejection and your remarks on the request. No stock is moved.</span></div>
        </div>
        <footer class="dw-modal__footer">
            <button type="button" class="dw-button dw-button--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="dw-button dw-button--primary">Reject request</button>
        </footer>
    </form>
</div>

<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
