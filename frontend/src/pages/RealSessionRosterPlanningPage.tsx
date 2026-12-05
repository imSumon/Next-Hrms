import { useCallback, useEffect, useMemo, useState } from 'react';
import { Alert, Button, Card, DatePicker, Form, Input, Modal, Popconfirm, Radio, Select, Space, Statistic, Table, Tag, Tooltip } from 'antd';
import dayjs, { type Dayjs } from 'dayjs';
import { ImpactConfirmModal } from '../components/ImpactConfirmModal';
import { ShiftRosterLayout } from '../components/ShiftRosterLayout';
import {
  discardRosterEntry,
  fetchRosterMonth,
  fetchRosterOptions,
  lockRosterMonth,
  publishRosterEntries,
  reopenRosterMonth,
  resultMessage,
  saveRosterDrafts,
  type ImpactRow,
  type RosterEntry,
  type RosterMonthView,
  type RosterOptions,
  type RosterResult,
} from '../lib/rosterApi';

const stateColors: Record<RosterEntry['roster_state'], string> = { draft: 'orange', published: 'green', imported: 'blue' };

export function RealSessionRosterPlanningPage() {
  return (
    <ShiftRosterLayout title="Monthly Roster Planning" info="Plans the active company's roster. New entries are always drafts. Drafts never affect attendance or employee self-service. Publishing is a schedule publication, not attendance or payroll approval. Imported legacy entries are kept unchanged.">
      <RosterWorkspace />
    </ShiftRosterLayout>
  );
}

function RosterWorkspace() {
  const [month, setMonth] = useState(dayjs().format('YYYY-MM'));
  const [departmentId, setDepartmentId] = useState<string | null>(null);
  const [page, setPage] = useState(1);
  const [options, setOptions] = useState<RosterResult<RosterOptions> | null>(null);
  const [view, setView] = useState<RosterResult<RosterMonthView> | null>(null);
  const [selected, setSelected] = useState<string[]>([]);
  const [notice, setNotice] = useState<{ type: 'success' | 'warning' | 'error'; text: string } | null>(null);
  const [pending, setPending] = useState<{ message: string; impact: ImpactRow[]; retry: () => Promise<void> } | null>(null);
  const [reopening, setReopening] = useState(false);
  const [reason, setReason] = useState('');
  const [form] = Form.useForm<{ range: [Dayjs, Dayjs]; kind: 'shift' | 'off'; shift_id?: string }>();
  const kind = Form.useWatch('kind', form) ?? 'shift';

  const reload = useCallback(async () => {
    const result = await fetchRosterMonth(month, departmentId, page);
    if (result.status !== 'aborted') {
      setView(result);
    }
  }, [month, departmentId, page]);

  useEffect(() => {
    const controller = new AbortController();
    fetchRosterOptions(controller.signal).then((result) => {
      if (result.status !== 'aborted') {
        setOptions(result);
      }
    });
    return () => controller.abort();
  }, []);

  useEffect(() => {
    void reload();
  }, [reload]);

  const labels = useMemo(() => {
    const map = new Map<string, string>();
    if (view?.status === 'ok') {
      view.body.employees.data.forEach((row) => map.set(row.id, `${row.employee_code} ${row.display_name}`));
    }
    return map;
  }, [view]);

  if (options === null || view === null) {
    return <p className="text-stone-600">Loading the roster.</p>;
  }
  if (options.status !== 'ok') {
    return <Alert type="error" showIcon message={resultMessage(options)} />;
  }
  if (view.status !== 'ok') {
    return <Alert type="error" showIcon message={resultMessage(view)} />;
  }
  const roster = view.body;
  const locked = roster.lock_state === 'locked';
  const draftIds = roster.employees.data.flatMap((row) => Object.values(row.entries).filter((entry) => entry.roster_state === 'draft').map((entry) => entry.id));

  async function saveDrafts(values: { range: [Dayjs, Dayjs]; kind: 'shift' | 'off'; shift_id?: string }) {
    const [from, to] = values.range;
    const entries: Array<{ employee_id: string; work_date: string; kind: 'shift' | 'off'; shift_id?: string | null }> = [];
    for (let day = from.startOf('day'); !day.isAfter(to, 'day'); day = day.add(1, 'day')) {
      selected.forEach((employeeId) => entries.push({ employee_id: employeeId, work_date: day.format('YYYY-MM-DD'), kind: values.kind, shift_id: values.kind === 'shift' ? values.shift_id ?? null : null }));
    }
    const result = await saveRosterDrafts(entries);
    if (result.status !== 'ok') {
      setNotice({ type: 'error', text: resultMessage(result) });
      return;
    }
    const skipped = result.body.skipped.map((row) => `${labels.get(row.employee_id) ?? row.employee_id} ${row.work_date}: ${row.reason}`);
    setNotice({ type: skipped.length > 0 ? 'warning' : 'success', text: `${result.body.saved.length} draft entr${result.body.saved.length === 1 ? 'y' : 'ies'} saved.${skipped.length > 0 ? ` Skipped — ${skipped.join(' ')}` : ''}` });
    await reload();
  }

  async function publish(ids: string[], confirmImpact = false): Promise<void> {
    const result = await publishRosterEntries(ids, confirmImpact);
    if (result.status === 'impact') {
      setPending({ message: result.message, impact: result.impact, retry: () => publish(ids, true) });
      return;
    }
    if (result.status !== 'ok') {
      setNotice({ type: 'error', text: resultMessage(result) });
      return;
    }
    const skipped = result.body.skipped.map((row) => row.reason);
    setNotice({ type: skipped.length > 0 ? 'warning' : 'success', text: `${result.body.published.length} entr${result.body.published.length === 1 ? 'y' : 'ies'} published.${skipped.length > 0 ? ` ${skipped.length} not published: ${Array.from(new Set(skipped)).join(' ')}` : ''}${result.body.impact.length > 0 ? ` ${result.body.impact.length} calculated day(s) need explicit recalculation.` : ''}` });
    await reload();
  }

  async function toggleLock() {
    const result = locked ? await reopenRosterMonth(month, reason) : await lockRosterMonth(month);
    setNotice(result.status === 'ok' ? { type: 'success', text: `The roster for ${month} is now ${result.body.lock_state}.` } : { type: 'error', text: resultMessage(result) });
    setReopening(false);
    setReason('');
    await reload();
  }

  const dayColumns = roster.days.map((date) => ({
    title: <span className="text-xs">{dayjs(date).format('D')}<br />{dayjs(date).format('dd')}</span>,
    key: date,
    width: 56,
    align: 'center' as const,
    render: (_: unknown, row: RosterMonthView['employees']['data'][number]) => {
      const entry = row.entries[date];
      if (!entry) {
        return <span className="text-stone-300">·</span>;
      }
      const label = entry.kind === 'off' ? 'OFF' : (entry.shift_name ?? '').slice(0, 3).toUpperCase();
      // ATT-FIX-03-F1 (D-H8-02): read-only flag; the entry is kept, attendance does not count the day.
      const outside = entry.outside_employment === true;
      return (
        <Tooltip title={`${entry.kind === 'off' ? 'Day off' : entry.shift_name ?? 'Shift'} — ${entry.roster_state}${outside ? ' — outside employment: not counted by attendance' : ''}`}>
          {entry.roster_state === 'draft' && !locked ? (
            <Popconfirm title="Discard this draft?" onConfirm={async () => { const result = await discardRosterEntry(entry.id); setNotice(result.status === 'ok' ? { type: 'success', text: 'Draft discarded.' } : { type: 'error', text: resultMessage(result) }); await reload(); }}>
              <Tag color={stateColors[entry.roster_state]} className="m-0 cursor-pointer">{label}</Tag>
            </Popconfirm>
          ) : (
            <Tag color={outside ? 'red' : stateColors[entry.roster_state]} className="m-0">{outside ? `${label}!` : label}</Tag>
          )}
        </Tooltip>
      );
    },
  }));

  return (
    <Space direction="vertical" size="large" className="w-full">
      {notice ? <Alert type={notice.type} showIcon closable message={notice.text} onClose={() => setNotice(null)} /> : null}
      {(() => {
        // ATT-FIX-03-F1 (D-H8-02): read-only summary of entries on this page outside employment.
        const flagged = roster.employees.data.flatMap((row) => Object.values(row.entries).filter((entry) => entry.outside_employment === true).map((entry) => `${row.employee_code} ${entry.work_date} (${entry.roster_state})`));
        return flagged.length > 0 ? (
          <Alert type="warning" showIcon message={`${flagged.length} roster entr${flagged.length === 1 ? 'y is' : 'ies are'} outside employment (marked red with "!")`} description={`${flagged.slice(0, 10).join('; ')}${flagged.length > 10 ? `; and ${flagged.length - 10} more` : ''}. Entries are kept unchanged; attendance does not count these days. Drafts can be discarded; published entries stay as history (amendment is a later phase).`} />
        ) : null;
      })()}
      <Card>
        <Space wrap size="large" align="end">
          <div>
            <p className="mb-1 text-xs font-semibold text-stone-500">Month</p>
            <DatePicker picker="month" allowClear={false} value={dayjs(`${month}-01`)} onChange={(value) => { if (value) { setMonth(value.format('YYYY-MM')); setPage(1); setSelected([]); } }} />
          </div>
          <div>
            <p className="mb-1 text-xs font-semibold text-stone-500">Department</p>
            <Select allowClear placeholder="All departments" className="min-w-52" value={departmentId ?? undefined} options={options.body.departments.map((department) => ({ value: department.id, label: department.name }))} onChange={(value) => { setDepartmentId(value ?? null); setPage(1); setSelected([]); }} />
          </div>
          <Statistic title="Drafts" value={roster.totals.drafts} />
          <Statistic title="Published" value={roster.totals.published} />
          <Statistic title="Imported" value={roster.totals.imported} />
          <Tag color={locked ? 'red' : 'default'} className="text-sm">{locked ? 'Locked' : 'Open'}</Tag>
          <Button type="primary" disabled={locked || draftIds.length === 0} onClick={() => void publish(draftIds)}>Publish {draftIds.length} draft(s) in view</Button>
          {locked ? <Button onClick={() => setReopening(true)}>Reopen month</Button> : <Button danger onClick={() => void toggleLock()}>Lock month</Button>}
        </Space>
      </Card>
      <Card title={`Add draft entries for ${selected.length} selected employee(s)`}>
        <Form form={form} layout="inline" initialValues={{ kind: 'shift' }} onFinish={(values) => void saveDrafts(values)} disabled={locked}>
          <Form.Item name="range" label="Dates" rules={[{ required: true, message: 'Choose the dates.' }]}>
            <DatePicker.RangePicker />
          </Form.Item>
          <Form.Item name="kind" label="Entry">
            <Radio.Group options={[{ value: 'shift', label: 'Shift' }, { value: 'off', label: 'Day off' }]} optionType="button" />
          </Form.Item>
          {kind === 'shift' ? (
            <Form.Item name="shift_id" label="Shift" rules={[{ required: true, message: 'Choose a shift.' }]}>
              <Select className="min-w-48" options={options.body.shifts.map((shift) => ({ value: shift.id, label: shift.name }))} />
            </Form.Item>
          ) : null}
          <Button type="primary" htmlType="submit" disabled={selected.length === 0 || locked}>Save drafts</Button>
        </Form>
      </Card>
      <Card title={`Employee-wise roster — ${month}`} styles={{ body: { padding: 0 } }}>
        <Table
          size="small"
          rowKey="id"
          scroll={{ x: 'max-content' }}
          dataSource={roster.employees.data}
          rowSelection={{ selectedRowKeys: selected, onChange: (keys) => setSelected(keys as string[]), preserveSelectedRowKeys: true }}
          pagination={{ current: roster.employees.current_page, total: roster.employees.total, pageSize: roster.employees.per_page, showSizeChanger: false, onChange: setPage }}
          columns={[
            { title: 'Employee', key: 'employee', fixed: 'left', width: 200, render: (_, row) => <span><strong>{row.employee_code}</strong> {row.display_name}<br /><span className="text-xs text-stone-500">{row.department_name ?? 'No department'}{row.assignments[0]?.shift_name ? ` · ${row.assignments[0].shift_name}` : ''}</span></span> },
            ...dayColumns,
          ]}
        />
      </Card>
      <Modal open={reopening} title={`Reopen ${month}`} okText="Reopen" okButtonProps={{ disabled: reason.trim() === '' }} onOk={() => void toggleLock()} onCancel={() => setReopening(false)}>
        <p className="mb-2 text-sm text-stone-600">Reopening is recorded with your name and reason. Dates in finalized attendance periods stay protected.</p>
        <Input.TextArea rows={3} value={reason} onChange={(event) => setReason(event.target.value)} placeholder="Reason for reopening" />
      </Modal>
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
