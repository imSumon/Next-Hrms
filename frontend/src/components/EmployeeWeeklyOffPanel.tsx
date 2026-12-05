import { useCallback, useEffect, useState } from 'react';
import { Alert, Button, Card, Checkbox, DatePicker, Input, Space, Table, Tag } from 'antd';
import type { Dayjs } from 'dayjs';
import { CompactInfo } from './CompactInfo';
import {
  assignEmployeeWeeklyOff,
  endEmployeeWeeklyOff,
  fetchEmployeeWeeklyOffs,
  resultMessage,
  type EmployeeWeeklyOffRow,
  type ImpactRow,
} from '../lib/rosterApi';

const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

type Pending = { message: string; impact: ImpactRow[]; retry: () => Promise<void> };

/**
 * GAP-P1-WO-01: weekly off for the employees selected on the Shift Assignment
 * page (one or many; all-or-nothing). The company weekly-off rules apply to
 * every employee and date without an assignment.
 */
export function EmployeeWeeklyOffPanel({ selected, employeeLabel, onImpact, onDone }: {
  selected: string[];
  employeeLabel: (employeeId: string) => string;
  onImpact: (pending: Pending) => void;
  onDone: () => void;
}) {
  const [rows, setRows] = useState<EmployeeWeeklyOffRow[]>([]);
  const [unavailable, setUnavailable] = useState<string | null>(null);
  const [weekdays, setWeekdays] = useState<number[]>([]);
  const [noWeeklyOff, setNoWeeklyOff] = useState(false);
  const [range, setRange] = useState<[Dayjs | null, Dayjs | null] | null>(null);
  const [reason, setReason] = useState('');
  const [notice, setNotice] = useState<{ type: 'success' | 'error'; text: string } | null>(null);
  const [busy, setBusy] = useState(false);

  const reload = useCallback(async (signal?: AbortSignal) => {
    const result = await fetchEmployeeWeeklyOffs(signal);
    if (result.status === 'ok') {
      setRows(result.body.assignments);
      setUnavailable(null);
    } else if (result.status !== 'aborted') {
      setUnavailable(resultMessage(result));
    }
  }, []);

  useEffect(() => {
    const controller = new AbortController();
    void reload(controller.signal);
    return () => controller.abort();
  }, [reload]);

  if (unavailable !== null) {
    return <Card title="Weekly off"><Alert type="info" showIcon message={unavailable} /></Card>;
  }

  const from = range?.[0] ?? null;
  const ready = selected.length > 0 && from !== null && reason.trim() !== '' && (noWeeklyOff || weekdays.length > 0);

  async function assign(confirmImpact = false): Promise<void> {
    if (!from) {
      return;
    }
    setBusy(true);
    const to = range?.[1] ?? null;
    const result = await assignEmployeeWeeklyOff(selected, noWeeklyOff ? [] : weekdays, from.format('YYYY-MM-DD'), to ? to.format('YYYY-MM-DD') : null, reason.trim(), confirmImpact);
    setBusy(false);
    if (result.status === 'impact') {
      onImpact({ message: result.message, impact: result.impact, retry: () => assign(true) });
      return;
    }
    if (result.status !== 'ok') {
      setNotice({ type: 'error', text: resultMessage(result) });
      return;
    }
    setNotice({ type: 'success', text: `Weekly off saved for ${result.body.assignments.length} employee(s).${result.body.impact.length > 0 ? ` ${result.body.impact.length} calculated day(s) need explicit recalculation.` : ''}` });
    onDone();
    await reload();
  }

  async function end(row: EmployeeWeeklyOffRow, effectiveTo: string, confirmImpact = false): Promise<void> {
    if (reason.trim() === '') {
      setNotice({ type: 'error', text: 'Enter a reason before ending an assignment.' });
      return;
    }
    const result = await endEmployeeWeeklyOff(row.id, effectiveTo, reason.trim(), confirmImpact);
    if (result.status === 'impact') {
      onImpact({ message: result.message, impact: result.impact, retry: () => end(row, effectiveTo, true) });
      return;
    }
    setNotice(result.status === 'ok' ? { type: 'success', text: `The weekly-off assignment now ends on ${effectiveTo}.` } : { type: 'error', text: resultMessage(result) });
    await reload();
  }

  return (
    <Card
      title={
        <span className="inline-flex items-center gap-1">
          {`Weekly off for ${selected.length} selected employee(s)`}
          <CompactInfo label="About employee weekly off" title="Employee weekly off">
            Replaces the company weekly-off rules for the selected employees and dates. Company holidays and working-day exceptions still apply, and a published roster entry still decides the schedule. Overlapping assignments and finalized periods are refused; calculated days are listed for confirmation and are not recalculated automatically.
          </CompactInfo>
        </span>
      }
      data-testid="employee-weekly-off-panel"
    >
      <Space direction="vertical" className="w-full">
        {notice ? <Alert type={notice.type} showIcon closable message={notice.text} onClose={() => setNotice(null)} /> : null}
        <Space wrap>
          <Checkbox.Group disabled={noWeeklyOff} value={weekdays} onChange={(values) => setWeekdays(values as number[])} options={WEEKDAYS.map((label, value) => ({ label, value }))} />
          <Checkbox checked={noWeeklyOff} onChange={(event) => setNoWeeklyOff(event.target.checked)}>No weekly off</Checkbox>
        </Space>
        <Space wrap>
          <DatePicker.RangePicker allowEmpty={[false, true]} value={range} onChange={(value) => setRange(value as [Dayjs | null, Dayjs | null] | null)} />
          <Input className="min-w-72" placeholder="Reason (required)" value={reason} onChange={(event) => setReason(event.target.value)} maxLength={500} />
          <Button type="primary" loading={busy} disabled={!ready} onClick={() => void assign()}>Save weekly off</Button>
        </Space>
        <Table
          size="small"
          rowKey="id"
          dataSource={rows}
          pagination={{ pageSize: 10 }}
          columns={[
            { title: 'Employee', dataIndex: 'employee_id', render: (value: string, row) => row.employee_code ?? employeeLabel(value) },
            { title: 'Weekly off', render: (_, row) => (row.no_weekly_off ? <Tag>No weekly off</Tag> : row.weekdays.map((day) => WEEKDAYS[day]).join(', ')) },
            { title: 'From', dataIndex: 'effective_from' },
            { title: 'To', dataIndex: 'effective_to', render: (value: string | null) => value ?? <Tag color="green">open</Tag> },
            { title: 'Reason', dataIndex: 'reason' },
            {
              title: 'End earlier',
              render: (_, row) => <DatePicker size="small" placeholder="New last day" onChange={(value) => { if (value) { void end(row, value.format('YYYY-MM-DD')); } }} />,
            },
          ]}
        />
      </Space>
    </Card>
  );
}
