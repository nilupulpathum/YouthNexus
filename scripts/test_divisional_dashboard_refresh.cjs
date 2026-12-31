// Offline browser-API harness: no network, real browser, or database required.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../public/assets/js/divisional-dashboard-refresh.js'), 'utf8');
const key = 'youthnexus:divisional-change:7';
function fixture({ role = 'DivisionalTreasurer', live = true, success = false } = {}) {
  const listeners = {}, docListeners = {}, writes = [];
  const state = { calls: 0, reloads: 0, next: 'original', hidden: false, busy: false, foreign: false, failed: false };
  const dataset = { userRole: role, divisionalDivision: '7', divisionalUser: '12' };
  const dashboard = { innerHTML: 'original', contains: () => state.busy };
  const document = {
    body: { dataset, hasAttribute: () => success },
    get visibilityState() { return state.hidden ? 'hidden' : 'visible'; },
    querySelector: sel => sel === '[data-divisional-dashboard-live]' && live ? dashboard : null,
    querySelectorAll: () => [],
    addEventListener: (name, fn) => { docListeners[name] = fn; }
  };
  const window = {
    location: { href: 'http://localhost/dashboard', reload: () => { state.reloads++; } },
    addEventListener: (name, fn) => { listeners[name] = fn; },
    setInterval: (fn, ms) => { state.tick = fn; state.interval = ms; }
  };
  function DOMParser() {}
  DOMParser.prototype.parseFromString = () => ({
    body: { dataset: { ...dataset, divisionalUser: state.foreign ? '99' : '12' } },
    querySelector: sel => sel === '[data-divisional-dashboard-live]' ? { innerHTML: state.next } : null,
    querySelectorAll: () => []
  });
  vm.runInNewContext(source, { window, document, DOMParser, Date,
    localStorage: { setItem: (k,v) => writes.push([k,v]) },
    fetch: async (url, options) => {
      state.calls++; assert.equal(options.cache, 'no-store'); assert.equal(options.method, 'GET');
      if (state.failed) throw new Error('offline');
      return { ok: true, redirected: false, text: async () => '' };
    }
  });
  return { state, window, listeners, docListeners, writes };
}
const flush = () => new Promise(resolve => setImmediate(resolve));
async function main() {
  let n = 0;
  const pass = label => { n++; console.log('PASS ' + label); };
  for (const role of ['DivisionalTreasurer','DivisionalCoordinator','DivisionalSecretary']) {
    const f = fixture({ role });
    assert.equal(f.state.interval, 15000);
    f.listeners.storage({ key }); await flush();
    assert.equal(f.state.calls, 1); assert.equal(f.state.reloads, 0);
    f.state.next = 'committed values'; f.listeners.storage({ key }); await flush();
    assert.equal(f.state.reloads, 1);
    pass(role + ' refreshes only changed dashboard');
  }
  const edit = fixture({ live: false });
  assert.equal(edit.state.tick, undefined);
  edit.window.YouthNexusDivisionalRefresh.notify();
  assert.equal(edit.writes[0][0], key);
  pass('form pages signal success without polling or reloading');
  assert.equal(fixture({ role: 'ZonalTreasurer' }).window.YouthNexusDivisionalRefresh, undefined);
  pass('other roles unaffected');
  assert.equal(fixture({ success: true }).writes.length, 1);
  pass('successful server redirect signals committed action');
  const f = fixture();
  f.state.hidden = true; f.listeners.storage({ key }); await flush();
  assert.equal(f.state.calls, 0);
  f.state.hidden = false; f.state.busy = true; f.listeners.storage({ key }); await flush();
  assert.equal(f.state.calls, 0); pass('background or active interaction does not refresh');
  f.state.busy = false; f.state.foreign = true; f.state.next = 'changed'; f.listeners.storage({ key }); await flush();
  assert.equal(f.state.reloads, 0); pass('different signed-in account is not treated as a dashboard update');
  f.state.foreign = false; f.state.failed = true; f.listeners.storage({ key }); await flush();
  assert.equal(f.state.reloads, 0); pass('network failure leaves dashboard displayed');
  f.state.failed = false; f.listeners.storage({ key: 'unrelated' }); await flush();
  assert.equal(f.state.calls, 2); pass('unrelated storage event ignored');
  f.listeners.pageshow({ persisted: true }); f.listeners.storage({ key }); await flush();
  assert.equal(f.state.calls, 3); assert.equal(f.state.reloads, 1);
  pass('return from browser history checks changes without overlapping requests');
  console.log(n + ' dashboard-refresh checks passed. No database or network accessed.');
}
main().catch(error => { console.error(error); process.exitCode = 1; });
