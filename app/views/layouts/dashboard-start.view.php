<?php
/**
 * Shared dashboard layout entry point.
 *
 * A dashboard view should set optional variables before including this file:
 * $title, $pageTitle, $pageDescription, $currentRoute, $userRole,
 * $userName, $userEmail. The notification count/menu is always derived from
 * the signed-in user's unread announcements here, so it stays identical
 * across every dashboard module.
 */

// yn_icon() must exist for every dashboard page — views (e.g. manageevents)
// call it in their bodies but some forget their own require. The helper
// guards itself with function_exists, so this is safe to run always.
require_once __DIR__ . '/../partials/icons.view.php';
$title = $title ?? 'Dashboard — YouthNexus';
$pageTitle = $pageTitle ?? 'Dashboard';
$pageDescription = $pageDescription ?? '';
$currentRoute = $currentRoute ?? trim((string) ($_GET['url'] ?? 'home'), '/');
$userRole = $userRole ?? ($_SESSION['user_role'] ?? 'UnassignedUser');
$userName = $userName ?? ($_SESSION['user_name'] ?? 'YouthNexus User');
$userEmail = $userEmail ?? ($_SESSION['user_email'] ?? '');
// The header bell and the Announcements sidebar badge are page-independent:
// always use the real unread-announcement count. A page-level view must not
// repurpose these variables for its own stats (pending approvals, low stock,
// etc.) — that made the badge change when switching modules.
$headerNotif = ZoneOverview::headerNotifications();
$unreadNotificationCount = (int) ($headerNotif['count'] ?? 0);
$headerNotifications = is_array($headerNotif['items'] ?? null) ? $headerNotif['items'] : [];
// Zonal, divisional and NYSC actors have no Social CV: their avatar
// "My profile" link goes to Profile Settings, which opens on the
// Edit Profile pane
// (the CV page still serves a hardcoded mock person, including a NIC, to
// every viewer). Club roles keep /profile. A page may still pass its own
// $profileUrl to override this default.
$roleKey = is_string($userRole) ? strtolower($userRole) : '';
$roleHasNoCv = (is_string($userRole)
    && (str_starts_with($userRole, 'Zonal') || str_starts_with($userRole, 'Divisional')))
    || in_array($roleKey, ['nyscadministrator', 'nyscadmin', 'nysc', 'admin'], true);
$profileDefault = (defined('ROOT') ? ROOT : '')
    . ($roleHasNoCv ? '/settings' : '/profile');
$profileUrl = $profileUrl ?? $profileDefault;
$notificationUrl = $notificationUrl ?? (defined('ROOT') ? ROOT . '/notifications' : '/notifications');
$pageStyles = isset($pageStyles) && is_array($pageStyles) ? $pageStyles : [];
$isDivisionalLayout = in_array($userRole, ['DivisionalCoordinator', 'DivisionalSecretary', 'DivisionalTreasurer'], true);
if ($isDivisionalLayout) {
    // A new navigation must always read current workflow state from the server.
    if (!headers_sent()) {
        header('Cache-Control: no-store, private, max-age=0');
    }
    $pageScripts = isset($pageScripts) && is_array($pageScripts) ? $pageScripts : [];
    // Bust the cache only for the Divisional role's changed AJAX scripts.
    $pageScripts = array_map(static function ($script) {
        if (preg_match('~/assets/js/(?:clubregistrationapproval|eventapproval|manageevents|attendance|announcements|divisional-ledger)\.js(?:\?|$)~', (string) $script)) {
            return $script . (str_contains($script, '?') ? '&' : '?') . 'divisionalRefresh=20261229';
        }
        return $script;
    }, $pageScripts);
    array_unshift($pageScripts, ROOT . '/assets/js/divisional-dashboard-refresh.js?v=20261229');
    // Tokens precede feature sheets; the small consistency layer must follow them.
    array_unshift($pageStyles, ROOT . '/assets/css/tokens.css');
    $pageStyles[] = ROOT . '/assets/css/divisional-final-consistency.css?v=20261229f';
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="theme-color" content="#1e40af">
  <title><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></title>
  <style>
    /* Keep the navigation cover usable while the page's larger stylesheets load. */
    .yn-route-overlay { display: none; position: fixed; inset: 0; z-index: 2147483647; align-items: center; justify-content: center; background: #f4f7fb; color: #1e3a8a; font: 600 15px system-ui, sans-serif; }
    .yn-nav-loading .yn-route-overlay { display: flex; }
    .yn-route-overlay__content { display: flex; flex-direction: column; align-items: center; gap: 16px; padding: 24px; text-align: center; }
    .yn-route-overlay__spinner { width: 36px; height: 36px; border: 3px solid #cbd5e1; border-top-color: #1e40af; border-radius: 50%; animation: yn-route-spin .7s linear infinite; }
    @keyframes yn-route-spin { to { transform: rotate(360deg); } }
    @media (prefers-reduced-motion: reduce) { .yn-route-overlay__spinner { animation-duration: 1.5s; } }
  </style>
  <script>
    // Carry the indicator across full-page sidebar navigations when possible.
    try {
      var started = Number(sessionStorage.getItem('yn-sidebar-navigation'));
      if (started && Date.now() - started < 60000) {
        document.documentElement.classList.add('yn-nav-loading');
      } else {
        sessionStorage.removeItem('yn-sidebar-navigation');
      }
    } catch (error) { /* Navigation still works when storage is unavailable. */ }

    // Hard cap: this inline timer is independent of every stylesheet and
    // deferred script, so a slow external asset (e.g. the Google Fonts
    // @import) or a failed dashboard.js can never hold the cover open
    // for more than 3 seconds.
    window.setTimeout(function () {
      document.documentElement.classList.remove('yn-nav-loading');
    }, 3000);
  </script>
  <link rel="stylesheet" href="<?= ROOT ?>/assets/css/common.css">
  <link rel="stylesheet" href="<?= ROOT ?>/assets/css/dashboard.css?v=20261001">
  <?php foreach ($pageStyles as $pageStyle): ?>
    <link rel="stylesheet" href="<?= htmlspecialchars((string) $pageStyle, ENT_QUOTES, 'UTF-8') ?>">
  <?php endforeach; ?>
</head>
<body class="dashboard dashboard-page" data-user-role="<?= htmlspecialchars($userRole, ENT_QUOTES, 'UTF-8') ?>"<?php if ($isDivisionalLayout): ?> data-divisional-division="<?= (int) ($_SESSION['division_id'] ?? 0) ?>" data-divisional-user="<?= (int) ($_SESSION['user_id'] ?? 0) ?>"<?= (($flash['type'] ?? '') === 'success' || !empty($flashSuccess)) ? ' data-divisional-change' : '' ?><?php endif; ?>>
  <a class="dashboard-skip-link" href="#main-content">Skip to main content</a>
  <div class="yn-route-overlay" role="status" aria-live="polite" aria-label="Loading page">
    <div class="yn-route-overlay__content">
      <span class="yn-route-overlay__spinner" aria-hidden="true"></span>
      <span>Loading your workspace…</span>
    </div>
  </div>

  <div class="db-app dashboard-app">
    <?php require __DIR__ . '/../partials/dashboard-sidebar.view.php'; ?>
    <div class="dashboard-sidebar-scrim" data-sidebar-scrim hidden></div>

    <div class="db-main dashboard-main">
      <?php require __DIR__ . '/../partials/dashboard-header.view.php'; ?>

      <main class="db-content dashboard-content" id="main-content" tabindex="-1">
        <div class="dashboard-main__inner">
