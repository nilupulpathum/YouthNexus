<?php

/**
 * End-to-end workflow operations for Divisional Physical Asset Inspection.
 *
 * This model deliberately keeps inspection observations separate from the
 * operational AssetStock and ClubAsset tables. It writes only to inspection
 * snapshot/workflow tables except for explicitly authorized catalogue corrections
 * and verified Stage 5.6 acquisitions.
 */
require_once __DIR__ . '/AssetInspectionAcquisition.php';
require_once __DIR__ . '/AssetInspectionEscalation.php';

class AssetInspectionWorkflowModel extends Model
{
    private const VERIFICATION_STATES = ['Unchecked','Verified','Partial','Inaccessible','OnLoan','UnderRepair'];
    private const VERIFICATION_ISSUES = ['LocationMismatch','OwnershipMismatch','SpecificationMismatch','Destroyed','MultipleLocations','UnrecordedDonation','DuplicateRecord'];
    private const CORRECTIVE_TYPES = ['AdjustCatalogStock','Recover','Repair','RegisterAsset','VerifyOwnership','Investigate','FollowUpInspection','CorrectRecords'];
    // Each transition is logged while holding the inspection lock. Use that
    // sequence rather than a second-resolution timestamp to reject stale forms.
    private const CORRECTIVE_REVISION_SQL = "(SELECT COALESCE(MAX(l.sequence_number), 0)
        FROM AssetInspectionActionLog l WHERE l.inspection_id = a.inspection_id
        AND l.action_type IN ('CorrectiveActionProposed','CorrectiveActionUpdated','CorrectiveClubProgressReported','CorrectiveClubCompletionReported','CorrectiveClubCompletionReturned')
        AND JSON_UNQUOTE(JSON_EXTRACT(l.details, '$.action_id')) = CAST(a.corrective_action_id AS CHAR))";
    private const MAX_EVIDENCE_BYTES = 10485760; // 10 MiB

    private function pdo(): PDO
    {
        return Database::getInstance()->getConnection();
    }

    private function lockInspection(PDO $pdo, int $inspectionId): object
    {
        $stmt = $pdo->prepare(
            "SELECT * FROM AssetInspection WHERE inspection_id = ? FOR UPDATE"
        );
        $stmt->execute([$inspectionId]);
        $row = $stmt->fetch(PDO::FETCH_OBJ);
        if (!$row) {
            throw new RuntimeException('The inspection could not be found.');
        }
        return $row;
    }

    /**
     * Database-backed identity and assignment check. Session role values are
     * never accepted as proof of authority.
     */
    public function assertActor(PDO $pdo, int $userId, string $role, object $inspection): object
    {
        if ($userId < 1) {
            throw new RuntimeException('Please sign in again before continuing.');
        }

        $stmt = $pdo->prepare(
            "SELECT u.user_id, u.role, u.status, u.club_id, u.division_id,
                    COALESCE(u.division_id, c.division_id) AS effective_division_id,
                    u.email, u.first_name, u.last_name
             FROM User u
             LEFT JOIN Club c ON c.club_id = u.club_id
             WHERE u.user_id = ? AND u.status = 'Active'
             LIMIT 1 FOR UPDATE"
        );
        $stmt->execute([$userId]);
        $actor = $stmt->fetch(PDO::FETCH_OBJ);

        if (!$actor || $actor->role !== $role) {
            throw new RuntimeException('Your account is not authorised for this inspection action.');
        }

        $divisionId = (int) $inspection->division_id;
        $clubId = (int) $inspection->club_id;

        if ($role === 'DivisionalTreasurer') {
            if ((int) $actor->effective_division_id !== $divisionId
                || (int) $inspection->treasurer_id !== $userId) {
                throw new RuntimeException('You are not the assigned treasurer for this inspection.');
            }
        } elseif ($role === 'ClubPresident') {
            if ((int) $actor->club_id !== $clubId
                || (int) $inspection->president_id !== $userId) {
                throw new RuntimeException('You are not the assigned president for this inspection.');
            }
        } elseif ($role === 'DivisionalCoordinator') {
            if ((int) $actor->effective_division_id !== $divisionId
                || (int) $inspection->coordinator_id !== $userId) {
                throw new RuntimeException('You are not the assigned coordinator for this inspection.');
            }
        } else {
            throw new RuntimeException('Unsupported inspection actor role.');
        }

        return $actor;
    }

    private function log(PDO $pdo, AssetInspectionModel $inspectionModel, int $inspectionId,
        int $actorId, string $actorRole, string $action, ?string $from, ?string $to, array $details = []): void
    {
        $inspectionModel->appendActionLog(
            $pdo, $inspectionId, $actorId, $actorRole, $action, $from, $to, $details,
            $_SERVER['REMOTE_ADDR'] ?? null, substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)
        );
    }

    private function enqueueNotice(PDO $pdo, AssetInspectionModel $inspectionModel, int $inspectionId,
        ?int $recipientId, string $subject, string $body): void
    {
        if (!$recipientId) return;
        $stmt = $pdo->prepare("SELECT email FROM User WHERE user_id = ? AND status = 'Active'");
        $stmt->execute([$recipientId]);
        $email = (string) $stmt->fetchColumn();
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $inspectionModel->enqueueEmail($pdo, $inspectionId, $recipientId, $email, $subject, $body);
        }
    }

    public function getDashboardData(string $role, int $userId, int $scopeId): array
    {
        $pdo = $this->pdo();
        $actorStmt = $pdo->prepare(
            "SELECT u.user_id, u.role, u.status, u.club_id,
                    COALESCE(u.division_id, c.division_id) AS effective_division_id
             FROM User u LEFT JOIN Club c ON c.club_id = u.club_id
             WHERE u.user_id = ? LIMIT 1"
        );
        $actorStmt->execute([$userId]);
        $actor = $actorStmt->fetch(PDO::FETCH_OBJ);
        if (!$actor || $actor->status !== 'Active' || $actor->role !== $role) {
            throw new RuntimeException('Your account is not authorised to access physical asset inspections.');
        }
        $scopeMatches = $role === 'ClubPresident'
            ? (int) $actor->club_id === $scopeId
            : (int) $actor->effective_division_id === $scopeId;
        if (!$scopeMatches) {
            throw new RuntimeException('Your account is outside the selected inspection scope.');
        }

        if ($role === 'DivisionalTreasurer') {
            $sql = "SELECT ai.*, c.club_name, c.club_code
                    FROM AssetInspection ai JOIN Club c ON c.club_id = ai.club_id
                    WHERE ai.division_id = ? AND ai.treasurer_id = ?
                    ORDER BY ai.created_at DESC";
            $params = [$scopeId, $userId];
        } elseif ($role === 'ClubPresident') {
            $sql = "SELECT ai.*, c.club_name, c.club_code
                    FROM AssetInspection ai JOIN Club c ON c.club_id = ai.club_id
                    WHERE ai.club_id = ? AND ai.president_id = ?
                    ORDER BY ai.created_at DESC";
            $params = [$scopeId, $userId];
        } else {
            $sql = "SELECT ai.*, c.club_name, c.club_code
                    FROM AssetInspection ai JOIN Club c ON c.club_id = ai.club_id
                    WHERE ai.division_id = ? AND ai.coordinator_id = ?
                    ORDER BY ai.created_at DESC";
            $params = [$scopeId, $userId];
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_OBJ);
    }

    public function getZonalEscalations(int $userId): array
    {
        $pdo = $this->pdo();
        $q = $pdo->prepare("SELECT ai.inspection_id, ai.inspection_reference, ai.inspection_date, c.club_name, d.division_name,
            (SELECT l.action_type FROM AssetInspectionActionLog l WHERE l.inspection_id=ai.inspection_id ORDER BY l.sequence_number DESC LIMIT 1) AS latest_action
            FROM User u JOIN Division d ON d.zonal_id=u.zonal_id JOIN AssetInspection ai ON ai.division_id=d.division_id JOIN Club c ON c.club_id=ai.club_id
            WHERE u.user_id=? AND u.role='ZonalCoordinator' AND u.status='Active' AND ai.status='Escalated' ORDER BY ai.created_at DESC");
        $q->execute([$userId]); return $q->fetchAll(PDO::FETCH_OBJ);
    }

    public function getZonalInspectionBundle(int $inspectionId, int $userId): array
    {
        $pdo = $this->pdo(); $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo,$inspectionId);
            AssetInspectionEscalation::assertReviewer($pdo,$userId,$inspection);
            $bundle = $this->getInspectionBundle($inspectionId,$userId,'ZonalCoordinator');
            $pdo->commit(); return $bundle;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack(); throw $e;
        }
    }

    public function recordZonalReview(int $inspectionId, int $userId, string $outcome, string $notes, string $revision): void
    {
        $pdo = $this->pdo(); $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo,$inspectionId);
            AssetInspectionEscalation::assertReviewer($pdo,$userId,$inspection);
            $model = new AssetInspectionModel();
            // appendActionLog independently checks role, revision, and pending decisions.
            $this->log($pdo,$model,$inspectionId,$userId,'ZonalCoordinator',AssetInspectionEscalation::ACTION,
                'Escalated','Escalated',['outcome'=>$outcome,'notes'=>trim($notes),'reviewed_revision'=>$revision]);
            $this->enqueueNotice($pdo,$model,$inspectionId,(int)$inspection->coordinator_id,
                'YouthNexus zonal escalation review recorded','<p>A zonal review has been recorded. Sign in to review and close the escalation.</p>');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack(); throw $e;
        }
    }

    public function getInspectionBundle(int $inspectionId, int $userId, string $role): array
    {
        $pdo = $this->pdo();
        $stmt = $pdo->prepare(
            "SELECT ai.*, c.club_name, c.club_code, d.division_name,
                    CONCAT_WS(' ', t.first_name, t.last_name) AS treasurer_name,
                    CONCAT_WS(' ', p.first_name, p.last_name) AS president_name,
                    CONCAT_WS(' ', co.first_name, co.last_name) AS coordinator_name
             FROM AssetInspection ai
             JOIN Club c ON c.club_id = ai.club_id
             JOIN Division d ON d.division_id = ai.division_id
             JOIN User t ON t.user_id = ai.treasurer_id
             LEFT JOIN User p ON p.user_id = ai.president_id
             LEFT JOIN User co ON co.user_id = ai.coordinator_id
             WHERE ai.inspection_id = ?"
        );
        $stmt->execute([$inspectionId]);
        $inspection = $stmt->fetch(PDO::FETCH_OBJ);
        if (!$inspection) {
            throw new RuntimeException('The inspection could not be found.');
        }
        if ($role === 'ZonalCoordinator') AssetInspectionEscalation::assertReviewer($pdo,$userId,$inspection);
        else $this->assertActor($pdo, $userId, $role, $inspection);

        $items = (new AssetInspectionItemModel())->getItemsByInspection($inspectionId);
        $findingStmt = $pdo->prepare(
            "SELECT f.*, i.source_type, i.custom_item_name, i.registration_asset_name_snapshot,
                    ci.item_name AS catalog_item_name
             FROM AssetInspectionFinding f
             JOIN AssetInspectionItem i ON i.inspection_item_id = f.inspection_item_id
             LEFT JOIN AssetCatalogItem ci ON ci.catalog_item_id = i.catalog_item_id
             WHERE f.inspection_id = ?
             ORDER BY f.finding_id"
        );
        $findingStmt->execute([$inspectionId]);
        $findings = $findingStmt->fetchAll(PDO::FETCH_OBJ);

        $responseStmt = $pdo->prepare(
            "SELECT r.*, CONCAT_WS(' ', u.first_name, u.last_name) AS president_name
             FROM AssetInspectionFindingResponse r
             JOIN User u ON u.user_id = r.president_id
             WHERE r.inspection_id = ?
             ORDER BY r.finding_id, r.response_round"
        );
        $responseStmt->execute([$inspectionId]);
        $responses = $responseStmt->fetchAll(PDO::FETCH_OBJ);

        $evidenceStmt = $pdo->prepare(
            "SELECT * FROM AssetInspectionEvidence WHERE inspection_id = ? ORDER BY uploaded_at, evidence_id"
        );
        $evidenceStmt->execute([$inspectionId]);
        $evidence = $evidenceStmt->fetchAll(PDO::FETCH_OBJ);


        $logStmt = $pdo->prepare(
            "SELECT l.*, CONCAT_WS(' ', u.first_name, u.last_name) AS actor_name
             FROM AssetInspectionActionLog l JOIN User u ON u.user_id = l.actor_id
             WHERE l.inspection_id = ? ORDER BY l.sequence_number"
        );
        $logStmt->execute([$inspectionId]);
        $logs = $logStmt->fetchAll(PDO::FETCH_OBJ);

        $inactiveEvidenceIds = [];
        foreach ($logs as $entry) {
            if (!in_array($entry->action_type, ['EvidenceRemoved', 'EvidenceReplaced'], true)) {
                continue;
            }
            $details = is_array($entry->details) ? $entry->details : json_decode((string) $entry->details, true);
            if (!is_array($details)) continue;
            $inactiveId = $entry->action_type === 'EvidenceReplaced'
                ? (int) ($details['replaced_evidence_id'] ?? $details['evidence_id'] ?? 0)
                : (int) ($details['evidence_id'] ?? 0);
            if ($inactiveId > 0) {
                $inactiveEvidenceIds[$inactiveId] = $entry->action_type === 'EvidenceReplaced' ? 'Superseded' : 'Removed';
            }
        }
        foreach ($evidence as $evidenceRecord) {
            $evidenceRecord->lifecycle_status = $inactiveEvidenceIds[(int) $evidenceRecord->evidence_id] ?? 'Active';
        }

        $actions = $pdo->prepare("SELECT a.*, " . self::CORRECTIVE_REVISION_SQL . " AS action_revision FROM AssetInspectionCorrectiveAction a WHERE a.inspection_id = ? ORDER BY a.corrective_action_id");
        $actions->execute([$inspectionId]);
        $correctiveActions = $actions->fetchAll(PDO::FETCH_OBJ);
        $acquisitionCatalog = $role === 'DivisionalTreasurer' && $inspection->status === 'Approved'
            ? $pdo->query("SELECT catalog_item_id, item_name, sku FROM AssetCatalogItem ORDER BY item_name, catalog_item_id")->fetchAll(PDO::FETCH_OBJ) : [];
        $q = $pdo->prepare("SELECT a.*, c.item_name AS catalog_name FROM ClubAssetAcquisition a JOIN AssetInspectionItem i ON i.inspection_item_id=a.inspection_item_id LEFT JOIN AssetCatalogItem c ON c.catalog_item_id=a.catalog_item_id WHERE i.inspection_id=? ORDER BY a.acquisition_id");
        $q->execute([$inspectionId]); $registeredAcquisitions = $q->fetchAll(PDO::FETCH_OBJ);
        return compact('inspection', 'items', 'findings', 'responses', 'evidence', 'logs', 'correctiveActions', 'acquisitionCatalog', 'registeredAcquisitions');
    }

    public function completeSourceSnapshot(int $inspectionId, int $treasurerId): array
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $treasurerId, 'DivisionalTreasurer', $inspection);
            if ($inspection->status !== 'Draft') {
                throw new RuntimeException('Only a Draft inspection can complete its source snapshot.');
            }
            $result = (new AssetInspectionItemModel())->snapshotSources($pdo, $inspectionId);
            $this->log($pdo, new AssetInspectionModel(), $inspectionId, $treasurerId,
                'DivisionalTreasurer', 'SourceInventorySnapshotted', 'Draft', 'Draft', $result);
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private function requireNoGeneratedFindings(PDO $pdo, int $inspectionId): void
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM AssetInspectionFinding WHERE inspection_id = ?");
        $stmt->execute([$inspectionId]);
        if ((int) $stmt->fetchColumn() > 0) {
            throw new RuntimeException('Inspection observations are locked after findings have been generated. Submit the inspection without changing the original observations.');
        }
    }

    public function resetDraftFindings(int $inspectionId, int $treasurerId): void
    {
        $pdo = $this->pdo(); $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $treasurerId, 'DivisionalTreasurer', $inspection);
            if ($inspection->status !== 'Draft') throw new RuntimeException('Only draft findings can be regenerated.');
            $check = $pdo->prepare("SELECT COUNT(*) FROM AssetInspectionEvidence WHERE inspection_id = ? AND finding_id IS NOT NULL");
            $check->execute([$inspectionId]);
            if ((int)$check->fetchColumn()) throw new RuntimeException('Finding-linked evidence history must be preserved. Cancel and create a fresh inspection instead.');
            $check = $pdo->prepare("SELECT COUNT(*) FROM AssetInspectionItem WHERE inspection_id = ? AND reconciliation_status <> 'None'");
            $check->execute([$inspectionId]);
            if ((int)$check->fetchColumn()) throw new RuntimeException('A reconciliation proposal exists. Cancel and recreate the draft to preserve its history.');
            $q = $pdo->prepare("SELECT finding_id, inspection_item_id, discrepancy_type, severity, system_notes FROM AssetInspectionFinding WHERE inspection_id = ?");
            $q->execute([$inspectionId]); $previous = $q->fetchAll(PDO::FETCH_ASSOC);
            $pdo->prepare("DELETE FROM AssetInspectionFinding WHERE inspection_id = ?")->execute([$inspectionId]);
            $this->log($pdo, new AssetInspectionModel(), $inspectionId, $treasurerId, 'DivisionalTreasurer', 'PhysicalObservationsSaved', 'Draft', 'Draft', ['reset_draft_findings' => $previous]);
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }

    public function cancelDraftInspection(int $inspectionId, int $treasurerId, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('Provide a cancellation reason.');
        }
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $treasurerId, 'DivisionalTreasurer', $inspection);
            if ($inspection->status !== 'Draft') {
                throw new RuntimeException('Only a Draft inspection can be cancelled.');
            }
            (new AssetInspectionModel())->transitionStatus(
                $pdo, $inspectionId, 'Cancelled', $treasurerId, 'DivisionalTreasurer',
                null, ['cancellation_reason' => $reason], 'InspectionCancelledByTreasurer'
            );
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /** Reject malformed quantities rather than silently coercing them to zero. */
    private function observationQuantity(array $row, string $field): int
    {
        $raw = $row[$field] ?? null;
        if ((!is_string($raw) && !is_int($raw)) || !preg_match('/^[0-9]+$/D', (string) $raw)
            || (float) $raw > 2147483647) {
            throw new InvalidArgumentException('Enter a whole, non-negative quantity for ' . $field . '.');
        }
        return (int) $raw;
    }

    private function validateLocationBreakdown(string $raw, int $physical, bool $multiple): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            if ($multiple && $physical > 0) throw new InvalidArgumentException('Enter counted quantities by location for a multiple-location observation.');
            return '';
        }
        if (strlen($raw) > 4000) throw new InvalidArgumentException('Location breakdown is too long.');
        $total = 0; $locations = []; $lines = [];
        foreach (preg_split('/\R/u', $raw) as $line) {
            if (trim($line) === '') continue;
            if (!preg_match('/^(.+?)\s*\|\s*([0-9]+)\s*$/u',trim($line),$match)) throw new InvalidArgumentException('Use one location per line, in the format Location | quantity.');
            $name = trim($match[1]); $qty = $this->observationQuantity(['quantity'=>$match[2]],'quantity');
            $key = strtolower($name);
            if ($name === '' || $qty < 1 || isset($locations[$key])) throw new InvalidArgumentException('Locations must be distinct, with positive counted quantities.');
            $locations[$key] = true; $total += $qty; $lines[] = $name . ' | ' . $qty;
        }
        if ($total !== $physical || ($multiple && count($lines) < 2)) throw new InvalidArgumentException('Location quantities must total the physical count; multiple locations require at least two entries.');
        return implode("\n",$lines);
    }

    private function validateObservedTags(string $raw, int $physical): string
    {
        $raw = trim($raw);
        if ($raw === '') return '';
        if (strlen($raw) > 8000) throw new InvalidArgumentException('Asset identifier list is too long.');
        $tags = []; $seen = [];
        foreach (preg_split('/\R/u',$raw) as $line) {
            $tag = trim($line); if ($tag === '') continue;
            $key = strtolower($tag);
            if (strlen($tag) > 120 || isset($seen[$key])) throw new InvalidArgumentException('Each unique asset tag must appear only once and be at most 120 characters.');
            $seen[$key] = true; $tags[] = $tag;
        }
        if (count($tags) > $physical) throw new InvalidArgumentException('The number of unique asset tags cannot exceed the physical quantity.');
        return implode("\n",$tags);
    }

    public function saveObservations(int $inspectionId, int $treasurerId, array $observations): void
    {
        if (!$observations) {
            throw new InvalidArgumentException('Enter at least one physical observation.');
        }
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $treasurerId, 'DivisionalTreasurer', $inspection);
            if ($inspection->status !== 'Draft' || $inspection->sources_snapshotted_at === null) {
                throw new RuntimeException('Observations can only be recorded in a Draft inspection after its source snapshot.');
            }
            $this->requireNoGeneratedFindings($pdo, $inspectionId);
            $pending = $pdo->prepare("SELECT COUNT(*) FROM AssetInspectionItem WHERE inspection_id = ? AND reconciliation_status = 'ProposedByTreasurer'");
            $pending->execute([$inspectionId]);
            if ((int)$pending->fetchColumn()) throw new RuntimeException('Withdraw existing reconciliation proposals before editing observations.');

            $update = $pdo->prepare(
                "UPDATE AssetInspectionItem
                 SET physical_quantity = ?, qty_excellent = ?, qty_good = ?, qty_fair = ?, qty_poor = ?,
                     storage_location = ?, custodian_name = ?, treasurer_notes = ?, verification_status = ?, verification_issues = ?, location_breakdown = ?, observed_asset_tags = ?
                 WHERE inspection_item_id = ? AND inspection_id = ?"
            );

            foreach ($observations as $itemId => $row) {
                if (!is_array($row)) throw new InvalidArgumentException('Invalid observation row.');
                $state = $row['verification_status'] ?? '';
                $issues = $row['verification_issues'] ?? [];
                if (!in_array($state, self::VERIFICATION_STATES, true) || !is_array($issues)
                    || count(array_filter($issues, static fn($issue) => is_string($issue) && in_array($issue, self::VERIFICATION_ISSUES, true))) !== count($issues)) {
                    throw new InvalidArgumentException('Select a valid verification status and issue for each asset.');
                }
                $issues = array_values(array_unique($issues));
                $physical = $this->observationQuantity($row, 'physical_quantity');
                $excellent = $this->observationQuantity($row, 'qty_excellent');
                $good = $this->observationQuantity($row, 'qty_good');
                $fair = $this->observationQuantity($row, 'qty_fair');
                $poor = $this->observationQuantity($row, 'qty_poor');
                if ($physical !== $excellent + $good + $fair + $poor) {
                    throw new InvalidArgumentException("Condition quantities must add up to the physical quantity for item #{$itemId}.");
                }
                $location = trim((string) ($row['storage_location'] ?? ''));
                $notes = trim((string) ($row['treasurer_notes'] ?? ''));
                $breakdown = $this->validateLocationBreakdown((string)($row['location_breakdown'] ?? ''), $physical, in_array('MultipleLocations',$issues,true));
                $tags = $this->validateObservedTags((string)($row['observed_asset_tags'] ?? ''), $physical);
                // Check the scoped source for every state, including Unchecked.
                $book = $pdo->prepare("SELECT book_quantity, source_type FROM AssetInspectionItem WHERE inspection_item_id = ? AND inspection_id = ?");
                $book->execute([(int)$itemId, $inspectionId]);
                $source = $book->fetch(PDO::FETCH_OBJ);
                if (!$source) throw new RuntimeException('Unknown inspection item.');
                if ($source->source_type === 'Discovered' && ($state !== 'Verified' || $physical < 1)) {
                    throw new InvalidArgumentException('A discovered asset must remain physically verified with positive quantity.');
                }
                if ($state === 'Unchecked') {
                    if ($physical !== 0 || $issues || $breakdown !== '' || $tags !== '' || $location !== '' || $notes !== '' || trim((string) ($row['custodian_name'] ?? '')) !== '') {
                        throw new InvalidArgumentException("Mark item #{$itemId} as verified or record an exception before entering observations.");
                    }
                } else {
                    if ($location === '') throw new InvalidArgumentException("Record the location or last known location for item #{$itemId}.");
                    if (in_array($state, ['Inaccessible','OnLoan','UnderRepair'], true) && $physical !== 0) {
                        throw new InvalidArgumentException("Unseen item #{$itemId} cannot have a physically counted quantity; use Partial if some units were seen.");
                    }
                    if ($state === 'Partial' && $physical < 1) throw new InvalidArgumentException('Use Inaccessible when no units could be checked.');
                    if (($state !== 'Verified' || $issues || $physical !== (int)$source->book_quantity) && $notes === '') {
                        throw new InvalidArgumentException("Explain the discrepancy or incomplete verification for item #{$itemId}.");
                    }
                }
                $update->execute([
                    $physical, $excellent, $good, $fair, $poor,
                    substr($location, 0, 150),
                    ($custodian = trim((string) ($row['custodian_name'] ?? ''))) !== '' ? substr($custodian, 0, 100) : null,
                    $notes !== '' ? $notes : null, $state, implode(',', $issues), $breakdown !== '' ? $breakdown : null, $tags !== '' ? $tags : null,
                    (int) $itemId, $inspectionId
                ]);
                if ($update->rowCount() !== 1) {
                    // MySQL may report zero for an unchanged row; verify existence.
                    $check = $pdo->prepare("SELECT inspection_item_id FROM AssetInspectionItem WHERE inspection_item_id = ? AND inspection_id = ?");
                    $check->execute([(int) $itemId, $inspectionId]);
                    if (!$check->fetchColumn()) {
                        throw new RuntimeException("Inspection item #{$itemId} does not belong to this inspection.");
                    }
                }
            }

            $allTags = $pdo->prepare("SELECT observed_asset_tags FROM AssetInspectionItem WHERE inspection_id = ? AND observed_asset_tags IS NOT NULL");
            $allTags->execute([$inspectionId]); $seen = [];
            foreach ($allTags->fetchAll(PDO::FETCH_COLUMN) as $list) foreach (explode("\n", $list) as $tag) {
                $key = strtolower(trim($tag));
                if ($key === '') continue;
                if (isset($seen[$key])) throw new InvalidArgumentException('The same unique asset identifier has been recorded more than once in this inspection: ' . $tag);
                $seen[$key] = true;
            }
            $this->log($pdo, new AssetInspectionModel(), $inspectionId, $treasurerId,
                'DivisionalTreasurer', 'PhysicalObservationsSaved' , 'Draft', 'Draft',
                ['updated_item_count' => count($observations)]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public function addDiscoveredItem(int $inspectionId, int $treasurerId, array $data): int
    {
        $name = trim((string) ($data['custom_item_name'] ?? ''));
        $provenance = trim((string) ($data['treasurer_notes'] ?? ''));
        if ($provenance === '') throw new InvalidArgumentException('Describe the discovered asset origin or state that ownership is unknown.');
        $location = trim((string) ($data['storage_location'] ?? ''));
        $physical = $this->observationQuantity($data, 'physical_quantity');
        $excellent = $this->observationQuantity($data, 'qty_excellent');
        $good = $this->observationQuantity($data, 'qty_good');
        $fair = $this->observationQuantity($data, 'qty_fair');
        $poor = $this->observationQuantity($data, 'qty_poor');
        if ($name === '' || strlen($name) > 200 || $location === '' || $physical < 1
            || $physical !== $excellent + $good + $fair + $poor) {
            throw new InvalidArgumentException('Enter the discovered asset name, location, positive physical quantity, and a matching condition breakdown.');
        }

        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $treasurerId, 'DivisionalTreasurer', $inspection);
            if ($inspection->status !== 'Draft' || $inspection->sources_snapshotted_at === null) {
                throw new RuntimeException('Discovered assets can only be added to a snapshotted Draft inspection.');
            }
            $this->requireNoGeneratedFindings($pdo, $inspectionId);
            $duplicate = $pdo->prepare("SELECT i.inspection_item_id FROM AssetInspectionItem i
                LEFT JOIN AssetCatalogItem c ON c.catalog_item_id = i.catalog_item_id
                WHERE i.inspection_id = ? AND LOWER(TRIM(COALESCE(c.item_name,i.registration_asset_name_snapshot,i.custom_item_name))) = LOWER(TRIM(?)) LIMIT 1");
            $duplicate->execute([$inspectionId, $name]);
            if ($duplicate->fetchColumn()) throw new InvalidArgumentException('This name already exists in the inspection. Update the existing physical quantity rather than counting it twice.');

            $stmt = $pdo->prepare(
                "INSERT INTO AssetInspectionItem
                 (inspection_id, source_type, custom_item_name, book_quantity, physical_quantity,
                  qty_excellent, qty_good, qty_fair, qty_poor, storage_location, custodian_name, treasurer_notes, verification_status)
                 VALUES (?, 'Discovered', ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, 'Verified')"
            );
            $stmt->execute([
                $inspectionId, substr($name, 0, 200), $physical, $excellent, $good, $fair, $poor,
                substr($location, 0, 150),
                ($custodian = trim((string) ($data['custodian_name'] ?? ''))) !== '' ? substr($custodian, 0, 100) : null,
                ($notes = trim((string) ($data['treasurer_notes'] ?? ''))) !== '' ? $notes : null
            ]);
            $itemId = (int) $pdo->lastInsertId();
            $this->log($pdo, new AssetInspectionModel(), $inspectionId, $treasurerId,
                'DivisionalTreasurer', 'DiscoveredAssetRecorded', 'Draft', 'Draft',
                ['inspection_item_id' => $itemId, 'asset_name' => $name]);
            $pdo->commit();
            return $itemId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Generate deterministic discrepancy records. Existing findings are never
     * updated, so repeat execution is idempotent and preserves original details.
     */
    public function generateFindings(int $inspectionId, int $treasurerId, bool $confirmEmpty = false): int
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $treasurerId, 'DivisionalTreasurer', $inspection);
            if ($inspection->status !== 'Draft' || $inspection->sources_snapshotted_at === null) {
                throw new RuntimeException('Findings can only be generated for a snapshotted Draft inspection.');
            }
            $incomplete = $pdo->prepare(
                "SELECT COUNT(*) FROM AssetInspectionItem
                 WHERE inspection_id = ? AND (verification_status = 'Unchecked' OR TRIM(storage_location) = '')"
            );
            $incomplete->execute([$inspectionId]);
            if ((int) $incomplete->fetchColumn() > 0) {
                throw new RuntimeException('Record physical observations and a storage location for every item before generating findings.');
            }

            $stmt = $pdo->prepare(
                "SELECT i.*, ci.item_name
                 FROM AssetInspectionItem i
                 LEFT JOIN AssetCatalogItem ci ON ci.catalog_item_id = i.catalog_item_id
                 WHERE i.inspection_id = ? ORDER BY i.inspection_item_id"
            );
            $stmt->execute([$inspectionId]);
            $items = $stmt->fetchAll(PDO::FETCH_OBJ);
            if (!$items && !$confirmEmpty) {
                // Submission re-runs generation. Reuse only a still-current,
                // explicitly recorded empty-inventory confirmation, never infer it.
                $latest = $pdo->prepare("SELECT action_type, details FROM AssetInspectionActionLog
                    WHERE inspection_id = ? AND action_type IN ('FindingsGenerated','PhysicalObservationsSaved','DiscoveredAssetRecorded','SourceInventorySnapshotted')
                    ORDER BY sequence_number DESC LIMIT 1");
                $latest->execute([$inspectionId]);
                $last = $latest->fetch(PDO::FETCH_OBJ);
                $details = $last ? json_decode((string)$last->details, true) : null;
                $confirmEmpty = $last && $last->action_type === 'FindingsGenerated'
                    && is_array($details) && ($details['empty_inventory_confirmed'] ?? false) === true;
                if (!$confirmEmpty) throw new RuntimeException('Explicitly confirm that the club has no physical assets before generating findings.');
            }
            $inserted = 0;

            foreach ($items as $item) {
                $name = $item->item_name ?: ($item->registration_asset_name_snapshot ?: $item->custom_item_name);
                $candidates = [];

                if ($item->verification_status !== 'Verified' || $item->verification_issues !== '') {
                    $candidates[] = ['VerificationException', 'High', 'Verification: ' . $item->verification_status
                        . ($item->verification_issues !== '' ? '; issues: ' . $item->verification_issues : '')
                        . '; physically counted ' . (int)$item->physical_quantity . ' of ' . (int)$item->book_quantity
                        . '. Inspector notes: ' . $item->treasurer_notes];
                }
                if ($item->verification_status === 'Verified' && in_array($item->source_type, ['CatalogStock','AcquiredAsset'], true)) {
                    if ((int) $item->physical_quantity < (int) $item->book_quantity) {
                        $short = (int) $item->book_quantity - (int) $item->physical_quantity;
                        $candidates[] = ['QuantityShortage', $this->severity($short, (int) $item->book_quantity),
                            "{$short} unit(s) fewer were physically present than recorded in club inventory."];
                    } elseif ((int) $item->physical_quantity > (int) $item->book_quantity) {
                        $surplus = (int) $item->physical_quantity - (int) $item->book_quantity;
                        $candidates[] = ['QuantitySurplus', 'Low',
                            "{$surplus} additional unit(s) were physically present compared with club inventory."];
                    }
                } elseif ($item->verification_status === 'Verified' && $item->source_type === 'RegistrationAsset') {
                    $difference = (int) $item->physical_quantity - (int) $item->book_quantity;
                    if ($difference < 0) {
                        $candidates[] = ['MissingRegistrationAsset', $this->severity(-$difference, (int) $item->book_quantity),
                            (-$difference) . ' registration-declared unit(s) were not physically verified.'];
                    } elseif ($difference > 0) {
                        $candidates[] = ['QuantitySurplus', 'Low',
                            $difference . ' additional registration-declared unit(s) were physically present.'];
                    }
                } elseif ($item->source_type === 'Discovered') {
                    $candidates[] = ['DiscoveredUnregistered', 'Medium',
                        'A physical asset was found that is not represented in the registration asset list or catalogue stock snapshot.'];
                }

                if ($item->source_type === 'RegistrationAsset' && $item->registration_asset_condition_snapshot) {
                    $rank = ['Excellent'=>0,'Good'=>1,'Fair'=>2,'Poor'=>3];
                    $oldRank = $rank[$item->registration_asset_condition_snapshot] ?? 3;
                    $worse = 0;
                    foreach (['Excellent','Good','Fair','Poor'] as $condition) {
                        $field = 'qty_' . strtolower($condition);
                        if ($rank[$condition] > $oldRank) $worse += (int)$item->$field;
                    }
                    if ($worse > 0) $candidates[] = ['ConditionDeterioration','Medium', $worse . ' physically counted unit(s) are worse than the registration snapshot condition ' . $item->registration_asset_condition_snapshot . '.'];
                }
                if ((int) $item->qty_fair > 0) {
                    $candidates[] = ['DamagedCondition', 'Medium',
                        (int) $item->qty_fair . ' unit(s) were recorded in Fair condition.'];
                }
                if ((int) $item->qty_poor > 0) {
                    $candidates[] = ['PoorCondition', 'High',
                        (int) $item->qty_poor . ' unit(s) were recorded in Poor condition.'];
                }

                foreach ($candidates as [$type, $severity, $notes]) {
                    $exists = $pdo->prepare(
                        "SELECT finding_id FROM AssetInspectionFinding
                         WHERE inspection_item_id = ? AND discrepancy_type = ? LIMIT 1"
                    );
                    $exists->execute([(int) $item->inspection_item_id, $type]);
                    if ($exists->fetchColumn()) continue;

                    $insert = $pdo->prepare(
                        "INSERT INTO AssetInspectionFinding
                         (inspection_id, inspection_item_id, discrepancy_type, severity, system_notes)
                         VALUES (?, ?, ?, ?, ?)"
                    );
                    $insert->execute([
                        $inspectionId, (int) $item->inspection_item_id, $type, $severity,
                        $name ? "{$name}: {$notes}" : $notes
                    ]);
                    $inserted++;
                }
            }

            $this->log($pdo, new AssetInspectionModel(), $inspectionId, $treasurerId,
                'DivisionalTreasurer', 'FindingsGenerated', 'Draft', 'Draft',
                ['new_findings' => $inserted, 'inspected_items' => count($items), 'empty_inventory_confirmed' => !$items && $confirmEmpty]);
            $pdo->commit();
            return $inserted;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private function severity(int $difference, int $bookQuantity): string
    {
        if ($bookQuantity < 1 || $difference >= $bookQuantity) return 'Critical';
        $ratio = $difference / $bookQuantity;
        if ($ratio >= 0.5) return 'High';
        if ($ratio >= 0.2) return 'Medium';
        return 'Low';
    }

    public function submitInspection(int $inspectionId, int $treasurerId): void
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $treasurerId, 'DivisionalTreasurer', $inspection);
            if ($inspection->status !== 'Draft' || $inspection->sources_snapshotted_at === null) {
                throw new RuntimeException('Only a completed Draft inspection can be submitted.');
            }

            $items = $pdo->prepare("SELECT COUNT(*) FROM AssetInspectionItem WHERE inspection_id = ?");
            $items->execute([$inspectionId]);
            $itemCount = (int)$items->fetchColumn();
            if ($inspection->inspection_date > date('Y-m-d')) throw new RuntimeException('An inspection cannot be submitted before its inspection date.');

            $incomplete = $pdo->prepare(
                "SELECT COUNT(*) FROM AssetInspectionItem
                 WHERE inspection_id = ? AND (verification_status = 'Unchecked' OR TRIM(storage_location) = '')"
            );
            $incomplete->execute([$inspectionId]);
            if ((int) $incomplete->fetchColumn() > 0) {
                throw new RuntimeException('Record a storage location or enter “Not located” for every inspected item before submission.');
            }

            // Do not allow a false zero-discrepancy acknowledgement by skipping generation.
            $latest = $pdo->prepare("SELECT action_type, details FROM AssetInspectionActionLog
                WHERE inspection_id = ? AND action_type IN ('FindingsGenerated','PhysicalObservationsSaved','DiscoveredAssetRecorded','SourceInventorySnapshotted')
                ORDER BY sequence_number DESC LIMIT 1");
            $latest->execute([$inspectionId]);
            $last = $latest->fetch(PDO::FETCH_OBJ);
            if (!$last || $last->action_type !== 'FindingsGenerated') {
                throw new RuntimeException('Generate findings after the latest observations before submitting the inspection.');
            }
            if ($itemCount === 0 && empty(json_decode((string)$last->details, true)['empty_inventory_confirmed'])) {
                throw new RuntimeException('Confirm the empty physical inventory and generate findings first.');
            }
            $this->requireSevereFindingEvidence($pdo, $inspectionId);
            $findingCount = $pdo->prepare("SELECT COUNT(*) FROM AssetInspectionFinding WHERE inspection_id = ?");
            $findingCount->execute([$inspectionId]);
            $count = (int) $findingCount->fetchColumn();

            $inspectionModel = new AssetInspectionModel();
            // A zero-discrepancy inspection is acknowledged by the assigned
            // Club President, not by the Treasurer who performed the inspection.

            $inspectionModel->transitionStatus(
                $pdo, $inspectionId, 'UnderPresidentReview', $treasurerId, 'DivisionalTreasurer',
                null, ['finding_count' => $count], 'InspectionSubmittedByTreasurer',
                $_SERVER['REMOTE_ADDR'] ?? null, substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)
            );

            $recipient = $pdo->prepare("SELECT email FROM User WHERE user_id = ? AND status = 'Active'");
            $recipient->execute([(int) $inspection->president_id]);
            $email = (string) $recipient->fetchColumn();
            if ($email !== '') {
                $inspectionModel->enqueueEmail(
                    $pdo, $inspectionId, (int) $inspection->president_id, $email,
                    'YouthNexus asset inspection requires your response',
                    '<p>An asset inspection requires your review. Sign in to YouthNexus to view the findings and submit explanations.</p>'
                );
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private function requireSevereFindingEvidence(PDO $pdo, int $inspectionId): void
    {
        $q = $pdo->prepare("SELECT finding_id, inspection_item_id FROM AssetInspectionFinding WHERE inspection_id = ? AND severity IN ('High','Critical')");
        $q->execute([$inspectionId]);
        foreach ($q->fetchAll(PDO::FETCH_OBJ) as $finding) {
            $files = $pdo->prepare("SELECT evidence_id, file_path, file_type, file_size_bytes, sha256_hash FROM AssetInspectionEvidence WHERE inspection_id = ? AND uploader_role = 'DivisionalTreasurer' AND (inspection_item_id = ? OR (finding_id = ? AND response_id IS NULL))");
            $files->execute([$inspectionId, $finding->inspection_item_id, $finding->finding_id]);
            $valid = false;
            foreach ($files->fetchAll(PDO::FETCH_OBJ) as $file) {
                try { $this->assertEvidenceIsActive($pdo, $inspectionId, (int)$file->evidence_id); }
                catch (RuntimeException $e) { continue; }
                try { $this->readVerifiedEvidence($file); $valid = true; break; }
                catch (RuntimeException $e) { continue; }
            }
            if (!$valid) throw new RuntimeException('Finding #' . $finding->finding_id . ' requires active photographic or documentary evidence before submission.');
        }
    }

    private function rejectDuplicateEvidence(PDO $pdo, int $inspectionId, string $hash, ?int $item, ?int $finding, ?int $response, ?int $exclude = null): void
    {
        $q = $pdo->prepare("SELECT evidence_id FROM AssetInspectionEvidence WHERE inspection_id = ? AND sha256_hash = ?");
        $q->execute([$inspectionId, $hash]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if ((int)$id === $exclude) continue;
            try { $this->assertEvidenceIsActive($pdo, $inspectionId, (int)$id); }
            catch (RuntimeException $e) { continue; }
            throw new InvalidArgumentException('This exact file is already active in this inspection. Use distinct evidence for another asset, or reference the existing attachment in your notes.');
        }
    }

    // A form is valid only for the response round in which it was rendered.
    public static function presidentResponseRoundToken(object $inspection): string
    {
        if ($inspection->status === 'UnderPresidentReview') return 'initial';
        if ($inspection->status === 'ClarificationRequested') {
            return 'clarification:' . hash('sha256', (string) $inspection->coordinator_notes);
        }
        return '';
    }

    /** A legacy clarification log has no finding_ids and still requires every finding. */
    public static function clarificationTargets(object $inspection, array $findings, array $logs): array
    {
        $all = array_map(static fn($f) => (int)$f->finding_id, $findings);
        if ($inspection->status !== 'ClarificationRequested') return $all;
        foreach (array_reverse($logs) as $entry) {
            if ($entry->action_type !== 'CoordinatorRequestedClarification') continue;
            $details = json_decode((string)$entry->details, true);
            if (!is_array($details) || ($details['clarification_prompt'] ?? null) !== (string)$inspection->coordinator_notes) {
                throw new RuntimeException('The active clarification request could not be verified.');
            }
            if (!array_key_exists('finding_ids', $details)) return $all;
            $targets = $details['finding_ids'];
            if (!is_array($targets) || !$targets || array_diff($targets, $all)) {
                throw new RuntimeException('The active clarification targets are invalid.');
            }
            return array_values(array_unique(array_map('intval', $targets)));
        }
        // Older active rounds may predate the request-log format.
        return $all;
    }

    private function currentClarificationTargets(PDO $pdo, object $inspection): array
    {
        $id = (int)$inspection->inspection_id;
        $q = $pdo->prepare("SELECT finding_id FROM AssetInspectionFinding WHERE inspection_id = ? ORDER BY finding_id");
        $q->execute([$id]);
        $findings = $q->fetchAll(PDO::FETCH_OBJ);
        $q = $pdo->prepare("SELECT action_type, details FROM AssetInspectionActionLog WHERE inspection_id = ? AND action_type = 'CoordinatorRequestedClarification' ORDER BY sequence_number");
        $q->execute([$id]);
        return self::clarificationTargets($inspection, $findings, $q->fetchAll(PDO::FETCH_OBJ));
    }

    public function submitPresidentResponse(int $inspectionId, int $findingId, int $presidentId, string $explanation, string $expectedRound): int
    {
        $explanation = trim($explanation);
        if (strlen($explanation) < 10) {
            throw new InvalidArgumentException('Please provide an explanation of at least 10 characters.');
        }
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $presidentId, 'ClubPresident', $inspection);
            if (!in_array($inspection->status, ['UnderPresidentReview', 'ClarificationRequested'], true)) {
                throw new RuntimeException('The inspection is not currently accepting president responses.');
            }
            if (!hash_equals(self::presidentResponseRoundToken($inspection), $expectedRound)) {
                throw new RuntimeException('The response round has changed. Review the current request and submit again.');
            }

            $finding = $pdo->prepare("SELECT finding_id FROM AssetInspectionFinding WHERE finding_id = ? AND inspection_id = ? FOR UPDATE");
            $finding->execute([$findingId, $inspectionId]);
            if (!$finding->fetchColumn()) {
                throw new RuntimeException('The selected finding does not belong to this inspection.');
            }

            $isClarification = $inspection->status === 'ClarificationRequested';
            $targets = $isClarification ? $this->currentClarificationTargets($pdo, $inspection) : [];
            if ($isClarification && !in_array($findingId, $targets, true)) {
                throw new RuntimeException('This finding was not selected for the current clarification round.');
            }
            if (!$isClarification) {
                $alreadyResponded = $pdo->prepare(
                    "SELECT 1 FROM AssetInspectionFindingResponse
                     WHERE finding_id = ? AND is_clarification = 0 LIMIT 1"
                );
                $alreadyResponded->execute([$findingId]);
            } else {
                $alreadyResponded = $pdo->prepare(
                    "SELECT 1 FROM AssetInspectionFindingResponse
                     WHERE finding_id = ? AND is_clarification = 1 AND clarification_prompt = ?
                     LIMIT 1"
                );
                $alreadyResponded->execute([$findingId, (string) $inspection->coordinator_notes]);
            }
            if ($alreadyResponded->fetchColumn()) {
                throw new RuntimeException('A response has already been submitted for this finding in the current response round.');
            }

            $roundStmt = $pdo->prepare(
                "SELECT COALESCE(MAX(response_round), 0) + 1
                 FROM AssetInspectionFindingResponse WHERE finding_id = ?"
            );
            $roundStmt->execute([$findingId]);
            $round = (int) $roundStmt->fetchColumn();
            $insert = $pdo->prepare(
                "INSERT INTO AssetInspectionFindingResponse
                 (finding_id, inspection_id, president_id, response_round, explanation,
                  is_clarification, clarification_requested_by, clarification_prompt)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $insert->execute([
                $findingId, $inspectionId, $presidentId, $round, $explanation,
                $isClarification ? 1 : 0,
                $isClarification ? (int) $inspection->coordinator_id : null,
                $isClarification ? (string) $inspection->coordinator_notes : null
            ]);
            $responseId = (int) $pdo->lastInsertId();

            $targetFilter = $isClarification ? ' AND f.finding_id IN (' . implode(',', array_fill(0, count($targets), '?')) . ')' : '';
            $remaining = $pdo->prepare(
                "SELECT COUNT(*) FROM AssetInspectionFinding f
                 WHERE f.inspection_id = ?" . $targetFilter . "
                   AND NOT EXISTS (
                     SELECT 1 FROM AssetInspectionFindingResponse r
                     WHERE r.finding_id = f.finding_id
                       AND r.response_round = (
                         SELECT MAX(r2.response_round) FROM AssetInspectionFindingResponse r2
                         WHERE r2.finding_id = f.finding_id
                       )
                       AND (
                         ? = 0
                         OR (r.is_clarification = 1 AND r.clarification_prompt = ?)
                       )
                   )"
            );
            $remaining->execute(array_merge([$inspectionId], $targets, [
                $isClarification ? 1 : 0,
                $isClarification ? (string) $inspection->coordinator_notes : null
            ]));
            $allResponded = (int) $remaining->fetchColumn() === 0;

            $this->log($pdo, new AssetInspectionModel(), $inspectionId, $presidentId,
                'ClubPresident', $isClarification ? 'PresidentClarificationSubmitted' : 'PresidentFindingResponseSubmitted',
                (string) $inspection->status, (string) $inspection->status,
                ['finding_id' => $findingId, 'response_id' => $responseId, 'response_round' => $round]);

            if ($allResponded) {
                if (!$isClarification && $inspection->acknowledgement_type === 'None') {
                    $pdo->prepare(
                        "UPDATE AssetInspection
                         SET acknowledgement_type = 'FindingResponse',
                             acknowledgement_by = ?, acknowledged_at = NOW()
                         WHERE inspection_id = ? AND acknowledgement_type = 'None'"
                    )->execute([$presidentId, $inspectionId]);
                }
                $inspectionModel = new AssetInspectionModel();
                $inspectionModel->transitionStatus(
                    $pdo, $inspectionId,
                    $isClarification ? 'PresidentClarified' : 'PresidentResponded',
                    $presidentId, 'ClubPresident',
                    null, ['response_count' => $this->countLatestResponses($pdo, $inspectionId)],
                    $isClarification ? 'PresidentSubmittedClarification' : 'PresidentSubmittedResponses'
                );
                $this->enqueueNotice(
                    $pdo, $inspectionModel, $inspectionId, (int) $inspection->coordinator_id,
                    'YouthNexus inspection response is ready for review',
                    '<p>The Club President has completed the inspection responses. Sign in to YouthNexus to review the findings.</p>'
                );
            }
            $pdo->commit();
            return $responseId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public function confirmNoDiscrepancies(int $inspectionId, int $presidentId): void
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $presidentId, 'ClubPresident', $inspection);
            if ($inspection->status !== 'UnderPresidentReview') {
                throw new RuntimeException('This inspection is not awaiting president acknowledgement.');
            }
            $count = $pdo->prepare("SELECT COUNT(*) FROM AssetInspectionFinding WHERE inspection_id = ?");
            $count->execute([$inspectionId]);
            if ((int) $count->fetchColumn() !== 0) {
                throw new RuntimeException('This inspection contains findings and requires finding-by-finding responses.');
            }
            $pdo->prepare(
                "UPDATE AssetInspection
                 SET acknowledgement_type = 'ZeroDiscrepancyConfirmation',
                     acknowledgement_by = ?, acknowledged_at = NOW()
                 WHERE inspection_id = ? AND acknowledgement_type = 'None'"
            )->execute([$presidentId, $inspectionId]);

            $inspectionModel = new AssetInspectionModel();
            $inspectionModel->transitionStatus(
                $pdo, $inspectionId, 'PresidentResponded', $presidentId, 'ClubPresident',
                null, ['zero_discrepancy_confirmed' => true], 'PresidentConfirmedNoDiscrepancies'
            );
            $this->enqueueNotice(
                $pdo, $inspectionModel, $inspectionId, (int) $inspection->coordinator_id,
                'YouthNexus zero-discrepancy inspection is ready for review',
                '<p>The Club President has acknowledged an inspection with no recorded discrepancies. Sign in to YouthNexus to review and decide the inspection.</p>'
            );
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private function countLatestResponses(PDO $pdo, int $inspectionId): int
    {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM AssetInspectionFinding f
             WHERE f.inspection_id = ? AND EXISTS (
               SELECT 1 FROM AssetInspectionFindingResponse r
               WHERE r.finding_id = f.finding_id
                 AND r.response_round = (SELECT MAX(r2.response_round)
                     FROM AssetInspectionFindingResponse r2 WHERE r2.finding_id = f.finding_id)
             )"
        );
        $stmt->execute([$inspectionId]);
        return (int) $stmt->fetchColumn();
    }

    public function openCoordinatorReview(int $inspectionId, int $coordinatorId): void
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $coordinatorId, 'DivisionalCoordinator', $inspection);
            (new AssetInspectionModel())->transitionStatus(
                $pdo, $inspectionId, 'UnderCoordinatorReview', $coordinatorId, 'DivisionalCoordinator',
                null, [], 'CoordinatorReviewOpened'
            );
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public function requestClarification(int $inspectionId, int $coordinatorId, string $prompt, ?array $findingIds = null): void
    {
        $prompt = trim($prompt);
        if (strlen($prompt) < 10 || strlen($prompt) > 4000) {
            throw new InvalidArgumentException('Provide a clarification request between 10 and 4000 bytes.');
        }
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $coordinatorId, 'DivisionalCoordinator', $inspection);
            if ($inspection->status !== 'UnderCoordinatorReview') {
                throw new RuntimeException('Clarification can only be requested during Coordinator review.');
            }
            $pending = $pdo->prepare("SELECT finding_id FROM AssetInspectionFinding WHERE inspection_id = ? AND coordinator_decision = 'Pending' ORDER BY finding_id");
            $pending->execute([$inspectionId]);
            $eligible = array_map('intval', $pending->fetchAll(PDO::FETCH_COLUMN));
            // Existing non-browser callers may omit targets: select all pending findings.
            $targets = $findingIds === null ? $eligible : [];
            foreach ($findingIds ?? [] as $id) {
                if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]*$/D', (string)$id)
                    || (string)(int)$id !== (string)$id || !in_array((int)$id, $eligible, true)) {
                    throw new InvalidArgumentException('Select only pending findings belonging to this inspection.');
                }
                $targets[] = (int)$id;
            }
            $targets = array_values(array_unique($targets));
            if (!$targets) throw new InvalidArgumentException('Select at least one pending finding for clarification.');
            $duplicatePrompt = $pdo->prepare(
                "SELECT COUNT(*) FROM AssetInspectionActionLog
                 WHERE inspection_id = ? AND action_type = 'CoordinatorRequestedClarification'
                   AND JSON_UNQUOTE(JSON_EXTRACT(details, '$.clarification_prompt')) = ?"
            );
            $duplicatePrompt->execute([$inspectionId, $prompt]);
            if ((int) $duplicatePrompt->fetchColumn() > 0) {
                throw new RuntimeException('Use a new clarification prompt for each clarification round so responses remain distinguishable.');
            }
            $inspectionModel = new AssetInspectionModel();
            $inspectionModel->transitionStatus(
                $pdo, $inspectionId, 'ClarificationRequested', $coordinatorId, 'DivisionalCoordinator',
                $prompt, ['clarification_prompt' => $prompt, 'finding_ids' => $targets], 'CoordinatorRequestedClarification'
            );
            $this->enqueueNotice(
                $pdo, $inspectionModel, $inspectionId, (int) $inspection->president_id,
                'YouthNexus inspection clarification requested',
                '<p>The Divisional Coordinator requested clarification. Sign in to YouthNexus to provide clarification responses to the selected findings.</p>'
            );
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public function decideFinding(int $inspectionId, int $findingId, int $coordinatorId, string $decision, string $notes): void
    {
        $allowed = ['AcceptExplanation', 'RequireReinspection', 'EscalateToBoard', 'Dismissed'];
        if (!in_array($decision, $allowed, true) || trim($notes) === '') {
            throw new InvalidArgumentException('Select a valid finding decision and provide decision notes.');
        }
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $coordinatorId, 'DivisionalCoordinator', $inspection);
            if (!in_array($inspection->status, ['UnderCoordinatorReview', 'Escalated'], true)) {
                throw new RuntimeException('Findings can only be decided during coordinator review or escalation review.');
            }

            $stmt = $pdo->prepare(
                "UPDATE AssetInspectionFinding
                 SET coordinator_decision = ?, coordinator_decision_notes = ?, coordinator_decision_at = NOW()
                 WHERE finding_id = ? AND inspection_id = ? AND coordinator_decision = 'Pending'"
            );
            $stmt->execute([$decision, trim($notes), $findingId, $inspectionId]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('This finding has already been decided or does not belong to the inspection.');
            }

            $this->log($pdo, new AssetInspectionModel(), $inspectionId, $coordinatorId,
                'DivisionalCoordinator', 'FindingDecisionRecorded', (string) $inspection->status,
                (string) $inspection->status, ['finding_id' => $findingId, 'decision' => $decision, 'notes' => $notes]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public function finalizeCoordinatorReview(
        int $inspectionId,
        int $coordinatorId,
        string $outcome,
        string $notes
    ): void {
        if (!in_array($outcome, ['approve', 'reinspection', 'escalate'], true) || trim($notes) === '') {
            throw new InvalidArgumentException('Select an overall inspection outcome and provide coordinator notes.');
        }
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $coordinatorId, 'DivisionalCoordinator', $inspection);
            if ($inspection->status !== 'UnderCoordinatorReview') {
                throw new RuntimeException('The inspection is not awaiting a final coordinator decision.');
            }

            $pending = $pdo->prepare(
                "SELECT COUNT(*) FROM AssetInspectionFinding
                 WHERE inspection_id = ? AND coordinator_decision = 'Pending'"
            );
            $pending->execute([$inspectionId]);
            if ((int) $pending->fetchColumn() > 0) {
                throw new RuntimeException('Record a decision for every finding before finalising the inspection.');
            }

            $pendingReconciliation = $pdo->prepare(
                "SELECT COUNT(*) FROM AssetInspectionItem
                 WHERE inspection_id = ? AND reconciliation_status = 'ProposedByTreasurer'"
            );
            $pendingReconciliation->execute([$inspectionId]);
            if ((int) $pendingReconciliation->fetchColumn() > 0) {
                throw new RuntimeException('Resolve all reconciliation proposals before finalising the inspection.');
            }

            $decisions = $pdo->prepare(
                "SELECT coordinator_decision FROM AssetInspectionFinding WHERE inspection_id = ?"
            );
            $decisions->execute([$inspectionId]);
            $values = $decisions->fetchAll(PDO::FETCH_COLUMN);

            if (in_array('EscalateToBoard', $values, true) && $outcome !== 'escalate') {
                throw new RuntimeException('At least one finding requires zonal escalation; the overall outcome must be Escalate.');
            }
            if (in_array('RequireReinspection', $values, true) && $outcome === 'approve') {
                throw new RuntimeException('At least one finding requires reinspection; the inspection cannot be approved as-is.');
            }

            $target = [
                'approve' => 'Approved',
                'reinspection' => 'ReinspectionRequested',
                'escalate' => 'Escalated',
            ][$outcome];
            $inspectionModel = new AssetInspectionModel();
            $zonalReviewers = [];
            if ($outcome === 'escalate') {
                $q = $pdo->prepare("SELECT u.user_id FROM User u JOIN Division d ON d.zonal_id=u.zonal_id WHERE d.division_id=? AND u.role='ZonalCoordinator' AND u.status='Active' ORDER BY u.user_id FOR UPDATE");
                $q->execute([(int)$inspection->division_id]); $zonalReviewers = $q->fetchAll(PDO::FETCH_COLUMN);
                if (!$zonalReviewers) throw new RuntimeException('No active Zonal Coordinator is assigned to this zone. Escalation cannot be routed.');
            }
            $inspectionModel->transitionStatus(
                $pdo, $inspectionId, $target, $coordinatorId, 'DivisionalCoordinator',
                trim($notes), [
                    'overall_outcome' => $outcome,
                    'finding_count' => count($values),
                    'notes' => trim($notes),
                ], 'CoordinatorFinalDecision'
            );
            $this->enqueueNotice(
                $pdo, $inspectionModel, $inspectionId, (int) $inspection->president_id,
                'YouthNexus asset inspection decision recorded',
                '<p>The Divisional Coordinator has recorded the overall inspection outcome. Sign in to YouthNexus to view the decision.</p>'
            );
            foreach ($zonalReviewers as $reviewerId) $this->enqueueNotice($pdo,$inspectionModel,$inspectionId,(int)$reviewerId,
                'YouthNexus inspection escalated for zonal review','<p>An inspection in your zone requires escalation review. Sign in to YouthNexus.</p>');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public function resolveEscalation(int $inspectionId, int $coordinatorId, string $outcome, string $notes, string $expectedRevision = ''): void
    {
        if (!in_array($outcome, ['approve', 'reinspection'], true) || trim($notes) === '') {
            throw new InvalidArgumentException('Select an escalation outcome and record final closure notes.');
        }
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $coordinatorId, 'DivisionalCoordinator', $inspection);
            if ($inspection->status !== 'Escalated') {
                throw new RuntimeException('Only an escalated inspection can receive an escalation outcome.');
            }
            $pending = $pdo->prepare(
                "SELECT COUNT(*) FROM AssetInspectionFinding
                 WHERE inspection_id = ? AND coordinator_decision = 'Pending'"
            );
            $pending->execute([$inspectionId]);
            if ((int) $pending->fetchColumn() > 0) {
                throw new RuntimeException('Complete all finding decisions before resolving the escalation.');
            }
            $pendingReconciliation = $pdo->prepare(
                "SELECT COUNT(*) FROM AssetInspectionItem
                 WHERE inspection_id = ? AND reconciliation_status = 'ProposedByTreasurer'"
            );
            $pendingReconciliation->execute([$inspectionId]);
            if ((int) $pendingReconciliation->fetchColumn() > 0) {
                throw new RuntimeException('Resolve all reconciliation proposals before resolving the escalation.');
            }

            $target = $outcome === 'approve' ? 'Approved' : 'ReinspectionRequested';
            $inspectionModel = new AssetInspectionModel();
            $inspectionModel->transitionStatus(
                $pdo, $inspectionId, $target, $coordinatorId, 'DivisionalCoordinator',
                trim($notes), ['escalation_outcome' => $outcome, 'notes' => trim($notes), 'expected_zonal_review_sequence'=>$expectedRevision],
                'EscalationResolved'
            );
            $this->enqueueNotice(
                $pdo, $inspectionModel, $inspectionId, (int) $inspection->president_id,
                'YouthNexus escalated inspection has an outcome',
                '<p>The escalated inspection has received a final outcome. Sign in to YouthNexus to view the decision.</p>'
            );
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public function proposeReconciliation(int $inspectionId, int $sourceItemId, int $targetCatalogItemId, int $quantity, int $treasurerId): void
    {
        if ($quantity < 1) throw new InvalidArgumentException('The proposed absorbed quantity must be positive.');
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $treasurerId, 'DivisionalTreasurer', $inspection);
            if ($inspection->status !== 'Draft') {
                throw new RuntimeException('Reconciliation proposals must be recorded before inspection submission.');
            }
            $this->requireNoGeneratedFindings($pdo, $inspectionId);

            $source = $pdo->prepare("SELECT * FROM AssetInspectionItem WHERE inspection_item_id = ? AND inspection_id = ? FOR UPDATE");
            $source->execute([$sourceItemId, $inspectionId]);
            $item = $source->fetch(PDO::FETCH_OBJ);
            if (!$item || $item->verification_status !== 'Verified' || $item->verification_issues !== '' || !in_array($item->source_type, ['RegistrationAsset', 'Discovered'], true)) {
                throw new RuntimeException('Only registration or discovered assets can be reconciled.');
            }
            if ($quantity > (int) $item->physical_quantity) {
                throw new InvalidArgumentException('The proposed quantity cannot exceed the physical quantity of the source asset.');
            }

            $target = $pdo->prepare("SELECT * FROM AssetInspectionItem WHERE inspection_item_id = ? AND inspection_id = ? FOR UPDATE");
            $target->execute([$targetCatalogItemId, $inspectionId]);
            $catalog = $target->fetch(PDO::FETCH_OBJ);
            if (!$catalog || $catalog->source_type !== 'CatalogStock' || $catalog->verification_status !== 'Verified' || $catalog->verification_issues !== '' || $quantity > (int)$catalog->book_quantity - (int)$catalog->physical_quantity) {
                throw new RuntimeException('Choose a catalogue-stock item from this same inspection.');
            }

            $pdo->prepare(
                "UPDATE AssetInspectionItem
                 SET reconciliation_status = 'ProposedByTreasurer',
                     reconciled_with_item_id = ?, proposed_absorbed_quantity = ?, approved_absorbed_quantity = 0
                 WHERE inspection_item_id = ?"
            )->execute([$targetCatalogItemId, $quantity, $sourceItemId]);

            $this->log($pdo, new AssetInspectionModel(), $inspectionId, $treasurerId,
                'DivisionalTreasurer', 'ReconciliationProposed', 'Draft', 'Draft',
                ['source_item_id' => $sourceItemId, 'target_item_id' => $targetCatalogItemId, 'quantity' => $quantity]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public function withdrawReconciliation(int $inspectionId, int $sourceItemId, int $treasurerId): void
    {
        $pdo = $this->pdo(); $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo,$treasurerId,'DivisionalTreasurer',$inspection);
            if ($inspection->status !== 'Draft') throw new RuntimeException('Only draft reconciliation proposals can be withdrawn.');
            $q = $pdo->prepare("SELECT * FROM AssetInspectionItem WHERE inspection_item_id=? AND inspection_id=? AND reconciliation_status='ProposedByTreasurer' FOR UPDATE");
            $q->execute([$sourceItemId,$inspectionId]); $row = $q->fetch(PDO::FETCH_OBJ);
            if (!$row) throw new RuntimeException('No pending proposal for this item.');
            $pdo->prepare("UPDATE AssetInspectionItem SET reconciliation_status='None', reconciled_with_item_id=NULL, proposed_absorbed_quantity=0, approved_absorbed_quantity=0 WHERE inspection_item_id=? AND inspection_id=?")
                ->execute([$sourceItemId,$inspectionId]);
            $this->log($pdo,new AssetInspectionModel(),$inspectionId,$treasurerId,'DivisionalTreasurer','ReconciliationWithdrawn','Draft','Draft',['source_item_id'=>$sourceItemId,'target_item_id'=>$row->reconciled_with_item_id,'quantity'=>$row->proposed_absorbed_quantity]);
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }

    // Recheck the submitted observations, not just the original draft proposal.
    public static function reconciliationApprovalError(object $source, object $target, int $alreadyApproved = 0): ?string
    {
        if (!in_array($source->source_type, ['RegistrationAsset', 'Discovered'], true)
            || $source->verification_status !== 'Verified' || $target->verification_status !== 'Verified'
            || $source->verification_issues !== '' || $target->verification_issues !== '') {
            return 'Both assets must be fully verified without unresolved verification issues.';
        }
        $quantity = (int) $source->proposed_absorbed_quantity;
        if ($quantity < 1 || $quantity > (int) $source->physical_quantity) {
            return 'The proposed quantity must be positive and cannot exceed the source physical quantity.';
        }
        $shortage = max(0, (int) $target->book_quantity - (int) $target->physical_quantity);
        if ($alreadyApproved + $quantity > $shortage) {
            return 'The approved reconciliation total would exceed the catalogue shortage.';
        }
        return null;
    }

    public function decideReconciliation(int $inspectionId, int $sourceItemId, int $coordinatorId, bool $approve, string $notes): void
    {
        if (trim($notes) === '') {
            throw new InvalidArgumentException('Provide coordinator notes for the reconciliation decision.');
        }
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $coordinatorId, 'DivisionalCoordinator', $inspection);
            if (!in_array($inspection->status, ['UnderCoordinatorReview', 'Escalated'], true)) {
                throw new RuntimeException('Reconciliation can only be decided during coordinator review.');
            }

            $stmt = $pdo->prepare("SELECT * FROM AssetInspectionItem WHERE inspection_item_id = ? AND inspection_id = ? FOR UPDATE");
            $stmt->execute([$sourceItemId, $inspectionId]);
            $source = $stmt->fetch(PDO::FETCH_OBJ);
            if (!$source || $source->reconciliation_status !== 'ProposedByTreasurer' || !$source->reconciled_with_item_id) {
                throw new RuntimeException('There is no pending reconciliation proposal for this item.');
            }

            // Serialize all approvals targeting the same catalogue item by locking
            // the target row before computing the aggregate approved quantity.
            $targetStmt = $pdo->prepare("SELECT * FROM AssetInspectionItem WHERE inspection_item_id = ? FOR UPDATE");
            $targetStmt->execute([(int) $source->reconciled_with_item_id]);
            $target = $targetStmt->fetch(PDO::FETCH_OBJ);
            if (!$target || (int)$target->inspection_id !== $inspectionId || $target->source_type !== 'CatalogStock') {
                throw new RuntimeException('The reconciliation target is invalid.');
            }

            $status = $approve ? 'ApprovedByCoordinator' : 'RejectedByCoordinator';
            $approved = 0;
            if ($approve) {
                $sum = $pdo->prepare(
                    "SELECT COALESCE(SUM(approved_absorbed_quantity), 0)
                     FROM AssetInspectionItem
                     WHERE reconciled_with_item_id = ? AND reconciliation_status = 'ApprovedByCoordinator'
                       AND inspection_item_id <> ?"
                );
                $sum->execute([(int) $target->inspection_item_id, $sourceItemId]);
                $alreadyApproved = (int) $sum->fetchColumn();
                $error = self::reconciliationApprovalError($source, $target, $alreadyApproved);
                if ($error !== null) {
                    throw new RuntimeException($error);
                }
                $approved = (int) $source->proposed_absorbed_quantity;
            }

            $pdo->prepare(
                "UPDATE AssetInspectionItem
                 SET reconciliation_status = ?, approved_absorbed_quantity = ?
                 WHERE inspection_item_id = ?"
            )->execute([$status, $approved, $sourceItemId]);

            $this->log($pdo, new AssetInspectionModel(), $inspectionId, $coordinatorId,
                'DivisionalCoordinator', $approve ? 'ReconciliationApproved' : 'ReconciliationRejected',
                (string) $inspection->status, (string) $inspection->status,
                ['source_item_id' => $sourceItemId, 'target_item_id' => (int) $target->inspection_item_id,
                 'approved_quantity' => $approved, 'notes' => trim($notes)]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Evidence actions are permitted only in the same workflow stages as uploads.
     * President response evidence is the sole post-response exception.
     */
    /** Derive the club work sub-state from immutable audit entries. Existing actions default to Treasurer-managed. */
    public static function clubCorrectiveState(int $actionId, array $logs): array
    {
        $state = ['club_managed'=>false, 'due_date'=>null, 'report'=>null, 'progress'=>null, 'cycle_sequence'=>0, 'return_notes'=>null];
        foreach ($logs as $log) {
            $d = json_decode((string)$log->details, true);
            if (!is_array($d) || (int)($d['action_id'] ?? 0) !== $actionId) continue;
            switch ($log->action_type) {
                case 'CorrectiveActionProposed':
                    $state['club_managed'] = ($d['responsible_party'] ?? '') === 'Club';
                    $state['due_date'] = $d['due_date'] ?? null;
                    break;
                case 'CorrectiveActionUpdated':
                    if (in_array($d['operation'] ?? '', ['authorize','return'], true)) {
                        $state['report'] = $state['progress'] = null;
                        $state['cycle_sequence'] = (int)$log->sequence_number;
                        $state['return_notes'] = ($d['operation'] === 'return') ? ($d['notes'] ?? '') : null;
                    }
                    break;
                case 'CorrectiveClubProgressReported': $state['progress'] = $d; break;
                case 'CorrectiveClubCompletionReported': $state['report'] = $d; break;
                case 'CorrectiveClubCompletionReturned':
                    $state['report'] = $state['progress'] = null;
                    $state['cycle_sequence'] = (int)$log->sequence_number;
                    $state['return_notes'] = $d['notes'] ?? '';
                    break;
            }
        }
        return $state;
    }

    private function correctiveLogs(PDO $pdo, int $inspectionId): array
    {
        $q = $pdo->prepare("SELECT action_type, sequence_number, details FROM AssetInspectionActionLog WHERE inspection_id = ? ORDER BY sequence_number");
        $q->execute([$inspectionId]);
        return $q->fetchAll(PDO::FETCH_OBJ);
    }

    private function verifyClubCompletionEvidence(PDO $pdo, int $inspectionId, object $action, array $state): void
    {
        $evidenceId = (int)($state['report']['evidence_id'] ?? 0);
        $q = $pdo->prepare("SELECT * FROM AssetInspectionEvidence WHERE inspection_id = ? AND evidence_id = ? AND finding_id = ? AND uploader_role = 'ClubPresident' AND response_id IS NULL AND inspection_item_id IS NULL");
        $q->execute([$inspectionId, $evidenceId, $action->finding_id]); $file = $q->fetch(PDO::FETCH_OBJ);
        if (!$file) throw new RuntimeException('Club completion evidence is unavailable. Return the action for a new report.');
        $this->assertEvidenceIsActive($pdo, $inspectionId, $evidenceId);
        $this->readVerifiedEvidence($file);
    }

    public function reportClubCorrective(int $inspectionId, int $actionId, int $presidentId, string $operation, string $notes, string $revision, ?int $evidenceId): void
    {
        $notes = trim($notes);
        if ($notes === '' || strlen($notes) > 4000 || !in_array($operation, ['progress','complete'], true)) {
            throw new InvalidArgumentException('Choose a report type and provide notes (maximum 4000 bytes).');
        }
        $pdo = $this->pdo(); $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $presidentId, 'ClubPresident', $inspection);
            $q = $pdo->prepare("SELECT a.*, " . self::CORRECTIVE_REVISION_SQL . " AS action_revision FROM AssetInspectionCorrectiveAction a WHERE a.inspection_id = ? AND a.corrective_action_id = ? FOR UPDATE");
            $q->execute([$inspectionId, $actionId]); $action = $q->fetch(PDO::FETCH_OBJ);
            $logs = $this->correctiveLogs($pdo, $inspectionId);
            $state = self::clubCorrectiveState($actionId, $logs);
            if ($inspection->status !== 'Approved' || !$action || $action->status !== 'Authorized'
                || $action->action_type === 'AdjustCatalogStock' || !$state['club_managed'] || $state['report'] !== null
                || $revision !== (string)$action->action_revision) {
                throw new RuntimeException('This corrective action is not accepting this club report. Reload the current action.');
            }
            if ($operation === 'complete' && !$evidenceId) throw new InvalidArgumentException('Upload and select completion evidence first.');
            if ($evidenceId !== null) {
                $linked = false;
                foreach ($logs as $entry) {
                    if ($entry->action_type !== 'EvidenceUploaded' || (int)$entry->sequence_number <= $state['cycle_sequence']) continue;
                    $d = json_decode((string)$entry->details, true);
                    if ((int)($d['action_id'] ?? 0) === $actionId && (int)($d['evidence_id'] ?? 0) === $evidenceId) $linked = true;
                }
                if (!$linked) throw new RuntimeException('Select evidence uploaded for this corrective-action cycle.');
                $q = $pdo->prepare("SELECT * FROM AssetInspectionEvidence WHERE inspection_id = ? AND evidence_id = ? AND finding_id = ? AND uploader_id = ? AND uploader_role = 'ClubPresident' AND response_id IS NULL AND inspection_item_id IS NULL");
                $q->execute([$inspectionId, $evidenceId, $action->finding_id, $presidentId]); $file = $q->fetch(PDO::FETCH_OBJ);
                if (!$file) throw new RuntimeException('The selected evidence is not available for this action.');
                $this->assertEvidenceIsActive($pdo, $inspectionId, $evidenceId);
                $this->readVerifiedEvidence($file);
            }
            $model = new AssetInspectionModel();
            $this->log($pdo, $model, $inspectionId, $presidentId, 'ClubPresident', $operation === 'complete' ? 'CorrectiveClubCompletionReported' : 'CorrectiveClubProgressReported', 'Approved', 'Approved', ['action_id'=>$actionId,'notes'=>$notes,'evidence_id'=>$evidenceId]);
            if ($operation === 'complete') $this->enqueueNotice($pdo, $model, $inspectionId, (int)$inspection->treasurer_id, 'YouthNexus corrective work ready for verification', '<p>The Club President reported completion. Sign in to verify the corrective work.</p>');
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }

    public function proposeCorrectiveAction(int $inspectionId, int $findingId, int $treasurerId, string $type, string $notes, string $responsibleParty = 'Treasurer', ?string $dueDate = null, string $registrationMode = '', string $registrationCatalog = '', string $acquisitionReference = ''): void
    {
        $notes = trim($notes);
        if (!in_array($type, self::CORRECTIVE_TYPES, true) || $notes === '' || strlen($notes) > 4000) throw new InvalidArgumentException('Choose a corrective action and provide a documented justification (maximum 4000 bytes).');
        if (!in_array($responsibleParty, ['Club','Treasurer'], true)) throw new InvalidArgumentException('Select a responsible party.');
        if ($type === 'AdjustCatalogStock' && $responsibleParty !== 'Treasurer') throw new InvalidArgumentException('Stock adjustments must remain Treasurer-managed.');
        if ($responsibleParty === 'Club') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$dueDate);
            if (!$date || $date->format('Y-m-d') !== $dueDate || $dueDate < date('Y-m-d') || $dueDate > '9999-12-31') throw new InvalidArgumentException('Choose a valid completion deadline on or after today.');
        } else { $dueDate = null; }
        if ($type !== 'RegisterAsset' && ($registrationMode !== '' || $registrationCatalog !== '' || trim($acquisitionReference) !== '')) throw new InvalidArgumentException('Registration fields apply only to RegisterAsset actions.');
        $pdo = $this->pdo(); $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $treasurerId, 'DivisionalTreasurer', $inspection);
            if ($inspection->status !== 'Approved') throw new RuntimeException('Corrective actions require an approved inspection.');
            if ($responsibleParty === 'Club') $this->assertActor($pdo, (int)$inspection->president_id, 'ClubPresident', $inspection);
            $q = $pdo->prepare("SELECT f.discrepancy_type, f.coordinator_decision, i.* FROM AssetInspectionFinding f JOIN AssetInspectionItem i ON i.inspection_item_id = f.inspection_item_id AND i.inspection_id = f.inspection_id WHERE f.finding_id = ? AND f.inspection_id = ?");
            $q->execute([$findingId, $inspectionId]); $item = $q->fetch(PDO::FETCH_OBJ);
            if (!$item || $item->coordinator_decision !== 'AcceptExplanation') throw new RuntimeException('Choose a finding whose explanation was accepted by the Coordinator.');
            $q = $pdo->prepare("SELECT COUNT(*) FROM AssetInspectionCorrectiveAction WHERE finding_id = ? AND status <> 'Rejected'");
            $q->execute([$findingId]);
            if ((int)$q->fetchColumn()) throw new RuntimeException('This finding already has an active or completed corrective action.');
            $stockDetails = [];
            if ($type === 'RegisterAsset') {
                $plan = AssetInspectionAcquisition::proposal($item, $registrationMode, $registrationCatalog, $acquisitionReference, $responsibleParty);
                $stockDetails['acquisition'] = AssetInspectionAcquisition::validate($pdo, $inspection, $item, $plan);
            }
            if ($type === 'AdjustCatalogStock') {
                $this->validateAdjustmentItem($pdo, $inspectionId, $item);
                $stock = $this->lockAdjustmentStock($pdo, $inspection, $item);
                $stockDetails = ['stock_id'=>(int)$stock->stock_id, 'before'=>(int)$stock->quantity,
                    'after'=>(int)$item->physical_quantity, 'snapshot_revision'=>(string)$stock->inspection_revision];
            }
            $pdo->prepare("INSERT INTO AssetInspectionCorrectiveAction (inspection_id,finding_id,action_type,proposed_by,proposal_notes) VALUES (?,?,?,?,?)")
                ->execute([$inspectionId,$findingId,$type,$treasurerId,$notes]);
            $id = (int)$pdo->lastInsertId();
            $this->log($pdo, new AssetInspectionModel(), $inspectionId, $treasurerId, 'DivisionalTreasurer', 'CorrectiveActionProposed', 'Approved', 'Approved', ['action_id'=>$id,'finding_id'=>$findingId,'type'=>$type,'notes'=>$notes,'responsible_party'=>$responsibleParty,'due_date'=>$dueDate]+$stockDetails);
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }

    private function validateAdjustmentItem(PDO $pdo, int $inspectionId, object $item): void
    {
        $book = (int)$item->book_quantity;
        $physical = (int)$item->physical_quantity;
        if ($item->source_type !== 'CatalogStock' || $item->verification_status !== 'Verified'
            || $item->verification_issues !== '' || $item->snapshot_stock_id === null || $item->snapshot_stock_revision === null
            || $book < 0 || $physical < 0
            || !in_array($item->discrepancy_type, ['QuantityShortage','QuantitySurplus'], true)
            || ($item->discrepancy_type === 'QuantityShortage' && $physical >= $book)
            || ($item->discrepancy_type === 'QuantitySurplus' && $physical <= $book)) {
            throw new RuntimeException('Stock adjustment requires a fully verified catalogue quantity discrepancy from a new Stage 3.2 snapshot, with no verification exceptions.');
        }
        $q = $pdo->prepare("SELECT COUNT(*) FROM AssetInspectionItem WHERE inspection_id = ? AND (inspection_item_id = ? OR reconciled_with_item_id = ?) AND reconciliation_status IN ('ProposedByTreasurer','ApprovedByCoordinator')");
        $q->execute([$inspectionId,$item->inspection_item_id,$item->inspection_item_id]);
        if ((int)$q->fetchColumn()) throw new RuntimeException('Resolve this through the existing reconciliation process, not an additional stock adjustment.');
    }

    // Called inside the inspection transaction, both at proposal and at authorization.
    // The club lock also serializes this check with new inspection creation.
    private function lockAdjustmentStock(PDO $pdo, object $inspection, object $item, ?int $actionId = null): object
    {
        $club = $pdo->prepare("SELECT club_id FROM Club WHERE club_id = ? AND division_id = ? AND status IN ('Active','Flagged') FOR UPDATE");
        $club->execute([$inspection->club_id,$inspection->division_id]);
        if (!$club->fetchColumn()) throw new RuntimeException('The club is no longer active in this division.');
        // A locking read is required: an earlier non-locking read in this transaction
        // may already have established a REPEATABLE READ snapshot.
        $newer = $pdo->prepare("SELECT inspection_id FROM AssetInspection WHERE club_id = ? AND inspection_id > ? AND status <> 'Cancelled' LIMIT 1 FOR UPDATE");
        $newer->execute([$inspection->club_id,$inspection->inspection_id]);
        if ($newer->fetchColumn() !== false) throw new RuntimeException('A newer inspection exists. Resolve stock using the most recent inspection.');
        $duplicate = $pdo->prepare("SELECT a.corrective_action_id FROM AssetInspectionCorrectiveAction a
            JOIN AssetInspectionFinding f ON f.finding_id = a.finding_id AND f.inspection_id = a.inspection_id
            JOIN AssetInspectionItem i ON i.inspection_item_id = f.inspection_item_id AND i.inspection_id = a.inspection_id
            WHERE a.inspection_id = ? AND i.snapshot_stock_id = ? AND a.action_type = 'AdjustCatalogStock'
              AND a.status <> 'Rejected' AND a.corrective_action_id <> ? LIMIT 1 FOR UPDATE");
        $duplicate->execute([$inspection->inspection_id,$item->snapshot_stock_id,$actionId ?? 0]);
        if ($duplicate->fetchColumn() !== false) throw new RuntimeException('This stock snapshot already has an active or completed adjustment.');
        $stock = $pdo->prepare("SELECT * FROM AssetStock WHERE stock_id = ? AND owner_level = 'Club' AND owner_id = ? AND catalog_item_id = ? FOR UPDATE");
        $stock->execute([$item->snapshot_stock_id,$inspection->club_id,$item->catalog_item_id]);
        $row = $stock->fetch(PDO::FETCH_OBJ);
        if (!$row || (string)$row->inspection_revision !== (string)$item->snapshot_stock_revision || (int)$row->quantity !== (int)$item->book_quantity) {
            throw new RuntimeException('Official stock changed after the snapshot. Reinspect or reconcile against current records instead.');
        }
        return $row;
    }

    public function progressCorrectiveAction(int $inspectionId, int $actionId, int $actorId, string $role, string $operation, string $notes, string $expectedRevision): void
    {
        $notes = trim($notes);
        if ($notes === '' || strlen($notes) > 4000) throw new InvalidArgumentException('Record justification or completion details (maximum 4000 bytes).');
        $pdo = $this->pdo(); $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo,$actorId,$role,$inspection);
            if ($inspection->status !== 'Approved') throw new RuntimeException('The inspection is not approved.');
            $q = $pdo->prepare("SELECT a.*, f.discrepancy_type, f.coordinator_decision, i.*, " . self::CORRECTIVE_REVISION_SQL . " AS action_revision FROM AssetInspectionCorrectiveAction a JOIN AssetInspectionFinding f ON f.finding_id = a.finding_id AND f.inspection_id = a.inspection_id JOIN AssetInspectionItem i ON i.inspection_item_id = f.inspection_item_id AND i.inspection_id = a.inspection_id WHERE a.corrective_action_id = ? AND a.inspection_id = ? FOR UPDATE");
            // i.* also contains inspection_id but no action status column.
            $q->execute([$actionId,$inspectionId]); $a = $q->fetch(PDO::FETCH_OBJ);
            if (!$a || $a->coordinator_decision !== 'AcceptExplanation') throw new RuntimeException('Corrective action is not eligible.');
            if ($expectedRevision !== (string)$a->action_revision) {
                throw new RuntimeException('This corrective action has changed since you opened it. Review the latest details and try again.');
            }
            $logs = $this->correctiveLogs($pdo, $inspectionId);
            $state = self::clubCorrectiveState($actionId, $logs);
            $acquisition = $a->action_type === 'RegisterAsset' ? AssetInspectionAcquisition::fromLogs($actionId, $logs) : null;
            $extra = [];
            if ($role === 'DivisionalTreasurer' && $a->status === 'Authorized' && $operation === 'club_return' && $state['club_managed'] && $state['report'] !== null) {
                $model = new AssetInspectionModel();
                $this->log($pdo, $model, $inspectionId, $actorId, $role, 'CorrectiveClubCompletionReturned', 'Approved', 'Approved', ['action_id'=>$actionId,'notes'=>$notes]);
                $this->enqueueNotice($pdo, $model, $inspectionId, (int)$inspection->president_id, 'YouthNexus corrective work returned', '<p>The Treasurer returned the completion report. Sign in to review the feedback.</p>');
                $pdo->commit();
                return;
            }
            if ($role === 'DivisionalCoordinator' && $a->status === 'Proposed' && in_array($operation,['authorize','reject'],true)) {
                $newStatus = $operation === 'reject' ? 'Rejected' : 'Authorized';
                if ($operation === 'authorize' && $acquisition !== null) {
                    AssetInspectionAcquisition::validate($pdo, $inspection, $a, $acquisition);
                    if (!$state['club_managed']) throw new RuntimeException('Registration requires club ownership reporting.');
                }
                if ($operation === 'authorize' && $a->action_type === 'AdjustCatalogStock') {
                    $this->validateAdjustmentItem($pdo,$inspectionId,$a);
                    $row = $this->lockAdjustmentStock($pdo,$inspection,$a,$actionId);
                    $newQty = (int)$a->physical_quantity;
                    // allocated_quantity tracks cumulative allocations in the existing transfer model; preserve it as history.
                    // Only on-hand quantity is corrected here.
                    $update = $pdo->prepare("UPDATE AssetStock SET quantity = ? WHERE stock_id = ? AND owner_level = 'Club' AND owner_id = ? AND catalog_item_id = ? AND quantity = ? AND inspection_revision = ?");
                    $update->execute([$newQty,$row->stock_id,$inspection->club_id,$a->catalog_item_id,$row->quantity,$row->inspection_revision]);
                    if ($update->rowCount() !== 1) throw new RuntimeException('Stock correction did not update exactly one inventory row.');
                    // Fail closed if the revision trigger is absent or inventory was modified unexpectedly.
                    $check = $pdo->prepare("SELECT quantity, allocated_quantity, inspection_revision FROM AssetStock WHERE stock_id = ? FOR UPDATE");
                    $check->execute([$row->stock_id]);
                    $after = $check->fetch(PDO::FETCH_OBJ);
                    if (!$after || (int)$after->quantity !== $newQty
                        || (int)$after->allocated_quantity !== (int)$row->allocated_quantity
                        || (string)$after->inspection_revision === (string)$row->inspection_revision) {
                        throw new RuntimeException('Stock correction failed its inventory revision or quantity integrity check. No correction was saved.');
                    }
                    $delta = $newQty - (int)$row->quantity;
                    $pdo->prepare("UPDATE AssetInspectionCorrectiveAction SET applied_delta=?, stock_before=?, stock_after=? WHERE corrective_action_id=?")
                        ->execute([$delta,$row->quantity,$newQty,$actionId]);
                    $pdo->prepare("INSERT INTO AuditLog (actor_user_id,action_type,target_entity,target_id,details) VALUES (?, 'InspectionStockAdjusted','AssetStock',?,?)")
                        ->execute([$actorId,$row->stock_id,'Inspection #' . $inspectionId . ', corrective action #' . $actionId . ', quantity ' . $row->quantity . ' -> ' . $newQty]);
                    $newStatus = 'Completed';
                    $extra = ['stock_id'=>(int)$row->stock_id,'delta'=>$delta,'before'=>(int)$row->quantity,'after'=>$newQty,
                        'revision_before'=>(string)$row->inspection_revision,'revision_after'=>(string)$after->inspection_revision];
                }
                $pdo->prepare("UPDATE AssetInspectionCorrectiveAction SET status=?,decision_by=?,decision_notes=? WHERE corrective_action_id=?")
                    ->execute([$newStatus,$actorId,$notes,$actionId]);
            } elseif ($role === 'DivisionalTreasurer' && $a->status === 'Authorized' && $operation === 'report') {
                if ($state['club_managed']) {
                    if ($state['report'] === null) throw new RuntimeException('The Club President must report completion before Treasurer verification.');
                    $this->verifyClubCompletionEvidence($pdo, $inspectionId, $a, $state);
                    $extra['club_report_evidence_id'] = $state['report']['evidence_id'];
                }
                $newStatus = 'Reported';
                $pdo->prepare("UPDATE AssetInspectionCorrectiveAction SET status=?,reported_by=?,completion_notes=?,verified_by=NULL,verification_notes=NULL WHERE corrective_action_id=?")
                    ->execute([$newStatus,$actorId,$notes,$actionId]);
            } elseif ($role === 'DivisionalCoordinator' && $a->status === 'Reported' && in_array($operation,['verify','return'],true)) {
                if ($state['club_managed'] && $operation === 'verify') $this->verifyClubCompletionEvidence($pdo, $inspectionId, $a, $state);
                $newStatus = $operation === 'verify' ? 'Completed' : 'Authorized';
                $pdo->prepare("UPDATE AssetInspectionCorrectiveAction SET status=?,verified_by=?,verification_notes=? WHERE corrective_action_id=?")
                    ->execute([$newStatus,$operation === 'verify' ? $actorId : null,$notes,$actionId]);
                if ($operation === 'verify' && $acquisition !== null) {
                    if (!$state['club_managed'] || $state['report'] === null) throw new RuntimeException('Registration requires the club completion report.');
                    $extra['acquisition'] = AssetInspectionAcquisition::register($pdo, $inspection, $a, $acquisition, $actorId, (int)$state['report']['evidence_id']);
                }
            } else { throw new RuntimeException('This operation is not permitted for the current corrective-action status and role.'); }
            $model = new AssetInspectionModel();
            $this->log($pdo, $model, $inspectionId,$actorId,$role,'CorrectiveActionUpdated','Approved','Approved', ['action_id'=>$actionId,'operation'=>$operation,'status'=>$newStatus,'notes'=>$notes]+$extra);
            if ($state['club_managed']) {
                $recipient = $operation === 'report' ? (int)$inspection->coordinator_id : (int)$inspection->president_id;
                $this->enqueueNotice($pdo, $model, $inspectionId, $recipient, 'YouthNexus corrective action updated', '<p>A corrective action has been updated. Sign in to review its current status.</p>');
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }

    private function assertEvidenceStage(object $inspection, string $role, ?int $responseId): void
    {
        $allowed = [
            'DivisionalTreasurer' => ['Draft'],
            'ClubPresident' => ['UnderPresidentReview', 'ClarificationRequested'],
            'DivisionalCoordinator' => ['UnderCoordinatorReview', 'Escalated'],
        ];
        $presidentResponseEvidence = $role === 'ClubPresident'
            && $responseId !== null
            && in_array($inspection->status, ['PresidentResponded', 'PresidentClarified'], true);

        if (!in_array($inspection->status, $allowed[$role] ?? [], true)
            && !$presidentResponseEvidence) {
            throw new RuntimeException('Evidence cannot be changed by this actor at the current inspection stage.');
        }
    }

    private function validateEvidenceUpload(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_uploaded_file($file['tmp_name'] ?? '')) {
            throw new InvalidArgumentException('Choose a valid evidence file.');
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size < 1 || $size > self::MAX_EVIDENCE_BYTES) {
            throw new InvalidArgumentException('Evidence files must be between 1 byte and 10 MB.');
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];
        if (!isset($types[$mime])) {
            throw new InvalidArgumentException('Evidence must be a JPEG, PNG, or PDF file.');
        }

        return [$mime, $types[$mime], $size, basename((string) ($file['name'] ?? 'evidence'))];
    }

    /**
     * Append-only replacement. The old row and file remain untouched.
     */
    public function replaceEvidence(
        int $inspectionId, int $evidenceId, int $actorId, string $role, array $file, string $caption = ''
    ): int {
        [$mime, $extension, $size, $originalName] = $this->validateEvidenceUpload($file);
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        $storedPath = null;

        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $actorId, $role, $inspection);

            $oldStmt = $pdo->prepare(
                "SELECT * FROM AssetInspectionEvidence
                 WHERE evidence_id = ? AND inspection_id = ? FOR UPDATE"
            );
            $oldStmt->execute([$evidenceId, $inspectionId]);
            $old = $oldStmt->fetch(PDO::FETCH_OBJ);
            if (!$old) {
                throw new RuntimeException('The evidence record does not belong to this inspection.');
            }

            if ((int)$old->uploader_id !== $actorId || $old->uploader_role !== $role) throw new RuntimeException('Only the original uploader may replace their evidence.');
            $responseId = $old->response_id !== null ? (int) $old->response_id : null;
            $this->assertEvidenceStage($inspection, $role, $responseId);
            $this->assertEvidenceIsActive($pdo, $inspectionId, $evidenceId);

            // Verify the original attachment target still belongs to this inspection.
            $this->assertEvidenceTarget($pdo, $inspectionId, $old);

            $base = dirname(__DIR__, 2) . '/storage/asset-inspection-evidence';
            if (!is_dir($base) && !mkdir($base, 0750, true) && !is_dir($base)) {
                throw new RuntimeException('The evidence storage directory could not be created.');
            }

            $filename = bin2hex(random_bytes(20)) . '.' . $extension;
            $destination = $base . '/' . $filename;
            if (!move_uploaded_file($file['tmp_name'], $destination)) {
                throw new RuntimeException('The replacement evidence file could not be stored.');
            }
            $storedPath = $filename;
            $hash = hash_file('sha256', $destination);
            $this->rejectDuplicateEvidence($pdo, $inspectionId, $hash, $old->inspection_item_id === null ? null : (int)$old->inspection_item_id, $old->finding_id === null ? null : (int)$old->finding_id, $responseId, $evidenceId);

            $insert = $pdo->prepare(
                "INSERT INTO AssetInspectionEvidence
                 (inspection_id, inspection_item_id, finding_id, response_id, uploader_id, uploader_role,
                  file_path, file_name, file_type, file_size_bytes, sha256_hash, caption)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $insert->execute([
                $inspectionId,
                $old->inspection_item_id,
                $old->finding_id,
                $old->response_id,
                $actorId,
                $role,
                $filename,
                substr($originalName, 0, 255),
                $mime,
                $size,
                $hash,
                ($caption = trim($caption)) !== '' ? substr($caption, 0, 255) : null,
            ]);
            $newEvidenceId = (int) $pdo->lastInsertId();

            $this->log($pdo, new AssetInspectionModel(), $inspectionId, $actorId, $role,
                'EvidenceReplaced', (string) $inspection->status, (string) $inspection->status,
                [
                    'evidence_id' => $evidenceId,
                    'replaced_evidence_id' => $evidenceId,
                    'replacement_evidence_id' => $newEvidenceId,
                ]);

            $pdo->commit();
            return $newEvidenceId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($storedPath !== null) {
                $diskPath = dirname(__DIR__, 2) . '/storage/asset-inspection-evidence/' . basename($storedPath);
                if (is_file($diskPath)) @unlink($diskPath);
            }
            throw $e;
        }
    }

    /**
     * Logical removal. No evidence row or physical file is deleted.
     */
    public function removeEvidence(int $inspectionId, int $evidenceId, int $actorId, string $role): void
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $actorId, $role, $inspection);

            $stmt = $pdo->prepare(
                "SELECT * FROM AssetInspectionEvidence
                 WHERE evidence_id = ? AND inspection_id = ? FOR UPDATE"
            );
            $stmt->execute([$evidenceId, $inspectionId]);
            $evidence = $stmt->fetch(PDO::FETCH_OBJ);
            if (!$evidence) {
                throw new RuntimeException('The evidence record does not belong to this inspection.');
            }

            if ((int)$evidence->uploader_id !== $actorId || $evidence->uploader_role !== $role) throw new RuntimeException('Only the original uploader may remove their evidence.');
            $this->assertEvidenceStage(
                $inspection,
                $role,
                $evidence->response_id !== null ? (int) $evidence->response_id : null
            );
            $this->assertEvidenceTarget($pdo, $inspectionId, $evidence);
            $this->assertEvidenceIsActive($pdo, $inspectionId, $evidenceId);

            $this->log($pdo, new AssetInspectionModel(), $inspectionId, $actorId, $role,
                'EvidenceRemoved', (string) $inspection->status, (string) $inspection->status,
                ['evidence_id' => $evidenceId]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private function assertEvidenceIsActive(PDO $pdo, int $inspectionId, int $evidenceId): void
    {
        $stmt = $pdo->prepare(
            "SELECT action_type, details
             FROM AssetInspectionActionLog
             WHERE inspection_id = ? AND action_type IN ('EvidenceRemoved', 'EvidenceReplaced')
             ORDER BY sequence_number"
        );
        $stmt->execute([$inspectionId]);
        foreach ($stmt->fetchAll(PDO::FETCH_OBJ) as $event) {
            $details = json_decode((string) $event->details, true);
            if (!is_array($details)) continue;
            $inactiveId = $event->action_type === 'EvidenceReplaced'
                ? (int) ($details['replaced_evidence_id'] ?? $details['evidence_id'] ?? 0)
                : (int) ($details['evidence_id'] ?? 0);
            if ($inactiveId === $evidenceId) {
                throw new RuntimeException('This evidence is already removed or superseded and cannot be changed again.');
            }
        }
    }

    private function assertEvidenceTarget(PDO $pdo, int $inspectionId, object $evidence): void
    {
        $targets = 0;
        if ($evidence->inspection_item_id !== null) {
            $q = $pdo->prepare("SELECT 1 FROM AssetInspectionItem WHERE inspection_item_id = ? AND inspection_id = ?");
            $q->execute([(int) $evidence->inspection_item_id, $inspectionId]);
            if (!$q->fetchColumn()) throw new RuntimeException('The evidence item is outside this inspection.');
            $targets++;
        }
        if ($evidence->finding_id !== null) {
            $q = $pdo->prepare("SELECT 1 FROM AssetInspectionFinding WHERE finding_id = ? AND inspection_id = ?");
            $q->execute([(int) $evidence->finding_id, $inspectionId]);
            if (!$q->fetchColumn()) throw new RuntimeException('The evidence finding is outside this inspection.');
            $targets++;
        }
        if ($evidence->response_id !== null) {
            if ($evidence->finding_id === null) throw new RuntimeException('The evidence response has no finding target.');
            $q = $pdo->prepare(
                "SELECT 1 FROM AssetInspectionFindingResponse
                 WHERE response_id = ? AND finding_id = ? AND inspection_id = ?"
            );
            $q->execute([(int) $evidence->response_id, (int) $evidence->finding_id, $inspectionId]);
            if (!$q->fetchColumn()) throw new RuntimeException('The evidence response is outside this inspection.');
        }
        if ($targets !== 1) throw new RuntimeException('The evidence attachment target is invalid.');
    }

    /** Read only the original, bounded evidence bytes; reject altered metadata or files. */
    private function readVerifiedEvidence(object $row): string
    {
        $extensions = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'application/pdf'=>'pdf'];
        $filename = (string) $row->file_path;
        $extension = $extensions[(string) $row->file_type] ?? null;
        $size = (int) $row->file_size_bytes;
        $hash = (string) $row->sha256_hash;
        if ($extension === null || !preg_match('/\A[a-f0-9]{40}\.' . $extension . '\z/', $filename)
            || $size < 1 || $size > self::MAX_EVIDENCE_BYTES || !preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
            throw new RuntimeException('The evidence metadata is invalid.');
        }
        $base = realpath(dirname(__DIR__, 2) . '/storage/asset-inspection-evidence');
        if ($base === false) throw new RuntimeException('The evidence storage is unavailable.');
        $candidate = $base . DIRECTORY_SEPARATOR . $filename;
        $path = realpath($candidate);
        if ($path === false || dirname($path) !== $base || is_link($candidate) || !is_file($path)) {
            throw new RuntimeException('The evidence file is no longer available.');
        }
        // Use the same bytes for verification and delivery, not a second file read.
        $bytes = @file_get_contents($path, false, null, 0, self::MAX_EVIDENCE_BYTES + 1);
        if ($bytes === false || strlen($bytes) !== $size || !hash_equals($hash, hash('sha256', $bytes))) {
            throw new RuntimeException('The evidence file failed its integrity check.');
        }
        return $bytes;
    }

    public function getEvidenceForDownload(int $evidenceId, int $userId, string $role): array
    {
        $pdo = $this->pdo();
        $stmt = $pdo->prepare(
            "SELECT e.*, ai.club_id, ai.division_id, ai.treasurer_id, ai.president_id, ai.coordinator_id, ai.status
             FROM AssetInspectionEvidence e
             JOIN AssetInspection ai ON ai.inspection_id = e.inspection_id
             WHERE e.evidence_id = ?"
        );
        $stmt->execute([$evidenceId]);
        $row = $stmt->fetch(PDO::FETCH_OBJ);
        if (!$row) throw new RuntimeException('The evidence file could not be found.');
        if ($role === 'ZonalCoordinator') AssetInspectionEscalation::assertReviewer($pdo,$userId,$row);
        else $this->assertActor($pdo, $userId, $role, $row);
        return ['bytes' => $this->readVerifiedEvidence($row), 'name' => $row->file_name, 'type' => $row->file_type];
    }

    /**
     * Stores evidence under a non-executable upload directory and records its
     * immutable metadata. The caller must pass the exact inspection actor.
     */
    public function uploadEvidence(int $inspectionId, int $actorId, string $role, array $file,
        ?int $itemId = null, ?int $findingId = null, ?int $responseId = null, string $caption = '', ?int $correctiveActionId = null, ?string $expectedActionRevision = null): int
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_uploaded_file($file['tmp_name'] ?? '')) {
            throw new InvalidArgumentException('Choose a valid evidence file.');
        }
        $size = (int) ($file['size'] ?? 0);
        if ($size < 1 || $size > self::MAX_EVIDENCE_BYTES) {
            throw new InvalidArgumentException('Evidence files must be between 1 byte and 10 MB.');
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $types = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'application/pdf' => 'pdf',
        ];
        if (!isset($types[$mime])) {
            throw new InvalidArgumentException('Evidence must be a JPEG, PNG, or PDF file.');
        }

        $pdo = $this->pdo();
        $pdo->beginTransaction();
        $storedPath = null;
        try {
            $inspection = $this->lockInspection($pdo, $inspectionId);
            $this->assertActor($pdo, $actorId, $role, $inspection);
            if ($correctiveActionId !== null) {
                $state = self::clubCorrectiveState($correctiveActionId, $this->correctiveLogs($pdo, $inspectionId));
                $q = $pdo->prepare("SELECT a.finding_id, " . self::CORRECTIVE_REVISION_SQL . " AS action_revision FROM AssetInspectionCorrectiveAction a WHERE a.corrective_action_id = ? AND a.inspection_id = ? AND a.status = 'Authorized' AND a.action_type <> 'AdjustCatalogStock' FOR UPDATE");
                $q->execute([$correctiveActionId, $inspectionId]); $target = $q->fetch(PDO::FETCH_OBJ);
                if ($role !== 'ClubPresident' || $inspection->status !== 'Approved' || !$state['club_managed'] || $state['report'] !== null || !$target || $expectedActionRevision !== (string)$target->action_revision || $findingId !== (int)$target->finding_id || $itemId !== null || $responseId !== null) {
                    throw new RuntimeException('This corrective action is not accepting club evidence.');
                }
            } else {
                $this->assertEvidenceStage($inspection, $role, $responseId);
            }

            if ($itemId !== null) {
                $check = $pdo->prepare("SELECT 1 FROM AssetInspectionItem WHERE inspection_item_id = ? AND inspection_id = ?");
                $check->execute([$itemId, $inspectionId]);
                if (!$check->fetchColumn()) throw new RuntimeException('The evidence item is outside this inspection.');
            }
            if ($findingId !== null) {
                $check = $pdo->prepare("SELECT 1 FROM AssetInspectionFinding WHERE finding_id = ? AND inspection_id = ?");
                $check->execute([$findingId, $inspectionId]);
                if (!$check->fetchColumn()) throw new RuntimeException('The evidence finding is outside this inspection.');
            }
            if ($responseId !== null) {
                if ($findingId === null) throw new InvalidArgumentException('Response evidence must also identify its finding.');
                $check = $pdo->prepare("SELECT 1 FROM AssetInspectionFindingResponse WHERE response_id = ? AND finding_id = ? AND inspection_id = ?");
                $check->execute([$responseId, $findingId, $inspectionId]);
                if (!$check->fetchColumn()) throw new RuntimeException('The evidence response is outside this finding.');
            }
            if (($itemId === null && $findingId === null && $responseId === null)
                || ($itemId !== null && ($findingId !== null || $responseId !== null))
                || ($findingId === null && $responseId !== null)) {
                throw new InvalidArgumentException('Attach evidence to exactly one inspection item or finding/response.');
            }

            $base = dirname(__DIR__, 2) . '/storage/asset-inspection-evidence';
            if (!is_dir($base) && !mkdir($base, 0750, true) && !is_dir($base)) {
                throw new RuntimeException('The evidence storage directory could not be created.');
            }
            $random = bin2hex(random_bytes(20));
            $filename = $random . '.' . $types[$mime];
            $destination = $base . '/' . $filename;
            if (!move_uploaded_file($file['tmp_name'], $destination)) {
                throw new RuntimeException('The evidence file could not be stored.');
            }
            $storedPath = $filename;

            $originalName = basename((string) ($file['name'] ?? 'evidence'));
            $hash = hash_file('sha256', $destination);
            $this->rejectDuplicateEvidence($pdo, $inspectionId, $hash, $itemId, $findingId, $responseId);
            $insert = $pdo->prepare(
                "INSERT INTO AssetInspectionEvidence
                 (inspection_id, inspection_item_id, finding_id, response_id, uploader_id, uploader_role,
                  file_path, file_name, file_type, file_size_bytes, sha256_hash, caption)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $insert->execute([
                $inspectionId, $itemId, $findingId, $responseId, $actorId, $role,
                $storedPath, substr($originalName, 0, 255), $mime, $size, $hash,
                ($caption = trim($caption)) !== '' ? substr($caption, 0, 255) : null
            ]);
            $evidenceId = (int) $pdo->lastInsertId();

            $this->log($pdo, new AssetInspectionModel(), $inspectionId, $actorId, $role,
                'EvidenceUploaded', (string) $inspection->status, (string) $inspection->status,
                ['evidence_id' => $evidenceId, 'mime_type' => $mime, 'size_bytes' => $size] + ($correctiveActionId !== null ? ['action_id'=>$correctiveActionId] : []));
            $pdo->commit();
            return $evidenceId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($storedPath !== null) {
                $diskPath = dirname(__DIR__, 2) . '/storage/asset-inspection-evidence/' . basename($storedPath);
                if (is_file($diskPath)) @unlink($diskPath);
            }
            throw $e;
        }
    }
}
