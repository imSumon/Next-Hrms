# Next-HRMS — Claude Code Project Handover

> Status snapshot: 2026-11-12 (historical). Current state: see the central project knowledge folder below. This document is a handover based on prior development discussions, **not** a fresh repository audit. Verify file paths, behavior, and current Git status before relying on them.

## Mission and scope

Build a **universal, configurable, multi-company HRMS**, not a copy of any one legacy client. Phase 1 must deliver basic-to-moderate core workflows end-to-end with targeted tests and UAT before Phase 2 advanced automation. Current priority: **Attendance → Shift & Roster → Monthly Attendance Closing**.

Technology: **Laravel 13 backend, React frontend, PostgreSQL only**. Windows local project root:
`D:\Project -All\Proedge HRMS\next-hrms`

The earlier standalone Next-HRMS React prototype is a design/UAT reference, **not** the active Laravel application. Do not confuse its repository or deployments with this codebase.

## Operating rules — mandatory

1. **Inspect first; make the smallest safe change.** Use narrowly scoped files and prompts; avoid whole-repository scans and repeated broad audits.
2. **Do not modify code, run migrations, seed databases, change configuration, install packages, run Git write commands, or deploy without explicit user approval.** Read-only inspection is allowed when requested. Before any approved edit, identify exact files and expected behavior.
3. **Preserve all existing changes.** Previous reports showed approximately **194 modified/untracked Git entries** and a Cursor review panel with ~196 files. These counts may have changed. Never use `git reset --hard`, `git clean`, bulk discard/Undo All, destructive checkout, or overwrite uncommitted work.
4. **PostgreSQL only.** Never silently switch tests to SQLite/MySQL. Confirm actual test database and transaction behavior before running tests. Do not touch UAT or production databases without separate approval.
5. **Targeted tests once** after a small approved change. Avoid full test suites, repeated retries, and browser automation unless needed and authorized. Report blockers rather than looping.
6. **Company isolation and authorization are critical.** Scope data by company context and existing grants; do not hard-code role names as substitutes for permission checks.
7. **No assumptions of success.** Distinguish inspected, implemented, test-passed, and browser/UAT-verified. Do not claim a login or workflow works unless actually tested.
8. **One step at a time.** Explain the immediate step, wait for output/approval, then continue. Keep responses concise and cost-conscious.
9. Do not expose source code, credentials, employee records, or private client data to external providers without approval and a privacy review. Never print secrets.
10. Preserve stable UAT URLs and exact release/version display when working on prototype releases; no UAT/production changes without approval.

## Resource optimization and backup policy — mandatory (PO, 2026-11-29)

- No automatic backups for every development gate.
- Reuse existing verified backups and recovery checkpoints (including Git checkpoints) where sufficient.
- No routine UI, frontend or recoverable source-code backups; never back up `node_modules`, `vendor`, build artifacts or caches.
- If a critical change cannot be safely recovered otherwise, explain why and request approval for a targeted backup first.
- Verified database backups remain required before migrations, destructive operations or significant irreversible data changes.
- No full project backups without explicit approval.
- Avoid repeated assessments, scans, duplicate evidence and unnecessary token consumption.

## Known architecture and rules

### Attendance
- All employees, including garments workers, laborers, and security guards, ordinarily punch using an **authorized electronic method** (ID/PIN, biometric, RFID/card, etc.).
- Device/network/power outages and missed punches require an **exceptional fallback** (controlled CSV/XLS import or HR-assisted entry) with reason, evidence, authorization, and audit trail; not a parallel normal attendance process.
- Legacy pipeline was device → third-party cloud → Proedge database. New architecture aims for direct, reliable ingestion with deduplication, employee/device/company mapping, validation, reconciliation, and auditable closing.
- Existing attendance setup integration tests previously passed for normal, late, missing, overnight, audit, effective dating, authorization and company isolation. This is **not** proof that all attendance features are complete. Overnight punch-window limitations were previously noted.

### Shift & Roster
- HR can assign shifts individually or in bulk, create drafts, check conflicts, and publish selected drafts.
- Published roster rows must be **application-level immutable**; `lockForUpdate()` alone is only a transactional database lock.
- Employees' My Roster displays **published** rows only, subject to configured future visibility; next-month rosters should become visible when published under the applicable policy.
- Simplified publication UI: **Roster Review & Publish**, **Publish Selected**, **Select All Drafts**, **Clear Selection** when approval is disabled.
- Monthly roster reporting needs month, department, and eventually **Unit/Branch** filters with pagination, but org hierarchy must be inspected before implementation. Do not invent columns or hard-code a garment-specific hierarchy.

## Last verified coding milestone

> Historical (2026-11-12). The current milestone is in the knowledge folder's `06_Development_Status.md` and `10_Latest_Handover.md`.

A targeted regression test was added to:
`tests/Feature/RosterWorkflowTest.php`

Test name:
`test_a_published_roster_entry_cannot_be_overwritten_by_a_later_draft_save`

Behavior: create draft, publish it, attempt a conflicting later draft save for the same employee/date; verify save skipped and original published entry, shift, ID, and row count preserved.

Previous command:
`php artisan test --filter=test_a_published_roster_entry_cannot_be_overwritten_by_a_later_draft_save`

**Previous result: PASS — 1 test, 11 assertions, ~10.6 seconds.** Do not claim this was re-run in the current session.

Important test setup: `RosterWorkflowTest` extends `EmployeeDatabaseTestCase`; its `createApplication()` previously selected PostgreSQL **`proedge_new_hrms_test`** with `DatabaseTransactions`, overriding an apparent SQLite configuration in `phpunit.xml`. Recheck this before running any tests.

## Start here — central project knowledge (mandatory)

The authoritative, continuously maintained project record is:
`D:\Project -All\Proedge HRMS\NREE-HRMS-Project-Knowledge`
(private repository: `imSumon/NREE-HRMS-Project-Knowledge`).

At the start of every session, read in this order:
1. `00_Project_Master_Index.md`
2. `10_Latest_Handover.md`
3. The relevant approved decisions in `05_Decision_Register.md`
4. The relevant architecture and business rules (`03`, `04`, `13`, …)
5. The current authorized development gate given by the Product Owner

After each accepted development gate, update the knowledge folder (per `11_Knowledge_Maintenance_Protocol.md`):
changes completed, approved decisions, tests and verification results (implemented / test-verified /
browser-verified / UAT-verified kept distinct), open issues, remaining work, and the next authorized task.
Also add one concise entry to section 12 of `docs/UNIVERSAL_HRMS_PAY_M1C_MASTER_HANDOVER.md`.
Never treat chat memory as the project record; never record secrets or real personal data there.

## Relevant previous development baseline (verify before use)

- Local development DB: `proedge_new_hrms`; test DB: `proedge_new_hrms_test`; `proedge_new_hrms_uat` exists but was not to be modified.
- Previous attendance setup work included action grant `manage_attendance_setup` and scoped company authorization.
- User wanted garments-industry sample data for UAT but not hard-coded industry-specific architecture.
- React demo and local Laravel app are separate workflows; do not use old prototype credentials as proof of current local app access.

## Efficiency and reporting format

For each task, respond with:
- **Observed:** concise, verified findings and paths.
- **Proposed:** smallest change and expected effects (before editing).
- **Validation:** one targeted test or manual check, if authorized.
- **Status:** done / blocked / awaiting approval; list changed files and any risks.

Keep context short. Use a fresh coding conversation for a distinct task when necessary; reference this file and only relevant source files. Never reread the entire repository to reconstruct history.

## AI provider/cost note

Cursor Pro+ included usage was reportedly exhausted before its December 3, 2026 renewal. Claude Code may be used with a Claude subscription or a separately configured third-party provider; **verify which provider is active and whether it incurs API charges before agent work**. Free model availability and tool-calling quality are not guaranteed. This handover does not authorize purchases or provider changes.
