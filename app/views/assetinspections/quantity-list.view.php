<?php
$e=static fn($v)=>htmlspecialchars((string)($v??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$title='Asset Inspections - YouthNexus'; $pageTitle='Asset Inspections';
$pageDescription='Verify catalogue inventory and replenish physical shortages.'; $currentRoute='assetinspections';
$pageStyles=[ROOT.'/assets/css/divisional-workflows.css',ROOT.'/assets/css/divisional-tabs.css',ROOT.'/assets/css/divisional-asset-receipts.css',ROOT.'/assets/css/quantity-inspections.css?v=2'];
$pageScripts=[ROOT.'/assets/js/divisional-workflows.js',ROOT.'/assets/js/divisional-pagination.js',ROOT.'/assets/js/divisional-tabs.js',ROOT.'/assets/js/quantity-inspections.js?v=2'];
$coordinator=$role==='DivisionalCoordinator';
$groups=['draft'=>['Drafts','Draft'],'pending'=>['Awaiting Distribution','AwaitingDistribution'],'partial'=>['Partially Distributed','PartiallyDistributed'],'completed'=>['Completed','Completed'],'cancelled'=>['Cancelled','Cancelled']];
if(!$coordinator) unset($groups['draft']);
$rowsByTab=[];foreach($groups as $key=>[$label,$status]) $rowsByTab[$key]=array_values(array_filter($inspections,static fn($q)=>$q->status===$status));
$default=$coordinator?'draft':'pending';
$cards=[
 ['label'=>'Total Inspections','value'=>count($inspections),'badge'=>'All Records','subtitle'=>'Quantity inspection records','tone'=>'blue'],
 ['label'=>$coordinator?'Draft Inspections':'Awaiting Distribution','value'=>count($rowsByTab[$default]),'badge'=>$coordinator?'In Progress':'Needs Review','subtitle'=>$coordinator?'Awaiting physical verification':'Reports ready for replenishment','tone'=>'amber','target'=>$default],
 ['label'=>$coordinator?'Awaiting Distribution':'Partially Distributed','value'=>count($rowsByTab[$coordinator?'pending':'partial']),'badge'=>'Pending','subtitle'=>$coordinator?'Reports awaiting first distribution':'Outstanding replacement quantities','tone'=>'amber','target'=>$coordinator?'pending':'partial'],
 ['label'=>'Completed','value'=>count($rowsByTab['completed']),'badge'=>'Verified','subtitle'=>'No outstanding shortages','tone'=>'green','target'=>'completed']
];
require __DIR__.'/../layouts/dashboard-start.view.php';
?>
<section class="dw-page asset-receipts-page qi-page" aria-label="Asset inspections">
  <?php if($flash): ?><div role="status" class="dw-alert dw-alert--<?= $flash['type']==='success'?'success':'error' ?>"><?= yn_icon($flash['type']==='success'?'check':'info') ?><span><?= $e($flash['message']) ?></span></div><?php endif; ?>
  <div class="dw-top-actions qi-actions">
    <a class="dw-button dw-button--secondary" href="<?= ROOT ?>/assetinspections/history">Historical Inspections</a>
    <?php if($coordinator): ?><button type="button" class="dw-button dw-button--primary db-primary-action" data-modal-open="qi-create-modal" <?= !$clubs?'disabled':'' ?>><?= yn_icon('plus') ?> Create Inspection</button><?php else: ?><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/divisionalassets/history">Movement History</a><?php endif; ?>
  </div>
  <div class="dw-summary-grid" aria-label="Inspection summary"><?php foreach($cards as $card) require __DIR__.'/../partials/divisional/summary-card.view.php'; ?></div>
  <?php if($coordinator&&!$clubs): ?><div class="dw-alert dw-alert--warning"><?= yn_icon('info') ?><span>No eligible clubs without an open inspection.</span></div><?php endif; ?>
  <div class="dw-toolbar"><div class="dw-toolbar__search dw-search dw-search--plain"><label class="visually-hidden" for="qi-search">Search inspections</label><input type="search" id="qi-search" data-qi-search placeholder="Search by reference, club or inspection date"></div></div>
  <div class="dv-tabs-container" data-tab-container data-default-tab="<?= $default ?>">
    <div class="dv-tablist" role="tablist" aria-label="Inspection sections">
      <?php foreach($groups as $key=>[$label,$status]): ?><button class="dv-tab" type="button" role="tab" id="tab-<?= $key ?>" data-tab="<?= $key ?>" aria-controls="panel-<?= $key ?>" aria-selected="<?= $key===$default?'true':'false' ?>" tabindex="<?= $key===$default?'0':'-1' ?>"><span><?= $e($label) ?></span><span class="dv-tab__badge" data-tab-count="<?= $key ?>" <?= $key==='pending'?'data-tab-attention':'' ?>><?= count($rowsByTab[$key]) ?></span></button><?php endforeach; ?>
    </div>
    <?php foreach($groups as $key=>[$label,$status]): $rows=$rowsByTab[$key]; ?>
    <div class="dv-tabpanel" role="tabpanel" id="panel-<?= $key ?>" aria-labelledby="tab-<?= $key ?>" data-tab="<?= $key ?>">
      <div class="dv-tab-search-hint" data-tab-hint hidden></div>
      <section class="dw-panel"><header class="dw-panel__header"><div><h2><?= $e($label) ?></h2><p><?= $key==='draft'?'Continue physical inventory verification.':($key==='pending'||$key==='partial'?'Review reported shortages and replacement progress.':'View the inspection record and its history.') ?></p></div><span class="dw-count" data-qi-count-label><?= count($rows) ?> records</span></header>
        <div class="dw-table-wrap" <?= !$rows?'hidden':'' ?> data-qi-list-table><table class="dw-table yn-table"><thead><tr><th>Reference</th><th>Club</th><th>Inspection Date</th><th>Assets</th><th>Status</th><th>Action</th></tr></thead><tbody id="qi-list-<?= $key ?>">
          <?php foreach($rows as $q): ?><tr data-filter-match="true" data-qi-search-row="<?= $e('QI-'.$q->inspection_id.' '.$q->club_name.' '.$q->inspection_date) ?>"><td class="dw-table__reference">QI-<?= (int)$q->inspection_id ?></td><td><?= $e($q->club_name) ?></td><td><?= $e(date('d M Y',strtotime($q->inspection_date))) ?></td><td><?= (int)$q->item_count ?></td><td><span class="dw-status qi-status--<?= $e(strtolower($q->status)) ?>"><?= $e(QuantityInspectionRules::label($q->status)) ?></span></td><td><a class="dw-button <?= in_array($key,['draft','pending','partial'],true)?'dw-button--primary':'dw-button--secondary' ?>" href="<?= ROOT ?>/assetinspections/detail/<?= (int)$q->inspection_id ?>"><?= $key==='draft'?'Continue':(!$coordinator&&in_array($key,['pending','partial'],true)?'Review':'View Details') ?></a></td></tr><?php endforeach; ?>
        </tbody></table></div><nav class="yn-pagination" data-yn-pagination data-yn-page-target="qi-list-<?= $key ?>" data-yn-page-size="10" aria-label="<?= $e($label) ?> pages"></nav>
        <div class="dw-empty-state is-visible" data-qi-empty <?= $rows?'hidden':'' ?>><span class="dw-empty-state__icon"><?= yn_icon('info') ?></span><strong>No inspections to display</strong><p>No records match this section and search.</p></div>
      </section>
    </div><?php endforeach; ?>
  </div>
</section>
<?php if($coordinator): ?>
<div class="dw-modal" id="qi-create-modal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="qi-create-title" hidden><div class="dw-modal__backdrop" data-modal-close></div><form class="dw-modal__dialog" method="post" action="<?= ROOT ?>/assetinspections/quantitycreate">
  <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>"><header class="dw-modal__header"><h2 id="qi-create-title">Create Inspection</h2><button class="dw-modal__close" type="button" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button></header>
  <div class="dw-modal__body"><div class="dw-field dw-field--span-2"><label for="qi-club">Club</label><select id="qi-club" name="club_id" required><option value="">Select a club</option><?php foreach($clubs as $c): ?><option value="<?= (int)$c->club_id ?>"><?= $e($c->club_name.' ('.$c->club_code.')') ?></option><?php endforeach; ?></select></div><div class="dw-field dw-field--span-2"><label for="qi-date">Inspection Date</label><input id="qi-date" type="date" name="inspection_date" required max="<?= $e(date('Y-m-d')) ?>" value="<?= $e(date('Y-m-d')) ?>"></div><div class="dw-alert dw-alert--warning dw-field--span-2"><?= yn_icon('info') ?><span>Recorded catalogue quantities will be loaded automatically.</span></div></div>
  <footer class="dw-modal__footer"><button class="dw-button dw-button--secondary" type="button" data-modal-close>Cancel</button><button class="dw-button dw-button--primary" type="submit">Create Inspection</button></footer>
</form></div><?php endif; ?>
<?php require __DIR__.'/../layouts/dashboard-end.view.php'; ?>
