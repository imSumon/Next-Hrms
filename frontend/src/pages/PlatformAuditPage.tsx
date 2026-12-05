import { useEffect, useState } from 'react';
import { Alert, Button, Input, Pagination, Select, Space, Tag } from 'antd';
import { PlatformShell } from '../components/PlatformShell';
import { fetchPlatformAudit, platformActionLabel, type PlatformAuditPage as AuditPage } from '../lib/platformApi';
import { formatDateTime } from './platformFormat';
import './HROperationsDashboard.css';

/**
 * M3-C: read-only platform audit viewer (platform.audit.read). Filterable and paginated
 * on the server; old/new values arrive allow-list redacted (unknown keys and console host
 * or OS account details are never sent).
 */
export function PlatformAuditPage() {
  return (
    <PlatformShell title="Platform audit">
      <PlatformAuditContent />
    </PlatformShell>
  );
}

type Filters = { action: string; subject: string; company_id: string; from: string; to: string };
const EMPTY: Filters = { action: '', subject: '', company_id: '', from: '', to: '' };

function values(value: Record<string, unknown> | null): string {
  if (value === null) {
    return '—';
  }
  return Object.entries(value)
    .map(([key, item]) => `${key}: ${typeof item === 'object' && item !== null ? JSON.stringify(item) : String(item)}`)
    .join('\n');
}

function PlatformAuditContent() {
  const [draft, setDraft] = useState<Filters>(EMPTY);
  const [filters, setFilters] = useState<Filters>(EMPTY);
  const [page, setPage] = useState(1);
  const [data, setData] = useState<AuditPage | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [expanded, setExpanded] = useState<string | null>(null);

  useEffect(() => {
    const controller = new AbortController();
    const query = new URLSearchParams();
    Object.entries(filters).forEach(([key, value]) => {
      if (value !== '') {
        query.set(key, value);
      }
    });
    query.set('page', String(page));
    void fetchPlatformAudit(query, controller.signal).then((result) => {
      if (controller.signal.aborted) {
        return;
      }
      if (result.status === 'ok') {
        setData(result.data);
        setError(null);
      } else if (result.status === 'unauthenticated') {
        window.location.replace('/login');
      } else {
        setError(result.status === 'forbidden' ? 'The platform audit is not available for your account.' : 'The platform audit could not be loaded (check the filters).');
      }
    });
    return () => controller.abort();
  }, [filters, page]);

  return (
    <div className="hr-operations-dashboard" data-testid="platform-audit">
      <section className="exceptions-table">
        <h3 className="exceptions-title">Filters</h3>
        <form
          onSubmit={(event) => {
            event.preventDefault();
            setPage(1);
            setFilters(draft);
          }}
        >
          <Space wrap align="end">
            <div>
              <label htmlFor="audit-action" style={{ display: 'block', fontSize: 12 }}>Action</label>
              <Select id="audit-action" style={{ width: 240 }} allowClear placeholder="All actions" value={draft.action || undefined}
                onChange={(value) => setDraft({ ...draft, action: value ?? '' })}
                options={(data?.filters.actions ?? []).map((value) => ({ value, label: platformActionLabel(value) }))} />
            </div>
            <div>
              <label htmlFor="audit-subject" style={{ display: 'block', fontSize: 12 }}>Subject</label>
              <Select id="audit-subject" style={{ width: 200 }} allowClear placeholder="All subjects" value={draft.subject || undefined}
                onChange={(value) => setDraft({ ...draft, subject: value ?? '' })}
                options={(data?.filters.subjects ?? []).map((value) => ({ value, label: value.replace(/_/g, ' ') }))} />
            </div>
            <div>
              <label htmlFor="audit-company" style={{ display: 'block', fontSize: 12 }}>Company</label>
              <Select id="audit-company" style={{ width: 220 }} allowClear showSearch optionFilterProp="label" placeholder="All companies" value={draft.company_id || undefined}
                onChange={(value) => setDraft({ ...draft, company_id: value ?? '' })}
                options={(data?.filters.companies ?? []).map((company) => ({ value: company.id, label: company.name }))} />
            </div>
            <div>
              <label htmlFor="audit-from" style={{ display: 'block', fontSize: 12 }}>From</label>
              <Input id="audit-from" type="date" value={draft.from} onChange={(event) => setDraft({ ...draft, from: event.target.value })} />
            </div>
            <div>
              <label htmlFor="audit-to" style={{ display: 'block', fontSize: 12 }}>To</label>
              <Input id="audit-to" type="date" value={draft.to} onChange={(event) => setDraft({ ...draft, to: event.target.value })} />
            </div>
            <Button type="primary" htmlType="submit">Apply</Button>
            <Button onClick={() => { setDraft(EMPTY); setPage(1); setFilters(EMPTY); }}>Clear</Button>
          </Space>
        </form>
      </section>

      {error ? <Alert style={{ marginTop: 16 }} type="error" showIcon message={error} /> : null}

      {data ? (
        <section className="exceptions-table" style={{ marginTop: 16 }}>
          <h3 className="exceptions-title">Events ({data.total.toLocaleString()})</h3>
          {data.events.length === 0 ? (
            <p className="empty-state">No platform audit events match.</p>
          ) : (
            <div style={{ overflowX: 'auto' }}>
              <table>
                <thead>
                  <tr>
                    <th>When</th>
                    <th>Action</th>
                    <th>Subject</th>
                    <th>Company</th>
                    <th>Actor</th>
                    <th>Source</th>
                    <th>Reason</th>
                    <th>Values</th>
                  </tr>
                </thead>
                <tbody>
                  {data.events.map((row) => (
                    <tr key={row.id}>
                      <td>{formatDateTime(row.acted_at)}</td>
                      <td>{platformActionLabel(row.action_kind)}</td>
                      <td>{row.subject_kind.replace(/_/g, ' ')}</td>
                      <td>{row.company ?? '—'}</td>
                      <td>{row.actor}</td>
                      <td><Tag color={row.source === 'web' ? 'blue' : 'default'}>{row.source}</Tag></td>
                      <td style={{ maxWidth: 260 }}>{row.reason ?? '—'}</td>
                      <td>
                        <Button size="small" type="link" aria-expanded={expanded === row.id} onClick={() => setExpanded(expanded === row.id ? null : row.id)}>
                          {expanded === row.id ? 'Hide' : 'Show'}
                        </Button>
                        {expanded === row.id ? (
                          <div style={{ fontSize: 12, whiteSpace: 'pre-wrap', minWidth: 220 }}>
                            <strong>Before</strong>
                            <div>{values(row.previous_value)}</div>
                            <strong>After</strong>
                            <div>{values(row.new_value)}</div>
                          </div>
                        ) : null}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          <Pagination style={{ marginTop: 12 }} current={data.page} pageSize={data.per_page} total={data.total} showSizeChanger={false} onChange={setPage} />
        </section>
      ) : null}
    </div>
  );
}
