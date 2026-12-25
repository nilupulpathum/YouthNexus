<?php

/**
 * Zonaltreasurer — zonal finance workspace on real tables (D10 fund
 * allocation, D11 audit, D12 assets/ledger/voids).
 *
 * All finance reads and writes hit real tables; no session state.
 *
 * Routes:
 *   zonaltreasurer -> index()  (zonal treasurer only)
 *   zonaltreasurer/allocate -> allocate()
 *   zonaltreasurer/audit -> audit()
 *   zonaltreasurer/assets -> assets()
 *   zonaltreasurer/voids -> voids()
 */
class Zonaltreasurer extends Controller {

    private function requireZonalTreasurer() {
        if (empty($_SESSION['user_id'])) {
            $this->redirect('auth/signin');
        }
        $allowedRoles = ['ZonalTreasurer', 'zonaltreasurer'];
        if (!in_array($_SESSION['user_role'] ?? '', $allowedRoles, true)) {
            $this->redirect('home');
        }
        if ((int) ($_SESSION['zonal_id'] ?? 0) < 1) {
            http_response_code(403);
            exit('Your user account is not assigned to a zone.');
        }
    }

    /**
     * Base view data for the shared shell.
     */
    private function shell($title, $pageTitle, $pageDescription, $currentRoute) {
        $memberName = trim((string) ($_SESSION['user_name'] ?? '')) ?: 'YouthNexus User';
        $headerNotif = ZoneOverview::headerNotifications($this);
        return [
            'title'                   => $title,
            'pageTitle'               => $pageTitle,
            'pageDescription'         => $pageDescription,
            'currentRoute'            => $currentRoute,
            'userRole'                => $_SESSION['user_role'] ?? 'ZonalTreasurer',
            'userName'                => $memberName,
            'userEmail'               => $_SESSION['user_email'] ?? '',
            'userInitials'            => $_SESSION['user_initials'] ?? '',
            'unreadNotificationCount' => $headerNotif['count'],
            'headerNotifications'     => $headerNotif['items'],
        ];
    }

    /**
     * Treasurer overview with the same fund totals as the allocation screen.
     */
    public function index() {
        $this->requireZonalTreasurer();

        $zonalId = (int) ($_SESSION['zonal_id'] ?? 0);
        $data = $this->shell(
            'Zonal Treasurer Overview — YouthNexus Pulse',
            'Zonal Treasurer Overview',
            'Funds, audits and assets of ' . ZoneOverview::zoneName($this, $zonalId) . '.',
            'zonaltreasurer'
        );

        $data['zoneName'] = ZoneOverview::zoneName($this, $zonalId);
        $data['fundStats'] = $this->model('ZoneFundModel')->getStats($zonalId);
        $this->view('zonaltreasurer/index', $data);
    }

    /**
     * Allocate zone funds to own-zone divisions (real FundAllocation rows).
     */
    public function allocate() {
        $this->requireZonalTreasurer();

        $zonalId = (int) ($_SESSION['zonal_id'] ?? 0);
        $data = $this->shell(
            'Allocate Funds — YouthNexus Pulse',
            'Allocate Funds',
            'Distribute zone funds to divisions under ' . ZoneOverview::zoneName($this, $zonalId) . '.',
            'zonaltreasurer/allocate'
        );
        $model = $this->model('ZoneFundModel');
        $filters = $this->fundFilters();
        $_SESSION['zonal_fund_csrf'] = $_SESSION['zonal_fund_csrf'] ?? bin2hex(random_bytes(32));
        $divisions = [];
        foreach ($model->getDivisions($zonalId) as $d) {
            $divisions[] = (object) ['zonal_id' => (int) $d->division_id, 'zonal_name' => $d->division_name, 'province' => '', 'hub_name' => ''];
        }
        $data += [
            'transferRoute' => 'zonaltreasurer', 'listRoute' => 'zonaltreasurer/allocate', 'isZonalMode' => true,
            'transfers' => $model->getTransfers($zonalId, $filters), 'stats' => $model->getStats($zonalId),
            'zones' => $divisions, 'bankAccounts' => $model->getBankAccounts($zonalId),
            'divisionAccounts' => $model->getDivisionRecipientAccounts($zonalId),
            'filters' => $filters, 'nextReference' => $model->generateReferenceNumber(),
            'csrf_token' => $_SESSION['zonal_fund_csrf'],
            'incomingNational' => $model->incomingNationalFunds($zonalId),
            'nationalHistory' => $model->nationalReceiptHistory($zonalId),
            'receiptIssues' => $this->model('DivisionalReceiptModel')->receiptIssues('Fund',$zonalId,true),
            'receiptIssueFlash' => $this->pullTreasurerFlash(),
        ];
        $this->view('zonaltreasurer/allocate', $data);
    }

    private function fundFilters() {
        $filters = [];
        foreach (['search', 'zone_id', 'status', 'quarter'] as $key) {
            $filters[$key] = is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : '';
        }
        foreach (['date_from', 'date_to'] as $key) {
            $value = is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : '';
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            $filters[$key] = ($value !== '' && $parsed && $parsed->format('Y-m-d') === $value) ? $value : '';
        }
        return $filters;
    }

    public function create() {
        $this->requireZonalTreasurer();
        header('Content-Type: application/json');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            echo json_encode(['success' => false, 'error' => 'Use POST to allocate funds.']);
            return;
        }
        if (empty($_SESSION['zonal_fund_csrf']) || !is_string($_POST['csrf_token'] ?? null)
            || !hash_equals($_SESSION['zonal_fund_csrf'], $_POST['csrf_token'])) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Refresh the page before allocating funds.']);
            return;
        }
        // Receipt upload is mandatory (PDF / JPG / PNG, max 5 MB), as at NYSC.
        $receiptFile = $_FILES['receipt'] ?? null;
        if (!is_array($receiptFile) || ($receiptFile['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            http_response_code(422);
            echo json_encode(['success' => false, 'errors' => ['receipt' => 'A receipt upload is mandatory.']]);
            return;
        }
        $receiptUrl = null;
        try {
            foreach ($_POST as $value) {
                if (!is_string($value)) throw new InvalidArgumentException('Invalid form input.');
            }
            $zonalId = (int) ($_SESSION['zonal_id'] ?? 0);
            $model = $this->model('ZoneFundModel');
            $receiptUrl = FinanceReceiptStorage::store($receiptFile);
            if ($receiptUrl === null) {
                throw new InvalidArgumentException('A receipt upload is mandatory.');
            }
            $allocationId = $model->createAllocation($zonalId, (int) $_SESSION['user_id'], [
                'division_id' => $_POST['zone_id'] ?? 0,
                'bank_account_id' => $_POST['bank_account_id'] ?? 0,
                'amount' => str_replace([',', ' '], '', trim($_POST['amount'] ?? '')),
                'transfer_date' => $_POST['transfer_date'] ?? '',
                'reference' => $_POST['reference'] ?? '',
                'purpose' => $_POST['purpose'] ?? '',
                'receipt_url' => $receiptUrl,
            ]);
            $_SESSION['zonal_fund_csrf'] = bin2hex(random_bytes(32));
            $created = $model->find($zonalId, $allocationId);
            echo json_encode(['success' => true, 'transfer_id' => $allocationId,
                'reference' => $created->reference_no ?? ($_POST['reference'] ?? ''),
                'message' => 'Fund allocation authorized successfully. Awaiting verified division receipt.',
                'redirect' => ROOT . '/zonaltreasurer/allocate']);
        } catch (InvalidArgumentException $e) {
            FinanceReceiptStorage::remove($receiptUrl);
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        } catch (RuntimeException $e) {
            FinanceReceiptStorage::remove($receiptUrl);
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        } catch (Throwable $e) {
            FinanceReceiptStorage::remove($receiptUrl);
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'The allocation could not be completed. Please try again.']);
        }
    }

    public function getreference() {
        $this->requireZonalTreasurer();
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'reference' => $this->model('ZoneFundModel')->generateReferenceNumber()]);
    }

    /**
     * Confirm receipt of a National -> Zonal fund disbursement (POST).
     * Zonal mirror of the divisional receiving-side approval flow.
     */
    public function confirmnationalreceipt($id = null) {
        $this->requireZonalTreasurer();

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
            || empty($_SESSION['zonal_fund_csrf'])
            || !is_string($_POST['csrf_token'] ?? null)
            || !hash_equals($_SESSION['zonal_fund_csrf'], $_POST['csrf_token'])) {
            $this->treasurerFlash('error', 'Refresh the page before confirming this receipt.');
            $this->redirect('zonaltreasurer/allocate');
        }

        try {
            $this->model('ZoneFundModel')->confirmNationalReceipt(
                (int) ($_SESSION['zonal_id'] ?? 0),
                (int) $id,
                (int) $_SESSION['user_id'],
                (string) ($_POST['actual_amount'] ?? ''),
                (string) ($_POST['receipt_reference'] ?? '')
            );
            $_SESSION['zonal_fund_csrf'] = bin2hex(random_bytes(32));
            $this->treasurerFlash('success', 'Fund receipt confirmed. The zonal ledger has been credited.');
        } catch (Throwable $e) {
            $this->treasurerFlash('error', $e->getMessage());
        }

        $this->redirect('zonaltreasurer/allocate');
    }

    /**
     * Verified recipient account for a division in this zone (AJAX for the
     * allocate modal; the shared fundtransfer.js passes the division id as
     * zone_id for zonal mode, mirroring the NYSC getzonalaccount shape).
     */
    public function getzonalaccount() {
        $this->requireZonalTreasurer();
        $divisionId = (int) ($_GET['zone_id'] ?? 0);
        $zonalId = (int) ($_SESSION['zonal_id'] ?? 0);
        $acc = $this->model('ZoneFundModel')->getVerifiedAccountForDivision($zonalId, $divisionId);

        header('Content-Type: application/json');
        if (!$acc) {
            echo json_encode([
                'success' => true,
                'found' => false,
                'message' => 'No verified bank account registered for this division',
            ]);
            return;
        }

        $clean = preg_replace('/[^\d]/', '', (string) $acc->account_number);
        $masked = strlen($clean) >= 4 ? '****-' . substr($clean, -4) : '****-' . substr((string) $acc->account_number, -4);

        echo json_encode([
            'success' => true,
            'found' => true,
            'account' => [
                'bank_account_id' => (int) $acc->bank_account_id,
                'bank_name' => $acc->bank_name,
                'branch_name' => $acc->branch_name,
                'account_number' => $acc->account_number,
                'masked_account' => $masked,
                'account_label' => $acc->account_label,
                'status' => $acc->status,
                'zone_name' => $acc->division_name,
            ],
        ]);
    }

    /** Transfer details as JSON, scoped to this zone (NYSC details parity). */
    public function details($id = null) {
        $this->requireZonalTreasurer();
        $zonalId = (int) ($_SESSION['zonal_id'] ?? 0);
        $transfer = $this->model('ZoneFundModel')->find($zonalId, (int) $id);
        header('Content-Type: application/json');
        if (!$transfer) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Transfer record not found in your zone.']);
            return;
        }
        echo json_encode([
            'success' => true,
            'transfer' => [
                'id' => (int) $transfer->allocation_id,
                'ref' => $transfer->reference_no,
                'status' => $transfer->status,
                'amount' => number_format((float) $transfer->amount, 2),
                'amount_raw' => (float) $transfer->amount,
                'datetime' => date('Y-m-d - h:i A', strtotime($transfer->created_at)),
                'date' => date('F j, Y', strtotime($transfer->transfer_date)),
                'zone' => $transfer->target_zone_name,
                'zone_name' => $transfer->target_zone_name,
                'sender_bank' => $transfer->source_bank_name ?? 'Bank of Ceylon',
                'sender_branch' => $transfer->source_branch_name ?? 'Colombo Fort (001)',
                'sender_account' => $transfer->source_account_number ?? '8620-0012-3456-7890',
                'sender_account_label' => $transfer->source_account_label ?? 'Zonal Operational Fund',
                'recipient_bank' => $transfer->recipient_bank_name ?? '—',
                'recipient_branch' => $transfer->recipient_branch_name ?? '—',
                'recipient_account' => $transfer->recipient_account_number ?? '—',
                'recipient_account_label' => $transfer->recipient_account_label ?? 'Divisional Treasury Fund',
                'bank' => $transfer->recipient_bank_name ?? $transfer->bank_name ?? '—',
                'branch' => $transfer->recipient_branch_name ?? $transfer->branch_name ?? '—',
                'account' => $transfer->recipient_account_number ?? $transfer->account_number ?? '—',
                'account_label' => $transfer->recipient_account_label ?? $transfer->bank_account_name ?? 'Divisional Treasury Fund',
                'authorized' => $transfer->authorized_by_name ? $transfer->authorized_by_name . ' (' . ($transfer->authorizer_role ?? 'Zonal Treasurer') . ')' : 'Zonal Treasurer',
                'purpose' => $transfer->purpose_description,
                'subtitle' => 'Fund disbursement for ' . ($transfer->target_zone_name ?? 'Division'),
                'receipt_url' => $transfer->receipt_url ?? null,
            ],
        ]);
    }

    /** Serve the receipt uploaded with this zone's allocation. */
    public function downloadreceipt($id = null) {
        $this->requireZonalTreasurer();
        $zonalId = (int) ($_SESSION['zonal_id'] ?? 0);
        $transfer = $this->model('ZoneFundModel')->find($zonalId, (int) $id);
        if (!$transfer) {
            http_response_code(404);
            exit('Transfer not found in your zone.');
        }
        $path = FinanceReceiptStorage::resolvePath($transfer->receipt_url ?? null);
        if (!$path) {
            http_response_code(404);
            exit('The receipt was not found.');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
            http_response_code(415);
            exit('The receipt file type is not supported.');
        }
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        header('Content-Type: ' . $mime);
        header('Content-Disposition: inline; filename="allocation-' . (int) $id . '.' . $extension . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, no-store, max-age=0');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    public function exportledger() {
        $this->requireZonalTreasurer();
        $zonalId = (int) ($_SESSION['zonal_id'] ?? 0);
        $zone = $this->model('ZoneFundModel')->getZone($zonalId);
        $zoneName = preg_replace('/[^A-Za-z0-9]+/', '_', $zone->zonal_name ?? 'Zone');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $zoneName . '_Division_Transfers.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Reference', 'Division', 'Date', 'Amount (LKR)', 'Status', 'Purpose']);
        foreach ($this->model('ZoneFundModel')->getTransfers($zonalId, $this->fundFilters()) as $t) {
            $purpose = preg_match('/^[=+@\-\t\r\n]/', $t->purpose_description) ? "'" . $t->purpose_description : $t->purpose_description;
            fputcsv($out, [$t->reference_no, $t->target_zone_name, $t->transfer_date, number_format($t->amount, 2, '.', ''), $t->status, $purpose]);
        }
        fclose($out);
    }

    public function receipt($id = null) {
        $this->requireZonalTreasurer();
        $transfer = $this->model('ZoneFundModel')->find((int) ($_SESSION['zonal_id'] ?? 0), (int) $id);
        if (!$transfer) {
            http_response_code(404);
            echo 'Transfer not found in your zone.';
            return;
        }
        $this->view('zonaltreasurer/receipt', ['transfer' => $transfer, 'isZonalMode' => true,
            'receiptSubtitle' => ($transfer->from_zone_name ?? 'Zone') . ' - division allocation']);
    }

    private function auditCsrf() {
        $_SESSION['zonal_audit_csrf'] = $_SESSION['zonal_audit_csrf'] ?? bin2hex(random_bytes(32));
        return $_SESSION['zonal_audit_csrf'];
    }

    private function auditPost() {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($_POST['csrf_token'] ?? null)
            || !hash_equals($this->auditCsrf(), $_POST['csrf_token'])) {
            $this->auditFlash('error', 'Refresh the audit page before submitting this action.');
            $this->redirect('zonaltreasurer/audit');
        }
    }

    /**
     * Audit own-zone divisional finance. NYSC retains final sign-off and locks.
     */
    public function audit() {
        $this->requireZonalTreasurer();
        $zonalId = (int) ($_SESSION['zonal_id'] ?? 0);
        $model = $this->model('ZoneAuditModel');
        $year = (int) ($_GET['year'] ?? date('Y'));
        if ($year < 2000 || $year > (int) date('Y') + 1) {
            $year = (int) date('Y');
        }
        $reports = $model->getDivisionReports($zonalId, $year);
        $years = $model->getDivisionReportYears($zonalId);
        if (!in_array($year, $years, true)) {
            $years[] = $year;
            rsort($years);
        }
        $income = array_sum(array_column($reports, 'income'));
        $expenses = array_sum(array_column($reports, 'expenses'));
        $divisionId = (int) ($_GET['division_id'] ?? 0);
        $divisionDetail = $divisionId > 0 ? $model->getDivisionLedgerDetail($zonalId, $divisionId, $year) : null;

        $flags = [];
        foreach ($model->getZoneFlags($zonalId) as $f) {
            $flags[] = $this->mapFlag($f);
        }
        $unresolved = array_values(array_filter($flags, static fn($flag) => !in_array($flag['status'], ['Resolved', 'Escalated to NYSC'], true)));
        $data = $this->shell(
            'Audit Finance — YouthNexus Pulse',
            'Audit Finance',
            'Review own-zone divisional finance and escalate material issues to NYSC.',
            'zonaltreasurer/audit'
        );
        $divisionNames = array_map(
            static fn($d) => $d->division_name,
            $this->model('ZoneMonitorModel')->getDivisions($zonalId)
        );
        $data += ['reports' => $reports, 'flags' => $flags, 'income' => $income, 'expenses' => $expenses,
            'unresolvedCount' => count($unresolved), 'reviewReady' => empty($unresolved), 'csrf_token' => $this->auditCsrf(),
            'flash' => $this->pullAuditFlash(), 'zoneName' => ZoneOverview::zoneName($this, $zonalId),
            'divisionNames' => $divisionNames, 'year' => $year, 'years' => $years,
            'divisionDetail' => $divisionDetail];
        $this->view('zonaltreasurer/audit', $data);
    }

    private function mapFlag($f): array {
        if (!empty($f->escalated_at)) {
            $status = 'Escalated to NYSC';
        } elseif (($f->status ?? '') === 'ClarificationRequested') {
            $status = 'Clarification requested';
        } else {
            $status = $f->status ?? 'Open';
        }
        $typeLabels = ['MissingReceipt' => 'Missing receipt', 'FundHoarding' => 'Fund hoarding', 'HighVoidRate' => 'High void rate'];
        return [
            'id' => 'RF-' . (int) $f->red_flag_id,
            'flag_id' => (int) $f->red_flag_id,
            'division' => $f->division_name ?? '—',
            'type' => $typeLabels[$f->flag_type] ?? $f->flag_type,
            'type_key' => (string) ($f->flag_type ?? ''),
            'reference' => $f->reference ?? '—',
            'amount' => (float) ($f->amount ?? 0),
            'reason' => $f->description ?? '',
            'status' => $status,
            'note' => $f->note ?? '',
        ];
    }

    private function pullAuditFlash(): ?array {
        $flash = $_SESSION['zonal_audit_flash'] ?? null;
        unset($_SESSION['zonal_audit_flash']);
        return is_array($flash) ? $flash : null;
    }

    private function auditFlash(string $type, string $message): void {
        $_SESSION['zonal_audit_flash'] = ['type' => $type, 'message' => $message];
    }

    public function flag() {
        $this->requireZonalTreasurer(); $this->auditPost();
        $zonalId = (int) ($_SESSION['zonal_id'] ?? 0);
        $divisionId = (int) ($_POST['division_id'] ?? 0);
        $type = trim((string)($_POST['type'] ?? ''));
        $reference = trim((string)($_POST['reference'] ?? ''));
        $reason = trim((string)($_POST['reason'] ?? ''));
        $amount = (float)str_replace(',', '', (string)($_POST['amount'] ?? ''));
        try {
            $flagId = $this->model('ZoneAuditModel')->raiseFlag($zonalId, (int) $_SESSION['user_id'], $divisionId, $type, $reference, $amount, $reason);
        } catch (InvalidArgumentException | RuntimeException $e) {
            $this->auditFlash('error', $e->getMessage());
            $this->redirect('zonaltreasurer/audit');
        }
        $this->auditFlash('success', "Discrepancy flagged for divisional finance review (RF-{$flagId}).");
        $this->redirect('zonaltreasurer/audit');
    }

    public function clarify() {
        $this->requireZonalTreasurer(); $this->auditPost();
        $id = (int) ($_POST['flag_id'] ?? 0);
        $query = trim((string)($_POST['query'] ?? ''));
        try {
            $this->model('ZoneAuditModel')->clarifyFlag((int) ($_SESSION['zonal_id'] ?? 0), $id, (int) $_SESSION['user_id'], $query);
        } catch (InvalidArgumentException | RuntimeException $e) {
            $this->auditFlash('error', $e->getMessage());
            $this->redirect('zonaltreasurer/audit');
        }
        $this->auditFlash('success', 'Clarification requested from the Divisional Treasurer; the Divisional Coordinator is notified.');
        $this->redirect('zonaltreasurer/audit');
    }

    public function resolve() {
        $this->requireZonalTreasurer(); $this->auditPost();
        $id = (int) ($_POST['flag_id'] ?? 0);
        $note = trim((string)($_POST['resolution_note'] ?? ''));
        try {
            $this->model('ZoneAuditModel')->resolveFlag((int) ($_SESSION['zonal_id'] ?? 0), $id, (int) $_SESSION['user_id'], $note);
        } catch (InvalidArgumentException | RuntimeException $e) {
            $this->auditFlash('error', $e->getMessage());
            $this->redirect('zonaltreasurer/audit');
        }
        $this->auditFlash('success', 'Flag resolved in the zonal review. This is not NYSC final sign-off.');
        $this->redirect('zonaltreasurer/audit');
    }

    public function escalate() {
        $this->requireZonalTreasurer(); $this->auditPost();
        $id = (int) ($_POST['flag_id'] ?? 0);
        $note = trim((string)($_POST['escalation_reason'] ?? ''));
        try {
            $this->model('ZoneAuditModel')->escalateFlag((int) ($_SESSION['zonal_id'] ?? 0), $id, (int) $_SESSION['user_id'], $note);
        } catch (InvalidArgumentException | RuntimeException $e) {
            $this->auditFlash('error', $e->getMessage());
            $this->redirect('zonaltreasurer/audit');
        }
        $this->auditFlash('success', 'Flag escalated to NYSC for final authority.');
        $this->redirect('zonaltreasurer/audit');
    }

    public function exportaudit() {
        $this->requireZonalTreasurer();
        $zonalId = (int) ($_SESSION['zonal_id'] ?? 0);
        $model = $this->model('ZoneAuditModel');
        $zone = $model->getZone($zonalId);
        $zoneName = preg_replace('/[^A-Za-z0-9]+/', '_', $zone->zonal_name ?? 'Zone');
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $zoneName . '_Audit_Summary.csv"');
        $out = fopen('php://output', 'w'); fputcsv($out, ['Flag', 'Division', 'Type', 'Reference', 'Amount (LKR)', 'Status', 'Reason / latest note']);
        foreach ($model->getZoneFlags($zonalId) as $f) {
            $m = $this->mapFlag($f);
            fputcsv($out, [$m['id'], $m['division'], $m['type'], $m['reference'], number_format($m['amount'], 2, '.', ''), $m['status'], $m['note'] ?: $m['reason']]);
        }
        fclose($out);
    }

    private function zonalCsrf() {
        $_SESSION['zonal_treasurer_csrf'] = $_SESSION['zonal_treasurer_csrf'] ?? bin2hex(random_bytes(32));
        return $_SESSION['zonal_treasurer_csrf'];
    }

    private function treasurerFlash(string $type, string $message): void {
        $_SESSION['zonal_treasurer_flash'] = ['type' => $type, 'message' => $message];
    }

    private function pullTreasurerFlash(): ?array {
        $flash = $_SESSION['zonal_treasurer_flash'] ?? null;
        unset($_SESSION['zonal_treasurer_flash']);
        return is_array($flash) ? $flash : null;
    }

    private function validZonalPost($redirect) {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($_POST['csrf_token'] ?? null)
            || !hash_equals($this->zonalCsrf(), $_POST['csrf_token'])) {
            $this->treasurerFlash('error', 'Refresh the page before submitting this action.');
            $this->redirect($redirect);
        }
    }

    /**
     * Manage zonal-owned inventory and custodians. This is not asset verification.
     */
    public function assets() {
        $this->requireZonalTreasurer();
        $zonalId = (int) ($_SESSION['zonal_id'] ?? 0);
        $model = $this->model('ZoneTreasuryModel');

        $category = trim((string)($_GET['category'] ?? ''));
        $status = trim((string)($_GET['status'] ?? ''));
        $search = strtolower(trim((string)($_GET['search'] ?? '')));

        $assets = [];
        foreach ($model->getInventory($zonalId) as $s) {
            $threshold = (int) ($s->zonal_required_threshold ?? 0);
            $lowStock = $threshold > 0 && (int) $s->quantity < $threshold;
            $assets[] = [
                'id' => (int) $s->catalog_item_id,
                'name' => $s->item_name ?? '',
                'category' => $s->category ?? '',
                'sku' => $s->sku ?? '',
                'quantity' => (int) $s->quantity,
                'threshold' => $threshold,
                'low_stock' => $lowStock,
                'unit' => $s->unit ?? '',
                'status' => $lowStock ? 'Low stock' : 'Available',
                'status_key' => $lowStock ? 'low-stock' : 'available',
            ];
        }
        $visible = array_values(array_filter($assets, static function ($asset) use ($category, $status, $search) {
            return ($category === '' || $asset['category'] === $category)
                && ($status === '' || $asset['status_key'] === $status)
                && ($search === '' || str_contains(strtolower($asset['name'] . ' ' . $asset['sku']), $search));
        }));

        $catalog = $model->getCatalog();
        $categories = [];
        foreach ($catalog as $item) {
            $categories[$item->category] = true;
        }
        $divisions = [];
        foreach ($model->getDivisions($zonalId) as $d) {
            $divisions[] = $d->division_name;
        }
        $custodians = ['Zone Store'];
        foreach ($divisions as $divisionName) {
            $custodians[] = $divisionName;
        }

        $data = $this->shell(
            'Zonal Assets — YouthNexus Pulse',
            'Zonal Assets',
            'Manage zonal assets and custodians.',
            'zonaltreasurer/assets'
        );
        $summary = $model->getAssetSummary($zonalId);
        $incoming = $model->getIncomingTransfers($zonalId, 100);
        $pendingIncoming = 0;
        foreach ($incoming as $transfer) {
            if ($transfer->status === 'Pending') {
                $pendingIncoming++;
            }
        }
        $data += ['assets' => $visible, 'categories' => array_keys($categories), 'category' => $category, 'status' => $status, 'search' => $search,
            'stats' => ['units' => $summary['units'], 'items' => $summary['items'], 'incoming_pending' => $pendingIncoming],
            'catalog' => $catalog, 'custodians' => $custodians, 'divisions' => $divisions,
            'dispatchDivisions' => $model->getDivisions($zonalId),
            'divisionRequests' => $this->model('DivisionalReceiptModel')->pendingRequests($zonalId),
            'receiptIssues' => $this->model('DivisionalReceiptModel')->receiptIssues('Asset',$zonalId,true),
            'outgoingDispatches' => $this->model('DivisionalReceiptModel')->zoneDispatches($zonalId),
            'incomingTransfers' => $incoming,
            'csrf_token' => $this->zonalCsrf(), 'flash' => $this->pullTreasurerFlash(),
            'zoneName' => ZoneOverview::zoneName($this, $zonalId)];
        $this->view('zonaltreasurer/assets', $data);
    }

    public function addasset() {
        $this->requireZonalTreasurer(); $this->validZonalPost('zonaltreasurer/assets');
        $itemId = (int) ($_POST['catalog_item_id'] ?? 0);
        $quantity = (int) ($_POST['quantity'] ?? 0);
        $note = substr(trim((string)($_POST['note'] ?? '')), 0, 500);
        try {
            $this->model('ZoneTreasuryModel')->addStock((int) ($_SESSION['zonal_id'] ?? 0), $itemId, $quantity, (int) $_SESSION['user_id'], $note);
        } catch (InvalidArgumentException $e) {
            $this->treasurerFlash('error', $e->getMessage());
            $this->redirect('zonaltreasurer/assets');
        }
        $this->treasurerFlash('success', 'Stock recorded in the zonal inventory.');
        $this->redirect('zonaltreasurer/assets');
    }

    public function respondreceiptissue($id = null) {
        $this->requireZonalTreasurer(); $this->validZonalPost('zonaltreasurer/assets');
        try { $this->model('DivisionalReceiptModel')->progressReceiptIssue('Asset',(int)$_SESSION['zonal_id'],(int)$id,(int)$_SESSION['user_id'],true,($_POST['notes'] ?? '')); $this->treasurerFlash('success','Response sent. The division must verify and resolve the issue.'); }
        catch (Throwable $e) { $this->treasurerFlash('error','Unable to respond to this receipt issue.'); }
        $this->redirect('zonaltreasurer/assets');
    }
    public function respondfundreceiptissue($id = null) {
        $this->requireZonalTreasurer();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || empty($_SESSION['zonal_fund_csrf']) || !is_string($_POST['csrf_token'] ?? null) || !hash_equals($_SESSION['zonal_fund_csrf'],$_POST['csrf_token'])) $this->redirect('zonaltreasurer/allocate');
        try { $this->model('DivisionalReceiptModel')->progressReceiptIssue('Fund',(int)$_SESSION['zonal_id'],(int)$id,(int)$_SESSION['user_id'],true,($_POST['notes'] ?? '')); $this->treasurerFlash('success','Response sent. The division must verify and resolve the issue.'); }
        catch (Throwable $e) { $this->treasurerFlash('error','Unable to respond to the fund receipt issue.'); }
        $this->redirect('zonaltreasurer/allocate');
    }

    private function dispatchQuantity($value): int {
        if (!is_string($value) || !preg_match('/^[0-9]+$/D',$value) || (float)$value>2147483647 || (int)$value<1) throw new InvalidArgumentException('Dispatch quantity must be a positive whole number.');
        return (int)$value;
    }

    public function dispatchasset() {
        $this->requireZonalTreasurer(); $this->validZonalPost('zonaltreasurer/assets');
        try {
            foreach (['division_id', 'catalog_item_id', 'quantity', 'notes', 'request_id'] as $field) {
                if (isset($_POST[$field]) && !is_string($_POST[$field])) throw new InvalidArgumentException('Invalid dispatch input.');
            }
            $this->model('DivisionalReceiptModel')->dispatchAsset(
                (int)$_SESSION['zonal_id'], (int)($_POST['division_id'] ?? 0),
                (int)($_POST['catalog_item_id'] ?? 0), $this->dispatchQuantity($_POST['quantity'] ?? null),
                (int)$_SESSION['user_id'], substr(trim((string)($_POST['notes'] ?? '')), 0, 500),
                (int)($_POST['request_id'] ?? 0)
            );
            $this->treasurerFlash('success', 'Assets transferred. Divisional inventory updated.');
        } catch (Throwable $e) {
            error_log('Asset dispatch failed: ' . $e->getMessage());
            $this->treasurerFlash('error', 'Dispatch could not be saved. Check stock, division and request status.');
        }
        $this->redirect('zonaltreasurer/assets');
    }

    public function rejectrequest() {
        $this->requireZonalTreasurer(); $this->validZonalPost('zonaltreasurer/assets');
        try {
            $this->model('ZoneTreasuryModel')->rejectDivisionRequest(
                (int)$_SESSION['zonal_id'], (int)($_POST['request_id'] ?? 0),
                (int)$_SESSION['user_id'], (string)($_POST['remarks'] ?? '')
            );
            $this->treasurerFlash('success', 'The division request was rejected with your remarks.');
        } catch (InvalidArgumentException $e) {
            $this->treasurerFlash('error', $e->getMessage());
        } catch (Throwable $e) {
            error_log('Asset request rejection failed: ' . $e->getMessage());
            $this->treasurerFlash('error', 'The request could not be rejected. It may no longer be pending.');
        }
        $this->redirect('zonaltreasurer/assets');
    }

    public function transferasset() {
        $this->requireZonalTreasurer(); $this->validZonalPost('zonaltreasurer/assets');
        $itemId = (int) ($_POST['catalog_item_id'] ?? 0);
        $custodian = trim((string)($_POST['custodian'] ?? ''));
        $note = substr(trim((string)($_POST['note'] ?? '')), 0, 500);
        try {
            $this->model('ZoneTreasuryModel')->transferCustody((int) ($_SESSION['zonal_id'] ?? 0), $itemId, $custodian, $note, (int) $_SESSION['user_id']);
        } catch (InvalidArgumentException $e) {
            $this->treasurerFlash('error', $e->getMessage());
            $this->redirect('zonaltreasurer/assets');
        }
        $this->treasurerFlash('success', 'Custody transfer recorded for the zonal asset.');
        $this->redirect('zonaltreasurer/assets');
    }

    public function decideincoming($id = null) {
        $this->requireZonalTreasurer();
        $this->validZonalPost('zonaltreasurer/assets');

        $transferId = (int) $id;
        $decision = (string) ($_POST['decision'] ?? '');
        $remarks = trim((string) ($_POST['remarks'] ?? ''));

        if ($transferId < 1 || !in_array($decision, ['approve', 'reject'], true)
            || ($decision === 'reject' && strlen($remarks) < 5)) {
            $this->treasurerFlash('error', 'Select a decision and provide remarks (at least 5 characters) when rejecting.');
            $this->redirect('zonaltreasurer/assets');
        }

        try {
            $this->model('ZoneTreasuryModel')->decideIncomingTransfer(
                (int) ($_SESSION['zonal_id'] ?? 0),
                $transferId,
                (int) $_SESSION['user_id'],
                $decision,
                $remarks
            );
        } catch (InvalidArgumentException | RuntimeException $e) {
            $this->treasurerFlash('error', $e->getMessage());
            $this->redirect('zonaltreasurer/assets');
        }

        $this->treasurerFlash('success', $decision === 'approve'
            ? 'The incoming dispatch was accepted and added to the zonal inventory.'
            : 'The incoming dispatch was rejected and the stock was returned to national.');
        $this->redirect('zonaltreasurer/assets');
    }

    public function requestnational() {
        $this->requireZonalTreasurer();
        $this->validZonalPost('zonaltreasurer/assets');

        try {
            $this->model('ZoneTreasuryModel')->requestFromNational(
                (int) ($_SESSION['zonal_id'] ?? 0),
                (int) ($_POST['catalog_item_id'] ?? 0),
                (int) ($_POST['quantity'] ?? 0),
                (int) $_SESSION['user_id'],
                trim((string) ($_POST['reason'] ?? ''))
            );
        } catch (InvalidArgumentException | RuntimeException $e) {
            $this->treasurerFlash('error', $e->getMessage());
            $this->redirect('zonaltreasurer/assets');
        }

        $this->treasurerFlash('success', 'The asset request was sent to the national warehouse.');
        $this->redirect('zonaltreasurer/assets');
    }

    public function editasset() {
        $this->requireZonalTreasurer(); $this->validZonalPost('zonaltreasurer/assets');
        $itemId = (int) ($_POST['catalog_item_id'] ?? 0);
        $quantity = (int) ($_POST['quantity'] ?? 0);
        $note = substr(trim((string)($_POST['note'] ?? '')), 0, 500);
        try {
            $this->model('ZoneTreasuryModel')->updateStock((int) ($_SESSION['zonal_id'] ?? 0), $itemId, $quantity, (int) $_SESSION['user_id'], $note);
        } catch (InvalidArgumentException $e) {
            $this->treasurerFlash('error', $e->getMessage());
            $this->redirect('zonaltreasurer/assets');
        } catch (Throwable $e) {
            error_log('Stock correction failed: ' . $e->getMessage());
            $this->treasurerFlash('error', 'The stock correction could not be saved.');
            $this->redirect('zonaltreasurer/assets');
        }
        $this->treasurerFlash('success', 'Stock corrected in the zonal inventory.');
        $this->redirect('zonaltreasurer/assets');
    }

    public function deleteasset() {
        $this->requireZonalTreasurer(); $this->validZonalPost('zonaltreasurer/assets');
        $itemId = (int) ($_POST['catalog_item_id'] ?? 0);
        $note = substr(trim((string)($_POST['note'] ?? '')), 0, 500);
        try {
            $result = $this->model('ZoneTreasuryModel')->deleteStock((int) ($_SESSION['zonal_id'] ?? 0), $itemId, (int) $_SESSION['user_id'], $note);
        } catch (Throwable $e) {
            error_log('Stock deletion failed: ' . $e->getMessage());
            $this->treasurerFlash('error', 'The stock record could not be deleted.');
            $this->redirect('zonaltreasurer/assets');
        }
        if (!$result['deleted']) {
            $this->treasurerFlash('error', 'This stock record cannot be deleted yet: ' . implode(' ', $result['blockers']));
            $this->redirect('zonaltreasurer/assets');
        }
        $this->treasurerFlash('success', 'Stock record removed from the zonal inventory.');
        $this->redirect('zonaltreasurer/assets');
    }

    public function exportassets() {
        $this->requireZonalTreasurer();
        $zonalId = (int) ($_SESSION['zonal_id'] ?? 0);
        $zone = $this->model('ZoneFundModel')->getZone($zonalId);
        $zoneName = preg_replace('/[^A-Za-z0-9]+/', '_', $zone->zonal_name ?? 'Zone');
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $zoneName . '_Assets.csv"');
        $out = fopen('php://output', 'w'); fputcsv($out, ['Asset', 'Category', 'SKU', 'Quantity', 'Unit', 'Status']);
        foreach ($this->model('ZoneTreasuryModel')->getInventory($zonalId) as $s) {
            fputcsv($out, [$s->item_name, $s->category, $s->sku, $s->quantity, $s->unit, 'Available']);
        }
        fclose($out);
    }

    /**
     * Zone income and expenses with a running balance (D12: real ledger).
     */
    public function ledger() {
        $this->requireZonalTreasurer();
        $zonalId = (int) ($_SESSION['zonal_id'] ?? 0);
        $model = $this->model('ZoneTreasuryModel');
        $ledger = $model->ensureZoneLedger($zonalId);
        $summary = $model->getLedgerSummary((int) $ledger->ledger_id);

        $running = 0.0;
        $entries = [];
        foreach ($model->getLedgerEntries((int) $ledger->ledger_id) as $entry) {
            $amount = (float) $entry->amount;
            $running += $entry->type === 'Income' ? $amount : -$amount;
            $ts = strtotime((string) $entry->date);
            $entries[] = [
                'id' => (int) $entry->entry_id,
                'date' => $ts ? date('M d, Y', $ts) : '—',
                'description' => $entry->description ?? '',
                'type' => $entry->type ?? '',
                'type_key' => strtolower($entry->type ?? ''),
                'amount' => $amount,
                'balance' => $running,
                'has_receipt' => !empty($entry->attachment_url),
                'status' => $entry->status ?? '',
                'status_key' => strtolower($entry->status ?? ''),
            ];
        }
        $entries = array_reverse($entries);

        $data = $this->shell(
            'Zonal Ledger — YouthNexus Pulse',
            'Zonal Ledger',
            'Record zone income and expenses with a running balance.',
            'zonaltreasurer/ledger'
        );
        $data += ['entries' => $entries, 'balance' => $summary['balance'],
            'income' => $summary['income'], 'expenses' => $summary['expenses'],
            'csrf_token' => $this->zonalCsrf(), 'flash' => $this->pullTreasurerFlash(),
            'zoneName' => ZoneOverview::zoneName($this, $zonalId)];
        $this->view('zonaltreasurer/ledger', $data);
    }

    public function logtransaction() {
        $this->requireZonalTreasurer(); $this->validZonalPost('zonaltreasurer/ledger');
        $zonalId = (int) ($_SESSION['zonal_id'] ?? 0);
        $model = $this->model('ZoneTreasuryModel');

        try {
            $receiptUrl = FinanceReceiptStorage::store($_FILES['receipt'] ?? null);
        } catch (InvalidArgumentException | RuntimeException $e) {
            $this->treasurerFlash('error', $e->getMessage());
            $this->redirect('zonaltreasurer/ledger');
        }
        if ($receiptUrl === null) {
            $this->treasurerFlash('error', 'A receipt upload is mandatory.');
            $this->redirect('zonaltreasurer/ledger');
        }

        $ledger = $model->ensureZoneLedger($zonalId);
        try {
            $model->logTransaction((int) $ledger->ledger_id, (int) $_SESSION['user_id'], [
                'amount' => $_POST['amount'] ?? 0,
                'type' => $_POST['type'] ?? '',
                'category' => trim($_POST['category'] ?? '') !== '' ? trim($_POST['category']) : 'General',
                'description' => trim($_POST['description'] ?? ''),
                'attachment_url' => $receiptUrl,
                'date' => trim($_POST['transaction_date'] ?? ''),
            ]);
        } catch (InvalidArgumentException | RuntimeException $e) {
            $this->treasurerFlash('error', $e->getMessage());
            $this->redirect('zonaltreasurer/ledger');
        }
        $this->treasurerFlash('success', 'Zonal transaction recorded.');
        $this->redirect('zonaltreasurer/ledger');
    }

    public function exportzonalledger() {
        $this->requireZonalTreasurer();
        $zonalId = (int) ($_SESSION['zonal_id'] ?? 0);
        $model = $this->model('ZoneTreasuryModel');
        $zone = $this->model('ZoneFundModel')->getZone($zonalId);
        $zoneName = preg_replace('/[^A-Za-z0-9]+/', '_', $zone->zonal_name ?? 'Zone');
        $ledger = $model->ensureZoneLedger($zonalId);
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $zoneName . '_Ledger.csv"');
        $out = fopen('php://output', 'w'); fputcsv($out, ['Entry', 'Date', 'Description', 'Type', 'Amount (LKR)', 'Status']);
        foreach ($model->getLedgerEntries((int) $ledger->ledger_id) as $entry) {
            fputcsv($out, [$entry->entry_id, $entry->date, $entry->description, $entry->type, number_format($entry->amount, 2, '.', ''), $entry->status]);
        }
        fclose($out);
    }

    /**
     * Review DivisionToZonal void requests within the zone (D12).
     */
    public function voids() {
        $this->requireZonalTreasurer();
        $zonalId = (int) ($_SESSION['zonal_id'] ?? 0);
        $model = $this->model('ZoneTreasuryModel');
        $status = trim((string)($_GET['status'] ?? 'Pending'));
        if (!in_array($status, ['Pending', 'Approved', 'Rejected', ''], true)) $status = 'Pending';
        $search = strtolower(trim((string)($_GET['search'] ?? '')));

        $requests = [];
        foreach ($model->getVoidRequests($zonalId) as $r) {
            $ts = strtotime((string) $r->requested_at);
            $requests[] = [
                'id' => (int) $r->void_request_id,
                'division' => $r->division ?? '',
                'reference' => $r->reference ?? '',
                'description' => $r->description ?? '',
                'amount' => (float) $r->amount,
                'requested_on' => $ts ? date('M d, Y', $ts) : '—',
                'reason' => $r->reason ?? '',
                'status' => $r->status ?? '',
                'remark' => $r->remarks ?? '',
                'requester' => $r->requester_name ?? '',
            ];
        }
        $visible = array_values(array_filter($requests, static function ($request) use ($status, $search) {
            return ($status === '' || $request['status'] === $status)
                && ($search === '' || str_contains(strtolower($request['division'] . ' ' . $request['reference'] . ' ' . $request['description']), $search));
        }));
        $data = $this->shell(
            'Void Requests — YouthNexus Pulse',
            'Void Requests',
            'Review division void requests within the zone.',
            'zonaltreasurer/voids'
        );
        $data += ['requests' => $visible, 'status' => $status, 'search' => $search,
            'pendingCount' => count(array_filter($requests, static fn($request) => $request['status'] === 'Pending')),
            'divisionCount' => count($model->getDivisions($zonalId)),
            'csrf_token' => $this->zonalCsrf(), 'flash' => $this->pullTreasurerFlash(),
            'zoneName' => ZoneOverview::zoneName($this, $zonalId)];
        $this->view('zonaltreasurer/voids', $data);
    }

    private function decideVoid($decision) {
        $this->requireZonalTreasurer(); $this->validZonalPost('zonaltreasurer/voids');
        $id = (int) ($_POST['void_id'] ?? 0); $remark = trim((string)($_POST['remark'] ?? ''));
        try {
            $this->model('ZoneTreasuryModel')->decideVoid((int) ($_SESSION['zonal_id'] ?? 0), $id, (int) $_SESSION['user_id'], $decision, $remark);
        } catch (InvalidArgumentException | RuntimeException $e) {
            $this->treasurerFlash('error', $e->getMessage());
            $this->redirect('zonaltreasurer/voids');
        }
        $this->treasurerFlash('success', 'Void request ' . strtolower($decision === 'approve' ? 'approved' : 'rejected') . ' and the division has been notified.');
        $this->redirect('zonaltreasurer/voids');
    }

    public function approvevoid() { $this->decideVoid('approve'); }

    public function rejectvoid() { $this->decideVoid('reject'); }

    public function exportvoids() {
        $this->requireZonalTreasurer();
        $zonalId = (int) ($_SESSION['zonal_id'] ?? 0);
        $model = $this->model('ZoneTreasuryModel');
        $zone = $this->model('ZoneFundModel')->getZone($zonalId);
        $zoneName = preg_replace('/[^A-Za-z0-9]+/', '_', $zone->zonal_name ?? 'Zone');
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $zoneName . '_Division_Void_Requests.csv"');
        $out = fopen('php://output', 'w'); fputcsv($out, ['Request', 'Division', 'Transaction reference', 'Description', 'Amount (LKR)', 'Requested on', 'Reason', 'Status', 'Decision remark']);
        foreach ($model->getVoidRequests($zonalId) as $r) {
            $ts = strtotime((string) $r->requested_at);
            fputcsv($out, [$r->void_request_id, $r->division, $r->reference, $r->description, number_format($r->amount, 2, '.', ''), $ts ? date('M d, Y', $ts) : '', $r->reason, $r->status, $r->remarks ?? '']);
        }
        fclose($out);
    }
}
