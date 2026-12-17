<?php
$e=static fn($v)=>htmlspecialchars((string)($v??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$ref=static fn($id)=>'TRF-'.str_pad((string)$id,4,'0',STR_PAD_LEFT);
$sender=$role==='DivisionalTreasurer';
$title='Asset deletion requests — YouthNexus'; $pageTitle=$sender?'Asset deletion requests':'Asset deletion approvals';
$pageDescription='Controlled cancellation of mistaken, unreceived asset dispatches'; $currentRoute=$sender?'divisionalassets':'clubassetcancel';
$pageStyles=[ROOT.'/assets/css/tokens.css',ROOT.'/assets/css/divisional-workflows.css',ROOT.'/assets/css/club-asset-receipt.css?v=stage66a'];
$pageScripts=[ROOT.'/assets/js/club-asset-receipt.js?v=stage66a'];
require __DIR__.'/../layouts/dashboard-start.view.php';
?>
<div class="dw-page car-page" data-car-page aria-label="Asset transfer deletion">
  <nav class="car-actions" aria-label="Asset deletion navigation">
    <?php if ($sender): ?>
      <a class="dw-button dw-button--secondary" href="<?= ROOT ?>/divisionalassets?tab=deletions">Back to Asset Deletion</a>
      <a class="dw-button dw-button--secondary" href="<?= ROOT ?>/clubassetreceipt">Outgoing deliveries</a>
    <?php else: ?>
      <a class="dw-button dw-button--secondary" href="<?= ROOT ?>/divisionalcoordinator">Back to dashboard</a>
      <?php if (isset($transfer)): ?><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/clubassetcancel">All deletion requests</a><?php endif; ?>
    <?php endif; ?>
  </nav>
  <?php if($flash): ?><div class="dw-alert dw-alert--<?= $flash['type']==='success'?'success':'error' ?>" role="status"><?= $e($flash['message']) ?></div><?php endif; ?>
  <?php if(isset($requests)): ?>
  <section class="dw-panel"><header class="dw-panel__header"><div><h2><?= $sender?'My division’s deletion requests':'Review deletion requests' ?></h2><p>Approval does not restore inventory. Only the Divisional Treasurer can execute an independently approved cancellation.</p></div><span class="dw-status"><?= count($requests) ?> transfers</span></header>
    <?php if(!$requests): ?><div class="dw-panel__body"><p class="car-empty">No deletion requests recorded.<?= $sender?' Open an eligible outgoing delivery to request deletion.':'' ?></p></div><?php else: ?>
    <div class="dw-table-wrap"><table class="dw-table yn-table car-table"><thead><tr><th>Transfer</th><th>Club</th><th>Asset</th><th>Quantity</th><th>Deletion status</th><th>Action</th></tr></thead><tbody>
    <?php foreach($requests as $r): ?><tr><td><?= $e($ref($r->transfer_id)) ?></td><td><?= $e($r->club_name) ?></td><td><?= $e($r->item_name) ?></td><td><?= (int)$r->quantity ?> <?= $e($r->unit) ?></td><td><span class="dw-status <?= ClubAssetCancellationRules::held($r->action)?'dw-status--processing':'car-status--legacy' ?>"><?= $e(ClubAssetCancellationRules::label($r->action)) ?></span></td><td><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/clubassetcancel/index/<?= (int)$r->transfer_id ?>">View / review</a></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
  </section>
  <?php else: $id=(int)$transfer->transfer_id; $last=$cancellation['action']; $eligible=ClubAssetCancellationRules::eligible($transfer,$receipt); ?>
    <section class="dw-panel car-overview"><header class="dw-panel__header"><div><p class="car-reference"><?= $e($ref($id)) ?></p><h2><?= $e($transfer->item_name) ?></h2><p><?= $e($transfer->division_name) ?> → <?= $e($transfer->club_name) ?> · <?= $e($transfer->transfer_date) ?></p></div><span class="dw-status <?= ClubAssetCancellationRules::held($last)?'dw-status--processing':'car-status--legacy' ?>"><?= $e(ClubAssetCancellationRules::label($last)) ?></span></header>
    <div class="dw-panel__body"><div class="car-summary"><div class="car-stat"><span>Original dispatch</span><strong><?= (int)$transfer->quantity ?></strong><p><?= $e($transfer->unit) ?></p></div><div class="car-stat"><span>Verified receipts</span><strong><?= $receipt?(int)$receipt['received']:'—' ?></strong><p>Already credited to club</p></div><div class="car-stat"><span>Restored to division</span><strong><?= $last==='Execute'?(int)$transfer->quantity:0 ?></strong><p>Only after approved deletion</p></div></div>
    <dl class="car-meta"><div><dt>Transfer status</dt><dd><?= $e($transfer->status) ?></dd></div><div><dt>Dispatch notes</dt><dd><?= $e($transfer->notes) ?></dd></div><div><dt>Original request</dt><dd><?= !empty($dispatch->request_id)?'AR-'.(int)$dispatch->request_id:'Direct dispatch' ?></dd></div><div><dt>Dispatch evidence</dt><dd><?php if($dispatch): ?><a class="car-reference" href="<?= ROOT ?>/clubassetcancel/evidence/<?= $id ?>/<?= (int)$dispatch->event_id ?>/dispatch">Download original dispatch evidence</a><?php else: ?>Not available<?php endif; ?></dd></div></dl></div></section>
    <?php if($history): $latest=$history[count($history)-1]; $currentRequest=null; foreach(array_reverse($history) as $event) { if($event->action==='Request'){ $currentRequest=$event; break; } } ?>
    <section class="dw-panel"><header class="dw-panel__header"><div><h2>Deletion request and review</h2><p>Review the original reason and evidence before taking action.</p></div></header><div class="dw-panel__body">
      <dl class="car-meta"><div><dt>Requested by</dt><dd>Officer #<?= (int)$currentRequest->actor_user_id ?></dd></div><div><dt>Reason for deletion</dt><dd><?= $e($currentRequest->notes) ?><br><a class="car-reference" href="<?= ROOT ?>/clubassetcancel/evidence/<?= $id ?>/<?= (int)$currentRequest->event_id ?>">Download request evidence</a></dd></div><?php if($latest->action!=='Request'): ?><div><dt>Latest decision</dt><dd><?= $e(ClubAssetCancellationRules::label($latest->action)) ?></dd></div><div><dt>Officer #<?= (int)$latest->actor_user_id ?> — Remarks</dt><dd><?= $e($latest->notes) ?><?php if($latest->evidence_mime): ?><br><a class="car-reference" href="<?= ROOT ?>/clubassetcancel/evidence/<?= $id ?>/<?= (int)$latest->event_id ?>">Download execution evidence</a><?php endif; ?></dd></div><?php endif; ?></dl></div></section>
    <?php endif; ?>
    <?php $actions=[]; if($eligible){
      if($sender && in_array($last,[null,'Reject','Withdraw'],true)) $actions=['Request'=>'Request deletion'];
      elseif($sender && $last==='Request') $actions=['Withdraw'=>'Withdraw request'];
      elseif($sender && $last==='Approve' && $user!==$cancellation['approver']) $actions=['Execute'=>'Delete transfer (cancel)','Withdraw'=>'Withdraw approval'];
      elseif(!$sender && $last==='Request' && $user!==$cancellation['requester']) $actions=['Approve'=>'Approve deletion','Reject'=>'Reject deletion'];
    }
    $hints=['Request'=>'Explain the mistaken entry and provide evidence that all dispatched units are physically accounted for in the division. Receipt actions will be held.', 'Approve'=>'Independently review the reason and evidence. Approval alone does not alter stock.', 'Reject'=>'Reject the request and release the receipt hold.', 'Withdraw'=>'Withdraw the deletion request or unused approval and release the receipt hold.', 'Execute'=>'Cancel the original transfer, restore its full quantity to divisional stock once, and retain evidence and history.']; ?>
    <section class="dw-panel"><header class="dw-panel__header"><div><h2>Deletion actions</h2><p>No hard deletion. Received assets require a separate controlled return/reversal procedure.</p></div></header><div class="dw-panel__body car-forms">
    <?php if(!$actions): ?><p class="car-empty"><?= $last==='Execute'?'Cancelled. History is retained.':(!$eligible?'Not eligible: only Stage 6.6 managed dispatches with no receipt or discrepancy history can be cancelled.':'No action available for your role at this stage.') ?></p><?php endif; ?>
    <?php foreach($actions as $action=>$label): $proof=in_array($action,['Request','Execute'],true); $attest=$proof||$action==='Approve'; ?>
    <article class="car-action-card"><div class="car-action-copy"><h3><?= $e($label) ?></h3><p><?= $e($hints[$action]) ?></p></div><details class="car-details" data-car-action="<?= $e($action) ?>"><summary class="dw-button <?= in_array($action,['Reject','Withdraw'],true)?'dw-button--secondary':'dw-button--primary' ?>"><?= $e($label) ?></summary><div class="car-dialog-content"><header class="car-dialog-header"><div><h2 id="car-title-<?= $e($action) ?>"><?= $e($label) ?></h2><p><?= $e($ref($id)) ?> · <?= $e($transfer->item_name) ?></p></div></header>
    <form class="car-form" method="post" enctype="multipart/form-data" action="<?= ROOT ?>/clubassetcancel/update/<?= $id ?>"><input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>"><input type="hidden" name="version" value="<?= (int)$cancellation['version'] ?>"><input type="hidden" name="receipt_version" value="<?= (int)$receipt['version'] ?>"><input type="hidden" name="action" value="<?= $e($action) ?>">
    <div class="car-wide car-dialog-summary"><span>Transfer quantity</span><strong><?= (int)$transfer->quantity ?> <?= $e($transfer->unit) ?></strong><p><?= $e($hints[$action]) ?></p></div><label class="dw-field car-wide"><span class="car-label">Reason / remarks *</span><textarea name="notes" minlength="5" maxlength="500" rows="4" required></textarea></label>
    <?php if($proof): ?><label class="dw-field car-wide"><span class="car-label">Supporting evidence *</span><input type="file" name="evidence" accept="application/pdf,image/jpeg,image/png" required><small>PDF, JPG or PNG, maximum 5 MiB. Confirm stock was never handed over or is physically back in the division.</small></label><?php endif; ?>
    <?php if($attest): ?><label class="car-check car-wide"><input type="checkbox" name="attested" value="1" required><span><?= $action==='Approve'?'I independently reviewed the reason and evidence and authorize cancellation only if all units remain accounted for in the division.':'I confirm no units remain with the club or in transit; all units are physically accounted for in divisional custody.' ?></span></label><?php endif; ?>
    <div class="car-dialog-actions car-wide"><button class="dw-button dw-button--primary" type="submit"><?= $e($label) ?></button></div></form></div></details></article>
    <?php endforeach; ?></div></section>
    <section class="dw-panel"><header class="dw-panel__header"><div><h2>Approval and deletion history</h2><p>Original dispatch and all decisions are retained.</p></div></header><?php if(!$history): ?><div class="dw-panel__body"><p class="car-empty">No deletion history yet.</p></div><?php else: ?><div class="dw-table-wrap"><table class="dw-table yn-table car-table"><thead><tr><th>Action / date</th><th>Officer ID</th><th>Reason / remarks</th><th>Evidence</th></tr></thead><tbody><?php foreach($history as $h): ?><tr><td><strong><?= $e(ClubAssetCancellationRules::label($h->action)) ?></strong><small class="car-muted"><?= $e($h->created_at) ?></small></td><td><?= (int)$h->actor_user_id ?></td><td><?= nl2br($e($h->notes)) ?></td><td><?php if($h->evidence_mime): ?><a class="car-reference" href="<?= ROOT ?>/clubassetcancel/evidence/<?= $id ?>/<?= (int)$h->event_id ?>">Download evidence</a><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
  <?php endif; ?>
</div>
<?php require __DIR__.'/../layouts/dashboard-end.view.php'; ?>
