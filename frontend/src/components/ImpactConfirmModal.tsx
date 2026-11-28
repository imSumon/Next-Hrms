import { Modal, Table } from 'antd';
import type { ImpactRow } from '../lib/rosterApi';

/**
 * Shown when a schedule change touches calculated attendance. Confirming does
 * not recalculate anything; affected days must be recalculated explicitly.
 */
export function ImpactConfirmModal({ open, message, impact, onConfirm, onCancel, employeeLabel }: {
  open: boolean;
  message: string;
  impact: ImpactRow[];
  onConfirm: () => void;
  onCancel: () => void;
  employeeLabel: (employeeId: string) => string;
}) {
  return (
    <Modal open={open} title="Calculated attendance is affected" okText="Confirm change" cancelText="Cancel" onOk={onConfirm} onCancel={onCancel} width={640}>
      <p className="mb-3 text-sm text-stone-700">{message}</p>
      <Table
        size="small"
        rowKey={(row) => `${row.employee_id}-${row.work_date}`}
        pagination={{ pageSize: 8 }}
        dataSource={impact}
        columns={[
          { title: 'Employee', dataIndex: 'employee_id', render: (value: string) => employeeLabel(value) },
          { title: 'Work date', dataIndex: 'work_date' },
          { title: 'Current result', dataIndex: 'generation_kind', render: (value: string | null) => value ?? 'calculated' },
        ]}
      />
      <p className="mt-3 text-xs text-stone-500">Existing results, approved corrections and finalized periods stay unchanged. Recalculate the listed days explicitly after confirming.</p>
    </Modal>
  );
}
