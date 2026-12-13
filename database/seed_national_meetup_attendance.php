<?php
/**
 * Seed attendance for the national "National Meetup" event.
 *
 * Creates a realistic spread across zones, divisions and clubs so the
 * attendance module's cascading filters can be tested end to end.
 *
 * Non-destructive: existing events, divisions, clubs and users are reused;
 * only missing demo rows are inserted. Safe to run more than once.
 *
 * Usage:
 *   /Applications/XAMPP/xamppfiles/bin/php database/seed_national_meetup_attendance.php
 */

require_once __DIR__ . '/../app/core/config.php';

$dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
$pdo = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
    PDO::ATTR_EMULATE_PREPARES   => false,
]);

$pdo->exec("SET FOREIGN_KEY_CHECKS = 1");

/** Fetch a scalar with bound params. */
function scalar(PDO $pdo, string $sql, array $params = []) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}

/** Fetch one row as an associative array. */
function row(PDO $pdo, string $sql, array $params = []): ?array {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

$pdo->beginTransaction();

try {
    echo "Connected to " . DB_NAME . ".\n";

    // ------------------------------------------------------------------
    // 1. Admin recorder
    // ------------------------------------------------------------------
    $adminId = scalar($pdo, "SELECT user_id FROM User WHERE role = 'NYSCAdministrator' ORDER BY user_id LIMIT 1");
    if (!$adminId) {
        throw new RuntimeException('No NYSCAdministrator user found to act as recorder.');
    }

    // ------------------------------------------------------------------
    // 2. Ensure the national event exists and looks like a national meetup
    // ------------------------------------------------------------------
    $event = row($pdo, "SELECT * FROM Event WHERE title = 'National Meetup' LIMIT 1");

    if (!$event) {
        $stmt = $pdo->prepare(
            "INSERT INTO Event
                (title, description, event_type, start_datetime, end_datetime, location,
                 organizer_club_id, organizer_division_id, organizer_zonal_id,
                 target_scope, status, max_attendance, created_by, approved_by)
             VALUES
                ('National Meetup',
                 'National youth meetup bringing together club delegates from every zone and division.',
                 'National Conference', '2026-12-01 09:00:00', '2026-12-01 17:00:00',
                 'BMICH, Colombo — Main Hall', NULL, NULL, NULL,
                 'AllInScope', 'Approved', 500, ?, ?)"
        );
        $stmt->execute([$adminId, $adminId]);
        $eventId = (int) $pdo->lastInsertId();
        echo "Created event 'National Meetup' (id {$eventId}).\n";
    } else {
        $eventId = (int) $event['event_id'];
        // Keep the existing ID/status but make the national scope explicit.
        $stmt = $pdo->prepare(
            "UPDATE Event
                SET description = COALESCE(description, 'National youth meetup bringing together club delegates from every zone and division.'),
                    location = CASE WHEN location IS NULL OR location = '' OR location = 'Gampaha'
                                    THEN 'BMICH, Colombo — Main Hall' ELSE location END,
                    start_datetime = '2026-12-01 09:00:00',
                    end_datetime   = '2026-12-01 17:00:00',
                    max_attendance = 500,
                    organizer_club_id = NULL,
                    organizer_division_id = NULL,
                    organizer_zonal_id = NULL,
                    target_scope = 'AllInScope',
                    status = 'Approved'
              WHERE event_id = ?"
        );
        $stmt->execute([$eventId]);
        echo "Reusing event 'National Meetup' (id {$eventId}).\n";
    }

    // ------------------------------------------------------------------
    // 3. Ensure divisions exist across several zones
    // ------------------------------------------------------------------
    $zoneMap = [];
    foreach ($pdo->query("SELECT zonal_id, zonal_name FROM Zone") as $z) {
        $zoneMap[$z->zonal_name] = (int) $z->zonal_id;
    }

    $divisionPlan = [
        ['Colombo North Division', 'Colombo Zone'],
        ['Colombo South Division', 'Colombo Zone'],
        ['Kandy Urban Division',    'Kandy Zone'],
        ['Galle Coastal Division',  'Galle Zone'],
    ];

    $insDivision = $pdo->prepare(
        "INSERT INTO Division (division_name, zonal_id) VALUES (?, ?)"
    );

    foreach ($divisionPlan as [$name, $zoneName]) {
        if (empty($zoneMap[$zoneName])) {
            echo "  ! Zone '{$zoneName}' missing; skipped division '{$name}'.\n";
            continue;
        }
        $zoneId = $zoneMap[$zoneName];
        $id = scalar($pdo,
            "SELECT division_id FROM Division WHERE division_name = ? AND zonal_id = ?",
            [$name, $zoneId]
        );
        if (!$id) {
            $insDivision->execute([$name, $zoneId]);
            $id = (int) $pdo->lastInsertId();
            echo "  + Division '{$name}' (zone {$zoneId}).\n";
        }
    }

    // Divisions that will receive clubs. Existing ones are reused.
    $clubPlan = [
        ['Colombo Division',        'Western Zone', 'Colombo'],
        ['Gampaha Division',        'Western Zone', 'Gampaha'],
        ['Kandy Division',          'Central Zone', 'Kandy'],
        ['Galle Division',          'Southern Zone', 'Galle'],
        ['Colombo North Division',  'Colombo Zone', 'ColomboNorth'],
        ['Colombo South Division',  'Colombo Zone', 'ColomboSouth'],
        ['Kandy Urban Division',    'Kandy Zone',   'KandyUrban'],
        ['Galle Coastal Division',  'Galle Zone',   'GalleCoastal'],
    ];

    $clubSuffixes = [
        ['Youth Club',           'Community Club'],
        ['Skills Club',          'Innovation Club'],
        ['Heritage Club',        'Achievers Club'],
        ['Coastal Club',         'Eco Volunteers Club'],
        ['Youth Forum',          'Tech Club'],
        ['Youth Alliance',       'Sports Club'],
        ['Urban Youth Club',     'Leadership Club'],
        ['Marine Youth Club',    'Volunteer Club'],
    ];

    $memberNames = [
        ['Anjali', 'Silva'],
        ['Dinuka', 'Perera'],
        ['Hiruni', 'Fernando'],
        ['Kasun', 'Jayawardena'],
    ];

    $passwordHash = password_hash('Meetup@2026', PASSWORD_DEFAULT);

    $insClub = $pdo->prepare(
        "INSERT INTO Club
            (club_name, description, division_id, registration_date, status, no_of_members, club_code)
         VALUES (?, 'Demo club for National Meetup attendance testing', ?, CURDATE(), 'Active', 4, ?)"
    );
    $insUser = $pdo->prepare(
        "INSERT INTO User
            (username, email, password_hash, first_name, last_name, role,
             club_id, division_id, zonal_id, status, membership_status, membership_date)
         VALUES (?, ?, ?, ?, ?, 'ClubMember', ?, ?, ?, 'Active', 'Active', CURDATE())"
    );
    $insAtt = $pdo->prepare(
        "INSERT INTO Attendance
            (event_id, user_id, status, check_in_time, check_out_time, remark, location, recorded_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
    );

    $newClubs = 0;
    $newUsers = 0;
    $newAttendance = 0;
    $attIndex = 0;

    foreach ($clubPlan as $ci => [$divisionName, $zoneName, $short]) {
        if (empty($zoneMap[$zoneName])) {
            echo "  ! Zone '{$zoneName}' missing; skipped '{$divisionName}'.\n";
            continue;
        }
        $divisionId = scalar($pdo,
            "SELECT division_id FROM Division WHERE division_name = ? AND zonal_id = ?",
            [$divisionName, $zoneMap[$zoneName]]
        );
        if (!$divisionId) {
            echo "  ! Division '{$divisionName}' missing; skipped.\n";
            continue;
        }
        $zonalId = (int) $zoneMap[$zoneName];

        foreach ($clubSuffixes[$ci] as $suffixIdx => $suffix) {
            $clubName = $short . ' ' . $suffix;
            $clubCode = 'NM-' . strtoupper($short) . '-' . ($suffixIdx + 1);

            $clubId = scalar($pdo,
                "SELECT club_id FROM Club WHERE club_name = ? AND division_id = ?",
                [$clubName, $divisionId]
            );
            if (!$clubId) {
                $insClub->execute([$clubName, $divisionId, $clubCode]);
                $clubId = (int) $pdo->lastInsertId();
                $newClubs++;
            }

            foreach ($memberNames as $mi => [$fn, $ln]) {
                $username = 'nm_' . strtolower($short) . '_' . ($suffixIdx + 1) . '_' . ($mi + 1);
                $email    = $username . '@example.lk';

                $userId = scalar($pdo, "SELECT user_id FROM User WHERE email = ?", [$email]);
                if (!$userId) {
                    $insUser->execute([
                        $username, $email, $passwordHash, $fn, $ln,
                        $clubId, $divisionId, $zonalId,
                    ]);
                    $userId = (int) $pdo->lastInsertId();
                    $newUsers++;
                }

                $exists = scalar($pdo,
                    "SELECT attendance_id FROM Attendance WHERE event_id = ? AND user_id = ?",
                    [$eventId, $userId]
                );
                if ($exists) {
                    continue;
                }

                // Deterministic mix so each club/division/zone has a different rate.
                $attIndex++;
                $isAbsent = ($attIndex % 4 === 0) || ($attIndex % 7 === 0);
                $status   = $isAbsent ? 'Absent' : 'Present';
                $minutes  = 5 * ($attIndex % 10);
                $checkIn  = $isAbsent ? null : sprintf('2026-12-01 09:%02d:00', $minutes);
                $checkOut = $isAbsent ? null : '2026-12-01 16:30:00';
                $remark   = $isAbsent ? 'Unable to attend the national meetup' : 'Checked in at registration desk';
                $location = $isAbsent ? null : 'National Meetup — BMICH Colombo';

                $insAtt->execute([
                    $eventId, $userId, $status, $checkIn, $checkOut, $remark, $location, $adminId,
                ]);
                $newAttendance++;
            }
        }
    }

    $pdo->commit();

    echo "\nSeeded: {$newClubs} clubs, {$newUsers} members, {$newAttendance} attendance rows.\n";

    // ------------------------------------------------------------------
    // 4. Verification summary — what the filters should show
    // ------------------------------------------------------------------
    echo "\n=== NATIONAL MEETUP ATTENDANCE SUMMARY ===\n";
    $summary = $pdo->prepare(
        "SELECT
             z.zonal_id, z.zonal_name,
             COUNT(a.attendance_id) AS records,
             SUM(a.status = 'Present') AS present,
             SUM(a.status = 'Absent')  AS absent,
             COUNT(DISTINCT d.division_id) AS divisions,
             COUNT(DISTINCT c.club_id)     AS clubs
         FROM Attendance a
         JOIN User u      ON u.user_id = a.user_id
         JOIN Club c      ON c.club_id = u.club_id
         JOIN Division d  ON d.division_id = c.division_id
         JOIN Zone z      ON z.zonal_id = d.zonal_id
         WHERE a.event_id = ?
         GROUP BY z.zonal_id, z.zonal_name
         ORDER BY z.zonal_id"
    );
    $summary->execute([$eventId]);
    foreach ($summary->fetchAll(PDO::FETCH_OBJ) as $r) {
        printf(
            "Zone %2d %-22s | divisions %d | clubs %d | records %2d | present %2d | absent %2d\n",
            $r->zonal_id, $r->zonal_name, $r->divisions, $r->clubs,
            $r->records, $r->present, $r->absent
        );
    }

    $total = scalar($pdo, "SELECT COUNT(*) FROM Attendance WHERE event_id = ?", [$eventId]);
    echo "\nTotal attendance rows for event {$eventId}: {$total}\n";
    echo "Done.\n";

} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Seeding failed: " . $e->getMessage() . "\n");
    exit(1);
}
