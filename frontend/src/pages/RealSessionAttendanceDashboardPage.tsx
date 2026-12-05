import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { AppShell } from '../components/AppShell';
import { DeviceSyncPanel } from '../components/DeviceSyncPanel';
import {
  attendanceMessages,
  fetchAttendanceDashboard,
  type AttendanceDashboard,
  type AttendanceReadResult,
} from '../lib/attendanceWorkflowApi';

export function RealSessionAttendanceDashboardPage() {

  return (
    <AppShell title={'Attendance Dashboard'}>
      <div className="space-y-8">
        <DashboardWorkspace />
      </div>
    </AppShell>
  );
}

function DashboardWorkspace() {
  const [date, setDate] = useState<string | null>(null);
  const [draft, setDraft] = useState('');
  const [result, setResult] = useState<AttendanceReadResult<AttendanceDashboard> | null>(null);

  useEffect(() => {
    const controller = new AbortController();
    fetchAttendanceDashboard(date, controller.signal).then((next) => {
      if (!controller.signal.aborted && next.status !== 'aborted') {
        setResult(next);
        if (next.status === 'ok' && next.body.work_date) {
          setDraft(next.body.work_date);
        }
      }
    });
    return () => controller.abort();
  }, [date]);

  if (result === null) {
    return <p className="text-stone-600">Loading the attendance dashboard.</p>;
  }
  if (result.status !== 'ok') {
    return <Blocked result={result} />;
  }
  const dashboard = result.body;

  function onSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setDate(draft === '' ? null : draft);
  }

  return (
    <div className="space-y-8">
      <section className="rounded-xl border border-stone-200 bg-white px-4 py-3 shadow-sm" aria-label="Active company">
        <p className="text-xs font-semibold uppercase tracking-wide text-stone-500">Active company</p>
        <p className="mt-1 text-lg font-semibold text-stone-900">{dashboard.company_name === '' ? '—' : dashboard.company_name}</p>
        <p className="mt-1 text-sm text-stone-600">
          Raw punches are recorded events. Day results are calculated versions. Approved corrections and missing-punch times are counted separately. An expected employee-day without a result is not counted as absent.
        </p>
        <form className="mt-3 flex flex-wrap items-end gap-3" onSubmit={onSubmit} aria-label="Choose the work date">
          <label className="text-sm">
            <span className="font-semibold text-stone-600">Work date</span>
            <input className="mt-1 rounded-lg border border-stone-300 px-3 py-2" type="date" value={draft} onChange={(event) => setDraft(event.target.value)} />
          </label>
          <button className="rounded-lg bg-stone-900 px-4 py-2 text-sm font-semibold text-white" type="submit">Show date</button>
          <Link className="text-sm font-semibold text-indigo-700" to="/session/attendance">Punches and day results</Link>
          <Link className="text-sm font-semibold text-indigo-700" to="/session/attendance/periods">Periods and reports</Link>
          <Link className="text-sm font-semibold text-indigo-700" to="/session/attendance/identities">Card identities</Link>
          <Link className="text-sm font-semibold text-indigo-700" to="/session/attendance/setup">Attendance setup</Link>
        </form>
      </section>
      {dashboard.policy_configured && dashboard.day && dashboard.queue ? (
        <ConfiguredDashboard dashboard={dashboard} />
      ) : (
        <section className="rounded-xl border border-stone-200 bg-white px-4 py-6 shadow-sm" aria-label="Attendance not configured">
          <h2 className="text-xl font-semibold">This company has no attendance policy.</h2>
          <p className="mt-2 text-sm text-stone-600">Day figures need a policy timezone, shifts and an assignment rule. Nothing is calculated until they exist.</p>
        </section>
      )}
      <DeviceSyncPanel dashboardSource={dashboard.source} />
      <IngestionPanel dashboard={dashboard} />
    </div>
  );
}

function ConfiguredDashboard({ dashboard }: { dashboard: AttendanceDashboard }) {
  const day = dashboard.day!;
  const queue = dashboard.queue!;
  const reportLink = `/session/attendance/periods?from=${queue.from}&to=${queue.to}`;
  const dayLink = `/session/attendance/periods?from=${dashboard.work_date}&to=${dashboard.work_date}`;

  return (
    <>
      <section aria-label="Work date summary">
        <h2 className="text-lg font-semibold">{dashboard.work_date} <span className="text-sm font-normal text-stone-500">({dashboard.timezone})</span></h2>
        <div className="mt-3 grid gap-4 md:grid-cols-2">
          <Panel title="Recorded" note="Expected days come from the shift rule. Punches are stored events.">
            <Metric label="Expected employee-days" value={day.expected_employee_days} />
            <Metric label="Employees with punches" value={day.employees_with_punches} />
            <Metric label="Raw punch events" value={day.raw_punch_events} />
          </Panel>
          <Panel title="Calculated" note="Current day-result versions for this date.">
            <Metric label="Results calculated" value={day.results_calculated} />
            <Metric label="Present" value={day.present} />
            <Metric label="Calculated absence" value={day.calculated_absent} hint="No usable punch inside the shift window, or outside the policy limits" />
            <Metric label="Incomplete attendance" value={day.incomplete} hint="Only one side of the day has a punch" />
            <Metric label="Non-working day" value={day.non_working} />
            <Metric label="Other status" value={day.other_status} />
            <Metric label="On approved leave" value={day.leave ?? 0} hint="Full-day leave, including two approved half days; not counted as absence" />
            <Metric label="Half-day leave" value={day.half_day_leave ?? 0} hint={`${day.half_day_leave_incomplete ?? 0} with an incomplete worked half`} />
            <Metric label="Late arrivals" value={day.late} hint={`${day.late_not_calculated} results have no late figure`} />
            <Metric label="Early departures" value={day.early_departure} hint={`${day.early_not_calculated} results have no early figure`} />
          </Panel>
          <Panel title="Not yet a result" note="These employee-days are not counted as absent.">
            <Metric label="Expected days without a result" value={day.expected_without_result} />
            <Metric label="No punch received" value={day.no_punch_received} />
            <Metric label="Punches awaiting processing" value={day.awaiting_processing} />
            <p className="mt-2 text-sm"><Link className="font-semibold text-indigo-700" to={dayLink}>Open the day report</Link></p>
          </Panel>
          <Panel title="Approved changes" note="Approved items in the current versions. Raw punches are unchanged.">
            <Metric label="Approved status corrections" value={day.approved_corrections} />
            <Metric label="Approved missing-punch times" value={day.approved_missing_punch_times} />
          </Panel>
        </div>
      </section>
      <section aria-label="Work queue">
        <h2 className="text-lg font-semibold">Work queue {queue.from} to {queue.to}</h2>
        <p className="mt-1 text-sm text-stone-600">
          {queue.basis === 'attendance_period' ? 'The attendance period covering this date, up to this date.' : 'No attendance period covers this date, so the calendar month up to this date is shown.'}
        </p>
        <div className="mt-3 grid gap-4 md:grid-cols-2">
          <Panel title="Waiting for a decision">
            <Metric label="Missing-punch requests pending review" value={queue.pending_missing_punch_requests} />
            <Metric label="Status corrections pending" value={queue.pending_corrections} />
            <Metric label="Approved times meeting a recorded punch" value={queue.missing_punch_conflicts} />
          </Panel>
          <Panel title="Waiting for processing">
            <Metric label="Expected days without a result" value={queue.expected_without_result} />
            <Metric label="Punch days without a result" value={queue.awaiting_processing} />
            <p className="mt-2 text-sm"><Link className="font-semibold text-indigo-700" to={reportLink}>Open the range report</Link></p>
          </Panel>
        </div>
      </section>
      <section className="rounded-xl border border-stone-200 bg-white px-4 py-4 shadow-sm" aria-label="Attendance period status">
        <h2 className="text-lg font-semibold">Attendance period</h2>
        {dashboard.period ? (
          <>
            <p className="mt-1 text-sm">{dashboard.period.period_start} to {dashboard.period.period_end}: {dashboard.period.period_state}</p>
            {dashboard.period.finalization_blockers.length > 0 ? (
              <ul className="mt-2 list-disc pl-5 text-sm text-stone-700" aria-label="Finalization blockers">
                {dashboard.period.finalization_blockers.map((blocker) => <li key={blocker}>{blocker}</li>)}
              </ul>
            ) : <p className="mt-2 text-sm text-stone-600">{dashboard.period.period_state === 'open' ? 'Nothing blocks finalization.' : 'The period is finalized.'}</p>}
          </>
        ) : <p className="mt-1 text-sm text-stone-600">No attendance period covers this date.</p>}
        <p className="mt-2 text-sm"><Link className="font-semibold text-indigo-700" to="/session/attendance/periods">Manage periods</Link></p>
      </section>
    </>
  );
}

function IngestionPanel({ dashboard }: { dashboard: AttendanceDashboard }) {
  return (
    <section className="rounded-xl border border-stone-200 bg-white px-4 py-4 shadow-sm" aria-label="Recorded punch sources">
      <h2 className="text-lg font-semibold">Recorded punch sources</h2>
      <p className="mt-1 text-sm text-stone-600">Latest stored punch per named source in this company. A refused import stores nothing, so failed imports are not listed.</p>
      {dashboard.ingestion.length === 0 ? <p className="mt-2 text-sm">No punch has been recorded for this company.</p> : (
        <ul className="mt-2 space-y-1 text-sm">
          {dashboard.ingestion.map((row) => (
            <li key={row.source_name}>{row.source_name}: {row.events} events, last stored {row.latest_ingested_at ?? '—'}, latest event {row.latest_event_at ?? '—'}</li>
          ))}
        </ul>
      )}
    </section>
  );
}

function Panel({ title, note, children }: { title: string; note?: string; children: ReactNode }) {
  return (
    <div className="rounded-xl border border-stone-200 bg-white px-4 py-4 shadow-sm">
      <h3 className="font-semibold">{title}</h3>
      {note ? <p className="mt-1 text-xs text-stone-500">{note}</p> : null}
      <dl className="mt-2 space-y-1 text-sm">{children}</dl>
    </div>
  );
}

function Metric({ label, value, hint }: { label: string; value: number; hint?: string }) {
  return (
    <div className="flex items-baseline justify-between gap-3">
      <dt className="text-stone-600">{label}{hint ? <span className="block text-xs text-stone-400">{hint}</span> : null}</dt>
      <dd className="font-semibold">{value}</dd>
    </div>
  );
}

function Blocked({ result }: { result: { status: string; message?: string } }) {
  if (result.status === 'unauthenticated') {
    return (
      <section className="rounded-xl border border-stone-200 bg-white px-4 py-6 shadow-sm">
        <h2 className="text-xl font-semibold">{attendanceMessages.unauthenticated}</h2>
        <p className="mt-3"><a className="font-semibold text-indigo-700" href="/login">Open Laravel login</a></p>
      </section>
    );
  }
  if (result.status === 'forbidden' && result.message === 'An active company must be selected.') {
    return (
      <section className="rounded-xl border border-stone-200 bg-white px-4 py-6 shadow-sm">
        <h2 className="text-xl font-semibold">An active company must be selected.</h2>
        <p className="mt-3"><a className="font-semibold text-indigo-700" href="/company">Choose a company</a></p>
      </section>
    );
  }
  return (
    <section className="rounded-xl border border-stone-200 bg-white px-4 py-6 shadow-sm">
      <h2 className="text-xl font-semibold">{result.message ?? attendanceMessages.error}</h2>
    </section>
  );
}
