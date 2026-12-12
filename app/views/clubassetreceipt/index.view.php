<?php
$e=static fn($v)=>htmlspecialchars((string)($v??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$ref=static fn($id)=>'TRF-'.str_pad((string)$id,4,'0',STR_PAD_LEFT);
$cancellationAction=$cancellationAction??null;
$sender=$role==='DivisionalTreasurer'; $back=$sender?'divisionalassets':'club/assets';
$title='Asset delivery verification — YouthNexus'; $pageTitle='Asset delivery verification';
$pageDescription=$sender?'Outgoing club deliveries':'Incoming divisional deliveries'; $currentRoute=$back;
$pageStyles=[ROOT.'/assets/css/tokens.css',ROOT.'/assets/css/divisional-workflows.css',ROOT.'/assets/css/club-asset-receipt.css?v=stage66a'];
$pageScripts=[ROOT.'/assets/js/club-asset-receipt.js?v=stage66a'];
$labels=['Dispatch'=>'Physical dispatch','Observation'=>'Discrepancy reported','Response'=>'Division response','Accept'=>'Resolution accepted','Reject'=>'Response rejected','Receipt'=>'Verified receipt batch'];
$display=static function($status,$latest,$received,$managed){
    if (!$managed) return 'Legacy '.$status;
    if ($status!=='In-Transit') return $status;
    return match($latest){'Observation','Reject'=>'Discrepancy open','Response'=>'Response awaiting review','Accept'=>'Resolution accepted — receipt pending',default=>$received?'Partially received':'Awaiting receipt'};
};
// Presentation only: keep the existing transfer state and action eligibility unchanged.
$statusClass=static function($status,$latest,$managed){
    if (!$managed) return 'car-status--legacy';
    if ($status==='Completed') return 'dw-status--completed';
    if ($status!=='In-Transit') return 'car-status--legacy';
    return match($latest){'Observation','Reject'=>'dw-status--open','Response'=>'dw-status--processing',default=>'car-status--transit'};
};
$actionHints=[
    'Receipt'=>'Credit only the newly received, correct and serviceable units.',
    'Observation'=>'Record a delivery issue. This does not credit inventory.',
    'Response'=>'Explain the corrective action and attach evidence. No stock is credited.',
    'Accept'=>'Accept only after verifying all outstanding units. Receipt posting remains separate.',
    'Reject'=>'Return the issue to the division for further investigation. No stock is credited.',
];
require __DIR__.'/../layouts/dashboard-start.view.php';
?>
<div class="dw-page car-page" data-car-page aria-label="Asset delivery verification">
  <nav class="car-actions" aria-label="Asset delivery navigation"><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/<?= $e($back) ?>">Back to assets</a><?php if ($sender): ?><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/divisionalassets?tab=deletions">Deletion requests</a><?php endif; ?><?php if (isset($transfer)): ?><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/clubassetreceipt"><?= yn_icon('clipboard') ?> All deliveries</a><?php endif; ?></nav>
  <?php if ($flash): ?><div class="dw-alert dw-alert--<?= $flash['type']==='success'?'success':'error' ?>" role="<?= $flash['type']==='success'?'status':'alert' ?>"><?= $e($flash['message']) ?></div><?php endif; ?>
  <?php if (isset($deliveries)): ?>
    <section class="dw-panel"><header class="dw-panel__header"><div><h2><?= $sender?'Outgoing':'Incoming' ?> deliveries</h2><p>Only verified receipt batches count towards club inventory. Historical deliveries are read-only.</p></div><span class="dw-status"><?= count($deliveries) ?> deliveries</span></header>
    <?php if (!$deliveries): ?><div class="dw-panel__body"><p class="car-empty">No deliveries recorded.</p></div><?php else: ?><div class="dw-table-wrap"><table class="dw-table yn-table car-table"><thead><tr><th>Transfer</th><th><?= $sender?'Club':'Division' ?></th><th>Asset</th><th>Dispatched</th><th>Verified</th><th>Outstanding</th><th>Status</th></tr></thead><tbody>
    <?php foreach ($deliveries as $d): ?><tr><td><a class="car-reference" href="<?= ROOT ?>/clubassetreceipt/index/<?= (int)$d->transfer_id ?>"><?= $e($ref($d->transfer_id)) ?></a><small class="car-muted"><?= $e($d->transfer_date) ?></small></td><td><?= $e($sender?$d->club_name:$d->division_name) ?></td><td><?= $e($d->item_name) ?></td><td><?= (int)$d->quantity ?> <?= $e($d->unit) ?></td><td><?= $d->managed?(int)$d->received:'—' ?></td><td><?= $d->managed?($d->status==='Cancelled'?0:(int)$d->quantity-(int)$d->received):'—' ?></td><td><span class="dw-status <?= $statusClass($d->status,$d->latest_event,(bool)$d->managed) ?>"><?= $e(ClubAssetCancellationRules::held($d->cancellation_action??null)?ClubAssetCancellationRules::label($d->cancellation_action):$display($d->status,$d->latest_event,(int)$d->received,(bool)$d->managed)) ?></span></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?></section>
  <?php else: $id=(int)$transfer->transfer_id; ?>
    <section class="dw-panel car-overview">
      <header class="dw-panel__header"><div><p class="car-reference"><?= $e($ref($id)) ?></p><h2><?= $e($transfer->item_name) ?></h2><p><?= $e($transfer->division_name) ?> → <?= $e($transfer->club_name) ?> · <?= $e($transfer->transfer_date) ?></p></div><span class="dw-status <?= $statusClass($transfer->status,$state['last']->event_type??null,$state!==null) ?>"><?= $e(ClubAssetCancellationRules::held($cancellationAction)?ClubAssetCancellationRules::label($cancellationAction):$display($transfer->status,$state['last']->event_type??null,$state['received']??0,$state!==null)) ?></span></header>
      <div class="dw-panel__body">
        <div class="car-summary" aria-label="Delivery quantities">
          <div class="car-stat"><span>Dispatched</span><strong><?= (int)$transfer->quantity ?> <small><?= $e($transfer->unit) ?></small></strong><p>Original dispatch quantity</p></div>
          <div class="car-stat car-stat--verified"><span>Verified receipts</span><strong><?= $state?(int)$state['received']:'—' ?></strong><p><?= $state?'Credited to club inventory':'Not recorded (legacy)' ?></p></div>
          <div class="car-stat car-stat--outstanding"><span>Outstanding</span><strong><?= $state?($transfer->status==='Cancelled'?0:(int)$state['remaining']):'—' ?></strong><p><?= $transfer->status==='Cancelled'?'Returned to division / cancelled':($state?'Not yet credited':'Not recorded (legacy)') ?></p></div>
        </div>
        <dl class="car-meta"><div><dt>Request</dt><dd><?= !empty($events[0]->request_id)?'AR-'.(int)$events[0]->request_id:'—' ?></dd></div><div><dt>Dispatch notes</dt><dd><?= $e($transfer->notes) ?></dd></div></dl>
      </div>
    </section>
    <?php if ($sender && (ClubAssetCancellationRules::eligible($transfer,$state) || $cancellationAction!==null)): ?><section class="dw-panel"><header class="dw-panel__header"><div><h2>Mistaken transfer</h2><p>Request independent coordinator approval before deletion. No stock is restored until the treasurer executes the approved cancellation.</p></div><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/clubassetcancel/index/<?= $id ?>"><?= $cancellationAction===null?'Request deletion':'View deletion request' ?></a></header></section><?php endif; ?>
    <?php if (ClubAssetCancellationRules::held($cancellationAction)): ?><div class="dw-alert dw-alert--warning">Deletion request pending or approved. Receipt and discrepancy actions are temporarily held. No stock has been restored.</div>
    <?php elseif ($transfer->status==='Cancelled'): ?><div class="dw-alert dw-alert--warning">This transfer was cancelled and retained in history. No receipt can be posted.</div>
    <?php elseif (!$state): ?><div class="dw-alert dw-alert--warning">Historical transfer. No new receipts or evidence can be added and no historical stock will be replayed.</div>
    <?php elseif ($transfer->status==='In-Transit' && $transfer->club_status==='Active'): ?>
      <?php $actions=[];
      if ($sender && $state['issue']==='Open') $actions=['Response'=>'Record corrective response'];
      if ($role==='ClubTreasurer') $actions=match($state['issue']){'None','Accepted'=>['Receipt'=>'Confirm verified receipt','Observation'=>'Report a discrepancy'],'Responded'=>['Accept'=>'Accept verified resolution','Reject'=>'Reject response'],default=>[]}; ?>
      <section class="dw-panel"><header class="dw-panel__header"><div><h2>Delivery actions</h2><p>Only the Club Treasurer can credit physically received, correct and serviceable items. All actions retain evidence.</p></div></header><div class="dw-panel__body car-forms">
      <?php if (!$actions): ?><p class="car-empty">No action is available for your role at this stage. An unresolved discrepancy must be investigated before further receipts.</p><?php endif; ?>
      <?php foreach ($actions as $type=>$label): $observation=in_array($type,['Observation','Reject'],true); $full=$type==='Accept'||($type==='Receipt'&&$state['issue']==='Accepted'); ?>
        <article class="car-action-card">
          <div class="car-action-copy"><h3><?= $e($label) ?></h3><p><?= $e($actionHints[$type]) ?></p></div>
          <details class="car-details" data-car-action="<?= $e($type) ?>">
            <summary class="dw-button <?= $observation?'dw-button--secondary':'dw-button--primary' ?>"><?= yn_icon($observation?'info':($type==='Response'?'pen':'check')) ?> <?= $e($label) ?></summary>
            <div class="car-dialog-content">
              <header class="car-dialog-header"><div><h2 id="car-title-<?= $e($type) ?>"><?= $e($label) ?></h2><p><?= $e($ref($id)) ?> · <?= $e($transfer->item_name) ?></p></div></header>
              <form class="car-form" method="post" enctype="multipart/form-data" action="<?= ROOT ?>/clubassetreceipt/update/<?= $id ?>">
                <div class="car-wide car-dialog-summary"><span>Outstanding quantity</span><strong><?= (int)$state['remaining'] ?> <?= $e($transfer->unit) ?></strong><p><?= $e($actionHints[$type]) ?></p></div>
          <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>"><input type="hidden" name="version" value="<?= (int)$state['version'] ?>"><input type="hidden" name="action" value="<?= $e($type) ?>">
          <?php if ($type!=='Response'): ?><label class="dw-field"><span class="car-label">Correct, serviceable units verified <span aria-hidden="true">*</span></span><input type="number" name="quantity" min="<?= $observation?0:1 ?>" max="<?= (int)$state['remaining'] ?>" step="1" <?= $full?'readonly value="'.(int)$state['remaining'].'"':'' ?> required><small><?= $observation?'Record the acceptable units observed, not unexpected or damaged units. This does not credit stock.':($full?'All remaining units must be physically verified.':'Use only the newly received batch; do not include already credited units.') ?></small></label><?php endif; ?>
          <?php if ($observation): ?><label class="dw-field"><span class="car-label">Discrepancy type <span aria-hidden="true">*</span></span><select name="reason" required><option value="">Choose reason</option><?php foreach(ClubAssetReceiptRules::REASONS as $key=>$name): ?><option value="<?= $e($key) ?>"><?= $e($name) ?></option><?php endforeach; ?></select></label><?php endif; ?>
          <label class="dw-field"><span class="car-label">Physical verification / action date <span aria-hidden="true">*</span></span><input type="date" name="verified_date" min="<?= $e($transfer->transfer_date) ?>" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required></label>
          <label class="dw-field car-wide"><span class="car-label">Notes / delivery reference / condition <span aria-hidden="true">*</span></span><textarea name="notes" rows="3" maxlength="500" required></textarea><small><?= $type==='Response'?'Describe actual corrective action and attach supporting evidence. Do not send replacement stock against this record without separate inventory accounting.':'Describe quantity, condition, delivery reference and any missing, wrong, excess or damaged items as applicable.' ?></small></label>
          <label class="dw-field car-wide"><span class="car-label">Supporting evidence <span aria-hidden="true">*</span></span><input type="file" name="evidence" accept=".pdf,.jpg,.jpeg,.png" required><small>PDF, JPG or PNG, maximum 5 MiB. Attach a combined document if necessary; remove unrelated personal information.</small></label>
          <label class="car-check car-wide"><input type="checkbox" name="attested" value="1" required><span><?= $type==='Response'?'I confirm the corrective response and evidence are accurate.':'I independently verified the physical delivery and confirm that the quantity, condition and evidence are accurate.' ?></span></label>
          <div class="car-wide car-dialog-actions"><button type="submit" class="dw-button <?= $observation?'dw-button--secondary':'dw-button--primary' ?>"><?= $e($label) ?><?= $type==='Receipt'?' and credit inventory':' (no stock credit)' ?></button></div>
              </form>
            </div>
          </details>
        </article>
      <?php endforeach; ?>
      </div></section>
    <?php endif; ?>
    <section class="dw-panel"><header class="dw-panel__header"><div><h2>Evidence and decision history</h2><p>Recorded quantities on observations are not inventory credits.</p></div><span class="dw-status"><?= count($events) ?> events</span></header>
    <?php if (!$events): ?><div class="dw-panel__body"><p class="car-empty">No Stage 6.6 evidence exists for this transfer.</p></div><?php else: ?><div class="dw-table-wrap"><table class="dw-table yn-table car-table"><thead><tr><th>Event</th><th>Quantity</th><th>Verification date</th><th>Notes / reason</th><th>Evidence</th></tr></thead><tbody>
      <?php foreach ($events as $event): ?><tr><td><strong><?= $e($labels[$event->event_type]??$event->event_type) ?></strong><small class="car-muted">#<?= (int)$event->event_id ?> · Officer #<?= (int)$event->actor_user_id ?> · <?= $e($event->created_at) ?></small></td><td><?= $event->quantity===null?'—':(int)$event->quantity ?></td><td><?= $e($event->verified_date) ?></td><td><?= $e(ClubAssetReceiptRules::REASONS[$event->reason_code??'']??'') ?><small class="car-muted"><?= $e($event->notes) ?></small></td><td><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/clubassetreceipt/evidence/<?= $id ?>/<?= (int)$event->event_id ?>"><?= yn_icon('download') ?> Download</a></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?></section>
  <?php endif; ?>
</div>
<?php require __DIR__.'/../layouts/dashboard-end.view.php'; ?>
