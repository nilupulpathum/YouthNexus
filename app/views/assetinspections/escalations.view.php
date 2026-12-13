<?php
$e = static fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$title = 'Asset Escalations - YouthNexus';
$pageTitle = 'Asset Escalations';
$pageDescription = 'Review open asset inspection escalations in your zone.';
$currentRoute = 'assetinspections';
$pageStyles = [ROOT . '/assets/css/divisional-workflows.css', ROOT . '/assets/css/asset-inspections.css'];
$pageScripts = [];
require __DIR__ . '/../layouts/dashboard-start.view.php';
?>
<div class="dw-page asset-inspections">
<?php if (!empty($flash)): ?><div class="dw-alert dw-alert--<?= ($flash['type'] ?? '') === 'success' ? 'success' : 'error' ?>" role="status"><?= $e($flash['message'] ?? '') ?></div><?php endif; ?>
<section class="dw-panel dw-panel--inspection"><header class="dw-panel__header"><div><h2>Open escalations</h2><p>Only inspections currently escalated in your assigned zone are accessible here. The divisional coordinator records final closure.</p></div></header><div class="dw-panel__body">
<?php if (!$inspections): ?><p>No open escalations in your zone.</p><?php else: ?>
<div class="dw-table-wrap inspection-list-wrap" role="region" aria-label="Open escalations" tabindex="0"><table class="dw-table"><thead><tr><th>Reference</th><th>Club / division</th><th>Inspection date</th><th>Review</th><th>Action</th></tr></thead><tbody>
<?php foreach ($inspections as $i): ?><tr><td><?= $e($i->inspection_reference) ?></td><td><?= $e($i->club_name) ?><br><?= $e($i->division_name) ?></td><td><?= $e($i->inspection_date) ?></td><td><?= $i->latest_action === 'ZonalEscalationReviewed' ? 'Review recorded' : 'Awaiting review' ?></td><td><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/assetinspections/show/<?= (int)$i->inspection_id ?>">Open inspection</a></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
</div></section></div>
<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
