# YouthNexus Stage 7.1 — integration and database installation

## Supported configurations
Vanilla PHP MVC, PHP 8.2+, MariaDB 10.4-compatible metadata, InnoDB, `lower_case_table_names=1`. The reviewed reference is the user's actual Stage 6.0 schema export (61 tables, 39 triggers) plus the four tested workflow table definitions. This is schema-only, not a dump of live rows. No user credentials, demo data or real evidence included. The new coordinator runner deliberately refuses unknown/partial schema profiles; do not bypass the guard. A teammate with a different existing schema must export and review its differences before upgrade. Old test-only migration scripts retain their guards and are not called by the new runner.

### Existing installation
Back up the configured database (including triggers, routines and events), verify the backup/restore on a disposable database, stop Apache and every writer, and explicitly name the configured DB. First run read-only review:

```
php database/run_migrations.php --stage71 --database YOUR_CONFIGURED_DB
```

The accepted profiles are exact Stage 6.0 (old scheduling tables must be empty, with no dependencies or unmanaged outgoing deliveries), exact Stage 7.0 (63 tables, 35 triggers), or completed Stage 7.1. After approval/rehearsal only:

```
php database/run_migrations.php --stage71 --database YOUR_CONFIGURED_DB --apply --maintenance-confirmed --backup PRIVATE_FULL_SQL_DUMP --fingerprint PRIVATE_NEW_JSON_PATH
```

For Stage 6.0 only, add `--approve-empty-schedules` after confirming both scheduling tables are empty; no automatic retirement otherwise. The missing upstream file `migrate_asset_approval_workflow.php` is a CLI entry point for this same coordinated migration. It is not a second migration to run. The upgrade retains original enum order/values and records, verifies existing table/trigger definitions and workflow constraints, preserves original-column row fingerprints, and creates only missing tables for the supported old profile. Three additive ALTERs expand asset workflow enums, add transfer decision metadata and fund receipt URL, and make historical disbursement method nullable. New columns are NULL on old rows. 63 tables and 35 triggers remain the final target. No global server settings change. No DML, seeds, or bank/email actions.

### Fresh empty database (schema only)
Create a new empty database and configure the application to use it; never import into a populated database. Explicitly run:

```
php database/run_migrations.php --stage71 --database YOUR_EMPTY_CONFIGURED_DB --bootstrap-empty --maintenance-confirmed
```

The bootstrap refuses any existing table, view, trigger, routine or event; it creates the retained schema and triggers (without source-account DEFINER clauses) and four workflow tables. FK checks are disabled only for dependency ordering during empty creation, restored before verification. No user accounts or seed data; provision accounts and reference data through the team's separately approved setup. This bootstrap is a candidate until rehearsed in MariaDB. Do not run old demo/seed files or `--legacy-bootstrap` to fill a real database. The master runner requires explicit `--stage71` or `--legacy-bootstrap`; the latter retains the historical runner and is not an upgrade path for this branch.

### Verify and failure handling
`php database/run_migrations.php --stage71 --database YOUR_CONFIGURED_DB --verify` checks target schema. DDL auto-commits: after any apply failure keep writers stopped, retain the backup and logs, and inspect actual partial state; do not blindly rerun, drop tables, or restore. Backup and fingerprints are private. Existing trigger SQL mode/definers are not altered during upgrade; bootstrap creates new triggers under the installer account using the reviewed creation modes. The Stage 7.1 package provides a Windows rehearsal script for the actual local main environment; its outputs are required before main deployment.

## Reconciliation decisions
The 66 cached upstream paths were compared against the complete Stage 7.0 feature worktree (12 overlap paths, 8 textual conflicts). Divisional fund/evidence, independent receipt, cancellation/compensating ledger, compact asset and reversal-aware reports remain intact. Zonal sender debit with Processing until verified division receipt remains intact, while national/zonal upstream simplified method selection is adopted and old methods retained. New national incoming asset accept/reject panels coexist with outgoing zonal dispatches. Active scoped writer guards and receipt download scope were added for the new national/zonal asset paths and national allocation receipt. Ambiguous/missing national stock row is refused, not invented. The national allocation transaction now revalidates the officer and source/recipient accounts, refuses a missing/ambiguous active national ledger instead of inventing a 100-million opening balance, and blocks insufficient balance. Existing paired-ledger timing remains a team policy requiring confirmation. The existing upstream national request approval immediately credits the receiving zone, unlike its pending direct dispatch; national funding still uses the existing paired-ledger policy with uploaded receipt. Team must confirm these existing upstream semantics and test them before integration; no unapproved redesign of teammates' financial policy. Existing upstream announcement UI/badge changes are inherited, not a new notification implementation. Inspection scheduling remains retired. No new notification module, routes, schema, queue or polling.

## Evidence and acceptance
Stage 7.0 local installer passed 86 candidate states, 316 protected context files, 63 tables/35 triggers and all 59 prior table row fingerprints. Stage 6.9 local install passed 311 automated rule/mock/security tests. The prior transaction/concurrency/reversal and main browser tests were assumed passed for planning, not independently evidenced. Stage 7.1 requires actual isolated MariaDB migration and application acceptance: national direct dispatch accept/reject (exactly once, wrong zone denied), national request approve/reject (team-approved posting policy), national receipt upload/download (wrong roles denied), zonal/divisional recipient account and posting behaviour, existing club receipt/cancellation/reversal/inspection, PDF/CSV, shared role dashboards and protected evidence routes. Check both before/after record fingerprints and no mail or real bank transfers. No synthetic records in main. Record actual test output, not assumed pass.

## Git
Do not copy a merged source snapshot as a regular feature commit: first checkpoint the exact reviewed Stage 7.0 implementation using the explicit allowlist, then reconcile the cached upstream commit in a true two-parent merge after authorization. Local config.php, config.local.php, private uploads, old patches, data dumps, obsolete schedule creator and recovery utilities are excluded; no files are automatically deleted. Review separately owned ClubApplicationModel change and inspection email worker. The final merge payload retains both teams' source. If upstream changed since the reviewed cached commit, stop and re-review. Do not fetch/pull/merge/stage/commit/push without explicit authorization. Final PR targets team dev only after real acceptance. Notification development belongs to a separately authorized branch from an approved committed base.
