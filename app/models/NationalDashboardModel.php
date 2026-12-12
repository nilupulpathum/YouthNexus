<?php

class NationalDashboardModel extends Model {

    private $unavailableTables = [];

    /**
     * Run an aggregate query against a table that only exists after the
     * feature migrations have been applied. Missing or unusable tables are
     * reported to the view instead of throwing an uncaught PDOException.
     */
    private function optionalTableScalar($table, $sql, $fallback = 0) {
        try {
            $row = $this->single(
                "SELECT COUNT(*) AS total
                 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table",
                ['table' => $table]
            );
            $exists = $row && (int)$row->total > 0;
        } catch (PDOException $e) {
            $exists = false;
        }

        if (!$exists) {
            $this->unavailableTables[$table] = $table;
            return $fallback;
        }

        try {
            $row = $this->single($sql);
            return $row ? ($row->total ?? $fallback) : $fallback;
        } catch (PDOException $e) {
            $this->unavailableTables[$table] = $table;
            return $fallback;
        }
    }

    public function getUnavailableTables() {
        return array_values($this->unavailableTables);
    }

    public function getTotalYouth() {
        return (int)$this->single(
            "SELECT COUNT(*) as total FROM User WHERE club_id IS NOT NULL AND status = 'Active'"
        )->total;
    }

    public function getTotalClubs() {
        return (int)$this->single(
            "SELECT COUNT(*) as total FROM Club WHERE status = 'Active'"
        )->total;
    }

    public function getTotalVolunteerHours() {
        return (int)$this->optionalTableScalar(
            'VolunteerHistory',
            "SELECT COALESCE(SUM(hours),0) as total FROM VolunteerHistory WHERE status = 'Verified' AND YEAR(date) = YEAR(CURDATE())"
        );
    }

    public function getTotalFunds() {
        return (float)$this->optionalTableScalar(
            'Ledger',
            "SELECT COALESCE(SUM(current_balance),0) as total FROM Ledger WHERE status = 'Active'"
        );
    }

    public function getHealthDistribution() {
        $rows = $this->resultSet(
            "SELECT health_status, COUNT(*) as c FROM Club WHERE status = 'Active' GROUP BY health_status"
        );
        $health = ['Green' => 0, 'Yellow' => 0, 'Red' => 0];
        foreach ($rows as $r) {
            $health[$r->health_status] = (int)$r->c;
        }
        return $health;
    }

    public function getPendingApplications() {
        return (int)$this->single(
            "SELECT COUNT(*) as total FROM ClubApplication WHERE status = 'Pending'"
        )->total;
    }

    public function getOverdueAudits() {
        return (int)$this->optionalTableScalar(
            'Audit',
            "SELECT COUNT(*) as total FROM Audit WHERE audit_status = 'Overdue'"
        );
    }

    // Count all flags that are still outstanding: writers use 'Open' and
    // 'ClarificationRequested', while old 'Unresolved' rows must not disappear.
    public function getUnresolvedFlags() {
        return (int)$this->optionalTableScalar(
            'RedFlag',
            "SELECT COUNT(*) as total FROM RedFlag WHERE status <> 'Resolved'"
        );
    }

    public function getMissingReports() {
        return (int)$this->optionalTableScalar(
            'Report',
            "SELECT COUNT(*) as total FROM Report WHERE status = 'Missing'"
        );
    }

    public function getRecentActivity() {
        $sql = "SELECT al.*, u.first_name, u.last_name, u.role
                FROM AuditLog al
                JOIN User u ON al.actor_user_id = u.user_id
                ORDER BY al.timestamp DESC
                LIMIT 5";
        return $this->resultSet($sql);
    }
}
