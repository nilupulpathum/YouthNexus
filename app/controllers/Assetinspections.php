<?php

class Assetinspections extends Controller
{
    private const ROLES = ['DivisionalTreasurer', 'ClubPresident', 'DivisionalCoordinator'];

    private function actor(bool $allowZonal = false): array
    {
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        $role = (string) ($_SESSION['user_role'] ?? '');
        if ($userId < 1) $this->redirect('auth/signin');
        if (!in_array($role, self::ROLES, true) && !($allowZonal && $role === 'ZonalCoordinator')) $this->redirect('home');
        return [$userId, $role];
    }

    private function scopeId(string $role): int
    {
        $scope = $role === 'ClubPresident'
            ? (int) ($_SESSION['club_id'] ?? 0)
            : (int) ($_SESSION['division_id'] ?? 0);
        if ($scope < 1) {
            http_response_code(403);
            exit('Your account is not assigned to the required club or division.');
        }
        return $scope;
    }

    private function verifyCsrf(): bool
    {
        $token = $_POST['csrf_token'] ?? null;
        $expected = $_SESSION['csrf_token'] ?? null;
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
            && is_string($token) && is_string($expected)
            && $token !== '' && $expected !== ''
            && hash_equals($expected, $token);
    }

    private function publicError(Throwable $error): string
    {
        if ($error instanceof InvalidArgumentException
            || ($error instanceof RuntimeException && !($error instanceof PDOException))) {
            return $error->getMessage();
        }
        error_log('Asset inspection operation failed: ' . get_class($error));
        return 'Unable to complete the inspection operation. Please try again.';
    }

    private function flash(string $type, string $message): void
    {
        $_SESSION['asset_inspection_flash'] = ['type' => $type, 'message' => $message];
    }

    private function pullFlash(): ?array
    {
        $flash = $_SESSION['asset_inspection_flash'] ?? null;
        unset($_SESSION['asset_inspection_flash']);
        return is_array($flash) ? $flash : null;
    }

    private function workflow(): AssetInspectionWorkflowModel
    {
        return $this->model('AssetInspectionWorkflowModel');
    }

    public function index(): void
    {
        [$userId, $role] = $this->actor(true);
        if ($role === 'ZonalCoordinator') {
            header('Cache-Control: private, no-store');
            $this->view('assetinspections/escalations',['inspections'=>$this->workflow()->getZonalEscalations($userId),'flash'=>$this->pullFlash()]);
            return;
        }
        $scopeId = $this->scopeId($role);
        if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        $inspectionModel = $this->model('AssetInspectionModel');
        $data = [
            'inspections' => $this->workflow()->getDashboardData($role, $userId, $scopeId),
            'role' => $role,
            'csrfToken' => $_SESSION['csrf_token'],
            'flash' => $this->pullFlash(),
            'userName' => $_SESSION['user_name'] ?? 'YouthNexus User',
            'userRole' => $role,
            'userEmail' => $_SESSION['user_email'] ?? '',
            'eligibleClubs' => $role === 'DivisionalTreasurer' ? $inspectionModel->getEligibleClubs($scopeId) : [],
            'eligiblePresidents' => $role === 'DivisionalTreasurer' ? $inspectionModel->getEligiblePresidents($scopeId) : [],
            'eligibleCoordinators' => $role === 'DivisionalTreasurer' ? $inspectionModel->getEligibleCoordinators($scopeId) : [],
        ];
        $this->view('assetinspections/index', $data);
    }

    public function show($inspectionId = null): void
    {
        [$userId, $role] = $this->actor(true);
        if ($role === 'ZonalCoordinator') header('Cache-Control: private, no-store');
        $inspectionId = (int) $inspectionId;
        if ($inspectionId < 1) $this->redirect('assetinspections');
        if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        try {
            $bundle = $role === 'ZonalCoordinator' ? $this->workflow()->getZonalInspectionBundle($inspectionId,$userId) : $this->workflow()->getInspectionBundle($inspectionId, $userId, $role);
        } catch (Throwable $e) {
            http_response_code(403);
            exit('You are not authorised to view this inspection.');
        }

        $failed = $_SESSION['asset_inspection_failed_observation'] ?? null;
        $restoredObservations = [];
        if (is_array($failed) && ($failed['user_id'] ?? null) === $userId
            && ($failed['inspection_id'] ?? null) === $inspectionId && $role === 'DivisionalTreasurer') {
            $restoredObservations = $failed['items'] ?? [];
            unset($_SESSION['asset_inspection_failed_observation']);
        }
        $this->view('assetinspections/show', $bundle + [
            'restoredObservations' => $restoredObservations,
            'role' => $role,
            'csrfToken' => $_SESSION['csrf_token'],
            'flash' => $this->pullFlash(),
            'userName' => $_SESSION['user_name'] ?? 'YouthNexus User',
            'userRole' => $role,
            'userEmail' => $_SESSION['user_email'] ?? '',
        ]);
    }

    public function report($inspectionId = null): void
    {
        [$userId, $role] = $this->actor(true);
        if (!is_scalar($inspectionId) || !preg_match('/^[1-9][0-9]*$/D', (string)$inspectionId)) {
            http_response_code(404); exit('Inspection not found.');
        }
        try {
            $bundle = $role === 'ZonalCoordinator' ? $this->workflow()->getZonalInspectionBundle((int)$inspectionId,$userId) : $this->workflow()->getInspectionBundle((int)$inspectionId, $userId, $role);
        } catch (Throwable $e) {
            http_response_code(403); exit('You are not authorised to view this inspection.');
        }
        header('Cache-Control: private, no-store');
        $this->view('assetinspections/report', $bundle);
    }

    public function create(): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'DivisionalTreasurer') $this->redirect('assetinspections');
        if (!$this->verifyCsrf()) {
            $this->flash('error', 'The request could not be verified. Please try again.');
            $this->redirect('assetinspections');
        }

        $inspectionId = 0;
        try {
            $date = trim((string) ($_POST['inspection_date'] ?? ''));
            $clubId = (int) ($_POST['club_id'] ?? 0);
            $inspectionId = $this->model('AssetInspectionModel')->createInspection(
                (int) $_SESSION['division_id'],
                $clubId,
                $userId,
                $date,
                !empty($_POST['president_id']) ? (int) $_POST['president_id'] : null,
                $_SERVER['REMOTE_ADDR'] ?? null,
                substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
                !empty($_POST['coordinator_id']) ? (int) $_POST['coordinator_id'] : null,
                !empty($_POST['original_inspection_id']) ? (int) $_POST['original_inspection_id'] : null,
                trim((string) ($_POST['reinspection_reason'] ?? ''))
            );

            $snapshot = $this->workflow()->completeSourceSnapshot($inspectionId, $userId);
            $this->flash('success', 'Inspection created and source inventory snapshotted (' . (int) $snapshot['total_items'] . ' source items).');
            $this->redirect('assetinspections/show/' . $inspectionId);
        } catch (Throwable $e) {
            $this->flash('error', $this->publicError($e));
            $this->redirect($inspectionId > 0 ? 'assetinspections/show/' . $inspectionId : 'assetinspections');
        }
    }

    public function snapshot($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'DivisionalTreasurer') $this->redirect('assetinspections');
        $this->postOrRedirect((int) $inspectionId, function () use ($inspectionId, $userId): void {
            $result = $this->workflow()->completeSourceSnapshot((int) $inspectionId, $userId);
            $this->flash('success', 'Source inventory snapshot completed (' . (int) $result['total_items'] . ' items).');
        });
    }

    public function cancel($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'DivisionalTreasurer') $this->redirect('assetinspections');
        $this->postOrRedirect((int) $inspectionId, function () use ($inspectionId, $userId): void {
            $this->workflow()->cancelDraftInspection(
                (int) $inspectionId, $userId, (string) ($_POST['reason'] ?? '')
            );
        });
    }

    public function saveobservations($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'DivisionalTreasurer') $this->redirect('assetinspections');
        $inspectionId = (int) $inspectionId;
        if (!$this->verifyCsrf()) {
            $this->flash('error', 'The request could not be verified. Please try again.');
            $this->redirect('assetinspections/show/' . $inspectionId);
        }
        // Verify access before retaining any submitted values. Model authorization remains authoritative.
        try {
            $bundle = $this->workflow()->getInspectionBundle($inspectionId, $userId, $role);
        } catch (Throwable $e) {
            http_response_code(403);
            exit('You are not authorised to update this inspection.');
        }
        $items = (array) ($_POST['items'] ?? []);
        $allowed = array_map(static fn($item) => (int) $item->inspection_item_id, $bundle['items']);
        $retained = [];
        foreach ($items as $id => $row) {
            if (!in_array((int)$id, $allowed, true) || !is_array($row)) continue;
            foreach (['physical_quantity','qty_excellent','qty_good','qty_fair','qty_poor','verification_status','storage_location','custodian_name','treasurer_notes','location_breakdown','observed_asset_tags'] as $field) {
                if (isset($row[$field]) && is_string($row[$field])) $retained[(int)$id][$field] = substr($row[$field], 0, 8000);
            }
            $retained[(int)$id]['verification_issues'] = [];
            if (isset($row['verification_issues']) && is_array($row['verification_issues'])) {
                $retained[(int)$id]['verification_issues'] = array_slice(array_values(array_filter($row['verification_issues'], 'is_string')), 0, 7);
            }
        }
        $fragment = count($retained) === 1 ? '#inspection-item-' . array_key_first($retained) : '#inspection-observations';
        unset($_SESSION['asset_inspection_failed_observation']);
        try {
            $this->workflow()->saveObservations($inspectionId, $userId, $items);
            $this->flash('success', 'Observation saved.');
        } catch (Throwable $e) {
            if ($bundle['inspection']->status === 'Draft' && $retained) {
                $_SESSION['asset_inspection_failed_observation'] = ['user_id'=>$userId, 'inspection_id'=>$inspectionId, 'items'=>$retained];
            }
            $this->flash('error', $this->publicError($e));
        }
        $this->redirect('assetinspections/show/' . $inspectionId . $fragment);
    }

    public function adddiscovered($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'DivisionalTreasurer') $this->redirect('assetinspections');
        $this->postOrRedirect((int) $inspectionId, function () use ($inspectionId, $userId): void {
            $this->workflow()->addDiscoveredItem((int) $inspectionId, $userId, $_POST);
        });
    }

    public function generatefindings($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'DivisionalTreasurer') $this->redirect('assetinspections');
        $this->postOrRedirect((int) $inspectionId, function () use ($inspectionId, $userId): void {
            $count = $this->workflow()->generateFindings((int) $inspectionId, $userId, ($_POST['confirm_empty'] ?? '') === '1');
            $this->flash('success', $count . ' new finding(s) generated. Existing findings were preserved.');
        });
    }

    public function resetfindings($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'DivisionalTreasurer') $this->redirect('assetinspections');
        $this->postOrRedirect((int)$inspectionId, fn() => $this->workflow()->resetDraftFindings((int)$inspectionId,$userId));
    }

    public function proposecorrective($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'DivisionalTreasurer') $this->redirect('assetinspections');
        $this->postOrRedirect((int)$inspectionId, function () use ($inspectionId,$userId): void {
            foreach (['finding_id','action_type','notes','responsible_party','due_date','registration_mode','registration_catalog','acquisition_reference'] as $field) {
                if (isset($_POST[$field]) && !is_string($_POST[$field])) throw new InvalidArgumentException('Invalid corrective proposal fields.');
            }
            $this->workflow()->proposeCorrectiveAction((int)$inspectionId,(int)($_POST['finding_id'] ?? 0),$userId,(string)($_POST['action_type'] ?? ''),(string)($_POST['notes'] ?? ''),(string)($_POST['responsible_party'] ?? 'Treasurer'),$_POST['due_date'] ?? null,(string)($_POST['registration_mode'] ?? ''),(string)($_POST['registration_catalog'] ?? ''),(string)($_POST['acquisition_reference'] ?? ''));
        }, '#inspection-corrective');
    }

    public function clubcorrective($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'ClubPresident') $this->redirect('assetinspections');
        $this->postOrRedirect((int)$inspectionId, function () use ($inspectionId,$userId): void {
            foreach (['action_id','operation','notes','action_revision','evidence_id'] as $field) {
                if (isset($_POST[$field]) && !is_string($_POST[$field])) throw new InvalidArgumentException('Invalid corrective report fields.');
            }
            if (!preg_match('/^[1-9][0-9]*$/D', $_POST['action_id'] ?? '') || (string)(int)$_POST['action_id'] !== $_POST['action_id']) throw new InvalidArgumentException('Select a valid corrective action.');
            $evidenceId = $_POST['evidence_id'] ?? '';
            if ($evidenceId !== '' && (!preg_match('/^[1-9][0-9]*$/D', $evidenceId) || (string)(int)$evidenceId !== $evidenceId)) throw new InvalidArgumentException('Select valid completion evidence.');
            $this->workflow()->reportClubCorrective((int)$inspectionId,(int)($_POST['action_id'] ?? 0),$userId,(string)($_POST['operation'] ?? ''),(string)($_POST['notes'] ?? ''),(string)($_POST['action_revision'] ?? ''),$evidenceId === '' ? null : (int)$evidenceId);
        }, '#inspection-corrective');
    }

    public function clubcorrectiveevidence($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'ClubPresident') $this->redirect('assetinspections');
        $this->postOrRedirect((int)$inspectionId, function () use ($inspectionId,$userId): void {
            foreach (['finding_id','action_id','caption','action_revision'] as $field) {
                if (isset($_POST[$field]) && !is_string($_POST[$field])) throw new InvalidArgumentException('Invalid corrective evidence fields.');
            }
            foreach (['finding_id','action_id'] as $field) {
                $value = $_POST[$field] ?? '';
                if (!preg_match('/^[1-9][0-9]*$/D', $value) || (string)(int)$value !== $value) throw new InvalidArgumentException('Select a valid corrective evidence target.');
            }
            $this->workflow()->uploadEvidence((int)$inspectionId,$userId,'ClubPresident',$_FILES['evidence'] ?? [],null,(int)($_POST['finding_id'] ?? 0),null,(string)($_POST['caption'] ?? ''),(int)($_POST['action_id'] ?? 0),(string)($_POST['action_revision'] ?? ''));
        }, '#inspection-corrective');
    }

    public function progresscorrective($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if (!in_array($role,['DivisionalTreasurer','DivisionalCoordinator'],true)) $this->redirect('assetinspections');
        $this->postOrRedirect((int)$inspectionId, fn() => $this->workflow()->progressCorrectiveAction((int)$inspectionId,(int)($_POST['action_id'] ?? 0),$userId,$role,(string)($_POST['operation'] ?? ''),(string)($_POST['notes'] ?? ''), is_string($_POST['action_revision'] ?? null) ? $_POST['action_revision'] : ''), '#inspection-corrective');
    }

    public function submit($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'DivisionalTreasurer') $this->redirect('assetinspections');
        $this->postOrRedirect((int) $inspectionId, function () use ($inspectionId, $userId): void {
            // Re-run generation before submission. It is idempotent and makes
            // sure no discrepancy is missed if the Treasurer skipped the button.
            $this->workflow()->generateFindings((int) $inspectionId, $userId);
            $this->workflow()->submitInspection((int) $inspectionId, $userId);
        });
    }

    public function respond($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'ClubPresident') $this->redirect('assetinspections');
        $findingId = (int) ($_POST['finding_id'] ?? 0);
        $this->postOrRedirect((int) $inspectionId, function () use ($inspectionId, $findingId, $userId): void {
            $responseId = $this->workflow()->submitPresidentResponse(
                (int) $inspectionId, $findingId, $userId,
                (string) ($_POST['explanation'] ?? ''),
                (string) ($_POST['response_round_token'] ?? '')
            );
            if (isset($_FILES['evidence']) && ($_FILES['evidence']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                try {
                    $this->workflow()->uploadEvidence(
                        (int) $inspectionId, $userId, 'ClubPresident', $_FILES['evidence'],
                        null, $findingId, $responseId, (string) ($_POST['caption'] ?? '')
                    );
                } catch (Throwable $uploadError) {
                    // The response is already committed. Report the partial outcome truthfully.
                    $this->flash('warning', 'Your response was submitted, but the evidence file was not attached: ' . $this->publicError($uploadError));
                    return;
                }
            }
        });
    }

    public function confirmno($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'ClubPresident') $this->redirect('assetinspections');
        $this->postOrRedirect((int) $inspectionId, function () use ($inspectionId, $userId): void {
            $this->workflow()->confirmNoDiscrepancies((int) $inspectionId, $userId);
        });
    }

    public function review($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'DivisionalCoordinator') $this->redirect('assetinspections');
        $this->postOrRedirect((int) $inspectionId, function () use ($inspectionId, $userId): void {
            $this->workflow()->openCoordinatorReview((int) $inspectionId, $userId);
        });
    }

    public function clarification($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'DivisionalCoordinator') $this->redirect('assetinspections');
        $this->postOrRedirect((int) $inspectionId, function () use ($inspectionId, $userId): void {
            $targets = $_POST['finding_ids'] ?? [];
            if (!is_array($targets) || !is_string($_POST['prompt'] ?? null)) {
                throw new InvalidArgumentException('Select pending findings and enter a clarification request.');
            }
            $this->workflow()->requestClarification((int) $inspectionId, $userId, $_POST['prompt'], $targets);
        });
    }

    public function decide($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'DivisionalCoordinator') $this->redirect('assetinspections');
        $findingId = (int) ($_POST['finding_id'] ?? 0);
        $this->postOrRedirect((int) $inspectionId, function () use ($inspectionId, $findingId, $userId): void {
            $this->workflow()->decideFinding(
                (int) $inspectionId, $findingId, $userId,
                (string) ($_POST['decision'] ?? ''), (string) ($_POST['notes'] ?? '')
            );
        });
    }

    public function finalize($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'DivisionalCoordinator') $this->redirect('assetinspections');
        $this->postOrRedirect((int) $inspectionId, function () use ($inspectionId, $userId): void {
            $this->workflow()->finalizeCoordinatorReview(
                (int) $inspectionId, $userId,
                (string) ($_POST['outcome'] ?? ''), (string) ($_POST['notes'] ?? '')
            );
        });
    }

    public function zonalreview($inspectionId = null): void
    {
        [$userId,$role] = $this->actor(true);
        if ($role !== 'ZonalCoordinator') $this->redirect('assetinspections');
        $this->postOrRedirect((int)$inspectionId,function () use ($inspectionId,$userId): void {
            foreach (['outcome','notes','review_revision'] as $key) {
                if (!isset($_POST[$key]) || !is_string($_POST[$key])) throw new InvalidArgumentException('Invalid review form.');
            }
            $this->workflow()->recordZonalReview((int)$inspectionId,$userId,$_POST['outcome'],$_POST['notes'],$_POST['review_revision']);
        },'#inspection-zonal-review');
    }

    public function resolveescalation($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'DivisionalCoordinator') $this->redirect('assetinspections');
        $this->postOrRedirect((int) $inspectionId, function () use ($inspectionId, $userId): void {
            $this->workflow()->resolveEscalation(
                (int) $inspectionId, $userId,
                (string) ($_POST['outcome'] ?? ''), (string) ($_POST['notes'] ?? ''),
                is_string($_POST['review_revision'] ?? null) ? $_POST['review_revision'] : ''
            );
        });
    }

    public function reconcilewithdraw($inspectionId = null): void
    {
        [$userId,$role] = $this->actor();
        if ($role !== 'DivisionalTreasurer') $this->redirect('assetinspections');
        $this->postOrRedirect((int)$inspectionId, fn() => $this->workflow()->withdrawReconciliation((int)$inspectionId,(int)($_POST['source_item_id'] ?? 0),$userId));
    }

    public function reconcilepropose($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'DivisionalTreasurer') $this->redirect('assetinspections');
        $this->postOrRedirect((int) $inspectionId, function () use ($inspectionId, $userId): void {
            $this->workflow()->proposeReconciliation(
                (int) $inspectionId, (int) ($_POST['source_item_id'] ?? 0),
                (int) ($_POST['target_item_id'] ?? 0), (int) ($_POST['quantity'] ?? 0), $userId
            );
        });
    }

    public function reconcileddecide($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        if ($role !== 'DivisionalCoordinator') $this->redirect('assetinspections');
        $this->postOrRedirect((int) $inspectionId, function () use ($inspectionId, $userId): void {
            $decision = $_POST['decision'] ?? '';
            if (!in_array($decision, ['approve', 'reject'], true)) {
                throw new InvalidArgumentException('Select a valid reconciliation decision.');
            }
            $this->workflow()->decideReconciliation(
                (int) $inspectionId, (int) ($_POST['source_item_id'] ?? 0), $userId,
                $decision === 'approve', (string) ($_POST['notes'] ?? '')
            );
        }, '#inspection-reconciliation');
    }

    public function evidence($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        $this->postOrRedirect((int) $inspectionId, function () use ($inspectionId, $userId, $role): void {
            $itemId = !empty($_POST['inspection_item_id']) ? (int) $_POST['inspection_item_id'] : null;
            $findingId = !empty($_POST['finding_id']) ? (int) $_POST['finding_id'] : null;
            $responseId = !empty($_POST['response_id']) ? (int) $_POST['response_id'] : null;

            // The Evidence Files selector uses a single typed target so users can
            // choose either an inspection item (including a discovered asset) or
            // a finding without accidentally submitting both attachment targets.
            $target = trim((string) ($_POST['evidence_target'] ?? ''));
            if ($target !== '') {
                if (preg_match('/^item:([1-9][0-9]*)$/', $target, $match)) {
                    $itemId = (int) $match[1];
                    $findingId = null;
                    $responseId = null;
                } elseif (preg_match('/^finding:([1-9][0-9]*)$/', $target, $match)) {
                    $itemId = null;
                    $findingId = (int) $match[1];
                    $responseId = null;
                } else {
                    throw new InvalidArgumentException('Select a valid inspection item or finding for this evidence file.');
                }
            }
            $this->workflow()->uploadEvidence(
                (int) $inspectionId, $userId, $role, $_FILES['evidence'] ?? [],
                $itemId, $findingId, $responseId, (string) ($_POST['caption'] ?? '')
            );
        });
    }

    public function replaceevidence($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        $this->postOrRedirect((int) $inspectionId, function () use ($inspectionId, $userId, $role): void {
            $newId = $this->workflow()->replaceEvidence(
                (int) $inspectionId,
                (int) ($_POST['evidence_id'] ?? 0),
                $userId,
                $role,
                $_FILES['evidence'] ?? [],
                (string) ($_POST['caption'] ?? '')
            );
            $this->flash('success', 'Evidence replaced. The previous file remains in the inspection history.');
        });
    }

    public function removeevidence($inspectionId = null): void
    {
        [$userId, $role] = $this->actor();
        $this->postOrRedirect((int) $inspectionId, function () use ($inspectionId, $userId, $role): void {
            $this->workflow()->removeEvidence(
                (int) $inspectionId,
                (int) ($_POST['evidence_id'] ?? 0),
                $userId,
                $role
            );
            $this->flash('success', 'Evidence removed from the active list. The file remains available in inspection history.');
        });
    }

    public function download($evidenceId = null): void
    {
        [$userId, $role] = $this->actor(true);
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

    private function postOrRedirect(int $inspectionId, callable $operation, string $fragment = ''): void
    {
        if (!$this->verifyCsrf()) {
            $this->flash('error', 'The request could not be verified. Please try again.');
        } else {
            try {
                $operation();
                if (!isset($_SESSION['asset_inspection_flash'])) {
                    $this->flash('success', 'The inspection update was saved.');
                }
            } catch (Throwable $e) {
                $this->flash('error', $this->publicError($e));
            }
        }
        $this->redirect($inspectionId > 0 ? 'assetinspections/show/' . $inspectionId . $fragment : 'assetinspections');
    }
}
