import { useEffect, useState } from 'react';
import { Alert, Card, DatePicker, Space, Table, Tag } from 'antd';
import dayjs from 'dayjs';
import { CompactInfo } from '../components/CompactInfo';
import { ShiftRosterLayout } from '../components/ShiftRosterLayout';
import { fetchMyRoster, resultMessage, type MyRoster, type RosterResult } from '../lib/rosterApi';

export function RealSessionMyRosterPage() {
  return (
    <ShiftRosterLayout title="My Roster">
      <MyRosterWorkspace />
    </ShiftRosterLayout>
  );
}

function MyRosterWorkspace() {
  const [month, setMonth] = useState(dayjs().format('YYYY-MM'));
  const [roster, setRoster] = useState<RosterResult<MyRoster> | null>(null);

  useEffect(() => {
    const controller = new AbortController();
    setRoster(null);
    fetchMyRoster(month, controller.signal).then((result) => {
      if (result.status !== 'aborted') {
        setRoster(result);
      }
    });
    return () => controller.abort();
  }, [month]);

  return (
    <Space direction="vertical" size="large" className="w-full">
      <Card>
        <Space align="end" size="large" wrap>
          <div>
            <p className="mb-1 text-xs font-semibold text-stone-500">Month</p>
            <DatePicker picker="month" allowClear={false} value={dayjs(`${month}-01`)} onChange={(value) => { if (value) { setMonth(value.format('YYYY-MM')); } }} />
          </div>
          {roster?.status === 'ok' ? <span className="text-sm text-stone-600">{roster.body.employee_code} {roster.body.display_name} · {roster.body.company_name}</span> : null}
        </Space>
      </Card>
      {roster === null ? <p className="text-stone-600">Loading your roster.</p> : null}
      {roster !== null && roster.status !== 'ok' ? <Alert type="warning" showIcon message={resultMessage(roster)} /> : null}
      {roster?.status === 'ok' ? (
        <Card title={<span className="inline-flex items-center gap-1">{`Published roster — ${roster.body.month}`}{!roster.body.future_visible ? <CompactInfo label="About roster visibility" title="Roster visibility">Your company shows published roster entries up to today only.</CompactInfo> : null}</span>}>
          <Table
            size="small"
            rowKey="work_date"
            dataSource={roster.body.entries}
            pagination={false}
            locale={{ emptyText: 'No published roster entry for this month. Your normal shift assignment may still apply.' }}
            columns={[
              { title: 'Date', dataIndex: 'work_date' },
              { title: 'Day', dataIndex: 'weekday' },
              { title: 'Schedule', render: (_, row) => (row.kind === 'off' ? <Tag>Day off</Tag> : row.shift_name) },
              { title: 'Hours', render: (_, row) => (row.kind === 'off' || row.start_time === null ? '—' : `${row.start_time}–${row.end_time}${row.crosses_midnight ? ' (next day)' : ''}`) },
              { title: 'Status', render: () => <Tag color="green">Published</Tag> },
            ]}
          />
        </Card>
      ) : null}
    </Space>
  );
}
