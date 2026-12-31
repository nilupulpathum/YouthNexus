<?php
require_once __DIR__ . '/../core/QuantityInspectionRules.php';
require_once __DIR__ . '/../core/DivisionalRequestGuard.php';

class Assetinspections extends Controller
{
    private function actor(): array {
        if (empty($_SESSION['user_id'])) $this->redirect('auth/signin');
        $role = (string)($_SESSION['user_role'] ?? '');
        if (!in_array($role, ['DivisionalCoordinator', 'DivisionalTreasurer'], true)) {
            http_response_code(403);
            exit('Access denied.');
        }
        DivisionalRequestGuard::enforce();
        if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        header('Cache-Control: private, no-store');
        return [(int) $_SESSION['user_id'], $role, (int) $_SESSION['division_id']];
    }

    private function legacyActor(): array {
        if (empty($_SESSION['user_id'])) $this->redirect('auth/signin');
        $role = (string)($_SESSION['user_role'] ?? '');
        if (!in_array($role, ['DivisionalCoordinator', 'DivisionalTreasurer', 'ClubPresident', 'ZonalCoordinator'], true)) {
            http_response_code(403);
            exit('Access denied.');
        }
        if (str_starts_with($role, 'Divisional')) DivisionalRequestGuard::enforce();
        header('Cache-Control: private, no-store');
        return [(int) $_SESSION['user_id'], $role];
    }

    private function modelQ(): QuantityInspectionModel {
        return $this->model('QuantityInspectionModel');
    }

    private function workflow(): AssetInspectionWorkflowModel {
        return $this->model('AssetInspectionWorkflowModel');
    }

    private function flash(string $type, string $message): void {
        $_SESSION['quantity_inspection_flash'] = ['type' => $type, 'message' => $message];
    }

    private function pullFlash(): ?array {
        $f = $_SESSION['quantity_inspection_flash'] ?? null;
        unset($_SESSION['quantity_inspection_flash']);
        return is_array($f)?$f: null;
    }

    private function errorMessage(Throwable $e): string {
        if ($e instanceof InvalidArgumentException || ($e instanceof RuntimeException && !($e instanceof PDOException))) return $e->getMessage();
        error_log('Quantity inspection operation failed: ' . get_class($e));
        return 'Unable to complete the inspection operation. Check the database extension and try again.';
    }

    private function post(string $role, string $required, string $back, callable $operation): void {
        if ($role !== $required) {
            http_response_code(403);
            exit('Access denied.');
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !DivisionalRequestGuard::validCsrf($_POST['csrf_token'] ?? null, $_SESSION['csrf_token'] ?? null)) {
            http_response_code(403);
            exit('Invalid request.');
        }
        try {
            $next = $operation();
            $this->flash('success', 'Inspection update saved.');
            if (is_string($next)) $back = $next;
        }
        catch (Throwable $e) {
            $this->flash('error', $this->errorMessage($e));
        }
        $this->redirect($back);
    }

    public function index(): void {
        $role = (string)($_SESSION['user_role'] ?? '');
        if (in_array($role, ['ClubPresident', 'ZonalCoordinator'], true)) {
            $this->history();
            return;
        }
        [$user, $role, $division] = $this->actor();
        try {
            $data = $this->modelQ()->listing($user, $role, $division);
        }
        catch (Throwable $e) {
            error_log('Quantity inspection listing unavailable: ' . get_class($e));
            http_response_code(503);
            exit('Inspection workspace unavailable. Verify the quantity-inspection database extension.');
        }
        $this->view('assetinspections/quantity-list', $data+['role' => $role, 'csrfToken' => $_SESSION['csrf_token'], 'flash' => $this->pullFlash()]);
    }

    public function detail($id = null): void {
        [$user, $role, $division] = $this->actor();
        try {
            $data = $this->modelQ()->detail($user, $role, $division, QuantityInspectionRules::id($id));
        }
        catch (Throwable $e) {
            http_response_code(404);
            exit('Inspection unavailable or access denied.');
        }
        $this->view('assetinspections/quantity-detail', $data+['role' => $role, 'csrfToken' => $_SESSION['csrf_token'], 'flash' => $this->pullFlash()]);
    }

    public function quantityreport($id = null): void {
        [$user, $role, $division] = $this->actor();
        try {
            $data = $this->modelQ()->detail($user, $role, $division, QuantityInspectionRules::id($id));
            if ($data['inspection']->submitted_at === null) throw new RuntimeException('Not submitted.');
        }
        catch (Throwable $e) {
            http_response_code(404);
            exit('Report unavailable or access denied.');
        }
        $this->view('assetinspections/quantity-report', $data);
    }

    public function quantitycreate(): void {
        [$user, $role, $division] = $this->actor();
        $this->post($role, 'DivisionalCoordinator', 'assetinspections', function () use ($user, $division) {
            $id = $this->modelQ()->create($user, $division, QuantityInspectionRules::id($_POST['club_id'] ?? null), QuantityInspectionRules::date($_POST['inspection_date'] ?? null));
            return 'assetinspections/detail/' . $id;
        });
    }

    public function quantityvalidate($id = null): void {
        [$user, $role, $division] = $this->actor();
        $id = $this->routeId($id);
        $this->post($role, 'DivisionalCoordinator', 'assetinspections/detail/' . $id, function () use ($user, $division, $id) {
            if (($_POST['validated'] ?? null) !== '1') throw new InvalidArgumentException('Confirm the physical count for this asset.');
            $this->modelQ()->validateItem($user, $division, $id, QuantityInspectionRules::id($_POST['item_id'] ?? null), QuantityInspectionRules::quantity($_POST['physical_quantity'] ?? null), QuantityInspectionRules::quantity($_POST['version'] ?? null), $_POST['additional_notes'] ?? null);
        });
    }

    public function quantitysubmit($id = null): void {
        [$user, $role, $division] = $this->actor();
        $id = $this->routeId($id);
        $this->post($role, 'DivisionalCoordinator', 'assetinspections/detail/' . $id, function () use ($user, $division, $id) {
            $versions = $_POST['versions'] ?? [];
            if (!is_array($versions) || ($_POST['confirmed'] ?? null) !== '1') throw new InvalidArgumentException('Confirm the saved inspection report before submission.');
            $this->modelQ()->submit($user, $division, $id, $versions);
        });
    }

    public function quantitydistribute($id = null): void {
        [$user, $role, $division] = $this->actor();
        $id = $this->routeId($id);
        $this->post($role, 'DivisionalTreasurer', 'assetinspections/detail/' . $id, function () use ($user, $division, $id) {
            if (($_POST['dispatched'] ?? null) !== '1') throw new InvalidArgumentException('Confirm physical distribution of the displayed units.');
            $this->modelQ()->distribute($user, $division, $id, QuantityInspectionRules::id($_POST['item_id'] ?? null), QuantityInspectionRules::quantity($_POST['version'] ?? null), QuantityInspectionRules::quantity($_POST['shown_quantity'] ?? null));
        });
    }

    public function quantitycancel($id = null): void {
        [$user, $role, $division] = $this->actor();
        $id = $this->routeId($id);
        $this->post($role, 'DivisionalCoordinator', 'assetinspections/detail/' . $id, function () use ($user, $division, $id) {
            if (!is_string($_POST['reason'] ?? null)) throw new InvalidArgumentException('Enter a reason.');
            $this->modelQ()->cancel($user, $division, $id, $_POST['reason']);
        });
    }

    private function routeId($id): int {
        try {
            return QuantityInspectionRules::id($id);
        } catch (Throwable $e) {
            http_response_code(404);
            exit('Inspection not found.');
        }
    }
    // Old public mutation routes are deliberately retired. Old numeric IDs/URLs remain separate.
    public function history(): void {
        [$user, $role] = $this->legacyActor();
        try {
            if ($role === 'ZonalCoordinator') $rows = $this->workflow()->getZonalEscalations($user);
            else $rows = $this->workflow()->getDashboardData($role, $user, (int)($_SESSION[$role === 'ClubPresident'?'club_id': 'division_id'] ?? 0));
        } catch (Throwable $e) {
            http_response_code(403);
            exit('Inspection history unavailable or access denied.');
        }
        $this->view('assetinspections/legacy-history', ['inspections' => $rows, 'role' => $role]);
    }

    public function show($id = null): void {
        $this->report($id);
    }

    public function report($id = null): void {
        [$user, $role] = $this->legacyActor();
        $id = $this->routeId($id);
        try {
            $bundle = $role === 'ZonalCoordinator'?$this->workflow()->getZonalInspectionBundle($id, $user): $this->workflow()->getInspectionBundle($id, $user, $role);
        }
        catch (Throwable $e) {
            http_response_code(403);
            exit('Inspection history unavailable or access denied.');
        }
        $this->view('assetinspections/report', $bundle);
    }

    public function download($evidenceId = null): void
    {
        [$userId, $role] = $this->legacyActor();
        try {
            $file = $this->workflow()->getEvidenceForDownload((int) $evidenceId, $userId, $role);
            header('Content-Type: ' . $file['type']);
            $downloadName = basename(str_replace(chr(92), '/', (string) $file['name']));
            $downloadName = preg_replace('/[\x00-\x1F\x7F]/', '_', $downloadName) ?: 'evidence';
            $fallback = preg_replace('/[^A-Za-z0-9._ -]/', '_', $downloadName);
            header("Content-Disposition: attachment; filename=\"" . $fallback . "\"; filename*=UTF-8''" . rawurlencode($downloadName));
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store, max-age=0');
            header('Content-Length: ' . strlen($file['bytes']));
            echo $file['bytes'];
            exit;
        } catch (Throwable $e) {
            http_response_code(404);
            exit('Evidence file not found or access denied.');
        }
    }

}
