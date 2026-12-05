import { CompactInfo } from '../components/CompactInfo';
import { EmployeeWeeklyOffSection } from '../components/EmployeeWeeklyOffSection';
import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { Alert, Tabs } from 'antd';
import { ShiftRosterLayout } from '../components/ShiftRosterLayout';
import {
  addShiftVersion,
  assignDefaultShift,
  attendanceMessages,
  createShift,
  fetchAttendanceSetup,
  saveAttendancePolicy,
  saveCombinedLeaveStatusCode,
  saveLeaveStatusCode,
  type AttendanceReadResult,
  type AttendanceSetup,
  type AttendanceSetupPolicy,
  type AttendanceWriteResult,
  type LeaveStatusCodeRow,
  type SinglePunchRule,
} from '../lib/attendanceWorkflowApi';
import { fetchEmployeeDirectory, type DirectoryEmployee } from '../lib/employeeDirectoryApi';
import {
  impactEmployeeLabel,
  punchWindowResultMessage,
  savePunchWindowDefault,
  type PunchWindowConfirmationRequired,
  type PunchWindowDefaultRow,
} from '../lib/punchWindowApi';
import {
  clock,
  describeRange,
  draftFrom,
  draftInput,
  draftProblems,
  historyState,
  isDirty,
  rangeOn,
  scheduledAfter,
  shiftPunchTimeLabel,
  todayIn,
  type PunchTimeRangeDraft,
} from '../lib/punchTimeRangeView';
import { singlePunchRuleOptions, storedSinglePunchRule } from '../lib/singlePunchView';

/**
 * ATT-WINDOW-02B-3C-1: the setup page inside the shared ShiftRosterLayout
 * (header, company link, logout, signed-out screen, sidebar or mobile drawer),
 * with the existing sections organized into tabs. Forms, handlers and API
 * calls are unchanged.
 *
 * ATT-WINDOW-02B-3C-2: the Attendance Punch Time Range tab is connected to the
 * existing punch-window-default contract; the Shifts table shows each
 * version's punch time; General shows four stored policy fields read-only.
 */
export function RealSessionAttendanceSetupPage() {
  useEffect(() => {
    document.title = 'Attendance setup — Universal HRMS';
  }, []);

  return (
    <ShiftRosterLayout title="Attendance Setup">
      <div className="space-y-6">
        <p className="text-sm"><Link className="font-semibold text-indigo-700" to="/session/attendance/dashboard">Back to the attendance dashboard</Link></p>
        <SetupWorkspace />
      </div>
    </ShiftRosterLayout>
  );
}

function writeMessage(result: AttendanceWriteResult<unknown>): string {
  if (result.status === 'ok') {
    return '';
  }
  return result.status === 'unauthenticated' ? attendanceMessages.unauthenticated : result.message;
}

function SetupWorkspace() {
  const [setup, setSetup] = useState<AttendanceReadResult<AttendanceSetup> | null>(null);
  const [notice, setNotice] = useState('');

  useEffect(() => {
    const controller = new AbortController();
    fetchAttendanceSetup(controller.signal).then((result) => {
      if (!controller.signal.aborted && result.status !== 'aborted') {
        setSetup(result);
      }
    });
    return () => controller.abort();
  }, []);

  function applied(result: AttendanceWriteResult<AttendanceSetup>, success: string): boolean {
    if (result.status === 'ok') {
      setSetup({ status: 'ok', body: result.body });
      setNotice(success);
      return true;
    }
    setNotice(writeMessage(result));
    return false;
  }

  if (setup === null || setup.status === 'aborted') {
    return <p className="text-stone-600">Loading attendance setup.</p>;
  }
  if (setup.status !== 'ok') {
    return (
      <section className="rounded-xl border border-stone-200 bg-white px-4 py-6 shadow-sm" role="alert">
        <h2 className="text-xl font-semibold">{setup.status === 'unauthenticated' ? attendanceMessages.unauthenticated : setup.message}</h2>
        {setup.status === 'unauthenticated' ? <p className="mt-3"><a className="font-semibold text-indigo-700" href="/login">Open Laravel login</a></p> : null}
        {setup.status === 'forbidden' && setup.message === 'An active company must be selected.' ? <p className="mt-3"><a className="font-semibold text-indigo-700" href="/company">Choose a company</a></p> : null}
        {setup.status === 'forbidden' && setup.message !== 'An active company must be selected.' ? <p className="mt-3 text-sm text-stone-600">Attendance setup needs the manage_attendance_setup grant for the active company.</p> : null}
      </section>
    );
  }

  return (
    <div className="space-y-8">
      <section className="rounded-xl border border-stone-200 bg-white px-4 py-3 shadow-sm" aria-label="Active company">
        <p className="text-xs font-semibold uppercase tracking-wide text-stone-500">Active company</p>
        <p className="mt-1 text-lg font-semibold text-stone-900">{setup.body.company_name}</p>
        <p className="mt-1 text-sm text-stone-600">
          The policy, shifts and default shifts decide how each employee-day is calculated. Shift versions are never edited: a new version closes the open one the day before it starts. Dates inside a finalized period or already used by calculated results cannot be changed.
        </p>
      </section>
      {notice !== '' ? <p className="rounded-xl border border-stone-200 bg-white px-4 py-3 text-sm text-stone-700" role="status">{notice}</p> : null}
      {/* Inactive tabs stay mounted once opened, so unsaved form input survives switching tabs. */}
      <Tabs
        defaultActiveKey="general"
        items={[
          {
            key: 'general',
            label: 'General',
            children: (
              <div className="space-y-6">
                <PolicyForm policy={setup.body.policy} onSave={async (input) => applied(await saveAttendancePolicy(input), 'The attendance policy was saved.')} />
              </div>
            ),
          },
          {
            key: 'punch-time-range',
            label: 'Attendance Punch Time Range',
            children: (
              <PunchTimeRangeSection
                // A successful save adds a row, so the section remounts with a fresh draft.
                key={(setup.body.punch_window_defaults ?? []).map((row) => `${row.id}:${row.effective_to ?? ''}`).join('|')}
                rows={setup.body.punch_window_defaults ?? []}
                policy={setup.body.policy}
                onSaved={(body, message) => {
                  setSetup({ status: 'ok', body });
                  setNotice(message);
                }}
              />
            ),
          },
          {
            key: 'shifts',
            label: 'Shifts',
            children: <ShiftSection setup={setup.body} onCreate={async (name) => applied(await createShift(name), `Shift ${name} was created.`)} onAddVersion={async (shiftId, input) => applied(await addShiftVersion(shiftId, input), 'The shift version was added.')} />,
          },
          {
            key: 'default-shifts',
            label: 'Default Shifts',
            children: <AssignmentSection setup={setup.body} onAssign={async (employeeId, shiftId) => applied(await assignDefaultShift(employeeId, shiftId), 'The default shift was assigned.')} onNotice={setNotice} />,
          },
          {
            // UI-GAP-WO-01: employee weekly off under the setup grant its API requires.
            key: 'weekly-off',
            label: 'Weekly Off',
            children: <EmployeeWeeklyOffSection />,
          },
          {
            key: 'leave-codes',
            label: 'Leave Codes',
            children: (
              <div className="space-y-8">
                <LeaveStatusSection rows={setup.body.leave_status_codes ?? []} onSave={async (leaveTypeId, full, half) => applied(await saveLeaveStatusCode(leaveTypeId, full, half), 'The leave status codes were saved.')} />
                <CombinedLeaveStatusForm key={setup.body.combined_leave_status_code ?? ''} current={setup.body.combined_leave_status_code ?? null} onSave={async (code) => applied(await saveCombinedLeaveStatusCode(code), 'The combined leave status code was saved.')} />
              </div>
            ),
          },
        ]}
      />
    </div>
  );
}

function LeaveStatusSection({ rows, onSave }: { rows: LeaveStatusCodeRow[]; onSave: (leaveTypeId: string, full: string, half: string) => Promise<boolean> }) {
  return (
    <section className="space-y-4" aria-label="Leave status codes">
      <h2 className="text-lg font-semibold">Approved leave in attendance</h2>
      <p className="text-sm text-stone-600">Each leave type needs a full-day status code, and a half-day code if half-day leave is used. A day with approved leave and no code is not calculated until the code is saved. Calculated days keep their stored status until recalculated.</p>
      <div className="overflow-hidden rounded-xl border border-stone-200 bg-white shadow-sm">
        {rows.length === 0 ? <p className="px-4 py-8 text-stone-600">This company has no leave types.</p> : (
          <table className="w-full border-collapse text-left text-sm">
            <thead>
              <tr className="border-b border-stone-200 text-stone-500">
                <th className="px-4 py-3 font-semibold" scope="col">Leave type</th>
                <th className="px-4 py-3 font-semibold" scope="col">Full-day code</th>
                <th className="px-4 py-3 font-semibold" scope="col">Half-day code</th>
                <th className="px-4 py-3 font-semibold" scope="col"><span className="sr-only">Save</span></th>
              </tr>
            </thead>
            <tbody>
              {rows.map((row) => <LeaveStatusRow key={`${row.leave_type_id}:${row.full_day_status_code ?? ''}:${row.half_day_status_code ?? ''}`} row={row} onSave={onSave} />)}
            </tbody>
          </table>
        )}
      </div>
    </section>
  );
}

function CombinedLeaveStatusForm({ current, onSave }: { current: string | null; onSave: (code: string) => Promise<boolean> }) {
  const [code, setCode] = useState(current ?? '');
  const [pending, setPending] = useState(false);

  async function onSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setPending(true);
    await onSave(code);
    setPending(false);
  }

  return (
    <form className="rounded-xl border border-stone-200 bg-white px-4 py-4 shadow-sm" onSubmit={onSubmit} aria-label="Combined leave status code">
      <h3 className="font-semibold">Two approved half days on one date</h3>
      <p className="mt-1 text-sm text-stone-600">When two separate half-day requests are approved for the same date, the day uses this company-wide code whatever the leave types, and counts as one full leave day (two half-day units). Without it such a day is not calculated.{current === null ? ' Not set yet.' : ''}</p>
      <div className="mt-3 flex flex-wrap items-end gap-3">
        <label className="text-sm">
          <span className="font-semibold text-stone-600">Combined leave status code</span>
          <input className="mt-1 rounded-lg border border-stone-300 px-3 py-2" value={code} onChange={(event) => setCode(event.target.value)} required />
        </label>
        <button className="rounded-lg bg-stone-900 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60" type="submit" disabled={pending || code.trim() === ''}>Save code</button>
      </div>
    </form>
  );
}

function LeaveStatusRow({ row, onSave }: { row: LeaveStatusCodeRow; onSave: (leaveTypeId: string, full: string, half: string) => Promise<boolean> }) {
  const [full, setFull] = useState(row.full_day_status_code ?? '');
  const [half, setHalf] = useState(row.half_day_status_code ?? '');
  const [pending, setPending] = useState(false);

  async function save() {
    setPending(true);
    await onSave(row.leave_type_id, full, half);
    setPending(false);
  }

  return (
    <tr className="border-b border-stone-100">
      <td className="px-4 py-3 font-semibold">{row.leave_type_name}{row.full_day_status_code === null ? <span className="ml-2 rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-800">Not mapped</span> : null}</td>
      <td className="px-4 py-3"><input aria-label={`Full-day code for ${row.leave_type_name}`} className="w-full rounded-lg border border-stone-300 px-3 py-2" value={full} onChange={(event) => setFull(event.target.value)} /></td>
      <td className="px-4 py-3"><input aria-label={`Half-day code for ${row.leave_type_name}`} className="w-full rounded-lg border border-stone-300 px-3 py-2" value={half} onChange={(event) => setHalf(event.target.value)} /></td>
      <td className="px-4 py-3"><button className="rounded-lg bg-stone-900 px-3 py-2 text-sm font-semibold text-white disabled:opacity-60" type="button" disabled={pending || full.trim() === ''} onClick={() => void save()}>Save</button></td>
    </tr>
  );
}

function PolicyForm({ policy, onSave }: { policy: AttendanceSetupPolicy | null; onSave: (input: Parameters<typeof saveAttendancePolicy>[0]) => Promise<boolean> }) {
  const [timezone, setTimezone] = useState(policy?.timezone ?? 'Asia/Dhaka');
  const [grace, setGrace] = useState(policy?.grace_seconds === null || policy === null ? '' : String(policy.grace_seconds));
  const [lateFrom, setLateFrom] = useState(policy?.late_measured_from ?? '');
  const [early, setEarly] = useState(policy?.early_threshold_seconds === null || policy === null ? '' : String(policy.early_threshold_seconds));
  const [present, setPresent] = useState(policy?.present_status_code ?? '');
  const [incomplete, setIncomplete] = useState(policy?.incomplete_status_code ?? '');
  const [holiday, setHoliday] = useState(policy?.holiday_status_code ?? '');
  const [holidayAttended, setHolidayAttended] = useState(policy?.holiday_attended_status_code ?? '');
  // ATT-FIX-01A (B1): weekly-off codes, sent only when changed so an untouched form keeps the stored codes.
  const storedWeeklyOff = policy?.non_working_status_code ?? '';
  const storedWeeklyOffWorked = policy?.non_working_attended_status_code ?? '';
  const [weeklyOff, setWeeklyOff] = useState(storedWeeklyOff);
  const [weeklyOffWorked, setWeeklyOffWorked] = useState(storedWeeklyOffWorked);
  // A company on imported legacy roster windows keeps the codes its window configuration set.
  const legacyWindows = policy?.punch_selection === 'margin_first_and_last';
  // ATT-FIX-02 (B2): correction and missing-punch request settings, sent only when changed.
  const storedStatusCorrection = policy?.correction_fields === 'status_code';
  const storedMissingPunch = policy?.missing_punch_requests === true;
  const [statusCorrection, setStatusCorrection] = useState(storedStatusCorrection);
  const [missingPunch, setMissingPunch] = useState(storedMissingPunch);
  const storedRule = storedSinglePunchRule(policy?.single_punch_rule);
  const [singlePunchRule, setSinglePunchRule] = useState<SinglePunchRule>(storedRule);
  const ruleChanged = singlePunchRule !== storedRule;
  // PUNCH-CONF-002: near-duplicate suppression, off (0) by default; sent only when changed.
  const storedDuplicate = String(policy?.duplicate_punch_seconds ?? 0);
  const [duplicateSeconds, setDuplicateSeconds] = useState(storedDuplicate);
  const duplicateChanged = duplicateSeconds.trim() !== storedDuplicate;
  const duplicateValid = /^\d{1,3}$/.test(duplicateSeconds.trim()) && Number(duplicateSeconds.trim()) <= 600;
  const [pending, setPending] = useState(false);

  async function onSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setPending(true);
    // ATT-CALC-LOGIC-06 (D5): the rule is sent only when HR changed it; otherwise the stored value is kept.
    await onSave({ timezone, grace_seconds: grace, late_measured_from: lateFrom, early_threshold_seconds: early, present_status_code: present, incomplete_status_code: incomplete, holiday_status_code: holiday, holiday_attended_status_code: holidayAttended, ...(ruleChanged ? { single_punch_rule: singlePunchRule } : {}), ...(policy !== null && duplicateChanged && duplicateValid ? { duplicate_punch_seconds: Number(duplicateSeconds.trim()) } : {}), ...(!legacyWindows && weeklyOff !== storedWeeklyOff ? { non_working_status_code: weeklyOff } : {}), ...(!legacyWindows && weeklyOffWorked !== storedWeeklyOffWorked ? { non_working_attended_status_code: weeklyOffWorked } : {}), ...(statusCorrection !== storedStatusCorrection ? { correction_fields: statusCorrection ? 'status_code' as const : '' as const } : {}), ...(missingPunch !== storedMissingPunch ? { missing_punch_requests: missingPunch } : {}) });
    setPending(false);
  }

  return (
    <form className="rounded-xl border border-stone-200 bg-white px-4 py-4 shadow-sm" onSubmit={onSubmit} aria-label="Attendance policy">
      <h2 className="text-lg font-semibold">Attendance policy</h2>
      <p className="mt-1 text-sm text-stone-600">{policy === null ? 'This company has no attendance policy yet. Saving creates one that uses the default shift and first-and-last punch selection.' : `Shift rule: ${policy.shift_winner}. Punch selection: ${policy.punch_selection}. These are not changed here.`}</p>
      <div className="mt-3 grid gap-3 md:grid-cols-3">
        <label className="text-sm">
          <span className="font-semibold text-stone-600">Timezone</span>
          <input className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" value={timezone} onChange={(event) => setTimezone(event.target.value)} required />
        </label>
        <label className="text-sm">
          <span className="font-semibold text-stone-600">Grace (seconds)</span>
          <input className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" inputMode="numeric" value={grace} onChange={(event) => setGrace(event.target.value)} />
        </label>
        <label className="text-sm">
          <span className="font-semibold text-stone-600">Late measured from</span>
          <select className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" value={lateFrom} onChange={(event) => setLateFrom(event.target.value)}>
            <option value="">Not measured</option>
            <option value="shift_start">Shift start</option>
            <option value="grace_end">End of grace</option>
          </select>
        </label>
        <label className="text-sm">
          <span className="font-semibold text-stone-600">Early-leave threshold (seconds)</span>
          <input className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" inputMode="numeric" value={early} onChange={(event) => setEarly(event.target.value)} />
        </label>
        <label className="text-sm">
          <span className="font-semibold text-stone-600">Present status code</span>
          <input className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" value={present} onChange={(event) => setPresent(event.target.value)} />
        </label>
        <label className="text-sm">
          <span className="font-semibold text-stone-600">Incomplete status code</span>
          <input className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" value={incomplete} onChange={(event) => setIncomplete(event.target.value)} />
        </label>
        <label className="text-sm">
          <span className="font-semibold text-stone-600">Holiday status code</span>
          <input className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" value={holiday} onChange={(event) => setHoliday(event.target.value)} />
        </label>
        <label className="text-sm">
          <span className="font-semibold text-stone-600">Holiday worked status code</span>
          <input className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" value={holidayAttended} onChange={(event) => setHolidayAttended(event.target.value)} />
        </label>
      </div>
      <p className="mt-2 text-xs text-stone-500">Holiday codes are optional. Without them, company holidays use the weekly-off codes.</p>
      <div className="mt-3 grid gap-3 md:grid-cols-3">
        <label className="text-sm">
          <span className="font-semibold text-stone-600">Weekly-off status code</span>
          <input className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 disabled:bg-stone-100" value={weeklyOff} onChange={(event) => setWeeklyOff(event.target.value)} disabled={legacyWindows} maxLength={40} />
        </label>
        <label className="text-sm">
          <span className="font-semibold text-stone-600">Weekly-off worked status code</span>
          <input className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 disabled:bg-stone-100" value={weeklyOffWorked} onChange={(event) => setWeeklyOffWorked(event.target.value)} disabled={legacyWindows} maxLength={40} />
        </label>
      </div>
      <p className="mt-2 text-xs text-stone-500">
        {legacyWindows
          ? 'This company calculates attendance from imported legacy roster windows; its weekly-off codes come from that configuration and are not changed here.'
          : 'Required before weekly offs can be calculated: without a weekly-off code, those days are refused and the period cannot be finalized. The worked code needs the weekly-off code. Days already calculated keep their status until recalculated.'}
      </p>
      <fieldset className="mt-4 rounded-lg border border-stone-200 px-3 py-3" aria-label="Attendance correction and missing-punch settings">
        <legend className="px-1 text-sm font-semibold text-stone-700">Attendance Correction &amp; Missing-Punch Settings</legend>
        <p className="text-xs text-stone-500">These settings only allow the requests. Submitting still needs the punch-recording writer grant; deciding needs an independent reviewer (correction decision or missing-punch review grant), and nobody decides their own request.</p>
        <div className="mt-2 grid gap-3 md:grid-cols-2">
          <label className="flex items-start gap-2 text-sm">
            <input className="mt-1" type="checkbox" checked={statusCorrection} onChange={(event) => setStatusCorrection(event.target.checked)} />
            <span>
              <span className="font-semibold">Status corrections</span> — {statusCorrection ? 'enabled' : 'disabled'}
              <span className="block text-xs text-stone-500">HR may request a corrected attendance status code for a calculated day. Approval adds a new version; punches are never edited.</span>
            </span>
          </label>
          <label className="flex items-start gap-2 text-sm">
            <input className="mt-1" type="checkbox" checked={missingPunch} onChange={(event) => setMissingPunch(event.target.checked)} />
            <span>
              <span className="font-semibold">Missing-punch requests</span> — {missingPunch ? 'enabled' : 'disabled'}
              <span className="block text-xs text-stone-500">HR may request an in or out time for a day with a missing punch, with a reason.</span>
            </span>
          </label>
        </div>
        <p className="mt-2 text-xs text-stone-500">Disabling stops new requests only. Requests already submitted stay pending and can still be decided; nothing is recalculated.</p>
        {statusCorrection !== storedStatusCorrection || missingPunch !== storedMissingPunch ? (
          <p className="mt-2 text-xs font-semibold text-amber-800" role="status">Unsaved change: save the policy to apply it.</p>
        ) : null}
      </fieldset>
      <fieldset className="mt-4 rounded-lg border border-stone-200 px-3 py-3" aria-label="Single-punch classification">
        <legend className="px-1 text-sm font-semibold text-stone-700">Single-punch classification</legend>
        <p className="text-xs text-stone-500">How a working day with exactly one electronic punch is read. Devices record no direction, so the side is always inferred.</p>
        <div className="mt-2 space-y-2">
          {singlePunchRuleOptions.map((option) => (
            <label key={option.value} className="flex items-start gap-2 text-sm">
              <input className="mt-1" type="radio" name="single_punch_rule" value={option.value} checked={singlePunchRule === option.value} onChange={() => setSinglePunchRule(option.value)} />
              <span>{option.label}{option.value === storedRule ? <span className="ml-2 text-xs text-stone-500">(current)</span> : null}</span>
            </label>
          ))}
        </div>
        <ul className="mt-2 list-disc pl-5 text-xs text-stone-600">
          <li>Classify by shift position: first third of the scheduled shift is an inferred IN; middle third requires review; final third is an inferred OUT.</li>
          <li>A punch exactly on a third boundary requires review. Weekly offs, holidays, approved leave and legacy roster windows are not affected.</li>
          <li>A day needing review blocks finalizing the period until a missing-punch time for the other side is approved; a status correction alone does not resolve it. Days already calculated keep their results until recalculated.</li>
        </ul>
        {ruleChanged ? (
          <p className="mt-2 flex flex-wrap items-center gap-2 text-xs font-semibold text-amber-800" role="status">
            Unsaved change: save the policy to apply it.
            <button className="rounded border border-stone-300 px-2 py-0.5 font-semibold text-stone-700" type="button" onClick={() => setSinglePunchRule(storedRule)}>Cancel change</button>
          </p>
        ) : null}
      </fieldset>
      {policy !== null ? (
        <div className="mt-4 flex flex-wrap items-center gap-2 text-sm" data-testid="duplicate-punch-setting">
          <label className="flex items-center gap-2">
            <span className="font-semibold text-stone-600">Duplicate punch window (seconds)</span>
            <input aria-label="Duplicate punch window in seconds" className="w-24 rounded-lg border border-stone-300 px-2 py-1" inputMode="numeric" value={duplicateSeconds} onChange={(event) => setDuplicateSeconds(event.target.value)} />
          </label>
          <span className="text-xs text-stone-500">{Number(storedDuplicate) === 0 ? 'Disabled (0)' : `Enabled: ${storedDuplicate} s`}</span>
          <CompactInfo label="About the duplicate punch window" title="Duplicate punch window">
            0 (default) uses every punch. From 1 to 600: during calculation only, punches within this many seconds of the first punch of a group count once; the first group keeps its earliest punch and the last group its latest. Stored punches are never changed, and ignored punches are listed on the calculated day. Days already calculated keep their results until recalculated.
          </CompactInfo>
          {!duplicateValid ? <span className="text-xs font-semibold text-red-700" role="alert">Enter a whole number from 0 to 600.</span> : duplicateChanged ? <span className="text-xs font-semibold text-amber-800" role="status">Unsaved change: save the policy to apply it.</span> : null}
        </div>
      ) : null}
      <button className="mt-4 rounded-lg bg-stone-900 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60" type="submit" disabled={pending || (policy !== null && !duplicateValid)}>{policy === null ? 'Create policy' : 'Save policy'}</button>
    </form>
  );
}

function ShiftSection({ setup, onCreate, onAddVersion }: {
  setup: AttendanceSetup;
  onCreate: (name: string) => Promise<boolean>;
  onAddVersion: (shiftId: string, input: Parameters<typeof addShiftVersion>[1]) => Promise<boolean>;
}) {
  const [name, setName] = useState('');
  const [shiftId, setShiftId] = useState(setup.shifts[0]?.id ?? '');
  const [start, setStart] = useState('09:00');
  const [end, setEnd] = useState('17:00');
  const [crosses, setCrosses] = useState(false);
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [split, setSplit] = useState('');
  const [pending, setPending] = useState(false);

  async function onCreateShift(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setPending(true);
    if (await onCreate(name.trim())) {
      setName('');
    }
    setPending(false);
  }

  async function onCreateVersion(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setPending(true);
    if (await onAddVersion(shiftId, { start_time: start, end_time: end, crosses_midnight: crosses, effective_from: from, effective_to: to, half_split_minutes: split })) {
      setFrom('');
      setTo('');
      setSplit('');
    }
    setPending(false);
  }

  return (
    <section className="space-y-4" aria-label="Shifts">
      <h2 className="text-lg font-semibold">Shifts and versions</h2>
      <div className="overflow-x-auto rounded-xl border border-stone-200 bg-white shadow-sm">
        {setup.shifts.length === 0 ? <p className="px-4 py-8 text-stone-600">No shift is defined for this company.</p> : (
          <table className="w-full border-collapse text-left text-sm">
            <thead>
              <tr className="border-b border-stone-200 text-stone-500">
                <th className="px-4 py-3 font-semibold" scope="col">Shift</th>
                <th className="px-4 py-3 font-semibold" scope="col">Hours</th>
                <th className="px-4 py-3 font-semibold" scope="col">From</th>
                <th className="px-4 py-3 font-semibold" scope="col">To</th>
                <th className="px-4 py-3 font-semibold" scope="col">Half-day split</th>
                <th className="px-4 py-3 font-semibold" scope="col">Punch time</th>
                <th className="px-4 py-3 font-semibold" scope="col">Used by results</th>
              </tr>
            </thead>
            <tbody>
              {setup.shifts.flatMap((shift) => (shift.versions.length === 0
                ? [<tr key={shift.id} className="border-b border-stone-100"><td className="px-4 py-3 font-semibold">{shift.name}</td><td className="px-4 py-3 text-stone-500" colSpan={6}>No version yet</td></tr>]
                : shift.versions.map((version, index) => (
                  <tr key={version.id} className="border-b border-stone-100">
                    <td className="px-4 py-3 font-semibold">{index === 0 ? shift.name : ''}</td>
                    <td className="px-4 py-3">{version.start_time.slice(0, 5)}–{version.end_time.slice(0, 5)}{version.crosses_midnight ? ' (next day)' : ''}</td>
                    <td className="px-4 py-3">{version.effective_from ?? '—'}</td>
                    <td className="px-4 py-3">{version.effective_to ?? 'open'}</td>
                    <td className="px-4 py-3">{version.half_split_minutes == null ? 'Not set' : `${version.half_split_minutes} min after start`}</td>
                    <td className={`px-4 py-3 ${version.punch_before_start_minutes == null && version.punch_after_end_minutes == null ? 'text-stone-500' : 'font-semibold'}`}>{shiftPunchTimeLabel(version)}</td>
                    <td className="px-4 py-3">{version.used_by_results ? 'Yes' : 'No'}</td>
                  </tr>
                ))))}
            </tbody>
          </table>
        )}
      </div>
      <p className="text-xs text-stone-500">Punch time: a shift version with its own punch minutes uses them; every other version uses the company Attendance Punch Time Range in force on the attendance date. Imported legacy roster windows, where present, take precedence over both. Stored versions are never edited here.</p>
      <form className="rounded-xl border border-stone-200 bg-white px-4 py-4 shadow-sm" onSubmit={onCreateShift} aria-label="Create a shift">
        <h3 className="font-semibold">Create a shift</h3>
        <div className="mt-3 flex flex-wrap items-end gap-3">
          <label className="text-sm">
            <span className="font-semibold text-stone-600">Shift name</span>
            <input className="mt-1 rounded-lg border border-stone-300 px-3 py-2" value={name} onChange={(event) => setName(event.target.value)} required />
          </label>
          <button className="rounded-lg bg-stone-900 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60" type="submit" disabled={pending}>Create shift</button>
        </div>
      </form>
      {setup.shifts.length > 0 ? (
        <form className="rounded-xl border border-stone-200 bg-white px-4 py-4 shadow-sm" onSubmit={onCreateVersion} aria-label="Add a shift version">
          <h3 className="font-semibold">Add a shift version</h3>
          <div className="mt-3 grid gap-3 md:grid-cols-3">
            <label className="text-sm">
              <span className="font-semibold text-stone-600">Shift</span>
              <select className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" value={shiftId} onChange={(event) => setShiftId(event.target.value)} required>
                {setup.shifts.map((shift) => <option key={shift.id} value={shift.id}>{shift.name}</option>)}
              </select>
            </label>
            <label className="text-sm">
              <span className="font-semibold text-stone-600">Start time</span>
              <input className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" type="time" value={start} onChange={(event) => setStart(event.target.value)} required />
            </label>
            <label className="text-sm">
              <span className="font-semibold text-stone-600">End time</span>
              <input className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" type="time" value={end} onChange={(event) => setEnd(event.target.value)} required />
            </label>
            <label className="text-sm">
              <span className="font-semibold text-stone-600">Effective from</span>
              <input className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" type="date" value={from} onChange={(event) => setFrom(event.target.value)} required />
            </label>
            <label className="text-sm">
              <span className="font-semibold text-stone-600">Effective to (optional)</span>
              <input className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" type="date" value={to} onChange={(event) => setTo(event.target.value)} />
            </label>
            <label className="text-sm">
              <span className="font-semibold text-stone-600">Half-day split (minutes after start, optional)</span>
              <input className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" inputMode="numeric" value={split} onChange={(event) => setSplit(event.target.value)} />
            </label>
            <label className="flex items-center gap-2 self-end text-sm">
              <input type="checkbox" checked={crosses} onChange={(event) => setCrosses(event.target.checked)} />
              <span className="font-semibold text-stone-600">Ends the next day</span>
            </label>
          </div>
          <p className="mt-2 text-xs text-stone-500">Half-day leave needs the split: the first half runs from the shift start to the split, the second half from the split to the shift end. It is fixed once the version is added.</p>
          <p className="mt-1 text-xs text-stone-500">The version's punch margins also apply at the split. An arrival for second-half work counts from the split minus the before-start margin; a departure after first-half work counts up to the split plus the after-end margin. The margin reaches at most halfway into the leave half, so a punch or approved missing-punch time nearer the far end of the leave half is never used. Without margins, or with zero margins, the split is strict: a punch on the leave side of the split, even by a minute, is not used for the worked half.</p>
          <button className="mt-4 rounded-lg bg-stone-900 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60" type="submit" disabled={pending || shiftId === ''}>Add version</button>
        </form>
      ) : null}
    </section>
  );
}

function AssignmentSection({ setup, onAssign, onNotice }: {
  setup: AttendanceSetup;
  onAssign: (employeeId: string, shiftId: string) => Promise<boolean>;
  onNotice: (message: string) => void;
}) {
  const [query, setQuery] = useState('');
  const [employees, setEmployees] = useState<DirectoryEmployee[]>([]);
  const [employeeId, setEmployeeId] = useState('');
  const [shiftId, setShiftId] = useState(setup.shifts[0]?.id ?? '');
  const [pending, setPending] = useState(false);

  async function findEmployees() {
    const result = await fetchEmployeeDirectory(query.trim(), 1);
    if (result.status === 'ok') {
      setEmployees(result.page.data);
      setEmployeeId(result.page.data[0]?.id ?? '');
      if (result.page.data.length === 0) {
        onNotice('No employee of this company matches that search.');
      }
      return;
    }
    onNotice(result.status === 'unauthenticated' ? attendanceMessages.unauthenticated : result.status === 'aborted' ? '' : result.message);
  }

  async function onSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setPending(true);
    await onAssign(employeeId, shiftId);
    setPending(false);
  }

  return (
    <section className="space-y-4" aria-label="Default shifts">
      <h2 className="text-lg font-semibold">Default shift per employee</h2>
      <div className="overflow-hidden rounded-xl border border-stone-200 bg-white shadow-sm">
        {setup.default_assignments.length === 0 ? <p className="px-4 py-8 text-stone-600">No employee has a default shift.</p> : (
          <table className="w-full border-collapse text-left text-sm">
            <thead>
              <tr className="border-b border-stone-200 text-stone-500">
                <th className="px-4 py-3 font-semibold" scope="col">Employee</th>
                <th className="px-4 py-3 font-semibold" scope="col">Default shift</th>
              </tr>
            </thead>
            <tbody>
              {setup.default_assignments.map((row) => (
                <tr key={row.employee_id} className="border-b border-stone-100">
                  <td className="px-4 py-3">{row.employee_code ?? row.employee_id} {row.display_name ?? ''}</td>
                  <td className="px-4 py-3">{row.shift_name ?? row.shift_id}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </div>
      {setup.shifts.length === 0 ? <p className="text-sm text-stone-600">Create a shift before assigning one.</p> : (
        <form className="rounded-xl border border-stone-200 bg-white px-4 py-4 shadow-sm" onSubmit={onSubmit} aria-label="Assign a default shift">
          <h3 className="font-semibold">Assign a default shift</h3>
          <p className="mt-1 text-sm text-stone-600">Changing an employee's default shift affects later recalculation of open days. Finalized periods stay unchanged.</p>
          <div className="mt-3 flex flex-wrap items-end gap-3">
            <label className="text-sm">
              <span className="font-semibold text-stone-600">Find employee</span>
              <input className="mt-1 rounded-lg border border-stone-300 px-3 py-2" value={query} onChange={(event) => setQuery(event.target.value)} />
            </label>
            <button className="rounded-lg border border-stone-300 px-4 py-2 text-sm font-semibold" type="button" onClick={() => void findEmployees()}>Search employees</button>
          </div>
          <div className="mt-3 grid gap-3 md:grid-cols-2">
            <label className="text-sm">
              <span className="font-semibold text-stone-600">Employee</span>
              <select className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" value={employeeId} onChange={(event) => setEmployeeId(event.target.value)} required>
                <option value="">Select employee</option>
                {employees.map((employee) => <option key={employee.id} value={employee.id}>{employee.employee_code} {employee.display_name}</option>)}
              </select>
            </label>
            <label className="text-sm">
              <span className="font-semibold text-stone-600">Shift</span>
              <select className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" value={shiftId} onChange={(event) => setShiftId(event.target.value)} required>
                {setup.shifts.map((shift) => <option key={shift.id} value={shift.id}>{shift.name}</option>)}
              </select>
            </label>
          </div>
          <button className="mt-4 rounded-lg bg-stone-900 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60" type="submit" disabled={pending || employeeId === '' || shiftId === ''}>Assign default shift</button>
        </form>
      )}
    </section>
  );
}


const rangeStateLabels = { in_force: 'In force', scheduled: 'Scheduled', ended: 'Ended' } as const;
const rangeFields: ReadonlyArray<keyof PunchTimeRangeDraft> = ['opens_at', 'closes_at', 'closes_next_day', 'effective_from', 'effective_to'];

/**
 * ATT-WINDOW-02B-3C-2: the company Attendance Punch Time Range. Stored ranges
 * are shown as history and never edited; saving adds a new effective-dated
 * range through POST /api/attendance/setup/punch-window-defaults, which
 * validates, checks coverage and impact, closes an open-ended predecessor and
 * audits. Nothing is recalculated. Calculated days the server reports need an
 * explicit HR confirmation before the same input is sent again.
 */
function PunchTimeRangeSection({ rows, policy, onSaved }: {
  rows: PunchWindowDefaultRow[];
  policy: AttendanceSetupPolicy | null;
  onSaved: (body: AttendanceSetup, message: string) => void;
}) {
  const today = todayIn(policy?.timezone);
  const current = rangeOn(rows, today);
  const upcoming = scheduledAfter(rows, today);
  const [base] = useState<PunchTimeRangeDraft>(() => draftFrom(current ?? rows[rows.length - 1] ?? null));
  const [draft, setDraft] = useState<PunchTimeRangeDraft>(base);
  const [serverErrors, setServerErrors] = useState<Record<string, string[]>>({});
  const [serverMessage, setServerMessage] = useState('');
  const [confirmation, setConfirmation] = useState<PunchWindowConfirmationRequired | null>(null);
  const [forbidden, setForbidden] = useState('');
  const [pending, setPending] = useState(false);
  const dirty = isDirty(draft, base);
  const problems = draftProblems(draft);
  const hasProblems = Object.keys(problems).length > 0;

  useEffect(() => {
    if (!dirty) {
      return undefined;
    }
    const warn = (event: BeforeUnloadEvent) => {
      event.preventDefault();
      event.returnValue = '';
    };
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [dirty]);

  const readOnlyReason = policy === null
    ? 'Create the attendance policy on the General tab before setting a company punch time range.'
    : policy.punch_selection === 'margin_first_and_last'
      ? 'This company calculates attendance from imported legacy roster windows, which always take precedence. A company punch time range would never apply, so it cannot be set here.'
      : forbidden;

  function update(field: keyof PunchTimeRangeDraft, value: string | boolean) {
    setDraft((previous) => ({ ...previous, [field]: value }));
    setConfirmation(null);
    setServerMessage('');
    setServerErrors((previous) => {
      const next = { ...previous };
      delete next[field];
      return next;
    });
  }

  function cancel() {
    setDraft(base);
    setConfirmation(null);
    setServerErrors({});
    setServerMessage('');
  }

  async function submit(confirmImpact: boolean) {
    setPending(true);
    const result = await savePunchWindowDefault(confirmImpact && confirmation !== null ? confirmation.input : draftInput(draft), { confirmImpact });
    setPending(false);
    if (result.status === 'ok') {
      const saved = result.body.punch_window_default;
      const warnings = result.body.warnings.length > 0 ? ` ${result.body.warnings.join(' ')}` : '';
      const impact = result.body.impact.length > 0 ? ` ${result.body.impact.length} calculated day(s) keep their stored results until recalculated.` : '';
      onSaved(result.body, `The punch time range ${describeRange(saved)} applies from ${saved.effective_from ?? ''}.${impact}${warnings}`);
      return;
    }
    if (result.status === 'confirmation_required') {
      setConfirmation(result);
      return;
    }
    if (result.status === 'aborted') {
      return;
    }
    if (result.status === 'forbidden') {
      setForbidden(`${result.message} The current range is shown read-only.`);
      setConfirmation(null);
      return;
    }
    setConfirmation(null);
    setServerErrors(result.status === 'invalid' ? result.errors : {});
    setServerMessage(punchWindowResultMessage(result));
  }

  async function onSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!dirty || hasProblems || pending || confirmation !== null) {
      return;
    }
    await submit(false);
  }

  const fieldError = (field: keyof PunchTimeRangeDraft): string | null => {
    const server = serverErrors[field]?.join(' ');
    if (server) {
      return server;
    }
    return dirty ? problems[field] ?? null : null;
  };
  const fieldErrorCount = rangeFields.filter((field) => (serverErrors[field] ?? []).length > 0).length;
  const otherServerErrors = Object.entries(serverErrors)
    .filter(([field]) => !(rangeFields as readonly string[]).includes(field))
    .flatMap(([, messages]) => messages);
  const generalMessage = otherServerErrors.length > 0 ? otherServerErrors.join(' ') : fieldErrorCount === 0 ? serverMessage : '';

  return (
    <section className="space-y-4" aria-label="Attendance Punch Time Range">
      <h2 className="text-lg font-semibold">Attendance Punch Time Range</h2>
      <p className="text-sm text-stone-600">
        The company range decides which punches count for a shift that has no punch time of its own. Shift versions with their own punch minutes (see the Shifts tab) keep them. Both ends of the range are included.
      </p>

      <div className="rounded-xl border border-stone-200 bg-white px-4 py-4 shadow-sm" aria-label="Current company range">
        <p className="text-xs font-semibold uppercase tracking-wide text-stone-500">In force on {today}</p>
        {current === null ? (
          <p className="mt-1 text-sm text-stone-700">No company range is in force. Shifts without their own punch time use the built-in fallback.</p>
        ) : (
          <>
            <p className="mt-1 text-lg font-semibold text-stone-900">
              Accept punches from {clock(current.opens_at)} until {clock(current.closes_at)}{current.closes_next_day ? ' next day' : ''}
            </p>
            <p className="mt-1 text-sm text-stone-600">Applicable from {current.effective_from ?? '—'}{current.effective_to === null ? ', with no end date.' : ` until ${current.effective_to}.`}</p>
          </>
        )}
        {upcoming.length > 0 ? <p className="mt-2 text-sm text-amber-800">Scheduled: {upcoming.map((row) => `${describeRange(row)} from ${row.effective_from ?? ''}`).join('; ')}.</p> : null}
      </div>

      <div className="overflow-x-auto rounded-xl border border-stone-200 bg-white shadow-sm">
        {rows.length === 0 ? <p className="px-4 py-8 text-stone-600">No company punch time range has been set for this company.</p> : (
          <table className="w-full border-collapse text-left text-sm" aria-label="Punch time range history">
            <thead>
              <tr className="border-b border-stone-200 text-stone-500">
                <th className="px-4 py-3 font-semibold" scope="col">Applicable from</th>
                <th className="px-4 py-3 font-semibold" scope="col">Until</th>
                <th className="px-4 py-3 font-semibold" scope="col">Accept punches from</th>
                <th className="px-4 py-3 font-semibold" scope="col">Accept punches until</th>
                <th className="px-4 py-3 font-semibold" scope="col">Status</th>
                <th className="px-4 py-3 font-semibold" scope="col">Added by</th>
              </tr>
            </thead>
            <tbody>
              {[...rows].reverse().map((row) => (
                <tr key={row.id} className="border-b border-stone-100">
                  <td className="px-4 py-3">{row.effective_from ?? '—'}</td>
                  <td className="px-4 py-3">{row.effective_to ?? 'open'}</td>
                  <td className="px-4 py-3">{clock(row.opens_at)}</td>
                  <td className="px-4 py-3">{clock(row.closes_at)}{row.closes_next_day ? ' (next day)' : ''}</td>
                  <td className="px-4 py-3">{rangeStateLabels[historyState(row, today)]}</td>
                  <td className="px-4 py-3">{row.created_by_name ?? '—'}{row.created_at ? <span className="block text-xs text-stone-500">{row.created_at.slice(0, 10)}</span> : null}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </div>

      {readOnlyReason !== '' ? <Alert type="info" showIcon message="Read-only" description={readOnlyReason} /> : (
        <form className="rounded-xl border border-stone-200 bg-white px-4 py-4 shadow-sm" onSubmit={onSubmit} aria-label="Set a new punch time range" noValidate>
          <div className="flex flex-wrap items-center gap-2">
            <h3 className="font-semibold">Set a new range</h3>
            {dirty ? <span className="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800" role="status">Unsaved changes</span> : null}
          </div>
          <p className="mt-1 text-sm text-stone-600">
            Saving adds a range from the chosen date. Stored ranges are never edited: an open-ended range that started earlier ends the day before. Dates in a finalized period are refused, and nothing is recalculated.
          </p>
          <div className="mt-3 grid gap-3 md:grid-cols-3">
            <RangeField label="Accept punches from" error={fieldError('opens_at')}>
              <input className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" type="time" value={draft.opens_at} onChange={(event) => update('opens_at', event.target.value)} required aria-invalid={fieldError('opens_at') !== null} />
            </RangeField>
            <RangeField label="Accept punches until" error={fieldError('closes_at')}>
              <input className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" type="time" value={draft.closes_at} onChange={(event) => update('closes_at', event.target.value)} required aria-invalid={fieldError('closes_at') !== null} />
            </RangeField>
            <label className="flex items-center gap-2 self-end pb-2 text-sm">
              <input type="checkbox" checked={draft.closes_next_day} onChange={(event) => update('closes_next_day', event.target.checked)} />
              <span className="font-semibold text-stone-600">Ends the next day</span>
            </label>
            <RangeField label="Applicable from" error={fieldError('effective_from')}>
              <input className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" type="date" value={draft.effective_from} onChange={(event) => update('effective_from', event.target.value)} required aria-invalid={fieldError('effective_from') !== null} />
            </RangeField>
            <RangeField label="Applicable until (optional)" error={fieldError('effective_to')}>
              <input className="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2" type="date" value={draft.effective_to} onChange={(event) => update('effective_to', event.target.value)} aria-invalid={fieldError('effective_to') !== null} />
            </RangeField>
          </div>
          {generalMessage !== '' ? <Alert className="mt-3" type="error" showIcon message={generalMessage} /> : null}
          {confirmation !== null ? (
            <div className="mt-3 rounded-lg border border-amber-300 bg-amber-50 px-3 py-3 text-sm" role="alert">
              <p className="font-semibold text-amber-900">{confirmation.message}</p>
              <p className="mt-1 text-amber-900">These calculated days keep their stored results until they are recalculated.</p>
              <ul className="mt-2 max-h-48 list-disc overflow-y-auto pl-5 text-amber-900">
                {confirmation.impact.map((row) => <li key={`${row.employee_id}:${row.work_date}`}>{impactEmployeeLabel(row)} — {row.work_date}</li>)}
              </ul>
              <div className="mt-3 flex flex-wrap gap-2">
                <button className="rounded-lg bg-amber-700 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60" type="button" disabled={pending} onClick={() => void submit(true)}>Confirm and save</button>
                <button className="rounded-lg border border-stone-300 px-4 py-2 text-sm font-semibold" type="button" disabled={pending} onClick={() => setConfirmation(null)}>Back</button>
              </div>
            </div>
          ) : null}
          <div className="mt-4 flex flex-wrap gap-2">
            <button className="rounded-lg bg-stone-900 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60" type="submit" disabled={pending || !dirty || hasProblems || confirmation !== null}>{pending ? 'Saving…' : 'Save range'}</button>
            <button className="rounded-lg border border-stone-300 px-4 py-2 text-sm font-semibold disabled:opacity-60" type="button" disabled={pending || !dirty} onClick={cancel}>Cancel</button>
          </div>
        </form>
      )}
    </section>
  );
}

function RangeField({ label, error, children }: { label: string; error: string | null; children: ReactNode }) {
  return (
    <label className="text-sm">
      <span className="font-semibold text-stone-600">{label}</span>
      {children}
      {error !== null ? <span className="mt-1 block text-xs text-red-700">{error}</span> : null}
    </label>
  );
}
