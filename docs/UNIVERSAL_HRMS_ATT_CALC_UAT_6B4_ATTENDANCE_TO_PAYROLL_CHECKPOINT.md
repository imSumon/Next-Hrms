# Universal HRMS — ATT-CALC-UAT Gate 6B-4: Attendance-to-Payroll UAT Checkpoint

Status date: 2026-11-18. Gates 6B-4A to 6B-4K (ATT-CALC-UAT-21 onward), with the payroll intake preflight (Gate 6B-4L).

Scope and evidence level:
- Database: `proedge_new_hrms_test` only (local PostgreSQL 18.6, 127.0.0.1:5432).
- Company: UAT-ATL (`01M7JKT6R0X8NN1KAXD8BJES7W`), synthetic garments dataset `database/uat/atl_garments_v1.php`.
- **Not touched:** the development (`proedge_new_hrms`) and UAT (`proedge_new_hrms_uat`) databases, both still unmigrated for this work.
- Every write was approved gate by gate by the Product Owner and carried out in the running local app through demo sign-in. The only exception is one console grant command.
- Each step is marked **browser-verified** (done in the app and seen) or **database-verified** (checked with read-only queries afterwards). Both apply to every write below.
- This document records evidence. It does not change any earlier UAT finding.

## 1. Outcome

The full chain worked end to end on synthetic data:

1. An overlapping punch was attributed and independently approved.
2. The affected days were recalculated.
3. Three outage arrivals were recovered through independent missing-punch approval.
4. The October 1–14 period was finalized.
5. One handoff to payroll was exported with 280 lines.

Payroll has **not** taken in the handoff.

| Item | Final value |
|---|---|
| Attendance period | `01M7JQRENB1ANYDTW749SBHB8A`, 2026-10-01 to 2026-10-14, **finalized** by `uat.payroll@` at 2026-11-18 17:26:17 UTC |
| Payroll handoff | `01M7QV8Y7H7WGA6NT0H5DDKZW6`, **exported** 2026-11-18 17:29:04 UTC by `uat.payroll@`, 20 employees, 280 lines |
| Line totals | P 238, O 20, H 19, A 2, HW 1; present 238, non-working 40, incomplete 2; late 1,200 s; early 0 s |
| Version references | 280 of 280 lines point to the day's current version, and status, incomplete, late and early all match |
| Attendance fingerprint | `555e9e814fb733bbd72fffe0fbc738df`, unchanged from before finalization through after the handoff |

The fingerprint is the md5 of the 280 current versions for UAT-ATL in October 1–14. They are ordered by employee ID, then work date. Each row is `employee_id|work_date|version_id|status_code|incomplete|late_seconds|early_seconds|generation_kind`, and rows are joined with newlines.

## 2. Gate log

| Gate | Action | Result | Audit change |
|---|---|---|---|
| 6B-4A | Fresh backup of the test database | `backups/proedge_new_hrms_test_pre_att_calc_uat_21_20261118_163647.dump`, 419,387 bytes, SHA-256 `5cab5b5d3a01a9d9682db26835d7fe736704a9ab2b9e54d042b0a8faa24db859`; custom-format archive; includes the punch-attribution migration | none |
| (between gates) | A demo login as `uat.operator@` at 16:39:55 UTC that the agent did not make | Found as a precondition mismatch, reported, then accepted as the new baseline | +1 (1,111 → 1,112) |
| 6B-4B | `review_punch_attribution` granted to `uat.resolver@` with the audited console command | 17 → 18 grants | +1 (1,113) |
| 6B-4C | Operator submitted punch attribution `01M7QS4BV9VRV31EARGSWBM1W7` | ATL-1020 punch `01M7JQRC5Y4R2DTNEENCECGHSW` (2026-10-06 07:08) requested for **2026-10-05** | +2 (1,115): login, submitted |
| 6B-4D | Resolver approved the attribution | approved 16:58:46 UTC; requester ≠ decider | +2 (1,117): login, approved |
| 6B-4E | ATL-1020 calculated for 10-05 and 10-06 ("Process one day") | 10-05 **P** (18:49 in, 07:08 out, Security Night); 10-06 **A**, IN missing, 19:08 counted as OUT | +2 (1,119): two calculations |
| 6B-4F | Read-only search for evidence of an ATL-1020 10-06 arrival | **No arrival time is documented**; the fixture sets that day's arrival to `null` | none |
| 6B-4G | Operator submitted three S9 missing-IN requests | ATL-1009 07:53, ATL-1010 07:54, ATL-1012 07:55 on 2026-10-07 | +4 (1,123): login, three submissions |
| 6B-4H | Resolver approved all three | each recalculated immediately to **P**, late 0; one new version each | +7 (1,130): login, 3 request decisions, 3 automatic recalculations |
| 6B-4I | Read-only closing preflight | 280/280 days; no blockers; nothing stale | none |
| 6B-4J | `uat.payroll@` finalized October 1–14 | finalized; fingerprint unchanged | +2 (1,132): login, finalized |
| 6B-4K | `uat.payroll@` exported the payroll handoff | 1 handoff, 280 lines | +1 (1,133): exported |

Audit events went from 1,110 at the start of the browser UAT to **1,133** at handoff: 23 events in total. That includes the earlier read-only browser UAT login (1,111) and the login nobody claimed (1,112).

## 3. Attendance results

| Employee and date | Before | After | Basis |
|---|---|---|---|
| ATL-1020 2026-10-05 | no result (refused: punch shared by two dates) | **P**, version `01M7QSXAVSFNR7GKXYMKFEWH65` | approved attribution |
| ATL-1020 2026-10-06 | no result (refused) | **A**, missing IN, version `01M7QSZ5KTHWQHQGE02RY6XVAY` | single punch counted as OUT; no evidenced arrival |
| ATL-1009 2026-10-07 | A, version `01M7N9727DD9H3JSYAZN3JZEQM` | **P**, version `01M7QTJ41VZRTT1NWBCB3S37EN` | request `01M7QTCBAEVEKY2G3T3ADHAR2G`, 07:53 |
| ATL-1010 2026-10-07 | A, version `01M7N972Y6RXSK7ZFFNB74G4XG` | **P**, version `01M7QTJS7YPT6N4WD5WH8N1CY6` | request `01M7QTCMT3A0F1SCZ9A5EDTBEH`, 07:54 |
| ATL-1012 2026-10-07 | A, version `01M7N974EYDDHG9KFYCF0XM0SF` | **P**, version `01M7QTKC15PG42CHFE977K6TN8` | request `01M7QTCW1V1MR8W32DJ0QPKH28`, 07:55 |
| ATL-1006 2026-10-05 | A, missing OUT | **A**, unchanged (`01M7N9705G9CHNXRDDV3AW6851`) | no evidenced departure; accepted by the Product Owner as a synthetic UAT outcome, **not** an in-app HR acknowledgement |

- **S9 evidence** (synthetic, from the fixture's outage-recovery section): "Device GZP-01 offline 2026-10-07 07:00–10:00; arrival times confirmed by line supervisors; approved by HR."
- **Attribution evidence** (synthetic): fixture line 112 marks the 07:08 punch as the Security Night punch-out.
- **Approved arrival times** are stored on the day's version, not as punches. Raw punches stayed at 492 throughout.

## 4. Preservation checks run at every gate

Each gate compared the following before and after:
- totals for companies, users, policies, results, versions, periods, grants, punches and audit events;
- the UAT-ATL and UAT-ISO subsets;
- the whole-row fingerprints from `UatFixtureSeeder` and `UatProvisioner`;
- per-table hashes that stay stable when columns are added, for policies, versions, results, punches and grants;
- full-row hashes for employees, punch identities, periods, roster candidates, missing-punch requests, handoffs and audit events.

Every difference was the one the gate intended. The working tree stayed at the same 286 uncommitted entries throughout.

| Count | Start (6B-4A) | End (6B-4K) |
|---|---|---|
| Attendance results | 286 | 288 |
| Result versions | 291 | 296 |
| Punch events | 492 | 492 |
| Action grants | 17 | 18 |
| Punch attributions | 0 | 1 (approved) |
| Missing-punch requests | 2 (another company) | 5 |
| Attendance handoffs and lines | 2 / 4 (another company) | 3 / 284 |
| Audit events | 1,111 | 1,133 |

## 5. Payroll intake preflight (Gate 6B-4L, read-only)

- **Handoff state:** `exported`, 280 lines for 20 employees. No payroll run has taken it, and no attendance inputs come from it. UAT-ATL has no payroll periods or runs.
- **Workflow:** three steps, all behind `RequireAttendancePayrollAction:consume_attendance_handoff`. The only UAT-ATL holder is `uat.payroll@`. The UI is the "Payroll intake" section of the attendance periods page.
  1. `POST /api/payroll/periods`: opens a payroll period.
     - It must start on a date no other payroll period in the company starts on.
     - To take this handoff it must cover **exactly** 2026-10-01 to 2026-10-14.
     - Creates 1 `payroll_periods` row and 1 audit event.
  2. `POST /api/payroll/periods/{id}/runs`: starts a run with the chosen input keys (14 attendance count keys are available).
     - Creates 1 `payroll_runs` row (`in_progress`), one `payroll_run_declared_inputs` row per key, and 1 audit event.
     - The database allows only one in-progress run per payroll period.
  3. `POST /api/payroll/runs/{id}/attendance`: takes the handoff.
     - Checks: the run is in progress and declares attendance inputs; the handoff is exported; the attendance period is finalized; the dates match exactly.
     - Re-adds the lines and **refuses on any mismatch** with the handoff header.
     - Writes one `payroll_run_attendance_inputs` row per employee per declared key (20 × number of keys), each a copied value of at least 0 that can't be changed afterwards.
     - Sets the handoff and time taken on the run, and writes 1 audit event.
- **No salary calculation:** intake only copies attendance counts. There are no salary, payslip, earning or deduction tables, and nothing turns a run into `draft` or `finalized`; those states are allowed by the database but never set by any code.
- **Duplicate protection:**
  - Repeating step 3 with the same handoff returns the run unchanged.
  - A different handoff is refused.
  - The database forbids duplicate input rows (unique on run, employee and input key).
  - Nothing at database level stops a *different* run from taking the same handoff. In practice it can't happen, because each payroll period allows only one in-progress run and payroll period start dates are unique.
- **Reopening attendance:**
  - Any exported handoff for the period is marked superseded, and runs that are in progress or draft are superseded.
  - It is **refused** if a finalized payroll run used the handoff, which no code can produce yet.
  - Handoff lines and copied inputs can't be changed or deleted.
- **Backup:** the 6B-4A backup is valid but predates every write in Gates 6B-4B to 6B-4K. Before payroll intake, take a **new backup** so the finalized-and-handed-off state can be restored.

## 6. Outstanding gaps (Product Owner decisions; none fixed here)

Product policy:
1. Days that are A with a missing side **don't block** finalization. There's no in-app way for HR to acknowledge one or decide what happens to it. The only formal option, a status correction, changes the status.
2. A missing-punch request has no separate evidence field; evidence is written into the reason.
3. October 1–14 is a 14-day synthetic period, not a calendar month. Any length is allowed, so payroll would see 14 days only.
4. The fixture's S8 note (`atl_garments_v1.php` line 262) still says both dates are refused. It predates punch attributions.
5. The run states `draft` and `finalized` exist with no workflow behind them, and there's no salary calculation. Whether that's in Phase 1 is undecided.

Authorization and separation of duties:
6. Deciding a status correction needs only punch-recording writer access (not the requester), while missing-punch review needs `review_missing_punch`. Corrections need a dedicated grant.
7. The same user (`uat.resolver@`) approved the attribution and ran the recalculation. That's allowed, but worth a policy decision.
8. A demo login as `uat.operator@` happened at 16:39:55 UTC outside any agent action, most likely from someone using the local demo-login page. It's recorded in the audit trail but its origin is unexplained.
9. The page has no way to know a user's grants. So Approve and Reject show for an operator without the grant, and Finalize looks active for users who can't use it; the server refuses with 403 either way.

Reporting and user interface:
10. The "Punch days without a result" list shows the internal employee ID instead of the employee code.
11. `GET /api/company/context` returns 500 because the route is outside the company-context middleware group.
12. The authorize command's help text doesn't list `review_punch_attribution`; the command does accept it.
13. On the single-process local server, the overlap list and finalization each take about 30 seconds.
14. The processor remembers whether the attribution table exists for the life of a PHP process. A long-running worker started before a migration needs a restart.

Environment and release:
15. The development and UAT databases aren't migrated for single-punch classification or punch attribution.
16. All work, about 286 entries, is uncommitted.

## 7. Proposed next controlled gate

**Gate 6B-4M (proposed): back up first, then take the handoff into payroll.**
1. Take a new backup of `proedge_new_hrms_test` and verify its archive format and SHA-256.
2. As `uat.payroll@`, open payroll period 2026-10-01 to 2026-10-14 with a clear label.
3. Start one run with a minimal declared input set agreed by the Product Owner (for example, days handed over, present days, absent or incomplete days, non-working days, late seconds).
4. Take handoff `01M7QV8Y7H7WGA6NT0H5DDKZW6` once.
5. **Verify:**
   - 20 × (number of keys) copied inputs;
   - the input values add up to the handoff header totals;
   - the run is linked to the handoff;
   - the attendance fingerprint and the handoff are unchanged;
   - exactly 4 audit events: period, run, attendance taken and one login.

## 8. Gate 6B-4M: payroll attendance intake (executed 2026-11-18)

Added after Gate 6B-4M was carried out. Sections 1–7 above are kept as written; the gate proposed in section 7 is the one recorded here.

### 8.1 Backup before intake
- File: `D:\Project -All\Proedge HRMS\backups\proedge_new_hrms_test_pre_att_calc_uat_payroll_intake_20261118_173926.dump`, created 2026-11-18 17:39:26 UTC.
- Size 432,354 bytes; SHA-256 `96fddf9347f89c08e3726550713740aff99462d044c50aeef2abd64f468f4367` (confirmed separately with `sha256sum`).
- `pg_dump` exit 0; `pg_restore --list` exit 0, with 504 entries, the `PGDMP` custom-format header and PostgreSQL 18.6.
- All core tables and their data are present, and migration `2026_11_18_120000` is included.
- The attendance fingerprint at backup time was `555e9e814fb733bbd72fffe0fbc738df`.

### 8.2 What was done (all as `uat.payroll@`, each once, each checked in the database before the next)

| Step | Record | Detail |
|---|---|---|
| Open payroll period | `01M7QVX0K07CG36CCS92XZPSM2` | 2026-10-01 to 2026-10-14, label "UAT-ATL synthetic UAT payroll period 2026-10-01 to 2026-10-14" |
| Start run | `01M7QVXB31D52E26X7RRQBJXR4` | run 1, `in_progress`, `uses_declared_attendance` |
| Inputs declared on the run | 5 | `attendance.day_count`, `attendance.present_days`, `attendance.absent_or_incomplete_days`, `attendance.non_working_days`, `attendance.late_seconds` |
| Take attendance | handoff `01M7QV8Y7H7WGA6NT0H5DDKZW6` | taken 17:40:26 UTC; response confirmed newly taken; this is the only run using the handoff |

No new login was needed: the `uat.payroll@` session from Gate 6B-4J was still active.

### 8.3 Reconciliation
- **100** copied values: 20 employees × 5 inputs, no duplicates, all referencing the handoff.
- Recounting each employee from the 280 handoff lines gave **0 mismatches**.

| Input | Sum of copied values | Handoff total |
|---|---|---|
| Days handed over | 280 | 280 lines |
| Present days | 238 | 238 |
| Absent or incomplete days | 2 (ATL-1006, ATL-1020) | 2 |
| Non-working days | 40 | 40 |
| Late seconds | 1,200 (ATL-1005) | 1,200 |

### 8.4 Audit events: 1,133 → 1,136 (+3, all by `uat.payroll@`)
- `01M7QVX0KG2KGXVM0K1EYT9GK6`: `payroll_period_created` (17:40:02 UTC)
- `01M7QVXB46T9WQHEKSXSCWTQHS`: `payroll_run_created` (17:40:13 UTC)
- `01M7QVXQT2QNN3M9J7FGADTW9C`: `payroll_attendance_taken` (17:40:26 UTC)

### 8.5 Preservation
- The attendance fingerprint is unchanged (`555e9e814fb733bbd72fffe0fbc738df`), and the period is still finalized.
- The handoff header is unchanged, and the hash of its 280 lines is unchanged (`885b7e6c2b3f98a1a0de3b4def1024b4`).
- Unchanged: results (288), versions (296), punches (492), grants (18), employees, rosters, attributions and missing-punch requests.
- The other company's payroll run `01M5A45MT0P6G7W1VY5MSXMK28`, its handoffs and its periods are unchanged.
- Payroll totals: periods 2 → 3, runs 1 → 2, declared inputs 4 → 9, copied values 4 → 104.
- **No salary calculation or run finalization:** the run is still `in_progress` with no calculated user or time recorded, and there are 0 runs in `draft` or `finalized` anywhere.

### 8.6 What is still missing in payroll
1. There is no salary structure, earnings or deductions model; the payroll tables are periods, runs, declared inputs and copied attendance values only.
2. There is no calculation: `payroll_runs.calculated_by_user_id` and `calculated_at` exist but nothing fills them.
3. The `draft` and `finalized` run states are allowed by the database, but no code sets them. So there's no review, approval, finalization or locking of a payroll run.
4. There's no salary register and no payslip.
5. Because the run isn't finalized, reopening attendance is still allowed and would mark this run and the handoff as superseded.
6. The synthetic period is 14 days. Monthly payroll semantics, such as payable-day basis and proration, are not defined.

The proposed Phase 1 payroll development milestones are kept apart from this UAT evidence and await Product Owner approval.
