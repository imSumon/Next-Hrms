import { useEffect, useState, type FormEvent } from 'react';
import {
  attendanceMessages,
  decidePunchAttribution,
  fetchPunchOverlaps,
  submitPunchAttribution,
  type AttendanceReadResult,
  type AttendanceWriteResult,
  type PunchOverlapRow,
} from '../lib/attendanceWorkflowApi';
import { backToEditing, candidateDates, confirmationLines, confirmationWarning, confirmedPayload, decisionNotice, editDraft, overlapState, overlapStateLabel, punchLocalTime, requesterLabel, reviewDraft, startRequestFlow, type RequestFlow } from '../lib/punchAttributionView';

type Overlaps = AttendanceReadResult<{ company_name: string; data: PunchOverlapRow[] }>;

function writeMessage(result: AttendanceWriteResult<unknown>): string {
  if (result.status === 'ok') {
    return '';
  }
  return result.status === 'unauthenticated' ? attendanceMessages.unauthenticated : result.message;
}

function monthStart(): string {
  const now = new Date();
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-01`;
}

function today(): string {
  const now = new Date();
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
}

/**
 * ATT-CALC-UAT-14: overlapping electronic punches and their audited
 * attribution. Punch-recording writers submit a request with a reason and
 * evidence; a different user holding review_punch_attribution approves or
 * rejects it. The server computes the candidate dates, enforces every
 * permission and never changes the punch; nothing is recalculated here.
 */
export function PunchAttributionPanel() {
  const [from, setFrom] = useState(monthStart());
  const [to, setTo] = useState(today());
  const [range, setRange] = useState<{ from: string; to: string }>({ from: monthStart(), to: today() });
  const [overlaps, setOverlaps] = useState<Overlaps | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  const [notice, setNotice] = useState('');

  useEffect(() => {
    const controller = new AbortController();
    setOverlaps(null);
    fetchPunchOverlaps(range.from, range.to, controller.signal).then((result) => {
      if (!controller.signal.aborted && result.status !== 'aborted') {
        setOverlaps(result);
      }
    });
    return () => controller.abort();
  }, [range, reloadKey]);

  function onFilter(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setNotice('');
    setRange({ from, to });
  }

  function changed(message: string) {
    setNotice(message);
    setReloadKey((value) => value + 1);
  }

  return (
    <section className="rounded-xl border border-stone-200 bg-white px-4 py-4 shadow-sm" aria-label="Overlapping punches">
      <h2 className="text-lg font-semibold">Overlapping punches</h2>
      <p className="mt-1 text-sm text-stone-600">
        An electronic punch inside the punch windows of two attendance dates refuses both dates. Choose which date it belongs to, with a reason and evidence; an independent reviewer decides. The punch itself is never changed and nothing is recalculated here.
      </p>
      <form className="mt-3 flex flex-wrap items-end gap-3" onSubmit={onFilter} aria-label="Overlapping punch date range">
        <label className="text-sm">
          <span className="font-semibold text-stone-600">From</span>
          <input className="mt-1 block rounded-lg border border-stone-300 px-3 py-2" type="date" value={from} onChange={(event) => setFrom(event.target.value)} required />
        </label>
        <label className="text-sm">
          <span className="font-semibold text-stone-600">To</span>
          <input className="mt-1 block rounded-lg border border-stone-300 px-3 py-2" type="date" value={to} onChange={(event) => setTo(event.target.value)} required />
        </label>
        <button className="rounded-lg bg-stone-900 px-4 py-2 text-sm font-semibold text-white" type="submit">Show overlaps</button>
        <span className="text-xs text-stone-500">At most 31 days.</span>
      </form>
      {notice !== '' ? <p className="mt-3 rounded-lg border border-stone-200 bg-stone-50 px-3 py-2 text-sm text-stone-800" role="status">{notice}</p> : null}
      <OverlapList overlaps={overlaps} onChanged={changed} onNotice={setNotice} />
    </section>
  );
}

function OverlapList({ overlaps, onChanged, onNotice }: { overlaps: Overlaps | null; onChanged: (message: string) => void; onNotice: (message: string) => void }) {
  if (overlaps === null || overlaps.status === 'aborted') {
    return <p className="mt-3 text-sm text-stone-600">Loading overlapping punches.</p>;
  }
  if (overlaps.status === 'unauthenticated') {
    return <p className="mt-3 text-sm text-stone-700" role="alert">{attendanceMessages.unauthenticated}</p>;
  }
  if (overlaps.status === 'forbidden') {
    return <p className="mt-3 text-sm text-stone-700" role="alert">{overlaps.message} Overlapping punches are listed for punch-recording writers and punch-attribution reviewers.</p>;
  }
  if (overlaps.status === 'error') {
    return <p className="mt-3 text-sm text-stone-700" role="alert">The overlapping punches could not be loaded. Check that the range has real dates and at most 31 days.</p>;
  }
  if (overlaps.body.data.length === 0) {
    return <p className="mt-3 text-sm text-stone-600">No punch in this range lies in the punch windows of two attendance dates.</p>;
  }

  return (
    <ul className="mt-4 space-y-3" aria-label="Overlapping punch list">
      {overlaps.body.data.map((row) => <OverlapItem key={`${row.punch_event_id}|${row.earlier_work_date}|${row.later_work_date}`} row={row} onChanged={onChanged} onNotice={onNotice} />)}
    </ul>
  );
}

function OverlapItem({ row, onChanged, onNotice }: { row: PunchOverlapRow; onChanged: (message: string) => void; onNotice: (message: string) => void }) {
  const state = overlapState(row);
  const tone = state === 'unresolved' ? 'border-amber-300 bg-amber-50' : state === 'submitted' ? 'border-indigo-200 bg-indigo-50' : 'border-emerald-200 bg-emerald-50';

  return (
    <li className={`rounded-lg border px-3 py-3 text-sm ${tone}`}>
      <p className="font-semibold">{row.employee_code ?? row.employee_id} {row.display_name ?? ''}</p>
      <p className="mt-1 text-stone-700">
        Electronic punch at {punchLocalTime(row.event_at)} (punch {row.punch_event_id}) lies in the punch windows of {row.earlier_work_date} and {row.later_work_date}.
      </p>
      <p className="mt-1 font-semibold text-stone-800">{overlapStateLabel(row)}</p>
      {state === 'unresolved' ? <RequestForm row={row} onChanged={onChanged} onNotice={onNotice} /> : null}
      {state !== 'unresolved' && row.attribution !== null ? (
        <div className="mt-2 text-stone-700">
          <p>Reason: {row.attribution.reason}</p>
          <p>Evidence: {row.attribution.evidence}</p>
          <p>Requested by {requesterLabel(row.attribution)}{row.attribution.requested_at ? ` at ${row.attribution.requested_at}` : ''}</p>
          {row.attribution.decided_by_user_id ? <p>Decided by user {row.attribution.decided_by_user_id}{row.attribution.decided_at ? ` at ${row.attribution.decided_at}` : ''}</p> : null}
        </div>
      ) : null}
      {state === 'submitted' && row.attribution !== null ? <ReviewActions attributionId={row.attribution.id} onChanged={onChanged} onNotice={onNotice} /> : null}
    </li>
  );
}

function RequestForm({ row, onChanged, onNotice }: { row: PunchOverlapRow; onChanged: (message: string) => void; onNotice: (message: string) => void }) {
  const [flow, setFlow] = useState<RequestFlow>(startRequestFlow);
  const [pending, setPending] = useState(false);
  const [error, setError] = useState('');
  const { selected, reason, evidence } = flow.draft;
  const reviewed = confirmedPayload(flow);
  const locked = reviewed !== null || pending;

  function review(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError('');
    const next = reviewDraft(flow, row);
    setFlow(next);
    if (next.mode === 'editing') {
      setError(next.problems.join(' '));
    }
  }

  async function submit() {
    const payload = confirmedPayload(flow);
    if (payload === null) {
      return;
    }
    setPending(true);
    const result = await submitPunchAttribution(payload.punchEventId, payload.selectedWorkDate, payload.reason, payload.evidence);
    setPending(false);
    setFlow(backToEditing);
    if (result.status === 'ok') {
      onChanged(`The attribution request for ${result.body.selected_work_date ?? payload.selectedWorkDate} was submitted for independent review. No attendance was recalculated.`);
      return;
    }
    setError(writeMessage(result));
    onNotice('');
  }

  return (
    <form className="mt-3 space-y-3 border-t border-amber-200 pt-3" onSubmit={review} aria-label={`Attribute punch ${row.punch_event_id}`}>
      <fieldset disabled={locked}>
        <legend className="font-semibold text-stone-700">The punch belongs to</legend>
        <div className="mt-1 flex flex-wrap gap-4">
          {candidateDates(row).map((date) => (
            <label key={date} className="flex items-center gap-2">
              <input type="radio" name={`attribution-${row.punch_event_id}`} value={date} checked={selected === date} onChange={() => setFlow((current) => editDraft(current, { selected: date }))} />
              <span>{date}</span>
            </label>
          ))}
        </div>
      </fieldset>
      <label className="block">
        <span className="font-semibold text-stone-700">Reason</span>
        <textarea className="mt-1 block w-full rounded-lg border border-stone-300 px-3 py-2 disabled:bg-stone-100" rows={2} maxLength={500} value={reason} disabled={locked} onChange={(event) => { const value = event.target.value; setFlow((current) => editDraft(current, { reason: value })); }} required />
      </label>
      <label className="block">
        <span className="font-semibold text-stone-700">Supporting evidence</span>
        <textarea className="mt-1 block w-full rounded-lg border border-stone-300 px-3 py-2 disabled:bg-stone-100" rows={2} maxLength={2000} value={evidence} disabled={locked} onChange={(event) => { const value = event.target.value; setFlow((current) => editDraft(current, { evidence: value })); }} placeholder="For example: gate register, supervisor handover sheet" required />
      </label>
      {error !== '' ? <p className="text-sm text-red-700" role="alert">{error}</p> : null}
      {reviewed !== null ? (
        <div className="rounded-lg border border-stone-300 bg-white px-3 py-2" role="alert" aria-label="Confirm the request">
          <p className="font-semibold">Confirm the request</p>
          <dl className="mt-2 space-y-1">
            {confirmationLines(row, reviewed).map((line) => (
              <div key={line.label}>
                <dt className="inline font-semibold text-stone-700">{line.label}: </dt>
                <dd className="inline whitespace-pre-wrap break-words">{line.value}</dd>
              </div>
            ))}
          </dl>
          <p className="mt-2 font-semibold text-amber-900">{confirmationWarning}</p>
          <div className="mt-2 flex flex-wrap gap-2">
            <button className="rounded-lg bg-stone-900 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60" type="button" disabled={pending} onClick={() => void submit()}>Confirm and submit</button>
            <button className="rounded-lg border border-stone-300 px-4 py-2 text-sm font-semibold" type="button" disabled={pending} onClick={() => setFlow(backToEditing)}>Back</button>
          </div>
        </div>
      ) : (
        <button className="rounded-lg bg-stone-900 px-4 py-2 text-sm font-semibold text-white" type="submit">Review request</button>
      )}
    </form>
  );
}

function ReviewActions({ attributionId, onChanged, onNotice }: { attributionId: string; onChanged: (message: string) => void; onNotice: (message: string) => void }) {
  const [confirming, setConfirming] = useState<'approved' | 'rejected' | null>(null);
  const [pending, setPending] = useState(false);
  const [error, setError] = useState('');

  async function decide(decision: 'approved' | 'rejected') {
    setPending(true);
    const result = await decidePunchAttribution(attributionId, decision);
    setPending(false);
    setConfirming(null);
    if (result.status === 'ok') {
      onChanged(decisionNotice(result.body));
      return;
    }
    // 403 (no review_punch_attribution grant), self-review refusal, an already decided
    // request or changed punch windows all come back with the server's own message.
    setError(writeMessage(result));
    onNotice('');
  }

  return (
    <div className="mt-3 border-t border-indigo-200 pt-3">
      <p className="text-xs text-stone-600">Independent review: needs the review_punch_attribution grant; the requester cannot decide their own request.</p>
      {error !== '' ? <p className="mt-2 text-sm text-red-700" role="alert">{error}</p> : null}
      {confirming === null ? (
        <div className="mt-2 flex flex-wrap gap-2">
          <button className="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white" type="button" onClick={() => { setError(''); setConfirming('approved'); }}>Approve</button>
          <button className="rounded-lg border border-stone-300 px-4 py-2 text-sm font-semibold" type="button" onClick={() => { setError(''); setConfirming('rejected'); }}>Reject</button>
        </div>
      ) : (
        <div className="mt-2 rounded-lg border border-stone-300 bg-white px-3 py-2" role="alert">
          <p className="font-semibold">{confirming === 'approved' ? 'Approve this attribution?' : 'Reject this attribution?'}</p>
          <p className="mt-1">{confirming === 'approved' ? 'The decision is final. The punch will count only for the requested date; the affected dates then need recalculation.' : 'The decision is final. Both dates stay refused until a new request is approved.'}</p>
          <div className="mt-2 flex flex-wrap gap-2">
            <button className="rounded-lg bg-stone-900 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60" type="button" disabled={pending} onClick={() => void decide(confirming)}>{confirming === 'approved' ? 'Confirm approval' : 'Confirm rejection'}</button>
            <button className="rounded-lg border border-stone-300 px-4 py-2 text-sm font-semibold" type="button" disabled={pending} onClick={() => setConfirming(null)}>Back</button>
          </div>
        </div>
      )}
    </div>
  );
}
