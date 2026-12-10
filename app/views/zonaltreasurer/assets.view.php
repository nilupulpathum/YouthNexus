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
$pageScripts = [ROOT . '/assets/js/divisional-workflows.js', ROOT . '/assets/js/zonal.js'];

$summaryCards = [
    ['value' => (string) ($stats['units'] ?? 0), 'label' => 'Units on hand', 'note' => 'Zone inventory', 'icon' => 'file', 'tone' => 'blue'],
    ['value' => (string) ($stats['items'] ?? 0), 'label' => 'Item types', 'note' => 'Catalog items stocked', 'icon' => 'award', 'tone' => 'green'],
];

require __DIR__ . '/../layouts/dashboard-start.view.php';
?>

<section class="dw-page" aria-labelledby="zonal-assets-heading">
    <h1 id="zonal-assets-heading" class="visually-hidden">Zonal assets</h1>

    <?php if (!empty($flash)): ?><div class="dw-alert dw-alert--<?= ($flash['type'] ?? '') === 'success' ? 'success' : 'error' ?>" role="status"><?= $e($flash['message'] ?? '') ?></div><?php endif; ?>

    <div class="dw-summary-grid" aria-label="Zonal asset summary">
        <?php foreach ($summaryCards as $card): ?>
            <?php require __DIR__ . '/../partials/divisional/summary-card.view.php'; ?>
        <?php endforeach; ?>
    </div>

    <div class="dw-toolbar" aria-label="Asset tools">
        <a class="dw-button dw-button--secondary" href="<?= ROOT ?>/zonaltreasurer/exportassets"><?= yn_icon('download') ?> Export</a>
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
      <?php foreach ($divisionRequests as $r): ?><tr><td>AR-<?= (int)$r->asset_request_id ?></td><td><?= $e($r->division_name) ?></td><td><?= $e($r->item_name) ?></td><td><?= (int)$r->quantity ?></td><td><?= $e($r->reason) ?></td><td><form method="post" action="<?= ROOT ?>/zonaltreasurer/dispatchasset" onsubmit="return confirm('Approve this request and dispatch its full quantity?');"><input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>"><input type="hidden" name="request_id" value="<?= (int)$r->asset_request_id ?>"><input type="hidden" name="division_id" value="<?= (int)$r->requester_id ?>"><input type="hidden" name="catalog_item_id" value="<?= (int)$r->catalog_item_id ?>"><input type="hidden" name="quantity" value="<?= (int)$r->quantity ?>"><button class="dw-button dw-button--primary" type="submit">Approve &amp; dispatch</button></form></td></tr><?php endforeach; ?>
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
                <select id="zonal-asset-status" name="status"><option value="">All statuses</option><option value="available" <?= $status === 'available' ? 'selected' : '' ?>>Available</option></select>
            </div>
        </div>
        <div class="dw-filter-actions">
            <button type="submit" class="dw-button dw-button--primary">Apply filters</button>
        </div>
    </form>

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
                            <td><?= (int) $asset['quantity'] ?></td>
                            <td><?= $e($asset['unit']) ?></td>
                            <td><?php $status = $asset['status']; require __DIR__ . '/../partials/divisional/status-pill.view.php'; ?></td>
                            <td>
                                <div class="dw-row-actions">
                                    <button type="button" class="dw-button dw-button--ghost" data-transfer="<?= (int) $asset['id'] ?>" data-name="<?= $e($asset['name']) ?>">Transfer custody</button>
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


<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
