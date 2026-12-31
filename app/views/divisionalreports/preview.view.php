<?php
require_once __DIR__ . '/../partials/icons.view.php';
$e = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$title = 'Report Preview - YouthNexus';
$pageTitle = 'Report Preview';
$pageDescription = $report->type_name;
$currentRoute = 'divisionalreports';
$pageStyles = [ROOT . '/assets/css/divisional-workflows.css', ROOT . '/assets/css/divisional-reports.css'];
require_once __DIR__ . '/../../core/DivisionalAssetReportPresentation.php';
require_once __DIR__ . '/../../core/DivisionalReportSnapshot.php';
$organiserSummary = DivisionalReportSnapshot::organiserSummary($report->type_name, $reportData);
$isAssetMovement = ($reportData['asset_reporting_version'] ?? null) === 1;
if ($isAssetMovement) $reportData = DivisionalAssetReportPresentation::compact($reportData);
if ($isAssetMovement) $pageStyles[] = ROOT . '/assets/css/divisional-asset-report.css?v=stage68bcompact';
$pageScripts = [ROOT . '/assets/js/divisional-workflows.js', ROOT . '/assets/js/divisional-reports.js'];
require __DIR__ . '/../layouts/dashboard-start.view.php';
?>
<section class="dw-page dr-preview<?= $isAssetMovement ? ' dr-asset-report' : '' ?>" aria-label="Report preview">
  <div class="dr-report-back"><a class="dw-button dw-button--secondary db-view-button db-view-button--back" href="<?= ROOT ?>/divisionalreports">Back to Reports</a></div>
  <article class="dw-panel dr-document">
    <header class="dr-document__header">
      <div>
        <div class="dr-document__badges"><span class="dr-format-pill dr-format-pill--onscreen">Snapshot</span><span class="<?= $report->status === 'Archived' ? 'dr-archive-pill' : 'dr-active-pill' ?>"><?= $report->status === 'Archived' ? 'Archived report' : 'Active report' ?></span></div>
        <h2>Report Preview: <?= $e($report->type_name) ?></h2>
        <div class="dr-document__meta"><span>Scope: <strong>Divisional</strong></span><span>Range: <strong><?= $e(date('d M Y', strtotime($report->date_range_start))) ?> - <?= $e(date('d M Y', strtotime($report->date_range_end))) ?></strong></span><span>Category: <strong><?= $e($report->category) ?></strong></span></div>
      </div>
      <div class="dr-document__reference"><strong>RPT-<?= str_pad((string) $report->report_id, 4, '0', STR_PAD_LEFT) ?></strong><span>Generated <?= $e(date('d M Y, H:i', strtotime($report->generated_at))) ?></span></div>
    </header>

    <div class="dr-document__body">
      <div class="dr-kpi-grid" aria-label="Report summary"><?php foreach ($reportData['kpis'] as $kpi): ?><div class="dr-kpi"><span><?= $e($kpi['label']) ?></span><strong><?= $e($kpi['value']) ?></strong></div><?php endforeach; ?></div>

      <?php if (!empty($reportData['basis'])): ?><div class="dr-verification-note"><?= yn_icon('info') ?><p><strong>Reporting basis:</strong> <?= $e($reportData['basis']) ?></p></div><?php elseif (in_array($report->type_name, ['Financial Summary', 'fund allocation report'], true)): ?><div class="dr-verification-note"><?= yn_icon('info') ?><p><strong>Historical reporting format:</strong> This saved report uses earlier accounting definitions. Generate a new report for reversal-aware totals.</p></div><?php elseif ($report->type_name === 'Asset Transfer Report'): ?><div class="dr-verification-note"><?= yn_icon('info') ?><p><strong>Historical reporting format:</strong> Generate a new report for evidence-based receipt and cancellation totals.</p></div><?php endif; ?>
      <?php if ($organiserSummary !== null): ?>
      <section class="dr-results" aria-labelledby="organiser-summary">
        <div class="dr-results__heading">
          <div><h3 id="organiser-summary">Aggregate by organiser</h3><p>Club and divisional organisers in this report snapshot</p></div>
          <div class="dr-summary-actions">
            <a class="dw-button dw-button--secondary" href="<?= ROOT ?>/divisionalreports/export/<?= (int) $report->report_id ?>?view=summary"><?= yn_icon('download') ?> Summary CSV</a>
            <a class="dw-button dw-button--secondary" href="<?= ROOT ?>/divisionalreports/pdf/<?= (int) $report->report_id ?>?view=summary"><?= yn_icon('download') ?> Summary PDF</a>
          </div>
        </div>
        <?php if ($organiserSummary['rows']): ?>
        <div class="dw-table-wrap dr-readable-table" tabindex="0" role="region" aria-label="Aggregate by organiser">
          <table class="dw-table yn-table"><thead><tr><?php foreach ($organiserSummary['columns'] as $label): ?><th><?= $e($label) ?></th><?php endforeach; ?></tr></thead><tbody><?php foreach ($organiserSummary['rows'] as $row): ?><tr><?php foreach (array_keys($organiserSummary['columns']) as $key): ?><td><?= $e($row[$key] ?? '-') ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table>
        </div>
        <?php else: ?><p>No matching organisers in this reporting period.</p><?php endif; ?>
      </section>
      <?php endif; ?>
      <?php if ($isAssetMovement): ?>
      <section class="dr-results" aria-labelledby="asset-transfer-details">
        <div class="dr-results__heading"><div><h3 id="asset-transfer-details">Transfer details</h3></div><span class="dw-count"><?= count($reportData['rows']) ?> <?= count($reportData['rows']) === 1 ? 'transfer' : 'transfers' ?></span></div>
        <?php if ($reportData['rows']): ?>
          <div class="dw-table-wrap dr-asset-details" tabindex="0" role="region" aria-label="Transfer details (scroll horizontally if needed)">
            <table class="dw-table yn-table"><thead><tr><?php foreach ($reportData['columns'] as $label): ?><th><?= $e($label) ?></th><?php endforeach; ?></tr></thead>
            <tbody><?php foreach ($reportData['rows'] as $row): ?><tr><?php foreach (array_keys($reportData['columns']) as $key): ?><td><?= $e($row[$key] ?? '-') ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table>
          </div>
        <?php else: ?><div class="dw-empty-state is-visible"><span class="dw-empty-state__icon"><?= yn_icon('file') ?></span><strong>No matching transfers in this period.</strong></div><?php endif; ?>
      </section>
      <?php else: ?>
      <section class="dr-results" aria-labelledby="report-details-title">
        <div class="dr-results__heading"><div><h3 id="report-details-title">Report details</h3><p>Records included in this report snapshot</p></div><span class="dw-count"><?= ($detailCount = $reportData['detail_count'] ?? (count($reportData['rows']) - (!empty($reportData['basis']) && $reportData['rows'] ? 1 : 0))) ?> <?= $detailCount === 1 ? 'record' : 'records'  ?></span></div>
        <div class="dw-table-wrap dr-readable-table" tabindex="0" role="region" aria-label="Report details"><table class="dw-table yn-table"><thead><tr><?php foreach ($reportData['columns'] as $label): ?><th><?= $e($label) ?></th><?php endforeach; ?></tr></thead><tbody><?php foreach ($reportData['rows'] as $row): ?><tr><?php foreach (array_keys($reportData['columns']) as $key): ?><td><?= $e($row[$key] ?? '-') ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div>
        <?php if (!$reportData['rows']): ?><div class="dw-empty-state is-visible"><span class="dw-empty-state__icon"><?= yn_icon('file') ?></span><strong>No records found</strong><p>No matching records were recorded during this reporting period.</p></div><?php endif; ?>
      </section>

      <?php endif; ?>

      <div class="dr-verification-note"><?= yn_icon('info') ?><p><?php if (!empty($reportData['rebuilt'])): ?><strong>Rebuilt report:</strong> Current records were used; the original saved snapshot was unavailable.<?php else: ?><strong>Report snapshot:</strong> The values shown here were recorded when this report was generated for <?= $e($division->division_name) ?>.<?php endif; ?></p></div>
      <?php if ($report->status === 'Archived'): ?><div class="dr-archive-note"><?= yn_icon('info') ?><p><strong>Archived report:</strong> Archived <?= $e($report->archived_at ? date('d M Y, H:i', strtotime($report->archived_at)) : 'previously') ?><?= trim((string) ($report->archived_by_name ?? '')) !== '' ? ' by ' . $e(trim((string) $report->archived_by_name)) : '' ?>. This historical snapshot remains available for review and download. Restore it to return it to Recent Reports.</p></div><?php endif; ?>
    </div>

    <footer class="dr-document__footer">
      <div class="dr-document__footer-left">
        <?php if ($report->status === 'Archived'): ?>
          <form method="post" action="<?= ROOT ?>/divisionalreports/restore/<?= (int) $report->report_id ?>" onsubmit="return confirm('Restore this report to the active report list?');"><input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>"><button class="dw-button dw-button--primary db-confirm-action" type="submit">Restore Report</button></form>
        <?php else: ?>
          <form method="post" action="<?= ROOT ?>/divisionalreports/archive/<?= (int) $report->report_id ?>" onsubmit="return confirm('Archive this report? It will remain available under the Archived filter.');"><input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>"><button class="dw-button dw-button--danger" type="submit">Archive Report</button></form>
        <?php endif; ?>
      </div>
      <div class="dr-document__footer-right"><a class="dw-button dw-button--secondary" href="<?= ROOT ?>/divisionalreports/export/<?= (int) $report->report_id ?>"><?= yn_icon('download') ?> Download CSV</a><a class="dw-button dw-button--primary" href="<?= ROOT ?>/divisionalreports/pdf/<?= (int) $report->report_id ?>"><?= yn_icon('download') ?> Download PDF</a></div>
    </footer>
  </article>
</section>
<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
