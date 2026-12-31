<?php
/**
 * Repair the three zonal demo logins without touching any other data.
 *
 * Why: the portable bundle can rebuild accounts from a static seed instead of
 * the source database. If that seed did not run fully, the zonal demo accounts
 * are missing or disabled, so _demo_logins.php returns "Invalid email or
 * password" for Zonal Coordinator / Treasurer.
 *
 * This script makes the zonal demo accounts exist, Active, with the demo
 * password, and assigned to a zone that actually has divisions, so the zonal
 * pages have data to render.
 *
 * Usage: FIX-ZONAL-DEMO.bat (sets YN_DB_* env), or:
 *   C:\xampp\php\php.exe database/fix_zonal_demo.php
 */

require_once __DIR__ . '/../app/core/config.php';

const DEMO_PASSWORD = 'YouthNexus@123';

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET,
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (Throwable $e) {
    fwrite(STDERR, "DB connect failed: " . $e->getMessage() . "\n");
    exit(1);
}

// Prefer a zone that already has divisions (zonal pages read divisions/clubs).
$zone = $pdo->query("
    SELECT z.zonal_id, z.zonal_name, COUNT(d.division_id) AS divisions
    FROM Zone z
    LEFT JOIN Division d ON d.zonal_id = z.zonal_id
    GROUP BY z.zonal_id, z.zonal_name
    HAVING divisions > 0
    ORDER BY (z.zonal_id = 1) DESC, divisions DESC, z.zonal_id ASC
    LIMIT 1
")->fetch(PDO::FETCH_ASSOC);

if (!$zone) {
    // No usable zone - create/repaire a minimal geography.
    $pdo->exec("INSERT INTO Zone (zonal_id, zonal_name) VALUES (1, 'Western Zone')
                ON DUPLICATE KEY UPDATE zonal_name = VALUES(zonal_name)");
    $pdo->exec("INSERT INTO Division (division_id, division_name, zonal_id) VALUES (2, 'Gampaha Division', 1)
                ON DUPLICATE KEY UPDATE zonal_id = 1");
    $zone = ['zonal_id' => 1, 'zonal_name' => 'Western Zone'];
    fwrite(STDERR, "WARN: no zone had divisions; created/repaired Western Zone + Gampaha Division.\n");
}

$zid      = (int) $zone['zonal_id'];
$zoneName = $zone['zonal_name'];
$hash     = password_hash(DEMO_PASSWORD, PASSWORD_DEFAULT);

$accounts = [
    ['coord.kandy@youthnexus.com',       'kandy_coord',     'Regional', 'Coordinator', 'ZonalCoordinator'],
    ['zonalsec.western@youthnexus.com',  'zonalsec_western','Western',  'Secretary',   'ZonalSecretary'],
    ['treasurer.kandy@youthnexus.com',   'kandy_treasurer', 'M.',       'Perera',      'ZonalTreasurer'],
];

$findEmail = $pdo->prepare("SELECT user_id FROM `User` WHERE email = ?");
$findUser  = $pdo->prepare("SELECT user_id FROM `User` WHERE username = ?");
$update    = $pdo->prepare("UPDATE `User`
    SET password_hash = ?, role = ?, status = 'Active',
        club_id = NULL, division_id = NULL, zonal_id = ?,
        membership_status = 'Active', must_change_password = 0
    WHERE user_id = ?");
$insert    = $pdo->prepare("INSERT INTO `User`
    (username, email, password_hash, first_name, last_name, role, status,
     club_id, division_id, zonal_id, membership_status)
    VALUES (?, ?, ?, ?, ?, ?, 'Active', NULL, NULL, ?, 'Active')");

foreach ($accounts as [$email, $username, $first, $last, $role]) {
    $findEmail->execute([$email]);
    $id = $findEmail->fetchColumn();

    if ($id) {
        $update->execute([$hash, $role, $zid, (int) $id]);
        echo "UPDATED  $email  (user #$id) -> $role, zone $zid\n";
        continue;
    }

    $candidate = $username;
    for ($i = 2; ; $i++) {
        $findUser->execute([$candidate]);
        if (!$findUser->fetchColumn()) {
            break;
        }
        $candidate = $username . '_' . $i;
    }

    $insert->execute([$candidate, $email, $hash, $first, $last, $role, $zid]);
    echo "INSERTED $email  ($candidate) -> $role, zone $zid\n";
}

echo "\nDone. Zonal demo logins now exist on zone #$zid ($zoneName) with the demo password.\n";
echo "Reload http://localhost:8097/_demo_logins.php and retry the Zonal buttons.\n";
