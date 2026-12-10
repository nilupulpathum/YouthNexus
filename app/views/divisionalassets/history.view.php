<?php
$e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
require_once __DIR__ . '/../partials/icons.view.php';
$title = 'Asset Movement History - YouthNexus';
$pageTitle = 'Asset Movement History';
$pageDescription = 'Incoming and outgoing asset movements for your division';
$currentRoute = 'divisionalassets';
$pageStyles = [ROOT . '/assets/css/divisional-workflows.css', ROOT . '/assets/css/divisional-asset-receipts.css?v=stage62'];
$pageScripts = [ROOT . '/assets/js/divisional-pagination.js', ROOT . '/assets/js/divisional-asset-history.js'];
require __DIR__ . '/../layouts/dashboard-start.view.php';
?>
<section class="dw-page asset-receipts-page ar-history">
  <div class="ar-history-actions"><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/divisionalassets">Back to Manage Assets</a><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/clubassetreceipt">Club delivery verification</a><?php if ($itemId !== null): ?><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/divisionalassets/history">All assets</a><?php endif; ?></div>
  <section class="dw-panel">
    <header class="dw-panel__header"><div><h2><?= $itemId === null ? 'All asset movements' : ($history ? $e($history[0]->item_name) : 'Selected asset') ?></h2><p>Track deliveries and transfers involving your division.</p></div><span class="dw-count"><?= count($history) ?> movements</span></header>
    <?php if (!$history): ?><div class="ar-empty"><div><strong>No movements recorded</strong><p>Transfers involving this selection will appear here.</p></div></div><?php else: ?>
    <div class="ar-history-filters"><label class="dw-field">Search movements<input type="search" data-ar-search placeholder="Asset, reference or organization"></label><label class="dw-field">Direction<select data-ar-direction><option value="">All movements</option><option value="Incoming">Incoming</option><option value="Outgoing">Outgoing</option></select></label></div>
    <div class="dw-table-wrap"><table class="dw-table yn-table ar-history-table"><thead><tr><th>Transfer / date</th><th>Asset</th><th>Direction / organization</th><th>Quantity</th><th>Status</th><th>Details</th></tr></thead><tbody id="ar-movement-body">
      <?php foreach ($history as $t): ?>
      <tr data-filter-match="true" data-direction="<?= $e($t->direction) ?>">
        <td><strong>TRF-<?= (int)$t->transfer_id ?></strong><small><?= $e($t->transfer_date) ?></small></td>
        <td><strong><?= $e($t->item_name) ?></strong><small><?= $e($t->sku) ?></small></td>
        <td><span class="ar-direction"><?= $e($t->direction) ?></span><small><?= $e($t->counterpart) ?></small></td>
        <td><?= (int)$t->quantity ?> <?= $e($t->unit) ?><?php if ($t->batch_received !== null): ?><small>Received: <?= (int)$t->batch_received ?></small><?php endif; ?></td>
        <td><span class="ar-status"><?= $e($t->status === 'In-Transit' ? 'Awaiting receipt' : $t->status) ?></span></td>
        <td><details class="ar-disclosure"><summary>View details</summary><dl><dt>Sent by</dt><dd><?= $e($t->sender_name ?: 'Not recorded') ?></dd><dt>Last receipt confirmation</dt><dd><?= $e($t->received_at ?? 'Not recorded') ?></dd><dt>Notes</dt><dd><?= $e($t->notes ?: 'No notes') ?></dd></dl></details></td>
      </tr><?php endforeach; ?>
    </tbody></table></div><div class="ar-empty" data-ar-no-results hidden>No matching movements.</div><nav class="yn-pagination" data-yn-pagination data-yn-page-target="ar-movement-body" data-yn-page-size="10" aria-label="Movement pages"></nav><?php endif; ?>
  </section>
  <section class="dw-panel"><header class="dw-panel__header"><div><h2>Receipt history</h2><p>Confirmed deliveries received by your division.</p></div></header>
    <?php if (!$receiptEvents): ?><div class="ar-empty"><div><strong>No receipt confirmations recorded</strong><p>Confirmed incoming deliveries will appear here.</p></div></div><?php else: ?><div class="dw-table-wrap"><table class="dw-table yn-table"><thead><tr><th>Transfer</th><th>Asset</th><th>Received quantity</th><th>Received by</th><th>Received at</th><th>Receipt note</th></tr></thead><tbody><?php foreach ($receiptEvents as $event): ?><tr><td>TRF-<?= (int)$event->transfer_id ?></td><td><?= $e($event->item_name) ?></td><td><?= (int)$event->quantity ?></td><td><?= $e($event->received_by_name) ?></td><td><?= $e($event->received_at) ?></td><td><?= $e($event->notes) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
  </section>
</section>
<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
