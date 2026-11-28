import { useMemo, useState } from 'react';
import { Alert, Button, Card, DatePicker, Input, Modal, Select, Space, Statistic, Table, Tag } from 'antd';
import type { Dayjs } from 'dayjs';
import { LeaveImpactPanel } from '../components/LeaveImpactPanel';
import { ShiftRosterLayout } from '../components/ShiftRosterLayout';
import {
  previewRecalculation,
  resultMessage,
  runRecalculation,
  type RecalculationDay,
  type RecalculationPreview,
  type RecalculationRun,
  type RecalculationValues,
} from '../lib/rosterApi';

const outcomeTags: Record<RecalculationDay['outcome'], { color: string; label: string }> = {
  change: { color: 'orange', label: 'Will change' },
  unchanged: { color: 'default', label: 'Unchanged' },
  blocked: { color: 'red', label: 'Blocked' },
  error: { color: 'volcano', label: 'Cannot calculate' },
};

export function RealSessionAttendanceRecalculationPage() {
  return (
    <ShiftRosterLayout title="Attendance Recalculation">
      <RecalculationWorkspace />
    </ShiftRosterLayout>
  );
}

function describe(values: RecalculationValues | null): string {
  if (values === null) {
    return '—';
  }
  const parts = [values.status_code ?? 'no status'];
  if (values.day_kind) {
    parts.push(values.day_kind.replace('_', ' '));
  }
  if (values.leave_portion) {
    parts.push(values.leave_portion === 'full' ? 'full-day leave' : values.leave_portion === 'combined' ? 'two half-day leaves' : `${values.leave_portion.replace('_', ' ')} leave`);
  }
  if (values.incomplete) {
    parts.push('incomplete');
  }
  if (values.late_seconds) {
    parts.push(`late ${Math.round(values.late_seconds / 60)} min`);
  }
  if (values.early_seconds) {
    parts.push(`early ${Math.round(values.early_seconds / 60)} min`);
  }
  return parts.join(' · ');
}

function RecalculationWorkspace() {
  const [range, setRange] = useState<[Dayjs, Dayjs] | null>(null);
  const [employeeIds, setEmployeeIds] = useState<string[]>([]);
  const [employees, setEmployees] = useState<Map<string, string>>(new Map());
  const [preview, setPreview] = useState<RecalculationPreview | null>(null);
  const [run, setRun] = useState<RecalculationRun | null>(null);
  const [notice, setNotice] = useState<{ type: 'success' | 'warning' | 'error'; text: string } | null>(null);
  const [confirming, setConfirming] = useState(false);
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);

  const labels = useMemo(() => {
    const map = new Map(employees);
    preview?.days.forEach((day) => map.set(day.employee_id, `${day.employee_code ?? day.employee_id} ${day.display_name ?? ''}`.trim()));
    return map;
  }, [employees, preview]);

  function remember(next: RecalculationPreview) {
    setPreview(next);
    setEmployees((current) => {
      const map = new Map(current);
      next.days.forEach((day) => map.set(day.employee_id, `${day.employee_code ?? day.employee_id} ${day.display_name ?? ''}`.trim()));
      return map;
    });
  }

  async function loadPreview() {
    if (range === null) {
      return;
    }
    setBusy(true);
    setRun(null);
    const result = await previewRecalculation(range[0].format('YYYY-MM-DD'), range[1].format('YYYY-MM-DD'), employeeIds);
    setBusy(false);
    if (result.status !== 'ok') {
      setPreview(null);
      setNotice({ type: 'error', text: resultMessage(result) });
      return;
    }
    setNotice(null);
    remember(result.body);
  }

  async function execute() {
    if (preview === null) {
      return;
    }
    setBusy(true);
    const selection = preview.employee_ids ?? [];
    const result = await runRecalculation(preview.from, preview.to, selection, preview.preview_token, reason);
    setBusy(false);
    setConfirming(false);
    if (result.status === 'stale') {
      remember(result.preview as RecalculationPreview);
      setNotice({ type: 'warning', text: `${result.message} Nothing was recalculated.` });
      return;
    }
    if (result.status !== 'ok') {
      setNotice({ type: 'error', text: resultMessage(result) });
      return;
    }
    setReason('');
    setRun(result.body);
    const { recalculated, skipped, blocked, failed } = result.body.counts;
    setNotice({ type: failed > 0 ? 'warning' : 'success', text: `${recalculated} day(s) recalculated, ${skipped} unchanged, ${blocked} blocked, ${failed} failed.${failed > 0 ? ' Fix the failed days and preview again to retry.' : ''}` });
    const refreshed = await previewRecalculation(preview.from, preview.to, selection);
    if (refreshed.status === 'ok') {
      remember(refreshed.body);
    }
  }

  return (
    <Space direction="vertical" size="large" className="w-full">
      <Alert
        type="info"
        showIcon
        message="Recalculate existing attendance results after shift, roster or calendar changes."
        description="Preview first; nothing changes until you confirm with a reason. Finalized periods, approved corrections and days with pending corrections or missing-punch requests are never recalculated. Raw punches and earlier result versions are kept."
      />
      {notice ? <Alert type={notice.type} showIcon closable message={notice.text} onClose={() => setNotice(null)} /> : null}
      <LeaveImpactPanel refreshKey={run?.operation_id ?? ''} />
      <Card>
        <Space wrap size="large" align="end">
          <div>
            <p className="mb-1 text-xs font-semibold text-stone-500">Dates (up to 31 days)</p>
            <DatePicker.RangePicker value={range} onChange={(value) => setRange(value && value[0] && value[1] ? [value[0], value[1]] : null)} />
          </div>
          <div>
            <p className="mb-1 text-xs font-semibold text-stone-500">Employees</p>
            <Select
              mode="multiple"
              allowClear
              className="min-w-72"
              placeholder="All employees with results"
              value={employeeIds}
              onChange={setEmployeeIds}
              options={Array.from(employees.entries()).map(([value, label]) => ({ value, label }))}
              optionFilterProp="label"
            />
          </div>
          <Button onClick={() => void loadPreview()} disabled={range === null} loading={busy}>Preview</Button>
          <Button type="primary" disabled={preview === null || preview.totals.change === 0} onClick={() => setConfirming(true)}>Recalculate {preview?.totals.change ?? 0} day(s)</Button>
        </Space>
      </Card>
      {preview ? (
        <Card title={`Preview ${preview.from} to ${preview.to}`}>
          <Space wrap size="large" className="mb-4">
            <Statistic title="Selected" value={preview.totals.selected} />
            <Statistic title="Will change" value={preview.totals.change} />
            <Statistic title="Unchanged" value={preview.totals.unchanged} />
            <Statistic title="Blocked" value={preview.totals.blocked} />
            <Statistic title="Cannot calculate" value={preview.totals.error} />
          </Space>
          <Table
            size="small"
            rowKey={(day) => `${day.employee_id}-${day.work_date}`}
            dataSource={preview.days}
            pagination={{ pageSize: 25, hideOnSinglePage: true }}
            locale={{ emptyText: 'No calculated days match this selection.' }}
            columns={[
              { title: 'Employee', key: 'employee', render: (_, day: RecalculationDay) => labels.get(day.employee_id) ?? day.employee_id },
              { title: 'Date', dataIndex: 'work_date' },
              { title: 'Current', key: 'current', render: (_, day: RecalculationDay) => `${describe(day.current)}${day.current?.generation_kind === 'correction' ? ' (correction)' : ''}` },
              { title: 'Proposed', key: 'proposed', render: (_, day: RecalculationDay) => describe(day.proposed) },
              {
                title: 'Outcome',
                dataIndex: 'outcome',
                filters: Object.entries(outcomeTags).map(([value, tag]) => ({ text: tag.label, value })),
                onFilter: (value, day: RecalculationDay) => day.outcome === value,
                render: (value: RecalculationDay['outcome']) => <Tag color={outcomeTags[value].color}>{outcomeTags[value].label}</Tag>,
              },
              { title: 'Reasons', dataIndex: 'reasons', render: (reasons: string[]) => reasons.join(' ') },
            ]}
          />
        </Card>
      ) : null}
      {run && run.failed.length > 0 ? (
        <Card title="Failed days">
          <Table
            size="small"
            rowKey={(row) => `${row.employee_id}-${row.work_date}`}
            pagination={false}
            dataSource={run.failed}
            columns={[
              { title: 'Employee', dataIndex: 'employee_id', render: (value: string) => labels.get(value) ?? value },
              { title: 'Date', dataIndex: 'work_date' },
              { title: 'Reason', dataIndex: 'reasons', render: (reasons: string[]) => reasons.join(' ') },
            ]}
          />
        </Card>
      ) : null}
      <Modal
        open={confirming}
        title={`Recalculate ${preview?.totals.change ?? 0} day(s)`}
        okText="Recalculate"
        okButtonProps={{ disabled: reason.trim() === '', loading: busy }}
        onOk={() => void execute()}
        onCancel={() => setConfirming(false)}
      >
        <p className="mb-2 text-sm text-stone-600">Each changed day gets a new result version; the previous version stays in its history. If attendance changed since this preview, nothing is recalculated and a refreshed preview is shown.</p>
        <Input.TextArea rows={3} maxLength={500} value={reason} onChange={(event) => setReason(event.target.value)} placeholder="Reason, for example: holiday added on 16 December" />
      </Modal>
    </Space>
  );
}
