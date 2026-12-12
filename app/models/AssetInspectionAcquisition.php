<?php

/** Controlled registration of newly discovered club property. No legacy ClubAsset writes. */
final class AssetInspectionAcquisition
{
    public static function proposal(object $item, string $mode, string $catalog, string $reference, string $party): array
    {
        if (!in_array($mode, ['Catalogue','NonCatalogue'], true) || $party !== 'Club') {
            throw new InvalidArgumentException('Choose a registration destination and assign the work to the Club President.');
        }
        if ($item->source_type !== 'Discovered' || $item->discrepancy_type !== 'DiscoveredUnregistered'
            || $item->coordinator_decision !== 'AcceptExplanation' || $item->verification_status !== 'Verified'
            || !in_array($item->verification_issues, ['', 'UnrecordedDonation'], true)
            || (int)$item->book_quantity !== 0 || (int)$item->physical_quantity < 1
            || $item->reconciliation_status !== 'None' || $item->reconciled_with_item_id !== null
            || (int)$item->approved_absorbed_quantity !== 0 || (int)$item->proposed_absorbed_quantity !== 0
            || trim((string)$item->custom_item_name) === '') {
            throw new RuntimeException('Registration requires a fully verified, accepted, unreconciled discovered-asset finding with no unresolved verification issues.');
        }
        $reference = strtoupper(trim($reference));
        if (!preg_match('/\A[A-Z0-9][A-Z0-9._\/-]{2,79}\z/D', $reference)) {
            throw new InvalidArgumentException('Enter a stable ownership/acquisition document reference (3-80 letters, digits, dots, slashes, hyphens or underscores).');
        }
        if ($mode === 'Catalogue') {
            if (!preg_match('/\A[1-9][0-9]{0,9}\z/D', $catalog) || (float)$catalog > 2147483647) throw new InvalidArgumentException('Choose an existing catalogue item.');
        } elseif ($catalog !== '') {
            throw new InvalidArgumentException('A non-catalogue acquisition must not select a catalogue item.');
        }
        return ['mode'=>$mode,'catalog_item_id'=>$mode === 'Catalogue' ? (int)$catalog : null,'reference'=>$reference,'quantity'=>(int)$item->physical_quantity];
    }

    public static function fromLogs(int $actionId, array $logs): ?array
    {
        foreach ($logs as $entry) {
            if ($entry->action_type !== 'CorrectiveActionProposed') continue;
            $d = json_decode((string)$entry->details, true);
            if (is_array($d) && (int)($d['action_id'] ?? 0) === $actionId) {
                return is_array($d['acquisition'] ?? null) ? $d['acquisition'] : null;
            }
        }
        return null; // Legacy RegisterAsset remains tracking-only.
    }

    private static function select(PDO $pdo, string $sql, array $params): PDOStatement
    {
        $q = $pdo->prepare($sql); $q->execute($params); return $q;
    }

    /** Caller holds inspection/action locks and owns transaction. Recheck at proposal, authorization and final verification. */
    public static function validate(PDO $pdo, object $inspection, object $item, array $plan): array
    {
        if (!$pdo->inTransaction() || $inspection->status !== 'Approved') throw new LogicException('Acquisition requires an approved inspection transaction.');
        $checked = self::proposal($item, (string)$plan['mode'], (string)($plan['catalog_item_id'] ?? ''), (string)$plan['reference'], 'Club');
        if ($checked !== array_intersect_key($plan,$checked)) throw new RuntimeException('Acquisition proposal no longer matches the verified quantity or destination.');
        $club = self::select($pdo, "SELECT club_id,division_id,status,source_application_id FROM Club WHERE club_id=? FOR UPDATE", [$inspection->club_id])->fetch(PDO::FETCH_OBJ);
        if (!$club || (int)$club->division_id !== (int)$inspection->division_id || !in_array($club->status,['Active','Flagged'],true)) throw new RuntimeException('The club is no longer eligible for this acquisition.');
        if (self::select($pdo, "SELECT inspection_id FROM AssetInspection WHERE club_id=? AND inspection_id<>? AND (status NOT IN ('Approved','Cancelled','ReinspectionRequested') OR (inspection_id>? AND status<>'Cancelled')) LIMIT 1 FOR UPDATE", [$club->club_id,$inspection->inspection_id,$inspection->inspection_id])->fetchColumn()) {
            throw new RuntimeException('A newer or active inspection exists. Verify this acquisition in the latest inspection rather than changing its inventory baseline.');
        }
        $observed = trim((string)$item->custom_item_name);
        $name = $observed;
        if ($checked['catalog_item_id'] !== null) {
            $catalog = self::select($pdo, "SELECT item_name FROM AssetCatalogItem WHERE catalog_item_id=? FOR UPDATE", [$checked['catalog_item_id']])->fetch(PDO::FETCH_OBJ);
            if (!$catalog) throw new RuntimeException('The selected catalogue item no longer exists.');
            $name = trim((string)$catalog->item_name);
            if (self::select($pdo, "SELECT stock_id FROM AssetStock WHERE owner_level='Club' AND owner_id=? AND catalog_item_id=? FOR UPDATE", [$club->club_id,$checked['catalog_item_id']])->fetchColumn()) throw new RuntimeException('This catalogue holding already exists (including zero stock). Use reconciliation or a current controlled stock adjustment instead.');
            // The old snapshot must not already include the chosen catalogue item.
            if (self::select($pdo, "SELECT inspection_item_id FROM AssetInspectionItem WHERE inspection_id=? AND catalog_item_id=? LIMIT 1 FOR UPDATE", [$inspection->inspection_id,$checked['catalog_item_id']])->fetchColumn()) throw new RuntimeException('The catalogue item is already represented in the inspection snapshot.');
        } else {
            if (self::select($pdo, "SELECT catalog_item_id FROM AssetCatalogItem WHERE LOWER(TRIM(item_name))=LOWER(TRIM(?)) LIMIT 1 FOR UPDATE", [$name])->fetchColumn()) throw new RuntimeException('This name matches a catalogue item. Select its catalogue destination or investigate the match.');
        }
        if (self::select($pdo, "SELECT acquisition_id FROM ClubAssetAcquisition WHERE inspection_item_id=? OR (club_id=? AND (acquisition_reference=? OR catalog_item_id=? OR LOWER(TRIM(asset_name)) IN (LOWER(TRIM(?)),LOWER(TRIM(?))))) LIMIT 1 FOR UPDATE", [$item->inspection_item_id,$club->club_id,$checked['reference'],$checked['catalog_item_id'],$name,$observed])->fetchColumn()) throw new RuntimeException('An acquisition already uses this source, reference or asset name. Investigate the duplicate instead.');
        if ($club->source_application_id !== null && self::select($pdo, "SELECT asset_id FROM ClubAsset WHERE application_id=? AND LOWER(TRIM(asset_name)) IN (LOWER(TRIM(?)),LOWER(TRIM(?))) LIMIT 1 FOR UPDATE", [$club->source_application_id,$name,$observed])->fetchColumn()) throw new RuntimeException('This asset name already exists in the original registration records. Reconcile or investigate it.');
        if (self::select($pdo, "SELECT s.stock_id FROM AssetStock s JOIN AssetCatalogItem c ON c.catalog_item_id=s.catalog_item_id WHERE s.owner_level='Club' AND s.owner_id=? AND LOWER(TRIM(c.item_name)) IN (LOWER(TRIM(?)),LOWER(TRIM(?))) LIMIT 1 FOR UPDATE", [$club->club_id,$name,$observed])->fetchColumn()) throw new RuntimeException('An operational holding already matches this asset name. Investigate it before registration.');
        if (isset($plan['asset_name']) && $plan['asset_name'] !== $name) throw new RuntimeException('The proposed registration name has changed. A new inspection or proposal is required.');
        return $checked + ['asset_name'=>$name];
    }

    /** Called only after final Coordinator verification, within the existing corrective transaction. */
    public static function register(PDO $pdo, object $inspection, object $action, array $plan, int $actorId, int $evidenceId): array
    {
        $validated = self::validate($pdo,$inspection,$action,$plan);
        if ($actorId !== (int)$inspection->coordinator_id || $evidenceId < 1) throw new RuntimeException('Registration requires Coordinator verification and club ownership evidence.');
        $stockId = null;
        if ($validated['catalog_item_id'] !== null) {
            // INSERT only: the existing unique catalogue/owner key rejects racing operational creation.
            self::select($pdo, "INSERT INTO AssetStock (catalog_item_id,owner_level,owner_id,quantity,allocated_quantity) VALUES (?,'Club',?,?,0)", [$validated['catalog_item_id'],$inspection->club_id,$validated['quantity']]);
            $stockId = (int)$pdo->lastInsertId();
        }
        self::select($pdo, "INSERT INTO ClubAssetAcquisition (club_id,inspection_item_id,corrective_action_id,evidence_id,verified_by,acquisition_reference,asset_name,quantity,catalog_item_id,stock_id) VALUES (?,?,?,?,?,?,?,?,?,?)", [$inspection->club_id,$action->inspection_item_id,$action->corrective_action_id,$evidenceId,$actorId,$validated['reference'],$validated['asset_name'],$validated['quantity'],$validated['catalog_item_id'],$stockId]);
        $id = (int)$pdo->lastInsertId();
        self::select($pdo, "INSERT INTO AuditLog (actor_user_id,action_type,target_entity,target_id,details) VALUES (?,'InspectionAssetRegistered','ClubAssetAcquisition',?,?)", [$actorId,$id,'Inspection #' . $inspection->inspection_id . ', corrective action #' . $action->corrective_action_id . ', quantity ' . $validated['quantity']]);
        return $validated + ['acquisition_id'=>$id,'stock_id'=>$stockId,'evidence_id'=>$evidenceId];
    }
}
