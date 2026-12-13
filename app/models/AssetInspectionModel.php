<?php

/**
 * AssetInspectionModel
 *
 * Handles all database operations for the Divisional Physical Asset Inspection
 * feature. This model covers:
 *
 *  A. Inspection creation (transaction + FK-trigger-based club/division
 *     validation + duplicate active-inspection prevention via the generated
 *     column unique key `uk_ai_single_active_per_club`).
 *
 *  B. Inspection reference generation (INSP-{LPAD(division_id,3,'0')}-{YYYYMM}-
 *     {LPAD(seq,4,'0')}) — concurrent-safe via UNIQUE constraint + retry loop.
 *
 *  C. Inspection retrieval (by ID, reference, division scope, club scope,
 *     status filter, club-president scope).
 *
 *  D. Status transitions (validated against the allowed-transition map, with
 *     FOR UPDATE lock on the inspection row, action-log append and optional
 *     email outbox enqueue in the same caller-owned transaction).
 *
 *  E. Action logging (append-only, sequential numbering via MAX+1 inside a
 *     FOR UPDATE lock on the parent inspection row).
 *
 *  F. Email outbox enqueuing (insert with dispatch_status='Pending' inside
 *     the caller's transaction; no actual sending at this stage).
 *
 * Scope: Stage 2.1 — core inspection lifecycle only.  Item snapshots,
 * findings, evidence, and reconciliation are outside this file.
 *
 * Project: YouthNexus — Yovun Saviya Digital Youth Club Network
 * Branch:  feat-divisional-asset-inspections
 * Stack:   PHP 8.2, MariaDB 10.4.32, PDO, custom MVC (no frameworks).
 */
require_once __DIR__ . '/AssetInspectionEscalation.php';

class AssetInspectionModel extends Model
{
    // -------------------------------------------------------------------------
    // Constants
    // -------------------------------------------------------------------------

    /**
     * Valid status values drawn directly from the ENUM in the migration DDL.
     */
    private const STATUS_DRAFT                    = 'Draft';
    private const STATUS_UNDER_PRESIDENT_REVIEW   = 'UnderPresidentReview';
    private const STATUS_PRESIDENT_RESPONDED      = 'PresidentResponded';
    private const STATUS_UNDER_COORDINATOR_REVIEW = 'UnderCoordinatorReview';
    private const STATUS_CLARIFICATION_REQUESTED  = 'ClarificationRequested';
    private const STATUS_PRESIDENT_CLARIFIED      = 'PresidentClarified';
    private const STATUS_APPROVED                 = 'Approved';
    private const STATUS_REINSPECTION_REQUESTED   = 'ReinspectionRequested';
    private const STATUS_ESCALATED               = 'Escalated';
    private const STATUS_CANCELLED               = 'Cancelled';

    /**
     * Terminal statuses — once reached, no further transitions are allowed
     * and the generated column sets active_club_id = NULL, lifting the
     * single-active-per-club lock (except Escalated which keeps the lock).
     */
    private const TERMINAL_STATUSES = [
        self::STATUS_APPROVED,
        self::STATUS_REINSPECTION_REQUESTED,
        self::STATUS_CANCELLED,
    ];

    /**
     * Permitted status transitions map.
     * Key   = target (toStatus)
     * Value = array of source statuses that may transition to this target.
     */
    private const TRANSITIONS = [
        // Treasurer submits the inspection for president review
        self::STATUS_UNDER_PRESIDENT_REVIEW => [
            self::STATUS_DRAFT,
        ],
        // President submits responses to findings
        self::STATUS_PRESIDENT_RESPONDED => [
            self::STATUS_UNDER_PRESIDENT_REVIEW,
        ],
        // Coordinator opens the response for review (or auto-advance)
        self::STATUS_UNDER_COORDINATOR_REVIEW => [
            self::STATUS_PRESIDENT_RESPONDED,
            self::STATUS_PRESIDENT_CLARIFIED,
        ],
        // Coordinator requests a targeted clarification from the President
        self::STATUS_CLARIFICATION_REQUESTED => [
            self::STATUS_UNDER_COORDINATOR_REVIEW,
        ],
        // President submits a clarification response
        self::STATUS_PRESIDENT_CLARIFIED => [
            self::STATUS_CLARIFICATION_REQUESTED,
        ],
        // Coordinator approves — terminal, releases active-club lock
        self::STATUS_APPROVED => [
            self::STATUS_UNDER_COORDINATOR_REVIEW,
            self::STATUS_ESCALATED,
        ],
        // Coordinator requests a reinspection — terminal, releases active-club lock
        self::STATUS_REINSPECTION_REQUESTED => [
            self::STATUS_UNDER_COORDINATOR_REVIEW,
            self::STATUS_ESCALATED,
        ],
        // Coordinator escalates — active, keeps active-club lock
        self::STATUS_ESCALATED => [
            self::STATUS_UNDER_COORDINATOR_REVIEW,
        ],
        // Treasurer cancels before submission — terminal, releases active-club lock
        self::STATUS_CANCELLED => [
            self::STATUS_DRAFT,
        ],
    ];

    /**
     * Valid actor_role values for AssetInspectionActionLog (mirrors ENUM in DDL).
     */
    private const VALID_ACTOR_ROLES = [
        'DivisionalTreasurer',
        'ClubPresident',
        'DivisionalCoordinator',
        'System',
    ];

    // =========================================================================
    // A. Inspection Creation
    // =========================================================================

    /**
     * Create a new inspection record inside a single atomic transaction.
     *
     * @param int         $divisionId     Division the club belongs to.
     * @param int         $clubId         Club being inspected.
     * @param int         $treasurerId    Divisional Treasurer initiating the inspection.
     * @param string      $inspectionDate ISO-8601 date string (YYYY-MM-DD).
     * @param int|null    $presidentId    Club President's user_id (optional at creation).
     * @param string|null $ipAddress      Requesting IP for action log (optional).
     * @param string|null $userAgent      User-agent string for action log (optional).
     *
     * @return int  The new inspection_id.
     *
     * @throws RuntimeException  If the club is not found in the given division, is
     *                           inactive, or already has an active inspection in
     *                           progress. Also propagates PDOException on hard
     *                           database failures.
     */
    public function createInspection(
        int $divisionId,
        int $clubId,
        int $treasurerId,
        string $inspectionDate,
        ?int $presidentId = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?int $coordinatorId = null,
        ?int $originalInspectionId = null,
        ?string $reinspectionReason = null
    ): int {
        // Validate the date before opening a transaction or issuing SQL.
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $inspectionDate);
        if (!$date || $date->format('Y-m-d') !== $inspectionDate) {
            throw new \InvalidArgumentException('Inspection date must use YYYY-MM-DD format.');
        }

        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();

        try {
            // Serialize reference allocation for all inspections in this division.
            // This prevents two different clubs from receiving the same monthly sequence.
            $this->lockDivisionForInspection($pdo, $divisionId);

            // Lock and validate the club row before creating the inspection.
            $club = $this->lockClubForInspection($pdo, $clubId, $divisionId);

            // Resolve every participant from the database. If a role has more
            // than one eligible user, require an explicit selection rather than
            // silently choosing an arbitrary account.
            $treasurerId = $this->resolveAssignedUser(
                $pdo, 'DivisionalTreasurer', $treasurerId, $divisionId, null
            );
            $presidentId = $this->resolveAssignedUser(
                $pdo, 'ClubPresident', $presidentId, null, $clubId
            );
            $coordinatorId = $this->resolveAssignedUser(
                $pdo, 'DivisionalCoordinator', $coordinatorId, $divisionId, null
            );

            if ($originalInspectionId !== null) {
                $reason = trim((string) $reinspectionReason);
                if ($reason === '') {
                    throw new InvalidArgumentException('A reinspection reason is required.');
                }
                $original = $this->lockInspection($pdo, $originalInspectionId);
                if ((int) $original->club_id !== $clubId
                    || (int) $original->division_id !== $divisionId
                    || $original->status !== self::STATUS_REINSPECTION_REQUESTED) {
                    throw new RuntimeException('The selected original inspection is not an eligible reinspection source for this club.');
                }
                $reinspectionReason = $reason;
            } else {
                if (trim((string) $reinspectionReason) !== '') {
                    throw new InvalidArgumentException('Select the original inspection when providing a reinspection reason.');
                }
                $reinspectionReason = null;
            }

            // Allocate the next reference using the supplied inspection date.
            $reference = $this->generateReferenceWithRetry($pdo, $divisionId, $inspectionDate);

            // 3. Insert the inspection record.
            //    - The database trigger `trg_ai_verify_club_division_insert`
            //      provides a redundant integrity check on club/division FK match.
            //    - The unique key `uk_ai_single_active_per_club` on the generated
            //      column `active_club_id` enforces one-active-per-club atomically.
            $sql = "
                INSERT INTO `AssetInspection` (
                    `inspection_reference`,
                    `club_id`,
                    `division_id`,
                    `treasurer_id`,
                    `coordinator_id`,
                    `president_id`,
                    `inspection_date`,
                    `status`,
                    `original_inspection_id`,
                    `reinspection_reason`,
                    `submitted_at`
                ) VALUES (
                    :reference,
                    :club_id,
                    :division_id,
                    :treasurer_id,
                    :coordinator_id,
                    :president_id,
                    :inspection_date,
                    'Draft',
                    :original_inspection_id,
                    :reinspection_reason,
                    NULL
                )
            ";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':reference'       => $reference,
                ':club_id'         => $clubId,
                ':division_id'     => $divisionId,
                ':treasurer_id'    => $treasurerId,
                ':coordinator_id'  => $coordinatorId,
                ':president_id'    => $presidentId,
                ':inspection_date' => $inspectionDate,
                ':original_inspection_id' => $originalInspectionId,
                ':reinspection_reason' => $reinspectionReason,
            ]);

            $inspectionId = (int) $pdo->lastInsertId();

            // 4. Write the initial action log entry (sequence 1).
            $this->appendActionLog(
                $pdo,
                $inspectionId,
                $treasurerId,
                'DivisionalTreasurer',
                'InspectionCreated',
                null,
                self::STATUS_DRAFT,
                [
                    'club_id'          => $clubId,
                    'club_name'        => $club->club_name,
                    'division_id'      => $divisionId,
                    'inspection_date'  => $inspectionDate,
                    'reference'        => $reference,
                ],
                $ipAddress,
                $userAgent
            );

            $pdo->commit();

            return $inspectionId;

        } catch (\PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            // Translate known constraint violations into domain messages.
            $code = (int) $e->getCode(); // SQLSTATE is a string; errorInfo[1] is int
            $info = $e->errorInfo ?? [];
            $mysqlCode = isset($info[1]) ? (int) $info[1] : 0;

            if ($mysqlCode === 1062) {
                // Duplicate key — determine which constraint fired.
                $message = $e->getMessage();

                if (str_contains($message, 'uk_ai_single_active_per_club')) {
                    throw new \RuntimeException(
                        'This club already has an active inspection in progress.',
                        0,
                        $e
                    );
                }

                // inspection_reference collision (extremely unlikely due to retry
                // loop above, but reported clearly if it somehow slips through).
                if (str_contains($message, 'inspection_reference')) {
                    throw new \RuntimeException(
                        'An inspection reference collision occurred. Please retry the operation.',
                        0,
                        $e
                    );
                }
            }

            // All other DB errors bubble up as-is.
            throw $e;

        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    // =========================================================================
    // B. Reference Generation (private)
    // =========================================================================

    /**
     * Generate the next inspection reference for a division and inspection month.
     *
     * The caller must first lock the corresponding Division row using
     * lockDivisionForInspection(). That shared lock serializes allocation even
     * when concurrent inspections target different clubs in the same division.
     *
     * @param PDO $pdo
     * @param int $divisionId
     * @param string $inspectionDate YYYY-MM-DD
     */
    /**
     * Resolve and validate a participant for the requested inspection scope.
     * Explicit IDs are required when more than one eligible user exists.
     */
    private function resolveAssignedUser(
        PDO $pdo,
        string $role,
        ?int $requestedId,
        ?int $divisionId,
        ?int $clubId
    ): int {
        $where = "role = :role AND status = 'Active'";
        $params = [':role' => $role];
        if ($clubId !== null) {
            $where .= " AND club_id = :club_id";
            $params[':club_id'] = $clubId;
        } else {
            $where .= " AND division_id = :division_id";
            $params[':division_id'] = $divisionId;
        }

        if ($requestedId !== null && $requestedId > 0) {
            $where .= " AND user_id = :user_id";
            $params[':user_id'] = $requestedId;
            $stmt = $pdo->prepare("SELECT user_id FROM User WHERE {$where} LIMIT 1 FOR UPDATE");
            $stmt->execute($params);
            $id = $stmt->fetchColumn();
            if (!$id) {
                throw new RuntimeException("The selected {$role} is not active or is outside the inspection scope.");
            }
            return (int) $id;
        }

        $stmt = $pdo->prepare("SELECT user_id FROM User WHERE {$where} ORDER BY user_id LIMIT 2 FOR UPDATE");
        $stmt->execute($params);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) === 0) {
            throw new RuntimeException("No active {$role} is assigned to this inspection scope.");
        }
        if (count($ids) > 1) {
            throw new RuntimeException("More than one active {$role} is eligible. Select the assigned user explicitly.");
        }
        return (int) $ids[0];
    }

    /**
     * A role string is not authorization. Confirm the active User row and the
     * participant assignment stored on the locked inspection.
     */
    private function assertTransitionActor(PDO $pdo, object $inspection, int $actorId, string $actorRole): void
    {
        $stmt = $pdo->prepare(
            "SELECT u.user_id, u.role, u.status, u.club_id,
                    COALESCE(u.division_id, c.division_id) AS effective_division_id
             FROM User u LEFT JOIN Club c ON c.club_id = u.club_id
             WHERE u.user_id = ? LIMIT 1 FOR UPDATE"
        );
        $stmt->execute([$actorId]);
        $actor = $stmt->fetch(PDO::FETCH_OBJ);

        if (!$actor || $actor->status !== 'Active' || $actor->role !== $actorRole) {
            throw new RuntimeException('The inspection actor is not an active user with the required role.');
        }

        $valid = false;
        if ($actorRole === 'DivisionalTreasurer') {
            $valid = (int) $inspection->treasurer_id === $actorId
                && (int) $actor->effective_division_id === (int) $inspection->division_id;
        } elseif ($actorRole === 'ClubPresident') {
            $valid = (int) $inspection->president_id === $actorId
                && (int) $actor->club_id === (int) $inspection->club_id;
        } elseif ($actorRole === 'DivisionalCoordinator') {
            $valid = (int) $inspection->coordinator_id === $actorId
                && (int) $actor->effective_division_id === (int) $inspection->division_id;
        }

        if (!$valid) {
            throw new RuntimeException('The user is not the assigned actor for this inspection.');
        }
    }

    private function generateReferenceWithRetry(
        PDO $pdo,
        int $divisionId,
        string $inspectionDate
    ): string {
        $divCode  = str_pad((string) $divisionId, 3, '0', STR_PAD_LEFT);
        $monthSeg = (new \DateTimeImmutable($inspectionDate))->format('Ym');
        $prefix   = "INSP-{$divCode}-{$monthSeg}-";

        $sql = "
            SELECT COALESCE(MAX(
                CAST(SUBSTRING_INDEX(`inspection_reference`, '-', -1) AS UNSIGNED)
            ), 0)
            FROM `AssetInspection`
            WHERE `division_id` = :division_id
              AND `inspection_reference` LIKE :prefix_pattern
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':division_id'    => $divisionId,
            ':prefix_pattern' => $prefix . '%',
        ]);

        $nextSeq = (int) $stmt->fetchColumn() + 1;
        if ($nextSeq > 9999) {
            throw new \RuntimeException(
                "Monthly inspection reference limit reached for division #{$divisionId}."
            );
        }

        return $prefix . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
    }

    // =========================================================================
    // C. Retrieval Methods
    // =========================================================================

    /**
     * Fetch a single inspection by its primary key, scoped to a division.
     *
     * @param int $divisionId  Coordinator/Treasurer division scope guard.
     * @param int $inspectionId
     *
     * @return object|null  Inspection row or null if not found / outside scope.
     */
    public function getInspectionById(int $divisionId, int $inspectionId): ?object
    {
        $sql = "
            SELECT ai.*,
                   c.club_name,
                   c.club_code,
                   d.division_name
            FROM   `AssetInspection` ai
            JOIN   `Club`     c ON c.club_id     = ai.club_id
            JOIN   `Division` d ON d.division_id = ai.division_id
            WHERE  ai.inspection_id = :inspection_id
              AND  ai.division_id   = :division_id
            LIMIT 1
        ";
        $stmt = $this->query($sql, [
            ':inspection_id' => $inspectionId,
            ':division_id'   => $divisionId,
        ]);
        $row = $stmt->fetch(\PDO::FETCH_OBJ);
        return $row ?: null;
    }

    /**
     * Fetch a single inspection by its human-readable reference, scoped to a division.
     *
     * @param int    $divisionId
     * @param string $reference  e.g. "INSP-003-202611-0001"
     *
     * @return object|null
     */
    public function getInspectionByReference(int $divisionId, string $reference): ?object
    {
        $sql = "
            SELECT ai.*,
                   c.club_name,
                   c.club_code,
                   d.division_name
            FROM   `AssetInspection` ai
            JOIN   `Club`     c ON c.club_id     = ai.club_id
            JOIN   `Division` d ON d.division_id = ai.division_id
            WHERE  ai.inspection_reference = :reference
              AND  ai.division_id          = :division_id
            LIMIT 1
        ";
        $stmt = $this->query($sql, [
            ':reference'   => $reference,
            ':division_id' => $divisionId,
        ]);
        $row = $stmt->fetch(\PDO::FETCH_OBJ);
        return $row ?: null;
    }

    /**
     * List all inspections for a division, optionally filtered by status.
     *
     * Results are ordered newest-first (by inspection_id DESC).
     *
     * @param int         $divisionId
     * @param string|null $status  One of the ENUM values, or null for all.
     *
     * @return object[]
     */
    public function getInspectionsByDivision(int $divisionId, ?string $status = null): array
    {
        $params = [':division_id' => $divisionId];
        $where  = 'ai.division_id = :division_id';

        if ($status !== null) {
            $where           .= ' AND ai.status = :status';
            $params[':status'] = $status;
        }

        $sql = "
            SELECT ai.*,
                   c.club_name,
                   c.club_code,
                   d.division_name
            FROM   `AssetInspection` ai
            JOIN   `Club`     c ON c.club_id     = ai.club_id
            JOIN   `Division` d ON d.division_id = ai.division_id
            WHERE  {$where}
            ORDER  BY ai.inspection_id DESC
        ";
        $stmt = $this->query($sql, $params);
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * List all inspections for a specific club, scoped to a division.
     *
     * Division scope is enforced via the JOIN so a coordinator cannot query a
     * club outside their division even if they know the club_id.
     *
     * @param int $divisionId
     * @param int $clubId
     *
     * @return object[]
     */
    public function getInspectionsByClub(int $divisionId, int $clubId): array
    {
        $sql = "
            SELECT ai.*,
                   c.club_name,
                   c.club_code,
                   d.division_name
            FROM   `AssetInspection` ai
            JOIN   `Club`     c ON c.club_id     = ai.club_id
            JOIN   `Division` d ON d.division_id = ai.division_id
            WHERE  ai.club_id     = :club_id
              AND  ai.division_id = :division_id
            ORDER  BY ai.inspection_id DESC
        ";
        $stmt = $this->query($sql, [
            ':club_id'     => $clubId,
            ':division_id' => $divisionId,
        ]);
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * List all inspections with a specific status within a division.
     *
     * Thin alias over getInspectionsByDivision for semantic clarity.
     *
     * @param int    $divisionId
     * @param string $status
     *
     * @return object[]
     */
    public function getInspectionsByStatus(int $divisionId, string $status): array
    {
        return $this->getInspectionsByDivision($divisionId, $status);
    }

    /**
     * Fetch a single inspection visible to a Club President.
     *
     * Scoped to the president's club_id only — no division parameter because
     * the president does not operate at division scope. The president_id column
     * is checked as an additional guard so a president cannot read another
     * club's inspection even if they somehow supply the wrong club_id.
     *
     * @param int $clubId        The president's own club.
     * @param int $inspectionId
     *
     * @return object|null
     */
    public function getInspectionForClubPresident(int $clubId, int $inspectionId): ?object
    {
        $sql = "
            SELECT ai.*,
                   c.club_name,
                   c.club_code,
                   d.division_name
            FROM   `AssetInspection` ai
            JOIN   `Club`     c ON c.club_id     = ai.club_id
            JOIN   `Division` d ON d.division_id = ai.division_id
            WHERE  ai.inspection_id = :inspection_id
              AND  ai.club_id       = :club_id
            LIMIT 1
        ";
        $stmt = $this->query($sql, [
            ':inspection_id' => $inspectionId,
            ':club_id'       => $clubId,
        ]);
        $row = $stmt->fetch(\PDO::FETCH_OBJ);
        return $row ?: null;
    }

    /**
     * List all inspections currently visible to a Club President (by club).
     *
     * @param int $clubId
     *
     * @return object[]
     */
    public function getInspectionsForClub(int $clubId): array
    {
        $sql = "
            SELECT ai.*,
                   c.club_name,
                   c.club_code,
                   d.division_name
            FROM   `AssetInspection` ai
            JOIN   `Club`     c ON c.club_id     = ai.club_id
            JOIN   `Division` d ON d.division_id = ai.division_id
            WHERE  ai.club_id = :club_id
            ORDER  BY ai.inspection_id DESC
        ";
        $stmt = $this->query($sql, [':club_id' => $clubId]);
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * Return the action log for a given inspection, ordered by sequence ASC.
     *
     * Division scope is enforced via a sub-select so the caller cannot read
     * logs for an inspection outside their division.
     *
     * @param int $divisionId
     * @param int $inspectionId
     *
     * @return object[]
     */
    public function getActionLog(int $divisionId, int $inspectionId): array
    {
        $sql = "
            SELECT al.*
            FROM   `AssetInspectionActionLog` al
            WHERE  al.inspection_id = :inspection_id
              AND  EXISTS (
                       SELECT 1
                       FROM   `AssetInspection` ai
                       WHERE  ai.inspection_id = al.inspection_id
                         AND  ai.division_id   = :division_id
                   )
            ORDER  BY al.sequence_number ASC
        ";
        $stmt = $this->query($sql, [
            ':inspection_id' => $inspectionId,
            ':division_id'   => $divisionId,
        ]);
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    // =========================================================================
    // D. Status Transitions
    // =========================================================================

    /**
     * Transition an inspection from its current status to a new status.
     *
     * IMPORTANT: This method must be called from within an existing, open
     * transaction. It does NOT call beginTransaction() or commit(). The caller
     * owns the transaction boundary so it can bundle additional operations
     * (e.g. snapshot writes, finding updates, email outbox inserts) atomically.
     *
     * Workflow:
     *  1. Lock the inspection row (FOR UPDATE).
     *  2. Validate the transition against the TRANSITIONS map.
     *  3. Update status, timestamps, and optional coordinator_notes.
     *  4. Append an action log entry within the same transaction.
     *
     * @param PDO         $pdo             Active PDO connection (transaction open).
     * @param int         $inspectionId
     * @param string      $toStatus        Target status (must be a valid ENUM value).
     * @param int         $actorId         User performing the transition.
     * @param string      $actorRole       One of VALID_ACTOR_ROLES.
     * @param string|null $coordinatorNotes  Free-text note from the coordinator (optional).
     * @param array       $logDetails      Extra key/value pairs for the action log.
     * @param string|null $actionType      Explicit action_type label; derived from
     *                                     toStatus if null.
     * @param string|null $ipAddress
     * @param string|null $userAgent
     *
     * @throws \RuntimeException  If the transition is not permitted from the current
     *                            status, or the inspection is not found.
     * @throws \InvalidArgumentException  If $toStatus or $actorRole is unrecognised.
     */
    public function transitionStatus(
        \PDO $pdo,
        int $inspectionId,
        string $toStatus,
        int $actorId,
        string $actorRole,
        ?string $coordinatorNotes = null,
        array $logDetails = [],
        ?string $actionType = null,
        ?string $ipAddress = null,
        ?string $userAgent = null
    ): void {
        $this->requireActiveTransaction($pdo);

        // Validate inputs before touching the DB.
        if (!array_key_exists($toStatus, self::TRANSITIONS)) {
            throw new \InvalidArgumentException(
                "'{$toStatus}' is not a valid target status."
            );
        }
        if (!in_array($actorRole, self::VALID_ACTOR_ROLES, true)) {
            throw new \InvalidArgumentException(
                "'{$actorRole}' is not a valid actor role."
            );
        }

        // Each workflow transition is restricted to its responsible actor role.
        $permittedRoles = [
            self::STATUS_UNDER_PRESIDENT_REVIEW   => ['DivisionalTreasurer'],
            self::STATUS_PRESIDENT_RESPONDED      => ['ClubPresident'],
            self::STATUS_UNDER_COORDINATOR_REVIEW => ['DivisionalCoordinator'],
            self::STATUS_CLARIFICATION_REQUESTED  => ['DivisionalCoordinator'],
            self::STATUS_PRESIDENT_CLARIFIED      => ['ClubPresident'],
            self::STATUS_APPROVED                 => ['DivisionalCoordinator'],
            self::STATUS_REINSPECTION_REQUESTED   => ['DivisionalCoordinator'],
            self::STATUS_ESCALATED                => ['DivisionalCoordinator'],
            self::STATUS_CANCELLED                => ['DivisionalTreasurer'],
        ];
        if (!in_array($actorRole, $permittedRoles[$toStatus], true)) {
            throw new \RuntimeException(
                "Role '{$actorRole}' is not permitted to perform this inspection transition."
            );
        }

        // 1. Lock the inspection row.
        $inspection = $this->lockInspection($pdo, $inspectionId);
        $this->assertTransitionActor($pdo, $inspection, $actorId, $actorRole);
        $fromStatus = $inspection->status;

        // 2. Validate transition.
        $allowedSources = self::TRANSITIONS[$toStatus];
        if (!in_array($fromStatus, $allowedSources, true)) {
            throw new \RuntimeException(
                "Cannot transition inspection #{$inspectionId} "
                . "from '{$fromStatus}' to '{$toStatus}'."
            );
        }

        // Stage 5.7: even direct model transitions cannot bypass zonal review.
        if ($fromStatus === self::STATUS_ESCALATED) {
            $outcome = $toStatus === self::STATUS_APPROVED ? 'approve' : 'reinspection';
            $review = AssetInspectionEscalation::requireResolution($pdo, $inspection, $outcome);
            if ((string)($logDetails['expected_zonal_review_sequence'] ?? '') !== (string)$review['revision']) {
                throw new RuntimeException('The escalation review changed. Reload before closing.');
            }
            unset($logDetails['expected_zonal_review_sequence']);
            $logDetails['zonal_review_sequence'] = $review['revision'];
            $logDetails['zonal_reviewer_id'] = $review['reviewer_id'];
        }

        // 3. Determine timestamps to update.
        $now = date('Y-m-d H:i:s');

        // A Draft cancelled before submission remains unsubmitted.
        $setSubmittedAt = (
            $fromStatus === self::STATUS_DRAFT
            && $toStatus !== self::STATUS_CANCELLED
        ) ? ", `submitted_at` = :submitted_at" : "";

        // decided_at: set when reaching a terminal decision status.
        $isTerminal   = in_array($toStatus, self::TERMINAL_STATUSES, true);
        $setDecidedAt = $isTerminal
            ? ", `decided_at` = :decided_at"
            : "";

        // coordinator_notes: update only when the coordinator provides one.
        $setCoordNotes = ($coordinatorNotes !== null)
            ? ", `coordinator_notes` = :coordinator_notes"
            : "";

        $sql = "
            UPDATE `AssetInspection`
            SET    `status` = :status
                   {$setSubmittedAt}
                   {$setDecidedAt}
                   {$setCoordNotes}
            WHERE  `inspection_id` = :inspection_id
        ";

        $params = [
            ':status'        => $toStatus,
            ':inspection_id' => $inspectionId,
        ];

        if ($setSubmittedAt !== '') {
            $params[':submitted_at'] = $now;
        }
        if ($setDecidedAt !== '') {
            $params[':decided_at'] = $now;
        }
        if ($setCoordNotes !== '') {
            $params[':coordinator_notes'] = $coordinatorNotes;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        // 4. Append action log.
        $resolvedActionType = $actionType ?? $this->deriveActionType($fromStatus, $toStatus);

        $this->appendActionLog(
            $pdo,
            $inspectionId,
            $actorId,
            $actorRole,
            $resolvedActionType,
            $fromStatus,
            $toStatus,
            $logDetails,
            $ipAddress,
            $userAgent
        );
    }

    // =========================================================================
    // E. Action Logging
    // =========================================================================

    /**
     * Append an immutable entry to AssetInspectionActionLog.
     *
     * IMPORTANT: Must be called within an open transaction. Does NOT start or
     * commit a transaction.
     *
     * Sequence safety: We calculate MAX(sequence_number)+1 inside the same
     * transaction as the INSERT. Because the parent inspection row is already
     * locked FOR UPDATE by the caller (via lockInspection or lockClubForInspection),
     * no other concurrent writer can insert a log entry for the same inspection_id
     * and produce a duplicate sequence number. The unique key
     * `uk_aial_inspection_sequence (inspection_id, sequence_number)` is a
     * secondary safety net.
     *
     * @param PDO         $pdo
     * @param int         $inspectionId
     * @param int         $actorId
     * @param string      $actorRole       One of VALID_ACTOR_ROLES.
     * @param string      $actionType      VARCHAR(60) label, e.g. 'InspectionCreated'.
     * @param string|null $fromStatus
     * @param string|null $toStatus
     * @param array       $details         Associative array serialised as JSON.
     * @param string|null $ipAddress
     * @param string|null $userAgent
     */
    public function appendActionLog(
        \PDO $pdo,
        int $inspectionId,
        int $actorId,
        string $actorRole,
        string $actionType,
        ?string $fromStatus,
        ?string $toStatus,
        array $details = [],
        ?string $ipAddress = null,
        ?string $userAgent = null
    ): void {
        $this->requireActiveTransaction($pdo);

        // Locking the parent here makes this method safe for every caller,
        // not only callers that already acquired the inspection lock.
        $inspection = $this->lockInspection($pdo, $inspectionId);
        if ($actorRole === 'System') {
            // The current schema requires a real User FK for actor_id. Never
            // invent a system user or write a misleading audit identity.
            throw new RuntimeException('System action logging requires an explicitly assigned real user actor.');
        }
        if ($actorRole === 'ZonalCoordinator') {
            if ($actionType !== AssetInspectionEscalation::ACTION || $fromStatus !== 'Escalated' || $toStatus !== 'Escalated') {
                throw new RuntimeException('Zonal actors may only record escalation reviews.');
            }
            AssetInspectionEscalation::assertReviewer($pdo, $actorId, $inspection);
            AssetInspectionEscalation::assertReviewInput((string)($details['outcome'] ?? ''), (string)($details['notes'] ?? ''), (string)($details['reviewed_revision'] ?? ''), AssetInspectionEscalation::logs($pdo,$inspectionId));
            AssetInspectionEscalation::assertReady($pdo,$inspectionId,(string)$details['outcome']);
        } else {
            if ($actionType === AssetInspectionEscalation::ACTION) throw new RuntimeException('Only a zonal reviewer can record that action.');
            $this->assertTransitionActor($pdo, $inspection, $actorId, $actorRole);
        }

        // Derive the next sequence number while the inspection row is locked.
        $seqSql  = "
            SELECT COALESCE(MAX(`sequence_number`), 0) + 1
            FROM   `AssetInspectionActionLog`
            WHERE  `inspection_id` = :inspection_id
        ";
        $seqStmt = $pdo->prepare($seqSql);
        $seqStmt->execute([':inspection_id' => $inspectionId]);
        $sequence = (int) $seqStmt->fetchColumn();

        $detailsJson = empty($details) ? null : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $sql = "
            INSERT INTO `AssetInspectionActionLog` (
                `inspection_id`,
                `actor_id`,
                `actor_role`,
                `action_type`,
                `from_status`,
                `to_status`,
                `sequence_number`,
                `details`,
                `ip_address`,
                `user_agent`
            ) VALUES (
                :inspection_id,
                :actor_id,
                :actor_role,
                :action_type,
                :from_status,
                :to_status,
                :sequence_number,
                :details,
                :ip_address,
                :user_agent
            )
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':inspection_id'  => $inspectionId,
            ':actor_id'       => $actorId,
            ':actor_role'     => $actorRole,
            ':action_type'    => $actionType,
            ':from_status'    => $fromStatus,
            ':to_status'      => $toStatus,
            ':sequence_number' => $sequence,
            ':details'        => $detailsJson,
            ':ip_address'     => $ipAddress,
            ':user_agent'     => $userAgent,
        ]);
    }

    // =========================================================================
    // F. Email Outbox
    // =========================================================================

    /**
     * Enqueue an email notification in AssetInspectionEmailOutbox.
     *
     * IMPORTANT: Must be called within an open transaction. Does NOT send email.
     * A separate background worker dispatches pending outbox entries. No
     * lease_token is set at enqueue time — the dispatcher assigns it on pickup.
     *
     * @param PDO         $pdo
     * @param int         $inspectionId
     * @param int|null    $recipientUserId   NULL for external/non-user recipients.
     * @param string      $recipientEmail
     * @param string      $subject
     * @param string      $bodyHtml          Full HTML email body.
     * @param int         $maxAttempts       Delivery attempt limit (default 3).
     */
    public function enqueueEmail(
        \PDO $pdo,
        int $inspectionId,
        ?int $recipientUserId,
        string $recipientEmail,
        string $subject,
        string $bodyHtml,
        int $maxAttempts = 3
    ): void {
        $this->requireActiveTransaction($pdo);
        if ($maxAttempts < 1) {
            throw new \InvalidArgumentException('maxAttempts must be at least 1.');
        }

        $sql = "
            INSERT INTO `AssetInspectionEmailOutbox` (
                `inspection_id`,
                `recipient_email`,
                `recipient_user_id`,
                `email_subject`,
                `email_body_html`,
                `dispatch_status`,
                `attempts`,
                `max_attempts`
            ) VALUES (
                :inspection_id,
                :recipient_email,
                :recipient_user_id,
                :email_subject,
                :email_body_html,
                'Pending',
                0,
                :max_attempts
            )
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':inspection_id'     => $inspectionId,
            ':recipient_email'   => $recipientEmail,
            ':recipient_user_id' => $recipientUserId,
            ':email_subject'     => $subject,
            ':email_body_html'   => $bodyHtml,
            ':max_attempts'      => $maxAttempts,
        ]);
    }

    // =========================================================================
    // Helper / Utility Methods
    // =========================================================================

    /**
     * Ensure a caller-owned transaction is active before performing a
     * multi-step inspection operation.
     */
    private function requireActiveTransaction(\PDO $pdo): void
    {
        if (!$pdo->inTransaction()) {
            throw new \LogicException('An active database transaction is required.');
        }
    }

    /**
     * Serialize inspection-reference allocation within a division.
     *
     * The Division row is stable and shared by all clubs in that division,
     * unlike a club-row lock which cannot serialize different clubs.
     */
    private function lockDivisionForInspection(\PDO $pdo, int $divisionId): void
    {
        $stmt = $pdo->prepare(
            "SELECT `division_id` FROM `Division` WHERE `division_id` = :division_id FOR UPDATE"
        );
        $stmt->execute([':division_id' => $divisionId]);

        if (!$stmt->fetchColumn()) {
            throw new \RuntimeException("Division #{$divisionId} was not found.");
        }
    }

    /**
     * Lock the inspection row using SELECT ... FOR UPDATE.
     *
     * Mirrors the lockAudit() pattern from DivisionalAuditModel. Must be called
     * within an open transaction.
     *
     * @param PDO      $pdo
     * @param int      $inspectionId
     * @param int|null $divisionId   Optional division scope guard.
     *
     * @return object  The locked inspection row.
     *
     * @throws \RuntimeException  If the inspection is not found (or is outside
     *                            the given division scope).
     */
    private function lockInspection(\PDO $pdo, int $inspectionId, ?int $divisionId = null): object
    {
        $divisionClause = $divisionId !== null ? ' AND `division_id` = :division_id' : '';

        $sql = "
            SELECT *
            FROM   `AssetInspection`
            WHERE  `inspection_id` = :inspection_id
            {$divisionClause}
            LIMIT  1
            FOR UPDATE
        ";

        $params = [':inspection_id' => $inspectionId];
        if ($divisionId !== null) {
            $params[':division_id'] = $divisionId;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(\PDO::FETCH_OBJ);

        if (!$row) {
            $msg = $divisionId !== null
                ? "Inspection #{$inspectionId} not found in division #{$divisionId}."
                : "Inspection #{$inspectionId} not found.";
            throw new \RuntimeException($msg);
        }

        return $row;
    }

    /**
     * Lock and validate a club row before creating an inspection for it.
     *
     * Checks that the club exists, belongs to the given division, and has an
     * inspectable status ('Active' or 'Flagged').
     *
     * @param PDO $pdo
     * @param int $clubId
     * @param int $divisionId
     *
     * @return object  The locked club row.
     *
     * @throws \RuntimeException  If the club is not found, out of scope, or inactive.
     */
    private function lockClubForInspection(\PDO $pdo, int $clubId, int $divisionId): object
    {
        $sql = "
            SELECT `club_id`, `club_name`, `club_code`, `division_id`, `status`
            FROM   `Club`
            WHERE  `club_id`     = :club_id
              AND  `division_id` = :division_id
              AND  `status`      IN ('Active', 'Flagged')
            LIMIT  1
            FOR UPDATE
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':club_id'     => $clubId,
            ':division_id' => $divisionId,
        ]);
        $row = $stmt->fetch(\PDO::FETCH_OBJ);

        if (!$row) {
            throw new \RuntimeException(
                "Club #{$clubId} was not found in division #{$divisionId}, "
                . "or its status does not permit a new inspection. "
                . "Only Active or Flagged clubs may be inspected."
            );
        }

        return $row;
    }

    /**
     * Derive a descriptive action_type label from a status transition pair.
     *
     * Controllers may supply an explicit actionType; this fallback is used when
     * they do not.
     *
     * @param string $fromStatus
     * @param string $toStatus
     *
     * @return string
     */
    private function deriveActionType(string $fromStatus, string $toStatus): string
    {
        $map = [
            self::STATUS_UNDER_PRESIDENT_REVIEW   => 'InspectionSubmittedByTreasurer',
            self::STATUS_PRESIDENT_RESPONDED      => 'PresidentSubmittedResponses',
            self::STATUS_UNDER_COORDINATOR_REVIEW => 'OpenedForCoordinatorReview',
            self::STATUS_CLARIFICATION_REQUESTED  => 'CoordinatorRequestedClarification',
            self::STATUS_PRESIDENT_CLARIFIED      => 'PresidentSubmittedClarification',
            self::STATUS_APPROVED                 => 'InspectionApproved',
            self::STATUS_REINSPECTION_REQUESTED   => 'ReinspectionRequested',
            self::STATUS_ESCALATED                => 'InspectionEscalated',
            self::STATUS_CANCELLED                => 'InspectionCancelledByTreasurer',
        ];

        return $map[$toStatus] ?? "StatusChangedTo{$toStatus}";
    }

    /**
     * Fetch clubs eligible for inspection within a division.
     *
     * "Eligible" means status IN ('Active', 'Flagged') — the same set accepted
     * by lockClubForInspection.
     *
     * @param int $divisionId
     *
     * @return object[]
     */
    public function getEligibleCoordinators(int $divisionId): array
    {
        $stmt = $this->query(
            "SELECT user_id, first_name, last_name, email
             FROM User
             WHERE role = 'DivisionalCoordinator' AND status = 'Active' AND division_id = ?
             ORDER BY first_name, last_name, user_id",
            [$divisionId]
        );
        return $stmt->fetchAll(PDO::FETCH_OBJ);
    }

    public function getEligiblePresidents(int $divisionId): array
    {
        $stmt = $this->query(
            "SELECT u.user_id, u.first_name, u.last_name, u.email, u.club_id, c.club_name
             FROM User u
             INNER JOIN Club c ON c.club_id = u.club_id
             WHERE u.role = 'ClubPresident' AND u.status = 'Active'
               AND c.division_id = ? AND c.status IN ('Active','Flagged')
             ORDER BY c.club_name, u.first_name, u.last_name, u.user_id",
            [$divisionId]
        );
        return $stmt->fetchAll(PDO::FETCH_OBJ);
    }

    public function getEligibleClubs(int $divisionId): array
    {
        $sql = "
            SELECT `club_id`, `club_name`, `club_code`, `status`
            FROM   `Club`
            WHERE  `division_id` = :division_id
              AND  `status`      IN ('Active', 'Flagged')
              AND NOT EXISTS (
                  SELECT 1 FROM `AssetInspection` ai
                  WHERE ai.`club_id` = `Club`.`club_id`
                    AND ai.`status` NOT IN ('Cancelled', 'Approved', 'ReinspectionRequested')
              )
            ORDER  BY `club_name` ASC
        ";
        $stmt = $this->query($sql, [':division_id' => $divisionId]);
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * Fetch a division row by its primary key.
     *
     * @param int $divisionId
     *
     * @return object|null
     */
    public function getDivision(int $divisionId): ?object
    {
        $sql = "
            SELECT `division_id`, `division_name`, `zonal_id`
            FROM   `Division`
            WHERE  `division_id` = :division_id
            LIMIT  1
        ";
        $stmt = $this->query($sql, [':division_id' => $divisionId]);
        $row  = $stmt->fetch(\PDO::FETCH_OBJ);
        return $row ?: null;
    }

    /**
     * Check whether a club currently has an active inspection in progress.
     *
     * "Active" means status NOT IN ('Cancelled', 'Approved', 'ReinspectionRequested'),
     * which mirrors the generated column `active_club_id` logic in the DDL.
     *
     * This is an informational helper for controllers that want to give a
     * meaningful user message *before* attempting an INSERT. The DB constraint
     * remains the definitive guard.
     *
     * @param int $clubId
     *
     * @return object|null  The active inspection row, or null if none.
     */
    public function getActiveInspectionForClub(int $clubId): ?object
    {
        $sql = "
            SELECT `inspection_id`, `inspection_reference`, `status`, `created_at`
            FROM   `AssetInspection`
            WHERE  `club_id` = :club_id
              AND  `status`  NOT IN ('Cancelled', 'Approved', 'ReinspectionRequested')
            LIMIT  1
        ";
        $stmt = $this->query($sql, [':club_id' => $clubId]);
        $row  = $stmt->fetch(\PDO::FETCH_OBJ);
        return $row ?: null;
    }

}
