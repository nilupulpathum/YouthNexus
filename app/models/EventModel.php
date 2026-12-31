<?php

class EventModel extends Model {

    /**
     * Create a new event record.
     *
     * @param  array $data
     * @return int   Inserted event_id
     */
    public function createEvent(array $data) {
        $sql = "INSERT INTO Event (
                    title, description, event_type, max_attendance,
                    start_datetime, end_datetime, location, budget,
                    organizer_division_id, organizer_club_id, organizer_zonal_id,
                    target_scope, status, created_by, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";

        $params = [
            $data['title'],
            $data['description'] ?? null,
            $data['event_type'] ?? null,
            !empty($data['max_attendance']) ? (int)$data['max_attendance'] : null,
            $data['start_datetime'],
            $data['end_datetime'],
            $data['location'] ?? null,
            $data['budget'] ?? null,
            $data['organizer_division_id'] ?? null,
            $data['organizer_club_id'] ?? null,
            $data['organizer_zonal_id'] ?? null,
            $data['target_scope'] ?? 'AllInScope',
            $data['status'] ?? 'PendingApproval',
            $data['created_by'],
        ];

        $this->query($sql, $params);
        return (int)Database::getInstance()->getConnection()->lastInsertId();
    }

    /**
     * Update an existing event created by the current user.
     *
     * @param  int      $eventId
     * @param  int|null $divisionId
     * @param  int      $userId
     * @param  array    $data
     * @return bool
     */
    public function updateEvent($eventId, $divisionId, $userId, array $data) {
        $sql = "UPDATE Event SET
                    title = ?,
                    description = ?,
                    event_type = ?,
                    max_attendance = ?,
                    start_datetime = ?,
                    end_datetime = ?,
                    location = ?,
                    target_scope = ?
                WHERE event_id = ?
                  AND created_by = ?
                  AND (status = 'PendingApproval' OR status = 'Approved')";

        $params = [
            $data['title'],
            $data['description'] ?? null,
            $data['event_type'] ?? null,
            !empty($data['max_attendance']) ? (int)$data['max_attendance'] : null,
            $data['start_datetime'],
            $data['end_datetime'],
            $data['location'] ?? null,
            $data['target_scope'] ?? 'AllInScope',
            $eventId,
            $userId,
        ];

        if ($divisionId !== null && $divisionId > 0) {
            $sql .= " AND organizer_division_id = ?";
            $params[] = $divisionId;
        }

        $stmt = $this->query($sql, $params);
        return $stmt->rowCount() > 0;
    }

    /**
     * Find full details of a single event by ID.
     * Does NOT join EventTarget here — caller should use EventTargetModel::findByEventId().
     *
     * @param  int $eventId
     * @return object|false
     */
    public function findById($eventId) {
        $sql = "SELECT 
                    e.*,
                    d.division_name AS organizer_division_name,
                    z.zonal_name AS organizer_zonal_name,
                    c.club_name AS organizer_club_name,
                    c.club_code AS organizer_club_code,
                    CONCAT(uc.first_name, ' ', uc.last_name) AS creator_name,
                    uc.role AS creator_role,
                    uc.email AS creator_email,
                    CONCAT(ua.first_name, ' ', ua.last_name) AS approver_name,
                    ua.role AS approver_role
                FROM Event e
                LEFT JOIN Division d ON e.organizer_division_id = d.division_id
                LEFT JOIN Zone z ON (e.organizer_zonal_id = z.zonal_id OR d.zonal_id = z.zonal_id)
                LEFT JOIN Club c ON e.organizer_club_id = c.club_id
                LEFT JOIN User uc ON e.created_by = uc.user_id
                LEFT JOIN User ua ON e.approved_by = ua.user_id
                WHERE e.event_id = ?
                LIMIT 1";

        return $this->single($sql, [$eventId]);
    }

    /**
     * Retrieve all events within a division (both divisional events and club events, plus national events),
     * with optional search and filtering. Uses GROUP BY to avoid duplicates from multi-target events.
     *
     * @param  int   $divisionId
     * @param  array $filters
     * @return array
     */
    public function getEventsByDivision($divisionId, array $filters = []) {
        $sql = "SELECT 
                    e.*,
                    d.division_name AS organizer_division_name,
                    c.club_name AS organizer_club_name,
                    GROUP_CONCAT(DISTINCT tc.club_name ORDER BY tc.club_name ASC SEPARATOR ', ') AS target_club_names,
                    GROUP_CONCAT(DISTINCT et.target_club_id ORDER BY et.target_club_id ASC SEPARATOR ',') AS target_club_ids,
                    CONCAT(uc.first_name, ' ', uc.last_name) AS creator_name
                FROM Event e
                LEFT JOIN Division d ON e.organizer_division_id = d.division_id
                LEFT JOIN Club c ON e.organizer_club_id = c.club_id
                LEFT JOIN EventTarget et ON e.event_id = et.event_id
                LEFT JOIN Club tc ON et.target_club_id = tc.club_id
                LEFT JOIN User uc ON e.created_by = uc.user_id
                WHERE (e.organizer_division_id = :division_id 
                       OR e.organizer_club_id IN (SELECT club_id FROM Club WHERE division_id = :division_id_clubs)
                       OR (e.organizer_division_id IS NULL AND e.organizer_club_id IS NULL AND e.organizer_zonal_id IS NULL))";

        $params = [
            'division_id'       => $divisionId,
            'division_id_clubs' => $divisionId,
        ];

        if (!empty($filters['division_only'])) {
            $sql .= " AND (e.organizer_division_id IS NOT NULL OR e.organizer_club_id IS NOT NULL)";
        }

        // Filter: Status
        if (!empty($filters['status']) && $filters['status'] !== 'All') {
            $sql .= " AND e.status = :status";
            $params['status'] = $filters['status'];
        }

        // Filter: Event Type
        if (!empty($filters['event_type'])) {
            $sql .= " AND e.event_type = :event_type";
            $params['event_type'] = $filters['event_type'];
        }

        // Filter: Target Audience scope (AllInScope vs SelectedClubs)
        if (!empty($filters['target_scope'])) {
            if ($filters['target_scope'] === 'AllInScope') {
                $sql .= " AND e.target_scope = 'AllInScope'";
            } elseif ($filters['target_scope'] === 'SelectedClubs') {
                $sql .= " AND e.target_scope = 'SelectedClubs'";
            }
        }

        // Filter: Specific club within SelectedClubs events
        if (!empty($filters['target_club_id'])) {
            $sql .= " AND et.target_club_id = :target_club_id";
            $params['target_club_id'] = (int)$filters['target_club_id'];
        }

        // Filter: Date Range
        if (!empty($filters['date_from'])) {
            $sql .= " AND DATE(e.start_datetime) >= :date_from";
            $params['date_from'] = $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $sql .= " AND DATE(e.start_datetime) <= :date_to";
            $params['date_to'] = $filters['date_to'];
        }

        // Filter: Free-text search
        if (!empty($filters['search'])) {
            $search = '%' . trim($filters['search']) . '%';
            $sql .= " AND (e.title LIKE :s_title 
                           OR e.description LIKE :s_desc 
                           OR e.location LIKE :s_loc 
                           OR e.event_type LIKE :s_type
                           OR c.club_name LIKE :s_club
                           OR tc.club_name LIKE :s_tclub)";
            $params['s_title'] = $search;
            $params['s_desc']  = $search;
            $params['s_loc']   = $search;
            $params['s_type']  = $search;
            $params['s_club']  = $search;
            $params['s_tclub'] = $search;
        }

        $sql .= " GROUP BY e.event_id ORDER BY e.start_datetime DESC, e.event_id DESC";

        return $this->resultSet($sql, $params);
    }

    /**
     * Retrieve all events nationwide across all levels (National, Zonal, Divisional, Club),
     * with comprehensive filtering options for NYSC Administrator.
     *
     * @param  array $filters
     * @return array
     */
    public function getAllEventsForAdmin(array $filters = []) {
        $sql = "SELECT 
                    e.*,
                    d.division_name AS organizer_division_name,
                    z.zonal_name AS organizer_zonal_name,
                    c.club_name AS organizer_club_name,
                    c.club_code AS organizer_club_code,
                    c.division_id AS club_division_id,
                    cd.division_name AS club_division_name,
                    cz.zonal_name AS club_zonal_name,
                    CASE
                        WHEN e.organizer_division_id IS NULL AND e.organizer_club_id IS NULL AND e.organizer_zonal_id IS NULL THEN 'National'
                        WHEN e.organizer_zonal_id IS NOT NULL THEN 'Zonal'
                        WHEN e.organizer_division_id IS NOT NULL THEN 'Divisional'
                        WHEN e.organizer_club_id IS NOT NULL THEN 'Club'
                        ELSE 'National'
                    END AS event_level,
                    GROUP_CONCAT(DISTINCT tc.club_name ORDER BY tc.club_name ASC SEPARATOR ', ') AS target_club_names,
                    GROUP_CONCAT(DISTINCT et.target_club_id ORDER BY et.target_club_id ASC SEPARATOR ',') AS target_club_ids,
                    CONCAT(uc.first_name, ' ', uc.last_name) AS creator_name,
                    uc.role AS creator_role,
                    CONCAT(ua.first_name, ' ', ua.last_name) AS approver_name
                FROM Event e
                LEFT JOIN Division d ON e.organizer_division_id = d.division_id
                LEFT JOIN Zone z ON (e.organizer_zonal_id = z.zonal_id OR d.zonal_id = z.zonal_id)
                LEFT JOIN Club c ON e.organizer_club_id = c.club_id
                LEFT JOIN Division cd ON c.division_id = cd.division_id
                LEFT JOIN Zone cz ON cd.zonal_id = cz.zonal_id
                LEFT JOIN EventTarget et ON e.event_id = et.event_id
                LEFT JOIN Club tc ON et.target_club_id = tc.club_id
                LEFT JOIN User uc ON e.created_by = uc.user_id
                LEFT JOIN User ua ON e.approved_by = ua.user_id
                WHERE 1=1";

        $params = [];

        // Filter: Event Level (National, Zonal, Divisional, Club)
        if (!empty($filters['event_level']) && $filters['event_level'] !== 'All') {
            switch ($filters['event_level']) {
                case 'National':
                    $sql .= " AND (e.organizer_division_id IS NULL AND e.organizer_club_id IS NULL AND e.organizer_zonal_id IS NULL)";
                    break;
                case 'Zonal':
                    $sql .= " AND e.organizer_zonal_id IS NOT NULL";
                    break;
                case 'Divisional':
                    $sql .= " AND e.organizer_division_id IS NOT NULL";
                    break;
                case 'Club':
                    $sql .= " AND e.organizer_club_id IS NOT NULL";
                    break;
            }
        }

        // Filter: Zone
        if (!empty($filters['zone_id'])) {
            $sql .= " AND (e.organizer_zonal_id = :zone_id OR d.zonal_id = :zone_id_d OR cd.zonal_id = :zone_id_c)";
            $params['zone_id']   = (int)$filters['zone_id'];
            $params['zone_id_d'] = (int)$filters['zone_id'];
            $params['zone_id_c'] = (int)$filters['zone_id'];
        }

        // Filter: Division
        if (!empty($filters['division_id'])) {
            $sql .= " AND (e.organizer_division_id = :division_id OR c.division_id = :division_id_c)";
            $params['division_id']   = (int)$filters['division_id'];
            $params['division_id_c'] = (int)$filters['division_id'];
        }

        // Filter: Club (either organizer club or target club)
        if (!empty($filters['club_id'])) {
            $sql .= " AND (e.organizer_club_id = :club_id OR et.target_club_id = :club_id_t)";
            $params['club_id']   = (int)$filters['club_id'];
            $params['club_id_t'] = (int)$filters['club_id'];
        }

        // Filter: Status
        if (!empty($filters['status']) && $filters['status'] !== 'All') {
            $sql .= " AND e.status = :status";
            $params['status'] = $filters['status'];
        }

        // Filter: Event Type
        if (!empty($filters['event_type'])) {
            $sql .= " AND e.event_type = :event_type";
            $params['event_type'] = $filters['event_type'];
        }

        // Filter: Target Audience scope
        if (!empty($filters['target_scope'])) {
            if ($filters['target_scope'] === 'AllInScope') {
                $sql .= " AND e.target_scope = 'AllInScope'";
            } elseif ($filters['target_scope'] === 'SelectedClubs') {
                $sql .= " AND e.target_scope = 'SelectedClubs'";
            }
        }

        // Filter: Specific Target Club within SelectedClubs
        if (!empty($filters['target_club_id'])) {
            $sql .= " AND et.target_club_id = :target_club_id";
            $params['target_club_id'] = (int)$filters['target_club_id'];
        }

        // Filter: Date Range
        if (!empty($filters['date_from'])) {
            $sql .= " AND DATE(e.start_datetime) >= :date_from";
            $params['date_from'] = $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $sql .= " AND DATE(e.start_datetime) <= :date_to";
            $params['date_to'] = $filters['date_to'];
        }

        // Filter: Free-text search
        if (!empty($filters['search'])) {
            $search = '%' . trim($filters['search']) . '%';
            $sql .= " AND (e.title LIKE :s_title 
                           OR e.description LIKE :s_desc 
                           OR e.location LIKE :s_loc 
                           OR e.event_type LIKE :s_type
                           OR c.club_name LIKE :s_club
                           OR d.division_name LIKE :s_div
                           OR z.zonal_name LIKE :s_zone
                           OR tc.club_name LIKE :s_tclub
                           OR CONCAT(uc.first_name, ' ', uc.last_name) LIKE :s_creator)";
            $params['s_title']   = $search;
            $params['s_desc']    = $search;
            $params['s_loc']     = $search;
            $params['s_type']    = $search;
            $params['s_club']    = $search;
            $params['s_div']     = $search;
            $params['s_zone']    = $search;
            $params['s_tclub']   = $search;
            $params['s_creator'] = $search;
        }

        $sql .= " GROUP BY e.event_id ORDER BY e.start_datetime DESC, e.event_id DESC";

        return $this->resultSet($sql, $params);
    }

    /**
     * Compute national stat card metrics across all levels.
     *
     * @return array
     */
    public function getNationalStats() {
        // 1. Awaiting Approval (All PendingApproval events)
        $awaiting = $this->single(
            "SELECT COUNT(*) AS total FROM Event WHERE status = 'PendingApproval'"
        );

        // 2. Approved / Upcoming (All Approved events with end_datetime >= NOW())
        $approvedUpcoming = $this->single(
            "SELECT COUNT(*) AS total FROM Event WHERE status = 'Approved' AND end_datetime >= NOW()"
        );

        // 3. Hosted This Year (All events with start_datetime in current calendar year)
        $hostedThisYear = $this->single(
            "SELECT COUNT(*) AS total FROM Event WHERE YEAR(start_datetime) = YEAR(CURDATE())"
        );

        // 4. Total National Events
        $nationalEvents = $this->single(
            "SELECT COUNT(*) AS total FROM Event WHERE organizer_division_id IS NULL AND organizer_club_id IS NULL AND organizer_zonal_id IS NULL"
        );

        return [
            'awaiting_approval' => (int)($awaiting->total ?? 0),
            'approved_upcoming' => (int)($approvedUpcoming->total ?? 0),
            'hosted_this_year'  => (int)($hostedThisYear->total ?? 0),
            'national_events'   => (int)($nationalEvents->total ?? 0),
        ];
    }

    /**
     * Fetch all zones for filter dropdowns.
     *
     * @return array
     */
    public function getAllZones() {
        return $this->resultSet("SELECT zonal_id, zonal_name FROM Zone ORDER BY zonal_name ASC");
    }

    /**
     * Fetch all divisions with zone details for filter dropdowns.
     *
     * @return array
     */
    public function getAllDivisions() {
        return $this->resultSet("SELECT d.division_id, d.division_name, d.zonal_id, z.zonal_name 
                                  FROM Division d 
                                  LEFT JOIN Zone z ON d.zonal_id = z.zonal_id 
                                  ORDER BY d.division_name ASC");
    }

    /**
     * Fetch all active clubs nationwide with division and zone info.
     *
     * @return array
     */
    public function getAllClubs() {
        return $this->resultSet("SELECT c.club_id, c.club_name, c.club_code, c.division_id, d.division_name, d.zonal_id, z.zonal_name
                                  FROM Club c
                                  LEFT JOIN Division d ON c.division_id = d.division_id
                                  LEFT JOIN Zone z ON d.zonal_id = z.zonal_id
                                  WHERE c.status != 'Disbanded'
                                  ORDER BY c.club_name ASC");
    }

    /**
     * Fetch all distinct event types nationwide across all events.
     *
     * @return array
     */
    public function getAllUniqueEventTypes() {
        return $this->resultSet("SELECT DISTINCT event_type 
                                  FROM Event 
                                  WHERE event_type IS NOT NULL AND event_type != '' 
                                  ORDER BY event_type ASC");
    }

    /**
     * Compute stat card metrics for the division.
     *
     * @param  int $divisionId
     * @return array
     */
    public function getDivisionStats($divisionId) {
        $scopeSql = "(e.organizer_division_id = ? OR e.organizer_club_id IN (SELECT club_id FROM Club WHERE division_id = ?))";

        // 1. Awaiting Approval (PendingApproval)
        $awaiting = $this->single(
            "SELECT COUNT(*) AS total FROM Event e WHERE {$scopeSql} AND e.status = 'PendingApproval'",
            [$divisionId, $divisionId]
        );

        // 2. Approved / Upcoming (Approved and end_datetime >= NOW())
        $approvedUpcoming = $this->single(
            "SELECT COUNT(*) AS total FROM Event e WHERE {$scopeSql} AND e.status = 'Approved' AND e.end_datetime >= NOW()",
            [$divisionId, $divisionId]
        );

        // 3. Hosted This Year (Current calendar year start_datetime)
        $hostedThisYear = $this->single(
            "SELECT COUNT(*) AS total FROM Event e WHERE {$scopeSql} AND YEAR(e.start_datetime) = YEAR(CURDATE())",
            [$divisionId, $divisionId]
        );

        return [
            'awaiting_approval' => (int)($awaiting->total ?? 0),
            'approved_upcoming' => (int)($approvedUpcoming->total ?? 0),
            'hosted_this_year'  => (int)($hostedThisYear->total ?? 0),
        ];
    }

    /**
     * Fetch all clubs in a division for the Target Audience picker.
     *
     * @param  int $divisionId
     * @return array
     */
    public function getClubsByDivision($divisionId) {
        $sql = "SELECT club_id, club_name, club_code, status 
                FROM Club 
                WHERE division_id = ? AND status != 'Disbanded' 
                ORDER BY club_name ASC";

        return $this->resultSet($sql, [$divisionId]);
    }

    /**
     * Fetch distinct event types that exist in a division's events.
     * Used to populate the Event Type filter dropdown.
     *
     * @param  int $divisionId
     * @return array
     */
    public function getUniqueEventTypes($divisionId) {
        $sql = "SELECT DISTINCT event_type 
                FROM Event 
                WHERE (organizer_division_id = ? 
                       OR organizer_club_id IN (SELECT club_id FROM Club WHERE division_id = ?))
                  AND event_type IS NOT NULL 
                  AND event_type != ''
                ORDER BY event_type ASC";

        return $this->resultSet($sql, [$divisionId, $divisionId]);
    }

    /**
     * Fetch division details by division_id.
     *
     * @param  int $divisionId
     * @return object|false
     */
    public function getDivisionById($divisionId) {
        return $this->single(
            "SELECT division_id, division_name, zonal_id FROM Division WHERE division_id = ? LIMIT 1",
            [$divisionId]
        );
    }

    /**
     * Find pending events for a division awaiting coordinator approval.
     * Includes both Divisional events and Club events in this division.
     *
     * @param  int $divisionId
     * @return array
     */
    public function findPendingClubEventsByDivision($divisionId) {
        $sql = "SELECT e.*, c.club_name, c.club_code,
                       d.division_name AS organizer_division_name,
                       u.first_name, u.last_name, u.role AS creator_role,
                       CONCAT(u.first_name, ' ', u.last_name) AS creator_name
                FROM Event e
                LEFT JOIN Club c ON e.organizer_club_id = c.club_id
                LEFT JOIN Division d ON e.organizer_division_id = d.division_id
                JOIN User u ON e.created_by = u.user_id
                WHERE (e.organizer_division_id = ? OR c.division_id = ?)
                  AND e.status = 'PendingApproval'
                ORDER BY e.created_at ASC";

        return $this->resultSet($sql, [$divisionId, $divisionId]);
    }

    /**
     * Find events for a division filtered by status.
     *
     * @param  int    $divisionId
     * @param  string $status  PendingApproval | Approved | Rejected
     * @return array
     */
    public function findClubEventsByDivisionAndStatus($divisionId, $status) {
        $sql = "SELECT e.*, c.club_name, c.club_code,
                       d.division_name AS organizer_division_name,
                       u.first_name, u.last_name, u.role AS creator_role,
                       CONCAT(u.first_name, ' ', u.last_name) AS creator_name,
                       appr.first_name AS approver_first_name, appr.last_name AS approver_last_name,
                       CONCAT(appr.first_name, ' ', appr.last_name) AS approver_name
                FROM Event e
                LEFT JOIN Club c ON e.organizer_club_id = c.club_id
                LEFT JOIN Division d ON e.organizer_division_id = d.division_id
                JOIN User u ON e.created_by = u.user_id
                LEFT JOIN User appr ON e.approved_by = appr.user_id
                WHERE (e.organizer_division_id = ? OR c.division_id = ?)
                  AND e.status = ?
                ORDER BY e.start_datetime DESC";

        return $this->resultSet($sql, [(int)$divisionId, (int)$divisionId, $status]);
    }

    /**
     * Count events in a division by status.
     *
     * @param  int    $divisionId
     * @param  string $status
     * @return int
     */
    public function countClubEventsByDivisionAndStatus($divisionId, $status) {
        $sql = "SELECT COUNT(*) AS total
                FROM Event e
                LEFT JOIN Club c ON e.organizer_club_id = c.club_id
                WHERE (e.organizer_division_id = ? OR c.division_id = ?)
                  AND e.status = ?";

        $res = $this->single($sql, [$divisionId, $divisionId, $status]);
        return (int)($res->total ?? 0);
    }

    /**
     * Update the status and approval details of an event.
     *
     * @param  int         $eventId
     * @param  string      $status
     * @param  int         $userId
     * @param  string|null $remarks
     * @return void
     */
    public function updateEventStatus($eventId, $status, $userId, $remarks = null) {
        $sql    = "UPDATE Event SET status = ?, approved_by = ?";
        $params = [$status, $userId];

        if ($remarks !== null) {
            $sql    .= ", rejection_remarks = ?";
            $params[] = $remarks;
        }

        $sql    .= " WHERE event_id = ?";
        $params[] = $eventId;

        $this->query($sql, $params);
    }

    public function decidePendingEvent(
        int $eventId,
        int $divisionId,
        int $userId,
        string $status,
        ?string $remarks
    ): bool {
        if (!in_array($status, ['Approved', 'Rejected'], true)) {
            throw new InvalidArgumentException('Select a valid event decision.');
        }
        $stmt = $this->query(
            "UPDATE Event e
             LEFT JOIN Club c ON c.club_id = e.organizer_club_id
             SET e.status = ?, e.approved_by = ?, e.rejection_remarks = ?
             WHERE e.event_id = ? AND e.status = 'PendingApproval'
               AND (e.organizer_division_id = ? OR c.division_id = ?)",
            [$status, $userId, $remarks, $eventId, $divisionId, $divisionId]
        );
        return $stmt->rowCount() === 1;
    }

    public function transitionDivisionalEvent(
        int $eventId,
        int $divisionId,
        int $userId,
        string $fromStatus,
        string $toStatus,
        ?string $reason = null,
        bool $requireOwnership = true
    ): bool {
        $allowed = [
            'Draft:PendingApproval',
            'Draft:Withdrawn',
            'PendingApproval:Withdrawn',
            'Approved:CancellationPending',
        ];
        if (!in_array($fromStatus . ':' . $toStatus, $allowed, true)) {
            throw new InvalidArgumentException('This event transition is not permitted.');
        }

        $reason = trim((string) $reason);
        if (in_array($toStatus, ['Withdrawn', 'CancellationPending'], true)
            && (strlen($reason) < 5 || strlen($reason) > 1000)) {
            throw new InvalidArgumentException('Provide a reason between 5 and 1000 characters.');
        }

        $ownershipSql = $requireOwnership ? ' AND created_by = ?' : '';
        $params = [$toStatus, $reason !== '' ? $reason : null, $userId, $eventId, $divisionId, $fromStatus];
        if ($requireOwnership) {
            $params[] = $userId;
        }
        $stmt = $this->query(
            "UPDATE Event
             SET status = ?, lifecycle_reason = ?, lifecycle_requested_by = ?,
                 lifecycle_requested_at = NOW(), lifecycle_decided_by = NULL,
                 lifecycle_decided_at = NULL
             WHERE event_id = ? AND organizer_division_id = ? AND status = ?{$ownershipSql}",
            $params
        );
        return $stmt->rowCount() === 1;
    }

    public function deleteDivisionalDraft(int $eventId, int $divisionId, int $userId): bool {
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $select = $pdo->prepare(
                "SELECT event_id FROM Event
                 WHERE event_id = ? AND organizer_division_id = ? AND created_by = ? AND status = 'Draft'
                 FOR UPDATE"
            );
            $select->execute([$eventId, $divisionId, $userId]);
            if (!$select->fetchColumn()) {
                $pdo->rollBack();
                return false;
            }
            $pdo->prepare('DELETE FROM EventTarget WHERE event_id = ?')->execute([$eventId]);
            $deleted = $pdo->prepare("DELETE FROM Event WHERE event_id = ? AND status = 'Draft'");
            $deleted->execute([$eventId]);
            $pdo->commit();
            return $deleted->rowCount() === 1;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        }
    }

    public function decideDivisionalCancellation(
        int $eventId,
        int $divisionId,
        int $userId,
        bool $approve,
        string $remarks
    ): bool {
        $remarks = trim($remarks);
        if (strlen($remarks) < 5 || strlen($remarks) > 1000) {
            throw new InvalidArgumentException('Provide decision remarks between 5 and 1000 characters.');
        }
        $status = $approve ? 'Cancelled' : 'Approved';
        $stmt = $this->query(
            "UPDATE Event
             SET status = ?, lifecycle_reason = ?, lifecycle_decided_by = ?, lifecycle_decided_at = NOW()
             WHERE event_id = ? AND organizer_division_id = ? AND status = 'CancellationPending'",
            [$status, $remarks, $userId, $eventId, $divisionId]
        );
        return $stmt->rowCount() === 1;
    }

    // ---------------------------------------------------------------
    // CLUB SCOPE (D2: club dashboards read/write their own events)
    // ---------------------------------------------------------------

    public function getClubEvents($clubId) {
        return $this->resultSet(
            "SELECT e.*,
                    CONCAT(u.first_name, ' ', u.last_name) AS creator_name,
                    u.role AS creator_role
             FROM Event e
             JOIN User u ON e.created_by = u.user_id
             WHERE e.organizer_club_id = ?
             ORDER BY e.start_datetime DESC",
            [(int) $clubId]
        );
    }

    public function countClubEventsByStatus($clubId) {
        $rows = $this->resultSet(
            "SELECT status, COUNT(*) AS total FROM Event
             WHERE organizer_club_id = ? GROUP BY status",
            [(int) $clubId]
        );
        $counts = ['PendingApproval' => 0, 'Approved' => 0, 'Completed' => 0];
        foreach ($rows as $r) {
            if (array_key_exists($r->status, $counts)) {
                $counts[$r->status] = (int) $r->total;
            }
        }
        return $counts;
    }

    /**
     * CV timeline source (OUTSIDE item 1): club events the member actually
     * attended (Present), newest first, with datetimes so callers can apply
     * the hours rule (event duration x attendance). Read-only.
     *
     * @return object[]  event_id, title, event_type, location,
     *                   start_datetime, end_datetime, status
     */
    public function getMemberCvEvents($clubId, $userId, $limit = 12) {
        return $this->resultSet(
            "SELECT e.event_id, e.title, e.event_type, e.location,
                    e.start_datetime, e.end_datetime, e.status
             FROM Attendance a
             JOIN Event e ON a.event_id = e.event_id
             WHERE a.user_id = ? AND e.organizer_club_id = ? AND a.status = 'Present'
             ORDER BY e.start_datetime DESC
             LIMIT " . max(1, (int) $limit),
            [(int) $userId, (int) $clubId]
        );
    }

    /**
     * Scope + targeting predicate shared by getVisibleEvents() and
     * findVisibleEvent(): appends the AND fragment and fills $params
     * (unique placeholder names — native prepares forbid reuse).
     */
    private function visibleEventScopeSql($clubId, $divisionId, $zonalId, array &$params) {
        $clubId = (int) $clubId ?: null;
        $divisionId = (int) $divisionId ?: null;
        $zonalId = (int) $zonalId ?: null;
        if ($clubId === null && $divisionId === null && $zonalId === null) {
            return '';
        }
        // Audience targeting is enforced independently of geography.
        $targetTerms = [];
        if ($clubId !== null) {
            $targetTerms[] = 't.target_club_id = :club_t';
            $params['club_t'] = $clubId;
        }
        if ($divisionId !== null) {
            $targetTerms[] = 't.target_division_id = :division_t';
            $params['division_t'] = $divisionId;
        }
        if ($zonalId !== null) {
            $targetTerms[] = 't.target_zonal_id = :zonal_t';
            $params['zonal_t'] = $zonalId;
        }
        if ($clubId !== null) {
            // E3/E4: for Club viewers the organizer level decides and the
            // club ID takes precedence. Club rows can carry division and
            // zone IDs, so bare geography terms would leak another club's
            // private events into this club's browser.
            $scopeTerms = ['(e.organizer_club_id IS NOT NULL AND e.organizer_club_id = :club_s)'];
            $params['club_s'] = $clubId;
            if ($divisionId !== null) {
                $scopeTerms[] = '(e.organizer_club_id IS NULL AND e.organizer_division_id = :division_s)';
                $params['division_s'] = $divisionId;
            }
            if ($zonalId !== null) {
                $scopeTerms[] = '(e.organizer_club_id IS NULL AND e.organizer_division_id IS NULL AND e.organizer_zonal_id = :zonal_s)';
                $params['zonal_s'] = $zonalId;
            }
            $scopeTerms[] = '(e.organizer_club_id IS NULL AND e.organizer_division_id IS NULL AND e.organizer_zonal_id IS NULL)';
        } else {
            // Oversight tiers keep the established geography: division and
            // zone officers still see their own clubs' events.
            $scopeTerms = [];
            if ($divisionId !== null) {
                $scopeTerms[] = 'e.organizer_division_id = :division_s';
                // Club-organized events also belong to their club's division.
                $scopeTerms[] = 'sc.division_id = :division_c';
                $params['division_s'] = $divisionId;
                $params['division_c'] = $divisionId;
            }
            if ($zonalId !== null) {
                $scopeTerms[] = 'e.organizer_zonal_id = :zonal_s';
                // ... and to their club's division's zone.
                $scopeTerms[] = 'sd.zonal_id = :zonal_c';
                $params['zonal_s'] = $zonalId;
                $params['zonal_c'] = $zonalId;
            }
            $scopeTerms[] = '(e.organizer_club_id IS NULL
                              AND e.organizer_division_id IS NULL
                              AND e.organizer_zonal_id IS NULL)';
        }
        return ' AND (' . implode(' OR ', $scopeTerms) . ')'
            . " AND (e.target_scope = 'AllInScope'
                     OR EXISTS (SELECT 1 FROM EventTarget t
                                WHERE t.event_id = e.event_id
                                  AND (" . implode(' OR ', $targetTerms) . ')))';
    }

    /**
     * Events browser source (fix/club-event-wiring): every non-draft,
     * non-rejected event visible to the viewer, with live attendance
     * counts for sorting. Scope = own club + own division + own zone +
     * national rows; SelectedClubs targeting is enforced; NYSC (no scope
     * at all) sees everything. Read-only.
     *
     * @return object[]  event rows + present_count + marked_count
     */
    public function getVisibleEvents($clubId, $divisionId, $zonalId, $limit = 60) {
        $sql = "SELECT e.event_id, e.title, e.description, e.event_type,
                       e.location, e.start_datetime, e.end_datetime,
                       e.status, e.created_at,
                       e.organizer_club_id, e.organizer_division_id, e.organizer_zonal_id,
                       COUNT(CASE WHEN a.status = 'Present' THEN 1 END) AS present_count,
                       COUNT(a.user_id) AS marked_count
                FROM Event e
                LEFT JOIN Attendance a ON a.event_id = e.event_id
                LEFT JOIN Club sc ON sc.club_id = e.organizer_club_id
                LEFT JOIN Division sd ON sd.division_id = sc.division_id
                WHERE e.status IN ('PendingApproval', 'Approved', 'Completed')";
        $params = [];
        $sql .= $this->visibleEventScopeSql($clubId, $divisionId, $zonalId, $params);
        $sql .= " GROUP BY e.event_id
                  ORDER BY e.start_datetime ASC
                  LIMIT " . max(1, (int) $limit);
        return $this->resultSet($sql, $params);
    }

    /**
     * Single event, same visibility rules as getVisibleEvents(). Used to
     * authorize RSVP writes. Returns the row or false.
     */
    public function findVisibleEvent($eventId, $clubId, $divisionId, $zonalId) {
        $sql = "SELECT e.event_id, e.title, e.start_datetime, e.end_datetime, e.status
                FROM Event e
                LEFT JOIN Club sc ON sc.club_id = e.organizer_club_id
                LEFT JOIN Division sd ON sd.division_id = sc.division_id
                WHERE e.event_id = :event_id
                  AND e.status IN ('PendingApproval', 'Approved', 'Completed')";
        $params = ['event_id' => (int) $eventId];
        $sql .= $this->visibleEventScopeSql($clubId, $divisionId, $zonalId, $params);
        return $this->single($sql . " LIMIT 1", $params);
    }

    public function createClubEvent($clubId, $divisionId, $userId, $title, $type, $location, $budget, $start, $end) {
        return $this->createEvent([
            'title'                => $title,
            'event_type'           => $type,
            'location'             => $location,
            'budget'               => $budget !== null ? (float) $budget : null,
            'start_datetime'       => $start,
            'end_datetime'         => $end,
            'organizer_club_id'    => (int) $clubId,
            'organizer_division_id' => (int) $divisionId,
            'target_scope'         => 'AllInScope',
            'status'               => 'PendingApproval',
            'created_by'           => (int) $userId,
        ]);
    }

    /**
     * President decision on a pending club event. Scoped: only pending
     * events of the president's own club move. Returns affected rows.
     */
    public function decideClubEvent($clubId, $eventId, $userId, $decision, $remarks = '') {
        if ($decision === 'approve') {
            $stmt = $this->query(
                "UPDATE Event SET status = 'Approved', approved_by = ?, rejection_remarks = NULL
                 WHERE event_id = ? AND organizer_club_id = ? AND status = 'PendingApproval'",
                [(int) $userId, (int) $eventId, (int) $clubId]
            );
        } else {
            $stmt = $this->query(
                "UPDATE Event SET status = 'Rejected', approved_by = ?, rejection_remarks = ?
                 WHERE event_id = ? AND organizer_club_id = ? AND status = 'PendingApproval'",
                [(int) $userId, $remarks, (int) $eventId, (int) $clubId]
            );
        }
        return $stmt->rowCount();
    }

    /**
     * Secretary marks an approved club event completed. Scoped. Returns rows.
     */
    public function completeClubEvent($clubId, $eventId) {
        $stmt = $this->query(
            "UPDATE Event SET status = 'Completed'
             WHERE event_id = ? AND organizer_club_id = ? AND status = 'Approved'",
            [(int) $eventId, (int) $clubId]
        );
        return $stmt->rowCount();
    }

    /**
     * Secretary edits a PendingApproval, Approved or Rejected own-club event.
     * Pending stays pending (UPDATE_EVENT); Approved/Rejected go back to
     * PendingApproval for the president to decide again (RESUBMIT_EVENT).
     * Returns deleted-style result: updated flag, named reason, previous state.
     */
    public function updateClubEvent($clubId, $eventId, array $values, $actorId) {
        $current = $this->single(
            "SELECT status FROM Event
              WHERE event_id = ? AND organizer_club_id = ?
              LIMIT 1",
            [(int) $eventId, (int) $clubId]
        );
        if (!$current) {
            return ['updated' => false, 'reason' => 'not_found', 'was_pending' => false];
        }
        if (!in_array($current->status ?? '', ['PendingApproval', 'Approved', 'Rejected'], true)) {
            return ['updated' => false, 'reason' => 'invalid_status', 'was_pending' => false];
        }
        $wasPending = ($current->status === 'PendingApproval');

        $stmt = $this->query(
            "UPDATE Event SET title = ?, event_type = ?, location = ?,
                    start_datetime = ?, end_datetime = ?, budget = ?,
                    status = 'PendingApproval', approved_by = NULL, rejection_remarks = NULL
             WHERE event_id = ? AND organizer_club_id = ?
               AND status IN ('PendingApproval', 'Approved', 'Rejected')",
            [
                $values['title'], $values['type'], $values['location'],
                $values['start'], $values['end'],
                $values['budget'] !== null ? (float) $values['budget'] : null,
                (int) $eventId, (int) $clubId,
            ]
        );
        if ($stmt->rowCount() < 1) {
            return ['updated' => false, 'reason' => 'not_found', 'was_pending' => false];
        }

        require_once __DIR__ . '/AuditLogModel.php';
        $audit = new AuditLogModel();
        if ($wasPending) {
            $audit->log($actorId, 'UPDATE_EVENT', 'Event', (int) $eventId, "Edited pending club event '{$values['title']}'");
        } else {
            $audit->log($actorId, 'RESUBMIT_EVENT', 'Event', (int) $eventId, "Edited club event '{$values['title']}' and returned it for approval");
        }
        return ['updated' => true, 'reason' => null, 'was_pending' => $wasPending];
    }

    /**
     * Secretary deletes a Rejected own-club event outright. Recorded
     * attendance or RSVP responses block the delete with a named blocker so
     * nothing used downstream disappears silently. Scoped; audits DELETE_EVENT.
     *
     * @return array{deleted: bool, reason: ?string, blockers: array}
     */
    public function deleteClubEvent($clubId, $eventId, $actorId = null) {
        $target = $this->single(
            "SELECT event_id FROM Event
              WHERE event_id = ? AND organizer_club_id = ? AND status = 'Rejected'
              LIMIT 1",
            [(int) $eventId, (int) $clubId]
        );
        if (!$target) {
            return ['deleted' => false, 'reason' => 'not_found', 'blockers' => []];
        }

        $blockers = [];
        $attendance = (int) ($this->single(
            "SELECT COUNT(*) AS total FROM Attendance WHERE event_id = ?",
            [(int) $eventId]
        )->total ?? 0);
        if ($attendance > 0) {
            $blockers[] = ['table' => 'Attendance', 'count' => $attendance];
        }
        $rsvp = (int) ($this->single(
            "SELECT COUNT(*) AS total FROM EventRsvp WHERE event_id = ?",
            [(int) $eventId]
        )->total ?? 0);
        if ($rsvp > 0) {
            $blockers[] = ['table' => 'EventRsvp', 'count' => $rsvp];
        }
        if ($blockers) {
            return ['deleted' => false, 'reason' => 'blocked', 'blockers' => $blockers];
        }

        $stmt = $this->query(
            "DELETE FROM Event
              WHERE event_id = ? AND organizer_club_id = ? AND status = 'Rejected'",
            [(int) $eventId, (int) $clubId]
        );
        if ($stmt->rowCount() < 1) {
            return ['deleted' => false, 'reason' => 'not_found', 'blockers' => []];
        }

        if ($actorId !== null) {
            require_once __DIR__ . '/AuditLogModel.php';
            (new AuditLogModel())->log($actorId, 'DELETE_EVENT', 'Event', (int) $eventId, 'Deleted rejected club event');
        }
        return ['deleted' => true, 'reason' => null, 'blockers' => []];
    }

    // ---------------------------------------------------------------
    // ZONAL SCOPE (D9: zonal programme events)
    // ---------------------------------------------------------------

    public function getZonalEvents($zonalId) {
        return $this->resultSet(
            "SELECT e.*,
                    CONCAT(u.first_name, ' ', u.last_name) AS creator_name,
                    u.role AS creator_role,
                    GROUP_CONCAT(DISTINCT d.division_name ORDER BY d.division_name SEPARATOR ', ') AS target_divisions
             FROM Event e
             JOIN User u ON e.created_by = u.user_id
             LEFT JOIN EventTarget et ON et.event_id = e.event_id
             LEFT JOIN Division d ON d.division_id = et.target_division_id
             WHERE e.organizer_zonal_id = ?
             GROUP BY e.event_id
             ORDER BY e.start_datetime DESC",
            [(int) $zonalId]
        );
    }

    public function findZoneDivision($zonalId, $name) {
        return $this->single(
            "SELECT division_id, division_name FROM Division
             WHERE zonal_id = ? AND division_name = ? LIMIT 1",
            [(int) $zonalId, $name]
        );
    }

    public function getZoneDivisions($zonalId) {
        return $this->resultSet(
            "SELECT division_id, division_name FROM Division
             WHERE zonal_id = ? ORDER BY division_name",
            [(int) $zonalId]
        );
    }

    public function createZonalEvent($zonalId, $userId, $data, $targetDivisionId = null) {
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $eventId = $this->createEvent([
                'title'                => $data['title'],
                'event_type'           => $data['type'],
                'location'             => $data['location'],
                'description'          => $data['description'] ?? null,
                'max_attendance'       => $data['max_attendance'] ?? null,
                'start_datetime'       => $data['start'],
                'end_datetime'         => $data['end'],
                'organizer_zonal_id'   => (int) $zonalId,
                'target_scope'         => $targetDivisionId ? 'SelectedClubs' : 'AllInScope',
                'status'               => 'PendingApproval',
                'created_by'           => (int) $userId,
            ]);
            if ($targetDivisionId) {
                require_once __DIR__ . '/EventTargetModel.php';
                $targetModel = new EventTargetModel();
                $targetModel->createTarget($eventId, null, null, (int) $targetDivisionId, null);
            }
            $pdo->commit();
            return $eventId;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * One own-zone zonal event for the secretary (edit/delete guards read
     * the current status from this, never from posted data).
     *
     * @return object|false
     */
    public function getZonalEventForSecretary($zonalId, $eventId) {
        return $this->single(
            "SELECT e.*,
                    GROUP_CONCAT(DISTINCT d.division_name ORDER BY d.division_name SEPARATOR ', ') AS target_divisions
             FROM Event e
             LEFT JOIN EventTarget et ON et.event_id = e.event_id
             LEFT JOIN Division d ON d.division_id = et.target_division_id
             WHERE e.event_id = ? AND e.organizer_zonal_id = ?
             GROUP BY e.event_id
             LIMIT 1",
            [(int) $eventId, (int) $zonalId]
        );
    }

    /**
     * Secretary edits a PendingApproval, Approved or Rejected own-zone event.
     * Pending stays pending; Approved/Rejected go back to PendingApproval so
     * the coordinator decides again. Audience targets are replaced atomically.
     * Returns affected rows (0 = wrong zone/id/status).
     */
    public function updateZonalEvent($zonalId, $eventId, array $data, $targetDivisionId = null) {
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $stmt = $this->query(
                "UPDATE Event SET title = ?, event_type = ?, location = ?,
                        description = ?, max_attendance = ?,
                        start_datetime = ?, end_datetime = ?,
                        target_scope = ?, status = 'PendingApproval',
                        approved_by = NULL, rejection_remarks = NULL
                 WHERE event_id = ? AND organizer_zonal_id = ?
                   AND status IN ('PendingApproval', 'Approved', 'Rejected')",
                [
                    $data['title'], $data['type'], $data['location'],
                    $data['description'] ?? null, $data['max_attendance'] ?? null,
                    $data['start'], $data['end'],
                    $targetDivisionId ? 'SelectedClubs' : 'AllInScope',
                    (int) $eventId, (int) $zonalId,
                ]
            );
            $rows = $stmt->rowCount();
            if ($rows > 0) {
                $this->query("DELETE FROM EventTarget WHERE event_id = ?", [(int) $eventId]);
                if ($targetDivisionId) {
                    require_once __DIR__ . '/EventTargetModel.php';
                    $targetModel = new EventTargetModel();
                    $targetModel->createTarget((int) $eventId, null, null, (int) $targetDivisionId, null);
                }
            }
            $pdo->commit();
            return $rows;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Secretary deletes a Rejected own-zone event outright. The event's own
     * EventTarget rows go with it; recorded attendance blocks the delete so
     * nothing used downstream disappears silently. Audit rows survive
     * (AuditLog.target_id has no FK).
     *
     * @return array{deleted: bool, blockers: array}
     */
    public function deleteRejectedZonalEvent($zonalId, $eventId) {
        $target = $this->single(
            "SELECT event_id FROM Event
              WHERE event_id = ? AND organizer_zonal_id = ? AND status = 'Rejected'
              LIMIT 1",
            [(int) $eventId, (int) $zonalId]
        );
        if (!$target) {
            return ['deleted' => false, 'blockers' => []];
        }

        $attendance = (int) ($this->single(
            "SELECT COUNT(*) AS total FROM Attendance WHERE event_id = ?",
            [(int) $eventId]
        )->total ?? 0);
        if ($attendance > 0) {
            return ['deleted' => false, 'blockers' => [['table' => 'Attendance', 'count' => $attendance]]];
        }

        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            $this->query("DELETE FROM EventTarget WHERE event_id = ?", [(int) $eventId]);
            $this->query(
                "DELETE FROM Event
                  WHERE event_id = ? AND organizer_zonal_id = ? AND status = 'Rejected'",
                [(int) $eventId, (int) $zonalId]
            );
            $pdo->commit();
            return ['deleted' => true, 'blockers' => []];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Coordinator decision on a pending zonal event. Scoped. Returns rows.
     */
    public function decideZonalEvent($zonalId, $eventId, $userId, $decision, $remarks = '') {
        if ($decision === 'approve') {
            $stmt = $this->query(
                "UPDATE Event SET status = 'Approved', approved_by = ?, rejection_remarks = NULL
                 WHERE event_id = ? AND organizer_zonal_id = ? AND status = 'PendingApproval'",
                [(int) $userId, (int) $eventId, (int) $zonalId]
            );
        } else {
            $stmt = $this->query(
                "UPDATE Event SET status = 'Rejected', approved_by = ?, rejection_remarks = ?
                 WHERE event_id = ? AND organizer_zonal_id = ? AND status = 'PendingApproval'",
                [(int) $userId, $remarks, (int) $eventId, (int) $zonalId]
            );
        }
        return $stmt->rowCount();
    }
}
