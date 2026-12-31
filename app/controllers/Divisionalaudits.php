<?php
require_once __DIR__ . '/../core/DivisionalRequestGuard.php';
require_once __DIR__ . '/../core/ClubFinanceAuditRules.php';

class Divisionalaudits extends Controller {
    private function guard(): array {
        if (empty($_SESSION['user_id'])) $this->redirect('auth/signin');
        $role = $_SESSION['user_role'] ?? '';
        if (!in_array($role, ['DivisionalTreasurer', 'DivisionalCoordinator'], true)) {
            http_response_code(403);
            exit('Access denied.');
        }
        DivisionalRequestGuard::enforce();
        if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        return [(int) $_SESSION['user_id'], (int) $_SESSION['division_id'], $role];
    }

    private function auditModel(): ClubFinanceAuditModel {
        return $this->model('ClubFinanceAuditModel');
    }

    private function pullFlash(): ?array {
        $f = $_SESSION['divisional_audit_flash'] ?? null;
        unset($_SESSION['divisional_audit_flash']);
        return $f;
    }

    private function setFlash(string $type, string $message): void {
        $_SESSION['divisional_audit_flash'] = ['type' => $type, 'message' => $message];
    }

    private function post(string $role, string $path, callable $action): void {
        [$userId, $divisionId, $actorRole] = $this->guard();
        if ($actorRole !== $role) {
            http_response_code(403);
            exit('Access denied.');
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !DivisionalRequestGuard::validCsrf($_POST['csrf_token'] ?? null, $_SESSION['csrf_token'])) {
            http_response_code(403);
            exit('Invalid request.');
        }
        try {
            $result = $action($this->auditModel(), $userId, $divisionId);
            $this->setFlash('success', 'Audit update saved.');
            if (is_int($result)) $path = 'divisionalaudits/detail/' . $result;
        } catch (Throwable $e) {
            $safe = ($e instanceof InvalidArgumentException || $e instanceof RuntimeException) && !($e instanceof PDOException);
            if (!$safe) error_log('Club audit operation failed: ' . get_class($e));
            $this->setFlash('error', $safe?$e->getMessage(): 'The audit update failed. Reload the report or check the local application log.');
        }
        $this->redirect($path);
    }

    private function id($v): int {
        return QuantityInspectionRules::id($v);
    }

    private function version(): int {
        return QuantityInspectionRules::quantity($_POST['version'] ?? null);
    }

    private function confirmed(): void {
        if (($_POST['confirmed'] ?? null) !== '1') throw new InvalidArgumentException('Confirm the review before saving.');
    }

    private function data($id, $revision = null, bool $includeFollowups = true): array {
        [$userId, $divisionId, $actorRole] = $this->guard();
        try {
            return $this->auditModel()->detail($userId, $divisionId, $actorRole, $this->id($id), $revision === null?null: $this->id($revision), $includeFollowups)+['role' => $actorRole, 'csrfToken' => $_SESSION['csrf_token'], 'flash' => $this->pullFlash()];
        } catch (Throwable $e) {
            http_response_code(404);
            exit('Audit not available.');
        }
    }

    public function index(): void {
        [$userId, $divisionId, $actorRole] = $this->guard();
        $this->view('divisionalaudits/simple-index', $this->auditModel()->listing($userId, $divisionId, $actorRole)+['role' => $actorRole, 'csrfToken' => $_SESSION['csrf_token'], 'flash' => $this->pullFlash()]);
    }

    public function detail($id, $revision = null): void {
        $this->view('divisionalaudits/simple-detail', $this->data($id, $revision));
    }

    public function start(): void {
        $this->post('DivisionalTreasurer', 'divisionalaudits', fn($auditModel, $userId, $divisionId) => $auditModel->create($userId, $divisionId, $this->id($_POST['club_id'] ?? null), QuantityInspectionRules::date($_POST['period_start'] ?? null), QuantityInspectionRules::date($_POST['period_end'] ?? null)));
    }

    public function entry($id): void {
        $this->post('DivisionalTreasurer', 'divisionalaudits/detail/' . (int) $id, function ($auditModel, $userId, $divisionId) use ($id) {
            $this->confirmed();
            $auditModel->reviewEntry($userId, $divisionId, $this->id($id), $this->id($_POST['item'] ?? null), $this->version(), $_POST['receipt_amount'] ?? null, ($_POST['missing'] ?? null) === '1', $_POST['notes'] ?? '');
        });
    }

    public function addnote($id): void {
        $this->post('DivisionalTreasurer', 'divisionalaudits/detail/' . (int) $id, fn($auditModel, $userId, $divisionId) => $auditModel->addNote($userId, $divisionId, $this->id($id), $this->id($_POST['item'] ?? null), $this->version(), $_POST['notes'] ?? ''));
    }

    public function resnapshot($id): void {
        $this->post('DivisionalTreasurer', 'divisionalaudits/detail/' . (int) $id, fn($auditModel, $userId, $divisionId) => $auditModel->refreshSnapshot($userId, $divisionId, $this->id($id), $this->version(), $_POST['notes'] ?? ''));
    }

    public function submit($id): void {
        $this->post('DivisionalTreasurer', 'divisionalaudits/detail/' . (int) $id, function ($auditModel, $userId, $divisionId) use ($id) {
            $this->confirmed();
            $auditModel->submit($userId, $divisionId, $this->id($id), $this->version());
        });
    }

    public function inspect($id): void {
        $this->post('DivisionalCoordinator', 'divisionalaudits/detail/' . (int) $id, function ($auditModel, $userId, $divisionId) use ($id) {
            $this->confirmed();
            $decision = $_POST['decision'] ?? '';
            if (!in_array($decision, ['confirm', 'flag', 'ledger', 'evidence'], true)) throw new InvalidArgumentException('Select a review decision.');
            $auditModel->confirmEntry($userId, $divisionId, $this->id($id), $this->id($_POST['item'] ?? null), $this->version(), $decision === 'flag', $_POST['notes'] ?? '', $decision);
        });
    }

    public function linkcorrection($id): void {
        $this->post('DivisionalTreasurer', 'divisionalaudits/detail/' . (int) $id . '?tab=findings', function ($auditModel, $userId, $divisionId) use ($id) {
            $this->confirmed();
            $auditModel->linkCorrection($userId, $divisionId, $this->id($id), $this->id($_POST['item'] ?? null), $this->version(), $this->id($_POST['replacement_id'] ?? null), $_POST['notes'] ?? '');
        });
    }

    public function returnaudit($id): void {
        $this->post('DivisionalCoordinator', 'divisionalaudits/detail/' . (int) $id, fn($auditModel, $userId, $divisionId) => $auditModel->returnAudit($userId, $divisionId, $this->id($id), $this->version(), $_POST['notes'] ?? ''));
    }

    public function finish($id): void {
        $this->post('DivisionalCoordinator', 'divisionalaudits/detail/' . (int) $id, function ($auditModel, $userId, $divisionId) use ($id) {
            $this->confirmed();
            $auditModel->complete($userId, $divisionId, $this->id($id), $this->version(), $_POST['notes'] ?? '');
        });
    }

    public function cancel($id): void {
        $this->post('DivisionalTreasurer', 'divisionalaudits/detail/' . (int) $id, fn($auditModel, $userId, $divisionId) => $auditModel->cancel($userId, $divisionId, $this->id($id), $this->version(), $_POST['notes'] ?? ''));
    }

    public function receipt($id, $item): void {
        [$userId, $divisionId, $actorRole] = $this->guard();
        try {
            $e = $this->auditModel()->evidence($userId, $divisionId, $actorRole, $this->id($id), $this->id($item));
        } catch (Throwable $ex) {
            http_response_code(404);
            exit('Receipt not available.');
        }
        $ext = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'][$e->evidence_mime];
        header('Content-Type: ' . $e->evidence_mime);
        header('Content-Disposition: inline; filename="audit-receipt-' . (int) $item . '.' . $ext . '"');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Content-Security-Policy: sandbox');
        header('Content-Length: ' . strlen($e->evidence_blob));
        echo $e->evidence_blob;
        exit;
    }

    public function correctionreceipt($id, $item, $replacement): void {
        [$userId, $divisionId, $actorRole] = $this->guard();
        try {
            $e = $this->auditModel()->correctionEvidence($userId, $divisionId, $actorRole, $this->id($id), $this->id($item), $this->id($replacement));
        } catch (Throwable $ex) {
            http_response_code(404);
            exit('Correction receipt not available.');
        }
        $ext = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'][$e->evidence_mime];
        header('Content-Type: ' . $e->evidence_mime);
        header('Content-Disposition: inline; filename="correction-receipt-' . (int) $replacement . '.' . $ext . '"');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Content-Security-Policy: sandbox');
        header('Content-Length: ' . strlen($e->evidence_blob));
        echo $e->evidence_blob;
        exit;
    }

    public function report($id, $revision = null): void {
        $this->view('print/club-finance-audit',$this->data($id,$revision,false));
    }

    public function csv($id, $revision = null): void {
        $data = $this->data($id, $revision, false);
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="club-audit-' . (int) $id . '.csv"');
        header('Cache-Control: private, no-store');
        $f = fopen('php://output', 'w');
        // Standard comma-separated CSV; neutralize spreadsheet formula prefixes in text cells.
        $write = static function ($row) use ($f) {
            fputcsv($f, array_map([ClubFinanceAuditRules::class, 'csv'], $row), ',', '"', '');
        };
        $a = $data['audit'];
        $write(['Audit', 'Club', 'Period start', 'Period end', 'Revision', 'Report status', 'Outcome']);
        $write(['CA-' . $a->audit_id, $a->club_name, $a->period_start, $a->period_end, $data['revision'], $data['revision'] === (int) $a->revision?$a->status: 'Historical revision', $data['revision'] === (int) $a->revision?($a->outcome ?? ''): '']);
        $write(['Opening', 'Income', 'Expenses', 'Closing']);
        $write(array_values($data['summary']));
        $write(['Entry', 'Date', 'Type', 'Status', 'Description', 'Ledger amount', 'Receipt amount', 'Difference', 'Review', 'Coordinator', 'Evidence hash']);
        foreach ($data['items'] as $e) $write([$e->snapshot->reference_no, $e->snapshot->date, $e->entry_type, $e->entry_status, $e->snapshot->description, $e->ledger_amount, $e->receipt_amount ?? '', ClubFinanceAuditRules::difference($e->ledger_amount, $e->receipt_amount) ?? '', $e->review_status, $e->coordinator_status, $e->evidence_hash ?? '']);
        $write(['Financial finding entry', 'Classification', 'Difference', 'Independent review']);
        foreach ($data['items'] as $e) if ($e->entry_status === 'Approved' && (in_array($e->review_status, ['Mismatch', 'MissingReceipt'], true) || $e->coordinator_status === 'CorrectionRequired')) $write([$e->snapshot->reference_no, ClubFinanceAuditRules::findingLabel($e, $data['logs'], $data['revision']), ClubFinanceAuditRules::difference($e->ledger_amount, $e->receipt_amount) ?? '', $e->coordinator_status]);
        $write(['Revision', 'Entry ID', 'Officer', 'Role', 'Action', 'Date', 'Note', 'Details']);
        foreach ($data['logs'] as $n) $write([$n->revision, $n->entry_id ?? '', $n->officer, $n->actor_role, $n->action, $n->created_at, $n->note ?? '', $n->details ?? '']);
        fclose($f);
        exit;
    }

    public function export($auditId = null): void {
        [$userId, $divisionId, $actorRole] = $this->guard();
        $auditModel = $this->model('DivisionalAuditModel');
        $a = $auditModel->getAudit($divisionId, (int) $auditId);
        if (!$a) {
            http_response_code(404);
            exit('Historical audit not found.');
        }
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="legacy-audit-' . (int) $auditId . '.csv"');
        header('Cache-Control: private, no-store');
        $f = fopen('php://output', 'w');
        $write = static function ($row) use ($f) {
            fputcsv($f, array_map([ClubFinanceAuditRules::class, 'csv'], $row), ',', '"', '');
        };
        $write(['Historical audit (live ledger lookup)', $a->audit_id, $a->club_name, $a->audit_status, $a->period_start, $a->period_end]);
        $write(['Entry', 'Date', 'Type', 'Amount', 'Status', 'Description']);
        foreach ($auditModel->getEntries($divisionId, (int) $auditId) as $row) $write([$row->reference_no, $row->date, $row->type, $row->amount, $row->status, $row->description]);
        fclose($f);
        exit;
    }

    public function review($auditId = null): void {
        [$userId, $divisionId, $actorRole] = $this->guard();
        $auditModel = $this->model('DivisionalAuditModel');
        $audit = $auditModel->getAudit($divisionId, (int) $auditId);
        if (!$audit) {
            http_response_code(404);
            exit('Historical audit not found.');
        }
        $this->view('divisionalaudits/legacy-readonly', ['audit' => $audit, 'entries' => $auditModel->getEntries($divisionId, (int) $auditId), 'role' => $actorRole]);
    }
}
