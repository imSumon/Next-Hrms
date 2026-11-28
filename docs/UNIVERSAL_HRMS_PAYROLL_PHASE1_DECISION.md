# Universal HRMS — Payroll Phase 1 Decision (PAY-M0)

**Status (updated 2026-11-19, Gate PAY-M0D; earlier statuses are recorded in sections 8, 12 and 13):**

| Item | Status |
|---|---|
| Limited Phase 1 basic payroll scope, PAY-M1 to PAY-M6 (PAY-Q1) | **APPROVED by the Product Owner, 2026-11-18** |
| Payroll policy: PAY-Q2 to PAY-Q10, plus PAY-Q3a, Q3b, Q3c | **APPROVED by the Product Owner, 2026-11-19**, as listed in section 14 (replaces the section 3 defaults where they differ, in particular PAY-Q3) |
| PAY-M1 technical design: DQ-1 to DQ-5, including **DQ-2 as amended** | **APPROVED by the Product Owner, 2026-11-19** (section 14); design baseline in section 15 |
| PAY-M1a implementation (source code) | **ON HOLD — NOT AUTHORIZED** |
| PAY-M1a-T (migrating the test database and running the tests) | **Separate future gate — NOT AUTHORIZED** |
| Any other payroll implementation (PAY-M1b onward) | **NOT AUTHORIZED** |

Prepared: 2026-11-18. Planning and design only. This document authorizes no migration, schema change, payroll code, database write, Git operation or deployment.

Related documents (unchanged):
- `docs/Next_HRMS_Payroll_Alignment_2026-11-13.md`: the PAY-D01 to D15 baseline and PAY-TAX-01.
- `docs/UNIVERSAL_HRMS_ATT_CALC_UAT_6B4_ATTENDANCE_TO_PAYROLL_CHECKPOINT.md`: the attendance-to-payroll UAT evidence through Gate 6B-4M.

## 1. Why this decision is needed

The 13 November 2026 alignment document says payroll implementation is **not authorized**. It keeps PAY-D01 to D15 as a future backlog and says:
- "do not silently expand the present Phase 1 sprint";
- Phase 1 versus Phase 2 must be reconfirmed before payroll is scheduled.

Since then, the Phase 1 attendance chain has been shown end to end on synthetic UAT-ATL data:
- punch attribution;
- independent missing-punch recovery;
- period finalization;
- an exported handoff of 280 lines;
- payroll intake of 100 copied values with 0 mismatches.

Payroll can currently only *receive* attendance counts. It can't turn them into pay.

**Proposed decision:** a deliberate, limited change of scope. Bring a **basic payroll engine** into Phase 1 as six gated milestones (PAY-M1 to PAY-M6), and keep everything else in the PAY-D backlog deferred. This decision is the explicit reconfirmation the 13 November document requires. **Until the Product Owner approves it, that document's restriction still applies.**

What does not change:
- Attendance, Shift & Roster and Monthly Attendance Closing remain the Phase 1 priority. Payroll work must not displace open attendance defects.
- PAY-D01 to D15 stay the requirements baseline. Phase 1 builds only the subset below, designed so the rest can be added without rewriting it.
- PAY-TAX-01 (tax withholding) stays a compliance-review item and is **out of scope**.

## 2. Proposed scope

| In Phase 1 (basic engine) | Deferred (needs separate approval) |
|---|---|
| PAY-M1: pay components and effective-dated salary assignments | Statutory calculations: income tax (PAY-TAX-01), provident fund, gratuity, workers' participation fund |
| PAY-M2: payable-day policy and calculation rules | Overtime beyond a flat input; night or holiday premiums |
| PAY-M3: versioned payroll calculation | Loans, advances and recovery schedules (PAY-D09) |
| PAY-M4: draft salary register | Arrears and backdated revisions (PAY-D14) |
| PAY-M5: independent approval, finalization and locking | Bonuses and festival allowances |
| PAY-M6: employee payslip (view) | Bank or mobile-wallet payment files; payment ledgers (PAY-D03, D05, D07) |
| | Payroll reopening after payment and supplementary runs (PAY-D04) |
| | Final settlement (PAY-D08); multiple payroll groups (PAY-D12) |
| | Formula engine for components (PAY-D13 beyond fixed and prorated) |

## 3. Policy that companies configure (nothing hard-coded)

Phase 1 adds one **company payroll policy** with effective dates, holding the choices below. Nothing below is fixed for UAT-ATL or for garments companies. Defaults are *proposed* and need Product Owner confirmation.

| Policy | Proposed default | Configurable options in Phase 1 |
|---|---|---|
| Currency | **BDT** (ISO 4217, 2 decimal places) | one currency per company in Phase 1 |
| Pay frequency | **Monthly salary** | monthly only in Phase 1 (amounts are per month) |
| Money storage | `numeric(14,2)`, never floating point | fixed |
| Line rounding | **Half-up to 2 decimals**, per component line | half-up, half-even (decimals 0 or 2) |
| Net-pay rounding | **None** (2 decimals) | none, or round to a whole taka |
| Proration basis (partial period or month) | **Calendar days in the payroll month** | calendar days in the month; fixed 30-day month; working days handed over |
| Payable day classes | present = paid; non-working (holiday, weekly off) = paid; leave = paid; incomplete or absent (A) = **unpaid** | each class can be set paid or unpaid |
| Late time | **No deduction** (reported only) | no deduction; or deduct after a monthly threshold (a deferred option, off by default) |
| Joining or leaving mid-period | Prorated from `employment_episodes` dates | same proration basis |
| Missing salary assignment | Employee **listed as an exception**; the rest of the run continues (PAY-D15) | fixed in Phase 1 |

**Worked example (illustration only, not UAT data):**
- Monthly gross BDT 15,000. October 2026 has 31 calendar days.
- An employee has 12 present days, 2 paid non-working days and 0 A days in a 14-day period.
- Payable days = 14.
- Prorated gross = 15,000 × 14 ÷ 31 = 6,774.193… → **BDT 6,774.19** (half-up).

## 4. Open decisions and their effect on UAT

| ID | Decision | Why it matters for UAT |
|---|---|---|
| PAY-Q1 | Confirm payroll moves into Phase 1 (this document) | No payroll implementation gate can start without it |
| PAY-Q2 | Proration basis default: calendar days, fixed 30, or working days | Changes every prorated amount; for the 14-day UAT-ATL period, payable ÷ 31 versus ÷ 30 differ by about 3.3 % |
| PAY-Q3 | Are A or incomplete days unpaid by default? | ATL-1006 and ATL-1020 (one A day each) are the test cases |
| PAY-Q4 | Does late time ever reduce pay in Phase 1? | ATL-1005 has 1,200 late seconds; the proposal is no deduction |
| PAY-Q5 | Rounding of net pay: none, or whole taka | Changes register totals by up to BDT 0.99 per employee |
| PAY-Q6 | Is a 14-day synthetic period acceptable for payroll UAT, or should a full-month period be prepared? | A 14-day period only exercises proration; a full month exercises the normal path. A full-month UAT period needs new attendance data and closing gates |
| PAY-Q7 | Which components exist at start, for example Basic, House Rent, Medical, Conveyance (earnings) and Absence deduction (calculated) | Decides the UAT salary set-up for the 20 employees |
| PAY-Q8 | Who may set salaries, calculate, and approve? | Needs new UAT accounts or grants, and separation of duties (calculator ≠ approver) |
| PAY-Q9 | What may employees see on their own payslip? | Privacy scope for PAY-M6 |
| PAY-Q10 | Salary data is personal and sensitive. Use synthetic amounts only in test and UAT databases? | The proposal is synthetic amounts only; no real salaries outside approved environments |

## 5. PAY-M1 design (schema and tests only, not implemented)

### 5.1 Goal
Let a company define pay components, and give each employee a salary assignment with effective dates and an amount per component. The design has to allow history: a used assignment is never edited; a change creates a new version.

### 5.2 Tables (PostgreSQL, following existing conventions)
- **IDs:** text ULIDs with the `^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$` check.
- **Company-scoped foreign keys:** `(company_id, x) REFERENCES t (company_id, id)`.
- **Timestamps:** `timestamptz`.
- **Migration:** `DB::unprepared` with `SET LOCAL lock_timeout '5s'` and `statement_timeout '60s'`; `down()` throws.

**`pay_components`**
- Columns:
  - `id`, `company_id`, `code` (unique per company, e.g. `BASIC`);
  - `name`;
  - `kind` (`earning` | `deduction`);
  - `calculation` (`fixed_monthly` | `prorated_by_payable_days`);
  - `display_order`;
  - `active`;
  - `created_at`, `updated_at`.
- Checks: code and name not blank; kind and calculation from the lists above.
- Unique `(company_id, code)` and `(company_id, id)`.
- The `code`, `kind` and `calculation` of a component can't change once any salary line uses it (enforced by a trigger). It can be deactivated instead.

**`employee_salary_assignments`**
- Columns:
  - `id`, `company_id`, `employee_id`;
  - `effective_from`, `effective_to` (null = open-ended);
  - `version` (1, 2, …, per employee);
  - `previous_assignment_id`;
  - `reason`;
  - `created_by_user_id`;
  - `created_at`, `updated_at`.
- Checks: `effective_to >= effective_from`; reason not blank.
- Foreign keys: company-scoped to `employees`; `previous_assignment_id` company-scoped to this table.
- **No overlaps:** `EXCLUDE USING gist (company_id WITH =, employee_id WITH =, daterange(effective_from, effective_to, '[]') WITH &&)`. `btree_gist` is already installed in `proedge_new_hrms_test`; the development and UAT databases must be checked before their migration gate.
- **Changes:** a trigger allows only one update, setting `effective_to` on an open-ended assignment when a new version takes over. It refuses deletes. Payroll results will later reference assignments, so they must stay as they were.

**`employee_salary_assignment_lines`**
- Columns: `id`, `company_id`, `salary_assignment_id`, `pay_component_id`, `monthly_amount numeric(14,2)`, `created_at`.
- Checks: `monthly_amount >= 0`.
- Unique `(salary_assignment_id, pay_component_id)`; company-scoped foreign keys.
- A trigger refuses updates and deletes, so lines are written once when the assignment is created.

**Grant and audit**
- New action `manage_salary_structure`, added to `AttendancePayrollActionGrant::ACTIONS` and the database check constraint in the same migration, keeping every existing key. Never assigned automatically.
- New audit events: `pay_component_created`, `pay_component_deactivated`, `salary_assignment_created`, `salary_assignment_superseded`.
  - These record amounts in the new value.
  - **Who may read salary audit records is an open question for PAY-Q9 / PAY-D10.**

### 5.3 API (PAY-M1, behind `manage_salary_structure` and company context)
- `GET /api/payroll/components`, `POST /api/payroll/components`, `POST /api/payroll/components/{id}/deactivate`.
- `GET /api/payroll/salary-assignments?employee_id=`.
- `POST /api/payroll/salary-assignments`: creates a new version with its lines in one transaction and closes the previous open version the day before.
- **Refusals:**
  - a company ID or assignment state supplied in the request;
  - an employee or component from another company;
  - an inactive component;
  - overlapping dates;
  - a backdated version that would start before an existing version (arrears are deferred).

### 5.4 Targeted tests (PAY-M1)
- **Where they run:** `tests/Feature/PayrollSalaryStructureTest.php`, extending `EmployeeDatabaseTestCase`, which pins PostgreSQL `proedge_new_hrms_test` with `DatabaseTransactions`, so nothing persists. Synthetic companies only.
- **Cases:**
  1. A component is created and its code is unique per company. Kind, calculation and blank values are validated.
  2. A component in use can't change its kind, code or calculation; deactivating it is audited.
  3. An assignment with lines is created; amounts are stored exactly, for example 12,345.67.
  4. A new version closes the previous one on the previous day; the history chain and audit are correct.
  5. The database refuses overlapping assignments (exclusion constraint), even when written directly.
  6. The database refuses updating a line or deleting an assignment (trigger).
  7. Isolation between companies: another company's employee or component is refused, and no data from another company is visible.
  8. Without `manage_salary_structure`: 403. A grant from another company doesn't count.
  9. The grant check constraint keeps every existing key plus the new one; no existing grant rows change.
  10. Backdated versions are refused (arrears deferred).
- **Not run:** no full test suite and no browser automation.

### 5.5 UAT scenario (PAY-M1)
- Planned for UAT-ATL with **synthetic** amounts, after separate approval:
  - define the 4–5 agreed components;
  - give salary assignments to a small sample, for example the 5 employees involved in the attendance UAT;
  - create one new version, confirm the previous one closes, and confirm direct database edits are refused.
- **Before any write:**
  - a backup;
  - a check that the attendance fingerprint `555e9e814fb733bbd72fffe0fbc738df` and the payroll run `01M7QVXB31D52E26X7RRQBJXR4` are unchanged.

## 6. Later milestones (outline only; each needs its own design and approval)

| Milestone | Outline |
|---|---|
| PAY-M2 | Company payroll policy table with effective dates (section 3), plus a pure payable-day and proration calculator with unit tests on the handed-over attendance counts |
| PAY-M3 | Calculation creates numbered per-employee results and lines, recording the assignment version, policy version and input values used. It fills `calculated_by_user_id` and `calculated_at` and moves the run from `in_progress` to `draft`. Exceptions are listed without blocking other employees. New grant `calculate_payroll` |
| PAY-M4 | Read-only draft salary register (API and React page) with totals that add up against the results |
| PAY-M5 | New grant `approve_payroll_run`; approver ≠ calculator; `draft` → `finalized`; database triggers lock the results. The existing refusal to reopen attendance under a finalized run then takes effect |
| PAY-M6 | Payslip for one employee from finalized results; the employee sees only their own (scope per PAY-Q9); PDF later |

Every milestone follows the same rules:
- company isolation through company-scoped foreign keys;
- a specific grant per action, never a role name;
- an audit event for every write;
- money as exact decimals;
- results that can't be changed once finalized;
- targeted tests run once;
- a backup before any persistent UAT write.

## 7. Approval

| Item | Decision |
|---|---|
| PAY-Q1: limited Phase 1 payroll scope (section 2) | ☑ **Approved, 2026-11-18** (recorded in section 8) |
| Policy defaults (section 3) | ☑ **Approved 2026-11-19 as listed in section 14** (replaces section 3 where they differ) |
| PAY-Q2 to PAY-Q10 (with Q3a, Q3b, Q3c) | ☑ **Approved 2026-11-19** (section 14) |
| PAY-M1 design (DQ-1 to DQ-5, DQ-2 as amended) | ☑ **Approved 2026-11-19** (section 14); implementation **ON HOLD — NOT AUTHORIZED** |

The 13 November 2026 restriction stays in force except for the limited exception recorded in section 8. No payroll implementation, including PAY-M1, may begin until the Product Owner separately authorizes an implementation gate.

## 8. Governance record (Gate PAY-M0A, 2026-11-18)

**Product Owner decision received 2026-11-18:**
- the Phase 1 basic payroll scope, PAY-M1 to PAY-M6, is **approved**;
- the policy defaults are **under review**;
- the PAY-M1 technical design is **under review**;
- PAY-M1 implementation is **not authorized**.

**The original restriction, kept as written.** `docs/Next_HRMS_Payroll_Alignment_2026-11-13.md` says payroll implementation is "**NOT authorized**". It says PAY-D01 to D15 are a "future implementation backlog/requirements baseline, not a declaration that these modules are built or tested". It instructs: "do not silently expand the present Phase 1 sprint". That document is **not changed** by this decision; its SHA-256 at this gate was `b365869f…6be1d30`.

**The limited exception approved.** The Product Owner has explicitly approved bringing the basic engine (PAY-M1 to PAY-M6, section 2) into Phase 1. This is the reconfirmation the 13 November document requires before payroll is scheduled. The exception is limited:
- Only the in-scope column of section 2. Everything in the deferred column, including PAY-TAX-01, stays under the 13 November restriction.
- Scope approval is **not** implementation approval. Each milestone needs its own design approval, implementation gate, migration gate and UAT gate.
- Attendance, Shift & Roster and Monthly Attendance Closing remain the Phase 1 priority.
- The PAY-D principles still apply: no silent overwrite, effective-dated versioning, protected statutory obligations, separation of duties and audit.

**Inputs reviewed for this gate (read only, unchanged):**
- the 13 November alignment document;
- the attendance-to-payroll checkpoint (`…6B4_ATTENDANCE_TO_PAYROLL_CHECKPOINT.md`, SHA-256 `da027208…5f595c`), which records the 14-day UAT-ATL payroll run `01M7QVXB31D52E26X7RRQBJXR4` holding 100 copied attendance values.

## 9. Payroll policy decision matrix (PAY-Q1 to PAY-Q10)

The questions are as written in section 4. **No default is assumed approved.** Every Product Owner status below is **Pending**, except PAY-Q1.

Legal caution for the whole matrix: wage deductions, proration for absence and minimum-wage structures in Bangladesh (including the Labour Act and minimum-wage gazettes for the garments sector) must be confirmed by qualified HR, payroll and legal advisers. These recommendations are product design, not legal advice. The engine must stay configurable so a company can follow its confirmed legal practice.

**What the configuration levels mean**
- **System:** fixed in the software for every company.
- **Company:** the per-company payroll policy, with effective dates.
- **Employee category:** a grouping of employees. **No such field exists today.** Employees have department, designation and branch through `employment_assignments`. Payroll groups (PAY-D12) are deferred.
- **Individual:** a setting on one employee's salary assignment.

### PAY-Q1. Confirm payroll moves into Phase 1
- **Status:** **APPROVED 2026-11-18** (section 8).
- **Effect:** removes the 13 November block for PAY-M1 to M6 only.
- **UAT:** none.

### PAY-Q2. Proration basis: calendar days, fixed 30, or working days
- **Proposed default:** calendar days in the payroll month.
- **Alternatives:**
  - (a) calendar days in the month, 28–31;
  - (b) fixed 30-day month;
  - (c) working (scheduled) days in the month;
  - (d) days in the handed-over period.
- **Implications:**
  - (a) is easy to explain, but the daily rate varies by month (February costs more per day than March).
  - (b) gives a constant daily rate and is common in practice. A 31-day month can produce more than the full salary if it isn't capped at the monthly amount.
  - (c) depends on the published roster and calendar, so roster corrections change pay. That's harder to audit.
  - (d) is wrong for a short period: 14 of 14 days would pay 100 % for half a month.
- **Recommendation:** support **(a) and (b)** in Phase 1, chosen per company. Make **(a)** the default until HR and legal confirm.
  - With either basis, **cap at the full monthly amount**, and **for a full month with no unpaid days pay exactly the monthly amount** (no proration).
  - Defer (c). Never use (d).
- **Full month versus partial period:** payroll periods should normally be calendar months. Proration applies only when there are unpaid days, a mid-month join or exit, or a period shorter than the month.
  - The current intake rule needs the payroll period to equal **one** attendance period. A monthly payroll therefore needs a **monthly attendance period**. Taking several attendance periods into one payroll month is not supported and is deferred.
- **By employee group:** garments workers and office staff are both monthly-salaried in Phase 1; the basis can't vary by group until payroll groups exist. Daily-rated or piece-rate workers are out of Phase 1 scope.
- **Configuration:** company.
- **UAT:**
  - one employee, BDT 15,000/month, 2 unpaid days in a 31-day month: basis (a) gives 15,000 × 29 ÷ 31 = 14,032.26; basis (b) gives 15,000 × 28 ÷ 30 = 14,000.00;
  - no unpaid days gives exactly 15,000.00 under both bases.
- **PO status:** Pending.

### PAY-Q3. Are A or incomplete days unpaid by default?
- **Proposed default:** A or incomplete = unpaid; weekly offs and holidays = paid; approved leave = paid.
- **Alternatives:**
  - (a) unpaid;
  - (b) paid until HR decides;
  - (c) block the employee's payroll until HR decides.
- **Implications:**
  - (a) risks underpaying when a missing punch was a device fault. The UAT evidence shows this (ATL-1020 10-06 and ATL-1006 10-05 stayed A with no evidenced time).
  - (b) risks overpaying.
  - (c) follows PAY-D15: unaffected employees continue, while the affected employee is held.
- **Gaps:**
  - The system has **no HR acknowledgement or decision on incomplete days** (checkpoint, gap 1). Attendance closing doesn't require one.
  - **Leave types have no paid or unpaid flag** (`leave_types` has only name and status), so "approved leave = paid" can't be configured yet.
- **Recommendation:**
  - (a) unpaid as the company default, **plus** list every incomplete day in the register for review.
  - Add a paid-or-unpaid flag to leave types in PAY-M2.
  - The recorded HR decision on incomplete days stays an open product decision, to be resolved before PAY-M3 UAT.
  - Weekly offs and holidays are paid for monthly-salaried staff.
- **By employee group:** garments workers with device outages are the most affected; office staff rarely have missing punches.
- **Configuration:** company, one setting per day class; leave per leave type.
- **UAT:**
  - ATL-1006 and ATL-1020 each show 1 unpaid day and appear in the register exceptions;
  - a holiday-worked day (ATL-1019, HW) stays paid.
- **PO status:** Pending.

### PAY-Q4. Does late time ever reduce pay in Phase 1?
- **Proposed default:** no deduction; late time is reported only.
- **Alternatives:**
  - (a) no deduction;
  - (b) deduct after a monthly threshold, for example 3 late days equal one day;
  - (c) deduct by the minute.
- **Implications:**
  - (b) and (c) are common company rules but legally sensitive, and they need a grace and threshold policy.
  - (c) magnifies device-time errors.
- **Recommendation:** (a) for Phase 1. Copy late seconds and days into the run for reporting only. Late penalties are a separately approved Phase 2 item.
- **By employee group:** none in Phase 1.
- **Configuration:** company; Phase 1 fixed to "no deduction".
- **UAT:** ATL-1005 (1,200 late seconds) gets full pay for present days, and the register shows the late time.
- **PO status:** Pending.

### PAY-Q5. Net-pay rounding: none, or whole taka
- **Proposed default:**
  - money stored as `numeric(14,2)` BDT;
  - each line rounded half-up to 2 decimals;
  - no net rounding.
- **Alternatives:**
  - net rounded to the whole taka: half-up, always up, or always down;
  - the rounding difference shown as a separate line.
- **Implications:**
  - Whole-taka net suits cash payment. Paying by bank or mobile wallet makes 2 decimals fine.
  - Rounding up costs the employer up to BDT 0.99 per employee; rounding down underpays.
- **Recommendation:**
  - lines rounded half-up to 2 decimals (system default);
  - net rounding chosen per company, default none;
  - if whole-taka rounding is enabled, show the adjustment as a separate line so totals still add up.
- **How to calculate:**
  - inside the calculation, use `numeric` with 6 decimals, or `brick/math` / `bcmath` (both installed), **never PHP floats**;
  - round only at the line;
  - currency is a company setting, with BDT the only value in Phase 1.
- **By employee group:** cash-paid garments workers are likely whole-taka.
- **Configuration:** system for precision; company for net rounding.
- **UAT:**
  - 15,000 × 14 ÷ 31 = 6,774.193… is stored as 6,774.19;
  - with whole-taka rounding, the net is 6,774.00 and an adjustment line shows −0.19.
- **PO status:** Pending.

### PAY-Q6. Is a 14-day synthetic period acceptable for payroll UAT, or should a full-month period be prepared?
- **Proposed default:** keep October 1–14 for proration testing, and prepare a full month later.
- **Alternatives:**
  - (a) only the 14-day period;
  - (b) prepare a synthetic full-month attendance period, close it and hand it off;
  - (c) both.
- **Implications:**
  - (a) never tests the normal case where a full month pays exactly the monthly amount.
  - (b) needs a new attendance data gate plus closing and handoff gates. October 15–31 can't be combined with 1–14 under the current rules.
- **Recommendation:** (c).
  - Use run `01M7QVXB31D52E26X7RRQBJXR4` (Oct 1–14) for proration and partial periods.
  - Before PAY-M3 UAT, add a synthetic full-month period, for example 2026-12, as its own gated attendance task.
  - The existing intake run is **not** recalculated or edited for PAY-M1.
- **By employee group:** the full month should include garments workers, security and office staff.
- **Configuration:** not a setting (UAT planning).
- **UAT:**
  - PAY-M3 against both periods;
  - a full month with no unpaid days pays exactly the monthly amount.
- **PO status:** Pending.

### PAY-Q7. Which components exist at start?
- **Proposed default:** earnings Basic, House Rent, Medical and Conveyance, plus an "Absence deduction (calculated)".
- **Alternatives:**
  - (a) components defined freely by each company;
  - (b) a starter template a company can copy;
  - (c) a separate absence-deduction component instead of proration.
- **Implications:**
  - Absence handled through **both** proration and a deduction component would count twice.
  - Garments wage structures (basic plus allowances) differ from office structures, and may be prescribed by gazette.
- **Recommendation:**
  - (a) plus an optional (b) template;
  - **no separate absence-deduction component in Phase 1**, because unpaid days reduce prorated components through payable days;
  - each component carries a calculation type: `fixed_monthly` (always paid in full) or `prorated_by_payable_days`;
  - deduction components in PAY-M1 are fixed monthly amounts only, for example a canteen deduction; statutory deductions are deferred.
- **By employee group:**
  - garments: Basic, House Rent, Medical, Conveyance, Food (all prorated);
  - office: Basic and allowances, some of which may be fixed.
  - Without employee categories, the difference is expressed in each person's assignment.
- **Configuration:** company for the catalogue; individual for amounts.
- **UAT:**
  - define 5 components;
  - a component in use can't change its type;
  - deactivating one is audited.
- **PO status:** Pending.

### PAY-Q8. Who may set salaries, calculate, and approve?
- **Proposed default:** separate grants for each, with calculator ≠ approver.
- **Alternatives:**
  - (a) one payroll grant;
  - (b) three grants, separation enforced only for approval;
  - (c) three grants with full separation (setter ≠ calculator ≠ approver).
- **Implications:**
  - (a) lets one person set a salary, calculate it and approve it: a fraud risk.
  - (c) needs at least three people, which small companies may not have.
- **Recommendation:** (b), with three grants:
  - `manage_salary_structure` (PAY-M1);
  - `calculate_payroll` (PAY-M3);
  - `approve_payroll_run` (PAY-M5).
  - **Approver ≠ calculator, enforced in code and in the database.** Setter ≠ approver as a policy warning.
  - Grants are never assigned automatically; assignment uses the audited console command.
  - **Proposed UAT accounts:**
    - `uat.hr@`: salary structure;
    - `uat.payroll@`: calculate;
    - a separate approver: either an existing account such as `uat.approver@`, or a new account, which needs separate approval to create.
- **By employee group:** none.
- **Configuration:** company (grants are company-scoped).
- **UAT:**
  - setting a salary without the grant gives 403;
  - a grant from another company doesn't count;
  - the calculator can't approve.
- **PO status:** Pending.

### PAY-Q9. What may employees see on their own payslip?
- **Proposed default:** the employee's own finalized payslip only.
- **Alternatives:**
  - (a) the payslip only (components, payable and unpaid days, gross, deductions, net);
  - (b) also the attendance detail behind it;
  - (c) also their salary assignment history.
- **Implications:**
  - Showing more raises privacy and dispute questions.
  - A draft must never be visible.
  - The employee's user account must be linked (the UAT has 5 account links).
- **Recommendation:** (a), shown only after PAY-M5 finalization.
- **Who may see salary data:** salary structure, register and salary audit history are visible only to holders of the relevant payroll grant in that company. No general audit browser exists today, and none should expose salary records.
- **By employee group:** all, provided they have a linked user account.
- **Configuration:** company (PAY-D10 report access later).
- **UAT:**
  - UAT employee e01 sees only their own finalized payslip;
  - e02's payslip and the draft register give 403.
- **PO status:** Pending.

### PAY-Q10. Synthetic amounts only in test and UAT databases?
- **Proposed default:** yes.
- **Alternatives:**
  - (a) synthetic only;
  - (b) anonymized real data;
  - (c) real data in UAT.
- **Implications:**
  - Salary is sensitive personal data.
  - Database backups (`backups/*.dump`) will contain salary amounts once PAY-M1 data exists.
  - Real data needs an approved environment, access control and a privacy review.
- **Recommendation:**
  - (a) synthetic amounts, recorded in a versioned fixture file and clearly labelled synthetic;
  - backups treated as sensitive;
  - no salary data sent to external providers;
  - no amounts in Git commit messages or reports beyond the fixture itself.
- **By employee group:** all.
- **Configuration:** system (process rule).
- **UAT:** fixture amounts flagged as synthetic in a record field, such as `source = 'uat_fixture'`, and in the reason text.
- **PO status:** Pending.

## 10. PAY-M1 technical design review (Under Review; replaces the draft in section 5 where they differ)

### 10.1 Existing patterns inspected (read-only, `proedge_new_hrms_test`)
- **`employment_assignments`** (migration `2026_11_14_170000`) is the closest precedent, and PAY-M1 should copy it:
  - ULID text keys and company-scoped foreign keys, including `(company_id, employee_id, employment_episode_id) → employment_episodes (company_id, employee_id, id)`;
  - **half-open** ranges with an exclusive `effective_to` (`daterange(effective_from, effective_to, '[)')`) and `effective_to > effective_from`;
  - an `EXCLUDE USING gist` overlap constraint;
  - `closed_by_user_id` and `closed_at`;
  - a guard trigger: new rows must be open; only closing is allowed; no delete; a statement-level trigger also refuses TRUNCATE.
  - **This changes section 5:** it used an inclusive `'[]'` range, and now uses `'[)'` for consistency.
- **Grants** (`attendance_payroll_action_grants`): 10 keys in `attendance_payroll_action_grants_action_chk`, the latest being `review_punch_attribution` (migration `2026_11_18_120000`).
  - They are checked by `RequireAttendancePayrollAction`, which needs active membership and a grant in that company.
  - They are assigned with the audited console command `hrms:authorize-attendance-payroll-action`.
- **Audit** (`audit_events`): `company_id`, `subject_kind`, `subject_id`, `action_kind`, `acting_user_id`, `acted_at`, `previous_value`, `new_value`, `reason`, `source_system`, `source_key`. Writes go through `EmployeeAuditTrail`. There's **no general audit browsing endpoint**; history is read per subject (for example, the punch identity history).
- **Money:** the existing `numeric` columns (leave amounts) have no precision. PAY-M1 sets `numeric(14,2)` explicitly. `brick/math` and the PHP `bcmath` extension are installed.
- **Payroll today:** periods, runs, declared inputs and copied attendance values only. There's no employee category or grade field, and `leave_types` has no paid flag.

### 10.2 Is `btree_gist` available? (checked without installing or changing anything)

| Environment | Result | How checked |
|---|---|---|
| PostgreSQL server 18.6 at 127.0.0.1:5432 (hosts the test, dev and UAT databases) | **Available**, version 1.8 | `pg_available_extensions` |
| `proedge_new_hrms_test` | **Installed**, 1.8 | `pg_extension`. The current `employment_assignments_no_overlap` constraint depends on it |
| `proedge_new_hrms` (dev) | **Not checked in this database** | Standing rule: never connect to dev or UAT without separate approval. Migration `2026_11_14_150000_enable_btree_gist_extension` installs it when that database is migrated, if the database user has the privilege |
| `proedge_new_hrms_uat` | **Not checked in this database** | Same as dev |

A read-only check (`SELECT extname FROM pg_extension`) on dev and UAT needs Product Owner approval, and should be done before their migration gate.

### 10.3 Proposed tables

**`pay_components`**

| Column | Type | Rule |
|---|---|---|
| `id` | text | primary key, ULID check |
| `company_id` | text | foreign key to `companies` |
| `code` | text | `^[A-Z][A-Z0-9_]{1,29}$`; unique `(company_id, code)` |
| `name` | text | not blank |
| `kind` | text | `earning` \| `deduction` |
| `calculation` | text | `fixed_monthly` \| `prorated_by_payable_days`; a deduction must be `fixed_monthly` in Phase 1 |
| `display_order` | integer | ≥ 0 |
| `active` | boolean | default true |
| `created_by_user_id` / `created_at` | text / timestamptz | foreign key to `users` |
| `deactivated_by_user_id` / `deactivated_at` | text / timestamptz, null | both null or both set, exactly when `active = false` |
| `updated_at` | timestamptz | |

Also unique `(company_id, id)`.

Guard trigger:
- `code`, `kind`, `calculation`, `company_id` and the creator can **never** change;
- only `name`, `display_order` and a one-way `active` true → false (with the deactivation fields) may change;
- no delete or TRUNCATE.

**`employee_salary_assignments`**

| Column | Type | Rule |
|---|---|---|
| `id` | text | primary key, ULID check; unique `(company_id, id)` |
| `company_id`, `employee_id`, `employment_episode_id` | text | foreign key `(company_id, employee_id, employment_episode_id) → employment_episodes` |
| `version` | integer | ≥ 1; unique `(company_id, employee_id, version)` |
| `previous_assignment_id` | text, null | company-scoped foreign key to this table; null only for version 1 |
| `effective_from` | date | |
| `effective_to` | date, null | **exclusive** end; `effective_to > effective_from` |
| `currency` | text | `'BDT'` (check) in Phase 1, stored as evidence |
| `source` | text | `manual` \| `uat_fixture` \| `migration` |
| `reason` | text | not blank |
| `created_by_user_id` / `created_at` | text / timestamptz | `created_at DEFAULT now()`, not supplied by the app |
| `closed_by_user_id` / `closed_at` | null | all three of `effective_to`, `closed_at`, `closed_by_user_id` null or all set |
| `voided_by_user_id` / `voided_at` / `void_reason` | null | all set or all null; open question DQ-2 |

- **Overlap rule:** `EXCLUDE USING gist (company_id WITH =, employee_id WITH =, daterange(effective_from, effective_to, '[)') WITH &&) WHERE (voided_at IS NULL)`.
- **Guard trigger** (same pattern as `employment_assignments`):
  - an insert must be open;
  - an update may only (i) close an open row by setting `effective_to`, `closed_at` and `closed_by_user_id`, or (ii) void a row (if DQ-2 is approved);
  - every other column stays frozen;
  - no delete or TRUNCATE.

**`employee_salary_assignment_lines`**

| Column | Type | Rule |
|---|---|---|
| `id` | text | primary key, ULID check |
| `company_id`, `salary_assignment_id`, `pay_component_id` | text | foreign keys `(company_id, salary_assignment_id) → employee_salary_assignments (company_id, id)` and `(company_id, pay_component_id) → pay_components (company_id, id)` |
| `monthly_amount` | numeric(14,2) | `>= 0` |
| `created_at` | timestamptz | `DEFAULT now()` |

Also unique `(salary_assignment_id, pay_component_id)`.

Guard trigger:
- an insert is allowed only if the parent assignment's `created_at = now()`, meaning it was created in the same transaction (PostgreSQL `now()` is the transaction start time);
- no update, delete or TRUNCATE.

A deferred constraint trigger on the assignment checks, at commit, that it has **at least one earning line**.

### 10.4 Effective dates and versioning rules
1. **Creation and replacement** happen in one transaction that locks the employee's assignments (`FOR UPDATE`):
   - close the current open version at `effective_to = new.effective_from`;
   - insert version n+1 with `previous_assignment_id`, and its lines.
2. **Refusals:**
   - the new `effective_from` is on or before the current version's `effective_from` (no backdating; arrears are deferred, PAY-D14);
   - it is before the episode's `joining_date`;
   - it is after `last_working_date`;
   - there is no matching employment episode.
3. **Leaving:** an assignment is **not** closed when employment ends. Payroll (PAY-M2/M3) prorates by the episode dates.
4. **No edits:** a used version is never edited. Changing an amount always means a new version. A wrong entry that has never been used may be voided (DQ-2); after PAY-M3, only versions no payroll result references.
5. **Lookup:** the assignment for a date is the non-voided version with `effective_from <= d < coalesce(effective_to, 'infinity')`.

### 10.5 Earnings and deductions
- **Earnings** are `fixed_monthly` (paid in full whatever the payable days) or `prorated_by_payable_days`.
- **Deductions** in Phase 1 are fixed monthly only, for example canteen or uniform. Statutory, loan and penalty deductions are deferred.
- **No absence-deduction component:** unpaid days reduce prorated earnings (PAY-Q7). The calculation itself is PAY-M3. PAY-M1 only stores definitions and amounts.

### 10.6 Company isolation and access control
- Every table carries `company_id`, with company-scoped composite foreign keys, so a line can't point to another company's component or assignment, even through direct SQL.
- Every query is filtered by the session's company context, which comes from `RequireCompanyContext`. Requests that try to supply `company_id`, `version`, a state, `created_by_user_id` or timestamps are refused (`prohibited`).
- **New grant `manage_salary_structure`:**
  - added to `AttendancePayrollActionGrant::ACTIONS` and to the replaced CHECK constraint, keeping all 10 existing keys including `review_punch_attribution`;
  - needed for **reading and writing** salary structure, because salary is confidential;
  - checked through `RequireAttendancePayrollAction`, never a role name;
  - never assigned automatically;
  - the authorize command's help text should list it (it accepts any key in `ACTIONS`).
- A separate read-only grant is an open question (DQ-4).

### 10.7 Audit and protecting salary data
- **Subjects:** `pay_component`, `salary_assignment`.
- **Actions:** `pay_component_created`, `pay_component_updated`, `pay_component_deactivated`, `salary_assignment_created`, `salary_assignment_superseded`, `salary_assignment_voided`.
- Each records the acting user, reason, and before and after values. `new_value` for an assignment includes its lines and amounts, because the evidence needs them.
- **Protection:**
  - salary audit history is readable only through payroll endpoints that need the grant;
  - no generic audit endpoint may expose these subjects;
  - amounts are never written to `laravel.log` or exception messages;
  - API error messages name the field, not the value;
  - backups are sensitive (PAY-Q10).

### 10.8 Proposed API (all behind `auth`, `RequireCompanyContext` and `RequireAttendancePayrollAction:manage_salary_structure`)

| Method and path | Purpose | Validation and refusals |
|---|---|---|
| `GET /api/payroll/components` | list this company's components | none |
| `POST /api/payroll/components` | create a component | code pattern, unique per company; kind and calculation from the lists; deduction must be `fixed_monthly`; name required |
| `PATCH /api/payroll/components/{id}` | rename or reorder | code, kind and calculation `prohibited` |
| `POST /api/payroll/components/{id}/deactivate` | one-way deactivation | reason required |
| `GET /api/payroll/salary-assignments?employee_id=` | version history with lines | employee must belong to the company |
| `POST /api/payroll/salary-assignments` | create version 1, or the next version | `employee_id`; `effective_from` (Y-m-d); `reason`; `lines[]` of `{pay_component_id, monthly_amount}`. Amounts are strings matching `^\d{1,12}(\.\d{1,2})?$` (no floats or exponents). Each component appears once; components active and in this company; at least one earning; no backdating; dates within the episode. A database exclusion clash (23P01) becomes a 422 field error |
| `POST /api/payroll/salary-assignments/{id}/void` | only if DQ-2 is approved | reason required; refused once used (PAY-M3 onward) |

Responses return amounts as strings with 2 decimals, never as JSON floats.

### 10.9 Migration and rollback risks
- **One raw-SQL migration** following the existing pattern (`DB::unprepared`, `SET LOCAL lock_timeout '5s'`, `statement_timeout '60s'`).
  - It should **check** that `btree_gist` exists and fail with a clear message, **not** run `CREATE EXTENSION`, which needs elevated privilege and is already handled by `2026_11_14_150000`.
  - It must run **after** `2026_11_18_120000`, because it replaces the same grant CHECK.
- **`down()` throws** (retained evidence). Rollback is by restoring a verified backup only.
- **Replacing the grant CHECK** briefly locks `attendance_payroll_action_grants`; the `lock_timeout` makes it fail fast instead of blocking.
- **Tests that read grants:** `PunchAttributionTest` and any test asserting the grant key list may need a narrowly scoped update. They should be inspected first.
- **Dev and UAT databases** are behind the test database (the `2026_11_17` and `2026_11_18` migrations aren't applied there). They need their own ordered migration gate later.
- **Fixture fingerprints** (`UatFixtureSeeder` and `UatProvisioner`) don't cover the new tables, so they won't change.

### 10.10 Ten targeted test scenarios
- **Where:** `tests/Feature/PayrollSalaryStructureTest.php`, extending `EmployeeDatabaseTestCase` (PostgreSQL `proedge_new_hrms_test`, `DatabaseTransactions`, synthetic companies, run once).

1. A component is created; codes are unique per company (the same code is allowed in another company); kind, calculation, code pattern and blank name are validated; a deduction with `prorated_by_payable_days` is refused.
2. A component can be renamed and deactivated, with audit records. Changing its code, kind or calculation is refused by both the API and the database trigger.
3. Version 1 is created with 4 lines. Amounts round-trip exactly (`12345.67`, `0.00`). A float or exponent amount (`1e3`, `100.005`) is refused. At least one earning is required.
4. Version 2 closes version 1 at the new `effective_from`. `previous_assignment_id`, the version numbers and both audit events are correct. Lookup by date returns the right version on the boundary day.
5. Backdating is refused, as are dates before joining or after leaving, and an employee with no episode.
6. The database refuses an overlapping insert even through direct SQL (exclusion constraint, SQLSTATE 23P01).
7. The database refuses updating a line, deleting an assignment, changing a closed assignment, TRUNCATE, and inserting a line into an assignment created in an earlier transaction (SQLSTATE P0001).
8. **Isolation between companies:** another company's employee or component is refused; lists show only this company; the composite foreign key refuses a cross-company line.
9. **Authorization:** without `manage_salary_structure` both reads and writes give 403; a grant from another company or an inactive membership doesn't count; requests supplying `company_id`, `version` or `created_by_user_id` are refused.
10. **Grant constraint:** keeps all 10 existing keys plus `manage_salary_structure`; no existing grant row changes; nobody is granted it automatically.

## 11. UAT and implementation readiness (PAY-M1)

### 11.1 Acceptance criteria
- All 10 tests pass once on `proedge_new_hrms_test`, and existing targeted regressions (`PayrollAttendanceIntakeTest`, `PunchAttributionTest`) still pass.
- The migration is applied once to the test database only, after a verified backup.
- These are unchanged:
  - the attendance fingerprint `555e9e814fb733bbd72fffe0fbc738df`;
  - handoff `01M7QV8Y7H7WGA6NT0H5DDKZW6` and the hash of its 280 lines;
  - payroll run `01M7QVXB31D52E26X7RRQBJXR4` and its 100 values;
  - all attendance tables.
- In UAT, a holder of `manage_salary_structure` defines components and assigns synthetic salaries. A user without the grant can't read or write them. Every write is audited. Direct database edits are refused.
- No calculation exists yet. PAY-M1 creates no payroll results.

### 11.2 Synthetic salary data
- Amounts live in a versioned fixture file (for example `database/uat/atl_payroll_v1.php`, to be proposed separately), labelled synthetic, applied with `source = 'uat_fixture'` through a guarded, audited command following the `UatProvisioner` pattern, to the test database only.
- **Suggested sample:** the five attendance-UAT employees (ATL-1005, -1006, -1009, -1020 and one normal employee).
  - Garments workers: Basic plus House Rent, Medical, Conveyance and Food, all prorated.
  - Security: the same structure.
  - Office staff: one example with a fixed allowance and a fixed deduction.
- Round, clearly fake values (for example, gross BDT 12,000 / 15,000 / 25,000). No real employee's salary.

### 11.3 Backups and preservation
- Before migrating: a verified custom-format backup (`pg_restore --list`, SHA-256).
- Before writing UAT data: another verified backup.
- **Every gate checks before and after:**
  - totals;
  - the attendance fingerprint;
  - the handoff and payroll-run hashes;
  - the grant list;
  - the audit count, with the change itemized;
  - the working tree.
- Backups that contain salary data are kept local and treated as sensitive.

### 11.4 Dependencies on later milestones

| Later milestone | Needs from PAY-M1 | Still open |
|---|---|---|
| PAY-M2 | components with their calculation type; assignment lookup by date | PAY-Q2, Q3 and Q4 answers; a paid flag on leave types; the company payroll policy table |
| PAY-M3 | assignment versions and lines, which results will reference | handling of incomplete days (Q3); a full-month UAT period (Q6); `calculate_payroll` grant |
| PAY-M4 | component order and names | register layout |
| PAY-M5 | nothing new | `approve_payroll_run` grant; approver account (Q8) |
| PAY-M6 | component names | payslip contents (Q9); employee account links |

### 11.5 Open design questions
- **DQ-1:** half-open (`[)`) ranges, matching `employment_assignments`. Recommended: yes.
- **DQ-2:** allow voiding an assignment that has never been used, so a data-entry mistake can be undone without backdating. Recommended: yes, through the exclusion's `WHERE voided_at IS NULL`. Refused once PAY-M3 references the version.
- **DQ-3:** link assignments to `employment_episode_id`. Recommended: yes, so rehires get fresh versions.
- **DQ-4:** one grant for reading and writing salary structure, or a separate read-only grant. Recommended: one grant in PAY-M1, and add read-only access only if needed.
- **DQ-5:** a React screen in PAY-M1, or API only. Recommended: a minimal screen for components and assignment history plus a create form, so browser UAT is possible.
- **DQ-6:** a read-only check of `btree_gist` in the dev and UAT databases before their migration gate. Needs approval.

### 11.6 Smallest implementation order (each step needs its own authorization)
1. **PAY-M1a:** migration and models only, plus the database-level tests (scenarios 6, 7 and 10). Not applied anywhere except inside test transactions.
2. **PAY-M1b:** the registry service, API, grant wiring and audit, plus feature tests (scenarios 1–5, 8 and 9).
3. **PAY-M1c:** a minimal React screen and TypeScript or Node checks (if DQ-5 is approved).
4. **PAY-M1d:** backup, then apply the migration to `proedge_new_hrms_test` once, then preservation checks.
5. **PAY-M1e:** assign `manage_salary_structure` in UAT, the synthetic fixture, then browser UAT.

The dev and UAT database migration gates and commits are separate later decisions.

### 11.7 Recommended approvals for this gate
- **Policy decisions:** PAY-Q2 to PAY-Q10 as recommended in section 9, or amended.
- **Design questions:** DQ-1 to DQ-5.
- **DQ-6:** a read-only `btree_gist` check on dev and UAT, optional and separate.
- **Implementation:** authorize **PAY-M1a** only, once the above are decided. PAY-M1 implementation remains **NOT AUTHORIZED** until then.

## 12. PAY-M0B: final policy recommendations and PAY-M1 design clarification (2026-11-18)

**Status at this gate (unchanged):**
- Phase 1 scope PAY-M1 to M6: APPROVED.
- Policy defaults: UNDER REVIEW.
- PAY-M1 technical design: UNDER REVIEW.
- PAY-M1 implementation: NOT AUTHORIZED.

Sections 1–11 are kept as written for the record. Where this section changes a recommendation, it says so explicitly. No business policy has been changed silently.

### 12.1 Part A: final recommendations for PAY-Q2 to PAY-Q10

**PAY-Q3 is revised by Product Owner direction (2026-11-18).** Incomplete attendance must be flagged for an HR decision before payroll finalization. An unresolved missing punch must **not** be treated automatically as approved unpaid absence. This replaces the PAY-Q3 recommendation in section 9 ("(a) unpaid as the company default") and the related line in section 3 ("incomplete or absent (A) = unpaid"). The other recommendations in section 9 stand, as summarised below.

**How payroll should treat each kind of day.** Each is identified from data that already exists; the HR decision record is the only new piece.

| Kind of day | How it is identified today | Effect on payroll (recommended) |
|---|---|---|
| **Weekly off or holiday** | day kind is non-working (`weekly_off`, `holiday`, …), giving day class `non_working`; worked holidays are HW | paid for monthly-salaried staff (company setting, default paid) |
| **Approved paid leave** | approved leave units give class `leave` or `half_leave`, carrying the leave request ID | paid **only if** the leave type is marked paid. That flag **doesn't exist yet**; it's needed in PAY-M2 |
| **Approved attendance correction** | `generation_kind = 'correction'`; the status set by an independently approved correction | follows the corrected status's class. An approved correction is already an HR decision on that day, so no further decision is needed |
| **Incomplete attendance** | class `incomplete` with at least one recorded side, approved time or unclassified punch, but not both sides (for example ATL-1006 10-05, ATL-1020 10-06) | **neither paid nor unpaid until an HR decision is recorded.** Listed as an exception, and **blocks payroll finalization (PAY-M5)** for that employee |
| **Confirmed unpaid absence** | today, class `incomplete` with **no** recorded side and no approved time (a no-show). It also arises when HR decides an incomplete day is unpaid | unpaid, once confirmed by an HR decision or an approved correction to a confirmed-absence status. Whether a full no-show also needs a decision is **PAY-Q3a** |

**The smallest addition needed: a payroll-side HR decision on incomplete days.** It belongs in PAY-M2/M3, **not** PAY-M1.
- **Why payroll-side:** the attendance period is already finalized and handed off, and its evidence mustn't change. Recording the decision against the payroll run does not reopen attendance.
- **Proposed table `payroll_incomplete_day_dispositions`:**
  - `id`, `company_id`, `payroll_run_id`;
  - `attendance_payroll_handoff_line_id` (unique per run), `employee_id`, `work_date`;
  - `disposition`: `unpaid_absence` | `paid_excused`;
  - `reason`, `evidence` (not blank);
  - `decided_by_user_id`, `decided_at`.
- **Database rules:**
  - company-scoped foreign keys to the run and the handoff line;
  - the line must have class `incomplete`;
  - written once (no update or delete) while the run is in progress;
  - a new calculation version uses the latest decisions.
- **Workflow:**
  - **PAY-M3 calculation** lists every incomplete line still without a decision, and still calculates the other employees (PAY-D15).
  - **PAY-M5 finalization is refused** while any incomplete line in the run has no decision.
  - **Grant:** a new `dispose_incomplete_attendance`, or reuse of `review_missing_punch` (**PAY-Q3b**).
  - **Separation of duties:** the payroll approver must differ from whoever recorded the decision (**PAY-Q3c**, recommended yes).
- **Not chosen:** requiring a decision at attendance closing. That changes closing rules, and the October 1–14 period is already finalized without one. It can be added later as a company option.

**Final recommendations** (each Pending, for Product Owner approval)

| Question | Final recommendation | Configuration level |
|---|---|---|
| PAY-Q2 proration | Company chooses calendar days or fixed 30; **default calendar days** pending HR and legal confirmation. A full month with no unpaid days pays exactly the monthly amount, capped. Payroll periods are calendar months; partial periods only through proration. Join and exit prorated from the employment episode dates. Working-day basis deferred | company |
| PAY-Q3 incomplete days | **Revised:** an HR decision is required before PAY-M5 finalization (as above). Weekly offs and holidays paid; approved paid leave paid (after the paid flag is added); an approved correction follows its status | company for defaults; the decision is per day |
| PAY-Q3a full no-show | Recommended: also needs an HR decision in Phase 1, so absence is never assumed unpaid without one. Alternative: a no-show with no punches is automatically unpaid | company |
| PAY-Q3b grant for HR decisions | Recommended: new `dispose_incomplete_attendance` | company |
| PAY-Q3c decider ≠ approver | Recommended: yes | system |
| PAY-Q4 late time | No deduction in Phase 1; reported only | company (Phase 1 fixed) |
| PAY-Q5 precision and rounding | `numeric(14,2)`; calculation in exact decimals (`brick/math` or `bcmath`, never floats); lines rounded half-up to 2 decimals; net rounding a company option, default none; any whole-taka adjustment shown as its own line | system for precision; company for net rounding |
| PAY-Q6 UAT periods | Keep October 1–14 for proration; add a synthetic full-month period before PAY-M3 UAT, as its own gated attendance task | UAT planning |
| PAY-Q7 components | Each company defines its own (optional template); earnings fixed or prorated; deductions fixed only; **no absence-deduction component** | company catalogue; individual amounts |
| PAY-Q8 roles | `manage_salary_structure`, `calculate_payroll`, `approve_payroll_run` (plus PAY-Q3b); approver ≠ calculator enforced; never auto-assigned | company |
| PAY-Q9 payslip | The employee's own **finalized** payslip only; salary data visible only to holders of the relevant grant in that company | company |
| PAY-Q10 data | Synthetic amounts only in test and UAT; backups with salary data treated as sensitive; nothing sent to external providers | system (process) |

### 12.2 Part B: design questions DQ-1 to DQ-5 (as recorded in section 11.5)

**DQ-1: half-open (`[)`) ranges, matching `employment_assignments`.**
- **Current design:** `effective_to` is exclusive; `effective_to > effective_from`; `daterange(…, '[)')`. Section 5 had used inclusive `'[]'`.
- **Risk:** mixing inclusive and exclusive ends causes off-by-one errors on the replacement day, and the exclusion constraint would then reject or allow the wrong overlaps. A displayed "to" date can mislead users.
- **Recommendation:** half-open everywhere, like `employment_assignments`. The UI and API show "valid until (inclusive)" as `effective_to − 1 day`.
- **Database:** `CHECK (effective_to IS NULL OR effective_to > effective_from)`; exclusion uses `'[)'`; lookup is `effective_from <= d AND (effective_to IS NULL OR d < effective_to)`.
- **Test:** version 2 starting 2026-12-01 closes version 1 with `effective_to = 2026-12-01`. Lookups for 11-30 and 12-01 return v1 and v2. Inserting an overlap at 11-30 is refused (23P01).
- **Decision:** approve DQ-1.

**DQ-2: allow voiding an assignment that has never been used.**
- **Current design:** optional `voided_by_user_id`, `voided_at`, `void_reason`, with the exclusion `WHERE voided_at IS NULL`.
- **Risk:**
  - Without voiding, a data-entry mistake (wrong amount or date) can only be "fixed" by a later version, so the wrong amount stays in effect for its period.
  - With voiding, a version already used by payroll could be hidden, which would break history.
- **Recommendation:** approve, with limits:
  - voiding needs a reason;
  - the reason is audited;
  - it is a one-way change;
  - a voided version is kept in history.
  - **Refused once any payroll result references the version.** That can't happen before PAY-M3 exists, and PAY-M3 must add the database check.
  - Voiding the latest version reopens the previous one, which is the only allowed reopening. That makes it a two-row change in one transaction, and the trigger must allow exactly that.
- **Database:** the guard trigger allows (a) closing and (b) voiding with the three void columns set together. The exclusion's `WHERE voided_at IS NULL` lets a replacement start on the same date.
- **Test:** create v1, void it, create a replacement v1′ with the same `effective_from`: accepted. Voiding twice, or changing other columns while voiding, is refused (P0001).
- **Decision:** approve DQ-2, or reject it and accept that mistakes can only be fixed forward.

**DQ-3: link assignments to `employment_episode_id`.**
- **Current design:** composite foreign key `(company_id, employee_id, employment_episode_id) → employment_episodes (company_id, employee_id, id)`. That unique key already exists.
- **Risk:**
  - Without the link, a rehire could inherit the previous employment's salary.
  - With it, every assignment needs an episode, so employees without one (for example imported data) can't be assigned.
- **Recommendation:** approve.
  - Assignment dates must fall within the episode: `effective_from >= joining_date`, and `effective_from` must not be after `last_working_date` when that is set. These are checked in code and by the trigger, because CHECK constraints can't read another table.
  - Version numbers continue per employee across episodes.
  - `previous_assignment_id` may only point within the same episode. A rehire starts a new chain at the next version number with no previous link.
- **Database:** composite foreign key; the guard trigger checks the dates against the episode at insert.
- **Test:** an assignment before joining is refused. An episode belonging to another employee or company is refused by the foreign key. A rehire's first assignment has no previous link.
- **Decision:** approve DQ-3.

**DQ-4: one grant for reading and writing salary structure, or a separate read-only grant.**
- **Current design:** `manage_salary_structure` for both.
- **Risk:**
  - A single grant means anyone who needs to *see* salaries (for example an auditor) can also *change* them.
  - A separate grant adds one more key and more UAT accounts.
- **Recommendation:** one grant in PAY-M1. Add `view_salary_structure` only when a role actually needs read-only access (PAY-D10 report access).
- **Database:** one new key in the grant CHECK.
- **Test:** without the grant, reads and writes both give 403 (PAY-M1b). The grant CHECK lists all 10 existing keys plus the new one (PAY-M1a).
- **Decision:** approve DQ-4.

**DQ-5: a React screen in PAY-M1, or API only.**
- **Current design:** a minimal screen for components, assignment history and a create form.
- **Risk:**
  - API only means browser UAT can't happen and HR can't use the feature.
  - A screen enlarges the change.
- **Recommendation:** approve a minimal screen as **PAY-M1c**, kept separate from M1a and M1b. Amounts are shown as strings, never converted to floats.
- **Database:** none.
- **Test:** a TypeScript check and Node tests for the view helpers (formatting, inclusive "valid until" display); browser UAT in M1e.
- **Decision:** approve DQ-5, or defer the UI.

**Other review points**

| Topic | Review |
|---|---|
| Replacing an assignment | One transaction: lock the employee row (`employees … FOR UPDATE`), so two first versions can't be created at once, as well as the open assignment; close the open version; insert the next version and its lines. `UNIQUE (company_id, employee_id, version)` catches any race. The deferred check requires ≥ 1 earning line at commit |
| Effective dates | No backdating (arrears deferred); dates within the episode; open-ended until replaced; not closed when employment ends (payroll prorates by episode dates) |
| Employment episodes | covered by DQ-3 |
| Salary confidentiality | the grant is needed for reads; no general audit browser; amounts kept out of logs and error messages; backups sensitive; synthetic data only (PAY-Q10) |
| Decimal precision | `numeric(14,2)`, maximum 999,999,999,999.99; inputs as strings matching `^\d{1,12}(\.\d{1,2})?$`; model cast `decimal:2` (string); no PHP floats anywhere in payroll |
| Migration safety | raw SQL with `lock_timeout` 5 s and `statement_timeout` 60 s; **checks** that `btree_gist` exists and does not create it; runs after `2026_11_18_120000`, keeping all 10 grant keys; `down()` throws; rollback by restoring a verified backup; dev and UAT not touched |

### 12.3 Part C: what PAY-M1a would include

**Included:**
1. **One migration file** (proposed name `database/migrations/2026_11_19_090000_create_payroll_salary_structure.php`, ordered after `2026_11_18_120000`) creating:
   - `pay_components`, `employee_salary_assignments`, `employee_salary_assignment_lines`, with every check, unique key and company-scoped foreign key in section 10.3, and DQ-1 to DQ-3 if approved;
   - the `EXCLUDE USING gist` overlap constraint (with `WHERE voided_at IS NULL` if DQ-2 is approved);
   - guard functions and row and statement (TRUNCATE) triggers for all three tables;
   - the deferred constraint trigger requiring at least one earning line per assignment;
   - the grant CHECK replacement adding `manage_salary_structure`, keeping all 10 existing keys;
   - a check that `btree_gist` is installed, which fails clearly if not;
   - `down()` that throws.
2. **Models:**
   - `App\Models\PayComponent`, `App\Models\EmployeeSalaryAssignment`, `App\Models\EmployeeSalaryAssignmentLine`, with constants, fillable, casts (`monthly_amount` as `decimal:2`, dates) and relations;
   - plus the constant `AttendancePayrollActionGrant::MANAGE_SALARY_STRUCTURE` added to `ACTIONS`.
3. **Database tests** in `tests/Feature/PayrollSalaryStructureSchemaTest.php` (extending `EmployeeDatabaseTestCase`) covering:
   - scenario 6: overlap refused (23P01);
   - scenario 7: update, delete and TRUNCATE refused, and a line can't be added to an assignment from an earlier transaction;
   - scenario 10: grant CHECK keys;
   - every check constraint (code pattern, kind, calculation, deduction must be fixed, amount ≥ 0 with 2-decimal precision, `effective_to > effective_from`);
   - composite foreign keys refusing cross-company references;
   - the deferred earning-line check;
   - DQ-1 boundary days, DQ-2 void (if approved), DQ-3 episode dates.
4. **Static checks:** `php -l` and Pint on the new files only; `migrate --pretend --path=` on the single migration (pretend skips `unprepared` SQL, so this is a syntax and order check only).

**Excluded:**
- API, controllers, requests, registry or service code;
- audit-event wiring (PAY-M1b);
- UI (PAY-M1c);
- any payroll calculation or HR-decision table (PAY-M2/M3);
- any salary assignment data or fixture;
- **running the migration against `proedge_new_hrms_test`** (PAY-M1d);
- grant assignment; dev and UAT databases; Git.

**What could stop PAY-M1a standing on its own**

| Dependency | Status | Effect |
|---|---|---|
| `btree_gist` in the test database | installed (1.8) | none |
| `employment_episodes UNIQUE (company_id, employee_id, id)` | exists | none |
| Grant CHECK from `2026_11_18_120000` | applied in the test database (batch 27) | the new migration must keep `review_punch_attribution`; ordering is fixed by the filename |
| Code or tests that pin the grant-key list | none found: no test asserts the CHECK definition. `ACTIONS` is read by the authorize command, `RequireAttendancePayrollAction` and `UatProvisioner`; adding a key changes none of their existing behaviour | none expected |
| **Running the database tests** | `EmployeeDatabaseTestCase` uses `DatabaseTransactions` against the existing test-database schema, so the new tables must exist before the tests can run | **Blocking for test execution.** Decision **PAY-M1a-T**: (i) as in earlier gates (6B-1 then 6B-2B), write the tests in M1a and run them once only after the M1d migration gate (recommended, follows precedent); or (ii) let the tests run the migration inside their rolled-back transaction. PostgreSQL rolls back DDL, so nothing persists, but it locks the grants table during the test and differs from the real migration path |
| Decisions DQ-1 to DQ-3 | pending | they decide the final schema; M1a shouldn't start until they're answered |

### 12.4 Product Owner decision table

| ID | Decision | Recommendation | Status |
|---|---|---|---|
| PAY-Q2 | Proration basis | Company choice; default calendar days; full month = monthly amount; monthly payroll periods | Pending |
| PAY-Q3 | Incomplete days | **Revised:** an HR decision is required before payroll finalization; never automatically unpaid | Pending |
| PAY-Q3a | Full no-show needs a decision | Yes in Phase 1 | Pending |
| PAY-Q3b | Grant for HR decisions | New `dispose_incomplete_attendance` | Pending |
| PAY-Q3c | Decider ≠ approver | Yes | Pending |
| PAY-Q4 | Late time | No deduction in Phase 1 | Pending |
| PAY-Q5 | Precision and rounding | `numeric(14,2)`, half-up lines, net rounding optional (default none) | Pending |
| PAY-Q6 | UAT periods | October 1–14 plus a full synthetic month before PAY-M3 UAT | Pending |
| PAY-Q7 | Components | Company-defined; no absence-deduction component | Pending |
| PAY-Q8 | Roles | Three grants (plus Q3b); approver ≠ calculator | Pending |
| PAY-Q9 | Payslip | Own finalized payslip only | Pending |
| PAY-Q10 | Data | Synthetic only; backups sensitive | Pending |
| DQ-1 | Half-open ranges | Approve | Pending |
| DQ-2 | Void a never-used version | Approve, with limits | Pending |
| DQ-3 | Link to employment episode | Approve | Pending |
| DQ-4 | One grant for read and write | Approve | Pending |
| DQ-5 | Minimal UI as PAY-M1c | Approve | Pending |
| PAY-M1a-T | When the PAY-M1a tests run | (i) after the M1d migration gate | Pending |
| PAY-M1a | Implementation boundary in 12.3 | Authorize after the above | **NOT AUTHORIZED** |

## 13. PAY-M0C: approval-ready decision record (2026-11-19)

**What these are:** the five points below are the Product Owner **review recommendations** received at PAY-M0C. They are **not** approvals. Every row in 13.1 stays **Pending Product Owner confirmation**. Sections 1–12 are kept as written, and this section adds to them without replacing them.

**Review recommendations received:**
1. Accept PAY-Q2, Q3, Q3a, Q3b, Q3c and Q4–Q10 as proposed in PAY-M0B.
2. Accept DQ-3, DQ-4 and DQ-5.
3. Accept DQ-1, with explicit inclusive or exclusive naming of dates in the API and UI.
4. **Amend DQ-2:** voiding must never automatically reactivate a previous salary assignment. An explicit, audited replacement or reactivation decision is required.
5. Accept PAY-M1a-T as a separate future migration-and-test gate.

### 13.1 Decision table (for Product Owner confirmation)

| ID | Recommendation in PAY-M0B (section 12) | Review recommendation (PAY-M0C) | Amendment | What it requires in the implementation | Milestone | Status |
|---|---|---|---|---|---|---|
| PAY-Q2 | Company chooses calendar days or fixed 30; default calendar days; full month = monthly amount, capped; monthly payroll periods; join and exit prorated from episode dates | Accept | — | Company payroll policy field `proration_basis` (`calendar_days` \| `fixed_30`, default `calendar_days`); calculator caps at the monthly amount; full month with no unpaid days pays the monthly amount exactly | PAY-M2 / M3 | Pending |
| PAY-Q3 | Incomplete days are neither paid nor unpaid until HR decides; payroll finalization refused until then | Accept | — | Table `payroll_incomplete_day_dispositions` (section 12.1); calculation lists undecided lines; finalization refuses while any are undecided | PAY-M3 / M5 | Pending |
| PAY-Q3a | A full no-show also needs an HR decision | Accept | — | Every handoff line with class `incomplete` needs a decision, whether or not punches exist | PAY-M3 / M5 | Pending |
| PAY-Q3b | New grant `dispose_incomplete_attendance` | Accept | — | New key in `ACTIONS` and the grant CHECK, added in the migration that creates the decision table (**not** PAY-M1a) | PAY-M3 | Pending |
| PAY-Q3c | Whoever records the decision ≠ payroll approver | Accept | — | Finalization refuses if the approver recorded any decision in that run (enforced in code and checked in tests) | PAY-M5 | Pending |
| PAY-Q4 | No late-time deduction in Phase 1 | Accept | — | Late values copied for reporting only; no deduction | PAY-M3 | Pending |
| PAY-Q5 | `numeric(14,2)`; exact-decimal calculation; lines half-up to 2 decimals; net rounding a company option (default none) with a separate adjustment line | Accept | — | `numeric(14,2)` columns; amounts as strings at the API; `decimal:2` model casts; no PHP floats; rounding settings in the company policy | PAY-M1a (storage) / M2–M3 | Pending |
| PAY-Q6 | October 1–14 for proration plus a full synthetic month before PAY-M3 UAT | Accept | — | A separate gated attendance task to prepare and close a synthetic full month | before PAY-M3 UAT | Pending |
| PAY-Q7 | Company-defined components; earnings fixed or prorated; deductions fixed only; no absence-deduction component | Accept | — | `pay_components` checks: `kind`, `calculation`, deduction must be `fixed_monthly` | PAY-M1a | Pending |
| PAY-Q8 | `manage_salary_structure`, `calculate_payroll`, `approve_payroll_run` (+ Q3b); approver ≠ calculator; never auto-assigned | Accept | — | PAY-M1a adds `manage_salary_structure` only; the other keys come with their own milestones | M1a / M3 / M5 | Pending |
| PAY-Q9 | The employee's own **finalized** payslip only; salary data visible only to grant holders | Accept | — | Every salary read needs the grant; no salary data in any general audit view, logs or error messages | PAY-M1b / M6 | Pending |
| PAY-Q10 | Synthetic data only in test and UAT; backups sensitive | Accept | — | Fixture rows `source = 'uat_fixture'`; backups containing salary data handled as sensitive | PAY-M1e | Pending |
| DQ-1 | Half-open ranges (`[)`) | Accept with a condition | **Dates are explicitly named inclusive or exclusive in the API and UI** | Database keeps `effective_from` (inclusive) and `effective_to` (**exclusive**), like `employment_assignments`, with `COMMENT ON COLUMN` saying so. **API responses** return `effective_from_inclusive` and `effective_until_inclusive` (= `effective_to − 1 day`, or null when open) and never the raw exclusive date. **API requests** accept only `effective_from_inclusive`; the end is set by replacement. **UI** labels "Effective from (inclusive)" and "Valid until (inclusive)" | PAY-M1a (column comment) / M1b / M1c | Pending |
| DQ-2 | Voiding a never-used version allowed; voiding the latest version **reopens the previous one** | Amend | **Voiding never reactivates a previous version automatically.** Replacement or reactivation must be an explicit, audited decision | See 13.2. The guard trigger **never** allows reopening a closed row. Voiding only sets the three void columns. Restoring the earlier salary is a new version with a recorded reason | PAY-M1a (trigger) / M1b (API) | Pending |
| DQ-3 | Assignments linked to `employment_episode_id`; dates within the episode; rehire starts a new chain | Accept | — | Composite foreign key to `employment_episodes`; the guard trigger checks dates at insert | PAY-M1a | Pending |
| DQ-4 | One grant for reading and writing | Accept | — | Only `manage_salary_structure` in PAY-M1 | PAY-M1a / M1b | Pending |
| DQ-5 | Minimal UI as PAY-M1c | Accept | — | A separate PAY-M1c gate; amounts never converted to floats; inclusive-date labels (DQ-1) | PAY-M1c | Pending |
| PAY-M1a-T | Write the tests in M1a and run them once after the M1d migration gate | Accept as a separate future migration-and-test gate | — | PAY-M1a delivers the files and static checks only. A later gate takes a backup, migrates `proedge_new_hrms_test` once, then runs the PAY-M1a tests once | M1a → separate gate | Pending |
| PAY-M1a | Boundary as in 12.3 | — | Updated by DQ-1 and DQ-2 (13.2–13.4) | See 13.4 | PAY-M1a | **NOT AUTHORIZED** |

### 13.2 DQ-2 as amended: voiding without automatic reactivation

| Rule | Detail |
|---|---|
| What can be voided | Only the **latest non-voided** version of an employee, and only while no payroll result references it. The PAY-M3 migration must add that database check; before PAY-M3 no results exist |
| Effect | Sets `voided_by_user_id`, `voided_at`, `void_reason` (all three together, reason not blank). Nothing else changes, including its own `effective_to`. Audited as `salary_assignment_voided` |
| Previous version | **Stays closed.** Its `effective_to` is not changed. From the voided version's start date the employee has **no active assignment**, which PAY-M3 lists as an exception |
| Replacement | An explicit new version (n+1) with `effective_from_inclusive` on or after the voided version's start date, a reason, and its own lines. The overlap rule skips voided rows, so the same start date is allowed. Audited as `salary_assignment_created`, recording the voided version's ID in the new value |
| Reactivating the earlier salary | Never by editing or reopening the old row. It's an explicit **new version** whose lines copy the earlier version's amounts, with `previous_assignment_id` pointing to the version it restores, a required reason, and a separate audit event `salary_assignment_reactivated`. History stays append-only |
| Database guard | Updates allowed: (a) **close** an open, non-voided row (only `effective_to`, `closed_at`, `closed_by_user_id`); (b) **void** a non-voided row (only the three void columns). **Never allowed:** reopening a closed row, un-voiding, changing any other column, delete, TRUNCATE |
| Not built in | No cascade, trigger or service may reopen a previous version as a side effect of voiding |
| Tests | Voiding v2 leaves v1 closed with `effective_to` unchanged, and a lookup on a date after the void returns nothing. Trying to set v1's `effective_to` back to null is refused (P0001). Replacement v3 at v2's start date is accepted. Reactivation v4 copies v1's amounts and records the reason and audit event. Voiding a non-latest version, or voiding twice, is refused |

### 13.3 Enforcing "every assignment has at least one earning component"

**Ordering problem:** an assignment row must exist before its lines can reference it through the foreign key. So the rule can't be checked when the assignment is inserted; it can only hold once the transaction's lines are in place.

**Proposed mechanism**, following the existing precedent `leave_requests_effects_check` in migration `2026_11_07_093227`:
1. Create a **deferred constraint trigger** with the function `check_salary_assignment_has_earning()`:

   ```
   CREATE CONSTRAINT TRIGGER employee_salary_assignments_has_earning
       AFTER INSERT ON employee_salary_assignments
       DEFERRABLE INITIALLY DEFERRED
       FOR EACH ROW EXECUTE FUNCTION check_salary_assignment_has_earning();
   ```

2. The function raises SQLSTATE `23514` (as the leave precedent does) unless at least one row exists in `employee_salary_assignment_lines` for `NEW.id` (same company), joined to a `pay_components` row with `kind = 'earning'`.
3. Because it is deferred, the check runs at the **end of the transaction**, after the service has inserted the assignment and all its lines.

**Why this is enough on its own**
- Lines **can't be deleted or updated** (guard trigger), so a valid assignment can't later lose its earning line.
- A component's `kind` **can't change** (guard trigger), so an earning line can't become a deduction afterwards.
- Lines can only be added in the transaction that created the assignment (the `created_at = now()` rule), so "add lines later" isn't possible either.
- Voiding and closing don't touch lines, so they don't need the check again. The trigger fires only on INSERT.
- Deactivating a component doesn't affect existing lines. The rule is about structure at creation; whether payroll uses an inactive component is a PAY-M3 matter.

**Points about transaction ordering**

| Point | How it's handled |
|---|---|
| Where the error appears | Deferred errors normally appear at COMMIT, outside the service's own error handling. Like `LeaveRequestRegistry` (lines 583–584), the PAY-M1b service runs `SET CONSTRAINTS employee_salary_assignments_has_earning IMMEDIATE` after inserting lines and before leaving its transaction, then `DEFERRED` again, so the error surfaces inside the transaction and becomes a 422 |
| Tests never commit | `EmployeeDatabaseTestCase` uses `DatabaseTransactions`, which never commits, so a deferred trigger would never fire. The PAY-M1a schema tests must run `SET CONSTRAINTS employee_salary_assignments_has_earning IMMEDIATE` to check it (pattern in `LeaveRequestTest.php:221`). To avoid aborting the surrounding test transaction, the expected failure is checked inside a savepoint (`DB::transaction` nested) |
| `created_at = now()` rule for lines | `now()` is the transaction start time. The models must **not** let Laravel write `created_at` from PHP time: set `public $timestamps = false` (or `CREATED_AT = null`), and let the database fill it with `DEFAULT now()`. The existing models `AttendanceDayResultVersion` and `EmploymentAssignment` already set `UPDATED_AT = null`. Otherwise the line guard would refuse valid inserts |
| Savepoints | A failure inside a nested savepoint rolls back only that savepoint. Deferred checks still apply at the outermost commit, or when forced IMMEDIATE |
| Bulk or direct SQL | The rule also applies to raw SQL inserts and to any future import, because the database enforces it at commit |
| Performance | One indexed `EXISTS` per inserted assignment; needs an index on `employee_salary_assignment_lines (company_id, salary_assignment_id)` (the unique key starting with `salary_assignment_id` also serves) |

**Alternatives not chosen**
- Checking in application code only: bypassed by direct SQL and imports.
- A trigger that isn't deferred: impossible because of the insert order.
- Storing lines as JSON on the assignment: loses foreign keys to components and company isolation.

### 13.4 PAY-M1a readiness

**PAY-M1a, as it would stand once 13.1 is confirmed:**
- **Migration** (one file, proposed `2026_11_19_090000_create_payroll_salary_structure.php`, ordered after `2026_11_18_120000`):
  - the three tables (section 10.3);
  - `COMMENT ON COLUMN` saying `effective_to` is exclusive (DQ-1);
  - the overlap rule `WHERE voided_at IS NULL`;
  - guard triggers that never reopen or un-void (DQ-2 as amended);
  - episode date checks (DQ-3);
  - the deferred earning-line constraint trigger (13.3);
  - TRUNCATE guards;
  - the grant CHECK replacement adding only `manage_salary_structure`;
  - a check that `btree_gist` is installed;
  - `down()` that throws.
- **Models:** `PayComponent`, `EmployeeSalaryAssignment`, `EmployeeSalaryAssignmentLine` (database-filled `created_at`, `decimal:2` casts), plus the `AttendancePayrollActionGrant::MANAGE_SALARY_STRUCTURE` constant.
- **Schema tests:** written, not run (PAY-M1a-T), covering scenarios 6, 7 and 10, each check constraint, the composite foreign keys, DQ-1 boundaries, DQ-2 as amended (13.2), DQ-3, and the deferred earning check forced IMMEDIATE inside a savepoint.
- **Verification in PAY-M1a:** `php -l`, Pint on new files only, and `migrate --pretend --path=…` (syntax and order only). **No database is migrated.**

**Readiness checklist**

| Item | State |
|---|---|
| Product Owner confirmation of the decisions in 13.1 | **Outstanding.** All rows Pending |
| Schema decisions (DQ-1, DQ-2 as amended, DQ-3) | Designed; waiting for confirmation |
| Database prerequisites in the test database (`btree_gist`, episode unique key, grant CHECK from `2026_11_18_120000`) | Present (checked read-only at PAY-M0A/M0B) |
| Code or tests pinning the grant-key list | None found |
| Precedent for a deferred constraint trigger and IMMEDIATE testing | Exists (leave module) |
| Test execution | Deferred to the separate migration-and-test gate (PAY-M1a-T) |
| Dev and UAT databases | Not involved; `btree_gist` there not checked (DQ-6, separate) |
| Blocking technical dependency | **None**, once 13.1 is confirmed |

**Recommendation:** once the Product Owner confirms the rows in 13.1, authorize **PAY-M1a** exactly as described in this section. Until then, PAY-M1 implementation remains **NOT AUTHORIZED**.

## 14. PAY-M0D: Product Owner approvals recorded (2026-11-19)

**The Product Owner explicitly approved, on 2026-11-19:**
- PAY-Q2 to PAY-Q10;
- PAY-Q3a, PAY-Q3b and PAY-Q3c;
- DQ-1 to DQ-5, **including DQ-2 as amended**;
- and reconfirmed the limited Phase 1 scope PAY-M1 to PAY-M6 approved on 2026-11-18 (section 8).

**Explicitly not authorized:**
- PAY-M1a source-code implementation;
- PAY-M1a-T, migrating the test database and running the tests;
- any other payroll implementation work.

**Approving a policy or design is not permission to implement.** Sections 1–13 are kept as the history of how each decision was reached; the earlier "Pending" and "Under Review" markers there describe the state at the time. Where this section and earlier text differ, **this section and the status table at the top apply**.

### 14.1 Approved decisions

| ID | Approved decision (as recommended in sections 12.1, 12.2 and 13.1; DQ-1 and DQ-2 as amended in 13.1 and 13.2) |
|---|---|
| PAY-Q2 | Proration basis set per company, `calendar_days` (default) or `fixed_30`. A full month with no unpaid days pays exactly the monthly amount, capped. Payroll periods are calendar months; partial periods only through proration. Joining and leaving prorated from employment episode dates. Working-day basis deferred |
| **PAY-Q3** | **An unresolved incomplete day requires an HR decision before payroll finalization. An unresolved missing punch is never treated automatically as approved unpaid absence.** Weekly offs and holidays are paid. Approved paid leave is paid once leave types have a paid flag. An approved attendance correction follows its corrected status. *(Replaces the "A = unpaid" default in section 3 and the PAY-Q3 recommendation in section 9.)* |
| PAY-Q3a | A full no-show (class `incomplete` with no punches) also needs an HR decision |
| PAY-Q3b | New grant `dispose_incomplete_attendance`, added in the milestone that creates the decision table (PAY-M3), not PAY-M1a |
| PAY-Q3c | Whoever records a decision in a run can't approve that run |
| PAY-Q4 | No late-time deduction in Phase 1; reported only |
| PAY-Q5 | `numeric(14,2)`; exact-decimal calculation (no floats); lines rounded half-up to 2 decimals; net rounding a company option (default none), shown as a separate adjustment line |
| PAY-Q6 | October 1–14 kept for proration UAT; a synthetic full-month attendance period prepared through its own gate before PAY-M3 UAT |
| PAY-Q7 | Components defined by each company; earnings fixed or prorated; deductions fixed only; no absence-deduction component |
| **PAY-Q8** | **Independent payroll approval:** grants `manage_salary_structure`, `calculate_payroll`, `approve_payroll_run` (plus Q3b); **approver ≠ calculator, enforced**; grants never assigned automatically |
| **PAY-Q9** | **Salary confidentiality:** employees see only their own finalized payslip. Salary structure, register and salary audit history are visible only to holders of the relevant grant in that company. No salary data in any general audit view, logs or error messages |
| PAY-Q10 | Synthetic salary data only in test and UAT; backups containing salary data treated as sensitive; nothing sent to external providers |
| DQ-1 | Half-open ranges in the database (`effective_to` exclusive, with a column comment). The API and UI use explicit names: `effective_from_inclusive` and `effective_until_inclusive`, never the raw exclusive date |
| **DQ-2 (amended)** | Only the latest non-voided, never-used version can be voided, with a reason, and it is audited. **Voiding must never automatically reactivate an older assignment.** The previous version stays closed. Restoring a salary needs an **explicit, audited** replacement or reactivation as a new version. The database never allows reopening or un-voiding a version |
| DQ-3 | Assignments are linked to `employment_episode_id` with dates within the episode; a rehire starts a new chain |
| DQ-4 | One grant, `manage_salary_structure`, for reading and writing salary structure in PAY-M1 |
| DQ-5 | Minimal UI as a separate PAY-M1c gate |
| PAY-M1a-T | A separate future gate: backup, migrate `proedge_new_hrms_test` once, then run the PAY-M1a tests once |

### 14.2 Authorization status after this gate

| Work | Status |
|---|---|
| PAY-M1a source code (migration, models, schema tests) | **ON HOLD — NOT AUTHORIZED** |
| PAY-M1a-T (migrate the test database, run tests) | **Separate future gate — NOT AUTHORIZED** |
| PAY-M1b, M1c, M1d, M1e, PAY-M2 to M6 | **NOT AUTHORIZED** |
| Dev, UAT and production databases | **No access authorized** |

## 15. PAY-M1a design baseline (frozen 2026-11-19; implementation not authorized)

This baseline puts sections 10, 12 and 13 together under the approved decisions in section 14. Changing it needs a new Product Owner decision.

### 15.1 Tables

| Table | Purpose | Key rules |
|---|---|---|
| `pay_components` | Each company's earning and deduction catalogue (PAY-Q7) | `code` matching `^[A-Z][A-Z0-9_]{1,29}$`, unique per company; `kind` is `earning` \| `deduction`; `calculation` is `fixed_monthly` \| `prorated_by_payable_days`; a deduction must be `fixed_monthly`; `code`, `kind`, `calculation` and `company_id` frozen; one-way deactivation |
| `employee_salary_assignments` | Versioned salary per employee with effective dates (DQ-1, DQ-2, DQ-3) | company-scoped composite foreign key to `employment_episodes (company_id, employee_id, id)`; `version` ≥ 1, unique per employee; `effective_from` inclusive and `effective_to` exclusive (column comment); `currency = 'BDT'`; `source` is `manual` \| `uat_fixture` \| `migration`; reason required; closing fields and void fields each all-or-nothing |
| `employee_salary_assignment_lines` | Monthly amount per component for one version | `monthly_amount numeric(14,2) >= 0`; unique `(salary_assignment_id, pay_component_id)`; company-scoped foreign keys to the assignment and the component |

### 15.2 Rules

- **Link to employment episode (DQ-3):**
  - assignment dates fall within the episode (`effective_from >= joining_date`, not after `last_working_date`), checked by the guard trigger at insert;
  - version numbers continue per employee;
  - `previous_assignment_id` stays within one episode;
  - a rehire starts a new chain.
- **Effective dates:**
  - no backdating before the latest non-voided version's start (arrears deferred);
  - open-ended until replaced;
  - not closed when employment ends;
  - lookup is `effective_from <= d AND (effective_to IS NULL OR d < effective_to)`, ignoring voided rows.
- **PostgreSQL exclusion constraint:** `EXCLUDE USING gist (company_id WITH =, employee_id WITH =, daterange(effective_from, effective_to, '[)') WITH &&) WHERE (voided_at IS NULL)`. It needs `btree_gist`; the migration **checks** that it is installed and does not create it.
- **History that can't be changed:**
  - **assignments:** an insert must be open; the only updates allowed are (a) closing an open, non-voided row (`effective_to`, `closed_at`, `closed_by_user_id` only) and (b) voiding the latest non-voided, unused row (three void columns only); never reopening, un-voiding, deleting or TRUNCATE;
  - **lines:** insert only in the transaction that created their assignment; no update, delete or TRUNCATE;
  - **components:** frozen columns as above; no delete or TRUNCATE.
- **Explicit replacement after voiding (DQ-2 as amended):** the previous version stays closed and the employee has no active assignment from the voided start date. Only an explicit new version (a replacement, or a reactivation copying earlier amounts, audited as `salary_assignment_reactivated`) restores salary. **Nothing reactivates automatically.**
- **Deferred earning-line check:** the constraint trigger `employee_salary_assignments_has_earning` (`AFTER INSERT … DEFERRABLE INITIALLY DEFERRED`, SQLSTATE `23514`) requires at least one earning line at commit. It follows the leave-module precedent (`leave_requests_effects_check`). The service forces it with `SET CONSTRAINTS … IMMEDIATE` before its transaction ends; tests force it inside a savepoint.
- **Confidentiality and grants (PAY-Q8, PAY-Q9, DQ-4):**
  - `manage_salary_structure` is needed for every salary read and write;
  - it is added to `AttendancePayrollActionGrant::ACTIONS` and the grant CHECK, keeping all 10 existing keys, and is never assigned automatically;
  - there is no general audit browsing endpoint for salary subjects;
  - amounts stay out of logs and error messages;
  - backups are sensitive.
- **Money representation (PAY-Q5):**
  - `numeric(14,2)` in PostgreSQL;
  - `decimal:2` model casts (strings);
  - the API sends and receives amounts as strings matching `^\d{1,12}(\.\d{1,2})?$`;
  - no PHP floats; `brick/math` or `bcmath` for any arithmetic.

### 15.3 Must be proven during implementation: the "same transaction" check on lines

The earlier design (sections 10.3 and 13.3) let a line be inserted only when its assignment's `created_at = now()`, because `now()` is the transaction start time. **Equal timestamps don't prove the same transaction.**
- Two transactions can start at the same instant.
- A client can supply `created_at` explicitly, overriding the column default.
- A Laravel model that writes `created_at` from PHP time would never match, and valid inserts would be refused.

**Proposed for implementation, to be proven before relying on it:**
- Record the creating transaction on the assignment: a column `created_xact_id xid8`, set by a `BEFORE INSERT` trigger to `pg_current_xact_id()` regardless of any supplied value.
- In the line guard, require that the parent's `created_xact_id = pg_current_xact_id()`.
- Set `created_at` with a `BEFORE INSERT` trigger as well (`now()`), so clients can't supply it, and turn off Laravel timestamps on these models.

**Things that must be tested**, because the mechanism isn't proven in this codebase yet:
- that `pg_current_xact_id()` returns the **top-level** transaction ID inside savepoints and nested `DB::transaction`, so lines added in a savepoint are accepted;
- that a line inserted in a later transaction is refused;
- that inserting through `DatabaseTransactions` tests behaves the same as a committed service transaction;
- **restore:** `pg_dump` custom format creates triggers after loading data, so a full restore is unaffected. A **data-only** restore would trip the guards unless it uses `--disable-triggers`, and that has to be documented in the restore procedure.

If any of these fail, the fallback is to enforce "lines only at creation" in the service and keep the delete and update guards in the database, recorded as a residual risk. **No claim is made that timestamp equality proves transaction identity.**

### 15.4 What PAY-M1a includes (unchanged from 13.4; implementation not authorized)

| Area | Included | Excluded |
|---|---|---|
| Migration | one file (proposed `2026_11_19_090000_create_payroll_salary_structure.php`, after `2026_11_18_120000`): three tables, checks, keys, column comments, the exclusion constraint, guard functions and row and TRUNCATE triggers, the transaction check on lines (15.3), the deferred earning check, the grant CHECK replacement adding `manage_salary_structure`, the `btree_gist` presence check, a `down()` that throws | running it against any database |
| Models | `PayComponent`, `EmployeeSalaryAssignment`, `EmployeeSalaryAssignmentLine` (no Laravel timestamps where the database sets them; `decimal:2` casts; relations); `AttendancePayrollActionGrant::MANAGE_SALARY_STRUCTURE` | services, controllers, requests, audit wiring (PAY-M1b) |
| Tests | `tests/Feature/PayrollSalaryStructureSchemaTest.php`, written but **not run** until PAY-M1a-T: constraints, cross-company foreign keys, DQ-1 boundaries, DQ-2 as amended, DQ-3, the deferred earning check (forced IMMEDIATE in a savepoint), the transaction check on lines (15.3), the grant CHECK keys | API and UI tests |
| Checks | `php -l`; Pint on new files only; `migrate --pretend --path=…` (syntax and order only) | full test suite; any database migration |
| Other | — | UI, calculation, HR-decision table, salary data, grant assignment, dev and UAT databases, Git |

### 15.5 Technical risks still open
1. The "same transaction" check on lines (15.3) has to be proven at implementation, and the data-only restore procedure documented.
2. `btree_gist` hasn't been checked in the dev and UAT databases (DQ-6, separate read-only approval).
3. Replacing the grant CHECK briefly locks the grants table (`lock_timeout` 5 s fails fast).
4. Dev and UAT databases are behind the test database on migrations `2026_11_17` and `2026_11_18`.
5. The payroll-side HR decision table (PAY-Q3) and the leave-type paid flag are needed before PAY-M3 and PAY-M2 respectively.

### 15.6 Next gate (proposed, not executed)
**Gate PAY-M1a: source-code implementation only**, within 15.4.
- Back up the files it touches (`app/Models/AttendancePayrollActionGrant.php` is the only existing file it changes).
- Create the migration, three models and the schema test file.
- Run `php -l`, Pint on new files and `migrate --pretend`.
- No database changes and no test execution.
- Then **Gate PAY-M1a-T** separately: backup, migrate the test database once, run the schema tests once.

## 16. PAY-M0F design amendment: declared line count (2026-11-19)

**What this is:** a Product Owner design-review direction (Gate PAY-M0F) to adopt **Option D, declared line count**, as the preferred PAY-M1a design. It replaces the transaction-ID guard proposed in section 15.3, based on the read-only feasibility review at Gate PAY-M0E.

**What stays the same:** sections 1–15 are kept as written. All approved policies and design decisions in section 14 are unchanged, including **DQ-2 as amended** (no automatic reactivation). **PAY-M1a remains ON HOLD — NOT AUTHORIZED. PAY-M1a-T remains NOT AUTHORIZED.**

### 16.1 Why the transaction-ID guard was rejected
The section 15.3 proposal stored `pg_current_xact_id()` on the assignment and allowed line inserts only in a transaction with the same ID.
- **It depends on database internals.** It ties business data to PostgreSQL's internal transaction counter, which nothing else in this codebase uses and future maintainers would find unclear.
- **It has a loophole after dump and restore.** Stored transaction IDs only mean something inside the server that produced them. After restoring into a different server, a stored ID could later match a new transaction there, and a late line insert would then be accepted. `pg_upgrade` keeps IDs consistent; dump-and-restore and logical replication don't.
- **It wasn't proven.** Its behaviour inside savepoints is documented but couldn't be observed read-only, because a read-only transaction never receives an ID.
- **A simpler, declared rule exists** (Option D). It meets the same requirement using only data in the rows, and follows the guard-trigger and deferred-check patterns the codebase already uses (`employment_assignments`, `leave_requests_effects_check`).

### 16.2 The Option D design
1. **Declared count** on `employee_salary_assignments`: `line_count integer NOT NULL CHECK (line_count >= 1)`. The service sets it from the lines it is about to insert. The assignment guard trigger makes it **unchangeable**.
2. **Lock the parent before inserting a line.** The `BEFORE INSERT` guard on `employee_salary_assignment_lines` runs `SELECT line_count FROM employee_salary_assignments WHERE company_id = NEW.company_id AND id = NEW.salary_assignment_id FOR UPDATE`, then counts the existing lines for that assignment.
3. **No insert past the count.** If existing lines ≥ `line_count`, the insert is refused (`P0001`).
4. **Lines can't change:** no update, delete or TRUNCATE (row and statement triggers). `created_at` is set by the database and used for audit only, never as a security check.
5. **Deferred check at commit:** the constraint trigger `employee_salary_assignments_has_earning` (`AFTER INSERT ON employee_salary_assignments DEFERRABLE INITIALLY DEFERRED FOR EACH ROW`) raises `23514` unless the assignment has **exactly** `line_count` lines and **at least one** line whose component has `kind = 'earning'`. The service forces it early with `SET CONSTRAINTS employee_salary_assignments_has_earning IMMEDIATE`, then `DEFERRED`, inside its transaction, following `LeaveRequestRegistry::guarded()`.
6. **Explicit replacement after voiding (DQ-2 as amended, unchanged):**
   - voiding sets only the three void columns;
   - the previous version stays closed;
   - nothing reactivates automatically;
   - restoring salary needs an explicit, audited replacement or reactivation as a new version, with its own `line_count` and lines;
   - the guard never allows reopening or un-voiding.
7. **Dump and restore:** see 16.3, point 6.
8. **Tests required:** see 16.4.

### 16.3 Technical validation of the trigger sequence (analysis only; no database writes)
This is based on PostgreSQL's documented behaviour and the existing code. A point marked **PAY-M1a-T** must be proven by tests before anyone relies on it.

| # | Question | Analysis | Status |
|---|---|---|---|
| 1 | Does the deferred check fire for an assignment with **zero** lines? | The constraint trigger is `AFTER INSERT` on **assignments**. Its event is queued for every inserted assignment row, whether or not lines exist, and runs at commit or when forced IMMEDIATE. An assignment with zero lines therefore fails (`23514`). **Exceptions:** events queued inside a savepoint that is later rolled back are discarded along with the row, which is correct. Privileged bypasses (`session_replication_role = replica`, `ALTER TABLE … DISABLE TRIGGER`) switch off every trigger guarantee and are outside the application's control | Expected by design; **needs PAY-M1a-T** (zero-line assignment forced IMMEDIATE → `23514`) |
| 2 | Does locking the parent row stop concurrent over-insertion? | Line inserters for the same assignment are serialised by `FOR UPDATE`. In READ COMMITTED (Laravel's default), the count after the lock sees lines committed by the previous holder. **While the creating transaction is open,** its assignment is invisible to other sessions, so their inserts fail the foreign key check instead of racing. **After commit,** the deferred check guarantees exactly `line_count` lines, so every later insert fails the count however inserts interleave. The lock is a second safeguard on top of the count | Expected by design; **cross-session concurrency needs PAY-M1a-T** (see the note below the table) |
| 3 | Does a failed deferred check roll back the whole attempt? | A deferred-check error at commit aborts the transaction. Everything in it rolls back: the new assignment, its lines, the closing of the previous version, and the audit events, as long as the service writes audit inside the same transaction, as `EmployeeAuditTrail` usage does elsewhere. When forced IMMEDIATE inside `DB::transaction`, the error is thrown in the callback and Laravel rolls back | Expected by design; **needs PAY-M1a-T** (after a failure, assignment, lines, closing and audit counts are all unchanged) |
| 4 | Can a later transaction add lines to a complete assignment? | No. A committed assignment has exactly `line_count` lines (point 1). Lines can't be deleted, so the count can't drop. `line_count` can't change. Voiding doesn't touch lines. So any later insert fails the count check, **whatever transaction it runs in** | Expected by design; **needs PAY-M1a-T** (an extra line after a completed, forced check is refused with `P0001`) |
| 5 | Can tests force the deferred check before rolling back? | Yes. `SET CONSTRAINTS employee_salary_assignments_has_earning IMMEDIATE` fires the queued events immediately inside the `DatabaseTransactions` test transaction. Precedent: `LeaveRequestTest.php:221`, which wraps the statement in a closure expecting `23514` and resets to `DEFERRED` afterwards. The expected failure runs inside a savepoint (nested transaction) so the outer test transaction survives | Established pattern; still to be run in PAY-M1a-T |
| 6 | Does a restored database keep the guarantees? | **Full custom-format restore** (`pg_restore` into an empty database): data loads before triggers and constraints are created, so no guard trips. CHECK, foreign key, unique and exclusion constraints **re-check** existing rows when created. **Constraint triggers do not re-check existing rows**, so the line-count and earning rules on restored data depend on the source having been valid. A read-only check after restore is needed: every assignment has exactly `line_count` lines and at least one earning. After restore the guards protect all new writes. **Data-only restore** must use `--disable-triggers` (superuser), because otherwise the guards would refuse closed rows, could overwrite restored `created_at` values, and, without `--single-transaction`, the deferred check would fail. **pg_upgrade** keeps everything | Behaviour by design; **the post-restore check query and the restore procedure need PAY-M1a-T** (or a later restore drill) |

**Note on testing concurrency.** `DatabaseTransactions` tests never commit and can't see another session's uncommitted rows. So a true two-session race between committed transactions can't be shown inside the normal test harness.
- Running it needs **committed** synthetic rows. The no-delete and no-TRUNCATE guards then make those rows **permanent** in that database.
- Options for the Product Owner at PAY-M1a-T:
  - (a) accept the single-transaction proofs (points 1, 4, 5) plus the documented locking behaviour;
  - (b) run a committed two-session test in a **throwaway database restored from a verified backup**, with separate approval;
  - (c) accept permanent, clearly labelled synthetic test rows in `proedge_new_hrms_test`, which is not recommended.

### 16.4 Tests required in PAY-M1a-T (Option D)
1. A zero-line assignment, check forced IMMEDIATE in a savepoint: `23514`.
2. An assignment declaring 3 lines with only 2 inserted, forced: `23514`.
3. An assignment with only deduction lines, forced: `23514`.
4. An assignment with exactly `line_count` lines including an earning: passes. Then one extra line: refused, `P0001`.
5. Lines inserted inside a nested savepoint of the creating transaction: accepted. The savepoint rolled back removes them, and the forced check then fails if the count isn't met.
6. Changing `line_count`, or updating, deleting or truncating a line: refused (`P0001`).
7. The parent lock: in the creating transaction, inserting lines takes the `FOR UPDATE` lock without self-deadlock; voiding or closing the parent in the same transaction still works.
8. Rollback completeness after a failed check: assignment, lines, closing of the previous version and audit counts all unchanged.
9. Voiding (DQ-2 as amended): the previous version stays closed. A replacement with its own `line_count` on the same start date is accepted. A reactivation copying the earlier amounts is a new version with a reason. Reopening and un-voiding are refused.
10. Cross-session concurrency and the restore check (16.3, points 2 and 6): **only with separate approval**, using option (a), (b) or (c) above.

### 16.5 Remaining technical risks
1. **Privileged bypass:** a superuser or the table owner can disable triggers or use `session_replication_role = replica`. Every trigger guarantee depends on database access control, which is outside this design.
2. **Not re-checked after restore:** constraint triggers don't re-check existing rows. A post-restore check query and a documented restore procedure are needed.
3. **Proving concurrency:** two committed sessions can't be tested without permanent rows or a throwaway database (16.3).
4. **A wrong `line_count`:** the service must set it from the lines it inserts. A mismatch fails at commit, so it can't be exploited to add lines later.
5. **Carried over from 15.5:**
   - `btree_gist` not checked in the dev and UAT databases;
   - a brief exclusive lock while replacing the grant CHECK;
   - the dev and UAT databases two migrations behind;
   - the HR-decision table and the leave-type paid flag still to come.

### 16.6 Effect on the PAY-M1a baseline (section 15)
- Section 15.3's transaction-ID mechanism is **replaced** by 16.2.
- In sections 15.2 and 15.4, read "the transaction check on lines (15.3)" as "**the declared line-count guard (16.2)**".
- Section 15.4's included and excluded lists are otherwise unchanged.

**Authorization:**
- PAY-M1a source implementation: **ON HOLD — NOT AUTHORIZED**.
- PAY-M1a-T (migration and tests): **NOT AUTHORIZED**.

## 17. PAY-M0G: concurrency test strategy, restore and security acceptance, PAY-M1a readiness (2026-11-19)

**Status:**
- The PAY-M1a design is approved, including Option D (section 16).
- PAY-M1a source implementation: **ON HOLD — NOT AUTHORIZED**.
- PAY-M1a-T: **NOT AUTHORIZED**.
- **No database has been created, and none may be created during PAY-M0G.** Sections 1–16 are kept as written.

### 17.1 Recommended concurrency strategy: Option B (temporary, isolated database)
**Recommended, not authorized:** a true two-session concurrency test runs in a **temporary, isolated PostgreSQL database**. It needs its own separate authorization, given after PAY-M1a is implemented and the PAY-M1a-T migration gate is approved. No synthetic concurrency rows may be committed to `proedge_new_hrms_test`.

**Isolation and naming**
- **Name:** `proedge_new_hrms_conc_<yyyymmdd>_<hhmmss>`, for example `proedge_new_hrms_conc_20261120_101500`. Never reuse an existing name. Never use `proedge_new_hrms`, `proedge_new_hrms_test`, `proedge_new_hrms_uat`, `proedge_new_hrms_backup_verify` or `proedge_new_hrms_restore_verify_*`.
- **Location:** the same local server (127.0.0.1:5432) only. Never a remote host.
- **Not run through the application server:** the existing `LocalTestDatabaseGuard` accepts **only** `proedge_new_hrms_test`. The test therefore runs as a **standalone script**, kept in the scratchpad and not in the repository, that:
  - connects only to a database whose name matches `^proedge_new_hrms_conc_\d{8}_\d{6}$` and whose server address starts with 127.0.0.1;
  - refuses anything else;
  - passes the password only to child processes and never prints it.
- **Any change to `LocalTestDatabaseGuard` is out of scope** and would need its own approval.

**Setting up the temporary database**
1. `CREATE DATABASE` with the name above, from `template0`.
2. Restore the **latest verified backup** of `proedge_new_hrms_test` (custom format). At the time of writing that is the pre-intake backup from Gate 6B-4M (SHA-256 `96fddf93…4367`). The SHA-256 is checked again immediately before restoring.
3. Apply **only** the PAY-M1a migration to the temporary database, using an explicit `--database` connection or a direct SQL run of that one migration. Record its batch.
4. Create the synthetic fixture **inside the temporary database only**: one synthetic company, two employees with episodes, three pay components (two earnings, one deduction).

**Two-session sequence** (two separate PostgreSQL connections, S1 and S2; each statement with `lock_timeout = '5s'` and `statement_timeout = '30s'`)

| Step | S1 | S2 | Expected |
|---|---|---|---|
| C1 | BEGIN; create assignment A (`line_count = 2`) with 2 lines (1 earning); COMMIT | — | committed; A has exactly 2 lines |
| C2 | BEGIN; insert a 3rd line for A | — | refused `P0001` (count reached); S1 now holds A's row lock until ROLLBACK |
| C3 | (still open after C2) | BEGIN; insert a line for A | **S2 waits** on A's row lock (shown in `pg_locks` and `pg_stat_activity.wait_event_type = 'Lock'`) |
| C4 | ROLLBACK | (continues) | S2 gets the lock, counts 2 = `line_count`, refused `P0001`; ROLLBACK |
| C5 | BEGIN; create assignment B (`line_count = 2`) with 1 line; keep open | — | B uncommitted, invisible to S2 |
| C6 | — | BEGIN; insert a line for B | refused: foreign key violation `23503`, because B isn't visible to S2; ROLLBACK. Any other result is recorded as a finding |
| C7 | COMMIT (B has 1 of 2 lines) | — | deferred check fails `23514`; the whole transaction rolls back; B and its line don't exist afterwards (checked from S2) |
| C8 | BEGIN; create version 1 for employee E2; keep open | BEGIN; create version 1 for E2 | S2 waits on the employee row lock or the unique and exclusion index; after S1 COMMITs, S2 is refused (`23505` unique version, or `23P01` overlap); ROLLBACK |
| C9 | BEGIN; void the latest version of E1; COMMIT | — | the previous version stays closed (`effective_to` unchanged); there is no active assignment from the voided start date |

**Expected locking and refusals:** C2 and C4 `P0001`; C3 waits; C6 `23503`; C7 `23514` with complete rollback; C8 waits then `23505` or `23P01`; C9 no reactivation. Each actual SQLSTATE, the wait observed and the timings are recorded.

**Cleanup**
1. After the evidence is captured, list the databases.
2. Confirm the exact target name matches the `proedge_new_hrms_conc_…` pattern and is the one created in this run.
3. Run `DROP DATABASE <that name>` once, then confirm it is gone.
4. Delete the scratchpad script copies that hold connection settings.

The drop needs explicit approval inside the authorizing gate. No other database is ever dropped.

**When something fails**
- If any step gives an unexpected SQLSTATE, a hang past the timeouts, or a setup failure: **stop**, record it, and **keep** the temporary database for inspection without dropping it. Report it and wait for a decision.
- If `CREATE DATABASE` or the restore fails: stop; nothing is retried automatically.
- At no point may the main test database, dev, UAT or production be touched. The main test database's baseline hashes are checked before and after to prove this.

**Evidence to keep**
- The backup filename and SHA-256 used.
- The temporary database's name and creation time.
- The list of migrations applied to it.
- For each step C1–C9: the statement, the expected and actual SQLSTATE, and lock-wait observations (`pg_locks` and `pg_stat_activity` snapshots).
- Rollback confirmation for C7.
- Proof of the drop.
- The main test database's baseline unchanged before and after.

### 17.2 Integrity checks after a restore (acceptance criteria)
Every query must return **zero rows**. They run read-only after any restore, and as part of PAY-M1a-T.

```sql
-- R1 exact line count
SELECT a.id FROM employee_salary_assignments a
LEFT JOIN employee_salary_assignment_lines l ON l.company_id = a.company_id AND l.salary_assignment_id = a.id
GROUP BY a.id, a.line_count HAVING count(l.id) <> a.line_count;

-- R2 at least one earning
SELECT a.id FROM employee_salary_assignments a
WHERE NOT EXISTS (SELECT 1 FROM employee_salary_assignment_lines l JOIN pay_components c ON c.company_id = l.company_id AND c.id = l.pay_component_id
                  WHERE l.company_id = a.company_id AND l.salary_assignment_id = a.id AND c.kind = 'earning');

-- R3 no overlapping non-voided versions
SELECT x.id, y.id FROM employee_salary_assignments x JOIN employee_salary_assignments y
  ON y.company_id = x.company_id AND y.employee_id = x.employee_id AND y.id > x.id
 AND x.voided_at IS NULL AND y.voided_at IS NULL
 AND daterange(x.effective_from, x.effective_to, '[)') && daterange(y.effective_from, y.effective_to, '[)');

-- R4 version history: contiguous version numbers per employee
SELECT employee_id FROM employee_salary_assignments GROUP BY company_id, employee_id HAVING max(version) <> count(*);

-- R5 at most one open, non-voided version per employee
SELECT company_id, employee_id FROM employee_salary_assignments WHERE effective_to IS NULL AND voided_at IS NULL
GROUP BY company_id, employee_id HAVING count(*) > 1;

-- R6 previous link stays in the same employee and episode, with a lower version
SELECT a.id FROM employee_salary_assignments a JOIN employee_salary_assignments p ON p.company_id = a.company_id AND p.id = a.previous_assignment_id
WHERE p.employee_id <> a.employee_id OR p.employment_episode_id <> a.employment_episode_id OR p.version >= a.version;

-- R7 closing and voiding fields complete or empty; void reason not blank
SELECT id FROM employee_salary_assignments
WHERE (effective_to IS NULL) <> (closed_at IS NULL) OR (closed_at IS NULL) <> (closed_by_user_id IS NULL)
   OR (voided_at IS NULL) <> (voided_by_user_id IS NULL) OR (voided_at IS NULL) <> (void_reason IS NULL);

-- R8 dates inside the employment episode
SELECT a.id FROM employee_salary_assignments a JOIN employment_episodes e ON e.company_id = a.company_id AND e.employee_id = a.employee_id AND e.id = a.employment_episode_id
WHERE a.effective_from < e.joining_date OR (e.last_working_date IS NOT NULL AND a.effective_from > e.last_working_date);

-- R9 lines and components in the same company; deductions are fixed
SELECT l.id FROM employee_salary_assignment_lines l JOIN pay_components c ON c.id = l.pay_component_id
WHERE c.company_id <> l.company_id OR (c.kind = 'deduction' AND c.calculation <> 'fixed_monthly');
```

**Triggers and constraints are present** (each must match its expected value):
- `pg_trigger` (not internal, `tgenabled = 'O'`) contains:
  - the row and TRUNCATE guards on all three tables;
  - the line-count guard on the lines;
  - `employee_salary_assignments_has_earning`, with `tgdeferrable = true` and `tginitdeferred = true`.
- `pg_constraint` contains:
  - the exclusion constraint (`contype = 'x'`) on assignments, with the `voided_at IS NULL` predicate;
  - the `line_count >= 1` check;
  - the money, kind, calculation, code, interval and void and close checks;
  - all company-scoped foreign keys;
  - the unique keys `(company_id, code)`, `(company_id, employee_id, version)` and `(salary_assignment_id, pay_component_id)`.
- `btree_gist` is installed.
- `attendance_payroll_action_grants_action_chk` holds exactly the 10 existing keys plus `manage_salary_structure`.
- The migrations table shows the PAY-M1a migration once.

### 17.3 Database role privileges (finding and acceptance criterion)
**Finding (read-only, `proedge_new_hrms_test`, 2026-11-19):** the role the application connects as in the local test environment has `rolsuper`, `rolcreatedb`, `rolcreaterole`, `rolreplication` and `rolbypassrls` all **true**. It owns **all 57** public tables and the database. The role name isn't recorded here.

**What that means:** a superuser that owns the tables can:
- `ALTER TABLE … DISABLE TRIGGER`;
- set `session_replication_role = replica`;
- `DROP` or replace guard functions;
- read every row, including salary.

So **none** of the database guards (no edits, line count, deferred earning check, exclusion constraint) protect anything against code or a person using this role. The guards still protect against application bugs and mistakes made through normal SQL, but not against deliberate bypass.

**Acceptance criterion** (before any environment holds real salary data; required by PAY-Q10):
- The application runs as a **non-superuser** role that **does not own** the payroll tables. It has only SELECT, INSERT, plus UPDATE on the columns the guards allow, and no DELETE or TRUNCATE.
- Migrations run as a separate owner role.
- The role has no `BYPASSRLS` or `REPLICATION` and cannot change `session_replication_role`.
- Check queries: `pg_roles` attributes for the application role; `pg_tables.tableowner` ≠ application role for the payroll tables; `has_table_privilege(app_role, 'employee_salary_assignment_lines', 'DELETE') = false`.
- **Not required for the local synthetic test environment.** It is recorded as a **release blocker** for dev, UAT and production payroll. Setting up these roles is a separate, approved infrastructure change.

### 17.4 Final PAY-M1a checklist (source only; implementation NOT AUTHORIZED)

| # | Item | Content | Check |
|---|---|---|---|
| 1 | **One migration file** | `database/migrations/2026_11_19_090000_create_payroll_salary_structure.php` (or the next timestamp after `2026_11_18_120000`). Raw SQL through `DB::unprepared`; `SET LOCAL lock_timeout '5s'` and `statement_timeout '60s'`; `btree_gist` presence check (fails clearly, never `CREATE EXTENSION`); the three tables with every check, unique key and company-scoped foreign key (sections 10.3, 15.1); `line_count` (16.2); column comments for inclusive and exclusive dates (DQ-1); the exclusion constraint with `WHERE voided_at IS NULL`; guard functions with row and TRUNCATE triggers (closing and voiding only; never reopening or un-voiding; episode date checks; locked line-count guard; lines unchangeable; `created_at` set by the database); the deferred constraint trigger `employee_salary_assignments_has_earning`; the grant CHECK replacement keeping 10 keys and adding `manage_salary_structure`; `down()` throws | `php -l`; Pint; `migrate --pretend --path=…` (syntax and order only; pretend skips `unprepared` SQL) |
| 2 | **Three models** | `app/Models/PayComponent.php`, `EmployeeSalaryAssignment.php`, `EmployeeSalaryAssignmentLine.php`: constants, fillable fields (excluding anything the database or guards set), casts (`monthly_amount` as `decimal:2`, dates), relations, no Laravel timestamps where the database sets them, `HasCanonicalUlid` as in existing models | `php -l`; Pint |
| 3 | **One grant constant** | `AttendancePayrollActionGrant::MANAGE_SALARY_STRUCTURE = 'manage_salary_structure'`, added to `ACTIONS` (the only existing file changed; backed up first) | `php -l`; Pint |
| 4 | **Targeted database tests** | `tests/Feature/PayrollSalaryStructureSchemaTest.php` extending `EmployeeDatabaseTestCase`: the ten Option D tests (16.4, items 1–9; item 10 is covered by 17.1), the constraint tests, R1–R9 as assertions on synthetic rows, trigger and constraint presence (17.2). **Written only, not run**, until PAY-M1a-T | `php -l`; Pint |
| 5 | **Static checks only** | `php -l` on the five files; Pint `--test` on the new files; `migrate --pretend --path=<new migration>` | outputs recorded |
| — | **Not included** | no migration run; no test run; no database writes; no API, UI, services or audit wiring; no fixture data; no grant assignment; no dev, UAT or production access; no Git | — |

### 17.5 Approvals still needed
1. **PAY-M1a source implementation** (17.4): currently **ON HOLD — NOT AUTHORIZED**.
2. **PAY-M1a-T**: backup, migrate `proedge_new_hrms_test` once, run the schema tests once (single-transaction proofs and R1–R9): **NOT AUTHORIZED**.
3. **Concurrency gate (Option B, 17.1)**: create the temporary database, restore, migrate it, run C1–C9, then drop it: **NOT AUTHORIZED**. This includes approval of the drop.
4. **Least-privilege database roles (17.3)**: a separate infrastructure decision, and a release blocker before any real salary data.
5. **DQ-6**: a read-only `btree_gist` check in the dev and UAT databases: **NOT AUTHORIZED**.

## 18. PAY-M1b-0: milestone reconciliation and payroll architecture decision register (2026-11-19)

This section is append-only. Sections 1–17 are kept as written, including entries that described PAY-M1a as **ON HOLD**. Those were accurate when written.

### 18.1 Status reconciliation (supersedes the PAY-M1a hold)
The **ON HOLD — NOT AUTHORIZED** status for PAY-M1a, in the status table at the top and in sections 14.2, 15, 16 and 17, was **superseded** by later separately authorized gates, all dated 2026-11-19:
- PAY-M1a (source);
- PAY-M1a-F1 (removal of the `source = 'migration'` bypass);
- PAY-M1a-T and PAY-M1a-T-F1 (test-database validation).

Where any earlier status differs, this section applies.

### 18.2 PAY-M1a completion checkpoint (results recorded at those gates; nothing was re-run for this section)
- **Source:** complete. Migration `2026_11_19_090000_create_payroll_salary_structure.php`; models `PayComponent`, `EmployeeSalaryAssignment` and `EmployeeSalaryAssignmentLine`; grant key `manage_salary_structure`; schema test file `PayrollSalaryStructureSchemaTest`.
- **PAY-M1a-F1:** removed the `source = 'migration'` exception, so no source value lets a new salary version start closed.
- **PAY-M1a-T: CLOSED / PASSED** on PostgreSQL `proedge_new_hrms_test`:
  - the migration was applied once, batch 28;
  - R1–R9 integrity checks: zero violations.
- **Tests:**
  - 19 salary-schema tests passed;
  - 45 targeted and regression tests passed in total, with **589 assertions** (schema 19/145, `PunchAttributionTest` 11/152, `PayrollAttendanceIntakeTest` 13/263, `AuthorizeAttendancePayrollActionAuditTest` 2/29).
- **Preservation:** attendance and payroll-intake data unchanged (attendance fingerprint `555e9e81…df`, handoff `01M7QV8Y…` with 280 lines, payroll run `01M7QVXB…` in progress with 100 values).
- **Tables:** the three salary-structure tables exist and are **empty**.
- **Recovery reference:** `backups/proedge_new_hrms_test_pre_pay_m1a_t_20261118_185101.dump`. Code backups: `backups/code/pay-m1a_20261119_002923`, `pay-m1a-f1_20261119_004609`, `pay-m1a-t-f1_20261119_101435`.
- **Not implemented:** no salary-management service, API or UI exists yet. No dev, UAT or production salary migration is authorized.

### 18.3 Approved three-level salary-head architecture
**Main Category → Subcategory → Salary Head**

- **Level 1, Main Category (system-defined):** Earnings and Deductions, mapping to the existing `pay_components.kind` (`earning`, `deduction`). The existing earning/deduction CHECK stays **unchanged**.
- **Level 2, Subcategory (company-defined grouping, company-isolated):** for example Fixed Salary, Allowance, Overtime, Bonus, Loan Recovery, Statutory Deduction. **A subcategory's name and grouping do not decide whether a head can be paid.**
- **Level 3, Salary Head (company-defined code and name).** Each head has:
  - a system-defined **purpose** that can never change;
  - a **payroll usage** enforced by the database;
  - a company-scoped subcategory;
  - audited creation and permitted updates.

Approved as the architecture direction:

| Purpose | Main Category | Payroll Usage |
|---|---|---|
| fixed_pay | Earnings | recurring_salary |
| allowance | Earnings | recurring_salary |
| other_earning | Earnings | recurring_salary |
| fixed_deduction | Deductions | recurring_salary |
| overtime | Earnings | approved_flat_input |
| bonus | Earnings | classification_only |
| loan_recovery | Deductions | classification_only |
| statutory_deduction | Deductions | classification_only |

The detailed SQL and migration are part of **PAY-M1b-1** and need its authorization. The proposed mechanism, recorded at Gate PAY-M1b-D2:
- CHECKs on valid purpose, kind and usage combinations;
- a unique key on `pay_components (company_id, id, payroll_usage)`;
- salary-assignment lines (and later approved flat inputs) referencing that key with a fixed usage value, so only allowed heads can be used.

### 18.4 Product Owner decisions (2026-11-19)
- **D1 — APPROVED:** main categories are system-defined, Earnings and Deductions.
- **D2 — APPROVED:** company-defined subcategories, a head-level purpose that can't change, and payroll eligibility enforced by the database.
- **D3 — APPROVED:** employer contributions are a separate employer-cost structure, deferred to Phase 2. They must not automatically affect employee gross or net salary.
- **D4 — APPROVED:** bonus heads may be configured in Phase 1 for classification only. Bonus calculation, eligibility, payment processing and automatic inclusion in payroll are deferred to Phase 2.
- **D5 — APPROVED:** approved flat OT amounts are payable in Phase 1. They are separate payroll inputs, not recurring salary-assignment lines. No advanced OT formula engine is included.
- **D6 — APPROVED:** sensitive salary values must not be disclosed through exception responses, SQL bindings, PostgreSQL DETAIL messages or ordinary application logs. The implementation must cover unexpected failures and the full relevant request path. Note from PAY-M1b-D2: Laravel's routing pipeline reports and renders controller exceptions before route middleware sees them, so protection must sit in the services and controller actions, not only in middleware.
- **J1 — APPROVED:** separate company-scoped grants `submit_payroll_input` and `approve_payroll_input`. The same user may hold both but must not approve their own submission. **No grants are created or assigned by this documentation gate.**
- **J3 — APPROVED:** a salary head's purpose is chosen from a system-defined list, can't change, and is audited. The Product Owner accepts that deliberate misclassification can't be fully detected from a company-defined name alone.
- **J4 — APPROVED:** adopt SQL-binding masking and secure UAT and production settings:
  - `mask_bindings_in_exception_messages = true` for PostgreSQL, subject to verification when implemented;
  - `APP_DEBUG=false` in UAT and production;
  - protection against sensitive stack-trace arguments (for example `zend.exception_ignore_args`, and not passing amounts as separate arguments);
  - sanitized exception reporting and HTTP responses.
  - **No configuration change is authorized by this gate.**
- **J5 — DEFERRED:** whether classification-only heads can later become payable through a controlled Phase 2 migration is **undecided**. No such change is currently permitted.

### 18.5 Reconciling the frozen payroll scope (clarifications; earlier approvals unchanged)

| Earlier wording | Clarification |
|---|---|
| Section 2: "Bonuses and festival allowances" deferred | Configuring bonus heads is allowed in Phase 1; **paying them is not** (D4). |
| Section 2: "Overtime beyond a flat input" deferred | **Flat OT is in Phase 1** as an approved monetary input (D5). Complex OT calculation stays Phase 2. |
| Lines 31 and 462: intake carries attendance counts | Flat OT is **separate** from the attendance handoff counts, which can't change; it is not stored in `payroll_run_attendance_inputs`. |
| PAY-M3 (section 6) | Calculation will include approved flat inputs and record their amount and head in the results. |
| PAY-M5 (section 6), PAY-Q8 | Approved flat inputs must be locked when payroll is finalized. |
| PAY-Q7 / section 10.5 | Fixed deductions are unchanged. Loan-recovery and statutory heads are classification-only. |

**Still in force:** the salary-assignment history rules, DQ-2 voiding behaviour (no automatic reactivation), decimal precision (`numeric(14,2)`) and the effective-dated constraints are **unchanged**. Flat OT needs controlled submission, approval, evidence and audit. Employer contributions, complex OT calculation and bonus automation remain **Phase 2**.

**Implemented versus approved:**
- **Implemented and tested:** the PAY-M1a schema only.
- **Approved but not implemented:** everything else in 18.3–18.5.

### 18.6 Next development gates (PLANNED; none completed or authorized)
- **PAY-M1b-1:** additive hierarchy migration, model updates and schema tests (source only).
- **PAY-M1b-1T:** separately authorized test-database migration and regression tests.
- **PAY-M1b-2:** salary-structure and assignment registries, requests, APIs, authorization, audit and safe error handling (source only).
- **PAY-M1b-2T:** separately authorized API and security tests.
- **PAY-M1a-C:** true two-session concurrency testing in an isolated, throwaway database (separate authorization).
- **PAY-M1c:** minimal React salary-head and assignment UI.
- **PAY-M2b:** approved flat OT input workflow, grant additions and tests.
- **PAY-M3 and later:** payroll calculation, approval, finalization, register and payslip.

### 18.7 Outstanding release blockers (recorded only; not resolved here)
- No least-privilege PostgreSQL runtime role yet.
- `btree_gist` not verified in the dev and UAT databases.
- Salary migrations to dev and UAT not authorized.
- True two-session concurrency tests not done.
- Source changes still uncommitted.
- Browser-based salary workflow UAT not yet possible.

## 19. PAY-M1b-2A-F1: salary structure registry decisions (2026-11-27)

Append-only. Sections 1–18 are unchanged.

**Context:**
- **PAY-M1b-1T** passed on 2026-11-27: the hierarchy migration was applied to `proedge_new_hrms_test` as batch 29; 52 tests and 661 assertions; R1–R9 clean; existing data and the PAY-M1a triggers preserved.
- **PAY-M1b-2A** added `App\Payroll\SalaryStructureRegistry` and `App\Payroll\SalaryDatabaseErrors`, with 9 service tests written but **not run**.

**Decisions approved by the Product Owner on 2026-11-27:**

| ID | Decision | Implementation |
|---|---|---|
| **D-2A-1** | Heads under an **inactive subcategory** can't be used in **new** salary assignments. Existing valid assignments and historical records are kept. **Unchanged lines carried forward** in a salary revision are allowed. There is no automatic cascading deactivation. | **PAY-M1b-2B** (assignment eligibility). The PAY-M1b-2A registry already refuses new heads under an inactive subcategory and doesn't cascade. |
| **D-2A-2** | **Inactive** salary heads may still have their **name and display order** corrected, with audit. All other protections against changing fields stay. Future finalized payroll records and payslips must keep the original descriptions as snapshots. | The current registry behaviour is **accepted as is**. Description snapshots are **deferred to payroll finalization** (PAY-M5/M6). |
| **D-2A-3** | An unexpected database error shows the client **only a generic message and a reference ID**. Internal database identifiers (SQLSTATE codes, constraint names) never appear in client responses. | `SalaryDatabaseErrors` corrected in **PAY-M1b-2A-F1**. Protection across the whole request path (controller-level guard, sanitized 500 responses) stays in **PAY-M1b-2D**. |

**D-2A-3 behaviour (PAY-M1b-2A-F1):**
- **Expected failures** still map to fixed, safe messages: known constraint violations become field errors, a guard-trigger refusal (`P0001`) becomes a generic "protected" message, and concurrent changes (`40001`, `40P01`, `55P03`) become 409 Conflict.
- **Unexpected failures** return "The salary structure request could not be completed. Reference: <ULID>." with no original exception attached.
- A restricted diagnostic log record, `Salary structure database failure`, contains **only** `reference`, a validated `sqlstate`, and `constraint`. The constraint name is included only if it's on the salary-schema allow-list; otherwise it's `null`.
- The original exception object, its message, the SQL, the values, PostgreSQL's DETAIL text and any salary amounts are never logged, reported or returned through this path.
- No global exception-handler or configuration change was made.

## 20. PAY-M1b-2B: employee salary assignment decisions (2026-11-27)

Append-only. Sections 1–19 are unchanged.

**Context:** PAY-M1b-2B (employee salary assignment registry, source only) stopped before implementation because three business rules were not yet decided. The Product Owner approved them on 2026-11-27.

| ID | Decision |
|---|---|
| **D-2B-1** | **Inactive heads**, including heads under an **inactive subcategory**, may be **carried forward unchanged** in a salary revision. Existing assignments are not affected. **New use** of such heads is prohibited. |
| **D-2B-2** | After the latest version is voided, an **exact, explicit reactivation** is allowed. See the conditions below. |
| **D-2B-3** | **"Unchanged"** means the identical head ID **and** the exact decimal amount. See the rules below. |

**D-2B-2 reactivation conditions:**
- It needs an explicit, authorized request with a mandatory reason.
- The source must be the **immediately preceding non-voided version** of the same company, employee and employment episode. An arbitrary older version can't be used.
- The source's full head-and-amount set must be restored **exactly**; any added, removed or changed line is refused.
- It creates a **new immutable version** whose `previous_assignment_id` is the source.
- The dates must be valid and must not overlap.
- It records a transactional `salary_assignment_reactivated` audit event.
- Existing history is never reopened, edited or unvoided.
- There is no automatic reactivation. An **ordinary** replacement after a void must use only currently eligible heads.
- Schema guards are not bypassed. (Checked: the PAY-M1a insert guard already requires the previous version to be non-voided, in the same episode and lower-numbered, so no schema change is needed.)

**D-2B-3 rules for an ineligible (inactive) head in an ordinary revision:**
- Keeping the same head with the **same amount**: allowed.
- **Increasing or reducing** its amount: prohibited.
- **Removing** it: allowed.
- **Reintroducing** a removed line: prohibited.
- A **new employment episode** (rehire) has no carry-forward entitlement; its first version must use eligible heads only.

**Implementation note (PAY-M1b-2B, not a new decision):** salary assignments are not closed when employment ends (section 10.4). When a rehire's first version starts, the previous episode's still-open version is closed at that start date, but only if the previous episode's last working date is set and is earlier than the new start. The rehire version does not link to it and inherits nothing from it.

**Status:** approved, implemented in `App\Payroll\SalaryAssignmentRegistry` (source only). Tests are written but **not run**. Controllers, routes and UI are not part of this gate.

## 21. PAY-M1b-2B-F1: employment gaps, employee locking and lock timeout (2026-11-27)

Append-only. Sections 1–20 are unchanged.

**Context:** the PAY-M1b-2B-R1 read-only review raised an employment-gap question and three concurrency risks. The Product Owner approved the following on 2026-11-27.

| ID | Decision |
|---|---|
| **D-2B-4** | Approves the Section 20 implementation note. When a new episode's first salary assignment starts, the previous episode's still-open assignment is closed at that date, provided the previous episode ended before it. No salary is inherited automatically across employment episodes. |
| **D-2B-5** | Serialize salary operations per employee with PostgreSQL `FOR NO KEY UPDATE` where safe. Same-employee salary operations stay serialized, and ordinary foreign-key inserts are not blocked needlessly. `EmploymentEpisodeRegistry` must be inspected for a conflicting lock order. Actual concurrency safety remains subject to PAY-M1a-C. |
| **D-2B-6** | Salary registry mutations use a **five-second, transaction-local** lock timeout. A timeout (`55P03`) becomes a sanitized 409 Conflict, and the failed operation is rolled back with no automatic retry. No server-level or persistent session setting changes, and the timeout must not leak into an enclosing transaction. |

**D-2B-4 rules:**
- Salary assignment validity does **not** establish employment eligibility.
- `activeOn()` stays an assignment-validity lookup, as in section 10.4 item 5.
- Future payroll calculation must enforce employment-episode dates independently.
- There is no regular salary accrual during employment gaps.
- Outstanding legitimate dues from a previous employment are not invalidated.

**Implementation notes (PAY-M1b-2B-F1, source only, not tested):**
- **Lock order:** `EmploymentEpisodeRegistry::persist()` locks the employee row `FOR UPDATE` first, then the episode `FOR UPDATE`. The salary registry also locks the employee first and the episode later, so no reversed order was found by inspection. This does not prove deadlock freedom.
- **Nested transactions:** the timeout is set with `SET LOCAL` at the start of the salary transaction (or savepoint).
  - If an enclosing transaction exists, the previous value is restored with a transaction-local `set_config` after the work succeeds.
  - On failure, rolling back to the savepoint restores the previous value. No restoration SQL runs in an aborted transaction.
- **Laravel deadlock behavior:** inside an enclosing transaction, Laravel treats a deadlock (`40P01`) or serialization failure (`40001`) as a concurrency error.
  - It rethrows it as `DeadlockException` without rolling back the savepoint, so the enclosing transaction must roll back.
  - `SalaryDatabaseErrors` reads the SQLSTATE through that wrapper so the client still gets the sanitized 409.
  - A lock timeout (`55P03`) is not treated this way: its savepoint is rolled back normally.

## 22. PAY-M1b-2D-F1: strict salary API input and exception protection (2026-11-27)

Append-only. Sections 1–21 are unchanged.

**Context:** the PAY-M1b-2D review found that protected fields sent as null or empty passed validation, that an empty string for `expected_latest_version` became null, that query parameters were merged into mutation input, that amount whitespace was silently trimmed, and that some error paths could still show untrusted messages. Approved by Anisur Rahman (Product Owner / CTO) on 2026-11-27.

| ID | Decision |
|---|---|
| **D-2D-1** | Strict protected-field rejection. A protected, system-set or unknown field is rejected whenever its key is present, including when its value is null, an empty string, an empty array, false or zero. The approved allowlists apply to top-level inputs and to each nested salary line. |
| **D-2D-2** | Strict expected-version validation. Where `expected_latest_version` is required it must be explicitly present, and must be JSON null or a positive JSON integer. Empty strings, numeric strings, floats, booleans, zero and negative integers are rejected with 422. A structurally valid but stale version returns the existing sanitized 409. Explicit null does not bypass the registry's version rules. |
| **D-2D-3** | JSON-only mutation inputs. Salary POST and PATCH endpoints take input from the JSON request body only, and reject query parameters. Route identifiers stay in the URL path. GET endpoints accept only their approved query parameters. |
| **D-2D-4** | Selective string normalization. Salary amounts must be JSON strings in the approved decimal format. Surrounding whitespace is rejected, not trimmed, and JSON numbers are rejected. Names and reasons are still trimmed under the existing contracts. A whitespace-only required reason is still invalid. |
| **SEC-F1** | Additional exception protection. Exception messages, validation errors, reporting callbacks and logging-failure paths must not expose sensitive information. Approved business-validation and conflict responses are preserved. Targeted security tests are extended. |

**Implementation status (PAY-M1b-2D-F1):** source only. Implemented in `App\Http\Requests\SalaryRequest` (with the new `ListSalaryRecordsRequest` for the two list endpoints) and `App\Payroll\SalaryRequestExceptions`. The salary registries are unchanged. Tests were extended in `SalaryApiTest` and `SalaryRequestSecurityTest` but **not run**. Verification remains pending PAY-M1b-2T.

## 23. PAY-M1a-C2-F1: expected latest state for salary assignment changes (2026-11-27)

Append-only. Sections 1–22 are unchanged.

**Context:** the PAY-M1a-C2 two-session run (C03 order 2) showed that a void does not change the latest version number. A revision prepared against version 1 while it was current therefore still passed `expected_latest_version = 1` after another session voided version 1, and created version 2 with no predecessor. History stayed valid (no overlap, R1–R9 zero), but the client's stale intent was not detected. The Product Owner approved Option B on 2026-11-27.

| ID | Decision |
|---|---|
| **D-C03B** | Every salary assignment change (assignment or revision, void, reactivation) requires `expected_latest_version` **and** `expected_latest_state`. Both are JSON null when the employee has no version yet; otherwise the version is a positive JSON integer and the state is `current`, `closed` or `voided`, as reported for the latest version. A missing, malformed or inconsistent pair (one null, one not) is a field-level 422. A valid pair that no longer matches the latest version is the existing sanitized 409 ("The salary assignment changed since it was loaded. Reload and try again."). No default is applied. |

**Rules kept:**
- Both values are compared, inside the registry transaction and after the employee and version locks, with the same latest version (highest version number, voided versions included), before any salary or audit write. The Form Request check is a first filter only.
- A deliberate replacement after a void stays permitted when the client sends the refreshed pair (latest version, `voided`); it creates a new version with no predecessor (D-2B-2).
- Explicit reactivation is unchanged and expects the refreshed pair (latest version, `voided`).
- A void does not increment the version, and voided history is never reopened or changed.
- Ordinary revision, initial assignment, rehire and employment-episode rules, inactive-head carry-forward, exact decimals and immutable history are unchanged.
- No database column, migration or schema change.
- The history response adds `latest_state` next to `latest_version`, so clients can send both back.
- In practice the latest version is `current` or `voided`; `closed` is accepted as input but can never match the latest version, so it always conflicts.

**Harness correction:** the worker no longer lets a default `ok` overwrite an explicit operation outcome such as `db_error` (the cause of the C07A stop); an unknown outcome is a failure. Scenarios can be selected with `--scenarios`, every run uses fresh synthetic records, and existing records are kept. C03B now expects the stale revision to receive 409 with no version 2; C03R checks that a refreshed replacement after a void is still permitted.

**Remaining concurrency verification (separate authorization):** C03A, corrected C03B, C03R, C07A–C07E and C08, plus C01, C02 and C04 because their conflict now comes from the combined version-and-state check.

**Implementation status (PAY-M1a-C2-F1):** source corrected in `App\Payroll\SalaryAssignmentRegistry`, the salary assignment Form Requests and `SalaryAssignmentController`; tests updated and added; harness corrected. **Not executed.** No database-dependent test or harness run has verified the corrected behaviour.

## 24. PAY-M1a-C3: concurrency milestone acceptance and disposable database cleanup (2026-11-27)

Append-only. Sections 1–23 are unchanged.

**Status:** PAY-M1a-C2-F1-T accepted by the Product Owner on 2026-11-27. D-C03B is verified and closed. This is **registry-level** concurrency verification (two independent PostgreSQL sessions running the real salary registries). It is **not** HTTP-level concurrency certification, and it does **not** verify least privilege: the local database role is a superuser.

### 24.1 Functional regression (proedge_new_hrms_test)

| Suite | Tests | Assertions |
|---|---|---|
| SalaryAssignmentRegistryTest | 28 | 343 |
| SalaryApiTest | 16 | 738 |
| SalaryRequestSecurityTest | 11 | 509 |
| SalaryStructureRegistryTest | 11 | 131 |
| PayrollSalaryStructureSchemaTest | 26 | 217 |
| PunchAttributionTest | 11 | 152 |
| PayrollAttendanceIntakeTest | 13 | 263 |
| AuthorizeAttendancePayrollActionAuditTest | 2 | 29 |
| **Total** | **118 passed** | **2,382** |

No failures, errors, skips, risky tests, warnings or deprecations. The D-C03B tests ran and passed. The protected test-database baseline (migrations, salary triggers and function hash, R1–R9, 1,136 audit events, 18 grants, attendance/handoff/payroll-input fingerprints) was byte-identical before and after.

### 24.2 Concurrency verification (proedge_new_hrms_concurrency)

Latest harness run: 96 checks passed, 0 failed. In every contended scenario the observer saw the waiting session blocked by the other session's transaction (about 65 ms after the request) before that transaction finished.

| Scenario | Result |
|---|---|
| C01 concurrent initial assignment | Accepted: one version 1, the other request 409. |
| C02 concurrent revision | Accepted: one revision, the other 409; correct predecessor and closure. |
| C03A revision then void | Accepted: the waiting void 409; version 1 closed, not voided. |
| C03B void then revision (D-C03B) | Accepted: the waiting revision expecting version 1 and state `current` received 409; no version 2; only the setup and void audit events. |
| C03R refreshed replacement (single session) | Accepted: the stale `current` request 409; the refreshed `voided` request created version 2 with no predecessor; version 1 unchanged. |
| C04 concurrent reactivation | Accepted: exactly one restoration; closed and voided history unchanged. |
| C05A–C05E assignment versus deactivation | Accepted from the PAY-M1a-C2 run (not rerun; unaffected by D-C03B). |
| C06 lock timeout | Accepted from the PAY-M1a-C2 run: sanitized 409 after about 5 s, SQLSTATE 55P03 from the timeout helper, no retry, lock_timeout restored. |
| C07 line integrity | Accepted (see below). |
| C08 foreign-key compatibility | Accepted (see below). |

**C07, concurrent evidence:** C07A — a line insert waited on the parent assignment locked by the other session, then was refused at the statement (P0001); the corrected harness reported `db_error`. C07B — a line referencing another session's uncommitted assignment failed immediately with 23503 without waiting (the uncommitted parent is not visible); the other session then committed its version with exactly the declared lines.
**C07, single-session constraint checks (not concurrency evidence):** an incomplete declared line set and a set without an earning line were refused at COMMIT (23514) with no rows left; editing a committed line, deleting a line and editing an assignment's reason were refused (P0001).
**C08:** while the registry held its employee `FOR NO KEY UPDATE` lock, a valid foreign-key insert (an earlier, separated employment episode, KEY SHARE) completed without waiting; an ordinary update of the employee row waited and completed after the registry committed.

No unexpected deadlocks, lock timeouts or integrity violations; R1–R9 were zero after every scenario; audit-event counts matched expectations exactly; no harness session, worker or open transaction remained. The first run's synthetic records were byte-identical (fingerprinted) after the second run.

**Deviation recorded:** a read-only scratch preflight script used a variable name that an included script also used; it failed before reading anything relevant, wrote nothing, and was corrected and re-run. No source, test or scenario was retried.

**Source preservation:** no production source, test, migration, configuration or harness file changed during the verification; the working tree stayed at 327 entries (`-uall`).

### 24.3 Disposable database cleanup

- Before deletion (read-only): identity `proedge_new_hrms_concurrency` at 127.0.0.1:5432; 2 companies, 2 users, 2 memberships, 25 employees, 26 employment episodes, 10 subcategories, 18 heads, 29 assignments, 36 lines, 75 audit events, 0 grants, 34 migrations, 9 enabled salary triggers, R1–R9 zero. Every record belonged to the two synthetic runs; no harness session, open transaction or worker process remained.
- Through the `postgres` maintenance database on PostgreSQL 18.6 at 127.0.0.1:5432, with the target present and 0 active connections, `DROP DATABASE proedge_new_hrms_concurrency;` was executed once (no FORCE) and succeeded.
- Verified afterwards through the maintenance database: the database no longer exists. No other database was dropped or opened.
- The harness (`tools/concurrency/`) is retained unchanged with its safeguards. A future run needs a new disposable database and separate authorization.

### 24.4 Remaining release blockers

- HTTP-level concurrency is not covered; registry-level only.
- Least-privilege database role (the local role is a superuser).
- `APP_DEBUG=false` and SQL binding masking for UAT and production.
- Actual CSRF enforcement testing (only 419 rendering was tested).
- Residual exception-protection concerns A–C (PAY-M1b-2T).
- The client (future React UI) must send `expected_latest_state`.
- No Git commit has been made for this work.

## 25. PAY-M1b-CFG-1: salary exception-security corrections SEC-A, SEC-B and SEC-C (2026-11-27)

Append-only. Sections 1–24 are unchanged.

**Context:** the PAY-M1b-CFG-0 read-only inspection found no reachable exposure for the three residual concerns, but each had a gap that future code could open. The Product Owner approved D-CFG-01 to D-CFG-04 on 2026-11-27 and, when a framework limit on SEC-C was found during this gate, chose to implement SEC-A, SEC-B and the reachable part of SEC-C and record the rest as an open item.

| ID | Decision |
|---|---|
| **D-CFG-01 (SEC-A)** | Salary requests are identified with plain byte comparisons on both the raw and the percent-decoded path (exact roots `api/payroll/subcategories`, `api/payroll/components`, `api/payroll/salary-assignments`, or a slash-delimited descendant; case-insensitive; repeated slashes collapsed), with the route-name prefix as a fallback. Invalid UTF-8 can no longer make a salary path look unrelated; near-match paths such as `api/payroll/components-other` are excluded. |
| **D-CFG-02 (SEC-B)** | Client-controlled field names are never reflected. An unknown top-level field is reported under the fixed key `request` with a fixed message; an unknown field inside a salary line under `lines.<position>` (position from the validated list) with the fixed line message. Server-defined names (request fields, protected and system fields, registry error keys) keep their own field-level errors. For every salary 422, from any source, a key the API does not define is folded into `request`, a message containing a submitted amount or repeating other submitted text (8 characters or more) is replaced with a generic one, and the summary is rebuilt from the cleaned messages. |
| **D-CFG-03 (SEC-C)** | For a salary request, an `HttpResponseException` that reaches the exception handler never passes its response through. Status 400–599: the status is kept, the body is replaced with the fixed message for that status, and only `Allow`, `Retry-After` and `X-RateLimit-Limit/-Remaining/-Reset` are kept, each only with a value of the expected shape; other headers, cookies and the body are discarded. Any other status: the generic 500 with a reference and the restricted diagnostic record. Normal controller responses (200, 201, 204) are unaffected. |
| **D-CFG-04 (coding rule)** | Salary code must not throw `HttpResponseException`, nor exceptions with their own `render()` or `toResponse()`: those bypass salary response protection. |

**Framework limit (open item):** Laravel's `Route::run()` catches an `HttpResponseException` thrown while the controller runs (including Form Request resolution and registry calls) and returns its embedded response without calling the exception handler. D-CFG-03 therefore covers only exceptions thrown in middleware or outside the route action. No current salary code throws `HttpResponseException`. Closing the controller path needs a change outside this gate's files (for example a response middleware on the salary route group) and separate approval.

**Other remaining limitations:** if salary-request identification itself threw while Laravel decides whether to log an exception, normal logging would apply (kept deliberately so unrelated routes are never affected); no input that can make the byte comparisons throw is known. Reflection detection ignores submitted text shorter than 8 characters, and short amounts are matched only as whole numbers.

**Implementation status (PAY-M1b-CFG-1):** source only, in `App\Payroll\SalaryRequestExceptions` and `App\Http\Requests\SalaryRequest`; tests added and updated in `SalaryRequestSecurityTest` and `SalaryApiTest`. **Not executed.** Functional and security verification is pending a separately authorized test gate.

## 26. PAY-M1b-CFG-1-T and CFG-1-T-F1: verification of the SEC-A, SEC-B and SEC-C corrections (2026-11-27)

Append-only. Sections 1–25 are unchanged. This records the verification of Section 25; it does not change any decision.

**CFG-1-T (controlled stop):** `SalaryRequestSecurityTest` ran 15 tests: 13 passed, 1 failed, 1 error. Both were test-code defects, not protection failures:
1. The invalid UTF-8 salary path expected 404, but Laravel 13's global `ValidatePathEncoding` middleware rejects such a path before routing with 400 ("Malformed URL.").
2. The unrelated-route test registered a closure as route middleware, which Laravel 13 does not support (`Route::middleware()` converts middleware to strings).
The gate stopped as required; the other seven suites were not run, and the protected test database was unchanged.

**CFG-1-T-F1 (test-only corrections):** only `tests/Feature/SalaryRequestSecurityTest.php` changed. (1) The invalid UTF-8 request now expects 400 with exactly `{"message": "The request is not valid."}`, no framework message, nothing sensitive and no log record. (2) The unrelated route uses a test-only class-string middleware that throws an `HttpResponseException`, so the exception still goes through the exception handler.

**Results on `proedge_new_hrms_test`:**

| Suite | Tests | Assertions |
|---|---|---|
| SalaryRequestSecurityTest | 15 | 662 |
| SalaryApiTest | 17 | 793 |
| SalaryAssignmentRegistryTest | 28 | 343 |
| SalaryStructureRegistryTest | 11 | 131 |
| PayrollSalaryStructureSchemaTest | 26 | 217 |
| PunchAttributionTest | 11 | 152 |
| PayrollAttendanceIntakeTest | 13 | 263 |
| AuthorizeAttendancePayrollActionAuditTest | 2 | 29 |
| **Total** | **123 passed** | **2,590** |

No failures, errors, skips, risky tests, warnings or deprecations. The protected test-database baseline (migrations, salary triggers and function hash, empty salary tables, R1–R9, 1,136 audit events, 18 grants, attendance/handoff/payroll-input fingerprints) was byte-identical before and after.

**Verified:**
- **SEC-A:** byte-safe recognition of salary paths (raw and decoded, exact roots and descendants, near-match paths excluded); a malformed salary URL receives the fixed salary 400 message.
- **SEC-B:** unknown client field names are reported under the fixed `request` or `lines.<position>` keys; an endpoint-wide marker test on all eight change endpoints and the history endpoint (each authenticated, authorized and well-formed, so each reached validation) showed no marker or amount in any response and no salary change; unexpected validation keys and repeated values are cleaned and the summary rebuilt.
- **SEC-C (middleware path only):** an `HttpResponseException` thrown in middleware keeps only its status and validated safe headers; body, arbitrary headers and cookies are discarded; a non-error status becomes the generic 500 with one restricted log record.
- Unrelated routes keep Laravel's default behaviour, including passing an `HttpResponseException` response through; normal salary responses (200, 201) are unchanged.

**Not closed (still open):**
- SEC-C for an `HttpResponseException` thrown inside the controller (Laravel's `Route::run()` returns it without the exception handler).
- SEC-B reflection detection ignores submitted text shorter than 8 characters.
- SEC-A theoretical fallback if identification itself throws.
- Actual CSRF enforcement (only 419 rendering has been tested).
- Runtime settings for UAT and production: `APP_DEBUG=false`, SQL binding masking, PHP exception-argument suppression, log access.
- A least-privilege database role (the local role is a superuser).
- HTTP-level concurrency (verification so far is registry-level).
- Git and release readiness (no commit has been made).

## 27. PAY-M1c-CLOSE: Salary Management milestone closure (2026-11-28)

Append-only. Sections 1–26 are unchanged; where an earlier status differs, this section applies. This section consolidates gate results that were already reported and accepted. **Nothing was re-run for it:** no database connection, test, build or server action took place in PAY-M1c-CLOSE. Decision IDs already recorded in sections 8–26 are referenced, not repeated.

Evidence notation: **[API]** restricted API runner with real login and CSRF; **[DB]** database query or registry harness; **[T]** PHPUnit on `proedge_new_hrms_test`; **[S]** source inspection only; **[PO]** reported by the Product Owner from their own Chrome session, not observed by Claude.

### 27.1 Milestone status

| Item | Status |
|---|---|
| PAY-M1a (salary schema) and PAY-M1b (hierarchy, registries, APIs, security corrections) | **CLOSED / ACCEPTED** (sections 18–26) |
| PAY-M1c (Salary Management UI, status report, security completion, UAT) | **CLOSED / ACCEPTED for the Phase 1 UAT scope**, with the limitations in 27.8 |
| Production release of Salary Management | **NOT READY** (27.8, 27.10) |
| PAY-M2A and later | **NOT STARTED / NOT AUTHORIZED** |

### 27.2 PAY-M1b verification gates not recorded earlier
- **PAY-M1b-2ST / 2ST-F1:** registry suites corrected in test code only; 37 tests, 447 assertions passed [T].
- **PAY-M1b-2T / 2T-F1:** test-code corrections (helper rename, separate client and log sensitivity checks, restricted log shape `reference` / `sqlstate` / `constraint`); 115 tests, 2,294 assertions passed [T]. Superseded by the later totals in 24.1, 26 and 27.3.

### 27.3 PAY-M1c implementation (source, 2026-11-27 to 2026-11-28)

| Gate | Outcome |
|---|---|
| PAY-M1c-0 | Planning; Section 26 appended; controller-path SEC-C design (response middleware) proposed |
| PAY-M1c-1 | **Salary Setup** React page `/session/payroll/salary-setup` (heads and subcategories: create, name and order correction, deactivation with reason). The Payroll menu appears only when `GET /api/payroll/components` returns 200 |
| PAY-M1c-2 | **Employee Salary** React page `/session/payroll/employee-salary` (history, assignment, revision, void, explicit reactivation, valid-on check; sends `expected_latest_version` and `expected_latest_state`) |
| PAY-M1c-3A-S / 3A-T / 3A-UI | Audited subcategory name and display-order correction: `PATCH /api/payroll/subcategories/{id}`, audit `pay_subcategory_updated`; an inactive subcategory stays inactive. 3A-T: 125 tests, 2,676 assertions [T] |
| PAY-M1c-3B-0 / 3B-S / 3B-F1-T / 3B-UI | **Salary Assignment Status** report: `GET /api/payroll/salary-assignments/status` (`SalaryAssignmentStatusReport`, one PostgreSQL statement) and page `/session/payroll/salary-assignment-status`, with a `?employee_id=` deep link into Employee Salary. 3B-F1-T: 138 tests, 2,884 assertions [T] |
| PAY-M1c-SEC-S / SEC-T | `ProtectSalaryResponses` middleware, innermost on all 14 salary routes, sanitizes unmarked error responses that escape from the controller path, through `SalaryRequestExceptions::sanitizeEscapedResponse()`. SEC-T: **144 tests, 3,076 assertions** passed [T] |

**Decisions approved by the Product Owner for the status report (D-3B-01 to D-3B-13):**

| ID | Decision |
|---|---|
| D-3B-01 | The default reporting date is company-local today (`EmploymentAssignmentRegistry::today($companyId)`) |
| D-3B-02 | Population: employees with an employment episode covering the date (inclusive), historical closed episodes included; employment gaps excluded |
| D-3B-03 | Three mutually exclusive statuses: `valid_assignment`, `no_salary_history`, `history_without_valid_assignment`. A valid version must belong to the covering episode |
| D-3B-04 | No salary amounts, lines, totals, assignment or void reasons, or audit payloads |
| D-3B-05 | Reuse the session, active membership, company context and `manage_salary_structure`; no new grant |
| D-3B-06 | Server-side search, filtering and pagination (15, 25, 50 or 100 rows; default 15) |
| D-3B-07 | Current department only; no designation or dated organizational history |
| D-3B-08 | The page links to the existing Employee Salary workspace; no new assignment editor |
| D-3B-09 | The summary follows date, search and department and ignores the status filter; the table total follows all filters |
| D-3B-10 | The endpoint sits under `api/payroll/salary-assignments`, so the existing salary classifier covers it |
| D-3B-11 | Overlapping covering episodes: latest joining date, then descending episode ID; one row with `employment_episode_conflict = true`; no repair |
| D-3B-12 | The summary, filtered total and page come from the same database snapshot (one statement) |
| D-3B-13 | The report's query parameters (`as_of`, `search`, `department_id`, `status`, `page`, `per_page`) join the salary validation-key allowlist, so an invalid known field keeps its own 422 key |

**SEC-C status after SEC-T:** the controller-path gap recorded as open in sections 25 and 26 is **closed for error statuses (3xx–5xx)** [T]. **Still open:** an `HttpResponseException` carrying a 2xx response can't be told apart from a normal response, so coding rule D-CFG-04 stays mandatory.

### 27.4 T1: UAT environment preparation (`proedge_new_hrms_uat`, 2026-11-28)

| Gate | Outcome |
|---|---|
| T0 | Read-only readiness: NOT READY (19 pending migrations, no salary tables, no guarded server, too little data) |
| T1A / T1A-R | Verified UAT backup (`c5b3f815…`); restore rehearsal into `proedge_new_hrms_uat_restorecheck` was byte-identical. The scratch database is retained untouched |
| T1B | 19 migrations applied in four guarded stages; 34 applied, none pending; `btree_gist` installed; original data unchanged |
| T1C-0 / T1C-1-R2 / T1C-2 | Synthetic fixtures created through the application services: Company A 20 departments and 60 employees; Company B 2 departments and 10 employees; user `uat-b-salary`; exactly 3 `manage_salary_structure` grants; salary structures and 70 versions. On 2026-11-15, Company A showed 60 in scope: 36 valid, 15 with no history, 9 with history but no valid assignment |
| T1D-0 to T1D-1T-R1 | UAT runtime guard (`HRMS_UAT_DATABASE_ONLY`, `RequireUatDatabase`, `hrms:serve-uat-database`), `mask_bindings_in_exception_messages`, password-reset audit constant; 62 tests passed [T] |
| T1D-2D to T1D-2V | Least-privilege role `hrms_uat_app` (object-level privilege matrix, connection limit 10, `search_path=public`, statement and idle timeouts); pg_hba rules confining it to the UAT database; external restricted storage with an ACL probe; Job Object. Positive and negative isolation checks passed [DB] |
| T1D-3 | Audited password resets for three synthetic accounts (`hrms:uat-reset-user-password`, allowlisted provenance); credentials stored only in the restricted credential folder |
| T1D-4 / T1D-4-F1 | Runtime defects fixed (`variables_order=EGPCS` for the serving child; Symfony process output confined to restricted storage). Backend 127.0.0.1:8785 and frontend 127.0.0.1:8784 serve correctly |

The approved decisions for these gates, D-T1D-21 to D-T1D-91, are recorded with each gate's report and evidence folder under `backups/evidence/pay-m1c-t1*`. They are not restated here.

### 27.5 T2: functional API UAT, T2-F1 and T2-F2
- **T2 [API]:** the four-account authorization matrix passed (accounts in 27.9). Salary Setup, Employee Salary and the status report reconciled exactly:
  - A-008 initial assignment;
  - A-022 revision;
  - A-025 revision → void → explicit reactivation to v3; v1 never reopened.

  Nine invalid submissions were refused with nothing written. Audit events rose by exactly the predicted 13. Company B was unchanged.
- **D-T2-01 (fixed in T2-F1):** `GET /api/company/context` returned 500 because the route sat outside `RequireCompanyContext`. It now sits inside that group. `CompanyContextRouteTest` passed 3 of 3 [T], and the live context was verified for all four accounts [API]. It was not a data exposure.
- **T2-F2:** React active-company indicator (`ActiveCompanyIndicator.tsx`, used by `ShiftRosterLayout.tsx`).
  - The company name appears only after the context is read, the name is fetched and the context is re-read.
  - On window focus or visibility change the context is checked again, and page content is hidden if the company changed in another tab.
  - `tsc` and one build passed; the inputs were verified [API].
- **Product Owner browser acceptance [PO]:** the Product Owner accepted normal company switching and cross-tab change detection in Chrome. Claude did not observe that session.

### 27.6 T3: concurrency and audit-rollback verification
- **A1, real database concurrency — PASS [DB]:**
  - two independent `hrms_uat_app` processes ran the real `SalaryAssignmentRegistry::assign()` on UAT-A-027, both expecting `v1/current`;
  - an observer saw both blocked on the employee row lock;
  - one created v2 (6 lines), the other received `ConflictHttpException`; waits were about 210 ms.
- **A2, HTTP double submit — PASS, sequential [API]:** UAT-A-029 returned 201 then 409. The single-process `php -S` server handled the requests one after another, so this is **not** simultaneous HTTP concurrency.
- **B, audit-failure rollback — PASS [T]:** three new tests in `SalaryStructureRegistryTest` (subcategory update, head update, head deactivation); suite 15 of 15, 164 assertions; test database unchanged.
- **C, stale company request — PASS [API]:** a Company A revision replayed under Company B returned 403, and nothing was written.
- **D, sensitive responses — PASS [API]:** the 409 and 403 bodies contain only fixed messages.
- **In-flight company switch:** assessed by **source inspection only** [S]; not executed live.

### 27.7 Final accepted UAT baseline (after T3)

| Item | Value |
|---|---|
| Audit events | 371 |
| Salary versions | 76 |
| Salary lines | 425 |
| Salary subcategories | 9 |
| Salary heads | 17 |
| R1–R9 integrity checks | all 0 |
| Company B salary assignments and lines | byte-identical to the T2 baseline |
| Unchanged since T1C-2 (per the T2 and T3 reconciliations) | 2 companies, 22 departments (A 20, B 2), 70 employees, 73 episodes, 4 users, 5 memberships, 3 grants, 34 migrations, 61 tables, 9 salary triggers |

**Backups and evidence:**
- **T3 pre-gate UAT backup:** `backups/restricted/pay-m1c-t3_20261128_230809/`.
  - 389,815 bytes, SHA-256 `f2613005004e123144cadd47f29a6af02d0572fe28689f3beee70ea40b90e051`, 605 archive entries, plus a roles-only file with no passwords.
  - The dump file name keeps the reused prefix `proedge_new_hrms_uat_pre_pay_m1c_t1d_2e_20261128_170810` (UTC timestamp); the folder name identifies the gate.
- **T2 pre-gate backup:** `backups/restricted/pay-m1c-t2_20261128_220000/`, SHA-256 `a38c328b…2fbb` (same naming note).
- **Evidence:** `backups/evidence/pay-m1c-t3_20261128/`, `pay-m1c-t2_20261128/`, `pay-m1c-t2-f1_20261128/`, `pay-m1c-t2-f2_20261128/` and the `pay-m1c-t1*` folders.
- **Test-database backup protecting T3-B:** `backups/proedge_new_hrms_test_pre_pay_m1c_t1d_2s_f2_20261128_132847.dump`, SHA-256 `827b0bae…98c7`.

### 27.8 Remaining limitations (none of these is a PASS)
1. **Simultaneous HTTP concurrency was not executed;** a second backend process (D-T3-07) is deferred. Database-transaction concurrency **passed** (27.6, A1).
2. In-flight company-switch concurrency was assessed by source inspection, not live execution.
3. The dual-company salary authorization case (an employee from another company while authorized in both) is covered by automated tests only. No UAT account holds the salary grant in both companies.
4. Complete browser-based salary mutation workflows (create, revise, void and reactivate through the React pages) were not exercised; mutations were verified through the API.
5. Attendance and Shift & Roster compatibility with the shared layout (`ShiftRosterLayout`) is deferred to consolidated Phase 1 integration UAT. No UAT account holds attendance or roster grants, and `hrms_uat_app` has salary-scope privileges only.
6. **P3:** the status page's department dropdown shows only the first 15 departments until the user searches (Company A has 20).
7. **P3 (D-T2-02):** a refused company switch redirects to `/` without an explicit error.
8. **P3:** minor table and navigation layout issues reported by the Product Owner (wrapping head codes, a truncated sidebar label, compressed columns, duplicated navigation).
9. Existing source changes are uncommitted (27.11); nothing from PAY-M1a onward is committed.
10. Release verification and production readiness remain outstanding (27.10).

### 27.9 UAT accounts (no passwords recorded here)

| Account | Memberships | Grants | Verified behaviour |
|---|---|---|---|
| `uat-masters@example.test` | Company A (organization masters) | `manage_salary_structure` in A | Salary allowed in A; switch to B refused |
| `uat-both@example.test` | Companies A and B (employee management) | `manage_salary_structure` in A only | Must choose a company; salary allowed in A, 403 in B |
| `uat-a-only@example.test` | Company A (employee management) | none | Salary denied (403) |
| `uat-b-salary@example.test` | Company B (organization masters) | `manage_salary_structure` in B | Salary allowed in B only |

Credentials are held only in `D:\Project -All\Proedge HRMS\uat-runtime-credentials\` (restricted ACL).

### 27.10 Release blockers after PAY-M1c (updates 24.4 and Section 26)

| Item | Status |
|---|---|
| Least-privilege runtime role | **Implemented for UAT only** (`hrms_uat_app`); the production role design and migration-role separation are outstanding |
| `APP_DEBUG=false`, binding masking, `zend.exception_ignore_args`, `expose_php=Off` | **Applied in the UAT launcher only**; production configuration outstanding |
| Log and storage access | Restricted external storage verified for UAT only |
| CSRF | The UAT runner used real CSRF tokens; a dedicated negative CSRF test is not recorded |
| HTTP-level concurrency | Not executed (27.8, item 1) |
| SEC-C 2xx residual; SEC-B short-text reflection; SEC-A theoretical fallback | Open (coding rule D-CFG-04 applies) |
| Secure cookies and HTTPS | Not configured; loopback HTTP only |
| Git commit, release tagging and deployment procedure | Not done |
| Real salary data | Prohibited until the items above are closed (PAY-Q10) |

### 27.11 Source manifest reconciliation (PAY-M1c-CLOSE)

This uses the hashes recorded in T2-F1, T2-F2 and T3. Only the three affected source files were re-hashed, and they matched. No repository-wide scan was made.

| Change | Before | After |
|---|---|---|
| `frontend/src/components/ShiftRosterLayout.tsx` (T2-F2): protected → authorized | `b9a11c13…76ad` | `183707ea…93a2` |
| `frontend/src/components/ActiveCompanyIndicator.tsx` (T2-F2): new → authorized | — | `5a2d4c81…2e44` |
| `tests/Feature/SalaryStructureRegistryTest.php` (T3): protected → authorized | `858e7414…267f` | `ba3e689f…3d01` |
| `routes/web.php` and `tests/Feature/CompanyContextRouteTest.php` (T2-F1) | already authorized in the T2-F1 manifest | unchanged (`dc11d894…`, `6b9e115d…`) |
| `docs/UNIVERSAL_HRMS_PAYROLL_PHASE1_DECISION.md` (this section): protected → **governance documentation** | `29e3b45c…c3e1` (1,740 lines) | recorded in the PAY-M1c-CLOSE evidence |
| `docs/UNIVERSAL_HRMS_PAY_M1C_MASTER_HANDOVER.md`: new → **governance documentation** | — | recorded in the PAY-M1c-CLOSE evidence |

**Totals:**
- protected: 331 → **328**;
- authorized source: 18 → **21**;
- governance documentation: **2**;
- repository entries: 353 → **354** (the new handover document).

The manifests are in `backups/evidence/pay-m1c-close_20261128/`. The governance-document backup is in `backups/source/pay-m1c-close_20261128_231728/`.

### 27.12 Approved development governance policy (risk-based)

| Level | Applies to | Required controls |
|---|---|---|
| **1 — Routine** | Documentation, read-only inspection, non-database source changes | Git recovery or affected-file protection; no database backup for read-only or non-database changes; targeted verification only |
| **2 — Functional** | Functional source changes, controlled synthetic data changes, focused UAT | Risk-based source and database protection; reuse verified backups where appropriate; a fresh backup only when recovery requirements justify it; focused functional and integration testing |
| **3 — Critical** | Migrations, privilege or authentication changes, production-affecting or irreversible work | Fresh verified backup; explicit approval; rollback plan; appropriate security and data-integrity verification |

**General rules:**
- Avoid repeated scans, backups and infrastructure checks.
- Preserve uncommitted work.
- Minimize AI token consumption.
- Consolidate governance updates at milestones.
- No unauthorized Git writes, migrations, privilege changes or deployment.
- Stop on critical security or data-integrity failures.

### 27.13 Next milestones (PLANNED; not authorized)
- **PAY-M2A Payroll Policy:** a company payroll policy with effective dates (sections 3, 6 and 14.1: PAY-Q2, Q4, Q5, Q7) and a pure payable-day and proration calculator.
- **PAY-M2B Payroll Inputs:** approved flat OT inputs and the `submit_payroll_input` / `approve_payroll_input` grants (D5, J1).
- Open payroll design items are listed in section 11 of the master handover.

## 28. PAY-M2A-1: payroll policy and calculation decisions; PAY-M2A-S1 calculation engine (2026-11-29)

Append-only. Sections 1–27 are unchanged. The PAY-M2A-0 and PAY-M2A-0F read-only inspections were accepted by the Product Owner. **The Product Owner explicitly approved P1–P9 and U1, U3, U4, U6, U10, U11 and U12.** U2, U5, U7, U8 and U9 were not approved as originally worded: each was replaced by the more detailed P decision named below.

### 28.1 Source facts these decisions rest on (PAY-M2A-0 / 0F, source inspection)
- **Day results ignore employment episodes.** Attendance day results are created from the schedule (roster entries, dated or undated default shift assignments, calendar non-working days) with no employment-episode check. Results can therefore exist before joining, after the last working date and during gaps.
- **Finalization checks the schedule only.** It requires a result for every schedule-expected day, not for every employment-eligible day.
- **Handoff lines carry dates.** Finalized handoff lines are immutable and dated, and they carry the day class and up to two leave requests (a full day may combine two half-day leaves of different types).
- **Totals alone are not enough.** The copied per-employee intake counts can't establish eligible days, segment boundaries or leave types.
- **No leave payment flag yet.** `leave_types` has no payment treatment.
- **Grant keys need a migration.** The grant table's `action_key` CHECK is a fixed list, so a new grant needs a migration.
- **No calendar-month rule in the schema.** `payroll_periods` doesn't enforce calendar months.

### 28.2 Approved decisions

| ID | Decision |
|---|---|
| **U1** | A dedicated company-scoped grant, `manage_payroll_policy`, maintains the payroll policy. It is separate from `manage_salary_structure` and is never assigned automatically |
| **U3** | One policy version applies to a whole payroll period: the version in effect on `period_start`. No mid-period policy change in Phase 1 |
| **U4** | Payroll calculation is refused for any period that is not exactly one calendar month. No schema change. The existing 14-day Oct 1–14 test-database period stays intake-only evidence |
| **U6** | Other-status days, and half-leave days whose worked half is incomplete, need an HR decision (the same path as incomplete days, PAY-M3). They are never assumed paid or unpaid |
| **U10** | Optional whole-taka net rounding is half-up, shown as a separate adjustment line (rounded net − net) |
| **U11** | A company with no applicable published policy version can't be calculated. No implicit defaults |
| **U12** | Phased: PAY-M2A delivers the backend policy, API and calculator; the React Payroll Policy screen is a separate follow-up gate |
| **P1** | **Fixed 30 days uses F3:** prorated earning = M × max(0, E ÷ D − U ÷ 30), per segment |
| **P2** | The F3 zero floor is accepted as part of the approved formula. It applies to the segment factor only, never to net pay. The boundary outcomes in 28.6 are recorded as decision gaps; the formula isn't changed |
| **P3** | An employment-eligible day with no finalized handoff line blocks calculation and is listed for HR. It is never treated as unpaid |
| **P4** | Day results outside employment are ignored by payroll and reported. Attendance itself isn't changed in PAY-M2A |
| **P5** | Fixed-monthly earnings and ordinary recurring deductions are prorated by employment eligibility only (M × E ÷ D) and ignore unpaid attendance |
| **P6** | The segment contributions of a salary head are added exactly, and the head's total is rounded once, half-up, to 2 decimals |
| **P7** | Leave payment treatment is a nullable `leave_types.payment_treatment` (`paid` / `unpaid`), changed only through an audited action. Payroll results (PAY-M3) store the treatment applied to each line, so finalized runs never change |
| **P8** | Calculation is refused while any leave in the period uses a leave type whose treatment hasn't been confirmed (NULL). Existing leave types start unconfirmed |
| **P9** | Policy versions are month-aligned (`effective_from` is the 1st of a month), with a single editable draft stage (28.4) |

**How the unapproved U items were resolved:**
- **U2** (version model) → P9 and 28.4.
- **U5** (leave pay) → P7 and P8.
- **U7** (missing days, joining and leaving) → P3, P4 and 28.3.
- **U8** (`fixed_30`) → P1 and P2.
- **U9** (fixed heads in a partial month) → P5.

### 28.3 Approved calculation methods (company-wise policy)

Per employee and calendar month: D = calendar days in the month. The month is split into **segments**, each a run of employment-eligible days covered by one employment episode and one salary version. For each segment, E = its eligible days, U = its unpaid days (counted in half days), and M = a head's monthly amount.

| Head | Calendar days | Fixed 30 (F3) |
|---|---|---|
| Earning, prorated by payable days | M × (E − U) ÷ D | M × max(0, E ÷ D − U ÷ 30) |
| Earning, fixed monthly | M × E ÷ D | M × E ÷ D |
| Recurring deduction (always fixed) | M × E ÷ D | M × E ÷ D |

**Rules that apply to both bases:**
- **Eligibility:** only days within an employment episode (joining date to last working date, inclusive) are eligible. Rejoining gives separate segments, and gap days are excluded.
- **What counts as unpaid (U):**
  - resolved unpaid absence;
  - unpaid leave by leave-type treatment, with a half day as 0.5;
  - incomplete or other-status days that HR has decided are unpaid.
- **Refused inputs:** unresolved attendance, missing attendance and unconfirmed leave refuse the calculation (P3, P8, U6).
- **Exact arithmetic:** no binary floating point; rounding once per head (P6).
- **Validation:** negative inputs, overlapping or duplicate segment coverage, and unpaid days exceeding eligible days are rejected.
- **Out of scope here:** the zero floor never applies to net pay. Negative net pay is handled in PAY-M3.

### 28.4 Policy version lifecycle and permission (approved design; not implemented)
- **Table:** `payroll_policy_versions`. States `draft` → `published` → optionally `withdrawn`.
- **Draft:** at most one per company, editable and audited, never used by calculation.
- **Publish:** makes the row immutable (enforced by trigger). `effective_from` must be the 1st of a month and later than the start of any period that already has a calculated or finalized run.
- **Withdraw:** only for a published version that no run references and whose start date is in the future. The row is kept, never deleted.
- **Used versions:** permanently immutable.
- **Version selection:** the latest published, non-withdrawn version with `effective_from` ≤ `period_start` (U3); none means refuse (U11).
- **Run reference:** `payroll_runs.payroll_policy_version_id`, a company-scoped foreign key that is set exactly when `calculated_at` is set. Added in PAY-M3 with the results tables.
- **Permission:** `manage_payroll_policy` (U1), which needs the grant-CHECK migration.

### 28.5 PAY-M2A-S1 implementation (Level 2, database-independent)
- **Classes:** `App\Payroll\Calculation\PayableDayCalculator`, with value objects `PayrollMonth`, `SalarySegment`, `SegmentHead`, `HeadAmount`, `PayableDayResult`, the enums `CalculationBasis`, `HeadKind` and `HeadCalculation`, and `PayableDayCalculationException` (fixed reason codes; messages contain no amounts).
- **Arithmetic:** `Brick\Math\BigRational` (the dependency already used by `SalaryAssignmentRegistry`). The result is rounded with `toScale(2, HalfUp)` once per head total.
- **Tests:** `tests/Unit/PayableDayCalculatorTest.php` ran once: **13 tests, 138 assertions, all passed.** Each PAY-M2A-0F example is checked against the literal value, the calculator and an independent bcmath evaluation of the formula. No database was used.

### 28.6 Decision gaps found while testing (formula unchanged)
- **G1: an entirely unpaid February still pays under F3.**
  - With all eligible days unpaid, F3 pays 30,000 × (1 − 28/30) = **2,000.00** in a 28-day February and **1,000.00** in a 29-day February, although no day was paid. Calendar days pays 0.00.
  - The same applies to any segment in a month shorter than 30 days, in proportion.
- **G2: a 31-day month can pay nothing for a paid day under F3.**
  - With 30 of 31 days unpaid, F3 pays **0.00** although one day was paid (calendar days pays 967.74).
- **G3: what the zero floor actually does.** It removes only negative values (31-day months). It doesn't stop the short-month overpayment in G1.

The Product Owner should confirm that G1–G3 are acceptable, or approve a refinement in a later gate. Nothing was changed here.

### 28.7 Implementation dependencies (deferred; each needs its own gate)
1. Payroll policy tables, registry, API and the `manage_payroll_policy` grant migration (PAY-M2A-S2 / PAY-M2A-T).
2. The React Payroll Policy screen (U12).
3. `leave_types.payment_treatment` and the audited confirmation (P7, P8).
4. An employment-day and segment builder from episodes, salary versions and finalized handoff lines, including the P3 and P4 reporting.
5. The HR decision table for incomplete and other-status days and `dispose_incomplete_attendance` (PAY-Q3, U6).
6. The payroll run's policy reference, the results tables, negative-net handling, the Salary Register, approval and payslip (PAY-M3 to PAY-M6).
7. Flat OT inputs (PAY-M2B).

### 28.8 PAY-M2A-S1-F1: final calculation methods (F5 supersedes F3) (2026-11-29)

Append-only amendment. Sections 28.1–28.7 are kept as historical evidence. Where they differ, this subsection applies, and **F3 (P1, P2) and the F3 example values in 28.5–28.6 are superseded.** The PAY-M2A-F1 and PAY-M2A-F2 read-only reviews were accepted, and the formula design is closed.

**Approvals:** the Product Owner explicitly approved **F01–F09** in the PAY-M2A-S1-F1 gate. Their substance is recorded in the rules below.

**Calculation bases.** There are exactly two, configured per company through the payroll policy:

| Basis | Prorated earning (per salary head and rate group) | In plain words |
|---|---|---|
| **Actual Calendar Days** (`calendar_days`), the default for new policy drafts | M × P ÷ D | Daily rate = monthly salary ÷ days in the month. Every unpaid half day reduces pay by half a daily rate |
| **Fixed 30 Days, payable basis** (`fixed_30`, F5) | M × min(E ÷ D, P ÷ min(D, 30)) | Daily rate = monthly salary ÷ 30 (÷ 28 or 29 in February). Pay = payable days × daily rate, never more than the salary for the days employed |

Notation: M = monthly amount, D = calendar days in the month, E = eligible days, U = unpaid days (counted in half days), P = E − U. Fixed-monthly earnings and recurring deductions remain M × E ÷ D under both bases.

**There is no separate deduction-based method.** PAY-M2A-F2 showed that any rule which deducts the same amount for every unpaid half day, pays the full salary for a full month and pays zero for zero payable days must deduct M ÷ D per day, which is exactly Actual Calendar Days. No implicit policy fallback exists during calculation (U11 stands).

**Grouping rules:**
- E and U are added up per **salary head and numerically identical monthly amount** before the formula is applied. This works across salary versions and employment episodes.
- Equivalent decimal forms (`30000`, `30000.0`, `30000.00`) belong to the same group. Different amounts stay separate groups.
- Head category and calculation-type consistency is still enforced.
- Each head's group contributions are added exactly (Brick Math `BigRational`) and rounded once, half-up, to 2 decimals.
- Calendar days, fixed-monthly heads and deductions are linear, so grouping gives exactly the per-segment result for them. F5 needs grouping in 31-day months so that splitting the same rate into several segments can't change the result.

**Approved behaviour:**
- **Under both bases:** a full payable month pays the full salary, zero payable days pay zero, positive payable days pay a positive exact amount, and pay never exceeds the employment entitlement.
- **February:** F5 follows actual calendar days.
- **30-day months:** both bases give the same result.
- **31-day months:** under F5 up to one unpaid day (at most E ÷ 31 days) doesn't reduce pay. This is approved behaviour, not a defect.

**Revised approved examples** (BDT; Actual Calendar Days values unchanged):

| # | Case | Calendar days | F5 |
|---|---|---|---|
| 1 | Full February, 28 days | 30,000.00 | 30,000.00 |
| 2 | Full February, 29 days | 30,000.00 | 30,000.00 |
| 3 | 31-day month, 2 unpaid days | 28,064.52 | 29,000.00 |
| 4 | February (28), 2 unpaid days | 27,857.14 | 27,857.14 |
| 5 | 30-day month, joins on the 16th | 15,000.00 | 15,000.00 |
| 6 | Leaves on the 10th, 1 unpaid day | 8,709.68 | 9,000.00 |
| 7 | 31-day month, half unpaid day | 29,516.13 | 30,000.00 |
| 8 | Prorated basic / fixed-monthly allowance | 15,322.58 / 3,387.10 | 15,833.33 / 3,387.10 |
| 9 | Two salary versions | 22,133.33 | 22,133.33 |
| 10 | Rejoin, two employment periods | 15,483.87 | 15,483.87 |
| 11 | Fixed recurring deduction | 500.00 | 500.00 |
| 12 | 31-day month, 30 unpaid days | 967.74 | 1,000.00 |

**Implementation (PAY-M2A-S1-F1, Level 2, database-independent):**
- **Calculator:** `PayableDayCalculator` now calculates every head per rate group, using F5 for `fixed_30`.
- **Result metadata:** `HeadAmount::groups` reports each group's monthly amount, E, U, the factor actually applied, the exact contribution and its segment indexes. `PayableDayResult::segments` now describes inputs only; the earlier per-segment payable factor was removed so it can't be mistaken for the applied F5 factor.
- **Basis description:** `CalculationBasis` documentation updated.
- **Tests:** `tests/Unit/PayableDayCalculatorTest.php` was rewritten and ran once: **14 tests, 268 assertions, all passed.** It covers:
  - every example above, checked against an independent bcmath evaluation;
  - boundary cases in all four month lengths;
  - an exhaustive check over every month length, eligible-day count and unpaid half-day count. That check confirms the exact formula, the entitlement cap, zero and positive pay, full-month pay, strict reduction for calendar days and non-increasing pay for F5. It shows the 17 absorbed half-day steps fall only in 31-day months, within E ÷ 31;
  - same-rate grouping across versions and episodes, equivalent decimal amounts, separation of different rates and heads, round-once, and every existing rejection.
- No database, migration, dependency, build or server action was involved.

**Remaining integration dependencies:** as listed in 28.7. Next planned gate: **PAY-M2A-S2**, the payroll policy registry, schema source and API, with Actual Calendar Days as the draft default.

### 28.9 PAY-M2A-S2: payroll policy registry, schema source and API (2026-11-29)

Append-only implementation checkpoint. **Source only:** the migration has not been run, and the prepared database tests have not been run. Verification is PAY-M2A-T (Level 3, separate approval). No grant was assigned.

**Schema source** (`database/migrations/2026_11_29_090000_create_payroll_policy_versions.php`):
- **Columns of `payroll_policy_versions`:**
  - identity: `id` (ULID), `company_id`, `version_number` (unique per company), `revision`;
  - lifecycle: `state` (`draft` / `published` / `withdrawn`);
  - settings: `effective_from` (1st of a month, required once not a draft), `calculation_basis` (`calendar_days` default, `fixed_30`), `round_net_to_whole_taka` (default false);
  - provenance: created, updated, published and withdrawn actor and time, plus `withdrawal_reason`.
- **Indexes:** a partial unique index allows one draft per company. Another allows one *published* version per company and effective month, so resolution is never ambiguous; a withdrawn version frees its month.
- **Foreign key readiness:** (company_id, id) is unique for the PAY-M3 foreign key.
- **Guard trigger:**
  - inserts are always draft at revision 1;
  - identity and creation fields never change, and every update increments `revision` by exactly one;
  - the only transitions are draft → draft (edit), draft → published, and published → withdrawn (configuration unchanged);
  - every other change, every delete and truncation is refused (P0001).
- **Database-level "used" guard:** publishing or withdrawing is refused when a calculated or finalized run exists for a period starting on or after the version's effective month. A run counts as calculated when `calculated_at` is set or its state is `draft`, `finalized` or `superseded`.
- **Grant CHECK:** keeps all 11 existing keys and adds `manage_payroll_policy` (U1).

**Registry and resolver** (`App\Payroll\Policy\…`):
- **`PayrollPolicyRegistry`:** list, find, createDraft, updateDraft, publish and withdraw. Each lifecycle action runs in one transaction with:
  - the five-second lock timeout;
  - a per-company exclusive advisory lock (`PayrollPolicyLock`);
  - a row lock;
  - an `expected_revision` check (stale request → 409; never retried);
  - an audit event in the same transaction (`payroll_policy_draft_created`, `_draft_updated`, `payroll_policy_published`, `payroll_policy_withdrawn`);
  - safe database-error translation (`PayrollPolicyDatabaseErrors`: allow-listed constraints only; generic message plus reference otherwise).
- **Field handling:** unknown or system-set fields are refused under the fixed key `request`.
- **Publish:** needs a draft with an effective month that is later than the latest calculated or finalized period start and not already taken.
- **Withdraw:** needs a reason, a published version whose effective month hasn't started (company-local date), and no possible use by a calculated or finalized run.
- **`PayrollPolicyResolver::resolve(companyId, PayrollMonth)`:**
  - returns `ResolvedPayrollPolicy` (version id and number, effective month, basis, rounding) for the latest published version on or before the month's first day;
  - drafts and withdrawn versions are never selected;
  - if none applies it throws `PayrollPolicyUnavailable` (reason `no_published_policy`) and never substitutes defaults;
  - inside a transaction it takes the shared advisory lock.

**API** (auth → RequireCompanyContext → `RequireAttendancePayrollAction:manage_payroll_policy`; confirmed with `route:list`):
- `GET /api/payroll/policies` returns the HR labels of the two bases and the version list.
- `GET /api/payroll/policies/{id}`.
- `POST /api/payroll/policies` creates a draft (optional settings).
- `PATCH /api/payroll/policies/{id}` takes `expected_revision` plus settings.
- `POST …/{id}/publish` takes `expected_revision`.
- `POST …/{id}/withdraw` takes `expected_revision` and `reason`.
- Mutations accept a JSON body only and refuse query parameters.

**Prepared tests (not run; all need the migrated test database):**
- `tests/Feature/PayrollPolicyTest.php` (13 tests) covers draft defaults, exactly two bases, one draft per company, company isolation, update validation, revision conflicts, publication immutability, one published version per month, calculated-period protection, withdrawal eligibility, resolution across month boundaries, no applicable policy, withdrawn policies never resolved, audit atomicity, the missing grant, the API contract, and database-constraint enforcement.
- `PayrollSalaryStructureSchemaTest` expected grant list: one line updated to include the appended key.

**Implementation choices the requirements didn't spell out (for Product Owner review):**
1. Optimistic concurrency uses a `revision` counter with a mandatory `expected_revision` on every change.
2. A draft may have no effective month until publication.
3. There is no "discard draft" action. A draft can only be edited or published, so it can't block the company permanently.
4. Publication into a past month is allowed when no calculated or finalized run covers that month or later.
5. "Future" for withdrawal means the effective month starts after today in the company-local date (attendance-policy time zone, as the status report uses).
6. Policy endpoints aren't salary routes, so `ProtectSalaryResponses` doesn't apply. Responses contain no salary values, and errors use fixed messages.
7. The database role `hrms_uat_app` has no privileges on the new table or on payroll runs. Policy UAT will need a privilege gate.

**Remaining dependencies:**
- **PAY-M2A-T:** run the migration and the prepared tests on `proedge_new_hrms_test`.
- **PAY-M3:** add `payroll_runs.payroll_policy_version_id` (company-scoped foreign key, set with `calculated_at`). Calculation must resolve the policy inside its transaction. Until then the "used" guard stays conservative and period-based, not reference-based.
- The React Payroll Policy screen (U12).

### 28.10 PAY-M2A-T: test-database migration and targeted verification, controlled stop (2026-11-29)

Append-only. **Outcome:** the migration was applied to `proedge_new_hrms_test` and verified. The targeted batch passed **57 of 59** tests. The **2 errors are defects in the test code**: they expect the wrong revision number. The gate stopped there; nothing was re-run, and no further test was executed without approval.

**Product Owner approvals:**
- **D-S2-01:** revision-based concurrency.
- **D-S2-02:** drafts may have no effective month.
- **D-S2-03:** discarding drafts is deferred to Phase 2.
- **D-S2-04:** retrospective publication is allowed, with calculated-period protection.
- **D-S2-05:** the company-local date decides whether a policy is still in the future.
- **D-S2-06:** response protection, subject to safe-error verification.
- **D-S2-07:** a separate UAT database privilege gate.
- **R-S2:** all four safeguards.
- **T-GATE:** the Level 3 test-database migration.

**Preflight safeguards:**

| Item | Finding | Correction or evidence |
|---|---|---|
| **R-S2-01** resolver transaction safety | `pg_advisory_xact_lock_shared` is held until the caller's transaction ends, including when it is taken inside a savepoint | None needed. **PAY-M3 contract:** resolve the policy and store the run's immutable `payroll_policy_version_id` in the **same** calculation transaction, before commit |
| **R-S2-02** withdrawal protection | The trigger didn't check the future date, so a direct write could withdraw a current or past policy. For a company with no attendance policy, the registry used the application time zone (UTC) | Added `payroll_policy_company_today(company_id)` to the unexecuted migration: the attendance-policy time zone, or UTC+14 (the latest date anywhere) when the company has none. The server and application time zones are never used. The guard refuses withdrawal when the effective month is on or before that date. `PayrollPolicyRegistry::companyToday()` calls the same database function, so the application and the trigger can't disagree. Two tests added |
| **R-S2-03** rollback safety | `down()` throws before touching anything, so neither policy history nor `manage_payroll_policy` grants can be lost and the migration stays recorded | Comment only; not executed against the database |
| **R-S2-04** concurrency protocol | Both use the same company-scoped two-key advisory lock (`280400`, `hashtext(company_id)`): the registry exclusive, the resolver shared | **Live two-session check** (`lock_protocol.json`, no rows touched), described below. **PAY-M3 must** call the resolver inside its calculation transaction. Full payroll concurrency isn't claimed until PAY-M3 exists |

**Live two-session lock check:**
- a resolution's shared lock blocks an exclusive lock for the same company, but not for another company;
- two shared locks coexist;
- an exclusive lock blocks both shared and exclusive requests;
- a blocked wait ends with 55P03 under the lock timeout, which the registry turns into a 409;
- no advisory locks remain.

**Other preflight checks:**
- confirmed by source and covered by new tests: a draft stays editable after its month becomes unpublishable; retrospective publication can't change the policy of a calculated period; published configuration is immutable; drafts and withdrawn versions are never resolved; there is no implicit fallback;
- safe errors: a test covering forged SQL, file paths and markers in errors and the unknown-field, non-JSON and query-parameter API paths **passed**.

**Identity (read-only):**
- `proedge_new_hrms_test` at 127.0.0.1:5432, PostgreSQL 18.6, system ID 7694707497988598612, accepted by the local test-database guard;
- the configuration came from explicit environment variables: no URL, no `PG*`, `DATABASE_URL` or `HRMS_*` variables, and no config cache;
- 34 migrations applied, exactly one pending (`2026_11_29_090000_create_payroll_policy_versions`), 61 tables, no other sessions.

**Backup:** `backups/restricted/pay-m2a-t_20261129/proedge_new_hrms_test_pre_pay_m2a_t_20261128_204652.dump` (UTC timestamp).
- 479,931 bytes, SHA-256 `c90829e2010d2c2b229eb69ac8698daf8797ba5c66adfc3f0183e8835f3f6a53`;
- `pg_dump` exit 0; `pg_restore --list` reads 568 entries;
- the archive doesn't contain the new migration;
- the folder is restricted to the operator, Administrators and SYSTEM.

**Migration:** a guarded in-process runner re-checked identity, the exact pending set and the source hash `6b94bb5c…c0c3`, then ran only that file with `--path`. It took 231 ms, giving 35 migrations at batch 30.

**Schema check after migration:**
- `payroll_policy_versions` has 17 columns and every named constraint and index: one draft per company, one published version per month, (company_id, id) unique;
- both guard triggers are enabled, and the functions `payroll_policy_company_today`, `payroll_policy_versions_used` and `payroll_policy_versions_guard` exist;
- the grant CHECK holds all 12 keys (the 11 existing plus `manage_payroll_policy`);
- there are 0 policy rows and 0 `manage_payroll_policy` grants.

**Data integrity:**
- **After migration:** whole-row fingerprints of all 61 pre-existing tables are unchanged except `migrations` (+1 row). Audit events stay at 1,136. All 18 grants are unchanged by key. The salary tables are empty.
- **After the test batch:** the whole-database fingerprint and the schema-object fingerprint are identical to the post-migration state. No other sessions remain, and no test fixtures or grants persist.

**Targeted batch (run once):**

| Suite | Tests | Assertions | Errors |
|---|---|---|---|
| `PayrollPolicyTest` | 19 | 102 | **2** |
| `PayrollSalaryStructureSchemaTest` | 26 | 217 | 0 |
| `PayableDayCalculatorTest` | 14 | 268 | 0 |

There were no failures or skips.

**The two errors** are `test_only_unused_future_published_policies_can_be_withdrawn` and `test_a_withdrawn_policy_is_never_resolved`.
- **Cause:** the helper `publishAt()` creates and publishes without an edit, so the published version is at **revision 2**. Both tests sent `expected_revision` 3 (and 2 as the "stale" value), and the registry correctly returned its stale-revision 409.
- **Fix:** test code only. Use revision 2 for the current version and 1 for the stale case, with 3 after withdrawal.
- **Not verified yet:** registry withdrawal success, preserved history after withdrawal, refusal of a second withdrawal, the direct-write immutability of a withdrawn row, the refusal to withdraw a used future policy, and resolver exclusion of a withdrawn version.
- **Verified elsewhere:** direct-write refusal for current and past policies, and future direct withdrawal, passed in the R-S2-02 test.

**Remaining:**
- the test-code fix and one approved re-run of the policy suite;
- PAY-M3: the run's policy reference and the locking contract above;
- the separate UAT privilege gate (D-S2-07);
- the React workspace (PAY-M2A-UI), which waits for successful verification.

**Deviations:**
- My read-only state script failed once on a SQL typing error. It read nothing and changed nothing, and it was corrected before the identity check ran.
- No other environment was accessed.

### 28.11 PAY-M2A-T-F1: test revision correction, controlled stop (2026-11-29)

Append-only. **Outcome:** the revision correction worked, and `PayrollPolicyTest` ran once: **18 of 19 passed, 114 assertions, 1 error.** The remaining error is a second defect in the test code; the product is not at fault. The gate stopped as required, with no retry.

**Test-code correction** (`tests/Feature/PayrollPolicyTest.php` only; backup in `backups/source/pay-m2a-t-f1_20261129_025113/`):
- **Confirmed lifecycle:** `publishAt()` creates the draft at revision 1 and publishes it with expected revision 1, so it ends at revision 2; withdrawal brings it to revision 3.
- **Changes:**
  - successful and refused withdrawals now use revision 2;
  - the stale-conflict case uses revision 1;
  - the second-withdrawal refusal uses 3, and the direct-write immutability check uses 4;
  - assertions were added for the revisions, the unchanged states after refusals, and the state returned by the withdrawal.
- Nothing was removed or weakened, and no production code changed.

**Identity and baseline:**
- `proedge_new_hrms_test` at 127.0.0.1:5432, PostgreSQL 18.6, system ID 7694707497988598612, guard accepted, no config cache.
- 35 migrations, 0 pending, 0 policy rows, 0 `manage_payroll_policy` grants.
- The whole-database and schema fingerprints were identical to the accepted PAY-M2A-T post-test state, so the PAY-M2A-T backup `c90829e2…6a53` remains valid and no new backup was taken.

**Results:**
- **Verified:** resolver exclusion of a withdrawn policy (`test_a_withdrawn_policy_is_never_resolved` passed). In the errored test, all 10 assertions before the failure passed:
  - the correct stale-revision refusal;
  - refusal of past-policy and draft withdrawals;
  - successful withdrawal of an unused future policy (revision 3, trimmed reason, actor recorded);
  - preserved history;
  - refusal of a second withdrawal;
  - direct-write immutability of a withdrawn row (P0001).
- **Not verified:** the registry refusing to withdraw a future policy that a calculated run may have used.
  - **Cause:** the test leaves its draft in place, so the next `publishAt()` is correctly refused by the approved one-draft-per-company rule.
  - **Fix needed (test code only):** reuse that draft for the last scenario, or publish it before then.
  - **Related coverage that passed:** the database "used" rule for publication (the calculated-period protection tests).

**Data integrity after the run:** whole-database and schema fingerprints identical to before. 35 migrations, 1,136 audit events, 0 policy rows, 0 new grants, no open sessions.

**D-S2-08 (pending Product Owner decision):** for a company without an attendance-policy time zone, the company-local date currently falls back to UTC+14, the latest calendar date anywhere. This is conservative, but it hasn't been explicitly approved as a business rule. It is unchanged in this gate.

**Still required:**
- one approved test-code fix and re-run for the last scenario;
- PAY-M3: the run's policy reference and the shared-lock contract (28.10);
- the separate UAT privilege gate (D-S2-07);
- PAY-M2A-UI, which waits for complete verification.

### 28.12 PAY-M2A-T-F2: policy test isolation correction, verification complete (2026-11-29)

Append-only. **Outcome: PASS.** `PayrollPolicyTest` ran once: **20 of 20 passed, 123 assertions**, with no errors, failures or skips. Together with the PAY-M2A-T batch (`PayrollSalaryStructureSchemaTest` 26/217 and `PayableDayCalculatorTest` 14/268, not re-run), PAY-M2A test-database verification is complete.

**Test isolation correction** (`tests/Feature/PayrollPolicyTest.php` only; backup in `backups/source/pay-m2a-t-f2_20261129_025359/`):
- **The problem:** the used-policy scenario moved out of `test_only_unused_future_published_policies_can_be_withdrawn`. That test keeps an open draft, and the approved one-draft-per-company rule correctly refused the next publication. Its other 10 assertions are unchanged.
- **The new test,** `test_a_future_policy_that_a_calculated_run_may_have_used_cannot_be_withdrawn`, isolates the scenario:
  - it uses a fresh company with no draft;
  - it publishes the month three months ahead (revision 2), confirms that month is after the company-local date, and only then creates a calculated run for a later period.
- **Proving the refusal reason:** the withdrawal uses the current revision, a reason and a future month, so the only rule left to refuse it is the used-policy rule. The test asserts the exact used-policy message under `request`.
- **Proving nothing changed:** state, revision, effective month, withdrawal fields, `updated_at` and the audit history (created and published only) are unchanged. A direct database withdrawal of the same version is refused (P0001).
- No assertion was removed or weakened, and no production or migration code changed.

**Used-policy withdrawal protection: verified** at both the registry level and the database level.

**Identity, baseline and integrity:**
- `proedge_new_hrms_test` at 127.0.0.1:5432, PostgreSQL 18.6, guard accepted, no config cache.
- 35 migrations, 0 pending, 1,136 audit events, 0 policy rows, 0 `manage_payroll_policy` grants.
- **Before the run:** the whole-database and schema fingerprints matched the accepted PAY-M2A-T-F1 state.
- **After the run:** the whole-database and schema fingerprints were identical again. No test records, grants or sessions remain.
- The PAY-M2A-T backup (`c90829e2…6a53`) remains the recovery point; no new backup was needed.

**Still open:**
- **D-S2-08** (UTC+14 fallback), pending Product Owner decision.
- **PAY-M3:** resolve the policy and store the run's `payroll_policy_version_id` in the same calculation transaction under the shared advisory lock (28.10).
- **D-S2-07:** a separate UAT database privilege gate.
- **PAY-M2A-UI:** the React Payroll Policy workspace, which needs separate authorization.

### 28.13 PAY-M2A-UI: React Payroll Policy workspace (2026-11-29)

Append-only. **Frontend source only.** The TypeScript check and one build passed. **Not tried in a browser or against the live API**; no database was accessed and no server was started.

**Files** (existing ones backed up to `backups/source/pay-m2a-ui_20261129_025744/`):
- **New:**
  - `frontend/src/lib/payrollPolicyApi.ts`
  - `frontend/src/pages/RealSessionPayrollPolicyPage.tsx`
- **Modified:**
  - `App.tsx` (lazy route `/session/payroll/policy`)
  - `components/ShiftRosterLayout.tsx` (Payroll Management group built from per-grant entries)
  - `components/RealSessionLinks.tsx` (top link)
  - `lib/navigationAccess.ts` (`payrollPolicy` flag)

**Navigation and authorization:**
- "Payroll Policy" appears under Payroll Management, after Salary Assignment Status, only when `GET /api/payroll/policies` returns 200 (`manage_payroll_policy` in the active company).
- The Payroll Management group now appears when either the salary grant or the policy grant is held. Salary entries are unchanged and still need `manage_salary_structure`.
- No grant is created. A direct visit without the grant shows the fixed 403 message.

**Workspace:**
- **Overview:**
  - all published versions, by effective month;
  - an explicit "No published payroll policy" warning when there are none;
  - the draft summary;
  - a note that the server decides which published version applies to each month.
- **Draft configuration:**
  - the two approved methods with their HR labels and descriptions ("Actual Calendar Days", the default for new drafts only, and "Fixed 30 Days — Payable Basis");
  - a month picker (a draft can be saved without a month);
  - whole-taka net rounding;
  - Create draft, or Save Draft (changed fields only);
  - Review & Publish: a confirmation dialog, enabled only for a saved draft that has a month.
- **Policy history:** version, state, effective month, method, rounding, timestamps, withdrawal reason, user IDs in a tooltip. Published and withdrawn rows are read-only; client-side paging, 10 per page.
- **Withdrawal:** a dialog with a mandatory reason (at most 500 characters) that explains the unused-future-policy rule, which the server enforces.
- **Not provided:** draft discard (D-S2-03), and any date rule or fallback computed in JavaScript (D-S2-08).

**API integration:**
- The six existing routes, using the response contract confirmed by `PayrollPolicyTest`.
- `expected_revision` on update, publish and withdraw; JSON body with `X-XSRF-TOKEN`; no query parameters.
- One in-flight action at a time; no retries.
- 401 (with Sign in), 403, 404, 409, 419, 422 (field-labelled, server-approved messages), 429 and unexpected failures map to fixed messages. Raw bodies are never shown, and responses are validated before use.

**Company isolation and stale revisions:**
- `ShiftRosterLayout` unmounts the page when the active company changes or can't be confirmed. Unmounting aborts in-flight requests and drops late responses, and only the newest list request may update the page.
- Every write targets a version loaded under the current company, and the server scopes it to the session company, so a previous company's draft can't be submitted elsewhere (it gets 404).
- A 409 keeps the unsaved values, disables saving and publishing, and offers "Refresh and review". Nothing is resubmitted automatically.

**Verification:**
- `tsc --noEmit` passed.
- `vite build` passed: the page is a 10.7 kB chunk, with the usual large-chunk advisory.
- `frontend/dist` (git-ignored) was regenerated. A UAT preview, if one is running, serves it, but no UAT account holds the grant and the UAT database has no policy table (D-S2-07).

**API gaps (reported, not worked around):**
1. **Applicable policy:** the API doesn't expose the company-local current month or which version applies, so the page can't show "the policy that applies now". Doing so needs a small, separately approved read field or endpoint that uses the backend resolver.
2. **Label mismatch:** the controller's `calculation_basis_label` texts ("Actual calendar days", "30-day month (payable days)") differ from the approved labels. The page uses the approved labels by value; aligning the backend text needs a backend gate.
3. **Provenance:** it shows user IDs only, because the API returns no names.
4. **Extra request:** the navigation probe adds one `GET /api/payroll/policies` per page load.

**Still open:**
- browser and live-API UAT;
- D-S2-08 (UTC+14 fallback);
- PAY-M3: policy reference and shared-lock contract;
- D-S2-07: the UAT database privilege gate.
