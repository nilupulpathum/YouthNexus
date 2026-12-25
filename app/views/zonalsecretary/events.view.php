<?php
/**
 * Zonal Events — schedule events and notify divisions and clubs.
 * UI follows the divisional standard (dw-* classes + shared partials).
 */
$e = static function ($value) {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
};

$old = is_array($old ?? null) ? $old : [];
$errors = is_array($errors ?? null) ? $errors : [];
$eventStats = $eventStats ?? [];
$events = $events ?? [];
$selected = static function ($option) use ($old) {
    return (($old['audience'] ?? 'All divisions') === $option) ? ' selected' : '';
};
$formatDate = static function ($event) {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($event['date'] ?? ''));
    return $date ? $date->format('M j, Y') . ' at ' . ($event['time'] ?? '') : '';
};

require __DIR__ . '/../partials/icons.view.php';

$title = 'Zonal Events - YouthNexus';
$pageTitle = 'Zonal Events';
$pageDescription = 'Schedule zone events for divisions and clubs';
$currentRoute = 'zonalsecretary/events';
$pageStyles = [ROOT . '/assets/css/divisional-workflows.css'];
$pageScripts = [ROOT . '/assets/js/divisional-workflows.js', ROOT . '/assets/js/zonal.js'];

$summaryCards = [
    ['value' => (string) ($eventStats['scheduled'] ?? 0), 'label' => 'Pending approval', 'note' => 'awaiting coordinator decision', 'icon' => 'calendar', 'tone' => 'amber'],
    ['value' => (string) ($eventStats['approved'] ?? 0), 'label' => 'Approved', 'note' => 'in the zone programme', 'icon' => 'check', 'tone' => 'green'],
    ['value' => (string) ($eventStats['total'] ?? 0), 'label' => 'Total events', 'note' => 'this zone', 'icon' => 'file', 'tone' => 'blue'],
];

require __DIR__ . '/../layouts/dashboard-start.view.php';
?>

<section class="dw-page" aria-labelledby="zonal-events-heading">
    <h1 id="zonal-events-heading" class="visually-hidden">Zonal events</h1>

    <div class="dw-summary-grid dw-summary-grid--three" aria-label="Zonal event summary">
        <?php foreach ($summaryCards as $card): ?>
            <?php require __DIR__ . '/../partials/divisional/summary-card.view.php'; ?>
        <?php endforeach; ?>
    </div>

    <?php if (!empty($flash)): ?>
        <div class="dw-alert dw-alert--success" role="status">
            <strong>Event scheduled</strong>
            <p><?= $e($flash) ?></p>
        </div>
    <?php endif; ?>

    <div class="dw-toolbar" aria-label="Zonal event tools">
        <div class="dw-toolbar__search dw-search dw-search--plain">
            <label class="visually-hidden" for="zonal-event-search">Search events</label>
            <input id="zonal-event-search" type="search" placeholder="Search title or location..." autocomplete="off">
        </div>
        <button class="dw-button dw-button--secondary" type="button" data-filter-toggle aria-controls="zonal-event-filters" aria-expanded="false">Filters</button>
        <button type="button" class="dw-button dw-button--primary" id="zonal-event-open" data-modal-open="zonal-event-modal">Create Event</button>
    </div>

    <section class="dw-filter-panel" id="zonal-event-filters" hidden>
        <h2 class="dw-filter-panel__heading">Filter Zonal Events</h2>
        <div class="dw-filter-grid">
            <div class="dw-field">
                <label for="zonal-event-status">Filter by status</label>
                <select id="zonal-event-status">
                    <option value="">All statuses</option>
                    <option value="approved">Approved</option>
                    <option value="pending approval">Pending approval</option>
                    <option value="changes requested">Changes requested</option>
                    <option value="completed">Completed</option>
                </select>
            </div>
            <div class="dw-field">
                <label for="zonal-event-date-from">From date</label>
                <input id="zonal-event-date-from" type="date">
            </div>
            <div class="dw-field">
                <label for="zonal-event-date-to">To date</label>
                <input id="zonal-event-date-to" type="date">
            </div>
            <div class="dw-field">
                <label for="zonal-event-type">Filter by type</label>
                <select id="zonal-event-type">
                    <option value="">All types</option>
                    <option value="Leadership">Leadership</option>
                    <option value="Training">Training</option>
                    <option value="Community Service">Community Service</option>
                    <option value="Workshop">Workshop</option>
                    <option value="Meeting">Meeting</option>
                </select>
            </div>
        </div>
    </section>

    <section class="dw-panel" aria-labelledby="zonal-events-list-heading">
        <header class="dw-panel__header">
            <div>
                <p><?= $e($zoneName ?? 'Zone') ?></p>
                <h2 id="zonal-events-list-heading">Events</h2>
            </div>
            <span class="dw-count" data-event-count><?= count($events) ?> <?= count($events) === 1 ? 'event' : 'events' ?></span>
        </header>
        <div class="dw-panel__body">
            <div class="dw-record-grid" id="zonal-event-list">
                <?php foreach ($events as $event): ?>
                    <article class="dw-record-card"
                        data-search="<?= $e(strtolower(($event['title'] ?? '') . ' ' . ($event['location'] ?? ''))) ?>"
                        data-status="<?= $e(strtolower($event['status'] ?? 'pending approval')) ?>"
                        data-date="<?= $e($event['raw_date'] ?? '') ?>"
                        data-type="<?= $e($event['type'] ?? '') ?>">
                        <div class="dw-record-card__header">
                            <div class="dw-record-card__identity">
                                <span class="dw-record-card__icon" aria-hidden="true"><?= yn_icon('calendar') ?></span>
                                <div class="dw-record-card__meta"><span><?= $e($event['type'] ?? '') ?></span></div>
                            </div>
                            <?php $status = $event['status'] ?? 'Pending approval'; require __DIR__ . '/../partials/divisional/status-pill.view.php'; ?>
                        </div>
                        <h3 class="dw-record-card__title"><?= $e($event['title'] ?? '') ?></h3>
                        <div class="dw-record-card__details">
                            <span><span class="icon"><?= yn_icon('calendar') ?></span> <?= $e($formatDate($event)) ?> <span class="icon"><?= yn_icon('pin') ?></span> <?= $e($event['location'] ?? '') ?></span>
                            <span><?= $e($event['type'] ?? '') ?> · <?= $e($event['audience'] ?? '') ?></span>
                        </div>
                        <?php if (!empty($event['coordinator_remark'])): ?>
                            <div class="dw-record-card__footer">
                                <span class="dw-record-card__reference">Coordinator remark: <?= $e($event['coordinator_remark']) ?></span>
                            </div>
                        <?php endif; ?>
                        <?php if (in_array($event['status_key'] ?? '', ['pendingapproval', 'approved', 'rejected'], true)): ?>
                            <div class="dw-record-card__footer">
                                <div class="dw-row-actions">
                                    <button class="dw-button dw-button--ghost" type="button"
                                        data-edit-event="<?= $e($event['id']) ?>"
                                        data-title="<?= $e($event['title'] ?? '') ?>"
                                        data-type="<?= $e($event['type'] ?? '') ?>"
                                        data-date="<?= $e($event['raw_date'] ?? '') ?>"
                                        data-time="<?= $e($event['raw_time'] ?? '') ?>"
                                        data-location="<?= $e($event['location'] ?? '') ?>"
                                        data-description="<?= $e($event['description'] ?? '') ?>"
                                        data-max-attendance="<?= $e($event['max_attendance'] ?? '') ?>"
                                        data-audience="<?= $e($event['audience_value'] ?? 'All divisions') ?>"
                                        data-status="<?= $e($event['status_key'] ?? '') ?>">Edit</button>
                                    <?php if (($event['status_key'] ?? '') === 'rejected'): ?>
                                        <button class="dw-button dw-button--ghost" type="button"
                                            data-delete-event="<?= $e($event['id']) ?>"
                                            data-title="<?= $e($event['title'] ?? '') ?>">Delete</button>
                                    <?php endif; ?>
                                </div>
                                <?php if (($event['status_key'] ?? '') === 'approved'): ?>
                                    <span class="dw-record-card__reference">Editing an approved event sends it back for coordinator approval.</span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
            <div id="zonal-event-empty"<?= count($events) === 0 ? '' : ' hidden' ?>>
                <?php
                $emptyTitle = 'No events match these filters';
                $emptyMessage = 'Try changing the current search or filters.';
                $emptyVisible = true;
                require __DIR__ . '/../partials/divisional/empty-state.view.php';
                ?>
            </div>
        </div>
    </section>
</section>

<div id="zonal-event-modal" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="zonal-event-modal-title" aria-hidden="true"<?= !empty($errors) ? '' : ' hidden' ?>>
    <div class="dw-modal__backdrop" data-modal-close></div>
    <div class="dw-modal__dialog dw-modal__dialog--wide">
        <header class="dw-modal__header">
            <div>
                <p>Zonal secretary action</p>
                <h2 id="zonal-event-modal-title">Create Event</h2>
            </div>
            <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
        </header>
        <div class="dw-modal__body">
            <p class="dw-field--span-2">New events are submitted to the Zonal Coordinator for approval before they appear in the zone programme.</p>
            <form id="zonal-event-form" method="post" action="<?= ROOT ?>/zonalsecretary/events" novalidate>
                <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
                <?php if (!empty($errors['general'])): ?>
                    <div class="dw-alert dw-alert--error" role="alert">
                        <span aria-hidden="true"><?= yn_icon('info') ?></span>
                        <div><strong>Unable to schedule this event</strong><p><?= $e($errors['general']) ?></p></div>
                    </div>
                <?php endif; ?>
                <div id="zonal-event-date-banner" class="dw-alert dw-alert--error" role="alert" hidden>
                    <span aria-hidden="true"><?= yn_icon('info') ?></span>
                    <div><strong>Event date must be in the future</strong><p>Choose a future date and time to continue.</p></div>
                </div>
                <div class="dw-field dw-field--span-2">
                    <label for="zonal-event-title">Event title</label>
                    <input id="zonal-event-title" name="title" type="text" required maxlength="150" autocomplete="off" placeholder="Zone Youth Leadership Forum" value="<?= $e($old['title'] ?? '') ?>">
                    <?php if (!empty($errors['title'])): ?><p class="dw-field-error"><?= $e($errors['title']) ?></p><?php endif; ?>
                </div>
                <div class="dw-field">
                    <label for="zonal-event-date">Date</label>
                    <input id="zonal-event-date" name="event_date" type="date" required value="<?= $e($old['event_date'] ?? '') ?>">
                    <p id="zonal-event-date-error" class="dw-field-error"<?= !empty($errors['event_date']) ? '' : ' hidden' ?>><?= $e($errors['event_date'] ?? 'This date has already passed') ?></p>
                </div>
                <div class="dw-field">
                    <label for="zonal-event-time">Time</label>
                    <input id="zonal-event-time" name="event_time" type="time" required value="<?= $e($old['event_time'] ?? '') ?>">
                    <?php if (!empty($errors['event_time'])): ?><p class="dw-field-error"><?= $e($errors['event_time']) ?></p><?php endif; ?>
                </div>
                <div class="dw-field dw-field--span-2">
                    <label for="zonal-event-location">Location</label>
                    <input id="zonal-event-location" name="location" type="text" required maxlength="255" autocomplete="off" placeholder="Venue or coordinates" value="<?= $e($old['location'] ?? '') ?>">
                    <?php if (!empty($errors['location'])): ?><p class="dw-field-error"><?= $e($errors['location']) ?></p><?php endif; ?>
                </div>
                <div class="dw-field dw-field--span-2">
                    <label for="zonal-event-description">Description (optional)</label>
                    <textarea id="zonal-event-description" name="description" rows="3" maxlength="1000"><?= $e($old['description'] ?? '') ?></textarea>
                    <?php if (!empty($errors['description'])): ?><p class="dw-field-error"><?= $e($errors['description']) ?></p><?php endif; ?>
                </div>
                <div class="dw-field">
                    <label for="zonal-event-max">Maximum attendance (optional)</label>
                    <input id="zonal-event-max" name="max_attendance" type="number" min="1" step="1" value="<?= $e($old['max_attendance'] ?? '') ?>">
                    <?php if (!empty($errors['max_attendance'])): ?><p class="dw-field-error"><?= $e($errors['max_attendance']) ?></p><?php endif; ?>
                </div>
                <div class="dw-field">
                    <label for="zonal-event-type-input">Event type</label>
                    <select id="zonal-event-type-input" name="event_type" required>
                        <option value="">Select type...</option>
                        <?php foreach (['Leadership', 'Training', 'Community Service', 'Workshop', 'Meeting'] as $type): ?>
                            <option<?= ($old['event_type'] ?? '') === $type ? ' selected' : '' ?>><?= $e($type) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (!empty($errors['event_type'])): ?><p class="dw-field-error"><?= $e($errors['event_type']) ?></p><?php endif; ?>
                </div>
                <div class="dw-field">
                    <label for="zonal-event-audience">Notify</label>
                    <select id="zonal-event-audience" name="audience" required>
                        <option value="All divisions"<?= $selected('All divisions') ?>>All divisions and their clubs</option>
                        <?php foreach ($divisions as $divisionName): ?>
                            <option value="<?= $e($divisionName) ?>"<?= $selected($divisionName) ?>><?= $e($divisionName) ?> and its clubs</option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (!empty($errors['audience'])): ?><p class="dw-field-error"><?= $e($errors['audience']) ?></p><?php endif; ?>
                </div>
                <div class="dw-alert dw-alert--error" id="zonal-event-error" role="alert" hidden></div>
            </form>
        </div>
        <footer class="dw-modal__footer">
            <button type="button" class="dw-button dw-button--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="dw-button dw-button--primary" form="zonal-event-form">Create Event</button>
        </footer>
    </div>
</div>



<div id="zonal-event-edit-modal" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="zonal-event-edit-title" aria-hidden="true" hidden>
    <div class="dw-modal__backdrop" data-modal-close></div>
    <div class="dw-modal__dialog dw-modal__dialog--wide">
        <header class="dw-modal__header">
            <div>
                <p>Zonal secretary action</p>
                <h2 id="zonal-event-edit-title">Edit Event</h2>
            </div>
            <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
        </header>
        <div class="dw-modal__body">
            <p id="zonal-event-edit-note" class="dw-field--span-2">Pending events stay pending. Editing an approved event or a rejected event sends it back to the Zonal Coordinator for approval.</p>
            <form id="zonal-event-edit-form" method="post" action="<?= ROOT ?>/zonalsecretary/updateevent" novalidate>
                <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
                <input type="hidden" id="zonal-event-edit-id" name="event_id">
                <div class="dw-field dw-field--span-2">
                    <label for="zonal-event-edit-title-input">Event title</label>
                    <input id="zonal-event-edit-title-input" name="title" type="text" required maxlength="150" autocomplete="off">
                </div>
                <div class="dw-field">
                    <label for="zonal-event-edit-date">Date</label>
                    <input id="zonal-event-edit-date" name="event_date" type="date" required>
                </div>
                <div class="dw-field">
                    <label for="zonal-event-edit-time">Time</label>
                    <input id="zonal-event-edit-time" name="event_time" type="time" required>
                </div>
                <div class="dw-field dw-field--span-2">
                    <label for="zonal-event-edit-location">Location</label>
                    <input id="zonal-event-edit-location" name="location" type="text" required maxlength="255" autocomplete="off">
                </div>
                <div class="dw-field dw-field--span-2">
                    <label for="zonal-event-edit-description">Description (optional)</label>
                    <textarea id="zonal-event-edit-description" name="description" rows="3" maxlength="1000"></textarea>
                </div>
                <div class="dw-field">
                    <label for="zonal-event-edit-max">Maximum attendance (optional)</label>
                    <input id="zonal-event-edit-max" name="max_attendance" type="number" min="1" step="1">
                </div>
                <div class="dw-field">
                    <label for="zonal-event-edit-type">Event type</label>
                    <select id="zonal-event-edit-type" name="event_type" required>
                        <option value="">Select type...</option>
                        <?php foreach (['Leadership', 'Training', 'Community Service', 'Workshop', 'Meeting'] as $type): ?>
                            <option><?= $e($type) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="dw-field">
                    <label for="zonal-event-edit-audience">Notify</label>
                    <select id="zonal-event-edit-audience" name="audience" required>
                        <option value="All divisions">All divisions and their clubs</option>
                        <?php foreach ($divisions as $divisionName): ?>
                            <option value="<?= $e($divisionName) ?>"><?= $e($divisionName) ?> and its clubs</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="dw-alert dw-alert--error" id="zonal-event-edit-error" role="alert" hidden></div>
            </form>
        </div>
        <footer class="dw-modal__footer">
            <button type="button" class="dw-button dw-button--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="dw-button dw-button--primary" form="zonal-event-edit-form">Save changes</button>
        </footer>
    </div>
</div>

<div id="zonal-event-delete-modal" class="dw-modal" role="dialog" aria-modal="true" aria-labelledby="zonal-event-delete-title" aria-hidden="true" hidden>
    <div class="dw-modal__backdrop" data-modal-close></div>
    <div class="dw-modal__dialog">
        <header class="dw-modal__header">
            <div>
                <p>Zonal secretary action</p>
                <h2 id="zonal-event-delete-title">Delete rejected event</h2>
            </div>
            <button type="button" class="dw-modal__close" data-modal-close aria-label="Close"><?= yn_icon('close') ?></button>
        </header>
        <div class="dw-modal__body">
            <p id="zonal-event-delete-name" class="dw-muted-copy dw-field--span-2"></p>
            <form id="zonal-event-delete-form" method="post" action="<?= ROOT ?>/zonalsecretary/deleteevent">
                <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
                <input type="hidden" id="zonal-event-delete-id" name="event_id">
            </form>
        </div>
        <footer class="dw-modal__footer">
            <button type="button" class="dw-button dw-button--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="dw-button dw-button--primary" form="zonal-event-delete-form">Delete event</button>
        </footer>
    </div>
</div>

<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
