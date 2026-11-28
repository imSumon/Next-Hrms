import { useCallback, useEffect, useState } from 'react';
import { Alert, Button, Card, DatePicker, Drawer, Empty, Form, Input, Modal, Radio, Select, Space, Statistic, Table, Tag } from 'antd';
import dayjs, { type Dayjs } from 'dayjs';
import { LeaveCancellationActions } from '../components/LeaveCancellationActions';
import { LeaveLayout } from '../components/LeaveLayout';
import { LeaveRequestDetailView } from '../components/LeaveRequestDetailView';
import {
  fetchLeaveRequest,
  fetchMyBalances,
  fetchMyLeaveRequests,
  portionLabels,
  stateColors,
  submitLeave,
  withdrawLeave,
  type DayPortion,
  type LeaveBalance,
  type LeaveRequestDetail,
  type LeaveRequestSummary,
} from '../lib/leaveApi';
import { resultMessage } from '../lib/rosterApi';

export function RealSessionMyLeavePage() {
  return (
    <LeaveLayout title="My Leave">
      {(access) => (access.employee ? <MyLeaveWorkspace /> : <Alert type="warning" showIcon message="Your account is not linked to an employee record in this company, so you cannot apply for leave here." />)}
    </LeaveLayout>
  );
}

type ApplyValues = { leave_type_id: string; day_portion: DayPortion; range?: [Dayjs, Dayjs]; date?: Dayjs; reason: string };

function MyLeaveWorkspace() {
  const [balances, setBalances] = useState<LeaveBalance[] | null>(null);
  const [requests, setRequests] = useState<LeaveRequestSummary[]>([]);
  const [notice, setNotice] = useState<{ type: 'success' | 'error'; text: string } | null>(null);
  const [detail, setDetail] = useState<LeaveRequestDetail | null>(null);
  const [withdrawing, setWithdrawing] = useState<LeaveRequestDetail | null>(null);
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [form] = Form.useForm<ApplyValues>();
  const portion = Form.useWatch('day_portion', form) ?? 'full';

  const reload = useCallback(async () => {
    const [balanceResult, requestResult] = await Promise.all([fetchMyBalances(dayjs().format('YYYY-MM-DD')), fetchMyLeaveRequests()]);
    if (balanceResult.status === 'ok') {
      setBalances(balanceResult.body.data);
    } else if (balanceResult.status !== 'aborted') {
      setBalances([]);
      setNotice({ type: 'error', text: resultMessage(balanceResult) });
    }
    if (requestResult.status === 'ok') {
      setRequests(requestResult.body.data);
    }
  }, []);

  useEffect(() => {
    void reload();
  }, [reload]);

  async function apply(values: ApplyValues) {
    const [from, to] = values.day_portion === 'full' ? values.range ?? [] : [values.date, values.date];
    if (!from || !to) {
      return;
    }
    setBusy(true);
    const result = await submitLeave({ leave_type_id: values.leave_type_id, day_portion: values.day_portion, start_date: from.format('YYYY-MM-DD'), end_date: to.format('YYYY-MM-DD'), reason: values.reason });
    setBusy(false);
    if (result.status !== 'ok') {
      setNotice({ type: 'error', text: resultMessage(result) });
      return;
    }
    setNotice({ type: 'success', text: `Your application for ${result.body.requested_days} day(s) was submitted and the days are reserved until it is decided.` });
    form.resetFields();
    await reload();
  }

  async function open(id: string) {
    const result = await fetchLeaveRequest(id);
    if (result.status === 'ok') {
      setDetail(result.body);
    } else if (result.status !== 'aborted') {
      setNotice({ type: 'error', text: resultMessage(result) });
    }
  }

  async function withdraw() {
    if (!withdrawing) {
      return;
    }
    setBusy(true);
    const result = await withdrawLeave(withdrawing.id, note);
    setBusy(false);
    setWithdrawing(null);
    setNote('');
    if (result.status !== 'ok') {
      setNotice({ type: 'error', text: resultMessage(result) });
      return;
    }
    setDetail(result.body);
    setNotice({ type: 'success', text: 'The application was withdrawn and its reserved days were released.' });
    await reload();
  }

  const types = (balances ?? []).filter((balance) => balance.leave_type_status === 'Active');

  return (
    <Space direction="vertical" size="large" className="w-full">
      {notice ? <Alert type={notice.type} showIcon closable message={notice.text} onClose={() => setNotice(null)} /> : null}
      <Card title="My leave balance (today)">
        {balances === null ? <p className="text-stone-600">Loading balances.</p> : balances.length === 0 ? <Empty description="No confirmed leave balance covers today. HR records and confirms balances before you can apply." /> : (
          <Space wrap size="large">
            {balances.map((balance) => (
              <Card key={balance.position_id} size="small" title={balance.leave_type_name} extra={<span className="text-xs text-stone-500">{balance.period_start} to {balance.period_end}</span>}>
                <Space size="large">
                  <Statistic title="Confirmed" value={Number(balance.available)} precision={1} />
                  <Statistic title="Reserved" value={Number(balance.reserved)} precision={1} />
                  <Statistic title="Available to request" value={Number(balance.available_to_request)} precision={1} valueStyle={Number(balance.available_to_request) < 0 ? { color: '#b91c1c' } : undefined} />
                </Space>
                {Number(balance.available_to_request) < 0 ? <p className="mt-2 text-xs text-red-700">This balance is negative and blocks new applications until HR reconciles it.</p> : null}
              </Card>
            ))}
          </Space>
        )}
      </Card>
      <Card title="Apply for leave">
        <Form form={form} layout="vertical" initialValues={{ day_portion: 'full' }} onFinish={(values) => void apply(values)} className="max-w-xl">
          <Form.Item name="leave_type_id" label="Leave type" rules={[{ required: true, message: 'Choose a leave type.' }]}>
            <Select placeholder={types.length === 0 ? 'No leave type with a confirmed balance' : 'Choose a leave type'} options={types.map((balance) => ({ value: balance.leave_type_id, label: `${balance.leave_type_name} — ${balance.available_to_request} day(s) available` }))} />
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
          <p className="mb-3 text-xs text-stone-500">Holidays, weekly offs and rostered days off inside the dates are not charged. Half days cover one date.</p>
          <Button type="primary" htmlType="submit" loading={busy} disabled={types.length === 0}>Submit application</Button>
        </Form>
      </Card>
      <Card title="My leave applications">
        <Table
          size="small"
          rowKey="id"
          dataSource={requests}
          pagination={{ pageSize: 10, hideOnSinglePage: true }}
          locale={{ emptyText: 'No leave applications yet.' }}
          onRow={(row) => ({ onClick: () => void open(row.id), className: 'cursor-pointer' })}
          columns={[
            { title: 'Leave type', dataIndex: 'leave_type_name' },
            { title: 'Dates', key: 'dates', render: (_, row: LeaveRequestSummary) => (row.start_date === row.end_date ? row.start_date : `${row.start_date} to ${row.end_date}`) },
            { title: 'Duration', dataIndex: 'day_portion', render: (value: DayPortion) => portionLabels[value] },
            { title: 'Days', dataIndex: 'requested_days' },
            { title: 'Status', dataIndex: 'state', render: (value: LeaveRequestSummary['state'], row: LeaveRequestSummary) => <Tag color={stateColors[value]}>{value === 'pending' ? `pending level ${row.approved_levels + 1} of ${row.required_levels}` : value}</Tag> },
            { title: '', key: 'open', render: () => <span className="text-xs text-indigo-700">Details</span> },
          ]}
        />
      </Card>
      <Drawer
        open={detail !== null}
        width={620}
        title="Leave application"
        onClose={() => setDetail(null)}
        extra={detail?.state === 'pending' ? <Button danger onClick={() => setWithdrawing(detail)}>Withdraw</Button> : detail ? (
          <LeaveCancellationActions
            detail={detail}
            onChanged={(next, text) => { setDetail(next); setNotice({ type: 'success', text }); void reload(); }}
            onError={(text) => setNotice({ type: 'error', text })}
          />
        ) : null}
      >
        {detail ? <LeaveRequestDetailView request={detail} /> : null}
      </Drawer>
      <Modal open={withdrawing !== null} title="Withdraw pending application" okText="Withdraw" okButtonProps={{ danger: true, disabled: note.trim() === '', loading: busy }} onOk={() => void withdraw()} onCancel={() => setWithdrawing(null)}>
        <p className="mb-2 text-sm text-stone-600">The reserved days are released. The application stays in your history as withdrawn.</p>
        <Input.TextArea rows={3} value={note} onChange={(event) => setNote(event.target.value)} placeholder="Reason for withdrawing" />
      </Modal>
    </Space>
  );
}
