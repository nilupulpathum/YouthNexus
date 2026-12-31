<?php
/**
 * Club Assets — C7 full UI.
 *
 * Divisional-standard composition (UI_STANDARD §3): summary tiles, toolbar +
 * collapsible filter panel, `dv-tabs` container, `dw-table` panels with
 * `yn-pagination`, row-action buttons and `dw-modal` forms.
 *
 * Verbs (role-guarded, CSRF, audited):
 *   secretary  register stock, adjust quantity, remove zero-stock record
 *   treasurer  transfer custody, request stock from the division
 *   all three  read inventory, division-request history and transfer history
 */
$e = static function ($value) {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
};

require __DIR__ . '/../partials/icons.view.php';

$stats            = $stats ?? [];
$assets           = $assets ?? [];
$transfers        = $transfers ?? [];
$divisionRequests = $divisionRequests ?? [];
$catalog          = $catalog ?? [];
$categories       = $categories ?? [];
$custodians       = $custodians ?? [];
$club_name        = trim((string) ($club_name ?? '')) ?: 'Your club';
$club_id          = (int) ($club_id ?? 0);
$can_transfer     = !empty($can_transfer);
$can_register     = !empty($can_register);
$can_edit         = !empty($can_edit);
$can_request      = !empty($can_request);
$openRequests     = (int) ($stats['open_requests'] ?? 0);

$title = 'Club Assets - YouthNexus';
$pageTitle = 'Club Assets';
$pageDescription = 'Inventory, custody and division requests';
$currentRoute = 'club/assets';
$pageStyles = [
    ROOT . '/assets/css/divisional-workflows.css',
    ROOT . '/assets/css/divisional-tabs.css',
];
$pageScripts = [
    ROOT . '/assets/js/divisional-workflows.js',
    ROOT . '/assets/js/divisional-pagination.js',
    ROOT . '/assets/js/divisional-tabs.js',
    ROOT . '/assets/js/club.js',
];

$summaryCards = [
    ['value' => (string) ($stats['units'] ?? 0), 'label' => 'Units On Hand', 'badge' => $club_name, 'subtitle' => 'Equipment items in the club store', 'tone' => 'blue', 'target' => 'inventory'],
    ['value' => (string) ($stats['items'] ?? 0), 'label' => 'Asset Types', 'badge' => 'Active Stock', 'subtitle' => 'Catalog items with stock on hand', 'tone' => 'green', 'target' => 'inventory'],
    ['value' => (string) $openRequests, 'label' => 'Open Requests', 'badge' => $openRequests > 0 ? 'Needs Review' : 'Up to Date', 'subtitle' => 'Division requests awaiting a decision', 'tone' => $openRequests > 0 ? 'amber' : 'green', 'target' => $can_request ? 'requests' : 'inventory'],
];

require __DIR__ . '/../layouts/dashboard-start.view.php';
?>

<section class="dw-page" aria-labelledby="club-assets-heading">
    <h1 id="club-assets-heading" class="visually-hidden">Club assets</h1>

    <div class="dw-alert dw-alert--success" id="club-toast" role="status" hidden></div>
    <?php if (!empty($flash)): ?>
        <div class="dw-alert dw-alert--<?= ($flash['type'] ?? '') === 'success' ? 'success' : 'error' ?>" role="status">
            <?= yn_icon(($flash['type'] ?? '') === 'success' ? 'check' : 'info') ?><span><?= $e($flash['message'] ?? '') ?></span>
        </div>
    <?php endif; ?>

    <div class="dw-top-actions">
        <?php if ($can_request): ?>
            <button type="button" class="dw-button dw-button--secondary" id="club-request-open" data-modal-open="club-request-modal"><?= yn_icon('upload') ?> Request from Division</button>
        <?php endif; ?>
        <?php if ($can_register): ?>
            <button type="button" class="dw-button dw-button--primary db-primary-action" id="club-asset-open" data-modal-open="club-asset-modal"><?= yn_icon('plus') ?> Register Asset</button>
        <?php endif; ?>
    </div>

    <section class="dw-panel"><header class="dw-panel__header"><div><h2>Incoming assets and receipt history</h2><p>New divisional transfers update inventory when recorded. Historical receipt records remain viewable. Do not register a divisional delivery as an independent acquisition.</p></div><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/clubassetreceipt">View deliveries</a></header></section>

    <div class="dw-summary-grid dw-summary-grid--three" aria-label="Asset summary">
        <?php foreach ($summaryCards as $card): ?>
            <?php require __DIR__ . '/../partials/divisional/summary-card.view.php'; ?>
        <?php endforeach; ?>
    </div>

    <div class="dw-toolbar" aria-label="Inventory tools">
        <div class="dw-toolbar__search dw-search dw-search--plain">
            <label class="visually-hidden" for="club-asset-search">Search inventory</label>
            <input id="club-asset-search" type="search" placeholder="Search name or SKU..." autocomplete="off">
        </div>
        <button class="dw-button dw-button--secondary" type="button" data-filter-toggle aria-controls="club-asset-filters" aria-expanded="false">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
            Filters
        </button>
    </div>

    <section class="dw-filter-panel" id="club-asset-filters" hidden>
        <h2 class="dw-filter-panel__heading">Advanced Filters for Inventory</h2>
        <div class="dw-filter-grid">
            <div class="dw-field">
                <label for="club-asset-category">Category</label>
                <select id="club-asset-category">
                    <option value="">All categories</option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?= $e(strtolower($cat)) ?>"><?= $e($cat) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="dw-field">
                <label for="club-asset-status">Status</label>
                <select id="club-asset-status">
                    <option value="">All statuses</option>
                    <option value="available">Available</option>
                    <option value="outofstock">Out of Stock</option>
                </select>
            </div>
        </div>
        <div class="dw-filter-actions">
            <button class="dw-button dw-button--secondary" type="button" data-asset-reset>Reset all</button>
            <button class="dw-button dw-button--primary" type="button" data-asset-apply>Apply filters</button>
        </div>
    </section>

    <div class="dv-tabs-container" data-tab-container data-default-tab="inventory">
        <div class="dv-tablist" role="tablist" aria-label="Asset sections">
            <button class="dv-tab" type="button" role="tab" id="tab-inventory" data-tab="inventory" aria-controls="panel-inventory" aria-selected="true" tabindex="0">
                <span>Club Inventory</span>
                <span class="dv-tab__badge" data-tab-count="inventory"><?= count($assets) ?></span>
            </button>
            <?php if ($can_request): ?>
                <button class="dv-tab" type="button" role="tab" id="tab-requests" data-tab="requests" aria-controls="panel-requests" aria-selected="false" tabindex="-1">
                    <span>My Requests</span>
                    <span class="dv-tab__badge<?= $openRequests > 0 ? ' dv-tab__badge--attention' : '' ?>" data-tab-count="requests" data-tab-attention><?= count($divisionRequests) ?></span>
                </button>
            <?php endif; ?>
            <button class="dv-tab" type="button" role="tab" id="tab-transfers" data-tab="transfers" aria-controls="panel-transfers" aria-selected="false" tabindex="-1">
                <span>Transfer History</span>
                <span class="dv-tab__badge" data-tab-count="transfers"><?= count($transfers) ?></span>
            </button>
        </div>

        <div class="dv-tabpanel" role="tabpanel" id="panel-inventory" aria-labelledby="tab-inventory" data-tab="inventory">
            <div class="dv-tab-search-hint" data-tab-hint hidden></div>
            <section class="dw-panel" aria-labelledby="club-assets-list-heading">
                <header class="dw-panel__header">
                    <div>
                        <h2 id="club-assets-list-heading">Club Inventory</h2>
                        <p>Assets currently held by <?= $e($club_name) ?></p>
                    </div>
                    <span class="dw-count" data-asset-count><?= count($assets) ?> items</span>
                </header>
                <div class="dw-table-wrap">
                    <table class="dw-table">
                        <thead>
                            <tr>
                                <th>Asset</th>
                                <th>Category</th>
                                <th>SKU</th>
                                <th>Quantity</th>
                                <th>Status</th>
                                <?php if ($can_transfer || $can_edit): ?>
                                    <th>Action</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody id="club-asset-body">
                            <?php foreach ($assets as $a): ?>
                                <?php
                                $qty = (int) ($a['quantity'] ?? 0);
                                $search = strtolower(implode(' ', [$a['name'] ?? '', $a['sku'] ?? '', $a['category'] ?? '']));
                                ?>
                                <tr data-asset-row data-filter-match="true"
                                    data-search="<?= $e($search) ?>"
                                    data-status="<?= $e($a['status_key'] ?? 'available') ?>"
                                    data-category="<?= $e(strtolower($a['category'] ?? '')) ?>"
                                    data-quantity="<?= $qty ?>"
                                    data-id="<?= (int) ($a['id'] ?? 0) ?>"
                                    data-name="<?= $e($a['name'] ?? '') ?>">
                                    <td class="dw-table__description">
                                        <?= $e($a['name'] ?? '') ?>
                                    </td>
                                    <td><?= $e($a['category'] ?? '') ?></td>
                                    <td class="dw-table__reference"><?= $e($a['sku'] ?? '') ?></td>
                                    <td><?= $qty ?> <?= $e($a['unit'] ?? '') ?></td>
                                    <td><?php $status = $a['status'] ?? ''; require __DIR__ . '/../partials/divisional/status-pill.view.php'; ?></td>
                                    <?php if ($can_transfer || $can_edit): ?>
                                        <td>
                                            <div class="dw-row-actions">
                                                <?php if ($can_transfer): ?>
                                                    <button type="button" class="dw-button dw-button--ghost" data-action="transfer" data-modal-open="club-transfer-modal"<?= $qty <= 0 ? ' disabled title="No units on hand to transfer"' : '' ?>>Transfer</button>
                                                <?php endif; ?>
                                                <?php if ($can_edit): ?>
                                                    <button type="button" class="dw-button dw-button--ghost" data-action="adjust" data-modal-open="club-adjust-modal">Adjust</button>
                                                    <button type="button" class="dw-button dw-button--ghost" data-action="remove" data-modal-open="club-remove-modal"<?= $qty > 0 ? ' disabled title="Set the quantity to 0 before removing this record"' : '' ?>>Remove</button>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <nav class="yn-pagination" data-yn-pagination data-yn-page-target="club-asset-body" data-yn-page-size="10"></nav>
                <?php
                $emptyTitle = 'No asset records';
                $emptyMessage = 'Register stock or request equipment from the division to fill the club store.';
                $emptyVisible = count($assets) === 0;
                require __DIR__ . '/../partials/divisional/empty-state.view.php';
                ?>
            </section>
        </div>

        <?php if ($can_request): ?>
            <div class="dv-tabpanel" role="tabpanel" id="panel-requests" aria-labelledby="tab-requests" data-tab="requests">
                <div class="dv-tab-search-hint" data-tab-hint hidden></div>
                <section class="dw-panel" aria-labelledby="club-requests-heading">
                    <header class="dw-panel__header">
                        <div>
                            <h2 id="club-requests-heading">My Requests</h2>
                            <p>Division queue (read-only copy)</p>
                        </div>
                        <span class="dw-count" data-request-count><?= count($divisionRequests) ?> requests</span>
                    </header>
                    <div class="dw-table-wrap">
                        <table class="dw-table">
                            <thead>
                                <tr>
                                    <th>Item</th>
                                    <th>Category</th>
                                    <th>Quantity</th>
                                    <th>Reason</th>
                                    <th>Requested</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody id="club-request-body">
                                <?php foreach ($divisionRequests as $r): ?>
                                    <tr data-request-row data-filter-match="true"
                                        data-search="<?= $e(strtolower(implode(' ', [$r['item'] ?? '', $r['category'] ?? '', $r['reason'] ?? '', $r['status'] ?? '']))) ?>">
                                        <td class="dw-table__description"><?= $e($r['item'] ?? '') ?></td>
                                        <td><?= $e($r['category'] ?? '') ?></td>
                                        <td><?= (int) ($r['quantity'] ?? 0) ?></td>
                                        <td><?= $e($r['reason'] ?? '') ?></td>
                                        <td><?= $e($r['date'] ?? '') ?></td>
                                        <td><?php $status = $r['status'] ?? ''; require __DIR__ . '/../partials/divisional/status-pill.view.php'; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <nav class="yn-pagination" data-yn-pagination data-yn-page-target="club-request-body" data-yn-page-size="10"></nav>
                    <?php
                    $emptyTitle = 'No division requests';
                    $emptyMessage = 'Requests sent to the division queue appear here.';
                    $emptyVisible = count($divisionRequests) === 0;
                    require __DIR__ . '/../partials/divisional/empty-state.view.php';
                    ?>
                </section>
            </div>
        <?php endif; ?>

        <div class="dv-tabpanel" role="tabpanel" id="panel-transfers" aria-labelledby="tab-transfers" data-tab="transfers">
            <div class="dv-tab-search-hint" data-tab-hint hidden></div>
            <section class="dw-panel" aria-labelledby="club-transfers-heading">
                <header class="dw-panel__header">
                    <div>
                        <h2 id="club-transfers-heading">Transfer History</h2>
                        <p>Division allocations received and custody movements recorded by <?= $e($club_name) ?></p>
                    </div>
                    <span class="dw-count" data-transfer-count><?= count($transfers) ?> transfers</span>
                </header>
                <div class="dw-table-wrap">
                    <table class="dw-table">
                        <thead>
                            <tr>
                                <th>Transfer</th>
                                <th>Item</th>
                                <th>Direction</th>
                                <th>Quantity</th>
                                <th>Date</th>
                                <th>Recorded By</th>
                                <th>Status</th>
                                <th>Notes</th>
                            </tr>
                        </thead>
                        <tbody id="club-transfer-body">
                            <?php foreach ($transfers as $t): ?>
                                <?php
                                $fromClub = $t->from_owner_level === 'Club' && (int) $t->from_owner_id === $club_id;
                                $toClub = $t->to_owner_level === 'Club' && (int) $t->to_owner_id === $club_id;
                                if ($fromClub && $toClub) {
                                    $direction = 'Custody';
                                } elseif ($toClub) {
                                    $direction = 'From Division';
                                } else {
                                    $direction = 'Out of Club';
                                }
                                $transferRef = 'TRF-' . str_pad((string) $t->transfer_id, 4, '0', STR_PAD_LEFT);
                                ?>
                                <tr data-transfer-row data-filter-match="true"
                                    data-search="<?= $e(strtolower(implode(' ', [$transferRef, $t->item_name, $t->sku, $t->category, $direction, $t->status, $t->notes]))) ?>"
                                    data-date="<?= $e($t->transfer_date) ?>">
                                    <td class="dw-table__reference"><?= $e($transferRef) ?></td>
                                    <td class="dw-table__description">
                                        <?= $e($t->item_name) ?><br><small><?= $e($t->sku) ?></small>
                                    </td>
                                    <td><?= $e($direction) ?></td>
                                    <td><?= (int) $t->quantity ?> <?= $e($t->unit) ?></td>
                                    <td><?= $e(date('d M Y', strtotime((string) $t->transfer_date))) ?></td>
                                    <td><?= $e(trim((string) $t->transferred_by_name) ?: 'Club Treasurer') ?></td>
                                    <td><?php $status = $t->status; require __DIR__ . '/../partials/divisional/status-pill.view.php'; ?></td>
                                    <td><?= $e($t->notes ?: '-') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <nav class="yn-pagination" data-yn-pagination data-yn-page-target="club-transfer-body" data-yn-page-size="10"></nav>
                <?php
                $emptyTitle = 'No transfers recorded';
                $emptyMessage = 'Division allocations and custody transfers appear here once recorded.';
                $emptyVisible = count($transfers) === 0;
                require __DIR__ . '/../partials/divisional/empty-state.view.php';
                ?>
            </section>
        </div>
    </div>
</section>

<?php if ($can_request): ?>
    <div id="club-request-modal" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="req-modal-title" aria-hidden="true" hidden>
        <div class="dw-modal__backdrop" data-modal-close></div>
        <div class="dw-modal__dialog">
            <header class="dw-modal__header">
                <div>
                    <p>Treasurer action</p>
                    <h2 id="req-modal-title">Request from Division</h2>
                </div>
                <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
            </header>
            <div class="dw-modal__body">
                <p>Requests land in the division queue as Pending and are decided there.</p>
                <form id="club-request-form" action="<?= ROOT ?>/club/requestAsset" method="post" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= $e($csrf_token ?? '') ?>">
                    <div class="dw-field">
                        <label for="req-item">Item</label>
                        <select id="req-item" name="catalog_item_id" required>
                            <option value="">Select item...</option>
                            <?php foreach ($catalog as $item): ?>
                                <option value="<?= (int) $item->catalog_item_id ?>"><?= $e($item->item_name . ' (' . $item->category . ')') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="dw-field">
                        <label for="req-qty">Quantity</label>
                        <input id="req-qty" name="quantity" type="number" required min="1" step="1" placeholder="e.g., 2">
                    </div>
                    <div class="dw-field dw-field--span-2">
                        <label for="req-just">Reason</label>
                        <textarea id="req-just" name="reason" rows="3" required maxlength="500" placeholder="Why does the club need this, and for which event?"></textarea>
                    </div>
                    <div class="dw-alert dw-alert--error" id="req-error" role="alert" hidden></div>
                </form>
            </div>
            <footer class="dw-modal__footer">
                <button type="button" class="dw-button dw-button--secondary" data-modal-close>Cancel</button>
                <button type="submit" class="dw-button dw-button--primary" form="club-request-form">Submit Request</button>
            </footer>
        </div>
    </div>
<?php endif; ?>

<?php if ($can_register): ?>
    <div id="club-asset-modal" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="asset-modal-title" aria-hidden="true" hidden>
        <div class="dw-modal__backdrop" data-modal-close></div>
        <div class="dw-modal__dialog">
            <header class="dw-modal__header">
                <div>
                    <p>Secretary action</p>
                    <h2 id="asset-modal-title">Register Asset</h2>
                </div>
                <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
            </header>
            <div class="dw-modal__body">
                <p>New stock enters as Available in the club inventory.</p>
                <form id="club-asset-form" action="<?= ROOT ?>/club/registerAsset" method="post" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= $e($csrf_token ?? '') ?>">
                    <div class="dw-field dw-field--span-2">
                        <label for="asset-item">Catalog item</label>
                        <select id="asset-item" name="catalog_item_id" required>
                            <option value="">Select item...</option>
                            <?php foreach ($catalog as $item): ?>
                                <option value="<?= (int) $item->catalog_item_id ?>"><?= $e($item->item_name . ' (' . $item->category . ')') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="dw-field">
                        <label for="asset-qty">Quantity</label>
                        <input id="asset-qty" name="quantity" type="number" required min="1" step="1" placeholder="e.g., 2">
                    </div>
                    <div class="dw-field dw-field--span-2">
                        <label for="asset-note">Note (optional)</label>
                        <input id="asset-note" name="note" type="text" maxlength="500" autocomplete="off" placeholder="e.g., Donated for the tournament">
                    </div>
                    <div class="dw-alert dw-alert--error" id="asset-error" role="alert" hidden></div>
                </form>
            </div>
            <footer class="dw-modal__footer">
                <button type="button" class="dw-button dw-button--secondary" data-modal-close>Cancel</button>
                <button type="submit" class="dw-button dw-button--primary" form="club-asset-form">Register Asset</button>
            </footer>
        </div>
    </div>

    <div id="club-adjust-modal" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="adjust-modal-title" aria-hidden="true" hidden>
        <div class="dw-modal__backdrop" data-modal-close></div>
        <div class="dw-modal__dialog">
            <header class="dw-modal__header">
                <div>
                    <p>Secretary action</p>
                    <h2 id="adjust-modal-title">Adjust Quantity</h2>
                </div>
                <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
            </header>
            <div class="dw-modal__body">
                <p id="adjust-asset-name" class="dw-muted-copy"></p>
                <form id="club-adjust-form" action="<?= ROOT ?>/club/adjustAsset" method="post" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= $e($csrf_token ?? '') ?>">
                    <input type="hidden" id="adjust-item-id" name="catalog_item_id" value="">
                    <div class="dw-field">
                        <label for="adjust-quantity">New quantity</label>
                        <input id="adjust-quantity" name="quantity" type="number" required min="0" step="1">
                    </div>
                    <div class="dw-field dw-field--span-2">
                        <label for="adjust-reason">Adjustment reason</label>
                        <textarea id="adjust-reason" name="reason" rows="3" required maxlength="500" placeholder="Damaged, lost, counted, returned..."></textarea>
                    </div>
                    <div class="dw-alert dw-alert--error" id="adjust-error" role="alert" hidden></div>
                </form>
            </div>
            <footer class="dw-modal__footer">
                <button type="button" class="dw-button dw-button--secondary" data-modal-close>Cancel</button>
                <button type="submit" class="dw-button dw-button--primary" form="club-adjust-form">Save Quantity</button>
            </footer>
        </div>
    </div>

    <div id="club-remove-modal" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="remove-modal-title" aria-hidden="true" hidden>
        <div class="dw-modal__backdrop" data-modal-close></div>
        <div class="dw-modal__dialog">
            <header class="dw-modal__header">
                <div>
                    <p>Secretary action</p>
                    <h2 id="remove-modal-title">Remove Inventory Record</h2>
                </div>
                <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
            </header>
            <div class="dw-modal__body">
                <p id="remove-asset-name" class="dw-muted-copy"></p>
                <p>This removes the zero-stock record from the club inventory. The catalog item and audit history stay intact.</p>
                <form id="club-remove-form" action="<?= ROOT ?>/club/deleteAsset" method="post" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= $e($csrf_token ?? '') ?>">
                    <input type="hidden" id="remove-item-id" name="catalog_item_id" value="">
                </form>
            </div>
            <footer class="dw-modal__footer">
                <button type="button" class="dw-button dw-button--secondary" data-modal-close>Cancel</button>
                <button type="submit" class="dw-button dw-button--danger" form="club-remove-form">Remove Record</button>
            </footer>
        </div>
    </div>
<?php endif; ?>

<?php if ($can_transfer): ?>
    <div id="club-transfer-modal" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="transfer-title" aria-hidden="true" hidden>
        <div class="dw-modal__backdrop" data-modal-close></div>
        <div class="dw-modal__dialog">
            <header class="dw-modal__header">
                <div>
                    <p>Treasurer action</p>
                    <h2 id="transfer-title">Transfer Custody</h2>
                </div>
                <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
            </header>
            <div class="dw-modal__body">
                <p id="transfer-asset" class="dw-muted-copy"></p>
                <form id="club-transfer-form" action="<?= ROOT ?>/club/transferAsset" method="post" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= $e($csrf_token ?? '') ?>">
                    <input type="hidden" id="transfer-item-id" name="catalog_item_id" value="">
                    <div class="dw-field">
                        <label for="transfer-custodian">Custodian</label>
                        <select id="transfer-custodian" name="custodian">
                            <?php foreach ($custodians as $c): ?>
                                <option value="<?= $e($c) ?>"><?= $e($c) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="dw-field">
                        <label for="transfer-date">Transfer date</label>
                        <input id="transfer-date" name="transfer_date" type="date" required>
                    </div>
                    <div class="dw-field">
                        <label for="transfer-note">History note (required)</label>
                        <textarea id="transfer-note" name="note" rows="3" placeholder="Condition, purpose, expected return..."></textarea>
                    </div>
                </form>
                <div class="dw-alert dw-alert--error" id="transfer-error" role="alert" hidden></div>
            </div>
            <footer class="dw-modal__footer">
                <button type="button" class="dw-button dw-button--secondary" data-modal-close>Cancel</button>
                <button type="submit" class="dw-button dw-button--primary" form="club-transfer-form">Confirm transfer</button>
            </footer>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
