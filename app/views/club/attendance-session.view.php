<?php
/**
 * Club Attendance Session — secretary-only per-session detail.
 * Roster with recorded status plus CSV export; marking stays on
 * the attendance page.
 */
$e = static function ($value) {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
};

require __DIR__ . '/../partials/icons.view.php';

$session = $session ?? ['id' => 0, 'title' => '', 'date' => '—', 'status' => '', 'present' => 0, 'absent' => 0, 'unmarked' => 0, 'recorded' => 0, 'rate' => '—'];
$roster  = $roster ?? [];

$title = 'Attendance Session - YouthNexus';
$pageTitle = $session['title'] ?? 'Attendance Session';
$pageDescription = 'Per-member record for one club session';
$currentRoute = 'club/attendanceSession';
$pageStyles = [ROOT . '/assets/css/divisional-workflows.css'];
$pageScripts = [
    ROOT . '/assets/js/divisional-workflows.js',
    ROOT . '/assets/js/divisional-pagination.js',
    ROOT . '/assets/js/club.js',
];

$summaryCards = [
    ['value' => (string) ($session['present'] ?? 0), 'label' => 'Present', 'badge' => 'Attended', 'subtitle' => 'Members marked present', 'tone' => 'green'],
    ['value' => (string) ($session['absent'] ?? 0), 'label' => 'Absent', 'badge' => 'Not Attended', 'subtitle' => 'Members marked absent', 'tone' => 'amber'],
    ['value' => (string) ($session['unmarked'] ?? 0), 'label' => 'Unmarked', 'badge' => 'Pending', 'subtitle' => 'Roster members without an entry', 'tone' => 'blue'],
    ['value' => (string) ($session['rate'] ?? '—'), 'label' => 'Present Rate', 'badge' => (string) ($session['recorded'] ?? 0) . ' recorded', 'subtitle' => 'Present across recorded entries', 'tone' => 'blue'],
];

require __DIR__ . '/../layouts/dashboard-start.view.php';
?>

<section class="dw-page" aria-labelledby="club-session-heading">
    <h1 id="club-session-heading" class="visually-hidden">Attendance session</h1>

    <div class="dw-alert dw-alert--success" id="club-toast" role="status" hidden></div>
    <?php if (!empty($flash)): ?>
        <div class="dw-alert dw-alert--<?= ($flash['type'] ?? '') === 'success' ? 'success' : 'error' ?>" role="status">
            <?= yn_icon(($flash['type'] ?? '') === 'success' ? 'check' : 'info') ?><span><?= $e($flash['message'] ?? '') ?></span>
        </div>
    <?php endif; ?>

    <div class="dw-top-actions">
        <a class="dw-button dw-button--secondary" href="<?= ROOT ?>/club/attendanceSessions">All Sessions</a>
        <a class="dw-button dw-button--secondary" href="<?= ROOT ?>/club/exportAttendanceSession/<?= (int) ($session['id'] ?? 0) ?>"><?= yn_icon('download') ?> Export CSV</a>
        <a class="dw-button dw-button--primary" href="<?= ROOT ?>/club/attendance"><?= yn_icon('upload') ?> Mark Attendance</a>
    </div>

    <div class="dw-summary-grid" aria-label="Session summary">
        <?php foreach ($summaryCards as $card): ?>
            <?php require __DIR__ . '/../partials/divisional/summary-card.view.php'; ?>
        <?php endforeach; ?>
    </div>

    <div class="dw-toolbar" aria-label="Session roster tools">
        <div class="dw-toolbar__search dw-search dw-search--plain">
            <label class="visually-hidden" for="club-session-search">Search roster</label>
            <input id="club-session-search" type="search" placeholder="Search member or remark..." autocomplete="off">
        </div>
        <button class="dw-button dw-button--secondary" type="button" data-filter-toggle aria-controls="club-session-filters" aria-expanded="false">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
            Filters
        </button>
    </div>

    <section class="dw-filter-panel" id="club-session-filters" hidden>
        <h2 class="dw-filter-panel__heading">Filter Session Roster</h2>
        <div class="dw-filter-grid">
            <div class="dw-field">
                <label for="club-session-status">Filter by status</label>
                <select id="club-session-status">
                    <option value="">All statuses</option>
                    <option value="present">Present</option>
                    <option value="absent">Absent</option>
                    <option value="unmarked">Unmarked</option>
                </select>
            </div>
        </div>
        <div class="dw-filter-actions">
            <button class="dw-button dw-button--secondary" type="button" data-session-reset>Reset all</button>
            <button class="dw-button dw-button--primary" type="button" data-session-apply>Apply filters</button>
        </div>
    </section>

    <section class="dw-panel" aria-labelledby="club-session-detail-heading">
        <header class="dw-panel__header">
            <div>
                <h2 id="club-session-detail-heading"><?= $e($session['title'] ?? '') ?></h2>
                <p><?= $e($session['date'] ?? '—') ?></p>
            </div>
            <div class="dw-row-actions">
                <span class="dw-count" data-session-roster-count><?= count($roster) ?> <?= count($roster) === 1 ? 'member' : 'members' ?></span>
                <span><?php $status = $session['status'] ?? ''; require __DIR__ . '/../partials/divisional/status-pill.view.php'; ?></span>
            </div>
        </header>
        <div class="dw-table-wrap">
            <table class="dw-table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>Status</th>
                        <th>Check-in</th>
                        <th>Check-out</th>
                        <th>Remark</th>
                    </tr>
                </thead>
                <tbody id="club-session-body">
                    <?php foreach ($roster as $r): ?>
                        <tr data-filter-match="true"
                            data-search="<?= $e(strtolower(($r['name'] ?? '') . ' ' . ($r['remark'] ?? ''))) ?>"
                            data-status="<?= $e($r['status_key'] ?? strtolower((string) ($r['status'] ?? ''))) ?>">
                            <td><strong><?= $e($r['name'] ?? '') ?></strong></td>
                            <td><?php $status = $r['status'] ?? ''; require __DIR__ . '/../partials/divisional/status-pill.view.php'; ?></td>
                            <td><?= $e($r['check_in'] ?? '—') ?></td>
                            <td><?= $e($r['check_out'] ?? '—') ?></td>
                            <td><?= $e($r['remark'] ?? '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <nav class="yn-pagination" data-yn-pagination data-yn-page-target="club-session-body" data-yn-page-size="10"></nav>
        <?php
        $emptyTitle = 'No roster rows';
        $emptyMessage = 'Active club members will appear here.';
        $emptyVisible = count($roster) === 0;
        require __DIR__ . '/../partials/divisional/empty-state.view.php';
        ?>
    </section>
</section>

<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
