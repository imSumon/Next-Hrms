# Universal HRMS — Master Handover after PAY-M1c (Salary Management)

**Prepared:** 2026-11-28, Gate PAY-M1c-CLOSE. Documentation only: no database access, test, build, server action or Git write was made to produce it.

**Authority:** for payroll decisions, `docs/UNIVERSAL_HRMS_PAYROLL_PHASE1_DECISION.md` (sections 1–27) is authoritative; this handover summarizes it and points to evidence. Project operating rules are in `CLAUDE.md`.

**How to read status labels:**

| Label | Meaning |
|---|---|
| **Verified** | Proven by a recorded test run, database check or API run in an accepted gate (the gate is named) |
| **PO-accepted** | Accepted by the Product Owner from their own browser session; not observed by Claude |
| **Source only** | Implemented and statically checked, not executed |
| **Estimate** | A judgement from reading source, not measured |
| **Deferred** | Intentionally not done; needs a future gate |

---

## 1. Architecture and environment

| Item | Value |
|---|---|
| Backend | Laravel 13.35 on PHP 8.3.30 (`D:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe`; the installed PHP 8.0 is incompatible) |
| Frontend | React 19, react-router 7, Ant Design 5, Vite 7 (`frontend/`). The real app is the `/session/*` pages; `/admin/*` and `session.tsx` are the older preview demo |
| Database | PostgreSQL 18.6 only, 127.0.0.1:5432, server ID 7694707497988598612, data directory `G:/postgre_data` |
| Databases | `proedge_new_hrms` (dev), `proedge_new_hrms_test` (tests), `proedge_new_hrms_uat` (UAT), `proedge_new_hrms_uat_restorecheck` (restore rehearsal; **keep untouched**) |
| Multi-company | Every business table is company-scoped; `RequireCompanyContext` binds `App\Tenancy\CompanyContext`; one membership auto-selects, several require a choice (`POST /company`, Blade chooser) |
| Authorization | Company-scoped action grants (`attendance_payroll_action_grants`), never role names. Salary uses `manage_salary_structure` |
| Audit | `EmployeeAuditTrail::record`, written in the same transaction as the change |

**UAT runtime (Verified, T1D-4-F1 to T3):**
- **Backend:** `http://127.0.0.1:8785`, started through the external wrapper `D:\Project -All\Proedge HRMS\uat-runtime\launcher\uat_backend.php` → `php -d extension=ffi -d ffi.enable=true artisan hrms:serve-uat-database`.
  - The serving child runs with `zend.exception_ignore_args=On`, `display_errors=Off`, `expose_php=Off`, `ffi.enable=false` and `variables_order=EGPCS`.
  - It is single-process (`php -S`).
- **Frontend:** `http://127.0.0.1:8784`, `vite preview --config vite.uat.config.ts`, run from `frontend/`; it proxies `/api`, `/login`, `/company`, `/logout`, `/employees`, `/css` and `/up` to 8785.
- **Database role:** `hrms_uat_app`, least-privilege and UAT-only (pg_hba rules A–E).
- **Storage and credentials:**
  - storage is external and restricted: `D:\Project -All\Proedge HRMS\uat-runtime\storage`;
  - credentials are in `D:\Project -All\Proedge HRMS\uat-runtime-credentials\`. **Never display their contents, and never read `uat-credentials\`.**
- **Port boundaries:** ports 8780 and 8782 belong to another project (Pundit); leave them alone.

**Database command rule:** always set `DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=<target> DB_URL=` explicitly, with `PG*`, `DATABASE_URL` and `HRMS_*` unset.

## 2. Phase 1 modules and status

| Module | Status | Source of truth |
|---|---|---|
| Employee management, lifecycle, employment episodes | Implemented; tested in earlier stages (not re-verified in PAY-M1c) | `docs/UNIVERSAL_HRMS_STAGE4A…`, `STAGE4C…`, `STEP20C…` reports |
| Authentication, company membership, company chooser | Implemented; used live in T2 [Verified for the 4 UAT accounts] | `docs/UNIVERSAL_HRMS_STAGE4B…` |
| Organization masters (departments, designations, branch/unit/location nodes, dated employment assignments behind a flag) | Implemented; department import tested on the test database in earlier gates | `docs/UNIVERSAL_HRMS_ORGANIZATION_MASTERS_PERMISSION_DECISION.md` |
| Attendance (punch recording, processing, punch windows, punch attribution, missing-punch recovery, periods, closing, payroll handoff) | Implemented. End-to-end UAT on synthetic UAT-ATL data through finalization of Oct 1–14 and a 280-line handoff (earlier gates, **test database**). **Not set up in `proedge_new_hrms_uat`** | `docs/UNIVERSAL_HRMS_ATT_CALC_UAT_6B4_ATTENDANCE_TO_PAYROLL_CHECKPOINT.md` |
| Shift & Roster (assignments, drafts, publish, My Roster) | Implemented in earlier gates; Unit/Branch report filters not built | `CLAUDE.md` |
| Leave (types, positions, movements, approvals) | Implemented in earlier gates; outside PAY-M1c scope | Leave audit documents |
| Payroll intake (periods, runs, attendance inputs) | Implemented; 100 values copied with 0 mismatches (test database) | Decision document, section 1 |
| **Salary Management (PAY-M1a–M1c)** | **Closed for Phase 1 UAT scope; not release-ready** | Decision document, sections 18–27 |
| Payroll policy, calculation, register, approval, payslip (PAY-M2–M6) | **Not started** | Decision document, sections 6 and 14 |

Earlier-module statuses come from earlier gate reports and were **not re-verified** in this milestone.

## 3. Salary Management: decisions and implementation

**Design (approved; Verified by tests):**
- **Hierarchy:**
  - system Main Category (Earnings / Deductions);
  - company Subcategory;
  - company Salary Head with an unchangeable system purpose and a database-enforced payroll usage (`recurring_salary`, `approved_flat_input`, `classification_only`). See 18.3–18.4.
- **Assignments:**
  - effective-dated, immutable versions per employee and employment episode, stored as half-open ranges;
  - a declared line count is enforced at commit, and at least one earning line is required;
  - void without automatic reactivation; explicit, exact reactivation instead;
  - inactive heads can only be carried forward unchanged (DQ-2, D-2B-1 to D-2B-6).
- **Concurrency:**
  - per-employee `FOR NO KEY UPDATE` lock and a 5-second transaction-local lock timeout;
  - `expected_latest_version` and `expected_latest_state` are mandatory on every change (D-C03B); a stale request gets a sanitized 409.
- **Error protection:**
  - strict JSON-only input (D-2D-1 to D-2D-4);
  - sanitized database errors carrying a reference (D-2A-3);
  - SEC-A/B/C (Section 25);
  - controller-path response middleware (27.3).
- **Status report:** D-3B-01 to D-3B-13 (27.3).

**Main source paths:**

| Area | Path |
|---|---|
| Migrations | `database/migrations/2026_11_19_090000_create_payroll_salary_structure.php` and the PAY-M1b hierarchy migration |
| Models | `app/Models/PayComponent.php`, `EmployeeSalaryAssignment.php`, `EmployeeSalaryAssignmentLine.php` (plus the subcategory model) |
| Registries | `app/Payroll/SalaryStructureRegistry.php`, `SalaryAssignmentRegistry.php`, `SalaryAssignmentStatusReport.php` |
| Error protection | `app/Payroll/SalaryDatabaseErrors.php`, `SalaryRequestExceptions.php`, `app/Http/Middleware/ProtectSalaryResponses.php`, `app/Http/Requests/SalaryRequest.php` and its subclasses |
| Controllers | `app/Http/Controllers/SalaryStructureController.php`, `SalaryAssignmentController.php` |
| Routes | `routes/web.php` (salary group: `RequireAttendancePayrollAction:manage_salary_structure`, then `ProtectSalaryResponses`) |
| UAT runtime | `app/Uat/UatRuntimeGuard.php`, `UatStorageAcl.php`, `UatJobObject.php`, `app/Http/Middleware/RequireUatDatabase.php`, `app/Console/Commands/ServeUatDatabase.php`, `frontend/vite.uat.config.ts` |
| Frontend | `frontend/src/pages/RealSessionSalaryStructurePage.tsx`, `RealSessionEmployeeSalaryPage.tsx`, `RealSessionSalaryAssignmentStatusPage.tsx`; `frontend/src/lib/salaryStructureApi.ts`, `salaryAssignmentApi.ts`; `frontend/src/components/ActiveCompanyIndicator.tsx`, `ShiftRosterLayout.tsx` |

**Salary API: 14 routes, all requiring session, company context and `manage_salary_structure`:**

| Method | Path |
|---|---|
| GET / POST | `/api/payroll/subcategories` |
| PATCH | `/api/payroll/subcategories/{subcategory}` |
| POST | `/api/payroll/subcategories/{subcategory}/deactivate` |
| GET / POST | `/api/payroll/components` |
| PATCH | `/api/payroll/components/{component}` |
| POST | `/api/payroll/components/{component}/deactivate` |
| GET | `/api/payroll/salary-assignments` (history) |
| GET | `/api/payroll/salary-assignments/valid-on` |
| GET | `/api/payroll/salary-assignments/status` |
| POST | `/api/payroll/salary-assignments` |
| POST | `/api/payroll/salary-assignments/reactivate` |
| POST | `/api/payroll/salary-assignments/{assignment}/void` |

Also used: `GET /api/company/context` (inside `RequireCompanyContext` since T2-F1).

**React routes:** `/session/payroll/salary-setup`, `/session/payroll/employee-salary`, `/session/payroll/salary-assignment-status`.

## 4. UAT accounts (no passwords here)

| Account | Memberships | Grants |
|---|---|---|
| `uat-masters@example.test` | Company A (organization masters) | `manage_salary_structure` in A |
| `uat-both@example.test` | Companies A and B (employee management) | `manage_salary_structure` in A only |
| `uat-a-only@example.test` | Company A (employee management) | none |
| `uat-b-salary@example.test` | Company B (organization masters) | `manage_salary_structure` in B |

- **Company IDs:** A is `01M55ARSBX4G7J9YV0HCXQJB7E`; B is `01M55ARSC81JRC3K8BH0B9V8EX`.
- **Attendance and roster grants:** no account holds any, so those menus are hidden as expected.
- **Sign-in:** the Product Owner signs in manually in Chrome. Claude uses the restricted runner `uat-runtime\launcher\uat_t2_runner.php`, which keeps cookies in memory only, and never touches the Product Owner's browser session.

## 5. Current database baseline

**`proedge_new_hrms_uat` (Verified, T3 reconciliation):**

| Item | Value |
|---|---|
| Salary versions / lines | 76 / 425 |
| Subcategories / heads | 9 / 17 |
| Audit events | 371 |
| Organization and access | 2 companies; 22 departments (A 20, B 2); 70 employees; 73 episodes; 4 users; 5 memberships; 3 grants |
| Schema | 34 migrations; 61 tables; 9 salary triggers |
| Integrity | R1–R9 all 0 |
| Company B salary data | Preserved |

**`proedge_new_hrms_test` (Verified, T3-B):** 1,136 audit events, 18 grants and empty salary tables; fingerprints unchanged after T3-B.

**Latest backups:**

| Backup | Location | SHA-256 |
|---|---|---|
| UAT, T3 | `backups/restricted/pay-m1c-t3_20261128_230809/` | `f2613005…e051` |
| UAT, T2 | `backups/restricted/pay-m1c-t2_20261128_220000/` | `a38c328b…2fbb` |
| Test database | `backups/proedge_new_hrms_test_pre_pay_m1c_t1d_2s_f2_20261128_132847.dump` | `827b0bae…98c7` |

## 6. Accepted tests and evidence

| Gate | Result |
|---|---|
| PAY-M1c-SEC-T (latest full salary regression) | 144 tests, 3,076 assertions passed (9 suites) |
| T1D-1T-R1 (UAT guard and security) | 62 tests, 1,227 assertions |
| Later UAT-runtime suites | `UatRuntimeGuardTest` 19, `UatStorageAclTest` 23, `UatJobObjectTest` 9, `UserPasswordResetAuditTest` 11, `UatDatabaseGuardMiddlewareTest` 27 tests |
| T2-F1 | `CompanyContextRouteTest` 3 of 3 |
| T3-B | `SalaryStructureRegistryTest` 15 of 15, 164 assertions |
| T2 / T3 live | Four-account matrix, functional ledger, A1/A2/C/D [API/DB] |

Evidence folders are under `D:\Project -All\Proedge HRMS\backups\evidence\pay-m1c-*`. The concurrency harness for the earlier registry-level runs is in `tools/concurrency/`.

## 7. Remaining defects, limitations and release blockers

**Limitations (Deferred, not PASS):**
- No simultaneous HTTP concurrency (D-T3-07); database-transaction concurrency passed.
- The in-flight company switch was assessed by source inspection only.
- The dual-company salary case is covered by automated tests only.
- Browser-based salary mutation workflows were not exercised.
- Attendance and Shift & Roster with the shared layout are deferred to Phase 1 integration UAT.

**Open defects (P3):**
- The department dropdown shows the first 15 until the user searches.
- D-T2-02: a refused company switch gives no feedback.
- Minor table and navigation layout issues.
- A stale comment about `/api/company/context` in `tests/Feature/UatDemoLoginTest.php`.

**Release blockers:**
- Production least-privilege role and migration-role separation.
- Production `APP_DEBUG`, binding masking and PHP exception-argument settings.
- Log access.
- Secure cookies and HTTPS.
- A negative CSRF test.
- The SEC-C 2xx residual, SEC-B short-text reflection and the SEC-A fallback.
- HTTP concurrency.
- Git commit and release procedure.
- No real salary data until these are closed.

See decision document 27.8 and 27.10.

## 8. Uncommitted work and Git status

- **Branch:** `main`. Latest commit `9a99bfb` ("Implement attendance and leave workflow foundations").
- **Working tree (`git status --porcelain -uall`):** 353 entries before this gate, **354** after it (this handover is the only new entry). All PAY-M1a to PAY-M1c work is **uncommitted**.
- **Manifests:** `backups/evidence/pay-m1c-close_20261128/`.
  - Protected (uncommitted files outside the approved changes): **328**.
  - Authorized source changes: **21**.
  - Governance documentation: **2**.
- **Hard rule:** never use `git reset --hard`, `git clean`, bulk discard or a destructive checkout. Commit only through an approved gate.
- `frontend/dist` is git-ignored; it was last rebuilt in T2-F2 and is served live by the UAT preview.

## 9. Development governance policy (approved)

**Level 1 — Routine** (documentation, read-only, non-database source):
- Git recovery or affected-file protection.
- No database backup.
- Targeted verification only.

**Level 2 — Functional** (functional source, synthetic data changes, focused UAT):
- Risk-based source and database protection.
- Reuse verified backups where appropriate; a fresh backup only when recovery justifies it.
- Focused functional and integration testing.

**Level 3 — Critical** (migrations, privilege or authentication changes, production-affecting or irreversible work):
- A fresh verified backup.
- Explicit approval.
- A rollback plan.
- Security and data-integrity verification.

**General rules:**
- Avoid repeated scans, backups and infrastructure checks.
- Preserve uncommitted work.
- Minimize AI token use.
- Consolidate governance at milestones.
- No unauthorized Git writes, migrations, privilege changes or deployment.
- Stop on critical security or data-integrity failures.

## 10. Next milestones

**PAY-M2A Payroll Policy (next; not authorized):**
- **Scope:** an effective-dated company payroll policy and a pure payable-day and proration calculator, unit-tested on handed-over attendance counts.
- **Inputs already approved:** PAY-Q2 (`calendar_days` default or `fixed_30`, capped at the monthly amount), PAY-Q4 (no late deduction), PAY-Q5 (exact decimals, half-up lines, net rounding none or whole taka as a separate adjustment line), PAY-Q7.

**PAY-M2B Payroll Inputs (after PAY-M2A; not authorized):**
- **Scope:** approved flat OT inputs as separate monetary payroll inputs (D5), with submission, approval, evidence and audit, under the separate grants `submit_payroll_input` and `approve_payroll_input`; nobody may approve their own submission (J1).
- **Constraint:** inputs are not stored in `payroll_run_attendance_inputs`.

**Recommended PAY-M2A starting point:** a Level 1 read-only design gate (**PAY-M2A-0**).
- **Inspect:** the payroll period, run and attendance-input schema; `app/Payroll/PayrollAttendanceIntake.php`; the attendance handoff counts and the company timezone source.
- **Propose:**
  - the policy table (columns, effective-dating and immutability once a run uses a version);
  - the grant for managing policy;
  - the calculator interface and its unit tests;
  - the open decisions in section 11.
- **Only after approval:** source (Level 2), then a test-database migration (Level 3).

## 11. Unresolved payroll design decisions

| Item | Status / question |
|---|---|
| Grant for maintaining the payroll policy | Undecided (reuse `manage_salary_structure`, or a new grant?) |
| Policy version immutability | Proposed: a version used by a calculated or finalized run can't change; to be confirmed in PAY-M2A |
| Working-day proration basis | Deferred (PAY-Q2) |
| Paid flag on leave types | Needed before leave days can be classed as paid (PAY-Q3) |
| HR decision table for incomplete days and `dispose_incomplete_attendance` | Planned for PAY-M3 (PAY-Q3, Q3a–Q3c) |
| Payroll enforcing employment-episode dates independently of salary validity | Required in calculation (D-2B-4) |
| Synthetic full-month attendance period for payroll UAT | Must be prepared through its own gate before PAY-M3 UAT (PAY-Q6) |
| Attendance data in `proedge_new_hrms_uat` | Not present; needed for integrated payroll UAT |
| Description snapshots of heads in finalized results and payslips | Deferred to PAY-M5/M6 (D-2A-2) |
| Classification-only heads becoming payable | Deferred, undecided (J5) |
| Employer contributions, bonus automation, complex OT, tax (PAY-TAX-01) | Phase 2 or out of scope (D3, D4, section 2) |
| `calculate_payroll` / `approve_payroll_run` grants and calculator ≠ approver | Approved (PAY-Q8); implemented in PAY-M3 and PAY-M5 |

## 12. Progress log after this handover

| Date | Gate | Outcome | Status |
|---|---|---|---|
| 2026-11-29 | **UX-NAV-01A/B** — unified authenticated application | Login and company selection land on `/session`, which opens the first workspace the member's own grants allow (fallback My Roster; no session → `/login`; no company → `/company`). The 10 remaining Laravel-session React pages now use the one AppShell (sidebar, header, page title, breadcrumbs, active-menu highlighting; NREE / Pro-edge branding and VERSION 0.10.0 kept). The employee directory and other employees' profiles are enforced on the backend (Blade and API) for employee managers and operational grants only; self-service members read only their own linked record (My Profile). Blade create/edit pages link back with "NREE HRMS home". | **Verified:** 113/115 targeted tests pass (2 pre-existing failures unrelated: `LeaveWorkspaceUiContractTest`, `EmployeeAuditTest::test_employee_creation…`); frontend type check and build pass; real logins for the three dedicated UAT accounts land on `/session/attendance/dashboard`, `/session/leave/approvals` and `/session/leave`. **PO-accepted:** interactive browser UAT passed all 12 checks across the three accounts. Uncommitted. |
| 2026-11-29 | **ATT-FIX-01A (B1)** — weekly-off status configuration | Weekly-off and weekly-off-worked codes are set through the policy service, validation, API and Attendance Setup form; omitted codes are kept; legacy roster-window codes cannot be changed; changes are audited. | **Verified:** 96/96 targeted tests; frontend build. PO-accepted. Uncommitted. |
| 2026-11-29 | **ATT-FIX-01B / 01B2 (H8)** — employment-date eligibility | Shared `EmploymentEligibility` service (joining and last working dates inclusive; gaps between episodes excluded; episode status ignored for historical dates). Calculation, preview, recalculation, missing-punch and freshness refuse dates outside employment **and** employees with no recorded employment episode (undetermined; never counted absent). Expected days, closing and payroll handoff count only eligible dates; results outside employment, undetermined employees and employed-but-unscheduled employees block closing and handoff, listed on Periods & Closing. Results are never deleted or rewritten. | See the gate report; October UAT target denominator 1,829 eligible employee-days (A-003 excluded; A-059 and A-060 need historical shifts; not applied). Uncommitted. |

### 12.1 Mandatory Phase 1 follow-ups (from H8)

| # | Item |
|---|---|
| H8-F1 | Leave applications must respect employment dates (no leave outside an employment episode). |
| H8-F2 | Roster drafts and publication must respect employment dates. |
| H8-F3 | Authorized, audited resolution of existing attendance results outside employment dates (they currently only block closing and handoff). |

### 12.2 Technical backlog (unrelated to the gates above; not changed)

| # | Item |
|---|---|
| TB-1 | `tests/Feature/DevicePunchBatchImportTestold.php` declares the same class as `DevicePunchBatchImportTest.php`, so the two cannot load in one PHPUnit run. |
| TB-2 | `LeaveWorkspaceUiContractTest` asserts strings removed from `LeaveLayout.tsx` by the earlier UX-02B1 change (pre-existing failure). |
| TB-3 | `EmployeeAuditTest::test_employee_creation_records_the_employee_before_its_episode` uses `sole()` over the whole audit table and fails because the test database holds an earlier committed event (pre-existing failure). |
| TB-4 | `UatSeedDataTest` (2 tests) fails because `proedge_new_hrms_test` holds committed UAT-ATL data from earlier gates (280 results, an approved punch attribution, a finalized period) (pre-existing state). |

### 12.3 ATT-FIX-01C (H9) — independent attendance correction approval (2026-11-29)

- New action grant `decide_attendance_correction` (migration `2026_11_30_090000_add_decide_attendance_correction_action_grant.php`: CHECK keeps all 12 keys and appends the new one; `down()` restores the previous CHECK and refuses while the key is in use). **Applied to `proedge_new_hrms_test` only** (36 migrations; 18 existing grant rows unchanged). Not applied to development, UAT or production.
- Submission stays with the punch-recording writer; deciding requires `decide_attendance_correction` at the route and in `AttendanceCorrectionRegistry::decide()`; the requester can never decide their own correction, even holding both permissions. New grant-guarded `GET /api/attendance/corrections` and the **Correction Approvals** page (menu and landing only for holders). `review_missing_punch` unchanged.
- **Verified:** 380/380 affected regression tests (including 6 new H9 tests); frontend build. Uncommitted.

| # | Tracked item |
|---|---|
| H8-F4 | Verify partial-period missing-shift coverage: an employee with a shift for only part of an eligible period (e.g. a dated assignment ending mid-month) is not flagged as unscheduled for the uncovered days. |
| TB-5 | `UatProvisioningTest::test_policy_fields_are_set_only_on_a_uat_policy_with_audit` fails for the same reason as TB-4 (committed UAT-ATL policy in `proedge_new_hrms_test`). |
- **ATT-FIX-01C-UAT (2026-11-29):** verified backup `backups/restricted/att-fix-01c-uat_20261129_232501` (pg_dump sha256 `03da1184…cd690`, 663 entries; roles-only file without passwords). Migration applied to `proedge_new_hrms_uat` (35 → 36; all 12 keys kept; 15 grant rows unchanged). uat-approver granted `decide_attendance_correction` and `review_missing_punch` in UAT Company A (runner mirroring the audited command; 2 audit events; grants 15 → 17; no punch-writer role). Real-login HTTP checks passed. Evidence: `backups/evidence/att-fix-01c-uat_20261129/`. Awaiting PO browser UAT.

### 12.4 Product Owner decisions from UX-02A-DELTA (approved 2026-11-30)

Scope approval only: it does not authorize implementation, migration execution, privilege changes or UAT data changes; each needs its own gate.

| # | Decision |
|---|---|
| D-UX-01 | Operational persona dashboards (built from existing real data and grants). |
| D-UX-02 | Flat approved overtime in Phase 1 (PAY-M2B payroll input; submit and approve separated). |
| D-UX-03 | Functional User & Access Management. |
| D-UX-04 | Read-only company Audit Trail. |
| D-UX-05 | Basic department manager hierarchy (H4). |
| D-UX-06 | My Attendance and My Payslip in Employee Self-Service. |
| D-UX-07 | React employee and employment forms (replacing the remaining Blade forms). |
| D-UX-08 | All eligible Company A employees take part in the October 2026 UAT. |
| D-UX-09 | Two-stage UAT: stage 1 attendance through finalized handoff and payroll intake; stage 2 payroll calculation, register, approval and payslip once built. |
| D-UX-10 | Minimum Platform Administration. |
| D-UX-11 | Selective UI conversion, not wholesale rewriting. |

### 12.5 Product Owner decisions from UAT-OCT-0 (approved 2026-11-30)

Each decision still needs its own gate; only ENV-REC-01 (D-OCT-01) was authorized for execution with this record.

| # | Decision |
|---|---|
| D-OCT-01 | Restart the guarded UAT backend (ENV-REC-01). |
| D-OCT-02 | ATT-FIX-02: correction and missing-punch settings through the supported policy service and UI. |
| D-OCT-03 | Controlled synthetic electronic punch import, for UAT only. |
| D-OCT-04 | Three additional synthetic lifecycle employees (October joiner, leaver, rehire). |
| D-OCT-05 | A separate, company-configurable HW holiday-worked code. |
| D-OCT-06 | A separate salary integrity investigation (missing October salaries; rows past separation). |
| D-OCT-07 | Build the payroll intake UI before the operational handoff UAT. |
| D-OCT-08 | October configuration only after its prerequisites and a verified backup. |
| D-OCT-09 | Resolve H8-F1/F2 before full October transactions. |

### 12.6 ENV-REC-01, UX-LAYOUT-01 and ATT-FIX-02 (2026-11-30)

| Gate | Outcome | Status |
|---|---|---|
| **ENV-REC-01** — guarded UAT backend recovery | Backend restarted through the existing guarded launcher (`uat-runtime/launcher/uat_backend.php`, check then serve) on 127.0.0.1:8785; HTTP smoke checks passed. | **PO browser verification PASS 5/5.** |
| **UX-LAYOUT-01** — full-width workspace | Approved NREE HRMS design standard: the AppShell uses the full viewport width (no centred maximum width), sidebar 256px expanded / 72px collapsed, 16px menu indent, 16–24px content padding; wide tables scroll inside their own containers. | Source and build verified; **browser verification pending (PO)**. |
| **ATT-FIX-02** — correction and missing-punch settings (B2) | `correction_fields` (`''` or `status_code`, the only supported field) and `missing_punch_requests` are optional fields of the existing policy save (`manage_attendance_setup`), validated, kept when omitted and audited only when changed. The Attendance Setup policy form has an editable "Attendance Correction & Missing-Punch Settings" section; the read-only panel is removed. Settings only allow requests; submitting and deciding keep their own grants. Disabling stops new requests only; pending requests stay decidable. Company A was **not** changed. | **Verified:** 71/71 targeted tests (995 assertions); type check and build. Browser check pending. |

Source checkpoint: `backups/source/ux-layout-01_att-fix-02_20261130_140223` (8 files, SHA256SUMS).

### 12.7 Acceptance and ATT-FIX-03 (2026-11-30)

- **PO acceptance:** UX-LAYOUT-01 and ATT-FIX-02 browser verification PASS (combined checklist 10/10); no Company A policy change saved. The Crystal Blue enterprise UI redesign is deferred to its own gate.
- **ATT-FIX-03 (H8-F1 leave, H8-F2 roster)** — through the shared `EmploymentEligibility` service (new helper `outside()`); joining and last working dates inclusive; gaps, dates outside employment and employees with no employment record refused; historical eligibility judged per date.
  - Leave: submission refuses a request with any date outside employment (whole request; no shortening); the final approval re-checks after share-locking the employee and refuses without changing the request (it stays pending and can be rejected or withdrawn); no balance movement, impact or audit on refusal.
  - Roster: draft saves and dated shift assignments refuse the whole batch naming employee and date; publication re-checks each draft and skips an ineligible entry with its reason (it stays a draft); employees are share-locked before roster entries (same order as draft saving). Published entries are never changed; attendance already refuses days outside employment.
  - **Verified:** 88/88 targeted tests (1,318 assertions) on `proedge_new_hrms_test`. No frontend change. Uncommitted.
  - **Open:** intermediate leave approval levels do not re-check (only the final approval, which deducts); legacy roster import (`hrms:import-vtl-september-roster`) and the undated default shift are outside these checks; published roster entries made ineligible by a later separation stay published (attendance ignores those days).
- Source checkpoint: `backups/source/att-fix-03_20261130_172657`.

### 12.8 ATT-FIX-03-F1 — employment eligibility final refinement (PO approval 2026-11-30)

| # | Approved rule | Outcome |
|---|---|---|
| D-H8-01 | Re-check employment before **every** affirmative leave approval (intermediate and final); on failure refuse, name the dates, keep the request pending at its current level, no deduction, no impact, no automatic rejection or cancellation. | **PASS.** One check before the level branch in `LeaveRequestRegistry::decide()` after share-locking the employee; rejection and withdrawal unaffected. |
| D-H8-02 | Keep published roster history; show affected entries read-only; no new status; amendment and withdrawal deferred to Phase 2. | **PASS.** Additive read-only `outside_employment` flag on the existing monthly roster response; red "!" tag and a page warning in Monthly Roster Planning. No migration, no new endpoint. |
| D-H8-03 | Accept partial publication with explicit skipped-entry reporting (supersedes whole-publication refusal); draft saving keeps whole-batch refusal. | **PASS.** Existing behaviour verified: eligible entries publish, ineligible ones are skipped with employee code, date and reason and stay drafts (still visible and flagged); the result shows "N not published" as a warning. |
| D-H8-04 | `hrms:import-vtl-september-roster` stays restricted to its historical migration; not a general import; not used in October UAT. | **PASS (documented).** Existing safeguards: APP_ENV local/testing only; writes only to `proedge_new_hrms_test` on 127.0.0.1:5432; fixed VTL company; fixed 90-row data file; dates must be 2026-09; post-write count checks. It cannot reach UAT. Gap for future approval: it performs no employment-eligibility check (its legacy employees have no episodes). |
| D-H8-05 | Keep undated default shift assignments (standing configuration). | **PASS (no change).** Dated assignments, roster entries and attendance keep enforcing eligibility. |

- **Leave date interpretation (unchanged, reported):** the eligibility check covers **every calendar date** from start to end, including weekly offs and holidays inside the range, while the balance charges only working days. A request ending on a non-working day after the last working date is therefore refused. Kept as is; a PO decision is needed only if requests should be checked on chargeable days alone.
- **Verified:** 35/35 targeted tests (556 assertions) on `proedge_new_hrms_test`; type check and build passed. Browser check pending. Uncommitted.
- Source checkpoint: `backups/source/att-fix-03-f1_20261130_175514`.
- **UAT-OCT-1 readiness:** the H8 prerequisites (D-OCT-09) are met; UAT-OCT-1 still needs its own PO authorization and a verified UAT database backup.

### 12.9 UAT-ACCESS-02 — graphical UAT Access Center (PO approval 2026-11-30)

| # | Decision | Outcome |
|---|---|---|
| D-UA-01 | Local UAT Access Utility with graphical account selection and desktop shortcut | **PASS.** `uat-runtime/launcher/uat_access.ps1` (Windows Forms, outside the repository); shortcut `C:\Users\ASUS\OneDrive\Desktop\NREE HRMS - UAT Access Center.lnk` (no execution-policy override; LocalMachine policy is Unrestricted). |
| D-UA-02 | Clipboard-based credential retrieval from the existing restricted source | **PASS.** The utility never reads a password: it validates the entry (allowlist, one entry, one password line, latest status ACTIVE, restricted ACL) and lets the existing helper `uat_clipboard.ps1` copy only that account's password, excluded from clipboard history; the clipboard is cleared after 30 s only if it still holds that copy (sequence-number and token guard). Fails closed unless the guarded backend (`php -S 127.0.0.1:8785` started by the launcher), loopback-only listeners, `/up`, the Development/UAT login marker and the launcher `diagnose` guard (UAT database and role) all pass. Login is never submitted; no session handling, impersonation or password-free sign-in. |
| D-UA-03 | Correct three stale PENDING status labels | **PASS.** uat-hr-admin, uat-approver, uat-employee now ACTIVE; byte-level in-place edit, 3 of 53 lines changed, password lines and ACL unchanged. |
| D-UA-04 | Password-free user-wise routes and testing guide | **PASS.** `uat-runtime/launcher/uat_access_guide.html` (accounts, grants and roles, routes, scenarios, read-only vs mutation, maker-checker, blockers, ATT-FIX-03-F1-SMOKE card, 7-account acceptance). |
| D-UA-05 | Missing-Punch Approvals as a separate gate | **DEFERRED** to the next implementation gate. |
| D-UA-06 | No new UAT accounts until their functions exist | **PASS** (none created; permissions unchanged). |

- **Verified (automated, synthetic clipboard values only):** environment guard passes; all 7 entries valid; non-allowlisted account and missing credential file refused; marker absent from clipboard history; auto-clear clears; newer content preserved; stale timer of an earlier copy does nothing (3 consecutive runs); no real password value present in the utility, guide or shortcut; shortcut opens the utility.
- **Pending:** PO browser sign-in through the utility for the seven accounts (normal login).

### 12.10 ALIGN-01 — architecture reconciliation and central knowledge folder (2026-11-30)

- Central knowledge folder created: `D:\Project -All\Proedge HRMS\NREE-HRMS-Project-Knowledge` (00–11 Markdown files; index, prototype reference, roles and permissions, business rules, decision register, status, UAT register, roadmap, environment, handover, maintenance protocol). It summarizes and points to authoritative records; nothing was moved or overwritten. Secret and personal-data scan clean.
- Recovered: prototype v0.9.57 roles are illustrative (superadmin, company, hr, manager, employee; no delegated platform Admin, Management or Accounts role). Recorded owner direction (authorization decision delta) rejects an unrestricted all-company administrator and did not adopt the Platform Super Admin surface; SEC-CORE-003/004 remain unsigned.
- Proposed (not approved): persona templates over existing grants, centralized Roles & Permissions architecture, in-page UAT Quick Login under D-UA-07, minimum sample accounts, revised roadmap. Open decisions ALIGN-D01…D08 (knowledge folder `05_Decision_Register.md`). D-UA-07 and SEC-PROD-01 were stated in the ALIGN-01 gate and are recorded there as "Stated".

### 12.11 ALIGN-02 — product architecture and access governance decisions (2026-11-30)

- PO decisions ALIGN-D01…D22, D-UA-07 and SEC-PROD-01 are recorded in the single decision register `NREE-HRMS-Project-Knowledge/05_Decision_Register.md` (approved / proposed / pending). Key points: genuine Super Admin and delegated platform Admin without operational bypass (supersedes the October 2026 delta clause "the Platform Super Admin surface is not adopted"; direction point 2 retained with that interpretation); Phase 1 UAT personas Super Admin, Admin, HR Manager and Employee; company-configurable roles, permissions, scope and hierarchy; separate Administration and ESS portals on one backend; integrated quick-login panels; ESS-only future mobile apps.
- Knowledge folder now 15 files (added 12 sharing inventory, 13 portals and authentication, 14 proposed CLAUDE.md change). Secret scan clean. No application, database, account, permission or CLAUDE.md change.

### 12.12 ALIGN-02-CLOSE and KNOWLEDGE-01 preparation (2026-11-30)

- ALIGN-02 closed: all decisions approved with locked numbering ALIGN-D01…D22 (register `NREE-HRMS-Project-Knowledge/05_Decision_Register.md`), the approved Super Admin vs Admin matrix, D07 (every calendar date), D12 (platform users without a company; single membership auto-selected), D15 (Company Code + Employee ID + Password and email for ESS; no-email proposal pending), D20 Flutter, D21 mobile-ready backend, and constraint AUTH-SAFE-01 (initial PermissionResolver preserves behaviour exactly; role integration and grant migration are separate gates).
- `CLAUDE.md` updated (documentation only): start-here section now points to the central knowledge folder; historical markers added; safety rules unchanged.
- Knowledge repository prepared (not created): 15 topic files, 4 reviewed and redacted extracts, Markdown-only `.gitignore`; sensitive-content review clean. Git operations await PO authorization.

### 12.13 Milestones 1–2: Common Local Access, Login and Company Selection (2026-12-04, PO accepted)

- M1: https://next-hrms.dev/ (local Apache reverse proxy, `Require local` + exact Host) → rebranded `LandingPage.tsx`/`PublicFrame.tsx` → real Crystal Blue `/login`; quick-login origin allowlist from runtime env (`config/uat.php` `local_origins`, `UatQuickLogin::allowedOrigins`), loopback-only proxy trust (`bootstrap/app.php`). New `tests/Unit/UatQuickLoginOriginTest.php`.
- M2: every company-scoped user (incl. single membership and quick login) selects an authorized company (`CompanyMembership::authorizedFor`, `RequireCompanyContext`, `LoginController`, `CompanyContextController`, `UatQuickLoginController`); compact searchable dropdown (`resources/views/auth/company.blade.php`); Switch Company (`ActiveCompanyIndicator.tsx`); `SessionAccessGuard.tsx` redirects signed-out/no-company `/session/*` routes; Demo HR Administrator persona (`UatQuickLogin`, exact four-company eligibility, fail closed), authorized for four companies by a PO-run audited script (6 audit rows). New `tests/Feature/CompanySelectionTest.php`; four existing tests updated for `/company`.
- Tests (PostgreSQL `proedge_new_hrms_test`): 54/54 targeted (380 assertions), 157 regression tests in 12 suites, CompanySelectionTest 5/5 final. Browser-verified by PO on the domain. Pre-existing failures unchanged: InitialDepartmentApprovalTest (12 setUp errors), one LeavePositionRecordingTest (test-DB data).
- Not committed. Backups with SHA-256 manifests under `ui-backups/` (M1-COMMON-ACCESS-20261204-143658, M2-COMPANY-SELECTION-20261204-152452, M2-LOGIN-REFINEMENT-20261204-160125). Pending: verify pinned build `dist-m2-login-refinement-20261204-160348` after the next frontend restart. Next: Milestone 3 Platform Administration planning (no implementation yet).

### 12.14 M3-A Platform Authorization Foundation and UI-LOGO-01/01B (2026-12-04, PO accepted)

- M3-A: migrations `2026_12_04_100000_create_platform_authorization_foundation` (platform_administrators, platform_permission_grants, platform_audit_events; DB triggers for tier limits, immutable tier, last active Super Admin, append-only audit) and `2026_12_04_100100_add_suspended_company_status`; `app/Platform/{PlatformPermission,PlatformAuthority,PlatformAuthorizationException}.php`, `RequirePlatformPermission` middleware, three Platform models, `Company` status constants, `hrms:platform-bootstrap-super-admin`. Decisions D1–D4 (knowledge repo 05 D-PLAT-01…05). `tests/Feature/PlatformAuthorizationTest.php` 10/10 (130 assertions); regression 218/218 (2,416).
- UAT: deployed to `proedge_new_hrms_uat` by a PO-run guarded owner script (verified backup `uat-backups/M3A-before-platform-foundation-20261204-172421.dump`, 62/62; migration batch 9; 3 synthetic platform accounts without memberships; app role SELECT on platform tables + INSERT on platform audit only). Post-deployment verification PASS. Local `proedge_new_hrms` still has these migrations pending.
- UI-LOGO-01/01B: compact top-connected NREE logo holder (CSS only, `frontend/src/components/AppShell.crystal.css`), pinned build `dist-ui-logo-01b-20261204-175531`; PO visually accepted; Crystal Blue UI frozen.
- Not committed. Next: M3-B Platform Login and Workspace.

### 12.15 M3-B Platform Login and Workspace, LOGIN-UX-01, UI-CONTEXT-01 (2026-12-04, PO accepted)

- M3-B: `LoginController` (active platform administrators → `/platform`, platform deep links kept), `CompanyContextController::show` (membership-less platform user → `/platform`), `UatQuickLogin` (exact fail-closed Super Admin / Platform Admin personas), `UatQuickLoginController` (platform personas audited in `platform_audit_events`, `platform_uat_quick_login`), new read-only `PlatformWorkspaceController` (`/api/platform/me`, `/dashboard`, `/companies`; per-request permission sections). Frontend `PlatformShell.tsx`, `PlatformDashboardPage.tsx`, `PlatformCompaniesPage.tsx`, `lib/platformApi.ts`, routes in `App.tsx`. No migrations, no privilege change. `tests/Feature/PlatformWorkspaceTest.php` 10/10 (156); one M3-A assertion updated (`/company` now redirects a membership-less platform user to `/platform`).
- LOGIN-UX-01: two-step demo tiles in `resources/views/auth/login.blade.php` (select → Log in / Enter → existing guarded quick login; manual edit → normal sign-in; no password sent to the page). Login suites 56/56.
- UI-CONTEXT-01: dashboard info banner replaced by an info-icon popover beside the header role indicator (hover, focus, click; Escape/blur close). UI standard D-UI-02 recorded.
- UAT: HTTP- and browser-verified on 127.0.0.1:8784; pinned build `dist-ui-context-01b-20261204-194215`. Not committed. Open regression issues: InitialDepartmentApprovalTest, one LeavePositionRecordingTest, UatProvisioningTest policy-fields test. Next: M3-C plan awaiting approval.

### 12.16 M3-C Platform Management (2026-12-04, PO accepted)

- Decisions D1–D3 (D-PLAT-08..10) plus mandatory reasons/redaction (D-PLAT-11) and column-level privileges (D-PLAT-12). Migration `2026_12_05_100000_add_pending_company_status` (Pending added to `companies_status_chk`). `PlatformAuthority` (onboardCompany, Pending/Suspended→Active, authorizeMembership, revokeMembership), new `PlatformManagementController` (`/api/platform/*` management endpoints; DB refusals → generic 503 without SQL; allow-list audit redaction), `RequirePlatformPermission` any-of keys, routes. Frontend: `PlatformReasonModal`, Companies (Onboard/Activate/Suspend/Company access), `PlatformCompanyAccessPage`, `PlatformAdministratorsPage`, `PlatformAuditPage`.
- Tests: `PlatformManagementTest` 6/6 (102); platform/auth regression 114/114; deployment package dry run 27/27 (rolled back).
- UAT: PO owner deployment with verified backup `uat-backups/M3C-before-apply-20261204-201354.dump`; migration batch 10; 30/30 privilege checks; data counts unchanged. HTTP via https://next-hrms.dev 61/61 PASS; browser-verified on 127.0.0.1:8784 (the browser pane blocks next-hrms.dev subresources). Pinned build `dist-m3c-platform-management-20261204-200258`. Package and rollback: `ui-backups/M3C-PLATFORM-DEPLOY-20261204-200102`.
- Remaining synthetic records: companies SYN-M3C-1, SYN-M3C-2 (Active, no active membership), inactive memberships and audit rows. Limitation: positive administrator appointment test-verified only. Not committed. Next: PO acceptance; M3-D after acceptance.

### 12.17 M3-D Platform final acceptance checks and M4 plan (2026-12-04, PO accepted)

- SYN-M3C-1/2 suspended through the audited platform workflow (records and audit retained). Role and access matrix PASS (3 platform tiers, 4 company users) via https://next-hrms.dev. Frontend pin `dist-m3c-platform-management-20261204-200258` verified by an equivalent launch; scheduled-task restart not possible without elevation. No code, migration or privilege change.
- Outstanding limitations and the M4 plan (M4-0 baseline, M4-A attendance UAT readiness, M4-B shift & roster, M4-C monthly closing, M4-D live integration design gate) are in the knowledge repository (06, 08). Not committed.

### 12.18 M4-0 Baseline and ATT-SYNC-01 Stage 1 plan (2026-12-04)

- Regression fixes in tests only: `InitialDepartmentApprovalTest` (apply migration 2026_11_15_100000 only while pending; one expectation aligned to D-LOCAL-03), `LeavePositionRecordingTest` (no global-count assumption), `UatProvisioningTest` (persistent UAT-ATL policy fixture handled inside the rollback transaction; audit assertions scoped). 24/24, 293 assertions. No application code, business rule or data change.
- UAT attendance baseline (read-only): Company A policy/4 shifts/60 employees, no cards or punches; Pro-edge and VTL pilot companies empty except writer grants. Existing device-log preview/import/ingestion reused for ATT-SYNC-01; Decision A proposal (Asia/Dhaka wall time) from legacy VLOG evidence. Prerequisites and sequence S1–S7: knowledge repository 05/06/08. Not committed.

### 12.19 UI-CONTEXT-02 compact information standard and ATT-SYNC-01 continuation (2026-12-04)

- UI-CONTEXT-02 (D-UI-03): shared `CompactInfo` component; `info` prop on PageHeader/AppShell/session layouts; 10 routine banners converted to info icons on 8 pages, 60 Alerts retained (errors, warnings, feedback, blocking/access states). tsc 0, one build, UAT frontend `dist-ui-context-02-20261204-220129`, browser-verified (hover, click-to-pin, Escape).
- ATT-SYNC-01: `App\Punch\SourceWallTime` and `attendance.device_log.source_timezone` (unset = disabled) wired into `DevicePunchBatchImport`; SourceWallTimeTest + DevicePunchBatchImportTest 10/10. Local legacy evidence supports Asia/Dhaka wall time; end-to-end physical punch proof, VTL card 107598 owner and the read-only MySQL account remain open (knowledge repository 06/08/10). Not committed.

### 12.20 ATT-SYNC-01 legacy access package (2026-12-04)

- UI-CONTEXT-02 accepted; CompactInfo is the standard; UI redesign frozen.
- Prepared (not run): read-only VTL card 107598 lookup, `nree_vlog_ro@127.0.0.1` SELECT-only account on `all_att_log` via SSH tunnel, timestamp verification, evidence-based pilot setup (`uat-migration/ATT-SYNC-01-LEGACY-20261205`). `config/database.php`: inert `legacy_device_log` connection. Launcher change prepared only. Not committed.

### 12.21 ATT-SYNC-01 preview isolation and freshness (2026-12-04)

- Device-log preview reads only the active company's registered cards (area never decides ownership; other companies' rows never read); freshness block (latest relayed punch, lag, delayed/recent, "not real-time") shown in the attendance dashboard preview. Tests 18/18. Frontend `dist-att-sync-preview-20261204-234007`. UAT launcher wired to the restricted `legacy_vlog_ro.credential`; tunnel script added. Account creation pending PO CREATE; VTL(20) pilot list pending approval. Not committed.

### 12.22 ATT-SYNC-01 pilot setup and live previews (2026-12-05)
Verified UAT backup taken; backend restarted with the legacy read-only connection. D-SYNC-08: read-only SELECT on `employment_assignments` for the UAT app role. Pilot setup applied and DB-verified (VTL 9 employees/cards, 4 shifts; Pro-edge 1 employee/card, 1 shift, timezone-only policy). GAP-P1-PW-01: three VTL windows capped at 720 min (temporary). Browser-verified read-only previews for 2026-12-03: Pro-edge 5 rows, VTL 18 rows, all importable, 0 unmapped/ambiguous, isolation held, source shown as delayed. Weekly-off, conversion, imports and processing remain disabled. No application code, migration or Git change.

### 12.23 Phase 1 A/B/C implementation (2026-12-05)
A (margins 0–1439, total < 24 h kept), B (employee weekly-off assignments, roster override keeps entitlement) and C (PUNCH-CONF-002 revised; calculation-only near-duplicate suppression, default off) implemented with three migrations applied to proedge_new_hrms_test only. Targeted tests: A 52/52, B 8/8 + 31/31, C 5/5 + 57/57. UAT package `uat-migration/P1-ABC-20261205` prepared (dry run 13/13), not run. Not browser-verified. See knowledge repository 06/10.

### 12.24 P1-ABC UAT deployment (2026-12-05)
Policy-screen duplicate window field (default 0) and holiday-under-roster classification fix (68/68 targeted tests) added before deployment. PO applied the package (verified backup, migration batch 11); read-only check 19/19; A/B/C browser-verified on UAT loopback; VTL original windows and Friday/Sunday/Tuesday weekly offs configured through audited services. Open: D-P1-B2, UI-GAP-WO-01, INFRA-GAP-01. See knowledge repository 05/06/10.

### 12.25 P1 closure gate (2026-12-05)
Weekly off exposed under Attendance Setup (UI-GAP-WO-01, browser-verified as Demo HR in VTL, no grant change). `vite.uat.config.ts` now refuses builds (BUILD-CONFIG-01). VTL status-code mapping proposed from legacy evidence, awaiting approval. D-P1-B2 interim rule kept. See knowledge repository 05/06.

### 12.26 VTL status codes (2026-12-05)
PO-approved D-VTL-CODES applied to the UAT VTL policy through the audited policy screen (P / A / H / HP / H / HP); only the six codes changed (audit verified); Pro-edge unchanged. Shared display codes keep weekly-off and holiday day kinds distinct (`SharedNonWorkingStatusCodesTest` PASS). Legacy W/NB/HP-rule recorded, not reproduced; 14 legacy 2026 holidays awaiting approval. See knowledge repository 05/06.

### 12.27 VTL 2026 holidays and registered gaps (2026-12-05)
14 legacy VTL 2026 holidays applied company-wide to the UAT VTL calendar through the audited calendar registry (pilot only); browser-verified; weekly-off configuration and Pro-edge unchanged. GAP-P1-NW-01 (non-working-day qualification, proposal before processing) and GAP-P1-HOL-01 (holiday applicability scope) registered, not implemented. See knowledge repository 05/08/10.

### 12.28 ATT-SYNC-02 dashboard synchronization (2026-12-05)
Minimum implementation in development: sync history in audit storage (no migration), retry-safe suggested range (failed/held rows and newly registered cards' history), biometric vs GEO freshness with a separate connectivity failure, two-step dashboard panel (upstream VLOG refresh vs NREE import) with Sync now gated by the D-SYNC-03 time basis. Tests 5/5 new + 26/26 existing. Not browser-verified; UAT frontend not rebuilt. See knowledge repository 05/06.

### 12.29 ATT-SYNC-02 UAT frontend deployment (2026-12-05)
Old Device log source panel merged into the Synchronization panel; build `dist-att-sync-02-20261205-164922` deployed to the pinned UAT folder with rollback copy `dist-p1abc-20261205-013151-rollback-attsync02`. Browser-verified on UAT (freshness split, preview only, Sync now disabled pending D-SYNC-03, automatic sync off, company isolation). No import, migration or permission change; UAT punches 0. See knowledge repository 06/07.

### 12.30 ATT-SYNC-02 preview button fix (2026-12-05)
Preview source records is repeatable, disabled only while a request runs and restored after success or failure; `all_att_log` company-column text corrected. UI-only (`DeviceSyncPanel.tsx`); build `dist-att-sync-02b-20261205-170655` deployed with rollback `dist-p1abc-20261205-013151-rollback-attsync02b`; browser-verified. Shell focus re-verification click swallow is pre-existing and unchanged. See knowledge repository 06/07.

### 12.31 Second Pro-edge pilot and GEO timestamp verification (2026-12-05)
Audited UAT registration of the second Pro-edge pilot employee (episode from legacy joining date 2023-10-01) and the pilot card (from 2026-11-01); the first pilot retained. Preview 2026-12-05 shows the GEO check-in 15:42:54 against that employee unchanged. GEO timestamp basis recorded as verified (D-SYNC-03-GEO); biometric D-SYNC-03 still pending. No import, processing, migration or permission change. See knowledge repository 05/06/07.

### 12.32 ATT-SYNC-03 source-specific import authorization (2026-12-05)
Implemented in development/test: GEO/biometric/unknown classification, per-kind time bases, GEO company-alias check, blocked rows kept for retry, kind and basis bound to the fingerprint, optional row narrowing, Sync now behind a separate manual-sync switch. Tests 44/45 (one pre-existing unrelated failure). No migration. UAT configuration stage prepared, not run (fresh backup required). Legacy tunnel found down. See knowledge repository 05/06.

### 12.33 End-of-day checkpoint (2026-12-05/06)
- ATT-SYNC-01: legacy read-only source (tunnel-only account), pilot setup (9 VTL + 1 Pro-edge) applied in UAT earlier; imports disabled.
- ATT-SYNC-02 / 02B: dashboard Synchronization panel (biometric vs GEO freshness, history in audit storage, retry-safe range, preview, Sync now gated) deployed to the UAT frontend and browser-verified; 02B fixed repeated previews (UI only).
- GEO verification: a pilot GEO check-in reached all_att_log with its wall time unchanged and was previewed against the second Pro-edge pilot employee, registered in UAT through the audited registries.
- ATT-SYNC-03 (source-specific import authorization): **development work pending UAT acceptance**. Targeted tests 44/45; one unresolved failure in PunchIdentityRegistrationTest (pre-existing expectation of an "unmapped" row before any card is registered). Backend is live on UAT through the working tree with every source blocked (no basis, manual sync off); UAT frontend build and the schedule configuration stage (shift + Friday weekly off, fresh-backup gated) are pending.
- Open: legacy SSH tunnel down (UAT source reads 503); biometric D-SYNC-03 pending a physical device punch; GAP-P1-NW-01 pending; shell focus re-verification click swallow recorded.
- Next steps: see knowledge repository 10_Latest_Handover.md (2026-12-06).
