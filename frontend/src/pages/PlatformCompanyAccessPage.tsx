import { useCallback, useEffect, useState } from 'react';
import { Alert, Button, Checkbox, Input, Space, Tag } from 'antd';
import { Link, useParams } from 'react-router-dom';
import { PlatformShell } from '../components/PlatformShell';
import { PlatformReasonModal } from '../components/PlatformReasonModal';
import { fetchCompanyMemberships, platformPost, type PlatformMembership } from '../lib/platformApi';
import { formatDateTime } from './platformFormat';
import './HROperationsDashboard.css';

/**
 * M3-C (D2): company-specific access authorization, Super Admin only
 * (platform.security.manage). Existing users only (D3); the two membership flags are
 * chosen explicitly; no attendance, leave, payroll or approval permission is granted.
 */
export function PlatformCompanyAccessPage() {
  return (
    <PlatformShell title="Company access">
      <PlatformCompanyAccessContent />
    </PlatformShell>
  );
}

type Company = { id: string; name: string; code: string | null; status: string };
type Action = { kind: 'authorize' } | { kind: 'revoke'; membership: PlatformMembership } | null;

function PlatformCompanyAccessContent() {
  const { companyId = '' } = useParams();
  const [company, setCompany] = useState<Company | null>(null);
  const [rows, setRows] = useState<PlatformMembership[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [action, setAction] = useState<Action>(null);
  const [email, setEmail] = useState('');
  const [manageEmployees, setManageEmployees] = useState(false);
  const [manageMasters, setManageMasters] = useState(false);

  const load = useCallback((signal?: AbortSignal) => {
    void fetchCompanyMemberships(companyId, signal).then((result) => {
      if (signal?.aborted) {
        return;
      }
      if (result.status === 'ok') {
        setCompany(result.data.company);
        setRows(result.data.memberships);
        setError(null);
      } else if (result.status === 'unauthenticated') {
        window.location.replace('/login');
      } else {
        setError(result.status === 'forbidden' ? 'Company access is managed by a Super Admin only.' : 'Company access could not be loaded.');
      }
    });
  }, [companyId]);

  useEffect(() => {
    const controller = new AbortController();
    load(controller.signal);
    return () => controller.abort();
  }, [load]);

  if (error) {
    return <Alert type="error" showIcon message={error} />;
  }
  if (company === null || rows === null) {
    return null;
  }

  const confirm = async (reason: string): Promise<string | null> => {
    if (action === null) {
      return null;
    }
    const result = action.kind === 'authorize'
      ? await platformPost(`/api/platform/companies/${encodeURIComponent(company.id)}/memberships`, {
          email,
          can_manage_employees: manageEmployees,
          can_manage_organization_masters: manageMasters,
          reason,
        })
      : await platformPost(`/api/platform/memberships/${encodeURIComponent(action.membership.id)}/revoke`, { reason });
    if (result.status === 'error') {
      return result.message;
    }
    setNotice(action.kind === 'authorize' ? `Company access authorized for ${email}.` : `Company access revoked for ${action.membership.email}.`);
    setAction(null);
    load();
    return null;
  };

  return (
    <div className="hr-operations-dashboard" data-testid="platform-company-access">
      <p style={{ marginBottom: 12 }}>
        <Link to="/platform/companies">← Companies</Link>
      </p>
      {notice ? <Alert type="success" showIcon closable message={notice} onClose={() => setNotice(null)} style={{ marginBottom: 12 }} /> : null}
      <section className="exceptions-table">
        <h3 className="exceptions-title">
          {company.name} {company.code ? `(${company.code})` : ''} <Tag>{company.status}</Tag>
        </h3>
        <Space wrap style={{ marginBottom: 12 }}>
          <Button type="primary" onClick={() => { setEmail(''); setManageEmployees(false); setManageMasters(false); setAction({ kind: 'authorize' }); }}>
            Authorize existing user
          </Button>
        </Space>
        {rows.length === 0 ? (
          <p className="empty-state">No memberships in this company.</p>
        ) : (
          <div style={{ overflowX: 'auto' }}>
            <table>
              <thead>
                <tr>
                  <th>User</th>
                  <th>Status</th>
                  <th>Employee management</th>
                  <th>Organization masters</th>
                  <th>Changed</th>
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((row) => (
                  <tr key={row.id}>
                    <td><strong>{row.name}</strong><div style={{ fontSize: 12 }}>{row.email}</div></td>
                    <td><Tag color={row.status === 'active' ? 'green' : 'default'}>{row.status}</Tag></td>
                    <td>{row.can_manage_employees ? 'Yes' : 'No'}</td>
                    <td>{row.can_manage_organization_masters ? 'Yes' : 'No'}</td>
                    <td>{formatDateTime(row.updated_at)}</td>
                    <td>
                      {row.status === 'active' ? (
                        <Button size="small" danger onClick={() => setAction({ kind: 'revoke', membership: row })}>Revoke</Button>
                      ) : null}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        <p className="empty-state" style={{ marginTop: 8 }}>
          A membership grants company access with only the two flags shown. Attendance, leave, payroll and approval permissions are granted separately. You cannot change your own access.
        </p>
      </section>

      <PlatformReasonModal
        open={action !== null}
        title={action?.kind === 'revoke' ? `Revoke access for ${action.membership.email}` : `Authorize access to ${company.name}`}
        confirmLabel={action?.kind === 'revoke' ? 'Revoke access' : 'Authorize access'}
        danger={action?.kind === 'revoke'}
        onCancel={() => setAction(null)}
        onConfirm={confirm}
      >
        {action?.kind === 'authorize' ? (
          <>
            <label htmlFor="access-email" style={{ display: 'block', fontWeight: 600 }}>Existing user email</label>
            <Input id="access-email" type="email" maxLength={255} value={email} onChange={(event) => setEmail(event.target.value)} />
            <div style={{ marginTop: 12 }}>
              <Checkbox checked={manageEmployees} onChange={(event) => setManageEmployees(event.target.checked)}>Employee management</Checkbox>
            </div>
            <div style={{ marginTop: 4 }}>
              <Checkbox checked={manageMasters} onChange={(event) => setManageMasters(event.target.checked)}>Organization masters</Checkbox>
            </div>
          </>
        ) : action?.kind === 'revoke' ? (
          <p>The user loses access to this company on their next request. Company data and other grants are not changed.</p>
        ) : null}
      </PlatformReasonModal>
    </div>
  );
}
