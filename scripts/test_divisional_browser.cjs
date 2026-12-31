// Browser-level regression against the actual JavaScript/CSS, with synthetic DOM fixtures.
// This never opens YouthNexus, calls real APIs, creates users or sends mail.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');
const root = path.resolve(__dirname, '..', 'public', 'assets');
const read = (type, name) => fs.readFileSync(path.join(root, type, name), 'utf8');
const select = (attr, values) => `<select ${attr}>${values.map(([value, label]) =>
  `<option value="${value}">${label || value}</option>`).join('')}</select>`;
const options = (...values) => values.map(v => [v, v || 'All']);
const field = (cls, label, input) => `<div class="${cls}"><label>${label}</label>${input}</div>`;
const buttons = (cls, reset, apply, secondary, primary) => `<div class="${cls}"><button type="button" class="${secondary}" ${reset}>Reset filters</button><button type="button" class="${primary}" ${apply}>Apply filters</button></div>`;
const dwActions = (reset, apply) => buttons('dw-filter-actions', reset, apply, 'dw-button dw-button--secondary', 'dw-button dw-button--primary');
const css = ['tokens.css', 'common.css', 'dashboard.css', 'divisional-workflows.css', 'divisional-tabs.css',
  'clubregistrationapproval.css', 'eventapproval.css', 'manageevents.css', 'attendance.css',
  'announcements.css', 'divisional-consistency.css', 'divisional-final-consistency.css'];
const script = name => read('js', name).replace(/<\/script/gi, '<\\/script');
let checks = 0;
function check(condition, name) {
  assert.ok(condition, name); checks++; console.log('PASS ' + name);
}
const visible = (page, selector) => page.locator(selector).count();
const marker = (page, selector) => page.locator(selector).allTextContents();

async function load(page, body, scripts = [], role = 'DivisionalCoordinator') {
  // Inline local sources so there is no need for Apache or third-party CDN.
  await page.setContent(`<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1">
    <style>${css.map(name => read('css', name)).join('\n')}</style></head>
    <body class="dashboard dashboard-page" data-user-role="${role}"><main style="padding:16px;box-sizing:border-box">${body}</main>
    ${scripts.map(name => '<script>' + script(name) + '</script>').join('')}</body></html>`, {waitUntil:'load'});
}

async function createActions(page) {
  // Use each module's actual stylesheet order, not a single blended fixture.
  const icon = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor"><path d="M12 5v14M5 12h14"/></svg>';
  const fallback = '<span class="divisional-create-icon">' + icon + '</span>';
  const dw = 'dw-button dw-button--primary db-primary-action';
  const button = (classes, id, label, leading = icon, attrs = '') =>
    `<button type="button" class="${classes}" id="${id}" ${attrs}>${leading} ${label}</button>`;
  const workflows = ['divisional-workflows.css', 'divisional-tabs.css'];
  const allocation = ['fundtransfer.css', ...workflows, 'divisional-allocations.css'];
  const event = ['manageevents.css', 'divisional-summary-standard.css'];
  const announcement = ['announcements.css', 'divisional-summary-standard.css'];
  const cases = [
    ['Generate Report', reportAction(), workflows],
    ['Log Attendance', button('am-btn am-btn-primary db-primary-action', 'action', 'Log Attendance', icon + fallback), ['attendance.css', 'divisional-summary-standard.css', 'divisional-workflows.css']],
    ['Create Event', button('me-btn-primary db-primary-action', 'action', 'Create Event', icon + fallback), event],
    ['Create Your First Event', button('me-btn-primary db-primary-action', 'action', 'Create Your First Event', fallback), event],
    ['New Announcement', button('ann-btn ann-btn-primary db-primary-action', 'action', 'New Announcement', fallback), announcement],
    ['Log Transaction', button(dw, 'action', 'Log Transaction'), workflows],
    ['Add Transaction', button(dw, 'action', 'Add Transaction'), workflows],
    ['Start Audit', button(dw, 'action', 'Start Audit'), workflows],
    ['Create Inspection', button(dw, 'action', 'Create Inspection'), workflows],
    ['Create physical inspection', `<section class="asset-inspections"><form class="inspection-form inspection-create-form">${button(dw, 'action', 'Create inspection')}</form></section>`, ['divisional-workflows.css', 'asset-inspections.css']],
    ['Request from Zonal', button(dw, 'action', 'Request from Zonal'), workflows],
    ['New Fund Allocation', `<div class="fund-transfer-module divisional-allocations-module">${button(dw, 'btnOpenCreateModal', 'New Fund Allocation')}</div>`, allocation, '#btnOpenCreateModal'],
    ['Register Club Account', `<div class="fund-transfer-module divisional-allocations-module">${button(dw, 'btnOpenRegisterModal', 'Register Club Account')}</div>`, allocation, '#btnOpenRegisterModal']
  ];
  function reportAction() { return `<a class="${dw}" id="action" href="#">${icon} Generate Report</a>`; }
  const render = async (markup, features, role = 'DivisionalTreasurer') => {
    const styles = ['common.css', 'dashboard.css', 'tokens.css', ...features, 'divisional-final-consistency.css'];
    await page.setContent(`<!doctype html><style>${styles.map(name => read('css', name)).join('\n')}</style><body class="dashboard dashboard-page" data-user-role="${role}">${markup}</body>`, {waitUntil:'load'});
  };
  let reference;
  for (const [name, markup, features, selector = '#action'] of cases) {
    await render(markup, features);
    const action = page.locator(selector);
    const style = await action.evaluate(el => {
      const c = getComputedStyle(el);
      const icons = Array.from(el.querySelectorAll('svg')).filter(svg => svg.getBoundingClientRect().width > 0);
      return { background:c.backgroundColor, color:c.color, font:c.fontFamily, size:c.fontSize,
        weight:c.fontWeight, padding:c.padding, radius:c.borderRadius, minHeight:c.minHeight, gap:c.gap,
        icons:icons.map(svg => ({width:svg.getBoundingClientRect().width, stroke:getComputedStyle(svg).stroke})) };
    });
    if (!reference) reference = style;
    check(style.background === 'rgb(30, 64, 175)' && style.color === 'rgb(255, 255, 255)' &&
      style.icons.length === 1 && JSON.stringify(style) === JSON.stringify(reference), name + ': shared navy style and one plus icon');
    await action.hover();
    await page.waitForFunction(sel => getComputedStyle(document.querySelector(sel)).backgroundColor === 'rgb(29, 58, 138)', selector, {timeout:2000});
    check(true, name + ': consistent hover');
    await page.mouse.move(1300, 800);
  }
  const [,,features] = cases[cases.length-2];
  await render(`<div class="divisional-allocations-module">${button(dw, 'btnOpenCreateModal', 'New Fund Allocation', icon, 'disabled')}</div>`, features);
  const disabled = page.locator('#btnOpenCreateModal');
  check(await disabled.isDisabled() && await disabled.evaluate(el => getComputedStyle(el).cursor === 'not-allowed'), 'Disabled allocation remains disabled');
  // The fallback icon belongs exclusively to the Divisional presentation.
  await render(button('ann-btn ann-btn-primary db-primary-action','action','New Announcement',fallback), announcement, 'NYSCAdministrator');
  check(await page.locator('.divisional-create-icon').evaluate(el => getComputedStyle(el).display === 'none'), 'Non-divisional icon unaffected');
}

async function alignment(page, panel, group, input, separate, label) {
  const values = await page.evaluate(({panel, group, input}) => {
    const parent = document.querySelector(panel);
    const actions = parent.querySelector(group);
    const fields = parent.querySelectorAll(input);
    const [reset, apply] = actions.querySelectorAll('button, a');
    const a = reset.getBoundingClientRect(), b = apply.getBoundingClientRect();
    const last = fields[fields.length - 1].getBoundingClientRect();
    const p = parent.getBoundingClientRect();
    return { same: Math.abs(a.top - b.top) < 2, aligned: Math.abs(a.bottom - last.bottom) < 3,
      below: a.top >= last.bottom, order: a.left < b.left, inside: a.left >= p.left && b.right <= p.right + 1,
      sameHeight: Math.abs(a.height - b.height) < 2, colors: getComputedStyle(reset).backgroundColor !== getComputedStyle(apply).backgroundColor };
  }, {panel,group,input});
  check(values.same && values.order && values.inside && values.sameHeight && values.colors, label + ': consistent pair');
  check(separate ? values.below : values.aligned, label + (separate ? ': dedicated action row' : ': fields and buttons share row'));
}

async function layout(page) {
  const single = field('dw-field','Club',select('',options('','Club A','Club B')));
  const multi = n => Array.from({length:n}, (_, i) => field('dw-field','Filter ' + (i+1),select('',options('','A','B')))).join('');
  const compact = id => `<section class="dw-filter-panel" id="${id}"><h2 class="dw-filter-panel__heading">Filters</h2><div class="dw-filter-grid">${single}</div>${dwActions('','')}</section>`;
  const expanded = (id, n) => `<section class="dw-filter-panel" id="${id}"><div class="dw-filter-grid">${multi(n)}</div>${dwActions('','')}</section>`;
  const flat = (prefix, n) => `<div class="${prefix}-filter-panel open" id="${prefix}-panel">${Array.from({length:n},(_,i)=>field(prefix+'-filter-field','Filter '+(i+1),select('',options('','A','B')))).join('')}${buttons(prefix+'-filter-actions','','',prefix+'-btn',prefix+'-btn '+prefix+'-btn-primary')}</div>`;
  const big = [['asset-filters',4],['health-filters',4],['audit-filters',4],['report-filters',6],['ledger-filters',7],['transaction-filters',8],['allocation-filters',8],['void-request-filters',8],['void-approval-filters',9]];
  await page.setViewportSize({width:1366,height:900});
  await load(page, compact('ca-filters')+compact('eaFilters')+flat('cr',2)+flat('am',2)+flat('me',5)+big.map(([id,n])=>expanded(id,n)).join(''));
  for(const id of ['ca-filters','eaFilters']) await alignment(page,'#'+id,'.dw-filter-actions','select',false,id);
  for(const prefix of ['cr','am','me']) await alignment(page,'#'+prefix+'-panel','.'+prefix+'-filter-actions','select',prefix==='me',prefix);
  for(const [id] of big) await alignment(page,'#'+id,'.dw-filter-actions','select',true,id);

  // Width represents available content; actual sidebar/user page is a separate acceptance check.
  for(const width of [760,390]) {
    await page.setViewportSize({width,height:900});
    for(const id of ['ca-filters','eaFilters','cr-panel','am-panel','me-panel',...big.map(([id])=>id)]) {
      const fits = await page.locator('#'+id).evaluate(panel => {
        const box = panel.getBoundingClientRect();
        const controls = panel.querySelectorAll('select,button');
        return Array.from(controls).every(el => {const r=el.getBoundingClientRect(); return r.left >= box.left-1 && r.right <= box.right+1;});
      });
      check(fits, id + ' controls fit at ' + width + 'px');
    }
  }
  await page.setViewportSize({width:1366,height:900});
}

async function auditFilters(page) {
  await load(page, `<div class="ca-page"><input data-ca-search><section id="ca-filters" class="dw-filter-panel">
    <div class="dw-filter-grid">${field('dw-field','Club',select('data-ca-club-filter',options('','Club A','Club B')))}</div>${dwActions('data-ca-reset','data-ca-apply')}</section>
    <span data-tab-count="AwaitingReview"></span><div role="tabpanel" data-tab="AwaitingReview"><span data-ca-count></span><div data-ca-empty hidden></div>
    <table data-ca-list-table><tbody id="audit-rows">
      <tr data-ca-row="CA-001" data-ca-club-name="Club A" data-filter-match="true"><td>Club A September</td></tr>
      <tr data-ca-row="CA-002" data-ca-club-name="Club A" data-filter-match="true"><td>Club A October</td></tr>
      <tr data-ca-row="CA-003" data-ca-club-name="Club B" data-filter-match="true"><td>Club B September</td></tr>
    </tbody></table><nav data-yn-pagination data-yn-page-target="audit-rows" data-yn-page-size="2"></nav></div></div>`,
    ['divisional-pagination.js','club-finance-audits.js']);
  check((await marker(page,'[data-ca-count]'))[0]==='3 records','Audit count includes all pages');
  await page.locator('[data-yn-pagination] button').filter({hasText:'Next'}).click();
  check((await marker(page,'[data-ca-row]:not([hidden])'))[0].includes('Club B'),'Audit pagination page two');
  await page.locator('[data-ca-club-filter]').selectOption('Club A');
  await page.locator('[data-ca-apply]').click();
  check(await visible(page,'[data-ca-row]:not([hidden])')===2,'Audit club filter resets invalid page');
  await page.locator('[data-ca-search]').fill('  A september  ');
  check(await visible(page,'[data-ca-row]:not([hidden])')===1,'Audit multi-term search combines with club');
  await page.locator('[data-ca-search]').fill('nonexistent');
  check(await page.locator('[data-ca-empty]').evaluate(e=>!e.hidden),'Audit empty feedback');
  await page.locator('[data-ca-reset]').click();
  check((await marker(page,'[data-ca-count]'))[0]==='3 records','Audit reset restores counts');
}

async function reportFilters(page) {
  const row = (id,category,format,status,date,type) => `<article data-report-row data-search="${id} ${type.toLowerCase()}" data-category="${category}" data-format="${format}" data-status="${status}" data-date="${date}" data-generated="${date}" data-type="${type}">${id}</article>`;
  await load(page,`<input data-report-search>${select('data-report-category',options('','events','finances'))}${select('data-report-format',options('','pdf','onscreen'))}
    ${select('data-report-status',options('active','archived',''))}<input type="date" data-report-from><input type="date" data-report-to>
    ${select('data-report-sort',options('newest','oldest','type'))}${dwActions('data-report-reset','data-report-apply')}<div data-report-count></div><div data-report-empty></div><div data-report-library-title></div>
    <div data-report-body>${row('R1','events','pdf','Active','2026-10-01','Event Summary')}${row('R2','events','onscreen','Active','2026-10-15','Event Summary')}${row('R3','finances','pdf','Archived','2026-09-10','Finance')}</div>`,['divisional-reports.js']);
  check(await visible(page,'[data-report-row]:not([hidden])')===2,'Report defaults to active');
  await page.locator('[data-report-format]').selectOption('pdf'); await page.locator('[data-report-from]').fill('2026-10-01'); await page.locator('[data-report-apply]').click();
  check((await marker(page,'[data-report-row]:not([hidden])')).join()==='R1','Report inclusive date and format');
  await page.locator('[data-report-search]').fill('unmatched');
  check(await page.locator('[data-report-empty]').evaluate(e=>e.classList.contains('is-visible')),'Report no-match state');
  await page.locator('[data-report-reset]').click();
  await page.locator('[data-report-sort]').selectOption('oldest'); await page.locator('[data-report-apply]').click();
  check((await marker(page,'[data-report-row]:not([hidden])')).join()==='R1,R2','Report reset and oldest order');
  await page.locator('[data-report-status]').selectOption('archived');
  check((await marker(page,'[data-report-row]:not([hidden])')).join()==='R3','Archived report filter');
}

async function assetFilters(page) {
  const row=(name,category,quantity)=>`<tr data-asset-row data-section="inventory" data-search="${name.toLowerCase()}" data-category="${category}" data-status="Available" data-quantity="${quantity}" data-asset-name="${name}"><td>${name}</td></tr>`;
  await load(page,`<input data-asset-search>${select('data-asset-category',options('','sports','furniture'))}
    ${select('data-asset-status',options('','Available'))}<input type="number" data-asset-quantity>${select('data-asset-sort',options('name','quantity-high','quantity-low','newest'))}
    ${dwActions('data-asset-reset','data-asset-apply')}<span data-tab-count="inventory"></span><div data-inventory-count></div><div data-inventory-empty></div>
    <table><tbody id="inventory-tbody">${row('Chairs','furniture',10)}${row('Balls','sports',2)}${row('Tables','furniture',4)}</tbody></table>`,['divisional-assets.js']);
  await page.locator('[data-asset-category]').selectOption('furniture'); await page.locator('[data-asset-quantity]').fill('4'); await page.locator('[data-asset-sort]').selectOption('quantity-high'); await page.locator('[data-asset-apply]').click();
  check((await marker(page,'[data-asset-row]:not([hidden])')).join()==='Chairs,Tables','Assets category + minimum inclusive + sort');
  check((await marker(page,'[data-tab-count="inventory"]'))[0]==='2','Assets tab count');
  await page.locator('[data-asset-search]').fill('no match');
  check(await page.locator('[data-inventory-empty]').evaluate(e=>e.classList.contains('is-visible')),'Assets no-match state');
  await page.locator('[data-asset-reset]').click();
  check(await visible(page,'[data-asset-row]:not([hidden])')===3,'Assets reset');
}

// Each finance fixture has three rows, including two with the same type
// but different amounts/dates. The filter script is production code.
async function financeFilters(page, spec) {
  const {name, search, criterion, from, min, apply, reset, row, body, tag = 'tr'} = spec;
  const items = [
    ['A','income','100','2026-10-01','pending'],
    ['B','expense','200','2026-10-02','pending'],
    ['C','income','300','2026-10-03','history']
  ];
  const rows = items.map(([id,type,amount,date,section]) =>
    `<${tag} ${row} data-search="fixture ${id.toLowerCase()}" data-type="${type}" data-club="${type}" data-category="${type}" data-status="${type}" data-reason="test reason" data-amount="${amount}" data-date="${date}" data-section="${section}" data-filter-match="true">${tag==='tr'?'<td>'+id+'</td>':id}</${tag}>`
  ).join('');
  await load(page,`<input ${search}>${select(criterion,options('','income','expense'))}
    <input type="date" ${from}>${min?'<input type="number" '+min+'>':''}
    ${dwActions(reset,apply)}${tag==='tr'?'<table><tbody '+body+'>'+rows+'</tbody></table>':'<div '+body+'>'+rows+'</div>'}`,[name+'.js'],'DivisionalTreasurer');
  const visibleRows = '['+row+']:not([hidden])';
  await page.locator('['+criterion+']').selectOption('income');
  await page.locator('['+from+']').fill('2026-10-01');
  if(min) await page.locator('['+min+']').fill('100');
  await page.locator('['+apply+']').click();
  check((await marker(page,visibleRows)).sort().join()==='A,C',name+': combined inclusive filters');
  await page.locator('['+search+']').fill('fixture c');
  check((await marker(page,visibleRows)).join()==='C',name+': search combines with filters');
  await page.locator('['+search+']').fill('missing');
  check(await visible(page,visibleRows)===0,name+': no matching rows');
  await page.locator('['+reset+']').click();
  check(await visible(page,visibleRows)===3,name+': reset restores all rows');
}
const financeSpecs = [
  {name:'divisional-ledger',search:'data-ledger-search',criterion:'data-ledger-quick-type',from:'data-filter-date-from',apply:'data-filter-apply',reset:'data-filter-reset',row:'data-ledger-row',body:'data-ledger-rows'},
  {name:'divisional-transactions',search:'data-transaction-search',criterion:'data-transaction-type-filter',from:'data-transaction-date-from',min:'data-transaction-min-amount',apply:'data-transaction-filter-apply',reset:'data-transaction-filter-reset',row:'data-transaction-card',body:'data-transaction-grid',tag:'article'},
  {name:'divisional-allocations',search:'data-allocation-search',criterion:'data-allocation-club-filter',from:'data-allocation-date-from',min:'data-allocation-min-amount',apply:'data-allocation-filter-apply',reset:'data-allocation-filter-reset',row:'data-allocation-row',body:'data-allocation-rows'},
  {name:'divisional-void-approval',search:'data-approval-search',criterion:'data-approval-type-filter',from:'data-approval-date-from',min:'data-approval-min-amount',apply:'data-approval-filter-apply',reset:'data-approval-filter-reset',row:'data-approval-row',body:'data-pending-body'},
  {name:'divisional-void-request',search:'data-void-search',criterion:'data-void-type-filter',from:'data-void-date-from',min:'data-void-min-amount',apply:'data-void-filter-apply',reset:'data-void-filter-reset',row:'data-eligible-row',body:'data-eligible-body'},
];
async function healthFilters(page) {
  await load(page,`<input data-health-search>${select('data-health-flag',options('','flagged','clear'))}
    <input type="number" data-health-min><input type="number" data-health-max>${select('data-health-sort',options('score-high','score-low'))}
    ${dwActions('data-health-reset','data-health-apply')}
    <article data-health-card data-search="club a" data-score="80" data-flags="0" data-status="green">A</article>
    <article data-health-card data-search="club b" data-score="50" data-flags="1" data-status="yellow">B</article>
    <article data-health-card data-search="club c" data-score="20" data-flags="1" data-status="red">C</article>
    <span data-tab-count="yellow"></span>`,['divisional-club-health.js']);
  await page.locator('[data-health-flag]').selectOption('flagged');
  await page.locator('[data-health-min]').fill('50');
  await page.locator('[data-health-apply]').click();
  check((await marker(page,'[data-health-card]:not([hidden])')).join()==='B','Health flagged + inclusive score');
  check((await marker(page,'[data-tab-count="yellow"]'))[0]==='1','Health tab count');
  await page.locator('[data-health-search]').fill('club c');
  check(await visible(page,'[data-health-card]:not([hidden])')===0,'Health no match');
  await page.locator('[data-health-reset]').click();
  check(await visible(page,'[data-health-card]:not([hidden])')===3,'Health reset');
}

async function eventFilters(page) {
  await load(page,`<input id="eaSearch">${select('id="eaOrganizerFilter"',options('','club','division'))}${dwActions('id="eaResetFilters"','id="eaApplyFilters"')}
    <div id="eaNoFilterMatch" hidden></div><div id="eaPendingList"><article class="ea-card" data-organizer="club">Youth Sports Club A</article><article class="ea-card" data-organizer="division">Youth Skills Division</article><article class="ea-card" data-organizer="club">Training Club B</article></div>
    <div id="eaReviewModal" hidden><div class="ea-decision-panel"></div><div id="eaModalBody"></div><h2 id="eaModalEventTitle"></h2><button id="eaModalClose"></button><button id="eaBackToEventsBtn"></button><button id="eaCancelReviewBtn"></button>
    ${select('id="eaReviewResultSelect"',options('','approve','reject'))}<textarea id="eaRemarks"></textarea><div id="eaImpactAlert"><strong></strong><p></p></div><button id="eaConfirmSubmitBtn"></button></div>`,['eventapproval.js']);
  await page.locator('#eaOrganizerFilter').selectOption('club'); await page.locator('#eaSearch').fill(' sports youth '); await page.locator('#eaApplyFilters').click();
  check((await marker(page,'.ea-card:not([hidden])')).join()==='Youth Sports Club A','Event search uses multiple terms and organizer');
  await page.locator('#eaSearch').fill('missing'); check(await page.locator('#eaNoFilterMatch').evaluate(e=>!e.hidden),'Event empty feedback');
  await page.locator('#eaResetFilters').click(); check(await visible(page,'.ea-card:not([hidden])')===3,'Event reset');
}

async function registrationFilters(page) {
  await load(page,`<input id="crSearchInput"><button id="statPending" class="is-active">Pending</button>
    ${select('id="crFilterStatus"',options('Pending','Approved','Rejected'))}${select('id="crFilterDocs"',options('','complete','incomplete'))}
    <button id="crAddFilterBtn">Apply filters</button><button id="crClearFilterBtn">Reset filters</button>
    <div id="crGrid"><div class="cr-card" data-name="river youth" data-proposer="alex" data-docstatus="complete">A</div><div class="cr-card" data-name="river sports" data-proposer="sam" data-docstatus="incomplete">B</div><div class="cr-card" data-name="hill youth" data-proposer="alex" data-docstatus="complete">C</div></div>
    <div id="crModalBackdrop" hidden></div><div id="crModalContent"></div><div id="crToast"></div>`,['clubregistrationapproval.js']);
  await page.locator('#crFilterDocs').selectOption('complete'); await page.locator('#crAddFilterBtn').click(); await page.locator('#crSearchInput').fill('river alex');
  check((await marker(page,'.cr-card:visible')).join()==='A','Registration documents + club/proposer search');
  await page.locator('#crSearchInput').fill('missing'); check(await visible(page,'#crNoFilterMatch:visible')===1,'Registration empty feedback');
  await page.locator('#crClearFilterBtn').click(); check(await visible(page,'.cr-card:visible')===3,'Registration reset retains active status');
}

async function announcements(page) {
  await load(page,`<div id="annToast"></div><input id="annSearchInput">
    ${select('id="annFilterStatus"',options('','Published','Draft'))}${select('id="annFilterPriority"',options('','Urgent','Normal'))}
    ${select('id="annFilterRole"',options('','DivisionalTreasurer','DivisionalCoordinator'))}${select('id="annFilterSort"',options('newest','oldest'))}
    <button id="annClearFilterBtn">Reset filters</button><div id="annNoMatches" hidden></div>
    <div id="annGrid"><article class="ann-card" data-title="Youth sports" data-body="registration" data-status="Published" data-priority="Urgent" data-target-roles="DivisionalTreasurer" data-created="2026-12-01">A</article>
    <article class="ann-card" data-title="Youth sports" data-body="notice" data-status="Published" data-priority="Normal" data-target-roles="DivisionalCoordinator" data-created="2026-12-02">B</article>
    <article class="ann-card" data-title="Draft news" data-status="Draft" data-priority="Normal" data-created="2026-11-01">C</article></div>`,['announcements.js'],'DivisionalSecretary');
  await page.locator('#annFilterStatus').selectOption('Published'); await page.locator('#annFilterPriority').selectOption('Urgent'); await page.locator('#annFilterRole').selectOption('DivisionalTreasurer'); await page.locator('#annSearchInput').fill('sports registration');
  check((await marker(page,'.ann-card:not([hidden])')).join()==='A','Announcement status + priority + audience + multi-term search');
  await page.locator('#annSearchInput').fill('missing'); check(await page.locator('#annNoMatches').evaluate(e=>!e.hidden),'Announcement empty feedback');
  await page.locator('#annClearFilterBtn').click(); check((await marker(page,'.ann-card:not([hidden])')).join()==='B,A,C','Announcement reset and newest order');
  await page.locator('#annFilterSort').selectOption('oldest'); check((await marker(page,'.ann-card:not([hidden])')).join()==='C,A,B','Announcement oldest order');
}

(async () => {
  const browser = await chromium.launch({headless:true});
  try {
    const context = await browser.newContext({viewport:{width:1366,height:900}});
    // Fail closed: fixtures must never send any application or third-party requests.
    await context.route('**/*', route=>route.abort());
    let failures = 0;
    for(const test of [layout,createActions,auditFilters,reportFilters,assetFilters,eventFilters,registrationFilters,announcements,healthFilters,...financeSpecs.map(spec=>Object.defineProperty(page=>financeFilters(page,spec),'name',{value:spec.name}))]) {
      const page = await context.newPage();
      const errors=[]; page.on('pageerror',e=>errors.push(e.message));
      try { await test(page); check(errors.length===0,test.name+': no uncaught script errors '+errors.join('; ')); }
      catch(e) { failures++; console.error('FAIL '+test.name+': '+e.message); }
      finally { await page.close(); }
    }
    console.log(checks+' browser assertions passed; '+failures+' suites failed.');
    if(failures) process.exitCode=1;
  } finally { await browser.close(); }
})().catch(e=>{console.error('FAIL browser startup: '+e.message);process.exitCode=1;});
