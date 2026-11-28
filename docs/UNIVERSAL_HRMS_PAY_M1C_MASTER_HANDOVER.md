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
