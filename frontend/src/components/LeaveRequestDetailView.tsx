import { Alert, Descriptions, List, Steps, Table, Tag } from 'antd';
import { Link } from 'react-router-dom';
import { portionLabels, stateColors, type AttendanceImpact, type LeaveRequestDetail } from '../lib/leaveApi';

const cancellationColors: Record<string, string> = { pending: 'gold', approved: 'purple', rejected: 'red', withdrawn: 'default' };

/**
 * Calculated attendance days touched by a cancellation. They are flagged for
 * controlled recalculation; nothing is recalculated automatically.
 */
export function AttendanceImpactNotice({ impact, reviewed }: { impact: AttendanceImpact; reviewed: boolean }) {
  if (impact.length === 0) {
    return <p className="text-xs text-stone-500">No calculated attendance result is affected.</p>;
  }
  return (
    <Alert
      type="warning"
      showIcon
      message={`Attendance impact: ${impact.length} calculated day(s) ${reviewed ? 'pending review' : 'would be affected'}`}
      description={<span>{impact.map((row) => row.work_date).join(', ')}. These results are not recalculated automatically. Review them in <Link to="/session/attendance/recalculation">Attendance Recalculation</Link>.</span>}
    />
  );
}

const kindLabels: Record<string, string> = { working: 'Working day', holiday: 'Holiday', weekly_off: 'Weekly off', roster_off: 'Roster day off' };

/**
 * Application details, approval progress and the chargeable-day snapshot.
 */
export function LeaveRequestDetailView({ request }: { request: LeaveRequestDetail }) {
  const levels = Array.from({ length: request.required_levels }, (_, index) => index + 1);
  const closedAsWithdrawn = request.state === 'withdrawn';
  const releasedDays = request.state === 'cancelled';
  const days = Object.values(request.days.reduce<Record<string, { leave_date: string; day_kind: string; amount: number; slots: string[] }>>((carry, day) => {
    const row = carry[day.leave_date] ?? { leave_date: day.leave_date, day_kind: day.day_kind, amount: 0, slots: [] };
    row.amount += Number(day.amount);
    row.slots.push(day.slot === 'first_half' ? 'First half' : 'Second half');
    carry[day.leave_date] = row;
    return carry;
  }, {}));

  return (
    <div className="space-y-5">
      <Descriptions size="small" column={1} bordered>
        <Descriptions.Item label="Employee">{request.employee_code} {request.employee_name}</Descriptions.Item>
        <Descriptions.Item label="Leave type">{request.leave_type_name}</Descriptions.Item>
        <Descriptions.Item label="Dates">{request.start_date === request.end_date ? request.start_date : `${request.start_date} to ${request.end_date}`} · {portionLabels[request.day_portion]}</Descriptions.Item>
        <Descriptions.Item label="Chargeable days">{request.requested_days}</Descriptions.Item>
        <Descriptions.Item label="Status"><Tag color={stateColors[request.state]}>{request.state}</Tag></Descriptions.Item>
        <Descriptions.Item label="Reason">{request.reason}</Descriptions.Item>
        <Descriptions.Item label="Submitted">{request.submission_channel === 'assisted' ? `By HR (${request.submitted_by_name ?? request.submitted_by_user_id})` : 'By the employee'} · {request.submitted_at?.slice(0, 16).replace('T', ' ')}</Descriptions.Item>
        {request.close_note ? <Descriptions.Item label={closedAsWithdrawn ? 'Withdrawal note' : 'Decision note'}>{request.close_note} ({request.closed_by_name ?? request.closed_by_user_id})</Descriptions.Item> : null}
      </Descriptions>
      <div>
        <p className="mb-2 text-sm font-semibold text-stone-700">Approval progress</p>
        <Steps
          size="small"
          items={levels.map((level) => {
            const action = request.approvals.find((approval) => approval.approval_level === level);
            const waiting = request.state === 'pending' && level === request.approved_levels + 1;
            return {
              title: `Level ${level}`,
              status: action ? (action.decision === 'approved' ? 'finish' : 'error') : waiting ? 'process' : 'wait',
              description: action ? `${action.decision} by ${action.acted_by_name ?? action.acted_by_user_id} — ${action.note}` : waiting ? 'Waiting for approval' : closedAsWithdrawn ? 'Withdrawn' : 'Not reached',
            };
          })}
        />
      </div>
      {request.cancellations.length > 0 ? (
        <div>
          <p className="mb-2 text-sm font-semibold text-stone-700">Cancellation history</p>
          <List
            size="small"
            bordered
            dataSource={request.cancellations}
            renderItem={(cancellation) => (
              <List.Item>
                <div className="w-full space-y-1 text-sm">
                  <p>
                    <Tag color={cancellationColors[cancellation.state]}>{cancellation.state}</Tag>
                    Requested by {cancellation.request_channel === 'assisted' ? `HR (${cancellation.requested_by_name ?? cancellation.requested_by_user_id})` : 'the employee'} · {cancellation.requested_at?.slice(0, 16).replace('T', ' ')}
                  </p>
                  <p className="text-stone-600">Reason: {cancellation.reason}</p>
                  {cancellation.close_note ? <p className="text-stone-600">{cancellation.state === 'withdrawn' ? 'Withdrawn' : 'Reviewed'} by {cancellation.closed_by_name ?? cancellation.closed_by_user_id}: {cancellation.close_note}</p> : null}
                  {cancellation.state === 'approved' && cancellation.attendance_impact ? <AttendanceImpactNotice impact={cancellation.attendance_impact} reviewed={cancellation.attendance_impact_state === 'pending_review'} /> : null}
                </div>
              </List.Item>
            )}
          />
        </div>
      ) : null}
      <Table
        size="small"
        rowKey="leave_date"
        pagination={false}
        dataSource={days}
        columns={[
          { title: 'Date', dataIndex: 'leave_date' },
          { title: 'Day', dataIndex: 'day_kind', render: (value: string) => kindLabels[value] ?? value },
          { title: 'Slots', dataIndex: 'slots', render: (slots: string[]) => slots.join(', ') },
          { title: 'Charged', dataIndex: 'amount', render: (value: number) => (value === 0 ? <Tag>Not charged</Tag> : releasedDays ? <span>{value} <Tag color="purple">restored</Tag></span> : value) },
        ]}
      />
    </div>
  );
}
