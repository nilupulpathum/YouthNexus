<?php
require_once __DIR__ . "/../core/DivisionalRequestGuard.php";
require_once __DIR__ . "/../core/ClubFundEvidence.php";

class Divisionalallocations extends Controller {
    private function requireTreasurer(): void {
        if (empty($_SESSION['user_id'])) {
            $this->redirect('auth/signin');
        }
        if (($_SESSION['user_role'] ?? '') !== 'DivisionalTreasurer') {
            $this->redirect('home');
        }
        if ((int) ($_SESSION['division_id'] ?? 0) < 1) {
            http_response_code(403);
            exit('Your user account is not assigned to a division.');
        }
        DivisionalRequestGuard::enforce();
    }

    private function verifyCsrf(): bool {
        $token = $_POST['csrf_token'] ?? null;
        $expected = $_SESSION['csrf_token'] ?? null;
        return is_string($token) && $token !== ''
            && is_string($expected) && hash_equals($expected, $token);
    }

    private function setFlash(string $type, string $message): void {
        $_SESSION['divisional_allocation_flash'] = ['type' => $type, 'message' => $message];
    }

    private function pullFlash(): ?array {
        $flash = $_SESSION['divisional_allocation_flash'] ?? null;
        unset($_SESSION['divisional_allocation_flash']);
        return is_array($flash) ? $flash : null;
    }

    public function index(): void {
        $this->requireTreasurer();
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        $divisionId = (int) $_SESSION['division_id'];
        $ledgerModel = $this->model('DivisionalLedgerModel');
        $allocationModel = $this->model('DivisionalAllocationModel');
        $division = $ledgerModel->getDivision($divisionId);
        $ledger = $ledgerModel->ensureDivisionLedger($divisionId);
        if (!$division || !$ledger) {
            http_response_code(500);
            exit('The division finance profile could not be loaded.');
        }

        $this->view('divisionalallocations/index', [
            'division' => $division,
            'summary' => $allocationModel->getSummary($divisionId, (int) $ledger->ledger_id),
            'clubs' => $allocationModel->getClubs($divisionId),
            'sourceAccount' => $allocationModel->getSourceAccount($divisionId),
            'pendingRequests' => $allocationModel->getPendingRequests($divisionId),
            'history' => $allocationModel->getHistory($divisionId),
            'incomingHistory' => $allocationModel->incomingHistory($divisionId),
            'clubReceiptIssues' => $this->model('ClubFundAllocationModel')->issues($divisionId,true),
            'incomingFunds' => $this->model('DivisionalReceiptModel')->incomingFunds($divisionId),
            'receiptIssues' => $this->model('DivisionalReceiptModel')->receiptIssues('Fund',$divisionId,false),
            'categories' => $allocationModel->getCategories($divisionId),
            'clubAccounts' => $allocationModel->getAllClubVerifiedAccounts($divisionId),
            'nextReference' => ($_SESSION['divisional_dispatch_reference'] = $allocationModel->generateReference()),
            'csrfToken' => $_SESSION['csrf_token'],
            'flash' => $this->pullFlash(),
            'userName' => $_SESSION['user_name'] ?? 'Divisional Treasurer',
            'userRole' => $_SESSION['user_role'],
            'userEmail' => $_SESSION['user_email'] ?? '',
        ]);
    }

    public function receive($id = null): void {
        $this->requireTreasurer();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$this->verifyCsrf()) {
            $this->setFlash('error', 'The request could not be verified.');
            $this->redirect('divisionalallocations');
        }
        try {
            $this->model('DivisionalReceiptModel')->receiveFund((int)$_SESSION['division_id'], (int)$id, (int)$_SESSION['user_id'], ($_POST['actual_amount'] ?? ''), ($_POST['receipt_reference'] ?? ''));
            $this->setFlash('success', 'Receipt confirmed. Divisional ledger has been credited.');
        } catch (Throwable $e) {
            error_log('Fund receipt failed: ' . $e->getMessage());
            $this->setFlash('error', 'Receipt could not be confirmed. Check the exact bank amount, reference and unresolved issues. Report a discrepancy if needed.');
        }
        $this->redirect('divisionalallocations?tab=incoming');
    }

    public function reportreceiptissue($id = null): void {
        $this->requireTreasurer(); if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !$this->verifyCsrf()) $this->redirect('divisionalallocations');
        try { $this->model('DivisionalReceiptModel')->openReceiptIssue('Fund',(int)$_SESSION['division_id'],(int)$id,(int)$_SESSION['user_id'],($_POST['notes'] ?? '')); $this->setFlash('success','Receipt discrepancy recorded. The allocation remains uncredited.'); }
        catch (Throwable $e) { $this->setFlash('error','Unable to record the receipt issue.'); }
        $this->redirect('divisionalallocations?tab=incoming');
    }
    public function resolvereceiptissue($id = null): void {
        $this->requireTreasurer(); if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !$this->verifyCsrf()) $this->redirect('divisionalallocations');
        try { $this->model('DivisionalReceiptModel')->progressReceiptIssue('Fund',(int)$_SESSION['division_id'],(int)$id,(int)$_SESSION['user_id'],false,($_POST['notes'] ?? '')); $this->setFlash('success','Issue resolved. Verify the full bank receipt before approval.'); }
        catch (Throwable $e) { $this->setFlash('error','Unable to resolve the receipt issue.'); }
        $this->redirect('divisionalallocations?tab=issues');
    }

    public function respondclubissue($id=null): void {
        $this->requireTreasurer();
        $this->redirect('clubfundreconcile/index/'.(int)$id);
    }

    public function create(): void {
        $this->requireTreasurer();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$this->verifyCsrf()) {
            $this->setFlash('error', 'The request could not be verified. Please try again.');
            $this->redirect('divisionalallocations');
        }

        $reference = $_POST['dispatch_reference'] ?? null;
        $expected = $_SESSION['divisional_dispatch_reference'] ?? null;
        if (!is_string($reference) || !is_string($expected) || !hash_equals($expected,$reference)) {
            $this->setFlash('error','This dispatch form is stale. Reopen the allocation form.');
            $this->redirect('divisionalallocations');
        }
        $data = $this->validatedAllocation();
        if (!$data) {
            $this->setFlash('error', 'Enter a valid club, amount, category, date, method, and purpose.');
            $this->redirect('divisionalallocations');
        }

        try {
            $data['payment'] = ClubFundEvidence::payment($_POST,$_FILES,$data['transfer_date']);
            if (ClubFundEvidence::cents($data['payment']['amount'])>ClubFundEvidence::cents($data['amount'])) throw new InvalidArgumentException('Initial recorded payment exceeds the allocation.');
            $divisionId = (int) $_SESSION['division_id'];
            $ledger = $this->model('DivisionalLedgerModel')->ensureDivisionLedger($divisionId);
            $model = $this->model('DivisionalAllocationModel');
            $account = $model->getSourceAccount($divisionId);
            if (!$account) {
                throw new RuntimeException('The division bank account is not available.');
            }
            $data['bank_account_id'] = (int) $account->bank_account_id;
            $data['reference_no'] = $reference;
            $model->createAllocation(
                $divisionId,
                (int) $ledger->ledger_id,
                (int) $_SESSION['user_id'],
                $data
            );
            unset($_SESSION['divisional_dispatch_reference']);
            $this->setFlash('success', 'Disbursement recorded; approved amount committed. Awaiting club receipt.');
        } catch (Throwable $exception) {
            $allowed = [
                'The division ledger does not have enough funds for this allocation.',
                'Select an eligible club from your division.',
                'The division bank account is not available.',
                'An active verified recipient account is required.',
            ];
            $message = $exception instanceof InvalidArgumentException || ($exception instanceof RuntimeException && !($exception instanceof PDOException)) || in_array($exception->getMessage(), $allowed, true)
                ? $exception->getMessage()
                : 'The allocation could not be completed.';
            $this->setFlash('error', $message);
        }

        $this->redirect('divisionalallocations?tab=history');
    }

    public function decide($requestId = null): void {
        $this->requireTreasurer();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$this->verifyCsrf() || (int) $requestId < 1) {
            $this->setFlash('error', 'The request could not be verified. Please try again.');
            $this->redirect('divisionalallocations');
        }

        $decision = (string) ($_POST['decision'] ?? '');
        if (!in_array($decision, ['approve', 'reject'], true)) {
            $this->setFlash('error', 'Select a valid decision.');
            $this->redirect('divisionalallocations');
        }

        try {
            $divisionId = (int) $_SESSION['division_id'];
            $model = $this->model('DivisionalAllocationModel');
            if ($decision === 'approve') {
                $payment=ClubFundEvidence::payment($_POST,$_FILES);
                $payment['method']=ClubFundEvidence::input($_POST,'payment_method');
                if (!in_array($payment['method'],['RTGS','ChequeSLIPS'],true)) throw new InvalidArgumentException('Select the actual payment method.');
                $ledger = $this->model('DivisionalLedgerModel')->ensureDivisionLedger($divisionId);
                $model->approveRequest(
                    $divisionId,
                    (int) $ledger->ledger_id,
                    (int) $requestId,
                    (int) $_SESSION['user_id'],
                    (int)($_POST['recipient_bank_account_id'] ?? 0),
                    $payment
                );
                $this->setFlash('success', 'Request approved; disbursement recorded. Awaiting club receipt.');
            } else {
                $reason = $_POST['rejection_reason'] ?? '';
                if (!is_string($reason)) throw new InvalidArgumentException('Enter a rejection reason (maximum 500 bytes).');
                $model->rejectRequest($divisionId, (int) $requestId, (int)$_SESSION['user_id'], $reason);
                $this->setFlash('success', 'The fund request was rejected.');
            }
        } catch (Throwable $exception) {
            $allowed = [
                'The division ledger does not have enough funds for this allocation.',
                'This fund request is no longer pending.',
                'This fund request has already been reviewed.',
                'An active verified recipient account is required.',
                'The division bank account is not available.',
                'Enter a rejection reason (maximum 500 bytes).',
            ];
            $message = $exception instanceof InvalidArgumentException || ($exception instanceof RuntimeException && !($exception instanceof PDOException)) || in_array($exception->getMessage(), $allowed, true)
                ? $exception->getMessage()
                : 'The fund request could not be reviewed.';
            $this->setFlash('error', $message);
        }

        $this->redirect('divisionalallocations?tab=pending');
    }

    public function details($allocationId = null): void {
        $this->requireTreasurer();
        $allocationId = filter_var($allocationId, FILTER_VALIDATE_INT);
        if (!$allocationId || $allocationId < 1) {
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Invalid allocation ID']);
            return;
        }

        $divisionId = (int) $_SESSION['division_id'];
        $model = $this->model('DivisionalAllocationModel');
        $details = $model->getAllocationDetails($divisionId, (int) $allocationId);

        if (!$details) {
            http_response_code(404);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Allocation not found']);
            return;
        }

        header('Content-Type: application/json');
        echo json_encode($details);
    }

    public function receipt($allocationId = null): void {
        $this->requireTreasurer();
        $allocationId = filter_var($allocationId, FILTER_VALIDATE_INT);
        if (!$allocationId || $allocationId < 1) {
            $this->setFlash('error', 'Invalid allocation reference.');
            $this->redirect('divisionalallocations');
        }

        $divisionId = (int) $_SESSION['division_id'];
        $model = $this->model('DivisionalAllocationModel');
        $transfer = $model->getAllocationDetails($divisionId, (int) $allocationId);

        if (!$transfer || !in_array($transfer->status,['Processing','Completed'],true)) {
            $this->setFlash('error', 'Disbursement record not found.');
            $this->redirect('divisionalallocations');
        }

        try { $reconciliation=$this->model('ClubFundReconciliationModel')->details((int)$allocationId,(int)$_SESSION['user_id'],$divisionId,true)['state']; }
        catch (Throwable $e) { $this->setFlash('error','Unable to load allocation evidence.'); $this->redirect('divisionalallocations?tab=history'); }
        header('Cache-Control: private, no-store');
        $this->view('divisionalallocations/receipt', [
            'transfer' => $transfer, 'reconciliation'=>$reconciliation,
            'division' => $this->model('DivisionalLedgerModel')->getDivision($divisionId),
            'receiptSubtitle' => 'Divisional Secretariat — Club Fund Allocation Voucher',
        ]);
    }

    private function validatedAllocation(): ?array {
        $clubId = filter_var($_POST['club_id'] ?? null, FILTER_VALIDATE_INT);
        $amount = $_POST['amount'] ?? null;
        $recipient = filter_var($_POST['recipient_bank_account_id'] ?? null, FILTER_VALIDATE_INT);
        $category = trim((string) ($_POST['fund_category'] ?? ''));
        $purpose = trim((string) ($_POST['purpose_description'] ?? ''));
        $date = trim((string) ($_POST['transfer_date'] ?? ''));
        $method = (string) ($_POST['disbursement_method'] ?? '');
        $validDate = DateTime::createFromFormat('Y-m-d', $date);
        $categoryLength = function_exists('mb_strlen') ? mb_strlen($category) : strlen($category);
        $purposeLength = function_exists('mb_strlen') ? mb_strlen($purpose) : strlen($purpose);

        if ($clubId === false || $clubId < 1 || !is_string($amount) || !preg_match('/^[0-9]{1,13}(?:\.[0-9]{1,2})?$/D', $amount) || (float)$amount <= 0 || !$recipient || $recipient < 1
            || $amount > 9999999999999.99 || $category === '' || $categoryLength > 100
            || $purpose === '' || $purposeLength > 2000
            || !$validDate || $validDate->format('Y-m-d') !== $date || $date > date('Y-m-d')
            || !in_array($method, ['RTGS', 'ChequeSLIPS'], true)) {
            return null;
        }

        return [
            'club_id' => (int) $clubId,
            'amount' => $amount,
            'recipient_bank_account_id' => (int)$recipient,
            'fund_category' => $category,
            'purpose_description' => $purpose,
            'transfer_date' => $date,
            'disbursement_method' => $method,
        ];
    }

    public function accounts(): void {
        $this->requireTreasurer();
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        $divisionId = (int) $_SESSION['division_id'];
        $allocationModel = $this->model('DivisionalAllocationModel');
        $ledgerModel = $this->model('DivisionalLedgerModel');
        $division = $ledgerModel->getDivision($divisionId);
        $accounts = $allocationModel->getAllClubBankAccounts($divisionId);
        $clubs = $allocationModel->getClubs($divisionId);

        $flash = $this->pullFlash();

        $this->view('divisionalallocations/accounts', [
            'title'           => 'Manage Club Bank Accounts — YouthNexus',
            'pageTitle'       => 'Club Receiving Accounts',
            'pageDescription' => 'Configure verified receiving commercial bank accounts for registered youth clubs.',
            'currentRoute'    => 'divisionalallocations',
            'division'        => $division,
            'accounts'        => $accounts,
            'clubs'           => $clubs,
            'csrf_token'      => $_SESSION['csrf_token'],
            'flashSuccess'    => ($flash && $flash['type'] === 'success') ? $flash['message'] : null,
            'flashError'      => ($flash && $flash['type'] === 'error') ? $flash['message'] : null,
            'userRole'        => $_SESSION['user_role'] ?? 'DivisionalTreasurer',
            'userName'        => $_SESSION['user_name'] ?? 'Theresa Perera',
        ]);
    }

    public function getclubaccount(): void {
        $this->requireTreasurer();
        $clubId = (int) ($_GET['club_id'] ?? 0);
        $allocationModel = $this->model('DivisionalAllocationModel');
        header('Cache-Control: private, no-store');
        $clubIds = array_map(fn($c)=>(int)$c->club_id, $allocationModel->getClubs((int)$_SESSION['division_id']));
        $acc = in_array($clubId,$clubIds,true) ? $allocationModel->getVerifiedAccountForClub($clubId) : null;

        header('Content-Type: application/json');
        if (!$acc) {
            echo json_encode([
                'success' => true,
                'found'   => false,
                'message' => 'No verified bank account registered for this club',
            ]);
            exit();
        }

        $clean = preg_replace('/[^\d]/', '', $acc->account_number);
        $masked = strlen($clean) >= 4 ? '****-' . substr($clean, -4) : '****-' . substr($acc->account_number, -4);

        echo json_encode([
            'success' => true,
            'found'   => true,
            'account' => [
                'bank_account_id' => (int) $acc->bank_account_id,
                'bank_name'       => $acc->bank_name,
                'branch_name'     => $acc->branch_name,
                                'masked_account'  => $masked,
                'account_label'   => $acc->account_label,
                'status'          => $acc->status,
                'club_name'       => $acc->club_name,
            ],
        ]);
        exit();
    }

    public function createaccount(): void {
        $this->requireTreasurer();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('divisionalallocations/accounts');
        }

        if (!$this->verifyCsrf()) { http_response_code(403); exit('Invalid request.'); }
        $allocationModel = $this->model('DivisionalAllocationModel');
        $divisionId = (int) $_SESSION['division_id'];

        $clubId = (int) ($_POST['club_id'] ?? 0);
        $bankName = trim((string) ($_POST['bank_name'] ?? ''));
        $branchName = trim((string) ($_POST['branch_name'] ?? ''));
        $accountNumber = trim((string) ($_POST['account_number'] ?? ''));
        $accountLabel = trim((string) ($_POST['account_label'] ?? ''));

        if (!$clubId || $bankName === '' || $branchName === '' || $accountNumber === '' || $accountLabel === '') {
            $this->setFlash('error', 'All fields are required to register a club receiving account.');
            $this->redirect('divisionalallocations/accounts');
        }

        // Verify club belongs to this division
        $clubs = $allocationModel->getClubs($divisionId);
        $clubIds = array_map(fn($c) => (int)$c->club_id, $clubs);
        if (!in_array($clubId, $clubIds, true)) {
            $this->setFlash('error', 'Selected club is not within your division.');
            $this->redirect('divisionalallocations/accounts');
        }

        try {
            $allocationModel->createClubBankAccount([
                'club_id'        => $clubId,
                'bank_name'      => $bankName,
                'branch_name'    => $branchName,
                'account_number' => $accountNumber,
                'account_label'  => $accountLabel,
            ]);
            $this->setFlash('success', 'Club receiving bank account registered successfully.');
        } catch (\Throwable $t) {
            $this->setFlash('error', 'Failed to register account.');
        }

        $this->redirect('divisionalallocations/accounts');
    }

    public function editaccount(): void {
        $this->requireTreasurer();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('divisionalallocations/accounts');
        }

        if (!$this->verifyCsrf()) { http_response_code(403); exit('Invalid request.'); }
        $allocationModel = $this->model('DivisionalAllocationModel');
        $divisionId = (int) $_SESSION['division_id'];

        $bankAccountId = (int) ($_POST['bank_account_id'] ?? 0);
        $clubId = (int) ($_POST['club_id'] ?? 0);
        $bankName = trim((string) ($_POST['bank_name'] ?? ''));
        $branchName = trim((string) ($_POST['branch_name'] ?? ''));
        $accountNumber = trim((string) ($_POST['account_number'] ?? ''));
        $accountLabel = trim((string) ($_POST['account_label'] ?? ''));

        if (!$bankAccountId || !$clubId || $bankName === '' || $branchName === '' || $accountNumber === '' || $accountLabel === '') {
            $this->setFlash('error', 'All fields are required to update account details.');
            $this->redirect('divisionalallocations/accounts');
        }

        // Verify account belongs to a club in this division
        $existing = $allocationModel->getBankAccountById($bankAccountId);
        if (!$existing || $existing->owner_level !== 'Club' || (int) $existing->division_id !== $divisionId) {
            $this->setFlash('error', 'Account record not found or access denied.');
            $this->redirect('divisionalallocations/accounts');
        }

        try {
            if ((int)$existing->owner_id !== $clubId) throw new RuntimeException('Bank accounts cannot be reassigned to a different club.');
            $allocationModel->updateClubBankAccount($bankAccountId, [
                'club_id'        => $clubId,
                'bank_name'      => $bankName,
                'branch_name'    => $branchName,
                'account_number' => $accountNumber,
                'account_label'  => $accountLabel,
            ]);
            $this->setFlash('success', 'Club bank account details updated successfully.');
        } catch (\Throwable $t) {
            $this->setFlash('error', 'Failed to update account. Existing transfer-linked account details cannot be changed.');
        }

        $this->redirect('divisionalallocations/accounts');
    }

    public function toggleaccountstatus(): void {
        $this->requireTreasurer();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('divisionalallocations/accounts');
        }

        if (!$this->verifyCsrf()) { http_response_code(403); exit('Invalid request.'); }
        $allocationModel = $this->model('DivisionalAllocationModel');
        $divisionId = (int) $_SESSION['division_id'];
        $bankAccountId = (int) ($_POST['bank_account_id'] ?? 0);

        $existing = $allocationModel->getBankAccountById($bankAccountId);
        if (!$existing || $existing->owner_level !== 'Club' || (int) $existing->division_id !== $divisionId) {
            $this->setFlash('error', 'Account record not found or access denied.');
            $this->redirect('divisionalallocations/accounts');
        }

        try {
            $allocationModel->toggleAccountStatus($bankAccountId);
            $newStatus = $existing->status === 'Active' ? 'deactivated' : 'reactivated';
            $this->setFlash('success', "Club bank account successfully {$newStatus}.");
        } catch (\Throwable $t) {
            $this->setFlash('error', 'Failed to toggle status.');
        }

        $this->redirect('divisionalallocations/accounts');
    }
}
