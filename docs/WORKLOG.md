# Project handoff

This file is the version-controlled handoff for continuing work across devices and assistants. Keep it current as decisions and milestones change. Read it together with `AGENTS.md` before editing.

## Current goal

Standardize application runtime, setup commands, PHPUnit, and E2E on PostgreSQL using isolated local databases, while preserving existing SQLite backup archive compatibility. PostgreSQL production approval and product scope remain unconfirmed.

## Current checkpoint — 18 December 2026

- Branch: `main`, at `fe0b48a` (`Merge origin/main`), three commits ahead of `origin/main`; the working tree was clean before the current documentation updates.
- The financial setup changes described as local in older handoff notes are present in commit `a8b13f1` and are tracked. They implement versioned company financial setup, review and approval, readiness reporting, and fiscal year/period preparation. Their presence in Git does not establish owner approval or accounting-policy approval.
- Journal draft deletion is present in commit `ac1424f` and its merged history. `DELETE /api/accounting/journal-entries/{entryId}` deletes drafts, retains an audit event, and protects entries outside the permitted draft case and entries with specified ledger, reversal, or opening-balance links. The frontend exposes the action and `AccountingJournalEntryTest` covers deletion, audit retention, repeat deletion, and protection of a posted entry.
- `config/system.php` also contains accounting-system branding defaults in the committed history. The repository does not record whether that change was separately approved.
- The 16 December full-suite baseline was 266 tests and 2,132 assertions on SQLite `:memory:`. On 18 December, `AccountingJournalEntryTest` and `CompanyFinancialSetupTest` passed on PHP 8.4.25/SQLite `:memory:`: 19 tests, 258 assertions, 74.304 seconds. No frontend build/lint or E2E result is recorded.
- PostgreSQL local verification on 18 December: PHP `pdo_pgsql` loaded, Laravel connected to PostgreSQL 19 database `nasaq_dev` as `nasaq_app`, all 26 migrations completed and `migrate:status` reported them `Ran`; `db:show` displayed 48 tables before failing during formatting because PHP `intl` is absent. Production-engine choice remains unconfirmed.
- The local `.env` was switched from SQLite to the new `nasaq_dev` PostgreSQL database; credentials are intentionally not recorded here. The existing SQLite database was not modified or removed.
- PostgreSQL compatibility work: the full suite on separate `nasaq_test` ran 267 tests/2,133 assertions and ended with 3 errors, all from the explicitly SQLite-only `SystemBackup` service; 264 other tests ended without errors. `HrTransactionExportTest` and `HrTransactionPersistenceTest` passed 53/53 (188 assertions) on PostgreSQL, and the affected SQLite set passed 75/75 (463 assertions).
- Test portability fixes: use a PostgreSQL trigger function for the atomic-posting failure simulation; wrap the deliberate unique-key violation in a nested transaction/savepoint; assert decoded audit JSON instead of comparing JSON columns as strings; make the overlapping item/deduction ID test deterministic. HR export rows are sorted by ID so row order is deterministic across database engines.

## 18 December 2026 — PostgreSQL system backup support

- Reason: the PostgreSQL suite exposed that `SystemBackup` was SQLite-only, blocking operational backup when using the local PostgreSQL development engine.
- Implementation: retained SQLite `VACUUM INTO`; added PostgreSQL custom-format `pg_dump` using an exported repeatable-read snapshot, archive catalog validation with `pg_restore --list`, and `backup:extract` into a private operator-led restore staging directory. Added configurable binary paths and process timeouts. No automatic live database restore was added.
- Verification: full SQLite suite passed **268 tests / 2,152 assertions** (49.721s); full PostgreSQL suite passed on isolated `nasaq_test` **268 / 2,152** (107.280s). Targeted `SystemBackupTest` passed on both engines **4 / 22 each**. `git diff --check` passed.
- Limits: PostgreSQL validation checks the custom archive catalog and associated files; it does not execute a restore or verify foreign keys by restoring. No `pg_restore` was directed at `nasaq_dev`.
- Next action at that checkpoint: run an isolated PostgreSQL restore round-trip; completed in the following entry.

## 18 December 2026 — PostgreSQL restore round-trip

- Used a temporary PostgreSQL 19 cluster in the workspace because the configured `nasaq_app` role has no `CREATEDB` privilege. Did not change role permissions or connect the restore to `nasaq_dev` or the user's PostgreSQL service.
- Migrated a temporary source database, inserted one test employee and private/public files, generated a backup through `SystemBackup`, extracted it through the service, and restored `database.dump` to a separate empty target with `pg_restore --exit-on-error --no-owner --no-acl`.
- Verification: restored employee count **1**, public base tables **48**, foreign-key constraints **121**, private file content matched, public file content matched. The temporary PostgreSQL process was stopped and its test cluster/artifact directories removed.
- Remaining limits: the application's `backup:verify` still checks archive/catalog integrity rather than performing a database restore; no automated restore exercise is configured. Continue with isolated frontend checks and confirm the intended deployment database engine.

## 18 December 2026 — Restart stale local API process

- User screenshot showed SQLite trying to open `nasaq_dev` as a file. `.env` and Laravel's current config reported PostgreSQL; `bootstrap/cache/config.php` was absent.
- Found the old PHP development server listening on port 8000, restarted it using `scripts/serve-local.ps1`, and verified `http://127.0.0.1:8000/up` returned HTTP 200.
- No migrations or database writes were run for this fix.

## 18 December 2026 — PostgreSQL defaults across runtime and test commands

- Reason: user requested routing all application queries and commands from SQLite to PostgreSQL after the PostgreSQL suite and restore round-trip succeeded.
- Changes: PostgreSQL is now the Laravel and queue fallback; `.env.example` targets `nasaq_dev`; setup requires `pdo_pgsql` and no longer creates a SQLite DB file; Composer no longer creates one; PHPUnit is pinned to `nasaq_test`; browser E2E fixtures require local `nasaq_e2e`. Kept SQLite PDO and legacy archive verification so old backups remain readable. Audited raw SQL: no SQLite-only application query path was found outside the legacy backup verifier.
- Verification: default `php artisan test --no-coverage` passed on PostgreSQL `nasaq_test`: **268 tests / 2,152 assertions** in 106.85s; direct `vendor/bin/phpunit --no-coverage` also passed 268/2,152 in 104.328s. Composer validation passed with existing exact-version advisories; changed PHP fixtures linted and composer/phpunit XML and PowerShell scripts parsed. Runtime discovery resolved PostgreSQL 19 client binaries. `config:show database.default` returned `pgsql`; `git diff --check` passed.
- Safety: PHPUnit may migrate/reset only `nasaq_test`; E2E may migrate only exact local `nasaq_e2e`. `nasaq_dev` was inspected with read-only `migrate:status`; no migration or data write targeted it.
- User clarification: the former SQLite records are test data only and do not need migration; no SQLite data was read or transferred.
- Verification follow-up: read-only `artisan migrate:status --database=pgsql` reports all **26 migrations Ran** on the configured local PostgreSQL connection.
- Next action: provision isolated PostgreSQL `nasaq_e2e` and run browser tests if UI-level PostgreSQL verification is needed.

## Decisions visible in the implementation, not confirmed as user-approved

- Only journal drafts are intended to be deletable; other workflow states are protected, and audit history is retained.
- Financial setup approval records a reviewed setup but does not itself enable accounting posting.
- Accounting branding defaults replace the previous HR settlement wording.

Treat these as implementation observations, not recovered approval records. Preserve the implementation while its scope and acceptance criteria are clarified.

## 18 December 2026 — Full system administrator permissions

- Reason: the user requested a system administrator account with every permission, including central system settings.
- Implementation: active `admin` now receives `manage-system-settings` in backend authorization/effective permissions and frontend navigation/page checks; the settings policy uses the central permission check. HR/reviewer denials and developer financial isolation remain.
- Verification: targeted backend test and frontend build results are recorded in `docs/TESTING.md`.
- Remaining risk: this panel can change branding, appearance, document numbering, and inspect service health; it does not expose secrets. Existing admin should refresh or sign in again to receive the updated permissions.
- Next action: sign in with the existing admin account and confirm the system settings panel is accessible.

## Next action

Provision the isolated PostgreSQL database `nasaq_e2e` and run the documented browser E2E workflow; then test concurrency on the selected deployment engine after owner confirmation.

## 20 December 2026 — Actionable opening balance prerequisite

- Reason: the user's opening balance screen showed `No query results for model CompanyFinancialSetupVersion`.
- Diagnosis: read-only aggregate inspection of local `nasaq_dev` found company setup `completed`, one fiscal year, zero financial setup versions, and zero opening balance batches. The endpoint's requirement for an approved financial setup is intentional; `firstOrFail` exposed that prerequisite as an unhelpful 404.
- Implementation: missing approved setup now returns HTTP 409 with an Arabic instruction to save, review, and approve the setup and choose opening trial balance. No journal/batch logic or accounting policy was changed.
- Verification: isolated PostgreSQL `AccountingOpeningBalanceTest` passed 4 tests / 33 assertions; no writes targeted `nasaq_dev`.
- Remaining risk: the user must choose and approve the appropriate reporting basis, year range, currency, and opening balance method for their organization.
- Next action: complete and approve the financial setup, then retry saving the opening balance as a draft.

## Continuation rule

Do not infer product approval from a commit or from code alone. Record confirmed decisions and verification results here when they are supplied or completed.

## 23 December 2026 — Phase 1: baseline and unified posting readiness

- Reason: user asked to start the accounting roadmap; Phase 1 requires a green baseline and consistent readiness indicators that do not announce posting without a valid open period.
- Baseline: full backend suite 269/2,150 passed on `nasaq_test`; frontend lint (1 pre-existing warning) and build passed.
- Implementation: one `postingReadiness()` feeds both `capabilities` and `setup.readiness`; adds the open-period and active postable account conditions and the `no_open_period` reason with an Arabic UI label. No posting enforcement, accounting policy, migration, or data was changed.
- Verification: targeted accounting/setup tests 24/312 passed; lint/build passed. Details in `docs/TESTING.md`.
- Remaining risk: whether policy-verification reasons should block the readiness flag is undecided (logged in `KNOWN_ISSUES.md`). `ACCOUNTING_SYSTEM_ROADMAP.md` "current work" section updated to reflect committed state.
- Next action: owner decision on policy reasons gating readiness; then Phase 3 design for period close/reopen with approvals.

## 23 December 2026 — Policy reasons as warnings; period close design

- Decision (user): unresolved reporting-framework/accounting-basis items are warnings only and do not gate posting readiness. Recorded in `DECISIONS.md`.
- Implementation: `setup.readiness.warnings` now carries those items, separate from `blocking_reasons`; `FinancialSetupPage` shows them in a separate warnings box, with a label map that also covers the `*_verification_required` reasons, which previously fell back to wrong text. The test was extended; `CompanyFinancialSetupTest` passed 6/81, and lint (1 pre-existing warning) and build passed.
- Design: `docs/ACCOUNTING_PERIOD_CLOSE_DESIGN.md` drafted (request → checklist → independent approval → close; governed reopen; new close-request table and `status` column with `is_open` kept as the enforcement flag). Not implemented.
- Next action: owner confirms the 6 decisions in section 14 of the design, then implement slice 1 (migration, model, checklist service, and read-only endpoint).

## 23 December 2026 — Period close design approved; slice 1 implemented

- Decisions (user): all six design proposals approved. Decision 4 was amended: self-approval is denied by default, but a per-user permission `self_approve_accounting_period_close` can be granted from user management (e.g. single-user companies). It is excluded from the automatic "all permissions" of `owner`/`admin` and is granted only when explicitly selected. Recorded in the design §6/§14 and `DECISIONS.md`.
- Slice 1: migration (period `status`/`closed_at`/`closed_by`, `accounting_period_close_requests` with a partial unique index for one pending request per period, and legacy closed periods converted with audit), models (`AccountingPeriod::applyStatus` plus a saving hook that keeps `status` in step with legacy `is_open` writers), the `AccountingPeriodCloseChecklist` service, and the read-only `GET /accounting/periods/{periodId}/close-checklist` endpoint.
- Verification: new tests 6/94; full suite 276/2,271 on `nasaq_test`; migration up/down and legacy conversion verified on `nasaq_test`.
- Remaining: the legacy `PUT /accounting/periods/{period}` `is_open` toggle still works until slice 2; `nasaq_dev` is not migrated.
- Next action: slice 2, which covers close requests (request/approve/reject/cancel), the new permissions including the opt-in self-approval, and removal of the direct toggle.

## 23 December 2026 — Period close slices 2–4

- Implementation: `AccountingPeriodCloseService` (request/approve/reject/cancel; lock order company → period → request; checklist re-run under lock at approval; soft lock `closing_review`) and controller routes for §9 of the design. Reopen shares the same service (slice 3). Permissions: `request_accounting_period_close` (owner, setup_manager) and `approve_accounting_period_close` (owner, reviewer). Opt-in `self_approve_accounting_period_close` (`UserPermissions::OPT_IN`) is excluded from admin defaults, owner role grants and the implicit admin `hasPermission`; user management can grant it explicitly (including for admin) and syncs it to memberships. The direct `is_open` toggle in `PUT /accounting/periods/{period}` is now prohibited, and closed or in-review periods cannot be edited. UI: `PeriodClosePanel` (status badge, checklist-first request form, pending requests with approve/self-approve/reject/withdraw) replaces the toggle; the API client error now carries `payload`.
- Verification: full suite 283/2,383 passed; lint (pre-existing warning only) and build passed. Details in `TESTING.md`.
- Remaining risk: no browser/E2E verification yet; `nasaq_dev` needs `php artisan migrate`. Concurrency of close vs. posting relies on the shared period row lock and is not yet load-tested on PostgreSQL.
- Next action: user runs the migration on `nasaq_dev` and tries the flow in the UI (request as owner, approve as reviewer); then slice 5 docs/E2E, or the next roadmap phase.

## 23 December 2026 — Period close migration applied to nasaq_dev

- At the user's explicit request, `php artisan migrate` ran on local `nasaq_dev`; only `2026_12_23_000001_add_accounting_period_close_workflow` was pending, and it completed in 333ms.
- A read-only check found 1 period (`open`), 0 status/`is_open` mismatches, 0 close requests, and 0 legacy-converted periods (no period was closed before).
- Next action: manual UI check of the close flow (owner requests, reviewer approves).

## 23 December 2026 — Period close verified in the browser

- At the user's request, the app was run and the close flow driven in Chrome against synthetic data in disposable `nasaq_test`. `nasaq_e2e` does not exist and `nasaq_app` cannot create databases; `nasaq_dev` was not used, to avoid closing its only real period and needing real passwords.
- Result: request → soft lock → reviewer approval → closed; sequential block; reopen reason validation; reject with mandatory reason. All behaved as designed, with no console errors. Details in `TESTING.md`.
- Next action: review and commit the 23 Dec changes; then a permanent Playwright spec once `nasaq_e2e` is provisioned by a DB admin; consider surfacing pending close requests more prominently for approvers.
- Follow-up: per user request, the pending close-requests panel now sits at the top of the accounting setup page with a pending count; verified in the browser.

## 24 December 2026 — Working-style instructions added to CLAUDE.md

- At the user's request, their working-style instructions (explain before coding and wait for approval; the user writes the accounting core with hints and review; one small step at a time; post-step explanation; non-negotiable accounting rules) were appended verbatim to `CLAUDE.md`, keeping the existing pointer to `AGENTS.md`.
- Conflict raised and resolved: "do not change files outside the task" vs. `AGENTS.md` handoff updates. User decision: updating the handoff records is a fixed part of every task.
- Next action: user decides whether to push `accounting/period-close`; future accounting-core work follows the new CLAUDE.md flow (explain → approval → user writes → review).
