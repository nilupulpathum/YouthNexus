# Divisional integration and migration sequence

The reviewed integration preserves National → Zonal two-phase receipt confirmation, while new Zonal → Divisional and Divisional → Club transfers post both ledgers atomically. The National sender debit is committed at dispatch; the Zonal credit is posted once after exact bank-amount confirmation. Existing asset and audit histories remain intact.

## Supported database profiles

Use Windows MariaDB with the exact reviewed Stage 7.1 baseline (63 tables, 35 triggers). The dispatcher recognizes the quantity extension (66 tables, with or without the notes column), and the final audit extension (69 tables). It does not accept arbitrary extra tables, partially installed extensions, trigger changes, or unknown schema definitions. Older Stage 6.0/7.0 databases must follow `docs/stage71-integration.md` first. Empty installs require its explicit bootstrap procedure and reviewed prerequisites; do not replay the legacy runner against an existing database.

Run all commands with the appropriate local configuration, verified target name, and PHP CLI. Example for a configured `youthnexus` database:

```powershell
$php = 'C:\xampp\php\php.exe'
& $php database/run_migrations.php --divisional-upgrade --database youthnexus
& $php database/run_migrations.php --national-receipts --database youthnexus
```

Both commands are read-only by default. Stop if either reports an unknown schema or ambiguous transfer. For apply, first stop **all** application writers (including test servers, background jobs and Apache), take a private full backup with data and triggers, verify its restore into a separate database, then rehearse the commands on a dedicated `youthnexus_qi_test_...` clone. Use `--rehearsal` only with a disposable database different from the configured database. Do not commit or upload private backups.

```powershell
# $backup is the full verified backup path for this target
& $php database/run_migrations.php --divisional-upgrade --database youthnexus --apply --backup "$backup" --maintenance-confirmed
& $php database/run_migrations.php --divisional-upgrade --database youthnexus --verify
& $php database/run_migrations.php --national-receipts --database youthnexus
& $php database/run_migrations.php --national-receipts --database youthnexus --apply --backup "$backup" --maintenance-confirmed
& $php database/run_migrations.php --national-receipts --database youthnexus --verify
```

Stop on any nonzero exit. The extension migrations use DDL that auto-commits; do not retry a partial failure blindly. The National settlement is a separate data-only transaction: it marks only unmarked, exact approved legacy pairs Completed, inserts a migration audit marker, and never creates or changes LedgerEntry or Ledger rows. A new marked sender-only dispatch stays Processing. Invalid or ambiguous pairs block the whole settlement, and their allocation IDs are printed for manual investigation. Historical Completed rows are not rewritten. The presence of a valid posting pair does not independently verify an external bank statement. An active NYSC administrator is required only when actual legacy updates are needed; the audit attribution is explicitly a system migration, not a human receipt confirmation.

Do not run `--legacy-bootstrap` as an upgrade, or older individual verifiers against a final extended schema. Use the dispatcher for supported complete states. National settlement is intentionally not included in the legacy replay list. Do not run legacy demo seed scripts as integration tests.

## Regression testing

Run `scripts/test_divisional_dev_integration_rules.php` without database access; run the existing audit, quantity, security, schema and report rule suites. Rehearse National settlement on disposable data, verify the schema and financial balances, and exercise actual transfers across all three levels. Use the separate synthetic databases for model and browser tests; never point test fixtures at the main database. Check the shared allocation view in both modes: only Zonal should show incoming National funds and received-funds history.

The new `scripts/test_divisional_dev_integration.php --database youthnexus_qi_test_YYYYMMDD_HHMMSS --allow-test-data` model-level test requires a fresh, local, schema-only copy of the final 69-table profile. It refuses a populated financial/user schema and the configured application database, creates isolated synthetic actors, and exercises National dispatch and confirmation, Zonal-to-Divisional and Divisional-to-Club postings. It uses synthetic proof data and does not upload real receipts or send mail. It leaves test fixtures in that disposable database; use a fresh clone for each run. This is separate from testing the legacy settlement's apply transaction on a verified restored clone.

### UI and retained historical regression suites

`php scripts/lint_views.php` validates dashboard views against the existing legacy baseline. The standalone club finance audit print template lives in `app/views/print/` (not a dashboard workspace), with its unchanged report route, data guard and print markup covered by `scripts/test_club_finance_audit_print.php`. The seven club action toolbars use the existing shared `.dw-top-actions` class. No baseline entries are added to hide new findings.

The asset receipt and cancellation mock tests explicitly seed historical in-transit transfers. New divisional-to-club dispatches are not historical fixtures: `scripts/test_club_asset_immediate_transfer_mock.php` verifies the current completed transfer, paired stock posting, retained sender evidence, request approval, replay rejection and rollback against the in-memory PDO double. The receipt and cancellation mocks still exercise the retained historical model methods, not public routes. The fund reconciliation and cancellation mocks and pure rule tests remain as historical model coverage; passing them does not mean those recipient workflows are active in the application. All these mocks and print/rule checks are CLI-only and do not connect to MariaDB or send email. Run each as its own PHP process. Use real disposable databases and browser acceptance tests separately for the integrated application.
