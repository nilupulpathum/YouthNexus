# Club Finance Audit extension — installation and acceptance

Baseline: exported 4bb8281 plus both committed quantity inspection patches (user's 930bcd0). Apply only on that baseline or a reviewed compatible branch. No credentials are included. No ledger, void request, receipt upload, legacy Audit or asset inspection data is changed by the migration or by the new audit workflow. The old divisional audit actions refresh/note/complete are retired; historical audits retain their original state in a read-only divisional history view. The NYSC annual Audit workflow remains independent. New CA- reports are also included in divisional and zonal audit-summary reports. Old AUD- historical lookups are not immutable snapshots.

## Design

Three additive InnoDB tables: `clubaudit`, `clubauditentryreview`, `clubauditentrynote`. The latter is an append-only application activity/note journal. New audits have one open audit per club; current-scope and active assignment checks, CSRF POSTs, optimistic header versions, role checks and transactions protect writes. Approved entries contribute to book totals; pending, rejected and voided entries remain visible but do not contribute. The opening balance is the sum of approved postings before the period, not a bank reconciliation. Receipt amounts are manually entered and compared using integer cents. Missing/unreadable evidence is NULL, never implicitly zero; discrepancies and missing evidence require notes. Stored receipt bytes are copied from a valid local ledger attachment or an eligible linked allocation document. Single sender-payment evidence is explicitly identified as such, not represented as a recipient receipt. Multiple legacy payment documents without an eligible single attachment are treated as unavailable for single-amount verification. Evidence is stored in the database (up to 5 MiB per snapshot item), increasing database/backup size. Restrict backup access accordingly.

Treasurer submits only after reviewing all approved entries. Coordinator confirms each applicable entry, may flag a problem, return the report with remarks, and completes only after all entries are confirmed. A returned report copies the prior round into a new revision; previous rows/evidence and note history remain. Unchanged independently confirmed entries retain their confirmations. Saving a Treasurer review or adding an entry note invalidates that entry’s confirmation; flagged entries must be reviewed and saved before resubmission. A source snapshot refresh always requires full re-verification. The Coordinator can revisit confirmed entries and must confirm every outstanding entry before completion. The submission activity records the number of retained confirmations. Submitted values are locked until returned. The Treasurer cannot edit ledger records, the Coordinator cannot edit receipt values, and officers who previously acted as Treasurer on this audit cannot independently confirm it. A changed current ledger/evidence fingerprint prevents submission or completion; return then refresh snapshot with a reason and reverify. The comparison detects currently changed source data, not transient changes that were reverted before the check (the legacy ledger has no comprehensive revision counter). Completed reports are immutable through these application routes. Database administrators retain their normal database privileges. No automated guarantee of receipt authenticity is claimed. Historical revisions are labelled as such. Completed with findings is allowed: documenting a discrepancy is not the same as correcting a ledger.

## Apply and offline testing (PowerShell)

```powershell
cd C:\xampp\htdocs\YouthNexus\YouthNexus
git branch --show-current
git rev-parse --short HEAD
git status --short
$patch = "$HOME\Downloads\youthnexus-club-finance-audits-stages1-8.patch"
Test-Path $patch
git -c core.autocrlf=true apply --check --index "$patch"
# Only if compatibility check succeeds:
git -c core.autocrlf=true apply --index "$patch"
git diff --cached --check
git diff --cached --stat
$php = "C:\xampp\php\php.exe"
& $php scripts/test_club_finance_audit_rules.php
& $php scripts/test_quantity_inspection_rules.php
& $php scripts/test_stage69_security.php
& $php scripts/test_stage71_schema_plan.php
& $php scripts/test_divisional_asset_reporting_stage68b.php
& $php scripts/test_divisional_financial_reporting_stage68a.php
& $php database/migrate_club_finance_audits.php --database youthnexus
```

Stop if any check fails. Main migration review is read-only and requires the verified 66-table Stage 7.1 + quantity inspection notes profile. Expected output: CLUB FINANCE AUDIT REVIEW PASSED. No DDL executed. Review any unresolved legacy audits before deploying; no legacy records are automatically completed. Do not open new audit pages until the new migration is installed. Never run an old migration to force a schema match.

## Disposable rehearsal and integration

Reuse the already upgraded disposable database (not the main database), or create a fresh schema-only clone of the current 66-table main schema. The existing disposable schema contains synthetic fixtures only. If you are unsure whether that database is still disposable, create a new clone instead. The new migration accepts names `youthnexus_ca_test_...` and `youthnexus_qi_test_...` in rehearsal mode. If using the existing test database:

```powershell
$testDb = "youthnexus_qi_test_20261217_105832"
$dump = "C:\xampp\mysql\bin\mysqldump.exe"
$testBackup = "$HOME\Downloads\$testDb-before-club-audit-$(Get-Date -Format yyyyMMdd-HHmmss).sql"
& $dump --host=127.0.0.1 --port=3306 --user=root --password --single-transaction --triggers --routines --events "--result-file=$testBackup" $testDb
$LASTEXITCODE
Get-Item $testBackup
Get-Content $testBackup -Tail 5
& $php database/migrate_club_finance_audits.php --database $testDb --rehearsal
```

Only if the export completed (exit 0, nonempty, completion marker), the review passes, and there are no writers on this disposable schema:

```powershell
& $php database/migrate_club_finance_audits.php --database $testDb --rehearsal --apply --maintenance-confirmed --backup "$testBackup"
& $php database/migrate_club_finance_audits.php --database $testDb --rehearsal --verify
& $php scripts/test_club_finance_audit_integration.php --database $testDb --allow-test-data
```

The integration test writes synthetic records in the named disposable schema and briefly creates one uniquely named synthetic PNG receipt in the application upload directory, then removes that file in `finally`. It never changes main database records. The test leaves fixture rows in the disposable database for inspection. A failing test is not proof of a production error; stop and diagnose. Do not run it against the main database. The pre-existing quantity live integration test requires an exact 66-table profile; use an unchanged separate disposable 66-table schema if you need to rerun it after installing the new extension. The new verifier is the complete 69-table verifier; older Stage 7.1 and quantity-only verifiers intentionally reject extra tables. No need to alter the completed Asset Inspection implementation.

## Main migration only after successful rehearsal

Stop Apache and other writers, keep MySQL running, review unfinished legacy audits, back up the main DB and verify the backup is restorable (keep credentials/data private). Do not blindly retry after DDL begins.

```powershell
$backup = "$HOME\Downloads\youthnexus-before-club-finance-audits-$(Get-Date -Format yyyyMMdd-HHmmss).sql"
& $dump --host=127.0.0.1 --port=3306 --user=root --password --single-transaction --triggers --routines --events "--result-file=$backup" youthnexus
$LASTEXITCODE
Get-Item $backup
Get-Content $backup -Tail 5
# Only after confirming the backup and stopping writers:
& $php database/migrate_club_finance_audits.php --database youthnexus --apply --maintenance-confirmed --backup "$backup"
& $php database/migrate_club_finance_audits.php --database youthnexus --verify
```

Expect three new tables, 69 total and 35 unchanged triggers; existing table fingerprints unchanged. Restart Apache after verification and hard reload with Ctrl+F5.

## Browser acceptance

Use a controlled test club or disposable application DB; do not use real transactions for mutation tests. Test Treasurer club overview, search, tabs, pagination, start audit modal, exact period/book totals, all/income/expense tabs, pending and rejected entries excluded from totals, voided entries and reasons, evidence view for PDF/JPG/PNG, missing evidence handling, a mismatch with required note, separate notes, stale form protection, submit disabled until verified, read-only submitted values. Switch to Coordinator: no draft access, view original evidence, check entered receipt value and discrepancy, review remarks, flag and return, check previous revision, correct and resubmit as Treasurer, confirm all applicable entries and complete as Coordinator. Verify completed with findings, print/CSV, note history and no ledger/balance changes. Test historical records, void history tab label and existing approval actions, cross-division rejection, no regression of Asset Inspections and other finance operations. Check divisional and zonal aggregate audit reports include CA- rows.

After browser acceptance: git diff --cached --check; git diff --cached --stat; git status --short. Ensure config.php and ClubApplicationModel.php remain unstaged. Commit only staged audit patch, then push the existing feature branch. Do not use git add . or force-push.

Validation in preparation environment: PHP/JS syntax and 334 offline checks (75 new plus 259 prior regression checks) passed. Live MariaDB integration and complete XAMPP browser testing are not executed in preparation environment. Receipt file snapshots and schema metadata must be confirmed by the rehearsal.

## Financial findings and authorized ledger correction follow-up

- `Confirm audit finding`: accepts the Treasurer’s recorded observation without claiming the ledger is correct.
- `Request audit correction`: returns an inaccurate or insufficient audit observation for correction. Selective independent re-review continues to apply.
- `Identify ledger amount error`: available for a reviewed mismatch, requires Coordinator remarks. Records an independent finding, not permission to edit the ledger.
- `Identify missing evidence`: available for a missing/unreadable receipt review, requires remarks. Unknown evidence is never a zero amount.
- The Financial Findings tab includes mismatches, missing evidence and explicitly flagged audit observations. The audit may complete with confirmed findings.
- Current follow-up appears only on the latest completed revision; old revisions and printable/CSV reports retain the original assessment. Existing generic confirmations remain generic.
- Club Treasurer requests a void using the normal club workflow. Divisional Treasurer decides it in Manage Ledger / Void Approvals. Club Treasurer records the corrected entry using the normal ledger workflow. Never void a valid entry merely because of a receipt mismatch. Managed allocations/reversals require their own authorized workflows.
- The completed audit automatically displays actual void decision history. Linking a replacement requires an approved club void, a currently voided original, an eligible new approved same-ledger posting of the same type and verified amount, accessible receipt, and an explicit explanation/attestation. It never changes balances or creates ledger entries. The same replacement cannot be linked to different original postings.
- Follow-up links are append-only events in `clubauditentrynote`, separated from the report's original notes. A later link retains earlier link history. The linked posting and receipt hashes are compared against current data; changed evidence or posting is flagged, not silently treated as corrected. This is officer-attested correction tracking, not an automatic certification or independent approval of the replacement.
- Treasurer may preview eligible replacement receipts; Coordinator may view linked current receipt evidence. Both are scoped to the current completed audit and division. The audit's original receipt snapshot stays immutable. Current replacement evidence is live, not a new stored receipt snapshot.
- No schema migration or new tables are required. Use `php scripts/test_club_finance_audit_rules.php` and `php scripts/test_club_finance_audit_integration.php --database youthnexus_qi_test_20261217_105832 --allow-test-data` from a terminal configured to the normal database. The live test creates a synthetic fixture in the disposable schema, exercises the existing void approval model and creates synthetic replacement ledger rows solely in the test fixture. Do not run it on the main database.
