<?php
/**
 * Club Members — roster + search/role/status filters; president assign-role
 * modal + member review modal; secretary register-member modal.
 * Presentation-only: no DB writes; backend contract lands in C13.
 * UI follows the divisional standard (dw-* classes + shared partials).
 */
$e = static function ($value) {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
};

require __DIR__ . '/../partials/icons.view.php';

$stats  = $stats ?? [];
$roster = $roster ?? [];
$can_manage = !empty($can_manage);
$can_register = !empty($can_register);
$can_manage_rejected = !empty($can_manage_rejected);
$rejected = $rejected ?? [];
$club_name = trim((string) ($club_name ?? '')) ?: 'Your club';

$title = 'Club Members - YouthNexus';
$pageTitle = 'Club Members';
$pageDescription = 'Roster, approvals and executive assignments';
$currentRoute = 'club/members';
$pageStyles = [
    ROOT . '/assets/css/divisional-workflows.css',
    ROOT . '/assets/css/divisional-tabs.css',
];
$pageScripts = [
    ROOT . '/assets/js/divisional-workflows.js',
    ROOT . '/assets/js/divisional-pagination.js',
    ROOT . '/assets/js/divisional-tabs.js',
    ROOT . '/assets/js/club.js',
];

$pendingCount = (int) ($stats['pending'] ?? 0);
$summaryCards = [
    ['value' => (string) ($stats['total'] ?? 0), 'label' => 'Total Members', 'badge' => $club_name, 'subtitle' => 'Active roster and pending approvals', 'tone' => 'blue', 'target' => 'roster'],
    ['value' => (string) ($stats['executives'] ?? 0), 'label' => 'Executives', 'badge' => 'Leadership', 'subtitle' => 'President, secretary, treasurer', 'tone' => 'green', 'target' => 'roster'],
    ['value' => (string) ($stats['members'] ?? 0), 'label' => 'General Members', 'badge' => 'Active', 'subtitle' => 'Approved club members', 'tone' => 'blue', 'target' => 'roster'],
    ['value' => (string) $pendingCount, 'label' => 'Pending Approvals', 'badge' => $pendingCount > 0 ? 'Needs Review' : 'Up to Date', 'subtitle' => 'Awaiting president decision', 'tone' => $pendingCount > 0 ? 'amber' : 'green', 'target' => 'roster'],
];

require __DIR__ . '/../layouts/dashboard-start.view.php';
?>
<section class="dw-page" aria-labelledby="club-members-heading">
    <h1 id="club-members-heading" class="visually-hidden">Club members</h1>

    <div class="dw-alert dw-alert--success" id="roster-toast" role="status" hidden></div>
    <?php if (!empty($flash)): ?>
        <div class="dw-alert dw-alert--<?= ($flash['type'] ?? '') === 'success' ? 'success' : 'error' ?>" role="status">
            <?= yn_icon(($flash['type'] ?? '') === 'success' ? 'check' : 'info') ?><span><?= $e($flash['message'] ?? '') ?></span>
        </div>
    <?php endif; ?>

    <div class="dw-top-actions" style="display: flex; justify-content: flex-end; align-items: center; gap: 10px; margin-bottom: 16px;">
        <?php if ($can_register): ?>
            <button type="button" class="dw-button dw-button--primary db-primary-action" data-modal-open="club-register-modal"><?= yn_icon('plus') ?> Register Member</button>
        <?php endif; ?>
    </div>

    <div class="dw-summary-grid" aria-label="Membership summary">
        <?php foreach ($summaryCards as $card): ?>
            <?php require __DIR__ . '/../partials/divisional/summary-card.view.php'; ?>
        <?php endforeach; ?>
    </div>

    <div class="dw-toolbar" aria-label="Roster tools">
        <div class="dw-toolbar__search dw-search dw-search--plain">
            <label class="visually-hidden" for="club-member-search">Search roster</label>
            <input id="club-member-search" type="search" placeholder="Search name, role, email..." autocomplete="off">
        </div>
        <button class="dw-button dw-button--secondary" type="button" data-filter-toggle aria-controls="club-member-filters" aria-expanded="false">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
            Filters
        </button>
    </div>

    <section class="dw-filter-panel" id="club-member-filters" hidden>
        <h2 class="dw-filter-panel__heading">Filter Member Roster</h2>
        <div class="dw-filter-grid">
            <div class="dw-field">
                <label for="club-member-role">Filter by role</label>
                <select id="club-member-role">
                    <option value="">All roles</option>
                    <option value="president">President</option>
                    <option value="secretary">Secretary</option>
                    <option value="treasurer">Treasurer</option>
                    <option value="member">Member</option>
                </select>
            </div>
            <div class="dw-field">
                <label for="club-member-status">Filter by status</label>
                <select id="club-member-status">
                    <option value="">All statuses</option>
                    <option value="active">Active</option>
                    <option value="pending">Pending</option>
                </select>
            </div>
        </div>
        <div class="dw-filter-actions">
            <button class="dw-button dw-button--secondary" type="button" data-roster-reset>Reset all</button>
            <button class="dw-button dw-button--primary" type="button" data-roster-apply>Apply filters</button>
        </div>
    </section>

    <div class="dv-tabs-container" data-tab-container data-default-tab="roster">
        <div class="dv-tablist" role="tablist" aria-label="Member sections">
            <button class="dv-tab" type="button" role="tab" id="tab-roster" data-tab="roster" aria-controls="panel-roster" aria-selected="true" tabindex="0">
                <span>Member Roster</span>
                <span class="dv-tab__badge" data-tab-count="roster"><?= count($roster) ?></span>
            </button>
            <button class="dv-tab" type="button" role="tab" id="tab-rejected" data-tab="rejected" aria-controls="panel-rejected" aria-selected="false" tabindex="-1">
                <span>Rejected Registrations</span>
                <span class="dv-tab__badge<?= count($rejected) > 0 ? ' dv-tab__badge--attention' : '' ?>" data-tab-count="rejected"><?= count($rejected) ?></span>
            </button>
        </div>

        <div class="dv-tabpanel" role="tabpanel" id="panel-roster" aria-labelledby="tab-roster" data-tab="roster">
            <div class="dv-tab-search-hint" data-tab-hint hidden></div>
            <section class="dw-panel" aria-labelledby="club-roster-heading">
                <header class="dw-panel__header">
                    <div>
                        <h2 id="club-roster-heading">Member Roster</h2>
                        <p><?= $e($club_name) ?> members</p>
                    </div>
                    <span class="dw-count" data-roster-count><?= count($roster) ?> <?= count($roster) === 1 ? 'member' : 'members' ?></span>
                </header>
        <?php if ($can_manage): ?>
            <?php $hasPending = false; foreach ($roster as $pm) { if (($pm['status_key'] ?? '') === 'pending') { $hasPending = true; break; } } ?>
            <?php if ($hasPending): ?>
                <div class="dw-bulkbar" id="member-bulkbar" hidden>
                    <span class="dw-count" data-bulk-count>0 selected</span>
                    <form id="member-bulk-form" action="<?= ROOT ?>/president/bulkReview" method="post" class="dw-bulkbar__form">
                        <input type="hidden" name="csrf_token" value="<?= $e($csrf_token ?? '') ?>">
                        <input type="text" name="remarks" id="bulk-remarks" class="dw-input" placeholder="Decision note (required if rejecting)" maxlength="500" autocomplete="off">
                        <button type="submit" name="result" value="approve" class="dw-button dw-button--primary">Approve selected</button>
                        <button type="submit" name="result" value="reject" class="dw-button dw-button--secondary">Reject selected</button>
                    </form>
                    <div class="dw-alert dw-alert--error" id="bulk-error" role="alert" hidden></div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
        <div class="dw-table-wrap">
            <table class="dw-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Role</th>
                        <th>Email</th>
                        <th>Phone</th>
                        <th>Joined</th>
                        <th>Status</th>
                        <?php if ($can_manage): ?>
                            <th><input type="checkbox" id="bulk-select-all" aria-label="Select all pending members"></th>
                            <th>Action</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody id="club-roster-body">
                    <?php foreach ($roster as $m): ?>
                        <?php
                        $memberName = trim((string) ($m['name'] ?? ''));
                        $words = preg_split('/\s+/', $memberName) ?: [];
                        $initials = strtoupper(substr((string) ($words[0] ?? ''), 0, 1) . substr((string) (end($words) ?: ''), 0, 1));
                        ?>
                        <tr data-filter-match="true"
                            data-search="<?= $e(strtolower(($m['name'] ?? '') . ' ' . ($m['role'] ?? '') . ' ' . ($m['email'] ?? ''))) ?>"
                            data-id="<?= (int) ($m['id'] ?? 0) ?>"
                            data-name="<?= $e($m['name'] ?? '') ?>"
                            data-role="<?= $e($m['role'] ?? '') ?>"
                            data-email="<?= $e($m['email'] ?? '') ?>"
                            data-phone="<?= $e($m['phone'] ?? '') ?>"
                            data-address="<?= $e($m['address'] ?? '') ?>"
                            data-nic="<?= $can_manage ? $e($m['nic'] ?? '') : '' ?>"
                            data-joined="<?= $e($m['joined'] ?? '') ?>"
                            data-status="<?= $e($m['status_key'] ?? 'active') ?>">
                            <td>
                                <div class="dw-user-cell">
                                    <span class="db-avatar" aria-hidden="true"><?= $e($initials) ?></span>
                                    <?php if (($m['status_key'] ?? '') === 'active' && (int) ($m['id'] ?? 0) > 0): ?>
                                        <a class="dw-cv-link" href="<?= ROOT ?>/profile/member/<?= (int) ($m['id'] ?? 0) ?>"><?= $e($memberName) ?></a>
                                    <?php else: ?>
                                        <strong><?= $e($memberName) ?></strong>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td><?= $e($m['role'] ?? '') ?></td>
                            <td><?= $e($m['email'] ?? '') ?></td>
                            <td><?= $e($m['phone'] ?? '') ?></td>
                            <td><?= $e($m['joined'] ?? '') ?></td>
                            <td><?php $status = $m['status'] ?? ''; require __DIR__ . '/../partials/divisional/status-pill.view.php'; ?></td>
                            <?php if ($can_manage): ?>
                                <td>
                                    <?php if (($m['status_key'] ?? '') === 'pending'): ?>
                                        <input type="checkbox" name="member_ids[]" value="<?= (int) ($m['id'] ?? 0) ?>" form="member-bulk-form" data-bulk-check aria-label="Select <?= $e($memberName) ?>">
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="dw-row-actions">
                                        <?php if (($m['status_key'] ?? '') === 'pending'): ?>
                                            <button type="button" class="dw-button dw-button--ghost" data-action="member-review" data-modal-open="member-review-modal">Review</button>
                                        <?php else: ?>
                                            <button type="button" class="dw-button dw-button--ghost" data-action="assign" data-modal-open="assign-modal">Assign role</button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
                </div>
                <nav class="yn-pagination" data-yn-pagination data-yn-page-target="club-roster-body" data-yn-page-size="10"></nav>
                <?php
                $emptyTitle = 'No members match these filters';
                $emptyMessage = 'Try changing the current search or filters.';
                $emptyVisible = count($roster) === 0;
                require __DIR__ . '/../partials/divisional/empty-state.view.php';
                ?>
            </section>
        </div>

        <div class="dv-tabpanel" role="tabpanel" id="panel-rejected" aria-labelledby="tab-rejected" data-tab="rejected">
            <div class="dv-tab-search-hint" data-tab-hint hidden></div>
            <section class="dw-panel" aria-labelledby="club-rejected-heading">
                <header class="dw-panel__header">
                    <div>
                        <h2 id="club-rejected-heading">Rejected Registrations</h2>
                        <p>Applications the president did not approve</p>
                    </div>
                    <span class="dw-count"><?= count($rejected) ?> <?= count($rejected) === 1 ? 'request' : 'requests' ?></span>
                </header>
        <div class="dw-table-wrap">
            <table class="dw-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Phone</th>
                        <th>President's reason</th>
                        <th>Rejected</th>
                        <?php if ($can_manage_rejected): ?>
                            <th>Action</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody id="club-rejected-body">
                    <?php foreach ($rejected as $r): ?>
                        <tr data-filter-match="true" data-id="<?= (int) $r['id'] ?>"
                            data-name="<?= $e($r['name'] ?? '') ?>"
                            data-email="<?= $e($r['email'] ?? '') ?>"
                            data-phone="<?= $e($r['phone'] ?? '') ?>"
                            data-address="<?= $e($r['address'] ?? '') ?>"
                            data-nic="<?= $e($r['nic'] ?? '') ?>"
                            data-reason="<?= $e($r['reason'] ?? '') ?>">
                            <td><strong><?= $e($r['name'] ?? '') ?></strong></td>
                            <td><?= $e($r['email'] ?? '') ?></td>
                            <td><?= $e($r['phone'] ?? '') ?></td>
                            <td><?= $e($r['reason'] ?? '') ?></td>
                            <td><?= $e($r['rejected'] ?? '—') ?></td>
                            <?php if ($can_manage_rejected): ?>
                                <td>
                                    <div class="dw-row-actions">
                                        <button type="button" class="dw-button dw-button--ghost" data-action="edit-rejected" data-modal-open="rejected-edit-modal">Edit &amp; resubmit</button>
                                        <form action="<?= ROOT ?>/club/deleteRegistration" method="post">
                                            <input type="hidden" name="csrf_token" value="<?= $e($csrf_token ?? '') ?>">
                                            <input type="hidden" name="member_id" value="<?= (int) $r['id'] ?>">
                                            <button type="submit" class="dw-button dw-button--ghost"
                                                data-confirm="Delete the registration request for <?= $e($r['name'] ?? 'this applicant') ?>? This cannot be undone.">
                                                Delete
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
                </div>
                <nav class="yn-pagination" data-yn-pagination data-yn-page-target="club-rejected-body" data-yn-page-size="10"></nav>
                <?php
                $emptyTitle = 'No rejected registrations';
                $emptyMessage = 'Applications the president rejects will appear here so you can correct and resubmit them.';
                $emptyVisible = count($rejected) === 0;
                require __DIR__ . '/../partials/divisional/empty-state.view.php';
                ?>
            </section>
        </div>
    </div>
</section>

<?php if ($can_register): ?>
    <div id="club-register-modal" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="reg-modal-title" aria-hidden="true" hidden>
        <div class="dw-modal__backdrop" data-modal-close></div>
        <div class="dw-modal__dialog">
            <header class="dw-modal__header">
                <div>
                    <p>Secretary action</p>
                    <h2 id="reg-modal-title">Register Member</h2>
                </div>
                <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
            </header>
            <div class="dw-modal__body">
                <p>New members join as General Member once the president approves. NIC and email must be unique.</p>
                <form id="club-register-form" action="<?= ROOT ?>/club/register" method="post" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= $e($csrf_token ?? '') ?>">
                    <div class="dw-field">
                        <label for="reg-name">Full name</label>
                        <input id="reg-name" name="name" type="text" maxlength="101" required autocomplete="off">
                    </div>
                    <div class="dw-field">
                        <label for="reg-nic">NIC</label>
                        <input id="reg-nic" name="nic" type="text" maxlength="20" required autocomplete="off">
                    </div>
                    <div class="dw-field">
                        <label for="reg-email">Email</label>
                        <input id="reg-email" name="email" type="email" maxlength="100" required autocomplete="off">
                    </div>
                    <div class="dw-field">
                        <label for="reg-phone">Phone</label>
                        <input id="reg-phone" name="phone" type="tel" maxlength="20" required autocomplete="off">
                    </div>
                    <div class="dw-field dw-field--span-2">
                        <label for="reg-address">Address</label>
                        <input id="reg-address" name="address" type="text" maxlength="255" required autocomplete="off">
                    </div>
                    <div class="dw-alert dw-alert--error" id="reg-error" role="alert" hidden></div>
                </form>
            </div>
            <footer class="dw-modal__footer">
                <button type="button" class="dw-button dw-button--secondary" data-modal-close>Cancel</button>
                <button type="submit" class="dw-button dw-button--primary" form="club-register-form">Register Member</button>
            </footer>
        </div>
    </div>
<?php endif; ?>

<?php if ($can_manage): ?>
    <div id="assign-modal" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="assign-title" aria-hidden="true" hidden>
        <div class="dw-modal__backdrop" data-modal-close></div>
        <div class="dw-modal__dialog">
            <header class="dw-modal__header">
                <div>
                    <p>President action</p>
                    <h2 id="assign-title">Assign executive role</h2>
                </div>
                <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
            </header>
            <div class="dw-modal__body">
                <p>Member: <strong id="assign-member"></strong> (<span id="assign-current"></span>)</p>
                <form id="assign-form" action="<?= ROOT ?>/president/assign" method="post">
                    <input type="hidden" name="csrf_token" value="<?= $e($csrf_token ?? '') ?>">
                    <input type="hidden" id="assign-member-id" name="member_id" value="">
                    <div class="dw-field">
                        <label for="assign-role">Target role</label>
                        <select id="assign-role" name="role">
                            <option value="ClubSecretary">Secretary</option>
                            <option value="ClubTreasurer">Treasurer</option>
                            <option value="ClubMember">General Member</option>
                        </select>
                    </div>
                </form>
                <div class="dw-alert dw-alert--warning" id="assign-warning" hidden></div>
                <p>An audit record is logged on confirm.</p>
            </div>
            <footer class="dw-modal__footer">
                <button type="button" class="dw-button dw-button--secondary" data-modal-close>Cancel</button>
                <button type="submit" class="dw-button dw-button--primary" form="assign-form">Confirm assignment</button>
            </footer>
        </div>
    </div>
    <div id="member-review-modal" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="mr-title" aria-hidden="true" hidden>
        <div class="dw-modal__backdrop" data-modal-close></div>
        <div class="dw-modal__dialog">
            <header class="dw-modal__header">
                <div>
                    <p>President decision</p>
                    <h2 id="mr-title">Review member</h2>
                </div>
                <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
            </header>
            <div class="dw-modal__body">
                <div id="mr-details" class="dw-metric-list"></div>
                <form id="member-review-form" action="<?= ROOT ?>/president/review" method="post">
                    <input type="hidden" name="csrf_token" value="<?= $e($csrf_token ?? '') ?>">
                    <input type="hidden" id="mr-member-id" name="member_id" value="">
                    <div class="dw-field">
                        <label for="mr-result">Review result</label>
                        <select id="mr-result" name="result">
                            <option value="approve">Approve member</option>
                            <option value="reject">Reject application</option>
                        </select>
                    </div>
                    <div class="dw-field">
                        <label for="mr-remarks">Decision note (required if rejecting)</label>
                        <textarea id="mr-remarks" name="remarks" rows="3" placeholder="Reason for this decision..."></textarea>
                    </div>
                </form>
                <div class="dw-alert dw-alert--error" id="mr-error" role="alert" hidden></div>
                <div role="note">
                    <strong>What happens next</strong>
                    <p>Approving adds them as a General Member of the club. Rejecting discards the application with your note.</p>
                </div>
            </div>
            <footer class="dw-modal__footer">
                <button type="button" class="dw-button dw-button--secondary" data-modal-close>Cancel</button>
                <button type="submit" class="dw-button dw-button--primary" form="member-review-form">Confirm &amp; submit decision</button>
            </footer>
        </div>
    </div>
<?php endif; ?>

<?php if ($can_manage_rejected): ?>
    <div id="rejected-edit-modal" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="re-title" aria-hidden="true" hidden>
        <div class="dw-modal__backdrop" data-modal-close></div>
        <div class="dw-modal__dialog">
            <header class="dw-modal__header">
                <div>
                    <p>Secretary action</p>
                    <h2 id="re-title">Edit &amp; resubmit registration</h2>
                </div>
                <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
            </header>
            <div class="dw-modal__body">
                <div id="re-reason" class="dw-metric-list"></div>
                <p>Correct the details and resubmit. The application returns to the president's approval queue.</p>
                <form id="rejected-edit-form" action="<?= ROOT ?>/club/updateRegistration" method="post" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= $e($csrf_token ?? '') ?>">
                    <input type="hidden" id="re-member-id" name="member_id" value="">
                    <div class="dw-field">
                        <label for="re-name">Full name</label>
                        <input id="re-name" name="name" type="text" maxlength="101" required autocomplete="off">
                    </div>
                    <div class="dw-field">
                        <label for="re-nic">NIC</label>
                        <input id="re-nic" name="nic" type="text" maxlength="20" required autocomplete="off">
                    </div>
                    <div class="dw-field">
                        <label for="re-email">Email</label>
                        <input id="re-email" name="email" type="email" maxlength="100" required autocomplete="off">
                    </div>
                    <div class="dw-field">
                        <label for="re-phone">Phone</label>
                        <input id="re-phone" name="phone" type="tel" maxlength="20" required autocomplete="off">
                    </div>
                    <div class="dw-field dw-field--span-2">
                        <label for="re-address">Address</label>
                        <input id="re-address" name="address" type="text" maxlength="255" required autocomplete="off">
                    </div>
                    <div class="dw-alert dw-alert--error" id="re-error" role="alert" hidden></div>
                </form>
                <div role="note">
                    <strong>What happens next</strong>
                    <p>The registration leaves the rejected list and the president reviews it again. The earlier decision stays in the audit trail.</p>
                </div>
            </div>
            <footer class="dw-modal__footer">
                <button type="button" class="dw-button dw-button--secondary" data-modal-close>Cancel</button>
                <button type="submit" class="dw-button dw-button--primary" form="rejected-edit-form">Resubmit for approval</button>
            </footer>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
