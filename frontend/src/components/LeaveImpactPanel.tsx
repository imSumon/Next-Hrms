import { useCallback, useEffect, useState } from 'react';
import { Alert, Button, Card, Input, Modal, Space, Table, Tag } from 'antd';
import { attendanceMessages, fetchLeaveImpacts, resolveLeaveImpact, type LeaveImpactRow } from '../lib/attendanceWorkflowApi';

type Outcome = 'keep-correction' | 'supersede-correction';

const outcomeLabels: Record<Outcome, string> = {
  'keep-correction': 'Keep Correction',
  'supersede-correction': 'Supersede Correction',
};

/**
 * Days whose result predates a leave approval or cancellation. Recalculating
 * the day resolves them; a day held by an approved correction needs an
 * authorized Keep or Supersede decision with a reason.
 */
export function LeaveImpactPanel({ refreshKey }: { refreshKey: string }) {
  const [impacts, setImpacts] = useState<LeaveImpactRow[]>([]);
  const [canResolve, setCanResolve] = useState(false);
  const [message, setMessage] = useState<{ type: 'success' | 'error'; text: string } | null>(null);
  const [deciding, setDeciding] = useState<{ impact: LeaveImpactRow; outcome: Outcome } | null>(null);
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);

  const load = useCallback(async (signal?: AbortSignal) => {
    const result = await fetchLeaveImpacts(signal);
    if (result.status === 'aborted') {
      return;
    }
    if (result.status !== 'ok') {
      setMessage({ type: 'error', text: result.status === 'unauthenticated' ? attendanceMessages.unauthenticated : result.message });
      return;
    }
    setImpacts(result.body.impacts);
    setCanResolve(result.body.can_resolve_conflicts);
  }, []);

  useEffect(() => {
    const controller = new AbortController();
    void load(controller.signal);
    return () => controller.abort();
  }, [load, refreshKey]);

  async function decide() {
    if (deciding === null) {
      return;
    }
    setBusy(true);
    const result = await resolveLeaveImpact(deciding.impact.id, deciding.outcome, reason);
    setBusy(false);
    if (result.status !== 'ok') {
      setMessage({ type: 'error', text: result.status === 'unauthenticated' ? attendanceMessages.unauthenticated : result.message });
      return;
    }
    setMessage({ type: 'success', text: `${outcomeLabels[deciding.outcome]} was recorded for ${deciding.impact.work_date}.` });
    setDeciding(null);
    setReason('');
    await load();
  }

  if (impacts.length === 0 && message === null) {
    return null;
  }

  return (
    <Card title={`Leave changes waiting for attendance (${impacts.length})`}>
      <p className="mb-3 text-sm text-stone-600">These days were calculated before a leave approval or cancellation. Preview and recalculate them below. A day held by an approved correction is never overwritten: keep the correction or supersede it with the leave result. Unresolved days block period finalization.</p>
      {message ? <Alert className="mb-3" type={message.type} showIcon closable message={message.text} onClose={() => setMessage(null)} /> : null}
      <Table
        size="small"
        rowKey="id"
        dataSource={impacts}
        pagination={{ pageSize: 25, hideOnSinglePage: true }}
        columns={[
          { title: 'Employee', key: 'employee', render: (_, row: LeaveImpactRow) => `${row.employee_code ?? row.employee_id} ${row.employee_name ?? ''}`.trim() },
          { title: 'Date', dataIndex: 'work_date' },
          { title: 'Leave', key: 'leave', render: (_, row: LeaveImpactRow) => `${row.leave_type_name ?? 'Leave'} ${row.source === 'leave_cancelled' ? 'cancelled' : 'approved'}` },
          {
            title: 'Needs',
            key: 'needs',
            render: (_, row: LeaveImpactRow) => (row.blocked_by_correction ? <Tag color="red">Correction decision</Tag> : <Tag color="orange">Recalculation</Tag>),
          },
          {
            title: 'Action',
            key: 'action',
            render: (_, row: LeaveImpactRow) => (row.blocked_by_correction && canResolve ? (
              <Space>
                <Button size="small" onClick={() => setDeciding({ impact: row, outcome: 'keep-correction' })}>Keep Correction</Button>
                <Button size="small" danger onClick={() => setDeciding({ impact: row, outcome: 'supersede-correction' })}>Supersede Correction</Button>
              </Space>
            ) : row.blocked_by_correction ? <span className="text-xs text-stone-500">Needs the resolve_attendance_leave_conflict grant</span> : null),
          },
        ]}
      />
      <Modal
        open={deciding !== null}
        title={deciding ? `${outcomeLabels[deciding.outcome]} for ${deciding.impact.work_date}` : ''}
        okText={deciding ? outcomeLabels[deciding.outcome] : 'Confirm'}
        okButtonProps={{ disabled: reason.trim() === '', loading: busy, danger: deciding?.outcome === 'supersede-correction' }}
        onOk={() => void decide()}
        onCancel={() => { setDeciding(null); setReason(''); }}
      >
        <p className="mb-2 text-sm text-stone-600">
          {deciding?.outcome === 'supersede-correction'
            ? 'A new result applying the current leave state replaces the correction as the current result. The correction stays in the day history.'
            : 'The correction stays the current result and the leave change is not applied to this day.'}
        </p>
        <Input.TextArea rows={3} maxLength={1000} value={reason} onChange={(event) => setReason(event.target.value)} placeholder="Reason (required, kept in the audit trail)" />
      </Modal>
    </Card>
  );
}
