import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import {
  attendanceMessages,
  confirmDeviceImport,
  fetchDeviceSyncStatus,
  previewDeviceImport,
  type AttendanceReadResult,
  type DeviceImportResult,
  type DeviceLogSourceState,
  type DeviceSyncRun,
  type DeviceSyncStatus,
  type DeviceSyncSummary,
} from '../lib/attendanceWorkflowApi';

/**
 * ATT-SYNC-02: synchronization on the Attendance Dashboard, in two labelled steps.
 * 1. Upstream VLOG refresh — outside NREE; only its freshness is shown here.
 * 2. NREE import — preview (fingerprint), then Sync now with that fingerprint. Never calculates.
 */
export function DeviceSyncPanel({ dashboardSource }: { dashboardSource?: DeviceLogSourceState }) {
  const [status, setStatus] = useState<AttendanceReadResult<DeviceSyncStatus> | null>(null);
  const [reload, setReload] = useState(0);

  useEffect(() => {
    const controller = new AbortController();
    void fetchDeviceSyncStatus(controller.signal).then((result) => { if (result.status !== 'aborted') setStatus(result); });
    return () => controller.abort();
  }, [reload]);

  if (status === null) {
    return <section className="rounded-xl border border-stone-200 bg-white px-4 py-4 text-sm shadow-sm" aria-label="Synchronization">Loading synchronization status…</section>;
  }
  if (status.status !== 'ok') {
    return (
      <section className="rounded-xl border border-stone-200 bg-white px-4 py-4 text-sm shadow-sm" aria-label="Synchronization">
        <p role="alert">{status.status === 'unauthenticated' ? attendanceMessages.unauthenticated : status.status === 'aborted' ? '' : status.message}</p>
      </section>
    );
  }

  return (
    <section className="space-y-4 rounded-xl border border-stone-200 bg-white px-4 py-4 shadow-sm" aria-label="Synchronization" data-testid="device-sync-panel">
      <h2 className="text-lg font-semibold">Synchronization</h2>
      <p className="text-sm text-stone-600">
        Legacy shared table <code>{status.body.source.table}</code>, read only. Its company column exists but is not consistently populated (device punches leave it empty), so a card counts for this company only through a punch identity this company holds.{' '}
        <Link className="font-semibold text-indigo-700" to="/session/attendance/identities">Register or review card identities</Link>
      </p>
      {dashboardSource && (dashboardSource.status === 'unavailable' || dashboardSource.status === 'refused') && dashboardSource.message ? <p className="text-sm" role="alert">{dashboardSource.message}</p> : null}
      <UpstreamStep status={status.body} />
      <ImportStep status={status.body} onDone={() => setReload((value) => value + 1)} />
    </section>
  );
}

function UpstreamStep({ status }: { status: DeviceSyncStatus }) {
  const f = status.freshness;
  return (
    <div className="rounded-lg border border-stone-200 px-3 py-3 text-sm" data-testid="sync-upstream-step">
      <h3 className="font-semibold">Step 1 — Upstream VLOG refresh (outside NREE)</h3>
      <p className="mt-1 text-stone-600">{status.upstream_refresh}</p>
      {f === null ? <p className="mt-2">No source connection is configured.</p> : null}
      {f?.connectivity === 'failed' ? (
        <p className="mt-2 rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-red-900" role="alert" data-testid="sync-connectivity-failed">
          <strong>Connection failure:</strong> {f.message}
        </p>
      ) : null}
      {f && f.connectivity !== 'failed' ? (
        <dl className="mt-2 grid gap-2 md:grid-cols-2">
          <div className={`rounded-lg border px-3 py-2 ${f.biometric?.status === 'delayed' ? 'border-amber-300 bg-amber-50 text-amber-900' : 'border-stone-200'}`} data-testid="sync-biometric-freshness">
            <dt className="font-semibold">Biometric devices</dt>
            <dd>
              Latest relayed punch {f.biometric?.latest_wall_time ?? f.source_latest_wall_time ?? '—'}
              {f.biometric?.lag_minutes != null ? ` (${formatLag(f.biometric.lag_minutes)} behind)` : ''}.
              {f.biometric?.status === 'delayed' ? ' Delayed upstream.' : ''} {f.biometric?.guidance ?? ''}
            </dd>
            <dd className="mt-1 font-semibold" data-testid="sync-biometric-basis">{basisLabel(status.time_bases?.biometric ?? null, 'D-SYNC-03')}</dd>
          </div>
          <div className="rounded-lg border border-stone-200 px-3 py-2" data-testid="sync-geo-freshness">
            <dt className="font-semibold">GEO check-ins (scheduled)</dt>
            <dd>
              Latest relayed check-in {f.geo?.latest_wall_time ?? '—'}. Last scheduled relay {f.geo?.last_scheduled_relay ?? '—'}, next {f.geo?.next_scheduled_relay ?? '—'}. {f.geo?.guidance ?? ''}
            </dd>
            <dd className="mt-1 font-semibold" data-testid="sync-geo-basis">{basisLabel(status.time_bases?.geo ?? null, 'D-SYNC-03-GEO')}</dd>
          </div>
          <p className="text-stone-500 md:col-span-2">Checked {f.checked_at ?? '—'}. Not real-time attendance.</p>
        </dl>
      ) : null}
    </div>
  );
}

function ImportStep({ status, onDone }: { status: DeviceSyncStatus; onDone: () => void }) {
  const [from, setFrom] = useState(status.suggested_range.from ?? status.suggested_range.to);
  const [to, setTo] = useState(status.suggested_range.to);
  const [preview, setPreview] = useState<DeviceImportResult | null>(null);
  const [result, setResult] = useState<DeviceImportResult | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [busy, setBusy] = useState<'preview' | 'sync' | null>(null);
  const [previewedAt, setPreviewedAt] = useState<string | null>(null);

  // Preview can be repeated for the same range; it is disabled only while a request is running,
  // and the earlier result is cleared so a stale fingerprint can never be used meanwhile.
  async function onPreview() {
    setBusy('preview');
    setMessage(null);
    setResult(null);
    setPreview(null);
    try {
      const response = await previewDeviceImport(from, to);
      if (response.status === 'ok') {
        setPreview(response.body);
        setPreviewedAt(new Date().toLocaleTimeString());
      } else {
        setMessage(response.status === 'unauthenticated' ? attendanceMessages.unauthenticated : response.message);
      }
    } catch {
      setMessage('The preview could not be loaded. Try again.');
    } finally {
      setBusy(null);
    }
  }

  async function onSync() {
    if (!preview) return;
    setBusy('sync');
    setMessage(null);
    try {
      const response = await confirmDeviceImport(from, to, preview.fingerprint);
      setPreview(null);
      if (response.status === 'ok') {
        setResult(response.body);
        onDone();
      } else {
        setMessage(response.status === 'unauthenticated' ? attendanceMessages.unauthenticated : response.message);
      }
    } catch {
      setPreview(null);
      setMessage('The synchronization result could not be read. Check the last synchronization before trying again.');
    } finally {
      setBusy(null);
    }
  }

  const syncDisabled = !status.sync_enabled || preview === null || busy !== null;

  return (
    <div className="rounded-lg border border-stone-200 px-3 py-3 text-sm" data-testid="sync-import-step">
      <h3 className="font-semibold">Step 2 — NREE attendance import</h3>
      <p className="mt-1 text-stone-600">Copies punches of this company&apos;s registered cards into NREE. Repeated rows are recognised and not stored twice. Attendance is not calculated.</p>
      <LastRun label="Last successful synchronization" run={status.last_successful_sync} testId="sync-last-success" />
      {status.last_attempt && status.last_attempt.action === 'device_import_failed' ? <LastRun label="Last attempt failed" run={status.last_attempt} testId="sync-last-failed" /> : null}
      <div className="mt-3 flex flex-wrap items-end gap-3">
        <label>
          <span className="font-semibold text-stone-600">From</span>
          <input className="mt-1 block rounded-lg border border-stone-300 px-3 py-2" type="date" value={from} onChange={(event) => { setFrom(event.target.value); setPreview(null); }} />
        </label>
        <label>
          <span className="font-semibold text-stone-600">To</span>
          <input className="mt-1 block rounded-lg border border-stone-300 px-3 py-2" type="date" value={to} onChange={(event) => { setTo(event.target.value); setPreview(null); }} />
        </label>
        <button className="rounded-lg border border-stone-300 px-4 py-2 font-semibold disabled:cursor-not-allowed disabled:text-stone-400" type="button" disabled={busy !== null || !from || !to} aria-busy={busy === 'preview'} onClick={() => void onPreview()} data-testid="sync-preview-button">{busy === 'preview' ? 'Previewing…' : 'Preview source records'}</button>
        <button className="rounded-lg bg-indigo-700 px-4 py-2 font-semibold text-white disabled:cursor-not-allowed disabled:bg-stone-300" type="button" disabled={syncDisabled} onClick={() => void onSync()} data-testid="sync-now">Sync now</button>
      </div>
      {status.suggested_range.reasons.length > 0 ? <p className="mt-2 text-stone-500" data-testid="sync-suggested-range">Suggested range: {status.suggested_range.reasons.join(' ')}</p> : null}
      {!status.sync_enabled && status.sync_blocked_reason ? <p className="mt-2 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-amber-900" role="status" data-testid="sync-blocked">Sync now is unavailable: {status.sync_blocked_reason}</p> : null}
      {message ? <p className="mt-2" role="alert">{message}</p> : null}
      {preview ? (
        <div className="mt-3" data-testid="sync-preview">
          <p>{preview.row_count} source rows{preview.truncated ? ` (limited to ${preview.max_rows}; run again for the rest)` : ''}. Nothing has been imported yet.{previewedAt ? <span className="text-stone-500" data-testid="sync-previewed-at"> Previewed at {previewedAt}.</span> : null}</p>
          <Counts summary={summarise(preview.counts)} />
          {preview.scope ? <p className="mt-2 text-stone-600">{preview.scope.registered_cards} registered card{preview.scope.registered_cards === 1 ? '' : 's'}. {preview.scope.rule}</p> : null}
          <RowsTable rows={preview.rows ?? []} />
        </div>
      ) : null}
      {result ? (
        <div className="mt-3" data-testid="sync-result">
          <p className="font-semibold">Synchronization {result.status === 'completed' ? 'completed' : 'completed with exceptions'}.</p>
          <Counts summary={result.summary ?? summarise(result.counts)} />
        </div>
      ) : null}
      <p className="mt-3 text-stone-500" data-testid="sync-automatic">Automatic synchronization: {status.automatic_sync.enabled ? 'on' : 'off'}. {status.automatic_sync.note}</p>
    </div>
  );
}

function RowsTable({ rows }: { rows: NonNullable<DeviceImportResult['rows']> }) {
  if (rows.length === 0) {
    return <p className="mt-2 text-stone-600">No source rows for this company&apos;s registered cards in this range.</p>;
  }
  return (
    <table className="mt-2 w-full border-collapse text-left" data-testid="sync-preview-rows">
      <thead>
        <tr className="border-b border-stone-200 text-stone-500">
          <th className="px-2 py-2 font-semibold" scope="col">Source row</th>
          <th className="px-2 py-2 font-semibold" scope="col">Source</th>
          <th className="px-2 py-2 font-semibold" scope="col">Source time</th>
          <th className="px-2 py-2 font-semibold" scope="col">Card</th>
          <th className="px-2 py-2 font-semibold" scope="col">Employee</th>
          <th className="px-2 py-2 font-semibold" scope="col">Outcome</th>
        </tr>
      </thead>
      <tbody>
        {rows.map((row) => (
          <tr key={row.source_event_id} className="border-b border-stone-100">
            <td className="px-2 py-2">{row.source_event_id}</td>
            <td className="px-2 py-2" data-testid="sync-row-kind">{kindLabel(row.source_kind)}</td>
            <td className="px-2 py-2">{row.source_wall_time ?? '—'}</td>
            <td className="px-2 py-2">{row.identity_value ?? '—'}</td>
            <td className="px-2 py-2">{row.employee_code ?? '—'}</td>
            <td className="px-2 py-2">{row.outcome}{row.message ? ` — ${row.message}` : ''}</td>
          </tr>
        ))}
      </tbody>
    </table>
  );
}

function LastRun({ label, run, testId }: { label: string; run: DeviceSyncRun | null; testId: string }) {
  return (
    <p className="mt-2" data-testid={testId}>
      <span className="font-semibold">{label}:</span>{' '}
      {run === null ? 'none yet.' : `${run.acted_at ?? '—'}, source dates ${run.from ?? '—'} to ${run.to ?? '—'}${run.summary ? ` — ${run.summary.imported} imported, ${run.summary.duplicate} duplicate, ${run.summary.skipped} skipped, ${run.summary.blocked ?? 0} blocked, ${run.summary.failed} failed` : ''}${run.failure ? ` — ${run.failure.replace('_', ' ')}` : ''}${run.retry_from ? `; rows from ${run.retry_from} will be retried` : ''}.`}
    </p>
  );
}

function Counts({ summary }: { summary: DeviceSyncSummary }) {
  const items: Array<[string, number]> = [['Read', summary.read], ['Imported', summary.imported], ['Duplicate', summary.duplicate], ['Skipped', summary.skipped], ['Blocked', summary.blocked ?? 0], ['Failed', summary.failed]];
  return (
    <dl className="mt-2 grid gap-2 md:grid-cols-6">
      {items.map(([name, value]) => (
        <div key={name}><dt className="text-stone-500">{name}</dt><dd className="font-semibold">{value}</dd></div>
      ))}
    </dl>
  );
}

/** Same grouping as the server summary: a preview's importable rows are not imported yet. */
function summarise(counts: Record<string, number> | undefined): DeviceSyncSummary {
  const c = counts ?? {};
  const read = Object.values(c).reduce((sum, value) => sum + value, 0);
  const imported = c.recorded ?? 0;
  const duplicate = c.already_recorded ?? 0;
  const skipped = c.unmapped ?? 0;
  const importable = c.importable ?? 0;
  // ATT-SYNC-03: rows whose source is not authorized are kept for a later run, not failed.
  const blocked = (c.time_basis_unapproved ?? 0) + (c.unknown_source ?? 0) + (c.geo_company_mismatch ?? 0);
  return { read, imported, duplicate, skipped, blocked, failed: read - imported - duplicate - skipped - blocked - importable };
}

function kindLabel(kind: 'geo' | 'biometric' | 'unknown' | undefined): string {
  return kind === 'geo' ? 'GEO' : kind === 'biometric' ? 'Biometric' : kind === 'unknown' ? 'Unknown' : '—';
}

function basisLabel(zone: string | null, decision: string): string {
  return zone ? `Time basis: approved (${zone}, wall time unchanged).` : `Time basis: not approved (${decision}); these rows are blocked.`;
}

function formatLag(minutes: number): string {
  return minutes >= 120 ? `${Math.floor(minutes / 60)} h ${minutes % 60} min` : `${minutes} min`;
}
