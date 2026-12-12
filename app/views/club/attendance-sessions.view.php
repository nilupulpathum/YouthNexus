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

    <div class="dw-top-actions" style="display: flex; justify-content: flex-end; align-items: center; gap: 10px; margin-bottom: 16px;">
        <a class="dw-button dw-button--secondary" href="<?= ROOT ?>/club/attendance"><?= yn_icon('upload') ?> Mark Attendance</a>
    </div>

    <div class="dw-summary-grid dw-summary-grid--three" aria-label="Session summary">
        <?php foreach ($summaryCards as $card): ?>
            <?php require __DIR__ . '/../partials/divisional/summary-card.view.php'; ?>
        <?php endforeach; ?>
    </div>

    <section class="dw-panel" aria-labelledby="club-sessions-list-heading">
        <header class="dw-panel__header">
            <div>
                <h2 id="club-sessions-list-heading">Sessions</h2>
                <p>Every club event with its recorded attendance</p>
            </div>
            <span class="dw-count"><?= count($sessions) ?> <?= count($sessions) === 1 ? 'session' : 'sessions' ?></span>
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
                        <tr data-filter-match="true">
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
