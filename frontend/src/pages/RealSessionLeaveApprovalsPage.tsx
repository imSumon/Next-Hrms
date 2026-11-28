import { useCallback, useEffect, useState } from 'react';
import { Alert, Button, Card, Drawer, Input, Modal, Segmented, Space, Table, Tag } from 'antd';
import { LeaveLayout } from '../components/LeaveLayout';
import { LeaveRequestDetailView } from '../components/LeaveRequestDetailView';
import { decideLeave, fetchApprovalQueue, fetchLeaveRequest, portionLabels, type DayPortion, type LeaveAccess, type LeaveRequestDetail, type LeaveRequestSummary } from '../lib/leaveApi';
import { resultMessage } from '../lib/rosterApi';

export function RealSessionLeaveApprovalsPage() {
  return (
    <LeaveLayout title="Leave Approvals">
      {(access) => (access.approver_levels.length > 0 ? <ApprovalWorkspace access={access} /> : <Alert type="warning" showIcon message="You hold no leave approver grant in this company." />)}
    </LeaveLayout>
  );
}

function ApprovalWorkspace({ access }: { access: LeaveAccess }) {
  const [level, setLevel] = useState<number | null>(null);
  const [queue, setQueue] = useState<LeaveRequestSummary[]>([]);
  const [notice, setNotice] = useState<{ type: 'success' | 'warning' | 'error'; text: string } | null>(null);
  const [detail, setDetail] = useState<LeaveRequestDetail | null>(null);
  const [deciding, setDeciding] = useState<'approved' | 'rejected' | null>(null);
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);

  const reload = useCallback(async () => {
    const result = await fetchApprovalQueue(level);
    if (result.status === 'ok') {
      setQueue(result.body.data);
    } else if (result.status !== 'aborted') {
      setNotice({ type: 'error', text: resultMessage(result) });
    }
  }, [level]);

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

  async function decide() {
    if (!detail || !deciding) {
      return;
    }
    setBusy(true);
    const result = await decideLeave(detail.id, deciding, note);
    setBusy(false);
    setDeciding(null);
    setNote('');
    if (result.status !== 'ok') {
      setNotice({ type: 'error', text: resultMessage(result) });
      await reload();
      return;
    }
    setDetail(result.body);
    const text = result.body.state === 'approved'
      ? `Approved. ${result.body.requested_days} day(s) were deducted from the confirmed balance.`
      : result.body.state === 'rejected'
        ? 'Rejected. The reserved days were released.'
        : `Level ${result.body.approved_levels} approved. The application now waits for level ${result.body.approved_levels + 1}.`;
    setNotice({ type: 'success', text });
    await reload();
  }

  const canAct = detail !== null && detail.state === 'pending' && access.approver_levels.includes(detail.approved_levels + 1);

  return (
    <Space direction="vertical" size="large" className="w-full">
      <Alert type="info" showIcon message={`Approval queue for ${access.company_name}`} description="Only applications of the active company are shown. You cannot approve an application you submitted or your own leave, and level 2 must be a different approver from level 1." />
      {notice ? <Alert type={notice.type} showIcon closable message={notice.text} onClose={() => setNotice(null)} /> : null}
      <Card
        title="Pending applications"
        extra={access.approver_levels.length > 1 ? (
          <Segmented value={level ?? 0} onChange={(value) => setLevel(Number(value) === 0 ? null : Number(value))} options={[{ label: 'All my levels', value: 0 }, ...access.approver_levels.map((item) => ({ label: `Level ${item}`, value: item }))]} />
        ) : <Tag>Level {access.approver_levels[0]}</Tag>}
      >
        <Table
          size="small"
          rowKey="id"
          dataSource={queue}
          pagination={{ pageSize: 20, hideOnSinglePage: true }}
          locale={{ emptyText: 'Nothing is waiting for your approval.' }}
          onRow={(row) => ({ onClick: () => void open(row.id), className: 'cursor-pointer' })}
          columns={[
            { title: 'Employee', key: 'employee', render: (_, row: LeaveRequestSummary) => `${row.employee_code ?? ''} ${row.employee_name ?? ''}` },
            { title: 'Leave type', dataIndex: 'leave_type_name' },
            { title: 'Dates', key: 'dates', render: (_, row: LeaveRequestSummary) => (row.start_date === row.end_date ? row.start_date : `${row.start_date} to ${row.end_date}`) },
            { title: 'Duration', dataIndex: 'day_portion', render: (value: DayPortion) => portionLabels[value] },
            { title: 'Days', dataIndex: 'requested_days' },
            { title: 'Waiting at', key: 'level', render: (_, row: LeaveRequestSummary) => <Tag color="gold">Level {row.approved_levels + 1} of {row.required_levels}</Tag> },
            { title: 'Submitted', key: 'channel', render: (_, row: LeaveRequestSummary) => (row.submission_channel === 'assisted' ? 'By HR' : 'By employee') },
          ]}
        />
      </Card>
      <Drawer
        open={detail !== null}
        width={640}
        title="Leave application"
        onClose={() => setDetail(null)}
        extra={canAct ? (
          <Space>
            <Button danger onClick={() => setDeciding('rejected')}>Reject</Button>
            <Button type="primary" onClick={() => setDeciding('approved')}>Approve level {detail.approved_levels + 1}</Button>
          </Space>
        ) : null}
      >
        {detail ? <LeaveRequestDetailView request={detail} /> : null}
      </Drawer>
      <Modal
        open={deciding !== null}
        title={deciding === 'approved' ? 'Approve application' : 'Reject application'}
        okText={deciding === 'approved' ? 'Approve' : 'Reject'}
        okButtonProps={{ danger: deciding === 'rejected', disabled: note.trim() === '', loading: busy }}
        onOk={() => void decide()}
        onCancel={() => setDeciding(null)}
      >
        <p className="mb-2 text-sm text-stone-600">{deciding === 'approved' && detail && detail.approved_levels + 1 === detail.required_levels ? 'This is the final approval. The days are deducted from the confirmed balance.' : deciding === 'approved' ? 'The application moves to the next approval level.' : 'The application is closed and its reserved days are released.'}</p>
        <Input.TextArea rows={3} value={note} onChange={(event) => setNote(event.target.value)} placeholder="A note is required" />
      </Modal>
    </Space>
  );
}
