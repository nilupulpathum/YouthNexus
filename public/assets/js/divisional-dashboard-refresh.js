(function () {
  'use strict';

  const body = document.body;
  const role = body.dataset.userRole;
  const division = body.dataset.divisionalDivision;
  const user = body.dataset.divisionalUser;
  if (!['DivisionalCoordinator', 'DivisionalSecretary', 'DivisionalTreasurer'].includes(role) ||
      !Number(division) || !Number(user)) return;

  const changeKey = 'youthnexus:divisional-change:' + division;
  const dashboard = document.querySelector('[data-divisional-dashboard-live]');
  let sequence = 0;

  // Signal a committed action, not an attempted POST. No record data goes into storage.
  function notify() {
    try {
      localStorage.setItem(changeKey, Date.now() + ':' + (++sequence));
    } catch (error) {
      // Polling and normal navigation also work when browser storage is unavailable.
    }
  }

  window.YouthNexusDivisionalRefresh = { notify };
  if (body.hasAttribute('data-divisional-change')) notify();

  // Never poll or automatically replace a page containing an editing form.
  if (!dashboard) return;

  let inFlight = false;
  let reloading = false;
  let lastCheck = 0;
  const intervalMs = 15000;

  function interactionInProgress() {
    return dashboard.contains(document.activeElement) ||
      !!document.querySelector('[data-profile-dropdown]:not([hidden]), [data-notif-dropdown]:not([hidden])');
  }

  function notificationSignature(doc) {
    const toggle = doc.querySelector('[data-notif-toggle]');
    const links = doc.querySelectorAll('[data-notif-dropdown] a[href] strong');
    return JSON.stringify([
      toggle ? toggle.getAttribute('aria-label') : '',
      Array.from(links, item => [item.parentElement.getAttribute('href'), item.textContent])
    ]);
  }

  async function check(force) {
    if (document.visibilityState !== 'visible' || inFlight || reloading ||
        interactionInProgress() || (!force && Date.now() - lastCheck < 1000)) return;
    lastCheck = Date.now();
    inFlight = true;
    try {
      const response = await fetch(window.location.href, {
        method: 'GET', credentials: 'same-origin', cache: 'no-store'
      });
      if (!response.ok || response.redirected) return;
      const fresh = new DOMParser().parseFromString(await response.text(), 'text/html');
      const next = fresh.querySelector('[data-divisional-dashboard-live]');
      // Never treat a sign-in page, different role, division or account as an update.
      if (!next || fresh.body.dataset.userRole !== role ||
          fresh.body.dataset.divisionalDivision !== division ||
          fresh.body.dataset.divisionalUser !== user) return;
      if (document.visibilityState !== 'visible' || interactionInProgress()) return;

      if (next.innerHTML !== dashboard.innerHTML ||
          notificationSignature(fresh) !== notificationSignature(document)) {
        // Re-render the existing server page only when its actual data changed.
        // This preserves the shared dashboard layout and all server-side permissions.
        reloading = true;
        window.location.reload();
      }
    } catch (error) {
      // A temporary offline/error response should not clear the displayed dashboard.
    } finally {
      inFlight = false;
    }
  }

  window.addEventListener('storage', event => {
    if (event.key === changeKey || event.key === 'youthnexus:divisional-finance-change') check(true);
  });
  window.addEventListener('pageshow', event => {
    if (event.persisted) check(true);
  });
  window.addEventListener('focus', () => check(false));
  document.addEventListener('visibilitychange', () => check(false));
  window.setInterval(() => check(false), intervalMs);
})();
