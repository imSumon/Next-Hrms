import { useMemo, useState } from 'react';
import { Alert, Button, Card, DatePicker, Input, Modal, Select, Space, Statistic, Table, Tag } from 'antd';
import type { Dayjs } from 'dayjs';
import { ShiftRosterLayout } from '../components/ShiftRosterLayout';
import { previewBatch, resultMessage, runBatch, type BatchDay, type BatchPreview, type BatchRun, type RecalculationValues } from '../lib/rosterApi';

const outcomeTags: Record<BatchDay['outcome'], { color: string; label: string }> = {
  ready: { color: 'green', label: 'Ready' },
  blocked: { color: 'red', label: 'Blocked' },
  error: { color: 'volcano', label: 'Cannot calculate' },
};

export function RealSessionAttendanceBatchPage() {
  return (
    <ShiftRosterLayout title="Attendance Processing">
      <BatchWorkspace />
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
  if (values.incomplete) {
    parts.push('incomplete');
  }
  if (values.late_seconds) {
    parts.push(`late ${Math.round(values.late_seconds / 60)} min`);
  }
  return parts.join(' · ');
}

function label(day: { employee_code: string | null; display_name: string | null; employee_id: string }): string {
  return `${day.employee_code ?? day.employee_id} ${day.display_name ?? ''}`.trim();
}

function BatchWorkspace() {
  const [range, setRange] = useState<[Dayjs, Dayjs] | null>(null);
  const [employeeIds, setEmployeeIds] = useState<string[]>([]);
  const [employees, setEmployees] = useState<Map<string, string>>(new Map());
  const [preview, setPreview] = useState<BatchPreview | null>(null);
  const [run, setRun] = useState<BatchRun | null>(null);
  const [notice, setNotice] = useState<{ type: 'success' | 'warning' | 'error'; text: string } | null>(null);
  const [confirming, setConfirming] = useState(false);
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);

  const labels = useMemo(() => {
    const map = new Map(employees);
    preview?.days.forEach((day) => map.set(day.employee_id, label(day)));
    return map;
  }, [employees, preview]);

  function remember(next: BatchPreview) {
    setPreview(next);
    setEmployees((current) => {
      const map = new Map(current);
      next.days.forEach((day) => map.set(day.employee_id, label(day)));
      return map;
    });
  }

  async function loadPreview() {
    if (range === null) {
      return;
    }
    setBusy(true);
    setRun(null);
    const result = await previewBatch(range[0].format('YYYY-MM-DD'), range[1].format('YYYY-MM-DD'), employeeIds);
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
    const result = await runBatch(preview.from, preview.to, selection, preview.preview_token, reason);
    setBusy(false);
    setConfirming(false);
    if (result.status === 'stale') {
      remember(result.preview as BatchPreview);
      setNotice({ type: 'warning', text: `${result.message} Nothing was processed.` });
      return;
    }
    if (result.status !== 'ok') {
      setNotice({ type: 'error', text: resultMessage(result) });
      return;
    }
    setReason('');
    setRun(result.body);
    const { processed, skipped, blocked, failed } = result.body.counts;
    setNotice({ type: failed > 0 ? 'warning' : 'success', text: `${processed} day(s) processed, ${skipped} already calculated, ${blocked} blocked, ${failed} failed.${failed > 0 ? ' Fix the failed days and preview again to retry.' : ''}` });
    const refreshed = await previewBatch(preview.from, preview.to, selection);
    if (refreshed.status === 'ok') {
      remember(refreshed.body);
    }
  }

  return (
    <Space direction="vertical" size="large" className="w-full">
      <Alert
        type="info"
        showIcon
        message="Calculate attendance for scheduled employee-days that have no result yet."
        description="Days come from each employee's shift assignment, published roster and the company calendar. Existing results are never changed; use Attendance Recalculation for those. Finalized periods are never processed. Nothing is written until you confirm with a reason."
      />
      {notice ? <Alert type={notice.type} showIcon closable message={notice.text} onClose={() => setNotice(null)} /> : null}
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
              placeholder="All scheduled employees"
              value={employeeIds}
              onChange={setEmployeeIds}
              options={Array.from(employees.entries()).map(([value, text]) => ({ value, label: text }))}
              optionFilterProp="label"
            />
          </div>
          <Button onClick={() => void loadPreview()} disabled={range === null} loading={busy}>Preview</Button>
          <Button type="primary" disabled={preview === null || preview.totals.ready === 0} onClick={() => setConfirming(true)}>Process {preview?.totals.ready ?? 0} day(s)</Button>
        </Space>
      </Card>
      {preview ? (
        <Card title={`Preview ${preview.from} to ${preview.to}`}>
          <Space wrap size="large" className="mb-4">
            <Statistic title="Scheduled" value={preview.totals.expected} />
            <Statistic title="Ready" value={preview.totals.ready} />
            <Statistic title="Already calculated" value={preview.totals.already_calculated} />
            <Statistic title="Blocked" value={preview.totals.blocked} />
            <Statistic title="Cannot calculate" value={preview.totals.error} />
          </Space>
          <Table
            size="small"
            rowKey={(day) => `${day.employee_id}-${day.work_date}`}
            dataSource={preview.days}
            pagination={{ pageSize: 25, hideOnSinglePage: true }}
            locale={{ emptyText: 'Every scheduled day in this selection is already calculated.' }}
            columns={[
              { title: 'Employee', key: 'employee', render: (_, day: BatchDay) => labels.get(day.employee_id) ?? day.employee_id },
              { title: 'Date', dataIndex: 'work_date' },
              { title: 'Proposed result', key: 'proposed', render: (_, day: BatchDay) => describe(day.proposed) },
              {
                title: 'Outcome',
                dataIndex: 'outcome',
                filters: Object.entries(outcomeTags).map(([value, tag]) => ({ text: tag.label, value })),
                onFilter: (value, day: BatchDay) => day.outcome === value,
                render: (value: BatchDay['outcome']) => <Tag color={outcomeTags[value].color}>{outcomeTags[value].label}</Tag>,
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
        title={`Process ${preview?.totals.ready ?? 0} day(s)`}
        okText="Process"
        okButtonProps={{ disabled: reason.trim() === '', loading: busy }}
        onOk={() => void execute()}
        onCancel={() => setConfirming(false)}
      >
        <p className="mb-2 text-sm text-stone-600">Each ready day gets its first result. If attendance changed since this preview, nothing is processed and a refreshed preview is shown.</p>
        <Input.TextArea rows={3} maxLength={500} value={reason} onChange={(event) => setReason(event.target.value)} placeholder="Reason, for example: September attendance processing" />
      </Modal>
    </Space>
  );
}
