import { apiRequest } from './rosterApi';

const forbidden = 'This leave action is not authorized for the active company.';

export type DayPortion = 'full' | 'first_half' | 'second_half';

export type LeaveAccess = {
  company_name: string;
  employee: { id: string; employee_code: string; display_name: string } | null;
  writer: boolean;
  confirmer: boolean;
  submitter: boolean;
  approver_levels: number[];
  cancellation_reviewer: boolean;
};

export type AttendanceImpact = Array<{ work_date: string; current_version_id: string }>;

export type LeaveCancellation = {
  id: string;
  state: 'pending' | 'approved' | 'rejected' | 'withdrawn';
  request_channel: 'self' | 'assisted';
  reason: string;
  requested_by_user_id: string;
  requested_by_name: string | null;
  requested_at: string | null;
  closed_by_user_id: string | null;
  closed_by_name: string | null;
  closed_at: string | null;
  close_note: string | null;
  attendance_impact: AttendanceImpact | null;
  attendance_impact_state: 'none' | 'pending_review' | null;
};

export type CancellationQueueItem = {
  id: string;
  state: LeaveCancellation['state'];
  request_channel: 'self' | 'assisted';
  reason: string;
  requested_by_user_id: string;
  requested_at: string | null;
  closed_at: string | null;
  attendance_impact_state: LeaveCancellation['attendance_impact_state'];
  leave: LeaveRequestSummary;
  attendance_impact_preview: AttendanceImpact | null;
};

export type LeaveBalance = {
  position_id: string;
  employee_id: string;
  leave_type_id: string;
  leave_type_name: string | null;
  leave_type_status: string | null;
  period_start: string;
  period_end: string;
  opening_amount: string;
  credits: string;
  debits: string;
  available: string;
  reserved: string;
  available_to_request: string;
};

export type LeaveRequestSummary = {
  id: string;
  employee_id: string;
  employee_code: string | null;
  employee_name: string | null;
  leave_type_id: string;
  leave_type_name: string | null;
  start_date: string;
  end_date: string;
  day_portion: DayPortion;
  requested_days: string;
  reason: string;
  state: 'pending' | 'approved' | 'rejected' | 'withdrawn' | 'cancelled';
  required_levels: number;
  approved_levels: number;
  submission_channel: 'self' | 'assisted';
  submitted_by_user_id: string;
  submitted_at: string | null;
  closed_by_user_id: string | null;
  closed_at: string | null;
  close_note: string | null;
  pending_level?: number;
};

export type LeaveRequestDetail = LeaveRequestSummary & {
  submitted_by_name: string | null;
  closed_by_name: string | null;
  days: Array<{ leave_date: string; slot: 'first_half' | 'second_half'; day_kind: string; chargeable: boolean; amount: string; active: boolean }>;
  approvals: Array<{ approval_level: number; decision: 'approved' | 'rejected'; note: string; acted_by_user_id: string; acted_by_name: string | null; acted_at: string | null }>;
  cancellations: LeaveCancellation[];
  attendance_impact_preview?: AttendanceImpact;
};

export type LeaveApplicationInput = {
  leave_type_id: string;
  start_date: string;
  end_date: string;
  day_portion: DayPortion;
  reason: string;
};

export type ConfirmablePosition = {
  id: string;
  employee_id: string;
  employee_code: string | null;
  employee_name: string | null;
  leave_type_id: string;
  leave_type_name: string | null;
  proposed_amount: string;
  period_label: string | null;
  period_start: string | null;
  period_end: string | null;
  source_evidence: string;
  stated_basis: string;
  status: 'proposed' | 'excepted' | 'confirmed';
  recorded_by_user_id: string | null;
  last_edited_by_user_id: string | null;
  confirmation_recorded_at: string | null;
  confirmation_actor_id: string | null;
};

export function fetchLeaveAccess(signal?: AbortSignal) {
  return apiRequest<LeaveAccess>('GET', '/api/leave-access', undefined, signal, forbidden);
}

export function fetchMyBalances(on: string, signal?: AbortSignal) {
  return apiRequest<{ on: string; data: LeaveBalance[] }>('GET', `/api/my-leave-balances?on=${on}`, undefined, signal, forbidden);
}

export function fetchEmployeeBalances(employeeId: string, on: string, signal?: AbortSignal) {
  return apiRequest<{ on: string; data: LeaveBalance[] }>('GET', `/api/employee-leave-balances?employee_id=${encodeURIComponent(employeeId)}&on=${on}`, undefined, signal, forbidden);
}

export function submitLeave(input: LeaveApplicationInput) {
  return apiRequest<LeaveRequestDetail>('POST', '/api/leave-requests', input, undefined, forbidden);
}

export function submitAssistedLeave(employeeId: string, input: LeaveApplicationInput) {
  return apiRequest<LeaveRequestDetail>('POST', '/api/leave-requests/assisted', { ...input, employee_id: employeeId }, undefined, 'HR-assisted leave submission needs the leave request submitter grant for the active company.');
}

export function fetchMyLeaveRequests(signal?: AbortSignal) {
  return apiRequest<{ data: LeaveRequestSummary[] }>('GET', '/api/my-leave-requests', undefined, signal, forbidden);
}

export function fetchLeaveRequest(id: string, signal?: AbortSignal) {
  return apiRequest<LeaveRequestDetail>('GET', `/api/leave-requests/${id}`, undefined, signal, forbidden);
}

export function withdrawLeave(id: string, note: string) {
  return apiRequest<LeaveRequestDetail>('POST', `/api/leave-requests/${id}/withdraw`, { note }, undefined, forbidden);
}

export function fetchApprovalQueue(level: number | null, signal?: AbortSignal) {
  return apiRequest<{ levels: number[]; data: LeaveRequestSummary[] }>('GET', level ? `/api/leave-approvals?level=${level}` : '/api/leave-approvals', undefined, signal, 'Leave approval needs a leave approver grant for the active company.');
}

export function decideLeave(id: string, decision: 'approved' | 'rejected', note: string) {
  return apiRequest<LeaveRequestDetail>('POST', `/api/leave-requests/${id}/decision`, { decision, note }, undefined, 'Leave approval needs a leave approver grant for the active company.');
}

export function fetchLeaveOverview(filters: { employee_id?: string; state?: string; from?: string; to?: string }, page: number, signal?: AbortSignal) {
  const params = new URLSearchParams({ page: String(page) });
  Object.entries(filters).forEach(([key, value]) => {
    if (value) {
      params.set(key, value);
    }
  });
  return apiRequest<{ data: LeaveRequestSummary[]; current_page: number; last_page: number; per_page: number; total: number }>('GET', `/api/leave-requests?${params.toString()}`, undefined, signal, 'The leave overview needs a leave writer, confirmer or submitter grant.');
}

export function fetchConfirmablePositions(signal?: AbortSignal) {
  return apiRequest<{ data: ConfirmablePosition[] }>('GET', '/api/leave-positions', undefined, signal, 'Leave positions need the leave writer or confirmer grant.');
}

export function confirmPosition(id: string, note: string) {
  return apiRequest<ConfirmablePosition>('POST', `/api/leave-positions/${id}/confirm`, { note }, undefined, 'Balance confirmation needs the leave balance confirmer grant for the active company.');
}

export function searchEmployees(query: string, signal?: AbortSignal) {
  return apiRequest<{ data: Array<{ id: string; employee_code: string; display_name: string }> }>('GET', `/api/employees?q=${encodeURIComponent(query)}`, undefined, signal, forbidden);
}

export function requestCancellation(leaveRequestId: string, reason: string) {
  return apiRequest<LeaveRequestDetail>('POST', `/api/leave-requests/${leaveRequestId}/cancellation`, { reason }, undefined, forbidden);
}

export function withdrawCancellation(cancellationId: string, note: string) {
  return apiRequest<LeaveRequestDetail>('POST', `/api/leave-cancellations/${cancellationId}/withdraw`, { note }, undefined, forbidden);
}

export function fetchCancellationQueue(state: LeaveCancellation['state'], signal?: AbortSignal) {
  return apiRequest<{ data: CancellationQueueItem[] }>('GET', `/api/leave-cancellations?state=${state}`, undefined, signal, 'Leave cancellation review needs the leave cancellation reviewer grant.');
}

export function decideCancellation(cancellationId: string, decision: 'approved' | 'rejected', note: string) {
  return apiRequest<LeaveRequestDetail>('POST', `/api/leave-cancellations/${cancellationId}/decision`, { decision, note }, undefined, 'Leave cancellation review needs the leave cancellation reviewer grant.');
}

export function pendingCancellation(detail: LeaveRequestDetail): LeaveCancellation | undefined {
  return detail.cancellations.find((cancellation) => cancellation.state === 'pending');
}

export const portionLabels: Record<DayPortion, string> = { full: 'Full day', first_half: 'First half', second_half: 'Second half' };

export const stateColors: Record<LeaveRequestSummary['state'], string> = { pending: 'gold', approved: 'green', rejected: 'red', withdrawn: 'default', cancelled: 'purple' };
