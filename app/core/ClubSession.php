<?php

/**
 * ClubSession — current-account and Club permission check (P0.1).
 *
 * A role cached in $_SESSION at sign-in can outlive a demotion, suspension
 * or disbandment. Every Club guard refreshes the signed-in identity against
 * the current database row before enforcing role and scope, and Auth::verify()
 * rechecks the pending login through loginDecision() before establishing
 * the session.
 *
 * This class never redirects or exits; controllers decide how to refuse.
 * Lookups are memoised per user id so several guards in one request share a
 * single database read. Test doubles can be injected with setLookup().
 * The parameter is deliberately untyped so this file loads before
 * Controller in every entry point; only instanceof is used.
 */
final class ClubSession {

    /** Club-tier roles whose permissions depend on the current Club assignment. */
    public const CLUB_ROLES = ['ClubPresident', 'ClubSecretary', 'ClubTreasurer', 'ClubMember', 'Member'];

    /** Club statuses that keep executive and member access. */
    private const ACTIVE_CLUB = ['Active', 'Flagged'];

    /** @var array<int, object|false> hierarchy rows per user id */
    private static $rows = [];

    /** @var array<int, array> decisions per user id */
    private static $decisions = [];

    /** @var callable|null test lookup override: fn(int $userId) */
    private static $lookup = null;

    /** @var int lookups performed (tests assert a single refresh per request) */
    private static $lookupCount = 0;

    public static function setLookup($lookup): void {
        self::$lookup = $lookup;
        self::reset();
    }

    public static function reset(): void {
        self::$rows = [];
        self::$decisions = [];
        self::$lookupCount = 0;
    }

    public static function lookupCount(): int {
        return self::$lookupCount;
    }

    /**
     * Memoised decision for the signed-in user, refreshing the cached role
     * and hierarchy together. Syncs $_SESSION to the database truth so a
     * stale form can never act under a previous club assignment.
     *
     * @param object|null $controller owning controller for model loading
     * @return array{verified: bool, ok: bool, reason: string, role: ?string, club_id: ?int, club_ok: bool}
     */
    public static function current($controller = null): array {
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        if ($userId < 1) {
            return ['verified' => true, 'ok' => false, 'reason' => 'anonymous', 'role' => null, 'club_id' => null, 'club_ok' => false];
        }
        if (isset(self::$decisions[$userId])) {
            return self::$decisions[$userId];
        }
        $row = self::loadRow($controller, $userId);
        if (!is_object($row)) {
            // Missing user or lookup failure: refuse protected access without
            // revealing database detail. The session is left untouched so
            // sign-out and recovery routes keep working.
            $decision = ['verified' => false, 'ok' => false, 'reason' => 'lookup-failed', 'role' => null, 'club_id' => null, 'club_ok' => false];
            self::$decisions[$userId] = $decision;
            return $decision;
        }
        $role = (string) ($row->role ?? '');
        $isClub = in_array($role, self::CLUB_ROLES, true);
        $accountOk = (($row->status ?? '') === 'Active');
        $membershipOk = (($row->membership_status ?? 'Active') === 'Active');
        $clubId = (int) ($row->club_id ?? 0);
        $clubStatus = $row->club_status ?? null;
        $divisionId = (int) ($row->effective_division_id ?? $row->division_id ?? 0);
        $zonalId = (int) ($row->effective_zonal_id ?? $row->zonal_id ?? 0);

        $_SESSION['user_role'] = $role !== '' ? $role : ($_SESSION['user_role'] ?? null);
        $_SESSION['club_id'] = $clubId > 0 ? $clubId : null;
        $_SESSION['division_id'] = $divisionId > 0 ? $divisionId : null;
        $_SESSION['zonal_id'] = $zonalId > 0 ? $zonalId : null;

        if (!$isClub) {
            $reason = 'not-club-role';
        } elseif (!$accountOk) {
            $reason = 'account-inactive';
        } elseif (!$membershipOk) {
            $reason = 'membership-inactive';
        } elseif ($clubId < 1) {
            $reason = 'unassigned-club';
        } elseif (!in_array($clubStatus, self::ACTIVE_CLUB, true)) {
            $reason = 'club-unavailable';
        } else {
            $reason = 'ok';
        }
        $decision = [
            'verified' => true,
            'ok' => ($reason === 'ok'),
            'reason' => $reason,
            'role' => $role !== '' ? $role : null,
            'club_id' => $clubId > 0 ? $clubId : null,
            'club_ok' => ($reason === 'ok'),
        ];
        self::$decisions[$userId] = $decision;
        return $decision;
    }

    /**
     * Drop the memoised decision for the signed-in user and decide again.
     * App::loadController() calls this once before dispatch; later guards
     * in the same request reuse the memoised row.
     *
     * @param object|null $controller owning controller for model loading
     */
    public static function refresh($controller = null): array {
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        unset(self::$rows[$userId], self::$decisions[$userId]);
        return self::current($controller);
    }

    /**
     * Decide whether a pending password-accepted login may establish a
     * session, using the current database row instead of the cached one.
     * Suspension, disablement, removal or explicit inactivity since the
     * password step denies the login; a changed role is honoured.
     *
     * @param object|false|null $freshRow current hierarchy row or lookup failure
     */
    public static function loginDecision($freshRow): array {
        if (!is_object($freshRow)) {
            return ['allow' => false, 'reason' => 'lookup-failed', 'role' => null, 'club_id' => null, 'division_id' => null, 'zonal_id' => null];
        }
        $role = (string) ($freshRow->role ?? 'UnassignedUser');
        if (($freshRow->status ?? '') !== 'Active') {
            return ['allow' => false, 'reason' => 'account-inactive', 'role' => null, 'club_id' => null, 'division_id' => null, 'zonal_id' => null];
        }
        if (in_array($role, self::CLUB_ROLES, true) && (($freshRow->membership_status ?? 'Active') !== 'Active')) {
            return ['allow' => false, 'reason' => 'membership-inactive', 'role' => null, 'club_id' => null, 'division_id' => null, 'zonal_id' => null];
        }
        $clubId = (int) ($freshRow->club_id ?? 0);
        $divisionId = (int) ($freshRow->effective_division_id ?? $freshRow->division_id ?? 0);
        $zonalId = (int) ($freshRow->effective_zonal_id ?? $freshRow->zonal_id ?? 0);
        return [
            'allow' => true,
            'reason' => 'ok',
            'role' => $role !== '' ? $role : 'UnassignedUser',
            'club_id' => $clubId > 0 ? $clubId : null,
            'division_id' => $divisionId > 0 ? $divisionId : null,
            'zonal_id' => $zonalId > 0 ? $zonalId : null,
        ];
    }

    private static function loadRow($controller, int $userId) {
        if (array_key_exists($userId, self::$rows)) {
            return self::$rows[$userId];
        }
        self::$lookupCount++;
        try {
            if (self::$lookup !== null) {
                $row = call_user_func(self::$lookup, $userId);
            } elseif ($controller instanceof Controller) {
                $row = $controller->model('UserModel')->findByUserIdWithHierarchy($userId);
            } else {
                $row = (new UserModel())->findByUserIdWithHierarchy($userId);
            }
        } catch (Throwable $e) {
            $row = false;
        }
        if (!is_object($row)) {
            $row = false;
        }
        self::$rows[$userId] = $row;
        return $row;
    }
}
