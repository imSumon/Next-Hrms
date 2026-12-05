export type AttendancePunch = {
  id: string;
  employee_id: string | null;
  identity_value: string | null;
  source_name: string | null;
  event_at: string | null;
  source_event_id: string | null;
};

export type AttendanceDaySummary = {
  employee_id: string;
  employee_code: string | null;
  display_name: string | null;
  work_date: string;
  current_version_id: string;
  version_count: number;
  status_code: string | null;
  incomplete: boolean;
  late_seconds: number | null;
  early_seconds: number | null;
  selected_in_event_id: string | null;
  selected_out_event_id: string | null;
  /** ATT-CALC-LOGIC-03: the unresolved lone punch; never also a selected side. */
  unclassified_event_id?: string | null;
  single_punch_basis?: SinglePunchBasis | null;
  generation_kind: string | null;
};

/** ATT-CALC-LOGIC-03: how the side of a lone punch was decided; null when not a single-punch day under by_shift_position. */
export type SinglePunchBasis = 'position_in' | 'position_out' | 'unclassified' | 'out_by_approved_in' | 'in_by_approved_out';

/** ATT-CALC-LOGIC-03: company single-punch rule; treat_as_in is the default and the existing behaviour. */
export type SinglePunchRule = 'treat_as_in' | 'by_shift_position';

export type AttendanceDayVersion = {
  id: string;
  previous_version_id: string | null;
  generation_kind: string;
  status_code: string | null;
  incomplete: boolean;
  late_seconds: number | null;
  early_seconds: number | null;
  shift_version_id: string | null;
  selected_in_event_id: string | null;
  selected_out_event_id: string | null;
  unclassified_event_id?: string | null;
  single_punch_basis?: SinglePunchBasis | null;
  override_in_at: string | null;
  override_out_at: string | null;
  override_in_request_id: string | null;
  override_out_request_id: string | null;
  calculated_at: string | null;
};

export type MissingPunchRequest = {
  id: string;
  employee_id: string;
  work_date: string;
  punch_side: 'in' | 'out';
  requested_event_at: string | null;
  reason: string;
  request_state: 'submitted' | 'rejected' | 'applied';
  requested_by_user_id: string;
  requested_at: string | null;
  decided_by_user_id: string | null;
  decided_at: string | null;
  result_version_id: string;
  applied_version_id: string | null;
};

export type AttendanceCorrection = {
  id: string;
  employee_id: string;
  work_date: string;
  field_key: string;
  correction_state: string;
  reason: string;
  result_version_id: string;
  applied_version_id: string | null;
};

export type AttendanceDayDetail = {
  company_name: string;
  employee_id: string;
  work_date: string;
  current_version_id: string;
  version_added?: boolean;
  versions: AttendanceDayVersion[];
  corrections: AttendanceCorrection[];
  missing_punch_requests: MissingPunchRequest[];
};

export type AttendanceReadResult<T> =
  | { status: 'ok'; body: T }
  | { status: 'unauthenticated' }
  | { status: 'forbidden'; message: string }
  | { status: 'error'; message: string }
  | { status: 'aborted' };

export type AttendanceWriteResult<T> =
  | { status: 'ok'; body: T }
  | { status: 'unauthenticated' }
  | { status: 'forbidden'; message: string }
  | { status: 'invalid'; message: string }
  | { status: 'error'; message: string };

const unauthenticatedMessage = 'The Laravel session is not authenticated.';
const forbiddenMessage = 'Punch recording is not authorized. No writer has been named.';
const errorMessage = 'The attendance records could not be read.';
const saveErrorMessage = 'The attendance change could not be saved.';

export const attendanceMessages = {
  unauthenticated: unauthenticatedMessage,
  forbidden: forbiddenMessage,
  error: errorMessage,
  saveError: saveErrorMessage,
};

export function fetchAttendancePunches(signal?: AbortSignal): Promise<AttendanceReadResult<{ company_name: string; data: AttendancePunch[] }>> {
  return readJson('/api/punch-events', signal);
}

export function fetchAttendanceDays(signal?: AbortSignal): Promise<AttendanceReadResult<{ company_name: string; data: AttendanceDaySummary[] }>> {
  return readJson('/api/attendance/day-results', signal);
}

export function fetchAttendanceDay(employeeId: string, workDate: string, signal?: AbortSignal): Promise<AttendanceReadResult<AttendanceDayDetail>> {
  return readJson(`/api/attendance/day-results/${employeeId}/${workDate}`, signal);
}

export function calculateAttendanceDay(employeeId: string, workDate: string): Promise<AttendanceWriteResult<AttendanceDayDetail>> {
  return writeJson('/api/attendance/day-results', { employee_id: employeeId, work_date: workDate });
}

export function submitAttendanceCorrection(employeeId: string, workDate: string, statusCode: string, reason: string): Promise<AttendanceWriteResult<AttendanceCorrection>> {
  return writeJson('/api/attendance/corrections', {
    employee_id: employeeId,
    work_date: workDate,
    status_code: statusCode,
    reason,
  });
}

/** ATT-FIX-01C (H9): a submitted correction as an independent decider sees it. */
export type PendingCorrection = {
  id: string;
  employee_id: string;
  employee_code: string | null;
  display_name: string | null;
  work_date: string;
  original_status_code: string | null;
  requested_status_code: string | null;
  reason: string;
  requested_by_user_id: string;
  requested_by_name: string | null;
  can_decide: boolean;
};

/** Guarded by decide_attendance_correction; 403 for everyone else. */
export function fetchPendingCorrections(signal?: AbortSignal): Promise<AttendanceReadResult<{ company_name: string; data: PendingCorrection[] }>> {
  return readJson('/api/attendance/corrections', signal);
}

export function decideAttendanceCorrection(correctionId: string, decision: 'approved' | 'rejected'): Promise<AttendanceWriteResult<AttendanceCorrection>> {
  return writeJson(`/api/attendance/corrections/${correctionId}/decision`, { decision });
}

export type PendingMissingPunch = MissingPunchRequest & {
  employee_code: string | null;
  display_name: string | null;
  requested_by_name: string | null;
  can_decide: boolean;
};

/** ATT-FIX-04: guarded by review_missing_punch. */
export function fetchPendingMissingPunches(signal?: AbortSignal): Promise<AttendanceReadResult<{ company_name: string; data: PendingMissingPunch[] }>> {
  return readJson('/api/attendance/missing-punch-requests', signal);
}

export function submitMissingPunch(employeeId: string, workDate: string, side: 'in' | 'out', requestedEventAt: string, reason: string): Promise<AttendanceWriteResult<MissingPunchRequest>> {
  return writeJson('/api/attendance/missing-punch-requests', {
    employee_id: employeeId,
    work_date: workDate,
    punch_side: side,
    requested_event_at: requestedEventAt,
    reason,
  });
}

export function decideMissingPunch(requestId: string, decision: 'approved' | 'rejected'): Promise<AttendanceWriteResult<MissingPunchRequest>> {
  return writeJson(`/api/attendance/missing-punch-requests/${requestId}/decision`, { decision });
}

export type PayrollRunSummary = {
  id: string;
  payroll_period_id: string;
  run_sequence: number;
  run_state: string;
  attendance_usage: string;
  attendance_payroll_handoff_id: string | null;
  attendance_taken_at: string | null;
  previous_run_id: string | null;
};

export type PayrollRunDetail = PayrollRunSummary & {
  created?: boolean;
  declared_inputs: string[];
  attendance_inputs: Array<{ employee_id: string; input_key: string; copied_value: number; attendance_payroll_handoff_id: string }>;
};

export type PayrollIntakeIndex = {
  company_name: string;
  input_keys: Record<string, string>;
  data: Array<{ id: string; period_start: string; period_end: string; label: string; runs: PayrollRunSummary[] }>;
  exported_handoffs: Array<{ id: string; attendance_period_id: string; employee_count: number; line_count: number }>;
};

export function fetchPayrollIntake(signal?: AbortSignal): Promise<AttendanceReadResult<PayrollIntakeIndex>> {
  return readJson('/api/payroll/periods', signal);
}

export function openPayrollPeriod(periodStart: string, periodEnd: string, label: string): Promise<AttendanceWriteResult<{ id: string }>> {
  return writeJson('/api/payroll/periods', { period_start: periodStart, period_end: periodEnd, label });
}

export function startPayrollRun(payrollPeriodId: string, inputKeys: string[]): Promise<AttendanceWriteResult<PayrollRunDetail>> {
  return writeJson(`/api/payroll/periods/${payrollPeriodId}/runs`, { input_keys: inputKeys });
}

export function takePayrollAttendance(payrollRunId: string, handoffId: string): Promise<AttendanceWriteResult<PayrollRunDetail>> {
  return writeJson(`/api/payroll/runs/${payrollRunId}/attendance`, { attendance_payroll_handoff_id: handoffId });
}

export function fetchPayrollRun(payrollRunId: string, signal?: AbortSignal): Promise<AttendanceReadResult<PayrollRunDetail>> {
  return readJson(`/api/payroll/runs/${payrollRunId}`, signal);
}

export type DeviceLogSourceState = {
  configured: boolean;
  connection: string | null;
  table: string;
  source_name: string;
  driver: string | null;
  status?: 'not_configured' | 'not_checked' | 'read' | 'refused' | 'unavailable';
  message?: string;
  row_count?: number;
  truncated?: boolean;
  counts?: Record<string, number>;
  writes_enabled?: boolean;
};

export type AttendanceDashboard = {
  company_name: string;
  policy_configured: boolean;
  timezone?: string;
  work_date: string | null;
  day?: Record<
    | 'expected_employee_days'
    | 'employees_with_punches'
    | 'raw_punch_events'
    | 'results_calculated'
    | 'expected_without_result'
    | 'no_punch_received'
    | 'awaiting_processing'
    | 'present'
    | 'calculated_absent'
    | 'incomplete'
    | 'non_working'
    | 'other_status'
    | 'leave'
    | 'half_day_leave'
    | 'half_day_leave_incomplete'
    | 'late'
    | 'late_not_calculated'
    | 'early_departure'
    | 'early_not_calculated'
    | 'approved_corrections'
    | 'approved_missing_punch_times',
    number
  >;
  queue?: {
    from: string;
    to: string;
    basis: 'attendance_period' | 'calendar_month';
    pending_missing_punch_requests: number;
    pending_corrections: number;
    missing_punch_conflicts: number;
    expected_without_result: number;
    awaiting_processing: number;
  };
  period?: { id: string; period_start: string; period_end: string; period_state: string; finalization_blockers: string[] } | null;
  source: DeviceLogSourceState;
  ingestion: Array<{ source_name: string; events: number; latest_ingested_at: string | null; latest_event_at: string | null }>;
};

export type DeviceLogPreview = {
  company_name: string;
  source: DeviceLogSourceState;
  from?: string;
  to?: string;
  time_basis?: string;
  row_count?: number;
  truncated?: boolean;
  max_rows?: number;
  counts?: Record<string, number>;
  rows?: Array<{
    source_event_id: string;
    source_wall_time: string | null;
    event_at: string | null;
    identity_value: string | null;
    employee_id: string | null;
    employee_code: string | null;
    source_area: string | null;
    // ATT-SYNC-03: source classification and the approved basis applied to the row.
    source_kind?: 'geo' | 'biometric' | 'unknown';
    source_company_alias?: string | null;
    time_basis?: string | null;
    outcome: string;
    message: string | null;
  }>;
  writes_enabled: boolean;
  scope?: { registered_cards: number; rule: string };
  freshness?: {
    relay: string;
    checked_at: string;
    source_latest_wall_time: string | null;
    company_latest_wall_time_in_range: string | null;
    lag_minutes: number | null;
    delay_threshold_minutes: number;
    status: 'recent' | 'delayed' | 'no_data';
  } & RelayFreshness;
  blocking_decisions: string[];
};

// ATT-SYNC-02: biometric and GEO relays reported apart; connectivity is a separate signal.
export type RelayFreshness = {
  connectivity?: 'ok' | 'failed';
  message?: string;
  relays_split?: boolean;
  biometric?: { latest_wall_time: string | null; lag_minutes: number | null; status: 'recent' | 'delayed' | 'no_data'; guidance: string };
  geo?: { latest_wall_time: string | null; last_scheduled_relay: string | null; next_scheduled_relay: string | null; status: 'scheduled'; guidance: string };
};

export type DeviceSyncSummary = { read: number; imported: number; duplicate: number; skipped: number; blocked?: number; failed: number };

export type DeviceSyncRun = {
  action: 'device_import_completed' | 'device_import_failed';
  acted_at: string | null;
  status: string | null;
  from: string | null;
  to: string | null;
  summary?: DeviceSyncSummary;
  retry_from?: string | null;
  failure?: string;
};

export type DeviceSyncStatus = {
  company_name: string;
  source: DeviceLogSourceState;
  freshness: (Partial<NonNullable<DeviceLogPreview['freshness']>> & RelayFreshness) | null;
  time_basis_approved: boolean;
  time_bases?: { geo: string | null; biometric: string | null };
  manual_sync_enabled?: boolean;
  can_import: boolean;
  sync_enabled: boolean;
  sync_blocked_reason: string | null;
  last_successful_sync: DeviceSyncRun | null;
  last_attempt: DeviceSyncRun | null;
  suggested_range: { from: string | null; to: string; reasons: string[] };
  automatic_sync: { enabled: boolean; note: string };
  upstream_refresh: string;
};

export type DeviceImportResult = DeviceLogPreview & {
  fingerprint: string;
  import_confirmed: boolean;
  status: string;
  summary?: DeviceSyncSummary;
};

export function fetchDeviceSyncStatus(signal?: AbortSignal): Promise<AttendanceReadResult<DeviceSyncStatus>> {
  return readJson('/api/attendance/device-log/sync-status', signal);
}

/** Preview through the import endpoint without confirming: returns the fingerprint, writes nothing. */
export function previewDeviceImport(from: string, to: string): Promise<AttendanceWriteResult<DeviceImportResult>> {
  return writeJson('/api/attendance/device-log/import', { from, to });
}

export function confirmDeviceImport(from: string, to: string, fingerprint: string): Promise<AttendanceWriteResult<DeviceImportResult>> {
  return writeJson('/api/attendance/device-log/import', { from, to, confirm: true, fingerprint });
}

export function fetchAttendanceDashboard(date: string | null, signal?: AbortSignal): Promise<AttendanceReadResult<AttendanceDashboard>> {
  return readJson(date ? `/api/attendance/dashboard?date=${encodeURIComponent(date)}` : '/api/attendance/dashboard', signal);
}

export function fetchDeviceLogPreview(from: string, to: string, signal?: AbortSignal): Promise<AttendanceReadResult<DeviceLogPreview>> {
  return readJson(`/api/attendance/device-log/preview?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`, signal);
}

export type AttendanceSetupPolicy = {
  id: string;
  timezone: string;
  grace_seconds: number | null;
  late_measured_from: 'shift_start' | 'grace_end' | null;
  early_threshold_seconds: number | null;
  present_status_code: string | null;
  incomplete_status_code: string | null;
  holiday_status_code: string | null;
  holiday_attended_status_code: string | null;
  shift_winner: string;
  punch_selection: string;
  /** ATT-WINDOW-02B-3A: true once attendance has been calculated for the company; the timezone can then no longer change. */
  timezone_locked?: boolean;
  /** ATT-FIX-01A (B1): weekly-off codes, editable in the policy form; the other two below stay read-only. */
  non_working_status_code?: string | null;
  non_working_attended_status_code?: string | null;
  /** '' when no correction is allowed; 'status_code' when HR may correct the status. */
  correction_fields?: string;
  missing_punch_requests?: boolean;
  /** ATT-CALC-LOGIC-03: no UI control yet. */
  single_punch_rule?: SinglePunchRule;
  /** PUNCH-CONF-002: near-duplicate punch window in seconds used only during calculation; 0 = off. */
  duplicate_punch_seconds?: number;
};

/** ATT-WINDOW-02B-1/3A: one effective-dated company Attendance Punch Time Range. Times are HH:MM:SS. */
export type PunchWindowDefaultRow = {
  id: string;
  opens_at: string;
  closes_at: string;
  closes_next_day: boolean;
  effective_from: string | null;
  effective_to: string | null;
  created_by_user_id: string;
  /** History rows only (GET /api/attendance/setup). */
  created_at?: string | null;
  /** History rows only; null when the creator has no name. */
  created_by_name?: string | null;
};

export type AttendanceSetupShiftVersion = {
  id: string;
  start_time: string;
  end_time: string;
  crosses_midnight: boolean;
  effective_from: string | null;
  effective_to: string | null;
  half_split_minutes?: number | null;
  /** Shift-Specific Punch Time: minutes before the shift start. Null uses the company range. */
  punch_before_start_minutes?: number | null;
  /** Shift-Specific Punch Time: minutes after the shift end. Null uses the company range. */
  punch_after_end_minutes?: number | null;
  used_by_results: boolean;
};

export type LeaveStatusCodeRow = {
  leave_type_id: string;
  leave_type_name: string;
  full_day_status_code: string | null;
  half_day_status_code: string | null;
};

export type AttendanceSetup = {
  company_name: string;
  policy: AttendanceSetupPolicy | null;
  shifts: Array<{ id: string; name: string; versions: AttendanceSetupShiftVersion[] }>;
  default_assignments: Array<{ employee_id: string; employee_code: string | null; display_name: string | null; shift_id: string; shift_name: string | null }>;
  leave_status_codes?: LeaveStatusCodeRow[];
  combined_leave_status_code?: string | null;
  /** ATT-WINDOW-02B-1: effective-dated company Attendance Punch Time Range history, oldest first. */
  punch_window_defaults?: PunchWindowDefaultRow[];
};

export type AttendancePolicyInput = {
  timezone: string;
  grace_seconds: string;
  late_measured_from: string;
  early_threshold_seconds: string;
  present_status_code: string;
  incomplete_status_code: string;
  holiday_status_code: string;
  holiday_attended_status_code: string;
  /** ATT-CALC-LOGIC-03 (D5): optional; when omitted the stored rule is kept. */
  single_punch_rule?: SinglePunchRule;
  /** ATT-FIX-01A (B1): optional; sent only when changed, '' clears. Omitted keeps the stored code. */
  non_working_status_code?: string;
  non_working_attended_status_code?: string;
  /** ATT-FIX-02 (B2): optional; sent only when changed. 'status_code' allows status corrections, '' allows none. */
  correction_fields?: '' | 'status_code';
  /** ATT-FIX-02 (B2): optional; sent only when changed. */
  missing_punch_requests?: boolean;
  /** PUNCH-CONF-002: optional; sent only when changed. 0 disables suppression. */
  duplicate_punch_seconds?: number;
};

export type ShiftVersionInput = {
  start_time: string;
  end_time: string;
  crosses_midnight: boolean;
  effective_from: string;
  effective_to: string;
  half_split_minutes?: string;
  /** Optional Shift-Specific Punch Time; omitted or empty keeps the company range. */
  punch_before_start_minutes?: string;
  punch_after_end_minutes?: string;
};

export function fetchAttendanceSetup(signal?: AbortSignal): Promise<AttendanceReadResult<AttendanceSetup>> {
  return readJson('/api/attendance/setup', signal);
}
export function saveAttendancePolicy(input: AttendancePolicyInput): Promise<AttendanceWriteResult<AttendanceSetup>> {
  return writeJson('/api/attendance/setup/policy', input, 'PUT');
}

export function createShift(name: string): Promise<AttendanceWriteResult<AttendanceSetup>> {
  return writeJson('/api/attendance/setup/shifts', { name });
}

export function addShiftVersion(shiftId: string, input: ShiftVersionInput): Promise<AttendanceWriteResult<AttendanceSetup>> {
  return writeJson(`/api/attendance/setup/shifts/${shiftId}/versions`, input);
}

export function assignDefaultShift(employeeId: string, shiftId: string): Promise<AttendanceWriteResult<AttendanceSetup>> {
  return writeJson(`/api/attendance/setup/assignments/${employeeId}`, { shift_id: shiftId }, 'PUT');
}

export function saveLeaveStatusCode(leaveTypeId: string, fullDayStatusCode: string, halfDayStatusCode: string): Promise<AttendanceWriteResult<AttendanceSetup>> {
  return writeJson(`/api/attendance/setup/leave-status-codes/${leaveTypeId}`, { full_day_status_code: fullDayStatusCode, half_day_status_code: halfDayStatusCode }, 'PUT');
}

export function saveCombinedLeaveStatusCode(code: string): Promise<AttendanceWriteResult<AttendanceSetup>> {
  return writeJson('/api/attendance/setup/combined-leave-status-code', { combined_leave_status_code: code }, 'PUT');
}

export type LeaveImpactRow = {
  id: string;
  employee_id: string;
  employee_code: string | null;
  employee_name: string | null;
  work_date: string;
  leave_request_id: string;
  leave_type_name: string | null;
  leave_state: string | null;
  source: 'leave_approved' | 'leave_cancelled';
  state: 'pending' | 'resolved' | 'correction_kept' | 'superseded';
  blocked_by_correction: boolean;
  flagged_version_id: string;
  current_version_id: string | null;
  resolution_kind: string | null;
  resolved_version_id: string | null;
  resolution_reason: string | null;
  resolved_at: string | null;
};

export function fetchLeaveImpacts(signal?: AbortSignal): Promise<AttendanceReadResult<{ impacts: LeaveImpactRow[]; can_resolve_conflicts: boolean }>> {
  return readJson('/api/attendance/leave-impacts', signal);
}

export function resolveLeaveImpact(impactId: string, outcome: 'keep-correction' | 'supersede-correction', reason: string): Promise<AttendanceWriteResult<{ impact: LeaveImpactRow }>> {
  return writeJson(`/api/attendance/leave-impacts/${impactId}/${outcome}`, { reason });
}

export type PunchIdentityRow = {
  id: string;
  employee_id: string;
  employee_code: string | null;
  display_name: string | null;
  identity_value: string;
  effective_from: string | null;
  effective_to: string | null;
  status: 'active' | 'ended' | 'scheduled';
  registered_in_another_company: boolean;
  warning: string | null;
};

export type PunchIdentityDetail = PunchIdentityRow & {
  punch_event_count: number;
  history: Array<{
    action_kind: string;
    acting_user_id: string | null;
    acting_user_name: string | null;
    acted_at: string | null;
    previous_value: Record<string, unknown> | null;
    new_value: Record<string, unknown> | null;
    reason: string | null;
  }>;
};

export type PunchIdentityConflicts = {
  company_name: string;
  documented_overlaps: Array<{ identity_value: string; effective_from: string | null; effective_to: string | null; reason: string }>;
  in_company: Array<{ identity_value: string; identity_ids: string[]; employee_codes: Array<string | null>; documented: boolean }>;
  other_company: Array<{ identity_value: string; identity_ids: string[]; shared_periods: Array<{ from: string; to: string | null }> }>;
};

export function fetchPunchIdentities(query: string, signal?: AbortSignal): Promise<AttendanceReadResult<{ company_name: string; data: PunchIdentityRow[] }>> {
  return readJson(query === '' ? '/api/punch-identities' : `/api/punch-identities?q=${encodeURIComponent(query)}`, signal);
}

export function fetchPunchIdentity(identityId: string, signal?: AbortSignal): Promise<AttendanceReadResult<PunchIdentityDetail>> {
  return readJson(`/api/punch-identities/${identityId}`, signal);
}

export function fetchPunchIdentityConflicts(signal?: AbortSignal): Promise<AttendanceReadResult<PunchIdentityConflicts>> {
  return readJson('/api/punch-identities/conflicts', signal);
}

export function registerPunchIdentity(employeeId: string, identityValue: string, effectiveFrom: string, effectiveTo: string, reference: string): Promise<AttendanceWriteResult<PunchIdentityRow>> {
  return writeJson('/api/punch-identities', {
    employee_id: employeeId,
    identity_value: identityValue,
    effective_from: effectiveFrom,
    effective_to: effectiveTo,
    reference,
  });
}

export function endPunchIdentity(identityId: string, effectiveTo: string, reason: string): Promise<AttendanceWriteResult<PunchIdentityRow>> {
  return writeJson(`/api/punch-identities/${identityId}/end`, { effective_to: effectiveTo, reason });
}

export type PunchLogRow = {
  employee_code: string;
  identity_value: string;
  event_at: string;
  source_event_id: string | null;
};

export type PunchLogReport = {
  committed: boolean;
  row_count: number;
  accepted_count: number;
  rejected_count: number;
  duplicate_count: number;
  rows: Array<PunchLogRow & { line: number; outcome: 'accepted' | 'rejected' | 'duplicate'; message: string | null; event_id: string | null }>;
};

export type AttendanceReportEmployee = {
  employee_id: string;
  employee_code: string | null;
  display_name: string | null;
  expected: number;
  processed: number;
  present: number;
  incomplete: number;
  non_working: number;
  other: number;
  leave?: number;
  half_leave?: number;
  leave_half_units?: number;
  half_leave_incomplete?: number;
  late_seconds: number;
  corrected: number;
};

export type UnclassifiedPunchRow = {
  employee_id: string;
  employee_code: string | null;
  work_date: string;
  unclassified_event_id: string;
  status_code: string | null;
  generation_kind: string;
  blocking: boolean;
};

export type AttendanceReport = {
  from: string;
  to: string;
  employees: AttendanceReportEmployee[];
  totals: Record<'expected' | 'processed' | 'present' | 'incomplete' | 'non_working' | 'other' | 'late_seconds', number> & Partial<Record<'leave' | 'half_leave' | 'leave_half_units' | 'half_leave_incomplete', number>>;
  leave_review?: Array<{ kind: 'punches_on_full_day_leave' | 'leave_on_non_working_day' | 'leave_reference_not_effective'; employee_id: string; employee_code?: string | null; work_date: string; leave_request_id: string | null; status_code: string | null; day_kind?: string | null }>;
  pending_leave_impacts?: LeaveImpactRow[];
  reconciled: boolean;
  /** missing: 'in' | 'out' | 'in_and_out' | 'unclassified' | 'none' (ATT-CALC-LOGIC-05); kept as string for older values. */
  exceptions: Array<{ employee_id: string; employee_code: string | null; work_date: string; status_code: string | null; incomplete: boolean; missing: string; unclassified_event_id?: string | null }>;
  missing_results: Array<{ employee_id: string; employee_code: string | null; work_date: string }>;
  non_working_attendance_review?: Array<{ employee_id: string; employee_code: string | null; work_date: string; day_kind: string; status_code: string | null; override_in_request_id?: string | null }>;
  non_working_correction_review?: Array<{ employee_id: string; employee_code: string | null; work_date: string; day_kind: string | null; status_code: string | null; correction_id: string | null; approved_non_working_outcome: 'worked' | 'not_worked' | 'unspecified' | null; punch_evidence: boolean; treated_as_worked: boolean; warning: string | null }>;
  pending_corrections: Array<{ id: string; employee_id: string; work_date: string }>;
  pending_missing_punch_requests: Array<{ id: string; employee_id: string; work_date: string; punch_side: string }>;
  missing_punch_conflicts: Array<{ employee_id: string; work_date: string; punch_sides: string[] }>;
  unprocessed_punches: Array<{ employee_id: string; work_date: string; event_count: number }>;
  /** ATT-CALC-LOGIC-05: current versions whose single punch is unclassified; blocking is false only for an approved correction. */
  unclassified_punches?: UnclassifiedPunchRow[];
  /** ATT-CALC-UAT-09: submitted punch attributions touching the range; they block finalization. */
  pending_punch_attributions?: PunchAttributionRow[];
  /** ATT-FIX-01B / 01B2 (H8): employment checks; each list blocks finalization and payroll handoff. */
  ineligible_results?: Array<{ employee_id: string; employee_code: string | null; work_date: string; status_code: string | null }>;
  unscheduled_employees?: Array<{ employee_id: string; employee_code: string | null; eligible_days: number }>;
  employees_without_employment_record?: Array<{ employee_id: string; employee_code: string | null }>;
  raw_event_count: number;
  selected_event_count: number;
};

export type AttendancePeriodRow = {
  id: string;
  period_start: string;
  period_end: string;
  period_state: 'open' | 'finalized';
  finalized_at: string | null;
  reopened_at: string | null;
};

export type PayrollHandoffHeader = {
  id: string;
  attendance_period_id: string;
  handoff_state: 'exported' | 'superseded';
  exported_by_user_id: string;
  exported_at: string | null;
  employee_count: number;
  line_count: number;
  present_count: number;
  incomplete_count: number;
  non_working_count: number;
  other_status_count: number;
  leave_count?: number;
  half_leave_count?: number;
  leave_half_units_total?: number;
  late_seconds_total: number;
};

export type PayrollHandoff = PayrollHandoffHeader & {
  created?: boolean;
  lines: Array<{ employee_id: string; work_date: string; result_version_id: string; day_class: string; status_code: string | null; incomplete: boolean; late_seconds: number | null; early_seconds: number | null; leave_half_units?: number; leave_request_id?: string | null }>;
};

export type AttendancePeriodDetail = {
  company_name: string;
  period: AttendancePeriodRow;
  events: Array<{ event_kind: string; acting_user_id: string; reason: string | null; occurred_at: string | null }>;
  handoffs: PayrollHandoffHeader[];
  report: AttendanceReport;
};

export async function importPunchLog(sourceName: string, mode: 'preview' | 'commit', rows: PunchLogRow[]): Promise<AttendanceWriteResult<PunchLogReport>> {
  let response: Response;
  try {
    response = await fetch('/api/punch-events/imports', {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...xsrfHeader() },
      credentials: 'same-origin',
      body: JSON.stringify({ source_name: sourceName, mode, rows }),
    });
  } catch {
    return { status: 'error', message: saveErrorMessage };
  }
  if (response.status === 401) {
    return { status: 'unauthenticated' };
  }
  if (response.status === 403) {
    return { status: 'forbidden', message: await responseText(response, forbiddenMessage) };
  }
  try {
    const body = (await response.json()) as Partial<PunchLogReport> & { message?: string };
    if (Array.isArray(body.rows)) {
      return { status: 'ok', body: body as PunchLogReport };
    }
    return { status: 'invalid', message: typeof body.message === 'string' ? body.message : saveErrorMessage };
  } catch {
    return { status: 'error', message: saveErrorMessage };
  }
}

/** ATT-CALC-UAT-09: one punch attribution as returned by the backend (PunchAttributionRegistry::row). */
export type PunchAttributionRow = {
  id: string;
  employee_id: string;
  punch_event_id: string;
  earlier_work_date: string | null;
  later_work_date: string | null;
  selected_work_date: string | null;
  state: 'submitted' | 'approved' | 'rejected';
  reason: string;
  evidence: string;
  requested_by_user_id: string;
  /** ATT-CALC-UAT-19: the requester's name, or null when unavailable. */
  requested_by_name: string | null;
  requested_at: string | null;
  decided_by_user_id: string | null;
  decided_at: string | null;
};

/** ATT-CALC-UAT-09: one overlapping electronic punch with both server-computed candidate dates. */
export type PunchOverlapRow = {
  punch_event_id: string;
  /** ISO date-time in the company timezone. */
  event_at: string;
  employee_id: string;
  employee_code: string | null;
  display_name: string | null;
  earlier_work_date: string;
  later_work_date: string;
  /** The open (submitted) or approved attribution, or null when unresolved. */
  attribution: PunchAttributionRow | null;
};

/** Read-only: overlapping punches on dates in the range (punch-recording writers). */
export function fetchPunchOverlaps(from: string, to: string, signal?: AbortSignal): Promise<AttendanceReadResult<{ company_name: string; data: PunchOverlapRow[] }>> {
  return readJson(`/api/attendance/punch-attributions/overlaps?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`, signal);
}

/**
 * Submit an attribution for independent review. Only the punch, the chosen
 * server-provided date, the reason and the evidence are sent; the company,
 * employee and candidate dates are always decided by the server.
 */
export function submitPunchAttribution(punchEventId: string, selectedWorkDate: string, reason: string, evidence: string): Promise<AttendanceWriteResult<PunchAttributionRow>> {
  return writeJson('/api/attendance/punch-attributions', {
    punch_event_id: punchEventId,
    selected_work_date: selectedWorkDate,
    reason,
    evidence,
  });
}

/** Independent decision (review_punch_attribution grant); never by the requester. */
export function decidePunchAttribution(attributionId: string, decision: 'approved' | 'rejected'): Promise<AttendanceWriteResult<PunchAttributionRow>> {
  return writeJson(`/api/attendance/punch-attributions/${encodeURIComponent(attributionId)}/decision`, { decision });
}

export function fetchAttendanceReport(from: string, to: string, signal?: AbortSignal): Promise<AttendanceReadResult<AttendanceReport & { company_name: string }>> {
  return readJson(`/api/attendance/report?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`, signal);
}

export function fetchAttendancePeriods(signal?: AbortSignal): Promise<AttendanceReadResult<{ company_name: string; data: AttendancePeriodRow[] }>> {
  return readJson('/api/attendance/periods', signal);
}

export function fetchAttendancePeriod(periodId: string, signal?: AbortSignal): Promise<AttendanceReadResult<AttendancePeriodDetail>> {
  return readJson(`/api/attendance/periods/${periodId}`, signal);
}

export function openAttendancePeriod(periodStart: string, periodEnd: string): Promise<AttendanceWriteResult<AttendancePeriodDetail>> {
  return writeJson('/api/attendance/periods', { period_start: periodStart, period_end: periodEnd });
}

export function finalizeAttendancePeriod(periodId: string): Promise<AttendanceWriteResult<AttendancePeriodDetail>> {
  return writeJson(`/api/attendance/periods/${periodId}/finalize`, {});
}

export function reopenAttendancePeriod(periodId: string, reason: string): Promise<AttendanceWriteResult<AttendancePeriodDetail>> {
  return writeJson(`/api/attendance/periods/${periodId}/reopen`, { reason });
}

export function exportPayrollHandoff(periodId: string): Promise<AttendanceWriteResult<PayrollHandoff>> {
  return writeJson(`/api/attendance/periods/${periodId}/payroll-handoff`, {});
}

export function fetchPayrollHandoff(handoffId: string, signal?: AbortSignal): Promise<AttendanceReadResult<PayrollHandoff>> {
  return readJson(`/api/attendance/payroll-handoffs/${handoffId}`, signal);
}

async function readJson<T>(path: string, signal?: AbortSignal): Promise<AttendanceReadResult<T>> {
  let response: Response;
  try {
    response = await fetch(path, {
      method: 'GET',
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
      signal,
    });
  } catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') {
      return { status: 'aborted' };
    }
    return { status: 'error', message: errorMessage };
  }
  if (response.status === 401) {
    return { status: 'unauthenticated' };
  }
  if (response.status === 403) {
    return { status: 'forbidden', message: await responseText(response, forbiddenMessage) };
  }
  if (!response.ok) {
    return { status: 'error', message: errorMessage };
  }
  try {
    return { status: 'ok', body: (await response.json()) as T };
  } catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') {
      return { status: 'aborted' };
    }
    return { status: 'error', message: errorMessage };
  }
}

async function writeJson<T>(path: string, body: Record<string, unknown>, method: 'POST' | 'PUT' = 'POST'): Promise<AttendanceWriteResult<T>> {
  let response: Response;
  try {
    response = await fetch(path, {
      method,
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        ...xsrfHeader(),
      },
      credentials: 'same-origin',
      body: JSON.stringify(body),
    });
  } catch {
    return { status: 'error', message: saveErrorMessage };
  }
  if (response.status === 401) {
    return { status: 'unauthenticated' };
  }
  if (response.status === 403) {
    return { status: 'forbidden', message: await responseText(response, forbiddenMessage) };
  }
  if (response.status === 422) {
    return { status: 'invalid', message: await validationText(response) };
  }
  if (!response.ok) {
    return { status: 'error', message: saveErrorMessage };
  }
  try {
    return { status: 'ok', body: (await response.json()) as T };
  } catch {
    return { status: 'error', message: saveErrorMessage };
  }
}

function xsrfHeader(): Record<string, string> {
  const row = document.cookie.split('; ').find((part) => part.startsWith('XSRF-TOKEN='));
  if (!row) {
    return {};
  }
  const token = decodeURIComponent(row.slice('XSRF-TOKEN='.length));
  return token === '' ? {} : { 'X-XSRF-TOKEN': token };
}

async function responseText(response: Response, fallback: string): Promise<string> {
  try {
    const body = (await response.json()) as { message?: unknown };
    return typeof body.message === 'string' && body.message !== '' ? body.message : fallback;
  } catch {
    return fallback;
  }
}

async function validationText(response: Response): Promise<string> {
  try {
    const body = (await response.json()) as { message?: unknown; errors?: Record<string, unknown> };
    if (body.errors) {
      const messages = Object.values(body.errors)
        .flatMap((value) => (Array.isArray(value) ? value : []))
        .filter((message): message is string => typeof message === 'string' && message !== '');
      if (messages.length > 0) {
        return messages.join(' ');
      }
    }
    return typeof body.message === 'string' && body.message !== '' ? body.message : saveErrorMessage;
  } catch {
    return saveErrorMessage;
  }
}
