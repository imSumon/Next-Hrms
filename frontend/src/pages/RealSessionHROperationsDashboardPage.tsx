import { useEffect, useState } from 'react';
import { Alert, Button, Spin, Tag } from 'antd';
import {
  TeamOutlined,
  CheckCircleOutlined,
  CloseCircleOutlined,
  CalendarOutlined,
} from '@ant-design/icons';
import { Link } from 'react-router-dom';
import { AppShell } from '../components/AppShell';
import { fetchEmployeeDirectory } from '../lib/employeeDirectoryApi';
import {
  fetchAttendanceDashboard,
  fetchAttendanceDays,
  type AttendanceDashboard,
  type AttendanceDaySummary,
} from '../lib/attendanceWorkflowApi';
import './HROperationsDashboard.css';

type TrendPoint = {
  date: string;
  present: number | null;
  absent: number | null;
};

type DashboardData = {
  dashboard: AttendanceDashboard;
  total: number | null;
  exceptions: AttendanceDaySummary[] | null;
};

export function RealSessionHROperationsDashboardPage() {
  return (
    <AppShell title="HR Operations Dashboard">
      <DashboardWorkspace />
    </AppShell>
  );
}

function previousDate(date: string, days: number) {
  const value = new Date(date + 'T12:00:00Z');
  value.setUTCDate(value.getUTCDate() - days);
  return value.toISOString().slice(0, 10);
}

function DashboardWorkspace() {
  const [date, setDate] = useState<string | null>(null);
  const [draft, setDraft] = useState('');
  const [refresh, setRefresh] = useState(0);
  const [data, setData] = useState<DashboardData | null>(null);
  const [trend, setTrend] = useState<TrendPoint[]>([]);
  const [loading, setLoading] = useState(true);
  const [trendLoading, setTrendLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    const controller = new AbortController();
    const signal = controller.signal;

    setData(null);
    setTrend([]);
    setError(null);
    setLoading(true);
    setTrendLoading(true);

    async function load() {
      try {
        const result = await fetchAttendanceDashboard(date, signal);

        if (signal.aborted) return;

        if (result.status !== 'ok') {
          setError(
            result.status === 'unauthenticated'
              ? 'Your session has expired. Please sign in again.'
              : result.status === 'forbidden'
              ? 'Attendance dashboard access is not authorized.'
              : 'Attendance dashboard data could not be loaded.'
          );
          return;
        }

        const dashboard = result.body;
        const workDate = dashboard.work_date;

        if (date && workDate !== date && dashboard.policy_configured) {
          setError(`Requested work date ${date}, but the server returned ${workDate ?? 'no date'}.`);
          return;
        }

        if (workDate) setDraft(workDate);

        const [directory, days] = await Promise.all([
          fetchEmployeeDirectory('', 1, signal),
          fetchAttendanceDays(signal),
        ]);

        if (signal.aborted) return;

        const total =
          directory.status === 'ok' &&
          directory.page.company_name === dashboard.company_name
            ? directory.page.total
            : null;

        const exceptions =
          days.status === 'ok' &&
          days.body.company_name === dashboard.company_name &&
          workDate
            ? days.body.data
                .filter(row =>
                  row.work_date <= workDate &&
                  (
                    row.incomplete ||
                    (row.late_seconds ?? 0) > 0 ||
                    (row.early_seconds ?? 0) > 0
                  )
                )
                .sort((a, b) =>
                  b.work_date.localeCompare(a.work_date)
                )
                .slice(0, 5)
            : null;

        setData({ dashboard, total, exceptions });
        setLoading(false);

        if (!workDate || !dashboard.policy_configured) return;

        const points: TrendPoint[] = [];

        for (let offset = 6; offset >= 0; offset--) {
          if (signal.aborted) return;

          const target = previousDate(workDate, offset);

          const response = offset === 0
            ? result
            : await fetchAttendanceDashboard(target, signal);

          if (signal.aborted) return;

          const valid =
            response.status === 'ok' &&
            response.body.company_name === dashboard.company_name &&
            response.body.work_date === target &&
            response.body.policy_configured;

          const day = valid && response.status === 'ok'
            ? response.body.day
            : undefined;

          points.push({
            date: target,
            present: day && day.results_calculated > 0
              ? day.present : null,
            absent: day && day.results_calculated > 0
              ? day.calculated_absent : null,
          });
        }

        if (!signal.aborted) setTrend(points);

      } catch {
        if (!signal.aborted) {
          setError('Dashboard data could not be loaded.');
        }
      } finally {
        if (!signal.aborted) {
          setLoading(false);
          setTrendLoading(false);
        }
      }
    }

    void load();

    return () => controller.abort();
  }, [date, refresh]);

  const dashboard = data?.dashboard;
  const day = dashboard?.day;
  const queue = dashboard?.queue;
  const period = dashboard?.period;
  const calculated = (day?.results_calculated ?? 0) > 0;

  const metrics = [
    {
      label: 'Total Employees',
      value: data?.total,
      note: 'Directory records',
      icon: <TeamOutlined />,
      color: '#2866a0',
    },
    {
      label: 'Present',
      value: calculated ? day?.present : null,
      note: 'Calculated attendance',
      icon: <CheckCircleOutlined />,
      color: '#21866b',
    },
    {
      label: 'Absent',
      value: calculated ? day?.calculated_absent : null,
      note: 'Calculated absence only',
      icon: <CloseCircleOutlined />,
      color: '#c65b5b',
    },
    {
      label: 'On Leave',
      value: calculated ? day?.leave : null,
      note: 'Approved full-day leave',
      icon: <CalendarOutlined />,
      color: '#b78a32',
    },
  ];

  const actions = [
    ['Pending missing punches', queue?.pending_missing_punch_requests],
    ['Pending corrections', queue?.pending_corrections],
    ['Awaiting processing', queue?.awaiting_processing],
    ['Expected without result', queue?.expected_without_result],
    ['Finalization blockers', period?.finalization_blockers.length],
  ] as const;

  return (
    <div className="hr-operations-dashboard">

      <div className="date-selector">
        <div>
          <strong>{dashboard?.company_name ?? 'HR Operations'}</strong>
          <div style={{ fontSize: 12, color: '#64748b' }}>
            Attendance and workforce overview
          </div>
        </div>

        <form
          style={{ display: 'flex', gap: 8, alignItems: 'center' }}
          onSubmit={event => {
            event.preventDefault();
            if (!draft) return;
            setDate(draft);
            setRefresh(value => value + 1);
          }}
        >
          <label htmlFor="hr-work-date">Work date</label>
          <input
            id="hr-work-date"
            className="date-input"
            type="date"
            value={draft}
            onChange={event => setDraft(event.target.value)}
          />
          <Button type="primary" htmlType="submit" loading={loading}>
            Show date
          </Button>
        </form>
      </div>

      {error && <Alert type="error" showIcon message={error} />}

      {loading && (
        <div style={{ padding: 24, textAlign: 'center' }}>
          <Spin /> Loading dashboard
        </div>
      )}

      {!loading && dashboard && !dashboard.policy_configured && (
        <Alert
          type="warning"
          showIcon
          message="Attendance policy is not configured."
        />
      )}

      {!loading && day && !calculated && (
        <Alert
          type="info"
          showIcon
          message="Attendance has not been calculated for this date."
          description={`${day.expected_without_result} expected employee-days have no result. They are not counted as absent.`}
        />
      )}

      <div className="kpi-grid">
        {metrics.map(metric => (
          <div className="kpi-card" key={metric.label}>
            <div style={{
              color: metric.color,
              fontSize: 22,
              marginBottom: 8,
            }}>
              {metric.icon}
            </div>
            <div className="kpi-label">{metric.label}</div>
            <div className="kpi-value" style={{ color: metric.color }}>
              {metric.value?.toLocaleString() ?? '\u2014'}
            </div>
            <div style={{ fontSize: 12, color: '#64748b' }}>
              {metric.note}
            </div>
          </div>
        ))}
      </div>

      <div style={{
        display: 'grid',
        gridTemplateColumns: 'repeat(auto-fit, minmax(min(100%, 340px), 1fr))',
        gap: 16,
        marginTop: 16,
      }}>

        <section className="trend-chart">
          <h3>Attendance Trend</h3>
          <p style={{ fontSize: 12, color: '#64748b' }}>
            Seven days ending on the selected work date
          </p>

          {trendLoading ? <Spin /> : <AttendanceTrend points={trend} />}

          <div style={{ display: 'flex', gap: 16, fontSize: 12 }}>
            <span style={{ color: '#2866a0' }}>Present</span>
            <span style={{ color: '#b78a32' }}>Absent</span>
          </div>
        </section>

        <section className="action-center">
          <h3 className="action-title">Action Center</h3>

          {queue && (
            <p style={{ fontSize: 12 }}>
              {queue.from} to {queue.to}
            </p>
          )}

          {actions.map(([label, value]) => (
            <div key={label} style={{
              display: 'flex',
              justifyContent: 'space-between',
              padding: '10px 0',
              borderBottom: '1px solid rgba(255,255,255,.18)',
            }}>
              <span>{label}</span>
              <strong>{value ?? '\u2014'}</strong>
            </div>
          ))}

          {dashboard && (
            <Link
              to="/session/attendance/dashboard"
              style={{ color: '#dbeafe', display: 'inline-block', marginTop: 12 }}
            >
              Open Attendance Dashboard
            </Link>
          )}
        </section>
      </div>

      <section className="exceptions-table" style={{ marginTop: 16 }}>
        <h3 className="exceptions-title">Recent Attendance Exceptions</h3>

        {data?.exceptions == null ? (
          <p className="empty-state">Exception data unavailable.</p>
        ) : data.exceptions.length === 0 ? (
          <p className="empty-state">
            No exceptions found in the returned day results.
          </p>
        ) : (
          <div style={{ overflowX: 'auto' }}>
            <table>
              <thead>
                <tr>
                  <th>Employee</th>
                  <th>Work date</th>
                  <th>Status</th>
                  <th>Late (min)</th>
                  <th>Early (min)</th>
                </tr>
              </thead>
              <tbody>
                {data.exceptions.map(row => (
                  <tr key={`${row.employee_id}-${row.work_date}`}>
                    <td>
                      <strong>{row.display_name ?? 'Unknown employee'}</strong>
                      <div style={{ fontSize: 12 }}>
                        {row.employee_code ?? ''}
                      </div>
                    </td>
                    <td>{row.work_date}</td>
                    <td>
                      <Tag color={row.incomplete ? 'orange' : 'blue'}>
                        {row.incomplete
                          ? 'Incomplete'
                          : row.status_code ?? 'Calculated'}
                      </Tag>
                    </td>
                    <td>{row.late_seconds == null
                      ? '\u2014'
                      : (row.late_seconds / 60).toFixed(1)}</td>
                    <td>{row.early_seconds == null
                      ? '\u2014'
                      : (row.early_seconds / 60).toFixed(1)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>

      <section className="closing-panel" style={{ marginTop: 16 }}>
        <h3 className="closing-title">Monthly Attendance Closing</h3>

        {period ? (
          <>
            <p>{period.period_start} to {period.period_end}</p>
            <Tag color={period.period_state === 'finalized' ? 'green' : 'blue'}>
              {period.period_state.toUpperCase()}
            </Tag>

            <p style={{ marginTop: 12 }}>
              Finalization blockers: {period.finalization_blockers.length}
            </p>

            {period.finalization_blockers.map((blocker, index) => (
              <div key={`${index}-${blocker}`}>{blocker}</div>
            ))}
          </>
        ) : (
          <p className="empty-state">
            {dashboard
              ? 'No attendance period covers the selected date.'
              : 'Closing data unavailable.'}
          </p>
        )}
      </section>
    </div>
  );
}

function AttendanceTrend({ points }: { points: TrendPoint[] }) {
  if (!points.some(point => point.present !== null)) {
    return (
      <p className="empty-state">
        No calculated attendance available for this range.
      </p>
    );
  }

  const max = Math.max(
    1,
    ...points.flatMap(point => [
      point.present ?? 0,
      point.absent ?? 0,
    ])
  );

  return (
    <svg
      viewBox="0 0 420 190"
      width="100%"
      role="img"
      aria-label="Seven-day calculated attendance trend"
    >
      {[30, 65, 100, 135].map(y => (
        <line
          key={y}
          x1="12"
          x2="408"
          y1={y}
          y2={y}
          stroke="#d5e2ef"
          strokeDasharray="4 4"
        />
      ))}

      {points.map((point, index) => {
        const x = 15 + index * 57;
        const presentHeight = (point.present ?? 0) / max * 110;
        const absentHeight = (point.absent ?? 0) / max * 110;

        return (
          <g key={point.date}>
            {point.present !== null && (
              <rect
                x={x}
                y={135 - presentHeight}
                width="18"
                height={presentHeight}
                rx="3"
                fill="#2866a0"
              >
                <title>{`${point.date}: Present ${point.present}`}</title>
              </rect>
            )}

            {point.absent !== null && (
              <rect
                x={x + 21}
                y={135 - absentHeight}
                width="18"
                height={absentHeight}
                rx="3"
                fill="#d6a34d"
              >
                <title>{`${point.date}: Absent ${point.absent}`}</title>
              </rect>
            )}

            {point.present === null && (
              <text x={x + 19} y="115" textAnchor="middle"
                fontSize="12" fill="#94a3b8">
                N/A
              </text>
            )}

            <text
              x={x + 19}
              y="156"
              textAnchor="middle"
              fontSize="10"
              fill="#64748b"
            >
              {point.date.slice(5)}
            </text>
          </g>
        );
      })}
    </svg>
  );
}