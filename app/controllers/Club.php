<?php

require_once __DIR__ . '/../core/ClubMemberRegistrationValidator.php';

/**
 * Club — shared club-scope pages for club-level executives.
 *
 * Presentation-only (C1): mock data mirroring the future backend contract.
 * No database reads or writes. Full interactions land in C3/C4/C7/C8.
 *
 * Routes (see dashboard-sidebar.view.php):
 *   club/members -> members()  (president, secretary)
 *   club/events  -> events()   (president, secretary)
 *   club/assets  -> assets()   (president, treasurer)
 *   club/ledger  -> ledger()   (president, treasurer)
 */
class Club extends Controller {

    /**
     * Normalise session role the same way the sidebar does.
     */
    private function roleKey() {
        $key = strtolower(trim((string) ($_SESSION['user_role'] ?? '')));
        $key = preg_replace('/[^a-z]/', '', $key);
        $aliases = [
            'clubpresident' => 'president',
            'clubsecretary' => 'secretary',
            'clubtreasurer' => 'treasurer',
            'clubmember'    => 'member',
        ];
        return $aliases[$key] ?? $key;
    }

    private function requireRoles(array $allowed) {
        if (empty($_SESSION['user_id'])) {
            $this->redirect('auth/signin');
        }
        // P0.1: decide against the current database assignment, not the
        // cached sign-in role. The lookup is memoised per request.
        $check = ClubSession::current($this);
        if (empty($check['verified'])) {
            http_response_code(403);
            exit('Your session could not be verified. Please sign in again.');
        }
        if (!in_array($this->roleKey(), $allowed, true)) {
            $this->redirect('home');
        }
        if ((int) ($_SESSION['club_id'] ?? 0) < 1) {
            http_response_code(403);
            exit('Your user account is not assigned to a club.');
        }
        if (empty($check['club_ok'])) {
            http_response_code(403);
            exit('Your club assignment is no longer valid.');
        }
    }

    /**
     * Base view data every club page needs for the shared shell.
     */
    private function shell($title, $pageTitle, $pageDescription, $currentRoute) {
        $memberName = trim((string) ($_SESSION['user_name'] ?? '')) ?: 'YouthNexus User';
        $headerNotif = ZoneOverview::headerNotifications($this);
        return [
            'title'                   => $title,
            'pageTitle'               => $pageTitle,
            'pageDescription'         => $pageDescription,
            'currentRoute'            => $currentRoute,
            'userRole'                => $_SESSION['user_role'] ?? 'ClubPresident',
            'userName'                => $memberName,
            'userEmail'               => $_SESSION['user_email'] ?? '',
            'userInitials'            => $_SESSION['user_initials'] ?? '',
            'unreadNotificationCount' => $headerNotif['count'],
            'headerNotifications'     => $headerNotif['items'],
        ];
    }

    public function index() {
        $this->redirect('home');
    }

    /**
     * Club roster (D1: real DB data scoped to the member's club).
     */
    public function members() {
        $this->requireRoles(['president', 'secretary']);

        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $userModel = $this->model('UserModel');
        $club = $this->model('ClubModel')->findById($clubId);
        if (!$club) {
            http_response_code(403);
            exit('Your user account is not assigned to a valid club.');
        }
        $clubName = trim((string) ($club->club_name ?? '')) ?: 'Your club';

        $roleLabels = [
            'ClubPresident' => 'President',
            'ClubSecretary' => 'Secretary',
            'ClubTreasurer' => 'Treasurer',
            'ClubMember'    => 'Member',
            'Member'        => 'Member',
        ];
        $formatJoined = static function ($row) {
            $raw = $row->membership_date ?? $row->created_at ?? null;
            if (empty($raw)) {
                return '—';
            }
            $ts = strtotime((string) $raw);
            return $ts ? date('M Y', $ts) : '—';
        };

        $roster = [];
        foreach ($userModel->getClubRoster($clubId) as $u) {
            $roster[] = [
                'id'         => (int) $u->user_id,
                'name'       => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')),
                'role'       => $roleLabels[$u->role] ?? $u->role,
                'email'      => $u->email ?? '',
                'phone'      => $u->phone_number ?? '—',
                'address'    => $u->address ?? '—',
                'nic'        => $u->NIC ?? '—',
                'joined'     => $formatJoined($u),
                'status'     => 'Active',
                'status_key' => 'active',
            ];
        }
        foreach ($userModel->getClubPending($clubId) as $u) {
            $roster[] = [
                'id'         => (int) $u->user_id,
                'name'       => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')),
                'role'       => 'Member',
                'email'      => $u->email ?? '',
                'phone'      => $u->phone_number ?? '—',
                'address'    => $u->address ?? '—',
                'nic'        => $u->NIC ?? '—',
                'joined'     => $formatJoined($u),
                'status'     => 'Pending',
                'status_key' => 'pending',
            ];
        }

        $counts = $userModel->countClubRoster($clubId);

        $rejected = [];
        foreach ($userModel->getClubRejected($clubId) as $u) {
            $rejectedAt = $u->rejected_at ? strtotime((string) $u->rejected_at) : null;
            $rejected[] = [
                'id'       => (int) $u->user_id,
                'name'     => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')),
                'email'    => $u->email ?? '',
                'phone'    => $u->phone_number ?? '—',
                'address'  => $u->address ?? '—',
                'nic'      => $u->NIC ?? '—',
                'reason'   => trim((string) ($u->rejection_reason ?? '')) ?: 'No reason recorded.',
                'rejected' => $rejectedAt ? date('M d, Y g:i A', $rejectedAt) : '—',
            ];
        }

        $data = $this->shell(
            'Club Members - YouthNexus Pulse',
            'Club Members',
            'Roster of ' . $clubName . '.',
            'club/members'
        );
        $data['stats'] = [
            'total'      => $counts['total'] + $counts['pending'],
            'executives' => $counts['executives'],
            'members'    => $counts['total'] - $counts['executives'],
            'pending'    => $counts['pending'],
        ];
        $data['roster'] = $roster;
        $data['rejected'] = $rejected;
        $data['can_manage'] = ($this->roleKey() === 'president');
        $data['can_register'] = ($this->roleKey() === 'secretary');
        $data['can_manage_rejected'] = ($this->roleKey() === 'secretary');
        $data['club_name'] = $clubName;
        $data['csrf_token'] = $_SESSION['csrf_token'];
        $data['flash'] = $this->pullFlash();

        $this->view('club/members', $data);
    }

    /**
     * Secretary registers a member into the president's approval queue.
     */
    public function register() {
        $this->requireRoles(['secretary']);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirect('club/members');
        }
        if (!$this->verifyCsrf()) {
            $this->setFlash('error', 'Invalid request. Please try again.');
            $this->redirect('club/members');
        }

        $validation = ClubMemberRegistrationValidator::validate($_POST);
        if (!empty($validation['errors'])) {
            $this->setFlash('error', reset($validation['errors']));
            $this->redirect('club/members');
        }
        $name = $validation['values']['name'];
        $email = $validation['values']['email'];
        $phone = $validation['values']['phone'];
        $address = $validation['values']['address'];
        $nic = $validation['values']['nic'];

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $userModel = $this->model('UserModel');
        if ($userModel->emailOrNicTaken($email, $nic)) {
            $this->setFlash('error', 'This email or NIC is already registered.');
            $this->redirect('club/members');
        }

        $club = $this->model('ClubModel')->findById($clubId);
        if (!$club || (int) ($club->division_id ?? 0) < 1) {
            $this->setFlash('error', 'Your club does not have a valid division assignment.');
            $this->redirect('club/members');
        }

        $pdo = Database::getInstance()->getConnection();
        try {
            $pdo->beginTransaction();
            $newId = $userModel->registerClubMember($clubId, (int) $club->division_id, $name, $email, $phone, $address, $nic);
            if ($newId < 1) {
                $pdo->rollBack();
                $this->setFlash('error', 'This email or NIC is already registered.');
                $this->redirect('club/members');
            }
            $this->model('AuditLogModel')->log($_SESSION['user_id'], 'REGISTER_MEMBER', 'User', $newId, 'Registered club member');
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        $this->setFlash('success', $name . ' added — awaiting president approval.');
        $this->redirect('club/members');
    }

    /**
     * Secretary corrects a rejected registration and sends it back to the
     * president's approval queue.
     */
    public function updateRegistration() {
        $this->requireRoles(['secretary']);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirect('club/members');
        }
        if (!$this->verifyCsrf()) {
            $this->setFlash('error', 'Invalid request. Please try again.');
            $this->redirect('club/members');
        }

        $memberId = (int) ($_POST['member_id'] ?? 0);
        if ($memberId < 1) {
            $this->setFlash('error', 'Invalid registration request.');
            $this->redirect('club/members');
        }

        $validation = ClubMemberRegistrationValidator::validate($_POST);
        if (!empty($validation['errors'])) {
            $this->setFlash('error', reset($validation['errors']));
            $this->redirect('club/members');
        }
        $values = $validation['values'];

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $userModel = $this->model('UserModel');
        if ($userModel->emailOrNicTaken($values['email'], $values['nic'], $memberId)) {
            $this->setFlash('error', 'This email or NIC is already registered.');
            $this->redirect('club/members');
        }

        $rows = $userModel->updateRejectedRegistration(
            $clubId,
            $memberId,
            $values['name'],
            $values['email'],
            $values['phone'],
            $values['address'],
            $values['nic']
        );
        if ($rows < 1) {
            $this->setFlash('error', 'Rejected registration not found in your club.');
            $this->redirect('club/members');
        }

        $this->model('AuditLogModel')->log($_SESSION['user_id'], 'RESUBMIT_MEMBER', 'User', $memberId, 'Corrected and resubmitted club registration');
        $this->setFlash('success', $values['name'] . ' updated and sent back for approval.');
        $this->redirect('club/members');
    }

    /**
     * Secretary deletes a rejected registration outright. Refused when another
     * record still references the applicant, so nothing is lost silently.
     */
    public function deleteRegistration() {
        $this->requireRoles(['secretary']);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirect('club/members');
        }
        if (!$this->verifyCsrf()) {
            $this->setFlash('error', 'Invalid request. Please try again.');
            $this->redirect('club/members');
        }

        $memberId = (int) ($_POST['member_id'] ?? 0);
        if ($memberId < 1) {
            $this->setFlash('error', 'Invalid registration request.');
            $this->redirect('club/members');
        }

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $result = $this->model('UserModel')->deleteRejectedRegistration($clubId, $memberId);

        if (!$result['deleted']) {
            if (!$result['blockers']) {
                $this->setFlash('error', 'Rejected registration not found in your club.');
            } else {
                $labels = array_map(
                    static fn($b) => $b['table'] . ' (' . $b['count'] . ')',
                    $result['blockers']
                );
                $this->setFlash('error', 'Cannot delete — this registration is still referenced by ' . implode(', ', $labels) . '.');
            }
            $this->redirect('club/members');
        }

        $this->model('AuditLogModel')->log($_SESSION['user_id'], 'DELETE_REGISTRATION', 'User', $memberId, 'Deleted rejected club registration');
        $this->setFlash('success', 'Registration request deleted.');
        $this->redirect('club/members');
    }

    private function verifyCsrf(): bool {        $token = (string) ($_POST['csrf_token'] ?? '');
        return $token !== '' && hash_equals((string) ($_SESSION['csrf_token'] ?? ''), $token);
    }

    private function setFlash(string $type, string $message): void {
        $_SESSION['club_flash'] = ['type' => $type, 'message' => $message];
    }

    private function pullFlash(): ?array {
        $flash = $_SESSION['club_flash'] ?? null;
        unset($_SESSION['club_flash']);
        return is_array($flash) ? $flash : null;
    }

    /**
     * Club events. C4: president approve/request-changes modal +
     * secretary create-event form (title, date/time, location, type,
     * budget + future-date validation). Presentation-only, no DB writes.
     */
    /**
     * Club events (D2: real DB data scoped to the member's club).
     */
    public function events() {
        $this->requireRoles(['president', 'secretary']);

        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $eventModel = $this->model('EventModel');
        $club = $this->model('ClubModel')->findById($clubId);
        $clubName = trim((string) ($club->club_name ?? '')) ?: 'Your club';

        $statusMap = [
            'PendingApproval' => ['Pending Approval', 'pending'],
            'Approved'        => ['Approved', 'approved'],
            'Completed'       => ['Completed', 'completed'],
            'Rejected'        => ['Changes Requested', 'rejected'],
            'Draft'           => ['Draft', 'draft'],
        ];
        $clubEvents = [];
        foreach ($eventModel->getClubEvents($clubId) as $ev) {
            [$label, $key] = $statusMap[$ev->status] ?? [$ev->status, 'pending'];
            $start = strtotime((string) $ev->start_datetime);
            $clubEvents[] = [
                'id'           => (int) $ev->event_id,
                'title'        => $ev->title ?? '',
                'date'         => $start ? date('M d, Y g:i A', $start) : '—',
                'raw_date'     => $start ? date('Y-m-d', $start) : '',
                'raw_time'     => $start ? date('H:i', $start) : '',
                'location'     => $ev->location ?? '—',
                'type'         => $ev->event_type ?? '—',
                'budget'       => $ev->budget !== null ? (float) $ev->budget : null,
                'submitted_by' => trim(($ev->creator_name ?? '') . ' (' . ($ev->creator_role ?? '') . ')'),
                'status'       => $label,
                'status_key'   => $key,
                'remark'       => trim((string) ($ev->rejection_remarks ?? '')),
            ];
        }

        $counts = $eventModel->countClubEventsByStatus($clubId);

        $data = $this->shell(
            'Club Events - YouthNexus Pulse',
            'Club Events',
            'Events organised by ' . $clubName . '.',
            'club/events'
        );
        $data['stats'] = [
            'pending'   => $counts['PendingApproval'],
            'approved'  => $counts['Approved'],
            'completed' => $counts['Completed'],
        ];
        $data['clubEvents'] = $clubEvents;
        $data['club_name'] = $clubName;
        $data['can_approve'] = ($this->roleKey() === 'president');
        $data['can_create'] = ($this->roleKey() === 'secretary');
        $data['csrf_token'] = $_SESSION['csrf_token'];
        $data['flash'] = $this->pullFlash();

        $this->view('club/events', $data);
    }

    /**
     * Secretary creates an event (enters as PendingApproval).
     */
    public function createEvent() {
        $this->requireRoles(['secretary']);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirect('club/events');
        }
        if (!$this->verifyCsrf()) {
            $this->setFlash('error', 'Invalid request. Please try again.');
            $this->redirect('club/events');
        }

        $title    = trim($_POST['title'] ?? '');
        $date     = trim($_POST['date'] ?? '');
        $time     = trim($_POST['time'] ?? '');
        $location = trim($_POST['location'] ?? '');
        $type     = trim($_POST['type'] ?? '');
        $budget   = trim($_POST['budget'] ?? '');
        if ($title === '' || $date === '' || $time === '' || $location === '' || $type === '' || $budget === '') {
            $this->setFlash('error', 'All fields are required.');
            $this->redirect('club/events');
        }
        if (!is_numeric($budget) || (float) $budget <= 0) {
            $this->setFlash('error', 'Enter a valid budget amount.');
            $this->redirect('club/events');
        }

        $start = strtotime($date . ' ' . $time);
        if (!$start || $start <= time()) {
            $this->setFlash('error', 'Event date must be in the future.');
            $this->redirect('club/events');
        }

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $club = $this->model('ClubModel')->findById($clubId);
        $eventId = $this->model('EventModel')->createClubEvent(
            $clubId, (int) ($club->division_id ?? 0), (int) $_SESSION['user_id'],
            substr($title, 0, 150), $type, $location, (float) $budget,
            date('Y-m-d H:i:s', $start), date('Y-m-d H:i:s', $start + 7200)
        );
        $this->model('AuditLogModel')->log($_SESSION['user_id'], 'CREATE_EVENT', 'Event', $eventId, "Created '{$title}'");
        $this->setFlash('success', 'Event submitted for approval.');
        $this->redirect('club/events');
    }

    /**
     * Secretary marks an approved event completed with attendance evidence.
     */
    public function completeEvent() {
        $this->requireRoles(['secretary']);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirect('club/events');
        }
        if (!$this->verifyCsrf()) {
            $this->setFlash('error', 'Invalid request. Please try again.');
            $this->redirect('club/events');
        }

        $eventId = (int) ($_POST['event_id'] ?? 0);
        if ($eventId < 1) {
            $this->setFlash('error', 'Invalid event.');
            $this->redirect('club/events');
        }

        try {
            $evidenceUrl = EventEvidenceStorage::store($_FILES['sheet'] ?? null);
        } catch (InvalidArgumentException | RuntimeException $e) {
            $this->setFlash('error', $e->getMessage());
            $this->redirect('club/events');
        }

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $rows = $this->model('EventModel')->completeClubEvent($clubId, $eventId);
        if ($rows < 1) {
            $this->setFlash('error', 'Event not found in your club.');
            $this->redirect('club/events');
        }
        $this->model('AuditLogModel')->log($_SESSION['user_id'], 'COMPLETE_EVENT', 'Event', $eventId, "Completed with evidence {$evidenceUrl}");
        $this->setFlash('success', 'Event marked complete - evidence saved.');
        $this->redirect('club/events');
    }

    /**
     * Secretary edits a club event. Pending events update in place; approved or
     * rejected events return to the president's approval queue.
     */
    public function updateEvent() {
        $this->requireRoles(['secretary']);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirect('club/events');
        }
        if (!$this->verifyCsrf()) {
            $this->setFlash('error', 'Invalid request. Please try again.');
            $this->redirect('club/events');
        }

        $eventId = (int) ($_POST['event_id'] ?? 0);
        if ($eventId < 1) {
            $this->setFlash('error', 'Invalid event.');
            $this->redirect('club/events');
        }

        $title    = trim($_POST['title'] ?? '');
        $date     = trim($_POST['date'] ?? '');
        $time     = trim($_POST['time'] ?? '');
        $location = trim($_POST['location'] ?? '');
        $type     = trim($_POST['type'] ?? '');
        $budget   = trim($_POST['budget'] ?? '');
        if ($title === '' || $date === '' || $time === '' || $location === '' || $type === '' || $budget === '') {
            $this->setFlash('error', 'All fields are required.');
            $this->redirect('club/events');
        }
        if (!is_numeric($budget) || (float) $budget <= 0) {
            $this->setFlash('error', 'Enter a valid budget amount.');
            $this->redirect('club/events');
        }

        $start = strtotime($date . ' ' . $time);
        if (!$start || $start <= time()) {
            $this->setFlash('error', 'Event date must be in the future.');
            $this->redirect('club/events');
        }

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $result = $this->model('EventModel')->updateClubEvent(
            $clubId,
            $eventId,
            [
                'title'    => substr($title, 0, 150),
                'type'     => substr($type, 0, 50),
                'location' => $location,
                'start'    => date('Y-m-d H:i:s', $start),
                'end'      => date('Y-m-d H:i:s', $start + 7200),
                'budget'   => (float) $budget,
            ],
            (int) $_SESSION['user_id']
        );
        if (empty($result['updated'])) {
            $this->setFlash('error', ($result['reason'] ?? '') === 'invalid_status'
                ? 'This event cannot be edited in its current state.'
                : 'Event not found in your club.');
            $this->redirect('club/events');
        }

        $this->setFlash('success', !empty($result['was_pending'])
            ? 'Pending event updated.'
            : 'Event updated and sent back to the president for approval.');
        $this->redirect('club/events');
    }

    /**
     * Secretary deletes a rejected club event. Refused when attendance or RSVP
     * responses still reference it.
     */
    public function deleteEvent() {
        $this->requireRoles(['secretary']);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirect('club/events');
        }
        if (!$this->verifyCsrf()) {
            $this->setFlash('error', 'Invalid request. Please try again.');
            $this->redirect('club/events');
        }

        $eventId = (int) ($_POST['event_id'] ?? 0);
        if ($eventId < 1) {
            $this->setFlash('error', 'Invalid event.');
            $this->redirect('club/events');
        }

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $result = $this->model('EventModel')->deleteClubEvent($clubId, $eventId, (int) $_SESSION['user_id']);
        if (empty($result['deleted'])) {
            if (!empty($result['blockers'])) {
                $labels = array_map(
                    static fn($b) => $b['table'] . ' (' . $b['count'] . ')',
                    $result['blockers']
                );
                $this->setFlash('error', 'Cannot delete — this event is still referenced by ' . implode(', ', $labels) . '.');
            } else {
                $this->setFlash('error', 'Rejected event not found in your club.');
            }
            $this->redirect('club/events');
        }

        $this->setFlash('success', 'Rejected event deleted.');
        $this->redirect('club/events');
    }

    /**
     * Club attendance (C5 mock, club-scoped). Secretary marks attendance
     * (event list, CSV bulk OR single entry, start/end time + remarks,
     * unlisted members default to absent); members see their own summary.
     * Presentation-only, no DB writes. Divisional Attendance untouched.
     */
    /**
     * Club attendance (D3: real DB data scoped to the member's club).
     */
    public function attendance() {
        $this->requireRoles(['secretary', 'member']);

        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $attModel = $this->model('AttendanceModel');
        $club = $this->model('ClubModel')->findById($clubId);
        $clubName = trim((string) ($club->club_name ?? '')) ?: 'Your club';

        $data = $this->shell(
            'Club Attendance - YouthNexus Pulse',
            'Club Attendance',
            'Attendance records of ' . $clubName . '.',
            'club/attendance'
        );
        $data['csrf_token'] = $_SESSION['csrf_token'];
        $data['flash'] = $this->pullFlash();
        $data['can_mark'] = ($this->roleKey() === 'secretary');

        if ($data['can_mark']) {
            $events = [];
            foreach ($attModel->getClubMarkableEvents($clubId) as $ev) {
                $start = strtotime((string) $ev->start_datetime);
                $roster = [];
                foreach ($attModel->getClubEventRoster($clubId, (int) $ev->event_id) as $r) {
                    $present = ($r->att_status ?? null) === 'Present';
                    $roster[] = [
                        'id'         => (int) $r->user_id,
                        'name'       => trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')),
                        'status'     => $r->att_status === null ? 'Unmarked' : ($present ? 'Present' : 'Absent'),
                        'status_key' => $r->att_status === null ? 'unmarked' : ($present ? 'present' : 'absent'),
                    ];
                }
                $events[] = [
                    'id'     => (int) $ev->event_id,
                    'title'  => $ev->title ?? '',
                    'date'   => $start ? date('M d, Y', $start) : '—',
                    'status' => $ev->status ?? '',
                    'roster' => $roster,
                ];
            }
            $data['attendanceEvents'] = $events;
            $members = [];
            foreach ($this->model('UserModel')->getClubRoster($clubId) as $u) {
                $members[] = [
                    'id'   => (int) $u->user_id,
                    'name' => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')),
                ];
            }
            $data['members'] = $members;
        } else {
            $summary = $attModel->getClubMemberSummary($clubId, (int) $_SESSION['user_id']);
            $history = [];
            foreach ($summary['history'] as $h) {
                $ts = strtotime((string) $h->start_datetime);
                $present = ($h->status ?? '') === 'Present';
                $history[] = [
                    'title'      => $h->title ?? '',
                    'date'       => $ts ? date('M d, Y', $ts) : '—',
                    'status'     => $present ? 'Present' : 'Absent',
                    'status_key' => $present ? 'present' : 'absent',
                ];
            }
            $data['mySummary'] = [
                'sessions' => $summary['sessions'],
                'rate'     => $summary['rate'],
                'absent'   => $summary['absent'],
                'history'  => $history,
            ];
        }

        $this->view('club/attendance', $data);
    }

    /**
     * Secretary saves attendance (single entry or bulk CSV).
     */
    public function saveAttendance() {
        $this->requireRoles(['secretary']);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirect('club/attendance');
        }
        if (!$this->verifyCsrf()) {
            $this->setFlash('error', 'Invalid request. Please try again.');
            $this->redirect('club/attendance');
        }

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $eventId = (int) ($_POST['event_id'] ?? 0);
        $attModel = $this->model('AttendanceModel');
        $event = $attModel->getClubEventInScope($clubId, $eventId);
        if (!$event) {
            $this->setFlash('error', 'Event not found in your club.');
            $this->redirect('club/attendance');
        }

        $in = $this->combineEventTime($event->start_datetime, trim($_POST['check_in'] ?? ''));
        $out = $this->combineEventTime($event->start_datetime, trim($_POST['check_out'] ?? ''));
        if ($in === false || $out === false || ($in && $out && $out <= $in)) {
            $this->setFlash('error', 'End time must be after start time.');
            $this->redirect('club/attendance');
        }
        $remark = substr(trim($_POST['remark'] ?? ''), 0, 500);

        $entries = [];
        $csvSkipped = 0;
        if (!empty($_FILES['csv']['tmp_name']) && $_FILES['csv']['error'] === UPLOAD_ERR_OK) {
            if ((int) ($_FILES['csv']['size'] ?? 0) > 5242880) {
                $this->setFlash('error', 'The attendance sheet must be no larger than 5 MB.');
                $this->redirect('club/attendance');
            }
            $csvName = strtolower(pathinfo((string) ($_FILES['csv']['name'] ?? ''), PATHINFO_EXTENSION));
            $csvMime = (new finfo(FILEINFO_MIME_TYPE))->file($_FILES['csv']['tmp_name']);
            if ($csvName !== 'csv'
                || !in_array($csvMime, ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'], true)) {
                $this->setFlash('error', 'Upload a CSV file for the attendance sheet.');
                $this->redirect('club/attendance');
            }
            $parsed = $this->parseAttendanceCsv($_FILES['csv']['tmp_name'], $clubId);
            if ($parsed === null) {
                $this->setFlash('error', 'Could not read the CSV file.');
                $this->redirect('club/attendance');
            }
            $entries = $parsed['entries'];
            $csvSkipped = (int) ($parsed['skipped'] ?? 0);
        } else {
            $memberId = (int) ($_POST['single_member'] ?? 0);
            $status = $_POST['single_status'] ?? '';
            if ($memberId < 1 || !in_array($status, ['Present', 'Absent'], true)) {
                $this->setFlash('error', 'Choose a member and a status.');
                $this->redirect('club/attendance');
            }
            $entries[] = ['id' => $memberId, 'status' => $status];
        }

        $saved = 0;
        $skipped = $csvSkipped;
        foreach ($entries as $entry) {
            if ($attModel->saveClubAttendance($clubId, $eventId, (int) $entry['id'], $entry['status'], $in, $out, $remark ?: null, (int) $_SESSION['user_id'])) {
                $saved++;
            } else {
                $skipped++;
            }
        }

        $this->model('AuditLogModel')->log($_SESSION['user_id'], 'SAVE_ATTENDANCE', 'Event', $eventId, "Saved {$saved} record(s), skipped {$skipped}");
        $msg = "Saved {$saved} attendance record(s).";
        if ($skipped > 0) {
            $msg .= " {$skipped} unmatched or invalid row(s) skipped.";
        }
        $this->setFlash($saved > 0 ? 'success' : 'error', $msg);
        $this->redirect('club/attendance');
    }

    /**
     * Secretary session list: every club event with attendance counts.
     */
    public function attendanceSessions() {
        $this->requireRoles(['secretary']);

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $attModel = $this->model('AttendanceModel');
        $club = $this->model('ClubModel')->findById($clubId);
        $clubName = trim((string) ($club->club_name ?? '')) ?: 'Your club';

        $data = $this->shell(
            'Attendance Sessions - YouthNexus Pulse',
            'Attendance Sessions',
            'Per-session attendance of ' . $clubName . '.',
            'club/attendanceSessions'
        );
        $data['flash'] = $this->pullFlash();

        $sessions = [];
        $present = 0;
        $recorded = 0;
        foreach ($attModel->getClubSessionList($clubId) as $s) {
            $p = (int) ($s->present ?? 0);
            $r = (int) ($s->recorded ?? 0);
            $present += $p;
            $recorded += $r;
            $start = strtotime((string) ($s->start_datetime ?? ''));
            $sessions[] = [
                'id'       => (int) $s->event_id,
                'title'    => $s->title ?? '',
                'date'     => $start ? date('M d, Y', $start) : '—',
                'status'   => $s->status ?? '',
                'present'  => $p,
                'absent'   => (int) ($s->absent ?? 0),
                'recorded' => $r,
                'rate'     => $r > 0 ? (int) round($p * 100 / $r) . '%' : '—',
            ];
        }
        $data['sessions'] = $sessions;
        $data['summary'] = [
            'sessions' => count($sessions),
            'recorded' => $recorded,
            'rate'     => $recorded > 0 ? (int) round($present * 100 / $recorded) . '%' : '—',
        ];
        $this->view('club/attendance-sessions', $data);
    }

    /**
     * Secretary session detail: per-member roster for one club event.
     */
    public function attendanceSession($id = null) {
        $this->requireRoles(['secretary']);

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $attModel = $this->model('AttendanceModel');
        $event = $attModel->getClubEventInScope($clubId, (int) $id);
        if (!$event) {
            $this->redirect('club/attendanceSessions');
        }

        $data = $this->shell(
            'Attendance Session - YouthNexus Pulse',
            $event->title ?? 'Attendance Session',
            'Per-member record for one club session.',
            'club/attendanceSession'
        );
        $data['flash'] = $this->pullFlash();

        $roster = [];
        $present = 0;
        $absent = 0;
        $unmarked = 0;
        $recorded = 0;
        foreach ($attModel->getClubEventRoster($clubId, (int) $event->event_id) as $r) {
            $st = $r->att_status ?? 'Unmarked';
            $isPresent = $st === 'Present';
            if ($st !== 'Unmarked') {
                $recorded++;
                if ($isPresent) {
                    $present++;
                } else {
                    $absent++;
                }
            } else {
                $unmarked++;
            }
            $roster[] = [
                'name'       => trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')),
                'status'     => $st,
                'status_key' => strtolower($st),
                'check_in'   => $st === 'Unmarked' ? '—' : (string) ($r->check_in_time ?? '—'),
                'check_out'  => $st === 'Unmarked' ? '—' : (string) ($r->check_out_time ?? '—'),
                'remark'     => (string) ($r->remark ?? '—'),
            ];
        }
        $start = strtotime((string) ($event->start_datetime ?? ''));
        $data['session'] = [
            'id'       => (int) $event->event_id,
            'title'    => $event->title ?? '',
            'date'     => $start ? date('M d, Y', $start) : '—',
            'status'   => $event->status ?? '',
            'present'  => $present,
            'absent'   => $absent,
            'unmarked' => $unmarked,
            'recorded' => $recorded,
            'rate'     => $recorded > 0 ? (int) round($present * 100 / $recorded) . '%' : '—',
        ];
        $data['roster'] = $roster;
        $this->view('club/attendance-session', $data);
    }

    /**
     * Secretary downloads one session roster as CSV.
     */
    public function exportAttendanceSession($id = null) {
        $this->requireRoles(['secretary']);

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $attModel = $this->model('AttendanceModel');
        $event = $attModel->getClubEventInScope($clubId, (int) $id);
        if (!$event) {
            $this->redirect('club/attendanceSessions');
        }
        $roster = $attModel->getClubEventRoster($clubId, (int) $event->event_id);

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="club-attendance-' . (int) $event->event_id . '-' . date('Y-m-d') . '.csv"');
        $output = fopen('php://output', 'w');
        fputcsv($output, ['Member', 'Status', 'Check-in', 'Check-out', 'Remark']);
        foreach ($roster as $r) {
            $st = $r->att_status ?? 'Unmarked';
            fputcsv($output, [
                CsvSecurity::cell(trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? ''))),
                CsvSecurity::cell($st),
                CsvSecurity::cell($st === 'Unmarked' ? '—' : (string) ($r->check_in_time ?? '—')),
                CsvSecurity::cell($st === 'Unmarked' ? '—' : (string) ($r->check_out_time ?? '—')),
                CsvSecurity::cell((string) ($r->remark ?? '—')),
            ]);
        }
        fclose($output);
        exit;
    }

    private function combineEventTime($eventStart, $hhmm) {
        if ($hhmm === '' || $hhmm === null) {
            return null;
        }
        if (!preg_match('/^\d{2}:\d{2}$/', (string) $hhmm)) {
            return false;
        }
        $day = date('Y-m-d', strtotime((string) $eventStart));
        return $day . ' ' . $hhmm . ':00';
    }

    private function parseAttendanceCsv($path, $clubId) {
        $handle = fopen($path, 'r');
        if (!$handle) {
            return null;
        }
        $roster = [];
        foreach ($this->model('UserModel')->getClubRoster($clubId) as $u) {
            $roster[strtolower(trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')))] = (int) $u->user_id;
            $roster[strtolower(trim($u->email ?? ''))] = (int) $u->user_id;
        }
        $entries = [];
        $skipped = 0;
        $first = true;
        while (($row = fgetcsv($handle)) !== false) {
            $allEmpty = true;
            foreach ($row as $cell) {
                if (trim((string) $cell) !== '') {
                    $allEmpty = false;
                    break;
                }
            }
            if ($allEmpty) {
                continue;
            }
            $name = strtolower(trim($row[0] ?? ''));
            $statusRaw = strtolower(trim($row[1] ?? ''));
            if ($first && in_array($name, ['name', 'member', 'email', 'member name'], true)) {
                $first = false;
                continue;
            }
            $first = false;
            if ($name === '' || !isset($roster[$name])) {
                $skipped++;
                continue;
            }
            if (in_array($statusRaw, ['present', 'p'], true)) {
                $status = 'Present';
            } elseif (in_array($statusRaw, ['absent', 'a'], true)) {
                $status = 'Absent';
            } else {
                $skipped++;
                continue;
            }
            $entries[] = ['id' => $roster[$name], 'status' => $status];
        }
        fclose($handle);
        return ['entries' => $entries, 'skipped' => $skipped];
    }

    /**
     * Club asset inventory (D4: real stock/request data, Club scope).
     */
    public function assets() {
        $this->requireRoles(['president', 'treasurer', 'secretary']);

        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $assetModel = $this->model('ClubAssetModel');
        $club = $this->model('ClubModel')->findById($clubId);
        $clubName = trim((string) ($club->club_name ?? '')) ?: 'Your club';

        $assets = [];
        foreach ($assetModel->getInventory($clubId) as $s) {
            $qty = (int) $s->quantity;
            $assets[] = [
                'id'         => (int) $s->catalog_item_id,
                'name'       => $s->item_name ?? '',
                'category'   => $s->category ?? '',
                'sku'        => $s->sku ?? '',
                'unit'       => $s->unit ?? '',
                'quantity'   => $qty,
                'status'     => $qty > 0 ? 'Available' : 'Out of Stock',
                'status_key' => $qty > 0 ? 'available' : 'outofstock',
            ];
        }

        $requests = [];
        foreach ($assetModel->getRequests($clubId) as $r) {
            $ts = strtotime((string) $r->requested_at);
            $requests[] = [
                'item'       => $r->item_name ?? '',
                'category'   => $r->category ?? '',
                'quantity'   => (int) $r->quantity,
                'reason'     => $r->reason ?? '',
                'date'       => $ts ? date('M d, Y', $ts) : '—',
                'status'     => ($r->dispatch_status??null)==='Cancelled' ? 'Dispatch cancelled — new request required' : ($r->status ?? ''),
                'status_key' => ($r->dispatch_status??null)==='Cancelled' ? 'cancelled' : strtolower($r->status ?? ''),
            ];
        }

        $catalog = $assetModel->getCatalog();
        $categories = [];
        foreach ($catalog as $item) {
            $categories[$item->category] = true;
        }

        $custodians = [];
        foreach ($this->model('UserModel')->getClubRoster($clubId) as $u) {
            $custodians[] = trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? ''));
        }

        $summary = $assetModel->getSummary($clubId);

        $data = $this->shell(
            'Club Assets — YouthNexus Pulse',
            'Club Assets',
            'Inventory held by ' . $clubName . '.',
            'club/assets'
        );
        $data['stats'] = [
            'units'         => $summary['units'],
            'items'         => $summary['items'],
            'open_requests' => $summary['open_requests'],
        ];
        $data['assets'] = $assets;
        $data['transfers'] = $assetModel->getTransferHistory($clubId);
        $data['can_transfer'] = ($this->roleKey() === 'treasurer');
        $data['can_register'] = ($this->roleKey() === 'secretary');
        $data['can_edit'] = ($this->roleKey() === 'secretary');
        $data['can_request'] = ($this->roleKey() === 'treasurer');
        $data['divisionRequests'] = $requests;
        $data['catalog'] = $catalog;
        $data['categories'] = array_keys($categories);
        $data['custodians'] = $custodians;
        $data['club_name'] = $clubName;
        $data['club_id'] = $clubId;
        $data['csrf_token'] = $_SESSION['csrf_token'];
        $data['flash'] = $this->pullFlash();

        $this->view('club/assets', $data);
    }

    /**
     * Secretary records stock into the club inventory.
     */
    public function registerAsset() {
        $this->requireRoles(['secretary']);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirect('club/assets');
        }
        if (!$this->verifyCsrf()) {
            $this->setFlash('error', 'Invalid request. Please try again.');
            $this->redirect('club/assets');
        }

        $itemId = (int) ($_POST['catalog_item_id'] ?? 0);
        $quantity = (int) ($_POST['quantity'] ?? 0);
        $note = substr(trim($_POST['note'] ?? ''), 0, 500);

        try {
            $this->model('ClubAssetModel')->addStock((int) ($_SESSION['club_id'] ?? 0), $itemId, $quantity, (int) $_SESSION['user_id'], $note);
        } catch (InvalidArgumentException $e) {
            $this->setFlash('error', $e->getMessage());
            $this->redirect('club/assets');
        }
        $this->setFlash('success', 'Stock recorded in the club inventory.');
        $this->redirect('club/assets');
    }

    /**
     * Treasurer records a custody transfer inside the club.
     */
    public function transferAsset() {
        $this->requireRoles(['treasurer']);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirect('club/assets');
        }
        if (!$this->verifyCsrf()) {
            $this->setFlash('error', 'Invalid request. Please try again.');
            $this->redirect('club/assets');
        }

        $itemId = (int) ($_POST['catalog_item_id'] ?? 0);
        $custodian = trim($_POST['custodian'] ?? '');
        $date = trim($_POST['transfer_date'] ?? '');
        $note = substr(trim($_POST['note'] ?? ''), 0, 500);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $this->setFlash('error', 'Enter a valid transfer date.');
            $this->redirect('club/assets');
        }

        try {
            $this->model('ClubAssetModel')->transferCustody((int) ($_SESSION['club_id'] ?? 0), $itemId, $custodian, $date, $note, (int) $_SESSION['user_id']);
        } catch (InvalidArgumentException $e) {
            $this->setFlash('error', $e->getMessage());
            $this->redirect('club/assets');
        }
        $this->setFlash('success', 'Custody transfer recorded.');
        $this->redirect('club/assets');
    }

    /**
     * Treasurer requests stock from the division queue.
     */
    public function requestAsset() {
        $this->requireRoles(['treasurer']);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirect('club/assets');
        }
        if (!$this->verifyCsrf()) {
            $this->setFlash('error', 'Invalid request. Please try again.');
            $this->redirect('club/assets');
        }

        $itemId = (int) ($_POST['catalog_item_id'] ?? 0);
        $quantity = (int) ($_POST['quantity'] ?? 0);
        $reason = substr(trim($_POST['reason'] ?? ''), 0, 500);

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $club = $this->model('ClubModel')->findById($clubId);
        try {
            $this->model('ClubAssetModel')->requestFromDivision($clubId, (int) ($club->division_id ?? 0), $itemId, $quantity, (int) $_SESSION['user_id'], $reason);
        } catch (InvalidArgumentException $e) {
            $this->setFlash('error', $e->getMessage());
            $this->redirect('club/assets');
        }
        $this->setFlash('success', 'Request sent to the division queue.');
        $this->redirect('club/assets');
    }

    /**
     * Secretary corrects the quantity of a stocked item.
     */
    public function adjustAsset() {
        $this->requireRoles(['secretary']);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirect('club/assets');
        }
        if (!$this->verifyCsrf()) {
            $this->setFlash('error', 'Invalid request. Please try again.');
            $this->redirect('club/assets');
        }

        $itemId = (int) ($_POST['catalog_item_id'] ?? 0);
        $quantity = $_POST['quantity'] ?? '';
        $reason = substr(trim($_POST['reason'] ?? ''), 0, 500);

        if ($itemId < 1 || $quantity === '' || !is_numeric($quantity) || (int) $quantity < 0 || $reason === '') {
            $this->setFlash('error', 'Enter a valid quantity and an adjustment reason.');
            $this->redirect('club/assets');
        }

        try {
            $this->model('ClubAssetModel')->adjustStock(
                (int) ($_SESSION['club_id'] ?? 0),
                $itemId,
                (int) $quantity,
                (int) ($_SESSION['user_id'] ?? 0),
                $reason
            );
        } catch (Throwable $e) {
            $this->setFlash('error', $e instanceof InvalidArgumentException || $e instanceof RuntimeException
                ? $e->getMessage()
                : 'The asset update could not be saved.');
            $this->redirect('club/assets');
        }

        $this->setFlash('success', 'Inventory quantity updated.');
        $this->redirect('club/assets');
    }

    /**
     * Secretary removes a zero-stock inventory record.
     */
    public function deleteAsset() {
        $this->requireRoles(['secretary']);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirect('club/assets');
        }
        if (!$this->verifyCsrf()) {
            $this->setFlash('error', 'Invalid request. Please try again.');
            $this->redirect('club/assets');
        }

        $itemId = (int) ($_POST['catalog_item_id'] ?? 0);
        if ($itemId < 1) {
            $this->setFlash('error', 'Select a valid inventory item.');
            $this->redirect('club/assets');
        }

        try {
            $this->model('ClubAssetModel')->removeStock(
                (int) ($_SESSION['club_id'] ?? 0),
                $itemId,
                (int) ($_SESSION['user_id'] ?? 0)
            );
        } catch (Throwable $e) {
            $this->setFlash('error', $e instanceof InvalidArgumentException || $e instanceof RuntimeException
                ? $e->getMessage()
                : 'The inventory record could not be removed.');
            $this->redirect('club/assets');
        }

        $this->setFlash('success', 'Inventory record removed.');
        $this->redirect('club/assets');
    }

    /**
     * Club fund ledger (D5: real ledger scoped to the member's club).
     */
    public function ledger() {
        $this->requireRoles(['president', 'treasurer']);

        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $ledgerModel = $this->model('ClubLedgerModel');
        $ledger = $ledgerModel->ensureClubLedger($clubId);
        $summary = $ledgerModel->getSummary((int) $ledger->ledger_id);
        $club = $this->model('ClubModel')->findById($clubId);
        $clubName = trim((string) ($club->club_name ?? '')) ?: 'Your club';

        $transactions = [];
        foreach (array_reverse($ledgerModel->getEntriesWithBalances((int) $ledger->ledger_id)) as $entry) {
            $amountCents = ClubLedgerModel::toCents($entry->amount);
            $ts = strtotime((string) $entry->date);
            $presented = ClubLedgerModel::presentRow($entry);
            $transactions[] = [
                'id'          => (int) $entry->entry_id,
                'date'        => $ts ? date('M d, Y', $ts) : '—',
                'raw_date'    => $ts ? date('Y-m-d', $ts) : '',
                'description' => $entry->description ?? '',
                'type'        => $entry->type ?? '',
                'type_key'    => strtolower($entry->type ?? ''),
                'amount'      => 'LKR ' . number_format($amountCents / 100, 2),
                'balance'     => 'LKR ' . number_format($entry->balance_cents / 100, 2),
                'has_receipt' => !empty($entry->attachment_url),
                'status'      => $presented['status'],
                'status_key'  => $presented['status_key'],
                'void_note'   => $presented['void_note'],
                'voidable'    => $presented['voidable'],
            ];
        }

        $money = static fn($v) => 'LKR ' . number_format((float) $v, 2);
        $data = $this->shell(
            'Club Ledger — YouthNexus Pulse',
            'Club Ledger',
            'Fund position of ' . $clubName . '.',
            'club/ledger'
        );
        $data['stats'] = [
            'balance'  => $money($summary['balance']),
            'income'   => $money($summary['income']),
            'expenses' => $money($summary['expenses']),
        ];
        $data['transactions'] = $transactions;
        $data['club_name'] = $clubName;
        $data['can_log'] = ($this->roleKey() === 'treasurer');
        $data['csrf_token'] = $_SESSION['csrf_token'];
        $data['flash'] = $this->pullFlash();

        $this->view('club/ledger', $data);
    }

    /**
     * Treasurer logs a transaction (receipt mandatory).
     */
    public function logTransaction() {
        $this->requireRoles(['treasurer']);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirect('club/ledger');
        }
        if (!$this->verifyCsrf()) {
            $this->setFlash('error', 'Invalid request. Please try again.');
            $this->redirect('club/ledger');
        }

        try {
            $receiptUrl = FinanceReceiptStorage::store($_FILES['receipt'] ?? null);
        } catch (InvalidArgumentException | RuntimeException $e) {
            $this->setFlash('error', $e->getMessage());
            $this->redirect('club/ledger');
        }
        if ($receiptUrl === null) {
            $this->setFlash('error', 'A receipt upload is mandatory.');
            $this->redirect('club/ledger');
        }

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $ledgerModel = $this->model('ClubLedgerModel');
        $ledger = $ledgerModel->ensureClubLedger($clubId);
        try {
            $ledgerModel->createEntry((int) $ledger->ledger_id, (int) $_SESSION['user_id'], [
                'amount'         => $_POST['amount'] ?? 0,
                'type'           => $_POST['type'] ?? '',
                'category'       => trim($_POST['category'] ?? '') !== '' ? trim($_POST['category']) : 'General',
                'description'    => trim($_POST['description'] ?? ''),
                'attachment_url' => $receiptUrl,
                'date'           => trim($_POST['date'] ?? ''),
            ]);
        } catch (InvalidArgumentException | RuntimeException $e) {
            $this->setFlash('error', $e->getMessage());
            $this->redirect('club/ledger');
        }
        $this->setFlash('success', 'Transaction logged and balance recalculated.');
        $this->redirect('club/ledger');
    }

    /**
     * Treasurer requests a void; decided by the division treasurer.
     */
    public function requestVoid() {
        $this->requireRoles(['treasurer']);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirect('club/ledger');
        }
        if (!$this->verifyCsrf()) {
            $this->setFlash('error', 'Invalid request. Please try again.');
            $this->redirect('club/ledger');
        }

        $entryId = (int) ($_POST['entry_id'] ?? 0);
        $reason = substr(trim($_POST['reason'] ?? ''), 0, 500);
        if ($entryId < 1) {
            $this->setFlash('error', 'Invalid entry.');
            $this->redirect('club/ledger');
        }

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $club = $this->model('ClubModel')->findById($clubId);
        $divisionId = (int) ($club->division_id ?? 0);
        $treasurer = $this->model('UserModel')->findDivisionTreasurer($divisionId);
        if (!$treasurer) {
            $this->setFlash('error', 'No division treasurer is assigned to decide void requests.');
            $this->redirect('club/ledger');
        }

        try {
            $this->model('ClubLedgerModel')->requestVoid($clubId, $entryId, (int) $_SESSION['user_id'], (int) $treasurer->user_id, $reason);
        } catch (InvalidArgumentException $e) {
            $this->setFlash('error', $e->getMessage());
            $this->redirect('club/ledger');
        }
        $this->setFlash('success', 'Void request sent to the Divisional Treasurer.');
        $this->redirect('club/ledger');
    }

    /**
     * Treasurer downloads the club ledger as CSV (parity with the divisional
     * ledger export).
     */
    public function exportLedger() {
        $this->requireRoles(['president', 'treasurer']);

        $clubId = (int) ($_SESSION['club_id'] ?? 0);
        $ledgerModel = $this->model('ClubLedgerModel');
        $ledger = $ledgerModel->ensureClubLedger($clubId);
        $entries = $ledgerModel->getEntriesWithBalances((int) $ledger->ledger_id);

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="club-ledger-' . date('Y-m-d') . '.csv"');
        $output = fopen('php://output', 'w');
        fputcsv($output, ['Date', 'Reference', 'Description', 'Category', 'Type', 'Amount (LKR)', 'Balance (LKR)', 'Status', 'Reconciled']);

        foreach ($entries as $entry) {
            $amount = (float) $entry->amount;
            fputcsv($output, [
                CsvSecurity::cell((string) $entry->date),
                CsvSecurity::cell('LGR-' . str_pad((string) $entry->entry_id, 4, '0', STR_PAD_LEFT)),
                CsvSecurity::cell((string) ($entry->description ?? '')),
                CsvSecurity::cell((string) ($entry->category ?? '')),
                CsvSecurity::cell((string) $entry->type),
                number_format($amount, 2, '.', ''),
                number_format($entry->balance_cents / 100, 2, '.', ''),
                CsvSecurity::cell(!empty($entry->has_pending_void) ? 'Void Requested' : (string) $entry->status),
                (int) $entry->reconciled === 1 ? 'Yes' : 'No',
            ]);
        }
        fclose($output);
    }
}
