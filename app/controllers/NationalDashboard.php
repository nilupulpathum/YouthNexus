<?php

class NationalDashboard extends Controller {

    private function requireNYSCAdmin() {
        if (empty($_SESSION['user_id'])) {
            $this->redirect('auth/signin');
        }
        if (($_SESSION['user_role'] ?? '') !== 'NYSCAdministrator') {
            $this->redirect('home');
        }
    }

    public function index() {
        $this->requireNYSCAdmin();

        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        $model = $this->model('NationalDashboardModel');

        $totalYouth        = 0;
        $totalClubs        = 0;
        $totalHours        = 0;
        $totalFunds        = 0;
        $health            = ['Green' => 0, 'Yellow' => 0, 'Red' => 0];
        $pendingApps       = 0;
        $overdueAudits     = 0;
        $unresolvedFlags   = 0;
        $missingReports    = 0;
        $activities        = [];
        $unavailableTables = [];
        $dashboardError    = null;

        try {
            $totalYouth        = $model->getTotalYouth();
            $totalClubs        = $model->getTotalClubs();
            $totalHours        = $model->getTotalVolunteerHours();
            $totalFunds        = $model->getTotalFunds();
            $health            = $model->getHealthDistribution();
            $pendingApps       = $model->getPendingApplications();
            $overdueAudits     = $model->getOverdueAudits();
            $unresolvedFlags   = $model->getUnresolvedFlags();
            $missingReports    = $model->getMissingReports();
            $activities        = $model->getRecentActivity();
            $unavailableTables = $model->getUnavailableTables();
        } catch (PDOException $e) {
            // A missing core table or DB outage should not dump a stack trace.
            $dashboardError = 'Dashboard data could not be loaded. Please try again shortly.';
            error_log('National dashboard query failed: ' . $e->getMessage());
        }

        $this->view('nationaldashboard/index', [
            'title'             => 'National Dashboard — YouthNexus',
            'pageTitle'         => 'Welcome back, Administrator',
            'pageDescription'   => 'National governance overview — all zones, divisions and clubs',
            'currentRoute'      => 'nationaldashboard',
            'userRole'          => 'NYSCAdministrator',
            'userName'          => $_SESSION['user_name'] ?? 'National Admin',
            'userEmail'         => $_SESSION['user_email'] ?? '',
            'totalYouth'        => $totalYouth,
            'totalClubs'        => $totalClubs,
            'totalHours'        => $totalHours,
            'totalFunds'        => $totalFunds,
            'health'            => $health,
            'pendingApps'       => $pendingApps,
            'overdueAudits'     => $overdueAudits,
            'unresolvedFlags'   => $unresolvedFlags,
            'missingReports'    => $missingReports,
            'activities'        => $activities,
            'unavailableTables' => $unavailableTables,
            'dashboardError'    => $dashboardError,
            'csrf_token'        => $_SESSION['csrf_token'],
        ]);
    }
}
