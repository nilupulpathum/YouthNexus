<?php
$e=static fn($v)=>htmlspecialchars((string)($v??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$title='Historical Asset Inspections - YouthNexus';$pageTitle='Historical Asset Inspections';$pageDescription='Read-only archive of the retired inspection workflow.';$currentRoute='assetinspections/history';
$pageStyles=[ROOT.'/assets/css/divisional-workflows.css',ROOT.'/assets/css/quantity-inspections.css'];$pageScripts=[ROOT.'/assets/js/divisional-pagination.js'];
require __DIR__.'/../layouts/dashboard-start.view.php';
?>
<div class="dw-page qi-page">
  <?php if(str_starts_with($role,'Divisional')): ?><div class="qi-actions"><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/assetinspections">Back to Asset Inspections</a></div><?php endif; ?>
  <section class="dw-panel"><header class="dw-panel__header"><div><h2>Archived records</h2><p>Original statuses are preserved. Unfinished historical records are not automatically approved, resolved or distributed. No further actions are available.</p></div></header>
  <?php if(!$inspections): ?><div class="dw-panel__body"><p>No historical records available to your account.</p></div><?php else: ?><div class="dw-table-wrap"><table class="dw-table yn-table"><thead><tr><th>Reference</th><th>Club</th><th>Inspection date</th><th>Historical status</th><th>Action</th></tr></thead><tbody id="qi-legacy-body">
    <?php foreach($inspections as $r): ?><tr><td><?= $e($r->inspection_reference) ?></td><td><?= $e($r->club_name) ?></td><td><?= $e($r->inspection_date) ?></td><td><?= $e($r->status??'Escalated') ?></td><td><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/assetinspections/report/<?= (int)$r->inspection_id ?>">View archived report</a></td></tr><?php endforeach; ?>
  </tbody></table></div><nav class="yn-pagination" data-yn-pagination data-yn-page-target="qi-legacy-body" data-yn-page-size="10"></nav><?php endif; ?>
  </section>
</div>
<?php require __DIR__.'/../layouts/dashboard-end.view.php'; ?>
