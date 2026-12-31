<?php
/**
 * Event Approval — Divisional Coordinator dashboard
 *
 * Uses the shared dashboard layout shell (dashboard-start / dashboard-end).
 * Matches the pattern established by app/views/clubregistrationapproval/application-list.view.php.
 */
$coordinatorName = $_SESSION['user_name'] ?? 'R. Perera';

$title                   = 'Approve Events — YouthNexus';
$pageTitle               = 'Manage Events';
$pageDescription         = 'Review club-level events submitted within your division';
$currentRoute            = 'manageevents/approvals';
$pageStyles              = [
    ROOT . '/assets/css/divisional-workflows.css',
    ROOT . '/assets/css/divisional-tabs.css',
    ROOT . '/assets/css/eventapproval.css?v=20261001' . time(),
    ROOT . '/assets/css/divisional-summary-standard.css?v=20261229b',
];

$pageScripts = [ROOT . '/assets/js/divisional-workflows.js'];
require __DIR__ . '/../layouts/dashboard-start.view.php';
?>
<?php if (($_SESSION['user_role'] ?? '') === 'DivisionalCoordinator') {
    $workspaceLabel = 'Manage Events sections'; $workspaceLinks = ['manageevents' => 'All Events', 'manageevents/approvals' => 'Event Approvals'];
    $workspaceActive = 'manageevents/approvals'; require __DIR__ . '/../partials/divisional/workspace-nav.view.php';
} ?>

            <!-- ============================================================
                 Stat cards — ea-stats/ea-stat-card/ea-stat-icon
                 ============================================================ -->
            <div class="ea-stats ft-cards-row ft-cards-row--three" aria-label="Approval summary">
        <button type="button" class="ea-stat-card ft-stat-card" data-filter="Pending" id="statPending">
            <span class="ft-stat-head"><span class="ft-stat-title">Awaiting Your Review</span><span class="ft-badge ft-badge-yellow">Pending</span></span>
            <span class="ft-stat-big ea-stat-value"><?= (int) ($counts['Pending'] ?? 0) ?></span>
            <span class="ft-stat-sub">Events awaiting a divisional decision</span>
        </button>
        <button type="button" class="ea-stat-card ft-stat-card is-active" data-filter="Approved" id="statApproved">
            <span class="ft-stat-head"><span class="ft-stat-title">Approved Events</span><span class="ft-badge ft-badge-green">Approved</span></span>
            <span class="ft-stat-big ea-stat-value"><?= (int) ($counts['Approved'] ?? 0) ?></span>
            <span class="ft-stat-sub">Events approved for the division</span>
        </button>
        <button type="button" class="ea-stat-card ft-stat-card" data-filter="Rejected" id="statRejected">
            <span class="ft-stat-head"><span class="ft-stat-title">Rejected Events</span><span class="ft-badge ft-badge-red">Rejected</span></span>
            <span class="ft-stat-big ea-stat-value"><?= (int) ($counts['Rejected'] ?? 0) ?></span>
            <span class="ft-stat-sub">Events rejected during review</span>
        </button>
    </div>

    <div class="dw-toolbar ea-filter-toolbar" aria-label="Event approval tools">
        <div class="dw-toolbar__search dw-search dw-search--plain">
            <label class="visually-hidden" for="eaSearch">Search event approvals</label>
            <input type="search" id="eaSearch" placeholder="Search by event, club, venue or submitter">
        </div>
        <button class="dw-button dw-button--secondary" type="button" data-filter-toggle aria-controls="eaFilters" aria-expanded="false">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg> Filters
        </button>
    </div>
    <section class="dw-filter-panel" id="eaFilters" hidden>
        <div class="dw-filter-grid">
            <div class="dw-field"><label for="eaOrganizerFilter">Organizing body</label><select id="eaOrganizerFilter"><option value="">All organizers</option><option value="club">Club events</option><option value="division">Divisional events</option></select></div>
        </div>
        <div class="dw-filter-actions"><button type="button" class="dw-button dw-button--secondary" id="eaResetFilters">Reset filters</button><button type="button" class="dw-button dw-button--primary" id="eaApplyFilters">Apply filters</button></div>
    </section>
    <div class="ea-empty-state" id="eaNoFilterMatch" role="status" hidden>No events match the current search and filters.</div>

            <!-- ============================================================
                 Pending Events List
                 ============================================================ -->
            <div class="ea-list" id="eaPendingList">
                <?php if (empty($pendingEvents)): ?>
                    <div class="ea-empty-state">
                        <p>No events are currently awaiting your approval in this division.</p>
                    </div>
                <?php else: foreach ($pendingEvents as $event): ?>
                    <?php 
                        $isDivisionEvent = !empty($event->organizer_division_id);
                        $badgeTypeClass  = $isDivisionEvent ? 'division' : 'club';
                        $badgeTypeLabel  = $isDivisionEvent ? 'Divisional Event' : 'Club Event';
                        $organizerTitle  = $isDivisionEvent 
                            ? 'Divisional Secretariat (' . htmlspecialchars($event->organizer_division_name ?? 'Gampaha') . ')'
                            : htmlspecialchars($event->club_name ?? '');
                    ?>
                    <div class="ea-card" data-event-id="<?= (int)$event->event_id ?>" data-organizer="<?= $badgeTypeClass ?>">
                        <div class="ea-card-top">
                            <span class="ea-badge <?= $badgeTypeClass ?>"><?= $badgeTypeLabel ?></span>
                            <span class="ea-badge pending">Pending Approval</span>
                        </div>
                        <h3 class="ea-card-title"><?= htmlspecialchars($event->title) ?></h3>
                        <p class="ea-card-club">
                            <?= $organizerTitle ?>
                            <?php if (!$isDivisionEvent && !empty($event->club_code)): ?>
                                <small class="ea-club-code"><?= htmlspecialchars($event->club_code) ?></small>
                            <?php endif; ?>
                        </p>
                        <div class="ea-card-meta">
                            <span><?= date('M j, Y \a\t g:i A', strtotime($event->start_datetime)) ?></span>
                            <span><?= htmlspecialchars($event->location ?? '—') ?></span>
                        </div>
                        <div class="ea-card-footer">
                            <span class="ea-card-submitter">Submitted by <?= htmlspecialchars($event->creator_name ?? '—') ?> (<?= htmlspecialchars($event->creator_role ?? '—') ?>)</span>
                            <button type="button" class="ea-btn ea-btn-review db-view-button" data-event-id="<?= (int)$event->event_id ?>">View Details</button>
                        </div>
                    </div>
                <?php endforeach; endif; ?>
            </div>

<!-- ============================================================
     Review / Decision Modal
     ============================================================ -->
<div class="ea-modal-backdrop" id="eaReviewModal">
    <div class="ea-modal">
        <div class="ea-modal-header">
            <div class="ea-modal-header-info">
                <button type="button" class="db-view-button db-view-button--back ea-back-events" id="eaBackToEventsBtn">Back to Events</button>
                <h3 id="eaModalEventTitle">Event Review</h3>
            </div>
            <button type="button" class="ea-modal-close" id="eaModalClose" aria-label="Close">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>

        <div class="ea-modal-body" id="eaModalBody">
            <!-- Populated by JS (eventapproval.js) from /eventapproval/review/:id -->
        </div>

        <!-- Decision panel -->
        <div class="ea-decision-panel">
            <div class="ea-section-header">
                <h4 class="ea-section-title">FINAL REVIEW DECISION</h4>
            </div>
            <div class="ea-decision-fields-row">
                <div class="ea-field">
                    <label>REVIEW RESULT</label>
                    <select id="eaReviewResultSelect">
                        <option value="">Select a decision</option>
                        <option value="approve">Approve Event</option>
                        <option value="reject">Reject Event</option>
                    </select>
                </div>
                <div class="ea-field">
                    <label>REVIEWED BY</label>
                    <div class="ea-readonly-input"><?= htmlspecialchars($coordinatorName) ?> — Divisional Coordinator</div>
                </div>
            </div>
            <div class="ea-decision-remarks-section">
                <label>OFFICIAL REVIEW REMARKS (REQUIRED IF REJECTING)</label>
                <textarea id="eaRemarks" placeholder="Provide the reason for this decision..."></textarea>
            </div>
            <div class="ea-decision-impact-alert approve" id="eaImpactAlert" hidden>
                <div class="ea-impact-text-content">
                    <strong>IMPACT OF APPROVAL</strong>
                    <p>Approving this event will publish it to the division's event calendar and notify the submitting club. This event will then be visible to the Divisional Secretary and eligible for attendance tracking once it occurs.</p>
                </div>
            </div>
            <div class="ea-decision-footer-bar">
                <button type="button" class="ea-btn-cancel-link db-close-action" id="eaCancelReviewBtn">Cancel</button>
                <button type="button" class="ea-btn ea-btn-submit-decision db-confirm-action" id="eaConfirmSubmitBtn" disabled>Confirm &amp; Submit Decision</button>
            </div>
        </div>
    </div>
</div>

<script>
    window.ROOT       = "<?= ROOT ?>";
    window.CSRF_TOKEN = <?= json_encode($csrf_token ?? '') ?>;
</script>
<script src="<?= ROOT ?>/assets/js/eventapproval.js?v=<?= time() ?>"></script>

<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
