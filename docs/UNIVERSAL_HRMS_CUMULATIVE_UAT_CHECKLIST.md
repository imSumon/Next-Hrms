# Universal HRMS — Cumulative UAT Checklist

**Status: NOT STARTED.** Manual UAT begins only after the Phase 1 modules are integrated, essential workflows work end to end, automated tests pass, and a release candidate is prepared. Items are added as each milestone lands. Nothing here has been executed.

Environment for the release candidate: to be named at the time. Use synthetic or approved data only.

## ATT-SETUP-01 — Company attendance setup

Automated coverage: `tests/Feature/AttendanceSetupTest.php`, `tests/Feature/AttendanceSetupIntegrationTest.php`.

Preconditions: the user holds `manage_attendance_setup` and the punch-recording writer grant for the company; the company has employees and registered card identities.

- [ ] A user without `manage_attendance_setup` opening `/session/attendance/setup` sees the permission message and no setup data.
- [ ] Creating the policy (timezone, grace, late basis, early threshold, present and incomplete codes) shows the saved values after reload.
- [ ] Creating a day shift and a night shift, each with a first version, lists both with hours and effective dates.
- [ ] A night version marked as ending the next day is accepted; a day version ending before it starts is refused with a clear message.
- [ ] A version overlapping an existing one is refused with the conflicting dates in the message.
- [ ] A later version closes the open one the day before it starts; the earlier version shows its end date.
- [ ] A version starting on or before a calculated day, or inside a finalized period, is refused.
- [ ] Assigning a default shift to an employee appears in the assignment list.
- [ ] After punches, calculating a day shows present, late, missing-out, and overnight results that match the configured shift.
- [ ] The day result references the shift version in force on that date.
- [ ] Setup changes, card registrations, punches and calculations appear in the audit trail with the acting user.
- [ ] Switching to another company shows only that company's setup.

## ATT-ROSTER-01 — Shift & Roster Management

Automated coverage: `tests/Feature/RosterAssignmentTest.php`, `tests/Feature/RosterWorkflowTest.php`, `tests/Feature/RosterPunchWindowTest.php`.

Preconditions: the user holds `manage_roster` (and `manage_attendance_setup` for the schedule rule); employee-management members link accounts to employees and set departments.

- [ ] Shift & Roster menu shows Shift & Policy Setup, Employee Shift Assignment, Monthly Roster Planning and My Roster; the existing landing page, login and attendance pages still work.
- [ ] Bulk assignment to selected employees creates dated assignments; an overlapping employee is skipped with the conflicting dates.
- [ ] An assignment touching calculated days shows the impact list and only proceeds after confirmation; results are not recalculated.
- [ ] Ending an assignment earlier works; extending it is refused.
- [ ] Monthly roster shows employees by department with pagination and draft, published and imported status tags.
- [ ] New entries are drafts; drafts do not change attendance; publishing reports skipped entries (no shift version, adjacent-day overlap).
- [ ] A locked month refuses changes; reopening needs a reason and is audited.
- [ ] A linked employee sees only their own published roster in My Roster; drafts and imported rows never appear; future dates follow the company setting.
- [ ] Hybrid rule uses the published roster first, then the assignment; strict roster mode reports a missing published entry.
- [ ] Punch margins on a night shift capture early and late punches; a punch shared by two days is refused.

## ATT-CALENDAR-01 — Company holiday and weekly-off calendar

Automated coverage: `tests/Feature/CompanyCalendarTest.php`, `tests/Feature/CalendarAttendanceIntegrationTest.php`, `tests/Feature/AttendanceSetupTest.php` (holiday codes).

Preconditions: the user holds `manage_attendance_setup`; the policy has non-working status codes and, optionally, holiday codes.

- [ ] Shift & Roster menu shows Company Calendar; the other Shift & Roster pages, landing page, login and dashboard still work.
- [ ] Holidays and working-day exceptions can be added, edited and removed; the calendar view marks holidays, working days and weekly offs.
- [ ] Weekly-off rules can be added per weekday with an optional end date, ended earlier and removed; an overlapping rule for the same weekday is refused.
- [ ] Dates inside a finalized period cannot be added, changed or removed.
- [ ] A change touching calculated days shows the impact list and only proceeds after confirmation; results are not recalculated.
- [ ] Holiday and weekly-off days calculate with the non-working codes (holiday codes where set); punches are kept and listed under "Punches on non-working days" in the period report.
- [ ] A working-day exception makes a holiday or weekly off a normal working day; a published roster entry still wins over the calendar; draft roster entries are ignored.
- [ ] In strict roster mode a holiday or weekly off without a roster entry calculates as non-working and is counted as an expected day for employees with an assigned shift.
- [ ] The VTL roster-window policy is unchanged by the calendar.

## ATT-RECALC-01 — Controlled attendance recalculation

Automated coverage: `tests/Feature/AttendanceRecalculationTest.php`.

Preconditions: the user is the punch-recording writer for the active company; some days are already calculated.

- [ ] Shift & Roster menu shows Attendance Recalculation; other pages still work.
- [ ] A preview for up to 31 days lists each calculated day with its current and proposed result, outcome and reasons, and changes nothing.
- [ ] Finalized periods, approved corrections, pending corrections and pending missing-punch requests show as blocked.
- [ ] Recalculation needs a reason; changed days get a new version and the earlier version stays in the day history.
- [ ] If attendance changed after the preview, nothing is recalculated and a refreshed preview is shown.
- [ ] A day that cannot be calculated is reported as failed without stopping the others; a later preview and run completes it.

## ATT-BATCH-01 — Initial attendance processing

Automated coverage: `tests/Feature/AttendanceBatchCalculationTest.php`.

Preconditions: the user is the punch-recording writer for the active company; employees have shift assignments or published rosters.

- [ ] Shift & Roster menu shows Attendance Processing; other pages still work.
- [ ] A preview for up to 31 days shows Scheduled, Ready, Already Calculated, Blocked and Cannot Calculate counts and the proposed result per day, and changes nothing.
- [ ] Holidays, weekly offs and published rosters give the expected proposed result; draft rosters are ignored.
- [ ] Processing needs a reason and only creates results for days without one; already calculated days are left unchanged.
- [ ] Days in a finalized period are blocked.
- [ ] If attendance changed after the preview, nothing is processed and a refreshed preview is shown.
- [ ] A day that cannot be calculated is reported as failed; after fixing the cause, a new preview and run processes it.

## LEAVE-CORE-01 — Leave balance confirmation

Automated coverage: `tests/Feature/LeaveBalanceConfirmationTest.php`, `tests/Feature/LeavePositionRecordingTest.php`, `tests/Feature/LeavePositionOperatorUiContractTest.php`.

Preconditions: the migration is applied to the UAT database; one user holds the leave-position writer grant and a different user holds the leave balance confirmer grant (granted with `hrms:authorize-leave-balance-confirmer`). API only; there is no confirmation screen yet.

- [ ] A writer records a proposed position with start and end dates; the confirmer confirms it with a note; the position shows the confirmer, the time and the note, and is usable as an approved balance.
- [ ] The recorder, the last editor, a writer without the confirmer grant and a user with only membership flags cannot confirm.
- [ ] Excepted positions, positions without dates and positions overlapping an already confirmed period cannot be confirmed.
- [ ] A confirmed position cannot be edited; corrections are credit or debit movements with a reason.
- [ ] The balance lookup shows opening, credits, debits and available amounts only for confirmed positions and only for dates inside the period; movements recorded before confirmation are not counted.
- [ ] A movement can be reversed once, with the same amount and the opposite direction; reversals cannot be reversed.
- [ ] Confirmer grants are company-scoped; another company's positions and balances are not visible.

## LEAVE-CORE-02 — Leave application foundation

Automated coverage: `tests/Feature/LeaveRequestTest.php`, with LEAVE-CORE-01 regression.

Preconditions: the migration is applied to the UAT database; the company has an attendance policy, shift assignments or published rosters, and its calendar; a confirmed leave balance exists; approval levels are set with `hrms:set-leave-approval-levels`; approvers are granted with `hrms:authorize-leave-approver`; HR-assisted submitters with `hrms:authorize-leave-request-submitter`; the employee's account is linked to their employee record. API only; there are no leave screens yet.

- [ ] An employee applies for a date range; holidays, weekly offs and published roster days off are not charged; the request shows the chargeable days and the balance shows them as reserved.
- [ ] A half-day request covers one date and one half; both halves of a day can be requested separately; a full day overlapping a requested half is refused.
- [ ] Requests on non-chargeable dates may overlap; requests with no chargeable day are refused.
- [ ] Requests are refused without a confirmed balance, across a balance period end, beyond the available balance after reservations, inside a finalized attendance period, for a withdrawn leave type, or where the schedule cannot be resolved.
- [ ] One-level approval deducts the requested days once; rejection and withdrawal release the reservation.
- [ ] Two-level approval needs level 1 then a different level-2 approver; the deduction happens only after level 2.
- [ ] An approver cannot approve leave they submitted or their own leave.
- [ ] HR-assisted submission needs the submitter grant and records the submitter and the employee separately.
- [ ] An HR debit that would cut into pending reservations is refused.
- [ ] Changing the approval levels does not change requests already submitted.

## LEAVE-CORE-03 — React leave workspace (user-wise)

Automated coverage: `tests/Feature/LeaveWorkspaceUiContractTest.php`, `tests/Feature/LeaveRequestTest.php` (workspace endpoints), frontend type-check and build.

Preconditions: LEAVE-CORE-01 and LEAVE-CORE-02 preconditions; test users holding each grant separately in one company and at least one user in a second company.

**Employee (account linked to an employee record, no leave grants)**
- [ ] The Leave link opens My Leave; the menu shows only My Leave.
- [ ] My Leave shows each confirmed balance with confirmed, reserved and available-to-request amounts; a negative balance is shown in red with the reconciliation note.
- [ ] Applying for a full day, a first half and a second half works; holidays, weekly offs and roster days off inside the range show as not charged in the details.
- [ ] Backend messages appear unchanged for an unavailable balance, overlapping leave, a finalized period, a withdrawn leave type and an unresolvable schedule.
- [ ] The application details show the approval progress per level; a pending application can be withdrawn with a note; other states cannot.

**Level-1 approver / level-2 approver**
- [ ] Leave Approvals appears in the menu; the queue shows only the active company's applications waiting at the approver's levels.
- [ ] Approve and reject require a note; final approval reports the deduction; level 1 hands over to level 2.
- [ ] Approving an application the approver submitted, their own leave, or both levels as one person shows the refusal message.

**Leave balance confirmer**
- [ ] HR Leave shows Balance confirmation; proposed positions can be confirmed with a note; the confirmer who recorded or edited a position sees the maker-checker refusal.

**Leave writer**
- [ ] HR Leave, Leave Types and Opening Balances appear; the existing leave-types and leave-positions pages still load, including confirmed positions.

**HR-assisted submitter**
- [ ] HR Leave shows HR-assisted application; choosing an employee lists their confirmed balances; submission records the submitter and the employee separately; submitting for one's own employee record is refused.

**HR overview (writer, confirmer or submitter)**
- [ ] Employee leave overview filters by employee, status and dates and opens application details.

**Isolation**
- [ ] Switching company shows only that company's balances, applications and queues; a user without leave grants sees only My Leave or a not-linked notice.

## LEAVE-CORE-04 — Approved leave cancellation (user-wise)

Automated coverage: `tests/Feature/LeaveCancellationTest.php`, with LEAVE-CORE-01/02/03 and attendance-period regression.

Preconditions: the LEAVE-CORE-04 migration is applied; approved leave exists; a cancellation reviewer is granted with `hrms:authorize-leave-cancellation-reviewer`.

**Employee**
- [ ] An approved application shows Request cancellation; a reason is required; the leave stays approved and deducted while the request is pending.
- [ ] A pending cancellation request can be withdrawn with a reason; the leave stays approved.
- [ ] Leave inside a finalized attendance period shows the refusal message.

**HR-assisted submitter**
- [ ] The overview drawer offers Request cancellation on approved leave; the history shows the request as made by HR.

**Cancellation reviewer**
- [ ] HR Leave shows Cancellation queue; pending, approved, rejected and withdrawn requests can be listed.
- [ ] Approving cancels the leave, restores the days to the balance once and frees the dates for new applications; rejecting leaves everything unchanged.
- [ ] Deciding a cancellation the reviewer requested, or one for their own leave, is refused; an original leave approver can review.
- [ ] Calculated attendance days are shown as an impact pending review with a link to Attendance Recalculation; nothing is recalculated.
- [ ] A period finalized after the request blocks approval.

**Isolation and history**
- [ ] Another company's cancellation requests are not visible or decidable; the original approval, deduction and cancellation actions stay readable in the details.

## ATT-LEAVE-01 — Approved leave integration (user-wise)

Automated coverage: `tests/Feature/AttendanceLeaveIntegrationTest.php`, with the attendance, leave, payroll, roster and calendar suites.

Preconditions: the ATT-LEAVE-01 migration is applied (test database only so far); leave types are mapped in Attendance Setup; shifts used with half-day leave have a version with a half-day split; a conflict resolver is granted with `hrms:authorize-attendance-payroll-action` and the `resolve_attendance_leave_conflict` action.

**Attendance setup manager (`manage_attendance_setup`)**
- [ ] Attendance Setup lists every leave type under Approved leave in attendance; unmapped types show Not mapped; a full-day code is required and the half-day code is optional.
- [ ] Add a shift version with a half-day split in minutes after the start; a split at or beyond the shift length is refused; the split shows in the versions table and cannot be changed afterwards.
- [ ] An overnight version (ends the next day) accepts a split that falls after midnight.

**Attendance operator (punch-recording writer)**
- [ ] A full-day approved leave day calculates to the mapped full-day code with no late or early time, with or without punches; punches on the day stay visible and appear under Leave review as a warning.
- [ ] First-half leave measures arrival from the split and departure from the shift end; second-half leave measures arrival from the shift start and departure from the split; punches inside the leave half are not used.
- [ ] A half-day leave day with a missing worked-half punch keeps the half-day code and is flagged incomplete.
- [ ] A missing full-day or half-day mapping, or a missing split, refuses only that day with a message naming what to configure; other days calculate.
- [ ] Legacy roster-window (VTL) days apply full-day leave; half-day leave on such a day is refused with the documented message.
- [ ] Attendance Processing creates leave results for uncalculated days without any pending leave change.
- [ ] After a leave approval or cancellation, already calculated days appear under Leave changes waiting for attendance on Attendance Recalculation; the preview shows Leave as the change; recalculating clears them.
- [ ] Approving or cancelling twice never lists a day twice; a cancellation before recalculation replaces the pending approval item.
- [ ] Two separately approved half-day requests on one date calculate to the company combined leave status code (set under Two approved half days on one date), count as one leave day with two half-day units, and keep both requests; cancelling either half and recalculating leaves the other half-day result.
- [ ] Approved leave on a calculated day later made a holiday or weekly off clears on recalculation with the non-working-schedule reason; the leave stays approved and deducted, and the report shows it under Leave review.
- [ ] With wide punch margins, a punch or missing-punch time nearer the far end of the leave half is not used for the worked half; a missing-punch request inside the leave half is refused.
- [ ] The attendance dashboard shows On approved leave and Half-day leave apart from Calculated absence; late and early figures of the worked half still count.
- [ ] A correction kept after a cancellation counts no leave in the report, handoff or payroll and shows the "no longer approved" warning; still-approved leave keeps its quantity under a correction.

**Conflict resolver (`resolve_attendance_leave_conflict`)**
- [ ] A day held by an approved correction shows Correction decision; recalculation is blocked with the Keep or Supersede message.
- [ ] Keep Correction and Supersede Correction both require a reason; Supersede creates a new current result with the leave applied and keeps the correction in the day history; Keep leaves the correction current.
- [ ] Without the grant the buttons are not offered and the endpoints are refused.

**Period finaliser and payroll intake**
- [ ] A period with pending leave changes cannot be finalized; the blocker names the count.
- [ ] The report and handoff show leave and half-day leave counts; half-day units equal two per leave day plus one per half-day leave day and the buckets reconcile.
- [ ] A payroll run declaring the leave inputs copies leave days, half-day leave days, half-day units and incomplete half-day leave days per employee.

**Isolation**
- [ ] Another company's leave changes, mappings and decisions are not visible or reachable.

## Phase 1 integrated attendance and leave UAT — execution order

Setup uses only the UAT companies UAT-ATL and UAT-ISO from `database/uat/phase1.php`. `php artisan hrms:uat-provision` and `php artisan hrms:uat-attendance-policy-fields` preview by default and write only with `--apply --operator=… --reason=…`. Generated passwords go to a restricted file outside the repository and are never printed.

1. Complete UAT setup: back up the database; run `hrms:uat-provision` as a preview, then with `--apply`. As the HR user, create departments, employees, department and member links, leave types and mappings, the attendance policy and combined code, shifts with split and margins, default shifts and the calendar. Then run `hrms:uat-attendance-policy-fields` as a preview and with `--apply`, and register punch identities.
2. Scenario 3: record opening balances and have a different user confirm them.
3. Scenario 4: employees apply and the approver approves the planned leave.
4. Scenario 2: import punches, then run Attendance Processing. Days with leave already approved calculate with leave and create no leave impacts.
5. Remaining scenarios in dependency order: half-day lateness, the two half days on one date, overnight, retroactive approval, cancellation, Keep and Supersede, the non-working schedule change, missing punch, finalization blockers, payroll handoff, then isolation and unauthorized access.

Payroll reconciliation compares the handoff with the effective leave results at handoff time, not with the original leave applications:
- Leave kept under an approved correction counts while the leave is still approved.
- Cancelled leave counts nothing, even when a kept correction still refers to it.
- Approved leave on a day that became non-working counts nothing; the leave stays deducted and appears under Leave review.
- Two half days on one date count as one leave day with two half-day units.
- Half-day units always equal two per leave day plus one per half-day leave day.

## Open items to confirm before UAT

- Default shift assignments have no effective dates; a change affects later recalculation of open days.
- Employees are not linked to departments.
- Overnight punch window is limited to the exact shift start and end.
- Recalculation uses the punch-recording writer grant; a dedicated recalculation grant would need a migration.
- Recalculation only revisits days that already have a result; Attendance Processing creates results only for scheduled days without one.
- The LEAVE-CORE-01, LEAVE-CORE-02, LEAVE-CORE-04 and ATT-LEAVE-01 migrations are applied to the test and development databases. The combined half-day migration (`2026_11_07_171426_support_combined_half_day_leave_in_attendance`) is on the test database only; combined half-day days cannot be calculated on development until it is separately approved.
- The cancellation attendance-impact snapshot stays historical; pending recalculation work is tracked by the ATT-LEAVE-01 leave changes list.
- Half-day leave in the legacy roster-window (VTL) mode is refused: the legacy system records half-day leave but defines no worked-half attendance rule (AL-13 evidence blocker).
- Without a punch margin, a worked-half arrival before the split or departure after it is not used; the shift version's punch margins are applied at the split, reaching at most halfway into the leave half.
- Keep Correction keeps the correction's historical leave reference; report, dashboard and handoff count leave from currently approved leave only.
- An attendance status correction can be submitted and approved by the same punch-recording writer; maker-checker for corrections is not enforced yet.
- Leave requests need a resolvable working-day schedule; the authorized fallback calendar allowed by LF-02 is not built yet.
- A schedule or calendar change after submission does not change a pending request's day snapshot.
- Leave amount unit and precision, and whether an available balance may go negative, are not decided; the balance lookup reports negative amounts as they are.
- Attendance Processing only covers days the schedule expects; an employee without an assigned shift or published roster entry is not processed.
- The development database has no employees, policies or attendance results yet; Company Calendar UAT needs a policy with non-working status codes and assigned employees.
