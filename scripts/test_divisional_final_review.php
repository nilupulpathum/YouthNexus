<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }

require __DIR__ . '/../app/core/Controller.php';
require __DIR__ . '/../app/core/Database.php';
require __DIR__ . '/../app/core/Model.php';
require __DIR__ . '/../app/models/DivisionalRegistrationReviewModel.php';
require __DIR__ . '/../app/controllers/ClubRegistrationApproval.php';
require __DIR__ . '/../app/controllers/EventApproval.php';

/** Verifies query shape and transaction behavior without MariaDB or email. */
class FinalReviewStatement extends PDOStatement {
    private array $params = [];
    public function __construct(private FinalReviewPDO $pdo, private bool $assetQuery) {}
    public function execute(?array $params = null): bool {
        $this->params = $params ?? [];
        return true;
    }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
        return $this->params === [21, 3] && $this->pdo->status === 'Pending'
            ? (object) ['application_id' => 21, 'proposed_division_id' => 3, 'status' => 'Pending']
            : false;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
        return $this->assetQuery && $this->params === [21, 3]
            ? [(object) ['asset_id' => 1, 'asset_name' => 'Chairs', 'quantity' => 12, 'condition' => 'Good', 'photo_path' => 'photo.png']]
            : [];
    }
}

class FinalReviewPDO extends PDO {
    public bool $transaction = false;
    public string $status = 'Pending';
    public int $commits = 0;
    public int $rollbacks = 0;
    public function __construct() {}
    public function beginTransaction(): bool { $this->transaction = true; return true; }
    public function inTransaction(): bool { return $this->transaction; }
    public function commit(): bool { $this->transaction = false; $this->commits++; return true; }
    public function rollBack(): bool { $this->transaction = false; $this->rollbacks++; return true; }
    public function prepare(string $query, array $options = []): PDOStatement|false {
        if (!str_contains($query, 'application_id = ?') || !str_contains($query, 'proposed_division_id = ?')) {
            throw new LogicException('Query is missing application or division scope');
        }
        $assetQuery = str_contains($query, 'FROM ClubAsset ca');
        if (!$assetQuery && (!$this->transaction || !str_contains($query, "a.status = 'Pending'") || !str_contains($query, 'FOR UPDATE'))) {
            throw new LogicException('Decision lookup must lock a pending application inside the transaction');
        }
        return new FinalReviewStatement($this, $assetQuery);
    }
}

class FinalReviewController extends ClubRegistrationApproval {
    public function model($model) {
        if ($model !== 'DivisionalRegistrationReviewModel') {
            throw new LogicException('Unexpected test model');
        }
        return new DivisionalRegistrationReviewModel();
    }
}

$n = 0;
function finalReviewCheck(bool $ok, string $label): void {
    global $n;
    if (!$ok) throw new RuntimeException($label);
    $n++;
    echo "PASS $label\n";
}

try {
    $pdo = new FinalReviewPDO();
    $database = (new ReflectionClass(Database::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(Database::class, 'pdo'))->setValue($database, $pdo);
    (new ReflectionProperty(Database::class, 'instance'))->setValue(null, $database);

    $model = new DivisionalRegistrationReviewModel();
    $assets = $model->assetsForApplication(21, 3);
    finalReviewCheck(count($assets) === 1 && $assets[0]->quantity === 12 && $assets[0]->photo_path === 'photo.png', 'Registration assets and photo path retained');
    finalReviewCheck($model->assetsForApplication(21, 4) === [], 'Foreign division asset lookup denied');

    $controller = new FinalReviewController();
    $decision = new ReflectionMethod(ClubRegistrationApproval::class, 'withPendingApplication');
    $_SESSION = ['division_id' => 3];
    $value = $decision->invoke($controller, 21, function ($application) use ($pdo) {
        finalReviewCheck($pdo->inTransaction() && $application->application_id === 21, 'Decision callback runs with scoped lock and transaction');
        return 'CLB-TEST';
    });
    finalReviewCheck($value === 'CLB-TEST' && $pdo->commits === 1 && !$pdo->inTransaction(), 'Successful decision commits');

    try {
        $decision->invoke($controller, 21, static function () { throw new PDOException('Simulated nominee failure'); });
        throw new LogicException('Fault was swallowed');
    } catch (PDOException $e) {
        finalReviewCheck($pdo->rollbacks === 1 && $pdo->commits === 1 && !$pdo->inTransaction(), 'Failed callback rolls back');
    }

    $_SESSION['division_id'] = 4;
    try {
        $decision->invoke($controller, 21, static function () { throw new LogicException('Unauthorized callback executed'); });
        throw new LogicException('Foreign decision accepted');
    } catch (DomainException $e) {
        finalReviewCheck($pdo->rollbacks === 2 && $pdo->commits === 1, 'Foreign division decision refused');
    }
    $_SESSION['division_id'] = 3;
    $pdo->status = 'Approved';
    try {
        $decision->invoke($controller, 21, static function () { throw new LogicException('Repeated decision executed'); });
        throw new LogicException('Repeated decision accepted');
    } catch (DomainException $e) {
        finalReviewCheck($pdo->rollbacks === 3 && $pdo->commits === 1, 'Already reviewed application refused');
    }

    finalReviewCheck($decision->isPrivate(), 'Decision helper is not a public route');
    finalReviewCheck(!DivisionalRequestGuard::validCsrf(['token'], 'token'), 'Malformed CSRF rejected');
    finalReviewCheck(DivisionalRequestGuard::validCsrf('token', 'token'), 'Valid CSRF accepted');

    echo "$n final divisional review checks passed. No database or email accessed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
