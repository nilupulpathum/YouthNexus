<?php
/** Real model integration: synthetic data only, no controllers, SMTP or HTTP. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require __DIR__ . '/../app/core/config.php';
require __DIR__ . '/../app/core/Database.php';
require __DIR__ . '/../app/core/Model.php';
foreach (['EventModel', 'EventTargetModel', 'AttendanceModel', 'AnnouncementModel'] as $model) {
    require_once __DIR__ . '/../app/models/' . $model . '.php';
}

$db = $argv[2] ?? '';
if (count($argv) !== 4 || $argv[1] !== '--database' || $argv[3] !== '--allow-test-data'
    || !preg_match('/^youthnexus_qi_test_[0-9_]+$/D', $db) || strcasecmp($db, DB_NAME) === 0
    || !in_array(DB_HOST, ['localhost', '127.0.0.1'], true)) {
    fwrite(STDERR, "Use a fresh, local, disposable test schema only.\n");
    exit(1);
}

$count = 0;
function acceptanceCheck(bool $condition, string $message): void {
    global $count;
    if (!$condition) throw new RuntimeException($message);
    $count++;
    echo "PASS $message\n";
}
function acceptanceRefuse(callable $action, string $message): void {
    try { $action(); } catch (InvalidArgumentException $e) {
        acceptanceCheck(true, $message);
        return;
    }
    throw new RuntimeException("Expected invalid input to be refused: $message");
}

try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . $db . ';charset=' . DB_CHARSET, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    acceptanceCheck($pdo->query('SELECT DATABASE()')->fetchColumn() === $db, 'Disposable target selected');
    Database::requireStrictSqlMode($pdo);
    foreach (['User', 'Zone', 'Division', 'Club', 'Event', 'Attendance', 'Announcement'] as $table) {
        if ((int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn() !== 0) {
            throw new RuntimeException("Use a fresh schema-only database: $table is not empty.");
        }
    }

    // Inject only the disposable connection, before any production model is created.
    $reflection = new ReflectionClass(Database::class);
    $instance = $reflection->newInstanceWithoutConstructor();
    $reflection->getProperty('pdo')->setValue($instance, $pdo);
    $reflection->getProperty('instance')->setValue(null, $instance);

    $insert = static function (string $sql, array $values) use ($pdo): int {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($values);
        return (int)$pdo->lastInsertId();
    };
    $tag = bin2hex(random_bytes(5));
    $zone = $insert('INSERT INTO Zone (zonal_name) VALUES (?)', ["Acceptance $tag"]);
    $division = $insert('INSERT INTO Division (division_name,zonal_id) VALUES (?,?)', ['Fixture division A', $zone]);
    $other = $insert('INSERT INTO Division (division_name,zonal_id) VALUES (?,?)', ['Fixture division B', $zone]);
    $club = static fn(int $div, string $suffix) => $insert(
        "INSERT INTO Club (club_name,division_id,registration_date,status,club_code) VALUES (?,?,CURDATE(),'Active',?)",
        ["Fixture club $suffix", $div, "T$tag$suffix"]
    );
    $clubA = $club($division, 'A');
    $clubB = $club($other, 'B');
    $user = static fn(string $role, int $div, string $suffix, ?int $clubId = null) => $insert(
        "INSERT INTO User (username,email,password_hash,status,first_name,last_name,role,division_id,club_id,membership_status,email_notifications_enabled,announcement_email_enabled)
         VALUES (?,?,?,'Active','Synthetic','Acceptance',?,?,?,'Active',0,0)",
        ["t_$tag$suffix", "t_$tag$suffix@example.invalid", password_hash(bin2hex(random_bytes(20)), PASSWORD_DEFAULT), $role, $div, $clubId]
    );
    $secretary = $user('DivisionalSecretary', $division, 's');
    $coordinator = $user('DivisionalCoordinator', $division, 'c');
    $foreign = $user('DivisionalCoordinator', $other, 'f');
    $memberA = $user('ClubMember', $division, 'm', $clubA);
    $memberB = $user('ClubMember', $other, 'n', $clubB);
    $president = $user('ClubPresident', $division, 'p', $clubA);

    $events = new EventModel();
    $targets = new EventTargetModel();
    $attendance = new AttendanceModel();
    $fixture = [
        'title' => 'Synthetic training', 'description' => 'Test only', 'event_type' => 'Training',
        'max_attendance' => 10, 'start_datetime' => date('Y-m-d 09:00:00', strtotime('-1 day')),
        'end_datetime' => date('Y-m-d 11:00:00', strtotime('-1 day')), 'location' => 'Fixture hall',
        'organizer_division_id' => $division, 'created_by' => $secretary,
        'target_scope' => 'SelectedClubs', 'status' => 'Draft',
    ];
    $id = $events->createEvent($fixture);
    acceptanceCheck($id > 0 && $events->findById($id)->status === 'Draft', 'Create and read draft');
    $targets->saveTargets($id, [['club_id' => $clubA, 'max_attendance' => 10]]);
    acceptanceCheck(count($targets->findByEventId($id)) === 1, 'Target club stored');
    acceptanceCheck(!$events->transitionDivisionalEvent($id, $other, $secretary, 'Draft', 'PendingApproval'), 'Foreign division transition denied');
    acceptanceCheck(!$events->transitionDivisionalEvent($id, $division, $coordinator, 'Draft', 'PendingApproval'), 'Non-owner transition denied');
    acceptanceCheck($events->transitionDivisionalEvent($id, $division, $secretary, 'Draft', 'PendingApproval'), 'Submit draft');
    acceptanceCheck(!$events->decidePendingEvent($id, $other, $foreign, 'Approved', null), 'Foreign approval denied');
    acceptanceCheck($events->updateEvent($id, $division, $secretary, array_replace($fixture, ['title' => 'Updated training'])), 'Update pending event');
    acceptanceCheck($events->findById($id)->title === 'Updated training', 'Updated value persisted');
    acceptanceCheck($events->decidePendingEvent($id, $division, $coordinator, 'Approved', null), 'Approve event');
    acceptanceCheck(!$events->decidePendingEvent($id, $division, $coordinator, 'Rejected', 'Already reviewed'), 'Repeated decision blocked');
    acceptanceCheck((int)$events->findById($id)->approved_by === $coordinator, 'Reviewer persisted');
    acceptanceCheck($attendance->memberIsInScope($memberA, $id, $division, 'SelectedClubs'), 'Target member eligible');
    acceptanceCheck(!$attendance->memberIsInScope($memberB, $id, $division, 'SelectedClubs'), 'Foreign member ineligible');
    $attendance->saveAttendance($id, $memberA, 'Present', null, null, 'Fixture', $secretary);
    $attendance->saveAttendance($id, $memberA, 'Absent', null, null, 'Corrected fixture', $secretary);
    $stmt = $pdo->prepare('SELECT status FROM Attendance WHERE event_id=? AND user_id=?');
    $stmt->execute([$id, $memberA]);
    acceptanceCheck($stmt->fetchAll(PDO::FETCH_COLUMN) === ['Absent'], 'Attendance update does not duplicate row');
    acceptanceCheck(in_array($id, array_map(static fn($e) => (int)$e->event_id, $attendance->getApprovedEventsByDivision($division)), true), 'Approved event visible for attendance');
    acceptanceCheck(!in_array($id, array_map(static fn($e) => (int)$e->event_id, $attendance->getApprovedEventsByDivision($other)), true), 'Foreign attendance event excluded');

    acceptanceRefuse(fn() => $events->transitionDivisionalEvent($id, $division, $secretary, 'Approved', 'CancellationPending', 'x'), 'Short cancellation reason refused');
    acceptanceCheck($events->transitionDivisionalEvent($id, $division, $secretary, 'Approved', 'CancellationPending', 'Fixture cancellation'), 'Request cancellation');
    acceptanceCheck(!$events->decideDivisionalCancellation($id, $other, $foreign, true, 'Fixture cancellation'), 'Foreign cancellation refused');
    acceptanceCheck($events->decideDivisionalCancellation($id, $division, $coordinator, false, 'Keep fixture event'), 'Reject cancellation');
    acceptanceCheck($events->findById($id)->status === 'Approved', 'Rejected cancellation restores approved state');
    acceptanceCheck($events->transitionDivisionalEvent($id, $division, $secretary, 'Approved', 'CancellationPending', 'Second fixture request'), 'Request cancellation again');
    acceptanceCheck($events->decideDivisionalCancellation($id, $division, $coordinator, true, 'Approve fixture cancellation'), 'Approve cancellation');
    acceptanceCheck(!$events->decideDivisionalCancellation($id, $division, $coordinator, true, 'Repeated cancellation'), 'Duplicate cancellation refused');

    $clubEvent = $events->createEvent(array_replace($fixture, ['organizer_division_id'=>null,'organizer_club_id'=>$clubA,'created_by'=>$president,'status'=>'PendingApproval']));
    acceptanceCheck(!$events->decidePendingEvent($clubEvent, $other, $foreign, 'Rejected', 'Fixture'), 'Foreign club event denied');
    acceptanceCheck($events->decidePendingEvent($clubEvent, $division, $coordinator, 'Rejected', 'Fixture rejection'), 'Club event rejection');
    acceptanceCheck($events->findById($clubEvent)->rejection_remarks === 'Fixture rejection', 'Rejection remarks retained');
    $draft = $events->createEvent($fixture);
    $targets->saveTargets($draft, [['club_id' => $clubA]]);
    acceptanceCheck(!$events->deleteDivisionalDraft($draft, $division, $coordinator), 'Non-owner delete refused');
    acceptanceCheck($events->deleteDivisionalDraft($draft, $division, $secretary), 'Draft and dependent targets deleted');
    acceptanceCheck(!$events->findById($draft) && $targets->findByEventId($draft) === [], 'Draft deletion persisted');

    // Model-only announcement publishing does not invoke the email service.
    $announcements = new AnnouncementModel();
    $announcement = ['title'=>'Synthetic notice','body'=>'Test announcement','level'=>'Divisional',
        'organizer_division_id'=>$division,'created_by'=>$secretary,'priority'=>'Normal','status'=>'Draft'];
    $notice = $announcements->create($announcement);
    acceptanceCheck($announcements->findManageableById($notice, 'Divisional', $division)->status === 'Draft', 'Announcement draft stored');
    acceptanceCheck(!$announcements->findManageableById($notice, 'Divisional', $other), 'Foreign announcement not manageable');
    acceptanceCheck($announcements->publish($notice, $announcement), 'Publish draft');
    acceptanceCheck(!$announcements->publish($notice, $announcement), 'Repeated publish refused');
    acceptanceCheck($announcements->transitionLifecycle($notice, 'Published', 'Archived', $secretary, 'Fixture archive'), 'Archive published announcement');
    acceptanceCheck($announcements->transitionLifecycle($notice, 'Archived', 'Published', $secretary, 'Fixture restore'), 'Restore archived announcement');
    acceptanceCheck($announcements->findManageableById($notice, 'Divisional', $division)->status === 'Published', 'Restored state persisted');

    echo "$count real event, attendance and announcement model checks passed on $db. Synthetic records retained. No email sent.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
