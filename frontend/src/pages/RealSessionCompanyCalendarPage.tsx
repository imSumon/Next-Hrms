import { useCallback, useEffect, useState } from 'react';
import { Alert, Button, Calendar, Card, DatePicker, Descriptions, Form, Input, Modal, Popconfirm, Radio, Select, Space, Table, Tag } from 'antd';
import dayjs, { type Dayjs } from 'dayjs';
import { ImpactConfirmModal } from '../components/ImpactConfirmModal';
import { ShiftRosterLayout } from '../components/ShiftRosterLayout';
import {
  addWeeklyOffRule,
  endWeeklyOffRule,
  fetchCompanyCalendar,
  removeCalendarDay,
  removeWeeklyOffRule,
  resultMessage,
  saveCalendarDay,
  type CalendarDay,
  type CompanyCalendar,
  type ImpactRow,
  type RosterResult,
  type WeeklyOffRule,
} from '../lib/rosterApi';

const weekdays = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

type Outcome = RosterResult<{ impact: ImpactRow[] }>;

export function RealSessionCompanyCalendarPage() {
  return (
    <ShiftRosterLayout title="Company Calendar">
      <CalendarWorkspace />
    </ShiftRosterLayout>
  );
}

function coversDate(rule: WeeklyOffRule, date: Dayjs): boolean {
  const day = date.format('YYYY-MM-DD');
  return rule.weekday === date.day() && rule.effective_from <= day && (rule.effective_to === null || rule.effective_to >= day);
}

function CalendarWorkspace() {
  const [panel, setPanel] = useState<Dayjs>(dayjs());
  const year = panel.year();
  const [view, setView] = useState<RosterResult<CompanyCalendar> | null>(null);
  const [notice, setNotice] = useState<{ type: 'success' | 'warning' | 'error'; text: string } | null>(null);
  const [pending, setPending] = useState<{ message: string; impact: ImpactRow[]; retry: () => Promise<void> } | null>(null);
  const [ending, setEnding] = useState<WeeklyOffRule | null>(null);
  const [endDate, setEndDate] = useState<Dayjs | null>(null);
  const [dayForm] = Form.useForm<{ date: Dayjs; day_kind: CalendarDay['day_kind']; name: string }>();
  const [ruleForm] = Form.useForm<{ weekday: number; range: [Dayjs, Dayjs | null] }>();

  const reload = useCallback(async () => {
    const result = await fetchCompanyCalendar(year);
    if (result.status !== 'aborted') {
      setView(result);
    }
  }, [year]);

  useEffect(() => {
    void reload();
  }, [reload]);

  async function apply(run: (confirmImpact: boolean) => Promise<Outcome>, success: string, confirmImpact = false): Promise<void> {
    const result = await run(confirmImpact);
    if (result.status === 'impact') {
      setPending({ message: result.message, impact: result.impact, retry: () => apply(run, success, true) });
      return;
    }
    if (result.status !== 'ok') {
      setNotice({ type: 'error', text: resultMessage(result) });
      return;
    }
    const affected = result.body.impact.length;
    setNotice({ type: affected > 0 ? 'warning' : 'success', text: `${success}${affected > 0 ? ` ${affected} calculated day(s) need explicit recalculation.` : ''}` });
    await reload();
  }

  if (view === null) {
    return <p className="text-stone-600">Loading the company calendar.</p>;
  }
  if (view.status !== 'ok') {
    return <Alert type="error" showIcon message={resultMessage(view)} />;
  }
  const calendar = view.body;
  const byDate = new Map(calendar.days.map((day) => [day.calendar_date, day]));
  const codes = calendar.status_codes;

  function saveDay(values: { date: Dayjs; day_kind: CalendarDay['day_kind']; name: string }) {
    const date = values.date.format('YYYY-MM-DD');
    void apply((confirm) => saveCalendarDay(date, values.day_kind, values.name, confirm), `${date} was saved as ${values.day_kind === 'holiday' ? 'a holiday' : 'a working day'}.`).then(() => dayForm.resetFields());
  }

  function addRule(values: { weekday: number; range: [Dayjs, Dayjs | null] }) {
    const [from, to] = values.range;
    void apply((confirm) => addWeeklyOffRule(values.weekday, from.format('YYYY-MM-DD'), to ? to.format('YYYY-MM-DD') : null, confirm), `${weekdays[values.weekday]} weekly off was added.`).then(() => ruleForm.resetFields());
  }

  function endRule() {
    if (ending === null || endDate === null) {
      return;
    }
    const rule = ending;
    const date = endDate.format('YYYY-MM-DD');
    setEnding(null);
    setEndDate(null);
    void apply((confirm) => endWeeklyOffRule(rule.id, date, confirm), `${weekdays[rule.weekday]} weekly off now ends on ${date}.`);
  }

  return (
    <Space direction="vertical" size="large" className="w-full">
      <Alert
        type="info"
        showIcon
        message={`Active company: ${calendar.company_name}`}
        description="Company holidays and weekly offs apply company-wide. A published roster entry always wins over the calendar, and a working-day exception overrides holidays and weekly offs. Finalized periods cannot be changed. Changes over calculated days need confirmation and are not recalculated automatically."
      />
      {notice ? <Alert type={notice.type} showIcon closable message={notice.text} onClose={() => setNotice(null)} /> : null}
      <Card size="small" title="Status codes used for non-working days">
        <Descriptions size="small" column={{ xs: 1, md: 2 }}>
          <Descriptions.Item label="Holiday">{codes.holiday_status_code ?? `Not set — uses ${codes.non_working_status_code ?? 'no code'}`}</Descriptions.Item>
          <Descriptions.Item label="Holiday worked">{codes.holiday_attended_status_code ?? codes.holiday_status_code ?? codes.non_working_attended_status_code ?? codes.non_working_status_code ?? 'No code'}</Descriptions.Item>
          <Descriptions.Item label="Weekly off / roster off">{codes.non_working_status_code ?? 'No code — calculation is refused'}</Descriptions.Item>
          <Descriptions.Item label="Weekly off worked">{codes.non_working_attended_status_code ?? codes.non_working_status_code ?? 'No code'}</Descriptions.Item>
        </Descriptions>
        <p className="mt-2 text-xs text-stone-500">Set these on Shift &amp; Policy Setup. Select a date in the calendar view below to fill the day form. Punches on non-working days are kept and listed for review; no overtime or compensatory leave is created.</p>
      </Card>
      <Card title="Weekly off days">
        <Form form={ruleForm} layout="inline" onFinish={addRule} className="mb-4">
          <Form.Item name="weekday" label="Weekday" rules={[{ required: true, message: 'Choose a weekday.' }]}>
            <Select className="min-w-40" options={weekdays.map((label, value) => ({ value, label }))} />
          </Form.Item>
          <Form.Item name="range" label="Effective" rules={[{ required: true, message: 'Choose the first day.' }]}>
            <DatePicker.RangePicker allowEmpty={[false, true]} placeholder={['From', 'Open-ended']} />
          </Form.Item>
          <Button type="primary" htmlType="submit">Add weekly off</Button>
        </Form>
        <Table
          size="small"
          rowKey="id"
          pagination={false}
          dataSource={calendar.weekly_off_rules}
          locale={{ emptyText: 'No weekly off days are set.' }}
          columns={[
            { title: 'Weekday', dataIndex: 'weekday', render: (value: number) => weekdays[value] },
            { title: 'From', dataIndex: 'effective_from' },
            { title: 'To', dataIndex: 'effective_to', render: (value: string | null) => value ?? 'Open-ended' },
            {
              title: 'Actions',
              key: 'actions',
              render: (_, rule: WeeklyOffRule) => (
                <Space>
                  <Button size="small" onClick={() => { setEnding(rule); setEndDate(null); }}>End earlier</Button>
                  <Popconfirm title={`Remove the ${weekdays[rule.weekday]} weekly off?`} onConfirm={() => apply((confirm) => removeWeeklyOffRule(rule.id, confirm), `${weekdays[rule.weekday]} weekly off was removed.`)}>
                    <Button size="small" danger>Remove</Button>
                  </Popconfirm>
                </Space>
              ),
            },
          ]}
        />
      </Card>
      <Card title={`Holidays and working-day exceptions — ${calendar.year}`}>
        <Form form={dayForm} layout="inline" initialValues={{ day_kind: 'holiday' }} onFinish={saveDay} className="mb-4">
          <Form.Item name="date" label="Date" rules={[{ required: true, message: 'Choose the date.' }]}>
            <DatePicker />
          </Form.Item>
          <Form.Item name="day_kind" label="Type">
            <Radio.Group optionType="button" options={[{ value: 'holiday', label: 'Holiday' }, { value: 'working_day', label: 'Working day' }]} />
          </Form.Item>
          <Form.Item name="name" label="Name" rules={[{ required: true, whitespace: true, message: 'Enter a name.' }]}>
            <Input className="min-w-56" maxLength={150} />
          </Form.Item>
          <Button type="primary" htmlType="submit">Save day</Button>
        </Form>
        <Table
          size="small"
          rowKey="id"
          pagination={{ pageSize: 15, hideOnSinglePage: true }}
          dataSource={calendar.days}
          locale={{ emptyText: `No holidays or working-day exceptions in ${calendar.year}.` }}
          columns={[
            { title: 'Date', dataIndex: 'calendar_date' },
            { title: 'Weekday', key: 'weekday', render: (_, day: CalendarDay) => dayjs(day.calendar_date).format('dddd') },
            { title: 'Type', dataIndex: 'day_kind', render: (value: CalendarDay['day_kind']) => <Tag color={value === 'holiday' ? 'red' : 'blue'}>{value === 'holiday' ? 'Holiday' : 'Working day'}</Tag> },
            { title: 'Name', dataIndex: 'name' },
            {
              title: 'Actions',
              key: 'actions',
              render: (_, day: CalendarDay) => (
                <Space>
                  <Button size="small" onClick={() => dayForm.setFieldsValue({ date: dayjs(day.calendar_date), day_kind: day.day_kind, name: day.name })}>Edit</Button>
                  <Popconfirm title={`Remove ${day.calendar_date}?`} onConfirm={() => apply((confirm) => removeCalendarDay(day.id, confirm), `${day.calendar_date} was removed from the calendar.`)}>
                    <Button size="small" danger>Remove</Button>
                  </Popconfirm>
                </Space>
              ),
            },
          ]}
        />
      </Card>
      <Card title="Calendar view">
        <Calendar
          value={panel}
          onPanelChange={setPanel}
          onSelect={(value, info) => {
            setPanel(value);
            if (info.source === 'date') {
              const entry = byDate.get(value.format('YYYY-MM-DD'));
              dayForm.setFieldsValue(entry ? { date: value, day_kind: entry.day_kind, name: entry.name } : { date: value });
            }
          }}
          cellRender={(date, info) => {
            if (info.type !== 'date') {
              return info.originNode;
            }
            const entry = byDate.get(date.format('YYYY-MM-DD'));
            if (entry) {
              return <Tag color={entry.day_kind === 'holiday' ? 'red' : 'blue'} className="m-0 max-w-full truncate">{entry.name}</Tag>;
            }
            return calendar.weekly_off_rules.some((rule) => coversDate(rule, date)) ? <Tag className="m-0">Weekly off</Tag> : null;
          }}
        />
      </Card>
      <Modal open={ending !== null} title={ending ? `End the ${weekdays[ending.weekday]} weekly off` : ''} okText="End rule" okButtonProps={{ disabled: endDate === null }} onOk={endRule} onCancel={() => setEnding(null)}>
        <p className="mb-2 text-sm text-stone-600">A weekly-off rule can only be ended earlier. Add a new rule to extend it.</p>
        <DatePicker value={endDate} onChange={setEndDate} placeholder="Last weekly-off date" />
      </Modal>
      <ImpactConfirmModal
        open={pending !== null}
        message={pending?.message ?? ''}
        impact={pending?.impact ?? []}
        employeeLabel={(id) => pending?.impact.find((row) => row.employee_id === id)?.employee_code ?? id}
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
