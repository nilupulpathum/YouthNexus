<?php

/** Stage 5.7: zone-scoped, append-only escalation review. No inventory writes. */
final class AssetInspectionEscalation
{
    public const ACTION = 'ZonalEscalationReviewed';

    public static function assertReviewer(PDO $pdo, int $userId, object $inspection): void
    {
        if (($inspection->status ?? '') !== 'Escalated' || $userId < 1) {
            throw new RuntimeException('Only open escalations are available for zonal review.');
        }
        $q = $pdo->prepare("SELECT u.user_id FROM User u JOIN Division d ON d.zonal_id=u.zonal_id WHERE u.user_id=? AND u.status='Active' AND u.role='ZonalCoordinator' AND d.division_id=? LIMIT 1 FOR UPDATE");
        $q->execute([$userId, (int)$inspection->division_id]);
        if (!$q->fetchColumn()) throw new RuntimeException('You are not an active Coordinator for this zone.');
    }

    public static function revision(array $logs): int
    {
        $revision = 0;
        foreach ($logs as $log) $revision = max($revision, (int)$log->sequence_number);
        return $revision;
    }

    // The review is valid only at the latest audit revision. Any later evidence
    // or decision change requires a new zonal review, rather than hiding history.
    public static function currentReview(array $logs): ?array
    {
        $revision = self::revision($logs);
        foreach ($logs as $log) {
            if ((int)$log->sequence_number !== $revision || $log->action_type !== self::ACTION
                || $log->actor_role !== 'ZonalCoordinator' || $log->from_status !== 'Escalated' || $log->to_status !== 'Escalated') continue;
            $details = is_array($log->details) ? $log->details : json_decode((string)$log->details, true);
            if (!is_array($details) || !in_array($details['outcome'] ?? '', ['approve','reinspection'], true)
                || !is_string($details['notes'] ?? null) || trim($details['notes']) === '') return null;
            return ['outcome'=>$details['outcome'],'notes'=>$details['notes'],'reviewer_id'=>(int)$log->actor_id,
                'reviewer_name'=>$log->actor_name ?? '', 'revision'=>$revision];
        }
        return null;
    }

    public static function logs(PDO $pdo, int $inspectionId): array
    {
        $q = $pdo->prepare('SELECT * FROM AssetInspectionActionLog WHERE inspection_id=? ORDER BY sequence_number FOR UPDATE');
        $q->execute([$inspectionId]);
        return $q->fetchAll(PDO::FETCH_OBJ);
    }

    public static function assertReviewInput(string $outcome, string $notes, string $expectedRevision, array $logs): void
    {
        $length = function_exists('mb_strlen') ? mb_strlen(trim($notes), 'UTF-8') : strlen(trim($notes));
        if (!in_array($outcome,['approve','reinspection'],true) || $length < 10 || $length > 4000) {
            throw new InvalidArgumentException('Select an outcome and provide review notes (10–4000 characters).');
        }
        if ((string)self::revision($logs) !== $expectedRevision || self::currentReview($logs) !== null) {
            throw new RuntimeException('The escalation has changed or already has a current review. Reload before continuing.');
        }
    }

    public static function assertReady(PDO $pdo, int $inspectionId, string $outcome): void
    {
        $q = $pdo->prepare("SELECT coordinator_decision FROM AssetInspectionFinding WHERE inspection_id=? FOR UPDATE");
        $q->execute([$inspectionId]); $decisions = $q->fetchAll(PDO::FETCH_COLUMN);
        if (in_array('Pending',$decisions,true)) throw new RuntimeException('Complete all finding decisions before escalation review.');
        if ($outcome === 'approve' && in_array('RequireReinspection',$decisions,true)) throw new RuntimeException('An existing finding requires reinspection; approval is not available.');
        $q = $pdo->prepare("SELECT inspection_item_id FROM AssetInspectionItem WHERE inspection_id=? AND reconciliation_status='ProposedByTreasurer' FOR UPDATE");
        $q->execute([$inspectionId]);
        if ($q->fetchColumn()) throw new RuntimeException('Resolve pending reconciliation proposals before escalation review.');
    }

    public static function requireResolution(PDO $pdo, object $inspection, string $outcome): array
    {
        $review = self::currentReview(self::logs($pdo,(int)$inspection->inspection_id));
        if ($review === null || $review['outcome'] !== $outcome) {
            throw new RuntimeException('A current zonal review with the same outcome is required before closing this escalation.');
        }
        // Reviewer authorization was recorded and checked at review time.
        self::assertReady($pdo,(int)$inspection->inspection_id,$outcome);
        return $review;
    }
}
