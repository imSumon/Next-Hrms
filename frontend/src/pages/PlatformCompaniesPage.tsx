import { useCallback, useEffect, useMemo, useState } from 'react';
import { Alert, Button, Input, Space, Tag } from 'antd';
import { PlusOutlined } from '@ant-design/icons';
import { Link } from 'react-router-dom';
import { PlatformShell, usePlatformMe } from '../components/PlatformShell';
import { PlatformReasonModal } from '../components/PlatformReasonModal';
import { fetchPlatformCompanies, PLATFORM_PERMISSIONS, platformPost, type PlatformCompany } from '../lib/platformApi';
import { formatDateTime } from './platformFormat';
import './HROperationsDashboard.css';

/**
 * M3-B company directory, with the M3-C lifecycle actions shown only to holders of the
 * matching platform permission: onboard (created Pending), activate (Pending/Suspended),
 * suspend (Active, Super Admin only) and company access (Super Admin only).
 * The server re-checks every permission and rule.
 */
export function PlatformCompaniesPage() {
  return (
    <PlatformShell title="Companies">
      <PlatformCompaniesContent />
    </PlatformShell>
  );
}

const STATUS_COLOR: Record<string, string> = { Active: 'green', Pending: 'blue', Suspended: 'orange', withdrawn: 'default' };

type Pending =
  | { kind: 'onboard' }
  | { kind: 'status'; company: PlatformCompany; status: 'Active' | 'Suspended' }
  | null;

function PlatformCompaniesContent() {
  const me = usePlatformMe();
  const permissions = me?.permissions ?? [];
  const canOnboard = permissions.includes(PLATFORM_PERMISSIONS.companiesOnboard);
  const canActivate = permissions.includes(PLATFORM_PERMISSIONS.companiesActivate);
  const canSuspend = permissions.includes(PLATFORM_PERMISSIONS.companiesSuspend);
  const canAccess = permissions.includes(PLATFORM_PERMISSIONS.securityManage);

  const [companies, setCompanies] = useState<PlatformCompany[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [query, setQuery] = useState('');
  const [action, setAction] = useState<Pending>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [name, setName] = useState('');
  const [code, setCode] = useState('');

  const load = useCallback((signal?: AbortSignal) => {
    void fetchPlatformCompanies(signal).then((result) => {
      if (signal?.aborted) {
        return;
      }
      if (result.status === 'ok') {
        setCompanies(result.data.companies);
        setError(null);
      } else if (result.status === 'unauthenticated') {
        window.location.replace('/login');
      } else {
        setError(result.status === 'forbidden' ? 'The company directory is not available for your account.' : 'Companies could not be loaded.');
      }
    });
  }, []);

  useEffect(() => {
    const controller = new AbortController();
    load(controller.signal);
    return () => controller.abort();
  }, [load]);

  const visible = useMemo(() => {
    const term = query.trim().toLowerCase();
    return (companies ?? []).filter(
      (company) => term === '' || company.name.toLowerCase().includes(term) || (company.code ?? '').toLowerCase().includes(term),
    );
  }, [companies, query]);

  if (error) {
    return <Alert type="error" showIcon message={error} />;
  }
  if (companies === null) {
    return null;
  }

  const confirm = async (reason: string): Promise<string | null> => {
    if (action === null) {
      return null;
    }
    const result = action.kind === 'onboard'
      ? await platformPost<{ id: string }>('/api/platform/companies', { company_name: name, company_code: code.trim() === '' ? null : code, reason })
      : await platformPost<{ status: string }>(`/api/platform/companies/${encodeURIComponent(action.company.id)}/status`, { status: action.status, reason });
    if (result.status === 'error') {
      return result.message;
    }
    setNotice(action.kind === 'onboard' ? `Company onboarded as Pending: ${name}` : `${action.company.name} is now ${action.status}.`);
    setAction(null);
    load();
    return null;
  };

  return (
    <div className="hr-operations-dashboard" data-testid="platform-companies">
      {notice ? <Alert type="success" showIcon closable message={notice} onClose={() => setNotice(null)} style={{ marginBottom: 12 }} /> : null}
      <section className="exceptions-table">
        <h3 className="exceptions-title">Company directory ({companies.length})</h3>
        <Space wrap style={{ marginBottom: 12 }}>
          <Input.Search
            allowClear
            placeholder="Search by company name or code"
            aria-label="Search companies"
            value={query}
            onChange={(event) => setQuery(event.target.value)}
            style={{ width: 320 }}
          />
          {canOnboard ? (
            <Button type="primary" icon={<PlusOutlined />} onClick={() => { setName(''); setCode(''); setAction({ kind: 'onboard' }); }}>
              Onboard company
            </Button>
          ) : null}
        </Space>
        {visible.length === 0 ? (
          <p className="empty-state">No companies match.</p>
        ) : (
          <div style={{ overflowX: 'auto' }}>
            <table>
              <thead>
                <tr>
                  <th>Company</th>
                  <th>Code</th>
                  <th>Status</th>
                  <th>Employees</th>
                  <th>Active memberships</th>
                  <th>Registered</th>
                  {canActivate || canSuspend || canAccess ? <th>Actions</th> : null}
                </tr>
              </thead>
              <tbody>
                {visible.map((company) => (
                  <tr key={company.id}>
                    <td><strong>{company.name}</strong></td>
                    <td>{company.code ?? '—'}</td>
                    <td><Tag color={STATUS_COLOR[company.status] ?? 'default'}>{company.status}</Tag></td>
                    <td>{company.employees.toLocaleString()}</td>
                    <td>{company.active_memberships.toLocaleString()}</td>
                    <td>{formatDateTime(company.created_at)}</td>
                    {canActivate || canSuspend || canAccess ? (
                      <td>
                        <Space size="small" wrap>
                          {canActivate && (company.status === 'Pending' || company.status === 'Suspended') ? (
                            <Button size="small" onClick={() => setAction({ kind: 'status', company, status: 'Active' })}>Activate</Button>
                          ) : null}
                          {canSuspend && company.status === 'Active' ? (
                            <Button size="small" danger onClick={() => setAction({ kind: 'status', company, status: 'Suspended' })}>Suspend</Button>
                          ) : null}
                          {canAccess && company.status !== 'withdrawn' ? (
                            <Link to={`/platform/companies/${encodeURIComponent(company.id)}/access`}>Company access</Link>
                          ) : null}
                        </Space>
                      </td>
                    ) : null}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        <p className="empty-state" style={{ marginTop: 8 }}>
          New companies start as Pending and allow no company operation until they are activated. Suspended companies keep all data and can be reactivated.
        </p>
      </section>

      <PlatformReasonModal
        open={action !== null}
        title={action?.kind === 'onboard' ? 'Onboard company' : action ? `${action.status === 'Active' ? 'Activate' : 'Suspend'} ${action.company.name}` : ''}
        confirmLabel={action?.kind === 'onboard' ? 'Onboard as Pending' : action?.status === 'Suspended' ? 'Suspend company' : 'Activate company'}
        danger={action?.kind === 'status' && action.status === 'Suspended'}
        onCancel={() => setAction(null)}
        onConfirm={confirm}
      >
        {action?.kind === 'onboard' ? (
          <>
            <label htmlFor="company-name" style={{ display: 'block', fontWeight: 600 }}>Company name</label>
            <Input id="company-name" maxLength={200} value={name} onChange={(event) => setName(event.target.value)} />
            <label htmlFor="company-code" style={{ display: 'block', marginTop: 12, fontWeight: 600 }}>Company code (optional)</label>
            <Input id="company-code" maxLength={30} value={code} onChange={(event) => setCode(event.target.value)} />
          </>
        ) : action?.kind === 'status' && action.status === 'Suspended' ? (
          <p>Suspension blocks new and existing company sessions immediately. All company data is kept and the company can be reactivated.</p>
        ) : action?.kind === 'status' ? (
          <p>Activation allows company operations for users with an explicit, active membership.</p>
        ) : null}
      </PlatformReasonModal>
    </div>
  );
}
