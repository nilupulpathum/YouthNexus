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

$session = $session ?? ['id' => 0, 'title' => '', 'date' => '—', 'status' => '', 'present' => 0, 'recorded' => 0, 'rate' => '—'];
$roster  = $roster ?? [];

$title = 'Attendance Session - YouthNexus';
$pageTitle = $session['title'] ?? 'Attendance Session';
$pageDescription = 'Per-member record for one club session';
$currentRoute = 'club/attendanceSession';
$pageStyles = [ROOT . '/assets/css/divisional-workflows.css'];
$pageScripts = [
    ROOT . '/assets/js/divisional-workflows.js',
];

$summaryCards = [
    ['value' => (string) ($session['recorded'] ?? 0), 'label' => 'Recorded', 'badge' => 'Marked', 'subtitle' => 'Roster entries saved', 'tone' => 'blue'],
    ['value' => (string) ($session['present'] ?? 0), 'label' => 'Present', 'badge' => 'Attended', 'subtitle' => 'Members marked present', 'tone' => 'green'],
    ['value' => (string) ($session['rate'] ?? '—'), 'label' => 'Present Rate', 'badge' => 'Session', 'subtitle' => 'Present across recorded entries', 'tone' => 'amber'],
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

    <div class="dw-top-actions" style="display: flex; justify-content: flex-end; align-items: center; gap: 10px; margin-bottom: 16px;">
        <a class="dw-button dw-button--secondary" href="<?= ROOT ?>/club/attendanceSessions">All Sessions</a>
        <a class="dw-button dw-button--secondary" href="<?= ROOT ?>/club/exportAttendanceSession/<?= (int) ($session['id'] ?? 0) ?>"><?= yn_icon('download') ?> Export CSV</a>
        <a class="dw-button dw-button--primary" href="<?= ROOT ?>/club/attendance"><?= yn_icon('upload') ?> Mark Attendance</a>
    </div>

    <div class="dw-summary-grid dw-summary-grid--three" aria-label="Session summary">
        <?php foreach ($summaryCards as $card): ?>
            <?php require __DIR__ . '/../partials/divisional/summary-card.view.php'; ?>
        <?php endforeach; ?>
    </div>

    <section class="dw-panel" aria-labelledby="club-session-detail-heading">
        <header class="dw-panel__header">
            <div>
                <h2 id="club-session-detail-heading"><?= $e($session['title'] ?? '') ?></h2>
                <p><?= $e($session['date'] ?? '—') ?></p>
            </div>
            <span><?php $status = $session['status'] ?? ''; require __DIR__ . '/../partials/divisional/status-pill.view.php'; ?></span>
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
                        <tr data-filter-match="true">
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
