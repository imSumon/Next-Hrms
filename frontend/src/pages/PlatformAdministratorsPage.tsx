import { useCallback, useEffect, useState } from 'react';
import { Alert, Button, Input, Select, Space, Tag } from 'antd';
import { PlatformShell } from '../components/PlatformShell';
import { PlatformReasonModal } from '../components/PlatformReasonModal';
import {
  fetchPlatformAdministrators,
  permissionLabel,
  platformPost,
  TIER_LABELS,
  type PlatformAdministratorRow,
} from '../lib/platformApi';
import { formatDateTime } from './platformFormat';
import './HROperationsDashboard.css';

/**
 * M3-C: platform administrator management (platform.admins.manage, Super Admin only).
 * Existing users only (D3). Only keys delegable to the administrator's tier are offered;
 * the server refuses self-grants, escalation and deactivating the last active Super Admin.
 */
export function PlatformAdministratorsPage() {
  return (
    <PlatformShell title="Administrators">
      <PlatformAdministratorsContent />
    </PlatformShell>
  );
}

type Action =
  | { kind: 'appoint' }
  | { kind: 'status'; row: PlatformAdministratorRow; status: 'active' | 'inactive' }
  | { kind: 'grant' | 'revoke'; row: PlatformAdministratorRow; permission: string }
  | null;

function PlatformAdministratorsContent() {
  const [rows, setRows] = useState<PlatformAdministratorRow[] | null>(null);
  const [tiers, setTiers] = useState<string[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [action, setAction] = useState<Action>(null);
  const [email, setEmail] = useState('');
  const [tier, setTier] = useState('platform_hr_admin');

  const load = useCallback((signal?: AbortSignal) => {
    void fetchPlatformAdministrators(signal).then((result) => {
      if (signal?.aborted) {
        return;
      }
      if (result.status === 'ok') {
        setRows(result.data.administrators);
        setTiers(result.data.tiers);
        setError(null);
      } else if (result.status === 'unauthenticated') {
        window.location.replace('/login');
      } else {
        setError(result.status === 'forbidden' ? 'Platform administrators are managed by a Super Admin only.' : 'Administrators could not be loaded.');
      }
    });
  }, []);

  useEffect(() => {
    const controller = new AbortController();
    load(controller.signal);
    return () => controller.abort();
  }, [load]);

  if (error) {
    return <Alert type="error" showIcon message={error} />;
  }
  if (rows === null) {
    return null;
  }

  const confirm = async (reason: string): Promise<string | null> => {
    if (action === null) {
      return null;
    }
    const result =
      action.kind === 'appoint'
        ? await platformPost('/api/platform/administrators', { email, tier, reason })
        : action.kind === 'status'
          ? await platformPost(`/api/platform/administrators/${encodeURIComponent(action.row.id)}/status`, { status: action.status, reason })
          : await platformPost(
              `/api/platform/administrators/${encodeURIComponent(action.row.id)}/grants${action.kind === 'revoke' ? '/revoke' : ''}`,
              { permission: action.permission, reason },
            );
    if (result.status === 'error') {
      return result.message;
    }
    setNotice(
      action.kind === 'appoint'
        ? `${email} appointed as ${TIER_LABELS[tier] ?? tier}.`
        : action.kind === 'status'
          ? `${action.row.name} is now ${action.status}.`
          : `${permissionLabel(action.permission)} ${action.kind === 'grant' ? 'granted to' : 'revoked from'} ${action.row.name}.`,
    );
    setAction(null);
    load();
    return null;
  };

  const title =
    action?.kind === 'appoint'
      ? 'Appoint platform administrator'
      : action?.kind === 'status'
        ? `${action.status === 'active' ? 'Activate' : 'Deactivate'} ${action.row.name}`
        : action
          ? `${action.kind === 'grant' ? 'Grant' : 'Revoke'} ${permissionLabel(action.permission)} — ${action.row.name}`
          : '';

  return (
    <div className="hr-operations-dashboard" data-testid="platform-administrators">
      {notice ? <Alert type="success" showIcon closable message={notice} onClose={() => setNotice(null)} style={{ marginBottom: 12 }} /> : null}
      <section className="exceptions-table">
        <h3 className="exceptions-title">Platform administrators ({rows.length})</h3>
        <Space wrap style={{ marginBottom: 12 }}>
          <Button type="primary" onClick={() => { setEmail(''); setTier('platform_hr_admin'); setAction({ kind: 'appoint' }); }}>
            Appoint existing user
          </Button>
        </Space>
        <div style={{ overflowX: 'auto' }}>
          <table>
            <thead>
              <tr>
                <th>Administrator</th>
                <th>Tier</th>
                <th>Status</th>
                <th>Delegated permissions</th>
                <th>Appointed</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((row) => (
                <tr key={row.id}>
                  <td><strong>{row.name}</strong><div style={{ fontSize: 12 }}>{row.email}</div></td>
                  <td>{TIER_LABELS[row.tier] ?? row.tier}</td>
                  <td><Tag color={row.status === 'active' ? 'green' : 'default'}>{row.status}</Tag></td>
                  <td>
                    {row.tier === 'super_admin' ? (
                      <span style={{ fontSize: 12 }}>All platform permissions</span>
                    ) : (
                      <Space size={[4, 4]} wrap>
                        {row.delegable.map((key) => {
                          const held = row.grants.includes(key);
                          return (
                            <Tag.CheckableTag
                              key={key}
                              checked={held}
                              aria-label={`${permissionLabel(key)}: ${held ? 'granted; select to revoke' : 'not granted; select to grant'}`}
                              onChange={() => {
                                if (held || row.status === 'active') {
                                  setAction({ kind: held ? 'revoke' : 'grant', row, permission: key });
                                }
                              }}
                            >
                              {permissionLabel(key)}
                            </Tag.CheckableTag>
                          );
                        })}
                      </Space>
                    )}
                  </td>
                  <td>{formatDateTime(row.appointed_at)}</td>
                  <td>
                    {row.status === 'active' ? (
                      <Button size="small" danger onClick={() => setAction({ kind: 'status', row, status: 'inactive' })}>Deactivate</Button>
                    ) : (
                      <Button size="small" onClick={() => setAction({ kind: 'status', row, status: 'active' })}>Activate</Button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <p className="empty-state" style={{ marginTop: 8 }}>
          Highlighted permissions are granted. Super Admin permissions are never delegated; the last active Super Admin cannot be deactivated; nobody changes their own permissions.
        </p>
      </section>

      <PlatformReasonModal
        open={action !== null}
        title={title}
        confirmLabel={action?.kind === 'appoint' ? 'Appoint' : action?.kind === 'status' ? (action.status === 'active' ? 'Activate' : 'Deactivate') : action?.kind === 'revoke' ? 'Revoke' : 'Grant'}
        danger={(action?.kind === 'status' && action.status === 'inactive') || action?.kind === 'revoke'}
        onCancel={() => setAction(null)}
        onConfirm={confirm}
      >
        {action?.kind === 'appoint' ? (
          <>
            <label htmlFor="admin-email" style={{ display: 'block', fontWeight: 600 }}>Existing user email</label>
            <Input id="admin-email" type="email" maxLength={255} value={email} onChange={(event) => setEmail(event.target.value)} />
            <label htmlFor="admin-tier" style={{ display: 'block', marginTop: 12, fontWeight: 600 }}>Tier</label>
            <Select
              id="admin-tier"
              style={{ width: '100%' }}
              value={tier}
              onChange={setTier}
              options={tiers.map((value) => ({ value, label: TIER_LABELS[value] ?? value }))}
            />
            <p style={{ marginTop: 8, fontSize: 12 }}>Appointment grants no company access and no delegated permission; grant permissions separately.</p>
          </>
        ) : action?.kind === 'status' && action.status === 'inactive' ? (
          <p>Deactivation removes all platform access on the next request. Delegated permissions are kept for a later reactivation.</p>
        ) : null}
      </PlatformReasonModal>
    </div>
  );
}
