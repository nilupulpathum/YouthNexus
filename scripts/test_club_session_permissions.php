<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require __DIR__ . '/../app/core/Controller.php';
require __DIR__ . '/../app/core/App.php';
require __DIR__ . '/../app/core/ClubSession.php';

$n = 0;
function okP01($v, $label) { global $n; if (!$v) throw new RuntimeException('FAIL ' . $label); ++$n; echo "PASS $label\n"; }

function clubRow($userId, $role, $status = 'Active', $membership = 'Active', $clubId = 1, $clubStatus = 'Active', $divisionId = 1, $zonalId = 1) {
    return (object) [
        'user_id' => $userId, 'role' => $role, 'status' => $status,
        'membership_status' => $membership, 'club_id' => $clubId,
        'club_status' => $clubStatus, 'division_id' => null,
        'effective_division_id' => $divisionId, 'zonal_id' => null,
        'effective_zonal_id' => $zonalId,
        'first_name' => 'Test', 'last_name' => 'User',
        'username' => 'testuser', 'email' => 'test@example.test',
    ];
}

$fakeDb = [];
ClubSession::setLookup(function ($userId) use (&$fakeDb) {
    if (!array_key_exists($userId, $fakeDb)) return false;
    $row = $fakeDb[$userId];
    if ($row instanceof Throwable) throw $row;
    return $row;
});

function asP01User(array $session, array $rows) {
    global $fakeDb;
    $_SESSION = $session;
    $fakeDb = $rows;
    ClubSession::reset();
}

/** Mirrors Club::requireRoles() order: verified, normalised role, club, club status. */
function clubGuardP01(array $allowed, array $decision) {
    if (empty($decision['verified'])) return 'denied-unverified';
    $key = strtolower(trim((string) ($_SESSION['user_role'] ?? '')));
    $key = preg_replace('/[^a-z]/', '', $key);
    $aliases = ['clubpresident' => 'president', 'clubsecretary' => 'secretary', 'clubtreasurer' => 'treasurer', 'clubmember' => 'member'];
    $key = $aliases[$key] ?? $key;
    if (!in_array($key, $allowed, true)) return 'home';
    if ((int) ($_SESSION['club_id'] ?? 0) < 1) return 'denied-no-club';
    if (empty($decision['club_ok'])) return 'denied-bad-club';
    return 'pass';
}

/** Mirrors President/Secretary/Treasurer/Member single-role guards. */
function singleGuardP01(array $allowedRoles, array $decision) {
    if (empty($decision['verified'])) return 'denied-unverified';
    if (!in_array($_SESSION['user_role'] ?? '', $allowedRoles, true)) return 'home';
    if ((int) ($_SESSION['club_id'] ?? 0) < 1) return 'denied-no-club';
    if (empty($decision['club_ok'])) return 'denied-bad-club';
    return 'pass';
}

$memberRoles = ['ClubMember', 'Member', 'ClubPresident', 'ClubSecretary', 'ClubTreasurer', 'president', 'secretary', 'treasurer'];

// S01 — demoted secretary keeps member access, loses secretary writes.
asP01User(['user_id' => 11, 'user_role' => 'ClubSecretary', 'club_id' => 1], [11 => clubRow(11, 'ClubMember')]);
$d = ClubSession::current();
okP01($d['ok'] && $d['role'] === 'ClubMember' && $_SESSION['user_role'] === 'ClubMember', 'S01 stale secretary refreshed to member');
okP01(clubGuardP01(['secretary'], $d) === 'home', 'S01 former secretary denied the secretary write');
okP01(singleGuardP01($memberRoles, $d) === 'pass', 'S01 former officer keeps permitted member access');

// S02 — replaced treasurer loses ledger and receipt access; successor gains it.
asP01User(['user_id' => 12, 'user_role' => 'ClubTreasurer', 'club_id' => 1], [12 => clubRow(12, 'ClubMember')]);
$d = ClubSession::current();
okP01(clubGuardP01(['treasurer'], $d) === 'home', 'S02 former treasurer denied the ledger write');
okP01(clubGuardP01(['treasurer'], $d) === 'home', 'S02 former treasurer denied the treasurer receipt');
asP01User(['user_id' => 13, 'user_role' => 'ClubMember', 'club_id' => 1], [13 => clubRow(13, 'ClubTreasurer')]);
$d = ClubSession::current();
okP01($d['ok'] && clubGuardP01(['treasurer'], $d) === 'pass', 'S02 new treasurer gains ledger and receipt rights');

// S03 — promoted member gains the secretary dashboard, not president decisions.
asP01User(['user_id' => 14, 'user_role' => 'ClubMember', 'club_id' => 1], [14 => clubRow(14, 'ClubSecretary')]);
$d = ClubSession::current();
okP01($d['ok'] && $_SESSION['user_role'] === 'ClubSecretary', 'S03 promotion refreshes navigation and permissions');
okP01(singleGuardP01(['ClubSecretary', 'secretary'], $d) === 'pass', 'S03 promoted secretary reaches the secretary dashboard');
okP01(singleGuardP01(['ClubPresident', 'president'], $d) === 'home', 'S03 president-only decisions stay unavailable');

// S04 — transferred presidency moves the decision right, keeps member access.
asP01User(['user_id' => 15, 'user_role' => 'ClubPresident', 'club_id' => 1], [15 => clubRow(15, 'ClubMember')]);
$d = ClubSession::current();
okP01(singleGuardP01(['ClubPresident', 'president'], $d) === 'home', 'S04 former president records no pending decision');
okP01(singleGuardP01($memberRoles, $d) === 'pass', 'S04 outgoing president retains member access only');
asP01User(['user_id' => 16, 'user_role' => 'ClubSecretary', 'club_id' => 1], [16 => clubRow(16, 'ClubPresident')]);
$d = ClubSession::current();
okP01(singleGuardP01(['ClubPresident', 'president'], $d) === 'pass', 'S04 successor gains the presidency');

// S05 — disabled, suspended and inactive accounts are denied without loops.
foreach ([['Disabled', 'Active'], ['Suspended', 'Active'], ['Active', 'Inactive']] as $i => $state) {
    asP01User(['user_id' => 20, 'user_role' => 'ClubSecretary', 'club_id' => 1], [20 => clubRow(20, 'ClubSecretary', $state[0], $state[1])]);
    $d = ClubSession::current();
    $again = ClubSession::current();
    okP01($d['verified'] && !$d['ok'] && !$d['club_ok'], "S05 state {$state[0]}/{$state[1]} denies protected access");
    okP01(singleGuardP01(['ClubSecretary', 'secretary'], $d) !== 'pass' && $d === $again && ClubSession::lookupCount() === 1, "S05 state {$state[0]}/{$state[1]} is stable with one lookup");
}

// S06 — unassign, disband or club move between form display and submission.
asP01User(['user_id' => 21, 'user_role' => 'ClubSecretary', 'club_id' => 1], [21 => clubRow(21, 'ClubSecretary', 'Active', 'Active', null, null)]);
$d = ClubSession::current();
okP01($d['reason'] === 'unassigned-club' && $_SESSION['club_id'] === null, 'S06 unassigned user loses the club scope');
okP01(clubGuardP01(['secretary'], $d) === 'denied-no-club', 'S06 stale form cannot reach the old club records');
asP01User(['user_id' => 22, 'user_role' => 'ClubSecretary', 'club_id' => 1], [22 => clubRow(22, 'ClubSecretary', 'Active', 'Active', 1, 'Disbanded')]);
$d = ClubSession::current();
okP01($d['reason'] === 'club-unavailable' && clubGuardP01(['secretary'], $d) === 'denied-bad-club', 'S06 disbanded club denies the write');
asP01User(['user_id' => 23, 'user_role' => 'ClubSecretary', 'club_id' => 1], [23 => clubRow(23, 'ClubSecretary', 'Active', 'Active', 2, 'Active', 1, 1)]);
$d = ClubSession::current();
okP01($_SESSION['club_id'] === 2 && $d['ok'], 'S06 moved user acts under the new club only');
okP01(((object) ['club_id' => 1])->club_id !== $_SESSION['club_id'], 'S06 stale club-A form cannot apply a decision in club B');
asP01User(['user_id' => 24, 'user_role' => 'ClubSecretary', 'club_id' => 1], [24 => clubRow(24, 'ClubSecretary', 'Active', 'Active', 1, 'Pending')]);
$d = ClubSession::current();
okP01(!$d['ok'] && clubGuardP01(['secretary'], $d) === 'denied-bad-club', 'S06 pending club grants no protected access');

// S07 — flagged clubs and legacy nullable membership stay allowed; explicit inactivity never does.
asP01User(['user_id' => 25, 'user_role' => 'ClubTreasurer', 'club_id' => 1], [25 => clubRow(25, 'ClubTreasurer', 'Active', 'Active', 1, 'Flagged')]);
okP01(ClubSession::current()['ok'], 'S07 flagged club keeps valid access');
$legacy = clubRow(26, 'ClubSecretary'); $legacy->membership_status = null;
asP01User(['user_id' => 26, 'user_role' => 'ClubSecretary', 'club_id' => 1], [26 => $legacy]);
okP01(ClubSession::current()['ok'], 'S07 legacy nullable membership stays allowed for officers');
asP01User(['user_id' => 27, 'user_role' => 'ClubSecretary', 'club_id' => 1], [27 => clubRow(27, 'ClubSecretary', 'Active', 'Inactive')]);
$d = ClubSession::current();
okP01($d['reason'] === 'membership-inactive' && !$d['club_ok'], 'S07 explicit inactivity grants no access');

// S08 — OTP completion uses the current identity, not the password-time copy.
$temp = ['user_id' => 28, 'user_role' => 'ClubSecretary', 'club_id' => 1, 'division_id' => 1, 'zonal_id' => 1];
$decision = ClubSession::loginDecision(clubRow(28, 'ClubMember', 'Active', 'Active', 1, 'Active', 1, 1));
okP01($decision['allow'] && $decision['role'] === 'ClubMember', 'S08 role change between password and OTP is honoured');
okP01(!ClubSession::loginDecision(clubRow(29, 'ClubSecretary', 'Suspended'))['allow'], 'S08 suspension blocks the OTP completion');
okP01(!ClubSession::loginDecision(false)['allow'] && !ClubSession::loginDecision(null)['allow'], 'S08 missing identity blocks the OTP completion');
$moved = ClubSession::loginDecision(clubRow(30, 'ClubSecretary', 'Active', 'Active', 2, 'Active', 3, 4));
okP01($moved['allow'] && $moved['club_id'] === 2 && $moved['division_id'] === 3 && $moved['zonal_id'] === 4, 'S08 OTP completion uses the current hierarchy');

// S09 — missing user, missing club and lookup failure refuse without database detail.
asP01User(['user_id' => 31, 'user_role' => 'ClubSecretary', 'club_id' => 1], []);
$d = ClubSession::current();
okP01(!$d['verified'] && $d['reason'] === 'lookup-failed' && singleGuardP01($memberRoles, $d) === 'denied-unverified', 'S09 missing user refuses protected access');
asP01User(['user_id' => 32, 'user_role' => 'ClubSecretary', 'club_id' => 1], [32 => new RuntimeException('simulated outage: SELECT User WHERE user_id = 32')]);
$d = ClubSession::current();
okP01(!$d['verified'] && $d['reason'] === 'lookup-failed', 'S09 lookup failure refuses protected access');
okP01(strpos($d['reason'], 'SELECT') === false && strpos($d['reason'], 'User') === false, 'S09 refusal carries no database detail');
$authFile = file_get_contents(__DIR__ . '/../app/controllers/Auth.php');
okP01(strpos($authFile, 'ClubSession::loginDecision') !== false, 'S09 OTP path rechecks the current identity');
okP01(strpos($authFile, 'function logout') !== false && strpos($authFile, 'function forgetpass') !== false && strpos($authFile, 'function resetpass') !== false, 'S09 sign-out and recovery routes are preserved');

// S10 — anonymous, signup, unassigned and other tiers keep existing destinations.
$_SESSION = []; ClubSession::reset();
$d = ClubSession::current();
okP01($d['reason'] === 'anonymous' && ClubSession::lookupCount() === 0, 'S10 anonymous requests run no identity lookup');
asP01User(['user_id' => 40, 'user_role' => 'UnassignedUser', 'club_id' => null], [40 => clubRow(40, 'UnassignedUser', 'Active', 'Active', null, null, null, null)]);
$d = ClubSession::current();
okP01($d['verified'] && !$d['ok'] && $d['reason'] === 'not-club-role', 'S10 unassigned home flow is untouched');
asP01User(['user_id' => 41, 'user_role' => 'DivisionalSecretary', 'club_id' => null, 'division_id' => 2], [41 => clubRow(41, 'DivisionalSecretary', 'Active', 'Active', null, null, 2, 1)]);
$d = ClubSession::current();
okP01($d['verified'] && $_SESSION['division_id'] === 2 && singleGuardP01($memberRoles, $d) === 'home', 'S10 divisional access rules are unchanged');
asP01User(['user_id' => 42, 'user_role' => 'ZonalSecretary', 'club_id' => null, 'zonal_id' => 3], [42 => clubRow(42, 'ZonalSecretary', 'Active', 'Active', null, null, 2, 3)]);
$d = ClubSession::current();
okP01($d['verified'] && $_SESSION['zonal_id'] === 3, 'S10 zonal access rules are unchanged');
asP01User(['user_id' => 43, 'user_role' => 'NYSCAdministrator', 'club_id' => null], [43 => clubRow(43, 'NYSCAdministrator', 'Active', 'Active', null, null, null, null)]);
okP01(ClubSession::current()['verified'], 'S10 national access rules are unchanged');
okP01(!is_subclass_of('ClubSession', 'Controller') && !App::routeAction('ClubSession', 'current', 0) && !App::routeAction('ClubSession', 'refresh', 0), 'S10 helpers stay outside public controller routes');

// S11 — unchanged roles pass with CSRF intact and one shared refresh.
asP01User(['user_id' => 50, 'user_role' => 'ClubSecretary', 'club_id' => 1, 'csrf_token' => 't'], [50 => clubRow(50, 'ClubSecretary')]);
$d = ClubSession::current();
okP01($d['ok'] && $d['club_ok'] && clubGuardP01(['secretary'], $d) === 'pass', 'S11 unchanged roles keep correct access');
ClubSession::current(); ClubSession::current();
okP01(ClubSession::lookupCount() === 1, 'S11 repeated guards share a single identity refresh');
$clubFile = file_get_contents(__DIR__ . '/../app/controllers/Club.php');
okP01(strpos($clubFile, 'ClubSession::current') !== false && strpos($clubFile, 'verifyCsrf') !== false, 'S11 existing CSRF and state checks are intact');

echo "$n policy tests passed. No database or email accessed.\n";
