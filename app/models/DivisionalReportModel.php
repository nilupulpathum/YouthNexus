<?php
require_once __DIR__ . "/../core/DivisionalFinancialReporting.php";
require_once __DIR__ . "/../core/DivisionalAssetReporting.php";
require_once __DIR__ . "/../core/DivisionalReportSnapshot.php";

class DivisionalReportModel extends Model {
    private const ROLE_TYPES = [
        'DivisionalCoordinator' => [
            'Event Approval Summary',
            'Club Health Summary',
        ],
        'DivisionalSecretary' => [
            'Event Status Summary',
            'Event Attendance Rate',
            'Club Health Summary',
        ],
        'DivisionalTreasurer' => [
            'Financial Summary',
            'fund allocation report',
            'Void Request Activity',
            'Asset Transfer Report',
            'Club Health Summary',
        ],
    ];

    public function getDivision(int $divisionId) {
        return $this->single('SELECT division_id, division_name FROM Division WHERE division_id = ? LIMIT 1', [$divisionId]);
    }

    public function getCatalog(string $role): array {
        $types = $this->allowedTypes($role);
        $rows = $this->resultSet(
            "SELECT report_type_id, category, type_name, description
             FROM ReportTypeCatalog WHERE type_name IN (" . $this->placeholders($types) . ")
             ORDER BY category, sort_order, type_name",
            $types
        );
        $catalog = [];
        foreach ($rows as $row) $catalog[$row->category][] = $row;
        return $catalog;
    }

    public function getReports(int $divisionId, string $role): array {
        $types = $this->allowedTypes($role);
        return $this->resultSet(
            "SELECT r.report_id, r.date_range_start, r.date_range_end, r.format, r.generated_at,
                    r.status, r.archived_at, rtc.category, rtc.type_name,
                    CONCAT_WS(' ', u.first_name, u.last_name) AS generated_by_name,
                    CONCAT_WS(' ', archived_user.first_name, archived_user.last_name) AS archived_by_name
             FROM Report r
             INNER JOIN ReportTypeCatalog rtc ON rtc.report_type_id = r.report_type_id
             LEFT JOIN User u ON u.user_id = r.generated_by
             LEFT JOIN User archived_user ON archived_user.user_id = r.archived_by
             WHERE r.scope_level = 'Divisional' AND r.scope_id = ? AND r.status IN ('Active','Archived')
               AND rtc.type_name IN (" . $this->placeholders($types) . ")
             ORDER BY r.generated_at DESC, r.report_id DESC",
            array_merge([$divisionId], $types)
        );
    }

    public function getSummary(array $reports): array {
        $month = date('Y-m');
        $financial = 0;
        $compliance = 0;
        $thisMonth = 0;
        foreach ($reports as $report) {
            if (($report->status ?? 'Active') !== 'Active') continue;
            if (substr((string) $report->generated_at, 0, 7) === $month) $thisMonth++;
            if ($report->category === 'Financial') $financial++;
            if (in_array($report->category, ['Club Health', 'Assets'], true) || str_contains($report->type_name, 'Audit')) $compliance++;
        }
        $activeTotal = count(array_filter($reports, static fn($report) => ($report->status ?? 'Active') === 'Active'));
        return ['total' => $activeTotal, 'month' => $thisMonth, 'financial' => $financial, 'compliance' => $compliance];
    }

    public function createReport(int $divisionId, int $userId, string $role, int $typeId, string $start, string $end, string $format): int {
        $types = $this->allowedTypes($role);
        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();
        try {
            // Serialize generation within a division, including the first report for a period.
            if (!$this->single('SELECT division_id FROM Division WHERE division_id = ? FOR UPDATE', [$divisionId])) {
                throw new InvalidArgumentException('Invalid division.');
            }
            $type = $this->single(
                "SELECT report_type_id, type_name FROM ReportTypeCatalog
                 WHERE report_type_id = ? AND type_name IN (" . $this->placeholders($types) . ")",
                array_merge([$typeId], $types)
            );
            if (!$type) throw new InvalidArgumentException('Select a valid divisional report type.');

            $snapshot = $this->buildReport($divisionId, (object) [
                'type_name' => $type->type_name,
                'date_range_start' => $start,
                'date_range_end' => $end,
            ]);
            $snapshotJson = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $latest = $this->single(
                "SELECT report_id, data_snapshot FROM Report
                 WHERE scope_level = 'Divisional' AND scope_id = ? AND report_type_id = ?
                   AND date_range_start = ? AND date_range_end = ? AND status = 'Active'
                 ORDER BY generated_at DESC, report_id DESC LIMIT 1 FOR UPDATE",
                [$divisionId, $typeId, $start, $end]
            );
            if ($latest && DivisionalReportSnapshot::same((string) $latest->data_snapshot, $snapshotJson)) {
                $pdo->commit();
                return (int) $latest->report_id;
            }
            $statement = $pdo->prepare(
                "INSERT INTO Report
                    (report_type_id, scope_level, scope_id, date_range_start, date_range_end,
                     format, data_snapshot, status, generated_by)
                 VALUES (?, 'Divisional', ?, ?, ?, ?, ?, 'Active', ?)"
            );
            $statement->execute([$typeId, $divisionId, $start, $end, $format, $snapshotJson, $userId]);
            $reportId = (int) $pdo->lastInsertId();
            $pdo->commit();
            return $reportId;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        }
    }

    public function getReport(int $divisionId, int $reportId, string $role) {
        $types = $this->allowedTypes($role);
        return $this->single(
            "SELECT r.*, rtc.category, rtc.type_name, rtc.description,
                    CONCAT_WS(' ', u.first_name, u.last_name) AS generated_by_name,
                    CONCAT_WS(' ', archived_user.first_name, archived_user.last_name) AS archived_by_name
             FROM Report r INNER JOIN ReportTypeCatalog rtc ON rtc.report_type_id = r.report_type_id
             LEFT JOIN User u ON u.user_id = r.generated_by
             LEFT JOIN User archived_user ON archived_user.user_id = r.archived_by
             WHERE r.report_id = ? AND r.scope_level = 'Divisional' AND r.scope_id = ?
               AND r.status IN ('Active','Archived')
               AND rtc.type_name IN (" . $this->placeholders($types) . ") LIMIT 1",
            array_merge([$reportId, $divisionId], $types)
        );
    }

    public function archiveReport(int $divisionId, int $reportId, int $userId, string $role): bool {
        $types = $this->allowedTypes($role);
        $stmt = $this->query(
            "UPDATE Report SET status = 'Archived', archived_at = NOW(), archived_by = ?
             WHERE report_id = ? AND scope_level = 'Divisional' AND scope_id = ? AND status = 'Active'
               AND report_type_id IN (
                   SELECT report_type_id FROM ReportTypeCatalog WHERE type_name IN (" . $this->placeholders($types) . ")
               )",
            array_merge([$userId, $reportId, $divisionId], $types)
        );
        return $stmt->rowCount() === 1;
    }

    public function restoreReport(int $divisionId, int $reportId, string $role): bool {
        $types = $this->allowedTypes($role);
        $stmt = $this->query(
            "UPDATE Report SET status = 'Active', archived_at = NULL, archived_by = NULL
             WHERE report_id = ? AND scope_level = 'Divisional' AND scope_id = ? AND status = 'Archived'
               AND report_type_id IN (
                   SELECT report_type_id FROM ReportTypeCatalog WHERE type_name IN (" . $this->placeholders($types) . ")
               )",
            array_merge([$reportId, $divisionId], $types)
        );
        return $stmt->rowCount() === 1;
    }

    public function buildReport(int $divisionId, object $report): array {
        $start = (string) $report->date_range_start;
        $end = (string) $report->date_range_end;
        return match ($report->type_name) {
            'Event Approval Summary' => $this->eventApprovals($divisionId, $start, $end),
            'Event Status Summary' => $this->events($divisionId, $start, $end),
            'Event Attendance Rate' => $this->attendance($divisionId, $start, $end),
            'Financial Summary' => $this->financial($divisionId, $start, $end),
            'fund allocation report' => $this->allocations($divisionId, $start, $end),
            'Void Request Activity' => $this->voids($divisionId, $start, $end),
            'Asset Transfer Report' => $this->assets($divisionId, $start, $end),
            'Club Health Summary' => $this->health($divisionId, $start, $end),
            default => ['kpis' => [], 'columns' => [], 'rows' => []],
        };
    }

    private function allowedTypes(string $role): array {
        $types = self::ROLE_TYPES[$role] ?? [];
        if (!$types) throw new InvalidArgumentException('This role cannot access divisional reports.');
        return $types;
    }

    private function placeholders(array $values): string {
        return implode(',', array_fill(0, count($values), '?'));
    }

    public function getReportData(int $divisionId, object $report): array {
        $snapshot = trim((string) ($report->data_snapshot ?? ''));
        if ($snapshot !== '') {
            try {
                $decoded = json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($decoded)
                    && isset($decoded['kpis'], $decoded['columns'], $decoded['rows'])
                    && is_array($decoded['kpis']) && is_array($decoded['columns']) && is_array($decoded['rows'])) {
                    return $decoded;
                }
            } catch (JsonException $exception) {
                // Older or damaged snapshots fall back to a scoped database rebuild.

            }
        }
        $data = $this->buildReport($divisionId, $report);
        $data['rebuilt'] = true;
        if (isset($data['basis'])) {
            $data['basis'] .= ' Rebuilt from current records because no usable saved snapshot was available.';
        }
        return $data;
    }

    private function registrations(int $divisionId, string $start, string $end): array {
        $rows = $this->resultSet(
            "SELECT application_id, club_name, category, no_of_members, status,
                    COALESCE(submitted_at, created_at) AS submitted_at, reviewed_at
             FROM ClubApplication
             WHERE proposed_division_id = ?
               AND DATE(COALESCE(submitted_at, created_at)) BETWEEN ? AND ?
             ORDER BY COALESCE(submitted_at, created_at) DESC, application_id DESC",
            [$divisionId, $start, $end]
        );
        $data = [];
        $pending = 0;
        $approved = 0;
        $rejected = 0;
        foreach ($rows as $row) {
            if ($row->status === 'Pending') $pending++;
            elseif ($row->status === 'Approved') $approved++;
            elseif ($row->status === 'Rejected') $rejected++;
            $data[] = [
                'application' => 'APP-' . str_pad((string) $row->application_id, 4, '0', STR_PAD_LEFT),
                'club' => $row->club_name,
                'category' => $row->category ?: '-',
                'members' => (int) $row->no_of_members,
                'submitted' => substr((string) $row->submitted_at, 0, 10),
                'reviewed' => $row->reviewed_at ? substr((string) $row->reviewed_at, 0, 10) : '-',
                'status' => $row->status,
            ];
        }
        return $this->pack([
            ['label' => 'Applications', 'value' => count($rows)],
            ['label' => 'Pending', 'value' => $pending],
            ['label' => 'Approved', 'value' => $approved],
            ['label' => 'Rejected', 'value' => $rejected],
        ], [
            'application' => 'Application', 'club' => 'Proposed club', 'category' => 'Category',
            'members' => 'Members', 'submitted' => 'Submitted', 'reviewed' => 'Reviewed', 'status' => 'Status',
        ], $data);
    }

    private function eventApprovals(int $divisionId, string $start, string $end): array {
        $rows = $this->resultSet(
            "SELECT e.event_id, e.title, e.event_type, e.start_datetime, e.status,
                    COALESCE(c.club_name, d.division_name) AS organiser,
                    CONCAT_WS(' ', creator.first_name, creator.last_name) AS created_by_name,
                    CONCAT_WS(' ', approver.first_name, approver.last_name) AS approved_by_name
             FROM Event e
             LEFT JOIN Club c ON c.club_id = e.organizer_club_id
             LEFT JOIN Division d ON d.division_id = e.organizer_division_id
             LEFT JOIN User creator ON creator.user_id = e.created_by
             LEFT JOIN User approver ON approver.user_id = e.approved_by
             WHERE (e.organizer_division_id = ? OR c.division_id = ?)
               AND e.status IN ('PendingApproval','Approved','Rejected')
               AND DATE(e.created_at) BETWEEN ? AND ?
             ORDER BY e.created_at DESC, e.event_id DESC",
            [$divisionId, $divisionId, $start, $end]
        );
        $data = [];
        $pending = 0;
        $approved = 0;
        $rejected = 0;
        foreach ($rows as $row) {
            if ($row->status === 'PendingApproval') $pending++;
            elseif ($row->status === 'Approved') $approved++;
            elseif ($row->status === 'Rejected') $rejected++;
            $data[] = [
                'event' => 'EVT-' . str_pad((string) $row->event_id, 4, '0', STR_PAD_LEFT),
                'title' => $row->title,
                'type' => $row->event_type ?: '-',
                'organiser' => $row->organiser ?: 'Division',
                'event_date' => substr((string) $row->start_datetime, 0, 10),
                'created_by' => trim((string) $row->created_by_name) ?: '-',
                'decided_by' => trim((string) $row->approved_by_name) ?: '-',
                'status' => $row->status,
            ];
        }
        return $this->pack([
            ['label' => 'Approval requests', 'value' => count($rows)],
            ['label' => 'Pending', 'value' => $pending],
            ['label' => 'Approved', 'value' => $approved],
            ['label' => 'Rejected', 'value' => $rejected],
        ], [
            'event' => 'Event', 'title' => 'Title', 'type' => 'Type', 'organiser' => 'Organiser',
            'event_date' => 'Event date', 'created_by' => 'Created by', 'decided_by' => 'Decided by', 'status' => 'Status',
        ], $data);
    }

    private function clubActivityAggregate(int $divisionId, string $start, string $end): array {
        $rows = $this->resultSet(
            "SELECT c.club_id, c.club_name, c.status AS club_status, c.no_of_members,
                    COUNT(DISTINCT e.event_id) AS event_count,
                    COUNT(DISTINCT CASE WHEN e.status = 'Completed' THEN e.event_id END) AS completed_events,
                    COUNT(DISTINCT a.attendance_id) AS attendance_recorded,
                    COUNT(DISTINCT CASE WHEN a.status = 'Present' THEN a.attendance_id END) AS attendance_present,
                    hs.overall_score, hs.health_status, hs.score_month
             FROM Club c
             LEFT JOIN Event e ON e.organizer_club_id = c.club_id
                 AND DATE(e.start_datetime) BETWEEN ? AND ?
             LEFT JOIN Attendance a ON a.event_id = e.event_id
             LEFT JOIN ClubHealthSnapshot hs ON hs.snapshot_id = (
                 SELECT hs2.snapshot_id
                 FROM ClubHealthSnapshot hs2
                 WHERE hs2.club_id = c.club_id
                   AND hs2.score_month BETWEEN DATE_FORMAT(?, '%Y-%m-01') AND DATE_FORMAT(?, '%Y-%m-01')
                 ORDER BY hs2.score_month DESC, hs2.snapshot_id DESC
                 LIMIT 1
             )
             WHERE c.division_id = ?
             GROUP BY c.club_id, c.club_name, c.status, c.no_of_members,
                      hs.overall_score, hs.health_status, hs.score_month
             ORDER BY c.club_name",
            [$start, $end, $start, $end, $divisionId]
        );

        $data = [];
        $members = 0;
        $events = 0;
        $present = 0;
        $recorded = 0;
        foreach ($rows as $row) {
            $clubRecorded = (int) $row->attendance_recorded;
            $clubPresent = (int) $row->attendance_present;
            $attendanceRate = $clubRecorded > 0 ? round($clubPresent * 100 / $clubRecorded, 1) : 0;
            $members += (int) $row->no_of_members;
            $events += (int) $row->event_count;
            $present += $clubPresent;
            $recorded += $clubRecorded;
            $data[] = [
                'club' => $row->club_name,
                'club_status' => $row->club_status,
                'members' => (int) $row->no_of_members,
                'events' => (int) $row->event_count,
                'completed' => (int) $row->completed_events,
                'attendance' => $clubRecorded,
                'present' => $clubPresent,
                'attendance_rate' => $attendanceRate . '%',
                'health_score' => $row->overall_score !== null ? round((float) $row->overall_score, 1) : '-',
                'health_status' => $row->health_status ?: 'Not assessed',
            ];
        }

        $overallAttendanceRate = $recorded > 0 ? round($present * 100 / $recorded, 1) : 0;
        return $this->pack([
            ['label' => 'Clubs included', 'value' => count($rows)],
            ['label' => 'Registered members', 'value' => $members],
            ['label' => 'Events in period', 'value' => $events],
            ['label' => 'Attendance rate', 'value' => $overallAttendanceRate . '%'],
        ], [
            'club' => 'Club',
            'club_status' => 'Club status',
            'members' => 'Members',
            'events' => 'Events',
            'completed' => 'Completed',
            'attendance' => 'Attendance records',
            'present' => 'Present',
            'attendance_rate' => 'Attendance rate',
            'health_score' => 'Health score',
            'health_status' => 'Health status',
        ], $data);
    }

    private function events(int $divisionId, string $start, string $end): array {
        $rows = $this->resultSet(
            "SELECT e.event_id, e.title, e.event_type, e.start_datetime, e.end_datetime,
                    e.location, e.max_attendance, e.status, COALESCE(c.club_name, d.division_name) AS organiser
             FROM Event e
             LEFT JOIN Club c ON c.club_id = e.organizer_club_id
             LEFT JOIN Division d ON d.division_id = e.organizer_division_id
             WHERE (e.organizer_division_id = ? OR c.division_id = ?)
               AND DATE(e.start_datetime) BETWEEN ? AND ?
             ORDER BY e.start_datetime DESC, e.event_id DESC",
            [$divisionId, $divisionId, $start, $end]
        );
        $data = [];
        $approved = 0;
        $completed = 0;
        $pending = 0;
        foreach ($rows as $row) {
            if ($row->status === 'Approved') $approved++;
            elseif ($row->status === 'Completed') $completed++;
            elseif ($row->status === 'PendingApproval') $pending++;
            $data[] = [
                'event' => 'EVT-' . str_pad((string) $row->event_id, 4, '0', STR_PAD_LEFT),
                'title' => $row->title,
                'type' => $row->event_type ?: '-',
                'organiser' => $row->organiser ?: 'Division',
                'date' => substr((string) $row->start_datetime, 0, 10),
                'location' => $row->location ?: '-',
                'capacity' => $row->max_attendance ?: '-',
                'status' => $row->status,
            ];
        }
        return $this->pack([
            ['label' => 'Events', 'value' => count($rows)],
            ['label' => 'Approved', 'value' => $approved],
            ['label' => 'Completed', 'value' => $completed],
            ['label' => 'Pending approval', 'value' => $pending],
        ], [
            'event' => 'Event', 'title' => 'Title', 'type' => 'Type', 'organiser' => 'Organiser',
            'date' => 'Date', 'location' => 'Location', 'capacity' => 'Capacity', 'status' => 'Status',
        ], $data);
    }

    private function attendance(int $divisionId, string $start, string $end): array {
        $rows = $this->resultSet(
            "SELECT e.event_id, e.title, e.start_datetime, e.max_attendance,
                    COALESCE(c.club_name, d.division_name) AS organiser,
                    COUNT(a.attendance_id) AS recorded,
                    COALESCE(SUM(a.status = 'Present'), 0) AS present,
                    COALESCE(SUM(a.status = 'Absent'), 0) AS absent
             FROM Event e
             LEFT JOIN Club c ON c.club_id = e.organizer_club_id
             LEFT JOIN Division d ON d.division_id = e.organizer_division_id
             LEFT JOIN Attendance a ON a.event_id = e.event_id
             WHERE (e.organizer_division_id = ? OR c.division_id = ?)
               AND DATE(e.start_datetime) BETWEEN ? AND ?
             GROUP BY e.event_id, e.title, e.start_datetime, e.max_attendance, c.club_name, d.division_name
             ORDER BY e.start_datetime DESC, e.event_id DESC",
            [$divisionId, $divisionId, $start, $end]
        );
        $data = [];
        $totalPresent = 0;
        $totalRecorded = 0;
        foreach ($rows as $row) {
            $recorded = (int) $row->recorded;
            $present = (int) $row->present;
            $rate = $recorded > 0 ? round($present * 100 / $recorded, 1) : 0;
            $totalPresent += $present;
            $totalRecorded += $recorded;
            $data[] = [
                'event' => 'EVT-' . str_pad((string) $row->event_id, 4, '0', STR_PAD_LEFT),
                'title' => $row->title,
                'organiser' => $row->organiser ?: 'Division',
                'date' => substr((string) $row->start_datetime, 0, 10),
                'capacity' => $row->max_attendance ?: '-',
                'recorded' => $recorded,
                'present' => $present,
                'absent' => (int) $row->absent,
                'rate' => $rate . '%',
            ];
        }
        return $this->pack([
            ['label' => 'Events', 'value' => count($rows)],
            ['label' => 'Attendance records', 'value' => $totalRecorded],
            ['label' => 'Present', 'value' => $totalPresent],
            ['label' => 'Overall attendance', 'value' => $totalRecorded ? round($totalPresent * 100 / $totalRecorded, 1) . '%' : '0%'],
        ], [
            'event' => 'Event', 'title' => 'Title', 'organiser' => 'Organiser', 'date' => 'Date',
            'capacity' => 'Capacity', 'recorded' => 'Recorded', 'present' => 'Present', 'absent' => 'Absent', 'rate' => 'Attendance rate',
        ], $data);
    }

    private function financial(int $divisionId, string $start, string $end): array {
        return DivisionalFinancialReporting::financial($this->resultSet(
            DivisionalFinancialReporting::ledgerSql(), [$divisionId, $start, $end]
        ));
    }

    private function allocations(int $divisionId, string $start, string $end): array {
        return DivisionalFinancialReporting::allocations($this->resultSet(
            DivisionalFinancialReporting::allocationSql(), [$divisionId, $divisionId, $start, $end]
        ));
    }

    private function voids(int $divisionId, string $start, string $end): array {
        $rows = $this->resultSet(
            "SELECT vr.void_request_id, c.club_name, le.description, le.amount, vr.scope_direction,
                    vr.reason, vr.status, vr.requested_at, vr.decided_at
             FROM VoidRequest vr INNER JOIN LedgerEntry le ON le.entry_id = vr.entry_id
             INNER JOIN Ledger l ON l.ledger_id = le.ledger_id
             LEFT JOIN Club c ON l.owner_type = 'Club' AND c.club_id = l.owner_id
             WHERE ((l.owner_type = 'Division' AND l.owner_id = ? AND vr.scope_direction = 'DivisionToZonal')
                OR (l.owner_type = 'Club' AND c.division_id = ? AND vr.scope_direction = 'ClubToDivision'))
               AND DATE(vr.requested_at) BETWEEN ? AND ? ORDER BY vr.requested_at DESC",
            [$divisionId, $divisionId, $start, $end]
        );
        $data = [];
        $approved = 0;
        $pending = 0;
        $rejected = 0;
        foreach ($rows as $row) {
            if ($row->status === 'Approved') $approved++;
            elseif ($row->status === 'Pending') $pending++;
            else $rejected++;
            $data[] = ['request' => 'VR-' . str_pad((string) $row->void_request_id, 4, '0', STR_PAD_LEFT), 'club' => $row->club_name ?: 'Division ledger', 'description' => $row->description, 'amount' => $this->money($row->amount), 'direction' => $row->scope_direction === 'ClubToDivision' ? 'Club to division' : 'Division to zonal', 'requested' => substr($row->requested_at, 0, 10), 'status' => $row->status];
        }
        return $this->pack([
            ['label' => 'Void requests', 'value' => count($rows)], ['label' => 'Approved', 'value' => $approved],
            ['label' => 'Pending', 'value' => $pending], ['label' => 'Rejected', 'value' => $rejected],
        ], ['request' => 'Request', 'club' => 'Source', 'description' => 'Ledger entry', 'amount' => 'Amount', 'direction' => 'Direction', 'requested' => 'Requested', 'status' => 'Status'], $data);
    }

    private function audits(int $divisionId, string $start, string $end): array {
        $rows = $this->resultSet(
            "SELECT a.audit_id, c.club_name, a.audit_type, a.period_start, a.period_end, a.audit_status,
                    a.math_check_status, COUNT(rf.red_flag_id) AS findings,
                    SUM(rf.status IN ('Open','ClarificationRequested','Unresolved')) AS open_findings
             FROM Audit a INNER JOIN Club c ON a.scope_level = 'Club' AND a.scope_id = c.club_id
             LEFT JOIN RedFlag rf ON rf.audit_id = a.audit_id
             WHERE c.division_id = ? AND COALESCE(a.period_end, DATE(a.initiated_at)) BETWEEN ? AND ?
             GROUP BY a.audit_id, c.club_name ORDER BY COALESCE(a.period_end, DATE(a.initiated_at)) DESC",
            [$divisionId, $start, $end]
        );
        // New two-officer audits are separate from nationally mutable legacy Audit records.
        if ($this->single("SELECT 1 AS present FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='clubaudit'")) {
            $rows = array_merge($rows, $this->resultSet(
                "SELECT a.audit_id, c.club_name, 'Receipt review' AS audit_type, a.period_start, a.period_end,
                        a.status AS audit_status, 'Book totals' AS math_check_status,
                        (SELECT COUNT(*) FROM clubauditentryreview e WHERE e.audit_id=a.audit_id AND e.revision=a.revision AND e.entry_status='Approved' AND e.review_status IN ('Mismatch','MissingReceipt')) AS findings,
                        (SELECT COUNT(*) FROM clubauditentryreview e WHERE e.audit_id=a.audit_id AND e.revision=a.revision AND e.entry_status='Approved' AND e.review_status IN ('Mismatch','MissingReceipt') AND a.status<>'Completed') AS open_findings, 1 AS receipt_audit
                 FROM clubaudit a JOIN Club c ON c.club_id=a.club_id AND c.division_id=a.division_id
                 WHERE c.division_id=? AND a.period_end BETWEEN ? AND ? ORDER BY a.period_end DESC, a.audit_id DESC", [$divisionId, $start, $end]));
        }
        usort($rows, static fn($a,$b)=>strcmp((string)$b->period_end,(string)$a->period_end));
        $data = [];
        $completed = 0;
        $open = 0;
        $findings = 0;
        foreach ($rows as $row) {
            if ($row->audit_status === 'Completed') $completed++;
            $open += (int) $row->open_findings;
            $findings += (int) $row->findings;
            $data[] = ['audit' => (!empty($row->receipt_audit) ? 'CA-' : 'AUD-') . str_pad((string) $row->audit_id, 4, '0', STR_PAD_LEFT), 'club' => $row->club_name, 'cycle' => $row->audit_type, 'period' => ($row->period_start ?: '-') . ' to ' . ($row->period_end ?: '-'), 'math' => $row->math_check_status, 'findings' => $row->findings, 'open' => $row->open_findings, 'status' => $row->audit_status];
        }
        return $this->pack([
            ['label' => 'Audits in period', 'value' => count($rows)], ['label' => 'Completed', 'value' => $completed],
            ['label' => 'Total findings', 'value' => $findings], ['label' => 'Open findings', 'value' => $open],
        ], ['audit' => 'Audit', 'club' => 'Club', 'cycle' => 'Cycle', 'period' => 'Period', 'math' => 'Math check', 'findings' => 'Findings', 'open' => 'Open', 'status' => 'Status'], $data);
    }

    private function assets(int $divisionId, string $start, string $end): array {
        // Single statement gives one consistent read of both append-only histories.
        // UNION ALL avoids multiplying receipt quantities by cancellation events.
        $rows = $this->resultSet(
            "SELECT t.transfer_id, t.to_owner_id, c.club_name, item.item_name, item.category, item.unit,
                    t.quantity, t.transfer_date, t.status, t.notes,
                    EXISTS(SELECT 1 FROM AuditLog a WHERE a.target_entity='AssetTransfer' AND a.target_id=t.transfer_id AND a.action_type='ClubAssetTransferred') AS direct_posting,
                    e.history_kind, e.event_id, e.event_type, e.event_quantity, e.previous_received,
                    e.related_event_id, e.reason_code, e.action, e.actor_user_id, e.receipt_version
             FROM AssetTransfer t INNER JOIN Club c ON c.club_id = t.to_owner_id AND c.division_id = ?
             INNER JOIN AssetCatalogItem item ON item.catalog_item_id = t.catalog_item_id
             LEFT JOIN (
                SELECT transfer_id, 'Receipt' AS history_kind, event_id, event_type,
                       quantity AS event_quantity, previous_received, related_event_id, reason_code,
                       NULL AS action, actor_user_id, NULL AS receipt_version
                FROM clubassetreceiptevent
                UNION ALL
                SELECT transfer_id, 'Cancellation', event_id, NULL, NULL, NULL, related_event_id,
                       NULL, action, actor_user_id, receipt_version
                FROM clubassetcancellationevent
             ) e ON e.transfer_id = t.transfer_id
             WHERE t.from_owner_level = 'Divisional' AND t.from_owner_id = ? AND t.to_owner_level = 'Club'
               AND t.transfer_date BETWEEN ? AND ?
             ORDER BY t.transfer_date DESC, t.transfer_id DESC, e.history_kind, e.event_id",
            [$divisionId, $divisionId, $start, $end]
        );
        return DivisionalAssetReporting::fromJoinedRows($rows);
    }

    private function health(int $divisionId, string $start, string $end): array {
        $rows = $this->resultSet(
            "SELECT c.club_name, s.score_month, s.event_score, s.finance_score, s.attendance_score,
                    s.overall_score, s.health_status, s.calculated_at
             FROM ClubHealthSnapshot s INNER JOIN Club c ON c.club_id = s.club_id
             WHERE c.division_id = ? AND s.score_month BETWEEN DATE_FORMAT(?, '%Y-%m-01') AND DATE_FORMAT(?, '%Y-%m-01')
               AND s.snapshot_id = (SELECT s2.snapshot_id FROM ClubHealthSnapshot s2 WHERE s2.club_id = s.club_id
                    AND s2.score_month BETWEEN DATE_FORMAT(?, '%Y-%m-01') AND DATE_FORMAT(?, '%Y-%m-01')
                    ORDER BY s2.score_month DESC LIMIT 1)
             ORDER BY s.overall_score DESC, c.club_name",
            [$divisionId, $start, $end, $start, $end]
        );
        $data = [];
        $green = 0;
        $yellow = 0;
        $red = 0;
        $sum = 0.0;
        foreach ($rows as $row) {
            $green += $row->health_status === 'Green' ? 1 : 0;
            $yellow += $row->health_status === 'Yellow' ? 1 : 0;
            $red += $row->health_status === 'Red' ? 1 : 0;
            $sum += (float) $row->overall_score;
            $data[] = ['club' => $row->club_name, 'month' => $row->score_month, 'events' => $row->event_score, 'finance' => $row->finance_score, 'attendance' => $row->attendance_score, 'overall' => $row->overall_score, 'status' => $row->health_status];
        }
        return $this->pack([
            ['label' => 'Clubs assessed', 'value' => count($rows)], ['label' => 'Average score', 'value' => count($rows) ? round($sum / count($rows), 1) : 0],
            ['label' => 'Healthy clubs', 'value' => $green], ['label' => 'Clubs requiring attention', 'value' => $yellow + $red],
        ], ['club' => 'Club', 'month' => 'Score month', 'events' => 'Event score', 'finance' => 'Finance score', 'attendance' => 'Attendance score', 'overall' => 'Overall score', 'status' => 'Status'], $data);
    }

    private function pack(array $kpis, array $columns, array $rows): array {
        return ['kpis' => $kpis, 'columns' => $columns, 'rows' => $rows];
    }

    private function money($amount): string {
        return 'LKR ' . number_format((float) $amount, 2);
    }
}
