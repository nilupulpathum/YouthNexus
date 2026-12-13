<?php
$e = static fn($v) => htmlspecialchars(
    (string) ($v ?? ''),
    ENT_QUOTES,
    'UTF-8'
);

$inspectionId = (int) $inspection->inspection_id;

$isDraft = $inspection->status === 'Draft';
$snapshotComplete = !empty($inspection->sources_snapshotted_at);
$draftDataLocked = $isDraft && !empty($findings);
$humanize = static fn($value) => preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', (string)$value);
$verificationStates = ['Unchecked'=>'Not inspected','Verified'=>'Fully counted','Partial'=>'Partially counted','Inaccessible'=>'Inaccessible','OnLoan'=>'On loan / not seen','UnderRepair'=>'In repair / not seen'];
$issueLabels = ['LocationMismatch'=>'Unexpected location','OwnershipMismatch'=>'Ownership unclear / other club','SpecificationMismatch'=>'Wrong model or specification','Destroyed'=>'Destroyed or unusable','MultipleLocations'=>'Multiple storage locations','UnrecordedDonation'=>'Donation / acquisition not recorded','DuplicateRecord'=>'Possible duplicate record'];
$checkedCount = count(array_filter($items, static fn($i) => $i->verification_status !== 'Unchecked'));
$latestObservationAction = null;
foreach ($logs as $entry) if (in_array($entry->action_type,['FindingsGenerated','PhysicalObservationsSaved','DiscoveredAssetRecorded','SourceInventorySnapshotted'],true)) $latestObservationAction = $entry->action_type;
$findingsCurrent = $latestObservationAction === 'FindingsGenerated' && $checkedCount === count($items);
$correctiveTypes = ['Recover'=>'Recover missing assets','Repair'=>'Repair / maintenance','RegisterAsset'=>'Register acquisition or donation','VerifyOwnership'=>'Verify ownership or custody','Investigate'=>'Investigate discrepancy','FollowUpInspection'=>'Follow-up inspection','CorrectRecords'=>'Correct inventory records','AdjustCatalogStock'=>'Authorize exact catalogue stock adjustment'];

$canUploadEvidence = (
    ($role === 'DivisionalTreasurer' && $inspection->status === 'Draft')
    || (
        $role === 'ClubPresident'
        && in_array(
            $inspection->status,
            ['UnderPresidentReview', 'ClarificationRequested'],
            true
        )
    )
    || (
        $role === 'DivisionalCoordinator'
        && in_array(
            $inspection->status,
            ['UnderCoordinatorReview', 'Escalated'],
            true
        )
    )
);

$responsesByFinding = [];

foreach ($responses as $response) {
    $responsesByFinding[(int) $response->finding_id][] = $response;
}

// Match the current round, not simply whether a finding has any response.
$presidentRoundToken = $role === 'ClubPresident'
    ? AssetInspectionWorkflowModel::presidentResponseRoundToken($inspection) : '';
$isClarificationRound = $inspection->status === 'ClarificationRequested';
$roundTargets = $isClarificationRound ? AssetInspectionWorkflowModel::clarificationTargets($inspection, $findings, $logs) : array_map(static fn($f)=>(int)$f->finding_id, $findings);
$answeredThisRound = [];
if ($presidentRoundToken !== '') {
    foreach ($findings as $finding) {
        $findingId = (int) $finding->finding_id;
        if (!in_array($findingId, $roundTargets, true)) continue;
        foreach ($responsesByFinding[$findingId] ?? [] as $response) {
            if ((!$isClarificationRound && !(int) $response->is_clarification)
                || ($isClarificationRound && (int) $response->is_clarification === 1
                    && (string) $response->clarification_prompt === (string) $inspection->coordinator_notes)) {
                $answeredThisRound[$findingId] = true;
                break;
            }
        }
    }
}

// Use the same persisted reference in findings, responses and evidence.
$assetName = static fn($item) => ($item->catalog_item_name ?? '') ?: (($item->registration_asset_name_snapshot ?? '') ?: (($item->custom_item_name ?? '') ?: 'Asset #' . (int)($item->inspection_item_id ?? 0)));
$itemsById = [];
$findingsById = [];
$responsesById = [];
$evidenceByFinding = [];
$evidenceByResponse = [];
foreach ($items as $item) $itemsById[(int)$item->inspection_item_id] = $item;
foreach ($findings as $f) $findingsById[(int)$f->finding_id] = $f;
foreach ($responses as $r) $responsesById[(int)$r->response_id] = $r;
$findingLabel = static fn($f) => 'F-' . (int)$f->finding_id . ' · ' . $assetName($f) . ' — ' . $humanize($f->discrepancy_type);
foreach ($evidence as $file) {
    if ($file->lifecycle_status !== 'Active') continue;
    if ($file->finding_id !== null) $evidenceByFinding[(int)$file->finding_id][] = $file;
    if ($file->response_id !== null) $evidenceByResponse[(int)$file->response_id][] = $file;
}

$catalogItems = array_values(array_filter($items, static fn($item) => $item->source_type === 'CatalogStock' && $item->verification_status === 'Verified' && $item->verification_issues === '' && (int)$item->book_quantity > (int)$item->physical_quantity));
$reconciliationSources = array_values(array_filter($items, static fn($item) => in_array($item->source_type,['RegistrationAsset','Discovered'],true) && $item->verification_status === 'Verified' && $item->verification_issues === '' && (int)$item->physical_quantity > 0));

$pendingFindingDecisions = count(array_filter(
    $findings,
    static fn($f) => $f->coordinator_decision === 'Pending'
));

$pendingReconciliations = count(array_filter(
    $items,
    static fn($i) => $i->reconciliation_status === 'ProposedByTreasurer'
));

$findingDecisions = array_map(static fn($f) => $f->coordinator_decision, $findings);
$requiresEscalation = in_array('EscalateToBoard', $findingDecisions, true);
$requiresReinspection = in_array('RequireReinspection', $findingDecisions, true);
$approvedReconciliationTotals = [];
foreach ($items as $item) {
    if ($item->reconciliation_status === 'ApprovedByCoordinator') {
        $targetId = (int) $item->reconciled_with_item_id;
        $approvedReconciliationTotals[$targetId] = ($approvedReconciliationTotals[$targetId] ?? 0) + (int) $item->approved_absorbed_quantity;
    }
}

require_once __DIR__ . '/../../models/AssetInspectionEscalation.php';
$isCoordinator = $role === 'DivisionalCoordinator';
$isZonalReviewer = $role === 'ZonalCoordinator';
$zonalReview = AssetInspectionEscalation::currentReview($logs);

$coordinatorStatusMessage = '';

if ($isCoordinator) {
    switch ($inspection->status) {
        case 'Draft':
            $coordinatorStatusMessage =
                'The Treasurer has not yet submitted this inspection.';
            break;

        case 'UnderPresidentReview':
            $coordinatorStatusMessage =
                'The inspection is currently awaiting the Club President response.';
            break;

        case 'ClarificationRequested':
            $coordinatorStatusMessage =
                'The President has been asked to provide additional clarification.';
            break;

        case 'PresidentResponded':
        case 'PresidentClarified':
            $coordinatorStatusMessage =
                'The President has responded. Open the coordinator review to begin assessing the findings.';
            break;

        case 'UnderCoordinatorReview':
            $coordinatorStatusMessage =
                'Review the findings, resolve reconciliation proposals, and record the final inspection outcome.';
            break;

        case 'Escalated':
            $coordinatorStatusMessage =
                'This inspection has been escalated. A current Zonal Coordinator review is required before closure.';
            break;

        default:
            $coordinatorStatusMessage =
                'Review the inspection details and activity history for the recorded outcome.';
            break;
    }
}

$canFinalizeCoordinatorReview = (
    $isCoordinator
    && $inspection->status === 'UnderCoordinatorReview'
    && $pendingFindingDecisions === 0
    && $pendingReconciliations === 0
);

$title = $e($inspection->inspection_reference) . ' - Physical Asset Inspection';
$pageTitle = $e($inspection->inspection_reference);
$pageDescription = $e($inspection->club_name) . ' - ' . $e($inspection->division_name);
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

    <p>
        <a class="dw-button dw-button--secondary inspection-back-link" href="<?= ROOT ?>/assetinspections">
            <?= $isZonalReviewer ? 'Back to escalations' : 'Back to inspections' ?>
        </a>
    </p>

    <?php if (!empty($flash)): ?>
        <div role="status"
             class="dw-alert dw-alert--<?= $e($flashType) ?>">
            <?= $e($flash['message']) ?>
        </div>
    <?php endif; ?>


    <nav class="inspection-section-nav" aria-label="Inspection sections">
        <a href="#inspection-summary">Summary</a>
        <?php if ($isCoordinator && !$isDraft): ?><a href="#inspection-coordinator">Coordinator review</a><?php endif; ?>
        <?php if ($inspection->status === 'Escalated'): ?><a href="#inspection-zonal-review">Zonal review</a><?php endif; ?>
        <a href="#inspection-observations">Observations</a>
        <a href="#inspection-findings">Findings &amp; responses</a>
        <?php if (array_filter($items, static fn($item) => $item->reconciliation_status !== 'None')): ?><a href="#inspection-reconciliation">Reconciliation</a><?php endif; ?>
        <a href="#inspection-evidence">Evidence</a>
        <?php if ($inspection->status === 'Approved'): ?><a href="#inspection-corrective">Corrective actions</a><?php endif; ?>
        <a href="#inspection-history">Activity</a>
        <a href="<?= ROOT ?>/assetinspections/report/<?= $inspectionId ?>">Print inspection report</a>
    </nav>
    <div class="inspection-stat-grid" aria-label="Inspection progress">
        <div><span>Asset records</span><strong><?= count($items) ?></strong></div>
        <div><span>Assets checked</span><strong><?= $checkedCount ?> / <?= count($items) ?></strong></div>
        <div><span>Findings</span><strong><?= count($findings) ?></strong></div>
        <div><span>Pending decisions</span><strong><?= $pendingFindingDecisions ?></strong></div>
    </div>

    <!-- =====================================================
         INSPECTION SUMMARY
    ====================================================== -->

    <section id="inspection-summary" class="dw-panel dw-panel--inspection">
        <header class="dw-panel__header"><div><h2>Inspection summary</h2></div></header>
        <div class="dw-panel__body">

        <div class="inspection-summary-grid">
        <p>
            <strong>Club:</strong>
            <?= $e($inspection->club_name) ?>
            (<?= $e($inspection->club_code) ?>)
        </p>

        <p>
            <strong>Division:</strong>
            <?= $e($inspection->division_name) ?>
        </p>

        <p>
            <strong>Date:</strong>
            <?= $e($inspection->inspection_date) ?>
        </p>

        <p>
            <strong>Status:</strong>
            <span class="dw-status dw-status--<?= strtolower(preg_replace('/[^a-z0-9]+/i', '-', (string) $inspection->status)) ?>"><?= $e($humanize($inspection->status)) ?></span>
        </p>

        <p><strong>Treasurer:</strong><?= $e($inspection->treasurer_name) ?></p>
        <p><strong>President:</strong><?= $e($inspection->president_name) ?></p>
        <p><strong>Coordinator:</strong><?= $e($inspection->coordinator_name) ?></p>

        <?php if (!empty($inspection->original_inspection_id)): ?>
            <p>
                <strong>Reinspection reason:</strong>
                <?= nl2br($e($inspection->reinspection_reason)) ?>
            </p>
        <?php endif; ?>

        <p>
            <strong>Inventory recorded on:</strong>
            <?= $e($inspection->sources_snapshotted_at ?: 'Not completed') ?>
        </p>

        <?php if (!empty($inspection->coordinator_notes)): ?>
            <p>
                <strong>Coordinator notes:</strong>
                <?= nl2br($e($inspection->coordinator_notes)) ?>
            </p>
        <?php endif; ?>


        </div>
        <?php if ($role === 'DivisionalTreasurer' && $isDraft): ?>
            <details class="inspection-disclosure"><summary>Cancel this draft</summary>
            <form class="inspection-form" method="post"
                  action="<?= ROOT ?>/assetinspections/cancel/<?= $inspectionId ?>">

                <input type="hidden"
                       name="csrf_token"
                       value="<?= $e($csrfToken) ?>">

                <label class="dw-field">
                    Reason for cancellation

                    <input name="reason"
                           required
                           maxlength="1000">
                </label>

                <button type="submit" class="dw-button dw-button--secondary">
                    Cancel inspection
                </button>

            </form>
            </details>
        <?php endif; ?>


        <?php if ($role === 'DivisionalTreasurer' && $isDraft && empty($inspection->sources_snapshotted_at)): ?>

            <form class="inspection-form" method="post"
                  action="<?= ROOT ?>/assetinspections/snapshot/<?= $inspectionId ?>">

                <input type="hidden"
                       name="csrf_token"
                       value="<?= $e($csrfToken) ?>">

                <button type="submit" class="dw-button dw-button--primary">
                    Record inventory
                </button>

            </form>

        <?php endif; ?>


        </div>
    </section>


    <?php if ($isCoordinator && !$isDraft): ?>

    <!-- COORDINATOR WORKFLOW OVERVIEW -->

    <section id="inspection-coordinator" class="dw-panel dw-panel--inspection">
        <header class="dw-panel__header"><div><h2>Coordinator review</h2></div></header>
        <div class="dw-panel__body">

        <p>
            <?= $e($coordinatorStatusMessage) ?>
        </p>

        <div class="inspection-actions">

            <div>
                <strong>Inspection status</strong>
                <p><span class="dw-status dw-status--<?= strtolower(preg_replace('/[^a-z0-9]+/i', '-', (string) $inspection->status)) ?>"><?= $e($humanize($inspection->status)) ?></span></p>
            </div>

            <div>
                <strong>Pending finding decisions</strong>
                <p><?= $pendingFindingDecisions ?></p>
            </div>

            <div>
                <strong>Pending reconciliation proposals</strong>
                <p><?= $pendingReconciliations ?></p>
            </div>

        </div>

        <?php if (in_array(
            $inspection->status,
            ['PresidentResponded', 'PresidentClarified'],
            true
        )): ?>

            <p>
                The President has submitted a response.
                You can now open the coordinator review.
            </p>

        <?php elseif ($inspection->status === 'UnderCoordinatorReview'): ?>

            <?php if ($pendingFindingDecisions > 0): ?>

                <div class="dw-alert dw-alert--warning">
                    There are <?= $pendingFindingDecisions ?>
                    finding decision(s) awaiting review.
                </div>

            <?php endif; ?>

            <?php if ($pendingReconciliations > 0): ?>

                <div class="dw-alert dw-alert--warning">
                    There are <?= $pendingReconciliations ?>
                    reconciliation proposal(s) awaiting a decision.
                </div>

            <?php endif; ?>

            <?php if ($canFinalizeCoordinatorReview): ?>

                <div class="dw-alert">
                    All finding decisions and reconciliation proposals
                    have been addressed. You can record the final outcome.
                </div>

            <?php endif; ?>

        <?php elseif ($inspection->status === 'Escalated'): ?>

            <div class="dw-alert dw-alert--warning">
                This inspection requires an escalation outcome.
                Review the available information before recording the decision.
            </div>

        <?php endif; ?>


        </div>
    </section>

<?php endif; ?>

    <!-- =====================================================
         PHYSICAL ASSET OBSERVATIONS
    ====================================================== -->

    <section id="inspection-observations" class="dw-panel dw-panel--inspection">
        <header class="dw-panel__header"><div><h2>Physical asset observations</h2></div></header>
        <div class="dw-panel__body">

        <?php if (!$items): ?>
            <p>
                No source assets were found in the snapshot.
                Add a discovered asset if one is physically present.
            </p>
        <?php endif; ?>

        <?php if ($role === 'DivisionalTreasurer' && $isDraft && !$draftDataLocked): ?>
        <p class="inspection-hint">Count all units found, including extras. Match the condition total to the count. Select the appropriate verification status for assets you cannot inspect. High and critical findings require evidence.</p>
        <?php endif; ?>
        <?php if ($draftDataLocked): ?>
            <div class="dw-alert dw-alert--warning">
                <span>
                    <strong>Observations are locked:</strong>
                    Findings have been generated. Review them before submitting. You may reset draft findings if they have no finding-linked evidence or reconciliation history.
                </span>
            </div>
            <?php if ($role === 'DivisionalTreasurer'): ?>
            <form method="post" action="<?= ROOT ?>/assetinspections/resetfindings/<?= $inspectionId ?>" onsubmit="return confirm('Reset draft findings? Previous findings will be preserved in the action log.');">
                <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>"><button class="dw-button dw-button--secondary" type="submit">Edit observations (reset findings)</button>
            </form>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($role === 'DivisionalTreasurer' && $isDraft && $snapshotComplete && $items && !$draftDataLocked): ?>
            <?php foreach ($items as $item): ?>
            <form id="inspection-item-form-<?= (int)$item->inspection_item_id ?>" class="inspection-observations-form" method="post" action="<?= ROOT ?>/assetinspections/saveobservations/<?= $inspectionId ?>">
              <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
            </form>
            <?php endforeach; ?>
            <p class="inspection-hint">Save each asset after entering its details.</p>
        <?php endif; ?>

        <div class="inspection-observation-wrap">

            <table class="dw-table inspection-observation-cards">

                <thead>
                    <tr>
                        <th>Asset</th>
                        <th>Source</th>
                        <th>Verification</th>
                        <th>Book qty</th>
                        <th>Physical qty</th>
                        <th>Difference</th>
                        <th>Excellent</th>
                        <th>Good</th>
                        <th>Fair</th>
                        <th>Poor</th>
                        <th>Location</th>
                        <th>Custodian</th>
                        <th>Notes</th>
                        <th>Verification issues</th>
                        <th>Location breakdown and identifiers</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>

                    <?php foreach ($items as $item): ?>

                        <?php
                        $name = $item->catalog_item_name
                            ?: ($item->registration_asset_name_snapshot ?: $item->custom_item_name);

                        $id = (int) $item->inspection_item_id;
                        $retained = $restoredObservations[$id] ?? [];
                        if ($retained && $role === 'DivisionalTreasurer' && $isDraft && $snapshotComplete && !$draftDataLocked) {
                            $item = clone $item;
                            foreach ($retained as $field => $value) {
                                if ($field === 'verification_issues') $item->$field = implode(',', $value);
                                elseif ($field !== 'verification_status' || isset($verificationStates[$value])) $item->$field = $value;
                            }
                        }
                        ?>

                        <tr id="inspection-item-<?= $id ?>" data-book="<?= (int) $item->book_quantity ?>" data-item="<?= $id ?>" data-source="<?= $e($item->source_type) ?>" data-restored="<?= $retained ? 1 : 0 ?>">

                            <td data-label="Asset" class="inspection-asset-name"><?= $e($name) ?></td>
                            <td data-label="Source"><?= $e($humanize($item->source_type)) ?><?php if (!empty($item->acquisition_id)): ?> · #<?= (int)$item->acquisition_id ?><?php endif; ?></td>
                            <td data-label="Verification">
                                <?php if ($role === 'DivisionalTreasurer' && $isDraft && $snapshotComplete && !$draftDataLocked): ?>
                                <select form="inspection-item-form-<?= $id ?>" name="items[<?= $id ?>][verification_status]" aria-label="Verification of <?= $e($name) ?>" required>
                                    <?php foreach ($verificationStates as $state => $label): ?><option value="<?= $e($state) ?>" <?= $item->verification_status === $state ? 'selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
                                </select>
                                <?php else: ?><?= $e($item->verification_status === 'Unchecked' && !$isDraft ? 'Legacy / not explicitly recorded' : $verificationStates[$item->verification_status]) ?><?php endif; ?>
                            </td>
                            <td data-label="Recorded quantity" class="inspection-quantity"><?= (int) $item->book_quantity ?></td>


                            <?php if ($role === 'DivisionalTreasurer' && $isDraft && $snapshotComplete && !$draftDataLocked): ?>

                                <?php foreach (['physical_quantity', 'qty_excellent', 'qty_good', 'qty_fair', 'qty_poor'] as $field): ?>

                                    <td data-label="<?= $e($field === 'physical_quantity' ? 'Physically counted' : ucfirst(substr($field,4))) ?>">
                                        <input type="number" aria-label="<?= $e(($field === 'physical_quantity' ? 'Physically counted' : ucfirst(substr($field,4))) . ' - ' . $name) ?>"
                                               min="0" step="1" max="2147483647" required
                                               form="inspection-item-form-<?= $id ?>" name="items[<?= $id ?>][<?= $field ?>]"
                                               value="<?= $e($item->$field) ?>">
                                    </td>
                                    <?php if ($field === 'physical_quantity'): ?>
                                        <td data-label="Difference" class="inspection-difference" aria-live="polite">—</td>
                                    <?php endif; ?>

                                <?php endforeach; ?>

                                <td data-label="Location / last known location">
                                    <input form="inspection-item-form-<?= $id ?>" name="items[<?= $id ?>][storage_location]" aria-label="Location of <?= $e($name) ?>"
                                           value="<?= $e($item->storage_location) ?>" maxlength="150">
                                </td>

                                <td data-label="Custodian">
                                    <input form="inspection-item-form-<?= $id ?>" name="items[<?= $id ?>][custodian_name]" aria-label="Custodian of <?= $e($name) ?>"
                                           value="<?= $e($item->custodian_name) ?>"
                                           maxlength="100">
                                </td>

                                <td data-label="Observation notes / explanation" class="inspection-wide-field">
                                    <textarea form="inspection-item-form-<?= $id ?>" name="items[<?= $id ?>][treasurer_notes]" rows="2" aria-label="Notes for <?= $e($name) ?>"><?= $e($item->treasurer_notes) ?></textarea>
                                </td>
                                <td data-label="Verification issues" class="inspection-wide-field">
                                    <details class="inspection-disclosure"><summary>Record location, ownership or condition exceptions</summary>
                                    <div class="inspection-checkbox-grid">
                                    <?php foreach ($issueLabels as $issue=>$label): ?>
                                        <label><input type="checkbox" form="inspection-item-form-<?= $id ?>" name="items[<?= $id ?>][verification_issues][]" value="<?= $e($issue) ?>" <?= in_array($issue,explode(',',(string)$item->verification_issues),true) ? 'checked' : '' ?>> <?= $e($label) ?></label>
                                    <?php endforeach; ?>
                                    </div></details>
                                </td>
                                <td data-label="Location breakdown and unique asset identifiers" class="inspection-wide-field">
                                    <details class="inspection-disclosure" <?= $item->location_breakdown || $item->observed_asset_tags ? 'open' : '' ?>><summary>Optional: item counts by location and unique asset tags</summary>
                                      <label class="dw-field">Location quantities (one per line, e.g. Main hall | 2)<textarea form="inspection-item-form-<?= $id ?>" name="items[<?= $id ?>][location_breakdown]" rows="3" maxlength="4000"><?= $e($item->location_breakdown) ?></textarea></label>
                                      <label class="dw-field">Unique asset tags or qualified serial identifiers (one per line)<textarea form="inspection-item-form-<?= $id ?>" name="items[<?= $id ?>][observed_asset_tags]" rows="3" maxlength="8000"><?= $e($item->observed_asset_tags) ?></textarea></label>
                                      <p class="inspection-hint">Only enter identifiers for units actually seen. The same unique identifier cannot be counted twice in this inspection.</p>
                                    </details>
                                </td>
                                <td data-label="Save this asset" class="inspection-wide-field">
                                    <div class="inspection-validation" id="observation-validation-<?= $id ?>" aria-live="polite"></div>
                                    <?php if ($retained): ?><p class="inspection-hint">Your unsaved inputs have been restored. Correct the error and save again.</p><?php endif; ?>
                                    <?php if ($retained && !empty($flash) && $flashType === 'error'): ?><p class="inspection-validation-error" role="alert"><?= $e($flash['message']) ?></p><?php endif; ?>
                                    <button form="inspection-item-form-<?= $id ?>" type="submit" class="dw-button dw-button--primary">Save observation</button></td>

                            <?php else: ?>

                                <td data-label="Physically counted" class="inspection-quantity"><?= (int) $item->physical_quantity ?></td>
                                <td data-label="Difference"><?= $item->verification_status === 'Verified' ? sprintf('%+d', (int)$item->physical_quantity - (int)$item->book_quantity) : 'Not confirmed' ?></td>
                                <td data-label="Excellent"><?= (int) $item->qty_excellent ?></td>
                                <td data-label="Good"><?= (int) $item->qty_good ?></td>
                                <td data-label="Fair"><?= (int) $item->qty_fair ?></td>
                                <td data-label="Poor"><?= (int) $item->qty_poor ?></td>
                                <td data-label="Location"><?= $e($item->storage_location ?: '—') ?></td>
                                <td data-label="Custodian"><?= $e($item->custodian_name ?: '—') ?></td>
                                <?php if (trim((string)$item->treasurer_notes) !== ''): ?><td data-label="Observation notes" class="inspection-wide-field"><?= nl2br($e($item->treasurer_notes)) ?></td><?php endif; ?>
                                <?php if (!empty($item->verification_issues)): ?><td data-label="Verification issues" class="inspection-wide-field"><?= $e($humanize($item->verification_issues)) ?></td><?php endif; ?>
                                <?php if (trim((string)$item->location_breakdown . (string)$item->observed_asset_tags) !== ''): ?><td data-label="Location breakdown and asset tags" class="inspection-wide-field"><?= nl2br($e(trim((string)$item->location_breakdown . "\n" . (string)$item->observed_asset_tags))) ?></td><?php endif; ?>
                                
                            <?php endif; ?>

                        </tr>

                    <?php endforeach; ?>

                </tbody>

            </table>

        </div>


        <?php if ($role === 'DivisionalTreasurer' && $isDraft && $snapshotComplete): ?>




            <p><a class="dw-button dw-button--secondary" href="#inspection-evidence">Attach or manage evidence</a></p>

            <?php if (!$draftDataLocked): ?>

                <!-- DISCOVERED ASSETS -->

                <details class="inspection-disclosure"><summary>Add discovered / unregistered asset</summary>
                <p>Use this form only for assets not already listed. Include extra units of listed assets in their physical count.</p>

                <form class="inspection-form" method="post"
                      action="<?= ROOT ?>/assetinspections/adddiscovered/<?= $inspectionId ?>">

                    <input type="hidden"
                           name="csrf_token"
                           value="<?= $e($csrfToken) ?>">

                    <label class="dw-field">
                        Asset name
                        <input name="custom_item_name"
                               required
                               maxlength="200">
                    </label>

                    <label class="dw-field">
                        Physical quantity
                        <input type="number"
                               name="physical_quantity"
                               min="1"
                               required>
                    </label>

                    <label class="dw-field">
                        Excellent
                        <input type="number"
                               name="qty_excellent"
                               min="0"
                               value="0"
                               required>
                    </label>

                    <label class="dw-field">
                        Good
                        <input type="number"
                               name="qty_good"
                               min="0"
                               value="0"
                               required>
                    </label>

                    <label class="dw-field">
                        Fair
                        <input type="number"
                               name="qty_fair"
                               min="0"
                               value="0"
                               required>
                    </label>

                    <label class="dw-field">
                        Poor
                        <input type="number"
                               name="qty_poor"
                               min="0"
                               value="0"
                               required>
                    </label>

                    <label class="dw-field">
                        Location
                        <input name="storage_location"
                               required
                               maxlength="150">
                    </label>

                    <label class="dw-field">
                        Custodian
                        <input name="custodian_name"
                               maxlength="100">
                    </label>

                    <label class="dw-field">
                        Origin / ownership / acquisition notes (required)
                        <textarea name="treasurer_notes" required rows="2" maxlength="4000"></textarea>
                    </label>

                    <button type="submit" class="dw-button dw-button--primary">
                        Add discovered asset
                    </button>
                </form>
                </details>


                <!-- RECONCILIATION PROPOSAL -->

                <?php if ($catalogItems && $reconciliationSources): ?>
                <details class="inspection-disclosure"><summary>Reconciliation proposal</summary>

                <p>
                    A proposal is only an inspection finding;
                    it never changes operational stock.
                </p>

                <form class="inspection-form" method="post"
                      action="<?= ROOT ?>/assetinspections/reconcilepropose/<?= $inspectionId ?>">

                    <input type="hidden"
                           name="csrf_token"
                           value="<?= $e($csrfToken) ?>">

                    <label class="dw-field">
                        Registration / discovered item

                        <select name="source_item_id" required>
                            <option value="">Select source item</option>

                            <?php foreach ($reconciliationSources as $item): ?>

                                <?php if (in_array($item->source_type, ['RegistrationAsset', 'Discovered'], true)): ?>

                                    <option value="<?= (int) $item->inspection_item_id ?>">
                                        <?= $e($item->registration_asset_name_snapshot ?: $item->custom_item_name) ?>
                                    </option>

                                <?php endif; ?>

                            <?php endforeach; ?>

                        </select>
                    </label>

                    <label class="dw-field">
                        Catalogue shortage to reconcile

                        <select name="target_item_id" required>
                            <option value="">Select catalogue item</option>

                            <?php foreach ($catalogItems as $item): ?>

                                <option value="<?= (int) $item->inspection_item_id ?>">
                                    <?= $e($item->catalog_item_name) ?>
                                    (shortage <?= max(0, (int) $item->book_quantity - (int) $item->physical_quantity) ?>)
                                </option>

                            <?php endforeach; ?>

                        </select>
                    </label>

                    <label class="dw-field">
                        Quantity
                        <input type="number"
                               name="quantity"
                               min="1"
                               required>
                    </label>

                    <button type="submit" class="dw-button dw-button--primary">
                        Submit proposal
                    </button>
                </form>
                </details>
                <?php endif; ?>
            <?php endif; ?>
            <?php foreach ($items as $item): if ($item->reconciliation_status !== 'ProposedByTreasurer') continue; ?>
                <form class="inspection-inline-form" method="post" action="<?= ROOT ?>/assetinspections/reconcilewithdraw/<?= $inspectionId ?>">
                    <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>"><input type="hidden" name="source_item_id" value="<?= (int)$item->inspection_item_id ?>">
                    <span>Pending reconciliation: <?= $e($item->registration_asset_name_snapshot ?: $item->custom_item_name) ?></span><button class="dw-button dw-button--secondary" type="submit">Withdraw proposal</button>
                </form>
            <?php endforeach; ?>


            <!-- INSPECTION SUBMISSION ACTIONS -->

            <div class="inspection-submit-actions">

                <?php if (!$findings): ?>

                    <form class="inspection-form" method="post"
                          action="<?= ROOT ?>/assetinspections/generatefindings/<?= $inspectionId ?>">

                        <input type="hidden"
                               name="csrf_token"
                               value="<?= $e($csrfToken) ?>">

                        <?php if (!$items): ?><label class="inspection-check"><input type="checkbox" name="confirm_empty" value="1" required> I physically verified that this club holds no assets.</label><?php endif; ?>
                        <button type="submit" class="dw-button dw-button--secondary">
                            Generate findings for review
                        </button>

                    </form>

                <?php endif; ?>


                <form class="inspection-form" method="post"
                      action="<?= ROOT ?>/assetinspections/submit/<?= $inspectionId ?>"
                      onsubmit="return confirm('Submit this inspection to the Club President? Observations will become immutable.');">

                    <input type="hidden"
                           name="csrf_token"
                           value="<?= $e($csrfToken) ?>">

                    <button type="submit" class="dw-button dw-button--primary" <?= $findingsCurrent ? '' : 'disabled' ?>>
                        Submit inspection to President
                    </button>

                </form>

            </div>
            <?php if (!$findingsCurrent): ?><p class="inspection-hint">Save observations and generate findings before submission. If draft findings predate this update, reset them and explicitly verify each asset.</p><?php endif; ?>
        <?php endif; ?>
        </div>
    </section>

    <!-- =====================================================
         FINDINGS AND RESPONSES
    ====================================================== -->

    <section id="inspection-findings" class="dw-panel dw-panel--inspection">
        <header class="dw-panel__header"><div><h2>Findings and responses</h2></div></header>
        <div class="dw-panel__body">

        <?php if ($presidentRoundToken !== '' && $findings): ?>
            <div class="dw-alert dw-alert--warning" role="status">
                <strong><?= count($answeredThisRound) ?> of <?= count($roundTargets) ?> findings answered in this round.</strong>
                <p><?= count($roundTargets) - count($answeredThisRound) ?> remaining. The inspection is forwarded automatically after the final response.</p>
                <?php if ($isClarificationRound): ?>
                    <strong>Current Coordinator clarification request</strong>
                    <p><?= nl2br($e($inspection->coordinator_notes)) ?></p>
                    <p>Respond only to the selected findings in this clarification round. Earlier responses remain in the history.</p>
                <?php endif; ?>
            </div>
        <?php elseif ($role === 'ClubPresident' && in_array($inspection->status, ['PresidentResponded', 'PresidentClarified'], true)): ?>
            <div class="dw-alert dw-alert--success" role="status">
                Your <?= $inspection->status === 'PresidentClarified' ? 'clarifications' : 'review' ?> are complete. Awaiting Coordinator review.
            </div>
        <?php endif; ?>

        <?php if (!$findings): ?>

            <p>
                <?= $findingsCurrent ? 'No discrepancies were found in the saved observations.' : 'Findings have not yet been generated from complete observations.' ?>
            </p>

        <?php endif; ?>


        <?php foreach ($findings as $finding): ?>

            <article id="finding-<?= (int)$finding->finding_id ?>" class="finding-card<?= $isCoordinator ? ' finding-card--coordinator' : '' ?>">

                <header class="finding-card__header">
                    <div class="finding-card__title">
                        <h3><?= $e($findingLabel($finding)) ?></h3>
                        <span class="dw-status finding-severity finding-severity--<?= strtolower(preg_replace('/[^a-z0-9]+/i', '-', (string) $finding->severity)) ?>">
                            <?= $e($finding->severity) ?>
                        </span>
                    </div>
                    <span class="dw-status finding-decision finding-decision--<?= strtolower(preg_replace('/[^a-z0-9]+/i', '-', (string) $finding->coordinator_decision)) ?>">
                        <?= $e($humanize($finding->coordinator_decision)) ?>
                    </span>
                </header>

                <div class="finding-card__body">
                    <p class="finding-card__description">
                        <?= nl2br($e($finding->system_notes)) ?>
                    </p>

                    <div class="inspection-finding-links">
                        <?php $linkedFiles = $evidenceByFinding[(int)$finding->finding_id] ?? []; ?>
                        <?php foreach ($linkedFiles as $linkedFile): ?>
                            <a href="#evidence-<?= (int)$linkedFile->evidence_id ?>"><?= $e($linkedFile->file_name) ?><?= $linkedFile->response_id !== null ? ' (response)' : '' ?></a>
                        <?php endforeach; ?>
                        <?php if (!$linkedFiles): ?><span>No directly linked evidence</span><?php endif; ?>
                        <?php if ($canUploadEvidence): ?><a class="inspection-attach-link" href="#inspection-evidence-upload" data-evidence-target="finding:<?= (int)$finding->finding_id ?>">Attach evidence</a><?php endif; ?>
                    </div>
                <?php if (!empty($finding->coordinator_decision_notes)): ?>

                    <div class="finding-card__decision-notes">
                        <strong>Coordinator decision notes</strong>
                        <p><?= nl2br($e($finding->coordinator_decision_notes)) ?></p>
                    </div>

                <?php endif; ?>


                <!-- PRESIDENT RESPONSES -->

                <?php foreach (($responsesByFinding[(int) $finding->finding_id] ?? []) as $response): ?>

                    <div class="inspection-response" id="response-<?= (int)$response->response_id ?>">

                        <strong>
                            <?= $e($response->president_name) ?>
                             | Response R-<?= (int)$response->response_id ?> · Round <?= (int) $response->response_round ?>
                            <?= $response->is_clarification ? '  |  Clarification' : '' ?>
                        </strong>

                        <p>
                            <?= nl2br($e($response->explanation)) ?>
                        </p>

                        <?php foreach (($evidenceByResponse[(int)$response->response_id] ?? []) as $linkedFile): ?>
                            <p><a href="#evidence-<?= (int)$linkedFile->evidence_id ?>"><?= $e($linkedFile->file_name) ?></a></p>
                        <?php endforeach; ?>
                        <?php if ($response->clarification_prompt): ?>

                            <p>
                                <strong>Clarification requested:</strong>
                                <?= nl2br($e($response->clarification_prompt)) ?>
                            </p>

                        <?php endif; ?>


                        <?php if (
                            $role === 'ClubPresident'
                            && (int) $response->president_id === (int) ($_SESSION['user_id'] ?? 0)
                            && in_array($inspection->status, ['UnderPresidentReview', 'ClarificationRequested', 'PresidentResponded', 'PresidentClarified'], true)
                        ): ?>

                            <form class="evidence-form inspection-form inspection-president-form" method="post"
                                  enctype="multipart/form-data"
                                  action="<?= ROOT ?>/assetinspections/evidence/<?= $inspectionId ?>">

                                <input type="hidden"
                                       name="csrf_token"
                                       value="<?= $e($csrfToken) ?>">

                                <input type="hidden"
                                       name="finding_id"
                                       value="<?= (int) $finding->finding_id ?>">

                                <input type="hidden"
                                       name="response_id"
                                       value="<?= (int) $response->response_id ?>">

                                <label class="dw-field">
                                    Evidence file
                                    <input type="file"
                                           name="evidence"
                                           accept=".jpg,.jpeg,.png,.pdf"
                                           required>
                                </label>

                                <label class="dw-field">
                                    Caption
                                    <input name="caption"
                                           maxlength="255">
                                </label>

                                <button type="submit" class="dw-button dw-button--primary">
                                    Attach evidence to this response
                                </button>

                            </form>

                        <?php endif; ?>

                    </div>

                <?php endforeach; ?>


                <!-- PRESIDENT RESPONSE FORM -->

                <?php if ($presidentRoundToken !== '' && in_array((int)$finding->finding_id, $roundTargets, true) && empty($answeredThisRound[(int) $finding->finding_id])): ?>

                    <form class="evidence-form inspection-form inspection-president-form" method="post"
                          enctype="multipart/form-data"
                          action="<?= ROOT ?>/assetinspections/respond/<?= $inspectionId ?>">

                        <input type="hidden"
                               name="csrf_token"
                               value="<?= $e($csrfToken) ?>">

                        <input type="hidden"
                               name="finding_id"
                               value="<?= (int) $finding->finding_id ?>">
                        <input type="hidden" name="response_round_token" value="<?= $e($presidentRoundToken) ?>">

                        <label class="dw-field inspection-president-explanation">
                            <?= $isClarificationRound ? 'Your clarification' : 'Your explanation' ?>

                            <textarea name="explanation"
                                      rows="3"
                                      minlength="10"
                                      required></textarea>
                        </label>

                        <label class="dw-field">
                            Supporting evidence (optional)

                            <input type="file"
                                   name="evidence"
                                   accept=".jpg,.jpeg,.png,.pdf">
                        </label>

                        <label class="dw-field">
                            Evidence caption

                            <input name="caption"
                                   maxlength="255">
                        </label>

                        <button type="submit" class="dw-button dw-button--primary">
                            <?= $isClarificationRound ? 'Submit clarification' : 'Submit response' ?>
                        </button>

                    </form>

                <?php elseif ($presidentRoundToken !== '' && !empty($answeredThisRound[(int) $finding->finding_id])): ?>
                    <p class="inspection-hint"><strong>Response submitted for this round.</strong> You can review it above.</p>
                <?php elseif ($presidentRoundToken !== '' && $isClarificationRound): ?>
                    <p class="inspection-hint">No additional response requested for this finding.</p>
                <?php endif; ?>


                <!-- COORDINATOR FINDING DECISION -->

                <?php if (
                    $role === 'DivisionalCoordinator'
                    && in_array($inspection->status, ['UnderCoordinatorReview', 'Escalated'], true)
                    && $finding->coordinator_decision === 'Pending'
                ): ?>

                    <form class="inspection-form" method="post"
                          action="<?= ROOT ?>/assetinspections/decide/<?= $inspectionId ?>">

                        <input type="hidden"
                               name="csrf_token"
                               value="<?= $e($csrfToken) ?>">

                        <input type="hidden"
                               name="finding_id"
                               value="<?= (int) $finding->finding_id ?>">

                        <label class="dw-field">
                            Decision

                            <select name="decision" required>
                                <option value="">Select decision</option>
                                <option value="AcceptExplanation">Accept explanation</option>
                                <option value="Dismissed">Dismiss finding</option>
                                <option value="RequireReinspection">Require reinspection</option>
                                <option value="EscalateToBoard">Escalate for zonal review</option>
                            </select>
                        </label>

                        <label class="dw-field">
                            Decision notes

                            <textarea name="notes"
                                      rows="2"
                                      required></textarea>
                        </label>

                        <button type="submit" class="dw-button dw-button--primary">
                            Record decision
                        </button>

                    </form>

                <?php endif; ?>

                </div><!-- /.finding-card__body -->
            </article>

        <?php endforeach; ?>


        <!-- PRESIDENT CONFIRMATION -->

        <?php if ($role === 'ClubPresident' && $inspection->status === 'UnderPresidentReview' && !$findings): ?>

            <form class="inspection-form" method="post"
                  action="<?= ROOT ?>/assetinspections/confirmno/<?= $inspectionId ?>">

                <input type="hidden"
                       name="csrf_token"
                       value="<?= $e($csrfToken) ?>">

                <button type="submit" class="dw-button dw-button--primary">
                    Confirm no discrepancies and forward for review
                </button>

            </form>

        <?php endif; ?>


        <!-- COORDINATOR REVIEW -->

        <?php if ($role === 'DivisionalCoordinator' && in_array($inspection->status, ['PresidentResponded', 'PresidentClarified'], true)): ?>

            <form class="inspection-form" method="post"
                  action="<?= ROOT ?>/assetinspections/review/<?= $inspectionId ?>">

                <input type="hidden"
                       name="csrf_token"
                       value="<?= $e($csrfToken) ?>">

                <button type="submit" class="dw-button dw-button--primary">
                    Open coordinator review
                </button>

            </form>

        <?php endif; ?>


        <!-- FINAL INSPECTION OUTCOME -->

        <?php if (
            $role === 'DivisionalCoordinator'
            && $inspection->status === 'UnderCoordinatorReview'
            && $pendingFindingDecisions === 0
            && $pendingReconciliations === 0
        ): ?>

            <form class="inspection-form" method="post"
                  action="<?= ROOT ?>/assetinspections/finalize/<?= $inspectionId ?>">

                <input type="hidden"
                       name="csrf_token"
                       value="<?= $e($csrfToken) ?>">

                <label class="dw-field">
                    Overall inspection outcome
                    <?php if ($requiresEscalation): ?>
                        <span class="inspection-hint">A finding requires zonal escalation.</span>
                    <?php elseif ($requiresReinspection): ?>
                        <span class="inspection-hint">A finding requires reinspection; approval is unavailable.</span>
                    <?php endif; ?>

                    <select name="outcome" required>
                        <option value="">Select outcome</option>
                        <?php if (!$requiresEscalation && !$requiresReinspection): ?>
                            <option value="approve">Approve inspection</option>
                        <?php endif; ?>
                        <?php if (!$requiresEscalation): ?>
                            <option value="reinspection">Request reinspection</option>
                        <?php endif; ?>
                        <option value="escalate">Escalate for zonal review</option>
                    </select>
                </label>

                <label class="dw-field">
                    Final coordinator notes

                    <textarea name="notes"
                              rows="3"
                              required></textarea>
                </label>

                <button type="submit" class="dw-button dw-button--primary">
                    Finalise coordinator review
                </button>

            </form>

        <?php endif; ?>


        <!-- CLARIFICATION REQUEST -->

        <?php if (
            $role === 'DivisionalCoordinator'
            && $inspection->status === 'UnderCoordinatorReview'
            && $findings
            && $pendingFindingDecisions > 0
        ): ?>

            <form class="inspection-form inspection-clarification-form" method="post"
                  action="<?= ROOT ?>/assetinspections/clarification/<?= $inspectionId ?>">

                <input type="hidden"
                       name="csrf_token"
                       value="<?= $e($csrfToken) ?>">

                <fieldset class="inspection-clarification-targets">
                    <legend>Select pending findings requiring clarification</legend>
                    <?php foreach ($findings as $targetFinding): ?>
                        <?php if ($targetFinding->coordinator_decision !== 'Pending') continue; ?>
                        <label class="inspection-target-option"><input type="checkbox" name="finding_ids[]" value="<?= (int)$targetFinding->finding_id ?>"> <span><?= $e($findingLabel($targetFinding)) ?> · <?= $e($targetFinding->severity) ?></span></label>
                    <?php endforeach; ?>
                </fieldset>
                <label class="dw-field inspection-full-field">
                    Clarification request
                    <textarea name="prompt" rows="3" minlength="10" maxlength="4000" required></textarea>
                </label>

                <button type="submit" class="dw-button dw-button--primary">
                    Request clarification from President
                </button>

            </form>

        <?php endif; ?>


        <!-- ESCALATION OUTCOME -->

        <?php if ($isCoordinator && $inspection->status === 'Escalated' && ($pendingFindingDecisions > 0 || $pendingReconciliations > 0)): ?>
            <p class="inspection-hint">Complete all pending finding decisions and reconciliation proposals before recording the escalation outcome.</p>
        <?php elseif ($isCoordinator && $inspection->status === 'Escalated' && !$zonalReview): ?>
            <p class="inspection-hint">Awaiting a current zonal review. Adding or changing evidence after review requires another review.</p>
        <?php elseif ($isCoordinator && $inspection->status === 'Escalated'): ?>

            <form class="inspection-form" method="post"
                  action="<?= ROOT ?>/assetinspections/resolveescalation/<?= $inspectionId ?>">
                <input type="hidden" name="review_revision" value="<?= (int)$zonalReview['revision'] ?>">

                <input type="hidden"
                       name="csrf_token"
                       value="<?= $e($csrfToken) ?>">

                <label class="dw-field">
                    Escalation outcome

                    <select name="outcome" required>
                        <option value="">Select outcome</option>
                        <?php if ($zonalReview['outcome'] === 'approve'): ?><option value="approve">Approve inspection</option><?php else: ?><option value="reinspection">Request reinspection</option><?php endif; ?>
                    </select>
                </label>

                <label class="dw-field">
                    Final closure notes

                    <textarea name="notes"
                              rows="3"
                              required></textarea>
                </label>

                <button type="submit" class="dw-button dw-button--primary">
                    Record escalation outcome
                </button>

            </form>

        <?php endif; ?>


        </div>
    </section>


    <?php if ($inspection->status === 'Escalated'): ?>
    <section id="inspection-zonal-review" class="dw-panel dw-panel--inspection">
      <header class="dw-panel__header"><div><h2>Zonal escalation review</h2><p>Independent zone-level review; final closure remains with the assigned Divisional Coordinator.</p></div></header>
      <div class="dw-panel__body">
        <?php if ($zonalReview): ?>
          <p><strong>Current outcome:</strong> <?= $zonalReview['outcome'] === 'approve' ? 'Approve inspection' : 'Request reinspection' ?></p>
          <p><strong>Reviewer:</strong> <?= $e($zonalReview['reviewer_name'] ?: 'User #' . $zonalReview['reviewer_id']) ?></p><p><?= nl2br($e($zonalReview['notes'])) ?></p>
          <p class="inspection-hint">Waiting for divisional closure. Subsequent inspection activity invalidates this review.</p>
        <?php elseif ($isZonalReviewer && !$pendingFindingDecisions && !$pendingReconciliations): ?>
          <form class="inspection-form inspection-president-form" method="post" action="<?= ROOT ?>/assetinspections/zonalreview/<?= $inspectionId ?>">
            <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>"><input type="hidden" name="review_revision" value="<?= AssetInspectionEscalation::revision($logs) ?>">
            <label class="dw-field">Recommended outcome<select name="outcome" required><option value="">Select outcome</option><?php if (!$requiresReinspection): ?><option value="approve">Approve inspection</option><?php endif; ?><option value="reinspection">Request reinspection</option></select></label>
            <label class="dw-field inspection-full-field">Review notes<textarea name="notes" rows="4" minlength="10" maxlength="4000" required></textarea></label>
            <button class="dw-button dw-button--primary" type="submit">Record zonal review</button>
          </form>
        <?php else: ?><p class="inspection-hint">Waiting for <?= ($pendingFindingDecisions || $pendingReconciliations) ? 'divisional finding and reconciliation decisions' : 'a current review from the Zonal Coordinator' ?>.</p><?php endif; ?>
      </div>
    </section>
    <?php endif; ?>

    <!-- =====================================================
         RECONCILIATION PROPOSALS
    ====================================================== -->

    <?php if (array_filter($items, static fn($item) => $item->reconciliation_status !== 'None')): ?>
    <section id="inspection-reconciliation" class="dw-panel dw-panel--inspection">
        <header class="dw-panel__header"><div><h2>Reconciliation proposals</h2></div></header>
        <div class="dw-panel__body">

        <?php foreach ($items as $item): ?>

            <?php if ($item->reconciliation_status !== 'None'): ?>
                <?php
                    $targetId = (int) $item->reconciled_with_item_id;
                    $target = $itemsById[$targetId] ?? null;
                    $approvalError = null;
                    if ($item->reconciliation_status === 'ProposedByTreasurer') {
                        $approvalError = $target && $target->source_type === 'CatalogStock'
                            ? AssetInspectionWorkflowModel::reconciliationApprovalError($item, $target, $approvedReconciliationTotals[$targetId] ?? 0)
                            : 'The reconciliation target is invalid.';
                    }
                ?>

                <article>

                    <p>
                        <strong>
                            <?= $e($item->registration_asset_name_snapshot ?: $item->custom_item_name) ?>
                        </strong>

                        - <?= $e($item->reconciliation_status) ?>;

                        proposed <?= (int) $item->proposed_absorbed_quantity ?>;

                        approved <?= (int) $item->approved_absorbed_quantity ?>
                    </p>
                    <p><strong>Catalogue target:</strong> <?= $target ? $e($assetName($target)) : 'Unavailable' ?>
                        <?php if ($target): ?>
                            · shortage <?= max(0, (int) $target->book_quantity - (int) $target->physical_quantity) ?>
                            · already reconciled <?= $approvedReconciliationTotals[$targetId] ?? 0 ?>
                        <?php endif; ?>
                    </p>
                    <?php if ($approvalError !== null): ?>
                        <p class="dw-alert dw-alert--warning"><?= $e($approvalError) ?></p>
                    <?php endif; ?>


                    <?php if (
                        $role === 'DivisionalCoordinator'
                        && $item->reconciliation_status === 'ProposedByTreasurer'
                        && in_array($inspection->status, ['UnderCoordinatorReview', 'Escalated'], true)
                    ): ?>

                        <form class="inspection-form" method="post"
                              action="<?= ROOT ?>/assetinspections/reconcileddecide/<?= $inspectionId ?>">

                            <input type="hidden"
                                   name="csrf_token"
                                   value="<?= $e($csrfToken) ?>">

                            <input type="hidden"
                                   name="source_item_id"
                                   value="<?= (int) $item->inspection_item_id ?>">

                            <label class="dw-field">
                                Notes
                                <input name="notes" required>
                            </label>

                            <button name="decision"
                                    value="approve"
                                    type="submit" class="dw-button dw-button--primary" <?= $approvalError !== null ? 'disabled' : '' ?>>
                                Approve proposal
                            </button>

                            <button name="decision"
                                    value="reject"
                                    type="submit" class="dw-button dw-button--danger">
                                Reject proposal
                            </button>

                        </form>

                    <?php endif; ?>

                </article>

            <?php endif; ?>

        <?php endforeach; ?>


        </div>
    </section>


    <?php endif; ?>

    <!-- =====================================================
         EVIDENCE FILES
    ====================================================== -->

    <section id="inspection-evidence" class="dw-panel dw-panel--inspection">
        <header class="dw-panel__header"><div><h2>Evidence files</h2></div></header>
        <div class="dw-panel__body">

        <?php if (!$evidence): ?>
            <div class="evidence-empty-state">
                <strong>No evidence files yet</strong>
                
            </div>
        <?php endif; ?>

        <ul class="evidence-list">
            <?php foreach ($evidence as $file): ?>
                <?php
                    $isActiveEvidence = $file->lifecycle_status === 'Active';
                    $canManageThisEvidence = (int)$file->uploader_id === (int)($_SESSION['user_id'] ?? 0) && $file->uploader_role === $role && ($canUploadEvidence
                        || ($role === 'ClubPresident'
                            && $file->response_id !== null
                            && in_array($inspection->status, ['PresidentResponded', 'PresidentClarified'], true)));
                ?>
                <li class="evidence-list__item" id="evidence-<?= (int)$file->evidence_id ?>">
                    <div class="evidence-list__file-icon" aria-hidden="true"><?= yn_icon('file') ?></div>
                    <div class="evidence-list__content">
                    <div class="evidence-list__summary">
                        <strong><?= $e($file->file_name) ?></strong>
                        <div class="inspection-evidence-target">
                            <span>Attached to</span>
                            <?php if ($file->finding_id !== null): ?>
                                <?php $targetFinding = $findingsById[(int)$file->finding_id] ?? null; ?>
                                <?php if ($targetFinding): ?>
                                    <a href="#finding-<?= (int)$file->finding_id ?>"><?= $e($findingLabel($targetFinding)) ?></a>
                                <?php else: ?>
                                    <strong>Finding F-<?= (int)$file->finding_id ?> (historical)</strong>
                                <?php endif; ?>
                                <?php if ($file->response_id !== null): ?>
                                    <?php $targetResponse = $responsesById[(int)$file->response_id] ?? null; ?>
                                    <?php if ($targetResponse): ?><a href="#response-<?= (int)$file->response_id ?>">Response R-<?= (int)$file->response_id ?> · Round <?= (int)$targetResponse->response_round ?></a><?php else: ?><span>Response R-<?= (int)$file->response_id ?> (historical)</span><?php endif; ?>
                                <?php endif; ?>
                            <?php elseif ($file->inspection_item_id !== null): ?>
                                <?php $targetItem = $itemsById[(int)$file->inspection_item_id] ?? null; ?>
                                <strong>Asset: <?= $e($targetItem ? $assetName($targetItem) : 'Item #' . (int)$file->inspection_item_id) ?></strong>
                            <?php else: ?><span>Historical attachment (target unavailable)</span><?php endif; ?>
                        </div>
                        <span><?= $e($file->uploader_role) ?></span>
                        <span><?= $e($file->uploaded_at) ?></span>
                        <span class="dw-status evidence-status evidence-status--<?= strtolower($e($file->lifecycle_status)) ?>">
                            <?= $e($file->lifecycle_status) ?>
                        </span>
                        <?php if ($file->caption): ?>
                            <p><?= $e($file->caption) ?></p>
                        <?php endif; ?>
                        <a href="<?= ROOT ?>/assetinspections/download/<?= (int) $file->evidence_id ?>">
                            <span aria-hidden="true"><?= yn_icon('download') ?></span>
                            Download file
                        </a>
                    </div>

                    <?php if ($isActiveEvidence && $canManageThisEvidence): ?>
                        <div class="evidence-list__actions">
                            <form class="evidence-form evidence-form--compact inspection-form"
                                  method="post"
                                  enctype="multipart/form-data"
                                  action="<?= ROOT ?>/assetinspections/replaceevidence/<?= $inspectionId ?>">
                                <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
                                <input type="hidden" name="evidence_id" value="<?= (int) $file->evidence_id ?>">
                                <label class="dw-field">
                                    Replacement file
                                    <input type="file" name="evidence" accept=".jpg,.jpeg,.png,.pdf" required>
                                </label>
                                <label class="dw-field">
                                    Replacement caption
                                    <input name="caption" maxlength="255" value="<?= $e($file->caption) ?>">
                                </label>
                                <button type="submit" class="dw-button dw-button--primary"><?= yn_icon('upload') ?>Replace evidence</button>
                            </form>

                            <form class="evidence-form evidence-form--compact inspection-form"
                                  method="post"
                                  action="<?= ROOT ?>/assetinspections/removeevidence/<?= $inspectionId ?>"
                                  onsubmit="return confirm('Remove this evidence from the active list? The file will remain in inspection history.');">
                                <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
                                <input type="hidden" name="evidence_id" value="<?= (int) $file->evidence_id ?>">
                                <button type="submit" class="dw-button dw-button--danger"><?= yn_icon('close') ?>Remove evidence</button>
                            </form>
                        </div>
                    <?php endif; ?>
                    </div><!-- /.evidence-list__content -->
                </li>
            <?php endforeach; ?>
        </ul>

        <?php if ($canUploadEvidence && ($findings || $items)): ?>
            <div id="inspection-evidence-upload" class="evidence-upload-section">
                <div class="evidence-upload-section__heading">
                    <h3>Attach evidence</h3>
                </div>
            <form class="evidence-form evidence-upload-form inspection-form" method="post"
                  enctype="multipart/form-data"
                  action="<?= ROOT ?>/assetinspections/evidence/<?= $inspectionId ?>">
                <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">

                <label class="dw-field">
                    Inspection item or finding
                    <select name="evidence_target" required>
                        <option value="">Select an inspection item or finding</option>
                        <?php if ($items): ?>
                            <optgroup label="Inspection items (including discovered assets)">
                                <?php foreach ($items as $item): ?>
                                    <?php
                                        $itemName = $item->catalog_item_name
                                            ?: ($item->registration_asset_name_snapshot ?: $item->custom_item_name);
                                        $itemSource = $item->source_type === 'Discovered'
                                            ? 'Discovered asset'
                                            : (string) $item->source_type;
                                    ?>
                                    <option value="item:<?= (int) $item->inspection_item_id ?>">
                                        <?= $e($itemName) ?> (<?= $e($itemSource) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endif; ?>
                        <?php if ($findings): ?>
                            <optgroup label="Inspection findings">
                                <?php foreach ($findings as $finding): ?>
                                    <option value="finding:<?= (int) $finding->finding_id ?>">
                                        <?= $e($findingLabel($finding)) ?>
                                    </option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endif; ?>
                    </select>
                </label>

                <label class="dw-field">
                    Evidence file
                    <input type="file" name="evidence" accept=".jpg,.jpeg,.png,.pdf" required>
                </label>
                <label class="dw-field">
                    Caption (optional)
                    <input name="caption" maxlength="255">
                </label>
                <button type="submit" class="dw-button dw-button--primary"><?= yn_icon('upload') ?>Upload evidence</button>
            </form>
            </div>
        <?php endif; ?>


        </div>
    </section>


    <?php if ($inspection->status === 'Approved'): ?>
    <section id="inspection-corrective" class="dw-panel dw-panel--inspection">
      <header class="dw-panel__header"><div><h2>Corrective actions</h2><p>Inspection approval and corrective-action completion are separate. Operational stock changes only after explicit Coordinator authorization.</p></div></header>
      <div class="dw-panel__body">
        <?php if (!$correctiveActions): ?><p>No corrective actions recorded.</p><?php endif; ?>
        <?php foreach (($registeredAcquisitions ?? []) as $registration): ?>
          <article class="finding-card"><header class="finding-card__header"><h3>Registered acquisition #<?= (int)$registration->acquisition_id ?></h3><span class="dw-status">Completed</span></header><div class="finding-card__body"><p><?= $e($registration->asset_name) ?> · <?= (int)$registration->quantity ?> unit(s) · <?= $e($registration->acquisition_reference) ?></p><p><?= $registration->catalog_item_id ? 'Catalogue stock holding #' . (int)$registration->stock_id : 'Non-catalogue acquisition register' ?> · Action #<?= (int)$registration->corrective_action_id ?> · <?= $e($registration->created_at) ?></p><a href="<?= ROOT ?>/assetinspections/download/<?= (int)$registration->evidence_id ?>">View ownership evidence</a></div></article>
        <?php endforeach; ?>
        <?php foreach ($correctiveActions as $action): ?>
        <?php $clubWork = AssetInspectionWorkflowModel::clubCorrectiveState((int)$action->corrective_action_id, $logs); $acquisitionPlan = $action->action_type === 'RegisterAsset' ? AssetInspectionAcquisition::fromLogs((int)$action->corrective_action_id, $logs) : null; ?>
        <article class="finding-card"><header class="finding-card__header"><h3><?= $e($correctiveTypes[$action->action_type] ?? $action->action_type) ?></h3><span class="dw-status"><?= $e($action->status) ?></span></header>
          <div class="finding-card__body"><p><?= $e(isset($findingsById[(int)$action->finding_id]) ? $findingLabel($findingsById[(int)$action->finding_id]) : 'F-' . (int)$action->finding_id) ?> · Action #<?= (int)$action->corrective_action_id ?></p><p><?= nl2br($e($action->proposal_notes)) ?></p>
          <?php if ($clubWork['club_managed']): ?>
            <p><strong>Responsible party:</strong> Club President · <strong>Deadline:</strong> <?= $e($clubWork['due_date']) ?>
              <?php if (!in_array($action->status, ['Completed','Rejected'], true) && $clubWork['due_date'] < date('Y-m-d')): ?><span class="dw-status">Overdue</span><?php endif; ?></p>
            <?php if ($clubWork['return_notes']): ?><p><strong>Return feedback:</strong> <?= nl2br($e($clubWork['return_notes'])) ?></p><?php endif; ?>
            <?php if ($clubWork['progress']): ?><p><strong>Latest club progress:</strong> <?= nl2br($e($clubWork['progress']['notes'])) ?></p><?php endif; ?>
            <?php if ($clubWork['report']): ?><p><strong>Club completion report:</strong> <?= nl2br($e($clubWork['report']['notes'])) ?> · <a href="<?= ROOT ?>/assetinspections/download/<?= (int)$clubWork['report']['evidence_id'] ?>">Download completion evidence</a></p><?php endif; ?>
            <?php if ($action->status === 'Authorized' && $role === 'ClubPresident' && $clubWork['report'] === null): ?>
                <form class="inspection-form inspection-president-form" method="post" enctype="multipart/form-data" action="<?= ROOT ?>/assetinspections/clubcorrectiveevidence/<?= $inspectionId ?>">
                    <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>"><input type="hidden" name="action_id" value="<?= (int)$action->corrective_action_id ?>"><input type="hidden" name="finding_id" value="<?= (int)$action->finding_id ?>"><input type="hidden" name="action_revision" value="<?= $e($action->action_revision) ?>">
                    <label class="dw-field">Completion evidence (JPEG, PNG or PDF; use a new file after return)<input type="file" name="evidence" accept="image/jpeg,image/png,application/pdf" required></label>
                    <label class="dw-field">Evidence caption<input type="text" name="caption" maxlength="255"></label>
                    <button class="dw-button dw-button--secondary" type="submit">Upload corrective evidence</button>
                </form>
                <?php $cycleEvidence = []; foreach ($logs as $entry) { if ($entry->action_type !== 'EvidenceUploaded' || (int)$entry->sequence_number <= $clubWork['cycle_sequence']) continue; $d = json_decode((string)$entry->details,true); if ((int)($d['action_id'] ?? 0) === (int)$action->corrective_action_id) $cycleEvidence[] = (int)($d['evidence_id'] ?? 0); } ?>
                <form class="inspection-form inspection-president-form" method="post" action="<?= ROOT ?>/assetinspections/clubcorrective/<?= $inspectionId ?>">
                    <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>"><input type="hidden" name="action_id" value="<?= (int)$action->corrective_action_id ?>"><input type="hidden" name="action_revision" value="<?= $e($action->action_revision) ?>">
                    <label class="dw-field">Report type<select name="operation" required><option value="progress">Report progress</option><option value="complete">Report completion</option></select></label>
                    <label class="dw-field">Supporting evidence<select name="evidence_id"><option value="">Select uploaded evidence (required for completion)</option><?php foreach ($evidence as $file): if (in_array((int)$file->evidence_id,$cycleEvidence,true) && $file->lifecycle_status === 'Active'): ?><option value="<?= (int)$file->evidence_id ?>"><?= $e($file->file_name) ?></option><?php endif; endforeach; ?></select></label>
                    <label class="dw-field inspection-president-explanation">Progress / completion notes<textarea name="notes" rows="3" maxlength="4000" required></textarea></label>
                    <button class="dw-button dw-button--primary" type="submit">Submit club report</button>
                </form>
            <?php elseif ($action->status === 'Authorized' && $clubWork['report'] === null): ?><p class="inspection-hint">Awaiting club completion and evidence.</p>
            <?php elseif ($action->status === 'Authorized'): ?><p class="inspection-hint">Awaiting Treasurer verification.</p><?php endif; ?>
          <?php else: ?><p><strong>Responsible party:</strong> Divisional Treasurer</p><?php endif; ?>
          <?php if ($action->decision_notes): ?><p><strong>Decision:</strong> <?= nl2br($e($action->decision_notes)) ?></p><?php endif; ?>
          <?php if ($action->completion_notes): ?><p><strong><?= $action->status === 'Authorized' ? 'Previous completion report (returned)' : 'Completion report' ?>:</strong> <?= nl2br($e($action->completion_notes)) ?></p><?php endif; ?>
          <?php if ($action->verification_notes): ?><p><strong><?= $action->status === 'Completed' ? 'Verification' : 'Previous review / return feedback' ?>:</strong> <?= nl2br($e($action->verification_notes)) ?></p><?php endif; ?>
          <?php if ($acquisitionPlan): ?>
            <p><strong>Registration destination:</strong> <?= $e($acquisitionPlan['mode']) ?> · <?= $e($acquisitionPlan['asset_name'] ?? '') ?><?= $acquisitionPlan['catalog_item_id'] ? ' (catalogue #' . (int)$acquisitionPlan['catalog_item_id'] . ')' : '' ?> · <?= (int)$acquisitionPlan['quantity'] ?> unit(s)</p>
            <p><strong>Ownership / acquisition reference:</strong> <?= $e($acquisitionPlan['reference']) ?></p>
            <p class="inspection-hint">The club must provide ownership documentation as corrective completion evidence. Treasurer verification confirms identity, ownership, quantity and absence of duplicate records. Final Coordinator verification registers the asset atomically; initial authorization does not change inventory.</p>
          <?php elseif ($action->action_type === 'RegisterAsset'): ?><p class="inspection-hint">Historical tracking-only action; no automatic registration.</p><?php endif; ?>
          <?php if ($action->action_type === 'AdjustCatalogStock' && $action->status === 'Proposed'):
              $adjustmentFinding = $findingsById[(int)$action->finding_id] ?? null;
              $adjustmentItem = $adjustmentFinding ? ($itemsById[(int)$adjustmentFinding->inspection_item_id] ?? null) : null;
              if ($adjustmentItem): ?>
            <p><strong>Proposed stock correction (inspection snapshot):</strong> <?= (int)$adjustmentItem->book_quantity ?> → <?= (int)$adjustmentItem->physical_quantity ?> (<?= sprintf('%+d', (int)$adjustmentItem->physical_quantity - (int)$adjustmentItem->book_quantity) ?>)</p>
            <p class="inspection-hint">Authorization changes official on-hand quantity immediately only if the snapshot is still current. Allocated quantity is not changed.</p>
          <?php endif; endif; ?>
          <?php if ($action->applied_delta !== null): ?><p><strong>Official stock:</strong> <?= (int)$action->stock_before ?> → <?= (int)$action->stock_after ?> (<?= sprintf('%+d',(int)$action->applied_delta) ?>)</p><?php endif; ?>
          <?php $operations = $isCoordinator && $action->status === 'Proposed' ? ['authorize'=>$action->action_type === 'AdjustCatalogStock' ? 'Authorize and apply stock correction' : 'Authorize action','reject'=>'Reject proposal'] : ($isCoordinator && $action->status === 'Reported' ? ['verify'=>$acquisitionPlan ? 'Verify and register acquisition' : 'Verify completion','return'=>'Return for further work'] : ($role === 'DivisionalTreasurer' && $action->status === 'Authorized' ? ($clubWork['club_managed'] ? ($clubWork['report'] ? ['report'=>'Verify club work and forward to Coordinator','club_return'=>'Return club report for further work'] : []) : ['report'=>'Report completion']) : [])); ?>
          <?php if ($operations): ?>
          <form class="inspection-form inspection-corrective-form" method="post" action="<?= ROOT ?>/assetinspections/progresscorrective/<?= $inspectionId ?>" onsubmit="return confirm('Record this corrective-action decision?');">
            <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>"><input type="hidden" name="action_id" value="<?= (int)$action->corrective_action_id ?>">
            <input type="hidden" name="action_revision" value="<?= $e($action->action_revision) ?>">
            <label class="dw-field">Decision<select name="operation" required><option value="">Select an action</option><?php foreach ($operations as $value=>$label): ?><option value="<?= $e($value) ?>"><?= $e($label) ?></option><?php endforeach; ?></select></label>
            <label class="dw-field inspection-full-field">Reason / reference to supporting records<textarea name="notes" required maxlength="4000" rows="2"></textarea></label><button type="submit" class="dw-button dw-button--primary">Save decision</button>
          </form><?php endif; ?>
          </div>
        </article><?php endforeach; ?>
        <?php if ($role === 'DivisionalTreasurer'): ?>
          <?php $eligibleFindings = array_filter($findings, static function($f) use ($correctiveActions) { if ($f->coordinator_decision !== 'AcceptExplanation') return false; foreach ($correctiveActions as $a) if ((int)$a->finding_id === (int)$f->finding_id && $a->status !== 'Rejected') return false; return true; }); ?>
          <?php if ($eligibleFindings): ?>
          <form class="inspection-form inspection-corrective-form" method="post" action="<?= ROOT ?>/assetinspections/proposecorrective/<?= $inspectionId ?>" data-acquisition-proposal>
            <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
            <label class="dw-field">Finding<select name="finding_id" required><option value="">Select accepted finding</option><?php foreach ($eligibleFindings as $f): ?><option value="<?= (int)$f->finding_id ?>"><?= $e($findingLabel($f)) ?></option><?php endforeach; ?></select></label>
            <label class="dw-field">Corrective action<select name="action_type" required><option value="">Select corrective action</option><?php foreach ($correctiveTypes as $value=>$label): ?><option value="<?= $e($value) ?>"><?= $e($label) ?></option><?php endforeach; ?></select></label>
            <label class="dw-field">Responsible party<select name="responsible_party"><option value="Treasurer">Divisional Treasurer (including stock correction)</option><option value="Club">Club President (club completion and evidence)</option></select></label>
            <label class="dw-field">Club completion deadline<input type="date" name="due_date" min="<?= $e(date('Y-m-d')) ?>"><small>Required for club-managed actions.</small></label>
            <label class="dw-field">Registration destination (RegisterAsset only)<select name="registration_mode"><option value="">Not a registration action</option><option value="Catalogue">New catalogue holding</option><option value="NonCatalogue">Non-catalogue acquisition register</option></select></label>
            <label class="dw-field">Catalogue destination (catalogue only)<select name="registration_catalog"><option value="">No catalogue item</option><?php foreach (($acquisitionCatalog ?? []) as $catalog): ?><option value="<?= (int)$catalog->catalog_item_id ?>"><?= $e($catalog->item_name) ?> · <?= $e($catalog->sku) ?></option><?php endforeach; ?></select></label>
            <label class="dw-field inspection-full-field">Ownership / acquisition reference (RegisterAsset only)<input name="acquisition_reference" maxlength="80" placeholder="e.g. DONATION-2026-001"><small>Choose Club President as responsible party. RegisterAsset requires an accepted, fully verified, unreconciled discovered-asset finding and a unique ownership document reference. Existing holdings must not be registered again.</small></label>
            <label class="dw-field inspection-full-field">Justification and supporting reference<textarea name="notes" maxlength="4000" rows="2" required></textarea></label>
            <button type="submit" class="dw-button dw-button--primary">Propose corrective action</button>
          </form><p class="inspection-hint">Earlier reports and review decisions remain in Inspection activity history. Automatic stock correction is restricted to verified catalogue surpluses or shortages from new snapshots, with unchanged stock revision and no reconciliation or verification exceptions. New RegisterAsset actions register eligible club acquisitions only after final Coordinator verification. Other actions track corrective work without changing inventory.</p>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </section>
    <?php endif; ?>

    <!-- =====================================================
         INSPECTION ACTIVITY HISTORY
    ====================================================== -->

    <section id="inspection-history" class="dw-panel dw-panel--inspection">
        <header class="dw-panel__header"><div><h2>Inspection activity history</h2></div></header>
        <div class="dw-panel__body">

        <div class="inspection-history-tools" hidden>
            <label class="dw-field">Search activity<input type="search" id="inspection-history-search" placeholder="Action, person or date"></label>
            <label class="dw-field">Entries per page<select id="inspection-history-size"><option value="5">5</option><option value="10" selected>10</option><option value="25">25</option></select></label>
        </div>
        <?php if (!$logs): ?><p>No activity recorded.</p><?php endif; ?>
        <ol class="inspection-history-list">
            <?php foreach (array_reverse($logs) as $log): ?>
                <li class="inspection-history-entry">
                    <div class="inspection-history-row">
                        <div><strong><?= $e($humanize($log->action_type)) ?></strong><span class="inspection-history-actor"><?= $e($log->actor_name) ?> · <?= $e($humanize($log->actor_role)) ?></span></div>
                        <time><?= $e($log->created_at) ?></time>
                        <?php if ($log->details): ?>
                            <details class="inspection-history-details">
                                <summary>Details</summary>
                                <dl class="inspection-log-details">
                                    <?php $detailValues = json_decode((string)$log->details, true); ?>
                                    <?php if (is_array($detailValues)): ?>
                                        <?php foreach ($detailValues as $key => $value): ?>
                                            <dt><?= $e(ucfirst(str_replace('_',' ',$key))) ?></dt><dd><?= $e(is_scalar($value) ? (is_bool($value) ? ($value ? 'Yes' : 'No') : $value) : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) ?></dd>
                                        <?php endforeach; ?>
                                    <?php else: ?><dt>Recorded details</dt><dd><?= $e($log->details) ?></dd><?php endif; ?>
                                </dl>
                            </details>
                        <?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ol>
        <div class="inspection-history-pagination" hidden>
            <span id="inspection-history-count" role="status" aria-live="polite"></span>
            <div><button type="button" class="dw-button dw-button--secondary" id="inspection-history-prev">Previous</button><button type="button" class="dw-button dw-button--secondary" id="inspection-history-next">Next</button></div>
        </div>


        </div>
    </section>

</div>
<script>
(function () {
    const target = document.querySelector('select[name="evidence_target"]');
    if (target) document.querySelectorAll('[data-evidence-target]').forEach(link => {
        link.addEventListener('click', () => {
            const value = link.dataset.evidenceTarget;
            if (Array.from(target.options).some(option => option.value === value)) {
                target.value = value;
                target.focus({preventScroll: true});
            }
        });
    });
    const section = document.getElementById('inspection-history');
    if (!section) return;
    const rows = Array.from(section.querySelectorAll('.inspection-history-entry'));
    if (!rows.length) return;
    const search = document.getElementById('inspection-history-search');
    const size = document.getElementById('inspection-history-size');
    const count = document.getElementById('inspection-history-count');
    const prev = document.getElementById('inspection-history-prev');
    const next = document.getElementById('inspection-history-next');
    let page = 0;
    function render() {
        const term = search.value.trim().toLowerCase();
        const matching = rows.filter(row => row.textContent.toLowerCase().includes(term));
        const limit = Number(size.value);
        const pages = Math.max(1, Math.ceil(matching.length / limit));
        page = Math.min(Math.max(page, 0), pages - 1);
        const visible = new Set(matching.slice(page * limit, (page + 1) * limit));
        rows.forEach(row => { row.hidden = !visible.has(row); });
        count.textContent = matching.length ? `${page * limit + 1}–${Math.min((page + 1) * limit, matching.length)} of ${matching.length} activities` : 'No matching activities';
        prev.disabled = page === 0;
        next.disabled = page >= pages - 1;
    }
    search.addEventListener('input', () => { page = 0; render(); });
    size.addEventListener('change', () => { page = 0; render(); });
    prev.addEventListener('click', () => { page--; render(); });
    next.addEventListener('click', () => { page++; render(); });
    section.querySelector('.inspection-history-tools').hidden = false;
    section.querySelector('.inspection-history-pagination').hidden = false;
    render();
})();
(function () {
    const forms = Array.from(document.querySelectorAll('.inspection-observations-form'));
    if (!forms.length) return;
    const dirty = new Set();
    const rows = new Map();
    function update(row) {
        const inputs = Array.from(row.querySelectorAll('input[type="number"]'));
        if (inputs.length !== 5) return true;
        const [physical, ...conditions] = inputs;
        const state = row.querySelector('select[name$="[verification_status]"]');
        const location = row.querySelector('input[name$="[storage_location]"]');
        const notes = row.querySelector('textarea[name$="[treasurer_notes]"]');
        const breakdown = row.querySelector('textarea[name$="[location_breakdown]"]');
        const tags = row.querySelector('textarea[name$="[observed_asset_tags]"]');
        const custodian = row.querySelector('input[name$="[custodian_name]"]');
        const cell = row.querySelector('.inspection-difference');
        const summary = row.querySelector('.inspection-validation');
        const issues = Array.from(row.querySelectorAll('input[type="checkbox"]:checked'));
        const status = state.value;
        const errors = [];
        const fields = [physical,...conditions,state,location,notes,breakdown,tags,custodian];
        function errorId(field) { return `observation-error-${row.dataset.item}-${fields.indexOf(field)}`; }
        fields.forEach(field => {
            field.setCustomValidity('');
            field.removeAttribute('aria-invalid');
            const id = errorId(field);
            document.getElementById(id)?.remove();
            const descriptions = (field.getAttribute('aria-describedby') || '').split(/\s+/).filter(value => value && value !== id);
            if (descriptions.length) field.setAttribute('aria-describedby', descriptions.join(' '));
            else field.removeAttribute('aria-describedby');
        });
        function fail(field, message) {
            if (field.validity.customError) return;
            field.setCustomValidity(message); field.setAttribute('aria-invalid','true');
            const hint = document.createElement('span'); hint.id = errorId(field); hint.className='inspection-field-error'; hint.textContent=message;
            field.insertAdjacentElement('afterend',hint);
            field.setAttribute('aria-describedby', [field.getAttribute('aria-describedby'), hint.id].filter(Boolean).join(' '));
            errors.push(message);
        }
        const valid = inputs.every(i => /^\d+$/.test(i.value) && Number(i.value) <= 2147483647 && i.validity.valid);
        inputs.forEach(i => { if (!/^\d+$/.test(i.value) || Number(i.value)>2147483647 || !i.validity.valid) fail(i,'Enter a non-negative whole number.'); });
        const count=Number(physical.value), total=conditions.reduce((sum,i)=>sum+Number(i.value),0), delta=count-Number(row.dataset.book);
        location.required=status!=='Unchecked';
        notes.required=status!=='Unchecked' && (status!=='Verified'||delta!==0||issues.length>0);
        [location,notes].forEach(f=>{const td=f.closest('td'); if(td){td.dataset.baseLabel=td.dataset.baseLabel||td.dataset.label;td.dataset.label=td.dataset.baseLabel+(f.required?' *':'');}f.setAttribute('aria-required',String(f.required));});
        if (valid && total!==count) fail(physical,total>count ? `Condition total exceeds count by ${total-count}.` : `Assign a condition to ${count-total} more unit(s).`);
        if (valid && ['Unchecked','Inaccessible','OnLoan','UnderRepair'].includes(status) && count!==0) fail(state,'Select Fully counted or Partially counted if units were seen.');
        if (valid && status==='Partial' && count===0) fail(state,'Use Inaccessible if no units were counted.');
        if (row.dataset.source==='Discovered' && (status!=='Verified'||count<1)) fail(state,'A discovered asset must be fully counted with at least one unit.');
        if (location.required&&!location.value.trim()) fail(location,'Enter the location or last known location.');
        if (notes.required&&!notes.value.trim()) fail(notes,'Explain the discrepancy or verification issue.');
        if (status==='Unchecked' && (issues.length||[location,notes,breakdown,tags,custodian].some(f=>f.value.trim()))) fail(state,'Choose a verification status before entering observations.');
        const lines=breakdown.value.split(/\r?\n/).map(x=>x.trim()).filter(Boolean);
        const multiple=issues.some(i=>i.value==='MultipleLocations');
        if (valid && (lines.length || (multiple&&count>0))) {
            const names=new Set(); let sum=0, ok=true;
            lines.forEach(line=>{const m=line.match(/^(.+?)\s*\|\s*(\d+)$/); if(!m||Number(m[2])<1||Number(m[2])>2147483647||!m[1].trim()||names.has(m[1].trim().toLowerCase())){ok=false;return;} names.add(m[1].trim().toLowerCase());sum+=Number(m[2]);});
            if(!ok||sum!==count||(multiple&&lines.length<2)) fail(breakdown,'Enter distinct locations as Location | quantity; totals must match the count.');
        }
        const identifiers=tags.value.split(/\r?\n/).map(x=>x.trim()).filter(Boolean);
        if(valid && (identifiers.length>count||new Set(identifiers.map(x=>x.toLowerCase())).size!==identifiers.length||identifiers.some(x=>new TextEncoder().encode(x).length>120))) fail(tags,'Use unique identifiers (maximum 120 bytes each), no more than the physical count.');
        if (cell) {
            const confirmed=valid&&status==='Verified';
            cell.textContent=confirmed?(delta>0?'+':'')+delta:(status==='Unchecked'?'Not inspected':'Not confirmed');
            cell.classList.toggle('inspection-difference--surplus',confirmed&&delta>0);
            cell.classList.toggle('inspection-difference--shortage',confirmed&&delta<0);
        }
        if(summary) {
            summary.textContent=valid?`Condition total: ${total} / ${count}. `+(errors.length?errors[0]:'Ready to save.'):'Enter valid quantities.';
            summary.classList.toggle('inspection-validation-error',errors.length>0);
        }
        return errors.length===0;
    }
    document.querySelectorAll('tr[data-book]').forEach(row=>{
        if(!row.querySelector('input[type="number"]')) return;
        rows.set(row.dataset.item,row);
        if(row.dataset.restored==='1') dirty.add(row.dataset.item);
        row.addEventListener('input',()=>{dirty.add(row.dataset.item);update(row);});
        row.addEventListener('change',()=>{dirty.add(row.dataset.item);update(row);});
        row.addEventListener('focusout',e=>{if(e.target.matches('input[type="number"]')&&/^\d+$/.test(e.target.value)&&Number(e.target.value)<=2147483647){e.target.value=String(Number(e.target.value));update(row);}});
        update(row);
    });
    forms.forEach(form=>{
        const id=form.id.replace('inspection-item-form-',''), row=rows.get(id);
        if(!row) return;
        form.noValidate=true;
        let submitting=false;
        form.addEventListener('submit',e=>{
            if(submitting){e.preventDefault();return;}
            if(!update(row)||!form.checkValidity()){
                e.preventDefault();
                const field=Array.from(form.elements).find(f=>f.willValidate&&!f.validity.valid);
                if(field){const details=field.closest('details');if(details)details.open=true;field.scrollIntoView({block:'center'});field.focus();field.reportValidity();}
                return;
            }
            if(Array.from(dirty).some(other=>other!==id)&&!window.confirm('Other assets have unsaved changes. Save this asset and discard those unsaved changes?')){e.preventDefault();return;}
            dirty.clear();submitting=true;
            const button=row.querySelector('button[type="submit"]');if(button){button.dataset.saveLabel=button.textContent;button.disabled=true;button.textContent='Saving…';}
        });
        window.addEventListener('pageshow',()=>{submitting=false;const button=row.querySelector('button[type="submit"]');if(button){button.disabled=false;if(button.dataset.saveLabel)button.textContent=button.dataset.saveLabel;}});
    });
    window.addEventListener('beforeunload',e=>{if(dirty.size){e.preventDefault();e.returnValue='';}});
})();
</script>


<script>
(() => {
    const form = document.querySelector('[data-acquisition-proposal]');
    if (!form) return;
    const type = form.elements.action_type, mode = form.elements.registration_mode;
    const catalog = form.elements.registration_catalog, reference = form.elements.acquisition_reference;
    function syncRegistrationFields() {
        const active = type.value === 'RegisterAsset';
        for (const field of [mode, catalog, reference]) {
            const enabled = active && (field !== catalog || mode.value === 'Catalogue');
            field.disabled = !enabled;
            field.required = enabled;
            field.closest('label').style.display = (field === catalog ? enabled : active) ? '' : 'none';
        }
    }
    type.addEventListener('change', syncRegistrationFields);
    mode.addEventListener('change', syncRegistrationFields);
    window.addEventListener('pageshow', syncRegistrationFields);
    syncRegistrationFields();
})();
</script>

<?php require __DIR__ . '/../layouts/dashboard-end.view.php'; ?>
