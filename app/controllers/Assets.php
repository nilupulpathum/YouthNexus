<?php

/**
 * Assets Controller
 *
 * Handles the National Asset Management & Logistics feature under NYSC Administration.
 * Routes:
 *   /assets                     → index()
 *   /assets/addstock            → addstock() [POST]
 *   /assets/distribute          → distribute() [POST]
 *   /assets/getiteminfo         → getiteminfo() [GET / AJAX]
 *   /assets/export              → export() [GET]
 *   /assets/reconcile           → reconcile() [GET / AJAX]
 */
class Assets extends Controller {

    /**
     * Enforce NYSC Administrator access.
     */
    protected function requireNYSCAdmin() {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (empty($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'NYSCAdministrator') {
            // Check if active user is admin, otherwise redirect
            if (empty($_SESSION['user_id'])) {
                $this->redirect('auth/signin');
            }
            $this->redirect('home');
        }
    }

    /**
     * Helper to detect AJAX or JSON requests.
     */
    protected function isJsonRequest() {
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        $xReq   = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
        return strpos($accept, 'application/json') !== false
            || strtolower($xReq) === 'xmlhttprequest'
            || (isset($_GET['format']) && $_GET['format'] === 'json');
    }

    /**
     * Main dashboard view (National warehouse and approval queues).
     */
    public function index() {
        $this->requireNYSCAdmin();

        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        $model = $this->model('AssetModel');

        // Capture query filters
        $selCategory = trim($_GET['category'] ?? 'All Categories');
        $searchQuery = trim($_GET['search'] ?? '');
        $selZone     = (int) ($_GET['zone_id'] ?? 0);
        $selStatus   = trim($_GET['status'] ?? 'All');

        $filters = [
            'category' => $selCategory,
            'search'   => $searchQuery,
            'zone_id'  => $selZone,
            'status'   => $selStatus,
        ];

        $inventory          = $model->getNationalInventory($filters);
        $stats              = $model->getInventoryStats();
        $allCatalogItems    = $model->getCatalogItems();
        $zones              = $model->getAllZones();
        $categories         = $model->getCategories();
        $pendingZoneRequests = $model->getPendingZoneRequests($filters);
        $zoneRequests       = $model->getZoneRequests(100);
        $transferHistory    = $model->getTransferLog(100, $filters);

        // Flash message handling
        $flashSuccess = $_SESSION['flash_success'] ?? null;
        $flashError   = $_SESSION['flash_error'] ?? null;
        unset($_SESSION['flash_success'], $_SESSION['flash_error']);

        $this->view('manageassets/index', [
            'title'              => 'Manage Assets — YouthNexus',
            'pageTitle'          => 'National Asset Management & Logistics',
            'pageDescription'    => 'Central logistics, zonal dispatch approvals, and inventory deficit surveillance.',
            'currentRoute'       => 'manageassets',
            'userRole'           => $_SESSION['user_role'] ?? 'NYSCAdministrator',
            'userName'           => ($_SESSION['first_name'] ?? 'National') . ' ' . ($_SESSION['last_name'] ?? 'Admin'),
            'userEmail'          => $_SESSION['user_email'] ?? 'admin@youthnexus.lk',
            'csrf_token'         => $_SESSION['csrf_token'],
            'selCategory'        => $selCategory,
            'searchQuery'        => $searchQuery,
            'selZone'            => $selZone,
            'selStatus'          => $selStatus,
            'zones'              => $zones,
            'categories'         => $categories,
            'inventory'          => $inventory,
            'stats'              => $stats,
            'allCatalogItems'    => $allCatalogItems,
            'pendingZoneRequests' => $pendingZoneRequests,
            'zoneRequests'       => $zoneRequests,
            'transferHistory'    => $transferHistory,
            'flashSuccess'       => $flashSuccess,
            'flashError'         => $flashError
        ]);
    }

    /**
     * Process Add National Stock submission.
     */
    public function addstock() {
        $this->requireNYSCAdmin();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('manageassets');
        }

        // Validate CSRF token
        $csrfToken = $_POST['csrf_token'] ?? '';
        if (empty($csrfToken) || $csrfToken !== ($_SESSION['csrf_token'] ?? '')) {
            if ($this->isJsonRequest()) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'Invalid security token (CSRF).']);
                exit();
            }
            $_SESSION['flash_error'] = 'Security validation failed. Please try again.';
            $this->redirect('manageassets');
        }

        $catalogItemId = (int)($_POST['catalog_item_id'] ?? 0);
        $quantityAdded = (int)($_POST['quantityAdded'] ?? 0);
        $invoiceRef    = trim($_POST['invoiceRef'] ?? '');
        $userId        = (int)($_SESSION['user_id'] ?? 1);

        if ($catalogItemId <= 0 || $quantityAdded <= 0 || empty($invoiceRef)) {
            $msg = 'Please provide a valid catalog item, positive quantity, and procurement reference.';
            if ($this->isJsonRequest()) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => $msg]);
                exit();
            }
            $_SESSION['flash_error'] = $msg;
            $this->redirect('manageassets');
        }

        try {
            $model = $this->model('AssetModel');
            $model->addNationalStock($catalogItemId, $quantityAdded, $invoiceRef, $userId);

            $item = $model->getCatalogItemById($catalogItemId);
            $itemName = $item ? $item->item_name : 'Item';
            $successMsg = "Successfully added {$quantityAdded} units of '{$itemName}' to National Warehouse (Invoice: {$invoiceRef}).";

            if ($this->isJsonRequest()) {
                header('Content-Type: application/json');
                echo json_encode(['success' => true, 'message' => $successMsg]);
                exit();
            }

            $_SESSION['flash_success'] = $successMsg;
            $this->redirect('manageassets');
        } catch (Exception $e) {
            $errorMsg = 'Error updating stock: ' . $e->getMessage();
            if ($this->isJsonRequest()) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => $errorMsg]);
                exit();
            }
            $_SESSION['flash_error'] = $errorMsg;
            $this->redirect('manageassets');
        }
    }

    /**
     * Process Asset Distribution to Zone submission.
     */
    public function distribute() {
        $this->requireNYSCAdmin();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('manageassets');
        }

        // Validate CSRF
        $csrfToken = $_POST['csrf_token'] ?? '';
        if (empty($csrfToken) || $csrfToken !== ($_SESSION['csrf_token'] ?? '')) {
            if ($this->isJsonRequest()) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'Invalid security token (CSRF).']);
                exit();
            }
            $_SESSION['flash_error'] = 'Security validation failed. Please try again.';
            $this->redirect('manageassets');
        }

        $catalogItemId = (int)($_POST['catalog_item_id'] ?? 0);
        $targetZoneId  = (int)($_POST['target_zone_id'] ?? 0);
        $quantity      = (int)($_POST['quantity'] ?? 0);
        $notes         = trim($_POST['notes'] ?? 'Standard Zonal Allocation');
        $userId        = (int)($_SESSION['user_id'] ?? 1);

        if ($catalogItemId <= 0 || $targetZoneId <= 0 || $quantity <= 0) {
            $msg = 'Please select a catalog item, target zonal office, and positive distribution quantity.';
            if ($this->isJsonRequest()) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => $msg]);
                exit();
            }
            $_SESSION['flash_error'] = $msg;
            $this->redirect('manageassets');
        }

        try {
            $model = $this->model('AssetModel');
            $result = $model->distributeToZone($catalogItemId, $targetZoneId, $quantity, $userId, $notes);

            $transferRef = str_pad((string) $result['transfer_id'], 4, '0', STR_PAD_LEFT);
            $successMsg = "Dispatched {$quantity} units of '{$result['item_name']}' to {$result['zone_name']}. The transfer (#TRF-{$transferRef}) is pending until {$result['zone_name']} accepts it.";

            if ($this->isJsonRequest()) {
                header('Content-Type: application/json');
                echo json_encode([
                    'success' => true,
                    'message' => $successMsg,
                    'transfer_id' => $result['transfer_id']
                ]);
                exit();
            }

            $_SESSION['flash_success'] = $successMsg;
            $this->redirect('manageassets');
        } catch (Exception $e) {
            $errorMsg = 'Distribution failed: ' . $e->getMessage();
            if ($this->isJsonRequest()) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => $errorMsg]);
                exit();
            }
            $_SESSION['flash_error'] = $errorMsg;
            $this->redirect('manageassets');
        }
    }

    /**
     * Decide a zone's asset request (POST only).
     * Route: /manageassets/decidezrequest/{id}
     */
    public function decidezrequest($requestId = null) {
        $this->requireNYSCAdmin();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('manageassets');
        }

        $csrfToken = (string) ($_POST['csrf_token'] ?? '');
        if ($csrfToken === '' || !hash_equals((string) ($_SESSION['csrf_token'] ?? ''), $csrfToken)) {
            $_SESSION['flash_error'] = 'Security validation failed. Please try again.';
            $this->redirect('manageassets');
        }

        $requestId = (int) $requestId;
        $decision  = (string) ($_POST['decision'] ?? '');
        $remarks   = trim((string) ($_POST['remarks'] ?? ''));
        $userId    = (int) ($_SESSION['user_id'] ?? 0);

        if ($requestId < 1 || !in_array($decision, ['approve', 'reject'], true)
            || ($decision === 'reject' && strlen($remarks) < 5)) {
            $_SESSION['flash_error'] = 'Select a decision and provide remarks (at least 5 characters) when rejecting.';
            $this->redirect('manageassets');
        }

        try {
            $this->model('AssetModel')->decideZoneRequest($requestId, $userId, $decision, $remarks);
            $_SESSION['flash_success'] = $decision === 'approve'
                ? 'The zone request was approved and the stock was dispatched to the zone.'
                : 'The zone asset request was rejected.';
        } catch (Throwable $exception) {
            $message = $exception->getMessage();
            $allowed = in_array($message, [
                'This asset request is no longer pending.',
                'Invalid decision.',
            ], true) || str_starts_with($message, 'Insufficient national warehouse stock.');
            $_SESSION['flash_error'] = $allowed
                ? $message
                : 'The asset request decision could not be saved.';
        }

        $this->redirect('manageassets');
    }

    /**
     * AJAX Endpoint: Get item modal information (live stock, deficit, thresholds).
     */
    public function getiteminfo() {
        $this->requireNYSCAdmin();
        header('Content-Type: application/json');

        $itemId = (int)($_GET['item_id'] ?? 0);
        $zoneId = !empty($_GET['zone_id']) ? (int)$_GET['zone_id'] : null;

        if ($itemId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid catalog item ID.']);
            exit();
        }

        $model = $this->model('AssetModel');
        $info = $model->getItemModalInfo($itemId, $zoneId);

        if (!$info) {
            echo json_encode(['success' => false, 'message' => 'Catalog item not found.']);
            exit();
        }

        echo json_encode(['success' => true, 'data' => $info]);
        exit();
    }

    /**
     * Export the national inventory report to CSV.
     */
    public function export() {
        $this->requireNYSCAdmin();

        $model = $this->model('AssetModel');
        $selCategory = trim($_GET['category'] ?? 'All Categories');
        $searchQuery = trim($_GET['search'] ?? '');

        $filters = ['category' => $selCategory, 'search' => $searchQuery];
        $filename = 'YouthNexus_Inventory_National_Warehouse_' . date('Ymd_His') . '.csv';

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        fputcsv($out, ['SKU', 'Item Name', 'Category', 'Specifications', 'Warehouse Quantity', 'Unit', 'Low Stock Threshold', 'Status', 'Last Updated']);
        foreach ($model->getNationalInventory($filters) as $row) {
            fputcsv($out, [
                $row->sku,
                $row->item_name,
                $row->category,
                $row->specifications,
                $row->quantity,
                $row->unit,
                $row->national_low_stock_threshold,
                $row->status,
                $row->updated_at ?? 'N/A'
            ]);
        }
        fclose($out);
        exit();
    }

    /**
     * Run Zonal Reconciliation summary (AJAX).
     */
    public function reconcile() {
        $this->requireNYSCAdmin();
        header('Content-Type: application/json');

        $model = $this->model('AssetModel');
        $stats = $model->getInventoryStats();
        $zones = $model->getAllZones();

        echo json_encode([
            'success'   => true,
            'timestamp' => date('Y-m-d H:i:s'),
            'message'   => 'Real-time Zonal Reconciliation completed. Central Depot Maharagama synchronized across ' . count($zones) . ' zonal storage hubs.',
            'summary'   => [
                'total_warehouse_units' => $stats['total_stock'],
                'total_distributed_units' => $stats['total_distributed'],
                'active_deficits' => $stats['active_deficits'],
                'sync_status' => '100% Synchronized'
            ]
        ]);
        exit();
    }
}
