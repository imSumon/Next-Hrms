import { useEffect, useState } from 'react';
import { Alert, Tag } from 'antd';
import { BankOutlined, CheckCircleOutlined, PauseCircleOutlined, SafetyCertificateOutlined, TeamOutlined, UserSwitchOutlined } from '@ant-design/icons';
import { Link } from 'react-router-dom';
import { PlatformShell, usePlatformMe } from '../components/PlatformShell';
import { fetchPlatformDashboard, platformActionLabel, PLATFORM_COMPANIES_VIEW, type PlatformDashboard } from '../lib/platformApi';
import { formatDateTime } from './platformFormat';
import './HROperationsDashboard.css';

/** M3-B: platform dashboard; every figure comes from GET /api/platform/dashboard. */
export function PlatformDashboardPage() {
  return (
    <PlatformShell title="Platform dashboard">
      <PlatformDashboardContent />
    </PlatformShell>
  );
}

function PlatformDashboardContent() {
  const me = usePlatformMe();
  const [data, setData] = useState<PlatformDashboard | null>(null);
  const [error, setError] = useState(false);

  useEffect(() => {
    const controller = new AbortController();
    void fetchPlatformDashboard(controller.signal).then((result) => {
      if (controller.signal.aborted) {
        return;
      }
      if (result.status === 'ok') {
        setData(result.data);
        setError(false);
      } else if (result.status === 'unauthenticated') {
        window.location.replace('/login');
      } else {
        setError(true);
      }
    });
    return () => controller.abort();
  }, []);

  if (error) {
    return <Alert type="error" showIcon message="Platform figures could not be loaded." />;
  }
  if (data === null) {
    return null;
  }

  const companies = data.companies;
  const metrics = companies
    ? [
        { label: 'Companies', value: companies.total, note: 'All registered companies', icon: <BankOutlined />, color: '#1d4ed8' },
        { label: 'Active companies', value: companies.active, note: 'Status Active', icon: <CheckCircleOutlined />, color: '#047857' },
        { label: 'Suspended companies', value: companies.suspended, note: `Pending: ${companies.pending ?? 0} · Withdrawn: ${companies.withdrawn}`, icon: <PauseCircleOutlined />, color: '#b45309' },
        { label: 'Employees', value: companies.employees, note: 'Across all companies (count only)', icon: <TeamOutlined />, color: '#0f766e' },
        { label: 'Active memberships', value: companies.active_memberships, note: 'Company user access', icon: <UserSwitchOutlined />, color: '#4338ca' },
      ]
    : [];

  return (
    <div className="hr-operations-dashboard" data-testid="platform-dashboard">
      {metrics.length > 0 ? (
        <div className="kpi-grid">
          {metrics.map((metric) => (
            <div className="kpi-card" key={metric.label}>
              <div style={{ color: metric.color, fontSize: 22, marginBottom: 8 }}>{metric.icon}</div>
              <div className="kpi-label">{metric.label}</div>
              <div className="kpi-value" style={{ color: metric.color }}>{metric.value.toLocaleString()}</div>
              <div style={{ fontSize: 12, color: '#64748b' }}>{metric.note}</div>
            </div>
          ))}
        </div>
      ) : null}

      {me?.permissions.includes(PLATFORM_COMPANIES_VIEW) ? (
        <p style={{ marginTop: 12 }}>
          <Link to="/platform/companies">Open the company directory</Link>
        </p>
      ) : null}

      {data.administrators ? (
        <section className="exceptions-table" style={{ marginTop: 16 }}>
          <h3 className="exceptions-title">Platform administrators</h3>
          <div style={{ overflowX: 'auto' }}>
            <table>
              <thead>
                <tr>
                  <th>Tier</th>
                  <th>Active</th>
                </tr>
              </thead>
              <tbody>
                {data.administrators.map((row) => (
                  <tr key={row.tier}>
                    <td><SafetyCertificateOutlined /> {row.label}</td>
                    <td>{row.active}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </section>
      ) : null}

      {data.recent_audit ? (
        <section className="exceptions-table" style={{ marginTop: 16 }}>
          <h3 className="exceptions-title">Recent platform audit</h3>
          {data.recent_audit.length === 0 ? (
            <p className="empty-state">No platform audit events.</p>
          ) : (
            <div style={{ overflowX: 'auto' }}>
              <table>
                <thead>
                  <tr>
                    <th>When</th>
                    <th>Action</th>
                    <th>Subject</th>
                    <th>Source</th>
                  </tr>
                </thead>
                <tbody>
                  {data.recent_audit.map((row) => (
                    <tr key={row.id}>
                      <td>{formatDateTime(row.acted_at)}</td>
                      <td>{platformActionLabel(row.action_kind)}</td>
                      <td>{row.subject_kind.replace(/_/g, ' ')}</td>
                      <td><Tag color={row.source === 'web' ? 'blue' : 'default'}>{row.source}</Tag></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </section>
      ) : null}

      <p className="empty-state" style={{ marginTop: 16 }}>Figures generated {formatDateTime(data.generated_at)}.</p>
    </div>
  );
}
