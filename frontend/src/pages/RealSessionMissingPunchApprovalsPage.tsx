import { useCallback, useEffect, useState } from 'react';
import { AppShell } from '../components/AppShell';
import {
  attendanceMessages,
  decideMissingPunch,
  fetchPendingMissingPunches,
  type PendingMissingPunch,
} from '../lib/attendanceWorkflowApi';

/**
 * ATT-FIX-04: independent missing-punch review.
 * Backend enforces permission, company scope and maker-checker rules.
 */
export function RealSessionMissingPunchApprovalsPage() {
  const [rows, setRows] = useState<PendingMissingPunch[] | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState<string | null>(null);

  const load = useCallback(async (signal?: AbortSignal) => {
    const result = await fetchPendingMissingPunches(signal);

    if (result.status === 'aborted') return;

    if (result.status === 'ok') {
      setRows(result.body.data);
      setMessage(null);
      return;
    }

    setRows([]);
    setMessage(
      result.status === 'unauthenticated'
        ? attendanceMessages.unauthenticated
        : result.message
    );
  }, []);

  useEffect(() => {
    const controller = new AbortController();
    void load(controller.signal);
    return () => controller.abort();
  }, [load]);

  async function decide(
    row: PendingMissingPunch,
    decision: 'approved' | 'rejected'
  ) {
    if (!row.can_decide || pending !== null) return;

    setPending(row.id);
    setNotice(null);

    const who = `${row.employee_code ?? row.employee_id} ${row.work_date}`;

    try {
      const result = await decideMissingPunch(row.id, decision);

      if (result.status === 'ok') {
        setNotice(
          decision === 'approved'
            ? `${who}: approved and attendance recalculated.`
            : `${who}: rejected; current attendance remains unchanged.`
        );
      } else {
        setNotice(
          result.status === 'unauthenticated'
            ? attendanceMessages.unauthenticated
            : `${who}: ${result.message}`
        );
      }

      await load();
    } catch {
      setNotice(
        `${who}: decision could not be confirmed. Refresh before retrying.`
      );
    } finally {
      setPending(null);
    }
  }

  return (
    <AppShell title="Missing-Punch Approvals">
      <div className="space-y-4">
        <p className="max-w-3xl text-sm text-stone-600">
          Missing IN or OUT requests waiting for independent review.
          Approval recalculates attendance without modifying raw punches.
          You cannot decide your own request.
        </p>

        {notice ? (
          <p className="rounded-lg border border-stone-200 bg-white px-3 py-2 text-sm" role="status">
            {notice}
          </p>
        ) : null}

        {message ? (
          <p className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">
            {message}
          </p>
        ) : null}

        {rows === null ? (
          <p className="text-sm text-stone-600" role="status">
            Loading missing-punch requests.
          </p>
        ) : null}

        {rows !== null && rows.length === 0 && message === null ? (
          <p className="text-sm text-stone-600">
            No missing-punch request is waiting for a decision.
          </p>
        ) : null}

        {rows !== null && rows.length > 0 ? (
          <div className="overflow-x-auto rounded-xl border border-stone-200 bg-white shadow-sm">
            <table className="min-w-full text-left text-sm">
              <thead className="bg-stone-50 text-stone-600">
                <tr>
                  <th className="px-3 py-2">Employee</th>
                  <th className="px-3 py-2">Work date</th>
                  <th className="px-3 py-2">Missing punch</th>
                  <th className="px-3 py-2">Requested time</th>
                  <th className="px-3 py-2">Reason</th>
                  <th className="px-3 py-2">Requested by</th>
                  <th className="px-3 py-2">Decision</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((row) => (
                  <tr key={row.id} className="border-t border-stone-100">
                    <td className="px-3 py-2">
                      {row.employee_code ?? row.employee_id}
                      {row.display_name ? (
                        <span className="block text-xs text-stone-500">
                          {row.display_name}
                        </span>
                      ) : null}
                    </td>
                    <td className="px-3 py-2">{row.work_date}</td>
                    <td className="px-3 py-2">
                      {row.punch_side.toUpperCase()}
                    </td>
                    <td className="px-3 py-2">
                      {row.requested_event_at ?? '-'}
                    </td>
                    <td className="px-3 py-2">{row.reason}</td>
                    <td className="px-3 py-2">
                      {row.requested_by_name ?? row.requested_by_user_id}
                    </td>
                    <td className="px-3 py-2">
                      {row.can_decide ? (
                        <span className="flex flex-wrap gap-2">
                          <button
                            className="rounded-lg bg-stone-900 px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-60"
                            type="button"
                            disabled={pending !== null}
                            onClick={() => void decide(row, 'approved')}
                          >
                            Approve
                          </button>
                          <button
                            className="rounded-lg border border-stone-300 px-3 py-1.5 text-xs font-semibold disabled:opacity-60"
                            type="button"
                            disabled={pending !== null}
                            onClick={() => void decide(row, 'rejected')}
                          >
                            Reject
                          </button>
                        </span>
                      ) : (
                        <span className="text-xs text-stone-500">
                          Your own request: independent reviewer required.
                        </span>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        ) : null}
      </div>
    </AppShell>
  );
}