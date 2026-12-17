<?php
require_once __DIR__ . "/../core/DivisionalRequestGuard.php";
require_once __DIR__ . "/../core/ClubAssetReceiptRules.php";

class Divisionalassets extends Controller {
    private function requireTreasurer(): void {
        if (empty($_SESSION['user_id'])) $this->redirect('auth/signin');
        if (($_SESSION['user_role'] ?? '') !== 'DivisionalTreasurer') $this->redirect('home');
        if ((int) ($_SESSION['division_id'] ?? 0) < 1) {
            http_response_code(403);
            exit('Your user account is not assigned to a division.');
        }
        DivisionalRequestGuard::enforce();
    }

    private function verifyPost(): bool {
        $token = $_POST['csrf_token'] ?? null;
        $expected = $_SESSION['csrf_token'] ?? null;
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
            && is_string($token) && $token !== ''
            && is_string($expected) && hash_equals($expected, $token);
    }

    private function flash(string $type, string $message): void {
        $_SESSION['divisional_asset_flash'] = ['type' => $type, 'message' => $message];
    }

    private function pullFlash(): ?array {
        $flash = $_SESSION['divisional_asset_flash'] ?? null;
        unset($_SESSION['divisional_asset_flash']);
        return is_array($flash) ? $flash : null;
    }

    public function index(): void {
        $this->requireTreasurer();
        if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $divisionId = (int) $_SESSION['division_id'];
        $model = $this->model('DivisionalAssetModel');
        $division = $model->getDivision($divisionId);
        if (!$division) {
            http_response_code(500);
            exit('The division asset profile could not be loaded.');
        }
        // Use the same officer-scoped, read-only listing as the deletion review page.
        $this->view('divisionalassets/index', [
            'division' => $division,
            'summary' => $model->getSummary($divisionId),
            'catalog' => $model->getCatalog(),
            'clubs' => $model->getClubs($divisionId),
            'inventory' => $model->getInventory($divisionId),
            'clubRequests' => $model->getPendingClubRequests($divisionId),
            'transferHistory' => $model->getTransferHistory($divisionId),
            'zonalRequests' => $model->getZonalRequests($divisionId),
            'csrfToken' => $_SESSION['csrf_token'],
            'dispatchToken' => bin2hex(random_bytes(32)),
            'flash' => $this->pullFlash(),
            'userName' => $_SESSION['user_name'] ?? 'Divisional Treasurer',
            'userRole' => $_SESSION['user_role'],
            'userEmail' => $_SESSION['user_email'] ?? '',
        ]);
    }

    public function history($itemId = null): void {
        $this->requireTreasurer();
        $division = (int)$_SESSION['division_id'];
        $item = $itemId === null ? null : (int)$itemId;
        $this->view('divisionalassets/history', [
            'history' => $this->model('DivisionalReceiptModel')->assetHistory($division, $item),
            'replacementHistory' => $this->model('QuantityInspectionModel')->movementHistory((int)$_SESSION['user_id'], $division, $item),
            'itemId' => $item,
            'userName' => $_SESSION['user_name'] ?? 'Divisional Treasurer',
            'userRole' => $_SESSION['user_role'],
            'userEmail' => $_SESSION['user_email'] ?? '',
        ]);
    }



    // Retain the old endpoints only to reject stale forms and direct requests.
    public function add(): void {
        $this->rejectManualStockChange();
    }

    public function adjust(): void {
        $this->rejectManualStockChange();
    }

    private function rejectManualStockChange(): void {
        $this->requireTreasurer();
        $this->flash('error', 'Divisional stock is updated through authorized transfers only.');
        $this->redirect('divisionalassets');
    }

    public function transfer(): void {
        $this->mutate(function (DivisionalAssetModel $model, int $divisionId, int $userId): void {
            $in = static fn($key) => ClubFundEvidence::input($_POST, $key);
            if ($in('dispatch_attested') !== '1') throw new InvalidArgumentException('Confirm physical dispatch before recording it.');
            $model->transferToClub($divisionId, ClubAssetReceiptRules::quantity($in('catalog_item_id')), ClubAssetReceiptRules::quantity($in('club_id')),
                ClubAssetReceiptRules::quantity($in('quantity')), $userId, $in('notes'), $in('dispatch_token'), ClubFundEvidence::upload($_FILES['dispatch_evidence'] ?? null));
            $this->flash('success', 'Assets transferred; both inventories updated.');
        });
    }

    public function decide($requestId = null): void {
        $this->mutate(function (DivisionalAssetModel $model, int $divisionId, int $userId) use ($requestId): void {
            $decision = ClubFundEvidence::input($_POST, 'decision');
            $remarks = ClubFundEvidence::input($_POST, 'remarks');
            if (!in_array($decision, ['approve', 'reject'], true) || (int) $requestId < 1
                || ($decision === 'reject' && strlen($remarks) < 5)) {
                throw new InvalidArgumentException('Select a decision and provide remarks when rejecting.');
            }
            $proof = null;
            if ($decision === 'approve') {
                if (ClubFundEvidence::input($_POST, 'dispatch_attested') !== '1') throw new InvalidArgumentException('Confirm physical dispatch before approving.');
                $proof = ClubFundEvidence::upload($_FILES['dispatch_evidence'] ?? null);
            }
            $model->decideClubRequest($divisionId, ClubAssetReceiptRules::quantity($requestId), $userId, $decision, $remarks, $proof);
            $this->flash('success', $decision === 'approve'
                ? 'The request was approved and transferred.'
                : 'The club asset request was rejected.');
        });
    }

    public function requestzonal(): void {
        $this->mutate(function (DivisionalAssetModel $model, int $divisionId, int $userId): void {
            $model->requestFromZonal($divisionId, (int) ($_POST['catalog_item_id'] ?? 0), (int) ($_POST['quantity'] ?? 0),
                $userId, trim((string) ($_POST['reason'] ?? '')));
            $this->flash('success', 'The asset request was sent to the zonal office.');
        });
    }

    private function mutate(callable $operation): void {
        $this->requireTreasurer();
        if (!$this->verifyPost()) {
            $this->flash('error', 'The request could not be verified. Please try again.');
            $this->redirect('divisionalassets');
        }
        try {
            $operation($this->model('DivisionalAssetModel'), (int) $_SESSION['division_id'], (int) $_SESSION['user_id']);
        } catch (Throwable $exception) {
            $allowed = [
                'Select a valid asset and enter a positive quantity.',
                'Enter a valid quantity and an adjustment reason.',
                'The selected inventory record was not found.',
                'Select an active club in your division.',
                'Transfer quantity must be positive.',
                'There is not enough divisional stock for this transfer.',
                'This asset request is no longer pending.',
                'Select a decision and provide remarks when rejecting.',
                'Select an asset, quantity, and reason.',
                'The selected catalog item was not found.',
            ];
            error_log('Divisional asset action: ' . $exception->getMessage());
            $this->flash('error', in_array($exception->getMessage(), $allowed, true) || $exception instanceof InvalidArgumentException || ($exception instanceof RuntimeException && !($exception instanceof PDOException))
                ? $exception->getMessage() : 'The asset update could not be saved. No partial transaction was committed.');
        }
        $this->redirect('divisionalassets');
    }
}
