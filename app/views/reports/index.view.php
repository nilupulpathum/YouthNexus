<?php
/**
 * Manage Reports — NYSC Administration
 * Main dashboard view using the shared dashboard layout.
 */

$title                   = $title   ?? 'Manage Reports — YouthNexus';
$pageTitle               = $pageTitle ?? 'National Reports Management';
$pageDescription         = $pageDescription ?? 'Create, filter, and aggregate reports across all youth clubs, divisions, and zones';
$currentRoute            = 'reports';
$pageStyles              = [ROOT . '/assets/css/managereports.css?v=20261217'];
$pageScripts             = [];

require __DIR__ . '/../layouts/dashboard-start.view.php';
?>

<div class="rpt-content">

    <?php if (!empty($flashSuccess)): ?>
        <div class="rpt-flash rpt-flash--success" role="alert">
            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
            <?= htmlspecialchars($flashSuccess) ?>
            <button class="rpt-flash__close" onclick="this.parentElement.remove()" aria-label="Dismiss">&times;</button>
        </div>
    <?php endif; ?>
    <?php if (!empty($flashError)): ?>
        <div class="rpt-flash rpt-flash--error" role="alert">
            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            <?= htmlspecialchars($flashError) ?>
            <button class="rpt-flash__close" onclick="this.parentElement.remove()" aria-label="Dismiss">&times;</button>
        </div>
    <?php endif; ?>

    <!-- ── Page action row ─────────────────────────────────────────── -->
    <div class="rpt-header-bar rpt-action-row db-action-row">
        <div class="rpt-header-actions">
            <a href="<?= ROOT ?>/reports/create" class="rpt-btn rpt-btn--primary db-primary-action" id="btn-create-report">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Create New Report
            </a>
        </div>
    </div>

    <!-- ── Toolbar: search + collapsible filters (attendance-style) ── -->
    <form method="get" action="<?= ROOT ?>/reports" id="filter-form">
        <?php $rptActiveFilters = ($selectedCategory !== '' ? 1 : 0) + ($selectedType !== '' ? 1 : 0); ?>

        <div class="rpt-toolbar">
            <div class="rpt-search-group">
                <div class="rpt-search-input-wrapper">
                    <input type="text" name="search" id="searchInput" class="rpt-search-input"
                           placeholder="Search reports..." aria-label="Search reports"
                           autocomplete="off" value="<?= htmlspecialchars($searchText) ?>">
                </div>
                <span class="rpt-search-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                </span>
            </div>
            <button type="button" class="rpt-filter-btn" id="rptFilterBtn"
                    aria-expanded="<?= $rptActiveFilters > 0 ? 'true' : 'false' ?>"
                    aria-controls="rptFilterPanel">
                Filters
                <span class="rpt-filter-count<?= $rptActiveFilters > 0 ? '' : ' hidden' ?>" id="rptFilterCount"><?= $rptActiveFilters ?></span>
            </button>
        </div>

        <div class="rpt-filter-panel<?= $rptActiveFilters > 0 ? ' open' : '' ?>" id="rptFilterPanel">
            <div class="rpt-filter-grid">
                <div class="rpt-filter-field">
                    <label for="categorySelect">CATEGORY</label>
                    <select name="category" id="categorySelect">
                        <option value="">All Reports</option>
                        <?php foreach ($catalog as $catName => $types): ?>
                            <option value="<?= htmlspecialchars($catName) ?>" <?= $selectedCategory === $catName ? 'selected' : '' ?>><?= htmlspecialchars($catName) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="rpt-filter-field">
                    <label for="typeSelect">REPORT TYPE</label>
                    <select name="type" id="typeSelect" <?= $selectedCategory === '' ? 'disabled' : '' ?>>
                        <option value="">All Types</option>
                        <?php foreach ($typeOptions as $typeName): ?>
                            <option value="<?= htmlspecialchars($typeName) ?>" <?= $selectedType === $typeName ? 'selected' : '' ?>><?= htmlspecialchars($typeName) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="rpt-filter-actions">
                <button type="submit" class="rpt-btn rpt-btn--primary" id="btn-filter">Apply Filters</button>
                <a href="<?= ROOT ?>/reports" class="rpt-btn rpt-btn--ghost">Reset</a>
            </div>
        </div>
    </form>

    <!-- ── Section heading ────────────────────────────────────── -->
    <div class="rpt-section-head">
        <h2 class="rpt-section-head__title">
            Recent Reports
            <?php if ($hasFilter): ?>
                <span class="rpt-count-note">(<?= count($reports) ?> found)</span>
            <?php endif; ?>
        </h2>
        <?php if ($hasFilter): ?>
            <a class="rpt-clear-link" href="<?= ROOT ?>/reports">Clear filters</a>
        <?php endif; ?>
    </div>

    <!-- ── Report cards ──────────────────────────────────────── -->
    <?php if (count($reports) === 0): ?>
        <div class="rpt-empty-box">
            <span class="rpt-empty-icon">
                <svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="1.4"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
            </span>
            <p>No reports found for the selected filters.</p>
            <p class="rpt-empty-hint">Try another category, report type, or keyword.</p>
        </div>
    <?php else: ?>
        <div class="rpt-cards" id="reports-grid">
            <?php foreach ($reports as $r):
                $cat        = htmlspecialchars($r->category ?? '');
                $scope      = ucfirst(strtolower($r->scope_level ?? 'National'));
                $scopeClass = htmlspecialchars(strtolower($r->scope_level ?? 'national'));
                $fmt        = htmlspecialchars($r->format ?? 'PDF');
                $fmtClass   = htmlspecialchars(strtolower($r->format ?? 'pdf'));
                $date       = !empty($r->generated_at) ? date('M j, Y', strtotime($r->generated_at)) : '-';
                $by         = trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? ''));
                if (empty($by)) $by = 'N. Fernando';
            ?>
                <div class="rpt-card">
                    <div>
                        <div class="rpt-card__header">
                            <div class="rpt-card__badges">
                                <?php if ($scopeClass === 'national'): ?>
                                    <span class="rpt-badge rpt-badge--national">
                                        <svg width="11" height="11" viewBox="0 0 24 24" fill="currentColor"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
                                        National
                                    </span>
                                <?php else: ?>
                                    <span class="rpt-badge rpt-badge--<?= $scopeClass ?>"><?= $scope ?></span>
                                <?php endif; ?>
                            </div>
                            <span class="rpt-badge rpt-badge--<?= $fmtClass ?>"><?= $fmt ?></span>
                        </div>

                        <div class="rpt-card__body">
                            <h3 class="rpt-card__title"><?= htmlspecialchars($r->type_name ?? '') ?></h3>
                            <?php if ($cat !== ''): ?>
                                <span class="rpt-card__chip"><?= $cat ?></span>
                            <?php endif; ?>

                            <div class="rpt-card__meta">
                                <div class="rpt-meta-item">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                                    <span>Generated <?= $date ?></span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="rpt-card__footer">
                        <span class="rpt-card__author">By <?= htmlspecialchars($by) ?></span>
                        <a class="db-view-button"
                           href="<?= ROOT ?>/reports/preview/<?= (int)($r->report_id ?? 0) ?>"
                           id="view-report-<?= (int)($r->report_id ?? 0) ?>">
                            View Details
                        </a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

</div><!-- /.rpt-content -->

<script>
    // Filter panel toggle (attendance-style)
    (function () {
        var filterBtn   = document.getElementById('rptFilterBtn');
        var filterPanel = document.getElementById('rptFilterPanel');
        if (filterBtn && filterPanel) {
            filterBtn.addEventListener('click', function () {
                var open = filterPanel.classList.toggle('open');
                filterBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
        }
    })();
</script>

<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
