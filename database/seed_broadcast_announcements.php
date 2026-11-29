<?php
/**
 * Broadcast Announcements — schema check, diagnosis and demo seed.
 *
 * WHY THIS FILE EXISTS
 * --------------------
 * The base `youthnexus.sql` dump does NOT contain the announcement tables and
 * `migrate_broadcast_announcements.php` only creates the schema (no rows), so a
 * fresh install shows an empty "Broadcast Announcements" tab. This single file:
 *
 *   1. Ensures the full Broadcast Announcement schema exists (idempotent — it
 *      mirrors migrate_broadcast_announcements.php AND the archive/restore
 *      additions, so it is safe on BOTH fresh imports and migrated installs).
 *   2. Diagnoses the current state (tables missing / zero rows / audience rows).
 *   3. Seeds demo announcements (category = 'Demo') with the correct
 *      AnnouncementAudience rows so that EVERY role sees content in the tab.
 *
 * A visible announcement requires ALL of (see AnnouncementModel::findForUser):
 *   - status = 'Published'
 *   - an AnnouncementAudience row whose target_role equals the user's exact role
 *     (selection_mode='All', or 'Selected' + the user in AnnouncementAudienceUser)
 *   - scope match: NYSC → everyone, Zonal → same zone, Divisional → same
 *     division, Club → same club
 *
 * Usage (XAMPP Mac):
 *   /Applications/XAMPP/xamppfiles/bin/php database/seed_broadcast_announcements.php
 * Usage (XAMPP Windows):
 *   C:\xampp\php\php.exe database\seed_broadcast_announcements.php
 * Flags:
 *   --force   Delete previously seeded demo rows (category='Demo') and re-seed.
 */

require_once __DIR__ . '/../app/core/config.php';

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET,
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
    echo "Connected to database.\n";

    /* ------------------------------------------------------------------
     * 1. Base tables must exist first (fresh youthnexus.sql import = OK).
     * ------------------------------------------------------------------ */
    $tableExists = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    foreach (['User', 'Club', 'Division', 'Zone'] as $table) {
        $tableExists->execute([$table]);
        if ((int) $tableExists->fetchColumn() === 0) {
            throw new RuntimeException(
                "Required table `$table` does not exist. Import database/youthnexus.sql first."
            );
        }
    }

    /* ------------------------------------------------------------------
     * 2. Ensure the Broadcast Announcement schema (idempotent).
     *    DDL mirrors database/migrate_broadcast_announcements.php.
     * ------------------------------------------------------------------ */
    $pdo->exec("CREATE TABLE IF NOT EXISTS `Announcement` (
        `announcement_id` INT AUTO_INCREMENT PRIMARY KEY,
        `title` VARCHAR(150) NOT NULL,
        `body` TEXT NOT NULL,
        `level` ENUM('Club','Divisional','Zonal','NYSC') NOT NULL DEFAULT 'Divisional',
        `organizer_club_id` INT NULL,
        `organizer_division_id` INT NULL,
        `organizer_zonal_id` INT NULL,
        `target_audience` ENUM('AllDivisionalClubs','ClubPresidentsSecretaries','AllMembers') NULL,
        `category` VARCHAR(100) NULL,
        `priority` ENUM('Normal','Urgent') NOT NULL DEFAULT 'Normal',
        `status` ENUM('Draft','Published') NOT NULL DEFAULT 'Draft',
        `view_count` INT NOT NULL DEFAULT 0,
        `created_by` INT NOT NULL,
        `published_at` DATETIME NULL,
        `content_edited_at` DATETIME NULL DEFAULT NULL,
        `last_edited_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `deleted_at` DATETIME NULL,
        CONSTRAINT `fk_announcement_club` FOREIGN KEY (`organizer_club_id`) REFERENCES `Club` (`club_id`),
        CONSTRAINT `fk_announcement_division` FOREIGN KEY (`organizer_division_id`) REFERENCES `Division` (`division_id`),
        CONSTRAINT `fk_announcement_zonal` FOREIGN KEY (`organizer_zonal_id`) REFERENCES `Zone` (`zonal_id`),
        CONSTRAINT `fk_announcement_creator` FOREIGN KEY (`created_by`) REFERENCES `User` (`user_id`),
        INDEX `idx_announcement_club` (`organizer_club_id`),
        INDEX `idx_announcement_division` (`organizer_division_id`),
        INDEX `idx_announcement_zonal` (`organizer_zonal_id`),
        INDEX `idx_announcement_status` (`status`),
        INDEX `idx_announcement_level_status` (`level`, `status`),
        INDEX `idx_announcement_created_by` (`created_by`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "Announcement table ready.\n";

    $announcementColumns = $pdo->query("SHOW COLUMNS FROM `Announcement`")->fetchAll(PDO::FETCH_COLUMN);
    $columnDefinitions = [
        'organizer_club_id'    => "INT NULL AFTER `level`",
        'organizer_division_id'=> "INT NULL AFTER `organizer_club_id`",
        'organizer_zonal_id'   => "INT NULL AFTER `organizer_division_id`",
        'content_edited_at'    => "DATETIME NULL DEFAULT NULL AFTER `published_at`",
        'deleted_at'           => "DATETIME NULL AFTER `created_at`",
        'category'             => "VARCHAR(100) NULL AFTER `target_audience`",
    ];
    foreach ($columnDefinitions as $column => $definition) {
        if (!in_array($column, $announcementColumns, true)) {
            $pdo->exec("ALTER TABLE `Announcement` ADD COLUMN `$column` $definition");
            echo "Added Announcement.$column.\n";
        }
    }

    // Archive/restore additions (mirrors migrate_announcement_archive_restore.php).
    $statusType = '';
    foreach ($pdo->query("SHOW COLUMNS FROM `Announcement` WHERE Field = 'status'")->fetchAll(PDO::FETCH_ASSOC) as $col) {
        $statusType = $col['Type'];
    }
    if ($statusType !== '' && !str_contains($statusType, "'Archived'")) {
        $pdo->exec("ALTER TABLE `Announcement` MODIFY COLUMN `status`
            ENUM('Draft','Published','Retracted','Archived') NOT NULL DEFAULT 'Draft'");
        echo "Widened Announcement.status lifecycle (Draft/Published/Retracted/Archived).\n";
    }
    $extraColumns = [
        'lifecycle_reason'     => 'TEXT NULL',
        'lifecycle_changed_by' => 'INT NULL',
        'lifecycle_changed_at' => 'DATETIME NULL',
    ];
    foreach ($extraColumns as $name => $definition) {
        if (!in_array($name, $announcementColumns, true)) {
            $pdo->exec("ALTER TABLE `Announcement` ADD COLUMN `$name` $definition");
            echo "Added Announcement.$name.\n";
        }
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS `AnnouncementAudience` (
        `audience_id` INT AUTO_INCREMENT PRIMARY KEY,
        `announcement_id` INT NOT NULL,
        `target_role` VARCHAR(50) NOT NULL,
        `selection_mode` ENUM('All','Selected') NOT NULL DEFAULT 'All',
        UNIQUE KEY `uq_announcement_target_role` (`announcement_id`, `target_role`),
        CONSTRAINT `fk_announcement_audience` FOREIGN KEY (`announcement_id`)
            REFERENCES `Announcement` (`announcement_id`) ON DELETE CASCADE,
        INDEX `idx_announcement_audience_role` (`target_role`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $audienceColumns = $pdo->query("SHOW COLUMNS FROM `AnnouncementAudience`")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('selection_mode', $audienceColumns, true)) {
        $pdo->exec("ALTER TABLE `AnnouncementAudience` ADD COLUMN `selection_mode`
                    ENUM('All','Selected') NOT NULL DEFAULT 'All' AFTER `target_role`");
        echo "Added AnnouncementAudience.selection_mode.\n";
    }
    echo "AnnouncementAudience table ready.\n";

    $pdo->exec("CREATE TABLE IF NOT EXISTS `AnnouncementAudienceUser` (
        `audience_id` INT NOT NULL,
        `user_id` INT NOT NULL,
        PRIMARY KEY (`audience_id`, `user_id`),
        CONSTRAINT `fk_announcement_audience_user_audience` FOREIGN KEY (`audience_id`)
            REFERENCES `AnnouncementAudience` (`audience_id`) ON DELETE CASCADE,
        CONSTRAINT `fk_announcement_audience_user_user` FOREIGN KEY (`user_id`)
            REFERENCES `User` (`user_id`),
        INDEX `idx_announcement_audience_user_user` (`user_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "AnnouncementAudienceUser table ready.\n";

    $pdo->exec("CREATE TABLE IF NOT EXISTS `AnnouncementAttachment` (
        `attachment_id` INT AUTO_INCREMENT PRIMARY KEY,
        `announcement_id` INT NOT NULL,
        `file_name` VARCHAR(255) NOT NULL,
        `file_path` VARCHAR(255) NOT NULL,
        `file_size` INT NOT NULL,
        `uploaded_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT `fk_announcement_attachment` FOREIGN KEY (`announcement_id`)
            REFERENCES `Announcement` (`announcement_id`) ON DELETE CASCADE,
        INDEX `idx_announcement_attachment` (`announcement_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "AnnouncementAttachment table ready.\n";

    $pdo->exec("CREATE TABLE IF NOT EXISTS `AnnouncementRead` (
        `read_id` INT AUTO_INCREMENT PRIMARY KEY,
        `announcement_id` INT NOT NULL,
        `user_id` INT NOT NULL,
        `read_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uq_announcement_read` (`announcement_id`, `user_id`),
        CONSTRAINT `fk_announcement_read_announcement` FOREIGN KEY (`announcement_id`)
            REFERENCES `Announcement` (`announcement_id`) ON DELETE CASCADE,
        CONSTRAINT `fk_announcement_read_user` FOREIGN KEY (`user_id`) REFERENCES `User` (`user_id`),
        INDEX `idx_announcement_read_user` (`user_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "AnnouncementRead table ready.\n";

    /* ------------------------------------------------------------------
     * 3. Diagnose the current state.
     * ------------------------------------------------------------------ */
    $stats = $pdo->query(
        "SELECT
            COUNT(*)                                        AS total,
            SUM(CASE WHEN status = 'Published' THEN 1 ELSE 0 END) AS published,
            SUM(CASE WHEN status = 'Draft'     THEN 1 ELSE 0 END) AS draft
         FROM Announcement"
    )->fetch(PDO::FETCH_OBJ);

    $audienceRowCount = (int) $pdo->query(
        'SELECT COUNT(*) FROM AnnouncementAudience'
    )->fetchColumn();

    echo "\n=== Diagnosis ===\n";
    $publishedCount = (int) $stats->published;
    $draftCount     = (int) $stats->draft;
    echo "Announcement rows: " . (int) $stats->total
       . " (Published: {$publishedCount}, Draft: {$draftCount})\n";
    echo "AnnouncementAudience rows: {$audienceRowCount}\n";

    if ((int) $stats->total > 0 && $audienceRowCount === 0) {
        echo "NOTE: announcements exist but have NO audience rows. AnnouncementModel::findForUser()\n";
        echo "      only shows rows whose target_role matches the viewer's role — add audience\n";
        echo "      rows (or re-seed with --force) to make them visible.\n";
    }

    /* ------------------------------------------------------------------
     * 4. Seed demo data (category = 'Demo', so cleanup is one DELETE).
     * ------------------------------------------------------------------ */
    $force = in_array('--force', $_SERVER['argv'] ?? [], true);

    if ($force) {
        $deleted = $pdo->exec("DELETE FROM Announcement WHERE category = 'Demo'");
        echo "\n--force: removed {$deleted} previous demo announcement(s) (audience rows cascaded).\n";
    }

    $existingTotal = (int) $stats->total;
    if (!$force && $existingTotal > 0) {
        echo "\nAnnouncements already exist ({$existingTotal} row(s)) — seed skipped.\n";
        echo "Run again with --force to refresh the demo rows.\n";
    } else {
        echo "\n=== Seeding demo announcements ===\n";

        // Creator: prefer an NYSCAdministrator, fall back to any user.
        $adminId = $pdo->query(
            "SELECT user_id FROM User WHERE role = 'NYSCAdministrator' ORDER BY user_id LIMIT 1"
        )->fetchColumn();
        if (!$adminId) {
            $adminId = $pdo->query('SELECT user_id FROM User ORDER BY user_id LIMIT 1')->fetchColumn();
        }
        if (!$adminId) {
            throw new RuntimeException('No users found. Import database/youthnexus.sql first.');
        }

        // Scope anchors: first zone → first division of that zone → first club of that division.
        $zoneId = $pdo->query('SELECT zonal_id FROM Zone ORDER BY zonal_id LIMIT 1')->fetchColumn();
        $divisionId = null;
        if ($zoneId) {
            $divisionId = $pdo->query(
                'SELECT division_id FROM Division WHERE zonal_id = ' . (int) $zoneId .
                ' ORDER BY division_id LIMIT 1'
            )->fetchColumn();
        }
        if (!$divisionId) {
            $divisionId = $pdo->query('SELECT division_id FROM Division ORDER BY division_id LIMIT 1')->fetchColumn();
        }
        $clubId = null;
        if ($divisionId) {
            $clubId = $pdo->query(
                'SELECT club_id FROM Club WHERE division_id = ' . (int) $divisionId .
                ' ORDER BY club_id LIMIT 1'
            )->fetchColumn();
        }
        if (!$clubId) {
            $clubId = $pdo->query('SELECT club_id FROM Club ORDER BY club_id LIMIT 1')->fetchColumn();
        }
        echo "Scope anchors — admin user: {$adminId}, zone: {$zoneId}, division: {$divisionId}, club: {$clubId}\n";

        /*
         * Target-role lists — copied from the controller constant
         * Announcements::ALLOWED_TARGET_ROLES so seeded rows behave exactly
         * like announcements created through the UI.
         */
        $allowedTargetRoles = [
            'ClubSecretary' => [
                'ClubPresident', 'ClubSecretary', 'ClubTreasurer', 'ClubMember',
            ],
            'DivisionalSecretary' => [
                'DivisionalCoordinator', 'DivisionalSecretary', 'DivisionalTreasurer',
                'ClubPresident', 'ClubSecretary', 'ClubTreasurer', 'ClubMember',
            ],
            'ZonalSecretary' => [
                'ZonalCoordinator', 'ZonalSecretary', 'ZonalTreasurer',
                'DivisionalCoordinator', 'DivisionalSecretary', 'DivisionalTreasurer',
                'ClubPresident', 'ClubSecretary', 'ClubTreasurer', 'ClubMember',
            ],
            'NYSCAdministrator' => [
                'NYSCAdministrator', 'ZonalCoordinator', 'ZonalSecretary', 'ZonalTreasurer',
                'DivisionalCoordinator', 'DivisionalSecretary', 'DivisionalTreasurer',
                'ClubPresident', 'ClubSecretary', 'ClubTreasurer', 'ClubMember', 'UnassignedUser',
            ],
        ];

        $insertAnnouncement = $pdo->prepare(
            "INSERT INTO Announcement
                (title, body, level, organizer_club_id, organizer_division_id, organizer_zonal_id,
                 target_audience, category, priority, status, view_count, created_by, published_at)
             VALUES (?, ?, ?, ?, ?, ?, NULL, 'Demo', ?, ?, 0, ?, ?)"
        );
        $insertAudience = $pdo->prepare(
            "INSERT INTO AnnouncementAudience (announcement_id, target_role, selection_mode)
             VALUES (?, ?, 'All')"
        );

        $demoAnnouncements = [
            [
                'title'     => 'Welcome to YouthNexus Broadcast Announcements',
                'body'      => 'This national channel reaches every club, division and zone. '
                             . 'NYSC leadership will publish national programs, deadlines and '
                             . 'circulars here. Demo record seeded by seed_broadcast_announcements.php.',
                'level'     => 'NYSC',
                'club'      => null,
                'division'  => null,
                'zonal'     => null,
                'priority'  => 'Normal',
                'status'    => 'Published',
                'audience'  => $allowedTargetRoles['NYSCAdministrator'],
            ],
            [
                'title'     => 'Quarterly Report Submission Window Opens',
                'body'      => 'Divisional and zonal secretaries can now submit quarterly reports '
                             . 'through the Reports module. Submissions close at the end of the month. '
                             . 'Demo record seeded by seed_broadcast_announcements.php.',
                'level'     => 'NYSC',
                'club'      => null,
                'division'  => null,
                'zonal'     => null,
                'priority'  => 'Normal',
                'status'    => 'Published',
                'audience'  => [
                    'NYSCAdministrator', 'ZonalSecretary', 'ZonalCoordinator',
                    'DivisionalSecretary', 'DivisionalCoordinator',
                ],
            ],
            [
                'title'     => 'Zonal Sports Meet — Registration Open',
                'body'      => 'All clubs in this zone are invited to register teams for the annual '
                             . 'zonal sports meet. Contact the zonal secretary for the schedule. '
                             . 'Demo record seeded by seed_broadcast_announcements.php.',
                'level'     => 'Zonal',
                'club'      => null,
                'division'  => null,
                'zonal'     => $zoneId,
                'priority'  => 'Urgent',
                'status'    => 'Published',
                'audience'  => $allowedTargetRoles['ZonalSecretary'],
            ],
            [
                'title'     => 'Divisional Leadership Training Day',
                'body'      => 'Club presidents and secretaries in this division are invited to the '
                             . 'leadership training day at the divisional office. Demo record seeded '
                             . 'by seed_broadcast_announcements.php.',
                'level'     => 'Divisional',
                'club'      => null,
                'division'  => $divisionId,
                'zonal'     => null,
                'priority'  => 'Normal',
                'status'    => 'Published',
                'audience'  => $allowedTargetRoles['DivisionalSecretary'],
            ],
            [
                'title'     => 'Club General Meeting This Saturday',
                'body'      => 'All members are requested to attend the monthly general meeting. '
                             . 'Agenda: upcoming events, membership drives and treasurer briefing. '
                             . 'Demo record seeded by seed_broadcast_announcements.php.',
                'level'     => 'Club',
                'club'      => $clubId,
                'division'  => null,
                'zonal'     => null,
                'priority'  => 'Normal',
                'status'    => 'Published',
                'audience'  => $allowedTargetRoles['ClubSecretary'],
            ],
            [
                'title'     => 'DRAFT: National Awards Ceremony (not yet visible)',
                'body'      => 'Draft announcements are invisible to members and appear only to '
                             . 'managers of the organizing scope (here: the NYSC administrator). '
                             . 'Publish it from the UI to make it visible. Demo record seeded by '
                             . 'seed_broadcast_announcements.php.',
                'level'     => 'NYSC',
                'club'      => null,
                'division'  => null,
                'zonal'     => null,
                'priority'  => 'Normal',
                'status'    => 'Draft',
                'audience'  => ['ClubMember'],
            ],
        ];

        $seeded = 0;
        foreach ($demoAnnouncements as $item) {
            $insertAnnouncement->execute([
                $item['title'],
                $item['body'],
                $item['level'],
                $item['club'],
                $item['division'],
                $item['zonal'],
                $item['priority'],
                $item['status'],
                $adminId,
                $item['status'] === 'Published' ? date('Y-m-d H:i:s') : null,
            ]);
            $announcementId = (int) $pdo->lastInsertId();

            foreach ($item['audience'] as $targetRole) {
                $insertAudience->execute([$announcementId, $targetRole]);
            }

            $audienceCount = count($item['audience']);
            echo "Seeded [{$item['status']}] {$item['level']}: \"{$item['title']}\" "
               . "({$audienceCount} audience roles)\n";
            $seeded++;
        }
        echo "Seeded {$seeded} demo announcement(s).\n";
    }

    /* ------------------------------------------------------------------
     * 5. Visibility report — one representative user per role, using the
     *    same predicate as AnnouncementModel::findForUser().
     * ------------------------------------------------------------------ */
    echo "\n=== Visibility report (what each role will see in the tab) ===\n";

    $managerLevels = [
        'ClubSecretary'       => 'Club',
        'DivisionalSecretary' => 'Divisional',
        'ZonalSecretary'      => 'Zonal',
        'NYSCAdministrator'   => 'NYSC',
    ];

    $roles = $pdo->query(
        'SELECT DISTINCT role FROM User ORDER BY role'
    )->fetchAll(PDO::FETCH_COLUMN);

    $visibilitySqlTemplate = "
        SELECT COUNT(*)
        FROM Announcement a
        WHERE a.deleted_at IS NULL
          AND (
                (
                    a.status = 'Published'
                    AND EXISTS (
                        SELECT 1
                        FROM AnnouncementAudience aa
                        WHERE aa.announcement_id = a.announcement_id
                          AND aa.target_role = ?
                          AND (
                                aa.selection_mode = 'All'
                                OR (
                                    aa.selection_mode = 'Selected'
                                    AND EXISTS (
                                        SELECT 1
                                        FROM AnnouncementAudienceUser aau
                                        WHERE aau.audience_id = aa.audience_id
                                          AND aau.user_id = ?
                                    )
                                )
                          )
                    )
                    AND (
                        a.level = 'NYSC'
                        OR (a.level = 'Zonal'      AND a.organizer_zonal_id     = ?)
                        OR (a.level = 'Divisional' AND a.organizer_division_id  = ?)
                        OR (a.level = 'Club'       AND a.organizer_club_id      = ?)
                    )
                )
                OR %s
          )";

    foreach ($roles as $role) {
        $user = $pdo->prepare(
            'SELECT user_id, club_id, division_id, zonal_id FROM User
             WHERE role = ? ORDER BY user_id LIMIT 1'
        );
        $user->execute([$role]);
        $sample = $user->fetch(PDO::FETCH_OBJ);
        if (!$sample) {
            continue;
        }

        $managerLevel = $managerLevels[$role] ?? null;
        if ($managerLevel === 'NYSC') {
            $managerSql = "1 = 1";
        } elseif ($managerLevel === 'Zonal' && !empty($sample->zonal_id)) {
            $managerSql = "(a.level = 'Zonal' AND a.organizer_zonal_id = " . (int) $sample->zonal_id . ")";
        } elseif ($managerLevel === 'Divisional' && !empty($sample->division_id)) {
            $managerSql = "(a.level = 'Divisional' AND a.organizer_division_id = " . (int) $sample->division_id . ")";
        } elseif ($managerLevel === 'Club' && !empty($sample->club_id)) {
            $managerSql = "(a.level = 'Club' AND a.organizer_club_id = " . (int) $sample->club_id . ")";
        } else {
            $managerSql = "1 = 0";
        }

        /*
         * $managerSql only ever contains literal SQL built from constants or
         * int-cast scope ids, so sprintf-interpolation is injection-safe here.
         */
        $visibilitySql = sprintf($visibilitySqlTemplate, $managerSql);
        $statement = $pdo->prepare($visibilitySql);
        $statement->execute([
            $role,
            (int) $sample->user_id,
            $sample->zonal_id !== null ? (int) $sample->zonal_id : null,
            $sample->division_id !== null ? (int) $sample->division_id : null,
            $sample->club_id !== null ? (int) $sample->club_id : null,
        ]);
        $visible = (int) $statement->fetchColumn();

        echo str_pad($role, 24) . " sees {$visible} announcement(s)\n";
    }

    echo "\n=== Broadcast Announcement Schema + Seed Completed Successfully ===\n";
    echo "Open the app, sign in, and the Broadcast Announcements tab will now list the demo rows.\n";
} catch (Throwable $exception) {
    die('Seed error: ' . $exception->getMessage() . "\n");
}
