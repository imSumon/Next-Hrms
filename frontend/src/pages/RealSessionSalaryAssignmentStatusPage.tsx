import { useCallback, useEffect, useRef, useState } from 'react';
import { ReloadOutlined, WarningOutlined } from '@ant-design/icons';
import { Alert, Button, Card, Input, Select, Space, Statistic, Table, Tag, Tooltip, Typography } from 'antd';
import type { TableColumnsType } from 'antd';
import { Link } from 'react-router-dom';
import { DateField } from '../components/DateField';
import { ShiftRosterLayout } from '../components/ShiftRosterLayout';
import { formatDate } from '../lib/dateFormat';
import { fetchMasterPage, type MasterRecord } from '../lib/organizationMasterApi';
import {
  fetchSalaryAssignmentStatus,
  statusPageSizes,
  type AssignmentState,
  type SalaryCoverageStatus,
  type SalaryStatusQuery,
  type SalaryStatusReport,
  type SalaryStatusRow,
} from '../lib/salaryAssignmentApi';

/**
 * PAY-M1c-3B-UI: company-wide Salary Assignment Status (Payroll Management).
 * Read-only coverage of salary configuration for employees with an employment
 * episode covering the reporting date. Search, filters and paging run on the
 * server; the newest request always wins. The report has no salary amounts,
 * lines or reasons; View Salary opens the existing Employee Salary workspace.
 */
export function RealSessionSalaryAssignmentStatusPage() {
  return (
    <ShiftRosterLayout title="Salary Assignment Status">
      <SalaryStatusWorkspace />
    </ShiftRosterLayout>
  );
}

const statusLabels: Record<SalaryCoverageStatus, string> = {
  valid_assignment: 'Valid assignment',
  no_salary_history: 'No salary history',
  history_without_valid_assignment: 'History without valid assignment',
};

const statusColors: Record<SalaryCoverageStatus, string> = {
  valid_assignment: 'green',
  no_salary_history: 'red',
  history_without_valid_assignment: 'orange',
};

const stateLabels: Record<AssignmentState, string> = { current: 'Current', closed: 'Closed', voided: 'Voided' };

const fieldLabels: Record<string, string> = {
  as_of: 'Reporting date', search: 'Search', department_id: 'Department', status: 'Salary status', page: 'Page', per_page: 'Rows per page', request: 'Request',
};

const initialQuery: SalaryStatusQuery = { as_of: null, search: '', department_id: null, status: null, page: 1, per_page: statusPageSizes[0] };

type View =
  | { status: 'loading' }
  | { status: 'ready'; report: SalaryStatusReport }
  | { status: 'invalid'; messages: string[] }
  | { status: 'failed'; message: string; signedOut: boolean };

function SalaryStatusWorkspace() {
  const [query, setQuery] = useState<SalaryStatusQuery>(initialQuery);
  const [searchInput, setSearchInput] = useState('');
  const [view, setView] = useState<View>({ status: 'loading' });
  const [reloadKey, setReloadKey] = useState(0);
  const token = useRef(0);

  // Every change of filters, page or refresh starts a new request; only the newest one may update the screen.
  useEffect(() => {
    token.current += 1;
    const mine = token.current;
    const abort = new AbortController();
    setView({ status: 'loading' });
    void fetchSalaryAssignmentStatus(query, abort.signal).then((result) => {
      if (mine !== token.current || result.status === 'aborted') {
        return;
      }
      if (result.status === 'ok') {
        setView({ status: 'ready', report: result.body });
      } else if (result.status === 'invalid') {
        // D-3B-13: known fields keep their own keys; anything else arrives under "request".
        setView({ status: 'invalid', messages: Object.entries(result.errors).flatMap(([field, messages]) => messages.map((text) => `${fieldLabels[field] ?? 'Request'}: ${text}`)) });
      } else {
        // Protected data is cleared: a failed refresh never shows the previous report as current.
        setView({ status: 'failed', message: result.message, signedOut: result.status === 'unauthenticated' });
      }
    });
    return () => abort.abort();
  }, [query, reloadKey]);

  const change = useCallback((next: Partial<SalaryStatusQuery>) => {
    // A filter change always returns to the first page.
    setQuery((previous) => ({ ...previous, ...next, page: 'page' in next ? (next.page as number) : 1 }));
  }, []);

  function reset() {
    setSearchInput('');
    setQuery(initialQuery);
  }

  const report = view.status === 'ready' ? view.report : null;
  const coverage = report && report.summary.total > 0 ? Math.round((report.summary.valid_assignment / report.summary.total) * 1000) / 10 : null;

  return (
    <Space direction="vertical" size="large" className="w-full">
      <Typography.Paragraph className="mb-0 max-w-4xl text-stone-600">
        Payroll Management · Which employees have a salary assignment valid on the reporting date. Employees are included when an employment
        episode covers the date. A valid assignment must belong to that covering episode. This shows salary configuration coverage only; it does
        not establish payroll eligibility or payable salary.
      </Typography.Paragraph>

      <Card size="small">
        <div className="flex flex-wrap items-end gap-3">
          <label className="flex flex-col gap-1 text-sm">
            <span className="font-medium">Reporting date</span>
            <DateField value={query.as_of} onChange={(value) => change({ as_of: value })} allowClear placeholder="Company today" aria-label="Reporting date" />
          </label>
          <label className="flex flex-col gap-1 text-sm">
            <span className="font-medium">Employee</span>
            <Input.Search
              allowClear
              className="w-64"
              maxLength={100}
              placeholder="Code or name"
              aria-label="Search employees"
              value={searchInput}
              onChange={(event) => {
                setSearchInput(event.target.value);
                if (event.target.value === '' && query.search !== '') {
                  change({ search: '' });
                }
              }}
              onSearch={(value) => change({ search: value.trim() })}
            />
          </label>
          <label className="flex flex-col gap-1 text-sm">
            <span className="font-medium">Current department</span>
            <DepartmentFilter value={query.department_id} onChange={(value) => change({ department_id: value })} />
          </label>
          <label className="flex flex-col gap-1 text-sm">
            <span className="font-medium">Salary status</span>
            <Select
              className="w-60"
              allowClear
              placeholder="All statuses"
              aria-label="Salary status"
              value={query.status ?? undefined}
              onChange={(value?: SalaryCoverageStatus) => change({ status: value ?? null })}
              options={Object.entries(statusLabels).map(([value, label]) => ({ value, label }))}
            />
          </label>
          <Space className="ml-auto">
            <Button onClick={reset}>Reset filters</Button>
            <Button icon={<ReloadOutlined />} onClick={() => setReloadKey((key) => key + 1)}>Refresh</Button>
          </Space>
        </div>
      </Card>

      {view.status === 'invalid' ? (
        <Alert type="error" showIcon message="Check the filters." description={<ul className="list-disc pl-5">{view.messages.map((message) => <li key={message}>{message}</li>)}</ul>} />
      ) : null}
      {view.status === 'failed' ? (
        <Alert type="error" showIcon message={view.message} action={view.signedOut ? <Button href="/login">Sign in</Button> : <Button onClick={() => setReloadKey((key) => key + 1)}>Try again</Button>} />
      ) : null}

      {report ? (
        <>
          <Typography.Text>
            Reporting date <strong>{formatDate(report.as_of)}</strong> {report.as_of_basis === 'company_local_default' ? <Tag>Company today</Tag> : <Tag color="blue">Selected date</Tag>}
            {coverage === null ? null : <span> · Configuration coverage <strong>{coverage}%</strong></span>}
          </Typography.Text>
          <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
            <SummaryCard title="Employees in scope" value={report.summary.total} active={query.status === null} onClick={() => change({ status: null })} />
            {(['valid_assignment', 'no_salary_history', 'history_without_valid_assignment'] as const).map((status) => (
              <SummaryCard key={status} title={statusLabels[status]} value={report.summary[status]} active={query.status === status} onClick={() => change({ status })} />
            ))}
          </div>
          <Typography.Text type="secondary">
            The cards count employees matching the date, search and department; they ignore the salary-status filter. The table follows all filters.
          </Typography.Text>
        </>
      ) : null}

      <Card size="small">
        <StatusTable
          rows={report?.data ?? []}
          loading={view.status === 'loading'}
          report={report}
          query={query}
          onPage={(page, perPage) => setQuery((previous) => ({ ...previous, page: perPage === previous.per_page ? page : 1, per_page: perPage }))}
        />
        <Typography.Paragraph type="secondary" className="mb-0 mt-3">
          Current department is the employee&apos;s department today, not on the reporting date. &quot;Latest&quot; is the highest recorded salary version
          (voided versions included); &quot;Valid on date&quot; is the version in effect on the reporting date for the covering employment episode.
        </Typography.Paragraph>
      </Card>
    </Space>
  );
}

function SummaryCard({ title, value, active, onClick }: { title: string; value: number; active: boolean; onClick: () => void }) {
  return (
    <Card
      size="small"
      hoverable
      role="button"
      tabIndex={0}
      aria-pressed={active}
      onClick={onClick}
      onKeyDown={(event) => {
        if (event.key === 'Enter' || event.key === ' ') {
          event.preventDefault();
          onClick();
        }
      }}
      style={active ? { borderColor: '#2474c6', boxShadow: '0 0 0 1px #2474c6' } : undefined}
    >
      <Statistic title={title} value={value} />
    </Card>
  );
}

/** Options come from the existing company-scoped department list (/api/departments), searched on the server. */
function DepartmentFilter({ value, onChange }: { value: string | null; onChange: (value: string | null) => void }) {
  const [options, setOptions] = useState<MasterRecord[]>([]);
  const [state, setState] = useState<'loading' | 'ready' | 'unavailable'>('loading');
  const token = useRef(0);

  const search = useCallback(async (text: string) => {
    token.current += 1;
    const mine = token.current;
    const result = await fetchMasterPage('department', text.trim(), 1);
    if (mine !== token.current || result.status === 'aborted') {
      return;
    }
    if (result.status === 'ok') {
      setOptions(result.page.data);
      setState('ready');
    } else {
      setOptions([]);
      setState('unavailable');
    }
  }, []);

  useEffect(() => {
    void search('');
  }, [search]);

  if (state === 'unavailable') {
    return <Select className="w-60" disabled placeholder="Departments unavailable" aria-label="Current department" />;
  }

  return (
    <Select
      className="w-60"
      showSearch
      allowClear
      filterOption={false}
      loading={state === 'loading'}
      placeholder="All departments"
      aria-label="Current department"
      value={value ?? undefined}
      onSearch={(text) => void search(text)}
      onChange={(next?: string) => onChange(next ?? null)}
      options={options.map((record) => ({ value: record.id, label: `${record.name}${record.code ? ` (${record.code})` : ''}${record.status === 'Active' ? '' : ' — withdrawn'}` }))}
    />
  );
}

function StatusTable({ rows, loading, report, query, onPage }: {
  rows: SalaryStatusRow[];
  loading: boolean;
  report: SalaryStatusReport | null;
  query: SalaryStatusQuery;
  onPage: (page: number, perPage: number) => void;
}) {
  const columns: TableColumnsType<SalaryStatusRow> = [
    {
      title: 'Employee',
      key: 'employee',
      render: (_, row) => (
        <Space direction="vertical" size={0}>
          <Typography.Text strong>{row.employee_code}</Typography.Text>
          <span>{row.employee_name}</span>
        </Space>
      ),
    },
    { title: 'Current department', dataIndex: 'current_department_name', render: (value: string | null) => value ?? <span className="text-stone-500">—</span> },
    {
      title: 'Employment',
      key: 'employment',
      render: (_, row) => (
        <Space direction="vertical" size={0}>
          <span>{formatDate(row.joining_date)} – {row.last_working_date ? formatDate(row.last_working_date) : 'open'}</span>
          <span>
            <Tag>{row.episode_status}</Tag>
            {row.employment_episode_conflict ? (
              <Tooltip title="More than one employment episode covers this date. The one with the latest joining date is shown. Check the employment records.">
                <Tag color="warning" icon={<WarningOutlined />}>Episode conflict</Tag>
              </Tooltip>
            ) : null}
          </span>
        </Space>
      ),
    },
    { title: 'Salary status', dataIndex: 'salary_status', render: (value: SalaryCoverageStatus) => <Tag color={statusColors[value]}>{statusLabels[value]}</Tag> },
    {
      title: 'Latest recorded',
      key: 'latest',
      render: (_, row) => (row.latest_version === null || row.latest_state === null ? '—' : <span>v{row.latest_version} <Tag>{stateLabels[row.latest_state]}</Tag></span>),
    },
    {
      title: 'Valid on date',
      key: 'valid',
      render: (_, row) => (row.valid_version === null ? '—' : <span>v{row.valid_version} from {formatDate(row.valid_effective_from)}</span>),
    },
    {
      title: '',
      key: 'action',
      render: (_, row) => <Link className="font-semibold text-indigo-700" to={`/session/payroll/employee-salary?employee_id=${encodeURIComponent(row.employee_id)}`}>View Salary</Link>,
    },
  ];

  const total = report?.total ?? 0;
  const empty = report && report.total > 0 && report.data.length === 0
    ? 'This page has no rows. Go back to the first page.'
    : report && report.summary.total === 0 ? 'No employee has an employment episode covering this date.' : 'No employees match the filters.';

  return (
    <Table<SalaryStatusRow>
      rowKey="employee_id"
      size="middle"
      scroll={{ x: true }}
      loading={loading}
      columns={columns}
      dataSource={rows}
      locale={{ emptyText: loading ? 'Loading…' : report ? empty : 'No data.' }}
      pagination={{
        current: query.page,
        pageSize: query.per_page,
        total: Math.max(total, (query.page - 1) * query.per_page + rows.length),
        showSizeChanger: true,
        pageSizeOptions: statusPageSizes.map(String),
        showTotal: () => `${total} employees`,
        onChange: onPage,
      }}
    />
  );
}
