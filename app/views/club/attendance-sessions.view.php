<?php
/**
 * Club Attendance Sessions — secretary-only session list.
 * Every club event with recorded counts; links to per-session detail,
 * CSV export and the marking page. Marking flow untouched.
 */
$e = static function ($value) {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
};

require __DIR__ . '/../partials/icons.view.php';

$sessions = $sessions ?? [];
$summary  = $summary ?? ['sessions' => 0, 'recorded' => 0, 'rate' => '—'];

$title = 'Attendance Sessions - YouthNexus';
$pageTitle = 'Attendance Sessions';
$pageDescription = 'Per-session attendance record';
$currentRoute = 'club/attendanceSessions';
$pageStyles = [ROOT . '/assets/css/divisional-workflows.css'];
$pageScripts = [
    ROOT . '/assets/js/divisional-workflows.js',
    ROOT . '/assets/js/divisional-pagination.js',
    ROOT . '/assets/js/club.js',
];

$summaryCards = [
    ['value' => (string) ($summary['sessions'] ?? 0), 'label' => 'Sessions', 'badge' => 'All Events', 'subtitle' => 'Club sessions on record', 'tone' => 'blue'],
    ['value' => (string) ($summary['recorded'] ?? 0), 'label' => 'Records', 'badge' => 'Marked', 'subtitle' => 'Attendance entries saved', 'tone' => 'green'],
    ['value' => (string) ($summary['rate'] ?? '—'), 'label' => 'Present Rate', 'badge' => 'Overall', 'subtitle' => 'Present across recorded entries', 'tone' => 'amber'],
];

require __DIR__ . '/../layouts/dashboard-start.view.php';
?>

<section class="dw-page" aria-labelledby="club-sessions-heading">
    <h1 id="club-sessions-heading" class="visually-hidden">Attendance sessions</h1>

    <div class="dw-alert dw-alert--success" id="club-toast" role="status" hidden></div>
    <?php if (!empty($flash)): ?>
        <div class="dw-alert dw-alert--<?= ($flash['type'] ?? '') === 'success' ? 'success' : 'error' ?>" role="status">
            <?= yn_icon(($flash['type'] ?? '') === 'success' ? 'check' : 'info') ?><span><?= $e($flash['message'] ?? '') ?></span>
        </div>
    <?php endif; ?>

    <div class="dw-top-actions">
        <a class="dw-button dw-button--secondary" href="<?= ROOT ?>/club/attendance"><?= yn_icon('upload') ?> Mark Attendance</a>
    </div>

    <div class="dw-summary-grid dw-summary-grid--three" aria-label="Session summary">
        <?php foreach ($summaryCards as $card): ?>
            <?php require __DIR__ . '/../partials/divisional/summary-card.view.php'; ?>
        <?php endforeach; ?>
    </div>

    <div class="dw-toolbar" aria-label="Session tools">
        <div class="dw-toolbar__search dw-search dw-search--plain">
            <label class="visually-hidden" for="club-sessions-search">Search sessions</label>
            <input id="club-sessions-search" type="search" placeholder="Search session title or date..." autocomplete="off">
        </div>
        <button class="dw-button dw-button--secondary" type="button" data-filter-toggle aria-controls="club-sessions-filters" aria-expanded="false">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
            Filters
        </button>
    </div>

    <section class="dw-filter-panel" id="club-sessions-filters" hidden>
        <h2 class="dw-filter-panel__heading">Filter Sessions</h2>
        <div class="dw-filter-grid">
            <div class="dw-field">
                <label for="club-sessions-status">Filter by status</label>
                <select id="club-sessions-status">
                    <option value="">All statuses</option>
                    <option value="approved">Approved</option>
                    <option value="completed">Completed</option>
                    <option value="pendingapproval">Pending approval</option>
                    <option value="rejected">Rejected</option>
                </select>
            </div>
        </div>
        <div class="dw-filter-actions">
            <button class="dw-button dw-button--secondary" type="button" data-sessions-reset>Reset all</button>
            <button class="dw-button dw-button--primary" type="button" data-sessions-apply>Apply filters</button>
        </div>
    </section>

    <section class="dw-panel" aria-labelledby="club-sessions-list-heading">
        <header class="dw-panel__header">
            <div>
                <h2 id="club-sessions-list-heading">Sessions</h2>
                <p>Every club event with its recorded attendance</p>
            </div>
            <span class="dw-count" data-sessions-count><?= count($sessions) ?> <?= count($sessions) === 1 ? 'session' : 'sessions' ?></span>
        </header>
        <div class="dw-table-wrap">
            <table class="dw-table">
                <thead>
                    <tr>
                        <th>Session</th>
                        <th>Date</th>
                        <th>Status</th>
                        <th>Present</th>
                        <th>Absent</th>
                        <th>Present Rate</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody id="club-sessions-body">
                    <?php foreach ($sessions as $s): ?>
                        <tr data-filter-match="true"
                            data-search="<?= $e(strtolower(($s['title'] ?? '') . ' ' . ($s['date'] ?? '') . ' ' . ($s['status'] ?? ''))) ?>"
                            data-status="<?= $e(strtolower((string) ($s['status'] ?? ''))) ?>">
                            <td><strong><?= $e($s['title'] ?? '') ?></strong></td>
                            <td><?= $e($s['date'] ?? '—') ?></td>
                            <td><?php $status = $s['status'] ?? ''; require __DIR__ . '/../partials/divisional/status-pill.view.php'; ?></td>
                            <td><?= (int) ($s['present'] ?? 0) ?></td>
                            <td><?= (int) ($s['absent'] ?? 0) ?></td>
                            <td><?= $e($s['rate'] ?? '—') ?></td>
                            <td>
                                <div class="dw-row-actions">
                                    <a class="dw-button dw-button--ghost" href="<?= ROOT ?>/club/attendanceSession/<?= (int) ($s['id'] ?? 0) ?>">View</a>
                                    <a class="dw-button dw-button--ghost" href="<?= ROOT ?>/club/exportAttendanceSession/<?= (int) ($s['id'] ?? 0) ?>"><?= yn_icon('download') ?> CSV</a>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <nav class="yn-pagination" data-yn-pagination data-yn-page-target="club-sessions-body" data-yn-page-size="10"></nav>
        <?php
        $emptyTitle = 'No sessions yet';
        $emptyMessage = 'Club events will appear here once they are created.';
        $emptyVisible = count($sessions) === 0;
        require __DIR__ . '/../partials/divisional/empty-state.view.php';
        ?>
    </section>
</section>

<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
