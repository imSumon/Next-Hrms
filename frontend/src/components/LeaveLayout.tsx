import { useEffect, useState, type ReactNode } from 'react';
import { Alert } from 'antd';
import { fetchLeaveAccess, type LeaveAccess } from '../lib/leaveApi';
import { resultMessage, type RosterResult } from '../lib/rosterApi';
import { AppShell } from './AppShell';

/**
 * Leave workspace inside the application shell (UX-02B1: AppShell replaces the
 * former separate leave header, top links and leave-only sidebar; the leave
 * entries are now in the shared menu under Leave Management and Self-Service).
 * Pages still receive the signed-in user's own leave grants in the active
 * company; the server still enforces every grant.
 */
export function LeaveLayout({ title, info, children }: { title: string; info?: string; children: (access: LeaveAccess) => ReactNode }) {
  const [access, setAccess] = useState<RosterResult<LeaveAccess> | null>(null);

  useEffect(() => {
    const controller = new AbortController();
    fetchLeaveAccess(controller.signal).then((result) => {
      if (result.status !== 'aborted') {
        setAccess(result);
      }
    });
    return () => controller.abort();
  }, []);

  const grants = access?.status === 'ok' ? access.body : null;

  return (
    <AppShell title={title} info={info}>
      {access === null ? <p className="text-stone-600">Loading leave access.</p> : null}
      {access !== null && access.status !== 'ok' ? <Alert type="error" showIcon message={resultMessage(access)} /> : null}
      {grants ? children(grants) : null}
    </AppShell>
  );
}
