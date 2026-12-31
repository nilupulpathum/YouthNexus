
<?php
$e = static fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');

$title = 'Physical Asset Inspections - YouthNexus';
$pageTitle = 'Physical Asset Inspections';
$pageDescription = 'Manage club inspections';
$currentRoute = 'assetinspections';

$flashType = in_array(
    $flash['type'] ?? '',
    ['success', 'error', 'warning'],
    true
) ? $flash['type'] : 'warning';

$pageStyles = [
    ROOT . '/assets/css/divisional-workflows.css',
    ROOT . '/assets/css/asset-inspections.css'
];

$pageScripts = [];
require __DIR__ . '/../layouts/dashboard-start.view.php';
?>

<div class="dw-page asset-inspections">

    <?php if (!empty($flash)): ?>
        <div role="status"
             class="dw-alert dw-alert--<?= $e($flashType) ?>">
            <?= $e($flash['message']) ?>
        </div>
    <?php endif; ?>

    <?php if ($role === 'DivisionalTreasurer'): ?>
        <section class="dw-panel dw-panel--inspection">
        <header class="dw-panel__header"><div><h2>Create inspection</h2></div></header>
        <div class="dw-panel__body">

            <p>
                Select a club and its assigned officers.
            </p>

            <form class="inspection-form inspection-create-form" method="post"
                  action="<?= ROOT ?>/assetinspections/create">

                <input type="hidden"
                       name="csrf_token"
                       value="<?= $e($csrfToken) ?>">

                <label class="dw-field">
                    Club

                    <select name="club_id" required>
                        <option value="">Select a club</option>

                        <?php foreach ($eligibleClubs as $club): ?>
                            <option value="<?= (int) $club->club_id ?>">
                                <?= $e($club->club_name) ?>
                                (<?= $e($club->club_code) ?> - <?= $e($club->status) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label class="dw-field">
                    Club President

                    <select name="president_id">
                        <option value="">
                            Auto-assign
                        </option>

                        <?php foreach ($eligiblePresidents as $person): ?>
                            <option value="<?= (int) $person->user_id ?>" data-club="<?= (int)$person->club_id ?>">
                                <?= $e($person->first_name . ' ' . $person->last_name) ?>
                                - <?= $e($person->club_name) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label class="dw-field">
                    Divisional Coordinator

                    <select name="coordinator_id">
                        <option value="">
                            Auto-assign
                        </option>

                        <?php foreach ($eligibleCoordinators as $person): ?>
                            <option value="<?= (int) $person->user_id ?>">
                                <?= $e($person->first_name . ' ' . $person->last_name) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label class="dw-field">
                    Inspection date

                    <input type="date"
                           name="inspection_date"
                           value="<?= date('Y-m-d') ?>"
                           required>
                </label>

                <label class="dw-field">
                    Original inspection (optional)

                    <select name="original_inspection_id">
                        <option value="">New inspection</option>

                        <?php foreach ($inspections as $inspection): ?>
                            <?php if ($inspection->status === 'ReinspectionRequested'): ?>
                                <option value="<?= (int) $inspection->inspection_id ?>" data-club="<?= (int)$inspection->club_id ?>">
                                    <?= $e($inspection->inspection_reference) ?>
                                    - <?= $e($inspection->club_name) ?>
                                </option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label class="dw-field inspection-reason-field">
                    Reinspection reason

                    <textarea name="reinspection_reason"
                              rows="2"
                              maxlength="2000"></textarea>
                </label>

                <button type="submit" class="dw-button dw-button--primary db-primary-action">
                    <?= yn_icon('plus') ?> Create inspection
                </button>

            </form>


        </div>
    </section>

    <?php endif; ?>


    <section class="dw-panel dw-panel--inspection">
        <header class="dw-panel__header"><div><h2>Your inspections</h2></div></header>
        <div class="dw-panel__body">

        <?php if (empty($inspections)): ?>

            <p>
                No physical asset inspections are currently assigned
                to your account.
            </p>

        <?php else: ?>

            <div class="dw-toolbar inspection-list-tools" hidden>
                <div class="dw-toolbar__search dw-search dw-search--plain">
                    <label class="visually-hidden" for="inspection-search">Search inspections</label>
                    <input id="inspection-search" type="search" placeholder="Reference or club name" aria-controls="inspection-list">
                </div>
                <button class="dw-button dw-button--secondary" type="button" id="inspection-filter-toggle" aria-controls="inspection-filters" aria-expanded="false">Filters<span id="inspection-filter-count" hidden> (1)</span></button>
                <button class="dw-button dw-button--secondary" type="button" id="inspection-reset" hidden><?= str_starts_with((string)$role, 'Divisional') ? 'Reset filters' : 'Clear search and filters' ?></button>
            </div>
            <div class="dw-filter-panel inspection-list-filters" id="inspection-filters" hidden>
                <h3 class="dw-filter-panel__heading">Filter inspections</h3>
                <label class="dw-field">Status<select id="inspection-status-filter" aria-controls="inspection-list"><option value="">All statuses</option><?php foreach (array_unique(array_map(static fn($i)=>$i->status,$inspections)) as $status): ?><option value="<?= $e($status) ?>"><?= $e(preg_replace('/(?<=[a-z])(?=[A-Z])/',' ',$status)) ?></option><?php endforeach; ?></select></label>
            </div>
            <div class="dw-table-wrap inspection-list-wrap" role="region" aria-label="Inspection list, scroll horizontally if needed" tabindex="0">

                <table class="dw-table" id="inspection-list">

                    <thead>
                        <tr>
                            <th>Reference</th>
                            <th>Club</th>
                            <th>Date</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php foreach ($inspections as $inspection): ?>

                            <tr data-inspection-status="<?= $e($inspection->status) ?>">
                                <td>
                                    <?= $e($inspection->inspection_reference) ?>
                                </td>

                                <td>
                                    <?= $e($inspection->club_name) ?>
                                </td>

                                <td>
                                    <?= $e($inspection->inspection_date) ?>
                                </td>

                                <td>
                                    <span class="dw-status dw-status--<?= strtolower(preg_replace('/[^a-z0-9]+/i', '-', (string) $inspection->status)) ?>"><?= $e(preg_replace('/(?<=[a-z])(?=[A-Z])/',' ',$inspection->status)) ?></span>
                                </td>

                                <td>
                                    <a class="dw-button dw-button--ghost" href="<?= ROOT ?>/assetinspections/show/<?= (int) $inspection->inspection_id ?>">
                                        Open inspection
                                    </a>
                                </td>
                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>
            <div id="inspection-no-matches" class="dw-alert" hidden>No inspections match your search or status filter. Clear search and filters to see all inspections.</div>
            <div class="inspection-list-pagination" hidden><button type="button" class="dw-button dw-button--secondary" id="inspection-prev">Previous</button><span id="inspection-page-info" role="status"></span><button type="button" class="dw-button dw-button--secondary" id="inspection-next">Next</button></div>

        <?php endif; ?>


        </div>
    </section>

</div>
<script>
(function () {
    const form = document.querySelector('.inspection-create-form');
    if (form) {
        const club = form.elements.club_id, original = form.elements.original_inspection_id, reason = form.elements.reinspection_reason, president = form.elements.president_id;
        function sync() {
            for (const select of [president,original]) for (const option of select.options) if (option.value) {
                option.disabled = option.dataset.club !== club.value;
                option.hidden = option.disabled;
                if (option.selected && option.disabled) select.value = '';
            }
            const required = original.value !== '';
            reason.closest('label').hidden = !required;
            reason.required = required; reason.disabled = !required;
        }
        club.addEventListener('change',sync); original.addEventListener('change',sync); sync();
    }
    const search = document.getElementById('inspection-search');
    if (!search) return;
    const status = document.getElementById('inspection-status-filter'), rows = Array.from(document.querySelectorAll('[data-inspection-status]'));
    const prev = document.getElementById('inspection-prev'), next = document.getElementById('inspection-next'), info = document.getElementById('inspection-page-info');
    const toggle = document.getElementById('inspection-filter-toggle'), panel = document.getElementById('inspection-filters');
    const reset = document.getElementById('inspection-reset'), filterCount = document.getElementById('inspection-filter-count');
    const empty = document.getElementById('inspection-no-matches');
    toggle.addEventListener('click', () => {
        panel.hidden = !panel.hidden;
        toggle.setAttribute('aria-expanded', String(!panel.hidden));
        if (!panel.hidden) status.focus();
    });
    reset.addEventListener('click', () => { search.value = ''; status.value = ''; page = 0; render(); search.focus(); });
    let page = 0; const size = 10;
    function render() {
        const matching = rows.filter(row => (!status.value || row.dataset.inspectionStatus === status.value) && row.textContent.toLowerCase().includes(search.value.trim().toLowerCase()));
        const pages = Math.max(1,Math.ceil(matching.length/size)); page = Math.max(0,Math.min(page,pages-1));
        const visible = new Set(matching.slice(page*size,(page+1)*size));
        rows.forEach(row => row.hidden = !visible.has(row));
        info.textContent = matching.length ? `Page ${page+1} of ${pages} · ${matching.length} matching inspections` : 'No matching inspections';
        prev.disabled = page === 0; next.disabled = page >= pages-1;
        filterCount.hidden = !status.value;
        reset.hidden = !status.value && !search.value.trim();
        empty.hidden = matching.length !== 0;
    }
    search.addEventListener('input',()=>{page=0;render();}); status.addEventListener('change',()=>{page=0;render();}); prev.addEventListener('click',()=>{page--;render();}); next.addEventListener('click',()=>{page++;render();});
    document.querySelector('.inspection-list-tools').hidden = false;
    document.querySelector('.inspection-list-pagination').hidden = false;
    render();
})();
</script>


<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
