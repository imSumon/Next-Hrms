import { useCallback, useEffect, useMemo, useState } from 'react';
import { Alert, Button, Card, DatePicker, Form, Input, Select, Space, Table, Tag } from 'antd';
import type { Dayjs } from 'dayjs';
import { EmployeeWeeklyOffPanel } from '../components/EmployeeWeeklyOffPanel';
import { ImpactConfirmModal } from '../components/ImpactConfirmModal';
import { ShiftRosterLayout } from '../components/ShiftRosterLayout';
import { fetchEmployeeDirectory, type DirectoryEmployee } from '../lib/employeeDirectoryApi';
import {
  assignShift,
  endShiftAssignment,
  fetchRosterOptions,
  fetchShiftAssignments,
  resultMessage,
  type ImpactRow,
  type RosterOptions,
  type RosterResult,
  type ShiftAssignmentRow,
} from '../lib/rosterApi';

type PendingImpact = { message: string; impact: ImpactRow[]; retry: () => Promise<void> };

export function RealSessionShiftAssignmentPage() {
  return (
    <ShiftRosterLayout title="Employee Shift Assignment" info="Assigns shifts in the active company. An assignment gives employees their normal shift for an effective date range. Overlapping ranges are skipped and reported, never overwritten. Dates in finalized periods are refused.">
      <AssignmentWorkspace />
    </ShiftRosterLayout>
  );
}

function AssignmentWorkspace() {
  const [options, setOptions] = useState<RosterResult<RosterOptions> | null>(null);
  const [assignments, setAssignments] = useState<ShiftAssignmentRow[]>([]);
  const [query, setQuery] = useState('');
  const [employees, setEmployees] = useState<DirectoryEmployee[]>([]);
  const [employeePage, setEmployeePage] = useState({ current: 1, total: 0, pageSize: 15 });
  const [selected, setSelected] = useState<string[]>([]);
  const [notice, setNotice] = useState<{ type: 'success' | 'warning' | 'error'; text: string } | null>(null);
  const [pending, setPending] = useState<PendingImpact | null>(null);
  const [busy, setBusy] = useState(false);
  const [form] = Form.useForm<{ shift_id: string; range: [Dayjs, Dayjs | null] }>();

  const reloadAssignments = useCallback(async () => {
    const result = await fetchShiftAssignments(null);
    if (result.status === 'ok') {
      setAssignments(result.body.data.filter((row) => row.dated));
    }
  }, []);

  const loadEmployees = useCallback(async (search: string, page: number) => {
    const result = await fetchEmployeeDirectory(search, page);
    if (result.status === 'ok') {
      setEmployees(result.page.data);
      setEmployeePage({ current: result.page.current_page, total: result.page.total, pageSize: result.page.per_page });
    } else if (result.status !== 'aborted') {
      setNotice({ type: 'error', text: result.status === 'unauthenticated' ? 'The Laravel session is not authenticated.' : result.message });
    }
  }, []);

  useEffect(() => {
    const controller = new AbortController();
    fetchRosterOptions(controller.signal).then((result) => {
      if (result.status !== 'aborted') {
        setOptions(result);
      }
    });
    void reloadAssignments();
    void loadEmployees('', 1);
    return () => controller.abort();
  }, [loadEmployees, reloadAssignments]);

  const labels = useMemo(() => {
    const map = new Map<string, string>();
    employees.forEach((employee) => map.set(employee.id, `${employee.employee_code} ${employee.display_name}`));
    assignments.forEach((row) => map.set(row.employee_id, `${row.employee_code ?? ''} ${row.display_name ?? ''}`.trim()));
    return map;
  }, [employees, assignments]);

  if (options === null) {
    return <p className="text-stone-600">Loading shift assignment.</p>;
  }
  if (options.status !== 'ok') {
    return <Alert type="error" showIcon message={resultMessage(options)} />;
  }

  async function submit(values: { shift_id: string; range: [Dayjs, Dayjs | null] }, confirmImpact = false): Promise<void> {
    setBusy(true);
    const [from, to] = values.range;
    const result = await assignShift(selected, values.shift_id, from.format('YYYY-MM-DD'), to ? to.format('YYYY-MM-DD') : null, confirmImpact);
    setBusy(false);
    if (result.status === 'impact') {
      setPending({ message: result.message, impact: result.impact, retry: () => submit(values, true) });
      return;
    }
    if (result.status !== 'ok') {
      setNotice({ type: 'error', text: resultMessage(result) });
      return;
    }
    const skipped = result.body.skipped.map((row) => `${labels.get(row.employee_id) ?? row.employee_id}: ${row.reason}`);
    setNotice({
      type: skipped.length > 0 ? 'warning' : 'success',
      text: `${result.body.assigned.length} assignment(s) created.${skipped.length > 0 ? ` Skipped — ${skipped.join(' ')}` : ''}${result.body.impact.length > 0 ? ` ${result.body.impact.length} calculated day(s) need explicit recalculation.` : ''}`,
    });
    setSelected([]);
    await reloadAssignments();
  }

  async function endAssignment(row: ShiftAssignmentRow, effectiveTo: string, confirmImpact = false): Promise<void> {
    const result = await endShiftAssignment(row.id, effectiveTo, confirmImpact);
    if (result.status === 'impact') {
      setPending({ message: result.message, impact: result.impact, retry: () => endAssignment(row, effectiveTo, true) });
      return;
    }
    setNotice(result.status === 'ok' ? { type: 'success', text: `The assignment now ends on ${effectiveTo}.` } : { type: 'error', text: resultMessage(result) });
    await reloadAssignments();
  }

  return (
    <Space direction="vertical" size="large" className="w-full">
      {notice ? <Alert type={notice.type} showIcon closable message={notice.text} onClose={() => setNotice(null)} /> : null}
      <Card title="Select employees">
        <Input.Search placeholder="Search code or name" allowClear value={query} onChange={(event) => setQuery(event.target.value)} onSearch={(value) => void loadEmployees(value.trim(), 1)} className="mb-3 max-w-md" />
        <Table
          size="small"
          rowKey="id"
          dataSource={employees}
          rowSelection={{ selectedRowKeys: selected, onChange: (keys) => setSelected(keys as string[]), preserveSelectedRowKeys: true }}
          pagination={{ ...employeePage, showSizeChanger: false, onChange: (page) => void loadEmployees(query.trim(), page) }}
          columns={[
            { title: 'Code', dataIndex: 'employee_code' },
            { title: 'Name', dataIndex: 'display_name' },
          ]}
        />
      </Card>
      <Card title={`Assign a shift to ${selected.length} selected employee(s)`}>
        <Form form={form} layout="inline" onFinish={(values) => void submit(values)}>
          <Form.Item name="shift_id" label="Shift" rules={[{ required: true, message: 'Choose a shift.' }]}>
            <Select className="min-w-48" options={options.body.shifts.map((shift) => ({ value: shift.id, label: shift.name }))} />
          </Form.Item>
          <Form.Item name="range" label="Effective" rules={[{ required: true, message: 'Choose the first day.' }]}>
            <DatePicker.RangePicker allowEmpty={[false, true]} />
          </Form.Item>
          <Button type="primary" htmlType="submit" loading={busy} disabled={selected.length === 0}>Assign</Button>
        </Form>
      </Card>
      <EmployeeWeeklyOffPanel selected={selected} employeeLabel={(id) => labels.get(id) ?? id} onImpact={setPending} onDone={() => setSelected([])} />
      <Card title="Dated assignments">
        <Table
          size="small"
          rowKey="id"
          dataSource={assignments}
          pagination={{ pageSize: 15 }}
          columns={[
            { title: 'Employee', render: (_, row) => `${row.employee_code ?? ''} ${row.display_name ?? ''}` },
            { title: 'Shift', dataIndex: 'shift_name' },
            { title: 'From', dataIndex: 'effective_from' },
            { title: 'To', dataIndex: 'effective_to', render: (value: string | null) => value ?? <Tag color="green">open</Tag> },
            {
              title: 'End earlier',
              render: (_, row) => (
                <DatePicker size="small" placeholder="New last day" onChange={(value) => { if (value) { void endAssignment(row, value.format('YYYY-MM-DD')); } }} />
              ),
            },
          ]}
        />
      </Card>
      <ImpactConfirmModal
        open={pending !== null}
        message={pending?.message ?? ''}
        impact={pending?.impact ?? []}
        employeeLabel={(id) => labels.get(id) ?? id}
        onCancel={() => setPending(null)}
        onConfirm={() => {
          const retry = pending?.retry;
          setPending(null);
          if (retry) {
            void retry();
          }
        }}
      />
    </Space>
  );
}
