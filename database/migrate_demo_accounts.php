<?php
/**
 * Demo accounts seed — inserts every login listed in YN/docs/DEMO_ACCOUNTS.md
 * with the shared demo password, so a fresh DB is one click away from working
 * logins (see public/_demo_logins.php).
 *
 * Re-run safe: rows are looked up by email and existing accounts are NEVER
 * touched (passwords, roles and statuses left exactly as they are — this is
 * what keeps kasun.j Disabled and recruit's password intact).
 *
 * Geography note: club 1 (Gampaha), division 2 (Gampaha), zone 1 (Western)
 * must exist first (base youthnexus.sql provides them).
 *
 * Usage: C:\xampp\php\php.exe database/migrate_demo_accounts.php
 */

require_once __DIR__ . '/../app/core/config.php';

const DEMO_PASSWORD = 'YouthNexus@123';

// email, username, first, last, role, status, club, division, zone, membership
const DEMO_ACCOUNTS = [
    // Club tier — Gampaha Youth Development Club (club 1, division 2)
    ['club.gampaha@youthnexus.com', 'clubpresident_gampaha', 'Nuwan', 'Bandara', 'ClubPresident', 'Active', 1, 2, null, 'Active'],
    ['secretary.gampaha@youthnexus.com', 'clubsecretary_gampaha', 'Amal', 'Perera', 'ClubSecretary', 'Active', 1, 2, null, 'Active'],
    ['treasurer.gampaha@youthnexus.com', 'clubtreasurer_gampaha', 'Kasun', 'Fernando', 'ClubTreasurer', 'Active', 1, 2, null, 'Active'],
    ['member.gampaha@youthnexus.com', 'clubmember_gampaha', 'Dilini', 'Jayasuriya', 'ClubMember', 'Active', 1, 2, null, 'Active'],
    ['ruwan.silva@example.com', 'ruwan.silva', 'Ruwan', 'Silva', 'ClubMember', 'Active', 1, 2, null, 'Active'],
    ['sanduni.w@example.com', 'sanduni.w', 'Sanduni', 'Wickrama', 'ClubMember', 'Active', 1, 2, null, 'Active'],
    ['nimal.p@example.com', 'nimal.p', 'Nimal', 'Perera', 'ClubMember', 'Active', 1, 2, null, 'Active'],
    // Rejected seed: stays Disabled/Inactive (sign-in blocked by design).
    ['kasun.j@example.com', 'kasun.j', 'Kasun', 'Jayawardena', 'ClubMember', 'Disabled', 1, 2, null, 'Inactive'],
    ['recruit@example.com', 'recruit', 'Test', 'Recruit', 'ClubMember', 'Active', 1, 2, null, 'Active'],

    // Divisional tier — Gampaha Division (division 2)
    ['damikarajithuru@gmail.com', 'damikrajithuru', 'Damik', 'Rajithuru', 'DivisionalCoordinator', 'Active', null, 2, null, null],
    ['damikarajithuru2@gmail.com', 'sec_gampaha', 'Damik', 'Rajithuru', 'DivisionalSecretary', 'Active', null, 2, null, null],
    ['divtreas.gampaha@youthnexus.com', 'divtreas_gampaha', 'Divisional', 'Treasurer', 'DivisionalTreasurer', 'Active', null, 2, null, null],

    // Zonal tier — zone 1 (Western)
    ['coord.kandy@youthnexus.com', 'kandy_coord', 'Regional', 'Coordinator', 'ZonalCoordinator', 'Active', null, null, 1, null],
    ['treasurer.kandy@youthnexus.com', 'kandy_treasurer', 'M.', 'Perera', 'ZonalTreasurer', 'Active', null, null, 1, null],
    ['zonalsec.western@youthnexus.com', 'zonalsec_western', 'Western', 'Secretary', 'ZonalSecretary', 'Active', null, null, 1, null],

    // National tier
    ['nysc.admin@youthnexus.com', 'nysc_admin', 'NYSC', 'Admin', 'NYSCAdministrator', 'Active', null, null, null, null],

    // Unassigned (club-application / signup flow)
    ['test@example.com', 'testuser', 'Test', 'User', 'UnassignedUser', 'Active', null, null, null, null],
    ['ishara.jayasinghe.demo@example.com', 'ishara.j', 'Ishara', 'Jayasinghe', 'UnassignedUser', 'Active', null, null, null, null],
    ['tharindu.bandara.demo@example.com', 'tharindu.b', 'Tharindu', 'Bandara', 'UnassignedUser', 'Active', null, null, null, null],
    ['chamodi.rajapaksha.demo@example.com', 'chamodi.r', 'Chamodi', 'Rajapaksha', 'UnassignedUser', 'Active', null, null, null, null],
    ['naveen.ekanayake.demo@example.com', 'naveen.e', 'Naveen', 'Ekanayake', 'UnassignedUser', 'Active', null, null, null, null],
    ['sachini.weerasooriya.demo@example.com', 'sachini.w', 'Sachini', 'Weerasooriya', 'UnassignedUser', 'Active', null, null, null, null],
];

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET,
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    // Geography sanity check (warn only — per-row errors still surface below).
    foreach (['Club' => [1, 'club_id'], 'Division' => [2, 'division_id'], 'Zone' => [1, 'zonal_id']] as $table => [$id, $pk]) {
        $exists = $pdo->query("SELECT COUNT(*) FROM `$table` WHERE `$pk` = $id")->fetchColumn();
        if (!$exists) {
            fwrite(STDERR, "WARNING: $table #$id is missing — scoped accounts will fail to insert.\n");
        }
    }

    $hash = password_hash(DEMO_PASSWORD, PASSWORD_DEFAULT);
    $findByEmail = $pdo->prepare('SELECT user_id FROM `User` WHERE email = ?');
    $findByUsername = $pdo->prepare('SELECT user_id FROM `User` WHERE username = ?');
    $insert = $pdo->prepare("INSERT INTO `User`
        (username, email, password_hash, status, first_name, last_name,
         role, club_id, division_id, zonal_id, membership_status)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

    $inserted = 0;
    $skipped = 0;
    foreach (DEMO_ACCOUNTS as [$email, $username, $first, $last, $role, $status, $club, $div, $zone, $membership]) {
        $findByEmail->execute([$email]);
        if ($findByEmail->fetchColumn()) {
            echo "SKIP (exists): $email\n";
            $skipped++;
            continue;
        }
        // Username is unique too — suffix until free.
        $candidate = $username;
        for ($i = 2; ; $i++) {
            $findByUsername->execute([$candidate]);
            if (!$findByUsername->fetchColumn()) {
                break;
            }
            $candidate = $username . '_' . $i;
        }
        try {
            $insert->execute([$candidate, $email, $hash, $status, $first, $last, $role, $club, $div, $zone, $membership]);
            echo "INSERTED: $email ($candidate)\n";
            $inserted++;
        } catch (Throwable $e) {
            fwrite(STDERR, "FAILED $email: " . $e->getMessage() . "\n");
        }
    }

    echo "\nDone: $inserted inserted, $skipped already present.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
