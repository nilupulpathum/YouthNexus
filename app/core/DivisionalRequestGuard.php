<?php
/** Request-time checks for the existing divisional finance/asset controllers. */
final class DivisionalRequestGuard {
    public static function validCsrf($token, $expected): bool {
        return is_string($token) && $token !== '' && is_string($expected)
            && $expected !== '' && hash_equals($expected, $token);
    }

    public static function active(PDO $pdo, int $user, int $division, string $role): bool {
        if ($user < 1 || $division < 1 || !in_array($role,
            ['DivisionalTreasurer', 'DivisionalCoordinator', 'DivisionalSecretary'], true)) return false;
        $q = $pdo->prepare("SELECT user_id FROM User WHERE user_id=? AND division_id=? AND role=? AND status='Active'");
        $q->execute([$user, $division, $role]);
        return (bool) $q->fetchColumn();
    }

    public static function enforce(): void {
        try {
            $ok = self::active(Database::getInstance()->getConnection(),
                (int)($_SESSION['user_id'] ?? 0), (int)($_SESSION['division_id'] ?? 0),
                (string)($_SESSION['user_role'] ?? ''));
        } catch (Throwable $e) {
            error_log('Divisional assignment validation failed: ' . get_class($e));
            http_response_code(503);
            exit('Unable to verify your officer assignment.');
        }
        if (!$ok) {
            http_response_code(403);
            exit('Your officer assignment is no longer valid. Sign in again.');
        }
    }
}
