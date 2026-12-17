# YouthNexus — quantity-only Asset Inspections, stages 1–5

Baseline: committed `4bb828144dbe58b76335de93ef766e4355f74b14`, branch `feat/divisional-workspace-refactor`. This is one incremental patch. It does not change Audit Club Finance, fund allocation, ledger/void processing, events, or national/zonal transfer policy. The existing Manage Assets movement-history page receives a separate replacement journal section. All existing 63 tables and 35 triggers remain; three additive tables are introduced. The legacy Stage 7.1 runner must not be used as the verifier **after** installation: it intentionally refuses new table names. Use the new guarded extension runner instead; it calls the existing full Stage 7.1 schema verification with the three explicitly defined additional workflow tables (66 tables, 35 triggers). No old migration replay or seed scripts are required.

## Design and decisions

- Coordinator creates one open inspection per club, with an exact `AssetStock` snapshot (catalogue identities, recorded quantity, stock revision). Active or flagged clubs in the officer's current division only. All recorded catalogue rows including zero balances are included; registration-only, non-catalogue and discovered assets are excluded. Existing catalogue rows may combine allocated and independently acquired units; the schema cannot reliably separate them. The club inventory is treated as the recorded entitlement for this workflow.
- Coordinator enters each whole-number count, explicitly confirms it and saves that row. Blank, negative, fractional, over-range and stale version inputs are rejected. Re-save changed counts before submitting. Report submission validates all rows and locks the submitted observations. An empty recorded catalogue inventory may be submitted only after explicit confirmation; surplus is informational, never a new acquisition.
- Treasurer sees only submitted reports. The shortage is `max(0, recorded - physical)` and remaining is shortage minus previously supplied units. The server determines the quantity to distribute as the minimum of remaining and current divisional availability. No manual distribution amount is accepted. The displayed quantity and row version must still match under database locks. The Treasurer confirms physical distribution; a single transaction deducts division stock, records the journal, increments the item version and updates the inspection status. It does **not** credit club inventory or create an ordinary `AssetTransfer`: replacement stock fulfills the original entitlement. The regular transfer and aggregate allocation reports continue to describe ordinary transfers only, and do not count replacements as new allocations. The replacement journal is visible separately in inspection details, printable report and Manage Assets → All movements. No receipt or acknowledgement is required. The system cannot physically distribute assets, so one responsible officer must control the physical release; a failed database transaction does not reverse a real-world release.
- Partial stock can be supplied, leaving the report open. No stock gives an Awaiting stock state; ordinary Manage Assets zonal requests remain available. No shortage completes immediately, and completion is automatic when all shortage lines are filled.
- If any club stock identity, quantity or revision changes during the inspection, the system refuses stale validation, submission or distribution. The Coordinator can cancel a draft, or close a submitted report only if stale or the club is no longer eligible. Previously posted distributions are retained and not reversed. If necessary create a fresh physical count; there is no reinspection request/escalation workflow. Concurrent actions may deadlock and roll back safely; reload rather than assume a failed request succeeded.
- Legacy inspection rows, evidence, statuses and old audit history are retained and read-only through the old scoped report/download routes. The old mutation routes are removed. Club President has a historical-only link; Zonal Coordinator has no escalation sidebar (the old URL opens a historical archive). Legacy unfinished states are **not** silently approved, cancelled or completed. Before enabling the new workflow, review any unresolved old inspections/corrective actions and disable any external legacy inspection email dispatcher. The migration reports the counts; it does not alter historical records or send mail. Old legacy models/views remain in the repository for archive support and historical tests; the removed active endpoints cannot reach their mutations.
- New tables `quantityinspection`, `quantityinspectionitem`, `quantityinspectiondistribution` preserve source snapshots, recorded counts, individual validator/date and physical replenishment history. FK/check/unique constraints, transactional row/range locks, explicit roles, division scope, CSRF, input validation, optimistic versions and audit logs protect the normal application flow. Existing DB users with arbitrary SQL write rights are still privileged; the application is not a tamper-proof ledger against DB administrators.

## 1. Apply the patch (PowerShell, repository root)

```powershell
git branch --show-current
git rev-parse --short HEAD
git status --short
$patch = "$HOME\Downloads\youthnexus-quantity-inspections-stages1-5.patch"
Test-Path $patch
git -c core.autocrlf=true apply --check --index "$patch"
git -c core.autocrlf=true apply --index "$patch"
git diff --cached --check
git diff --cached --stat
```

If the base or check differs, stop and send the output. Do not use `git add .`, force push, reset hard, clean, or reapply old patches. The patch does not include local `config.php` or `ClubApplicationModel.php`. No new Git branch is needed. Before enabling the application, stop Apache and other writers. Do not run legacy inspection email dispatchers after deploying this patch.

## 2. Offline tests

```powershell
$php = 'C:\xampp\php\php.exe'
& $php scripts/test_quantity_inspection_rules.php
& $php scripts/test_stage69_security.php
& $php scripts/test_stage71_schema_plan.php
& $php scripts/test_divisional_asset_reporting_stage68b.php
& $php scripts/test_divisional_financial_reporting_stage68a.php
```

Offline tests were run on the exported source, not the live database. The new CLI integration test was syntax-checked but not run here (no PDO MySQL driver / MariaDB service in the build environment).

## 3. Recommended isolated MariaDB rehearsal before changing main

Use a schema-only dump from the currently verified Stage 7.1 database (no business rows), then a new empty named database. Example PowerShell commands (XAMPP root username; if password is blank press Enter; replace user if your local setup differs):

```powershell
$php = 'C:\xampp\php\php.exe'
$dump = 'C:\xampp\mysql\bin\mysqldump.exe'
$mysql = 'C:\xampp\mysql\bin\mysql.exe'
$stamp = Get-Date -Format 'yyyyMMdd_HHmmss'
$testDb = "youthnexus_qi_test_$stamp"
$schema = "$HOME\Downloads\$testDb-schema.sql"
& $dump --host=127.0.0.1 --port=3306 --user=root --password --no-data --triggers --routines --events --skip-add-drop-table "--result-file=$schema" youthnexus
if ($LASTEXITCODE -ne 0) { throw 'Schema export failed' }
& $mysql --host=127.0.0.1 --port=3306 --user=root --password "--execute=CREATE DATABASE $testDb CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci"
if ($LASTEXITCODE -ne 0) { throw 'Test schema creation failed' }
```

In phpMyAdmin, select **the newly created test database** (not `youthnexus`) and import `$schema` only. Inspect the dump first: it must not contain a `USE youthnexus` or `CREATE DATABASE youthnexus` command or table data. Do not run full data dumps, old migrations or seed scripts on the main DB for testing. The schema-only file is a complete backup of the new empty fixture schema at this point. Run:

```powershell
& $php database/migrate_quantity_inspections.php --database $testDb --rehearsal
& $php database/migrate_quantity_inspections.php --database $testDb --rehearsal --apply --maintenance-confirmed --backup "$schema"
& $php database/migrate_quantity_inspections.php --database $testDb --rehearsal --verify
& $php scripts/test_quantity_inspection_integration.php --database $testDb --allow-test-data
```

Run each only after its predecessor succeeds; stop on any nonzero exit or error. The rehearsal flag is restricted to a dedicated database name, not the main configured DB. The integration runner explicitly refuses main and leaves synthetic test records in the disposable schema, including completed and cancelled reports, to inspect. It tests actual model calls with MariaDB, stock posting, stale versions, role/scope and duplicate submissions. It does not test browser rendering, HTTP CSRF or simultaneous multi-connection races. Keep the test database separate and do not publish test data.

## 4. Main database migration (after rehearsal passes)

Keep Apache and every writer stopped; take and verify a full private backup containing rows, triggers, routines and events. The following exports to a fresh local file, not Git:

```powershell
$backup = "$HOME\Downloads\youthnexus-before-quantity-inspections-$(Get-Date -Format yyyyMMdd-HHmmss).sql"
& 'C:\xampp\mysql\bin\mysqldump.exe' --host=127.0.0.1 --port=3306 --user=root --password --single-transaction --triggers --routines --events "--result-file=$backup" youthnexus
if ($LASTEXITCODE -ne 0) { throw 'Backup failed' }
& $php database/migrate_quantity_inspections.php --database youthnexus
```

Verify the backup can be restored to a disposable DB before applying. Review the reported legacy open inspection/corrective action/email counts. Explicitly agree to archive the unfinished legacy workflow as-is before applying, and make sure no outstanding physical action will be accidentally repeated. Then:

```powershell
& $php database/migrate_quantity_inspections.php --database youthnexus --apply --maintenance-confirmed --backup "$backup"
& $php database/migrate_quantity_inspections.php --database youthnexus --verify
```

Expected: `QUANTITY INSPECTION SCHEMA VERIFIED`, existing table fingerprints unchanged at migration time. Three new tables, no altered legacy table, no seeds, no mail, no business stock changes. If apply fails, **keep writers stopped**, retain backup and output, do not rerun or drop the partial tables blindly. If already installed and exactly verified, the runner does nothing. A separate rollback is not bundled: reverting code alone does not undo real distributions; restoration/reversal requires explicit review. Restart Apache only after successful verification.

## 5. Browser acceptance (prefer disposable test data; use no real physical distribution until accepted)

- Coordinator: Asset Inspections opens; create/select eligible club; duplicate active inspection denied; only recorded catalogue items appear; verify one row at a time; try 0, blank, decimal, negative, overflow; try submitting before all rows confirmed; edit a saved count and ensure report submission is blocked until saved; submit once; report print/save PDF works; counts cannot change after submission. Test matched, excess and zero-stock cases.
- Treasurer: cannot create or edit observations; sees submitted reports only. For recorded 10 / physical 7 / available 2, system calculates 3 shortage, permits exactly 2, leaves 1 remaining, decrements division quantity by 2, leaves club `quantity` and `allocated_quantity` unchanged. Replaying request is denied, no duplicate journal. After approved normal stock intake, record 1, completed. Test zero stock, surplus, multiple shortage items, stale form and changed club inventory. Print report; journal appears in Manage Assets movement history; normal transfers still work.
- Security: use a different division, wrong role and tampered ID; old `/assetinspections/create`, `/saveobservations`, `/decide`, `/zonalreview`, `/reconcilepropose` and similar mutation URLs return 404; no cross-scope report access. Test missing/invalid CSRF and GET to POST actions. Test simultaneous submissions by two browser sessions; only one posting per version, other request safely fails. Test stale cancellation without reversing supplied units.
- Legacy: archived reports and authorized evidence downloads remain; unfinished original statuses preserved. Club President sees historical read-only access only; Zonal Coordinator no escalation nav. Secretary unchanged. Audit Club Finance, announcements, ledger, events, funds, club and national asset workflows load normally.

Read-only audit queries (use the actual test inspection ID in place of 123):

```sql
SELECT q.inspection_id,q.status,i.catalog_item_id,i.book_quantity,i.physical_quantity,
       GREATEST(i.book_quantity-i.physical_quantity,0) AS original_shortage,
       i.distributed_quantity,GREATEST(i.book_quantity-i.physical_quantity,0)-i.distributed_quantity AS remaining
FROM quantityinspection q JOIN quantityinspectionitem i ON i.inspection_id=q.inspection_id
WHERE q.inspection_id=123;
SELECT j.* FROM quantityinspectiondistribution j JOIN quantityinspectionitem i ON i.item_id=j.item_id WHERE i.inspection_id=123;
SELECT i.item_id,i.distributed_quantity,COALESCE(SUM(j.quantity),0) AS journal_total
FROM quantityinspectionitem i LEFT JOIN quantityinspectiondistribution j ON j.item_id=i.item_id
GROUP BY i.item_id,i.distributed_quantity HAVING i.distributed_quantity<>COALESCE(SUM(j.quantity),0);
```

Last query must be empty. Do not post actual transactions just for a screenshot on main. Save the CLI and browser results for follow-up. Commit only after verification and testing; no blanket staging:

```powershell
git status --short
git diff --cached --check
git commit -m "feat: simplify asset inspections into quantity verification and replenishment"
git push origin feat/divisional-workspace-refactor
```

If other local files are staged unexpectedly, stop and review first. Git push updates the feature branch only, not dev.

## UI refinement and per-asset notes upgrade

The inspection list and detail views now use the standard divisional summary cards, tabbed tables, pagination, search and dialogs. Each validation saves an optional additional note (up to 1000 Unicode characters) in the same transaction as the physical count. Submitted notes are read-only for both actors and included in the printable report. Closing a validation dialog discards unsaved edits; saving one asset does not alter other rows.

The same `migrate_quantity_inspections.php` script handles both fresh installations and the previous 66-table quantity extension. An existing extension without notes is verified against its original manifest before adding nullable `quantityinspectionitem.additional_notes`; existing rows/columns are fingerprinted before and after. The count remains 66 tables and 35 triggers. Run review first, then apply with a fresh full backup and stopped writers, and finally verify. On the disposable schema use `--rehearsal` in each migration command. Do not run the old Stage 7.1-only verifier or manually alter the table. If any migration fails, stop and review.

Re-run `scripts/test_quantity_inspection_rules.php` (100 checks) and `scripts/test_quantity_inspection_integration.php --database <disposable database> --allow-test-data` (32 checks expected). Check note creation/editing, unchanged counts, optional blank notes, Unicode, escaping, report visibility, tab switching, mobile overflow, and compact cancel confirmation in the browser. Existing reports initially have no additional notes; do not backfill or re-open submitted records.
