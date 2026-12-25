<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { fwrite(STDERR, "SKIP pdo_sqlite missing\n"); exit(2); }
require __DIR__ . '/../app/core/Model.php';
require __DIR__ . '/../app/models/EventModel.php';

$n = 0;
function okP02($v, $label) { global $n; if (!$v) throw new RuntimeException('FAIL ' . $label); ++$n; echo "PASS $label\n"; }

// Real scoping SQL against an isolated in-memory database: clubs A and B
// share division 10, C sits in division 11 of the same zone, D is elsewhere.
$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec("CREATE TABLE Division (division_id INTEGER PRIMARY KEY, zonal_id INTEGER)");
$pdo->exec("CREATE TABLE Club (club_id INTEGER PRIMARY KEY, division_id INTEGER)");
$pdo->exec("CREATE TABLE Event (event_id INTEGER PRIMARY KEY, title TEXT, description TEXT, event_type TEXT, location TEXT, start_datetime TEXT, end_datetime TEXT, status TEXT, created_at TEXT, organizer_club_id INTEGER, organizer_division_id INTEGER, organizer_zonal_id INTEGER, target_scope TEXT)");
$pdo->exec("CREATE TABLE EventTarget (event_id INTEGER, target_club_id INTEGER, target_division_id INTEGER, target_zonal_id INTEGER)");
$pdo->exec("CREATE TABLE Attendance (attendance_id INTEGER PRIMARY KEY, event_id INTEGER, user_id INTEGER, status TEXT)");
$pdo->exec("INSERT INTO Division VALUES (10, 100), (11, 100), (20, 200)");
$pdo->exec("INSERT INTO Club VALUES (1, 10), (2, 10), (3, 11), (4, 20)");
$events = [
    [1, 1, 10, null, 'AllInScope', 'Approved'], // A private
    [2, 2, 10, null, 'AllInScope', 'Approved'], // B private, same division (the E3 leak)
    [3, 3, 11, null, 'AllInScope', 'Approved'], // C private
    [4, 4, 20, null, 'AllInScope', 'Approved'], // D private
    [5, null, 10, null, 'AllInScope', 'Approved'], // own-division event
    [6, null, null, 100, 'AllInScope', 'Approved'], // own-zone event
    [7, null, null, null, 'AllInScope', 'Approved'], // national event
    [8, 2, 10, null, 'SelectedClubs', 'Approved'], // B targeted at B only
    [9, null, 10, null, 'SelectedClubs', 'Approved'], // division event targeted at division 11
    [10, 1, 10, null, 'AllInScope', 'PendingApproval'], // A pending
    [11, 1, 10, null, 'AllInScope', 'Completed'], // A completed
];
$ins = $pdo->prepare("INSERT INTO Event VALUES (?, 'E' || ?, '', '', '', '2026-0' || ((? % 9) + 1) || '-01 10:00:00', '2026-12-31 12:00:00', ?, datetime('now'), ?, ?, ?, ?)");
foreach ($events as $e) { $ins->execute([$e[0], $e[0], $e[0], $e[5], $e[1], $e[2], $e[3], $e[4]]); }
$pdo->exec("INSERT INTO EventTarget VALUES (8, 2, NULL, NULL), (9, NULL, 11, NULL)");

$model = (new ReflectionClass('EventModel'))->newInstanceWithoutConstructor();
$prop = new ReflectionProperty('Model', 'pdo');
$prop->setAccessible(true);
$prop->setValue($model, $pdo);

function idsP02(array $rows) { $ids = array_map(static fn($r) => (int) $r->event_id, $rows); sort($ids); return $ids; }

// E01 — A sees its own private events; B, C and D stay hidden even though
// their organizer division and zone columns are populated.
$a = idsP02($model->getVisibleEvents(1, 10, 100, 60));
okP02($a === [1, 5, 6, 7, 10, 11], 'E01 A sees own, division, zone and national events only (got ' . implode(',', $a) . ')');

// E02 — audience targeting is enforced; in-scope oversight still works.
$div = idsP02($model->getVisibleEvents(null, 10, 100, 60));
okP02(in_array(2, $div) && !in_array(8, $div, true) && !in_array(9, $div, true), 'E02 division oversight keeps in-scope rows but honors targeting');
$zone = idsP02($model->getVisibleEvents(null, null, 100, 60));
okP02(!in_array(4, $zone, true) && in_array(1, $zone) && in_array(6, $zone), 'E02 zone oversight keeps in-scope rows, out-of-zone stays hidden');
okP02(count(idsP02($model->getVisibleEvents(null, null, null, 60))) === 11, 'E02 unresolved national scope still lists everything for NYSC');

// E03 — listing and single-event reads agree, so RSVP cannot escape scope.
foreach (range(1, 11) as $id) {
    $row = $model->findVisibleEvent($id, 1, 10, 100);
    if (in_array($id, $a, true)) {
        okP02($row && (int) $row->event_id === $id, "E03 listed event $id resolves for RSVP");
    } else {
        okP02(!$row, "E03 unlisted event $id cannot receive a response");
    }
}
okP02(!$model->findVisibleEvent(999, 1, 10, 100), 'E03 unknown events resolve to nothing');
$eventsFile = file_get_contents(__DIR__ . '/../app/controllers/Events.php');
okP02(strpos($eventsFile, 'findVisibleEvent') !== false && strpos($eventsFile, 'getVisibleEvents') !== false, 'E03 listing and RSVP share the scope predicate');
okP02(strpos($eventsFile, "status ?? '') !== 'Approved'") !== false || strpos($eventsFile, "->status ?? '') !== 'Approved'") !== false, 'E03 pending, completed and ended events stay outside the RSVP window');

echo "$n visibility tests passed. SQLite-backed isolation; no MySQL, mail or repo data touched.\n";
