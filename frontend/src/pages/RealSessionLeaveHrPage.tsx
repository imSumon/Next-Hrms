import { useCallback, useEffect, useState } from 'react';
import { Alert, Button, Card, DatePicker, Drawer, Form, Input, Modal, Radio, Select, Space, Table, Tabs, Tag } from 'antd';
import dayjs, { type Dayjs } from 'dayjs';
import { LeaveCancellationActions } from '../components/LeaveCancellationActions';
import { CompactInfo } from '../components/CompactInfo';
import { LeaveLayout } from '../components/LeaveLayout';
import { AttendanceImpactNotice, LeaveRequestDetailView } from '../components/LeaveRequestDetailView';
import {
  confirmPosition,
  decideCancellation,
  fetchCancellationQueue,
  fetchConfirmablePositions,
  fetchEmployeeBalances,
  fetchLeaveOverview,
  fetchLeaveRequest,
  portionLabels,
  searchEmployees,
  stateColors,
  submitAssistedLeave,
  type CancellationQueueItem,
  type ConfirmablePosition,
  type DayPortion,
  type LeaveAccess,
  type LeaveBalance,
  type LeaveRequestDetail,
  type LeaveRequestSummary,
} from '../lib/leaveApi';
import { resultMessage } from '../lib/rosterApi';

type Notice = { type: 'success' | 'error'; text: string } | null;

export function RealSessionLeaveHrPage() {
  return (
    <LeaveLayout title="HR Leave">
      {(access) => (access.writer || access.confirmer || access.submitter || access.cancellation_reviewer ? <HrWorkspace access={access} /> : <Alert type="warning" showIcon message="HR leave work needs the leave writer, leave balance confirmer, leave request submitter or leave cancellation reviewer grant in this company." />)}
    </LeaveLayout>
  );
}

function SectionLabel({ text, info }: { text: string; info: string }) {
  return (
    <span className="inline-flex items-center gap-1">
      {text}
      <CompactInfo label={`About ${text}`} title={text} placement="bottom">{info}</CompactInfo>
    </span>
  );
}

function HrWorkspace({ access }: { access: LeaveAccess }) {
  const hrReader = access.writer || access.confirmer || access.submitter;
  const tabs = [
    ...(access.cancellation_reviewer ? [{ key: 'cancellations', label: <SectionLabel text="Cancellation queue" info="Review cancellation requests for approved leave. You cannot decide a cancellation you requested or one for your own leave. Approval restores the days once; dates in a finalized attendance period cannot be cancelled; calculated attendance is flagged for review, not recalculated." />, children: <CancellationQueueTab /> }] : []),
    ...(access.confirmer || access.writer ? [{ key: 'confirm', label: <SectionLabel text="Balance confirmation" info="Confirm opening balances recorded by HR. Only proposed positions with explicit dates can be confirmed. The confirmer must not be the person who recorded or last changed the position. Corrections after confirmation are recorded as adjustments on the Opening Balances page." />, children: <ConfirmationTab canConfirm={access.confirmer} /> }] : []),
    ...(hrReader ? [{ key: 'overview', label: 'Employee leave overview', children: <OverviewTab canRequestCancellation={access.submitter} /> }] : []),
    ...(access.submitter ? [{ key: 'assisted', label: <SectionLabel text="HR-assisted application" info="Submit leave on an employee's behalf. You are recorded as the submitter and the employee as the applicant. You cannot approve applications you submit, and your own leave goes through self-service." />, children: <AssistedTab /> }] : []),
  ];

  return <Tabs items={tabs} destroyOnHidden />;
}

function EmployeePicker({ value, onChange }: { value?: string; onChange: (id: string | undefined) => void }) {
  const [options, setOptions] = useState<Array<{ value: string; label: string }>>([]);

  async function search(query: string) {
    const result = await searchEmployees(query);
    if (result.status === 'ok') {
      setOptions(result.body.data.map((employee) => ({ value: employee.id, label: `${employee.employee_code} ${employee.display_name}` })));
    }
  }

  useEffect(() => {
    void search('');
  }, []);

  return <Select showSearch allowClear filterOption={false} className="min-w-72" placeholder="Search employee" value={value} options={options} onSearch={(query) => void search(query)} onChange={onChange} />;
}

function ConfirmationTab({ canConfirm }: { canConfirm: boolean }) {
  const [positions, setPositions] = useState<ConfirmablePosition[]>([]);
  const [status, setStatus] = useState<string>('proposed');
  const [notice, setNotice] = useState<Notice>(null);
  const [confirming, setConfirming] = useState<ConfirmablePosition | null>(null);
  const [note, setNote] = useState('');

  const reload = useCallback(async () => {
    const result = await fetchConfirmablePositions();
    if (result.status === 'ok') {
      setPositions(result.body.data);
    } else if (result.status !== 'aborted') {
      setNotice({ type: 'error', text: resultMessage(result) });
    }
  }, []);

  useEffect(() => {
    void reload();
  }, [reload]);

  async function confirm() {
    if (!confirming) {
      return;
    }
    const result = await confirmPosition(confirming.id, note);
    setConfirming(null);
    setNote('');
    setNotice(result.status === 'ok' ? { type: 'success', text: 'The balance is confirmed and can now be used for leave applications.' } : { type: 'error', text: resultMessage(result) });
    await reload();
  }

  return (
    <Space direction="vertical" size="middle" className="w-full">
      {notice ? <Alert type={notice.type} showIcon closable message={notice.text} onClose={() => setNotice(null)} /> : null}
      <Radio.Group value={status} onChange={(event) => setStatus(event.target.value)} optionType="button" options={[{ value: 'proposed', label: 'Proposed' }, { value: 'excepted', label: 'Excepted' }, { value: 'confirmed', label: 'Confirmed' }]} />
      <Table
        size="small"
        rowKey="id"
        dataSource={positions.filter((position) => position.status === status)}
        pagination={{ pageSize: 20, hideOnSinglePage: true }}
        locale={{ emptyText: `No ${status} positions.` }}
        columns={[
          { title: 'Employee', key: 'employee', render: (_, row: ConfirmablePosition) => `${row.employee_code ?? ''} ${row.employee_name ?? ''}` },
          { title: 'Leave type', dataIndex: 'leave_type_name' },
          { title: 'Period', key: 'period', render: (_, row: ConfirmablePosition) => (row.period_start && row.period_end ? `${row.period_start} to ${row.period_end}` : row.period_label ?? 'No dates') },
          { title: 'Amount', dataIndex: 'proposed_amount' },
          { title: 'Evidence', dataIndex: 'source_evidence' },
          {
            title: 'Action',
            key: 'action',
            render: (_, row: ConfirmablePosition) => (row.status === 'confirmed'
              ? <Tag color="green">Confirmed {row.confirmation_recorded_at?.slice(0, 10)}</Tag>
              : row.status === 'proposed' && canConfirm ? <Button size="small" type="primary" onClick={() => setConfirming(row)}>Confirm</Button> : <Tag>{row.status}</Tag>),
          },
        ]}
      />
      <Modal open={confirming !== null} title="Confirm opening balance" okText="Confirm" okButtonProps={{ disabled: note.trim() === '' }} onOk={() => void confirm()} onCancel={() => setConfirming(null)}>
        {confirming ? <p className="mb-2 text-sm text-stone-700">{confirming.employee_code} {confirming.employee_name} · {confirming.leave_type_name} · {confirming.proposed_amount} day(s) · {confirming.period_start} to {confirming.period_end}</p> : null}
        <Input.TextArea rows={3} value={note} onChange={(event) => setNote(event.target.value)} placeholder="Confirmation note: evidence checked" />
      </Modal>
    </Space>
  );
}

function OverviewTab({ canRequestCancellation }: { canRequestCancellation: boolean }) {
  const [employeeId, setEmployeeId] = useState<string | undefined>();
  const [state, setState] = useState<string | undefined>();
  const [range, setRange] = useState<[Dayjs, Dayjs] | null>(null);
  const [page, setPage] = useState(1);
  const [rows, setRows] = useState<{ data: LeaveRequestSummary[]; total: number; per_page: number }>({ data: [], total: 0, per_page: 25 });
  const [notice, setNotice] = useState<Notice>(null);
  const [detail, setDetail] = useState<LeaveRequestDetail | null>(null);

  const reload = useCallback(async () => {
    const result = await fetchLeaveOverview({ employee_id: employeeId, state, from: range?.[0].format('YYYY-MM-DD'), to: range?.[1].format('YYYY-MM-DD') }, page);
    if (result.status === 'ok') {
      setRows(result.body);
    } else if (result.status !== 'aborted') {
      setNotice({ type: 'error', text: resultMessage(result) });
    }
  }, [employeeId, state, range, page]);

  useEffect(() => {
    void reload();
  }, [reload]);

  async function open(id: string) {
    const result = await fetchLeaveRequest(id);
    if (result.status === 'ok') {
      setDetail(result.body);
    } else if (result.status !== 'aborted') {
      setNotice({ type: 'error', text: resultMessage(result) });
    }
  }

  return (
    <Space direction="vertical" size="middle" className="w-full">
      {notice ? <Alert type={notice.type} showIcon closable message={notice.text} onClose={() => setNotice(null)} /> : null}
      <Space wrap>
        <EmployeePicker value={employeeId} onChange={(id) => { setEmployeeId(id); setPage(1); }} />
        <Select allowClear placeholder="Any status" className="min-w-40" value={state} onChange={(value) => { setState(value); setPage(1); }} options={['pending', 'approved', 'rejected', 'withdrawn'].map((value) => ({ value, label: value }))} />
        <DatePicker.RangePicker value={range} onChange={(value) => { setRange(value && value[0] && value[1] ? [value[0], value[1]] : null); setPage(1); }} />
      </Space>
      <Table
        size="small"
        rowKey="id"
        dataSource={rows.data}
        pagination={{ current: page, total: rows.total, pageSize: rows.per_page, showSizeChanger: false, onChange: setPage, hideOnSinglePage: true }}
        locale={{ emptyText: 'No leave applications match.' }}
        onRow={(row) => ({ onClick: () => void open(row.id), className: 'cursor-pointer' })}
        columns={[
          { title: 'Employee', key: 'employee', render: (_, row: LeaveRequestSummary) => `${row.employee_code ?? ''} ${row.employee_name ?? ''}` },
          { title: 'Leave type', dataIndex: 'leave_type_name' },
          { title: 'Dates', key: 'dates', render: (_, row: LeaveRequestSummary) => (row.start_date === row.end_date ? row.start_date : `${row.start_date} to ${row.end_date}`) },
          { title: 'Duration', dataIndex: 'day_portion', render: (value: DayPortion) => portionLabels[value] },
          { title: 'Days', dataIndex: 'requested_days' },
          { title: 'Status', dataIndex: 'state', render: (value: LeaveRequestSummary['state']) => <Tag color={stateColors[value]}>{value}</Tag> },
          { title: 'Channel', dataIndex: 'submission_channel', render: (value: string) => (value === 'assisted' ? 'HR-assisted' : 'Self-service') },
        ]}
      />
      <Drawer
        open={detail !== null}
        width={620}
        title="Leave application"
        onClose={() => setDetail(null)}
        extra={detail && canRequestCancellation ? (
          <LeaveCancellationActions
            detail={detail}
            onChanged={(next, text) => { setDetail(next); setNotice({ type: 'success', text }); void reload(); }}
            onError={(text) => setNotice({ type: 'error', text })}
          />
        ) : null}
      >
        {detail ? <LeaveRequestDetailView request={detail} /> : null}
      </Drawer>
    </Space>
  );
}

function CancellationQueueTab() {
  const [state, setState] = useState<CancellationQueueItem['state']>('pending');
  const [rows, setRows] = useState<CancellationQueueItem[]>([]);
  const [notice, setNotice] = useState<Notice>(null);
  const [selected, setSelected] = useState<{ item: CancellationQueueItem; detail: LeaveRequestDetail } | null>(null);
  const [deciding, setDeciding] = useState<'approved' | 'rejected' | null>(null);
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);

  const reload = useCallback(async () => {
    const result = await fetchCancellationQueue(state);
    if (result.status === 'ok') {
      setRows(result.body.data);
    } else if (result.status !== 'aborted') {
      setNotice({ type: 'error', text: resultMessage(result) });
    }
  }, [state]);

  useEffect(() => {
    void reload();
  }, [reload]);

  async function open(item: CancellationQueueItem) {
    const result = await fetchLeaveRequest(item.leave.id);
    if (result.status === 'ok') {
      setSelected({ item, detail: result.body });
    } else if (result.status !== 'aborted') {
      setNotice({ type: 'error', text: resultMessage(result) });
    }
  }

  async function decide() {
    if (!selected || !deciding) {
      return;
    }
    setBusy(true);
    const result = await decideCancellation(selected.item.id, deciding, note);
    setBusy(false);
    setDeciding(null);
    setNote('');
    if (result.status !== 'ok') {
      setNotice({ type: 'error', text: resultMessage(result) });
      await reload();
      return;
    }
    setSelected({ item: { ...selected.item, state: deciding }, detail: result.body });
    setNotice({ type: 'success', text: deciding === 'approved' ? `Cancelled. ${result.body.requested_days} day(s) were restored to the balance and the leave days were released.` : 'Rejected. The approved leave and the balance are unchanged.' });
    await reload();
  }

  return (
    <Space direction="vertical" size="middle" className="w-full">
      {notice ? <Alert type={notice.type} showIcon closable message={notice.text} onClose={() => setNotice(null)} /> : null}
      <Radio.Group value={state} onChange={(event) => setState(event.target.value)} optionType="button" options={['pending', 'approved', 'rejected', 'withdrawn'].map((value) => ({ value, label: value }))} />
      <Table
        size="small"
        rowKey="id"
        dataSource={rows}
        pagination={{ pageSize: 20, hideOnSinglePage: true }}
        locale={{ emptyText: `No ${state} cancellation requests.` }}
        onRow={(row) => ({ onClick: () => void open(row), className: 'cursor-pointer' })}
        columns={[
          { title: 'Employee', key: 'employee', render: (_, row: CancellationQueueItem) => `${row.leave.employee_code ?? ''} ${row.leave.employee_name ?? ''}` },
          { title: 'Leave', key: 'leave', render: (_, row: CancellationQueueItem) => `${row.leave.leave_type_name ?? ''} · ${row.leave.start_date === row.leave.end_date ? row.leave.start_date : `${row.leave.start_date} to ${row.leave.end_date}`} · ${row.leave.requested_days} day(s)` },
          { title: 'Requested by', dataIndex: 'request_channel', render: (value: string) => (value === 'assisted' ? 'HR' : 'Employee') },
          { title: 'Reason', dataIndex: 'reason' },
          { title: 'Attendance', key: 'impact', render: (_, row: CancellationQueueItem) => ((row.attendance_impact_preview ?? []).length > 0 ? <Tag color="orange">{(row.attendance_impact_preview ?? []).length} calculated day(s)</Tag> : <Tag>None</Tag>) },
        ]}
      />
      <Drawer
        open={selected !== null}
        width={640}
        title="Cancellation request"
        onClose={() => setSelected(null)}
        extra={selected?.item.state === 'pending' ? (
          <Space>
            <Button onClick={() => setDeciding('rejected')}>Reject</Button>
            <Button type="primary" danger onClick={() => setDeciding('approved')}>Approve cancellation</Button>
          </Space>
        ) : null}
      >
        {selected ? (
          <Space direction="vertical" size="middle" className="w-full">
            {selected.item.state === 'pending' ? <AttendanceImpactNotice impact={selected.item.attendance_impact_preview ?? []} reviewed={false} /> : null}
            <LeaveRequestDetailView request={selected.detail} />
          </Space>
        ) : null}
      </Drawer>
      <Modal
        open={deciding !== null}
        title={deciding === 'approved' ? 'Approve cancellation' : 'Reject cancellation'}
        okText={deciding === 'approved' ? 'Approve cancellation' : 'Reject'}
        okButtonProps={{ danger: deciding === 'approved', disabled: note.trim() === '', loading: busy }}
        onOk={() => void decide()}
        onCancel={() => setDeciding(null)}
      >
        <p className="mb-2 text-sm text-stone-600">{deciding === 'approved' ? 'The leave becomes cancelled, the deduction is reversed once and the leave days are released.' : 'The approved leave and the balance stay unchanged.'}</p>
        <Input.TextArea rows={3} value={note} onChange={(event) => setNote(event.target.value)} placeholder="A note is required" />
      </Modal>
    </Space>
  );
}

type AssistedValues = { leave_type_id: string; day_portion: DayPortion; range?: [Dayjs, Dayjs]; date?: Dayjs; reason: string };

function AssistedTab() {
  const [employeeId, setEmployeeId] = useState<string | undefined>();
  const [balances, setBalances] = useState<LeaveBalance[]>([]);
  const [notice, setNotice] = useState<Notice>(null);
  const [busy, setBusy] = useState(false);
  const [form] = Form.useForm<AssistedValues>();
  const portion = Form.useWatch('day_portion', form) ?? 'full';

  useEffect(() => {
    setBalances([]);
    form.resetFields(['leave_type_id']);
    if (!employeeId) {
      return;
    }
    fetchEmployeeBalances(employeeId, dayjs().format('YYYY-MM-DD')).then((result) => {
      if (result.status === 'ok') {
        setBalances(result.body.data.filter((balance) => balance.leave_type_status === 'Active'));
      } else if (result.status !== 'aborted') {
        setNotice({ type: 'error', text: resultMessage(result) });
      }
    });
  }, [employeeId, form]);

  async function submit(values: AssistedValues) {
    const [from, to] = values.day_portion === 'full' ? values.range ?? [] : [values.date, values.date];
    if (!employeeId || !from || !to) {
      return;
    }
    setBusy(true);
    const result = await submitAssistedLeave(employeeId, { leave_type_id: values.leave_type_id, day_portion: values.day_portion, start_date: from.format('YYYY-MM-DD'), end_date: to.format('YYYY-MM-DD'), reason: values.reason });
    setBusy(false);
    setNotice(result.status === 'ok' ? { type: 'success', text: `Submitted on the employee's behalf: ${result.body.requested_days} day(s) reserved, waiting for level 1.` } : { type: 'error', text: resultMessage(result) });
    if (result.status === 'ok') {
      form.resetFields();
    }
  }

  return (
    <Card>
      <Space direction="vertical" size="middle" className="w-full max-w-xl">
        {notice ? <Alert type={notice.type} showIcon closable message={notice.text} onClose={() => setNotice(null)} /> : null}
        <EmployeePicker value={employeeId} onChange={setEmployeeId} />
        <Form form={form} layout="vertical" initialValues={{ day_portion: 'full' }} onFinish={(values) => void submit(values)} disabled={!employeeId}>
          <Form.Item name="leave_type_id" label="Leave type" rules={[{ required: true, message: 'Choose a leave type.' }]}>
            <Select placeholder={employeeId && balances.length === 0 ? 'No confirmed balance for this employee' : 'Choose a leave type'} options={balances.map((balance) => ({ value: balance.leave_type_id, label: `${balance.leave_type_name} — ${balance.available_to_request} day(s) available` }))} />
          </Form.Item>
          <Form.Item name="day_portion" label="Duration">
            <Radio.Group optionType="button" options={(Object.keys(portionLabels) as DayPortion[]).map((value) => ({ value, label: portionLabels[value] }))} />
          </Form.Item>
          {portion === 'full' ? (
            <Form.Item name="range" label="Dates" rules={[{ required: true, message: 'Choose the dates.' }]}>
              <DatePicker.RangePicker />
            </Form.Item>
          ) : (
            <Form.Item name="date" label="Date" rules={[{ required: true, message: 'Choose the date.' }]}>
              <DatePicker />
            </Form.Item>
          )}
          <Form.Item name="reason" label="Reason" rules={[{ required: true, whitespace: true, message: 'Enter a reason.' }]}>
            <Input.TextArea rows={2} maxLength={1000} />
          </Form.Item>
          <Button type="primary" htmlType="submit" loading={busy}>Submit for employee</Button>
        </Form>
      </Space>
    </Card>
  );
}
