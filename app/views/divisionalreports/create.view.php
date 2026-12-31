<?php
require_once __DIR__ . '/../partials/icons.view.php';
$e = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$title = 'Create New Report - YouthNexus';
$pageTitle = 'Create New Report';
$pageDescription = 'Configure a report for your division';
$currentRoute = 'divisionalreports';
$pageStyles = [ROOT . '/assets/css/divisional-workflows.css', ROOT . '/assets/css/divisional-reports.css'];
$pageScripts = [ROOT . '/assets/js/divisional-report-create.js?v=1'];

$selectedType = null;
$selectedCategory = '';
foreach ($catalog as $category => $types) {
    foreach ($types as $type) {
        if ($selectedType === null) {
            $selectedType = $type;
            $selectedCategory = $category;
        }
    }
}
require __DIR__ . '/../layouts/dashboard-start.view.php';
?>
<section class="dw-page dr-create" aria-label="Create divisional report">
  <?php if ($flash): ?><div class="dw-alert dw-alert--<?= $flash['type'] === 'success' ? 'success' : 'error' ?>" role="status"><?= yn_icon($flash['type'] === 'success' ? 'check' : 'info') ?><span><?= $e($flash['message']) ?></span></div><?php endif; ?>

  <div class="dr-report-back"><a class="dw-button dw-button--secondary db-view-button db-view-button--back" href="<?= ROOT ?>/divisionalreports">Back to Reports</a></div>
  <form class="dw-panel dr-create-card" action="<?= ROOT ?>/divisionalreports/generate" method="post" data-report-create-form>
    <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">

    <header class="dr-create-card__header">
      <div>
        <h2>Create New Report</h2>
        <p>Select a report and period. Preview, PDF and CSV use the same saved report.</p>
      </div>
      <a class="dr-create-card__close" href="<?= ROOT ?>/divisionalreports" aria-label="Close report configuration"><?= yn_icon('close') ?></a>
    </header>

    <div class="dr-create-card__body">
      <div class="dr-create-grid">
        <div class="dw-field">
          <label for="report-category">Report category</label>
          <select id="report-category" data-create-category required>
            <?php foreach (array_keys($catalog) as $category): ?>
              <option value="<?= $e($category) ?>"<?= $category === $selectedCategory ? ' selected' : '' ?>><?= $e($category) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="dw-field">
          <label for="report-type">Report type</label>
          <select id="report-type" name="report_type_id" data-create-type required>
            <?php foreach ($catalog as $category => $types): ?>
              <?php foreach ($types as $type): ?>
                <option value="<?= (int) $type->report_type_id ?>" data-category="<?= $e($category) ?>" data-description="<?= $e($type->description) ?>"<?= $selectedType && (int) $selectedType->report_type_id === (int) $type->report_type_id ? ' selected' : '' ?>><?= $e($type->type_name) ?></option>
              <?php endforeach; ?>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="dw-field dr-create-grid__full">
          <label for="report-scope">Aggregation scope</label>
          <input id="report-scope" type="text" value="Divisional summary (all records in <?= $e($division->division_name) ?>)" readonly>
          <small class="dr-field-note"><?= yn_icon('info') ?><span>Aggregates the selected report data within <?= $e($division->division_name) ?>. Other divisions are excluded.</span></small>
        </div>

        <div class="dw-field">
          <label for="report-start">From date</label>
          <input id="report-start" name="date_start" type="date" value="<?= date('Y-01-01') ?>" max="<?= date('Y-m-d') ?>" required>
        </div>

        <div class="dw-field">
          <label for="report-end">To date</label>
          <input id="report-end" name="date_end" type="date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required>
        </div>

        <div class="dr-period-status dr-create-grid__full" data-period-status role="status" aria-live="polite">
          <span data-period-valid-icon><?= yn_icon('check') ?></span><span data-period-invalid-icon hidden><?= yn_icon('info') ?></span><span>Valid reporting period</span>
        </div>
      </div>

      <input type="hidden" name="format" value="OnScreen">

      <div class="dr-report-description"><?= yn_icon('info') ?><span data-create-description><?= $selectedType ? $e($selectedType->description) : 'Select a report type.' ?></span></div>
    </div>

    <footer class="dr-create-card__footer">
      <button class="dw-button dw-button--primary db-confirm-action" type="submit" data-create-submit>Generate Report</button>
    </footer>
  </form>
</section>
<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
