# YouthNexus divisional final acceptance tests

These are test-only additions for the divisional branch. They do not change controllers, models, migrations, UI, dependencies or configuration. All test data are synthetic. The default runner uses the existing test suites with their own embedded fixtures; real MariaDB testing is explicit opt-in and creates separate test data, not demo records in the working application.

## 1. Quick regression (no database or SMTP required)

From the repository root in Windows PowerShell:

```powershell
Set-ExecutionPolicy -Scope Process -ExecutionPolicy Bypass
& .\scripts\test_divisional_acceptance.ps1
```

Use `-Php 'C:\xampp\php\php.exe'` if needed (already the default). The runner runs 18 explicitly named existing tests in separate processes, checks syntax of the new PHP files and checks the UI contract. It reports PASS, FAIL, SKIPPED and the exact known zonal lint issue separately. It returns nonzero if an executed test fails. Never mark skipped checks as passed. If any new error occurs, stop and inspect it rather than changing a lint baseline.

## 2. Browser regression with synthetic fixtures (no login or server)

One-time setup outside the repository:

```powershell
$tools = Join-Path $env:TEMP 'YouthNexusTestTools'
npm install --prefix $tools playwright
$env:NODE_PATH = Join-Path $tools 'node_modules'
$cli = Join-Path $tools 'node_modules\playwright\cli.js'
node $cli install chromium
```

Run this anytime in the same terminal:

```powershell
& .\scripts\test_divisional_acceptance.ps1 -Browser
```

Or run only the browser suite after setting NODE_PATH:

```powershell
node scripts/test_divisional_browser.cjs
```

The fixture runner executes the **actual** feature JS and CSS in Chromium, using fake clubs, announcements, reports, assets, applications and events. Network requests are blocked; no PHP server is required. It checks search, combined filters, reset, counts, pagination, archive/status, sorting, empty results, script exceptions and compact versus expanded filter layouts at different widths. The HTML is a representative fixture using production element IDs/classes/data attributes, not a rendered PHP page. Therefore this is not a complete browser end-to-end test, and layout results are not proof that every actual PHP view looks correct at every screen width.

## 3. Real DB integration with synthetic data

Prerequisites: XAMPP MariaDB running locally, the normal application schema already migrated to the supported final profile (see docs/divisional-dev-integration.md), default local root login or a private MySQL client option file, and no concurrent schema changes. Do not modify DB_NAME or YN_DB_NAME to the test target. Do not run a seed script or migrations on the normal database.

Recommended fresh schema-only clone provisioning (explicit consent required):

```powershell
& .\scripts\new_divisional_test_databases.ps1 -CreateDisposableSchemas
```

This exports **definitions only** from the local `youthnexus` database, including triggers but excluding routines/events, then creates four uniquely named empty databases. It does not copy users or business data, drop a database, or alter the production schema. The script refuses suspicious source-qualified SQL. If your root login is not the default, use `-ClientDefaultsFile` with your private client settings and update PHP's local connection settings separately if required. Do not share passwords or schema dumps in chat.

Review the output and copy the exact printed integration command. It resembles:

```powershell
& .\scripts\test_divisional_acceptance.ps1 -Integration -TestDatabases @(
    'youthnexus_qi_test_20261229_123000_123456_1',
    'youthnexus_qi_test_20261229_123000_123456_2',
    'youthnexus_qi_test_20261229_123000_123456_3',
    'youthnexus_qi_test_20261229_123000_123456_4'
)
```

Those names are examples, not existing databases. Use the actual names. Add `-Browser` to run all layers in one invocation. Alternatively create four new empty databases in phpMyAdmin and import a **schema-only** dump with triggers into each, checking there are no USE, CREATE DATABASE or production-qualified statements. Use the same naming rule and pass the four actual names in order.

The preflight refuses a configured/main DB, non-local DB, repeated name, incomplete schema or any nonempty base table before fixture writes. The existing integration scripts perform additional schema/profile checks. Do not bypass them. If the clone is incompatible with the current final schema, stop and report the error rather than applying migrations blindly. The script leaves disposable data for inspection and never removes it; do not switch your ordinary YouthNexus application to those databases.

| DB position | Test data automatically created | Checks |
|---|---|---|
| 1 | Synthetic NYSC, zonal/divisional officers, clubs, bank accounts, ledgers and transfers | Three-level fund postings, confirmations, correct scope, duplicate action refusal |
| 2 | Synthetic clubs/users, ledger entries with matching/missing/mismatched receipt evidence | Club audit review, return, correction, resubmission, confirmation, immutable history and correction rules |
| 3 | Two divisions, synthetic club with recorded inventory 10, physical count 7, divisional stock 2 | Quantity inspection, partial replenishment, remaining shortage, stock conservation, duplicate/stale/foreign requests |
| 4 | Two divisions, two clubs, fake officers/members, events, targets and a draft notice | Event CRUD/decisions/cancellation, rejected remarks, attendance scope/upsert, announcement draft/publish/archive/restore |

The fourth integration is model-level and deliberately skips real controller email handling; all user email addresses are at example.invalid. The older rule/mock suites cover registration approval transaction/scoping, report snapshot deduplication, PDF totals and retained historical transfers. The mock flows are not proof that all HTTP routes or database operations work.

## 4. Remaining release acceptance (manual, on a disposable copy with suitable demo users/data)

Use the actual browser for the last check. Keep real email disabled or routed to a local test outbox. Use purpose-made demo records; never approve, cancel, void or distribute real records merely for testing.

| Area | Essential acceptance |
|---|---|
| Every divisional role | Sign in as coordinator, secretary, treasurer. Open every sidebar link; compare summary card, search, filter button labels/order, tabs, table headings, fonts, modal behavior and error/empty states at desktop and narrow window. Confirm other roles' screens remain unchanged. |
| Registration | Submit a synthetic application with documents via the club workflow. Review attachment access, approve one and reject one with reason; verify generated club/officer account linking and notification through the test outbox. |
| Events / attendance | Create one future/past test event, edit, submit, approve/reject, open full review form, mark attendance for approved eligible event and confirm saved status after refresh. |
| Announcements | Save/edit draft, select target audience, publish, check intended recipient and absence for an unintended recipient, verify test attachment access and unread badge. |
| Health | Confirm club score and flag details for known input; refresh and compare dashboard to list. |
| Ledger / funds / assets | Create/edit/reconcile a manual test entry, request void, zonal approval/rejection, confirm reversal only once; inspect stock/fund movement and receipt history after transfer across roles. |
| Audits and inspections | Complete one browser workflow across coordinator and treasurer, including returned audit and shortage distribution; compare report and movement history after reload. |
| Reports | Generate event and finance reports, same snapshot in two formats reuses identity, changed source yields new snapshot, archive/restore, compare on-screen totals with actual CSV/PDF downloads. |
| Access/security | Two different division users; direct foreign detail/evidence URLs are refused; stale tabs, wrong roles and missing CSRF cannot mutate records. Logout and back navigation do not reveal protected data. |

This last step verifies integration that a model test cannot establish, such as real PHP views, HTTP session, upload/download, notification delivery, actual role navigation and cross-level interactions. Existing browser fixtures do not test payment, email or destructive live operations. Run the automated regression again after syncing with dev, before proposing a merge.
